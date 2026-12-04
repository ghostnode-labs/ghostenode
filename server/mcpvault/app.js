// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostNode MCP-Server für den Obsidian-Vault – Start: HTTP nur auf 127.0.0.1 (nginx davor: https://mcp.<domain>/mcp).
 * Nur eingebaute Module + das Programm git. Einrichtung: „ghostnode mcp install“ (server/ghostnode-root.sh),
 * Anleitung: server/ROOTSERVER.md → „MCP-Server für den Obsidian-Vault“.
 */
const http = require('http');
const path = require('path');
const { load } = require('./lib/config');
const { createVault } = require('./lib/vault');
const { createTokenStore } = require('./lib/tokens');
const { createTools } = require('./lib/tools');
const { createApp } = require('./lib/mcp');

const log = (level, event, f = {}) => { try { process.stdout.write(JSON.stringify(Object.assign({ t: new Date().toISOString(), level, event }, f)) + '\n'); } catch (e) { /* Protokoll darf nie stören */ } };

function createServer(cfg, deps = {}) {
    const lg = deps.log || log;
    const vault = deps.vault || createVault({ cfg, log: lg, now: deps.now });
    const tokens = deps.tokens || createTokenStore({ file: path.join(cfg.dataDir, 'tokens.json'), now: deps.now });
    const tools = createTools({ cfg, vault, now: deps.now });
    const app = createApp({ cfg, tokens, tools, vault, log: lg, now: deps.now });
    const server = http.createServer((req, res) => {
        const chunks = []; let n = 0, over = false;
        req.on('data', d => { if (over) return; n += d.length; if (n > cfg.maxBody) { over = true; res.writeHead(413, { 'Content-Type': 'application/json', Connection: 'close' }); res.end('{"error":"too_large"}'); req.destroy(); } else chunks.push(d); });
        req.on('error', () => {});
        req.on('end', async () => {
            if (over) return;
            let r;
            try { r = await app.handle({ method: req.method, url: req.url, headers: req.headers, body: Buffer.concat(chunks).toString('utf8') }); }
            catch (e) { lg('error', 'request_failed', { error: e.message }); r = { status: 500, headers: {}, body: { error: 'internal' } }; }
            const base = { 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' };
            if (r.body === null || r.body === undefined) { res.writeHead(r.status, Object.assign(base, r.headers)); return res.end(); }
            const out = Buffer.from(r.raw ? r.body : JSON.stringify(r.body));
            res.writeHead(r.status, Object.assign(base, { 'Content-Type': 'application/json', 'Content-Length': out.length }, r.headers));
            res.end(out);
        });
    });
    server.requestTimeout = 120000; server.headersTimeout = 15000; server.maxHeadersCount = 50;
    return { server, app, vault, tokens };
}

if (require.main === module) {
    const cfg = load();
    for (const w of cfg.warnings) log('warn', 'config', { message: w });
    if (!['127.0.0.1', '::1', 'localhost'].includes(cfg.host)) log('warn', 'config', { message: 'HOST ist nicht 127.0.0.1 – der Dienst gehört hinter nginx (TLS).' });
    const { server, vault } = createServer(cfg);
    server.listen(cfg.port, cfg.host, () => log('info', 'listening', { host: cfg.host, port: cfg.port }));
    vault.exclusive(() => vault.syncForRead()).catch(e => log('warn', 'first_sync', { error: e.message }));   // Klon beim Start anlegen
    for (const s of ['SIGTERM', 'SIGINT']) process.on(s, () => server.close(() => process.exit(0)));
}
module.exports = { createServer };
