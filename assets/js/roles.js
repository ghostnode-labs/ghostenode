/* SPDX-License-Identifier: AGPL-3.0-only
 * Rollen-Editor (Zentrale → Rollen): Reiter, Suche, Farbe mit Kontrast-Vorschau, Leiste „Ungespeicherte Änderungen“, Ziehen & Ablegen,
 * Esc schließt, Bestätigungen. Alles funktioniert auch ohne JavaScript (Links, Formulare, ↑/↓-Knöpfe); hier nur der Komfort. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));

    // Bestätigung vor dem Absenden (statt onclick-Attributen)
    // data-confirm-anzahl="name[]": „#“ im Text = Zahl der angehakten Felder; das Feld „…_anzahl“ schickt sie bestätigt mit
    const T = s => (window.gnT ? window.gnT(s) : s);
    $$('form[data-confirm]').forEach(f => f.addEventListener('submit', e => {
        const feld = f.dataset.confirmAnzahl; let text = f.dataset.confirm;
        if (feld) {
            const n = [...f.elements].filter(x => x.name === feld && x.checked).length;
            if (!n) { e.preventDefault(); alert(T('Bitte zuerst etwas auswählen.')); return; }
            text = text.replace(/#$/, n); const z = f.querySelector('input[type=hidden][name$="_anzahl"]'); if (z) z.value = n;
        }
        if (!confirm(T(text))) e.preventDefault();
    }));

    // Listen filtern: <input data-rl-filter="#liste"> – Einträge mit data-q
    $$('[data-rl-filter]').forEach(inp => inp.addEventListener('input', () => {
        const q = inp.value.toLowerCase().trim();
        $$(inp.dataset.rlFilter + ' [data-q]').forEach(li => { li.hidden = q !== '' && !li.dataset.q.includes(q); });
    }));

    // Einzelne Rechte (Benutzer): Auswahl filtern, Kategorien mit Treffern aufklappen
    $$('[data-up-search]').forEach(inp => inp.addEventListener('input', () => {
        const q = inp.value.toLowerCase().trim();
        $$('.up-pg', inp.form).forEach(g => {
            let any = false;
            $$('[data-q]', g).forEach(p => { const ok = q === '' || p.dataset.q.includes(q); p.hidden = !ok; any = any || ok; });
            g.hidden = !any;
            if (q !== '' && any) g.open = true;
        });
    }));

    // Popover (<details>) mit Esc bzw. Klick daneben schließen
    document.addEventListener('click', e => { $$('details.rl-add[open], details.rl-menu[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; }); });

    const form = $('[data-rl-form]');
    // Reiter ohne Neuladen (Änderungen bleiben erhalten); Pfeiltasten wie bei einer Tab-Liste
    const tabs = $$('[data-rl-tab]');
    const show = (t, focus) => {
        tabs.forEach(x => { const on = x === t; x.setAttribute('aria-selected', on ? 'true' : 'false'); x.tabIndex = on ? 0 : -1; const p = document.getElementById(x.getAttribute('aria-controls')); if (p) p.hidden = !on; });
        const rt = $('[data-rl-rt]'); if (rt) rt.value = t.dataset.rlTab;
        if (history.replaceState) history.replaceState(null, '', t.href);
        if (focus) t.focus();
    };
    tabs.forEach((t, i) => {
        t.addEventListener('click', e => { e.preventDefault(); show(t, false); });
        t.addEventListener('keydown', e => {
            const k = { ArrowRight: 1, ArrowLeft: -1, Home: -99, End: 99 }[e.key];
            if (!k) return;
            e.preventDefault();
            const j = k === -99 ? 0 : k === 99 ? tabs.length - 1 : (i + k + tabs.length) % tabs.length;
            show(tabs[j], true);
        });
    });

    if (form) {
        // Leiste „Ungespeicherte Änderungen“
        const bar = $('[data-rl-bar]', form);
        const snap = () => JSON.stringify(Array.from(new FormData(form)).filter(([k]) => k !== 'rt'));
        let base = snap();
        const check = () => { if (bar) bar.hidden = snap() === base; };
        if (bar) bar.hidden = true;
        form.addEventListener('input', check);
        form.addEventListener('change', check);
        form.addEventListener('reset', () => setTimeout(() => { check(); colorUpd(); }, 0));
        window.addEventListener('beforeunload', e => { if (bar && !bar.hidden) { e.preventDefault(); e.returnValue = ''; } });
        form.addEventListener('submit', () => { base = snap(); });

        // Farbe: Vorgaben + Kontrast (WCAG) gegen die dunkle Fläche
        const col = $('[data-rl-color]', form), box = $('[data-rl-contrast]', form);
        const lum = h => { const c = [1, 3, 5].map(i => parseInt(h.substr(i, 2), 16) / 255).map(v => v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
        const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
        function colorUpd() {
            if (!col || !box) return;
            const r = ratio(col.value, '#121c2a');
            box.querySelector('.rl-prev').style.setProperty('--rc', col.value);
            box.querySelector('.rl-ratio').textContent = 'Kontrast ' + r.toFixed(1).replace('.', ',') + ':1';
            const w = box.querySelector('[data-rl-warn]'); if (w) w.hidden = r >= 4.5;
        }
        if (col) col.addEventListener('input', colorUpd);
        $$('[data-rl-preset]', form).forEach(b => b.addEventListener('click', () => { if (!col) return; col.value = b.dataset.rlPreset; colorUpd(); check(); }));

        // Berechtigungen: Suche + „Berechtigungen löschen“ je Gruppe
        const ps = $('[data-rl-psearch]', form);
        if (ps) ps.addEventListener('input', () => {
            const q = ps.value.toLowerCase().trim();
            $$('.rl-pg', form).forEach(g => {
                let any = false;
                $$('.rl-perm', g).forEach(p => { const ok = q === '' || (p.dataset.q || '').includes(q); p.hidden = !ok; any = any || ok; });
                g.hidden = !any;
                if (q !== '' && any && g.tagName === 'DETAILS') g.open = true;   // Treffer aufklappen
            });
        });
        // „x von y an“ je Kategorie
        const cnt = () => $$('.rl-pg', form).forEach(g => { const n = $('[data-rl-n]', g); if (!n) return; const all = $$('input[type=checkbox][name="perms[]"]', g); n.textContent = all.filter(c => c.checked).length + ' von ' + n.dataset.rlN + ' an'; });
        form.addEventListener('change', cnt);
        $$('[data-rl-clear]', form).forEach(b => b.addEventListener('click', () => {
            $$('input[type=checkbox]:not(:disabled)', b.closest('.rl-pg')).forEach(c => { c.checked = false; });
            cnt(); check();
        }));
    }

    // Knopf erst aktiv, wenn „Verstanden“ angekreuzt ist (der Server prüft es trotzdem)
    document.addEventListener('change', e => { const c = e.target; if (c && c.dataset && c.dataset.rlNeed) { const b = document.querySelector(c.dataset.rlNeed); if (b) b.disabled = !c.checked; } });

    // Esc schließt die Bearbeitung (nicht in Eingabefeldern, nicht bei offenem Menü)
    const close = $('[data-rl-close]');
    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        const open = $$('details.rl-add[open], details.rl-menu[open]');
        if (open.length) { open.forEach(d => { d.open = false; const s = d.querySelector('summary'); if (s) s.focus(); }); return; }
        if (close && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName)) location.href = close.href;
    });

    // Ziehen & Ablegen (Tastatur: ↑/↓-Knöpfe je Rolle)
    const list = $('#rlRoles'), order = $('#rlOrder');
    if (list && order) {
        let drag = null;
        $$('.rl-item[data-movable]', list).forEach(li => {
            li.addEventListener('dragstart', e => { drag = li; li.classList.add('is-drag'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', li.dataset.id); });
            li.addEventListener('dragend', () => { li.classList.remove('is-drag'); $$('.is-drop', list).forEach(x => x.classList.remove('is-drop')); drag = null; });
        });
        $$('.rl-item', list).forEach(li => {
            li.addEventListener('dragover', e => { if (!drag || li === drag) return; e.preventDefault(); $$('.is-drop', list).forEach(x => x.classList.remove('is-drop')); li.classList.add('is-drop'); });
            li.addEventListener('drop', e => {
                if (!drag || li === drag) return;
                e.preventDefault();
                list.insertBefore(drag, li);
                $$('input[name="ids[]"]', order).forEach(x => x.remove());
                $$('.rl-item', list).forEach(x => { const h = document.createElement('input'); h.type = 'hidden'; h.name = 'ids[]'; h.value = x.dataset.id; order.appendChild(h); });
                order.submit();
            });
        });
    }
})();
