// SPDX-License-Identifier: AGPL-3.0-only
// Medien: Suchen und Begriffe favorisieren in beiden Ansichten (Playwright/Chromium, Farbflächen, Suche nachgestellt, kein Netz).
//   node tools/tests/medien_suchfav_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');
const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };
const U = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="640" height="640"><rect width="640" height="640" fill="#2b6f8f"/></svg>');
const posts = prov => Array.from({ length: 4 }, (_, i) => ({ provider: prov, id: String(i + 1), key: prov + ':' + (i + 1), page: 'https://example.org/' + i, url: U, sample: U, preview: U, v_preview: U, v_sample: U, v_url: U,
    x_preview: U, x_sample: U, x_url: U, ext: 'png', video: false, w: 640, h: 640, rating: 's', score: 0, tags: ['flaeche', 'blaue_wand'], artists: [], sources: [] }));
const LANG = 'loona_(helluva_boss) queen_bee-lzebub_(helluva_boss) vortex_(helluva_boss)';

async function lauf(browser, mode, w) {
    const name = mode + ' ' + w, sfw = mode === 'sfw', touch = w < 500;
    const srv = spawn('php', [path.join(__dirname, 'medien_box_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const alive = setInterval(() => srv.stdin.write('\n'), 10000);
    try {
        const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
        const ctx = await browser.newContext({ viewport: { width: w, height: 900 }, locale: 'de-DE', hasTouch: touch, isMobile: touch }), page = await ctx.newPage(), errors = [];
        const prov = sfw ? 'e926' : 'e621', res = sfw ? '#mdResults' : '#results', q = sfw ? '#mdQ' : '#q', lb = sfw ? '#mdLb' : '#lb', savedBox = sfw ? '#mdSavedBox' : '#savedBox';
        let suchen = [], alte = false;
        page.on('pageerror', e => errors.push(e.message));
        page.on('dialog', d => d.accept());
        await page.route('**/medien.php', async r => {
            if (r.request().method() !== 'POST') return r.fallback();
            const p = new URLSearchParams(r.request().postData() || '');
            if (p.get('act') === 'search') { suchen.push(p.get('q')); return r.fulfill({ json: { ok: true, more: false, hidden: 0, notes: [], posts: posts(p.get('provider')) } }); }
            if (p.get('act') === 'autocomplete') return r.fulfill({ json: { ok: true, tags: [] } });
            if (p.get('act') === 'saved' && alte) return r.fulfill({ json: { ok: true, items: [
                { id: 'alt1', name: LANG.slice(0, 60), provider: prov, q: LANG, rating: sfw ? 'safe' : 'explicit', order: 'score', mode },
                { id: 'alt2', name: 'Meine Flächen', provider: prov, q: 'flaeche', rating: sfw ? 'safe' : 'nsfw', order: 'new', mode }] } });
            return r.fallback();
        });
        await page.addInitScript(() => { delete window.IntersectionObserver; });
        await page.goto(info.base + '/__testlogin'); await page.goto(info.base + '/medien.php?modus=' + mode);
        await page.goto(info.base + '/medien.php');
        const skript = await (await page.request.get(info.base + '/assets/js/medien-suchfav.js')).text();
        t(!/redgifs|rule34|gelbooru|iwara|pixiv|reddit|bluesky|nsfw|18\+/i.test(skript), name + ': gemeinsames Skript nennt keine geschützten Quellen');
        const reiter = async k => { await page.evaluate(k => document.querySelector('[data-tab="' + k + '"]').click(), k); await page.waitForTimeout(250); };
        const warte = () => page.waitForTimeout(450);
        const stern = page.locator('.sf-haupt'), row = page.locator('.sf-row'), mehr = page.locator('.sf-mehrere');
        const eingabe = async v => { await page.fill(q, v); await page.waitForTimeout(100); await page.evaluate(s => { const a = document.querySelector('#ac'); if (a) a.hidden = true; }, q); };
        await reiter('search');
        await page.evaluate(([s, v]) => { const e = document.querySelector(s); e.value = v; e.dispatchEvent(new Event('change', { bubbles: true })); }, [sfw ? '#mdProv' : '#provider', prov]);

        // Stern am Suchfeld
        t(await stern.getAttribute('aria-label') === 'Suche favorisieren' && await stern.getAttribute('aria-pressed') === 'false' && await row.isHidden(), name + ': Stern neben dem Suchfeld, noch keine Zeile');
        await eingabe('fox_girl solo_wolf');
        await stern.click(); await warte();
        t(await stern.getAttribute('aria-pressed') === 'true' && await page.locator('.sf-such').count() === 1 && !(await page.locator('.sf-such .sf-chips').innerText()).includes('_'), name + ': ein Klick merkt, Begriffe ohne Unterstriche');
        await stern.click(); await warte();
        t(await stern.getAttribute('aria-pressed') === 'false' && await row.isHidden(), name + ': nochmal klicken entfernt');
        await stern.click(); await warte();
        await eingabe('etwas anderes');
        t(await stern.getAttribute('aria-pressed') === 'false', name + ': anderer Suchtext → Stern aus');

        // einzelne Begriffe
        await eingabe('eins'); const ohne = await mehr.isHidden();
        await eingabe('fox_girl solo_wolf'); await mehr.click();
        t(ohne && await page.locator('.sf-menu button').count() === 2, name + ': Menü „Begriffe“ erst ab zwei Begriffen');
        await page.locator('.sf-menu button').nth(0).click(); await warte();
        await page.locator('.sf-menu button').nth(1).click(); await warte();
        t(await page.locator('.sf-begriff').count() === 2 && await page.locator('.sf-menu button[aria-pressed="true"]').count() === 2, name + ': beide Begriffe gemerkt');
        await page.keyboard.press('Escape');
        t(await page.locator('.sf-menu').isHidden() && await mehr.evaluate(e => e === document.activeElement), name + ': Esc schließt, Fokus zurück');

        // Begriffe kombinieren (sucht nicht)
        await eingabe(''); suchen = [];
        const b = page.locator('.sf-begriff');
        await b.nth(0).click(); await b.nth(1).click();
        t(await page.inputValue(q) === 'fox_girl solo_wolf' && await b.nth(1).getAttribute('aria-pressed') === 'true' && suchen.length === 0 && await stern.getAttribute('aria-pressed') === 'true', name + ': Begriffe kombiniert, ohne Suche; gemerkte Suche erkannt');
        await b.nth(0).click();
        t(await page.inputValue(q) === 'solo_wolf' && await b.nth(0).getAttribute('aria-pressed') === 'false', name + ': nochmal → wieder heraus');
        await eingabe('ganz anderes'); await page.locator('.sf-such').click(); await warte();
        t(await page.inputValue(q) === 'fox_girl solo_wolf' && suchen.length === 1 && suchen[0] === 'fox_girl solo_wolf', name + ': Favoriten-Suche startet sofort');

        // Schlagwort in der Großansicht
        await page.locator(res + ' [data-i="0"]').click(); await warte(); suchen = [];
        const ts = page.locator(lb + ' [data-sfterm="blaue_wand"]');
        await ts.click(); await warte();
        t(await ts.getAttribute('aria-pressed') === 'true' && await page.locator(lb).isVisible() && suchen.length === 0 && await page.locator('.sf-begriff').count() === 3, name + ': Stern am Schlagwort merkt den Begriff, ohne zu suchen');
        t(await ts.evaluate((e, m) => e.getBoundingClientRect().height >= m && e.getBoundingClientRect().width >= m, touch ? 44 : 28), name + ': Trefferfläche am Schlagwort');
        if (shots) await page.screenshot({ path: path.join(shots, 'suchfav_gross_' + mode + '_' + w + '.png') });
        await page.keyboard.press('Escape');

        // Bearbeiten: umordnen und entfernen (Tastatur)
        const reihe = () => page.locator('.sf-begriff').allInnerTexts();
        await page.locator('.sf-edit').click();
        const vorher = await reihe();
        const vor = page.locator('.sf-item:has(.sf-begriff)').nth(0).locator('[data-sfmove="1"]');
        await vor.focus(); await page.keyboard.press('Enter'); await warte();
        const nachher = await reihe();
        t(nachher[0] === vorher[1] && nachher[1] === vorher[0] && await page.evaluate(() => document.activeElement.dataset.sfmove !== undefined), name + ': umordnen mit der Tastatur, Fokus bleibt (' + nachher.join(', ') + ')');
        await page.locator('.sf-item:has(.sf-begriff)').nth(2).locator('[data-sfdel]').click(); await warte();
        t((await reihe()).length === 2 && await page.locator('.sf-edit').getAttribute('aria-pressed') === 'true', name + ': Kreuz entfernt');
        if (shots) await page.screenshot({ path: path.join(shots, 'suchfav_bearbeiten_' + mode + '_' + w + '.png') });
        await page.locator('.sf-edit').click();

        // Neuladen
        await page.reload(); await reiter('search'); await warte();
        t(await page.locator('.sf-such').count() === 1 && JSON.stringify(await reihe()) === JSON.stringify(nachher.slice(0, 2)), name + ': nach dem Neuladen noch da, gleiche Reihenfolge');

        // mehr als 12
        await page.evaluate(([s, v]) => { const e = document.querySelector(s); e.value = v; e.dispatchEvent(new Event('change', { bubbles: true })); }, [sfw ? '#mdProv' : '#provider', prov]);
        await eingabe('a1 a2 a3 a4 a5 a6 a7 a8 a9 a10 a11 a12'); await mehr.click();
        for (let i = 0; i < 12; i++) await page.locator('.sf-menu button').nth(i).click();
        await page.waitForFunction(() => document.querySelectorAll('.sf-menu [aria-pressed="true"]').length === 12);
        await page.keyboard.press('Escape'); await page.locator('.sf-menu').evaluate(e => { e.hidden = true; });
        const sicht = () => page.locator('.sf-list .sf-item').count();
        t(await sicht() === 12 && await page.locator('.sf-mehr').isVisible(), name + ': zuerst 12, dann „Mehr anzeigen“');
        await page.locator('.sf-mehr').click();
        t(await sicht() === 15 && await page.locator('.sf-mehr').getAttribute('aria-expanded') === 'true', name + ': alle sichtbar (' + await sicht() + ')');
        const mass = await page.evaluate(m => ({
            quer: document.documentElement.scrollWidth <= document.documentElement.clientWidth,
            gross: [...document.querySelectorAll('.sf-row button, .sf-group > button')].filter(e => e.offsetParent).every(e => e.getBoundingClientRect().height >= m && e.getBoundingClientRect().width >= m && parseFloat(getComputedStyle(e).fontSize) >= 12),
            zeile: (() => { const l = document.querySelector('.sf-list'), tops = new Set([...l.children].map(c => Math.round(c.getBoundingClientRect().top))); return { eine: tops.size === 1, rollt: l.scrollWidth > l.clientWidth }; })(),
        }), touch ? 44 : 28);
        t(mass.quer && mass.gross, name + ': kein Querscrollen der Seite, Größen in Ordnung ' + JSON.stringify(mass));
        if (w < 500) t(mass.zeile.eine && mass.zeile.rollt, name + ': schmal eine Zeile, waagerecht scrollbar');
        if (shots) await page.screenshot({ path: path.join(shots, 'suchfav_suche_' + mode + '_' + w + '.png') });

        // gespeicherte Suchen: alter, abgeschnittener Eintrag
        alte = true; await reiter('saved'); await warte();
        const erste = page.locator(savedBox + ' .sf-info').first();
        const text = await erste.innerText();
        t((text.match(/loona/g) || []).length === 1 && (text.match(/vortex/g) || []).length === 1 && !text.includes('_') && await erste.getAttribute('title') === LANG, name + ': Suche nur einmal, lesbar, echter Text im title: ' + text.replace(/\n/g, ' | '));
        t(text.includes('beste Bewertung') && (sfw || text.includes('Explizit')) && !/explicit|score/.test(text), name + ': Inhalt und Sortierung in Klartext');
        t((await page.locator(savedBox + ' .sf-info').nth(1).innerText()).includes('Meine Flächen'), name + ': eigener Name bleibt');
        const st = page.locator(savedBox + ' [data-sfentry]').first();
        await st.click(); await warte();
        t(await st.getAttribute('aria-pressed') === 'true', name + ': Stern in „Gespeichert“ legt in die Favoriten');
        t(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), name + ': „Gespeichert“ ohne Querscrollen');
        if (shots) await page.screenshot({ path: path.join(shots, 'suchfav_gespeichert_' + mode + '_' + w + '.png') });
        await reiter('search'); await warte();
        t(await page.locator('.sf-such').count() === 2, name + ': steht jetzt in der Zeile „Favoriten“');
        t(!errors.length, name + ': keine Skriptfehler ' + errors.join(' | '));
        await ctx.close();
    } finally { clearInterval(alive); srv.stdin.end(); srv.kill(); }
}

(async () => {
    const browser = await chromium.launch();
    try { await Promise.all([['sfw', 1600], ['sfw', 360], ['nsfw', 1600], ['nsfw', 360]].map(a => lauf(browser, ...a))); } finally { await browser.close(); }
    console.log(fails ? fails + ' von ' + n + ' fehlgeschlagen' : n + '/' + n + ' bestanden'); process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
