/* SPDX-License-Identifier: AGPL-3.0-only
 * Medien – „In meinen Speicher“ (nur im HTML der Besitzerin): Auswahl-Leiste (rechts), Download-Knopf je Kachel und in der Großansicht, Stand der
 * Ablage, Karte „Mein Speicher“. Gemeinsam für SFW (medien.js) und den zweiten Modus (nsfw.js): arbeitet nur über die Raster (box._list) und
 * window.mdAblage.lightbox(). Eigene Umsetzung. Der Server prüft alles selbst; hier werden nur signierte Belege weitergereicht. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    let D;
    try { D = JSON.parse($('#mdaData').textContent); } catch (e) { return; }
    const bar = $('#mdaBar');
    if (!bar) return;
    const GRIDS = '#mdResults, #mdFavs, #results, #favBox';
    const el = (tag, props, kids) => {
        const n = Object.assign(document.createElement(tag), props || {});
        (kids || []).forEach(k => n.append(k));
        return n;
    };
    const icon = name => window.gnUiEl ? window.gnUiEl(name) : document.createTextNode('');
    const btn = (text, cls, fn) => { const b = el('button', { type: 'button', className: 'btn btn-sm ' + (cls || ''), textContent: text }); if (fn) b.addEventListener('click', fn); return b; };

    function api(act, data) {
        const body = new URLSearchParams();
        body.append('act', act);
        body.append('seite', D.mode);   // Modus DIESER Seite – der Server schränkt damit höchstens ein
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v ?? ''));
        return fetch('medien.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body }).then(async r => {
            let j; try { j = await r.json(); } catch (e) { throw Object.assign(new Error('Unerwartete Antwort (HTTP ' + r.status + ').'), { status: r.status }); }
            if (!r.ok || j.error) throw Object.assign(new Error(j.error || 'Fehler ' + r.status), { status: r.status });
            return j;
        });
    }

    const setText = (n, v) => { if (n.textContent !== v) n.textContent = v; };
    let connected = !!D.verbunden, selecting = false, last = null, timer = 0;
    const sel = new Map();      // Beitrag -> Belege
    const done = new Set();     // in dieser Sitzung gespeichert
    const queued = new Map();   // eingereiht: Beitrag -> Namen
    const key = p => p.provider + ':' + p.id;
    // Gesperrte Sitzung (423): nicht weiter fragen (jede Anfrage stünde im Protokoll); weiter erst nach dem Entsperren
    let locked = false, panic = false;
    const lockLayer = () => !!document.querySelector('.gn-lock');
    const saved = p => done.has(key(p)) || !!(p.dl && p.dl.s);

    // ---------- Leiste
    const hint = el('p', { className: 'mda-hint' });
    const info = el('p', { className: 'mda-info' });
    info.setAttribute('role', 'status');
    info.setAttribute('aria-live', 'polite');
    const count = el('span', { className: 'mda-count' });
    const bStart = btn('AUSWÄHLEN', 'mda-start', () => mode(true));
    const bAll = btn('Alle sichtbaren', '', () => { visible().forEach(w => pick(w, true)); paint(); });
    const bNone = btn('Auswahl aufheben', '', () => { sel.clear(); last = null; paint(); });
    const bSave = btn('In meinen Speicher', 'btn-gold', () => {
        const tokens = [...sel.values()].flatMap(x => x.tokens);
        if (!tokens.length) return say('Nichts ausgewählt.', true);
        if (tokens.length > D.max) return say('Höchstens ' + D.max + ' Dateien auf einmal – bitte weniger auswählen.', true);
        send(tokens, new Map([...sel].map(([k, v]) => [k, v.names])), () => { sel.clear(); paint(); });
    });
    const bDone = btn('Fertig', '', () => mode(false));
    const tools = el('div', { className: 'mda-tools' }, [count, bAll, bNone, bSave, bDone]);
    const toSettings = btn('Einstellungen öffnen', '', () => {
        const t = $('[data-tab="mysettings"]') || $('[data-tab="settings"]');
        if (t) t.click();
        const i = $('#mdaForm input');
        if (i && !connected) i.focus();
    });
    // Ziel-Ordner: Main, ein vorhandener oder ein neuer (wird beim ersten Speichern angelegt)
    const fSel = el('select', { id: 'mdaOrdner' });
    const fNew = el('input', { type: 'text', maxLength: 60, hidden: true, placeholder: 'Name des Ordners', spellcheck: false, autocomplete: 'off' });
    fNew.setAttribute('aria-label', 'Name des neuen Ordners');
    const fLab = el('label', { className: 'mda-folder', textContent: 'Ordner' });
    fLab.append(fSel);
    function folders(list, want) {
        fSel.replaceChildren(el('option', { value: '', textContent: 'Main (Hauptordner)' }), ...list.map(n => { const o = el('option', { value: '/' + n, textContent: n }); o.dataset.noI18n = ''; return o; }),
            el('option', { value: '+', textContent: 'Neuer Ordner …' }));
        fSel.value = want && list.includes(want) ? '/' + want : '';
        fNew.hidden = true;
        fNew.value = '';
    }
    folders([], '');
    const known = () => [...fSel.options].map(o => o.value).filter(v => v[0] === '/').map(v => v.slice(1));
    let touched = false, asked = 0, quick = null;
    fSel.addEventListener('change', () => { fNew.hidden = fSel.value !== '+'; if (!fNew.hidden) fNew.focus(); touched = true; });
    function loadFolders() {
        if (asked === true || Date.now() < asked || !connected) return;
        asked = true;
        ready().then(() => api('ablage_ordner')).then(merge).catch(() => { asked = Date.now() + 60000; });   // Blick auf die Box: höchstens einmal je Minute versuchen
    }
    // Liste vom Server mit der gezeigten zusammenführen: ein eben angelegter Ordner geht nie wieder verloren
    function merge(r) {
        if (fSel.value === '+') return;
        const l = [...new Set([...r.ordner, ...known()])].sort((a, b) => a.localeCompare(b, 'de'));
        folders(l, touched ? fSel.value.slice(1) : r.letzter);
    }
    // Merkzettel des Servers (sofort da): das erste Speichern wartet darauf, sonst landete es in Main statt im zuletzt gewählten Ordner
    function ready() {
        if (!quick) quick = api('ablage_ordner', { schnell: 1 }).then(merge).catch(() => { quick = null; });
        return quick;
    }
    /** gewählter Ordner ('' = Main) oder null, wenn der Name noch fehlt */
    function folder() {
        if (fSel.value !== '+') return fSel.value.slice(1);
        if (fNew.value.trim()) return fNew.value.trim();
        say('Bitte einen Namen für den neuen Ordner eingeben.', true);
        fNew.focus();
        return null;
    }
    const fails = el('details', { className: 'mda-fails', hidden: true });
    bar.append(el('div', { className: 'mda-line' }, [hint, toSettings, bStart, tools]), fLab, fNew, info, fails);

    // Eigene Meldungen bleiben 6 s stehen; der laufende Stand (say mit stand = true) überschreibt sie so lange nicht und meldet nur Änderungen
    let hold = 0, later = 0;
    function say(text, bad, stand) {
        clearTimeout(later);
        if (stand && Date.now() < hold) { later = setTimeout(() => say(text, bad, true), hold - Date.now() + 50); return; }   // der letzte Stand kommt nach
        if (!stand) hold = Date.now() + 6000;
        setText(info, text);
        info.classList.toggle('bad', !!bad);
    }
    function mode(on) {
        selecting = on && connected;
        if (!selecting) { sel.clear(); last = null; }
        document.body.classList.toggle('mda-selecting', selecting);
        paint();
        (selecting ? bDone : bStart).focus();
    }
    function paint() {
        hint.hidden = connected;
        hint.textContent = connected ? '' : 'Speicher noch nicht verbunden.';
        toSettings.hidden = connected;
        bStart.hidden = selecting;
        bStart.disabled = !connected;
        fLab.hidden = !connected;
        if (!connected) fNew.hidden = true;
        tools.hidden = !selecting;
        count.textContent = sel.size + ' ausgewählt';
        bSave.disabled = !sel.size;
        $$('.mda-wrap').forEach(w => {
            const tile = w.firstElementChild, p = w._post, on = selecting && sel.has(key(p));
            w.classList.toggle('on', on);
            if (selecting && p.dl) tile.setAttribute('aria-pressed', on ? 'true' : 'false'); else tile.removeAttribute('aria-pressed');
            const d = $('.mda-dl', w);
            if (d) dlState(d, p);
        });
        $$('.mda-lbdl').forEach(b => dlState(b, b._post));
    }
    function dlState(b, p) {
        const s = saved(p);
        b.disabled = !connected;
        b.classList.toggle('saved', s);
        b.replaceChildren(icon(s ? 'haken' : 'herunterladen'));
        if (b.classList.contains('mda-lbdl')) b.append(' In meinen Speicher');
        const label = (s ? 'Schon gespeichert: ' : 'In meinen Speicher: ') + p.provider + ' ' + p.id;
        b.setAttribute('aria-label', label);
        b.title = label;
    }

    // ---------- Kacheln
    function decorate(box) {
        const list = box._list || [];
        $$('[data-i]', box).forEach(tile => {
            if (tile.parentNode.classList.contains('mda-wrap')) return;
            const p = list[+tile.dataset.i];
            if (!p) return;
            const w = el('div', { className: 'mda-wrap' });
            w._post = p;
            tile.replaceWith(w);
            w.append(tile);
            if (p.dl) {
                const d = el('button', { type: 'button', className: 'mda-dl' });
                d.addEventListener('click', e => { e.stopPropagation(); one(p); });
                w.append(d);
            }
        });
        paint();
    }
    $$(GRIDS).forEach(box => new MutationObserver(() => { if ($('[data-i]:not(.mda-wrap > [data-i])', box)) decorate(box); }).observe(box, { childList: true }));
    const visible = () => $$('.mda-wrap').filter(w => w._post.dl && w.offsetParent !== null);
    function pick(w, on) {
        const p = w._post;
        if (!p.dl) return;
        if (on) sel.set(key(p), { tokens: p.dl.f.map(f => f.t), names: p.dl.f.map(f => f.n) }); else sel.delete(key(p));
    }
    // Im Auswahlmodus wählt ein Klick (auch Leertaste/Enter) die Kachel aus, statt die Großansicht zu öffnen
    document.addEventListener('click', e => {
        if (!selecting) return;
        const tile = e.target.closest('.mda-wrap > [data-i]');
        if (!tile) return;
        e.preventDefault();
        e.stopPropagation();
        const w = tile.parentNode;
        if (!w._post.dl) return say('Dieses Medium lässt sich nicht speichern.', true);
        const on = !sel.has(key(w._post));
        const all = visible(), a = all.indexOf(last), b = all.indexOf(w);
        if (e.shiftKey && a >= 0 && b >= 0) all.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(x => pick(x, on));
        else pick(w, on);
        last = w;
        paint();
    }, true);
    const typing = el => !!el && (el.isContentEditable || el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && !/^(range|checkbox|radio|button|submit|reset|color)$/i.test(el.type)));   // nur echte Texteingabe – Regler und Auswahllisten halten die Taste nie auf
    document.addEventListener('keydown', e => {
        if (e.shiftKey && (e.key === 'P' || e.key === 'p') && !typing(document.activeElement)) { if (D.mode === 'nsfw') { panic = true; clearTimeout(timer); } sel.clear(); selecting = false; paint(); return; }   // Panik geht vor
        const lb = $('#mdLb') || $('#lb');
        if (e.key === 'Escape' && selecting && (!lb || lb.hidden)) mode(false);
    }, true);

    // ---------- Einreihen & Stand
    function one(p) { send(p.dl.f.map(f => f.t), new Map([[key(p), p.dl.f.map(f => f.n)]])); }
    function send(tokens, names, after) { if (touched) sendNow(tokens, names, after); else ready().then(() => sendNow(tokens, names, after)); }   // selbst gewählt: nicht warten
    function sendNow(tokens, names, after) {
        const to = folder();
        if (to === null) return;
        api('ablage_add', { tokens: JSON.stringify(tokens), ordner: to }).then(r => {
            if (r.ordner !== undefined && (fSel.value === '+' ? to !== '' && fNew.value.trim() === to : fSel.value.slice(1) === to)) {
                const l = known();
                if (r.ordner && !l.includes(r.ordner)) l.push(r.ordner);
                folders(l.sort((a, b) => a.localeCompare(b, 'de')), r.ordner);
                touched = true;
            }
            names.forEach((v, k) => queued.set(k, v));
            if (after) after();
            show(r.stand);
            const extra = (r.schon ? ', ' + r.schon + ' schon vorhanden' : '') + (r.abgelehnt ? ', ' + r.abgelehnt + ' abgelehnt' : '');
            say(r.neu + ' eingereiht' + extra + (r.ordner ? ' → ' + r.ordner : ''), !r.neu && !!r.abgelehnt);
        }).catch(x => say(x.message, true));
    }
    function schedule(ms) {
        clearTimeout(timer);
        if (panic) return;   // auch wenn noch eine Antwort unterwegs war
        timer = setTimeout(() => {
            if (document.hidden) return schedule(8000);
            if (locked || lockLayer()) { locked = true; return; }
            api('ablage_status').then(r => show(r.stand)).catch(x => { 
                if (x.status === 423) locked = true;
                else if ([400, 401, 403].includes(x.status)) {   // abgemeldet, nicht mehr erlaubt oder Seite veraltet: geladene Namen weg
                    rows.clear();
                    fails.replaceChildren(); fails.hidden = true; failSig = '';
                    if ($('#mdaLogList')) $('#mdaLogList').replaceChildren();
                    if (x.status === 400) schedule(30000);   // kann ein kurzer Serverfehler sein; 401/403 enden hier (jede Anfrage stünde im Protokoll)
                } else schedule(10000);
                if (!recent) return;
                if (!rows.size) { recent.replaceChildren(el('li', { className: 'mda-logerr', textContent: x.message })); total.hidden = true; }
                else rows.forEach(li => { if (li._bar) { li._bar.classList.add('offen'); li._bar.firstChild.style.width = ''; li._bar.removeAttribute('aria-valuenow'); li._txt.replaceChildren(el('span', { textContent: 'Keine Verbindung – neuer Versuch gleich.' })); setText(li._st, '…'); } });
            });
        }, ms);
    }
    function resume() {
        if (document.hidden || lockLayer() || !locked) return;
        locked = false;
        schedule(0);
    }
    window.addEventListener('focus', resume);
    document.addEventListener('visibilitychange', resume);
    new MutationObserver(ms => { if (ms.some(m => [...m.removedNodes].some(n => n.classList && n.classList.contains('gn-lock')))) resume(); }).observe(document.body, { childList: true });
    // ---------- Rechte Leiste: Downloads live (laufender Auftrag mit Balken, nächste wartende, zuletzt fertige)
    const ST = { neu: 'Wartet', laedt: 'Lädt gerade', fertig: 'Gespeichert', da: 'War schon da', fehler: 'Fehler' };
    const size = b => b >= 1048576 ? (b / 1048576).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB' : b > 0 ? Math.ceil(b / 1024) + ' KB' : '';
    const recent = $('#mdaRecentList'), total = $('#mdaTotal');
    let seen = false;                 // Leiste gerade sichtbar: dann öfter nachsehen
    const rows = new Map();           // Auftrag -> Zeile (bleibt stehen, damit der Balken gleitet)
    let first = null;                 // erster Messwert dieser Datei und Phase (für das Tempo)
    function progress(li, x) {
        if (x.status !== 'laedt') { if (li._bar) { li._bar.remove(); li._txt.remove(); li._bar = null; } return 0; }
        if (!li._bar) {
            li._bar = el('div', { className: 'mda-prog' }, [el('span')]);
            li._bar.setAttribute('role', 'progressbar');
            li._bar.setAttribute('aria-label', x.name);
            li._bar.setAttribute('aria-valuemin', '0');
            li._bar.setAttribute('aria-valuemax', '100');
            li._txt = el('small', { className: 'mda-progtxt' });
            li.append(li._bar, li._txt);
        }
        // Zwei Hälften: erst von der Quelle zum Server, dann vom Server in den Speicher
        const p = x.lauf, put = !!p && p.phase === 'ablegen', part = p && p.gesamt ? p.bytes / p.gesamt : 0;
        const pct = Math.min(99, Math.floor((put ? 50 : 0) + part * 50)), known = !!p && p.gesamt > 0;
        li._bar.classList.toggle('offen', !known);
        li._bar.firstChild.style.width = known ? pct + '%' : '';
        if (known) li._bar.setAttribute('aria-valuenow', pct); else li._bar.removeAttribute('aria-valuenow');
        const k = x.id + (put ? 'b' : 'a');
        if (p && (!first || first.k !== k || p.bytes < first.b)) first = { k, b: p.bytes, z: p.zeit };
        const sec = p ? p.zeit - first.z : 0, speed = sec >= 0.4 ? (p.bytes - first.b) / sec : 0;
        const left = speed > 0 && known ? Math.ceil((p.gesamt - p.bytes) / speed) : 0;
        li._txt.replaceChildren(el('span', { textContent: put ? 'In den Speicher' : 'Von der Quelle' }), ...[known ? (size(p.bytes) || '0 KB') + ' / ' + size(p.gesamt) : p ? size(p.bytes) : '', speed ? size(speed) + '/s' : '',
            left > 1 ? (left >= 60 ? Math.ceil(left / 60) + ' min' : left + ' s') : ''].filter(Boolean).map(v => { const n = el('span', { textContent: v }); n.dataset.noI18n = ''; return n; }));
        setText(li._st, known ? pct + ' %' : ST.laedt);
        return known ? pct / 100 : 0;
    }
    function live(s) {
        if (!recent || !s.live) return;
        loadFolders();
        const ids = new Set(s.live.map(x => x.id));
        rows.forEach((li, id) => { if (!ids.has(id)) { li.remove(); rows.delete(id); } });
        [...recent.children].forEach(li => { if (!li._st) li.remove(); });   // Hinweis- und Fehlerzeilen
        let run = 0;
        s.live.forEach((x, i) => {
            let li = rows.get(x.id);
            if (!li) {
                li = el('li', {}, [el('b', { textContent: x.name }), el('span', { className: 'mda-logst' })]);
                li.firstChild.dataset.noI18n = '';
                li._st = li.lastChild;
                rows.set(x.id, li);
            }
            li.className = 'st-' + (ST[x.status] ? x.status : 'neu');
            setText(li.firstChild, x.name);
            if (x.status !== 'laedt') setText(li._st, ST[x.status] || x.status);
            run += progress(li, x);
            if (recent.children[i] !== li) recent.insertBefore(li, recent.children[i] || null);
        });
        if (!s.live.length) recent.append(el('li', { textContent: 'Keine Einträge.' }));
        // Gesamtbalken nur, solange etwas offen ist
        total.hidden = !s.offen;
        total.firstChild.style.width = (s.gesamt ? Math.min(100, (s.gespeichert + s.fehler + run) / s.gesamt * 100) : 0) + '%';
    }
    if (recent) {
        total.setAttribute('aria-hidden', 'true');   // die Zahlen stehen als Text in der Leiste darüber
        if ('IntersectionObserver' in window) new IntersectionObserver(en => {
            const now = en[en.length - 1].isIntersecting;
            if (now && !seen && !locked) schedule(0);
            seen = now;
        }).observe($('#mdaRecent'));
        $('#mdaRecentAll').addEventListener('click', () => {
            toSettings.click();   // Reiter „Einstellungen“
            const l = $('#mdaLog');
            if (!l) return;
            $('#mdaLogLoad').click();
            l.scrollIntoView({ block: 'start' });
            $('#mdaLogWhat').focus({ preventScroll: true });
        });
    }

    let failSig = '';
    function show(s) {
        if (!s) return;
        connected = !!s.verbunden;
        if (s.gesamt) say(s.gespeichert + ' von ' + s.gesamt + ' gespeichert' + (s.fehler ? ', ' + s.fehler + ' Fehler' : '') + (s.hinweis ? ' – ' + s.hinweis : ''), !!s.fehler, true);
        fails.hidden = !s.liste.length;
        const sig = JSON.stringify(s.liste);
        if (s.liste.length && sig !== failSig) {   // nur bei Änderungen neu bauen, sonst gehen Fokus und Scrollstand verloren
            const retry = ids => api('ablage_retry', { ids: JSON.stringify(ids) }).then(r => { show(r.stand); schedule(0); }).catch(x => say(x.message, true));
            fails.replaceChildren(el('summary', { textContent: 'Fehler ansehen (' + s.liste.length + ')' }),
                el('ul', {}, s.liste.map(f => el('li', {}, [el('span', { textContent: f.name + ': ' + f.grund }), btn('Noch einmal', '', () => retry([f.id]))]))),
                btn('Alle noch einmal', '', () => retry(s.liste.map(f => f.id))));
        }
        failSig = sig;
        live(s);
        // läuft gerade etwas und die Leiste ist zu sehen: jede Sekunde, sonst seltener
        if (s.offen) schedule(!seen ? 6000 : s.live && s.live.some(x => x.status === 'laedt') ? 1000 : 3000);
        else {
            const bad = new Set(s.liste.map(f => f.name));
            queued.forEach((v, k) => { if (!v.some(n => bad.has(n))) done.add(k); });
            queued.clear();
        }
        paint();
    }

    // ---------- Großansicht
    window.mdAblage = {
        folder,   // gewählter Ziel-Ordner ('' = Main, null = Name fehlt) – auch für andere Kästen der Leiste
        ready: () => touched ? Promise.resolve() : ready(),   // vor dem ersten Senden: zuletzt gewählten Ordner abwarten
        lightbox(p, acts) {
            if (!p || !p.dl || !acts) return;
            const b = el('button', { type: 'button', className: 'btn btn-sm mda-lbdl' });
            b._post = p;
            b.addEventListener('click', e => { e.stopPropagation(); one(p); });
            acts.append(b);
            dlState(b, p);
        }
    };

    // ---------- Karte „Mein Speicher“
    const form = $('#mdaForm');
    if (form) {
        const state = $('#mdaState');
        const card = c => {
            if (!c) return;
            connected = !!c.verbunden;
            form.elements.host.value = c.host;
            form.elements.user.value = c.user;
            form.elements.password.value = '';
            form.elements.password.placeholder = c.has_pw ? 'leer lassen = behalten' : 'Passwort des Sub-Accounts';
            state.textContent = c.verbunden ? 'Verbunden' : (c.msg || (c.has_pw ? 'Noch nicht getestet' : 'Noch nicht verbunden'));
            state.classList.toggle('ok', !!c.verbunden);
            paint();
        };
        const fail = x => { state.textContent = x.message; state.classList.remove('ok'); };
        form.addEventListener('submit', e => {
            e.preventDefault();
            api('ablage_cfg', { host: form.elements.host.value, user: form.elements.user.value, password: form.elements.password.value })
                .then(r => { card(r.card); state.textContent = r.msg; }).catch(fail);
        });
        const test = confirmFp => {
            state.textContent = 'Teste die Verbindung …';
            api('ablage_test', { confirm: confirmFp || '' }).then(r => {
                card(r.card);
                state.textContent = r.msg;
                state.classList.toggle('ok', !!r.ok);
                if (r.confirm && window.confirm(r.msg + '\n\nDiesem Schlüssel vertrauen und festhalten?')) test(r.confirm);
            }).catch(fail);
        };
        $('#mdaTest').addEventListener('click', () => test(''));
        $('#mdaRemove').addEventListener('click', () => { if (window.confirm('Zugang zum Speicher entfernen?')) api('ablage_cfg', { remove: 1 }).then(r => { card(r.card); state.textContent = r.msg; }).catch(fail); });
    }

    // ---------- Karte „Download-Verlauf“
    const log = $('#mdaLog');
    if (log) {
        const list = $('#mdaLogList'), what = $('#mdaLogWhat'), more = $('#mdaLogMore');
        let lastId = 0, run = 0;
        const row = r => {
            const li = el('li', { className: 'st-' + r.status }, [el('b', { textContent: r.name }), el('span', { className: 'mda-logst', textContent: ST[r.status] || r.status }),
                el('small', { textContent: [r.quelle, size(r.bytes), new Date(r.am * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' })].filter(Boolean).join(' · ') })]);
            li.querySelector('b').dataset.noI18n = '';
            if (r.grund && r.status !== 'fertig' && r.status !== 'da') li.append(el('small', { className: 'mda-logerr', textContent: r.grund }));
            if (r.status === 'fehler') li.append(btn('Noch einmal', '', () => api('ablage_retry', { ids: JSON.stringify([r.id]) }).then(x => { show(x.stand); load(false); schedule(0); }).catch(x => say(x.message, true))));
            return li;
        };
        const load = add => {
            const me = ++run;
            api('ablage_verlauf', { was: what.value, vor: add ? lastId : 0 }).then(r => {
                if (me !== run) return;
                if (!add) list.replaceChildren();
                list.append(...r.liste.map(row));
                if (r.liste.length) lastId = r.liste[r.liste.length - 1].id;
                if (!list.children.length) list.append(el('li', { textContent: 'Keine Einträge.' }));
                more.hidden = !r.mehr;
            }).catch(x => { if (me === run) list.replaceChildren(el('li', { className: 'mda-logerr', textContent: x.message })); });
        };
        what.addEventListener('change', () => load(false));
        $('#mdaLogLoad').addEventListener('click', () => load(false));
        more.addEventListener('click', () => load(true));
        if ('IntersectionObserver' in window) new IntersectionObserver((en, o) => { if (en.some(x => x.isIntersecting)) { o.disconnect(); load(false); } }).observe(log);
    }

    paint();
    show(D.stand);
})();
