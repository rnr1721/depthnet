import dns from 'node:dns/promises';
import net from 'node:net';

/**
 * Network guard for the browser.
 *
 * The browser-service sits on the docker network next to the app, MySQL,
 * Redis, the sandbox manager and (in dev) phpMyAdmin, and its gateway leads
 * to the host's LAN. A page — or an agent following a prompt injection —
 * must not be able to reach any of that. So every request the browser makes
 * is checked here:
 *
 *   - private / internal addresses are refused, for ALL requests (a public
 *     page can otherwise make the browser GET an internal URL via <img>);
 *   - the per-preset domain policy (allowed / blocked) applies to top-level
 *     navigations, so clicks, redirects, form submits and popups obey it too,
 *     while CDNs and embeds on an allowed page keep working.
 *
 * Operators can open specific internal hosts with BROWSER_PRIVATE_ALLOWLIST
 * (hosts, IPs or CIDRs), or switch the private guard off entirely with
 * BROWSER_ALLOW_PRIVATE_NETWORK=true. Both are service-level on purpose:
 * an agent that can edit its own preset must not be able to open them.
 *
 * The private-network rule is enforced by guardproxy.js: Chromium sends all
 * traffic through it (redirects, websockets and service workers included,
 * which Playwright's request routing does not see), and it connects to the
 * very address it checked.
 */

const PRIVATE = new net.BlockList();
[
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
    ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.168.0.0', 16],
    ['198.18.0.0', 15], ['224.0.0.0', 4], ['240.0.0.0', 4],
].forEach(([a, p]) => PRIVATE.addSubnet(a, p, 'ipv4'));
[
    ['::', 128], ['::1', 128], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
].forEach(([a, p]) => PRIVATE.addSubnet(a, p, 'ipv6'));

/**
 * Normalise a domain-list entry: "https://*.Example.com/path" → "example.com".
 */
export function normaliseDomain(entry) {
    return String(entry || '')
        .trim()
        .toLowerCase()
        .replace(/^[a-z][a-z0-9+.-]*:\/\//, '')
        .replace(/[/?#].*$/, '')
        .replace(/:\d+$/, '')
        .replace(/^\*?\./, '');
}

/**
 * True when host is one of the domains or a subdomain of one.
 * "google.com" matches google.com and www.google.com, not evilgoogle.com.
 */
export function matchesDomain(host, domains) {
    const h = String(host || '').toLowerCase().replace(/\.$/, '');
    return (domains || []).some(raw => {
        const d = normaliseDomain(raw);
        return d !== '' && (h === d || h.endsWith('.' + d));
    });
}

function stripBrackets(host) {
    return host.startsWith('[') && host.endsWith(']') ? host.slice(1, -1) : host;
}

/**
 * Is this literal IP address private/internal?
 */
export function isPrivateIp(ip) {
    let addr = stripBrackets(String(ip));
    const mapped = addr.match(/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i);
    if (mapped) addr = mapped[1];
    const family = net.isIP(addr);
    if (family === 4) return PRIVATE.check(addr, 'ipv4');
    if (family === 6) {
        // ::ffff:7f00:1 — IPv4-mapped in hex form
        const hex = addr.match(/^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/i);
        if (hex) {
            const n = (parseInt(hex[1], 16) << 16 >>> 0) + parseInt(hex[2], 16);
            const v4 = [n >>> 24, (n >>> 16) & 255, (n >>> 8) & 255, n & 255].join('.');
            return PRIVATE.check(v4, 'ipv4');
        }
        return PRIVATE.check(addr, 'ipv6');
    }
    return false;
}

/**
 * Build a guard from service-level settings.
 *
 * @param {{ allowPrivate?: boolean, privateAllowlist?: string[], cacheTtlMs?: number,
 *           lookup?: (host: string) => Promise<string[]> }} options
 */
export function createNetGuard(options = {}) {
    const allowPrivate = !!options.allowPrivate;
    const allowHosts = [];
    const allowNets = new net.BlockList();
    let hasAllowNets = false;

    for (const raw of options.privateAllowlist || []) {
        const entry = String(raw).trim();
        if (!entry) continue;
        const [addr, prefix] = entry.split('/');
        const family = net.isIP(addr);
        if (family) {
            const type = family === 4 ? 'ipv4' : 'ipv6';
            const bits = prefix !== undefined ? parseInt(prefix, 10) : (family === 4 ? 32 : 128);
            allowNets.addSubnet(addr, bits, type);
            hasAllowNets = true;
        } else {
            allowHosts.push(entry);
        }
    }

    const ttl = options.cacheTtlMs ?? 60_000;
    const cache = new Map(); // host → { at, addrs }
    const lookup = options.lookup || (async (host) => {
        const res = await dns.lookup(host, { all: true, verbatim: true });
        return res.map(r => r.address);
    });

    async function resolve(host) {
        const hit = cache.get(host);
        if (hit && Date.now() - hit.at < ttl) return hit.addrs;
        let addrs = [];
        try {
            addrs = await lookup(host);
        } catch (_) {
            addrs = []; // NXDOMAIN etc. — Chromium will fail on its own
        }
        cache.set(host, { at: Date.now(), addrs });
        if (cache.size > 2000) cache.delete(cache.keys().next().value);
        return addrs;
    }

    function ipAllowlisted(ip) {
        if (!hasAllowNets) return false;
        const addr = stripBrackets(ip);
        const family = net.isIP(addr);
        return family ? allowNets.check(addr, family === 4 ? 'ipv4' : 'ipv6') : false;
    }

    /**
     * Decide where a connection to host may go.
     * The proxy connects to the returned IP itself, so the address checked
     * is the address used — no second lookup, no rebinding window.
     *
     * @param {string} rawHost
     * @returns {Promise<{ ip: string } | { reason: string }>}
     */
    async function resolveConnect(rawHost) {
        const host = stripBrackets(String(rawHost || '').toLowerCase()).replace(/\.$/, '');
        if (!host) return { reason: 'empty host' };

        if (net.isIP(host)) {
            if (allowPrivate || ipAllowlisted(host) || !isPrivateIp(host)) return { ip: host };
            return { reason: 'private network address' };
        }

        const addrs = await resolve(host);
        if (!addrs.length) return { reason: 'host not found' };
        if (allowPrivate || matchesDomain(host, allowHosts)) return { ip: addrs[0] };

        // Single-label names are docker services (app, mysql, phpmyadmin…),
        // .local is mDNS on the LAN — internal by definition.
        const internalName = !host.includes('.') || host === 'localhost'
            || /\.(localhost|local|internal|lan|home\.arpa)$/.test(host);

        const bad = addrs.filter(a => isPrivateIp(a) && !ipAllowlisted(a));
        if (internalName && bad.length === 0 && addrs.every(ipAllowlisted)) return { ip: addrs[0] };
        if (internalName) return { reason: 'internal host' };
        if (bad.length) return { reason: 'resolves to a private network address' };
        return { ip: addrs[0] };
    }

    /**
     * Check a top-level navigation against the preset's domain policy.
     * @param {string} url
     * @param {{ allowedDomains?: string[], blockedDomains?: string[] }} policy
     * @returns {string|null}
     */
    function checkPolicy(url, policy) {
        let parsed;
        try { parsed = new URL(url); } catch (_) { return null; }
        if (!['http:', 'https:'].includes(parsed.protocol)) return null;
        const host = parsed.hostname;
        if (matchesDomain(host, policy?.blockedDomains)) return 'domain is blocked';
        const allowed = policy?.allowedDomains || [];
        if (allowed.length && !matchesDomain(host, allowed)) return 'domain is not in the allowed list';
        return null;
    }

    return { resolveConnect, checkPolicy };
}
