// SPDX-License-Identifier: AGPL-3.0-only
/* Medien: eigene Dateien (nur geladen, wenn der Server die Quelle oder die Karte liefert). Vor nsfw.js eingebunden. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ORDERS = [['new', 'neueste'], ['old', 'älteste'], ['name', 'Name'], ['random', 'zufällig']];
    const MARK = 'medien.php?box=';
    let folderSel = null, mayHide = false, T = {};
    try { T = JSON.parse(($('#mbxText') || {}).textContent || '{}'); } catch (e) { /* ohne Texte keine Knöpfe */ }

    function call(act, data) {
        const body = new URLSearchParams({ act });
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v ?? ''));
        return fetch('medien.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body }).then(async r => {
            let j; try { j = await r.json(); } catch (e) { throw new Error('Unerwartete Antwort (HTTP ' + r.status + ').'); }
            if (!r.ok || j.error) throw new Error(j.error || 'Fehler ' + r.status);
            return j;
        });
    }

    // Laden mit Geduld. Ein Bild-Fehler nennt den Grund nicht: eine HEAD-Anfrage (holt nichts) fragt nach dem Stand.
    //   404 = gibt es nicht (sofort „keine Vorschau“) · 503/429 = kommt noch (mit wachsendem Abstand, Sichtbares zuerst) · HTML = Zugang zu: nichts mehr laden
    const WAIT = 'assets/img/box-wait.svg', NONE = 'assets/img/box-none.svg';
    const tries = new WeakMap(), waiting = new Map(), given = new Set();
    let timer = null, closed = false;
    const limit = () => +((($('#mbxText') || {}).dataset || {}).max || 900) * 1000;   // so lange (sichtbar gewartet), dann der Knopf
    const view = el => !!el.closest('#lbMedia');
    const hid = el => !!(el.parentElement && el.parentElement.closest('[hidden]'));   // nur die Umgebung: das große Bild selbst ist bis zum Laden versteckt
    const alive = el => el.isConnected && !(view(el) && hid(el));   // geschlossene Großansicht: nie weiterladen
    const onScreen = el => { const r = el.getBoundingClientRect(); return r.bottom > 0 && r.top < innerHeight && r.width > 0; };

    function stop() {
        closed = true; waiting.clear(); clearInterval(timer); timer = null;
        const box = $('#lbMedia');
        if (box) box.querySelectorAll('.mbx-fetch, .mbx-again').forEach(x => x.remove());
    }
    const prune = () => given.forEach(x => { if (!x.isConnected) given.delete(x); });   // neu gezeichnete Kacheln vergessen

    function queue(el, s, ms) {
        s.due = Date.now() + ms;
        waiting.set(el, s);
        if (!timer) timer = setInterval(tick, 500);
    }

    function tick() {
        if (closed || document.hidden || document.querySelector('.gn-lock')) return;
        const due = [];
        waiting.forEach((s, el) => {
            if (!alive(el)) waiting.delete(el);
            else if (s.due <= Date.now() && !hid(el)) due.push([view(el) ? 0 : onScreen(el) ? 1 : 2, el, s]);
        });
        due.sort((a, b) => a[0] - b[0]).slice(0, 4).forEach(([, el, s]) => { waiting.delete(el); load(el, s); });
        if (!waiting.size) { clearInterval(timer); timer = null; }
    }

    function load(el, s) {
        el.setAttribute('src', s.src + '&r=' + s.n);
        if (el.tagName === 'VIDEO') { el.load(); el.play().catch(() => {}); }
    }

    function line(cls, role, text) {
        const p = document.createElement('p');
        p.className = cls;
        p.setAttribute('role', role);
        setTimeout(() => { p.textContent = text; }, 0);   // erst leer einfügen, damit Vorleseprogramme es ansagen
        return p;
    }

    function again(fn) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm mbx-again';
        b.textContent = T.again || 'Noch einmal versuchen';
        b.addEventListener('click', e => { e.stopPropagation(); fn(); });
        return b;
    }

    function none(el) {
        waiting.delete(el);
        if (view(el)) {
            const box = $('#lbMedia');
            box.querySelectorAll('.mbx-fetch, .mbx-full, video, .gp').forEach(x => x.remove());
            box.append(line('mbx-fail', 'alert', T.gone || 'Ließ sich nicht holen.'));
            return;
        }
        el.src = NONE;
        el.alt = T.none || 'Keine Vorschau möglich';
    }

    function giveUp(el, s) {
        const restart = x => { const y = tries.get(x); if (!y || !alive(x)) return; y.waited = 0; y.ready = 0; y.n++; queue(x, y, 0); };
        if (view(el)) {
            const box = $('#lbMedia'), msg = line('mbx-fail', 'alert', T.slow || 'Noch nicht fertig geholt.');
            const b = again(() => {
                msg.remove(); b.remove(); note(el); restart(el);
                const x = $('[data-close]', box.parentElement);   // der Knopf verschwindet: Fokus nie ins Leere
                if (x) x.focus();
            });
            box.querySelectorAll('.mbx-fetch').forEach(x => x.remove());
            box.append(msg, b);
            return;
        }
        el.src = NONE;
        el.alt = T.slow || 'Noch nicht fertig geholt.';
        prune();
        given.add(el);
        const grid = el.closest('.ns-grid') || el.parentElement;   // nicht das Elternteil der Kachel: die bekommt mitunter eine eigene Hülle
        if (grid.querySelector('.mbx-bar')) return;
        const bar = document.createElement('div');
        bar.className = 'mbx-bar';
        bar.append(line('mbx-fail', 'status', T.slowall || 'Nicht alles geladen.'), again(() => {
            bar.remove();
            prune();
            let first = null;
            given.forEach(x => { if (grid.contains(x)) { given.delete(x); first = first || x.closest('[data-i]'); x.src = WAIT; x.alt = ''; restart(x); } });
            const next = first || grid.querySelector('[data-i]');
            if (next) next.focus({ preventScroll: true });
        }));
        grid.append(bar);
    }

    function note(el) {
        const box = $('#lbMedia');
        if (box && view(el) && !box.querySelector('.mbx-fetch')) box.append(line('mbx-fetch', 'status', el.tagName === 'VIDEO' ? (T.fetchv || 'Video wird geholt …') : (T.fetch || 'Bild wird geholt …')));
    }

    function failed(el, s) {
        if (closed) return;
        prune();
        fetch(s.src, { method: 'HEAD', credentials: 'same-origin', cache: 'no-store' })
            .then(r => ({ st: r.status, type: r.headers.get('content-type') || '', ra: +r.headers.get('retry-after') || 0 }), () => ({ st: 0, type: '', ra: 0 }))
            .then(r => {
                if (closed || !alive(el)) return;
                if (r.st === 401 || r.st === 403 || (r.st === 200 && /^text\/html/i.test(r.type))) return stop();   // Not-Aus, Sperre, abgemeldet
                if (r.st === 404) return none(el);
                if (r.st === 200) return ++s.ready > 2 ? none(el) : queue(el, s, 500);   // inzwischen fertig; lässt es sich trotzdem nicht zeigen: kaputt
                const ms = Math.max(r.ra * 1000, view(el) ? Math.min(1000 + s.n * 500, 5000) : Math.min(1500 + s.n * 1500, 20000));
                s.waited += ms;
                if (s.waited > limit()) return giveUp(el, s);
                note(el);
                queue(el, s, ms);
            });
    }

    document.addEventListener('error', e => {
        const el = e.target;
        if (!el || !/^(IMG|VIDEO)$/.test(el.tagName)) return;
        const src = el.getAttribute('src') || '';
        if (!tries.has(el) && src.indexOf(MARK) !== 0) return;
        e.stopImmediatePropagation();
        if (src.indexOf(MARK) !== 0) return;   // ein Platzhalter selbst
        if (el.classList.contains('mbx-prev')) { el.remove(); return; }
        const s = tries.get(el) || { src: src.replace(/&r=\d+$/, ''), n: 0, waited: 0, ready: 0 };
        tries.set(el, s);
        s.n++;
        if (el.tagName === 'IMG' && !view(el)) el.src = WAIT;
        failed(el, s);
    }, true);
    document.addEventListener('loadeddata', e => {
        if (e.target.tagName === 'VIDEO' && tries.has(e.target)) $('#lbMedia').querySelectorAll('.mbx-fetch, .mbx-fail').forEach(x => x.remove());
    }, true);

    // Großansicht eines Bildes: die fertige Vorschau (falls da) mit Hinweis, bis das große Bild angekommen ist
    function showView(p, box) {
        const ready = [...document.querySelectorAll('img')].find(i => {
            const s = i.getAttribute('src') || '';
            return (s === p.preview || s.indexOf(p.preview + '&') === 0) && i.complete && i.naturalWidth > 0;
        });
        box.textContent = '';
        if (ready) {
            const small = document.createElement('img');
            small.className = 'mbx-prev';
            small.alt = '';
            small.src = ready.getAttribute('src');
            box.append(small);
        }
        if (closed) return;   // Zugang zu: nichts mehr holen
        box.append(line('mbx-fetch', 'status', T.fetch || 'Bild wird geholt …'));
        const full = document.createElement('img');
        full.className = 'mbx-full';
        full.alt = p.title || '';
        full.hidden = true;
        full.addEventListener('load', () => { box.querySelectorAll('.mbx-prev, .mbx-fetch, .mbx-fail').forEach(x => x.remove()); full.hidden = false; });
        box.append(full);
        // kurz warten: beim schnellen Blättern wird nur geholt, was stehen bleibt
        setTimeout(() => { if (!closed && full.isConnected && !hid(full)) full.src = p.sample; }, 200);
    }

    function folders(list) {
        if (!folderSel) return;
        const cur = folderSel.value;
        folderSel.innerHTML = '<option value="">alle Ordner</option>' + list.map(f => '<option value="' + esc(f) + '">' + esc(f) + '</option>').join('');
        folderSel.value = list.includes(cur) ? cur : '';
    }

    window.mdBox = {
        view: showView,
        held: () => given.size,   // für den Test
        folder: () => (folderSel ? folderSel.value : ''),
        result(r) { mayHide = !!r.mod; if (r.folders) folders(r.folders); },
        provChanged(isBox, form, std) {
            if (isBox) {
                if (!folderSel) {
                    folderSel = document.createElement('select');
                    folderSel.id = 'boxFolder';
                    folderSel.setAttribute('aria-label', 'Ordner');
                    folderSel.setAttribute('data-no-i18n', '');
                    folderSel.innerHTML = '<option value="">alle Ordner</option>';
                    folderSel.addEventListener('change', () => form.requestSubmit());
                    form.order.insertAdjacentElement('afterend', folderSel);
                }
                folderSel.hidden = false;
                if (!form.order.dataset.box) {
                    const prev = form.order.value;
                    form.order.innerHTML = ORDERS.map(([v, l]) => '<option value="' + v + '">' + l + '</option>').join('');
                    form.order.value = ORDERS.some(o => o[0] === prev) ? prev : 'new';
                    form.order.dataset.box = '1';
                }
                form.rating.hidden = true;
            } else {
                if (folderSel) folderSel.hidden = true;
                form.rating.hidden = false;
                if (form.order.dataset.box) {
                    form.order.dataset.box = '';
                    if (!form.order.dataset.rg) { form.order.innerHTML = std; form.order.value = 'new'; }
                }
            }
        },
        lightbox(p, acts, ui) {
            if (!acts) return;
            const add = (label, fn) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm'; b.textContent = label; b.addEventListener('click', fn); acts.append(b); return b; };
            if (!T.reasons) return;
            add(T.report, () => reportBox(p, ui));
            if (mayHide) add(T.hide, () => {
                if (!confirm(T.ask)) return;
                call('box_hide', { id: p.id }).then(r => { ui.toast(r.msg); ui.gone(); }).catch(x => ui.toast(x.message, true));
            });
        },
    };

    function reportBox(p, ui) {
        const box = $('#dcBox');
        if (!box) return;
        box.innerHTML = '<div class="mbx-report"><label>' + esc(T.reason) + '<select id="mbxReason">' + Object.entries(T.reasons).map(([k, v]) => '<option value="' + esc(k) + '">' + esc(v) + '</option>').join('') + '</select></label>'
            + '<label>' + esc(T.note) + '<input type="text" id="mbxNote" maxlength="300"></label><button type="button" class="btn btn-sm" id="mbxSend">' + esc(T.send) + '</button></div>';
        $('#mbxReason').focus();
        $('#mbxSend').addEventListener('click', () => {
            const reason = $('#mbxReason').value;
            call('box_report', { id: p.id, reason, note: $('#mbxNote').value }).then(r => {
                ui.toast(r.msg);
                box.innerHTML = '';
                if (T.instant.includes(reason)) ui.gone();
            }).catch(x => ui.toast(x.message, true));
        });
    }

    // Karte in den Einstellungen (nur Besitzerin)
    const card = $('#mbxCard');
    if (!card) return;
    const val = id => ($('#' + id) || {}).value || '';
    const state = (t, ok) => { const s = $('#mbxState'); s.textContent = t; s.classList.toggle('ok', !!ok); };
    function show(c) {
        if (!c) return;
        $('#mbxInfo').textContent = c.info;
        const u = $('[data-mbx=unhide]', card);
        if (u) u.hidden = !c.hand;
        state(c.verbunden ? 'Verbunden (nur lesen)' : (c.msg || (c.has_pw ? 'Noch nicht getestet' : 'Noch nicht verbunden')), c.verbunden);
        $('#mbxPw').placeholder = c.has_pw ? 'leer lassen = behalten' : 'Passwort des Sub-Accounts';
    }
    function run(what, extra) {
        const cfg = { host: val('mbxHost'), user: val('mbxUser'), password: val('mbxPw'), cap_mb: val('mbxCap') };
        const p = what === 'save' ? call('box_cfg', cfg)
            : what === 'remove' ? call('box_cfg', { remove: 1 })
            : what === 'test' ? call('box_test', extra || {})
            : what === 'reindex' ? call('box_reindex') : call('box_unhide');
        state('Bitte warten …');
        p.then(r => {
            if (r.confirm) { show(r.card); if (confirm(r.msg + '\n\nDiesen Schlüssel bestätigen?')) run('test', { confirm: r.confirm }); return; }
            show(r.card);
            if (what === 'save') $('#mbxPw').value = '';
            if (what === 'remove') { ['mbxHost', 'mbxUser', 'mbxPw'].forEach(i => { $('#' + i).value = ''; }); }
            if (r.msg) state(r.msg, !!r.ok && (what !== 'test' || (r.card && r.card.verbunden)));
        }).catch(x => state(x.message));
    }
    card.addEventListener('click', e => {
        const b = e.target.closest('[data-mbx]');
        if (!b) return;
        if (b.dataset.mbx === 'remove' && !confirm('Zugang entfernen und Zwischenspeicher leeren?')) return;
        run(b.dataset.mbx);
    });
    card.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); run('save'); } });
})();
