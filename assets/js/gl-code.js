/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks – Scanner: gelesene Codes einordnen (Artikelnummer mit Prüfziffer, WLAN, Kontakt). Reine Funktionen (Browser und Node).
 * Formate nach den öffentlichen Beschreibungen (GS1-Prüfziffer, ISBN/ISSN, „WIFI:“, MECARD, vCard/RFC 6350); eigene Umsetzung. */
(function (g) {
    'use strict';
    /** GS1-Prüfziffer (EAN-8/13, UPC-A, GTIN-14): Gewichte 3/1 von rechts */
    function gtinCheck(body) {
        let sum = 0;
        for (let i = body.length - 1, w = 3; i >= 0; i--, w = 4 - w) sum += w * +body[i];
        return String((10 - sum % 10) % 10);
    }
    const gtinOk = n => /^\d{8,14}$/.test(n) && gtinCheck(n.slice(0, -1)) === n.slice(-1);
    /** UPC-E (8 Stellen mit System- und Prüfziffer) → UPC-A (12) */
    function upceToUpca(e) {
        if (!/^[01]\d{7}$/.test(e)) return null;
        const s = e[0], d = e.slice(1, 7), c = e[7], last = d[5];
        let m;
        if (last <= '2') m = d.slice(0, 2) + last + '0000' + d.slice(2, 5);
        else if (last === '3') m = d.slice(0, 3) + '00000' + d.slice(3, 5);
        else if (last === '4') m = d.slice(0, 4) + '00000' + d[4];
        else m = d.slice(0, 5) + '0000' + last;
        return s + m + c;
    }
    function isbn10To13(t) {
        if (!/^\d{9}[\dX]$/.test(t)) return null;
        let sum = 0;
        for (let i = 0; i < 10; i++) sum += (10 - i) * (t[i] === 'X' ? 10 : +t[i]);
        const body = '978' + t.slice(0, 9);
        return { valid: sum % 11 === 0, number: body + gtinCheck(body) };
    }
    function issnFrom(ean) {
        const d = ean.slice(3, 10);
        let sum = 0;
        for (let i = 0; i < 7; i++) sum += (8 - i) * +d[i];
        const c = (11 - sum % 11) % 11;
        return d.slice(0, 4) + '-' + d.slice(4) + (c === 10 ? 'X' : String(c));
    }
    function article13(n) {
        const valid = gtinOk(n);
        if (/^9790/.test(n)) return { type: 'ISMN (Noten)', number: n, valid, lookup: null };
        if (/^97[89]/.test(n)) return { type: 'ISBN (Buch)', number: n, valid, lookup: valid ? 'isbn' : null };
        if (/^977/.test(n)) return { type: 'ISSN (Zeitschrift)', number: n, valid, lookup: null, issn: issnFrom(n) };
        // EAN-13 mit führender 0 ist dieselbe Nummer wie der UPC-A auf der Packung
        if (n[0] === '0') return { type: 'UPC-A', number: n, valid, lookup: valid ? 'product' : null, upca: n.slice(1) };
        return { type: 'EAN-13', number: n, valid, lookup: valid ? 'product' : null };
    }
    /**
     * Artikelnummer erkennen. format = QR, EAN13, EAN8, UPCA, UPCE, ITF … ('' = von Hand oder Handscanner).
     * → null (keine Artikelnummer) oder { type, number, valid, lookup: 'isbn'|'product'|null, issn?, upca? }
     */
    function classify(format, text) {
        const raw = String(text).trim();
        if (format === '') {
            const isbn = /^(?:ISBN(?:-1[03])?:?\s*)?([\d][\d -]{6,16}[\dXx])$/i.exec(raw);
            if (!isbn) return null;
            const n = isbn[1].replace(/[ -]/g, '').toUpperCase();
            if (n.length === 10) { const c = isbn10To13(n); return c ? { type: 'ISBN (Buch)', number: c.number, valid: c.valid, lookup: c.valid ? 'isbn' : null } : null; }
            if (!/^\d+$/.test(n)) return null;
            if (n.length === 13) return article13(n);
            if (n.length === 12) return article13('0' + n);
            if (n.length === 8) {
                const a = upceToUpca(n);
                // EAN-8 mit führender 0 sind nur hausinterne Nummern – dort zählt UPC-E, sonst EAN-8 vor UPC-E
                if (a && gtinOk(a) && (n[0] === '0' || !gtinOk(n))) return classify('UPCE', n);
                return { type: 'EAN-8', number: n, valid: gtinOk(n), lookup: gtinOk(n) ? 'product' : null };
            }
            if (n.length === 14) return classify('ITF', n);
            return null;
        }
        if (!/^\d+$/.test(raw)) return null;
        if (format === 'EAN13' && raw.length === 13) return article13(raw);
        if (format === 'UPCA' && (raw.length === 12 || raw.length === 13)) return article13(raw.padStart(13, '0'));
        if (format === 'EAN8' && raw.length === 8) return { type: 'EAN-8', number: raw, valid: gtinOk(raw), lookup: gtinOk(raw) ? 'product' : null };
        if (format === 'UPCE') {
            let a = null;
            if (raw.length === 8) a = upceToUpca(raw);
            else if (raw.length === 12) a = raw;
            else if (raw.length === 13) a = raw.slice(1);
            if (!a) return null;
            const valid = gtinOk(a);
            return { type: 'UPC-E', number: '0' + a, valid, lookup: valid ? 'product' : null, upca: a };
        }
        if (format === 'ITF' && raw.length === 14) {
            const valid = gtinOk(raw);
            // führende 0: dieselbe Nummer wie auf der Einzelpackung; sonst Umverpackung
            return { type: 'GTIN-14 (Verpackung)', number: raw, valid, lookup: valid && raw[0] === '0' ? 'product' : null, gtin13: raw[0] === '0' ? raw.slice(1) : null };
        }
        return null;
    }
    /** „a;b“ mit \-Maskierung teilen */
    function fields(s) {
        const out = [];
        let cur = '';
        for (let i = 0; i < s.length; i++) {
            if (s[i] === '\\' && i + 1 < s.length) cur += s[++i];
            else if (s[i] === ';') { out.push(cur); cur = ''; }
            else cur += s[i];
        }
        out.push(cur);
        return out.map(f => { const p = f.indexOf(':'); return p < 0 ? null : [f.slice(0, p).toUpperCase(), f.slice(p + 1)]; }).filter(Boolean);
    }
    function vcard(text) {
        const c = { name: '', org: '', title: '', tel: [], email: [], url: [], address: [], note: '' };
        const clean = v => v.replace(/\\n/gi, ' ').replace(/\\([,;\\])/g, '$1').trim();
        const parts = v => v.split(/(?<!\\);/).map(clean).filter(Boolean);
        let n = '';
        for (const line of text.replace(/\r\n[ \t]|\n[ \t]/g, '').split(/\r?\n/)) {
            const m = /^(?:[A-Za-z0-9-]+\.)?([A-Za-z]+)(?:;[^:]*)?:(.*)$/.exec(line);
            if (!m) continue;
            const k = m[1].toUpperCase(), v = m[2];
            if (k === 'FN') c.name = clean(v);
            else if (k === 'N') { const p = v.split(/(?<!\\);/).map(clean); n = [p[3], p[1], p[2], p[0], p[4]].filter(Boolean).join(' '); }
            else if (k === 'ORG') c.org = parts(v).join(', ');
            else if (k === 'TITLE') c.title = clean(v);
            else if (k === 'TEL') c.tel.push(clean(v.replace(/^tel:/i, '')));
            else if (k === 'EMAIL') c.email.push(clean(v));
            else if (k === 'URL') c.url.push(clean(v));
            else if (k === 'ADR') c.address.push(parts(v).join(', '));
            else if (k === 'NOTE') c.note = clean(v);
        }
        if (!c.name) c.name = n;
        return c;
    }
    /** → { kind: 'wifi'|'contact'|'secret'|'other', … } */
    function payload(text) {
        const t = String(text);
        // Einrichtungs-Codes mit Geheimnis (Einmal-Passwörter u. Ä.): anzeigen, aber nie merken
        if (/^otpauth(-migration)?:/i.test(t)) return { kind: 'secret' };
        if (/^WIFI:/i.test(t)) {
            const f = Object.fromEntries(fields(t.slice(5)));
            if (f.S !== undefined) return { kind: 'wifi', ssid: f.S, password: f.P || '', security: f.T && f.T.toLowerCase() !== 'nopass' ? f.T : '', hidden: String(f.H).toLowerCase() === 'true' };
        }
        if (/^BEGIN:VCARD/i.test(t)) return { kind: 'contact', ...vcard(t) };
        if (/^MECARD:/i.test(t)) {
            const c = { name: '', org: '', title: '', tel: [], email: [], url: [], address: [], note: '' };
            for (const [k, v] of fields(t.slice(7))) {
                if (k === 'N') c.name = v.split(',').reverse().join(' ').trim();
                else if (k === 'TEL') c.tel.push(v); else if (k === 'EMAIL') c.email.push(v); else if (k === 'URL') c.url.push(v);
                else if (k === 'ADR') c.address.push(v); else if (k === 'ORG') c.org = v; else if (k === 'NOTE') c.note = v;
            }
            return { kind: 'contact', ...c };
        }
        return { kind: 'other' };
    }
    g.GLCode = { gtinCheck, gtinOk, upceToUpca, isbn10To13, issnFrom, classify, payload };
})(typeof window !== 'undefined' ? window : globalThis);
