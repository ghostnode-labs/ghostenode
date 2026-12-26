// SPDX-License-Identifier: AGPL-3.0-only
// Tests: GhostCommunity E5-B2 – Protokollkern des verschlüsselten 1:1-Chats (assets/js/gchat-proto.js): node tools/tests/gchat_proto_test.js
// Vektoren aus der App (fixtures/chat-e2e/vectors.json, nur Testdaten), Negativfälle und ein kurzer Zufallslauf (unter 1 Minute).
// Mit App-Quellen (GCHAT_APP_BACKEND oder ../vrc_nexus) läuft der Zufallslauf gegen den echten App-Code; der lange Lauf: gchat_proto_fuzz.js.
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const suite = require('./gchat_proto_suite.js');
const { fuzz, loadApp } = require('./gchat_proto_fuzz.js');
const chat = require('./gchat_proto_chat.js');

const COUNT = 600;
// Prüfsumme der gemeinsamen Vektoren – dieselbe steht in der App (apps/vrc-nexus/tests/e2e-vectors.test.js)
const SHA256 = 'eaf91ef2f9de28c21c99a610d21d7d334c0bb4a86a20d3bdcdadc115117e471c';
const raw = fs.readFileSync(path.join(__dirname, 'fixtures', 'chat-e2e', 'vectors.json'));
const out = console.log.bind(console);
const noisy = [];
for (const k of ['log', 'info', 'warn', 'error', 'debug', 'trace']) console[k] = () => noisy.push(k);

(async () => {
    const r = await suite.run(JSON.parse(raw.toString('utf8')), out);
    let total = r.total, fails = r.fails;
    const also = (name, good) => { total++; if (!good) fails++; out((good ? 'ok   ' : 'FAIL ') + name); };
    also('Vektoren unverändert (SHA-256 wie in der App)', crypto.createHash('sha256').update(raw).digest('hex') === SHA256);
    const app = loadApp();
    out(app ? '     Zufallslauf mit App-Quellen: ' + app.dir : '     HINWEIS: keine App-Quellen (GCHAT_APP_BACKEND) – Zufallslauf nur Kern gegen Kern');
    try {
        const s = await fuzz(COUNT, 1, { app });
        also(COUNT + ' Zufallsfolgen (' + s.differential + ' bytegleich gegen die App): ' + s.sent + ' gesendet, ' + s.got + ' angenommen, ' + s.refused + ' abgelehnt, '
            + s.replays + ' Wiederholungen, ' + s.tampered + ' Manipulationen, ' + s.fresh + ' Neuaufbauten, ' + s.discards + ' Verwerfen, ' + s.rotations + ' Pre-Key-Wechsel', s.sequences === COUNT);
    } catch (e) { also('Zufallsfolgen – ' + e.message, false); }
    if (app) try {
        const s = await chat.run(60, 1, [app.dir]);
        also(s.sequences + ' Abläufe gegen die echte Klasse Chat: ' + s.sent + ' gesendet, ' + s.trouble + ' Störungen, findet immer wieder zusammen', s.sequences === 60);
    } catch (e) { also('gegen die echte Klasse Chat – ' + e.message, false); }
    also('Kern schreibt nichts auf die Konsole', noisy.length === 0);
    const src = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'gchat-proto.js'), 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
    also('Kern ohne Konsole, Netz, Speicher, eval', !/console\s*\.|localStorage|sessionStorage|indexedDB|document\.|fetch\s*\(|XMLHttpRequest|\beval\s*\(|new Function|innerHTML/.test(src));
    out((total - fails) + '/' + total + ' Tests bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { out('FAIL Abbruch – ' + e.stack); process.exit(1); });
