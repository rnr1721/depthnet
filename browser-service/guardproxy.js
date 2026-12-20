import http from 'node:http';
import net from 'node:net';

/**
 * A small forward proxy that every byte from a browser context goes
 * through. It exists because Playwright's request routing misses
 * redirect hops, WebSockets and service-worker traffic: a public page
 * answering "302 → http://phpmyadmin/" would sail past a route handler.
 *
 * HTTPS / WSS arrive as CONNECT and are tunnelled untouched (TLS stays
 * Chromium's own, so sites see a normal browser). Plain HTTP arrives as
 * an absolute-URI request and is forwarded.
 *
 * Before connecting, the target host goes through guard.resolveConnect();
 * the proxy then connects to exactly the IP that was approved.
 *
 * One proxy per browser context, so blocked hosts can be reported to the
 * session that hit them (onBlock).
 */

const HOP_BY_HOP = new Set([
    'proxy-connection', 'proxy-authorization', 'proxy-authenticate',
    'connection', 'keep-alive', 'te', 'trailer', 'upgrade',
]);

function splitHostPort(authority, defaultPort) {
    const m = String(authority).match(/^\[([^\]]+)\](?::(\d+))?$/) || String(authority).match(/^([^:]+)(?::(\d+))?$/);
    if (!m) return null;
    return { host: m[1], port: m[2] ? parseInt(m[2], 10) : defaultPort };
}

/**
 * @param {{ resolveConnect: (host: string) => Promise<{ip?: string, reason?: string}> }} guard
 * @param {{ onBlock?: (info: { host: string, reason: string }) => void }} [hooks]
 * @returns {Promise<{ url: string, close: () => Promise<void> }>}
 */
export async function startGuardProxy(guard, hooks = {}) {
    const onBlock = hooks.onBlock || (() => { });
    const sockets = new Set();

    const server = http.createServer(async (req, res) => {
        let target;
        try {
            target = new URL(req.url);
        } catch (_) {
            res.writeHead(400, { 'content-type': 'text/plain' });
            return res.end('Bad proxy request');
        }
        if (target.protocol !== 'http:') {
            res.writeHead(400, { 'content-type': 'text/plain' });
            return res.end('Unsupported scheme');
        }

        const verdict = await guard.resolveConnect(target.hostname);
        if (!verdict.ip) {
            if (verdict.reason !== 'host not found') onBlock({ host: target.hostname, reason: verdict.reason });
            res.writeHead(403, { 'content-type': 'text/plain; charset=utf-8' });
            return res.end(`Blocked by the browser network policy: ${target.hostname} (${verdict.reason}).`);
        }

        const headers = {};
        for (const [k, v] of Object.entries(req.headers)) {
            if (!HOP_BY_HOP.has(k.toLowerCase())) headers[k] = v;
        }
        headers.host = target.host;

        const upstream = http.request({
            host: verdict.ip,
            port: target.port ? parseInt(target.port, 10) : 80,
            method: req.method,
            path: target.pathname + target.search,
            headers,
            setHost: false,
        }, (up) => {
            const outHeaders = {};
            for (const [k, v] of Object.entries(up.headers)) {
                if (!HOP_BY_HOP.has(k.toLowerCase())) outHeaders[k] = v;
            }
            res.writeHead(up.statusCode || 502, up.statusMessage, outHeaders);
            up.pipe(res);
        });

        upstream.on('error', (err) => {
            if (!res.headersSent) {
                res.writeHead(502, { 'content-type': 'text/plain' });
            }
            res.end(`Upstream error: ${err.code || err.message}`);
        });
        req.pipe(upstream);
    });

    server.on('connect', async (req, clientSocket, head) => {
        clientSocket.on('error', () => { });
        const hp = splitHostPort(req.url, 443);
        if (!hp) {
            return clientSocket.end('HTTP/1.1 400 Bad Request\r\n\r\n');
        }

        const verdict = await guard.resolveConnect(hp.host);
        if (!verdict.ip) {
            // A name that doesn't resolve is not a policy decision (and Chrome's
            // own background requests hit those) — don't report it as one.
            if (verdict.reason !== 'host not found') onBlock({ host: hp.host, reason: verdict.reason });
            return clientSocket.end('HTTP/1.1 403 Forbidden\r\nX-DN-Blocked: ' + verdict.reason + '\r\n\r\n');
        }

        const upstream = net.connect(hp.port, verdict.ip, () => {
            clientSocket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
            if (head && head.length) upstream.write(head);
            upstream.pipe(clientSocket);
            clientSocket.pipe(upstream);
        });
        upstream.on('error', () => {
            if (clientSocket.writable) clientSocket.end('HTTP/1.1 502 Bad Gateway\r\n\r\n');
        });
        clientSocket.on('close', () => upstream.destroy());
        upstream.on('close', () => clientSocket.destroy());
    });

    server.on('connection', (s) => {
        sockets.add(s);
        s.on('close', () => sockets.delete(s));
    });

    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address();

    return {
        url: `http://127.0.0.1:${port}`,
        close: () => new Promise((resolve) => {
            for (const s of sockets) s.destroy();
            server.close(() => resolve());
        }),
    };
}
