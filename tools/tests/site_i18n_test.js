// SPDX-License-Identifier: AGPL-3.0-only
// Übersetzung der Webseite (assets/js/site-i18n.js, tr()): Texte mit Zahlen werden über „#“ gefunden – auch wenn der Schlüssel auf ein
// Satzzeichen endet –, ohne doppelte Satzzeichen und mit den Zahlen in der richtigen Reihenfolge (EN, FR, JA). Ohne Browser und Datenbank.
//   node tools/tests/site_i18n_test.js
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const root = path.join(__dirname, '../..'), read = f => fs.readFileSync(path.join(root, f), 'utf8');
let fails = 0, n = 0;
const t = (ok, name) => { n++; if (!ok) fails++; console.log((ok ? 'ok   ' : 'FAIL ') + name); };

const LANGS = ['en', 'fr', 'ja'], w = {};
vm.runInNewContext(read('assets/js/site-dict.js'), { window: w });
const src = read('assets/js/site-i18n.js').replace('if (document.readyState', 'if (1) {} else if (document.readyState');
const load = (lang, dict) => {
    const win = { SiteDict: { [lang]: dict } };
    vm.runInNewContext(src, { window: win, document: {}, navigator: { language: lang }, localStorage: { getItem: () => lang }, WeakMap, MutationObserver: class {}, NodeFilter: {} });
    return win.gnT;
};

// ---- echte Sätze der Webseite ----
const REAL = [
    ['Du bist auf Platz 3.', 'You are in position 3.', 'Tu es à la place 3.', 'あなたは 3番目です。'],
    ['Teilausfall: 2 von 5 Diensten gestört.', 'Partial outage: 2 of 5 services disrupted.', 'Panne partielle : 2 services sur 5 perturbés.', '一部障害: 2 件のサービスに障害があります（全 5 件中）。'],
    ['Noch 4 von 6 Wechseln in 24 Stunden.', '4 of 6 changes left in 24 hours.', 'Encore 4 changements sur 6 en 24 heures.', '残り 4 / 6 回変更できます（24 時間以内）。'],
    ['Keine Termine in den nächsten 60 Tagen.', 'No release dates in the next 60 days.', 'Aucune date de sortie dans les 60 prochains jours.', '今後60日間の発売予定はありません。'],
    ['Das Bild ist zu groß (höchstens 2,5 MB).', 'The picture is too large (max. 2,5 MB).', "L'image est trop grande (2,5 Mo max.).", '画像が大きすぎます（最大 2,5 MB）。'],
    ['Höchstens 7 nicht bestätigte Meldungen in 24 Stunden – bitte wende dich direkt an das Team.', 'At most 7 unverified reports in 24 hours – please contact the team directly.', 'Au maximum 7 signalements non confirmés en 24 heures – adresse-toi directement à l’équipe.', '未確認の通報は7件までです（24時間以内）。チームに直接連絡してください。'],
    ['Gültig noch 4:05', 'Valid for 4:05 more', 'Encore valable 4:05', '残り 4:05'],
    ['Geräte (12)', 'Devices (12)', 'Appareils (12)', 'デバイス (12)'],
];
LANGS.forEach((lang, i) => {
    const tr = load(lang, w.SiteDict[lang]);
    for (const r of REAL) { const got = tr(r[0]); t(got === r[i + 1], `${lang}: ${r[0]}` + (got === r[i + 1] ? '' : ` → ${got}`)); }
});

// ---- Reihenfolge der Suche und Rand-Zeichen (eigenes kleines Wörterbuch) ----
const tr = load('en', { 'Platz #.': 'Position #.', 'Platz #': 'Place #', 'Rest #': 'Left #', '▸ Tag #!': '▸ Day #!', 'Tag #!': 'WRONG', 'Runde # läuft': 'Round # is on', 'Fertig': 'Done' });
for (const [a, b, name] of [
    ['Platz 3.', 'Position 3.', 'ungekürzter Schlüssel geht vor, Punkt nur einmal'],
    ['Platz 3', 'Place 3', 'ohne Punkt: gekürzter Schlüssel'],
    ['Platz 3:', 'Place 3:', 'anderes Satzzeichen bleibt aus dem Text erhalten'],
    ['▸ Platz 3.', '▸ Position 3.', 'Zeichen davor bleibt, Punkt nur einmal'],
    ['▸ Tag 7!', '▸ Day 7!', 'Zeichen davor im Schlüssel: nicht doppelt'],
    ['Rest 1.234,5 …', 'Left 1.234,5 …', 'Tausender/Komma als eine Zahl, Ende bleibt'],
    ['Runde 2 läuft · Platz 4.', 'Round 2 is on · Place 4.', 'Teile mit „·“ wie bisher'],
    ['  Platz\n 3. ', 'Position 3.', 'Leerraum wird zusammengefasst'],
    ['Fertig.', 'Done.', 'ohne Zahlen wie bisher'],
    ['Unbekannt 3.', 'Unbekannt 3.', 'unbekannter Text bleibt'],
]) { const got = tr(a); t(got === b, name + (got === b ? '' : `: ${JSON.stringify(got)}`)); }

// ---- alle Einträge mit „#“ (auch die hinter dem Tor; gemeldet werden nur Datei und Zeile) ----
const files = fs.readdirSync(path.join(root, 'assets/i18n')).filter(f => /^site.*\.tsv$/.test(f)).map(f => 'assets/i18n/' + f).concat('inc/data/ghost18.tsv');
const rows = [], full = { en: {}, fr: {}, ja: {} };
for (const f of files) read(f).split('\n').forEach((l, i) => {
    const c = l.split('\t').map(x => x.trim()); if (c.length !== 4 || l.startsWith('//')) return;
    LANGS.forEach((lang, k) => { full[lang][c[0]] = c[k + 1]; });
    if (c[0].includes('#') && !/#[\p{L}]/u.test(c[0])) rows.push([f + ':' + (i + 1), c]);   // „#t=“ ist ein echtes #, kein Platzhalter
});
const fill = s => { let i = 0; return s.replace(/#/g, () => String(11 + 7 * i++)); };
LANGS.forEach((lang, k) => {
    const x = load(lang, full[lang]), bad = rows.filter(([, c]) => x(fill(c[0])) !== fill(c[k + 1])).map(r => r[0]);
    t(rows.length > 50 && !bad.length, `${lang}: alle ${rows.length} Einträge mit „#“ werden gefunden` + (bad.length ? ': ' + bad.slice(0, 20).join(' ') : ''));
});
// Zahlen werden der Reihe nach eingesetzt: Muster, bei denen Japanisch die Reihenfolge üblicherweise umdreht („A von B“ → „B 件中 A 件“)
const swap = rows.filter(([, c]) => /# von #/.test(c[0]) && /#\s*\S{0,3}中/u.test(c[3].replace(/（全 # 件中）/u, ''))).map(r => r[0]);
t(!swap.length, 'JA: „# von #“ ohne vertauschte Zahlen ' + swap.join(' '));

console.log(fails ? `\n✖ ${fails} von ${n} fehlgeschlagen` : `\n✔ ${n} Tests bestanden`);
process.exit(fails ? 1 : 0);
