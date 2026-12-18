/* SPDX-License-Identifier: AGPL-3.0-only */
/* 🎮 GhostGames – interaktive Spielkarte (gamehub.php?map=…). Eigene Umsetzung; zeichnet mit Leaflet 1.9.4 (BSD-2-Clause, assets/vendor/leaflet-1.9.4/).
 * Studiert (nur Ideen): Leaflet-Dokumentation zu CRS.Simple und ImageOverlay.
 * Regeln: keine Inline-Skripte, Nutzertexte nur über textContent (nie innerHTML), Liste unter der Karte ist die gleichwertige Alternative,
 * ohne Leaflet bleiben Liste, Filter und Fortschritt trotzdem nutzbar. Gäste: Fortschritt nur in localStorage (alles in try/catch). */
(function () {
    'use strict';
    var dataEl = document.getElementById('gh-map-data');
    if (!dataEl) return;
    var D;
    try { D = JSON.parse(dataEl.textContent || ''); } catch (e) { return; }
    if (!D || !D.markers || !D.cats) return;
    document.documentElement.classList.add('gh-js');

    var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var coarse = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);
    var $ = function (id) { return document.getElementById(id); };
    var live = $('gh-live');
    function say(msg) { if (live) live.textContent = msg; }

    // ---------- Zustand ----------
    var cats = {}; D.cats.forEach(function (c) { cats[c.id] = c; });
    var found = {};
    var LS = 'gh-map-found-' + D.id;
    function lsRead() {
        try { var a = JSON.parse(window.localStorage.getItem(LS) || '[]'); return Array.isArray(a) ? a : []; } catch (e) { return []; }
    }
    function lsWrite() {
        try { window.localStorage.setItem(LS, JSON.stringify(Object.keys(found).map(Number).filter(function (n) { return n > 0; }).slice(0, 5000))); } catch (e) { /* privates Fenster o. Ä. – dann gilt der Fortschritt nur bis zum Neuladen */ }
    }
    var valid = {}; D.markers.forEach(function (m) { valid[m.id] = true; });
    (D.user ? D.found : lsRead()).forEach(function (n) { n = Number(n); if (valid[n]) found[n] = true; });

    var rows = {}, cbs = {};
    Array.prototype.forEach.call(document.querySelectorAll('tr[data-id]'), function (tr) { rows[tr.getAttribute('data-id')] = tr; var cb = tr.querySelector('input.gh-fchk'); if (cb) cbs[tr.getAttribute('data-id')] = cb; });
    var search = $('gh-ms'), hideF = $('gh-hf'), showS = $('gh-sp');
    var catBoxes = Array.prototype.slice.call(document.querySelectorAll('input.gh-cf'));

    // ---------- Karte (Leaflet, nur wenn geladen) ----------
    var map = null, group = null, layers = {}, tmp = null;
    var S = coarse ? 44 : 32;
    var hasL = typeof window.L !== 'undefined' && D.w > 0 && D.h > 0 && $('gh-map');
    function pinIcon(m) {
        var c = cats[m.cat] || { color: '#3aa0ff', icon: '📍' };
        var el = document.createElement('div');
        el.className = 'gh-pin';
        el.style.width = el.style.height = S + 'px';
        el.style.setProperty('--c', c.color);
        var s = document.createElement('span'); s.textContent = c.icon; s.setAttribute('aria-hidden', 'true'); el.appendChild(s);
        return window.L.divIcon({ html: el, className: 'gh-pin-wrap', iconSize: [S, S], iconAnchor: [S / 2, S / 2], popupAnchor: [0, -S / 2] });
    }
    function popupFor(m) {
        var c = cats[m.cat] || { name: '', icon: '' };
        var box = document.createElement('div'); box.className = 'gh-pop';
        var h = document.createElement('h3'); h.textContent = m.t; box.appendChild(h);
        var k = document.createElement('p'); k.className = 'gh-pop-cat'; k.textContent = c.icon + ' ' + c.name + (m.s ? ' · Spoiler' : ''); box.appendChild(k);
        if (m.d) { var d = document.createElement('p'); d.className = 'gh-pop-body'; d.textContent = m.d; box.appendChild(d); }
        var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm';
        function lab() { b.textContent = found[m.id] ? '✔ Gefunden – zurücknehmen' : '☐ Als gefunden markieren'; b.setAttribute('aria-pressed', found[m.id] ? 'true' : 'false'); }
        lab();
        b.addEventListener('click', function () { toggle(m.id, !found[m.id]); lab(); });
        box.appendChild(b);
        return box;
    }
    if (hasL) {
        try {
            var L = window.L;
            map = L.map('gh-map', { crs: L.CRS.Simple, minZoom: -6, maxZoom: 4, zoomSnap: 0.25, zoomDelta: 0.5, keyboard: true, attributionControl: true,
                zoomAnimation: !reduce, fadeAnimation: !reduce, markerZoomAnimation: !reduce, inertia: !reduce });
            var bounds = [[0, 0], [D.h, D.w]];
            var ov = L.imageOverlay(D.img, bounds, { alt: D.name, interactive: false }).addTo(map);
            ov.on('error', function () { say('Das Kartenbild konnte nicht geladen werden. Die Liste unten enthält alle Marker.'); });
            map.fitBounds(bounds);
            map.setMinZoom(map.getZoom() - 1);
            map.setMaxBounds(L.latLngBounds(bounds).pad(0.3));
            map.attributionControl.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener noreferrer">Leaflet</a>');
            group = L.layerGroup().addTo(map);
            D.markers.forEach(function (m) {
                var lm = L.marker([D.h - m.y, m.x], { icon: pinIcon(m), title: m.t, alt: m.t, keyboard: true, riseOnHover: true });
                lm.bindPopup(function () { return popupFor(m); }, { maxWidth: 300, autoPanPadding: [20, 20] });
                layers[m.id] = lm;
            });
            var mapEl = $('gh-map');
            mapEl.setAttribute('role', 'region');
            mapEl.setAttribute('aria-label', 'Interaktive Karte ' + D.name + ' – dieselben Marker stehen als Liste unter der Karte');
            map.on('click', function (e) {
                var pick = $('mk-pick'); if (!pick || !pick.checked) return;
                setPos(Math.round(e.latlng.lng), Math.round(D.h - e.latlng.lat));
            });
        } catch (err) { map = null; say('Die Karte konnte nicht gestartet werden – bitte die Liste unten benutzen.'); }
    }
    function clamp(v, max) { return Math.max(0, Math.min(max, v)); }
    function setPos(x, y) {
        x = clamp(x, D.w); y = clamp(y, D.h);
        var ix = $('mk-x'), iy = $('mk-y');
        if (ix) ix.value = x; if (iy) iy.value = y;
        showTmp(x, y);
        say('Position gesetzt: x ' + x + ', y ' + y);
    }
    function showTmp(x, y) {
        if (!map || !window.L) return;
        if (tmp) { tmp.setLatLng([D.h - y, x]); return; }
        tmp = window.L.circleMarker([D.h - y, x], { radius: 10, weight: 3, color: '#ffffff', fillColor: '#f3c262', fillOpacity: 0.9, interactive: false }).addTo(map);
    }
    ['mk-x', 'mk-y'].forEach(function (id) {
        var el = $(id); if (!el) return;
        el.addEventListener('change', function () {
            var x = parseFloat(($('mk-x') || {}).value), y = parseFloat(($('mk-y') || {}).value);
            if (isFinite(x) && isFinite(y)) showTmp(clamp(Math.round(x), D.w), clamp(Math.round(y), D.h));
        });
    });

    // ---------- Fortschritt ----------
    function counts() {
        var o = { total: 0, found: 0, cats: {} };
        D.markers.forEach(function (m) {
            var c = o.cats[m.cat] || (o.cats[m.cat] = [0, 0]);
            o.total++; c[0]++;
            if (found[m.id]) { o.found++; c[1]++; }
        });
        return o;
    }
    function bar(el, f, t) { if (!el) return; el.max = Math.max(1, t); el.value = f; }
    function paintProgress() {
        var o = counts();
        var tot = $('gh-ptot'); if (tot) tot.textContent = o.found + ' / ' + o.total;
        bar($('gh-pbar'), o.found, o.total);
        var pct = $('gh-ppct'); if (pct) pct.textContent = o.total ? Math.round(100 * o.found / o.total) + ' %' : '–';
        Array.prototype.forEach.call(document.querySelectorAll('[data-pc]'), function (li) {
            var c = o.cats[li.getAttribute('data-pc')] || [0, 0];
            bar(li.querySelector('progress'), c[1], c[0]);
            var n = li.querySelector('.gh-pn'); if (n) n.textContent = c[1] + ' / ' + c[0];
        });
    }

    // ---------- Filter ----------
    function norm(s) { return String(s || '').toLowerCase(); }
    function textOf(m) { return norm(m.t + ' ' + m.d + ' ' + ((cats[m.cat] || {}).name || '')); }
    var texts = {}; D.markers.forEach(function (m) { texts[m.id] = textOf(m); });
    function apply() {
        var q = norm(search ? search.value : '').trim(), hf = !!(hideF && hideF.checked), sp = !!(showS && showS.checked);
        var on = {}; catBoxes.forEach(function (cb) { if (cb.checked) on[cb.value] = true; });
        var shownList = 0, shownMap = 0;
        D.markers.forEach(function (m) {
            var base = on[m.cat] && (!hf || !found[m.id]) && (!q || texts[m.id].indexOf(q) !== -1);
            var r = rows[m.id]; if (r) { r.hidden = !base; if (base) shownList++; }
            if (layers[m.id] && group) {
                var vis = base && (sp || !m.s);
                if (vis) { if (!group.hasLayer(layers[m.id])) group.addLayer(layers[m.id]); shownMap++; }
                else if (group.hasLayer(layers[m.id])) group.removeLayer(layers[m.id]);
            }
            if (r) { r.classList.toggle('is-found', !!found[m.id]); var d = r.querySelector('details.gh-spoil'); if (d && sp && base) d.open = true; }
            var cb = cbs[m.id]; if (cb) cb.checked = !!found[m.id];
            var el = layers[m.id] && layers[m.id].getElement ? layers[m.id].getElement() : null; if (el) el.classList.toggle('is-found', !!found[m.id]);
        });
        var c = $('gh-count'); if (c) c.textContent = shownList + ' von ' + D.markers.length + ' Markern in der Liste' + (map ? ', ' + shownMap + ' auf der Karte' : '');
    }

    // ---------- Abhaken ----------
    function toggle(id, on) {
        var was = !!found[id];
        if (on) found[id] = true; else delete found[id];
        paintProgress(); apply();
        if (!D.user) { lsWrite(); return; }
        var fd = new FormData();
        fd.append('action', 'map_found'); fd.append('ajax', '1'); fd.append('m', String(id)); fd.append('on', on ? '1' : '0'); fd.append('_t', D.token);
        var meta = document.querySelector('meta[name="csrf-token"]'); var hdr = { Accept: 'application/json' };
        if (meta) { hdr['X-CSRF-Token'] = meta.content; fd.append('_csrf', meta.content); }
        fetch(D.post, { method: 'POST', body: fd, credentials: 'same-origin', headers: hdr })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok && j && j.ok, j: j || {} }; }); })
            .then(function (x) { if (!x.ok) throw new Error(x.j.error || 'Fehler'); })
            .catch(function (e) {
                if (was) found[id] = true; else delete found[id];
                paintProgress(); apply();
                say('Konnte nicht gespeichert werden: ' + (e && e.message ? e.message : 'Fehler') + '. Bitte die Seite neu laden.');
            });
    }
    Object.keys(cbs).forEach(function (id) { cbs[id].addEventListener('change', function () { toggle(Number(id), cbs[id].checked); }); });
    [search, hideF, showS].forEach(function (el) { if (el) el.addEventListener(el === search ? 'input' : 'change', apply); });
    catBoxes.forEach(function (cb) { cb.addEventListener('change', apply); });

    document.addEventListener('click', function (e) {
        var t = e.target.closest ? e.target.closest('[data-act]') : null;
        if (!t) return;
        var a = t.getAttribute('data-act');
        if (a === 'cats-all' || a === 'cats-none') { catBoxes.forEach(function (cb) { cb.checked = a === 'cats-all'; }); apply(); }
        else if (a === 'reset-local') {
            if (!window.confirm('Fortschritt dieser Karte in diesem Browser zurücksetzen?')) return;
            found = {}; lsWrite(); paintProgress(); apply(); say('Fortschritt zurückgesetzt.');
        } else if (a === 'show') {
            var id = Number(t.getAttribute('data-id')), m = D.markers.filter(function (x) { return x.id === id; })[0];
            if (!m || !map) { say('Die Karte ist nicht verfügbar.'); return; }
            if (m.s && showS && !showS.checked) { showS.checked = true; }
            var cb = catBoxes.filter(function (c) { return Number(c.value) === m.cat; })[0]; if (cb && !cb.checked) cb.checked = true;
            apply();
            var mapEl = $('gh-map'); if (mapEl && mapEl.scrollIntoView) mapEl.scrollIntoView({ block: 'center', behavior: reduce ? 'auto' : 'smooth' });
            map.setView([D.h - m.y, m.x], Math.max(map.getZoom(), map.getMinZoom() + 2), { animate: !reduce });
            layers[id].openPopup();
            var ic = layers[id].getElement && layers[id].getElement(); if (ic && ic.focus) ic.focus({ preventScroll: true });
        }
    });
    paintProgress(); apply();
}());
