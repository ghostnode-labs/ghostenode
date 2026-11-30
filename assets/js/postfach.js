/* 📬 Postfach (postfach.php) – ohne Inline-Skript: Adresse kopieren, Zeilenhöhe, „nur Ordner mit Ungelesenem“, Tastenkürzel.
 * Bedien-Idee (j/k, r, e, u, s, /, Esc; Zeilenhöhe; Ordner-Ansicht) angelehnt an Thunderbird Desktop (MPL-2.0) – nur das Konzept, eigener Code. */
(function () {
    'use strict';
    var store = {
        get: function (k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } },
        set: function (k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* privat/gesperrt – egal */ } }
    };

    // ---- Adresse kopieren
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-pf-copy]');
        if (!b) return;
        var txt = b.getAttribute('data-pf-copy'), old = b.textContent;
        var done = function () { b.textContent = '✓'; setTimeout(function () { b.textContent = old; }, 1500); };
        if (navigator.clipboard) navigator.clipboard.writeText(txt).then(done, function () { window.prompt('Adresse kopieren:', txt); });
        else window.prompt('Adresse kopieren:', txt);
    });

    // ---- Zeilenhöhe: Kompakt / Normal / Groß (Touch), je Browser gemerkt
    var listc = document.getElementById('pf-listc'), dens = document.querySelector('.pf-dens');
    function setDens(v) {
        if (!listc) return;
        listc.classList.toggle('pf-d-c', v === 'c'); listc.classList.toggle('pf-d-l', v === 'l');
        if (dens) dens.querySelectorAll('[data-pf-dens]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-pf-dens') === v ? 'true' : 'false'); });
        if (window.nxMasonry) window.nxMasonry.refresh();
    }
    if (dens) {
        dens.hidden = false;
        dens.addEventListener('click', function (e) {
            var b = e.target.closest('[data-pf-dens]'); if (!b) return;
            var v = b.getAttribute('data-pf-dens'); store.set('gnPfDensity', v); setDens(v);
        });
    }
    var d0 = store.get('gnPfDensity'); setDens(d0 === 'c' || d0 === 'l' ? d0 : 'n');

    // ---- Ordnerleiste: alle Ordner / nur Ordner mit Ungelesenem
    var side = document.getElementById('pf-side'), ft = document.querySelector('[data-pf-folders]');
    if (side && ft) {
        ft.hidden = false;
        var setF = function (on) { side.classList.toggle('pf-only-unread', on); ft.setAttribute('aria-pressed', on ? 'true' : 'false'); if (window.nxMasonry) window.nxMasonry.refresh(); };
        setF(store.get('gnPfFolders') === 'unread');
        ft.addEventListener('click', function () { var on = ft.getAttribute('aria-pressed') !== 'true'; store.set('gnPfFolders', on ? 'unread' : 'all'); setF(on); });
    }

    // ---- Suchbereiche: Umschalten sucht sofort neu, wenn schon ein Suchtext da ist
    var qf = document.querySelector('.pf-qf'), q = document.getElementById('pf-q');
    if (qf && q) qf.addEventListener('change', function (e) {
        if (e.target.name === 'in[]' && q.value.trim() !== '') { var go = qf.querySelector('[data-pf-go]'); if (qf.requestSubmit) qf.requestSubmit(go); else go.click(); }
    });

    // ---- geöffnete Nachricht in der Liste sichtbar
    var on = document.querySelector('.pf-list a.on'), sc = document.getElementById('pf-scroll');
    if (on && sc && sc.scrollHeight > sc.clientHeight) {
        var top = on.offsetTop - sc.offsetTop;
        if (top < sc.scrollTop || top > sc.scrollTop + sc.clientHeight - on.offsetHeight) sc.scrollTop = Math.max(0, top - sc.clientHeight / 3);
    }

    // ---- Tastenkürzel (nicht beim Tippen in Feldern, nicht mit Strg/Alt/Meta)
    var rows = function () { return Array.prototype.slice.call(document.querySelectorAll('[data-pf-row]')); };
    var key = function (k) { return document.querySelector('[data-pf-key="' + k + '"]'); };
    function move(step) {
        var l = rows(); if (!l.length) return;
        var i = l.indexOf(document.activeElement);
        if (i < 0) i = l.indexOf(document.querySelector('[data-pf-row].on'));
        i = i < 0 ? (step > 0 ? 0 : l.length - 1) : Math.max(0, Math.min(l.length - 1, i + step));
        l[i].focus();
        l[i].scrollIntoView({ block: 'nearest' });
    }
    // Erfassungsphase: „/“ gehört hier der Postfach-Suche (nicht der Seitensuche im Menü)
    document.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) return;
        var t = e.target, typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
        if (typing) { if (e.key === 'Escape' && t === q) { q.blur(); e.preventDefault(); } return; }
        if (document.querySelector('[role="dialog"]:focus-within, .gn-nav [aria-expanded="true"]')) return;   // Menü/Dialog offen
        var inList = t && t.closest && t.closest('[data-pf-row]');
        var el = null;
        switch (e.key) {
            case 'j': move(1); break;
            case 'k': move(-1); break;
            case 'ArrowDown': if (!inList && t !== document.body) return; move(1); break;
            case 'ArrowUp': if (!inList && t !== document.body) return; move(-1); break;
            case '/': if (!q) return; q.focus(); q.select(); break;
            case 'r': el = key('r'); break;
            case 'u': el = key('u'); break;
            case 's': el = key('s'); break;
            case 'e': case 'Delete': el = key('e');
                if (el && el.hasAttribute('data-pf-final') && !window.confirm('Diese Nachricht endgültig löschen?')) { e.preventDefault(); return; }
                break;
            case 'Escape': el = key('esc'); break;
            default: return;
        }
        if (['r', 'u', 's', 'e', 'Delete', 'Escape'].indexOf(e.key) >= 0) { if (!el) return; el.click(); }
        e.preventDefault(); e.stopPropagation();
    }, true);
})();
