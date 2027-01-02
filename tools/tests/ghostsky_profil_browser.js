// SPDX-License-Identifier: AGPL-3.0-only
// GhostSky im Browser, Profil und Ordnung (Playwright/Chromium): Menüs, Stummschalten, Blockieren mit Rückfrage, Ausblenden, Melden,
// stumme Wörter, Feeds per Tastatur, Profil bearbeiten; 1600 und 390 px.   node tools/tests/ghostsky_profil_browser.js [Ordner für Bildschirmfotos]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const bild = '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="300"><rect width="800" height="300" fill="hsl(200,45%,35%)"/></svg>';

(async () => {
    const browser = await chromium.launch();
    try {
        for (const [w, h] of [[1600, 1100], [390, 844]]) {
            const srv = spawn('php', [path.join(__dirname, 'ghostsky_browser_server.php'), 'ordnung'], { stdio: ['pipe', 'pipe', 'inherit'] });
            const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
            const errors = [], dialogs = [];
            let answer = true;
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE', hasTouch: w < 500 });
            await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, route => /bsky\.app\//.test(route.request().url()) ? route.fulfill({ status: 200, contentType: 'image/svg+xml', body: bild }) : route.abort());
            const page = await ctx.newPage();
            page.on('pageerror', e => errors.push(e.message));
            page.on('dialog', d => { dialogs.push(d.message()); if (answer) d.accept(); else d.dismiss(); });
            page.on('console', m => { if (/Content Security Policy/.test(m.text()) && !/report.only/i.test(m.text())) errors.push(m.text()); });
            await page.goto(info.base + '/__testlogin/' + info.owner);
            await page.goto(info.base + '/ghostsky.php');
            await page.waitForSelector('#gswList .gsw-post');
            const shot = async name => { if (shots) await page.screenshot({ path: path.join(shots, `${w}-${name}.png`) }); };
            const layout = () => page.evaluate(() => ({
                over: document.documentElement.scrollWidth - window.innerWidth,
                klein: [...document.querySelectorAll('.gsw-page .hs-shell *, .gsw-box *')].filter(e => e.offsetParent && [...e.childNodes].some(c => c.nodeType === 3 && c.textContent.trim()) && parseFloat(getComputedStyle(e).fontSize) < 12).length,
                ziele: [...document.querySelectorAll('.hs-shell button, .hs-shell summary, .gsw-box button, .gsw-box select, .hs-shell select, .hs-shell input:not([type=hidden]):not([type=checkbox]), .hs-shell .gsw-check')]
                    .filter(e => e.offsetParent && !e.classList.contains('gsw-link') && e.getBoundingClientRect().height > 0 && e.getBoundingClientRect().height < (window.innerWidth < 500 ? 43.5 : 27.5)).map(e => e.outerHTML.slice(0, 90)),
            }));
            const check = async name => { await page.waitForTimeout(250); const l = await layout(); t(l.over <= 0 && l.klein === 0 && l.ziele.length === 0, `${w}: ${name} – Breite ${l.over}, klein ${l.klein} ${l.ziele.slice(0, 3).join(' | ')}`); await shot(name); };
            const said = text => page.waitForFunction(x => document.getElementById('gswMsg').textContent.includes(x), text);
            const nav = async name => {
                if (w < 500) await page.click('.gsw-left .hs-side-toggle');
                await page.click(`.gsw-left [data-go="${name}"]`);
                await page.waitForFunction(() => document.getElementById('gswList').getAttribute('aria-busy') === 'false');
            };

            // Menü am fremden Beitrag
            const post = page.locator('#gswList .gsw-post', { hasText: 'Ein Video und eine Karte' }).first();
            await post.locator('.gsw-menu > summary').click();
            await page.waitForTimeout(150);
            const box = await post.locator('.gsw-menu-box').boundingBox();
            t(box.x >= 0 && box.x + box.width <= w, `${w}: Menü liegt ganz im Fenster`);
            await check('menue');
            await page.keyboard.press('Escape');
            t(await post.locator('.gsw-menu[open]').count() === 0, `${w}: Escape schließt das Menü`);
            // Blockieren mit Rückfrage
            answer = false;
            await post.locator('.gsw-menu > summary').click();
            await post.locator('[data-ord="blockactor"]').click();
            t(dialogs.some(d => d.includes('öffentlich sichtbar')), `${w}: Rückfrage beim Blockieren nennt die Sichtbarkeit`);
            answer = true;
            await page.keyboard.press('Escape');
            // Melden
            await post.locator('.gsw-menu > summary').click();
            await post.locator('[data-ord="report"]').click();
            await page.waitForSelector('#gswReport:not([hidden])');
            await check('melden');
            const dlg = await page.locator('#gswReport .gsw-box').boundingBox();
            if (w > 700) { const l = await page.locator('.gsw-left').boundingBox(); const r = await page.locator('.gsw-right').boundingBox(); t(dlg.x >= l.x + l.width - 1 && dlg.x + dlg.width <= r.x + 1, `${w}: Fenster zwischen den Seitenleisten`); }
            await page.selectOption('#gswReport [name="reason"]', 'spam');
            await page.fill('#gswReport [name="text"]', 'Werbung');
            dialogs.length = 0;
            await page.click('#gswReport [type="submit"]');
            await said('Meldung gesendet');
            t(dialogs.length === 1 && await page.locator('#gswReport[hidden]').count() === 1, `${w}: Melden mit Bestätigung`);
            // Ausblenden und zurück
            await post.locator('.gsw-menu > summary').click();
            await post.locator('[data-ord="hidepost"]').click();
            await page.waitForSelector('.gsw-undo');
            await page.click('.gsw-undo button');
            await said('Wieder eingeblendet');
            t(await page.locator('.gsw-undo').count() === 0, `${w}: Ausblenden und Rückgängig`);

            // Übersichten
            await nav('order');
            await page.waitForSelector('#gswList [data-ord="muteactor"]');
            await check('stumm');
            await page.click('#gswHead [data-tab="blocked"]');
            await page.waitForSelector('#gswList [data-ord="blockactor"]');
            await check('blockiert');
            await page.click('#gswHead [data-tab="words"]');
            await page.waitForSelector('#gswHead [data-ordform="word_save"]');
            await page.fill('#gswHead [name="value"]', 'きつね');
            await page.selectOption('#gswHead [name="expiry"]', '24h');
            await page.click('#gswHead [type="submit"]');
            await page.waitForFunction(() => document.getElementById('gswList').textContent.includes('きつね'));
            t(await page.locator('#gswList form').count() === 0, `${w}: Änderungs-Formular erst beim Klick`);
            await page.locator('#gswList .gsw-wedit').last().click();
            t(await page.inputValue('#gswList .gsw-wform [name="value"]') === 'Spoiler' && await page.isChecked('#gswList .gsw-wform [name="nofollow"]'), `${w}: Formular trägt die Werte des Eintrags`);
            await check('woerter');
            await page.selectOption('#gswList .gsw-wform [name="target"]', 'tag');
            await page.click('#gswList .gsw-wform [type="submit"]');
            await page.waitForFunction(() => document.getElementById('gswList').textContent.includes('Nur Tags'));
            await page.click('#gswHead [data-tab="hidden"]');
            await page.waitForFunction(() => document.getElementById('gswList').textContent.includes('Keine ausgeblendeten'));

            // Feeds per Tastatur
            await nav('feeds');
            await page.waitForSelector('#gswList [data-ord="feed_move"]');
            await check('feeds');
            const order = () => page.locator('#gswList .gsw-feedrow b').allTextContents();
            const before = await order();
            await page.focus('#gswList [data-ord="feed_move"][data-dir="runter"][data-id="2"]');
            await page.keyboard.press('Enter');
            await page.waitForFunction(() => document.querySelectorAll('#gswList .gsw-feedrow b')[2]?.textContent === 'Fuchs-Feed');
            const focus = await page.evaluate(() => document.activeElement.dataset.id + ':' + document.activeElement.dataset.ord);
            t(focus.startsWith('2:'), `${w}: Reihenfolge per Tastatur, Fokus bleibt beim Eintrag (${before.join(',')} → ${(await order()).join(',')} · ${focus})`);
            await nav('home');
            await page.waitForSelector('#gswHead .gsw-tabs');
            const tabs = (await page.locator('#gswHead .gsw-chip').allTextContents()).join(',');
            t(tabs === 'Folge ich,Freunde,Fuchs-Feed', `${w}: Start-Reiter folgen der Reihenfolge (${tabs})`);

            // Profil
            await nav('me');
            await page.waitForSelector('#gswHead [data-go="edit"]');
            await check('profil');
            await page.click('#gswHead [data-go="edit"]');
            await page.waitForSelector('.gsw-edit');
            await page.fill('.gsw-edit [name="name"]', 'Alice Neu');
            await page.fill('.gsw-edit [name="pronouns"]', 'sie/ihr');
            t(await page.locator('.gsw-edit .gsw-cnt').first().textContent() === '9 / 64', `${w}: Zähler`);
            await check('profil-bearbeiten');
            // Konflikt: anderswo geändert (hier: die Marke des Formulars ist veraltet) – Getipptes bleibt, der aktuelle Stand steht daneben
            await page.evaluate(() => { document.querySelector('.gsw-edit [name="cid"]').value = 'veraltet'; });
            await page.click('.gsw-edit [type="submit"]');
            await page.waitForSelector('.gsw-edit .gsw-current');
            const kept = await page.inputValue('.gsw-edit [name="name"]'), side = await page.locator('.gsw-edit .gsw-current b').first().textContent();
            t(kept === 'Alice Neu' && side === 'Alice Beispiel', `${w}: Konflikt behält den getippten Text (${kept} | ${side})`);
            await page.locator('.gsw-edit .gsw-current').first().scrollIntoViewIfNeeded();
            await check('profil-konflikt');
            await page.click('.gsw-edit [type="submit"]');
            await said('Profil gespeichert');
            t(true, `${w}: Profil gespeichert`);
            await page.waitForSelector('#gswHead .gsw-profile');
            // fremdes Profil
            await nav('home');
            await page.locator('#gswList .gsw-who', { hasText: 'Bert' }).first().click();
            await page.waitForSelector('#gswHead .gsw-menu');
            await page.locator('#gswHead .gsw-menu > summary').click();
            await page.waitForTimeout(150);
            const pbox = await page.locator('#gswHead .gsw-menu-box').boundingBox();
            t(pbox.x >= 0 && pbox.x + pbox.width <= w, `${w}: Menü im Profil liegt ganz im Fenster`);
            await check('profil-fremd');
            await page.locator('#gswHead [data-ord="muteactor"]').click();
            await said('Stummgeschaltet.');
            t(errors.length === 0, `${w}: keine Fehler ${errors.join(' | ')}`);
            await ctx.close();
            srv.stdin.end();
        }
    } finally {
        await browser.close();
    }
    console.log(fails ? `\n${fails} von ${n} fehlgeschlagen` : `\nAlle ${n} bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
