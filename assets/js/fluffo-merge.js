/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * Fluffogotchi – Abgleich zweier Spielstände „was neuer ist, gewinnt“ (je Haustier/Slot). Eigene Umsetzung (GhostNode).
 * Gleiche Regel wie der Server (inc/modules/watchpet.php: wp_merge/wp_shift) und die Uhr (Nexus Watch: PetSync.java) –
 * gemeinsame Testfälle: tools/tests/fixtures/watchpet_merge.json.
 *   merge(A, B): B gewinnt einen Slot nur, wenn er echt neuer ist (upd, sonst savedAt). Grabsteine in „del“, „active“ vom neueren Stand,
 *   Konflikte über „bas“ (upd des zuletzt abgeglichenen Stands). Liefert { state, conflicts: [{id, side, slot}] }.
 * Im Browser: window.FluffoMerge, in Node: module.exports.
 */
(function (root) {
    'use strict';
    const MAX_SLOTS = 6;
    const SHIFT_KEYS = ['upd', 'bas', 'last', 'hatchAt', 'nextPoop', 'born', 'created', 'diedAt'];
    const num = v => typeof v === 'number' && isFinite(v);
    const obj = v => v && typeof v === 'object' && !Array.isArray(v);
    const eff = (p, t) => (obj(p) && num(p.upd) ? p.upd : t);
    const clone = v => JSON.parse(JSON.stringify(v));
    const BAD = ['__proto__', 'constructor', 'prototype'];   // nie als Slot-Kennung (Prototyp-Verschmutzung)
    const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

    function merge(a, b) {
        a = obj(a) ? a : {}; b = obj(b) ? b : {};
        const ta = num(a.savedAt) ? a.savedAt : 0, tb = num(b.savedAt) ? b.savedAt : 0;
        const sa = obj(a.slots) ? a.slots : {}, sb = obj(b.slots) ? b.slots : {};
        const del = Object.create(null);
        [a.del, b.del].forEach(d => { if (obj(d)) Object.keys(d).forEach(id => { if (!BAD.includes(id) && num(d[id]) && (!(id in del) || d[id] > del[id])) del[id] = d[id]; }); });
        const out = clone(tb > ta ? b : a);
        const slots = Object.create(null), from = Object.create(null), conf = [];
        const ids = Object.keys(sa).concat(Object.keys(sb).filter(id => !own(sa, id)));
        ids.forEach(id => {
            if (BAD.includes(id)) return;
            const x = own(sa, id) && obj(sa[id]) ? sa[id] : null, y = own(sb, id) && obj(sb[id]) ? sb[id] : null;
            if (!x && !y) return;
            const ux = x ? eff(x, ta) : -1, uy = y ? eff(y, tb) : -1;
            let win, side, u;
            if (x && y) {
                const bas = num(y.bas) ? y.bas : -1;
                if (uy > ux) { win = y; side = 'b'; if (bas < ux) conf.push({ id, side: 'a', slot: clone(x) }); }
                else { win = x; side = 'a'; if (uy < ux && uy > bas) conf.push({ id, side: 'b', slot: clone(y) }); }
                u = side === 'a' ? ux : uy;
            } else if (x) { win = x; side = 'a'; u = ux; } else { win = y; side = 'b'; u = uy; }
            if (id in del && del[id] >= u) return;   // gelöscht und danach nicht mehr geändert
            slots[id] = clone(win); from[id] = [side, u];
        });
        let keys = Object.keys(slots);
        if (keys.length > MAX_SLOTS) {
            const order = keys.slice().sort((p, q) => (from[q][1] - from[p][1]) || (p < q ? -1 : p > q ? 1 : 0));
            order.slice(MAX_SLOTS).forEach(id => { conf.push({ id, side: from[id][0], slot: slots[id] }); delete slots[id]; });
            keys = Object.keys(slots);
        }
        let dk = Object.keys(del);
        if (dk.length > 30) { dk.sort((p, q) => del[q] - del[p]); const keep = {}; dk.slice(0, 30).forEach(k => { keep[k] = del[k]; }); Object.keys(del).forEach(k => { if (!(k in keep)) delete del[k]; }); }
        let act = tb > ta ? b.active : a.active;
        const oth = tb > ta ? a.active : b.active;
        if (typeof act !== 'string' || !own(slots, act)) act = typeof oth === 'string' && own(slots, oth) ? oth : (keys[0] !== undefined ? keys[0] : null);
        out.v = 3; out.slots = slots; out.active = act; out.savedAt = Math.max(ta, tb); out.del = del;
        return { state: out, conflicts: conf };
    }

    /** Zeitfelder um delta ms verschieben (Uhrzeit-Versatz) */
    function shift(w, delta) {
        w = clone(w);
        if (!delta) return w;
        if (num(w.savedAt) && w.savedAt > 0) w.savedAt += delta;
        if (obj(w.del)) Object.keys(w.del).forEach(k => { if (num(w.del[k])) w.del[k] += delta; });
        if (obj(w.slots)) Object.keys(w.slots).forEach(id => { const p = w.slots[id]; if (!obj(p)) return; SHIFT_KEYS.forEach(k => { if (num(p[k]) && p[k] > 0) p[k] += delta; }); });
        return w;
    }

    const api = { merge, shift, MAX_SLOTS, SHIFT_KEYS };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else root.FluffoMerge = api;
})(typeof window !== 'undefined' ? window : this);
