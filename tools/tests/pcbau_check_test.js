// SPDX-License-Identifier: AGPL-3.0-only
// GhostBuild: Prüfregeln (assets/js/pcbau-check.js) – je Regel passt / passt nicht / unbekannt, dazu echte Komplett-Setups aus den Daten.
//   node tools/tests/pcbau_check_test.js
'use strict';
const path = require('path');
const wurzel = path.resolve(__dirname, '../..');
const C = require(path.join(wurzel, 'assets/js/pcbau-check.js'));

let n = 0, fehler = 0;
function t(ok, name) { n++; if (!ok) fehler++; console.log((ok ? 'ok   ' : 'FAIL ') + name); }
const stufe = (s, key) => (C.pruefe(s).checks.find(c => c.key === key) || {}).stufe;
/** Regel: Grund-Setup, je Stufe eine Änderung; undefined = die Regel darf nicht erscheinen */
function regel(key, faelle) { for (const [soll, s] of faelle) { const ist = stufe(s, key); t(ist === soll, `${key}: ${soll || 'keine Meldung'} (bekommen: ${ist})`); } }

const cpu = { i: 'c1', s: 'AM5', y: 2023, ma: 'Zen 4', tdp: 120, ppt: 162, ig: 'Radeon', rt: ['DDR5'], rm: 128, k: 0 };
const mb = { i: 'm1', s: 'AM5', y: 2024, cs: 'AMD B850', ff: 'ATX', rt: 'DDR5', sl: 4, rm: 192, m2: [[[60, 80], 5, 0], [[80], 4, 0]], sa: 4, cp: [8, 8] };
const kit = { i: 'r1', rt: 'DDR5', gb: 32, q: 2, m: 16, so: 0, ecc: 0, reg: 0 };
const gpu = { i: 'g1', len: 304, sw: 2.5, ew: 2, tdp: 300, pc: [0, 0, 0, 1], o: { hdmi: 1, dp: 3 } };
const kuehler = { i: 'k1', s: ['AM4', 'AM5', 'LGA 1700'], w: 0, ht: 157, fl: 0 };
const geh = { i: 'h1', ff: 'ATX Mid Tower', mb: ['ATX', 'Micro ATX', 'Mini-ITX'], gl: 360, ch: 170, pf: ['ATX'], pl: 220, sl: 7, b2: 2, b3: 2 };
const psu = { i: 'p1', w: 850, ff: 'ATX', len: 160, eps: 2, p8: 4, hp: 1 };
const m2 = { i: 's1', gb: 2000, st: 'SSD', ff: 'M.2-2280', if: 'M.2 PCIe 4.0 x4' };
const hdd = { i: 's2', gb: 4000, st: 'HDD', ff: '3.5"', if: 'SATA 6.0 Gb/s' };
const R = x => [{ t: x, q: 1 }];
const o = (a, b) => Object.assign({}, a, b);
const ohne = (a, ...k) => { const x = o(a); k.forEach(f => delete x[f]); return x; };

regel('sockel', [['passt', { cpu, mb }], ['nicht', { cpu, mb: o(mb, { s: 'AM4' }) }], ['unbekannt', { cpu, mb: ohne(mb, 's') }],
    ['nicht', { cpu, mb: o(mb, { s: 'Integrated Atom' }) }], ['passt', { cpu: o(cpu, { s: 'LGA 2011-3' }), mb: o(mb, { s: '2 x LGA 2011-3 Narrow' }) }],
    ['nicht', { cpu: { s: 'LGA 1151', ma: 'Coffee Lake' }, mb: { s: 'LGA 1151', cs: 'Intel Z270' } }],
    ['nicht', { cpu: { s: 'LGA 1151', ma: 'Skylake' }, mb: { s: 'LGA 1151', cs: 'Intel Z390' } }],
    ['unbekannt', { cpu: { s: 'LGA 1151' }, mb: { s: 'LGA 1151', cs: 'Intel Z390' } }]]);
regel('bios', [['hinweis', { cpu: o(cpu, { y: 2025 }), mb }], ['hinweis', { cpu: o(cpu, { ma: 'Zen 5' }), mb: ohne(o(mb, { cs: 'AMD B650' }), 'y') }], [undefined, { cpu, mb }]]);
regel('ramtyp', [['passt', { mb, ram: R(kit) }], ['nicht', { mb, ram: R(o(kit, { rt: 'DDR4' })) }], ['unbekannt', { mb, ram: R(ohne(kit, 'rt')) }]]);
regel('ramzahl', [['passt', { mb, ram: [{ t: kit, q: 2 }] }], ['nicht', { mb, ram: [{ t: kit, q: 3 }] }], ['unbekannt', { mb: ohne(mb, 'sl'), ram: R(kit) }], ['unbekannt', { mb, ram: R(ohne(kit, 'q')) }]]);
regel('rammax', [['passt', { mb, ram: R(kit) }], ['nicht', { mb: o(mb, { rm: 16 }), ram: R(kit) }], ['unbekannt', { mb: ohne(mb, 'rm'), ram: R(kit) }]]);
regel('ramcpu', [['passt', { cpu, ram: R(kit) }], ['nicht', { cpu, ram: R(o(kit, { rt: 'DDR4' })) }], ['unbekannt', { cpu: ohne(cpu, 'rt'), ram: R(kit) }]]);
regel('rammaxcpu', [['hinweis', { cpu: o(cpu, { rm: 16 }), ram: R(kit) }], [undefined, { cpu, ram: R(kit) }]]);
regel('sodimm', [['nicht', { mb, ram: R(o(kit, { so: 1 })) }], ['unbekannt', { mb: o(mb, { ff: 'Mini-ITX' }), ram: R(o(kit, { so: 1 })) }], ['unbekannt', { mb, ram: R(ohne(kit, 'so')) }], [undefined, { mb, ram: R(kit) }]]);
regel('reg', [['nicht', { cpu, ram: R(o(kit, { reg: 1 })) }], [undefined, { cpu, ram: R(kit) }]]);
regel('rammix', [['hinweis', { ram: [{ t: kit, q: 1 }, { t: o(kit, { i: 'r2', sp: 5600 }), q: 1 }] }], [undefined, { ram: [{ t: kit, q: 2 }] }]]);
regel('ramkanal', [['hinweis', { ram: R(o(kit, { q: 1 })) }], [undefined, { ram: R(kit) }]]);
regel('format', [['passt', { mb, case: geh }], ['nicht', { mb, case: o(geh, { mb: ['Mini-ITX'] }) }], ['unbekannt', { mb, case: ohne(geh, 'mb') }], ['unbekannt', { mb: ohne(mb, 'ff'), case: geh }]]);
regel('gpulaenge', [['passt', { gpu, case: geh }], ['nicht', { gpu, case: o(geh, { gl: 280 }) }], ['unbekannt', { gpu, case: ohne(geh, 'gl') }], ['hinweis', { gpu, case: o(geh, { gl: 308 }) }]]);
regel('gpuslots', [['passt', { gpu, case: geh }], ['nicht', { gpu, case: o(geh, { sl: 2 }) }], ['unbekannt', { gpu: ohne(gpu, 'sw'), case: geh }], ['nicht', { gpu: ohne(gpu, 'sw'), case: o(geh, { sl: 1 }) }], ['unbekannt', { gpu: ohne(gpu, 'sw', 'ew'), case: geh }]]);
regel('radgpu', [['hinweis', { gpu, case: geh, cooler: o(kuehler, { w: 1, rad: 360 }) }], [undefined, { gpu, case: geh, cooler: kuehler }]]);
regel('kuehlersockel', [['passt', { cpu, cooler: kuehler }], ['nicht', { cpu, cooler: o(kuehler, { s: ['LGA 1700'] }) }], ['unbekannt', { cpu, cooler: ohne(kuehler, 's') }],
    ['unbekannt', { cpu, cooler: o(kuehler, { s: ['AM4'] }) }], ['passt', { cpu: o(cpu, { s: 'LGA 2011-3' }), cooler: o(kuehler, { s: ['LGA 2011'] }) }]]);
regel('kuehlung', [['hinweis', { cpu, cooler: o(kuehler, { ht: 70 }) }], ['hinweis', { cpu, cooler: o(kuehler, { fl: 1 }) }], [undefined, { cpu, cooler: kuehler }]]);
regel('ohnekuehler', [['hinweis', { cpu }], ['unbekannt', { cpu: ohne(cpu, 'k') }], [undefined, { cpu: o(cpu, { k: 1 }) }]]);
regel('kuehlerhoehe', [['passt', { cooler: kuehler, case: geh }], ['nicht', { cooler: kuehler, case: o(geh, { ch: 150 }) }], ['unbekannt', { cooler: kuehler, case: ohne(geh, 'ch') }],
    ['unbekannt', { cooler: ohne(kuehler, 'ht'), case: geh }], ['unbekannt', { cooler: ohne(kuehler, 'w'), case: geh }], ['hinweis', { cooler: kuehler, case: o(geh, { ch: 158 }) }]]);
regel('radiator', [['unbekannt', { cooler: o(kuehler, { w: 1, rad: 240 }), case: geh }], [undefined, { cooler: kuehler, case: geh }]]);
regel('radklein', [['hinweis', { cooler: o(kuehler, { w: 1, rad: 280 }), case: o(geh, { ff: 'Mini ITX Tower' }) }], [undefined, { cooler: o(kuehler, { w: 1, rad: 240 }), case: geh }]]);
regel('ntformat', [['passt', { psu, case: geh }], ['nicht', { psu, case: o(geh, { pf: ['SFX'] }) }], ['unbekannt', { psu, case: ohne(geh, 'pf') }], ['hinweis', { psu: o(psu, { ff: 'SFX' }), case: geh }]]);
regel('ntlaenge', [['passt', { psu, case: geh }], ['nicht', { psu, case: o(geh, { pl: 140 }) }], ['unbekannt', { psu, case: ohne(geh, 'pl') }]]);
regel('ntdabei', [['hinweis', { psu, case: o(geh, { ps: 500 }) }], [undefined, { psu, case: geh }]]);
regel('leistung', [['passt', { psu, cpu, gpu }], ['nicht', { psu: o(psu, { w: 400 }), cpu, gpu }], ['unbekannt', { psu: ohne(psu, 'w'), cpu, gpu }],
    ['unbekannt', { psu, cpu, gpu: ohne(gpu, 'tdp') }], ['hinweis', { psu: o(psu, { w: 600 }), cpu, gpu }]]);
regel('eps', [['passt', { psu, mb }], ['nicht', { psu: o(psu, { eps: 0 }), mb }], ['unbekannt', { psu: ohne(psu, 'eps'), mb }], ['unbekannt', { psu, mb: ohne(mb, 'cp') }], ['hinweis', { psu: o(psu, { eps: 1 }), mb }]]);
regel('pcie', [['passt', { psu, gpu }], ['nicht', { psu: o(psu, { p8: 1 }), gpu: o(gpu, { pc: [0, 2, 0, 0] }) }], ['unbekannt', { psu: ohne(psu, 'p8'), gpu: o(gpu, { pc: [0, 2, 0, 0] }) }],
    ['unbekannt', { psu, gpu: ohne(gpu, 'pc') }], ['unbekannt', { psu, gpu: o(gpu, { pc: [0, 0, 0, 0] }) }], ['hinweis', { psu: o(psu, { hp: 0 }), gpu }], ['nicht', { psu: o(psu, { hp: 0, p8: 1 }), gpu }], ['unbekannt', { psu: ohne(psu, 'hp'), gpu }]]);
regel('m2', [['passt', { mb, ssd: [{ t: m2, q: 2 }] }], ['nicht', { mb, ssd: [{ t: m2, q: 3 }] }], ['nicht', { mb, ssd: R(o(m2, { ff: 'M.2-22110' })) }], ['unbekannt', { mb: ohne(mb, 'm2'), ssd: R(m2) }],
    ['unbekannt', { mb: o(mb, { m2: [[[], 4, 0]] }), ssd: R(m2) }],
    // die kurze SSD weicht in den einzigen Platz aus, der sie noch nimmt
    ['passt', { mb, ssd: [{ t: o(m2, { ff: 'M.2-2280' }), q: 1 }, { t: o(m2, { i: 's3', ff: 'M.2-2260' }), q: 1 }] }]]);
regel('m2sata', [['unbekannt', { mb, ssd: R(o(m2, { if: 'M.2 SATA' })) }], [undefined, { mb, ssd: R(m2) }]]);
regel('m2gen', [['hinweis', { mb: o(mb, { m2: [[[80], 3, 0]] }), ssd: R(m2) }], [undefined, { mb, ssd: R(m2) }]]);
regel('sata', [['passt', { mb, ssd: R(hdd) }], ['nicht', { mb: o(mb, { sa: 2 }), ssd: [{ t: hdd, q: 3 }] }], ['unbekannt', { mb: ohne(mb, 'sa'), ssd: R(hdd) }]]);
regel('schacht', [['passt', { case: geh, ssd: R(hdd) }], ['nicht', { case: geh, ssd: [{ t: hdd, q: 3 }] }], ['unbekannt', { case: ohne(geh, 'b3'), ssd: R(hdd) }], ['hinweis', { case: o(geh, { b2: 0 }), ssd: R(o(hdd, { ff: '2.5"' })) }]]);
regel('bauform', [['unbekannt', { ssd: R(ohne(m2, 'ff')) }], [undefined, { ssd: R(m2) }]]);
regel('anschluss', [['hinweis', { ssd: R(o(hdd, { if: 'SAS 12.0 Gb/s' })) }], [undefined, { ssd: R(hdd) }]]);
regel('steckkarte', [['hinweis', { ssd: R(o(m2, { ff: 'PCIe' })) }], [undefined, { ssd: R(m2) }]]);
regel('luefter', [['hinweis', { case: geh, fan: R({ sz: 200, q: 1 }) }], [undefined, { case: geh, fan: R({ sz: 120, q: 3 }) }]]);
regel('lueftzahl', [['unbekannt', { case: geh, fan: R({ sz: 120, q: 3 }) }], [undefined, { case: geh }]]);
regel('bild', [['passt', { cpu }], ['nicht', { cpu: o(cpu, { ig: '' }) }], ['unbekannt', { cpu: ohne(cpu, 'ig') }], [undefined, { cpu, gpu }]]);
regel('monitor', [['passt', { gpu, monitor: R({ o: ['dp'] }) }], ['hinweis', { gpu, monitor: R({ o: ['vga'] }) }], ['unbekannt', { gpu, monitor: R({}) }], ['unbekannt', { cpu, monitor: R({ o: ['dp'] }) }], ['hinweis', { gpu, monitor: [{ t: { o: ['dp'] }, q: 5 }] }]]);

// Nie „passt“, wenn Werte fehlen: leere Teile in jeder Kategorie
const leer = { cpu: {}, mb: {}, gpu: {}, psu: {}, case: {}, cooler: {}, ram: R({}), ssd: R({}), fan: R({}), monitor: R({}) };
t(!C.pruefe(leer).checks.some(c => c.stufe === 'passt' || c.stufe === 'nicht'), 'leere (selbst eingetragene) Teile: nie „passt“, nie „passt nicht“');
t(C.watt({ cpu: {}, gpu: {} }).vollstaendig === false, 'Verbrauch ohne Angaben ist unvollständig');

// ---------- echte Setups aus den Daten ----------
const daten = {};
const lade = k => daten[k] || (daten[k] = require(path.join(wurzel, 'assets/data/pcteile', k + '.json')).teile);
function teil(kat, re, wenn = () => true) {
    const x = lade(kat).find(y => re.test(y.n) && wenn(y));
    if (!x) throw new Error(`Kein Teil ${kat} ${re}`);
    return x;
}
function setup(name, s) {
    const e = C.pruefe(s), rot = e.checks.filter(c => c.stufe === 'nicht');
    const z = st => e.checks.filter(c => c.stufe === st).length;
    console.log(`     ${name}: ${z('passt')} passt, ${z('hinweis')} Hinweise, ${z('unbekannt')} unbekannt, ${rot.length} passt nicht, ~${e.watt.summe} W (empfohlen ${e.watt.empfohlen} W)`);
    rot.forEach(c => console.log('       nicht: ' + c.text));
    t(rot.length === 0, `${name}: nichts passt nicht`);
    for (const k of Object.keys(s)) if (Array.isArray(s[k])) s[k].forEach(x => { if (!x.t) throw new Error(k); });
    return e;
}

const itx = {
    cpu: teil('cpu', /^AMD Ryzen 7 7800X3D$/), mb: teil('mb', /MSI MPG B650I EDGE WIFI/), ram: R(teil('ram', /DDR5-6000/, x => x.h === 'Corsair' && x.gb === 32 && x.q === 2)),
    gpu: teil('gpu', /Dual GeForce RTX 4070 SUPER EVO OC/), case: teil('case', /NR200P Mini-ITX Desktop Black Tempered/), cooler: teil('cooler', /^Noctua NH-L12S Air/),
    psu: teil('psu', /SFX ATX 3\.0 Black 750W/), ssd: R(teil('ssd', /990 Pro 2TB/)),
};
let e = setup('Mini-ITX (7800X3D, NR200P)', itx);
t(e.checks.find(c => c.key === 'gpuslots').stufe === 'passt' && e.checks.find(c => c.key === 'kuehlerhoehe').stufe === 'passt', 'Mini-ITX: Grafikkarte und flacher Kühler passen');
t(stufe(o(itx, { cooler: teil('cooler', /NH-U12A chromax/) }), 'kuehlerhoehe') === 'nicht', 'Mini-ITX: Turmkühler 158 mm passt nicht ins NR200P (153 mm)');
t(stufe(o(itx, { psu: teil('psu', /Corsair RM850x \(2018\) ATX/) }), 'ntformat') === 'nicht', 'Mini-ITX: ATX-Netzteil passt nicht ins SFX-Gehäuse');

e = setup('Office (i3-14100, H610, ohne Grafikkarte)', {
    cpu: teil('cpu', /^Intel Core i3 14100$/), mb: teil('mb', /H610 PRIME H610M-A D4/), ram: R(teil('ram', /DDR4-3200/, x => x.gb === 16 && x.q === 2)),
    ssd: R(teil('ssd', /Crucial P3 Plus 1TB/)), case: teil('case', /Q300L Black Micro ATX Tower/),
    psu: teil('psu', /./, x => x.w === 450 && x.ff === 'ATX' && x.eps === 1 && x.len <= 150), monitor: R(teil('monitor', /AW2724DM/)),
});
t(e.checks.find(c => c.key === 'bild').stufe === 'passt' && !e.checks.some(c => c.key === 'ohnekuehler'), 'Office: Bild aus der CPU, Boxed-Kühler liegt bei');
t(e.checks.find(c => c.key === 'monitor').stufe === 'unbekannt', 'Office: Mainboard-Ausgänge unbekannt, nie „passt“');

const am5 = {
    cpu: teil('cpu', /^AMD Ryzen 7 9800X3D$/), mb: teil('mb', /MSI MAG B650 TOMAHAWK WIFI AM5/), ram: R(teil('ram', /DDR5-6000/, x => x.h === 'Corsair' && x.gb === 32 && x.q === 2)),
    gpu: teil('gpu', /PRIME GeForce RTX 5070 Ti 16GB GDDR7$/), case: teil('case', /^Corsair 4000D AIRFLOW Tempered/), cooler: teil('cooler', /Corsair iCUE H100i ELITE/),
    psu: teil('psu', /Corsair/, x => x.h === 'Corsair' && x.w >= 750 && x.ff === 'ATX' && x.hp >= 1 && x.eps >= 2 && x.len <= 200),
    ssd: R(teil('ssd', /990 Pro 2TB/)), fan: R(teil('fan', /Corsair AF120.*3-Pack/)),
};
e = setup('AM5-Gaming mit Corsair-Teilen (9800X3D)', am5);
t(e.checks.find(c => c.key === 'bios').stufe === 'hinweis', 'AM5: Zen 5 auf B650 → Hinweis BIOS-Update');
t(e.checks.find(c => c.key === 'radiator').stufe === 'unbekannt', 'AM5: Radiatorplatz ist unbekannt');

e = setup('Intel LGA 1851 (Core Ultra 7 265K, Z890)', {
    cpu: teil('cpu', /^Intel Core Ultra 7 265K$/), mb: teil('mb', /^ASRock Z890 Steel Legend WiFi$/), ram: R(teil('ram', /DDR5-6000/, x => x.h === 'Corsair' && x.gb === 32 && x.q === 2)),
    gpu: teil('gpu', /PRIME GeForce RTX 5070 Ti 16GB GDDR7$/), case: teil('case', /^be quiet! Pure Base 500 ATX Mid Tower Black$/), cooler: teil('cooler', /Peerless Assassin 120 Air 157mm Black/),
    psu: teil('psu', /./, x => x.w === 850 && x.ff === 'ATX' && x.hp >= 1 && x.eps >= 2 && x.p8 >= 4), ssd: [{ t: teil('ssd', /990 Pro 2TB/), q: 2 }],
});
t(e.checks.find(c => c.key === 'ntformat').stufe === 'unbekannt', 'LGA 1851: Netzteil-Formfaktor des Gehäuses unbekannt → grau');
t(e.checks.find(c => c.key === 'kuehlersockel').stufe === 'passt', 'LGA 1851: Kühler nennt den Sockel');

const alt = {
    cpu: teil('cpu', /^AMD Ryzen 5 3600$/), mb: teil('mb', /^MSI B450 TOMAHAWK MAX DDR4 ATX$/), ram: R(teil('ram', /DDR4-3200/, x => x.gb === 16 && x.q === 2)),
    gpu: teil('gpu', /Radeon RX 6600 Challenger 8GB/), case: teil('case', /^Corsair 4000D AIRFLOW Tempered/), cooler: teil('cooler', /Peerless Assassin 120 Air 157mm Black/),
    psu: teil('psu', /Corsair/, x => x.h === 'Corsair' && x.w === 650 && x.ff === 'ATX' && x.eps >= 1 && x.p8 >= 2), ssd: [{ t: teil('ssd', /Crucial P3 Plus 1TB/), q: 1 }, { t: teil('ssd', /BarraCuda/, x => x.ff === '3.5"'), q: 1 }],
};
setup('Altes AM4 (Ryzen 5 3600, B450)', alt);
t(stufe(o(alt, { cpu: teil('cpu', /^AMD Ryzen 7 7800X3D$/) }), 'sockel') === 'nicht', 'AM4: AM5-Prozessor passt nicht');
t(stufe(o(alt, { ram: am5.ram }), 'ramtyp') === 'nicht', 'AM4: DDR5 passt nicht');

// ---------- Marken-Vorschlag ----------
['cpu', 'mb', 'ram', 'gpu', 'ssd', 'case', 'cooler', 'fan', 'psu', 'monitor', 'keyboard', 'mouse', 'headset'].forEach(lade);
const t0 = Date.now();
const v = C.vorschlag({ cpu: am5.cpu, mb: am5.mb, gpu: am5.gpu }, 'Corsair', daten);
const voll = { cpu: am5.cpu, mb: am5.mb, gpu: am5.gpu };
v.neu.forEach(x => { if (C.MEHRFACH.includes(x.kat)) voll[x.kat] = R(x.t); else voll[x.kat] = x.t; });
console.log('     Vorschlag Corsair: ' + v.neu.map(x => x.t.n).join(' | ') + ` (ohne: ${v.ohne.join(', ') || '–'}; ${Date.now() - t0} ms)`);
t(v.neu.every(x => x.t.h === 'Corsair') && ['ram', 'case', 'cooler', 'psu'].every(k => v.neu.some(x => x.kat === k)), 'Vorschlag füllt freie Plätze nur mit Corsair-Teilen');
setup('AM5 + Corsair-Vorschlag', voll);
t(!v.neu.some(x => ['cpu', 'mb', 'gpu'].includes(x.kat)), 'Vorschlag ersetzt nichts Gewähltes');

// Ohne Vorauswahl: ein ganzes, zeitgemäßes Setup – fehlende Pflichtteile von anderen Herstellern
for (const marke of ['Corsair', 'ASUS', 'be quiet!', 'AMD', 'Intel']) {
    const tl = Date.now(), leer = C.vorschlag({}, marke, daten), ganz = {};
    leer.neu.forEach(x => { ganz[x.kat] = C.MEHRFACH.includes(x.kat) ? R(x.t) : x.t; });
    console.log(`     Leeres Setup, ${marke}: ` + leer.neu.map(x => x.t.n + (x.fremd ? ' (fremd)' : '')).join(' | ') + ` (${Date.now() - tl} ms)`);
    t(['cpu', 'mb', 'gpu', 'ram', 'ssd', 'case', 'cooler', 'psu'].every(k => ganz[k]), marke + ': alle Pflichtteile da');
    t(['cpu', 'mb', 'gpu'].every(k => ganz[k] && ganz[k].y >= 2022), marke + ': Prozessor, Mainboard und Grafikkarte sind zeitgemäß');
    t(leer.neu.every(x => x.fremd === (x.t.h !== marke)), marke + ': fremde Teile sind gekennzeichnet');
    t(!C.pruefe(ganz).checks.some(c => c.stufe === 'nicht'), marke + ': nichts passt nicht');
}

// ---------- Geschwindigkeit: „nur Passendes“ über die größten Listen ----------
const t1 = Date.now();
lade('ram').forEach(x => C.urteil(am5, 'ram', x));
lade('case').forEach(x => C.urteil(am5, 'case', x));
const ms = Date.now() - t1;
t(ms < 1500, `Filtern von ${lade('ram').length + lade('case').length} Teilen in ${ms} ms`);

console.log(`\n${n} Prüfungen, ${fehler} fehlgeschlagen`);
process.exit(fehler ? 1 : 0);
