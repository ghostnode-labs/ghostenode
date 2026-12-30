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
            t(await page.locator('#mdwBox [data-akt=laden]').isDisabled(), w + ': Download ist hier aus');
            await page.evaluate(() => window.scrollTo(0, 0));
            if (shots) await page.screenshot({ path: path.join(shots, 'raster-' + w + '.png'), fullPage: w < 500 });
            await page.locator('#boxFolder').selectOption('Muster');
            await page.waitForFunction(() => document.querySelectorAll('#results [data-i]').length === 8);
            t(true, w + ': Ordner „Muster“ mit Unterordner: 8');
            await page.locator('#q').fill('kurz'); await page.locator('#searchForm button.btn-gold').click();
            await page.waitForFunction(() => document.querySelectorAll('#results [data-i]').length === 1);
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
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
        let known = '';
        // ---- Laden mit Geduld: Antworten des Servers werden nachgestellt
        {
            const ctx = await browser.newContext({ viewport: { width: 1200, height: 900 }, locale: 'de-DE' });
            const page = await ctx.newPage();
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            let rule = () => null, log = [];
            await page.route(u => u.searchParams.has('box'), route => {
                const req = route.request(), u = new URL(req.url());
                const hit = { k: u.searchParams.get('k'), id: u.searchParams.get('box'), head: req.method() === 'HEAD' };
                log.push(hit);
                const st = rule(hit);
                if (st === null) return route.continue();
                if (st === 'html') return route.fulfill({ status: 200, contentType: 'text/html', body: '<p>zu</p>' });
                return route.fulfill({ status: st, headers: st === 503 ? { 'retry-after': '1' } : {}, contentType: 'text/plain', body: '' });
            });
            await page.goto(info.base + '/__testlogin');
            await page.goto(info.base + '/medien.php?modus=nsfw');
            const list = async () => {
                await page.goto(info.base + '/medien.php');
                await page.evaluate(() => localStorage.clear());
                await page.goto(info.base + '/medien.php');
                await page.locator('#tabs [data-tab=search]').click();
                await page.evaluate(() => { const s = document.getElementById('provider'); s.value = 'eigen'; s.dispatchEvent(new Event('change', { bubbles: true })); });
                await page.locator('#order').selectOption('name');
                await page.locator('#q').fill('Farbfläche');
                await page.locator('#searchForm button.btn-gold').click();
                await page.locator('#results [data-i]').first().waitFor();
                await page.evaluate(() => document.querySelectorAll('#results img').forEach(x => { x.loading = 'eager'; }));
            };
            const all = (test, ms) => page.waitForFunction(src => { const i = [...document.querySelectorAll('#results img')]; return i.length > 3 && i.every(new Function('x', 'return ' + src)); }, test, { timeout: ms }).then(() => true, () => false);
            const loaded = "x.complete && x.naturalWidth > 0 && x.getAttribute('src').startsWith('medien.php?box=')";
            const wait = ms => page.waitForTimeout(ms);

            const seen = {};
            rule = h => (h.k === 't' && (seen[h.id] = (seen[h.id] || 0) + 1) <= 4 ? 503 : null);
            await list();
            t(await all(loaded, 30000) && log.some(h => h.head), '503 → Stand erfragt, dann kommt das Bild');
            known = log[0].id;

            rule = h => (h.k === 't' ? 404 : null);
            log = [];
            await list();
            t(await all("x.getAttribute('src') === 'assets/img/box-none.svg' && x.alt === 'Keine Vorschau möglich'", 4000), '404 → sofort „keine Vorschau“');
            let n404 = log.length; await wait(5000);
            t(log.length === n404, '404 → kein weiterer Abruf (' + (log.length - n404) + ')');

            let hold = true;
            rule = h => (h.k === 'v' && hold ? 503 : null);
            await list();
            await all(loaded, 30000);
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
            const prev = await page.locator('#lbMedia img.mbx-prev').waitFor({ timeout: 4000 }).then(() => true, () => false);
            await wait(3500);
            t(prev && await page.evaluate(() => { const b = document.getElementById('lbMedia'); const p = b.querySelector('img.mbx-prev'), s = b.querySelector('[role=status]');
                return !!p && p.naturalWidth > 0 && !!s && s.textContent === 'Bild wird geholt …' && ![...b.querySelectorAll('img')].some(i => i.getAttribute('src').includes('box-wait')); }), 'Großansicht: erst die Vorschau mit „Bild wird geholt …“');
            if (shots) await page.screenshot({ path: path.join(shots, 'holen.png') });
            await page.setViewportSize({ width: 390, height: 844 });
            const mh = await page.evaluate(() => [parseFloat(getComputedStyle(document.querySelector('#lbMedia img.mbx-prev')).maxHeight), innerHeight * 0.58 - 70]);
            t(Math.abs(mh[0] - mh[1]) < 1.5, '390 px: Vorschau passt in den Bildbereich (' + Math.round(mh[0]) + ' px)');
            await page.setViewportSize({ width: 1200, height: 900 });
            hold = false;
            t(await page.waitForFunction(() => { const b = document.getElementById('lbMedia'), i = b.querySelector('img.mbx-full'); return !!i && !i.hidden && i.naturalWidth > 0 && !b.querySelector('.mbx-prev, .mbx-fetch'); }, null, { timeout: 15000 }).then(() => true, () => false), 'Großansicht: dann das große Bild');
            await page.keyboard.press('Escape');

            hold = true;
            await list();
            await all(loaded, 30000);
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
            await wait(2500);
            await page.keyboard.press('Escape');
            await wait(600); log = []; await wait(7000);
            t(log.filter(h => h.k === 'v').length === 0, 'nach Schließen: kein Abruf (' + log.filter(h => h.k === 'v').length + ')');

            rule = () => null;
            await list();
            await all(loaded, 30000);
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
            log = [];
            for (let i = 0; i < 40; i++) await page.keyboard.press('ArrowRight');
            await wait(2000);
            const fast = log.filter(h => h.k === 'v' && !h.head).length;
            t(fast >= 1 && fast <= 3, '40-mal Pfeiltaste: nur was stehen bleibt, wird geholt (' + fast + ')');
            await page.keyboard.press('Escape');

            rule = h => (h.k === 'v' ? 503 : null);
            await list();
            await all(loaded, 30000);
            await page.evaluate(() => { document.getElementById('mbxText').dataset.max = '1'; });
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
            const vb = page.locator('#lbMedia .mbx-again');
            const vgot = await vb.waitFor({ timeout: 10000 }).then(() => true, () => false);
            if (vgot) await vb.click();
            t(vgot && await page.evaluate(() => document.activeElement.matches('#lb [data-close]')), 'Knopf in der Großansicht: Fokus auf „Schließen“');
            await page.keyboard.press('Escape');

            rule = h => (h.k === 'v' ? 404 : null);
            await list();
            await all(loaded, 30000);
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
            t(await page.locator('#lbMedia [role=alert]', { hasText: 'Jetzt neu einlesen' }).waitFor({ timeout: 4000 }).then(() => true, () => false), 'Großansicht 404: deutsche Meldung mit Hinweis');
            await page.keyboard.press('Escape');

            let shut = false;
            rule = h => (shut ? 'html' : h.k === 'v' ? 503 : null);
            await list();
            await all(loaded, 30000);
            await page.locator('#results [data-i]').first().click({ position: { x: 12, y: 60 } });   // neben die mittigen Knöpfe
            await wait(2500);
            shut = true;
            await wait(6000); log = []; await wait(7000);
            t(log.length === 0, 'Zugang zu (Not-Aus): nichts wird mehr geladen (' + log.length + ')');
            t(await page.locator('#lbMedia .mbx-fetch').count() === 0, 'Zugang zu: kein „wird geholt …“ mehr');

            hold = true;
            rule = h => (h.k === 't' && hold ? 503 : null);
            await list();
            await page.evaluate(() => { document.getElementById('mbxText').dataset.max = '1'; });
            const bar = page.locator('#results .mbx-again');
            const got = await bar.waitFor({ timeout: 20000 }).then(() => true, () => false);
            t(got && (await bar.boundingBox()).height >= 28 && await page.locator('#results .mbx-again').count() === 1, 'Obergrenze: ein Knopf „Noch einmal versuchen“, ≥ 28 px');
            if (got) {
                await page.evaluate(() => { document.getElementById('mbxText').dataset.max = '900'; });
                hold = false;
                await bar.click();
            }
            t(got && await page.evaluate(() => !!document.activeElement.closest('#results [data-i]')), 'Knopf: Fokus auf der ersten Kachel, nicht im Leeren');
            t(got && await all(loaded, 30000), 'Knopf: danach kommen die Bilder');

            // neu gezeichnete Treffer: alte Kacheln werden vergessen
            hold = true;
            await list();
            await page.evaluate(() => { document.getElementById('mbxText').dataset.max = '1'; });
            const gone = () => page.evaluate(() => [window.mdBox.held ? window.mdBox.held() : -1, [...document.querySelectorAll('#results img')].filter(x => x.alt === 'Noch nicht fertig geholt.').length]);
            const full = () => page.waitForFunction(() => { const i = [...document.querySelectorAll('#results img')]; return i.length > 3 && i.every(x => x.alt === 'Noch nicht fertig geholt.'); }, null, { timeout: 20000 }).then(() => true, () => false);
            await full();
            await page.locator('#searchForm button.btn-gold').click();
            await wait(500);
            await page.evaluate(() => document.querySelectorAll('#results img').forEach(x => { x.loading = 'eager'; }));
            await full();
            const [held, now] = await gone();
            t(now > 3 && held === now, 'aufgegebene Kacheln: nur die sichtbaren gemerkt (' + held + '/' + now + ')');
            t(errors.length === 0, 'Laden: keine Skriptfehler ' + errors.join(';'));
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
        // echtes HTTP, GET und HEAD: vorhandene Datei, unbekannte Kennung und fremder Parameter sehen gleich aus
        const guest = await browser.newContext();
        for (const [who, req] of [['ohne Recht', page.request], ['Gast', guest.request]]) for (const method of ['GET', 'HEAD']) {
            const ask = async q => { const r = await req.fetch(info.base + '/medien.php?' + q, { method, maxRedirects: 0 }); return r.status() + ' ' + r.headers()['content-type']; };
            const a = await ask('box=' + known + '&k=v'), b = await ask('box=' + 'a'.repeat(24) + '&k=v'), c = await ask('unbekannt=1');
            t(known.length === 24 && a === b && b === c, who + ', ' + method + ': wie ein unbekannter Parameter (' + a + ')');
        }
        await guest.close();
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log(n + ' Prüfungen, ' + fails + ' Fehler');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
