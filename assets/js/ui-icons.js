/* GhostNode – Bedien-Zeichen im Browser (Gegenstück zu gn_ui() in inc/core/uiicons.php). Sprite: assets/img/ui.svg.
 * gnUi(name) → HTML-Text für innerHTML; gnUiEl(name) → fertiges Element (createElementNS/<use>, ohne innerHTML). */
(function () {
    const NS = 'http://www.w3.org/2000/svg';
    const me = document.currentScript && document.currentScript.src || '';
    const base = 'assets/img/ui.svg' + (me.match(/\?.*$/) || [''])[0];
    const safe = n => String(n).replace(/[^a-z0-9-]/g, '');
    window.gnUi = n => '<svg class="gn-ui" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="' + base + '#' + safe(n) + '"></use></svg>';
    window.gnUiEl = n => {
        const s = document.createElementNS(NS, 'svg'), u = document.createElementNS(NS, 'use');
        for (const [k, v] of [['class', 'gn-ui'], ['width', '1em'], ['height', '1em'], ['aria-hidden', 'true'], ['focusable', 'false']]) s.setAttribute(k, v);
        u.setAttribute('href', base + '#' + safe(n)); s.append(u); return s;
    };
})();
