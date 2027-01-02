// SPDX-License-Identifier: AGPL-3.0-only
// GhostSky im Browser (Playwright/Chromium, Bilder per route() nachgestellt): Ansichten, Nachladen, Großansicht, Tastatur, 1600 und 390 px.
//   node tools/tests/ghostsky_browser.js [Ordner für Bildschirmfotos]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const bild = h => `<svg xmlns="http://www.w3.org/2000/svg" width="800" height="500"><rect width="800" height="500" fill="hsl(${h},45%,35%)"/><circle cx="400" cy="250" r="140" fill="hsl(${h + 40},60%,60%)"/></svg>`;

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'ghostsky_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const [w, h] of [[1600, 1100], [390, 844]]) {
            const errors = [], fremd = [];
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE', hasTouch: w < 500 });
            await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, route => {
                const u = route.request().url();
                fremd.push(u);
                if (/^https:\/\/(cdn|video)\.bsky\.app\//.test(u) && !u.endsWith('.m3u8')) return route.fulfill({ status: 200, contentType: 'image/svg+xml', body: bild(u.length * 7 % 300) });
                return route.abort();
            });
            const page = await ctx.newPage();
            page.on('pageerror', e => errors.push(e.message));
            page.on('console', m => { if (/Content Security Policy/.test(m.text()) && !/Report Only|report-only/i.test(m.text())) errors.push(m.text()); });
            await page.goto(info.base + '/__testlogin/' + info.owner);
            await page.goto(info.base + '/ghostsky.php');
            await page.waitForSelector('#gswList .gsw-post');
            const shot = async name => { if (shots) await page.screenshot({ path: path.join(shots, `${w}-${name}.png`), fullPage: false }); };
            const layout = () => page.evaluate(() => ({
                over: document.documentElement.scrollWidth - window.innerWidth,
                klein: [...document.querySelectorAll('.gsw-page .hs-shell *')].filter(e => e.childNodes.length && [...e.childNodes].some(c => c.nodeType === 3 && c.textContent.trim()) && e.offsetParent && parseFloat(getComputedStyle(e).fontSize) < 12).length,
                ziele: [...document.querySelectorAll('.hs-shell button, .hs-shell a.btn, .hs-shell input:not([type=hidden]):not([type=checkbox]), .hs-shell select')].filter(e => e.offsetParent && !e.classList.contains('gsw-link') && e.getBoundingClientRect().height < (window.innerWidth < 500 ? 43.5 : 27.5)).map(e => e.outerHTML.slice(0, 90)),
            }));
            await page.waitForTimeout(400);
            let l = await layout();
            t(l.over <= 0, `${w}: kein seitliches Scrollen (${l.over})`);
            t(l.klein === 0, `${w}: Text mindestens 12px`);
            t(l.ziele.length === 0, `${w}: Trefferflächen ${l.ziele.slice(0, 3).join(' | ')}`);
            const m = await page.evaluate(() => ({
                rand: [...document.querySelectorAll('.gsw-shell > *')].filter(e => e.offsetParent).map(e => [Math.round(e.getBoundingClientRect().left), Math.round(window.innerWidth - e.getBoundingClientRect().right)]),
                hoch: Math.max(...[...document.querySelectorAll('.gsw-img img, .gsw-video video')].map(e => e.getBoundingClientRect().height)),
                fuss: [...document.querySelectorAll('.gsw-post footer')].map(f => new Set([...f.querySelectorAll('.gsw-count, .gsw-act')].map(e => Math.round((e.getBoundingClientRect().top + e.getBoundingClientRect().bottom) / 20))).size),
            }));
            t(m.rand.every(([a, b]) => a >= 15 && b >= 15), `${w}: Seitenabstand ${JSON.stringify(m.rand.slice(0, 3))}`);
            t(m.hoch <= 421, `${w}: Bilder und Videos höchstens 420px (${Math.round(m.hoch)})`);
            t(m.fuss.every(z => z === 1), `${w}: Aktionen in einer Zeile ${m.fuss}`);
            await shot('start');
            await page.locator('#gswList .gsw-img').first().click();
            t(await page.locator('#gswLb').isVisible(), `${w}: Großansicht offen`);
            await shot('gross');
            await page.keyboard.press('Escape');
            t(await page.locator('#gswLb').isHidden(), `${w}: Esc schließt`);
            await page.waitForFunction(() => document.getElementById('gswList').textContent.includes('Zweite Seite'), null, { timeout: 5000 }).catch(() => {});
            if (!(await page.locator('#gswList').textContent()).includes('Zweite Seite')) await page.locator('#gswMore').click();
            await page.waitForFunction(() => document.getElementById('gswList').textContent.includes('Zweite Seite'));
            t(true, `${w}: nachgeladen`);
            const nav = async go => {
                if (w < 500) await page.locator('[data-side="left"]').click();
                await page.locator(`.gsw-left [data-go="${go}"]`).click();
                await page.waitForFunction(() => document.getElementById('gswList').getAttribute('aria-busy') === 'false');
                await page.waitForTimeout(150);
            };
            await page.locator('#gswList .gsw-post[data-open]').first().focus();
            await page.keyboard.press('Enter');
            await page.waitForSelector('.gsw-main');
            t(true, `${w}: Enter auf dem Beitrag öffnet ihn`); await shot('beitrag');
            await nav('home');
            await page.locator('#gswList .gsw-post[data-open] .gsw-text').first().click({ position: { x: 3, y: 3 } });
            await page.waitForSelector('.gsw-main');
            t(true, `${w}: Klick auf den Beitrag öffnet ihn`);
            await nav('me');
            t((await page.locator('#gswHead h2').textContent()).includes('Alice'), `${w}: eigenes Profil`); await shot('profil');
            await nav('search');
            await page.locator('#gswHead input[name="q"]').fill('fuchs');
            await page.locator('#gswHead input[name="q"]').press('Enter');
            await page.waitForSelector('#gswList .gsw-post');
            l = await layout(); t(l.over <= 0 && l.ziele.length === 0, `${w}: Suche ${l.ziele.slice(0, 2).join(' | ')}`); await shot('suche');
            await nav('notifications'); t(await page.locator('#gswList .gsw-row').count() === 2, `${w}: Mitteilungen`); await shot('mitteilungen');
            for (const g of ['trends', 'bookmarks', 'lists']) { await nav(g); t(await page.locator('#gswList article').count() > 0, `${w}: ${g}`); }
            await page.goBack();
            await page.waitForFunction(() => document.getElementById('gswList').getAttribute('aria-busy') === 'false');
            t(true, `${w}: Zurück`);
            await page.goto(info.base + '/ghostsky.php');
            await page.keyboard.press('Tab');
            await page.waitForSelector('#gswList .gsw-post');
            if (w < 500) await page.locator('[data-side="right"]').click();
            await shot('konten');
            t(errors.length === 0, `${w}: keine Skript- oder CSP-Fehler ${errors.slice(0, 2).join(' | ')}`);
            t(fremd.every(u => /^https:\/\/(cdn|video)\.bsky\.app\//.test(u) || /fonts\.(googleapis|gstatic)/.test(u)), `${w}: fremde Abrufe nur zu Bluesky-Bildern ${fremd.filter(u => !/bsky\.app/.test(u)).slice(0, 3)}`);
            await ctx.close();
        }
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log(fails ? `\n${fails} von ${n} Tests FEHLGESCHLAGEN` : `\nAlle ${n} Tests bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
