/* SPDX-License-Identifier: AGPL-3.0-only
 * Zusätzliche Übersetzungen, die nur auf der jeweiligen Seite stehen (<script type="application/json" class="gn-dict-extra">), ins geladene
 * Wörterbuch einhängen – gleiche Art wie beim übrigen Wörterbuch. Eigene Umsetzung. */
(function () {
    'use strict';
    const words = () => {
        document.querySelectorAll('script.gn-dict-extra').forEach(s => {
            let j; try { j = JSON.parse(s.textContent); } catch (e) { return; }
            const d = window.SiteDict || (window.SiteDictExtra = window.SiteDictExtra || {});
            Object.entries(j).forEach(([l, m]) => { d[l] = Object.assign({}, d[l] || {}, m); });
        });
        if (window.GnI18n && window.GnI18n.lang !== 'de') window.GnI18n.set(window.GnI18n.lang);
    };
    words();
    window.addEventListener('load', words);
})();
