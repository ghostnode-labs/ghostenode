// SPDX-License-Identifier: AGPL-3.0-only
/*
 * ⬆️ GhostNode Update-Freigabe – Skript der statischen Seite https://freigabe.<DOMAIN> (eigene Umsetzung, kein Inline-Skript, nur textContent).
 *   #a=<id>  Angebot a/<id>.json (vom Root-Agent): zeigen, navigator.credentials.get (rpId freigabe.<DOMAIN>, Nutzerprüfung Pflicht)
 *   #r=<id>  Registrierung r/<id>.json (von root): navigator.credentials.create, Fingerabdruck (SHA-256 des SPKI) HIER berechnen und zeigen
 * Die Antwort geht als text/plain an den Ablage-Endpunkt der Webseite (speichert nur) – geprüft wird sie vom Root-Agent.
 * Gelesen (nur zur Orientierung): W3C Web Authentication Level 2 – §5.1.3 getPublicKey(), §5.4/§5.5 Optionen für create/get.
 */
(function () {
    'use strict';
    var $ = function (id) { return document.getElementById(id); };
    function b64uToBuf(s) {
        s = String(s || '').replace(/-/g, '+').replace(/_/g, '/');
        while (s.length % 4) s += '=';
        var bin = atob(s), out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
        return out.buffer;
    }
    function bufToB64u(buf) {
        var b = new Uint8Array(buf || new ArrayBuffer(0)), s = '';
        for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]);
        return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function status(text, kind) { var el = $('status'); el.textContent = text; el.hidden = !text; el.className = 'status' + (kind ? ' ' + kind : ''); }
    function zeit(ts) { var d = new Date(ts * 1000); return d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }); }
    function laden(pfad) {
        return fetch(pfad, { cache: 'no-store', credentials: 'omit' }).then(function (r) {
            if (!r.ok) throw new Error('Vorgang nicht gefunden oder schon abgeschlossen/abgelaufen.');
            return r.json();
        });
    }
    function senden(url, daten) {
        if (!/^https:\/\/[a-z0-9.-]+\/freigabe-ablage\.php$/.test(url)) return Promise.reject(new Error('Ablage-Adresse ungültig.'));
        return fetch(url, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain' }, body: JSON.stringify(daten) })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok || !j.ok) throw new Error(j.error || ('Ablage fehlgeschlagen (HTTP ' + r.status + ').')); return j; }); });
    }
    function fehler(e) {
        var n = e && e.name;
        if (n === 'NotAllowedError') return 'Abgebrochen oder nicht erlaubt – bitte noch einmal versuchen.';
        if (n === 'SecurityError') return 'Nur über https://' + location.host + ' möglich.';
        if (n === 'InvalidStateError') return 'Dieser Passkey ist schon eingetragen.';
        return (e && e.message) ? String(e.message) : 'Unbekannter Fehler.';
    }
    var h = /^#([ar])=([0-9a-f]{16})$/.exec(location.hash || '');
    var ok = !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);
    if (!h) return;
    if (!ok) { status('Dieser Browser kann keine Passkeys (oder die Seite ist nicht über https geöffnet).', 'schlecht'); return; }
    $('leer').hidden = true;

    if (h[1] === 'a') {
        laden('a/' + h[2] + '.json').then(function (j) {
            if (j.art !== 'freigabe' || j.rid !== h[2] || j.rp !== location.hostname) throw new Error('Angebot passt nicht zu dieser Seite.');
            $('f-label').textContent = String(j.label || j.teil);
            $('f-sha').textContent = String(j.sha); $('f-inst').textContent = String(j.installed);
            $('f-branch').textContent = String(j.branch); $('f-exp').textContent = zeit(j.exp);
            $('f-ahead').textContent = String(j.ahead) + ' insgesamt' + ((j.commits || []).length < j.ahead ? ', die neuesten ' + j.commits.length : '');
            var ol = $('f-commits');
            (j.commits || []).forEach(function (c) {
                var li = document.createElement('li'), code = document.createElement('code');
                code.textContent = String(c.sha).slice(0, 12); li.appendChild(code); li.appendChild(document.createTextNode(String(c.subject)));
                ol.appendChild(li);
            });
            $('freigabe').hidden = false;
            var btn = $('f-go');
            if (Date.now() / 1000 > j.exp) { btn.disabled = true; status('Dieses Angebot ist abgelaufen – bitte in der Zentrale neu anfragen.', 'schlecht'); return; }
            btn.addEventListener('click', function () {
                btn.disabled = true; status('Bitte mit dem Update-Passkey bestätigen (PIN/Fingerabdruck/Gesicht) …');
                navigator.credentials.get({ publicKey: { challenge: b64uToBuf(j.challenge), rpId: j.rp, timeout: 120000, userVerification: 'required',
                        allowCredentials: (j.creds || []).map(function (id) { return { type: 'public-key', id: b64uToBuf(id) }; }) } })
                    .then(function (c) {
                        if (!c) throw new Error('Abgebrochen.');
                        return senden(j.post, { t: 'a', rid: j.rid, id: bufToB64u(c.rawId), cdj: bufToB64u(c.response.clientDataJSON),
                            ad: bufToB64u(c.response.authenticatorData), sig: bufToB64u(c.response.signature) });
                    })
                    .then(function () { status('✅ Übermittelt – der Server prüft die Bestätigung selbst und installiert den Commit innerhalb einer Minute. Den Stand siehst du in der Zentrale.', 'gut'); })
                    .catch(function (e) { btn.disabled = false; status(fehler(e), 'schlecht'); });
            });
        }).catch(function (e) { status(fehler(e), 'schlecht'); });
        return;
    }

    laden('r/' + h[2] + '.json').then(function (j) {
        if (j.art !== 'registrierung' || j.id !== h[2] || j.rp !== location.hostname) throw new Error('Registrierung passt nicht zu dieser Seite.');
        $('r-rp').textContent = String(j.rp); $('r-exp').textContent = zeit(j.exp);
        $('reg').hidden = false;
        var btn = $('r-go');
        btn.addEventListener('click', function () {
            btn.disabled = true; status('Bitte den neuen Update-Passkey bestätigen (PIN/Fingerabdruck/Gesicht) …');
            var cred;
            navigator.credentials.create({ publicKey: { challenge: b64uToBuf(j.challenge), rp: { id: j.rp, name: String(j.rpName) },
                    user: { id: b64uToBuf(j.user.id), name: String(j.user.name), displayName: String(j.user.displayName) },
                    pubKeyCredParams: [{ type: 'public-key', alg: -7 }, { type: 'public-key', alg: -8 }, { type: 'public-key', alg: -257 }],
                    authenticatorSelection: { userVerification: 'required', residentKey: 'preferred' }, attestation: 'none', timeout: 180000,
                    excludeCredentials: (j.exclude || []).map(function (id) { return { type: 'public-key', id: b64uToBuf(id) }; }) } })
                .then(function (c) {
                    if (!c) throw new Error('Abgebrochen.');
                    if (typeof c.response.getPublicKey !== 'function' || !c.response.getPublicKey()) throw new Error('Dieser Browser gibt den öffentlichen Schlüssel nicht heraus – bitte einen aktuellen Browser benutzen.');
                    cred = c;
                    return crypto.subtle.digest('SHA-256', c.response.getPublicKey());
                })
                .then(function (d) {
                    var hex = Array.prototype.map.call(new Uint8Array(d), function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
                    $('r-fp').textContent = hex.replace(/(.{4})/g, '$1 ').trim();
                    $('r-fp-box').hidden = false;
                    return senden(j.post, { t: 'r', reg: j.id, id: bufToB64u(cred.rawId), cdj: bufToB64u(cred.response.clientDataJSON), att: bufToB64u(cred.response.attestationObject) });
                })
                .then(function () { status('✅ Übermittelt – vergleiche jetzt den Fingerabdruck mit dem Terminal.', 'gut'); })
                .catch(function (e) { btn.disabled = false; status(fehler(e), 'schlecht'); });
        });
    }).catch(function (e) { status(fehler(e), 'schlecht'); });
})();
