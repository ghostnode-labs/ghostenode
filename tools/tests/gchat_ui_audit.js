// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B7 – misst an der fertigen Seite: Schriftgröße, Kontrast (WCAG, Hintergründe übereinandergelegt), Trefferflächen, Quer-Scrollen.
'use strict';
module.exports = (page, hit) => page.evaluate(hit2 => {
    const problems = [];
    let checked = 0;
    const parse = c => { const m = c.match(/rgba?\(([^)]+)\)/); if (!m) return null; const p = m[1].split(/[ ,/]+/).filter(Boolean).map(Number); return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1]; };
    const over = (top, under) => [0, 1, 2].map(i => top[i] * top[3] + under[i] * (1 - top[3])).concat(1);
    const lum = c => { const f = v => { v /= 255; return v <= .03928 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4); }; return .2126 * f(c[0]) + .7152 * f(c[1]) + .0722 * f(c[2]); };
    function background(el) {
        const stack = [];
        for (let e = el; e; e = e.parentElement) { const c = parse(getComputedStyle(e).backgroundColor); if (c && c[3] > 0) { stack.push(c); if (c[3] >= 1) break; } }
        let out = parse(getComputedStyle(document.body).backgroundColor) || [255, 255, 255, 1];
        for (let i = stack.length - 1; i >= 0; i--) out = over(stack[i], out);
        return out;
    }
    const visible = el => { const r = el.getBoundingClientRect(), s = getComputedStyle(el); return r.width > 1 && r.height > 1 && s.visibility !== 'hidden' && !el.closest('.gc-sr, [hidden], [inert], .gc-skip') && !(el.closest('details:not([open])') && !el.closest('summary')); };
    const label = el => (el.tagName.toLowerCase() + '.' + el.className + ' „' + (el.textContent || el.getAttribute('aria-label') || '').trim().slice(0, 30) + '“');
    for (const el of document.querySelectorAll('#gchat *')) {
        if (!visible(el)) continue;
        const own = Array.from(el.childNodes).some(c => c.nodeType === 3 && c.textContent.trim()) || el.matches('input[type=text], input[type=password], input[type=search], textarea, select');
        if (!own || el.tagName === 'OPTION') continue;
        const s = getComputedStyle(el);
        checked++;
        if (parseFloat(s.fontSize) < 12) problems.push('Schrift ' + s.fontSize + ' ' + label(el));
        if (el.matches('.gc-emoji, .gc-chip') || el.disabled) continue;
        const bg = background(el), fg = over(parse(s.color), bg), a = lum(fg), b = lum(bg), ratio = (Math.max(a, b) + .05) / (Math.min(a, b) + .05);
        if (ratio < 4.5) problems.push('Kontrast ' + ratio.toFixed(2) + ' ' + label(el));
    }
    for (const el of document.querySelectorAll('#gchat button, #gchat a[href], #gchat summary, #gchat input, #gchat select, #gchat textarea')) {
        if (!visible(el)) continue;
        // Häkchen und Auswahlpunkte: die ganze Beschriftung ist die Fläche; Links im Text sind ausgenommen
        const box = (el.matches('input[type=checkbox], input[type=radio]') ? el.closest('label') : el).getBoundingClientRect();
        checked++;
        const min = el.matches('.gc-link, .gc-chip, summary, .gc-btn.small') ? 28 : hit2;
        if (box.width < min - .5 || box.height < min - .5) problems.push('Treffer ' + Math.round(box.width) + '×' + Math.round(box.height) + ' ' + label(el));
    }
    const de = document.documentElement;
    if (de.scrollWidth > de.clientWidth + 1) problems.push('Seite scrollt quer: ' + de.scrollWidth + ' > ' + de.clientWidth);
    for (const el of document.querySelectorAll('#gchat .gc-view, #gchat .gc-msgs, #gchat .gc-page, #gchat .gc-nav, #gchat .gc-dialog, #gchat .gc-convs')) {
        if (visible(el) && el.scrollWidth > el.clientWidth + 1) problems.push('Quer-Scrollen in ' + el.className + ': ' + el.scrollWidth + ' > ' + el.clientWidth);
    }
    return { problems, checked };
}, hit);
