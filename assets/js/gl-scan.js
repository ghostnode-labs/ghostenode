/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks – Scanner (links.php): Kamera, Bilddatei, Zwischenablage, Ziehen, Tippen/Handscanner → QR- und Strichcodes.
 * Bilder bleiben im Browser. Nur „Artikel nachschlagen“ schickt die Artikelnummer (sonst nichts) an den eigenen Server.
 * Leser: BarcodeDetector, wenn er alle Formate kann, sonst zxing im Worker (gl-scan-worker.js), erst beim Öffnen geladen. Eigene Umsetzung. */
(function (g) {
    'use strict';
    const A = g.GLApp, box = document.getElementById('gl-scan');
    if (!A || !box || !g.GLCode || !g.GLTools) return;
    const { h, store } = A;
    const panel = box.closest('[data-gl-panel]'), out = document.getElementById('gl-scan-out'), histBox = document.getElementById('gl-scan-hist');
    const NATIVE = { qr_code: 'QRCode', ean_13: 'EAN13', ean_8: 'EAN8', upc_a: 'UPCA', upc_e: 'UPCE', code_128: 'Code128', code_39: 'Code39', itf: 'ITF', data_matrix: 'DataMatrix', aztec: 'Aztec', pdf417: 'PDF417' };
    const NAMES = { QRCode: 'QR-Code', EAN13: 'EAN-13', EAN8: 'EAN-8', UPCA: 'UPC-A', UPCE: 'UPC-E', Code128: 'Code 128', Code39: 'Code 39', ITF: 'ITF', DataMatrix: 'Data Matrix', Aztec: 'Aztec', PDF417: 'PDF417' };
    const HIST = 'glScans';
    const fixed = (tag, attrs, ...kids) => h(tag, { ...attrs, 'data-no-i18n': true }, ...kids);   // gelesene/fremde Angaben nie übersetzen
    const warn = t => h('p', { class: 'gl-warn' }, t);

    // ---------- Leser ----------
    let worker = null, seq = 0, nativeP = null;
    const waiting = new Map();
    function zxing() {
        if (worker) return worker;
        const w = new Worker('assets/js/gl-scan-worker.js');
        const fail = () => { for (const p of waiting.values()) p.rej(new Error('Der Leser konnte nicht geladen werden.')); waiting.clear(); w.terminate(); if (worker === w) worker = null; };
        w.onmessage = e => { const p = waiting.get(e.data.id); if (!p) return; waiting.delete(e.data.id); if (e.data.error) p.rej(new Error('Der Leser konnte nicht geladen werden.')); else p.res(e.data.results); };
        w.onerror = fail;
        return worker = w;
    }
    const viaWorker = image => new Promise((res, rej) => { const id = ++seq; waiting.set(id, { res, rej }); zxing().postMessage({ id, image }, [image.data.buffer]); });
    /** eingebauter Leser des Browsers – nur, wenn er ALLE Formate kann (sonst null) */
    function native() {
        return nativeP || (nativeP = (async () => {
            try {
                if (!('BarcodeDetector' in g)) return null;
                const have = await g.BarcodeDetector.getSupportedFormats(), need = Object.keys(NATIVE);
                return need.every(f => have.includes(f)) ? new g.BarcodeDetector({ formats: need }) : null;
            } catch (e) { return null; }
        })());
    }
    const prepare = () => native().then(det => { if (!det) zxing(); });
    /** canvas → [{format, text}] */
    async function read(canvas) {
        const det = await native();
        if (det) {
            try {
                const r = (await det.detect(canvas)).filter(x => x.rawValue);
                if (r.length) return r.map(x => ({ format: NATIVE[x.format] || x.format, text: x.rawValue }));
            } catch (e) { /* weiter mit dem eigenen Leser */ }
        }
        return viaWorker(canvas.getContext('2d', { willReadFrequently: true }).getImageData(0, 0, canvas.width, canvas.height));
    }

    // ---------- Kamera ----------
    let stream = null, run = 0, torchOn = false;
    const video = h('video', { playsinline: true, muted: true, hidden: true, 'aria-label': 'Kamerabild' });
    video.muted = true;
    const state = h('p', { class: 'gl-note', role: 'status' });
    const startBtn = h('button', { type: 'button', class: 'btn btn-gold', id: 'gl-cam-start' }, 'Kamera starten');
    const stopBtn = h('button', { type: 'button', class: 'btn', id: 'gl-cam-stop', hidden: true }, 'Kamera stoppen');
    const torchBtn = h('button', { type: 'button', class: 'btn', 'aria-pressed': 'false', hidden: true }, 'Licht');
    const camSelect = h('select', {});
    const camField = A.field('Kamera', camSelect);
    camField.hidden = true;

    function stop() {
        run++;
        if (stream) stream.getTracks().forEach(t => t.stop());
        stream = null; torchOn = false;
        video.srcObject = null; video.hidden = true; stopBtn.hidden = true; torchBtn.hidden = true; startBtn.hidden = false; state.textContent = '';
        torchBtn.setAttribute('aria-pressed', 'false');
    }
    const camError = e => ({
        NotAllowedError: 'Die Kamera wurde nicht erlaubt. Erlaube sie in den Einstellungen des Browsers (Schloss-Symbol in der Adresszeile) und starte erneut.',
        SecurityError: 'Die Kamera wurde nicht erlaubt. Erlaube sie in den Einstellungen des Browsers (Schloss-Symbol in der Adresszeile) und starte erneut.',
        NotFoundError: 'Es wurde keine Kamera gefunden. Du kannst stattdessen ein Bild auswählen oder den Code eintippen.',
        OverconstrainedError: 'Die gewählte Kamera ist nicht mehr da. Bitte erneut starten.',
        NotReadableError: 'Die Kamera wird gerade von einem anderen Programm benutzt oder lässt sich nicht öffnen.',
        AbortError: 'Die Kamera wird gerade von einem anderen Programm benutzt oder lässt sich nicht öffnen.'
    })[e && e.name] || 'Die Kamera ließ sich nicht starten.';

    async function start() {
        stop(); out.replaceChildren();
        if (!g.isSecureContext) { out.replaceChildren(warn('Die Kamera geht nur über eine verschlüsselte Verbindung (https).')); return; }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { out.replaceChildren(warn('Dieser Browser kann nicht auf die Kamera zugreifen. Du kannst ein Bild auswählen oder den Code eintippen.')); return; }
        const my = run, id = camSelect.value;
        const size = { width: { ideal: 1280 }, height: { ideal: 720 } };
        startBtn.hidden = true; stopBtn.hidden = false; state.textContent = 'Kamera wird gestartet …';
        let s;
        try {
            try { s = await navigator.mediaDevices.getUserMedia({ audio: false, video: id ? { ...size, deviceId: { exact: id } } : { ...size, facingMode: { ideal: 'environment' } } }); }
            catch (e) { if (!id || !['OverconstrainedError', 'NotFoundError'].includes(e.name)) throw e; s = await navigator.mediaDevices.getUserMedia({ audio: false, video: size }); }
        } catch (e) { if (my === run) { stop(); out.replaceChildren(warn(camError(e))); } return; }
        if (my !== run) { s.getTracks().forEach(t => t.stop()); return; }   // inzwischen gestoppt oder Reiter verlassen
        stream = s; video.srcObject = s; video.hidden = false;
        const track = s.getVideoTracks()[0];
        track.addEventListener('ended', () => { if (stream === s) { stop(); out.replaceChildren(warn('Die Kamera wurde getrennt.')); } });
        try { await video.play(); } catch (e) { /* stumm + playsinline: läuft in der Regel von selbst */ }
        if (my !== run) return;
        torchBtn.hidden = !(track.getCapabilities && track.getCapabilities().torch);
        try {
            const cams = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput' && d.deviceId);
            const cur = track.getSettings().deviceId;
            camSelect.replaceChildren(...cams.map((d, i) => fixed('option', { value: d.deviceId }, d.label || 'Kamera ' + (i + 1))));
            if (cur) camSelect.value = cur;
            camField.hidden = cams.length < 2;
        } catch (e) { camField.hidden = true; }
        state.textContent = 'Halte den Code ins Bild.';
        loop(my);
    }
    async function loop(my) {
        const c = h('canvas', {}), x = c.getContext('2d', { willReadFrequently: true });
        let last = '';
        while (my === run) {
            if (video.videoWidth) {
                const k = Math.min(1, 1280 / Math.max(video.videoWidth, video.videoHeight));
                c.width = Math.round(video.videoWidth * k); c.height = Math.round(video.videoHeight * k);
                x.drawImage(video, 0, 0, c.width, c.height);
                try {
                    const r = (await read(c))[0];
                    if (my !== run) return;
                    if (r) {
                        const key = r.format + '|' + r.text;
                        // schwach gesicherte Strichcodes erst nach zweimal gleichem Lesen
                        if (!['ITF', 'Code39'].includes(r.format) || key === last) { stop(); show(r.text, r.format); return; }
                        last = key;
                    }
                } catch (e) { if (my === run) { stop(); out.replaceChildren(warn(e.message)); } return; }
            }
            await new Promise(res => setTimeout(res, 150));
        }
    }
    startBtn.addEventListener('click', start);
    stopBtn.addEventListener('click', stop);
    camSelect.addEventListener('change', () => { if (stream) start(); });
    torchBtn.addEventListener('click', async () => {
        const track = stream && stream.getVideoTracks()[0];
        if (!track) return;
        try { await track.applyConstraints({ advanced: [{ torch: !torchOn }] }); torchOn = !torchOn; torchBtn.setAttribute('aria-pressed', String(torchOn)); }
        catch (e) { torchBtn.hidden = true; }
    });

    // ---------- Bild ----------
    async function fromFile(file) {
        if (!file) return;
        stop(); out.replaceChildren(h('p', { class: 'gl-note' }, 'Bild wird gelesen …'));
        const my = run;
        try {
            const img = await A.userImage(file, 2000);
            const c = h('canvas', {}); c.width = img.width; c.height = img.height;
            const x = c.getContext('2d', { willReadFrequently: true });
            x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0);   // durchsichtiger Grund zählt als weiß
            const r = (await read(c))[0];
            if (my !== run) return;
            if (r) show(r.text, r.format); else out.replaceChildren(warn('Kein Code im Bild gefunden. Hilft oft: näher heran, gerade und gut beleuchtet fotografieren.'));
        } catch (e) { out.replaceChildren(warn(e.message)); }
    }

    // ---------- Ergebnis ----------
    let shown = 0;
    const copyBtn = (text, label) => h('button', { type: 'button', class: 'btn btn-sm', onclick: () => {
        if (!navigator.clipboard) { A.say('Kopieren geht in diesem Browser nicht.'); return; }
        navigator.clipboard.writeText(text).then(() => A.say('Kopiert.'), () => A.say('Kopieren geht in diesem Browser nicht.'));
    } }, label || 'Kopieren');
    const ext = (href, label) => h('a', { class: 'btn btn-sm', href, rel: 'noreferrer noopener', target: '_blank' }, label);
    const rows = list => h('dl', { class: 'gl-dl' }, list.filter(r => r && r[1]).flatMap(([k, v]) => [h('dt', {}, k), typeof v === 'string' ? fixed('dd', {}, v) : h('dd', {}, v)]));

    function show(text, format, again) {
        const my = ++shown;
        const art = g.GLCode.classify(format, text), data = g.GLCode.payload(text), info = g.GLTools.inspect(text);
        const nodes = [h('p', { class: 'gl-note' }, format ? fixed('span', {}, NAMES[format] || format) : 'Eingetippt oder mit Handscanner gelesen')];
        const actions = [copyBtn(text)];
        if (art) {
            nodes.push(h('h3', {}, 'Artikelnummer'), rows([['Art', art.type], ['Nummer', art.number], art.upca ? ['UPC-A', art.upca] : null, art.issn ? ['ISSN', art.issn] : null]));
            if (!art.valid) nodes.push(warn('Die Prüfziffer stimmt nicht – vermutlich falsch gelesen oder vertippt.'));
            if (art.lookup) nodes.push(lookupBlock(art, my));
        } else if (data.kind === 'wifi') {
            const pw = h('span', { 'data-no-i18n': true }, '••••••••');
            nodes.push(h('h3', {}, 'WLAN'), rows([['Netzwerkname (SSID)', data.ssid], ['Verschlüsselung', data.security || 'keine'], ['Versteckt', data.hidden ? 'ja' : ''], data.password ? ['Passwort', pw] : null]));
            if (data.password) {
                nodes.push(A.checkbox('Passwort anzeigen', false, on => { pw.textContent = on ? data.password : '••••••••'; }));
                actions.unshift(copyBtn(data.password, 'Passwort kopieren'));
            }
        } else if (data.kind === 'contact') {
            nodes.push(h('h3', {}, 'Kontakt'), rows([['Name', data.name], ['Organisation', data.org], ['Position', data.title], ...data.tel.map(v => ['Telefon', v]),
                ...data.email.map(v => ['E-Mail', v]), ...data.url.map(v => ['Webseite', v]), ...data.address.map(v => ['Anschrift', v]), ['Notiz', data.note]]));
        } else {
            nodes.push(h('h3', {}, info.url ? 'Link' : 'Inhalt'), fixed('pre', {}, text));
            if (info.url) {
                const u = new URL(info.url);
                nodes.push(h('p', {}, h('span', {}, 'Ziel:'), ' ', fixed('strong', { class: 'gl-host' }, u.host)));
                // der Knopf öffnet genau das, was der Browser versteht – weicht das ab, beides zeigen
                if (info.url !== text.trim()) nodes.push(fixed('p', { class: 'gl-target' }, info.url));
                actions.push(ext(info.url, 'Öffnen'));
                if (document.getElementById('gl-target')) actions.push(h('a', { class: 'btn btn-sm', href: 'links.php#ziel=' + encodeURIComponent(info.url) }, 'Als Kurzlink anlegen'));
            }
            if (data.kind === 'secret') nodes.push(warn('Dieser Code enthält ein Geheimnis (z. B. für die Anmeldung in zwei Schritten). Gib ihn nicht weiter.'));
        }
        info.warn.forEach(w => nodes.push(warn(w)));
        nodes.push(h('div', { class: 'gl-row' }, actions));
        out.replaceChildren(...nodes);
        if (!again) remember(text, format, data);
    }

    // ---------- Artikel nachschlagen ----------
    const OFF_SITES = { food: ['Open Food Facts', 'https://world.openfoodfacts.org'], beauty: ['Open Beauty Facts', 'https://world.openbeautyfacts.org'], petfood: ['Open Pet Food Facts', 'https://world.openpetfoodfacts.org'], product: ['Open Products Facts', 'https://world.openproductsfacts.org'] };
    const NUTRI = [['energy_kj', 'Energie', 'kJ'], ['energy_kcal', 'Energie', 'kcal'], ['fat', 'Fett', 'g'], ['saturated', 'davon gesättigte Fettsäuren', 'g'], ['carbs', 'Kohlenhydrate', 'g'],
        ['sugars', 'davon Zucker', 'g'], ['fiber', 'Ballaststoffe', 'g'], ['protein', 'Eiweiß', 'g'], ['salt', 'Salz', 'g']];
    const dnbSearch = n => 'https://portal.dnb.de/opac.htm?method=simpleSearch&query=num%3D' + encodeURIComponent(n);
    function lookupBlock(art, my) {
        const number = art.gtin13 || art.number, kind = art.lookup;
        const res = h('div', { class: 'gl-body', 'aria-live': 'polite' });
        const btn = h('button', { type: 'button', class: 'btn btn-gold', onclick: () => go() }, 'Artikel nachschlagen');
        async function go() {
            btn.disabled = true;
            res.replaceChildren(h('p', { class: 'gl-note' }, 'Wird nachgeschlagen …'));
            let j = null;
            try {
                const r = await fetch('links.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new URLSearchParams({ action: 'article', kind, number }) });
                j = await r.json();
            } catch (e) { j = null; }
            if (my !== shown) return;
            btn.disabled = false;
            if (!j || !j.ok) { res.replaceChildren(warn(j && j.error ? j.error : 'Das Nachschlagen hat nicht geklappt. Bitte später noch einmal versuchen.')); return; }
            btn.hidden = true;
            res.replaceChildren(...(j.found ? (kind === 'isbn' ? book(number, j.data) : product(number, j.data)) : missing(number, kind)));
        }
        const note = h('p', { class: 'gl-note' }, 'Beim Nachschlagen geht nur die Nummer an unseren Server, der sie beim Anbieter abfragt.');
        const always = A.checkbox('Immer nachschlagen (merken)', store.get('glAlwaysLookup', false) === true, on => { store.set('glAlwaysLookup', on); if (on && !btn.hidden && !btn.disabled) go(); });
        if (store.get('glAlwaysLookup', false) === true) setTimeout(go);
        return h('div', { class: 'gl-body' }, h('div', { class: 'gl-row' }, btn), always, note, res);
    }
    function missing(number, kind) {
        const links = kind === 'isbn' ? [ext(dnbSearch(number), 'Bei der Deutschen Nationalbibliothek suchen')]
            : Object.values(OFF_SITES).map(([name, base]) => ext(base + '/product/' + number, name));
        return [h('p', {}, 'Zu dieser Nummer ist nichts eingetragen.'), h('p', { class: 'gl-url' }, fixed('span', {}, number)),
            h('p', { class: 'gl-note' }, kind === 'isbn' ? 'Zum Nachschlagen:' : 'Zum Nachschlagen oder Eintragen:'), h('div', { class: 'gl-row' }, links)];
    }
    function book(number, d) {
        return [h('h3', {}, 'Buch'), rows([['Titel', d.title], ['Autor', d.author], ['Verlag', d.publisher], ['Jahr', d.year]]),
            h('p', { class: 'gl-note' }, 'Quelle: Deutsche Nationalbibliothek (Metadaten unter CC0).'),
            h('div', { class: 'gl-row' }, ext(d.id ? 'https://d-nb.info/' + d.id : dnbSearch(number), 'Eintrag ansehen'))];
    }
    function product(number, d) {
        const [name, base] = OFF_SITES[d.type] || OFF_SITES.food;
        const num = v => v.toLocaleString('de-DE', { maximumFractionDigits: 2 });
        const nutrition = NUTRI.filter(([k]) => typeof d.nutrition[k] === 'number');
        const list = [h('h3', {}, 'Produkt'), rows([['Name', d.name], ['Marke', d.brand], ['Menge', d.quantity], ['Kategorie', d.categories.join(', ')],
            ['Nutri-Score', d.nutriscore.toUpperCase()], ['Zutaten', d.ingredients], ['Allergene', d.allergens.join(', ')], ['Kann Spuren enthalten', d.traces.join(', ')]])];
        if (d.type === 'food' && !d.allergens.length) list.push(h('p', { class: 'gl-note' }, 'Keine Allergene eingetragen – das heißt nicht, dass keine enthalten sind.'));
        if (nutrition.length) list.push(h('table', { class: 'gl-nutri' }, h('caption', {}, d.per === '100ml' ? 'Nährwerte je 100 ml' : 'Nährwerte je 100 g'),
            h('tbody', {}, nutrition.map(([k, label, unit]) => h('tr', {}, h('th', { scope: 'row' }, label), fixed('td', {}, num(d.nutrition[k]) + ' ' + unit))))));
        list.push(warn('Angaben von Freiwilligen – bitte auf der Packung prüfen, besonders bei Allergenen.'),
            h('p', { class: 'gl-note' }, h('span', {}, 'Quelle:'), ' ', fixed('a', { href: base + '/product/' + number, rel: 'noreferrer noopener', target: '_blank' }, name), ' · ',
                h('a', { href: 'https://opendatacommons.org/licenses/odbl/1-0/', rel: 'noreferrer noopener', target: '_blank' }, 'Open Database License (ODbL)')));
        return list;
    }

    // ---------- Verlauf der Scans (nur in diesem Browser) ----------
    const history = () => { const l = store.get(HIST, []); return Array.isArray(l) ? l.filter(x => x && typeof x.text === 'string' && typeof x.format === 'string').slice(0, 30) : []; };
    function remember(text, format, data) {
        if (data.kind !== 'other' || store.get('glScanHistoryOn', true) === false || /^\s*[a-z][a-z0-9+.-]*:\/\/[^\/?#]*@/i.test(text)) return;
        store.set(HIST, [{ text: text.slice(0, 2000), format }].concat(history().filter(x => x.text !== text || x.format !== format)).slice(0, 30));
        renderHistory();
    }
    function renderHistory() {
        const list = history();
        histBox.replaceChildren(
            A.checkbox('Verlauf führen (nur in diesem Browser, höchstens 30 Einträge)', store.get('glScanHistoryOn', true) !== false, v => { store.set('glScanHistoryOn', v); if (!v) store.set(HIST, []); renderHistory(); }),
            h('p', { class: 'gl-note' }, 'WLAN-Zugänge, Kontakte und Codes mit Geheimnissen werden nie gemerkt.'),
            h('ul', { class: 'gl-list' }, list.map(x => h('li', {}, fixed('span', {}, (NAMES[x.format] ? NAMES[x.format] + ' · ' : '') + x.text.slice(0, 60)),
                h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { stop(); show(x.text, x.format, true); out.scrollIntoView({ block: 'nearest' }); } }, 'Anzeigen')))),
            h('div', { class: 'gl-row' }, h('button', { type: 'button', class: 'btn btn-sm', disabled: !list.length, onclick: () => { store.set(HIST, []); renderHistory(); } }, 'Verlauf löschen')));
    }

    // ---------- Oberfläche ----------
    const manual = h('input', { type: 'text', maxlength: 2000, autocomplete: 'off', spellcheck: 'false', enterkeyhint: 'done' });
    const file = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp,image/gif', onchange: e => { fromFile(e.target.files[0]); e.target.value = ''; } });
    box.replaceChildren(
        h('div', { class: 'gl-row' }, startBtn, stopBtn, torchBtn), camField, video, state,
        A.field('Bild auswählen, hierher ziehen oder einfügen (Strg+V)', file),
        h('form', { class: 'gl-body', onsubmit: e => { e.preventDefault(); const v = manual.value.trim(); if (!v) return; stop(); show(v, ''); manual.select(); } },
            A.field('Code eintippen oder mit Handscanner lesen (Enter)', manual),
            h('div', { class: 'gl-row' }, h('button', { type: 'submit', class: 'btn' }, 'Übernehmen'))),
        h('p', { class: 'gl-note' }, 'QR, EAN, UPC, Code 128, Code 39, ITF, Data Matrix, Aztec und PDF417. Die Bilder bleiben in deinem Browser, nichts wird automatisch geöffnet.'));
    manual.id = 'gl-scan-manual';   // nach A.field, das eigene IDs vergibt
    renderHistory();

    panel.addEventListener('dragover', e => { if ([...e.dataTransfer.types].includes('Files')) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; } });
    panel.addEventListener('drop', e => { if (e.dataTransfer.files.length) { e.preventDefault(); fromFile(e.dataTransfer.files[0]); } });
    document.addEventListener('paste', e => {
        if (panel.hidden || !e.clipboardData) return;
        const f = [...e.clipboardData.files].find(x => x.type.startsWith('image/'));
        if (f) { e.preventDefault(); fromFile(f); }
    });
    // Kamera aus beim Verlassen des Reiters oder der Seite; der Leser wird erst beim Öffnen geladen
    const visible = () => { if (panel.hidden) stop(); else prepare(); };
    new MutationObserver(visible).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
    document.addEventListener('visibilitychange', () => { if (document.hidden) stop(); });
    addEventListener('pagehide', stop);
    visible();
})(window);
