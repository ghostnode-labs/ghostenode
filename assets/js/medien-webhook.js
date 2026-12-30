/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostMedia-Webhooks – nur im HTML freigeschalteter Konten: Knopf und Häkchen je Bild, Knopf in der Großansicht, Mehrfachauswahl, Sende-Dialog (zwischen den
 * Seitenleisten), Fortschritt und die Liste in den Einstellungen. Eigene Umsetzung. Gemeinsam für beide Galerien: arbeitet nur über die Raster
 * (box._list), das Ereignis md:lightbox und signierte Belege (p.wh). Der Server prüft alles selbst. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    let D;
    try { D = JSON.parse($('#mwhData').textContent); } catch (e) { return; }
    const side = $('#mwhBox');
    if (!side) return;
    // zusätzliche Übersetzungen nur für diese Seite (nicht im öffentlichen Wörterbuch)
    const words = () => {
        if (!D.i18n) return;
        const d = window.SiteDict || (window.SiteDictExtra = window.SiteDictExtra || {});
        Object.entries(D.i18n).forEach(([l, m]) => { d[l] = Object.assign({}, d[l] || {}, m); });
        if (window.GnI18n && window.GnI18n.lang !== 'de') window.GnI18n.set(window.GnI18n.lang);
    };
    words();
    window.addEventListener('load', words);

    const el = (tag, props, kids) => {
        const n = Object.assign(document.createElement(tag), props || {});
        (kids || []).forEach(k => n.append(k));
        return n;
    };
    const own = (tag, text, cls) => { const n = el(tag, { textContent: text, className: cls || '' }); n.dataset.noI18n = ''; return n; };   // Eigennamen nie übersetzen
    const icon = name => window.gnUiEl ? window.gnUiEl(name) : document.createTextNode('');
    const btn = (text, cls, fn) => { const b = el('button', { type: 'button', className: 'btn btn-sm ' + (cls || ''), textContent: text }); if (fn) b.addEventListener('click', fn); return b; };
    const setText = (n, v) => { if (n.textContent !== v) n.textContent = v; };

    function api(act, data) {
        const body = new URLSearchParams();
        body.append('act', act);
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v ?? ''));
        return fetch('medien.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body }).then(async r => {
            let j; try { j = await r.json(); } catch (e) { throw new Error('Unerwartete Antwort (HTTP ' + r.status + ').'); }
            if (!r.ok || j.error) throw Object.assign(new Error(j.error || 'Fehler ' + r.status), { status: r.status });
            return j;
        });
    }

    let hooks = D.hooks || [], jobs = D.jobs || [], timer = 0, selecting = false;
    const sel = new Map();   // Beitrag -> Beitrag
    const pick = new Map();  // Häkchen direkt an den Kacheln: bis zu D.pickMax Bilder = eine Nachricht
    const key = p => p.provider + ':' + p.id;
    const msg = $('#mwhMsg');
    const say = (t, bad, where) => { const m = where || msg; setText(m, t); m.classList.toggle('bad', !!bad); };

    // ---------- Kacheln
    const GRIDS = '#mdResults, #mdFavs, #results, #favBox';
    function decorate(box) {
        const list = box._list || [];
        $$('[data-i]', box).forEach(tile => {
            const p = list[+tile.dataset.i];
            if (!p || !p.wh) return;
            let w = tile.parentNode;
            if (w === box) { w = el('div', { className: 'mwh-wrap' }); tile.replaceWith(w); w.append(tile); }
            w._mwh = p;
            if ($(':scope > .mwh-go', w)) return;
            const b = el('button', { type: 'button', className: 'mwh-go', title: 'An Webhook senden' }, [icon('senden')]);
            b.setAttribute('aria-label', 'An Webhook senden: ' + p.provider + ' ' + p.id);
            b.addEventListener('click', e => { e.stopPropagation(); openDialog([p], b); });
            const c = el('button', { type: 'button', className: 'mwh-tick' }, [icon('haken')]);
            c.setAttribute('aria-label', 'Für Webhook auswählen: ' + p.provider + ' ' + p.id);
            c.addEventListener('click', e => { e.stopPropagation(); togglePick(p); });
            w.append(c, b);
        });
        paint();
    }
    $$(GRIDS).forEach(box => new MutationObserver(() => decorate(box)).observe(box, { childList: true }));
    const wraps = () => $$(GRIDS).flatMap(b => $$('[data-i]', b)).map(t => t.parentNode).filter(w => w._mwh && w.offsetParent !== null);

    document.addEventListener('md:lightbox', e => {
        const p = e.detail && e.detail.post, acts = e.detail && e.detail.acts;
        if (!p || !p.wh || !acts || $('.mwh-lb', acts)) return;
        const b = btn('An Webhook senden', 'mwh-lb', ev => { ev.stopPropagation(); openDialog([p], b); });
        b.prepend(icon('senden'), ' ');
        acts.append(b);
    });

    // ---------- Häkchen an den Kacheln: bis zu zehn Bilder, auch über mehrere Suchen hinweg, und dann gemeinsam senden
    const pCount = el('span', { className: 'mwh-count' });
    const pSend = btn('An Webhook senden', 'btn-gold', () => openDialog([...pick.values()], pSend));
    const bar = el('div', { className: 'mwh-bar', hidden: true }, [pCount, pSend, btn('Auswahl leeren', '', () => { pick.clear(); paint(); })]);
    bar.setAttribute('role', 'group');
    bar.setAttribute('aria-label', 'Auswahl für Webhook');
    pCount.setAttribute('role', 'status');
    ($('.mdl-main') || document.body).append(bar);
    function togglePick(p) {
        if (pick.has(key(p))) pick.delete(key(p));
        else if (pick.size >= D.pickMax) return say('Mehr als ' + D.pickMax + ' Bilder passen nicht in eine Nachricht.', true);
        else pick.set(key(p), p);
        say('');
        paint();
    }

    // ---------- Mehrfachauswahl (eigener Modus; neben „AUSWÄHLEN“ der Ablage gibt es dort zusätzlich den Knopf)
    const bStart = btn('Für Webhook auswählen', '', () => mode(true));
    const count = el('span', { className: 'mwh-count' });
    const bSend = btn('An Webhook senden', 'btn-gold', () => openDialog([...sel.values()], bSend));
    const bAll = btn('Alle sichtbaren', '', () => { wraps().forEach(w => sel.set(key(w._mwh), w._mwh)); paint(); });
    const bDone = btn('Fertig', '', () => mode(false));
    $('#mwhSelBar').append(bStart, count, bAll, bSend, bDone);
    function mode(on) {
        selecting = on;
        sel.clear();
        if (on) { pick.forEach((p, k) => sel.set(k, p)); pick.clear(); }   // schon Angehaktes mitnehmen
        if (on) { const done = $('.mda-selecting') && $$('.mda-tools button').pop(); if (done) done.click(); }
        document.body.classList.toggle('mwh-selecting', on);
        paint();
        (on ? bDone : bStart).focus();
    }
    function paint() {
        bStart.hidden = selecting;
        [count, bAll, bSend, bDone].forEach(n => { n.hidden = !selecting; });
        count.textContent = sel.size + ' ausgewählt';
        bSend.disabled = !sel.size;
        bar.hidden = selecting || !pick.size;
        setText(pCount, pick.size + ' von ' + D.pickMax + ' ausgewählt');
        $$('[data-i]').forEach(t => {
            const w = t.parentNode;
            if (!w._mwh) return;
            const on = selecting && sel.has(key(w._mwh));
            w.classList.toggle('mwh-on', on);
            const c = $(':scope > .mwh-tick', w), picked = pick.has(key(w._mwh));
            if (c) { c.setAttribute('aria-pressed', picked ? 'true' : 'false'); c.classList.toggle('full', !picked && pick.size >= D.pickMax); }
            if (selecting) t.setAttribute('aria-pressed', on ? 'true' : 'false'); else if (!$('.mda-selecting')) t.removeAttribute('aria-pressed');
        });
    }
    document.addEventListener('click', e => {
        if (!selecting) return;
        const tile = e.target.closest('[data-i]');
        if (!tile || !tile.closest(GRIDS)) return;
        e.preventDefault();
        e.stopPropagation();
        const p = tile.parentNode._mwh;
        if (!p) return say('Dieses Medium lässt sich nicht senden.', true);
        if (sel.has(key(p))) sel.delete(key(p)); else sel.set(key(p), p);
        paint();
    }, true);
    const tools = $('.mda-tools');   // Auswahl-Leiste der Ablage (nur Besitzerin): dort ebenfalls anbieten
    if (tools) {
        const b = btn('An Webhook senden', '', () => {
            const list = $$('.mda-wrap.on').map(w => w._mwh).filter(Boolean);
            if (!list.length) return say('Nichts ausgewählt, das sich senden lässt.', true);
            openDialog(list, b);
        });
        tools.insertBefore(b, tools.lastElementChild);
    }

    // ---------- Dialog
    let dlg = null, back = null;
    function closeDialog() {
        if (!dlg) return;
        dlg.remove(); dlg = null;
        $$('.mdl-left, .mdl-right').forEach(a => { a.inert = !!($('#lb:not([hidden]), #mdLb:not([hidden])')); });
        if (back && back.isConnected) back.focus({ preventScroll: true });
    }
    /** eigene Dateien: Vorschau und ausdrückliche Bestätigung; ohne sie wird der Auftrag abgebrochen */
    function confirmDialog(c) {
        const tick = el('input', { type: 'checkbox' }), info = el('p', { className: 'mwh-msg' });
        info.setAttribute('role', 'alert');
        const go = el('button', { type: 'submit', className: 'btn btn-gold', textContent: 'Bestätigen und senden', disabled: true });
        // Haken und Knopf erst, wenn wirklich alle Vorschauen zu sehen sind
        tick.disabled = true;
        let left = c.dateien.length, broken = false;
        // selbst holen (nicht per Bild-Adresse): sonst fängt medien-box.js Fehler ab und zeigt einen Platzhalter, der wie „geladen“ aussieht
        const fail = () => {
            if (broken) return;
            broken = true; tick.disabled = true; tick.checked = false; go.disabled = true;
            say('Nicht alle Vorschaubilder ließen sich laden – es wird nichts gesendet.', true, info);
        };
        const imgs = c.dateien.map(f => {
            const i = el('img', { alt: f.name, width: 120, height: 120 });
            i.addEventListener('load', () => { if (i.naturalWidth > 0 && --left === 0 && !broken) tick.disabled = false; }, { once: true });
            i.addEventListener('error', fail);
            const get = tries => fetch(f.bild, { credentials: 'same-origin', cache: 'no-store' }).then(r => {
                if (r.status === 503 && tries < 8) return void setTimeout(() => { if (i.isConnected) get(tries + 1); }, 1500);   // noch in Arbeit
                if (!r.ok || !/^image\//.test(r.headers.get('content-type') || '')) return fail();
                return r.blob().then(b => { i.src = URL.createObjectURL(b); });
            }).catch(fail);
            get(0);
            return i;
        });
        const ready = () => { go.disabled = !tick.checked || broken || left > 0; };
        tick.addEventListener('change', ready);
        const stop = () => { api('wh_cancel', { job: c.job }).then(show).catch(x => say(x.message, true)); };
        const form = el('form', { className: 'mwh-dlgbox' }, [
            el('h2', { id: 'mwhDlgT', textContent: 'Vor dem Senden bestätigen' }),
            el('ul', { className: 'mwh-files' }, c.dateien.map((f, n) => el('li', {}, [imgs[n], own('small', f.name)]))),
            el('label', { className: 'mwh-check' }, [tick, el('span', { textContent: c.text })]),
            info,
            el('div', { className: 'mwh-acts' }, [go, btn('Abbrechen', '', () => { closeDialog(); stop(); })])]);
        form.addEventListener('submit', e => {
            e.preventDefault();
            go.disabled = true;
            api('wh_confirm', { job: c.job, code: c.code, ok: tick.checked ? 1 : '' }).then(r => { closeDialog(); say(r.msg); show(r); clearTimeout(timer); poll(); })
                .catch(x => { ready(); say(x.message, true, info); });
        });
        mount(form, stop);
        $('button[type=button]', form).focus();
    }
    /** Dialog zwischen die Seitenleisten hängen; $onDismiss bei Escape bzw. Klick daneben */
    function mount(form, onDismiss) {
        dlg = el('div', { className: 'mwh-dlg' }, [form]);
        dlg.setAttribute('role', 'dialog');
        dlg.setAttribute('aria-modal', 'true');
        dlg.setAttribute('aria-labelledby', 'mwhDlgT');
        dlg._dismiss = onDismiss || null;
        dlg.addEventListener('click', e => { if (e.target === dlg) dismiss(); e.stopPropagation(); });
        document.body.append(dlg);
        $$('.mdl-left, .mdl-right').forEach(a => { a.inert = true; });
    }
    function dismiss() { const f = dlg && dlg._dismiss; closeDialog(); if (f) f(); }

    function openDialog(posts, from) {
        closeDialog();
        if (!posts.length) return;
        if (posts.length > D.selMax) return say('Höchstens ' + D.selMax + ' Bilder auf einmal – bitte weniger auswählen.', true);
        back = from;
        const limited = posts.some(p => p.whs !== 1), sfwOnly = posts.some(p => p.whx === 1);
        const once = [...crypto.getRandomValues(new Uint8Array(16))].map(x => x.toString(16).padStart(2, '0')).join('');   // je Dialog: Doppelklick reiht nicht doppelt ein
        const active = hooks.filter(h => h.aktiv);
        const boxes = [];
        const list = el('ul', { className: 'mwh-pick' }, active.map(h => {
            const c = el('input', { type: 'checkbox', value: h.id, disabled: (limited && !h.n) || (sfwOnly && h.n) });
            boxes.push(c);
            const lab = el('label', { className: 'mwh-check' }, [c, own('b', h.name)]);
            if (h.n) lab.append(el('span', { className: 'mwh-tag', textContent: D.tag }));
            if (c.disabled) lab.append(el('small', { textContent: 'Für diese Auswahl nicht möglich.' }));
            return el('li', {}, [lab]);
        }));
        const text = el('textarea', { maxLength: D.textMax, rows: 3 });
        const src = el('input', { type: 'checkbox', checked: true }), spoil = el('input', { type: 'checkbox' });
        const info = el('p', { className: 'mwh-msg' });
        info.setAttribute('role', 'alert');
        const send = el('button', { type: 'submit', className: 'btn btn-gold', textContent: 'Senden' });
        const form = el('form', { className: 'mwh-dlgbox' }, [
            el('h2', { id: 'mwhDlgT', textContent: 'An Webhook senden' }),
            el('p', { className: 'mwh-note', textContent: 'Bilder: ' + posts.length + ' · Discord ist ein US-Anbieter (US CLOUD Act).' }),
            active.length ? list : el('p', { textContent: 'Noch kein eingeschalteter Webhook in deiner Liste.' }),
            el('label', { className: 'mwh-field' }, [el('span', { textContent: 'Text (freiwillig)' }), text]),
            el('label', { className: 'mwh-check' }, [src, el('span', { textContent: 'Quelle und Urheber mitsenden' })]),
            el('label', { className: 'mwh-check' }, [spoil, el('span', { textContent: 'Als Spoiler' })]),
            info,
            el('div', { className: 'mwh-acts' }, [send, btn('Liste verwalten', '', () => { closeDialog(); manage(); }), btn('Abbrechen', '', closeDialog)])]);
        send.disabled = !active.length;
        form.addEventListener('submit', e => {
            e.preventDefault();
            const ids = boxes.filter(c => c.checked).map(c => +c.value);
            if (!ids.length) return say('Bitte mindestens einen Webhook ankreuzen.', true, info);
            send.disabled = true;
            say('Wird gesendet …', false, info);
            api('wh_send', { einmal: once, tokens: JSON.stringify(posts.map(p => p.wh)), hooks: JSON.stringify(ids), text: text.value, quelle: src.checked ? 1 : '', spoiler: spoil.checked ? 1 : '' }).then(r => {
                closeDialog();
                if (selecting) mode(false);
                else if (from === pSend) { pick.clear(); paint(); }
                say(r.msg);
                show(r);
                if (r.bestaetigen) return confirmDialog(r.bestaetigen);
                clearTimeout(timer); poll();   // Senden übernimmt der Fortschritts-Abruf – gleich anstoßen
            }).catch(x => { send.disabled = false; say(x.message, true, info); });
        });
        mount(form);
        (boxes.find(c => !c.disabled) || text).focus();
    }
    // Tasten gehören dem Dialog (vor Großansicht und Auswahl)
    window.addEventListener('keydown', e => {
        if (!dlg) return;
        if (e.shiftKey && (e.key === 'P' || e.key === 'p') && !/^(INPUT|TEXTAREA)$/.test(document.activeElement.tagName)) return dismiss();   // Panik-Taste geht weiter
        e.stopPropagation();
        if (e.key === 'Escape') { e.preventDefault(); dismiss(); }
        else if (e.key === 'Tab') {
            const f = $$('button, input, textarea', dlg).filter(x => !x.disabled && x.offsetParent !== null);
            const i = f.indexOf(document.activeElement);
            e.preventDefault();
            f[(i + (e.shiftKey ? -1 : 1) + f.length) % f.length].focus();
        }
    }, true);

    // ---------- Fortschritt
    const jobList = $('#mwhJobs');
    function renderJobs() {
        jobList.replaceChildren(...jobs.map(j => {
            const open = j.status === 'offen';
            const li = el('li', { className: open ? 'st-offen' : j.fehler ? 'st-fehler' : '' }, [
                el('b', { textContent: j.gesendet + ' von ' + j.gesamt + ' gesendet' }),
                el('span', { textContent: open ? 'Läuft' : j.status === 'abgebrochen' ? 'Abgebrochen' : j.fehler || j.abbruch || j.unklar ? 'Mit Fehlern' : 'Fertig' })]);
            if (j.hinweis) li.append(el('small', { textContent: j.hinweis }));
            if (j.grund && (j.fehler || j.abbruch || j.unklar || open)) li.append(el('small', { className: 'mwh-err', textContent: j.grund }));
            if (j.unklar) li.append(el('small', { className: 'mwh-err', textContent: 'Unklar: ' + j.unklar }));
            if (!open && j.nochmal) li.append(btn('Noch einmal senden', 'mwh-again', () => api('wh_retry', { job: j.id }).then(r => { say(r.msg); show(r); clearTimeout(timer); poll(); }).catch(x => say(x.message, true))));
            if (open) li.append(btn('Abbrechen', 'mwh-stop', () => api('wh_cancel', { job: j.id }).then(show).catch(x => say(x.message, true))));
            return li;
        }));
    }
    function show(r) {
        if (r.jobs) { jobs = r.jobs; renderJobs(); }
        if (r.hooks) { hooks = r.hooks; renderList(); }
        clearTimeout(timer);
        if (jobs.some(j => j.status === 'offen')) timer = setTimeout(poll, 2000);
    }
    function poll() {
        if (document.hidden || document.querySelector('.gn-lock')) { timer = setTimeout(poll, 5000); return; }
        api('wh_status').then(show).catch(x => { if (![401, 403, 423].includes(x.status)) timer = setTimeout(poll, 10000); say(x.message, true); });
    }

    // ---------- Liste in den Einstellungen
    const form = $('#mwhForm'), ul = $('#mwhList'), cardMsg = $('#mwhCardMsg'), reset = $('#mwhReset');
    const age = form && $('.mwh-age', form);
    const when = t => t ? new Date(t * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }) : '–';
    function manage() {
        const t = $('[data-tab="mysettings"]') || $('[data-tab="settings"]');
        if (t) t.click();
        const c = $('#mwhCard');
        if (c) { c.scrollIntoView({ block: 'start' }); form.elements.name.focus({ preventScroll: true }); }
    }
    $('#mwhManage').addEventListener('click', manage);
    function edit(h) {
        form.elements.id.value = h ? h.id : '';
        form.elements.name.value = h ? h.name : '';
        form.elements.url.value = '';
        form.elements.url.placeholder = h ? 'leer lassen = behalten (' + h.maske + ')' : '';
        form.elements.url.required = !h;
        form.elements.absender.value = h ? h.absender : '';
        form.elements.aktiv.checked = h ? h.aktiv : true;
        if (age) { form.elements.bereich.value = h && h.n ? 'nsfw' : 'sfw'; form.elements.alter_ok.checked = false; area(); }
        setText($('#mwhFormT'), h ? 'Webhook bearbeiten' : 'Neuer Webhook');
        reset.hidden = !h;
        if (h) form.elements.name.focus();
    }
    function area() { age.hidden = form.elements.bereich.value !== 'nsfw'; }
    function act(name, data) {
        return api(name, data).then(r => { if (r.hooks) { hooks = r.hooks; renderList(); } if (r.msg) say(r.msg, r.bad, cardMsg); return r; }).catch(x => say(x.message, true, cardMsg));
    }
    function renderList() {
        if (!ul) return;
        ul.replaceChildren(...(hooks.length ? hooks.map((h, i) => {
            const li = el('li', { className: h.aktiv ? '' : 'mwh-off' });
            const head = el('div', { className: 'mwh-head' }, [own('b', h.name), el('span', { className: 'mwh-tag', textContent: h.n ? D.tag : 'SFW' }), own('code', h.maske)]);
            const meta = el('small', { textContent: (h.aktiv ? 'An' : 'Aus') + ' · Zuletzt benutzt: ' + when(h.used) });
            li.append(head, meta);
            if (h.fehler) li.append(el('small', { className: 'mwh-err', textContent: h.fehler }));
            const up = el('button', { type: 'button', className: 'btn btn-sm', disabled: i === 0 }, ['↑']), down = el('button', { type: 'button', className: 'btn btn-sm', disabled: i === hooks.length - 1 }, ['↓']);
            up.setAttribute('aria-label', 'Nach oben'); down.setAttribute('aria-label', 'Nach unten');
            up.addEventListener('click', () => act('wh_move', { id: h.id, dir: -1 }));
            down.addEventListener('click', () => act('wh_move', { id: h.id, dir: 1 }));
            li.append(el('div', { className: 'mwh-acts' }, [btn('Testnachricht senden', '', () => act('wh_test', { id: h.id })), btn('Bearbeiten', '', () => edit(h)), up, down,
                btn('Löschen', '', () => { if (window.confirm('Diesen Webhook löschen?')) act('wh_delete', { id: h.id }).then(() => edit(null)); })]));
            return li;
        }) : [el('li', { textContent: 'Noch keine Webhooks.' })]));
    }
    if (form) {
        form.addEventListener('submit', e => {
            e.preventDefault();
            const f = form.elements;
            act('wh_save', { id: f.id.value, name: f.name.value, url: f.url.value, absender: f.absender.value, aktiv: f.aktiv.checked ? 1 : '', bereich: f.bereich.value,
                alter_ok: f.alter_ok && f.alter_ok.checked ? 1 : '' }).then(r => { if (r) edit(null); });
        });
        reset.addEventListener('click', () => edit(null));
        if (age) form.elements.bereich.addEventListener('change', area);
        edit(null);
        const logBox = $('#mwhLogBox'), log = $('#mwhLog');
        logBox.addEventListener('toggle', () => {
            if (!logBox.open) return;
            api('wh_log').then(r => log.replaceChildren(...(r.verlauf.length ? r.verlauf.map(v => {
                const li = el('li', { className: v.ok ? '' : 'st-fehler' }, [own('b', v.name), el('span', { textContent: v.ok ? 'Bilder: ' + v.bilder : 'Fehler' })]);
                li.append(el('small', { textContent: (v.n ? D.tag : 'SFW') + ' · ' + when(v.at) + (v.hinweis ? ' · ' + v.hinweis : '') }));
                return li;
            }) : [el('li', { textContent: 'Keine Einträge.' })]))).catch(x => say(x.message, true, cardMsg));
        });
    }

    const audit = $('#mwhAuditBox');
    const auditPage = n => api('wh_audit', { seite: n }).then(r => {
        $('#mwhAudit').replaceChildren(...(r.protokoll.length ? r.protokoll.map(v => {
            const li = el('li', {}, [own('b', v.wer), el('span', { textContent: v.was })]);
            li.append(own('small', v.detail + ' · ' + when(v.at)));
            return li;
        }) : [el('li', { textContent: 'Keine Einträge.' })]));
        const nav = [];
        if (r.seite > 1) nav.push(btn('Neuere', '', () => auditPage(r.seite - 1)));
        if (r.mehr) nav.push(btn('Ältere', '', () => auditPage(r.seite + 1)));
        $('#mwhAuditNav').replaceChildren(...nav);
    }).catch(x => say(x.message, true, cardMsg));
    if (audit) audit.addEventListener('toggle', () => { if (audit.open) auditPage(1); });

    renderList();
    renderJobs();
    paint();
    show({});
})();
