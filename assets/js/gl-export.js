/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks QR – Ausgabe: eigene kleine Vektor-PDF (PDF 1.4, nach ISO 32000: Pfade, Verläufe, JPEG-Bilder, Helvetica) und eigene ZIP-Datei
 * ohne Kompression (APPNOTE von PKWARE, Methode 0, Dateinamen UTF-8). Eigene Umsetzung, keine Bibliothek. Auch unter Node (Tests). */
(function (g) {
    'use strict';
    const enc = new TextEncoder();
    const concat = parts => { const len = parts.reduce((s, p) => s + p.length, 0), out = new Uint8Array(len); let o = 0; for (const p of parts) { out.set(p, o); o += p.length; } return out; };
    const f = v => (Math.round(v * 1000) / 1000).toString();
    const rgb = hex => [1, 3, 5].map(i => f(parseInt(hex.slice(i, i + 2), 16) / 255)).join(' ');
    /** WinAnsi-Text als PDF-Zeichenkette; Zeichen außerhalb werden zu „?“ */
    function pdfString(s) {
        const map = { '€': 128, '‚': 130, '„': 132, '…': 133, '‘': 145, '’': 146, '“': 147, '”': 148, '–': 150, '—': 151 };
        let out = '';
        for (const ch of String(s)) {
            let c = map[ch] || ch.codePointAt(0);
            if (c > 255 || c < 32) c = 63;
            out += c === 40 || c === 41 || c === 92 ? '\\' + String.fromCharCode(c) : c < 127 ? String.fromCharCode(c) : '\\' + c.toString(8).padStart(3, '0');
        }
        return '(' + out + ')';
    }
    /** Helvetica-Bold: grobe Breiten (Tausendstel) reichen zum Zentrieren */
    const textWidth = (s, size) => [...String(s)].reduce((w, c) => w + (/[ .,:;!|'il]/.test(c) ? 0.28 : /[fjrtI()[\]-]/.test(c) ? 0.36 : /[MWmw@]/.test(c) ? 0.86 : /[A-ZÄÖÜ]/.test(c) ? 0.69 : 0.57), 0) * size;

    function Pdf() {
        const objs = [];   // Nummer - 1 → Uint8Array (ohne „n 0 obj“)
        const add = body => { objs.push(typeof body === 'string' ? enc.encode(body) : body); return objs.length; };
        const stream = (dict, data) => add(concat([enc.encode('<< ' + dict + ' /Length ' + data.length + ' >>\nstream\n'), data, enc.encode('\nendstream')]));
        const catalog = add(''), pagesId = add(''), font = add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        const pages = [];
        return {
            /**
             * Seite w×h Punkt; draw(api) zeichnet. api.path(cmds, {fill, rule, alpha, grad}) mit Koordinaten in Punkt von OBEN links,
             * api.image(jpegBytes, pxW, pxH, x, y, w, h, clip), api.text(str, x, y(Mitte), size, color), api.line(x1,y1,x2,y2)
             */
            page(w, h, draw) {
                let c = '';
                const xobj = {}, shading = {}, states = {};
                const pathOps = cmds => cmds.map(k => k[0] === 'M' ? f(k[1]) + ' ' + f(h - k[2]) + ' m' : k[0] === 'L' ? f(k[1]) + ' ' + f(h - k[2]) + ' l'
                    : k[0] === 'C' ? [1, 3, 5].map(i => f(k[i]) + ' ' + f(h - k[i + 1])).join(' ') + ' c' : 'h').join('\n');
                const api = {
                    path(cmds, o) {
                        c += 'q\n';
                        if (o.alpha !== undefined) { const n = 'G' + Math.round(o.alpha * 100); states[n] = add('<< /Type /ExtGState /ca ' + f(o.alpha) + ' >>'); c += '/' + n + ' gs\n'; }
                        if (o.grad) {
                            const gr = o.grad, fn = add('<< /FunctionType 2 /Domain [0 1] /C0 [' + rgb(gr.c1) + '] /C1 [' + rgb(gr.c2) + '] /N 1 >>');
                            const coords = gr.type === 'linear' ? [gr.p[0], h - gr.p[1], gr.p[2], h - gr.p[3]] : [gr.p[4], h - gr.p[5], 0, gr.p[4], h - gr.p[5], gr.p[6]];
                            const n = 'S' + (Object.keys(shading).length + 1);
                            shading[n] = add('<< /ShadingType ' + (gr.type === 'linear' ? 2 : 3) + ' /ColorSpace /DeviceRGB /Coords [' + coords.map(f).join(' ') + '] /Function ' + fn + ' 0 R /Extend [true true] >>');
                            c += pathOps(cmds) + '\n' + (o.rule === 'evenodd' ? 'W* n\n' : 'W n\n') + '/' + n + ' sh\n';
                        } else c += rgb(o.fill) + ' rg\n' + pathOps(cmds) + '\n' + (o.rule === 'evenodd' ? 'f*\n' : 'f\n');
                        c += 'Q\n';
                    },
                    image(jpeg, pw, ph, x, y, iw, ih, clip) {
                        const n = 'I' + (Object.keys(xobj).length + 1);
                        xobj[n] = stream('/Type /XObject /Subtype /Image /Width ' + pw + ' /Height ' + ph + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode', jpeg);
                        c += 'q\n' + (clip ? f(clip[0]) + ' ' + f(h - clip[1] - clip[3]) + ' ' + f(clip[2]) + ' ' + f(clip[3]) + ' re W n\n' : '') + f(iw) + ' 0 0 ' + f(ih) + ' ' + f(x) + ' ' + f(h - y - ih) + ' cm /' + n + ' Do\nQ\n';
                    },
                    text(str, x, y, size, color) { c += 'BT /F1 ' + f(size) + ' Tf ' + rgb(color) + ' rg ' + f(x - textWidth(str, size) / 2) + ' ' + f(h - y - size * 0.35) + ' Td ' + pdfString(str) + ' Tj ET\n'; },
                    line(x1, y1, x2, y2) { c += '0.4 w 0 0 0 RG ' + f(x1) + ' ' + f(h - y1) + ' m ' + f(x2) + ' ' + f(h - y2) + ' l S\n'; }
                };
                draw(api);
                const content = stream('', enc.encode(c));
                const dict = o => Object.entries(o).map(([k, v]) => '/' + k + ' ' + v + ' 0 R').join(' ');
                pages.push(add('<< /Type /Page /Parent ' + pagesId + ' 0 R /MediaBox [0 0 ' + f(w) + ' ' + f(h) + '] /Contents ' + content + ' 0 R /Resources << /Font << /F1 ' + font + ' 0 R >> /XObject << ' + dict(xobj) + ' >> /Shading << ' + dict(shading) + ' >> /ExtGState << ' + dict(states) + ' >> >> >>'));
            },
            bytes() {
                objs[catalog - 1] = enc.encode('<< /Type /Catalog /Pages ' + pagesId + ' 0 R >>');
                objs[pagesId - 1] = enc.encode('<< /Type /Pages /Count ' + pages.length + ' /Kids [' + pages.map(p => p + ' 0 R').join(' ') + '] >>');
                const parts = [enc.encode('%PDF-1.4\n%\u00e2\u00e3\u00cf\u00d3\n')], offs = [];
                let off = parts[0].length;
                objs.forEach((o, i) => { const p = concat([enc.encode((i + 1) + ' 0 obj\n'), o, enc.encode('\nendobj\n')]); offs.push(off); off += p.length; parts.push(p); });
                parts.push(enc.encode('xref\n0 ' + (objs.length + 1) + '\n0000000000 65535 f \n' + offs.map(o => String(o).padStart(10, '0') + ' 00000 n \n').join('')
                    + 'trailer\n<< /Size ' + (objs.length + 1) + ' /Root ' + catalog + ' 0 R >>\nstartxref\n' + off + '\n%%EOF\n'));
                return concat(parts);
            }
        };
    }

    /**
     * Eine Zeichnung (GLRender.scene) an Stelle (x,y) mit Breite width (Punkt) auf eine PDF-Seite setzen.
     * jpegOf(item) → { bytes, w, h } für Bilder (auf den Hintergrund gerechnet)
     */
    function pdfScene(api, sc, x, y, width, jpegOf) {
        const s = width / sc.w, R = g.GLRender;
        const move = d => d.map(k => [k[0], ...k.slice(1).map((v, i) => v * s + (i % 2 ? y : x))]);
        for (const it of sc.items) {
            if (it.type === 'path') {
                let grad = null;
                if (it.grad) { const p = R.gradientLine(it.grad, s); grad = { type: it.grad.type, c1: it.grad.c1, c2: it.grad.c2, p: [p[0] + x, p[1] + y, p[2] + x, p[3] + y, p[4] + x, p[5] + y, p[6]] }; }
                api.path(move(it.d), { fill: it.fill, rule: it.rule, alpha: it.alpha, grad });
            } else if (it.type === 'image') {
                const j = jpegOf && jpegOf(it);
                if (!j) continue;
                const bx = x + it.x * s, by = y + it.y * s, bw = it.w * s, bh = it.h * s, k = it.cover ? Math.max(bw / j.w, bh / j.h) : Math.min(bw / j.w, bh / j.h);
                api.image(j.bytes, j.w, j.h, bx + (bw - j.w * k) / 2, by + (bh - j.h * k) / 2, j.w * k, j.h * k, it.cover ? [bx, by, bw, bh] : null);
            } else api.text(it.text, x + it.x * s, y + it.y * s, Math.min(it.size * s, (sc.w * s * 0.92) / Math.max(1, textWidth(it.text, 1))), it.fill);
        }
    }

    const CRC = new Uint32Array(256).map((_, n) => { let c = n; for (let i = 0; i < 8; i++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
    const crc32 = d => { let c = 0xffffffff; for (let i = 0; i < d.length; i++) c = CRC[(c ^ d[i]) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
    /** Dateinamen: keine Pfade, keine Steuerzeichen, eindeutig */
    function safeName(name, used) {
        let base = String(name || '').replace(/[\u0000-\u001f\u007f<>:"/\\|?*]+/g, '-').replace(/^[. -]+|[. ]+$/g, '').slice(0, 80) || 'qr';
        if (!used) return base;
        let n = base, i = 2;
        while (used.has(n.toLowerCase())) n = base + '-' + (i++);
        used.add(n.toLowerCase());
        return n;
    }
    /** files = [{name, data: Uint8Array}] → Uint8Array */
    function zip(files, when) {
        const d = when || new Date();
        const time = (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1), date = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
        const le = (...pairs) => { const a = []; for (const [v, n] of pairs) for (let i = 0; i < n; i++) a.push((v >>> (8 * i)) & 255); return new Uint8Array(a); };
        const parts = [], central = [];
        let off = 0;
        for (const file of files) {
            const name = enc.encode(file.name), crc = crc32(file.data), size = file.data.length;
            const head = concat([le([0x04034b50, 4], [20, 2], [0x800, 2], [0, 2], [time, 2], [date, 2], [crc, 4], [size, 4], [size, 4], [name.length, 2], [0, 2]), name]);
            central.push(concat([le([0x02014b50, 4], [20, 2], [20, 2], [0x800, 2], [0, 2], [time, 2], [date, 2], [crc, 4], [size, 4], [size, 4], [name.length, 2], [0, 2], [0, 2], [0, 2], [0, 2], [0, 4], [off, 4]), name]));
            parts.push(head, file.data);
            off += head.length + size;
        }
        const cd = concat(central);
        return concat([...parts, cd, le([0x06054b50, 4], [0, 2], [0, 2], [files.length, 2], [files.length, 2], [cd.length, 4], [off, 4], [0, 2])]);
    }

    /** Etikettenbogen A4: cols × rows je Seite, mit Schnittmarken. cells = [{scene, label}] → PDF-Bytes */
    function sheet(cells, cols, rows, jpegOf) {
        const pdf = Pdf(), W = 595.28, H = 841.89, m = 36, cw = (W - 2 * m) / cols, ch = (H - 2 * m) / rows;
        for (let start = 0; start < cells.length; start += cols * rows) {
            pdf.page(W, H, api => {
                for (let i = 0; i <= cols; i++) { const x = m + i * cw; api.line(x, m - 18, x, m - 6); api.line(x, H - m + 6, x, H - m + 18); }
                for (let i = 0; i <= rows; i++) { const y = m + i * ch; api.line(m - 18, y, m - 6, y); api.line(W - m + 6, y, W - m + 18, y); }
                cells.slice(start, start + cols * rows).forEach((cell, i) => {
                    const x = m + (i % cols) * cw, y = m + Math.floor(i / cols) * ch, lab = cell.label ? 12 : 0, sc = cell.scene;
                    const width = Math.min(cw - 14, (ch - 14 - lab) * sc.w / sc.h), height = width * sc.h / sc.w;
                    pdfScene(api, sc, x + (cw - width) / 2, y + (ch - height - lab) / 2, width, jpegOf);
                    if (cell.label) api.text(cell.label.slice(0, 48), x + cw / 2, y + (ch - height - lab) / 2 + height + 7, 8, '#000000');
                });
            });
        }
        return pdf.bytes();
    }

    g.GLExport = { Pdf, pdfScene, zip, sheet, crc32, safeName, pdfString };
})(typeof window !== 'undefined' ? window : globalThis);
