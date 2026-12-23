// SPDX-License-Identifier: AGPL-3.0-only
/* Medien: eigene Dateien (nur geladen, wenn der Server die Quelle oder die Karte liefert). Vor nsfw.js eingebunden. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ORDERS = [['new', 'neueste'], ['old', 'älteste'], ['name', 'Name'], ['random', 'zufällig']];
    const MARK = 'medien.php?box=';
    let folderSel = null, mayHide = false;

    function call(act, data) {
        const body = new URLSearchParams({ act });
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v ?? ''));
        return fetch('medien.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body }).then(async r => {
            let j; try { j = await r.json(); } catch (e) { throw new Error('Unerwartete Antwort (HTTP ' + r.status + ').'); }
            if (!r.ok || j.error) throw new Error(j.error || 'Fehler ' + r.status);
            return j;
        });
    }

    // Vorschau noch nicht fertig (503): Platzhalter zeigen und später noch einmal holen
    document.addEventListener('error', e => {
        const el = e.target;
        if (!el || !/^(IMG|VIDEO)$/.test(el.tagName)) return;
        const src = el.dataset.box || el.getAttribute('src') || '';
        if (src.indexOf(MARK) !== 0) return;
        e.stopImmediatePropagation();
        const n = +(el.dataset.tries || 0) + 1;
        el.dataset.box = src;
        el.dataset.tries = n;
        if (n > 12) { if (el.tagName === 'IMG') { el.src = 'assets/img/box-none.svg'; el.alt = 'Keine Vorschau möglich'; delete el.dataset.box; el.dataset.tries = 99; } return; }
        if (el.tagName === 'IMG') el.src = 'assets/img/box-wait.svg';
        setTimeout(() => { if (el.isConnected) el.src = src + '&r=' + n; }, Math.min(2000 + n * 1500, 15000));
    }, true);

    function folders(list) {
        if (!folderSel) return;
        const cur = folderSel.value;
        folderSel.innerHTML = '<option value="">alle Ordner</option>' + list.map(f => '<option value="' + esc(f) + '">' + esc(f) + '</option>').join('');
        folderSel.value = list.includes(cur) ? cur : '';
    }

    window.mdBox = {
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
                form.q.placeholder = 'Suche in Datei- und Ordnernamen (-wort schließt aus)';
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
            add('Melden', () => reportBox(p, ui));
            if (mayHide) add('Ausblenden', () => {
                if (!confirm('Diese Datei dauerhaft aus der Galerie ausblenden? Auf der Box bleibt sie.')) return;
                call('box_hide', { id: p.id }).then(r => { ui.toast(r.msg); ui.gone(); }).catch(x => ui.toast(x.message, true));
            });
        },
    };

    function reportBox(p, ui) {
        const box = $('#dcBox');
        if (!box) return;
        box.innerHTML = '<div class="mbx-report"><label>Grund<select id="mbxReason"><option value="minor">möglicherweise minderjährig</option><option value="consent">ohne Einverständnis/heimlich</option>'
            + '<option value="violence">Gewalt</option><option value="animal">mit Tieren</option><option value="other">Sonstiges</option></select></label>'
            + '<label>Notiz (freiwillig)<input type="text" id="mbxNote" maxlength="300"></label><button type="button" class="btn btn-sm" id="mbxSend">Meldung senden</button></div>';
        $('#mbxReason').focus();
        $('#mbxSend').addEventListener('click', () => {
            const reason = $('#mbxReason').value;
            call('box_report', { id: p.id, reason, note: $('#mbxNote').value }).then(r => {
                ui.toast(r.msg);
                box.innerHTML = '';
                if (reason === 'minor' || reason === 'consent') ui.gone();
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
