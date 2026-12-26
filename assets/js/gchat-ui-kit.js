/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B7 – Bausteine der Chat-Oberfläche: Elemente, Übersetzung, Bilder, Fremdtext entschärfen, Fenster, Ansage.
 * Kein innerHTML: die Seite läuft mit „require-trusted-types-for 'script'“, alles entsteht mit createElement und textContent.
 */
(function (root) {
    'use strict';
    const doc = root.document;

    // ---------------------------------------------------------------- Sprache (Wörterbuch assets/js/site-dict.js, sonst Deutsch)
    const LANGS = { de: ['Deutsch', 'de-DE'], en: ['English', 'en-GB'], fr: ['Français', 'fr-FR'], ja: ['日本語', 'ja-JP'] };
    const read = k => { try { return root.localStorage.getItem(k); } catch (e) { return null; } };
    const write = (k, v) => { try { if (v === null) root.localStorage.removeItem(k); else root.localStorage.setItem(k, v); } catch (e) { /* nur eine Bequemlichkeit */ } };
    const sysLang = () => { for (const l of [].concat(root.navigator.languages || [], root.navigator.language || [])) { const k = String(l).slice(0, 2).toLowerCase(); if (LANGS[k]) return k; } return 'de'; };
    let lang = LANGS[read('gnLang')] ? read('gnLang') : sysLang();
    function T(de, vars) {
        const d = lang !== 'de' && root.SiteDict && root.SiteDict[lang];
        let s = (d && d[de]) || de;
        if (vars) for (const [k, v] of Object.entries(vars)) s = s.split('{' + k + '}').join(String(v));
        return s;
    }
    function setLang(l) { if (LANGS[l]) { lang = l; write('gnLang', l); doc.documentElement.lang = l; } }
    doc.documentElement.lang = lang;

    // ---------------------------------------------------------------- Thema
    const theme = () => (doc.documentElement.getAttribute('data-site-theme') === 'warm' ? 'warm' : 'ghostnode');
    function setTheme(t) {
        if (t === 'warm') doc.documentElement.setAttribute('data-site-theme', 'warm'); else doc.documentElement.removeAttribute('data-site-theme');
        write('gnSiteTheme', t === 'warm' ? 'warm' : null);
    }
    if (read('gnSiteTheme') === 'warm') setTheme('warm');

    // ---------------------------------------------------------------- Elemente
    let seq = 0;
    const newId = p => (p || 'gc') + '-' + (++seq);
    /** h('button', { class, onclick, 'aria-label', hidden, disabled … }, kinder…). Kinder: Elemente oder Text (immer als Textknoten) */
    function h(tag, props, ...kids) {
        const el = doc.createElement(tag);
        for (const [k, v] of Object.entries(props || {})) {
            if (v === null || v === undefined || v === false) continue;
            if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
            else if (k === 'class') el.className = v;
            else if (k === 'value') el.value = v;
            else if (k === 'checked') el.checked = !!v;
            else if (k === 'text') el.textContent = v;
            else el.setAttribute(k, v === true ? '' : String(v));
        }
        for (const kid of kids.flat(Infinity)) if (kid !== null && kid !== undefined && kid !== false) el.append(kid);
        return el;
    }
    const clear = el => { el.replaceChildren(); return el; };

    // ---------------------------------------------------------------- Bilder (keine Emojis als Symbole)
    const OWN = ['zurueck', 'reaktion', 'bearbeiten', 'mehr', 'schliessen', 'sperren', 'nummer', 'nummer-ok', 'nummer-neu', 'bild', 'mikro', 'gruppe'];
    function icon(name, size) {
        const s = String(size || 28);
        return h('img', { class: 'gc-icon', src: 'assets/img/' + (OWN.includes(name) ? 'gchat/' : 'pages/') + name + '.svg', alt: '', width: s, height: s, 'aria-hidden': 'true' });
    }
    const logo = size => h('img', { class: 'gc-logo', src: 'assets/img/brand/wolf-128.png', alt: '', width: size || 40, height: size || 40 });
    /** Knopf mit Bild; der Name steht immer als Text oder aria-label dabei */
    const iconButton = (name, label, onclick, props) => h('button', Object.assign({ type: 'button', class: 'gc-iconbtn', 'aria-label': label, title: label, onclick }, props), icon(name));
    const button = (label, onclick, props) => {
        const p = Object.assign({ type: 'button', onclick }, props);
        p.class = 'gc-btn' + (p.class ? ' ' + p.class : '');
        return h('button', p, label);
    };

    // ---------------------------------------------------------------- Fremdtext
    // Richtungs-Umschalter (Unicode Bidi) und unsichtbare Steuerzeichen: Text darf die Anzeige um sich herum nicht umdrehen
    const BIDI = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/g;
    const CONTROL = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F-\u009F\uFEFF]/g;
    const INVISIBLE = /[\u00AD\u034F\u115F\u1160\u17B4\u17B5\u180E\u200B-\u200D\u2028\u2029\u2060-\u2064\u206A-\u206F\u3164\uFFA0]/g;
    const safeText = s => String(s === null || s === undefined ? '' : s).replace(BIDI, '').replace(CONTROL, '');
    /** Namen: eine Zeile, ohne Unsichtbares, höchstens 40 Zeichen */
    const safeName = s => Array.from(safeText(s).replace(INVISIBLE, '').normalize('NFKC').replace(/\s+/g, ' ').trim()).slice(0, 40).join('');

    const URL_RE = /https:\/\/[^\s<>"'`]+/gi;
    /** Text mit Links: ein Link ist nur ein Knopf, der erst nachfragt (volle Adresse, kein Verweis-Kopf, keine Vorschau) → Knoten-Liste */
    function linked(text, open) {
        const s = safeText(text), out = [];
        let at = 0, m;
        URL_RE.lastIndex = 0;
        while ((m = URL_RE.exec(s))) {
            const raw = m[0].replace(/[.,;:!?)\]}»“”]+$/, '');
            let url;
            try { url = new root.URL(raw); } catch (e) { continue; }
            if (url.protocol !== 'https:') continue;
            out.push(s.slice(at, m.index), h('button', { type: 'button', class: 'gc-link', onclick: () => open(url.href) }, raw));
            at = m.index + raw.length;
        }
        out.push(s.slice(at));
        return out;
    }

    // ---------------------------------------------------------------- Zeit
    const fmt = (ms, o) => { try { return new Intl.DateTimeFormat(LANGS[lang][1], o).format(new Date(ms)); } catch (e) { return ''; } };
    const time = ms => fmt(ms, { hour: '2-digit', minute: '2-digit' });
    const day = ms => fmt(ms, { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' });
    const dateTime = ms => fmt(ms, { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    const short = ms => (new Date(ms).toDateString() === new Date().toDateString() ? time(ms) : fmt(ms, { day: '2-digit', month: '2-digit' }));

    // ---------------------------------------------------------------- Ansage (sparsam)
    let live = null, said = null;
    function announce(text) {
        if (!live) return;
        live.textContent = '';
        root.clearTimeout(said);
        said = root.setTimeout(() => { live.textContent = text; }, 60);
    }
    /** nach Sperren/Abmelden: nichts mehr ansagen und keinen Namen oder Zähler im Titel stehen lassen */
    function hush() {
        root.clearTimeout(said);
        if (live) live.textContent = '';
        doc.title = T('Chat – GhostNode');
    }
    const liveRegion = () => (live = h('div', { class: 'gc-sr', role: 'status', 'aria-live': 'polite' }));

    // ---------------------------------------------------------------- Fenster: nur im Inhaltsbereich, die Seitenleiste bleibt sichtbar
    let host = null, open = null;
    const setHost = el => { host = el; };
    const focusable = el => Array.from(el.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])')).filter(x => !x.disabled && x.getClientRects().length);
    function closeDialog(value) {
        if (!open) return;
        const d = open;
        open = null;
        d.layer.remove();
        for (const x of d.inert) x.inert = false;
        if (d.back && d.back.isConnected) d.back.focus(); else { const f = host && host.querySelector('[data-focus]'); if (f) f.focus(); }
        d.done(value);
    }
    /**
     * dialog({ title, body: [Knoten], actions: [{ label, value, primary?, danger?, run? }], alert? }) → Promise(Wert bzw. null)
     * run(): darf false liefern (Fenster bleibt offen).
     */
    function dialog(o) {
        closeDialog(null);
        return new Promise(done => {
            const titleId = newId('dlg');
            const actions = (o.actions || [{ label: T('Schließen'), value: null }]).map(a => h('button', {
                type: 'button', class: 'gc-btn' + (a.primary ? ' primary' : '') + (a.danger ? ' danger' : ''),
                onclick: async () => {
                    if (!a.run) { closeDialog(a.value === undefined ? null : a.value); return; }
                    const mine = open, btns = Array.from(box.querySelectorAll('.gc-actions button'));
                    btns.forEach(b => { b.disabled = true; });
                    let ok = false;
                    try { ok = (await a.run()) !== false; }
                    finally { btns.forEach(b => { b.disabled = false; }); }
                    if (ok && open === mine) closeDialog(a.value === undefined ? true : a.value);
                },
            }, a.label));
            const box = h('div', { class: 'gc-dialog', role: o.alert ? 'alertdialog' : 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId, tabindex: '-1' },
                h('h2', { id: titleId, tabindex: o.focusTitle ? '-1' : null, 'data-first': !!o.focusTitle }, o.title), h('div', { class: 'gc-dialog-body' }, o.body || []), h('div', { class: 'gc-actions' }, actions));
            const layer = h('div', { class: 'gc-layer' }, box);
            const back = doc.activeElement;
            const inert = Array.from(host.children);
            for (const x of inert) x.inert = true;
            host.append(layer);
            open = { layer, done, back, inert };
            layer.addEventListener('keydown', e => {
                if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeDialog(null); return; }
                if (e.key !== 'Tab') return;
                const f = focusable(box);
                if (!f.length) return;
                if (e.shiftKey && (doc.activeElement === f[0] || doc.activeElement === box)) { e.preventDefault(); f[f.length - 1].focus(); }
                else if (!e.shiftKey && doc.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
            });
            layer.addEventListener('mousedown', e => { if (e.target === layer && !o.alert) closeDialog(null); });
            const first = box.querySelector('[data-first]') || box.querySelector('input, textarea, select') || actions[0];
            (first || box).focus();
        });
    }
    const confirm = (title, text, yes, danger) => dialog({
        title, alert: true, body: [].concat(text).map(t => h('p', {}, t)),
        actions: [{ label: T('Abbrechen'), value: false }, { label: yes, value: true, primary: !danger, danger: !!danger }],
    }).then(v => v === true);
    const info = (title, text) => dialog({ title, body: [].concat(text).map(t => h('p', {}, t)), actions: [{ label: T('Verstanden'), value: true, primary: true }] });
    const dialogOpen = () => !!open;

    /** Link erst nach Nachfrage: die Domain steht groß oben (Schreibweise wie der Browser sie ansteuert), die ganze Adresse darunter */
    function openLink(href) {
        const u = new root.URL(href), warn = [];
        if (u.username || u.password) warn.push(T('Die Adresse enthält Benutzerangaben vor dem „@“. Damit wird oft eine falsche Seite vorgetäuscht.'));
        if (u.hostname.split('.').some(p => p.startsWith('xn--'))) warn.push(T('Die Domain enthält Sonderzeichen (xn--). Sie kann einer bekannten Seite zum Verwechseln ähnlich sein.'));
        dialog({
            title: T('Link öffnen?'), focusTitle: true,
            body: [h('p', { class: 'gc-domain' }, T('Führt zu:'), ' ', h('strong', {}, u.hostname)),
                warn.map(w => h('p', { class: 'gc-warn', role: 'alert' }, w)),
                h('p', {}, T('Der Link führt zu einer anderen Seite. Prüfe die Adresse, bevor du ihn öffnest.')), h('p', { class: 'gc-url gc-scroll', tabindex: '0' }, u.href),
                h('p', {}, h('a', { class: 'gc-btn primary', href: u.href, target: '_blank', rel: 'noopener noreferrer', referrerpolicy: 'no-referrer', onclick: () => root.setTimeout(() => closeDialog(true), 0) }, T('Jetzt öffnen')))],
            actions: [{ label: T('Abbrechen'), value: null }],
        });
    }
    /** ganze Gerätenummer (Prüfsumme des Geräteschlüssels) in Vierergruppen – zum Vergleichen */
    const devNumber = id => String(id).match(/.{1,4}/g).join(' ');

    /** Karte im 4-Spalten-Raster; size 's' | 'm' | 'l' | 'xl' */
    const card = (size, title, ...kids) => h('section', { class: 'gc-card sz-' + size }, title ? h('h2', {}, title) : null, kids);
    const field = (label, input, hint) => {
        input.id = input.id || newId('f');
        const hintId = hint ? input.id + '-h' : null;
        if (hintId) input.setAttribute('aria-describedby', hintId);
        return h('div', { class: 'gc-field' }, h('label', { for: input.id }, label), input, hint ? h('p', { class: 'gc-hint', id: hintId }, hint) : null);
    };
    const check = (label, checked, onchange, hint) => {
        const input = h('input', { type: 'checkbox', checked, onchange: e => onchange && onchange(e.target.checked) });
        const hintId = hint ? newId('h') : null;
        if (hintId) input.setAttribute('aria-describedby', hintId);
        return h('div', { class: 'gc-check' }, h('label', {}, input, h('span', {}, label)), hint ? h('p', { class: 'gc-hint', id: hintId }, hint) : null);
    };

    root.GChatUIKit = {
        LANGS, T, setLang, lang: () => lang, theme, setTheme, h, clear, newId, icon, logo, iconButton, button, safeText, safeName, linked,
        time, day, dateTime, short, announce, hush, devNumber, liveRegion, setHost, dialog, closeDialog, dialogOpen, confirm, info, openLink, card, field, check,
    };
}(window));
