/* SPDX-License-Identifier: AGPL-3.0-only */
/* Ghost18 E4 – Ansicht der Spielzeug-Seiten (g18.php, Bereiche in G18T_SECTIONS). Treiber und Schutz: assets/js/g18-toys-core.js.
   Strenge CSP (keine Inline-Skripte); Texte nur als Text ins DOM. Nichts im Browser-Speicher, nichts wird hochgeladen:
   Funscript-, Pack- und Listen-Dateien werden nur lokal gelesen bzw. erzeugt; eigene Muster kommen entschlüsselt nur über das Ereignis
   „g18v:doc“ aus dem Tresor (g18-vault.js) und gehen mit „g18v:add“ zurück in dessen Formular.
   Schnittstelle für Empfänger (Fernsteuerung, E5: g18-remote.js über G18Toys.current): window.G18Toys.command({ src, device, type, value, … }) – derselbe Schutz.
   Jede Antwort des Herzschlags geht zusätzlich als Ereignis „g18t:beat“ (detail: ok, why, rmax, rrev) an andere Skripte der Seite. */
(function () {
    'use strict';
    var G = window.G18Toys, root = document.getElementById('g18Toys');
    if (!G || !root) return;
    var D = root.dataset, S = D.s, stopOnly = D.stoponly === '1', panic = D.panic === '1';
    var every = Math.max(1000, Math.min(4000, parseInt(D.every, 10) || 2000));
    var consent = {}; try { consent = JSON.parse(D.consent || '{}'); } catch (e) { consent = {}; }
    var meta = document.querySelector('meta[name="csrf-token"]'), token = meta ? meta.getAttribute('content') : '';
    function $(k) { return document.querySelector('[data-g18t="' + k + '"]'); }
    function $$(k) { return Array.prototype.slice.call(document.querySelectorAll('[data-g18t="' + k + '"]')); }
    function el(tag, attrs, text) { var e = document.createElement(tag); Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); }); if (text !== undefined) e.textContent = text; return e; }
    function on(k, ev, fn) { $$(k).forEach(function (n) { n.addEventListener(ev, fn); }); }
    // gedrosselt senden; ein nachlaufender Aufruf entfällt, wenn inzwischen gestoppt wurde (sonst liefe ein Gerät nach ALLES STOPPEN wieder an)
    var haltSeq = 0;
    function throttle(fn, ms) {
        var last = 0, t = null, args = null, seq = 0;
        return function () { args = arguments; seq = haltSeq; var now = Date.now(), wait = ms - (now - last);
            if (wait <= 0) { last = now; fn.apply(null, args); } else if (!t) t = setTimeout(function () { t = null; last = Date.now(); if (seq === haltSeq) fn.apply(null, args); }, wait); };
    }
    var msgEl = $('msg');
    function say(t) { if (msgEl) msgEl.textContent = t || ''; }
    function download(name, obj) {
        var b = new Blob([JSON.stringify(obj, null, 2)], { type: 'application/json' }), a = el('a', { href: URL.createObjectURL(b), download: name });
        document.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
    }
    function readFile(input, max) {
        return new Promise(function (res, rej) {
            var f = input.files && input.files[0];
            if (!f) return rej(new Error('Keine Datei gewählt.'));
            if (f.size > max) return rej(new Error('Die Datei ist zu groß.'));
            var r = new FileReader(); r.onload = function () { res(String(r.result)); }; r.onerror = function () { rej(new Error('Datei nicht lesbar.')); }; r.readAsText(f);
        });
    }

    // ------------------------------------------------------------------ Treiber
    // Totmann: 4,5 s ohne Herzschlag + Prüftakt 0,5 s → spätestens nach 5 s gestoppt
    var drv = new G.Driver({ section: S, consent: consent, max: (parseInt(D.max, 10) || 0) / 100, beatMs: 4500 }).start(500).bindPage(window, document);
    drv.onHalt(function () { haltSeq++; });
    if (stopOnly) drv.hard = 'tor'; else if (panic) drv.hard = 'panik';
    G.current = drv;
    G.command = function (cmd) { return drv.command(cmd); };
    var url = '';
    try { url = G.bridgeUrl(D.host, D.port); } catch (e) { say(e.message); }

    // ALLES STOPPEN: Treiber stoppt Abspieler + StopAllDevices; ohne Verbindung kurz verbinden, nur um zu stoppen
    function stopEverything() {
        var c = drv.client;
        drv.stopAll('stopp');
        if (c && c.connected()) { say('Alles gestoppt.'); return; }
        if (!url) { say('Gestoppt (keine Verbindung).'); return; }
        var tmp = new G.Client({ name: 'GhostNode Web (Stopp)', timeout: 3000 });
        say('Verbinde nur zum Stoppen …');
        tmp.connect(url).then(function () { return tmp.stopAll(); }).then(function () { say('Alles gestoppt.'); }, function () { say('Keine Verbindung zu Intiface – dort ist nichts zu stoppen.'); })
            .then(function () { tmp.close(); });
    }
    on('stop', 'click', stopEverything);
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' || ev.key === 'Esc') stopEverything(); });

    // ------------------------------------------------------------------ Zustand
    var stateEl = $('state');
    function renderState() {
        if (!stateEl) return;
        var c = drv.client, t, cls = '';
        if (stopOnly) t = 'Nur ALLES STOPPEN – Einwilligung fehlt';
        else if (drv.hard) t = drv.reason('x');
        else if (!c || !c.connected()) t = c && c.state === 'verbinde' ? 'Verbinde …' : 'Nicht verbunden';
        else {
            var n = c.list().length;
            t = (c.virtual ? '🧪 Test-Modus' : '🟢 ' + (c.server ? c.server.name : 'Intiface')) + ' · ' + n + (n === 1 ? ' Gerät' : ' Geräte');
            if (!drv.beatFresh()) t += ' · wartet auf die Webseite'; else cls = ' ok';
        }
        stateEl.textContent = t; stateEl.className = 'g18-chip' + cls;
        var cb = $('connect'); if (cb) cb.textContent = c && c.connected() && !c.virtual ? '⏏ Trennen' : '🔌 Verbinden';
        var sb = $('scan'); if (sb) { sb.hidden = !(c && c.connected() && !c.virtual); sb.textContent = c && c.scanning ? '⏹ Suche beenden' : '🔍 Geräte suchen'; }
        var tb = $('test'); if (tb) tb.checked = !!(c && c.virtual && c.connected());
    }
    drv.on('change', renderState); drv.on('stop', function (why) { if (why && why !== 'stopp') say({ herzschlag: 'Keine Verbindung zur Webseite – alles gestoppt.', versteckt: 'Tab im Hintergrund – alles gestoppt.', getrennt: 'Verbindung getrennt – alles gestoppt.', panik: 'Not-Aus – alles gestoppt.', tor: 'Kein Zugang mehr – alles gestoppt.' }[why] || ''); });
    setInterval(renderState, 1000);

    // Höchststärke dieser Seite (≤ Zentrale)
    var maxIn = $('max'), maxOut = $('maxout');
    function renderMax() { if (!maxIn) return; var z = Math.round(drv.zMax * 100); maxIn.max = String(z); maxIn.value = String(Math.round(drv.cap() * 100)); if (maxOut) maxOut.textContent = maxIn.value + ' %'; }
    if (maxIn) maxIn.addEventListener('input', function () { drv.setLocalMax(parseInt(maxIn.value, 10) / 100); if (maxOut) maxOut.textContent = Math.round(drv.cap() * 100) + ' %'; });
    var lastZ = drv.zMax; drv.on('change', function () { if (drv.zMax !== lastZ) { lastZ = drv.zMax; renderMax(); } });

    // ------------------------------------------------------------------ Herzschlag zur Webseite (Totmann)
    function beat() {
        fetch('g18api.php?act=toys_beat&s=' + encodeURIComponent(S), { credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, why: 'fehler' }; }).then(function (j) { j.status = r.status; return j; }); })
            .then(function (j) {
                if (j.status === 403 || j.status === 200) { try { document.dispatchEvent(new CustomEvent('g18t:beat', { detail: { ok: !!j.ok && j.status === 200, why: j.why, rmax: j.rmax, rrev: j.rrev } })); } catch (e) { /* alte Browser */ } }   // E5: Seite Fernsteuerung hört mit
                if (j.status === 403 || (j.status === 200 && !j.ok)) {
                    drv.beat({ ok: false, why: j.why });
                    if (!panic) setTimeout(function () { window.location.reload(); }, 400);   // Server zeigt dann die neutrale Seite bzw. die Einwilligung
                } else if (j.ok) drv.beat(j);
                // andere Fehler (Netz, 5xx): nichts – ohne frischen Herzschlag stoppt der Treiber selbst nach 5 s
            }, function () { /* offline: Totmann greift */ });
    }
    if (!stopOnly && !panic) { beat(); setInterval(beat, every); }

    // ------------------------------------------------------------------ Verbinden / Test-Modus
    var seen = {};   // Geräte-Liste (Kreativ) – nur in diesem Tab
    function watchClient(c) {
        var all = function () { c.list().forEach(function (d) { seen[d.name] = d; }); renderDevices(); renderMeters(); renderCompat(); renderState(); };
        c.on('state', all); c.on('scan', renderState); c.on('devices', all);
        c.on('level', function (k, v) { var m = document.querySelector('[data-g18t-meter="' + k + '"]'); if (m) { m.value = v; m.title = Math.round(v * 100) + ' %'; } });
        c.on('error', function (t) { say('Intiface: ' + t); });
    }
    function connect(virtual) {
        if (stopOnly || drv.hard) return;
        var c = virtual ? new G.VirtualClient() : new G.Client({ name: 'GhostNode Web' });
        if (!virtual && !url) return say('Ungültige Adresse – unter Spielzeug → Verbindung einstellen.');
        if (!virtual && !consent.toys && !drv.consent.toys) say('Hinweis: für echte Geräte fehlt die Einwilligung „Spielzeug“ – nur Stoppen ist möglich.');
        watchClient(c); drv.use(c); renderState();
        c.connect(virtual ? undefined : url).then(function () { say(virtual ? 'Test-Modus: virtuelles Spielzeug verbunden.' : 'Verbunden.'); renderState(); },
            function (e) {
                say(e.message + ' – siehe „Verbindung klappt nicht?“.');
                var h = $('help'); if (h) h.open = true;
                if (drv.client === c) drv.use(null);
                renderState();
            });
    }
    function disconnect() { if (drv.client) { drv.stopAll('stopp'); var c = drv.client; drv.use(null); c.close(); } renderDevices(); renderMeters(); renderState(); }
    on('connect', 'click', function () { var c = drv.client; if (c && c.connected() && !c.virtual) disconnect(); else { if (c) disconnect(); connect(false); } });
    on('scan', 'click', function () { var c = drv.client; if (c && c.connected()) c.scan(!c.scanning).catch(function (e) { say(e.message); }); });
    on('test', 'change', function (ev) { disconnect(); if (ev.target.checked) connect(true); });
    on('teston', 'click', function () { disconnect(); connect(true); });
    if (D.auto === '1' && !stopOnly && !panic) setTimeout(function () { connect(false); }, 300);

    // Test-Modus: Anzeige der virtuellen Geräte
    function renderMeters() {
        var box = $('meters'), c = drv.client; if (!box) return;
        box.textContent = '';
        if (!c || !c.virtual || !c.connected()) { box.hidden = true; return; }
        box.hidden = false;
        c.list().forEach(function (d) {
            var keys = d.scalars.map(function (s) { return [d.index + ':s' + s.index, s.type + ' ' + (s.index + 1)]; })
                .concat(d.linear.map(function () { return [d.index + ':l0', 'Position']; })).concat(d.rotate.map(function () { return [d.index + ':r0', 'Rotation']; }));
            keys.forEach(function (k) {
                var lab = el('label', { class: 'g18t-meter' }); lab.appendChild(el('span', {}, d.name + ' – ' + k[1]));
                var m = el('progress', { max: '1', value: String(c.levels[k[0]] || 0), 'data-g18t-meter': k[0] }); lab.appendChild(m); box.appendChild(lab);
            });
        });
    }

    // ------------------------------------------------------------------ Geräte (Seite Spielzeug)
    function slider(label, fn, max) {
        var lab = el('label', { class: 'g18t-range' }), inp = el('input', { type: 'range', min: '0', max: String(max || 100), step: '1', value: '0' }), out = el('output', {}, '0 %');
        lab.appendChild(el('span', {}, label)); lab.appendChild(inp); lab.appendChild(out);
        var send = throttle(function (v) { fn(v).then(function (r) { if (r && !r.ok) say(r.why); }); }, 100);
        inp.addEventListener('input', function () { out.textContent = inp.value + ' %'; send(parseInt(inp.value, 10) / 100); });
        return lab;
    }
    drv.onHalt(function () { document.querySelectorAll('.g18t-dev .g18t-range').forEach(function (l) { var i = l.querySelector('input'), o = l.querySelector('output'); if (i) i.value = '0'; if (o) o.textContent = '0 %'; }); });
    function renderDevices() {
        var box = $('devices'), c = drv.client; if (!box) return;
        box.textContent = '';
        var list = c && c.connected() ? c.list() : [];
        if (!list.length) { box.appendChild(el('p', { class: 'g18-small' }, c && c.connected() ? 'Keine Geräte – „Geräte suchen“ drücken oder in Intiface verbinden.' : 'Noch keine Geräte – erst verbinden, dann suchen.')); return; }
        list.forEach(function (d) {
            var card = el('div', { class: 'g18t-dev', role: 'group', 'aria-label': d.name });
            card.appendChild(el('h4', {}, d.name));
            var bat = el('span', { class: 'g18-small' }, d.battery === null ? '' : '🔋 ' + d.battery + ' %');
            if (d.sensors.some(function (x) { return x.type === 'Battery'; })) {
                var bb = el('button', { type: 'button', class: 'btn btn-sm' }, '🔋 Akku');
                bb.addEventListener('click', function () { c.battery(d.index).then(function (v) { bat.textContent = v === null ? '' : '🔋 ' + v + ' %'; }, function (e) { say(e.message); }); });
                var row0 = el('div', { class: 'g18-row' }); row0.appendChild(bb); row0.appendChild(bat); card.appendChild(row0);
            }
            d.scalars.forEach(function (s) { card.appendChild(slider(s.type + ' ' + (s.index + 1) + (s.desc ? ' (' + s.desc + ')' : ''), function (v) { return drv.command({ src: 'toys', device: d.index, type: 'scalar', actuator: s.index, value: v }); })); });
            if (d.rotate.length) {
                var cw = el('input', { type: 'checkbox', checked: 'checked' }), cwl = el('label', { class: 'g18-check' }); cwl.appendChild(cw); cwl.appendChild(el('span', {}, 'im Uhrzeigersinn'));
                card.appendChild(slider('Rotation', function (v) { return drv.command({ src: 'toys', device: d.index, type: 'rotate', value: v, clockwise: cw.checked }); })); card.appendChild(cwl);
            }
            if (d.linear.length) {
                var dur = el('input', { type: 'number', min: '100', max: '5000', step: '50', value: '600', 'aria-label': 'Dauer des Hubs (ms)' }), dl = el('label', {}); dl.appendChild(el('span', {}, 'Dauer (ms) ')); dl.appendChild(dur);
                card.appendChild(slider('Position', function (v) { return drv.command({ src: 'toys', device: d.index, type: 'linear', position: v, duration: parseInt(dur.value, 10) || 600 }); })); card.appendChild(dl);
            }
            var st = el('button', { type: 'button', class: 'btn btn-sm' }, '■ Gerät stoppen');
            st.addEventListener('click', function () { drv.command({ type: 'stop', device: d.index }); });
            card.appendChild(st);
            box.appendChild(card);
        });
    }

    // ------------------------------------------------------------------ Muster (eingebaut + eigene aus dem Tresor)
    var own = [];   // [{id, name, code}] – nur im Speicher, solange der Tresor entsperrt ist
    function resolve(id) { var x = own.filter(function (o) { return o.id === id; })[0]; return x ? x.code : ''; }
    function allPatterns() { return G.builtinList().concat(own.map(function (o) { return { id: o.id, name: '⭐ ' + o.name, own: true }; })); }
    document.addEventListener('g18v:doc', function (ev) {
        var d = ev.detail || {}; if (d.kind !== 'toys') return;
        own = (d.items || []).filter(function (x) { return x && /^p[0-9a-f]{8}$/.test(x.id) && x.code; }).map(function (x) { return { id: x.id, name: String(x.name || '').slice(0, 40), code: String(x.code).slice(0, 2000) }; });
        renderPatterns();
    });
    function saveToVault(name, code, msg) {
        try { G.parseCode(code); } catch (e) { msg.textContent = e.message; return; }
        var detail = { kind: 'toys', item: { name: String(name || 'Muster').slice(0, 40), code: code } };
        document.dispatchEvent(new CustomEvent('g18v:add', { detail: detail }));
        msg.textContent = { added: 'Im Tresor-Formular ergänzt – unten „Verschlüsselt speichern“ drücken.', locked: 'Erst den Tresor unten entsperren.', full: 'Der Tresor ist voll (höchstens 100 Muster).', missing: 'Für den Tresor die Einwilligung „Labor“ geben.' }[detail.result] || 'Tresor nicht verfügbar.';
    }

    var player = new G.Player(drv), nowEl = $('now');
    player.on('level', function (v) { if (nowEl && player.job) nowEl.textContent = 'Läuft: ' + (player.job.name || 'Muster') + ' – ' + Math.round(v * 100) + ' %'; });
    player.on('stop', function () { if (nowEl) nowEl.textContent = 'Nichts läuft.'; });
    player.on('blocked', function (why) { say(why); });
    function num(k, def) { var n = $(k); var v = n ? parseFloat(n.value) : NaN; return isFinite(v) ? v : def; }
    function playPattern(id, name) {
        var fn;
        try { fn = G.patternFn(id, resolve); } catch (e) { return say(e.message); }
        player.play(fn, { src: S, name: name, speed: num('tempo', 100) / 100, strength: num('strength', 60) / 100, seconds: num('secs', 0) || G.patternLength(resolve(id) || id) });
    }
    function renderPatterns() {
        var list = allPatterns();
        $$('patterns').forEach(function (box) {
            box.textContent = '';
            list.forEach(function (p) { var b = el('button', { type: 'button', class: 'btn btn-sm' }, p.name); b.addEventListener('click', function () { playPattern(p.id, p.name); }); box.appendChild(b); });
            var s = el('button', { type: 'button', class: 'btn btn-sm' }, '■ Anhalten'); s.addEventListener('click', function () { player.stop(false); }); box.appendChild(s);
        });
        document.querySelectorAll('select[data-g18t-pats]').forEach(function (sel) {
            var cur = sel.value; sel.textContent = '';
            list.forEach(function (p) { var o = el('option', { value: p.id }, p.name); sel.appendChild(o); });
            if (cur && list.some(function (p) { return p.id === cur; })) sel.value = cur;
        });
    }
    // Ausgaben der Regler (Spielereien, Extras)
    ['tempo', 'strength', 'secs', 'fsspeed', 'rclevel'].forEach(function (k) {
        var i = $(k), o = $(k + 'out'); if (!i || !o) return;
        var unit = (o.textContent.match(/\s(\S+)$/) || ['', ''])[1];
        i.addEventListener('input', function () { o.textContent = i.value + ' ' + unit; });
    });
    renderPatterns();

    // ------------------------------------------------------------------ Spielereien
    var gameEl = $('game'), edge = null, edgeT = null;
    function gameSay(t) { if (gameEl) gameEl.textContent = t; }
    function endEdge() { if (edgeT) { clearInterval(edgeT); edgeT = null; } var h = $('hold'); if (h) h.hidden = true; }
    drv.onHalt(endEdge);
    on('dice', 'click', function () {
        endEdge(); var d = G.dice();
        player.play(function () { return 1; }, { src: S, name: '🎲 Würfel', strength: d.value, seconds: d.seconds });
        gameSay('🎲 ' + Math.round(Math.min(d.value, drv.cap(S)) * 100) + ' % für ' + d.seconds + ' s');
    });
    on('roulette', 'click', function () {
        endEdge(); var c = drv.client, d = c && c.connected() ? G.roulette(c.list()) : null;
        if (!d) return gameSay('Kein Gerät verbunden.');
        player.play(G.patternFn('welle'), { src: S, name: '🎰 ' + d.name, device: d.index, strength: num('strength', 60) / 100, seconds: 10 + Math.floor(Math.random() * 11) });
        gameSay('🎰 ' + d.name);
    });
    on('edge', 'click', function () {
        player.stop(false); endEdge();
        edge = edge || new G.Edge(); var round = edge.next(), h = $('hold');
        if (h) { h.hidden = false; h.focus(); }
        gameSay('🎯 Runde ' + round + ' – Punkte: ' + edge.score);
        edgeT = setInterval(function () {
            var v = edge.rise(0.008);
            drv.level(S, edge.over ? 0 : v).then(function (r) { if (!r.ok) { endEdge(); say(r.why); } });
            if (edge.over) { endEdge(); edge.hold(); gameSay('🎯 Zu weit – Runde ' + round + ' verloren. Punkte: ' + edge.score); }
        }, 200);
    });
    on('hold', 'click', function () {
        if (!edge || !edgeT) return;
        endEdge(); var r = edge.hold(); drv.level(S, 0);
        gameSay(r.over ? '🎯 Zu weit.' : '🎯 +' + r.points + ' Punkte (Grenze war ' + Math.round(r.limit * 100) + ' %). Gesamt: ' + edge.score);
    });

    // ------------------------------------------------------------------ Labor: Zeitleiste + Mixer
    function codeBox(prefix, getCode, setFromCode) {
        var ta = $(prefix + 'code'), msg = $(prefix + 'msg') || el('p'), nm = $(prefix + 'name');
        if (ta) ta.addEventListener('change', function () { try { setFromCode(ta.value); msg.textContent = ''; } catch (e) { msg.textContent = e.message; } });
        on(prefix + 'play', 'click', function () {
            var code = getCode(); var fn;
            try { fn = G.patternFn(code, resolve); } catch (e) { msg.textContent = e.message; return; }
            player.play(fn, { src: S, name: nm ? nm.value : 'Muster', seconds: G.patternLength(code) });
            msg.textContent = 'Läuft.';
        });
        on(prefix + 'stop', 'click', function () { player.stop(false); msg.textContent = ''; });
        on(prefix + 'save', 'click', function () { saveToVault(nm ? nm.value : 'Muster', getCode(), msg); });
        return ta;
    }
    var tl = { loop: true, pts: [{ t: 0, v: 0, s: 'lin' }, { t: 2, v: 80, s: 'ease' }, { t: 4, v: 20, s: 'lin' }, { t: 6, v: 0, s: 'lin' }] };
    function tlCode() { return G.toCode({ kind: 't', loop: tl.loop, points: tl.pts.slice().sort(function (a, b) { return a.t - b.t; }) }); }
    var tlTa = codeBox('tl', function () { return tlTa.value; }, function (code) { var m = G.parseCode(code); if (m.kind !== 't') throw new Error('Hier nur Zeitleisten (t;…).'); tl.loop = m.loop; tl.pts = m.points; renderTl(false); });
    function renderTl(syncCode) {
        var body = $('tlrows'); if (!body) return;
        body.textContent = '';
        tl.pts.forEach(function (p, i) {
            var tr = el('tr');
            var t = el('input', { type: 'number', min: '0', max: '600', step: '0.1', value: String(p.t), 'aria-label': 'Zeit ' + (i + 1) });
            var v = el('input', { type: 'number', min: '0', max: '100', step: '1', value: String(p.v), 'aria-label': 'Stärke ' + (i + 1) });
            var s = el('select', { 'aria-label': 'Übergang ' + (i + 1) });
            [['lin', 'linear'], ['ease', 'weich'], ['step', 'Stufe']].forEach(function (o) { var op = el('option', { value: o[0] }, o[1]); if (o[0] === p.s) op.selected = true; s.appendChild(op); });
            var x = el('button', { type: 'button', class: 'btn btn-sm', 'aria-label': 'Punkt ' + (i + 1) + ' entfernen' }, '✕');
            var upd = function () { p.t = Math.max(0, Math.min(600, parseFloat(t.value) || 0)); p.v = Math.max(0, Math.min(100, parseInt(v.value, 10) || 0)); p.s = s.value; if (tlTa) tlTa.value = tlCode(); };
            t.addEventListener('change', upd); v.addEventListener('change', upd); s.addEventListener('change', upd);
            x.addEventListener('click', function () { if (tl.pts.length > 2) { tl.pts.splice(i, 1); renderTl(true); } });
            [t, v, s, x].forEach(function (n) { var td = el('td'); td.appendChild(n); tr.appendChild(td); });
            body.appendChild(tr);
        });
        var lp = $('tlloop'); if (lp) lp.checked = tl.loop;
        if (syncCode !== false && tlTa) tlTa.value = tlCode();
    }
    on('tladd', 'click', function () { if (tl.pts.length >= 60) return; var last = tl.pts[tl.pts.length - 1]; tl.pts.push({ t: Math.min(600, Math.round((last.t + 2) * 10) / 10), v: 50, s: 'lin' }); renderTl(true); });
    on('tlloop', 'change', function (ev) { tl.loop = ev.target.checked; if (tlTa) tlTa.value = tlCode(); });
    renderTl(true);

    function mxCode() { var a = $('mxa'), b = $('mxb'), m = $('mxmode'), alt = $('mxalt'); return 'm;' + (m ? m.value : 'mul') + ';' + (a ? a.value : 'welle') + ';' + (b ? b.value : 'puls') + ';' + Math.max(1, Math.min(60, parseInt(alt && alt.value, 10) || 5)); }
    if ($('mxa')) { var mb = $('mxb'); if (mb && mb.options.length > 1) mb.selectedIndex = 1; }
    codeBox('mx', mxCode, function () {});

    // ------------------------------------------------------------------ Editor (Zeichenfläche + Tastatur)
    var cv = $('canvas');
    if (cv) (function () {
        var ctx = cv.getContext('2d'), ed = { len: 10, loop: true, pts: [{ t: 0, v: 0, s: 'lin' }, { t: 5, v: 70, s: 'ease' }, { t: 10, v: 0, s: 'lin' }], sel: 1 }, drag = -1;
        var ta = $('edcode'), selEl = $('edsel'), lenIn = $('edlen'), shapeIn = $('edshape'), loopIn = $('edloop');
        var PAD = 24;
        function code() { return G.toCode({ kind: 't', loop: ed.loop, points: ed.pts }); }
        function x2t(x) { return Math.max(0, Math.min(ed.len, (x - PAD) / (cv.width - 2 * PAD) * ed.len)); }
        function y2v(y) { return Math.max(0, Math.min(100, Math.round((1 - (y - PAD) / (cv.height - 2 * PAD)) * 100))); }
        function t2x(t) { return PAD + t / ed.len * (cv.width - 2 * PAD); }
        function v2y(v) { return PAD + (1 - v / 100) * (cv.height - 2 * PAD); }
        function pos(ev) { var r = cv.getBoundingClientRect(); return { x: (ev.clientX - r.left) * cv.width / r.width, y: (ev.clientY - r.top) * cv.height / r.height }; }
        function near(p) { var best = -1, bd = 18 * 18; ed.pts.forEach(function (q, i) { var dx = t2x(q.t) - p.x, dy = v2y(q.v) - p.y, d = dx * dx + dy * dy; if (d < bd) { bd = d; best = i; } }); return best; }
        function norm() {
            ed.pts.sort(function (a, b) { return a.t - b.t; });
            ed.pts.forEach(function (p) { p.t = Math.round(p.t * 10) / 10; });
            ed.pts = ed.pts.filter(function (p, i, a) { return i === 0 || p.t > a[i - 1].t; }).slice(0, 60);
            if (ed.sel >= ed.pts.length) ed.sel = ed.pts.length - 1;
        }
        function draw(sync) {
            var w = cv.width, h = cv.height;
            ctx.fillStyle = '#0b121b'; ctx.fillRect(0, 0, w, h);
            ctx.strokeStyle = 'rgba(134,150,171,0.35)'; ctx.lineWidth = 1;
            for (var g = 0; g <= 4; g++) { var y = v2y(g * 25); ctx.beginPath(); ctx.moveTo(PAD, y); ctx.lineTo(w - PAD, y); ctx.stroke(); }
            if (ed.pts.length >= 2) {
                var m = { kind: 't', loop: false, points: ed.pts };
                ctx.strokeStyle = '#ff8a8a'; ctx.lineWidth = 3; ctx.beginPath();
                for (var x = PAD; x <= w - PAD; x += 2) { var v = G.timelineAt(m, x2t(x)) * 100; if (x === PAD) ctx.moveTo(x, v2y(v)); else ctx.lineTo(x, v2y(v)); }
                ctx.stroke();
            }
            ed.pts.forEach(function (p, i) { ctx.fillStyle = i === ed.sel ? '#f3c262' : '#e2e8f0'; ctx.beginPath(); ctx.arc(t2x(p.t), v2y(p.v), i === ed.sel ? 8 : 6, 0, 2 * Math.PI); ctx.fill(); });
            var s = ed.pts[ed.sel];
            if (selEl) selEl.textContent = s ? 'Punkt ' + (ed.sel + 1) + ' von ' + ed.pts.length + ': ' + s.t + ' s, ' + s.v + ' %' : '';
            if (shapeIn && s) shapeIn.value = s.s;
            if (sync !== false && ta) ta.value = ed.pts.length >= 2 ? code() : '';
        }
        cv.addEventListener('pointerdown', function (ev) {
            var p = pos(ev), i = near(p);
            if (i < 0) { if (ed.pts.length >= 60) return; ed.pts.push({ t: x2t(p.x), v: y2v(p.y), s: 'lin' }); norm(); i = near(p); }
            ed.sel = i; drag = i; try { cv.setPointerCapture(ev.pointerId); } catch (e) { /* leer */ } draw();
        });
        cv.addEventListener('pointermove', function (ev) { if (drag < 0) return; var p = pos(ev), q = ed.pts[drag]; q.v = y2v(p.y); q.t = x2t(p.x); var keep = q; norm(); ed.sel = drag = ed.pts.indexOf(keep); draw(); });
        cv.addEventListener('pointerup', function () { drag = -1; });
        cv.addEventListener('dblclick', function (ev) { var i = near(pos(ev)); if (i >= 0 && ed.pts.length > 2) { ed.pts.splice(i, 1); norm(); draw(); } });
        cv.addEventListener('keydown', function (ev) {
            var s = ed.pts[ed.sel], k = ev.key, used = true;
            if (!s) return;
            if (k === 'ArrowLeft' && ev.shiftKey) s.t = Math.max(0, s.t - 0.1);
            else if (k === 'ArrowRight' && ev.shiftKey) s.t = Math.min(ed.len, s.t + 0.1);
            else if (k === 'ArrowLeft') ed.sel = Math.max(0, ed.sel - 1);
            else if (k === 'ArrowRight') ed.sel = Math.min(ed.pts.length - 1, ed.sel + 1);
            else if (k === 'ArrowUp') s.v = Math.min(100, s.v + 5);
            else if (k === 'ArrowDown') s.v = Math.max(0, s.v - 5);
            else if ((k === 'Delete' || k === 'Backspace') && ed.pts.length > 2) ed.pts.splice(ed.sel, 1);
            else if (k === 'Insert' || k === '+') { if (ed.pts.length < 60) { ed.pts.push({ t: Math.min(ed.len, s.t + 0.5), v: s.v, s: 'lin' }); } }
            else used = false;
            if (used) { ev.preventDefault(); var keep = ed.pts[ed.sel]; norm(); if (keep) ed.sel = Math.max(0, ed.pts.indexOf(keep)); draw(); }
        });
        if (shapeIn) shapeIn.addEventListener('change', function () { var s = ed.pts[ed.sel]; if (s) { s.s = shapeIn.value; draw(); } });
        if (loopIn) loopIn.addEventListener('change', function () { ed.loop = loopIn.checked; draw(); });
        if (lenIn) lenIn.addEventListener('change', function () {
            var n = Math.max(1, Math.min(600, parseInt(lenIn.value, 10) || 10)), f = n / ed.len; lenIn.value = String(n);
            ed.pts.forEach(function (p) { p.t = Math.min(n, p.t * f); }); ed.len = n; norm(); draw();
        });
        on('gen', 'click', function (ev) {
            var kind = ev.currentTarget.getAttribute('data-gen'), L = ed.len, P = [], i;
            if (kind === 'sine') for (i = 0; i <= 40; i++) P.push({ t: L * i / 40, v: Math.round(50 - 40 * Math.cos(2 * Math.PI * i / 10)), s: 'lin' });
            else if (kind === 'ramp') P = [{ t: 0, v: 0, s: 'lin' }, { t: L, v: 100, s: 'lin' }];
            else if (kind === 'pulse') for (i = 0; i < Math.min(29, L * 2); i++) P.push({ t: i * 0.5, v: i % 2 ? 10 : 100, s: 'step' });
            else if (kind === 'stairs') for (i = 0; i < 5; i++) P.push({ t: L * i / 5, v: 20 + i * 20, s: 'step' });
            else P = [{ t: 0, v: 0, s: 'lin' }, { t: L, v: 0, s: 'lin' }];
            if (P[P.length - 1].t < L) P.push({ t: L, v: P[P.length - 1].v, s: 'lin' });
            ed.pts = P; ed.sel = 0; norm(); draw();
        });
        codeBox('ed', function () { return ta.value; }, function (c) {
            var m = G.parseCode(c); if (m.kind !== 't') throw new Error('Hier nur Zeitleisten (t;…).');
            ed.pts = m.points; ed.loop = m.loop; ed.len = Math.max(1, Math.ceil(m.points[m.points.length - 1].t)); ed.sel = 0;
            if (lenIn) lenIn.value = String(ed.len); if (loopIn) loopIn.checked = ed.loop; draw(false);
        });
        draw();
    }());

    // ------------------------------------------------------------------ Extras: Funscript + Aufnahme
    var fp = new G.FunPlayer(drv), fsData = null, fsInfo = $('fsinfo'), fsProg = $('fsprog');
    fp.on('progress', function (x) { if (fsProg) fsProg.value = x; });
    fp.on('stop', function () { if (fsProg) fsProg.value = 0; });
    fp.on('blocked', function (why) { say(why); });
    on('fsfile', 'change', function (ev) {
        fp.stop(false); fsData = null;
        readFile(ev.target, 20 * 1024 * 1024).then(function (txt) {
            fsData = G.parseFunscript(txt);
            var s = Math.round(fsData.dur / 1000);
            if (fsInfo) fsInfo.textContent = fsData.actions.length + ' Bewegungen · ' + Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2) + ' min';
        }).catch(function (e) { if (fsInfo) fsInfo.textContent = e.message; });
    });
    on('fsplay', 'click', function () {
        if (!fsData) { if (fsInfo) fsInfo.textContent = 'Erst eine .funscript-Datei wählen.'; return; }
        var lp = $('fsloop'), vb = $('fsvibe');
        fp.play(fsData, { src: S, speed: num('fsspeed', 100) / 100, offset: num('fsoff', 0), loop: !!(lp && lp.checked), vibe: !!(vb && vb.checked) });
    });
    on('fsstop', 'click', function () { fp.stop(false); });

    var rec = new G.Recorder(), recT = null, rcIn = $('rclevel'), rcMsg = $('rcmsg') || el('p');
    var rcSend = throttle(function (v) { drv.level(S, v).then(function (r) { if (!r.ok) say(r.why); }); }, 100);
    if (rcIn) rcIn.addEventListener('input', function () { var v = parseInt(rcIn.value, 10) / 100; rcSend(v); rec.add(v); });
    function recStop() { if (recT) { clearInterval(recT); recT = null; } rec.on = false; }
    drv.onHalt(function () { recStop(); if (rcIn) { rcIn.value = '0'; var o = $('rclevelout'); if (o) o.textContent = '0 %'; } });
    on('rcstart', 'click', function () { rec.begin(); rec.add(rcIn ? parseInt(rcIn.value, 10) / 100 : 0); recT = setInterval(function () { rec.add(rcIn ? parseInt(rcIn.value, 10) / 100 : 0); if (!rec.on) recStop(); }, 100); rcMsg.textContent = '⏺ Aufnahme läuft …'; });
    on('rcend', 'click', function () {
        if (!recT && !rec.samples.length) return;
        recStop();
        try { var c = rec.toCode(false), ta = $('rccode'); if (ta) ta.value = c; rcMsg.textContent = 'Aufnahme als Muster übernommen.'; } catch (e) { rcMsg.textContent = e.message; }
    });
    var rcTa = $('rccode'); if (rcTa) codeBox('rc', function () { return rcTa.value; }, function (c) { G.parseCode(c); });

    // ------------------------------------------------------------------ Kreativ: Packs + Geräte-Liste
    var pkMsg = $('pkmsg') || el('p');
    on('pkexport', 'click', function () {
        if (!own.length) { pkMsg.textContent = 'Keine eigenen Muster – erst den Tresor unten entsperren.'; return; }
        var nm = $('pkname'), list = own.filter(function (o) { try { var m = G.parseCode(o.code); return m.kind === 't' || (!/^p/.test(m.a) && !/^p/.test(m.b)); } catch (e) { return false; } });
        download('ghostnode-muster-pack.json', G.packMake(nm ? nm.value : 'Pack', list));
        pkMsg.textContent = list.length + ' Muster exportiert' + (list.length < own.length ? ' (Mixer mit eigenen Mustern bleiben draußen).' : '.');
    });
    on('pkfile', 'change', function (ev) {
        readFile(ev.target, 512 * 1024).then(function (txt) {
            var p = G.packRead(txt), added = 0, res = '';
            p.patterns.forEach(function (x) { var d = { kind: 'toys', item: x }; document.dispatchEvent(new CustomEvent('g18v:add', { detail: d })); res = d.result; if (d.result === 'added') added++; });
            pkMsg.textContent = added ? added + ' Muster ins Tresor-Formular übernommen – unten „Verschlüsselt speichern“ drücken.' + (p.skipped ? ' ' + p.skipped + ' ungültige übersprungen.' : '')
                : (res === 'locked' ? 'Erst den Tresor unten entsperren.' : res === 'missing' ? 'Für den Tresor die Einwilligung „Labor“ geben.' : 'Keine gültigen Muster im Pack.');
        }).catch(function (e) { pkMsg.textContent = e.message; });
        ev.target.value = '';
    });
    function renderCompat() {
        var body = $('compat'); if (!body) return;
        var names = Object.keys(seen);
        body.textContent = '';
        if (!names.length) { var tr0 = el('tr'), td0 = el('td', { colspan: '5' }, 'Noch keine.'); tr0.appendChild(td0); body.appendChild(tr0); return; }
        names.forEach(function (n) {
            var d = seen[n], tr = el('tr');
            [d.name, d.scalars.map(function (s) { return s.type; }).join(', ') || '–', d.linear.length ? '✔' : '–', d.rotate.length ? '✔' : '–', d.sensors.map(function (s) { return s.type; }).join(', ') || '–']
                .forEach(function (x) { tr.appendChild(el('td', {}, x)); });
            body.appendChild(tr);
        });
    }
    on('compatexport', 'click', function () {
        download('ghostnode-geraete-liste.json', { kind: 'ghostnode-g18-devices', v: 1, devices: Object.keys(seen).map(function (n) { var d = seen[n];
            return { name: d.name, scalar: d.scalars.map(function (s) { return { type: s.type, steps: s.steps }; }), linear: d.linear.length, rotate: d.rotate.length, sensors: d.sensors.map(function (s) { return s.type; }) }; }) });
    });

    renderState(); renderMax(); renderDevices();
}());
