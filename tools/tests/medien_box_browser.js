// SPDX-License-Identifier: AGPL-3.0-only
// Medien-Quelle „Storagebox“ im Browser (Playwright/Chromium, Farbflächen, lokaler sftp-server): Kacheln, Vorschauen, Ordner, Großansicht,
// keine fremden Knöpfe, Karte, ohne Recht nichts.   node tools/tests/medien_box_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

// Handy: die linke Leiste ist zugeklappt – erst öffnen, dann den Bereich wählen
const reiter = async (page, sel) => { const m = page.locator('.mdl-left .mdl-toggle'); if (await m.isVisible()) await m.click(); await page.locator(sel).click(); };

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_box_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const [w, h] of [[1600, 1000], [390, 844]]) {
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE' });
            const page = await ctx.newPage();
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            page.on('dialog', d => d.accept());
            await page.goto(info.base + '/__testlogin');
            await page.goto(info.base + '/medien.php?modus=nsfw');
            await page.evaluate(() => localStorage.clear());
            await page.goto(info.base + '/medien.php');
            await reiter(page, '#tabs [data-tab=search]');
            await page.evaluate(() => { const s = document.getElementById('provider'); s.value = 'eigen'; s.dispatchEvent(new Event('change', { bubbles: true })); });
            await page.locator('#searchForm button.btn-gold').click();
            await page.locator('#results [data-i]').first().waitFor();
            t(await page.locator('#results [data-i]').count() === 16, w + ': 16 Kacheln');
            await page.waitForFunction(() => { const i = [...document.querySelectorAll('#results img')]; i.forEach(x => x.loading = 'eager'); return i.length === 16 && i.every(x => x.complete && x.naturalWidth > 0 && !x.src.includes('box-wait')); }, null, { timeout: 60000 });
            t(true, w + ': alle Vorschauen geladen (auch nach Wartezustand)');
            t(await page.locator('#rating').isHidden() && (await page.locator('#order option').allTextContents()).join() === 'neueste,älteste,Name,zufällig', w + ': eigene Sortierung, kein Bewertungsfeld');
            t(await page.locator('#boxFolder option').count() === 4 && await page.locator('#saveSearch').isDisabled(), w + ': Ordnerauswahl, Merken aus');
            t(await page.locator('.mda-dl').count() === 0, w + ': keine Download-Knöpfe auf den Kacheln');
            t((await page.locator('.mda-start').count()) === 0 || await page.locator('.mda-start').isDisabled(), w + ': AUSWÄHLEN ist hier aus');
            await page.evaluate(() => window.scrollTo(0, 0));
            if (shots) await page.screenshot({ path: path.join(shots, 'raster-' + w + '.png'), fullPage: w < 500 });
            await page.locator('#boxFolder').selectOption('Muster');
            await page.waitForFunction(() => document.querySelectorAll('#results [data-i]').length === 8);
            t(true, w + ': Ordner „Muster“ mit Unterordner: 8');
            await page.locator('#q').fill('kurz'); await page.locator('#searchForm button.btn-gold').click();
            await page.waitForFunction(() => document.querySelectorAll('#results [data-i]').length === 1);
            await page.locator('#results [data-i]').first().click();
            await page.locator('#lbSide .ns-acts').waitFor();
            const acts = (await page.locator('#lbSide .ns-acts button, #lbSide .ns-acts a').allTextContents()).join('|');
            t(/Melden/.test(acts) && /Ausblenden/.test(acts) && !/Favorit|Original|Link|Discord|Seite|Speicher/.test(acts), w + ': Knöpfe: ' + acts);
            t(!(await page.locator('#lbSide').textContent()).includes('storagebox.de'), w + ': keine Box-Angaben');
            await page.locator('#lbSide button', { hasText: 'Melden' }).click();
            const bb = await page.locator('#mbxSend').boundingBox();
            t(await page.locator('#mbxReason').isVisible() && bb.height >= 44, w + ': Meldefeld, Ziel 44 px');
            if (shots) await page.screenshot({ path: path.join(shots, 'gross-' + w + '.png') });
            await page.keyboard.press('Escape');
            await reiter(page, '#tabs [data-tab=settings]');
            await page.locator('#mbxCard').scrollIntoViewIfNeeded();
            const small = await page.evaluate(() => [...document.querySelectorAll('#mbxCard button:not([hidden]), #mbxCard input, #mbxCard summary')].filter(e => e.getBoundingClientRect().height < 28).length);
            const font = await page.evaluate(() => Math.min(...[...document.querySelectorAll('#mbxCard, #mbxCard *')].map(e => parseFloat(getComputedStyle(e).fontSize))));
            t(small === 0 && font >= 12, w + ': Karte: Ziele ≥ 28 px, Text ≥ 12 px');
            t(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), w + ': kein Querscrollen');
            if (shots) await page.locator('#mbxCard').screenshot({ path: path.join(shots, 'karte-' + w + '.png') });
            t(errors.length === 0, w + ': keine Skriptfehler ' + errors.join(';'));
            await ctx.close();
        }
        const ctx = await browser.newContext();
        const page = await ctx.newPage();
        await page.goto(info.base + '/__testlogin?o=1');
        await page.goto(info.base + '/medien.php?modus=nsfw');
        await page.goto(info.base + '/medien.php');
        const html = await page.content();
        t(html.includes('nsData') && !/storagebox|"eigen"|medien-box|mbxText|mbxCard|q-speicherbox/i.test(html), 'ohne Recht: Quelle steht nirgends (HTML, Daten, Liste, Startansicht)');
        const res = await page.request.get(info.base + '/medien.php?box=' + 'a'.repeat(24) + '&k=t');
        t((res.headers()['content-type'] || '').startsWith('text/html'), 'ohne Recht: Parameter wie unbekannt');
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log(n + ' Prüfungen, ' + fails + ' Fehler');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
