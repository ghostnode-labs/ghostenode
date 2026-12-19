// SPDX-License-Identifier: AGPL-3.0-only
/*
 * 🧩 GhostExtensions (ghostext.php) – Oberfläche im Element-Fenster und Widget-Seite. Eigene Umsetzung.
 * Gelesen (nichts übernommen): Element Web apps/web/src/ScalarMessaging.ts (postMessage-Befehle get_widgets, can_send_event, set_widget;
 * Element antwortet mit derselben Nachricht + „response“, nur an die Herkunft des Manager-Iframes, nur für den geöffneten Raum).
 * Sicherheit: Nachrichten nur an/von https://chat.<domain> (data-gx-chat) und nur vom Elternfenster; das Manager-Token steht nur im Speicher
 * (aus der Adresszeile sofort entfernt); Widgets setzt Element mit dem Zugang der Person – Synapse prüft die Raum-Rechte.
 */
(function () {
    'use strict';
    var $ = function (id) { return document.getElementById(id); };

    function b64uDec(s) {
        try {
            s = String(s).replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '=';
            var bin = atob(s), arr = new Uint8Array(bin.length);
            for (var i = 0; i < bin.length; i++) arr[i] = bin.charCodeAt(i);
            return new TextDecoder('utf-8', { fatal: true }).decode(arr);
        } catch (e) { return ''; }
    }

    // ---------- Widget-Seite ----------
    function widgetPage(main) {
        var kind = main.getAttribute('data-gx-widget'), host = main.getAttribute('data-gx-host');
        if (!kind) return;
        var h = new URLSearchParams(location.hash.replace(/^#/, '')), u = b64uDec(h.get('u') || ''), n = b64uDec(h.get('n') || ''), msg = $('gx-msg');
        var url = null;
        try { url = new URL(u); } catch (e) { url = null; }
        if (!url || url.protocol !== 'https:' || url.hostname !== host || url.username || url.password || url.port) { msg.textContent = 'Dieses Widget zeigt nur Seiten von ' + host + '.'; return; }
        if (n) $('gx-title').textContent = (kind === 'pad' ? '📝 ' : '☁️ ') + n.slice(0, 60);
        var open = $('gx-open'); open.href = url.href; open.hidden = false;
        if (kind === 'pad') {
            var f = document.createElement('iframe');
            f.src = url.href; f.title = n || 'GhostPad-Dokument'; f.className = 'gx-if';
            f.setAttribute('allow', 'clipboard-write');
            f.setAttribute('referrerpolicy', 'no-referrer');
            $('gx-frame').appendChild(f);
            msg.textContent = 'Lädt das Dokument nicht? „In neuem Tab öffnen“.';
        } else {
            msg.textContent = 'Ordner bzw. Datei in GhostCloud – öffnet sich in einem neuen Tab (GhostCloud lässt sich nicht einbetten).';
        }
    }

    // ---------- Oberfläche im Element-Fenster ----------
    function ui(main) {
        var chat = main.getAttribute('data-gx-chat') || '', status = $('gx-status');
        var q = new URLSearchParams(location.search), tok = q.get('scalar_token') || '', room = q.get('room_id') || '', roomName = q.get('room_name') || '';
        try { history.replaceState(null, '', location.pathname); } catch (e) { /* egal */ }   // Token nicht in der Adresszeile lassen
        var say = function (t, bad) { status.textContent = t; status.classList.toggle('gx-bad', !!bad); };
        if ($('gx-cards').hidden) return;   // pausiert (Not-Aus/Wartung/aus) – Text kommt vom Server
        if (!tok || !room || !chat || window.parent === window) { say('Bitte in GhostChat öffnen: Raum → Raum-Info → Erweiterungen.', true); $('gx-cards').hidden = true; return; }
        if (roomName) $('gx-room').textContent = 'Raum „' + roomName.slice(0, 80) + '“ – eigener Dienst von GhostNode, keine Daten an Dritte.';

        var seq = 0, wait = {};
        window.addEventListener('message', function (ev) {
            if (ev.origin !== chat || ev.source !== window.parent || !ev.data || typeof ev.data !== 'object') return;
            var id = ev.data._gx; if (!id || !wait[id]) return;
            var w = wait[id]; delete wait[id]; clearTimeout(w.t); w.ok(ev.data.response);
        });
        function el(action, extra) {
            return new Promise(function (ok, no) {
                var id = 'gx' + (++seq), m = { action: action, room_id: room, _gx: id };
                for (var k in extra) if (Object.prototype.hasOwnProperty.call(extra, k)) m[k] = extra[k];
                wait[id] = { ok: ok, t: setTimeout(function () { delete wait[id]; no(new Error('GhostChat antwortet nicht.')); }, 15000) };
                window.parent.postMessage(m, chat);
            });
        }
        function elErr(r) { return r && typeof r === 'object' && r.error ? String(r.error.message || 'Fehler') : ''; }
        function api(path, method, body) {
            var url = 'ghostext.php?api=' + encodeURIComponent(path) + (method === 'GET' ? '&room_id=' + encodeURIComponent(room) : '');
            return fetch(url, { method: method, credentials: 'omit', cache: 'no-store', headers: { 'Authorization': 'Bearer ' + tok, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error(j.error || ('Fehler ' + r.status)); return j; }); });
        }
        function mayWrite() {
            return el('can_send_event', { event_type: 'im.vector.modular.widgets', is_state: true }).then(function (r) {
                if (r !== true) throw new Error('Dir fehlen in diesem Raum die Rechte, Widgets zu ändern (meist Moderator). ' + (elErr(r) ? '(' + elErr(r) + ')' : ''));
            });
        }

        var info = null, kindSel = $('gx-kind');
        function hint() { var k = (info.kinds || []).filter(function (x) { return x.kind === kindSel.value; })[0]; $('gx-hint').textContent = k ? k.hint + ' Nur Links von ' + k.host + '.' : ''; }
        function list() {
            return el('get_widgets', {}).then(function (r) {
                var err = elErr(r); if (err) throw new Error(err);
                var ul = $('gx-items'); ul.textContent = '';
                var mine = (Array.isArray(r) ? r : []).filter(function (e) {
                    var c = e && e.content; return e && e.room_id === room && c && typeof c.url === 'string' && c.url.indexOf(info.widget_base + '&') === 0;
                });
                mine.forEach(function (e) {
                    var li = document.createElement('li'), s = document.createElement('span'), b = document.createElement('button');
                    s.textContent = String(e.content.name || 'Widget').slice(0, 80);
                    b.type = 'button'; b.className = 'gn-btn gn-btn-danger gn-btn-sm'; b.textContent = 'Entfernen';
                    b.setAttribute('aria-label', 'Widget „' + s.textContent + '“ entfernen');
                    b.addEventListener('click', function () { remove(String(e.state_key || ''), b); });
                    li.appendChild(s); li.appendChild(b); ul.appendChild(li);
                });
                $('gx-none').hidden = mine.length > 0;
                window.dispatchEvent(new Event('resize'));
            });
        }
        function remove(wid, btn) {
            if (!wid) return;
            btn.disabled = true; say('Entferne …');
            mayWrite().then(function () { return el('set_widget', { widget_id: wid, url: null }); })
                .then(function (r) { var err = elErr(r); if (err) throw new Error(err); return api('gx/removed', 'POST', { room_id: room, widget_id: wid }).catch(function () { /* nur Protokoll */ }); })
                .then(function () { say('Widget entfernt.'); return list(); })
                .catch(function (e) { btn.disabled = false; say(e.message, true); });
        }
        $('gx-form').addEventListener('submit', function (ev) {
            ev.preventDefault();
            var btn = $('gx-submit'); btn.disabled = true; say('Prüfe Rechte …');
            mayWrite()
                .then(function () { say('Lege an …'); return api('gx/widget', 'POST', { room_id: room, kind: kindSel.value, url: $('gx-url').value.trim(), title: $('gx-title').value.trim() }); })
                .then(function (j) { var w = j.widget; return el('set_widget', { widget_id: w.widget_id, type: w.type, url: w.url, name: w.name, data: w.data }); })
                .then(function (r) { var err = elErr(r); if (err) throw new Error(err); say('Widget hinzugefügt – es erscheint oben im Raum.'); $('gx-url').value = ''; $('gx-title').value = ''; return list(); })
                .catch(function (e) { say(e.message, true); })
                .then(function () { btn.disabled = false; });
        });
        kindSel.addEventListener('change', hint);

        api('gx/info', 'GET').then(function (j) {
            info = j;
            if (!j.room_ok) { say(j.room_why || 'In diesem Raum gibt es keine Erweiterungen.', true); return; }
            if (!(j.kinds || []).length) { say('Auf diesem Server ist weder GhostPad noch GhostCloud eingerichtet.', true); return; }
            j.kinds.forEach(function (k) { var o = document.createElement('option'); o.value = k.kind; o.textContent = k.icon + ' ' + k.label; kindSel.appendChild(o); });
            hint();
            $('gx-add').hidden = false; $('gx-list').hidden = false;
            say(q.get('screen') && q.get('screen').indexOf('type_m.stickerpicker') === 0 ? 'Sticker gibt es in GhostExtensions noch nicht.' : 'Angemeldet als ' + j.user_id + '.');
            return list();
        }).catch(function (e) { say(e.message, true); });
    }

    var w = document.querySelector('[data-gx-widget]'), m = document.querySelector('[data-gx-ui]');
    if (w) widgetPage(w); else if (m) ui(m);
})();
