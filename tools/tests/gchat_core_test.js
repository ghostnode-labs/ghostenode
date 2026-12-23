// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B5 – Vertrauen, Zertifikate und Chat-Ablauf: node tools/tests/gchat_core_test.js [Filter]
// Echter Speicher, Kern und Ablauf je „Browser“ (IndexedDB im Speicher, gchat_fake.js), Schein-Briefkasten. Nur Testdaten.
'use strict';
const assert = require('assert');
const crypto = require('crypto');
const F = require('./gchat_fake.js');
const Fake = require('./gc_e2e_fake.js');

const A = F.U('a'), B = F.U('b'), C = F.U('c');
const tests = [];
const t = (name, fn) => tests.push([name, fn]);
const code = async (fn, c) => { try { await fn(); } catch (e) { assert.strictEqual(e.code, c, e.stack); return e; } throw new Error('kein Fehler, erwartet ' + c); };
const same = (a, b, m) => assert.deepStrictEqual(a.slice().sort(), b.slice().sort(), m);
const pinOf = async (c, who, dev) => ((await c.store.get('pin', who)) || { dev: {} }).dev[dev];
const sendsTo = (box, from) => box.calls.filter(x => x.a === 'send' && x.uid === from).flatMap(x => x.b.msgs.map(m => m.dev));
/** zwei Personen mit je einem Browser, schon im Gespräch */
async function pair(o) {
    const box = F.mailbox(), a = await F.client(box, A, o), b = await F.client(box, B, o);
    await a.chat.send(B, { text: 'hallo' });
    await b.sync();
    await b.chat.send(A, { text: 'zurück' });
    await a.sync();
    return { box, a, b };
}
/** weiteres Gerät unter dem Konto (auch: vom Angreifer untergeschoben – für den Briefkasten ist es dasselbe) */
const second = (box, uid, o) => F.client(box, uid, o);

// ---------------------------------------------------------------- Tabelle 5.6, Zeile für Zeile
t('Zeile 1: SPK-Signatur bindet ik_dh nicht / ID ≠ SHA-256(ik_sig) / spk fehlt → nie senden, Warnung', async () => {
    for (const [name, tamper, why] of [
        ['ik_dh getauscht', d => { d.ik_dh = crypto.randomBytes(32).toString('base64'); }, 'bad'],
        ['ik_sig getauscht', d => { d.ik_sig = crypto.randomBytes(32).toString('base64'); }, 'bad'],
        ['spk weggelassen', d => { delete d.spk; }, 'nokey'],
    ]) {
        for (const own of [false, true]) {
            const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), a2 = own ? await second(box, A) : null;
            const victim = await (own ? a2 : b).id();
            box.view = (uid, act, out) => { if (act === 'devices') for (const d of out.devices) if (d.device === victim) tamper(d); };
            if (own) await a.chat.send(B, { text: 'x' }); else await code(() => a.chat.send(B, { text: 'x' }), 'TRUST');
            assert.ok(!sendsTo(box, A).includes(victim), name);
            assert.ok((await a.chat.notices(own ? A : B)).some(n => n.device === victim && n.why === why), name + ': Warnung');
        }
    }
});
t('Zeile 2: gepinnt, Schlüssel gleich → senden und Sync an bestätigte eigene Geräte', async () => {
    const { box, a, b } = await pair(), a2 = await second(box, A);
    await a.chat.ownDevices();
    await a.chat.decide(A, await a2.id(), true);
    await a2.chat.decide(A, await a.id(), true);
    await a.chat.send(B, { text: 'an beide' });
    await b.sync(); await a2.sync();
    assert.ok((await b.texts(A)).includes('an beide'));
    assert.deepStrictEqual(await a2.mine(B), ['an beide']);
});
t('Zeile 3: neues Gerät mit gültigem Zertifikat → gepinnt, Hinweis, „verifiziert“ bleibt (Kontakt und eigenes)', async () => {
    const { box, a, b } = await pair();
    let n = await a.chat.safety(B);
    await a.chat.verify(B, true, n.shown);
    const b2 = await second(box, B);
    await b2.chat.setCert(await b.chat.certify(F.copy(box.devs[await b2.id()])));
    const dev = await b2.id();
    n = await a.chat.safety(B);
    assert.ok(n.verified && n.changed && n.why === 'cert');
    assert.strictEqual((await pinOf(a, B, dev)).how, 'cert');
    assert.ok((await a.chat.notices(B)).some(x => x.device === dev && x.why === 'cert'));
    await a.chat.send(B, { text: 'neu' });
    await b2.sync();
    assert.deepStrictEqual(await b2.texts(A), ['neu']);
    // eigenes Gerät mit Zertifikat von DIESEM Gerät und, in Kette, von dem so bestätigten
    const a2 = await second(box, A), a3 = await second(box, A);
    await a2.chat.setCert(await a.chat.certify(F.copy(box.devs[await a2.id()])));
    await a3.chat.setCert(await a2.chat.certify(F.copy(box.devs[await a3.id()])));
    await a.chat.ownDevices();
    for (const x of [a2, a3]) assert.strictEqual((await pinOf(a, A, await x.id())).st, 'ok');
});
t('Zertifikat: gefälscht, fremdes Konto, ungepinnter/abgelehnter/unentschiedener Aussteller → wie ohne', async () => {
    const { box, a, b } = await pair();
    const v = await a.chat.safety(B);
    await a.chat.verify(B, true, v.shown);
    const b2 = await second(box, B), b3 = await second(box, B), x = await second(box, C), id2 = await b2.id(), id3 = await b3.id();
    const good = await b.chat.certify(F.copy(box.devs[id2]));
    const cases = [
        ['Signatur verändert', Object.assign({}, good, { sig: Buffer.alloc(64, 1).toString('base64') })],
        ['Zeit verändert', Object.assign({}, good, { at: good.at + 1 })],
        ['Aussteller ungepinnt', await b3.chat.certify(F.copy(box.devs[id2]))],
        ['fremdes Konto', await x.chat.certify(F.copy(box.devs[id2]))],
        ['für anderes Gerät', await b.chat.certify(F.copy(box.devs[id3]))],
    ];
    for (const [name, cert] of cases) {
        box.devs[id2].cert = cert;
        await a.chat.learn(B);
        assert.strictEqual((await pinOf(a, B, id2)).st, 'new', name);
    }
    // Aussteller abgelehnt
    await a.chat.decide(B, await b.id(), false);
    box.devs[id2].cert = good;
    await a.chat.learn(B);
    assert.strictEqual((await pinOf(a, B, id2)).st, 'new', 'abgelehnter Aussteller');
    // wieder angenommen → jetzt gilt es; wird der Aussteller danach abgelehnt, wartet auch das Bestätigte wieder
    await a.chat.decide(B, await b.id(), true);
    await a.chat.learn(B);
    assert.strictEqual((await pinOf(a, B, id2)).st, 'ok');
    await a.chat.decide(B, await b.id(), false);
    await a.chat.learn(B);
    assert.strictEqual((await pinOf(a, B, id2)).st, 'new', 'Kette zurückgenommen');
});
t('Zeile 4: neu ohne Zertifikat, Kontakt nicht verifiziert → gepinnt, Hinweis, es wird gesendet', async () => {
    const { box, a } = await pair(), b2 = await second(box, B);
    await a.chat.send(B, { text: 'an alle' });
    await b2.sync();
    assert.deepStrictEqual(await b2.texts(A), ['an alle']);
    assert.ok((await a.chat.notices(B)).some(x => x.why === 'added'));
    assert.ok((await a.chat.safety(B)).changed);
    await a.chat.dismiss(B);
    assert.deepStrictEqual(await a.chat.notices(B), []);
});
t('Zeile 5: neu ohne Zertifikat, Kontakt verifiziert → nicht an dieses Gerät bis „Annehmen“; keines übrig → gesperrt', async () => {
    const { box, a, b } = await pair();
    const v = await a.chat.safety(B);
    await a.chat.verify(B, true, v.shown);
    const b2 = await second(box, B), id2 = await b2.id(), trust0 = await a.store.trust();
    await a.chat.send(B, { text: 'nur alt' });
    assert.ok(!sendsTo(box, A).includes(id2));
    assert.notStrictEqual(await a.store.trust(), trust0, 'trust ändert sich');
    await b2.sync();
    assert.deepStrictEqual(await b2.texts(A), []);
    delete box.devs[await b.id()];
    await code(() => a.chat.send(B, { text: 'keines' }), 'TRUST');
    assert.ok(!(await a.mine(B)).includes('keines'), 'nichts im Verlauf');
    const trust1 = await a.store.trust();
    await a.chat.decide(B, id2, true);
    assert.notStrictEqual(await a.store.trust(), trust1);
    assert.ok(!(await a.store.get('pin', B)).verified, 'Nummer neu vergleichen');
    await a.chat.send(B, { text: 'jetzt' });
    await b2.sync();
    assert.ok((await b2.texts(A)).includes('jetzt'));
});
t('Zeile 6: neues eigenes Gerät ohne Zertifikat → NIE Sync, bis die Person bestätigt; Zurückgehaltenes kommt dann an', async () => {
    const { box, a, b } = await pair(), a2 = await second(box, A), id2 = await a2.id(), id1 = await a.id();
    await a.chat.send(B, { text: 'geheim' });
    assert.ok(!sendsTo(box, A).includes(id2));
    assert.ok((await a.chat.notices(A)).some(x => x.device === id2 && x.why === 'new'));
    assert.strictEqual((await a.chat.safety(B)).number, '', 'keine Nummer, solange eigene Geräte offen sind');
    // was das neue Gerät schickt, wird zurückgehalten
    await a2.chat.decide(A, id1, true);
    await a2.chat.send(B, { text: 'vom zweiten' });
    await a.sync();
    assert.deepStrictEqual(await a.mine(B), ['hallo', 'geheim']);
    assert.strictEqual((await a.chat.notices(A)).find(x => x.device === id2).held, 1);
    await a.chat.decide(A, id2, true);
    assert.deepStrictEqual(await a.mine(B), ['hallo', 'geheim', 'vom zweiten']);
    assert.strictEqual((await a.store.list('held')).length, 0);
    await b.sync();
    assert.ok((await b.texts(A)).includes('vom zweiten'));
});
t('Abgelehnt: nie senden, nie annehmen, Zurückgehaltenes verworfen; Wieder-Annehmen schickt „hello“', async () => {
    const { box, a, b } = await pair(), id = await b.id();
    await a.chat.decide(B, id, false);
    await code(() => a.chat.send(B, { text: 'x' }), 'TRUST');
    await b.chat.send(A, { text: 'vom Abgelehnten' });
    await a.sync();
    assert.deepStrictEqual(await a.texts(B), ['zurück']);
    assert.strictEqual(box.inbox.filter(m => m.from === B).length, 0, 'bestätigt, nicht geöffnet');
    assert.strictEqual(await a.chat.e2e.pinnedKey(B, id), '');
    assert.ok(await a.chat.e2e.knownKey(B, id));
    await a.chat.decide(B, id, true);
    assert.strictEqual(box.inbox.filter(m => m.from === A).length, 1, 'hello unterwegs');
    await b.sync();
    await b.chat.send(A, { text: 'wieder da' });
    await a.sync();
    assert.ok((await a.texts(B)).includes('wieder da'));
});
t('Geänderter Schlüssel: Server tauscht ik_dh eines gepinnten Geräts samt eigener Signatur → nichts geht hinaus', async () => {
    const { box, a } = await pair(), id = Object.keys(box.devs).find(k => box.devs[k].uid === B);
    const evil = await second(box, C), stolen = F.copy(box.devs[await evil.id()]);
    Object.assign(box.devs[id], { ik_dh: stolen.ik_dh, spk: stolen.spk });
    const before = sendsTo(box, A).length;
    await code(() => a.chat.send(B, { text: 'x' }), 'TRUST');
    assert.strictEqual(sendsTo(box, A).length, before);
    assert.ok((await a.chat.notices(B)).some(x => x.why === 'bad'));
});
t('Bösartiges Paket (bundles weicht von der Liste ab) → keine Sitzung, nichts gesendet', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), evil = await second(box, C);
    const stolen = F.copy(box.devs[await evil.id()]);
    box.view = (uid, act, out) => { if (act === 'bundles') for (const x of out.bundles) Object.assign(x, { ik_dh: stolen.ik_dh, spk: stolen.spk, ik_sig: stolen.ik_sig }); };
    await code(() => a.chat.send(B, { text: 'x' }), 'TRUST');
    assert.deepStrictEqual(sendsTo(box, A), []);
    box.view = null;
    await a.chat.send(B, { text: 'geht' });
    await b.sync();
    assert.deepStrictEqual(await b.texts(A), ['geht']);
});
t('Gerät eines anderen Kontos unter B untergeschoben / eigenes Gerät bei B → „bad“', async () => {
    const { box, a, b } = await pair(), c = await second(box, C);
    await a.chat.send(C, { text: 'c' });
    const idC = await c.id();
    box.devs[idC].uid = B;
    await a.chat.send(B, { text: 'x' });
    assert.ok(!(await pinOf(a, B, idC)));
    assert.ok((await a.chat.notices(B)).some(x => x.device === idC && x.why === 'bad'));
    box.devs[await a.id()].uid = B;
    await a.chat.learn(B);
    assert.ok(!(await pinOf(a, B, await a.id())));
});
t('Sicherheitsnummer: beide Seiten gleich, neu je Gerät, verify stuft nicht Gezeigtes zurück', async () => {
    const { box, a, b } = await pair();
    const x = await a.chat.safety(B), y = await b.chat.safety(A);
    assert.match(x.number, /^(\d{5} ){11}\d{5}$/);
    assert.strictEqual(x.number, y.number);
    const b2 = await second(box, B);
    await a.chat.learn(B);
    await a.chat.verify(B, true, x.shown);
    assert.strictEqual((await pinOf(a, B, await b2.id())).st, 'new');
    assert.notStrictEqual((await a.chat.safety(B)).number, x.number);
});
t('Zurückgehaltenes ist je Gerät begrenzt (Zahl und Größe) und wird gezählt', async () => {
    const { box, a } = await pair(), T = a.self.GChatTrust, a2 = await second(box, A), id2 = await a2.id();
    await a.chat.ownDevices();
    await a.store.tx(async tx => { for (let i = 0; i < 205; i++) await T.hold(tx, { person: A, device: id2, now: Date.now() }, { p: { t: 'msg', id: 'm' + i, text: 'x', conv: B }, mid: i }); });
    let n = (await a.chat.notices(A)).find(q => q.device === id2);
    assert.deepStrictEqual([n.held, n.dropped], [T.HELD_MAX, 5]);
    await a.store.tx(async tx => { for (let i = 0; i < 20; i++) await T.hold(tx, { person: A, device: id2, now: Date.now() }, { p: { t: 'msg', id: 'g' + i, text: 'y'.repeat(20000), conv: B }, mid: i }); });
    const info = await a.store.get('heldinfo', A + '|' + id2);
    assert.ok(info.bytes <= T.HELD_BYTES && info.n === (await a.store.list('held')).length);
    await a.chat.decide(A, id2, false);
    assert.strictEqual((await a.store.list('held')).length + (await a.store.list('heldinfo')).length, 0);
});

// ---------------------------------------------------------------- Ablauf
t('Nachrichtentypen: Antwort, Reaktion, Bearbeiten, Löschen, Gelesen – beidseitig und auf dem zweiten Browser', async () => {
    const { box, a, b } = await pair(), a2 = await second(box, A);
    await a.chat.ownDevices(); await a.chat.decide(A, await a2.id(), true); await a2.chat.decide(A, await a.id(), true);
    const m = await a.chat.send(B, { text: 'ä 🦊', reply: { id: 'ab', text: 'zurück', me: false } });
    await b.sync();
    await b.chat.react(A, m.id, '🔥', true);
    await a.sync(); await a2.sync();
    for (const c of [a, a2]) assert.deepStrictEqual((await c.chat.history(B)).find(x => x.id === m.id).reacts, { '🔥': ['them'] });
    await a.chat.edit(B, m.id, 'neu');
    await b.sync(); await a2.sync();
    assert.strictEqual((await b.chat.history(A)).find(x => x.id === m.id).text, 'neu');
    assert.ok((await a2.chat.history(B)).find(x => x.id === m.id).edited);
    await code(async () => { await b.chat.edit(A, m.id, 'fremd'); await a.sync(); assert.strictEqual((await a.chat.history(B)).find(x => x.id === m.id).text, 'neu'); throw Object.assign(new Error(), { code: 'ok' }); }, 'ok');
    assert.strictEqual(await b.chat.sendRead(A), true);
    assert.strictEqual(await b.chat.sendRead(A), false);
    await a.sync();
    assert.ok((await a.chat.history(B)).filter(x => x.me).every(x => x.read));
    await a.chat.remove(B, m.id);
    await b.sync();
    const gone = (await b.chat.history(A)).find(x => x.id === m.id);
    assert.ok(gone.deleted && gone.text === '' && !gone.reply);
});
t('Doppelte Nachrichten-ids und wiederholte Zustellung werden verworfen', async () => {
    const { box, a, b } = await pair();
    await a.chat.send(B, { text: 'einmal' });
    const copy = F.copy(box.inbox[box.inbox.length - 1]);
    await b.sync();
    box.inbox.push(Object.assign(copy, { id: box.nextId++ }));
    await b.sync();
    assert.deepStrictEqual(await b.texts(A), ['hallo', 'einmal']);
    assert.deepStrictEqual(await b.errors(), []);
    assert.strictEqual(box.inbox.length, 0);
});
t('Antwort auf „send“ verloren: gleiche Nummer noch einmal → Server stellt nicht doppelt zu', async () => {
    const { box, a, b } = await pair();
    let lost = 1;
    box.fail = (uid, act) => (act === 'send' && lost-- > 0 ? 'lost' : null);
    await a.chat.send(B, { text: 'verloren?' });
    assert.strictEqual((await a.chat.pending()).length, 1);
    box.fail = null;
    await a.chat.flush();
    assert.strictEqual((await a.chat.pending()).length, 0);
    assert.strictEqual(box.inbox.length, 1);
    const sends = box.calls.filter(x => x.a === 'send' && x.uid === A).slice(-2);
    assert.strictEqual(sends[0].b.seq, sends[1].b.seq);
    await b.sync();
    assert.ok((await b.texts(A)).includes('verloren?'));
});
t('Antwort verloren bei mehreren Geräten: erst dieselbe Anfrage noch einmal, dann der Rest – nichts doppelt', async () => {
    const { box, a, b } = await pair(), b2 = await second(box, B);
    let lost = 1;
    box.fail = (uid, act) => (act === 'send' && lost-- > 0 ? 'lost' : null);
    await a.chat.send(B, { text: 'an zwei' });
    assert.strictEqual(box.inbox.length, 1, 'danach nichts anderes');
    box.fail = null;
    await a.chat.flush();
    assert.strictEqual(box.inbox.length, 2);
    await b.sync(); await b2.sync();
    for (const c of [b, b2]) assert.strictEqual((await c.texts(A)).filter(x => x === 'an zwei').length, 1);
});
t('Ohne Netz bleibt alles im Ausgang, in Reihenfolge; 429 und 401 werden nachgereicht', async () => {
    const { box, a, b } = await pair();
    for (const e of [F.err(429, 'rate'), F.err(401, 'locked'), F.err(500, '')]) {
        box.fail = (uid, act) => (act === 'send' ? e : null);
        await a.chat.send(B, { text: 'warte ' + e.status });
    }
    assert.strictEqual((await a.chat.pending()).length, 3);
    box.fail = null;
    await a.chat.flush();
    await b.sync();
    assert.deepStrictEqual((await b.texts(A)).slice(-3), ['warte 429', 'warte 401', 'warte 500']);
});
t('rueckgespult: Sitzungen neu, neue Instanz, „hello“, nicht Gesendetes neu verschlüsselt', async () => {
    const { box, a, b } = await pair(), id = await a.id(), inst = await a.store.instance();
    box.devs[id].seq = 1000;
    await a.chat.send(B, { text: 'nach Rückspulen' });
    assert.notStrictEqual(await a.store.instance(), inst);
    assert.strictEqual(box.devs[id].inst, await a.store.instance());
    await b.sync();
    assert.ok((await b.texts(A)).includes('nach Rückspulen'));
    assert.deepStrictEqual(await b.errors(), []);
    await b.chat.send(A, { text: 'und zurück' });
    await a.sync();
    assert.ok((await a.texts(B)).includes('und zurück'));
});
t('„anderswo“ und „removed“: Schlüssel weg, Verlauf bleibt, nie von selbst neu anmelden', async () => {
    for (const why of ['anderswo', 'removed']) {
        const { box, a } = await pair(), id = await a.id();
        if (why === 'anderswo') box.devs[id].inst = 'x'; else { delete box.devs[id]; box.gone.add(id); }
        await code(() => a.chat.poll(), why);
        assert.deepStrictEqual(await a.chat.status(), { setup: false, gone: why, device: '', shared: false });
        assert.strictEqual((await a.store.list('peer')).length, 0);
        assert.strictEqual((await a.store.list('outbox')).length, 0);
        assert.ok((await a.texts(B)).length);
        await code(() => a.chat.setup(), 'removed');
        await code(() => a.chat.e2e.open(), 'locked');
        await a.chat.setup({ fresh: true });
        assert.notStrictEqual(await a.id(), why === 'removed' ? id : '');
    }
});
t('„unreg“: meldet sich neu an', async () => {
    const { box, a } = await pair(), id = await a.id();
    delete box.devs[id];
    await code(() => a.chat.poll(), 'unreg');
    await a.chat.poll();
    assert.ok(box.devs[id]);
});
t('Verlorene Bestätigung: alles kommt noch einmal, nichts doppelt', async () => {
    const { box, a, b } = await pair();
    await a.chat.send(B, { text: 'ack' });
    box.fail = (uid, act) => (act === 'ack' ? F.err(500, '') : null);
    await assert.rejects(b.chat.poll());
    box.fail = null;
    await b.sync();
    assert.deepStrictEqual(await b.texts(A), ['hallo', 'ack']);
    assert.strictEqual(box.inbox.length, 0);
});
t('Absender gerade nicht prüfbar: bleibt beim Server, höchstens 24 h, dann sichtbar', async () => {
    let time = Date.now();
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B, { now: () => time });
    await a.chat.send(B, { text: 'eins' });
    box.fail = (uid, act, x) => (uid === B && act === 'devices' && x.uid === A ? F.err(500, '') : null);
    await b.chat.poll();
    assert.strictEqual(box.inbox.length, 1);
    time += 23 * 3600000;
    await b.chat.poll();
    assert.strictEqual(box.inbox.length, 1);
    time += 2 * 3600000;
    await b.chat.poll();
    assert.strictEqual(box.inbox.length, 0);
    assert.strictEqual((await b.errors()).length, 1);
});
t('Heilen: verworfene Sitzung → „hello“, höchstens 1× je 6 h und Gerät', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B);
    await a.chat.send(B, { text: '1' }); await b.sync(); await b.chat.send(A, { text: '2' }); await a.sync();
    const hellos = () => box.calls.filter(x => x.a === 'bundles' && x.uid === B).length;
    const lose = async () => { await b.store.tx(async tx => { for (const x of await tx.list('peer')) tx.del('peer', x.id); }); await a.chat.send(B, { text: 'weg' }); await b.sync(); };
    const n0 = hellos();
    await lose();
    assert.strictEqual(hellos(), n0 + 1);
    await a.sync();
    await a.chat.send(B, { text: 'geheilt' });
    await b.sync();
    assert.ok((await b.texts(A)).includes('geheilt'));
    await lose();
    assert.strictEqual(hellos(), n0 + 1, 'nicht schon wieder');
    // der Speicher rechnet mit der Uhr des Browsers: den Vermerk zurückdatieren
    await b.store.tx(async tx => { for (const x of await tx.list('hello')) tx.put('hello', x.id, Object.assign(x.value, { at: x.value.at - 7 * 3600000 })); });
    await lose();
    assert.strictEqual(hellos(), n0 + 2);
});
t('Einmal-Schlüssel nachfüllen und SPK-Wechsel nach 7 Tagen', async () => {
    let time = Date.now();
    const box = F.mailbox(), a = await F.client(box, A, { now: () => time }), id = await a.id(), spk = box.devs[id].spk.id;
    box.devs[id].opks.splice(0, 40);
    await a.chat.poll();
    assert.strictEqual(box.devs[id].opks.length, 50);
    time += 8 * 86400000;
    await a.chat.poll();
    assert.notStrictEqual(box.devs[id].spk.id, spk);
});
t('Zu große Texte, Selbstgespräch, leere Nachricht, NODEV', async () => {
    const box = F.mailbox(), a = await F.client(box, A);
    await code(() => a.chat.send(B, { text: 'x' }), 'NODEV');
    await code(() => a.chat.send(A, { text: 'x' }), 'args');
    await code(() => a.chat.send(B, { text: '  ' }), 'args');
    await code(() => a.chat.e2e.sendPayload(B, { t: 'rkey', x: 'y'.repeat(21000) }), 'long');
});
/** wie gchat-backup.js (B6) es ablegt: gleiche Identität, alles Fortlaufende neu, „hello“ vorgemerkt – alles in einer Transaktion */
async function restore(c, identity, pins) {
    const core = await c.self.GChatProto.newDevice({ keys: c.store.keys, identity, randomIds: true }), id = await c.self.GChatProto.deviceId(core.idSig.pub);
    const hello = Object.entries(pins || {}).flatMap(([person, r]) => Object.entries(r.dev).filter(([, p]) => p.st === 'ok').map(([device]) => ({ person, device })));
    await c.store.setup({ dev: { v: 1, core, id, published: 0, dirty: true, reset: true, restoredAt: Date.now() }, pins, hello, keep: true });
    await c.chat.publish();
    await c.chat.poll();
}
t('Wiederherstellung (für B6): gleiches Gerät, „hello“ an Gepinnte, alte Nachrichten nur gezählt', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), P = b.self.GChatProto;
    const idDh = await P.newBackupPair('X25519'), idSig = await P.newBackupPair('Ed25519');
    const wrapKey = await crypto.webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
    const load = async (pairKey, alg, use) => { const iv = crypto.randomBytes(12); const w = await crypto.webcrypto.subtle.wrapKey('pkcs8', pairKey, wrapKey, { name: 'AES-GCM', iv }); return crypto.webcrypto.subtle.unwrapKey('pkcs8', w, wrapKey, { name: 'AES-GCM', iv }, { name: alg }, false, use); };
    const identity = async () => ({ idDh: { pub: idDh.pub, priv: await load(idDh.priv, 'X25519', ['deriveBits']) }, idSig: { pub: idSig.pub, priv: await load(idSig.priv, 'Ed25519', ['sign']) } });
    await restore(b, await identity());
    const id = await b.id();
    await a.chat.send(B, { text: '1' }); await b.sync(); await b.chat.send(A, { text: '2' }); await a.sync();
    await a.chat.send(B, { text: 'vor dem Verlust' });
    const pins = Object.fromEntries((await b.store.list('pin')).map(x => [x.id, x.value]));
    const b2 = await F.client(box, B, { noSetup: true });
    await restore(b2, await identity(), pins);
    assert.strictEqual(await b2.id(), id);
    await code(() => b.chat.poll(), 'anderswo');
    await b2.sync();
    assert.ok((await b2.errors()).some(x => x.includes('1 Nachricht(en) aus der Zeit vor')), String(await b2.errors()));
    await a.sync();
    await a.chat.send(B, { text: 'danach' });
    await b2.sync();
    assert.deepStrictEqual(await b2.texts(A), ['danach']);
    // der verdrängte Browser holt sich das Gerät zurück: sein Verlauf bleibt
    const before = await b.texts(A);
    await restore(b, await identity(), pins);
    assert.ok(before.length && before.every(x => x) && (await b.texts(A)).join() === before.join());
    await code(() => b2.chat.poll(), 'anderswo');
});
t('Gerät entfernen: „devrev“ an Kontakte, die liefern nicht mehr', async () => {
    const { box, a, b } = await pair(), a2 = await second(box, A), id2 = await a2.id();
    await a.chat.ownDevices(); await a.chat.decide(A, id2, true); await a2.chat.decide(A, await a.id(), true);
    await b.chat.learn(A);
    await a.chat.removeDevice(id2);
    assert.ok(!box.devs[id2]);
    await b.sync();
    assert.strictEqual((await pinOf(b, A, id2)).st, 'no');
    await code(() => a2.chat.poll(), 'removed');
});
t('„devrev“ eines Kontakts mit fremden Schlüsseln sperrt nur dessen eigene Liste', async () => {
    const { box, a } = await pair(), c = await second(box, C), idC = await c.id();
    await a.store.tx(async tx => { await a.self.GChatTrust.revoke(tx, { person: B, keys: [box.devs[idC].ik_sig], now: Date.now(), self: { id: 'x' } }); });
    await a.chat.send(C, { text: 'geht trotzdem' });
    await c.sync();
    assert.deepStrictEqual(await c.texts(A), ['geht trotzdem']);
});
t('Zwei Tabs desselben Browsers: gleichzeitig senden und abholen, nie derselbe Sitzungsstand', async () => {
    const { box, a, b } = await pair(), tab = await F.client(box, A, { browser: a.br, noSetup: true });
    await Promise.all([...Array(6)].map((_, i) => (i % 2 ? tab : a).chat.send(B, { text: 't' + i })));
    await b.chat.send(A, { text: 'an zwei Tabs' });
    await Promise.all([a.sync(), tab.sync()]);
    await a.chat.flush(); await b.sync();
    same((await b.texts(A)).filter(x => x[0] === 't'), [...Array(6)].map((_, i) => 't' + i));
    assert.deepStrictEqual(await b.errors(), []);
    assert.deepStrictEqual((await a.texts(B)).filter(x => x === 'an zwei Tabs').length, 1);
    const heads = box.calls.filter(x => x.a === 'send' && x.uid === A).flatMap(x => x.b.msgs.map(m => { const h = JSON.parse(m.body).h; return m.dev + h.dh + h.n; }));
    assert.strictEqual(new Set(heads).size, heads.length);
});

// ---------------------------------------------------------------- Prüfung B5: Angriffe, Verlust, Grenzen
const lines = async (c, conv) => (await c.store.history(conv)).filter(m => m.sys);
const raw = (box, to, from, dev, body) => box.inbox.push({ id: box.nextId++, to, from, from_dev: dev, body: typeof body === 'string' ? body : JSON.stringify(body), at: Math.floor(Date.now() / 1000) });
const rnd = n => crypto.randomBytes(n).toString('base64');
/** erfundene, in sich stimmige Geräte eines bösartigen Servers */
function forged(n) {
    return [...Array(n)].map(() => {
        const k = crypto.generateKeyPairSync('ed25519'), pub = k.publicKey.export({ type: 'spki', format: 'der' }).subarray(12), dh = crypto.randomBytes(32), spk = crypto.randomBytes(32);
        const ik = pub.toString('base64');
        return { device: F.idOf(ik), ik_sig: ik, ik_dh: dh.toString('base64'), spk: { id: 1, pub: spk.toString('base64'), sig: crypto.sign(null, Buffer.concat([Buffer.from('spk'), spk, dh]), k.privateKey).toString('base64') }, protos: ['nexus-v1'], created: 1 };
    });
}
t('Neu einrichten nach „entfernt“: Verlauf und Vertrauensliste bleiben, Schlüssel und Raum-Ketten nicht; forget löscht alles', async () => {
    const { box, a, b } = await pair(), id = await a.id(), c = await second(box, C), idC = await c.id();
    await a.chat.learn(C);
    await a.chat.decide(C, idC, false);
    await a.store.module.put('rcsend:7', { idx: 3 });
    const texts0 = (await a.chat.history(B)).map(m => m.text);
    delete box.devs[id]; box.gone.add(id);
    await code(() => a.chat.poll(), 'removed');
    assert.deepStrictEqual((await a.chat.history(B)).map(m => m.text), texts0, 'nie von selbst gelöscht');
    await a.chat.setup({ fresh: true });
    assert.notStrictEqual(await a.id(), id);
    assert.deepStrictEqual((await a.chat.history(B)).map(m => m.text), texts0);
    assert.strictEqual((await pinOf(a, C, idC)).st, 'no', 'Abgelehntes bleibt abgelehnt');
    assert.strictEqual(await a.store.module.get('rcsend:7'), null);
    await a.chat.send(B, { text: 'mit neuem Gerät' });
    await b.sync();
    assert.ok((await b.texts(A)).includes('mit neuem Gerät'));
    await b.chat.send(A, { text: 'kommt an' });
    await a.sync();
    assert.ok((await a.texts(B)).includes('kommt an'));
    box.gone.add(await a.id()); delete box.devs[await a.id()];
    await code(() => a.chat.poll(), 'removed');
    await a.chat.setup({ fresh: true, forget: true });
    assert.deepStrictEqual([(await a.chat.history(B)).length, (await a.store.list('mid')).length], [0, 0]);
});
t('Entfernt beim Senden: Fehler statt „gesendet“, Nachricht als nicht gesendet markiert, Räume bekommen „locked“', async () => {
    const { box, a } = await pair(), id = await a.id();
    box.fail = (uid, act) => (act === 'send' && uid === A ? F.err(410, 'removed') : null);
    await code(() => a.chat.send(B, { text: 'zu spät' }), 'removed');
    assert.strictEqual((await a.chat.history(B)).find(m => m.text === 'zu spät').unsent, true);
    assert.ok(!(await a.chat.history(B)).find(m => m.text === 'hallo').unsent);
    const w = await pair();
    w.box.fail = (uid, act) => (act === 'send' && uid === A ? F.err(409, 'anderswo') : null);
    const e = await code(() => w.a.chat.e2e.sendPayload(B, { t: 'rkey', k: 1 }), 'locked');
    assert.ok(e.retry && id);
});
t('Server sagt immer „rueckgespult“: ein Neuaufbau, dann Ruhe – keine Endlosschleife, nichts geht verloren', async () => {
    let time = Date.now();
    const box = F.mailbox(), a = await F.client(box, A, { now: () => time }), b = await F.client(box, B);
    await a.chat.send(B, { text: '1' }); await b.sync();
    box.fail = (uid, act) => (act === 'send' && uid === A ? F.err(409, 'rueckgespult') : null);
    const pubs = () => box.calls.filter(x => x.a === 'publish' && x.uid === A).length, n0 = pubs();
    await a.chat.send(B, { text: 'hängt' });
    for (let i = 0; i < 4; i++) await a.chat.poll();
    assert.ok(pubs() - n0 <= 2, pubs() - n0 + ' publish');
    time += 6 * 60000;
    box.fail = null;
    await a.chat.poll(); await a.chat.poll();
    await b.sync();
    assert.ok((await b.texts(A)).includes('hängt'));
});
t('Zertifikat, dessen Aussteller inzwischen weg ist, sperrt das Gerät nicht aus; falsches wird gar nicht erst übernommen', async () => {
    const { box, a } = await pair(), a2 = await second(box, A), id2 = await a2.id();
    const cert = await a.chat.certify(F.copy(box.devs[id2]));
    await code(() => a2.chat.setCert(Object.assign({}, cert, { at: cert.at + 1 })), 'cert');
    delete box.devs[await a.id()];
    await a2.chat.setCert(cert);
    assert.ok(box.devs[id2] && !box.devs[id2].cert);
    await a2.chat.poll();
});
t('Anderer Tab baut genau zwischen zwei Lesevorgängen neu auf: das Gerät gilt nicht als „anderswo benutzt“', async () => {
    const { box, a, b } = await pair(), tab = await F.client(box, A, { browser: a.br, noSetup: true }), id = await a.id();
    const get = a.store.instance;
    let once = true;
    a.store.instance = async () => {
        if (once) {
            once = false;
            box.devs[id].seq = 1000;
            box.fail = (uid, act) => (act === 'publish' && uid === A ? F.err(503, '') : null);
            await tab.chat.send(B, { text: 'Tab' });
        }
        return get();
    };
    await a.chat.poll().catch(e => { assert.ok(e.retry, e.stack); });
    if (once) await a.store.instance();
    await a.chat.poll().catch(e => { assert.ok(e.retry, e.stack); });
    assert.ok((await a.chat.status()).setup, 'Gerät noch da');
    box.fail = null;
    await a.chat.poll(); await b.sync();
    assert.ok((await b.texts(A)).includes('Tab'));
});
t('Unlesbares vom Server verdrängt nie den Verlauf; unbekannte Absender bekommen keine Unterhaltung', async () => {
    const { box, a, b } = await pair(), id = await a.id(), idB = await b.id();
    for (let i = 0; i < 60; i++) raw(box, id, B, idB, { h: { dh: rnd(32), pn: 0, n: i }, c: rnd(40) });
    for (let i = 0; i < 30; i++) raw(box, id, F.U('d').replace('0000', String(1000 + i)), 'ab'.repeat(8), { h: { dh: rnd(32), pn: 0, n: 0 }, c: rnd(40) });
    await a.sync();
    assert.strictEqual((await lines(a, B)).length, 20);
    assert.strictEqual((await lines(a, 'system')).length, 20);
    assert.deepStrictEqual([...new Set((await a.store.list('msg')).map(x => x.id.split('|')[0]))].sort(), ['system', B].sort());
    assert.deepStrictEqual(await a.texts(B), ['zurück']);
    assert.strictEqual(box.inbox.filter(m => m.to === id).length, 0);
    assert.ok(box.calls.filter(x => x.a === 'bundles' && x.uid === A).length <= 3, 'höchstens ein Neuaufbau');
});
t('Gruppen, Anrufe, Fernsteuerung: neutrale Zeile ohne Inhalt, zusammengefasst; von Abgelehnten und eigenen Geräten nichts', async () => {
    const { box, a, b } = await pair(), id = await a.id(), idB = await b.id();
    for (let i = 0; i < 3; i++) raw(box, id, B, idB, { g: 'ab'.repeat(8), s: 'x', i, c: rnd(40), sig: rnd(64) });
    await b.chat.e2e.sendPayload(A, { t: 'gctl', op: 'sync', gid: 'ab'.repeat(8), name: 'GEHEIM' });
    await b.chat.e2e.sendPayload(A, { t: 'call', op: 'offer', call: 'x', sdp: 'GEHEIM' });
    await b.chat.e2e.sendPayload(A, { t: 'call', op: 'hangup', call: 'x' });
    await b.chat.e2e.sendPayload(A, { t: 'toykey', k: 'GEHEIM' });
    await b.chat.e2e.sendPayload(A, { t: 'neuart' });
    await b.chat.e2e.sendPayload(A, { t: 'umfrage', fb: 'GEHEIM' });
    await a.sync();
    const l = await lines(a, B);
    assert.deepStrictEqual(l.map(m => [m.kind, m.n, m.from]).sort(), [['app', 2, B], ['call', 1, B], ['group', 4, B]]);
    assert.ok(!JSON.stringify(l).includes('GEHEIM') && !/fernsteuer|toy/i.test(JSON.stringify(l)));
    assert.deepStrictEqual(await a.chat.unread(), { [B]: 1 }, 'zählen nicht als Nachricht');
    await a.chat.decide(B, idB, false);
    raw(box, id, B, idB, { g: 'cd'.repeat(8), s: 'x', i: 9, c: rnd(40), sig: rnd(64) });
    raw(box, id, A, 'ab'.repeat(8), { g: 'cd'.repeat(8), s: 'x', i: 9, c: rnd(40), sig: rnd(64) });
    await a.sync();
    assert.strictEqual((await lines(a, B)).find(m => m.kind === 'group').n, 4);
    assert.strictEqual((await lines(a, 'system')).length, 0);
});
t('Inhalte: Hinweiszeilen nicht ansprechbar, Zeit aus der Zukunft begrenzt, gleiche id ersetzt nichts, fremde Felder weg', async () => {
    const { box, a, b } = await pair(), id = await a.id(), idB = await b.id();
    raw(box, id, B, idB, { h: { dh: rnd(32), pn: 0, n: 0 }, c: rnd(40) });
    await a.sync();
    const err = (await lines(a, B))[0], mine = (await a.chat.history(B)).find(m => m.me);
    const say = p => b.chat.e2e.sendPayload(A, Object.assign({ at: Date.now(), conv: C, sync: 1 }, p));
    for (const p of [{ t: 'react', ref: err.id, emoji: '🔥' }, { t: 'del', ref: err.id }, { t: 'del', ref: mine.id }, { t: 'edit', ref: mine.id, text: 'fremd' }, { t: 'react', ref: mine.id, emoji: '<img>' },
        { t: 'msg', id: mine.id, text: 'ersetzt' }, { t: 'msg', id: err.id, text: 'x' }, { t: 'msg', id: '__proto__', text: 'proto' }, { t: 'react', ref: 'constructor', emoji: '🔥' },
        { t: 'msg', id: 'zukunft', at: 9e15, text: '<b>x</b>', extra: 'y'.repeat(9000), reply: { id: 'r'.repeat(99), text: 'z'.repeat(999), html: 1 }, img: { b: 'kein' } },
        { t: 'msg', id: 'v1', voice: { v: 1, b: 'a'.repeat(32), h: 'b'.repeat(64), k: rnd(32), n: rnd(12), m: 'text/html', d: 9e9, s: -1, w: '<>', evil: { a: 1 } } },
        { t: 'msg', id: 'v2', voice: { v: 1, b: '../x' } }, { t: 'read', upto: 9e15 }, { t: 'msg', id: 'obj', text: { a: 1 } }]) await say(p);
    await a.sync();
    const h = await a.chat.history(B), get = x => h.find(m => m.id === x);
    assert.deepStrictEqual(get(err.id), err);
    assert.deepStrictEqual([get(mine.id).text, get(mine.id).reacts, get(mine.id).read], [mine.text, undefined, true]);
    const z = get('zukunft');
    assert.ok(z.at <= Date.now() && z.text === '<b>x</b>' && !z.extra && !z.img && z.reply.id.length === 40 && z.reply.text.length === 140 && !z.reply.html);
    assert.deepStrictEqual(Object.keys(get('v1').voice).sort(), ['b', 'd', 'h', 'k', 'm', 'n', 's', 'v', 'w']);
    assert.deepStrictEqual([get('v1').voice.m, get('v1').voice.d, get('v1').voice.s, get('v1').voice.w], ['audio/webm', 120000, 0, '']);
    assert.ok(!get('v2') && get('obj').text === '');
    assert.strictEqual((await a.chat.history(C)).length, 0, 'conv und sync eines Kontakts zählen nicht');
    assert.deepStrictEqual(await a.errors(), [err.text]);
});
t('Eingang für Module: Fluten eines Absenders ist begrenzt, „hello“ zählt je Gerät einmal, andere bleiben', async () => {
    const { box, a, b } = await pair(), c = await second(box, C);
    await c.chat.e2e.sendPayload(A, { t: 'rkey', n: 'von C' });
    await a.sync();
    const idB = await b.id();
    for (let k = 0; k < 4; k++) await a.store.tx(async tx => { for (let i = 0; i < 100; i++) await tx.inbox({ type: 'rkey', from: B, device: idB, data: { i } }); });
    await a.store.tx(async tx => { for (let i = 0; i < 9; i++) await tx.inbox({ type: 'hello', from: B, device: idB, data: {} }); });
    await b.chat.e2e.sendPayload(A, { t: 'rkey', n: 'letzter' });
    await a.sync();
    const l = await a.store.list('inbox');
    assert.strictEqual(l.filter(x => x.value.from === B).length, 300);
    assert.strictEqual(l.filter(x => x.value.type === 'hello').length, 1);
    assert.ok(l.some(x => x.value.data.n === 'letzter') && l.some(x => x.value.data.n === 'von C'));
});
t('Viele vorgemerkte „hello“: höchstens 5 je Abruf, eines ohne Paket hält die anderen nicht auf und fragt nicht ständig', async () => {
    const box = F.mailbox(), a = await F.client(box, A), others = [];
    for (let i = 0; i < 7; i++) { const u = F.U(String(i + 1)), c = await F.client(box, u); others.push([u, await c.id()]); await a.chat.learn(u); }
    box.view = (uid, act, out, b) => { if (act === 'bundles' && uid === A && b.uid === others[0][0]) out.bundles = []; };
    await a.store.tx(async tx => { for (const [u, d] of others) await tx.hello(u, d); });
    const asked = () => box.calls.filter(x => x.a === 'bundles' && x.uid === A);
    await a.chat.poll();
    assert.strictEqual(asked().length, 5);
    for (let i = 0; i < 4; i++) await a.chat.poll();
    assert.strictEqual(asked().filter(x => x.b.uid === others[0][0]).length, 1);
    assert.strictEqual(new Set(sendsTo(box, A)).size, 6);
});
t('Merkliste der ids: Altes fällt weg, was noch im Verlauf steht, bleibt; alte Bytes kommen trotzdem nicht noch einmal an', async () => {
    let time = Date.now();
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B, { now: () => time });
    await a.chat.send(B, { text: 'alt' });
    const old = F.copy(box.inbox[0]);
    await b.sync();
    await b.chat.send(A, { text: 'antwort' }); await a.sync(); await a.chat.send(B, { text: 'weiter' }); await b.sync();
    await b.store.tx(async tx => { for (let i = 0; i < 50; i++) tx.put('mid', A + '|weg' + i, { at: 1 }, time - 200 * 86400000); tx.put('mid', A + '|neu', { at: 1 }); });
    time += 2 * 86400000;
    await b.sync();
    const ids = (await b.store.list('mid')).map(x => x.id);
    assert.ok(!ids.some(x => x.includes('|weg')) && ids.includes(A + '|neu') && ids.length === 4);
    // Prüfsummen und ids weg (wie nach Monaten): der Server spielt die alte Nachricht zurück
    await b.store.tx(async tx => { for (const s of ['seen', 'mid']) for (const x of await tx.list(s)) tx.del(s, x.id); });
    box.inbox.push(Object.assign(old, { id: box.nextId++ }));
    await b.sync();
    assert.strictEqual((await b.texts(A)).filter(x => x === 'alt').length, 1);
});
t('Volle Geräteliste: eigene Entscheidungen lassen sich nicht hinausdrängen, Widerrufe gehen immer', async () => {
    const { box, a, b } = await pair(), T = a.self.GChatTrust, idB = await b.id(), b2 = await second(box, B), id2 = await b2.id();
    let n = await a.chat.safety(B);
    await a.chat.verify(B, true, n.shown.filter(x => x === idB));
    assert.strictEqual((await pinOf(a, B, id2)).st, 'new');
    let fake = [];
    box.view = (uid, act, out, x) => { if (act === 'devices' && uid === A && x.uid === B && fake.length) out.devices = fake; };
    for (let i = 0; i < 4; i++) { fake = forged(32); await a.chat.learn(B); }
    const rec = await a.store.get('pin', B);
    assert.ok(Object.keys(rec.dev).length <= T.PIN_MAX);
    assert.strictEqual(rec.dev[id2].how, 'user');
    assert.ok(rec.verified && Object.values(rec.dev).filter(p => p.st === 'ok').length <= 1, 'keins davon bestätigt');
    const victim = forged(1)[0];
    await a.store.tx(tx => T.revoke(tx, { person: B, keys: [victim.ik_sig], now: Date.now(), self: { id: 'x' } }));
    assert.strictEqual((await pinOf(a, B, victim.device)).st, 'no');
    fake = [victim];
    await code(() => a.chat.send(B, { text: 'x' }), 'TRUST');
    await code(() => a.chat.verify(B, true, []), 'args');
});
t('Annehmen: ein unbrauchbarer zurückgehaltener Eintrag verhindert es nicht; Ungelesen zählt nur einmal', async () => {
    const { box, a, b } = await pair();
    await a.chat.verify(B, true, (await a.chat.safety(B)).shown);
    const b2 = await second(box, B), id2 = await b2.id();
    await a.chat.learn(B); await a.chat.markRead(B);
    await b2.chat.send(A, { text: 'von zwei' });
    await a.sync();
    assert.deepStrictEqual(await a.chat.unread(), { [B]: 1 });
    await a.store.tx(tx => a.self.GChatTrust.hold(tx, { person: B, device: id2, now: Date.now() }, { p: { t: 'msg', id: 'gut', text: 'gut' }, mid: 1 }));
    await a.store.tx(tx => a.self.GChatTrust.hold(tx, { person: B, device: id2, now: Date.now() }, { p: { t: 'react', ref: 'gut', emoji: '🔥' }, mid: 2 }));
    await a.store.tx(async tx => { await a.self.GChatTrust.release(tx, Date.now(), () => { throw new Error('kaputt'); }); });
    await a.chat.decide(B, id2, true);
    assert.deepStrictEqual((await a.texts(B)).slice(-2).sort(), ['gut', 'von zwei']);
    assert.deepStrictEqual(await a.chat.unread(), { [B]: 1 });
    // apply wirft bei jedem Eintrag: die Entscheidung steht trotzdem
    const a2 = await second(box, A);
    await a.chat.ownDevices();
    await a.store.tx(tx => a.self.GChatTrust.hold(tx, { person: A, device: '0'.repeat(16), now: Date.now() }, { p: null, mid: 3 }));
    await a.store.tx(async tx => { tx.put('pin', C, { v: 1, verified: false, dev: { ['1'.repeat(16)]: { st: 'ok' } } }); await a.self.GChatTrust.hold(tx, { person: C, device: '1'.repeat(16), now: Date.now() }, { p: {}, mid: 4 }); assert.strictEqual(await a.self.GChatTrust.release(tx, Date.now(), () => { throw new Error('kaputt'); }), 0); });
    assert.ok(await a2.id());
});
t('Im Ausgang, dann abgelehnt: wird nie gesendet und steht im Verlauf als nicht gesendet (unsent)', async () => {
    const { box, a, b } = await pair(), idB = await b.id();
    box.fail = (uid, act) => (act === 'send' ? F.err(500, '') : null);
    const m = await a.chat.send(B, { text: 'nie' });
    assert.ok(!(await a.chat.history(B)).find(x => x.id === m.id).unsent);
    await a.chat.decide(B, idB, false);
    box.fail = null;
    await a.chat.flush(); await b.sync();
    assert.strictEqual((await a.chat.history(B)).find(x => x.id === m.id).unsent, true);
    assert.deepStrictEqual([(await a.chat.pending()).length, (await b.texts(A)).includes('nie')], [0, false]);
});
t('Im Ausgang, dann wieder „offen“: bleibt sichtbar liegen und geht erst nach dem Annehmen hinaus; abgelehnt → weg', async () => {
    const { box, a, b } = await pair(), idB = await b.id();
    box.fail = (uid, act) => (act === 'send' ? F.err(500, '') : null);
    await a.chat.send(B, { text: 'wartet' });
    const b2 = await second(box, B);
    await a.chat.verify(B, true, [await b2.id()]);
    box.fail = null;
    const n = sendsTo(box, A).length;
    await a.chat.flush();
    assert.strictEqual(sendsTo(box, A).length, n);
    assert.deepStrictEqual((await a.chat.pending()).map(x => x.failed), ['TRUST']);
    await a.chat.decide(B, idB, true);
    await a.chat.flush(); await b.sync();
    assert.ok((await b.texts(A)).includes('wartet'));
    // dasselbe, wenn dazwischen alles neu aufgebaut wird
    box.fail = (uid, act) => (act === 'send' ? F.err(500, '') : null);
    await a.chat.send(B, { text: 'wartet zwei' });
    await a.chat.verify(B, true, [await b2.id()]);
    box.fail = (uid, act) => (act === 'send' && uid === A ? F.err(409, 'rueckgespult') : null);
    await a.chat.send(B, { text: 'an das andere' });
    box.fail = null;
    await a.chat.poll(); await b.sync();
    assert.ok(!(await b.texts(A)).includes('wartet zwei'));
    await a.chat.decide(B, idB, true);
    await b.sync();
    assert.ok((await b.texts(A)).includes('wartet zwei'));
    box.fail = (uid, act) => (act === 'send' ? F.err(500, '') : null);
    await a.chat.send(B, { text: 'nie' });
    await a.chat.decide(B, idB, false);
    box.fail = null;
    const before = sendsTo(box, A).filter(x => x === idB).length;
    await a.chat.flush();
    assert.strictEqual(sendsTo(box, A).filter(x => x === idB).length, before);
});
t('Lag im Ausgang, inzwischen hat die Person ein anderes Gerät: geht einmal an die jetzigen Geräte, sonst „nicht gesendet“', async () => {
    const { box, a, b } = await pair(), offline = (uid, act) => (act === 'send' && uid === A ? F.err(500, '') : null);
    box.fail = offline;
    await a.chat.send(B, { text: 'späte Post' });
    const b2 = await second(box, B);
    delete box.devs[await b.id()];
    box.fail = null;
    await a.chat.poll(); await a.chat.poll();
    await b2.sync();
    assert.deepStrictEqual(await b2.texts(A), ['späte Post']);
    assert.ok(!(await a.chat.history(B)).find(m => m.text === 'späte Post').unsent);
    // der Server behauptet immer „gibt es nicht“: kein Kreislauf
    box.view = (uid, act, out, x) => { if (act === 'send' && uid === A) out.miss = x.msgs.map(m => m.dev); };
    const n = sendsTo(box, A).length;
    await a.chat.send(B, { text: 'nie angekommen' });
    for (let i = 0; i < 4; i++) await a.chat.poll();
    assert.strictEqual(sendsTo(box, A).length - n, 2);
    assert.ok((await a.chat.history(B)).find(m => m.text === 'nie angekommen').unsent);
});
t('403 „Ansicht als Rolle“, „confirm“: sichtbar, kein „später noch einmal“ – Nachricht und Vorgemerktes bleiben', async () => {
    const { box, a, b } = await pair(), idB = await b.id(), sends = () => box.calls.filter(x => x.a === 'send' && x.uid === A).length;
    box.fail = (uid, act) => (uid === A && ['send', 'bundles'].includes(act) ? F.err(403, 'preview') : null);
    const n = sends(), e = await code(() => a.chat.send(B, { text: 'in der Ansicht' }), 'preview');
    assert.ok(!e.retry && sends() === n + 1, 'ein Versuch');
    assert.deepStrictEqual((await a.chat.pending()).map(x => x.failed), [''], 'liegt noch im Ausgang');
    await a.store.tx(async tx => { await tx.hello(B, idB); });
    await code(() => a.chat.poll(), 'preview');
    assert.ok((await a.store.get('hello', B + '|' + idB)).open, 'hello bleibt vorgemerkt');
    box.fail = (uid, act) => (act === 'remove' ? F.err(403, 'confirm') : null);
    assert.ok(!(await code(() => a.chat.removeDevice(idB), 'confirm')).retry);
    for (const c of ['csrf', 'need_vrc', 'forbidden', 'locked']) {
        box.fail = (uid, act) => (uid === A && act === 'send' ? F.err(403, c) : null);
        await a.chat.send(B, { text: c });
    }
    box.fail = null;
    await a.chat.poll(); await b.sync();
    for (const x of ['in der Ansicht', 'csrf', 'need_vrc', 'forbidden', 'locked']) assert.strictEqual((await b.texts(A)).filter(y => y === x).length, 1, x);
});
t('403 „foreign“ (Gerät gehört zu anderer Anmeldung): neu einrichten statt kreisen, Verlauf bleibt; Räume bekommen „locked“', async () => {
    for (const act0 of ['publish', 'fetch', 'send']) {
        const { box, a } = await pair(), n = (await a.chat.history(B)).length;
        if (act0 === 'publish') await a.store.tx(async tx => { const r = await tx.get('dev', 'self'); r.dirty = true; tx.put('dev', 'self', r); });
        box.fail = (uid, act) => (uid === A && act === act0 ? F.err(403, 'foreign') : null);
        if (act0 === 'send') await code(() => a.chat.e2e.sendPayload(B, { t: 'rkey' }), 'locked'); else await code(() => a.chat.poll(), 'foreign');
        assert.deepStrictEqual([(await a.chat.status()).gone, (await a.chat.history(B)).length], ['foreign', n]);
        const calls = box.calls.length;
        assert.match((await code(() => a.chat.poll(), 'removed')).message, /anderen Anmeldung/);
        assert.strictEqual(box.calls.length, calls, 'keine Anfrage mehr');
        box.fail = null;
        await a.chat.setup({ fresh: true });
        await a.chat.send(B, { text: 'neu' });
    }
});
t('503 (Sperre gerade nicht prüfbar) wird nachgereicht, 400 „long“ sichtbar ohne den Rest aufzuhalten, „miss“ zählt nicht als erreicht', async () => {
    const { box, a, b } = await pair();
    box.fail = () => F.err(503, 'busy');
    assert.ok((await code(() => a.chat.poll(), 'busy')).retry);
    assert.ok((await code(() => a.chat.e2e.sendPayload(B, { t: 'rkey' }), 'busy')).retry);
    box.fail = (uid, act) => (uid === A && act === 'send' ? F.err(503, 'busy') : null);
    await a.chat.send(B, { text: 'später' });
    box.fail = null;
    await a.chat.flush();
    let first = true;
    box.fail = (uid, act) => { if (act !== 'send' || !first) return null; first = false; return F.err(400, 'long'); };
    await a.chat.send(B, { text: 'zu lang' });
    await a.chat.send(B, { text: 'danach' });
    assert.deepStrictEqual((await a.chat.pending()).map(x => x.failed), ['long']);
    await b.sync();
    assert.deepStrictEqual((await b.texts(A)).slice(-2), ['später', 'danach']);
    box.fail = null;
    const idB = await b.id(), b2 = await second(box, B), id2 = await b2.id();
    box.view = (uid, act, out, x) => { if (act === 'send' && uid === A) out.miss = x.msgs.map(m => m.dev).filter(d => d === id2); };
    assert.deepStrictEqual(await a.chat.e2e.sendPayload(B, { t: 'rkey' }), [idB]);
});
t('Nach klarer Absage (429) neue Nummer, ohne Antwort dieselbe', async () => {
    const { box, a } = await pair(), seqs = () => box.calls.filter(x => x.a === 'send' && x.uid === A).slice(-2).map(x => x.b.seq);
    for (const [f, equal] of [[F.err(429, 'rate'), false], ['lost', true], [F.err(502, ''), true]]) {
        box.fail = (uid, act) => (act === 'send' ? f : null);
        await a.chat.send(B, { text: 'n' });
        box.fail = null;
        await a.chat.flush();
        const [x, y] = seqs();
        assert.ok(equal ? x === y : y > x, JSON.stringify([x, y]));
    }
});
t('Netz (httpNet): Codes, Zusatzfelder, Antworten ohne JSON, multipart, Zeitgrenze', async () => {
    const self = F.browser().load(), net = self.GChatCore.httpNet('gchatapi.php', () => 'tok');
    let seen = null;
    const answer = (status, body, type) => { self.fetchFn = async (url, o) => { seen = { url, o }; return new Response(body, { status, headers: { 'content-type': type || 'application/json' } }); }; };
    const err = async (...x) => { answer(...x); try { await net.call('x&y', { a: 1 }); } catch (e) { return [e.status, e.code, e.retry, e.ver, e.seq]; } throw new Error('kein Fehler'); };
    assert.deepStrictEqual(await err(409, '{"error":"x","code":"conflict","ver":0}'), [409, 'conflict', false, 0, undefined]);
    assert.deepStrictEqual(await err(409, '{"error":"x","code":"rueckgespult","seq":7}'), [409, 'rueckgespult', false, undefined, 7]);
    assert.strictEqual(seen.url, 'gchatapi.php?a=x%26y');
    assert.ok(seen.o.headers['X-CSRF-Token'] === 'tok' && seen.o.credentials === 'same-origin' && seen.o.redirect === 'error' && seen.o.body === '{"a":1}');
    assert.deepStrictEqual((await err(401, '{"error":"x"}')).slice(1, 3), ['locked', true]);
    assert.deepStrictEqual((await err(400, '{"error":"x"}')).slice(1, 3), ['', false]);
    assert.strictEqual((await err(404, '<html>nginx', 'text/html'))[2], true, 'nicht unsere Schnittstelle: später noch einmal');
    assert.strictEqual((await err(200, '<html>', 'text/html'))[2], true);
    assert.strictEqual((await err(413, '<html>', 'text/html'))[2], false);
    answer(200, new Uint8Array([1, 2]), 'application/octet-stream');
    assert.deepStrictEqual([...await net.bin('blob_get', {})], [1, 2]);
    answer(200, '{}');
    await net.call('album_put', { ct: new Uint8Array([9]), meta: { a: 1 }, n: 3 });
    assert.ok(seen.o.body instanceof FormData && !seen.o.headers['Content-Type'] && seen.o.body.get('meta') === '{"a":1}' && seen.o.body.get('ct').size === 1);
    self.fetchFn = async () => { throw new TypeError('offline'); };
    await assert.rejects(net.call('x'), e => e.net && e.retry);
});
// ---------------------------------------------------------------- Zertifikat-Vektor
t('Vektor Geräte-Zertifikat (fixtures/chat-e2e/devcert.json, Format wie der Server prüft)', async () => {
    const raw = require('fs').readFileSync(__dirname + '/fixtures/chat-e2e/devcert.json');
    assert.strictEqual(crypto.createHash('sha256').update(raw).digest('hex'), 'cb0fac66faf0559d6330d928bb61a9964e5fc16d1b9e5e793bf06d28db24674b');
    const v = JSON.parse(raw), T = F.browser().load().GChatTrust, C2 = F.browser().load().GcE2ECore;
    assert.strictEqual(C2.hex(T.certData(v.uid, v.issuer.ik_sig, v.device.ik_sig, v.device.ik_dh, v.at)), v.data);
    const cert = { by: v.issuer.device, sig: v.sig, at: v.at };
    assert.ok(await T.verifyCert(v.uid, v.issuer.ik_sig, v.device, cert));
    assert.ok(!(await T.verifyCert(v.uid.replace('1', '2'), v.issuer.ik_sig, v.device, cert)));
    const key = crypto.createPrivateKey({ key: Buffer.from(v.issuer.pkcs8, 'base64'), format: 'der', type: 'pkcs8' });
    const made = await T.makeCert(async b => crypto.sign(null, b, key), v.issuer.device, v.uid, v.issuer.ik_sig, v.device, v.at);
    assert.strictEqual(made.sig, v.sig);
});

// ---------------------------------------------------------------- Räume und Alben über die echte Anbindung
async function world() {
    const box = F.mailbox(), web = Fake.server(), people = {};
    for (const [k, uid] of [['a', A], ['b', B], ['c', C]]) {
        const c = await F.client(box, uid), id = await c.id();
        web.devices[uid] = [{ id, pub: box.devs[id].ik_sig }];
        const bridge = c.self.GcE2EBridge.create(c.chat.e2e, web.net(uid));
        c.room = new c.self.GcRoomCrypt.RoomCrypt(bridge, { pauseMs: 1, againMs: 0 });
        c.album = new c.self.GcAlbumCrypt.AlbumCrypt(bridge, { pauseMs: 1 });
        c.room.attach();
        if (c.album.attach) c.album.attach();
        people[k] = c;
    }
    web.rooms[7] = [A, B, C];
    web.albums[5] = { owner: A, members: [A, B, C] };
    const all = async () => { for (let i = 0; i < 3; i++) for (const c of Object.values(people)) await c.sync(); };
    return Object.assign({ box, web, all }, people);
}
const texts = h => h.items.map(m => m.status === 'ok' ? m.text : m.status);
t('Räume: Schlüssel kommen über den Chat an, Abgelehnte lesen nichts Neues', async () => {
    const w = await world();
    await w.a.room.send(7, { text: 'eins' });
    await w.all();
    assert.deepStrictEqual(texts(await w.b.room.history(7)), ['eins']);
    assert.deepStrictEqual(texts(await w.c.room.history(7)), ['eins']);
    await w.a.chat.decide(C, await w.c.id(), false);
    await w.a.room.send(7, { text: 'zwei' });
    await w.all();
    assert.deepStrictEqual(texts(await w.b.room.history(7)), ['eins', 'zwei']);
    assert.deepStrictEqual(texts(await w.c.room.history(7)), ['eins', 'pending']);
    await w.a.chat.decide(C, await w.c.id(), true);
    await w.all();
    await w.a.room.send(7, { text: 'drei' });
    await w.all();
    assert.strictEqual(texts(await w.c.room.history(7)).pop(), 'drei');
});
t('Räume: „hello“ nach verworfener Sitzung lässt den laufenden Schlüssel noch einmal kommen', async () => {
    const w = await world();
    await w.a.room.send(7, { text: 'eins' });
    await w.all();
    await w.b.store.module.del('rc_read:7');
    await w.b.store.tx(async tx => { await tx.dropSessions(A); });
    await w.b.chat.poll();
    await w.all();
    assert.deepStrictEqual(texts(await w.b.room.history(7)), ['eins']);
});
/** 1×1-PNG mit richtigen Prüfsummen */
function png1() {
    const zlib = require('zlib'), chunk = (type, data) => { const body = Buffer.concat([Buffer.from(type), data]), n = Buffer.alloc(4), c = Buffer.alloc(4); n.writeUInt32BE(data.length); c.writeUInt32BE(zlib.crc32(body) >>> 0); return Buffer.concat([n, body, c]); };
    const head = Buffer.from([0, 0, 0, 1, 0, 0, 0, 1, 8, 0, 0, 0, 0]);
    return Buffer.concat([Buffer.from('89504e470d0a1a0a', 'hex'), chunk('IHDR', head), chunk('IDAT', zlib.deflateSync(Buffer.from([0, 0]))), chunk('IEND', Buffer.alloc(0))]).toString('hex');
}
t('Alben: hochladen, lesen, Schlüssel anfordern', async () => {
    const w = await world(), png = new Uint8Array(Buffer.from(png1(), 'hex'));
    await w.a.album.upload(5, png, 'Sommer');
    await w.all();
    const list = await w.b.album.photos(5);
    assert.deepStrictEqual(list.items.map(x => [x.status, x.caption]), [['ok', 'Sommer']]);
});

(async () => {
    let fails = 0, n = 0;
    const filter = process.argv[2] || '';
    for (const [name, fn] of tests) {
        if (filter && !name.includes(filter)) continue;
        n++;
        try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + String(e && e.stack).split('\n').slice(0, 8).join('\n     ')); }
    }
    console.log(n - fails + '/' + n + ' Prüfungen bestanden');
    process.exit(fails ? 1 : 0);
})();
