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

    // ---------------------------------------------------------------- Verteilen (wie roomcrypt.js/albums.js der App)
    const NET_STOP = 3, IDLE = 5;
    /** ein Schub: send(person) → Geräte, für höchstens max der Liste. Vorübergehender Fehler (error.retry/net: kein Netz, Anfragegrenze) → bleibt
     *  vorgemerkt, nach 3 in Folge aufhören; gesperrt → sofort aufhören; jeder andere Fehler ist endgültig.
     *  → { rest, done, skipped, held: Entscheidung offen, sent: { person: [Geräte] } } */
    async function deliver(list, max, send) {
        const done = [], later = [], skipped = [], held = [], sent = Object.create(null);
        let net = 0;
        for (const u of list.slice(0, max || undefined)) {
            try { sent[u] = await send(u); done.push(u); net = 0; }
            catch (e) {
                if (e && e.code === 'locked') break;
                if (e && (e.retry === true || e.net === true)) { later.push(u); if (++net >= NET_STOP) break; continue; }
                done.push(u); skipped.push(u); if (e && e.code === 'TRUST') held.push(u); net = 0;
            }
        }
        return { rest: list.filter(u => !done.includes(u) && !later.includes(u)).concat(later), done: done.length, skipped, held, sent };
    }
    /** Rest im Hintergrund: step() → Zahl der Erledigten, < 0 = fertig/ungültig; nach 5 Runden ohne Fortschritt Schluss */
    async function drain(step, pauseMs) {
        for (let idle = 0; idle < IDLE;) {
            await new Promise(r => { setTimeout(r, pauseMs); });
            const n = await step();
            if (n < 0) return;
            idle = n ? 0 : idle + 1;
        }
    }
    /** höchstens ein Hintergrund-Lauf je Ziel. running = Map Ziel → Lauf; step läuft unter der Sende-Sperre lock(fn) */
    function background(running, id, pauseMs, lock, step) {
        if (running.has(id)) return;
        const end = () => { if (running.get(id) === run) running.delete(id); };
        // schon unter der Sperre austragen: wer danach etwas vormerkt, startet einen neuen Lauf
        const run = drain(() => lock(async () => { const n = await step(); if (n < 0) end(); return n; }), pauseMs).catch(() => { /* Rest beim nächsten Senden */ }).finally(end);
        running.set(id, run);
    }

    // ---------------------------------------------------------------- Mitglieder und Geräte (wie noteMembers/noteUnlisted der App)
    const own = (o, k) => (o && Object.prototype.hasOwnProperty.call(o, k) ? o[k] : undefined);
    /** { person: [Geräte] } aus einer Mitgliederliste der Webseite */
    const devMap = members => Object.fromEntries(members.map(m => [m.vrc_id.toLowerCase(), (m.devices || []).map(d => d && d.device).filter(x => typeof x === 'string').sort()]));
    /** führt die Webseite für mich noch andere Geräte als dieses? */
    const otherDevices = (members, id) => ((devMap(members))[id.me] || []).some(x => x !== id.device);
    /** Liste merken. Neue Personen und neue Geräte bleiben in s.news/s.newsDev vorgemerkt, bis die Anzeige sie abholt (takeNews) */
    function noteMembers(s, devs, me) {
        const news = new Set(s.news || []), dev = new Set(s.newsDev || []);
        if (s.known) for (const u of Object.keys(devs)) {
            if (u === me) continue;
            if (!s.known.includes(u)) news.add(u);
            else if (s.knownDev && devs[u].some(x => !(own(s.knownDev, u) || []).includes(x))) dev.add(u);
        }
        Object.assign(s, { known: Object.keys(devs), knownDev: devs, news: [...news], newsDev: [...dev] });
    }
    /** Geräte, die den Schlüssel über den Privat-Chat bekommen haben, in der Mitgliederliste aber fehlen → genauso als neues Gerät melden */
    function noteUnlisted(s, sent) {
        const dev = new Set(s.newsDev || []);
        if (s.knownDev) for (const u of Object.keys(sent)) if (sent[u].some(x => !(own(s.knownDev, u) || []).includes(x))) dev.add(u);
        s.newsDev = [...dev];
    }
    function takeNews(s) { const r = { newMembers: s.news || [], newDevices: s.newsDev || [] }; s.news = []; s.newsDev = []; return r; }

    // ---------------------------------------------------------------- Melden
    /** Antworten der Webseite: Meldung nicht nachprüfbar · schon gemeldet */
    const NOPROOF = /Signatur|Zeitstempel|^Bild fehlt/, AGAIN = /^Schon gemeldet/;
    /** Zusatzangaben einer Meldung; eine Webseite, die sie nicht kennt, übergeht sie */
    const reportBody = (body, key, category) => Object.assign(body, key ? { ik_sig: key } : {}, category === 'minor' ? { category } : {});
    /** Meldung ohne Nachweis abgeben und genau das auch sagen; hint = wenn die Webseite das nicht annimmt */
    async function sendUnverified(send, hint) {
        let d;
        try { d = await send(); } catch (e) { throw NOPROOF.test(String(e && e.message)) ? new GcError(hint, 'report') : e; }
        if (d && (d.verified || AGAIN.test(String(d.msg)))) return d;   // die Webseite konnte es doch prüfen / kennt die Meldung schon
        return Object.assign({}, d, { verified: false, msg: d && d.unverified && d.msg ? d.msg : 'Gemeldet – als „nicht bestätigt“.' });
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

    /** y-Werte der Punkte kleiner Ordnung auf Edwards25519 (0, 1, −1, zwei der Ordnung 8), 32 Byte little-endian */
    const LOW_ORDER = new Set(['00'.repeat(32), '01' + '00'.repeat(31), 'ec' + 'ff'.repeat(30) + '7f',
        '26e8958fc2b227b045c3f489f2ef98f0d5dfac05d3c63339b13802886d53fc05', 'c7176a703d4dd84fba3c0b760d10670f2a2053fa2c39ccc64ec7fd7792ac037a']);
    /** kleine Ordnung oder nicht eindeutig kodiert (y ≥ p)? */
    function weakPoint(b) {
        const y = b.slice(0, 32);
        y[31] &= 0x7f;
        return LOW_ORDER.has(hex(y)) || (y[0] >= 0xed && y[31] === 0x7f && y.subarray(1, 31).every(x => x === 0xff));
    }
    /** Schlüssel, deren höchste 5 Bytes alle 0 sind (Zufall: 1 zu 2^39), bringen WebKit unter Linux zum Absturz → gar nicht erst übergeben */
    const crashy = b => !(b[31] & 0x7f) && b.subarray(27, 31).every(x => x === 0);
    /**
     * Ed25519 prüfen; pub/sig als Base64. Alles Ungültige → false. Schwache Punkte in Schlüssel und Signatur lehnt die Webseite (libsodium)
     * bei Meldungen ab, WebCrypto nicht überall: ohne diese Prüfung gäbe es „bestätigte“ Nachrichten, die sich nicht melden lassen.
     */
    async function verify(pubB64, data, sigB64) {
        const pub = unb64(pubB64, 32), sig = unb64(sigB64, 64);
        if (!pub || pub.length !== 32 || !sig || sig.length !== 64 || weakPoint(pub) || weakPoint(sig) || crashy(pub)) return false;
        try {
            const k = await subtle().importKey('raw', pub, { name: 'Ed25519' }, false, ['verify']);
            return await subtle().verify({ name: 'Ed25519' }, k, sig, data);
        } catch (e) { return false; }
    }
    /** Schlüsselpaar, ohne Angabe nicht auslesbar. WebKit bricht das Erzeugen bei 1 von 256 mit OperationError ab (würde der private Schlüssel mit
     *  0x00 beginnen) → bis zu 4 Versuche, danach der Fehler des Browsers */
    async function newPair(name, usages, extractable) {
        for (let left = 3; ; left--) {
            try { return await subtle().generateKey({ name }, extractable === true, usages); } catch (e) { if (!left || !e || e.name !== 'OperationError') throw e; }
        }
    }
    /** neues Ed25519-Paar für eine Sender-Sitzung: privater Teil nicht auslesbar */
    async function newSigningKey() {
        const pair = await newPair('Ed25519', ['sign', 'verify']);
        return { privateKey: pair.privateKey, publicKey: new Uint8Array(await subtle().exportKey('raw', pair.publicKey)) };
    }
    const sign = async (privateKey, data) => new Uint8Array(await subtle().sign({ name: 'Ed25519' }, privateKey, data));

    /** Selbsttest der Browser-Fähigkeiten (E5-Plan Abschnitt 3). Fehlt etwas, gibt es KEINEN schwächeren Ersatz. */
    async function supported() {
        try {
            const S = subtle(), probe = utf8('gc-e2e-probe');
            const ed = await newSigningKey();
            if (ed.publicKey.length !== 32 || !(await verify(b64(ed.publicKey), probe, b64(await sign(ed.privateKey, probe))))) throw new Error('ed');
            const a = await newPair('X25519', ['deriveBits']), c = await newPair('X25519', ['deriveBits']);
            await S.deriveBits({ name: 'X25519', public: c.publicKey }, a.privateKey, 256);
            const okm = await hkdf(await hmac(new Uint8Array(32), probe), new Uint8Array(32), 'probe', 44);
            await open(okm.subarray(0, 32), okm.subarray(32), 'probe', await seal(okm.subarray(0, 32), okm.subarray(32), 'probe', probe));
            return true;
        } catch (e) { throw new GcError(TOO_OLD, 'unsupported'); }
    }

    return {
        TOO_OLD, UNCONFIRMED, UNPROTECTED, GcError, random, utf8, text, hex, unhex, b64, unb64, concat, join, cut, wellFormed, received,
        sha256, sha256hex, hmac, hkdf, seal, open, verify, sign, newPair, newSigningKey, supported, crashy,
        deliver, background, devMap, otherDevices, noteMembers, noteUnlisted, takeNews, NOPROOF, AGAIN, reportBody, sendUnverified,
    };
}));
