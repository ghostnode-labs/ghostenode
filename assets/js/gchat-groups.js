/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B9 – private Gruppen im Browser, Ende-zu-Ende. Eigene Umsetzung; Protokoll wie VRC Nexus apps/vrc-nexus/backend/chat.js
 * (groupSend, groupRecv, groupCtl, ensureSender – eigener Code GhostNode, „Sender-Schlüssel“ nach dem Megolm-Prinzip):
 *   - Verwaltung als 1:1-Nachricht { t: 'gctl', op: 'sync'|'key'|'leave', gid, … } über die verschlüsselten Sitzungen.
 *   - Sender-Kette je Mitglied und Gerät: Nachrichtenschlüssel HMAC(ck, 01), nächster ck HMAC(ck, 02); HKDF „NexusGroupMsg-v1“ → AES-256-GCM
 *     (44 Byte: Schlüssel ‖ Nonce), Zusatzdaten „gid|sid|idx“, Ed25519-Signatur über Zusatzdaten ‖ Chiffretext.
 *   - Umschlag { g, s, i, c, sig }, derselbe für alle Geräte.
 * Strenger als die App (verträglich): neuer Sender-Schlüssel auch, sobald sich die Geräte ändern; eine Gruppennachricht wird nur von dem
 * Gerät angenommen, das den Schlüssel geschickt hat; Blockierte bekommen nichts.
 * Verwaltung geht nie verloren: Änderung und „noch mitzuteilen“ (Ablage gnote) entstehen in EINER Transaktion und werden bis zum Erfolg
 * wiederholt. Alte und gleichzeitige Änderungen: „at“ je Gruppe, dazu Merker „gone“/„back“ (entfernt/wieder aufgenommen je Person, Zeit) –
 * Entfernen gewinnt, nur ein ausdrückliches Aufnehmen holt jemanden zurück. Ältere Apps schicken die Merker nicht; für sie zählt „at“.
 * Ablagen: grp Gruppen · gpeer Sender-Ketten · gpend zurückgelegte Nachrichten · gkey zurückgelegte Schlüssel · gnote noch mitzuteilen ·
 * gleft selbst verlassen · gwait Hinweiszeilen zu Wartendem.
 * Wird von gchat-core.js benutzt (GChatGroups.attach); vorher laden: gc-e2ecore.js.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(require('./gc-e2ecore.js')) : factory(root.GcE2ECore);
    if (node) module.exports = api; else root.GChatGroups = api;
}(typeof self !== 'undefined' ? self : this, function (C) {
    'use strict';

    const GMAX = 50, GROUPS_MAX = 200, ROTATE_N = 100, ROTATE_MS = 7 * 86400000, SKIP_MAX = 1000, SKIP_KEEP = 2000, SESSIONS_MAX = 64;
    const PEND_MAX = 300, PEND_SENDER = 60, PEND_MS = 7 * 86400000, KEYS_MAX = 100, KEYS_SENDER = 8, BATCH = 50, BATCH_BYTES = 800000, NAME_MAX = 40, BODY_MAX = 30000;
    // Abstände je GERÄT. Lang (verdoppelt sich, gemerkt) nur, wenn sein Schlüssel-Paket nachweislich unbrauchbar ist oder die Paketgrenze
    // erreicht wurde. Vorübergehendes (keine Antwort, 5xx, 408, 429, Abfragefehler): nur eine kurze Pause im Arbeitsspeicher
    const BAD_MS = 10 * 60000, BAD_MAX_MS = 6 * 3600000, SOON_MS = 5000, SOON_MAX_MS = 60000, OWN_HINT_MS = 6 * 3600000;
    const SKEW_MS = 5 * 60000, NOTE_MS = 30 * 86400000, NOTE_RETRY_MS = 3000, NOTE_RETRY_MAX = 3600000, SWEEP_MS = 3600000, TOMB_MAX = 100;
    const GID = /^[0-9a-f]{16}$/, SID = GID, GCONV = /^g:[0-9a-f]{16}$/;
    // Kennungen genau so, wie der Server sie annimmt (NW_UID bzw. GhostID „gn_“): eine andere ließe jede Anfrage mit ihr scheitern
    const PERSON = /^(?:usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/, DEV = /^[0-9a-f]{16}$/;
    /** Fehler, die am Gerät oder am Speicher liegen – alle anderen halten weder den Abruf noch das Senden an die Übrigen auf */
    const HALT = ['rueckgespult', 'removed', 'anderswo', 'foreign', 'unreg', 'locked', 'quota', 'storage'];
    const TYPES = ['msg', 'hr', 'react', 'edit', 'del'];
    const TEXT = {
        group: 'Gruppe nicht gefunden oder verlassen.',
        member: 'Du bist nicht (mehr) Mitglied dieser Gruppe.',
        admin: 'Nur wer die Gruppe erstellt hat, kann Mitglieder ändern.',
        gname: 'Bitte einen Gruppennamen angeben.',
        gmembers: 'Mindestens eine weitere Person angeben.',
        gmax: 'Höchstens 50 Mitglieder.',
        gmany: 'Zu viele Gruppen in diesem Browser.',
        invite: 'Nimm zuerst die Einladung an.',
        nobody: 'Nicht gesendet: Kein Mitglied hat gerade ein bestätigtes Gerät.',
        unreachable: 'Nicht gesendet: Gerade ist kein Mitglied erreichbar. Bitte später noch einmal versuchen.',
        changed: 'Die Mitglieder haben sich gerade geändert, bitte noch einmal senden.',
        uid: 'Das ist keine gültige VRChat-ID. Trage die ganze ID (usr_…) oder den Profil-Link ein.',
    };
    const fail = code => { const e = new C.GcError(TEXT[code], code); e.retry = false; return e; };
    const obj = o => !!o && typeof o === 'object' && !Array.isArray(o);
    const str = v => (typeof v === 'string' ? v : '');
    const int = v => (Number.isSafeInteger(v) && v > 0 ? v : 0);
    const low = v => str(v).toLowerCase();
    const rid = () => C.hex(C.random(8));
    const b32 = s => { const b = C.unb64(s, 32); return !!b && b.length === 32; };
    /** eingetippte Kennungen: eine unbrauchbare wird genannt, nie still weggelassen */
    const typed = list => { if ((Array.isArray(list) ? list : []).some(x => !PERSON.test(low(x)))) throw fail('uid'); };
    const memberList = list => Array.from(new Set((Array.isArray(list) ? list : []).slice(0, 200).map(low).filter(x => PERSON.test(x))));
    const chunks = (list, n) => { const out = []; for (let i = 0; i < list.length; i += n) out.push(list.slice(i, i + n)); return out; };
    const same = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);
    const sameSet = (a, b) => same(a.slice().sort(), b.slice().sort());

    /** Ketten- und Nachrichtenschlüssel: mk = HMAC(ck, 01), nächster ck = HMAC(ck, 02) */
    const step = ck => Promise.all([C.hmac(ck, new Uint8Array([1])), C.hmac(ck, new Uint8Array([2]))]);
    async function msgKeys(mk) {
        const o = await C.hkdf(mk, new Uint8Array(32), 'NexusGroupMsg-v1', 44);
        return [o.subarray(0, 32), o.subarray(32)];
    }
    const aadOf = (gid, sid, idx) => gid + '|' + sid + '|' + idx;
    const signed = (aad, ct) => C.concat(C.utf8(aad), ct);

    // ---------------------------------------------------------------- Merker „entfernt“ / „wieder aufgenommen“
    /* Die Merker kommen nach EINER Uhr (der des Erstellers) und werden nur untereinander verglichen – sie werden deshalb nie auf die
     * eigene Uhr gekürzt: gekürzt wären „entfernt“ und „aufgenommen“ gleich groß oder ein alter Stand später größer als die Entfernung.
     * Eine vorgehende Uhr friert nichts ein, weil jede neue Änderung größer gesetzt wird als die vorige (siehe manage()). */
    const FAR = 8e15;   // Obergrenze, damit „+1“ immer eine ganze Zahl bleibt
    /** Person → Zeit, gesäubert */
    function tombs(v) {
        const out = {};
        if (obj(v)) for (const [k, at] of Object.entries(v).slice(0, 200)) if (PERSON.test(k) && int(at)) out[k] = Math.min(at, FAR);
        return out;
    }
    function merge(a, b) {
        const out = Object.assign({}, a);
        for (const [k, at] of Object.entries(b)) if (at > (out[k] || 0)) out[k] = at;
        const keys = Object.keys(out);
        if (keys.length > TOMB_MAX) for (const k of keys.sort((x, y) => out[x] - out[y]).slice(0, keys.length - TOMB_MAX)) delete out[k];
        return out;
    }
    const removed = (g, who) => ((g.gone || {})[who] || 0) > ((g.back || {})[who] || 0);

    /**
     * env (aus gchat-core.js): { store, me, now, call, need, lookMany, bundlesFor, seal, apply, line, unreadMark, pinOf, changed }
     */
    function attach(env) {
        const { store, me, now } = env;
        const convOf = gid => 'g:' + gid;
        const nextTry = new Map();   // Vorgemerktes: Schlüssel → { at, wait }
        const soon = new Map();      // kurze Pause nach Vorübergehendem: Person|Gerät → { until, wait }
        let lastTrust = '', swept = 0;
        const note = (t, gid, act, who, by) => env.line(t, convOf(gid), { id: 'grp:' + rid(), kind: 'grp', act, who: who || [], from: by || '', text: '', at: now() });
        const dirty = t => t.put('meta', 'gdirty', true);

        async function group(gid) { return GID.test(str(gid)) ? store.get('grp', gid) : null; }
        async function list() { return (await store.list('grp')).map(x => x.value); }
        const clean = (g, pending) => ({ id: g.id, name: g.name, admin: g.admin, members: g.members.slice(), left: !!g.left, invite: !!g.invite, isAdmin: g.admin === me, pending: pending || [] });
        /** wem die letzte Änderung noch nicht mitgeteilt werden konnte */
        async function pendingOf(gid) { return (await store.list('gnote', gid + '|')).map(x => x.id.split('|')[1]).filter(p => p !== me); }
        async function info(gid) { const g = await group(gid); return g ? clean(g, await pendingOf(g.id)) : null; }
        async function all() {
            const notes = await store.list('gnote');
            return (await list()).map(g => clean(g, notes.filter(x => x.id.startsWith(g.id + '|')).map(x => x.id.split('|')[1]).filter(p => p !== me)));
        }

        /** Blockierliste holen; geht das nicht, wird nicht gesendet (nie versehentlich an Blockierte) */
        async function blocked() {
            const b = await env.call('blocks', {});
            return new Set(((b && b.items) || []).map(x => low(x.uid)));
        }

        /** Sender-Schlüssel vergessen: beim nächsten Senden entsteht ein neuer */
        async function dropMine(t) { for (const x of await t.list('grp')) if (x.value.my) { delete x.value.my; t.put('grp', x.id, x.value); } }

        /** Gruppen aus der Kopplung mit der App übernehmen (nur fehlende) */
        async function adopt() {
            const defs = await store.get('meta', 'groups');
            if (!Array.isArray(defs)) return;
            await store.tx(async t => {
                const have = (await t.list('grp')).length;
                let n = 0;
                for (const d of defs.slice(0, GROUPS_MAX)) {
                    const members = memberList(d && d.members).slice(0, GMAX);
                    if (!obj(d) || !GID.test(str(d.id)) || !members.includes(me) || !members.includes(low(d.admin)) || have + n >= GROUPS_MAX || (await t.has('grp', d.id))) continue;
                    t.put('grp', d.id, { id: d.id, name: C.cut(str(d.name), NAME_MAX) || 'Gruppe', admin: low(d.admin), members, created: now(), at: 0, raw: 0, gone: {}, back: {} });
                    t.del('gleft', d.id);
                    await applyKeys(t, d.id);
                    n++;
                }
                t.del('meta', 'groups');
                dirty(t);
            });
        }

        // ------------------------------------------------------------ an die Mitglieder verteilen
        /** Ziele = bestätigte Geräte der Personen (ohne dieses) → { seen, targets: [{ person, device, ik_sig, ik_dh, ses2 }] } */
        async function targetsOf(people) {
            const rec = await env.need(), seen = {}, targets = [], dead = new Set(people.filter(p => !PERSON.test(p)));
            const ask = async part => {
                try { Object.assign(seen, await env.lookMany(part)); }
                catch (e) {
                    if (e.status !== 400 || HALT.includes(e.code)) throw e;
                    if (part.length > 1) for (const p of part) await ask([p]);   // der Server lehnt ab: einzeln, damit nur diese Person fehlt
                    else dead.add(part[0]);
                }
            };
            for (const part of chunks(people.filter(p => PERSON.test(p)), GMAX)) await ask(part);
            for (const p of people) for (const d of (seen[p] ? seen[p].ok : [])) if (d.device !== rec.id) targets.push(Object.assign({ person: p }, d));
            return { seen, targets, dead };
        }
        const keyOf = x => x.person + '|' + x.device;
        /** läuft für dieses Gerät gerade ein Abstand? */
        async function held(k) {
            const until = (soon.get(k) || {}).until || 0;
            if (until > now() && until <= now() + SOON_MAX_MS) return true;
            const b = await store.get('gbad', k);
            return !!b && now() < b.at && now() > b.at - BAD_MAX_MS;
        }
        /** kurze Pause, die bei wiederholtem Scheitern wächst (5, 10, 20, 40, 60 s; nach Erfolg wieder 5); bei „zu viele Anfragen“
         *  mindestens so lange wie verlangt, höchstens eine Minute */
        function pause(k, e) {
            const last = soon.get(k), wait = last ? Math.min(SOON_MAX_MS, last.wait * 2) : SOON_MS;
            const asked = e && e.status === 429 ? Math.min(SOON_MAX_MS, (e.retryAfter || 0) * 1000) : 0;
            soon.set(k, { until: now() + Math.max(wait, asked), wait });
        }
        async function longWait(t, k) {
            const b = await t.get('gbad', k), wait = b ? Math.min(BAD_MAX_MS, b.wait * 2) : BAD_MS;
            t.put('gbad', k, { at: now() + wait, wait });
        }
        /**
         * Schlüssel-Pakete, ohne dass ein Gerät oder eine Person die übrigen aufhält. Ein Gerät, mit dem schon eine Sitzung besteht, braucht
         * keines und bekommt immer etwas. waiting = Geräte ohne Sitzung, deren Abstand noch läuft (keine neue Abfrage – sonst wäre die
         * Grenze des Servers je Person rasch verbraucht); failed = Geräte, deren Paket-Abfrage jetzt scheiterte.
         */
        async function bundlesOf(seen, targets) {
            const waiting = new Set(), errors = new Map(), ask = [], need = [];
            for (const x of targets) {
                if (!(await env.needsBundle(x))) ask.push(x);
                else if (await held(keyOf(x))) waiting.add(keyOf(x));
                else { ask.push(x); need.push(x); }
            }
            const bundles = await env.bundlesFor(seen, ask, false, errors);
            const failed = new Map(need.filter(x => errors.has(x.person)).map(x => [keyOf(x), errors.get(x.person)]));
            return { bundles, waiting, errors, failed };
        }
        /** für ein Gerät verschlüsseln, falls es dran ist, und den Abstand führen → ging es? (in laufender Änderung) */
        async function sealFor(t, r, x, payload, got, items) {
            const k = keyOf(x), err = got.failed.get(k);
            if (got.waiting.has(k)) return false;
            if (err) {
                if (err.limit === 'bundles') await longWait(t, k); else pause(k, err);
                return false;
            }
            const ok = await env.seal(t, r, x, payload, got.bundles.get(k), false, false, items);
            if (ok) { t.del('gbad', k); soon.delete(k); }
            else await longWait(t, k);   // kein oder kein gültiges Paket
            return ok;
        }
        /** Nachrichten in Sendungen zu höchstens BATCH aufteilen und in den Ausgang legen */
        async function queue(t, gid, items, payload) {
            let part = [], size = 0;
            const put = async () => { if (part.length) await t.outbox({ to: convOf(gid), device: '', body: '', msgs: part, payload }); part = []; size = 0; };
            for (const m of items) {
                if (part.length >= BATCH || size + m.body.length > BATCH_BYTES) await put();
                part.push(m);
                size += m.body.length;
            }
            await put();
        }
        /** in derselben Änderung wie die Verwaltung: diesen Personen (und den eigenen anderen Geräten) noch mitteilen */
        function remember(t, gid, people, payload) {
            for (const p of new Set(people.concat(me))) { t.put('gnote', gid + '|' + p, { payload, since: now() }); nextTry.delete(gid + '|' + p); }
        }
        /** eine Mitteilung an diese Personen auf den Weg bringen; wer erreicht ist, wird aus dem Vorgemerkten gestrichen */
        async function deliver(gid, payload, people) {
            const rec = await env.need(), { seen, targets, dead } = await targetsOf(people), got = await bundlesOf(seen, targets);
            // lehnt der Server eine Person ab (400, kein Konto), wird sie gestrichen
            for (const [who, e] of got.errors) if (e.status === 400) dead.add(who);
            const msg = Object.assign({ t: 'gctl', id: rid(), gid }, payload);
            await store.tx(async t => {
                const r = await t.get('dev', 'self'), items = [], reached = new Set();
                if (!r || r.id !== rec.id) return;
                for (const x of targets) if (await sealFor(t, r, x, msg, got, items)) reached.add(x.person);
                await queue(t, gid, items, msg);
                for (const p of people) {
                    const k = gid + '|' + p, n = await t.get('gnote', k);
                    // die eigenen anderen Geräte: gibt es keines, ist nichts mitzuteilen; eine unmögliche Kennung wird gestrichen
                    const done = reached.has(p) || dead.has(p) || (p === me && !(seen[me] && seen[me].list.some(d => d && d.device !== rec.id)));
                    if (done && n && JSON.stringify(n.payload) === JSON.stringify(payload)) { t.del('gnote', k); nextTry.delete(k); }
                }
            });
        }
        /**
         * Vorgemerktes mitteilen (eine 1:1-Steuer-Nachricht je Gerät). Was nicht geht (kein bestätigtes Gerät, kein Netz), bleibt und kommt
         * später wieder dran; nach NOTE_MS wird aufgegeben. Lehnt der Server ab (400), geht es je Person einzeln, und wen er auch allein
         * ablehnt, der wird gestrichen. Wirft nur bei Fehlern von Gerät oder Speicher – nie hält eine Mitteilung den Abruf an.
         * force: nicht auf den nächsten Versuch warten. → Personen, die noch fehlen
         */
        async function notify(only, force) {
            const todo = new Map();
            for (const x of await store.list('gnote', only ? only + '|' : undefined)) {
                const at = nextTry.get(x.id);
                if (!force && at && now() < at.at && now() > at.at - NOTE_RETRY_MAX) continue;
                const [gid, person] = x.id.split('|'), key = gid + '|' + JSON.stringify(x.value.payload);
                if (now() - x.value.since > NOTE_MS) { await store.tx(async t => { t.del('gnote', x.id); }); continue; }
                const g = todo.get(key) || { gid, payload: x.value.payload, people: [] };
                g.people.push(person);
                todo.set(key, g);
            }
            const soft = e => { if (HALT.includes(e.code)) throw e; };
            for (const { gid, payload, people } of todo.values()) {
                for (const p of people) { const k = gid + '|' + p, w = nextTry.get(k), wait = w ? Math.min(NOTE_RETRY_MAX, w.wait * 2) : NOTE_RETRY_MS; nextTry.set(k, { at: now() + wait, wait }); }
                try { await deliver(gid, payload, people); }
                catch (e) {
                    soft(e);
                    if (e.status !== 400) continue;
                    for (const p of people) {
                        try { await deliver(gid, payload, [p]); }
                        catch (one) { soft(one); if (one.status === 400) await store.tx(async t => { t.del('gnote', gid + '|' + p); nextTry.delete(gid + '|' + p); }); }
                    }
                }
            }
            return only ? pendingOf(only) : [];
        }

        // ------------------------------------------------------------ Senden
        async function newSender(members, devices) {
            const key = await C.newSigningKey();
            return { sid: rid(), ck: C.b64(C.random(32)), idx: 0, count: 0, created: now(), pub: C.b64(key.publicKey), key: key.privateKey, members, devices: [], tried: devices };
        }
        /** msg = fertige Nutzlast. local(t, nichtErreicht) = in derselben Änderung in den Verlauf. → { missed } */
        async function send(gid, msg, local) {
            let g0 = await group(gid);
            if (!g0 || g0.left) throw fail('group');
            if (!g0.members.includes(me)) throw fail('member');
            if (g0.invite) throw fail('invite');
            await notify(gid, true);   // neue Mitglieder erfahren die Gruppe vor ihrem Schlüssel
            g0 = await group(gid);
            const no = await blocked(), people = g0.members.filter(u => !no.has(u)), { seen, targets } = await targetsOf(people);
            const rec = await env.need(), others = targets.filter(x => x.person !== me);
            if (!others.length && people.some(u => u !== me)) throw fail('nobody');
            const keys = targets.map(keyOf).sort(), members = g0.members.slice().sort();
            const my = g0.my;
            const fresh = !my || g0.rotate || my.count >= ROTATE_N || now() - my.created >= ROTATE_MS || !same(my.members, members) || !same(my.tried, keys);
            // neuer Schlüssel an alle – oder der laufende (ab dem jetzigen Stand) an die Geräte, die ihn noch nicht haben: ein Gerät, das
            // kurz ausfiel, holt so auf, ohne dass alle anderen einen neuen bekommen (frühere Nachrichten bleiben ihm verschlossen)
            const list = fresh ? targets : targets.filter(x => !my.devices.includes(keyOf(x)));
            let failed = null;
            if (list.length || fresh) {
                const next = fresh ? await newSender(members, keys) : null, got = await bundlesOf(seen, list);
                failed = got.errors.values().next().value || null;
                await store.tx(async t => {
                    const g = await t.get('grp', gid), r = await t.get('dev', 'self'), items = [];
                    if (!g || g.left || !r || r.id !== rec.id) throw fail('group');
                    if (!sameSet(g.members, members)) throw fail('changed');
                    const key = next || g.my;
                    if (!key || (!next && key.sid !== my.sid)) throw fail('changed');
                    const payload = { t: 'gctl', id: rid(), at: now(), gid, op: 'key', sid: key.sid, ck: key.ck, idx: key.idx, sigPub: key.pub };
                    for (const x of list) if (await sealFor(t, r, x, payload, got, items)) key.devices.push(keyOf(x));
                    if (items.length) await queue(t, gid, items, payload);
                    g.my = key;
                    if (next) delete g.rotate;
                    t.put('grp', gid, g);
                });
            }
            const conv = convOf(gid), full = Object.assign({}, msg, { conv, by: me });   // „by“: unter Signatur und Verschlüsselung, siehe open()
            let missed = [];
            await store.tx(async t => {
                const g = await t.get('grp', gid), s = g && g.my;
                if (!g || g.left) throw fail('group');
                if (!s || !sameSet(g.members, members)) throw fail('changed');
                const [mk, next] = await step(C.unb64(s.ck, 32)), [key, iv] = await msgKeys(mk), aad = aadOf(gid, s.sid, s.idx);
                const ct = await C.seal(key, iv, aad, C.utf8(JSON.stringify(full)));
                const body = JSON.stringify({ g: gid, s: s.sid, i: s.idx, c: C.b64(ct), sig: C.b64(await C.sign(s.key, signed(aad, ct))) });
                if (body.length > BODY_MAX) throw new C.GcError('Die Nachricht ist zu lang.', 'long');
                s.ck = C.b64(next);
                s.idx++;
                s.count++;
                t.put('grp', gid, g);
                const items = targets.filter(x => s.devices.includes(keyOf(x))).map(x => ({ to: x.person, device: x.device, body }));
                missed = people.filter(p => p !== me && !items.some(x => x.to === p));
                // hat den Schlüssel niemand außer mir: nichts als gesendet ausgeben
                if (people.some(p => p !== me) && !items.some(x => x.to !== me)) throw failed || fail('unreachable');
                await queue(t, gid, items, full);
                if (local) await local(t, missed);
                // eines meiner anderen Geräte bekommt nichts: einmal je Gerät und 6 Stunden sagen
                for (const x of targets) if (x.person === me && !s.devices.includes(keyOf(x))) {
                    const slot = Math.floor(now() / OWN_HINT_MS);
                    const id = 'gown:' + x.device + ':' + slot;
                    if (!((await t.get('lines', conv)) || []).some(l => l.id === id)) await env.line(t, conv, { id, kind: 'grp', act: 'own', from: '', who: [], device: x.device, text: '', at: now() });
                }
            });
            return { missed };
        }
        /** beim Senden aus dem Ausgang: nur noch an Mitglieder der Gruppe */
        async function stillMember(conv, person) {
            const g = await group(conv.slice(2));
            return person === me || !!(g && !g.left && g.members.includes(person));
        }

        // ------------------------------------------------------------ Verwalten
        async function create(name, members) {
            const title = C.cut(str(name).replace(/\s+/g, ' ').trim(), NAME_MAX), others = memberList(members).filter(u => u !== me);
            typed(members);
            if (!title) throw fail('gname');
            if (!others.length) throw fail('gmembers');
            if (others.length + 1 > GMAX) throw fail('gmax');
            if ((await list()).length >= GROUPS_MAX) throw fail('gmany');
            await env.need();
            const gid = rid(), all2 = [me].concat(others);
            await store.tx(async t => {
                const at = now();
                t.put('grp', gid, { id: gid, name: title, admin: me, members: all2, created: at, at, raw: at, gone: {}, back: {}, modern: true, selfBack: 0 });
                await note(t, gid, 'created', [], me);
                remember(t, gid, others, { op: 'sync', at, name: title, admin: me, members: all2, gone: {}, back: {} });
            });
            return { id: gid, missed: await notify(gid, true) };
        }
        async function manage(gid, change) {
            const c = change || {}, g0 = await group(gid);
            if (!g0 || g0.left) throw fail('group');
            if (g0.admin !== me) throw fail('admin');
            typed(c.add);
            const add = memberList(c.add).filter(u => !g0.members.includes(u)), rm = memberList(c.remove).filter(u => u !== me && g0.members.includes(u));
            const name = C.cut(str(c.name).replace(/\s+/g, ' ').trim(), NAME_MAX) || g0.name;
            if (g0.members.filter(u => !rm.includes(u)).concat(add).length > GMAX) throw fail('gmax');
            await env.need();
            await store.tx(async t => {
                const g = await t.get('grp', gid), before = g.members.slice();
                const members = before.filter(u => !rm.includes(u)).concat(add.filter(u => !before.includes(u)));
                // die eigene Änderung ist immer jünger als alles, was diese Gruppe schon gesehen hat
                const at = Math.max(now(), (g.at || 0) + 1, (g.raw || 0) + 1), gone = Object.assign({}, g.gone), back = Object.assign({}, g.back);
                for (const u of rm) gone[u] = Math.max(at, (back[u] || 0) + 1);
                for (const u of add) back[u] = Math.max(at, (gone[u] || 0) + 1);
                Object.assign(g, { name, members, at, raw: at, gone, back, rotate: true });
                t.put('grp', gid, g);
                await forgetPeers(t, gid, members);
                if (add.length) await note(t, gid, 'added', add, me);
                if (rm.length) await note(t, gid, 'removed', rm, me);
                await applyKeys(t, gid);
                remember(t, gid, Array.from(new Set(before.concat(members))), { op: 'sync', at, name, admin: me, members, gone, back });
                dirty(t);
            });
            return { missed: await notify(gid, true) };
        }
        /** verlassen: die Gruppe und ihren Verlauf hier löschen (wie die App) und es den anderen mitteilen, bis es ankommt */
        async function leave(gid) {
            const g = await group(gid);
            if (!g) throw fail('group');
            await env.need();
            await store.tx(async t => {
                t.del('grp', gid);
                await forgetPeers(t, gid, []);
                for (const space of ['gpend', 'gkey', 'gnote', 'gwait']) for (const x of await t.list(space)) if (x.id.startsWith(space === 'gwait' ? convOf(gid) + '|' : gid + '|')) t.del(space, x.id);
                const conv = convOf(gid);
                for (const x of await t.list('msg', conv + '|')) t.del('msg', x.id);
                for (const x of await t.list('mid', conv + '|')) t.del('mid', x.id);
                for (const x of await t.list('delmark', conv + '|')) t.del('delmark', x.id);
                t.del('unread', conv);
                t.del('lines', conv);
                // EINE Zeit für den Austritt, hier gemerkt und an die anderen: jünger als alles, was diese Gruppe über mich weiß – auch wenn
                // meine Uhr nachgeht (selfBack = Zeit meiner letzten Aufnahme nach der Uhr der Gruppe, nie gekappt)
                const at = Math.max(now(), (g.at || 0) + 1, (g.selfBack || 0) + 1);
                t.put('gleft', gid, { at, back: g.selfBack || 0 });
                // v 2: „back“ ist verlässlich (0 = keine Aufnahme bekannt, jede spätere gewinnt). Nach dem Koppeln kennt dieser Browser die
                // Aufnahmen noch nicht – dann ohne Kennzeichen, die anderen vergleichen die Uhrzeit
                if (!g.left) remember(t, gid, g.members.filter(u => u !== me), Object.assign({ op: 'leave', at }, g.selfBack === undefined ? {} : { v: 2, back: g.selfBack }));
            });
            await notify(gid, true);
        }
        async function accept(gid) {
            await store.tx(async t => { const g = await t.get('grp', gid); if (g && g.invite) { delete g.invite; t.put('grp', gid, g); } });
        }
        async function forgetPeers(t, gid, keep) {
            for (const x of await t.list('gpeer', gid + '|')) if (!keep.includes(x.id.split('|')[1])) t.del('gpeer', x.id);
        }

        // ------------------------------------------------------------ Sender-Schlüssel
        /** nur eintragen, wenn die Person Mitglied ist. Derselbe Signaturschlüssel bei zwei Personen: eine von beiden gibt Fremdes als
         *  eigenes aus, welche, ist nicht zu sehen. Beide Ketten werden gemerkt („dup“): Nachrichten mit „by“ prüfen den Absender selbst,
         *  Nachrichten ohne (ältere Versionen) – auch schon gezeigte – werden als nicht eindeutig gekennzeichnet */
        async function addKey(t, g, from, device, p) {
            const id = g.id + '|' + from + '|' + p.sid;
            if (await t.has('gpeer', id)) return;
            const have = await t.list('gpeer', g.id + '|');
            const twins = have.filter(x => x.value.pub === p.sigPub && x.id.split('|')[1] !== from);
            const mine = have.filter(x => x.id.split('|')[1] === from).sort((a, b) => a.value.at - b.value.at);
            for (const x of mine.slice(0, Math.max(0, mine.length - SESSIONS_MAX + 1))) t.del('gpeer', x.id);
            t.put('gpeer', id, Object.assign({ ck: p.ck, idx: int(p.idx), pub: p.sigPub, dev: device, skipped: {}, at: now() }, twins.length ? { dup: true } : {}));
            if (!twins.length) return;
            const marked = new Set([from + '|' + p.sid]);
            for (const x of twins) {
                t.put('gpeer', x.id, Object.assign(x.value, { dup: true }));
                marked.add(x.id.slice(g.id.length + 1));
            }
            for (const x of await t.list('msg', convOf(g.id) + '|')) if (x.value.ks && marked.has(x.value.ks) && !x.value.unsure) t.message(convOf(g.id), Object.assign(x.value, { unsure: true }));
        }
        /** Schlüssel, der vor der Verwaltung ankam (Gruppe oder Mitglied noch unbekannt) */
        async function parkKey(t, gid, from, device, p) {
            const id = gid + '|' + from + '|' + p.sid;
            if (await t.has('gkey', id)) return;
            const all2 = (await t.list('gkey')).sort((a, b) => a.value.at - b.value.at), mine = all2.filter(x => x.value.from === from);
            for (const x of mine.slice(0, Math.max(0, mine.length - KEYS_SENDER + 1))) t.del('gkey', x.id);
            if (mine.length < KEYS_SENDER) for (const x of all2.slice(0, Math.max(0, all2.length - KEYS_MAX + 1))) t.del('gkey', x.id);
            t.put('gkey', id, { gid, from, device, p: { sid: p.sid, ck: p.ck, idx: int(p.idx), sigPub: p.sigPub }, at: now() });
        }
        async function applyKeys(t, gid) {
            const g = await t.get('grp', gid);
            if (!g || g.left) return;
            for (const x of await t.list('gkey', gid + '|')) {
                const k = x.value;
                if (now() - k.at > PEND_MS || removed(g, k.from)) t.del('gkey', x.id);
                else if (g.members.includes(k.from)) { await addKey(t, g, k.from, k.device, k.p); t.del('gkey', x.id); }
            }
        }

        // ------------------------------------------------------------ Verwaltung empfangen (nur von bestätigten Geräten, in laufender Änderung)
        /** schon einmal miteinander geschrieben? Sonst ist eine neue Gruppe eine Einladung */
        const known = async (t, who) => (await t.list('msg', who + '|')).some(x => !x.value.sys);

        async function control(t, meta, p) {
            const gid = str(p.gid), from = meta.from, mine = from === me;
            if (!GID.test(gid)) return;
            const g = await t.get('grp', gid), cap = now() + SKEW_MS, raw = int(p.at), at = Math.min(cap, raw || now());
            if (p.op === 'sync') {
                const listed = memberList(p.members).slice(0, GMAX), name = C.cut(str(p.name), NAME_MAX);
                const modern = obj(p.gone), gone = tombs(p.gone), back = tombs(p.back), mineBack = back[me] || 0;
                if (!listed.includes(from)) return;
                if (!g) {
                    if (!listed.includes(me) || low(p.admin) !== from || (await t.list('grp')).length >= GROUPS_MAX) return;
                    const left = await t.get('gleft', gid);
                    // selbst verlassen: zurück nur durch ein Aufnehmen, das jünger ist als das beim Austritt bekannte (beides nach der Uhr
                    // der Gruppe, die eigene spielt keine Rolle); ältere Apps sagen das nicht – dann als Einladung
                    if (left && modern && !(mineBack > (left.back || 0))) return;
                    const next = { id: gid, name: name || 'Gruppe', admin: from, members: listed, created: now(), at, raw, rawDev: meta.device, gone, back, real: Object.assign({}, back), modern };
                    if (modern) next.selfBack = mineBack;
                    next.members = listed.filter(u => !removed(next, u));
                    if (!next.members.includes(me)) return;
                    if (!mine && (left ? !modern : !(await known(t, from)))) next.invite = true;
                    t.put('grp', gid, next);
                    t.del('gleft', gid);
                    // wieder dabei: ein noch nicht zugestellter eigener Austritt darf die Aufnahme nicht aufheben
                    for (const x of await t.list('gnote', gid + '|')) if (x.value.payload.op === 'leave') t.del('gnote', x.id);
                    await note(t, gid, mine ? 'created' : 'joined', [], from);
                    await applyKeys(t, gid);
                    dirty(t);
                    return;
                }
                if (g.admin !== from) return;
                if (modern) g.selfBack = Math.max(g.selfBack || 0, mineBack);
                // Veraltet: kleiner als der letzte Stand – nach der (gekürzten) Zeit, oder ungekürzt vom selben Gerät, wenn schon der letzte
                // Stand von einer neuen Version kam (deren Zeiten wachsen je Gerät immer). Liegt der gemerkte Stand in der Zukunft, der neue
                // aber nicht, wurde eine Uhr richtiggestellt oder ein Stand zurückgespielt: dann gilt der neue. Das gilt nur für Stände mit
                // Merkern – sie können keine Entfernung aufheben, auch nicht, wenn jemand einen alten Stand noch einmal zustellt
                const corrected = modern && (g.raw || 0) > cap && raw <= cap;
                const before = g.members.slice(), older = !corrected && raw < (g.raw || 0) && (at < (g.at || 0) || (modern && !!g.modern && meta.device === g.rawDev));
                g.gone = merge(g.gone || {}, gone);
                g.back = merge(g.back || {}, back);
                g.real = merge(g.real || {}, back);   // nur Zeiten, die der Ersteller selbst genannt hat
                let members;
                if (older) members = before.filter(u => !removed(g, u));   // Veraltetes: nur was es an Entfernungen weiß
                else {
                    // neue Versionen schicken ihre Aufnahmezeiten selbst mit – hier wird keine erfunden
                    if (!modern) {
                        for (const u of listed) if (!before.includes(u)) g.back[u] = Math.max(at, (g.gone[u] || 0) + 1);
                    }
                    for (const u of before) if (!listed.includes(u)) g.gone[u] = Math.max(g.gone[u] || 0, at, (g.back[u] || 0) + 1);
                    members = listed.filter(u => !removed(g, u));
                    g.name = name || g.name;
                    g.at = Math.max(at, g.at && g.at <= cap ? g.at : 0);
                    g.raw = raw;
                    g.rawDev = meta.device;
                    g.modern = modern;
                }
                const out = before.filter(u => !members.includes(u)), added = members.filter(u => !before.includes(u)), returned = g.left && members.includes(me);
                g.members = members;
                if (out.length || added.length) g.rotate = true;
                await forgetPeers(t, gid, members);
                if (!members.includes(me)) {
                    if (!g.left) await note(t, gid, 'kicked', [], from);
                    g.left = true;
                    delete g.my;
                } else if (returned) {
                    delete g.left;
                    delete g.my;
                    g.rotate = true;
                    await note(t, gid, 'joined', [], from);
                } else {
                    if (added.length) await note(t, gid, 'added', added, from);
                    if (out.length) await note(t, gid, 'removed', out, from);
                }
                t.put('grp', gid, g);
                await applyKeys(t, gid);
                // zwei eigene Geräte haben gleichzeitig geändert: den zusammengeführten Stand noch einmal verteilen
                if (mine && g.admin === me && !g.left && !sameSet(members, listed))
                    remember(t, gid, Array.from(new Set(members.concat(listed))), { op: 'sync', at: Math.max(g.at, g.raw || 0), name: g.name, admin: me, members, gone: g.gone, back: g.back });
                dirty(t);
            } else if (p.op === 'key') {
                const sid = str(p.sid);
                if (!SID.test(sid) || !b32(p.ck) || !b32(p.sigPub)) return;
                if (g ? g.left || removed(g, from) : await t.has('gleft', gid)) return;
                if (g && g.members.includes(from)) await addKey(t, g, from, meta.device, p);
                else await parkKey(t, gid, from, meta.device, p);
                dirty(t);
            } else if (p.op === 'leave') {
                if (!g || !g.members.includes(from)) return;
                // Veraltet ist ein Austritt, wenn die Person inzwischen wieder aufgenommen wurde. Verglichen werden Zeiten der Gruppe
                // („back“, wie die Person sie beim Austritt kannte) – ihre eigene Uhr spielt nur ohne diese Angabe eine Rolle
                const knew = Math.min(int(p.back), FAR), had = (g.back || {})[from] || 0;
                // ältere Versionen (ohne v) und Gruppen mit einem Ersteller auf älterem Stand: Rückfall auf die Uhr
                const sure = p.v === 2 && (g.modern || g.admin === me);
                // „jede spätere Aufnahme gewinnt“ zählt nur Zeiten des Erstellers, keine hier beim Empfang angesetzten
                const named = ((g.admin === me ? g.back : g.real) || {})[from] || 0;
                if (sure ? named > knew : Math.min(had, cap) > at) return;
                // der Austritt steht direkt nach dieser Aufnahme, nicht bei der Uhrzeit der Person: so bei allen gleich
                g.gone = merge(g.gone || {}, { [from]: Math.max(had, knew) + 1 });
                if (mine) { g.left = true; delete g.my; }
                else { g.members = g.members.filter(u => u !== from); g.rotate = true; await note(t, gid, 'left', [from], from); }
                await forgetPeers(t, gid, g.members);
                t.put('grp', gid, g);
            }
        }

        // ------------------------------------------------------------ Empfangen
        /** eine Hinweiszeile zu Wartendem bzw. Verlorenem, je Unterhaltung, Art und Absender eine mit Anzahl */
        async function hint(t, conv, act, from) {
            const key = conv + '|' + act + '|' + from, w = (await t.get('gwait', key)) || { at: now(), n: 0 };
            w.n++;
            t.put('gwait', key, w);
            await env.line(t, conv, { id: 'gw:' + act + ':' + from + ':' + w.at, kind: 'grp', act, from, who: [], text: '', n: w.n, at: w.at });
        }
        async function unhint(t, conv, act, from) {
            const key = conv + '|' + act + '|' + from, w = await t.get('gwait', key);
            if (!w) return;
            const id = 'gw:' + act + ':' + from + ':' + w.at;
            t.delMessage(conv, { id, at: w.at });
            t.put('lines', conv, ((await t.get('lines', conv)) || []).filter(x => x.id !== id));
            t.del('gwait', key);
        }
        const hintConv = async (t, gid) => ((await t.has('grp', gid)) ? convOf(gid) : 'system');

        /**
         * Eine Gruppennachricht anwenden (in laufender Änderung) → 'done' (bestätigen), 'wait' (Schlüssel, Gruppe oder Entscheidung fehlt noch:
         * zurücklegen) oder 'new' (neue Nachricht einer anderen Person). Was an der Nachricht liegt, wird als Fehlerzeile sichtbar.
         */
        async function open(t, m, env2) {
            const gid = env2.g, sid = env2.s, i = env2.i, from = m.from, conv = convOf(gid);
            const st = (env.pinOf(await t.get('pin', from), m.device) || {}).st;
            if (st !== 'ok' && st !== 'new') return 'done';   // abgelehnt oder unbekannt: nie öffnen, nie zurücklegen
            const g = await t.get('grp', gid);
            if (!g) return (await t.has('gleft', gid)) ? 'done' : 'wait';
            if (g.left || removed(g, from)) return 'done';    // auch Ausgeschiedene: nie öffnen
            if (!g.members.includes(from)) return 'wait';     // die Aufnahme ist noch unterwegs
            if (st !== 'ok') return 'wait';
            const id = gid + '|' + from + '|' + sid, peer = await t.get('gpeer', id);
            if (!peer) return 'wait';
            if ((env.pinOf(await t.get('pin', from), peer.dev) || {}).st !== 'ok' || peer.dev !== m.device) return 'done';
            const aad = aadOf(gid, sid, i), ct = C.unb64(env2.c, BODY_MAX);
            const bad = async why => { await env.line(t, conv, { id: 'err:' + m.id, from, text: 'Nachricht konnte nicht entschlüsselt werden (' + why + ').', at: Math.min(now(), int(m.at) || now()) }); return 'done'; };
            if (!ct || ct.length < 17 || !(await C.verify(peer.pub, signed(aad, ct), env2.sig))) return bad('Signatur ungültig');
            let mk;
            if (i < peer.idx) {
                if (!peer.skipped[i]) return 'done';   // schon gelesen (doppelt zugestellt)
                mk = C.unb64(peer.skipped[i], 32);
                delete peer.skipped[i];
            } else {
                if (i - peer.idx > SKIP_MAX) return bad('zu viele Nachrichten übersprungen');
                let ck = C.unb64(peer.ck, 32), next;
                for (let k = peer.idx; k < i; k++) { [mk, next] = await step(ck); peer.skipped[k] = C.b64(mk); ck = next; }
                [mk, next] = await step(ck);
                peer.ck = C.b64(next);
                peer.idx = i + 1;
                const ks = Object.keys(peer.skipped);
                for (const k of ks.slice(0, Math.max(0, ks.length - SKIP_KEEP))) delete peer.skipped[k];
            }
            const [key, iv] = await msgKeys(mk);
            let p;
            try { p = JSON.parse(C.text(await C.open(key, iv, aad, ct))); } catch (e) { return bad('beschädigt'); }
            t.put('gpeer', id, peer);
            if (!obj(p) || !TYPES.includes(p.t)) return 'done';
            // wer geschrieben hat, steht unter Signatur und Verschlüsselung; passt es nicht zum Umschlag, hat jemand Fremdes weitergereicht
            if (p.by !== undefined && low(p.by) !== from) return bad('Absender passt nicht');
            const fromMe = from === me;
            const added = await env.apply(t, conv, p, fromMe, int(m.at), from, p.by === undefined && !fromMe ? { ks: from + '|' + sid, unsure: !!peer.dup } : null);
            if (added && !fromMe && !g.invite) await env.unreadMark(t, conv);
            return added && !fromMe ? 'new' : 'done';
        }
        const shapeOk = e => obj(e) && GID.test(str(e.g)) && SID.test(str(e.s)) && Number.isSafeInteger(e.i) && e.i >= 0 && typeof e.c === 'string' && typeof e.sig === 'string';
        /** zurücklegen: je Absender begrenzt; ist alles voll, fällt das Älteste dessen weg, der am meisten liegen hat */
        /** wartet schon eine Nachricht dieses Geräts, deren Schlüssel inzwischen da ist? Dann ist sie vorher dran (sonst ginge z. B. eine
         *  Bearbeitung aus demselben Abruf ins Leere) */
        async function queued(t, m, gid) {
            for (const x of await t.list('gpend', gid + '|')) if (x.value.from === m.from && x.value.device === m.device && (await t.has('gpeer', gid + '|' + m.from + '|' + x.value.env.s))) return true;
            return false;
        }
        async function park(t, m, env2, hash, quiet) {
            const have = (await t.list('gpend')).sort((a, b) => a.value.mid - b.value.mid), by = {};
            for (const x of have) (by[x.value.from] = by[x.value.from] || []).push(x.id);
            const mine = by[m.from] || [];
            if (mine.length >= PEND_SENDER) t.del('gpend', mine[0]);
            else if (have.length >= PEND_MAX) t.del('gpend', Object.values(by).sort((a, b) => b.length - a.length)[0][0]);
            t.put('gpend', env2.g + '|' + hash, { from: m.from, device: m.device, at: m.at, mid: m.id, id: m.id, env: env2, until: now() + PEND_MS });
            if (quiet) { dirty(t); return; }
            const conv = await hintConv(t, env2.g);
            await hint(t, conv, conv === 'system' ? 'unknown' : 'wait', m.from);
        }
        /** eine Zeile aus dem Briefkasten → neue Nachricht? (in EINER Änderung mit der Prüfsumme) */
        async function receive(m, env2, hash) {
            let fresh = false;
            await store.tx(async t => {
                if (await t.seen(hash)) return;
                t.markSeen(hash);
                if (!shapeOk(env2) || !PERSON.test(m.from) || !DEV.test(m.device)) return;
                if (await queued(t, m, env2.g)) { await park(t, m, env2, hash.slice(0, 32), true); return; }
                const r = await open(t, m, env2);
                if (r === 'new') fresh = true;
                if (r === 'wait') await park(t, m, env2, hash.slice(0, 32));
            });
            return fresh;
        }
        /**
         * Zurückgelegtes noch einmal – nur wenn etwas Neues da ist (Schlüssel, Verwaltung, Entscheidung) oder zum Aufräumen einmal je Stunde.
         * Reihenfolge: Absender-Gerät, Sitzung (nach ihrem ersten Eintreffen), Zähler. → Zahl neuer Nachrichten
         */
        async function retry() {
            const trust = await store.trust(), flag = await store.get('meta', 'gdirty');
            if (!flag && trust === lastTrust && Math.abs(now() - swept) < SWEEP_MS) return 0;
            lastTrust = trust;
            swept = now();
            if (flag) await store.tx(async t => { t.del('meta', 'gdirty'); });
            const items = await store.list('gpend'), first = new Map();
            for (const x of items) { const k = x.value.device + '|' + x.value.env.s; first.set(k, Math.min(first.get(k) || Infinity, x.value.mid)); }
            const key = x => x.value.device + '|' + x.value.env.s;
            items.sort((a, b) => a.value.device.localeCompare(b.value.device) || first.get(key(a)) - first.get(key(b)) || a.value.env.i - b.value.env.i);
            let n = 0;
            for (const { id } of items) {
                await store.tx(async t => {
                    const x = await t.get('gpend', id);
                    if (!x) return;
                    const gid = x.env.g, conv = await hintConv(t, gid);
                    const settle = async () => {
                        t.del('gpend', id);
                        const rest = (await t.list('gpend', gid + '|')).some(y => y.value.from === x.from);
                        if (!rest) { await unhint(t, conv, 'wait', x.from); await unhint(t, 'system', 'unknown', x.from); }
                    };
                    if (now() > x.until) { await settle(); await hint(t, conv, 'lost', x.from); return; }
                    const r = await open(t, x, x.env);
                    if (r === 'wait') return;
                    if (r === 'new') n++;
                    await settle();
                });
            }
            return n;
        }

        return { info, all, create, manage, leave, accept, send, control, receive, retry, adopt, dropMine, stillMember, notify };
    }

    return { attach, GCONV, GMAX, NAME_MAX, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
