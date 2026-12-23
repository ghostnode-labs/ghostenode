/* SPDX-License-Identifier: AGPL-3.0-only
 * Auswahlfeld mit Bildern – eigene Umsetzung nach dem Muster „select-only combobox“ der WAI-ARIA Authoring Practices (nur gelesen, kein Code übernommen).
 * <select data-bild-auswahl> bleibt Datenquelle und Formularfeld; <option data-bild="Adresse"> liefert das Bild. Ohne Skript bleibt das <select>.
 * Auswahl löst input + change am <select> aus; Änderungen durch andere Skripte (Optionen, value, selectedIndex) werden übernommen.
 * Die Liste hängt an <body> (position: fixed), damit nichts sie abschneidet, und öffnet je nach Platz nach unten oder oben. */
(function () {
    'use strict';
    let nr = 0, offen = null;

    function el(tag, cls, attrs) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        Object.entries(attrs || {}).forEach(([k, v]) => e.setAttribute(k, v));
        return e;
    }
    function bild(url) {
        if (!url) return el('span', 'ba-bild ba-leer', { 'aria-hidden': 'true' });
        const i = el('img', 'ba-bild', { alt: '', 'aria-hidden': 'true', width: '22', height: '22', decoding: 'async' });
        i.src = url;
        return i;
    }

    function init(select) {
        if (select.bildAuswahl || select.multiple) return select.bildAuswahl;
        const id = 'ba' + (++nr);
        const label = select.labels && select.labels[0];
        const name = select.getAttribute('aria-label') || (label && [...label.childNodes].filter(n => n !== select && !(n.classList && n.classList.contains('ba'))).map(n => n.textContent).join(' ').trim()) || 'Auswahl';

        const wrap = el('span', 'ba');
        const btn = el('button', 'ba-knopf', { type: 'button', id: id + 'k', role: 'combobox', 'aria-haspopup': 'listbox', 'aria-expanded': 'false', 'aria-controls': id + 'l', 'aria-label': name });
        const wert = el('span', 'ba-wert');
        const pfeil = el('span', 'ba-pfeil', { 'aria-hidden': 'true' });
        btn.append(wert, pfeil);
        wrap.append(btn);
        const list = el('div', 'ba-liste', { id: id + 'l', role: 'listbox', tabindex: '-1', 'aria-label': name });
        list.hidden = true;
        select.after(wrap);
        document.body.append(list);
        select.classList.add('ba-native');
        select.setAttribute('tabindex', '-1');
        select.setAttribute('aria-hidden', 'true');

        let opts = [], aktiv = -1, tipp = '', tippZeit = 0;

        function zeige() {
            const o = select.options[select.selectedIndex];
            wert.replaceChildren(bild(o && o.dataset.bild), document.createTextNode(o ? o.textContent : ''));
            opts.forEach((d, i) => d.setAttribute('aria-selected', i === select.selectedIndex ? 'true' : 'false'));
            btn.disabled = select.disabled;
        }
        function baue() {
            list.replaceChildren();
            opts = [...select.options].map((o, i) => {
                const d = el('div', 'ba-eintrag', { role: 'option', id: id + 'o' + i });
                d.dataset.i = i;
                if (o.disabled) d.setAttribute('aria-disabled', 'true');
                const t = el('span', 'ba-text');
                t.textContent = o.textContent;
                d.append(bild(o.dataset.bild), t);
                list.append(d);
                return d;
            });
            zeige();
            if (!list.hidden) { markiere(select.selectedIndex); lege(); }
        }
        function markiere(i) {
            if (!opts.length) return;
            aktiv = Math.max(0, Math.min(opts.length - 1, i));
            opts.forEach((d, n) => d.classList.toggle('aktiv', n === aktiv));
            list.setAttribute('aria-activedescendant', opts[aktiv].id);
            const d = opts[aktiv];
            if (d.offsetTop < list.scrollTop) list.scrollTop = d.offsetTop;
            else if (d.offsetTop + d.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = d.offsetTop + d.offsetHeight - list.clientHeight;
        }
        /** Lage der Liste: unten, wenn Platz ist, sonst oben; nie über den Fensterrand */
        function lege() {
            const r = btn.getBoundingClientRect(), vw = document.documentElement.clientWidth, vh = window.innerHeight;
            list.style.maxHeight = 'none';
            list.style.minWidth = Math.min(r.width, vw - 16) + 'px';
            const hoch = list.scrollHeight + 2, unten = vh - r.bottom - 8, oben = r.top - 8;
            const nachOben = unten < Math.min(hoch, 260) && oben > unten;
            const h = Math.max(96, Math.min(hoch, 380, nachOben ? oben : unten));
            list.style.maxHeight = h + 'px';
            list.style.top = (nachOben ? Math.max(8, r.top - h - 4) : r.bottom + 4) + 'px';
            list.style.left = Math.max(8, Math.min(r.left, vw - list.offsetWidth - 8)) + 'px';
            list.dataset.richtung = nachOben ? 'oben' : 'unten';
        }
        function auf(start) {
            if (btn.disabled || !opts.length) return;
            if (offen && offen !== api) offen.zu(false);
            offen = api;
            list.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            lege();
            markiere(start === undefined ? select.selectedIndex : start);
            list.focus({ preventScroll: true });
        }
        function zu(fokus) {
            if (list.hidden) return;
            list.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
            list.removeAttribute('aria-activedescendant');
            tipp = '';
            if (offen === api) offen = null;
            if (fokus) btn.focus({ preventScroll: true });
        }
        function waehle(i) {
            const o = select.options[i];
            if (!o || o.disabled) return;
            const neu = select.selectedIndex !== i;
            zu(true);
            if (!neu) return;
            select.selectedIndex = i;
            select.dispatchEvent(new Event('input', { bubbles: true }));
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        /** Tippen springt zum nächsten Eintrag, der so anfängt; derselbe Buchstabe mehrmals blättert durch */
        function suche(zeichen) {
            const jetzt = Date.now();
            if (jetzt - tippZeit > 600) tipp = '';
            tippZeit = jetzt;
            tipp += zeichen.toLocaleLowerCase('de');
            const gleich = [...tipp].every(c => c === tipp[0]);
            const q = gleich ? tipp[0] : tipp;
            const von = (list.hidden ? select.selectedIndex : aktiv) + (gleich ? 1 : 0);
            for (let n = 0; n < select.options.length; n++) {
                const i = (von + n + select.options.length) % select.options.length;
                if (select.options[i].textContent.trim().toLocaleLowerCase('de').startsWith(q)) return i;
            }
            return -1;
        }
        const druckbar = e => e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey;

        btn.addEventListener('click', () => { if (list.hidden) auf(); else zu(true); });
        btn.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === ' ') { e.preventDefault(); auf(); }
            else if (e.key === 'Home') { e.preventDefault(); auf(0); }
            else if (e.key === 'End') { e.preventDefault(); auf(opts.length - 1); }
            else if (druckbar(e)) { e.preventDefault(); const i = suche(e.key); auf(); if (i >= 0) markiere(i); }
        });
        list.addEventListener('keydown', e => {
            const k = e.key;
            if (k === 'Escape') { e.preventDefault(); e.stopPropagation(); zu(true); return; }
            if (k === 'Tab') { zu(true); return; }   // Fokus erst zurück zum Knopf, dann wandert er wie gewohnt weiter
            if (k === 'Enter' || (k === ' ' && !(tipp && Date.now() - tippZeit <= 600)) || (k === 'ArrowUp' && e.altKey)) { e.preventDefault(); e.stopPropagation(); waehle(aktiv); return; }
            const ziel = { ArrowDown: aktiv + 1, ArrowUp: aktiv - 1, Home: 0, End: opts.length - 1, PageDown: aktiv + 8, PageUp: aktiv - 8 }[k];
            if (ziel !== undefined) { e.preventDefault(); e.stopPropagation(); markiere(ziel); return; }
            if (druckbar(e)) { e.preventDefault(); e.stopPropagation(); const i = suche(k); if (i >= 0) markiere(i); }
        });
        list.addEventListener('mousedown', e => e.preventDefault());   // Fokus bleibt in der Liste
        list.addEventListener('click', e => { const d = e.target.closest('[data-i]'); if (d) waehle(+d.dataset.i); });
        list.addEventListener('pointermove', e => { const d = e.target.closest('[data-i]'); if (d && +d.dataset.i !== aktiv) { aktiv = +d.dataset.i; opts.forEach((o, n) => o.classList.toggle('aktiv', n === aktiv)); list.setAttribute('aria-activedescendant', d.id); } });
        list.addEventListener('focusout', e => { if (e.relatedTarget !== btn) zu(false); });
        if (label) label.addEventListener('click', e => { if (!wrap.contains(e.target) && e.target !== select) { e.preventDefault(); btn.focus(); } });

        // Werte, die ein anderes Skript setzt, lösen kein Ereignis aus – deshalb die beiden Eigenschaften dieses Feldes mitlesen
        ['value', 'selectedIndex'].forEach(p => {
            const d = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, p);
            Object.defineProperty(select, p, { configurable: true, enumerable: true, get() { return d.get.call(this); }, set(v) { d.set.call(this, v); zeige(); } });
        });
        select.addEventListener('change', zeige);
        if (select.form) select.form.addEventListener('reset', () => setTimeout(zeige));
        new MutationObserver(baue).observe(select, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['disabled', 'data-bild'] });

        const api = { zu, lege, btn, list, knoten: wrap };
        select.bildAuswahl = api;
        baue();
        return api;
    }

    document.addEventListener('pointerdown', e => { if (offen && !offen.list.contains(e.target) && !offen.btn.contains(e.target)) offen.zu(false); }, true);
    window.addEventListener('resize', () => { if (offen) offen.lege(); });
    document.addEventListener('scroll', e => { if (offen && e.target !== offen.list) offen.lege(); }, true);

    window.bildAuswahl = init;
    const alle = () => document.querySelectorAll('select[data-bild-auswahl]').forEach(init);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', alle); else alle();
})();
