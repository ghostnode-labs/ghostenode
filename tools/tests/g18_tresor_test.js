// SPDX-License-Identifier: AGPL-3.0-only
// Tests: Ghost18 – EIN Tresor (assets/js/g18-tresor.js Regeln + assets/js/g18-crypto.js Keyring.unlockAll/snapshot/restore). Nur Node-Bordmittel,
// keine echten Konten: node tools/tests/g18_tresor_test.js
'use strict';
const assert = require('assert');
const path = require('path');
const C = require(path.join(__dirname, '..', '..', 'assets', 'js', 'g18-crypto.js'));
const T = require(path.join(__dirname, '..', '..', 'assets', 'js', 'g18-tresor.js'));

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + e.message); } }
const rejects = async (p, rx) => { try { await p; } catch (e) { if (rx && !rx.test(e.message)) throw new Error('falscher Fehler: ' + e.message); return; } throw new Error('kein Fehler'); };

(async () => {
    const H = 3600000, now = 1766000000000;
    const cfg = { v: 1, uid: 7, bind: 'b'.repeat(32), dauer: false, ttl: 7200 };
    const cfgD = Object.assign({}, cfg, { dauer: true });

    // ---------- Offen-Dauer, Bindung, Recht (reine Regeln) ----------
    await t('2 Stunden: neuer Eintrag läuft genau 2 h', () => {
        const r = T.makeRecord({ v: 1 }, cfg, '2h', now);
        assert.strictEqual(r.mode, '2h'); assert.strictEqual(r.exp - r.at, 2 * H); assert.strictEqual(T.check(r, cfg, now + 1), '');
        assert.strictEqual(T.check(r, cfg, now + 2 * H - 1), '');
    });
    await t('Ablauf: nach 2 h ungültig', () => { const r = T.makeRecord({ v: 1 }, cfg, '2h', now); assert.strictEqual(T.check(r, cfg, now + 2 * H), 'ablauf'); });
    await t('Ablauf: zu lange Laufzeit (verändert) → ungültig', () => { const r = T.makeRecord({ v: 1 }, cfg, '2h', now); r.exp = now + 30 * H; assert.strictEqual(T.check(r, cfg, now + 1), 'ablauf'); });
    await t('„dauerhaft“ ohne Recht wird beim Anlegen zu 2 h', () => { assert.strictEqual(T.makeRecord({ v: 1 }, cfg, 'dauer', now).mode, '2h'); });
    await t('„dauerhaft“ mit Recht: läuft nicht ab', () => {
        const r = T.makeRecord({ v: 1 }, cfgD, 'dauer', now);
        assert.strictEqual(r.mode, 'dauer'); assert.strictEqual(r.exp, 0); assert.strictEqual(T.check(r, cfgD, now + 1000 * H), '');
    });
    await t('Recht entzogen: „dauerhaft“ wird verworfen', () => { const r = T.makeRecord({ v: 1 }, cfgD, 'dauer', now); assert.strictEqual(T.check(r, cfg, now + 1), 'recht'); });
    await t('Abmelden / Privat / Not-Aus / Opt-out (andere Bindung) → verworfen', () => {
        const r = T.makeRecord({ v: 1 }, cfgD, 'dauer', now);
        assert.strictEqual(T.check(r, Object.assign({}, cfgD, { bind: 'c'.repeat(32) }), now + 1), 'bindung');
        const r2 = T.makeRecord({ v: 1 }, cfg, '2h', now);
        assert.strictEqual(T.check(r2, Object.assign({}, cfg, { bind: 'c'.repeat(32) }), now + 1), 'bindung');
    });
    await t('Tor zu (neutrale Seite: Sperr-Signal) → verworfen', () => {
        const r = T.makeRecord({ v: 1 }, cfgD, 'dauer', now);
        assert.strictEqual(T.check(r, T.cfgParse('{"v":1,"lock":1}'), now), 'tor'); assert.strictEqual(T.check(r, T.cfgParse('kaputt'), now), 'tor');
    });
    await t('anderes Konto im selben Browser → verworfen', () => { const r = T.makeRecord({ v: 1 }, cfg, '2h', now); assert.strictEqual(T.check(r, Object.assign({}, cfg, { uid: 8 }), now + 1), 'konto'); });
    await t('leer / fremde Art', () => { assert.strictEqual(T.check(null, cfg, now), 'leer'); assert.strictEqual(T.check({ v: 1, uid: 7, bind: cfg.bind, mode: 'x', at: now, exp: now + 1 }, cfg, now), 'art'); });
    await t('Sperr-Formulare: Ausschalten, Tresor löschen, Ein-Klick-Privat, Abmelden', () => { assert.deepStrictEqual(T.LOCK_ACTS.slice().sort(), ['a94_private_on', 'g18_optout', 'g18v_wipe', 'logout']); });
    await t('Sperr-Marker: Eintrag von vor dem letzten Sperren gilt als gesperrt (abgebrochenes Löschen)', () => {
        const r = T.makeRecord({ v: 1 }, cfgD, 'dauer', now);
        assert.strictEqual(T.check(r, cfgD, now + 5, now), 'gesperrt'); assert.strictEqual(T.check(r, cfgD, now + 5, now + 1), 'gesperrt');
        assert.strictEqual(T.check(r, cfgD, now + 5, now - 1), ''); assert.strictEqual(T.check(r, cfgD, now + 5, 0), '');
        const r2 = T.makeRecord({ v: 1 }, cfg, '2h', now + 10);   // nach dem Sperren neu entsperrt → gültig
        assert.strictEqual(T.check(r2, cfg, now + 20, now), '');
    });

    // ---------- EIN Passwort für alle Bereiche ----------
    const PW = 'Gemeinsames-Passwort-1', OLD = 'Altes-anderes-Passwort';
    const s1 = new Uint8Array(16).fill(1), s2 = new Uint8Array(16).fill(2), s3 = new Uint8Array(16).fill(3);
    const doc = (kind, x) => ({ v: 1, kind, at: 1, device: 'test', data: { items: [{ id: 'a1', label: x, at: 1 }], settings: {} } });
    const A1 = await C.seal(doc('limits', 'A1'), PW, { salt: s1 });
    const A2 = await C.seal(doc('block', 'A2'), PW, { salt: s1 });
    const B = await C.seal(doc('trust', 'B'), PW, { salt: s2 });        // gleiches Passwort, anderes Salz (z. B. von der App angelegt)
    const X = await C.seal(doc('fantasy', 'X'), OLD, { salt: s3 });     // anderes Passwort
    const kr = new C.Keyring();
    let res;
    await t('unlockAll: ein Passwort öffnet alle Salze mit diesem Passwort; anderes Passwort bleibt außen vor', async () => {
        res = await kr.unlockAll(PW, [A1, A2, B, X]);
        assert.strictEqual(res.ok.length, 2); assert.strictEqual(res.bad.length, 1);
        assert.ok(kr.knows(A1) && kr.knows(A2) && kr.knows(B) && !kr.knows(X));
        assert.strictEqual((await kr.open(B)).data.items[0].label, 'B');
    });
    await t('Haupt-Schlüssel = Salz mit den meisten Blöcken', () => { assert.strictEqual(kr.primaryId(), C.parse(A1).id); });
    await t('falsches Passwort an allen Salzen → Fehler, nichts entsperrt', async () => {
        const k2 = new C.Keyring();
        await rejects(k2.unlockAll('ganz-falsch-123', [A1, B]), /Falsches Tresor-Passwort/);
        assert.ok(!k2.unlocked());
    });
    await t('neuer Tresor (keine Blöcke) → neues Salz, entsperrt', async () => { const k3 = new C.Keyring(); await k3.unlockAll(PW, []); assert.ok(k3.unlocked()); });

    // ---------- Umstellung (Migration A) ohne Datenverlust ----------
    await t('Umstellung: Block mit anderem Salz wird mit dem Haupt-Schlüssel neu verschlüsselt – Inhalt gleich, Gegenprobe ok', async () => {
        const d = C.checkDoc(await kr.open(B), 'trust');
        const nb = await kr.seal(d);
        assert.strictEqual(C.parse(nb).id, kr.primaryId());
        assert.deepStrictEqual(await kr.open(nb), d);
        assert.deepStrictEqual(await C.open(nb, PW), d);   // wie die App: mit dem Passwort allein lesbar
    });
    await t('Übernahme mit altem Passwort (adopt): öffnen, neu verschlüsseln – altes Passwort danach nicht mehr nötig', async () => {
        const P = C.parse(X), key = await C.deriveKey(OLD, P.salt, P.logN, P.r, P.p);
        const d = C.checkDoc(await C.openWith(X, key), 'fantasy');
        const nb = await kr.seal(d);
        assert.deepStrictEqual(await C.open(nb, PW), d);
        await rejects(C.open(nb, OLD), /Falsches/);
    });
    await t('Übernahme mit falschem altem Passwort → Fehler (nichts wird geschrieben)', async () => {
        const P = C.parse(X), key = await C.deriveKey('nicht-das-alte', P.salt, P.logN, P.r, P.p);
        await rejects(C.openWith(X, key), /Falsches/);
    });

    // ---------- Speichern im Browser: nur nicht exportierbare Schlüssel ----------
    await t('snapshot: nur CryptoKey-Objekte (nicht exportierbar), kein Passwort, keine Rohschlüssel', () => {
        const s = kr.snapshot();
        assert.strictEqual(s.keys.length, 2); assert.strictEqual(s.primary, kr.primaryId());
        s.keys.forEach(([id, k]) => { assert.ok(/^[0-9a-f]{32}:17,8,1$/.test(id)); assert.strictEqual(k.extractable, false); assert.strictEqual(k.type, 'secret'); });
        assert.ok(!JSON.stringify(s).includes(PW));
    });
    await t('restore: Schlüsselbund aus dem Speicher öffnet alle Bereiche, neue Blöcke mit demselben Salz', async () => {
        let snap = kr.snapshot();
        try { if (typeof structuredClone === 'function') snap = structuredClone(snap); } catch (e) { /* ältere Node ohne Klon von CryptoKey: Original */ }
        const k4 = new C.Keyring();
        assert.ok(k4.restore(snap));
        assert.strictEqual((await k4.open(A2)).data.items[0].label, 'A2');
        assert.strictEqual(C.parse(await k4.seal(doc('limits', 'neu'))).id, C.parse(A1).id);
    });
    await t('restore lehnt exportierbare Schlüssel, falsche IDs und unsichere Werte ab', async () => {
        const raw = await C.scrypt(C.utf8('x'), new Uint8Array(16), 2, 8, 1, 32);
        const exp = await globalThis.crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, true, ['encrypt', 'decrypt']);
        const id = '01'.repeat(16) + ':17,8,1';
        const k5 = new C.Keyring();
        assert.ok(!k5.restore({ v: 1, keys: [[id, exp]], primary: id }) && !k5.unlocked());
        const good = kr.snapshot().keys[0][1];
        assert.ok(!k5.restore({ v: 1, keys: [['kaputt', good]], primary: 'kaputt' }));
        const weak = '01'.repeat(16) + ':10,8,1';
        assert.ok(!k5.restore({ v: 1, keys: [[weak, good]], primary: weak }));
        assert.ok(!k5.restore(null) && !k5.restore({ v: 2 }));
    });

    console.log('\n' + (fails ? fails + ' von ' + n + ' Tests FEHLGESCHLAGEN' : 'Alle ' + n + ' Tests bestanden'));
    process.exit(fails ? 1 : 0);
})();
