// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B3 – Prüfungen ohne Browser: node tools/tests/gchat_store_test.js
// scrypt gegen die Testvektoren aus RFC 7914 und gegen Node, Grenzen der Ableitung, klarer Fehler des Speichers ohne IndexedDB.
// Der Speicher selbst braucht einen Browser: node tools/tests/gchat_store_browser.js [chromium|firefox|webkit]
'use strict';
const assert = require('assert');
const nc = require('crypto');
const path = require('path');
const S = require(path.join(__dirname, '..', '..', 'assets', 'js', 'gn-scrypt.js'));
const Store = require(path.join(__dirname, '..', '..', 'assets', 'js', 'gchat-store.js'));

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + (e && e.message)); } }
const bytes = s => new TextEncoder().encode(s);
const hex = async (pw, salt, N, r, p, len) => Buffer.from(await S.scrypt(bytes(pw), bytes(salt), N, r, p, len)).toString('hex');
const code = async (fn, c) => { try { await fn(); } catch (e) { assert.strictEqual(e.code, c, e.message); return; } throw new Error('kein Fehler'); };

(async () => {
    // RFC 7914, Abschnitt 12 (der vierte Vektor braucht 1 GB Arbeitsspeicher: nur mit SCRYPT_BIG=1)
    const RFC = [
        ['', '', 16, 1, 1, '77d6576238657b203b19ca42c18a0497f16b4844e3074ae8dfdffa3fede21442fcd0069ded0948f8326a753a0fc81f17e8d3e0fb2e0d3628cf35e20c38d18906'],
        ['password', 'NaCl', 1024, 8, 16, 'fdbabe1c9d3472007856e7190d01e9fe7c6ad7cbc8237830e77376634b3731622eaf30d92e22a3886ff109279d9830dac727afb94a83ee6d8360cbdfa2cc0640'],
        ['pleaseletmein', 'SodiumChloride', 16384, 8, 1, '7023bdcb3afd7348461c06cd81fd38ebfda8fbba904f8e3ea9b543f6545da1f2d5432955613f0fcf62d49705242a9af9e61e85dc0d651e40dfcf017b45575887'],
    ];
    if (process.env.SCRYPT_BIG) RFC.push(['pleaseletmein', 'SodiumChloride', 1048576, 8, 1, '2101cb9b6a511aaeaddbbe09cf70f881ec568d574a2ffd4dabe5ee9820adaa478e56fd8f4ba5d09ffa1c6d927c40f4c337304049e8a952fbcbf45c6fa77a41a4']);
    for (let i = 0; i < RFC.length; i++) {
        const [pw, salt, N, r, p, want] = RFC[i];
        await t('scrypt: RFC-7914-Vektor ' + (i + 1) + ' (N=' + N + ', r=' + r + ', p=' + p + ')', async () => assert.strictEqual(await hex(pw, salt, N, r, p, 64), want));
    }
    const salt = new Uint8Array(16).fill(9);
    const node = pw => nc.scryptSync(pw, Buffer.from(salt), 32, { N: 1 << 17, r: 8, p: 1, maxmem: 200 << 20 }).toString('hex');
    await t('derive: N=2^17 wie Node, NFC und NFD ergeben denselben Schlüssel', async () => {
        const nfc = 'äöü ✓'.normalize('NFC'), nfd = nfc.normalize('NFD');
        assert.notStrictEqual(nfc, nfd);
        const a = Buffer.from(await S.derive(nfc, salt, S.DEFAULT)).toString('hex');
        const b = Buffer.from(await S.derive(nfd, salt, S.DEFAULT)).toString('hex');
        assert.strictEqual(a, b);
        assert.strictEqual(a, node(nfc.normalize('NFKC')));
    });
    await t('derive: schwache oder fremde Werte werden abgelehnt', async () => {
        for (const bad of [{ logN: 16, r: 8, p: 1 }, { logN: 21, r: 8, p: 1 }, { logN: 17, r: 1, p: 1 }, { logN: 17, r: 8, p: 5 }, { logN: 17, r: 8, p: 0 }, { logN: '17', r: 8, p: 1 }, null]) {
            await code(() => S.derive('passwort', salt, bad), 'params');
        }
        await code(() => S.derive('passwort', new Uint8Array(8), S.DEFAULT), 'params');
        await code(() => S.scrypt(bytes('a'), bytes('b'), 1000, 8, 1, 32), 'params');
    });
    await t('derive: Abbruch', async () => {
        const c = new AbortController();
        await code(() => S.derive('passwort', salt, S.DEFAULT, { signal: c.signal, progress: () => c.abort() }), 'aborted');
        await code(() => S.derive('passwort', salt, S.DEFAULT, { signal: c.signal }), 'aborted');
    });
    await t('Rechenkern zeichengleich mit dem zweiten Modul', async () => {
        const read = f => require('fs').readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', f), 'utf8');
        const part = (s, from, to) => { const i = s.indexOf(from), j = s.indexOf(to, i); assert.ok(i > 0 && j > i, from); return s.slice(i, j); };
        const a = read('gn-scrypt.js'), b = read('g18-crypto.js');
        for (const [from, to] of [['async function pbkdf2(', '/** Salsa'], ['function salsa8(', '/** scrypt('], ['var total = 2 * N * p', '// ------']]) assert.strictEqual(part(a, from, to).trim(), part(b, from, to).trim());
    });
    await t('derive: zu wenig Arbeitsspeicher → code „memory“', async () => {
        const Real = global.Uint32Array;
        global.Uint32Array = class extends Real { constructor(a) { if (typeof a === 'number' && a > 1e6) throw new RangeError('x'); super(a); } };
        try { await code(() => S.derive('passwort', salt, S.DEFAULT), 'memory'); } finally { global.Uint32Array = Real; }
    });
    await t('Speicher ohne IndexedDB: klarer Fehler „storage“, nichts Stilles', async () => {
        await code(() => Store.open({ uid: 'usr_x' }), 'storage');
        await code(() => Store.wipe('usr_x'), 'storage');
    });
    console.log((n - fails) + '/' + n + ' Tests bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL Abbruch – ' + e.stack); process.exit(1); });
