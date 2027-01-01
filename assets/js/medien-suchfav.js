// SPDX-License-Identifier: AGPL-3.0-only
// Medien-Seite (beide Ansichten): Suchen und Suchbegriffe favorisieren. Stern am Suchfeld, Zeile „Favoriten“, Stern an Schlagwörtern und
// gespeicherten Suchen, lesbare Darstellung einer Suche. Alles Besondere (Quellen, Beschriftungen, Suche starten) reicht die Ansicht hinein;
// was gemerkt werden darf, prüft der Server (inc/modules/medien_sfav.php). Benutzt von den Skripten beider Ansichten (window.mdSuchfav).
'use strict';
(() => {
    const ZEIGEN = 12;
    const SORT = { new: 'neueste', score: 'beste Bewertung', favs: 'meiste Favoriten', random: 'zufällig' };
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const teile = q => String(q || '').split(/[\s,]+/).filter(Boolean);
    const norm = q => teile(String(q || '').toLowerCase()).join(' ');
    const schluessel = (e, q) => [e.provider, q, e.order || '', e.rating || '', e.folder || '', e.kind || ''].join('\n');
    const wort = v => { const t = String(v ?? ''); return /^@|:\/\//.test(t) ? t : t.replace(/_/g, ' '); };   // Anzeige: Unterstriche als Leerzeichen (Konten und Adressen bleiben)
    const kuerzen = (q, n = 60) => { if (q.length <= n) return q; const p = q.slice(0, n + 1).lastIndexOf(' '); return p > 0 ? q.slice(0, p).replace(/[ ,]+$/, '') : q.slice(0, n); };
    /** Name von selbst aus der Suche entstanden? (auch alte, mitten im Begriff abgeschnittene) */
    function autoName(name, q, quelle) {
        const n = String(name || '').trim().toLowerCase(), l = String(q || '').toLowerCase();
        if (!n || norm(n) === norm(l)) return true;
        if (!l) return n === 'suche' || n === String(quelle || '').toLowerCase();
        return n === l.slice(0, 60).trim() || n === kuerzen(l);
    }
    const chips = q => '<span class="sf-chips">' + (teile(q).length ? teile(q).map(t => '<span class="sf-w" data-no-i18n>' + esc(wort(t)) + '</span>').join('') : '<span class="sf-w sf-leer">neueste</span>') + '</span>';

    function create(o) {
        let data = o.data || null;   // null: kein Stern (Gäste, ohne Recht)
        let bearbeiten = false, alle = false, kette = Promise.resolve();
        const quelle = id => o.src(id) || { name: id, img: '' };
        const geht = p => !!data && data.ok.includes(p);
        // bei Schlagwort-Quellen zählen (wie auf dem Server) nur die ersten 12 Wörter
        const kennung = e => { const q = norm(e.q); return schluessel(e, data.tags.includes(e.provider) ? q.split(' ').slice(0, 12).join(' ') : q); };
        const istSuche = e => !!data && data.s.some(x => kennung(x) === kennung(e));
        const istBegriff = t => !!data && data.t.some(x => x.term === String(t).toLowerCase());
        const bild = id => { const q = quelle(id); return q.img ? '<img class="gn-pi" src="' + esc(q.img) + '" width="18" height="18" alt="">' : ''; };
        const angaben = e => [e.rating && (o.ratings || {})[e.rating], e.order && ((o.sorts && o.sorts(e.provider)) || SORT)[e.order]].filter(Boolean);
        const meta = (e, mitQuelle) => (mitQuelle ? [bild(e.provider) + '<span data-no-i18n>' + esc(quelle(e.provider).name) + '</span>'] : []).concat(angaben(e).map(t => '<span>' + esc(t) + '</span>')).join('<span class="sf-punkt" aria-hidden="true">·</span>');
        const voll = e => [quelle(e.provider).name].concat(angaben(e), e.q || []).join(' · ');
        const stern = () => gnUi('stern');

        const api = {
            autoName,
            /** gespeicherte Suche lesbar: eigener Name (falls vergeben), Begriffe einmal, Quelle und Angaben in Klartext */
            beschreiben(e) {
                return '<span class="sf-info" title="' + esc(e.q || '') + '">' + (autoName(e.name, e.q, quelle(e.provider).name) ? '' : '<b data-no-i18n>' + esc(e.name) + '</b>')
                    + chips(e.q) + '<small class="sf-meta">' + meta(e, true) + '</small></span>';
            },
            /** Stern „zu den Favoriten“ an einer gespeicherten Suche ('' = Quelle ohne Favoriten) */
            sternSuche(e) {
                if (!geht(e.provider)) return '';
                return '<button type="button" class="sf-btn sf-stern" data-sfentry="' + esc(JSON.stringify(e)) + '" aria-pressed="' + istSuche(e) + '" aria-label="Zu den Favoriten" title="Zu den Favoriten">' + stern() + '</button>';
            },
            /** kleiner Stern an einem Schlagwort in der Großansicht */
            sternBegriff(t, provider) {
                if (!geht(provider)) return '';
                return '<button type="button" class="sf-btn sf-stern sf-klein" data-sfterm="' + esc(t) + '" aria-pressed="' + istBegriff(t) + '" aria-label="Begriff favorisieren" title="Begriff favorisieren">' + stern() + '</button>';
            },
            sync() {},
        };
        if (!data) return api;

        // ---------- Stern am Suchfeld und Menü „einzelne Begriffe“
        const feld = document.createElement('div'), gruppe = document.createElement('span'), knopf = document.createElement('button'), mehrere = document.createElement('button'), menu = document.createElement('div');
        feld.className = 'sf-field'; gruppe.className = 'sf-group';
        knopf.type = 'button'; knopf.className = 'sf-btn sf-stern sf-haupt'; knopf.innerHTML = stern(); knopf.setAttribute('aria-label', 'Suche favorisieren'); knopf.setAttribute('aria-pressed', 'false');
        mehrere.type = 'button'; mehrere.className = 'sf-btn sf-mehrere'; mehrere.textContent = 'Begriffe'; mehrere.title = 'Einzelne Begriffe favorisieren'; mehrere.setAttribute('aria-expanded', 'false'); mehrere.hidden = true;
        menu.className = 'sf-menu'; menu.hidden = true; menu.setAttribute('role', 'group'); menu.setAttribute('aria-label', 'Einzelne Begriffe favorisieren');
        o.anchor.before(feld); gruppe.append(knopf, mehrere, menu); feld.append(o.anchor, gruppe);

        const row = document.createElement('div');
        row.className = 'sf-row'; row.hidden = true; row.setAttribute('role', 'group'); row.setAttribute('aria-label', 'Favoriten');
        const arten = o.form.parentNode.querySelector('.md-arten');
        (arten || o.form).after(row);

        const begriffe = () => [...new Set(teile(o.input.value.toLowerCase()))];
        function menuZeigen(auf) {
            menu.hidden = !auf; mehrere.setAttribute('aria-expanded', String(auf));
            if (auf) menuFuellen();
        }
        function menuFuellen() {
            menu.innerHTML = begriffe().map(t => '<button type="button" class="sf-btn sf-stern sf-wahl" data-sfterm="' + esc(t) + '" aria-pressed="' + istBegriff(t) + '">' + stern() + '<span data-no-i18n>' + esc(wort(t)) + '</span></button>').join('');
        }
        function sync() {
            const s = o.snapshot(), ok = geht(s.provider);
            knopf.disabled = !ok;
            knopf.setAttribute('aria-pressed', String(ok && istSuche(s)));
            knopf.title = ok ? 'Suche favorisieren' : 'Bei dieser Quelle gibt es keine Favoriten';
            const b = begriffe();
            mehrere.hidden = !ok || b.length < 2;
            if (mehrere.hidden) menuZeigen(false);
            const drin = new Set(b);
            row.querySelectorAll('[data-sfpick]').forEach(x => x.setAttribute('aria-pressed', String(drin.has(x.dataset.sfpick))));
        }
        /** alle Sterne an Einträgen und Schlagwörtern nachziehen */
        function markieren() {
            document.querySelectorAll('[data-sfentry]').forEach(b => b.setAttribute('aria-pressed', String(istSuche(JSON.parse(b.dataset.sfentry)))));
            document.querySelectorAll('[data-sfterm]').forEach(b => b.setAttribute('aria-pressed', String(istBegriff(b.dataset.sfterm))));
        }

        // ---------- Zeile „Favoriten“
        function eintrag(typ, e, i, n) {
            const k = typ + ':' + e.id;
            const inhalt = typ === 's'
                ? '<button type="button" class="sf-btn sf-such" data-sfrun="' + esc(e.id) + '" data-k="' + k + ':a" title="' + esc(voll(e)) + '">' + bild(e.provider) + '<span class="sf-sr" data-no-i18n>' + esc(quelle(e.provider).name) + '</span>' + chips(e.q)
                    + (angaben(e).length ? '<small class="sf-meta">' + meta(e, false) + '</small>' : '') + '</button>'
                : '<button type="button" class="sf-btn sf-begriff" data-sfpick="' + esc(e.term) + '" data-k="' + k + ':a" aria-pressed="false" title="' + esc(e.term) + '"><span data-no-i18n>' + esc(wort(e.term)) + '</span></button>';
            const name = typ === 's' ? (teile(e.q).map(wort).join(' ') || 'neueste') : wort(e.term);
            const kl = (a, label, zeichen, aus) => '<button type="button" class="sf-btn sf-klein" data-sf' + a + ' data-typ="' + typ + '" data-id="' + esc(e.id) + '" data-k="' + k + ':' + zeichen + '" aria-label="' + label + '" title="' + label + '"' + (aus ? ' disabled' : '') + '>' + gnUi(zeichen) + '</button>';
            return '<span class="sf-item" role="group" aria-label="' + esc(name) + '">' + inhalt
                + (bearbeiten ? kl('move="-1"', 'Nach vorne', 'zurueck', i === 0) + kl('move="1"', 'Nach hinten', 'weiter', i === n - 1) + kl('del', 'Entfernen', 'kreuz') : '') + '</span>';
        }
        function zeile() {
            const fokus = row.contains(document.activeElement) ? document.activeElement.dataset.k : '';
            const liste = data.s.map((e, i) => eintrag('s', e, i, data.s.length)).concat(data.t.map((e, i) => eintrag('t', e, i, data.t.length)));
            row.hidden = !liste.length;
            if (!liste.length) bearbeiten = false;
            const viele = liste.length > ZEIGEN && !bearbeiten;
            row.innerHTML = liste.length ? '<span class="sf-kopf">Favoriten</span><div class="sf-list">' + (viele && !alle ? liste.slice(0, ZEIGEN) : liste).join('') + '</div>'
                + (viele ? '<button type="button" class="sf-btn sf-mehr" data-sfall data-k="mehr" aria-expanded="' + alle + '">' + (alle ? 'Weniger anzeigen' : 'Mehr anzeigen') + '</button>' : '')
                + '<button type="button" class="sf-btn sf-edit" data-sfedit data-k="edit" aria-pressed="' + bearbeiten + '">' + (bearbeiten ? 'Fertig' : 'Bearbeiten') + '</button>' : '';
            if (fokus) {   // Fokus bleibt beim selben Knopf; ist er weg oder gesperrt, beim Nachbarn
                const stamm = fokus.replace(/:[^:]*$/, ':');
                const z = [row.querySelector('[data-k="' + fokus + '"]:not([disabled])'), row.querySelector('[data-k^="' + stamm + '"]:not([disabled])'), row.querySelector('[data-k="edit"]'), knopf].find(x => x && !x.disabled);
                if (z) z.focus({ preventScroll: true });
            }
        }
        function neu() { zeile(); markieren(); if (!menu.hidden) { const a = menu.contains(document.activeElement) ? document.activeElement.dataset.sfterm : null; menuFuellen(); if (a !== null) { const z = [...menu.children].find(x => x.dataset.sfterm === a); if (z) z.focus(); } } sync(); }
        /** nacheinander senden: sonst überschreiben sich zwei schnelle Klicks */
        function senden(act, felder) {
            kette = kette.then(() => o.api(act, felder)).then(r => { data = r.sfav; if (r.msg) o.toast(r.msg); neu(); }).catch(x => o.toast(x.message, true));
        }

        knopf.addEventListener('click', () => senden('sfav_toggle', o.snapshot()));
        mehrere.addEventListener('click', () => { menuZeigen(menu.hidden); if (!menu.hidden && menu.firstChild) menu.firstChild.focus(); });
        gruppe.addEventListener('keydown', e => { if (e.key === 'Escape' && !menu.hidden) { e.preventDefault(); e.stopPropagation(); menuZeigen(false); mehrere.focus(); } });
        document.addEventListener('click', e => {
            if (!e.target.isConnected) return;   // schon neu gezeichnet
            if (!menu.hidden && !gruppe.contains(e.target)) menuZeigen(false);
            const en = e.target.closest('[data-sfentry]'), te = e.target.closest('[data-sfterm]');
            if (en) senden('sfav_toggle', JSON.parse(en.dataset.sfentry));
            else if (te) senden('sfav_term', { term: te.dataset.sfterm });
        });
        row.addEventListener('click', e => {
            e.stopPropagation();   // die Zeile wird neu gezeichnet – niemand sonst braucht diesen Klick
            const run = e.target.closest('[data-sfrun]'), pick = e.target.closest('[data-sfpick]'), mv = e.target.closest('[data-sfmove]'), del = e.target.closest('[data-sfdel]');
            if (!menu.hidden) menuZeigen(false);
            if (run) { const s = data.s.find(x => x.id === run.dataset.sfrun); if (s) { o.run(s); sync(); } }
            else if (pick) {
                const t = pick.dataset.sfpick, alt = teile(o.input.value), ohne = alt.filter(x => x.toLowerCase() !== t);
                o.input.value = (ohne.length < alt.length ? ohne : alt.concat(t)).join(' ');
                sync();
            } else if (mv) senden('sfav_move', { typ: mv.dataset.typ, id: mv.dataset.id, dir: mv.dataset.sfmove });
            else if (del) senden('sfav_delete', { typ: del.dataset.typ, id: del.dataset.id });
            else if (e.target.closest('[data-sfedit]')) { bearbeiten = !bearbeiten; zeile(); sync(); }
            else if (e.target.closest('[data-sfall]')) { alle = !alle; zeile(); sync(); }
        });
        o.input.addEventListener('input', () => { sync(); if (!menu.hidden) menuFuellen(); });
        o.form.addEventListener('change', () => sync());
        api.sync = sync;
        zeile(); sync();
        return api;
    }
    window.mdSuchfav = { create };
})();
