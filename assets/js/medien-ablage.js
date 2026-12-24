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
            let j; try { j = await r.json(); } catch (e) { throw new Error('Unerwartete Antwort (HTTP ' + r.status + ').'); }
            if (!r.ok || j.error) throw Object.assign(new Error(j.error || 'Fehler ' + r.status), { status: r.status });
            return j;
        });
    }

    let connected = !!D.verbunden, selecting = false, last = null, timer = 0;
    const sel = new Map();      // Beitrag -> Belege
    const done = new Set();     // in dieser Sitzung gespeichert
    const queued = new Map();   // eingereiht: Beitrag -> Namen
    const key = p => p.provider + ':' + p.id;
    // Gesperrte Sitzung (423): nicht weiter fragen (jede Anfrage stünde im Protokoll); weiter erst nach dem Entsperren
    let locked = false, recentStale = false;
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
    const fails = el('details', { className: 'mda-fails', hidden: true });
    bar.append(el('div', { className: 'mda-line' }, [hint, toSettings, bStart, tools]), info, fails);

    function say(text, bad) { info.textContent = text; info.classList.toggle('bad', !!bad); }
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
        if (e.shiftKey && (e.key === 'P' || e.key === 'p') && !typing(document.activeElement)) { clearTimeout(timer); sel.clear(); selecting = false; paint(); return; }   // Panik geht vor
        const lb = $('#mdLb') || $('#lb');
        if (e.key === 'Escape' && selecting && (!lb || lb.hidden)) mode(false);
    }, true);

    // ---------- Einreihen & Stand
    function one(p) { send(p.dl.f.map(f => f.t), new Map([[key(p), p.dl.f.map(f => f.n)]])); }
    function send(tokens, names, after) {
        api('ablage_add', { tokens: JSON.stringify(tokens) }).then(r => {
            names.forEach((v, k) => queued.set(k, v));
            if (after) after();
            const extra = (r.schon ? ', ' + r.schon + ' schon vorhanden' : '') + (r.abgelehnt ? ', ' + r.abgelehnt + ' abgelehnt' : '');
            say(r.neu + ' eingereiht' + extra, !r.neu && !!r.abgelehnt);
            schedule(2500);
            refreshRecent();
        }).catch(x => say(x.message, true));
    }
    function schedule(ms) {
        clearTimeout(timer);
        timer = setTimeout(() => {
            if (document.hidden) return schedule(8000);
            if (locked || lockLayer()) { locked = true; return; }
            api('ablage_status').then(r => show(r.stand)).catch(x => { if (x.status === 423) locked = true; else schedule(30000); });
        }, ms);
    }
    function resume() {
        if (document.hidden || lockLayer() || (!locked && !recentStale)) return;
        if (locked) { locked = false; schedule(0); }
        if (recentStale) { recentStale = false; loadRecent(); }
    }
    window.addEventListener('focus', resume);
    document.addEventListener('visibilitychange', resume);
    new MutationObserver(ms => { if (ms.some(m => [...m.removedNodes].some(n => n.classList && n.classList.contains('gn-lock')))) resume(); }).observe(document.body, { childList: true });
    // ---------- Rechte Leiste: die letzten Downloads (einmal, sobald sichtbar; danach nur, wenn ein Stapel fertig ist)
    const recent = $('#mdaRecentList');
    let recentSeen = false;
    function refreshRecent() { if (recentSeen) loadRecent(); }
    function loadRecent() {
        if (lockLayer()) { recentStale = true; return; }
        api('ablage_verlauf', { was: 'alle', vor: 0 }).then(r => {
            const ST = { neu: 'Wartet', laedt: 'Lädt gerade', fertig: 'Gespeichert', da: 'War schon da', fehler: 'Fehler' };
            recent.replaceChildren(...r.liste.slice(0, 5).map(x => {
                const name = el('b', { textContent: x.name });
                name.dataset.noI18n = '';
                return el('li', { className: 'st-' + x.status }, [name, el('span', { className: 'mda-logst', textContent: ST[x.status] || x.status })]);
            }));
            if (!r.liste.length) recent.append(el('li', { textContent: 'Keine Einträge.' }));
        }).catch(x => {
            if (x.status === 423) locked = recentStale = true;
            recent.replaceChildren(el('li', { className: 'mda-logerr', textContent: x.message }));
        });
    }
    if (recent) {
        if ('IntersectionObserver' in window) new IntersectionObserver((en, o) => { if (en.some(x => x.isIntersecting)) { o.disconnect(); recentSeen = true; loadRecent(); } }).observe($('#mdaRecent'));
        $('#mdaRecentAll').addEventListener('click', () => {
            toSettings.click();   // Reiter „Einstellungen“
            const l = $('#mdaLog');
            if (!l) return;
            $('#mdaLogLoad').click();
            l.scrollIntoView({ block: 'start' });
            $('#mdaLogWhat').focus({ preventScroll: true });
        });
    }

    function show(s) {
        if (!s) return;
        connected = !!s.verbunden;
        if (s.gesamt) say(s.gespeichert + ' von ' + s.gesamt + ' gespeichert' + (s.fehler ? ', ' + s.fehler + ' Fehler' : '') + (s.hinweis ? ' – ' + s.hinweis : ''), !!s.fehler);
        fails.hidden = !s.liste.length;
        if (s.liste.length) {
            const retry = ids => api('ablage_retry', { ids: JSON.stringify(ids) }).then(r => { show(r.stand); schedule(2500); refreshRecent(); }).catch(x => say(x.message, true));
            fails.replaceChildren(el('summary', { textContent: 'Fehler ansehen (' + s.liste.length + ')' }),
                el('ul', {}, s.liste.map(f => el('li', {}, [el('span', { textContent: f.name + ': ' + f.grund }), btn('Noch einmal', '', () => retry([f.id]))]))),
                btn('Alle noch einmal', '', () => retry(s.liste.map(f => f.id))));
        }
        if (s.offen) schedule(6000);
        else {
            const bad = new Set(s.liste.map(f => f.name));
            queued.forEach((v, k) => { if (!v.some(n => bad.has(n))) done.add(k); });
            if (recentSeen && queued.size) loadRecent();
            queued.clear();
        }
        paint();
    }

    // ---------- Großansicht
    window.mdAblage = {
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
        const ST = { neu: 'Wartet', laedt: 'Lädt gerade', fertig: 'Gespeichert', da: 'War schon da', fehler: 'Fehler' };
        const size = b => b >= 1048576 ? (b / 1048576).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB' : b > 0 ? Math.ceil(b / 1024) + ' KB' : '';
        let lastId = 0, run = 0;
        const row = r => {
            const li = el('li', { className: 'st-' + r.status }, [el('b', { textContent: r.name }), el('span', { className: 'mda-logst', textContent: ST[r.status] || r.status }),
                el('small', { textContent: [r.quelle, size(r.bytes), new Date(r.am * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' })].filter(Boolean).join(' · ') })]);
            li.querySelector('b').dataset.noI18n = '';
            if (r.grund && r.status !== 'fertig' && r.status !== 'da') li.append(el('small', { className: 'mda-logerr', textContent: r.grund }));
            if (r.status === 'fehler') li.append(btn('Noch einmal', '', () => api('ablage_retry', { ids: JSON.stringify([r.id]) }).then(x => { show(x.stand); load(false); refreshRecent(); }).catch(x => say(x.message, true))));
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
