// SPDX-License-Identifier: AGPL-3.0-only
/* Medien: Verhalten der beiden Seitenleisten (Aufklappen auf schmalen Schirmen, ruhig während der Großansicht). Keine Inhalte, keine Daten. */
(function () {
    'use strict';
    const shell = document.querySelector('.mdl-shell');
    if (!shell) return;
    const left = shell.querySelector('.mdl-left'), right = shell.querySelector('.mdl-right');
    function set(btn, open) {
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (btn.dataset.for === 'left') shell.classList.toggle('side-open', open); else right.classList.toggle('open', open);
    }
    shell.querySelectorAll('.mdl-toggle').forEach(b => b.addEventListener('click', () => set(b, b.getAttribute('aria-expanded') !== 'true')));
    // Handy: nach der Wahl eines Bereichs oder einer Quelle klappt die linke Leiste wieder zu
    left.addEventListener('click', e => {
        if (!e.target.closest('[data-tab], [data-quelle]') || !matchMedia('(max-width: 700px)').matches) return;
        const b = left.querySelector('.mdl-toggle');
        set(b, false);
        b.focus({ preventScroll: true });
    });
    // Großansicht offen (aria-modal): die Leisten bleiben sichtbar, sind aber so lange nicht bedienbar
    const lb = document.querySelector('#lb, #mdLb');
    if (lb) new MutationObserver(() => [left, right].forEach(a => { if (a) a.inert = !lb.hidden; })).observe(lb, { attributes: true, attributeFilter: ['hidden'] });
})();
