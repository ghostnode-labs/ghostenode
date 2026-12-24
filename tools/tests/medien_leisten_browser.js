// SPDX-License-Identifier: AGPL-3.0-only
// Medien-Seitenleisten im Browser (Playwright/Chromium, Farbflächen, Suche nachgestellt, kein Netz): beide Modi bei 1600/1280/1000/700/360 px –
// Besitzerin, normale Person mit Tor, Mitglied und Gast.   node tools/tests/medien_leisten_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

const COL = ['#2b6f8f', '#8f6f2b', '#4f7f4b', '#6b4f8f', '#8f4b5a', '#2f5f6f', '#70702f', '#44557f', '#7f5a3a', '#3a7f6a', '#5a3a6f', '#6f7f8f'];
const flaeche = i => 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="640" height="640"><rect width="640" height="640" fill="' + COL[i % COL.length] + '"/></svg>');
const posts = prov => COL.map((c, i) => { const u = flaeche(i); return { provider: prov, id: String(100 + i), key: prov + ':' + (100 + i), page: 'https://example.org/' + i, url: u, sample: u, preview: u,
    v_preview: u, v_sample: u, v_url: u, x_preview: u, x_sample: u, x_url: u, ext: 'png', video: false, w: 640, h: 640, rating: 's', score: 3, tags: ['flaeche'], artists: [], sources: [] }; });

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_box_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    const searched = [];
    const alive = setInterval(() => srv.stdin.write('\n'), 10000);   // der Testserver beendet sich sonst nach 60 s ohne Eingabe

    async function open(role, mode, w, extra) {
        const ctx = await browser.newContext(Object.assign({ viewport: { width: w, height: 900 }, locale: 'de-DE', deviceScaleFactor: 2, hasTouch: w < 500 }, extra || {}));
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/medien.php', r => {
            if (r.request().method() !== 'POST') return r.fallback();
            const q = new URLSearchParams(r.request().postData() || ''), act = q.get('act');
            if (act === 'search') { searched.push(q.get('provider')); return r.fulfill({ json: { ok: true, more: false, hidden: 0, notes: [], posts: posts(q.get('provider')) } }); }
            if (act === 'ablage_verlauf') return r.fulfill({ json: { ok: true, mehr: false, liste: [1, 2, 3].map(i => ({ id: i, quelle: 'Test', name: 'testfarbe_' + i + '.png', status: i === 3 ? 'neu' : 'fertig', grund: '', bytes: 2000, am: 1700000000 })) } });
            return r.fallback();
        });
        if (role !== 'gast') await page.goto(info.base + '/__testlogin' + (role === 'person' ? '?o=1' : ''));
        if (role !== 'gast') await page.goto(info.base + '/medien.php?modus=' + mode);
        await page.goto(info.base + '/medien.php');
        await page.evaluate(() => localStorage.clear());
        await page.goto(info.base + '/medien.php');
        return { ctx, page, errors };
    }

    // Geometrie der drei Spalten
    const geo = page => page.evaluate(() => {
        const r = s => { const e = document.querySelector(s); if (!e) return null; const b = e.getBoundingClientRect(); return { x: b.x, y: b.y, r: b.right, b: b.bottom, w: b.width, h: b.height }; };
        return { left: r('.mdl-left'), main: r('.mdl-main'), right: r('.mdl-right'), scroll: document.documentElement.scrollWidth, client: document.documentElement.clientWidth };
    });
    const overlap = (a, b) => !!a && !!b && a.x < b.r - 1 && b.x < a.r - 1 && a.y < b.b - 1 && b.y < a.b - 1;
    const sizes = page => page.evaluate(() => {
        const els = [...document.querySelectorAll('.mdl-left, .mdl-right')].flatMap(a => [...a.querySelectorAll('*')]).filter(e => e.getClientRects().length && !e.closest('.ba-native'));
        const small = els.filter(e => e.matches('button, a[href], select, label.ns-check') && e.getBoundingClientRect().height < 28).map(e => e.outerHTML.slice(0, 90));
        const font = els.filter(e => [...e.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())).filter(e => parseFloat(getComputedStyle(e).fontSize) < 12).map(e => e.outerHTML.slice(0, 90));
        return { small, font };
    });
    const openLeft = async page => { const b = page.locator('.mdl-left .mdl-toggle'); if (await b.isVisible() && await b.getAttribute('aria-expanded') !== 'true') await b.click(); };
    const openRight = async page => { const b = page.locator('.mdl-right .mdl-toggle'); if (await b.count() && await b.isVisible() && await b.getAttribute('aria-expanded') !== 'true') await b.click(); };

    const CASES = [
        { role: 'besitzerin', mode: 'nsfw', right: true, dl: true }, { role: 'person', mode: 'nsfw', right: true, dl: false },
        { role: 'person', mode: 'sfw', right: true, dl: false }, { role: 'gast', mode: 'sfw', right: false, dl: false },
    ];
    try {
        for (const c of CASES) {
            for (const w of [1600, 1280, 1000, 700, 360]) {
                const name = c.role + ' ' + c.mode + ' ' + w;
                const { ctx, page, errors } = await open(c.role, c.mode, w);
                const sfw = c.mode === 'sfw', sel = sfw ? '#mdProv' : '#provider', res = sfw ? '#mdResults' : '#results';
                const html = await page.content();
                t((await page.locator('.mdl-right').count() === 1) === c.right, name + ': rechte Leiste ' + (c.right ? 'da' : 'nicht im HTML'));
                t(/mdaBar|mdaRecent|Letzte Downloads|medien-ablage/.test(html) === c.dl, name + ': Download-Teile ' + (c.dl ? 'da' : 'nicht im HTML'));
                if (sfw) t(!/redgifs|rule34|gelbooru|iwara|pixiv|storagebox/i.test(await page.locator('.mdl-left').innerHTML()), name + ': keine fremden Quellen in der Leiste');
                let g = await geo(page);
                t(g.scroll <= g.client, name + ': kein Querscrollen (' + g.scroll + '/' + g.client + ')');
                t(!overlap(g.left, g.main) && !overlap(g.right, g.main) && !overlap(g.left, g.right), name + ': keine Überlappung');
                if (w >= 1200) t(g.left.r <= g.main.x && (!c.right || (g.right.x >= g.main.r && Math.abs(g.right.w - 280) < 2)) && Math.abs(g.left.w - 232) < 2 && (c.right || g.client - g.main.r <= 20), name + ': Leiste | Inhalt' + (c.right ? ' | Leiste' : ' bis zum Rand'));
                else if (w > 700) t(g.left.r <= g.main.x && (!c.right || (g.right.b <= g.main.y + 1 && await page.locator('.mdl-right .mdl-toggle').isVisible() && await page.locator('#mdlRight').isHidden())), name + ': rechts als zugeklappter Block über dem Inhalt');
                else t(g.left.b <= g.main.y + 1 && await page.locator('.mdl-left .mdl-toggle').isVisible() && await page.locator('#mdlLeft').isHidden() && (!c.right || await page.locator('#mdlRight').isHidden()), name + ': beide zugeklappt, Knöpfe sichtbar');

                // Quelle links wählen: wechselt die Quelle, öffnet die Suche und sucht
                await openLeft(page);
                const src = page.locator('.mdl-src [data-quelle]').nth(1), id = await src.getAttribute('data-quelle'), before = searched.length;
                await src.click();
                await page.locator(res + ' [data-i]').first().waitFor();
                t(await page.locator(sel).inputValue() === id && await page.locator('[data-pane=search]').isVisible() && searched.slice(before).includes(id), name + ': Quelle „' + id + '“ links → Suche');
                t(await page.locator('.mdl-src [aria-current="true"]').count() === 1 && await page.locator('.mdl-src [data-quelle="' + id + '"]').getAttribute('aria-current') === 'true', name + ': aktive Quelle markiert');
                const feld = await page.evaluate(s => { const e = document.querySelector(s); return !!(e.closest('.md-f') || e.nextElementSibling).getClientRects().length; }, sel);
                t(feld === (w <= 700), name + ': Auswahlfeld nur auf dem Handy sichtbar');
                if (w <= 700) t(await page.locator('#mdlLeft').isHidden(), name + ': linke Leiste nach der Wahl wieder zu');
                t(await page.evaluate(() => [...document.querySelectorAll('[data-pane=search] form button, [data-pane=search] form select')].filter(e => e.getClientRects().length).every(e => e.scrollWidth <= e.clientWidth + 1)), name + ': Knöpfe im Suchformular nicht abgeschnitten');
                // Gleichklang in Gegenrichtung
                const other = await page.locator('.mdl-src [data-quelle]').nth(0).getAttribute('data-quelle');
                await page.evaluate(([s, v]) => { const e = document.querySelector(s); e.value = v; e.dispatchEvent(new Event('change', { bubbles: true })); }, [sel, other]);
                t(await page.locator('.mdl-src [data-quelle="' + other + '"]').getAttribute('aria-current') === 'true', name + ': Auswahlfeld → Leiste');

                await openLeft(page); await openRight(page);
                const s = await sizes(page);
                t(!s.small.length && !s.font.length, name + ': Ziele ≥ 28 px, Text ≥ 12 px ' + s.small.concat(s.font).join(' '));
                g = await geo(page);
                t(g.scroll <= g.client && !overlap(g.right, g.main) && !overlap(g.left, g.main), name + ': aufgeklappt ohne Querscrollen und Überlappung');

                // Großansicht: Leisten bleiben ab 1200 px frei
                await page.evaluate(() => window.scrollTo(0, 0));
                await page.locator(res + ' [data-i]').first().click();
                const lb = sfw ? '#mdLb' : '#lb';
                await page.locator(lb).waitFor();
                if (w >= 1200) {
                    const free = await page.evaluate(l => [...document.querySelectorAll('.mdl-left, .mdl-right')].every(a => { const b = a.getBoundingClientRect(), d = document.querySelector(l).getBoundingClientRect(); return b.right <= d.left || b.left >= d.right; }), lb);
                    t(free, name + ': Großansicht verdeckt die Leisten nicht');
                    t(await page.evaluate(() => [...document.querySelectorAll('.mdl-left, .mdl-right')].every(a => a.inert)), name + ': Leisten währenddessen nicht bedienbar');
                    const img = await page.locator(lb + ' .gp-box img').boundingBox(), side = await page.locator(lb + ' .gp-side').boundingBox();
                    t(img.width >= 240 && !overlap({ x: img.x, y: img.y, r: img.x + img.width, b: img.y + img.height }, { x: side.x, y: side.y, r: side.x + side.width, b: side.y + side.height }), name + ': Bild groß genug, neben bzw. über den Angaben');
                    if (shots && c.role === 'besitzerin') await page.screenshot({ path: path.join(shots, 'grossansicht-' + w + '.png') });
                }
                await page.keyboard.press('Escape');
                t(await page.locator(lb).isHidden() && await page.evaluate(() => [...document.querySelectorAll('.mdl-left, .mdl-right')].every(a => !a.inert)), name + ': Esc schließt, Leisten wieder frei');

                if (!sfw && w >= 1200) {
                    await page.locator('#sideSlide').click();
                    t(await page.locator(lb).isVisible() && /Diashow \(/.test(await page.locator('#lbSide [data-a=slide]').textContent()), name + ': Diashow aus der rechten Leiste');
                    await page.keyboard.press('Escape');
                }
                if (c.dl && w >= 1200) {
                    await page.locator('#mdaRecentList li b').first().waitFor();
                    t(await page.locator('#mdaRecentList li').count() === 3, name + ': letzte Downloads');
                    await page.locator('#mdaRecentAll').click();
                    t(await page.locator('#mdaLog').isVisible(), name + ': Knopf führt zum vollen Verlauf');
                }
                t(errors.length === 0, name + ': keine Skriptfehler ' + errors.join(' | '));
                await ctx.close();
            }
            if (c.mode === 'nsfw') {   // Panik-Taste mit Fokus in jeder Leiste
                for (const [side, focus] of [['links', '.mdl-src [data-quelle]'], ['links Bereich', '#tabs [data-tab]'], ['rechts Häkchen', '#blurToggle'], ['rechts Knopf', '#sideSlide']]) {
                    const { ctx, page } = await open(c.role, c.mode, 1600);
                    await page.locator(focus).first().focus();
                    await page.keyboard.press('Shift+P');
                    t(await page.waitForURL(/index\.php/, { timeout: 4000 }).then(() => true, () => false), c.role + ': Panik-Taste mit Fokus ' + side);
                    await ctx.close();
                }
            }
        }
        if (shots) {
            for (const [file, role, mode, w] of [['nsfw-besitzerin-1600', 'besitzerin', 'nsfw', 1600], ['nsfw-besitzerin-390', 'besitzerin', 'nsfw', 390], ['sfw-mitglied-1600', 'person', 'sfw', 1600]]) {
                const { ctx, page } = await open(role, mode, w, { viewport: { width: w, height: w < 500 ? 844 : 1000 } });
                await openLeft(page);
                await page.locator('.mdl-src [data-quelle]').first().click();
                await page.locator((mode === 'sfw' ? '#mdResults' : '#results') + ' [data-i]').first().waitFor();
                await page.waitForTimeout(400);
                await page.screenshot({ path: path.join(shots, file + '.png') });
                if (w < 500) { await openLeft(page); await openRight(page); await page.waitForTimeout(400); await page.screenshot({ path: path.join(shots, file + '-offen.png'), fullPage: true }); }
                await ctx.close();
            }
        }
    } finally {
        await browser.close();
        clearInterval(alive);
        srv.stdin.end();
    }
    console.log(n + ' Prüfungen, ' + fails + ' Fehler');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
