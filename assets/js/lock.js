// SPDX-License-Identifier: AGPL-3.0-only
/*
 * 🔒 Sperre nach Leerlauf (Besitzerin 2026-12-13: „Nach 60 Min Sperre, kein Logout.“) – Gegenstück zu sperre.php / inc/core/twofa_lock.php.
 * Eigene Umsetzung. Die Seite bleibt unter einer Sperr-Ebene stehen (Eingaben bleiben erhalten, kein Seitenwechsel); entsperrt wird mit
 * Passkey/Windows Hello (Prüfung am Gerät) oder – wenn die 2FA-Stufe es erlaubt – Passwort + Code. Alle Tabs teilen die Sperre
 * (BroadcastChannel, sonst storage-Ereignis). Der Server misst den Leerlauf selbst; dieses Skript meldet nur Aktivität und zeigt die Ebene.
 * Einstellungen aus data-Attributen des <script>-Tags (kein Inline-Skript).
 */
(function () {
    'use strict';
    if (window.__gnLock) return;
    window.__gnLock = true;
    var tag = document.currentScript || document.querySelector('script[data-gn-lock]');
    if (!tag) return;
    var cfg = {
        idle: Math.max(5, parseInt(tag.getAttribute('data-idle'), 10) || 60),
        left: parseInt(tag.getAttribute('data-left'), 10) || 0,
        locked: tag.getAttribute('data-locked') === '1',
        pk: tag.getAttribute('data-pk') === '1',
        pw: tag.getAttribute('data-pw') === '1',
        totp: tag.getAttribute('data-totp') === '1',
        panic: tag.getAttribute('data-panic') === '1'
    };
    var T = function (s) { return typeof window.gnT === 'function' ? window.gnT(s) : s; };
    var lastLocal = Date.now(), lastPing = Date.now(), dirty = false, timer = null, layer = null, busy = false;
    var lockPage = document.body && document.body.classList.contains('gn-lock-page');

    // ---------- Tabs teilen die Sperre
    var bc = null;
    try { bc = new BroadcastChannel('gn-lock'); } catch (e) { bc = null; }
    function tell(t) {
        try { if (bc) bc.postMessage({ t: t }); } catch (e) { /* egal */ }
        try { localStorage.setItem('gn-lock-ev', t + ':' + Date.now()); } catch (e) { /* privat/gesperrt */ }
    }
    function heard(t) {
        if (t === 'lock') show();
        else if (t === 'unlock') { lastLocal = Date.now(); hide(); if (lockPage) location.reload(); plan(cfg.idle * 60); }
        else if (t === 'act') lastLocal = Date.now();
    }
    try { if (bc) bc.onmessage = function (ev) { heard(ev && ev.data && ev.data.t); }; } catch (e) { /* egal */ }
    try { window.addEventListener('storage', function (ev) { if (ev.key === 'gn-lock-ev' && ev.newValue) heard(String(ev.newValue).split(':')[0]); }); } catch (e) { /* egal */ }

    // ---------- Server
    function api(a, body, get) {
        var o = { method: get ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } };
        if (!get) { o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(body || {}); }
        return fetch('sperre.php?a=' + encodeURIComponent(a), o).then(function (r) {
            return r.json().catch(function () { return { error: T('Antwort der Webseite unlesbar.') }; }).then(function (j) { j = j || {}; j.__status = r.status; return j; });
        });
    }
    function apply(st) {
        if (!st || st.in === false) return;   // abgemeldet: das übernimmt der Sitzungs-Wächter
        if (st.locked) { show(); tell('lock'); return; }
        if (typeof st.left === 'number') plan(st.left);
    }
    function check() { api('state', null, true).then(apply).catch(function () { plan(60); }); }
    function plan(sec) {
        clearTimeout(timer);
        var localLeft = cfg.idle * 60 - Math.floor((Date.now() - lastLocal) / 1000);
        var s = Math.max(5, Math.min(sec || 60, Math.max(localLeft, 5), 300));
        timer = setTimeout(function () {
            if (layer) return;
            if (dirty && Date.now() - lastPing > 20000) ping(); else check();
        }, s * 1000);
    }
    function ping() {
        dirty = false; lastPing = Date.now();
        api('ping').then(apply).catch(function () { plan(60); });
    }
    function activity() {
        if (layer) return;
        lastLocal = Date.now(); dirty = true;
        if (Date.now() - lastPing > 60000) { ping(); tell('act'); }
    }
    ['keydown', 'pointerdown', 'wheel', 'touchstart', 'input'].forEach(function (n) { document.addEventListener(n, activity, { passive: true, capture: true }); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });

    // Antworten 423 (gesperrt) aus anderen Skripten der Seite → Ebene zeigen
    if (window.fetch) {
        var of = window.fetch;
        window.fetch = function () {
            return of.apply(this, arguments).then(function (r) {
                try { if (r && r.status === 423) { show(); tell('lock'); } } catch (e) { /* egal */ }
                return r;
            });
        };
    }

    // ---------- Sperr-Ebene
    function css() {
        if (document.getElementById('gn-lock-css')) return;
        var s = document.createElement('style');
        s.id = 'gn-lock-css';
        s.textContent = '.gn-lock{position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:16px;'
            + 'background:rgba(8,11,16,.72);-webkit-backdrop-filter:blur(14px) saturate(.8);backdrop-filter:blur(14px) saturate(.8);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:#e6edf3}'
            + '.gn-lock-box{width:min(440px,100%);background:#121821;border:1px solid #2b3a4c;border-radius:14px;padding:22px;box-shadow:0 18px 48px rgba(0,0,0,.55)}'
            + '.gn-lock h2{margin:0 0 6px;font-size:1.25rem;color:#e6edf3}.gn-lock p{margin:0 0 12px;color:#c3cfdc;font-size:.9rem}'
            + '.gn-lock .gl-muted{color:#9fb0c3;font-size:.8rem}.gn-lock label{display:block;font-size:.85rem;color:#c3cfdc;margin:8px 0 4px}'
            + '.gn-lock input{width:100%;box-sizing:border-box;min-height:44px;padding:8px 12px;border-radius:8px;border:1px solid #3a4b5f;background:#0b0f14;color:#e6edf3;font:inherit}'
            + '.gn-lock button{min-height:44px;padding:8px 16px;border-radius:8px;border:1px solid #3a4b5f;background:#1a2330;color:#e6edf3;font:inherit;cursor:pointer}'
            + '.gn-lock button.gl-main{background:#5ce1ff;border-color:#5ce1ff;color:#06222b;font-weight:600;width:100%}'
            + '.gn-lock button.gl-stop{border-color:#ff6b6b;color:#ffb3b3}.gn-lock .gl-row{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}'
            + '.gn-lock :focus-visible{outline:3px solid #ffc35c;outline-offset:2px}.gn-lock .gl-st{min-height:1.2em;font-size:.85rem;color:#ffc35c;margin:10px 0 0}'
            + '.gn-lock .gl-st.bad{color:#ff9b9b}.gn-lock hr{border:0;border-top:1px solid #2b3a4c;margin:14px 0}'
            + '@media (prefers-reduced-transparency: reduce){.gn-lock{background:#0b0f14;-webkit-backdrop-filter:none;backdrop-filter:none}}'
            + '@media (prefers-contrast: more){.gn-lock{background:#000;-webkit-backdrop-filter:none;backdrop-filter:none}.gn-lock-box{border-color:#e6edf3}.gn-lock p,.gn-lock .gl-muted{color:#e6edf3}}'
            + '@media (prefers-reduced-motion: no-preference){.gn-lock-box{animation:gnLockIn .18s ease-out}}@keyframes gnLockIn{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}';
        document.head.appendChild(s);
    }
    function el(tagName, attrs, text) {
        var e = document.createElement(tagName);
        Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); });
        if (text) e.textContent = text;
        return e;
    }
    function status(text, bad) { var s = layer && layer.querySelector('.gl-st'); if (s) { s.textContent = text || ''; s.classList.toggle('bad', !!bad); } }
    function inert(on) {
        Array.prototype.forEach.call(document.body.children, function (c) {
            if (c === layer || c.tagName === 'SCRIPT') return;
            try { if (on) { c.setAttribute('inert', ''); c.setAttribute('aria-hidden', 'true'); } else { c.removeAttribute('inert'); c.removeAttribute('aria-hidden'); } } catch (e) { /* egal */ }
        });
    }
    function show() {
        clearTimeout(timer);
        if (layer || !document.body) return;
        try {   // nichts läuft über oder unter der Sperre weiter: Vollbild und Bild-in-Bild beenden, Ton und Video anhalten
            if (document.fullscreenElement || document.webkitFullscreenElement) (document.exitFullscreen || document.webkitExitFullscreen).call(document);
            if (document.pictureInPictureElement) document.exitPictureInPicture();
            Array.prototype.forEach.call(document.querySelectorAll('video, audio'), function (m) { m.pause(); });
        } catch (x) { /* Sperre erscheint trotzdem */ }
        css();
        layer = el('div', { 'class': 'gn-lock', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'gnLockT', 'aria-describedby': 'gnLockD' });
        var box = el('div', { 'class': 'gn-lock-box' });
        box.appendChild(el('h2', { id: 'gnLockT' }, '' + T('Sitzung gesperrt')));
        box.appendChild(el('p', { id: 'gnLockD' }, T('Nach längerer Zeit ohne Aktivität ist diese Sitzung gesperrt – du bist weiter angemeldet, deine Eingaben auf der Seite bleiben erhalten.')));
        if (cfg.pk) {
            var pkb = el('button', { type: 'button', 'class': 'gl-main' }, '' + T('Mit Passkey / Windows Hello entsperren'));
            pkb.addEventListener('click', unlockPasskey);
            box.appendChild(pkb);
        }
        if (cfg.pw) {
            if (cfg.pk) box.appendChild(el('hr'));
            var f = el('form', { autocomplete: 'off' });
            f.appendChild(el('label', { 'for': 'gnLockPw' }, T('Passwort')));
            f.appendChild(el('input', { id: 'gnLockPw', type: 'password', name: 'password', autocomplete: 'current-password', required: '' }));
            if (cfg.totp) {
                f.appendChild(el('label', { 'for': 'gnLockCode' }, T('Code aus der Authenticator-App')));
                f.appendChild(el('input', { id: 'gnLockCode', name: 'code', inputmode: 'numeric', autocomplete: 'one-time-code', pattern: '\\d{3} ?\\d{3}', required: '' }));
            }
            var sb = el('button', { type: 'submit', 'class': cfg.pk ? '' : 'gl-main' }, T('Entsperren'));
            var row = el('div', { 'class': 'gl-row' }); row.appendChild(sb); f.appendChild(row);
            f.addEventListener('submit', function (ev) { ev.preventDefault(); unlockPassword(f); });
            box.appendChild(f);
        }
        if (!cfg.pk && !cfg.pw) box.appendChild(el('p', {}, T('Für dein Konto ist kein passender Weg zum Entsperren eingerichtet – bitte abmelden und neu anmelden.')));
        box.appendChild(el('p', { 'class': 'gl-st', role: 'status', 'aria-live': 'polite' }));
        var out = el('div', { 'class': 'gl-row' });
        var lo = el('button', { type: 'button' }, T('Abmelden'));
        lo.addEventListener('click', logout);
        out.appendChild(lo);
        if (cfg.panic) {
            var st = el('button', { type: 'button', 'class': 'gl-stop' }, T('Not-Aus (18+ aus)')); if (window.gnUiEl) st.prepend(window.gnUiEl('stopp'), ' ');
            st.addEventListener('click', panic);
            out.appendChild(st);
        }
        box.appendChild(out);
        box.appendChild(el('p', { 'class': 'gl-muted' }, cfg.pw ? T('Entsperren mit Passkey (PIN, Fingerabdruck, Gesicht) oder mit Passwort und Code.') : T('Deine 2FA-Stufe erlaubt nur Passkey oder Sicherheitsschlüssel mit PIN/Biometrie.')));
        layer.appendChild(box);
        document.body.appendChild(layer);
        inert(true);
        var first = layer.querySelector('button.gl-main, input, button');
        try { if (first) first.focus(); } catch (e) { /* egal */ }
    }
    function hide() {
        if (!layer) return;
        inert(false);
        layer.remove(); layer = null;
    }
    function done(j) {
        busy = false;
        if (j && j.ok) {
            lastLocal = Date.now(); lastPing = Date.now();
            hide(); tell('unlock');
            if (lockPage) { location.reload(); return; }
            plan(typeof j.left === 'number' ? j.left : cfg.idle * 60);
            return;
        }
        status((j && j.error) || T('Entsperren fehlgeschlagen.'), true);
    }

    // ---------- Entsperren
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
    function unlockPasskey() {
        if (busy) return;
        if (!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.get)) { status(T('Dieser Browser kann keine Passkeys.'), true); return; }
        busy = true; status(T('Bitte am Gerät bestätigen (PIN, Fingerabdruck oder Gesicht) …'));
        api('pk_options').then(function (j) {
            if (!j.options) { if (j.locked === false) { done({ ok: true, left: j.left }); return null; } throw new Error(j.error || T('Fehler.')); }
            var o = Object.assign({}, j.options);
            o.challenge = b64uToBuf(j.options.challenge);
            o.allowCredentials = (j.options.allowCredentials || []).map(function (c) { return Object.assign({}, c, { id: b64uToBuf(c.id) }); });
            return navigator.credentials.get({ publicKey: o }).then(function (c) {
                if (!c) throw new Error(T('Abgebrochen.'));
                return api('pk_finish', { credential: { id: c.id, rawId: bufToB64u(c.rawId), type: c.type, clientDataJSON: bufToB64u(c.response.clientDataJSON),
                    authenticatorData: bufToB64u(c.response.authenticatorData), signature: bufToB64u(c.response.signature), userHandle: c.response.userHandle ? bufToB64u(c.response.userHandle) : '' } });
            }).then(done);
        }).catch(function (e) { busy = false; status((e && e.name === 'NotAllowedError') ? T('Abgebrochen – bitte noch einmal versuchen.') : ((e && e.message) || T('Fehler.')), true); });
    }
    function unlockPassword(f) {
        if (busy) return;
        busy = true; status(T('Prüfe …'));
        var pw = f.querySelector('[name="password"]'), cd = f.querySelector('[name="code"]');
        api('pw', { password: pw ? pw.value : '', code: cd ? cd.value : '' }).then(function (j) {
            if (pw) pw.value = ''; if (cd) cd.value = '';
            done(j);
        }).catch(function () { busy = false; status(T('Keine Verbindung – bitte noch einmal versuchen.'), true); });
    }
    function token() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
    function logout() {
        var f = el('form', { method: 'POST', action: 'admin.php' });
        f.appendChild(el('input', { type: 'hidden', name: 'action', value: 'logout' }));
        f.appendChild(el('input', { type: 'hidden', name: '_csrf', value: token() }));
        document.body.appendChild(f); f.submit();
    }
    function panic() {
        if (!window.confirm(T('Not-Aus: 18+ überall ausschalten?'))) return;
        var b = new URLSearchParams(); b.set('act', 'nsfw_off'); b.set('_csrf', token());
        fetch('discord.php', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body: b })
            .then(function (r) { return r.json(); }).then(function (j) { status(j && j.msg ? j.msg : T('Not-Aus gesendet.')); })
            .catch(function () { status(T('Not-Aus konnte nicht gesendet werden.'), true); });
    }

    function start() { if (cfg.locked) { show(); tell('lock'); } else plan(cfg.left || cfg.idle * 60); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
