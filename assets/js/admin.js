/* Admin-Zentrale: Passwort-Anzeige & -Stärke, Dialoge, Zähler-Animation, Befehlspalette (Strg+K) */

// Aufbau wie die VRC-Nexus-App: Menü einklappen, Schnellinfo ein-/ausblenden, auf schmalen Fenstern beide als Schublade.
// Eingeklappt/ausgeblendet merkt sich der Browser per Cookie (nur Darstellung), damit admin.php es schon beim Laden setzt.
(function () {
    const body = document.body;
    if (!body.classList.contains('gna-app')) return;
    const side = document.getElementById('adSide'), info = document.getElementById('adInfo'), scrim = document.querySelector('.gna-scrim');
    const navBtn = document.querySelector('[data-gna-act="nav"]'), infoBtn = document.querySelector('[data-gna-act="info"]');
    const narrowInfo = matchMedia('(max-width: 1279px)'), narrowNav = matchMedia('(max-width: 899px)');
    const remember = (k, v) => { document.cookie = k + '=' + v + '; path=/; max-age=' + (v ? 31536000 : 0) + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); };
    let back = null;
    const sync = () => {
        const open = body.classList.contains('gna-nav-open') || body.classList.contains('gna-info-open');
        if (scrim) scrim.hidden = !open;
        if (navBtn) navBtn.setAttribute('aria-expanded', body.classList.contains('gna-nav-open') ? 'true' : 'false');
        if (infoBtn) infoBtn.setAttribute('aria-expanded', (narrowInfo.matches ? body.classList.contains('gna-info-open') : !body.classList.contains('gna-noinfo')) ? 'true' : 'false');
        // Schublade zu = nicht per Tab erreichbar; offen = Rest der Seite bleibt bedienbar über die Abdeckung (Klick schließt)
        if (side) side.toggleAttribute('inert', narrowNav.matches && !body.classList.contains('gna-nav-open'));
        if (info) info.toggleAttribute('inert', narrowInfo.matches && !body.classList.contains('gna-info-open'));
    };
    const close = (refocus) => {
        const was = body.classList.contains('gna-nav-open') || body.classList.contains('gna-info-open');
        body.classList.remove('gna-nav-open', 'gna-info-open');
        sync();
        if (was && refocus && back) back.focus();
    };
    const openDrawer = (cls, panel, btn) => {
        body.classList.remove('gna-nav-open', 'gna-info-open');
        body.classList.add(cls);
        back = btn;
        sync();
        const f = panel && (panel.querySelector('a[aria-current]') || panel.querySelector('a:not([tabindex="-1"]), button'));
        if (f) { f.focus({ preventScroll: true }); if (document.activeElement !== f) setTimeout(() => f.focus(), 220); }
    };
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-gna-act]');
        if (!b) return;
        const act = b.dataset.gnaAct;
        if (act === 'mini') {
            const on = body.classList.toggle('gna-mini');
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.setAttribute('aria-label', on ? 'Menü ausklappen' : 'Menü einklappen');
            remember('gn_adnav', on ? 'mini' : '');
        } else if (act === 'nav') {
            body.classList.contains('gna-nav-open') ? close(true) : openDrawer('gna-nav-open', side, b);
        } else if (act === 'info' || act === 'info-close') {
            if (narrowInfo.matches) { act === 'info' && !body.classList.contains('gna-info-open') ? openDrawer('gna-info-open', info, b) : close(true); }
            else { const off = act === 'info-close' ? true : !body.classList.contains('gna-noinfo'); body.classList.toggle('gna-noinfo', off); remember('gn_adinfo', off ? 'off' : ''); sync(); }
        } else if (act === 'grp') {   // Untermenü einer Gruppe auf-/zuklappen (die Gruppe der aktuellen Seite ist beim Laden offen)
            const g = b.closest('.gna-g'); if (!g) return;
            const on = g.classList.toggle('open');
            b.setAttribute('aria-expanded', on ? 'true' : 'false');
        } else if (act === 'nav-close' || act === 'close') {
            close(true);
        }   // „palette“ öffnet die Befehlspalette (unten)
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && (body.classList.contains('gna-nav-open') || body.classList.contains('gna-info-open'))) close(true); });
    const onChange = () => { close(false); };
    [narrowInfo, narrowNav].forEach(m => m.addEventListener ? m.addEventListener('change', onChange) : m.addListener(onChange));
    sync();
})();

(function () {
    const $ = (s, r = document) => r.querySelector(s);
    const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));

    // Passwort anzeigen/verbergen
    $$('[data-eye]').forEach(b => b.addEventListener('click', () => {
        const f = document.getElementById(b.dataset.eye);
        f.type = f.type === 'password' ? 'text' : 'password';
    }));

    // Passwort-Stärke
    $$('input[data-meter]').forEach(pw => {
        const wrap = pw.closest('.field-wrap');
        const bar = wrap.querySelector('.meter div'), label = wrap.querySelector('.meter-label');
        pw.addEventListener('input', () => {
            const v = pw.value;
            let s = 0;
            if (v.length >= 8) s++;
            if (v.length >= 12) s++;
            if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
            if (/\d/.test(v)) s++;
            if (/[^A-Za-z0-9]/.test(v)) s++;
            const steps = [['', 'transparent', 0], ['Sehr schwach', '#ff5555', 20], ['Schwach', '#ff5555', 40], ['Okay', '#f3c262', 60], ['Gut', '#50fa7b', 80], ['Stark', '#50fa7b', 100]];
            const [t, c, w] = v ? steps[Math.max(1, s)] : steps[0];
            bar.style.width = w + '%'; bar.style.background = c;
            label.textContent = t; label.style.color = c;
        });
    });

    // Zahlen hochzählen
    $$('[data-count]').forEach(el => {
        const target = +el.dataset.count;
        if (!target || matchMedia('(prefers-reduced-motion: reduce)').matches) { el.textContent = target; return; }
        const t0 = performance.now();
        const step = t => { const p = Math.min(1, (t - t0) / 700); el.textContent = Math.round(target * (1 - Math.pow(1 - p, 3))); if (p < 1) requestAnimationFrame(step); };
        requestAnimationFrame(step);
    });

    // ---------- Dialoge ----------
    const closeAll = () => $$('.modal-overlay.open').forEach(m => m.classList.remove('open'));
    document.addEventListener('click', e => { if (e.target.closest('[data-close]') || e.target.classList.contains('modal-overlay')) closeAll(); });
    // allgemeine Öffner: <button data-open="#idDesDialogs">
    $$('[data-open]').forEach(b => b.addEventListener('click', () => {
        const m = document.querySelector(b.dataset.open);
        if (!m) return;
        m.classList.add('open');
        const f = m.querySelector('input:not([type=hidden]), select, textarea');
        if (f) setTimeout(() => f.focus(), 30);
    }));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeAll(); });
    // Tabellen-Suche: <input data-vip-filter="#tabelle"> – Zeilen mit data-q werden gefiltert
    $$('[data-vip-filter]').forEach(inp => inp.addEventListener('input', () => {
        const q = inp.value.toLowerCase().trim();
        $$(inp.dataset.vipFilter + ' tr[data-q]').forEach(tr => { tr.hidden = q !== '' && !tr.dataset.q.includes(q); });
    }));

    // Benutzer anlegen / bearbeiten
    const uf = $('#userForm');
    if (uf) {
        const F = n => uf.elements[n];
        $$('[data-user-edit]').forEach(b => b.addEventListener('click', () => {
            uf.reset();
            const u = b.dataset.userEdit === 'new' ? null : JSON.parse(b.dataset.userEdit);
            F('id').value = u ? u.id : '';
            $('#userFormTitle').textContent = u ? '// ' + (u.display_name || u.username) + ' bearbeiten' : '// Benutzer anlegen';
            $('#pwLabel').textContent = u ? 'Neues Passwort (leer = unverändert)' : 'Passwort *';
            F('password').required = !u;
            // 🔑 Neues Passwort senden: nur für bestehende Konten (Link geht an die eigenen Kanäle des Kontos, admin.php user_pw_link)
            const sp = $('#sendPw'), pl = $('#pwLinkForm');
            if (sp && pl) { sp.hidden = !u; pl.elements.namedItem('id').value = u ? u.id : ''; const sh = $('#pwSendHint'); if (sh) sh.hidden = !u; }
            const pick = $('#rolePickWrap');   // Rollen bestehender Konten: über die Rollen-Chips
            if (pick) { pick.hidden = !!u; $$('input[name=role_id]', pick).forEach(x => { x.disabled = !!u; }); }
            if (u) {
                ['username', 'display_name', 'note'].forEach(k => F(k).value = u[k] || '');
                F('active').checked = u.active == 1;
                F('expires_at').value = u.expires_at || '';
                F('must_change_pw').checked = u.must_change_pw == 1;
            }
            $('#userModal').classList.add('open');
            F('username').focus();
        }));
        const plf = $('#pwLinkForm');
        if (plf) plf.addEventListener('submit', e => { if (!plf.elements.namedItem('id').value || !window.confirm(plf.dataset.confirm)) e.preventDefault(); });
        $('#genPw').addEventListener('click', () => {
            const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!$%&?#+';
            const a = new Uint32Array(14);
            crypto.getRandomValues(a);
            F('password').value = Array.from(a, x => chars[x % chars.length]).join('');
        });
        $('#copyPw').addEventListener('click', () => { if (F('password').value && navigator.clipboard) navigator.clipboard.writeText(F('password').value).then(() => { $('#copyPw').textContent = '✓'; setTimeout(() => $('#copyPw').textContent = '⧉', 1500); }); });
        if (location.hash === '#new') setTimeout(() => $('#newUserBtn').click(), 150);
    }

    // Rollen: alle/keine Rechte
    $$('[data-perm-all], [data-perm-none]').forEach(b => b.addEventListener('click', () => {
        $$('input[name="perms[]"]', b.closest('form')).forEach(cb => cb.checked = b.hasAttribute('data-perm-all'));
    }));

    // Kopieren (Einladungslinks, Wiederherstellungscodes)
    const copyOk = b => { const t = b.textContent; b.textContent = '✓ kopiert'; setTimeout(() => b.textContent = t, 1500); };
    $$('[data-copy], [data-copy-text]').forEach(b => b.addEventListener('click', () => {
        const txt = b.dataset.copyText !== undefined ? b.dataset.copyText : document.querySelector(b.dataset.copy).value;
        if (navigator.clipboard) navigator.clipboard.writeText(txt).then(() => copyOk(b));
    }));

    // Wiederherstellungscodes: „Fertig“ erst mit Häkchen „gesichert“ (ohne Skript bleibt es ein einfacher Link)
    $$('[data-rec-done]').forEach(a => {
        const chk = $(a.dataset.recDone);
        const sync = () => { a.setAttribute('aria-disabled', chk.checked ? 'false' : 'true'); a.style.opacity = chk.checked ? '' : '0.5'; };
        chk.addEventListener('change', sync);
        a.addEventListener('click', e => { if (!chk.checked) { e.preventDefault(); chk.focus(); } });
        sync();
    });

    // Benutzerliste: Suche & Filter
    const ut = $('#userTable');
    if (ut) {
        const q = $('#uSearch'), role = $('#uRole'), st = $('#uState'), cnt = $('#uCount');
        const bf = $('#bulkForm');
        const bulkUpdate = () => {
            if (!bf) return;
            const n = $$('.u-cb:checked').length;
            bf.hidden = n === 0;
            $('#bulkN').textContent = n;
        };
        const filter = () => {
            const s = q.value.toLowerCase().trim();
            let n = 0;
            $$('tbody tr', ut).forEach(tr => {
                const ok = (!s || tr.dataset.search.includes(s)) && (!role.value || (" " + tr.dataset.role + " ").includes(" " + role.value + " ")) && (!st.value || tr.dataset.flags.split(' ').includes(st.value));
                tr.hidden = !ok;
                if (ok) n++;
                else { const cb = $('.u-cb', tr); if (cb) cb.checked = false; }
            });
            cnt.textContent = n + ' angezeigt';
            bulkUpdate();
        };
        [q, role, st].forEach(el => el.addEventListener('input', filter));
        if (bf) {
            $$('.u-cb').forEach(cb => cb.addEventListener('change', bulkUpdate));
            $('#uAll').addEventListener('change', e => { $$('tbody tr:not([hidden]) .u-cb', ut).forEach(cb => cb.checked = e.target.checked); bulkUpdate(); });
            $('#bulkOp').addEventListener('change', e => { $('#bulkRole').hidden = e.target.value !== 'role'; $('#bulkDate').hidden = e.target.value !== 'expire'; });
            $('#bulkClear').addEventListener('click', () => { $$('.u-cb').forEach(cb => cb.checked = false); $('#uAll').checked = false; bulkUpdate(); });
        }
        filter();
    }

    // Rechte-Matrix: Spaltenkopf schaltet die ganze Rolle
    const mx = $('table.matrix');
    if (mx) $$('thead th', mx).forEach((th, col) => {
        if (!col) return;
        th.style.cursor = 'pointer';
        th.addEventListener('click', () => {
            const boxes = $$('tbody tr', mx).map(tr => tr.children[col]).filter(td => td && td.classList.contains('mx-c')).map(td => td.firstElementChild).filter(cb => !cb.disabled);
            const on = boxes.some(cb => !cb.checked);
            boxes.forEach(cb => { cb.checked = on; });
        });
    });

    // ---------- Befehlspalette ----------
    const pal = $('#palette');
    if (!pal || !window.PALETTE) return;
    const input = $('#paletteInput'), list = $('#paletteList');
    let sel = 0, shown = [];
    const score = (item, q) => {
        if (!q) return 1;
        const t = (item.label + ' ' + item.hint).toLowerCase();
        if (t.startsWith(q)) return 3;
        if (t.includes(q)) return 2;
        let i = 0;   // Buchstaben in Reihenfolge ("bnz" findet "Benutzer")
        for (const c of t) if (c === q[i]) i++;
        return i === q.length ? 1 : 0;
    };
    function render() {
        const q = input.value.toLowerCase().trim();
        shown = window.PALETTE.map(i => [i, score(i, q)]).filter(x => x[1] > 0).sort((a, b) => b[1] - a[1]).slice(0, 12).map(x => x[0]);
        sel = Math.min(sel, Math.max(0, shown.length - 1));
        list.innerHTML = shown.map((i, n) => '<a href="' + i.href.replace(/"/g, '&quot;') + '" class="' + (n === sel ? 'sel' : '') + '"><span></span><span></span><small></small></a>').join('') || '<div class="palette-foot">Nichts gefunden.</div>';
        $$('a', list).forEach((a, n) => { if (shown[n].img) { const m = document.createElement('img'); m.className = 'gn-pi'; m.src = shown[n].img; m.width = 20; m.height = 20; m.alt = ''; a.children[0].replaceChildren(m); } else a.children[0].textContent = shown[n].icon; a.children[1].textContent = shown[n].label; a.children[2].textContent = shown[n].hint; });
    }
    const openPal = () => { pal.hidden = false; input.value = ''; sel = 0; render(); input.focus(); };
    const closePal = () => { pal.hidden = true; };
    $$('#paletteBtn, [data-gna-act="palette"]').forEach(b => b.addEventListener('click', openPal));
    pal.addEventListener('click', e => { if (e.target === pal) closePal(); });
    input.addEventListener('input', () => { sel = 0; render(); });
    input.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown') { e.preventDefault(); sel = Math.min(sel + 1, shown.length - 1); render(); }
        if (e.key === 'ArrowUp') { e.preventDefault(); sel = Math.max(sel - 1, 0); render(); }
        if (e.key === 'Enter' && shown[sel]) location.href = shown[sel].href;
    });
    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); pal.hidden ? openPal() : closePal(); }
        if (e.key === 'Escape') { closePal(); closeAll(); }
    });
})();

// 9.3 VIP-Tafel 2.0: Vorschau der Abzeichen live (Farbe, Schrift, Animation, Kontrast zum Tafel-Hintergrund)
(function () {
    const board = document.querySelector('[data-vip-board]');
    if (!board) return;
    const lum = h => { const v = [1, 3, 5].map(i => parseInt(h.substr(i, 2), 16) / 255).map(c => c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4)); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
    const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const hex = s => { s = (s || '').trim().toLowerCase(); if (s && s[0] !== '#') s = '#' + s; if (/^#[0-9a-f]{3}$/.test(s)) s = '#' + s[1] + s[1] + s[2] + s[2] + s[3] + s[3]; return /^#[0-9a-f]{6}$/.test(s) ? s : ''; };
    const auto = c => ratio('#000000', c) >= ratio('#ffffff', c) ? '#000000' : '#ffffff';
    const bgIn = document.querySelector('[data-vip-bg]');
    function update() {
        const bg = hex(bgIn.value) || '#0b0f14';
        board.style.setProperty('--vb-bg', bg); board.style.setProperty('--vb-fg', auto(bg));
        document.querySelectorAll('tr[data-vip-style]').forEach(tr => {
            const g = tr.dataset.vipStyle;
            const c = hex(tr.querySelector('[name=color]').value) || '#38d5e6', t = hex(tr.querySelector('[name=text]').value) || auto(c), a = tr.querySelector('[name=anim]').value;
            const r = ratio(c, bg), chip = tr.querySelector('[data-vip-ratio]');
            chip.textContent = (r >= 4.5 ? '✔ ' : '✖ ') + r.toFixed(1).replace('.', ',') + ':1'; chip.className = 'vip-chip ' + (r >= 4.5 ? 'ok' : 'bad');
            board.querySelectorAll('[data-vip-prev="' + CSS.escape(g) + '"] .vip-badge').forEach(b => { b.style.setProperty('--vb-c', c); b.style.setProperty('--vb-t', t); b.className = 'vip-badge vb-' + a; });
        });
    }
    document.addEventListener('input', e => { if (e.target.closest('tr[data-vip-style]') || e.target === bgIn) update(); });
    document.addEventListener('change', e => { if (e.target.closest('tr[data-vip-style]') || e.target === bgIn) update(); });
})();
