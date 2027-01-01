// SPDX-License-Identifier: AGPL-3.0-only
// Medien-Seite (beide Ansichten): Auswahl nach Art – Alle, Bilder, Videos, GIFs. Filtert nur die schon gelieferten Treffer im Browser;
// was der Server liefert und sperrt, ändert sich dadurch nicht. Benutzt von medien.js und nsfw.js (window.mdArt).
'use strict';
(() => {
    const ARTEN = [['', 'Alle'], ['bild', 'Bilder'], ['video', 'Videos'], ['gif', 'GIFs']];
    const LEER = { bild: 'Hier sind noch keine Bilder dabei.', video: 'Hier sind noch keine Videos dabei.', gif: 'Hier sind noch keine GIFs dabei.' };
    const KEY = 'md-art', NACH = 4, GENUG = 8;   // höchstens so viele Seiten von selbst nachladen, bis so viele passende Treffer da sind
    let art = '', nach = 0, regel = () => '';   // regel: Sonderfälle der jeweiligen Ansicht → '' | 'bild' | 'video' | 'gif'
    try { const v = localStorage.getItem(KEY) || ''; if (ARTEN.some(a => a[0] === v)) art = v; } catch (e) {}

    /** Arten eines Beitrags (Galerien können mehrere haben) */
    function von(p) {
        const ext = String(p.ext || '').toLowerCase(), out = new Set();
        const fest = regel(p);
        if (fest) return new Set([fest]);
        (p.media || []).forEach(m => out.add(m.t === 'gif' || (m.t === 'image' && /\.gif(\?|$)/i.test(String(m.src || ''))) ? 'gif' : m.t === 'image' ? 'bild' : 'video'));
        if (!out.size) out.add(p.video ? 'video' : ext === 'gif' ? 'gif' : 'bild');
        return out;
    }
    const passt = p => !art || von(p).has(art);
    window.mdArt = {
        von,
        filter: list => art ? list.filter(passt) : list,
        aktiv: () => art !== '',
        leer: more => (LEER[art] || '') + (more ? ' Mit „Mehr laden“ weitersuchen.' : ''),
        neu: () => { nach = 0; },
        /** nach einer Antwort: soll von selbst noch eine Seite geholt werden? */
        nachladen: (n, more) => !!(art && more && n < GENUG && nach < NACH && ++nach),
        init(form, los, sonder) {
            if (sonder) regel = sonder;
            const row = document.createElement('div');
            row.className = 'md-cats md-arten'; row.setAttribute('role', 'group'); row.setAttribute('aria-label', 'Art');
            ARTEN.forEach(([k, name]) => {
                const b = document.createElement('button');
                b.type = 'button'; b.className = 'md-chip'; b.dataset.art = k; b.textContent = name; row.append(b);
            });
            const zeig = () => row.querySelectorAll('button').forEach(b => { const on = b.dataset.art === art; b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on)); });
            row.addEventListener('click', e => {
                const b = e.target.closest('[data-art]');
                if (!b || b.dataset.art === art) return;
                art = b.dataset.art; nach = 0;
                try { localStorage.setItem(KEY, art); } catch (x) {}
                zeig(); los();
            });
            zeig(); form.after(row);
        },
    };
})();
