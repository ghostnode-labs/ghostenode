/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B9 – Bilder und Sprachnachrichten des verschlüsselten Privat-Chats: Verschlüsseln, Prüfen, Verkleinern. Ohne Oberfläche,
 * ohne Netz. Format wie VRC Nexus apps/vrc-nexus/backend/chat.js (sendImage/image) und backend/chatvoice.js (eigener Code GhostNode):
 *   Bild:   AES-256-GCM (Schlüssel 32, Nonce 12, keine Zusatzdaten), Chiffretext ‖ Prüfsiegel 16; Angaben { b, k, n, m, s }, ≤ 4 MB.
 *   Sprache: wie Bild, zusätzlich AAD „NexusVoice-v1“ und h = SHA-256 des Chiffretexts; Angaben { v, b, k, n, h, m, d, s, w }, ≤ 3 MB,
 *            nur WebM/Ogg, höchstens 2 Minuten.
 * Der Server sieht nur Chiffretext – nie Dateinamen, Art oder Inhalt. Vorher laden: gc-e2ecore.js, gc-imgstrip.js.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(root, require('./gc-e2ecore.js'), require('./gc-imgstrip.js')) : factory(root, root.GcE2ECore, root.GcImgStrip);
    if (node) module.exports = api; else root.GChatMedia = api;
}(typeof self !== 'undefined' ? self : this, function (root, C, Strip) {
    'use strict';

    const IMG_MAX = 4 * 1048576, VOICE_MAX = 3 * 1048576, VOICE_MS = 120000, WAVE_N = 64;
    const INPUT_MAX = 25 * 1048576, SIDE_MAX = 8192, PIXEL_MAX = 40e6, TARGET_SIDE = 2048, FRAMES_MAX = 1000, AREA_MAX = 300e6;
    const AAD_VOICE = 'NexusVoice-v1';
    const IMG_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], VOICE_MIMES = ['audio/webm', 'audio/ogg'];
    const BLOB_ID = /^[0-9a-f]{32}$/, HEX64 = /^[0-9a-f]{64}$/;
    const TEXT = {
        image: 'Dieses Bild lässt sich nicht öffnen oder ist beschädigt.',
        type: 'Nur Bilder als PNG, JPEG, GIF oder WebP.',
        big: 'Das Bild ist zu groß.',
        huge: 'Dieses Bild ist für den Browser zu groß – sieh es dir in der App an.',
        voice: 'Diese Sprachnachricht lässt sich nicht öffnen oder wurde verändert.',
        nope: 'Dieses Audioformat kann der Chat nicht senden (nötig: WebM oder Ogg).',
        long: 'Höchstens 2 Minuten.',
        big2: 'Die Aufnahme ist zu groß.',
    };
    const fail = code => { const e = new C.GcError(TEXT[code], code); e.retry = false; return e; };
    const str = v => (typeof v === 'string' ? v : '');
    const int = v => (Number.isSafeInteger(v) && v > 0 ? v : 0);
    const latin = (b, at, n) => (b.length >= at + n ? String.fromCharCode.apply(null, b.subarray(at, at + n)) : '');
    const toBytes = v => (v instanceof Uint8Array ? v : v instanceof ArrayBuffer ? new Uint8Array(v) : null);
    const key32 = s => { const b = C.unb64(s, 32); return b && b.length === 32 ? b : null; };
    const iv12 = s => { const b = C.unb64(s, 12); return b && b.length === 12 ? b : null; };

    /** Art an den ersten Bytes – SVG, HTML und alles andere sind '' */
    function sniffImage(b) {
        if (b.length >= 8 && b[0] === 0x89 && latin(b, 1, 3) === 'PNG') return 'image/png';
        if (b.length >= 3 && b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff) return 'image/jpeg';
        if (latin(b, 0, 6) === 'GIF87a' || latin(b, 0, 6) === 'GIF89a') return 'image/gif';
        if (latin(b, 0, 4) === 'RIFF' && latin(b, 8, 4) === 'WEBP') return 'image/webp';
        return '';
    }
    const sniffVoice = b => (b.length > 4 && b[0] === 0x1a && b[1] === 0x45 && b[2] === 0xdf && b[3] === 0xa3 ? 'audio/webm' : latin(b, 0, 4) === 'OggS' ? 'audio/ogg' : '');

    /** Breite und Höhe aus dem Dateikopf (vor dem Dekodieren: eine winzige Datei darf keine riesige Bildfläche verlangen); null = unbekannt */
    function imageSize(b) {
        const mime = sniffImage(b), be16 = p => (b[p] << 8) | b[p + 1], be32 = p => be16(p) * 65536 + be16(p + 2), le16 = p => b[p] | (b[p + 1] << 8), le24 = p => le16(p) | (b[p + 2] << 16);
        if (mime === 'image/png') return latin(b, 12, 4) === 'IHDR' && b.length >= 24 ? { w: be32(16), h: be32(20) } : null;
        if (mime === 'image/gif') return b.length >= 10 ? { w: le16(6), h: le16(8) } : null;
        if (mime === 'image/webp') {
            const kind = latin(b, 12, 4);
            if (kind === 'VP8X' && b.length >= 30) return { w: le24(24) + 1, h: le24(27) + 1 };
            if (kind === 'VP8 ' && b.length >= 30) return { w: le16(26) & 0x3fff, h: le16(28) & 0x3fff };
            if (kind === 'VP8L' && b.length >= 25) { const n = le16(21) + le16(23) * 65536; return { w: (n & 0x3fff) + 1, h: ((n >>> 14) & 0x3fff) + 1 }; }
            return null;
        }
        if (mime === 'image/jpeg') {
            for (let p = 2; p + 9 <= b.length;) {
                if (b[p] !== 0xff) return null;
                const m = b[p + 1];
                if (m === 0xff) { p++; continue; }
                if (m === 0x01 || (m >= 0xd0 && m <= 0xd8)) { p += 2; continue; }
                if (m >= 0xc0 && m <= 0xcf && m !== 0xc4 && m !== 0xc8 && m !== 0xcc) return { w: be16(p + 7), h: be16(p + 5) };
                const len = be16(p + 2);
                if (len < 2) return null;
                p += 2 + len;
            }
        }
        return null;
    }
    const sizeOk = d => !!d && d.w > 0 && d.h > 0 && d.w <= SIDE_MAX && d.h <= SIDE_MAX && d.w * d.h <= PIXEL_MAX;

    /**
     * ALLE Teilbilder ansehen, nicht nur den Dateikopf (ein kleines GIF kann ein riesiges Teilbild tragen): größte Fläche, Anzahl und Summe.
     * → { w, h, frames, area } oder null (Aufbau unbekannt oder beschädigt). Formate: GIF89a, PNG/APNG, WebP (RFC 9649), JPEG (ITU-T T.81)
     */
    function scanImage(b) {
        const mime = sniffImage(b), head = imageSize(b);
        const le16 = p => b[p] | (b[p + 1] << 8), le24 = p => le16(p) | (b[p + 2] << 16), be16 = p => (b[p] << 8) | b[p + 1], be32 = p => be16(p) * 65536 + be16(p + 2);
        const out = { w: 0, h: 0, frames: 0, area: 0 };
        const grow = (w, h) => { out.w = Math.max(out.w, w); out.h = Math.max(out.h, h); };
        const frame = (w, h) => { out.frames++; out.area += w * h; };
        if (!head) return null;
        if (mime === 'image/gif') {
            grow(head.w, head.h);
            let p = 13 + (b[10] & 0x80 ? 3 << ((b[10] & 7) + 1) : 0);
            const skip = () => { while (p < b.length) { const n = b[p++]; if (!n) return true; p += n; } return false; };
            while (p < b.length) {
                const kind = b[p++];
                if (kind === 0x3b) break;
                if (kind === 0x21) { p++; if (!skip()) return null; } else if (kind === 0x2c) {
                    if (p + 9 > b.length) return null;
                    const x = le16(p), y = le16(p + 2), w = le16(p + 4), h = le16(p + 6), flags = b[p + 8];
                    grow(x + w, y + h);
                    frame(w, h);
                    p += 9 + (flags & 0x80 ? 3 << ((flags & 7) + 1) : 0) + 1;
                    if (!skip()) return null;
                } else return null;
                if (out.frames > FRAMES_MAX) break;
            }
            return out.frames ? out : null;
        }
        if (mime === 'image/png') {
            let anim = 0;
            for (let p = 8; p + 12 <= b.length;) {
                const len = be32(p), type = latin(b, p + 4, 4);
                if (len > b.length - p - 12) return null;
                if (type === 'IHDR') { if (p !== 8 || len !== 13) return null; grow(be32(p + 8), be32(p + 12)); frame(be32(p + 8), be32(p + 12)); }
                else if (type === 'acTL') { if (len !== 8 || be32(p + 8) > FRAMES_MAX) return null; }
                else if (type === 'fcTL') {
                    if (len !== 26) return null;
                    const w = be32(p + 12), h = be32(p + 16), x = be32(p + 20), y = be32(p + 24);
                    if (x + w > out.w || y + h > out.h) return null;
                    frame(w, h);
                    if (++anim > FRAMES_MAX) return null;
                } else if (type === 'IEND') return out;
                p += 12 + len;
            }
            return null;
        }
        if (mime === 'image/webp') {
            let ok = true, seen = 0;
            const walk = (from, end, depth) => {
                for (let p = from; ok && p + 8 <= end;) {
                    const type = latin(b, p, 4), len = le16(p + 4) + le16(p + 6) * 65536;
                    if (len > end - p - 8) { ok = false; return; }
                    if (type === 'VP8X') { if (depth || seen++ || len < 10) ok = false; else grow(le24(p + 12) + 1, le24(p + 15) + 1); }
                    else if (type === 'VP8 ' && len >= 10) { const w = le16(p + 14) & 0x3fff, h = le16(p + 16) & 0x3fff; grow(w, h); if (!depth) frame(w, h); }
                    else if (type === 'VP8L' && len >= 5) { const n = le16(p + 9) + le16(p + 11) * 65536, w = (n & 0x3fff) + 1, h = ((n >>> 14) & 0x3fff) + 1; grow(w, h); if (!depth) frame(w, h); }
                    else if (type === 'ANMF') {
                        if (depth || len < 16) { ok = false; return; }
                        const w = le24(p + 14) + 1, h = le24(p + 17) + 1;
                        grow(le24(p + 8) * 2 + w, le24(p + 11) * 2 + h);
                        frame(w, h);
                        walk(p + 24, p + 8 + len, 1);
                    }
                    if (out.frames > FRAMES_MAX) ok = false;
                    p += 8 + len + (len & 1);
                }
            };
            // das Bild endet, wo die RIFF-Länge es sagt (Angehängtes dahinter liest kein Decoder); fehlt etwas davon, ist es beschädigt
            const end = 8 + le16(4) + le16(6) * 65536;
            if (end < 12 || end > b.length) return null;
            grow(head.w, head.h);
            walk(12, end, 0);
            return ok ? out : null;
        }
        // JPEG: alle Abschnitte bis zum Ende; mehr als ein Bildrahmen wird nicht angenommen
        for (let p = 2; p + 2 <= b.length;) {
            if (b[p] !== 0xff) return null;
            const m = b[p + 1];
            if (m === 0xff) { p++; continue; }
            if (m === 0xd9) break;
            if (m === 0x01 || (m >= 0xd0 && m <= 0xd8)) { p += 2; continue; }
            if (p + 4 > b.length) return null;
            const len = be16(p + 2);
            if (len < 2 || p + 2 + len > b.length) return null;
            if (m >= 0xc0 && m <= 0xcf && m !== 0xc4 && m !== 0xc8 && m !== 0xcc) {
                if (len < 7 || out.frames) return null;
                grow(be16(p + 7), be16(p + 5));
                frame(be16(p + 7), be16(p + 5));
            }
            if (m === 0xdc) return null;   // nachträglich geänderte Höhe (DNL)
            p += 2 + len;
            if (m === 0xda) while (p + 1 < b.length && !(b[p] === 0xff && b[p + 1] !== 0x00 && b[p + 1] !== 0xff && !(b[p + 1] >= 0xd0 && b[p + 1] <= 0xd7))) p++;
        }
        return out.frames ? out : null;
    }
    /** '' = passt, sonst 'huge' (zu viel Fläche oder zu viele Teilbilder) bzw. 'image' (beschädigt) */
    function imageProblem(b) {
        const d = scanImage(b);
        if (!d) { const h = imageSize(b); return h && !sizeOk(h) ? 'huge' : 'image'; }
        return sizeOk(d) && d.frames <= FRAMES_MAX && d.area <= AREA_MAX ? '' : 'huge';
    }

    async function crypt(mode, key, iv, aad, data) {
        const s = root.crypto.subtle, k = await s.importKey('raw', key, 'AES-GCM', false, [mode]);
        const p = { name: 'AES-GCM', iv, tagLength: 128 };
        if (aad) p.additionalData = C.utf8(aad);
        return new Uint8Array(await s[mode](p, k, data));
    }
    async function lock(plain, aad) {
        const key = C.random(32), iv = C.random(12);
        return { ct: await crypt('encrypt', key, iv, aad, plain), k: C.b64(key), n: C.b64(iv) };
    }

    /** fertiges Rasterbild verschlüsseln → { ct, meta } (ohne Blob-Nummer) */
    async function sealImage(input) {
        const b = toBytes(input), m = b ? sniffImage(b) : '';
        if (!m) throw fail('type');
        if (b.length > IMG_MAX) throw fail('big');
        if (imageProblem(b)) throw fail(imageProblem(b));
        const x = await lock(b, '');
        return { ct: x.ct, meta: { k: x.k, n: x.n, m, s: b.length } };
    }
    /** Chiffretext zu den Angaben aus der Nachricht → { bytes, mime }. Prüft Länge, Prüfsiegel, angegebene Größe und Art, Bildmaße */
    async function openImage(ct, meta) {
        const data = toBytes(ct), key = meta && key32(str(meta.k)), iv = meta && iv12(str(meta.n));
        if (!data || !key || !iv || data.length < 17 || data.length > IMG_MAX + 16) throw fail('image');
        if (int(meta.s) && data.length !== meta.s + 16) throw fail('image');
        let plain;
        try { plain = await crypt('decrypt', key, iv, '', data); } catch (e) { throw fail('image'); }
        const mime = sniffImage(plain);
        if (!mime || mime !== meta.m) throw fail('image');
        const problem = imageProblem(plain);
        if (problem) throw fail(problem);
        return { bytes: plain, mime };
    }

    /** Aufnahme verschlüsseln → { ct, meta } (ohne Blob-Nummer); w = Wellenform (waveOf) */
    async function sealVoice(input, dur, wave) {
        const b = toBytes(input), m = b ? sniffVoice(b) : '';
        if (!m) throw fail('nope');
        if (b.length > VOICE_MAX || b.length < 64) throw fail('big2');
        const d = int(Math.round(dur));
        if (!d || d > VOICE_MS + 1500) throw fail('long');
        const x = await lock(b, AAD_VOICE);
        return { ct: x.ct, meta: { v: 1, k: x.k, n: x.n, h: await C.sha256hex(x.ct), m, d: Math.min(VOICE_MS, d), s: b.length, w: /^[A-Za-z0-9+/=]{0,88}$/.test(str(wave)) ? str(wave) : '' } };
    }
    async function openVoice(ct, meta) {
        const data = toBytes(ct), key = meta && key32(str(meta.k)), iv = meta && iv12(str(meta.n));
        if (!data || !meta || meta.v !== 1 || !key || !iv || data.length < 17 || data.length > VOICE_MAX + 16 || !HEX64.test(str(meta.h))) throw fail('voice');
        if (int(meta.s) && data.length !== meta.s + 16) throw fail('voice');
        if ((await C.sha256hex(data)) !== meta.h) throw fail('voice');   // getauschte oder verkürzte Datei fällt auf, bevor entschlüsselt wird
        let plain;
        try { plain = await crypt('decrypt', key, iv, AAD_VOICE, data); } catch (e) { throw fail('voice'); }
        const mime = sniffVoice(plain);
        if (!mime || mime !== meta.m) throw fail('voice');
        return { bytes: plain, mime };
    }

    /** Wellenform wie die App: 64 Spitzenwerte (0…255) als Base64. samples = erste Spur der Aufnahme (Float32Array) */
    function waveOf(samples) {
        const n = WAVE_N, step = Math.max(1, Math.floor(samples.length / n)), out = [];
        for (let i = 0; i < n; i++) {
            let p = 0;
            for (let j = i * step; j < Math.min(samples.length, (i + 1) * step); j += 8) p = Math.max(p, Math.abs(samples[j]));
            out.push(Math.min(255, Math.round(Math.sqrt(p) * 255)));
        }
        return C.b64(new Uint8Array(out));
    }

    // ---------------------------------------------------------------- Verkleinern und neu kodieren (nur im Browser)
    const canvasBlob = (canvas, type, q) => new Promise(resolve => canvas.toBlob(resolve, type, q));
    /**
     * Gewähltes Bild dekodieren, verkleinern und NEU kodieren: Aufnahmeort, Kameradaten und Dateiname gehen dabei verloren (Drehung wird vorher
     * angewendet, ein bewegtes GIF wird zum Standbild). Danach noch einmal durch die Positivliste (gc-imgstrip.js). → { bytes, mime, w, h, animated }
     */
    async function prepareImage(file) {
        if (!file || !file.size) throw fail('image');
        if (file.size > INPUT_MAX) throw fail('big');
        const head = new Uint8Array(await file.arrayBuffer()), mime = sniffImage(head);
        if (!mime) throw fail('type');
        // hier entsteht nur ein Standbild: es zählt die größte Fläche, nicht die Zahl der Teilbilder
        const dims = scanImage(head) || imageSize(head);
        if (dims && !sizeOk(dims)) throw fail('big');
        let bmp;
        try { bmp = await root.createImageBitmap(new root.Blob([head], { type: mime }), { imageOrientation: 'from-image' }); }
        catch (e) {
            // ältere Browser kennen die Angabe nicht: erst selbst aufrecht drehen (gc-imgstrip.js), dann ohne sie dekodieren
            try { bmp = await root.createImageBitmap(new root.Blob([await Strip.upright(head, root)], { type: mime })); } catch (e2) { throw fail('image'); }
        }
        try {
            if (!sizeOk({ w: bmp.width, h: bmp.height })) throw fail('big');
            const canvas = root.document.createElement('canvas'), ctx = canvas.getContext('2d');
            if (!ctx) throw fail('image');
            let alpha = null;
            for (const [side, q] of [[TARGET_SIDE, 0.86], [TARGET_SIDE, 0.72], [1600, 0.75], [1200, 0.7], [900, 0.65], [640, 0.6]]) {
                const f = Math.min(1, side / Math.max(bmp.width, bmp.height)), w = Math.max(1, Math.round(bmp.width * f)), h = Math.max(1, Math.round(bmp.height * f));
                canvas.width = w; canvas.height = h;
                ctx.clearRect(0, 0, w, h);
                ctx.drawImage(bmp, 0, 0, w, h);
                if (alpha === null) {
                    alpha = false;
                    if (mime !== 'image/jpeg') { const px = ctx.getImageData(0, 0, w, h).data; for (let i = 3; i < px.length; i += 4) if (px[i] < 255) { alpha = true; break; } }
                }
                if (!alpha) { ctx.globalCompositeOperation = 'destination-over'; ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, w, h); ctx.globalCompositeOperation = 'source-over'; }
                const blob = await canvasBlob(canvas, alpha ? 'image/png' : 'image/jpeg', q);
                if (!blob) continue;
                const out = Strip.stripImage(new Uint8Array(await blob.arrayBuffer()));
                if (out.bytes.length <= IMG_MAX) return { bytes: out.bytes, mime: out.mime, w, h, animated: mime === 'image/gif' };
            }
            throw fail('big');
        } finally { if (bmp.close) bmp.close(); }
    }

    return {
        IMG_MAX, VOICE_MAX, VOICE_MS, IMG_MIMES, VOICE_MIMES, BLOB_ID, TEXT: Object.freeze(Object.assign({}, TEXT)),
        sniffImage, sniffVoice, imageSize, scanImage, imageProblem, sealImage, openImage, sealVoice, openVoice, waveOf, prepareImage,
    };
}));
