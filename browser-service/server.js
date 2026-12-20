import express from 'express';
import { chromium } from 'playwright';
import { createNetGuard } from './netguard.js';
import { startGuardProxy } from './guardproxy.js';
import { pageSnapshot, pageFind } from './snapshot.js';

const app = express();
app.use(express.json());

const PORT = process.env.BROWSER_SERVICE_PORT || 3001;
const SESSION_TTL = parseInt(process.env.SESSION_TTL || '3600') * 1000; // ms
const MAX_SESSIONS = parseInt(process.env.MAX_SESSIONS || '10');
const SNAPSHOT_TEXT_LIMIT = parseInt(process.env.SNAPSHOT_TEXT_LIMIT || '3000');
const SNAPSHOT_LINKS_LIMIT = parseInt(process.env.SNAPSHOT_LINKS_LIMIT || '30');
const EXECUTABLE_PATH = process.env.BROWSER_EXECUTABLE_PATH || undefined; // dev/testing only
const IMAGE_MAX_BYTES = 10 * 1024 * 1024;

// Service-level network policy — deliberately NOT per preset, so an agent
// that can edit its own preset can't open the internal network for itself.
const netGuard = createNetGuard({
    allowPrivate: /^(1|true|yes)$/i.test(process.env.BROWSER_ALLOW_PRIVATE_NETWORK || ''),
    privateAllowlist: (process.env.BROWSER_PRIVATE_ALLOWLIST || '').split(',').map(x => x.trim()).filter(Boolean),
});

// ── Session storage ──────────────────────────────────────────────────────────

/**
 * @typedef {Object} Session
 * @property {import('playwright').Browser} browser
 * @property {import('playwright').BrowserContext} context
 * @property {import('playwright').Page} page    // currently active page (may switch on popups)
 * @property {number} lastUsed
 * @property {{ allowedDomains: string[], blockedDomains: string[] }} policy  // preset domain policy, refreshed on every action
 * @property {Array<{ host: string, reason: string }>} blocked              // hosts refused during the current action
 * @property {{ url: string, close: () => Promise<void> }} proxy           // per-context guard proxy
 */

/**
 * @type {Map<string, Session>}
 */
const sessions = new Map();

/**
 * In-flight session creation locks. Prevents a race where two concurrent
 * requests for the same sessionId both miss the cache and each spin up a
 * browser (leaking one). Keyed by sessionId → Promise<Session>.
 *
 * @type {Map<string, Promise<Session>>}
 */
const creating = new Map();

/**
 * Whether a session is alive and usable.
 *
 * @param {Session} session
 * @returns {boolean}
 */
function isSessionAlive(session) {
    return session
        && session.browser.isConnected()
        && session.page
        && !session.page.isClosed();
}

/**
 * Get or create a browser session for given sessionId.
 *
 * @param {string} sessionId
 * @returns {Promise<Session>}
 */
async function getSession(sessionId) {
    // Live session in cache → reuse
    if (sessions.has(sessionId)) {
        const session = sessions.get(sessionId);
        if (isSessionAlive(session)) {
            session.lastUsed = Date.now();
            return session;
        }
        // Dead session (crashed/closed page) → tear down and recreate
        console.log(`[session] stale session detected, recreating: ${sessionId}`);
        await closeSession(sessionId);
    }

    // Creation already in flight for this id → await the same promise
    if (creating.has(sessionId)) {
        const session = await creating.get(sessionId);
        session.lastUsed = Date.now();
        return session;
    }

    const promise = createSession(sessionId);
    creating.set(sessionId, promise);
    try {
        return await promise;
    } finally {
        creating.delete(sessionId);
    }
}

/**
 * Actually launch a browser and build a session.
 *
 * @param {string} sessionId
 * @returns {Promise<Session>}
 */
async function createSession(sessionId) {
    if (sessions.size >= MAX_SESSIONS) {
        await evictOldestSession();
    }

    const session = {
        browser: null, context: null, page: null, lastUsed: Date.now(),
        policy: { allowedDomains: [], blockedDomains: [] },
        options: {},
        blocked: [],
        nav: null,
        textCursor: 0,
        proxy: null,
    };

    // All traffic of this context goes through the guard proxy. "<-loopback>"
    // removes Chromium's implicit proxy bypass for localhost, which would
    // otherwise let a page reach this service's own API and other proxies.
    session.proxy = await startGuardProxy(netGuard, {
        onBlock: (info) => session.blocked.push(info),
    });

    const browser = await chromium.launch({
        headless: true,
        executablePath: EXECUTABLE_PATH,
        args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage'],
        proxy: { server: session.proxy.url, bypass: '<-loopback>' },
    });

    const context = await browser.newContext({
        userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        viewport: { width: 1280, height: 720 },
    });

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

    const page = await context.newPage();
    bindPage(session, page);

    Object.assign(session, { browser, context, page });
    sessions.set(sessionId, session);

    // Track popups / new tabs (OAuth "Login with..." flows open a new Page).
    // We switch the active page to the newest one so the agent doesn't lose it.
    context.on('page', (newPage) => {
        console.log(`[session] new tab opened in ${sessionId}, switching active page`);
        bindPage(session, newPage);
        session.page = newPage;
        // If the popup closes, fall back to the last remaining page.
        newPage.on('close', () => {
            const pages = context.pages();
            if (pages.length > 0) {
                session.page = pages[pages.length - 1];
            }
        });
    });

    console.log(`[session] created: ${sessionId} (total: ${sessions.size})`);

    return session;
}

/**
 * Close and remove a session.
 *
 * @param {string} sessionId
 */
async function closeSession(sessionId) {
    const session = sessions.get(sessionId);
    if (!session) return;

    try {
        await session.browser.close();
    } catch (_) { }
    try {
        await session.proxy?.close();
    } catch (_) { }

    sessions.delete(sessionId);
    console.log(`[session] closed: ${sessionId} (total: ${sessions.size})`);
}

/**
 * Evict the session that was used least recently.
 */
async function evictOldestSession() {
    let oldest = null;
    let oldestTime = Infinity;

    for (const [id, session] of sessions.entries()) {
        if (session.lastUsed < oldestTime) {
            oldestTime = session.lastUsed;
            oldest = id;
        }
    }

    if (oldest) {
        console.log(`[session] evicting oldest: ${oldest}`);
        await closeSession(oldest);
    }
}

// TTL cleanup — runs every minute
setInterval(async () => {
    const now = Date.now();
    for (const [id, session] of sessions.entries()) {
        if (now - session.lastUsed > SESSION_TTL) {
            console.log(`[session] TTL expired: ${id}`);
            await closeSession(id);
        }
    }
}, 60_000);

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

function bindPage(session, page) {
    pageSessions.set(page, session);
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
    const title = await page.title();
    const url = page.url();
    const snapshot = await page.evaluate(pageSnapshot, {
        ...limitsOf(session),
        textOffset: opts.textOffset ?? null,
        textOnly: !!opts.textOnly,
    });

    if (session) session.textCursor = snapshot.textEnd;

    const status = session?.nav && session.nav.url === url ? session.nav.status : null;
    return { title, url, ...(status ? { status } : {}), ...snapshot };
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
        await closeSession(sessionId);
        return { closed: true };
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

/**
 * Playwright errors carry a multi-line "Call log" with ANSI colours — noise
 * in the agent's context. Keep the first meaningful line.
 */
function agentError(err) {
    const msg = String(err && err.message || err || 'unknown error')
        .replace(/\u001b\[[0-9;]*m/g, '')
        .split('\nCall log:')[0]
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
    const { sessionId, action, args = {}, policy, options } = req.body;

    if (!sessionId) return res.status(400).json({ ok: false, error: 'sessionId is required' });
    if (!action) return res.status(400).json({ ok: false, error: 'action is required' });

    const handler = actions[action];
    if (!handler) return res.status(400).json({ ok: false, error: `Unknown action: ${action}` });

    // Typed text may be a password — log only its length.
    const logArgs = { ...args };
    if (typeof logArgs.text === 'string') logArgs.text = `<${logArgs.text.length} chars>`;
    console.log(`[action] ${sessionId} → ${action}`, Object.keys(logArgs).length ? logArgs : '');

    try {
        if (PAGELESS_ACTIONS.has(action)) {
            return res.json({ ok: true, ...(await handler(null, args, sessionId, null)) });
        }

        const session = await getSession(sessionId);
        session.policy = {
            allowedDomains: Array.isArray(policy?.allowedDomains) ? policy.allowedDomains : [],
            blockedDomains: Array.isArray(policy?.blockedDomains) ? policy.blockedDomains : [],
        };
        session.options = options && typeof options === 'object' ? options : {};
        session.blocked = [];

        let result = await handler(session.page, args, sessionId, session);

        const before = session.blocked.length;
        await enforcePolicyOnLanding(session);
        if (session.blocked.length > before && result && 'links' in result) {
            // We just left a forbidden page — the snapshot taken there is stale.
            result = { ...result, image: undefined, ...(await snapshotWithMeta(session.page)) };
        }

        const blocked = blockedSummary(session);
        return res.json({ ok: true, ...result, ...(blocked.length ? { blocked } : {}) });
    } catch (err) {
        console.error(`[error] ${sessionId}/${action}:`, err.message);
        return res.json({ ok: false, error: agentError(err) });
    }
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

// Graceful shutdown
process.on('SIGTERM', async () => {
    console.log('[browser-service] shutting down...');
    for (const id of sessions.keys()) await closeSession(id);
    process.exit(0);
});