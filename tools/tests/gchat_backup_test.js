// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B6 – Prüfungen der Sicherung ohne Browser: node tools/tests/gchat_backup_test.js
// Format gegen eine zweite Umsetzung (gchat_backup_vectors.js), Passwortstärke, Code, manipulierte Köpfe, Längen und Inhalte.
// Alles mit dem Speicher (Einrichten, Einspielen, Abbruch) braucht einen Browser: node tools/tests/gchat_backup_browser.js
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const V = require('./gchat_backup_vectors.js');
const B = require(path.join(__dirname, '..', '..', 'assets', 'js', 'gchat-backup.js'));

// Node < 24 hat keine Web Locks; hier läuft ohnehin alles nacheinander
if (!navigator.locks) Object.defineProperty(navigator, 'locks', { value: { request: (n, fn) => fn() } });

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + (e && e.message)); } }
const code = async (fn, c, msg) => { try { await fn(); } catch (e) { assert.strictEqual(e.code, c, (msg || '') + ' ' + e.message); return e; } throw new Error('kein Fehler ' + (msg || c)); };
const file = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures', 'chat-e2e', 'gcb1.json'), 'utf8'));

/** Sicherung nur prüfen (bk.probe): braucht vom Speicher bloß „kein Gerät eingerichtet“ */
function probe(blob, secret, device, uid) {
    const calls = [];
    const bk = B.create({
        store: { uid: uid || file.cases[0].uid, tx: () => { throw new Error('probe darf nichts ändern'); }, get: async () => null },
        net: { call: async (a, d) => { calls.push(a); return { data: blob.toString('base64'), ver: 1 }; } },
    });
    return bk.probe({ device, secret }).then(r => { assert.deepStrictEqual(calls, ['backup_get']); return r; });
}

(async () => {
    await t('Vektoren: Datei passt zum Erzeuger', () => assert.deepStrictEqual(file, V.vectors()));
    for (const c of file.cases) {
        const blob = Buffer.from(c.blob, 'base64');
        await t('Vektor „' + c.name + '“ öffnet sich mit jeder Schreibweise (' + c.typed.length + ')', async () => {
            if (c.kind === 'password') assert.notStrictEqual(c.typed[0], c.typed[1], 'NFC und NFD');
            for (const typed of c.typed) {
                const r = await probe(blob, typed, c.device, c.uid);
                assert.deepStrictEqual([r.device, r.kind, r.rev, r.name, r.pins, r.kv, r.thisDevice], [c.device, c.kind, 3, c.payload.name, 1, 2, false]);
            }
            const h = B.header(new Uint8Array(blob));
            assert.deepStrictEqual(h, { logN: 17, r: 8, p: 1, kind: c.kind, device: c.device, created: 1766400000 });
        });
    }
    const c = file.cases[0], other = file.cases[1], blob = Buffer.from(c.blob, 'base64'), pw = c.typed[0];
    const bent = (i, x) => { const b = Buffer.from(blob); b[i] ^= x === undefined ? 1 : x; return b; };

    await t('Falsches Passwort, falscher Code, leere Eingabe', async () => {
        for (const bad of ['äöü x', '', 'x'.repeat(5000), undefined]) await code(() => probe(blob, bad, c.device), 'password');
        for (const bad of ['0123-4567-89AB-CDEF-GHJK-MNPR', 'zu kurz', '']) await code(() => probe(Buffer.from(other.blob, 'base64'), bad, other.device), 'password');
    });
    await t('Jedes Byte im Kopf verändert: immer abgelehnt, mit passender Meldung', async () => {
        const seen = {};
        for (let i = 0; i < 41; i++) {
            let got = '';
            try { await probe(bent(i), pw, c.device); } catch (e) { got = e.code; assert.ok(got, e.message); }
            const want = i < 3 ? ['damaged'] : i === 3 ? ['older'] : i === 4 ? ['params'] : i === 5 ? ['params'] : i === 6 ? ['params'] : i === 7 || i === 8 ? ['newer', 'password']
                : i >= 25 && i < 33 ? ['damaged'] : ['password'];
            assert.ok(want.includes(got), 'Byte ' + i + ': „' + got + '“ statt ' + want);
            seen[got] = (seen[got] || 0) + 1;
        }
        assert.ok(seen.password >= 24, JSON.stringify(seen));
    });
    await t('Versionen und Werte: neuer, zu alt, zu schwach, zu groß – ohne zu rechnen', async () => {
        const set = (i, v) => { const b = Buffer.from(blob); b[i] = v; return b; };
        const t0 = Date.now();
        for (const [i, v, want] of [[3, 0x32, 'newer'], [3, 0x39, 'newer'], [3, 0x30, 'older'], [3, 0x41, 'damaged'], [4, 16, 'params'], [4, 14, 'params'], [4, 0, 'params'], [4, 19, 'toobig'], [4, 20, 'toobig'], [4, 255, 'toobig'], [5, 1, 'params'], [6, 0, 'params'], [6, 5, 'params'], [7, 3, 'newer'], [8, 1, 'newer']]) {
            await code(() => probe(set(i, v), pw, c.device), want, i + '=' + v);
            await code(async () => B.header(new Uint8Array(set(i, v))), want);
        }
        assert.ok(Date.now() - t0 < 5000, 'es wurde gerechnet: ' + (Date.now() - t0));
        assert.strictEqual(B.header(new Uint8Array(set(4, 18))).logN, 18);
        assert.strictEqual(B.header(new Uint8Array(set(6, 4))).p, 4);
    });
    await t('Längen: abgeschnitten, verlängert, leer, zu groß', async () => {
        for (const bad of [blob.subarray(0, 40), blob.subarray(0, 41), blob.subarray(0, blob.length - 1), Buffer.concat([blob, Buffer.alloc(1)]), Buffer.concat([blob, Buffer.alloc(4095)]), blob.subarray(0, blob.length - 4096), Buffer.alloc(0), Buffer.concat([blob, Buffer.alloc(4096 * 64)]), Buffer.concat([blob, Buffer.alloc(4096 * 512)])]) {
            await code(() => probe(bad, pw, c.device), bad.length > 350000 ? 'damaged' : 'damaged', 'Länge ' + bad.length);
        }
        // ein ganzer Block mehr ist der Form nach möglich, fällt aber bei der Prüfsumme auf
        await code(() => probe(Buffer.concat([blob, Buffer.alloc(4096)]), pw, c.device), 'damaged');
    });
    await t('Ein verändertes oder vertauschtes Teil: „beschädigt“, nicht „Passwort falsch“', async () => {
        for (const i of [41, 53, 116, 117, 130, 192, 193, 205, blob.length - 1]) await code(() => probe(bent(i), pw, c.device), 'damaged', 'Byte ' + i);
        const swap = (from, to, src) => { const b = Buffer.from(blob); src.copy(b, to, from, from + 76); return b; };
        await code(() => probe(swap(117, 41, blob), pw, c.device), 'damaged', 'sig an die Stelle von dh');
        await code(() => probe(swap(41, 41, Buffer.from(other.blob, 'base64')), pw, c.device), 'damaged', 'dh aus fremder Sicherung');
        await code(() => probe(Buffer.from(other.blob, 'base64'), other.typed[0], c.device), 'damaged', 'ganze Sicherung eines anderen Geräts untergeschoben');
    });
    await t('Falsches Konto', async () => { await code(() => probe(blob, pw, c.device, 'usr_anderes'), 'account'); });
    await t('Schlüssel, die nicht zueinander passen, und kaputtes JSON werden abgelehnt', async () => {
        const make = (over, keys) => V.build(Object.assign({ secret: pw, art: 1, salt: Buffer.alloc(16, 7), ivs: [1, 2, 3].map(i => Buffer.alloc(12, i)), idDh: V.pair('X25519', 17), idSig: V.pair('Ed25519', 33), created: 1, payload: Object.assign({}, c.payload, over) }, keys));
        const good = make();
        assert.strictEqual((await probe(good.blob, pw, good.device)).rev, 3);
        const wrongDh = make({}, { idDh: { der: V.pair('X25519', 99).der, pub: V.pair('X25519', 17).pub } });
        await code(() => probe(wrongDh.blob, pw, wrongDh.device), 'damaged', 'idDh passt nicht');
        const wrongSig = make({}, { idSig: { der: V.pair('Ed25519', 99).der, pub: V.pair('Ed25519', 33).pub } });
        await code(() => probe(wrongSig.blob, pw, wrongSig.device), 'damaged', 'idSig passt nicht');
        for (const [over, want] of [[{ v: 2 }, 'newer'], [{ v: 0 }, 'older'], [{ v: '1' }, 'damaged'], [{ pins: [] }, 'damaged'], [{ kv: null }, 'damaged'], [{ rev: 'x' }, 'damaged'], [{ device: '0000000000000000' }, 'damaged'], [{ uid: 5 }, 'damaged']]) {
            const x = make(over);
            await code(() => probe(x.blob, pw, x.device), want, JSON.stringify(over));
        }
    });
    await t('Code: 24 Zeichen Crockford, Gruppen, Prüfung der letzten Gruppe', async () => {
        const all = new Set();
        for (let i = 0; i < 200; i++) {
            const x = B.generateCode();
            assert.ok(/^([0-9A-HJKMNP-TV-Z]{4}-){5}[0-9A-HJKMNP-TV-Z]{4}$/.test(x), x);
            all.add(x);
        }
        assert.strictEqual(all.size, 200);
        assert.strictEqual(B.normalizeCode(' oil0-4567 89ab cdef ghjk mnpq '), '01104567' + '89ABCDEFGHJKMNPQ');
        assert.strictEqual(B.normalizeCode('U123456789ABCDEFGHJKMNPQ'), '');
        const x = '0123-4567-89AB-CDEF-GHJK-MNPQ';
        await code(() => B.create({ store: { uid: 'usr_x', tx: () => {}, get: async () => null }, net: { call: () => {} } }).create({ kind: 'code', secret: 'A'.repeat(24) }), 'args', 'ausgedachter Code');
        assert.ok(B.lastGroupOk(x, 'mnpq') && !B.lastGroupOk(x, 'MNPR') && !B.lastGroupOk(x, '') && !B.lastGroupOk(x, 'MNPQQ'));
    });
    await t('Passwortstärke', () => {
        const names = { names: ['Mondkatze', 'mk_2001'] };
        for (const bad of ['kurz', '13zeichen!!ab', 'aaaaaaaaaaaaaaaa', 'abababababababab', '12345678901234567', 'abcdefghijklmnop', 'passwort passwort1', 'Sommer2024Sommer!', 'qwertzqwertz123456', 'ghostnode123456!', 'Mondkatze1234567', 'mk_2001mk_2001mk', 'hallohallohallo!', undefined,
            // ein Wort mit Zahlen, Leetspeak, Tastatur-Reihen, Datum, zwei Wörter
            'Deutschland2024!', 'P@ssw0rt12345678', 'Passw0rd!!2025xy', 'qwertzuiopasdfgh', '1qay2wsx3edc4rfv', '1q2w3e4r5t6z7u8i', 'poiuztrewqlkjhgf', '15.08.1987 Berlin', '0151 23456789 01', 'Schmetterling1987', 'fussballverein04', 'Kirschbaum wandert', 'ich liebe dich 1234', 'I love you forever 1', 'a1b2c3d4e5f6g7h8', 'Anna-Berlin-2024!', 'Hallo Welt 2025!', 'Passwort ist geheim']) {
            const r = B.checkPassword(bad, names);
            assert.ok(!r.ok && r.problems.length, 'angenommen: ' + bad);
        }
        for (const good of ['Kirschbaum wandert nachts', 'vier Enten suchen Regen', 'Zx9!qLm2#vB7pRt4', 'Mondkatze mag Lakritz und Regenschirme', 'kR7-pq2-Vw9-tz4x', 'Super Berlin Igel tanzt barfuß', 'восемь лис поют зимой', '猫が静かに夜の海を泳いで帰る朝']) {
            assert.deepStrictEqual(B.checkPassword(good, names), { ok: true, problems: [] }, good);
        }
    });
    await t('Zwei Stände der Vertrauensliste: je Gerät gilt der strengere', () => {
        const d = (st, how, n, more) => Object.assign({ ik_sig: 'S' + (n || 1), ik_dh: 'D' + (n || 1), st, how: how || 'tofu', at: 1 }, more), pin = (dev, verified) => ({ v: 1, verified: !!verified, dev });
        const st = (a, b) => { const x = B.strictPin(pin({ g: a }), pin({ g: b })); return [x.pin.dev.g.st, x.pin.dev.g.how, x.clash]; };
        for (const [a, b, want] of [['ok', 'no', 'no'], ['no', 'ok', 'no'], ['ok', 'new', 'new'], ['new', 'ok', 'new'], ['new', 'no', 'no'], ['no', 'new', 'no'], ['ok', 'ok', 'ok']]) {
            const r = st(d(a), d(b));
            assert.deepStrictEqual([r[0], r[2]], [want, a !== b], a + '+' + b);
        }
        assert.deepStrictEqual(st(d('new', 'tofu'), d('new', 'user')), ['new', 'user', false], 'eine eigene Entscheidung hebt kein Zertifikat auf');
        // geänderter Schlüssel: der eigene bleibt, höchstens offen
        let r = B.strictPin(pin({ g: d('ok') }), pin({ g: d('ok', 'user', 2) }));
        assert.deepStrictEqual([r.pin.dev.g.st, r.pin.dev.g.how, r.pin.dev.g.ik_sig, r.pin.dev.g.ik_dh, r.clash], ['new', 'user', 'S1', 'D1', true]);
        r = B.strictPin(pin({ g: d('ok') }), pin({ g: d('no', 'user', 2) }));
        assert.deepStrictEqual([r.pin.dev.g.st, r.pin.dev.g.ik_sig], ['no', 'S1']);
        assert.strictEqual(B.strictPin(pin({ g: d('ok', 'tofu', 1, { ik_dh: '' }) }), pin({ g: d('ok') })).pin.dev.g.ik_dh, 'D1');
        // nur einer kennt das Gerät; hatte der andere die Sicherheitsnummer verglichen, ist es offen
        assert.strictEqual(B.strictPin(pin({}), pin({ g: d('ok') })).pin.dev.g.st, 'ok');
        for (const [a, b] of [[pin({}, true), pin({ g: d('ok') })], [pin({ g: d('ok') }), pin({}, true)]]) { r = B.strictPin(a, b); assert.deepStrictEqual([r.pin.dev.g.st, r.pin.verified, r.clash], ['new', true, true]); }
        assert.strictEqual(B.strictPin(pin({ g: d('ok') }, true), pin({}, true)).pin.dev.g.st, 'ok');
        // Zertifikat eines jetzt abgelehnten Geräts trägt nicht mehr, auch in der Kette
        r = B.strictPin(pin({ a: d('ok', 'user'), b: d('ok', 'cert', 2, { by: 'a' }), c: d('ok', 'cert', 3, { by: 'b' }) }), pin({ a: d('no', 'user') }));
        assert.deepStrictEqual([r.pin.dev.a.st, r.pin.dev.b.st, r.pin.dev.c.st], ['no', 'new', 'new']);
        // Eingaben unverändert, Reihenfolge egal, wiederholbar
        const x = pin({ g: d('ok') }), y = pin({ g: d('no'), h: d('ok', 'tofu', 3) }), before = JSON.stringify([x, y]), one = B.strictPin(x, y).pin;
        assert.strictEqual(JSON.stringify([x, y]), before);
        assert.deepStrictEqual(B.strictPin(y, x).pin, one);
        assert.deepStrictEqual(B.strictPin(one, y), { pin: one, clash: false });
        // unbekannte Form: das Eigene bleibt, der Widerspruch wird gemeldet
        assert.deepStrictEqual(B.strictPin({ v: 9 }, y), { pin: { v: 9 }, clash: true });
    });
    console.log((n - fails) + '/' + n + ' Tests bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL Abbruch – ' + e.stack); process.exit(1); });
