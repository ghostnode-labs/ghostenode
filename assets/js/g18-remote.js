/* SPDX-License-Identifier: AGPL-3.0-only */
/* Ghost18 E5 – Ansicht der Seite Fernsteuerung (g18.php?s=remote). Protokoll und Prüfung: assets/js/g18-remote-core.js, Treiber + Schutz:
   assets/js/g18-toys-core.js (über G18Toys.current – dieselbe Steuerleiste mit ALLES STOPPEN, Herzschlag, Totmann wie auf den Spielzeug-Seiten).
   Strenge CSP (keine Inline-Skripte); Texte nur als Text ins DOM. Private Schlüssel nur nicht extrahierbar in IndexedDB „g18“ (gelöscht bei
   Not-Aus, Tor zu, beendeter Freigabe); sonst nichts im Browser-Speicher. Empfangen nur, solange die Seite offen und sichtbar ist. */
(function () {
    'use strict';
    var G = window.G18Toys, R = window.G18Remote, box = document.getElementById('g18Remote');
    if (!G || !R || !box || !G.current) return;
    var drv = G.current, D = box.dataset, meta = document.querySelector('meta[name="csrf-token"]'), csrf = meta ? meta.getAttribute('content') : '';
    function q(k) { return document.querySelector('[data-g18r="' + k + '"]'); }
    function el(tag, attrs, text) { var e = document.createElement(tag); Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); }); if (text !== undefined) e.textContent = text; return e; }
    function btn(text, fn, cls) { var b = el('button', { type: 'button', class: 'btn btn-sm' + (cls ? ' ' + cls : '') }, text); if (/\bg18t-stop\b/.test(cls || '') && window.gnUiEl) b.prepend(window.gnUiEl('stopp'), ' '); b.addEventListener('click', fn); return b; }
    var msgEl = document.querySelector('[data-g18t="msg"]');
    function say(t) { if (msgEl) msgEl.textContent = t || ''; }
    function api(method, params) {
        var o = { method: method, credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json' } }, url = 'g18api.php';
        var p = new URLSearchParams(params);
        if (method === 'GET') url += '?' + p.toString(); else o.body = p;
        return fetch(url, o).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Anfrage abgelehnt (' + r.status + ').' }; }).then(function (j) { j.status = r.status; return j; }); });
    }
    function post(act, params) { return api('POST', Object.assign({ act: act }, params || {})).then(function (j) { if (!j.ok) throw new Error(j.error || 'Fehler.'); return j; }); }
    function left(s) { if (s === null || s === undefined) return 'bis zum Widerruf'; s = Math.max(0, s | 0); var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60); return h ? h + ' h ' + m + ' min' : m + ' min'; }
    function fp(k) { return k ? k.replace(/(.{4})/g, '$1 ').trim() : '–'; }

    var keys = new R.KeyStore();
    var rec = new R.Receiver(drv, { Player: G.Player, patternFn: function (id) { return G.BUILTIN[id] ? G.patternFn(id) : null; }, rmax: (parseInt(D.rmax, 10) || 0) / 100 });
    var st = null, rev = '', recvWanted = false, ctlOn = {}, signers = {};
    var gone = D.panic === '1' || !D.live;

    // ------------------------------------------------------------------ Live-Dienst
    var live = new R.Live({
        url: D.live, recv: false,
        token: function () { return post('r_token').then(function (j) { return j.token; }); },
        onMsg: function (m, from) { rec.handle(m, from).then(function (r) { if (r && !r.ok && r.why) renderRecv(); }); },
        onCtl: function (ev) { if (ev === 'stop') rec.halt('Stopp über die Webseite'); if (ev === 'refresh' || ev === 'stop') load(); },
        onState: function (s, why) {
            if (s !== 'bereit' && rec.active) rec.halt('Verbindung zum Live-Dienst weg');
            if (s !== 'bereit') Object.keys(ctlOn).forEach(function (id) { ctlStop(id, true); });
            renderRecv(); if (why && s !== 'bereit') say('Live-Dienst: ' + why);
        },
        onError: function (e) { say('Live-Dienst: ' + e); }
    });
    function needLive() { return recvWanted || Object.keys(ctlOn).length > 0; }
    function syncLive() {
        live.o.recv = recvWanted;
        if (gone || document.visibilityState === 'hidden' || !needLive()) { if (live.ws) live.close(); return; }
        if (!live.ws) live.open(); else if (live.ready()) live.hello();   // Empfang an/aus → neu anmelden
    }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') { rec.halt('Tab im Hintergrund'); Object.keys(ctlOn).forEach(function (id) { ctlStop(id, false); }); live.close('Tab im Hintergrund'); }
        else syncLive();
    });
    window.addEventListener('pagehide', function () { Object.keys(ctlOn).forEach(function (id) { ctlStop(id, false); }); rec.stop('Seite verlassen'); live.close(); });

    // ------------------------------------------------------------------ Herzschlag (aus g18-toys.js): Tor, Not-Aus, Einwilligung, Stand der Freigaben
    document.addEventListener('g18t:beat', function (ev) {
        var j = ev.detail || {};
        if (!j.ok) {
            gone = true; recvWanted = false; rec.stop('Kein Zugang mehr'); Object.keys(ctlOn).forEach(function (id) { ctlStop(id, true); }); live.close('Kein Zugang mehr');
            keys.clear(); rec.v.clear();   // Not-Aus / Tor zu: private Schlüssel aus dem Browser, Freigaben vergessen (nur danach signierte Befehle)
            return;
        }
        if (j.rmax !== undefined) rec.setMax((j.rmax | 0) / 100);
        if (j.rrev && j.rrev !== rev) load();
    });

    // ------------------------------------------------------------------ Empfangen
    var recvBtn = q('recv'), redBtn = q('red'), recvState = q('recvstate');
    function renderRecv() {
        if (recvBtn) { recvBtn.textContent = recvWanted ? 'Empfang beenden' : 'Fernsteuerung empfangen'; recvBtn.setAttribute('aria-pressed', recvWanted ? 'true' : 'false'); recvBtn.disabled = gone; }
        if (redBtn) { redBtn.textContent = rec.red ? 'Grün (wieder freigeben)' : 'Rot (Safeword)'; if (window.gnUiEl) redBtn.prepend(window.gnUiEl(rec.red ? 'ok' : 'stopp'), ' '); redBtn.setAttribute('aria-pressed', rec.red ? 'true' : 'false'); }
        if (!recvState) return;
        var t = 'Empfang aus';
        if (recvWanted) {
            if (rec.red) t = 'Rot – gesperrt bis Grün';
            else if (!live.ready()) t = live.state === 'verbinde' ? 'Verbinde mit dem Live-Dienst …' : 'Live-Dienst nicht verbunden';
            else if (rec.active) { var g = rec.v.grants.get(rec.active); t = '' + (g && g.name ? g.name : 'Jemand') + ' steuert (max. ' + Math.round(Math.min(rec.rmax, g ? g.cap : 0, drv.cap()) * 100) + ' %)'; }
            else t = 'Bereit – wartet auf freigegebene Personen';
        }
        recvState.textContent = t;
        if (recvWanted && window.gnDotEl) recvState.prepend(window.gnDotEl(rec.red ? 'bad' : (live.ready() ? (rec.active ? 'ok' : 'info') : 'off'), rec.red ? 'Rot' : (live.ready() ? (rec.active ? 'aktiv' : 'bereit') : 'nicht verbunden')), ' ');
    }
    rec.onEv('state', renderRecv); rec.onEv('log', function (l) { if (l[0]) say(l[0].t); });
    if (recvBtn) recvBtn.addEventListener('click', function () {
        recvWanted = !recvWanted;
        if (recvWanted) { if (!drv.client || !drv.client.connected()) say('Hinweis: erst oben mit Intiface verbinden (oder Test-Modus) – sonst kommt nichts an.'); rec.start(); }
        else rec.stop('Empfang beendet');
        syncLive(); renderRecv();
    });
    if (redBtn) redBtn.addEventListener('click', function () { rec.setRed(!rec.red); renderRecv(); });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' || ev.key === 'Esc') { rec.halt('ALLES STOPPEN'); Object.keys(ctlOn).forEach(function (id) { ctlStop(id, false); }); } });
    drv.on('stop', function () { renderRecv(); });

    var rf = q('rmaxform');
    if (rf) rf.addEventListener('submit', function (ev) {
        ev.preventDefault();
        post('r_cfg', { rmax: rf.elements.rmax.value }).then(function (j) { rec.setMax(j.rmax / 100); say('Fern-Höchststärke gespeichert: ' + j.rmax + ' %.'); }, function (e) { say(e.message); });
    });

    // ------------------------------------------------------------------ Freigaben (wer darf mich steuern)
    var gf = q('grantform');
    if (gf) gf.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var f = gf.elements;
        post('r_grant', { partner: f.partner.value, basis: f.basis.value, cap: f.cap.value, minutes: f.minutes.value, trust_ok: f.trust_ok.checked ? '1' : '' })
            .then(function () { say('Freigegeben – die Person nimmt jetzt auf ihrer Seite an.'); gf.reset(); load(); }, function (e) { say(e.message); });
    });
    // Vorschläge aus der eigenen Vertrauensliste (nur entschlüsselt im Speicher, Ereignis aus g18-vault.js)
    document.addEventListener('g18v:doc', function (ev) {
        var d = ev.detail || {}, pick = q('trustpick'); if (d.kind !== 'trust' || !pick || !gf) return;
        pick.textContent = '';
        var list = (d.items || []).filter(function (x) { return x && x.steer && /^usr_[0-9a-f-]{36}$/i.test(String(x.id || '')); });
        if (!list.length) { pick.textContent = d.items ? 'In deiner Vertrauensliste darf noch niemand steuern.' : ''; return; }
        pick.appendChild(el('span', {}, 'Aus deiner Vertrauensliste: '));
        list.forEach(function (x) { pick.appendChild(btn(String(x.name || x.id).slice(0, 40), function () { gf.elements.partner.value = x.id; gf.elements.basis.value = 'vertrauen'; gf.elements.trust_ok.checked = true; })); });
    });
    function renderMine() {
        var ul = q('mine'); if (!ul) return;
        ul.textContent = '';
        var list = st ? st.mine : [];
        if (!list.length) { ul.appendChild(el('li', { class: 'g18-small' }, 'Noch niemand freigegeben.')); return; }
        list.forEach(function (g) {
            var li = el('li', { class: 'g18r-item' });
            li.appendChild(el('strong', {}, g.name || 'Unbekannt'));
            li.appendChild(el('span', { class: 'g18-small' }, ' · ' + (g.basis === 'paar' ? 'Paar' : 'Vertrauensliste') + ' · max. ' + g.cap + ' % · ' + ({ offen: 'wartet auf Annahme', aktiv: g.ready ? 'aktiv' : 'gerade nicht möglich', beendet: 'beendet', abgelaufen: 'abgelaufen' }[g.status] || g.status)
                + (g.status === 'aktiv' || g.status === 'offen' ? ' · ' + left(g.left) : '')));
            if (g.kid) li.appendChild(el('div', { class: 'g18-small', 'data-no-i18n': '' }, 'Schlüssel: ' + fp(g.kid)));
            if (g.status === 'aktiv' || g.status === 'offen') li.appendChild(btn('Widerrufen', function () { endGrant(g.id); }));
            ul.appendChild(li);
        });
    }
    function endGrant(id) {
        if (rec.active === id) rec.halt('Freigabe widerrufen');
        ctlStop(id, false);
        post('r_end', { id: id }).then(function () { keys.del(id); say('Beendet.'); load(); }, function (e) { say(e.message); });
    }

    // ------------------------------------------------------------------ Ich steuere
    function signer(id) {
        if (signers[id]) return Promise.resolve(signers[id]);
        return keys.get(id).then(function (k) { if (!k || !k.priv) return null; signers[id] = new R.Signer(k.priv, id); return signers[id]; });
    }
    function sendCmd(g, c, a) {
        return signer(g.id).then(function (s) {
            if (!s) throw new Error('Kein Schlüssel auf diesem Gerät – „Hier steuern“ drücken.');
            return s.sign(c, a);
        }).then(function (m) { if (!live.send(g.to, m)) throw new Error('Live-Dienst nicht verbunden.'); });
    }
    /** Steuern beenden: Stopp schicken (falls verbunden), Lebenszeichen aus */
    function ctlStop(id, silent) {
        var c = ctlOn[id]; if (!c) return;
        if (c.ka) clearInterval(c.ka);
        delete ctlOn[id];
        if (!silent && c.g) sendCmd(c.g, 'stop', {}).catch(function () { /* Empfänger stoppt ohnehin nach 5 s */ });
        if (c.ui) c.ui.reset();
        if (!needLive()) syncLive();
    }
    function accept(g) {
        R.genKey().then(function (k) {
            return keys.put(g.id, { priv: k.priv, pub: k.pub }).then(function () { delete signers[g.id]; return post('r_accept', { id: g.id, pub: k.pub }); });
        }).then(function (j) { say('Schlüssel erzeugt (Fingerabdruck ' + fp(j.kid) + ') – vergleicht den Fingerabdruck am besten kurz miteinander.'); load(); }, function (e) { say(e.message); });
    }
    function ctlPanel(g, root) {
        var wrap = el('div', { class: 'g18r-panel', role: 'group', 'aria-label': 'Steuerung für ' + (g.name || '') });
        var lab = el('label', { class: 'g18t-range' }), inp = el('input', { type: 'range', min: '0', max: String(g.cap), step: '1', value: '0' }), out = el('output', {}, '0 %');
        lab.appendChild(el('span', {}, 'Stärke')); lab.appendChild(inp); lab.appendChild(out); wrap.appendChild(lab);
        var pats = el('div', { class: 'g18-row g18t-pats', role: 'group', 'aria-label': 'Muster' });
        G.builtinList().forEach(function (p) { pats.appendChild(btn(p.name, function () { start(); sendCmd(g, 'pattern', { id: p.id, speed: 1, strength: g.cap / 100, seconds: 120 }).then(function () { say('Muster gesendet: ' + p.name); }, function (e) { say(e.message); }); })); });
        wrap.appendChild(pats);
        var row = el('div', { class: 'g18-row' });
        row.appendChild(btn('Stopp', function () { ctlStop(g.id, false); say('Stopp gesendet.'); }, 'g18t-stop'));
        wrap.appendChild(row);
        var last = 0, timer = null, val = 0;
        function start() {
            if (!ctlOn[g.id]) { ctlOn[g.id] = { g: g, ui: ui, ka: setInterval(function () { sendCmd(g, val > 0 ? 'set' : 'ping', val > 0 ? { lv: val } : {}).catch(function (e) { say(e.message); }); }, 2000) }; syncLive(); }
        }
        function push() { last = Date.now(); timer = null; sendCmd(g, 'set', { lv: val }).catch(function (e) { say(e.message); }); }
        inp.addEventListener('input', function () {
            val = Math.min(parseInt(inp.value, 10) || 0, g.cap) / 100; out.textContent = Math.round(val * 100) + ' %'; start();
            if (Date.now() - last >= 150) push(); else if (!timer) timer = setTimeout(push, 150);
        });
        var ui = { reset: function () { val = 0; inp.value = '0'; out.textContent = '0 %'; if (timer) { clearTimeout(timer); timer = null; } } };
        root.appendChild(wrap);
    }
    function renderCtl() {
        var box2 = q('ctl'); if (!box2) return;
        box2.textContent = '';
        var list = st ? st.ctl : [];
        if (!list.length) { box2.appendChild(el('p', { class: 'g18-small' }, 'Niemand hat dich zum Steuern freigegeben.')); return; }
        list.forEach(function (g) {
            var card = el('div', { class: 'g18r-item' });
            card.appendChild(el('h4', {}, g.name || 'Unbekannt'));
            card.appendChild(el('p', { class: 'g18-small' }, 'max. ' + g.cap + ' % · ' + ({ offen: 'Einladung', aktiv: g.ready ? 'aktiv' : 'gerade nicht möglich', beendet: 'beendet', abgelaufen: 'abgelaufen' }[g.status] || g.status)
                + (g.status === 'aktiv' || g.status === 'offen' ? ' · ' + left(g.left) : '') + (g.kid ? ' · ' + fp(g.kid) : '')));
            var row = el('div', { class: 'g18-row' });
            if (g.status === 'offen') row.appendChild(btn('Annehmen (Schlüssel erzeugen)', function () { accept(g); }, 'btn-gold'));
            if (g.status === 'aktiv' || g.status === 'offen') row.appendChild(btn('Beenden', function () { endGrant(g.id); }));
            card.appendChild(row);
            if (g.status === 'aktiv') keys.get(g.id).then(function (k) {
                if (k && k.priv && g.ready) ctlPanel(g, card);
                else if (g.ready) card.appendChild(btn('Hier steuern (neuer Schlüssel für dieses Gerät)', function () { accept(g); }));
            });
            box2.appendChild(card);
        });
    }

    // ------------------------------------------------------------------ Partner-Links der App (VRC Nexus) – dieselben wie in Nexus Web
    function renderApp(j) {
        var root = q('app'); if (!root) return;
        root.textContent = '';
        if (!j || !j.ok) { root.appendChild(el('p', { class: 'g18-small' }, (j && j.error) || 'Nicht verfügbar.')); return; }
        if (j.none) { root.appendChild(el('p', { class: 'g18-small' }, 'Kein Nexus-Konto mit VRChat verbunden – die Partner-Links der App brauchen VRC Nexus.')); return; }
        var all = (j.mine || []).concat(j.shared || []);
        if (!all.length) root.appendChild(el('p', { class: 'g18-small' }, 'Keine Partner-Links.'));
        all.forEach(function (l) {
            var own = l.role === 'owner', it = el('div', { class: 'g18r-item' });
            it.appendChild(el('strong', {}, own ? (l.partner_name || l.partner) + ' steuert dich' : 'Du steuerst ' + (l.owner_name || l.owner)));
            it.appendChild(el('span', { class: 'g18-small' }, ' · max. ' + l.cap + ' % · ' + l.status));
            var row = el('div', { class: 'g18-row' }), act = function (d, extra) { return function () { post('r_app_do', Object.assign({ do: d, id: l.id }, extra || {})).then(function (r) { say(r.msg || 'Erledigt.'); loadApp(); }, function (e) { say(e.message); }); }; };
            row.appendChild(btn('Stopp', act('stop', { target: own ? 'self' : l.id }), 'g18t-stop'));
            if (!own && l.status === 'active' && !l.accepted) row.appendChild(btn('Grenzen bestätigen', act('accept')));
            if (own && l.status === 'active') row.appendChild(btn('Pausieren', act('pause')));
            if (own && l.status === 'paused') row.appendChild(btn('▶ Fortsetzen', act('resume')));
            if (l.status === 'active' || l.status === 'paused') row.appendChild(btn('Beenden', act('end')));
            it.appendChild(row);
            root.appendChild(it);
        });
        root.appendChild(el('p', { class: 'g18-small' }, 'Steuern über die App geht nur mit den Schlüsseln der App – hier im Browser nur Stopp und Verwaltung. Neue Partner-Links legst du in VRC Nexus oder in Nexus Web an.'));
    }
    function loadApp() { api('GET', { act: 'r_app' }).then(renderApp, function () { renderApp(null); }); }

    // ------------------------------------------------------------------ Laden
    var loading = null;
    function load() {
        if (gone) return Promise.resolve();
        if (loading) return loading;
        loading = api('GET', { act: 'r_state' }).then(function (j) {
            loading = null;
            if (!j.ok) { say(j.error || 'Nicht verfügbar.'); return; }
            st = j; rev = j.rev;
            if (j.rmax !== undefined) rec.setMax(j.rmax / 100);
            keys.keep(j.ctl.filter(function (g) { return g.status === 'aktiv' || g.status === 'offen'; }).map(function (g) { return g.id; }));
            Object.keys(ctlOn).forEach(function (id) { var g = j.ctl.filter(function (x) { return x.id === id; })[0]; if (!g || g.status !== 'aktiv' || !g.ready) ctlStop(id, true); });
            Object.keys(signers).forEach(function (id) { if (!j.ctl.some(function (x) { return x.id === id && x.status === 'aktiv'; })) delete signers[id]; });
            return rec.setGrants(j.mine).then(function () { renderMine(); renderCtl(); renderRecv(); });
        }, function () { loading = null; say('Webseite nicht erreichbar.'); });
        return loading;
    }
    if (!gone) { load(); loadApp(); } else { renderRecv(); keys.clear(); }
}());
