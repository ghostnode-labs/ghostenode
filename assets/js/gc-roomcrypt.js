/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E6-3 – 🔒-Kanäle im Browser. Format v1 unverändert aus VRC Nexus apps/vrc-nexus/backend/roomcrypt.js (eigener Code
 * GhostNode): Sender-Kette (HMAC 0x01 Nachricht, 0x02 weiter), Schlüssel/IV = HKDF-SHA256(Salz 32 Nullbytes, „NexusGroupMsg-v1“, 44),
 * AES-256-GCM, AAD „nexus-room|<raum>|<sitzung>|<index>“, Ed25519 der Sitzung über AAD ‖ Chiffretext, Geräte-Signatur „rs“.
 * Beim Empfang strenger als die App: Längen wie beim Senden, doppelte (Sitzung, Index) verworfen, „nicht bestätigt“ ausdrücklich.
 *
 * Zustände eines Eintrags: ok | unconfirmed (lesbar, Geräte-Signatur fehlt/falsch – IMMER anzeigen) | pending (Schlüssel fehlt:
 * „Auf diesem Gerät nicht lesbar“) | broken (abgelehnt, ohne Text) | duplicate (verworfen) | deleted
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(node ? require('./gc-e2ecore.js') : root.GcE2ECore);
    if (node) module.exports = api;
    else root.GcRoomCrypt = api;
}(typeof self !== 'undefined' ? self : this, function (C) {
    'use strict';

    const ROTATE_N = 100, ROTATE_MS = 7 * 86400000, MAX_STEPS = 2000;
    const MAX_TEXT = 4000, MAX_REF = 16, MAX_EMOJI = 8, MAX_ENV = 65536, MAX_PEERS = 500, MAX_SENDER = 100, MAX_NEW = 100, MAX_SEEN = 5000, MAX_CACHE = 2000;
    const REPORT_MS = 86400000;   // größere Abweichung zwischen signierter und Server-Zeit nimmt die Webseite bei Meldungen nicht an
    const HEX16 = /^[0-9a-f]{16}$/;
    const BATCH = 20, PAUSE = 20000, AGAIN_MS = 10 * 60000;   // Nachreichen: Schübe von 20, Pause dazwischen
    const STAFF = /\s*Die gemeldete Person gehört selbst zum Team[\s\S]*$/;
    const posInt = v => Number.isSafeInteger(v) && v > 0;
    const natInt = v => Number.isSafeInteger(v) && v >= 0;

    const aadOf = (room, sid, i) => 'nexus-room|' + room + '|' + sid + '|' + i;
    const reportPayload = async (room, mid, ts, text) => 'nexus-room-v1\n' + room + '\n' + mid + '\n' + ts + '\n' + await C.sha256hex(text);

    /** Kette ab ck0 (bei idx0) bis Index i → { key, iv } */
    async function messageKey(ck0, idx0, i) {
        let ck = C.unb64(ck0, 32);
        if (!ck || ck.length !== 32 || !natInt(idx0) || !natInt(i) || i < idx0 || i - idx0 > MAX_STEPS) throw new C.GcError('Schlüssel für diese Nachricht fehlt.', 'chain');
        for (let k = idx0; k < i; k++) ck = await C.hmac(ck, new Uint8Array([2]));
        const mk = await C.hmac(ck, new Uint8Array([1]));
        const okm = await C.hkdf(mk, new Uint8Array(32), 'NexusGroupMsg-v1', 44);
        ck.fill(0); mk.fill(0);
        return { key: okm.subarray(0, 32), iv: okm.subarray(32) };
    }

    /** Steuernachricht rkey prüfen */
    function validKey(p) {
        if (!p || typeof p !== 'object' || !posInt(p.room) || typeof p.sid !== 'string' || !HEX16.test(p.sid)) return false;
        const ck = C.unb64(p.ck, 32), pub = C.unb64(p.sigPub, 32);
        return !!ck && ck.length === 32 && !!pub && pub.length === 32 && (p.idx === undefined || natInt(p.idx));
    }

    /** Prüfsumme über Personen UND ihre Geräte: ein neues Gerät bekommt sofort eine Kette, ein entferntes die nächste nicht mehr */
    const listHash = async members => (await C.sha256hex(members.map(m => m.vrc_id.toLowerCase() + ':' + (m.devices || []).map(d => d && d.device).sort().join('+')).sort().join(','))).slice(0, 32);

    /** muss die eigene Sende-Kette erneuert werden? trust = Kennzeichen von Gerät + Geräte-Entscheidungen (Brücke) */
    function rotationDue(mine, epoch, lh, now, force, trust) {
        return !!force || !mine || !mine.done || mine.epoch !== epoch || (mine.lh !== undefined && mine.lh !== lh) || (mine.tr !== undefined && mine.tr !== trust)
            || !(mine.count < ROTATE_N) || !(now - mine.created < ROTATE_MS);
    }

    class RoomCrypt {
        /** bridge = GcE2EBridge.create(...); deps nur für Tests: now(), random(n), newSigningKey(), pauseMs, againMs */
        constructor(bridge, deps) {
            this.b = bridge;
            this.d = Object.assign({ now: () => Date.now(), random: C.random, newSigningKey: C.newSigningKey, pauseMs: PAUSE, againMs: AGAIN_MS }, deps || {});
            this.cache = new Map();   // entschlüsselte Nachrichten nur im Arbeitsspeicher (für Melden)
            this.flushing = new Map();   // Kanal → laufendes Nachreichen
            this.stopped = 0;
        }
        rid() { return C.hex(this.d.random(8)); }
        /** eingehende Sender-Schlüssel annehmen, Unterbrochenes fortsetzen */
        attach() {
            this.b.on('rkey', (from, p) => this.onKey(from, p));
            this.b.on('hello', async (from, device) => { await this.mark(from, device); this.resume().catch(() => {}); });   // erfüllt, sobald es dauerhaft vorgemerkt ist
            this.resume().catch(() => { /* gesperrt: die Seite ruft resume() nach dem Entsperren */ });
        }
        /** beim Sperren/Abmelden: Klartext aus dem Speicher, Nachreichen beenden */
        clear() { this.cache.clear(); this.flushing = new Map(); this.stopped++; }
        /** Kanäle mit eigener Sende-Kette und offene „hello“ – bleibt über das Neuladen hinweg */
        index(fn) {
            return this.b.lock('rc-index', async () => {
                const x = await this.b.load('rcsend:index'), s = x && Array.isArray(x.rooms) && x.hello ? x : { v: 1, rooms: [], hello: {} }, before = JSON.stringify(s);
                const r = await fn(s);
                if (!s.rooms.length) { if (x) await this.b.drop('rcsend:index'); } else if (JSON.stringify(s) !== before) await this.b.save('rcsend:index', s);
                return r;
            });
        }

        async readState(room) {
            const s = await this.b.load('rc_read:' + room);
            return s && s.peers ? s : { v: 1, peers: {}, seen: {} };
        }
        /** Mitglieder und Geräte merken (auch solche, die nur beim Senden kurz in der Liste standen); take = für die Anzeige abholen.
         *  sent = { person: [Geräte] }, die den Schlüssel gerade bekommen haben. → { newMembers, newDevices } */
        async note(room, info, me, take, sent) {
            return this.b.lock('rc-read:' + room, async () => {
                const s = await this.readState(room), part = () => JSON.stringify([s.known, s.knownDev, s.news, s.newsDev]), before = part();
                if (info) C.noteMembers(s, C.devMap(info.members), me);
                if (sent) C.noteUnlisted(s, sent);
                const news = take ? C.takeNews(s) : { newMembers: s.news || [], newDevices: s.newsDev || [] };
                if (part() !== before) await this.b.save('rc_read:' + room, s);
                return news;
            });
        }
        /** ersten Stand je Person + Sitzung behalten; zu viele → immer bei denen kürzen, die zu viel schicken, dort die ältesten; eigene zuletzt */
        async remember(room, key, peer, me) {
            await this.b.lock('rc-read:' + room, async () => {
                const s = await this.readState(room);
                if (s.peers[key]) return;
                s.peers[key] = peer;
                const who = x => x.slice(0, x.lastIndexOf('|')), age = (a, c) => s.peers[a].at - s.peers[c].at, from = who(key);
                if (from !== me) { const l = Object.keys(s.peers).filter(x => who(x) === from).sort(age); for (const x of l.slice(0, Math.max(0, l.length - MAX_SENDER))) delete s.peers[x]; }
                const ks = Object.keys(s.peers);
                if (ks.length > MAX_PEERS) {
                    const cnt = Object.create(null);
                    for (const x of ks) if (who(x) !== me) cnt[who(x)] = (cnt[who(x)] || 0) + 1;
                    const rank = x => cnt[who(x)] || 0;
                    for (const x of ks.sort((a, c) => (rank(c) - rank(a)) || age(a, c)).slice(0, ks.length - MAX_PEERS)) delete s.peers[x];
                }
                await this.b.save('rc_read:' + room, s);
            });
        }
        async onKey(from, p) {
            if (typeof from !== 'string' || !from || !validKey(p)) return false;
            const { me } = await this.b.identity();
            from = from.toLowerCase();
            if (from !== me) await this.limitNew(p.room, from);
            await this.remember(p.room, from + '|' + p.sid, {
                ck0: p.ck, idx0: p.idx || 0, sigPub: p.sigPub, dev: typeof p.dev === 'string' ? p.dev.slice(0, 16) : '',
                epoch: typeof p.epoch === 'string' ? p.epoch.slice(0, 32) : '', at: this.d.now(),
            }, me);
            return true;
        }
        /**
         * Schlüssel für Kanäle, die hier noch nie offen waren: je Person höchstens MAX_NEW solcher Kanäle, die ältesten fallen weg – sonst ließe
         * sich der Speicher mit erfundenen Kanälen füllen. Nicht verwerfen, wenn ich gerade kein Mitglied bin: nach der Rückkehr gilt dieselbe Kette.
         */
        async limitNew(room, from) {
            await this.b.lock('rc-new', async () => {
                if ((await this.readState(room)).known) return;
                const l = (await this.b.load('rc_new')) || [];
                if (l.some(x => x[0] === room && x[1] === from)) return;
                l.push([room, from]);
                const drop = l.filter(x => x[1] === from).slice(0, -MAX_NEW);
                for (const [r] of drop) await this.b.lock('rc-read:' + r, async () => {
                    const s = await this.readState(r);
                    if (s.known) return;
                    for (const x of Object.keys(s.peers)) if (x.startsWith(from + '|')) delete s.peers[x];
                    if (Object.keys(s.peers).length) await this.b.save('rc_read:' + r, s); else await this.b.drop('rc_read:' + r);
                });
                await this.b.save('rc_new', l.filter(x => !drop.includes(x)));
            });
        }

        async members(room) {
            const info = await this.b.call('roomMembers', { room });
            if (!info || typeof info.epoch !== 'string' || !Array.isArray(info.members) || !info.members.every(m => m && typeof m.vrc_id === 'string')) {
                throw new C.GcError('Ungültige Mitgliederliste.', 'members');
            }
            return info;
        }

        /** eigene Sende-Kette prüfen/erneuern und verteilen. Läuft unter der Sende-Sperre. Wird währenddessen über ein Gerät entschieden
         *  (z. B. abgelehnt), gilt die eben verteilte Kette nicht mehr. */
        async ensureLocked(room, id, force) {
            for (let left = 1; ; left--) {
                const r = await this.ensureOnce(room, id, force), now = await this.b.identity();
                if (r.mine.tr === undefined || r.mine.tr === now.trust) return r;
                if (!left) throw new C.GcError('Geräte haben sich gerade geändert – bitte noch einmal senden.', 'trust');
                id = now;
            }
        }
        async ensureOnce(room, id, force) {
            const info = await this.members(room);
            const name = 'rcsend:' + room;
            let mine = await this.b.load(name), key = await this.b.loadKey(name);
            const lh = await listHash(info.members);
            let news = await this.note(room, info, id.me, false);
            if (key && !rotationDue(mine, info.epoch, lh, this.d.now(), force, id.trust)) {
                const late = (mine.todo || []).length ? await this.share(room, mine, id, BATCH) : { skipped: [], held: [] };   // beim letzten Mal nicht erreicht
                return Object.assign({ id, info, mine, key, skipped: late.skipped, held: late.held }, late.news || news);
            }
            await this.index(s => { if (!s.rooms.includes(room)) s.rooms.push(room); });
            const sid = this.rid();
            const ck = C.b64(this.d.random(32));
            const pair = await this.d.newSigningKey();
            const sigPub = C.b64(pair.publicKey);
            const skipped = [], todo = [], members = [];
            for (const m of info.members) {
                const u = m.vrc_id.toLowerCase();
                if (u === id.me) continue;
                members.push(u);
                ((m.devices || []).length ? todo : skipped).push(u);
            }
            if (!todo.length && C.otherDevices(info.members, id)) todo.push(id.me);   // sonst bekämen die eigenen anderen Geräte nie eine Kopie
            mine = { sid, ck, idx: 0, count: 0, created: this.d.now(), epoch: info.epoch, lh, tr: id.trust, sigPub, ck0: ck, members, todo, done: false };
            key = pair.privateKey;
            await this.b.save(name, mine);   // zuerst „nicht fertig“: bricht es hier ab, gilt nie der alte Stand mit dem neuen Schlüssel
            await this.b.saveKey(name, key);
            await this.remember(room, id.me + '|' + sid, { ck0: ck, idx0: 0, sigPub, dev: id.device, epoch: info.epoch, at: this.d.now() }, id.me);
            const out = await this.share(room, mine, id);
            mine.done = true;   // vorher abgebrochen (Tab zu) → beim nächsten Mal neue Kette
            await this.b.save(name, mine);
            news = out.news || news;
            return Object.assign({ id, info, mine, key, skipped: skipped.concat(out.skipped), held: out.held }, news);
        }
        /** Sender-Schlüssel (Ketten-Anfang) an die noch Vorgemerkten, höchstens max. Läuft unter der Sende-Sperre; ändert mine.todo */
        async share(room, mine, id, max) {
            const base = { t: 'rkey', room, sid: mine.sid, ck: mine.ck0, idx: 0, sigPub: mine.sigPub, epoch: mine.epoch, dev: id.device };
            const r = await C.deliver(mine.todo || [], max, u => this.b.send(u, Object.assign({ id: this.rid(), at: this.d.now() }, base)));
            mine.todo = r.rest;
            await this.b.save('rcsend:' + room, mine);
            if (r.rest.length) this.flush(room);
            for (const k of ['skipped', 'held']) r[k] = r[k].filter(u => u !== id.me);
            delete r.sent[id.me];
            if (Object.values(r.sent).some(l => l.length)) r.news = await this.note(room, null, id.me, false, r.sent);
            return r;
        }
        /** Rest im Hintergrund – nur solange Kette und Mitgliederliste noch gelten */
        flush(room) {
            const stopped = this.stopped;
            C.background(this.flushing, room, this.d.pauseMs, fn => this.b.lock('rc-send:' + room, fn), async () => {
                const mine = stopped === this.stopped ? await this.b.load('rcsend:' + room) : null;
                if (!mine || !mine.done || !(mine.todo || []).length) return -1;
                const id = await this.b.identity();
                let info;
                try { info = await this.members(room); } catch (e) { return 0; }
                if (info.epoch !== mine.epoch || await listHash(info.members) !== mine.lh || mine.tr !== id.trust) return -1;   // das nächste Senden macht eine neue Kette
                return (await this.share(room, mine, id, BATCH)).done;
            });
        }
        /** Gerät einer Person hat neu begonnen: vormerken, je Gerät höchstens alle 10 Minuten. Bleibt über das Neuladen hinweg */
        async mark(who, device) {
            who = String(who || '').toLowerCase();
            const { me } = await this.b.identity(), now = this.d.now();
            if (!who) return;   // auch „ich“: ein eigenes wieder begonnenes Gerät braucht die laufenden Schlüssel
            await this.index(s => {
                for (const x of Object.keys(s.hello)) if (!s.hello[x].open && Math.abs(now - s.hello[x].at) >= this.d.againMs) delete s.hello[x];
                const x = who + '|' + (HEX16.test(device) ? device : '');
                if (!s.hello[x]) s.hello[x] = { at: now, open: 1 };
            });
        }
        /** Unterbrochenes fortsetzen (Neuladen, Entsperren): offene Vormerkungen nachreichen, dazu den laufenden Schlüssel noch einmal an alle,
         *  deren Gerät neu begonnen hat – nur wer schon Empfänger der Kette war */
        async resume() {
            const id = await this.b.identity();
            await this.b.lock('rc-resume', async () => {
                const { rooms, open } = await this.index(s => ({ rooms: s.rooms.slice(), open: Object.keys(s.hello).filter(x => s.hello[x].open).map(x => [x, s.hello[x].at]) }));
                const who = [...new Set(open.map(x => x[0].slice(0, x[0].lastIndexOf('|'))))];
                for (const room of rooms) await this.b.lock('rc-send:' + room, async () => {
                    const mine = await this.b.load('rcsend:' + room);
                    if (!mine || !mine.done) return;
                    const todo = mine.todo || [], add = who.filter(u => (u === id.me || (mine.members || []).includes(u)) && !todo.includes(u));
                    if (add.length) { mine.todo = todo.concat(add); await this.b.save('rcsend:' + room, mine); }
                    if ((mine.todo || []).length) this.flush(room);
                });
                if (open.length) await this.index(s => { for (const [x, at] of open) if (s.hello[x] && s.hello[x].at === at) delete s.hello[x].open; });
            });
        }
        async again(who, device) { await this.mark(who, device); await this.resume(); }
        async ensure(room, force) {
            if (!posInt(room)) throw new C.GcError('Ungültiger Kanal.', 'format');
            const id = await this.b.identity();
            const r = await this.b.lock('rc-send:' + room, () => this.ensureLocked(room, id, force));
            return { info: r.info, skipped: r.skipped, held: r.held, newMembers: r.newMembers, newDevices: r.newDevices };
        }

        /** Nachricht bauen und Kette weiterschalten; der neue Stand ist gespeichert, BEVOR etwas das Gerät verlässt */
        async prepare(room, body, force) {
            const before = await this.b.identity();
            return this.b.lock('rc-send:' + room, async () => {
                const { id, info, mine, key, skipped, held, newMembers, newDevices } = await this.ensureLocked(room, before, force);
                const mid = this.rid(), at = this.d.now();
                const str = v => (typeof v === 'string' ? v : '');
                const text = C.cut(str(body.text), MAX_TEXT);
                const msg = { t: ['edit', 'react'].includes(body.t) ? body.t : 'msg', mid, at, text, dev: id.device };
                if (str(body.ref)) msg.ref = C.cut(body.ref, MAX_REF);
                if (str(body.reply)) msg.reply = C.cut(body.reply, MAX_REF);
                if (str(body.emoji)) msg.emoji = C.cut(body.emoji, MAX_EMOJI);
                msg.rs = C.b64(await this.b.sign(C.utf8(await reportPayload(room, mid, at, text))));
                const i = mine.idx, aad = aadOf(room, mine.sid, i);
                const k = await messageKey(mine.ck, i, i);
                const ct = await C.seal(k.key, k.iv, aad, C.utf8(JSON.stringify(msg)));
                k.key.fill(0); k.iv.fill(0);
                const env = { v: 1, s: mine.sid, i, c: C.b64(ct), sig: C.b64(await C.sign(key, C.concat(C.utf8(aad), ct))) };
                const next = await C.hmac(C.unb64(mine.ck, 32), new Uint8Array([2]));
                await this.b.save('rcsend:' + room, Object.assign({}, mine, { ck: C.b64(next), idx: i + 1, count: mine.count + 1 }));
                return { request: { room, mid, dev: id.device, env, epoch: info.epoch }, msg, me: id.me, skipped, held, newMembers, newDevices };
            });
        }
        /** verschlüsselt senden: { t: 'msg'|'edit'|'react', text, ref, reply, emoji } → { id, mid, skipped, held, newMembers, newDevices } */
        async send(room, body, retry) {
            if (!posInt(room)) throw new C.GcError('Ungültiger Kanal.', 'format');
            const p = await this.prepare(room, body || {}, !!retry);
            try {
                const d = await this.b.call('roomSend', p.request);
                return { id: d.id, mid: p.request.mid, skipped: p.skipped, held: p.held, newMembers: p.newMembers, newDevices: p.newDevices };
            } catch (e) {
                if (!retry && /epoch/.test(String(e && e.message))) return this.send(room, body, true);   // Mitglieder gerade geändert
                throw e;
            }
        }

        /** eine Server-Zeile öffnen. state = readState(), devices = { kennung: [{device, ik_sig}] }; merkt (Sitzung, Index) in state.seen */
        async openRow(room, row, devices, state, run = this.stopped) {
            const author = String(row.author || '').toLowerCase();
            const base = { id: row.id, author, created: row.created, confirmed: false, label: '' };
            const broken = why => Object.assign(base, { status: 'broken', label: C.UNCONFIRMED, error: why });
            if (row.deleted) { this.cache.delete(room + ':' + row.id); return Object.assign(base, { status: 'deleted' }); }
            const env = row.env;
            if (!posInt(row.id)) return broken('Ungültige Nummer');
            if (!env || typeof env !== 'object' || env.v !== 1 || typeof env.s !== 'string' || !HEX16.test(env.s) || !natInt(env.i)) return broken('Unbekanntes Format');
            const slot = author + '|' + env.s;
            const peer = Object.prototype.hasOwnProperty.call(state.peers, slot) ? state.peers[slot] : null;
            if (!peer) return Object.assign(base, { status: 'pending' });
            const aad = aadOf(room, env.s, env.i), ct = C.unb64(env.c, MAX_ENV);
            if (!ct || ct.length < 17 || !(await C.verify(peer.sigPub, C.concat(C.utf8(aad), ct), env.sig))) return broken('Signatur der Sitzung ungültig');
            let p;
            try {
                const k = await messageKey(peer.ck0, peer.idx0, env.i);
                p = JSON.parse(C.text(await C.open(k.key, k.iv, aad, ct)));
            } catch (e) { return broken(e && e.code === 'chain' ? e.message : 'Nachricht lässt sich nicht entschlüsseln'); }   // nie fremde Meldungen: sie können Klartext enthalten
            if (!p || typeof p !== 'object' || typeof p.mid !== 'string' || !HEX16.test(p.mid) || p.mid !== row.mid) return broken('Nachrichten-ID passt nicht');
            if (typeof p.text !== 'string' || (p.t !== undefined && !['msg', 'edit', 'react'].includes(p.t))) return broken('Unbekanntes Format');
            const n = slot + '|' + env.i;
            if (state.seen[n] !== undefined && state.seen[n] !== row.id) return Object.assign(base, { status: 'duplicate' });
            state.seen[n] = row.id;

            let confirmed = false;
            const listed = (Object.prototype.hasOwnProperty.call(devices, author) ? devices[author] : []).find(x => x && x.device === row.device);
            // auch „nicht bestätigt“: Text über der Grenze oder Zeit weit neben der Zeile – beides sendet kein ehrliches Gerät und ließe sich nicht melden
            const sane = p.text.length <= MAX_TEXT && Math.abs(p.at - row.created * 1000) <= REPORT_MS;
            if (typeof row.device === 'string' && HEX16.test(row.device) && sane && natInt(p.at) && typeof p.rs === 'string' && (p.dev === undefined || p.dev === row.device)) {
                const pub = await this.b.trustedKey(author, row.device, listed ? listed.ik_sig : '');   // nicht gelistet: der Pin gilt weiter
                confirmed = !!pub && await C.verify(pub, C.utf8(await reportPayload(room, p.mid, p.at, p.text)), p.rs);
            }
            const shown = C.received(p.text, MAX_TEXT);
            const out = Object.assign(base, {
                status: confirmed ? 'ok' : 'unconfirmed', confirmed, label: confirmed ? '' : C.UNCONFIRMED,
                t: p.t || 'msg', mid: p.mid, at: natInt(p.at) ? p.at : 0, text: shown.value, truncated: shown.truncated,
                ref: C.received(p.ref, MAX_REF).value, reply: C.received(p.reply, MAX_REF).value, emoji: C.received(p.emoji, MAX_EMOJI).value,
            });
            if (run === this.stopped) this.cache.set(room + ':' + row.id, { id: row.id, author, t: out.t, mid: out.mid, ref: out.ref, text: C.wellFormed(p.text), ts: out.at, rsig: typeof p.rs === 'string' ? p.rs : '', device: typeof row.device === 'string' ? row.device : '' });
            if (this.cache.size > MAX_CACHE) this.cache.delete(this.cache.keys().next().value);
            return out;
        }
        /** mehrere Zeilen öffnen (aufsteigend nach id, damit bei Doppelten die ältere zählt); Doppel-Merkliste speichern */
        async openRows(room, rows, devices) {
            const run = this.stopped;
            await this.b.learn(rows.filter(x => !x.deleted));
            return this.b.lock('rc-read:' + room, async () => {
                const state = await this.readState(room);
                if (!state.seen) state.seen = {};
                const out = [], ids = new Set();
                for (const row of [...rows].sort((a, c) => a.id - c.id)) {
                    if (ids.has(row.id)) { out.push({ id: row.id, author: String(row.author || '').toLowerCase(), created: row.created, confirmed: false, label: '', status: 'duplicate' }); continue; }
                    ids.add(row.id);
                    out.push(await this.openRow(room, row, devices, state, run));
                }
                const ks = Object.keys(state.seen);
                if (ks.length > MAX_SEEN) for (const x of ks.sort((a, c) => state.seen[a] - state.seen[c]).slice(0, ks.length - MAX_SEEN)) delete state.seen[x];
                await this.b.save('rc_read:' + room, state);
                if (run !== this.stopped) throw new C.GcError('Chat ist gesperrt.', 'locked');   // währenddessen gesperrt: kein Klartext mehr an die Seite
                return out;
            });
        }
        /**
         * Verlauf holen, öffnen, Bearbeitungen/Reaktionen anwenden. rows = alle geöffneten Zeilen dieser Seite: werden mehrere Seiten angezeigt,
         * RoomCrypt.fold über alle rows zusammen aufrufen (sonst fehlt eine Bearbeitung aus der neueren Seite).
         */
        async history(room, opts) {
            if (!posInt(room)) throw new C.GcError('Ungültiger Kanal.', 'format');
            const o = opts || {}, id = await this.b.identity();
            const [h, info] = await Promise.all([this.b.call('roomHistory', { room, before: o.before || 0, quiet: o.quiet ? 1 : 0 }), this.members(room)]);
            const rows = await this.openRows(room, h.items || [], RoomCrypt.devicesOf(info));
            const news = await this.note(room, info, id.me, true);
            return {
                items: RoomCrypt.fold(rows), rows, newMembers: news.newMembers, newDevices: news.newDevices, discarded: rows.filter(r => r.status === 'duplicate').length,
                members: info.members.map(m => ({ vrc_id: m.vrc_id.toLowerCase(), devices: (m.devices || []).length })), epoch: info.epoch,
            };
        }
        static devicesOf(info) {
            const devices = Object.create(null);
            for (const m of info.members) devices[m.vrc_id.toLowerCase()] = m.devices || [];
            return devices;
        }
        /** angeheftete Nachrichten, geöffnet, neueste zuerst. Der Text ist die ursprüngliche Fassung; Bearbeitungen stehen nur im Verlauf */
        async pins(room) {
            if (!posInt(room)) throw new C.GcError('Ungültiger Kanal.', 'format');
            await this.b.identity();
            const [p, info] = await Promise.all([this.b.call('roomPins', { room }), this.members(room)]);
            return (await this.openRows(room, p.items || [], RoomCrypt.devicesOf(info))).filter(m => m.status !== 'duplicate').reverse();
        }
        /**
         * Steuernachrichten anwenden. Bearbeiten nur durch dieselbe Person; eine unbestätigte Bearbeitung macht die Nachricht unbestätigt.
         * Unbestätigte Reaktionen stehen getrennt in unconfirmedReacts.
         */
        static fold(rows) {
            const byMid = new Map(), out = [];
            for (const m of rows) {
                if (m.status === 'duplicate' || (m.t && m.t !== 'msg')) continue;
                const o = Object.assign({ reacts: Object.create(null), unconfirmedReacts: Object.create(null) }, m);
                if (m.mid && !byMid.has(m.mid)) byMid.set(m.mid, o);
                out.push(o);
            }
            for (const m of rows) {
                if (m.status === 'duplicate') continue;
                const target = m.ref ? byMid.get(m.ref) : null;
                if (!target) continue;
                if (m.t === 'edit' && target.author === m.author) {
                    Object.assign(target, { text: m.text, truncated: m.truncated, edited: m.at });
                    if (!m.confirmed) Object.assign(target, { confirmed: false, status: 'unconfirmed', label: C.UNCONFIRMED });
                }
                if (m.t === 'react' && m.emoji) {
                    const r = m.confirmed ? target.reacts : target.unconfirmedReacts;
                    const who = r[m.emoji] = r[m.emoji] || [];
                    const i = who.indexOf(m.author);
                    if (i >= 0) who.splice(i, 1); else who.push(m.author);
                    if (!who.length) delete r[m.emoji];
                }
            }
            return out;
        }
        /**
         * nachprüfbare Meldung: nur diese eine Nachricht + Signatur + öffentlicher Schlüssel des Absender-Geräts. Es zählt der angezeigte
         * Text, also die letzte Bearbeitung; signiert und geprüft wird er ganz. Passt deren Signatur nicht, geht die letzte Fassung mit
         * gültiger Signatur hinaus und der angezeigte Text steht „nicht bestätigt“ beim Grund; gibt es keine, wird mit unverified gemeldet.
         */
        async report(room, id, reason, category) {
            const first = this.cache.get(room + ':' + id);
            if (!first) throw new C.GcError('Nachricht nicht entschlüsselt – Melden geht nur mit lesbaren Nachrichten.', 'report');
            const who = first.author;
            const edits = first.t !== 'msg' ? [] : [...this.cache].filter(([k, e]) => k.startsWith(room + ':') && e.t === 'edit' && e.ref === first.mid && e.author === who).map(x => x[1]).sort((a, c) => a.id - c.id);
            const versions = [first].concat(edits), shown = versions[versions.length - 1];
            let list = [];
            try { list = ((await this.members(room)).members.find(m => m.vrc_id.toLowerCase() === who) || {}).devices || []; } catch (e) { /* ohne Liste */ }
            const keyOf = v => this.b.deviceKey(who, v.device, (list.find(x => x && x.device === v.device) || {}).ik_sig);
            const body = async (v, text, why) => C.reportBody({ room, id: v.id, text, ts: v.ts, rsig: v.rsig, reason: C.cut(why, 300) }, await keyOf(v), category);
            const why = String(reason || '');
            for (let i = versions.length - 1; i >= 0; i--) {
                const v = versions[i], key = await keyOf(v);
                // Schlüssel unbekannt: die Webseite entscheidet
                if (!v.rsig || (key && !(await C.verify(key, C.utf8(await reportPayload(room, v.mid, v.ts, v.text)), v.rsig)))) continue;
                try {
                    const note = v === shown ? '' : 'Nicht bestätigt – angezeigt wird: „' + C.cut(shown.text, 120) + '“. ';
                    const d = await this.b.call('roomReport', await body(v, v.text, note + why));
                    if (v === shown || C.AGAIN.test(String(d && d.msg))) return d;
                    return Object.assign({}, d, { msg: 'Gemeldet: die letzte Fassung mit gültiger Signatur. Der angezeigte Text steht als „nicht bestätigt“ dabei.' + ((STAFF.exec(String(d && d.msg)) || [''])[0]) });
                } catch (e) { if (!C.NOPROOF.test(String(e && e.message))) throw e; }
                break;
            }
            const req = Object.assign(await body(shown, C.received(shown.text, MAX_TEXT).value, why), { unverified: 1 });
            return C.sendUnverified(() => this.b.call('roomReport', req), 'Nicht bestätigt: Die Webseite kann Signatur oder Zeit dieser Nachricht nicht prüfen und nimmt die Meldung nicht an. Bitte wende dich direkt an das Team des Servers.');
        }
        async forget(room) {
            for (const k of [...this.cache.keys()]) if (k.startsWith(room + ':')) this.cache.delete(k);
            await this.b.identity();
            await this.index(s => { s.rooms = s.rooms.filter(x => x !== room); });
            // unter beiden Sperren (Reihenfolge wie beim Senden): sonst legt ein laufendes Senden Schlüssel wieder ab
            await this.b.lock('rc-send:' + room, () => this.b.lock('rc-read:' + room, async () => {
                await this.b.drop('rc_read:' + room);
                await this.b.drop('rcsend:' + room);
                await this.b.dropKey('rcsend:' + room);
            }));
        }
    }

    return { RoomCrypt, reportPayload, messageKey, validKey, listHash, rotationDue, aadOf, ROTATE_N, ROTATE_MS, MAX_STEPS, MAX_TEXT };
}));
