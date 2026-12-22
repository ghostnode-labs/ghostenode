// SPDX-License-Identifier: AGPL-3.0-only
// Tests: Ghost18-Tresor – Verschlüsselung im Browser (assets/js/g18-crypto.js), nur Node-Bordmittel: node tools/tests/g18_crypto_test.js
// Testvektoren A/B wurden mit der App-Umsetzung erzeugt (VRC Nexus apps/vrc-nexus/backend/settingsync.js, SettingSync.prototype.seal, Format NXS2,
// scrypt N=2^17 r=8 p=1) – die Webseite muss sie öffnen können; umgekehrt öffnet Node mit derselben Rechnung wie die App, was die Webseite verschlüsselt.
'use strict';
const assert = require('assert');
const nc = require('crypto');
const path = require('path');
const C = require(path.join(__dirname, '..', '..', 'assets', 'js', 'g18-crypto.js'));

const APP_A = 'TlhTMhEIAQcHBwcHBwcHBwcHBwcHBwd+zPECEBfM5iniX7OvSUjUaGpaBYB7cU3PFMb7c/GKhOA8CRuIWfvHWmfPTzXy2ASyByRgwfECX/sfO9V0NdZny1l9PHxkdjXSYwT2ucu7hjXrb97ab+d6872hn0e+fEFUi6tq9yDKfGYvQS77FEH1036y53jTak6WoarTclMB7FHCRNZ8OAcg1So8Gj41zgRzsa0MYarn/+Dlvys59ELLztwKmeFZ5sVTwsZIW1A/MIyc4M9zzrpJNEB3AOyKlEh3V/GV';
const APP_A_PW = 'Vektor-Passwort-123';
const APP_A_OBJ = { v: 1, kind: 'limits', at: 1766000000000, device: 'app-test', data: { items: [{ id: 'l0001', label: 'Testeintrag', level: 'no', note: 'Vektor A', at: 1766000000000 }] } };
const APP_B = 'TlhTMhEIAfRsIWAtl7sH5z+Ldjh2NtKd5k0CiiTUC9kbxUye2mm9XOOntBOBA1H6PYFf2YiXIXf6oBBscQ4JWAgtUWNhPUDPmCgfGPCsbPg93FDH+9wiWrNg6+484X7AzDs/z0UZLRYZziUfKO9+/vvMKuAe3NJ4dMn9MDxKmS4=';
const APP_B_PW = 'äöü-Unicode-Pässwort ✓';
const APP_B_OBJ = { v: 2, at: 1, device: 'PC', entries: { 's:ui.zoom': { v: 130, t: 1, d: 'PC' } } };

/** Öffnen genau wie die App (settingsync.js open) – Gegenprobe ohne Browser-Code */
function appOpen(b64, pass) {
    const blob = Buffer.from(b64, 'base64');
    assert.strictEqual(blob.subarray(0, 4).toString('latin1'), 'NXS2');
    const [logN, r, p] = blob.subarray(4, 7), salt = blob.subarray(7, 23), head = blob.subarray(0, 23);
    const N = 2 ** logN, key = nc.scryptSync(pass, salt, 32, { N, r, p, maxmem: 128 * N * r * p + 64 * 1048576 });
    const d = nc.createDecipheriv('aes-256-gcm', key, blob.subarray(23, 35)); d.setAAD(head); d.setAuthTag(blob.subarray(35, 51));
    return JSON.parse(Buffer.concat([d.update(blob.subarray(51)), d.final()]).toString('utf8'));
}

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + e.message); } }
const rejects = async (p, rx) => { try { await p; } catch (e) { if (rx && !rx.test(e.message)) throw new Error('falscher Fehler: ' + e.message); return; } throw new Error('kein Fehler'); };

(async () => {
    // ---------- scrypt gegen RFC 7914 und Node ----------
    await t('scrypt: RFC-7914-Vektor 2 (password/NaCl, N=1024, r=8, p=16)', async () => {
        const k = Buffer.from(await C.scrypt(C.utf8('password'), C.utf8('NaCl'), 1024, 8, 16, 64)).toString('hex');
        assert.ok(k.startsWith('fdbabe1c9d3472007856e7190d01e9fe7c6ad7cbc8237830e77376634b3731622eaf30d92e22a3886ff109279d9830dac727afb94a83ee6d8360cbdfa2cc0640'), k);
    });
    await t('scrypt: wie Node crypto.scryptSync (N=16384, r=8, p=1)', async () => {
        const k = Buffer.from(await C.scrypt(C.utf8('pleaseletmein'), C.utf8('SodiumChloride'), 16384, 8, 1, 64)).toString('hex');
        assert.strictEqual(k, nc.scryptSync('pleaseletmein', 'SodiumChloride', 64, { N: 16384, r: 8, p: 1, maxmem: 64 << 20 }).toString('hex'));
    });
    await t('scrypt: Unicode-Passwort als UTF-8 (wie die App), p=2', async () => {
        const k = Buffer.from(await C.scrypt(C.utf8(APP_B_PW), new Uint8Array(16).fill(3), 1024, 8, 2, 32)).toString('hex');
        assert.strictEqual(k, nc.scryptSync(APP_B_PW, Buffer.alloc(16, 3), 32, { N: 1024, r: 8, p: 2 }).toString('hex'));
    });
    await t('scrypt: ungültige Werte abgelehnt', () => rejects(C.scrypt(C.utf8('x'), C.utf8('y'), 1000, 8, 1, 32), /Ungültige/));

    // ---------- App-Vektoren ----------
    await t('App-Vektor A (Grenzen-Block, festes Salz) öffnet im Browser-Code', async () => assert.deepStrictEqual(await C.open(APP_A, APP_A_PW), APP_A_OBJ));
    await t('App-Vektor B (Abgleich-Block, Unicode-Passwort) öffnet im Browser-Code', async () => assert.deepStrictEqual(await C.open(APP_B, APP_B_PW), APP_B_OBJ));
    await t('App-Vektor: Kopf = NXS2, logN 17, r 8, p 1', async () => { const P = C.parse(APP_A); assert.deepStrictEqual([P.logN, P.r, P.p], [17, 8, 1]); assert.strictEqual(C.hex(P.salt), '07'.repeat(16)); });
    await t('App-Vektor: falsches Passwort → Fehler', () => rejects(C.open(APP_A, APP_A_PW + 'x'), /Falsches/));
    const flip = (b64, i) => { const u = Buffer.from(b64, 'base64'); u[i] ^= 1; return u.toString('base64'); };
    await t('App-Vektor: verändertes Byte im Kopf (AAD), Tag und Chiffretext → Fehler', async () => {
        await rejects(C.open(flip(APP_A, 10), APP_A_PW), /Falsches/);   // Salz geändert
        await rejects(C.open(flip(APP_A, 40), APP_A_PW), /Falsches/);   // Tag
        await rejects(C.open(flip(APP_A, 60), APP_A_PW), /Falsches/);   // Chiffretext
    });

    // ---------- Web → App ----------
    let web;
    await t('Web verschlüsselt → App-Rechnung öffnet (gleiches Format)', async () => {
        const obj = { v: 1, kind: 'trust', at: 5, device: 'web', data: { items: [{ id: 'usr_00000000-0000-0000-0000-000000000001', name: 'Test', level: 'known', at: 5 }], settings: { on: true } } };
        web = await C.seal(obj, APP_B_PW);
        assert.deepStrictEqual(appOpen(web, APP_B_PW), obj);
        const P = C.parse(web); assert.deepStrictEqual([P.logN, P.r, P.p], [17, 8, 1]);
        assert.ok(!Buffer.from(web, 'base64').toString('latin1').includes('Test'), 'kein Klartext im Block');
    });
    await t('jedes Verschlüsseln: neuer IV (gleiches Salz, gleicher Inhalt → anderer Block)', async () => {
        const kr = new C.Keyring(); await kr.unlock(APP_A_PW, [APP_A]);
        const a = await kr.seal(APP_A_OBJ), b = await kr.seal(APP_A_OBJ);
        assert.notStrictEqual(a, b); assert.strictEqual(C.hex(C.parse(a).salt), '07'.repeat(16));
        assert.deepStrictEqual(appOpen(a, APP_A_PW), APP_A_OBJ);
    });

    // ---------- Schlüsselbund ----------
    await t('Schlüsselbund: falsches Passwort → Fehler, bleibt gesperrt', async () => { const kr = new C.Keyring(); await rejects(kr.unlock('falsch-falsch', [APP_A]), /Falsches/); assert.ok(!kr.unlocked()); });
    await t('Schlüsselbund: zwei Salze (A + B) mit verschiedenen Passwörtern → abgelehnt', async () => { const kr = new C.Keyring(); await rejects(kr.unlock(APP_A_PW, [APP_A, APP_B]), /Falsches/); });
    await t('Schlüsselbund: neuer Tresor (keine Blöcke) → neues Salz, Standardwerte', async () => {
        const kr = new C.Keyring(); await kr.unlock('neues-Tresor-Passwort', []);
        const b = await kr.seal(C.empty('block')); const P = C.parse(b);
        assert.deepStrictEqual([P.logN, P.r, P.p], [17, 8, 1]); assert.ok(kr.knows(b) && !kr.knows(APP_A));
        assert.deepStrictEqual(await kr.open(b), C.empty('block'));
        await rejects(kr.open(APP_A), /Neu entsperren/);
        kr.clear(); assert.ok(!kr.unlocked()); await rejects(kr.seal({}), /gesperrt/);
    });
    await t('Schlüsselbund: hält weder Passwort noch Schlüssel-Bytes (CryptoKey nicht exportierbar)', async () => {
        const kr = new C.Keyring(); await kr.unlock(APP_A_PW, [APP_A]);
        assert.ok(!JSON.stringify(Object.keys(kr)).includes('pass'));
        const key = [...kr.keys.values()][0];
        assert.strictEqual(key.extractable, false);
        await rejects(globalThis.crypto.subtle.exportKey('raw', key));
    });

    // ---------- Form-Prüfung ----------
    await t('unsichere scrypt-Werte (logN 10) oder fremdes Format → abgelehnt', async () => {
        const weak = await C.seal({ x: 1 }, 'pw-pw-pw-pw', { logN: 17 });
        const u = Buffer.from(weak, 'base64'); u[4] = 10;
        await rejects(C.open(u.toString('base64'), 'pw-pw-pw-pw'), /unsicheren/);
        await rejects(C.open(Buffer.from('XXXX' + 'a'.repeat(80)).toString('base64'), 'x'), /Format/);
        await rejects(C.open('{"klartext":1}', 'x'), /gültiger/);
    });
    await t('Bereich muss passen (vertauschte Blöcke)', () => { assert.throws(() => C.checkDoc(APP_A_OBJ, 'fantasy'), /gehört nicht/); assert.ok(C.checkDoc(JSON.parse(JSON.stringify(APP_A_OBJ)), 'limits')); });

    // ---------- Zusammenführen ----------
    const D = (kind, at, items, settings) => ({ v: 1, kind, at, device: 'x', data: { items, settings: settings || {} } });
    await t('Zusammenführen: jüngere Änderung je Eintrag gewinnt, neue Einträge beider Seiten bleiben', () => {
        const m = C.merge('block', D('block', 20, [{ id: 'a', name: 'neu', at: 20 }, { id: 'c', at: 3 }]), D('block', 10, [{ id: 'a', name: 'alt', at: 10 }, { id: 'b', at: 4 }]), 100);
        assert.deepStrictEqual(m.data.items.map(x => x.id).sort(), ['a', 'b', 'c']); assert.strictEqual(m.data.items.find(x => x.id === 'a').name, 'neu');
    });
    await t('Zusammenführen: Grabstein (jünger) entfernt, alter Grabstein (> 90 Tage) verschwindet', () => {
        const now = 200 * 86400000;
        const m = C.merge('trust', D('trust', 1, [{ id: 'a', del: 1, at: now - 1000 }, { id: 'z', del: 1, at: 1 }]), D('trust', 1, [{ id: 'a', name: 'x', at: 5 }]), now);
        assert.deepStrictEqual(m.data.items.map(x => [x.id, !!x.del]), [['a', true]]);
    });
    await t('Grenzen: anderes Gerät darf nur sicherer machen (sicherere Stufe gewinnt, harte Grenze nicht per Grabstein weg)', () => {
        const m = C.merge('limits', D('limits', 30, [{ id: 'l1', level: 'yes', at: 30 }, { id: 'l2', del: 1, at: 30 }, { id: 'l3', level: 'maybe', at: 1 }]),
            D('limits', 10, [{ id: 'l1', level: 'no', at: 10 }, { id: 'l2', level: 'no', at: 10 }, { id: 'l3', level: 'yes', at: 9 }]), 100);
        const g = id => m.data.items.find(x => x.id === id);
        assert.strictEqual(g('l1').level, 'no'); assert.ok(!g('l2').del && g('l2').level === 'no'); assert.strictEqual(g('l3').level, 'maybe');
    });
    await t('Zusammenführen: Einstellungen vom jüngeren Stand', () => {
        assert.deepStrictEqual(C.merge('trust', D('trust', 9, [], { a: 1 }), D('trust', 5, [], { a: 2 }), 1).data.settings, { a: 1 });
        assert.deepStrictEqual(C.merge('trust', D('trust', 5, [], { a: 1 }), D('trust', 5, [], { a: 2 }), 1).data.settings, { a: 2 });
    });

    // ---------- E3: Teilen Ende-zu-Ende (ECDH P-256 + HKDF + AES-GCM) ----------
    // feste Testschlüssel (nur Testvektoren, nie im Betrieb): PKCS#8 + öffentlicher Rohschlüssel
    const KA = { pk: 'MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgpRRnpycvL/uyp9IjQnmJqcFLpApQTOF8hbInJ4XAp3GhRANCAAQsMibSaD2EP3xtlWTwKF5qCkBGEtpDe38pLw2A1K9iQ9qt38qmxpaDOsdHsOtaQ4MmU3Sh4Xd/YuDu+q+fzMRg',
        pub: 'BCwyJtJoPYQ/fG2VZPAoXmoKQEYS2kN7fykvDYDUr2JD2q3fyqbGloM6x0ew61pDgyZTdKHhd39i4O76r5/MxGA=' };
    const KB = { pk: 'MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgd0JmgHrzIXOF3w4BBZCTT/xpV25LBGnSwaQOn6dcHp6hRANCAASQXqNEPVmGSt7mbCsMXcPw1C4cbFkQXDFYlaV6mR4+6f4eQ+XNs4+XTkDAho4NxTr9Y11vcxtsDGTzWzxLv2pI',
        pub: 'BJBeo0Q9WYZK3uZsKwxdw/DULhxsWRBcMViVpXqZHj7p/h5D5c2zj5dOQMCGjg3FOv1jXW9zG2wMZPNbPEu/akg=' };
    const SALT = new Uint8Array(16).fill(9), IV = new Uint8Array(12).fill(5);
    const SOBJ = { v: 1, kind: 'freunde', items: { kissing: { l: 'liebe', r: 'beides' } } };
    /** Gegenprobe mit Node-Bordmitteln (createECDH, hkdfSync, aes-256-gcm) – unabhängig vom Browser-Code */
    function nodeSeal(obj, kind, myPk, myPub, peerPub, salt, iv) {
        const priv = nc.createPrivateKey({ key: Buffer.from(myPk, 'base64'), format: 'der', type: 'pkcs8' });
        const pubK = nc.createPublicKey({ key: Buffer.concat([Buffer.from('3059301306072a8648ce3d020106082a8648ce3d030107034200', 'hex'), Buffer.from(peerPub, 'base64')]), format: 'der', type: 'spki' });
        const shared = nc.diffieHellman({ privateKey: priv, publicKey: pubK });
        const key = Buffer.from(nc.hkdfSync('sha256', shared, Buffer.from(salt), Buffer.from('ghost18-share-v1:' + kind), 32));
        const f = b => nc.createHash('sha256').update(Buffer.from(b, 'base64')).digest().subarray(0, 8);
        const head = Buffer.concat([Buffer.from('G18E'), Buffer.from([1]), f(myPub), f(peerPub), Buffer.from(salt)]);
        const c = nc.createCipheriv('aes-256-gcm', key, Buffer.from(iv)); c.setAAD(head);
        const ct = Buffer.concat([c.update(Buffer.from(JSON.stringify(obj))), c.final(), c.getAuthTag()]);
        return Buffer.concat([head, Buffer.from(iv), ct]).toString('base64');
    }
    const NODE_VEC = nodeSeal(SOBJ, 'freunde', KA.pk, KA.pub, KB.pub, SALT, IV);
    await t('Teilen: Fingerabdruck = SHA-256(Rohschlüssel)[0..8]', async () => {
        assert.strictEqual(await C.fp(KA.pub), nc.createHash('sha256').update(Buffer.from(KA.pub, 'base64')).digest().subarray(0, 8).toString('hex'));
    });
    await t('Teilen: Browser-Code verschlüsselt bitgleich zur Node-Gegenprobe (feste Testwerte)', async () => {
        const a = await C.importPriv(KA.pk);
        assert.strictEqual(await C.shareSeal(SOBJ, 'freunde', a, KA.pub, KB.pub, { salt: SALT, iv: IV }), NODE_VEC);
    });
    await t('Teilen: Empfänger öffnet den Node-Testvektor mit eigenem privatem Schlüssel', async () => {
        const b = await C.importPriv(KB.pk);
        assert.deepStrictEqual(await C.shareOpen(NODE_VEC, 'freunde', b, KB.pub, KA.pub), SOBJ);
    });
    await t('Teilen: andere Art (freunde ↔ paar), fremder Schlüssel, verändertes Byte → abgelehnt', async () => {
        const b = await C.importPriv(KB.pk), a = await C.importPriv(KA.pk);
        await rejects(C.shareOpen(NODE_VEC, 'paar', b, KB.pub, KA.pub), /nicht lesbar/);
        await rejects(C.shareOpen(NODE_VEC, 'freunde', a, KA.pub, KB.pub), /anderen Schlüsseln/);   // Absender kann seinen eigenen Block für B nicht als Empfänger öffnen
        await rejects(C.shareOpen(flip(NODE_VEC, 30), 'freunde', b, KB.pub, KA.pub), /nicht lesbar/);   // Salz (AAD)
        await rejects(C.shareOpen(flip(NODE_VEC, 70), 'freunde', b, KB.pub, KA.pub), /nicht lesbar/);   // Chiffretext
        await rejects(C.shareOpen(flip(NODE_VEC, 6), 'freunde', b, KB.pub, KA.pub), /anderen Schlüsseln/);   // Fingerabdruck
        await rejects(C.shareOpen(Buffer.from('{"items":1}').toString('base64'), 'freunde', b, KB.pub, KA.pub), /Format/);
    });
    await t('Teilen: neues Schlüsselpaar – privater Schlüssel nicht exportierbar, Rundweg, kein Klartext im Block, neuer IV je Block', async () => {
        const x = await C.genKeys(), y = await C.genKeys();
        assert.strictEqual(x.priv.extractable, false); await rejects(globalThis.crypto.subtle.exportKey('pkcs8', x.priv));
        assert.strictEqual(Buffer.from(x.pub, 'base64').length, 65);
        const o = { v: 1, items: { bondage: { l: 'mag', r: 'gebend' } }, limits: ['Geheimnis'] };
        const b1 = await C.shareSeal(o, 'paar', x.priv, x.pub, y.pub), b2 = await C.shareSeal(o, 'paar', x.priv, x.pub, y.pub);
        assert.notStrictEqual(b1, b2);
        assert.ok(!Buffer.from(b1, 'base64').toString('latin1').includes('Geheimnis') && !Buffer.from(b1, 'base64').toString('latin1').includes('bondage'));
        assert.deepStrictEqual(await C.shareOpen(b1, 'paar', y.priv, y.pub, x.pub), o);
        const yi = await C.importPriv(y.pkcs8);   // aus dem Tresor wieder geladen
        assert.deepStrictEqual(await C.shareOpen(b2, 'paar', yi, y.pub, x.pub), o);
        const P = C.shareParse(b1); assert.strictEqual(P.from, await C.fp(x.pub)); assert.strictEqual(P.to, await C.fp(y.pub));
    });

    await t('scrypt: läuft auch mit der Firefox-Grenze (PBKDF2 über 256 Byte abgelehnt), leeres Passwort wie Node', async () => {
        const S = globalThis.crypto.subtle, orig = S.deriveBits;
        S.deriveBits = function (a, k, bits) { if (a && a.name === 'PBKDF2' && bits > 2048) return Promise.reject(new Error('OperationError')); return orig.call(S, a, k, bits); };
        try {
            for (const pw of ['Passwort-äöü', '', 'x'.repeat(100)]) {
                const k = Buffer.from(await C.scrypt(Buffer.from(pw), new Uint8Array(16).fill(7), 1024, 8, 1, 70)).toString('hex');
                assert.strictEqual(k, nc.scryptSync(pw, Buffer.alloc(16, 7), 70, { N: 1024, r: 8, p: 1 }).toString('hex'));
            }
        } finally { delete S.deriveBits; if (S.deriveBits !== orig) S.deriveBits = orig; }
    });

    console.log('\n' + (fails ? fails + ' von ' + n + ' Tests FEHLGESCHLAGEN' : 'Alle ' + n + ' Tests bestanden'));
    process.exit(fails ? 1 : 0);
})();
