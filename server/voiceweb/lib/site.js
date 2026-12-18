// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web – Server-zu-Server-Aufrufe an die Webseite (api.php?r=voice/web/redeem|check).
 * Signatur wie beim Voice-Abgleich (inc/modules/voice.php vo_sync_sign), aber mit EIGENEM Schlüssel VOICEWEB_REDEEM_SECRET:
 *   X-GN-Voice-Time = Unix-Zeit, X-GN-Voice-Signature = hex(HMAC-SHA256(Schlüssel, Zeit "\n" POST "\n" Pfad "\n" Inhalt))
 * Optional „connect“ (z. B. 127.0.0.1:443): auf demselben Server direkt verbinden, Zertifikat aber für den Webseiten-Namen prüfen.
 * Die Antwort von redeem enthält das Mumble-Einmal-Token (gnv1) – es wird nur weitergereicht, nie gespeichert oder geloggt.
 */
const crypto = require('crypto');
const http = require('http');
const https = require('https');

function sign(secret, ts, method, path, raw) {
    return crypto.createHmac('sha256', secret).update(ts + '\n' + method.toUpperCase() + '\n' + path + '\n' + raw).digest('hex');
}

class Site {
    /** @param {{url: string, secret: string, connect?: string, timeoutMs?: number, transport?: Function, clock?: Function}} o */
    constructor(o) {
        const u = new URL(o.url);
        if (!/^https?:$/.test(u.protocol)) throw new Error('VOICEWEB_SITE_URL muss http(s) sein.');
        this.u = u; this.secret = o.secret; this.timeoutMs = o.timeoutMs || 8000; this.clock = o.clock || (() => Math.floor(Date.now() / 1000));
        this.connect = o.connect || ''; this.transport = o.transport || null;
    }
    /** POST api.php?r=<path> mit JSON → Objekt (bei HTTP-Fehler: { error, status }) */
    async call(path, body) {
        const raw = JSON.stringify(body || {});
        const ts = String(this.clock());
        const headers = { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-GN-Voice-Time': ts,
            'X-GN-Voice-Signature': sign(this.secret, ts, 'POST', path, raw), 'User-Agent': 'GhostVoice-Web' };
        const url = new URL(this.u.href); url.searchParams.set('r', path);
        if (this.transport) return this.transport(url.href, headers, raw);
        return new Promise((resolve, reject) => {
            const mod = url.protocol === 'https:' ? https : http;
            const opt = { method: 'POST', hostname: url.hostname, port: url.port || (url.protocol === 'https:' ? 443 : 80), path: url.pathname + url.search,
                headers: { ...headers, Host: url.host, 'Content-Length': Buffer.byteLength(raw) }, timeout: this.timeoutMs };
            if (this.connect) { const m = /^(.+):(\d{1,5})$/.exec(this.connect); if (m) { opt.hostname = m[1].replace(/^\[|\]$/g, ''); opt.port = Number(m[2]); opt.servername = url.hostname; } }
            const req = mod.request(opt, res => {
                let n = 0; const parts = [];
                res.on('data', c => { n += c.length; if (n > 65536) { req.destroy(new Error('Antwort zu groß')); return; } parts.push(c); });
                res.on('end', () => {
                    let j = null; try { j = JSON.parse(Buffer.concat(parts).toString('utf8')); } catch (e) { j = null; }
                    if (!j || typeof j !== 'object') return resolve({ error: 'Webseite: keine gültige Antwort (HTTP ' + res.statusCode + ').', status: res.statusCode });
                    if (res.statusCode !== 200) return resolve({ error: String(j.error || 'Fehler').slice(0, 200), status: res.statusCode });
                    resolve(j);
                });
            });
            req.on('timeout', () => req.destroy(new Error('Zeitüberschreitung')));
            req.on('error', reject);
            req.end(raw);
        });
    }
    redeem(token) { return this.call('voice/web/redeem', { token }); }
    check(uids) { return this.call('voice/web/check', { uids }); }
}

module.exports = { Site, sign };
