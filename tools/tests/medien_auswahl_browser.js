// SPDX-License-Identifier: AGPL-3.0-only
// Gemeinsame Auswahl in GhostMedia im Browser (Playwright/Chromium, Platzhalter-Bilder, Attrappen): Häkchen, Bereich, Knöpfe in der Kachelmitte,
// 23 Bilder in 3 Nachrichten, gemischte Auswahl, nur ein Recht, eigene Quellen mit Beleg, „Zuletzt“, PC und Handy.
//   node tools/tests/medien_auswahl_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const fs = require('fs');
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
const reiter = async (page, sel) => { const m = page.locator('.mdl-left .mdl-toggle'); if (await m.isVisible()) await m.click(); await page.locator(sel).click(); };
const form = r => new URLSearchParams(r.postData() || '');
const wait = (page, fn, arg) => page.waitForFunction(fn, arg, { timeout: 20000 }).then(() => true, () => false);

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_auswahl_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    const errors = [];
    async function open(opts, extra = {}) {
        const ctx = await browser.newContext(Object.assign({ locale: 'de-DE' }, opts));
        const page = await ctx.newPage();
        page.on('pageerror', e => errors.push(e.message));
        await ctx.route(/static1\.e621\.net/, r => { const i = +((r.request().url().match(/(\d+)\.\w+$/) || [0, 1])[1]); r.fulfill({ contentType: 'image/png', body: png(30 + (i * 23) % 200, 60 + (i * 37) % 150, 140) }); });
        if (extra.ohne) await ctx.route(extra.ohne, r => r.fulfill({ contentType: 'text/javascript', body: '' }));
        if (extra.eigen) await ctx.route('**/medien.php', async r => {   // ein Treffer gilt als „eigene Quelle“, bringt aber Belege mit
            if (form(r.request()).get('act') !== 'search') return r.fallback();
            const res = await r.fetch(), j = await res.json();
            if (j.posts && j.posts[2]) Object.assign(j.posts[2], { priv: true, folder: 'Ordner', at: 'heute', v_preview: j.posts[2].preview || j.posts[2].x_preview, v_sample: j.posts[2].x_sample, v_url: j.posts[2].x_url });
            r.fulfill({ response: res, json: j });
        });
        await page.goto(info.base + '/__testlogin');
        await page.goto(info.base + '/medien.php?modus=sfw');
        await page.evaluate(() => localStorage.clear());
        await page.goto(info.base + '/medien.php');
        await reiter(page, '#mdTabs [data-tab=search]');
        await page.locator('#mdForm button[type=submit]').click();
        await page.locator('#mdResults .mdw-tick').first().waitFor();
        return { ctx, page };
    }
    try {
        // ---------- PC
        const { ctx, page } = await open({ viewport: { width: 1600, height: 1000 } }, { eigen: true });
        const tiles = page.locator('#mdResults [data-i]'), ticks = page.locator('#mdResults .mdw-tick'), box = page.locator('#mdwBox');
        const count = () => page.locator('#mdwKopf .mdw-count').textContent();
        const laden = box.locator('[data-akt=laden]'), senden = box.locator('[data-akt=senden]');
        t(await page.locator('.mdl-right #mdwBox').count() === 1 && await page.locator('#mdaRecent, #mwhBox, #mdaSideT').count() === 0 && (await page.locator('#mdwT').textContent()) === 'Auswahl & Senden', 'rechts ein Kasten');
        t((await count()) === '0 ausgewählt' && await laden.isDisabled() && await senden.isDisabled() && /herunterladen oder senden/.test(await box.locator('.mdw-leer').textContent()), 'leer: Satz, beide Aktionen aus');
        t(!/Discord/.test(await box.innerText()), 'Kasten ohne Anbieter-Namen');
        const tileCount = await tiles.count();
        t(tileCount === 40 && await ticks.count() === 40 && await page.locator('#mdResults .mda-dl').count() === 40 && await page.locator('#mdResults .mwh-go').count() === 38, 'Häkchen und Knöpfe nach Beleg (Videos ohne Senden)');

        // Kachel: oben rechts nur das Häkchen, Knöpfe mittig erst bei Hover
        const wrap = page.locator('#mdResults .md-wrap').nth(1);
        const vis = () => wrap.locator('.mdw-mitte button').evaluateAll(l => l.map(b => [getComputedStyle(b).opacity, getComputedStyle(b).pointerEvents].join(' ')));
        await page.mouse.move(0, 0);
        t((await vis()).every(x => x === '0 none'), 'ohne Maus: Knöpfe unsichtbar und nicht anklickbar');
        if (shots) await page.screenshot({ path: path.join(shots, 'kachel-normal.png') });
        await wrap.hover();
        t(await wait(page, () => [...document.querySelectorAll('#mdResults .md-wrap:nth-child(2) .mdw-mitte button')].every(b => getComputedStyle(b).opacity === '1')), 'Maus auf der Kachel: Knöpfe sichtbar');
        const geo = await wrap.evaluate(w => { const r = e => e.getBoundingClientRect(), a = r(w), b = [...w.querySelectorAll('.mdw-mitte button')].map(r), k = r(w.querySelector('.mdw-tick'));
            const l = Math.min(...b.map(x => x.left)), re = Math.max(...b.map(x => x.right));
            return { dx: Math.abs((l + re) / 2 - (a.left + a.width / 2)), dy: Math.abs((b[0].top + b[0].bottom) / 2 - (a.top + a.height / 2)), size: b.map(x => Math.min(x.width, x.height)), frei: b.every(x => x.top >= k.bottom || x.right <= k.left), oben: k.top - a.top < 12 && a.right - k.right < 12, n: b.length }; });
        t(geo.n === 2 && geo.dx < 2 && geo.dy < 8 && geo.size.every(s => s >= 44) && geo.frei && geo.oben, 'Lage mittig nebeneinander, mindestens 44px, Häkchen oben rechts frei ' + JSON.stringify(geo));
        if (shots) await wrap.screenshot({ path: path.join(shots, 'kachel-hover.png') });
        const video = page.locator('#mdResults .md-wrap').nth(38);
        await video.scrollIntoViewIfNeeded(); await video.hover(); await page.waitForTimeout(250);
        t(await video.evaluate(w => { const b = w.querySelector('.md-badges b'), m = w.querySelector('.mdw-mitte button').getBoundingClientRect(); return !!b && b.getBoundingClientRect().bottom <= m.top; }), 'Video: Abspiel-Zeichen liegt nicht unter den Knöpfen');
        if (shots) await video.screenshot({ path: path.join(shots, 'kachel-video-hover.png') });
        await wrap.scrollIntoViewIfNeeded();
        const wb = await wrap.boundingBox();
        await page.mouse.click(wb.x + wb.width / 2, wb.y + wb.height - 16);
        t(await page.locator('#mdLb').isVisible() && (await count()) === '0 ausgewählt', 'Klick neben die Knöpfe öffnet die große Ansicht');
        await page.keyboard.press('Escape');

        // anhaken, Bereich
        await ticks.nth(0).click();
        t((await count()) === '1 ausgewählt' && await ticks.nth(0).getAttribute('aria-pressed') === 'true' && await page.locator('#mdLb').isHidden(), 'Häkchen wählt, ohne die große Ansicht');
        await ticks.nth(22).click({ modifiers: ['Shift'] });
        t((await count()) === '23 ausgewählt', 'Umschalt-Klick wählt den Bereich');
        t((await laden.textContent()).trim() === 'Download' && (await senden.textContent()).trim() === 'An Webhook senden', 'beide Aktionen');
        await wrap.scrollIntoViewIfNeeded();
        if (shots) { await page.mouse.move(0, 0); await page.screenshot({ path: path.join(shots, 'kachel-haken.png') }); await page.screenshot({ path: path.join(shots, 'pc-auswahl.png') }); }
        // Kasten bleibt beim Scrollen sichtbar, keine untere Leiste
        await page.evaluate(() => window.scrollTo(0, 900)); await page.waitForTimeout(300);
        t(await box.evaluate(b => { const r = b.querySelector('#mdwAktionen').getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }) && await page.locator('.mdw-bar').isHidden(), 'PC: Kasten bleibt beim Scrollen sichtbar');
        await page.evaluate(() => window.scrollTo(0, 0));

        // Nachladen und neue Suche: Auswahl bleibt
        await page.locator('#mdResults .md-wrap').last().scrollIntoViewIfNeeded();
        if (await page.locator('#mdMore').isVisible()) await page.locator('#mdMore').click().catch(() => {});
        t(await wait(page, () => document.querySelectorAll('#mdResults .mdw-tick').length === 44) && (await count()) === '23 ausgewählt', 'Nachladen: neue Häkchen, Auswahl bleibt');
        await page.locator('#mdForm button[type=submit]').click();
        t(await wait(page, () => document.querySelectorAll('#mdResults .md-wrap.on').length === 23), 'neue Suche: Auswahl bleibt und ist wieder angehakt');

        // gemischt: zwei Videos dazu
        await ticks.nth(38).click(); await ticks.nth(39).click();
        t((await senden.textContent()).trim() === 'An Webhook senden (23)' && (await laden.textContent()).trim() === 'Download' && /2 gewählte Beiträge gehen nicht/.test(await box.locator('.mdw-teil').nth(1).innerText()), 'gemischt: Zahl am Knopf und Hinweis');

        // 23 Bilder → 3 Nachrichten
        const req = page.waitForRequest(r => form(r).get('act') === 'wh_send');
        await senden.click();
        const dlg = page.locator('.mwh-dlg');
        t((await dlg.locator('.mwh-parts').textContent()) === '23 Bilder, das werden 3 Nachrichten.' && /US CLOUD Act/.test(await dlg.locator('.mwh-pick li').first().innerText()), 'Sende-Fenster: Hinweis und US-Angabe am Ziel');
        await dlg.locator('.mwh-pick input').nth(0).check(); await dlg.locator('.mwh-pick input').nth(1).check();
        t(/3 Nachrichten je Webhook/.test(await dlg.locator('.mwh-parts').textContent()), 'zwei Ziele: je Webhook');
        if (shots) await page.screenshot({ path: path.join(shots, 'pc-sendefenster.png') });
        await dlg.locator('.mwh-pick input').nth(1).uncheck();
        await dlg.locator('button[type=submit]').click();
        const body = form(await req);
        const tokens = JSON.parse(body.get('tokens'));
        t(tokens.length === 23 && new Set(tokens).size === 23, 'alle 23 Belege im Aufruf');
        t(await wait(page, () => document.querySelector('#mdwKopf .mdw-count').textContent === '2 ausgewählt'), 'gesendete abgewählt, die zwei Videos bleiben');
        t(await wait(page, () => [...document.querySelectorAll('#mdwListe li')].some(li => /23 Bilder/.test(li.textContent) && /Gesendet/.test(li.textContent) && /Kunstkanal/.test(li.textContent) && /\d\d:\d\d/.test(li.textContent))), '„Zuletzt“: Anzahl, Ziel, Uhrzeit, Stand');
        t(fs.readFileSync(path.join(info.dir, 'sent.log'), 'utf8').trim() === '10\n10\n3', 'drei Nachrichten 10/10/3');
        t(!/Eingereiht/.test(await box.innerText()), 'kein „Eingereiht“ neben der Liste');

        // Fehler: Zeile bleibt mit einem Satz, Ausblenden
        fs.writeFileSync(path.join(info.dir, 'fehler'), '1');
        await page.locator('#mdwKopf .mdw-leeren').click();
        await ticks.nth(4).click();
        await senden.click(); await dlg.locator('.mwh-pick input').nth(0).check(); await dlg.locator('button[type=submit]').click();
        const bad = page.locator('#mdwListe li.mdw-fehler');
        t(await bad.first().waitFor({ timeout: 20000 }).then(() => true, () => false) && /abgelehnt/.test(await bad.first().locator('.mdw-grund').textContent()) && (await bad.first().getByRole('button', { name: 'Ausblenden' }).count()) === 1, 'Fehler: Grund und „Ausblenden“');
        fs.unlinkSync(path.join(info.dir, 'fehler'));
        const before = await page.locator('#mdwListe li').count();
        await bad.first().getByRole('button', { name: 'Ausblenden' }).click();
        t(await page.locator('#mdwListe li').count() === before - 1 && await bad.count() === 0, 'Ausblenden nimmt die Zeile weg');
        await page.reload(); await reiter(page, '#mdTabs [data-tab=search]');
        await page.waitForTimeout(500);
        t(await bad.count() === 0, 'auch nach dem Neuladen ausgeblendet');
        const logged = await page.evaluate(() => fetch('medien.php', { method: 'POST', headers: { Accept: 'application/json' }, body: new URLSearchParams({ act: 'wh_log', csrf: document.querySelector('meta[name=csrf-token]')?.content || '' }) }).then(r => r.status));
        t(logged === 200 || logged === 403, 'Verlauf unberührt (nur Anzeige ausgeblendet)');
        await page.locator('#mdwLinks button', { hasText: 'Verlauf' }).click();
        t(await page.locator('#mwhLogBox').getAttribute('open') !== null && await page.locator('#mdaLog').isVisible(), '„Verlauf“ öffnet beide Verläufe');
        await reiter(page, '#mdTabs [data-tab=search]');
        await page.locator('#mdForm button[type=submit]').click();
        await page.locator('#mdResults .mdw-tick').first().waitFor();

        // eigene Quelle mit Beleg: Häkchen, Knöpfe und große Ansicht wie sonst
        const own = page.locator('#mdResults .md-wrap').nth(2);
        t(await own.locator('.mdw-tick, .mda-dl, .mwh-go').count() === 3, 'eigene Quelle mit Beleg: Häkchen und beide Knöpfe');
        await own.locator('[data-i]').click({ position: { x: 12, y: 120 } });
        t(await page.locator('#mdLb .mda-lbdl').isVisible() && await page.locator('#mdLb .mwh-lb').isVisible() && (await page.locator('#mdLb [data-a=fav]').count()) === 0, 'eigene Quelle: Knöpfe in der großen Ansicht');
        await page.keyboard.press('Escape');

        // Download
        await ticks.nth(0).click(); await ticks.nth(38).click();
        const dl = page.waitForRequest(r => form(r).get('act') === 'ablage_add');
        await laden.click();
        t(JSON.parse(form(await dl).get('tokens')).length === 2 && await wait(page, () => document.querySelector('#mdwKopf .mdw-count').textContent === '0 ausgewählt'), 'Download: Belege im Aufruf, danach abgewählt');
        t(await wait(page, () => [...document.querySelectorAll('#mdwListe li')].some(li => /\.png/.test(li.textContent) && /Main/.test(li.textContent))), '„Zuletzt“: Download mit Ordner');
        t(await page.locator('#mdwListe li').count() <= 5, 'höchstens fünf Zeilen');
        if (shots) await page.screenshot({ path: path.join(shots, 'pc-zuletzt.png') });
        await ctx.close();

        // ---------- nur ein Recht (nachgestellt: das jeweils andere Skript fehlt)
        for (const [weg, akt, other] of [[/medien-webhook\.js/, 'laden', 'senden'], [/medien-ablage\.js/, 'senden', 'laden']]) {
            const one = await open({ viewport: { width: 1600, height: 1000 } }, { ohne: weg });
            await one.page.locator('#mdResults .mdw-tick').nth(0).click();
            t(await one.page.locator('#mdwBox [data-akt=' + akt + ']').isEnabled() && await one.page.locator('[data-akt=' + other + ']').count() === 0
                && await one.page.locator('#mdResults .md-wrap').first().locator('.mdw-mitte button').count() === 1, 'nur „' + akt + '“: eine Aktion, ein Knopf je Kachel');
            await one.ctx.close();
        }

        // ---------- mehr als zehn, die eine Bestätigung brauchen (eigene Quelle)
        const many = await open({ viewport: { width: 1600, height: 1000 } });
        await many.page.route('**/medien.php', async r => {
            if (form(r.request()).get('act') !== 'search') return r.fallback();
            const res = await r.fetch(), j = await res.json();
            (j.posts || []).slice(0, 11).forEach(x => Object.assign(x, { priv: true, folder: 'Ordner', at: 'heute', v_preview: x.preview || x.x_preview }));
            r.fulfill({ response: res, json: j });
        });
        await many.page.locator('#mdForm button[type=submit]').click();
        await many.page.waitForTimeout(500);
        await many.page.locator('#mdResults .mdw-tick').nth(0).click(); await many.page.locator('#mdResults .mdw-tick').nth(10).click({ modifiers: ['Shift'] });
        const mb = many.page.locator('#mdwBox');
        t(await mb.locator('[data-akt=senden]').isDisabled() && /Davon gehen höchstens 10 auf einmal, bitte weniger auswählen\./.test(await mb.innerText()) && await mb.locator('[data-akt=laden]').isEnabled(), '11 mit Bestätigungspflicht: Senden aus mit Grund, Download geht');
        await many.page.locator('#mdResults .mdw-tick').nth(10).click();
        t(await mb.locator('[data-akt=senden]').isEnabled(), 'mit 10 geht es');
        await many.ctx.close();

        // ---------- Handy
        const m = await open({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
        const mp = m.page;
        t(await mp.locator('#mdResults .mdw-mitte').first().isHidden() && await mp.locator('#mdResults .mdw-tick').first().isVisible(), 'Touch: keine Knöpfe im Bild, nur das Häkchen');
        const tb = await mp.locator('#mdResults .mdw-tick').first().boundingBox();
        t(tb.width >= 44 && tb.height >= 44, 'Häkchen 44px');
        t(await mp.locator('.mdw-bar').isHidden(), 'ohne Auswahl keine Leiste');
        await mp.locator('#mdResults .mdw-tick').nth(0).tap(); await mp.locator('#mdResults .mdw-tick').nth(1).tap();
        const bar = mp.locator('.mdw-bar');
        t(await bar.waitFor({ timeout: 5000 }).then(() => true, () => false) && /2 ausgewählt/.test(await bar.innerText()) && await bar.locator('[data-akt]').count() === 2, 'Handy: Leiste unten mit Anzahl und Aktionen');
        const geo2 = await mp.evaluate(() => { const b = document.querySelector('.mdw-bar').getBoundingClientRect(); return { w: document.documentElement.scrollWidth, r: b.right, bottom: b.bottom, h: innerHeight, hit: Math.min(...[...document.querySelectorAll('.mdw-bar button')].map(x => x.getBoundingClientRect().height)) }; });
        t(geo2.w <= 390 && geo2.r <= 390 && geo2.bottom <= geo2.h && geo2.hit >= 44, 'Handy: kein Querlauf, Leiste im Bild, 44px ' + JSON.stringify(geo2));
        if (shots) await mp.screenshot({ path: path.join(shots, 'handy.png') });
        await bar.locator('[data-akt=senden]').tap();
        t(await mp.locator('.mwh-dlg').isVisible() && await mp.locator('.mwh-parts').isHidden(), 'Handy: Sende-Fenster, kein Nachrichten-Hinweis bei 2');
        await mp.keyboard.press('Escape');
        await mp.locator('.mdl-right .mdl-toggle').tap();
        await mp.locator('#mdwBox').scrollIntoViewIfNeeded();
        t(await wait(mp, () => document.querySelector('.mdw-bar').hidden), 'Kasten sichtbar: untere Leiste weg');
        t(await mp.evaluate(() => document.documentElement.scrollWidth) <= 390, 'Handy: kein Querlauf mit offenem Kasten');
        if (shots) await mp.screenshot({ path: path.join(shots, 'handy-kasten.png') });
        await m.ctx.close();
        // ---------- weitere Zielarten: anlegen, Kennzeichen, Sende-Fenster (PC und Handy)
        for (const [name, vp] of [['pc', { viewport: { width: 1600, height: 1000 } }], ['handy', { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }]]) {
            const z = await open(vp), zp = z.page, f = zp.locator('#mwhForm'), li = zp.locator('#mwhList li');
            await reiter(zp, '#mdTabs [data-tab=mysettings]');
            await f.waitFor();
            if (name === 'pc') {
                const art = f.locator('select[name=art]');
                t(await art.locator('option').count() === 4 && await f.locator('[name=url]').isVisible() && await f.locator('[name=token]').isHidden(), 'vier Zielarten, Discord-Felder zuerst');
                const anlegen = async (wert, felder, titel) => {
                    await art.selectOption(wert);
                    await f.locator('[name=name]').fill(titel);
                    for (const [k, v] of Object.entries(felder)) k === 'raum' ? await f.locator('select[name=raum]').selectOption(v) : await f.locator('[name=' + k + ']').fill(v);
                    const n0 = await li.count();
                    await f.locator('button[type=submit]').click();
                    return wait(zp, c => document.querySelectorAll('#mwhList li').length > c, n0);
                };
                t(await anlegen('telegram', { token: '123456:' + 'Ab1_'.repeat(9), chat: '-1001234567890' }, 'Meine Gruppe'), 'Telegram angelegt');
                t(await anlegen('web', { url: 'https://hooks.example.org/in/abc', geheim: 'ein-langer-schluessel-123' }, 'Mein Server'), 'eigene Adresse angelegt');
                t(await anlegen('chat', { raum: '!' + 'a'.repeat(43) }, 'Chatraum'), 'GhostChat-Raum angelegt');
                const texte = await li.allInnerTexts();
                t(texte.some(x => /Telegram/.test(x) && !/US-Anbieter/.test(x)) && texte.some(x => /GhostChat/.test(x) && /Kunstraum/.test(x) && !/US-Anbieter/.test(x)) && texte.filter(x => /US-Anbieter/.test(x)).length === 2, 'Liste: Art je Eintrag, US-Hinweis nur bei Discord');
                await art.selectOption('telegram');
                t(await f.locator('[name=token]').isVisible() && await f.locator('[name=url]').isHidden() && await f.locator('[name=absender]').isHidden(), 'Telegram: passende Felder');
            }
            await zp.locator('#mwhCard').scrollIntoViewIfNeeded();
            t(await zp.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), name + ': Karte ohne Querlauf');
            if (shots) await zp.locator('#mwhCard').screenshot({ path: path.join(shots, name + '-ziele-karte.png') });
            await reiter(zp, '#mdTabs [data-tab=search]');
            await zp.locator('#mdResults .mdw-tick').first().waitFor();
            await zp.locator('#mdResults .mdw-tick').nth(0).click();
            if (name === 'handy') await zp.locator('.mdw-bar [data-akt=senden]').click(); else await zp.locator('#mdwBox [data-akt=senden]').click();
            const d = zp.locator('.mwh-dlg'), pick = d.locator('.mwh-pick li');
            t(await pick.count() === 5 && /Telegram/.test(await d.innerText()) && /GhostChat/.test(await d.innerText()), name + ': Auswahl-Kasten kennzeichnet die Art');
            await pick.filter({ hasText: 'Chatraum' }).locator('input').check();
            t(await d.getByLabel('Als Spoiler').isDisabled() && /kennt keinen Spoiler/.test(await d.innerText()), name + ': GhostChat ohne Spoiler');
            await pick.filter({ hasText: 'Meine Gruppe' }).locator('input').check();
            if (shots) await zp.screenshot({ path: path.join(shots, name + '-ziele-senden.png') });
            await z.ctx.close();
        }
        t(errors.length === 0, 'keine Skript-Fehler ' + errors.join(' | '));
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log('\n' + (fails ? fails + ' von ' + n + ' fehlgeschlagen' : '✔ ' + n + ' Prüfungen bestanden'));
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
