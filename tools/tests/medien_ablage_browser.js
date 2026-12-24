// SPDX-License-Identifier: AGPL-3.0-only
// Medien „In meinen Speicher“ im Browser (Playwright/Chromium, Platzhalter-Bilder, gemockte Quellen): Auswahl, Bereich, Einzelknopf, Großansicht,
// Einreihen, Esc/Panik, Einstellungen, nicht verbunden, Trefferflächen.   node tools/tests/medien_ablage_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const zlib = require('zlib');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

function png(r, g, b) {   // einfarbiges 64×64-Platzhalterbild
    const crc = buf => { let c = ~0; for (const x of buf) { c ^= x; for (let k = 0; k < 8; k++) c = (c >>> 1) ^ (0xedb88320 & -(c & 1)); } return ~c >>> 0; };
    const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const body = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(body)); return Buffer.concat([len, body, c]); };
    const head = Buffer.alloc(13); head.writeUInt32BE(64, 0); head.writeUInt32BE(64, 4); head[8] = 8; head[9] = 2;
    const row = Buffer.concat([Buffer.from([0]), Buffer.from(Array(64).fill([r, g, b]).flat())]);
    return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', head), chunk('IDAT', zlib.deflateSync(Buffer.concat(Array(64).fill(row)))), chunk('IEND', Buffer.alloc(0))]);
}

// Handy: die linke Leiste ist zugeklappt – erst öffnen, dann den Bereich wählen
const reiter = async (page, sel) => { const m = page.locator('.mdl-left .mdl-toggle'); if (await m.isVisible()) await m.click(); await page.locator(sel).click(); };

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_ablage_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const line = () => new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0])));
    const info = JSON.parse(await line());
    const browser = await chromium.launch();
    try {
        const ctx = await browser.newContext({ viewport: { width: 1600, height: 1000 }, locale: 'de-DE' });
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await ctx.route(/static1\.e621\.net/, r => { const i = +((r.request().url().match(/(\d+)\.png/) || [0, 1])[1]); r.fulfill({ contentType: 'image/png', body: png(40 + i * 15, 70 + i * 9, 140) }); });
        await page.goto(info.base + '/__testlogin');
        for (const mode of ['sfw', 'nsfw']) {
            const sfw = mode === 'sfw';
            await page.goto(info.base + '/medien.php?modus=' + mode);
            await page.evaluate(() => localStorage.clear());
            await page.goto(info.base + '/medien.php');
            const tileSel = sfw ? '#mdResults [data-i]' : '#results [data-i]';
            t(await page.locator('.mda-start').isVisible() && await page.locator('.mda-start').isEnabled(), mode + ': Leiste mit „AUSWÄHLEN“');
            const bar = await page.locator('#mdaBar').boundingBox(), h1 = await page.locator('h1').first().boundingBox();
            t(bar.x > h1.x + h1.width && bar.x + bar.width > 1100, mode + ': Leiste in der rechten Seitenleiste');
            await reiter(page, sfw ? '#mdTabs [data-tab=search]' : '#tabs [data-tab=search]');
            await page.locator(sfw ? '#mdForm button[type=submit]' : '#searchForm button.btn-gold').click();
            await page.locator(tileSel).first().waitFor();
            await page.waitForFunction(s => document.querySelectorAll(s).length === 12 && document.querySelectorAll('.mda-wrap .mda-dl').length === 12, tileSel);
            t(true, mode + ': 12 Kacheln, je ein Download-Knopf');
            const box = await page.locator('.mda-dl').first().boundingBox();
            t(box.width >= 28 && box.height >= 28, mode + ': Knopf mindestens 28px');
            if (shots && sfw) await page.screenshot({ path: path.join(shots, 'kopf-1600.png') });

            await page.locator('.mda-start').click();
            const tiles = page.locator(tileSel);
            await tiles.nth(1).click();
            t(await tiles.nth(1).getAttribute('aria-pressed') === 'true' && await page.locator(sfw ? '#mdLb' : '#lb').isHidden() && (await page.locator('.mda-count').textContent()) === '1 ausgewählt', mode + ': Klick wählt aus, keine Großansicht');
            await tiles.nth(4).click({ modifiers: ['Shift'] });
            t((await page.locator('.mda-count').textContent()) === '4 ausgewählt', mode + ': Umschalt-Klick wählt den Bereich');
            await tiles.nth(6).focus(); await page.keyboard.press('Space');
            t((await page.locator('.mda-count').textContent()) === '5 ausgewählt', mode + ': Leertaste wählt aus');
            if (shots) { await page.mouse.move(0, 0); await page.screenshot({ path: path.join(shots, (sfw ? '' : 'modus2-') + 'auswahl-1600.png') }); }
            // Auswahl bleibt beim erneuten Suchen
            await page.locator(sfw ? '#mdForm button[type=submit]' : '#searchForm button.btn-gold').click();
            await page.waitForFunction(() => document.querySelectorAll('.mda-wrap.on').length === 5);
            t(true, mode + ': Auswahl bleibt nach neuer Suche');
            await page.getByRole('button', { name: 'Auswahl aufheben' }).click();
            t((await page.locator('.mda-count').textContent()) === '0 ausgewählt' && await page.getByRole('button', { name: 'In meinen Speicher', exact: true }).isDisabled(), mode + ': Auswahl aufheben');
            await page.getByRole('button', { name: 'Alle sichtbaren' }).click();
            t((await page.locator('.mda-count').textContent()) === '12 ausgewählt', mode + ': Alle sichtbaren');
            await page.getByRole('button', { name: 'In meinen Speicher', exact: true }).click();
            await page.waitForFunction(() => /12 eingereiht|von (12|13|24|25) gespeichert/.test(document.querySelector('.mda-info').textContent));
            await page.waitForFunction(() => /0 von (12|13|24|25) gespeichert/.test(document.querySelector('.mda-info').textContent), null, { timeout: 15000 });
            t(true, mode + ': eingereiht und Stand angezeigt');
            await page.keyboard.press('Escape');
            t(await page.locator('.mda-start').isVisible() && await page.locator('.mda-wrap.on').count() === 0, mode + ': Esc beendet die Auswahl');

            // Einzelknopf und Großansicht
            const req = page.waitForRequest(r => r.method() === 'POST' && (r.postData() || '').includes('act=ablage_add'));
            await page.locator('.mda-dl').first().click();
            t(!!(await req) && await page.locator(sfw ? '#mdLb' : '#lb').isHidden(), mode + ': Einzelknopf reiht ein, ohne die Großansicht zu öffnen');
            await tiles.first().click();
            await page.locator('.mda-lbdl').waitFor();
            const req2 = page.waitForRequest(r => (r.postData() || '').includes('act=ablage_add'));
            await page.locator('.mda-lbdl').click();
            t(!!(await req2), mode + ': Knopf in der Großansicht');
            await page.keyboard.press('Escape');

            // Ziel-Ordner
            t(await page.locator('#mdaOrdner option').first().textContent() === 'Main (Hauptordner)' && await page.waitForFunction(x => [...document.querySelectorAll('#mdaOrdner option')].some(o => o.textContent === 'Vorhanden') === x, !sfw, { timeout: 5000 }).then(() => true, () => false), mode + ': Ordner-Auswahl' + (sfw ? ' nennt nur eigene SFW-Ordner' : ' mit vorhandenen Ordnern'));
            // Antwort eines früheren Speicherns (nach Main) kommt an, während „Neuer Ordner …“ offen ist: Auswahl bleibt
            await page.route('**/medien.php', async r => { if ((r.request().postData() || '').includes('act=ablage_add')) await new Promise(z => setTimeout(z, 700)); await r.fallback(); });
            const spaet = page.waitForResponse(r => (r.request().postData() || '').includes('act=ablage_add'));
            await page.locator('.mda-dl').first().click();
            await page.selectOption('#mdaOrdner', '+'); await spaet; await page.waitForTimeout(200);
            t(await page.locator('#mdaOrdner').inputValue() === '+' && await page.locator('.mda-bar > input').isVisible(), mode + ': späte Antwort setzt die Ordner-Auswahl nicht zurück');
            await page.unroute('**/medien.php');
            let n0 = 0; const zaehl = r => { if ((r.postData() || '').includes('act=ablage_add')) n0++; }; page.on('request', zaehl);
            await page.locator('.mda-dl').nth(1).click();
            t(n0 === 0 && /Namen/.test(await page.locator('.mda-info').textContent()) && await page.evaluate(() => document.activeElement.placeholder === 'Name des Ordners'), mode + ': neuer Ordner ohne Namen – erst fragen');
            await page.keyboard.type(sfw ? 'Neu A' : 'Neu B');
            const req3 = page.waitForRequest(r => (r.postData() || '').includes('act=ablage_add'));
            await page.locator('.mda-dl').nth(1).click();
            t(new URLSearchParams((await req3).postData()).get('ordner') === (sfw ? 'Neu A' : 'Neu B') && await page.waitForFunction(v => document.querySelector('#mdaOrdner').value === v, sfw ? '/Neu A' : '/Neu B', { timeout: 5000 }).then(() => true, () => false), mode + ': neuer Ordner angelegt und gleich ausgewählt');
            page.off('request', zaehl);
            if (process.env.SHOT && !sfw) await page.locator('.mdl-right').screenshot({ path: process.env.SHOT });
            // Einstellungen
            await reiter(page, sfw ? '#mdTabs [data-tab=mysettings]' : '#tabs [data-tab=settings]');
            t(await page.locator('#mdaCard').isVisible() && await page.locator('#mdaForm [name=password]').inputValue() === '', mode + ': Karte „Mein Speicher“, Passwortfeld leer');
            await page.locator('#mdaLog').scrollIntoViewIfNeeded(); await page.locator('#mdaLogList li b').first().waitFor();
            t(/\S/.test(await page.locator('#mdaLogList li').first().innerText()) && await page.locator('#mdaLogList li').first().locator('.mda-logst').innerText() !== '', mode + ': Download-Verlauf mit Namen und Zustand');
            await page.locator('#mdaLogWhat').selectOption('fehler'); await page.waitForFunction(() => /Keine Einträge|Fehler/.test(document.querySelector('#mdaLogList').textContent)); await page.locator('#mdaLogWhat').selectOption('alle'); await page.locator('#mdaLogList li b').first().waitFor();
            if (shots) await page.screenshot({ path: path.join(shots, (sfw ? '' : 'modus2-') + 'einstellungen-1600.png'), fullPage: true });

            // schmal
            await page.setViewportSize({ width: 390, height: 844 });
            await reiter(page, sfw ? '#mdTabs [data-tab=search]' : '#tabs [data-tab=search]');
            await page.locator('.mdl-right .mdl-toggle').click();   // Handy: rechte Leiste aufklappen
            await page.locator('.mda-start').click();
            await page.locator(tileSel).nth(0).click(); await page.locator(tileSel).nth(2).click();
            const w = await page.evaluate(() => [document.documentElement.scrollWidth, document.querySelector('#mdaBar').getBoundingClientRect().right]);
            t(w[1] <= 390, mode + ': 390px – Leiste passt in die Breite (' + Math.round(w[1]) + ')');
            if (shots) { await page.locator('#mdaBar').scrollIntoViewIfNeeded(); await page.evaluate(() => window.scrollTo(0, 0)); await page.screenshot({ path: path.join(shots, (sfw ? '' : 'modus2-') + 'auswahl-390.png'), fullPage: true }); }
            await page.getByRole('button', { name: 'Fertig' }).click();
            await page.setViewportSize({ width: 1600, height: 1000 });
        }
        // Panik geht vor
        await reiter(page, '#tabs [data-tab=search]');
        await page.locator('.mda-start').click();
        await page.locator('#results [data-i]').first().click();
        await page.locator('#results [data-i]').first().focus();
        await page.keyboard.press('Shift+P');
        await page.waitForURL(/index\.php/);
        t(true, 'Umschalt+P: Panik geht vor');
        // nicht verbunden
        srv.stdin.write('getrennt\n'); await line();
        await page.goto(info.base + '/medien.php?modus=sfw');
        await page.goto(info.base + '/medien.php');
        t(await page.locator('.mda-start').isDisabled() && /Speicher noch nicht verbunden/.test(await page.locator('.mda-hint').textContent()), 'nicht verbunden: ruhiger Hinweis, Auswahl aus');
        await reiter(page, '#mdTabs [data-tab=search]');
        await page.locator('#mdForm button[type=submit]').click();
        await page.locator('.mda-dl').first().waitFor();
        t(await page.locator('.mda-dl').first().isDisabled(), 'nicht verbunden: Download-Knöpfe aus');
        t(errors.length === 0, 'keine Skript-Fehler ' + errors.join(' | '));
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log('\n' + (fails ? fails + ' von ' + n + ' fehlgeschlagen' : '✔ ' + n + ' Prüfungen bestanden'));
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
