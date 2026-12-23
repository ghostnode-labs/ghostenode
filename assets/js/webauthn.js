// SPDX-License-Identifier: AGPL-3.0-only
/*
 * 9.7 Passkeys & Sicherheitsschlüssel (WebAuthn) im Browser – eigene Umsetzung ohne Bibliothek, Gegenstück zu webauthn.php.
 * Nach W3C Web Authentication Level 2/3 (navigator.credentials.create/get, base64url für alle Binärfelder).
 * Bausteine (alles über data-Attribute, kein Inline-Skript):
 *   [data-wa-need]                 nur sichtbar, wenn der Browser WebAuthn kann ([data-wa-unsupported] umgekehrt)
 *   button[data-wa-login="passwordless|second"]   Anmelden (Login-Seite / zweiter Schritt)
 *   button[data-wa-register]       neuen Schlüssel hinzufügen (Felder wa_name, wa_confirm im selben Formular)
 *   form[data-wa-confirm]          Bestätigung: Feld „confirm“ leer → erst mit Passkey bestätigen, dann absenden (wa_ok=1)
 *   button[data-wa-prove="passkey|key"]  eine Schlüssel-Art frisch bestätigen (Server-Bereich, Sicherheitsstufe) – Formular danach normal absenden
 *   [data-wa-status]               Meldungen (aria-live)
 */
(function () {
    'use strict';
    var T = function (s) { return typeof window.gnT === 'function' ? window.gnT(s) : s; };
    var ok = !!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.create && navigator.credentials.get && window.isSecureContext !== false);
    var csrf = '';

    function b64uToBuf(s) {
        s = String(s || '').replace(/-/g, '+').replace(/_/g, '/');
        while (s.length % 4) s += '=';
        var bin = atob(s), out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
        return out.buffer;
    }
    function bufToB64u(buf) {
        if (!buf) return '';
        var b = new Uint8Array(buf), s = '';
        for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]);
        return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function errText(e, kind, started, timeout) {
        var n = e && e.name;
        if (n === 'NotAllowedError') {
            if (timeout && Date.now() - started >= timeout - 1500) return T('Zeitüberschreitung – der Schlüssel hat nicht rechtzeitig geantwortet. Bitte noch einmal versuchen.');
            return T('Abgebrochen – oder der Browser hat die Anfrage nicht erlaubt. Bitte noch einmal versuchen.');
        }
        if (n === 'AbortError') return T('Abgebrochen.');
        if (n === 'InvalidStateError') return kind === 'create' ? T('Dieser Schlüssel ist für dein Konto schon eingetragen.') : T('Stick nicht erkannt – bitte einstecken bzw. an das Handy halten und erneut versuchen.');
        if (n === 'NotSupportedError') return T('Dein Browser oder Schlüssel unterstützt das nicht.');
        if (n === 'SecurityError') return T('Nur über die sichere Adresse der Webseite (https) möglich.');
        if (n === 'ConstraintError') return T('Der Schlüssel kann dich nicht prüfen (PIN/Fingerabdruck fehlt) – bitte am Schlüssel einrichten.');
        if (n === 'UnknownError') return T('Stick nicht erkannt oder der Schlüssel hat einen Fehler gemeldet.');
        return (e && e.message) ? String(e.message) : T('Unbekannter Fehler.');
    }

    function status(scope, text, bad) {
        var el = (scope && scope.querySelector && scope.querySelector('[data-wa-status]')) || document.querySelector('[data-wa-status]');
        if (!el) { if (text && bad) window.alert(text); return; }
        el.textContent = text || '';
        el.hidden = !text;
        el.classList.toggle('wa-bad', !!bad);
    }

    function api(a, body) {
        var h = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
        if (csrf) h['X-CSRF-Token'] = csrf;
        return fetch('webauthn.php?a=' + encodeURIComponent(a), { method: 'POST', credentials: 'same-origin', headers: h, body: JSON.stringify(body || {}) })
            .then(function (r) {
                return r.json().catch(function () { return { error: T('Antwort der Webseite unlesbar.') }; }).then(function (j) {
                    if (j && j.csrf) csrf = j.csrf;
                    if (!r.ok || (j && j.error)) { var e = new Error((j && j.error) || ('HTTP ' + r.status)); e.server = j || {}; throw e; }
                    return j;
                });
            });
    }

    function create(opt) {
        var o = Object.assign({}, opt);
        o.challenge = b64uToBuf(opt.challenge);
        o.user = Object.assign({}, opt.user, { id: b64uToBuf(opt.user.id) });
        o.excludeCredentials = (opt.excludeCredentials || []).map(function (c) { return Object.assign({}, c, { id: b64uToBuf(c.id) }); });
        var t0 = Date.now();
        return navigator.credentials.create({ publicKey: o }).then(function (c) {
            if (!c) throw new Error(T('Abgebrochen.'));
            var tr = [];
            try { tr = c.response.getTransports ? c.response.getTransports() : []; } catch (e) { tr = []; }
            return { id: c.id, rawId: bufToB64u(c.rawId), type: c.type, transports: tr,
                clientDataJSON: bufToB64u(c.response.clientDataJSON), attestationObject: bufToB64u(c.response.attestationObject) };
        }, function (e) { throw new Error(errText(e, 'create', t0, opt.timeout)); });
    }

    function get(opt) {
        var o = Object.assign({}, opt);
        o.challenge = b64uToBuf(opt.challenge);
        o.allowCredentials = (opt.allowCredentials || []).map(function (c) { return Object.assign({}, c, { id: b64uToBuf(c.id) }); });
        var t0 = Date.now();
        return navigator.credentials.get({ publicKey: o }).then(function (c) {
            if (!c) throw new Error(T('Abgebrochen.'));
            return { id: bufToB64u(c.rawId), type: c.type, clientDataJSON: bufToB64u(c.response.clientDataJSON),
                authenticatorData: bufToB64u(c.response.authenticatorData), signature: bufToB64u(c.response.signature),
                userHandle: c.response.userHandle ? bufToB64u(c.response.userHandle) : '' };
        }, function (e) { throw new Error(errText(e, 'get', t0, opt.timeout)); });
    }

    function stepup(cls) {
        var b = cls ? { cls: cls } : {};
        return api('stepup_options', b).then(function (j) { return get(j.options); }).then(function (cred) { return api('stepup_finish', Object.assign({ credential: cred }, b)); });
    }

    function busy(btn, on) { if (btn) { btn.disabled = on; btn.setAttribute('aria-busy', on ? 'true' : 'false'); } }

    // ---------- Wiederherstellungscodes (erster zweiter Faktor: einmal anzeigen, sichern, dann weiter) ----------
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }
    function showCodes(form, codes) {
        var box = el('div', 'rec-new');
        box.setAttribute('role', 'region');
        box.setAttribute('aria-label', T('Notfall-Codes (Wiederherstellungscodes)'));
        box.tabIndex = -1;
        box.appendChild(el('div', 'flash ok', T('Speichere diese Wiederherstellungscodes jetzt an einem sicheren Ort – jeder funktioniert genau einmal, falls du deinen Schlüssel verlierst. Sie werden nie wieder angezeigt.')));
        var list = el('div', 'codes');
        list.setAttribute('data-no-i18n', '');
        codes.forEach(function (c) { list.appendChild(el('code', '', c)); });
        box.appendChild(list);
        var act = el('div', 'rec-act');
        var copy = el('button', 'btn btn-sm', T('Codes kopieren'));
        copy.type = 'button';
        copy.addEventListener('click', function () {
            if (navigator.clipboard) navigator.clipboard.writeText(codes.join('\n')).then(function () { copy.textContent = T('Kopiert'); });
        });
        var dl = el('a', 'btn btn-sm', T('Herunterladen'));
        dl.setAttribute('download', 'ghostnode-wiederherstellungscodes.txt');
        dl.href = 'data:text/plain;charset=utf-8,' + encodeURIComponent(codes.join('\r\n') + '\r\n');
        act.appendChild(copy);
        act.appendChild(dl);
        box.appendChild(act);
        var label = el('label', 'check rec-check'), chk = el('input');
        chk.type = 'checkbox';
        label.appendChild(chk);
        label.appendChild(document.createTextNode(' ' + T('Ich habe die Codes gesichert')));
        box.appendChild(label);
        // „Fertig“ bestätigt serverseitig (POST mit CSRF-Token), damit die Karte „nicht gesichert“ nicht mehr zeigt
        var done = el('form');
        done.method = 'post';
        done.action = 'admin.php';
        [['tab', 'account'], ['action', 'recovery_ack'], ['_csrf', csrf]].forEach(function (p) {
            var i = el('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; done.appendChild(i);
        });
        var go = el('button', 'btn btn-sm btn-gold', T('Fertig'));
        go.type = 'submit';
        go.disabled = true;
        var warn = function (ev) { ev.preventDefault(); ev.returnValue = ''; };
        chk.addEventListener('change', function () { go.disabled = !chk.checked; });
        done.addEventListener('submit', function () { window.removeEventListener('beforeunload', warn); });
        window.addEventListener('beforeunload', warn);
        done.appendChild(go);
        box.appendChild(done);
        form.hidden = true;
        form.parentNode.insertBefore(box, form.nextSibling);
        box.focus();
    }

    // ---------- Sichtbarkeit ----------
    document.querySelectorAll('[data-wa-need]').forEach(function (el) { el.hidden = !ok; });
    document.querySelectorAll('[data-wa-unsupported]').forEach(function (el) { el.hidden = ok; });
    if (!ok) return;
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) csrf = meta.getAttribute('content') || '';

    // ---------- Anmelden ----------
    document.querySelectorAll('button[data-wa-login]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var mode = btn.getAttribute('data-wa-login') === 'second' ? 'second' : 'passwordless';
            var cls = btn.getAttribute('data-wa-cls') || '';
            var scope = btn.closest('.gate-box') || document;
            var rem = scope.querySelector('input[name="remember"]');
            var nx = scope.querySelector('input[name="next"]');
            busy(btn, true); status(scope, T('Bitte Passkey bestätigen bzw. Sicherheitsschlüssel berühren …'), false);
            var un = scope.querySelector('input[name="username"]');
            api('login_options', { mode: mode, cls: cls, username: (mode === 'passwordless' && cls === 'key' && un) ? un.value.trim() : '' })
                .then(function (j) { return get(j.options); })
                .then(function (cred) { return api('login_finish', { mode: mode, cls: cls, credential: cred, remember: !!(rem && rem.checked), next: nx ? nx.value : '' }); })
                .then(function (j) { status(scope, j.more ? T('Bestätigt – jetzt noch den nächsten Faktor.') : T('Angemeldet – einen Moment …'), false); location.href = j.next || 'admin.php'; })
                .catch(function (e) {
                    busy(btn, false); status(scope, e.message, true);
                    if (e.server && e.server.restart) setTimeout(function () { location.href = 'admin.php'; }, 1800);
                });
        });
    });

    // ---------- Hinzufügen ----------
    document.querySelectorAll('form[data-wa-add]').forEach(function (f) {
        f.addEventListener('submit', function (ev) { ev.preventDefault(); var b = f.querySelector('button[data-wa-register]'); if (b && !b.disabled) b.click(); });
    });
    document.querySelectorAll('button[data-wa-register]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var f = btn.closest('form') || document;
            var name = f.querySelector('[name="wa_name"]'), conf = f.querySelector('[name="wa_confirm"]');
            var useKey = !!(conf && conf.value === '' && f.getAttribute && f.getAttribute('data-wa-has') === '1');
            if (conf && conf.required && conf.value === '' && !useKey) { conf.reportValidity(); return; }
            busy(btn, true); status(f, useKey ? T('Erst mit einem vorhandenen Passkey bestätigen …') : T('Bitte den neuen Passkey bzw. Sicherheitsschlüssel bestätigen …'), false);
            (useKey ? stepup() : Promise.resolve())
                .then(function () { return api('reg_options', { confirm: conf ? conf.value : '', passkey: useKey }); })
                .then(function (j) { if (useKey) status(f, T('Bitte den neuen Passkey bzw. Sicherheitsschlüssel bestätigen …'), false); return create(j.options); })
                .then(function (cred) { return api('reg_finish', { credential: cred, name: name ? name.value : '' }); })
                .then(function (j) {
                    var next = 'admin.php?tab=account&msg=' + encodeURIComponent(j.msg || T('Gespeichert.')) + '#passkeys';
                    if (j.codes && j.codes.length && f.parentNode) showCodes(f, j.codes); else location.href = next;
                })
                .catch(function (e) { busy(btn, false); status(f, e.message, true); if (conf) conf.value = ''; });
        });
    });

    // ---------- Bestätigen mit Passkey (Löschen, 2FA aus, …) ----------
    document.querySelectorAll('form[data-wa-confirm]').forEach(function (f) {
        f.addEventListener('submit', function (ev) {
            var conf = f.querySelector('[name="confirm"]') || f.querySelector('[name="current"]'), flag = f.querySelector('[name="wa_ok"]');
            if (f.__waDone || !conf || conf.value !== '' || f.getAttribute('data-wa-has') !== '1') return;
            ev.preventDefault();
            status(f, T('Bitte mit einem Passkey bestätigen …'), false);
            stepup().then(function () {
                if (flag) flag.value = '1';
                f.__waDone = true;
                var sub = ev.submitter;
                if (sub && sub.name) { var h = document.createElement('input'); h.type = 'hidden'; h.name = sub.name; h.value = sub.value; f.appendChild(h); }
                HTMLFormElement.prototype.submit.call(f);
            }).catch(function (e) { status(f, e.message, true); });
        });
    });

    // ---------- Einzelne Schlüssel-Art bestätigen (Server-Bereich, Sicherheitsstufe): Klick → ✓, Formular danach normal absenden ----------
    document.querySelectorAll('button[data-wa-prove]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var f = btn.closest('form') || document, cls = btn.getAttribute('data-wa-prove') === 'key' ? 'key' : 'passkey';
            var flag = f.querySelector && f.querySelector('[name="wa_ok"]');
            busy(btn, true); status(f, cls === 'key' ? T('Bitte den Sicherheitsschlüssel berühren …') : T('Bitte Passkey bestätigen …'), false);
            stepup(cls).then(function () {
                btn.textContent = '✓ ' + (cls === 'key' ? T('Sicherheitsschlüssel bestätigt') : T('Passkey bestätigt'));
                btn.setAttribute('aria-pressed', 'true');
                if (flag) flag.value = '1';
                var code = f.querySelector && f.querySelector('[name="code"][data-wa-optional]');
                if (code) code.required = false;
                status(f, T('Bestätigt – gilt 2 Minuten.'), false);
            }).catch(function (e) { busy(btn, false); status(f, e.message, true); });
        });
    });
})();
