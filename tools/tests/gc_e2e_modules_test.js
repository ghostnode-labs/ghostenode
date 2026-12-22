// SPDX-License-Identifier: AGPL-3.0-only
// Tests: GhostCommunity E6-3 – Browser-Module für 🔒-Kanäle und Foto-Alben (assets/js/gc-*.js): node tools/tests/gc_e2e_modules_test.js
// Ohne Browser. Die Prüfungen selbst stehen in gc_e2e_suite.js und laufen unverändert auch in Chromium, Firefox und WebKit.
'use strict';
const fs = require('fs');
const path = require('path');
const suite = require('./gc_e2e_suite.js');

const DIR = path.join(__dirname, 'fixtures', 'e2e');
const vec = {};
for (const n of ['raumschluessel', 'raumnachricht', 'albumschluessel', 'albumbild', 'mitglieder', 'signaturen', 'bildbereinigung']) {
    vec[n] = JSON.parse(fs.readFileSync(path.join(DIR, n + '.json'), 'utf8'));
}
const out = console.log.bind(console);
const noisy = [];
for (const k of ['log', 'info', 'warn', 'error', 'debug', 'trace']) console[k] = () => noisy.push(k);

(async () => {
    const r = await suite(vec, out);
    let total = r.total, fails = r.fails;
    const also = (name, good) => { total++; if (!good) fails++; out((good ? 'ok   ' : 'FAIL ') + name); };
    also('Module schreiben nichts auf die Konsole', noisy.length === 0);
    const src = ['gc-e2ecore', 'gc-e2e-bridge', 'gc-roomcrypt', 'gc-albumcrypt', 'gc-imgstrip'].map(n => fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', n + '.js'), 'utf8')).join('\n')
        .replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
    also('Module ohne Konsole, localStorage, sessionStorage, Cookies, eval', !/console\s*\.|localStorage|sessionStorage|document\.cookie|\beval\s*\(|new Function|innerHTML/.test(src));
    out((total - fails) + '/' + total + ' Tests bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { out('FAIL Abbruch – ' + e.stack); process.exit(1); });
