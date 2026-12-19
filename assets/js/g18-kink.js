/* SPDX-License-Identifier: AGPL-3.0-only */
/* Ghost18 E3 – Ghost18Profil im Browser (g18.php?s=profil, ?s=paar). Verschlüsselung: assets/js/g18-crypto.js; Server: g18api.php (nur Chiffretext,
   außer der bewusst für den Abgleich freigegebenen Einträge).
   Ablauf: EIN Tresor (assets/js/g18-tresor.js, ein Passwort für alle Bereiche, Offen-Dauer, Sperren) → Kink-Profil (Bereich „kinks“) und eigener
   Schlüssel (Bereich „keys“) öffnen – ist der Tresor schon offen, ohne Passwort; ein Bereich mit altem Passwort wird übernommen (neu verschlüsselt);
   fehlt der Schlüssel, entsteht hier ein neues ECDH-Schlüsselpaar – der private Teil nur verschlüsselt im Tresor, der öffentliche zum Server.
   Speichern: Tresor-Block → Abgleich-Kopie (nur Sichtbarkeit „match“) → je bekannter Person ein Ende-zu-Ende-Block („freunde“; fürs Paar zusätzlich
   „paar“ mit allen harten Grenzen). Leere Freigaben werden gelöscht (Widerruf). Nichts im Web-Speicher des Browsers; Texte nur als Text ins DOM.
   Sperren leert Schlüssel und Ansicht (Ereignis g18t:lock) – auch beim Verlassen der Seite und sobald das Tor zufällt (Abfrage in g18-tresor.js). */
(function () {
    'use strict';
    var C = window.G18Crypto, T = window.G18Tresor;
    var ed = document.querySelector('[data-g18k-editor]'), views = Array.prototype.slice.call(document.querySelectorAll('[data-g18k-view], [data-g18k-partner]'));
    if (!C || !T || !T.kr || (!ed && !views.length)) return;
    var meta = document.querySelector('meta[name="csrf-token"]'), token = meta ? meta.getAttribute('content') : '';
    var kr = T.kr, priv = null, myPub = '', state = null, blocks = {}, autos = [];

    function api(method, params) {
        var o = { method: method, credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' } }, url = 'g18api.php';
        var q = new URLSearchParams(params);
        if (method === 'GET') url += '?' + q.toString(); else o.body = q;
        return fetch(url, o).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'Anfrage abgelehnt (' + r.status + ').' }; }).then(function (j) { j.status = r.status; return j; });
        });
    }
    function must(r) { if (r.status === 403 && r.why) { closed(); throw new Error('Zugang beendet.'); } if (!r.ok) throw new Error(r.error || 'Fehler.'); return r; }
    function el(tag, attrs, text) { var e = document.createElement(tag); Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); }); if (text !== undefined) e.textContent = text; return e; }
    function closed() { clearAll(); T.closed(); }
    /** Fingerabdruck zum Vergleichen außerhalb der Webseite (Review E3: gegen untergeschobene öffentliche Schlüssel) – im Browser berechnet */
    function fpShow(h) { return String(h || '').toUpperCase().replace(/(.{4})(?=.)/g, '$1 '); }

    function loadBlock(kind) {
        return api('GET', { act: 'get', kind: kind }).then(must).then(function (r) { blocks[kind] = { ver: r.ver | 0, data: r.data || '', probe: r.probe || '' }; return blocks[kind]; });
    }
    function loadState() { return api('GET', { act: 'g18k_state' }).then(must).then(function (r) { state = r; return r; }); }
    /** Block verschlüsselt speichern; Konflikt → zusammenführen (jüngere Änderung je Eintrag) und einmal erneut */
    function putBlock(kind, doc, retry) {
        var b = blocks[kind];
        return kr.seal(doc).then(function (blob) {
            return api('POST', { act: 'g18v_put', kind: kind, base: String(b.ver), data: blob, device: 'web' }).then(function (r) {
                if (r.status === 403 && r.why) { closed(); throw new Error('Zugang beendet.'); }
                if (r.ok) { b.ver = r.ver; b.data = blob; return doc; }
                if (r.status === 409 && r.conflict && retry) {
                    if (!r.data) { b.ver = r.ver | 0; return putBlock(kind, doc, false); }
                    if (!kr.knows(r.data)) throw new Error('Auf einem anderen Gerät wurde mit einem anderen Salz gespeichert – bitte sperren und neu entsperren.');
                    return kr.open(r.data).then(function (theirs) { b.ver = r.ver | 0; return putBlock(kind, C.merge(kind, doc, C.checkDoc(theirs, kind)), false); });
                }
                throw new Error(r.error || 'Speichern fehlgeschlagen.');
            });
        });
    }
    /** Bereiche mit anderem (altem) Passwort (kinks, keys) mit diesem Passwort übernehmen – neu verschlüsselt, nie gelöscht */
    function adoptOld(pw, prog) {
        var old = ['kinks', 'keys'].filter(function (k) { return blocks[k] && blocks[k].data && !kr.knows(blocks[k].data); });
        if (!old.length) return Promise.resolve();
        if (!pw) return Promise.reject(new Error('Dieser Bereich ist mit einem anderen Passwort verschlüsselt – bitte dieses Passwort eingeben.'));
        return old.reduce(function (p, k) {
            return p.then(function () { return T.adopt(k, pw, function (x) { if (prog) prog.value = x; }, blocks[k]).then(function (nb) { blocks[k] = { ver: nb.ver | 0, data: nb.data, probe: '' }; }); });
        }, Promise.resolve());
    }
    /** EIN Tresor entsperren (öffnet alle Bereiche; schon offen → ohne Passwort) + eigenen Schlüssel laden oder anlegen */
    function unlock(pw, pw2, prog, allowNew) {
        var first;
        if (T.unlocked()) first = Promise.resolve();
        else if (!pw) return Promise.reject(new Error('Bitte Tresor-Passwort eingeben.'));
        else first = T.unlock(pw, pw2, function (x) { if (prog) prog.value = x; }, { allowNew: !!allowNew }).then(function () {
            // nach dem Entsperren evtl. auf den gemeinsamen Schlüssel umgestellt → aktuellen Stand übernehmen
            ['kinks', 'keys'].forEach(function (k) { var b = T.blocks[k]; if (b && b.data) blocks[k] = { ver: b.ver | 0, data: b.data, probe: '' }; });
        });
        return first.then(function () { return adoptOld(pw, prog); }).then(function () {
            var kb = blocks.keys;
            if (kb && kb.data) return kr.open(kb.data).then(function (d) {
                d = C.checkDoc(d, 'keys'); myPub = String(d.data.settings.pub || '');
                return C.importPriv(String(d.data.settings.pkcs8 || '')).then(function (k) { priv = k; });
            });
            if (!allowNew) throw new Error('Noch kein Schlüssel – bitte zuerst im eigenen Ghost18Profil entsperren.');
            return C.genKeys().then(function (g) {
                var doc = { v: 1, kind: 'keys', at: Date.now(), device: 'web', data: { items: [], settings: { pkcs8: g.pkcs8, pub: g.pub, created: Date.now() } } };
                g.pkcs8 = '';
                // Review E3: bei einem Konflikt (zweiter Tab/zweites Gerät legt gleichzeitig an) gilt der Schlüssel, der im Tresor gelandet ist – nicht
                // blind der eben erzeugte, sonst passen Tresor und öffentlicher Schlüssel auf dem Server nicht zusammen.
                return putBlock('keys', doc, true).then(function (saved) {
                    var st = saved && saved.data && saved.data.settings || {};
                    if (st.pub && st.pub !== g.pub) return C.importPriv(String(st.pkcs8 || '')).then(function (k) { priv = k; myPub = String(st.pub); });
                    priv = g.priv; myPub = g.pub;
                });
            });
        }).then(function () {
            if (allowNew && (!state.key || state.key.pub !== myPub)) return api('POST', { act: 'g18k_key_put', pub: myPub }).then(must).then(loadState);
        });
    }
    /** Ansichten und eigenen privaten Schlüssel leeren (Tresor gesperrt) */
    function clearAll() {
        priv = null; myPub = '';
        if (E) E.lock();
        views.forEach(function (v) { v.g18lock && v.g18lock(); });
    }
    function lockAll() { clearAll(); T.lock('knopf'); }
    /** Tresor schon offen (gespeicherter Schlüssel, anderer Bereich) → Formulare ohne Passwort öffnen, eins nach dem anderen */
    function runAutos() {
        if (!T.unlocked()) return;
        autos.reduce(function (p, f) { return p.then(f, f); }, Promise.resolve());
    }
    function lockForm(root, onUnlock, allowNew) {
        var form = root.querySelector('[data-g18k-lock]'), prog = form.querySelector('.g18v-prog'), status = root.querySelector('.g18k-status');
        function say(t) { if (status) status.textContent = t || ''; }
        function showNew(n) { form.querySelectorAll('.g18v-new').forEach(function (x) { x.hidden = !n || T.unlocked(); }); }
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var pw = form.elements.pw.value, pw2 = form.elements.pw2.value;
            form.elements.pw.value = ''; form.elements.pw2.value = '';
            if (!pw || running) return;
            running = true; prog.hidden = false; prog.value = 0; say('Schlüssel wird berechnet …');
            (priv ? Promise.resolve() : unlock(pw, pw2, prog, allowNew)).then(onUnlock).then(function () { form.hidden = true; }, function (e) { if (!T.unlocked()) clearAll(); say(e.message || 'Entsperren fehlgeschlagen.'); })
                .then(function () { prog.hidden = true; running = false; });
            pw = pw2 = '';
        });
        var running = false;   // ein Lauf je Formular (Absenden und automatisches Öffnen nie gleichzeitig)
        autos.push(function () {
            if (form.hidden || running) return;
            running = true;
            return (priv ? Promise.resolve() : unlock('', '', prog, allowNew)).then(onUnlock).then(function () { form.hidden = true; }, function (e) { say(e.message || ''); })
                .then(function () { running = false; });
        });
        return { form: form, say: say, showNew: showNew };
    }

    // ---------------------------------------------------------------- eigenes Kink-Profil
    var E = null, loads = [];
    if (ed) E = (function () {
        var cat = JSON.parse(ed.getAttribute('data-g18k-catalog') || '{}'), box = ed.querySelector('.g18k-cats'), edit = ed.querySelector('.g18k-edit');
        var known = {}, doc = null, busy = false;
        (cat.cats || []).forEach(function (c) { c[3].forEach(function (it) { known[it[0]] = { name: it[1], pp: c[2] === '18pp' }; }); });
        var L = lockForm(ed, function () { return kr.open(blocks.kinks.data || '').catch(function () { return null; }).then(function (d) {
            doc = blocks.kinks.data && d ? C.checkDoc(d, 'kinks') : C.empty('kinks'); render(); edit.hidden = false;
            return C.fp(myPub).then(function (f) { L.say('Entsperrt – ein Passwort für alle Bereiche. Dein Schlüssel: ' + fpShow(f)); });
        }); }, true);
        function sel(name, opts, val, label) {
            var s = el('select', { 'data-k': name, 'aria-label': label });
            if (name === 'l') s.appendChild(el('option', { value: '' }, '–'));
            Object.keys(opts).forEach(function (k) { var o = el('option', { value: k }, opts[k]); if (k === val) o.selected = true; s.appendChild(o); });
            return s;
        }
        function render() {
            var by = {}; box.textContent = '';
            doc.data.items.forEach(function (it) { if (!it.del && known[it.id]) by[it.id] = it; });
            (cat.cats || []).forEach(function (c) {
                var d = el('details', { class: 'g18k-cat' }), n = c[3].filter(function (it) { return by[it[0]]; }).length;
                d.appendChild(el('summary', {}, c[1] + (c[2] === '18pp' ? ' · 18++' : '') + (n ? ' (' + n + ')' : '')));
                var t = el('div', { class: 'g18k-rows' });
                c[3].forEach(function (it) {
                    var e = by[it[0]] || {}, row = el('div', { class: 'g18k-row', 'data-id': it[0] });
                    row.appendChild(el('span', { class: 'g18k-name', 'data-no-i18n': '' }, it[1]));
                    row.appendChild(sel('l', cat.levels, e.l || '', it[1] + ': Stufe'));
                    row.appendChild(sel('r', cat.roles, e.r || 'beides', it[1] + ': Rolle'));
                    row.appendChild(sel('v', cat.vis, e.v || 'privat', it[1] + ': Sichtbarkeit'));
                    t.appendChild(row);
                });
                d.appendChild(t); box.appendChild(d);
            });
        }
        function collect() {
            var now = Date.now(), old = {}, items = [], seen = {};
            doc.data.items.forEach(function (it) { old[it.id] = it; });
            box.querySelectorAll('.g18k-row').forEach(function (row) {
                var id = row.getAttribute('data-id'), g = function (k) { return row.querySelector('[data-k="' + k + '"]').value; };
                if (!g('l')) return;
                var it = { id: id, l: g('l'), r: g('r'), v: g('v') }, p = old[id];
                it.at = p && !p.del && p.l === it.l && p.r === it.r && p.v === it.v ? p.at : now;
                seen[id] = 1; items.push(it);
            });
            // nicht angezeigte Einträge (z. B. 18++ ohne 18++, Schlüssel nicht mehr in der Liste) bleiben unverändert im Tresor
            doc.data.items.forEach(function (it) { if (seen[it.id]) return; if (!known[it.id] && !it.del) items.push(it); else if (known[it.id]) items.push(it.del ? it : { id: it.id, del: 1, at: now }); });
            return { v: 1, kind: 'kinks', at: now, device: 'web', data: { items: items, settings: doc.data.settings || {} } };
        }
        /** harte Grenzen aus „Grenzen & Sicherheit“ (Stufe „Nein“) – nur, wenn der Block mit demselben Passwort offen ist */
        function limitLabels() {
            return api('GET', { act: 'get', kind: 'limits' }).then(function (r) {
                if (!r.ok || !r.data || !kr.knows(r.data)) return [];
                return kr.open(r.data).then(function (d) { return (C.checkDoc(d, 'limits').data.items || []).filter(function (x) { return !x.del && x.level === 'no' && x.label; }).slice(0, 50).map(function (x) { return String(x.label).slice(0, 60); }); });
            }).catch(function () { return []; });
        }
        function share(d) {
            var live = d.data.items.filter(function (x) { return !x.del && known[x.id]; }), peers = (state.peers || []).filter(function (p) { return p.pub; });
            var pick = function (f, pp) { var o = {}; live.forEach(function (x) { if (f(x) && (pp || !known[x.id].pp)) o[x.id] = { l: x.l, r: x.r }; }); return o; };
            // Review E3: harte Grenzen nie in die server-lesbare Abgleich-Kopie und nie an Freunde – nur ans bestätigte Paar (Ende-zu-Ende)
            var match = pick(function (x) { return x.v === 'match' && x.l !== 'nein'; }, true), skipped = (state.peers || []).length - peers.length, n = 0;
            return api('POST', { act: 'g18k_match_put', entries: JSON.stringify(match) }).then(must).then(limitLabels).then(function (lim) {
                return peers.reduce(function (p, peer) {
                    return p.then(function () {
                        var jobs = [['freunde', pick(function (x) { return x.v === 'freunde' && x.l !== 'nein'; }, peer.pp), []]];
                        if (peer.paar) jobs.push(['paar', pick(function (x) { return x.v === 'paar' || x.l === 'nein'; }, peer.pp), lim]);
                        return jobs.reduce(function (q, j) {
                            return q.then(function () {
                                if (!Object.keys(j[1]).length && !j[2].length) return api('POST', { act: 'g18k_share_del', peer: String(peer.uid), kind: j[0] }).then(must);
                                return C.shareSeal({ v: 1, kind: j[0], at: Date.now(), items: j[1], limits: j[2] }, j[0], priv, myPub, peer.pub)
                                    .then(function (blob) { n++; return api('POST', { act: 'g18k_share_put', peer: String(peer.uid), kind: j[0], data: blob }).then(must); });
                            });
                        }, Promise.resolve());
                    });
                }, Promise.resolve());
            }).then(function () { return { n: n, skipped: skipped, match: Object.keys(match).length }; });
        }
        ed.querySelector('[data-g18k="save"]').addEventListener('click', function () {
            if (!doc || busy || !priv) return;
            busy = true; L.say('Wird verschlüsselt …');
            putBlock('kinks', collect(), true).then(function (d) { doc = d; render(); return loadState().then(function () { return share(d); }); })
                .then(function (s) { L.say('Gespeichert. Abgleich: ' + s.match + ' Einträge · verschlüsselte Freigaben: ' + s.n + (s.skipped ? ' · ' + s.skipped + ' Person(en) ohne Schlüssel – teilen beim nächsten Speichern' : '') + '.'); },
                    function (e) { L.say(e.message || 'Speichern fehlgeschlagen.'); })
                .then(function () { busy = false; });
        });
        ed.querySelector('[data-g18k="legacy"]').addEventListener('click', function () {
            if (!doc) return;
            api('GET', { act: 'g18k_legacy' }).then(must).then(function (r) {
                var have = {}, n = 0; doc.data.items.forEach(function (it) { if (!it.del) have[it.id] = 1; });
                Object.keys(r.items || {}).forEach(function (id) { if (!have[id] && known[id]) { var e = r.items[id]; doc.data.items.push({ id: id, l: e.l, r: e.r, v: 'privat', at: Date.now() }); n++; } });
                render(); L.say(n ? n + ' Einträge übernommen (Sichtbarkeit „nur ich“) – zum Behalten speichern.' : 'Nichts Neues zu übernehmen.');
            }).catch(function (e) { L.say(e.message); });
        });
        ed.querySelector('[data-g18k="lock"]').addEventListener('click', lockAll);
        loads.push(Promise.all([loadBlock('kinks'), loadBlock('keys'), loadState()]).then(function () {
            L.showNew(!blocks.kinks.data && !blocks.kinks.probe && !blocks.keys.data);
            L.say(blocks.kinks.data ? 'Verschlüsselt gespeichert (Version ' + blocks.kinks.ver + ').' : 'Noch leer.');
        }).catch(function (e) { L.say(e.message || 'Fehler beim Laden.'); }));
        return { lock: function () { doc = null; box.textContent = ''; edit.hidden = true; L.form.hidden = false; L.showNew(!blocks.kinks || (!blocks.kinks.data && !blocks.kinks.probe && !(blocks.keys && blocks.keys.data))); L.say('Gesperrt.'); } };
    }());

    // ---------------------------------------------------------------- Freigaben anderer lesen (Profil-Ansicht, Paar)
    views.forEach(function (v) {
        var peer = parseInt(v.getAttribute('data-g18k-view') || v.getAttribute('data-g18k-partner') || '0', 10), out = v.querySelector('.g18k-out');
        if (!peer || !out) return;
        var names = JSON.parse(v.getAttribute('data-g18k-names') || '{}'), lv = JSON.parse(v.getAttribute('data-g18k-levels') || '{}'), partner = v.hasAttribute('data-g18k-partner');
        var L = lockForm(v, function () {
            out.textContent = '';
            var list = (state.shared || []).filter(function (s) { return s.owner === peer && (partner ? s.kind === 'paar' : true); });
            if (!list.length) { L.say('Diese Person teilt gerade nichts mit dir.'); return; }
            return list.reduce(function (p, s) {
                return p.then(function () { return C.shareOpen(s.data, s.kind, priv, myPub, s.pub); }).then(function (d) {
                    var items = d && d.items && typeof d.items === 'object' ? d.items : {};
                    out.appendChild(el('li', { class: 'g18-small' }, s.kind === 'paar' ? '💞 Für dich als Paar' : '👥 Für Freunde'));
                    Object.keys(items).forEach(function (id) {
                        if (!names[id]) return;   // unbekannt oder 18++ ohne 18++: nicht anzeigen
                        if (s.kind !== 'paar' && (items[id] || {}).l === 'nein') return;   // harte Grenzen nur aus dem Paar-Block (ältere Blöcke)
                        var e = items[id] || {}, li = el('li');
                        li.appendChild(el('b', { 'data-no-i18n': '' }, names[id]));
                        li.appendChild(el('span', { class: 'g18-chip' + (e.l === 'nein' ? ' g18-warn' : '') }, (lv.levels || {})[e.l] || '?'));
                        li.appendChild(el('span', { class: 'g18-small' }, (lv.roles || {})[e.r] || ''));
                        out.appendChild(li);
                    });
                    (Array.isArray(d.limits) ? d.limits : []).slice(0, 50).forEach(function (t) { var li = el('li'); li.appendChild(el('span', { class: 'g18-chip g18-warn' }, '⛔')); li.appendChild(el('span', { 'data-no-i18n': '' }, String(t).slice(0, 60))); out.appendChild(li); });
                }, function () { out.appendChild(el('li', { class: 'g18-small' }, 'Ein Block ist nicht lesbar (Schlüssel gewechselt) – er erscheint wieder, sobald die Person neu speichert.')); });
            }, Promise.resolve()).then(function () { return C.fp(list[0].pub); }).then(function (f) { L.say('Entschlüsselt. Schlüssel der Person: ' + fpShow(f) + ' (zum Vergleichen mit ihr).'); });
        }, false);
        v.g18lock = function () { out.textContent = ''; L.form.hidden = false; };
        loads.push(Promise.all([loadBlock('kinks').catch(function () { blocks.kinks = { data: '', probe: '' }; }), loadBlock('keys'), loadState()]).catch(function (e) { L.say(e.message || 'Fehler beim Laden.'); }));
    });

    // EIN Tresor: offen/wiederhergestellt → ohne Passwort öffnen; gesperrt (Knopf, Ablauf, anderer Tab, Tor zu, offline, Seite verlassen) → leeren
    var loaded = Promise.all(loads);
    document.addEventListener('g18t:open', function () { loaded.then(runAutos); });
    document.addEventListener('g18t:lock', clearAll);
    loaded.then(runAutos);
}());
