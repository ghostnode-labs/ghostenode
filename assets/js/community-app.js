'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity – Bereiche mit der GhostID (community.php, POST act=…; Server: inc/modules/ghostid.php). Ohne VRChat, nie 18+.
// Nur DOM-Aufbau mit textContent (nie HTML aus Zeichenketten), keine Inline-Skripte; CSRF-Kopf setzt assets/js/csrf.js an fetch().
(function () {
    if (document.body.getAttribute('data-gc-app') !== '1') return;
    var live = document.getElementById('gcLive');
    var me = null;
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
    function btn(text, fn, cls) {
        var b = el('button', 'btn ' + (cls || ''), text); b.type = 'button';
        b.addEventListener('click', function () { b.disabled = true; Promise.resolve().then(fn).catch(function (e) { say('⚠ ' + e.message); }).then(function () { b.disabled = false; }); });
        return b;
    }
    function pane(id) { return document.querySelector('.gc-pane[data-pane="' + id + '"]'); }
    function fill(id, nodes) { var p = pane(id); if (!p) return; p.textContent = ''; nodes.forEach(function (n) { if (n) p.appendChild(n); }); p.setAttribute('aria-busy', 'false'); }
    function fail(id, e) { fill(id, [el('p', 'gc-err', '⚠ ' + e.message)]); }
    function when(ts) { try { return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' }); } catch (e) { return ''; } }
    function empty(t) { return el('p', 'muted', t); }
    function who(id, name) {
        var a = el('button', 'gc-who', name || id); a.type = 'button';
        a.addEventListener('click', function () {
            // Jede Ansicht hat ihre eigene Seite: fremde Profile öffnen in der Ansicht „GhostProfile“ (community.php?v=profile&id=…)
            if (pane('profile')) showProfile(id); else window.location.href = 'community.php?v=profile&id=' + encodeURIComponent(id);
        });
        return a;
    }

    // ---------- Beiträge ----------
    function postList(items, opt) {
        var ul = el('ul', 'gc-posts');
        if (!items.length) return empty(opt.empty);
        items.forEach(function (p) {
            var li = el('li', 'gc-post');
            var head = el('div', 'gc-post-h'); head.appendChild(who(p.author, p.name)); head.appendChild(el('span', 'muted', ' · ' + when(p.created)));
            li.appendChild(head);
            if (p.text) li.appendChild(el('p', 'gc-post-t', p.text));
            (p.media || []).forEach(function (m) { var img = el('img', 'gc-img'); img.alt = 'Bild im Beitrag'; img.loading = 'lazy'; img.src = 'community.php?cmedia=' + encodeURIComponent(m); li.appendChild(img); });
            var row = el('div', 'gc-row');
            row.appendChild(btn(p.saved ? '🔖 Nicht mehr merken' : '🔖 Merken', function () { return api('save', { id: p.id, on: p.saved ? '0' : '1' }).then(function () { loadAll(); }); }));
            li.appendChild(row);
            ul.appendChild(li);
        });
        return ul;
    }

    // ---------- GhostProfile ----------
    var FIELDS = [['pronouns', 'Pronomen', 40], ['languages', 'Sprachen', 100], ['interests', 'Interessen', 300]];
    function profileView(p) {
        var out = [];
        var h = el('p', 'gc-name'); h.appendChild(el('b', '', p.name || p.vrc_id));
        if (p.pronouns) h.appendChild(el('span', 'muted', ' (' + p.pronouns + ')'));
        out.push(h);
        out.push(el('p', 'muted', (p.followers || 0) + ' folgen · folgt ' + (p.following || 0) + ' · ' + (p.posts || 0) + ' Beiträge'));
        if (p.bio) out.push(el('p', 'gc-bio', p.bio));
        FIELDS.slice(1).forEach(function (f) { if (p[f[0]]) out.push(el('p', '', f[1] + ': ' + p[f[0]])); });
        if (p.links && p.links.length) {
            var ul = el('ul', 'gc-plinks');
            p.links.forEach(function (u) { if (!/^https:\/\//i.test(String(u))) return; var li = el('li'), a = el('a', '', u); a.href = u; a.rel = 'noopener noreferrer nofollow'; a.target = '_blank'; li.appendChild(a); ul.appendChild(li); });
            out.push(ul);
        }
        return out;
    }
    function profileForm(p) {
        var f = el('form', 'gc-form'); f.noValidate = true;
        var inputs = {};
        function add(key, label, max, area) {
            var id = 'gcp-' + key, l = el('label', '', label); l.htmlFor = id;
            var i = el(area ? 'textarea' : 'input'); i.id = id; i.maxLength = max; i.value = key === 'links' ? (p.links || []).join('\n') : (p[key] || '');
            if (area) i.rows = key === 'links' ? 3 : 4;
            f.appendChild(l); f.appendChild(i); inputs[key] = i;
        }
        add('bio', 'Über mich', 1000, true);
        FIELDS.forEach(function (x) { add(x[0], x[1], x[2], false); });
        add('links', 'Links (eine https-Adresse pro Zeile, höchstens 6)', 1300, true);
        var row = el('div', 'gc-row');
        row.appendChild(btn('Speichern', function () {
            var prof = {}; ['bio', 'pronouns', 'languages', 'interests'].forEach(function (k) { prof[k] = inputs[k].value; });
            prof.links = inputs.links.value.split(/\n+/).map(function (s) { return s.trim(); }).filter(Boolean).slice(0, 6);
            return api('profile_save', { profile: prof }).then(function () { loadProfile(); });
        }, 'btn-gold'));
        row.appendChild(btn('Abbrechen', function () { loadProfile(); }));
        f.appendChild(row);
        f.addEventListener('submit', function (e) { e.preventDefault(); });
        return f;
    }
    function loadProfile() {
        if (!pane('profile')) return Promise.resolve();
        return api('profile', {}).then(function (r) {
            var p = r.profile, nodes = profileView(p);
            var note = el('p', 'muted', me && me.linked ? 'Verbunden mit der App VRC Nexus – dieselben Daten wie dort.' : 'Deine Kennung: ' + p.vrc_id + ' (GhostID).');
            nodes.push(note);
            var row = el('div', 'gc-row');
            row.appendChild(btn('✎ Bearbeiten', function () { fill('profile', [profileForm(p)]); var b = document.getElementById('gcp-bio'); if (b) b.focus(); }, 'btn-gold'));
            nodes.push(row);
            fill('profile', nodes);
        }).catch(function (e) { fail('profile', e); });
    }
    function showProfile(id) {
        if (me && id === me.id) { loadProfile(); return focusCard('profile'); }
        return api('profile', { id: id }).then(function (r) {
            var p = r.profile, nodes = profileView(p), row = el('div', 'gc-row');
            row.appendChild(btn(p.i_follow ? 'Nicht mehr folgen' : '⭐ Folgen', function () { return api('follow', { id: id, on: p.i_follow ? '0' : '1' }).then(function () { showProfile(id); loadAll(true); }); }, p.i_follow ? '' : 'btn-gold'));
            row.appendChild(btn('🚫 Blockieren', function () { return api('block', { id: id, on: '1' }).then(function () { loadProfile(); loadAll(true); }); }));
            row.appendChild(btn('← Mein Profil', function () { loadProfile(); }));
            nodes.push(row);
            fill('profile', nodes);
            focusCard('profile');
        }).catch(function (e) { say('⚠ ' + e.message); });
    }
    function focusCard(id) { var c = document.getElementById('a-' + id); if (c) { c.scrollIntoView({ block: 'start' }); c.focus({ preventScroll: true }); } }
    function paramId() { try { return (new URLSearchParams(window.location.search)).get('id') || ''; } catch (e) { return ''; } }

    // ---------- Listen ----------
    function personList(items, idKey, extra, emptyText) {
        if (!items.length) return empty(emptyText);
        var ul = el('ul', 'gc-people');
        items.forEach(function (x) { var li = el('li'); li.appendChild(who(x[idKey], x.name)); if (extra) extra(li, x); ul.appendChild(li); });
        return ul;
    }
    function loadFollowing() {
        if (!pane('following')) return Promise.resolve();
        return Promise.all([api('follows', {}), api('feed', { mode: 'following' })]).then(function (r) {
            fill('following', [
                personList(r[0].items || [], 'vrc_id', function (li, x) { li.appendChild(btn('Nicht mehr folgen', function () { return api('follow', { id: x.vrc_id, on: '0' }).then(function () { loadAll(true); }); })); }, 'Du folgst noch niemandem.'),
                el('h4', '', 'Neueste Beiträge'),
                postList(r[1].items || [], { empty: 'Noch keine Beiträge von Leuten, denen du folgst.' }),
            ]);
        }).catch(function (e) { fail('following', e); });
    }
    function loadSaved() {
        if (!pane('saved')) return Promise.resolve();
        return api('feed', { mode: 'saved' }).then(function (r) { fill('saved', [postList(r.items || [], { empty: 'Noch nichts gemerkt.' })]); }).catch(function (e) { fail('saved', e); });
    }
    function loadFriends() {
        if (!pane('friends')) return Promise.resolve();
        return api('friends', {}).then(function (r) { fill('friends', [personList(r.items || [], 'id', null, 'Noch keine Freunde – folgt euch gegenseitig.')]); }).catch(function (e) { fail('friends', e); });
    }
    function loadBlocked() {
        if (!pane('blocked')) return Promise.resolve();
        return api('blocks', {}).then(function (r) {
            var form = el('form', 'gc-form gc-inline'); form.noValidate = true;
            var l = el('label', '', 'Kennung blockieren (z. B. aus einem Profil)'), i = el('input'); i.id = 'gcBlockId'; i.maxLength = 60; i.autocomplete = 'off'; l.htmlFor = i.id;
            form.appendChild(l); form.appendChild(i);
            form.appendChild(btn('🚫 Blockieren', function () { var v = i.value.trim(); if (!v) return; return api('block', { id: v, on: '1' }).then(function () { loadAll(true); }); }));
            form.addEventListener('submit', function (e) { e.preventDefault(); });
            fill('blocked', [
                personList((r.items || []).map(function (x) { return { uid: x.uid, name: x.name || x.uid }; }), 'uid', function (li, x) { li.appendChild(btn('Aufheben', function () { return api('block', { id: x.uid, on: '0' }).then(function () { loadAll(true); }); })); }, 'Du hast niemanden blockiert.'),
                form,
                el('p', 'muted', 'Blockieren gilt in beide Richtungen: ihr seht eure Profile und Beiträge nicht mehr und folgt euch nicht mehr.'),
            ]);
        }).catch(function (e) { fail('blocked', e); });
    }
    var ROLE = { owner: 'Leitung', mod: 'Moderation', member: 'Mitglied', pending: 'Bewerbung offen', banned: 'gesperrt' };
    function loadClubs() {
        if (!pane('clubs')) return Promise.resolve();
        return api('club_list', { data: {} }).then(function (r) {
            var items = r.items || [];
            if (!items.length) return fill('clubs', [empty('Noch keine öffentlichen Clubs.')]);
            var ul = el('ul', 'gc-clubs');
            items.forEach(function (c) {
                var li = el('li'), h = el('p', 'gc-name'); h.appendChild(el('b', '', c.name));
                h.appendChild(el('span', 'muted', ' · ' + c.members + ' Mitglieder' + (c.upcoming ? ' · ' + c.upcoming + ' Termine' : '') + (c.my_role ? ' · ' + (ROLE[c.my_role] || c.my_role) : '')));
                li.appendChild(h);
                if (c.descr) li.appendChild(el('p', 'muted', c.descr.slice(0, 240)));
                var row = el('div', 'gc-row');
                if (!c.my_role) row.appendChild(btn(c.join_mode === 'open' ? 'Beitreten' : (c.join_mode === 'apply' ? 'Bewerben' : 'Nur mit Einladung'), function () { return api('club_join', { data: { club: c.slug } }).then(function () { loadClubs(); loadCalendar(); }); }, 'btn-gold'));
                else if (c.my_role !== 'owner' && c.my_role !== 'banned') row.appendChild(btn('Verlassen', function () { return api('club_leave', { data: { club: c.slug } }).then(function () { loadClubs(); loadCalendar(); }); }));
                li.appendChild(row);
                ul.appendChild(li);
            });
            fill('clubs', [ul]);
        }).catch(function (e) { fail('clubs', e); });
    }
    var RSVP = { going: '✅ dabei', maybe: '🤔 vielleicht', wait: '⏳ Warteliste' };
    var calFilter = ''; // '' = alle, 'furry' = Furry-Clubs, 'con' = nur Cons (Tag „Con“)
    function calFilters() {
        var row = el('div', 'gc-row'); row.setAttribute('role', 'group'); row.setAttribute('aria-label', 'Kalender filtern');
        [['', 'Alle'], ['furry', '🐾 Furry'], ['con', '🎪 Cons']].forEach(function (o) {
            var b = btn(o[1], function () { calFilter = o[0]; return loadCalendar(); }, calFilter === o[0] ? 'btn-gold' : ''); b.setAttribute('aria-pressed', calFilter === o[0] ? 'true' : 'false'); row.appendChild(b);
        });
        return row;
    }
    function loadCalendar() {
        if (!pane('calendar')) return Promise.resolve();
        var q = { days: 60 }; if (calFilter === 'furry') q.topic = 'furry'; else if (calFilter === 'con') { q.con = '1'; q.days = 180; }
        return api('club_calendar', { data: q }).then(function (r) {
            var items = r.items || [];
            if (!items.length) return fill('calendar', [calFilters(), empty(calFilter === 'con' ? 'Keine Cons in den nächsten 180 Tagen.' : 'Keine Termine in den nächsten 60 Tagen.')]);
            var ul = el('ul', 'gc-events');
            items.forEach(function (ev) {
                var li = el('li'), h = el('p', 'gc-name'); h.appendChild(el('b', '', (ev.con ? '🎪 ' : '') + ev.title));
                h.appendChild(el('span', 'muted', ' · ' + when(ev.starts) + (ev.club ? ' · ' + ev.club.name : '') + ' · ' + ev.going + ' dabei' + (ev.mine ? ' · du: ' + (RSVP[ev.mine] || ev.mine) : '')));
                li.appendChild(h);
                if (ev.place) li.appendChild(el('p', 'muted', '📍 ' + ev.place));
                var row = el('div', 'gc-row');
                [['going', 'Zusagen'], ['maybe', 'Vielleicht'], ['no', 'Absagen']].forEach(function (o) {
                    if (ev.mine === o[0] || (o[0] === 'no' && !ev.mine)) return;
                    row.appendChild(btn(o[1], function () { return api('club_rsvp', { data: { id: ev.id, status: o[0] } }).then(loadCalendar); }, o[0] === 'going' ? 'btn-gold' : ''));
                });
                li.appendChild(row);
                ul.appendChild(li);
            });
            fill('calendar', [calFilters(), ul]);
        }).catch(function (e) { fail('calendar', e); });
    }

    function loadAll(lists) {
        var jobs = [loadFollowing(), loadSaved(), loadFriends(), loadBlocked()];
        if (!lists) jobs.push(loadProfile(), loadClubs(), loadCalendar());
        return Promise.all(jobs);
    }
    // Jede Ansicht lädt nur ihren eigenen Bereich (die anderen Bereiche sind auf dieser Seite nicht vorhanden).
    api('me', {}).then(function (r) { me = r.account || null; var pid = pane('profile') ? paramId() : ''; if (!pid) return loadAll(false); return showProfile(pid).then(function () { var pn = pane('profile'); if (pn && pn.getAttribute('aria-busy') === 'true') return loadProfile(); }); }).catch(function (e) {
        ['profile', 'following', 'saved', 'friends', 'blocked', 'clubs', 'calendar'].forEach(function (id) { fail(id, e); });
    });
})();
