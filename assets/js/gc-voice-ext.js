'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity – „Code für Mumble-Programm“ (inc/views/gc/voice.php; Server: inc/modules/voiceext.php). Der Code lebt nur in dieser Seite:
// nicht im Speicher des Browsers, nicht in der Adresse der Webseite; nach Ablauf und beim Verlassen wird er gelöscht.
// mumble://-Format: Mumble-Quelltext src/mumble/MainWindow.cpp openUrl() (Benutzer und Passwort aus der URL), nur zur Orientierung.
(function () {
    var app = window.GcApp, get = document.getElementById('gvxGet');
    if (!app || !get) return;
    var LINK_MAX = 2000;   // längere Links geben Systeme und Browser nicht verlässlich weiter
    var $ = function (id) { return document.getElementById(id); };
    var state = $('gvxState'), out = $('gvxOut'), left = $('gvxLeft'), open = $('gvxOpen');
    var fields = ['gvxHost', 'gvxPort', 'gvxUser', 'gvxPass'].map($);
    var timer = 0, until = 0, link = '';

    function clear(msg) {
        window.clearInterval(timer); until = 0; link = '';
        var held = out.contains(document.activeElement);
        fields.forEach(function (f) { f.value = ''; });
        out.hidden = true; left.textContent = '';
        state.textContent = msg || '';
        if (held) get.focus();   // der Fokus fiele sonst mit den ausgeblendeten Feldern auf die Seite
    }
    function tick() {
        var s = Math.round((until - Date.now()) / 1000);
        if (s <= 0) { clear('Der Code ist abgelaufen – hol dir einen neuen.'); return; }
        left.textContent = 'Gültig noch ' + Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
    }
    get.addEventListener('click', function () {
        get.disabled = true; clear('');
        app.api('voiceext_code').then(function (d) {
            var values = [d.host, d.port, d.username, d.password];
            fields.forEach(function (f, i) { f.value = String(values[i]); });
            link = 'mumble://' + encodeURIComponent(d.username) + ':' + encodeURIComponent(d.password) + '@' + d.host + ':' + d.port + '/?version=1.4.0';
            open.hidden = link.length > LINK_MAX;
            until = Date.now() + Math.max(0, d.expires - d.now) * 1000;   // Restzeit nach der Uhr des Servers
            out.hidden = false;
            state.textContent = 'Neuer Code bereit.';
            tick(); timer = window.setInterval(tick, 1000);
        }).catch(function (e) { state.textContent = '⚠ ' + e.message; }).then(function () {
            get.disabled = false;
            if (!document.activeElement || document.activeElement === document.body) get.focus();   // beim Sperren fiel er heraus
        });
    });
    Array.prototype.forEach.call(out.querySelectorAll('[data-copy]'), function (b) {
        b.addEventListener('click', function () {
            var f = $(b.getAttribute('data-copy'));
            var manual = function () { f.focus(); f.select(); state.textContent = 'Bitte mit Strg+C bzw. über das Menü kopieren.'; };
            if (!navigator.clipboard) return manual();
            navigator.clipboard.writeText(f.value).then(function () { state.textContent = 'Kopiert.'; }, manual);
        });
    });
    open.addEventListener('click', function () { if (link) window.location.href = link; });
    window.addEventListener('pagehide', function () { clear(''); });
})();
