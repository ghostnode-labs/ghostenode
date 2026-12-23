'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity Etappe 2 – Chaträume im Browser (community.php, POST act=room_…; Server: inc/modules/community_rooms.php → rooms.php/spaces.php).
// Der Browser zeigt nur an: jede Aktion prüft der Server mit den vorhandenen Raum-Rechten. 🔒-Kanäle (Ende-zu-Ende) gibt es hier nur als Hinweis „🔒 nur in der App“.
// Nur DOM-Aufbau mit textContent (nie HTML aus Zeichenketten), keine Inline-Skripte; den CSRF-Kopf setzt assets/js/csrf.js an fetch().
(function () {
    if (document.body.getAttribute('data-gc-app') !== '1') return;
    var host = document.querySelector('.gc-pane[data-pane="rooms"]');
    if (!host) return;
    var live = document.getElementById('gcLive');
    var S = { servers: [], labels: {}, me: '', server: null, room: null, access: null, items: [], seen: {}, timer: 0 };

    // Dialoge und zusammengesetzte Texte übersetzen, bevor Namen oder Fehlerdetails dazukommen.
    function tr(text, name) {
        var label = window.gnT ? window.gnT(text) : text;
        return name === undefined ? label : label.replace('{name}', function () { return name; });
    }
    function say(t) { if (live) live.textContent = t || ''; }
    function api(act, data) {
        var fd = new FormData();
        fd.append('act', act);
        Object.keys(data || {}).forEach(function (k) { var v = data[k]; fd.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v)); });
        return fetch('community.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { error: r.status === 403 ? 'Kein Zugriff – bitte neu anmelden.' : 'Serverfehler.' }; }); })
            .then(function (j) { if (j && j.error) throw new Error(j.error); if (j && j.msg) say(j.msg); return j || {}; });
    }
    function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; }
    function btn(text, fn, cls, title) {
        var b = el('button', 'btn ' + (cls || ''), text); if (String(text).charAt(0) === '@') b.replaceChildren(gnUiEl(String(text).slice(1))); b.type = 'button'; if (title) b.title = title;
        b.addEventListener('click', function () { b.disabled = true; Promise.resolve().then(fn).catch(function (e) { say('' + e.message); }).then(function () { b.disabled = false; }); });
        return b;
    }
    function field(form, label, id, opt) {
        opt = opt || {};
        var l = el('label', '', label); l.htmlFor = id;
        var i = el(opt.area ? 'textarea' : (opt.select ? 'select' : 'input')); i.id = id;
        if (opt.max) i.maxLength = opt.max;
        if (opt.type) i.type = opt.type;
        if (opt.rows) i.rows = opt.rows;
        if (opt.value !== undefined) i.value = opt.value;
        (opt.options || []).forEach(function (o) { var x = el('option', '', o[1]); x.value = o[0]; i.appendChild(x); });
        form.appendChild(l); form.appendChild(i);
        return i;
    }
    function when(ts) { try { return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }); } catch (e) { return ''; } }
    function has(perms, p) { return (perms || []).indexOf(p) >= 0; }
    function curServer() { return S.servers.filter(function (s) { return s.id === S.server; })[0] || null; }
    function curChannel() { var s = curServer(); return s ? (s.channels.filter(function (c) { return c.id === S.room; })[0] || null) : null; }
    function stopTimer() { if (S.timer) { clearInterval(S.timer); S.timer = 0; } }

    // ---------- Grundgerüst ----------
    var bar = el('div', 'gr-bar'), cols = el('div', 'gr-cols'), nav = el('nav', 'gr-chans'), main = el('section', 'gr-main'), side = el('aside', 'gr-side');
    nav.setAttribute('aria-label', 'Kanäle'); main.setAttribute('aria-label', 'Nachrichten'); side.setAttribute('aria-label', 'Details und Verwaltung');
    cols.appendChild(nav); cols.appendChild(main); cols.appendChild(side);
    host.textContent = ''; host.appendChild(bar); host.appendChild(cols);
    host.setAttribute('aria-busy', 'false');

    function renderBar() {
        bar.textContent = '';
        var g = el('div', 'gr-servers'); g.setAttribute('role', 'group'); g.setAttribute('aria-label', 'Server');
        S.servers.forEach(function (s) {
            var b = el('button', 'btn' + (s.id === S.server ? ' btn-gold' : ''), s.name); b.type = 'button'; b.setAttribute('aria-pressed', s.id === S.server ? 'true' : 'false');
            b.addEventListener('click', function () { S.server = s.id; S.room = null; stopTimer(); renderAll(); });
            g.appendChild(b);
        });
        bar.appendChild(g);
        var row = el('div', 'gr-tools');
        row.appendChild(btn('＋ Beitreten', function () { showJoin(); }));
        row.appendChild(btn('Community-Raum anlegen', function () { showCreate(); }));
        row.appendChild(btn('↻ Aktualisieren', function () { return load(true); }));
        bar.appendChild(row);
    }
    function renderNav() {
        nav.textContent = '';
        var s = curServer();
        if (!s) { nav.appendChild(el('p', 'muted', 'Noch kein Server.')); return; }
        if (s.id !== 0) {
            var lv = btn('Server verlassen', function () {
                if (!window.confirm(tr('Den Server „{name}“ wirklich verlassen?', s.name))) return;
                return api('room_leave', { server: s.id }).then(function () { S.server = 0; S.room = null; stopTimer(); return load(false); });
            }, 'gr-small');
            nav.appendChild(lv);
        }
        var cats = s.categories.slice().sort(function (a, b) { return b.position - a.position || a.id - b.id; });
        var groups = cats.map(function (c) { return { name: c.name, id: c.id, ch: [] }; });
        var loose = { name: 'Weitere', id: 0, ch: [] };
        s.channels.forEach(function (c) { var g = groups.filter(function (x) { return x.id === c.category; })[0] || loose; g.ch.push(c); });
        if (loose.ch.length) groups.push(loose);
        groups.forEach(function (g) {
            if (!g.ch.length) return;
            nav.appendChild(el('h4', 'gr-cat', g.name));
            var ul = el('ul', 'gr-list');
            g.ch.forEach(function (c) {
                var li = el('li');
                var label = c.name + (c.unread ? ' (' + c.unread + (c.mention ? ' @' : '') + ')' : '');
                var b = el('button', 'gr-chan' + (c.id === S.room ? ' on' : ''), label); b.type = 'button';
                if (c.enc || c.type === 'announce') { var sym = gnUiEl(c.enc ? 'schloss' : 'glocke'); sym.removeAttribute('aria-hidden'); sym.setAttribute('role', 'img'); sym.setAttribute('aria-label', c.enc ? 'verschlüsselt' : 'Ankündigungen'); b.prepend(sym, ' '); }
                if (c.enc) { b.setAttribute('aria-disabled', 'true'); b.title = 'nur in der App'; b.addEventListener('click', function () { say('Verschlüsselte Kanäle gibt es nur in der App.'); }); }
                else { if (c.id === S.room) b.setAttribute('aria-current', 'true'); b.addEventListener('click', function () { openRoom(c.id); }); }
                li.appendChild(b);
                if (c.enc) li.appendChild(el('span', 'muted gr-lock', 'nur in der App'));
                ul.appendChild(li);
            });
            nav.appendChild(ul);
        });
        if (!s.channels.length) nav.appendChild(el('p', 'muted', 'Noch keine Kanäle.'));
    }
    function renderAll() { renderBar(); renderNav(); renderMain(); renderSide(); }

    // ---------- Laden ----------
    function load(keep) {
        return api('room_list', { seen: S.seen }).then(function (r) {
            S.servers = r.servers || []; S.labels = r.permissions || {}; S.me = r.me || '';
            if (!curServer()) S.server = S.servers.length ? S.servers[0].id : null;
            if (!keep || !curChannel()) S.room = keep ? S.room : null;
            if (S.room && !curChannel()) S.room = null;
            renderAll();
            if (S.room) return refreshRoom();
        }).catch(function (e) { host.textContent = ''; host.appendChild(el('p', 'gc-err', '' + e.message)); });
    }

    // ---------- Beitreten / anlegen ----------
    function dialog(title, nodes) {
        main.textContent = ''; stopTimer(); S.room = null; renderNav();
        main.appendChild(el('h3', 'gr-h', title));
        nodes.forEach(function (n) { main.appendChild(n); });
        side.textContent = '';
    }
    function showJoin() {
        var f = el('form', 'gc-form'); f.noValidate = true;
        var code = field(f, 'Einladungscode', 'grCode', { max: 20 });
        var row = el('div', 'gc-row'); row.appendChild(btn('Mit Code beitreten', function () { var v = code.value.trim(); if (!v) return; return api('room_join', { code: v }).then(function (r) { return load(false).then(function () { if (r.server !== undefined) { S.server = r.server; renderAll(); } }); }); }, 'btn-gold'));
        f.appendChild(row); f.addEventListener('submit', function (e) { e.preventDefault(); });
        var list = el('div', 'gr-found');
        var q = el('form', 'gc-form'); q.noValidate = true;
        var qi = field(q, 'Öffentliche Räume suchen', 'grQ', { max: 60 });
        var qr = el('div', 'gc-row'); qr.appendChild(btn('Suchen', function () { return discover(qi.value.trim(), list); })); q.appendChild(qr);
        q.addEventListener('submit', function (e) { e.preventDefault(); });
        dialog('Beitreten', [f, q, list]);
        discover('', list);
    }
    function discover(q, list) {
        return api('room_discover', { q: q }).then(function (r) {
            list.textContent = '';
            var items = r.items || [];
            if (!items.length) { list.appendChild(el('p', 'muted', 'Keine öffentlichen Räume gefunden.')); return; }
            var ul = el('ul', 'gc-clubs');
            items.forEach(function (s) {
                var li = el('li'), h = el('p', 'gc-name'); h.appendChild(el('b', '', s.name)); h.appendChild(el('span', 'muted', ' · ' + s.members + ' Mitglieder'));
                li.appendChild(h);
                if (s.descr) li.appendChild(el('p', 'muted', s.descr));
                var row = el('div', 'gc-row');
                if (s.mine === 'active' || s.mine === 'owner') row.appendChild(el('span', 'muted', 'Du bist Mitglied.'));
                else if (s.mine === 'pending') row.appendChild(el('span', 'muted', 'Deine Anfrage liegt beim Team.'));
                else if (s.mine === 'banned') row.appendChild(el('span', 'muted', 'Gesperrt.'));
                else if (s.join_mode === 'invite') row.appendChild(el('span', 'muted', 'Nur mit Einladungscode.'));
                else if (s.join_mode === 'open') row.appendChild(btn('Beitreten', function () { return api('room_join', { space: s.id }).then(function () { return load(false); }); }, 'btn-gold'));
                else row.appendChild(btn('Anfrage senden', function () {
                    var t = window.prompt(s.question || tr('Warum möchtest du beitreten? (mindestens 10 Zeichen)'), ''); if (t === null) return;
                    return api('room_join', { space: s.id, application: t }).then(function () { return discover(q, list); });
                }, 'btn-gold'));
                li.appendChild(row); ul.appendChild(li);
            });
            list.appendChild(ul);
        }).catch(function (e) { say('' + e.message); });
    }
    function showCreate() {
        var f = el('form', 'gc-form'); f.noValidate = true;
        var name = field(f, 'Name des Raums', 'grNName', { max: 60 });
        var slug = field(f, 'Kürzel (a–z, 0–9, Bindestrich)', 'grNSlug', { max: 32 });
        var descr = field(f, 'Beschreibung', 'grNDescr', { area: true, rows: 3, max: 1500 });
        var jm = field(f, 'Beitritt', 'grNJoin', { select: true, options: [['apply', 'mit Anfrage'], ['open', 'offen'], ['invite', 'nur mit Einladung']] });
        var vis = field(f, 'Sichtbarkeit', 'grNVis', { select: true, options: [['public', 'öffentlich gelistet'], ['unlisted', 'nicht gelistet']] });
        var tl = el('label', 'gr-check'); var tc = el('input'); tc.type = 'checkbox'; tc.id = 'grNTerms'; tl.appendChild(tc);
        tl.appendChild(el('span', '', 'Ich übernehme die Verantwortung für Inhalte und Mitglieder-Daten meines Raums.')); f.appendChild(tl);
        var row = el('div', 'gc-row');
        row.appendChild(btn('Community-Raum anlegen', function () {
            return api('room_server_create', { name: name.value, slug: slug.value, descr: descr.value, join_mode: jm.value, visibility: vis.value, terms: tc.checked ? '1' : '' })
                .then(function (r) { return load(false).then(function () { S.server = r.server; renderAll(); }); });
        }, 'btn-gold'));
        f.appendChild(row); f.addEventListener('submit', function (e) { e.preventDefault(); });
        dialog('Community-Raum anlegen', [el('p', 'muted', 'Ein Raum ist ein eigener Server mit Kanälen, Rollen und Team. Keine 18+-Inhalte.'), f]);
    }

    // ---------- Kanal ----------
    function openRoom(id) { S.room = id; S.items = []; renderNav(); main.textContent = ''; main.appendChild(el('p', 'muted', 'Lädt …')); return refreshRoom(); }
    function refreshRoom() {
        var id = S.room; if (!id) return Promise.resolve();
        return api('room_feed', { room: id }).then(function (r) {
            if (S.room !== id) return;
            S.items = r.items || []; S.access = r.access; S.head = r.room;
            var c = curChannel(); if (c && S.items.length) S.seen[String(id)] = S.items[0].id;
            if (c) { c.unread = 0; c.mention = false; }
            renderNav(); renderMain(); renderSide();
            stopTimer(); S.timer = setInterval(function () { if (!document.hidden && S.room === id) quiet(id); }, 20000);
        }).catch(function (e) { main.textContent = ''; main.appendChild(el('p', 'gc-err', '' + e.message)); stopTimer(); });
    }
    function quiet(id) {
        api('room_feed', { room: id }).then(function (r) { if (S.room !== id) return; S.items = r.items || []; S.access = r.access; renderMessages(); }).catch(function () { /* beim nächsten Mal wieder */ });
    }
    var msgBox = null;
    function renderMain() {
        main.textContent = ''; msgBox = null;
        var c = curChannel();
        if (!c || !S.room || !S.head) { main.appendChild(el('p', 'muted', 'Wähle links einen Kanal. Verschlüsselte Kanäle gibt es nur in der App.')); return; }
        var h = el('div', 'gr-head'); h.appendChild(el('h3', 'gr-h', S.head.name));
        if (S.head.topic) h.appendChild(el('p', 'muted', S.head.topic));
        if (S.head.slow) h.appendChild(el('p', 'muted', 'Langsam-Modus: ' + S.head.slow + ' s zwischen Nachrichten'));
        if (S.head.type === 'announce') h.appendChild(el('p', 'muted', 'Ankündigungs-Kanal'));
        main.appendChild(h);
        msgBox = el('ul', 'gc-posts gr-msgs'); msgBox.setAttribute('aria-live', 'polite');
        main.appendChild(msgBox);
        renderMessages();
        if (S.items.length >= 30) main.appendChild(btn('Ältere laden', function () {
            var last = S.items[S.items.length - 1];
            return api('room_feed', { room: S.room, before: last.id, quiet: '1' }).then(function (r) { S.items = S.items.concat(r.items || []); renderMessages(); });
        }, 'gr-small'));
        var a = S.access || {};
        if (a.write) {
            var f = el('form', 'gc-form gr-compose'); f.noValidate = true;
            var t = field(f, 'Nachricht (nur Text)', 'grMsg', { area: true, rows: 2, max: 2000 });
            var row = el('div', 'gc-row');
            row.appendChild(btn('Senden', function () {
                var v = t.value.trim(); if (!v) return;
                return api('room_send', { room: S.room, text: v }).then(function () { t.value = ''; return refreshRoom(); });
            }, 'btn-gold'));
            if (has(a.perms, 'manage_messages')) row.appendChild(btn('Warteschlange', function () { return showQueue(); }));
            f.appendChild(row); f.addEventListener('submit', function (e) { e.preventDefault(); });
            main.appendChild(f);
        } else {
            main.appendChild(el('p', 'muted gr-why', a.why || 'Du kannst hier nur lesen.'));
            if (has(a.perms, 'manage_messages')) main.appendChild(btn('Warteschlange', function () { return showQueue(); }));
        }
    }
    function renderMessages() {
        if (!msgBox) return;
        msgBox.textContent = '';
        var a = S.access || {}, perms = a.perms || [];
        if (!S.items.length) { msgBox.appendChild(el('li', 'muted', 'Noch keine Nachrichten.')); return; }
        S.items.slice().reverse().forEach(function (p) {
            var li = el('li', 'gc-post'), head = el('div', 'gc-post-h');
            head.appendChild(el('b', '', p.name || 'Mitglied')); head.appendChild(el('span', 'muted', ' · ' + when(p.created) + (p.edited ? ' · bearbeitet' : '') + (p.status === 'pending' ? ' · wartet auf Prüfung' : '')));
            li.appendChild(head);
            if (p.text) li.appendChild(el('p', 'gc-post-t', p.text));
            if (p.media && p.media.length) li.appendChild(el('p', 'muted', '' + p.media.length + ' Bild(er) – nur in der App'));
            var row = el('div', 'gc-row');
            if (p.own) row.appendChild(btn('Löschen', function () { if (!window.confirm(tr('Nachricht löschen?'))) return; return api('room_delete', { id: p.id }).then(refreshRoom); }, 'gr-small'));
            else {
                if (has(perms, 'manage_messages')) row.appendChild(btn('Löschen (Moderation)', function () { var n = window.prompt(tr('Grund (optional)'), ''); if (n === null) return; return api('room_delete', { id: p.id, note: n }).then(refreshRoom); }, 'gr-small'));
                if (has(perms, 'timeout')) row.appendChild(btn('Stumm', function () { return modPerson(p.author, 'timeout'); }, 'gr-small'));
                if (has(perms, 'kick') && S.server !== 0) row.appendChild(btn('Entfernen', function () { return modPerson(p.author, 'kick'); }, 'gr-small'));
                if (has(perms, 'ban')) row.appendChild(btn('Sperren', function () { return modPerson(p.author, 'ban'); }, 'gr-small'));
                row.appendChild(btn('Melden', function () { var n = window.prompt(tr('Warum meldest du die Nachricht?'), ''); if (!n) return; return api('report', { id: p.id, reason: n }); }, 'gr-small'));
            }
            if (has(perms, 'pin') && p.status === 'visible') row.appendChild(btn('Anheften', function () { return api('room_mod', { room: S.room, do: 'pin', id: p.id }).then(renderSide); }, 'gr-small'));
            if (row.childNodes.length) li.appendChild(row);
            msgBox.appendChild(li);
        });
    }
    function modPerson(vrc, what) {
        var note = window.prompt(tr(what === 'timeout' ? 'Auszeit – Minuten (1 bis 40320)' : 'Grund (optional)'), what === 'timeout' ? '10' : '');
        if (note === null) return Promise.resolve();
        var d = { room: S.room, do: what, vrc_id: vrc };
        if (what === 'timeout') d.minutes = parseInt(note, 10) || 10; else d.note = note;
        return api('room_mod', d).then(function () { return refreshRoom(); });
    }
    function showQueue() {
        return api('room_mod', { room: S.room, do: 'queue' }).then(function (r) {
            main.textContent = ''; stopTimer();
            main.appendChild(el('h3', 'gr-h', 'Warteschlange · ' + (S.head ? S.head.name : '')));
            var held = r.held || [], rep = r.reports || [], san = r.sanctions || [];
            main.appendChild(el('h4', '', 'Zurückgehaltene Nachrichten'));
            if (!held.length) main.appendChild(el('p', 'muted', 'Nichts zu prüfen.'));
            var ul = el('ul', 'gc-posts');
            held.forEach(function (p) {
                var li = el('li', 'gc-post'); li.appendChild(el('b', '', (p.name || 'Mitglied') + ' · ' + when(p.created) + ' · ' + p.status)); li.appendChild(el('p', 'gc-post-t', p.text));
                var row = el('div', 'gc-row');
                row.appendChild(btn('Freigeben', function () { return api('room_mod', { room: S.room, do: 'approve', id: p.id }).then(showQueue); }, 'btn-gold gr-small'));
                row.appendChild(btn('Ausblenden', function () { return api('room_mod', { room: S.room, do: 'hide', id: p.id }).then(showQueue); }, 'gr-small'));
                row.appendChild(btn('Löschen', function () { return api('room_mod', { room: S.room, do: 'delete', id: p.id }).then(showQueue); }, 'gr-small'));
                li.appendChild(row); ul.appendChild(li);
            });
            main.appendChild(ul);
            main.appendChild(el('h4', '', 'Meldungen'));
            if (!rep.length) main.appendChild(el('p', 'muted', 'Keine offenen Meldungen.'));
            var ur = el('ul', 'gc-posts');
            rep.forEach(function (x) { var li = el('li', 'gc-post'); li.appendChild(el('p', 'gc-post-t', (parseInt(x.prio, 10) ? 'Vorrang · ' : '') + (x.text || '') + ' – ' + tr('Grund') + ': ' + (x.reason || ''))); ur.appendChild(li); });
            main.appendChild(ur);
            main.appendChild(el('h4', '', 'Auszeiten und Sperren'));
            if (!san.length) main.appendChild(el('p', 'muted', 'Niemand.'));
            var us = el('ul', 'gc-people');
            san.forEach(function (x) {
                var li = el('li'); li.appendChild(el('span', '', (x.name || x.vrc_id) + (parseInt(x.banned, 10) ? ' · gesperrt' : ' · ' + tr('Auszeit bis') + ' ' + when(parseInt(x.mute_until, 10)))));
                li.appendChild(btn('Aufheben', function () { return api('room_mod', { room: S.room, do: 'unban', vrc_id: x.vrc_id }).then(showQueue); }, 'gr-small'));
                us.appendChild(li);
            });
            main.appendChild(us);
            main.appendChild(btn('← Zurück zum Kanal', function () { return refreshRoom(); }));
        });
    }

    // ---------- Seitenleiste: Mitglieder, angeheftet, Verwaltung ----------
    function details(title, onOpen) {
        var d = el('details', 'gr-det'), s = el('summary', '', title), body = el('div', 'gr-body'); d.appendChild(s); d.appendChild(body);
        var done = false;
        d.addEventListener('toggle', function () { if (d.open && !done) { done = true; body.textContent = 'Lädt …'; Promise.resolve().then(function () { return onOpen(body); }).catch(function (e) { body.textContent = ''; body.appendChild(el('p', 'gc-err', '' + e.message)); done = false; }); } });
        return d;
    }
    function renderSide() {
        side.textContent = '';
        var s = curServer(); if (!s) return;
        var perms = s.perms || [];
        if (S.room && S.head) {
            side.appendChild(details('Mitglieder', function (b) { return api('room_members', { room: S.room }).then(function (r) { fillMembers(b, r.groups || [], (S.access || {}).perms || []); }); }));
            side.appendChild(details('Angeheftet', function (b) {
                return api('room_pins', { room: S.room }).then(function (r) {
                    b.textContent = '';
                    if (!(r.items || []).length) b.appendChild(el('p', 'muted', 'Nichts angeheftet.'));
                    (r.items || []).forEach(function (p) {
                        var li = el('div', 'gc-post'); li.appendChild(el('b', '', (p.name || 'Mitglied') + ' · ' + when(p.created))); li.appendChild(el('p', 'gc-post-t', p.text));
                        if (has((S.access || {}).perms, 'pin')) li.appendChild(btn('Lösen', function () { return api('room_mod', { room: S.room, do: 'unpin', id: p.id }).then(renderSide); }, 'gr-small'));
                        b.appendChild(li);
                    });
                });
            }));
            if (has((S.access || {}).perms, 'manage_messages')) side.appendChild(slowForm());
        }
        if (has(perms, 'manage_channels') || has(perms, 'manage_roles') || has(perms, 'manage_server')) side.appendChild(details('Verwaltung', function (b) { return fillAdmin(b, s); }));
        if (has(perms, 'audit')) side.appendChild(details('Protokoll', function (b) {
            return api('room_audit', { server: s.id }).then(function (r) {
                b.textContent = '';
                if (!(r.items || []).length) b.appendChild(el('p', 'muted', 'Noch keine Einträge.'));
                var ul = el('ul', 'gr-log');
                (r.items || []).forEach(function (x) { ul.appendChild(el('li', '', when(x.at) + ' · ' + (x.actor_name || 'Mitglied') + ' · ' + x.action + (x.target_name ? ' → ' + x.target_name : '') + (x.detail ? ' (' + x.detail + ')' : ''))); });
                b.appendChild(ul);
            });
        }));
    }
    function slowForm() {
        var f = el('form', 'gc-form gc-inline gr-slow'); f.noValidate = true;
        var i = field(f, 'Langsam-Modus (Sekunden, 0 = aus)', 'grSlow', { type: 'number', value: S.head ? S.head.slow : 0 }); i.min = '0'; i.max = '21600';
        f.appendChild(btn('Setzen', function () { return api('room_mod', { room: S.room, do: 'slow', secs: i.value || 0 }).then(function () { return refreshRoom(); }); }, 'gr-small'));
        f.addEventListener('submit', function (e) { e.preventDefault(); });
        return f;
    }
    function fillMembers(b, groups, mp) {
        b.textContent = '';
        if (!groups.length) b.appendChild(el('p', 'muted', 'Keine Mitglieder sichtbar.'));
        groups.forEach(function (g) {
            b.appendChild(el('h5', 'gr-grp', g.name));
            var ul = el('ul', 'gc-people');
            g.members.forEach(function (m) {
                var li = el('li'); if (m.online) li.appendChild(gnDotEl('ok', 'online'));
                li.appendChild(el('span', '', (m.name || 'Mitglied') + (m.me ? ' ' + tr('(du)') : '')));
                if (!m.me) {
                    var row = el('span', 'gc-row');
                    if (has(mp, 'timeout')) row.appendChild(btn('@stumm', function () { return modPerson(m.vrc_id, 'timeout'); }, 'gr-small', 'Auszeit geben'));
                    if (has(mp, 'kick') && S.server !== 0) row.appendChild(btn('@abmelden', function () { return modPerson(m.vrc_id, 'kick'); }, 'gr-small', 'Aus dem Server entfernen'));
                    if (has(mp, 'ban')) row.appendChild(btn('@verboten', function () { return modPerson(m.vrc_id, 'ban'); }, 'gr-small', 'Sperren'));
                    li.appendChild(row);
                }
                ul.appendChild(li);
            });
            b.appendChild(ul);
        });
    }

    function fillAdmin(b, s) {
        return api('room_info', { server: s.id }).then(function (info) {
            b.textContent = '';
            var perms = info.perms || [];
            if (has(perms, 'manage_channels')) {
                b.appendChild(el('h5', 'gr-grp', 'Kategorie'));
                var fc = el('form', 'gc-form gc-inline'); fc.noValidate = true; var cn = field(fc, 'Neue Kategorie', 'grCatN', { max: 40 });
                fc.appendChild(btn('Anlegen', function () { return api('room_category_save', { server: s.id, name: cn.value }).then(function () { return load(true); }); }, 'gr-small')); fc.addEventListener('submit', function (e) { e.preventDefault(); });
                b.appendChild(fc);
                (s.categories || []).forEach(function (c) { var r = el('div', 'gc-row'); r.appendChild(el('span', '', c.name)); r.appendChild(btn('Löschen', function () { if (!window.confirm(tr('Kategorie „{name}“ löschen? Ihre Kanäle bleiben.', c.name))) return; return api('room_category_delete', { server: s.id, id: c.id }).then(function () { return load(true); }); }, 'gr-small')); b.appendChild(r); });
                b.appendChild(el('h5', 'gr-grp', 'Text-Kanal'));
                var fk = el('form', 'gc-form'); fk.noValidate = true;
                var kn = field(fk, 'Name', 'grChN', { max: 40 }), kt = field(fk, 'Thema', 'grChT', { max: 200 });
                var kc = field(fk, 'Kategorie', 'grChC', { select: true, options: [['0', '–']].concat((s.categories || []).map(function (c) { return [String(c.id), c.name]; })) });
                var ky = field(fk, 'Art', 'grChY', { select: true, options: [['text', 'Text'], ['announce', 'Ankündigungen']] });
                var ks = field(fk, 'Langsam-Modus (Sekunden)', 'grChS', { type: 'number', value: '0' });
                fk.appendChild(btn('Kanal anlegen', function () { return api('room_channel_save', { server: s.id, name: kn.value, topic: kt.value, category: kc.value, type: ky.value, slow: ks.value || 0 }).then(function () { return load(true); }); }, 'btn-gold gr-small'));
                fk.appendChild(el('p', 'muted', 'verschlüsselte Kanäle legst du in der App an.'));
                fk.addEventListener('submit', function (e) { e.preventDefault(); });
                b.appendChild(fk);
                var cur = curChannel();
                if (cur && !cur.enc && !cur.legacy) b.appendChild(btn(tr('Kanal „{name}“ schließen', cur.name), function () { if (!window.confirm(tr('Kanal schließen? Nachrichten bleiben gespeichert.'))) return; return api('room_channel_delete', { id: cur.id }).then(function () { S.room = null; return load(false); }); }, 'gr-small'));
            }
            if (has(perms, 'manage_roles')) fillRoles(b, s, info);
            if (s.id !== 0 && has(perms, 'manage_server')) {
                b.appendChild(el('h5', 'gr-grp', 'Einladung'));
                var fi = el('form', 'gc-form gc-inline'); fi.noValidate = true;
                var iu = field(fi, 'Nutzungen', 'grInvU', { type: 'number', value: '10' }), id = field(fi, 'Tage', 'grInvD', { type: 'number', value: '7' });
                var out = el('p', 'gr-code');
                fi.appendChild(btn('Code erstellen', function () { return api('room_invite', { server: s.id, uses: iu.value || 10, days: id.value || 7 }).then(function (r) { out.textContent = tr('Code:') + ' ' + r.code; }); }, 'gr-small'));
                fi.addEventListener('submit', function (e) { e.preventDefault(); });
                b.appendChild(fi); b.appendChild(out);
            }
        });
    }
    function fillRoles(b, s, info) {
        b.appendChild(el('h5', 'gr-grp', 'Rollen'));
        var labels = info.labels || S.labels;
        var roles = (info.roles || []).filter(function (r) { return !r.everyone; });
        roles.forEach(function (r) {
            var row = el('div', 'gc-row'); row.appendChild(el('span', '', r.name + ' (' + tr(r.perm_names.length + ' Rechte') + ')'));
            row.appendChild(btn('Löschen', function () { if (!window.confirm(tr('Rolle „{name}“ löschen?', r.name))) return; return api('room_role_delete', { server: s.id, id: r.id }).then(function () { return fillAdmin(b, s); }); }, 'gr-small'));
            b.appendChild(row);
        });
        var f = el('form', 'gc-form'); f.noValidate = true;
        var rn = field(f, 'Neue Rolle', 'grRoleN', { max: 32 }), rp = field(f, 'Position (1 bis 899)', 'grRoleP', { type: 'number', value: '1' });
        var set = el('fieldset', 'gr-perms'); set.appendChild(el('legend', '', 'Rechte'));
        var boxes = {};
        Object.keys(labels).forEach(function (k) {
            if (k === 'encrypted') return;
            var l = el('label', 'gr-check'), c = el('input'); c.type = 'checkbox'; boxes[k] = c; l.appendChild(c); l.appendChild(el('span', '', labels[k])); set.appendChild(l);
        });
        f.appendChild(set);
        f.appendChild(btn('Rolle speichern', function () {
            var p = Object.keys(boxes).filter(function (k) { return boxes[k].checked; });
            return api('room_role_save', { server: s.id, name: rn.value, position: rp.value || 1, perms: p }).then(function () { return fillAdmin(b, s); });
        }, 'btn-gold gr-small'));
        f.addEventListener('submit', function (e) { e.preventDefault(); });
        b.appendChild(f);
        if (roles.length) {
            b.appendChild(el('h5', 'gr-grp', 'Rolle vergeben'));
            var fa = el('form', 'gc-form'); fa.noValidate = true;
            var rs = field(fa, 'Rolle', 'grAsR', { select: true, options: roles.map(function (r) { return [String(r.id), r.name]; }) });
            var ms = field(fa, 'Mitglied', 'grAsM', { select: true, options: [['', '– laden …']] });
            var rowa = el('div', 'gc-row');
            rowa.appendChild(btn('Vergeben', function () { if (!ms.value) return; return api('room_role_assign', { server: s.id, role: rs.value, vrc_id: ms.value, on: '1' }); }, 'btn-gold gr-small'));
            rowa.appendChild(btn('Entziehen', function () { if (!ms.value) return; return api('room_role_assign', { server: s.id, role: rs.value, vrc_id: ms.value, on: '0' }); }, 'gr-small'));
            fa.appendChild(rowa); fa.addEventListener('submit', function (e) { e.preventDefault(); });
            b.appendChild(fa);
            var any = s.channels.filter(function (c) { return !c.enc; })[0];
            if (any) api('room_members', { room: any.id }).then(function (r) {
                ms.textContent = '';
                (r.groups || []).forEach(function (g) { g.members.forEach(function (m) { var o = el('option', '', m.name || 'Mitglied'); o.value = m.vrc_id; ms.appendChild(o); }); });
            }).catch(function () { /* Liste bleibt leer */ });
        }
        var cur = curChannel();
        if (cur && !cur.enc) {
            b.appendChild(el('h5', 'gr-grp', 'Kanal-Rechte · ' + cur.name));
            var fo = el('form', 'gc-form'); fo.noValidate = true;
            var ro = field(fo, 'Rolle', 'grOwR', { select: true, options: (info.roles || []).map(function (r) { return [String(r.id), r.name]; }) });
            var sel = {};
            var grid = el('fieldset', 'gr-perms'); grid.appendChild(el('legend', '', 'Ausnahme für diesen Kanal'));
            ['view', 'send', 'links', 'manage_messages', 'react'].forEach(function (k) {
                var l = el('label', 'gr-ow'); l.appendChild(el('span', '', labels[k] || k));
                var x = el('select'); [['', '– unverändert'], ['a', 'erlauben'], ['d', 'verbieten']].forEach(function (o) { var op = el('option', '', o[1]); op.value = o[0]; x.appendChild(op); });
                x.setAttribute('aria-label', labels[k] || k); sel[k] = x; l.appendChild(x); grid.appendChild(l);
            });
            fo.appendChild(grid);
            fo.appendChild(btn('Speichern', function () {
                var al = [], de = []; Object.keys(sel).forEach(function (k) { if (sel[k].value === 'a') al.push(k); if (sel[k].value === 'd') de.push(k); });
                return api('room_overwrite', { room: cur.id, type: 'role', target: ro.value, allow: al, deny: de });
            }, 'btn-gold gr-small'));
            fo.addEventListener('submit', function (e) { e.preventDefault(); });
            b.appendChild(fo);
        }
    }

    document.addEventListener('visibilitychange', function () { if (document.hidden) stopTimer(); else if (S.room) refreshRoom(); });
    load(false);
})();
