// SPDX-License-Identifier: AGPL-3.0-only
// Video-Downloader in GhostMedia im Browser (Playwright/Chromium, Attrappe statt yt-dlp): Kasten, Einreihen, Live-Zeilen, Abruf, Löschen,
// Knopf auf YouTube-Kacheln, Freund nur mit Twitch, Kanal-Karte, Trefferflächen, 390px.   node tools/tests/video_dl_browser.js [Bild.png]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shot = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'video_dl_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const line = () => new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0])));
    const info = JSON.parse(await line());
    const cmd = async c => { const p = line(); srv.stdin.write(c + '\n'); await p; };
    const browser = await chromium.launch();
    try {
        const errors = [];
        const open = async id => {
            const ctx = await browser.newContext({ viewport: { width: 1600, height: 1100 }, locale: 'de-DE', acceptDownloads: true });
            const page = await ctx.newPage();
            page.on('pageerror', e => errors.push(e.message));
            page.on('dialog', d => d.accept());
            await page.goto(info.base + '/__testlogin/' + id);
            await page.goto(info.base + '/medien.php');
            return page;
        };
        const page = await open(info.owner);
        // mit Auswahl-Kasten steckt der Downloader eingeklappt darin
        const auf = async () => { const d = page.locator('.mdw-video'); if (await d.count() && await d.getAttribute('open') === null) await d.locator('summary').click(); };
        t(await page.locator('#mdwBox .mdw-video').count() === 1 && await page.locator('#vdlBox').isHidden(), 'im Auswahl-Kasten eingeklappt: „Video per Link laden“');
        await auf();
        t(await page.locator('#vdlBox').isVisible() && /Nur für dich privat/.test(await page.locator('#vdlBox').innerText()) && /US-Anbieter/.test(await page.locator('#vdlBox').innerText()), 'Besitzerin: Kasten mit Hinweisen');
        const box = await page.locator('#vdlBox').boundingBox(), h1 = await page.locator('h1').first().boundingBox();
        t(box.x > h1.x + h1.width, 'Kasten steht in der rechten Leiste');
        t((await page.locator('#vdlQual option').allTextContents()).join('|') === 'Beste (bis 4K)|Beste bis 1080p|720p|Nur Ton (MP3)|Nur Ton (Original, M4A/Opus)', 'Qualitäten');
        let ok = true;
        for (const s of ['#vdlUrl', '#vdlQual', '#vdlZiel', '#vdlForm button']) ok = ok && (await page.locator(s).boundingBox()).height >= 28;
        t(ok, 'Trefferflächen mindestens 28px');
        await page.fill('#vdlUrl', 'https://example.org/x'); await page.locator('#vdlForm button').click();
        await page.waitForFunction(() => /geht nicht/.test(document.querySelector('#vdlMsg').textContent));
        t(true, 'falsche Adresse: klare Meldung');
        await page.fill('#vdlUrl', 'https://youtu.be/aaaaaaaaaaa'); await page.locator('#vdlForm button').click();
        await page.locator('#vdlList li.st-neu').waitFor();
        t(await page.inputValue('#vdlUrl') === '', 'eingereiht, Zeile „Wartet“, Feld geleert');
        await cmd('lauf');
        await page.locator('#vdlList li.st-fertig a').waitFor({ timeout: 15000 });
        const dl = page.waitForEvent('download');
        await page.locator('#vdlList li.st-fertig a').click();
        t((await dl).suggestedFilename() === 'youtube_aaaaaaaaaaa.mp4', 'fertig: „Auf mein Gerät“ lädt die Datei');
        // Speicher-Ziel nutzt die vorhandene Ordner-Auswahl
        await page.selectOption('#vdlZiel', 'speicher');
        t(await page.locator('#vdlOrdnerHint').isVisible(), 'Hinweis zum Ordner');
        await page.selectOption('#mdaOrdner', '+'); await page.locator('.mda-bar > input').fill('Musik');
        const req = page.waitForRequest(r => (r.postData() || '').includes('act=vdl_add'));
        await page.fill('#vdlUrl', 'https://youtu.be/bbbbbbbbbbb'); await page.locator('#vdlForm button').click();
        const q = new URLSearchParams((await req).postData());
        t(q.get('ziel') === 'speicher' && q.get('ordner') === 'Musik', 'Ordner aus der vorhandenen Auswahl');
        await page.selectOption('#vdlZiel', 'geraet');
        // Knopf auf YouTube-Kacheln (nachgestellte Treffer)
        await page.locator('#mdTabs [data-tab=search]').click();
        await page.evaluate(() => {
            const g = document.querySelector('#mdResults');
            g._list = [{ provider: 'youtube', id: 'ccccccccccc', title: 'Beispiel' }, { provider: 'e926', id: '1' }];
            g.innerHTML = '<button type="button" class="md-tile" data-i="0">YouTube</button><button type="button" class="md-tile" data-i="1">Bild</button>';
        });
        await page.locator('.vdl-dl').waitFor();
        const k = await page.locator('.vdl-dl').boundingBox();
        t(await page.locator('.vdl-dl').count() === 1 && k.width >= 28 && k.height >= 28, 'Download-Knopf nur auf der YouTube-Kachel, ≥ 28px');
        const req2 = page.waitForRequest(r => (r.postData() || '').includes('act=vdl_add'));
        await page.locator('.vdl-wrap').hover();   // der Knopf erscheint mittig erst bei Hover
        await page.locator('.vdl-dl').click();
        t(new URLSearchParams((await req2).postData()).get('url') === 'https://www.youtube.com/watch?v=ccccccccccc', 'Kachel-Knopf reiht das Video ein');
        await page.evaluate(() => { const a = document.createElement('div'); a.id = 'probe'; document.body.append(a); document.dispatchEvent(new CustomEvent('md:lightbox', { detail: { post: { provider: 'youtube', id: 'ddddddddddd' }, acts: a } })); });
        t(await page.locator('#probe button').count() === 1, 'Knopf in der Großansicht');
        // Kanal-Karte
        await page.locator('#mdTabs [data-tab=mysettings]').click();
        await page.fill('#vdlChForm [name=kanal]', 'UCabcdefghijklmnopqrstuv'); await page.fill('#vdlChForm [name=notiz]', 'Freundin, zugestimmt');
        await page.locator('#vdlChForm button').click();
        await page.locator('#vdlChList li b').waitFor();
        t(/zugestimmt · \d\d\.\d\d\.\d{4}/.test(await page.locator('#vdlChList').innerText()), 'Kanal mit Notiz und Datum');
        await page.locator('#vdlChList button').click();
        await page.waitForFunction(() => /Noch keine Kanäle/.test(document.querySelector('#vdlChList').textContent));
        t(true, 'Kanal entfernt');
        // Live-Zeile mit Balken (auch für das Bildschirmfoto)
        await page.locator('#mdTabs [data-tab=start]').click();
        await cmd('lauf');
        await cmd('stand');
        await page.reload();
        await auf();
        await page.locator('#vdlList .mda-prog').waitFor();
        t(await page.locator('#vdlList .mda-prog').getAttribute('aria-valuenow') === '45' && /MB \/ /.test(await page.locator('#vdlList .mda-progtxt').innerText()), 'laufender Auftrag: Balken und Größen');
        if (shot) await page.locator('.mdl-right').screenshot({ path: shot });
        const last = page.locator('#vdlList li.st-fertig').first();
        const before = await page.locator('#vdlList li').count();
        await last.getByRole('button', { name: /Löschen|Ausblenden/ }).click();
        await page.waitForFunction(n => document.querySelectorAll('#vdlList li').length < n, before);
        t(true, 'Löschen entfernt die Zeile');
        await page.setViewportSize({ width: 390, height: 844 });
        await page.locator('.mdl-right .mdl-toggle').click();
        await auf();
        const w = await page.evaluate(() => document.querySelector('#vdlBox').getBoundingClientRect().right);
        t(w <= 390, '390px: Kasten passt in die Breite');

        const f = await open(info.friend);
        const txt = await f.locator('#vdlBox').innerText();
        t(/Twitch/.test(txt) && !/YouTube|privat|Speicher/.test(txt) && await f.locator('#vdlZiel').count() === 0 && await f.locator('#vdlChannels').count() === 0 && await f.locator('#mdaBar').count() === 0, 'Freund mit Twitch: nur Twitch, nur „Auf mein Gerät“');
        await f.fill('#vdlUrl', 'https://youtu.be/aaaaaaaaaaa'); await f.locator('#vdlForm button').click();
        await f.waitForFunction(() => /geht nicht/.test(document.querySelector('#vdlMsg').textContent));
        t(!/YouTube/.test(await f.locator('#vdlMsg').textContent()), 'YouTube-Adresse: abgelehnt, ohne YouTube zu nennen');
        // Übersetzung: kommt aus dem Datenblock, nicht aus dem öffentlichen Wörterbuch
        await f.evaluate(() => localStorage.setItem('gnLang', 'en'));
        await f.reload();
        const i18n = await f.waitForFunction(() => !!window.GnI18n, null, { timeout: 5000 }).then(() => true, () => false);
        t(i18n && await f.waitForFunction(() => /US provider/.test(document.querySelector('#vdlBox').innerText) && /Audio only/.test(document.querySelector('#vdlQual').textContent), null, { timeout: 5000 }).then(() => true, () => false), 'englische Oberfläche über den Datenblock');
        t(errors.length === 0, 'keine Skript-Fehler ' + errors.join(' | '));
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log('\n' + (fails ? fails + ' von ' + n + ' fehlgeschlagen' : '✔ ' + n + ' Prüfungen bestanden'));
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
