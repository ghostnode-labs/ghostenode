#!/usr/bin/env node
// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Fluffogotchi-Spielregeln als feste Testfälle: führt assets/js/furhub-tama.js (das echte Web-Spiel) ohne Browser aus
 * (Attrappen für Seite und Bausteine, feste Uhrzeit in UTC, Math.random = 0.5) und vergleicht mit
 * tools/tests/fixtures/fluffo_rules.json. Dieselbe Datei prüft die Uhr (Nexus Watch, tools/PetCheck.java gegen Pet.java).
 *   node tools/tests/fluffo_rules.js           → prüfen
 *   node tools/tests/fluffo_rules.js --write   → erwartete Werte neu schreiben (nur nach bewusster Regeländerung; Uhr-Kopie mitziehen!)
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'assets/js/furhub-tama.js'), 'utf8');
const FIX = path.join(__dirname, 'fixtures', 'fluffo_rules.json');
const T0 = Date.UTC(2026, 11, 12, 10, 0, 0);   // Sa, 12.12.2026 10:00 UTC
const H = 3600000;

function slot(x) {
    return Object.assign({
        v: 3, name: 'Testi', born: T0 - 5 * 86400000, hatchAt: T0 - 4 * 86400000, last: T0, food: 70, fun: 60, energy: 80, clean: 75, health: 90, love: 40,
        xp: 10, level: 2, coins: 20, sleeping: false, sick: false, poops: 0, nextPoop: T0 + 3 * H, pers: 'playful', fav: 'fish', voice: 'yip',
        lookSrc: 'random', avatarSet: true, randomLook: { species: 'fox' }, images: {}, hat: null, owned: [], perm: [], inv: { treat: 3, medicine: 1 },
        bg: 'meadow', shell: '#ff8fab', log: [], stat: { boops: 0, pats: 0, hugs: 0, feeds: 0, games: 0, cleaned: 0 }, daily: 'Sat Dec 12 2026', stageSeen: 'teen',
        cfg: { diff: 'normal', hardcore: false, time: 'real', growth: 'normal', poop: true, sick: true, autosleep: false, sound: true, bubbles: true, notify: false, vacation: false },
        fx: {}, cheated: false, cheats: [], dead: false, diedAt: 0, created: T0 - 5 * 86400000, lastNotify: 0, upd: T0 - H, x_watch: { keep: 1 },
    }, x || {});
}
const cfg = x => Object.assign(slot().cfg, x);
const SCEN = [
    { name: 'Verfall 5 h normal (mit Häufchen)', slot: {}, steps: [{ dt: 5 * H, do: 'tick' }] },
    { name: 'Verfall 3 h schwer, verfressen, ohne Häufchen', slot: { pers: 'hungry', cfg: cfg({ diff: 'hard', poop: false }) }, steps: [{ dt: 3 * H, do: 'tick' }] },
    { name: 'Verfall entspannt, Kuscheltier, 8 h', slot: { perm: ['plush'], cfg: cfg({ diff: 'easy' }) }, steps: [{ dt: 8 * H, do: 'tick' }] },
    { name: 'Verfall höchstens 72 h', slot: {}, steps: [{ dt: 100 * H, do: 'tick' }] },
    { name: 'Füttern Trockenfutter', slot: {}, steps: [{ dt: 1000, do: 'feed' }] },
    { name: 'Füttern pappsatt', slot: { food: 99 }, steps: [{ dt: 1000, do: 'feed' }] },
    { name: 'Lieblingsessen aus dem Inventar', slot: { inv: { fish: 1, treat: 0 } }, steps: [{ dt: 1000, do: 'feed', arg: 'fish' }, { dt: 1000, do: 'feed', arg: 'fish' }] },
    { name: 'Stufenaufstieg beim Füttern', slot: { xp: 98, level: 2 }, steps: [{ dt: 1000, do: 'feed' }] },
    { name: 'Streicheln mit Abklingzeit (kuschelig)', slot: { pers: 'cuddly' }, steps: [{ dt: 1000, do: 'pat' }, { dt: 500, do: 'pat' }, { dt: 1300, do: 'pat' }] },
    { name: 'Boop, schnelle Boops, 25. Boop gibt Münze', slot: { stat: { boops: 23, pats: 0, hugs: 0, feeds: 0, games: 0, cleaned: 0 } }, steps: [{ dt: 1000, do: 'boop' }, { dt: 100, do: 'boop' }, { dt: 400, do: 'boop' }] },
    { name: 'Spielen (Ball) und zu müde', slot: { perm: ['ball'], energy: 30 }, steps: [{ dt: 1000, do: 'play' }, { dt: 1000, do: 'play' }] },
    { name: 'Urlaub: nichts sinkt, nur Boop', slot: { cfg: cfg({ vacation: true }) }, steps: [{ dt: 6 * H, do: 'tick' }, { dt: 1000, do: 'pat' }, { dt: 1000, do: 'boop' }] },
    { name: 'Hardcore: Tod bei Vernachlässigung', slot: { health: 10, food: 5, clean: 10, poops: 3, cfg: cfg({ hardcore: true }) }, steps: [{ dt: 20 * H, do: 'tick' }, { dt: 1000, do: 'feed' }] },
    { name: 'Krank bei schlechter Gesundheit', slot: { health: 32, food: 15 }, steps: [{ dt: 2 * H, do: 'tick' }] },
    { name: 'Ei: Boop wärmt', slot: { hatchAt: T0 + 60000, stageSeen: 'egg' }, steps: [{ dt: 1000, do: 'boop' }, { dt: 1000, do: 'feed' }] },
    { name: 'Ei schlüpft', slot: { hatchAt: T0 + 60000, stageSeen: 'egg', born: T0, created: T0 }, steps: [{ dt: 2 * 60000, do: 'tick' }] },
    { name: 'Schlafen: Streicheln geht nicht, Energie steigt, wecken', slot: { energy: 50, perm: ['bed'] }, steps: [{ dt: 1000, do: 'sleep' }, { dt: 2 * H, do: 'pat' }, { dt: 1000, do: 'sleep' }] },
    { name: 'Ausgeschlafen wacht von selbst auf', slot: { energy: 90, sleeping: true }, steps: [{ dt: 2 * H, do: 'tick' }] },
    { name: 'Auto-Schlaf nachts (23 Uhr UTC)', slot: { energy: 70, cfg: cfg({ autosleep: true }) }, steps: [{ dt: 13 * H, do: 'tick' }] },
    { name: 'Pause-Modus: Abwesenheit zählt nicht', slot: { cfg: cfg({ time: 'pause' }) }, steps: [{ dt: 5 * H, do: 'tick' }, { dt: 60000, do: 'tick' }] },
    { name: 'Täglicher Bonus beim Start', slot: { daily: 'Fri Dec 11 2026' }, steps: [] },
    { name: 'Kein Bonus im Ei', slot: { daily: 'Fri Dec 11 2026', hatchAt: T0 + 60000, stageSeen: 'egg' }, steps: [] },
    { name: 'Wachstum schnell: erwachsen', slot: { hatchAt: T0 - 2 * 86400000, stageSeen: 'child', cfg: cfg({ growth: 'fast' }) }, steps: [{ dt: 1000, do: 'tick' }] },
    { name: 'Unsterblich-Cheat hält Werte ≥ 25', slot: { food: 30, fun: 26, fx: { immortal: true } }, steps: [{ dt: 10 * H, do: 'tick' }] },
];

function run(sc) {
    let clock = T0;
    class FD extends Date { constructor(...a) { if (a.length) super(...a); else super(clock); } static now() { return clock; } }
    const M = Object.create(Math); M.random = () => 0.5;
    let saved = null;
    const W0 = { v: 3, active: 's1', savedAt: T0 - H, slots: { s1: slot(JSON.parse(JSON.stringify(sc.slot))) } };
    const el = { classList: Object.assign([], { add() {}, remove() {}, toggle() {} }), style: { setProperty() {} }, getBoundingClientRect: () => ({ left: 0, top: 0, width: 100, height: 100 }), querySelector: () => null, appendChild() {}, set innerHTML(v) {}, set className(v) {}, offsetWidth: 1 };
    const K = {
        FH: { me: null }, $: q => (q === '#tamaPet' ? el : null), $$: () => [], esc: x => String(x), rnd: a => a[0], clamp: (v, a, b) => Math.min(b, Math.max(a, v)),
        store: { get: (k, d) => (k === 'tama3' ? JSON.parse(JSON.stringify(W0)) : d), set: (k, v) => { if (k === 'tama3') saved = v; } },
        toast() {}, confetti() {}, floatText() {}, unlock() {}, react() {}, boopCount() {}, sfx: {}, face: () => '', emoSlots() {}, randomLook: () => ({ species: 'fox' }),
        genName: () => 'Testi Tier', api: async () => ({}), download() {}, INIT: {}, SHOW: {}, currentLook: () => null,
    };
    const ctx = { window: { FHK: K, addEventListener() {} }, document: { addEventListener() {}, hidden: false, createElement: () => ({}) }, Date: FD, Math: M,
        setTimeout: () => 0, clearTimeout() {}, setInterval: () => 0, scrollX: 0, scrollY: 0, console, JSON, Object, Array, String, Number, Promise };
    vm.runInNewContext(SRC, ctx, { filename: 'furhub-tama.js' });
    const R = K.tamaRules;
    R.boot();
    for (const st of sc.steps) { clock += st.dt; if (st.do === 'tick') R.tick(); else R.act(st.do, st.arg); }
    const p = JSON.parse(JSON.stringify(R.state().slots.s1));
    delete p.log;
    return { end: clock, slot: p };
}

const out = { t0: T0, note: 'Erzeugt von tools/tests/fluffo_rules.js aus assets/js/furhub-tama.js (TZ=UTC, Math.random = 0.5). Vergleich ohne „log“, Zahlen auf 1e-6.', cases: SCEN.map(sc => {
    const r = run(sc);
    return { name: sc.name, start: { v: 3, active: 's1', savedAt: T0 - H, slots: { s1: slot(JSON.parse(JSON.stringify(sc.slot))) } }, steps: sc.steps, end: r.end, expect: r.slot };
}) };
if (process.env.TZ !== 'UTC') { console.error('Bitte mit TZ=UTC ausführen.'); process.exit(2); }
if (process.argv.includes('--write')) { fs.writeFileSync(FIX, JSON.stringify(out, null, 1) + '\n'); console.log('✔ ' + out.cases.length + ' Fälle → ' + path.relative(ROOT, FIX)); process.exit(0); }
const canon = v => Array.isArray(v) ? v.map(canon) : v && typeof v === 'object' ? Object.fromEntries(Object.keys(v).sort().map(k => [k, canon(v[k])])) : typeof v === 'number' ? Math.round(v * 1e6) / 1e6 : v;
const old = JSON.parse(fs.readFileSync(FIX, 'utf8'));
let bad = 0;
out.cases.forEach((c, i) => {
    const ok = old.cases[i] && JSON.stringify(canon(old.cases[i].expect)) === JSON.stringify(canon(c.expect)) && JSON.stringify(canon(old.cases[i].start)) === JSON.stringify(canon(c.start));
    console.log((ok ? 'ok   ' : 'FAIL ') + c.name);
    if (!ok) bad++;
});
if (old.cases.length !== out.cases.length) { console.log('FAIL Anzahl der Fälle'); bad++; }
console.log(bad ? '✘ ' + bad + ' Fälle weichen ab' : '✔ ' + out.cases.length + ' Spielregel-Fälle = Web-Spiel');
process.exit(bad ? 1 : 0);
