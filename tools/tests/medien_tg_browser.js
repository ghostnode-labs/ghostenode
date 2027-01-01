// SPDX-License-Identifier: AGPL-3.0-only
// Kanal-Quelle im Browser (Playwright/Chromium): 80 Kacheln gegen einen Server mit 6 Plätzen und 0,3 s Antwortzeit – kein Platzhalter,
// sichtbarer Bereich schnell vollständig, nie mehr als 4 Vorschauen gleichzeitig, Nachladen hängt nur an, Kanalwechsel räumt auf.
// Suche und Bilder beantwortet der Test selbst (wie HTTP/2: ohne Grenze je Rechner).   node tools/tests/medien_tg_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
const sleep = ms => new Promise(r => setTimeout(r, ms));

const post = (cid, i) => {
    const u = 'medien.php?tg=' + cid + '_' + i, v = u + '&k=v', s = u + '&k=t';
    return { key: 'tg:' + cid + '_' + i, provider: 'tg', id: cid + '_' + i, url: v, sample: v, preview: s, v_url: v, v_sample: v, v_preview: s, x_url: v, x_sample: v, x_preview: s,
        ext: 'png', video: false, w: 1, h: 1, rating: 's', score: 0, favs: 0, tags: [], artists: [], sources: [], page: '', priv: true, title: 'Bild ' + i, folder: 'F', size: 68, at: '2026-01-01', fav: false };
};
const posts = (cid, from, count) => Array.from({ length: count }, (_, k) => post(cid, from + k));

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_tg_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const [mode, w, h] of [['sfw', 1600, 1000], ['nsfw', 1600, 1000], ['sfw', 390, 844]]) {
            const tag = mode + ' ' + w + ': ';
            const [prov, form, grid, more] = mode === 'sfw' ? ['#mdProv', '#mdForm', '#mdResults', '#mdMore'] : ['#provider', '#searchForm', '#results', '#moreBtn'];
            const big = mode === 'sfw' ? 'c5' : 'c6';   // je Ansicht nur die Kanäle ihrer Stufe (tgmedien/attrappe.py)
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE' });
            const page = await ctx.newPage();
            const errors = [], seen = {};
            let busy = 0, open = 0, most = 0, refused = 0, searches = 0;
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/medien.php**', async route => {
                const req = route.request(), url = new URL(req.url());
                if (req.method() === 'POST') {
                    const q = new URLSearchParams(req.postData() || '');
                    if (q.get('act') !== 'search' || q.get('provider') !== 'tg') return route.continue();
                    const cid = q.get('folder') || big, next = !!q.get('cursor');
                    const base = next ? 0 : 1000 * searches++;   // jede neue Suche: neue Adressen (nichts aus dem Zwischenspeicher)
                    return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ posts: cid === big ? posts(cid, base + (next ? 81 : 1), next ? 20 : 80) : posts(cid, 1, 6), more: cid === big && !next, cursor: next ? '' : '5', hidden: 0, notes: [] }) });
                }
                if (!url.searchParams.get('tg') || url.searchParams.get('k') !== 't') return route.continue();
                const id = url.searchParams.get('tg');
                seen[id] = (seen[id] || 0) + 1;
                open++; most = Math.max(most, open);
                if (busy >= 6 || ((id === big + '_2' || id === big + '_70') && seen[id] < 3)) {   // voll bzw. gerade gestört
                    refused++; open--;
                    return route.fulfill({ status: 503, headers: { 'Retry-After': '2' }, body: '' });
                }
                busy++;
                await sleep(300);
                busy--; open--;
                return route.fulfill({ contentType: 'image/png', body: PNG }).catch(() => {});
            });
            await page.goto(info.base + '/__testlogin');
            await page.goto(info.base + '/medien.php?modus=' + mode);
            await page.goto(info.base + '/medien.php');
            const left = page.locator('.mdl-left .mdl-toggle');
            if (await left.isVisible()) await left.click();
            await page.locator((mode === 'sfw' ? '#mdTabs' : '#tabs') + ' [data-tab=search]').click();
            await page.evaluate(id => { const s = document.querySelector(id); s.value = 'tg'; s.dispatchEvent(new Event('change', { bubbles: true })); }, prov);
            const start = Date.now();
            await page.locator(form + ' button.btn-gold').click();
            await page.locator(grid + ' [data-i]').first().waitFor();
            await page.locator(grid + ' [data-i]').first().scrollIntoViewIfNeeded();   // Handy: die Leisten stehen darüber
            await page.waitForFunction(g => {
                const vis = [...document.querySelectorAll(g + ' [data-i]')].filter(b => { const r = b.getBoundingClientRect(); return r.bottom > 0 && r.top < innerHeight && r.width > 0; });
                return vis.length > 0 && vis.every(b => { const i = b.querySelector('img'); return i.complete && i.naturalWidth > 0; });
            }, grid, { timeout: 30000, polling: 100 });
            const secs = (Date.now() - start) / 1000;
            t(secs < 8, tag + 'sichtbarer Bereich vollständig nach ' + secs.toFixed(1) + ' s');
            if (shots) await page.screenshot({ path: path.join(shots, 'kacheln-' + mode + '-' + w + '.png') });
            const all = g => { const l = [...document.querySelectorAll(g + ' [data-i] img')]; return l.every(i => i.complete && i.naturalWidth > 0 && i.getAttribute('src')); };
            await page.waitForFunction(all, grid, { timeout: 60000 });
            const state = () => page.evaluate(g => ({ count: document.querySelectorAll(g + ' [data-i]').length, none: document.querySelectorAll(g + ' img[src*="box-none"]').length }), grid);
            let s = await state();
            t(s.count === 80 && s.none === 0, tag + '80 Kacheln, kein Platzhalter (' + JSON.stringify(s) + ', ' + refused + ' Absagen)');
            t(most <= 4, tag + 'nie mehr als 4 Vorschauen gleichzeitig (' + most + ')');
            t(seen[big + '_2'] === 3 && seen[big + '_70'] === 3, tag + 'Absage: später noch einmal');
            await page.evaluate(g => document.querySelectorAll(g + ' [data-i]').forEach(b => { b._alt = true; }), grid);
            await page.locator(more).scrollIntoViewIfNeeded().catch(() => {});
            await page.evaluate(m => { const b = document.querySelector(m); if (b && !b.hidden) b.click(); }, more);
            await page.waitForFunction(g => document.querySelectorAll(g + ' [data-i]').length === 100, grid, { timeout: 15000 });
            await page.waitForFunction(all, grid, { timeout: 60000 });
            s = await state();
            const kept = await page.evaluate(g => [...document.querySelectorAll(g + ' [data-i]')].filter(b => b._alt).length, grid);
            t(s.none === 0 && kept === 80 && Object.entries(seen).every(([id, c]) => c === (id === big + '_2' || id === big + '_70' ? 3 : 1)), tag + 'Nachladen hängt nur an (80 behalten, nichts doppelt geladen)');
            // Kanalwechsel mitten im Laden: die alten Abrufe hören auf
            for (const k of Object.keys(seen)) delete seen[k];
            await page.locator(form + ' button.btn-gold').click();
            await page.waitForFunction(g => document.querySelectorAll(g + ' [data-i]').length === 80, grid);
            await sleep(500);
            const started = Object.keys(seen).length;
            await page.evaluate(c => { const s = [...document.querySelectorAll('select')].find(x => [...x.options].some(o => o.value === c)); if (![...s.options].some(o => o.value === 'g8')) s.add(new Option('Kleine Gruppe', 'g8')); s.value = 'g8'; s.dispatchEvent(new Event('change')); }, big);
            await page.waitForFunction(g => document.querySelectorAll(g + ' [data-i]').length === 6, grid, { timeout: 15000 });
            const before = Object.keys(seen).filter(k => k.startsWith(big + '_')).length;
            await page.waitForFunction(all, grid, { timeout: 30000 });
            await sleep(2000);
            t(started > 0 && Object.keys(seen).filter(k => k.startsWith(big + '_')).length === before && before < 40, tag + 'Kanalwechsel: Schlange geräumt (' + before + ' von 80 alten begonnen)');
            t(errors.length === 0, tag + 'keine Skriptfehler ' + errors.join(' | '));
            await ctx.close();
        }
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log('\n' + (n - fails) + '/' + n + ' ok');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
