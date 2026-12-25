// SPDX-License-Identifier: AGPL-3.0-only
// GhostPlaner – Bahn im Browser (Playwright/Chromium, Transitous als Attrappe): Suche mit und ohne JavaScript, Vorschläge, Ergebnisse,
// Fahrt neu laden, Tafel, Export (ICS/JSON), Tastatur; Desktop 1500 und Handy 390 in beiden Themes ohne Überlauf, Ziele groß genug, Kontrast.
//   node tools/tests/bahn_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const fs = require('fs'), path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; if (!ok) fails++; if (!ok || process.env.VERBOSE) console.log((ok ? 'ok   ' : 'FAIL ') + name); };

// Kontrast aller sichtbaren Texte gegen den ersten deckenden Hintergrund (halbtransparente Flächen gemischt)
const contrast = () => {
    const rgb = (s) => { const m = s.match(/[\d.]+/g); return m ? [+m[0], +m[1], +m[2], m[3] === undefined ? 1 : +m[3]] : [0, 0, 0, 0]; };
    const mix = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3])).concat(1);
    const bg = (el) => { const stack = []; for (let e = el; e; e = e.parentElement) stack.push(rgb(getComputedStyle(e).backgroundColor)); let c = rgb(getComputedStyle(document.body).backgroundColor); if (!c[3]) c = [255, 255, 255, 1]; for (const l of stack.reverse()) if (l[3]) c = mix(l, c); return c; };
    const lum = (c) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }; return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
    const bad = [];
    for (const el of document.querySelectorAll('main *')) {
        if (!el.checkVisibility() || el.closest('option, datalist') || ![...el.childNodes].some((c) => c.nodeType === 3 && c.textContent.trim())) continue;
        const s = getComputedStyle(el), b = bg(el), f = mix(rgb(s.color), b);
        const a = lum(f), z = lum(b), r = (Math.max(a, z) + 0.05) / (Math.min(a, z) + 0.05);
        if (parseFloat(s.fontSize) < 12) bad.push('klein ' + el.tagName + ' ' + s.fontSize);
        if (r < 4.5 && !(s.backgroundImage !== 'none' || el.closest('.btn-gold'))) bad.push(el.tagName + '.' + el.className + ' ' + r.toFixed(2) + ' „' + el.textContent.trim().slice(0, 30) + '“');
    }
    return bad;
};

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'bahn_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise((res) => srv.stdout.once('data', (d) => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const [width, height, touch] of [[1500, 1000, false], [390, 844, true]]) {
            for (const theme of ['ghostnode', 'warm']) {
                const tag = width + '-' + theme;
                const ctx = await browser.newContext({ viewport: { width, height }, locale: 'de-DE', acceptDownloads: true, hasTouch: touch, isMobile: touch, reducedMotion: 'reduce' });
                await ctx.addInitScript((th) => { if (th === 'warm') localStorage.setItem('gnSiteTheme', 'warm'); else localStorage.removeItem('gnSiteTheme'); }, theme);
                const page = await ctx.newPage();
                const errors = [], external = [];
                page.on('pageerror', (e) => errors.push(e.message));
                page.on('console', (m) => { if (m.type() === 'error' && !/avatar\.php|favicon/.test((m.location().url || '') + m.text())) errors.push(m.text() + ' ' + (m.location().url || '')); });
                page.on('request', (r) => { if (!r.url().startsWith(info.base) && !r.url().startsWith('data:')) external.push(r.url()); });
                await page.goto(info.base + '/__testlogin');
                await page.goto(info.base + '/bahn.php');
                const check = async (what) => {
                    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                    t(over <= 0, tag + ' ' + what + ': kein Überlauf (' + over + ')');
                    const small = await page.evaluate((min) => [...document.querySelectorAll('main .btn, main input:not([type=hidden]):not([type=checkbox]), main select, main summary, main .bp-check')]
                        .filter((e) => e.checkVisibility() && e.getBoundingClientRect().height < min - 0.5).map((e) => e.tagName + '.' + e.className + ' ' + Math.round(e.getBoundingClientRect().height)), touch ? 44 : 28);
                    t(!small.length, tag + ' ' + what + ': Ziele groß genug ' + small.join(', '));
                    const bad = await page.evaluate(contrast);
                    t(!bad.length, tag + ' ' + what + ': Kontrast/Schrift ' + [...new Set(bad)].slice(0, 6).join(' | '));
                    if (shots) await page.screenshot({ path: path.join(shots, what + '-' + tag + '.png'), fullPage: true });
                };
                t((await page.evaluate(() => document.documentElement.getAttribute('data-site-theme') || 'ghostnode')) === theme, tag + ' Theme aktiv');
                await check('start');
                // Vorschläge
                await page.fill('#bp-von', 'Köln');
                await page.waitForSelector('#bp-von-liste option', { state: 'attached' });
                await page.fill('#bp-von', 'Köln Hbf');
                t(!!(await page.inputValue('input[name="von_token"]')), tag + ' Vorschlag setzt den Halt');
                await page.fill('#bp-nach', 'Aachen');
                await page.click('[data-tausch]');
                t((await page.inputValue('#bp-von')) === 'Aachen' && (await page.inputValue('#bp-nach')) === 'Köln Hbf', tag + ' Tauschen');
                await page.click('[data-tausch]');
                // Suche mit Tastatur abschicken
                await page.fill('#bp-nach', 'Bonn Hauptbahnhof');
                await page.focus('#bp-nach'); await page.keyboard.press('Enter');
                await page.waitForSelector('.bp-reise');
                t((await page.locator('.bp-reise').count()) === 2, tag + ' zwei Verbindungen');
                t((await page.locator('.bp-reise').first().getAttribute('open')) !== null, tag + ' erste offen');
                t((await page.textContent('#bp-ergebnis')).includes('nur Fahrplan'), tag + ' „nur Fahrplan“ als Text');
                await page.locator('.bp-halte summary').first().click();
                await check('ergebnis');
                // Tauschen nach einer Suche: Trefferlisten und Auswahl wandern mit, der Server übernimmt die getauschten Halte
                await page.click('[data-tausch]');
                t((await page.inputValue('#bp-von')) === 'Bonn Hauptbahnhof' && (await page.inputValue('#bp-nach')) === 'Köln Hbf', tag + ' Tauschen nach Suche');
                const listen = await page.evaluate(() => ['von', 'nach'].map((k) => { const box = document.getElementById('bp-' + k).closest('.bp-halt'); return [...box.querySelectorAll('[name]')].filter((e) => /_(liste|wahl)/.test(e.name)).every((e) => e.name.startsWith(k + '_')); }));
                t(listen.every(Boolean), tag + ' Trefferlisten getauscht');
                await page.locator('#bp-suche button[type=submit]').click();
                await page.waitForSelector('.bp-reise, .bp-error');
                t((await page.inputValue('#bp-von')) === 'Bonn Hauptbahnhof' && (await page.inputValue('#bp-nach')) === 'Köln Hbf', tag + ' getauschte Suche');
                await page.click('[data-tausch]');
                await page.locator('#bp-suche button[type=submit]').click();
                await page.waitForSelector('.bp-reise');
                const [dl] = await Promise.all([page.waitForEvent('download'), page.locator('button[value="ics"]').first().click()]);
                const ics = fs.readFileSync(await dl.path(), 'utf8');
                t(/reise-\d{4}-\d\d-\d\d\.ics$/.test(dl.suggestedFilename()) && ics.includes('BEGIN:VEVENT') && ics.includes('DTSTART:'), tag + ' ICS');
                const [dl2] = await Promise.all([page.waitForEvent('download'), page.locator('button[value="json"]').first().click()]);
                t(JSON.parse(fs.readFileSync(await dl2.path(), 'utf8')).format === 'ghostnode.reise', tag + ' Reise-Datei');
                await page.getByRole('button', { name: 'Fahrt neu laden' }).first().click();
                await page.waitForSelector('section[aria-label="Fahrt"]');
                await check('fahrt');
                await page.fill('#bp-halt', 'Köln Hbf');
                await page.getByRole('button', { name: 'Tafel zeigen' }).click();
                await page.waitForSelector('.bp-tafel li');
                t(/\d\d\.\d\d\.\d{4}/.test(await page.textContent('section[aria-label="Abfahrtstafel"] h2')), tag + ' Tafel mit Datum in der Überschrift');
                t((await page.locator('.bp-tafel li').count()) === 3 && (await page.textContent('.bp-tafel')).includes('Min. verspätet'), tag + ' Tafel mit Verspätung als Text');
                await check('tafel');
                // Verbindung in einen Plan übernehmen (GhostPlaner)
                await page.goto(info.base + '/bahn.php');
                await page.fill('#bp-von', 'Köln Hbf'); await page.fill('#bp-nach', 'Bonn Hauptbahnhof');
                await page.focus('#bp-nach'); await page.keyboard.press('Enter');
                await page.waitForSelector('.bp-plan button');
                await check('uebernehmen');
                await Promise.all([page.waitForURL(/planer\.php/), page.locator('.bp-plan button').first().click()]);
                await page.waitForSelector('#pane-bahn .cn-seg');
                t((await page.locator('#pane-bahn .cn-seg').count()) >= 1 && page.url().includes('#bahn'), tag + ' Verbindung im Plan');
                await check('plan-bahn');
                t(!errors.length, tag + ' keine Skriptfehler ' + errors.join(' | '));
                t(!external.length, tag + ' keine fremden Abrufe aus dem Browser ' + external.join(' '));
                await ctx.close();
            }
        }
        // ohne JavaScript
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, javaScriptEnabled: false });
        const page = await ctx.newPage();
        await page.goto(info.base + '/__testlogin');
        await page.goto(info.base + '/bahn.php');
        t(!(await page.locator('[data-tausch]').isVisible()), 'ohne JS: kein Tausch-Knopf');
        await page.fill('#bp-von', 'Köln'); await page.fill('#bp-nach', 'Aachen');
        await page.getByRole('button', { name: 'Verbindungen suchen' }).click();
        await page.waitForSelector('.bp-reise, .bp-error');
        if (await page.locator('.bp-error').count()) console.log(await page.locator('.bp-error').allTextContents());
        t((await page.locator('#bp-von-wahl').count()) === 1 && (await page.inputValue('#bp-von')) === 'Köln Hbf', 'ohne JS: erster Treffer, andere zur Wahl');
        await page.selectOption('#bp-von-wahl', { index: 1 });
        await page.getByRole('button', { name: 'Verbindungen suchen' }).click();
        await page.waitForSelector('.bp-reise');
        t((await page.inputValue('#bp-von')) === 'Bonn Hauptbahnhof', 'ohne JS: anderer Treffer übernommen');
        await page.getByRole('button', { name: 'Spätere' }).click();
        await page.waitForSelector('.bp-reise');
        t(page.url() === info.base + '/bahn.php', 'Strecke steht nie in der Adresse');
        await ctx.close();
        const log = fs.readFileSync(info.log, 'utf8');
        t(!/PHP (Warning|Fatal|Notice|Deprecated)/.test(log), 'keine PHP-Meldungen ' + (log.match(/PHP .*/g) || []).slice(0, 3).join(' | '));
    } finally {
        await browser.close();
        srv.stdin.end();
    }
    console.log('\n' + (n - fails) + ' / ' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
