// SPDX-License-Identifier: AGPL-3.0-only
// Web-Push im echten Browser (Playwright/Chromium, nur 127.0.0.1): beide früheren Anmeldewege zusammen, dann eine Push-Meldung über das
// DevTools-Protokoll zustellen – sie muss als Benachrichtigung ankommen.   node tools/tests/sw_push_browser.js
'use strict';
const fs = require('fs'), http = require('http'), path = require('path');
const { chromium } = require('playwright');
const root = path.join(__dirname, '..', '..');
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const type = f => f.endsWith('.js') ? 'application/javascript' : f.endsWith('.css') ? 'text/css' : f.endsWith('.png') ? 'image/png' : 'text/html; charset=utf-8';

(async () => {
    const srv = http.createServer((q, r) => {
        const p = new URL(q.url, 'http://x').pathname.slice(1);
        if (p === '' || p.endsWith('.php')) { r.writeHead(200, { 'Content-Type': type('x') }); return r.end('<!doctype html><title>t</title><p>t</p>'); }
        const f = path.join(root, p);
        if (!f.startsWith(root + path.sep) || !fs.existsSync(f)) { r.writeHead(404); return r.end(); }
        r.writeHead(200, { 'Content-Type': type(f) }); fs.createReadStream(f).pipe(r);
    });
    await new Promise(res => srv.listen(0, '127.0.0.1', res));
    const origin = 'http://127.0.0.1:' + srv.address().port;
    const browser = await chromium.launch({ channel: 'chromium' });
    try {
        for (const [name, order] of [['Konto-Seite, dann jede Seite', ['nexus-sw.js', 'sw.js']], ['nur alte Anmeldung', ['nexus-sw.js']], ['nur Seite', ['sw.js']]]) {
            const ctx = await browser.newContext();
            await ctx.grantPermissions(['notifications'], { origin });
            const page = await ctx.newPage();
            const cdp = await ctx.newCDPSession(page);
            let regId = '';
            cdp.on('ServiceWorker.workerRegistrationUpdated', e => { for (const x of e.registrations) if (!x.isDeleted && x.scopeURL.startsWith(origin)) regId = x.registrationId; });
            await cdp.send('ServiceWorker.enable');
            await page.goto(origin + '/');
            for (const s of order) {
                await page.evaluate(async s => { await navigator.serviceWorker.register(s); await navigator.serviceWorker.ready; }, s);
                await page.evaluate(async s => { for (let i = 0; i < 50; i++) { const r = await navigator.serviceWorker.getRegistration(); if (r && r.active && r.active.scriptURL.endsWith('/' + s) && !r.installing && !r.waiting) return; await new Promise(x => setTimeout(x, 100)); } }, s);
            }
            const regs = await page.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).map(r => r.active.scriptURL.split('/').pop()));
            t(regs.length === 1, name + ': genau eine Anmeldung (' + regs.join(',') + ')');
            await page.waitForTimeout(300);
            await cdp.send('ServiceWorker.deliverPushMessage', { origin, registrationId: regId, data: JSON.stringify({ title: 'Probe', body: 'da', tag: 'x', url: 'nexus.php' }) });
            let titles = [];
            for (let i = 0; i < 20 && !titles.length; i++) { await page.waitForTimeout(150); titles = await page.evaluate(async () => (await (await navigator.serviceWorker.getRegistration()).getNotifications()).map(x => x.title)); }
            t(titles.includes('Probe'), name + ': Push kommt als Benachrichtigung an (' + (titles.join(',') || 'nichts') + ')');
            await ctx.close();
        }
    } finally { await browser.close(); srv.close(); }
    console.log('\n' + (n - fails) + '/' + n + ' ok');
    process.exit(fails ? 1 : 0);
})();
