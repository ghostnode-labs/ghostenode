/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks QR – Aussehen: aus dem Modul-Raster (qr.js) wird EINE Zeichnung aus Pfaden (nur M/L/C/Z), die Canvas, SVG und PDF gleich nutzen.
 * Eigene Umsetzung. Läuft nur im Browser (Teile ohne DOM auch unter Node für Tests). */
(function (g) {
    'use strict';
    const K = 0.5522847498;   // Kreis als kubische Bézier-Kurve
    const COLOR = /^#[0-9a-f]{6}$/i;
    const color = (c, d) => (typeof c === 'string' && COLOR.test(c) ? c.toLowerCase() : d);
    const num = v => Math.round(v * 1000) / 1000;

    const DOTS = ['square', 'rounded', 'dots', 'diamond', 'fluid'];
    const EYES = ['square', 'rounded', 'circle', 'leaf'];
    const DEFAULTS = { ecc: 'M', margin: 4, fg: '#000000', bg: '#ffffff', transparent: false, grad: 'none', fg2: '#1a3a8f', angle: 45, dots: 'square', eyeOuter: 'square', eyeInner: 'square',
        eyeColor: '', eyeInnerColor: '', logo: 'none', logoService: 'ghostdrop', logoSize: 0.2, logoSpace: true, frame: false, frameText: 'SCAN MICH', framePos: 'bottom', frameColor: '#000000', frameTextColor: '#ffffff', bgDim: 0.8 };

    /** nur bekannte Schlüssel mit geprüften Werten (auch für eingelesene Vorlagen) */
    function sanitize(s) {
        s = s && typeof s === 'object' ? s : {};
        const d = DEFAULTS, pick = (v, list, def) => (list.includes(v) ? v : def), n = (v, lo, hi, def) => (typeof v === 'number' && isFinite(v) ? Math.min(hi, Math.max(lo, v)) : def);
        return {
            ecc: pick(s.ecc, ['L', 'M', 'Q', 'H'], d.ecc), margin: Math.round(n(s.margin, 0, 10, d.margin)), fg: color(s.fg, d.fg), bg: color(s.bg, d.bg), transparent: s.transparent === true,
            grad: pick(s.grad, ['none', 'linear', 'radial'], d.grad), fg2: color(s.fg2, d.fg2), angle: Math.round(n(s.angle, 0, 359, d.angle)), dots: pick(s.dots, DOTS, d.dots),
            eyeOuter: pick(s.eyeOuter, EYES, d.eyeOuter), eyeInner: pick(s.eyeInner, EYES, d.eyeInner), eyeColor: color(s.eyeColor, ''), eyeInnerColor: color(s.eyeInnerColor, ''),
            logo: pick(s.logo, ['none', 'wolf', 'ghostnode', 'service', 'custom'], d.logo), logoService: typeof s.logoService === 'string' && /^[a-z0-9-]{1,30}$/.test(s.logoService) ? s.logoService : d.logoService, logoSize: n(s.logoSize, 0.1, 0.28, d.logoSize), logoSpace: s.logoSpace !== false,
            frame: s.frame === true, frameText: typeof s.frameText === 'string' ? s.frameText.replace(/[\u0000-\u001f\u007f]/g, '').slice(0, 40) : d.frameText,
            framePos: pick(s.framePos, ['top', 'bottom'], d.framePos), frameColor: color(s.frameColor, d.frameColor), frameTextColor: color(s.frameTextColor, d.frameTextColor), bgDim: n(s.bgDim, 0, 1, d.bgDim)
        };
    }

    // ---- Formen (im Uhrzeigersinn; ccw = Loch) ----
    function poly(p, pts) { pts.forEach((q, i) => p.push([i ? 'L' : 'M', q[0], q[1]])); p.push(['Z']); }
    /** Rechteck mit je Ecke eigenem Radius [oben links, oben rechts, unten rechts, unten links] */
    function rrect(p, x, y, w, h, r, ccw) {
        const [a, b, c, d] = typeof r === 'number' ? [r, r, r, r] : r, k = 1 - K;
        if (!ccw) {
            p.push(['M', x + a, y], ['L', x + w - b, y]);
            if (b) p.push(['C', x + w - b * k, y, x + w, y + b * k, x + w, y + b]);
            p.push(['L', x + w, y + h - c]);
            if (c) p.push(['C', x + w, y + h - c * k, x + w - c * k, y + h, x + w - c, y + h]);
            p.push(['L', x + d, y + h]);
            if (d) p.push(['C', x + d * k, y + h, x, y + h - d * k, x, y + h - d]);
            p.push(['L', x, y + a]);
            if (a) p.push(['C', x, y + a * k, x + a * k, y, x + a, y]);
        } else {
            p.push(['M', x + a, y]);
            if (a) p.push(['C', x + a * k, y, x, y + a * k, x, y + a]);
            p.push(['L', x, y + h - d]);
            if (d) p.push(['C', x, y + h - d * k, x + d * k, y + h, x + d, y + h]);
            p.push(['L', x + w - c, y + h]);
            if (c) p.push(['C', x + w - c * k, y + h, x + w, y + h - c * k, x + w, y + h - c]);
            p.push(['L', x + w, y + b]);
            if (b) p.push(['C', x + w, y + b * k, x + w - b * k, y, x + w - b, y]);
        }
        p.push(['Z']);
    }
    const eyeRadius = (shape, size) => {
        if (shape === 'rounded') return [size * 0.28, size * 0.28, size * 0.28, size * 0.28];
        if (shape === 'circle') return [size / 2, size / 2, size / 2, size / 2];
        if (shape === 'leaf') return [size * 0.4, 0, size * 0.4, 0];
        return [0, 0, 0, 0];
    };
    function finderZones(n) { return [[0, 0], [n - 7, 0], [0, n - 7]]; }
    const inFinder = (x, y, n) => (x < 7 && y < 7) || (x >= n - 7 && y < 7) || (x < 7 && y >= n - 7);

    /** Datenmodule als Pfad (Koordinaten in Modulen, Ursprung = linke obere Ecke des Codes) */
    function modulePath(M, style, skip, ox, oy) {
        const n = M.length, p = [];
        const on = (x, y) => x >= 0 && y >= 0 && x < n && y < n && M[y][x] && !inFinder(x, y, n) && !(skip && skip(x, y));
        for (let y = 0; y < n; y++) for (let x = 0; x < n; x++) {
            if (!on(x, y)) continue;
            const X = ox + x, Y = oy + y;
            if (style === 'square') { let w = 1; while (on(x + w, y)) w++; poly(p, [[X, Y], [X + w, Y], [X + w, Y + 1], [X, Y + 1]]); x += w - 1; }
            else if (style === 'rounded') rrect(p, X + 0.04, Y + 0.04, 0.92, 0.92, 0.3);
            else if (style === 'dots') rrect(p, X + 0.06, Y + 0.06, 0.88, 0.88, 0.44);
            else if (style === 'diamond') poly(p, [[X + 0.5, Y - 0.1], [X + 1.1, Y + 0.5], [X + 0.5, Y + 1.1], [X - 0.1, Y + 0.5]]);
            else {   // „flüssig“: Ecken nur dort rund, wo beide Nachbarn hell sind – angrenzende Module verschmelzen
                const t = on(x, y - 1), b = on(x, y + 1), l = on(x - 1, y), r = on(x + 1, y);
                rrect(p, X, Y, 1, 1, [!t && !l ? 0.5 : 0, !t && !r ? 0.5 : 0, !b && !r ? 0.5 : 0, !b && !l ? 0.5 : 0]);
            }
        }
        return p;
    }

    /**
     * Zeichnung bauen. opt = sanitize(), extra = { logoImg, bgImg } (schon geladene Bilder).
     * → { w, h, items: [{type:'path', d:[…], fill, grad, rule} | {type:'image', img, x,y,w,h, alpha} | {type:'rect', …} | {type:'text', …}], grad }
     */
    function scene(M, opt, extra) {
        const o = sanitize(opt), e = extra || {}, n = M.length, q = o.margin, side = n + 2 * q;
        const items = [];
        const band = o.frame ? Math.max(4, Math.round(side * 0.16)) : 0, border = o.frame ? Math.max(0.8, side * 0.03) : 0;
        const w = side + 2 * border, h = side + 2 * border + band;
        const ox = border, oy = border + (o.frame && o.framePos === 'top' ? band : 0);
        const box = (x, y, bw, bh, r) => { const p = []; rrect(p, x, y, bw, bh, r); return p; };
        if (o.frame) { const d = box(0, 0, w, h, side * 0.04); rrect(d, ox, oy, side, side, 0, true); items.push({ type: 'path', d, fill: o.frameColor, role: 'frame' }); }   // Loch für den Code
        if (!o.transparent) items.push({ type: 'path', d: box(ox, oy, side, side, 0), fill: o.bg, role: 'bg' });
        if (e.bgImg) {
            items.push({ type: 'image', img: e.bgImg, x: ox, y: oy, w: side, h: side, cover: true, role: 'bgimg' });
            items.push({ type: 'path', d: box(ox, oy, side, side, 0), fill: o.bg, alpha: o.bgDim, role: 'dim' });
        }
        const cx = ox + q, cy = oy + q;
        const hasLogo = o.logo !== 'none' && !!e.logoImg;
        const ls = hasLogo ? o.logoSize * n : 0, pad = hasLogo && o.logoSpace ? 1 : 0;
        const lo = (n - ls) / 2 - pad, hi = (n + ls) / 2 + pad;
        const skip = hasLogo && o.logoSpace ? (x, y) => x + 0.5 > lo && x + 0.5 < hi && y + 0.5 > lo && y + 0.5 < hi : null;
        const grad = o.grad === 'none' ? null : { type: o.grad, c1: o.fg, c2: o.fg2, angle: o.angle, x: cx, y: cy, s: n };
        items.push({ type: 'path', d: modulePath(M, o.dots, skip, cx, cy), fill: o.fg, grad, role: 'modules' });
        const outer = [], inner = [];
        for (const [fx, fy] of finderZones(n)) {
            const x = cx + fx, y = cy + fy;
            rrect(outer, x, y, 7, 7, eyeRadius(o.eyeOuter, 7));
            rrect(outer, x + 1, y + 1, 5, 5, eyeRadius(o.eyeOuter, 5), true);
            rrect(inner, x + 2, y + 2, 3, 3, eyeRadius(o.eyeInner, 3));
        }
        items.push({ type: 'path', d: outer, fill: o.eyeColor || o.fg, grad: o.eyeColor ? null : grad, rule: 'evenodd', role: 'eye' });
        items.push({ type: 'path', d: inner, fill: o.eyeInnerColor || o.eyeColor || o.fg, grad: o.eyeInnerColor || o.eyeColor ? null : grad, role: 'eyein' });
        if (hasLogo) {
            const x = cx + (n - ls) / 2, y = cy + (n - ls) / 2;
            if (o.logoSpace) items.push({ type: 'path', d: box(x - 0.6, y - 0.6, ls + 1.2, ls + 1.2, 1.2), fill: o.bg, role: 'logobg' });
            items.push({ type: 'image', img: e.logoImg, x, y, w: ls, h: ls, role: 'logo' });
        }
        if (o.frame && o.frameText) {
            const ty = o.framePos === 'top' ? border : border + side;
            items.push({ type: 'text', text: o.frameText, x: w / 2, y: ty + band / 2, size: Math.min(band * 0.62, (w * 0.9) / Math.max(1, o.frameText.length * 0.62)), fill: o.frameTextColor, role: 'text' });
        }
        return { w, h, side, items, opt: o, modules: n, module: 1 };
    }

    const pathString = (d, s) => d.map(c => c[0] + c.slice(1).map(v => num(v * s)).join(' ')).join('');
    function gradientLine(gr, s) {
        const a = (gr.angle * Math.PI) / 180, mx = (gr.x + gr.s / 2) * s, my = (gr.y + gr.s / 2) * s, r = (gr.s / 2) * s * (Math.abs(Math.cos(a)) + Math.abs(Math.sin(a)));
        return [mx - Math.cos(a) * r, my - Math.sin(a) * r, mx + Math.cos(a) * r, my + Math.sin(a) * r, mx, my, (gr.s / 2) * s * 1.2];
    }
    /** Bild so zuschneiden, dass es das Quadrat füllt (cover) → [sx, sy, sw, sh] */
    function coverRect(iw, ih, w, h) { const k = Math.max(w / iw, h / ih), sw = w / k, sh = h / k; return [(iw - sw) / 2, (ih - sh) / 2, sw, sh]; }

    /** auf ein Canvas zeichnen: width = Breite in Pixeln (Höhe folgt) */
    function draw(canvas, sc, width) {
        const s = width / sc.w;
        canvas.width = Math.round(sc.w * s); canvas.height = Math.round(sc.h * s);
        const c = canvas.getContext('2d');
        c.clearRect(0, 0, canvas.width, canvas.height);
        for (const it of sc.items) {
            c.save();
            if (it.type === 'path') {
                let fill = it.fill;
                if (it.grad) {
                    const [x1, y1, x2, y2, mx, my, rr] = gradientLine(it.grad, s);
                    fill = it.grad.type === 'linear' ? c.createLinearGradient(x1, y1, x2, y2) : c.createRadialGradient(mx, my, 0, mx, my, rr);
                    fill.addColorStop(0, it.grad.c1); fill.addColorStop(1, it.grad.c2);
                }
                c.fillStyle = fill; if (it.alpha !== undefined) c.globalAlpha = it.alpha;
                c.fill(new Path2D(pathString(it.d, s)), it.rule || 'nonzero');
            } else if (it.type === 'image') {
                const iw = it.img.naturalWidth || it.img.width, ih = it.img.naturalHeight || it.img.height;
                if (it.cover) { const [sx, sy, sw, sh] = coverRect(iw, ih, it.w, it.h); c.drawImage(it.img, sx, sy, sw, sh, it.x * s, it.y * s, it.w * s, it.h * s); }
                else { const k = Math.min(it.w / iw, it.h / ih), dw = iw * k, dh = ih * k; c.drawImage(it.img, (it.x + (it.w - dw) / 2) * s, (it.y + (it.h - dh) / 2) * s, dw * s, dh * s); }
            } else {
                c.fillStyle = it.fill; c.textAlign = 'center'; c.textBaseline = 'middle';
                let size = it.size * s;
                const font = z => '700 ' + z + 'px Helvetica, Arial, sans-serif';
                c.font = font(size);
                const max = sc.w * s * 0.92, mw = c.measureText(it.text).width;
                if (mw > max) c.font = font(size * max / mw);
                c.fillText(it.text, it.x * s, it.y * s);
            }
            c.restore();
        }
        return canvas;
    }

    const xml = s => String(s).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
    /** SVG-Text. toData(img) → data:image/png;base64,… (nur selbst neu gezeichnete Rasterbilder) */
    function svg(sc, width, toData) {
        const s = 10, W = num(sc.w * s), H = num(sc.h * s);
        const defs = [], body = [];
        let gid = 0;
        for (const it of sc.items) {
            if (it.type === 'path') {
                let fill = color(it.fill, '#000000');
                if (it.grad) {
                    const [x1, y1, x2, y2, mx, my, rr] = gradientLine(it.grad, s), id = 'g' + (++gid);
                    const stops = '<stop offset="0" stop-color="' + color(it.grad.c1, '#000000') + '"/><stop offset="1" stop-color="' + color(it.grad.c2, '#000000') + '"/>';
                    defs.push(it.grad.type === 'linear'
                        ? '<linearGradient id="' + id + '" gradientUnits="userSpaceOnUse" x1="' + num(x1) + '" y1="' + num(y1) + '" x2="' + num(x2) + '" y2="' + num(y2) + '">' + stops + '</linearGradient>'
                        : '<radialGradient id="' + id + '" gradientUnits="userSpaceOnUse" cx="' + num(mx) + '" cy="' + num(my) + '" r="' + num(rr) + '">' + stops + '</radialGradient>');
                    fill = 'url(#' + id + ')';
                }
                body.push('<path d="' + pathString(it.d, s) + '" fill="' + fill + '"' + (it.rule === 'evenodd' ? ' fill-rule="evenodd"' : '') + (it.alpha !== undefined ? ' fill-opacity="' + num(it.alpha) + '"' : '') + '/>');
            } else if (it.type === 'image') {
                const data = toData ? toData(it) : '';
                if (/^data:image\/(png|jpeg);base64,[A-Za-z0-9+/=]+$/.test(data))
                    body.push('<image x="' + num(it.x * s) + '" y="' + num(it.y * s) + '" width="' + num(it.w * s) + '" height="' + num(it.h * s) + '" preserveAspectRatio="' + (it.cover ? 'xMidYMid slice' : 'xMidYMid meet') + '" href="' + data + '"/>');
            } else {
                body.push('<text x="' + num(it.x * s) + '" y="' + num(it.y * s) + '" text-anchor="middle" dominant-baseline="central" font-family="Helvetica, Arial, sans-serif" font-weight="700" font-size="' + num(it.size * s) + '" fill="' + color(it.fill, '#ffffff') + '">' + xml(it.text) + '</text>');
            }
        }
        return '<?xml version="1.0" encoding="UTF-8"?>\n<svg xmlns="http://www.w3.org/2000/svg" width="' + Math.round(width) + '" height="' + Math.round(width * sc.h / sc.w) + '" viewBox="0 0 ' + W + ' ' + H + '">'
            + (defs.length ? '<defs>' + defs.join('') + '</defs>' : '') + body.join('') + '</svg>';
    }

    g.GLRender = { DEFAULTS, DOTS, EYES, sanitize, scene, draw, svg, pathString, gradientLine, coverRect };
})(typeof window !== 'undefined' ? window : globalThis);
