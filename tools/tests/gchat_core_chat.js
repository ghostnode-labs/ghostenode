// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B5 – der ganze Browser-Ablauf (Speicher, Vertrauen, Kern) gegen die ECHTE Klasse Chat der App über den Schein-Briefkasten,
// in beide Richtungen: zufällige Folgen mit Verlust, Vertauschung, Wiederholung, verlorenen Antworten, zwei Geräten je Konto, dazu ein
// bösartiger Server. Aufruf (nicht Teil des automatischen Laufs ohne App-Quellen):
//   GCHAT_APP_BACKEND=<App>/backend [GCHAT_OLD_BACKEND=<App 9.9.9>/backend] node tools/tests/gchat_core_chat.js [Anzahl=60] [Startwert=1]
// Nur Testdaten, keine Konten, kein Netz.
'use strict';
const assert = require('assert');
const crypto = require('crypto');
const path = require('path');
const F = require('./gchat_fake.js');

const PEOPLE = [F.U('a'), F.U('b')];
const other = uid => PEOPLE.find(u => u !== uid);

function appClient(Chat, box, uid) {
    const mem = {}, app = { db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: 't', account: { vrc_id: uid } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } };
    const c = new Chat(app, { encrypt: s => s, decrypt: s => s });
    c.call = box.api(uid);
    if (c.sig) { c.sig.available = () => false; c.sig.device = async () => null; }
    const list = () => Object.values(c.convs()).flat();
    const me = {
        kind: c.trust ? 'neu' : 'alt', uid, app: c,
        id: async () => (await c.device()).id,
        send: (to, text) => c.send(to, text),
        async sync() { c.helloAt = 0; c.ownAt = Date.now(); if (c.trust) c.put(c.key('chat_heal'), {}); await c.poll(); },
        async trustOwn() { if (!c.trust) return; await c.ownDevices(); const mine = await me.id(); for (const [id, d] of Object.entries(box.devs)) if (d.uid === uid && id !== mine) c.decide(uid, id, true); },
        texts: async () => list().filter(m => !m.sys && !m.me).map(m => m.text),
        mine: async () => list().filter(m => !m.sys && m.me).map(m => m.text),
        errors: async () => list().filter(m => m.sys).map(m => m.text),
        close() {},
    };
    return me;
}
async function webClient(box, uid) {
    const c = await F.client(box, uid), peer = other(uid);
    return {
        kind: 'web', uid, raw: c, id: c.id,
        send: (to, text) => c.chat.send(to, { text }),
        /** die 6-Stunden-Bremse fürs Neuaufbauen ist hier abgelaufen (die App-Seite setzt ihre ebenso zurück) */
        async sync() {
            await c.store.tx(async t => { for (const x of await t.list('hello')) if (!x.value.open) t.put('hello', x.id, { open: false, at: 0 }); });
            return c.sync();
        },
        async trustOwn() { await c.chat.ownDevices(); const mine = await c.id(); for (const [id, d] of Object.entries(box.devs)) if (d.uid === uid && id !== mine) await c.chat.decide(uid, id, true); },
        texts: () => c.texts(peer), mine: () => c.mine(peer), errors: c.errors,
        async drop() { await c.store.tx(async t => { await t.dropSessions(); }); await c.chat.poll(); },
        close: c.close,
    };
}

function prng(seed) { let a = seed >>> 0; return () => { a = (a + 0x6d2b79f5) >>> 0; let t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }; }

/** ohne Verlust muss jede Nachricht genau einmal ankommen; mit Verlust/Verwerfen muss es danach von selbst wieder gehen */
async function one(seed, Chats, stats) {
    const r = prng(seed), rough = seed % 2 === 1, box = F.mailbox(), clients = [];
    const kinds = ['web'].concat(Chats.map((_, i) => i));
    const make = async (kind, uid) => { const c = kind === 'web' ? await webClient(box, uid) : appClient(Chats[kind], box, uid); clients.push(c); c.dev = await c.id(); return c; };
    await make('web', PEOPLE[0]);
    await make(kinds[1 + Math.floor(r() * Chats.length)], PEOPLE[1]);
    if (r() < 0.45) await make(kinds[Math.floor(r() * kinds.length)], PEOPLE[Math.floor(r() * 2)]);
    for (const c of clients) await c.trustOwn();
    const oldPair = clients.filter(c => c.kind === 'alt').length > 1;
    const sent = [];
    const say = async c => { const text = 'S' + seed + '-' + sent.length + (r() < 0.3 ? ' 🦊ä' : ''); sent.push({ c, text }); await c.send(other(c.uid), text); stats.sent++; };
    const pick = () => clients[Math.floor(r() * clients.length)];
    for (let i = 0; i < 20; i++) {
        const c = pick(), v = r(), n = box.inbox.length, at = Math.floor(r() * n);
        if (process.env.TRACE) console.log('op', i, v.toFixed(2), c.kind, c.uid.slice(4, 5), c.dev.slice(0, 4), box.inbox.map(m => m.from_dev.slice(0, 4) + '>' + m.to.slice(0, 4) + (JSON.parse(m.body).pre ? 'P' : '')).join(' '), 'at', at);
        if (v < 0.42) await say(c);
        else if (v < 0.7) await c.sync();
        else if (v < 0.76 && n > 1) { const j = Math.floor(r() * n), x = box.inbox[at]; box.inbox[at] = box.inbox[j]; box.inbox[j] = x; stats.swapped++; }
        else if (v < 0.82 && n) {
            // Wiederholung: derselbe Text noch einmal (die alten Apps zeigen dafür eine Fehlerzeile, der Browser nichts)
            const m = box.inbox[at];
            if (box.devs[m.to] && clients.find(y => y.dev === m.to).kind === 'web') { box.inbox.push(Object.assign({}, m, { id: box.nextId++ })); stats.repeated++; }
        }
        else if (v < 0.88 && c.kind === 'web') {
            box.fail = (uid, a) => (a === 'ack' && uid === c.uid ? F.err(500, '') : null);
            await c.sync().catch(e => { assert.ok(e.retry, e.stack); });
            box.fail = null; stats.lostAck++;
        }
        else if (v < 0.93 && c.kind === 'web') {
            box.fail = (uid, a) => (a === 'send' && uid === c.uid ? 'lost' : null);
            await say(c);
            box.fail = null; stats.lostSend++;
        }
        else if (rough && n && v < 0.97) { box.inbox.splice(at, 1); stats.dropped++; }
        else if (rough && c.kind === 'web') { await c.drop(); stats.sessions++; }
        else await c.sync();
    }
    const settle = async () => {
        for (let k = 0; k < 4; k++) for (const c of clients) {
            if (process.env.TRACE) console.log('sync', c.kind, c.dev.slice(0, 4), box.inbox.filter(m => m.to === c.dev).map(m => m.from_dev.slice(0, 4) + (JSON.parse(m.body).pre ? 'P' + JSON.parse(m.body).pre.ek.slice(0, 4) : '') + ':' + JSON.parse(m.body).h.dh.slice(0, 4) + JSON.parse(m.body).h.n).join(' '));
            await c.sync();
            if (process.env.TRACE) console.log('  errors', (await c.errors()).length);
        }
    };
    await settle();
    if (!rough && !oldPair) {
        for (const c of clients) {
            assert.deepStrictEqual(await c.errors(), [], c.kind + ': keine Fehler');
            assert.deepStrictEqual((await c.texts()).sort(), sent.filter(m => m.c.uid !== c.uid).map(m => m.text).sort(), c.kind + ': jede Nachricht genau einmal');
            assert.deepStrictEqual((await c.mine()).sort(), sent.filter(m => m.c.uid === c.uid).map(m => m.text).sort(), c.kind + ': eigene Geräte abgeglichen');
        }
    }
    // Probe: danach geht es in jede Richtung
    for (let round = 0; ; round++) {
        const from = sent.length;
        for (const c of clients) await say(c);
        await settle();
        const missing = [];
        for (const c of clients) for (const m of sent.slice(from)) {
            if (m.c === c) continue;
            const have = m.c.uid === c.uid ? await c.mine() : await c.texts();
            if (!have.includes(m.text)) missing.push(m.c.kind + '→' + c.kind);
        }
        if (!missing.length || (oldPair && missing.every(y => y === 'alt→alt'))) { stats.rounds[round] = (stats.rounds[round] || 0) + 1; break; }
        assert.ok(round < 3, 'findet nicht wieder zusammen: ' + missing.join(', '));
    }
    stats.sequences++;
    for (const c of clients) { stats.kinds[c.kind] = (stats.kinds[c.kind] || 0) + 1; c.close(); }
}

/** bösartiger Server zwischen Browser (A) und neuer App (B): schiebt Geräte unter, tauscht Schlüssel, spielt Altes zurück */
async function attacks(Chats) {
    const sends = (box, uid) => box.calls.filter(x => x.a === 'send' && x.uid === uid).flatMap(x => x.b.msgs.map(m => m.dev));
    for (const [idx, Chat] of Chats.entries()) {
        const box = F.mailbox(), web = await webClient(box, PEOPLE[0]), app = appClient(Chat, box, PEOPLE[1]);
        await web.id(); await app.id();
        await web.send(PEOPLE[1], 'eins'); await app.sync(); await app.send(PEOPLE[0], 'zwei'); await web.sync();
        const old = F.copy(box.inbox);
        const v = await web.raw.chat.safety(PEOPLE[1]);
        assert.match(v.number, /^(\d{5} ){11}\d{5}$/);
        if (app.kind === 'neu') {
            const o = await app.app.open(PEOPLE[0]);
            assert.strictEqual(o.safety, v.number, 'gleiche Sicherheitsnummer in App und Browser');
            await web.sync();
        }
        await web.raw.chat.verify(PEOPLE[1], true, v.shown);
        // untergeschobene Geräte unter beiden Konten (echte Schlüssel des Angreifers)
        const evilB = await F.client(box, F.U('e')), evilA = await F.client(box, F.U('f'));
        const idB = await evilB.id(), idA = await evilA.id();
        box.devs[idB].uid = PEOPLE[1];
        box.devs[idA].uid = PEOPLE[0];
        await web.send(PEOPLE[1], 'geheim');
        assert.ok(!sends(box, PEOPLE[0]).includes(idB) && !sends(box, PEOPLE[0]).includes(idA), 'Browser beliefert kein untergeschobenes Gerät');
        await app.sync();
        assert.ok((await app.texts()).includes('geheim'));
        // getauschte Schlüssel
        const good = F.copy(box.devs[app.dev = await app.id()]);
        Object.assign(box.devs[app.dev], { ik_dh: box.devs[idB].ik_dh, spk: box.devs[idB].spk });
        await assert.rejects(web.send(PEOPLE[1], 'niemals'), e => e.code === 'TRUST');
        Object.assign(box.devs[app.dev], good);
        // Altes zurückspielen: dieselben Bytes noch einmal, auch nach Jahren (ohne Prüfsummen-Merkliste)
        const mine = await web.raw.id(), before = (await web.texts()).length;
        for (const m of old.filter(x => x.to === mine)) box.inbox.push(Object.assign({}, m, { id: box.nextId++ }));
        await web.sync();
        assert.strictEqual((await web.texts()).length, before);
        await web.raw.store.tx(async t => { for (const x of await t.list('seen')) t.del('seen', x.id); });
        await app.send(PEOPLE[0], 'alt'); 
        const kept = F.copy(box.inbox.filter(x => x.to === mine));
        await web.sync();
        await web.raw.store.tx(async t => { for (const x of await t.list('seen')) t.del('seen', x.id); });
        for (const m of kept) box.inbox.push(Object.assign({}, m, { id: box.nextId++ }));
        await web.sync();
        assert.strictEqual((await web.texts()).filter(x => x === 'alt').length, 1, 'Wiederholung nie zweimal im Verlauf');
        await web.send(PEOPLE[1], 'danach'); await app.sync();
        assert.ok((await app.texts()).includes('danach'), 'geht weiter (' + idx + ')');
        web.close(); evilA.close(); evilB.close();
    }
}

async function run(count, start, dirs) {
    const Chats = dirs.map(d => require(path.resolve(d, 'chat.js')).Chat), stats = { sequences: 0, sent: 0, swapped: 0, repeated: 0, lostAck: 0, lostSend: 0, dropped: 0, sessions: 0, rounds: {}, kinds: {} };
    await attacks(Chats);
    for (let i = start; i < start + count; i++) {
        try { await one(i, Chats, stats); } catch (e) { e.message = 'Folge ' + i + ': ' + e.message; throw e; }
    }
    return stats;
}
module.exports = { run };

if (require.main === module) {
    const dirs = [process.env.GCHAT_APP_BACKEND, process.env.GCHAT_OLD_BACKEND].filter(Boolean);
    if (!dirs.length) { console.error('GCHAT_APP_BACKEND fehlt'); process.exit(2); }
    const t0 = Date.now();
    run(Number(process.argv[2] || 60), Number(process.argv[3] || 1), dirs).then(s => { console.log(JSON.stringify(s), ((Date.now() - t0) / 1000).toFixed(1) + ' s'); process.exit(0); })
        .catch(e => { console.error(String(e.stack).slice(0, 2500)); process.exit(1); });
}
