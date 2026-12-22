/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B3 – Schlüsselableitung aus dem Sicherungs-Passwort: scrypt (RFC 7914), eigene Umsetzung ohne fremde Bibliothek
 * (der Rechenkern steht zeichengleich in einem zweiten eigenen Modul; der Test hält beide gleich). PBKDF2 mit einer Runde läuft über
 * WebCrypto-HMAC. Geprüft gegen die Testvektoren aus RFC 7914 und gegen Node crypto.scryptSync (tools/tests/gchat_store_test.js).
 *
 * Dieselbe Datei ist Modul (window.GnScrypt / require) UND Worker: new Worker(<diese Datei>, { name: 'gn-scrypt' }). So braucht der
 * Worker kein importScripts. Bei „require-trusted-types-for 'script'“ wird die Adresse über die Policy „gn-scrypt“ freigegeben.
 *
 *   scrypt(passBytes, saltBytes, N, r, p, länge, fortschritt?) → Uint8Array   (ohne Grenzen, im aufrufenden Faden)
 *   derive(passwort, salz, { logN, r, p }, { worker?, progress?, timeoutMs?, signal? }) → Uint8Array(32)
 *       Passwort wird NFKC-normalisiert, UTF-8. Nur logN 17…20, r 8, p 1…4 (sonst code 'params'): ein manipulierter Server darf keine
 *       schwachen Werte vorgeben. Im Browser rechnet ein Worker. code 'memory' = zu wenig Arbeitsspeicher, code 'worker' = Worker
 *       lässt sich nicht starten. Es gibt keinen schwächeren Ersatz. signal (AbortSignal) beendet den Worker sofort: code 'aborted'.
 *       Speicher: 128 · r · 2^logN Byte = 128 MB bei den eigenen Werten; 1 GB bei logN 20 aus einer fremden Sicherung.
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.GnScrypt = api;
}(typeof self !== 'undefined' ? self : this, function (root) {
    'use strict';
    var DEFAULT = Object.freeze({ logN: 17, r: 8, p: 1 });
    var LIMIT = Object.freeze({ logNMin: 17, logNMax: 20, r: 8, pMax: 4 });
    var TEXT = {
        params: 'Die Werte für die Schlüsselableitung sind ungültig oder zu schwach.',
        memory: 'Dieses Gerät hat nicht genug freien Arbeitsspeicher für die Schlüsselableitung. Schließe andere Tabs und versuche es noch einmal.',
        worker: 'Die Schlüsselableitung lässt sich in diesem Browser nicht starten.',
        aborted: 'Abgebrochen.',
        crypto: 'Dieser Browser kann nicht sicher verschlüsseln (WebCrypto fehlt).',
    };
    function fail(code) { var e = new Error(TEXT[code]); e.name = 'GnScryptError'; e.code = code; return e; }
    function subtle() {
        var c = (root && root.crypto) || (typeof globalThis !== 'undefined' && globalThis.crypto);
        if (!c || !c.subtle) throw fail('crypto');
        return c.subtle;
    }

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
        if (!(N > 1) || (N & (N - 1)) !== 0 || r < 1 || p < 1) throw fail('params');
        var w = 32 * r, bytes = await pbkdf2(pass, salt, p * 128 * r);
        var B = new Uint32Array(p * w), i, j, k, n;
        for (i = 0; i < B.length; i++) B[i] = bytes[i * 4] | (bytes[i * 4 + 1] << 8) | (bytes[i * 4 + 2] << 16) | (bytes[i * 4 + 3] << 24);
        var V, X, Y, T;
        try { V = new Uint32Array(w * N); X = new Uint32Array(w); Y = new Uint32Array(w); T = new Uint32Array(16); }
        catch (e) { throw fail('memory'); }   // nie ersatzweise schwächere Werte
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

    // ---------------------------------------------------------------- Passwort → Schlüssel
    function checkParams(k) {
        var logN = k && k.logN, r = k && k.r, p = k && k.p;
        if (!Number.isInteger(logN) || !Number.isInteger(p) || logN < LIMIT.logNMin || logN > LIMIT.logNMax || r !== LIMIT.r || p < 1 || p > LIMIT.pMax) throw fail('params');
        return { logN: logN, r: r, p: p };
    }
    var passwordBytes = function (password) { return new TextEncoder().encode(String(password).normalize('NFKC')); };

    // nur beim Laden als <script> bekannt: die eigene Adresse samt Versions-Anhang
    var SCRIPT_URL = typeof document !== 'undefined' && document.currentScript ? document.currentScript.src : '';
    var policy = null;
    function workerUrl(url) {
        if (!root.trustedTypes || !root.trustedTypes.createPolicy) return url;
        // die Policy gibt nur genau die Adresse dieser Datei frei (bzw. die beim ersten Aufruf von der Seite genannte)
        if (!policy) {
            var allowed = url;
            policy = root.trustedTypes.createPolicy('gn-scrypt', { createScriptURL: function (u) { if (u !== allowed) throw fail('worker'); return u; } });
        }
        return policy.createScriptURL(url);
    }
    function inWorker(url, job, progress, timeoutMs, signal) {
        return new Promise(function (resolve, reject) {
            var w, timer = null, stop = function () { done(fail('aborted')); };
            var done = function (err, value) {
                if (timer) clearTimeout(timer);
                if (signal) signal.removeEventListener('abort', stop);
                try { w.terminate(); } catch (e) { /* schon beendet */ }
                if (err) reject(err); else resolve(value);
            };
            try { w = new Worker(workerUrl(url), { name: 'gn-scrypt' }); } catch (e) { job.pass.fill(0); reject(fail('worker')); return; }
            w.onmessage = function (ev) {
                var m = ev.data || {};
                if (typeof m.progress === 'number') { if (progress) progress(m.progress); return; }
                if (m.key) done(null, new Uint8Array(m.key)); else done(fail(TEXT[m.error] ? m.error : 'worker'));
            };
            w.onerror = function (ev) { if (ev && ev.preventDefault) ev.preventDefault(); done(fail('worker')); };
            w.onmessageerror = function () { done(fail('worker')); };
            if (signal) signal.addEventListener('abort', stop);
            if (timeoutMs) timer = setTimeout(function () { done(fail('worker')); }, timeoutMs);
            try { w.postMessage(job, [job.pass.buffer]); } catch (e) { job.pass.fill(0); done(fail('worker')); }
        });
    }

    async function derive(password, salt, params, opts) {
        var k = checkParams(params), o = opts || {};
        if (!(salt instanceof Uint8Array) || salt.length < 16) throw fail('params');
        if (o.signal && o.signal.aborted) throw fail('aborted');
        var pass = passwordBytes(password);
        var useWorker = o.worker !== false && typeof Worker === 'function' && typeof document !== 'undefined';
        if (useWorker) {
            var url = typeof o.worker === 'string' ? new URL(o.worker, document.baseURI).href : SCRIPT_URL;
            if (!url) { pass.fill(0); throw fail('worker'); }
            return inWorker(url, { pass: pass, salt: salt.slice(), N: Math.pow(2, k.logN), r: k.r, p: k.p, len: 32 }, o.progress, o.timeoutMs === undefined ? 180000 : o.timeoutMs, o.signal);
        }
        var step = function (x) { if (o.signal && o.signal.aborted) throw fail('aborted'); if (o.progress) o.progress(x); };
        try { return await scrypt(pass, salt, Math.pow(2, k.logN), k.r, k.p, 32, step); } finally { pass.fill(0); }
    }

    // ---------------------------------------------------------------- Worker-Seite
    if (typeof WorkerGlobalScope !== 'undefined' && root instanceof WorkerGlobalScope && root.name === 'gn-scrypt') {
        root.onmessage = async function (ev) {
            var j = ev.data;
            try {
                var key = await scrypt(j.pass, j.salt, j.N, j.r, j.p, j.len, function (x) { root.postMessage({ progress: x }); });
                root.postMessage({ key: key.buffer }, [key.buffer]);
            } catch (e) {
                root.postMessage({ error: e && e.code ? e.code : e instanceof RangeError ? 'memory' : 'worker' });
            } finally { if (j && j.pass) j.pass.fill(0); }
        };
    }

    return { DEFAULT: DEFAULT, LIMIT: LIMIT, scrypt: scrypt, derive: derive, checkParams: checkParams, passwordBytes: passwordBytes };
}));
