/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks – Scanner (links.php): Kamera, Bilddatei, Zwischenablage, Ziehen, Tippen/Handscanner → QR- und Strichcodes.
 * Eigene Kamera-/Dateibilder bleiben im Browser. An den eigenen Server gehen nur: die Artikelnummer („Artikel nachschlagen“, Produktbilder,
 * ähnliche Produkte) bzw. der Suchbegriff (Suche nach Name) – immer erst nach einem Klick.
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
        const plain = copyBtn(text);
        const actions = [plain];
        if (art) {
            nodes.push(h('h3', {}, 'Artikelnummer'), rows([['Art', art.type], ['Nummer', art.number], art.upca ? ['UPC-A', art.upca] : null, art.issn ? ['ISSN', art.issn] : null]));
            if (!art.valid) nodes.push(warn('Die Prüfziffer stimmt nicht – vermutlich falsch gelesen oder vertippt.'));
            if (art.lookup) nodes.push(lookupBlock(art, my, plain));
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

    // ---------- Artikel nachschlagen und suchen ----------
    const OFF_SITES = { food: ['Open Food Facts', 'https://world.openfoodfacts.org'], beauty: ['Open Beauty Facts', 'https://world.openbeautyfacts.org'], petfood: ['Open Pet Food Facts', 'https://world.openpetfoodfacts.org'], product: ['Open Products Facts', 'https://world.openproductsfacts.org'] };
    const ANALYSIS = { vegan: 'vegan', 'non-vegan': 'nicht vegan', 'maybe-vegan': 'eventuell vegan', vegetarian: 'vegetarisch', 'non-vegetarian': 'nicht vegetarisch', 'maybe-vegetarian': 'eventuell vegetarisch',
        'palm-oil-free': 'ohne Palmöl', 'palm-oil': 'mit Palmöl', 'may-contain-palm-oil': 'eventuell mit Palmöl' };
    const NOVA = [, 'Unverarbeitet oder kaum verarbeitet', 'Verarbeitete Küchenzutat', 'Verarbeitetes Lebensmittel', 'Stark verarbeitetes Lebensmittel'];
    const LEVEL_NAME = { fat: 'Fett', 'saturated-fat': 'Gesättigte Fettsäuren', sugars: 'Zucker', salt: 'Salz' };
    const LEVEL = { low: 'wenig', moderate: 'mittel', high: 'viel' };
    const DDC = { B: 'Belletristik', K: 'Kinder- und Jugendliteratur', S: 'Schulbücher' };
    const BADTEXT = 'Der Zutatentext ist beim Anbieter schlecht erkannt – bitte auf der Packung lesen.';
    const dnbSearch = n => 'https://portal.dnb.de/opac.htm?method=simpleSearch&query=num%3D' + encodeURIComponent(n);
    const list = v => Array.isArray(v) ? v : [];
    const num = v => v.toLocaleString('de-DE', { maximumFractionDigits: v < 1 ? 3 : 2 });
    const grade = g => g === 'a-plus' ? 'A+' : g.toUpperCase();
    const link = (href, label) => h('a', { href, rel: 'noreferrer noopener', target: '_blank' }, label);
    async function api(params) {
        try {
            const r = await fetch('links.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new URLSearchParams(params) });
            return await r.json();
        } catch (e) { return null; }
    }
    const failed = j => warn(j && j.error ? j.error : 'Das Nachschlagen hat nicht geklappt. Bitte später noch einmal versuchen.');

    // ---------- Produktbilder (nur über unseren Server) ----------
    const images = new Map();   // Nummer|Art → Objekt-Adresse
    async function image(number, kind, alt) {
        const key = number + '|' + kind;
        let url = images.get(key);
        if (!url) {
            try {
                const r = await fetch('links.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'article_img', kind, number }) });
                if (!r.ok || !(r.headers.get('content-type') || '').startsWith('image/')) return null;
                url = URL.createObjectURL(await r.blob());
            } catch (e) { return null; }
            images.set(key, url);
            if (images.size > 30) { const [k, u] = images.entries().next().value; images.delete(k); URL.revokeObjectURL(u); }
        }
        return h('img', { src: url, alt, class: 'gl-shot' });
    }
    /** Knopf, der das Bild erst auf Klick holt */
    function imageButton(number, kind, label, alt) {
        const box = h('div', { class: 'gl-shotbox' });
        const btn = h('button', { type: 'button', class: 'btn btn-sm', onclick: async () => {
            btn.disabled = true;
            const img = await image(number, kind, alt);
            if (img) { btn.hidden = true; box.append(img); } else { btn.disabled = false; A.say('Das Bild ist gerade nicht verfügbar.'); }
        } }, label);
        box.append(btn);
        return box;
    }

    function lookupBlock(art, my, plain) {
        const number = art.gtin13 || art.number, kind = art.lookup;
        const res = h('div', { class: 'gl-body', 'aria-live': 'polite' });
        const btn = h('button', { type: 'button', class: 'btn btn-gold', onclick: () => go() }, 'Artikel nachschlagen');
        async function go() {
            btn.disabled = true;
            res.replaceChildren(h('p', { class: 'gl-note' }, 'Wird nachgeschlagen …'));
            const j = await api({ action: 'article', kind, number });
            if (my !== shown) return;
            btn.disabled = false;
            if (!j || !j.ok) { res.replaceChildren(failed(j)); return; }
            btn.hidden = true;
            res.replaceChildren(...view(kind, number, j));
            if (j.found) plain.hidden = true;   // „Kopieren“ steht jetzt oben beim Ergebnis, mit den Grundangaben
        }
        const note = h('p', { class: 'gl-note' }, 'Beim Nachschlagen geht nur die Nummer an unseren Server, der sie beim Anbieter abfragt.');
        const always = A.checkbox('Immer nachschlagen (merken)', store.get('glAlwaysLookup', false) === true, on => { store.set('glAlwaysLookup', on); if (on && !btn.hidden && !btn.disabled) go(); });
        if (store.get('glAlwaysLookup', false) === true) setTimeout(go);
        return h('div', { class: 'gl-body' }, h('div', { class: 'gl-row' }, btn), always, note, res);
    }
    const view = (kind, number, j) => !j.found || !j.data ? missing(number, kind) : (kind === 'isbn' ? book(j.data, number) : product(number, j.data));
    function missing(number, kind) {
        const links = kind === 'isbn' ? [ext(dnbSearch(number), 'Bei der Deutschen Nationalbibliothek suchen')]
            : Object.values(OFF_SITES).map(([name, base]) => ext(base + '/product/' + number, name));
        return [h('p', {}, 'Zu dieser Nummer ist nichts eingetragen.'), h('p', { class: 'gl-url' }, fixed('span', {}, number)),
            h('p', { class: 'gl-note' }, kind === 'isbn' ? 'Zum Nachschlagen:' : 'Zum Nachschlagen oder Eintragen:'), h('div', { class: 'gl-row' }, links)];
    }

    /** Ergebnis aus einer Trefferliste öffnen; „Zurück“ stellt die Liste unverändert wieder her */
    async function openHit(render) {
        const saved = [...out.childNodes], my = ++shown;
        const back = h('div', { class: 'gl-row' }, h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { shown = my - 1; out.replaceChildren(...saved); } }, 'Zurück zu den Treffern'));
        out.replaceChildren(back, h('p', { class: 'gl-note' }, 'Wird nachgeschlagen …'));
        const nodes = await render();
        if (my === shown) out.replaceChildren(back, ...nodes);
    }
    const openProduct = number => openHit(async () => {
        const j = await api({ action: 'article', kind: 'product', number });
        return !j || !j.ok ? [failed(j)] : view('product', number, j);
    });
    const hitList = (hits, open) => h('ul', { class: 'gl-list gl-hits' }, hits.map(x => h('li', {}, h('button', { type: 'button', class: 'btn gl-hit', onclick: () => open(x) },
        fixed('strong', {}, x.name || x.title || x.number), fixed('span', {}, [x.brand || x.author, x.quantity || x.year, x.edition, x.nutriscore ? 'Nutri-Score ' + grade(x.nutriscore) : ''].filter(Boolean).join(' · '))))));

    // ---------- Produkt ----------
    const part = (title, ...kids) => { const k = kids.flat().filter(Boolean); return k.length ? h('section', { class: 'gl-part' }, h('h4', {}, title), k) : null; };
    const chips = v => v.length ? h('ul', { class: 'gl-chips' }, v.map(x => h('li', { 'data-no-i18n': true }, x))) : null;
    const labelled = (label, node) => node ? h('div', {}, h('p', { class: 'gl-sub' }, label), node) : null;
    function nutriTable(rows, per, caption) {
        if (!rows.length) return null;
        const unit = per === '100ml' ? 'je 100 ml' : 'je 100 g';
        const cols = [['a', unit], ['b', 'je Portion'], ['c', 'zubereitet ' + unit], ['d', 'zubereitet je Portion']].filter(([k]) => rows.some(r => typeof r[k] === 'number'));
        return h('div', { class: 'gl-scroll', tabindex: '0', role: 'group', 'aria-label': caption }, h('table', { class: 'gl-nutri' },
            h('thead', {}, h('tr', {}, h('th', { scope: 'col' }, caption), cols.map(([, t]) => h('th', { scope: 'col' }, t)))),
            h('tbody', {}, rows.map(r => h('tr', {}, h('th', { scope: 'row' }, r.l), cols.map(([k]) => fixed('td', {}, typeof r[k] === 'number' ? num(r[k]) + ' ' + r.u : '–')))))));
    }
    function basics(number, d) {
        return [['Name', d.name], ['Marke', d.brand], ['Menge', d.quantity], ['Nummer', number], ['Nutri-Score', d.nutriscore ? grade(d.nutriscore) : ''], ['Green-Score', d.ecoscore ? grade(d.ecoscore) : ''],
            ['NOVA', d.nova ? String(d.nova) : ''], ['Allergene', list(d.allergens).join(', ')]].filter(r => r[1]).map(([k, v]) => k + ': ' + v).join('\n');
    }
    function product(number, d) {
        const [site, base] = OFF_SITES[d.type] || OFF_SITES.food;
        const beauty = d.type === 'beauty', has = k => list(d.images).includes(k);
        const thumb = h('div', { class: 'gl-thumb' });
        if (has('front')) image(number, 'front', 'Produktbild von vorne').then(img => { if (img) thumb.append(img); else thumb.remove(); });
        const score = (cls, text) => h('li', { class: cls, 'data-no-i18n': true }, text);
        const scores = [d.nutriscore ? score('g-' + d.nutriscore, 'Nutri-Score ' + grade(d.nutriscore)) : null, d.ecoscore ? score('g-' + d.ecoscore[0], 'Green-Score ' + grade(d.ecoscore)) : null,
            d.nova ? score('', 'NOVA ' + d.nova) : null].filter(Boolean);
        const head = h('div', { class: 'gl-prod' }, has('front') ? thumb : null, h('div', { class: 'gl-prodtext' },
            d.name ? fixed('h3', {}, d.name) : h('h3', {}, 'Produkt'),
            d.brand || d.quantity ? fixed('p', {}, [d.brand, d.quantity].filter(Boolean).join(' · ')) : null,
            d.generic && d.generic !== d.name ? fixed('p', { class: 'gl-note' }, d.generic) : null,
            scores.length ? h('ul', { class: 'gl-chips gl-scores' }, scores) : null));

        // Zutaten und Allergene
        let ingredients = null;
        if (d.ingredients) {
            const text = fixed('p', { class: 'gl-text' }, d.ingredients);
            ingredients = d.unreadable ? [warn(BADTEXT), h('details', { class: 'gl-more' }, h('summary', {}, 'Erkannten Text trotzdem zeigen'), text)]
                : labelled(beauty ? 'Inhaltsstoffe (INCI)' : 'Zutaten', text);
        }
        const allergy = rows([['Allergene', list(d.allergens).join(', ')], ['Kann Spuren enthalten', list(d.traces).join(', ')]]);
        const noAllergens = d.type === 'food' && !list(d.allergens).length ? h('p', { class: 'gl-note' }, 'Keine Allergene eingetragen – das heißt nicht, dass keine enthalten sind.') : null;
        const badAllergens = d.unreadable && list(d.allergens).length ? h('p', { class: 'gl-note' }, 'Die Allergenangaben können unvollständig sein.') : null;

        // Ernährung
        const analysis = list(d.analysis).filter(a => ANALYSIS[a]);
        const levels = list(d.levels).filter(([k, l]) => LEVEL_NAME[k] && LEVEL[l]);
        const nutrition = list(d.nutrition), main = nutrition.filter(r => r.m), more = nutrition.filter(r => !r.m);

        const pao = d.pao ? h('span', {}, fixed('span', {}, d.pao + ' '), h('span', {}, 'Monate')) : null;
        const word = w => w ? h('span', w[1] ? {} : { 'data-no-i18n': true }, w[0]) : null;
        const packs = list(d.packaging).filter(x => x && x.f);
        const packaging = packs.length ? h('ul', { class: 'gl-packs' }, packs.map(x => h('li', {}, word(x.f), x.m ? [': ', word(x.m)] : null, list(x.w).length ? ' – ' : null, list(x.w).flatMap((w, i) => [i ? ', ' : null, word(w)])))) : null;
        const origin = rows([['Herkunft', d.origins], ['Herstellungsort', d.made_in], ['Verpackung', packaging], ['Recycling-Hinweis', d.recycling],
            ['Verkauft in', list(d.countries).join(', ')], ['Läden', d.stores]]);

        const similar = h('div', { class: 'gl-body', 'aria-live': 'polite' });
        const simBtn = d.category && ['b', 'c', 'd', 'e'].includes(d.nutriscore) ? h('button', { type: 'button', class: 'btn btn-sm', onclick: async () => {
            simBtn.disabled = true;
            similar.replaceChildren(h('p', { class: 'gl-note' }, 'Wird gesucht …'));
            const j = await api({ action: 'article_similar', number });
            simBtn.disabled = false;
            if (!j || !j.ok) { similar.replaceChildren(failed(j)); return; }
            simBtn.hidden = true;
            similar.replaceChildren(h('h4', {}, 'Ähnliche mit besserem Nutri-Score'), list(j.hits).length ? hitList(j.hits, x => openProduct(x.number)) : h('p', { class: 'gl-note' }, 'Nichts Passendes gefunden.'));
        } }, 'Ähnliche mit besserem Nutri-Score') : null;

        const done = typeof d.completeness === 'number' ? d.completeness + ' %' : '';
        const changed = d.modified ? new Date(d.modified * 1000).toLocaleDateString('de-DE') : '';
        return [head,
            h('div', { class: 'gl-row' }, copyBtn(basics(number, d)), compareBtn(number, d), simBtn),
            similar,
            part(beauty ? 'Inhaltsstoffe' : 'Zutaten und Allergene', ingredients, has('ingredients') ? imageButton(number, 'ingredients', 'Zutatenbild anzeigen', 'Foto der Zutatenliste') : null,
                list(d.allergens).length || list(d.traces).length ? allergy : null, badAllergens, noAllergens),
            part('Einordnung',
                chips(list(d.categories)) && labelled('Kategorie', chips(list(d.categories))),
                chips(list(d.labels)) && labelled('Siegel und Angaben', chips(list(d.labels))),
                analysis.length ? labelled('Ernährung (aus den Zutaten berechnet)', h('ul', { class: 'gl-chips' }, analysis.map(a => h('li', {}, ANALYSIS[a])))) : null,
                levels.length ? labelled('Nährwert-Ampel', h('ul', { class: 'gl-levels' }, levels.map(([k, l]) => h('li', { class: 'l-' + l }, h('span', {}, LEVEL_NAME[k]), ': ', h('strong', {}, LEVEL[l]))))) : null,
                d.nova ? h('p', { class: 'gl-note' }, fixed('span', {}, 'NOVA ' + d.nova + ': '), h('span', {}, NOVA[d.nova])) : null,
                chips(list(d.additives)) && labelled('Zusatzstoffe', chips(list(d.additives))),
                d.sweeteners ? rows([['Süßstoffe erkannt', String(d.sweeteners)]]) : null),
            part('Nährwerte', d.serving ? rows([['Portion', d.serving]]) : null, nutriTable(main, d.per, 'Nährwerte'),
                more.length ? h('details', { class: 'gl-more' }, h('summary', {}, 'Mehr Nährwerte'), nutriTable(more, d.per, 'Weitere Nährstoffe')) : null,
                has('nutrition') ? imageButton(number, 'nutrition', 'Nährwertbild anzeigen', 'Foto der Nährwerttabelle') : null),
            pao ? part('Haltbarkeit', rows([['Haltbar nach dem Öffnen', pao]])) : null,
            origin.childElementCount ? h('details', { class: 'gl-more gl-part' }, h('summary', {}, 'Herkunft und Verpackung'), origin) : null,
            rows([['Angaben vollständig zu', done], ['Zuletzt geändert', changed]]),
            warn('Angaben von Freiwilligen – bitte auf der Packung prüfen, besonders bei Allergenen.'),
            h('p', { class: 'gl-note' }, h('span', {}, 'Quelle:'), ' ', fixed('a', { href: base + '/product/' + number, rel: 'noreferrer noopener', target: '_blank' }, site), ' · ',
                link('https://opendatacommons.org/licenses/odbl/1-0/', 'Open Database License (ODbL)')),
            list(d.images).length ? h('p', { class: 'gl-note' }, h('span', {}, 'Bilder:'), ' ', link('https://creativecommons.org/licenses/by-sa/3.0/', 'CC BY-SA')) : null].filter(Boolean);
    }

    // ---------- Buch ----------
    function book(d, number) {
        const isbn = d.isbn || number || '';
        const ddc = list(d.ddc).map(v => DDC[v] || v).join(', ');
        const basic = [['Titel', d.title], ['Autor', d.author], ['Verlag', d.publisher], ['Jahr', d.year], ['ISBN', isbn]].filter(r => r[1]).map(([k, v]) => k + ': ' + v).join('\n');
        const editions = h('div', { class: 'gl-body', 'aria-live': 'polite' });
        const edBtn = h('button', { type: 'button', class: 'btn btn-sm', onclick: async () => {
            edBtn.disabled = true;
            editions.replaceChildren(h('p', { class: 'gl-note' }, 'Wird gesucht …'));
            const q = (String(d.title).split(' : ')[0] + ' ' + String(d.author).split(',')[0]).trim().slice(0, 80);
            const j = await api({ action: 'article_search', kind: 'book', q });
            edBtn.disabled = false;
            if (!j || !j.ok) { editions.replaceChildren(failed(j)); return; }
            edBtn.hidden = true;
            const others = list(j.hits).filter(x => x.id !== d.id);
            editions.replaceChildren(h('h4', {}, 'Andere Ausgaben'), others.length ? hitList(others, x => openHit(async () => book(x))) : h('p', { class: 'gl-note' }, 'Keine weiteren Ausgaben gefunden.'));
        } }, 'Andere Ausgaben suchen');
        return [h('div', { class: 'gl-prodtext' }, d.title ? fixed('h3', {}, d.title) : h('h3', {}, 'Buch'), d.author ? fixed('p', {}, d.author) : null),
            h('div', { class: 'gl-row' }, copyBtn(basic), d.title ? edBtn : null, ext(d.id ? 'https://d-nb.info/' + d.id : dnbSearch(isbn), 'Im Katalog der DNB ansehen')),
            editions,
            part('Ausgabe', rows([['Verlag', d.publisher], ['Erscheinungsort', d.place], ['Jahr', d.year], ['Ausgabe', d.edition], ['Reihe', list(d.series).join('; ')], ['Umfang', d.extent],
                ['Sprache', d.language], ['Übersetzt aus', d.translated_from], ['Mitwirkende', list(d.contributors).join('; ')], ['ISBN', isbn], ['ISSN', d.issn], ['ISMN', d.ismn]])),
            part('Inhalt', d.description ? fixed('p', { class: 'gl-text' }, d.description) : null,
                list(d.subjects).length ? labelled('Schlagwörter', chips(d.subjects)) : null, ddc ? rows([['Sachgruppe (DDC)', ddc]]) : null,
                list(d.links).length ? h('div', { class: 'gl-row' }, d.links.map(l => ext(l.url, l.label))) : null),
            list(d.editions).length ? part('Auch erschienen als', h('div', { class: 'gl-row' }, d.editions.map(n => h('button', { type: 'button', class: 'btn btn-sm', 'data-no-i18n': true, onclick: () => openHit(async () => {
                const j = await api({ action: 'article', kind: 'isbn', number: n });
                return !j || !j.ok ? [failed(j)] : view('isbn', n, j);
            }) }, 'ISBN ' + n)))) : null,
            h('p', { class: 'gl-note' }, 'Quelle: Deutsche Nationalbibliothek (Metadaten unter CC0).')].filter(Boolean);
    }

    // ---------- Vergleich (nur in diesem Browser, nichts wird gespeichert) ----------
    const compared = [], compareCard = document.getElementById('gl-scan-compare'), compareBox = document.getElementById('gl-scan-compare-body');
    function compareBtn(number, d) {
        const btn = h('button', { type: 'button', class: 'btn btn-sm', onclick: () => {
            if (!compared.some(x => x.number === number)) {
                if (compared.length >= 4) { A.say('Es passen höchstens 4 Produkte in den Vergleich.'); return; }
                compared.push({ number, d });
                renderCompare();
            }
            A.say('Zum Vergleich hinzugefügt.');
        } }, 'Zum Vergleich');
        return btn;
    }
    function renderCompare() {
        if (!compareCard) return;
        compareCard.hidden = !compared.length;
        if (!compared.length) { compareBox.replaceChildren(); return; }
        const labels = new Map();
        compared.forEach(({ d }) => list(d.nutrition).filter(r => r.m).forEach(r => labels.set(r.l + '|' + r.u, r)));
        const line = (label, cell) => h('tr', {}, h('th', { scope: 'row' }, label), compared.map(({ d }) => cell(d)));
        const text = (label, value) => compared.some(({ d }) => value(d)) ? line(label, d => fixed('td', {}, value(d) || '–')) : null;
        compareBox.replaceChildren(
            h('div', { class: 'gl-scroll', tabindex: '0', role: 'group', 'aria-label': 'Vergleich' }, h('table', { class: 'gl-nutri gl-compare' },
                h('thead', {}, h('tr', {}, h('th', { scope: 'col' }, 'Produkt'), compared.map((x, i) => h('th', { scope: 'col' }, fixed('span', {}, x.d.name || x.number),
                    h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { compared.splice(i, 1); renderCompare(); } }, 'Entfernen'))))),
                h('tbody', {}, [text('Marke', d => d.brand), text('Menge', d => d.quantity), text('Nutri-Score', d => d.nutriscore ? grade(d.nutriscore) : ''),
                    text('Green-Score', d => d.ecoscore ? grade(d.ecoscore) : ''), text('NOVA', d => d.nova ? String(d.nova) : ''),
                    line('Werte bezogen auf', d => fixed('td', {}, d.per === '100ml' ? '100 ml' : '100 g')),
                    ...[...labels.values()].map(r => line(r.l, d => { const v = list(d.nutrition).find(x => x.l === r.l && x.u === r.u); return fixed('td', {}, v && typeof v.a === 'number' ? num(v.a) + ' ' + r.u : '–'); }))].filter(Boolean)))),
            h('div', { class: 'gl-row' }, h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { compared.length = 0; renderCompare(); } }, 'Vergleich leeren')));
    }

    // ---------- Suche nach Name oder Titel (nur auf Klick bzw. Enter) ----------
    function searchForm() {
        const kind = h('select', {}, h('option', { value: 'product' }, 'Produkt'), h('option', { value: 'book' }, 'Buch'));
        const term = h('input', { type: 'search', minlength: 3, maxlength: 80, required: true, autocomplete: 'off', enterkeyhint: 'search' });
        const btn = h('button', { type: 'submit', class: 'btn' }, 'Suchen');
        const form = h('form', { class: 'gl-body gl-search', onsubmit: async e => {
            e.preventDefault();
            const q = term.value.trim(), k = kind.value;
            if (q.length < 3) { A.say('Bitte 3 bis 80 Zeichen eingeben.'); return; }
            stop();
            const my = ++shown;
            btn.disabled = true;
            out.replaceChildren(h('p', { class: 'gl-note' }, 'Wird gesucht …'));
            const j = await api({ action: 'article_search', kind: k, q });
            btn.disabled = false;
            if (my !== shown) return;
            if (!j || !j.ok) { out.replaceChildren(failed(j)); return; }
            const hits = list(j.hits);
            out.replaceChildren(h('h3', {}, 'Treffer'), hits.length ? hitList(hits, k === 'book' ? x => openHit(async () => book(x)) : x => openProduct(x.number)) : h('p', { class: 'gl-note' }, 'Nichts gefunden.'),
                h('p', { class: 'gl-note' }, k === 'book' ? 'Quelle: Deutsche Nationalbibliothek (Metadaten unter CC0).' : 'Quelle: Open Food Facts (Open Database License).'));
        } }, A.field('Nach Name oder Titel suchen', term), A.field('Gesucht wird', kind), h('div', { class: 'gl-row' }, btn),
            h('p', { class: 'gl-note' }, 'Der Suchbegriff geht an unseren Server, der beim Anbieter sucht. Er wird nicht mit dir gespeichert.'));
        term.id = 'gl-scan-term'; kind.id = 'gl-scan-kind';
        form.querySelectorAll('label')[0].htmlFor = term.id; form.querySelectorAll('label')[1].htmlFor = kind.id;
        return form;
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
        h('p', { class: 'gl-note' }, 'QR, EAN, UPC, Code 128, Code 39, ITF, Data Matrix, Aztec und PDF417. Die Bilder bleiben in deinem Browser, nichts wird automatisch geöffnet.'),
        searchForm());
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
