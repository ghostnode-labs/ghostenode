// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B5 – Attrappen für Node: „Browser“ (IndexedDB im Speicher, Web Locks, BroadcastChannel) zum Laden der echten
// Dateien aus assets/js, und ein Schein-Briefkasten wie inc/modules/nexuschat_core.php (Browser- UND App-Seite). Nur Testdaten.
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const JS = path.join(__dirname, '..', '..', 'assets', 'js');
const FILES = ['gc-e2ecore.js', 'gchat-proto.js', 'gchat-store.js', 'gchat-trust.js', 'gc-imgstrip.js', 'gchat-media.js', 'gchat-groups.js', 'gchat-typing.js', 'gchat-core.js', 'gc-e2e-bridge.js', 'gc-roomcrypt.js', 'gc-albumcrypt.js'];
const CODE = FILES.map(f => new Function('self', 'module', fs.readFileSync(path.join(JS, f), 'utf8')));

// ---------------------------------------------------------------- IndexedDB im Speicher (nur was gchat-store.js braucht)
const cmp = (a, b) => {
    const x = Array.isArray(a), y = Array.isArray(b);
    if (x !== y) return x ? 1 : -1;
    if (!x) return a < b ? -1 : a > b ? 1 : 0;
    for (let i = 0; i < Math.min(a.length, b.length); i++) { const c = cmp(a[i], b[i]); if (c) return c; }
    return a.length - b.length;
};
class Range { constructor(l, u) { this.l = l; this.u = u; } has(k) { return cmp(k, this.l) >= 0 && cmp(k, this.u) <= 0; } static bound(l, u) { return new Range(l, u); } }
const enc = k => JSON.stringify(k);

function fakeIdb() {
    const dbs = new Map();   // Name → { stores: Map(name → Map(enc(key) → { key, value })), queue: Promise }
    const request = () => ({ onsuccess: null, onerror: null, result: undefined });
    function connection(data) {
        const db = {
            objectStoreNames: { contains: n => data.stores.has(n) },
            createObjectStore: n => { data.stores.set(n, new Map()); },
            close() { this.closed = true; },
            transaction(names, mode) {
                if (this.closed) { const e = new Error('closed'); e.name = 'InvalidStateError'; throw e; }
                const list = [].concat(names), ops = [];
                let aborted = false, work = null;
                const tx = { oncomplete: null, onabort: null, onerror: null, error: null, abort() { aborted = true; },
                    objectStore(n) {
                        const op = (fn) => { const r = request(); ops.push(() => { r.result = fn(work.get(n)); if (r.onsuccess) r.onsuccess({ target: r }); }); return r; };
                        const rows = (m, range) => [...m.values()].filter(x => range.has(x.key)).sort((a, b) => cmp(a.key, b.key));
                        return {
                            get: key => op(m => { const x = m.get(enc(key)); return x ? structuredClone(x.value) : undefined; }),
                            put: (value, key) => { const v = structuredClone(value), k = structuredClone(key); return op(m => { m.set(enc(k), { key: k, value: v }); return k; }); },
                            delete: key => op(m => { if (key instanceof Range) for (const x of rows(m, key)) m.delete(enc(x.key)); else m.delete(enc(key)); }),
                            getAll: range => op(m => rows(m, range).map(x => structuredClone(x.value))),
                            getAllKeys: range => op(m => rows(m, range).map(x => x.key)),
                        };
                    },
                };
                data.queue = data.queue.then(() => new Promise(done => setImmediate(() => {
                    work = new Map(list.map(n => [n, new Map(data.stores.get(n))]));
                    while (!aborted && ops.length) { try { ops.shift()(); } catch (e) { tx.error = e; aborted = true; } }
                    if (aborted) { if (tx.onabort) tx.onabort(); } else {
                        if (mode === 'readwrite') for (const [n, m] of work) data.stores.set(n, m);
                        if (tx.oncomplete) tx.oncomplete();
                    }
                    done();
                })));
                return tx;
            },
        };
        return db;
    }
    return {
        dbs,
        open(name) {
            const r = request();
            setImmediate(() => {
                const fresh = !dbs.has(name);
                if (fresh) dbs.set(name, { stores: new Map(), queue: Promise.resolve() });
                r.result = connection(dbs.get(name));
                if (fresh && r.onupgradeneeded) r.onupgradeneeded();
                r.onsuccess();
            });
            return r;
        },
        deleteDatabase(name) { const r = request(); setImmediate(() => { dbs.delete(name); r.onsuccess(); }); return r; },
    };
}

/** ein Browser: eigene Datenbank und Sperren; load() = eine neue Seite (Tab) darin */
function browser() {
    const indexedDB = fakeIdb(), queues = new Map(), channels = new Set();
    const locks = { request(name, fn) { const p = (queues.get(name) || Promise.resolve()).then(fn); queues.set(name, p.then(() => {}, () => {})); return p; } };
    class Channel {
        constructor() { this.onmessage = null; channels.add(this); }
        postMessage(data) { for (const c of channels) if (c !== this) setImmediate(() => { if (channels.has(c) && c.onmessage) c.onmessage({ data }); }); }
        close() { channels.delete(this); }
    }
    return {
        indexedDB,
        load() {
            const self = { indexedDB, IDBKeyRange: Range, navigator: { locks }, BroadcastChannel: Channel, crypto: crypto.webcrypto, DOMException, TextEncoder, TextDecoder, AbortSignal, FormData, Blob, fetch: (...a) => self.fetchFn(...a) };
            for (const run of CODE) run(self, undefined);
            return self;
        },
    };
}

// ---------------------------------------------------------------- Schein-Briefkasten
const copy = x => JSON.parse(JSON.stringify(x));
// Kennungen wie der Server (NW_UID in inc/modules/nexuswarn.php bzw. gid_pub_ok in nexusacct.php) – die Attrappe ist nicht großzügiger
const uidOk = u => /^(usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10})$/i.test(String(u || ''));
const gidPubOk = u => /^gn_[a-z2-7]{12}$/.test(String(u || ''));
const idOf = ik => crypto.createHash('sha256').update(Buffer.from(ik, 'base64')).digest('hex').slice(0, 16);
const err = (status, code, message) => Object.assign(new Error(message || code), { status, code, retry: status === 429 || status === 401 || status >= 500 });

function mailbox() {
    const x = { devs: {}, inbox: [], nextId: 1, gone: new Set(), calls: [], fail: null, view: null, blocked: null, pairs: {}, pairTtl: 180000, blobs: {}, eph: [], blocks: {}, panic: false };
    const blockedBy = (to, from) => (x.blocks[to] || []).includes(from);
    const devOut = ([device, d]) => Object.assign({ device, ik_dh: d.ik_dh, ik_sig: d.ik_sig, spk: d.spk, protos: d.protos, created: d.created }, d.cert ? { cert: d.cert } : {}, d.web ? { kind: 'web' } : {});
    const of = uid => Object.entries(x.devs).filter(([, d]) => d.uid === uid);
    const mine = (uid, b) => {
        const d = x.devs[b.device];
        if (!d || d.uid !== uid) throw x.gone.has(b.device) ? err(410, 'removed') : err(404, 'unreg');
        if (b.inst !== undefined && d.inst !== b.inst) throw err(409, 'anderswo');
        return d;
    };
    const handlers = {
        publish(uid, b) {
            const id = idOf(b.ik_sig);
            if (x.gone.has(id)) throw err(410, 'removed');
            const ok = crypto.verify(null, Buffer.concat([Buffer.from('spk'), Buffer.from(b.spk.pub, 'base64'), Buffer.from(b.ik_dh, 'base64')]),
                crypto.createPublicKey({ key: Buffer.concat([Buffer.from('302a300506032b6570032100', 'hex'), Buffer.from(b.ik_sig, 'base64')]), format: 'der', type: 'spki' }), Buffer.from(b.spk.sig, 'base64'));
            if (!ok) throw err(400, 'spk');
            let d = x.devs[id];
            if (d && d.uid !== uid) throw err(403, 'foreign');
            if (d && b.inst !== undefined && !b.reset && d.inst !== b.inst) throw err(409, 'anderswo');
            const same = d && d.inst === b.inst;
            const web = b.inst !== undefined;
            // wie der Server: neues Zertifikat nur von einem gerade angemeldeten Gerät desselben Kontos
            const cert = b.cert && !(d && d.cert && d.cert.sig === b.cert.sig) ? b.cert : null;
            if (cert && !of(uid).some(([k]) => k === cert.by)) throw err(400, 'cert');
            d = x.devs[id] = d || { uid, opks: [], seq: 0, sent: '', top: 0, created: Math.floor(Date.now() / 1000), web };
            Object.assign(d, { ik_dh: b.ik_dh, ik_sig: b.ik_sig, spk: b.spk, inst: b.inst, protos: b.protos || d.protos || ['nexus-v1'] });
            if (cert) d.cert = cert;
            if (b.reset && !same) { d.opks = []; d.seq = 0; d.sent = ''; d.top = 0; }
            for (const o of b.opks || []) if (b.inst === undefined ? !d.opks.some(y => y.id === o.id) : o.id > d.top) d.opks.push(o);
            d.top = d.opks.reduce((n, o) => Math.max(n, o.id), d.top);
            return { device: id, opks: d.opks.length, protos: d.protos, seq: d.seq };
        },
        devices(uid, b) { if (!uidOk(b.uid)) throw err(400, 'format'); return { devices: of(b.uid).map(devOut) }; },
        devices_many(uid, b) { if (!b.uids || !b.uids.length || b.uids.length > 50 || !b.uids.every(u => uidOk(u) || gidPubOk(u))) throw err(400, 'format'); return { items: Object.fromEntries(b.uids.map(u => [u, of(u).map(devOut)])) }; },
        state() { return { panic: x.panic }; },
        blocks(uid) { return { items: (x.blocks[uid] || []).map(u => ({ uid: u })) }; },
        block(uid, b) { const l = new Set(x.blocks[uid] || []); if (b.on) l.add(b.uid); else l.delete(b.uid); x.blocks[uid] = [...l]; return handlers.blocks(uid); },
        blob_put(uid, b) { if (x.panic) throw err(503, 'panic'); const data = Buffer.from(b.data, 'base64'); if (data.length < 32 || data.length > 7 * 1048576) throw err(400, 'size'); const id = crypto.randomBytes(16).toString('hex'); x.blobs[id] = { owner: uid, allow: new Set([...(b.allow || []).filter(uidOk), uid]), data }; return { id }; },
        blob_get(uid, b) { if (x.panic) throw err(503, 'panic'); const z = x.blobs[b.id]; if (!z || !z.allow.has(uid)) throw err(400, 'missing'); return { __blob: z.data.toString('base64') }; },
        blob_del(uid, b) { const z = x.blobs[b.id]; if (!z || z.owner !== uid) throw err(400, 'missing'); delete x.blobs[b.id]; return { ok: true }; },
        bundles(uid, b) { if (!uidOk(b.uid)) throw err(400, 'format'); return { bundles: of(b.uid).filter(([id]) => !(b.skip || []).includes(id)).map(([device, d]) => ({ device, ik_dh: d.ik_dh, ik_sig: d.ik_sig, spk: d.spk, opk: d.opks.shift() || null, protos: d.protos })) }; },
        send(uid, b) {
            const d = mine(uid, b);
            const miss = [], put = () => {
                let ok = 0;
                for (const m of b.msgs) {
                    const to = x.devs[m.dev];
                    if (!uidOk(m.to) || !to || to.uid !== m.to) { miss.push(m.dev); continue; }
                    assertBody(m.body);
                    ok++;
                    if (blockedBy(m.to, uid)) continue;
                    if (m.eph) { x.eph.push({ to: m.dev, from: uid, from_dev: b.device, body: m.body, at: Math.floor(Date.now() / 1000) }); continue; }
                    x.inbox.push({ id: x.nextId++, to: m.dev, from: uid, from_dev: b.device, body: m.body, at: Math.floor(Date.now() / 1000) });
                }
                return ok;
            };
            if (b.msgs.length > 50) throw err(400, 'many');
            if (b.msgs.every(m => m.eph)) return { ok: put() };   // nur flüchtig: ohne Zähler
            if (b.seq === undefined && b.inst === undefined) return { ok: put() };
            const sum = JSON.stringify(b.msgs), again = d.sent === sum;
            if (!(b.seq > d.seq)) {
                if (b.seq === d.seq && again) return { ok: b.msgs.length, again: true };
                throw Object.assign(err(409, 'rueckgespult'), { seq: d.seq });
            }
            d.seq = b.seq; d.sent = sum;
            return again ? { ok: b.msgs.length, again: true, miss } : { ok: put(), miss };
        },
        fetch(uid, b) {
            const d = mine(uid, b), eph = x.eph.filter(m => m.to === b.device);
            x.eph = x.eph.filter(m => m.to !== b.device);
            return { msgs: x.inbox.filter(m => m.to === b.device).slice(0, 200).map(m => ({ id: m.id, from: m.from, from_dev: m.from_dev, body: m.body, at: m.at })), opks: d.opks.length, sig_opks: 99, sig_kybers: 99, eph: eph.map(m => ({ from: m.from, from_dev: m.from_dev, body: m.body, at: m.at })) };
        },
        ack(uid, b) { mine(uid, b); x.inbox = x.inbox.filter(m => !(m.to === b.device && b.ids.includes(m.id))); return { ok: true }; },
        // Kopplung wie gcc_pair() (inc/modules/gcchat.php): App öffnet und räumt ab, Schritte 1/3/5 Browser, 2/4 App; web = über gchatapi.php
        pair_open(uid, b, web) {
            if (web) throw err(400, 'unknown');
            mine(uid, { device: b.device });
            for (const [p, r] of Object.entries(x.pairs)) if (r.uid === uid) delete x.pairs[p];
            if (x.pairs[b.pid]) throw err(409, 'used');
            x.pairs[b.pid] = { uid, dev: b.device, state: 0, msgs: {}, expires: Date.now() + x.pairTtl };
            return { ok: true };
        },
        pair_cancel(uid, b, web) { if (web) throw err(400, 'unknown'); if (x.pairs[b.pid] && x.pairs[b.pid].uid === uid) delete x.pairs[b.pid]; return { ok: true }; },
        pair_get(uid, b) { const r = pairRow(uid, b.pid); return { state: r.state, expires: Math.floor(r.expires / 1000), msgs: r.msgs }; },
        pair_put(uid, b, web) {
            const r = pairRow(uid, b.pid), app = b.step === 2 || b.step === 4;
            if (app ? web || b.device !== r.dev : !web) throw err(403, 'side');
            if (r.state !== b.step - 1) { if (r.state >= b.step && r.msgs[b.step] === b.msg) return { ok: true, state: b.step }; throw err(409, 'used'); }
            r.msgs[b.step] = b.msg; r.state = b.step;
            return { ok: true, state: b.step };
        },
        remove(uid, b) { if (!x.devs[b.device] || x.devs[b.device].uid !== uid) throw err(404, 'missing'); delete x.devs[b.device]; x.gone.add(b.device); x.inbox = x.inbox.filter(m => m.to !== b.device); return { ok: true }; },
    };
    function pairRow(uid, pid) {
        const r = x.pairs[pid];
        if (!r || r.uid !== uid) throw err(404, 'gone');
        if (r.expires <= Date.now()) { delete x.pairs[pid]; throw err(410, 'expired'); }
        return r;
    }
    function assertBody(body) { if (typeof body !== 'string' || !body || body.length > 30000) throw new Error('Body-Grenze verletzt'); }
    /**
     * Aufruf wie vom Konto uid. x.fail(uid, aktion, daten) → Fehler zum Werfen (vor der Ausführung) oder 'lost' (ausgeführt, Antwort weg);
     * x.view(uid, aktion, antwort, daten) → verfälschte Antwort (bösartiger Server)
     */
    x.api = (uid, web) => async (a, b0) => {
        const b = copy(b0 || {});
        x.calls.push({ uid, a, b });
        const f = x.fail && x.fail(uid, a, b);
        if (f && f !== 'lost') throw f;
        if (!handlers[a]) throw err(400, 'unknown', 'unbekannte Aktion ' + a);
        let out = copy(handlers[a](uid, b, web));
        if (f === 'lost') throw Object.assign(new Error('Antwort verloren'), { net: true, retry: true });
        if (x.view) out = x.view(uid, a, out, b) || out;
        return out;
    };
    x.net = uid => { const call = x.api(uid, true); return { call, bin: async (a, b) => new Uint8Array(Buffer.from((await call(a, b)).__blob, 'base64')) }; };
    return x;
}

const U = c => 'usr_' + c.repeat(8) + '-0000-4000-8000-000000000001';

/** ein Browser-Client mit echtem Speicher, Kern und Ablauf. o: { browser (vorhandener = zweiter Tab), shared, noSetup } */
async function client(box, uid, o) {
    const x = o || {}, br = x.browser || browser(), self = br.load();
    const store = await self.GChatStore.open({ uid, confirmedAt: Date.now() });
    const typed = [];
    const chat = self.GChatCore.create({ store, net: box.net(uid), now: x.now, onTyping: (who, on) => typed.push([who, on]) });
    if (!x.noSetup) await chat.setup();
    const c = {
        uid, br, self, store, chat, typed,
        id: async () => (await chat.status()).device,
        texts: async peer => (await store.history(peer)).filter(m => !m.sys && !m.me && !m.deleted).map(m => m.text),
        mine: async peer => (await store.history(peer)).filter(m => !m.sys && m.me && !m.deleted).map(m => m.text),
        errors: async () => { const out = []; for (const i of await store.list('msg')) if (i.value.sys) out.push(i.value.text); return out; },
        /** abholen und warten, bis der Eingang zugestellt ist */
        async sync() { const n = await chat.poll(); await store.deliver(); return n; },
        close() { store.close(); },
    };
    return c;
}

module.exports = { browser, mailbox, client, U, err, idOf, copy, fakeIdb };
