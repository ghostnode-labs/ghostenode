/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B5 – Vertrauensliste des verschlüsselten Browser-Chats: an welche Geräte gesendet und von welchen etwas angenommen wird,
 * Geräte-Zertifikate, Sicherheitsnummer und das Zurückgehaltene noch nicht entschiedener Geräte. Eigene Umsetzung; Regeln wie VRC Nexus
 * apps/vrc-nexus/backend/chattrust.js (eigener Code GhostNode). Vorher laden: gc-e2ecore.js, gchat-proto.js.
 *
 * Alle ändernden Funktionen bekommen die laufende Änderung „t“ von GChatStore.tx: Entscheidung, „trust“ und das Freigeben des Zurückgehaltenen
 * stehen so in EINER Transaktion.
 *
 * Ablagen:
 *   pin      Person → { v: 1, verified, dev: { <Geräte-ID>: { ik_sig, ik_dh, st: 'ok'|'new'|'no', how: 'tofu'|'cert'|'pair'|'user'|'rev', at, by? } } }
 *            NUR Vertrauensdaten (jede Änderung ändert „trust“). Dieses Format gehört so in die Sicherung (B6) und in die Kopplung (B8).
 *   info     Person → { changed, why: ''|'cert', warn: { <Geräte-ID>: 'new'|'no'|'bad'|'nokey'|'cert'|'added' }, ses2: {}, created: {}, listed: [] }
 *   held     „Person|Gerät|Nummer“ → { at, from_at, mid, p }      heldinfo „Person|Gerät“ → { n, bytes, dropped, next, at }
 *
 * Geräte-Zertifikat: Ed25519-Signatur eines schon bestätigten Geräts DESSELBEN Kontos über
 *   "nexus-devcert-v1" ‖ 0x00 ‖ u8(Länge uid) ‖ uid (klein) ‖ ik_sig Aussteller ‖ ik_sig neu ‖ ik_dh neu ‖ at (u64 BE, ms)
 * (gleich der Prüfung des Servers in inc/modules/nexuschat_core.php). Drahtform: { by, sig, at }.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(node ? require('./gc-e2ecore.js') : root.GcE2ECore, node ? require('./gchat-proto.js') : root.GChatProto);
    if (node) module.exports = api; else root.GChatTrust = api;
}(typeof self !== 'undefined' ? self : this, function (C, P) {
    'use strict';

    const LIST_MAX = 32, PIN_MAX = 64, HELD_MAX = 200, HELD_BYTES = 262144, HELD_DEVS = 50, HELD_MS = 30 * 86400000, REV_MAX = 20;
    const DEV = /^[0-9a-f]{16}$/;
    const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
    const key32 = s => { const b = C.unb64(s, 32); return b && b.length === 32 ? b : null; };
    const same = (a, b) => { const x = key32(a), y = key32(b); return !!x && !!y && x.every((v, i) => v === y[i]); };
    const emptyPin = () => ({ v: 1, verified: false, dev: {} });
    const emptyInfo = () => ({ changed: false, why: '', warn: {}, ses2: {}, created: {}, listed: [] });
    const pinOf = (rec, id) => (rec && rec.dev && DEV.test(id) && own(rec.dev, id) ? rec.dev[id] : null);
    const pad = n => String(n).padStart(12, '0');

    // ---------------------------------------------------------------- Zertifikat
    function certData(uid, issuerSig, newSig, newDh, at) {
        const u = C.utf8(String(uid).toLowerCase()), a = key32(issuerSig), b = key32(newSig), c = key32(newDh);
        if (!u.length || u.length > 255 || !a || !b || !c || !Number.isSafeInteger(at) || at <= 0) throw new C.GcError('Geräte-Zertifikat ungültig.', 'cert');
        const t = new Uint8Array(8);
        new DataView(t.buffer).setBigUint64(0, BigInt(at));
        return C.concat(C.utf8('nexus-devcert-v1'), new Uint8Array([0]), new Uint8Array([u.length]), u, a, b, c, t);
    }
    /** signFn(bytes) → Signatur des ausstellenden Geräts. by = dessen Geräte-ID → { by, sig, at } */
    async function makeCert(signFn, by, uid, issuerSig, device, at) {
        return { by, sig: C.b64(await signFn(certData(uid, issuerSig, device.ik_sig, device.ik_dh, at))), at };
    }
    /** cert = { by, sig, at } für das Gerät { ik_sig, ik_dh }, Aussteller-Schlüssel issuerSig */
    async function verifyCert(uid, issuerSig, device, cert) {
        if (!cert || typeof cert !== 'object' || typeof cert.sig !== 'string') return false;
        let data;
        try { data = certData(uid, issuerSig, device.ik_sig, device.ik_dh, cert.at); } catch (e) { return false; }
        return C.verify(issuerSig, data, cert.sig);
    }

    // ---------------------------------------------------------------- Geräteliste prüfen und pinnen (Tabelle 5.6)
    /**
     * @param ctx { me, self: { id, ik_sig }, person, list (Antwort „devices“, ungeprüft), now }
     * → Geräte, an die gesendet werden darf: [{ device, ik_sig, ik_dh, ses2 }]
     */
    async function assess(t, ctx) {
        const { me, self, person, now } = ctx, mine = person === me;
        const had0 = await t.get('pin', person), rec = had0 || emptyPin(), info = (await t.get('info', person)) || emptyInfo();
        const before = JSON.stringify(rec), had = Object.keys(rec.dev).length > 0, warn = {}, valid = [], seen = new Set(), listed = [];
        for (const d of (Array.isArray(ctx.list) ? ctx.list : []).slice(0, LIST_MAX)) {
            const id = d && typeof d.device === 'string' && DEV.test(d.device) ? d.device : '';
            if (!id || seen.has(id) || (mine && id === self.id)) continue;
            seen.add(id);
            listed.push(id);
            // ID ≠ Prüfsumme, Signatur bindet ik_dh nicht an ik_sig, anderer Schlüssel als gemerkt, „mein“ Gerät bei jemand anderem → nie
            if (id === self.id || !key32(d.ik_sig) || (await P.deviceId(d.ik_sig)) !== id) { warn[id] = 'bad'; continue; }
            if (!d.spk) { warn[id] = 'nokey'; continue; }
            if (!(await P.verifySpk(d))) { warn[id] = 'bad'; continue; }
            const p = pinOf(rec, id);
            if (p && (!same(p.ik_sig, d.ik_sig) || (p.ik_dh && !same(p.ik_dh, d.ik_dh)))) { warn[id] = 'bad'; continue; }
            valid.push(d);
        }
        // ein Gerät gehört immer zu genau einem Konto. Widerrufe („rev“) sind kein Besitz-Anspruch: sonst könnte ein Kontakt mit „devrev“ fremde
        // Geräte für alle anderen sperren
        if (valid.some(d => !pinOf(rec, d.device))) {
            const others = (await t.list('pin')).filter(x => x.id !== person);
            for (let i = valid.length - 1; i >= 0; i--) {
                const d = valid[i];
                const claimed = x => { const q = pinOf(x.value, d.device); return !!q && q.how !== 'rev'; };
                if (!pinOf(rec, d.device) && others.some(claimed)) { warn[d.device] = 'bad'; valid.splice(i, 1); }
            }
        }
        const pinNew = (d, st, how, by) => {
            rec.dev[d.device] = Object.assign({ ik_sig: d.ik_sig, ik_dh: d.ik_dh, st, how, at: now }, by ? { by } : {});
        };
        // Zertifikate: nur von einem schon bestätigten Gerät derselben Person; Ketten in mehreren Runden. Eine eigene Entscheidung
        // der Person („user“, „rev“) oder ein „nein“ hebt kein Zertifikat auf.
        const certified = new Set();
        for (let again = true; again;) {
            again = false;
            for (const d of valid) {
                const p = pinOf(rec, d.device), c = d.cert;
                if (certified.has(d.device) || (p && !(p.st === 'new' && p.how === 'tofu')) || !c || typeof c.by !== 'string' || c.by === d.device) continue;
                const issuer = mine && c.by === self.id ? { ik_sig: self.ik_sig, st: 'ok' } : pinOf(rec, c.by);
                if (!issuer || issuer.st !== 'ok' || !(await verifyCert(person, issuer.ik_sig, d, c))) continue;
                pinNew(d, 'ok', 'cert', c.by);
                certified.add(d.device);
                again = true;
            }
        }
        for (const d of valid) {
            if (pinOf(rec, d.device)) continue;
            const st = mine || rec.verified ? 'new' : 'ok';
            pinNew(d, st, 'tofu');
            if (st === 'ok' && had) { info.changed = true; info.why = ''; warn[d.device] = 'added'; }
        }
        const ok = [];
        for (const d of valid) {
            const p = rec.dev[d.device];
            if (!p.ik_dh) p.ik_dh = d.ik_dh;
            info.ses2[d.device] = Array.isArray(d.protos) && d.protos.includes('nexus-ses2');
            info.created[d.device] = Number.isSafeInteger(d.created) ? d.created : 0;
            if (p.st === 'ok') {
                ok.push({ device: d.device, ik_sig: p.ik_sig, ik_dh: p.ik_dh, ses2: info.ses2[d.device] });
                if (certified.has(d.device)) { warn[d.device] = 'cert'; if (had && !mine) { info.changed = true; info.why = 'cert'; } }
                else if ((info.warn[d.device] === 'cert' || info.warn[d.device] === 'added') && !warn[d.device]) warn[d.device] = info.warn[d.device];
            } else warn[d.device] = p.st;
        }
        // zu viele gemerkte Geräte: nicht mehr gelistete fallen weg, zuerst unentschiedene, dann die ältesten. Nie Abgelehntes und nie, was die
        // Person selbst entschieden hat: sonst könnte der Server beides mit erfundenen Geräten hinausdrängen
        const extra = Object.keys(rec.dev).length - PIN_MAX;
        if (extra > 0) {
            const firm = p => p.st === 'no' || p.how === 'user', rank = p => (p.st === 'new' ? 0 : 1);
            const gone = Object.keys(rec.dev).filter(id => !seen.has(id) && !firm(rec.dev[id]))
                .sort((a, b) => rank(rec.dev[a]) - rank(rec.dev[b]) || rec.dev[a].at - rec.dev[b].at).slice(0, extra);
            for (const id of gone) { delete rec.dev[id]; delete info.ses2[id]; delete info.created[id]; }
        }
        info.warn = warn;
        info.listed = listed;
        if (JSON.stringify(rec) !== before && (had0 || Object.keys(rec.dev).length)) t.put('pin', person, rec);
        t.put('info', person, info);
        return ok;
    }

    // ---------------------------------------------------------------- Entscheidungen der Person
    /** was ein abgelehntes Gerät bestätigt hat, wartet wieder auf eine Entscheidung (auch weiter in der Kette) */
    function distrust(rec, id, now) {
        for (const [k, q] of Object.entries(rec.dev)) {
            if (q.how === 'cert' && q.by === id && q.st === 'ok') { q.st = 'new'; q.how = 'user'; if (now) q.at = now; distrust(rec, k, now); }
        }
    }
    /** on: annehmen („Annehmen“, „Das bin ich“), sonst ablehnen. War das Gerät abgelehnt, bekommt es danach ein „hello“ */
    async function decide(t, ctx) {
        const { me, person, device, on, now } = ctx, rec = await t.get('pin', person), p = pinOf(rec, device);
        if (!p) throw new C.GcError('Gerät nicht gefunden.', 'device');
        const was = p.st, info = (await t.get('info', person)) || emptyInfo();
        p.st = on ? 'ok' : 'no';
        p.how = 'user';
        if (now) p.at = now;   // die spätere Entscheidung zählt, wenn zwei Stände zusammenkommen (mergePin)
        if (on) delete info.warn[device];
        else { info.warn[device] = 'no'; distrust(rec, device, now); }
        // angenommen, aber die (neue) Sicherheitsnummer ist noch nicht verglichen
        if (on && person !== me && was !== 'ok' && rec.verified) { rec.verified = false; info.changed = true; info.why = ''; }
        t.put('pin', person, rec);
        t.put('info', person, info);
        if (on && was === 'no') await t.hello(person, device);
    }
    /**
     * Sicherheitsnummer verglichen: gilt genau für die Geräte, die dabei angezeigt wurden (ctx.shown) – alle anderen warten wieder auf eine
     * Entscheidung. on = false: Haken entfernen. Ohne angezeigte Geräte gibt es nichts zu bestätigen.
     */
    async function verify(t, ctx) {
        const { person, on, shown, now } = ctx;
        if (on && !(Array.isArray(shown) && shown.length)) throw new C.GcError('Ohne Sicherheitsnummer gibt es nichts zu bestätigen.', 'args');
        const rec = (await t.get('pin', person)) || emptyPin(), info = (await t.get('info', person)) || emptyInfo();
        rec.verified = !!on;
        info.changed = false;
        info.why = '';
        if (on) {
            for (const [id, p] of Object.entries(rec.dev)) {
                if (shown.includes(id)) { if (p.st === 'new') { p.st = 'ok'; p.how = 'user'; if (now) p.at = now; delete info.warn[id]; } }
                else if (p.st === 'ok') { p.st = 'new'; p.how = 'user'; if (now) p.at = now; info.warn[id] = 'new'; }
            }
        }
        t.put('pin', person, rec);
        t.put('info', person, info);
    }
    /** „devrev“ eines bestätigten Geräts der Person: diese Geräte nicht mehr beliefern (nimmt nur Vertrauen weg) */
    async function revoke(t, ctx) {
        const { person, keys, now, self } = ctx, rec = (await t.get('pin', person)) || emptyPin();
        let changed = false, unseen = Object.values(rec.dev).filter(p => p.how === 'rev' && !p.ik_dh).length;
        for (const k of (Array.isArray(keys) ? keys : []).slice(0, REV_MAX)) {
            if (!key32(k)) continue;
            const id = await P.deviceId(k), p = pinOf(rec, id);
            // eigene Grenze für nie gesehene Geräte: eine mit erfundenen Geräten gefüllte Liste darf keinen Widerruf verhindern
            if (id === self.id || (p && p.st === 'no') || (!p && unseen >= PIN_MAX)) continue;
            if (!p) unseen++;
            rec.dev[id] = Object.assign(p || { ik_sig: k, ik_dh: '' }, { st: 'no', how: 'rev', at: now });
            distrust(rec, id, now);
            changed = true;
        }
        if (changed) t.put('pin', person, rec);
    }
    /** Hinweis auf geänderte Schlüssel ausblenden (am Vertrauen ändert sich nichts) */
    async function dismiss(t, person) {
        const info = await t.get('info', person);
        if (info) { info.changed = false; info.why = ''; for (const [k, v] of Object.entries(info.warn)) if (v === 'cert' || v === 'added') delete info.warn[k]; t.put('info', person, info); }
    }
    /** Warnung zu einem Gerät setzen/löschen (Paket passt nicht: 'bad', kein Paket: 'nokey') */
    async function mark(t, person, device, why) {
        const info = (await t.get('info', person)) || emptyInfo();
        if ((info.warn[device] || '') === why) return;
        if (why) info.warn[device] = why; else delete info.warn[device];
        t.put('info', person, info);
    }

    // ---------------------------------------------------------------- Zurückgehaltenes noch nicht entschiedener Geräte
    async function dropHeld(t, group) {
        for (const x of await t.list('held', group.slice(0, group.indexOf('|') + 1))) if (x.id.startsWith(group + '|')) t.del('held', x.id);
        t.del('heldinfo', group);
    }
    /** ctx: { person, device, now }, entry: { p (Nutzlast), from_at, mid }. Zahl und Größe je Gerät begrenzt; was wegfällt, wird gezählt */
    async function hold(t, ctx, entry) {
        const { person, device, now } = ctx, group = person + '|' + device;
        let h = await t.get('heldinfo', group);
        if (!h) {
            const all = await t.list('heldinfo');
            for (const x of all.sort((a, b) => a.value.at - b.value.at).slice(0, Math.max(0, all.length - HELD_DEVS + 1))) await dropHeld(t, x.id);
            h = { n: 0, bytes: 0, dropped: 0, next: 0, at: now };
        }
        const size = JSON.stringify(entry.p).length;
        if (size > HELD_BYTES) h.dropped++;
        else {
            if (h.n + 1 > HELD_MAX || h.bytes + size > HELD_BYTES) {
                const old = (await t.list('held', person + '|')).filter(x => x.id.startsWith(group + '|'));
                while (old.length && (h.n + 1 > HELD_MAX || h.bytes + size > HELD_BYTES)) {
                    const x = old.shift();
                    t.del('held', x.id);
                    h.n--; h.bytes -= x.value.size; h.dropped++;
                }
            }
            t.put('held', group + '|' + pad(++h.next), Object.assign({ at: now, size }, entry));
            h.n++;
            h.bytes += size;
        }
        t.put('heldinfo', group, h);
    }
    /**
     * In derselben Änderung wie eine Entscheidung rufen: Zurückgehaltenes jetzt bestätigter Geräte an apply(t, { person, device }, eintrag)
     * geben, das abgelehnter Geräte verwerfen, Altes (30 Tage) auch. → Zahl der freigegebenen. Ein einzelner unbrauchbarer Eintrag darf die
     * Entscheidung nie verhindern: apply schreibt erst, wenn alles geprüft ist, sein Fehler zählt nur für diesen Eintrag (außer: Speicher).
     */
    async function release(t, now, apply) {
        let n = 0;
        for (const { id } of await t.list('heldinfo')) {
            const i = id.lastIndexOf('|'), person = id.slice(0, i), device = id.slice(i + 1), p = pinOf(await t.get('pin', person), device);
            const items = (await t.list('held', person + '|')).filter(x => x.id.startsWith(id + '|'));
            if (p && p.st === 'ok') {
                for (const x of items) {
                    if (now - x.value.at >= HELD_MS) continue;
                    try { await apply(t, { person, device }, x.value); n++; } catch (e) { if (e && e.retry) throw e; }
                }
                await dropHeld(t, id);
            } else if ((p && p.st === 'no') || items.every(x => now - x.value.at >= HELD_MS)) await dropHeld(t, id);
        }
        return n;
    }

    // ---------------------------------------------------------------- Sicherung und Kopplung (B6, B8)
    /** bestätigte Geräte einer Vertrauensliste { Person: pin } → [{ person, device }]; self = { me, device } wird ausgelassen */
    function helloTargets(pins, self) {
        const out = [], s = self || {};
        for (const [person, rec] of Object.entries(pins || {})) {
            for (const device of Object.keys((rec && rec.dev) || {})) {
                const p = pinOf(rec, device);
                if (p && p.st === 'ok' && p.ik_dh && !(person === s.me && device === s.device)) out.push({ person, device });
            }
        }
        return out;
    }
    /**
     * Zwei Stände derselben Person zusammenführen (eingespielte Sicherung, gleichzeitige Änderung), nie großzügiger als einer davon:
     * je Gerät zählt die spätere eigene Entscheidung (auch ein Widerruf), ohne eine solche der strengere Stand. „verifiziert“ bleibt nur, wenn
     * alle bestätigten Geräte auf einer verglichenen Seite schon bestätigt waren; nur gemerkte („tofu“) warten dann auf eine Entscheidung.
     */
    function mergePin(local, saved) {
        const sides = [local, saved].filter(x => x && x.dev), out = emptyPin(), firm = p => p.how === 'user' || p.how === 'rev', strict = { no: 2, new: 1, ok: 0 };
        for (const id of new Set(sides.flatMap(x => Object.keys(x.dev)))) {
            const [a, b] = sides.map(x => pinOf(x, id)).filter(p => p && key32(p.ik_sig) && own(strict, p.st));
            if (!a) continue;
            let p = a;
            if (b) {
                if (!same(a.ik_sig, b.ik_sig) || (a.ik_dh && b.ik_dh && !same(a.ik_dh, b.ik_dh))) p = Object.assign({}, a, { st: 'no', how: 'rev' });
                else if (firm(a) !== firm(b)) p = firm(a) ? a : b;
                else if (firm(a) && a.at !== b.at) p = b.at > a.at ? b : a;
                else if (strict[b.st] > strict[a.st]) p = b;
            }
            out.dev[id] = Object.assign({}, p, { ik_dh: p.ik_dh || (b && b.ik_dh) || a.ik_dh || '' });
        }
        for (const [id, p] of Object.entries(out.dev)) if (p.st === 'no') distrust(out, id);
        const checked = sides.filter(x => x.verified), known = id => checked.some(x => (pinOf(x, id) || {}).st === 'ok');
        if (checked.length) {
            for (const [id, p] of Object.entries(out.dev)) if (p.st === 'ok' && p.how === 'tofu' && !known(id)) p.st = 'new';
            out.verified = Object.entries(out.dev).every(([id, p]) => p.st !== 'ok' || known(id));
        }
        return out;
    }

    // ---------------------------------------------------------------- Lesen
    /** store = GChatStore-Instanz. → Hinweise [{ device, why, st, how, created, held, dropped }] */
    async function notices(store, person) {
        const info = (await store.get('info', person)) || emptyInfo(), rec = (await store.get('pin', person)) || emptyPin(), warn = Object.assign({}, info.warn), held = {};
        for (const x of await store.list('heldinfo', person + '|')) {
            const d = x.id.slice(x.id.lastIndexOf('|') + 1), p = pinOf(rec, d);
            held[d] = x.value;
            if (!warn[d] && p && p.st === 'new') warn[d] = 'new';   // nicht mehr gelistet, aber noch zu entscheiden
        }
        return Object.entries(warn).map(([device, why]) => {
            const p = pinOf(rec, device) || {}, h = held[device] || { n: 0, dropped: 0 };
            return { device, why, st: p.st || '', how: p.how || '', created: info.created[device] || 0, held: h.n, dropped: h.dropped };
        });
    }
    /** Tor für GChatStore.setGate: was aus dem Eingang zugestellt werden darf */
    const gate = store => async (from, device) => {
        const p = pinOf(await store.get('pin', from), device);
        return p && p.st === 'ok' ? 'ok' : p && p.st === 'no' ? 'drop' : 'hold';
    };
    /**
     * Sicherheitsnummer wie in der App: alle gelisteten Geräte der Gegenseite, von den eigenen nur die bestätigten und dieses (mit seinem
     * eigenen Schlüssel). → { number: '' | 60 Ziffern, wait: eigene Geräte unentschieden, shown: Geräte-IDs, verified, changed, why }
     */
    async function safety(store, ctx) {
        const { me, self, person, list, ownList } = ctx;
        const rec = (await store.get('pin', person)) || emptyPin(), mineRec = (await store.get('pin', me)) || emptyPin(), info = (await store.get('info', person)) || emptyInfo();
        const theirs = (Array.isArray(list) ? list : []).filter(d => d && DEV.test(d.device)), ids = theirs.map(d => d.device);
        const others = (Array.isArray(ownList) ? ownList : []).filter(d => d && d.device !== self.id);
        const wait = others.some(d => { const p = pinOf(mineRec, d.device); return !!p && p.st === 'new'; });
        const ownKeys = others.map(d => pinOf(mineRec, d.device)).filter(p => p && p.st === 'ok').map(p => p.ik_sig).concat([self.ik_sig]);
        const bad = ids.some(id => info.warn[id] === 'bad' || info.warn[id] === 'nokey' || !pinOf(rec, id));
        const number = theirs.length && !bad && !wait ? await P.safetyNumber(ownKeys, theirs.map(d => d.ik_sig)) : '';
        return { number, wait, shown: ids, verified: !!rec.verified, changed: !!info.changed, why: info.why };
    }

    return {
        LIST_MAX, PIN_MAX, HELD_MAX, HELD_BYTES, HELD_DEVS, HELD_MS, pinOf, certData, makeCert, verifyCert,
        helloTargets, mergePin, assess, decide, verify, revoke, dismiss, mark, hold, release, notices, gate, safety,
    };
}));
