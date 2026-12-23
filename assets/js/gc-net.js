'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity – Gemeinsames Netzwerk (inc/views/gc/network.php; Server: inc/modules/gcnetwork.php). Nur DOM mit textContent, keine Inline-Skripte.
// Eigene einfache Kräfte-Rechnung (alle stoßen sich ab, Linien ziehen zusammen, leichter Zug zur Mitte), 300 Schritte, dann fest.
(function () {
    var app = window.GcApp, graph = document.getElementById('gnGraph'), list = document.getElementById('gnList');
    if (!app || !graph || !list) return;
    var el = app.el;
    var box = document.getElementById('gnOn'), state = document.getElementById('gnState'), note = document.getElementById('gnNote');
    var NS = 'http://www.w3.org/2000/svg', STEPS = 300;
    var still = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: true };
    var nodes = [], links = [], byId = {}, svg = null, frame = 0, preview = box.hasAttribute('data-preview'), picked = null;

    function hint(on) {
        state.textContent = on ? 'Eingeschaltet: Du machst mit.'
            : 'Ausgeschaltet: Du siehst das Netz trotzdem, aber deine Verbindungen und Clubs erscheinen bei anderen nicht. Zum Mitmachen das Kästchen oben ankreuzen.';
    }

    // ---------- Rechnung (Koordinaten im Einheitskreis, unabhängig von der Bildgröße) ----------
    function step(k, t) {
        var i, j, a, b, dx, dy, d, f;
        for (i = 0; i < nodes.length; i++) { a = nodes[i]; a.vx = -a.x * k * 1.5; a.vy = -a.y * k * 1.5; }
        for (i = 0; i < nodes.length; i++) for (j = i + 1; j < nodes.length; j++) {
            a = nodes[i]; b = nodes[j]; dx = a.x - b.x; dy = a.y - b.y; d = dx * dx + dy * dy || 1e-6; f = k * k / d;
            a.vx += dx * f; a.vy += dy * f; b.vx -= dx * f; b.vy -= dy * f;
        }
        links.forEach(function (l) {
            dx = l.a.x - l.b.x; dy = l.a.y - l.b.y; d = Math.sqrt(dx * dx + dy * dy); f = d / k / Math.max(1, Math.sqrt(Math.min(l.a.deg, l.b.deg)));
            l.a.vx -= dx * f; l.a.vy -= dy * f; l.b.vx += dx * f; l.b.vy += dy * f;
        });
        nodes.forEach(function (n) {
            d = Math.sqrt(n.vx * n.vx + n.vy * n.vy) || 1e-6; f = Math.min(d, t) / d;
            n.x += n.vx * f; n.y += n.vy * f;
        });
    }
    function solve(from, to) {
        var k = Math.sqrt(3 / Math.max(1, nodes.length));
        for (var s = from; s < to; s++) step(k, 0.1 * (1 - s / STEPS) + 0.002);
    }

    // ---------- Bild ----------
    function s(tag, attrs) { var n = document.createElementNS(NS, tag); Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); }); return n; }
    function short(name) { var c = Array.from(name); return c.length > 18 ? c.slice(0, 17).join('') + '…' : name; }   // zählt Zeichen, teilt kein Emoji
    function place() {
        if (!svg) return;
        var w = graph.clientWidth || 300, h = graph.clientHeight || 300, mx = 0, my = 0, pad = 34, side = Math.min(70, w / 6);
        nodes.forEach(function (n) { mx = Math.max(mx, Math.abs(n.x)); my = Math.max(my, Math.abs(n.y)); });
        var fx = (w / 2 - side) / (mx || 1), fy = (h / 2 - pad) / (my || 1);
        svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);   // 1 Einheit = 1 Pixel, Namen bleiben 12px groß
        nodes.forEach(function (n) { n.px = w / 2 + n.x * fx; n.py = h / 2 + n.y * fy; n.g.setAttribute('transform', 'translate(' + n.px.toFixed(1) + ',' + n.py.toFixed(1) + ')'); });
        links.forEach(function (l) { l.line.setAttribute('x1', l.a.px.toFixed(1)); l.line.setAttribute('y1', l.a.py.toFixed(1)); l.line.setAttribute('x2', l.b.px.toFixed(1)); l.line.setAttribute('y2', l.b.py.toFixed(1)); });
    }
    function draw() {
        graph.textContent = ''; svg = null;
        window.cancelAnimationFrame(frame);
        if (!nodes.length) return;
        svg = s('svg', { focusable: 'false', 'data-no-i18n': '' });   // Namen nie übersetzen
        links.forEach(function (l) { l.line = svg.appendChild(s('line')); });
        var few = nodes.length <= (window.innerWidth > 600 ? 30 : 15);
        nodes.forEach(function (n) {
            n.g = svg.appendChild(s('g', { 'class': 'gn-node' }));
            n.g.appendChild(s('circle', { r: nodes.length > 80 ? 5 : 8 }));
            var t = s('text', { y: -13 }); t.textContent = short(n.name); if (!few) t.setAttribute('class', 'gn-extra');
            n.g.appendChild(t);
            var tip = s('title'); tip.textContent = n.name; n.g.appendChild(tip);
        });
        graph.appendChild(svg);
        if (still.matches || nodes.length > 80) { solve(0, STEPS); place(); return; }   // große Netze sofort fest: sonst ruckelt es auf langsamen Geräten mehrere Sekunden
        var done = 0;
        (function tick() {
            solve(done, done + 5); done += 5; place();
            if (done < STEPS) frame = window.requestAnimationFrame(tick);
        })();
    }
    function pick(n, button) {
        if (picked) picked.setAttribute('aria-pressed', 'false');
        var on = button !== picked;
        picked = on ? button : null;
        if (!svg) return;
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        svg.classList.toggle('gn-pick', on);
        nodes.forEach(function (x) { x.g.classList.toggle('gn-hit', on && (x === n || n.near.indexOf(x) >= 0)); x.g.classList.toggle('gn-self', on && x === n); });
        links.forEach(function (l) { l.line.classList.toggle('gn-hit', on && (l.a === n || l.b === n)); });
    }

    // ---------- Liste (die Bedienung) ----------
    function who(n) {
        var a = el('a', 'gn-who', n.name); a.href = 'community.php?v=profile&id=' + encodeURIComponent(n.id);
        a.setAttribute('data-no-i18n', '');
        return a;
    }
    function names(all) { var p = el('p', 'muted', all.join(', ')); p.setAttribute('data-no-i18n', ''); return p; }
    function renderList(r) {
        list.textContent = ''; list.setAttribute('aria-busy', 'false'); picked = null;
        if (!nodes.length) { list.appendChild(el('p', 'muted', 'Noch keine Freunde. Freunde sind Leute, denen du folgst und die dir folgen.')); return; }
        var wrap = el('div', 'gn-scroll'), ul = el('ul', 'gn-items');
        nodes.forEach(function (n, i) {
            var li = el('li'), head = el('div', 'gn-head');
            var link = head.appendChild(who(n));
            if (n.near.length) {
                var b = el('button', 'btn gn-show', 'Im Netz zeigen'); b.type = 'button'; b.setAttribute('aria-pressed', 'false');
                link.id = 'gn-n' + i; b.id = 'gn-b' + i; b.setAttribute('aria-labelledby', b.id + ' ' + link.id);   // „Im Netz zeigen Anna“, Text bleibt übersetzbar
                b.addEventListener('click', function () { pick(n, b); });
                head.appendChild(b);
            }
            li.appendChild(head);
            if (n.near.length) {
                var d = el('details');
                d.appendChild(el('summary', '', 'Gemeinsame Freunde: ' + n.near.length));
                d.appendChild(names(n.near.map(function (x) { return x.name; }).sort(function (a, b) { return a.localeCompare(b, 'de'); })));
                li.appendChild(d);
            } else li.appendChild(el('p', 'muted', 'Keine sichtbaren Verbindungen'));
            ul.appendChild(li);
        });
        wrap.appendChild(ul);
        if ((r.clubs || []).length) {
            var sec = el('div', 'gn-clubs'), cl = el('ul', 'gn-items');
            sec.appendChild(el('h4', '', 'Gemeinsame Clubs'));
            r.clubs.forEach(function (c) {
                var li = el('li'); li.appendChild(el('b', '', c.name)).setAttribute('data-no-i18n', '');
                li.appendChild(names(c.members.map(function (id) { return byId[id] ? byId[id].name : ''; }).filter(Boolean)));
                cl.appendChild(li);
            });
            sec.appendChild(cl); wrap.appendChild(sec);
        }
        list.appendChild(wrap);
    }

    function apply(r) {
        byId = {};
        nodes = (r.nodes || []).map(function (n, i) {
            var w = i * 2.39996, rad = Math.sqrt((i + 0.5) / r.nodes.length);   // gleichmäßige Startlage, ohne Zufall
            var x = { id: n.id, name: n.name || 'Unbekannt', x: Math.cos(w) * rad, y: Math.sin(w) * rad, deg: 0, near: [] };
            byId[x.id] = x; return x;
        });
        links = [];
        (r.edges || []).forEach(function (e) {
            var a = byId[e[0]], b = byId[e[1]];
            if (!a || !b) return;
            links.push({ a: a, b: b }); a.deg++; b.deg++; a.near.push(b); b.near.push(a);
        });
        box.checked = !!r.on; box.disabled = preview && !box.checked; hint(!!r.on);
        note.hidden = !r.capped; note.textContent = r.capped ? 'Du hast sehr viele Freunde: Angezeigt werden die ersten 200 nach Name.' : '';
        draw();
        renderList(r);
    }
    // Das Netz lässt sich nicht laden (z. B. Mengenbremse): Der Schalter muss trotzdem stimmen und bedienbar sein – widerrufen geht immer.
    function fail(e) {
        list.textContent = ''; list.setAttribute('aria-busy', 'false'); list.appendChild(el('p', 'gc-err', '' + e.message));
        return app.api('priv_get', {}).then(function (r) { box.checked = !!r.privacy.net_on; box.disabled = preview && !box.checked; hint(box.checked); }).catch(function () { /* bleibt gesperrt, ohne Behauptung über den Stand */ });
    }

    document.getElementById('gnForm').addEventListener('submit', function (e) { e.preventDefault(); });
    box.addEventListener('change', function () {
        var want = box.checked;
        box.disabled = true;
        app.api('priv_set', { k: 'net_on', v: want ? '1' : '0' })
            .then(function (r) { box.checked = !!r.privacy.net_on; hint(box.checked); })
            .catch(function (e) { box.checked = !want; app.say('' + e.message); })
            .then(function () { box.disabled = preview && !box.checked; if (!document.activeElement || document.activeElement === document.body) box.focus(); });   // nur zurückholen, wenn niemand weitergegangen ist
    });
    var timer = 0;
    window.addEventListener('resize', function () { window.clearTimeout(timer); timer = window.setTimeout(place, 150); });
    app.api('net_get', {}).then(apply).catch(fail);
})();
