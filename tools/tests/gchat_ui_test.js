// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B7 – Prüfungen der Oberfläche ohne Browser: kein innerHTML/eval/Inline-Stil, keine Emojis als Symbole, jeder Text
// übersetzt, Dateiliste vollständig. Die Browser-Prüfungen (gchat_ui_browser.js, gchat_ui_server.php) laufen von Hand.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..'), JS = path.join(ROOT, 'assets', 'js');
const UI = fs.readdirSync(JS).filter(f => /^gchat-ui.*\.js$/.test(f));
const src = f => fs.readFileSync(path.join(JS, f), 'utf8');
const code = f => src(f).replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[ \t])\/\/.*$/gm, '$1');
let fails = 0, n = 0;
const t = (label, fn) => { n++; try { fn(); console.log('ok   ' + label); } catch (e) { fails++; console.log('FAIL ' + label + ' – ' + String(e.message).slice(0, 900)); } };

t('Nur sichere Bausteine: kein innerHTML, eval, style-Attribut, localStorage für Inhalte', () => {
    for (const f of UI) {
        assert.ok(!/innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(|new Function|setAttribute\(\s*'style'|\.style\./.test(code(f)), f);
        if (f !== 'gchat-ui-kit.js') assert.ok(!/localStorage|sessionStorage/.test(code(f)), f + ': Speicher des Browsers');
    }
});
t('Keine Emojis als Symbole (nur Auswahl und Reaktionen)', () => {
    for (const f of UI) {
        const code = src(f).replace(/const EMOJI_PICK = \[[^\]]*\];/, '');
        const hit = code.match(/[\u{1F000}-\u{1FAFF}\u{2600}-\u{27BF}]/u);
        assert.ok(!hit, f + ': ' + (hit && hit[0]));
    }
});
t('Jeder Text der Oberfläche und der Module ist übersetzt', () => {
    const have = new Set();
    for (const f of fs.readdirSync(path.join(ROOT, 'assets/i18n')).filter(x => /^site.*\.tsv$/.test(x))) {
        for (const l of fs.readFileSync(path.join(ROOT, 'assets/i18n', f), 'utf8').split('\n')) if (l && !l.startsWith('//') && l.split('\t').length === 4) have.add(l.split('\t')[0].trim());
    }
    const keys = new Set();
    for (const f of UI) {
        const s = src(f);
        for (const m of s.matchAll(/\bT\(\s*'((?:[^'\\]|\\.)*)'/g)) keys.add(m[1]);
        for (const m of s.matchAll(/\bT\([^'()]*\?\s*'((?:[^'\\]|\\.)*)'\s*:\s*'((?:[^'\\]|\\.)*)'\)/g)) { keys.add(m[1]); keys.add(m[2]); }
    }
    for (const m of ['gchat-core.js', 'gchat-backup.js', 'gchat-store.js', 'gchat-pair.js']) {
        if (!fs.existsSync(path.join(JS, m))) continue;
        for (const v of Object.values(require(path.join(JS, m)).TEXT)) keys.add(v);
    }
    const missing = [...keys].filter(k => !have.has(k));
    assert.strictEqual(missing.length, 0, missing.length + ' ohne Übersetzung: ' + missing.join(' | '));
});
t('Dateiliste: jedes Skript und Bild vorhanden bzw. aus seinem Zweig, Reihenfolge stimmt', () => {
    const list = fs.readFileSync(path.join(ROOT, 'inc/data/gchat-ui-files.txt'), 'utf8').split('\n').filter(l => /^(css|js|img) /.test(l)).map(l => l.split(' ')[1]);
    for (const f of UI) assert.ok(list.includes('assets/js/' + f), f + ' fehlt in der Liste');
    const at = f => list.indexOf('assets/js/' + f);
    assert.ok(at('gchat-backup.js') < at('gchat-pair.js') && at('gchat-pair.js') < at('gchat-ui.js'));
    for (const f of UI.filter(x => x !== 'gchat-ui.js')) assert.ok(at(f) < at('gchat-ui.js'), f);
    // Seitenbilder, Logo und Kopplung kommen aus anderen Zweigen; alles Eigene muss da sein
    for (const f of list.filter(x => !/assets\/img\/(pages|brand)\/|site-dict\.js|gchat-pair\.js|gchat-start\.js/.test(x))) assert.ok(fs.existsSync(path.join(ROOT, f)), f);
});

console.log((n - fails) + '/' + n + ' Tests bestanden');
process.exit(fails ? 1 : 0);
