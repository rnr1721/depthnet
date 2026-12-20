import express from 'express';
import fs from 'node:fs/promises';
import { createReadStream } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import { chromium } from 'playwright';
import { createNetGuard } from './netguard.js';
import { startGuardProxy } from './guardproxy.js';
import { pageSnapshot, pageFind, drawMarks, removeMarks } from './snapshot.js';

const app = express();

const PORT = process.env.BROWSER_SERVICE_PORT || 3001;
const SESSION_TTL = parseInt(process.env.SESSION_TTL || '3600') * 1000; // ms
const MAX_SESSIONS = parseInt(process.env.MAX_SESSIONS || '10');
const SNAPSHOT_TEXT_LIMIT = parseInt(process.env.SNAPSHOT_TEXT_LIMIT || '3000');
const SNAPSHOT_LINKS_LIMIT = parseInt(process.env.SNAPSHOT_LINKS_LIMIT || '30');
const EXECUTABLE_PATH = process.env.BROWSER_EXECUTABLE_PATH || undefined; // dev/testing only
const IMAGE_MAX_BYTES = 10 * 1024 * 1024;
const FULL_PAGE_MAX_HEIGHT = 6000; // px — a full-page screenshot is cut here
const SHOT_QUALITY = 70;           // JPEG
const STORAGE_DIR = process.env.BROWSER_STORAGE_DIR || '/data/sessions';
const DEFAULT_LOCALE = process.env.BROWSER_LOCALE || 'en-US';
const DOWNLOAD_DIR = process.env.BROWSER_DOWNLOAD_DIR || path.join(os.tmpdir(), 'dn-downloads');
const DOWNLOAD_MAX_BYTES = Math.max(1, parseInt(process.env.BROWSER_DOWNLOAD_MAX_MB || '100', 10)) * 1024 * 1024;
const DOWNLOAD_KEEP_MS = 60 * 60 * 1000; // files not picked up by the app within an hour are removed
const LOG_LIMIT = 300;                   // console / network entries kept per tab

// Uploads come as base64 in the action body.
app.use(express.json({ limit: `${Math.ceil(DOWNLOAD_MAX_BYTES * 1.4 / 1048576) + 1}mb` }));
const DEFAULT_TIMEZONE = process.env.BROWSER_TIMEZONE || process.env.TZ || 'UTC';
const PERSIST = !/^(0|false|no)$/i.test(process.env.BROWSER_PERSIST_SESSIONS || 'true');

// Service-level network policy — deliberately NOT per preset, so an agent
// that can edit its own preset can't open the internal network for itself.
const netGuard = createNetGuard({
    allowPrivate: /^(1|true|yes)$/i.test(process.env.BROWSER_ALLOW_PRIVATE_NETWORK || ''),
    privateAllowlist: (process.env.BROWSER_PRIVATE_ALLOWLIST || '').split(',').map(x => x.trim()).filter(Boolean),
});

// ── Shared browser ───────────────────────────────────────────────────────────
//
// One Chromium process; each session is a BrowserContext in it — the same
// isolation (cookies, storage, cache) at a fraction of the memory of a
// browser per session.

let browserPromise = null;
let fallbackProxy = null;

/**
 * How the browser presents itself. Playwright's Chromium says "HeadlessChrome"
 * and, with a fixed userAgent string, its UA and client hints disagreed
 * (UA "Chrome/120", Sec-CH-UA the real version) — the first thing bot
 * checks compare. So the identity is derived from the actual version once
 * per launch, and applied consistently: UA string, Sec-CH-UA headers and
 * navigator.userAgentData.
 *
 * @type {{ userAgent: string, metadata: object } | null}
 */
let identity = null;

async function readIdentity(browser) {
    const full = browser.version();               // e.g. "147.0.7727.15"
    const major = full.split('.')[0];
    let grease = { brand: 'Not.A/Brand', version: '24' };
    const probe = await browser.newPage();         // about:blank, no network
    try {
        const brands = await probe.evaluate(() => navigator.userAgentData?.brands || []);
        const g = brands.find(b => !/chrom/i.test(b.brand));
        if (g) grease = g;
    } catch (_) {
    } finally {
        await probe.close().catch(() => { });
    }
    const brands = [grease, { brand: 'Chromium', version: major }, { brand: 'Google Chrome', version: major }];
    const fullVersionList = [
        { brand: grease.brand, version: grease.version + '.0.0.0' },
        { brand: 'Chromium', version: full },
        { brand: 'Google Chrome', version: full },
    ];
    return {
        userAgent: `Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/${major}.0.0.0 Safari/537.36`,
        metadata: {
            brands, fullVersionList, fullVersion: full,
            platform: 'Linux', platformVersion: '', architecture: 'x86', bitness: '64', model: '', mobile: false,
        },
    };
}

/**
 * Apply the identity to a page (headers and navigator) before it loads
 * anything of its own.
 */
async function applyIdentity(page, locale) {
    if (!identity) return;
    try {
        const cdp = await page.context().newCDPSession(page);
        await cdp.send('Network.setUserAgentOverride', {
            userAgent: identity.userAgent,
            acceptLanguage: acceptLanguage(locale),
            platform: 'Linux x86_64',
            userAgentMetadata: identity.metadata,
        });
    } catch (err) {
        console.warn('[identity] could not apply to a page:', err.message);
    }
}

function validTimezone(tz) {
    try {
        new Intl.DateTimeFormat('en', { timeZone: tz });
        return tz;
    } catch (_) {
        console.warn(`[identity] unknown timezone "${tz}", using UTC`);
        return 'UTC';
    }
}

/**
 * "uk-UA" → "uk-UA,uk,en". Chromium adds the q-weights itself.
 */
function acceptLanguage(locale) {
    const l = String(locale || DEFAULT_LOCALE);
    return [...new Set([l, l.split('-')[0], 'en'].filter(Boolean))].join(',');
}

/**
 * The shared browser, (re)launched on demand.
 *
 * Its launch-level proxy is a guard proxy too: every context gets its own
 * proxy, but should one ever be created without, it is still fail-closed.
 *
 * @returns {Promise<import('playwright').Browser>}
 */
async function getBrowser() {
    if (browserPromise) {
        const b = await browserPromise.catch(() => null);
        if (b && b.isConnected()) return b;
        browserPromise = null;
    }

    browserPromise = (async () => {
        if (!fallbackProxy) fallbackProxy = await startGuardProxy(netGuard);
        const browser = await chromium.launch({
            headless: true,
            executablePath: EXECUTABLE_PATH,
            args: [
                '--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage',
                // navigator.webdriver = false, like a browser a person uses
                '--disable-blink-features=AutomationControlled',
            ],
            ignoreDefaultArgs: ['--enable-automation'],
            proxy: { server: fallbackProxy.url, bypass: '<-loopback>' },
            // We save every session on shutdown first, then close the browser
            // ourselves — Playwright must not kill it on the same signal.
            handleSIGTERM: false,
            handleSIGINT: false,
            handleSIGHUP: false,
        });
        browser.on('disconnected', () => {
            console.log('[browser] disconnected — sessions will be restored from storage on next use');
            browserPromise = null;
            for (const s of sessions.values()) {
                if (s.browser === browser) s.dead = true;
            }
        });
        identity = await readIdentity(browser);
        console.log(`[browser] launched, presenting as ${identity.userAgent}`);
        return browser;
    })();

    try {
        return await browserPromise;
    } catch (err) {
        browserPromise = null;
        throw err;
    }
}

// ── Persistent sessions ──────────────────────────────────────────────────────
//
// Cookies, localStorage and IndexedDB of a session are saved after every
// action and on TTL/eviction/shutdown, so logins survive a service restart
// (a power cut, a redeploy). `close` forgets them on purpose — it is the
// agent's "log out of everything".

const safeId = (id) => String(id).replace(/[^a-zA-Z0-9_-]/g, '_').slice(0, 120);
const statePath = (id) => path.join(STORAGE_DIR, safeId(id) + '.json');
const metaPath = (id) => path.join(STORAGE_DIR, safeId(id) + '.meta.json');

let persistReady = null;
async function ensureStorageDir() {
    if (!PERSIST) return false;
    if (persistReady === null) {
        persistReady = fs.mkdir(STORAGE_DIR, { recursive: true, mode: 0o700 })
            .then(() => fs.access(STORAGE_DIR, fs.constants.W_OK))
            .then(() => true)
            .catch((err) => {
                console.warn(`[storage] ${STORAGE_DIR} not writable, sessions won't persist: ${err.message}`);
                return false;
            });
    }
    return persistReady;
}

async function writeAtomic(file, data) {
    const tmp = file + '.tmp';
    await fs.writeFile(tmp, data, { mode: 0o600 });
    await fs.rename(tmp, file);
}

/**
 * Save a session's storage and where it was.
 *
 * @param {string} sessionId
 * @param {Session} session
 */
async function saveSession(sessionId, session) {
    if (!(await ensureStorageDir()) || !session?.context || session.dead) return;
    try {
        const state = await session.context.storageState({ indexedDB: true });
        await writeAtomic(statePath(sessionId), JSON.stringify(state));
        const url = session.page && !session.page.isClosed() ? session.page.url() : '';
        const meta = { url: /^https?:/.test(url) ? url : '', savedAt: new Date().toISOString() };
        await writeAtomic(metaPath(sessionId), JSON.stringify(meta));
    } catch (err) {
        console.warn(`[storage] save failed for ${sessionId}: ${err.message}`);
    }
}

async function loadSession(sessionId) {
    if (!(await ensureStorageDir())) return { state: undefined, url: '' };
    let state;
    let url = '';
    try {
        state = JSON.parse(await fs.readFile(statePath(sessionId), 'utf8'));
    } catch (_) { }
    try {
        url = JSON.parse(await fs.readFile(metaPath(sessionId), 'utf8')).url || '';
    } catch (_) { }
    return { state, url };
}

async function forgetSession(sessionId) {
    await fs.rm(statePath(sessionId), { force: true }).catch(() => { });
    await fs.rm(metaPath(sessionId), { force: true }).catch(() => { });
}

// ── Session storage ──────────────────────────────────────────────────────────

/**
 * @typedef {Object} Session
 * @property {import('playwright').Browser} browser
 * @property {import('playwright').BrowserContext} context
 * @property {import('playwright').Page} page    // the active tab
 * @property {number} lastUsed
 * @property {boolean} dead                       // the browser went away under it
 * @property {{ allowedDomains: string[], blockedDomains: string[] }} policy  // preset domain policy, refreshed on every action
 * @property {Array<{ host: string, reason: string }>} blocked              // hosts refused during the current action
 * @property {{ url: string, close: () => Promise<void> }} proxy           // per-context guard proxy
 * @property {string} restoreUrl                  // page to reopen after a restore, once
 * @property {boolean} tabOpened                  // a new tab opened during the current action
 */

/**
 * @type {Map<string, Session>}
 */
const sessions = new Map();

/**
 * In-flight session creation locks. Prevents a race where two concurrent
 * requests for the same sessionId both miss the cache and each build a
 * context (leaking one). Keyed by sessionId → Promise<Session>.
 *
 * @type {Map<string, Promise<Session>>}
 */
const creating = new Map();

/**
 * Per-session action queue: actions of one session run one at a time, so
 * two calls never fight over the same page (and TTL cleanup never closes a
 * session mid-action).
 *
 * @type {Map<string, Promise<unknown>>}
 */
const locks = new Map();

function runExclusive(sessionId, fn) {
    const prev = locks.get(sessionId) || Promise.resolve();
    const run = prev.catch(() => { }).then(fn);
    const tail = run.catch(() => { });
    locks.set(sessionId, tail);
    tail.then(() => {
        if (locks.get(sessionId) === tail) locks.delete(sessionId);
    });
    return run;
}

/**
 * Whether a session is alive and usable. A closed active tab is replaced
 * by the last remaining one.
 *
 * @param {Session} session
 * @returns {boolean}
 */
function isSessionAlive(session) {
    if (!session || session.dead || !session.browser?.isConnected() || !session.context) return false;
    if (session.page && !session.page.isClosed()) return true;
    const pages = session.context.pages();
    if (!pages.length) return false;
    session.page = pages[pages.length - 1];
    return true;
}

/**
 * Get or create a browser session for given sessionId.
 *
 * @param {string} sessionId
 * @returns {Promise<Session>}
 */
async function getSession(sessionId, wanted = {}) {
    // Live session in cache → reuse
    if (sessions.has(sessionId)) {
        const session = sessions.get(sessionId);
        if (isSessionAlive(session)) {
            session.lastUsed = Date.now();
            return session;
        }
        // Dead session (crashed browser / all tabs closed) → rebuild from storage
        console.log(`[session] stale session detected, recreating: ${sessionId}`);
        await closeSession(sessionId, { save: !session.dead });
    }

    // Creation already in flight for this id → await the same promise
    if (creating.has(sessionId)) {
        const session = await creating.get(sessionId);
        session.lastUsed = Date.now();
        return session;
    }

    const promise = createSession(sessionId, wanted);
    creating.set(sessionId, promise);
    try {
        return await promise;
    } finally {
        creating.delete(sessionId);
    }
}

/**
 * Build a session: a context in the shared browser, restored from storage
 * when there is one.
 *
 * @param {string} sessionId
 * @returns {Promise<Session>}
 */
async function createSession(sessionId, wanted = {}) {
    if (sessions.size >= MAX_SESSIONS) {
        await evictOldestSession();
    }

    const session = {
        browser: null, context: null, page: null, lastUsed: Date.now(),
        dead: false,
        policy: { allowedDomains: [], blockedDomains: [] },
        options: {},
        blocked: [],
        nav: null,
        textCursor: 0,
        proxy: null,
        restoreUrl: '',
        tabOpened: false,
        quietPages: 0,
        downloads: new Map(),     // id → { id, name, file, size, at }
        pendingDownloads: new Set(),
        newDownloads: [],         // finished during the current action
    };

    // All traffic of this context goes through its own guard proxy (so blocks
    // are reported to this session). "<-loopback>" removes Chromium's implicit
    // proxy bypass for localhost, which would otherwise let a page reach this
    // service's own API and other sessions' proxies.
    session.proxy = await startGuardProxy(netGuard, {
        onBlock: (info) => session.blocked.push(info),
    });

    session.id = sessionId;
    const browser = await getBrowser();
    const saved = await loadSession(sessionId);
    session.locale = wanted.locale || DEFAULT_LOCALE;
    session.timezone = wanted.timezone || DEFAULT_TIMEZONE;

    let context;
    try {
        context = await browser.newContext({
            acceptDownloads: true,
            userAgent: identity?.userAgent,
            viewport: { width: 1280, height: 720 },
            locale: session.locale,
            timezoneId: validTimezone(session.timezone),
            proxy: { server: session.proxy.url, bypass: '<-loopback>' },
            storageState: saved.state,
        });
    } catch (err) {
        await session.proxy.close().catch(() => { });
        throw err;
    }

    // Preset domain policy on top-level navigations (clicks, submits, popups
    // included). Subresources are not filtered, so CDNs keep working.
    await context.route('**/*', (route, request) => {
        let topLevel = false;
        try {
            topLevel = request.isNavigationRequest() && request.frame().parentFrame() === null;
        } catch (_) { }
        if (topLevel) {
            const reason = netGuard.checkPolicy(request.url(), session.policy);
            if (reason) {
                session.blocked.push({ host: hostOf(request.url()), reason });
                return route.abort('blockedbyclient');
            }
        }
        return route.continue();
    });

    // New tabs / popups (OAuth "Sign in with…", target=_blank) become the
    // active tab; the agent is told, and can go back with `tab`.
    context.on('page', (newPage) => {
        if (session.quietPages > 0) {
            // A helper tab of ours (look fetching an original image) — not the agent's.
            session.quietPages--;
            return;
        }
        console.log(`[session] new tab opened in ${sessionId}, switching active page`);
        applyIdentity(newPage, session.locale);
        bindPage(session, newPage);
        session.page = newPage;
        session.tabOpened = true;
    });

    const page = await context.newPage();
    await applyIdentity(page, session.locale);
    bindPage(session, page);

    // context.newPage() fires 'page' too — that one isn't news for the agent.
    session.tabOpened = false;

    Object.assign(session, { browser, context, page, restoreUrl: saved.url || '' });
    sessions.set(sessionId, session);

    console.log(`[session] created: ${sessionId}${saved.state ? ' (restored)' : ''} (total: ${sessions.size})`);

    return session;
}

/**
 * Close and remove a session.
 *
 * @param {string} sessionId
 * @param {{ save?: boolean, forget?: boolean }} [opts]
 *        save   — keep its storage for next time (TTL, eviction, shutdown)
 *        forget — delete stored logins (the agent's `close`)
 */
async function closeSession(sessionId, opts = {}) {
    const session = sessions.get(sessionId);

    if (session) {
        if (opts.save && !opts.forget) await saveSession(sessionId, session);
        try {
            await session.context?.close();
        } catch (_) { }
        try {
            await session.proxy?.close();
        } catch (_) { }
        for (const e of session.downloads?.values() || []) await fs.rm(e.file, { force: true }).catch(() => { });
        sessions.delete(sessionId);
        console.log(`[session] closed: ${sessionId} (total: ${sessions.size})`);
    }

    if (opts.forget) await forgetSession(sessionId);
}

/**
 * Evict the session that was used least recently.
 */
async function evictOldestSession() {
    let oldest = null;
    let oldestTime = Infinity;

    for (const [id, session] of sessions.entries()) {
        if (session.lastUsed < oldestTime && !locks.has(id)) {
            oldestTime = session.lastUsed;
            oldest = id;
        }
    }

    if (oldest) {
        console.log(`[session] evicting oldest: ${oldest}`);
        await closeSession(oldest, { save: true });
    }
}

// TTL cleanup — runs every minute. Storage is kept: the next action of that
// preset reopens the context with its logins.
setInterval(async () => {
    const now = Date.now();
    for (const [id, session] of sessions.entries()) {
        if (now - session.lastUsed > SESSION_TTL) {
            console.log(`[session] TTL expired: ${id}`);
            await runExclusive(id, () => closeSession(id, { save: true }));
        }
    }
}, 60_000);

// ── Tabs ─────────────────────────────────────────────────────────────────────

function tabsOf(session) {
    const pages = session.context.pages();
    return pages.map((p, i) => ({
        index: i + 1,
        url: p.url(),
        active: p === session.page,
    }));
}

// ── Policy helpers ───────────────────────────────────────────────────────────

function hostOf(url) {
    try { return new URL(url).hostname; } catch (_) { return String(url); }
}

/**
 * Route handlers don't see redirect hops. If the main frame ended up on a
 * domain the preset policy forbids, leave it before the agent reads it.
 */
async function enforcePolicyOnLanding(session) {
    const page = session.page;
    if (!page || page.isClosed()) return;
    const url = page.url();
    const reason = netGuard.checkPolicy(url, session.policy);
    if (reason) {
        session.blocked.push({ host: hostOf(url), reason });
        await page.goto('about:blank').catch(() => { });
    }
}

function blockedSummary(session) {
    const seen = new Set();
    return session.blocked.filter(b => {
        const k = b.host + '|' + b.reason;
        if (seen.has(k)) return false;
        seen.add(k);
        return true;
    });
}

// ── Snapshot ─────────────────────────────────────────────────────────────────

/** page → session, so helpers can reach per-session state (popups included). */
const pageSessions = new WeakMap();

const pageLogs = new WeakMap();

function pushLog(list, entry) {
    list.push(entry);
    if (list.length > LOG_LIMIT) list.splice(0, list.length - LOG_LIMIT);
}

function logsOf(page) {
    let l = pageLogs.get(page);
    if (!l) {
        l = { console: [], network: [], navStart: 0 };
        pageLogs.set(page, l);
    }
    return l;
}

function bindPage(session, page) {
    // context.on('page') also fires for pages we open ourselves — bind once.
    if (pageSessions.has(page)) return;
    pageSessions.set(page, session);
    const logs = logsOf(page);
    // Like DevTools without "preserve log": show what belongs to the current page.
    page.on('request', (req) => {
        try {
            if (req.isNavigationRequest() && req.frame() === page.mainFrame()) logs.navStart = Date.now();
        } catch (_) { }
    });
    page.on('console', (msg) => {
        const loc = msg.location();
        pushLog(logs.console, {
            at: Date.now(), type: msg.type(), text: String(msg.text()).slice(0, 1000),
            where: loc?.url ? `${loc.url.split('?')[0]}:${loc.lineNumber ?? ''}` : '',
        });
    });
    page.on('pageerror', (err) => {
        pushLog(logs.console, { at: Date.now(), type: 'pageerror', text: String(err?.message || err).slice(0, 1000), where: '' });
    });
    page.on('requestfinished', async (req) => {
        const resp = await req.response().catch(() => null);
        pushLog(logs.network, {
            at: Date.now(), method: req.method(), type: req.resourceType(), url: req.url(),
            status: resp ? resp.status() : null,
        });
    });
    page.on('requestfailed', (req) => {
        const why = req.failure()?.errorText || 'failed';
        pushLog(logs.network, {
            at: Date.now(), method: req.method(), type: req.resourceType(), url: req.url(),
            status: null, failed: why.includes('BLOCKED_BY_CLIENT') || why.includes('TUNNEL') ? 'blocked by policy' : why,
        });
    });
    page.on('download', (d) => trackDownload(session, d));
    page.on('close', () => {
        if (session.page === page) {
            const pages = session.context?.pages() || [];
            session.page = pages.length ? pages[pages.length - 1] : null;
        }
    });
    page.on('response', (resp) => {
        try {
            const req = resp.request();
            if (req.isNavigationRequest() && resp.frame() === page.mainFrame()) {
                session.nav = { url: resp.url(), status: resp.status() };
            }
        } catch (_) { }
    });
}

/**
 * Limits for this session: per-preset values sent by the app, env defaults.
 */
function limitsOf(session) {
    const o = session?.options || {};
    const int = (v, d, lo, hi) => {
        const n = parseInt(v, 10);
        return Number.isFinite(n) ? Math.min(hi, Math.max(lo, n)) : d;
    };
    return {
        textLimit: int(o.textLimit, SNAPSHOT_TEXT_LIMIT, 500, 50000),
        linksLimit: int(o.linksLimit, SNAPSHOT_LINKS_LIMIT, 5, 300),
        buttonsLimit: 25,
        inputsLimit: 25,
        imagesLimit: 10,
    };
}

/**
 * Build a snapshot payload bundled with page title/url/status.
 *
 * @param {import('playwright').Page} page
 * @param {{ textOffset?: number|null, textOnly?: boolean }} [opts]
 * @returns {Promise<object>}
 */
async function snapshotWithMeta(page, opts = {}) {
    const session = pageSessions.get(page);
    const args = {
        ...limitsOf(session),
        textOffset: opts.textOffset ?? null,
        textOnly: !!opts.textOnly,
    };

    // A page that navigates while we read it (a late redirect, a submit that
    // lands a moment after the action) destroys the evaluation: wait for the
    // new page and read that one.
    let snapshot;
    for (let attempt = 0; ; attempt++) {
        try {
            snapshot = await page.evaluate(pageSnapshot, args);
            break;
        } catch (err) {
            if (attempt >= 2 || !/Execution context was destroyed|navigat/i.test(String(err?.message))) throw err;
            await page.waitForLoadState('domcontentloaded', { timeout: 10000 }).catch(() => { });
        }
    }
    const title = await page.title().catch(() => '');
    const url = page.url();

    if (session) session.textCursor = snapshot.textEnd;

    const status = session?.nav && session.nav.url === url ? session.nav.status : null;
    const pages = session?.context ? session.context.pages() : [page];
    const tabs = pages.length > 1 ? { tabCount: pages.length, tabActive: pages.indexOf(page) + 1 } : {};
    return { title, url, ...(status ? { status } : {}), ...tabs, ...snapshot };
}

/** Our numbering attributes are not part of the page. */
const stripRefs = (html) => String(html).replace(/ data-dn-ref="\d+"/g, '');

// ── Downloads ────────────────────────────────────────────────────────────────
//
// A download (a click on "Download", a Content-Disposition: attachment, the
// download action) is saved here, inside this container, and reported with
// the action that caused it. The app then fetches it over GET /download and
// puts it where the preset wants it (sandbox or documents); fetching removes
// it here. Nothing here is reachable from pages: the network guard keeps the
// browser away from this service.

const sanitizeName = (name) => {
    const base = path.basename(String(name || 'download')).replace(/[\u0000-\u001f<>:"/\\|?*]+/g, '_').trim();
    return (base || 'download').slice(0, 180);
};

async function downloadDir(session) {
    const dir = path.join(DOWNLOAD_DIR, safeId(session.id || 'session'));
    await fs.mkdir(dir, { recursive: true, mode: 0o700 });
    return dir;
}

async function registerFile(session, name, writeTo) {
    const id = 'd' + crypto.randomBytes(4).toString('hex');
    const file = path.join(await downloadDir(session), id);
    await writeTo(file);
    const { size } = await fs.stat(file);
    if (size > DOWNLOAD_MAX_BYTES) {
        await fs.rm(file, { force: true });
        throw new Error(`the file is larger than the ${Math.round(DOWNLOAD_MAX_BYTES / 1048576)} MB limit`);
    }
    const entry = { id, name: sanitizeName(name), file, size, at: Date.now() };
    session.downloads.set(id, entry);
    session.newDownloads.push({ id, name: entry.name, size });
    return entry;
}

function trackDownload(session, download) {
    const p = (async () => {
        try {
            await registerFile(session, download.suggestedFilename(), (file) => download.saveAs(file));
        } catch (err) {
            session.newDownloads.push({ error: `${sanitizeName(download.suggestedFilename())}: ${err.message}` });
        }
    })();
    session.pendingDownloads.add(p);
    p.finally(() => session.pendingDownloads.delete(p));
}

/** Wait (bounded) for downloads an action started. */
async function settleDownloads(session, ms = 60000) {
    if (!session.pendingDownloads.size) return;
    await Promise.race([
        Promise.allSettled([...session.pendingDownloads]),
        new Promise(r => setTimeout(r, ms)),
    ]);
}

function nameFromResponse(resp, url) {
    const cd = resp.headers()['content-disposition'] || '';
    const m = cd.match(/filename\*=UTF-8''([^;]+)/i) || cd.match(/filename="?([^";]+)"?/i);
    if (m) {
        try { return decodeURIComponent(m[1]); } catch (_) { return m[1]; }
    }
    try {
        const last = decodeURIComponent(new URL(url).pathname.split('/').pop() || '');
        if (last) return last;
    } catch (_) { }
    const ext = { 'text/html': '.html', 'application/pdf': '.pdf', 'application/json': '.json', 'text/plain': '.txt' }[
        (resp.headers()['content-type'] || '').split(';')[0].trim()] || '';
    return 'download' + ext;
}

/**
 * Fetch a URL as a file with the session's own request context: its cookies,
 * its guard proxy (private networks stay closed). Unlike a tab, it gets the
 * bytes the server sent — a PDF stays a PDF instead of the viewer's page.
 * Redirects are followed by hand so each hop meets the domain policy too.
 */
async function downloadUrl(session, url) {
    let current = url;
    for (let hop = 0; hop < 10; hop++) {
        const reason = netGuard.checkPolicy(current, session.policy);
        if (reason) throw new Error(`blocked by policy: ${hostOf(current)} — ${reason}`);

        const resp = await session.context.request.get(current, {
            maxRedirects: 0,
            timeout: 120000,
            failOnStatusCode: false,
            headers: { 'Accept-Language': acceptLanguage(session.locale) },
        });

        const status = resp.status();
        if (status >= 300 && status < 400 && resp.headers()['location']) {
            current = new URL(resp.headers()['location'], current).href;
            await resp.dispose();
            continue;
        }
        if (resp.headers()['x-dn-blocked'] || (status === 403 && /Blocked by the browser network policy/.test(
            (await resp.text().catch(() => '')).slice(0, 200)))) {
            throw new Error(`blocked by network policy: ${hostOf(current)}`);
        }
        if (status >= 400) throw new Error(`the server answered HTTP ${status}`);

        const len = parseInt(resp.headers()['content-length'] || '0', 10);
        if (len > DOWNLOAD_MAX_BYTES) {
            throw new Error(`the file is larger than the ${Math.round(DOWNLOAD_MAX_BYTES / 1048576)} MB limit`);
        }
        const body = await resp.body();
        return await registerFile(session, nameFromResponse(resp, current), (file) => fs.writeFile(file, body, { mode: 0o600 }));
    }
    throw new Error('too many redirects');
}

// Remove files nobody picked up.
setInterval(async () => {
    const now = Date.now();
    for (const s of sessions.values()) {
        for (const [id, e] of s.downloads) {
            if (now - e.at > DOWNLOAD_KEEP_MS) {
                await fs.rm(e.file, { force: true }).catch(() => { });
                s.downloads.delete(id);
            }
        }
    }
}, 10 * 60_000);

// ── Screenshots ──────────────────────────────────────────────────────────────

/**
 * Take a screenshot of the page, with the numbers of the latest snapshot
 * drawn on (marks), as JPEG.
 *
 * @param {import('playwright').Page} page
 * @param {{ full?: boolean, marks?: boolean }} opts
 * @returns {Promise<{ mime: string, base64: string, bytes: number, kind: string, marks: number }>}
 */
async function captureShot(page, { full = false, marks = true } = {}) {
    let drawn = 0;
    if (marks) drawn = await page.evaluate(drawMarks, { fullPage: full }).catch(() => 0);
    try {
        let buf;
        if (full) {
            const { w, h } = await page.evaluate(() => ({
                w: document.documentElement.clientWidth || window.innerWidth,
                h: document.documentElement.scrollHeight,
            }));
            buf = await page.screenshot({
                type: 'jpeg', quality: SHOT_QUALITY, fullPage: true,
                clip: { x: 0, y: 0, width: w, height: Math.min(h, FULL_PAGE_MAX_HEIGHT) },
                timeout: 20000,
            });
        } else {
            buf = await page.screenshot({ type: 'jpeg', quality: SHOT_QUALITY, timeout: 15000 });
        }
        return { mime: 'image/jpeg', base64: buf.toString('base64'), bytes: buf.length, kind: full ? 'full' : 'viewport', marks: drawn };
    } finally {
        if (marks) await page.evaluate(removeMarks).catch(() => { });
    }
}

/**
 * The original file of an <img>, fetched in a helper tab of the same
 * session: same cookies, same network guard and domain policy.
 *
 * @returns {Promise<{ mime: string, base64: string, bytes: number } | null>}
 */
async function fetchOriginalImage(session, src) {
    session.quietPages++;
    const tmp = await session.context.newPage();
    await applyIdentity(tmp, session.locale);
    try {
        const resp = await tmp.goto(src, { waitUntil: 'commit', timeout: 15000 });
        if (!resp || !resp.ok()) return null;
        const mime = (resp.headers()['content-type'] || '').split(';')[0].trim().toLowerCase();
        if (!mime.startsWith('image/') || mime === 'image/svg+xml') return null;
        const body = await resp.body();
        if (!body.length || body.length > IMAGE_MAX_BYTES) return null;
        return { mime, base64: body.toString('base64'), bytes: body.length };
    } catch (_) {
        return null;
    } finally {
        await tmp.close().catch(() => { });
    }
}

// ── Search like a person ──────────────────────────────────────────────────────

/**
 * Search engines answer a bare "?q=" URL from a fresh automated browser with
 * a captcha. A person opens the engine, types, presses Enter — and keeps its
 * cookies (consent, preferences), which the persistent session now does too.
 */
const ENGINES = {
    google: { label: 'Google', home: 'https://www.google.com/', box: ['textarea[name=q]', 'input[name=q]'] },
    bing: { label: 'Bing', home: 'https://www.bing.com/', box: ['#sb_form_q', 'textarea[name=q]', 'input[name=q]'] },
    duckduckgo: { label: 'DuckDuckGo', home: 'https://duckduckgo.com/', box: ['#searchbox_input', 'input[name=q]'] },
    brave: { label: 'Brave', home: 'https://search.brave.com/', box: ['#searchbox', 'input[name=q]', 'textarea[name=q]'] },
};
const GENERIC_SEARCH_BOX = [
    'input[type=search]', '[role=searchbox]', 'textarea[name=q]', 'input[name=q]',
    'input[name=query]', 'input[name=search]', 'input[name=s]', '[role=combobox]',
];

const pause = (min, max) => new Promise(r => setTimeout(r, min + Math.floor(Math.random() * (max - min))));

async function findSearchBox(page, selectors) {
    for (const sel of selectors) {
        const loc = page.locator(sel).filter({ visible: true }).first();
        if (await loc.count().catch(() => 0)) return loc;
    }
    return null;
}

// ── Selector resolution (numbered handle OR raw selector/text) ────────────────

/**
 * Resolve the agent's target argument into a Playwright Locator.
 *
 * Rules:
 *   - pure integer ("3")        → [data-dn-ref="3"]   (numbered handle)
 *   - "text=..."                → Playwright text engine
 *   - anything else             → treated as a CSS selector, with a
 *                                 visible-text fallback if the CSS match fails
 *
 * @param {import('playwright').Page} page
 * @param {string} target
 * @returns {{ locator: import('playwright').Locator, kind: string }}
 */
function resolveTarget(page, target) {
    const t = String(target).trim();

    if (/^\d+$/.test(t)) {
        return { locator: page.locator(`[data-dn-ref="${t}"]`), kind: 'ref' };
    }

    if (t.startsWith('text=')) {
        return { locator: page.getByText(t.slice(5), { exact: false }).first(), kind: 'text' };
    }

    return { locator: page.locator(t).first(), kind: 'css' };
}

// ── Action handlers ──────────────────────────────────────────────────────────

/**
 * Each handler returns a plain object. Mutating actions (click, press, back,
 * type+submit) attach a fresh snapshot so the agent sees the consequence of
 * the action in the same cycle instead of having to call snapshot separately.
 *
 * @type {Record<string, (page: import('playwright').Page, args: object, sessionId: string) => Promise<object>>}
 */
const actions = {

    /**
     * Open a URL and return a full snapshot.
     */
    async open(page, { url, timeout = 30000 }, _sessionId, session) {
        if (!url) throw new Error('url is required');

        let scheme;
        try { scheme = new URL(url).protocol; } catch (_) { throw new Error('invalid URL'); }
        if (!['http:', 'https:'].includes(scheme)) {
            throw new Error(`only http and https pages can be opened (got ${scheme})`);
        }

        let response;
        try {
            response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout });
        } catch (err) {
            const b = session.blocked[0];
            if (b) throw new Error(`blocked by network policy: ${b.host} — ${b.reason}`);
            throw err;
        }
        // Let JS-heavy pages settle; networkidle is best-effort (don't hang forever).
        await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => { });

        const result = await snapshotWithMeta(page);

        // A direct image link: hand the bytes back so the app doesn't have to
        // download the URL again itself (outside this guard, without cookies).
        const mime = (response?.headers()['content-type'] || '').split(';')[0].trim().toLowerCase();
        if (response && mime.startsWith('image/')) {
            const body = await response.body().catch(() => null);
            if (body && body.length > 0 && body.length <= IMAGE_MAX_BYTES) {
                result.image = { mime, base64: body.toString('base64'), bytes: body.length };
            } else if (body) {
                result.image = { mime, tooLarge: true, bytes: body.length };
            }
        }

        return result;
    },

    /**
     * Search: open the engine's page (unless already on it), type the query
     * into its search box with human pauses, press Enter, show the results.
     * `home` is a custom search page (any site with a search box).
     */
    async search(page, { query, engine = 'google', home, timeout = 30000 }) {
        const q = String(query || '').trim();
        if (!q) throw new Error('query is required');

        const e = ENGINES[engine] || ENGINES.google;
        const url = home || e.home;
        const label = home ? hostOf(home) : e.label;

        if (hostOf(page.url()) !== hostOf(url)) {
            await page.goto(url, { waitUntil: 'domcontentloaded', timeout });
            await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => { });
        }

        const selectors = [...(home ? [] : e.box), ...GENERIC_SEARCH_BOX];
        let box = await findSearchBox(page, selectors);
        if (!box && page.url() !== url) {
            // On the engine's site, but a page without the box (results of an
            // old search, settings…): start from its home page.
            await page.goto(url, { waitUntil: 'domcontentloaded', timeout });
            await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => { });
            box = await findSearchBox(page, selectors);
        }
        if (!box) {
            return {
                searchFailed: `no search box on ${label}'s page — a consent dialog or a captcha may be in the way`,
                ...(await snapshotWithMeta(page)),
            };
        }

        try {
            await box.click({ timeout: 5000 });
        } catch (err) {
            if (String(err?.message).includes('intercepts pointer events')) {
                return {
                    searchFailed: `the search box on ${label} is covered — a dialog (often cookie consent) is open; answer it, then search again`,
                    ...(await snapshotWithMeta(page)),
                };
            }
            throw err;
        }
        await box.fill('');
        await pause(150, 400);
        await box.pressSequentially(q, { delay: 35 + Math.floor(Math.random() * 45) });
        await pause(250, 600);

        const before = page.url();
        const nav = page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 5000 }).catch(() => null);
        await page.keyboard.press('Enter');
        await nav;
        if (page.url() === before) {
            // Enter didn't go anywhere (a plain <textarea> takes it as a newline):
            // submit the box's form the way its button would.
            // The submit navigates away while evaluate returns — that is expected.
            await box.evaluate(el => {
                if (el.tagName === 'TEXTAREA') el.value = el.value.replace(/\n+$/, '');
                if (el.form) setTimeout(() => el.form.requestSubmit(), 0);
            }).catch(() => { });
            await page.waitForURL(u => u.toString() !== before, { timeout: 8000 }).catch(() => { });
            await page.waitForLoadState('domcontentloaded', { timeout: 10000 }).catch(() => { });
        }
        await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => { });

        return { searched: q, engine: label, ...(await snapshotWithMeta(page)) };
    },

    /**
     * Return a snapshot of the current page without navigation.
     */
    async snapshot(page) {
        return await snapshotWithMeta(page);
    },

    /**
     * Click an element by numbered handle, CSS selector, or visible text.
     * Returns a fresh snapshot of the resulting page state.
     */
    async click(page, { selector, timeout = 10000 }) {
        if (!selector) throw new Error('selector is required');

        const { locator, kind } = resolveTarget(page, selector);

        try {
            await locator.click({ timeout });
        } catch (err) {
            const msg = String(err && err.message || '');

            // Element found but something is on top of it (modal/overlay/sticky
            // bar). Don't dump Playwright's 20-line log at the agent — give it a
            // short, actionable reason and a fresh snapshot so it can see the
            // dialog and decide to act inside it or close it.
            if (msg.includes('intercepts pointer events')) {
                const snap = await snapshotWithMeta(page);
                return {
                    clickBlocked: selector,
                    reason: 'Another element (likely a modal dialog or overlay) is on top, '
                        + 'so this element can\'t be clicked right now. '
                        + (snap.modalOpen
                            ? 'A dialog is open — act on the elements inside it, or close it first.'
                            : 'Close the overlay or scroll, then try again.'),
                    ...snap,
                };
            }

            // CSS/ref miss → last-ditch visible-text match
            if (kind === 'css') {
                await page.getByText(selector, { exact: false }).first().click({ timeout });
            } else {
                throw err;
            }
        }

        await page.waitForLoadState('domcontentloaded', { timeout: 8000 }).catch(() => { });
        await page.waitForTimeout(400);

        return { clicked: selector, ...(await snapshotWithMeta(page)) };
    },

    /**
     * Type text into an input field (by handle/selector/text).
     *
     * Uses real key events (pressSequentially) rather than a bulk value set,
     * so React/Vue-controlled inputs and live-validating login forms actually
     * register the change. Optionally submits with Enter and returns a
     * snapshot of the result.
     */
    async type(page, { selector, text, delay = 25, timeout = 10000, submit = false }) {
        if (!selector) throw new Error('selector is required');
        if (text === undefined) throw new Error('text is required');

        const { locator } = resolveTarget(page, selector);

        const kind = await locator.evaluate(el => {
            const t = (el.getAttribute('type') || '').toLowerCase();
            if (el.tagName === 'SELECT') return 'select';
            if (el.tagName === 'INPUT' && (t === 'checkbox' || t === 'radio')) return 'toggle';
            return 'text';
        }, null, { timeout }).catch(() => 'text');
        if (kind === 'select') {
            return actions.select(page, { selector, value: text, timeout });
        }
        if (kind === 'toggle') {
            throw new Error('this is a checkbox/radio — use check or uncheck instead of type');
        }

        await locator.click({ timeout });
        const secret = await locator.evaluate(el =>
            (el.getAttribute('type') || '').toLowerCase() === 'password'
            || /one-time-code|current-password|new-password/.test(el.getAttribute('autocomplete') || '')
        ).catch(() => false);
        await locator.fill('');                          // clear existing value
        await locator.pressSequentially(text, { delay }); // emit keydown/input/keyup

        // Secrets are not repeated back to the agent.
        const typed = secret ? '••••••' : text;

        if (submit) {
            await page.keyboard.press('Enter');
            await page.waitForLoadState('domcontentloaded', { timeout: 8000 }).catch(() => { });
            await page.waitForTimeout(400);
            return { typed, secret, into: selector, submitted: true, ...(await snapshotWithMeta(page)) };
        }

        return { typed, secret, into: selector, submitted: false };
    },

    /**
     * Press a keyboard key (e.g. "Enter", "Tab", "Escape").
     * Returns a fresh snapshot since a keypress may change page state.
     */
    async press(page, { key }) {
        if (!key) throw new Error('key is required');

        await page.keyboard.press(key);
        await page.waitForLoadState('domcontentloaded', { timeout: 8000 }).catch(() => { });
        await page.waitForTimeout(300);

        return { pressed: key, ...(await snapshotWithMeta(page)) };
    },

    /**
     * Wait for a selector to appear.
     */
    async wait(page, { selector, timeout = 15000 }) {
        if (!selector) throw new Error('selector is required');
        const { locator } = resolveTarget(page, selector);
        await locator.waitFor({ timeout });
        return { appeared: selector };
    },

    /**
     * Scroll the page down by a given amount of pixels.
     * Returns a snapshot so the agent sees newly revealed content.
     */
    async scroll(page, { pixels = 500 }) {
        await page.evaluate((px) => window.scrollBy(0, px), pixels);
        await page.waitForTimeout(250);
        return { scrolled: pixels, ...(await snapshotWithMeta(page)) };
    },

    /**
     * Go back in browser history and return a snapshot.
     */
    async back(page, { timeout = 10000 }) {
        let resp;
        try {
            resp = await page.goBack({ timeout, waitUntil: 'domcontentloaded' });
        } catch (err) {
            // A slow page after going back is still a page we can read.
            if (!/timeout/i.test(String(err && err.message))) throw err;
        }
        await page.waitForTimeout(300);
        if (resp === null) {
            return { navigated: 'nowhere — no earlier page in this tab', ...(await snapshotWithMeta(page)) };
        }
        return { navigated: 'back', ...(await snapshotWithMeta(page)) };
    },

    /**
     * Read the page text further without moving: part N, or — without a
     * number — the text right after what was shown last.
     */
    async read(page, { part }, _sessionId, session) {
        const { textLimit } = limitsOf(session);
        const n = parseInt(part, 10);
        const offset = Number.isFinite(n) && n > 0 ? (n - 1) * textLimit : (session?.textCursor || 0);
        return await snapshotWithMeta(page, { textOffset: offset, textOnly: true });
    },

    /**
     * Find text like Ctrl+F: scroll the nth match into view and return a
     * snapshot from there, plus where else the text occurs.
     */
    async find(page, { query, nth = 1 }) {
        if (!query || !String(query).trim()) throw new Error('query is required');
        const n = Math.max(1, parseInt(nth, 10) || 1);
        const res = await page.evaluate(pageFind, { query: String(query).trim(), nth: n });
        await page.waitForTimeout(150);
        return {
            found: { query: String(query).trim(), nth: n, total: res.total, scrolled: res.found, snippets: res.snippets },
            ...(await snapshotWithMeta(page)),
        };
    },

    /**
     * Choose an option in a <select> by its visible text (or value).
     */
    async select(page, { selector, value, timeout = 10000 }) {
        if (!selector) throw new Error('selector is required');
        if (value === undefined || value === '') throw new Error('option is required');
        const { locator } = resolveTarget(page, selector);

        const wanted = String(value).split(/\s*;\s*/).filter(Boolean);
        try {
            await locator.selectOption(wanted.map(label => ({ label })), { timeout });
        } catch (_) {
            try {
                await locator.selectOption(wanted, { timeout });
            } catch (err) {
                const opts = await locator.evaluate(el => el.tagName === 'SELECT'
                    ? Array.from(el.options).map(o => o.text.trim()).slice(0, 30) : null).catch(() => null);
                if (!opts) throw new Error('this element is not a dropdown (select)');
                throw new Error(`no option "${value}". Options: ${opts.join(' | ')}`);
            }
        }
        await page.waitForLoadState('domcontentloaded', { timeout: 5000 }).catch(() => { });
        await page.waitForTimeout(300);
        return { selected: String(value), into: selector, ...(await snapshotWithMeta(page)) };
    },

    /**
     * Tick or untick a checkbox / switch / radio.
     */
    async check(page, { selector, checked = true, timeout = 10000 }) {
        if (!selector) throw new Error('selector is required');
        const { locator } = resolveTarget(page, selector);
        try {
            await locator.setChecked(!!checked, { timeout: Math.min(timeout, 4000) });
        } catch (err) {
            // Custom checkboxes: the real input is hidden, its label is clickable.
            const ok = await locator.evaluate((el, want) => {
                const label = el.labels && el.labels[0];
                if (!label || el.checked === want) return el.checked === want;
                label.click();
                return el.checked === want;
            }, !!checked).catch(() => false);
            if (!ok) throw err;
        }
        await page.waitForTimeout(250);
        return { toggled: checked ? 'checked' : 'unchecked', into: selector, ...(await snapshotWithMeta(page)) };
    },

    /**
     * Close this session (frees browser resources).
     */
    async close(_page, _args, sessionId) {
        await closeSession(sessionId, { forget: true });
        return { closed: true };
    },

    /**
     * Screenshot of the page — what is on screen, or the whole page (cut at
     * FULL_PAGE_MAX_HEIGHT) — with the snapshot's numbers drawn on, plus the
     * snapshot itself so picture and numbers match.
     */
    async screenshot(page, { full = false, marks = true }) {
        const snap = await snapshotWithMeta(page);
        const shot = await captureShot(page, { full: !!full, marks: marks !== false });
        return { shot, ...snap };
    },

    /**
     * Look at one element: for an <img> shown smaller than it is, its original
     * file; otherwise a screenshot of the element (canvas, chart, svg, any box).
     */
    async look(page, { selector }, _sessionId, session) {
        if (!selector) throw new Error('selector is required');
        const { locator } = resolveTarget(page, selector);

        const info = await locator.evaluate(el => {
            const r = el.getBoundingClientRect();
            return {
                tag: el.tagName,
                src: el.tagName === 'IMG' ? (el.currentSrc || el.src || '') : '',
                natural: el.tagName === 'IMG' ? el.naturalWidth || 0 : 0,
                width: r.width,
                label: (el.getAttribute('alt') || el.getAttribute('aria-label') || el.getAttribute('title')
                    || (el.innerText || '').trim()).replace(/\s+/g, ' ').slice(0, 80),
            };
        }, null, { timeout: 10000 });

        let shot = null;
        if (info.tag === 'IMG' && /^https?:/i.test(info.src) && info.natural > info.width * 1.3) {
            const orig = await fetchOriginalImage(session, info.src);
            if (orig) shot = { ...orig, kind: 'original' };
        }
        if (!shot) {
            await locator.scrollIntoViewIfNeeded({ timeout: 5000 }).catch(() => { });
            const buf = await locator.screenshot({ type: 'jpeg', quality: 80, timeout: 10000 });
            shot = { mime: 'image/jpeg', base64: buf.toString('base64'), bytes: buf.length, kind: 'element' };
        }

        return { looked: selector, lookLabel: info.label, shot };
    },

    // ── DevTools ─────────────────────────────────────────────────────────────

    /**
     * The page's HTML as the browser has it now (after scripts), in parts.
     */
    async source(page, { part = 1 }, _sessionId, session) {
        const size = Math.max(4000, limitsOf(session).textLimit * 2);
        const html = stripRefs(await page.content());
        const parts = Math.max(1, Math.ceil(html.length / size));
        const n = Math.min(parts, Math.max(1, parseInt(part, 10) || 1));
        return {
            devtools: 'source',
            body: html.slice((n - 1) * size, n * size),
            part: n, parts, total: html.length,
            title: await page.title().catch(() => ''), url: page.url(),
        };
    },

    /**
     * outerHTML of one element.
     */
    async html(page, { selector }, _sessionId, session) {
        if (!selector) throw new Error('selector is required');
        const { locator } = resolveTarget(page, selector);
        const size = Math.max(4000, limitsOf(session).textLimit * 2);
        const html = await locator.evaluate(el => {
            const c = el.cloneNode(true);
            c.removeAttribute?.('data-dn-ref');
            c.querySelectorAll?.('[data-dn-ref]').forEach(n => n.removeAttribute('data-dn-ref'));
            return c.outerHTML;
        }, null, { timeout: 10000 });
        return { devtools: 'html', target: selector, body: html.slice(0, size), total: html.length, part: 1, parts: html.length > size ? 2 : 1 };
    },

    /**
     * Console messages and uncaught errors of the active tab.
     */
    async console(page, { errorsOnly = false }) {
        const logs = logsOf(page);
        const list = logs.console.filter(e => e.at >= logs.navStart
            && (!errorsOnly || ['error', 'pageerror', 'warning'].includes(e.type)));
        return { devtools: 'console', entries: list.slice(-50), total: list.length };
    },

    /**
     * Requests of the active tab: method, type, status, URL. filter is a
     * substring of the URL, or "failed" / "xhr" / "doc".
     */
    async network(page, { filter = '' }) {
        const f = String(filter || '').trim().toLowerCase();
        const logs = logsOf(page);
        let list = logs.network.filter(e => e.at >= logs.navStart - 1000);
        if (f === 'failed') list = list.filter(e => e.failed || (e.status && e.status >= 400));
        else if (f === 'xhr') list = list.filter(e => ['xhr', 'fetch'].includes(e.type));
        else if (f === 'doc') list = list.filter(e => e.type === 'document');
        else if (f) list = list.filter(e => e.url.toLowerCase().includes(f));
        return { devtools: 'network', entries: list.slice(-50), total: list.length };
    },

    /**
     * Run JavaScript in the page — only when the preset allows it. An
     * expression returns its value; statements may `return`. Promises are
     * awaited. The value comes back as JSON (elements as their outerHTML).
     */
    async eval(page, { code }, _sessionId, session) {
        if (!session.options.allowEval) {
            throw new Error('eval is off for this preset (browser plugin setting "Allow JavaScript eval")');
        }
        const src = String(code || '').trim();
        if (!src) throw new Error('code is required');

        const wrap = (body) => `(async () => {
            const __v = await (async () => { ${body} })();
            const seen = new WeakSet();
            const out = JSON.stringify(__v, (k, v) => {
                if (v instanceof Element) return v.outerHTML.replace(/ data-dn-ref="\\d+"/g, '').slice(0, 2000);
                if (v instanceof NodeList || v instanceof HTMLCollection) return Array.from(v).map(n => n.outerHTML?.slice(0, 500));
                if (typeof v === 'function') return '[function]';
                if (v && typeof v === 'object') { if (seen.has(v)) return '[circular]'; seen.add(v); }
                return v;
            }, 2);
            return out === undefined ? 'undefined' : out;
        })()`;

        let value;
        try {
            value = await page.evaluate(wrap(`return (${src}
);`));
        } catch (err) {
            if (!/SyntaxError|Unexpected token|missing \)/i.test(String(err?.message))) throw err;
            value = await page.evaluate(wrap(src));
        }
        const text = String(value);
        return { devtools: 'eval', body: text.slice(0, 8000), total: text.length, part: 1, parts: text.length > 8000 ? 2 : 1 };
    },

    // ── Files ────────────────────────────────────────────────────────────────

    /**
     * Download a link/image (by number) or a URL into the session's
     * download area. The app picks it up from there.
     */
    async download(page, { selector, url }, _sessionId, session) {
        let target = url ? String(url) : '';
        let clickable = null;

        if (!target && selector) {
            const { locator } = resolveTarget(page, selector);
            const href = await locator.evaluate(el => el.href || el.currentSrc || el.src || el.getAttribute('href') || '',
                null, { timeout: 10000 });
            if (/^https?:/i.test(href)) target = href;
            else clickable = locator; // blob:/javascript:/a button — let the page start it
        }

        if (target) {
            if (!/^https?:/i.test(target)) throw new Error('only http(s) addresses can be downloaded');
            await downloadUrl(session, target);
        } else if (clickable) {
            const dl = page.waitForEvent('download', { timeout: 30000 }).catch(() => null);
            await clickable.click({ timeout: 10000 });
            if (!(await dl)) throw new Error('clicking it did not start a download');
        } else {
            throw new Error('give an element number or a URL');
        }
        await settleDownloads(session);
        return { downloadRequested: selector || target };
    },

    /**
     * Put files into a file field (by number) — or into the file dialog a
     * button opens. files: [{ name, mime, base64 }].
     */
    async upload(page, { selector, files = [] }) {
        if (!selector) throw new Error('selector is required');
        if (!Array.isArray(files) || !files.length) throw new Error('no file to upload');
        const payload = files.map(f => ({
            name: sanitizeName(f.name), mimeType: f.mime || 'application/octet-stream',
            buffer: Buffer.from(String(f.base64 || ''), 'base64'),
        }));
        const { locator } = resolveTarget(page, selector);
        const isFileInput = await locator.evaluate(el => el.tagName === 'INPUT' && el.type === 'file', null, { timeout: 10000 })
            .catch(() => false);

        if (isFileInput) {
            const multiple = await locator.evaluate(el => el.multiple).catch(() => true);
            if (payload.length > 1 && !multiple) throw new Error('this field takes one file');
            await locator.setInputFiles(payload, { timeout: 10000 });
        } else {
            const chooser = page.waitForEvent('filechooser', { timeout: 8000 }).catch(() => null);
            await locator.click({ timeout: 10000 });
            const fc = await chooser;
            if (!fc) throw new Error('this element is not a file field and did not open a file dialog');
            if (payload.length > 1 && !fc.isMultiple()) throw new Error('this field takes one file');
            await fc.setFiles(payload);
        }
        await page.waitForTimeout(400);
        return { uploaded: payload.map(p => p.name), into: selector, ...(await snapshotWithMeta(page)) };
    },

    /**
     * List the open tabs of this session.
     */
    async tabs(page, _args, _sessionId, session) {
        const list = await Promise.all(tabsOf(session).map(async (t, i) => ({
            ...t,
            title: await session.context.pages()[i].title().catch(() => ''),
        })));
        return { tabs: list };
    },

    /**
     * Switch to tab N, or close it: { index, close }.
     * Closing the active tab (or the given one) switches to the last remaining;
     * closing the only tab leaves an empty one.
     */
    async tab(page, { index, close = false }, _sessionId, session) {
        const pages = session.context.pages();
        const n = index === undefined || index === null || index === '' ? null : parseInt(index, 10);
        if (n !== null && (!Number.isFinite(n) || n < 1 || n > pages.length)) {
            throw new Error(`no tab ${index} — there ${pages.length === 1 ? 'is 1 tab' : `are ${pages.length} tabs`}`);
        }

        if (close) {
            const target = n === null ? session.page : pages[n - 1];
            const closedIndex = pages.indexOf(target) + 1;
            if (pages.length === 1) {
                const fresh = await session.context.newPage();
                await applyIdentity(fresh, session.locale);
                session.tabOpened = false;
                session.page = fresh;
            }
            await target.close();
            if (!session.page || session.page.isClosed()) {
                const left = session.context.pages();
                session.page = left[left.length - 1];
            }
            await session.page.bringToFront().catch(() => { });
            return { tabClosed: closedIndex, ...(await snapshotWithMeta(session.page)) };
        }

        if (n === null) throw new Error('which tab? give its number (tabs lists them)');
        session.page = pages[n - 1];
        await session.page.bringToFront().catch(() => { });
        return { tabSwitched: n, ...(await snapshotWithMeta(session.page)) };
    },

    /**
     * Health check — used by Laravel to verify the service is up.
     */
    async ping() {
        return { pong: true };
    },
};

// Actions that don't need a live browser page
const PAGELESS_ACTIONS = new Set(['ping', 'close']);

// Actions after which "auto" vision attaches a screenshot.
const AUTO_SHOT_ACTIONS = new Set(['open', 'search', 'click', 'type', 'press', 'scroll', 'back', 'select', 'check', 'find', 'tab']);

/**
 * Playwright errors carry a multi-line "Call log" with ANSI colours — noise
 * in the agent's context. Keep the first meaningful line.
 */
function agentError(err) {
    const msg = String(err && err.message || err || 'unknown error')
        .replace(/\u001b\[[0-9;]*m/g, '')
        .split('\nCall log:')[0]
        .split(/\n\s+at /)[0]          // a page's own stack trace (eval)
        .trim();
    return msg.replace(/^(locator|page|frame)\.\w+: /, '');
}

// ── HTTP API ─────────────────────────────────────────────────────────────────

/**
 * POST /action
 *
 * Body: { sessionId: string, action: string, args?: object }
 */
app.post('/action', async (req, res) => {
    const { sessionId, action, policy, options } = req.body;
    // PHP sends an empty array as []: an array's own methods (filter, find…)
    // must never be read as arguments.
    const raw = req.body.args;
    const args = raw && typeof raw === 'object' && !Array.isArray(raw) ? raw : {};

    if (!sessionId) return res.status(400).json({ ok: false, error: 'sessionId is required' });
    if (!action) return res.status(400).json({ ok: false, error: 'action is required' });

    const handler = Object.hasOwn(actions, action) ? actions[action] : null;
    if (!handler) return res.status(400).json({ ok: false, error: `Unknown action: ${action}` });

    // Typed text may be a password — log only its length.
    const logArgs = { ...args };
    if (typeof logArgs.text === 'string') logArgs.text = `<${logArgs.text.length} chars>`;
    console.log(`[action] ${sessionId} → ${action}`, Object.keys(logArgs).length ? logArgs : '');

    try {
        const result = await runExclusive(sessionId, () => runAction(sessionId, action, handler, args, policy, options));
        return res.json({ ok: true, ...result });
    } catch (err) {
        console.error(`[error] ${sessionId}/${action}:`, err.message);
        return res.json({ ok: false, error: agentError(err) });
    }
});

/**
 * One action of one session (runs under the session's lock).
 */
async function runAction(sessionId, action, handler, args, policy, options) {
    if (PAGELESS_ACTIONS.has(action)) {
        return await handler(null, args, sessionId, null);
    }

    const wanted = {
        locale: typeof options?.locale === 'string' && /^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/.test(options.locale) ? options.locale : '',
        timezone: typeof options?.timezone === 'string' ? options.timezone : '',
    };
    let session = await getSession(sessionId, wanted);

    // Locale/timezone are fixed when a context is made: rebuild it (logins kept)
    // when the preset asks for different ones.
    if ((wanted.locale && wanted.locale !== session.locale)
        || (wanted.timezone && wanted.timezone !== session.timezone)) {
        console.log(`[session] ${sessionId}: locale/timezone changed, reopening the context`);
        await closeSession(sessionId, { save: true });
        session = await getSession(sessionId, wanted);
        session.restoreQuiet = true; // a settings change, not a restart: nothing to tell the agent
    }
    session.policy = {
        allowedDomains: Array.isArray(policy?.allowedDomains) ? policy.allowedDomains : [],
        blockedDomains: Array.isArray(policy?.blockedDomains) ? policy.blockedDomains : [],
    };
    session.options = options && typeof options === 'object' ? options : {};
    session.blocked = [];
    session.tabOpened = false;
    session.newDownloads = [];

    // First action after a restore: go back to where the session was,
    // unless the agent is going somewhere else anyway.
    let restored = null;
    if (session.restoreUrl) {
        const url = session.restoreUrl;
        session.restoreUrl = '';
        const quiet = session.restoreQuiet;
        session.restoreQuiet = false;
        // open and search go somewhere else anyway.
        if (!['open', 'search'].includes(action) && session.page.url() === 'about:blank') {
            await session.page.goto(url, { waitUntil: 'domcontentloaded', timeout: 20000 })
                .then(() => { if (!quiet) restored = url; })
                .catch(() => { });
            session.blocked = [];
        }
    }

    const pageBefore = session.page;
    let result = await handler(session.page, args, sessionId, session);

    // The action opened a new tab (target=_blank, OAuth popup): it is the
    // active tab now, so show it rather than the page the click came from.
    if (session.tabOpened && action !== 'tab' && session.page && session.page !== pageBefore
        && result && 'links' in result) {
        await session.page.waitForLoadState('domcontentloaded', { timeout: 8000 }).catch(() => { });
        await session.page.waitForLoadState('networkidle', { timeout: 3000 }).catch(() => { });
        result = { ...result, ...(await snapshotWithMeta(session.page)) };
    }

    const before = session.blocked.length;
    await enforcePolicyOnLanding(session);
    if (session.blocked.length > before && result && 'links' in result) {
        // We just left a forbidden page — the snapshot taken there is stale.
        result = { ...result, image: undefined, ...(await snapshotWithMeta(session.page)) };
    }

    // Auto screenshots (vision mode "auto"): after actions that change what is
    // on screen, attach a picture with the numbers of the snapshot just taken.
    if (session.options.autoShot && AUTO_SHOT_ACTIONS.has(action)
        && result && 'links' in result && !result.shot && !result.image && !result.textOnly) {
        result.shot = await captureShot(session.page, { full: false, marks: true }).catch(() => undefined);
    }

    // A click that started a download: wait for it to finish and report it.
    await settleDownloads(session);

    const blocked = blockedSummary(session);
    if (action !== 'close') await saveSession(sessionId, session);

    return {
        ...result,
        ...(blocked.length ? { blocked } : {}),
        ...(restored ? { restored } : {}),
        ...(session.newDownloads.length ? { downloads: session.newDownloads } : {}),
        ...(session.tabOpened && action !== 'tab' ? { tabOpened: true } : {}),
    };
}

/**
 * GET /download/:sessionId/:id — the bytes of a finished download, once:
 * the file is removed after it was sent.
 */
app.get('/download/:sessionId/:id', async (req, res) => {
    const session = sessions.get(req.params.sessionId);
    const entry = session?.downloads.get(req.params.id);
    if (!entry) return res.status(404).json({ ok: false, error: 'no such download (it may have expired)' });

    res.setHeader('Content-Type', 'application/octet-stream');
    res.setHeader('Content-Length', String(entry.size));
    res.setHeader('X-DN-Filename', encodeURIComponent(entry.name));
    const stream = createReadStream(entry.file);
    stream.on('error', () => res.destroy());
    stream.on('close', async () => {
        session.downloads.delete(entry.id);
        await fs.rm(entry.file, { force: true }).catch(() => { });
    });
    stream.pipe(res);
});

/**
 * GET /health
 */
app.get('/health', (_req, res) => {
    res.json({ ok: true, sessions: sessions.size });
});

// ── Start ────────────────────────────────────────────────────────────────────

app.listen(PORT, () => {
    console.log(`[browser-service] listening on port ${PORT}`);
    console.log(`[browser-service] max sessions: ${MAX_SESSIONS}, TTL: ${SESSION_TTL / 1000}s`);
});

// Graceful shutdown: save every session's logins, then close the browser.
let shuttingDown = false;
async function shutdown() {
    if (shuttingDown) return;
    shuttingDown = true;
    console.log('[browser-service] shutting down...');
    for (const id of [...sessions.keys()]) await closeSession(id, { save: true });
    try { (await browserPromise)?.close(); } catch (_) { }
    process.exit(0);
}
process.on('SIGTERM', shutdown);
process.on('SIGINT', shutdown);