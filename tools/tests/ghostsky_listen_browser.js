// SPDX-License-Identifier: AGPL-3.0-only
// GhostSky im Browser, Listen bis Live-Status (Playwright/Chromium): Reiter, Anlegen, Mitglieder, „Zu Liste hinzufügen“, Sperrliste,
// Starterpaket mit „Allen folgen“, Label-Dienste, Live-Status; 1600 und 390 px.   node tools/tests/ghostsky_listen_browser.js [Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const bild = '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="hsl(200,45%,35%)"/></svg>';

(async () => {
    const browser = await chromium.launch();
    try {
        for (const [w, h] of [[1600, 1100], [390, 844]]) {
            const srv = spawn('php', [path.join(__dirname, 'ghostsky_browser_server.php'), 'listen'], { stdio: ['pipe', 'pipe', 'inherit'] });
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
            const shot = async name => { if (shots) await page.screenshot({ path: path.join(shots, `${w}-${name}.png`), fullPage: true }); };
            const layout = () => page.evaluate(() => ({
                over: document.documentElement.scrollWidth - window.innerWidth,
                klein: [...document.querySelectorAll('.gsw-page .hs-shell *, .gsw-box *')].filter(e => e.offsetParent && [...e.childNodes].some(c => c.nodeType === 3 && c.textContent.trim()) && parseFloat(getComputedStyle(e).fontSize) < 12).length,
                ziele: [...document.querySelectorAll('.hs-shell button, .hs-shell summary, .hs-shell a.btn, .hs-shell a.gsw-live, .gsw-box button, .hs-shell select, .hs-shell input:not([type=hidden]):not([type=checkbox]), .hs-shell .gsw-check, .gsw-box .gsw-check')]
                    .filter(e => e.offsetParent && !e.classList.contains('gsw-link') && e.getBoundingClientRect().height > 0 && e.getBoundingClientRect().height < (window.innerWidth < 500 ? 43.5 : 27.5)).map(e => e.outerHTML.slice(0, 90)),
            }));
            const check = async name => { await page.waitForTimeout(250); const l = await layout(); t(l.over <= 0 && l.klein === 0 && l.ziele.length === 0, `${w}: ${name} – Breite ${l.over}, klein ${l.klein} ${l.ziele.slice(0, 3).join(' | ')}`); await shot(name); };
            const said = text => page.waitForFunction(x => document.getElementById('gswMsg').textContent.includes(x), text);
            const idle = () => page.waitForFunction(() => document.getElementById('gswList').getAttribute('aria-busy') === 'false');
            const has = text => page.waitForFunction(x => (document.getElementById('gswHead').textContent + document.getElementById('gswList').textContent).includes(x), text);
            const nav = async name => {
                if (w < 500) await page.click('.gsw-left .hs-side-toggle');
                await page.click(`.gsw-left [data-go="${name}"]`);
                await idle();
            };

            // Listen
            await nav('lists');
            await has('Freunde');
            await check('listen');
            await page.click('#gswHead .gsw-new-item > summary');
            await page.fill('#gswHead [name="name"]', 'Neue Füchse');
            await check('liste-neu');
            await page.click('#gswHead .gsw-edit [type="submit"]');
            await said('Liste angelegt');
            await has('Neue Füchse');
            t(await page.locator('#gswHead [data-ordform="member"]').count() === 0, `${w}: neue Liste öffnet mit Beiträgen`);
            await page.click('#gswHead [data-tab="people"]');
            await page.waitForSelector('#gswHead [data-ordform="member"]');
            await page.fill('#gswHead [name="actor"]', 'dora.beispiel.de');
            await page.click('#gswHead [data-ordform="member"] [type="submit"]');
            await said('Zur Liste hinzugefügt');
            await page.waitForSelector('#gswList [data-ord="member"]');
            await check('liste-mitglieder');
            dialogs.length = 0;
            await page.click('#gswList [data-ord="member"]');
            await said('Aus der Liste entfernt');
            t(dialogs.length === 1, `${w}: Entfernen mit Rückfrage`);
            answer = false;
            await page.click('#gswHead [data-ord="list_delete"]');
            t(dialogs.some(d => d.includes('löschen')), `${w}: Löschen fragt nach`);
            answer = true;
            await page.click('#gswHead [data-go="listedit"]');
            await page.waitForSelector('.gsw-edit');
            await check('liste-bearbeiten');
            await page.fill('.gsw-edit [name="description"]', 'Beschreibung neu');
            await page.click('.gsw-edit [type="submit"]');
            await said('Gespeichert');
            await page.waitForSelector('#gswHead [data-ord="list_delete"]');
            await page.click('#gswHead [data-ord="list_delete"]');
            await said('Liste gelöscht');
            t(true, `${w}: Liste gelöscht, zurück zur Übersicht`);

            // Sperrlisten
            await nav('lists');
            await page.click('#gswHead [data-tab="mod"]');
            await has('Sperrliste gegen Werbung');
            await check('sperrlisten');
            await page.fill('#gswHead [data-open-form] [name="adresse"]', 'https://bsky.app/profile/bert.beispiel.de/lists/sperre');
            await page.click('#gswHead [data-open-form] [type="submit"]');
            await page.waitForSelector('#gswHead [data-ord="list_block"]');
            await check('sperrliste');
            dialogs.length = 0;
            await page.click('#gswHead [data-ord="list_block"]');
            await said('Liste blockiert');
            t(dialogs.length === 1 && dialogs[0].includes('öffentlich') && dialogs[0].includes('1'), `${w}: Blockieren mit Rückfrage und Anzahl`);

            // Starterpaket
            await nav('lists');
            await page.click('#gswHead [data-tab="packs"]');
            await has('Fuchsrudel');
            await check('pakete');
            await page.click('#gswList [data-go="pack"]');
            await page.waitForSelector('#gswHead [data-ord="followplan"]');
            await check('paket');
            dialogs.length = 0;
            await page.click('#gswHead [data-ord="followplan"]');
            await said('Personen gefolgt');
            t(dialogs.length === 1 && dialogs[0].includes('2'), `${w}: Allen folgen mit genauer Zahl (${dialogs[0]})`);
            await check('paket-gefolgt');

            // Zu Liste hinzufügen aus dem Profil, Live-Kennzeichen
            await page.locator('#gswList .gsw-who', { hasText: 'Emil' }).first().click();
            await page.waitForSelector('#gswHead .gsw-menu');
            await page.locator('#gswHead .gsw-menu > summary').click();
            await page.click('#gswHead [data-ord="lists_for"]');
            await page.waitForSelector('#gswLBody input');
            await check('zu-liste');
            const dlg = await page.locator('#gswLists .gsw-box').boundingBox();
            if (w > 700) { const l = await page.locator('.gsw-left').boundingBox(); const r = await page.locator('.gsw-right').boundingBox(); t(dlg.x >= l.x + l.width - 1 && dlg.x + dlg.width <= r.x + 1, `${w}: Fenster zwischen den Seitenleisten`); }
            await page.locator('#gswLBody input').first().check();
            await page.waitForFunction(() => document.getElementById('gswLMsg').textContent.includes('hinzugefügt'));
            t(await page.locator('#gswLBody input').first().getAttribute('data-rec') !== '', `${w}: Häkchen merkt sich den Eintrag`);
            await page.keyboard.press('Escape');
            t(await page.locator('#gswLists[hidden]').count() === 1, `${w}: Escape schließt`);
            await nav('lists');
            await has('Freunde');
            await page.locator('#gswList [data-go="list"]', { hasText: 'Freunde' }).click();
            await page.waitForSelector('#gswHead [data-tab="people"]');
            await page.click('#gswHead [data-tab="people"]');
            await page.waitForSelector('#gswList .gsw-who');
            await page.locator('#gswList .gsw-who', { hasText: 'Dora' }).first().click();
            await page.waitForSelector('.gsw-livecard');
            await check('live-profil');

            // Label-Dienste
            await nav('order');
            await page.click('#gswHead [data-tab="labels"]');
            await page.waitForSelector('.gsw-labs');
            await page.locator('.gsw-labs summary').first().click();
            t(!(await page.locator('#gswHead').textContent()).includes('nicht abrufbar'), `${w}: kein Hinweis, solange alle Angaben da sind`);
            await check('labeler');
            await page.selectOption('.gsw-labs select[data-label="spoiler"]', 'hide');
            await said('Gespeichert');
            await page.click('.gsw-ghost [data-ord="labeler_set"]');
            await said('Label-Dienst abonniert');
            t(await page.locator('.gsw-ghost .gsw-tag').textContent() === 'abonniert', `${w}: GhostLabels abonniert`);

            // Live
            await nav('me');
            await page.click('#gswHead [data-go="live"]');
            await page.waitForSelector('[data-ordform="live_set"]');
            await check('live');
            await page.fill('[data-ordform="live_set"] [name="url"]', 'https://twitch.beispiel.de/alice');
            await page.fill('[data-ordform="live_set"] [name="title"]', 'Wir bauen');
            await page.click('[data-ordform="live_set"] [type="submit"]');
            await said('als live markiert');
            await page.waitForSelector('[data-ord="live_end"]');
            await check('live-an');
            await page.click('[data-ord="live_end"]');
            await said('beendet');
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
