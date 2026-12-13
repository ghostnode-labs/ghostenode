// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Test-Helfer: GhostSocial API mit nachgebildeter Außenwelt (kein Netz, keine echten Konten). */
const crypto = require('crypto');
const { load } = require('../lib/config');
const { createCache } = require('../lib/cache');
const { createUpstream } = require('../lib/upstream');
const { createApp } = require('../lib/server');

const KEYS = { web: 'web-' + 'a'.repeat(40), bot: 'bot-' + 'b'.repeat(40), owner: 'own-' + 'c'.repeat(40), plain: 'pln-' + 'd'.repeat(40) };
const hash = k => crypto.createHash('sha256').update(k).digest('hex');
const ENV = {
    SOCIALAPI_ARCTICSHIFT: 'aus',   // Vorgabe im Dienst: besitzerin; Tests schalten es nur dort an, wo sie es prüfen
    SOCIALAPI_CLIENT_WEB: 'read,adult,panic:' + hash(KEYS.web), SOCIALAPI_CLIENT_BOT: 'read,adult:' + hash(KEYS.bot),
    SOCIALAPI_CLIENT_OWNER: 'read,adult,grauzone,admin:' + hash(KEYS.owner), SOCIALAPI_CLIENT_PLAIN: 'read:' + hash(KEYS.plain),
};
/**
 * mk({ env, routes }) – routes: [[RegExp|string, antwort | (url, opt) => antwort]], antwort = { status?, json?, text?, headers? }
 * → { get(path, key), post(path, body, key), calls: [{url, opt}], clock: { t }, app, cache, logs }
 */
function mk({ env = {}, routes = [], dir = '' } = {}) {
    const clock = { t: Date.UTC(2026, 11, 4, 12, 0, 0) }, now = () => clock.t, calls = [], logs = [], sleeps = [];
    const cfg = load(Object.assign({}, ENV, env)); cfg.dataDir = dir;
    const transport = async (url, opt) => {
        calls.push({ url, opt, at: clock.t });
        for (const [m, r] of routes) {
            if (typeof m === 'string' ? url.startsWith(m) : m.test(url)) {
                const a = typeof r === 'function' ? await r(url, opt) : r;
                return { status: a.status || 200, headers: a.headers || {}, body: Buffer.from(a.text != null ? a.text : JSON.stringify(a.json === undefined ? {} : a.json)) };
            }
        }
        return { status: 404, headers: {}, body: Buffer.from('{}') };
    };
    const log = (level, event, f) => logs.push(Object.assign({ level, event }, f));
    const cache = createCache({ backend: dir ? 'auto' : 'memory', dir, now, log });
    const loopback = cfg.nitter.local ? { bucket: 'nitter', port: cfg.nitter.local.port } : null;   // wie app.js; lokale Abrufe gehen an dieselbe Attrappe
    const upstream = createUpstream({ transport, loopbackTransport: transport, loopback, now, log, perMin: cfg.upstreamPerMin, userAgent: cfg.userAgent });
    let seq = 0;   // Zufall nachgebildet: reihum statt echt zufällig (Tests bleiben wiederholbar); Wartezeiten schieben nur die Uhr
    const app = createApp({ cfg, cache, upstream, now, log, sleep: async ms => { const target = clock.t + ms; sleeps.push(target); await null; clock.t = Math.max(clock.t, target); }, random: () => ((seq++ * 0.37) % 1) });
    const call = (method, path, key, body) => app.handle({ method, url: path, headers: key ? { authorization: 'Bearer ' + key } : {}, body: body == null ? '' : JSON.stringify(body) });
    return { app, cache, cfg, calls, logs, clock, sleeps, get: (path, key = KEYS.web) => call('GET', path, key), post: (path, body, key = KEYS.owner) => call('POST', path, key, body) };
}
module.exports = { mk, KEYS, ENV, hash };
