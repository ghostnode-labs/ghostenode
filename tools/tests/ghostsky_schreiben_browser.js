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
// gültiges Bild, das auch der Server lesen kann (8×8, einfarbig)
const PNG = (() => {
    const zlib = require('zlib');
    const crc = buf => { let c = ~0; for (const x of buf) { c ^= x; for (let k = 0; k < 8; k++) c = (c >>> 1) ^ (0xedb88320 & -(c & 1)); } return ~c >>> 0; };
    const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const body = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(body)); return Buffer.concat([len, body, c]); };
    const head = Buffer.alloc(13); head.writeUInt32BE(8, 0); head.writeUInt32BE(8, 4); head[8] = 8; head[9] = 2;
    const row = Buffer.concat([Buffer.from([0]), Buffer.from(Array(8).fill([30, 90, 160]).flat())]);
    return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', head), chunk('IDAT', zlib.deflateSync(Buffer.concat(Array(8).fill(row)))), chunk('IEND', Buffer.alloc(0))]);
})();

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
            await page.locator('.gsw-part .gsw-text').first().fill('Hallo aus dem Test 🦊 #flauschig');
            t((await page.locator('.gsw-cnt').first().textContent()).startsWith('31 /'), `${w}: Zähler zählt Grapheme (${await page.locator('.gsw-cnt').first().textContent()})`);
            await page.locator('#gswAddPart').click();
            await page.locator('.gsw-part .gsw-text').nth(1).fill('Zweiter Teil');
            await page.locator('.gsw-in-img').first().setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: PNG });
            t(await page.locator('.gsw-prev img').count() === 1, `${w}: Bildvorschau`);
            const alt = page.locator('.gsw-prev textarea.gsw-alttext').first();
            await alt.fill('Eine Zeile\nZweite Zeile');
            const bild_ = await page.locator('.gsw-prev img').first().boundingBox(), ab = await alt.boundingBox(), teil = await page.locator('.gsw-part').first().boundingBox();
            t(ab.x + ab.width >= teil.x + teil.width - 16 && (w > 700 ? ab.x >= bild_.x + bild_.width && ab.width > 300 : ab.y >= bild_.y + bild_.height && ab.width >= teil.width - 24), `${w}: Alt-Text mehrzeilig über die Breite ${Math.round(ab.width)}`);
            t((await page.locator('.gsw-as').textContent()).includes('@'), `${w}: „Senden als @handle“`);
            t(await page.locator('#gswLang option').count() > 10 && await page.locator('#gswLang').inputValue() === 'de' && await page.locator('#gswLangMore').isHidden(), `${w}: Sprache als Auswahlliste`);
            await page.locator('#gswLang').selectOption('*');
            await page.locator('#gswLangMore').fill('eo');
            if (w < 500) {
                const gap = await page.locator('.gsw-tools').first().evaluate(e => parseFloat(getComputedStyle(e).columnGap));
                t(gap >= 12, `${w}: Abstand zwischen den kleinen Knöpfen ${gap}`);
            }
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
            t(await page.locator('#gswLang').inputValue() === '*' && await page.locator('#gswLangMore').inputValue() === 'eo', `${w}: eigenes Sprachkürzel bleibt im Entwurf`);
            await page.locator('#gswSend').click();
            await page.waitForSelector('#gswCompose', { state: 'hidden' });
            t(true, `${w}: gesendet`);
            await page.waitForSelector('#gswList');
            await nav('home');
            await page.locator('#gswList [data-kind="reply"]').first().click();
            t(await page.locator('#gswReplyLine').isVisible() && await page.locator('#gswGate').isHidden(), `${w}: Antwort ohne Antwort-Regel`);
            await page.locator('#gswClose').click();
            // Antwort geht verloren → schließen → Entwurf → Fortsetzen: nie still ohne Bild, nichts doppelt
            await page.evaluate(() => { const f = window.fetch; window.__echt = f; window.fetch = async (u, o) => { const r = await f(u, o); if (o && o.body instanceof FormData && o.body.get('act') === 'publish') { window.fetch = f; throw new TypeError('weg'); } return r; }; });
            await openNew();
            await page.locator('.gsw-part .gsw-text').first().fill('Antwort verloren ' + w);
            await page.locator('.gsw-in-img').first().setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: PNG });
            await page.locator('.gsw-prev textarea').first().fill('Ein Punkt');
            await page.locator('#gswSend').click();
            await page.waitForFunction(() => /Gerade nicht erreichbar/.test(document.getElementById('gswMsg2').textContent));
            t(await page.locator('#gswSend').textContent() === 'Fortsetzen' && await page.locator('.gsw-prev textarea').first().getAttribute('readonly') !== null, `${w}: Antwort verloren → „Fortsetzen“, Alt-Text nur lesbar`);
            await page.locator('#gswClose').click();
            await nav('drafts');
            await page.locator('.gsw-row', { hasText: 'Antwort verloren' }).locator('.gsw-draft-open').first().click();
            await page.waitForSelector('#gswCompose:not([hidden])');
            await page.locator('#gswSend').click();
            await page.waitForSelector('.gsw-stored');
            t(/gespeicherten Stand\D*1/.test(await page.locator('.gsw-stored').textContent()) && await page.locator('#gswCompose').isVisible(), `${w}: aus dem Entwurf: erst der gespeicherte Stand mit Bild`);
            await shot('fortsetzen');
            await page.locator('#gswSend').click();
            await page.waitForSelector('#gswCompose', { state: 'hidden' });
            t(true, `${w}: bestätigt → fertig`);
            await nav('drafts');
            t(!(await page.locator('#gswList').textContent()).includes('Antwort verloren'), `${w}: Entwurf danach weg`);
            await nav('home');
            // Beitrag mit Bild bleibt stecken → aus dem Entwurf bestätigen → Server bremst (429) → nochmal: ein Beitrag mit Bild
            let kopf = '';   // Testkopf für das nächste Absenden
            await page.route('**/ghostsky.php', r => {
                if (!kopf || !/name="act"\r\n\r\npublish/.test(r.request().postData() || '')) return r.continue();
                const k = kopf; kopf = '';
                return r.continue({ headers: { ...r.request().headers(), [k]: '1' } });
            });
            const mitKopf = async name => { kopf = name; };
            const meldung = re => page.waitForFunction(x => new RegExp(x).test(document.getElementById('gswMsg2').textContent), re);
            await openNew();
            await page.locator('.gsw-part .gsw-text').first().fill('Steckt fest ' + w);
            await page.locator('.gsw-in-img').first().setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: PNG });
            await page.locator('.gsw-prev textarea').first().fill('Ein Punkt');
            await mitKopf('x-test-verloren');
            await page.locator('#gswSend').click();
            await meldung('Keine Antwort');
            await page.locator('#gswClose').click();
            await nav('drafts');
            await page.locator('.gsw-row', { hasText: 'Steckt fest' }).locator('.gsw-draft-open').first().click();
            await page.waitForSelector('#gswCompose:not([hidden])');
            await page.locator('#gswSend').click();
            await page.waitForSelector('.gsw-stored');
            await mitKopf('x-test-bremse');
            await page.locator('#gswSend').click();
            await meldung('bremst');
            t(await page.locator('#gswSend').textContent() === 'Fortsetzen' && /gespeicherten Stand\D*1/.test(await page.locator('.gsw-stored').textContent()), `${w}: 429 nach dem Bestätigen: Stand bleibt, „Fortsetzen“`);
            const antwort = page.waitForResponse(r => /name="act"\r\n\r\npublish/.test(r.request().postData() || ''));
            await page.locator('#gswSend').click();
            t((await (await antwort).json()).ok === true, `${w}: danach gesendet`);
            await page.waitForSelector('#gswCompose', { state: 'hidden' });
            await page.unroute('**/ghostsky.php');
            await nav('home');
            // Übernahme aus GhostMedia: abgelaufener Beleg → ehrliche Meldung
            await page.evaluate(() => sessionStorage.setItem('gswMedien', JSON.stringify({ tokens: ['kaputt'], nsfw: '' })));
            await page.goto(info.base + '/ghostsky.php?neu=medien');
            await page.waitForFunction(() => /veraltet/.test(document.getElementById('gswMsg2').textContent));
            t(true, `${w}: Übernahme aus GhostMedia öffnet das Fenster`);
            // der Knopf in der echten GhostMedia-Auswahl
            await page.goto(info.base + '/medien.php?modus=sfw');
            await page.evaluate(() => localStorage.clear());
            await page.goto(info.base + '/medien.php');
            const tab = page.locator('#mdTabs [data-tab=search]'), menu = page.locator('.mdl-left .mdl-toggle');
            if (await menu.isVisible()) await menu.click();
            await tab.click();
            await page.locator('#mdForm button[type=submit]').click();
            await page.locator('#mdResults .mdw-tick').first().click();
            const knopf = page.getByRole('button', { name: /In GhostSky posten/ }).filter({ visible: true }).first();
            if (!await knopf.count()) await page.locator('.mdw-leiste button, [data-side]').last().click();
            await shot('ghostmedia');
            await knopf.click();
            await page.waitForURL(/ghostsky\.php/);
            await page.waitForSelector('#gswCompose:not([hidden]) .gsw-prev img');
            t((await page.locator('.gsw-part .gsw-text').first().inputValue()).length > 0, `${w}: GhostMedia-Knopf → Fenster mit Bild und Vorschlag`);
            await shot('aus-ghostmedia');
            t(errors.length === 0, `${w}: keine Skript- oder CSP-Fehler ${errors.slice(0, 2).join(' | ')}`);
            await ctx.close();
        }
    } finally { await browser.close(); srv.stdin.end(); }
    console.log(fails ? `\n${fails} von ${n} Tests FEHLGESCHLAGEN` : `\nAlle ${n} Tests bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
