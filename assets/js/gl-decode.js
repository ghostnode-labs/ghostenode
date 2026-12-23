/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks QR – Prüf-Leser: liest ein selbst erzeugtes Bild (gerade, ganz im Bild) wieder zurück und sagt, wie viel der Fehlerkorrektur
 * dafür gebraucht wurde. Grundlage der Lesbarkeits-Ampel; kein Ersatz für eine Kamera-App. Eigene Umsetzung nach ISO/IEC 18004
 * (Suchmuster 1:1:3:1:1, Formatangabe, Masken, Reed-Solomon mit Berlekamp-Massey, Chien-Suche und Forney). Auch unter Node (Tests). */
(function (g) {
    'use strict';
    // ---- GF(256), Polynom 0x11d ----
    const EXP = new Uint8Array(512), LOG = new Uint8Array(256);
    for (let i = 0, x = 1; i < 255; i++) { EXP[i] = x; LOG[x] = i; x <<= 1; if (x & 0x100) x ^= 0x11d; }
    for (let i = 255; i < 512; i++) EXP[i] = EXP[i - 255];
    const mul = (a, b) => (a && b ? EXP[LOG[a] + LOG[b]] : 0);
    const div = (a, b) => (a ? EXP[LOG[a] + 255 - LOG[b]] : 0);
    const pow = i => EXP[((i % 255) + 255) % 255];

    /** Block (Daten + Prüfwörter) berichtigen → Zahl der berichtigten Wörter, -1 = nicht möglich */
    function rsCorrect(block, ecc) {
        const n = block.length, syn = [];
        let bad = false;
        for (let i = 0; i < ecc; i++) { let v = 0; for (const b of block) v = mul(v, pow(i)) ^ b; syn.push(v); if (v) bad = true; }
        if (!bad) return 0;
        let loc = [1], prev = [1], L = 0, m = 1, b = 1;
        for (let k = 0; k < ecc; k++) {
            let d = syn[k];
            for (let i = 1; i <= L; i++) d ^= mul(loc[i] || 0, syn[k - i]);
            if (!d) { m++; continue; }
            const t = loc.slice(), f = div(d, b);
            for (let i = 0; i < prev.length; i++) loc[i + m] = (loc[i + m] || 0) ^ mul(f, prev[i]);
            if (2 * L <= k) { L = k + 1 - L; prev = t; b = d; m = 1; } else m++;
        }
        if (2 * L > ecc) return -1;
        const pos = [];
        for (let p = 0; p < n; p++) { const xi = pow(-(n - 1 - p)); let v = 0, xp = 1; for (let i = 0; i <= L; i++) { v ^= mul(loc[i] || 0, xp); xp = mul(xp, xi); } if (!v) pos.push(p); }
        if (pos.length !== L) return -1;
        const omega = [];
        for (let i = 0; i < ecc; i++) { let v = 0; for (let j = 0; j <= Math.min(i, L); j++) v ^= mul(loc[j] || 0, syn[i - j]); omega.push(v); }
        for (const p of pos) {
            const X = pow(n - 1 - p), Xi = pow(-(n - 1 - p));
            let o = 0, xp = 1; for (let i = 0; i < ecc; i++) { o ^= mul(omega[i], xp); xp = mul(xp, Xi); }
            let dl = 0; for (let i = 1; i <= L; i += 2) { let t = 1; for (let k = 0; k < i - 1; k++) t = mul(t, Xi); dl ^= mul(loc[i] || 0, t); }
            if (!dl) return -1;
            block[p] ^= mul(X, div(o, dl));
        }
        for (let i = 0; i < ecc; i++) { let v = 0; for (const x of block) v = mul(v, pow(i)) ^ x; if (v) return -1; }
        return pos.length;
    }

    // ---- Bild → schwarz/weiß ----
    function binarize(img) {
        const { width: w, height: h, data } = img, lum = new Float32Array(w * h), hist = new Array(256).fill(0);
        for (let i = 0, p = 0; i < w * h; i++, p += 4) {
            const a = data[p + 3] / 255;
            const l = Math.round((0.2126 * data[p] + 0.7152 * data[p + 1] + 0.0722 * data[p + 2]) * a + 255 * (1 - a));
            lum[i] = l; hist[l]++;
        }
        let sum = 0; for (let i = 0; i < 256; i++) sum += i * hist[i];
        let wb = 0, sb = 0, best = -1, lo = 127, hi = 127;
        for (let t = 0; t < 256; t++) {
            wb += hist[t]; if (!wb) continue; const wf = w * h - wb; if (!wf) break; sb += t * hist[t];
            const d = sb / wb - (sum - sb) / wf, v = wb * wf * d * d;
            if (v > best * 1.0000001) { best = v; lo = hi = t; } else if (v >= best * 0.9999999) hi = t;
        }
        const thr = (lo + hi) / 2 + 0.5, bits = new Uint8Array(w * h);
        for (let i = 0; i < w * h; i++) bits[i] = lum[i] < thr ? 1 : 0;
        return { w, h, bits };
    }
    const ratioOk = r => {
        const unit = (r[0] + r[1] + r[2] + r[3] + r[4]) / 7;
        return unit >= 1 && Math.abs(r[0] - unit) <= unit * 0.6 && Math.abs(r[1] - unit) <= unit * 0.6 && Math.abs(r[2] - 3 * unit) <= unit * 1.1 && Math.abs(r[3] - unit) <= unit * 0.6 && Math.abs(r[4] - unit) <= unit * 0.6;
    };
    /** Läufe entlang einer Linie durch (x,y) prüfen → Mitte und Modulgröße */
    function cross(bin, x, y, dx, dy) {
        const at = k => { const X = x + dx * k, Y = y + dy * k; return X >= 0 && Y >= 0 && X < bin.w && Y < bin.h ? bin.bits[Y * bin.w + X] : -1; };
        if (at(0) !== 1) return null;
        const r = [0, 0, 0, 0, 0];
        let k = 0; while (at(k) === 1) { r[2]++; k--; }
        const startCore = k + 1;
        while (at(k) === 0) { r[1]++; k--; } while (at(k) === 1) { r[0]++; k--; }
        let j = 1; while (at(j) === 1) { r[2]++; j++; }
        const endCore = j - 1;
        while (at(j) === 0) { r[3]++; j++; } while (at(j) === 1) { r[4]++; j++; }
        if (!ratioOk(r)) return null;
        return { center: (startCore + endCore) / 2, unit: (r[0] + r[1] + r[2] + r[3] + r[4]) / 7 };
    }
    function finders(bin) {
        const found = [];
        for (let y = 0; y < bin.h; y++) {
            const runs = [];
            for (let x = 0; x < bin.w;) { const v = bin.bits[y * bin.w + x]; let e = x; while (e < bin.w && bin.bits[y * bin.w + e] === v) e++; runs.push([v, x, e - x]); x = e; }
            for (let i = 0; i + 4 < runs.length; i++) {
                if (runs[i][0] !== 1 || !ratioOk([runs[i][2], runs[i + 1][2], runs[i + 2][2], runs[i + 3][2], runs[i + 4][2]])) continue;
                const cx = Math.round(runs[i + 2][1] + (runs[i + 2][2] - 1) / 2);
                const v = cross(bin, cx, y, 0, 1); if (!v) continue;
                const cy = Math.round(y + v.center);
                const hz = cross(bin, cx, cy, 1, 0); if (!hz) continue;
                const px = cx + hz.center, py = y + v.center, unit = (v.unit + hz.unit) / 2;
                if (Math.abs(v.unit - hz.unit) > unit * 0.4) continue;
                const near = found.find(f => Math.abs(f.x - px) < unit * 3 && Math.abs(f.y - py) < unit * 3);
                if (near) { near.x = (near.x * near.n + px) / (near.n + 1); near.y = (near.y * near.n + py) / (near.n + 1); near.unit = (near.unit * near.n + unit) / (near.n + 1); near.n++; }
                else found.push({ x: px, y: py, unit, n: 1 });
            }
        }
        return found.sort((a, b) => b.n - a.n).slice(0, 6);
    }

    function functionMap(n, v) {
        const F = Array.from({ length: n }, () => new Uint8Array(n));
        const box = (x, y, w, h) => { for (let j = y; j < y + h; j++) for (let i = x; i < x + w; i++) if (i >= 0 && j >= 0 && i < n && j < n) F[j][i] = 1; };
        box(0, 0, 9, 9); box(n - 8, 0, 8, 9); box(0, n - 8, 9, 8); box(6, 0, 1, n); box(0, 6, n, 1);
        if (v >= 2) {
            const k = Math.floor(v / 7) + 2, step = v === 32 ? 26 : Math.ceil((v * 4 + 4) / (k * 2 - 2)) * 2, pos = [6];
            for (let i = 0, p = v * 4 + 10; i < k - 1; i++, p -= step) pos.splice(1, 0, p);
            pos.forEach((ay, i) => pos.forEach((ax, j) => { if (!((i === 0 && j === 0) || (i === 0 && j === k - 1) || (i === k - 1 && j === 0))) box(ax - 2, ay - 2, 5, 5); }));
        }
        if (v >= 7) { box(n - 11, 0, 3, 6); box(0, n - 11, 6, 3); }
        return F;
    }
    const MASKS = [(x, y) => (x + y) % 2 === 0, (x, y) => y % 2 === 0, x => x % 3 === 0, (x, y) => (x + y) % 3 === 0,
        (x, y) => (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0, (x, y) => x * y % 2 + x * y % 3 === 0,
        (x, y) => (x * y % 2 + x * y % 3) % 2 === 0, (x, y) => ((x + y) % 2 + x * y % 3) % 2 === 0];
    const LEVEL = ['M', 'L', 'H', 'Q'];

    /** M[y][x] (0/1) → { text, ecc, version, used } oder null; tables = { ECC, BLOCKS } aus qr.js */
    function readMatrix(M, tables) {
        const n = M.length, v = (n - 17) / 4;
        if (!Number.isInteger(v) || v < 1 || v > 40) return null;
        const bitsA = [];
        for (let i = 0; i <= 5; i++) bitsA.push(M[i][8]);
        bitsA.push(M[7][8], M[8][8], M[8][7]);
        for (let i = 9; i < 15; i++) bitsA.push(M[8][14 - i]);
        const read = bitsA.reduce((s, b, i) => s | (b << i), 0);
        let best = -1, dist = 16;
        for (let d = 0; d < 32; d++) {
            let rem = d; for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
            let x = (((d << 10) | rem) ^ 0x5412) ^ read, c = 0; while (x) { c += x & 1; x >>>= 1; }
            if (c < dist) { dist = c; best = d; }
        }
        if (dist > 3) return null;
        const lvl = LEVEL[best >> 3], mask = MASKS[best & 7], F = functionMap(n, v), raw = [];
        let acc = 0, cnt = 0;
        for (let right = n - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (let vert = 0; vert < n; vert++) for (let j = 0; j < 2; j++) {
                const x = right - j, up = ((right + 1) & 2) === 0, y = up ? n - 1 - vert : vert;
                if (F[y][x]) continue;
                acc = (acc << 1) | (M[y][x] ^ (mask(x, y) ? 1 : 0));
                if (++cnt === 8) { raw.push(acc); acc = 0; cnt = 0; }
            }
        }
        const nb = tables.BLOCKS[lvl][v], ecc = tables.ECC[lvl][v], nShort = nb - raw.length % nb, shortLen = Math.floor(raw.length / nb), dataShort = shortLen - ecc;
        const blocks = Array.from({ length: nb }, () => []);
        let k = 0;
        for (let i = 0; i < dataShort + 1; i++) for (let b = 0; b < nb; b++) if (i < dataShort || b >= nShort) blocks[b].push(raw[k++]);
        for (let i = 0; i < ecc; i++) for (let b = 0; b < nb; b++) blocks[b].push(raw[k++]);
        const data = [];
        let worst = 0;
        for (const b of blocks) {
            const fixed = rsCorrect(b, ecc);
            if (fixed < 0) return null;
            worst = Math.max(worst, fixed / Math.floor(ecc / 2));
            data.push(...b.slice(0, b.length - ecc));
        }
        let p = 0;
        const take = len => { let r = 0; for (let i = 0; i < len; i++, p++) r = (r << 1) | ((data[p >> 3] >> (7 - (p & 7))) & 1); return r; };
        const out = [];
        while (p + 4 <= data.length * 8) {
            const mode = take(4);
            if (mode === 0) break;
            if (mode !== 4) return null;
            const len = take(v < 10 ? 8 : 16);
            if (p + len * 8 > data.length * 8) return null;
            for (let i = 0; i < len; i++) out.push(take(8));
        }
        return { text: new TextDecoder().decode(new Uint8Array(out)), ecc: lvl, version: v, used: worst };
    }

    /** ImageData-artiges {width,height,data} → Ergebnis oder null */
    function decode(img, tables) {
        tables = tables || (g.QR && g.QR.tables);
        const bin = binarize(img), f = finders(bin);
        if (f.length < 3) return null;
        for (let a = 0; a < f.length; a++) for (let b = 0; b < f.length; b++) for (let c = 0; c < f.length; c++) {
            if (a === b || a === c || b === c) continue;
            const tl = f[a], tr = f[b], bl = f[c];
            const ux = tr.x - tl.x, uy = tr.y - tl.y, vx = bl.x - tl.x, vy = bl.y - tl.y, lu = Math.hypot(ux, uy), lv = Math.hypot(vx, vy);
            if (ux * vy - uy * vx <= 0 || Math.abs(ux * vx + uy * vy) > 0.05 * lu * lv || Math.abs(lu - lv) > 0.05 * lu) continue;
            const unit = (tl.unit + tr.unit + bl.unit) / 3, est = Math.round((lu / unit + 7 - 17) / 4);
            for (const v of [est, est - 1, est + 1, est - 2, est + 2]) {
                if (v < 1 || v > 40) continue;
                const n = v * 4 + 17, d = n - 7, M = [];
                const off = unit > 2.5 ? Math.max(1, Math.floor(lu / d * 0.14)) : 0;
                for (let y = 0; y < n; y++) {
                    const row = new Uint8Array(n);
                    for (let x = 0; x < n; x++) {
                        const i = (x - 3) / d, j = (y - 3) / d;
                        const px = tl.x + ux * i + vx * j, py = tl.y + uy * i + vy * j;
                        let dark = 0, total = 0;
                        for (let oy = -off; oy <= off; oy++) for (let ox = -off; ox <= off; ox++) {
                            const X = Math.floor(px + ox + 0.5), Y = Math.floor(py + oy + 0.5);
                            if (X >= 0 && Y >= 0 && X < bin.w && Y < bin.h) { total++; dark += bin.bits[Y * bin.w + X]; }
                        }
                        row[x] = dark * 2 > total ? 1 : 0;
                    }
                    M.push(row);
                }
                const r = readMatrix(M, tables);
                if (r) return r;
            }
        }
        return null;
    }
    g.GLDecode = { decode, readMatrix, rsCorrect };
})(typeof window !== 'undefined' ? window : globalThis);
