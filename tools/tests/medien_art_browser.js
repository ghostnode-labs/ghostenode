// SPDX-License-Identifier: AGPL-3.0-only
// Medien: Auswahl nach Art (Alle, Bilder, Videos, GIFs) in beiden Ansichten (Playwright/Chromium, Farbflächen, Suche nachgestellt, kein Netz).
//   node tools/tests/medien_art_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');
const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const U = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="640" height="640"><rect width="640" height="640" fill="#2b6f8f"/></svg>');
// je Seite 12 Beiträge: 0–7 Bilder, 8 mp4, 9 webm, 10 GIF-Datei, 11 Galerie aus Bild und Video
const seite = (prov, s) => Array.from({ length: 12 }, (_, i) => { const id = String(s * 100 + i), ext = { 8: 'mp4', 9: 'webm', 10: 'gif' }[i] || 'png';
    return Object.assign({ provider: prov, id, key: prov + ':' + id, page: 'https://example.org/' + id, url: U, sample: U, preview: U, v_preview: U, v_sample: U, v_url: U, x_preview: U, x_sample: U, x_url: U, ext,
        video: i === 8 || i === 9, w: 640, h: 640, rating: 's', score: 0, tags: ['flaeche'], artists: [], sources: [] }, i === 11 ? { media: [{ t: 'image', src: U, poster: U }, { t: 'video', src: U, poster: U }] } : {}); });

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_box_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const alive = setInterval(() => srv.stdin.write('\n'), 10000), browser = await chromium.launch();
    try {
        await Promise.all([['gast', 'sfw', 1600], ['gast', 'sfw', 360], ['person', 'nsfw', 1600], ['person', 'nsfw', 360]].map(async ([role, mode, w]) => {
            const name = mode + ' ' + w, sfw = mode === 'sfw', res = sfw ? '#mdResults' : '#results', more = sfw ? '#mdMore' : '#moreBtn', lb = sfw ? '#mdLb' : '#lb';
            const ctx = await browser.newContext({ viewport: { width: w, height: 900 }, locale: 'de-DE', hasTouch: w < 500 }), page = await ctx.newPage(), errors = [];
            let art = 'gemischt', seiten = 0, kaputt = false;
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/medien.php', async r => {
                if (r.request().method() !== 'POST') return r.fallback();
                const q = new URLSearchParams(r.request().postData() || '');
                if (q.get('act') !== 'search') return r.fallback();
                const s = +q.get('page'); seiten++;
                if (kaputt) return r.fulfill({ status: 502, json: { error: 'Testfehler' } });
                const l = seite(q.get('provider'), s);
                return r.fulfill({ json: { ok: true, more: true, hidden: 0, notes: [], posts: art === 'bilder' ? l.slice(0, 8) : l } });
            });
            if (role !== 'gast') { await page.goto(info.base + '/__testlogin'); await page.goto(info.base + '/medien.php?modus=' + mode); }
            await page.goto(info.base + '/medien.php');
            await page.evaluate(() => { localStorage.clear(); window.IntersectionObserver = undefined; });
            await page.addInitScript(() => { delete window.IntersectionObserver; });   // kein Endlos-Scrollen: nur das gezielte Nachladen zählen
            await page.goto(info.base + '/medien.php');
            const html = await page.content(), skript = await (await page.request.get(info.base + '/assets/js/medien-art.js')).text();
            t(/medien-art\.js/.test(html) && !/redgifs|rule34|gelbooru|iwara|pixiv|nsfw-|18\+/i.test(skript), name + ': Skript eingebunden, nennt keine geschützten Quellen');
            await page.evaluate(s => { document.querySelector(s ? '[data-tab="search"]' : '[data-tab="search"]').click(); }, sfw);
            await page.waitForTimeout(200);
            const chip = k => page.locator('.md-arten [data-art="' + k + '"]'), zahl = () => page.locator(res + ' [data-i]').count();
            const suche = async () => { seiten = 0; await page.evaluate(f => document.querySelector(f).requestSubmit(), sfw ? '#mdForm' : '#searchForm'); await page.waitForTimeout(500); };
            await suche();
            t(await page.locator('.md-arten button').count() === 4 && await chip('').getAttribute('aria-pressed') === 'true' && await zahl() === 12 && seiten === 1, name + ': vier Knöpfe, „Alle“ zeigt alles (' + await zahl() + ')');
            t(await page.evaluate(() => [...document.querySelectorAll('.md-arten button')].every(b => b.getBoundingClientRect().height >= 28 && parseFloat(getComputedStyle(b).fontSize) >= 12) && document.documentElement.scrollWidth <= document.documentElement.clientWidth), name + ': Größe, kein Querscrollen');
            await chip('video').click(); await page.waitForTimeout(700);
            t(await zahl() === 9 && seiten === 3, name + ': Videos: mp4, webm, Galerie mit Video; lädt nach, bis genug da ist (' + await zahl() + ', Seiten ' + seiten + ')');
            await page.locator(res + ' [data-i="2"]').click();
            t(await page.locator(lb).isVisible(), name + ': Großansicht öffnet den gefilterten Treffer');
            const text = await page.locator(lb).innerText(); t(sfw ? text.includes('#111') : /111/.test(await page.locator(lb).innerHTML()), name + ': richtiger Beitrag in der Großansicht');
            await page.keyboard.press('Escape');
            if (shots) await page.screenshot({ path: path.join(shots, 'art_' + mode + '_' + w + '.png') });
            await chip('gif').click(); await page.waitForTimeout(700);
            t(await zahl() >= 3 && seiten <= 7, name + ': GIFs, höchstens vier Seiten von selbst (' + await zahl() + ', Seiten ' + seiten + ')');
            await chip('bild').click(); await page.waitForTimeout(200);
            t(await zahl() >= 24 && !/GIF|mp4|webm/.test((await page.locator(res + ' [data-i]').evaluateAll(l => l.slice(0, 8).map(e => e.textContent))).join()), name + ': Bilder ohne Videos und GIFs');
            await page.reload(); await page.evaluate(() => document.querySelector('[data-tab="search"]').click()); await page.waitForTimeout(600);
            t(await chip('bild').getAttribute('aria-pressed') === 'true', name + ': Wahl bleibt nach dem Neuladen');
            art = 'bilder'; await chip('gif').click(); await page.waitForTimeout(900); await suche(); await page.waitForTimeout(900);   // vor der neuen Suche das Nachladen zur alten abwarten
            t(await zahl() === 0 && seiten === 5 && (await page.locator(res).innerText()).includes('keine GIFs dabei') && await page.locator(more).isVisible(), name + ': nichts Passendes → Hinweis und „Mehr laden“ (Seiten ' + seiten + ')');
            kaputt = true; seiten = 0; await page.locator(more).click(); await page.waitForTimeout(600);
            t(seiten === 1, name + ': nach einem Fehler nicht von selbst weiter');
            kaputt = false; await chip('').click(); await page.waitForTimeout(200);
            t(await zahl() === 40, name + ': zurück auf „Alle“ zeigt alles wieder (' + await zahl() + ')');
            t(!errors.length, name + ': keine Skriptfehler ' + errors.join(' | '));
            await ctx.close();
        }));
    } finally { clearInterval(alive); await browser.close(); srv.stdin.end(); srv.kill(); }
    console.log(fails ? fails + ' von ' + n + ' fehlgeschlagen' : n + '/' + n + ' bestanden'); process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
