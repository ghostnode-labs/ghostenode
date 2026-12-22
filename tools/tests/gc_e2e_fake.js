// SPDX-License-Identifier: AGPL-3.0-only
// Test-Attrappen für GhostCommunity E6-3: Schein-GnE2E (die echte Anbindung liefert E5) und eine kleine Webseite im Speicher,
// die Epochen/Generationen und Melde-Prüfung wie inc/modules/rooms.php und albums.php rechnet. Läuft in Node und im Browser.
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(node ? require('../../assets/js/gc-e2ecore.js') : root.GcE2ECore);
    if (node) module.exports = api; else root.GcE2EFake = api;
}(typeof self !== 'undefined' ? self : this, function (C) {
    'use strict';
    const S = () => globalThis.crypto.subtle;
    const PKCS8 = '302e020100300506032b657004220420';
    const importSign = pkcs8 => S().importKey('pkcs8', C.unb64(pkcs8), { name: 'Ed25519' }, false, ['sign']);

    const pins = new Map();   // Schein-Pins: jedes hier erzeugte Gerät gilt als von E5 gepinnt (Person + Kennung → Schlüssel)
    /** Gerät aus 32 Byte Startwert (Testschlüssel) oder neu */
    async function device(person, pkcs8, pub) {
        if (!pkcs8) {
            const gen = () => S().generateKey({ name: 'Ed25519' }, true, ['sign', 'verify']);
            const p = await gen().catch(gen).catch(gen);   // WebKit: seltener Aussetzer
            pkcs8 = C.b64(new Uint8Array(await S().exportKey('pkcs8', p.privateKey)));
            pub = C.b64(new Uint8Array(await S().exportKey('raw', p.publicKey)));
        }
        const id = (await C.sha256hex(C.unb64(pub))).slice(0, 16);
        pins.set(person + '|' + id, pub);
        return { person, id, pub, key: await importSign(pkcs8) };
    }

    /** Schein-GnE2E. net = Set aller Attrappen (für sendPayload) */
    function e2e(dev, net) {
        const json = new Map(), keys = new Map(), handlers = {};
        const self = {
            dev, person: dev.person, sent: [], json, keys, handlers, locked: false, fail: null, trust: 1, learned: [],
            async open() { if (self.locked) throw new C.GcError('Chat ist gesperrt.', 'locked'); return { me: dev.person, device: { id: dev.id }, trust: self.trust }; },
            async sendPayload(to, payload) {
                const why = self.fail && self.fail(to, payload);
                if (why) throw why === true ? new Error('nicht erreichbar') : why;
                const copy = JSON.stringify(payload);
                self.sent.push({ to, payload: JSON.parse(copy) });
                const reached = [];
                for (const o of net || []) {
                    if (o === self || (o.person !== to && o.person !== dev.person)) continue;
                    if (o.person === to) reached.push(o.dev.id);
                    const fn = o.handlers[payload.t];
                    if (fn) await fn(dev.person, JSON.parse(copy));
                }
                return reached;
            },
            on(t, fn) { handlers[t] = fn; },
            sign: bytes => C.sign(dev.key, bytes),
            async pinnedKey(person, id) { return pins.get(person + '|' + id) || ''; },
            async knownKey(person, id) { return pins.get(person + '|' + id) || ''; },
            async learn(person) { self.learned.push(person); },
            store: {
                async get(n) { return json.has(n) ? JSON.parse(json.get(n)) : null; },
                async put(n, v) { json.set(n, JSON.stringify(v)); },
                async del(n) { json.delete(n); },
                async getKey(n) { return keys.get(n) || null; },
                async putKey(n, k) { if (k.extractable !== false) throw new Error('auslesbarer Schlüssel gespeichert'); keys.set(n, k); },
                async delKey(n) { keys.delete(n); },
            },
        };
        if (net) net.add(self);
        return self;
    }

    /** Webseite im Speicher. world = { rooms: {id: [personen]}, albums: {id: {owner, members: []}}, devices: {person: [dev]} } */
    function server() {
        const w = { rooms: {}, albums: {}, devices: {}, msgs: [], photos: [], reports: [], calls: [], clock: () => Date.now(), tamper: null };
        const devs = p => (w.devices[p] || []).map(d => ({ device: d.id, ik_sig: d.pub }));
        const sha32 = async s => (await C.sha256hex(s)).slice(0, 32);
        const need = (list, me) => { if (!list.includes(me)) throw new Error('Nur für Mitglieder.'); };
        async function album(id) {
            const a = w.albums[id], ids = [...a.members].sort(), h = await sha32(ids.join(','));
            if (a.mhash !== h) { a.gen = (a.gen || 0) + 1; a.mhash = h; }
            return { a, ids, epoch: await sha32('nexus-album-epoch|' + id + '|' + a.gen + '|' + ids.join(',')) };
        }
        /** wie er_device_key: Schlüssel laut Geräteliste, sonst ik_sig der Meldung, wenn er zur Geräte-ID passt */
        const deviceKey = async (author, device, given) => {
            const d = (w.devices[author] || []).find(x => x.id === device);
            return d ? d.pub : given && (await C.sha256hex(C.unb64(given))).slice(0, 16) === device ? given : '';
        };
        const answer = (d, ok) => { if (!ok && !d.unverified) throw new Error('Signatur ungültig – die Meldung lässt sich nicht nachprüfen.'); w.reports.push(d); return { ok: true, verified: ok, unverified: !ok, msg: ok ? 'Gemeldet.' : 'Gemeldet – als „nicht bestätigt“.' }; };
        const roomEpoch = (id, ids) => sha32('nexus-room-epoch|' + id + '|' + ids.join(','));
        const photoOut = p => ({ id: p.id, pid: p.pid, kid: p.kid, author: p.author, device: p.device, meta: p.meta, size: p.ct.length, created: p.created });
        async function handle(me, a, d) {
            w.calls.push(a);
            if (a.startsWith('enc_')) {
                const ids = [...w.rooms[d.room]].sort();
                need(ids, me);
                if (a === 'enc_members') return { room: d.room, epoch: await roomEpoch(d.room, ids), members: ids.map(v => ({ vrc_id: v, devices: devs(v) })) };
                if (a === 'enc_send') {
                    if (d.epoch !== await roomEpoch(d.room, ids)) throw new Error('Mitglieder haben sich geändert – neue Schlüssel nötig (epoch).');
                    const row = { id: w.msgs.length + 1, room: d.room, author: me, device: d.dev, mid: d.mid, env: d.env, created: Math.floor(w.clock() / 1000), deleted: false };
                    w.msgs.push(row);
                    return { ok: true, id: row.id };
                }
                if (a === 'enc_history') return { items: JSON.parse(JSON.stringify(w.msgs.filter(m => m.room === d.room))) };
                if (a === 'enc_pins') return { encrypted: true, items: JSON.parse(JSON.stringify(w.msgs.filter(m => m.room === d.room && m.pin))) };
                if (a === 'enc_report') {
                    const m = w.msgs.find(x => x.id === d.id);
                    const ok = await C.verify(await deviceKey(m.author, m.device, d.ik_sig), C.utf8('nexus-room-v1\n' + d.room + '\n' + m.mid + '\n' + d.ts + '\n' + await C.sha256hex(d.text)), d.rsig);
                    return answer(d, ok);
                }
            }
            const x = await album(d.album);
            need(x.ids, me);
            if (a === 'album_members') return { album: d.album, gen: x.a.gen, epoch: x.epoch, owner: x.a.owner, pending: [], members: x.ids.map(v => ({ vrc_id: v, name: 'N ' + v.slice(0, 6), devices: devs(v) })) };
            if (a === 'album_put') {
                if (d.epoch !== x.epoch) throw new Error('Mitglieder haben sich geändert – neue Schlüssel nötig (epoch).');
                const p = { id: w.photos.length + 1, album: d.album, pid: d.pid, kid: d.kid, author: me, device: d.dev, meta: d.meta, ct: new Uint8Array(d.ct), created: Math.floor(w.clock() / 1000) };
                w.photos.push(p);
                return { ok: true, id: p.id };
            }
            if (a === 'album_photos') return { album: { id: d.album }, items: w.photos.filter(p => p.album === d.album).map(photoOut).reverse(), more: false, next: 0 };
            const p = w.photos.find(y => y.id === d.photo && y.album === d.album);
            if (!p) throw new Error('Bild nicht gefunden.');
            if (a === 'album_photo') return { item: photoOut(p) };
            if (a === 'album_get') return p.ct.slice();
            if (a === 'album_report') {
                const ok = !!d.plain && await C.verify(await deviceKey(p.author, p.device, d.ik_sig), C.utf8('nexus-album-v1\n' + d.album + '\n' + p.pid + '\n' + d.ts + '\n' + await C.sha256hex(C.unb64(d.plain))), d.rsig);
                return answer(d, ok);
            }
            throw new Error('Unbekannte Aktion.');
        }
        w.net = me => ({ call: (a, d) => handle(me, a, d), bin: (a, d) => handle(me, a, d) });
        return w;
    }

    return { device, e2e, server, importSign, PKCS8 };
}));
