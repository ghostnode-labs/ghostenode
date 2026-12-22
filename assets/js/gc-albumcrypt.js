/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E6-3 – Foto-Alben im Browser. Format 2 unverändert aus VRC Nexus apps/vrc-nexus/backend/albums.js (eigener Code
 * GhostNode): Sender-Schlüssel je Mitglied und Generation, kid = HMAC(Schlüssel, „nexus-album-kid“)[0..16 Hex], Epoche aus Generation +
 * Liste nachgerechnet, Generation nie kleiner, Zufalls-pid, Schlüssel/IV = HKDF(Sender-Schlüssel, pid, „nexus-album2-<teil>|<Album>“),
 * AAD „nexus-album2|<Album>|<kid>|<pid>|<teil>“, Metadaten mit SHA-256 und Geräte-Signatur „rs“.
 * Die Bildunterschrift ist NICHT signiert (nur mit dem geteilten Sender-Schlüssel verschlüsselt) → captionProtected: false.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(require('./gc-e2ecore.js'), require('./gc-imgstrip.js')) : factory(root.GcE2ECore, root.GcImgStrip);
    if (node) module.exports = api;
    else root.GcAlbumCrypt = api;
}(typeof self !== 'undefined' ? self : this, function (C, IMG) {
    'use strict';

    const FMT = 2, MAX_KEYS = 2000, REQ_GAP = 10 * 60000, MAX_CAPTION = 500, MAX_META = 8192;
    const MAX_SEND = 200;             // Schlüssel je Chat-Nachricht: der Briefkasten nimmt 30 000 Zeichen und verwirft Größeres ohne Fehler
    const MAX_UNUSED = 600;           // nie benutzte Schlüssel je Absender-Person
    const BATCH = 20, PAUSE = 20000;   // Verteilen: höchstens 20 Nachrichten je Schub, Pause dazwischen
    const REPORT_MS = 86400000;       // größere Abweichung zwischen signierter und Server-Zeit nimmt die Webseite bei Meldungen nicht an
    const KID = /^[0-9a-f]{16}$/, PID = /^[0-9a-f]{32}$/;
    const UID = /^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/;   // gn_ = Alben mit mv = 2
    const MIMES = ['image/png', 'image/jpeg', 'image/webp'];
    const natInt = v => Number.isSafeInteger(v) && v >= 0;
    const posInt = v => Number.isSafeInteger(v) && v > 0;

    const reportPayload = (album, pid, ts, sha) => 'nexus-album-v1\n' + album + '\n' + pid + '\n' + ts + '\n' + sha;
    const aadOf = (album, kid, pid, part) => 'nexus-album2|' + album + '|' + kid + '|' + pid + '|' + part;
    const epochOf = async (album, gen, ids) => (await C.sha256hex('nexus-album-epoch|' + album + '|' + gen + '|' + ids.join(','))).slice(0, 32);
    const listHash = async ids => (await C.sha256hex(ids.join(','))).slice(0, 32);
    const key32 = k => { const b = C.unb64(k, 32); return b && b.length === 32 ? b : null; };
    async function kidOf(k) {
        const b = key32(k);
        return b ? C.hex(await C.hmac(b, C.utf8('nexus-album-kid'))).slice(0, 16) : '';
    }
    async function keysFor(k, album, pid, part) {
        const okm = await C.hkdf(key32(k), C.unhex(pid), 'nexus-album2-' + part + '|' + album, 44);
        return { key: okm.subarray(0, 32), iv: okm.subarray(32) };
    }
    async function seal(k, album, kid, pid, part, plain) {
        const x = await keysFor(k, album, pid, part);
        return C.seal(x.key, x.iv, aadOf(album, kid, pid, part), plain);
    }
    async function open(k, album, kid, pid, part, ct) {
        const x = await keysFor(k, album, pid, part);
        return C.open(x.key, x.iv, aadOf(album, kid, pid, part), ct);
    }

    /**
     * Antwort von „members“ prüfen (wie checkInfo der App): Liste in Zeichencode-Reihenfolge, Epoche nachgerechnet, Generation nie
     * kleiner als maxGen. Ändert nichts. → { ids, gen, lh }
     */
    async function checkMembers(album, info, maxGen) {
        const gen = info && info.gen;
        const raw = info && Array.isArray(info.members) ? info.members.map(m => m && m.vrc_id) : null;
        const ids = raw && raw.every(x => typeof x === 'string') ? raw.map(x => x.toLowerCase()) : null;
        if (!natInt(gen) || !ids || !ids.every(x => UID.test(x)) || ids.join(',') !== [...ids].sort().join(',')) throw new C.GcError('Album-Server: ungültige Mitgliederliste.', 'members');
        if (await epochOf(album, gen, ids) !== info.epoch) throw new C.GcError('Album-Server: Epoche passt nicht zur Mitgliederliste – zur Sicherheit wird nichts hochgeladen.', 'epoch');
        if (gen < (maxGen || 0)) throw new C.GcError('Album-Server meldet eine ältere Mitgliederliste als bekannt – zur Sicherheit wird nichts hochgeladen.', 'gen');
        return { ids, gen, lh: await listHash(ids) };
    }

    class AlbumCrypt {
        /** bridge = GcE2EBridge.create(...); deps nur für Tests: now(), random(n), pauseMs, image (Zeichenfläche fürs Aufrichten) */
        constructor(bridge, deps) {
            this.b = bridge;
            this.d = Object.assign({ now: () => Date.now(), random: C.random, pauseMs: PAUSE }, deps || {});
            this.asked = new Map();
            this.answered = new Map();
            this.flushing = new Map();   // Album → laufendes Nachreichen
            this.pids = new Map();   // Album → pid → Nummer der ältesten Zeile (Doppelte auch über mehrere Seiten hinweg)
            this.stopped = 0;
        }
        /** beim Sperren/Abmelden: Nachreichen beenden */
        clear() { this.flushing = new Map(); this.pids.clear(); this.stopped++; }
        /** währenddessen gesperrt: nichts Entschlüsseltes mehr an die Seite */
        running(run) { if (run !== this.stopped) throw new C.GcError('Chat ist gesperrt.', 'locked'); }
        hex(n) { return C.hex(this.d.random(n)); }
        attach() {
            this.b.on('akey', (from, p) => this.onKeys(from, p));
            this.b.on('akreq', (from, p) => { this.onRequest(from, p).catch(() => {}); });
        }

        async state(album) {
            const s = await this.b.load('al_' + album);
            return s && s.v === FMT && s.keys ? s : { v: FMT, keys: {}, maxGen: 0, mine: null, known: null };
        }
        /** Zustand unter Sperre ändern; fn darf nicht ins Netz und nichts senden */
        update(album, fn) {
            return this.b.lock('al-state:' + album, async () => {
                const s = await this.state(album);
                const r = await fn(s);
                await this.b.save('al_' + album, s);
                return r;
            });
        }
        /** Schlüssel merken – nur, wenn die kid kryptografisch passt; je kid genau einer */
        async addKey(s, kid, k, from, mine) {
            if (typeof kid !== 'string' || !KID.test(kid) || typeof k !== 'string' || (await kidOf(k)) !== kid) return false;
            if (Object.prototype.hasOwnProperty.call(s.keys, kid)) return false;
            s.keys[kid] = { k, from: from.toLowerCase(), at: this.d.now(), mine: !!mine };
            return true;
        }
        /** nie Benutztes je Person begrenzt; voll → zuerst unbenutzte, eigene Geräte zuletzt, dann Absender mit den meisten, dann die ältesten; eigene Sender-Schlüssel nie */
        trimKeys(s, me) {
            const unused = Object.create(null);
            for (const x of Object.keys(s.keys)) { const c = s.keys[x]; if (!c.mine && !c.used && c.from !== me) (unused[c.from] = unused[c.from] || []).push(x); }
            for (const l of Object.values(unused)) for (const x of l.sort((p, q) => s.keys[p].at - s.keys[q].at).slice(0, Math.max(0, l.length - MAX_UNUSED))) delete s.keys[x];
            const ks = Object.keys(s.keys), over = ks.length - MAX_KEYS;
            if (over <= 0) return;
            const cnt = Object.create(null);
            for (const x of ks) { const c = s.keys[x]; if (!c.mine) cnt[c.from] = (cnt[c.from] || 0) + 1; }
            const rank = c => (c.used ? 2 : 0) + (c.from === me ? 1 : 0);
            const drop = ks.filter(x => !s.keys[x].mine).sort((p, q) => { const P = s.keys[p], Q = s.keys[q]; return (rank(P) - rank(Q)) || (cnt[Q.from] - cnt[P.from]) || (P.at - Q.at); });
            for (const x of drop.slice(0, over)) delete s.keys[x];
        }
        async info(album) {
            const info = await this.b.call('albumMembers', { album });
            const s = await this.state(album);
            return Object.assign({ info }, await checkMembers(album, info, s.maxGen), { devs: C.devMap(info.members) });
        }
        /** nach bestandener Prüfung die höchste Generation merken */
        raise(s, gen) {
            if (gen < s.maxGen) throw new C.GcError('Album-Server meldet eine ältere Mitgliederliste als bekannt – zur Sicherheit wird nichts hochgeladen.', 'gen');
            s.maxGen = gen;
        }
        /** alle Schlüssel in Stücken von MAX_SEND: der neue zuerst, dann benutzte, dann die neuesten */
        parts(s, first) {
            const rest = Object.keys(s.keys).filter(x => x !== first);
            if (rest.length > MAX_SEND - 1) rest.sort((p, q) => { const P = s.keys[p], Q = s.keys[q]; return ((Q.used || Q.mine ? 1 : 0) - (P.used || P.mine ? 1 : 0)) || (Q.at - P.at); });
            const all = [first].concat(rest).map(kid => ({ kid, k: s.keys[kid].k })), out = [];
            for (let i = 0; i < all.length; i += MAX_SEND) out.push(all.slice(i, i + MAX_SEND));
            return out;
        }

        /** akey: von eigenen Geräten sofort, sonst nur von aktuellen Mitgliedern; nur zum Lesen */
        async onKeys(from, p) {
            if (typeof from !== 'string' || !p || !posInt(p.album) || !Array.isArray(p.keys) || !p.keys.length) return 0;
            from = from.toLowerCase();
            const { me } = await this.b.identity();
            let m = null;
            if (from !== me) {
                try { m = await this.info(p.album); } catch (e) { if (e && e.retry === true) throw e; return 0; }   // endgültig (kein Mitglied, Album weg) → nicht noch einmal zustellen
                if (!m.ids.includes(from)) return 0;
            }
            return this.update(p.album, async s => {
                if (m) {
                    if (m.gen < s.maxGen) return 0;
                    this.raise(s, m.gen);
                    C.noteMembers(s, m.devs, me);
                }
                let n = 0;
                for (const x of p.keys.slice(0, MAX_KEYS)) if (x && await this.addKey(s, x.kid, x.k, from, false)) n++;
                this.trimKeys(s, me);
                return n;
            });
        }
        /** akreq beantworten: nur aktuelle Mitglieder (auch eigene andere Geräte), nur die erfragten kids, je Person höchstens alle 10 Minuten */
        async onRequest(from, p) {
            if (typeof from !== 'string' || !p || !posInt(p.album) || !Array.isArray(p.kids)) return 0;
            from = from.toLowerCase();
            const album = p.album, kids = p.kids.filter(x => typeof x === 'string' && KID.test(x)).slice(0, MAX_KEYS);
            const { me } = await this.b.identity();
            const k = from + '|' + album;
            if (this.d.now() - (this.answered.get(k) || 0) < REQ_GAP || !kids.length) return 0;
            this.answered.set(k, this.d.now());
            try {
                const m = await this.info(album);
                if (!m.ids.includes(from)) return 0;
                const s = await this.update(album, x => { this.raise(x, m.gen); C.noteMembers(x, m.devs, me); return x; });
                const keys = [...new Set(kids)].slice(0, MAX_SEND).filter(x => Object.prototype.hasOwnProperty.call(s.keys, x)).map(kid => ({ kid, k: s.keys[kid].k }));
                if (!keys.length) return 0;
                await this.b.send(from, { t: 'akey', id: this.hex(8), at: this.d.now(), album, keys });
                return keys.length;
            } catch (e) { this.answered.delete(k); throw e; }   // nicht angekommen → die nächste Anfrage wieder beantworten
        }
        /** fehlende Schlüssel bei den Autor:innen erfragen, die eigenen bei den eigenen anderen Geräten (other); missing = Map kennung → Set(kid) */
        async request(album, missing, me, other) {
            const out = [];
            for (const [author, kids] of missing) {
                const k = author + '|' + album;
                if ((author === me && !other) || !UID.test(author) || this.d.now() - (this.asked.get(k) || 0) < REQ_GAP) continue;
                this.asked.set(k, this.d.now());
                try { await this.b.send(author, { t: 'akreq', id: this.hex(8), at: this.d.now(), album, kids: [...kids].slice(0, MAX_SEND) }); out.push(author); } catch (e) { /* ohne Chat */ }
            }
            return out;
        }

        /** EIGENER Sender-Schlüssel für die aktuelle Generation + Liste – sonst neu erzeugen und verteilen */
        ensure(album, force) {
            return this.b.lock('al-send:' + album, async () => {
                for (let left = 1; ; left--) {
                    const id = await this.b.identity(), r = await this.ensureOnce(album, id, force);
                    // währenddessen über ein Gerät entschieden (z. B. abgelehnt) → der eben verteilte Schlüssel gilt nicht mehr
                    if ((await this.b.identity()).trust === id.trust) return Object.assign(r, { device: id.device });
                    if (!left) throw new C.GcError('Geräte haben sich gerade geändert – bitte noch einmal hochladen.', 'trust');
                }
            });
        }
        /** ein Durchgang unter der Sende-Sperre */
        async ensureOnce(album, id, force) {
            const { me } = id;
            const { info, ids, gen, lh, devs } = await this.info(album);
            let s = await this.state(album);
            const m = s.mine;
            // auch ein geändertes Gerät (neu, abgemeldet) → neuer Schlüssel
            const dh = await listHash(info.members.map((x, i) => ids[i] + ':' + (x.devices || []).map(d => d && d.device).sort().join('+')));
            if (!force && m && m.done && Object.prototype.hasOwnProperty.call(s.keys, m.kid) && m.gen === gen && m.lh === lh && m.epoch === info.epoch && (m.dh === undefined || m.dh === dh) && (m.tr === undefined || m.tr === id.trust)) {
                const k = s.keys[m.kid].k;
                s = await this.update(album, x => { this.raise(x, gen); C.noteMembers(x, devs, me); return x; });
                const late = (m.todo || []).length ? await this.share(album, m.kid, me) : { skipped: [], held: [] };   // beim letzten Mal nicht erreicht
                return { info, kid: m.kid, k, skipped: late.skipped, held: late.held, newMembers: s.news, newDevices: late.newDevices || s.newsDev };
            }
            const k = C.b64(this.d.random(32)), kid = await kidOf(k);
            const skipped = [], todo = [];
            for (let i = 0; i < ids.length; i++) if (ids[i] !== me) ((info.members[i].devices || []).length ? todo : skipped).push(ids[i]);
            if (!todo.length && C.otherDevices(info.members, id)) todo.push(me);   // sonst bekämen die eigenen anderen Geräte nie eine Kopie
            s = await this.update(album, async x => {
                this.raise(x, gen);
                C.noteMembers(x, devs, me);
                await this.addKey(x, kid, k, me, true);
                x.mine = { kid, gen, lh, dh, tr: id.trust, epoch: info.epoch, at: this.d.now(), todo, done: false };
                this.trimKeys(x, me);
                return x;
            });
            const out = await this.share(album, kid, me);
            await this.update(album, x => { if (x.mine && x.mine.kid === kid) x.mine.done = true; });
            return { info, kid, k, skipped: skipped.concat(out.skipped), held: out.held, newMembers: s.news, newDevices: out.newDevices || s.newsDev };
        }
        /** ein Schub an die noch Vorgemerkten: neuer Schlüssel zuerst, dazu (nur zum Lesen) alle älteren. Der Rest folgt im Hintergrund – fehlt
         *  bis dahin etwas, wird es erfragt (akreq). Läuft unter der Sende-Sperre */
        async share(album, kid, me) {
            const s = await this.state(album);
            if (!s.mine || s.mine.kid !== kid) return { skipped: [], held: [], done: 0 };
            const parts = this.parts(s, kid);
            const r = await C.deliver(s.mine.todo || [], Math.max(1, Math.floor(BATCH / parts.length)), async u => {
                let to = [];
                for (const keys of parts) to = to.concat(await this.b.send(u, { t: 'akey', id: this.hex(8), at: this.d.now(), album, keys }));
                return to;
            });
            for (const k of ['skipped', 'held']) r[k] = r[k].filter(u => u !== me);
            delete r.sent[me];
            r.newDevices = await this.update(album, x => { if (x.mine && x.mine.kid === kid) x.mine.todo = r.rest; C.noteUnlisted(x, r.sent); return x.newsDev; });
            if (r.rest.length) this.flush(album);
            return r;
        }
        /** Rest im Hintergrund – nur solange Schlüssel und Mitgliederliste noch gelten */
        flush(album) {
            const stopped = this.stopped;
            C.background(this.flushing, album, this.d.pauseMs, fn => this.b.lock('al-send:' + album, fn), async () => {
                const m = stopped === this.stopped ? (await this.state(album)).mine : null;
                if (!m || !m.done || !(m.todo || []).length) return -1;
                const id = await this.b.identity();
                let now;
                try { now = await this.info(album); } catch (e) { return 0; }
                if (now.info.epoch !== m.epoch || now.lh !== m.lh || m.tr !== id.trust) return -1;   // das nächste Hochladen macht einen neuen Schlüssel
                return (await this.share(album, m.kid, id.me)).done;
            });
        }
        /** Bild bereinigen, verschlüsseln, hochladen → { id, pid, skipped, held, newMembers, newDevices, bytes } */
        async upload(album, raw, caption, retry) {
            if (!posInt(album)) throw new C.GcError('Ungültiges Album.', 'format');
            const clean = IMG.stripImage(await IMG.upright(raw, this.d.image));   // erst richtig herum drehen, dann Metadaten weg
            const { info, kid, k, device, skipped, held, newMembers, newDevices } = await this.ensure(album, !!retry);
            const pid = this.hex(16), at = this.d.now(), sha = await C.sha256hex(clean.bytes);
            const meta = { v: FMT, mime: clean.mime, size: clean.bytes.length, at, cap: C.cut(typeof caption === 'string' ? caption : '', MAX_CAPTION), sha, dev: device,
                rs: C.b64(await this.b.sign(C.utf8(reportPayload(album, pid, at, sha)))) };
            const ct = await seal(k, album, kid, pid, 'photo', clean.bytes);
            const mct = await seal(k, album, kid, pid, 'meta', C.utf8(JSON.stringify(meta)));
            try {
                const d = await this.b.call('albumPut', { album, pid, kid, epoch: info.epoch, dev: device, meta: C.b64(mct), ct });
                return { id: d.id, pid, skipped, held, newMembers, newDevices, bytes: clean.bytes.length };
            } catch (e) {
                if (!retry && /epoch/.test(String(e && e.message))) return this.upload(album, raw, caption, true);
                throw e;
            }
        }

        /** Metadaten öffnen → { meta, key } | { pending } | { broken } */
        async openMeta(s, album, row) {
            if (!row || typeof row.kid !== 'string' || !KID.test(row.kid) || typeof row.pid !== 'string' || !PID.test(row.pid)) return { broken: 'Ungültige Bild-Kennung' };
            if (!Object.prototype.hasOwnProperty.call(s.keys, row.kid)) return { pending: true };
            const key = s.keys[row.kid], ct = C.unb64(row.meta, MAX_META);
            let m;
            try { m = JSON.parse(C.text(await open(key.k, album, row.kid, row.pid, 'meta', ct))); } catch (e) { return { broken: 'Metadaten lassen sich nicht entschlüsseln' }; }
            if (!m || typeof m !== 'object' || m.v !== FMT || typeof m.sha !== 'string' || !/^[0-9a-f]{64}$/.test(m.sha)) return { broken: 'Unbekanntes Format' };
            if (m.dev !== row.device) return { broken: 'Gerät passt nicht zum Bild' };
            return { meta: m, key };
        }
        /** Anzeige-Angaben zu geöffneten Metadaten; devices = Geräte der Autorin/des Autors */
        async describe(album, row, m, devices) {
            const author = String(row.author || '').toLowerCase();
            const listed = (devices || []).find(x => x && x.device === row.device);
            let confirmed = false;
            if (typeof row.device === 'string' && KID.test(row.device) && natInt(m.at) && Math.abs(m.at - row.created * 1000) <= REPORT_MS && typeof m.rs === 'string') {
                const pub = await this.b.trustedKey(author, row.device, listed ? listed.ik_sig : '');   // nicht gelistet: der Pin gilt weiter
                confirmed = !!pub && await C.verify(pub, C.utf8(reportPayload(album, row.pid, m.at, m.sha)), m.rs);
            }
            const cap = C.received(m.cap, MAX_CAPTION);
            return {
                status: confirmed ? 'ok' : 'unconfirmed', confirmed, label: confirmed ? '' : C.UNCONFIRMED,
                mime: MIMES.includes(m.mime) ? m.mime : 'application/octet-stream', at: natInt(m.at) ? m.at : 0,
                caption: cap.value, captionTruncated: cap.truncated, captionProtected: false, captionLabel: cap.value ? C.UNPROTECTED : '',
            };
        }
        /** Bilderliste: Metadaten öffnen, Signaturen prüfen, Doppelte verwerfen, fehlende Schlüssel erfragen, neue Mitglieder melden */
        async photos(album, opts) {
            if (!posInt(album)) throw new C.GcError('Ungültiges Album.', 'format');
            const o = opts || {}, run = this.stopped;
            const self = await this.b.identity(), { me } = self;
            const [d, m] = await Promise.all([this.b.call('albumPhotos', { album, before: o.before || 0 }), this.info(album)]);
            const { info, ids, gen, devs } = m;
            await this.b.learn(d.items || []);
            const s = await this.update(album, x => { this.raise(x, gen); C.noteMembers(x, devs, me); return x; });
            if (!this.pids.has(album)) this.pids.set(album, new Map());
            const pids = this.pids.get(album);
            const names = new Map(), devices = new Map();
            info.members.forEach((x, i) => { names.set(ids[i], typeof x.name === 'string' ? x.name : ''); devices.set(ids[i], x.devices || []); });
            const missing = new Map(), used = [], seen = new Set(), done = new Map(), rows = d.items || [];
            // aufsteigend nach id prüfen (bei Doppelten zählt die ältere), Ausgabe in der Reihenfolge der Webseite
            for (const row of [...rows].sort((a, c) => a.id - c.id)) {
                const base = { id: row.id, author: String(row.author || '').toLowerCase(), created: row.created, size: row.size, confirmed: false, label: '' };
                const r = await this.openMeta(s, album, row);
                if (r.pending) {
                    if (!missing.has(base.author)) missing.set(base.author, new Set());
                    missing.get(base.author).add(row.kid);
                    done.set(row, Object.assign(base, { status: 'pending' }));
                    continue;
                }
                if (r.broken) { done.set(row, Object.assign(base, { status: 'broken', label: C.UNCONFIRMED, error: r.broken })); continue; }
                if (seen.has(row.pid) || pids.get(row.pid) < row.id) continue;   // auch unter anderer kid: die Signatur deckt nur die pid ab
                seen.add(row.pid);
                pids.set(row.pid, row.id);
                used.push(row.kid);
                done.set(row, Object.assign(base, await this.describe(album, row, r.meta, devices.get(base.author))));
            }
            const items = rows.filter(row => done.has(row)).map(row => done.get(row));
            const discarded = rows.length - items.length;
            if (used.some(k => !s.keys[k].used)) await this.update(album, x => { for (const k of used) if (x.keys[k]) x.keys[k].used = 1; });
            const asked = o.noRequest ? [] : await this.request(album, missing, me, C.otherDevices(info.members, self));
            this.running(run);
            const fresh = s.news.length || s.newsDev.length ? await this.update(album, x => C.takeNews(x)) : { newMembers: [], newDevices: [] };   // erst jetzt gelten sie als gezeigt
            return {
                album: d.album, items, discarded, more: !!d.more, next: d.next || 0, epoch: info.epoch, asked, me,
                members: ids.map(v => ({ vrc_id: v, name: names.get(v), devices: devices.get(v).length })),
                pending: (info.pending || []).filter(x => typeof x === 'string'), newMembers: fresh.newMembers.map(v => names.get(v) || v),
                newDevices: fresh.newDevices.map(v => names.get(v) || v),
            };
        }
        /** Zeile laden, Metadaten öffnen, Bild entschlüsseln, SHA-256 prüfen */
        async load(album, photo) {
            if (!posInt(album) || !posInt(photo)) throw new C.GcError('Bild nicht gefunden.', 'format');
            const run = this.stopped;
            await this.b.identity();
            const [res, m] = await Promise.all([this.b.call('albumPhoto', { album, photo }), this.info(album)]);
            const row = res && res.item;
            if (!row || row.id !== photo) throw new C.GcError('Bild nicht gefunden.', 'missing');
            const s = await this.state(album);
            const o = await this.openMeta(s, album, row);
            if (o.pending) throw new C.GcError('Schlüssel für dieses Bild fehlt noch.', 'pending');
            if (o.broken) throw new C.GcError(o.broken + '.', 'broken');
            const ct = await this.b.bin('albumGet', { album, photo });
            let body;
            try {
                if (!ct || ct.length < 17) throw new Error('kurz');
                body = await open(o.key.k, album, row.kid, row.pid, 'photo', ct);
            } catch (e) { throw new C.GcError('Bild lässt sich nicht entschlüsseln.', 'broken'); }
            if ((await C.sha256hex(body)) !== o.meta.sha) throw new C.GcError('Bild wurde verändert (Prüfsumme passt nicht).', 'broken');
            await this.b.learn([row]);
            this.running(run);
            const author = String(row.author || '').toLowerCase();
            const i = m.ids.indexOf(author);
            const devices = i >= 0 ? m.info.members[i].devices : [];
            return { row, meta: o.meta, body, devices: devices || [], view: await this.describe(album, row, o.meta, devices) };
        }
        /** ein Bild → { bytes, mime, status, confirmed, label, caption, captionProtected: false, … } */
        async image(album, photo) {
            const r = await this.load(album, photo);
            return Object.assign({ id: r.row.id, author: String(r.row.author || '').toLowerCase(), bytes: r.body }, r.view);
        }
        /** nachprüfbare Meldung: nur dieses eine Bild + Signatur; nicht nachprüfbar → nur Verweis und Begründung, nie das Bild */
        async report(album, photo, reason, category) {
            const { me } = await this.b.identity();
            const r = await this.load(album, photo);
            const who = String(r.row.author || '').toLowerCase();
            if (who === me) throw new C.GcError('Eigene Bilder kannst du nicht melden – lösche sie einfach.', 'report');
            const rs = typeof r.meta.rs === 'string' ? r.meta.rs : '', at = natInt(r.meta.at) ? r.meta.at : 0;
            const key = await this.b.deviceKey(who, r.row.device, (r.devices.find(x => x && x.device === r.row.device) || {}).ik_sig);
            const body = extra => C.reportBody(Object.assign({ album, photo, ts: at, rsig: rs, reason: C.cut(String(reason || ''), 300) }, extra), key, category);
            if (rs && (!key || await C.verify(key, C.utf8(reportPayload(album, r.row.pid, at, r.meta.sha)), rs))) {
                try { return await this.b.call('albumReport', body({ plain: C.b64(r.body) })); } catch (e) { if (!C.NOPROOF.test(String(e && e.message))) throw e; }
            }
            return C.sendUnverified(() => this.b.call('albumReport', body({ unverified: 1 })), 'Nicht bestätigt: Die Webseite kann Signatur oder Zeit dieses Bildes nicht prüfen und nimmt die Meldung nicht an. Bitte wende dich direkt an die Leitung des Albums.');
        }
        async forget(album) {
            await this.b.identity();
            this.pids.delete(album);
            await this.b.lock('al-send:' + album, () => this.b.lock('al-state:' + album, () => this.b.drop('al_' + album)));
        }
    }

    return { AlbumCrypt, checkMembers, epochOf, listHash, kidOf, reportPayload, aadOf, keysFor, seal, open, MAX_KEYS, REQ_GAP, MAX_CAPTION };
}));
