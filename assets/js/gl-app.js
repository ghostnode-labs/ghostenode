/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks – QR-Code-Generator (links.php): Oberfläche. Alles geschieht im Browser, nichts wird gesendet. Eigene Umsetzung. */
(function () {
    'use strict';
    const root = document.getElementById('gl-gen');
    if (!root || !window.QR || !window.GLRender || !window.GLContent || !window.GLDecode || !window.GLExport) return;
    const C = window.GLContent, R = window.GLRender, D = window.GLDecode, X = window.GLExport;
    C.setSite(root.dataset.site || location.origin);

    const $ = (s, el) => (el || document).querySelector(s);
    /** DOM ohne innerHTML: h('div', {class:'x'}, kind, 'Text') */
    const h = (tag, attrs, ...kids) => {
        const e = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs || {})) {
            if (v === false || v === null || v === undefined) continue;
            if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
            else if (k === 'value' || k === 'checked') e[k] = v;
            else e.setAttribute(k, v === true ? '' : v);
        }
        for (const c of kids.flat()) if (c !== null && c !== undefined && c !== false) e.append(c);
        return e;
    };
    const store = {
        get(k, d) { try { const v = JSON.parse(localStorage.getItem(k)); return v === null ? d : v; } catch (e) { return d; } },
        set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* voll oder gesperrt */ } }
    };
    const status = $('#gl-msg');
    const say = t => { if (status) status.textContent = t; };

    const PRESETS = [
        ['Schwarzweiß Druck', { ecc: 'M', fg: '#000000', bg: '#ffffff' }],
        ['GhostNode Cyan/Gold', { ecc: 'Q', fg: '#06606b', fg2: '#0b2a3a', grad: 'linear', bg: '#ffffff', dots: 'rounded', eyeOuter: 'rounded', eyeInner: 'rounded', eyeColor: '#0b2a3a', eyeInnerColor: '#7a5200', frame: true, frameColor: '#06606b', frameTextColor: '#ffffff' }],
        ['GhostNode Nacht', { ecc: 'Q', fg: '#040609', bg: '#f3c262', dots: 'fluid', eyeOuter: 'rounded', eyeInner: 'circle', frame: true, frameColor: '#040609', frameTextColor: '#38d5e6' }],
        ['Warm', { ecc: 'Q', fg: '#141413', bg: '#faf9f5', dots: 'rounded', eyeOuter: 'rounded', eyeInner: 'rounded', eyeColor: '#8f3f22', eyeInnerColor: '#141413' }],
        ['Neon', { ecc: 'Q', fg: '#5b0a91', fg2: '#a1005c', grad: 'linear', angle: 135, bg: '#ffffff', dots: 'dots', eyeOuter: 'rounded', eyeInner: 'circle' }],
        ['Wolf', { ecc: 'H', fg: '#121c2a', bg: '#ffffff', dots: 'fluid', eyeOuter: 'rounded', eyeInner: 'circle', logo: 'wolf', logoSize: 0.22 }],
        ['Waldgrün', { ecc: 'M', fg: '#1f4d2b', fg2: '#2f5d1a', grad: 'radial', bg: '#f6fbf4', dots: 'rounded', eyeOuter: 'rounded', eyeInner: 'circle' }],
        ['Raute Blau', { ecc: 'Q', fg: '#102a6b', bg: '#ffffff', dots: 'diamond', eyeOuter: 'square', eyeInner: 'square' }],
        ['Aushang mit Rahmen', { ecc: 'Q', fg: '#000000', bg: '#ffffff', frame: true, frameColor: '#000000', frameTextColor: '#ffffff', frameText: 'SCAN MICH' }]
    ];
    const SERVICE_IMAGES = [['ghostdrop', 'GhostDrop'], ['ghostsocials', 'GhostSocials'], ['ghostpictures', 'GhostPictures'], ['ghostchat', 'GhostChat'], ['ghostcloud', 'GhostCloud'], ['ghostgames', 'GhostGames'], ['ghostmovie', 'GhostMovie'], ['poster', 'Poster'], ['kalender', 'Termine'], ['nexus', 'VRC Nexus']];

    const state = { type: 'link', data: {}, style: R.sanitize(store.get('glStyle', {})), format: 'png', size: 1024, distance: 1 };
    const imgs = { logo: null, custom: null, bg: null };
    const undoStack = [];
    let last = { scene: null, payload: '', error: '' };

    // ---------- Bilder ----------
    const cache = {};
    /** Bild laden und auf ein eigenes Canvas zeichnen (EXIF und alles andere fällt dabei weg) */
    function raster(src, max) {
        return new Promise((res, rej) => {
            const i = new Image();
            i.onload = () => {
                const w = i.naturalWidth || max, hh = i.naturalHeight || max, k = Math.min(1, max / Math.max(w, hh));
                const c = h('canvas', {});
                c.width = Math.max(1, Math.round(w * k)); c.height = Math.max(1, Math.round(hh * k));
                c.getContext('2d').drawImage(i, 0, 0, c.width, c.height);
                res(c);
            };
            i.onerror = () => rej(new Error('Bild konnte nicht gelesen werden.'));
            i.src = src;
        });
    }
    async function logoImage(st) {
        if (st.logo === 'none') return null;
        if (st.logo === 'custom') return imgs.custom;
        const src = st.logo === 'wolf' ? 'assets/img/brand/wolf-256.png' : 'assets/img/pages/' + (st.logo === 'service' ? st.logoService : 'startseite') + '.svg';
        if (!cache[src]) cache[src] = await raster(src, 256).catch(() => null);
        return cache[src];
    }
    /** Datei des Nutzers: nur Rastergrafik (PNG, JPEG, WebP, GIF), am Inhalt geprüft – nie SVG */
    async function userImage(file, max) {
        if (!file) return null;
        if (file.size > 8 * 1024 * 1024) throw new Error('Das Bild ist größer als 8 MB.');
        const b = new Uint8Array(await file.slice(0, 12).arrayBuffer());
        const sig = String.fromCharCode(...b);
        const ok = (b[0] === 0x89 && sig.slice(1, 4) === 'PNG') || (b[0] === 0xff && b[1] === 0xd8) || (sig.slice(0, 4) === 'RIFF' && sig.slice(8, 12) === 'WEBP') || sig.slice(0, 4) === 'GIF8';
        if (!ok) throw new Error('Nur PNG, JPEG, WebP oder GIF – keine SVG-Dateien.');
        const url = URL.createObjectURL(file);
        try { return await raster(url, max || 1024); } finally { URL.revokeObjectURL(url); }
    }

    // ---------- Bauen ----------
    const matrix = (payload, st) => window.QR.encode(payload, { ecc: st.logo !== 'none' ? 'H' : st.ecc });
    async function sceneFor(payload, style) {
        const st = R.sanitize(style);
        const t = C.TYPES[state.type];
        if (t && t.ecc && st.logo === 'none') st.ecc = t.ecc;
        return R.scene(matrix(payload, st), st, { logoImg: await logoImage(st), bgImg: imgs.bg });
    }

    // ---------- Lesbarkeit ----------
    const lum = c => [1, 3, 5].map(i => parseInt(c.slice(i, i + 2), 16) / 255).map(v => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
    const contrast = (a, b) => (Math.max(lum(a), lum(b)) + 0.05) / (Math.min(lum(a), lum(b)) + 0.05);
    function check(sc, payload, outPx) {
        const st = sc.opt, red = [], yellow = [];
        const colors = [st.fg, st.grad !== 'none' ? st.fg2 : null, st.eyeColor || null, st.eyeInnerColor || null].filter(Boolean);
        const low = Math.min(...colors.map(c => contrast(c, st.bg)));
        if (low < 3) red.push('Zu wenig Kontrast zwischen Vorder- und Hintergrund.');
        else if (low < 4.5) yellow.push('Der Kontrast ist knapp.');
        if (colors.some(c => lum(c) > lum(st.bg))) red.push('Helle Muster auf dunklem Grund lesen viele Kameras nicht.');
        if (st.margin < 2) red.push('Die Ruhezone fehlt fast ganz – mindestens 4 Module sind vorgeschrieben.');
        else if (st.margin < 4) yellow.push('Die Ruhezone ist kleiner als 4 Module.');
        if (outPx / sc.w < 3) yellow.push('Bei dieser Ausgabegröße sind die Module sehr klein.');
        if (st.transparent) yellow.push('Transparenter Hintergrund: nur auf hellen, ruhigen Flächen verwenden.');
        if (st.logo !== 'none' && st.logoSize > 0.24) yellow.push('Das Logo ist recht groß.');
        // mit zwei fremden Lesern gemessen (zxing-cpp, OpenCV): Blatt/Kreis fallen auf schlechten Fotos öfter aus, runde Ecken nur bei älteren Lesern
        const note = [];
        if (st.eyeOuter === 'leaf' || st.eyeOuter === 'circle') yellow.push('Diese Eckform lesen ältere Scanner-Apps nicht immer – für Druck lieber eckig.');
        else if (st.eyeOuter !== 'square') note.push('Für ältere Scanner-Apps und große Drucke sind eckige Ecken am sichersten.');
        const c = h('canvas', {});
        R.draw(c, sc, Math.round(sc.w * 7));
        const ctx = c.getContext('2d');
        if (st.transparent) { ctx.globalCompositeOperation = 'destination-over'; ctx.fillStyle = st.bg; ctx.fillRect(0, 0, c.width, c.height); }
        const got = D.decode(ctx.getImageData(0, 0, c.width, c.height), window.QR.tables);
        if (!got || got.text !== payload) red.push('Die Prüfung konnte den Code nicht zurücklesen.');
        else if (got.used > 0.6) yellow.push('Die Fehlerkorrektur ist fast ausgeschöpft.');
        return { level: red.length ? 'red' : yellow.length ? 'yellow' : 'green', reasons: red.concat(yellow, note) };
    }

    // ---------- Vorschau ----------
    const canvas = $('#gl-canvas'), lamp = $('#gl-lamp'), why = $('#gl-why'), dl = $('#gl-download');
    let timer = 0, seq = 0;
    function schedule() { clearTimeout(timer); timer = setTimeout(refresh, 120); }
    async function refresh() {
        const my = ++seq;
        const data = state.data[state.type] || {};
        let payload;
        try { payload = C.build(state.type, data); } catch (e) { fail(e.message); return; }
        let sc;
        try { sc = await sceneFor(payload, state.style); } catch (e) { fail(e.message); return; }
        if (my !== seq) return;
        last = { scene: sc, payload, error: '' };
        R.draw(canvas, sc, 640);
        canvas.hidden = false; $('#gl-empty').hidden = true; dl.disabled = false;
        const res = check(sc, payload, state.size);
        lamp.dataset.level = res.level;
        lamp.textContent = { green: 'Gut lesbar', yellow: 'Mit Vorbehalt lesbar', red: 'Schlecht lesbar' }[res.level];
        why.replaceChildren(...(res.reasons.length ? res.reasons : ['Kontrast, Ruhezone und Rücklese-Prüfung sind in Ordnung.']).map(t => h('li', {}, t)));
        $('#gl-fix').hidden = res.level === 'green';
        sizeHint(sc);
    }
    function fail(msg) {
        last = { scene: null, payload: '', error: msg };
        canvas.hidden = true; $('#gl-empty').hidden = false; $('#gl-empty').textContent = msg; dl.disabled = true;
        lamp.dataset.level = 'off'; lamp.textContent = 'Noch kein Code'; why.replaceChildren(); $('#gl-fix').hidden = true;
    }
    function sizeHint(sc) {
        const cm = Math.max(2, state.distance * 10, sc.modules * 0.04 * (sc.w / sc.modules));
        $('#gl-size-hint').textContent = 'Empfohlen: mindestens ' + (Math.ceil(cm * 2) / 2).toLocaleString('de-DE') + ' cm Kantenlänge bei ' + state.distance.toLocaleString('de-DE') + ' m Scan-Abstand (Faustregel Abstand : Größe = 10 : 1).';
    }

    // ---------- Rückgängig / Änderungen ----------
    let lastSnap = JSON.stringify({ type: state.type, data: state.data, style: state.style }), snapTimer = 0;
    function changed() {
        store.set('glStyle', state.style);
        clearTimeout(snapTimer);
        snapTimer = setTimeout(() => {
            const now = JSON.stringify({ type: state.type, data: state.data, style: state.style });
            if (now !== lastSnap) { undoStack.push(lastSnap); if (undoStack.length > 50) undoStack.shift(); lastSnap = now; $('#gl-undo').disabled = false; }
        }, 300);
        schedule();
    }
    function restore(json) { const s = JSON.parse(json); state.type = s.type; state.data = s.data; state.style = R.sanitize(s.style); lastSnap = json; renderContent(); renderStyle(); schedule(); }

    // ---------- Formular: Inhalt ----------
    let uid = 0;
    function field(label, input) { const id = 'glf' + (++uid); input.id = id; return h('div', { class: 'gl-f' }, h('label', { for: id }, label), input); }
    function checkbox(label, on, fn) { return h('label', { class: 'gl-check' }, h('input', { type: 'checkbox', checked: on, onchange: e => fn(e.target.checked) }), ' ', label); }
    function select(options, value, fn) { const s = h('select', { onchange: e => fn(e.target.value) }, options.map(([v, t]) => h('option', { value: v }, t))); s.value = value; return s; }

    function renderContent() {
        const box = $('#gl-content');
        const typeSel = select(Object.entries(C.TYPES).map(([k, t]) => [k, t.name]), state.type, v => { state.type = v; renderContent(); changed(); });
        const t = C.TYPES[state.type];
        const data = state.data[state.type] || (state.data[state.type] = {});
        const nodes = [field('Art des Inhalts', typeSel)];
        for (const [name, label, kind, opt] of t.fields) {
            const o = opt || {}, set = v => { data[name] = v; changed(); };
            if (data[name] === undefined && o.value) data[name] = o.value;
            if (kind === 'check') { nodes.push(checkbox(label, !!data[name], set)); continue; }
            if (kind === 'select') { if (data[name] === undefined) data[name] = o.options[0][0]; nodes.push(field(label, select(o.options, data[name], set))); continue; }
            const attrs = { value: data[name] || '', maxlength: o.max || 2000, placeholder: o.placeholder, autocomplete: 'off', spellcheck: 'false', oninput: e => set(e.target.value) };
            const input = kind === 'area' ? h('textarea', { ...attrs, rows: 4 }) : h('input', { ...attrs, type: kind === 'datetime' ? 'datetime-local' : kind === 'password' ? 'password' : 'text', inputmode: kind === 'url' ? 'url' : null });
            nodes.push(field(label, input));
            if (kind === 'password') nodes.push(checkbox('Passwort anzeigen', false, on => { input.type = on ? 'text' : 'password'; }));
        }
        if (state.type === 'short') nodes.push(h('p', { class: 'gl-note' }, 'Das Ziel eines Kurzlinks kannst du später ändern – der gedruckte Code bleibt gültig. Aushang-Kennungen zählen nur, wenn du sie beim Link unter „Meine Links“ eingetragen hast.'));
        if (t.sensitive) nodes.push(h('p', { class: 'gl-note' }, 'Diese Angaben kommen nie in den Verlauf.'));
        box.replaceChildren(...nodes);
    }

    // ---------- Formular: Aussehen ----------
    const NAMES = { square: 'Eckig', rounded: 'Abgerundet', dots: 'Punkte', diamond: 'Raute', fluid: 'Verbunden (flüssig)', circle: 'Kreis', leaf: 'Blatt' };
    function renderStyle() {
        const s = state.style, box = $('#gl-style');
        const set = k => v => { s[k] = v; changed(); };
        const color = (label, k, fallback) => field(label, h('input', { type: 'color', value: s[k] || fallback, oninput: e => set(k)(e.target.value) }));
        const range = (label, k, min, max, step, fmt) => {
            const out = h('output', {}, fmt(s[k]));
            const i = h('input', { type: 'range', min, max, step, value: String(s[k]), oninput: e => { s[k] = +e.target.value; out.textContent = fmt(s[k]); changed(); } });
            const f = field(label, i); f.append(out); return f;
        };
        const names = list => list.map(v => [v, NAMES[v]]);
        const presets = h('div', { class: 'gl-presets', role: 'group', 'aria-label': 'Vorlagen' }, PRESETS.map(([name, p]) =>
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { state.style = R.sanitize(p); renderStyle(); changed(); } }, name)));
        const simple = [presets,
            h('div', { class: 'gl-cols' }, color('Vordergrund', 'fg', '#000000'), color('Hintergrund', 'bg', '#ffffff')),
            field('Punktform', select(names(R.DOTS), s.dots, set('dots'))),
            field('Logo in der Mitte', select([['none', 'Kein Logo'], ['wolf', 'Wolfskopf'], ['ghostnode', 'GhostNode'], ['service', 'Bild eines Dienstes'], ['custom', 'Eigenes Bild']], s.logo, v => { s.logo = v; renderStyle(); changed(); }))];
        if (s.logo === 'service') simple.push(field('Dienst', select(SERVICE_IMAGES, s.logoService, set('logoService'))));
        if (s.logo === 'custom') simple.push(field('Bilddatei (bleibt in deinem Browser)', h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp,image/gif', onchange: async e => { try { imgs.custom = await userImage(e.target.files[0]); changed(); } catch (x) { say(x.message); } } })));
        if (s.logo !== 'none') simple.push(range('Logogröße', 'logoSize', 0.1, 0.28, 0.01, v => Math.round(v * 100) + ' %'), checkbox('Freiraum hinter dem Logo', s.logoSpace, set('logoSpace')), h('p', { class: 'gl-note' }, 'Mit Logo wird automatisch die Fehlerkorrektur H verwendet.'));
        simple.push(checkbox('Rahmen mit Text', s.frame, v => { s.frame = v; renderStyle(); changed(); }));
        if (s.frame) simple.push(field('Text im Rahmen', h('input', { type: 'text', maxlength: 40, value: s.frameText, oninput: e => set('frameText')(e.target.value) })),
            field('Lage des Textes', select([['bottom', 'Unten'], ['top', 'Oben']], s.framePos, set('framePos'))),
            h('div', { class: 'gl-cols' }, color('Rahmenfarbe', 'frameColor', '#000000'), color('Schriftfarbe', 'frameTextColor', '#ffffff')));
        const more = h('details', { class: 'gl-more' }, h('summary', {}, 'Mehr Optionen'),
            field('Fehlerkorrektur', select([['L', 'L – 7 %'], ['M', 'M – 15 %'], ['Q', 'Q – 25 %'], ['H', 'H – 30 %']], s.ecc, set('ecc'))),
            range('Ruhezone (Module)', 'margin', 0, 8, 1, v => String(v)),
            checkbox('Transparenter Hintergrund', s.transparent, set('transparent')),
            field('Farbverlauf', select([['none', 'Kein Verlauf'], ['linear', 'Linear'], ['radial', 'Radial']], s.grad, v => { s.grad = v; renderStyle(); changed(); })),
            s.grad !== 'none' ? color('Zweite Farbe', 'fg2', '#1a3a8f') : null,
            s.grad === 'linear' ? range('Winkel', 'angle', 0, 359, 1, v => v + '°') : null,
            field('Eckmuster außen', select(names(R.EYES), s.eyeOuter, set('eyeOuter'))),
            field('Eckmuster innen', select(names(R.EYES), s.eyeInner, set('eyeInner'))),
            checkbox('Eigene Farbe außen', !!s.eyeColor, v => { s.eyeColor = v ? s.fg : ''; renderStyle(); changed(); }),
            s.eyeColor ? color('Farbe außen', 'eyeColor', s.fg) : null,
            checkbox('Eigene Farbe innen', !!s.eyeInnerColor, v => { s.eyeInnerColor = v ? s.fg : ''; renderStyle(); changed(); }),
            s.eyeInnerColor ? color('Farbe innen', 'eyeInnerColor', s.fg) : null,
            field('Bild als Hintergrund (bleibt in deinem Browser)', h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp,image/gif', onchange: async e => { try { imgs.bg = await userImage(e.target.files[0]); changed(); } catch (x) { say(x.message); } } })),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { imgs.bg = null; changed(); } }, 'Hintergrundbild entfernen'),
            range('Abdunklung bzw. Aufhellung des Bildes', 'bgDim', 0, 1, 0.05, v => Math.round(v * 100) + ' %'),
            templatesBox());
        if (box.querySelector('details.gl-more')?.open) more.open = true;
        box.replaceChildren(...simple, more);
    }

    // ---------- Eigene Vorlagen ----------
    const templates = () => { const t = store.get('glTemplates', []); return Array.isArray(t) ? t.filter(x => x && typeof x.name === 'string').slice(0, 50).map(x => ({ name: x.name.slice(0, 40), style: R.sanitize(x.style) })) : []; };
    function templatesBox() {
        const name = h('input', { type: 'text', maxlength: 40, placeholder: 'Name der Vorlage' });
        const list = h('ul', { class: 'gl-list' }, templates().map((t, i) => h('li', {}, h('span', {}, t.name),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { state.style = R.sanitize(t.style); renderStyle(); changed(); } }, 'Anwenden'),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { store.set('glDefaultStyle', t.style); say('„' + t.name + '“ gilt jetzt für neue Kurzlink-Codes.'); } }, 'Für Kurzlinks'),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { const l = templates(); l.splice(i, 1); store.set('glTemplates', l); renderStyle(); } }, 'Löschen'))));
        return h('div', { class: 'gl-templates' }, h('h3', {}, 'Eigene Vorlagen (nur in diesem Browser)'), field('Name', name),
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => { const l = templates(); l.push({ name: name.value.trim() || 'Vorlage ' + (l.length + 1), style: state.style }); store.set('glTemplates', l.slice(-50)); renderStyle(); say('Vorlage gespeichert.'); } }, 'Aktuellen Stil speichern'),
            list,
            h('button', { type: 'button', class: 'btn btn-sm', onclick: () => save(new Blob([JSON.stringify({ format: 'ghostlinks-vorlagen', version: 1, templates: templates() }, null, 1)], { type: 'application/json' }), 'qr-vorlagen.json') }, 'Als Datei speichern'),
            field('Aus Datei einlesen', h('input', { type: 'file', accept: '.json,application/json', onchange: async e => {
                try {
                    const add = window.GLTools.parseTemplates(await e.target.files[0].slice(0, 100001).text());
                    store.set('glTemplates', templates().concat(add).slice(-50)); renderStyle(); say(add.length + ' Vorlage(n) eingelesen.');
                } catch (x) { say(x.message); }
            } })));
    }

    // ---------- Ausgabe ----------
    function save(blob, name) {
        const a = h('a', { href: URL.createObjectURL(blob), download: name });
        document.body.append(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 60000);
    }
    const baseName = () => X.safeName('qr-' + (C.TYPES[state.type].sensitive ? state.type : (state.data[state.type] && (state.data[state.type].url || state.data[state.type].title) || state.type)).toString().replace(/^https?:\/\//, ''));
    function canvasFor(sc, width, opaque) {
        const c = h('canvas', {});
        R.draw(c, sc, width);
        if (opaque) { const x = c.getContext('2d'); x.globalCompositeOperation = 'destination-over'; x.fillStyle = sc.opt.bg; x.fillRect(0, 0, c.width, c.height); }
        return c;
    }
    const toBlob = (c, type, q) => new Promise((res, rej) => c.toBlob(b => (b && b.type === type ? res(b) : rej(new Error('Dieses Format kann dein Browser nicht erzeugen.'))), type, q));
    const bytesOf = dataUrl => Uint8Array.from(atob(dataUrl.split(',')[1]), c => c.charCodeAt(0));
    const svgData = it => { const c = h('canvas', {}); c.width = it.img.width; c.height = it.img.height; c.getContext('2d').drawImage(it.img, 0, 0); return c.toDataURL('image/png'); };
    const jpegOf = sc => it => {
        const c = h('canvas', {}); c.width = it.img.width; c.height = it.img.height;
        const x = c.getContext('2d'); x.fillStyle = sc.opt.bg; x.fillRect(0, 0, c.width, c.height); x.drawImage(it.img, 0, 0);
        return { bytes: bytesOf(c.toDataURL('image/jpeg', 0.92)), w: c.width, h: c.height };
    };
    async function exportBlob(sc, format, size) {
        if (format === 'svg') return new Blob([R.svg(sc, size, svgData)], { type: 'image/svg+xml' });
        if (format === 'pdf') {
            const pdf = X.Pdf(), wpt = 10 / 2.54 * 72, hpt = wpt * sc.h / sc.w;   // 10 cm breit, Vektor
            pdf.page(wpt, hpt, api => X.pdfScene(api, sc, 0, 0, wpt, jpegOf(sc)));
            return new Blob([pdf.bytes()], { type: 'application/pdf' });
        }
        const type = { png: 'image/png', jpg: 'image/jpeg', webp: 'image/webp' }[format];
        return toBlob(canvasFor(sc, size, format === 'jpg'), type, 0.95);
    }
    function remember() {
        if (window.GLTools) window.GLTools.remember(state.type, state.data[state.type] || {}, !!C.TYPES[state.type].sensitive);
    }
    async function run(fn) { if (!last.scene) return; try { await fn(last.scene); remember(); } catch (e) { say(e.message); } }
    dl.addEventListener('click', () => run(async sc => { save(await exportBlob(sc, state.format, state.size), baseName() + '.' + state.format); say('Heruntergeladen.'); }));
    $('#gl-format').addEventListener('change', e => { state.format = e.target.value; });
    $('#gl-size').addEventListener('change', e => { state.size = Math.min(4096, Math.max(256, Math.round(+e.target.value) || 1024)); e.target.value = state.size; schedule(); });
    $('#gl-distance').addEventListener('change', e => { state.distance = Math.min(100, Math.max(0.1, +String(e.target.value).replace(',', '.') || 1)); schedule(); });
    $('#gl-copy').addEventListener('click', () => run(async sc => {
        if (!navigator.clipboard || !window.ClipboardItem) throw new Error('Dein Browser kann keine Bilder in die Zwischenablage legen.');
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': exportBlob(sc, 'png', state.size) })]); say('In die Zwischenablage kopiert.');
    }));
    $('#gl-share').addEventListener('click', () => run(async sc => {
        const file = new File([await exportBlob(sc, 'png', state.size)], baseName() + '.png', { type: 'image/png' });
        if (!navigator.share || (navigator.canShare && !navigator.canShare({ files: [file] }))) throw new Error('Teilen wird von diesem Browser nicht unterstützt.');
        await navigator.share({ files: [file] });
    }));
    $('#gl-print').addEventListener('click', () => run(async sc => {
        const area = $('#gl-printarea');
        const img = h('img', { alt: 'QR-Code', src: canvasFor(sc, 2048, true).toDataURL('image/png') });
        img.style.width = Math.max(4, state.distance * 10) + 'cm';
        area.replaceChildren(img);
        await img.decode();
        window.print();
    }));
    $('#gl-undo').addEventListener('click', () => { if (undoStack.length) restore(undoStack.pop()); $('#gl-undo').disabled = !undoStack.length; });
    $('#gl-fix').addEventListener('click', async () => {
        // Schritt für Schritt entschärfen, bis die Ampel nicht mehr rot ist
        const steps = [s => { s.margin = Math.max(4, s.margin); if (s.eyeOuter === 'leaf' || s.eyeOuter === 'circle') s.eyeOuter = 'rounded'; if (contrast(s.fg, s.bg) < 4.5 || lum(s.fg) > lum(s.bg)) { s.fg = '#000000'; s.bg = '#ffffff'; } for (const k of ['fg2', 'eyeColor', 'eyeInnerColor']) if (s[k] && (contrast(s[k], s.bg) < 4.5 || lum(s[k]) > lum(s.bg))) s[k] = k === 'fg2' ? s.fg : ''; s.transparent = false; },
            s => { s.ecc = 'H'; s.logoSize = Math.min(s.logoSize, 0.2); s.logoSpace = true; }, s => { imgs.bg = null; s.dots = 'rounded'; }, s => { s.logo = 'none'; s.dots = 'square'; s.eyeOuter = 'square'; s.eyeInner = 'square'; s.grad = 'none'; }];
        for (const step of steps) {
            step(state.style); await refresh();
            if (lamp.dataset.level === 'green') break;
        }
        renderStyle(); changed();
    });

    // ---------- Reiter und Vorbelegung ----------
    function tab(name) {
        for (const b of document.querySelectorAll('[data-gl-tab]')) { const on = b.dataset.glTab === name; b.setAttribute('aria-selected', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1; }
        for (const p of document.querySelectorAll('[data-gl-panel]')) p.hidden = p.dataset.glPanel !== name;
    }
    const tabs = [...document.querySelectorAll('[data-gl-tab]')];
    tabs.forEach((b, i) => {
        b.addEventListener('click', () => tab(b.dataset.glTab));
        b.addEventListener('keydown', e => { const d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0; if (d) { const n = tabs[(i + d + tabs.length) % tabs.length]; n.focus(); n.click(); } });
    });
    function fromHash() {
        const m = /^#(qr|ziel)=(.*)$/.exec(location.hash);
        if (!m) return false;
        let v; try { v = decodeURIComponent(m[2]).slice(0, 2000); } catch (e) { return false; }
        if (m[1] === 'qr') {
            state.type = 'short'; state.data.short = { url: v };
            const d = store.get('glDefaultStyle', null); if (d) state.style = R.sanitize(d);
            tab('qr'); renderContent(); renderStyle(); changed();
        } else { const t = $('#gl-target'); if (t) { t.value = v; tab('links'); t.focus(); } }
        return true;
    }
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-copy]');
        if (b && navigator.clipboard) navigator.clipboard.writeText(b.dataset.copy).then(() => { say('Kopiert.'); });
    });
    for (const f of document.querySelectorAll('form[data-confirm]')) f.addEventListener('submit', e => { if (!confirm(f.dataset.confirm)) e.preventDefault(); });
    window.GLApp = { sceneFor, exportBlob, save, say, h, store, field, checkbox, select, userImage, jpegOf, svgData, canvasFor, toBlob, bytesOf, state, refresh, check,
        load(type, data) { state.type = type; state.data[type] = { ...data }; tab('qr'); renderContent(); changed(); } };
    renderContent(); renderStyle(); schedule();
    addEventListener('hashchange', fromHash);
    if (!fromHash()) tab(root.dataset.tab || 'qr');
})();
