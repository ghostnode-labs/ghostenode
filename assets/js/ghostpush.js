/* GhostPush in „Mein Bereich“: Kopierknöpfe, Rückfrage vor dem Entfernen und Anmeldung dieses Browsers (nur auf Knopfdruck; keine Inline-Skripte).
   SPDX-License-Identifier: AGPL-3.0-only */
'use strict';
document.addEventListener('click', e => {
    const c = e.target.closest('[data-gp-copy]');
    if (c && navigator.clipboard) navigator.clipboard.writeText(c.dataset.gpCopy).then(() => { const t = c.textContent; c.textContent = 'Kopiert'; setTimeout(() => { c.textContent = t; }, 1500); }).catch(() => {});
    const r = e.target.closest('[data-gp-confirm]');
    if (r && !window.confirm(r.dataset.gpConfirm)) e.preventDefault();
    const on = e.target.closest('[data-gp-webon]');
    if (on) gpWebOn(on);
});

async function gpWebOn(btn) {
    const form = btn.form, note = form.parentElement.querySelector('[data-gp-webmsg]');
    const say = t => { note.textContent = t; };
    if (!('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window)) return say('Dieser Browser kann keine Push-Meldungen.');
    try {
        if (await Notification.requestPermission() !== 'granted') return say('Benachrichtigungen wurden nicht erlaubt.');
        await navigator.serviceWorker.register('sw.js');
        const reg = await navigator.serviceWorker.ready;
        const k = form.dataset.gpWeb, raw = atob((k + '='.repeat((4 - k.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
        const sub = (await reg.pushManager.getSubscription())
            || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: Uint8Array.from(raw, ch => ch.charCodeAt(0)) });
        const ua = navigator.userAgent;
        const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iPhone/iPad' : /Windows/.test(ua) ? 'Windows' : /Mac/.test(ua) ? 'Mac' : 'Gerät';
        const br = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : '';
        form.elements.sub.value = JSON.stringify(sub.toJSON());
        form.elements.ua.value = os + (br ? ' · ' + br : '');
        form.submit();
    } catch (e) { say('Das hat nicht geklappt: ' + e.message); }
}
