'use strict';
/*
 * 9.4 – Lesbarkeits-Durchsicht der Webseite im Browser (Playwright, nur gegen eine Testkopie):
 *   BASE=http://127.0.0.1:8931 PAGES=design.php,index.php node tools/tests/contrast_sweep.js
 * Prüft je Seite, Thema (GhostNode dunkel / Warm) und Breite (390/1280/1920): Schrift ≥ 12 px, Kontrast ≥ 4,5:1 (Text auf dem
 * tatsächlich darunter liegenden einfarbigen Hintergrund; Verläufe/Bilder werden übersprungen), kein waagerechter Scroll,
 * Klickflächen ≥ 24 px bei gn-Bausteinen, keine JS-Fehler. Gleiches Verfahren wie die Layout-Durchsicht der App (tests/ui/layout-sweep.js).
 */
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8931';
const PAGES = (process.env.PAGES || 'design.php').split(',');
const WIDTHS = (process.env.WIDTHS || '390,1280,1920').split(',').map(Number);
const THEMES = (process.env.THEMES || 'dark,warm').split(',');

const CHECK = () => {
    const out = [];
    const vis = el => el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
    const name = el => el.id || (typeof el.className === 'string' ? el.className.trim().split(/\s+/).slice(0, 2).join('.') : '') || el.tagName;
    if (document.documentElement.scrollWidth > innerWidth + 1) out.push('Seite scrollt waagerecht ' + document.documentElement.scrollWidth + '>' + innerWidth);
    const rgb = c => { const m = (c || '').match(/rgba?\(([^)]+)\)/); if (!m) return null; const v = m[1].split(/[ ,\/]+/).filter(Boolean).map(Number); return [v[0], v[1], v[2], v.length > 3 ? v[3] : 1]; };
    const lum = c => { const f = x => { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); }; return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
    const bgOf = el => {
        const st = [];
        for (let a = el; a; a = a.parentElement) {
            const s = getComputedStyle(a);
            if (s.backgroundImage && s.backgroundImage !== 'none' && a !== document.body && a !== document.documentElement) return null;
            if (s.filter !== 'none' || parseFloat(s.opacity) < 1) return null;
            const c = rgb(s.backgroundColor); if (c && c[3] > 0) { st.push(c); if (c[3] >= 0.99) break; }
        }
        let base = [255, 255, 255];
        for (let i = st.length - 1; i >= 0; i--) { const c = st[i]; if (c[3] >= 0.99) { base = c.slice(0, 3); continue; } base = base.map((b, k) => b * (1 - c[3]) + c[k] * c[3]); }
        return base;
    };
    const main = document.querySelector('#main') || document.body, seen = new Set();
    const tw = document.createTreeWalker(main, NodeFilter.SHOW_TEXT);
    for (let n = tw.nextNode(), k = 0; n && k < 5000; n = tw.nextNode()) {
        const t = n.textContent.trim(); if (t.length < 2 || !/[\p{L}\p{N}]/u.test(t)) continue;
        const el = n.parentElement; if (!el || seen.has(el)) continue; seen.add(el); k++;
        if (!vis(el) || el.closest('details:not([open]) > :not(summary), [aria-hidden="true"], option, svg, [disabled], .disabled')) continue;
        const r = el.getBoundingClientRect(); if (!r.width || !r.height) continue;
        const cs = getComputedStyle(el), fs = parseFloat(cs.fontSize);
        if (fs < 11.95) out.push('Schrift<12px (' + fs.toFixed(1) + ') ' + name(el) + ' „' + t.slice(0, 24) + '“');
        const fg = rgb(cs.color); if (!fg) continue;
        const bg = bgOf(el); if (!bg) continue;
        const f = fg[3] < 1 ? bg.map((b, i) => b * (1 - fg[3]) + fg[i] * fg[3]) : fg;
        const L1 = lum(f), L2 = lum(bg), cr = (Math.max(L1, L2) + 0.05) / (Math.min(L1, L2) + 0.05);
        if (cr < 4.45) out.push('Kontrast ' + cr.toFixed(2) + ' ' + name(el) + ' „' + t.slice(0, 24) + '“');
    }
    document.querySelectorAll('.gn-btn, .gn-chip, .gn-tab, .gn-input').forEach(b => { if (!vis(b)) return; const r = b.getBoundingClientRect(); if (r.height < 23.5) out.push('Klickfläche<24px ' + name(b)); });
    return [...new Set(out)];
};

(async () => {
    const b = await chromium.launch();
    let bad = 0, checks = 0, jsErr = 0;
    for (const th of THEMES) for (const w of WIDTHS) for (const pg of PAGES) {
        const ctx = await b.newContext({ viewport: { width: w, height: 900 }, locale: 'de-DE' });
        const p = await ctx.newPage(); const errs = [];
        p.on('pageerror', e => errs.push(e.message));
        await p.addInitScript(t => { try { if (t === 'warm') localStorage.setItem('gnSiteTheme', 'warm'); } catch (e) { /* ohne Speicher */ } }, th);
        await p.goto(BASE + '/' + pg, { waitUntil: 'load' }); await p.waitForTimeout(400);
        const r = await p.evaluate(CHECK); checks++; jsErr += errs.length;
        if (r.length || errs.length) { bad++; console.log('✖', pg, th, w + 'px', [...r.slice(0, 6), ...errs.map(e => 'JS: ' + e)].join(' | ')); }
        await ctx.close();
    }
    await b.close();
    console.log('Prüfungen:', checks, 'mit Befund:', bad, 'JS-Fehler:', jsErr);
    process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
