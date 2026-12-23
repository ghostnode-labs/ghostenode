/* GhostPush in „Mein Bereich“: Kopierknöpfe und Rückfrage vor dem Entfernen (keine Inline-Skripte). SPDX-License-Identifier: AGPL-3.0-only */
'use strict';
document.addEventListener('click', e => {
    const c = e.target.closest('[data-gp-copy]');
    if (c && navigator.clipboard) navigator.clipboard.writeText(c.dataset.gpCopy).then(() => { const t = c.textContent; c.textContent = 'Kopiert'; setTimeout(() => { c.textContent = t; }, 1500); }).catch(() => {});
    const r = e.target.closest('[data-gp-confirm]');
    if (r && !window.confirm(r.dataset.gpConfirm)) e.preventDefault();
});
