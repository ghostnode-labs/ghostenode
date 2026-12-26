// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔗 GhostLinks QR (assets/js/qr.js, gl-*.js) ohne Browser: Kapazitäten aller Versionen und Stufen gegen die Norm-Tabelle, Rücklesen mit dem
 * eigenen Prüf-Leser (samt Fehlerkorrektur), alle Inhaltstypen mit Umlauten/Sonderzeichen, IBAN/EPC, ZIP (mit python3 zipfile geprüft),
 * PDF (mit pdftotext geprüft, falls vorhanden), Vorlagen- und CSV-Eingaben, SVG ohne Einschleusung. Aufruf: node tools/tests/links_qr_test.js
 */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm'), os = require('os'), { execFileSync } = require('child_process');
const root = path.resolve(__dirname, '../..');
const box = { window: null, document: { querySelectorAll: () => [] }, TextEncoder, TextDecoder, Uint8Array, Uint32Array, Float32Array, Intl, Date, URL, Math };
box.window = box; vm.createContext(box);
for (const f of ['qr', 'gl-content', 'gl-render', 'gl-decode', 'gl-export', 'gl-tools', 'gl-code']) vm.runInContext(fs.readFileSync(path.join(root, 'assets/js', f + '.js'), 'utf8'), box, { filename: f + '.js' });
const { QR, GLContent: C, GLRender: R, GLDecode: D, GLExport: X, GLTools: T, GLCode: K } = box;
let ok = 0, bad = 0;
const t = (c, name) => { if (c) ok++; else { bad++; console.log('✖ ' + name); } };
const throws = (f) => { try { f(); return false; } catch (e) { return true; } };
const num = M => M.map(r => r.map(b => (b ? 1 : 0)));
const back = (s, ecc) => D.readMatrix(num(QR.encode(s, { ecc })), QR.tables);

// Byte-Kapazitäten nach ISO/IEC 18004 (L M Q H je Version)
const CAP = ('17 14 11 7,32 26 20 14,53 42 32 24,78 62 46 34,106 84 60 44,134 106 74 58,154 122 86 64,192 152 108 84,230 180 130 98,271 213 151 119,321 251 177 137,367 287 203 155,425 331 241 177,458 362 258 194,520 412 292 220,'
    + '586 450 322 250,644 504 364 280,718 560 394 310,792 624 442 338,858 666 482 382,929 711 509 403,1003 779 565 439,1091 857 611 461,1171 911 661 511,1273 997 715 535,1367 1059 751 593,1465 1125 805 625,1528 1190 868 658,'
    + '1628 1264 908 698,1732 1370 982 742,1840 1452 1030 790,1952 1538 1112 842,2068 1628 1168 898,2188 1722 1228 958,2303 1809 1283 983,2431 1911 1351 1051,2563 1989 1423 1093,2699 2099 1499 1139,2809 2213 1579 1219,2953 2331 1663 1273')
    .split(',').map(x => x.split(' ').map(Number));
let capOk = true, rtOk = true;
CAP.forEach((row, i) => ['L', 'M', 'Q', 'H'].forEach((l, j) => {
    if (QR.capacity(i + 1, l) !== row[j]) capOk = false;
    const s = 'a'.repeat(row[j]), r = back(s, l);
    if (!r || r.text !== s || r.version !== i + 1 || r.ecc !== l) rtOk = false;
}));
t(capOk, 'Kapazitäten aller 160 Version/Stufe-Paare');
t(rtOk, 'Rücklesen aller 160 Paare');
t(throws(() => QR.encode('a'.repeat(2332), { ecc: 'M' })), 'zu langer Text wird abgelehnt');
t(QR.encode('https://ghostnode-labs.dev').length === 25, 'alte Nutzung (Stufe M, ohne Optionen) unverändert');
const M = num(QR.encode('Fehlerkorrektur trägt das Logo', { ecc: 'H' }));
for (let y = 12; y < 18; y++) for (let x = 12; x < 18; x++) M[y][x] = 1;
const rr = D.readMatrix(M, QR.tables);
t(rr && rr.text === 'Fehlerkorrektur trägt das Logo' && rr.used > 0, 'Reed-Solomon berichtigt verdeckte Module');

// ---- Inhalte ----
C.setSite('https://site.example.org');
const round = (type, data, check, name) => { let p; try { p = C.build(type, data); } catch (e) { t(false, name + ': ' + e.message); return ''; } const r = back(p, 'M'); t(r && r.text === p && (!check || check(p)), name + ' → ' + JSON.stringify(p).slice(0, 80)); return p; };
round('link', { url: 'beispiel.de/ä?ü=1' }, p => p === 'https://beispiel.de/ä?ü=1', 'Link ohne Schema');
round('short', { url: 'https://gnlabs.de/abc', mark: 'plakat1' }, p => p.endsWith('?q=plakat1'), 'Kurzlink mit Kennung');
round('text', { text: 'Grüße 😀\n“Anführung” – ☕' }, null, 'Text');
round('wifi', { ssid: 'Café;"Netz",:\\', enc: 'WPA', password: 'pa;ss:wörd\\1', hidden: true }, p => p === 'WIFI:T:WPA;S:Café\\;\\"Netz\\"\\,\\:\\\\;P:pa\\;ss\\:wörd\\\\1;H:true;;', 'WLAN maskiert');
round('wifi', { ssid: 'Frei', enc: 'nopass' }, p => p === 'WIFI:T:nopass;S:Frei;;', 'WLAN offen');
round('wifi', { ssid: 'Neu', enc: 'SAE', password: '12345678' }, p => p.includes('T:SAE'), 'WLAN WPA3');
round('vcard', { first: 'Jürgen', last: 'Müller;x', org: 'A, B\nC', email: 'j@x.de', phone: '+49 (30) 12-34', street: 'Straße 1', city: 'Köln', web: 'x.de' }, p => p.includes('N:Müller\\;x;Jürgen') && p.includes('ORG:A\\, B C') && p.includes('TEL;TYPE=CELL:+49301234'), 'vCard');
round('event', { title: 'Treffen; Köln', place: 'Halle, 1', start: '2027-07-01T18:00', end: '2027-07-01T20:00', zone: 'Europe/Berlin' }, p => p.includes('DTSTART:20270701T160000Z') && p.includes('SUMMARY:Treffen\\; Köln'), 'Termin (Sommerzeit → UTC)');
round('event', { title: 'Winter', start: '2027-01-01T18:00', zone: 'Europe/Berlin' }, p => p.includes('DTSTART:20270101T170000Z'), 'Termin (Winterzeit)');
round('event', { title: 'Zeilen', start: '2027-01-01T18:00', desc: 'a\rEND:VEVENT\r\nb\nc' }, p => p.includes('DESCRIPTION:a\\nEND:VEVENT\\nb\\nc\r\n') && !/\r(?!\n)/.test(p), 'Termin: jeder Zeilenumbruch maskiert');
round('email', { to: 'a@b.de', subject: 'Hallo & Grüße?', body: 'Zeile 1\nZeile 2' }, p => p === 'mailto:a@b.de?subject=Hallo%20%26%20Gr%C3%BC%C3%9Fe%3F&body=Zeile%201%0D%0AZeile%202', 'E-Mail kodiert');
round('tel', { number: '030 / 123-456' }, p => p === 'tel:030123456', 'Telefon');
round('sms', { number: '+4917012345', text: 'Ümlaut: ja' }, p => p === 'SMSTO:+4917012345:Ümlaut: ja', 'SMS');
round('geo', { lat: '52,5200', lon: '13.4050' }, p => p === 'geo:52.5200,13.4050', 'Standort');
const epc = round('epc', { name: 'Jörg Groß', iban: 'DE89 3704 0044 0532 0130 00', sum: '12,5', ref: 'Spende Ärzte' }, p => p.startsWith('BCD\n002\n1\nSCT\n\nJörg Groß\nDE89370400440532013000\nEUR12.50\n'), 'GiroCode');
t(epc.split('\n').length === 11, 'GiroCode: 11 Zeilen');
for (const iban of ['DE88370400440532013000', 'DE8937040044053201300', 'XX89370400440532013000', 'DE89 3704', '']) t(throws(() => C.build('epc', { name: 'x', iban })), 'falsche IBAN abgelehnt: ' + iban);
t(!throws(() => C.iban('AT61 1904 3002 3457 3201')) && !throws(() => C.iban('GB82 WEST 1234 5698 7654 32')), 'gültige IBAN anderer Länder');
round('crypto', { coin: 'bitcoin', address: 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq', sum: '0,001', label: 'Spende ü' }, p => p === 'bitcoin:bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq?amount=0.001&label=Spende%20%C3%BC', 'Bitcoin bech32');
round('crypto', { coin: 'bitcoin', address: '1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2' }, null, 'Bitcoin alt');
round('crypto', { coin: 'ethereum', address: '0x' + 'ab'.repeat(20) }, p => p.startsWith('ethereum:0x'), 'Ethereum');
t(throws(() => C.build('crypto', { coin: 'bitcoin', address: 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdr' })) && throws(() => C.build('crypto', { coin: 'ethereum', address: '0x12' })), 'falsche Krypto-Adressen');
round('service', { service: 'ghostprofile', value: 'Jörg & Co' }, p => p === 'https://site.example.org/u.php?u=J%C3%B6rg%20%26%20Co', 'GhostProfile');
for (const [s, v] of [['event', '12'], ['poster', 'Mein-Poster'], ['social', '@wolf_1'], ['discord', 'https://discord.gg/abc-123'], ['vrcgroup', 'GHOST.1234'], ['vrcworld', 'wrld_' + '0'.repeat(8) + '-0000-0000-0000-' + '0'.repeat(12)]]) round('service', { service: s, value: v }, p => /^https:\/\//.test(p), 'Dienst ' + s);
t(throws(() => C.build('service', { service: 'discord', value: 'https://evil.de/x' })) && throws(() => C.build('link', { url: 'javascript:alert(1)' })) && throws(() => C.build('email', { to: 'a@b.de?bcc=x@y.de' })) && throws(() => C.build('tel', { number: '1;2' })), 'Einschleusungen abgelehnt');

// ---- Vorlagen, CSV, Warnungen ----
const tpl = T.parseTemplates(JSON.stringify({ format: 'ghostlinks-vorlagen', version: 1, templates: [{ name: 'x<script>', style: { fg: 'red;url(x)', dots: 'evil', margin: 99, frameText: 'a\u0000b', __proto__: { a: 1 }, extra: 'y' } }] }));
t(tpl[0].style.fg === '#000000' && tpl[0].style.dots === 'square' && tpl[0].style.margin === 10 && tpl[0].style.frameText === 'ab' && !('extra' in tpl[0].style), 'Vorlage wird streng bereinigt');
t(['{}', '[]', 'x', JSON.stringify({ format: 'ghostlinks-vorlagen', version: 1, templates: [{}] }), 'a'.repeat(100001)].every(s => throws(() => T.parseTemplates(s))), 'kaputte Vorlagen-Dateien abgelehnt');
t(JSON.stringify(T.parseRows('https://a.de;eins\nhttps://b.de/?x=1,2\n\n"Text; mit ""Zitat""";zwei')) === JSON.stringify([['https://a.de', 'eins'], ['https://b.de/?x=1,2', ''], ['Text; mit "Zitat"', 'zwei']]), 'CSV mit Semikolon und Anführung');
t(JSON.stringify(T.parseRows('hallo,datei')) === JSON.stringify([['hallo', 'datei']]) && throws(() => T.parseRows('a\n'.repeat(501))) && T.parseRows('a\n'.repeat(500)).length === 500, 'CSV mit Komma, höchstens 500');
t(T.inspect('javascript:alert(1)').url === null && T.inspect('https://a@evil.de/').warn.length > 0 && T.inspect('http://1.2.3.4:8080/').warn.length >= 3 && T.inspect('https://xn--80ak6aa92e.com/').warn.length > 0 && T.inspect('https://ghostnode-labs.dev/').warn.length === 0, 'Scanner-Warnungen');

// ---- SVG ----
const sc = R.scene(QR.encode('x', { ecc: 'H' }), { frame: true, frameText: '"/><script>alert(1)</script>', fg: '"/><x', logo: 'custom' }, { logoImg: {} });
const svg = R.svg(sc, 500, () => 'data:image/svg+xml;base64,PHN2Zz4=');
t(!svg.includes('<script') && !svg.includes('<x') && !svg.includes('<image') && svg.includes('&lt;script'), 'SVG: Text maskiert, nur Rasterbilder, Farben geprüft');

// ---- ZIP und PDF ----
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'glqr-'));
const used = new Set();
const names = ['../../etc/passwd', 'Ümlaut', 'ümlaut', '', 'a:b*c'].map(n => X.safeName(n, used));
t(names.every(n => !/[\\/]/.test(n) && n && !n.startsWith('.')) && new Set(names.map(n => n.toLowerCase())).size === 5, 'Dateinamen sicher und eindeutig: ' + names.join(' | '));
fs.writeFileSync(path.join(tmp, 'a.zip'), Buffer.from(X.zip(names.map((n, i) => ({ name: n + '.svg', data: new TextEncoder().encode(svg + i) })))));
const py = execFileSync('python3', ['-I', '-c', 'import zipfile,sys\nz=zipfile.ZipFile(sys.argv[1])\nassert z.testzip() is None\nprint(len(z.namelist()), sum(i.file_size for i in z.infolist()))', path.join(tmp, 'a.zip')]).toString();
t(py.startsWith('5 '), 'ZIP öffnet fehlerfrei (python zipfile): ' + py.trim());
const s2 = R.scene(QR.encode('pdf'), { frame: true, frameText: 'SCAN MICH ÄÖ (1)', grad: 'linear' }, {});
const pdf = Buffer.from(X.sheet([{ scene: s2, label: 'Etikett-Eins' }, { scene: s2, label: 'Etikett-Zwei' }, { scene: s2, label: '' }], 2, 1, null));
fs.writeFileSync(path.join(tmp, 'a.pdf'), pdf);
const xref = +/startxref\n(\d+)/.exec(pdf.toString('latin1'))[1];
t(pdf.slice(0, 8).toString() === '%PDF-1.4' && pdf.slice(xref, xref + 4).toString() === 'xref' && (pdf.toString('latin1').match(/\/Type \/Page /g) || []).length === 2, 'PDF: Kopf, xref-Lage, 2 Seiten');
try {
    const txt = execFileSync('pdftotext', ['-enc', 'UTF-8', path.join(tmp, 'a.pdf'), '-'], { stdio: ['ignore', 'pipe', 'pipe'] }).toString();
    t(txt.includes('Etikett-Eins') && txt.includes('Etikett-Zwei') && txt.includes('SCAN MICH ÄÖ (1)'), 'pdftotext liest Texte: ' + JSON.stringify(txt.slice(0, 80)));
} catch (e) { if (e.code === 'ENOENT') console.log('pdftotext fehlt – übersprungen'); else t(false, 'pdftotext: ' + e.message); }
fs.rmSync(tmp, { recursive: true, force: true });
// ---------- Scanner: Artikelnummern und Inhalte ----------
const art = (f, v) => JSON.stringify(K.classify(f, v));
t(K.gtinOk('4006381333931') && !K.gtinOk('4006381333932') && K.gtinOk('96385074') && K.gtinOk('036000291452') && K.gtinOk('14012345678908'), 'GS1-Prüfziffer EAN-13/8, UPC-A, GTIN-14');
t(K.classify('EAN13', '4006381333931').lookup === 'product' && K.classify('EAN13', '4006381333931').type === 'EAN-13', 'EAN-13 → Produkt');
t(K.classify('EAN13', '0036000291452').type === 'UPC-A' && K.classify('UPCA', '036000291452').number === '0036000291452' && K.classify('', '036000291452').type === 'UPC-A', 'UPC-A in jeder Schreibweise');
t(K.upceToUpca('01234565') === '012345000065' && K.classify('UPCE', '01234565').number === '0012345000065' && K.classify('UPCE', '0012345000065').upca === '012345000065' && K.classify('', '01234565').type === 'UPC-E', 'UPC-E → UPC-A');
t(K.classify('EAN13', '9783446254190').lookup === 'isbn' && K.classify('', 'ISBN 978-3-446-25419-0').number === '9783446254190' && K.classify('', '3-446-25419-6').number === '9783446254190' && K.classify('', '3446254197').valid === false, 'ISBN-13 und ISBN-10');
t(K.classify('EAN13', '9771234567003').issn === '1234-5679' && K.classify('EAN13', '9771234567003').lookup === null && K.classify('EAN13', '9790001012346').lookup === null, 'ISSN und ISMN: erkannt, kein Abruf');
t(K.classify('EAN13', '4006381333932').valid === false && K.classify('EAN13', '4006381333932').lookup === null, 'falsche Prüfziffer: kein Abruf');
t(K.classify('ITF', '14012345678908').lookup === null && K.classify('ITF', '04006381333931').gtin13 === '4006381333931', 'ITF-14: nur mit führender 0 nachschlagbar');
t(art('QR', '4006381333931') === 'null' && art('Code128', '4006381333931') === 'null' && art('', '12345') === 'null' && art('', 'https://example.org') === 'null', 'kein Artikel: QR, Code 128, andere Längen');
const wifi = K.payload('WIFI:T:WPA;S:Caf\\;e\\:Netz;P:a\\\\b;H:true;;');
t(wifi.kind === 'wifi' && wifi.ssid === 'Caf;e:Netz' && wifi.password === 'a\\b' && wifi.hidden === true && K.payload(C.build('wifi', { ssid: 'Café;Netz', password: 'geheim;pw:123' })).password === 'geheim;pw:123', 'WLAN samt Maskierung (auch eigener Generator)');
const card = K.payload(C.build('vcard', { first: 'Jürgen', last: 'Müller', email: 'j@example.org', phone: '+49 30 123456' }));
t(card.kind === 'contact' && /Jürgen/.test(card.name) && card.email[0] === 'j@example.org' && card.tel[0].includes('30'), 'vCard aus dem eigenen Generator');
t(K.payload('MECARD:N:Muster,Erika;TEL:123;;').name === 'Erika Muster', 'MECARD');
t(K.payload('otpauth://totp/x?secret=ABC').kind === 'secret' && K.payload('Hallo').kind === 'other', 'Geheimnis-Codes erkannt');

console.log(`links_qr_test: ${ok} ok, ${bad} Fehler`);
process.exit(bad ? 1 : 0);
