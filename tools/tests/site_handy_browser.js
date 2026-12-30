// SPDX-License-Identifier: AGPL-3.0-only
// Handy-Ansicht als Gast (Playwright/Chromium, Touch) bei 360, 390 und 430 px: kein waagerechtes Scrollen, Menü auf/zu mit allen Einträgen erreichbar,
// Sprachwechsel und Anmeldung bedienbar, nichts von festen Leisten verdeckt, Trefferflächen mindestens 44 px hoch (Links im Fließtext ausgenommen).
// Zum Vergleich 1280 px mit Maus (nur waagerechtes Scrollen).
//   node tools/tests/site_handy_browser.js [Bilder-Ordner]     MESSEN=1 … listet alle zu kleinen Flächen
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
const PAGES = ['index.php', 'downloads.php', 'admin.php', 'admin.php?signup=1', 'community.php', 'ghostsearch.php', 'hilfe.php', 'impressum.php', 'regeln.php'];
let fails = 0, n = 0;
const t = (ok, name) => { n++; if (!ok) fails++; console.log((ok ? 'ok   ' : 'FAIL ') + name); };

// alle sichtbaren Bedienelemente, die niedriger als 44 px sind (Fließtext-Links ausgenommen)
const small = () => {
    const out = [];
    for (const el of document.querySelectorAll('a[href], button, input:not([type=hidden]), select, summary, textarea, [role=button], [role=menuitem]')) {
        const s = getComputedStyle(el), r = el.getBoundingClientRect();
        if (s.display === 'none' || s.visibility === 'hidden' || r.width < 2 || r.height < 2 || el.closest('[hidden], [aria-hidden=true]')) continue;
        if (el.matches('a') && s.display === 'inline' && el.closest('p, li, dd, td, small, label, figcaption, .desc, .muted, .rg-rule') && !el.closest('footer, .gn-sfoot, .dl-foot, .gate-foot')) continue;   // Link im Satz
        let h = Math.max(r.height, el.offsetHeight || 0);   // offsetHeight: unabhängig von Einblend-Animationen (transform)
        if (el.matches('input[type=checkbox], input[type=radio]')) h = (el.closest('label') || el).getBoundingClientRect().height;   // Beschriftung zählt mit
        if (h < 43.5) out.push({ h: Math.round(h * 10) / 10, tag: el.tagName.toLowerCase(), cls: String(el.className).slice(0, 30), txt: (el.textContent || el.value || el.getAttribute('aria-label') || el.getAttribute('name') || '').trim().slice(0, 30),
            area: el.closest('.gn-nav, .ld-top') ? 'Kopfleiste/Menü' : el.closest('footer, .ld-foot, .gn-foot, .sup-foot') ? 'Fußzeile' : el.closest('.gn-lang') ? 'Sprache' : 'Inhalt' });
    }
    return out;
};

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'site_gast_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    const min = {};
    try {
        for (const width of [360, 390, 430, 1280]) {
            const phone = width < 600;
            const ctx = await browser.newContext({ viewport: { width, height: phone ? 780 : 800 }, isMobile: phone, hasTouch: phone, locale: 'de' });
            for (const p of PAGES) {
                const page = await ctx.newPage(), errors = [], tag = `${width} ${p}`;
                page.on('pageerror', e => errors.push(e.message));
                await page.goto(info.base + '/' + p);
                await page.waitForFunction(() => window.GnI18n);
                const over = () => page.evaluate(w => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth, window.innerWidth) - w, width);
                const o = await over();
                t(o <= 0, `${tag}: kein waagerechtes Scrollen (${o} px zu breit)`);
                if (shots) await page.screenshot({ path: path.join(shots, `${width}-${p.replace(/[^a-z0-9]+/gi, '_')}.png`), fullPage: true });
                if (!phone) { await page.close(); continue; }
                const bad = await page.evaluate(small);
                for (const b of bad) min[b.area] = Math.min(min[b.area] ?? 99, b.h);
                // Menü (nicht auf der Startseite: eigene, immer sichtbare Leiste)
                if (await page.locator('.gn-burger').count()) {
                    await page.locator('.gn-burger').tap();
                    await page.waitForTimeout(60);
                    t(await page.locator('.gn-menu').isVisible(), `${tag}: Menü öffnet`);
                    bad.push(...await page.evaluate(small));
                    // jeder Eintrag lässt sich ins Bild rollen und liegt dort oben (nichts verdeckt ihn)
                    const hidden = await page.evaluate(() => [...document.querySelectorAll('.gn-menu a[href], .gn-menu button, .gn-menu input')].filter(el => {
                        if (!el.getClientRects().length || getComputedStyle(el).visibility === 'hidden') return false;
                        el.scrollIntoView({ block: 'center' });
                        const r = el.getBoundingClientRect(), top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                        return !(top && (el === top || el.contains(top) || top.contains(el)));
                    }).map(el => el.textContent.trim().slice(0, 30)));
                    t(!hidden.length, `${tag}: alle Menüeinträge erreichbar ${hidden.join(' | ')}`);
                    t(await over() <= 0, `${tag}: offenes Menü nicht breiter als der Schirm`);
                    if (shots && p === 'downloads.php') await page.screenshot({ path: path.join(shots, `${width}-menue.png`) });
                    await page.locator('.gn-burger').tap();
                    t(!await page.locator('.gn-menu').isVisible(), `${tag}: Menü schließt`);
                }
                // Sprachwechsel
                if (await page.locator('.gn-lang-btn').count()) {
                    if (!await page.locator('.gn-lang-btn').isVisible()) await page.locator('.gn-burger').tap();
                    await page.locator('.gn-lang-btn').tap();
                    bad.push(...(await page.evaluate(small)).filter(x => x.area === 'Sprache'));
                    const box = await page.locator('.gn-lang-menu').boundingBox();
                    t(!!box && box.x >= 0 && box.x + box.width <= width && box.y >= 0 && box.y + box.height <= 780, `${tag}: Sprachmenü ganz im Bild`);
                    if (shots && p === 'index.php') await page.screenshot({ path: path.join(shots, `${width}-sprache.png`) });
                    await page.locator('.gn-lang-menu button[data-l=fr]').tap();
                    t(await page.evaluate(() => document.documentElement.lang) === 'fr', `${tag}: Sprache wechselt`);
                    t(await over() <= 0, `${tag}: auf Französisch nicht breiter als der Schirm`);
                    const badFr = await page.evaluate(small);
                    bad.push(...badFr);
                    await page.evaluate(() => window.GnI18n.set('de'));
                    if (await page.locator('.gn-nav.open').count()) await page.locator('.gn-burger').tap();
                }
                // Anmeldung: Felder und Knopf antippbar, nicht verdeckt
                if (p.startsWith('admin.php')) {
                    await page.reload(); await page.waitForFunction(() => window.GnI18n);
                    const blocked = [];
                    for (const h of await page.locator('form input:visible:not([type=hidden]), form button:visible').elementHandles()) {
                        try { await h.scrollIntoViewIfNeeded(); await h.tap({ trial: true, timeout: 1500 }); } catch (e) { blocked.push(await h.evaluate(el => el.name || el.textContent.trim())); }
                    }
                    t(!blocked.length, `${tag}: Anmeldung bedienbar ${blocked.join(' | ')}`);
                }
                // Seitenende: die letzten Bedienelemente liegen nicht unter festen Leisten
                const covered = await page.evaluate(() => {
                    scrollTo(0, document.documentElement.scrollHeight);
                    // was nach oben unter die Kopfleiste gerollt ist, ist nicht „verdeckt“ – gesucht sind feste Leisten/Knöpfe über dem Seitenende
                    const head = document.querySelector('.gn-nav, .ld-top'), headBottom = head && getComputedStyle(head).position !== 'relative' ? head.getBoundingClientRect().bottom : 0;
                    return [...document.querySelectorAll('footer a, .ld-foot a, .sup-foot a, main a.btn, form button')].filter(el => {
                        const r = el.getBoundingClientRect(); if (!r.height || r.top < headBottom || r.bottom > innerHeight) return false;
                        const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                        return !(top && (el === top || el.contains(top) || top.contains(el)));
                    }).map(el => el.textContent.trim().slice(0, 30));
                });
                t(!covered.length, `${tag}: am Seitenende nichts verdeckt ${covered.join(' | ')}`);
                const uniq = [...new Map(bad.map(x => [x.tag + x.cls + x.txt, x])).values()];
                for (const b of uniq) min[b.area] = Math.min(min[b.area] ?? 99, b.h);
                if (process.env.MESSEN) uniq.forEach(b => console.log(`   ${tag} ${b.area} ${b.h}px ${b.tag}.${b.cls} „${b.txt}“`));
                t(!uniq.length, `${tag}: Trefferflächen mindestens 44 px` + (uniq.length ? ` (${uniq.length} zu klein, z. B. ${uniq.slice(0, 4).map(b => b.tag + '.' + b.cls + ' „' + b.txt + '“ ' + b.h).join('; ')})` : ''));
                t(!errors.length, `${tag}: keine Skriptfehler ${errors.join(' | ')}`);
                await page.close();
            }
            await ctx.close();
        }
    } finally { await browser.close(); srv.stdin.end(); }
    if (Object.keys(min).length) console.log('kleinste Höhe je Bereich (unter 44 px):', JSON.stringify(min));
    console.log(fails ? `\n✖ ${fails} von ${n} fehlgeschlagen` : `\n✔ ${n} Prüfungen bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
