'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity – Bereiche mit der GhostID (community.php, POST act=…; Server: inc/modules/ghostid.php). Ohne VRChat, nie 18+.
// Nur DOM-Aufbau mit textContent (nie HTML aus Zeichenketten), keine Inline-Skripte; CSRF-Kopf setzt assets/js/csrf.js an fetch().
(function () {
    if (document.body.getAttribute('data-gc-app') !== '1') return;
    var live = document.getElementById('gcLive');
    var me = null;
    function say(t) { if (live) live.textContent = t || ''; }
    function send(act, data) {
        var fd = new FormData();
        fd.append('act', act);
        Object.keys(data || {}).forEach(function (k) { var v = data[k]; if (v instanceof Blob) fd.append(k, v, 'blob'); else fd.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v)); });
        return fetch('community.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } });
    }
    function api(act, data) {
        return send(act, data)
            .then(function (r) { return r.json().catch(function () { return { error: r.status === 403 ? 'Kein Zugriff – bitte neu anmelden.' : 'Serverfehler.' }; }); })
            .then(function (j) { if (j && j.error) throw new Error(j.error); if (j && j.msg) say(j.msg); return j || {}; });
    }
    // Binärantwort (gchooks.php „__bin“) als ArrayBuffer; Fehler kommen als JSON
    function bin(act, data) {
        return send(act, data).then(function (r) {
            if (r.ok && !/json/.test(r.headers.get('Content-Type') || '')) return r.arrayBuffer();
            return r.json().catch(function () { return {}; }).then(function (j) { throw new Error(j.error || 'Serverfehler.'); });
        });
    }
    function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; }
    function btn(text, fn, cls) {
        var b = el('button', 'btn ' + (cls || ''), text); b.type = 'button';
        b.addEventListener('click', function () { b.disabled = true; Promise.resolve().then(fn).catch(function (e) { say('' + e.message); }).then(function () { b.disabled = false; }); });
        return b;
    }
    function pane(id) { return document.querySelector('.gc-pane[data-pane="' + id + '"]'); }
    function fill(id, nodes) { var p = pane(id); if (!p) return; p.textContent = ''; nodes.forEach(function (n) { if (n) p.appendChild(n); }); p.setAttribute('aria-busy', 'false'); }
    function fail(id, e) { fill(id, [el('p', 'gc-err', '' + e.message)]); }
    function when(ts) { try { return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' }); } catch (e) { return ''; } }
    function empty(t) { return el('p', 'muted', t); }
    window.GcApp = { api: api, bin: bin, el: el, btn: btn, say: say, when: when, empty: empty };   // für die Ansichten der Pakete (inc/views/gc, gchooks.php)
    if (!document.querySelector('.gc-pane')) return;
    function who(id, name) {
        var a = el('button', 'gc-who', name || id); a.type = 'button';
        a.addEventListener('click', function () {
            // Jede Ansicht hat ihre eigene Seite: fremde Profile öffnen in der Ansicht „GhostProfile“ (community.php?v=profile&id=…)
            if (pane('profile')) showProfile(id); else window.location.href = 'community.php?v=profile&id=' + encodeURIComponent(id);
        });
        return a;
    }

    // ---------- Melden (Grund „Hass gegen queere oder Furry-Menschen“ steht bei der Moderation ganz oben) ----------
    var REASONS = [['hate_queer', 'Hass gegen queere oder Furry-Menschen'], ['minor', 'Verdacht auf Minderjährige'], ['spam', 'Spam oder Werbung'], ['other', 'Etwas anderes']];
    function reportBox(p) {
        var d = el('details', 'gc-report'), s = el('summary', '', 'Melden'); d.appendChild(s);
        var f = el('div', 'gc-row'), sel = el('select'); sel.setAttribute('aria-label', 'Grund der Meldung');
        REASONS.forEach(function (r) { var o = el('option', '', r[1]); o.value = r[0]; sel.appendChild(o); });
        f.appendChild(sel);
        f.appendChild(btn('Melden', function () {
            var c = sel.value, label = c === 'other' ? 'Sonstiges' : sel.options[sel.selectedIndex].textContent;
            return api('report', { id: p.id, reason: label, category: c === 'hate_queer' || c === 'minor' ? c : '' }).then(function () { d.open = false; });
        }));
        d.appendChild(f);
        return d;
    }

    // ---------- 🏳️‍🌈 freiwillige Angaben (Pronomen, Identität) ----------
    function visSelect(id, cur, vis) {
        var s = el('select'); s.id = id;
        Object.keys(vis).forEach(function (k) { var o = el('option', '', vis[k]); o.value = k; if (k === cur) o.selected = true; s.appendChild(o); });
        return s;
    }
    function loadQueer() {
        if (!pane('queer')) return Promise.resolve();
        return api('queer_get', {}).then(function (r) {
            var q = r.queer, f = el('form', 'gc-form'); f.noValidate = true;
            f.addEventListener('submit', function (e) { e.preventDefault(); });
            var chk = el('input'); chk.type = 'checkbox'; chk.id = 'gcq-consent'; chk.checked = !!q.consent;
            chk.disabled = !chk.checked && document.body.hasAttribute('data-gc-preview');   // „Ansicht als Rolle“: nur widerrufen
            var cl = el('label', '', ' ' + q.consent_text); cl.htmlFor = 'gcq-consent'; cl.insertBefore(chk, cl.firstChild);
            chk.addEventListener('change', function () {
                chk.disabled = true;
                api('queer_consent', { on: chk.checked ? '1' : '0' }).then(loadQueer).catch(function (e) { say('' + e.message); loadQueer(); });
            });
            f.appendChild(cl);
            if (q.consent) {
                var dl = el('datalist'); dl.id = 'gcq-hints'; (q.hints || []).forEach(function (h) { var o = el('option'); o.value = h; dl.appendChild(o); });
                var lp = el('label', '', 'Pronomen (freiwillig, frei wählbar)'); lp.htmlFor = 'gcq-pron';
                var ip = el('input'); ip.id = 'gcq-pron'; ip.maxLength = 40; ip.value = q.pronouns || ''; ip.setAttribute('list', 'gcq-hints');
                var vp = visSelect('gcq-vp', q.vis_pronouns, q.visibility);
                var lvp = el('label', '', 'Wer sieht die Pronomen?'); lvp.htmlFor = 'gcq-vp';
                var li = el('label', '', 'Identität / Orientierung (freiwillig, frei formuliert)'); li.htmlFor = 'gcq-id';
                var ii = el('input'); ii.id = 'gcq-id'; ii.maxLength = 60; ii.value = q.identity || '';
                var vi = visSelect('gcq-vi', q.vis_identity, q.visibility);
                var lvi = el('label', '', 'Wer sieht die Identität?'); lvi.htmlFor = 'gcq-vi';
                [dl, lp, ip, lvp, vp, li, ii, lvi, vi].forEach(function (n) { f.appendChild(n); });
                var row = el('div', 'gc-row');
                row.appendChild(btn('Speichern', function () { return api('queer_save', { queer: { pronouns: ip.value, identity: ii.value, vis_pronouns: vp.value, vis_identity: vi.value } }).then(loadQueer); }, 'btn-gold'));
                f.appendChild(row);
            } else f.appendChild(el('p', 'muted', 'Ohne Einwilligung wird nichts gespeichert. Du kannst die Seite ganz ohne diese Angaben nutzen.'));
            fill('queer', [f]);
        }).catch(function (e) { fail('queer', e); });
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
            row.appendChild(btn(p.saved ? 'Nicht mehr merken' : 'Merken', function () { return api('save', { id: p.id, on: p.saved ? '0' : '1' }).then(function () { loadAll(); }); }));
            row.appendChild(reportBox(p));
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
            row.appendChild(btn('Bearbeiten', function () { fill('profile', [profileForm(p)]); var b = document.getElementById('gcp-bio'); if (b) b.focus(); }, 'btn-gold'));
            nodes.push(row);
            fill('profile', nodes);
        }).catch(function (e) { fail('profile', e); });
    }
    function showProfile(id) {
        if (me && id === me.id) { loadProfile(); return focusCard('profile'); }
        return api('profile', { id: id }).then(function (r) {
            var p = r.profile, nodes = profileView(p), row = el('div', 'gc-row');
            row.appendChild(btn(p.i_follow ? 'Nicht mehr folgen' : 'Folgen', function () { return api('follow', { id: id, on: p.i_follow ? '0' : '1' }).then(function () { showProfile(id); loadAll(true); }); }, p.i_follow ? '' : 'btn-gold'));
            row.appendChild(btn('Blockieren', function () { return api('block', { id: id, on: '1' }).then(function () { loadProfile(); loadAll(true); }); }));
            row.appendChild(btn('← Mein Profil', function () { loadProfile(); }));
            nodes.push(row);
            fill('profile', nodes);
            focusCard('profile');
            api('queer_view', { id: id }).then(function (q) {   // nur Felder, die die Person für dich freigegeben hat
                var v = q.queer || {}, parts = [];
                if (v.pronouns) parts.push('Pronomen: ' + v.pronouns);
                if (v.identity) parts.push('Identität: ' + v.identity);
                if (parts.length) { var pn = pane('profile'); if (pn) pn.insertBefore(el('p', '', '' + parts.join(' · ')), pn.lastChild); }
            }).catch(function () { /* ohne Angaben */ });
        }).catch(function (e) { say('' + e.message); });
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
            form.appendChild(btn('Blockieren', function () { var v = i.value.trim(); if (!v) return; return api('block', { id: v, on: '1' }).then(function () { loadAll(true); }); }));
            form.addEventListener('submit', function (e) { e.preventDefault(); });
            fill('blocked', [
                personList((r.items || []).map(function (x) { return { uid: x.uid, name: x.name || x.uid }; }), 'uid', function (li, x) { li.appendChild(btn('Aufheben', function () { return api('block', { id: x.uid, on: '0' }).then(function () { loadAll(true); }); })); }, 'Du hast niemanden blockiert.'),
                form,
                el('p', 'muted', 'Blockieren gilt in beide Richtungen: ihr seht eure Profile und Beiträge nicht mehr und folgt euch nicht mehr.'),
            ]);
        }).catch(function (e) { fail('blocked', e); });
    }
    var ROLE = { owner: 'Leitung', mod: 'Moderation', member: 'Mitglied', pending: 'Bewerbung offen', banned: 'gesperrt' };
    function urlFlag(k) { try { return (new URLSearchParams(window.location.search)).get(k) === '1'; } catch (e) { return false; } }
    function filterBox(id, label, on, reload) {
        var l = el('label', 'gc-chk'), c = el('input'); c.type = 'checkbox'; c.checked = on; c.id = id;
        c.addEventListener('change', function () { reload(c.checked); });
        l.appendChild(c); l.appendChild(document.createTextNode(' ' + label)); return l;
    }
    var safeOnly = urlFlag('safe'), prideOnly = urlFlag('pride');
    function loadClubs() {
        if (!pane('clubs')) return Promise.resolve();
        var flt = filterBox('gcf-safe', 'Nur Safe-Space-Clubs', safeOnly, function (v) { safeOnly = v; loadClubs(); });
        return api('club_list', { data: safeOnly ? { safe: 1 } : {} }).then(function (r) {
            var items = r.items || [];
            if (!items.length) return fill('clubs', [flt, empty(safeOnly ? 'Noch keine Safe-Space-Clubs.' : 'Noch keine öffentlichen Clubs.')]);
            var ul = el('ul', 'gc-clubs');
            items.forEach(function (c) {
                var li = el('li'), h = el('p', 'gc-name'); h.appendChild(el('b', '', c.name)); if (c.safe_space) { var sb = el('span', 'gc-badge', ' Safe Space'); sb.title = r.safe_note || ''; h.appendChild(sb); }
                h.appendChild(el('span', 'muted', ' · ' + c.members + ' Mitglieder' + (c.upcoming ? ' · ' + c.upcoming + ' Termine' : '') + (c.my_role ? ' · ' + (ROLE[c.my_role] || c.my_role) : '')));
                li.appendChild(h);
                if (c.descr) li.appendChild(el('p', 'muted', c.descr.slice(0, 240)));
                var row = el('div', 'gc-row');
                if (!c.my_role) row.appendChild(btn(c.join_mode === 'open' ? 'Beitreten' : (c.join_mode === 'apply' ? 'Bewerben' : 'Nur mit Einladung'), function () { return api('club_join', { data: { club: c.slug } }).then(function () { loadClubs(); loadCalendar(); }); }, 'btn-gold'));
                else if (c.my_role !== 'owner' && c.my_role !== 'banned') row.appendChild(btn('Verlassen', function () { return api('club_leave', { data: { club: c.slug } }).then(function () { loadClubs(); loadCalendar(); }); }));
                li.appendChild(row);
                if (c.voice_line) li.appendChild(voiceLine(c.voice_line, c.name));
                if (['owner', 'mod', 'member'].indexOf(c.my_role) >= 0) li.appendChild(voiceBox(c));
                ul.appendChild(li);
            });
            fill('clubs', [flt, ul]);
        }).catch(function (e) { fail('clubs', e); });
    }
    // 🎙 GhostVoice je Club: Stand für Mitglieder, Schalter und Unterräume für die Leitung. Rechte prüft der Server.
    function voiceBox(c) {
        var d = el('details', 'gc-voice'), body = el('div', 'gc-voice-b'); d.appendChild(el('summary', '', 'Sprachraum')); d.appendChild(body);
        var call = function (a, data) { return api('club_' + a, { data: Object.assign({ club: c.slug }, data) }).then(function (r) { draw(r.voice); }); };
        function room(v, r) {
            var f = el('div', 'gc-voice-room');
            var ln = el('label', '', r ? 'Raumname' : 'Neuer Raum'), n = el('input'); n.type = 'text'; n.maxLength = v.name_max; n.value = r ? r.name : ''; ln.appendChild(n);
            var ls = el('label', '', 'Sprechen dürfen'), s = el('select'); Object.keys(v.speak).forEach(function (k) { var o = el('option', '', v.speak[k]); o.value = k; o.selected = !!r && r.speak === k; s.appendChild(o); }); ls.appendChild(s);
            f.appendChild(ln); f.appendChild(ls);
            f.appendChild(btn(r ? 'Speichern' : 'Anlegen', function () { return call('voice_room', { id: r ? r.id : 0, name: n.value, speak: s.value }); }));
            if (r) f.appendChild(btn('Entfernen', function () { if (window.confirm('Raum entfernen?')) return call('voice_room_del', { id: r.id }); }));
            return f;
        }
        function draw(v) {
            body.textContent = '';
            body.appendChild(el('p', '', v.enabled ? 'eingeschaltet' : 'ausgeschaltet'));
            if (!v.available) body.appendChild(empty('Die Sprachräume sind auf dieser Webseite gerade nicht verfügbar.'));
            if (v.hidden_name) body.appendChild(empty('Im Sprachprogramm steht nur eine Nummer statt des Club-Namens, weil dort alle Verbundenen die Kanalliste sehen.'));
            var row = el('div', 'gc-row'), a = el('a', 'btn', 'Zu den Sprachräumen'); a.href = 'community.php?v=voice'; row.appendChild(a);
            if (v.can_manage) row.appendChild(btn(v.enabled ? 'Ausschalten' : 'Einschalten', function () { return call('voice_set', { on: v.enabled ? '0' : '1' }); }));
            body.appendChild(row);
            if (v.can_manage) {
                v.rooms.forEach(function (r) { body.appendChild(room(v, r)); });
                if (v.rooms.length < v.max) body.appendChild(room(v, null)); else body.appendChild(empty('Höchstens 3 Unterräume.'));
            } else if (v.rooms.length) {
                var ul = el('ul', 'gc-list'); v.rooms.forEach(function (r) { ul.appendChild(el('li', '', r.name)); }); body.appendChild(ul);
            }
        }
        d.addEventListener('toggle', function () { if (d.open && !body.firstChild) call('voice_info', {}).catch(function (e) { say('' + e.message); }); });
        return d;
    }
    // 🎙 „n im Sprachraum – beitreten“: l kommt vom Server (gcvoice.php gv_room_lines); der Link wählt den Kanal nur vor, er verbindet nicht
    function voiceLine(l, name) {
        var p = el('p', 'gc-row gc-vline'), t = el('span', 'muted');
        t.appendChild(gnUiEl('mikrofon')); t.appendChild(el('span', '', l.n === null ? 'Sprachraum' : l.n + ' im Sprachraum'));
        p.appendChild(t);
        var a = el('a', 'btn', l.join ? 'Beitreten' : 'Zu den Sprachräumen'); a.href = l.url;
        var id = 'gcv' + (voiceLines += 1); t.id = id; a.setAttribute('aria-describedby', id);
        if (name) a.title = name;
        p.appendChild(a); return p;
    }
    var voiceLines = 0;
    var RSVP = { going: 'dabei', maybe: 'vielleicht', wait: 'Warteliste' };
    var calFilter = ''; // '' = alle, 'furry' = Furry-Clubs, 'con' = nur Cons (Tag „Con“)
    function calFilters() {
        var row = el('div', 'gc-row'); row.setAttribute('role', 'group'); row.setAttribute('aria-label', 'Kalender filtern');
        [['', 'Alle'], ['furry', 'Furry'], ['con', 'Cons']].forEach(function (o) {
            var b = btn(o[1], function () { calFilter = o[0]; return loadCalendar(); }, calFilter === o[0] ? 'btn-gold' : ''); b.setAttribute('aria-pressed', calFilter === o[0] ? 'true' : 'false'); row.appendChild(b);
        });
        return row;
    }
    function loadCalendar() {
        if (!pane('calendar')) return Promise.resolve();
        var flt = el('div', 'gc-row'); flt.appendChild(calFilters()); flt.appendChild(filterBox('gcf-pride', 'Nur Pride-Termine', prideOnly, function (v) { prideOnly = v; loadCalendar(); }));
        var q = { days: 60 }; if (calFilter === 'furry') q.topic = 'furry'; else if (calFilter === 'con') { q.con = '1'; q.days = 180; }
        if (prideOnly) q.pride = 1;
        return api('club_calendar', { data: q }).then(function (r) {
            var items = r.items || [];
            if (!items.length) return fill('calendar', [flt, empty(prideOnly ? 'Keine Pride-Termine im gewählten Zeitraum.' : (calFilter === 'con' ? 'Keine Cons in den nächsten 180 Tagen.' : 'Keine Termine in den nächsten 60 Tagen.'))]);
            var ul = el('ul', 'gc-events');
            items.forEach(function (ev) {
                var li = el('li'), h = el('p', 'gc-name'); h.appendChild(el('b', '', ev.title)); if (ev.pride) h.appendChild(el('span', 'gc-badge', ' Pride'));
                h.appendChild(el('span', 'muted', ' · ' + when(ev.starts) + (ev.club ? ' · ' + ev.club.name : '') + ' · ' + ev.going + ' dabei' + (ev.mine ? ' · du: ' + (RSVP[ev.mine] || ev.mine) : '')));
                li.appendChild(h);
                if (ev.place) li.appendChild(el('p', 'muted', '' + ev.place));
                var row = el('div', 'gc-row');
                [['going', 'Zusagen'], ['maybe', 'Vielleicht'], ['no', 'Absagen']].forEach(function (o) {
                    if (ev.mine === o[0] || (o[0] === 'no' && !ev.mine)) return;
                    row.appendChild(btn(o[1], function () { return api('club_rsvp', { data: { id: ev.id, status: o[0] } }).then(loadCalendar); }, o[0] === 'going' ? 'btn-gold' : ''));
                });
                li.appendChild(row);
                if (ev.voice && ev.voice_until > Date.now() / 1000) {
                    var vl = el('p', 'muted'); vl.appendChild(gnUiEl('mikrofon')); vl.appendChild(el('span', '', 'Sprachraum zum Event')); vl.appendChild(el('span', '', ' · '));
                    vl.appendChild(el('span', '', ev.voice_open ? 'jetzt offen' : 'offen ab')); if (!ev.voice_open) vl.appendChild(el('span', '', ' ' + when(ev.voice_from)));
                    li.appendChild(vl);
                    if (ev.voice_line) li.appendChild(voiceLine(ev.voice_line, ev.title));
                }
                if (ev.voice_manage) row.appendChild(btn(ev.voice ? 'Sprachraum entfernen' : 'Sprachraum dazu', function () { return api('club_event_voice', { data: { id: ev.id, on: ev.voice ? '0' : '1' } }).then(loadCalendar); }));
                ul.appendChild(li);
            });
            fill('calendar', [flt, ul]);
        }).catch(function (e) { fail('calendar', e); });
    }

    function loadAll(lists) {
        var jobs = [loadFollowing(), loadSaved(), loadFriends(), loadBlocked(), loadQueer()];
        if (!lists) jobs.push(loadProfile(), loadClubs(), loadCalendar());
        return Promise.all(jobs);
    }
    // Jede Ansicht lädt nur ihren eigenen Bereich (die anderen Bereiche sind auf dieser Seite nicht vorhanden).
    api('me', {}).then(function (r) { me = r.account || null; var pid = pane('profile') ? paramId() : ''; if (!pid) return loadAll(false); return showProfile(pid).then(function () { var pn = pane('profile'); if (pn && pn.getAttribute('aria-busy') === 'true') return loadProfile(); }); }).catch(function (e) {
        ['profile', 'following', 'saved', 'friends', 'blocked', 'clubs', 'calendar', 'queer'].forEach(function (id) { fail(id, e); });
    });
})();
