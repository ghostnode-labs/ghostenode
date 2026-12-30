/* SPDX-License-Identifier: AGPL-3.0-only
 * Medien – gemeinsame Auswahl (nur im HTML, wenn mindestens eine Aktion erlaubt ist): Häkchen an den Kacheln, ein Kasten rechts mit Anzahl,
 * Aktionen, der Liste „Zuletzt“ und Verweisen, dazu eine schmale Leiste unten, solange der Kasten nicht zu sehen ist. Kennt selbst keine
 * Aktion: die melden sich über window.mdAuswahl an. Arbeitet nur über die Raster (box._list). Ob ein Beitrag zu einer Aktion passt, sagt allein
 * die Aktion anhand dessen, was der Beitrag mitbringt – nie nach seiner Quelle. Der Server prüft jede Aktion selbst. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    const kasten = $('#mdwBox');
    if (!kasten) return;
    const GRIDS = '#mdResults, #mdFavs, #results, #favBox';
    const HOECHSTENS = 5;      // Zeilen in „Zuletzt“
    const el = (tag, props, kids) => {
        const n = Object.assign(document.createElement(tag), props || {});
        (kids || []).forEach(k => n.append(k));
        return n;
    };
    const icon = name => window.gnUiEl ? window.gnUiEl(name) : document.createTextNode('');
    const btn = (text, cls, fn) => { const b = el('button', { type: 'button', className: 'btn btn-sm ' + (cls || ''), textContent: text }); if (fn) b.addEventListener('click', fn); return b; };
    const setText = (n, v) => { if (n.textContent !== v) n.textContent = v; };
    const key = p => p.provider + ':' + p.id;

    const sel = new Map();     // provider:id -> Beitrag; bleibt beim Nachladen und bei neuer Suche (Seitenwechsel Seitenwechsel: neu)
    const aktionen = [], verweise = new Map(), quellen = new Map();
    let anker = null, sichtbar = false, meldung = '', meldungTimer = 0;

    // ---------- Kopf und Aktionen (Kasten und untere Leiste)
    const zahl = el('span', { className: 'mdw-count' }), leer = el('p', { className: 'mdw-leer', textContent: kasten.dataset.leer || '' });
    zahl.setAttribute('role', 'status');
    const bAlle = btn('Alle sichtbaren', 'mdw-alle', () => { wraps().forEach(w => sel.set(key(w._post), w._post)); malen(); });
    const bLeeren = btn('Auswahl leeren', 'mdw-leeren', () => leeren());
    $('#mdwKopf').append(el('div', { className: 'mdw-zeile' }, [zahl, bAlle, bLeeren]), leer);

    const unten = el('div', { className: 'mdw-bar', hidden: true });
    unten.setAttribute('role', 'group');
    unten.setAttribute('aria-label', 'Auswahl');
    const uZahl = el('span', { className: 'mdw-count' }), uMsg = el('p', { className: 'mdw-msg' });
    uMsg.setAttribute('role', 'status');
    const uKnoepfe = el('div', { className: 'mdw-zeile' }), uHinweise = el('div', { className: 'mdw-hinweise' });
    const uLeeren = btn('', 'mdw-x', () => leeren());
    uLeeren.append(icon('kreuz'));
    uLeeren.setAttribute('aria-label', 'Auswahl leeren');
    uLeeren.title = 'Auswahl leeren';
    uKnoepfe.append(uZahl);
    unten.append(uKnoepfe, uHinweise, uMsg);
    ($('.mdl-main') || document.body).append(unten);
    if ('IntersectionObserver' in window) new IntersectionObserver(en => { sichtbar = en[en.length - 1].isIntersecting; leiste(); }).observe($('#mdwAktionen'));

    function knoepfe(a) {
        const gold = aktionen.length ? '' : 'btn-gold';   // eine Hauptaktion je Ansicht
        const bauen = () => {
            const t = document.createTextNode(a.text);
            const b = btn('', 'mdw-akt ' + gold, () => { const l = [...sel.values()].filter(a.kann); if (l.length) a.tun(l, b); });
            b.dataset.akt = a.id;
            b.append(icon(a.symbol), ' ', t);
            b._t = t;
            return b;
        };
        a._knopf = bauen();
        a._hinweis = el('p', { className: 'mdw-hinweis', hidden: true });
        const teil = el('div', { className: 'mdw-teil' }, [a._knopf, a._hinweis]);
        if (a.zusatz) teil.append(a.zusatz);
        $('#mdwAktionen').append(teil);
        a._unten = bauen();
        a._uHinweis = el('p', { className: 'mdw-hinweis', hidden: true });
        uKnoepfe.append(a._unten);
        uHinweise.append(a._uHinweis);
        uKnoepfe.append(uLeeren);
    }
    function leiste() {
        unten.hidden = sichtbar || (!sel.size && !meldung);
        uKnoepfe.hidden = !sel.size;
        uHinweise.hidden = !sel.size;
    }

    // ---------- Kacheln: oben rechts das Häkchen (und Zeichen), mittig die Schnellknöpfe
    const wraps = () => $$(GRIDS).flatMap(b => $$('.md-wrap', b)).filter(w => w._post && w.offsetParent !== null && $(':scope > .mdw-ecke > .mdw-tick', w));
    function kacheln(box) {
        const list = box._list || [];
        $$('[data-i]', box).forEach(tile => {
            const p = list[+tile.dataset.i];
            if (!p) return;
            const passt = aktionen.filter(a => a.kann(p));
            if (!passt.length) return;
            let w = tile.parentNode;
            if (w === box) { w = el('div'); tile.replaceWith(w); w.append(tile); }
            w.classList.add('md-wrap');
            w._post = p;
            const alt = sel.get(key(p));
            if (alt && alt !== p) sel.set(key(p), Object.assign({}, alt, p));   // frische Belege übernehmen
            if ($(':scope > .mdw-ecke', w)) return;
            const ecke = el('div', { className: 'mdw-ecke' }), mitte = el('div', { className: 'mdw-mitte' });
            const tick = el('button', { type: 'button', className: 'mdw-tick' }, [icon('haken')]);
            tick.setAttribute('aria-label', 'Auswählen: ' + p.provider + ' ' + p.id);
            tick.setAttribute('aria-pressed', 'false');
            tick.addEventListener('click', e => { e.stopPropagation(); waehlen(w, e.shiftKey); });
            ecke.append(tick);
            passt.forEach(a => { if (a.kachel) a.kachel(mitte, p, ecke); });
            w.append(ecke, mitte);
        });
        malen();
    }
    function waehlen(w, bereich) {
        const k = key(w._post), an = !sel.has(k), alle = wraps(), b = alle.indexOf(w), a = alle.findIndex(x => key(x._post) === anker);
        const ziel = bereich && sel.size && a >= 0 && b >= 0 ? alle.slice(Math.min(a, b), Math.max(a, b) + 1) : [w];
        ziel.forEach(x => { if (an) sel.set(key(x._post), x._post); else sel.delete(key(x._post)); });
        anker = k;
        malen();
    }
    function leeren() { sel.clear(); anker = null; malen(); }

    function malen() {
        $$('.md-wrap').forEach(w => {
            if (!w._post) return;
            const t = $(':scope > .mdw-ecke > .mdw-tick', w), an = sel.has(key(w._post));
            w.classList.toggle('on', an);
            if (t) t.setAttribute('aria-pressed', an ? 'true' : 'false');
        });
        setText(zahl, sel.size + ' ausgewählt');
        setText(uZahl, sel.size + ' ausgewählt');
        leer.hidden = !!sel.size;
        bLeeren.disabled = !sel.size;
        const alle = [...sel.values()];
        aktionen.forEach(a => {
            const passt = alle.filter(a.kann), rest = alle.length - passt.length;
            const grund = passt.length && a.aus ? a.aus(passt) : '';
            const text = grund && typeof grund === 'string' ? grund : rest && a.nicht ? a.nicht(rest) : '';
            const label = a.text + (rest && passt.length ? ' (' + passt.length + ')' : '');
            [[a._knopf, a._hinweis], [a._unten, a._uHinweis]].forEach(([b, h]) => {
                setText(b._t, label);
                b.disabled = !passt.length || !!grund;
                setText(h, text);
                h.hidden = !text;
            });
            if (a.malen) a.malen();
        });
        leiste();
    }

    // ---------- Meldungen (eine Zeile im Kasten und in der unteren Leiste)
    function melden(text, schlecht, nurUnten) {   // nurUnten: Bestätigung nur dort, im Kasten steht der Auftrag schon in der Liste
        clearTimeout(meldungTimer);
        meldung = text || '';
        setText($('#mdwMsg'), nurUnten ? '' : meldung);
        setText(uMsg, meldung);
        [$('#mdwMsg'), uMsg].forEach(n => n.classList.toggle('bad', !!schlecht));
        if (meldung) meldungTimer = setTimeout(() => melden(''), schlecht ? 12000 : 6000);
        leiste();
    }

    // ---------- „Zuletzt“: eine Liste für alles, neueste oben
    const ul = $('#mdwListe'), block = $('#mdwZuletzt'), stand = $('#mdwStand'), rest = el('p', { className: 'mdw-hinweis', hidden: true });
    block.append(rest);
    const zeilen = new Map();   // Schlüssel -> li (bleibt stehen, damit Balken gleiten und der Fokus hält)
    let weg = [], ablauf = 0;
    try { weg = JSON.parse(localStorage.getItem('mdw-weg') || '[]') || []; } catch (e) { weg = []; }
    const marke = (q, r) => q + ':' + r.id + (r.art === 'fehler' ? ':' + r.zeit : '');
    function ausblenden(k) {   // nur in diesem Browser; Verlauf und Rechte bleiben unberührt
        weg = weg.filter(x => x !== k).concat(k).slice(-200);
        try { localStorage.setItem('mdw-weg', JSON.stringify(weg)); } catch (e) { /* dann nur bis zum Neuladen */ }
        zeichnen();
    }
    const uhr = t => t ? new Date(t * 1000).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) : '';
    function neu(k) {
        const li = el('li');
        li.dataset.k = k;
        const kopf = el('div', { className: 'mdw-rkopf' }, [el('span', { className: 'mdw-sym' }), el('b'), el('span', { className: 'mdw-st' })]);
        const meta = el('small', { className: 'mdw-meta' }, [el('span'), el('span')]);
        meta.firstChild.dataset.noI18n = ''; meta.lastChild.dataset.noI18n = '';
        li.append(kopf, meta, el('small', { className: 'mdw-teile' }), el('small', { className: 'mdw-grund' }), el('div', { className: 'mdw-zeile' }));
        [li._sym, li._titel, li._st] = kopf.children;
        [, li._meta, li._teile, li._grund, li._knoepfe] = li.children;
        return li;
    }
    function fuellen(li, r, k) {
        li.className = 'mdw-' + r.art;
        const sym = r.art === 'fehler' ? 'warnung' : r.symbol;
        if (li._symName !== sym) { li._symName = sym; li._sym.replaceChildren(icon(sym)); }
        if (r.fest) li._titel.dataset.noI18n = ''; else delete li._titel.dataset.noI18n;   // Dateinamen nie übersetzen
        setText(li._titel, r.titel);
        setText(li._st, r.stand || '');
        setText(li._meta.firstChild, r.ziel || '');
        setText(li._meta.lastChild, uhr(r.zeit));
        const lauf = r.art === 'laeuft' && r.balken;
        if (lauf && !li._bar) {
            li._bar = el('div', { className: 'mda-prog' }, [el('span')]);
            li._bar.setAttribute('role', 'progressbar');
            li._bar.setAttribute('aria-label', r.titel);
            li._bar.setAttribute('aria-valuemin', '0');
            li._bar.setAttribute('aria-valuemax', '100');
            li.insertBefore(li._bar, li._teile);
        } else if (!lauf && li._bar) { li._bar.remove(); li._bar = null; }
        if (li._bar) {
            const bekannt = r.prozent !== null && r.prozent !== undefined;
            li._bar.classList.toggle('offen', !bekannt);
            li._bar.firstChild.style.width = bekannt ? r.prozent + '%' : '';
            if (bekannt) li._bar.setAttribute('aria-valuenow', r.prozent); else li._bar.removeAttribute('aria-valuenow');
        }
        const teile = (r.teile || []).filter(Boolean);
        if (li._teileSig !== teile.join('|')) { li._teileSig = teile.join('|'); li._teile.replaceChildren(...teile.map(t => el('span', { textContent: t }))); }
        li._teile.hidden = !teile.length;
        setText(li._grund, r.grund || '');
        li._grund.hidden = !r.grund;
        const akt = (r.aktionen || []).concat(r.art === 'fehler' ? [{ text: 'Ausblenden', tun: () => ausblenden(k) }] : []);
        const sig = akt.map(a => a.text).join('|');
        li._akt = akt;
        if (li._sig !== sig) {
            li._sig = sig;
            li._knoepfe.replaceChildren(...akt.map((a, i) => btn(a.text, '', () => li._akt[i].tun())));
        }
    }
    function zeichnen() {
        clearTimeout(ablauf);
        const jetzt = Date.now(), alle = [];
        let naechste = 0;
        quellen.forEach((rows, q) => rows.forEach(r => {
            const k = marke(q, r);
            if (r.art === 'fehler' && weg.includes(k)) return;
            if (r.art === 'fertig') {
                if (!(r.bis > jetzt)) return;
                naechste = naechste ? Math.min(naechste, r.bis) : r.bis;
            }
            alle.push({ r, k });
        }));
        const rang = { laeuft: 0, fehler: 1, fertig: 2 };
        const zeigen = [...alle].sort((a, b) => rang[a.r.art] - rang[b.r.art] || b.r.zeit - a.r.zeit).slice(0, HOECHSTENS).sort((a, b) => b.r.zeit - a.r.zeit);
        const da = new Set(zeigen.map(x => x.k));
        zeilen.forEach((li, k) => { if (!da.has(k)) { li.remove(); zeilen.delete(k); } });
        zeigen.forEach((x, i) => {
            let li = zeilen.get(x.k);
            if (!li) { li = neu(x.k); zeilen.set(x.k, li); }
            fuellen(li, x.r, x.k);
            if (ul.children[i] !== li) ul.insertBefore(li, ul.children[i] || null);
        });
        const mehr = alle.filter(x => x.r.art === 'fehler' && !da.has(x.k)).length;
        rest.hidden = !mehr;
        setText(rest, mehr ? mehr + ' weitere im Verlauf' : '');
        block.hidden = !zeigen.length && ![...stand.children].some(n => !n.hidden);
        if (naechste) ablauf = setTimeout(zeichnen, naechste - jetzt + 50);
    }

    window.mdAuswahl = {
        /** { id, text, symbol, kann(post), tun(posts, knopf), nicht(rest) → Hinweis, aus(posts) → Grund oder true, zusatz, kachel(mitte, post, ecke), malen() } */
        aktion(a) { knoepfe(a); aktionen.push(a); $$(GRIDS).forEach(kacheln); },
        /** Verweis unter der Liste; gleicher Schlüssel = ein Knopf, der alles Angemeldete nacheinander tut */
        verweis(k, text, tun) {
            if (verweise.has(k)) return void verweise.get(k).push(tun);
            const list = [tun];
            verweise.set(k, list);
            $('#mdwLinks').append(btn(text, 'mdw-link', () => list.forEach(f => f())));
        },
        /** Zeilen einer Quelle: { id, zeit, art: laeuft|fehler|fertig, symbol, titel, fest, ziel, stand, balken, prozent, teile, grund, bis, aktionen } */
        zuletzt(q, rows, kopf) {
            if (kopf && kopf.parentNode !== stand) stand.append(kopf);
            quellen.set(q, rows);
            zeichnen();
        },
        melden, leeren, malen,
        /** verwendete Beiträge abwählen */
        weg(posts) { posts.forEach(p => sel.delete(key(p))); malen(); },
    };
    $$(GRIDS).forEach(box => new MutationObserver(() => kacheln(box)).observe(box, { childList: true }));
    // Panik-Taste: Auswahl sofort weg
    document.addEventListener('keydown', e => {
        const f = document.activeElement;
        if (e.shiftKey && (e.key === 'P' || e.key === 'p') && !(f && (f.isContentEditable || /^(INPUT|TEXTAREA)$/.test(f.tagName)))) leeren();
    }, true);
    malen();
})();
