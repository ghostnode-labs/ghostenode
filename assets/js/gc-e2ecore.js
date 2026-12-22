/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E6-3 – gemeinsame Bausteine für 🔒-Räume und Foto-Alben im Browser. Nur WebCrypto, keine fremde Bibliothek,
 * keine eigenen Verfahren (Formate: VRC Nexus apps/vrc-nexus/backend/roomcrypt.js und backend/albums.js).
 * Regeln: nichts auf die Konsole, nichts in localStorage, Fehlertexte sind fest (nie Klartext, Schlüssel oder fremde Meldungen der Krypto).
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.GcE2ECore = api;
}(typeof self !== 'undefined' ? self : this, function (root) {
    'use strict';

    const TOO_OLD = 'Dieser Browser ist zu alt für den verschlüsselten Chat (nötig: Chrome/Edge 137, Firefox 130, Safari 17).';
    const UNCONFIRMED = 'nicht bestätigt';
    const UNPROTECTED = 'nicht geschützt';

    class GcError extends Error {
        constructor(message, code) { super(message); this.name = 'GcError'; this.code = code || 'gc'; }
    }

    function webcrypto() {
        const c = (root && root.crypto) || (typeof globalThis !== 'undefined' && globalThis.crypto);
        if (!c || !c.subtle || !c.getRandomValues) throw new GcError(TOO_OLD, 'unsupported');
        return c;
    }
    const subtle = () => webcrypto().subtle;
    const random = n => webcrypto().getRandomValues(new Uint8Array(n));   // nur für kleine Längen (≤ 65536)

    // ---------------------------------------------------------------- Kodierung
    const utf8 = s => new TextEncoder().encode(String(s));
    const text = b => new TextDecoder().decode(b);
    const hex = b => Array.from(b, x => (x < 16 ? '0' : '') + x.toString(16)).join('');
    function unhex(h) {
        if (typeof h !== 'string' || h.length % 2 || !/^[0-9a-fA-F]*$/.test(h)) throw new GcError('Ungültige Kennung.', 'format');
        const u = new Uint8Array(h.length / 2);
        for (let i = 0; i < u.length; i++) u[i] = parseInt(h.substr(i * 2, 2), 16);
        return u;
    }
    function b64(u8) {
        let s = '';
        for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
        return btoa(s);
    }
    /** streng: nur Standard-Base64 mit richtiger Auffüllung; sonst null */
    function unb64(s, maxBytes) {
        if (typeof s !== 'string' || s.length % 4 || (maxBytes !== undefined && s.length > Math.ceil(maxBytes / 3) * 4)) return null;
        let bin;
        try { if (!/^[A-Za-z0-9+/]*={0,2}$/.test(s)) return null; bin = atob(s); } catch (e) { return null; }
        const u = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) u[i] = bin.charCodeAt(i);
        return maxBytes !== undefined && u.length > maxBytes ? null : u;
    }
    const concat = (...parts) => join(parts);
    /** wie concat, für lange Listen (kein Argument-Limit) */
    function join(parts) {
        let n = 0;
        for (const p of parts) n += p.length;
        const out = new Uint8Array(n);
        let o = 0;
        for (const p of parts) { out.set(p, o); o += p.length; }
        return out;
    }

    // ---------------------------------------------------------------- Text
    const HIGH = c => c >= 0xd800 && c <= 0xdbff;
    const LOW = c => c >= 0xdc00 && c <= 0xdfff;
    /** höchstens n UTF-16-Einheiten (wie die App), aber nie mitten durch ein Ersatzpaar oder eine Zeichengruppe (Emoji-Folge) */
    function cut(s, n) {
        s = String(s);
        if (s.length <= n) return s;
        let end = n;
        if (typeof Intl !== 'undefined' && Intl.Segmenter) {
            // nur das Ende betrachten – der Text kann sehr lang sein
            const from = Math.max(0, n - 64);
            const start = from > 0 && LOW(s.charCodeAt(from)) ? from - 1 : from;
            for (const g of new Intl.Segmenter('de', { granularity: 'grapheme' }).segment(s.slice(start, n + 64))) {
                const a = start + g.index, b = a + g.segment.length;
                if (a < n && b > n && a > start) { end = a; break; }
            }
        }
        if (end > 0 && HIGH(s.charCodeAt(end - 1)) && LOW(s.charCodeAt(end))) end--;
        return s.slice(0, end);
    }
    /** einzelne Ersatzzeichen wie beim UTF-8-Kodieren durch U+FFFD ersetzen (gleiche Bytes, gleiche Prüfsumme) */
    const wellFormed = s => new TextDecoder('utf-8', { ignoreBOM: true }).decode(utf8(s));
    /**
     * Empfangener Text für die Anzeige: nur Zeichenketten, höchstens n Einheiten, kein halbes Emoji (auch nicht das halbe am Ende,
     * das die App beim Kürzen übrig lassen kann). → { value, truncated }
     */
    function received(v, n) {
        if (typeof v !== 'string') return { value: '', truncated: false };
        let s = v.length > n ? cut(v, n) : v;
        if (s.length && HIGH(s.charCodeAt(s.length - 1))) s = s.slice(0, -1);
        return { value: wellFormed(s), truncated: s !== v };
    }

    // ---------------------------------------------------------------- Verfahren
    async function sha256(data) { return new Uint8Array(await subtle().digest('SHA-256', typeof data === 'string' ? utf8(data) : data)); }
    const sha256hex = async data => hex(await sha256(data));
    async function hmac(keyBytes, data) {
        const k = await subtle().importKey('raw', keyBytes, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        return new Uint8Array(await subtle().sign('HMAC', k, data));
    }
    async function hkdf(ikm, salt, info, len) {
        const k = await subtle().importKey('raw', ikm, 'HKDF', false, ['deriveBits']);
        return new Uint8Array(await subtle().deriveBits({ name: 'HKDF', hash: 'SHA-256', salt, info: utf8(info) }, k, len * 8));
    }
    /** AES-256-GCM, Ausgabe/Eingabe = Chiffretext ‖ 16 Byte Prüfsumme */
    async function gcm(mode, key, iv, aad, data) {
        const k = await subtle().importKey('raw', key, 'AES-GCM', false, [mode]);
        return new Uint8Array(await subtle()[mode]({ name: 'AES-GCM', iv, additionalData: utf8(aad), tagLength: 128 }, k, data));
    }
    const seal = (key, iv, aad, plain) => gcm('encrypt', key, iv, aad, plain);
    const open = (key, iv, aad, ct) => gcm('decrypt', key, iv, aad, ct);

    /** Ed25519 prüfen; pub/sig als Base64. Alles Ungültige → false */
    async function verify(pubB64, data, sigB64) {
        const pub = unb64(pubB64, 32), sig = unb64(sigB64, 64);
        if (!pub || pub.length !== 32 || !sig || sig.length !== 64) return false;
        try {
            const k = await subtle().importKey('raw', pub, { name: 'Ed25519' }, false, ['verify']);
            return await subtle().verify({ name: 'Ed25519' }, k, sig, data);
        } catch (e) { return false; }
    }
    /** neues Ed25519-Paar für eine Sender-Sitzung: privater Teil nicht auslesbar */
    async function newSigningKey() {
        const pair = await subtle().generateKey({ name: 'Ed25519' }, false, ['sign', 'verify']);
        return { privateKey: pair.privateKey, publicKey: new Uint8Array(await subtle().exportKey('raw', pair.publicKey)) };
    }
    const sign = async (privateKey, data) => new Uint8Array(await subtle().sign({ name: 'Ed25519' }, privateKey, data));

    /** Selbsttest der Browser-Fähigkeiten (E5-Plan Abschnitt 3). Fehlt etwas, gibt es KEINEN schwächeren Ersatz. */
    async function supported() {
        try {
            const S = subtle(), probe = utf8('gc-e2e-probe');
            const ed = await newSigningKey();
            if (ed.publicKey.length !== 32 || !(await verify(b64(ed.publicKey), probe, b64(await sign(ed.privateKey, probe))))) throw new Error('ed');
            const a = await S.generateKey({ name: 'X25519' }, false, ['deriveBits']), c = await S.generateKey({ name: 'X25519' }, false, ['deriveBits']);
            await S.deriveBits({ name: 'X25519', public: c.publicKey }, a.privateKey, 256);
            const okm = await hkdf(await hmac(new Uint8Array(32), probe), new Uint8Array(32), 'probe', 44);
            await open(okm.subarray(0, 32), okm.subarray(32), 'probe', await seal(okm.subarray(0, 32), okm.subarray(32), 'probe', probe));
            return true;
        } catch (e) { throw new GcError(TOO_OLD, 'unsupported'); }
    }

    return {
        TOO_OLD, UNCONFIRMED, UNPROTECTED, GcError, random, utf8, text, hex, unhex, b64, unb64, concat, join, cut, wellFormed, received,
        sha256, sha256hex, hmac, hkdf, seal, open, verify, sign, newSigningKey, supported,
    };
}));
