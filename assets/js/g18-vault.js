/* SPDX-License-Identifier: AGPL-3.0-only */
/* Ghost18 – Tresor-Ansicht (g18.php, Bereiche mit data-g18v-kind). Verschlüsselung: assets/js/g18-crypto.js; EIN Tresor: assets/js/g18-tresor.js
   (gemeinsamer Schlüsselbund, Offen-Dauer, Sperren); Server: g18api.php (nur Chiffretext).
   Ablauf: Block holen → mit EINEM Passwort entsperren (öffnet alle Bereiche zugleich; Passwort-Felder werden sofort geleert) → Einträge bearbeiten →
   verschlüsselt speichern (Version als Grundlage; Konflikt → zusammenführen und erneut speichern). Ein Bereich mit einem anderen (alten) Passwort
   fragt nach diesem und wird dann mit dem Tresor-Schlüssel neu verschlüsselt – oder nur dieser Bereich wird gelöscht.
   Sperren leert Ansicht und Schlüssel (g18t:lock) – „Jetzt sperren“, Ablauf, Tor zu (Abfrage alle 30 s in g18-tresor.js, z. B. Not-Aus).
   Keine Inhalte im Web-Speicher des Browsers (nur der nicht exportierbare Schlüssel, in g18-tresor.js). Alle Texte kommen als Text in das DOM (textContent/value), nie als HTML.
   E4: andere Skripte der Seite (g18-toys.js) bekommen den entschlüsselten Stand eines Bereichs nur im Speicher über das Ereignis „g18v:doc“
   (detail: kind, items – null nach dem Sperren) und können mit „g18v:add“ (detail: kind, item; Antwort in detail.result) einen Eintrag vorschlagen,
   der erst mit „Verschlüsselt speichern“ gespeichert wird. */
(function () {
    'use strict';
    var C = window.G18Crypto, T = window.G18Tresor;
    var secs = Array.prototype.slice.call(document.querySelectorAll('[data-g18v-kind]'));
    if (!C || !T || !T.kr || !secs.length) return;
    var kr = T.kr;
    var UID = /^usr_[0-9a-f-]{36}$/i;
    var URLRX = /^https:\/\/[^\s<>"']{3,300}$/;
    var meta = document.querySelector('meta[name="csrf-token"]'), token = meta ? meta.getAttribute('content') : '';

    function api(method, params) {
        var o = { method: method, credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' } }, url = 'g18api.php';
        var q = new URLSearchParams(params);
        if (method === 'GET') url += '?' + q.toString(); else { o.body = q; }
        return fetch(url, o).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'Anfrage abgelehnt (' + r.status + ').' }; }).then(function (j) { j.status = r.status; return j; });
        });
    }
    function closed() { T.closed(); }   // Tor zu → sperren, neu laden, der Server zeigt die neutrale Seite
    function getPath(o, k) { return k.split('.').reduce(function (a, p) { return a && typeof a === 'object' ? a[p] : undefined; }, o); }
    function setPath(o, k, v) { var p = k.split('.'), i; for (i = 0; i < p.length - 1; i++) { if (!o[p[i]] || typeof o[p[i]] !== 'object') o[p[i]] = {}; o = o[p[i]]; } o[p[i]] = v; }
    function rid(prefix) { var b = new Uint8Array(4); crypto.getRandomValues(b); return prefix + C.hex(b); }
    function el(tag, attrs, text) { var e = document.createElement(tag); Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); }); if (text !== undefined) e.textContent = text; return e; }
    function stable(v) { return JSON.stringify(v, function (k, x) { return x && typeof x === 'object' && !Array.isArray(x) ? Object.keys(x).sort().reduce(function (o, kk) { o[kk] = x[kk]; return o; }, {}) : x; }); }
    function same(a, b) { return stable(a) === stable(b); }
    function share(kind, doc) {
        var items = doc ? JSON.parse(JSON.stringify(doc.data.items.filter(function (it) { return !it.del; }))) : null;
        try { document.dispatchEvent(new CustomEvent('g18v:doc', { detail: { kind: kind, items: items } })); } catch (e) { /* leer */ }
    }

    function Sec(root) {
        this.root = root; this.kind = root.getAttribute('data-g18v-kind');
        this.schema = JSON.parse(root.getAttribute('data-g18v-schema') || '{}');
        this.form = root.querySelector('[data-g18v-lock]'); this.edit = root.querySelector('.g18v-edit');
        this.list = root.querySelector('.g18v-items'); this.sets = root.querySelector('.g18v-settings');
        this.status = root.querySelector('.g18v-status'); this.prog = root.querySelector('.g18v-prog');
        this.ver = 0; this.data = ''; this.probe = ''; this.doc = null; this.busy = false; this.foreignBox = root.querySelector('.g18v-foreign');
        var self = this, add = root.querySelector('[data-g18v="add"]'), drop = root.querySelector('[data-g18v="drop"]');
        if (add) add.textContent = this.schema.add || '+';
        this.form.addEventListener('submit', function (ev) { ev.preventDefault(); self.unlock(); });
        root.querySelector('[data-g18v="save"]').addEventListener('click', function () { self.save(); });
        root.querySelector('[data-g18v="lock"]').addEventListener('click', function () { T.lock('knopf'); });
        if (add) add.addEventListener('click', function () { self.addItem(); });
        if (drop) drop.addEventListener('click', function () { self.drop(); });
        this.load();
    }
    Sec.prototype.say = function (t) { this.status.textContent = t || ''; };
    Sec.prototype.isNew = function () { return !this.data && !this.probe && !T.unlocked(); };
    Sec.prototype.foreign = function (on) { if (this.foreignBox) this.foreignBox.hidden = !on; if (on) this.root.querySelectorAll('.g18v-new').forEach(function (x) { x.hidden = true; }); };
    Sec.prototype.showNew = function () { var n = this.isNew(); this.root.querySelectorAll('.g18v-new').forEach(function (x) { x.hidden = !n; }); };
    Sec.prototype.load = function () {
        var self = this;
        return api('GET', { act: 'get', kind: this.kind }).then(function (r) {
            if (r.status === 403) return closed();
            if (!r.ok) return self.say(r.error || 'Fehler beim Laden.');
            self.ver = r.ver | 0; self.data = r.data || ''; self.probe = r.probe || '';
            self.showNew();
            self.say(self.data ? 'Verschlüsselt gespeichert (Version ' + self.ver + ').' : 'Noch leer.');
            if (T.unlocked()) return self.open();   // Tresor schon offen (gespeicherter Schlüssel oder anderer Bereich)
        }, function () { self.say('Keine Verbindung.'); });
    };
    /** mit dem offenen Tresor öffnen (ohne Passwort); Block mit anderem Passwort → Hinweis + Passwort-Feld bleibt */
    Sec.prototype.open = function () {
        var self = this;
        if (!T.unlocked() || this.doc) return Promise.resolve();
        var b = T.blocks && T.blocks[this.kind];
        if (b && b.data && (b.ver | 0) >= this.ver) { this.ver = b.ver | 0; this.data = b.data; }   // nach dem Entsperren evtl. neu verschlüsselt
        if (this.data && !kr.knows(this.data)) { this.foreign(true); this.form.hidden = false; this.say('Anderes Passwort für diesen Bereich.'); return Promise.resolve(); }
        this.foreign(false);
        return (this.data ? kr.open(this.data).then(function (d) { return C.checkDoc(d, self.kind); }) : Promise.resolve(C.empty(this.kind)))
            .then(function (doc) {
                if (!T.unlocked()) return;
                self.doc = doc; self.render(); share(self.kind, doc); self.form.hidden = true; self.edit.hidden = false;
                self.say('Entsperrt – ein Passwort für alle Bereiche.');
            }, function (e) { self.say(e.message || 'Öffnen fehlgeschlagen.'); });
    };
    /** nur diesen Bereich löschen (z. B. altes Passwort vergessen) – mit Rückfrage */
    Sec.prototype.drop = function () {
        var self = this;
        if (this.busy || !window.confirm('Diesen Bereich unwiderruflich löschen? Die übrigen Bereiche bleiben.')) return;
        this.busy = true;
        api('POST', { act: 'g18v_del', kind: this.kind }).then(function (r) {
            if (!r.ok) throw new Error(r.error || 'Löschen fehlgeschlagen.');
            self.ver = 0; self.data = ''; self.probe = ''; if (T.blocks) delete T.blocks[self.kind];
            self.foreign(false); self.say('Bereich gelöscht.');
            self.busy = false;
            return self.open();
        }).catch(function (e) { self.busy = false; self.say(e.message || 'Löschen fehlgeschlagen.'); });
    };
    Sec.prototype.unlock = function () {
        var self = this, pw = this.form.elements.pw.value, pw2 = this.form.elements.pw2.value;
        if (this.busy || !pw) return;
        if (this.isNew() && !kr.unlocked()) {
            if (pw.length < 10) return this.say('Bitte mindestens 10 Zeichen.');
            if (pw !== pw2) return this.say('Die Passwörter stimmen nicht überein.');
        }
        this.form.elements.pw.value = ''; this.form.elements.pw2.value = '';
        this.busy = true; this.prog.hidden = false; this.prog.value = 0; this.say('Schlüssel wird berechnet …');
        var prog = function (x) { self.prog.value = x; }, p;
        if (!T.unlocked()) p = T.unlock(pw, pw2, prog).then(function (r) { if (r.migrated) self.say('Entsperrt – ' + r.migrated + ' Bereich(e) auf den gemeinsamen Schlüssel umgestellt.'); });   // öffnet alle Bereiche (g18t:open)
        else if (this.data && !kr.knows(this.data)) {   // anderes (altes) Passwort: übernehmen, nie löschen
            p = T.adopt(this.kind, pw, prog, { ver: this.ver, data: this.data }).then(function (nb) { self.ver = nb.ver | 0; self.data = nb.data; return self.open(); });
        } else p = this.open();
        pw = pw2 = '';
        return p.catch(function (e) { self.say(e.message || 'Entsperren fehlgeschlagen.'); })
            .then(function () { self.busy = false; self.prog.hidden = true; });
    };

    // ---------- Felder ----------
    Sec.prototype.field = function (f, val, onRow) {
        var key = f[0], type = f[1], label = f[2], max = f[3], opt = f[4], inp,
            wrap = type === 'pairs' ? el('div', { class: 'g18v-f g18v-' + type, role: 'group', 'aria-label': label }) : el('label', { class: 'g18v-f g18v-' + type });
        wrap.appendChild(el('span', {}, label));
        if (type === 'select') {
            inp = el('select', { 'data-f': key });
            Object.keys(opt || {}).forEach(function (k) { var o = el('option', { value: k }, opt[k]); if (k === val) o.selected = true; inp.appendChild(o); });
        } else if (type === 'area') { inp = el('textarea', { 'data-f': key, maxlength: String(max), rows: '2' }); inp.value = val || ''; }
        else if (type === 'check') { inp = el('input', { type: 'checkbox', 'data-f': key }); inp.checked = !!val; wrap.classList.add('g18-check'); }
        else if (type === 'number') { inp = el('input', { type: 'number', 'data-f': key, min: '0', max: String(max), step: '1', inputmode: 'numeric' }); inp.value = val === undefined ? '' : String(val); }
        else if (type === 'pairs') {
            var box = el('div', { class: 'g18v-pairs-rows', 'data-f': key }), rows = Array.isArray(val) ? val : [];
            for (var i = 0; i < max; i++) {
                var row = el('div', { class: 'g18-row' });
                (opt || []).forEach(function (sub) { var x = el('input', { type: 'text', 'data-sub': sub[0], maxlength: String(sub[2]), 'aria-label': label + ' ' + (i + 1) + ': ' + sub[1], placeholder: sub[1] }); x.value = rows[i] && rows[i][sub[0]] || ''; row.appendChild(x); });
                box.appendChild(row);
            }
            wrap.appendChild(box); return wrap;
        } else if (type === 'url') {   // E3 Sammlung: nur https-Links; „Öffnen“ ohne Referrer in einem neuen Tab
            inp = el('input', { type: 'url', 'data-f': key, maxlength: String(max), spellcheck: 'false', placeholder: 'https://…', inputmode: 'url' }); inp.value = val || '';
            wrap.appendChild(inp);
            if (URLRX.test(val || '')) { var a = el('a', { href: val, target: '_blank', rel: 'noopener noreferrer', class: 'g18-small' }, '↗ Öffnen'); wrap.appendChild(a); }
            return wrap;
        } else {
            inp = el('input', { type: 'text', 'data-f': key, maxlength: String(max), spellcheck: 'false' });
            if (type === 'uid') { inp.setAttribute('pattern', 'usr_[0-9a-fA-F-]{36}'); inp.setAttribute('placeholder', 'usr_…'); }
            inp.value = val || '';
        }
        wrap.appendChild(inp);
        return wrap;
    };
    Sec.prototype.readField = function (box, f) {
        var key = f[0], type = f[1], node = box.querySelector('[data-f="' + key + '"]');
        if (!node) return undefined;
        if (type === 'check') return node.checked;
        if (type === 'number') { var n = parseInt(node.value, 10); return isNaN(n) ? 0 : Math.max(0, Math.min(f[3], n)); }
        if (type === 'pairs') {
            return Array.prototype.map.call(node.children, function (row) {
                var o = {}; (f[4] || []).forEach(function (sub) { o[sub[0]] = row.querySelector('[data-sub="' + sub[0] + '"]').value.trim().slice(0, sub[2]); }); return o;
            }).filter(function (o) { return o[(f[4] || [['name']])[0][0]]; });
        }
        var v = String(node.value || '').replace(/[\r\n]+/g, type === 'area' ? '\n' : ' ').trim();
        if (type === 'url' && v && !URLRX.test(v)) return { bad: f[2] };
        if (type === 'uid') v = v.toLowerCase();
        return f[3] ? v.slice(0, f[3]) : v;
    };
    Sec.prototype.itemRow = function (it) {
        var self = this, li = el('li', { class: 'g18v-item' }), del = el('button', { type: 'button', class: 'btn btn-sm' }, '✕ Entfernen');
        li.setAttribute('data-id', it.id || '');
        (this.schema.items || []).forEach(function (f) { li.appendChild(self.field(f, it[f[0]])); });
        del.addEventListener('click', function () { li.remove(); });
        li.appendChild(del);
        return li;
    };
    Sec.prototype.render = function () {
        var self = this, d = this.doc.data;
        this.sets.textContent = ''; this.list.textContent = '';
        (this.schema.settings || []).forEach(function (f) { self.sets.appendChild(self.field(f, getPath(d.settings, f[0]))); });
        d.items.filter(function (it) { return !it.del; }).forEach(function (it) { self.list.appendChild(self.itemRow(it)); });
    };
    Sec.prototype.addItem = function () {
        if (this.list.children.length >= (this.schema.max || 50)) return this.say('Höchstens ' + this.schema.max + ' Einträge.');
        var li = this.itemRow({}); this.list.appendChild(li);
        var first = li.querySelector('input, select, textarea'); if (first) first.focus();
    };
    /** Ansicht → neuer Inhalt: geänderte Einträge bekommen eine neue Zeit, entfernte werden Grabsteine (für den Abgleich mit anderen Geräten) */
    Sec.prototype.collect = function () {
        var self = this, now = Date.now(), old = {}, seen = {}, items = [], errors = [], settings = JSON.parse(JSON.stringify(this.doc.data.settings || {}));
        this.doc.data.items.forEach(function (it) { old[it.id] = it; });
        (this.schema.settings || []).forEach(function (f) { setPath(settings, f[0], self.readField(self.sets, f)); });
        Array.prototype.forEach.call(this.list.children, function (li) {
            var it = {}, req = '';
            var bad = '';
            (self.schema.items || []).forEach(function (f) { var v = self.readField(li, f); if (v && v.bad) { bad = v.bad; v = ''; } if (v !== undefined) it[f[0]] = v; if (f[5] && !v) req = f[2]; });
            if (bad) { errors.push(bad + ': nur https-Links.'); return; }
            if (req) { if (Object.keys(it).some(function (k) { return it[k] && (!Array.isArray(it[k]) || it[k].length); })) errors.push(req + ' fehlt.'); return; }
            if (self.schema.idp === '') {   // Personen: id = VRChat-ID
                if (!UID.test(it.id)) { errors.push('Ungültige VRChat-ID: ' + it.id); return; }
            } else it.id = li.getAttribute('data-id') || rid(self.schema.idp);
            if (seen[it.id]) { errors.push('Doppelt: ' + it.id); return; }
            seen[it.id] = 1;
            var prev = old[it.id], cmp = Object.assign({}, prev || {}); delete cmp.at;
            it.at = prev && !prev.del && same(cmp, it) ? prev.at : now;
            items.push(it);
        });
        this.doc.data.items.forEach(function (it) { if (!seen[it.id]) items.push(it.del ? it : { id: it.id, del: 1, at: now }); });
        if (items.filter(function (x) { return !x.del; }).length > (this.schema.max || 50)) errors.push('Höchstens ' + this.schema.max + ' Einträge.');
        return { errors: errors, doc: { v: 1, kind: this.kind, at: now, device: 'web', data: { items: items, settings: settings } } };
    };
    Sec.prototype.put = function (doc, retry) {
        var self = this;
        return kr.seal(doc).then(function (blob) {
            if (blob.length > Math.ceil((self.schema.bytes || 65536) / 3) * 4) throw new Error('Zu viele Daten für diesen Bereich.');
            return api('POST', { act: 'g18v_put', kind: self.kind, base: String(self.ver), data: blob, device: 'web' }).then(function (r) {
                if (r.status === 403 && r.why) return closed();
                if (r.ok) { self.ver = r.ver; self.data = blob; self.doc = doc; self.showNew(); return 'ok'; }
                if (r.status === 409 && r.conflict && retry) {
                    if (!r.data) { self.ver = r.ver | 0; return self.put(doc, false); }
                    if (!kr.knows(r.data)) throw new Error('Auf einem anderen Gerät wurde mit einem anderen Salz gespeichert – bitte sperren und neu entsperren.');
                    return kr.open(r.data).then(function (theirs) {
                        self.ver = r.ver | 0;
                        return self.put(C.merge(self.kind, doc, C.checkDoc(theirs, self.kind)), false).then(function (x) { return x === 'ok' ? 'merged' : x; });
                    });
                }
                throw new Error(r.error || (r.status === 409 ? 'Gleichzeitig anderswo geändert – bitte neu laden.' : 'Speichern fehlgeschlagen.'));
            });
        });
    };
    Sec.prototype.save = function () {
        var self = this;
        if (!T.unlocked() || !this.doc || this.busy) return;
        var c = this.collect();
        if (c.errors.length) return this.say(c.errors.join(' '));
        this.busy = true; this.say('Wird verschlüsselt …');
        this.put(c.doc, true).then(function (how) {
            if (how === 'merged') self.render();
            share(self.kind, self.doc);
            self.say(how === 'merged' ? 'Mit dem Stand eines anderen Geräts zusammengeführt und gespeichert (Version ' + self.ver + ').' : 'Verschlüsselt gespeichert (Version ' + self.ver + ').');
        }, function (e) { self.say(e.message || 'Speichern fehlgeschlagen.'); }).then(function () { self.busy = false; });
    };
    Sec.prototype.lock = function () {
        if (this.doc) share(this.kind, null);
        this.doc = null; this.sets.textContent = ''; this.list.textContent = '';
        this.edit.hidden = true; this.form.hidden = false; this.form.elements.pw.value = ''; this.form.elements.pw2.value = '';
        this.foreign(false); this.showNew();
        this.say('Gesperrt.');
    };

    var all = secs.map(function (s) { return new Sec(s); });
    // Vorschlag eines Eintrags von einem anderen Skript der Seite (nur in die Ansicht – gespeichert wird erst mit „Verschlüsselt speichern“)
    document.addEventListener('g18v:add', function (ev) {
        var d = ev.detail || {}, sec = all.filter(function (x) { return x.kind === d.kind; })[0];
        if (!sec) { d.result = 'missing'; return; }
        if (!T.unlocked() || !sec.doc) { d.result = 'locked'; return; }
        if (sec.list.children.length >= (sec.schema.max || 50)) { d.result = 'full'; return; }
        var li = sec.itemRow(d.item || {}); sec.list.appendChild(li);
        sec.say('Eintrag hinzugefügt – zum Behalten „Verschlüsselt speichern“.');
        d.result = 'added';
    });
    // EIN Tresor: entsperrt/wiederhergestellt → alle Bereiche öffnen; gesperrt (Knopf, Ablauf, anderer Tab, Tor zu, offline) → alle Ansichten leeren
    document.addEventListener('g18t:open', function () { all.forEach(function (s) { s.open(); }); });
    document.addEventListener('g18t:lock', function () { all.forEach(function (s) { s.lock(); }); });
    if (T.unlocked()) all.forEach(function (s) { s.open(); });
}());
