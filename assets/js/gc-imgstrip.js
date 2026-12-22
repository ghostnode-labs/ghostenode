/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E6-3 – Metadaten aus Bildern entfernen, BEVOR sie verschlüsselt werden. Positivliste je Format wie stripImage in
 * VRC Nexus apps/vrc-nexus/backend/albums.js (eigener Code GhostNode); zusätzlich Unterblöcke animierter WebP (ANMF) und Grenzen
 * gegen präparierte Dateien. Unbekannter Aufbau → Abbruch, nie „trotzdem hochladen“. Art nur an den ersten Bytes.
 * Formate: PNG (ISO/IEC 15948), JPEG (ITU-T T.81), WebP-Container (RFC 9649).
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(node ? require('./gc-e2ecore.js') : root.GcE2ECore);
    if (node) module.exports = api;
    else root.GcImgStrip = api;
}(typeof self !== 'undefined' ? self : this, function (C) {
    'use strict';

    const MAX_INPUT = 25 * 1048576;   // wie al_upload in der App
    const MAX_BLOCKS = 100000;        // Blöcke/Segmente je Datei (ein 25-MB-Bild braucht einige Tausend)
    const PNG_SIG = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];
    const PNG_KEEP = new Set(['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'sBIT', 'pHYs', 'bKGD', 'acTL', 'fcTL', 'fdAT']);
    const JPEG_KEEP = new Set([0xc0, 0xc1, 0xc2, 0xc3, 0xc5, 0xc6, 0xc7, 0xc9, 0xca, 0xcb, 0xcd, 0xce, 0xcf, 0xc4, 0xcc, 0xdb, 0xdc, 0xdd, 0xda]);

    const fail = what => { throw new C.GcError('Bild ist beschädigt (' + what + ').', 'image'); };
    const latin = (b, at, n) => String.fromCharCode.apply(null, b.subarray(at, at + n));
    const be32 = (b, p) => ((b[p] << 24) | (b[p + 1] << 16) | (b[p + 2] << 8) | b[p + 3]) >>> 0;
    const le32 = (b, p) => ((b[p + 3] << 24) | (b[p + 2] << 16) | (b[p + 1] << 8) | b[p]) >>> 0;
    function counter() { let n = 0; return what => { if (++n > MAX_BLOCKS) fail(what); }; }

    function stripPng(b) {
        const out = [b.subarray(0, 8)], tick = counter();
        let p = 8, end = false, data = false;
        while (p + 12 <= b.length) {
            tick('PNG');
            const len = be32(b, p), type = latin(b, p + 4, 4);
            if (len > b.length || p + 12 + len > b.length) fail('PNG');
            if (p === 8 && (type !== 'IHDR' || len !== 13)) fail('PNG');
            if (PNG_KEEP.has(type)) out.push(b.subarray(p, p + 12 + len));
            p += 12 + len;
            if (type === 'IDAT') data = true;
            if (type === 'IEND') { end = true; break; }   // alles danach fällt weg
        }
        if (!end) fail('PNG ohne Ende');
        if (!data) fail('PNG ohne Bilddaten');
        return C.join(out);
    }

    function stripJpeg(b) {
        const out = [b.subarray(0, 2)], tick = counter();
        let p = 2, scan = false;
        while (p + 2 <= b.length) {
            if (b[p] !== 0xff) fail('JPEG');
            const m = b[p + 1];
            if (m === 0xff) { p++; continue; }   // Füllbytes
            tick('JPEG');
            if (m === 0xd9) {
                if (!scan) fail('JPEG ohne Bilddaten');
                out.push(b.subarray(p, p + 2));
                return C.join(out);
            }
            if (m >= 0xd0 && m <= 0xd7) { out.push(b.subarray(p, p + 2)); p += 2; continue; }
            if (p + 4 > b.length) break;
            const len = (b[p + 2] << 8) | b[p + 3];
            if (len < 2 || p + 2 + len > b.length) fail('JPEG');
            const seg = b.subarray(p, p + 2 + len), body = seg.subarray(4);
            if (JPEG_KEEP.has(m)) out.push(seg);
            else if (m === 0xe0 && body.length >= 14 && latin(body, 0, 5) === 'JFIF\0' && body[12] === 0 && body[13] === 0) {
                out.push(new Uint8Array([0xff, 0xe0, 0x00, 0x10]), body.subarray(0, 14));   // nur der JFIF-Kopf, ohne Vorschaubild
            }
            p += 2 + len;
            if (m === 0xda) {   // Scan-Daten bis zum nächsten echten Marker
                scan = true;
                let q = p;
                while (q + 1 < b.length && !(b[q] === 0xff && b[q + 1] !== 0x00 && !(b[q + 1] >= 0xd0 && b[q + 1] <= 0xd7) && b[q + 1] !== 0xff)) q++;
                if (q + 1 >= b.length) break;
                out.push(b.subarray(p, q));
                p = q;
            }
        }
        return fail('JPEG ohne Ende');
    }

    /** WebP-Block mit Nullbyte als Auffüllung */
    function chunk(type, data) {
        const out = new Uint8Array(8 + data.length + (data.length & 1));
        for (let i = 0; i < 4; i++) out[i] = type.charCodeAt(i);
        new DataView(out.buffer).setUint32(4, data.length, true);
        out.set(data, 8);
        return out;
    }
    /** Blöcke zwischen from und end; der Inhalt muss ganz hineinpassen */
    function chunks(b, from, end, tick) {
        const list = [];
        let p = from;
        while (p + 8 <= end) {
            tick('WebP');
            const type = latin(b, p, 4), len = le32(b, p + 4);
            if (len > end - p - 8) fail('WebP');
            list.push({ type, data: b.subarray(p + 8, p + 8 + len) });
            p += 8 + len + (len & 1);
        }
        return list;
    }
    /** ein Einzelbild der Animation: 16 Byte Kopf, dahinter nur ALPH/VP8 /VP8L */
    function frame(data, tick) {
        if (data.length < 16) fail('WebP');
        const inner = chunks(data, 16, data.length, tick).filter(c => c.type === 'ALPH' || c.type === 'VP8 ' || c.type === 'VP8L');
        if (!inner.some(c => c.type !== 'ALPH')) fail('WebP ohne Bildblock');
        return C.join([data.subarray(0, 16)].concat(inner.map(c => chunk(c.type, c.data))));
    }
    function stripWebp(b) {
        const size = le32(b, 4);
        if (size < 4 || size > b.length - 8) fail('WebP');
        const out = [], tick = counter();
        let image = false;
        for (const c of chunks(b, 12, 8 + size, tick)) {   // hinter der RIFF-Länge Angehängtes fällt weg
            if (c.type === 'VP8 ' || c.type === 'VP8L') { image = true; out.push(chunk(c.type, c.data)); }
            else if (c.type === 'ANMF') { image = true; out.push(chunk(c.type, frame(c.data, tick))); }
            else if (c.type === 'ALPH' || c.type === 'ANIM') out.push(chunk(c.type, c.data));
            else if (c.type === 'VP8X') {
                const x = chunk(c.type, c.data);
                if (c.data.length) x[8] &= ~0x2c;   // ICC (0x20), EXIF (0x08), XMP (0x04)
                out.push(x);
            }
        }
        if (!image) fail('WebP');
        const body = C.join(out), head = new Uint8Array(12);
        head.set(C.utf8('RIFF'), 0);
        new DataView(head.buffer).setUint32(4, 4 + body.length, true);
        head.set(C.utf8('WEBP'), 8);
        return C.concat(head, body);
    }

    /** → { bytes, mime } – bytes ist immer eine neue Kopie */
    function stripImage(input) {
        const b = input instanceof Uint8Array ? input : input instanceof ArrayBuffer ? new Uint8Array(input) : null;
        if (!b) throw new C.GcError('Kein Bild gewählt.', 'image');
        if (b.length > MAX_INPUT) throw new C.GcError('Bild zu groß.', 'image');
        if (b.length >= 8 && PNG_SIG.every((x, i) => b[i] === x)) return { bytes: stripPng(b), mime: 'image/png' };
        if (b.length >= 4 && b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff) return { bytes: stripJpeg(b), mime: 'image/jpeg' };
        if (b.length >= 16 && latin(b, 0, 4) === 'RIFF' && latin(b, 8, 4) === 'WEBP') return { bytes: stripWebp(b), mime: 'image/webp' };
        throw new C.GcError('Nur PNG, JPEG oder WebP.', 'image');
    }

    // ---------------------------------------------------------------- Drehung (wie renderer/js/nexus-imgorient.js der App)
    /* Kameras speichern die Drehung oft nur als EXIF-Angabe (TIFF-Tag 0x0112), die stripImage entfernt – also vorher das Bild selbst drehen,
     * genau einmal: die Angabe wird in einer Kopie vor dem Dekodieren auf „keine“ gesetzt (Browser wenden sie je nach Format selbst an). */
    const NONE = { o: 1 };
    function tiff(b, at, end) {
        if (latin(b, at, 6) === 'Exif\0\0') at += 6;
        if (at + 8 > end) return NONE;
        const le = latin(b, at, 2) === 'II';
        const u16 = p => le ? b[p] | (b[p + 1] << 8) : (b[p] << 8) | b[p + 1];
        const u32 = p => le ? u16(p) + u16(p + 2) * 65536 : u16(p) * 65536 + u16(p + 2);
        const dir = at + u32(at + 4);
        if (dir + 2 > end) return NONE;
        for (let i = 0, p = dir + 2; i < u16(dir) && p + 12 <= end; i++, p += 12) if (u16(p) === 0x0112) {
            const v = u16(p + 8);
            return v > 1 && v <= 8 ? { o: v, set() { b[p + 8] = le ? 1 : 0; b[p + 9] = le ? 0 : 1; } } : NONE;
        }
        return NONE;
    }
    /** Format und Drehung aus den Bytes */
    function exif(b) {
        const hit = (type, at, end) => Object.assign({ type }, tiff(b, at, Math.min(b.length, end)));
        if (b[0] === 0xff && b[1] === 0xd8) {
            for (let p = 2; p + 4 <= b.length && b[p] === 0xff;) {
                if (b[p + 1] === 0xff) { p++; continue; }
                const len = (b[p + 2] << 8) | b[p + 3];
                if (b[p + 1] === 0xda || len < 2) break;
                if (b[p + 1] === 0xe1 && latin(b, p + 4, 6) === 'Exif\0\0') return hit('image/jpeg', p + 4, p + 2 + len);
                p += 2 + len;
            }
        } else if (b[0] === 0x89 && b[1] === 0x50) {
            for (let p = 8; p + 12 <= b.length;) {
                const len = be32(b, p);
                if (latin(b, p + 4, 4) === 'eXIf') return hit('image/png', p + 8, p + 8 + len);
                p += 12 + len;
            }
        } else if (b.length >= 12 && latin(b, 0, 4) === 'RIFF' && latin(b, 8, 4) === 'WEBP') {
            for (let p = 12; p + 8 <= b.length;) {
                const len = le32(b, p + 4);
                if (latin(b, p, 4) === 'EXIF') return hit('image/webp', p + 8, p + 8 + len);
                p += 8 + len + (len & 1);
            }
        }
        return NONE;
    }
    /** EXIF-Drehung 1–8 (1 = keine) */
    const orientation = b => exif(b).o;
    /** Abbildung der gespeicherten Bildpunkte (w × h) auf das aufrechte Bild */
    const matrix = (o, w, h) => ({ 2: [-1, 0, 0, 1, w, 0], 3: [-1, 0, 0, -1, w, h], 4: [1, 0, 0, -1, 0, h], 5: [0, 1, 1, 0, 0, 0], 6: [0, 1, -1, 0, h, 0], 7: [0, -1, -1, 0, h, w], 8: [0, -1, 1, 0, 0, w] }[o]);
    /** gedrehtes Bild neu gezeichnet; ohne Drehung die Eingabe selbst. Lässt es sich nicht drehen → Abbruch. env nur für Tests */
    async function upright(input, env) {
        const src = input instanceof Uint8Array ? input : input instanceof ArrayBuffer ? new Uint8Array(input) : null;
        if (!src || src.length > MAX_INPUT || orientation(src) === 1) return input;   // alles Weitere prüft stripImage
        const b = src.slice(), f = exif(b), g = env || globalThis;
        f.set();
        try {
            const bmp = await g.createImageBitmap(new g.Blob([b], { type: f.type }));
            try {
                const w = bmp.width, h = bmp.height, c = g.document.createElement('canvas'), x = c.getContext('2d');
                c.width = f.o > 4 ? h : w; c.height = f.o > 4 ? w : h;
                x.setTransform.apply(x, matrix(f.o, w, h));
                x.drawImage(bmp, 0, 0);
                const out = await new Promise(r => c.toBlob(r, f.type, 0.92));
                return new Uint8Array(await out.arrayBuffer());
            } finally { if (bmp.close) bmp.close(); }
        } catch (e) { throw new C.GcError('Das Bild ließ sich nicht richtig herum drehen – nichts hochgeladen.', 'image'); }
    }

    return { stripImage, upright, orientation, MAX_INPUT, MAX_BLOCKS };
}));
