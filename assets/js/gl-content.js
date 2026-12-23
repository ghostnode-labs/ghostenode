/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks QR – Inhaltstypen: Felder, Eingabeprüfung und Maskierung. Eigene Umsetzung nach den öffentlichen Formaten
 * (ZXing-Konvention „WIFI:“, vCard 3.0 RFC 2426, iCalendar RFC 5545, mailto RFC 6068, geo RFC 5870, EPC069-12 „GiroCode“, BIP-21).
 * Läuft nur im Browser; nichts wird gesendet. Funktionen auch für Node-Tests (globalThis.GLContent). */
(function (g) {
    'use strict';
    const enc = new TextEncoder();
    const bytes = s => enc.encode(s).length;
    const fail = m => { throw new Error(m); };
    const req = (v, name) => { v = String(v == null ? '' : v).trim(); if (v === '') fail(name + ' fehlt.'); return v; };
    const clean = v => String(v == null ? '' : v).replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '').trim();
    const oneLine = v => clean(v).replace(/[\r\n\t]+/g, ' ');

    const webUrl = v => {
        v = oneLine(v);
        if (v === '') fail('Adresse fehlt.');
        if (/\s/.test(v)) fail('Die Adresse darf keine Leerzeichen enthalten.');
        if (!/^[a-z][a-z0-9+.-]*:/i.test(v)) v = 'https://' + v;
        if (!/^https?:\/\/[^/?#]+/i.test(v)) fail('Nur Adressen mit http:// oder https://.');
        return v;
    };
    const wifiEsc = s => String(s).replace(/([\\;,:"])/g, '\\$1');
    const vEsc = s => clean(s).replace(/\\/g, '\\\\').replace(/\r\n?|\n/g, '\\n').replace(/([;,])/g, '\\$1');
    const mail = v => { v = oneLine(v); if (!/^[^\s@,;<>"?&]+@[^\s@,;<>"?&]+\.[^\s@,;<>"?&]+$/.test(v)) fail('Keine gültige E-Mail-Adresse.'); return v; };
    const phone = v => { const s = oneLine(v).replace(/[\s()./-]/g, ''); if (!/^\+?\d{3,20}$/.test(s)) fail('Keine gültige Telefonnummer.'); return s; };

    /** IBAN: Länge je Land (nur SEPA-Länder) und Prüfsumme ISO 13616 (mod 97) */
    const IBAN_LEN = { AD: 24, AT: 20, BE: 16, BG: 22, CH: 21, CY: 28, CZ: 24, DE: 22, DK: 18, EE: 20, ES: 24, FI: 18, FR: 27, GB: 22, GI: 23, GR: 27, HR: 21, HU: 28, IE: 22, IS: 26, IT: 27, LI: 21, LT: 20, LU: 20, LV: 21, MC: 27, MT: 31, NL: 18, NO: 15, PL: 28, PT: 25, RO: 24, SE: 24, SI: 19, SK: 24, SM: 27, VA: 22 };
    function iban(v) {
        const s = oneLine(v).replace(/\s+/g, '').toUpperCase();
        if (!/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(s)) fail('Die IBAN hat nicht die richtige Form.');
        const len = IBAN_LEN[s.slice(0, 2)];
        if (!len) fail('Die IBAN ist aus keinem SEPA-Land.');
        if (s.length !== len) fail('Die IBAN muss ' + len + ' Zeichen lang sein.');
        let rest = 0;
        for (const c of s.slice(4) + s.slice(0, 4)) for (const d of String(parseInt(c, 36))) rest = (rest * 10 + +d) % 97;
        if (rest !== 1) fail('Die Prüfziffer der IBAN stimmt nicht.');
        return s;
    }
    /** Bech32/Bech32m-Prüfsumme (BIP-173/350) */
    function bech32ok(a) {
        const low = a.toLowerCase();
        if (a !== low && a !== a.toUpperCase()) return false;
        const set = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l', pos = low.lastIndexOf('1');
        if (pos < 1 || pos + 7 > low.length || low.length > 90) return false;
        const vals = [];
        for (const c of low.slice(0, pos)) vals.push(c.charCodeAt(0) >> 5);
        vals.push(0);
        for (const c of low.slice(0, pos)) vals.push(c.charCodeAt(0) & 31);
        for (const c of low.slice(pos + 1)) { const i = set.indexOf(c); if (i < 0) return false; vals.push(i); }
        const gen = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
        let chk = 1;
        for (const v of vals) { const top = chk >>> 25; chk = ((chk & 0x1ffffff) << 5) ^ v; for (let i = 0; i < 5; i++) if ((top >>> i) & 1) chk ^= gen[i]; }
        return chk === 1 || chk === 0x2bc830a3;
    }
    const amount = (v, decimals) => {
        v = oneLine(v).replace(/\s/g, '').replace(',', '.');
        if (v === '') return '';
        if (!new RegExp('^\\d{1,12}(\\.\\d{1,' + decimals + '})?$').test(v) || +v <= 0) fail('Ungültiger Betrag.');
        return v;
    };
    const pad2 = n => String(n).padStart(2, '0');
    /** Ortszeit in einer Zeitzone → UTC (iCalendar-Schreibweise …Z) */
    function toUtc(local, zone) {
        const m = /^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d)/.exec(local || '');
        if (!m) fail('Datum und Uhrzeit fehlen.');
        const want = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
        let f;
        try { f = new Intl.DateTimeFormat('en-US', { timeZone: zone || 'Europe/Berlin', hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }); }
        catch (e) { fail('Unbekannte Zeitzone.'); }
        const offset = t => { const p = {}; for (const x of f.formatToParts(new Date(t))) p[x.type] = x.value; return Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour % 24, +p.minute) - t; };
        let t = want - offset(want);
        t = want - offset(t);
        const d = new Date(t);
        return { ms: t, text: d.getUTCFullYear() + pad2(d.getUTCMonth() + 1) + pad2(d.getUTCDate()) + 'T' + pad2(d.getUTCHours()) + pad2(d.getUTCMinutes()) + '00Z' };
    }

    // Feld: [Name, Beschriftung, Art, Zusatz] – Art: text | url | area | select | check | datetime | password | number
    const SERVICES = {
        ghostprofile: ['GhostProfile', 'Benutzername', v => SITE() + '/u.php?u=' + encodeURIComponent(v)],
        event: ['GhostNode-Event', 'Nummer des Events', v => { if (!/^\d+$/.test(v)) fail('Bitte die Nummer des Events angeben.'); return SITE() + '/event.php?id=' + v; }],
        poster: ['VRChat-Poster', 'Kürzel des Posters', v => { if (!/^[a-z0-9_-]{1,64}$/i.test(v)) fail('Ungültiges Kürzel.'); return SITE() + '/p.php/' + v.toLowerCase() + '.png'; }],
        social: ['GhostSocials-Profil', 'Name ohne @', v => { if (!/^@?[a-z0-9_]{1,30}$/i.test(v)) fail('Ungültiger Name.'); return SITE().replace('://', '://social.') + '/@' + v.replace(/^@/, ''); }],
        discord: ['Discord-Einladung', 'Einladungscode oder Link', v => { const m = /^(?:https:\/\/(?:discord\.gg|discord\.com\/invite)\/)?([a-zA-Z0-9-]{2,32})\/?$/.exec(v); if (!m) fail('Kein Discord-Einladungslink.'); return 'https://discord.gg/' + m[1]; }],
        vrcgroup: ['VRChat-Gruppe', 'Gruppen-ID, Kurzcode oder Link', v => {
            let m = /(grp_[0-9a-f-]{36})/i.exec(v); if (m) return 'https://vrchat.com/home/group/' + m[1];
            m = /^(?:https:\/\/vrc\.group\/)?([A-Z0-9]{3,6}\.\d{4})$/i.exec(v); if (m) return 'https://vrc.group/' + m[1].toUpperCase();
            return fail('Keine VRChat-Gruppe erkannt.'); }],
        vrcworld: ['VRChat-Welt', 'Welt-ID oder Link', v => { const m = /(wrld_[0-9a-f-]{36})/i.exec(v); if (!m) fail('Keine VRChat-Welt erkannt.'); return 'https://vrchat.com/home/world/' + m[1]; }]
    };
    let siteBase = 'https://ghostnode-labs.dev';
    const SITE = () => siteBase;

    const TYPES = {
        link: { name: 'Link', fields: [['url', 'Adresse', 'url', { placeholder: 'https://…' }]], build: d => webUrl(d.url) },
        short: { name: 'Kurzlink', fields: [['url', 'Kurzlink', 'url', { placeholder: 'Kurzlink aus „Meine Links“' }], ['mark', 'Aushang-Kennung (freiwillig)', 'text', { placeholder: 'z. B. plakat1', max: 20 }]],
            build: d => { const u = webUrl(d.url), m = oneLine(d.mark); if (!m) return u; if (!/^[a-z0-9_-]{1,20}$/.test(m)) fail('Kennung: a–z, 0–9, - und _.'); return u + (u.includes('?') ? '&' : '?') + 'q=' + m; } },
        text: { name: 'Text', fields: [['text', 'Text', 'area', { max: 2000 }]], build: d => req(clean(d.text), 'Text') },
        wifi: { name: 'WLAN', sensitive: true, fields: [['ssid', 'Netzwerkname (SSID)', 'text', { max: 32 }], ['enc', 'Verschlüsselung', 'select', { options: [['WPA', 'WPA2 (auch gemischt)'], ['SAE', 'WPA3'], ['nopass', 'Offen (ohne Passwort)']] }], ['password', 'Passwort', 'password', { max: 63 }], ['hidden', 'Netzwerk ist versteckt', 'check']],
            build: d => {
                const ssid = req(d.ssid, 'Netzwerkname');
                if (bytes(ssid) > 32) fail('Der Netzwerkname ist zu lang (höchstens 32 Bytes).');
                const enc_ = d.enc || 'WPA', pw = String(d.password || '');
                if (enc_ !== 'nopass' && (pw.length < 8 || pw.length > 63)) fail('Das WLAN-Passwort hat 8 bis 63 Zeichen.');
                return 'WIFI:T:' + (enc_ === 'nopass' ? 'nopass' : enc_) + ';S:' + wifiEsc(ssid) + ';' + (enc_ === 'nopass' ? '' : 'P:' + wifiEsc(pw) + ';') + (d.hidden ? 'H:true;' : '') + ';';
            } },
        vcard: { name: 'Kontakt', sensitive: true, fields: [['first', 'Vorname'], ['last', 'Nachname'], ['org', 'Firma / Verein'], ['title', 'Funktion'], ['phone', 'Telefon'], ['email', 'E-Mail'], ['street', 'Straße'], ['zip', 'Postleitzahl'], ['city', 'Ort'], ['country', 'Land'], ['web', 'Webseite', 'url']],
            build: d => {
                const first = oneLine(d.first), last = oneLine(d.last), org = oneLine(d.org);
                if (!first && !last && !org) fail('Name oder Firma fehlt.');
                const l = ['BEGIN:VCARD', 'VERSION:3.0', 'N:' + vEsc(last) + ';' + vEsc(first) + ';;;', 'FN:' + vEsc((first + ' ' + last).trim() || org)];
                if (org) l.push('ORG:' + vEsc(org));
                if (oneLine(d.title)) l.push('TITLE:' + vEsc(oneLine(d.title)));
                if (oneLine(d.phone)) l.push('TEL;TYPE=CELL:' + phone(d.phone));
                if (oneLine(d.email)) l.push('EMAIL:' + mail(d.email));
                const adr = ['street', 'city', 'zip', 'country'].map(k => oneLine(d[k]));
                if (adr.some(Boolean)) l.push('ADR;TYPE=HOME:;;' + vEsc(adr[0]) + ';' + vEsc(adr[1]) + ';;' + vEsc(adr[2]) + ';' + vEsc(adr[3]));
                if (oneLine(d.web)) l.push('URL:' + webUrl(d.web));
                l.push('END:VCARD');
                return l.join('\r\n');
            } },
        event: { name: 'Termin', fields: [['title', 'Titel'], ['place', 'Ort'], ['start', 'Beginn', 'datetime'], ['end', 'Ende', 'datetime'], ['zone', 'Zeitzone', 'text', { value: 'Europe/Berlin' }], ['desc', 'Beschreibung', 'area', { max: 500 }]],
            build: d => {
                const title = req(oneLine(d.title), 'Titel'), zone = oneLine(d.zone) || 'Europe/Berlin';
                const a = toUtc(d.start, zone), b = d.end ? toUtc(d.end, zone) : null;
                if (b && b.ms <= a.ms) fail('Das Ende liegt vor dem Beginn.');
                const l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'BEGIN:VEVENT', 'SUMMARY:' + vEsc(title), 'DTSTART:' + a.text];
                if (b) l.push('DTEND:' + b.text);
                if (oneLine(d.place)) l.push('LOCATION:' + vEsc(oneLine(d.place)));
                if (clean(d.desc)) l.push('DESCRIPTION:' + vEsc(d.desc));
                l.push('END:VEVENT', 'END:VCALENDAR');
                return l.join('\r\n');
            } },
        email: { name: 'E-Mail', fields: [['to', 'An'], ['subject', 'Betreff'], ['body', 'Text', 'area', { max: 800 }]],
            build: d => {
                const p = [];
                if (oneLine(d.subject)) p.push('subject=' + encodeURIComponent(oneLine(d.subject)));
                if (clean(d.body)) p.push('body=' + encodeURIComponent(clean(d.body).replace(/\r?\n/g, '\r\n')));
                return 'mailto:' + mail(d.to) + (p.length ? '?' + p.join('&') : '');
            } },
        tel: { name: 'Telefon', fields: [['number', 'Telefonnummer']], build: d => 'tel:' + phone(d.number) },
        sms: { name: 'SMS', fields: [['number', 'Telefonnummer'], ['text', 'Nachricht', 'area', { max: 300 }]], build: d => 'SMSTO:' + phone(d.number) + ':' + clean(d.text) },
        geo: { name: 'Standort', fields: [['lat', 'Breitengrad', 'text', { placeholder: '52.52000' }], ['lon', 'Längengrad', 'text', { placeholder: '13.40500' }]],
            build: d => {
                const n = (v, max, name) => { v = oneLine(v).replace(',', '.'); if (!/^-?\d{1,3}(\.\d{1,8})?$/.test(v) || Math.abs(+v) > max) fail(name + ' ist ungültig.'); return v; };
                return 'geo:' + n(d.lat, 90, 'Der Breitengrad') + ',' + n(d.lon, 180, 'Der Längengrad');
            } },
        epc: { name: 'SEPA-Überweisung (GiroCode)', sensitive: true, ecc: 'M', fields: [['name', 'Empfänger', 'text', { max: 70 }], ['iban', 'IBAN', 'text', { max: 42 }], ['bic', 'BIC (freiwillig)', 'text', { max: 11 }], ['sum', 'Betrag in Euro (freiwillig)', 'text'], ['ref', 'Verwendungszweck', 'text', { max: 140 }]],
            build: d => {
                const name = req(oneLine(d.name), 'Empfänger'), bic = oneLine(d.bic).replace(/\s/g, '').toUpperCase(), ref = oneLine(d.ref);
                if (name.length > 70) fail('Der Name hat höchstens 70 Zeichen.');
                if (ref.length > 140) fail('Der Verwendungszweck hat höchstens 140 Zeichen.');
                if (bic && !/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/.test(bic)) fail('Die BIC ist ungültig.');
                const sum = amount(d.sum, 2);
                if (sum && +sum > 999999999.99) fail('Der Betrag ist zu groß.');
                const out = ['BCD', '002', '1', 'SCT', bic, name, iban(d.iban), sum ? 'EUR' + (+sum).toFixed(2) : '', '', '', ref].join('\n').replace(/\n+$/, '');
                if (bytes(out) > 331) fail('Die Angaben sind zu lang für einen GiroCode.');
                return out;
            } },
        crypto: { name: 'Krypto-Adresse', fields: [['coin', 'Währung', 'select', { options: [['bitcoin', 'Bitcoin'], ['ethereum', 'Ethereum']] }], ['address', 'Adresse', 'text', { max: 100 }], ['sum', 'Betrag (freiwillig, nur Bitcoin)', 'text'], ['label', 'Bezeichnung (freiwillig, nur Bitcoin)', 'text', { max: 60 }]],
            build: d => {
                const a = oneLine(d.address);
                if (d.coin === 'ethereum') { if (!/^0x[0-9a-fA-F]{40}$/.test(a)) fail('Keine gültige Ethereum-Adresse.'); return 'ethereum:' + a; }
                if (!(/^bc1/i.test(a) ? bech32ok(a) : /^[13][1-9A-HJ-NP-Za-km-z]{25,34}$/.test(a))) fail('Keine gültige Bitcoin-Adresse.');
                const p = [], sum = amount(d.sum, 8);
                if (sum) p.push('amount=' + sum);
                if (oneLine(d.label)) p.push('label=' + encodeURIComponent(oneLine(d.label)));
                return 'bitcoin:' + a + (p.length ? '?' + p.join('&') : '');
            } },
        service: { name: 'Eigene Dienste', fields: [['service', 'Dienst', 'select', { options: Object.entries(SERVICES).map(([k, v]) => [k, v[0]]) }], ['value', 'Name, Nummer oder Link', 'text', { max: 200 }]],
            build: d => { const s = SERVICES[d.service || 'ghostprofile']; if (!s) fail('Unbekannter Dienst.'); return s[2](req(oneLine(d.value), s[1])); } }
    };
    g.GLContent = {
        TYPES, SERVICES, iban, bech32ok, toUtc, wifiEsc, vEsc,
        setSite: s => { if (/^https?:\/\/[a-z0-9.:-]+$/i.test(s)) siteBase = s; },
        build: (type, data) => { const t = TYPES[type]; if (!t) fail('Unbekannter Inhalt.'); return t.build(data || {}); }
    };
})(typeof window !== 'undefined' ? window : globalThis);
