// SPDX-License-Identifier: AGPL-3.0-only
// GhostTranslate im Browser (Playwright/Chromium, beide Übersetzer als Attrappe): Automatisch, privat, Zustimmung, „Besser übersetzen“,
// Wortliste, CSRF, mit und ohne JavaScript; 1600 und 390 in beiden Themes ohne Überlauf, Ziele groß genug, Kontrast.
//   node tools/tests/ghosttranslate_browser.js [Bilder-Ordner]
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
    const srv = spawn('php', [path.join(__dirname, 'ghosttranslate_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise((res) => srv.stdout.once('data', (d) => res(String(d).split('\n')[0]))));
    const calls = () => { try { return fs.readFileSync(info.calls, 'utf8').trim().split('\n').join(''); } catch (e) { return ''; } };
    const clear = () => fs.writeFileSync(info.calls, '');
    const browser = await chromium.launch();
    try {
        for (const [width, height, touch] of [[1600, 1000, false], [390, 844, true]]) {
            for (const theme of ['ghostnode', 'warm']) {
                const tag = width + '-' + theme;
                const ctx = await browser.newContext({ viewport: { width, height }, locale: 'de-DE', hasTouch: touch, isMobile: touch, reducedMotion: 'reduce' });
                await ctx.addInitScript((th) => { if (th === 'warm') localStorage.setItem('gnSiteTheme', 'warm'); else localStorage.removeItem('gnSiteTheme'); }, theme);
                const page = await ctx.newPage();
                const errors = [], external = [];
                page.on('pageerror', (e) => errors.push(e.message));
                page.on('console', (m) => { if (m.type() === 'error' && !/avatar\.php|favicon|422/.test((m.location().url || '') + m.text())) errors.push(m.text() + ' ' + (m.location().url || '')); });
                page.on('request', (r) => { if (!r.url().startsWith(info.base) && !r.url().startsWith('data:')) external.push(r.url()); });
                const check = async (what) => {
                    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                    t(over <= 0, tag + ' ' + what + ': kein Überlauf (' + over + ')');
                    const small = await page.evaluate((min) => [...document.querySelectorAll('main .btn, main input:not([type=hidden]):not([type=checkbox]), main select, main .gt-check')]
                        .filter((e) => e.checkVisibility() && e.getBoundingClientRect().height < min - 0.5).map((e) => e.tagName + '.' + e.className + ' ' + Math.round(e.getBoundingClientRect().height)), touch ? 44 : 28);
                    t(!small.length, tag + ' ' + what + ': Ziele groß genug ' + small.join(', '));
                    const bad = await page.evaluate(contrast);
                    t(!bad.length, tag + ' ' + what + ': Kontrast/Schrift ' + [...new Set(bad)].slice(0, 6).join(' | '));
                    if (shots) await page.screenshot({ path: path.join(shots, what + '-' + tag + '.png'), fullPage: true });
                };
                const go = async () => { await page.click('#gt-go'); await page.waitForFunction(() => /Fertig|Zwischenspeicher/.test(document.getElementById('gt-status').textContent) || !document.getElementById('gt-error').hidden); };
                await page.goto(info.base + '/__testlogin');
                await page.goto(info.base + '/uebersetzer.php');
                // Zustimmung zurücksetzen (gilt je Konto, nicht je Durchlauf)
                if (await page.isChecked('#gt-consent input[type=checkbox]')) { await page.uncheck('#gt-consent input[type=checkbox]'); await page.click('#gt-consent .btn'); }
                t((await page.inputValue('#gt-provider')) === 'auto', tag + ' „Automatisch“ ist Standard');
                t(!(await page.isChecked('#gt-consent input[type=checkbox]')), tag + ' Häkchen nie vorausgefüllt');
                await check('start');
                clear();
                await page.fill('#gt-text', 'Hallo Welt');
                await go();
                t(calls() === 'L' && (await page.textContent('#gt-by')).includes('GhostNode-Server'), tag + ' ohne Zustimmung: eigener Server, Herkunftszeile (' + calls() + ')');
                t(await page.isVisible('#gt-better'), tag + ' „Besser übersetzen“ sichtbar');
                await check('ergebnis');
                clear();
                await page.click('#gt-better');
                await page.waitForFunction(() => document.getElementById('gt-by').textContent.includes('DeepL'));
                t(calls() === 'D' && !(await page.isVisible('#gt-better')), tag + ' Klick: DeepL (' + calls() + ')');
                // privat: DeepL gesperrt, Knopf weg
                await page.check('#gt-private');
                t(await page.evaluate(() => [...document.querySelectorAll('#gt-provider option')].filter((o) => o.value === 'deepl' || o.value === 'own').every((o) => o.disabled)), tag + ' privat: DeepL gesperrt');
                clear(); await page.fill('#gt-text', 'Geheim ' + 'x'.repeat(500)); await go();
                t(calls() === 'L' && !(await page.isVisible('#gt-better')), tag + ' privat: nur eigener Server (' + calls() + ')');
                await page.uncheck('#gt-private');
                // Zustimmung: auto nimmt DeepL
                await page.check('#gt-consent input[type=checkbox]');
                await page.focus('#gt-consent .btn'); await page.keyboard.press('Enter');
                await page.waitForSelector('text=ist für „Automatisch“ erlaubt');
                clear(); await page.fill('#gt-text', 'Guten Tag'); await go();
                t(calls() === 'D', tag + ' mit Zustimmung: DeepL (' + calls() + ')');
                await page.check('#gt-private'); clear(); await page.fill('#gt-text', 'Guten Abend'); await go();
                t(calls() === 'L', tag + ' mit Zustimmung, privat: eigener Server (' + calls() + ')');
                await page.uncheck('#gt-private');
                // Wortliste
                await page.fill('#gt-list input[name=term]', 'Flauschtreffen ' + tag);
                await page.selectOption('#gt-list select[name=mode]', 'fest');
                await page.selectOption('#gt-list select[name=lang]', 'EN-US');
                await page.fill('#gt-list input[name=translation]', '<b>"meet"</b> & 🐾');
                await page.getByRole('button', { name: 'Begriff speichern' }).click();
                await page.waitForSelector('#gt-list td');
                t((await page.textContent('#gt-list table')).includes('<b>"meet"</b> & 🐾') && (await page.locator('#gt-list td b').count()) === 0, tag + ' Wortliste: Eintrag escaped angezeigt');
                await page.selectOption('#gt-target', 'EN-US');
                await page.fill('#gt-text', 'Zum Flauschtreffen ' + tag + ' & https://example.org/a?b=1&c=2'); clear(); await go();
                t((await page.textContent('#gt-result')) === 'DL(Zum <b>"meet"</b> & 🐾 & https://example.org/a?b=1&c=2)', tag + ' Wortliste wirkt, Link bleibt: ' + (await page.textContent('#gt-result')));
                await check('wortliste');
                await page.locator('#gt-list tr', { hasText: tag }).getByRole('button', { name: 'Entfernen' }).click();
                await page.waitForSelector('text=Begriff entfernt.');
                t((await page.locator('#gt-list tr', { hasText: 'Flauschtreffen' }).count()) === 0, tag + ' Begriff entfernt');
                // CSRF: ohne Token und von fremder Herkunft nichts
                const res = await ctx.request.post(info.base + '/uebersetzer.php', { form: { act: 'consent', deepl_auto: '' }, headers: { Origin: info.base } });
                const res2 = await ctx.request.post(info.base + '/uebersetzer.php', { form: { act: 'word_add', term: 'fremd', mode: 'nie' }, headers: { Origin: 'https://evil.test' } });
                await page.goto(info.base + '/uebersetzer.php');
                t(res.status() === 403 && res2.status() === 403 && await page.isChecked('#gt-consent input[type=checkbox]') && !(await page.content()).includes('>fremd<'), tag + ' CSRF abgelehnt');
                t(!errors.length, tag + ' keine Skriptfehler ' + errors.join(' | '));
                t(!external.length, tag + ' keine fremden Abrufe aus dem Browser ' + external.join(' '));
                await ctx.close();
            }
        }
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, javaScriptEnabled: false });
        const page = await ctx.newPage();
        await page.goto(info.base + '/__testlogin');
        await page.goto(info.base + '/uebersetzer.php');
        if (await page.isChecked('#gt-consent input[type=checkbox]')) { await page.uncheck('#gt-consent input[type=checkbox]'); await page.click('#gt-consent .btn'); }
        clear(); await page.fill('#gt-text', 'Ohne Skript'); await page.click('#gt-go');
        t(calls() === 'L' && (await page.textContent('#gt-result')) === 'LT(Ohne Skript)', 'ohne JS: übersetzt');
        clear(); await page.click('#gt-better');
        t(calls() === 'D' && (await page.textContent('#gt-result')) === 'DL(Ohne Skript)', 'ohne JS: „Besser übersetzen“ (' + calls() + ')');
        clear(); await page.check('#gt-private'); await page.selectOption('#gt-provider', 'deepl'); await page.click('#gt-go');
        t(calls() === '' && (await page.textContent('#gt-error')).includes('nie benutzt'), 'ohne JS: privat mit DeepL wird abgelehnt');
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
