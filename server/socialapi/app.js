// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostNode Social API – Start: HTTP auf 127.0.0.1 (nie öffentlich), optional mehrere Worker (SOCIALAPI_WORKERS, node:cluster).
 * Nur eingebaute Module. Einrichtung: „ghostnode socialapi install“ (server/ghostnode-root.sh), Konzept: docs/social-api.md.
 */
const http = require('http');
const cluster = require('cluster');
const { load } = require('./lib/config');
const { createCache } = require('./lib/cache');
const { createUpstream } = require('./lib/upstream');
const { createApp } = require('./lib/server');

const log = (level, event, f = {}) => { try { process.stdout.write(JSON.stringify(Object.assign({ t: new Date().toISOString(), level, event }, f)) + '\n'); } catch (e) { /* Protokoll darf nie stören */ } };

function createServer(cfg, deps = {}) {
    const cache = deps.cache || createCache({ backend: cfg.cacheBackend, dir: cfg.dataDir, redisUrl: cfg.redisUrl, log });
    // einzige lokale Ausnahme: die eigene Nitter-Instanz (nur 127.0.0.1:<port>, nur Bremse „nitter“) – sonst nur öffentliche https-Rechner
    const loopback = cfg.nitter && cfg.nitter.local ? { bucket: 'nitter', port: cfg.nitter.local.port } : null;
    const upstream = deps.upstream || createUpstream({ perMin: cfg.upstreamPerMin, userAgent: cfg.userAgent, log, loopback });
    const app = createApp({ cfg, cache, upstream, log: deps.log || log });
    const server = http.createServer((req, res) => {
        const chunks = []; let n = 0, over = false;
        req.on('data', d => { n += d.length; if (n > 4096) { over = true; req.destroy(); } else chunks.push(d); });
        req.on('error', () => {});
        req.on('end', async () => {
            if (over) return;
            const r = await app.handle({ method: req.method, url: req.url, headers: req.headers, body: Buffer.concat(chunks).toString('utf8') });
            const out = Buffer.from(JSON.stringify(r.body));
            res.writeHead(r.status, Object.assign({ 'Content-Length': out.length }, r.headers));
            res.end(req.method === 'HEAD' ? undefined : out);
        });
    });
    server.requestTimeout = 30000; server.headersTimeout = 10000; server.maxHeadersCount = 40;
    const timer = setInterval(() => { cache.purge().catch(() => {}); }, 3600000); timer.unref();
    server.on('close', () => { clearInterval(timer); cache.close(); });
    return { server, app, cache };
}

if (require.main === module) {
    const cfg = load();
    if (cluster.isPrimary) {
        for (const w of cfg.warnings) log('warn', 'config', { message: w });
        if (!['127.0.0.1', '::1', 'localhost'].includes(cfg.host)) log('warn', 'config', { message: 'HOST ist nicht 127.0.0.1 – der Dienst ist nur für den eigenen Server gedacht.' });
    }
    if (cluster.isPrimary && cfg.workers > 1) {
        // fester Platz je Worker (SOCIALAPI_WORKER_SLOT): ein Ersatz-Worker übernimmt den Platz – und damit den Budget-Anteil – des alten
        const slots = new Map(), fork = s => { const w = cluster.fork({ SOCIALAPI_WORKER_SLOT: String(s) }); slots.set(w.id, s); };
        for (let i = 0; i < cfg.workers; i++) fork(i);
        cluster.on('exit', (w, code) => { const s = slots.get(w.id) || 0; slots.delete(w.id); log('warn', 'worker_exit', { code }); setTimeout(() => fork(s), 2000); });
        for (const s of ['SIGTERM', 'SIGINT']) process.on(s, () => { for (const w of Object.values(cluster.workers)) w.kill(); process.exit(0); });
    } else {
        const { server } = createServer(cfg);
        server.listen(cfg.port, cfg.host, () => log('info', 'listening', { host: cfg.host, port: cfg.port, worker: cluster.isWorker ? cluster.worker.id : 0 }));
        for (const s of ['SIGTERM', 'SIGINT']) process.on(s, () => server.close(() => process.exit(0)));
    }
}
module.exports = { createServer };
