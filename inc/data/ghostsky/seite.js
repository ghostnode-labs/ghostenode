/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostSky im Browser (ghostsky.php): holt fertige, vom Server entwertete Ausschnitte (nur eigene Aktionsnamen), blättert per Knopf/Beobachter,
 * Großansicht und Videos (hls.js, Apache-2.0, assets/vendor). Eigene Umsetzung. */
(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const head = $('gswHead'), list = $('gswList'), msg = $('gswMsg'), more = $('gswMore'), lb = $('gswLb');
    let next = null, run = 0, loading = false, last = null;
    const konto = () => { const s = list && list.closest('[data-konto]'); return s ? s.dataset.konto : ''; };

    const say = t => { if (!msg) return; msg.textContent = t; msg.hidden = !t; };
    async function call(params) {
        const body = new URLSearchParams(params);
        const r = await fetch('ghostsky.php', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        return r.json();
    }
    /** Ansicht laden; append = nächste Seite anhängen */
    async function load(params, append) {
        if (!list) return;
        const mine = ++run;
        loading = true; list.setAttribute('aria-busy', 'true'); more.hidden = true; say('Lädt …');
        let j;
        try { j = await call(params); } catch (e) { j = { ok: false, error: 'Gerade nicht erreichbar – bitte noch einmal versuchen.' }; }
        if (mine !== run) return;
        loading = false; list.setAttribute('aria-busy', 'false');
        if (!j.ok) {
            say(j.error || '');
            if (!append) { head.innerHTML = ''; list.innerHTML = ''; }
            else more.hidden = !next;
            if (j.why === 'expired') location.reload();
            return;
        }
        say('');
        if (append) list.insertAdjacentHTML('beforeend', j.items);
        else { head.innerHTML = j.head; list.innerHTML = j.items; window.scrollTo(0, 0); }
        next = j.next; more.hidden = !next;
        // Mitteilungen sind gezeigt: Stand bis zur neuesten gezeigten melden, danach die Zahl am Menüpunkt neu
        if (params.act === 'notifications') {
            if (j.seen) await call({ act: 'seen', at: j.seen, konto: konto() }).catch(() => null);
            badge();
        }
    }
    /** Zahl ungelesener Mitteilungen am Menüpunkt (Zahl sichtbar, Wort für Screenreader) */
    async function badge() {
        const b = document.querySelector('.gsw-left [data-go="notifications"]');
        if (!b || !list) return;
        const j = await call({ act: 'badge' }).catch(() => null);
        if (!j || !j.ok) return;
        let n = b.querySelector('.gsw-badge-n');
        if (!j.count) { if (n) n.remove(); return; }
        if (!n) {
            n = document.createElement('span'); n.className = 'gsw-badge-n';
            const num = document.createElement('span'), word = document.createElement('span');
            word.className = 'gsw-sr'; word.textContent = 'neue Mitteilungen';
            n.append(num, ' ', word); b.append(n);
        }
        n.firstChild.textContent = j.count + (j.more ? '+' : '');
    }
    /** Speichern in Mitteilungs-Formularen: Meldung direkt darunter */
    async function save(form, data) {
        const note = form.querySelector('[role="status"]'), button = form.querySelector('button[type="submit"]');
        button.disabled = true; note.textContent = '';
        const j = await call(Object.assign({ konto: konto() }, data)).catch(() => ({ ok: false }));
        button.disabled = false;
        note.textContent = j.ok ? 'Gespeichert.' : (j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.');
        return j.ok;
    }
    function go(params) {
        if (last) history.replaceState({ p: last }, '');
        last = params;
        history.pushState({ p: params }, '');
        document.querySelectorAll('.gsw-left [data-go]').forEach(b => {
            const on = b.dataset.go === params.act;
            b.classList.toggle('active', on);
            if (on) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current');
        });
        return load(params, false);
    }
    window.addEventListener('popstate', e => { if (e.state && e.state.p) { last = e.state.p; load(last, false); } });

    function closeLb() { if (!lb.hidden) { lb.hidden = true; if (lb.back) lb.back.focus(); } }
    function playVideo(v) {
        const src = v.dataset.hls;
        if (!src) return v.play();
        delete v.dataset.hls;
        const H = window.Hls;
        if (H && H.isSupported()) { const h = new H({ enableWorker: false }); h.loadSource(src); h.attachMedia(v); h.on(H.Events.MANIFEST_PARSED, () => v.play().catch(() => {})); }
        else { v.src = src; v.play().catch(() => {}); }
    }
    /** Klick auf den Beitrag selbst (nicht auf Verweise, Video, Aufklapper; nicht beim Markieren von Text) */
    function openPost(e) {
        const post = e.target.closest('.gsw-post[data-open]');
        if (!post || e.target.closest('a, button, video, summary, input, select, label, .gsw-menu') || String(window.getSelection())) return;
        go({ act: 'thread', did: post.dataset.did, rkey: post.dataset.rkey });
    }
    document.addEventListener('keydown', e => {
        if (e.key === 'Enter' && e.target.matches && e.target.matches('.gsw-post[data-open]')) { e.preventDefault(); go({ act: 'thread', did: e.target.dataset.did, rkey: e.target.dataset.rkey }); }
    });
    document.addEventListener('click', async e => {
        const t = e.target.closest('button');
        if (!t) {
            if (e.target === lb) closeLb();
            else openPost(e);
            return;
        }
        if (t.dataset.side) {
            const shell = t.closest('.hs-side');
            const open = shell.classList.toggle('side-open');
            t.setAttribute('aria-expanded', open ? 'true' : 'false');
        } else if (t.dataset.go) {
            const p = { act: t.dataset.go };
            Object.keys(t.dataset).forEach(k => { if (k !== 'go') p[k] = t.dataset[k]; });
            const side = t.closest('.gsw-left');
            if (side) side.classList.remove('side-open');
            go(p);
        } else if (t.classList.contains('gsw-img') && t.dataset.full) {
            const img = t.querySelector('img');
            $('gswLbImg').src = t.dataset.full; $('gswLbImg').alt = img ? img.alt : ''; $('gswLbAlt').textContent = img ? img.alt : '';
            lb.hidden = false; lb.back = t; lb.querySelector('.gsw-lbx').focus();
        } else if (t.classList.contains('gsw-lbx')) closeLb();
        else if (t.classList.contains('gsw-play')) { const v = t.parentElement.querySelector('video'); t.hidden = true; playVideo(v); }
        else if (t.classList.contains('gsw-tr')) {
            const box = t.closest('.gsw-post').querySelector('.gsw-trans');
            t.disabled = true; box.hidden = false; box.textContent = 'Lädt …';
            const j = await call({ act: 'uebersetzen', did: t.dataset.did, rkey: t.dataset.rkey, lang: (window.GnI18n && window.GnI18n.lang) || 'de' }).catch(() => ({ ok: false }));
            if (j.ok) box.innerHTML = j.items; else { box.textContent = j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.'; t.disabled = false; }
        } else if (t.classList.contains('gsw-unsub')) {
            t.disabled = true;
            const j = await call({ act: 'bell', actor: t.dataset.actor, post: '', reply: '', konto: konto() }).catch(() => ({ ok: false }));
            if (j.ok) t.closest('.gsw-row').remove(); else { t.disabled = false; say(j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.'); }
        } else if (t === more && next) load(next, true);
    });
    document.addEventListener('keydown', e => {
        if (lb.hidden) return;
        if (e.key === 'Escape') closeLb();
        if (e.key === 'Tab') { e.preventDefault(); lb.querySelector('.gsw-lbx').focus(); }
    });
    document.addEventListener('submit', e => {
        const f = e.target;
        if (f.dataset.confirm && !window.confirm(f.dataset.confirm)) { e.preventDefault(); return; }
        if (f.hasAttribute('data-bell')) {
            e.preventDefault();
            const post = f.elements.post.checked || f.elements.reply.checked;
            save(f, { act: 'bell', actor: f.dataset.actor, post: post ? '1' : '', reply: f.elements.reply.checked ? '1' : '' }).then(ok => { if (ok) f.elements.post.checked = post; });
            return;
        }
        if (f.hasAttribute('data-pushpref')) {
            e.preventDefault();
            save(f, { act: 'push_prefs', push: f.elements.push.checked ? '1' : '', arts: [...f.querySelectorAll('input[name="art"]:checked')].map(c => c.value).join(',') });
            return;
        }
        if (f.hasAttribute('data-nprefs')) {
            // nur, was geändert wurde
            e.preventDefault();
            const changes = {}, fields = [...f.querySelectorAll('[data-k]')];
            const value = x => (x.type === 'checkbox' ? (x.checked ? '1' : '0') : x.value);
            fields.filter(x => value(x) !== x.dataset.orig).forEach(x => { (changes[x.dataset.k] = changes[x.dataset.k] || {})[x.dataset.f] = x.type === 'checkbox' ? x.checked : x.value; });
            save(f, { act: 'notify_prefs', changes: JSON.stringify(changes) }).then(ok => { if (ok) fields.forEach(x => { x.dataset.orig = value(x); }); });
            return;
        }
        // Liste bzw. Starterpaket per Adresse öffnen
        if (f.hasAttribute('data-open-form')) {
            e.preventDefault();
            const note = f.querySelector('[role="status"]');
            note.textContent = '';
            call({ act: 'open', kind: f.elements.kind.value, adresse: f.elements.adresse.value }).catch(() => ({ ok: false }))
                .then(j => { if (j.ok) go(j.go); else note.textContent = j.error || 'Gerade nicht erreichbar – bitte noch einmal versuchen.'; });
            return;
        }
        if (!f.hasAttribute('data-search')) return;
        e.preventDefault();
        const p = { act: 'search' };
        new FormData(f).forEach((v, k) => { p[k] = v; });
        go(p);
    });
    // Nachladen, sobald der Knopf in Sicht kommt
    if (more && 'IntersectionObserver' in window) new IntersectionObserver(all => { if (all[0].isIntersecting && next && !loading) load(next, true); }, { rootMargin: '400px' }).observe(more);
    // für das Schreib-Skript (nur mit Schreibrecht geladen)
    window.gswPage = { say, go, reload: () => (last ? load(last, false) : Promise.resolve()), current: () => last && last.act };
    // Adresse ghostsky.php#mitteilungen (z. B. aus GhostPush) öffnet die Mitteilungen
    const fromHash = () => (location.hash === '#mitteilungen' ? { act: 'notifications' } : null);
    window.addEventListener('hashchange', () => { const p = fromHash(); if (p && list) go(p); });
    // Klick auf eine GhostPush-Meldung, während die Seite schon offen ist (sw.js)
    if (navigator.serviceWorker) {
        navigator.serviceWorker.addEventListener('message', e => { if (e.data && e.data.hash === '#mitteilungen' && list) go({ act: 'notifications' }); });
        if (navigator.serviceWorker.startMessages) navigator.serviceWorker.startMessages();
    }
    if (list) {
        last = fromHash() || { act: 'home', src: 'following' };
        history.replaceState({ p: last }, '');
        if (last.act === 'notifications') { const b = document.querySelector('.gsw-left [data-go="notifications"]'); if (b) { b.classList.add('active'); b.setAttribute('aria-current', 'page'); } }
        load(last, false);
        if (last.act !== 'notifications') badge();
        setInterval(() => { if (!document.hidden) badge(); }, 180000);
    }
})();
