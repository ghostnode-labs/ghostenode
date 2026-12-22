// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B2 – Protokollkern gegen die ECHTE Klasse Chat der App (backend/chat.js samt Vertrauensliste und Speicher), über einen
// Schein-Briefkasten im Speicher. Anders als gchat_proto_fuzz.js wird hier nichts nachgebildet, und der Aufrufer im Browser hält sich an
// die Regeln für B3–B9: neu aufbauen NUR, wenn der Kern heal meldet. Aufruf (nicht Teil des automatischen Laufs ohne App-Quellen):
//   GCHAT_APP_BACKEND=<App>/backend [GCHAT_OLD_BACKEND=<App 9.9.9>/backend] node tools/tests/gchat_proto_chat.js [Anzahl=200] [Startwert=1]
// Nur Testdaten, keine Konten, kein Netz.
'use strict';
const assert = require('assert');
const crypto = require('crypto');
const path = require('path');
const P = require('../../assets/js/gchat-proto.js');

const U = c => 'usr_' + c.repeat(8) + '-0000-4000-8000-000000000001', PEOPLE = [U('a'), U('b')];
const copy = x => JSON.parse(JSON.stringify(x));
const rid = () => crypto.randomBytes(8).toString('hex');

/** Briefkasten wie nexuschat.php; full = neuer Stand (liefert spk und nexus-ses2) */
function mailbox(full) {
    const x = { devs: {}, inbox: [], id: 1, tamper: null };
    x.api = uid => async (a, b0 = {}) => {
        const b = copy(b0), of = u => Object.entries(x.devs).filter(([, d]) => d.uid === u);
        if (a === 'publish') {
            assert.ok(await P.verifySpk(b), 'Pre-Key gültig');
            const id = await P.deviceId(b.ik_sig), d = x.devs[id] = x.devs[id] || { uid, opks: [] };
            Object.assign(d, { ik_dh: b.ik_dh, ik_sig: b.ik_sig, spk: b.spk, protos: b.protos || ['nexus-v1'] });
            if (b.reset) d.opks = [];
            for (const o of b.opks) if (!d.opks.some(y => y.id === o.id)) d.opks.push(o);
            return { device: id, opks: d.opks.length, protos: ['nexus-v1'] };
        }
        if (a === 'devices') return { devices: of(b.uid).map(([id, d]) => Object.assign({ device: id, ik_dh: d.ik_dh, ik_sig: d.ik_sig, created: 1, protos: full ? d.protos : ['nexus-v1'] }, full ? { spk: d.spk } : {})) };
        if (a === 'bundles') return { bundles: of(b.uid).filter(([id]) => !(b.skip || []).includes(id)).map(([id, d]) => ({ device: id, ik_dh: d.ik_dh, ik_sig: d.ik_sig, spk: d.spk, opk: d.opks.shift() || null })) };
        if (a === 'send') { for (const m of b.msgs) { assert.ok(m.body.length <= 30000); x.inbox.push({ id: x.id++, to: m.dev, from: uid, from_dev: b.device, body: m.body, at: Math.floor(Date.now() / 1000) }); } return { ok: true }; }
        if (a === 'fetch') return { msgs: copy(x.inbox.filter(m => m.to === b.device)), opks: x.devs[b.device].opks.length };
        if (a === 'ack') { x.inbox = x.inbox.filter(m => !(m.to === b.device && b.ids.includes(m.id))); return { ok: true }; }
        return { items: [] };
    };
    return x;
}

/** echte App (neu oder alt) */
function appClient(Chat, x, uid) {
    const mem = {}, app = { db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: 't', account: { vrc_id: uid } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } };
    const c = new Chat(app, { encrypt: s => s, decrypt: s => s });
    c.call = x.api(uid); c.noSignal = true;
    if (c.sig && c.sig.available) c.sig.available = () => false;
    if (c.sig) c.sig.device = async () => null;
    return {
        kind: c.trust ? 'neu' : 'alt',
        id: async () => (await c.device()).id,
        send: (to, text) => c.send(to, text),
        async sync() { c.helloAt = 0; c.ownAt = Date.now(); if (c.trust) c.put(c.key('chat_heal'), {}); await c.poll(); },
        async trustOwn() { if (!c.trust) return; await c.ownDevices(); for (const d of Object.values(x.devs).length ? Object.entries(x.devs) : []) if (d[1].uid === uid && d[0] !== (await c.device()).id) c.decide(uid, d[0], true); },
        texts: () => Object.values(c.convs()).flat().filter(m => !m.sys && !m.me).map(m => m.text),
        mine: () => Object.values(c.convs()).flat().filter(m => !m.sys && m.me).map(m => m.text),
        errors: () => Object.values(c.convs()).flat().filter(m => m.sys).map(m => m.text),
        async drop() { for (const k of ['chat_sess', 'chat_sess_x']) c.put(c.key(k), {}); const q = Object.keys(x.devs).filter(d => x.devs[d].uid !== uid); if (c.trust) c.put(c.key('chat_hello'), [{ u: PEOPLE.find(u => u !== uid) }]); return q; },
    };
}

/** kleinster richtiger Aufrufer des Kerns (Speicher = Objekt; jede Zuweisung an „s“ steht für eine Transaktion) */
function coreClient(x, uid) {
    const call = x.api(uid);
    let s = null;
    const heals = new Set(), out = { got: [], mine: [], errors: [] };
    const ready = async () => {
        if (!s) {
            const dev = await P.newDevice({ opkCount: 20 });
            s = { dev, id: await P.deviceId(dev.idSig.pub), peers: {}, pins: {}, seen: new Set() };
            await publish();
        }
        return s;
    };
    const publish = async () => { const body = P.bundle(s.dev); await call('publish', Object.assign({ protos: ['nexus-v1', 'nexus-ses2'] }, body)); s = Object.assign({}, s, { dev: P.published(s.dev, body) }); };
    /** Geräteliste prüfen und pinnen (Prüfung wie chattrust.js assess, hier ist jedes gültige Gerät bestätigt) */
    const learn = async who => {
        const l = (await call('devices', { uid: who })).devices.filter(d => d.device !== s.id);
        for (const d of l) {
            assert.strictEqual(await P.deviceId(d.ik_sig), d.device);
            let b = d.spk ? d : null;
            const p = s.pins[d.device] = s.pins[d.device] || { ik_sig: d.ik_sig, ik_dh: '' };
            if (!p.ik_dh && !b) b = (await call('bundles', { uid: who, skip: l.map(y => y.device).filter(y => y !== d.device) })).bundles.find(y => y.device === d.device);
            if (!p.ik_dh && b && await P.verifySpk(b)) p.ik_dh = b.ik_dh;
            p.ses2 = (d.protos || []).includes('nexus-ses2');
        }
        return l.map(d => d.device);
    };
    async function toDevice(who, device, text, fresh) {
        const pin = s.pins[device];
        let peer = s.peers[device] || P.emptyPeer();
        if (fresh || !P.hasSession(peer, pin, pin.ses2)) {
            const all = Object.keys(x.devs).filter(d => x.devs[d].uid === who && d !== device);
            const b = (await call('bundles', { uid: who, skip: all })).bundles.find(y => y.device === device);
            peer = (await P.initiate(s.dev, peer, b, { pin, device, prefer: !!fresh })).peer;
        }
        const r = await P.send(peer, text, { pin, ses2: pin.ses2 });
        s.peers = Object.assign({}, s.peers, { [device]: r.peer });   // erst speichern …
        return { dev: device, body: r.body };                          // … dann senden
    }
    const hello = async (who, device) => { await call('send', { device: s.id, msgs: [await toDevice(who, device, JSON.stringify({ t: 'hello', v: 2, id: rid(), at: Date.now(), conv: who }), true)] }); };
    return {
        kind: 'kern', out,
        id: async () => (await ready()).id,
        async send(to, text) {
            await ready();
            const msgs = [], body = { t: 'msg', id: rid(), text, at: Date.now(), conv: to };
            for (const d of await learn(to)) msgs.push(await toDevice(to, d, JSON.stringify(body)));
            for (const d of await learn(uid)) msgs.push(await toDevice(uid, d, JSON.stringify(Object.assign({ sync: 1 }, body))));
            out.mine.push(text);
            await call('send', { device: s.id, msgs });
        },
        /** ack = false: Bestätigung geht verloren, alles kommt noch einmal */
        async sync(ack) {
            await ready();
            const f = await call('fetch', { device: s.id }), ids = [];
            for (const m of f.msgs) {
                const mark = crypto.createHash('sha256').update(m.from_dev + m.body).digest('hex');
                ids.push(m.id);
                if (s.seen.has(mark)) continue;
                try {
                    if (!s.pins[m.from_dev] || !s.pins[m.from_dev].ik_dh) await learn(m.from);
                    const r = await P.receive(s.dev, s.peers[m.from_dev], JSON.parse(m.body), { device: m.from_dev, pin: s.pins[m.from_dev] });
                    const p = JSON.parse(r.text), peer = p.t === 'hello' ? P.prefer(r.peer, r.session) : r.peer;
                    s = Object.assign({}, s, { dev: r.dev, peers: Object.assign({}, s.peers, { [m.from_dev]: peer }), seen: new Set(s.seen).add(mark) });
                    if (p.t === 'msg') (m.from === uid ? out.mine : out.got).push(p.text);
                } catch (e) {
                    assert.ok(e.name === 'GcError' && !e.retry, String(e && e.stack));
                    s.seen.add(mark);
                    out.errors.push(e.code + (e.heal ? '+heal' : ''));
                    if (e.heal) heals.add(m.from + ' ' + m.from_dev);
                }
            }
            if (ack !== false) await call('ack', { device: s.id, ids });
            if (f.opks < 8) { s = Object.assign({}, s, { dev: (await P.addOpks(s.dev, 10)).dev }); await publish(); }
            for (const h of heals) await hello(...h.split(' '));
            heals.clear();
        },
        async rotate() { await ready(); s = Object.assign({}, s, { dev: await P.rotateSpk(s.dev) }); await publish(); },
        async drop() { await ready(); const known = Object.keys(s.peers); s = Object.assign({}, s, { peers: {} }); for (const d of known) await hello(x.devs[d].uid, d); },
        async trustOwn() { await ready(); await learn(uid); },
        texts: () => out.got, mine: () => out.mine, errors: () => out.errors,
    };
}

function prng(seed) { let a = seed >>> 0; return () => { a = (a + 0x6d2b79f5) >>> 0; let t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }; }

/** ohne Störung muss jede Nachricht genau einmal ankommen; mit Störung (Verlust, Fälschung, Verwerfen) muss es danach von selbst wieder gehen */
async function one(seed, Chats, stats) {
    const r = prng(seed), rough = seed % 2 === 1, full = r() < 0.75, x = mailbox(full), clients = [];
    const kinds = ['kern'].concat(Chats.map((_, i) => i));
    const make = (kind, uid) => { const c = kind === 'kern' ? coreClient(x, uid) : appClient(Chats[kind], x, uid); c.uid = uid; clients.push(c); return c; };
    make('kern', PEOPLE[0]);
    make(kinds[Math.floor(r() * kinds.length)], PEOPLE[1]);
    if (r() < 0.35) make(kinds[Math.floor(r() * kinds.length)], PEOPLE[Math.floor(r() * 2)]);
    for (const c of clients) c.dev = await c.id();
    for (const c of clients) await c.trustOwn();
    // zwei alte Apps auf beiden Seiten verlieren beim gleichzeitigen Beginn auch ohne uns Nachrichten → dann zählt nur das Wiederfinden
    const oldPair = clients.filter(c => c.kind === 'alt').length > 1;
    const sent = [];
    const say = async c => { const text = 'S' + seed + '-' + sent.length + (r() < 0.3 ? ' 🦊ä' : ''); sent.push({ c, text }); await c.send(PEOPLE.find(u => u !== c.uid), text); stats.sent++; };
    const pickC = () => clients[Math.floor(r() * clients.length)];
    for (let i = 0; i < 24; i++) {
        const c = pickC(), v = r();
        if (v < 0.5) await say(c);
        else if (v < 0.85) await c.sync(c.kind === 'kern' ? r() < 0.8 : undefined);
        else if (v < 0.9) { if (c.rotate) await c.rotate(); }
        else if (rough && x.inbox.length) {
            const i2 = Math.floor(r() * x.inbox.length), m = x.inbox[i2];
            if (v < 0.94) x.inbox.splice(i2, 1);
            else if (v < 0.97) {
                // App 9.9.9 löscht den Einmal-Schlüssel schon vor dem Entschlüsseln und baut nie selbst neu auf: eine Fälschung macht sie dauerhaft
                // blind, bis sie schreibt – an uns liegt das nicht, deshalb nur Verlust, keine Fälschung an alte Apps
                if (clients.find(y => y.dev === m.to).kind === 'alt') continue;
                const e = JSON.parse(m.body), b = Buffer.from(e.c, 'base64'); b[0] ^= 1; e.c = b.toString('base64'); m.body = JSON.stringify(e);
            }
            else if (c.kind !== 'alt') { await c.drop(); stats.drops++; }
            stats.trouble++;
        }
    }
    const settle = async () => { for (let k = 0; k < 4; k++) for (const c of clients) await c.sync(); };
    await settle();
    if (!rough && !oldPair) {
        for (const c of clients) {
            if (c.kind === 'alt' && clients.length > 2) continue;
            assert.deepStrictEqual(c.errors(), [], c.kind + ': keine Fehler');
            assert.deepStrictEqual(c.texts().slice().sort(), sent.filter(m => m.c.uid !== c.uid).map(m => m.text).sort(), c.kind + ': jede Nachricht genau einmal');
            assert.deepStrictEqual(c.mine().slice().sort(), sent.filter(m => m.c.uid === c.uid).map(m => m.text).sort(), c.kind + ': eigene Geräte abgeglichen');
        }
    }
    // Probe: danach geht es in jede Richtung; alte Apps bauen nie selbst neu auf → sie schreiben und lesen, wir heilen
    for (let round = 0; ; round++) {
        const from = sent.length;
        for (const c of clients) await say(c);
        await settle();
        const missing = [];
        for (const c of clients) for (const m of sent.slice(from)) {
            if (m.c === c) continue;
            const have = m.c.uid === c.uid ? c.mine() : c.texts();
            if (!have.includes(m.text)) missing.push(m.c.kind + '→' + c.kind);
        }
        if (!missing.length || (oldPair && missing.every(y => y === 'alt→alt'))) { stats.rounds[round] = (stats.rounds[round] || 0) + 1; break; }
        assert.ok(round < 3, 'findet nicht wieder zusammen: ' + missing.join(', '));
    }
    stats.sequences++;
    for (const c of clients) stats.kinds[c.kind] = (stats.kinds[c.kind] || 0) + 1;
}

async function run(count, start, dirs) {
    const Chats = dirs.map(d => require(path.resolve(d, 'chat.js')).Chat), stats = { sequences: 0, sent: 0, trouble: 0, drops: 0, rounds: {}, kinds: {} };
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
    run(Number(process.argv[2]) || 200, Number(process.argv[3]) || 1, dirs).then(s => { console.log(JSON.stringify(s), ((Date.now() - t0) / 1000).toFixed(1) + ' s'); process.exit(0); })
        .catch(e => { console.error(e.stack.slice(0, 1500)); process.exit(1); });
}
