// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Pixiv – GRAUZONE, nur für die Besitzerin (Entscheidung der Besitzerin 2026-12-05, „Weg A“).
 * Es gibt keine dokumentierte öffentliche API; die Nutzungsbedingungen (policies.pixiv.net, Art. 14, Fassung 2026-06-22) verbieten
 * massenhafte automatische Zugriffe und das Sammeln von Werken per Programm. Darum:
 *   - nur mit dem Pixiv-Login der Besitzerin (Cookie PHPSESSID, empfohlen: ein Zweitkonto mit R-18 in den Einstellungen),
 *     gespeichert nur in /etc/ghostnode/socialapi-pixiv.env (0600 root) – nie in Antworten, Fehlern oder Protokollen;
 *   - nur der Besitzerin-Schlüssel (Recht „grauzone“); „alle“ gibt es für Pixiv nicht (config.js, Root-Tabelle SA_SOURCES);
 *   - schonend: höchstens 1 Abruf je 1,5 s (Vorgabe 2 s) für alle Aufrufer zusammen, Zwischenspeicher 15–60 min, keine Vorab-Abrufe;
 *   - Cookie geht nur an www.pixiv.net, nie weiter (keine Weiterleitungen; upstream.js entfernt Cookie bei Rechnerwechsel ohnehin).
 * Eigene Umsetzung. Genutzt werden die JSON-Wege, die die Webseite pixiv.net selbst lädt; ihr Aufbau wurde aus den Antworten gelesen
 * (am 2026-12-05 einmal ohne Anmeldung: /ajax/search/artworks/<wort>?mode=safe – body.illustManga.data[] mit id, title, xRestrict,
 * sl, url (Vorschau 250×250 auf i.pximg.net), tags[], userId, userName, width, height, pageCount, illustType, aiType, createDate).
 * Die übrigen Wege (Einzelwerk, Seiten, Werke einer Person, Rangliste, Vorschläge) sind nach derselben Art gebaut, aber ohne Anmeldung
 * nicht live geprüft – Tests nur mit nachgebildeten Antworten.
 *   GET /ajax/search/artworks/<wort>?word=&order=date_d|popular_d|date&mode=all|safe|r18&p=&s_mode=s_tag&type=all
 *   GET /ajax/illust/<id>   GET /ajax/illust/<id>/pages   GET /ajax/user/<id>?full=1
 *   GET /ajax/user/<id>/profile/all   GET /ajax/user/<id>/profile/illusts?ids[]=…&work_category=illustManga&is_first_page=0
 *   GET /ranking.php?mode=daily|weekly|monthly|…_r18&content=illust&p=&format=json   GET /rpc/cps.php?keyword=
 * Bilder (i.pximg.net) verlangen den Referer https://www.pixiv.net/ – sie laufen über den signierten Bild-Proxy der Webseite
 * (inc/modules/nsfw.php, nsfw_fetch_image), nie mit dem Cookie. Ugoira (bewegte ZIP-Bilder) wird nicht abgespielt: erstes Bild + Link.
 * x_restrict: 0 = jugendfrei, 1 = R-18, 2 = R-18G → nsfw = x_restrict > 0 (zusätzlich sl ≥ 6). Rangliste „r18g“ wird nicht angeboten.
 * Schalter: „ghostnode socialapi pixiv an|aus|besitzerin|status“ (SOCIALAPI_PIXIV), Login: „ghostnode socialapi pixiv zugang [--stdin]|zugang loeschen“.
 */
const M = require('../model');

const BASE = 'https://www.pixiv.net';
const IMG_HOST = 'i.pximg.net';
const ID = /^[0-9]{1,12}$/;
const SORTS = ['date_d', 'popular_d', 'date'];
const MODES = ['all', 'safe', 'r18'];
const RANKING = ['daily', 'weekly', 'monthly', 'rookie', 'original', 'male', 'female', 'daily_r18', 'weekly_r18', 'male_r18', 'female_r18'];
const KIND = { 0: 'illust', 1: 'manga', 2: 'ugoira' };

/** nur https://i.pximg.net/… (sonst '') – alles andere (s.pximg.net, fremde Rechner) fällt weg */
function pximg(u) {
    const h = M.httpsUrl(typeof u === 'string' ? u : '');
    if (!h) return '';
    try { return new URL(h).hostname === IMG_HOST ? h : ''; } catch (e) { return ''; }
}
/** Vorschau (…/c/250x250_80_a2/img-master/…_square1200.jpg) → mittlere Fassung (…/img-master/…_master1200.jpg); '' wenn unbekannt */
function masterOf(u) {
    const m = /^https:\/\/i\.pximg\.net\/c\/[0-9a-z_]{1,40}\/(?:img-master|custom-thumb)\/img\/((?:[0-9]{2,4}\/){6}[0-9]{1,12}_p[0-9]{1,4})_(?:square|custom|master)1200\.jpg$/.exec(String(u || ''));
    return m ? 'https://i.pximg.net/img-master/img/' + m[1] + '_master1200.jpg' : '';
}

module.exports = function create({ cfg, http, kv, now, sleep = ms => new Promise(r => setTimeout(r, ms)) }) {
    const c = cfg.pixiv;
    const gap = Math.max(1500, c.intervalMs || 2000), maxWait = 30000;
    let nextAt = 0, pausedUntil = 0, lastError = '';
    const on = () => c.mode !== 'aus' && !!c.session;

    /** Warteschlange: Abstand ≥ gap zwischen zwei Abrufen, auch bei vielen gleichzeitigen Aufrufern */
    async function slot() {
        const t = now();
        if (pausedUntil > t) throw M.err(503, 'provider_paused', 'Pixiv pausiert gerade – später erneut.', { retry_after: Math.ceil((pausedUntil - t) / 1000) });
        const at = Math.max(t, nextAt);
        if (at - t > maxWait) throw M.err(429, 'upstream_budget', 'Zu viele Pixiv-Abrufe in der Warteschlange – später erneut.', { retry_after: Math.ceil((at - t) / 1000) });
        nextAt = at + gap;
        if (at > t) await sleep(at - t);
    }
    /** ein Abruf bei www.pixiv.net mit dem Login; Fehler nie mit Cookie, Adresse oder Pixiv-Meldung */
    async function get(path, { raw = false, r18 = false } = {}) {
        await slot();
        let r;
        try {
            r = await http('pixiv', BASE + path, { as: 'text', okStatus: [400, 401, 403, 404], redirects: 0, timeout: 20000, maxBytes: 4 * 1024 * 1024, headers: {
                'User-Agent': c.userAgent, Referer: BASE + '/', Cookie: 'PHPSESSID=' + c.session, 'Accept-Language': 'en', Accept: 'application/json' } });
        } catch (e) {
            if (e && e.status === 429) pausedUntil = Math.max(pausedUntil, now() + (e.retry_after || 60) * 1000);
            if (e && e.code === 'upstream_error' && /Weiterleitung/.test(e.message)) { lastError = 'redirect'; throw M.err(502, 'provider_refused', 'Pixiv leitet um (Login abgelaufen?) – „ghostnode socialapi pixiv zugang“.', { reason: 'login' }); }
            throw e;
        }
        // Fehlerseiten kommen als HTML – darum erst den Status auswerten, dann JSON lesen
        if ((r.status === 401 || r.status === 403) && r18) { lastError = 'r18'; throw M.err(502, 'provider_refused', 'Pixiv zeigt die R-18-Rangliste nicht (Login abgelaufen oder R-18 im Pixiv-Konto aus).', { reason: 'r_adult_or_login' }); }   // nur diese Liste, keine Pause für alles
        if (r.status === 401 || r.status === 403) { lastError = 'login'; pausedUntil = Math.max(pausedUntil, now() + 5 * 60000); throw M.err(502, 'provider_refused', 'Pixiv lehnt den Login ab – „ghostnode socialapi pixiv zugang“ erneut ausführen.', { reason: 'login' }); }
        if (r.status === 404) throw M.err(404, 'not_found', 'Bei Pixiv nicht gefunden.');
        if (r.status === 400) throw M.err(400, 'bad_request', 'Pixiv lehnt die Anfrage ab.');
        let j; try { j = r.data === '' ? null : JSON.parse(r.data); } catch (e) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Pixiv: unerwartete Antwort.', { reason: 'bad_shape' }); }
        if (raw) { lastError = ''; return j; }
        if (!j || typeof j !== 'object' || j.error === true) {
            lastError = 'error';
            throw M.err(404, 'not_found', 'Bei Pixiv nicht gefunden oder nicht sichtbar (R-18 im Pixiv-Konto an?).');
        }
        lastError = '';
        return j.body;
    }

    const nsfwOf = (xr, sl) => Number(xr) > 0 || Number(sl) >= 6;
    /** Eintrag einer Liste (Suche, Werke einer Person) → SocialPost; null = verwerfen */
    function itemOf(d) {
        if (!d || typeof d !== 'object' || d.isMasked === true) return null;
        const id = String(d.id || d.illustId || '');
        if (!ID.test(id)) return null;
        const thumb = pximg(d.url), reg = masterOf(thumb) || thumb;
        if (!thumb) return null;
        const xr = Number(d.xRestrict) || 0, kind = KIND[Number(d.illustType)] || 'illust', uid = ID.test(String(d.userId || '')) ? String(d.userId) : '';
        const m = M.media('image', reg, { preview: thumb, width: d.width, height: d.height, alt: d.alt });
        if (!m) return null;
        return M.post({ provider: 'pixiv', id, url: BASE + '/artworks/' + id, title: d.title, description: M.htmlToText(d.description || '', 1000),
            author: { id: uid, handle: uid, name: d.userName, url: uid ? BASE + '/users/' + uid : '', avatar: pximg(d.profileImageUrl) },
            media: [m], nsfw: nsfwOf(xr, d.sl), created_at: d.createDate, source: uid, tags: (Array.isArray(d.tags) ? d.tags : []).map(String),
            platform: { kind, x_restrict: xr, sl: Number(d.sl) || 0, pages: Number(d.pageCount) || 1, ai: Number(d.aiType) === 2 } });
    }
    const pageOf = (cursor, max) => { const n = /^[0-9]{1,4}$/.test(cursor || '') ? parseInt(cursor, 10) : 1; return Math.max(1, Math.min(max, n)); };

    async function search(q, { limit, sort, cursor, type, adult }) {
        const page = pageOf(cursor, 1000);
        const word = String(q).replace(/\s+/g, ' ').trim();
        let mode = MODES.includes(type) ? type : 'all';
        if (!adult) mode = 'safe';   // ohne 18+-Freigabe des Aufrufers fragt der Dienst gar nicht erst nach R-18
        const path = o => '/ajax/search/artworks/' + encodeURIComponent(word) + '?word=' + encodeURIComponent(word) + '&order=' + o + '&mode=' + mode + '&p=' + page + '&s_mode=s_tag&type=all&lang=en';
        let b = await get(path(sort)), note = '';
        let im = b && b.illustManga;
        if (sort === 'popular_d' && (!im || !Array.isArray(im.data) || !im.data.length)) {   // beliebt braucht Pixiv Premium – sonst neueste zuerst
            b = await get(path('date_d')); im = b && b.illustManga; note = 'Pixiv: „beliebt“ braucht Premium – neueste zuerst.';
        }
        if (!im || !Array.isArray(im.data)) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Pixiv: unerwartete Antwort.'); }
        const items = im.data.map(itemOf).filter(Boolean).slice(0, limit);
        const last = Number(im.lastPage) || 0;
        return Object.assign({ items, cursor: last > page && im.data.length ? String(page + 1) : '' }, note ? { note } : {});
    }

    async function ranking(mode, { limit, cursor }) {
        const page = pageOf(cursor, 10);
        const j = await get('/ranking.php?mode=' + mode + '&content=illust&p=' + page + '&format=json', { raw: true, r18: /_r18$/.test(mode) });
        if (!j || !Array.isArray(j.contents)) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Pixiv: unerwartete Antwort (Rangliste' + (/_r18$/.test(mode) ? ' – R-18 im Pixiv-Konto an?' : '') + ').'); }
        const r18 = /_r18$/.test(mode);
        const items = j.contents.map(x => x && itemOf({ id: x.illust_id, title: x.title, url: x.url, tags: x.tags, userId: x.user_id, userName: x.user_name,
            width: x.width, height: x.height, pageCount: x.illust_page_count, illustType: x.illust_type, xRestrict: r18 ? 1 : 0, sl: r18 ? 6 : 2,
            createDate: x.date && /^[0-9]{4}年/.test(String(x.date)) ? '' : x.date })).filter(Boolean).slice(0, limit);
        return { items, cursor: j.next && Number(j.next) > page ? String(Number(j.next)) : '' };
    }

    async function userWorks(uid, { limit, cursor }) {
        let ids = await kv.get('pixiv-works|' + uid);
        if (!Array.isArray(ids)) {
            const b = await get('/ajax/user/' + uid + '/profile/all');
            ids = [].concat(Object.keys((b && b.illusts) || {}), Object.keys((b && b.manga) || {})).filter(x => ID.test(x)).map(Number).sort((a, z) => z - a).map(String).slice(0, 5000);
            await kv.set('pixiv-works|' + uid, ids, 1800);
        }
        const off = /^[0-9]{1,5}$/.test(cursor || '') ? Math.min(parseInt(cursor, 10), 100000) : 0;
        const n = Math.max(1, Math.min(48, limit)), part = ids.slice(off, off + n);
        if (!part.length) return { items: [], cursor: '' };
        const b = await get('/ajax/user/' + uid + '/profile/illusts?' + part.map(i => 'ids%5B%5D=' + i).join('&') + '&work_category=illustManga&is_first_page=0&lang=en');
        const works = (b && b.works) || {};
        const items = part.map(i => itemOf(works[i])).filter(Boolean);
        return { items, cursor: off + n < ids.length ? String(off + n) : '' };
    }

    return {
        id: 'pixiv', label: 'Pixiv', verdict: 'grauzone',
        status() {
            const e = on();
            return { enabled: e, mode: e ? 'login' : '', grey: true, access: e ? 'besitzerin' : 'aus',
                caps: { feed: e, post: e, user: e, search: e, autocomplete: e },
                hint: c.mode === 'aus' ? 'aus (ghostnode socialapi pixiv besitzerin)'
                    : !c.session ? 'kein Pixiv-Login (ghostnode socialapi pixiv zugang)'
                    : 'Grauzone – nur Besitzerin, Pixiv-Login (Zweitkonto empfohlen), höchstens 1 Abruf je ' + (gap / 1000) + ' s' + (lastError ? ' – letzter Fehler: ' + lastError : '') };
        },
        key(type, id) {
            id = String(id || '').trim();
            if (type === 'feed') {
                const r = /^ranking-([a-z0-9_]{3,20})$/.exec(id);
                if (r && RANKING.includes(r[1])) return id;
            }
            id = id.replace(/^https:\/\/(?:www\.)?pixiv\.net\/(?:en\/)?(?:artworks|users)\//, '').replace(/^@/, '').replace(/[/?#].*$/, '');
            if (!ID.test(id)) throw M.err(400, 'bad_request', type === 'feed' ? 'Ungültige Pixiv-Quelle (Nutzer-Nummer oder ranking-<art>).' : 'Ungültige Pixiv-Nummer.');
            return id;
        },
        sorts: SORTS, maxLimit: 60, searchTypes: MODES,
        search,
        async feed(src, opt) {   // Werke einer Person (Nummer) oder Rangliste (ranking-daily …)
            if (src.startsWith('ranking-')) return ranking(src.slice(8), opt);
            return userWorks(src, opt);
        },
        async post(id) {
            const d = await get('/ajax/illust/' + id);
            if (!d || String(d.id || d.illustId) !== id) throw M.err(404, 'not_found', 'Bei Pixiv nicht gefunden.');
            const u = d.urls || {}, xr = Number(d.xRestrict) || 0, n = Number(d.pageCount) || 1, kind = KIND[Number(d.illustType)] || 'illust';
            let media = [M.media('image', pximg(u.regular) || pximg(u.small), { preview: pximg(u.small) || pximg(u.thumb), width: d.width, height: d.height, alt: d.alt })].filter(Boolean);
            if (n > 1 && kind !== 'ugoira') {
                const pages = await get('/ajax/illust/' + id + '/pages');
                if (Array.isArray(pages)) {
                    const more = pages.slice(0, 20).map(p => p && p.urls ? M.media('image', pximg(p.urls.regular) || pximg(p.urls.small), { preview: pximg(p.urls.small) || pximg(p.urls.thumb_mini), width: p.width, height: p.height }) : null).filter(Boolean);
                    if (more.length) media = more;
                }
            }
            if (!media.length) throw M.err(404, 'not_found', 'Pixiv hat kein Bild geliefert.');
            const tags = (d.tags && Array.isArray(d.tags.tags) ? d.tags.tags : []).map(t => (t && typeof t.tag === 'string' ? t.tag : '')).filter(Boolean);
            const uid = ID.test(String(d.userId || '')) ? String(d.userId) : '';
            return { item: M.post({ provider: 'pixiv', id, url: BASE + '/artworks/' + id, title: d.title || d.illustTitle, description: M.htmlToText(d.description || d.illustComment || '', 2000),
                author: { id: uid, handle: uid, name: d.userName, url: uid ? BASE + '/users/' + uid : '' }, media, likes: d.likeCount, comments: d.commentCount, views: d.viewCount,
                nsfw: nsfwOf(xr, d.sl), created_at: d.createDate || d.uploadDate, source: uid, tags,
                platform: { kind, x_restrict: xr, sl: Number(d.sl) || 0, pages: n, ai: Number(d.aiType) === 2, bookmarks: Number(d.bookmarkCount) || 0 } }) };
        },
        async user(uid) {
            const d = await get('/ajax/user/' + uid + '?full=1');
            if (!d || String(d.userId) !== uid) throw M.err(404, 'not_found', 'Pixiv-Konto nicht gefunden.');
            return { item: M.user({ provider: 'pixiv', id: uid, handle: uid, name: d.name, url: BASE + '/users/' + uid, description: M.htmlToText(d.comment || '', 2000),
                avatar: pximg(d.imageBig) || pximg(d.image), nsfw: false, platform: { premium: d.premium === true } }) };
        },
        async autocomplete(q) {
            const j = await get('/rpc/cps.php?keyword=' + encodeURIComponent(q) + '&lang=en', { raw: true });
            const list = j && Array.isArray(j.candidates) ? j.candidates : [];
            return { items: list.filter(x => x && typeof x.tag_name === 'string').slice(0, 15)
                .map(x => M.suggestion({ provider: 'pixiv', kind: 'source', value: x.tag_name, label: x.tag_translation ? x.tag_name + ' (' + M.text(x.tag_translation, 60) + ')' : x.tag_name, nsfw: false })) };
        },
    };
};
module.exports.masterOf = masterOf;
module.exports.pximg = pximg;
