// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B8: Kopplung – gemeinsame Vektoren mit der App (pid, Km, m1–m5, th, Schlüssel, Zahl) und Eingaben. Aufruf:
// node tools/tests/gchat_pair_test.js. Den Rundlauf Browser ↔ App prüft gchat_pair_browser.js. Nur Testdaten.
'use strict';
const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const G = require('../../assets/js/gchat-pair.js');
const C = require('../../assets/js/gc-e2ecore.js');
const T = require('../../assets/js/gchat-trust.js');

const file = path.join(__dirname, 'fixtures', 'chat-e2e', 'pair.json');
const EXPECTED = 'a90b40dda5b84ef0ad0a7a01b676b615146fd696da0837ba183683a5f48bb7a5';
const DEVREV = '7d1111aa069dfd53c578c918c9b08eddd8908cd32ba3bc2536c10d8dfdd377c3';

// hinge ein Schritt ohne Fehler, endete Node sonst wortlos mit Erfolg
let finished = false;
process.on('exit', code => { if (!finished && !code) { console.log('FAIL Kopplung: Prüfung nicht zu Ende gelaufen'); process.exitCode = 1; } });

(async () => {
    const raw = fs.readFileSync(file), v = JSON.parse(raw);
    assert.strictEqual(crypto.createHash('sha256').update(raw).digest('hex'), EXPECTED, 'Vektoren unverändert (gleich wie in der App)');
    const hex = C.hex, from = s => C.unb64(s), k = await G.keys(v.code);
    assert.deepStrictEqual([k.pid, hex(k.km)], [v.pid, v.km]);
    // Nachrichten: öffnen und aus demselben Inhalt byte-gleich wieder herstellen
    const msgs = {};
    for (const i of [1, 2, 3, 4, 5]) {
        msgs[i] = await G.unwrap(k.km, i, k.pid, v['m' + i]);
        assert.strictEqual(await G.wrap(k.km, i, k.pid, msgs[i].obj), v['m' + i], 'm' + i);
    }
    assert.strictEqual(await G.commit(from(v.eB.pub), from(v.nb)), msgs[1].obj.cb);
    const priv = await crypto.webcrypto.subtle.importKey('pkcs8', from(v.eB.pkcs8), { name: 'X25519' }, false, ['deriveBits']);
    const pub = await crypto.webcrypto.subtle.importKey('raw', from(v.eA.pub), { name: 'X25519' }, false, []);
    const shared = new Uint8Array(await crypto.webcrypto.subtle.deriveBits({ name: 'X25519', public: pub }, priv, 256));
    const d = await G.derive(shared, k.km, msgs[1].b, msgs[2].b, msgs[3].b);
    assert.deepStrictEqual([hex(d.th), hex(d.kab), hex(d.kba), hex(d.ks), d.number], [v.th, v.kab, v.kba, v.ks, v.number]);
    assert.deepStrictEqual(await G.open(d.kab, 4, k.pid, msgs[4].obj), v.m4plain);
    assert.deepStrictEqual(await G.open(d.kba, 5, k.pid, msgs[5].obj), { ok: 1 });
    assert.deepStrictEqual(await G.seal(d.kab, 4, k.pid, v.m4plain, from(v.iv4)), msgs[4].obj);
    assert.ok(await T.verifyCert(v.uid, v.app.ik_sig, v.browser, v.cert), 'Zertifikat der App');
    // Verfälschtes: anderer Schritt, andere Kennung, anderes Siegel, anderer Code
    const other = await G.keys('0123456789ABCDEFGHJM');
    for (const bad of [[k.km, 2, k.pid, v.m1], [k.km, 1, '0'.repeat(32), v.m1], [other.km, 1, k.pid, v.m1], [k.km, 1, k.pid, v.m1.replace(/"b":"./, '"b":"A')], [k.km, 1, k.pid, 'kein json']]) {
        await assert.rejects(G.unwrap(...bad), e => e.code === 'mac');
    }
    await assert.rejects(G.open(d.kba, 4, k.pid, msgs[4].obj), e => e.code === 'mac');
    await assert.rejects(G.open(d.kab, 5, k.pid, msgs[4].obj), e => e.code === 'mac');
    assert.strictEqual(G.normalizeCode(' 0o1il-23456-789ab-cdefg '), '00111234567 89ABCDEFG'.replace(' ', ''));
    assert.strictEqual(G.normalizeCode('123'), '');
    let url = '';
    const history = { state: null, replaceState: (s, t, u) => { url = u; } };
    assert.strictEqual(G.takeCode({ hash: '#k=' + v.code, pathname: '/gchat.php', search: '' }, history), v.code);
    assert.strictEqual(url, '/gchat.php');
    assert.strictEqual(G.takeCode({ hash: '#k=kaputt', pathname: '/x', search: '' }, history), '');
    assert.strictEqual(url, '/x', 'auch Ungültiges verschwindet aus der Adresse');
    const rec = await G.pinRecord({ verified: true, dev: { [v.app.id]: { ik_sig: v.app.ik_sig, ik_dh: v.app.ik_dh, st: 'ok', how: 'pair', at: 1 }, '0000000000000000': { ik_sig: v.app.ik_sig, st: 'ok', how: 'pair' }, x: {} } });
    assert.deepStrictEqual([Object.keys(rec.dev), rec.verified], [[v.app.id], true], 'Kennung muss zum Schlüssel passen');
    // strenge Form: nichts Freies in m1–m3, auch mit richtigem Siegel
    for (const i of [1, 2, 3]) {
        const o = msgs[i].obj, form = async text => G.unwrap(k.km, i, k.pid, await (async () => { const b = C.b64(C.utf8(text)); return JSON.stringify({ b, mac: C.b64(await C.hmac(k.km, C.utf8('nexus-pair-v1|m' + i + '|' + k.pid + '|' + b))) }); })());
        assert.ok(G.strict(i, msgs[i]));
        for (const text of [JSON.stringify(Object.assign({}, o, { x: 1 })), JSON.stringify(o, null, 1), JSON.stringify(o) + ' ', JSON.stringify(Object.fromEntries(Object.entries(o).reverse())), JSON.stringify(o).replace('"v":1', '"v":1,"v":1')]) {
            const m = await form(text);
            assert.throws(() => G.strict(i, m), e => e.code === 'mac', 'm' + i + ' ' + text.slice(0, 40));
        }
    }
    // „devrev“: dieselbe Wirkung wie in der App
    const rawRev = fs.readFileSync(path.join(__dirname, 'fixtures', 'chat-e2e', 'devrev.json')), r = JSON.parse(rawRev);
    assert.strictEqual(crypto.createHash('sha256').update(rawRev).digest('hex'), DEVREV);
    const mem = { pin: { [r.person]: JSON.parse(JSON.stringify(r.pins)) }, info: {} };
    const gone = await T.revoke({ get: async (s, id) => mem[s][id], put: (s, id, val) => { mem[s][id] = val; } }, { me: v.uid, person: r.person, keys: r.payload.ik, now: r.payload.at, self: { id: r.self.device } });
    assert.deepStrictEqual(gone.sort(), Object.keys(r.pins.dev).filter(id => r.expect[id][1] === 'rev').sort(), 'nur bisher bekannte');
    const info = mem.info[r.person];
    assert.deepStrictEqual([info.changed, info.why, mem.pin[r.person].renew, mem.pin[r.person].verified], [true, 'rev', true, true]);
    // renew bleibt beim Übernehmen und Zusammenführen erhalten; Stände ohne renew bleiben wie sie sind
    const B = require('../../assets/js/gchat-backup.js'), plain = { v: 1, verified: true, dev: {} }, marked = Object.assign({ renew: true }, plain);
    for (const [x, y] of [[marked, plain], [plain, marked], [marked, marked]]) assert.deepStrictEqual([B.strictPin(x, y).pin.renew, B.strictPin(x, y).pin.verified], [true, true]);
    assert.ok(!('renew' in B.strictPin(plain, plain).pin));
    assert.strictEqual((await G.pinRecord(marked)).renew, true);
    assert.ok(!('renew' in (await G.pinRecord(plain))));
    assert.deepStrictEqual(Object.fromEntries(Object.entries(mem.pin[r.person].dev).map(([id, p]) => [id, [p.st, p.how]])), r.expect);
    finished = true;
    console.log('ok   Kopplung: Vektoren, Verfälschungen, Code aus der Adresse, Vertrauensliste');
    console.log('1/1 Tests bestanden');
})().catch(e => { console.error('FAIL ' + e.stack); process.exit(1); });
