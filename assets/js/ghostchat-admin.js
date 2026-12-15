// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
document.addEventListener('submit', event => {
    const form = event.target;
    if (!form.matches('form.gc-change')) return;
    const confirmed = form.elements.namedItem('gc_confirm');
    confirmed.value = '';
    const question = form.querySelector('button').textContent.trim();
    const target = form.elements.namedItem('gc_id').value;
    if (!window.confirm(question + '?\n' + target + '\n' + form.elements.namedItem('gc_value').value)) {
        event.preventDefault();
        return;
    }
    confirmed.value = 'yes';
}, true);
