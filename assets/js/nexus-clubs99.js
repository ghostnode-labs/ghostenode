/* VRC Nexus 9.9 – Clubs: 💬 Chat · ✅ Planung (Aufgabenliste) · 🎤 Bühne (Hand heben) · ⭐ Punkte (freiwillig) · 🎯 Ziele · 🏅 Abzeichen.
 * Wird von nexus-clubs.js eingehängt (gleiche Datei in der Webseite und in der VRC-Nexus-App). Alle Nutzertexte werden maskiert, alle Klicks über
 * data-…-Attribute (keine Inline-Skripte, strenge CSP). Rechte prüft der Server bei jeder Anfrage; hier wird nur ausgeblendet.
 * Eigene Umsetzung; Spenden-Ziele sind nur Links + von Hand gepflegte Balken – keine Zahlungsabwicklung. */
(function () {
    const T = s => (window.t ? window.t(s) : s);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    const https = u => /^https:\/\/[^\s"'<>]+$/.test(String(u || ''));
    const TABS = { chat99: 'Chat', plan99: 'Planung', stage99: 'Bühne', pts99: 'Punkte', goal99: 'Ziele' };
    let timer = null;
    const stop = () => { if (timer) clearInterval(timer); timer = null; };
    const dt = ts => new Date(ts * 1000).toLocaleString(undefined, { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });

    function bar(g) {
        return '<div class="cl-goal"><b>' + gnUi('ziel') + ' ' + esc(g.title) + '</b>'
            + (g.target > 0 ? '<div class="cl-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + g.percent + '"><i style="width:' + g.percent + '%"></i></div>'
                + '<div class="nw-muted">' + g.current + ' / ' + g.target + ' ' + esc(g.unit) + ' (' + g.percent + ' %) · ' + esc(T('vom Club von Hand gepflegt')) + '</div>' : '')
            + (https(g.url) ? '<div><a href="' + esc(g.url) + '" target="_blank" rel="noopener noreferrer">↗ ' + esc(g.host || g.url) + '</a> <span class="nw-muted">' + esc(T('Externe Seite des Clubs – keine Zahlung über GhostNode, keine Provision.')) + '</span></div>' : '') + '</div>';
    }
    const ext = {
        head(d) { return d.goals && d.goals.length ? '<div class="cl-goals">' + d.goals.map(bar).join('') + '</div>' : ''; },
        tabs(d) {
            if (!d.is_member) return [];
            const t = [['chat99', TABS.chat99], ['plan99', TABS.plan99], ['stage99', TABS.stage99], ['pts99', TABS.pts99]];
            if (d.is_staff) t.push(['goal99', TABS.goal99]);
            return t.map(([k, l]) => [k, T(l)]);
        },
        owns: t => Object.prototype.hasOwnProperty.call(TABS, t),
        badges(m) {
            return (m.badges || []).map(b => '<span class="cl-badge" role="img" aria-label="' + esc(b.title) + '" title="' + esc(b.title) + '"' + (/^#[0-9a-f]{6}$/i.test(b.color || '') ? ' style="border-color:' + b.color + '"' : '') + '>' + esc(b.icon) + ' ' + esc(b.title) + '</span>').join('');
        },
        render(t, pane, x) {
            stop();
            pane.innerHTML = '<span class="nw-muted">' + esc(T('Lädt …')) + '</span>';
            ({ chat99: chat, plan99: plan, stage99: stage, pts99: points, goal99: goals })[t](pane, x);
        },
    };

    // ---------- 💬 Chat: vorhandener Chat-Raum des Clubs ----------
    function chat(pane, x) {
        const { call, slug, toast, fail } = x;
        call('chat', { club: slug }).then(r => {
            let h = '<div class="nw-card"><h3>' + gnUi('chat') + ' ' + esc(T('Club-Chat')) + '</h3>';
            if (!r.linked) h += '<p class="nw-muted">' + esc(T('Für diesen Club ist noch kein Chat-Raum verknüpft.')) + '</p>';
            else if (!r.space) h += '<p class="nw-muted">' + esc(T('Der verknüpfte Chat-Raum ist nicht mehr verfügbar.')) + '</p>';
            else if (!r.member) h += '<p>' + esc(T('Der Club-Chat liegt im Raum')) + ' <b>' + esc(r.space.name) + '</b>. ' + esc(T('Tritt dem Raum unter Community → Chaträume bei, um mitzulesen.')) + '</p>';
            else h += '<p class="nw-muted">' + esc(T('Raum')) + ': <b>' + esc(r.space.name) + '</b></p>'
                + (r.rooms.length ? r.rooms.map(c => '<div class="nw-row"><b># ' + esc(c.name) + '</b>' + (c.enc ? ' <span class="nw-muted">' + gnUi('schloss') + '</span>' : '') + (c.mention ? ' <span class="nw-muted">@</span>' : c.unread ? ' <span class="nw-muted">(' + c.unread + ')</span>' : '')
                    + '<span class="sp"></span><button type="button" class="btn btn-sm btn-gold" data-open="' + c.id + '" data-srv="' + r.space.id + '">' + esc(T('Im Chat öffnen')) + '</button></div>').join('') : '<span class="nw-muted">' + esc(T('Keine Kanäle sichtbar.')) + '</span>');
            if (r.can_link) h += '<div class="nw-row" style="margin-top:10px"><input data-sp maxlength="40" placeholder="' + esc(T('Adresse deines Chat-Raums (leer = lösen)')) + '" style="flex:1;min-width:160px" value="' + esc(r.space ? r.space.slug : '') + '"><button type="button" class="btn btn-sm" data-link>' + esc(T('Verknüpfen')) + '</button></div>'
                + '<div class="nw-muted">' + esc(T('Nur der Raum, der dir selbst gehört. Wer den Raum nicht sehen darf, sieht hier nichts.')) + '</div>';
            pane.innerHTML = h + '</div>';
            $$('[data-open]', pane).forEach(b => b.onclick = () => {
                const U = window.NexusUI;
                if (U && U.store && U.tab) { U.store.set('rmSrv', +b.dataset.srv); U.store.set('rmRoom', +b.dataset.open); U.tab('community', 'feed'); }
                else toast(T('Öffne den Raum unter Community → Chaträume.'));
            });
            const lk = $('[data-link]', pane); if (lk) lk.onclick = () => call('chat_link', { club: slug, space: $('[data-sp]', pane).value.trim() }).then(r2 => { toast(r2.msg); chat(pane, x); }).catch(fail);
        }).catch(e => { pane.innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
    }

    // ---------- ✅ Planung: gemeinsame Aufgabenliste je Club und je Event ----------
    function plan(pane, x) {
        const { call, d, slug, toast, fail } = x;
        let ev = 0;
        const opts = '<option value="0">' + esc(T('Ganzer Club')) + '</option>' + (d.events || []).map(e => '<option value="' + e.id + '">' + esc(e.title) + ' · ' + esc(dt(e.starts)) + '</option>').join('');
        pane.innerHTML = '<div class="nw-card"><div class="nw-row"><h3 style="margin:0">' + gnUi('ok') + ' ' + esc(T('Gemeinsame Planung')) + '</h3><span class="sp"></span><select data-ev aria-label="' + esc(T('Liste')) + '">' + opts + '</select></div><div data-list></div>'
            + '<div class="nw-row" style="margin-top:10px"><input data-nt maxlength="120" placeholder="' + esc(T('Neue Aufgabe …')) + '" style="flex:1;min-width:160px"><label class="cl-chk"><input type="checkbox" data-me> ' + esc(T('Ich übernehme sie')) + '</label><button type="button" class="btn btn-sm btn-gold" data-add>' + esc(T('Hinzufügen')) + '</button></div></div>';
        const draw = r => {
            $('[data-list]', pane).innerHTML = (r.total ? '<div class="nw-muted">' + r.done + ' / ' + r.total + ' ' + esc(T('erledigt')) + '</div>' : '<div class="nw-muted">' + esc(T('Noch keine Aufgaben.')) + '</div>')
                + r.items.map(i => '<div class="nw-row cl-task" data-id="' + i.id + '"><label class="cl-chk"><input type="checkbox" data-done' + (i.done ? ' checked' : '') + '> <span' + (i.done ? ' style="text-decoration:line-through"' : '') + '>' + esc(i.title) + '</span></label>'
                    + '<span class="sp"></span><span class="nw-muted">' + (i.assignee ? gnUi('person') + ' ' + esc(i.assignee_name || i.assignee) : '') + '</span>'
                    + (i.mine ? '<button type="button" class="btn btn-sm" data-free>' + esc(T('Abgeben')) + '</button>' : !i.assignee ? '<button type="button" class="btn btn-sm" data-take>' + esc(T('Übernehmen')) + '</button>' : '')
                    + (r.staff || i.own ? '<button type="button" class="btn btn-sm" data-del aria-label="' + esc(T('Löschen')) + '">' + gnUi('loeschen') + '</button>' : '') + '</div>').join('');
            $$('.cl-task', pane).forEach(el => { const id = +el.dataset.id;
                $('[data-done]', el).onchange = e => call('task_set', { club: slug, id, done: e.target.checked ? 1 : 0 }).then(draw).catch(fail);
                const tk = $('[data-take]', el); if (tk) tk.onclick = () => call('task_set', { club: slug, id, assignee: 'me' }).then(draw).catch(fail);
                const fr = $('[data-free]', el); if (fr) fr.onclick = () => call('task_set', { club: slug, id, assignee: '' }).then(draw).catch(fail);
                const dl = $('[data-del]', el); if (dl) dl.onclick = () => call('task_delete', { club: slug, id }).then(draw).catch(fail); });
        };
        const load = () => call('task_list', { club: slug, event: ev }).then(draw).catch(fail);
        $('[data-ev]', pane).onchange = e => { ev = +e.target.value; load(); };
        $('[data-add]', pane).onclick = () => { const i = $('[data-nt]', pane); call('task_add', { club: slug, event: ev, title: i.value, assignee: $('[data-me]', pane).checked ? 'me' : '' }).then(r => { i.value = ''; toast(r.msg); draw(r); }).catch(fail); };
        if (d.plan && d.plan.board && https(d.plan.board)) pane.insertAdjacentHTML('beforeend', '<div class="nw-muted" style="margin-top:6px"><a href="' + esc(d.plan.board) + '" target="_blank" rel="noopener noreferrer">' + esc(T('Planungs-Board öffnen')) + ' ↗</a></div>');
        load();
    }

    // ---------- 🎤 Bühne: Sprecher, Zuhörer, Hand heben ----------
    function stage(pane, x) {
        const { call, d, slug, staff, toast, fail } = x;
        const list = (d.events || []).filter(e => e.status === 'active');
        if (!list.length) { pane.innerHTML = '<div class="nw-card nw-muted">' + esc(T('Die Bühne gehört zu einem Event – lege zuerst ein Event an.')) + '</div>'; return; }
        let ev = list[0].id;
        pane.innerHTML = '<div class="nw-card"><div class="nw-row"><h3 style="margin:0">' + gnUi('mikrofon') + ' ' + esc(T('Bühnen-Modus')) + '</h3><span class="sp"></span><select data-ev aria-label="Event">' + list.map(e => '<option value="' + e.id + '">' + esc(e.title) + ' · ' + esc(dt(e.starts)) + '</option>').join('') + '</select></div><div data-st></div></div>';
        const act = (a, extra) => call(a, Object.assign({ club: slug, event: ev }, extra || {})).then(r => { if (r.msg) toast(r.msg); draw(r); }).catch(fail);
        const draw = r => {
            const mine = r.mine || {};
            let h = '<p class="nw-muted">' + esc(T('Sprecher reden, Zuhörer sind stumm. Wer etwas sagen möchte, hebt die Hand – die Leitung gibt das Wort. Das ist eine Absprache im Club; der Sprachserver erzwingt die Stummschaltung nicht.')) + '</p>'
                + (r.voice ? '<div class="nw-muted">' + gnUi('ton') + ' ' + esc(T('Sprachkanal')) + ': ' + esc(r.voice.name) + '</div>' : '');
            if (!r.open) h += '<p>' + esc(T('Die Bühne ist geschlossen.')) + '</p>' + (staff ? '<button type="button" class="btn btn-sm btn-gold" data-open>' + gnUi('mikrofon') + ' ' + esc(T('Bühne öffnen')) + '</button>' : '');
            else {
                h += '<div class="nw-row"><b>' + esc(T('Deine Rolle')) + ': ' + (mine.role === 'speaker' ? '' + esc(T('Sprecher')) : '' + esc(T('Zuhörer'))) + '</b><span class="sp"></span>'
                    + (mine.role !== 'speaker' ? '<button type="button" class="btn btn-sm' + (mine.hand ? '' : ' btn-gold') + '" data-hand="' + (mine.hand ? 0 : 1) + '">' + (mine.hand ? esc(T('Hand senken')) : '' + esc(T('Hand heben'))) + '</button>' : '')
                    + (staff ? '<button type="button" class="btn btn-sm" data-close>' + esc(T('Bühne schließen')) + '</button>' : '') + '</div>'
                    + '<h4>' + gnUi('mikrofon') + ' ' + esc(T('Sprecher')) + ' (' + r.speakers.length + ')</h4>' + (r.speakers.length ? r.speakers.map(s => '<div class="nw-row"><span>' + esc(s.name || s.vrc_id) + '</span><span class="sp"></span>' + (staff ? '<button type="button" class="btn btn-sm" data-grant="' + esc(s.vrc_id) + '" data-role="listener">' + esc(T('Wort entziehen')) + '</button>' : '') + '</div>').join('') : '<div class="nw-muted">' + esc(T('Noch niemand (die Leitung spricht immer).')) + '</div>')
                    + '<h4>' + gnUi('stopp') + ' ' + esc(T('Hände')) + ' (' + r.hands.length + ')</h4>' + (r.hands.length ? r.hands.map(s => '<div class="nw-row"><span>' + esc(s.name || s.vrc_id) + '</span><span class="sp"></span>' + (staff ? '<button type="button" class="btn btn-sm btn-gold" data-grant="' + esc(s.vrc_id) + '" data-role="speaker">' + esc(T('Wort geben')) + '</button>' : '') + '</div>').join('') : '<div class="nw-muted">' + esc(T('Keine Hand oben.')) + '</div>')
                    + '<div class="nw-muted" style="margin-top:6px">' + gnUi('kopfhoerer') + ' ' + r.listeners + ' ' + esc(T('Zuhörer')) + '</div>';
            }
            const st = $('[data-st]', pane); st.innerHTML = h;
            const o = $('[data-open]', st); if (o) o.onclick = () => act('stage_open', { open: 1 });
            const c = $('[data-close]', st); if (c) c.onclick = () => act('stage_open', { open: 0 });
            $$('[data-hand]', st).forEach(b => b.onclick = () => act('stage_hand', { on: +b.dataset.hand }));
            $$('[data-grant]', st).forEach(b => b.onclick = () => act('stage_grant', { target: b.dataset.grant, role: b.dataset.role }));
        };
        const load = () => { if (!pane.isConnected || !$('[data-st]', pane)) return stop(); call('stage', { club: slug, event: ev }).then(draw).catch(() => {}); };
        $('[data-ev]', pane).onchange = e => { ev = +e.target.value; load(); };
        load(); timer = setInterval(load, 5000);   // Hände und Sprechrecht ohne Neuladen
    }

    // ---------- ⭐ Anwesenheit & Punkte (freiwillig, jederzeit löschbar) ----------
    function points(pane, x) {
        const { call, slug, toast, fail } = x;
        const draw = r => {
            let h = '<div class="nw-card"><h3>' + gnUi('stern') + ' ' + esc(T('Anwesenheit & Punkte')) + '</h3><p class="nw-muted">' + esc(T('Freiwillig: Wenn du mitmachst, zählt die Club-Leitung dich beim Einlass mit und du bekommst')) + ' ' + r.points_per_event + ' ' + esc(T('Punkte je Event. Andere Mitglieder mit Opt-in sehen deinen Namen in der Rangliste. Du kannst jederzeit aussteigen – dann werden alle deine Punkte und Anwesenheiten in diesem Club gelöscht.')) + '</p>';
            if (!r.optin) h += '<button type="button" class="btn btn-gold" data-on>' + esc(T('Ich mache mit')) + '</button>';
            else {
                h += '<div class="nw-row"><b>' + esc(T('Meine Punkte')) + ': ' + r.mine.points + '</b><span class="nw-muted">· ' + r.mine.events + ' ' + esc(T('Events')) + '</span><span class="sp"></span><button type="button" class="btn btn-sm" data-off>' + esc(T('Aussteigen und alles löschen')) + '</button></div>'
                    + '<h4>' + gnUi('pokal') + ' ' + esc(T('Rangliste')) + '</h4>' + (r.board.length ? r.board.map((b, i) => '<div class="nw-row cl-mem"><span>' + (i + 1) + '.</span><b>' + esc(b.name || b.vrc_id) + (b.me ? ' (' + esc(T('du')) + ')' : '') + '</b><span class="sp"></span><span>' + b.points + ' ' + esc(T('Punkte')) + ' · ' + b.events + '</span></div>').join('') : '<div class="nw-muted">' + esc(T('Noch niemand auf der Liste.')) + '</div>');
            }
            pane.innerHTML = h + '</div>';
            const on = $('[data-on]', pane); if (on) on.onclick = () => call('attend_set', { club: slug, on: 1 }).then(r2 => { toast(r2.msg); draw(r2); }).catch(fail);
            const off = $('[data-off]', pane); if (off) off.onclick = async () => { if (window.UI && window.UI.confirmAsk && !(await window.UI.confirmAsk(T('Alle deine Punkte und Anwesenheiten in diesem Club löschen?')))) return; call('attend_set', { club: slug, on: 0 }).then(r2 => { toast(r2.msg); draw(r2); }).catch(fail); };
        };
        call('attend', { club: slug }).then(draw).catch(e => { pane.innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
    }

    // ---------- 🎯 Ziele (Leitung): nur Link + von Hand gepflegter Balken ----------
    function goals(pane, x) {
        const { call, slug, toast, fail, reload } = x;
        call('goals', { club: slug }).then(r => {
            const form = g => '<div class="nw-card" data-g="' + (g ? g.id : 0) + '"><div class="cl-form"><label class="cl-wide">' + esc(T('Titel')) + '<input data-f="title" maxlength="80" value="' + esc(g ? g.title : '') + '"></label>'
                + '<label class="cl-wide">' + esc(T('Link zu deiner Seite (https, z. B. Ko-fi)')) + '<input data-f="url" maxlength="300" placeholder="https://ko-fi.com/…" value="' + esc(g ? g.url : '') + '"></label>'
                + '<label>' + esc(T('Aktuell')) + '<input type="number" min="0" data-f="current" value="' + (g ? g.current : 0) + '"></label><label>' + esc(T('Ziel')) + '<input type="number" min="0" data-f="target" value="' + (g ? g.target : 0) + '"></label>'
                + '<label>' + esc(T('Einheit')) + '<input data-f="unit" maxlength="12" placeholder="€" value="' + esc(g ? g.unit : '') + '"></label></div>'
                + '<div class="nw-row"><span class="sp"></span>' + (g ? '<button type="button" class="btn btn-sm" data-del>' + esc(T('Entfernen')) + '</button>' : '') + '<button type="button" class="btn btn-sm btn-gold" data-save>' + esc(T('Speichern')) + '</button></div></div>';
            pane.innerHTML = '<p class="nw-muted">' + esc(T('Unterstützer-Ziele zeigen einen Link zu deiner eigenen Seite und einen Fortschrittsbalken, den du selbst pflegst. GhostNode wickelt keine Zahlung ab, prüft keine Beträge und nimmt keine Provision. Höchstens 3 Ziele.')) + '</p>'
                + r.goals.map(form).join('') + (r.goals.length < 3 ? '<div class="nw-muted">' + esc(T('Neues Ziel')) + '</div>' + form(null) : '');
            $$('[data-g]', pane).forEach(el => {
                const v = k => $('[data-f="' + k + '"]', el).value;
                $('[data-save]', el).onclick = () => call('goal_save', { club: slug, id: +el.dataset.g, title: v('title'), url: v('url'), current: +v('current') || 0, target: +v('target') || 0, unit: v('unit') }).then(r2 => { toast(r2.msg); reload(); }).catch(fail);
                const dl = $('[data-del]', el); if (dl) dl.onclick = () => call('goal_delete', { club: slug, id: +el.dataset.g }).then(r2 => { toast(r2.msg); reload(); }).catch(fail);
            });
        }).catch(e => { pane.innerHTML = '<div class="vx-error">' + esc(e.message) + '</div>'; });
    }

    window.NexusClubsExt = ext;
})();
