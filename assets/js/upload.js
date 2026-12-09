/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * 📤 GhostNode Upload (upload.php) – eigene Umsetzung: Ziehen & Ablegen, Einfügen aus der Zwischenablage, Dateiauswahl, mehrere Dateien,
 * Fortschritt je Datei (XMLHttpRequest – das CSRF-Token setzt assets/js/csrf.js), Ergebnis-Karten mit Kopieren-Knöpfen.
 * Ohne Skript funktioniert das Formular weiter (normaler POST mit files[]). Kein innerHTML mit fremden Daten – nur textContent/Attribute.
 */
(function () {
    'use strict';
    function $(id) { return document.getElementById(id); }
    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
    function human(b) { return b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }

    // ---- Kopieren (auch in „Meine Uploads“ und ohne Upload-Formular)
    function copyFrom(btn) {
        var inp = $(btn.getAttribute('data-copy'));
        if (!inp) return;
        var v = inp.value, done = function () {
            var old = btn.textContent; btn.textContent = 'Kopiert ✓'; btn.classList.add('is-done');
            setTimeout(function () { btn.textContent = old; btn.classList.remove('is-done'); }, 1600);
        };
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(v).then(done, function () { fallback(); }); }
        else fallback();
        function fallback() {
            if (inp.type === 'hidden') { var t = el('textarea'); t.value = v; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0'; document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (e) { /* nichts */ } t.remove(); return; }
            inp.focus(); inp.select(); try { document.execCommand('copy'); done(); } catch (e) { /* Auswahl bleibt zum Kopieren */ }
        }
    }
    document.addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('[data-copy]') : null;
        if (b) { ev.preventDefault(); copyFrom(b); }
    });
    document.addEventListener('focusin', function (ev) { var t = ev.target; if (t && t.matches && t.matches('.up-copy input[readonly]')) t.select(); });
    // Bestätigung vor dem Löschen (statt Inline-onsubmit)
    document.addEventListener('submit', function (ev) {
        var f = ev.target, q = f.getAttribute && f.getAttribute('data-confirm');
        if (q && !window.confirm(q)) ev.preventDefault();
    }, true);

    // Lösch-Link: der Schlüssel steht im Fragment (#t=…) – das schickt der Browser nie an den Server (kein Zugriffsprotokoll, kein Referer)
    var tok = $('up-deltok');
    if (tok) {
        var m = /(?:^#|&)t=([0-9A-Za-z]{32})/.exec(location.hash || '');
        if (m && !tok.value) tok.value = m[1];
        if (location.hash && history.replaceState) history.replaceState(null, '', location.pathname + location.search);
    }

    var form = $('up-form');
    if (!form || form.getAttribute('aria-disabled') === 'true') return;
    var input = $('up-files'), drop = $('up-drop'), queueEl = $('up-queue'), results = $('up-results'), go = $('up-go');
    var max = parseInt(form.getAttribute('data-max'), 10) || 0;
    var queue = [], busy = false;
    var okTypes = (input.getAttribute('accept') || '').split(',');

    function add(files) {
        for (var i = 0; i < files.length && queue.length < 20; i++) {
            var f = files[i];
            var item = { file: f, li: el('li'), bar: el('progress'), state: el('span', 'st') };
            item.li.appendChild(el('span', 'nm', (f.name || 'Einfügen.png') + ' · ' + human(f.size)));
            item.bar.max = 100; item.bar.value = 0; item.li.appendChild(item.bar);
            var rm = el('button', 'btn btn-sm', 'Entfernen'); rm.type = 'button'; rm.setAttribute('aria-label', 'Aus der Liste entfernen: ' + (f.name || 'Datei'));
            rm.addEventListener('click', (function (it) { return function () { if (busy) return; queue.splice(queue.indexOf(it), 1); it.li.remove(); }; })(item));
            item.li.appendChild(rm); item.rm = rm;
            if (okTypes.indexOf(f.type) < 0) { item.li.classList.add('err'); item.bar.replaceWith(el('span', '', 'Dateityp nicht erlaubt')); item.bad = true; }
            else if (max && f.size > max) { item.li.classList.add('err'); item.bar.replaceWith(el('span', '', 'zu groß')); item.bad = true; }
            queue.push(item); queueEl.appendChild(item.li);
        }
    }
    input.addEventListener('change', function () { add(input.files); input.value = ''; });
    drop.addEventListener('click', function (ev) { if (ev.target === drop || ev.target.closest('.up-drop') && !ev.target.closest('label')) input.click(); });
    drop.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); input.click(); } });
    ['dragenter', 'dragover'].forEach(function (n) { drop.addEventListener(n, function (ev) { ev.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (n) { drop.addEventListener(n, function () { drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (ev) { ev.preventDefault(); if (ev.dataTransfer && ev.dataTransfer.files) add(ev.dataTransfer.files); });
    document.addEventListener('paste', function (ev) {
        var items = (ev.clipboardData && ev.clipboardData.files) || [];
        if (items.length) { add(items); ev.preventDefault(); }
    });

    function field(label, value, key) {
        var w = el('div', 'up-copy'), id = 'upj-' + key, lb = el('label', '', label), row = el('div', 'up-copy-row'), inp = el('input'), b = el('button', 'btn btn-sm', 'Kopieren');
        lb.htmlFor = id; inp.id = id; inp.type = 'text'; inp.readOnly = true; inp.value = value; inp.spellcheck = false; inp.setAttribute('data-no-i18n', '');
        b.type = 'button'; b.setAttribute('data-copy', id); b.setAttribute('aria-label', label + ' kopieren');
        row.appendChild(inp); row.appendChild(b); w.appendChild(lb); w.appendChild(row); return w;
    }
    function card(r) {
        var c = el('article', 'up-card sz-m up-res'), head = el('div', 'up-res-head'), l = r.links;
        if (l.thumb) { var im = el('img'); im.src = l.thumb; im.alt = 'Vorschau ' + r.id; head.appendChild(im); } else head.appendChild(el('span', 'up-ph', '?'));
        var t = el('div'); var h = el('h2', '', r.name || r.id); h.setAttribute('data-no-i18n', ''); t.appendChild(h);
        t.appendChild(el('p', 'up-muted', [r.type, r.dims, r.size].filter(Boolean).join(' · ') + ' · läuft ab: ' + r.expires)); head.appendChild(t); c.appendChild(head);
        c.appendChild(field('Direktlink', l.direct, 'd' + r.id)); c.appendChild(field('Ansichtsseite', l.viewer, 'v' + r.id)); c.appendChild(field('BBCode', l.bbcode, 'b' + r.id));
        if (l.thumb) c.appendChild(field('BBCode (Vorschau mit Link)', l.bbthumb, 't' + r.id));
        c.appendChild(field('HTML', l.html, 'h' + r.id)); c.appendChild(field('Markdown', l.md, 'm' + r.id));
        if (l['delete']) { var d = el('div', 'up-del'); d.appendChild(field('Lösch-Link – wird nur jetzt angezeigt, bitte aufheben', l['delete'], 'x' + r.id)); c.appendChild(d); }
        return c;
    }
    function errCard(name, msg) { var c = el('article', 'up-card sz-m up-res up-res-err'); c.setAttribute('role', 'alert'); c.appendChild(el('h2', '', '⚠ ' + name)); c.appendChild(el('p', '', msg)); return c; }

    function send(item, done) {
        var fd = new FormData(), xhr = new XMLHttpRequest();
        fd.append('action', 'upload'); fd.append('ajax', '1'); fd.append('terms', form.elements.terms.checked ? '1' : '');
        fd.append('expiry', form.elements.expiry.value); fd.append('file', item.file, item.file.name || 'einfuegen.png');
        xhr.open('POST', 'upload.php');
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.addEventListener('progress', function (e) { if (e.lengthComputable) item.bar.value = Math.round(e.loaded * 100 / e.total); });
        xhr.onload = function () {
            var r = null; try { r = JSON.parse(xhr.responseText); } catch (e) { /* keine JSON-Antwort */ }
            if (r && r.ok) { item.li.classList.add('done'); item.bar.value = 100; results.prepend(card(r)); item.li.remove(); }
            else { item.li.classList.add('err'); var m = (r && r.error) || 'Hochladen fehlgeschlagen (' + xhr.status + ').'; results.prepend(errCard(item.file.name || 'Datei', m)); item.li.remove(); }
            done();
        };
        xhr.onerror = function () { item.li.classList.add('err'); results.prepend(errCard(item.file.name || 'Datei', 'Netzwerkfehler – bitte noch einmal versuchen.')); done(); };
        xhr.send(fd);
    }
    form.addEventListener('submit', function (ev) {
        if (!window.FormData || !window.XMLHttpRequest) return;   // alter Browser: normaler POST
        ev.preventDefault();
        if (busy) return;
        if (!form.elements.terms.checked) { form.elements.terms.focus(); form.elements.terms.reportValidity && form.elements.terms.reportValidity(); return; }
        var todo = queue.filter(function (q) { return !q.bad; });
        if (!todo.length) { input.click(); return; }
        busy = true; go.disabled = true;
        (function next() {
            var it = todo.shift();
            if (!it) { busy = false; go.disabled = false; queue = queue.filter(function (q) { return q.bad; }); return; }
            it.rm.disabled = true;
            send(it, next);
        })();
    });
})();
