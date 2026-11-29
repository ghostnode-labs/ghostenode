/*
 * 9.4 CSRF-Schutz im Browser (eigene Umsetzung): gibt Anfragen an die EIGENE Seite das Sitzungs-Token mit.
 * Token aus <meta name="csrf-token"> (setzt inc/core/websec.php). fetch() und XMLHttpRequest bekommen den Kopf
 * „X-CSRF-Token“, per Skript erzeugte oder abgeschickte POST-Formulare ein verstecktes Feld „_csrf“.
 * Fremde Adressen bekommen das Token nie.
 */
(function () {
    'use strict';
    var meta = document.querySelector('meta[name="csrf-token"]');
    var tok = meta ? meta.getAttribute('content') : '';
    if (!tok || window.__gnCsrf) return;
    window.__gnCsrf = tok;
    function same(u) {
        try { return new URL(u, location.href).origin === location.origin; } catch (e) { return false; }
    }
    var of = window.fetch;
    if (of) {
        window.fetch = function (input, init) {
            try {
                var url = typeof input === 'string' ? input : (input && input.url) || String(input);
                if (same(url)) {
                    init = init || {};
                    var h = new Headers(init.headers || (typeof input !== 'string' && input && input.headers) || {});
                    if (!h.has('X-CSRF-Token')) h.set('X-CSRF-Token', tok);
                    init.headers = h;
                }
            } catch (e) { /* nie die Anfrage verhindern */ }
            return of.call(this, input, init);
        };
    }
    var xo = XMLHttpRequest.prototype.open, xs = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.open = function (m, u) { this.__gnSame = same(u); return xo.apply(this, arguments); };
    XMLHttpRequest.prototype.send = function () {
        try { if (this.__gnSame) this.setRequestHeader('X-CSRF-Token', tok); } catch (e) { /* schon gesendet */ }
        return xs.apply(this, arguments);
    };
    // sendBeacon kann keine Köpfe setzen → Token in den Inhalt (FormData / URLSearchParams); wichtig z. B. für den Spielzeug-Stopp beim Schließen
    if (navigator.sendBeacon) {
        var sb = navigator.sendBeacon.bind(navigator);
        navigator.sendBeacon = function (u, data) {
            try {
                if (same(u)) {
                    if (typeof FormData !== 'undefined' && data instanceof FormData && !data.has('_csrf')) data.append('_csrf', tok);
                    else if (typeof URLSearchParams !== 'undefined' && data instanceof URLSearchParams && !data.has('_csrf')) data.append('_csrf', tok);
                    else if (data == null) { data = new FormData(); data.append('_csrf', tok); }
                }
            } catch (e) { /* nie verhindern */ }
            return sb(u, data);
        };
    }
    function fill(f) {
        if (!f || !f.getAttribute || (f.getAttribute('method') || '').toLowerCase() !== 'post') return;
        if (!same(f.getAttribute('action') || location.href) || (f.elements && f.elements._csrf)) return;
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = '_csrf'; i.value = tok;
        f.appendChild(i);
    }
    document.addEventListener('submit', function (e) { fill(e.target); }, true);
    var fs = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () { fill(this); return fs.apply(this, arguments); };
    if (typeof FormData !== 'undefined' && HTMLFormElement.prototype.requestSubmit) {
        var rs = HTMLFormElement.prototype.requestSubmit;
        HTMLFormElement.prototype.requestSubmit = function () { fill(this); return rs.apply(this, arguments); };
    }
})();
