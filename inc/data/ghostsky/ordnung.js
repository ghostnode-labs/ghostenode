/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostSky im Browser, Profil und Ordnung: „Mehr“-Menüs, Stummschalten/Blockieren/Ausblenden/Anheften, stumme Wörter, Feeds, Profil
 * bearbeiten, Melden. Nur auf Klick. Eigene Umsetzung. */
(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const page = window.gswPage;
    const report = $('gswReport'), rform = $('gswReportForm'), allow = $('gswAllow'), lists = $('gswLists');
    if (!page || !report) return;
    const tx = s => (window.gnT ? window.gnT(s) : s);
    const konto = () => rform.dataset.konto || '';
    const seg = window.Intl && Intl.Segmenter ? new Intl.Segmenter() : null;
    const length = t => (seg ? [...seg.segment(t)].length : [...t].length);
    let busy = false, target = null, opener = null;

    async function call(data) {
        const body = data instanceof FormData ? data : new URLSearchParams(data);
        body.set('konto', konto());
        try {
            const r = await fetch('ghostsky.php', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            return await r.json();
        } catch (e) { return { ok: false, error: 'Gerade nicht erreichbar – bitte noch einmal versuchen.' }; }
    }
    function show(dlg) { opener = document.activeElement; dlg.hidden = false; const f = dlg.querySelector('select, button, input'); if (f) f.focus(); }
    function hide(dlg) { dlg.hidden = true; if (opener && opener.isConnected) opener.focus(); }
    /** Antwort ohne Erfolg: Meldung, bei fehlenden Rechten das Fenster mit dem Knopf dazu */
    function fail(j) {
        if (j.allow) { $('gswABody').innerHTML = j.allow; show(allow); return; }
        page.say(j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.');
    }
    function closeMenus(except) { document.querySelectorAll('details.gsw-menu[open]').forEach(d => { if (d !== except) d.open = false; }); }

    const DONE = { muteactor: ['Stummschaltung aufgehoben.', 'Stummgeschaltet.'], blockactor: ['Blockierung aufgehoben.', 'Blockiert.'], hidepost: ['Wieder eingeblendet.', 'Beitrag ausgeblendet.'],
        pinpost: ['Vom Profil gelöst.', 'Am Profil angeheftet.'], feed_pin: ['Feed gelöst.', 'Feed angeheftet.'] };

    /** „Zu Liste hinzufügen“: Häkchen je eigener Liste */
    async function listsFor(b) {
        $('gswLBody').textContent = 'Lädt …';
        $('gswLMsg').textContent = '';
        $('gswLWho').textContent = b.dataset.who || tx('Ausgeblendetes Konto');
        show(lists);
        const j = await call({ act: 'lists_for', actor: b.dataset.actor });
        if (j.ok) $('gswLBody').innerHTML = j.items; else $('gswLBody').textContent = j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.';
        const first = $('gswLBody').querySelector('input, button');
        if (first) first.focus();
    }
    async function toggleMember(box) {
        const d = box.dataset;
        if (box.checked && d.mod !== undefined && !window.confirm(tx('Zu einer Sperrliste hinzufügen? Das ist öffentlich und gilt für alle, die die Liste abonniert haben.'))) { box.checked = false; return; }
        box.disabled = true;
        const j = await call({ act: 'member', did: d.did, rkey: d.rkey, actor: d.actor, on: box.checked ? '1' : '', rec: d.rec });
        box.disabled = false;
        if (j.ok) { d.rec = j.rec || ''; $('gswLMsg').textContent = j.message || ''; return; }
        box.checked = !box.checked;
        $('gswLMsg').textContent = j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.';
    }
    /** „Allen folgen“: erst zählen, dann mit genau dieser Zahl bestätigen; höchstens 50 je Klick */
    async function followAll(b) {
        if (busy) return;
        busy = true; b.disabled = true;
        const ref = { did: b.dataset.did, rkey: b.dataset.rkey };
        let j = await call(Object.assign({ act: 'followplan' }, ref));
        if (j.ok && window.confirm(tx('Diesen Personen jetzt folgen? Folgen ist öffentlich.') + '\n' + tx('Anzahl jetzt:') + ' ' + j.batch + (j.n > j.batch ? '\n' + tx('Insgesamt offen:') + ' ' + j.n + (j.partial ? '+' : '') : ''))) {
            j = await call(Object.assign({ act: 'followall', ok: '1', n: j.batch }, ref));
            if (j.ok) { await page.reload(); page.say(j.followed + ' ' + tx('Personen gefolgt.') + (j.left ? ' ' + tx('Noch offen:') + ' ' + j.left : '')); }
        } else if (j.ok) j = { ok: true };
        busy = false; b.disabled = false;
        if (!j.ok) fail(j);
    }

    async function act(b) {
        const name = b.dataset.ord, d = b.dataset;
        const menu = b.closest('details.gsw-menu');
        if (name === 'lists_for') { if (menu) menu.open = false; listsFor(b); return; }
        if (name === 'followplan') { followAll(b); return; }
        if (name === 'report') {
            target = d.actor ? { actor: d.actor } : { did: d.did, rkey: d.rkey };
            $('gswRWho').textContent = d.who || tx('Ausgeblendetes Konto');
            rform.reset(); $('gswRMsg').textContent = '';
            rform.querySelector('[type="submit"]').disabled = false;
            if (menu) menu.open = false;
            show(report);
            return;
        }
        const p = { act: name };
        ['actor', 'did', 'rkey', 'on', 'rec', 'id', 'vor', 'key', 'kind', 'cursor'].forEach(k => { if (d[k] !== undefined) p[k] = d[k]; });
        if (d.ask) {
            if (!window.confirm(tx(d.ask) + (d.n !== undefined ? '\n' + tx('Mitglieder:') + ' ' + d.n : ''))) return;
            p.ok = '1';
        }
        if (name === 'member' && !window.confirm(tx('Diese Person aus der Liste entfernen?'))) return;
        if (name === 'live_end' && !window.confirm(tx('Live-Status jetzt beenden?'))) return;
        if (name === 'labeler_set' && d.on !== '1' && !window.confirm(tx('Diesen Label-Dienst abbestellen?'))) return;
        if (name === 'blockactor' && d.on === '1') {
            if (!window.confirm(tx('Dieses Konto blockieren? Blockieren ist bei Bluesky öffentlich sichtbar (Stummschalten nicht).'))) return;
            p.ok = '1';
        }
        if (name === 'hidden_trim' && !window.confirm(tx('Die ältesten 100 ausgeblendeten Beiträge wieder einblenden?'))) return;
        if (name === 'feed_remove' && !window.confirm(tx('Diesen Feed entfernen?'))) return;
        if (name === 'word_delete' && !window.confirm(tx('Dieses stumme Wort löschen?'))) return;
        if (busy) return;
        busy = true; b.disabled = true;
        const j = await call(p);
        busy = false; b.disabled = false;
        if (menu) menu.open = false;
        if (!j.ok) { fail(j); return; }
        // Löschen in Portionen: Knopf bleibt und macht beim nächsten Klick weiter
        if (j.done === false) {
            b.dataset.cursor = j.cursor || '';
            page.say((j.hint ? tx(j.hint) + ' ' : '') + tx('Einträge entfernt:') + ' ' + j.removed + ' · ' + tx('noch übrig, etwa:') + ' ' + j.left + ' – ' + tx('bitte noch einmal auf „Löschen“ klicken.'));
            return;
        }
        if (j.go) { page.go(j.go); await new Promise(r => setTimeout(r, 0)); page.say(j.message || ''); return; }
        // ausblenden: gleich weg, mit „Rückgängig“
        const post = b.closest('.gsw-post');
        if (name === 'hidepost' && d.on === '1' && post) {
            const box = document.createElement('p'); box.className = 'gsw-note gsw-undo';
            const s = document.createElement('span'); s.textContent = 'Beitrag ausgeblendet.';
            const u = document.createElement('button'); u.type = 'button'; u.className = 'gsw-act'; u.textContent = 'Rückgängig';
            u.addEventListener('click', async () => {
                const r = await call({ act: 'hidepost', did: d.did, rkey: d.rkey, on: '' });
                if (!r.ok) { fail(r); return; }
                box.replaceWith(post); page.say('Wieder eingeblendet.');
            });
            box.append(s, ' ', u); post.replaceWith(box); u.focus();
            return;
        }
        await page.reload();
        // nach dem Neuladen wieder an dieselbe Stelle (Reihenfolge per Tastatur)
        if (d.id) {
            const row = [...document.querySelectorAll('#gswList [data-ord="' + name + '"]')].find(x => x.dataset.id === d.id && x.dataset.dir === d.dir);
            const any = [...document.querySelectorAll('#gswList [data-id]')].find(x => x.dataset.id === d.id && !x.disabled);
            const f = row && !row.disabled ? row : any;
            if (f) f.focus();
        }
        const done = DONE[name];
        page.say(j.message || (done ? done[d.on === '1' ? 1 : 0] : ''));
    }

    // Menü nie über den Fensterrand hinaus
    document.addEventListener('toggle', e => {
        const d = e.target;
        if (!d.classList || !d.classList.contains('gsw-menu') || !d.open) return;
        const box = d.querySelector('.gsw-menu-box');
        box.style.left = '0px';
        const r = box.getBoundingClientRect(), over = r.right - (document.documentElement.clientWidth - 8);
        if (over > 0) box.style.left = -Math.min(over, r.left - 8) + 'px';
    }, true);
    document.addEventListener('click', e => {
        const menu = e.target.closest('details.gsw-menu');
        closeMenus(menu);
        const b = e.target.closest('button');
        if (b && b.classList.contains('gsw-wedit')) wordForm(b);
        else if (b && b.dataset.ord) act(b);
        else if (b && b.classList.contains('gsw-dlgclose')) hide(b.closest('.gsw-dlg'));
        else if (e.target === report || e.target === allow || e.target === lists) hide(e.target);
    });
    document.addEventListener('keydown', e => {
        const dlg = [allow, report, lists].find(x => !x.hidden) || null;
        if (e.key === 'Escape') {
            if (dlg) { hide(dlg); return; }
            const open = document.querySelector('details.gsw-menu[open]');
            if (open) { open.open = false; open.querySelector('summary').focus(); }
            return;
        }
        if (e.key !== 'Tab' || !dlg) return;
        const f = [...dlg.querySelectorAll('button, textarea, input:not([type=hidden]), select, a[href]')].filter(x => !x.disabled && x.offsetParent);
        const first = f[0], last = f[f.length - 1];
        if (!dlg.contains(document.activeElement) || (e.shiftKey && document.activeElement === first)) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });

    document.addEventListener('change', async e => {
        const x = e.target;
        if (x.dataset.member !== undefined) { toggleMember(x); return; }
        if (x.dataset.label === undefined || !x.value) return;
        x.disabled = true;
        const j = await call({ act: 'label_set', actor: x.dataset.actor, val: x.dataset.label, vis: x.value });
        x.disabled = false;
        if (!j.ok) { fail(j); return; }
        const empty = x.querySelector('option[value=""]');
        if (empty) empty.remove();
        page.say(j.message || 'Gespeichert.');
    });

    rform.addEventListener('submit', async e => {
        e.preventDefault();
        if (busy || !target) return;
        if (!window.confirm(tx('Meldung jetzt an die Bluesky-Moderation senden?'))) return;
        const send = rform.querySelector('[type="submit"]');
        busy = true; send.disabled = true; $('gswRMsg').textContent = 'Wird gesendet …';
        const j = await call(Object.assign({ act: 'report', ok: '1', reason: rform.elements.reason.value, text: rform.elements.text.value }, target));
        busy = false;
        if (j.ok) { hide(report); page.say(j.message || 'Meldung gesendet.'); return; }
        if (j.allow) { hide(report); fail(j); return; }
        // „schon gesendet“ oder unklar: kein zweiter Versuch aus diesem Fenster
        send.disabled = j.why === 'doppelt' || j.why === 'unknown';
        $('gswRMsg').textContent = j.error || '';
    });

    /** stummes Wort ändern: das Formular entsteht erst beim Klick */
    function wordForm(b) {
        const row = b.closest('.gsw-word > div'), tpl = $('gswWordT');
        const open = row.querySelector('form');
        if (open) { open.remove(); b.setAttribute('aria-expanded', 'false'); return; }
        if (!tpl) return;
        const form = tpl.content.firstElementChild.cloneNode(true);
        form.elements.key.value = b.dataset.key;
        form.elements.value.value = b.dataset.value;
        form.elements.target.value = b.dataset.target;
        form.elements.expiry.value = 'keep';
        form.elements.nofollow.checked = b.dataset.nofollow === '1';
        row.append(form);
        b.setAttribute('aria-expanded', 'true');
        form.elements.value.focus();
    }
    /** Konflikt im Profil: Getipptes bleibt, Unberührtes bekommt den neuen Stand, daneben steht der aktuelle */
    function conflict(form, j) {
        form.querySelectorAll('.gsw-current').forEach(x => x.remove());
        form.elements.cid.value = j.cid;
        Object.keys(j.current).forEach(k => {
            const field = form.elements[k];
            if (!field) return;
            const now = j.current[k];
            if (field.value === field.defaultValue) { field.value = now; field.defaultValue = now; return; }
            if (field.value === now) return;
            const p = document.createElement('p'); p.className = 'gsw-note gsw-current';
            const label = document.createElement('span'); label.textContent = 'Aktueller Stand:';
            const value = document.createElement('b'); value.setAttribute('data-no-i18n', ''); value.textContent = now || '–';
            p.append(label, ' ', value);
            field.closest('label').after(p);
        });
        form.querySelectorAll('[data-max]').forEach(count);
    }
    /** Zähler an den Profil-Feldern */
    function count(field) {
        const c = field.closest('label') && field.closest('label').querySelector('.gsw-cnt');
        if (!c) return;
        const n = length(field.value.trim()), max = +field.dataset.max;
        c.textContent = n + ' / ' + max;
        c.classList.toggle('over', n > max);
    }
    document.addEventListener('input', e => { if (e.target.dataset && e.target.dataset.max) count(e.target); });
    document.addEventListener('focusin', e => { if (e.target.dataset && e.target.dataset.max) count(e.target); });

    document.addEventListener('submit', async e => {
        const f = e.target;
        if (!f.dataset.ordform) return;
        e.preventDefault();
        if (busy) return;
        const name = f.dataset.ordform;
        const required = [...f.querySelectorAll('input[required]')].find(x => !x.value.trim()) || f.querySelector('input[required]');
        if (required && !required.value.trim()) { required.focus(); return; }
        const data = new FormData(f);
        data.set('act', name);
        // gsw_files erwartet Felder als Liste
        ['avatar', 'banner'].forEach(k => { const file = data.get(k); data.delete(k); if (file && file.size) data.append(k + '[]', file); });
        const button = f.querySelector('[type="submit"]'), note = f.querySelector('[role="status"]');
        busy = true; button.disabled = true; if (note) note.textContent = 'Wird gespeichert …';
        const j = await call(data);
        busy = false; button.disabled = false; if (note) note.textContent = '';
        if (j.why === 'swap') {
            if (j.current) { conflict(f, j); if (note) note.textContent = j.error; } else { await page.reload(); page.say(j.error); }
            return;
        }
        if (!j.ok) { if (note && !j.allow) note.textContent = j.error || ''; else fail(j); return; }
        if (name === 'profile_save') { const me = document.querySelector('.gsw-left [data-go="me"]'); if (me) me.click(); await new Promise(r => setTimeout(r, 0)); page.say(j.message || 'Profil gespeichert.'); return; }
        if (j.go) { page.go(j.go); await new Promise(r => setTimeout(r, 0)); page.say(j.message || 'Gespeichert.'); return; }
        await page.reload();
        page.say(j.message || (name === 'feed_add' ? 'Feed angeheftet.' : 'Gespeichert.'));
    });
})();
