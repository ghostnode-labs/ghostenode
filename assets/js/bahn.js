// SPDX-License-Identifier: AGPL-3.0-only
// GhostPlaner – Bahn: Haltestellen-Vorschläge (datalist, Abruf per POST an den eigenen Server) und „Start/Ziel tauschen“. Ohne JS geht alles per Formular.
(() => {
    'use strict';
    const form = (el) => el.closest('form');
    const hidden = (f, name) => f.querySelector('input[name="' + name + '"]');
    document.querySelectorAll('input[data-halt]').forEach((input) => {
        const f = form(input), list = document.getElementById(input.getAttribute('list'));
        const tokens = new Map();
        let timer = 0, last = '', running = null;
        input.addEventListener('input', () => {
            const t = hidden(f, input.name + '_token'), value = input.value.trim();
            if (tokens.has(value)) { t.value = tokens.get(value); return; }
            t.value = '';
            const wahl = f.querySelector('select[name="' + input.name + '_wahl"]');
            if (wahl) wahl.disabled = true;
            clearTimeout(timer);
            if (value.length < 3 || value === last) return;
            timer = setTimeout(async () => {
                last = value;
                if (running) running.abort();
                running = new AbortController();
                const body = new URLSearchParams({ act: 'halte', q: value, _csrf: hidden(f, '_csrf') ? hidden(f, '_csrf').value : '' });
                try {
                    const res = await fetch('bahn.php', { method: 'POST', body, headers: { Accept: 'application/json' }, signal: running.signal });
                    if (!res.ok) return;
                    const data = await res.json();
                    list.textContent = '';
                    for (const h of data.halte || []) {
                        tokens.set(h.name, h.token);
                        const o = document.createElement('option');
                        o.value = h.name;
                        if (h.art) o.label = h.art;
                        list.appendChild(o);
                    }
                    if (tokens.has(input.value.trim())) t.value = tokens.get(input.value.trim());
                } catch (e) { /* Vorschläge sind nur eine Hilfe – das Formular sucht auch ohne */ }
            }, 600);
        });
    });
    document.querySelectorAll('[data-tausch]').forEach((b) => {
        b.hidden = false;
        b.addEventListener('click', () => {
            const f = form(b);
            for (const suffix of ['', '_token']) {
                const a = hidden(f, 'von' + suffix) || f.elements['von' + suffix], z = hidden(f, 'nach' + suffix) || f.elements['nach' + suffix];
                const v = a.value; a.value = z.value; z.value = v;
            }
            // Trefferlisten und Auswahl gehören zum Halt und wandern mit
            const box = (k) => f.querySelector('#bp-' + k).closest('.bp-halt');
            const extras = (k) => [...box(k).querySelectorAll('label.bp-note, select[name$="_wahl"], input[name$="_liste[]"]')];
            const von = extras('von'), nach = extras('nach');
            const zu = (els, ziel) => els.forEach((el) => {
                if (el.tagName === 'LABEL') el.htmlFor = 'bp-' + ziel + '-wahl';
                else if (el.tagName === 'SELECT') { el.id = 'bp-' + ziel + '-wahl'; el.name = ziel + '_wahl'; }
                else el.name = ziel + '_liste[]';
                box(ziel).appendChild(el);
            });
            zu(von, 'nach'); zu(nach, 'von');
        });
    });
})();
