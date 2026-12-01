// SPDX-License-Identifier: AGPL-3.0-only
/* 9.8 Admin → Server → 🧱 Firewall: Vorlagen-Knöpfe füllen nur das Formular „Port freigeben“ (abgeschickt wird erst mit dem Knopf). */
(function () {
    const form = document.getElementById('svFwForm');
    if (!form) return;
    form.addEventListener('click', ev => {
        const b = ev.target.closest('button[data-fw-ports]');
        if (!b || b.disabled) return;
        ev.preventDefault();
        form.elements.ports.value = b.dataset.fwPorts || '';
        form.elements.comment.value = b.dataset.fwComment || '';
        const r = form.querySelector('input[name="proto"][value="' + (b.dataset.fwProto || 'tcp') + '"]');
        if (r) r.checked = true;
        form.elements.ports.focus();
    });
})();
