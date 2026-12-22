/* GhostNode – Bedien-Zeichen im Browser (Gegenstück zu gn_ui() in inc/core/uiicons.php). Sprite: assets/img/ui.svg.
 * gnUi(name) → HTML-Text für innerHTML; gnUiEl(name) → fertiges Element (createElementNS/<use>, ohne innerHTML). */
(function () {
    const NS = 'http://www.w3.org/2000/svg';
    const me = document.currentScript && document.currentScript.src || '';
    const base = 'assets/img/ui.svg' + (me.match(/\?.*$/) || [''])[0];
    const MAP = /*MAP*/{};
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const safe = n => String(n).replace(/[^a-z0-9-]/g, '');
    window.gnUi = n => '<svg class="gn-ui" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="' + base + '#' + safe(n) + '"></use></svg>';
    window.gnUiEl = n => {
        const s = document.createElementNS(NS, 'svg'), u = document.createElementNS(NS, 'use');
        for (const [k, v] of [['class', 'gn-ui'], ['width', '1em'], ['height', '1em'], ['aria-hidden', 'true'], ['focusable', 'false']]) s.setAttribute(k, v);
        u.setAttribute('href', base + '#' + safe(n)); s.append(u); return s;
    };
    // wie gn_sym(): Name eines Zeichens oder bekanntes Emoji → Zeichen; alles andere (selbst gewählt) als maskierter Text
    window.gnSym = v => { const k = String(v || '').replace(/\uFE0F|[\u{1F3FB}-\u{1F3FF}]/gu, ''); return MAP.n.includes(k) ? window.gnUi(k) : MAP.e[k] ? window.gnUi(MAP.e[k]) : esc(v || ''); };
    // wie gn_klar(): Bildzeichen aus reinem Text nehmen (Auswahllisten, Überschriften aus alten Daten)
    window.gnKlar = v => String(v || '').replace(/(?:(?![©®™‼⁉↔↕↖↗↘↙↩↪▪▫▶◀◻◼◽◾✓✕✗★☆])\p{Extended_Pictographic}|[\u{1F1E6}-\u{1F1FF}])(?:\uFE0F|[\u{1F3FB}-\u{1F3FF}]|\u20E3|\u200D\p{Extended_Pictographic}|[\u{1F1E6}-\u{1F1FF}])* ?/gu, '').trim();
})();
