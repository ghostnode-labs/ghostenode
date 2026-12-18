// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web – Einmal-Token „gnw1“ der Webseite (inc/modules/voiceweb.php, vw_token_make) offline prüfen.
 * Format: "gnw1." + base64url(JSON payload) + "." + base64url(HMAC-SHA256(VOICEWEB_TOKEN_SECRET, "gnw1." + payload))
 * Payload: {v: 1, uid, ch, mch, iat, exp, jti, aud}. Gültig 60 s, an Konto (uid), Kanal (ch/mch) und diese Brücke (aud) gebunden.
 * Einmal-Nutzung: hier ein Speicher der gesehenen jti (bis Ablauf), endgültig entscheidet die Webseite beim Einlösen (Datenbank).
 */
const crypto = require('crypto');

const RX = /^gnw1\.([A-Za-z0-9_-]{16,1000})\.([A-Za-z0-9_-]{43})$/;
const b64u = b => Buffer.from(b).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const mac = (secret, p) => b64u(crypto.createHmac('sha256', secret).update('gnw1.' + p).digest());

/** Token bauen (nur Tests – die Webseite stellt aus) */
function make(payload, secret) {
    const p = b64u(Buffer.from(JSON.stringify(payload), 'utf8'));
    return 'gnw1.' + p + '.' + mac(secret, p);
}
/** → { ok: true, p } oder { ok: false, why } – why ist ein kurzer, ungefährlicher Grund (nie das Token) */
function verify(tok, secret, aud, now = Math.floor(Date.now() / 1000)) {
    if (typeof secret !== 'string' || secret.length < 32) return { ok: false, why: 'config' };
    const m = RX.exec(typeof tok === 'string' ? tok : '');
    if (!m) return { ok: false, why: 'format' };
    const want = Buffer.from(mac(secret, m[1])), got = Buffer.from(m[2]);
    if (want.length !== got.length || !crypto.timingSafeEqual(want, got)) return { ok: false, why: 'mac' };
    let p;
    try { p = JSON.parse(Buffer.from(m[1].replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8')); } catch (e) { return { ok: false, why: 'format' }; }
    if (!p || typeof p !== 'object' || p.v !== 1) return { ok: false, why: 'format' };
    const int = (x, min) => Number.isSafeInteger(x) && x >= min;
    if (!int(p.uid, 1) || !int(p.ch, 1) || !int(p.mch, 0) || !int(p.iat, 0) || !int(p.exp, 0) || typeof p.jti !== 'string' || !/^[A-Za-z0-9_-]{16,64}$/.test(p.jti)) return { ok: false, why: 'format' };
    if (p.exp < now) return { ok: false, why: 'expired' };
    if (p.iat > now + 30 || p.exp - p.iat > 300) return { ok: false, why: 'time' };
    if (typeof p.aud !== 'string' || p.aud !== aud) return { ok: false, why: 'aud' };
    return { ok: true, p };
}

/** Gesehene jti bis zum Ablauf merken (Wiederverwendung → ablehnen, auch wenn die Webseite gerade nicht erreichbar ist) */
class SeenSet {
    constructor(max = 20000) { this.m = new Map(); this.max = max; }
    /** true = neu (jetzt gemerkt), false = schon gesehen oder Speicher voll (fail closed) */
    add(jti, exp, now = Math.floor(Date.now() / 1000)) {
        for (const [k, e] of this.m) { if (e < now) this.m.delete(k); else break; }   // Einfügereihenfolge ≈ Ablaufreihenfolge
        if (this.m.has(jti)) return false;
        if (this.m.size >= this.max) return false;
        this.m.set(jti, exp + 60);
        return true;
    }
}

module.exports = { make, verify, SeenSet, b64u };
