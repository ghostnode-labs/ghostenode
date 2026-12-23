/* Nach dem Abmelden (index.php?abgemeldet=1): das Push-Abo dieses Browsers beenden – sonst kämen Meldungen des Kontos weiter an. Der Server
 * entfernt das Abo beim nächsten Zustellversuch (410). SPDX-License-Identifier: AGPL-3.0-only */
'use strict';
if ('serviceWorker' in navigator) navigator.serviceWorker.getRegistration().then(r => r && r.pushManager ? r.pushManager.getSubscription() : null).then(s => s ? s.unsubscribe() : null).catch(() => {});
history.replaceState(null, '', location.pathname);
