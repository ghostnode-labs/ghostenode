// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Reddit. Zwei Wege:
 *  - „api“: offizielle Data API (OAuth2, App-Token über client_credentials) – offiziell, für alle. Endpunkte nach Reddits
 *    API-Dokumentation (reddit.com/dev/api). Gleiche Endpunkte wie np_feed() der Webseite, neu geschrieben.
 *  - „openrss“: Open RSS (openrss.org) – deren Bedingungen verbieten das Weitergeben der Feeds in Apps/Chats/Webseiten
 *    → Grauzone, Vorgabe nur Besitzerin (SOCIALAPI_REDDIT_OPENRSS=aus|besitzerin). Nur „feed“, nur „neu“, kein 18+-Kennzeichen:
 *    alles gilt als 18+, außer das Subreddit steht in SOCIALAPI_REDDIT_SFW.
 * Die Idee der Wege „Beiträge eines Subreddits“ und „Subreddit-Vorschläge“ ist auch im Bot Lawliet zu sehen
 * (github.com/Aninoss/lawliet-bot, GPL-3.0, modules/reddit/*) – dessen Server-Seite ist nicht öffentlich; hier ist nichts übernommen.
 */
const M = require('../model');
const { parseFeed } = require('../feedxml');

const SUB = /^[A-Za-z0-9_]{2,21}$/, USER = /^[A-Za-z0-9_-]{3,20}$/, PID = /^[a-z0-9]{1,12}$/;
const SORTS = ['new', 'hot', 'top', 'rising'];

/*
 * Medien eines Beitrags (eigene Umsetzung nach Reddits JSON-Feldern: media.reddit_video, preview.images[].variants, gallery_data/media_metadata):
 *  - Video (v.redd.it): mp4 ohne Ton (fallback_url) + HLS-Liste mit Ton (hls_url), Länge, „hat Ton“
 *  - GIF: lieber die mp4-Fassung (preview.reddit_video_preview bzw. preview.images[0].variants.mp4), sonst das GIF selbst
 *  - imgur .gifv → .mp4 (gleiche Datei, nur andere Endung – so liefert imgur sie selbst aus)
 *  - Galerie: alle Bilder in Reihenfolge, animierte als mp4 (media_metadata[].s.mp4), Vorschaubild je Bild
 *  - sonst Link (z. B. redgifs.com/watch/<id> – die Webseite löst ihn über den Anbieter „redgifs“ auf) mit Vorschaubild
 * Reddit liefert Adressen ohne raw_json=1 HTML-kodiert („&amp;“) – darum immer erst entschlüsseln.
 */
const U = v => (typeof v === 'string' ? M.decodeEntities(v) : '');
function previewOf(d) {
    const img = d.preview && Array.isArray(d.preview.images) && d.preview.images[0];
    if (!img) return null;
    const res = Array.isArray(img.resolutions) ? img.resolutions : [];
    const mid = res.filter(r => r && r.width >= 320).sort((a, b) => a.width - b.width)[0] || img.source;   // kleine Vorschau für das Raster
    return { src: img.source || null, small: mid || null, mp4: img.variants && img.variants.mp4 && img.variants.mp4.source ? img.variants.mp4.source : null };
}
function galleryPreview(mm) {
    const p = Array.isArray(mm.p) ? mm.p.filter(x => x && x.u) : [];
    const pick = p.filter(x => x.x >= 320).sort((a, b) => a.x - b.x)[0] || p[p.length - 1];
    return pick ? U(pick.u) : '';
}
function mediaOf(d) {
    const out = [];
    const pv = previewOf(d), prevUrl = pv && pv.small ? U(pv.small.url) : '';
    const url = U(d.url_overridden_by_dest || d.url);
    if (d.is_gallery && d.media_metadata && d.gallery_data && Array.isArray(d.gallery_data.items)) {
        for (const g of d.gallery_data.items) {
            const mm = d.media_metadata[g && g.media_id];
            if (!mm || !mm.s || mm.status === 'failed' || (g && g.is_deleted)) continue;
            const anim = mm.e === 'AnimatedImage';
            out.push(anim && mm.s.mp4 ? M.media('gif', U(mm.s.mp4), { preview: galleryPreview(mm) || U(mm.s.gif), width: mm.s.x, height: mm.s.y, alt: g.caption })
                : M.media(anim ? 'gif' : 'image', U(mm.s.u || mm.s.gif), { preview: galleryPreview(mm), width: mm.s.x, height: mm.s.y, alt: g.caption }));
        }
    } else if (d.is_video && d.media && d.media.reddit_video) {
        const v = d.media.reddit_video;
        out.push(M.media(v.is_gif ? 'gif' : 'video', U(v.fallback_url), { preview: prevUrl, width: v.width, height: v.height, hls: v.is_gif ? '' : U(v.hls_url), duration: v.duration,
            audio: v.is_gif ? false : (typeof v.has_audio === 'boolean' ? v.has_audio : undefined) }));
    } else if (/^https:\/\/i\.imgur\.com\/[A-Za-z0-9]{5,10}\.gifv(\?|$)/.test(url)) {
        out.push(M.media('gif', url.replace(/\.gifv(\?.*)?$/, '.mp4'), { preview: prevUrl || url.replace(/\.gifv(\?.*)?$/, 'h.jpg'), width: pv && pv.src && pv.src.width, height: pv && pv.src && pv.src.height }));
    } else if (d.post_hint === 'image' || /\.(jpe?g|png|gif|webp)(\?|$)/i.test(url)) {
        const rv = d.preview && d.preview.reddit_video_preview && d.preview.reddit_video_preview.fallback_url;   // „Bild“, das Reddit als Kurzvideo ausliefert (GIF)
        const mp4 = rv ? U(rv) : (pv && pv.mp4 ? U(pv.mp4.url) : '');
        const isGif = /\.gif(\?|$)/i.test(url);
        out.push(mp4 && (rv || isGif) ? M.media('gif', mp4, { preview: prevUrl, width: pv && pv.src && pv.src.width, height: pv && pv.src && pv.src.height, audio: false })
            : M.media(isGif ? 'gif' : 'image', url, { preview: prevUrl, width: pv && pv.src && pv.src.width, height: pv && pv.src && pv.src.height }));
    } else if (url && !d.is_self && !/^https:\/\/(www\.|old\.)?reddit\.com\//.test(url)) {
        const rv = d.preview && d.preview.reddit_video_preview && d.preview.reddit_video_preview.fallback_url;   // z. B. RedGIFs-Link: Reddit legt oft eine eigene Kurzfassung bei
        out.push(M.media('link', url, { preview: prevUrl, sd: rv ? U(rv) : '' }));
    }
    return out.filter(Boolean);
}
const gone = d => !!d.removed_by_category || d.author === '[deleted]' || d.selftext === '[removed]' || d.selftext === '[deleted]';
function postOf(d) {
    return M.post({
        provider: 'reddit', id: String(d.id || ''), url: 'https://www.reddit.com' + String(d.permalink || ''),
        author: { id: d.author_fullname, handle: d.author, name: d.author, url: d.author && d.author !== '[deleted]' ? 'https://www.reddit.com/user/' + d.author : '' },
        title: d.title, description: d.selftext, media: mediaOf(d), likes: d.score, comments: d.num_comments, shares: d.num_crossposts,
        nsfw: d.over_18 === true, created_at: d.created_utc, source: d.subreddit,
        platform: { flair: d.link_flair_text || '', spoiler: d.spoiler === true, stickied: d.stickied === true, upvote_ratio: d.upvote_ratio, nsfw_known: true },
    });
}

module.exports = function create({ cfg, http, kv, now }) {
    const c = cfg.reddit;
    const mode = () => (c.id && c.secret ? 'api' : (c.openrss !== 'aus' ? 'openrss' : ''));
    let tok = null;
    async function token() {
        if (tok && tok.exp > now() + 60000) return tok.v;
        const saved = await kv.get('reddit-token');
        if (saved && saved.exp > now() + 60000) { tok = saved; return tok.v; }
        const r = await http('reddit', 'https://www.reddit.com/api/v1/access_token', {
            method: 'POST', body: 'grant_type=client_credentials',
            headers: { Authorization: 'Basic ' + Buffer.from(c.id + ':' + c.secret).toString('base64'), 'Content-Type': 'application/x-www-form-urlencoded', 'User-Agent': c.userAgent },
        });
        if (!r.data || typeof r.data.access_token !== 'string') throw M.err(502, 'provider_refused', 'Reddit-Anmeldung fehlgeschlagen.');
        tok = { v: r.data.access_token, exp: now() + Math.max(300, Number(r.data.expires_in) || 3600) * 1000 };
        await kv.set('reddit-token', tok, Math.floor((tok.exp - now()) / 1000));
        return tok.v;
    }
    async function api(path) {
        const r = await http('reddit', 'https://oauth.reddit.com' + path, { headers: { Authorization: 'Bearer ' + await token(), 'User-Agent': c.userAgent } });
        return r.data;
    }
    const needApi = () => { if (mode() !== 'api') throw M.err(501, 'not_supported', 'Das geht bei Reddit nur mit der offiziellen API (Zugangsdaten fehlen).'); };

    const listing = j => (j && j.data && Array.isArray(j.data.children) ? j.data.children : null);

    async function openrssFeed(sub) {
        const r = await http('openrss', 'https://openrss.org/feed/www.reddit.com/r/' + encodeURIComponent(sub) + (c.openrssToken ? '?token=' + encodeURIComponent(c.openrssToken) : ''), { as: 'text', maxBytes: 4 * 1024 * 1024, timeout: 20000 });
        const f = parseFeed(r.data), sfw = c.sfw.has(sub.toLowerCase()), items = [];
        for (const e of f.entries) {
            const m = /^https:\/\/(?:www\.|old\.)?reddit\.com\/r\/([A-Za-z0-9_]+)\/comments\/([a-z0-9]{1,12})\//i.exec(e.link);
            if (!m) continue;   // fremde Links im Feed werden verworfen
            const name = e.author.replace(/^\/?u\//, '');
            items.push(M.post({
                provider: 'reddit', id: m[2].toLowerCase(), url: 'https://www.reddit.com/r/' + m[1] + '/comments/' + m[2].toLowerCase() + '/',
                author: { handle: name, name, url: USER.test(name) ? 'https://www.reddit.com/user/' + name : '' },
                title: e.title, description: M.htmlToText(e.html, 1000), media: [M.media('image', e.image)],
                nsfw: !sfw, created_at: e.published, source: m[1], platform: { nsfw_known: false },
            }));
            if (items.length >= 30) break;
        }
        return { items, cursor: '' };
    }

    return {
        id: 'reddit', label: 'Reddit', verdict: 'offiziell',
        status() {
            const m = mode();
            return { enabled: m !== '', mode: m, grey: m === 'openrss',
                caps: { feed: m !== '', post: m === 'api', user: m === 'api', search: m === 'api', autocomplete: m === 'api' },
                hint: m === 'api' ? 'offizielle Data API' : m === 'openrss' ? 'Open RSS – Grauzone – nur Besitzerin' : 'Zugangsdaten fehlen (REDDIT_CLIENT_ID/REDDIT_CLIENT_SECRET)' };
        },
        key(type, id) {   // prüft die Eingabe und liefert die kanonische Form (auch für den Zwischenspeicher)
            id = String(id || '').replace(/^\/?(r|u|user)\//i, '');
            if (type === 'feed') { if (!SUB.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Subreddit-Name.'); return id.toLowerCase(); }
            if (type === 'user') { if (!USER.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Reddit-Name.'); return id.toLowerCase(); }
            if (type === 'post') { id = id.toLowerCase().replace(/^t3_/, ''); if (!PID.test(id)) throw M.err(400, 'bad_request', 'Ungültige Beitrags-ID.'); return id; }
            return id;
        },
        sorts: SORTS,
        async feed(sub, { sort, limit, cursor, t }) {
            if (mode() !== 'api') { if (sort !== 'new') throw M.err(501, 'not_supported', 'Ohne offizielle API gibt es nur „new“.'); return openrssFeed(sub); }
            const after = /^t3_[a-z0-9]{1,12}$/.test(cursor || '') ? '&after=' + cursor : '';
            const j = await api('/r/' + sub + '/' + sort + '?raw_json=1&limit=' + limit + (sort === 'top' ? '&t=' + (/^(day|week|month|year|all)$/.test(t || '') ? t : 'week') : '') + after);
            const l = listing(j); if (!l) throw M.err(502, 'upstream_error', 'Reddit: unerwartete Antwort.');
            return { items: l.filter(x => x.kind === 't3' && x.data && !gone(x.data)).map(x => postOf(x.data)), cursor: M.text(j.data.after || '', 20) };
        },
        async post(id) {
            needApi();
            const l = listing(await api('/api/info?raw_json=1&id=t3_' + id));
            if (!l || !l.length || l[0].kind !== 't3') throw M.err(404, 'not_found', 'Beitrag nicht gefunden.');
            if (gone(l[0].data)) throw M.err(410, 'gone', 'Beitrag wurde gelöscht oder entfernt.');
            return { item: postOf(l[0].data) };
        },
        async user(name) {
            needApi();
            const j = await api('/user/' + name + '/about?raw_json=1'), d = j && j.data;
            if (!d || !d.name) throw M.err(404, 'not_found', 'Profil nicht gefunden.');
            if (d.is_suspended) throw M.err(410, 'gone', 'Profil ist gesperrt.');
            const s = d.subreddit || {};
            return { item: M.user({ provider: 'reddit', id: d.id, handle: d.name, name: s.title || d.name, url: 'https://www.reddit.com/user/' + d.name, description: s.public_description,
                avatar: d.icon_img, banner: s.banner_img, followers: s.subscribers, nsfw: s.over_18 === true, created_at: d.created_utc, platform: { karma: d.total_karma, verified: d.verified === true } }) };
        },
        async search(q, { type, limit, source }) {
            needApi();
            if (type === 'users') {
                const l = listing(await api('/users/search?raw_json=1&limit=' + limit + '&q=' + encodeURIComponent(q))) || [];
                return { items: l.filter(x => x.kind === 't2' && x.data && !x.data.is_suspended).map(x => M.user({ provider: 'reddit', id: x.data.id, handle: x.data.name, name: x.data.name, url: 'https://www.reddit.com/user/' + x.data.name, avatar: x.data.icon_img, nsfw: !!(x.data.subreddit && x.data.subreddit.over_18), created_at: x.data.created_utc })) };
            }
            const base = source ? '/r/' + this.key('feed', source) + '/search?restrict_sr=1&' : '/search?';
            const l = listing(await api(base + 'raw_json=1&include_over_18=on&sort=relevance&limit=' + limit + '&q=' + encodeURIComponent(q))) || [];
            return { items: l.filter(x => x.kind === 't3' && x.data && !gone(x.data)).map(x => postOf(x.data)) };
        },
        async autocomplete(q) {
            needApi();
            const l = listing(await api('/api/subreddit_autocomplete_v2?raw_json=1&include_over_18=true&include_profiles=false&limit=10&query=' + encodeURIComponent(q))) || [];
            return { items: l.filter(x => x.kind === 't5' && x.data && x.data.display_name).map(x => M.suggestion({ provider: 'reddit', kind: 'source', value: x.data.display_name, label: 'r/' + x.data.display_name, nsfw: x.data.over18 === true, followers: x.data.subscribers, avatar: x.data.community_icon || x.data.icon_img })) };
        },
    };
};
module.exports.postOf = postOf;   // vom Webcache-Anbieter (reddit-direkt) mitgenutzt: gleiches Beitragsmodell
module.exports.gone = gone;
module.exports.SUB = SUB;
module.exports.SORTS = SORTS;
