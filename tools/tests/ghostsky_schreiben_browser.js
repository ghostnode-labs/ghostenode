// SPDX-License-Identifier: AGPL-3.0-only
// GhostSky im Browser, Schreiben (Playwright/Chromium): Reagieren, Fenster „Neuer Beitrag“ (Thread, Bild, Alt-Text, Linkkarte, Entwurf),
// Tastatur, Übernahme aus GhostMedia-Auswahl, 1600 und 390 px.   node tools/tests/ghostsky_schreiben_browser.js [Ordner für Bildschirmfotos]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const bild = `<svg xmlns="http://www.w3.org/2000/svg" width="800" height="500"><rect width="800" height="500" fill="hsl(200,45%,35%)"/></svg>`;
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkaPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'ghostsky_browser_server.php'), 'schreiben'], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const [w, h] of [[1600, 1100], [390, 844]]) {
            const errors = [];
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE', hasTouch: w < 500 });
            await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, route => /bsky\.app\//.test(route.request().url()) ? route.fulfill({ status: 200, contentType: 'image/svg+xml', body: bild }) : route.abort());
            const page = await ctx.newPage();
            page.on('pageerror', e => errors.push(e.message));
            page.on('dialog', d => d.accept());
            page.on('console', m => { if (/Content Security Policy/.test(m.text()) && !/report.only/i.test(m.text())) errors.push(m.text()); });
            await page.goto(info.base + '/__testlogin/' + info.owner);
            await page.goto(info.base + '/ghostsky.php');
            await page.waitForSelector('#gswList .gsw-post');
            const shot = async name => { if (shots) await page.screenshot({ path: path.join(shots, `${w}-${name}.png`) }); };
            const layout = () => page.evaluate(() => ({
                over: document.documentElement.scrollWidth - window.innerWidth,
                klein: [...document.querySelectorAll('.gsw-page .hs-shell *, .gsw-box *')].filter(e => e.offsetParent && [...e.childNodes].some(c => c.nodeType === 3 && c.textContent.trim()) && parseFloat(getComputedStyle(e).fontSize) < 12).length,
                ziele: [...document.querySelectorAll('.hs-shell button, .gsw-box button, .gsw-box label.gsw-act, .gsw-box select, .gsw-box input:not([type=file]):not([type=checkbox]), .gsw-box .gsw-check')]
                    .filter(e => e.offsetParent && !e.classList.contains('gsw-link') && e.getBoundingClientRect().height < (window.innerWidth < 500 ? 43.5 : 27.5)).map(e => e.outerHTML.slice(0, 80)),
            }));
            await page.waitForTimeout(300);
            let l = await layout();
            t(l.over <= 0 && l.klein === 0 && l.ziele.length === 0, `${w}: Start mit Schreibknöpfen ${l.over} ${l.klein} ${l.ziele.slice(0, 3).join(' | ')}`);
            await shot('start');
            const like = page.locator('#gswList [data-do="like"]').first();
            const before = await like.getAttribute('aria-pressed');
            const num = await like.locator('.gsw-n').textContent();
            await like.click();
            t(await like.getAttribute('aria-pressed') !== before && await like.locator('.gsw-n').textContent() !== num, `${w}: Gefällt mir sofort sichtbar`);
            // Fehler → zurück
            await page.route('**/ghostsky.php', r => /act=repost/.test(r.request().postData() || '') ? r.fulfill({ contentType: 'application/json', body: '{"ok":false,"error":"Beispiel-Fehler"}' }) : r.continue());
            const rp = page.locator('#gswList [data-do="repost"]').first();
            await rp.click();
            await page.waitForFunction(() => document.getElementById('gswMsg').textContent === 'Beispiel-Fehler');
            t(await rp.getAttribute('aria-pressed') === 'false', `${w}: bei Fehler zurück`);
            await page.unroute('**/ghostsky.php');
            const openNew = async () => { if (w < 500) await page.locator('[data-side="left"]').click(); await page.locator('#gswNew').click(); };
            await openNew();
            t(await page.locator('#gswCompose').isVisible(), `${w}: Fenster offen`);
            const box = await page.locator('#gswCompose').boundingBox();
            if (w > 700) {
                const left = await page.locator('.gsw-left').boundingBox();
                t(box.x >= left.x + left.width - 1 && box.x + box.width <= w - 250, `${w}: Fenster zwischen den Seitenleisten`);
            }
            await page.locator('.gsw-part textarea').first().fill('Hallo aus dem Test 🦊 #flauschig');
            t((await page.locator('.gsw-cnt').first().textContent()).startsWith('31 /'), `${w}: Zähler zählt Grapheme (${await page.locator('.gsw-cnt').first().textContent()})`);
            await page.locator('#gswAddPart').click();
            await page.locator('.gsw-part textarea').nth(1).fill('Zweiter Teil');
            await page.locator('.gsw-in-img').first().setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: PNG });
            t(await page.locator('.gsw-prev img').count() === 1, `${w}: Bildvorschau`);
            l = await layout();
            t(l.over <= 0 && l.klein === 0 && l.ziele.length === 0, `${w}: Fenster ${l.over} ${l.klein} ${l.ziele.slice(0, 3).join(' | ')}`);
            await shot('schreiben');
            await page.keyboard.press('Escape');
            t(await page.locator('#gswCompose').isHidden(), `${w}: Esc schließt`);
            const nav = async go => { if (w < 500) await page.locator('[data-side="left"]').click(); await page.locator(`.gsw-left [data-go="${go}"]`).click(); await page.waitForFunction(() => document.getElementById('gswList').getAttribute('aria-busy') === 'false'); };
            await nav('drafts');
            t((await page.locator('#gswList').textContent()).includes('Hallo aus dem Test'), `${w}: Entwurf automatisch gesichert`);
            await shot('entwuerfe');
            await page.locator('.gsw-draft-open').first().click();
            await page.waitForSelector('#gswCompose:not([hidden])');
            t(await page.locator('.gsw-part').count() === 2, `${w}: Entwurf mit beiden Teilen`);
            await page.locator('#gswSend').click();
            await page.waitForSelector('#gswCompose', { state: 'hidden' });
            t(true, `${w}: gesendet`);
            await page.waitForSelector('#gswList');
            await nav('home');
            await page.locator('#gswList [data-kind="reply"]').first().click();
            t(await page.locator('#gswReplyLine').isVisible() && await page.locator('#gswGate').isHidden(), `${w}: Antwort ohne Antwort-Regel`);
            await page.locator('#gswClose').click();
            // Übernahme aus GhostMedia: abgelaufener Beleg → ehrliche Meldung
            await page.evaluate(() => sessionStorage.setItem('gswMedien', JSON.stringify({ tokens: ['kaputt'], nsfw: '' })));
            await page.goto(info.base + '/ghostsky.php?neu=medien');
            await page.waitForFunction(() => /veraltet/.test(document.getElementById('gswMsg2').textContent));
            t(true, `${w}: Übernahme aus GhostMedia öffnet das Fenster`);
            t(errors.length === 0, `${w}: keine Skript- oder CSP-Fehler ${errors.slice(0, 2).join(' | ')}`);
            await ctx.close();
        }
    } finally { await browser.close(); srv.stdin.end(); }
    console.log(fails ? `\n${fails} von ${n} Tests FEHLGESCHLAGEN` : `\nAlle ${n} Tests bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
