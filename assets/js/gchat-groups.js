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
 * Wird von gchat-core.js benutzt (GChatGroups.attach); vorher laden: gc-e2ecore.js.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(require('./gc-e2ecore.js')) : factory(root.GcE2ECore);
    if (node) module.exports = api; else root.GChatGroups = api;
}(typeof self !== 'undefined' ? self : this, function (C) {
    'use strict';

    const GMAX = 50, GROUPS_MAX = 200, ROTATE_N = 100, ROTATE_MS = 7 * 86400000, SKIP_MAX = 1000, SKIP_KEEP = 2000, SESSIONS_MAX = 6;
    const PEND_MAX = 300, PEND_MS = 7 * 86400000, BATCH = 50, BATCH_BYTES = 800000, NAME_MAX = 40, BODY_MAX = 30000;
    const GID = /^[0-9a-f]{16}$/, SID = GID, GCONV = /^g:[0-9a-f]{16}$/;
    const PERSON = /^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/, DEV = /^[0-9a-f]{16}$/;
    const TYPES = ['msg', 'hr', 'react', 'edit', 'del'];
    const TEXT = {
        group: 'Gruppe nicht gefunden oder verlassen.',
        member: 'Du bist nicht (mehr) Mitglied dieser Gruppe.',
        admin: 'Nur wer die Gruppe erstellt hat, kann Mitglieder ändern.',
        gname: 'Bitte einen Gruppennamen angeben.',
        gmembers: 'Mindestens eine weitere Person angeben.',
        gmax: 'Höchstens 50 Mitglieder.',
        gmany: 'Zu viele Gruppen in diesem Browser.',
        nobody: 'Nicht gesendet: Kein Mitglied hat gerade ein bestätigtes Gerät.',
    };
    const fail = code => { const e = new C.GcError(TEXT[code], code); e.retry = false; return e; };
    const obj = o => !!o && typeof o === 'object' && !Array.isArray(o);
    const str = v => (typeof v === 'string' ? v : '');
    const int = v => (Number.isSafeInteger(v) && v > 0 ? v : 0);
    const low = v => str(v).toLowerCase();
    const rid = () => C.hex(C.random(8));
    const b32 = s => { const b = C.unb64(s, 32); return !!b && b.length === 32; };
    const memberList = list => Array.from(new Set((Array.isArray(list) ? list : []).slice(0, 200).map(low).filter(x => PERSON.test(x))));

    /** Ketten- und Nachrichtenschlüssel: mk = HMAC(ck, 01), nächster ck = HMAC(ck, 02) */
    const step = ck => Promise.all([C.hmac(ck, new Uint8Array([1])), C.hmac(ck, new Uint8Array([2]))]);
    async function msgKeys(mk) {
        const o = await C.hkdf(mk, new Uint8Array(32), 'NexusGroupMsg-v1', 44);
        return [o.subarray(0, 32), o.subarray(32)];
    }
    const aadOf = (gid, sid, idx) => gid + '|' + sid + '|' + idx;
    const signed = (aad, ct) => C.concat(C.utf8(aad), ct);

    /**
     * env (aus gchat-core.js): { store, net, me, now, call, need, selfOf, lookMany, bundlesFor, seal, apply, line, unreadMark, lineConv,
     *   markUnsent, changed }
     */
    function attach(env) {
        const { store, me, now } = env;
        const convOf = gid => 'g:' + gid;
        const note = (t, gid, act, who, by) => env.line(t, convOf(gid), { id: 'grp:' + rid(), kind: 'grp', act, who: who || [], from: by || '', text: '', at: now() });

        async function group(gid) { return GID.test(str(gid)) ? store.get('grp', gid) : null; }
        async function list() { return (await store.list('grp')).map(x => x.value); }
        const clean = g => ({ id: g.id, name: g.name, admin: g.admin, members: g.members.slice(), left: !!g.left, isAdmin: g.admin === me });
        async function info(gid) { const g = await group(gid); return g ? clean(g) : null; }
        async function all() { return (await list()).map(clean); }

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
                    t.put('grp', d.id, { id: d.id, name: C.cut(str(d.name), NAME_MAX) || 'Gruppe', admin: low(d.admin), members, created: now() });
                    n++;
                }
                t.del('meta', 'groups');
            });
        }

        // ------------------------------------------------------------ an die Mitglieder verteilen
        /** Ziele = bestätigte Geräte der Personen (ohne dieses) → { seen, targets: [{ person, device, ik_sig, ik_dh, ses2 }] } */
        async function targetsOf(people) {
            const rec = await env.need(), seen = await env.lookMany(people), targets = [];
            for (const p of people) for (const d of (seen[p] ? seen[p].ok : [])) if (d.device !== rec.id) targets.push(Object.assign({ person: p }, d));
            return { seen, targets };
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
        /** eine 1:1-Steuer-Nachricht an alle bestätigten Geräte dieser Personen (eigene andere Geräte mit) → Personen ohne erreichbares Gerät */
        async function tell(gid, people, payload, extra) {
            const rec = await env.need(), who = Array.from(new Set(people.concat(me))), { seen, targets } = await targetsOf(who);
            const msg = Object.assign({ t: 'gctl', id: rid(), at: now(), gid }, payload);
            const bundles = await env.bundlesFor(seen, targets, false), reached = new Set();
            await store.tx(async t => {
                const r = await t.get('dev', 'self'), items = [];
                if (!r || r.id !== rec.id) return;
                for (const x of targets) if (await env.seal(t, r, x, msg, bundles.get(x.person + '|' + x.device), false, false, items)) reached.add(x.person);
                await queue(t, gid, items, msg);
                if (extra) await extra(t);
            });
            return who.filter(p => p !== me && !reached.has(p));
        }

        // ------------------------------------------------------------ Senden
        async function newSender(members, devices) {
            const key = await C.newSigningKey();
            return { sid: rid(), ck: C.b64(C.random(32)), idx: 0, count: 0, created: now(), pub: C.b64(key.publicKey), key: key.privateKey, members, devices: [], tried: devices };
        }
        const same = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);
        /** msg = fertige Nutzlast. local(t) = in derselben Änderung in den Verlauf. */
        async function send(gid, msg, local) {
            const g0 = await group(gid);
            if (!g0 || g0.left) throw fail('group');
            if (!g0.members.includes(me)) throw fail('member');
            const no = await blocked(), people = g0.members.filter(u => !no.has(u)), { seen, targets } = await targetsOf(people);
            const rec = await env.need(), others = targets.filter(x => x.person !== me);
            if (!others.length && people.some(u => u !== me)) throw fail('nobody');
            const keys = targets.map(x => x.person + '|' + x.device).sort(), members = g0.members.slice().sort();
            const my = g0.my;
            const fresh = !my || g0.rotate || my.count >= ROTATE_N || now() - my.created >= ROTATE_MS || !same(my.members, members) || !same(my.tried, keys);
            if (fresh) {
                const next = await newSender(members, keys), bundles = await env.bundlesFor(seen, targets, false);
                const payload = { t: 'gctl', id: rid(), at: now(), gid, op: 'key', sid: next.sid, ck: next.ck, idx: 0, sigPub: next.pub };
                await store.tx(async t => {
                    const g = await t.get('grp', gid), r = await t.get('dev', 'self'), items = [];
                    if (!g || g.left || !r || r.id !== rec.id || !same(g.members.slice().sort(), members)) throw fail('group');
                    for (const x of targets) if (await env.seal(t, r, x, payload, bundles.get(x.person + '|' + x.device), false, false, items)) next.devices.push(x.person + '|' + x.device);
                    await queue(t, gid, items, payload);
                    g.my = next;
                    delete g.rotate;
                    t.put('grp', gid, g);
                });
            }
            const conv = convOf(gid), full = Object.assign({}, msg, { conv });
            await store.tx(async t => {
                const g = await t.get('grp', gid), s = g && g.my;
                if (!s || g.left || !same(g.members.slice().sort(), members)) throw fail('group');
                const [mk, next] = await step(C.unb64(s.ck, 32)), [key, iv] = await msgKeys(mk), aad = aadOf(gid, s.sid, s.idx);
                const ct = await C.seal(key, iv, aad, C.utf8(JSON.stringify(full)));
                const body = JSON.stringify({ g: gid, s: s.sid, i: s.idx, c: C.b64(ct), sig: C.b64(await C.sign(s.key, signed(aad, ct))) });
                if (body.length > BODY_MAX) throw new C.GcError('Die Nachricht ist zu lang.', 'long');
                s.ck = C.b64(next);
                s.idx++;
                s.count++;
                t.put('grp', gid, g);
                const items = targets.filter(x => s.devices.includes(x.person + '|' + x.device)).map(x => ({ to: x.person, device: x.device, body }));
                await queue(t, gid, items, full);
                if (local) await local(t);
            });
        }
        /** beim Senden aus dem Ausgang: nur noch an Mitglieder der Gruppe */
        async function stillMember(conv, person) {
            const g = await group(conv.slice(2));
            return person === me || !!(g && !g.left && g.members.includes(person));
        }

        // ------------------------------------------------------------ Verwalten
        async function create(name, members) {
            const title = C.cut(str(name).replace(/\s+/g, ' ').trim(), NAME_MAX), others = memberList(members).filter(u => u !== me);
            if (!title) throw fail('gname');
            if (!others.length) throw fail('gmembers');
            if (others.length + 1 > GMAX) throw fail('gmax');
            if ((await list()).length >= GROUPS_MAX) throw fail('gmany');
            await env.need();
            const gid = rid(), all2 = [me].concat(others);
            await store.tx(async t => {
                t.put('grp', gid, { id: gid, name: title, admin: me, members: all2, created: now() });
                await note(t, gid, 'created', [], me);
            });
            const missed = await tell(gid, others, { op: 'sync', name: title, admin: me, members: all2 });
            return { id: gid, missed };
        }
        async function manage(gid, change) {
            const c = change || {}, g0 = await group(gid);
            if (!g0 || g0.left) throw fail('group');
            if (g0.admin !== me) throw fail('admin');
            const add = memberList(c.add).filter(u => !g0.members.includes(u)), rm = memberList(c.remove).filter(u => u !== me && g0.members.includes(u));
            const name = C.cut(str(c.name).replace(/\s+/g, ' ').trim(), NAME_MAX) || g0.name;
            const members = g0.members.filter(u => !rm.includes(u)).concat(add);
            if (members.length > GMAX) throw fail('gmax');
            await env.need();
            await store.tx(async t => {
                const g = await t.get('grp', gid);
                Object.assign(g, { name, members, rotate: true });
                t.put('grp', gid, g);
                await forgetPeers(t, gid, members);
                if (add.length) await note(t, gid, 'added', add, me);
                if (rm.length) await note(t, gid, 'removed', rm, me);
            });
            const missed = await tell(gid, Array.from(new Set(g0.members.concat(members))), { op: 'sync', name, admin: me, members });
            return { missed };
        }
        /** verlassen: melden, dann die Gruppe und ihren Verlauf hier löschen (wie die App) */
        async function leave(gid) {
            const g = await group(gid);
            if (!g) throw fail('group');
            const erase = async t => {
                t.del('grp', gid);
                await forgetPeers(t, gid, []);
                for (const x of await t.list('gpend', gid + '|')) t.del('gpend', x.id);
                const conv = convOf(gid);
                for (const x of await t.list('msg', conv + '|')) t.del('msg', x.id);
                for (const x of await t.list('mid', conv + '|')) t.del('mid', x.id);
                t.del('unread', conv);
                t.del('lines', conv);
            };
            if (g.left) await store.tx(erase);
            else await tell(gid, g.members.filter(u => u !== me), { op: 'leave' }, erase);
        }
        async function forgetPeers(t, gid, keep) {
            for (const x of await t.list('gpeer', gid + '|')) if (!keep.includes(x.id.split('|')[1])) t.del('gpeer', x.id);
        }

        // ------------------------------------------------------------ Verwaltung empfangen (nur von bestätigten Geräten, in laufender Änderung)
        async function control(t, meta, p) {
            const gid = str(p.gid), from = meta.from, mine = from === me;
            if (!GID.test(gid)) return;
            const g = await t.get('grp', gid);
            if (p.op === 'sync') {
                const members = memberList(p.members).slice(0, GMAX), name = C.cut(str(p.name), NAME_MAX);
                if (!members.includes(from)) return;
                if (!g) {
                    if (!members.includes(me) || low(p.admin) !== from || (await t.list('grp')).length >= GROUPS_MAX) return;
                    t.put('grp', gid, { id: gid, name: name || 'Gruppe', admin: from, members, created: now() });
                    await note(t, gid, mine ? 'created' : 'joined', [], from);
                    return;
                }
                if (g.admin !== from) return;
                const removed = g.members.filter(u => !members.includes(u)), added = members.filter(u => !g.members.includes(u));
                const back = g.left && members.includes(me);   // wieder aufgenommen
                g.name = name || g.name;
                g.members = members;
                if (removed.length || added.length) g.rotate = true;
                await forgetPeers(t, gid, members);
                if (!members.includes(me)) {
                    if (!g.left) await note(t, gid, 'kicked', [], from);
                    g.left = true;
                    delete g.my;
                } else {
                    if (back) { delete g.left; await note(t, gid, 'joined', [], from); }
                    else {
                        if (added.length) await note(t, gid, 'added', added, from);
                        if (removed.length) await note(t, gid, 'removed', removed, from);
                    }
                }
                t.put('grp', gid, g);
            } else if (p.op === 'key') {
                const sid = str(p.sid);
                if (!g || g.left || !g.members.includes(from) || !SID.test(sid) || !b32(p.ck) || !b32(p.sigPub)) return;
                const id = gid + '|' + from + '|' + sid;
                if (await t.has('gpeer', id)) return;
                const old = (await t.list('gpeer', gid + '|')).filter(x => x.id.startsWith(gid + '|' + from + '|')).sort((a, b) => a.value.at - b.value.at);
                for (const x of old.slice(0, Math.max(0, old.length - SESSIONS_MAX + 1))) t.del('gpeer', x.id);
                t.put('gpeer', id, { ck: p.ck, idx: int(p.idx), pub: p.sigPub, dev: meta.device, skipped: {}, at: now() });
            } else if (p.op === 'leave') {
                if (!g || !g.members.includes(from)) return;
                if (mine) g.left = true;
                else { g.members = g.members.filter(u => u !== from); g.rotate = true; await note(t, gid, 'left', [from], from); }
                if (mine) delete g.my;
                await forgetPeers(t, gid, g.members);
                t.put('grp', gid, g);
            }
        }

        // ------------------------------------------------------------ Empfangen
        /**
         * Eine Gruppennachricht anwenden (in laufender Änderung) → 'done' (bestätigen), 'wait' (Schlüssel fehlt noch: zurücklegen) oder
         * 'new' (neue Nachricht einer anderen Person). Wirft nichts, was an der Nachricht liegt – sie wird dann als Fehlerzeile sichtbar.
         */
        async function open(t, m, env2) {
            const gid = env2.g, sid = env2.s, i = env2.i, from = m.from, conv = convOf(gid);
            const g = await t.get('grp', gid);
            if (!g) return 'wait';
            if (g.left || !g.members.includes(from)) return 'done';   // auch Ausgeschiedene: nie öffnen
            const id = gid + '|' + from + '|' + sid, peer = await t.get('gpeer', id);
            if (!peer) return 'wait';
            const st = (env.pinOf(await t.get('pin', from), peer.dev) || {}).st;
            const own = from === me && peer.dev === (await t.get('dev', 'self')).id;
            if (!own && st !== 'ok') return st === 'no' ? 'done' : 'wait';
            if (peer.dev !== m.device) return 'done';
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
            const fromMe = from === me;
            const added = await env.apply(t, conv, p, fromMe, int(m.at), from);
            if (added && !fromMe) await env.unreadMark(t, conv);
            return added && !fromMe ? 'new' : 'done';
        }
        const shapeOk = e => obj(e) && GID.test(str(e.g)) && SID.test(str(e.s)) && Number.isSafeInteger(e.i) && e.i >= 0 && typeof e.c === 'string' && typeof e.sig === 'string';
        /** eine Zeile aus dem Briefkasten → neue Nachricht? (in EINER Änderung mit der Prüfsumme) */
        async function receive(m, env2, hash) {
            let fresh = false;
            await store.tx(async t => {
                if (await t.seen(hash)) return;
                t.markSeen(hash);
                if (!shapeOk(env2) || !PERSON.test(m.from) || !DEV.test(m.device)) return;
                const r = await open(t, m, env2);
                if (r === 'new') fresh = true;
                if (r !== 'wait') return;
                const have = await t.list('gpend');
                for (const x of have.sort((a, b) => a.value.at - b.value.at).slice(0, Math.max(0, have.length - PEND_MAX + 1))) t.del('gpend', x.id);
                t.put('gpend', env2.g + '|' + rid(), Object.assign({ env: env2, until: now() + PEND_MS }, m));
            });
            return fresh;
        }
        /** Zurückgelegtes noch einmal (Schlüssel inzwischen da, Gerät angenommen) → Zahl neuer Nachrichten */
        async function retry() {
            let n = 0;
            for (const { id } of await store.list('gpend')) {
                await store.tx(async t => {
                    const x = await t.get('gpend', id);
                    if (!x) return;
                    if (now() > x.until) { t.del('gpend', id); return; }
                    const r = await open(t, x, x.env);
                    if (r === 'wait') return;
                    if (r === 'new') n++;
                    t.del('gpend', id);
                });
            }
            return n;
        }

        return { info, all, create, manage, leave, send, control, receive, retry, adopt, dropMine, stillMember, tell };
    }

    return { attach, GCONV, GMAX, NAME_MAX, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
