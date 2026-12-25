// SPDX-License-Identifier: AGPL-3.0-only
// Übersetzung im Browser (Playwright/Chromium) auf der echten status.php (Wegwerf-Daten, 2 von 5 Diensten gestört): Texte mit Zahl und
// Satzzeichen am Ende in EN/FR/JA – beim Laden, nachgeladen (MutationObserver), als Attribut, bei geänderter Zahl, beim Sprachwechsel und zurück.
//   node tools/tests/site_i18n_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (got, want, name) => { n++; const ok = got === want; if (!ok) fails++; console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok ? '' : `: ${JSON.stringify(got)} statt ${JSON.stringify(want)}`)); };
const WANT = {
    de: ['Teilausfall: 2 von 5 Diensten gestört.', 'Du bist auf Platz 3.', 'Du bist auf Platz 4.', 'Noch 4 von 6 Wechseln in 24 Stunden.'],
    en: ['Partial outage: 2 of 5 services disrupted.', 'You are in position 3.', 'You are in position 4.', '4 of 6 changes left in 24 hours.'],
    fr: ['Panne partielle : 2 services sur 5 perturbés.', 'Tu es à la place 3.', 'Tu es à la place 4.', 'Encore 4 changements sur 6 en 24 heures.'],
    ja: ['一部障害: 2 件のサービスに障害があります（全 5 件中）。', 'あなたは 3番目です。', 'あなたは 4番目です。', '残り 4 / 6 回変更できます（24 時間以内）。'],
};

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'site_i18n_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const lang of ['en', 'fr', 'ja']) {
            const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: lang });
            const page = await ctx.newPage(), errors = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.goto(info.base + '/status.php');
            await page.waitForFunction(l => window.GnI18n && document.documentElement.lang === l, lang);
            const banner = () => page.locator('.st-banner > span').last().evaluate(e => e.firstChild.nodeValue.trim());
            t(await banner(), WANT[lang][0], `${lang}: Hinweis der Statusseite beim Laden`);
            await page.evaluate(() => { const p = document.createElement('p'); p.id = 'zz'; p.textContent = 'Du bist auf Platz 3.'; p.title = 'Noch 4 von 6 Wechseln in 24 Stunden.'; document.querySelector('.st-grid').append(p); });
            const el = page.locator('#zz'), settle = () => page.evaluate(() => new Promise(r => setTimeout(r, 50)));
            await settle();
            t(await el.textContent(), WANT[lang][1], `${lang}: nachgeladener Satz`);
            t(await el.getAttribute('title'), WANT[lang][3], `${lang}: title-Attribut`);
            await el.evaluate(e => { e.firstChild.nodeValue = 'Du bist auf Platz 4.'; }); await settle();
            t(await el.textContent(), WANT[lang][2], `${lang}: geänderte Zahl`);
            if (shots) await page.screenshot({ path: path.join(shots, `i18n-${lang}.png`) });
            for (const to of ['en', 'fr', 'ja', 'de']) {
                await page.evaluate(l => window.GnI18n.set(l), to);
                t([await banner(), await el.textContent(), await el.getAttribute('title')].join(' | '), [WANT[to][0], WANT[to][2], WANT[to][3]].join(' | '), `${lang} → ${to}: Sprachwechsel`);
            }
            t(errors.join(' | '), '', `${lang}: keine Skriptfehler`);
            await ctx.close();
        }
    } finally { await browser.close(); srv.stdin.end(); }
    console.log(fails ? `\n✖ ${fails} von ${n} fehlgeschlagen` : `\n✔ ${n} Prüfungen bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
