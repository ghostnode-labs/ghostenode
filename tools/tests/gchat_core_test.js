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
        assert.deepStrictEqual(await a.chat.status(), { setup: false, gone: why, device: '' });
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
t('Wiederherstellung (für B6): gleiches Gerät, „hello“ an Gepinnte, alte Nachrichten nur gezählt', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), P = b.self.GChatProto;
    const idDh = await P.newBackupPair('X25519'), idSig = await P.newBackupPair('Ed25519');
    const wrapKey = await crypto.webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
    const load = async (pairKey, alg, use) => { const iv = crypto.randomBytes(12); const w = await crypto.webcrypto.subtle.wrapKey('pkcs8', pairKey, wrapKey, { name: 'AES-GCM', iv }); return crypto.webcrypto.subtle.unwrapKey('pkcs8', w, wrapKey, { name: 'AES-GCM', iv }, { name: alg }, false, use); };
    const identity = async () => ({ idDh: { pub: idDh.pub, priv: await load(idDh.priv, 'X25519', ['deriveBits']) }, idSig: { pub: idSig.pub, priv: await load(idSig.priv, 'Ed25519', ['sign']) } });
    await b.chat.restore({ identity: await identity() });
    const id = await b.id();
    await a.chat.send(B, { text: '1' }); await b.sync(); await b.chat.send(A, { text: '2' }); await a.sync();
    await a.chat.send(B, { text: 'vor dem Verlust' });
    const pins = Object.fromEntries((await b.store.list('pin')).map(x => [x.id, x.value]));
    const b2 = await F.client(box, B, { noSetup: true });
    await b2.chat.restore({ identity: await identity(), pins });
    assert.strictEqual(await b2.id(), id);
    await code(() => b.chat.poll(), 'anderswo');
    await b2.sync();
    assert.ok((await b2.errors()).some(x => x.includes('1 Nachricht(en) aus der Zeit vor')), String(await b2.errors()));
    await a.sync();
    await a.chat.send(B, { text: 'danach' });
    await b2.sync();
    assert.deepStrictEqual(await b2.texts(A), ['danach']);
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
