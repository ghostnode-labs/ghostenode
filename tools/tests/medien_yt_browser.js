// SPDX-License-Identifier: AGPL-3.0-only
// GhostMedia YouTube im Browser (Playwright/Chromium, YouTube per route() nachgestellt): kein Google vor dem Klick, Abos, SponsorBlock
// überspringen/Rückgängig, Herkunfts-Prüfung, Schlaftimer/nächstes Video, Verlauf, Tastatur, Handybreite.
//   node tools/tests/medien_yt_browser.js [Ordner für Bildschirmfotos]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const PLAYER = `<!doctype html><meta charset="utf-8"><body style="background:#000;color:#fff;font:16px sans-serif">Nachgestellter Player<script>
window.cmds = []; window.heard = 0;
window.say = o => parent.postMessage(JSON.stringify(o), '*');
window.report = info => say({ event: 'infoDelivery', info });
addEventListener('message', e => { let d; try { d = JSON.parse(e.data); } catch (x) { return; }
  if (d.event === 'listening') { window.heard++; window.id = d.id; say({ event: 'initialDelivery', info: { currentTime: 0, duration: 100, playerState: -1 } }); }
  if (d.event === 'command') window.cmds.push([d.func].concat(d.args)); });
</script>`;

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_yt_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        const errors = [], google = [], referers = [];
        const ctx = await browser.newContext({ viewport: { width: 1600, height: 1100 }, locale: 'de-DE' });
        await ctx.route(/^https:\/\/(?!127\.0\.0\.1)/, route => {
            const u = route.request().url();
            google.push(u);
            if (u.startsWith('https://www.youtube-nocookie.com/')) { referers.push(route.request().headers().referer || ''); return route.fulfill({ status: 200, contentType: 'text/html', body: PLAYER }); }
            return route.abort();
        });
        const page = await ctx.newPage();
        page.on('pageerror', e => errors.push(e.message));
        page.on('dialog', d => d.accept());
        await page.goto(info.base + '/__testlogin/' + info.member);
        await page.goto(info.base + '/medien.php');
        const shot = async name => { if (shots) await page.screenshot({ path: path.join(shots, 'yt-' + name + '.png') }); };
        const frame = async () => { const h = await page.waitForSelector('#mdLbMedia iframe'); const f = await h.contentFrame(); await f.waitForFunction(() => window.heard > 0); return f; };
        const tab = async id => {   // am Handy ist die Bereichs-Leiste eingeklappt
            const b = page.locator('#mdTabs [data-tab=' + id + ']');
            if (!(await b.isVisible())) await page.locator('.mdl-left .mdl-toggle').click();
            await b.click();
        };

        // Einstellungen: abonnieren, SponsorBlock und Verlauf einschalten
        await tab('mysettings');
        t(await page.locator('#ytShorts').isChecked() && !(await page.locator('#ytSb').isChecked()) && !(await page.locator('#ytHist').isChecked()) && !(await page.locator('#ytNext').isChecked()), 'Vorgaben: Shorts aus der Liste, SponsorBlock/Verlauf/nächstes aus');
        t(/Nutzt SponsorBlock-Daten von https:\/\/sponsor\.ajay\.app\/ \(CC BY-NC-SA 4\.0\)/.test(await page.locator('[data-pane=mysettings]').innerText()), 'Quellennennung sichtbar');
        for (const c of ['a', 'b']) {
            await page.fill('#ytAdd input', 'https://www.youtube.com/channel/UC' + c.repeat(22));
            await page.press('#ytAdd input', 'Enter');
            await page.waitForFunction(k => document.querySelectorAll('#ytSubList [data-unsub]').length === k, c === 'a' ? 1 : 2);
        }
        t(true, 'zwei Kanäle per Tastatur abonniert');
        await page.locator('#ytSb').focus(); await page.keyboard.press('Space');
        await page.waitForFunction(() => !document.querySelector('#ytCats').disabled);
        await page.locator('#ytHist').check();
        await page.locator('#ytFile').setInputFiles({ name: 'subscriptions.csv', mimeType: 'text/csv', buffer: Buffer.from('Channel Id,Channel Url,Channel Title\nUC' + 'a'.repeat(22) + ',x,A\nfalsch,x,y\n') });
        await page.waitForFunction(() => [...document.querySelectorAll('.md-toast')].some(e => e.textContent.includes('0 neu, 1 schon da, 1 ungültig')));
        t(true, 'CSV-Import mit Ergebnis-Meldung');
        const dl = page.waitForEvent('download'); await page.locator('#ytExport').click();
        t((await dl).suggestedFilename() === 'youtube-abos.opml', 'OPML-Export lädt eine Datei');
        await page.fill('#ytWord input', 'gesperrtes wort'); await page.press('#ytWord input', 'Enter');
        await page.locator('#ytBlockList [data-unblock]').waitFor();
        await shot('einstellungen');
        await page.locator('#ytBlockList [data-unblock]').click();

        // Abo-Ansicht
        await tab('ytsubs');
        await page.waitForFunction(() => document.querySelectorAll('#mdSubs .md-item').length === 6);
        t((await page.locator('#ytChan option').count()) === 3, 'sechs Videos, Kanal-Filter');
        await shot('abos');
        await page.locator('#mdSubs .md-item').first().focus(); await page.keyboard.press('Enter');
        await page.locator('#mdLbSide button', { hasText: 'Abo beenden' }).waitFor();
        t(await page.locator('#mdLbSide button', { hasText: 'Kanal ausblenden' }).isVisible(), 'Großansicht: Abo- und Ausblenden-Knopf');
        t((await page.locator('.md-lbtitle').innerText()).trim() === 'YouTube' && /Kanal/.test(await page.locator('#mdLbSide h3').innerText()) && !/JPG|Künstler|#/.test(await page.locator('#mdLbSide').innerText()), 'Großansicht: nur Anbietername, „Kanal“, kein „JPG“');
        t((await page.locator('[data-quelle][aria-current]').count()) === 0, 'Reiter Abos: keine Quelle aktiv markiert');
        t(google.length === 0, 'vor dem Klick keine Verbindung zu Google oder SponsorBlock aus dem Browser');
        await page.locator('#mdLbMedia [data-a=embed]').click();
        let f = await frame();
        const src = new URL(await page.locator('#mdLbMedia iframe').getAttribute('src'));
        t(src.origin === 'https://www.youtube-nocookie.com' && src.searchParams.get('enablejsapi') === '1' && src.searchParams.get('origin') === info.base && !src.searchParams.has('start'), 'Rahmen: nocookie, enablejsapi, eigene Herkunft');
        t(referers[0] === info.base + '/', 'Player bekommt nur die Herkunft als Referrer');
        // Fokusfalle: Tab vor und zurück erreicht den Schlaftimer; Pfeiltasten blättern dort nicht
        const reach = async key => {
            await page.locator('#mdLb .md-lbx').focus();
            for (let i = 0; i < 40; i++) {
                await page.keyboard.press(key);
                const id = await page.evaluate(() => (document.activeElement && document.activeElement.id) || '');
                if (!(await page.evaluate(() => document.querySelector('#mdLb').contains(document.activeElement)))) return 'draußen';
                if (id === 'ytSleep') return 'ja';
            }
            return 'nein';
        };
        t((await reach('Tab')) === 'ja', 'Tab erreicht #ytSleep, Fokus bleibt in der Großansicht');
        t((await reach('Shift+Tab')) === 'ja', 'Shift+Tab erreicht #ytSleep');
        const title = await page.locator('#mdLbSide').innerText();
        await page.keyboard.press('ArrowRight'); await page.keyboard.press('ArrowLeft');
        t((await page.locator('#mdLbMedia iframe').count()) === 1 && (await page.locator('#mdLbSide').innerText()) !== '' && title.includes('A1'), 'Pfeiltasten im Auswahlfeld blättern nicht');
        await page.selectOption('#ytSleep', '');
        await page.waitForTimeout(400);
        await f.evaluate(() => report({ currentTime: 5 }));
        await page.waitForTimeout(100);
        t((await f.evaluate(() => cmds.length)) === 0, 'vor der Stelle: nichts');

        // Herkunft und Quelle werden geprüft
        await page.evaluate(() => postMessage(JSON.stringify({ event: 'infoDelivery', info: { currentTime: 12 } }), '*'));
        await page.evaluate(() => new Promise(res => { const x = document.createElement('iframe'); x.id = 'fremd'; x.src = 'https://www.youtube-nocookie.com/embed/zzzzzzzzzzz'; x.onload = res; document.body.append(x); }));
        const other = await (await page.$('#fremd')).contentFrame();
        await other.evaluate(() => report({ currentTime: 12 }));
        await page.waitForTimeout(200);
        t((await f.evaluate(() => cmds.length)) === 0 && (await page.locator('#ytSkip').innerText()) === '', 'fremde Herkunft bzw. anderer Rahmen: ignoriert');
        await page.evaluate(() => document.querySelector('#fremd').remove());

        await f.evaluate(() => report({ currentTime: 12, playerState: 1 }));
        await f.waitForFunction(() => cmds.length === 1);
        t(JSON.stringify(await f.evaluate(() => cmds[0])) === '["seekTo",20,true]', 'Sponsor übersprungen (seekTo 20)');
        const note = page.locator('#ytSkip');
        t(/Sponsor übersprungen/.test(await note.innerText()) && (await note.getAttribute('aria-live')) === 'polite', 'Hinweis mit aria-live');
        await shot('uebersprungen');
        await note.locator('button').focus(); await page.keyboard.press('Enter');
        await f.waitForFunction(() => cmds.length === 2);
        t(JSON.stringify(await f.evaluate(() => cmds[1])) === '["seekTo",10,true]', 'Rückgängig springt zurück');
        await page.waitForTimeout(1600);
        await f.evaluate(() => report({ currentTime: 12 }));
        await page.waitForTimeout(150);
        t((await f.evaluate(() => cmds.length)) === 2, 'nach Rückgängig nicht erneut übersprungen');

        // Schlaftimer „nach diesem Video“ geht vor „nächstes Video“
        await f.evaluate(() => report({ currentTime: 40, playerState: 2 }));
        await page.keyboard.press('Escape');
        t(!(await page.locator('#mdLb').isVisible()), 'Esc schließt die Großansicht');
        await tab('mysettings'); await page.locator('#ytNext').check(); await page.waitForTimeout(400);
        await tab('ythist');
        await page.waitForFunction(() => document.querySelectorAll('#mdHist .md-item').length === 1);
        t((await page.locator('#mdHist .yt-bar').count()) === 1, 'Verlauf mit Fortschrittsstrich');
        await shot('verlauf');
        await page.locator('#mdHist .md-item').click();
        t(/Geht weiter ab 0:40\./.test(await page.locator('#mdLbMedia').innerText()), '„weiter ab“');
        await page.locator('#mdLbMedia [data-a=embed]').click();
        f = await frame();
        t(new URL(await page.locator('#mdLbMedia iframe').getAttribute('src')).searchParams.get('start') === '40', 'start=40');
        await page.keyboard.press('Escape');

        await tab('ytsubs');
        await page.locator('#mdSubs .md-item').first().click();
        await page.locator('#mdLbMedia [data-a=embed]').click();
        f = await frame();
        const first = await page.locator('#mdLbMedia iframe').getAttribute('src');
        await page.selectOption('#ytSleep', 'video');
        await f.evaluate(() => report({ playerState: 0 }));
        await page.waitForTimeout(300);
        t((await page.locator('#mdLbMedia iframe').getAttribute('src')) === first && (await page.inputValue('#ytSleep')) === '', '„nach diesem Video“: kein nächstes');
        await f.evaluate(() => { report({ playerState: 1 }); report({ playerState: 0 }); });
        await page.waitForFunction(s => { const i = document.querySelector('#mdLbMedia iframe'); return i && i.src !== s; }, first);
        t(/autoplay=1/.test(await page.locator('#mdLbMedia iframe').getAttribute('src')), 'nächstes Video startet');
        f = await frame();
        await page.evaluate(() => { const o = window.setTimeout; window.setTimeout = (fn, ms) => o(fn, ms >= 60000 ? 200 : ms); });
        await page.selectOption('#ytSleep', '15');
        await f.waitForFunction(() => cmds.some(c => c[0] === 'pauseVideo'));
        t(true, 'Schlaftimer hält an (pauseVideo)');
        await shot('grossansicht');
        await page.keyboard.press('Escape');

        // Quelle links nur in der Suche markiert
        await tab('search');
        t((await page.locator('[data-quelle][aria-current]').count()) === 1, 'Suche: Quelle markiert');
        for (const id of ['ythist', 'mysettings']) { await tab(id); t((await page.locator('[data-quelle][aria-current]').count()) === 0, id + ': keine Quelle markiert'); }

        // unbekannte Altersfreigabe wird nie in den Verlauf gemerkt
        const before = await page.evaluate(() => Object.entries(localStorage).filter(([k]) => k.startsWith('md-yt-hist-') && !k.includes('-on-')).map(([, v]) => JSON.parse(v).length)[0] || 0);
        await page.evaluate(() => {
            const p = { provider: 'youtube', id: 'uuuuuuuuuu1', title: 'ungeprüft', unrated: true, channel: '', artists: [], tags: [], url: 'https://i.ytimg.com/vi/x/h.jpg', x_preview: 'assets/img/ui.svg', x_sample: 'assets/img/ui.svg', v_preview: 'assets/img/ui.svg', v_sample: 'assets/img/ui.svg' };
            const box = document.querySelector('#mdResults'); md.renderGrid(box, [p]); document.querySelector('#mdTabs [data-tab=search]').click();
        });
        await tab('search');
        await page.locator('#mdResults .md-item').click();
        await page.locator('#mdLbMedia [data-a=embed]').click();
        await frame();
        await page.keyboard.press('Escape');
        t((await page.evaluate(() => Object.entries(localStorage).filter(([k]) => k.startsWith('md-yt-hist-') && !k.includes('-on-')).map(([, v]) => JSON.parse(v).length)[0] || 0)) === before, 'Verlauf merkt „unrated“ nicht');

        // Verlauf ausschalten löscht
        await tab('mysettings'); await page.locator('#ytHist').uncheck();
        t((await page.evaluate(() => Object.keys(localStorage).filter(k => k.startsWith('md-yt-hist')).length)) === 0, 'Verlauf aus: gelöscht');

        // Handybreite
        await page.setViewportSize({ width: 390, height: 800 });
        for (const id of ['mysettings', 'ytsubs', 'ythist']) {
            await tab(id);
            await page.waitForTimeout(400);
            t((await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) <= 0, '390px ohne Querscrollen: ' + id);
            await shot('mobil-' + id);
        }
        let small = await page.evaluate(() => [...document.querySelectorAll('[data-pane=mysettings] .yt-card button, [data-pane=mysettings] .yt-card input[type=text]')].map(e => { e.closest('[data-pane]').hidden = false; return e.getBoundingClientRect().height; }).filter(h => h > 0 && h < 28).length);
        t(small === 0, 'Trefferflächen mindestens 28px');
        await tab('ytsubs');
        await page.locator('#mdSubs .md-item').first().click();
        await page.locator('#mdLbMedia [data-a=embed]').click();
        await frame(); await page.waitForTimeout(300);
        await shot('mobil-player');
        await page.keyboard.press('Escape');

        // 200 Abos laden trotz wiederholter Bremsen komplett durch
        await page.setViewportSize({ width: 1600, height: 1100 });
        await tab('mysettings');
        let csv = 'Channel Id,Channel Url,Channel Title\n';
        for (let i = 0; i < 198; i++) csv += 'UC' + String(i).padStart(22, 'm') + ',x,K' + i + '\n';
        await page.locator('#ytFile').setInputFiles({ name: 's.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
        await page.waitForFunction(() => document.querySelectorAll('#ytSubList [data-unsub]').length === 200);
        await page.evaluate(() => { const o = window.setTimeout; window.setTimeout = (fn, ms) => o(fn, ms >= 20000 && ms < 60000 ? 100 : ms); });
        let brakes = 0, last = -1;
        page.on('response', async r => { if ((r.request().postData() || '').includes('act=yt_feed')) { try { const j = await r.json(); last = j.offen; if (j.bremse) brakes++; } catch (e) {} } });
        await tab('ytsubs');
        await page.locator('#ytReload').click();
        for (let i = 0; i < 240 && last !== 0; i++) await page.waitForTimeout(500);
        t(last === 0 && brakes > 6, '200 Abos vollständig geladen trotz ' + brakes + ' Bremsen');
        await page.waitForFunction(() => document.querySelector('#ytLoad').hidden);
        t(true, 'Fortschrittsbalken danach weg');
        t(errors.length === 0, 'keine Skriptfehler' + (errors.length ? ': ' + errors.join(' | ') : ''));
        t(google.every(u => u.startsWith('https://www.youtube-nocookie.com/embed/')), 'Browser sprach nur mit dem Player (nie SponsorBlock oder andere)');
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log('\n' + (n - fails) + '/' + n + ' ok');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
