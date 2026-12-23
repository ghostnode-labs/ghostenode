/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks – Stapel (CSV → ZIP/Druckbogen), Scanner (BarcodeDetector), Verlauf und Vorlagen-Dateien. Nur im Browser. Eigene Umsetzung.
 * Die reinen Funktionen (CSV, Vorlagen, Warnungen) laufen auch unter Node (Tests). */
(function (g) {
    'use strict';
    const MAX_ROWS = 500;
    /** CSV mit „;“, „,“ oder Tab und Anführungszeichen → [[Inhalt, Dateiname], …] */
    function parseRows(text) {
        text = String(text).replace(/^\ufeff/, '');
        const first = text.split(/\r?\n/, 1)[0] || '';
        const sep = first.includes('\t') ? '\t' : first.includes(';') ? ';' : /^\s*("[^"]*"|[^,"]+),[^,\/?&=]*$/.test(first) ? ',' : ';';
        const rows = [];
        let row = [], cell = '', q = false;
        const end = () => { row.push(cell.trim()); if (row.some(c => c !== '')) rows.push(row); row = []; cell = ''; };
        for (let i = 0; i < text.length; i++) {
            const c = text[i];
            if (q) { if (c === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; } else cell += c; }
            else if (c === '"' && cell.trim() === '') { q = true; cell = ''; }
            else if (c === sep) { row.push(cell.trim()); cell = ''; }
            else if (c === '\n') end();
            else if (c !== '\r') cell += c;
        }
        end();
        if (rows.length > MAX_ROWS) throw new Error('Höchstens ' + MAX_ROWS + ' Zeilen.');
        return rows.map(r => [r[0], r[1] || '']).filter(r => r[0]);
    }
    /** Vorlagen-Datei streng lesen: nur bekannte Form, nur bekannte Werte */
    function parseTemplates(text) {
        if (text.length > 100000) throw new Error('Die Datei ist zu groß.');
        let j; try { j = JSON.parse(text); } catch (e) { throw new Error('Keine gültige Vorlagen-Datei.'); }
        if (!j || j.format !== 'ghostlinks-vorlagen' || j.version !== 1 || !Array.isArray(j.templates) || j.templates.length > 50) throw new Error('Keine gültige Vorlagen-Datei.');
        return j.templates.map(t => {
            if (!t || typeof t.name !== 'string' || typeof t.style !== 'object' || t.style === null) throw new Error('Keine gültige Vorlagen-Datei.');
            return { name: t.name.replace(/[\u0000-\u001f\u007f]/g, '').slice(0, 40), style: g.GLRender.sanitize(t.style) };
        });
    }
    /** gelesener Inhalt → { url: string|null, warn: [] } – url nur für http(s) */
    function inspect(text) {
        const warn = [];
        const scheme = /^\s*([a-z][a-z0-9+.-]*):/i.exec(text);
        if (!scheme) return { url: null, warn };
        const s = scheme[1].toLowerCase();
        if (s !== 'http' && s !== 'https') { if (['javascript', 'data', 'vbscript', 'file', 'intent'].includes(s)) warn.push('Achtung: Diese Art von Adresse kann Schaden anrichten.'); return { url: null, warn }; }
        let u; try { u = new URL(text.trim()); } catch (e) { return { url: null, warn: ['Die Adresse ist kaputt.'] }; }
        if (u.username || u.password) warn.push('Die Adresse enthält Benutzername oder Passwort – oft ein Täuschungsversuch.');
        if (u.protocol === 'http:') warn.push('Unverschlüsselte Verbindung (http).');
        if (/^\d+\.\d+\.\d+\.\d+$/.test(u.hostname) || u.hostname.startsWith('[')) warn.push('Die Adresse zeigt auf eine nackte IP-Adresse.');
        if (u.hostname.split('.').some(l => l.startsWith('xn--'))) warn.push('Der Name enthält Sonderzeichen (Punycode) – er kann einen bekannten Namen nachahmen.');
        if (/(^|\.)(bit\.ly|tinyurl\.com|t\.co|goo\.gl|is\.gd|cutt\.ly|rb\.gy|ow\.ly|rebrand\.ly|t\.ly)$/.test(u.hostname)) warn.push('Kurzlink-Dienst: das wahre Ziel ist nicht zu sehen.');
        if (u.port) warn.push('Ungewöhnlicher Port ' + u.port + '.');
        return { url: u.href, warn };
    }
    const HIST = 'glHistory';
    const remember = (type, data, sensitive) => {
        const A = g.GLApp; if (!A || sensitive || A.store.get('glHistoryOn', true) === false) return;
        const list = A.store.get(HIST, []).filter(x => x && JSON.stringify([x.type, x.data]) !== JSON.stringify([type, data]));
        list.unshift({ type, data, at: Date.now() });
        A.store.set(HIST, list.slice(0, 30));
        renderHistory();
    };
    function renderHistory() {
        const A = g.GLApp, box = document.getElementById('gl-history'); if (!A || !box) return;
        const { h, store } = A;
        const on = store.get('glHistoryOn', true) !== false, list = store.get(HIST, []);
        box.replaceChildren(
            A.checkbox('Verlauf führen (nur in diesem Browser, höchstens 30 Einträge)', on, v => { store.set('glHistoryOn', v); if (!v) store.set(HIST, []); renderHistory(); }),
            h('p', { class: 'gl-note' }, 'WLAN-Passwörter, Überweisungsdaten und Kontakte kommen nie in den Verlauf.'),
            h('ul', { class: 'gl-list' }, list.filter(x => x && g.GLContent.TYPES[x.type] && !g.GLContent.TYPES[x.type].sensitive).map(x => h('li', {},
                h('span', {}, g.GLContent.TYPES[x.type].name + ' · ' + String(Object.values(x.data || {})[0] || '').slice(0, 60)),
                h('button', { type: 'button', class: 'btn btn-sm', onclick: () => A.load(x.type, x.data) }, 'Öffnen')))),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { store.set(HIST, []); renderHistory(); } }, 'Verlauf löschen'));
    }

    function initBatch() {
        const A = g.GLApp, box = document.getElementById('gl-batch'); if (!A || !box) return;
        const { h } = A, X = g.GLExport;
        const text = h('textarea', { rows: 8, spellcheck: 'false', placeholder: 'https://example.org/eins;plakat-1\nhttps://example.org/zwei;plakat-2' });
        const format = A.select([['png', 'PNG'], ['svg', 'SVG']], 'png', () => { });
        const grid = A.select([['2x4', '2 × 4 je Seite'], ['3x5', '3 × 5 je Seite'], ['4x7', '4 × 7 je Seite']], '3x5', () => { });
        const state = h('p', { class: 'gl-note', role: 'status' });
        const names = h('input', { type: 'checkbox', checked: true });
        async function build() {
            const rows = parseRows(text.value);
            if (!rows.length) throw new Error('Bitte mindestens eine Zeile eintragen.');
            const used = new Set(), out = [];
            for (let i = 0; i < rows.length; i++) {
                const [content, name] = rows[i];
                let sc;
                try { sc = await A.sceneFor(content, A.state.style); } catch (e) { throw new Error('Zeile ' + (i + 1) + ': ' + e.message); }
                out.push({ scene: sc, name: X.safeName(name || 'qr-' + String(i + 1).padStart(3, '0'), used) });
                if (i % 10 === 9) { state.textContent = (i + 1) + ' von ' + rows.length + ' …'; await new Promise(r => setTimeout(r)); }
            }
            return out;
        }
        const guard = fn => async () => { try { state.textContent = 'Wird erzeugt …'; state.textContent = await fn(); } catch (e) { state.textContent = e.message; } };
        box.replaceChildren(
            A.field('Eine Zeile je Code: Inhalt;Dateiname (höchstens 500, CSV mit ; oder Tab)', text),
            A.field('CSV-Datei einlesen', h('input', { type: 'file', accept: '.csv,.txt,text/csv,text/plain', onchange: async e => { const f = e.target.files[0]; if (f) text.value = await f.slice(0, 500000).text(); } })),
            h('p', { class: 'gl-note' }, 'Alle Codes bekommen den Stil aus dem Reiter „QR-Code“.'),
            h('div', { class: 'gl-cols' }, A.field('Format im ZIP', format), A.field('Druckbogen A4', grid)),
            h('label', { class: 'gl-check' }, names, ' Dateinamen unter die Etiketten drucken'),
            h('div', { class: 'gl-row' },
                h('button', { type: 'button', class: 'btn btn-gold', onclick: guard(async () => {
                    const list = await build(), files = [];
                    for (const it of list) files.push({ name: it.name + '.' + format.value, data: new Uint8Array(await (await A.exportBlob(it.scene, format.value, Math.min(A.state.size, 1024))).arrayBuffer()) });
                    A.save(new Blob([X.zip(files)], { type: 'application/zip' }), 'qr-codes.zip');
                    return files.length + ' Codes als ZIP heruntergeladen.';
                }) }, 'ZIP herunterladen'),
                h('button', { type: 'button', class: 'btn', onclick: guard(async () => {
                    const list = await build(), [c, r] = grid.value.split('x').map(Number);
                    const jpg = list.length ? A.jpegOf(list[0].scene) : null;
                    A.save(new Blob([X.sheet(list.map(it => ({ scene: it.scene, label: names.checked ? it.name : '' })), c, r, jpg)], { type: 'application/pdf' }), 'qr-druckbogen.pdf');
                    return 'Druckbogen mit ' + list.length + ' Etiketten heruntergeladen.';
                }) }, 'Druckbogen (PDF)')),
            state);
    }

    function initScanner() {
        const A = g.GLApp, box = document.getElementById('gl-scan'); if (!A || !box) return;
        const { h } = A;
        if (!('BarcodeDetector' in g)) { box.replaceChildren(h('p', { class: 'gl-note' }, 'Dein Browser kann QR-Codes nicht selbst lesen (BarcodeDetector fehlt, z. B. in Firefox, Safari und auf Linux). Nutze die Kamera-App deines Telefons – oder Chrome auf Android bzw. macOS.')); return; }
        const det = new g.BarcodeDetector({ formats: ['qr_code'] });
        const out = h('div', { class: 'gl-result', 'aria-live': 'polite' });
        const video = h('video', { playsinline: true, muted: true, hidden: true });
        let stream = null, run = 0;
        function show(text) {
            const info = inspect(text);
            out.replaceChildren(h('h3', {}, 'Inhalt'), h('pre', {}, text), ...info.warn.map(w => h('p', { class: 'gl-warn' }, w)),
                h('button', { type: 'button', class: 'btn btn-sm', onclick: () => navigator.clipboard && navigator.clipboard.writeText(text) }, 'Kopieren'),
                info.url ? h('a', { class: 'btn btn-sm', href: info.url, rel: 'noreferrer noopener', target: '_blank' }, 'Im neuen Tab öffnen') : null);
        }
        function stop() { run++; if (stream) stream.getTracks().forEach(t => t.stop()); stream = null; video.hidden = true; }
        async function camera() {
            stop();
            try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }); }
            catch (e) { out.replaceChildren(h('p', { class: 'gl-warn' }, 'Die Kamera ist nicht verfügbar oder wurde nicht erlaubt.')); return; }
            const my = ++run; video.srcObject = stream; video.hidden = false; await video.play();
            while (my === run && video.isConnected) {
                try { const r = await det.detect(video); if (r.length) { show(r[0].rawValue); stop(); break; } } catch (e) { /* nächstes Bild */ }
                await new Promise(res => setTimeout(res, 300));
            }
        }
        box.replaceChildren(
            h('div', { class: 'gl-row' }, h('button', { type: 'button', class: 'btn btn-gold', onclick: camera }, 'Kamera starten'), h('button', { type: 'button', class: 'btn', onclick: stop }, 'Stoppen')),
            video,
            A.field('Oder ein Bild auswählen', h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp,image/gif', onchange: async e => {
                try { const c = await A.userImage(e.target.files[0]); const r = await det.detect(c); if (r.length) show(r[0].rawValue); else out.replaceChildren(h('p', { class: 'gl-warn' }, 'Kein QR-Code gefunden.')); }
                catch (x) { out.replaceChildren(h('p', { class: 'gl-warn' }, x.message)); }
            } })),
            h('p', { class: 'gl-note' }, 'Nichts wird automatisch geöffnet und nichts hochgeladen.'), out);
        addEventListener('pagehide', stop);
    }

    g.GLTools = { parseRows, parseTemplates, inspect, remember, MAX_ROWS };
    if (typeof document !== 'undefined' && g.GLApp) { initBatch(); initScanner(); renderHistory(); }
})(typeof window !== 'undefined' ? window : globalThis);
