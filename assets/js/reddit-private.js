/* SPDX-License-Identifier: AGPL-3.0-only
 * „Reddit (privat)“ in Nexus Pulse – wird nur für die Besitzerin ins HTML geschrieben (nexus.php, rp_visible()).
 * Alle Daten kommen serverseitig über die GhostSocial API; hier gibt es keinen Schlüssel und keine Adresse eines Dienstes. Texte werden maskiert. */
(function () {
    'use strict';
    const K = window.NexusWebKit, box = document.getElementById('rpPane');
    if (!K || !box) return;
    const { api, esc } = K;
    const st = { sub: '', sort: 'hot', t: 'week', nsfw: false };
    const SORTS = { new: '🆕 Neu', hot: '🔥 Beliebt', top: '🏆 Top' };
    const TIMES = { day: 'Tag', week: 'Woche', month: 'Monat', year: 'Jahr', all: 'Gesamt' };
    let tmr = 0, shell = false;

    const num = n => n == null ? '' : n >= 1000 ? (n / 1000).toFixed(n >= 10000 ? 0 : 1) + ' k' : String(n);
    const ago = ts => ts ? K.ago(ts) : '';
    function view(p) {
        const m = (p.media || []).filter(x => x.type !== 'link');
        const img = m.map(x => x.type === 'video' ? null : (x.type === 'image' || x.type === 'gif' ? x.url : x.preview) || x.preview).filter(Boolean).slice(0, 4);
        const vid = m.find(x => x.type === 'video' && x.url);
        let media = '';
        if (vid) media = '<video class="rp-media" src="' + esc(vid.url) + '"' + (vid.preview ? ' poster="' + esc(vid.preview) + '"' : '') + ' controls preload="none" playsinline referrerpolicy="no-referrer"></video>';
        else if (img.length) media = '<div class="rp-gal rp-g' + Math.min(img.length, 4) + '">' + img.map(u => '<img src="' + esc(u) + '" alt="" loading="lazy" referrerpolicy="no-referrer">').join('') + '</div>';
        return '<article class="nw-card rp-post sz-s">' + media + '<div class="rp-in">'
            + (p.nsfw ? '<span class="chip on" style="align-self:flex-start">🔞</span>' : '')
            + '<a class="rp-t" href="' + esc(p.url) + '" target="_blank" rel="noopener noreferrer">' + esc(p.title) + '</a>'
            + (p.text ? '<span class="nw-muted">' + esc(p.text.slice(0, 240)) + '</span>' : '')
            + '<span class="nw-muted">u/' + esc(p.author) + ' · ▲ ' + num(p.score) + ' · 💬 ' + num(p.comments) + (p.ts ? ' · ' + esc(ago(p.ts)) : '') + '</span>'
            + '<a class="btn btn-sm" href="' + esc(p.url) + '" target="_blank" rel="noopener noreferrer">↗ Auf Reddit öffnen</a></div></article>';
    }
    function controls() {
        return '<div class="nw-card sz-xl rp-ctl"><div class="nw-row">'
            + '<div class="rp-sw"><label class="nw-muted" for="rpSub">Subreddit</label><input id="rpSub" class="rp-input" type="text" autocomplete="off" maxlength="40" placeholder="z. B. VRChat" value="' + esc(st.sub) + '" role="combobox" aria-expanded="false" aria-controls="rpSug" aria-autocomplete="list"><div id="rpSug" class="rp-sug" role="listbox" hidden></div></div>'
            + '<span class="sp"></span><button type="button" class="chip" data-rp="random">🎲 Zufälliger Beitrag</button></div>'
            + '<div class="nw-row" style="margin-top:10px">' + Object.entries(SORTS).map(([k, l]) => '<button type="button" class="chip' + (st.sort === k ? ' on' : '') + '" data-sort="' + k + '">' + l + '</button>').join('')
            + (st.sort === 'top' ? '<span class="nw-muted">Zeitraum:</span>' + Object.entries(TIMES).map(([k, l]) => '<button type="button" class="chip' + (st.t === k ? ' on' : '') + '" data-t="' + k + '">' + l + '</button>').join('') : '')
            + '<span class="sp"></span><span class="nw-muted" id="rpNsfw">' + (st.nsfw ? '🔞 18+ eingeblendet (Verified 18+)' : '18+ ausgeblendet') + '</span></div></div>';
    }
    function draw() {
        box.innerHTML = '<div class="nx-masonry rp-grid" id="rpGrid">' + controls() + '<div class="nw-card sz-xl nw-muted" id="rpMsg">Subreddit eingeben oder aus den Vorschlägen wählen.</div></div>';
        bindInput(); shell = true;
    }
    function setRes(html) { const g = document.getElementById('rpGrid'); [...g.children].slice(1).forEach(n => n.remove()); g.insertAdjacentHTML('beforeend', html); }
    function fail(x) { setRes('<div class="nw-card sz-xl vx-error" role="alert">' + esc(x.message || 'Fehler') + '</div>'); }
    function load() {
        if (!st.sub) return;
        setRes('<div class="nw-card sz-xl vx-loading">Lade …</div>');
        api('rp_list', { sub: st.sub, sort: st.sort, t: st.t }).then(d => {
            st.nsfw = !!d.nsfw; $('#rpNsfw').textContent = st.nsfw ? '🔞 18+ eingeblendet (Verified 18+)' : '18+ ausgeblendet';
            setRes(d.items.length ? d.items.map(view).join('') : '<div class="nw-card sz-xl nw-muted">Keine Beiträge gefunden.</div>');
        }).catch(fail);
    }
    function random() {
        if (!st.sub) return fail({ message: 'Bitte zuerst einen Subreddit wählen.' });
        setRes('<div class="nw-card sz-xl vx-loading">Lade …</div>');
        api('rp_random', { sub: st.sub, sort: st.sort, t: st.t }).then(d => {
            setRes(d.item ? view(d.item).replace('sz-s', 'sz-l') + (d.cycle_reset ? '<div class="nw-card sz-s nw-muted">Die Liste war durch – es geht von vorn los.</div>' : '') : '<div class="nw-card sz-xl nw-muted">Kein passender Beitrag.</div>');
        }).catch(fail);
    }
    const $ = s => document.querySelector(s);
    function bindInput() {
        const inp = $('#rpSub'), sug = $('#rpSug');
        const hide = () => { sug.hidden = true; inp.setAttribute('aria-expanded', 'false'); };
        inp.addEventListener('input', () => {
            clearTimeout(tmr); const q = inp.value.trim();
            if (q.length < 2) return hide();
            tmr = setTimeout(() => api('rp_auto', { q }).then(d => {
                sug.innerHTML = d.items.map(s => '<button type="button" role="option" class="rp-opt" data-v="' + esc(s.value) + '">' + (s.nsfw ? '🔞 ' : '') + 'r/' + esc(s.value) + (s.followers ? ' <span class="nw-muted">' + num(s.followers) + '</span>' : '') + '</button>').join('');
                sug.hidden = !d.items.length; inp.setAttribute('aria-expanded', String(!sug.hidden));
            }).catch(hide), 250);
        });
        inp.addEventListener('keydown', e => { if (e.key === 'Enter') { st.sub = inp.value.trim().replace(/^\/?r\//i, ''); hide(); load(); } if (e.key === 'Escape') hide(); });
        sug.addEventListener('click', e => { const b = e.target.closest('[data-v]'); if (!b) return; st.sub = b.dataset.v; inp.value = st.sub; hide(); load(); });
    }
    box.addEventListener('click', e => {
        const b = e.target.closest('button'); if (!b || b.dataset.v) return;
        if (b.dataset.sort) { st.sort = b.dataset.sort; const s = st.sub; draw(); st.sub = s; $('#rpSub').value = s; load(); }
        else if (b.dataset.t) { st.t = b.dataset.t; const s = st.sub; draw(); st.sub = s; $('#rpSub').value = s; load(); }
        else if (b.dataset.rp === 'random') { const i = $('#rpSub'); if (i && i.value.trim()) st.sub = i.value.trim().replace(/^\/?r\//i, ''); random(); }
    });
    window.NexusReddit = { open(name) { if (name === 'reddit' && !shell) draw(); } };
    const pane = document.querySelector('[data-pane=reddit]'); if (pane && !pane.hidden) window.NexusReddit.open('reddit');
})();
