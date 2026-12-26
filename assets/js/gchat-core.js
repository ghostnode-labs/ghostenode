/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B5 – Ablauf des verschlüsselten Privat-Chats im Browser, ohne Oberfläche: Gerät einrichten, Geräte prüfen, senden,
 * abholen, bestätigen, Sitzungen neu aufbauen, Schlüssel nachfüllen; dazu die Anbindung (GnE2E) für die verschlüsselten Räume und Alben.
 * Eigene Umsetzung; Verhalten und Nachrichtenformat wie VRC Nexus apps/vrc-nexus/backend/chat.js (eigener Code GhostNode).
 * Vorher laden: gc-e2ecore.js, gchat-proto.js, gchat-store.js, gchat-trust.js; für Bilder/Sprache, Gruppen und Tippen (B9) außerdem
 * gc-imgstrip.js, gchat-media.js, gchat-groups.js, gchat-typing.js (ohne sie bleiben diese Teile aus: „in der App ansehen“).
 *
 * ---------------------------------------------------------------- Schnittstelle
 *   GChatCore.httpNet(url, () => csrf) → net = { call(aktion, daten, { signal }?) → JSON, bin(aktion, daten) → Uint8Array }
 *       Fehler tragen status, code (vom Server) und retry. Für Tests eigene net-Objekte einsetzen (nur call ist nötig).
 *   GChatCore.create({ store, net, now?, onChange? }) → chat          onChange('messages'|'devices'|'setup'|'gone'); store = offene GChatStore-Instanz (ein Konto)
 *       Fehler: GcError mit code; 'NODEV' | 'TRUST' | 'setup' | 'removed' | 'locked' | 'long' | 'args' sowie die Server-Codes. retry = später noch einmal.
 *   chat.status() → { setup, gone: ''|'removed'|'anderswo'|'foreign', device, shared }
 *   chat.setup({ shared?, fresh?, forget? })   Gerät anlegen (falls keines da) und anmelden. fresh: nach „entfernt“ neu
 *       beginnen (nur auf Wunsch der Person): neue Schlüssel; Verlauf und Vertrauensliste bleiben, außer forget: true (alles löschen).
 *   chat.publish()   dieses Gerät anmelden (auch „reset“ nach einer eingespielten Sicherung). Einspielen und Einrichten mit Sicherung macht
 *       gchat-backup.js (B6) selbst: env.publish = () => chat.publish(), danach chat.poll(). Der Eintrag dev/self ist
 *       { v: 1, core, id, published, dirty, reset?, restoredAt?, shared?, cert? } – dazu gehört, was B6 dort ablegt.
 *   chat.poll() → Zahl neuer Nachrichten (abholen, bestätigen, zustellen, pflegen, Ausgang senden). Sichtbar alle 5 s, verborgen 30 s.
 *   chat.flush()                       nur den Ausgang senden
 *   chat.send(ziel, { text, reply?, img?, voice?, hr? }) → Nachricht   chat.react(ziel, ref, emoji, on) · chat.edit(ziel, ref, text)
 *       ziel = Person oder Gruppe „g:<16 Hex>“ (history, markRead, remove auch). chat.sendImage(ziel, bytes, text, reply?) ·
 *       chat.sendVoice(ziel, bytes, dauerMs, welle) · chat.attachment(nachricht) → { bytes, mime } (geprüft) ·
 *       chat.typing(person, tippt) · create({ …, onTyping(person, tippt) }) · chat.groups.{ all, info, create, manage, leave }
 *   chat.remove(person, ref) · chat.sendRead(person) · chat.history(person) · chat.unread() · chat.markRead(person) · chat.pending()
 *   chat.learn(person) · chat.ownDevices() · chat.notices(person) · chat.dismiss(person) · chat.decide(person, geraet, on)
 *   chat.safety(person) → { number, wait, shown, verified, changed, why, devices } · chat.verify(person, on, shown)
 *   chat.removeDevice(geraet) → { gone, told? }   eigenes Gerät (oder dieses) beim Server entfernen und den Kontakten melden („devrev“;
 *       Blockierte nicht). told = false: entfernt, aber nicht gemeldet – der Schlüssel ließ sich nicht diesem Gerät zuordnen
 *   chat.certify({ ik_sig, ik_dh }) → { by, sig, at }   dieses Gerät bestätigt ein anderes eigenes (B8, „Schlüssel erneuern“)
 *   chat.setCert(cert)                 eigenes Zertifikat (von einem bestätigten Gerät), geht mit dem nächsten publish zum Server
 *   chat.e2e                           → GcE2EBridge.create(chat.e2e, net)
 *
 * Verlauf (Ablage „msg“): { id, me, text, at, reply?, img?, voice?, hr?, reacts?: { emoji: ['me'|'them'] }, edited?, deleted?, read? } bzw.
 *   Entfernte Geräte („devrev“): Zeile { sys, kind: 'rev', from, text } (Kontakt: in seiner Unterhaltung, eigene: 'system'), onChange('devices');
 *   beim Kontakt liefert safety() verified = false, changed = true, why = 'rev', bis die Nummer neu verglichen ist.
 *   unsent: true = lag (für mindestens ein Gerät) noch im Ausgang, als dieses Gerät entfernt wurde: vielleicht nicht angekommen. Hinweiszeile { id, sys: true, text, at, n?, kind?, from? }; kind =
 *   'group'|'call'|'app' (gibt es nur in der App, ohne Inhalt) oder leer (Fehler). Unterhaltung = Kennung der Gegenseite; 'system' = Zeilen zu
 *   eigenen Geräten und zu Absendern, die dieser Browser nicht kennt. Je Unterhaltung höchstens LINES_MAX Hinweiszeilen.
 *
 * Sperren: Handler der Module (store.deliver) laufen nie unter einer Sperre dieses Ablaufs; e2e-Aufrufe warten auf keine, die dabei gehalten wird.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node
        ? factory(root, require('./gc-e2ecore.js'), require('./gchat-proto.js'), require('./gchat-store.js'), require('./gchat-trust.js'), require('./gchat-media.js'), require('./gchat-groups.js'), require('./gchat-typing.js'))
        : factory(root, root.GcE2ECore, root.GChatProto, root.GChatStore, root.GChatTrust, root.GChatMedia, root.GChatGroups, root.GChatTyping);
    if (node) module.exports = api; else root.GChatCore = api;
}(typeof self !== 'undefined' ? self : this, function (root, C, P, S, T, Media, Groups, Typing) {
    'use strict';

    const PROTOS = ['nexus-v1', 'nexus-ses2'], EMOJI = ['❤️', '😂', '👍', '😮', '😢', '🔥', '🦊', '🐾'];
    const TEXT_MAX = 4000, PAYLOAD_MAX = 20000, RETRY_MS = 86400000, HEAL_MS = 6 * 3600000, OWN_CHECK_MS = 10 * 60000, ACK_STEP = 25, STEP = 5;
    const LINES_MAX = 20, LINE_MS = 3600000, REWIND_MS = 5 * 60000, TRY_MS = 10 * 60000, DAY_MS = 86400000, MID_MAX = 10000, MID_MS = 180 * DAY_MS, LATE_MAX = 20;
    const INBOX_MAX = 300, INBOX_OWN = 3000;
    const PERSON = /^(?:usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/, DEV = /^[0-9a-f]{16}$/, MSG_ID = /^[0-9A-Za-z_-]{1,40}$/, GCONV = /^g:[0-9a-f]{16}$/;
    /** Fehler des Speichers: nie ist die Nachricht schuld, und weitermachen hat keinen Sinn */
    const STORE_ERR = ['locked', 'quota', 'storage', 'conflict', 'damaged'];
    /** Antworten des Servers, nach denen dieser Stand nicht weitersenden darf */
    const HALT = ['rueckgespult', 'removed', 'anderswo', 'foreign', 'unreg'];
    /** davon: dieses Gerät gilt nicht mehr – neu einrichten, wenn die Person es will */
    const GONE = ['removed', 'anderswo', 'foreign'];
    /** 403, die sich ohne Zutun an der Nachricht erledigen (neu laden, Anmeldung, Sperre). Alles andere (Ansicht als Rolle, Bestätigung nötig …)
     *  ist kein „später noch einmal“: sichtbar melden, nicht kreisen – die Nachricht bleibt trotzdem im Ausgang */
    const PASS_403 = ['csrf', 'locked', 'need_vrc', 'forbidden'];
    const markRetry = e => { if (e && e.status === 403 && PASS_403.includes(e.code)) e.retry = true; };
    const TEXT = {
        setup: 'Verschlüsselung ist nicht eingerichtet.',
        removed: 'Dieses Gerät wurde entfernt. Richte den Chat neu ein.',
        anderswo: 'Dieses Gerät wird inzwischen an anderer Stelle benutzt. Richte den Chat neu ein.',
        foreign: 'Dieses Gerät gehört zu einer anderen Anmeldung. Richte den Chat neu ein.',
        NODEV: 'Diese Person hat den Chat noch nicht eingerichtet.',
        new: 'Nicht gesendet: Diese Person nutzt ein neues Gerät, das du noch nicht angenommen hast.',
        bad: 'Nicht gesendet: Die Geräte-Schlüssel passen nicht zusammen. Zur Sicherheit wurde nichts verschickt.',
        no: 'Nicht gesendet: Du hast alle Geräte dieser Person abgelehnt.',
        nokey: 'Nicht gesendet: Für diese Person gibt es gerade keine prüfbaren Geräte-Schlüssel. Bitte später noch einmal versuchen.',
        long: 'Die Nachricht ist zu lang.',
        args: 'Ungültige Angabe.',
        empty: 'Leere Nachricht.',
        group: 'Nachricht in einem Gruppenchat – in der App ansehen.',
        call: 'Anruf – das geht nur in der App.',
        app: 'Etwas, das es nur in der App gibt – bitte dort ansehen.',
        panic: 'Not-Aus: Bilder und Sprachnachrichten sind gerade gesperrt.',
        attach: 'Der Anhang ist nicht mehr da (abgelaufen oder gelöscht).',
        nomedia: 'Bilder und Sprachnachrichten gehen in diesem Browser nicht.',
        revoked: 'Diese Person hat ein Gerät entfernt – neue Sicherheitsnummer.',
        ownRevoked: 'Ein Gerät wurde auf einem deiner Geräte aus dem Chat entfernt.',
        lost: 'Eine ältere Nachricht konnte einem Gerät von {name} nicht mehr nachgeliefert werden.',
        ownLost: 'Eine ältere Nachricht konnte einem deiner Geräte nicht mehr nachgeliefert werden.',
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
                for (const k of ['ver', 'seq']) if (d && Number.isSafeInteger(d[k])) x[k] = d[k];
                if (d && str(d.limit)) x.limit = str(d.limit);                     // welche Grenze erreicht ist (z. B. Schlüssel-Pakete)
                x.retryAfter = Number(r.headers.get('retry-after')) || 0;   // Sekunden
                x.code = (d && str(d.code)) || (r.status === 401 ? 'locked' : '');
                x.retry = !!(d && d.retry) || r.status === 401 || r.status === 429 || r.status >= 500 || (!obj(d) && r.status !== 413);   // ohne JSON hat nicht unsere Schnittstelle geantwortet
                throw x;
            }
            return d;
        }
        return { call: post, bin: (action, data) => post(action, data) };
    }

    function create(opts) {
        const o = opts || {}, store = o.store, net = o.net, now = o.now || (() => Date.now());
        if (!store || !net || typeof net.call !== 'function') throw fail('args');
        const me = store.uid, late = new Map(), tried = new Map();   // tried: Vorgemerktes, das eben nicht ging → Zeit
        let polling = null, ownAt = 0, revoked = false, groups = null, typing = null;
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
        /** Gerät und Instanz-Kennung aus EINEM Stand: getrennt gelesen könnte ein anderer Tab dazwischen neu aufbauen – der Server sähe dann eine
         *  Kennung, die er noch nicht kennt, und das eigene Gerät gälte fälschlich als „anderswo benutzt“ */
        async function snap() {
            const r = await store.tx(async t => ({ rec: await t.get('dev', 'self'), inst: ((await t.get('meta', 'instance')) || {}).id || '' }));
            if (!r.rec) await need();
            return r;
        }
        const selfOf = rec => ({ id: rec.id, ik_sig: rec.core.idSig.pub });
        async function status() {
            const rec = await record(), gone = rec ? null : await store.get('meta', 'gone');
            return { setup: !!rec, gone: gone ? gone.why : '', device: rec ? rec.id : '', shared: !!(rec ? rec.shared : gone && gone.shared) };
        }
        async function markUnsent(t, x) {
            // ein Gruppen-Schlüssel, der nie hinausging: beim nächsten Senden entsteht ein neuer
            if (x.payload && x.payload.t === 'gctl' && x.payload.op === 'key') {
                const g = await t.get('grp', x.payload.gid);
                if (g && g.my && g.my.sid === x.payload.sid) { g.rotate = true; t.put('grp', g.id, g); }
            }
            const m = x.to !== me && x.payload ? await find(t, x.to, x.payload.id) : null;
            if (m && m.me && !m.unsent) t.message(x.to, Object.assign(m, { unsent: true }));
        }
        /** Entfernt oder anderswo benutzt: Schlüssel, Sitzungen und Wartendes weg, Verlauf bleibt immer. Nie von selbst neu anmelden */
        async function retire(why) {
            await store.tx(async t => {
                const rec = await t.get('dev', 'self');
                if (!rec) return;
                const gone = await t.dropSessions();
                // was nicht mehr hinausging, soll im Verlauf nicht wie gesendet aussehen
                for (const x of gone.outbox.concat((await t.list('redo')).map(y => y.value).filter(y => !y.late))) await markUnsent(t, x);   // „late“: angekommen ist sie schon
                for (const x of await t.hellos()) t.del('hello', peerKey(x.person, x.device));
                for (const id of gone.peers) t.del('hello', id);
                for (const x of await t.list('redo')) t.del('redo', x.id);
                if (groups) await groups.dropMine(t);
                t.del('dev', 'self');
                t.put('meta', 'gone', Object.assign({ why, at: now() }, rec.shared ? { shared: true } : {}));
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
                markRetry(e);
                if (e && e.code === 'anderswo' && (await outdated(data))) { e.code = 'busy'; e.retry = true; }
                else if (e && GONE.includes(e.code)) await retire(e.code);
                else if (e && e.code === 'unreg') await store.tx(async t => { const r = await t.get('dev', 'self'); if (r) t.put('dev', 'self', Object.assign(r, { dirty: true })); });
                throw e;
            }
        }

        async function publish() {
            const { rec, inst } = await snap(), body = Object.assign(P.bundle(rec.core), { protos: PROTOS, inst });
            if (rec.reset) body.reset = 1;
            if (rec.shared) body.shared = 1;
            if (rec.cert) body.cert = rec.cert;
            let res;
            try { res = await call('publish', body); }
            catch (e) {
                // Zertifikat gilt nicht (mehr), z. B. Aussteller inzwischen entfernt: ohne anmelden, sonst käme dieses Gerät nie wieder hinein
                if (e.code !== 'cert' || !rec.cert) throw e;
                await store.tx(async t => { const r = await t.get('dev', 'self'); if (r && r.cert && r.cert.sig === rec.cert.sig) { delete r.cert; t.put('dev', 'self', r); } });
                return publish();
            }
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
        async function newRecord(extra) {
            const core = await P.newDevice({ keys: store.keys, randomIds: true, now: now() });
            return Object.assign({ v: 1, core, id: await P.deviceId(core.idSig.pub), published: 0, dirty: true }, extra);
        }
        const pinsNow = async () => Object.fromEntries((await store.list('pin')).map(x => [x.id, x.value]));
        async function setup(o2) {
            const x = o2 || {};
            await coreLock(async () => {
                if (await store.isSetUp()) return;
                if (!x.fresh && (await store.get('meta', 'gone'))) throw fail('removed');
                // die Vertrauensliste bleibt: sonst machte ein „entfernt“ des Servers abgelehnte und nie verglichene Geräte wieder unauffällig
                await store.setup(Object.assign({ dev: await newRecord(x.shared ? { shared: true } : {}) }, x.forget ? {} : { pins: await pinsNow(), keep: true }));
                if (groups && !x.forget) await store.tx(t => groups.dropMine(t));
            });
            await maintain();
            await ownDevices().catch(e => { if (!e.retry) throw e; });
            changed('setup');
            return status();
        }
        // ------------------------------------------------------------ Geräte der anderen
        async function fetchDevices(who) {
            const r = await call('devices', { uid: who });
            return Array.isArray(r.devices) ? r.devices : [];
        }
        /** Zurückgehaltenes jetzt Bestätigter anwenden (in derselben Änderung wie die Entscheidung) */
        const releaseIn = (t, rec) => T.release(t, now(), (t2, x, e) => handle(t2, rec, { from: x.person, device: x.device, at: e.from_at, mid: e.mid, counted: true }, e.p));
        /** Listen holen und prüfen → { person: { list, ok } } */
        async function look(people) {
            const rec = await need(), lists = await Promise.all(people.map(fetchDevices)), out = {};
            const trust = await store.trust();
            await store.tx(async t => {
                for (let i = 0; i < people.length; i++) out[people[i]] = { list: lists[i], ok: await T.assess(t, { me, self: selfOf(rec), person: people[i], list: lists[i], now: now() }) };
                await releaseIn(t, rec);
            });
            kickInbox();
            if ((await store.trust()) !== trust) changed('devices');
            return out;
        }
        /** wie look(), aber mit EINER Abfrage für bis zu 50 Personen (Gruppen) */
        async function lookMany(people) {
            if (people.length < 2) return look(people);
            const rec = await need(), r = await call('devices_many', { uids: people }), lists = (r && r.items) || {}, out = {};
            const trust = await store.trust();
            await store.tx(async t => {
                for (const p of people) { const list = Array.isArray(lists[p]) ? lists[p] : []; out[p] = { list, ok: await T.assess(t, { me, self: selfOf(rec), person: p, list, now: now() }) }; }
                await releaseIn(t, rec);
            });
            kickInbox();
            if ((await store.trust()) !== trust) changed('devices');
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
        /** braucht dieses Gerät erst ein Schlüssel-Paket? */
        async function needsBundle(x) {
            const peer = await store.get('peer', peerKey(x.person, x.device));
            return !peer || !P.hasSession(peer, x, x.ses2);
        }
        /** Pakete für Geräte ohne Sitzung (fresh: für alle) holen und prüfen → Map Person|Gerät → Paket. soft (Map): ein Fehler bei EINER
         *  Person wird dort vermerkt und hält die übrigen nicht auf (Fehler von Anmeldung, Gerät oder Speicher gehen weiter nach oben) */
        async function bundlesFor(seen, targets, fresh, soft) {
            const out = new Map(), want = {};
            for (const x of targets) {
                const peer = await store.get('peer', peerKey(x.person, x.device));
                if (fresh || !peer || !P.hasSession(peer, x, x.ses2)) (want[x.person] = want[x.person] || []).push(x);
            }
            for (const [who, list] of Object.entries(want)) {
                const ids = list.map(x => x.device);
                let r;
                try { r = await call('bundles', { uid: who, skip: seen[who].list.map(d => d && d.device).filter(d => !ids.includes(d)) }); }
                catch (e) {
                    if (!soft || HALT.includes(e.code) || STORE_ERR.includes(e.code) || e.code === 'locked' || e.status === 401 || e.status === 403) throw e;
                    soft.set(who, e);
                    continue;
                }
                for (const x of list) {
                    const b = (r.bundles || []).find(y => y && y.device === x.device);
                    if (b) out.set(peerKey(who, x.device), b);
                }
            }
            return out;
        }
        /** innerhalb von store.tx: für EIN Gerät verschlüsseln und in den Ausgang legen → ging es? */
        async function seal(t, rec, target, payload, bundle, fresh, again, collect) {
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
            if (collect) collect.push({ to: who, device: target.device, body: r.body });   // Gruppen: mehrere in EINER Sendung
            else await t.outbox(Object.assign({ to: who, device: target.device, body: r.body, payload: data }, again ? { again: true } : {}));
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
        async function dispatch(who, payload, local, again) {
            const rec = await need(), people = who === me ? [me] : [who, me], seen = await look(people);
            const listed = seen[who].list.filter(d => d && d.device !== rec.id);
            if (!listed.length) throw fail('NODEV');
            const targets = [];
            for (const p of people) for (const d of seen[p].ok) if (d.device !== rec.id) targets.push(Object.assign({ person: p }, d));
            if (!targets.some(x => x.person === who)) throw trustError(await store.get('info', who));
            // scheitert die Paket-Abfrage, trifft das nur Geräte, die noch keine Sitzung haben – die erreichbaren bekommen die Nachricht
            const errors = new Map(), need2 = new Set(), sent = [];
            for (const x of targets) if (await needsBundle(x)) need2.add(peerKey(x.person, x.device));
            // wartet ein Gerät nach einem Fehlschlag noch, wird sein Paket nicht schon wieder abgefragt, sondern gleich vorgemerkt – nur, wenn
            // die Person über ein anderes Gerät erreichbar ist (sonst wird wie immer versucht)
            const held = await heldDevices(), waits = x => need2.has(peerKey(x.person, x.device)) && held.has(peerKey(x.person, x.device));
            const open = targets.some(x => x.person === who && !waits(x));
            const skip = x => open && waits(x);
            const bundles = await bundlesFor(seen, targets.filter(x => !skip(x)), false, errors);
            const failed = await store.tx(async t => {
                const r = await t.get('dev', 'self');
                for (const x of targets) {
                    if (x.person !== who && !sent.length) break;   // nichts für die Gegenseite → auch keine Kopien
                    if (skip(x) || (errors.has(x.person) && need2.has(peerKey(x.person, x.device)))) continue;
                    if (await seal(t, r, x, payload, bundles.get(peerKey(x.person, x.device)), false, again) && x.person === who) sent.push(x.device);
                }
                if (!sent.length) return true;
                // wessen Paket gerade nicht zu holen war (auch ein eigenes Gerät), der bekommt es später: je Gerät vorgemerkt
                if (!['hello', 'read'].includes(payload.t)) for (const x of targets) if (skip(x) || (errors.has(x.person) && need2.has(peerKey(x.person, x.device))))
                    t.put('redo', now() + '-late' + rid(), lateEntry(x.person, x.device, payload));
                if (local) await local(t);
                return false;
            });
            if (failed) throw errors.get(who) || trustError(await store.get('info', who));
            return sent;
        }
        /** einzelne Geräte, deren Wartezeit nach einem Fehlschlag noch läuft (eine verstellte Uhr hält nie länger als 6 Stunden auf) */
        const waiting = v => v.late && v.next > now() && v.next <= now() + 6 * 3600000;
        const heldDevices = async (items) => new Set((items || await store.list('redo')).map(x => x.value).filter(waiting).map(v => peerKey(v.to, v.device)));
        /** Ausgang senden, streng der Reihe nach. Ohne Antwort bleibt alles stehen und dieselbe Anfrage geht mit derselben Nummer noch einmal
         *  (der Server stellt dann nichts doppelt zu); jede andere Anfrage bekommt eine neue */
        async function flushOnce() {
            let halt = '', used = '', refused = null;
            const missed = [];
            const first = await record(), okNow = async e => { const p = T.pinOf(await store.get('pin', e.to), e.device); return p ? p.st : ''; };
            if (first && first.reset) await publish();   // neue Instanz-Kennung erst anmelden, sonst hielte der Server sie für eine fremde
            // wartete auf eine Entscheidung, die inzwischen gefallen ist
            for (const x of await store.list('outbox')) {
                if (x.value.failed !== 'TRUST' || (await okNow(x.value)) !== 'ok') continue;
                await store.tx(async t => { const e = await t.get('outbox', x.id); if (e) { delete e.failed; t.put('outbox', x.id, e); } });
            }
            const r = await store.flush(async (e, signal) => {
                if (halt) throw Object.assign(new Error('angehalten'), { code: 'locked', retry: true });
                const { rec, inst } = await snap();
                if (rec.reset) throw Object.assign(new Error(TEXT.setup), { code: 'locked', retry: true });
                let items = null;
                if (e.msgs) {   // Gruppen: nur noch an bestätigte Geräte heutiger Mitglieder
                    items = [];
                    for (const m of e.msgs) {
                        const p = T.pinOf(await store.get('pin', m.to), m.device);
                        // Verwaltung darf auch Ausgeschiedene erreichen (sie erfahren es so) – Schlüssel und Inhalte nie
                        if (p && p.st === 'ok' && (!groups || !e.payload || (e.payload.t === 'gctl' && e.payload.op !== 'key') || await groups.stillMember(e.to, m.to))) items.push(m);
                    }
                    if (!items.length) { await store.tx(t => markUnsent(t, e)); changed('messages'); return; }
                } else {
                    const st = await okNow(e);
                    if (st === 'new') throw fail('TRUST', TEXT.new);   // wieder offen: bleibt sichtbar liegen, geht erst nach dem Annehmen hinaus
                    if (st !== 'ok') {                                // abgelehnt: nie senden – im Verlauf nicht wie gesendet aussehen lassen
                        await store.tx(t => markUnsent(t, e));
                        changed('messages');
                        return;
                    }
                }
                // andere Empfänger = andere Anfrage = neue Nummer (die Anzahl allein genügt nicht)
                const sid = items ? e.id + ':' + (await C.sha256hex(C.utf8(items.map(m => m.to + '|' + m.device).join(',')))) : e.id;
                const seq = await store.tx(async t => {
                    const last = await t.get('meta', 'lastsend');
                    if (last && last.id === sid) return last.seq;
                    const n = await t.nextSeq();
                    t.put('meta', 'lastsend', { id: sid, seq: n });
                    return n;
                });
                const args = { device: rec.id, inst };
                halt = 'later';   // bis eine Antwort da ist (auch wenn der Speicher das Warten abbricht): nichts anderes senden
                try {
                    const res = await net.call('send', Object.assign({ seq, msgs: items ? items.map(m => ({ to: m.to, dev: m.device, body: m.body })) : [{ to: e.to, dev: e.device, body: e.body }] }, args), { signal });
                    halt = '';
                    if (!items && obj(res) && Array.isArray(res.miss) && res.miss.includes(e.device)) missed.push(peerKey(e.to, e.device));
                    // dieses Gerät gibt es nicht mehr (lag lange im Ausgang): einmal an die jetzigen Geräte. Doppelte erkennt der Empfänger an der id
                    if (missed.includes(peerKey(e.to, e.device)) && e.to !== me && e.payload && !['hello', 'read'].includes(e.payload.t)) await store.tx(async t => {
                        if (e.again) await markUnsent(t, e);
                        else t.put('redo', now() + '-miss' + rid(), { to: e.to, device: '', payload: e.payload, again: true });
                    });
                }
                catch (x) {
                    if (x && HALT.includes(x.code)) {
                        halt = x.code === 'anderswo' && (await outdated(args)) ? '' : x.code;
                        used = args.inst;
                        throw Object.assign(new Error(x.message), { code: 'locked', retry: true });
                    }
                    markRetry(x);
                    // abgelehnt, aber nicht wegen dieser Nachricht: anhalten und den Grund melden
                    if (x && x.status === 403 && !x.retry) { refused = x; throw Object.assign(new Error(x.message), { code: 'locked', retry: true }); }
                    // Ausgang ungewiss: erst DIESE Anfrage noch einmal (gleiche Nummer, gleicher Chiffretext), vorher nichts anderes
                    if (x && (x.retry || x.net || x.name === 'AbortError' || x.name === 'TypeError')) {
                        // klare Absage (Anmeldung, Anfragegrenze): die Nummer wurde nie gezählt, der nächste Versuch nimmt eine neue
                        if (x.status >= 400 && x.status < 500) await store.tx(async t => { t.del('meta', 'lastsend'); });
                        throw Object.assign(new Error(x.message), { code: 'locked', retry: true });
                    }
                    halt = '';
                    throw x;
                }
            });
            return Object.assign(r, { halt, used, refused, missed });
        }
        async function flush() {
            let r = await flushOnce();
            if (r.halt === 'rueckgespult') { await rewind(r.used); r = await flushOnce(); }
            else if (r.halt === 'unreg') { await publish(); r = await flushOnce(); }
            await over(r);
            return r;
        }
        async function over(r) { if (GONE.includes(r.halt)) { await retire(r.halt); throw fail(r.halt); } if (r.refused) throw r.refused; }
        /** Stand beim Server ist weiter als hier: Sitzungen verwerfen, neue Instanz-Kennung, anmelden, neu verschlüsseln. Höchstens alle
         *  REWIND_MS: ein Server, der immer „rueckgespult“ sagt, darf den Browser nicht endlos rechnen lassen (bis dahin bleibt alles im Ausgang) */
        async function rewind(used) {
            const done = await coreLock(async () => {
                if (used !== (await store.instance())) return false;   // ein anderer Tab hat es schon getan
                const last = await store.get('meta', 'rewound');
                if (last && Math.abs(now() - last.at) < REWIND_MS) return false;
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
                const queueRedo = v => t.put('redo', now() + '-' + String(n++).padStart(4, '0') + rid(), v);
                for (const x of dropped.outbox) {
                    if (!x.payload || x.payload.t === 'hello') continue;
                    if (!x.msgs) queueRedo({ to: x.to, device: x.device, payload: x.payload });
                    else if (x.payload.t !== 'gctl') queueRedo({ group: x.to.slice(2), to: x.to, device: '', payload: x.payload });
                    else if (x.payload.op !== 'key') for (const m of x.msgs) queueRedo({ to: m.to, device: m.device, payload: x.payload });   // Schlüssel entstehen ohnehin neu
                }
                if (groups) await groups.dropMine(t);
                rec.core = await P.rotateSpk(rec.core, { keys: store.keys, now: now() });
                rec.core = (await P.addOpks(rec.core, P.OPK_START, { keys: store.keys })).dev;
                rec.dirty = true;
                rec.reset = true;
                t.put('dev', 'self', rec);
                t.put('meta', 'instance', { id: rid() + rid() });
                t.put('meta', 'rewound', { at: now() });
            });
        }
        /** Vorgemerktes einzeln versuchen. Was nicht ging, ist erst nach TRY_MS wieder dran und hält das Übrige nicht auf (kein Netz und keine
         *  Anmeldung zählen nicht als Versuch) → soll dieser Eintrag jetzt dran sein? */
        function due(id) {
            const at = tried.get(id);
            if (at !== undefined && Math.abs(now() - at) < TRY_MS) return false;
            if (tried.size > 2000) tried.clear();
            tried.set(id, now());
            return true;
        }
        /** Vorgemerktes bleibt vorgemerkt: der Fehler liegt nicht an diesem Eintrag */
        const keeps = e => !!(e.retry || e.net) || e.status === 403 || STORE_ERR.includes(e.code) || HALT.includes(e.code);
        const notTried = (id, e) => { if (e.net || e.status === 401 || e.status === 403 || STORE_ERR.includes(e.code)) tried.delete(id); };
        /** vorgemerkte „hello“: neue Sitzung (prefer) mit bestätigten Geräten */
        async function hellos() {
            const open = await store.tx(t => t.hellos());
            let n = 0;
            for (const h of open) {
                if (n >= STEP) break;
                const p = T.pinOf(await store.get('pin', h.person), h.device);
                if (p && p.st === 'new') continue;   // wartet auf die Entscheidung
                if (!p || p.st !== 'ok') { await store.tx(async t => { t.helloDone(h.person, h.device); }); continue; }
                const id = 'hello|' + peerKey(h.person, h.device);
                if (!due(id)) continue;
                n++;
                try { if (await greet(h)) tried.delete(id); }
                catch (e) {
                    notTried(id, e);
                    if (keeps(e)) throw e;
                    await store.tx(async t => { t.helloDone(h.person, h.device); });   // endgültig (kein Konto, keine Geräte)
                }
            }
        }
        async function greet(h) {
            const seen = await look([h.person]), d = seen[h.person].ok.find(x => x.device === h.device);
            if (!d) {
                if (seen[h.person].list.some(x => x && x.device === h.device)) return false;
                await store.tx(async t => { t.helloDone(h.person, h.device); });
                return true;
            }
            const target = Object.assign({ person: h.person }, d), bundles = await bundlesFor(seen, [target], true);
            return store.tx(async t => {
                if (!(await t.hellos()).some(x => x.person === h.person && x.device === h.device)) return true;   // ein anderer Tab war schneller
                const msg = { t: 'hello', v: 2, id: rid(), at: now(), conv: h.person };
                if (!(await seal(t, await t.get('dev', 'self'), target, msg, bundles.get(peerKey(h.person, h.device)), true))) return false;
                t.helloDone(h.person, h.device);
                return true;
            });
        }
        // Vorgemerktes zu einer Nachricht: der Inhalt kommt beim Nachliefern immer aus dem Verlauf (gelöscht → gar nicht, bearbeitet → neu)
        const msgType = v => v === 'msg' || v === 'hr';
        const kindOf = v => v.kind || (v.payload && v.payload.t) || '';
        const refOf = v => v.ref || str(v.payload && (msgType(v.payload.t) ? v.payload.id : v.payload.ref));
        const convOf = v => v.conv || (v.to === me ? low(v.payload && v.payload.conv) : v.to);
        /** Eintrag für ein einzelnes Gerät: bei Nachrichten nur die Nummer; Reaktionen und Steuernachrichten behalten ihren Inhalt */
        function lateEntry(to, device, p) {
            const e = { to, device, late: true, kind: p.t };
            e.conv = convOf({ to, payload: p });
            e.ref = refOf({ payload: p });
            if (!msgType(p.t)) e.payload = p;
            return e;
        }
        /** Was jetzt noch hinausgehen darf → Nutzlast mit heutigem Stand, sonst null (Bezugsnachricht gelöscht oder nicht mehr da) */
        async function current(t, x) {
            const kind = kindOf(x), p = x.payload;
            if (!(msgType(kind) || kind === 'edit' || kind === 'react')) return p;
            const conv = convOf(x), m = await find(t, conv, refOf(x));
            if (!m || m.deleted) return null;
            if (kind === 'react') return p;
            if (kind === 'edit') return Object.assign({}, p, { text: m.text });
            const out = { t: m.hr === undefined ? 'msg' : 'hr', id: m.id, at: m.at, conv, text: m.text };
            for (const k of ['img', 'voice', 'hr']) if (m[k] !== undefined) out[k] = m[k];
            if (m.reply) {   // ein Zitat aus einer inzwischen gelöschten Nachricht geht ohne Text
                const q = await find(t, conv, m.reply.id);
                out.reply = q && q.deleted ? Object.assign({}, m.reply, { text: '' }) : m.reply;
            }
            return out;
        }
        /**
         * Vorgemerktes fällt weg, weil es nichts mehr hinauszugeben gibt. Gelöschtes still; steht eine Nachricht einfach nicht mehr im
         * Verlauf, bekommt die Unterhaltung EINE Hinweiszeile je Gerät (mit Anzahl) – nur solange das Gerät noch bestätigt ist
         */
        async function giveUp(id, x) {
            const added = await store.tx(async t => {
                if (!(await t.has('redo', id))) return false;
                t.del('redo', id);
                if (x.group || !msgType(kindOf(x)) || (await find(t, convOf(x), refOf(x)))) return false;
                if (x.device && (T.pinOf(await t.get('pin', x.to), x.device) || {}).st !== 'ok') return false;
                const conv = await lineConv(t, x.to), key = 'lost:' + (x.device || x.to);
                const at0 = ((await t.get('lines', conv)) || []).find(l => l.id === key);
                const old = at0 ? await t.get('msg', msgKey(conv, at0.at, key)) : null;
                await line(t, conv, old ? Object.assign(old, { n: (old.n || 1) + 1 }) : { id: key, kind: 'lost', from: x.to, text: x.to === me ? TEXT.ownLost : TEXT.lost, at: now(), n: 1 });
                return true;
            });
            if (added) changed('messages');
        }
        /** „gelöscht“: alles Vorgemerkte zu dieser Nachricht fällt weg – die Löschung selbst bleibt */
        async function forget(t, conv, id) {
            for (const x of await t.list('redo')) { const v = x.value; if (kindOf(v) !== 'del' && refOf(v) === id && convOf(v) === conv) t.del('redo', x.id); }
        }
        /**
         * Einem einzelnen Gerät nachliefern, das beim Senden nicht erreichbar war (höchstens 30 Tage). Die Rechte werden neu geprüft: nur
         * solange das Gerät bestätigt und noch angemeldet ist und die Person nicht blockiert. Vorübergehendes: kurze, wachsende Pause;
         * unbrauchbares Paket oder Paketgrenze: ab 10 Minuten. round: je Abruf eine Blockierliste, eine Geräteliste je Person, höchstens
         * LATE_MAX Einträge; nach dem ersten Fehlschlag ruhen die übrigen Einträge desselben Geräts
         */
        async function deliverLate(item, round) {
            let x = item.value;
            const dev = peerKey(x.to, x.device);
            const done = () => store.tx(async t => { t.del('redo', item.id); });
            if (now() - parseInt(item.id, 10) > 30 * DAY_MS) { await done(); return; }
            // ältere Einträge tragen noch den Inhalt: sofort entfernen
            if (x.payload && msgType(x.payload.t)) {
                const bare = Object.assign(lateEntry(x.to, x.device, x.payload), x.next ? { next: x.next, wait: x.wait } : {});
                await store.tx(async t => { if (await t.has('redo', item.id)) t.put('redo', item.id, bare); });
                x = bare;
            }
            if (round.held.has(dev) || round.count >= LATE_MAX) return;
            const later = (first, max) => {
                round.held.add(dev);
                return store.tx(async t => {
                    if (!(await t.has('redo', item.id))) return;
                    const wait = x.wait ? Math.min(max, Math.max(first, x.wait * 2)) : first;
                    t.put('redo', item.id, Object.assign({}, x, { next: now() + wait, wait }));
                });
            };
            if (!(await store.tx(t => current(t, x)))) { await giveUp(item.id, x); return; }
            round.count++;
            try {
                if (x.to !== me) {
                    round.blocks = round.blocks || call('blocks', {});
                    if (((await round.blocks).items || []).some(b => low(b.uid) === x.to)) { await done(); return; }
                }
                if (!round.seen.has(x.to)) round.seen.set(x.to, look([x.to]));
                const seen = await round.seen.get(x.to), d = seen[x.to].ok.find(y => y.device === x.device);
                if (!d) {
                    const p = T.pinOf(await store.get('pin', x.to), x.device);
                    if (p && p.st === 'new') await later(5000, 60000); else await done();   // abgelehnt oder entfernt: verwerfen
                    return;
                }
                const target = Object.assign({ person: x.to }, d), bundles = await bundlesFor(seen, [target], false);
                let kept = false, gone = false;
                await store.tx(async t => {
                    if (!(await t.has('redo', item.id))) return;
                    const p = await current(t, x);   // Stand im selben Schritt wie das Verschlüsseln
                    if (!p) { gone = true; return; }
                    if (!(await seal(t, await t.get('dev', 'self'), target, p, bundles.get(dev), false))) { kept = true; return; }
                    t.del('redo', item.id);
                });
                if (gone) await giveUp(item.id, x);
                if (kept) await later(10 * 60000, 6 * 3600000);
            } catch (e) {
                if (HALT.includes(e.code) || STORE_ERR.includes(e.code) || e.code === 'locked' || e.status === 401 || e.status === 403) throw e;
                round.held.add(dev);
                if (e.limit === 'bundles') await later(10 * 60000, 6 * 3600000);
                else if (e.status === 400) await done();
                else await later(5000, 60000);
            }
        }
        /** neu zu Verschlüsselndes (nach „rueckgespult“, Meldungen über entfernte Geräte) */
        async function redo() {
            let n = 0;
            const items = await store.list('redo'), round = { count: 0, held: await heldDevices(items), blocks: null, seen: new Map() };
            for (const item of items) {
                if (item.value.late) { await deliverLate(item, round); continue; }
                if (n >= STEP * 4) continue;
                if (!due('redo|' + item.id)) continue;
                n++;
                const x = item.value, done = () => store.tx(async t => { t.del('redo', item.id); });
                try {
                    const payload = await store.tx(t => current(t, x));
                    if (!payload) { await giveUp(item.id, x); continue; }
                    if (x.group) { if (groups) await groups.send(x.group, payload); }
                    else if (!x.device) await dispatch(x.to, payload, null, x.again);
                    else {
                        const seen = await look([x.to]), d = seen[x.to].ok.find(y => y.device === x.device);
                        if (!d) {
                            // wartet auf die Entscheidung der Person (höchstens 30 Tage), sonst verworfen
                            const p = T.pinOf(await store.get('pin', x.to), x.device);
                            if (!p || p.st !== 'new' || now() - parseInt(item.id, 10) > 30 * DAY_MS) await done();
                            continue;
                        }
                        const target = Object.assign({ person: x.to }, d), bundles = await bundlesFor(seen, [target], false);
                        await store.tx(async t => {
                            if (!(await t.has('redo', item.id))) return;
                            const now2 = await current(t, x);
                            if (now2) await seal(t, await t.get('dev', 'self'), target, now2, bundles.get(peerKey(x.to, x.device)), false);
                            t.del('redo', item.id);
                        });
                        continue;
                    }
                } catch (e) { notTried('redo|' + item.id, e); if (keeps(e)) throw e; if (x.again) await store.tx(t => markUnsent(t, x)); }
                await done();
            }
        }
        /** Vorgemerktes erledigen (hello vor allem anderen) und senden; vorübergehende Fehler bleiben für das nächste Mal */
        async function work() {
            for (const step of [hellos, redo, () => (groups ? groups.notify() : null)]) {
                try { await step(); } catch (e) { if (e.code === 'locked' || HALT.includes(e.code)) throw e; if (!(e.retry || e.net)) throw e; }
            }
            const r = await flushOnce();
            if (r.halt === 'rueckgespult') await rewind(r.used);
            else if (r.halt === 'unreg') await publish();
            await over(r);
        }

        // ------------------------------------------------------------ Verlauf
        const msgKey = (conv, at, id) => conv + '|' + String(at).padStart(15, '0') + '|' + id;
        async function find(t, conv, id) {
            if (!MSG_ID.test(str(id))) return null;
            const i = await t.get('mid', conv + '|' + id);
            return i ? t.get('msg', msgKey(conv, i.at, id)) : null;
        }
        /** Angaben zu einer Sprachnachricht: nur bekannte Felder, wie clean() der App – sonst null */
        function voiceOf(v) {
            const len = (s, n) => { const b = C.unb64(s, n); return !!b && b.length === n; };
            if (!obj(v) || v.v !== 1 || !/^[0-9a-f]{32}$/.test(str(v.b)) || !/^[0-9a-f]{64}$/.test(str(v.h)) || !len(v.k, 32) || !len(v.n, 12)) return null;
            return { v: 1, b: v.b, k: v.k, n: v.n, h: v.h, m: v.m === 'audio/ogg' ? v.m : 'audio/webm', d: Math.min(120000, int(v.d)), s: int(v.s), w: /^[A-Za-z0-9+/=]{0,88}$/.test(str(v.w)) ? v.w : '' };
        }
        /** Zitate einer gelöschten Nachricht im eigenen Verlauf leeren */
        async function unquote(t, conv, id) {
            for (const x of await t.list('msg', conv + '|')) { const q = x.value.reply; if (q && q.id === id && q.text) t.message(conv, Object.assign(x.value, { reply: Object.assign({}, q, { text: '' }) })); }
        }
        /** eine (empfangene oder eigene) Nachricht auf den Verlauf anwenden, wie apply() der App → neue Nachricht? */
        async function apply(t, conv, p, fromMe, fallbackAt, from, extra) {
            const grp = GCONV.test(conv);
            if (!(grp || PERSON.test(conv)) || conv === me) return false;   // nie eine Unterhaltung mit mir selbst
            const at = Math.min(now(), int(p.at) || fallbackAt || now());
            if (p.t === 'msg' || p.t === 'hr') {
                if (!MSG_ID.test(str(p.id)) || (await t.has('mid', conv + '|' + p.id))) return false;   // doppelte Nummern verwerfen
                const m = { id: p.id, me: fromMe, text: C.cut(str(p.text), TEXT_MAX), at };
                if (grp && !fromMe) m.from = str(from);
                if (grp && !fromMe && extra) { m.ks = extra.ks; if (extra.unsure) m.unsure = true; }   // Gruppennachricht ohne „by“ (ältere Version)
                if (obj(p.reply)) m.reply = { id: str(p.reply.id).slice(0, 40), text: C.cut(str(p.reply.text), 140), me: !!p.reply.me };
                if (obj(p.img) && /^[0-9a-f]{32}$/.test(str(p.img.b))) m.img = { b: p.img.b, k: str(p.img.k).slice(0, 64), n: str(p.img.n).slice(0, 32), m: /^image\/(png|jpeg|gif|webp)$/.test(str(p.img.m)) ? p.img.m : 'image/png', s: int(p.img.s) };
                if (p.t === 'hr') m.hr = Math.max(0, Math.min(300, Math.trunc(Number(p.hr)) || 0));
                const voice = voiceOf(p.voice);
                if (voice) m.voice = voice; else if (p.voice && !m.text && !m.img) return false;
                const early = await t.get('delmark', conv + '|' + p.id);
                if (early && early.me === fromMe && (!grp || fromMe || early.from === str(from))) {
                    Object.assign(m, { deleted: true, text: '', reacts: {} });
                    delete m.img; delete m.voice; delete m.hr; delete m.reply;
                    t.del('delmark', conv + '|' + p.id);
                    t.put('mid', conv + '|' + p.id, { at });
                    t.message(conv, m);
                    return false;
                }
                if (m.reply && (((await find(t, conv, m.reply.id)) || {}).deleted || (await t.has('delmark', conv + '|' + m.reply.id)))) m.reply.text = '';
                t.put('mid', conv + '|' + p.id, { at });
                t.message(conv, m);
                return true;
            }
            if (p.t === 'read') {
                if (fromMe || grp) return false;
                for (const x of await t.list('msg', conv + '|')) if (x.value.me && !x.value.read && x.value.at <= int(p.upto)) t.message(conv, Object.assign(x.value, { read: true }));
                return false;
            }
            const m = await find(t, conv, p.ref);
            if (!m && p.t === 'del' && MSG_ID.test(str(p.ref))) {   // die Nachricht kommt erst noch: als gelöscht vormerken
                t.put('delmark', conv + '|' + p.ref, { me: fromMe, from: str(from), at: now() });
                await forget(t, conv, p.ref);
                await unquote(t, conv, p.ref);
                return false;
            }
            if (!m || m.deleted) return false;
            if (p.t === 'react') {
                if (!EMOJI.includes(p.emoji)) return false;
                const who = fromMe ? 'me' : grp ? str(from) : 'them', r = m.reacts = m.reacts || {}, list = r[p.emoji] = (r[p.emoji] || []).filter(x => x !== who);
                if (p.on !== false) list.push(who);
                if (!list.length) delete r[p.emoji];
            } else if (p.t === 'edit') {
                if (m.me !== fromMe || (grp && !fromMe && m.from !== str(from))) return false;
                m.text = C.cut(str(p.text), TEXT_MAX);
                m.edited = at;
            } else if (p.t === 'del') {
                if (m.me !== fromMe || (grp && !fromMe && m.from !== str(from))) return false;
                Object.assign(m, { deleted: true, text: '', reacts: {} });
                delete m.img; delete m.hr; delete m.reply; delete m.voice;
                await forget(t, conv, m.id);
                await unquote(t, conv, m.id);
            } else return false;
            t.message(conv, m);
            return false;
        }
        async function unreadMark(t, conv) { const n = (await t.get('unread', conv)) || 0; t.put('unread', conv, n + 1); }
        /** entschlüsselte Nutzlast eines BESTÄTIGTEN Geräts → true = neue Nachricht für den Zähler */
        async function handle(t, rec, meta, p) {
            if (!obj(p) || typeof p.t !== 'string') return false;
            const fromMe = meta.from === me;
            // ohne Inhalt sichtbar machen statt still verwerfen; Kopien eigener Geräte nicht (dort sieht man es ja). Die Fernsteuerung bekommt nur
            // den allgemeinen Text. Sonst Unbekanntes nur, wenn es selbst sagt, dass man es sehen sollte („fb“, docs/chat-events.md)
            if (p.t === 'gctl' && groups) { await groups.control(t, meta, p); return false; }
            if (p.t === 'tkey') { if (typing && !fromMe) await typing.key(t, meta.from, meta.device, p); return false; }
            const only = p.t === 'gctl' ? 'group' : p.t === 'call' ? (p.op === 'offer' ? 'call' : '') : p.t === 'toykey' ? 'app' : null;
            if (only !== null) { if (only && !fromMe) await appLine(t, meta.from, only, meta.at); return false; }
            if (['hello', 'rkey', 'akey', 'akreq'].includes(p.t)) { await t.inbox({ type: p.t, from: meta.from, device: meta.device, data: p }); return false; }
            if (p.t === 'devrev') {
                const gone = await T.revoke(t, { me, person: meta.from, keys: p.ik, now: now(), self: selfOf(rec) });
                if (gone.length) {   // sichtbar machen: eigene Geräte in „system“, Kontakte in ihrer Unterhaltung
                    revoked = true;
                    await line(t, await lineConv(t, meta.from), { id: 'rev:' + gone[0], kind: 'rev', from: meta.from, text: fromMe ? TEXT.ownRevoked : TEXT.revoked, at: Math.min(now(), int(meta.at) || now()) });
                }
                return false;
            }
            if (!['msg', 'hr', 'react', 'edit', 'del', 'read'].includes(p.t)) { if (str(p.fb) && !fromMe) await appLine(t, meta.from, 'app', meta.at); return false; }
            const conv = fromMe ? low(p.conv) : meta.from;
            if (!PERSON.test(conv)) return false;   // Gruppennachrichten kommen nur mit Gruppen-Umschlag
            const added = await apply(t, conv, p, fromMe, meta.at);
            if (added && !fromMe && !meta.counted) await unreadMark(t, conv);   // Zurückgehaltenes zählte schon beim Eintreffen
            return added && !fromMe;
        }
        /** Wohin gehören Hinweise zu diesem Absender? Unbekannte Absender bekommen keine eigene Unterhaltung: der Server könnte beliebig viele erfinden */
        const lineConv = async (t, from) => (from !== me && (await t.has('pin', from)) ? from : 'system');
        /** eine Hinweiszeile; je Unterhaltung nur die letzten LINES_MAX, damit ein Server mit Unlesbarem nie den echten Verlauf hinausdrängt.
         *  Kennungen mit „:“ gibt es in echten Nachrichten nicht (MSG_ID) – sie lassen sich weder überschreiben noch ansprechen */
        async function line(t, conv, m) {
            const l = (await t.get('lines', conv)) || [], i = l.findIndex(x => x.id === m.id);
            if (i < 0) l.push({ id: m.id, at: m.at, kind: m.kind || '', from: m.from || '' });
            while (l.length > LINES_MAX) t.delMessage(conv, l.shift());
            t.put('lines', conv, l);
            t.message(conv, Object.assign({ sys: true }, m));
        }
        /** „nur in der App“ ohne Inhalt; gleiche Art und gleicher Absender innerhalb einer Stunde → eine Zeile mit Anzahl */
        async function appLine(t, from, kind, at0) {
            const conv = await lineConv(t, from), at = Math.min(now(), int(at0) || now());
            const old = ((await t.get('lines', conv)) || []).filter(x => x.kind === kind && x.from === from && Math.abs(at - x.at) < LINE_MS).pop();
            const m = old ? await t.get('msg', msgKey(conv, old.at, old.id)) : null;
            await line(t, conv, m ? Object.assign(m, { n: (m.n || 1) + 1 }) : { id: 'app:' + rid(), kind, from, text: TEXT[kind], at, n: 1 });
        }
        /** Hinweiszeile zu einer Nachricht, die sich nicht öffnen ließ (nach einer Wiederherstellung: nur zählen) */
        async function errorLine(t, rec, m, from, why, alien) {
            const conv = await lineConv(t, from), at = Math.min(now(), int(m.at) * 1000 || now());
            if (rec && rec.restoredAt && !alien && at < rec.restoredAt + 60000) {
                const id = 'rst:' + rec.restoredAt, x = (await t.get('msg', msgKey(conv, rec.restoredAt, id))) || { id, at: rec.restoredAt, n: 0 };
                x.n++;
                x.text = x.n + ' Nachricht(en) aus der Zeit vor der Wiederherstellung sind hier nicht lesbar. Neue Nachrichten kommen wieder an.';
                await line(t, conv, x);
                return;
            }
            await line(t, conv, { id: 'err:' + m.id, from, text: 'Nachricht konnte nicht entschlüsselt werden (' + why + ').', at });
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
            if (!obj(env)) return ack;
            if (env.g) {
                if (!groups) {
                    await store.tx(async t => {
                        if (await t.seen(hash)) return;
                        t.markSeen(hash);
                        if (from !== me && (T.pinOf(await t.get('pin', from), device) || {}).st !== 'no') await appLine(t, from, 'group', int(m.at) * 1000);
                    });
                    return ack;
                }
                // Absender-Gerät zuerst prüfen (unbekannt: Liste holen) – erst danach darf etwas zurückgelegt werden
                if (!T.pinOf(await store.get('pin', from), device) && !asked.has(from)) {
                    try { await look([from]); asked.add(from); } catch (e) { if (STORE_ERR.includes(e.code) || HALT.includes(e.code) || e.status === 401 || e.status === 403) throw e; if (e.retry || e.net) return { wait: key }; asked.add(from); }
                }
                // „schon gesehen“ gilt je Absender: derselbe Umschlag unter falschem Namen darf den echten nicht verschlucken
                const own = await S.bodyHash(from + '|' + device + '|' + m.body);
                const fresh = await groups.receive({ id: int(m.id), from, device, at: int(m.at) * 1000 }, env, own);
                return { ack: true, fresh };
            }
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
        /** Eingang für die Module: ein Absender allein darf ihn nicht füllen (auch dann nicht, wenn gerade keine Seite ihn abholt). „hello“ zählt je
         *  Gerät einmal; darüber hinaus fällt das Älteste dieses Absenders weg */
        async function trimInbox() {
            const by = {}, hello = new Set(), gone = [];
            for (const x of (await store.list('inbox')).reverse()) {
                const e = x.value, l = by[e.from] = by[e.from] || [];
                if (e.type === 'hello') { const k = peerKey(e.from, e.device); if (hello.has(k)) { gone.push(x.id); continue; } hello.add(k); }
                if (l.push(x.id) > (e.from === me ? INBOX_OWN : INBOX_MAX)) gone.push(x.id);
            }
            if (gone.length) await store.tx(async t => { for (const id of gone) t.del('inbox', id); });
        }
        /**
         * Merkliste der Nachrichten-ids begrenzen, einmal am Tag. Vor zurückgespielten alten Nachrichten schützt sie nicht – das tun Sitzung
         * (Schlüssel verbraucht), Pre-Key-Merkliste und Prüfsummen; sie erkennt nur, was der Absender selbst noch einmal schickt. Ids, deren
         * Nachricht noch im Verlauf steht, bleiben immer.
         */
        async function tidy() {
            const last = await store.get('meta', 'tidied');
            if (last && Math.abs(now() - last) < DAY_MS) return;
            const mids = (await store.list('mid')).sort((a, b) => b.at - a.at), gone = [];
            let have = null;
            for (let i = 0; i < mids.length; i++) {
                if (i < MID_MAX && now() - mids[i].at < MID_MS) continue;
                have = have || new Set((await store.list('msg')).map(x => x.id.slice(0, x.id.indexOf('|') + 1) + x.value.id));
                if (!have.has(mids[i].id)) gone.push(mids[i].id);
            }
            const marks = (await store.list('delmark')).filter((x, i) => now() - x.value.at > 30 * DAY_MS).map(x => x.id);
            await store.tx(async t => { for (const id of gone) t.del('mid', id); for (const id of marks) t.del('delmark', id); t.put('meta', 'tidied', now()); });
        }
        async function pollOnce() {
            let { rec, inst } = await snap();
            if (!rec.published || rec.dirty || rec.reset) { await publish(); ({ rec, inst } = await snap()); }
            const args = { device: rec.id, inst };
            const res = await call('fetch', args), wait = new Set(), asked = new Set();
            let ids = [], got = 0;
            const confirm = async () => { if (ids.length) { const x = ids; ids = []; await call('ack', Object.assign({ ids: x }, args)); } };
            try {
                for (const m of Array.isArray(res.msgs) ? res.msgs : []) {
                    if (!obj(m) || !int(m.id) || wait.has(peerKey(low(m.from), str(m.from_dev)))) continue;
                    const r = await receive(m, rec, asked);
                    if (r.wait) { wait.add(r.wait); continue; }
                    ids.push(m.id);
                    if (r.fresh) got++;
                    if (ids.length >= ACK_STEP) await confirm();
                }
                await confirm();
            } finally { if (got) changed('messages'); }   // gespeichert ist es schon, auch wenn danach etwas scheitert
            await store.tx(t => releaseIn(t, rec));
            if (groups) {
                await groups.adopt();
                if (await groups.retry()) { got++; changed('messages'); }
            }
            if (typing) await typing.receive(res.eph);
            if (revoked) { revoked = false; changed('devices'); }
            if (Array.isArray(res.msgs) && res.msgs.length) await trimInbox();
            kickInbox();   // nicht abwarten: Handler rufen selbst wieder e2e-Funktionen
            await maintain(Number.isSafeInteger(res.opks) ? res.opks : undefined);
            await work();
            if (now() - ownAt > OWN_CHECK_MS) await ownDevices().catch(e => { if (!(e.retry || e.net)) throw e; });
            await tidy();
            return got;
        }
        function poll() {
            polling = polling || pollOnce().finally(() => { polling = null; });
            return polling;
        }

        // ------------------------------------------------------------ Nachrichten
        /** Ziel einer Nachricht: Person oder Gruppe „g:…“ */
        const target = who => { const u = low(who); if (groups && GCONV.test(u)) return u; return person(u); };
        async function message(who, payload) {
            const to = target(who), group = GCONV.test(to);
            if (to === me) throw fail('args', 'Das bist du selbst – einen Chat mit dir selbst gibt es nicht.');
            const msg = Object.assign({ id: rid(), at: now(), conv: to }, payload);
            if (group) await groups.send(to.slice(2), msg, async (t, missed) => {
                await apply(t, to, msg, true);
                // wer sie nicht bekommt, steht an der Nachricht (nie still verloren)
                const m = (msg.t === 'msg' || msg.t === 'hr') && missed.length ? await find(t, to, msg.id) : null;
                if (m) t.message(to, Object.assign(m, { missed }));
            });
            else await dispatch(to, msg, t => apply(t, to, msg, true));
            if (typing && (msg.t === 'msg' || msg.t === 'hr')) typing.reset(to);
            try { await flush(); }
            catch (e) { if (!(e.retry || e.net)) throw e; }   // liegt fest im Ausgang
            finally { changed('messages'); }                  // steht schon im Verlauf, auch wenn das Senden abgelehnt wurde
            return msg;
        }
        function send(who, data) {
            const d = data || {}, text = C.cut(str(d.text).replace(/\r/g, ''), TEXT_MAX).trim();
            if (!text && !d.img && !d.hr && !d.voice) return Promise.reject(fail('args', TEXT.empty));
            return message(who, Object.assign({ t: d.hr ? 'hr' : 'msg', text }, d.reply ? { reply: d.reply } : {}, d.img ? { img: d.img } : {}, d.hr ? { hr: d.hr } : {}, d.voice ? { voice: d.voice } : {}));
        }
        const react = (who, ref, emoji, on) => message(who, { t: 'react', ref, emoji, on: on !== false });
        const edit = (who, ref, text) => message(who, { t: 'edit', ref, text: C.cut(str(text).replace(/\r/g, ''), TEXT_MAX).trim() });
        /** „Für alle löschen“; der eigene Chiffretext eines Anhangs geht gleich mit */
        async function remove(who, ref) {
            const conv = target(who), old = (await store.history(conv)).find(m => m.id === ref && m.me && !m.sys && !m.deleted);
            const r = await message(who, { t: 'del', ref });
            const blob = old && ((old.img && old.img.b) || (old.voice && old.voice.b));
            if (blob) await dropBlob(blob);
            return r;
        }

        // ------------------------------------------------------------ Anhänge
        const dropBlob = id => net.call('blob_del', { id }).catch(() => { /* läuft ohnehin nach 30 Tagen ab */ });
        const needMedia = () => { if (!Media) throw fail('args', TEXT.nomedia); };
        /** wer den Chiffretext laden darf: Gegenüber bzw. Mitglieder – Blockierte nie */
        const allowOf = async to => {
            if (!GCONV.test(to)) return [to];
            const g = await groups.info(to.slice(2));
            if (!g || g.left) throw fail('args', Groups.TEXT.group);
            const b = await call('blocks', {}), no = new Set(((b && b.items) || []).map(x => low(x.uid)));
            return g.members.filter(u => !no.has(u));
        };
        async function upload(to, ct, kind, meta, extra) {
            const res = await call('blob_put', { data: C.b64(ct), allow: await allowOf(to) }, { signal: root.AbortSignal && root.AbortSignal.timeout ? root.AbortSignal.timeout(120000) : undefined });
            const id = str(res && res.id);
            if (!Media.BLOB_ID.test(id)) throw fail('args', TEXT.attach);
            const data = Object.assign({ b: id }, meta);
            try { return await send(to, Object.assign({}, extra, { [kind]: data })); }
            catch (e) {
                // steht die Nachricht noch nicht im Verlauf, wird sie auch nie hinausgehen: Chiffretext nicht liegen lassen
                // lässt sich der Verlauf gerade nicht lesen (z. B. gesperrt), bleibt der Anhang: vielleicht geht die Nachricht noch hinaus
                const history = await store.history(to).catch(() => null);
                if (history && !history.some(m => m[kind] && m[kind].b === id)) await dropBlob(id);
                throw e;
            }
        }
        async function sendImage(who, bytes, text, reply) {
            needMedia();
            const to = target(who), x = await Media.sealImage(bytes);
            return upload(to, x.ct, 'img', x.meta, Object.assign({ text: str(text) }, reply ? { reply } : {}));
        }
        async function sendVoice(who, bytes, dur, wave) {
            needMedia();
            const to = target(who), x = await Media.sealVoice(bytes, dur, wave);
            return upload(to, x.ct, 'voice', x.meta, {});
        }
        /** Anhang einer Nachricht aus dem eigenen Verlauf laden und prüfen → { bytes, mime } */
        async function attachment(m) {
            needMedia();
            const meta = m && !m.deleted ? m.img || m.voice : null;
            if (!meta || !Media.BLOB_ID.test(str(meta.b))) throw fail('args', TEXT.attach);
            let ct;
            try { ct = await (net.bin || net.call)('blob_get', { id: meta.b }); }
            catch (e) { markRetry(e); if (e && (e.retry || e.net || e.code === 'panic')) throw e; throw fail('args', TEXT.attach); }
            if (!(ct instanceof Uint8Array)) throw fail('args', TEXT.attach);
            return m.img ? Media.openImage(ct, m.img) : Media.openVoice(ct, m.voice);
        }
        /** „gelesen“ bis zur neuesten Nachricht der Gegenseite, einmal je Stand (ob überhaupt, entscheidet die Oberfläche) */
        async function sendRead(who) {
            if (GCONV.test(low(who))) { await markRead(who); return false; }   // in Gruppen gibt es keine Lesebestätigung
            const to = person(who), last = (await store.history(to)).filter(m => !m.me && !m.deleted && !m.sys).pop();
            await markRead(to);
            if (!last || last.at <= ((await store.get('readsent', to)) || 0)) return false;
            await message(to, { t: 'read', upto: last.at });
            await store.tx(async t => { t.put('readsent', to, last.at); });
            return true;
        }
        const markRead = who => store.tx(async t => { t.del('unread', target(who)); });
        async function unread() { return Object.fromEntries((await store.list('unread')).map(x => [x.id, x.value])); }
        async function pending() { return (await store.list('outbox')).map(x => ({ id: x.id, to: x.value.to, device: x.value.device, mid: x.value.payload && x.value.payload.id, failed: x.value.failed || '' })); }

        // ------------------------------------------------------------ Vertrauen
        async function decide(who, device, on) {
            const p = person(who), rec = await need();
            await store.tx(async t => { await T.decide(t, { me, person: p, device, on: !!on, now: now() }); await releaseIn(t, rec); });
            tried.clear();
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
            await store.tx(async t => { await T.verify(t, { person: p, on: !!on, shown, now: now() }); await releaseIn(t, rec); });
            tried.clear();
            kickInbox();
            changed('devices');
        }
        const dismiss = who => store.tx(t => T.dismiss(t, person(who)));
        async function removeDevice(device) {
            const rec = await need();
            if (!DEV.test(str(device))) throw fail('args');
            const list = await fetchDevices(me), d = list.find(x => x.device === device);
            let r = {};
            try { r = (await net.call('remove', { device })) || {}; } catch (e) { if (e.code !== 'missing' && e.code !== 'unreg') throw e; }   // schon weg (Antwort ging verloren)
            if (device === rec.id) { await retire('removed'); return { gone: true }; }
            const out = { gone: r.gone !== false };   // false: eine ältere App könnte sich dort von selbst wieder anmelden
            // weitergemeldet wird nur ein Schlüssel, der nachweislich zu genau diesem Gerät gehört: erst der Pin, sonst die geprüfte Liste
            const fits = async x => (x && x.ik_sig && C.unb64(x.ik_sig, 32) && (await P.deviceId(x.ik_sig)) === device ? x.ik_sig : '');
            const key = (await fits(T.pinOf(await store.get('pin', me), device))) || (await fits(d));
            if (!key) return Object.assign(out, { told: false });
            // Blockierte bekommen keine Meldung (Liste gerade nicht zu holen → wie bisher an alle)
            let blocked = new Set();
            try { const b = await net.call('blocks', {}); blocked = new Set(((b && b.items) || []).map(x => low(x.uid))); } catch (e) { /* unbekannt */ }
            await store.tx(async t => {
                await T.revoke(t, { me, person: me, keys: [key], now: now(), self: selfOf(rec) });
                const msg = { t: 'devrev', ik: [key], id: rid(), at: now() };
                let n = 0;
                for (const x of [{ id: me }].concat((await t.list('pin')).filter(y => y.id !== me && !blocked.has(low(y.id))))) t.put('redo', now() + '-' + String(n++).padStart(4, '0') + rid(), { to: x.id, device: '', payload: Object.assign({ conv: x.id }, msg) });
            });
            changed('devices');
            await work().catch(e => { if (!(e.retry || e.net || e.code === 'NODEV')) throw e; });
            return Object.assign(out, { told: true });
        }
        async function certify(device) {
            const rec = await need();
            return T.makeCert(b => C.sign(rec.core.idSig.priv, b), rec.id, me, rec.core.idSig.pub, device, now());
        }
        async function setCert(cert) {
            const rec = await need(), by = obj(cert) ? T.pinOf(await store.get('pin', me), str(cert.by)) : null;
            // Aussteller hier schon bekannt: gleich prüfen (sonst prüft der Server)
            if (!obj(cert) || (by && !(await T.verifyCert(me, by.ik_sig, { ik_sig: rec.core.idSig.pub, ik_dh: rec.core.idDh.pub }, cert)))) throw fail('cert', 'Geräte-Zertifikat ungültig.');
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
                try {
                    sent = await dispatch(who, payload);
                    const { missed } = await flush();
                    return sent.filter(d => !missed.includes(peerKey(who, d)));   // was es nicht mehr gibt, gilt nicht als erreicht
                }
                catch (e) {
                    if (e.net) e.retry = true;
                    if (GONE.includes(e.code)) { e.code = 'locked'; e.retry = true; throw e; }   // auch der Ausgang ist dann weg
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

        const env = { store, me, now, call, need, snap, lookMany, bundlesFor, needsBundle, seal, apply, line, unreadMark, pinOf: T.pinOf, flush: () => flush(), onTyping: (who, on) => { if (o.onTyping) { try { o.onTyping(who, on); } catch (e) { /* Anzeige */ } } } };
        groups = Groups ? Groups.attach(env) : null;
        typing = Typing ? Typing.attach(env) : null;
        const after = async fn => { const r = await fn(); try { await flush(); } catch (e) { if (!(e.retry || e.net)) throw e; } changed('messages'); return r; };
        const groupsApi = groups && Object.freeze({
            all: () => groups.all(), info: gid => groups.info(gid),
            accept: gid => after(() => groups.accept(gid)),
            create: (name, members) => after(() => groups.create(name, members)),
            manage: (gid, change) => after(() => groups.manage(gid, change)),
            leave: gid => after(() => groups.leave(gid)),
        });
        store.setGate(T.gate(store));
        return {
            me, e2e, status, setup, publish, poll, flush, learn, ownDevices, send, react, edit, remove, sendRead, markRead, unread, pending,
            sendImage, sendVoice, attachment, groups: groupsApi, typing: (who, on) => (typing ? typing.send(person(who), !!on) : Promise.resolve(false)),
            history: who => store.history(who === 'system' ? who : target(who)), notices: who => T.notices(store, person(who)), dismiss,
            decide, safety, verify, removeDevice, certify, setCert,
        };
    }

    return { create, httpNet, GCONV, EMOJI, PROTOS, PAYLOAD_MAX, LINES_MAX, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
