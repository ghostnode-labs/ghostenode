// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Zugangs-Tokens der KI-Clients (eigene Umsetzung). Ausgestellt nur über die Verwaltung (Webseite: Superuser in der Zentrale,
 * Server: „ghostnode mcp token neu“). Gespeichert wird nur der SHA-256 – der Klartext erscheint genau einmal beim Ausstellen.
 * Rechte: read (suchen, lesen, auflisten, Verlauf) und write (zusätzlich anlegen, ändern, anhängen, verlinken, Papierkorb).
 * Datei: <Datenordner>/tokens.json (0600, atomar geschrieben: temporäre Datei + rename).
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const sha = s => crypto.createHash('sha256').update(String(s)).digest('hex');
const NAME_RE = /^[\p{L}\p{N} ._()-]{1,40}$/u;
const MAX_TOKENS = 100;

function createTokenStore({ file, now = Date.now }) {
    let data = { tokens: [] };
    try { const j = JSON.parse(fs.readFileSync(file, 'utf8')); if (Array.isArray(j.tokens)) data = j; } catch (e) { /* neu */ }
    const byHash = () => new Map(data.tokens.map(t => [t.hash, t]));
    let index = byHash();
    function save() {
        fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 });
        const tmp = file + '.' + process.pid + '.tmp';
        fs.writeFileSync(tmp, JSON.stringify(data, null, 1), { mode: 0o600 });
        fs.renameSync(tmp, file);
        index = byHash();
    }
    const pub = t => ({ id: t.id, name: t.name, scopes: t.scopes.slice(), created: t.created, created_by: t.created_by || '', last_used: t.last_used || 0, revoked: t.revoked || 0, revoked_by: t.revoked_by || '' });
    const lastSaved = new Map();

    /** verify(token) → öffentlicher Eintrag (ohne Hash) oder null; vermerkt „zuletzt benutzt“ (auf der Platte höchstens einmal je Minute) */
    function verify(token) {
        if (typeof token !== 'string' || !/^gnmcp_[A-Za-z0-9_-]{40,64}$/.test(token)) return null;
        const h = sha(token), t = index.get(h);
        if (!t || !crypto.timingSafeEqual(Buffer.from(t.hash, 'hex'), Buffer.from(h, 'hex')) || t.revoked) return null;
        t.last_used = Math.floor(now() / 1000);
        if (now() - (lastSaved.get(t.id) || 0) > 60000) { lastSaved.set(t.id, now()); try { save(); } catch (e) { /* nur Statistik */ } }
        return pub(t);
    }
    function issue({ name, write = false, by = '' }) {
        name = String(name || '').normalize('NFC').trim();
        if (!NAME_RE.test(name)) throw new Error('Name: 1–40 Zeichen (Buchstaben, Ziffern, Leerzeichen, . _ - ( )).');
        if (data.tokens.filter(t => !t.revoked).length >= MAX_TOKENS) throw new Error('Zu viele aktive Tokens – zuerst alte sperren.');
        const token = 'gnmcp_' + crypto.randomBytes(32).toString('base64url');
        const t = { id: 't_' + crypto.randomBytes(6).toString('hex'), name, hash: sha(token), scopes: write ? ['read', 'write'] : ['read'],
            created: Math.floor(now() / 1000), created_by: String(by).slice(0, 60), last_used: 0, revoked: 0 };
        data.tokens.push(t); save();
        return { token, entry: pub(t) };
    }
    function revoke(id, by = '') {
        const t = data.tokens.find(x => x.id === id);
        if (!t) throw new Error('Token nicht gefunden.');
        if (!t.revoked) { t.revoked = Math.floor(now() / 1000); t.revoked_by = String(by).slice(0, 60); save(); }
        return pub(t);
    }
    const list = () => data.tokens.map(pub).sort((a, b) => (a.revoked ? 1 : 0) - (b.revoked ? 1 : 0) || b.created - a.created);
    return { verify, issue, revoke, list };
}

/** Bremse: Token-Eimer je Schlüssel (cap Anfragen je perMs) */
function createLimiter(cap, perMs, now = Date.now) {
    const m = new Map();
    return function take(key) {
        const t = now(); let b = m.get(key);
        if (!b) { b = { n: cap, t }; m.set(key, b); if (m.size > 5000) m.delete(m.keys().next().value); }
        b.n = Math.min(cap, b.n + (t - b.t) / perMs * cap); b.t = t;
        if (b.n < 1) return Math.ceil((1 - b.n) / cap * perMs / 1000);   // Sekunden bis wieder frei
        b.n -= 1; return 0;
    };
}

module.exports = { createTokenStore, createLimiter, sha };
