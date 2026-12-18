// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web (ghostvoice-bridge) – Dienst ghostnode-voiceweb. Nur eingebaute Node-Module, keine Fremdbibliotheken.
 * Lauscht nur auf HOST:PORT (Standard 127.0.0.1:18105); von außen nur über nginx: wss://voiceweb.<domain>/ws.
 * Einstellungen nur aus der Umgebung (/etc/ghostnode/voiceweb.env, 0640 root, systemd liest sie) – Geheimnisse nie in argv/Logs.
 *   VOICEWEB_PUBLIC_HOST      eigene öffentliche Adresse (aud der Tokens), z. B. voiceweb.example.org
 *   VOICEWEB_ORIGINS          erlaubte Herkunft(e) der Webseite, Komma-Liste, z. B. https://example.org,https://www.example.org
 *   VOICEWEB_TOKEN_SECRET     HMAC-Schlüssel der gnw1-Tokens (≥ 32 Zeichen, gleich wie GN_VOICEWEB_TOKEN_SECRET der Webseite)
 *   VOICEWEB_REDEEM_SECRET    Schlüssel für die Aufrufe an die Webseite (≥ 32 Zeichen, verschieden vom Token-Schlüssel)
 *   VOICEWEB_SITE_URL         https://example.org/api.php   ·   VOICEWEB_SITE_CONNECT  optional 127.0.0.1:443 (gleicher Server)
 *   VOICEWEB_MUMBLE_ADDR      Ziel des Sprachservers HOST:PORT (Standard 127.0.0.1:64738; zweiter Host: voice.example.org:64738)
 *   VOICEWEB_MUMBLE_NAME      Name für die Zertifikatsprüfung (z. B. voice.example.org) · VOICEWEB_MUMBLE_FP optional SHA-256-Pin
 *   VOICEWEB_CERT / VOICEWEB_KEY  Client-Zertifikat der Brücke · VOICEWEB_MAX (100) · VOICEWEB_MAX_PER_IP (4)
 */
const fs = require('fs');
const http = require('http');
const { Bridge } = require('./lib/bridge');
const { Site } = require('./lib/site');
const { MumbleSession } = require('./lib/mumble');

function config(env = process.env) {
    const e = k => String(env[k] || '').trim();
    const int = (k, d, min, max) => { const n = Number(e(k) || d); return Number.isInteger(n) && n >= min && n <= max ? n : d; };
    const c = {
        port: int('PORT', 18105, 1, 65535), host: e('HOST') || '127.0.0.1',
        publicHost: e('VOICEWEB_PUBLIC_HOST').toLowerCase(), origins: e('VOICEWEB_ORIGINS').split(',').map(s => s.trim()).filter(Boolean),
        tokenSecret: e('VOICEWEB_TOKEN_SECRET'), redeemSecret: e('VOICEWEB_REDEEM_SECRET'),
        siteUrl: e('VOICEWEB_SITE_URL'), siteConnect: e('VOICEWEB_SITE_CONNECT'),
        mumbleAddr: e('VOICEWEB_MUMBLE_ADDR') || '127.0.0.1:64738', mumbleName: e('VOICEWEB_MUMBLE_NAME'), mumbleFp: e('VOICEWEB_MUMBLE_FP'),
        cert: e('VOICEWEB_CERT'), key: e('VOICEWEB_KEY'), max: int('VOICEWEB_MAX', 100, 1, 1000), maxPerIp: int('VOICEWEB_MAX_PER_IP', 4, 1, 50),
    };
    const errs = [];
    if (!/^[a-z0-9.-]{1,253}$/.test(c.publicHost) || !c.publicHost.includes('.')) errs.push('VOICEWEB_PUBLIC_HOST fehlt/ungültig');
    if (!c.origins.length || c.origins.some(o => !/^https?:\/\/[a-z0-9.-]+(:\d+)?$/i.test(o))) errs.push('VOICEWEB_ORIGINS fehlt/ungültig');
    if (c.tokenSecret.length < 32 || c.redeemSecret.length < 32) errs.push('Schlüssel fehlen oder zu kurz');
    else if (c.tokenSecret === c.redeemSecret) errs.push('Token- und Einlöse-Schlüssel müssen verschieden sein');
    if (!/^https?:\/\//.test(c.siteUrl)) errs.push('VOICEWEB_SITE_URL fehlt');
    const m = /^(\[[0-9a-f:]+\]|[a-z0-9.-]+):(\d{1,5})$/i.exec(c.mumbleAddr);
    if (!m) errs.push('VOICEWEB_MUMBLE_ADDR ungültig'); else { c.mumbleHost = m[1].replace(/^\[|\]$/g, ''); c.mumblePort = Number(m[2]); }
    return { c, errs };
}

function main() {
    const { c, errs } = config();
    const log = (lvl, msg) => console.log('[' + lvl + '] ' + msg);
    if (errs.length) { console.error('ghostnode-voiceweb: Einstellungen unvollständig: ' + errs.join('; ')); process.exit(78); }
    let cert = null, key = null;
    try { if (c.cert && c.key) { cert = fs.readFileSync(c.cert); key = fs.readFileSync(c.key); } }
    catch (e) { console.error('ghostnode-voiceweb: Client-Zertifikat nicht lesbar'); process.exit(78); }
    const site = new Site({ url: c.siteUrl, secret: c.redeemSecret, connect: c.siteConnect });
    const newMumble = () => new MumbleSession({ host: c.mumbleHost, port: c.mumblePort, servername: c.mumbleName || undefined, fingerprint: c.mumbleFp || undefined, cert, key });
    const bridge = new Bridge({ publicHost: c.publicHost, origins: c.origins, tokenSecret: c.tokenSecret, max: c.max, maxPerIp: c.maxPerIp }, { site, newMumble, log });
    const srv = http.createServer((req, res) => {
        if (req.method === 'GET' && req.url === '/health') {
            res.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
            return res.end(JSON.stringify({ ok: true, ...bridge.stats() }));
        }
        res.writeHead(404, { 'Content-Type': 'text/plain' }); res.end('');
    });
    srv.on('upgrade', (req, socket, head) => {
        socket.on('error', () => {});
        if ((req.url || '').split('?')[0] !== '/ws') return socket.destroy();
        bridge.handleUpgrade(req, socket, head);
    });
    srv.headersTimeout = 10000; srv.requestTimeout = 15000;
    srv.listen(c.port, c.host, () => log('info', 'GhostVoice Web auf ' + c.host + ':' + c.port + ' (Sprachserver ' + c.mumbleAddr + ')'));
    bridge.start();
    const stop = () => { bridge.stop(); srv.close(() => process.exit(0)); setTimeout(() => process.exit(0), 2000).unref(); };
    process.on('SIGTERM', stop); process.on('SIGINT', stop);
}

if (require.main === module) main();
module.exports = { config };
