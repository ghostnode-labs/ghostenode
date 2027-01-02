// SPDX-License-Identifier: AGPL-3.0-only
// GhostSky im Browser, Mitteilungen (Playwright/Chromium, Attrappen): Gruppen, Zahl am Menüpunkt, Reiter, Antworten, Einstellungen, Glocke,
// Abos, GhostPush, Adresse #mitteilungen, 1600 und 390 px.   node tools/tests/ghostsky_mitteilungen_browser.js [Ordner für Bildschirmfotos]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const bild = h => `<svg xmlns="http://www.w3.org/2000/svg" width="800" height="500"><rect width="800" height="500" fill="hsl(${h},45%,35%)"/><circle cx="400" cy="250" r="140" fill="hsl(${h + 40},60%,60%)"/></svg>`;

(async () => {
    const browser = await chromium.launch();
    try {
        for (const [w, h] of [[1600, 1100], [390, 844]]) {
            const srv = spawn('php', [path.join(__dirname, 'ghostsky_browser_server.php'), 'mitteilungen'], { stdio: ['pipe', 'pipe', 'inherit'] });
            const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
            const errors = [], posts = [];
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE', hasTouch: w < 500 });
            await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, route => {
                const u = route.request().url();
                if (/^https:\/\/cdn\.bsky\.app\//.test(u)) return route.fulfill({ status: 200, contentType: 'image/svg+xml', body: bild(u.length * 7 % 300) });
                return route.abort();
            });
            const page = await ctx.newPage();
            page.on('pageerror', e => errors.push(e.message));
            page.on('console', m => { if (/Content Security Policy/.test(m.text()) && !/Report Only|report-only/i.test(m.text())) errors.push(m.text()); });
            page.on('request', r => { if (r.method() === 'POST' && r.url().endsWith('/ghostsky.php')) posts.push(r.postData() || ''); });
            await page.goto(info.base + '/__testlogin/' + info.owner);
            await page.goto(info.base + '/ghostsky.php');
            await page.waitForSelector('#gswList .gsw-post');
            const shot = async name => { if (shots) await page.screenshot({ path: path.join(shots, `${w}-${name}.png`), fullPage: false }); };
            const ready = async () => { await page.waitForTimeout(150); await page.waitForFunction(() => document.getElementById('gswList').getAttribute('aria-busy') === 'false'); await page.waitForTimeout(250); };
            const layout = () => page.evaluate(() => ({
                over: document.documentElement.scrollWidth - window.innerWidth,
                klein: [...document.querySelectorAll('.gsw-page .hs-shell *')].filter(e => e.offsetParent && [...e.childNodes].some(c => c.nodeType === 3 && c.textContent.trim()) && parseFloat(getComputedStyle(e).fontSize) < 12).length,
                namen: [...document.querySelectorAll('.gsw-mit-wer .gsw-who')].filter(e => {
                    if (window.innerWidth >= 500) return false;
                    e.scrollIntoView({ block: 'center' });
                    const r = e.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2;
                    return ![-21, 0, 21].every(d => e.contains(document.elementFromPoint(x, y + d)));
                }).length,
                luecke: [...document.querySelectorAll('.gsw-mit-wer .gsw-who')].filter(e => e.getBoundingClientRect().width > e.querySelector('b').getBoundingClientRect().width + (window.innerWidth < 500 ? 3 : 400)).length,
                ziele: [...document.querySelectorAll('.hs-shell button:not(.gsw-who), .hs-shell summary, .hs-shell .gsw-list a, .hs-shell select, .hs-shell label.gsw-check')]
                    .filter(e => e.offsetParent && !e.classList.contains('gsw-link') && !e.closest('.gsw-text') && e.getBoundingClientRect().height < (window.innerWidth < 500 ? 43.5 : 27.5)).map(e => e.outerHTML.slice(0, 90)),
            }));
            const check = async name => {
                const l = await layout();
                t(l.over <= 0 && l.klein === 0 && l.ziele.length === 0 && l.namen === 0 && l.luecke === 0, `${w}: ${name} – kein Querrollen, Text ≥ 12px, Trefferflächen ${l.over} ${l.klein} ${l.namen} ${l.luecke} ${l.ziele.slice(0, 3).join(' | ')}`);
                await page.evaluate(() => window.scrollTo(0, 0));
            };
            const badge = () => page.evaluate(() => { const b = document.querySelector('.gsw-badge-n'); return b ? b.textContent : ''; });
            await page.waitForFunction(() => document.querySelector('.gsw-badge-n'));
            t((await badge()) === '6 neue Mitteilungen', `${w}: Zahl mit Text am Menüpunkt (${await badge()})`);
            const tab = async name => { await page.locator(`#gswHead [data-tab="${name}"]`).click(); await ready(); };
            if (w < 500) await page.locator('[data-side="left"]').click();
            await shot('menue');
            await page.locator('.gsw-left [data-go="notifications"]').click();
            await ready();
            t(await page.locator('#gswList .gsw-mit').count() === 4, `${w}: gruppiert (${await page.locator('#gswList .gsw-mit').count()})`);
            const first = await page.locator('#gswList .gsw-mit').first().textContent();
            t(/Bert/.test(first) && /und\s*3\s*weitere/.test(first) && /Neu/.test(first), `${w}: „A, B und 3 weitere“ mit „Neu“`);
            await page.waitForFunction(() => !document.querySelector('.gsw-badge-n'));
            t(posts.some(p => p.includes('act=seen') && p.includes('at=2026-03-01T20') && p.includes('konto=')), `${w}: „gesehen“ mit Zeitpunkt und Konto gemeldet, Zahl weg`);
            t(await page.locator('#gswMore').isHidden(), `${w}: „Mehr laden“ nur, wenn es mehr gibt`);
            await check('Liste'); await shot('mitteilungen');
            if (shots) await page.screenshot({ path: path.join(shots, `${w}-mitteilungen-ganz.png`), fullPage: true });
            // Antworten direkt aus der Mitteilung
            await page.locator('#gswList .gsw-mit .gsw-compose[data-kind="reply"]').first().click();
            t(await page.locator('#gswCompose').isVisible() && /bert/i.test(await page.locator('#gswReplyLine').textContent()), `${w}: Antworten öffnet das Schreibfenster`);
            await shot('antworten');
            await page.keyboard.press('Escape');
            await tab('mentions');
            t(await page.locator('#gswList .gsw-mit').count() === 2, `${w}: nur Erwähnungen und Antworten`);
            await tab('settings');
            t(await page.locator('[data-nprefs] fieldset').count() === 12, `${w}: Bluesky-Einstellungen`);
            await check('Einstellungen'); await shot('einstellungen');
            if (shots) await page.screenshot({ path: path.join(shots, `${w}-einstellungen-ganz.png`), fullPage: true });
            posts.length = 0;
            await page.locator('[data-nprefs] [data-k="like"][data-f="push"]').uncheck();
            await page.locator('[data-nprefs] button[type="submit"]').click();
            await page.waitForFunction(() => document.querySelector('[data-nprefs] [role="status"]').textContent === 'Gespeichert.');
            const sent = new URLSearchParams(posts.find(p => p.includes('act=notify_prefs')) || '');
            t(sent.get('changes') === '{"like":{"push":false}}', `${w}: nur das Geänderte gesendet (${sent.get('changes')})`);
            await page.locator('[data-pushpref] input[name="push"]').check();
            await page.locator('[data-pushpref] button[type="submit"]').click();
            await page.waitForFunction(() => document.querySelector('[data-pushpref] [role="status"]').textContent === 'Gespeichert.');
            await tab('settings');
            t(await page.locator('[data-pushpref] input[name="push"]').isChecked() && !(await page.locator('[data-pushpref] input[value="l"]').isChecked()) && await page.locator('[data-pushpref] input[value="r"]').isChecked(), `${w}: GhostPush gespeichert, Vorgabe der Arten`);
            await tab('subs');
            t(await page.locator('#gswList .gsw-unsub').count() === 1, `${w}: Abos`); await check('Abos'); await shot('abos');
            await page.locator('#gswList .gsw-who').first().click();
            await ready();
            await page.locator('#gswHead .gsw-bell summary').focus();
            await page.keyboard.press('Enter');
            await page.locator('#gswHead [data-bell] input[name="reply"]').check();
            await page.locator('#gswHead [data-bell] button[type="submit"]').click();
            await page.waitForFunction(() => document.querySelector('[data-bell] [role="status"]').textContent === 'Gespeichert.');
            t(await page.locator('#gswHead [data-bell] input[name="post"]').isChecked(), `${w}: Glocke per Tastatur, Antworten schließt Beiträge ein`);
            await check('Glocke'); await shot('glocke');
            // Adresse aus der Meldung
            await page.goto(info.base + '/ghostsky.php#mitteilungen');
            await page.waitForSelector('#gswList .gsw-mit');
            t(await page.locator('.gsw-left [data-go="notifications"][aria-current="page"]').count() === 1, `${w}: #mitteilungen öffnet die Mitteilungen`);
            // Klick auf eine Meldung bei schon offener Seite (Nachricht vom Service Worker)
            await page.goto(info.base + '/ghostsky.php');
            await page.waitForSelector('#gswList .gsw-post');
            await page.evaluate(() => navigator.serviceWorker.dispatchEvent(new MessageEvent('message', { data: { hash: '#mitteilungen' } })));
            await page.waitForSelector('#gswList .gsw-mit');
            t(true, `${w}: offene Seite wechselt auf Zuruf zu den Mitteilungen`);
            // andere Sprache: keine deutschen Reste in den Mitteilungen
            for (const name of ['all', 'settings']) {
                await tab(name);
                await page.evaluate(() => window.GnI18n && window.GnI18n.set('en'));
                await page.waitForTimeout(300);
                const rest = await page.evaluate(() => (document.getElementById('gswList').innerText + document.getElementById('gswHead').innerText).match(/weitere|gefällt|folgen dir|geantwortet|Erwähnungen|Einstellungen|Speichern|Zitate|Antworten|Beiträge|Nur wem|Gilt nur/g));
                t(!rest, `${w}: ${name} auf Englisch ${JSON.stringify(rest)}`);
                await shot('en-' + name);
                await page.evaluate(() => window.GnI18n && window.GnI18n.set('de'));
            }
            t(errors.length === 0, `${w}: keine Skript- oder CSP-Fehler ${errors.slice(0, 2).join(' | ')}`);
            await ctx.close();
            srv.stdin.end();
        }
    } finally {
        await browser.close();
    }
    console.log(fails ? `\n${fails} von ${n} Tests FEHLGESCHLAGEN` : `\nAlle ${n} Tests bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
