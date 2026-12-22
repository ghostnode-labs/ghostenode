/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B5 – Ablauf des verschlüsselten Privat-Chats im Browser, ohne Oberfläche: Gerät einrichten, Geräte prüfen, senden,
 * abholen, bestätigen, Sitzungen neu aufbauen, Schlüssel nachfüllen; dazu die Anbindung (GnE2E) für die verschlüsselten Räume und Alben.
 * Eigene Umsetzung; Verhalten und Nachrichtenformat wie VRC Nexus apps/vrc-nexus/backend/chat.js (eigener Code GhostNode).
 * Vorher laden: gc-e2ecore.js, gchat-proto.js, gchat-store.js, gchat-trust.js.
 *
 * ---------------------------------------------------------------- Schnittstelle
 *   GChatCore.httpNet(url, () => csrf) → net = { call(aktion, daten, { signal }?) → JSON, bin(aktion, daten) → Uint8Array }
 *       Fehler tragen status, code (vom Server) und retry. Für Tests eigene net-Objekte einsetzen (nur call ist nötig).
 *   GChatCore.create({ store, net, now?, onChange? }) → chat          store = offene GChatStore-Instanz (ein Konto)
 *       Fehler: GcError mit code; 'NODEV' | 'TRUST' | 'setup' | 'removed' | 'locked' | 'long' | 'args' sowie die Server-Codes. retry = später noch einmal.
 *   chat.status() → { setup, gone: ''|'removed'|'anderswo', device }
 *   chat.setup({ shared?, fresh? })   Gerät anlegen (falls keines da) und anmelden. fresh: nach „entfernt“ neu beginnen (nur auf Wunsch der
 *       Person – leert den Speicher des Kontos).
 *   chat.restore({ identity, pins?, kv?, shared? })   B6: aus der Sicherung (identity wie bei GChatProto.newDevice)
 *   chat.poll() → Zahl neuer Nachrichten (abholen, bestätigen, zustellen, pflegen, Ausgang senden). Sichtbar alle 5 s, verborgen 30 s.
 *   chat.flush()                       nur den Ausgang senden
 *   chat.send(person, { text, reply?, img?, voice?, hr? }) → Nachricht   chat.react(person, ref, emoji, on) · chat.edit(person, ref, text)
 *   chat.remove(person, ref) · chat.sendRead(person) · chat.history(person) · chat.unread() · chat.markRead(person) · chat.pending()
 *   chat.learn(person) · chat.ownDevices() · chat.notices(person) · chat.dismiss(person) · chat.decide(person, geraet, on)
 *   chat.safety(person) → { number, wait, shown, verified, changed, why, devices } · chat.verify(person, on, shown)
 *   chat.removeDevice(geraet)          eigenes Gerät (oder dieses) beim Server entfernen und den Kontakten melden („devrev“)
 *   chat.certify({ ik_sig, ik_dh }) → { by, sig, at }   dieses Gerät bestätigt ein anderes eigenes (B8, „Schlüssel erneuern“)
 *   chat.setCert(cert)                 eigenes Zertifikat (von einem bestätigten Gerät), geht mit dem nächsten publish zum Server
 *   chat.e2e                           → GcE2EBridge.create(chat.e2e, net)
 *
 * Verlauf (Ablage „msg“): { id, me, text, at, reply?, img?, voice?, hr?, reacts?: { emoji: ['me'|'them'] }, edited?, deleted?, read? } bzw.
 *   Hinweiszeile { id, sys: true, text, at, n? }. Unterhaltung = Kennung der Gegenseite; 'system' = Fehler zu eigenen Geräten.
 *
 * Sperren: Handler der Module (store.deliver) laufen nie unter einer Sperre dieses Ablaufs; e2e-Aufrufe warten auf keine, die dabei gehalten wird.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node
        ? factory(root, require('./gc-e2ecore.js'), require('./gchat-proto.js'), require('./gchat-store.js'), require('./gchat-trust.js'))
        : factory(root, root.GcE2ECore, root.GChatProto, root.GChatStore, root.GChatTrust);
    if (node) module.exports = api; else root.GChatCore = api;
}(typeof self !== 'undefined' ? self : this, function (root, C, P, S, T) {
    'use strict';

    const PROTOS = ['nexus-v1', 'nexus-ses2'], EMOJI = ['❤️', '😂', '👍', '😮', '😢', '🔥', '🦊', '🐾'];
    const TEXT_MAX = 4000, PAYLOAD_MAX = 20000, RETRY_MS = 86400000, HEAL_MS = 6 * 3600000, OWN_CHECK_MS = 10 * 60000, ACK_STEP = 25, STEP = 5;
    const PERSON = /^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/, DEV = /^[0-9a-f]{16}$/, MSG_ID = /^[0-9A-Za-z_-]{1,40}$/;
    /** Fehler des Speichers: nie ist die Nachricht schuld, und weitermachen hat keinen Sinn */
    const STORE_ERR = ['locked', 'quota', 'storage', 'conflict', 'damaged'];
    /** Antworten des Servers, nach denen dieser Stand nicht weitersenden darf */
    const HALT = ['rueckgespult', 'removed', 'anderswo', 'unreg'];
    const TEXT = {
        setup: 'Verschlüsselung ist nicht eingerichtet.',
        removed: 'Dieses Gerät wurde entfernt. Richte den Chat neu ein.',
        anderswo: 'Dieses Gerät wird inzwischen an anderer Stelle benutzt. Richte den Chat neu ein.',
        NODEV: 'Diese Person hat den Chat noch nicht eingerichtet.',
        new: 'Nicht gesendet: Diese Person nutzt ein neues Gerät, das du noch nicht angenommen hast.',
        bad: 'Nicht gesendet: Die Geräte-Schlüssel passen nicht zusammen. Zur Sicherheit wurde nichts verschickt.',
        no: 'Nicht gesendet: Du hast alle Geräte dieser Person abgelehnt.',
        nokey: 'Nicht gesendet: Für diese Person gibt es gerade keine prüfbaren Geräte-Schlüssel. Bitte später noch einmal versuchen.',
        long: 'Die Nachricht ist zu lang.',
        args: 'Ungültige Angabe.',
        empty: 'Leere Nachricht.',
    };
    function fail(code, text) { const e = new C.GcError(text || TEXT[code] || TEXT.args, code); e.retry = false; return e; }
    const obj = o => !!o && typeof o === 'object' && !Array.isArray(o);
    const str = v => (typeof v === 'string' ? v : '');
    const int = v => (Number.isSafeInteger(v) && v > 0 ? v : 0);
    const rid = () => C.hex(C.random(8));
    const low = v => str(v).toLowerCase();

    // ---------------------------------------------------------------- Netz
    function httpNet(url, csrf) {
        async function post(action, data, opts) {
            const headers = { 'X-CSRF-Token': String(csrf()) };
            let body;
            if (data && data.ct instanceof Uint8Array) {
                body = new root.FormData();
                for (const [k, v] of Object.entries(data)) if (k === 'ct') body.append('ct', new root.Blob([v]), 'ct'); else body.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
            } else { headers['Content-Type'] = 'application/json'; body = JSON.stringify(data || {}); }
            let r;
            try {
                r = await root.fetch(url + '?a=' + encodeURIComponent(action), { method: 'POST', headers, body, credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: (opts && opts.signal) || (root.AbortSignal && root.AbortSignal.timeout ? root.AbortSignal.timeout(30000) : undefined) });
            } catch (e) { const x = new Error('Keine Verbindung zur Webseite.'); x.net = x.retry = true; throw x; }
            if (r.ok && /octet-stream/.test(r.headers.get('content-type') || '')) return new Uint8Array(await r.arrayBuffer());
            let d = null;
            try { d = await r.json(); } catch (e) { /* kein JSON */ }
            if (!r.ok || !obj(d) || d.error) {
                const x = new Error((d && str(d.error)) || 'Fehler ' + r.status + '.');
                x.status = r.status;
                x.code = (d && str(d.code)) || (r.status === 401 ? 'locked' : '');
                x.retry = !!(d && d.retry) || r.status === 401 || r.status === 429 || r.status >= 500 || (r.ok && !obj(d));
                throw x;
            }
            return d;
        }
        return { call: post, bin: (action, data) => post(action, data) };
    }

    function create(opts) {
        const o = opts || {}, store = o.store, net = o.net, now = o.now || (() => Date.now());
        if (!store || !net || typeof net.call !== 'function') throw fail('args');
        const me = store.uid, late = new Map();
        let polling = null, ownAt = 0;
        const changed = what => { if (o.onChange) { try { o.onChange(what); } catch (e) { /* Anzeige */ } } };
        const coreLock = fn => root.navigator.locks.request('gchat-core:' + me, () => Promise.resolve().then(fn).then(v => ({ v }), e => ({ e }))).then(r => { if ('e' in r) throw r.e; return r.v; });
        const person = p => { const u = low(p); if (!PERSON.test(u)) throw fail('args'); return u; };
        const peerKey = (who, device) => who + '|' + device;

        // ------------------------------------------------------------ eigenes Gerät
        const record = () => store.get('dev', 'self');
        async function need() {
            const rec = await record();
            if (rec) return rec;
            const gone = await store.get('meta', 'gone');
            throw fail(gone ? 'removed' : 'setup', gone ? TEXT[gone.why] : TEXT.setup);
        }
        const selfOf = rec => ({ id: rec.id, ik_sig: rec.core.idSig.pub });
        async function status() {
            const rec = await record(), gone = rec ? null : await store.get('meta', 'gone');
            return { setup: !!rec, gone: gone ? gone.why : '', device: rec ? rec.id : '' };
        }
        /** Entfernt oder anderswo benutzt: Schlüssel, Sitzungen und Wartendes weg, Verlauf bleibt. Nie von selbst neu anmelden */
        async function retire(why) {
            await store.tx(async t => {
                if (!(await t.has('dev', 'self'))) return;
                const gone = await t.dropSessions();
                for (const x of await t.list('outbox')) t.del('outbox', x.id);
                for (const x of await t.hellos()) t.del('hello', peerKey(x.person, x.device));
                for (const id of gone.peers) t.del('hello', id);
                for (const x of await t.list('redo')) t.del('redo', x.id);
                t.del('dev', 'self');
                t.put('meta', 'gone', { why, at: now() });
                t.bumpTrust();
            });
            changed('gone');
        }
        /** hat inzwischen ein anderer Tab neu aufgebaut? Dann meint „anderswo“ nur die alte Instanz-Kennung */
        async function outdated(data) { return !!(data && data.inst) && data.inst !== (await store.instance()); }
        /** ein Aufruf beim Server; „entfernt“/„anderswo“ gilt sofort, „unreg“ meldet beim nächsten Mal neu an */
        async function call(action, data, o2) {
            try { return await net.call(action, data, o2); }
            catch (e) {
                // abgelaufene Anmeldung, CSRF, VRChat getrennt …: nie ist die Nachricht schuld
                if (e && e.status === 403) e.retry = true;
                if (e && e.code === 'anderswo' && (await outdated(data))) { e.code = 'busy'; e.retry = true; }
                else if (e && (e.code === 'removed' || e.code === 'anderswo')) await retire(e.code);
                else if (e && e.code === 'unreg') await store.tx(async t => { const r = await t.get('dev', 'self'); if (r) t.put('dev', 'self', Object.assign(r, { dirty: true })); });
                throw e;
            }
        }
        const own = async rec => ({ device: rec.id, inst: await store.instance() });

        async function publish() {
            const rec = await need(), body = Object.assign(P.bundle(rec.core), { protos: PROTOS, inst: await store.instance() });
            if (rec.reset) body.reset = 1;
            if (rec.shared) body.shared = 1;
            if (rec.cert) body.cert = rec.cert;
            const res = await call('publish', body);
            await store.tx(async t => {
                const r = await t.get('dev', 'self');
                if (!r || r.id !== rec.id) return;
                r.core = P.published(r.core, body);
                r.published = now();
                // inzwischen (anderer Tab) gewechselt oder nachgefüllt → noch einmal
                r.dirty = r.core.spk.id !== body.spk.id || r.core.pendingOpks.length > 0;
                if (body.reset && (await t.get('meta', 'instance')).id === body.inst) delete r.reset;
                t.put('dev', 'self', r);
            });
            return res;
        }
        /** SPK-Wechsel, Einmal-Schlüssel nachfüllen (left = Vorrat beim Server laut „fetch“), bei Bedarf anmelden */
        async function maintain(left) {
            let rec = await need();
            if (P.needsRotation(rec.core, now()) || (left !== undefined && left < P.OPK_LOW && !rec.core.pendingOpks.length)) {
                await store.tx(async t => {
                    const r = await t.get('dev', 'self');
                    if (!r) return;
                    if (P.needsRotation(r.core, now())) { r.core = await P.rotateSpk(r.core, { keys: store.keys, now: now() }); r.dirty = true; }
                    if (left !== undefined && left < P.OPK_LOW && !r.core.pendingOpks.length) { r.core = (await P.addOpks(r.core, P.OPK_REFILL, { keys: store.keys })).dev; r.dirty = true; }
                    t.put('dev', 'self', r);
                });
                rec = await need();
            }
            if (!rec.published || rec.dirty) await publish();
        }
        async function newRecord(extra, identity) {
            const core = await P.newDevice({ keys: store.keys, identity, randomIds: true, now: now() });
            return Object.assign({ v: 1, core, id: await P.deviceId(core.idSig.pub), published: 0, dirty: true }, extra);
        }
        async function setup(o2) {
            const x = o2 || {};
            await coreLock(async () => {
                if (await store.isSetUp()) return;
                if (!x.fresh && (await store.get('meta', 'gone'))) throw fail('removed');
                await store.setup({ dev: await newRecord(x.shared ? { shared: true } : {}) });
            });
            await maintain();
            await ownDevices().catch(e => { if (!e.retry) throw e; });
            changed('setup');
            return status();
        }
        /** B6: Identität aus der Sicherung, alles Fortlaufende neu; an jedes bestätigte Gerät geht danach ein „hello“ */
        async function restore(o2) {
            const x = o2 || {};
            if (!x.identity) throw fail('args');
            await coreLock(async () => {
                const rec = await newRecord(Object.assign({ reset: true, restoredAt: now() }, x.shared ? { shared: true } : {}), x.identity);
                const hello = [];
                for (const [who, pin] of Object.entries(x.pins || {})) for (const [device, p] of Object.entries((pin && pin.dev) || {})) if (p.st === 'ok' && p.ik_dh && device !== rec.id) hello.push({ person: who, device });
                await store.setup({ dev: rec, pins: x.pins, kv: x.kv, hello });
            });
            await maintain();
            await work();
            changed('setup');
            return status();
        }

        // ------------------------------------------------------------ Geräte der anderen
        async function fetchDevices(who) {
            const r = await call('devices', { uid: who });
            return Array.isArray(r.devices) ? r.devices : [];
        }
        /** Zurückgehaltenes jetzt Bestätigter anwenden (in derselben Änderung wie die Entscheidung) */
        const releaseIn = (t, rec) => T.release(t, now(), (t2, x, e) => handle(t2, rec, { from: x.person, device: x.device, at: e.from_at, mid: e.mid }, e.p));
        /** Listen holen und prüfen → { person: { list, ok } } */
        async function look(people) {
            const rec = await need(), lists = await Promise.all(people.map(fetchDevices)), out = {};
            await store.tx(async t => {
                for (let i = 0; i < people.length; i++) out[people[i]] = { list: lists[i], ok: await T.assess(t, { me, self: selfOf(rec), person: people[i], list: lists[i], now: now() }) };
                await releaseIn(t, rec);
            });
            kickInbox();
            return out;
        }
        const kickInbox = () => { store.deliver().catch(() => { /* bleibt im Eingang */ }); };
        async function learn(p) { await look([person(p)]); changed('devices'); }
        async function ownDevices() {
            const r = await look([me]);
            ownAt = now();
            return r[me].list;
        }

        // ------------------------------------------------------------ Senden
        /** Pakete für Geräte ohne Sitzung (fresh: für alle) holen und prüfen → Map Person|Gerät → Paket */
        async function bundlesFor(seen, targets, fresh) {
            const out = new Map(), want = {};
            for (const x of targets) {
                const peer = await store.get('peer', peerKey(x.person, x.device));
                if (fresh || !peer || !P.hasSession(peer, x, x.ses2)) (want[x.person] = want[x.person] || []).push(x);
            }
            for (const [who, list] of Object.entries(want)) {
                const ids = list.map(x => x.device), r = await call('bundles', { uid: who, skip: seen[who].list.map(d => d && d.device).filter(d => !ids.includes(d)) });
                for (const x of list) {
                    const b = (r.bundles || []).find(y => y && y.device === x.device);
                    if (b) out.set(peerKey(who, x.device), b);
                }
            }
            return out;
        }
        /** innerhalb von store.tx: für EIN Gerät verschlüsseln und in den Ausgang legen → ging es? */
        async function seal(t, rec, target, payload, bundle, fresh) {
            const who = target.person, key = peerKey(who, target.device), p = T.pinOf(await t.get('pin', who), target.device);
            if (!p || p.st !== 'ok') return false;   // inzwischen anders entschieden
            const pin = { ik_sig: p.ik_sig, ik_dh: p.ik_dh };
            let peer = (await t.get('peer', key)) || P.emptyPeer();
            if (fresh || !P.hasSession(peer, pin, target.ses2)) {
                if (!bundle) { await T.mark(t, who, target.device, 'nokey'); return false; }
                try { peer = (await P.initiate(rec.core, peer, bundle, { pin, device: target.device, prefer: !!fresh, keys: store.keys })).peer; }
                catch (e) { if (e.retry || STORE_ERR.includes(e.code)) throw e; await T.mark(t, who, target.device, 'bad'); return false; }
            }
            const data = who === me ? Object.assign({}, payload, { sync: 1 }) : payload;
            const r = await P.send(peer, JSON.stringify(data), { pin, ses2: target.ses2 });
            t.put('peer', key, r.peer);
            await t.outbox({ to: who, device: target.device, body: r.body, payload: data });
            return true;
        }
        function trustError(info) {
            const why = Object.values((info && info.warn) || {});
            return fail('TRUST', TEXT[['new', 'bad', 'no'].find(x => why.includes(x)) || 'nokey']);
        }
        /**
         * Nutzlast an alle bestätigten Geräte der Person und die eigenen anderen. local(t) = in derselben Änderung in den Verlauf.
         * → Geräte der Person, an die gesendet wird (liegt dann fest im Ausgang)
         */
        async function dispatch(who, payload, local) {
            const rec = await need(), people = who === me ? [me] : [who, me], seen = await look(people);
            const listed = seen[who].list.filter(d => d && d.device !== rec.id);
            if (!listed.length) throw fail('NODEV');
            const targets = [];
            for (const p of people) for (const d of seen[p].ok) if (d.device !== rec.id) targets.push(Object.assign({ person: p }, d));
            if (!targets.some(x => x.person === who)) throw trustError(await store.get('info', who));
            const bundles = await bundlesFor(seen, targets, false), sent = [];
            const failed = await store.tx(async t => {
                const r = await t.get('dev', 'self');
                for (const x of targets) {
                    if (x.person !== who && !sent.length) break;   // nichts für die Gegenseite → auch keine Kopien
                    if (await seal(t, r, x, payload, bundles.get(peerKey(x.person, x.device)), false) && x.person === who) sent.push(x.device);
                }
                if (!sent.length) return true;
                if (local) await local(t);
                return false;
            });
            if (failed) throw trustError(await store.get('info', who));
            return sent;
        }
        /** Ausgang senden, streng der Reihe nach. Ohne Antwort bleibt alles stehen und dieselbe Anfrage geht mit derselben Nummer noch einmal
         *  (der Server stellt dann nichts doppelt zu); jede andere Anfrage bekommt eine neue */
        async function flushOnce() {
            let halt = '', used = '';
            const first = await record();
            if (first && first.reset) await publish();   // neue Instanz-Kennung erst anmelden, sonst hielte der Server sie für eine fremde
            const r = await store.flush(async (e, signal) => {
                if (halt) throw Object.assign(new Error('angehalten'), { code: 'locked', retry: true });
                const rec = await record();
                if (!rec || rec.reset) throw Object.assign(new Error(TEXT.setup), { code: 'locked', retry: true });
                const p = T.pinOf(await store.get('pin', e.to), e.device);
                if (!p || p.st !== 'ok') return;   // inzwischen abgelehnt oder unentschieden: nie senden
                const seq = await store.tx(async t => {
                    const last = await t.get('meta', 'lastsend');
                    if (last && last.id === e.id) return last.seq;
                    const n = await t.nextSeq();
                    t.put('meta', 'lastsend', { id: e.id, seq: n });
                    return n;
                });
                const args = await own(rec);
                try { await net.call('send', Object.assign({ seq, msgs: [{ to: e.to, dev: e.device, body: e.body }] }, args), { signal }); }
                catch (x) {
                    if (x && HALT.includes(x.code)) {
                        halt = x.code === 'anderswo' && (await outdated(args)) ? '' : x.code;
                        used = args.inst;
                        throw Object.assign(new Error(x.message), { code: 'locked', retry: true });
                    }
                    if (x && x.status === 403) x.retry = true;
                    // Ausgang ungewiss: erst DIESE Anfrage noch einmal (gleiche Nummer, gleicher Chiffretext), vorher nichts anderes
                    if (x && (x.retry || x.net || x.name === 'AbortError')) { halt = 'later'; throw Object.assign(new Error(x.message), { code: 'locked', retry: true }); }
                    throw x;
                }
            });
            return Object.assign(r, { halt, used });
        }
        async function flush() {
            let r = await flushOnce();
            if (r.halt === 'rueckgespult') { await rewind(r.used); r = await flushOnce(); }
            else if (r.halt === 'unreg') { await publish(); r = await flushOnce(); }
            else if (r.halt && r.halt !== 'later') await retire(r.halt);
            return r;
        }
        /** Stand beim Server ist weiter als hier: Sitzungen verwerfen, neue Instanz-Kennung, anmelden, neu verschlüsseln */
        async function rewind(used) {
            const done = await coreLock(async () => {
                if (used !== (await store.instance())) return false;   // ein anderer Tab hat es schon getan
                await reset();
                await publish();
                return true;
            });
            if (done) await work();
        }
        async function reset() {
            await store.tx(async t => {
                const rec = await t.get('dev', 'self');
                if (!rec) return;
                const dropped = await t.dropSessions();
                let n = 0;
                for (const x of dropped.outbox) if (x.payload && x.payload.t !== 'hello') t.put('redo', now() + '-' + String(n++).padStart(4, '0') + rid(), { to: x.to, device: x.device, payload: x.payload });
                rec.core = await P.rotateSpk(rec.core, { keys: store.keys, now: now() });
                rec.core = (await P.addOpks(rec.core, P.OPK_START, { keys: store.keys })).dev;
                rec.dirty = true;
                rec.reset = true;
                t.put('dev', 'self', rec);
                t.put('meta', 'instance', { id: rid() + rid() });
            });
        }
        /** vorgemerkte „hello“: neue Sitzung (prefer) mit bestätigten Geräten */
        async function hellos() {
            const open = await store.tx(t => t.hellos());
            let n = 0;
            for (const h of open) {
                if (n >= STEP) break;
                const p = T.pinOf(await store.get('pin', h.person), h.device);
                if (p && p.st === 'new') continue;   // wartet auf die Entscheidung
                if (!p || p.st !== 'ok') { await store.tx(async t => { t.helloDone(h.person, h.device); }); continue; }
                try { await greet(h); }
                catch (e) {
                    if (e.retry || e.net || STORE_ERR.includes(e.code) || HALT.includes(e.code)) throw e;
                    await store.tx(async t => { t.helloDone(h.person, h.device); });   // endgültig (kein Konto, keine Geräte)
                }
            }
        }
        async function greet(h) {
            const seen = await look([h.person]), d = seen[h.person].ok.find(x => x.device === h.device);
            if (!d) {
                if (!seen[h.person].list.some(x => x && x.device === h.device)) await store.tx(async t => { t.helloDone(h.person, h.device); });
                return;
            }
            const target = Object.assign({ person: h.person }, d), bundles = await bundlesFor(seen, [target], true);
            await store.tx(async t => {
                if (!(await t.hellos()).some(x => x.person === h.person && x.device === h.device)) return;   // ein anderer Tab war schneller
                const msg = { t: 'hello', v: 2, id: rid(), at: now(), conv: h.person };
                if (await seal(t, await t.get('dev', 'self'), target, msg, bundles.get(peerKey(h.person, h.device)), true)) t.helloDone(h.person, h.device);
            });
        }
        /** neu zu Verschlüsselndes (nach „rueckgespult“, Meldungen über entfernte Geräte) */
        async function redo() {
            for (const item of (await store.list('redo')).slice(0, STEP * 4)) {
                const x = item.value, done = () => store.tx(async t => { t.del('redo', item.id); });
                try {
                    if (!x.device) await dispatch(x.to, x.payload);
                    else {
                        const seen = await look([x.to]), d = seen[x.to].ok.find(y => y.device === x.device);
                        if (!d) { await done(); continue; }
                        const target = Object.assign({ person: x.to }, d), bundles = await bundlesFor(seen, [target], false);
                        await store.tx(async t => {
                            if (!(await t.has('redo', item.id))) return;
                            await seal(t, await t.get('dev', 'self'), target, x.payload, bundles.get(peerKey(x.to, x.device)), false);
                            t.del('redo', item.id);
                        });
                        continue;
                    }
                } catch (e) { if (e.retry || e.net || STORE_ERR.includes(e.code) || HALT.includes(e.code)) throw e; }
                await done();
            }
        }
        /** Vorgemerktes erledigen (hello vor allem anderen) und senden; vorübergehende Fehler bleiben für das nächste Mal */
        async function work() {
            for (const step of [hellos, redo]) {
                try { await step(); } catch (e) { if (e.code === 'locked' || HALT.includes(e.code)) throw e; if (!(e.retry || e.net)) throw e; }
            }
            const r = await flushOnce();
            if (r.halt === 'rueckgespult') await rewind(r.used);
            else if (r.halt === 'unreg') await publish();
            else if (r.halt && r.halt !== 'later') await retire(r.halt);
        }

        // ------------------------------------------------------------ Verlauf
        const msgKey = (conv, at, id) => conv + '|' + String(at).padStart(15, '0') + '|' + id;
        /** eine (empfangene oder eigene) Nachricht auf den Verlauf anwenden, wie apply() der App → neue Nachricht? */
        async function apply(t, conv, p, fromMe, fallbackAt) {
            if (!PERSON.test(conv) || conv === me) return false;   // nie eine Unterhaltung mit mir selbst
            const at = Math.min(now(), int(p.at) || fallbackAt || now());
            const find = async id => {
                if (!MSG_ID.test(str(id))) return null;
                const i = await t.get('mid', conv + '|' + id);
                return i ? t.get('msg', msgKey(conv, i.at, id)) : null;
            };
            if (p.t === 'msg' || p.t === 'hr') {
                if (!MSG_ID.test(str(p.id)) || (await t.has('mid', conv + '|' + p.id))) return false;   // doppelte Nummern verwerfen
                const m = { id: p.id, me: fromMe, text: C.cut(str(p.text), TEXT_MAX), at };
                if (obj(p.reply)) m.reply = { id: str(p.reply.id).slice(0, 40), text: C.cut(str(p.reply.text), 140), me: !!p.reply.me };
                if (obj(p.img) && /^[0-9a-f]{32}$/.test(str(p.img.b))) m.img = { b: p.img.b, k: str(p.img.k).slice(0, 64), n: str(p.img.n).slice(0, 32), m: /^image\/(png|jpeg|gif|webp)$/.test(str(p.img.m)) ? p.img.m : 'image/png', s: int(p.img.s) };
                if (p.t === 'hr') m.hr = Math.max(0, Math.min(300, Math.trunc(Number(p.hr)) || 0));
                if (obj(p.voice) && JSON.stringify(p.voice).length <= 2000) m.voice = p.voice;
                t.put('mid', conv + '|' + p.id, { at });
                t.message(conv, m);
                return true;
            }
            if (p.t === 'read') {
                if (fromMe) return false;
                for (const x of await t.list('msg', conv + '|')) if (x.value.me && !x.value.read && x.value.at <= int(p.upto)) t.message(conv, Object.assign(x.value, { read: true }));
                return false;
            }
            const m = await find(p.ref);
            if (!m || m.deleted) return false;
            if (p.t === 'react') {
                if (!EMOJI.includes(p.emoji)) return false;
                const who = fromMe ? 'me' : 'them', r = m.reacts = m.reacts || {}, list = r[p.emoji] = (r[p.emoji] || []).filter(x => x !== who);
                if (p.on !== false) list.push(who);
                if (!list.length) delete r[p.emoji];
            } else if (p.t === 'edit') {
                if (m.me !== fromMe) return false;
                m.text = C.cut(str(p.text), TEXT_MAX);
                m.edited = at;
            } else if (p.t === 'del') {
                if (m.me !== fromMe) return false;
                Object.assign(m, { deleted: true, text: '', reacts: {} });
                delete m.img; delete m.hr; delete m.reply; delete m.voice;
            } else return false;
            t.message(conv, m);
            return false;
        }
        async function unreadMark(t, conv) { const n = (await t.get('unread', conv)) || 0; t.put('unread', conv, n + 1); }
        /** entschlüsselte Nutzlast eines BESTÄTIGTEN Geräts → true = neue Nachricht für den Zähler */
        async function handle(t, rec, meta, p) {
            if (!obj(p) || typeof p.t !== 'string') return false;
            const fromMe = meta.from === me;
            if (['hello', 'rkey', 'akey', 'akreq'].includes(p.t)) { await t.inbox({ type: p.t, from: meta.from, device: meta.device, data: p }); return false; }
            if (p.t === 'devrev') { await T.revoke(t, { person: meta.from, keys: p.ik, now: now(), self: selfOf(rec) }); return false; }
            if (!['msg', 'hr', 'react', 'edit', 'del', 'read'].includes(p.t)) return false;   // Anrufe, Fernsteuerung, Gruppen: nicht im Browser
            const conv = fromMe ? low(p.conv) : meta.from;
            const added = await apply(t, conv, p, fromMe, meta.at);
            if (added && !fromMe) await unreadMark(t, conv);
            return added && !fromMe;
        }
        /** Hinweiszeile zu einer Nachricht, die sich nicht öffnen ließ (nach einer Wiederherstellung: nur zählen) */
        async function errorLine(t, rec, m, from, why, alien) {
            const conv = from === me ? 'system' : from, at = int(m.at) * 1000 || now();
            if (rec && rec.restoredAt && !alien && at < rec.restoredAt + 60000) {
                const id = 'rst' + rec.restoredAt, i = await t.get('mid', conv + '|' + id), line = (i && (await t.get('msg', msgKey(conv, i.at, id)))) || { id, sys: true, at: now(), n: 0 };
                line.n++;
                line.text = '⚠ ' + line.n + ' Nachricht(en) aus der Zeit vor der Wiederherstellung sind hier nicht lesbar. Neue Nachrichten kommen wieder an.';
                t.put('mid', conv + '|' + id, { at: line.at });
                t.message(conv, line);
                return;
            }
            t.message(conv, { id: 'err' + m.id, sys: true, text: '⚠ Nachricht konnte nicht entschlüsselt werden (' + why + ').', at: Math.min(at, now()) });
        }

        // ------------------------------------------------------------ Empfangen
        /** eine Zeile aus dem Briefkasten → { ack } oder { wait: 'Person|Gerät' } (bleibt beim Server) */
        async function receive(m, rec, asked) {
            const from = low(m.from), device = str(m.from_dev), key = peerKey(from, device), ack = { ack: true };
            if (!PERSON.test(from) || !DEV.test(device) || typeof m.body !== 'string' || (from === me && device === rec.id)) return ack;
            if (m.body.length > S.BODY_MAX) return ack;
            const hash = await S.bodyHash(m.body);
            if (await store.get('seen', hash)) return ack;
            let env;
            try { env = JSON.parse(m.body); } catch (e) { return ack; }
            if (!obj(env) || env.g) return ack;   // Gruppen: Etappe B9
            const drop = async (why, extra) => {
                late.delete(m.id);
                await store.tx(async t => {
                    if (await t.seen(hash)) return;
                    t.markSeen(hash);
                    if (why) await errorLine(t, rec, m, from, why, extra && extra.alien);
                    if (extra && extra.heal) { const p = T.pinOf(await t.get('pin', from), device); if (p && p.st === 'ok') await t.hello(from, device, HEAL_MS); }
                });
                return ack;
            };
            /** nicht die Nachricht ist schuld: liegen lassen, höchstens 24 Stunden ab dem ersten Fehlversuch */
            const later = why => {
                if (late.size > 2000) late.clear();
                if (!late.has(m.id)) late.set(m.id, now());
                return now() - late.get(m.id) < RETRY_MS ? { wait: key } : drop(why);
            };
            let p = T.pinOf(await store.get('pin', from), device);
            if (!p || (!p.ik_dh && p.st !== 'no')) {
                try { if (!asked.has(from)) { await look([from]); asked.add(from); } }
                catch (e) {
                    if (STORE_ERR.includes(e.code) || HALT.includes(e.code) || e.status === 401 || e.status === 403) throw e;
                    if (e.retry || e.net) return later('Gerät des Absenders gerade nicht prüfbar');
                    asked.add(from);   // endgültig: unten „nicht bestätigt“
                }
                p = T.pinOf(await store.get('pin', from), device);
            }
            if (p && p.st === 'no') return drop('');   // abgelehnt: nie öffnen
            if (!p || !p.ik_dh) return drop('Gerät des Absenders nicht bestätigt', { alien: true });
            if (env.p) return drop('das Verfahren dieses Geräts gibt es im Browser nicht', { alien: true });
            let fresh = false;
            try {
                await store.tx(async t => {
                    if (await t.seen(hash)) return;
                    const r0 = await t.get('dev', 'self'), pin = T.pinOf(await t.get('pin', from), device);
                    if (!r0 || !pin || pin.st === 'no') { t.markSeen(hash); return; }
                    const r = await P.receive(r0.core, await t.get('peer', key), env, { device, pin: { ik_sig: pin.ik_sig, ik_dh: pin.ik_dh }, keys: store.keys });
                    let payload = null;
                    try { payload = JSON.parse(r.text); } catch (e) { /* kein JSON: verwerfen */ }
                    const hello = obj(payload) && payload.t === 'hello';
                    r0.core = r.dev;
                    t.put('dev', 'self', r0);
                    t.put('peer', key, hello ? P.prefer(r.peer, r.session) : r.peer);   // „hello“: ab jetzt diese Sitzung
                    const meta = { from, device, at: int(m.at) * 1000, mid: m.id };
                    if (pin.st === 'ok') fresh = await handle(t, r0, meta, payload);
                    else if (obj(payload) && payload.t !== 'call') {
                        await T.hold(t, { person: from, device, now: now() }, { p: payload, from_at: meta.at, mid: m.id });
                        if (from !== me && (payload.t === 'msg' || payload.t === 'hr')) await unreadMark(t, from);
                    }
                    t.markSeen(hash);
                });
            } catch (e) {
                if (STORE_ERR.includes(e.code)) throw e;
                if (e.retry) return later(e.message);
                return drop(e.message, { heal: e.heal, alien: e.code === 'alien' });
            }
            late.delete(m.id);
            return { ack: true, fresh };
        }
        async function pollOnce() {
            let rec = await need();
            if (!rec.published || rec.dirty) { await publish(); rec = await need(); }
            const args = await own(rec);
            const res = await call('fetch', args), wait = new Set(), asked = new Set();
            let ids = [], got = 0;
            const confirm = async () => { if (ids.length) { const x = ids; ids = []; await call('ack', Object.assign({ ids: x }, args)); } };
            for (const m of Array.isArray(res.msgs) ? res.msgs : []) {
                if (!obj(m) || !int(m.id) || wait.has(peerKey(low(m.from), str(m.from_dev)))) continue;
                const r = await receive(m, rec, asked);
                if (r.wait) { wait.add(r.wait); continue; }
                ids.push(m.id);
                if (r.fresh) got++;
                if (ids.length >= ACK_STEP) await confirm();
            }
            await confirm();
            await store.tx(t => releaseIn(t, rec));
            kickInbox();   // nicht abwarten: Handler rufen selbst wieder e2e-Funktionen
            await maintain(Number.isSafeInteger(res.opks) ? res.opks : undefined);
            await work();
            if (now() - ownAt > OWN_CHECK_MS) await ownDevices().catch(e => { if (!(e.retry || e.net)) throw e; });
            if (got) changed('messages');
            return got;
        }
        function poll() {
            polling = polling || pollOnce().finally(() => { polling = null; });
            return polling;
        }

        // ------------------------------------------------------------ Nachrichten
        async function message(who, payload) {
            const to = person(who);
            if (to === me) throw fail('args', 'Das bist du selbst – einen Chat mit dir selbst gibt es nicht.');
            const msg = Object.assign({ id: rid(), at: now(), conv: to }, payload);
            await dispatch(to, msg, t => apply(t, to, msg, true));
            await flush().catch(e => { if (!(e.retry || e.net)) throw e; });   // liegt fest im Ausgang
            changed('messages');
            return msg;
        }
        function send(who, data) {
            const d = data || {}, text = C.cut(str(d.text).replace(/\r/g, ''), TEXT_MAX).trim();
            if (!text && !d.img && !d.hr && !d.voice) return Promise.reject(fail('args', TEXT.empty));
            return message(who, Object.assign({ t: d.hr ? 'hr' : 'msg', text }, d.reply ? { reply: d.reply } : {}, d.img ? { img: d.img } : {}, d.hr ? { hr: d.hr } : {}, d.voice ? { voice: d.voice } : {}));
        }
        const react = (who, ref, emoji, on) => message(who, { t: 'react', ref, emoji, on: on !== false });
        const edit = (who, ref, text) => message(who, { t: 'edit', ref, text: C.cut(str(text).replace(/\r/g, ''), TEXT_MAX).trim() });
        const remove = (who, ref) => message(who, { t: 'del', ref });
        /** „gelesen“ bis zur neuesten Nachricht der Gegenseite, einmal je Stand (ob überhaupt, entscheidet die Oberfläche) */
        async function sendRead(who) {
            const to = person(who), last = (await store.history(to)).filter(m => !m.me && !m.deleted && !m.sys).pop();
            await markRead(to);
            if (!last || last.at <= ((await store.get('readsent', to)) || 0)) return false;
            await message(to, { t: 'read', upto: last.at });
            await store.tx(async t => { t.put('readsent', to, last.at); });
            return true;
        }
        const markRead = who => store.tx(async t => { t.del('unread', person(who)); });
        async function unread() { return Object.fromEntries((await store.list('unread')).map(x => [x.id, x.value])); }
        async function pending() { return (await store.list('outbox')).map(x => ({ id: x.id, to: x.value.to, device: x.value.device, mid: x.value.payload && x.value.payload.id, failed: x.value.failed || '' })); }

        // ------------------------------------------------------------ Vertrauen
        async function decide(who, device, on) {
            const p = person(who), rec = await need();
            await store.tx(async t => { await T.decide(t, { me, person: p, device, on: !!on }); await releaseIn(t, rec); });
            kickInbox();
            changed('devices');
            await work().catch(e => { if (!(e.retry || e.net)) throw e; });   // „hello“ an ein wieder angenommenes Gerät
        }
        async function safety(who) {
            const p = person(who), rec = await need(), seen = await look(p === me ? [me] : [p, me]);
            const r = await T.safety(store, { me, self: selfOf(rec), person: p, list: seen[p].list, ownList: seen[me].list });
            const pin = await store.get('pin', p);
            return Object.assign(r, { devices: seen[p].list.filter(d => d && d.device !== rec.id).map(d => ({ device: d.device, created: d.created, st: (T.pinOf(pin, d.device) || {}).st || 'bad' })) });
        }
        async function verify(who, on, shown) {
            const p = person(who), rec = await need();
            await store.tx(async t => { await T.verify(t, { person: p, on: !!on, shown }); await releaseIn(t, rec); });
            kickInbox();
            changed('devices');
        }
        const dismiss = who => store.tx(t => T.dismiss(t, person(who)));
        async function removeDevice(device) {
            const rec = await need();
            if (!DEV.test(str(device))) throw fail('args');
            const list = await fetchDevices(me), d = list.find(x => x.device === device);
            await net.call('remove', { device });
            if (device === rec.id) return retire('removed');
            const key = d ? d.ik_sig : (T.pinOf(await store.get('pin', me), device) || {}).ik_sig;
            if (!key) return;
            await store.tx(async t => {
                await T.revoke(t, { person: me, keys: [key], now: now(), self: selfOf(rec) });
                const msg = { t: 'devrev', ik: [key], id: rid(), at: now() };
                let n = 0;
                for (const x of await t.list('pin')) if (x.id !== me) t.put('redo', now() + '-' + String(n++).padStart(4, '0') + rid(), { to: x.id, device: '', payload: Object.assign({ conv: x.id }, msg) });
            });
            changed('devices');
            await work().catch(e => { if (!(e.retry || e.net || e.code === 'NODEV')) throw e; });
        }
        async function certify(device) {
            const rec = await need();
            return T.makeCert(b => C.sign(rec.core.idSig.priv, b), rec.id, me, rec.core.idSig.pub, device, now());
        }
        async function setCert(cert) {
            await store.tx(async t => { const r = await t.get('dev', 'self'); if (r) t.put('dev', 'self', Object.assign(r, { cert, dirty: true })); });
            await maintain();
        }

        // ------------------------------------------------------------ Anbindung für Räume und Alben (Vertrag: Kopf von gc-e2e-bridge.js)
        async function keyFor(who, device, any) {
            const p = low(who);
            if (p === me) { const rec = await need(); if (device === rec.id) return rec.core.idSig.pub; }
            const pin = T.pinOf(await store.get('pin', p), str(device));
            return pin && (any || pin.st === 'ok') ? pin.ik_sig : '';
        }
        const e2e = Object.freeze({
            async open() {
                const rec = await need().catch(e => { if (e.code === 'removed') e.code = 'locked'; throw e; });
                return { me, device: { id: rec.id }, trust: await store.trust() };
            },
            async sendPayload(to, payload) {
                const who = person(to);
                if (!obj(payload) || JSON.stringify(payload).length > PAYLOAD_MAX) throw fail('long');
                let sent;
                try { sent = await dispatch(who, payload); await flush(); }
                catch (e) {
                    if (e.net) e.retry = true;
                    if (e.code === 'removed' || e.code === 'anderswo') { e.code = 'locked'; e.retry = true; }
                    if (!sent || !e.retry) throw e;   // sonst: liegt fest im Ausgang und wird nachgereicht
                }
                return sent;
            },
            on: (type, fn) => store.on(type, fn),
            async sign(bytes) { return C.sign((await need()).core.idSig.priv, bytes); },
            pinnedKey: (who, device) => keyFor(who, device, false),
            knownKey: (who, device) => keyFor(who, device, true),
            learn,
            store: store.module,
        });

        store.setGate(T.gate(store));
        return {
            me, e2e, status, setup, restore, publish, poll, flush, learn, ownDevices, send, react, edit, remove, sendRead, markRead, unread, pending,
            history: who => store.history(who === 'system' ? who : person(who)), notices: who => T.notices(store, person(who)), dismiss,
            decide, safety, verify, removeDevice, certify, setCert,
        };
    }

    return { create, httpNet, EMOJI, PROTOS, PAYLOAD_MAX, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
