// SPDX-License-Identifier: AGPL-3.0-only
// Testbild: GIF mit logischem Bildschirm sw×sh und einem Teilbild w×h (alles Farbe 0) – zum Prüfen riesiger Teilbilder
module.exports = function (sw, sh, w, h) {
    const min = 2, clear = 4, end = 5; const bytes = []; let acc = 0, bits = 0;
    const put = (c, n) => { acc |= c << bits; bits += n; while (bits >= 8) { bytes.push(acc & 255); acc >>>= 8; bits -= 8; } };
    let left = w * h, size = 3, next = 6;
    put(clear, size);
    // Laeufe 1,2,3,... : Code fuer Lauf k = (k==1?0: 6+k-2)
    let k = 1, lastDef = 0;
    const reset = () => { put(clear, size); size = 3; next = 6; k = 1; lastDef = 0; };
    while (left > 0) {
        const run = Math.min(k, left), code = run === 1 ? 0 : 6 + run - 2;
        put(code, size); left -= run;
        if (lastDef) { next++; if (next === (1 << size) && size < 12) size++; }
        lastDef = 1; k++;
        if (next >= 4094) reset();
    }
    put(end, size); if (bits) bytes.push(acc & 255);
    const out = [...Buffer.from('GIF89a'), sw & 255, sw >> 8, sh & 255, sh >> 8, 0x80, 0, 0, 200, 0, 0, 0, 0, 200, 0x2c, 0, 0, 0, 0, w & 255, w >> 8, h & 255, h >> 8, 0, min];
    const parts = [Buffer.from(out)];
    for (let i = 0; i < bytes.length; i += 255) { const s = bytes.slice(i, i + 255); parts.push(Buffer.from([s.length, ...s])); }
    parts.push(Buffer.from([0, 0x3b]));
    return Buffer.concat(parts);
};
