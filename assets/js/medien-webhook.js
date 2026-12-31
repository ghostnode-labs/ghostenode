/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostMedia-Webhooks – nur im HTML freigeschalteter Konten: Aktion „An Webhook senden“ der gemeinsamen Auswahl (medien-auswahl.js), Knopf je
 * Kachel und in der Großansicht, Sende-Dialog (zwischen den Seitenleisten), Sendungen in „Zuletzt“ und die Liste in den Einstellungen. Eigene
 * Umsetzung. Gemeinsam für beide Galerien: das Ereignis md:lightbox und signierte Belege (p.wh). Der Server prüft alles selbst. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    let D;
    try { D = JSON.parse($('#mwhData').textContent); } catch (e) { return; }
    const A = window.mdAuswahl;
    if (!A) return;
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

    let hooks = D.hooks || [], jobs = D.jobs || [], timer = 0;
    const say = (t, bad, where) => { if (!where) return A.melden(t, bad); setText(where, t); where.classList.toggle('bad', !!bad); };

    document.addEventListener('md:lightbox', e => {
        const p = e.detail && e.detail.post, acts = e.detail && e.detail.acts;
        if (!p || !p.wh || !acts || $('.mwh-lb', acts)) return;
        const b = btn('An Webhook senden', 'mwh-lb', ev => { ev.stopPropagation(); openDialog([p], b); });
        b.prepend(icon('senden'), ' ');
        acts.append(b);
    });

    // ---------- Aktion der gemeinsamen Auswahl und Schnellknopf je Kachel
    A.aktion({
        id: 'senden', text: 'An Webhook senden', symbol: 'senden',
        kann: p => !!p.wh,
        nicht: n => n === 1 ? '1 gewählter Beitrag geht nicht an Webhooks.' : n + ' gewählte Beiträge gehen nicht an Webhooks.',
        aus(posts) {
            if (posts.length > D.selMax) return 'Höchstens ' + D.selMax + ' Bilder auf einmal – bitte weniger auswählen.';
            const own = posts.filter(p => p.priv || p.provider === 'eigen').length;   // brauchen eine Bestätigung: der Server nimmt davon nur wenige je Auftrag
            return own > D.boxMax ? 'Davon gehen höchstens ' + D.boxMax + ' auf einmal, bitte weniger auswählen.' : '';
        },
        tun: (posts, from) => openDialog(posts, from),
        kachel(mitte, p) {
            const b = el('button', { type: 'button', className: 'mwh-go', title: 'An Webhook senden' }, [icon('senden')]);
            b.setAttribute('aria-label', 'An Webhook senden: ' + p.provider + ' ' + p.id);
            b.addEventListener('click', e => { e.stopPropagation(); openDialog([p], b); });
            mitte.append(b);
        },
    });

    // Zielarten: Anzeigename; nur Discord ist als US-Anbieter gekennzeichnet
    const ARTEN = { discord: 'Discord', chat: 'GhostChat', telegram: 'Telegram', web: 'Eigene Adresse' };
    const artText = a => a === 'discord' ? 'Discord · US-Anbieter (US CLOUD Act)' : ARTEN[a] || a;

    // ---------- Dialog
    let dlg = null, back = null;
    function closeDialog() {
        if (!dlg) return;
        dlg.remove(); dlg = null;
        $$('.mdl-left, .mdl-right').forEach(a => { a.inert = !!($('#lb:not([hidden]), #mdLb:not([hidden])')); });
        if (back && back.isConnected) back.focus({ preventScroll: true });
    }
    /** eigene Dateien: Vorschau und ausdrückliche Bestätigung; ohne sie wird der Auftrag abgebrochen */
    function confirmDialog(c, posts) {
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
            api('wh_confirm', { job: c.job, code: c.code, ok: tick.checked ? 1 : '' }).then(r => { closeDialog(); A.weg(posts); show(r); clearTimeout(timer); poll(); })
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
        back = from;
        const limited = posts.some(p => p.whs !== 1), sfwOnly = posts.some(p => p.whx === 1);
        const once = [...crypto.getRandomValues(new Uint8Array(16))].map(x => x.toString(16).padStart(2, '0')).join('');   // je Dialog: Doppelklick reiht nicht doppelt ein
        const active = hooks.filter(h => h.aktiv);
        const boxes = [];
        const list = el('ul', { className: 'mwh-pick' }, active.map(h => {
            const c = el('input', { type: 'checkbox', value: h.id, disabled: (limited && !h.n) || (sfwOnly && h.n) });
            boxes.push(c);
            const lab = el('label', { className: 'mwh-check' }, [c, own('b', h.name)]);
            c.dataset.art = h.art;
            const us = el('small', { textContent: artText(h.art) });   // Zielart (und US-Hinweis) beim einzelnen Ziel
            if (h.n) lab.append(el('span', { className: 'mwh-tag', textContent: D.tag }));
            lab.append(us);
            if (c.disabled) lab.append(el('small', { textContent: 'Für diese Auswahl nicht möglich.' }));
            return el('li', {}, [lab]);
        }));
        const text = el('textarea', { maxLength: D.textMax, rows: 3 });
        const src = el('input', { type: 'checkbox', checked: true }), spoil = el('input', { type: 'checkbox' });
        const info = el('p', { className: 'mwh-msg' });
        info.setAttribute('role', 'alert');
        // mehr, als in eine Nachricht passt: vorher sagen, wie viele es werden
        const parts = el('p', { className: 'mwh-note mwh-parts', hidden: posts.length <= D.proMsg });
        parts.setAttribute('role', 'status');
        const count = () => setText(parts, posts.length + ' Bilder, das werden ' + Math.ceil(posts.length / D.proMsg) + ' Nachrichten' + (boxes.filter(c => c.checked).length > 1 ? ' je Webhook.' : '.'));
        const spoilHint = el('p', { className: 'mwh-note', textContent: 'GhostChat kennt keinen Spoiler.', hidden: true });
        const artCheck = () => {
            const chat = boxes.some(c => c.checked && c.dataset.art === 'chat');
            spoil.disabled = chat; if (chat) spoil.checked = false;
            spoilHint.hidden = !chat;
        };
        const send = el('button', { type: 'submit', className: 'btn btn-gold', textContent: 'Senden' });
        const form = el('form', { className: 'mwh-dlgbox' }, [
            el('h2', { id: 'mwhDlgT', textContent: 'An Webhook senden' }),
            el('p', { className: 'mwh-note', textContent: 'Bilder: ' + posts.length, hidden: posts.length > D.proMsg }),
            parts,
            active.length ? el('h3', { className: 'mwh-ziel', textContent: 'Ziel' }) : '',
            active.length ? list : el('p', { textContent: 'Noch kein eingeschalteter Webhook in deiner Liste.' }),
            el('label', { className: 'mwh-field' }, [el('span', { textContent: 'Text (freiwillig)' }), text]),
            el('label', { className: 'mwh-check' }, [src, el('span', { textContent: 'Quelle und Urheber mitsenden' })]),
            el('label', { className: 'mwh-check' }, [spoil, el('span', { textContent: 'Als Spoiler' })]),
            spoilHint,
            info,
            el('div', { className: 'mwh-acts' }, [send, btn('Liste verwalten', '', () => { closeDialog(); manage(); }), btn('Abbrechen', '', closeDialog)])]);
        send.disabled = !active.length;
        list.addEventListener('change', () => { count(); artCheck(); });
        count();
        form.addEventListener('submit', e => {
            e.preventDefault();
            const ids = boxes.filter(c => c.checked).map(c => +c.value);
            if (!ids.length) return say('Bitte mindestens einen Webhook ankreuzen.', true, info);
            send.disabled = true;
            say('Wird gesendet …', false, info);
            api('wh_send', { einmal: once, tokens: JSON.stringify(posts.map(p => p.wh)), hooks: JSON.stringify(ids), text: text.value, quelle: src.checked ? 1 : '', spoiler: spoil.checked ? 1 : '' }).then(r => {
                closeDialog();
                show(r);
                if (r.bestaetigen) return confirmDialog(r.bestaetigen, posts);   // erst nach der Bestätigung abwählen
                A.weg(posts);
                A.melden(r.msg, false, r.msg !== 'Schon eingereiht.');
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

    // ---------- Sendungen in „Zuletzt“
    const FRESH = 120;   // so lange (Sekunden) bleibt eine fertige Sendung stehen; danach steht sie nur im Verlauf
    const WHY = { 'Not-Aus.': 'Durch den Not-Aus gestoppt.', 'Recht entzogen.': 'Gestoppt, weil das Recht entzogen wurde.', 'Nicht bestätigt.': 'Nicht bestätigt – nichts gesendet.' };
    function row(j) {
        const open = j.status === 'offen', bad = !open && (j.status === 'abgebrochen' || j.fehler || j.abbruch || j.unklar);
        const r = { id: j.id, zeit: j.am, art: open ? 'laeuft' : bad ? 'fehler' : 'fertig', symbol: 'senden', titel: j.bilder === 1 ? '1 Bild' : j.bilder + ' Bilder', ziel: (j.ziele || []).join(', '), teile: [], aktionen: [] };
        const count = j.gesendet + ' von ' + j.gesamt + ' gesendet';
        if (open) {
            r.stand = 'Wird gesendet'; r.balken = true; r.prozent = j.gesamt ? Math.floor(j.gesendet / j.gesamt * 100) : null;
            r.teile.push(count);
            r.aktionen.push({ text: 'Abbrechen', tun: () => api('wh_cancel', { job: j.id }).then(show).catch(x => say(x.message, true)) });
        } else if (bad) {
            r.grund = WHY[j.grund] || j.grund || 'Abgebrochen.';
            if (j.gesendet) r.teile.push(count);
            if (j.nochmal) r.aktionen.push({ text: 'Noch einmal senden', tun: () => api('wh_retry', { job: j.id }).then(x => { show(x); clearTimeout(timer); poll(); }).catch(x => say(x.message, true)) });
        } else { r.stand = 'Gesendet'; r.bis = Date.now() + (FRESH - j.alter) * 1000; }
        if (j.hinweis) r.teile.push(j.hinweis);
        return r;
    }
    function renderJobs() { A.zuletzt('wh', jobs.map(row)); }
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
    A.verweis('webhooks', 'Webhooks verwalten', manage);
    A.verweis('verlauf', 'Verlauf', () => {
        const box = $('#mwhLogBox');
        if (!box) return;
        if (!$('#mdaLog')) { manage(); box.scrollIntoView({ block: 'start' }); $('summary', box).focus({ preventScroll: true }); }
        box.open = true;
    });
    /** nur die Felder der gewählten Zielart zeigen; Verstecktes wird nicht mitgeschickt und blockiert nicht */
    function felder() {
        const art = form.elements.art.value, neu = !form.elements.id.value;
        $$('#mwhCard [data-art]').forEach(n => {
            n.hidden = !n.dataset.art.split(' ').includes(art);
            $$('input, select', n).forEach(i => { i.disabled = n.hidden; });
        });
        form.elements.url.required = neu && (art === 'discord' || art === 'web');
        ['token', 'chat'].forEach(k => { form.elements[k].required = neu && art === 'telegram'; });
        if (form.elements.raum) form.elements.raum.required = neu && art === 'chat';
        if (age) area();
    }
    function edit(h) {
        const f = form.elements;
        f.id.value = h ? h.id : '';
        f.art.value = h ? h.art : 'discord';
        f.art.disabled = !!h;   // die Art eines Eintrags bleibt
        f.name.value = h ? h.name : '';
        ['url', 'token', 'chat', 'thema', 'geheim'].forEach(k => { f[k].value = ''; f[k].placeholder = h ? 'leer lassen = behalten' : ''; });
        if (h && h.art === 'discord') f.url.placeholder = 'leer lassen = behalten (' + h.maske + ')';
        f.ohne_sig.checked = false;
        if (f.raum) f.raum.value = '';
        f.absender.value = h ? h.absender : '';
        f.aktiv.checked = h ? h.aktiv : true;
        if (age) { f.bereich.value = h && h.n ? 'nsfw' : 'sfw'; f.alter_ok.checked = false; }
        felder();
        setText($('#mwhFormT'), h ? 'Webhook bearbeiten' : 'Neuer Webhook');
        reset.hidden = !h;
        if (h) f.name.focus();
    }
    function area() { age.hidden = form.elements.art.value !== 'discord' || form.elements.bereich.value !== 'nsfw'; }
    function act(name, data) {
        return api(name, data).then(r => { if (r.hooks) { hooks = r.hooks; renderList(); } if (r.msg) say(r.msg, r.bad, cardMsg); return r; }).catch(x => say(x.message, true, cardMsg));
    }
    function renderList() {
        if (!ul) return;
        ul.replaceChildren(...(hooks.length ? hooks.map((h, i) => {
            const li = el('li', { className: h.aktiv ? '' : 'mwh-off' });
            const head = el('div', { className: 'mwh-head' }, [own('b', h.name), el('span', { className: 'mwh-tag', textContent: h.n ? D.tag : 'SFW' }), h.maske ? own('code', h.maske) : '']);
            const art = el('small', { textContent: artText(h.art) });
            const meta = el('small', { textContent: (h.aktiv ? 'An' : 'Aus') + ' · Zuletzt benutzt: ' + when(h.used) });
            li.append(head, art, meta);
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
            const v = k => f[k] && !f[k].disabled ? f[k].value : '';
            act('wh_save', { id: f.id.value, art: f.art.value, name: f.name.value, url: v('url'), token: v('token'), chat: v('chat'), thema: v('thema'), geheim: v('geheim'),
                ohne_sig: f.ohne_sig.checked && !f.ohne_sig.disabled ? 1 : '', raum: v('raum'), absender: v('absender'), aktiv: f.aktiv.checked ? 1 : '',
                bereich: f.art.value === 'discord' ? f.bereich.value : 'sfw', alter_ok: f.alter_ok && f.alter_ok.checked ? 1 : '' }).then(r => { if (r) edit(null); });
        });
        reset.addEventListener('click', () => edit(null));
        if (age) form.elements.bereich.addEventListener('change', area);
        form.elements.art.addEventListener('change', felder);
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
    show({});
})();
