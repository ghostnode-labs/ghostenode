// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B2 – Protokollkern in einem echten Browser (Playwright): dieselben Prüfungen wie in Node, dazu Zufallsfolgen mit dem
// Kern IM BROWSER gegen die App in Node (nicht auslesbare Schlüssel des Browsers). Aufruf:
//   GCHAT_APP_BACKEND=<VRC Nexus>/apps/vrc-nexus/backend node tools/tests/gchat_proto_browser.js [chromium|firefox|webkit] [Anzahl=200]
// Es wird nichts ins Netz geschickt: die Testseite beantwortet Playwright selbst. Nicht Teil des automatischen Laufs (braucht einen Browser).
'use strict';
const fs = require('fs');
const path = require('path');
const { fuzz, loadApp, coreSide } = require('./gchat_proto_fuzz.js');

const ROOT = path.join(__dirname, '..', '..');
const read = f => fs.readFileSync(path.join(ROOT, f), 'utf8');

(async () => {
    const name = process.argv[2] || 'chromium', count = Number(process.argv[3]) || 200;
    const browser = await require('playwright')[name].launch();
    let failed = false;
    try {
        const page = await browser.newPage(), noisy = [];
        await page.route('**/*', r => r.fulfill({ contentType: 'text/html', body: '<!doctype html><title>test</title>' }));
        await page.goto('https://gchat.test/');   // sicherer Kontext, sonst gibt es kein crypto.subtle
        page.on('console', m => noisy.push(m.text()));
        page.on('pageerror', e => noisy.push(String(e)));
        for (const f of ['assets/js/gc-e2ecore.js', 'assets/js/gchat-proto.js', 'tools/tests/gchat_proto_suite.js']) await page.addScriptTag({ content: read(f) });
        await page.addScriptTag({ content: 'window.coreSide = ' + coreSide.toString() + '; window.sides = new Map();' });
        console.log(name + ' ' + browser.version());
        const r = await page.evaluate(async vec => {
            const lines = [];
            const res = await GChatSuite.run(vec, l => lines.push(l));
            return Object.assign(res, { lines });
        }, JSON.parse(read('tools/tests/fixtures/chat-e2e/vectors.json')));
        console.log(r.lines.join('\n'));
        console.log((r.total - r.fails) + '/' + r.total + ' Prüfungen im Browser bestanden');
        failed = r.fails > 0;

        let next = 0;
        const core = async (label, opks) => {
            const id = ++next;
            await page.evaluate(async ([i, l, n]) => { window.sides.set(i, await window.coreSide(GChatProto, GChatSuite, l, n)); }, [id, label, opks]);
            const call = m => (...args) => page.evaluate(([i, method, a]) => window.sides.get(i)[method](...a), [id, m, args]);
            return Object.fromEntries(['info', 'peer', 'has', 'initiate', 'send', 'deliver', 'addOpks', 'rotate', 'discard', 'sessions'].map(m => [m, call(m)]));
        };
        const app = loadApp();
        if (!app) console.log('HINWEIS: keine App-Quellen – Zufallslauf nur Kern gegen Kern');
        const t0 = Date.now(), s = await fuzz(count, 1, { app, core });
        console.log(JSON.stringify(s), ((Date.now() - t0) / 1000).toFixed(1) + ' s');
        if (noisy.length) { console.log('Meldungen der Seite:\n' + noisy.slice(0, 10).join('\n')); failed = true; }
    } finally { await browser.close(); }
    process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e.message); process.exit(1); });
