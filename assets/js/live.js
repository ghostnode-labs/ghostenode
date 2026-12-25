// SPDX-License-Identifier: AGPL-3.0-only
// GhostLive (live.php): Player (Safari spielt HLS selbst, sonst hls.js 1.7.4 aus assets/vendor), Kopieren, Seite neu laden, wenn sich der Stand ändert.
(function () {
    'use strict';
    var video = document.getElementById('lv-video'), fail = document.getElementById('lv-fail');

    function broken() { if (fail) fail.hidden = false; }
    if (video) {
        var url = video.getAttribute('data-src');
        var native = video.canPlayType('application/vnd.apple.mpegurl') !== '';
        var apple = /Apple/.test(navigator.vendor || '');
        if (native && (apple || !(window.Hls && window.Hls.isSupported()))) {
            video.src = url;
            video.addEventListener('error', broken);
        } else if (window.Hls && window.Hls.isSupported()) {
            var hls = new window.Hls({ enableWorker: false, autoStartLoad: false });
            hls.on(window.Hls.Events.ERROR, function (ev, data) { if (data && data.fatal) broken(); });
            hls.attachMedia(video);
            hls.loadSource(url);
            // erst beim Abspielen laden: wer nur schaut, ob etwas läuft, verbraucht nichts
            video.addEventListener('play', function () { hls.startLoad(-1); }, { once: true });
        } else {
            broken();
        }
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-copy]'), function (b) {
        var field = document.getElementById(b.getAttribute('data-copy'));
        if (!field || !navigator.clipboard) return;
        b.hidden = false;
        b.addEventListener('click', function () {
            navigator.clipboard.writeText(field.value).then(function () {
                var label = b.querySelector('span'), old = label.textContent;
                label.textContent = 'Kopiert';
                setTimeout(function () { label.textContent = old; }, 2000);
            }, function () { field.select(); });
        });
    });

    // Offline-Bild: Standbild; die Animation lädt und läuft nur ohne „weniger Bewegung“, mit Knopf zum Anhalten
    var off = document.getElementById('lv-off'), stop = document.getElementById('lv-off-stop');
    if (off && stop && window.matchMedia && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        off.src = off.getAttribute('data-src');
        var play = off.play();
        if (play) play.then(function () { stop.hidden = false; }, function () {});
        // ein Knopf zum Anhalten und wieder Abspielen – er bleibt stehen, der Fokus geht nicht verloren
        stop.addEventListener('click', function () {
            if (off.paused) { off.play(); stop.textContent = 'Animation anhalten'; }
            else { off.pause(); stop.textContent = 'Animation abspielen'; }
        });
    }

    // Hinweise zum Bild aus OBS und ungefähre Zuschauerzahl (ohne Neuladen – auch während ein Schlüssel angezeigt wird)
    var hints = document.getElementById('lv-hints'), viewers = document.getElementById('lv-viewers'), shown = '';
    if (hints && viewers) {
        setInterval(function () {
            if (document.hidden) return;
            fetch('live.php?h=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (j) {
                    if (!j || !Array.isArray(j.h)) return;
                    viewers.hidden = typeof j.z !== 'number';
                    if (typeof j.z === 'number') document.getElementById('lv-viewers-n').textContent = String(j.z);
                    if (JSON.stringify(j.h) === shown) return;   // sonst würde dieselbe Meldung immer neu vorgelesen
                    shown = JSON.stringify(j.h);
                    hints.textContent = '';
                    j.h.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; hints.appendChild(li); });
                    hints.hidden = j.h.length === 0;
                })
                .catch(function () {});
        }, 10000);
    }

    // Restzeit läuft mit (ab dem Laden gezählt, unabhängig von der Uhr des Geräts)
    Array.prototype.forEach.call(document.querySelectorAll('[data-rest]'), function (el) {
        var end = Date.now() + 1000 * Number(el.getAttribute('data-rest'));
        setInterval(function () {
            var m = Math.max(0, Math.ceil((end - Date.now()) / 60000));
            el.textContent = (m >= 60 ? Math.floor(m / 60) + ' h ' : '') + (m % 60) + ' min';
        }, 15000);
    });

    // Stand prüfen; nie neu laden, solange ein Schlüssel angezeigt wird oder jemand etwas eintippt
    if (document.body.hasAttribute('data-still')) return;
    var sig = document.body.getAttribute('data-sig');
    setInterval(function () {
        if (document.hidden) return;
        fetch('live.php?s=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                var el = document.activeElement;
                if (!j || typeof j.s !== 'string' || j.s === sig) return;
                if (el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) && !el.readOnly) return;
                if (document.querySelector('.lv-report[open]')) return;
                location.replace('live.php');
            })
            .catch(function () {});
    }, 15000);
})();
