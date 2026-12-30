/* SPDX-License-Identifier: AGPL-3.0-only
 * Medien – „In meinen Speicher“ (nur im HTML der Besitzerin): Aktion „Download“ der gemeinsamen Auswahl (medien-auswahl.js), Knopf je Kachel und in
 * der Großansicht, Stand der Ablage in „Zuletzt“, Karte „Mein Speicher“. Gemeinsam für SFW (medien.js) und den zweiten Modus (nsfw.js):
 * window.mdAblage.lightbox(). Eigene Umsetzung. Der Server prüft alles selbst; hier werden nur signierte Belege weitergereicht. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    let D;
    try { D = JSON.parse($('#mdaData').textContent); } catch (e) { return; }
    const A = window.mdAuswahl;
    if (!A) return;
    const bar = Object.assign(document.createElement('div'), { id: 'mdaBar', className: 'mda-bar' });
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
    const FRESH = 120;   // so lange (Sekunden) bleibt Fertiges in „Zuletzt“; danach steht es nur im Verlauf
    let connected = !!D.verbunden, timer = 0;
    const done = new Set();     // in dieser Sitzung gespeichert
    const queued = new Map();   // eingereiht: Beitrag -> Namen
    const key = p => p.provider + ':' + p.id;
    // Gesperrte Sitzung (423): nicht weiter fragen (jede Anfrage stünde im Protokoll); weiter erst nach dem Entsperren
    let locked = false, panic = false;
    const lockLayer = () => !!document.querySelector('.gn-lock');
    const saved = p => done.has(key(p)) || !!(p.dl && p.dl.s);

    // ---------- Angaben unter dem Knopf „Download“ (Verbindung, Ziel-Ordner)
    const hint = el('p', { className: 'mda-hint' });
    const openSettings = () => { const t = $('[data-tab="mysettings"]') || $('[data-tab="settings"]'); if (t) t.click(); };
    const toSettings = btn('Einstellungen öffnen', '', () => {
        openSettings();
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
    bar.append(el('div', { className: 'mda-line' }, [hint, toSettings]), fLab, fNew);

    const say = (text, bad, nurUnten) => A.melden(text, bad, nurUnten);

    function paint() {
        hint.hidden = connected;
        hint.textContent = connected ? '' : 'Speicher noch nicht verbunden.';
        toSettings.hidden = connected;
        fLab.hidden = !connected;
        if (!connected) fNew.hidden = true;
        $$('.mda-dl').forEach(d => dlState(d, d._post));
        $$('.mda-da').forEach(m => { m.hidden = !saved(m._post); });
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

    // ---------- Aktion der gemeinsamen Auswahl
    function save(posts) {
        const tokens = posts.flatMap(p => p.dl.f.map(f => f.t));
        send(tokens, new Map(posts.map(p => [key(p), p.dl.f.map(f => f.n)])), posts);
    }
    A.aktion({
        id: 'laden', text: 'Download', symbol: 'herunterladen', zusatz: bar,
        kann: p => !!p.dl,
        nicht: n => n === 1 ? '1 gewählter Beitrag lässt sich nicht herunterladen.' : n + ' gewählte Beiträge lassen sich nicht herunterladen.',
        aus: posts => !connected || (posts.reduce((n, p) => n + p.dl.f.length, 0) > D.max ? 'Höchstens ' + D.max + ' Dateien auf einmal – bitte weniger auswählen.' : ''),
        tun: save,
        malen: paint,
        kachel(mitte, p, ecke) {
            const d = el('button', { type: 'button', className: 'mda-dl' });
            d._post = p;
            d.addEventListener('click', e => { e.stopPropagation(); save([p]); });
            mitte.append(d);
            dlState(d, p);
            const m = el('span', { className: 'mda-da', title: 'Schon gespeichert', hidden: !saved(p) }, [icon('haken')]);
            m.setAttribute('role', 'img');
            m.setAttribute('aria-label', 'Schon gespeichert');
            m._post = p;
            ecke.append(m);
        },
    });
    const typing = el => !!el && (el.isContentEditable || el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && !/^(range|checkbox|radio|button|submit|reset|color)$/i.test(el.type)));   // nur echte Texteingabe – Regler und Auswahllisten halten die Taste nie auf
    document.addEventListener('keydown', e => {
        if (e.shiftKey && (e.key === 'P' || e.key === 'p') && !typing(document.activeElement) && D.mode === 'nsfw') { panic = true; clearTimeout(timer); }   // Panik geht vor
    }, true);

    // ---------- Einreihen & Stand
    function send(tokens, names, posts) { if (touched) sendNow(tokens, names, posts); else ready().then(() => sendNow(tokens, names, posts)); }   // selbst gewählt: nicht warten
    function sendNow(tokens, names, posts) {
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
            if (!r.abgelehnt) A.weg(posts);   // abgelehnt: Auswahl behalten
            const extra = (r.schon ? ', ' + r.schon + ' schon vorhanden' : '') + (r.abgelehnt ? ', ' + r.abgelehnt + ' abgelehnt' : '');
            say(r.neu + ' eingereiht' + extra + (r.ordner ? ' → ' + r.ordner : ''), !r.neu && !!r.abgelehnt, !!r.neu && !extra);
            show(r.stand);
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
                    rows = [];
                    head.hidden = true;
                    A.zuletzt('dl', rows);
                    if ($('#mdaLogList')) $('#mdaLogList').replaceChildren();
                    if (x.status === 400) schedule(30000);   // kann ein kurzer Serverfehler sein; 401/403 enden hier (jede Anfrage stünde im Protokoll)
                } else schedule(10000);
                if (!rows.some(r => r.art === 'laeuft')) return say(x.message, true);
                rows.forEach(r => { if (r.art === 'laeuft') Object.assign(r, { balken: true, prozent: null, stand: '…', teile: ['Keine Verbindung – neuer Versuch gleich.'] }); });
                A.zuletzt('dl', rows);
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
    // ---------- „Zuletzt“: laufender Auftrag mit Balken, nächste wartende, zuletzt fertige, Fehler
    const ST = { neu: 'Wartet', laedt: 'Lädt gerade', fertig: 'Gespeichert', da: 'War schon da', fehler: 'Fehler' };
    const size = b => b >= 1048576 ? (b / 1048576).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB' : b > 0 ? Math.ceil(b / 1024) + ' KB' : '';
    const sum = el('p', { className: 'mda-info' }), total = el('div', { className: 'mda-total' }, [el('span')]);
    total.setAttribute('aria-hidden', 'true');   // die Zahlen stehen als Text darüber
    const retry = ids => api('ablage_retry', { ids: JSON.stringify(ids) }).then(r => { show(r.stand); schedule(0); }).catch(x => say(x.message, true));
    let failIds = [];
    const all = btn('Alle noch einmal', 'mda-all', () => retry(failIds));
    const head = el('div', { className: 'mda-head', hidden: true }, [sum, total, all]);
    let rows = [];
    let seen = false;                 // Kasten gerade sichtbar: dann öfter nachsehen
    let first = null;                 // erster Messwert dieser Datei und Phase (für das Tempo)
    let was = false;                  // lief zuletzt etwas?
    const base = x => x.ordner && x.name.startsWith(x.ordner + '/') ? x.name.slice(x.ordner.length + 1) : x.name;   // der Ordner steht als Ziel darunter
    // Zwei Hälften: erst von der Quelle zum Server, dann vom Server in den Speicher
    function progress(x) {
        const p = x.lauf, put = !!p && p.phase === 'ablegen', part = p && p.gesamt ? p.bytes / p.gesamt : 0;
        const pct = Math.min(99, Math.floor((put ? 50 : 0) + part * 50)), known = !!p && p.gesamt > 0;
        const k = x.id + (put ? 'b' : 'a');
        if (p && (!first || first.k !== k || p.bytes < first.b)) first = { k, b: p.bytes, z: p.zeit };
        const sec = p ? p.zeit - first.z : 0, speed = sec >= 0.4 ? (p.bytes - first.b) / sec : 0;
        const left = speed > 0 && known ? Math.ceil((p.gesamt - p.bytes) / speed) : 0;
        return { balken: true, prozent: known ? pct : null, stand: known ? pct + ' %' : ST.laedt, teile: [put ? 'In den Speicher' : 'Von der Quelle',
            known ? (size(p.bytes) || '0 KB') + ' / ' + size(p.gesamt) : p ? size(p.bytes) : '', speed ? size(speed) + '/s' : '', left > 1 ? (left >= 60 ? Math.ceil(left / 60) + ' min' : left + ' s') : ''] };
    }
    function live(s) {
        if (!s.live) return;
        loadFolders();
        let run = 0;
        const failed = s.liste;
        rows = s.live.filter(x => x.status !== 'fehler').map(x => {
            const art = x.status === 'laedt' || x.status === 'neu' ? 'laeuft' : 'fertig';
            const r = { id: x.id, zeit: x.am, art, symbol: 'herunterladen', titel: base(x), fest: true, ziel: x.ordner || 'Main', stand: ST[x.status] || x.status };
            if (x.status === 'laedt') { Object.assign(r, progress(x)); run = (r.prozent || 0) / 100; }
            if (art === 'fertig') r.bis = Date.now() + (FRESH - x.alter) * 1000;
            return r;
        }).concat(failed.map(f => ({ id: f.id, zeit: f.am, art: 'fehler', symbol: 'herunterladen', titel: f.name, fest: true, ziel: f.ordner || 'Main', stand: ST.fehler, grund: f.grund,
            aktionen: [{ text: 'Noch einmal', tun: () => retry([f.id]) }] })));
        failIds = failed.map(f => f.id);
        all.hidden = failIds.length < 2;
        const text = s.gesamt ? s.gespeichert + ' von ' + s.gesamt + ' gespeichert' + (s.fehler ? ', ' + s.fehler + ' Fehler' : '') + (s.hinweis ? ' – ' + s.hinweis : '') : '';
        setText(sum, s.offen ? text : '');
        sum.hidden = !s.offen;
        total.hidden = !s.offen;   // Gesamtbalken nur, solange etwas offen ist
        total.firstChild.style.width = (s.gesamt ? Math.min(100, (s.gespeichert + s.fehler + run) / s.gesamt * 100) : 0) + '%';
        head.hidden = !s.offen && all.hidden;
        if (was && !s.offen && text) say(text, !!s.fehler);
        was = !!s.offen;
        A.zuletzt('dl', rows, head);
    }
    if ('IntersectionObserver' in window) new IntersectionObserver(en => {
        const now = en[en.length - 1].isIntersecting;
        if (now && !seen && !locked) schedule(0);
        seen = now;
    }).observe($('#mdwBox'));
    A.verweis('einstellungen', 'Download-Einstellungen', () => {
        openSettings();
        const c = $('#mdaCard');
        if (c) { c.scrollIntoView({ block: 'start' }); $('#mdaForm input').focus({ preventScroll: true }); }
    });
    A.verweis('verlauf', 'Verlauf', () => {
        openSettings();
        const l = $('#mdaLog');
        if (!l) return;
        $('#mdaLogLoad').click();
        l.scrollIntoView({ block: 'start' });
        $('#mdaLogWhat').focus({ preventScroll: true });
    });

    function show(s) {
        if (!s) return;
        connected = !!s.verbunden;
        live(s);
        // läuft gerade etwas und der Kasten ist zu sehen: jede Sekunde, sonst seltener
        if (s.offen) schedule(!seen ? 6000 : s.live && s.live.some(x => x.status === 'laedt') ? 1000 : 3000);
        else {
            const bad = new Set(s.liste.map(f => f.name));
            queued.forEach((v, k) => { if (!v.some(n => bad.has(n))) done.add(k); });
            queued.clear();
        }
        A.malen();
    }

    // ---------- Großansicht
    window.mdAblage = {
        folder,   // gewählter Ziel-Ordner ('' = Main, null = Name fehlt) – auch für andere Kästen der Leiste
        ready: () => touched ? Promise.resolve() : ready(),   // vor dem ersten Senden: zuletzt gewählten Ordner abwarten
        lightbox(p, acts) {
            if (!p || !p.dl || !acts) return;
            const b = el('button', { type: 'button', className: 'btn btn-sm mda-lbdl' });
            b._post = p;
            b.addEventListener('click', e => { e.stopPropagation(); save([p]); });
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

    A.malen();
    show(D.stand);
})();
