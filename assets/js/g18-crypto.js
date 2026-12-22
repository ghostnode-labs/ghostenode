/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * Ghost18 – Tresor-Verschlüsselung im Browser (eigene Umsetzung, ohne fremde Bibliothek). Läuft auch in Node (Tests: tools/tests/g18_crypto_test.js).
 *
 * Blockformat = Einstellungs-Abgleich der App VRC Nexus (backend/settingsync.js, Format „NXS2“), damit App und Webseite dieselben Blöcke lesen:
 *   Kopf   "NXS2" | logN | r | p | Salz (16 Byte)        = 23 Byte, als AAD mit-authentifiziert
 *   dann   IV (12 Byte) | GCM-Tag (16 Byte) | Chiffretext  → alles Base64
 *   Schlüssel = scrypt(Passwort als UTF-8, Salz, N = 2^logN, r = 8, p, 32 Byte) → AES-256-GCM. Standard wie die App: logN 17, r 8, p 1 (128 MiB).
 *   Öffnen nur mit logN 17…20, r = 8, p 1…4 (wie die App: schwache Werte von einem manipulierten Server werden abgelehnt).
 * WebCrypto kennt kein scrypt: scrypt ist hier selbst geschrieben nach der Spezifikation RFC 7914 (Salsa20/8, BlockMix, ROMix; PBKDF2-HMAC-SHA-256
 * mit einer Runde über WebCrypto-HMAC). Geprüft gegen Node crypto.scryptSync und Blöcke, die mit der App-Umsetzung erzeugt wurden.
 * Schlüssel: nur als nicht exportierbarer CryptoKey (Schlüsselbund), nie zum Server. Das Passwort wird nach dem Ableiten nicht aufbewahrt.
 * EIN Tresor (assets/js/g18-tresor.js): Keyring.snapshot()/restore() geben die CryptoKeys (nicht exportierbar) für IndexedDB weiter – restore()
 * nimmt nur nicht exportierbare AES-GCM-Schlüssel an. unlockAll() prüft ein Passwort an allen Salzen auf einmal.
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.G18Crypto = api;
}(typeof self !== 'undefined' ? self : this, function (root) {
    'use strict';
    var MAGIC = [0x4e, 0x58, 0x53, 0x32];   // "NXS2"
    var HEAD = 23, MIN = 51;
    var KDF = { logN: 17, r: 8, p: 1 };
    var LIMIT = { logNMin: 17, logNMax: 20 };
    var TOMB_MS = 90 * 86400000;            // Grabsteine wie die App: 90 Tage
    var SAFER = { yes: 0, maybe: 1, no: 2 }; // Grenzen: höher = sicherer

    function subtle() {
        var c = (typeof root !== 'undefined' && root && root.crypto) || (typeof globalThis !== 'undefined' && globalThis.crypto);
        if (!c || !c.subtle) throw new Error('Dieser Browser kann nicht sicher verschlüsseln (WebCrypto fehlt).');
        return c.subtle;
    }
    function rnd(n) {
        var c = (typeof root !== 'undefined' && root && root.crypto) || globalThis.crypto;
        var b = new Uint8Array(n); c.getRandomValues(b); return b;
    }
    function utf8(s) { return new TextEncoder().encode(String(s)); }
    function b64enc(u8) { var s = ''; for (var i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000)); return btoa(s); }
    function b64dec(s) {
        s = String(s || '');
        if (!/^[A-Za-z0-9+/]*={0,2}$/.test(s) || s.length % 4) throw new Error('Kein gültiger Tresor-Block.');
        var bin = atob(s), u = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) u[i] = bin.charCodeAt(i);
        return u;
    }
    function hex(u8) { var s = ''; for (var i = 0; i < u8.length; i++) s += (u8[i] < 16 ? '0' : '') + u8[i].toString(16); return s; }
    function concat(list) { var n = 0, i, o; for (i = 0; i < list.length; i++) n += list[i].length; o = new Uint8Array(n); n = 0; for (i = 0; i < list.length; i++) { o.set(list[i], n); n += list[i].length; } return o; }

    // ---------------------------------------------------------------- scrypt (RFC 7914)

    /**
     * PBKDF2-HMAC-SHA-256 mit genau einer Runde, Block für Block über HMAC (RFC 8018, Abschnitt 5.2: T_i = HMAC(Passwort, Salz || INT32BE(i))).
     * Nicht über deriveBits: Firefox bricht dort bei mehr als 256 Byte ab, scrypt braucht aber p * 128 * r = 1024 Byte. Das Ergebnis ist identisch.
     * Leeres Passwort: HMAC füllt den Schlüssel mit Nullen auf, ein Null-Byte ist also gleichwertig (WebCrypto lehnt leere HMAC-Schlüssel ab).
     */
    async function pbkdf2(pass, salt, bytes) {
        var S = subtle();
        var k = await S.importKey('raw', pass.length ? pass : new Uint8Array(1), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        var n = Math.ceil(bytes / 32), jobs = [], msgs = [], i, m;
        for (i = 1; i <= n; i++) {
            m = new Uint8Array(salt.length + 4); m.set(salt, 0);
            m[salt.length] = i >>> 24; m[salt.length + 1] = i >>> 16; m[salt.length + 2] = i >>> 8; m[salt.length + 3] = i;
            msgs.push(m); jobs.push(S.sign('HMAC', k, m));
        }
        var parts = await Promise.all(jobs), out = new Uint8Array(n * 32);
        for (i = 0; i < n; i++) { m = new Uint8Array(parts[i]); out.set(m, i * 32); m.fill(0); msgs[i].fill(0); }   // Zwischenkopien (Schlüsselteile) nicht liegen lassen
        if (out.length === bytes) return out;
        var cut = out.slice(0, bytes); out.fill(0);
        return cut;
    }

    /** Salsa20/8-Kern auf 16 Wörtern (RFC 7914, Abschnitt 3) – x wird ersetzt */
    function salsa8(x) {
        var x0 = x[0], x1 = x[1], x2 = x[2], x3 = x[3], x4 = x[4], x5 = x[5], x6 = x[6], x7 = x[7],
            x8 = x[8], x9 = x[9], x10 = x[10], x11 = x[11], x12 = x[12], x13 = x[13], x14 = x[14], x15 = x[15], t;
        for (var i = 0; i < 8; i += 2) {
            t = x0 + x12; x4 ^= (t << 7) | (t >>> 25);   t = x4 + x0; x8 ^= (t << 9) | (t >>> 23);
            t = x8 + x4; x12 ^= (t << 13) | (t >>> 19);  t = x12 + x8; x0 ^= (t << 18) | (t >>> 14);
            t = x5 + x1; x9 ^= (t << 7) | (t >>> 25);    t = x9 + x5; x13 ^= (t << 9) | (t >>> 23);
            t = x13 + x9; x1 ^= (t << 13) | (t >>> 19);  t = x1 + x13; x5 ^= (t << 18) | (t >>> 14);
            t = x10 + x6; x14 ^= (t << 7) | (t >>> 25);  t = x14 + x10; x2 ^= (t << 9) | (t >>> 23);
            t = x2 + x14; x6 ^= (t << 13) | (t >>> 19);  t = x6 + x2; x10 ^= (t << 18) | (t >>> 14);
            t = x15 + x11; x3 ^= (t << 7) | (t >>> 25);  t = x3 + x15; x7 ^= (t << 9) | (t >>> 23);
            t = x7 + x3; x11 ^= (t << 13) | (t >>> 19);  t = x11 + x7; x15 ^= (t << 18) | (t >>> 14);
            t = x0 + x3; x1 ^= (t << 7) | (t >>> 25);    t = x1 + x0; x2 ^= (t << 9) | (t >>> 23);
            t = x2 + x1; x3 ^= (t << 13) | (t >>> 19);   t = x3 + x2; x0 ^= (t << 18) | (t >>> 14);
            t = x5 + x4; x6 ^= (t << 7) | (t >>> 25);    t = x6 + x5; x7 ^= (t << 9) | (t >>> 23);
            t = x7 + x6; x4 ^= (t << 13) | (t >>> 19);   t = x4 + x7; x5 ^= (t << 18) | (t >>> 14);
            t = x10 + x9; x11 ^= (t << 7) | (t >>> 25);  t = x11 + x10; x8 ^= (t << 9) | (t >>> 23);
            t = x8 + x11; x9 ^= (t << 13) | (t >>> 19);  t = x9 + x8; x10 ^= (t << 18) | (t >>> 14);
            t = x15 + x14; x12 ^= (t << 7) | (t >>> 25); t = x12 + x15; x13 ^= (t << 9) | (t >>> 23);
            t = x13 + x12; x14 ^= (t << 13) | (t >>> 19); t = x14 + x13; x15 ^= (t << 18) | (t >>> 14);
        }
        x[0] = (x[0] + x0) | 0; x[1] = (x[1] + x1) | 0; x[2] = (x[2] + x2) | 0; x[3] = (x[3] + x3) | 0;
        x[4] = (x[4] + x4) | 0; x[5] = (x[5] + x5) | 0; x[6] = (x[6] + x6) | 0; x[7] = (x[7] + x7) | 0;
        x[8] = (x[8] + x8) | 0; x[9] = (x[9] + x9) | 0; x[10] = (x[10] + x10) | 0; x[11] = (x[11] + x11) | 0;
        x[12] = (x[12] + x12) | 0; x[13] = (x[13] + x13) | 0; x[14] = (x[14] + x14) | 0; x[15] = (x[15] + x15) | 0;
    }

    /** BlockMix_{Salsa20/8, r}: B (32·r Wörter, ab bo) → Y (ab 0); X = 16 Wörter Arbeitsspeicher */
    function blockMix(B, bo, Y, r, X) {
        var i, k, w = 32 * r;
        for (k = 0; k < 16; k++) X[k] = B[bo + w - 16 + k];
        for (i = 0; i < 2 * r; i++) {
            for (k = 0; k < 16; k++) X[k] ^= B[bo + i * 16 + k];
            salsa8(X);
            Y.set(X, ((i & 1) ? r + (i >> 1) : (i >> 1)) * 16);
        }
    }

    /** scrypt(Passwort-Bytes, Salz-Bytes, N, r, p, Länge) → Uint8Array. progress(0…1) optional. Gibt zwischendurch die Hauptschleife frei. */
    async function scrypt(pass, salt, N, r, p, dkLen, progress) {
        if (!(N > 1) || (N & (N - 1)) !== 0 || r < 1 || p < 1) throw new Error('Ungültige scrypt-Werte.');
        var w = 32 * r, bytes = await pbkdf2(pass, salt, p * 128 * r);
        var B = new Uint32Array(p * w), i, j, k, n;
        for (i = 0; i < B.length; i++) B[i] = bytes[i * 4] | (bytes[i * 4 + 1] << 8) | (bytes[i * 4 + 2] << 16) | (bytes[i * 4 + 3] << 24);
        var V = new Uint32Array(w * N), X = new Uint32Array(w), Y = new Uint32Array(w), T = new Uint32Array(16);
        var total = 2 * N * p, done = 0, step = 4096;
        for (n = 0; n < p; n++) {
            X.set(B.subarray(n * w, n * w + w));
            for (i = 0; i < N; i++) {
                V.set(X, i * w);
                blockMix(X, 0, Y, r, T); X.set(Y);
                if ((++done % step) === 0) { if (progress) progress(done / total); await new Promise(function (res) { setTimeout(res, 0); }); }
            }
            for (i = 0; i < N; i++) {
                j = (X[w - 16] >>> 0) & (N - 1);
                for (k = 0; k < w; k++) X[k] ^= V[j * w + k];
                blockMix(X, 0, Y, r, T); X.set(Y);
                if ((++done % step) === 0) { if (progress) progress(done / total); await new Promise(function (res) { setTimeout(res, 0); }); }
            }
            B.set(X, n * w);
        }
        V.fill(0); X.fill(0); Y.fill(0);
        var out = new Uint8Array(B.length * 4);
        for (i = 0; i < B.length; i++) { out[i * 4] = B[i] & 255; out[i * 4 + 1] = (B[i] >>> 8) & 255; out[i * 4 + 2] = (B[i] >>> 16) & 255; out[i * 4 + 3] = (B[i] >>> 24) & 255; }
        B.fill(0); bytes.fill(0);
        var dk = await pbkdf2(pass, out, dkLen);
        out.fill(0);
        if (progress) progress(1);
        return dk;
    }

    // ---------------------------------------------------------------- Blockformat NXS2

    function makeHead(salt, logN, r, p) { return concat([new Uint8Array(MAGIC), new Uint8Array([logN, r, p]), salt]); }

    /** Kopf eines Blocks lesen und prüfen → { head, logN, r, p, salt, id } (wirft bei fremdem Format / unsicheren Werten) */
    function parse(b64) {
        var u = b64dec(b64);
        if (u.length < MIN || u[0] !== MAGIC[0] || u[1] !== MAGIC[1] || u[2] !== MAGIC[2] || u[3] !== MAGIC[3]) throw new Error('Unbekanntes Tresor-Format.');
        var logN = u[4], r = u[5], p = u[6];
        if (logN < LIMIT.logNMin || logN > LIMIT.logNMax || r !== 8 || p < 1 || p > 4) throw new Error('Tresor-Block mit unsicheren Schlüssel-Werten abgelehnt.');
        var salt = u.slice(7, 23);
        return { bytes: u, head: u.slice(0, HEAD), logN: logN, r: r, p: p, salt: salt, id: hex(salt) + ':' + logN + ',' + r + ',' + p };
    }

    /** Passwort + Salz → nicht exportierbarer AES-GCM-Schlüssel */
    async function deriveKey(pass, salt, logN, r, p, progress) {
        var pw = utf8(pass), raw;
        try { raw = await scrypt(pw, salt, Math.pow(2, logN), r, p, 32, progress); } finally { pw.fill(0); }
        try { return await subtle().importKey('raw', raw, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']); }
        finally { raw.fill(0); }
    }

    async function sealWith(obj, key, salt, logN, r, p) {
        var head = makeHead(salt, logN, r, p), iv = rnd(12);
        var ct = new Uint8Array(await subtle().encrypt({ name: 'AES-GCM', iv: iv, additionalData: head, tagLength: 128 }, key, utf8(JSON.stringify(obj))));
        // WebCrypto hängt den Tag hinten an – die App erwartet IV | Tag | Chiffretext
        return b64enc(concat([head, iv, ct.subarray(ct.length - 16), ct.subarray(0, ct.length - 16)]));
    }
    async function openWith(b64, key) {
        var P = parse(b64), u = P.bytes, plain;
        try {
            plain = await subtle().decrypt({ name: 'AES-GCM', iv: u.subarray(23, 35), additionalData: P.head, tagLength: 128 }, key, concat([u.subarray(51), u.subarray(35, 51)]));
        } catch (e) { throw new Error('Falsches Tresor-Passwort (oder beschädigter Block).'); }
        return JSON.parse(new TextDecoder().decode(plain));
    }

    /** einfach: Objekt mit Passwort verschlüsseln (neues Salz, Standardwerte wie die App) */
    async function seal(obj, pass, opt) {
        opt = opt || {};
        var logN = opt.logN || KDF.logN, r = KDF.r, p = opt.p || KDF.p, salt = opt.salt && opt.salt.length === 16 ? opt.salt : rnd(16);
        return sealWith(obj, await deriveKey(pass, salt, logN, r, p), salt, logN, r, p);
    }
    /** einfach: Block mit Passwort öffnen */
    async function open(b64, pass) {
        var P = parse(b64);
        return openWith(b64, await deriveKey(pass, P.salt, P.logN, P.r, P.p));
    }

    /**
     * Schlüsselbund (nur im Speicher): je (Salz, Werte) ein CryptoKey. unlock() leitet für alle übergebenen Blöcke ab und prüft das Passwort an
     * jedem; ohne Blöcke wird ein neues Salz angelegt. Neue Blöcke nutzen das erste Salz (eine scrypt-Rechnung für alle Bereiche).
     */
    function Keyring() { this.keys = new Map(); this.primary = null; }
    Keyring.prototype.unlocked = function () { return this.primary !== null; };
    Keyring.prototype.clear = function () { this.keys.clear(); this.primary = null; };
    Keyring.prototype.unlock = async function (pass, blobs, progress) {
        var parsed = [], seen = {}, i, P, key;
        for (i = 0; i < (blobs || []).length; i++) if (blobs[i]) { P = parse(blobs[i]); if (!seen[P.id]) { seen[P.id] = 1; parsed.push([P, blobs[i]]); } }
        if (!parsed.length) {
            var salt = rnd(16);
            key = await deriveKey(pass, salt, KDF.logN, KDF.r, KDF.p, progress);
            this.keys.set(hex(salt) + ':' + KDF.logN + ',' + KDF.r + ',' + KDF.p, key);
            this.primary = { salt: salt, logN: KDF.logN, r: KDF.r, p: KDF.p, key: key };
            return this;
        }
        for (i = 0; i < parsed.length; i++) {
            P = parsed[i][0];
            key = await deriveKey(pass, P.salt, P.logN, P.r, P.p, progress);
            await openWith(parsed[i][1], key);   // wirft bei falschem Passwort
            this.keys.set(P.id, key);
            if (!this.primary || (P.logN === KDF.logN && P.r === KDF.r && P.p === KDF.p && this.primary.logN !== KDF.logN)) this.primary = { salt: P.salt, logN: P.logN, r: P.r, p: P.p, key: key };
        }
        return this;
    };
    /**
     * EIN Tresor: Passwort an allen übergebenen Blöcken prüfen – je Salz eine scrypt-Rechnung. Salze, deren Block aufgeht, kommen in den Bund;
     * Haupt-Schlüssel (für neue Blöcke) = Salz mit den meisten Blöcken (Gleichstand: Standardwerte). Wirft, wenn keiner aufgeht. Ohne Blöcke: neues Salz.
     * Rückgabe { ok: [Salz-IDs], bad: [Salz-IDs mit anderem Passwort] }.
     */
    Keyring.prototype.unlockAll = async function (pass, blobs, progress) {
        var groups = {}, order = [], i, P, ok = [], bad = [], keys = {};
        for (i = 0; i < (blobs || []).length; i++) {
            if (!blobs[i]) continue;
            try { P = parse(blobs[i]); } catch (e) { continue; }   // fremdes/unsicheres Format: nie zum Entsperren benutzen
            if (!groups[P.id]) { groups[P.id] = { P: P, blob: blobs[i], n: 0 }; order.push(P.id); }
            groups[P.id].n++;
        }
        if (!order.length) { this.clear(); await this.unlock(pass, [], progress); return { ok: [], bad: [] }; }
        for (i = 0; i < order.length; i++) {
            var g = groups[order[i]], gi = i, key;
            key = await deriveKey(pass, g.P.salt, g.P.logN, g.P.r, g.P.p, progress ? function (x) { progress((gi + x) / order.length); } : null);
            try { await openWith(g.blob, key); keys[order[i]] = key; ok.push(order[i]); } catch (e) { bad.push(order[i]); }
        }
        if (!ok.length) throw new Error('Falsches Tresor-Passwort (oder beschädigter Block).');
        var std = function (id) { var q = groups[id].P; return q.logN === KDF.logN && q.r === KDF.r && q.p === KDF.p ? 1 : 0; };
        var best = ok.slice().sort(function (a, b) { return (groups[b].n - groups[a].n) || (std(b) - std(a)); })[0];
        this.clear();
        for (i = 0; i < ok.length; i++) this.keys.set(ok[i], keys[ok[i]]);
        var bp = groups[best].P;
        this.primary = { salt: bp.salt, logN: bp.logN, r: bp.r, p: bp.p, key: keys[best] };
        return { ok: ok, bad: bad };
    };
    /** ID (Salz + Werte) des Haupt-Schlüssels oder '' */
    Keyring.prototype.primaryId = function () { var k = this.primary; return k ? hex(k.salt) + ':' + k.logN + ',' + k.r + ',' + k.p : ''; };
    /** für IndexedDB: nur CryptoKey-Objekte (nicht exportierbar) + Salz/Werte – nie Rohschlüssel. null, wenn gesperrt. */
    Keyring.prototype.snapshot = function () {
        if (!this.primary) return null;
        var ks = []; this.keys.forEach(function (k, id) { ks.push([id, k]); });
        return { v: 1, keys: ks, primary: this.primaryId() };
    };
    /** aus snapshot() zurückholen – nur nicht exportierbare AES-GCM-Schlüssel mit gültiger ID; sonst false (Bund bleibt leer) */
    Keyring.prototype.restore = function (snap) {
        this.clear();
        if (!snap || snap.v !== 1 || !Array.isArray(snap.keys) || typeof snap.primary !== 'string') return false;
        var m = new Map(), i, id, k, rx = /^[0-9a-f]{32}:(\d{1,2}),(\d{1,2}),(\d{1,2})$/;
        for (i = 0; i < snap.keys.length; i++) {
            if (!Array.isArray(snap.keys[i])) return false;
            id = snap.keys[i][0]; k = snap.keys[i][1];
            if (typeof id !== 'string' || !rx.test(id) || !k || k.type !== 'secret' || k.extractable !== false || !k.algorithm || k.algorithm.name !== 'AES-GCM'
                || !k.usages || k.usages.indexOf('decrypt') < 0 || k.usages.indexOf('encrypt') < 0) return false;
            m.set(id, k);
        }
        var pm = rx.exec(snap.primary);
        if (!pm || !m.has(snap.primary)) return false;
        var salt = new Uint8Array(16);
        for (i = 0; i < 16; i++) salt[i] = parseInt(snap.primary.substr(i * 2, 2), 16);
        var logN = +pm[1], r = +pm[2], p = +pm[3];
        if (logN < LIMIT.logNMin || logN > LIMIT.logNMax || r !== 8 || p < 1 || p > 4) return false;
        this.keys = m;
        this.primary = { salt: salt, logN: logN, r: r, p: p, key: m.get(snap.primary) };
        return true;
    };
    /** kann dieser Schlüsselbund den Block öffnen (Salz bekannt)? */
    Keyring.prototype.knows = function (b64) { try { return this.keys.has(parse(b64).id); } catch (e) { return false; } };
    Keyring.prototype.open = async function (b64) {
        var P = parse(b64), key = this.keys.get(P.id);
        if (!key) throw new Error('Neu entsperren nötig (Block mit anderem Salz).');
        return openWith(b64, key);
    };
    Keyring.prototype.seal = async function (obj) {
        if (!this.primary) throw new Error('Tresor ist gesperrt.');
        var k = this.primary;
        return sealWith(obj, k.key, k.salt, k.logN, k.r, k.p);
    };

    // ---------------------------------------------------------------- Inhalt eines Bereichs (Klartext nur im Browser)

    /** leerer Inhalt eines Bereichs */
    function empty(kind) { return { v: 1, kind: String(kind), at: 0, device: '', data: { items: [], settings: {} } }; }
    /** geöffneten Inhalt prüfen: Bereich muss passen (Schutz gegen vertauschte Blöcke) */
    function checkDoc(doc, kind) {
        if (!doc || typeof doc !== 'object' || doc.v !== 1 || doc.kind !== kind || !doc.data || typeof doc.data !== 'object') throw new Error('Der Block gehört nicht zu diesem Bereich.');
        if (!Array.isArray(doc.data.items)) doc.data.items = [];
        if (!doc.data.settings || typeof doc.data.settings !== 'object' || Array.isArray(doc.data.settings)) doc.data.settings = {};
        return doc;
    }

    /**
     * Zusammenführen bei Konflikt (hier UND auf dem Server geändert): je Eintrag (id) gewinnt die jüngere Änderung (at), Gleichstand → Server;
     * gelöschte Einträge bleiben 90 Tage als Grabstein. Grenzen (kind „limits“): es gewinnt immer die SICHERERE Stufe, und eine harte Grenze
     * wird nicht durch einen Grabstein entfernt – ein anderes Gerät darf nur sicherer machen. Einstellungen: der jüngere Stand.
     */
    function merge(kind, mine, theirs, now) {
        now = now || Date.now();
        var out = empty(kind), map = {}, order = [], add = function (it, src) {
            if (!it || typeof it !== 'object' || typeof it.id !== 'string' || !it.id) return;
            var o = map[it.id];
            if (!o) { map[it.id] = { it: it, src: src }; order.push(it.id); return; }
            var a = o.it, b = it, win = (+b.at || 0) > (+a.at || 0) || ((+b.at || 0) === (+a.at || 0) && src === 'theirs') ? b : a;
            if (kind === 'limits') {
                var la = a.del ? -1 : (SAFER[a.level] !== undefined ? SAFER[a.level] : 1), lb = b.del ? -1 : (SAFER[b.level] !== undefined ? SAFER[b.level] : 1);
                if ((a.del || b.del) && Math.max(la, lb) === SAFER.no) win = la === SAFER.no ? a : b;   // harte Grenze bleibt
                else if (!a.del && !b.del && la !== lb) win = Object.assign({}, win, { level: la > lb ? a.level : b.level });
            }
            map[it.id] = { it: win, src: win === b ? src : o.src };
        };
        (theirs && theirs.data && theirs.data.items || []).forEach(function (x) { add(x, 'theirs'); });
        (mine && mine.data && mine.data.items || []).forEach(function (x) { add(x, 'mine'); });
        order.forEach(function (id) { var it = map[id].it; if (!(it.del && now - (+it.at || 0) > TOMB_MS)) out.data.items.push(it); });
        var ma = mine && +mine.at || 0, ta = theirs && +theirs.at || 0;
        var src = ma > ta ? mine : (theirs || mine);
        out.data.settings = Object.assign({}, src && src.data && src.data.settings || {});
        out.at = Math.max(ma, ta, 0);
        return out;
    }

    // ---------------------------------------------------------------- E3: Teilen Ende-zu-Ende (ECDH P-256 + HKDF-SHA-256 + AES-256-GCM)
    // Block: "G18E" | 1 | Fingerabdruck Absender (8) | Fingerabdruck Empfänger (8) | Salz (16) | IV (12) | Chiffretext + Tag (16)
    // Schlüssel = HKDF-SHA-256(ECDH(eigener privater, fremder öffentlicher Schlüssel), Salz, "ghost18-share-v1:" + Art); Kopf (37 Byte) = AAD.
    // Statisch-statisch: nur wer einen der beiden privaten Schlüssel hat, kann lesen oder schreiben. Fingerabdruck = SHA-256(Rohschlüssel)[0..8].
    var SMAGIC = [0x47, 0x31, 0x38, 0x45], SHEAD = 37, SMIN = 65;
    var EC = { name: 'ECDH', namedCurve: 'P-256' };

    async function fp(pubB64) { return hex(new Uint8Array(await subtle().digest('SHA-256', b64dec(pubB64))).subarray(0, 8)); }
    /** neues Schlüsselpaar → { priv: CryptoKey (nicht exportierbar), pkcs8: Base64 (nur für den Tresor), pub: Base64 (65 Byte, unkomprimiert) } */
    async function genKeys() {
        var S = subtle(), kp = await S.generateKey(EC, true, ['deriveBits']);
        var pk = new Uint8Array(await S.exportKey('pkcs8', kp.privateKey)), pub = new Uint8Array(await S.exportKey('raw', kp.publicKey));
        var out = { priv: await S.importKey('pkcs8', pk, EC, false, ['deriveBits']), pkcs8: b64enc(pk), pub: b64enc(pub) };
        pk.fill(0);
        return out;
    }
    /** privaten Schlüssel aus dem Tresor (PKCS#8, Base64) als nicht exportierbaren CryptoKey laden */
    async function importPriv(pkcs8B64) { var u = b64dec(pkcs8B64); try { return await subtle().importKey('pkcs8', u, EC, false, ['deriveBits']); } finally { u.fill(0); } }
    async function shareKey(myPriv, peerPubB64, salt, kind) {
        var S = subtle(), peer = await S.importKey('raw', b64dec(peerPubB64), EC, false, []);
        var bits = new Uint8Array(await S.deriveBits({ name: 'ECDH', public: peer }, myPriv, 256));
        try {
            var hk = await S.importKey('raw', bits, { name: 'HKDF' }, false, ['deriveKey']);
            return await S.deriveKey({ name: 'HKDF', hash: 'SHA-256', salt: salt, info: utf8('ghost18-share-v1:' + kind) }, hk, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
        } finally { bits.fill(0); }
    }
    function fpBytes(h) { var u = new Uint8Array(8); for (var i = 0; i < 8; i++) u[i] = parseInt(h.substr(i * 2, 2), 16); return u; }
    /** Objekt für eine Person verschlüsseln. opt.salt/opt.iv nur für Testvektoren. */
    async function shareSeal(obj, kind, myPriv, myPubB64, peerPubB64, opt) {
        opt = opt || {};
        var salt = opt.salt || rnd(16), iv = opt.iv || rnd(12);
        var head = concat([new Uint8Array(SMAGIC), new Uint8Array([1]), fpBytes(await fp(myPubB64)), fpBytes(await fp(peerPubB64)), salt]);
        var key = await shareKey(myPriv, peerPubB64, salt, kind);
        var ct = new Uint8Array(await subtle().encrypt({ name: 'AES-GCM', iv: iv, additionalData: head, tagLength: 128 }, key, utf8(JSON.stringify(obj))));
        return b64enc(concat([head, iv, ct]));
    }
    /** Kopf eines geteilten Blocks → { from, to } (Fingerabdrücke, hex) – wirft bei fremdem Format */
    function shareParse(b64) {
        var u = b64dec(b64);
        if (u.length < SMIN || u[0] !== SMAGIC[0] || u[1] !== SMAGIC[1] || u[2] !== SMAGIC[2] || u[3] !== SMAGIC[3] || u[4] !== 1) throw new Error('Unbekanntes Format.');
        return { bytes: u, from: hex(u.subarray(5, 13)), to: hex(u.subarray(13, 21)) };
    }
    /** geteilten Block öffnen: eigener privater Schlüssel + öffentlicher Schlüssel des Absenders; Fingerabdrücke müssen passen */
    async function shareOpen(b64, kind, myPriv, myPubB64, senderPubB64) {
        var P = shareParse(b64), u = P.bytes;
        if (P.to !== await fp(myPubB64) || P.from !== await fp(senderPubB64)) throw new Error('Der Block gehört zu anderen Schlüsseln.');
        var key = await shareKey(myPriv, senderPubB64, u.subarray(21, 37), kind), plain;
        try { plain = await subtle().decrypt({ name: 'AES-GCM', iv: u.subarray(37, 49), additionalData: u.subarray(0, 37), tagLength: 128 }, key, u.subarray(49)); }
        catch (e) { throw new Error('Block nicht lesbar (falscher Schlüssel oder verändert).'); }
        return JSON.parse(new TextDecoder().decode(plain));
    }

    return { KDF: KDF, LIMIT: LIMIT, scrypt: scrypt, deriveKey: deriveKey, parse: parse, seal: seal, open: open, sealWith: sealWith, openWith: openWith,
        Keyring: Keyring, empty: empty, checkDoc: checkDoc, merge: merge, b64enc: b64enc, b64dec: b64dec, utf8: utf8, hex: hex,
        fp: fp, genKeys: genKeys, importPriv: importPriv, shareSeal: shareSeal, shareOpen: shareOpen, shareParse: shareParse };
}));
