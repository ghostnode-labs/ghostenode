'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostTranslate (uebersetzer.php): Zähler, Tauschen, Kopieren, Absenden ohne Neuladen. Nichts wird von selbst übersetzt, nichts im Browser gespeichert.
(function () {
    var form = document.getElementById('gt-form');
    if (!form) return;
    var $ = function (id) { return document.getElementById(id); };
    var text = $('gt-text'), count = $('gt-count'), source = $('gt-source'), target = $('gt-target'), formality = $('gt-formality'),
        provider = $('gt-provider'), result = $('gt-result'), error = $('gt-error'), status = $('gt-status'), copy = $('gt-copy'),
        swap = $('gt-swap'), go = $('gt-go'), by = $('gt-by'),
        priv = $('gt-private'), hint = $('gt-hint'), better = $('gt-better'), betterRow = $('gt-better-row');
    var max = parseInt(form.dataset.max, 10) || 5000, formal = (form.dataset.formal || '').split(' '), ready = !go.disabled, busy = false;
    var num = function (n) { return n.toLocaleString('de-DE'); };

    function update() {
        var n = Array.from(text.value).length;                       // Zeichen wie am Server (mb_strlen)
        count.textContent = num(n) + ' / ' + num(max);
        count.classList.toggle('gt-over', n > max);
        go.disabled = !ready || n > max;
        // während der Anfrage nur aria-disabled: ein gesperrter Knopf verliert den Fokus
        if (busy) go.setAttribute('aria-disabled', 'true'); else go.removeAttribute('aria-disabled');
        var p = provider ? provider.value : '', day = Number($('gt-day').dataset.n), month = Number($('gt-month').dataset.n);
        $('gt-left').textContent = num(p === 'deepl' ? Math.min(day, month) : day);
        Array.prototype.forEach.call(document.querySelectorAll('.gt-counted'), function (el) { el.hidden = p === 'own'; });   // eigener Schlüssel: ohne Grenze
        Array.prototype.forEach.call(document.querySelectorAll('.gt-month'), function (el) { el.hidden = p !== 'deepl'; });
        // privat: DeepL ist gesperrt (der Server prüft das ebenfalls)
        var secret = !!(priv && priv.checked);
        if (provider) {
            Array.prototype.forEach.call(provider.options, function (o) { o.disabled = secret && (o.value === 'deepl' || o.value === 'own'); });
            if (secret && (!provider.options[provider.selectedIndex] || provider.options[provider.selectedIndex].disabled)) provider.value = 'libre';
        }
        var sel = provider && provider.options[provider.selectedIndex];
        var libre = !!sel && (sel.value === 'libre' || secret || sel.dataset.libreonly === '1');
        if (secret) betterRow.hidden = true;
        // Zielsprachen, die der eigene Server nicht kann, nur bei ihm sperren
        Array.prototype.forEach.call(target.options, function (o) { o.disabled = o.hidden = !!(libre && o.dataset.nolibre); });
        var cur = target.options[target.selectedIndex];
        if (cur && cur.disabled) Array.prototype.some.call(target.options, function (o) { if (!o.disabled) target.value = o.value; return !o.disabled; });
        formality.disabled = libre || formal.indexOf(target.value) < 0;
        var free = $('gt-free');
        if (free) free.hidden = secret || !(sel && sel.dataset.free === '1');
        copy.hidden = !result.textContent;
        swap.disabled = !source.value && !result.dataset.detected;   // bei „automatisch“ erst nach einer Erkennung
    }
    function has(sel, v) { return Array.prototype.some.call(sel.options, function (o) { return o.value === v; }); }

    swap.hidden = false;
    swap.addEventListener('click', function () {
        var from = source.value || String(result.dataset.detected || '').split('-')[0];
        if (!from) return;
        var newTarget = { EN: 'EN-US', ZH: 'ZH-HANS', PT: 'PT-BR' }[from] || from;
        var newSource = target.value.split('-')[0];
        if (has(target, newTarget)) target.value = newTarget;
        source.value = has(source, newSource) ? newSource : '';
        if (result.textContent) { var t = result.textContent; result.textContent = text.value; text.value = t; }
        result.dataset.detected = '';
        by.hidden = hint.hidden = betterRow.hidden = true;
        status.textContent = '';
        update();
    });
    copy.addEventListener('click', function () {
        var done = function (ok) { status.textContent = ok ? 'Kopiert.' : 'Kopieren ging nicht – bitte markieren und selbst kopieren.'; };
        if (!navigator.clipboard) return done(false);
        navigator.clipboard.writeText(result.textContent).then(function () { done(true); }, function () { done(false); });
    });
    [text, source, target, provider, priv].forEach(function (el) { if (el) { el.addEventListener('input', update); el.addEventListener('change', update); } });
    // Strg/⌘ + Enter schickt ab
    text.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && !go.disabled && !busy) { e.preventDefault(); form.requestSubmit(go); } });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy || go.disabled) return;
        var data = new FormData(form);
        if (e.submitter === better) data.set('provider', better.value);
        busy = true; error.hidden = true; status.textContent = 'Übersetze …'; update();
        GhostTranslate.senden('uebersetzer.php', data).then(function (d) {
            if (d.quota) ['day', 'month'].forEach(function (k) { var el = $('gt-' + k); el.dataset.n = d.quota[k + '_left']; el.textContent = num(d.quota[k + '_left']) + ' / ' + el.textContent.split(' / ')[1]; });
            if (d.error) { error.textContent = d.error; error.hidden = false; status.textContent = ''; return; }
            result.textContent = d.text;
            result.dataset.detected = d.detected || '';
            by.textContent = d.by || '';
            by.hidden = !d.by;
            hint.textContent = d.note || '';
            hint.hidden = !d.note;
            better.value = d.better || '';
            betterRow.hidden = !d.better;
            status.textContent = d.cached ? 'Aus dem Zwischenspeicher – ohne Zeichenverbrauch.' : 'Fertig.';
        })
            .catch(function () { error.textContent = 'Keine Antwort vom Server – bitte die Seite neu laden.'; error.hidden = false; status.textContent = ''; })
            .then(function () { busy = false; update(); });
    });
    update();
})();
