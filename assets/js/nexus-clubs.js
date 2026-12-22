/* VRC Nexus Web 7.0 – 🏠 Clubs & 📅 Events (gleiches Nexus-Konto wie App und Community).
 * Clubs mit Rollen, Feed, Regeln, Bewerbung/Einlass-Fragen, Galerie; Events mit Anmeldung, Warteliste, iCal und Archiv; Kalender mit Filter.
 * Alle Nutzertexte werden maskiert; Rechte prüft der Server bei jeder Anfrage. */
(function () {
    // gleiche Datei in der Webseite (NexusWebKit) und in der VRC-Nexus-App (NexusUI; dort reicht backend/community.js an nexusclubs.php durch)
    const APP = !window.NexusWebKit;
    const K = window.NexusWebKit || (window.NexusUI && { api: window.NexusUI.api, toast: (m, k) => window.NexusUI.toast(m, k === 'error'), esc: window.NexusUI.esc });
    const box = document.getElementById('nwClubs');
    if (!K || !box) return;
    const { api, toast, esc } = K;
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    let site = '';   // App: Adresse der Webseite für iCal- und Kalender-Links
    const call = (a, data) => api((APP ? 'club_' : 'nw_club_') + a, { data: JSON.stringify(data || {}) }).then(d => { if (d && d._site) site = d._site.replace(/\/+$/, '') + '/'; return d; });
    const dt = ts => new Date(ts * 1000).toLocaleString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    const dIn = ts => { const d = new Date(ts * 1000); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); };
    const ROLE = { owner: 'Leitung', mod: 'Moderation', member: 'Mitglied', site_mod: 'Seiten-Moderation', pending: 'Bewerbung offen', banned: 'ausgeschlossen' };
    const fail = e => toast(e.message || String(e), 'error');
    let meta = { topics: {}, langs: {}, join: {}, adult_ok: false }, view = 'browse', cur = '', staffNow = false;
    let invite = (new URLSearchParams(location.search).get('invite') || '').replace(/[^A-Za-z0-9]/g, '').slice(0, 12);   // 7.2: Einladungslink

    function shell(inner) {
        box.innerHTML = '<div class="nw-row" style="margin-bottom:12px">'
            + [['browse', 'Clubs entdecken'], ['mine', 'Meine Clubs'], ['cal', 'Event-Kalender'], ['new', 'Club gründen']]
                .map(([k, t]) => '<button type="button" class="btn btn-sm' + (view === k ? ' btn-gold' : '') + '" data-v="' + k + '">' + t + '</button>').join('')
            + '</div><div data-body>' + inner + '</div>';
        $$('[data-v]', box).forEach(b => b.onclick = () => go(b.dataset.v));
        return $('[data-body]', box);
    }
    const opts = (o, sel, any) => (any ? '<option value="">' + any + '</option>' : '') + Object.entries(o).map(([k, v]) => '<option value="' + k + '"' + (k === sel ? ' selected' : '') + '>' + esc(v) + '</option>').join('');
    function card(c) {
        return '<div class="nw-card cl-card" data-club="' + esc(c.slug) + '" style="cursor:pointer' + (c.color ? ';border-left:4px solid ' + c.color : '') + '">'
            + (c.banner ? '<div class="cl-ban" style="background-image:url(\'' + encodeURI(c.banner) + '\')"></div>' : '')
            + (c.adult ? '<span class="cl-18">18+</span> ' : '') + (c.safe_space ? '<span class="nw-muted" title="Safe Space">' + gnUi('schild') + '</span> ' : '') + '<b>' + esc(c.name) + '</b> <span class="nw-muted">/' + esc(c.slug) + '</span>'
            + '<div class="nw-muted">' + esc(meta.topics[c.topic] || c.topic) + ' · ' + esc(meta.langs[c.lang] || c.lang) + ' · ' + c.members + ' Mitglieder · ' + c.upcoming + ' Events · ' + esc(meta.join[c.join_mode] || '') + '</div>'
            + '<div class="nw-text" style="margin-top:6px">' + esc(c.descr.slice(0, 180)) + '</div>'
            + (c.my_role ? '<div class="nw-muted" style="margin-top:4px">' + (ROLE[c.my_role] || '') + '</div>' : '') + '</div>';
    }
    // 🎙 GhostVoice: Sprachraum zum Event (offen 15 Minuten vor Beginn bis 30 Minuten nach Ende); den Haken setzt nur die Leitung
    function evVoice(e) {
        if (e.status !== 'active' || !(e.voice_until > Date.now() / 1000) || (!e.voice && !e.voice_manage)) return '';
        return '<div class="nw-row cl-evvoice">' + (e.voice ? '<span class="nw-muted">' + gnUi('mikrofon') + ' <span>Sprachraum zum Event</span> · <span>' + (e.voice_open ? 'jetzt offen' : 'offen ab') + '</span>' + (e.voice_open ? '' : ' ' + esc(dt(e.voice_from))) + '</span>' : '')
            + (e.voice_manage ? '<button type="button" class="btn btn-sm" data-evvoice="' + (e.voice ? '0' : '1') + '">' + (e.voice ? 'Sprachraum entfernen' : 'Sprachraum dazu') + '</button>' : '') + '</div>';
    }
    function evCard(e, withClub) {
        const full = e.capacity && e.going >= e.capacity;
        const st = { going: 'angemeldet', wait: 'Warteliste', maybe: 'vielleicht' }[e.mine] || '';
        return '<div class="nw-card cl-ev" data-ev="' + e.id + '"><div class="nw-row"><b>' + esc(e.title) + '</b>' + (e.pride ? ' <span class="nw-muted">Pride</span>' : '') + (e.status === 'cancelled' ? ' <span class="nw-muted">abgesagt</span>' : '')
            + (e.members_only ? ' <span class="nw-muted">nur Mitglieder</span>' : '') + '<span class="sp"></span><span class="nw-muted">' + dt(e.starts) + ' – ' + new Date(e.ends * 1000).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + '</span></div>'
            + (withClub && e.club ? '<div class="nw-muted"><a href="#" data-goclub="' + esc(e.club.slug) + '">' + esc(e.club.name) + '</a> · ' + esc(meta.topics[e.club.topic] || '') + ' · ' + esc(meta.langs[e.club.lang] || '') + '</div>' : '')
            + (e.plan_board ? '<div class="nw-muted"><a href="' + esc(e.plan_board) + '" target="_blank" rel="noopener noreferrer">Planungs-Board öffnen ↗</a></div>' : '')
            + (e.place ? '<div class="nw-muted">' + gnUi('ort') + ' ' + esc(e.place) + '</div>' : '') + (e.descr ? '<div class="nw-text">' + esc(e.descr) + '</div>' : '')
            + evVoice(e)
            + '<div class="nw-row" style="margin-top:6px"><span class="nw-muted">' + gnUi('personen') + ' ' + e.going + (e.capacity ? ' / ' + e.capacity : '') + (e.wait ? ' · Warteliste ' + e.wait : '') + (e.maybe ? ' · vielleicht ' + e.maybe : '') + '</span><span class="sp"></span>'
            + (st ? '<span class="nw-muted">' + st + '</span>' : '')
            + (e.status === 'active' && e.ends > Date.now() / 1000 ? (e.mine === 'going' || e.mine === 'wait' ? '' : '<button type="button" class="btn btn-sm" data-rsvp="going">' + (full ? 'Auf Warteliste' : 'Dabei') + '</button>') + (e.mine === 'maybe' ? '' : '<button type="button" class="btn btn-sm" data-rsvp="maybe" title="Vielleicht">' + gnUi('frage') + '</button>')
                + (e.mine ? '<button type="button" class="btn btn-sm" data-rsvp="no">Abmelden</button>' : '') : '') + '</div></div>';
    }
    function bindEv(root) {
        $$('[data-ev]', root).forEach(el => $$('[data-rsvp]', el).forEach(b => b.onclick = () => call('rsvp', { id: +el.dataset.ev, status: b.dataset.rsvp })
            .then(d => { toast(d.msg); el.outerHTML = evCard(d.event, false); bindEv(root); }).catch(fail)));
        $$('[data-ev]', root).forEach(el => { const b = $('[data-evvoice]', el); if (b) b.onclick = () => call('event_voice', { id: +el.dataset.ev, on: +b.dataset.evvoice })
            .then(d => { toast(d.msg); el.outerHTML = evCard(d.event, false); bindEv(root); }).catch(fail); });
        $$('[data-goclub]', root).forEach(a => a.onclick = ev => { ev.preventDefault(); openClub(a.dataset.goclub); });
        if (staffNow) $$('[data-ev]', root).forEach(el => { if ($('[data-door]', el)) return; const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm'; b.dataset.door = '1'; b.textContent = 'Einlass-Liste'; b.onclick = () => door(+el.dataset.ev, el); const row = el.querySelector('.nw-row:last-child') || el; row.appendChild(b); });
    }
    /** 🎙 GhostVoice: Club-Sprachraum mit bis zu 3 Unterräumen – Rechte prüft der Server bei jeder Anfrage */
    function voiceTab(pane, v, slug) {
        const speak = sel => Object.entries(v.speak).map(([k, t]) => '<option value="' + k + '"' + (k === sel ? ' selected' : '') + '>' + esc(t) + '</option>').join('');
        const roomForm = (r, i) => '<div class="cl-vroom" data-room="' + (r ? r.id : 0) + '"><label><span>' + (r ? 'Raumname' : 'Neuer Raum') + '</span><input data-rn maxlength="' + v.name_max + '" value="' + esc(r ? r.name : '') + '"></label>'
            + '<label><span>Sprechen dürfen</span><select data-rs>' + speak(r ? r.speak : 'all') + '</select></label>'
            + '<button type="button" class="btn btn-sm" data-rsave>' + (r ? 'Speichern' : 'Anlegen') + '</button>' + (r ? '<button type="button" class="btn btn-sm" data-rdel>Entfernen</button>' : '') + '</div>';
        pane.innerHTML = '<div class="cl-mdash cl-voice"><div class="nw-card sz-m"><h3>Sprachraum</h3>'
            + '<p><b>' + (v.enabled ? 'eingeschaltet' : 'ausgeschaltet') + '</b></p>'
            + (v.available ? '' : '<p class="nw-muted">Die Sprachräume sind auf dieser Webseite gerade nicht verfügbar.</p>')
            + '<p class="nw-muted">Alle Mitglieder kommen hinein. Wer den Club verlässt, verliert den Zugang.</p>'
            + '<p class="nw-muted">Wer schon mit einem Sprachraum verbunden ist, bekommt neue Zugänge erst beim nächsten Verbinden.</p>'
            + (v.hidden_name ? '<p class="nw-muted">Im Sprachprogramm steht nur eine Nummer statt des Club-Namens, weil dort alle Verbundenen die Kanalliste sehen.</p>' : '')
            + '<div class="nw-row">' + (APP ? '' : '<a class="btn btn-sm btn-gold" href="community.php?v=voice">Zu den Sprachräumen</a>')
            + (v.can_manage ? '<button type="button" class="btn btn-sm" data-von="' + (v.enabled ? '0' : '1') + '">' + (v.enabled ? 'Ausschalten' : 'Einschalten') + '</button>' : '') + '</div></div>'
            + '<div class="nw-card sz-m"><h3>Unterräume</h3>'
            + (v.can_manage ? v.rooms.map(roomForm).join('') + (v.rooms.length < v.max ? roomForm(null) : '<p class="nw-muted">Höchstens 3 Unterräume.</p>')
                : (v.rooms.length ? v.rooms.map(r => '<div class="nw-row cl-mem"><b>' + esc(r.name) + '</b><span class="nw-muted">' + (r.speak === 'lead' ? 'nur Leitung' : 'alle Mitglieder') + '</span></div>').join('') : '<p class="nw-muted">Keine Unterräume.</p>'))
            + '</div></div>';
        const done = d => { toast(d.msg); Object.assign(v, d.voice); voiceTab(pane, v, slug); };
        const on = $('[data-von]', pane); if (on) on.onclick = () => call('voice_set', { club: slug, on: +on.dataset.von }).then(done).catch(fail);
        $$('[data-room]', pane).forEach(el => {
            $('[data-rsave]', el).onclick = () => call('voice_room', { club: slug, id: +el.dataset.room, name: $('[data-rn]', el).value, speak: $('[data-rs]', el).value }).then(done).catch(fail);
            const del = $('[data-rdel]', el); if (del) del.onclick = () => confirm('Raum entfernen?') && call('voice_room_del', { club: slug, id: +el.dataset.room }).then(done).catch(fail);
        });
    }
    /** 7.3.2: Einlass-Liste – Zusagen beim Einlass abhaken (bei 18+-Clubs nur mit gültiger Freigabe) */
    function door(id, el) {
        // hinter die Knopfzeile der Leitung (Absagen) setzen, falls vorhanden
        const nx = el.nextElementSibling, anchor = nx && !nx.matches('[data-doorbox],[data-ev]') && nx.classList.contains('nw-row') ? nx : el;
        const open = anchor.nextElementSibling && anchor.nextElementSibling.matches('[data-doorbox]') ? anchor.nextElementSibling : null;
        if (open) { open.hidden = !open.hidden; if (open.hidden) return; }
        const box2 = open || document.createElement('div');
        if (!open) { box2.className = 'nw-card'; box2.dataset.doorbox = '1'; anchor.after(box2); }
        const draw = d => {
            box2.innerHTML = '<div class="nw-row"><b>Einlass – ' + esc(d.event.title) + '</b>' + (d.adult ? ' <span class="cl-18">18+</span>' : '') + '<span class="sp"></span><span class="nw-muted">' + d.count.in + ' / ' + d.count.going + ' eingelassen</span></div>'
                + (d.list.length ? d.list.map(p => '<label class="cl-chk"><input type="checkbox" data-in="' + esc(p.vrc_id) + '"' + (p.in ? ' checked' : '') + (p.status !== 'going' ? ' disabled' : '') + '> ' + esc(p.name || p.vrc_id) + (p.status !== 'going' ? ' <span class="nw-muted">(Warteliste)</span>' : '') + '</label>').join('') : '<div class="nw-muted">Noch keine Zusagen.</div>');
            $$('[data-in]', box2).forEach(cb => cb.onchange = () => call('door_check', { id, target: cb.dataset.in, on: cb.checked ? 1 : 0 }).then(draw).catch(e => { cb.checked = !cb.checked; fail(e); }));
        };
        call('door', { id }).then(draw).catch(fail);
    }

    function browse(mine) {
        const body = shell('<div class="nw-row" style="margin-bottom:10px"><input type="search" placeholder="Clubs suchen …" data-q style="flex:1;min-width:160px"><select data-topic></select><select data-lang></select></div><div class="nw-grid" data-list><span class="nw-muted">Lädt …</span></div>');
        const load = () => call('list', { mine: mine ? '1' : '', q: $('[data-q]', body).value, topic: $('[data-topic]', body).value, lang: $('[data-lang]', body).value }).then(d => {
            meta = { topics: d.topics, langs: d.langs, join: d.join, adult_ok: !!d.adult_ok, safe_note: d.safe_note || '' };
            const t = $('[data-topic]', body), l = $('[data-lang]', body);
            if (!t.options.length) { t.innerHTML = opts(d.topics, '', 'Alle Themen'); l.innerHTML = opts(d.langs, '', 'Alle Sprachen'); }
            const list = $('[data-list]', body);
            list.innerHTML = d.items.length ? d.items.map(card).join('') : '<span class="nw-muted">' + (mine ? 'Du bist noch in keinem Club.' : 'Keine Clubs gefunden – gründe den ersten!') + '</span>';
            $$('[data-club]', list).forEach(c => c.onclick = () => openClub(c.dataset.club));
        }).catch(e => { $('[data-list]', body).innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
        let tm; $('[data-q]', body).oninput = () => { clearTimeout(tm); tm = setTimeout(load, 300); };
        $('[data-topic]', body).onchange = load; $('[data-lang]', body).onchange = load;
        load();
    }
    function calendar() {
        const body = shell('<div class="nw-row" style="margin-bottom:10px"><select data-topic></select><select data-lang></select><select data-tod><option value="">Jede Uhrzeit</option><option value="morning">vormittags</option><option value="afternoon">nachmittags</option><option value="evening">abends</option></select>'
            + '<select data-days><option value="7">7 Tage</option><option value="30" selected>30 Tage</option><option value="90">90 Tage</option></select><span class="sp"></span><a class="btn btn-sm" data-pubcal href="events.php" target="_blank" rel="noopener">Öffentlicher Kalender</a></div><div data-list><span class="nw-muted">Lädt …</span></div>');
        const load = () => call('calendar', { topic: $('[data-topic]', body).value, lang: $('[data-lang]', body).value, tod: $('[data-tod]', body).value, days: $('[data-days]', body).value }).then(d => {
            meta.topics = d.topics; meta.langs = d.langs; $('[data-pubcal]', body).href = site + 'events.php';
            const t = $('[data-topic]', body); if (!t.options.length) { t.innerHTML = opts(d.topics, '', 'Alle Themen'); $('[data-lang]', body).innerHTML = opts(d.langs, '', 'Alle Sprachen'); }
            const list = $('[data-list]', body); let day = '';
            list.innerHTML = d.items.length ? d.items.map(e => { const k = new Date(e.starts * 1000).toLocaleDateString('de-DE', { weekday: 'long', day: '2-digit', month: 'long' }); const h = k !== day ? '<h3 class="cl-day">' + esc(k) + '</h3>' : ''; day = k; return h + evCard(e, true); }).join('')
                : '<span class="nw-muted">Keine Events in diesem Zeitraum.</span>';
            bindEv(list);
        }).catch(e => { $('[data-list]', body).innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
        $$('select', body).forEach(s => s.onchange = load);
        load();
    }
    function clubForm(c, plan) {
        c = c || { name: '', slug: '', descr: '', rules: '', lang: 'de', topic: 'allgemein', join_mode: 'open', questions: [], banner: '', color: '', listed: true };
        const go2 = () => {
            const html = '<div class="nw-card"><h3>' + (c.id ? 'Club bearbeiten' : 'Neuen Club gründen') + '</h3><div class="cl-form">'
                + '<label>Name<input data-f="name" maxlength="60" value="' + esc(c.name) + '"></label>'
                + (c.id ? '' : '<label>Adresse (a–z, 0–9, -)<input data-f="slug" maxlength="32" placeholder="mein-club" value="' + esc(c.slug) + '"></label>')
                + '<label>Thema<select data-f="topic">' + opts(meta.topics, c.topic) + '</select></label><label>Sprache<select data-f="lang">' + opts(meta.langs, c.lang) + '</select></label>'
                + '<label>Beitritt<select data-f="join_mode">' + opts(meta.join, c.join_mode) + '</select></label>'
                + '<label>Farbe<input type="color" data-f="color" value="' + esc(c.color || '#00e5ff') + '"></label>'
                + '<label class="cl-wide">Beschreibung<textarea data-f="descr" maxlength="2000" rows="3">' + esc(c.descr) + '</textarea></label>'
                + '<label class="cl-wide">Regeln<textarea data-f="rules" maxlength="3000" rows="4" placeholder="1. Respekt …">' + esc(c.rules) + '</textarea></label>'
                + '<label class="cl-wide">Einlass-Fragen bei Bewerbung (eine pro Zeile, höchstens 5)<textarea data-f="questions" rows="3">' + esc((c.questions || []).join('\n')) + '</textarea></label>'
                + '<label class="cl-wide">Banner (https-Bildadresse, optional)<input data-f="banner" value="' + esc(c.banner) + '"></label>'
                + (plan && plan.ok ? '<label class="cl-wide">Planungs-Board (CryptPad-Link, optional – nur für Mitglieder mit „Dokumente“ sichtbar)<input data-f="plan_board" maxlength="600" placeholder="https://…/kanban/#/…" value="' + esc(plan.board || '') + '"></label>'
                    + '<span class="nw-muted cl-wide">Der Link enthält den Zugangsschlüssel. Am besten einen Link mit Leserechten oder einen Link für bestimmte Personen teilen. Leer lassen entfernt das Board.</span>' : '')
                + '<label class="cl-chk"><input type="checkbox" data-f="listed"' + (c.listed ? ' checked' : '') + '> im Verzeichnis und Kalender zeigen</label>'
                + '<label class="cl-chk cl-wide"><input type="checkbox" data-f="fediverse"' + (c.fediverse ? ' checked' : '') + '> im Fediverse (GhostSocials) – öffentliche Club-Seite und öffentliche Events erscheinen als Konto „club_…“; nie Mitglieder, nie Events „nur Mitglieder“, nie 18+ (nur für gelistete Clubs, ändern darf nur die Besitzerin bzw. der Besitzer)</label>'
                + '<label class="cl-chk cl-wide"><input type="checkbox" data-f="safe_space"' + (c.safe_space ? ' checked' : '') + '> Safe Space – Regeln sind Pflicht; der Club trägt das Kennzeichen und erscheint im Filter „Safe Space“. ' + esc(meta.safe_note || '') + '</label>'
                + (meta.adult_ok || c.adult ? '<label class="cl-chk cl-wide"><input type="checkbox" data-f="adult"' + (c.adult ? ' checked' : '') + '> 18+-Club – nur für Konten mit Verified 18+ und NSFW sichtbar; Regeln sind Pflicht und werden vor dem Beitritt bestätigt</label>' : '') + '</div>'
                + '<div class="nw-row" style="margin-top:10px"><span class="sp"></span>' + (c.id ? '<button type="button" class="btn btn-sm" data-back>Zurück</button>' : '') + '<button type="button" class="btn btn-sm btn-gold" data-save>Speichern</button></div></div>';
            const body = c.id ? $('[data-body]', box) : shell('');
            body.innerHTML = html;
            const v = k => { const el = $('[data-f="' + k + '"]', body); return !el ? undefined : el.type === 'checkbox' ? el.checked : el.value; };
            $('[data-save]', body).onclick = () => {
                const d = { club: c.slug, name: v('name'), slug: v('slug'), topic: v('topic'), lang: v('lang'), join_mode: v('join_mode'), color: v('color'), descr: v('descr'), rules: v('rules'), banner: v('banner').trim(), listed: v('listed') ? 1 : 0, safe_space: v('safe_space') ? 1 : 0, adult: v('adult') ? 1 : 0,
                    questions: v('questions').split('\n').map(s => s.trim()).filter(Boolean) };
                if (v('fediverse') !== undefined) d.fediverse = v('fediverse') ? 1 : 0;   // nur wenn das Feld da ist; ändern darf nur die Besitzerin
                if (v('plan_board') !== undefined) d.plan_board = v('plan_board').trim();   // fehlt das Feld, bleibt das Board unverändert
                call(c.id ? 'update' : 'create', d).then(r => { toast(r.msg); openClub(r.club.slug); }).catch(fail);
            };
            const bk = $('[data-back]', body); if (bk) bk.onclick = () => openClub(c.slug);
        };
        if (!Object.keys(meta.join).length) call('list', {}).then(d => { meta = { topics: d.topics, langs: d.langs, join: d.join, adult_ok: !!d.adult_ok }; go2(); }).catch(fail); else go2();
    }

    function openClub(slug) {
        cur = slug; view = 'club';
        const body = shell('<span class="nw-muted">Lädt …</span>');
        const reload = () => openClub(slug);
        call('view', { club: slug }).then(d => { staffNow = !!d.is_staff;
            const c = d.club, staff = d.is_staff;
            if (!Object.keys(meta.join).length) call('list', {}).then(x => { meta = { topics: x.topics, langs: x.langs, join: x.join, adult_ok: !!x.adult_ok }; }).catch(() => {});
            let tab = 'feed';
            const head = (c.banner ? '<div class="cl-ban cl-ban-big" style="background-image:url(\'' + encodeURI(c.banner) + '\')"></div>' : '')
                + '<div class="nw-card"' + (c.color ? ' style="border-left:4px solid ' + c.color + '"' : '') + '><div class="nw-row"><h3 style="margin:0">' + (c.adult ? '<span class="cl-18">18+</span> ' : '') + esc(c.name) + '</h3><span class="nw-muted">/' + esc(c.slug) + '</span><span class="sp"></span>'
                + '<span class="nw-muted">' + (ROLE[c.my_role] || '') + '</span>'
                + (!d.is_member && !d.ban && c.my_role !== 'pending' && c.my_role !== 'banned' && (c.join_mode !== 'invite' || invite) ? '<button type="button" class="btn btn-sm btn-gold" data-join>' + (invite && c.join_mode !== 'open' ? 'Mit Einladung beitreten' : c.join_mode === 'apply' ? 'Bewerben' : 'Beitreten') + '</button>' : '')
                + (d.is_member && c.my_role !== 'owner' && c.my_role !== 'site_mod' ? '<button type="button" class="btn btn-sm" data-leave>Verlassen</button>' : '')
                + (staff ? '<button type="button" class="btn btn-sm" data-edit title="Einstellungen" aria-label="Einstellungen">' + gnUi('zahnrad') + '</button>' : '')
                + (c.listed ? '<a class="btn btn-sm" target="_blank" rel="noopener" href="' + site + 'nexusclubs.php?ics=' + encodeURIComponent(c.slug) + '" title="Kalender abonnieren (iCal)">iCal</a>' : '') + '</div>'
                + '<div class="nw-muted">' + esc(meta.topics[c.topic] || c.topic) + ' · ' + esc(meta.langs[c.lang] || c.lang) + ' · ' + c.members + ' Mitglieder · ' + esc(meta.join[c.join_mode] || '') + '</div>'
                + (c.descr ? '<div class="nw-text" style="margin-top:6px">' + esc(c.descr) + '</div>' : '')
                + (d.plan && d.plan.board ? '<div class="nw-muted" style="margin-top:6px"><a href="' + esc(d.plan.board) + '" target="_blank" rel="noopener noreferrer">Planungs-Board öffnen ↗</a></div>' : '')
                + (d.partners && d.partners.filter(x => x.status === 'active').length ? '<div class="nw-muted" style="margin-top:6px">Partner: ' + d.partners.filter(x => x.status === 'active').map(x => '<a href="#" data-goclub="' + esc(x.slug) + '">' + esc(x.name) + '</a>').join(', ') + '</div>' : '')
                + (d.ban ? '<div class="cl-ban-box">Du bist hier gesperrt' + (d.ban.until ? ' bis ' + esc(dt(d.ban.until)) : '') + (d.ban.reason ? ' – ' + esc(d.ban.reason) : '') + '.'
                    + (d.ban.appeal_status === 'open' ? ' <span class="nw-muted">Dein Einspruch wird geprüft.</span>' : d.ban.appeal_status === 'declined' ? ' <span class="nw-muted">Einspruch abgelehnt.</span>'
                        : '<div class="nw-row" style="margin-top:6px"><input data-appeal maxlength="1000" placeholder="Einspruch begründen …" style="flex:1"><button type="button" class="btn btn-sm" data-appealgo>Einspruch</button></div>') + '</div>' : '')
                + (window.NexusClubsExt ? window.NexusClubsExt.head(d) : '')   // 9.9: Ziele (nexus-clubs99.js)
                + '<div data-joinbox></div></div>';
            const tabs = [['feed', 'Feed'], ['events', 'Events'], ['gallery', 'Galerie'], ['rules', 'Regeln']];
            if (d.is_member) tabs.push(['members', 'Mitglieder'], ['archive', 'Archiv']);
            if (d.voice) tabs.push(['voice', 'Sprachraum']);
            if (staff) tabs.push(['apps', 'Bewerbungen' + (d.applications && d.applications.length ? ' (' + d.applications.length + ')' : '')]);
            tabs.push(['tickets', '' + (staff ? 'Tickets' + (d.tickets_open ? ' (' + d.tickets_open + ')' : '') : 'Kontakt')]);   // 7.2
            if (staff) tabs.push(['dash', 'Mod-Dashboard'], ['mod', 'Moderation' + (d.queue ? ' (' + d.queue + ')' : '')], ['partner', 'Partner'], ['invites', 'Einladen'], ['stats', 'Statistik']);
            if (window.NexusClubsExt) tabs.push(...window.NexusClubsExt.tabs(d));   // 9.9: Chat, Planung, Bühne, Punkte, Ziele (nexus-clubs99.js)
            body.innerHTML = head + '<div class="nw-row" style="margin:10px 0" data-tabs>' + tabs.map(([k, t]) => '<button type="button" class="btn btn-sm" data-t="' + k + '">' + t + '</button>').join('') + '</div><div data-pane></div>';
            const pane = $('[data-pane]', body);
            const show = t => {
                tab = t; $$('[data-t]', body).forEach(b => b.classList.toggle('btn-gold', b.dataset.t === t));
                if (window.NexusClubsExt && window.NexusClubsExt.owns(t)) { window.NexusClubsExt.render(t, pane, { d, c, slug, staff, call, reload, esc, toast, fail, dt, APP, site: () => site }); return; }   // 9.9
                if (t === 'voice') voiceTab(pane, d.voice, slug);
                if (t === 'rules') pane.innerHTML = '<div class="nw-card"><div class="nw-text">' + (c.rules ? esc(c.rules) : '<span class="nw-muted">Keine Regeln eingetragen.</span>') + '</div></div>';
                if (t === 'feed') {
                    if (!d.posts) { pane.innerHTML = '<div class="nw-card nw-muted">Der Feed ist nur für Mitglieder sichtbar.</div>'; return; }
                    pane.innerHTML = (d.is_member ? '<div class="nw-card"><textarea maxlength="2000" rows="2" placeholder="Etwas mit dem Club teilen …" data-ptext style="width:100%"></textarea><div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-psend>Posten</button></div></div>' : '')
                        + (d.posts.length ? d.posts.map(p => '<div class="nw-card' + (p.held ? ' cl-held' : '') + '" data-post="' + p.id + '">' + (p.held ? '<span class="nw-muted">wird geprüft · </span>' : '') + (p.pinned ? gnUi('anheften') + ' ' : '') + '<b>' + esc(p.name || p.author) + '</b> <span class="nw-muted">' + dt(p.created) + '</span><div class="nw-text">' + esc(p.text) + '</div>'
                            + (staff || p.author === (window.NexusWebMe || '') ? '<div class="nw-row"><span class="sp"></span>' + (staff ? '<button type="button" class="btn btn-sm" data-pin title="Anheften" aria-label="Anheften">' + gnUi('anheften') + '</button>' : '') + '<button type="button" class="btn btn-sm" data-pdel title="Beitrag löschen" aria-label="Beitrag löschen">' + gnUi('loeschen') + '</button></div>' : '') + '</div>').join('')
                            : '<div class="nw-muted">Noch keine Beiträge.</div>');
                    const s = $('[data-psend]', pane); if (s) s.onclick = () => call('post', { club: slug, text: $('[data-ptext]', pane).value }).then(r => { toast(r.msg); reload(); }).catch(fail);
                    $$('[data-post]', pane).forEach(el => { const id = +el.dataset.post;
                        const pin = $('[data-pin]', el); if (pin) pin.onclick = () => call('post_mod', { club: slug, id, do: 'pin' }).then(reload).catch(fail);
                        const del = $('[data-pdel]', el); if (del) del.onclick = () => confirm('Beitrag löschen?') && call('post_mod', { club: slug, id, do: 'delete' }).then(reload).catch(fail); });
                }
                if (t === 'events' || t === 'archive') {
                    const list = t === 'events' ? d.events : d.archive || [];
                    pane.innerHTML = (staff && t === 'events' ? '<details class="nw-card"><summary>Neues Event</summary><div class="cl-form" data-evf>'
                        + '<label class="cl-wide">Titel<input data-e="title" maxlength="80"></label><label>Beginn<input type="datetime-local" data-e="starts" value="' + dIn(Math.ceil(Date.now() / 3600000 + 24) * 3600) + '"></label>'
                        + '<label>Ende<input type="datetime-local" data-e="ends"></label><label class="cl-wide">Ort (Welt / Instanz)<input data-e="place" maxlength="160"></label><label>Plätze (0 = offen)<input type="number" min="0" max="500" data-e="capacity" value="0"></label>'
                        + '<label class="cl-chk"><input type="checkbox" data-e="members_only"> nur für Mitglieder</label><label class="cl-chk"><input type="checkbox" data-e="pride"> Pride-Termin</label>'
                        + '<label class="cl-chk"><input type="checkbox" data-e="voice"> Sprachraum zum Event</label>'
                        + (d.plan && d.plan.ok ? '<label class="cl-wide">Planungs-Board (CryptPad-Link, optional)<input data-e="plan_board" maxlength="600" placeholder="https://…/kanban/#/…"></label>' : '') + '<label class="cl-wide">Beschreibung<textarea data-e="descr" rows="2" maxlength="2000"></textarea></label></div>'
                        + '<div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-evsave>Event anlegen</button></div></details>' : '')
                        + (list.length ? list.map(e => evCard(e, false) + (staff && t === 'events' ? '<div class="nw-row" style="margin:-6px 0 8px"><span class="sp"></span>' + (d.plan && d.plan.ok ? '<button type="button" class="btn btn-sm" data-evplan="' + e.id + '" data-cur="' + esc(e.plan_board || '') + '">Board</button>' : '') + '<button type="button" class="btn btn-sm" data-evcancel="' + e.id + '">Absagen</button></div>' : '')).join('')
                            : '<div class="nw-muted">' + (t === 'events' ? 'Keine kommenden Events.' : 'Noch keine vergangenen Events.') + '</div>');
                    bindEv(pane);
                    const sv = $('[data-evsave]', pane);
                    if (sv) sv.onclick = () => { const g = k => $('[data-e="' + k + '"]', pane); const ts = s => s ? Math.floor(new Date(s).getTime() / 1000) : 0;
                        call('event_save', Object.assign({ club: slug, title: g('title').value, starts: ts(g('starts').value), ends: ts(g('ends').value), place: g('place').value, capacity: +g('capacity').value || 0, members_only: g('members_only').checked ? 1 : 0, pride: g('pride').checked ? 1 : 0, voice: g('voice').checked ? 1 : 0, descr: g('descr').value }, g('plan_board') ? { plan_board: g('plan_board').value.trim() } : {}))
                            .then(r => { toast(r.msg); reload(); }).catch(fail); };
                    $$('[data-evplan]', pane).forEach(b => b.onclick = () => { const v = prompt('Link zum Planungs-Board (CryptPad). Am besten ein Link mit Leserechten. Leer = entfernen:', b.dataset.cur || ''); if (v === null) return;
                        call('event_plan', { id: +b.dataset.evplan, plan_board: v.trim() }).then(r => { toast(r.msg); reload(); }).catch(fail); });
                    $$('[data-evcancel]', pane).forEach(b => b.onclick = () => confirm('Event absagen?') && call('event_cancel', { id: +b.dataset.evcancel }).then(r => { toast(r.msg); reload(); }).catch(fail));
                }
                if (t === 'gallery') {
                    if (!d.gallery) { pane.innerHTML = '<div class="nw-card nw-muted">Die Galerie ist nur für Mitglieder sichtbar.</div>'; return; }
                    pane.innerHTML = (d.is_member ? '<div class="nw-card nw-row"><input data-gurl placeholder="https://…/bild.png" style="flex:2;min-width:180px"><input data-gcap maxlength="140" placeholder="Bildunterschrift" style="flex:1"><button type="button" class="btn btn-sm btn-gold" data-gadd>Hinzufügen</button></div>' : '')
                        + '<div class="cl-gal">' + (d.gallery.length ? d.gallery.map(g => '<figure data-g="' + g.id + '"><a href="' + encodeURI(g.url) + '" target="_blank" rel="noopener noreferrer"><img src="' + encodeURI(g.url) + '" alt="" loading="lazy" referrerpolicy="no-referrer"></a><figcaption>' + esc(g.caption) + ' <span class="nw-muted">' + esc(g.name) + '</span>'
                            + (staff ? ' <button type="button" class="btn btn-sm" data-gdel title="Löschen" aria-label="Löschen">' + gnUi('loeschen') + '</button>' : '') + '</figcaption></figure>').join('') : '<span class="nw-muted">Noch keine Bilder.</span>') + '</div>';
                    const add = $('[data-gadd]', pane); if (add) add.onclick = () => call('gallery_add', { club: slug, url: $('[data-gurl]', pane).value.trim(), caption: $('[data-gcap]', pane).value }).then(r => { toast(r.msg); reload(); }).catch(fail);
                    $$('[data-g]', pane).forEach(f => { const b = $('[data-gdel]', f); if (b) b.onclick = () => call('gallery_del', { club: slug, id: +f.dataset.g }).then(reload).catch(fail); });
                }
                if (t === 'members') {
                    pane.innerHTML = '<div class="nw-card">' + (staff ? '<div class="nw-row" style="margin-bottom:8px"><input data-inv placeholder="usr_… einladen" style="flex:1"><button type="button" class="btn btn-sm" data-invgo>Einladen</button></div>' : '')
                        + d.members.map(m => '<div class="nw-row cl-mem" data-m="' + esc(m.vrc_id) + '"><b>' + esc(m.name || m.vrc_id) + '</b>' + (window.NexusClubsExt ? window.NexusClubsExt.badges(m) : '') + '<span class="nw-muted">' + (ROLE[m.role] || m.role) + '</span><span class="sp"></span>'
                            + (staff && m.role !== 'owner' ? (c.my_role === 'owner' || c.my_role === 'site_mod' ? (m.role === 'mod' ? '<button type="button" class="btn btn-sm" data-do="demote" title="Zurückstufen" aria-label="Zurückstufen">' + gnUi('herunterladen') + '</button>' : '<button type="button" class="btn btn-sm" data-do="promote" title="Zur Moderation">' + gnUi('schild') + '</button>')
                                + (c.my_role === 'owner' ? '<button type="button" class="btn btn-sm" data-do="transfer" title="Leitung übergeben">' + gnUi('krone') + '</button>' : '') : '')
                                + '<button type="button" class="btn btn-sm" data-do="kick">Entfernen</button><button type="button" class="btn btn-sm" data-do="ban" title="Sperren" aria-label="Sperren">' + gnUi('verboten') + '</button>' : '') + '</div>').join('') + '</div>';
                    const ig = $('[data-invgo]', pane); if (ig) ig.onclick = () => call('manage', { club: slug, do: 'invite', target: $('[data-inv]', pane).value.trim() }).then(r => { toast(r.msg); reload(); }).catch(fail);
                    $$('[data-m]', pane).forEach(el => $$('[data-do]', el).forEach(b => b.onclick = () => {
                        if (['ban', 'transfer', 'kick'].includes(b.dataset.do) && !confirm({ ban: 'Ausschließen?', transfer: 'Leitung wirklich übergeben?', kick: 'Entfernen?' }[b.dataset.do])) return;
                        call('manage', { club: slug, do: b.dataset.do, target: el.dataset.m }).then(r => { toast(r.msg); reload(); }).catch(fail); }));
                }
                if (t === 'tickets') {   // 7.2: Kontakt zur Club-Leitung
                    pane.innerHTML = '<span class="nw-muted">Lädt …</span>';
                    const list = () => call('tickets', { club: slug }).then(r => {
                        pane.innerHTML = (r.staff ? '' : '<div class="nw-card"><h3>Nachricht an die Club-Leitung</h3><input data-ts maxlength="100" placeholder="Betreff" style="width:100%"><textarea data-tt rows="3" maxlength="2000" placeholder="Deine Nachricht" style="width:100%;margin-top:6px"></textarea><div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-tnew>Senden</button></div></div>')
                            + (r.items.length ? r.items.map(x => '<div class="nw-card cl-tk" data-tk="' + x.id + '" style="cursor:pointer"><div class="nw-row"><b>' + (x.status === 'open' ? gnDot('info', 'offen') + ' ' : gnDot('ok', 'erledigt') + ' ') + esc(x.subject) + '</b><span class="sp"></span><span class="nw-muted">' + (r.staff ? esc(x.name || x.author) + ' · ' : '') + esc(dt(x.updated)) + '</span></div></div>').join('') : '<div class="nw-muted">Keine Tickets.</div>');
                        const nb = $('[data-tnew]', pane); if (nb) nb.onclick = () => call('ticket_new', { club: slug, subject: $('[data-ts]', pane).value, text: $('[data-tt]', pane).value }).then(x => { toast(x.msg); list(); }).catch(fail);
                        $$('[data-tk]', pane).forEach(el => el.onclick = () => openTicket(+el.dataset.tk, r.staff));
                    }).catch(e => { pane.innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
                    const openTicket = (id, isStaff) => call('ticket_view', { club: slug, id }).then(r => {
                        pane.innerHTML = '<div class="nw-card"><div class="nw-row"><button type="button" class="btn btn-sm" data-tback>← Tickets</button><b>' + esc(r.ticket.subject) + '</b><span class="sp"></span><span class="nw-muted">' + (r.ticket.status === 'open' ? 'offen' : 'erledigt') + '</span></div>'
                            + r.msgs.map(m => '<div class="cl-msg' + (m.staff ? ' staff' : '') + '"><b>' + (m.staff ? gnUi('schild') + ' ' : '') + esc(m.name) + '</b> <span class="nw-muted">' + esc(dt(m.created)) + '</span><div class="nw-text">' + esc(m.text) + '</div></div>').join('')
                            + '<textarea data-tr rows="2" maxlength="2000" placeholder="Antwort …" style="width:100%;margin-top:8px"></textarea><div class="nw-row"><span class="sp"></span>'
                            + (isStaff ? '<button type="button" class="btn btn-sm" data-tst="' + (r.ticket.status === 'open' ? 'closed' : 'open') + '">' + (r.ticket.status === 'open' ? 'Erledigt' : '↩ Wieder öffnen') + '</button>' : '') + '<button type="button" class="btn btn-sm btn-gold" data-tsend>Antworten</button></div></div>';
                        $('[data-tback]', pane).onclick = list;
                        $('[data-tsend]', pane).onclick = () => call('ticket_reply', { club: slug, id, text: $('[data-tr]', pane).value }).then(() => openTicket(id, isStaff)).catch(fail);
                        const st = $('[data-tst]', pane); if (st) st.onclick = () => call('ticket_reply', { club: slug, id, text: $('[data-tr]', pane).value, status: st.dataset.tst }).then(x => { toast(x.msg); openTicket(id, isStaff); }).catch(fail);
                    }).catch(fail);
                    list();
                }
                if (t === 'mod') {   // 7.2: Warteschlange, Sperren, Einsprüche, Wortfilter
                    pane.innerHTML = '<span class="nw-muted">Lädt …</span>';
                    call('queue', { club: slug }).then(q => {
                        pane.innerHTML = '<div class="nw-card"><h3>Warteschlange (Wortfilter)</h3>' + (q.posts.length ? q.posts.map(x => '<div class="cl-msg" data-q="' + x.id + '"><b>' + esc(x.name || x.author) + '</b> <span class="nw-muted">' + esc(dt(x.created)) + '</span><div class="nw-text">' + esc(x.text) + '</div><div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-qok="1">Freigeben</button><button type="button" class="btn btn-sm" data-qok="0">Löschen</button></div></div>').join('') : '<span class="nw-muted">Nichts zu prüfen.</span>') + '</div>'
                            + '<div class="nw-card"><h3>Sperren</h3><div class="nw-row"><input data-bt placeholder="usr_…" style="flex:2;min-width:160px"><select data-bh><option value="1">1 h</option><option value="24">1 Tag</option><option value="168">1 Woche</option><option value="720">30 Tage</option><option value="0">dauerhaft</option></select><input data-br maxlength="300" placeholder="Grund" style="flex:2"><button type="button" class="btn btn-sm" data-bgo>Sperren</button></div>'
                            + (q.bans.length ? q.bans.map(b => '<div class="cl-msg" data-b="' + esc(b.vrc_id) + '"><div class="nw-row"><b>' + esc(b.name || b.vrc_id) + '</b><span class="nw-muted">' + (b.until ? 'bis ' + esc(dt(b.until)) : 'dauerhaft') + (b.reason ? ' · ' + esc(b.reason) : '') + '</span><span class="sp"></span><button type="button" class="btn btn-sm" data-unban>Aufheben</button></div>'
                                + (b.appeal_status === 'open' ? '<div class="nw-text">' + gnUi('senden') + ' ' + esc(b.appeal) + '</div><div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-ap="1">Einspruch annehmen</button><button type="button" class="btn btn-sm" data-ap="0">Ablehnen</button></div>' : '') + '</div>').join('') : '<p class="nw-muted">Niemand gesperrt.</p>') + '</div>'
                            + '<div class="nw-card"><h3>Wortfilter</h3><p class="nw-muted">Beiträge mit diesen Wörtern (auch „w.o.r.t“) warten auf Freigabe. Komma oder eine Zeile je Wort. Die Liste der Webseite gilt zusätzlich.</p><textarea data-wf rows="3" style="width:100%">' + esc(q.wordfilter) + '</textarea><div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-wfs>Speichern</button></div></div>';
                        $$('[data-q]', pane).forEach(el => $$('[data-qok]', el).forEach(b => b.onclick = () => call('queue_decide', { club: slug, id: +el.dataset.q, ok: b.dataset.qok === '1' ? 1 : 0 }).then(r => { toast(r.msg); reload(); }).catch(fail)));
                        $('[data-bgo]', pane).onclick = () => call('ban', { club: slug, target: $('[data-bt]', pane).value.trim(), hours: +$('[data-bh]', pane).value, reason: $('[data-br]', pane).value }).then(r => { toast(r.msg); show('mod'); }).catch(fail);
                        $$('[data-b]', pane).forEach(el => {
                            $('[data-unban]', el).onclick = () => call('unban', { club: slug, target: el.dataset.b }).then(r => { toast(r.msg); show('mod'); }).catch(fail);
                            $$('[data-ap]', el).forEach(b => b.onclick = () => call('appeal_decide', { club: slug, target: el.dataset.b, accept: b.dataset.ap === '1' ? 1 : 0 }).then(r => { toast(r.msg); show('mod'); }).catch(fail));
                        });
                        $('[data-wfs]', pane).onclick = () => call('wordfilter', { club: slug, words: $('[data-wf]', pane).value }).then(r => toast(r.msg)).catch(fail);
                    }).catch(fail);
                }
                if (t === 'partner') {   // 7.2: Partnerschaften
                    pane.innerHTML = '<span class="nw-muted">Lädt …</span>';
                    call('partners', { club: slug }).then(r => {
                        pane.innerHTML = '<div class="nw-card"><h3>Partnerschaft anfragen</h3><div class="nw-row"><input data-po placeholder="Adresse des anderen Clubs, z. B. tanzclub" style="flex:1"><button type="button" class="btn btn-sm btn-gold" data-pgo>Anfragen</button></div><p class="nw-muted">Die andere Club-Leitung bestätigt. Partner stehen dann öffentlich auf beiden Club-Seiten.</p></div>'
                            + (r.items.length ? r.items.map(x => '<div class="nw-card nw-row" data-ps="' + esc(x.slug) + '"><b>' + esc(x.name) + '</b><span class="nw-muted">' + (x.status === 'active' ? 'Partner' : x.incoming ? 'fragt an' : 'angefragt') + '</span><span class="sp"></span>'
                                + (x.incoming ? '<button type="button" class="btn btn-sm btn-gold" data-pa="1">Annehmen</button>' : '') + '<button type="button" class="btn btn-sm" data-pa="0">' + (x.status === 'active' ? 'Beenden' : 'Ablehnen') + '</button></div>').join('') : '<div class="nw-muted">Noch keine Partner.</div>');
                        $('[data-pgo]', pane).onclick = () => call('partner_request', { club: slug, other: $('[data-po]', pane).value.trim() }).then(x => { toast(x.msg); show('partner'); }).catch(fail);
                        $$('[data-ps]', pane).forEach(el => $$('[data-pa]', el).forEach(b => b.onclick = () => call('partner_answer', { club: slug, other: el.dataset.ps, accept: b.dataset.pa === '1' ? 1 : 0 }).then(x => { toast(x.msg); show('partner'); }).catch(fail)));
                    }).catch(fail);
                }
                if (t === 'invites') {   // 7.2: Einladungslinks
                    const base = (site || (location.origin + location.pathname.replace(/[^/]*$/, ''))) + 'nexus.php?club=' + encodeURIComponent(slug) + '&invite=';
                    pane.innerHTML = '<span class="nw-muted">Lädt …</span>';
                    call('invites', { club: slug }).then(r => {
                        pane.innerHTML = '<div class="nw-card"><h3>Neuer Einladungslink</h3><div class="nw-row"><select data-ih><option value="24">gilt 1 Tag</option><option value="168" selected>gilt 1 Woche</option><option value="720">gilt 30 Tage</option><option value="0">ohne Ablauf</option></select>'
                            + '<select data-im><option value="1">1 Person</option><option value="10">10 Personen</option><option value="0" selected>beliebig oft</option></select><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-igo>Erstellen</button></div>'
                            + '<p class="nw-muted">Mit dem Link kommt man direkt in den Club – auch wenn er „nur mit Einladung“ oder „mit Bewerbung“ ist.</p></div>'
                            + (r.items.length ? r.items.map(x => '<div class="nw-card' + (x.valid ? '' : ' tg-past') + '" data-ic="' + esc(x.code) + '"><div class="nw-row"><input readonly value="' + esc(base + x.code) + '" style="flex:1;font-family:monospace;font-size:.8rem"><button type="button" class="btn btn-sm" data-icopy title="Link kopieren" aria-label="Link kopieren">' + gnUi('kopieren') + '</button><button type="button" class="btn btn-sm" data-idel title="Einladung löschen" aria-label="Einladung löschen">' + gnUi('loeschen') + '</button></div>'
                                + '<div class="nw-muted">' + x.uses + (x.max ? ' / ' + x.max : '') + ' benutzt · ' + (x.expires ? 'bis ' + esc(dt(x.expires)) : 'ohne Ablauf') + (x.valid ? '' : ' · abgelaufen') + '</div></div>').join('') : '');
                        $('[data-igo]', pane).onclick = () => call('invite_new', { club: slug, hours: +$('[data-ih]', pane).value, max: +$('[data-im]', pane).value }).then(x => { toast(x.msg); show('invites'); }).catch(fail);
                        $$('[data-ic]', pane).forEach(el => {
                            $('[data-icopy]', el).onclick = () => { const i = $('input', el); i.select(); try { navigator.clipboard.writeText(i.value); toast('Kopiert.'); } catch (e) { document.execCommand('copy'); } };
                            $('[data-idel]', el).onclick = () => call('invite_delete', { club: slug, code: el.dataset.ic }).then(() => show('invites')).catch(fail);
                        });
                    }).catch(fail);
                }
                if (t === 'dash') {   // 9.3: Moderations-Dashboard – Rechte je Zeile kommen vom Server (Rangfolge), hier nur Anzeige
                    pane.innerHTML = '<span class="nw-muted">Lädt …</span>';
                    const RL = { owner: 'Besitzer:in', mod: 'Moderation', member: 'Mitglied', pending: 'Bewerbung' };
                    const day = ts => new Date(ts * 1000).toLocaleDateString('de-DE');
                    const load = () => call('moddash', { club: slug }).then(r => {
                        const durs = Object.entries(r.durations).sort((a, b) => (+a[0] || 1e9) - (+b[0] || 1e9));
                        const dsel = id => '<select data-bh aria-label="Dauer der Sperre"' + (id ? ' id="' + id + '"' : '') + '>' + durs.map(([h, l]) => '<option value="' + h + '"' + (h === '168' ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select>';
                        const mrow = m => '<tr data-m="' + esc(m.vrc_id) + '"><td data-l="Name"><b>' + esc(m.name || m.vrc_id) + '</b><div class="nw-muted cl-id">' + esc(m.vrc_id) + '</div></td><td data-l="Rolle">' + (RL[m.role] || esc(m.role)) + '</td><td data-l="seit">' + day(m.joined) + '</td><td data-l="Aktionen"><div class="cl-acts">'
                            + (m.can.accept ? '<button type="button" class="btn btn-sm btn-gold" data-do="accept">Aufnehmen</button><button type="button" class="btn btn-sm" data-do="decline">Ablehnen</button>' : '')
                            + (m.can.roles.length ? '<select data-role aria-label="Rolle von ' + esc(m.name || m.vrc_id) + '">' + m.can.roles.map(x => '<option value="' + x + '"' + (x === m.role ? ' selected' : '') + '>' + RL[x] + '</option>').join('') + '</select><button type="button" class="btn btn-sm" data-setrole>Rolle setzen</button>' : '')
                            + (m.can.kick ? '<button type="button" class="btn btn-sm" data-do="kick">Entfernen</button>' : '')
                            + (m.can.ban ? '<details class="cl-bandet"><summary class="btn btn-sm">Sperren</summary><div class="cl-banform">' + dsel('') + '<input data-br maxlength="300" placeholder="Grund (Pflicht, sieht die Person)" aria-label="Grund der Sperre"><button type="button" class="btn btn-sm btn-gold" data-ban>Sperren</button></div></details>' : '')
                            + (!m.can.accept && !m.can.roles.length && !m.can.kick && !m.can.ban ? '<span class="nw-muted">–</span>' : '') + '</div></td></tr>';
                        pane.innerHTML = '<div class="cl-mdash nx-masonry">'
                            + '<div class="nw-card sz-xl cl-kpis2"><span><b>' + r.counts.members + '</b> Mitglieder</span><span><b>' + r.counts.pending + '</b> Bewerbungen</span><span><b>' + r.counts.bans + '</b> Sperren</span><span class="nw-muted">Deine Rolle: ' + esc(RL[r.my_role] || (r.my_role === 'site_mod' ? 'Seiten-Moderation' : r.my_role)) + '</span>'
                            + '<span class="nw-muted">Du kannst nur Personen mit niedrigerer Rolle ändern; die Besitzer:in niemand. Alles landet im Protokoll. VRChat-Gruppen werden hier nicht verändert.</span></div>'
                            + '<div class="nw-card sz-l"><h3>Mitglieder & Rollen</h3><input type="search" data-mf placeholder="Name oder usr_… filtern" aria-label="Mitglieder filtern" style="width:100%;margin-bottom:8px">'
                            + '<div class="cl-tblwrap"><table class="cl-tbl cl-stack"><thead><tr><th>Name</th><th>Rolle</th><th>seit</th><th>Aktionen</th></tr></thead><tbody>' + r.members.map(mrow).join('') + '</tbody></table></div>'
                            + '<details class="cl-bandet" style="margin-top:10px"><summary class="btn btn-sm">Jemanden sperren, der nicht Mitglied ist</summary><div class="cl-banform"><input data-bt placeholder="usr_…" aria-label="VRChat-ID">' + dsel('') + '<input data-br maxlength="300" placeholder="Grund (Pflicht)" aria-label="Grund der Sperre"><button type="button" class="btn btn-sm btn-gold" data-banx>Sperren</button></div></details></div>'
                            + '<div class="nw-card sz-s"><h3>Sperren</h3>' + (r.bans.length ? r.bans.map(b => '<div class="cl-msg" data-b="' + esc(b.vrc_id) + '"><b>' + esc(b.name || b.vrc_id) + '</b><div class="nw-muted">' + (b.until ? 'bis ' + esc(dt(b.until)) : 'dauerhaft') + ' · von ' + esc(b.by) + '</div>'
                                + (b.reason ? '<div class="nw-text">' + esc(b.reason) + '</div>' : '') + (b.appeal_status === 'open' ? '<div class="nw-text">Einspruch: ' + esc(b.appeal) + '</div>' : '')
                                + (b.can_unban ? '<div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm" data-unban>Aufheben</button></div>' : '<div class="nw-muted">Aufheben nur durch eine höhere Rolle.</div>') + '</div>').join('') : '<p class="nw-muted">Niemand gesperrt.</p>') + '</div>'
                            + '<div class="nw-card sz-xl"><h3>Moderations-Protokoll</h3><input type="search" data-lf placeholder="Protokoll durchsuchen" aria-label="Protokoll durchsuchen" style="width:100%;margin-bottom:8px">'
                            + '<div class="cl-tblwrap"><table class="cl-tbl cl-stack"><thead><tr><th>Zeit</th><th>Wer</th><th>Was</th><th>Wen</th><th>Details</th></tr></thead><tbody>'
                            + (r.log.length ? r.log.map(l => '<tr><td data-l="Zeit">' + esc(dt(l.ts)) + '</td><td data-l="Wer">' + esc(l.actor) + '</td><td data-l="Was">' + esc(l.action) + '</td><td data-l="Wen">' + esc(l.target) + '</td><td data-l="Details">' + esc(l.detail) + '</td></tr>').join('') : '<tr><td colspan="5" class="nw-muted">Noch keine Einträge.</td></tr>') + '</tbody></table></div></div></div>';
                        const done = x => { toast(x.msg); load(); };
                        $$('tr[data-m]', pane).forEach(el => {
                            const tg = el.dataset.m;
                            $$('[data-do]', el).forEach(b => b.onclick = () => { if (b.dataset.do === 'kick' && !confirm('Entfernen?')) return; call('manage', { club: slug, do: b.dataset.do, target: tg }).then(done).catch(fail); });
                            const sr = $('[data-setrole]', el); if (sr) sr.onclick = () => call('mod_role', { club: slug, target: tg, role: $('[data-role]', el).value }).then(done).catch(fail);
                            const bn = $('[data-ban]', el); if (bn) bn.onclick = () => call('mod_ban', { club: slug, target: tg, hours: +$('[data-bh]', el).value, reason: $('[data-br]', el).value }).then(done).catch(fail);
                        });
                        const bx = $('[data-banx]', pane); if (bx) bx.onclick = () => { const f = bx.parentElement; call('mod_ban', { club: slug, target: $('[data-bt]', f).value.trim(), hours: +$('[data-bh]', f).value, reason: $('[data-br]', f).value }).then(done).catch(fail); };
                        $$('[data-b]', pane).forEach(el => { const u = $('[data-unban]', el); if (u) u.onclick = () => call('mod_unban', { club: slug, target: el.dataset.b }).then(done).catch(fail); });
                        const filt = (inp, rows) => { inp.oninput = () => { const q = inp.value.trim().toLowerCase(); rows.forEach(tr => { tr.hidden = q !== '' && !tr.textContent.toLowerCase().includes(q); }); }; };
                        filt($('[data-mf]', pane), $$('tr[data-m]', pane));
                        filt($('[data-lf]', pane), $$('.cl-tbl', pane)[1] ? $$('tbody tr', $$('.cl-tbl', pane)[1]) : []);
                    }).catch(e => { pane.innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
                    load();
                }
                if (t === 'stats') {   // 7.2: Statistik
                    pane.innerHTML = '<span class="nw-muted">Lädt …</span>';
                    call('stats', { club: slug }).then(st => {
                        const mx = Math.max(1, ...st.weeks.map(w => w.members));
                        pane.innerHTML = '<div class="cl-kpis">' + [['personen', st.members, 'Mitglieder'], ['funke', st.new_30, 'neu (30 Tage)'], ['datei', st.posts_30, 'Beiträge (30 Tage)'], ['kalender', st.events_next, 'kommende Events'], ['person', st.avg_going, 'Ø Zusagen je Event'], ['etikett', st.tickets_open, 'offene Tickets'], ['senden', st.pending, 'Bewerbungen']]
                            .map(([i, v, l]) => '<div class="nw-card"><span>' + gnSym(i) + '</span><b>' + esc(String(v)) + '</b><small>' + l + '</small></div>').join('') + '</div>'
                            + '<div class="nw-card"><h3>Mitglieder – letzte 12 Wochen</h3><div class="cl-spark">' + st.weeks.map(w => '<i title="' + w.members + '" style="height:' + Math.max(4, Math.round(w.members / mx * 100)) + '%"></i>').join('') + '</div></div>'
                            + (st.top.length ? '<div class="nw-card"><h3>Aktivste Mitglieder (30 Tage)</h3>' + st.top.map((x, i) => '<div class="nw-row"><span>' + (i + 1) + '. ' + esc(x.name) + '</span><span class="sp"></span><b>' + x.n + '</b></div>').join('') + '</div>' : '');
                    }).catch(fail);
                }
                if (t === 'apps') {
                    const a = d.applications || [];
                    pane.innerHTML = a.length ? a.map(x => '<div class="nw-card" data-m="' + esc(x.vrc_id) + '"><div class="nw-row"><b>' + esc(x.name || x.vrc_id) + '</b><span class="nw-muted">' + dt(x.at) + '</span><span class="sp"></span>'
                        + '<button type="button" class="btn btn-sm btn-gold" data-do="accept">Aufnehmen</button><button type="button" class="btn btn-sm" data-do="decline">Ablehnen</button></div>'
                        + x.answers.map(q => '<div class="nw-muted" style="margin-top:4px">' + esc(q.q) + '</div><div class="nw-text">' + esc(q.a) + '</div>').join('') + '</div>').join('') : '<div class="nw-muted">Keine offenen Bewerbungen.</div>';
                    $$('[data-m]', pane).forEach(el => $$('[data-do]', el).forEach(b => b.onclick = () => call('manage', { club: slug, do: b.dataset.do, target: el.dataset.m }).then(r => { toast(r.msg); reload(); }).catch(fail)));
                }
            };
            $$('[data-t]', body).forEach(b => b.onclick = () => show(b.dataset.t));
            show(tab);
            const ag = $('[data-appealgo]', body); if (ag) ag.onclick = () => call('appeal', { club: slug, text: $('[data-appeal]', body).value }).then(r => { toast(r.msg); reload(); }).catch(fail);
            $$('[data-goclub]', body).forEach(a => a.onclick = ev => { ev.preventDefault(); openClub(a.dataset.goclub); });
            const j = $('[data-join]', body);
            if (j) j.onclick = () => {
                if (c.adult && !j.dataset.ok) {   // 7.3.2: 18+-Club – Regeln zuerst bestätigen
                    const jb0 = $('[data-joinbox]', body);
                    jb0.innerHTML = '<div class="nw-card cl-rules18"><b>Regeln dieses 18+-Clubs</b><div class="nw-text" style="white-space:pre-wrap;margin:6px 0">' + esc(c.rules) + '</div>'
                        + '<label class="cl-chk"><input type="checkbox" data-acc> Ich habe die Regeln gelesen und halte mich daran.</label><div class="nw-row"><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-accgo>Weiter</button></div></div>';
                    $('[data-accgo]', jb0).onclick = () => { if (!$('[data-acc]', jb0).checked) return toast('Bitte bestätige die Regeln.', 'error'); j.dataset.ok = '1'; jb0.innerHTML = ''; j.click(); };
                    return;
                }
                const acc = c.adult ? { accept_rules: 1 } : {};
                if (invite && c.join_mode !== 'open') return call('join', Object.assign({ club: slug, code: invite }, acc)).then(r => { invite = ''; toast(r.msg); reload(); }).catch(fail);
                if (c.join_mode !== 'apply' || !c.questions.length) return call('join', Object.assign({ club: slug }, acc)).then(r => { toast(r.msg); reload(); }).catch(fail);
                const jb = $('[data-joinbox]', body);
                jb.innerHTML = '<div class="cl-form" style="margin-top:10px">' + c.questions.map((q, i) => '<label class="cl-wide">' + esc(q) + '<textarea rows="2" maxlength="500" data-ans="' + i + '"></textarea></label>').join('')
                    + '</div><div class="nw-row"><span class="nw-muted">Mit der Bewerbung akzeptierst du die Regeln des Clubs.</span><span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-apply>Bewerbung senden</button></div>';
                $('[data-apply]', jb).onclick = () => call('join', Object.assign({ club: slug, answers: $$('[data-ans]', jb).map(t => t.value) }, acc)).then(r => { toast(r.msg); reload(); }).catch(fail);
            };
            const lv = $('[data-leave]', body); if (lv) lv.onclick = () => confirm('Club verlassen?') && call('leave', { club: slug }).then(r => { toast(r.msg); go('mine'); }).catch(fail);
            const ed = $('[data-edit]', body); if (ed) ed.onclick = () => clubForm(c, d.plan);
        }).catch(e => { body.innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
    }
    function go(v) { view = v; if (v === 'browse') browse(false); if (v === 'mine') browse(true); if (v === 'cal') calendar(); if (v === 'new') clubForm(null); }

    window.NexusClubs = { open(name, sub) { if (name !== 'clubs') return; if (sub === 'cal') go('cal'); else if (sub === 'mine') go('mine'); else if (cur && view === 'club') openClub(cur); else go('browse'); } };
    const p = new URLSearchParams(location.search).get('club');
    if (p) { const b = document.querySelector('#tabs [data-tab="clubs"]'); if (b) b.click(); openClub(p); }
    else { const curPane = document.querySelector('.vx-tab:not([hidden])'); if (curPane && curPane.dataset.pane === 'clubs') go('browse'); }
})();
