// SPDX-License-Identifier: AGPL-3.0-only
// Fehlende Seitenbilder des Browser-Chats im Stil von tools/build-page-icons.php (eigene Zeichnungen). Aufruf: node tools/build-gchat-icons.js
'use strict';
const fs = require('fs');
const path = require('path');
const out = path.join(__dirname, '..', 'assets', 'img', 'gchat');
const grad = (id, x, y, stops) => `<linearGradient id="${id}" x2="${x}" y2="${y}">` + stops.map(([c, o]) => `<stop${o ? ` offset="${o}"` : ''} stop-color="${c}"/>`).join('') + '</linearGradient>';
const DEFS = grad('b', 1, 1, [['#2b1650'], ['#0b0716', 1]]) + grad('a', '.7', 1, [['#fff'], ['#cfc4ff', '.5'], ['#8f6bff', 1]]) + grad('p', 1, 1, [['#ff9df6'], ['#d63bff', 1]]);
/** Motiv: [Füllung, Pfad] – a Verlauf, p Akzent, k Aussparung */
const MOTIVE = {
    zurueck: [['a', 'M34 12l8 8-12 12 12 12-8 8-20-20z'], ['p', 'M38 28h14v8H38z']],
    reaktion: [['a', 'M32 10a22 22 0 1 0 0 44a22 22 0 1 0 0-44z'], ['k', 'M22 25a3.5 3.5 0 1 0 7 0a3.5 3.5 0 1 0-7 0zM35 25a3.5 3.5 0 1 0 7 0a3.5 3.5 0 1 0-7 0zM20 36h24c-2 8-7 12-12 12s-10-4-12-12z'], ['p', 'M46 8h6v6h6v6h-6v6h-6v-6h-6v-6h6z']],
    bearbeiten: [['a', 'M39 12l13 13-27 27-15 2 2-15z'], ['p', 'M42 9l4-3 12 12-3 4z'], ['k', 'M16 42l6 6-8 2z']],
    // Sicherheitsnummer: Schild mit Ziffern-Feld; „ok“ mit Haken, „neu“ mit Ausrufezeichen
    nummer: [['a', 'M32 8l20 7v15c0 12-8 20-20 26-12-6-20-14-20-26V15z'], ['k', 'M20 23h7v7h-7zM29 23h7v7h-7zM38 23h7v7h-7zM20 34h7v7h-7zM29 34h7v7h-7z'], ['p', 'M38 34h7v7h-7z']],
    'nummer-ok': [['a', 'M32 8l20 7v15c0 12-8 20-20 26-12-6-20-14-20-26V15z'], ['k', 'M19 31l6-6 6 6 11-12 6 6-17 18z']],
    'nummer-neu': [['p', 'M32 8l20 7v15c0 12-8 20-20 26-12-6-20-14-20-26V15z'], ['k', 'M28 18h8l-1.5 20h-5zM32 41a4 4 0 1 0 0 8a4 4 0 1 0 0-8z']],
    mehr: [['a', 'M32 8a6 6 0 1 0 0 12a6 6 0 1 0 0-12zM32 26a6 6 0 1 0 0 12a6 6 0 1 0 0-12z'], ['p', 'M32 44a6 6 0 1 0 0 12a6 6 0 1 0 0-12z']],
    schliessen: [['a', 'M17 10l15 15 15-15 7 7-15 15 15 15-7 7-15-15-15 15-7-7 15-15-15-15z'], ['p', 'M28 28h8v8h-8z']],
    sperren: [['a', 'M19 29v-7a13 13 0 0 1 26 0v7h-7v-7a6 6 0 0 0-12 0v7z'], ['a', 'M18 29h28l6 6v16l-6 6H18l-6-6V35z'], ['p', 'M32 37a5 5 0 0 1 2 9.6l2 7h-8l2-7a5 5 0 0 1 2-9.6z']],
};
fs.mkdirSync(out, { recursive: true });
for (const [name, parts] of Object.entries(MOTIVE)) {
    const body = parts.map(([f, d]) => `<path fill="${f === 'k' ? '#12091f' : `url(#${f})`}" fill-rule="evenodd" d="${d}"/>`).join('');
    fs.writeFileSync(path.join(out, name + '.svg'), `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><defs>${DEFS}</defs><rect x="1.75" y="1.75" width="60.5" height="60.5" rx="14.25" fill="url(#b)" stroke="#8a4fd0" stroke-width="1.5"/>${body}</svg>\n`);
}
console.log(Object.keys(MOTIVE).length + ' Bilder → assets/img/gchat/');
