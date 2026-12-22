// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B2 – Zufallsfolgen für den Protokollkern: Verlust, Umordnen, Wiederholen, Manipulation, gleichzeitiger Aufbau,
// mehrere Sitzungen, Verwerfen, Pre-Key-Wechsel. Langer Lauf:
//   GCHAT_APP_BACKEND=<VRC Nexus>/apps/vrc-nexus/backend node tools/tests/gchat_proto_fuzz.js [Anzahl=10000] [Startwert=1]
// Mit App-Quellen (Umgebungsvariable oder ../vrc_nexus neben diesem Repo) läuft jede Folge zweimal: Browser-Kern gegen App
// (bzw. Kern gegen Kern) und daneben App gegen App mit denselben Schlüsseln – jede Nachricht muss BYTEGLEICH und jedes Ergebnis
// (angenommen/abgelehnt/neu aufbauen) gleich sein. Ohne App-Quellen: nur die Regeln (Klartext, Ablehnen, Wiederzusammenfinden).
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const P = require('../../assets/js/gchat-proto.js');
const Suite = require('./gchat_proto_suite.js');

// ---------------------------------------------------------------- App-Seite (Abläufe wie chat.js seal/take mit e2ee.js + chatsess.js)
function loadApp() {
    const env = process.env.GCHAT_APP_BACKEND;
    const dir = env || path.join(__dirname, '..', '..', '..', 'vrc_nexus', 'apps', 'vrc-nexus', 'backend');
    if (!fs.existsSync(path.join(dir, 'chatsess.js'))) {
        if (env) throw new Error('GCHAT_APP_BACKEND ohne e2ee.js/chatsess.js: ' + env);
        return null;
    }
    const E = require(path.resolve(dir, 'e2ee.js')), { Sessions, canon } = require(path.resolve(dir, 'chatsess.js'));
    return { E, Sessions, canon, dir: path.resolve(dir) };
}
const PKCS8 = { x25519: '302e020100300506032b656e04220420', ed25519: '302e020100300506032b657004220420' };
const realGen = crypto.generateKeyPairSync;
/** führt fn (synchron, App-Code) mit den abgeleiteten Schlüsseln dieser Seite aus */
function withKeys(state, fn) {
    crypto.generateKeyPairSync = type => {
        const seed = crypto.createHash('sha256').update(state.label + '|' + (++state.n)).digest();
        seed[0] |= seed[0] ? 0 : 1;
        const privateKey = crypto.createPrivateKey({ key: Buffer.concat([Buffer.from(PKCS8[type], 'hex'), seed]), format: 'der', type: 'pkcs8' });
        return { privateKey, publicKey: crypto.createPublicKey(privateKey) };
    };
    try { return fn(); } finally { crypto.generateKeyPairSync = realGen; }
}
const isHello = t => t.startsWith('{"t":"hello"');
function appSide(app, label, opkCount) {
    const { E, Sessions, canon } = app, rnd = { label, n: 0 };
    const dev = withKeys(rnd, () => E.newDevice(opkCount));
    let box = new Sessions({}, {}, {}), other = null;
    const pub = () => ({ device: E.deviceId(dev.idSig.pub), ik_dh: dev.idDh.pub, ik_sig: dev.idSig.pub, spk: { id: dev.spk.id, pub: dev.spk.pub, sig: dev.spk.sig } });
    return {
        async info() { return Object.assign(pub(), { opks: dev.pendingOpks.slice() }); },
        async peer(o) { other = o; },
        async has() { return box.has('p'); },
        async initiate(bundle, prefer) {
            const st = withKeys(rnd, () => E.initiate(dev, bundle));
            box.add('p', st, { own: true, ek: st.pre.ek, prefer });
        },
        async send(text, ses2) { return JSON.stringify(E.encrypt(box.pick('p', ses2), text)); },
        async deliver(body) {
            const env = JSON.parse(body);
            let heal = false, used = null;
            try {
                const text = withKeys(rnd, () => {
                    if (env.pre) {
                        const pre = env.pre;
                        if (!canon(pre.ek) || !canon(pre.ik_dh) || E.deviceId(pre.ik_sig) !== other.device) throw new Error('alien');
                        const was = box.byEk('p', pre.ek), keys = was ? was.remote : pre;
                        if (keys.ik_sig !== other.ik_sig || keys.ik_dh !== other.ik_dh) throw new Error('alien');
                        if (was) { const r = E.decrypt(was, env); box.replace('p', was, r.st); used = r.st; return r.text; }
                        if (box.seen(pre.ek)) { heal = true; throw new Error('replay'); }
                        let a, r;
                        try { a = E.accept(dev, pre); r = E.decrypt(a.st, env); } catch (e) { heal = true; throw e; }
                        if (a.opk) delete dev.opks[a.opk];
                        box.remember(pre.ek, pre.spk);
                        used = box.add('p', r.st, { own: false, ek: pre.ek });
                        return r.text;
                    }
                    let r;
                    try { r = box.open('p', env); } catch (e) { heal = e.heal; throw e; }
                    box.replace('p', r.was, r.st);
                    used = r.st;
                    return r.text;
                });
                box.prune(dev);
                if (isHello(text)) box.prefer('p', used);   // „Gegenseite hat neu aufgebaut → ab jetzt diese Sitzung“
                return { ok: true, text, heal: false };
            } catch (e) { return { ok: false, heal: !!heal }; }
        },
        async addOpks(n) { return withKeys(rnd, () => E.addOpks(dev, n)); },
        async rotate() { withKeys(rnd, () => E.rotateSpk(dev)); box.prune(dev); return pub().spk; },
        async discard() { box = new Sessions({}, {}, box.eks); },
        async sessions() { return box.list('p').length; },
    };
}

// ---------------------------------------------------------------- Kern-Seite (in Node oder, über den Treiber, im Browser)
/** wird auch in die Browser-Seite geladen: nur P und Suite benutzen */
async function coreSide(P, Suite, label, opkCount) {
    const snap = o => JSON.stringify(o);
    const keys = label ? Suite.seededKeys(label) : P.webKeys;
    let identity;
    if (label) identity = { idDh: await keys.gen(), idSig: await keys.gen25519() };
    let dev = await P.newDevice({ keys, identity, opkCount }), peer = P.emptyPeer(), other = null;
    const pub = async () => ({ device: await P.deviceId(dev.idSig.pub), ik_dh: dev.idDh.pub, ik_sig: dev.idSig.pub, spk: { id: dev.spk.id, pub: dev.spk.pub, sig: dev.spk.sig } });
    const pin = () => ({ ik_sig: other.ik_sig, ik_dh: other.ik_dh });
    const unchanged = async fn => {
        const before = snap([dev, peer]);
        try { return await fn(); }
        finally { if (snap([dev, peer]) !== before) throw new Error('Kern hat seine Eingabe verändert'); }
    };
    return {
        async info() { return Object.assign(await pub(), { opks: dev.pendingOpks.slice() }); },
        async peer(o) { other = o; },
        async has() { return P.hasSession(peer, pin()); },
        async initiate(bundle, prefer) { peer = (await unchanged(() => P.initiate(dev, peer, bundle, { pin: pin(), device: other.device, prefer, keys }))).peer; },
        async send(text, ses2) { const r = await unchanged(() => P.send(peer, text, { pin: pin(), ses2 })); peer = r.peer; return r.body; },
        async deliver(body) {
            let r;
            try { r = await unchanged(() => P.receive(dev, peer, JSON.parse(body), { device: other.device, pin: pin(), keys })); }
            catch (e) {
                if (!e || e.name !== 'GcError' || e.retry) throw e;
                return { ok: false, heal: !!e.heal };
            }
            dev = r.dev; peer = r.peer;
            if (r.text.startsWith('{"t":"hello"')) peer = P.prefer(peer, r.session);   // wie der Aufrufer im Browser
            return { ok: true, text: r.text, heal: false };
        },
        async addOpks(n) { const r = await P.addOpks(dev, n, { keys }); dev = r.dev; return r.opks; },
        async rotate() { dev = await P.rotateSpk(dev, { keys, now: Date.now() + 1000 }); return (await pub()).spk; },
        async discard() { peer = P.emptyPeer(); },
        async sessions() { return peer.list.length; },
    };
}

// ---------------------------------------------------------------- eine Folge
function prng(seed) {
    let a = seed >>> 0;
    return () => { a = (a + 0x6d2b79f5) >>> 0; let t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
}
const flipB64 = (s, i) => { const b = Buffer.from(s, 'base64'); b[i % b.length] ^= 1; return b.toString('base64'); };
function tamper(body, r) {
    const env = JSON.parse(body), kind = Math.floor(r() * (env.pre ? 5 : 4));
    if (kind === 0) env.c = flipB64(env.c, Math.floor(r() * 4096));
    else if (kind === 1) env.h.n += 1;
    else if (kind === 2) env.h.pn += 1;
    else if (kind === 3) env.h.dh = flipB64(env.h.dh, Math.floor(r() * 31));
    else env.pre.ek = flipB64(env.pre.ek, Math.floor(r() * 31));
    return JSON.stringify(env);
}
const TEXTS = ['', 'a', 'Hallo 🦊', 'Umlaute äöü', 'x'.repeat(300), '\ud800 halb', '{"t":"msg"}'];

/** worlds: [[Seite0, Seite1], …] – alle müssen sich gleich verhalten; compare = Nachrichten auch bytegleich */
async function sequence(seed, worlds, compare, stats) {
    const r = prng(seed), pick = a => a[Math.floor(r() * a.length)], ses2 = r() < 0.7;
    const all = async (side, method, args) => {
        const out = [];
        for (let w = 0; w < worlds.length; w++) out.push(await worlds[w][side][method](...(typeof args === 'function' ? args(w) : args || [])));
        return out;
    };
    const same = (list, what) => { for (let i = 1; i < list.length; i++) assert.deepStrictEqual(list[i], list[0], 'Abweichung Kern/App: ' + what); return list[0]; };
    const server = [];
    for (const side of [0, 1]) {
        const infos = await all(side, 'info');
        if (compare) for (const i of infos.slice(1)) assert.deepStrictEqual([i.device, i.ik_dh, i.spk.pub, i.opks], [infos[0].device, infos[0].ik_dh, infos[0].spk.pub, infos[0].opks]);
        server.push(infos.map(i => ({ pub: { device: i.device, ik_dh: i.ik_dh, ik_sig: i.ik_sig }, spk: i.spk, opks: i.opks.slice() })));
    }
    for (const side of [0, 1]) await all(side, 'peer', w => [server[1 - side][w].pub]);
    const queue = [[], []], done = [[], []];   // Nachrichten AN Seite i: { bodies: je Welt, text }

    async function initiate(from, prefer) {
        const to = 1 - from, take = r() < 0.75;
        await all(from, 'initiate', w => {
            const s = server[to][w];
            return [Object.assign({}, s.pub, { spk: s.spk, opk: take && s.opks.length ? s.opks[0] : null }), prefer];
        });
        if (take) for (let w = 0; w < worlds.length; w++) server[to][w].opks.shift();
        if (server[to][0].opks.length < 2) (await all(to, 'addOpks', [4])).forEach((o, w) => server[to][w].opks.push(...o));
    }
    async function send(from, text) {
        if (!same(await all(from, 'has'), 'Sitzung vorhanden')) await initiate(from, false);
        const bodies = await all(from, 'send', [text, ses2]);
        if (compare) same(bodies, 'Nachricht');
        stats.sent++;
        const m = { bodies, text: Buffer.from(text, 'utf8').toString('utf8') };
        queue[1 - from].push(m);
        return m;
    }
    /** → Ergebnis; must = 'ok' | 'fail' | undefined */
    async function deliver(to, m, must, change) {
        const res = same(await all(to, 'deliver', w => [change ? change[w] : m.bodies[w]]), 'Empfang');
        if (res.ok) assert.strictEqual(res.text, m.text, 'Klartext');
        if (must) assert.strictEqual(res.ok, must === 'ok', must === 'ok' ? 'hätte ankommen müssen' : 'hätte scheitern müssen');
        if (res.ok) { stats.got++; done[to].push(m); } else stats.refused++;
        for (const world of worlds) assert.ok(await world[to].sessions() <= P.MAX_SESSIONS, 'höchstens 4 Sitzungen');
        return res;
    }
    const takeOut = to => queue[to].splice(r() < 0.6 ? 0 : Math.floor(r() * queue[to].length), 1)[0];
    /** neu aufbauen („hello“ mit neuem Pre-Key-Kopf); die Nachricht liegt danach wie jede andere in der Warteschlange */
    async function hello(from) {
        await initiate(from, true);
        return send(from, '{"t":"hello","v":2}');
    }

    const steps = 4 + Math.floor(r() * 22);
    for (let i = 0; i < steps; i++) {
        const x = r(), side = r() < 0.5 ? 0 : 1;
        if (x < 0.36) await send(side, pick(TEXTS) + ' #' + i);
        else if (x < 0.66) { if (queue[side].length) await deliver(side, takeOut(side)); }
        else if (x < 0.71) { if (queue[side].length) { takeOut(side); stats.lost++; } }
        else if (x < 0.79) { if (done[side].length) { await deliver(side, pick(done[side]), 'fail'); stats.replays++; } }
        else if (x < 0.87) {
            if (queue[side].length) {
                const m = pick(queue[side]), t = Math.floor(r() * 1e9);
                await deliver(side, m, 'fail', m.bodies.map(b => tamper(b, prng(t))));
                stats.tampered++;
            }
        }
        else if (x < 0.93) { await hello(side); stats.fresh++; }
        else if (x < 0.96) { await all(side, 'discard'); stats.discards++; }
        else if (x < 0.98) { (await all(side, 'rotate')).forEach((spk, w) => { server[side][w].spk = spk; }); stats.rotations++; }
        else if (queue[side].length) await deliver(side, queue[side].shift());
    }
    for (const side of [0, 1]) while (queue[side].length) await deliver(side, takeOut(side));
    // wieder zusammenfinden: wer nicht lesen kann, baut neu auf („hello“, wie die App) – danach muss es in beide Richtungen gehen
    for (let round = 0; ; round++) {
        assert.ok(round < 4, 'findet nicht wieder zusammen');
        let good = 0;
        for (const from of [0, 1]) {
            const m = await send(from, 'ping ' + round + '/' + from);
            queue[1 - from].pop();
            const res = await deliver(1 - from, m);
            if (res.ok) good++;
            else {
                assert.ok(res.heal, 'nicht lesbar, aber kein Neuaufbau gemeldet');   // sonst bliebe es im echten Betrieb für immer stumm
                const h = await hello(1 - from); queue[from].pop(); await deliver(from, h, 'ok');
            }
        }
        if (good === 2) break;
    }
}

/** count Folgen ab Startwert. opts = { app, parallel, core: (label, opks) → Seite }  → Statistik */
async function fuzz(count, start, opts) {
    const o = opts || {}, app = o.app === undefined ? loadApp() : o.app, core = o.core || ((label, n) => coreSide(P, Suite, label, n));
    const stats = { sequences: 0, sent: 0, got: 0, refused: 0, lost: 0, replays: 0, tampered: 0, fresh: 0, discards: 0, rotations: 0, differential: 0 };
    let next = start;
    const one = async seed => {
        const kind = seed % 5, label = i => 'seq' + seed + '-' + i;
        // 0/1: Kern gegen App (Seiten getauscht), 2: Kern gegen Kern, 3: Kern gegen App – alle mit App-gegen-App-Schatten;
        // 4: der Kern mit seinen eigenen Zufallsschlüsseln (nicht vergleichbar, nur die Regeln) gegen die App
        const appAt = !app || kind === 2 ? -1 : kind === 0 ? 1 : kind === 1 ? 0 : seed % 2;
        const compare = !!app && kind !== 4;
        const main = [];
        for (const i of [0, 1]) main.push(i === appAt ? appSide(app, label(i), 4) : await core(kind === 4 ? null : label(i), 4));
        const worlds = [main];
        if (compare) worlds.push([appSide(app, label(0), 4), appSide(app, label(1), 4)]);
        try { await sequence(seed, worlds, compare, stats); }
        catch (e) { e.message = 'Folge mit Startwert ' + seed + ': ' + e.message; throw e; }
        stats.sequences++;
        if (compare) stats.differential++;
    };
    const worker = async () => { while (next < start + count) await one(next++); };
    await Promise.all(Array.from({ length: o.parallel || 4 }, worker));
    return stats;
}

module.exports = { fuzz, loadApp, coreSide, appSide };

if (require.main === module) {
    const count = Number(process.argv[2]) || 10000, start = Number(process.argv[3]) || 1, t0 = Date.now(), app = loadApp();
    console.log(app ? 'mit App-Quellen: ' + app.dir : 'OHNE App-Quellen (GCHAT_APP_BACKEND setzen) – nur Kern gegen Kern');
    fuzz(count, start, { app }).then(s => console.log(JSON.stringify(s), ((Date.now() - t0) / 1000).toFixed(1) + ' s'))
        .catch(e => { console.error(e.message); process.exit(1); });
}
