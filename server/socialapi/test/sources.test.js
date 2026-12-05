// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Einheitliche Freigabe je Anbieter (aus|besitzerin|alle), RedGIFs, FxTwitter, Reddit-Medien. Antworten sind erfundene Beispiele, kein Netz. */
const test = require('node:test');
const assert = require('node:assert/strict');
const { mk, KEYS } = require('./helpers');
const { accessMode } = require('../lib/config');

const gif = (id, extra = {}) => Object.assign({ id, userName: 'anna_x', type: 1, width: 1080, height: 1920, duration: 12.5, hasAudio: true, likes: 5, views: 99, createDate: 1796385600,
    description: 'Beschreibung ' + id, tags: ['Cute', 'Dance'], niches: ['dance-niche'], verified: true, sexuality: ['straight'],
    urls: { hd: 'https://media.redgifs.com/' + id + '.mp4', sd: 'https://media.redgifs.com/' + id + '-mobile.mp4', poster: 'https://media.redgifs.com/' + id + '-poster.jpg', thumbnail: 'https://media.redgifs.com/' + id + '-mobile.jpg' } }, extra);
const TOKEN = 'tok-' + 'x'.repeat(60);

function redgifs(env = {}, extraRoutes = []) {
    const st = { tokens: 0, reject: 0 };
    const s = mk({ env: Object.assign({ SOCIALAPI_REDGIFS: 'alle' }, env), routes: [
        ['https://api.redgifs.com/v2/auth/temporary', (u, o) => { st.tokens++; assert.match(o.headers['User-Agent'], /GhostNode/); return { json: { token: TOKEN + st.tokens, addr: '1.2.3.4', agent: o.headers['User-Agent'] } }; }],
        ...extraRoutes,
        [/\/v2\/gifs\/search/, (u, o) => {
            if (st.reject > 0) { st.reject--; return { status: 401, json: { error: { code: 'WrongSender', message: 'This token belongs to a different device' } } }; }
            assert.ok(o.headers.Authorization.startsWith('Bearer ' + TOKEN));
            if (/order=quatsch/.test(u)) return { status: 400, json: { error: { code: 'BadRequest' } } };
            return { json: { gifs: [gif('alphabeta'), gif('werbung', { cta: { link: 'https://x', text: 'TAP' } }), gif('bild', { type: 2, urls: { hd: 'https://media.redgifs.com/Bild-large.jpg', sd: 'https://media.redgifs.com/Bild-medium.jpg', thumbnail: 'https://media.redgifs.com/Bild-small.jpg' } })],
                boosted_gifs: [gif('boosted')], promoted_gifs: [gif('promoted')], page: 1, pages: 3, total: 120 } };
        }],
        [/\/v2\/users\/anna_x\/search/, { json: { gifs: [gif('vonanna')], page: 2, pages: 2 } }],
        [/\/v1\/users\/anna_x/, { json: { username: 'anna_x', name: 'Anna', followers: 10, following: 1, publishedGifs: 42, verified: true, profileImageUrl: 'https://userpic.redgifs.com/a.png', creationtime: 1602251195 } }],
        [/\/v2\/gifs\/alphabeta/, { json: { gif: gif('alphabeta'), user: {} } }],
        [/\/v2\/gifs\/weg/, { status: 404, json: { error: { code: 'NotFound' } } }],
        [/\/v1\/tags/, { json: { tags: [{ name: 'Selten', count: 3 }, { name: 'Oft', count: 900 }] } }],
        [/\/v2\/search\/suggest/, { json: [{ type: 'tag', text: 'Fox Dance', gifs: 10 }, { type: 'user', text: 'jemand' }] }]] });
    return Object.assign(s, { st });
}

test('Freigabe: accessMode (an = Vorgabe, „alle“ nur wo erlaubt, Unsinn ⇒ Vorgabe)', () => {
    assert.deepEqual(['an', 'aus', 'besitzerin', 'alle', 'quatsch', '', undefined].map(v => accessMode(v, 'besitzerin')), ['besitzerin', 'aus', 'besitzerin', 'alle', 'besitzerin', 'besitzerin', 'besitzerin']);
    assert.equal(accessMode('alle', 'besitzerin', 'besitzerin'), 'besitzerin');
    assert.equal(accessMode('an', 'alle'), 'alle');
    const c = mk().cfg;
    assert.deepEqual([c.redgifs.mode, c.fxtwitter.mode, c.pixiv.mode], ['alle', 'besitzerin', 'aus']);   // Vorgaben
    assert.equal(mk({ env: { SOCIALAPI_GREY_PIXIV: '1' } }).cfg.pixiv.mode, 'besitzerin');                 // alter Schalter gilt weiter
    assert.equal(mk({ env: { SOCIALAPI_PIXIV: 'alle' } }).cfg.pixiv.mode, 'besitzerin');                    // Pixiv: kein „alle“
});

test('Freigabe × Schlüssel × 18+: aus | besitzerin | alle für Besitzerin, Webseite, Bot, nur-lesen', async () => {
    const want = { aus: { owner: 503, web: 503, bot: 503, plain: 503 }, besitzerin: { owner: 200, web: 403, bot: 403, plain: 403 }, alle: { owner: 200, web: 200, bot: 200, plain: 200 } };
    for (const mode of ['aus', 'besitzerin', 'alle']) {
        const s = redgifs({ SOCIALAPI_REDGIFS: mode });
        for (const k of ['owner', 'web', 'bot', 'plain']) {
            const r = await s.get('/v1/redgifs/search?q=dance', KEYS[k]);
            assert.equal(r.status, want[mode][k], mode + '/' + k);
            if (r.status === 403) assert.equal(r.body.error.code, 'grauzone_only');
            if (r.status === 200) assert.deepEqual([r.body.access, r.body.items.length, r.body.adult_filtered], [mode, 0, 2], 'ohne nsfw=1 nichts (alles bei RedGIFs ist 18+)');
        }
        const st = (await s.get('/v1/providers', KEYS.plain)).body.providers.find(p => p.id === 'redgifs');
        assert.equal(st.access, mode, 'Status zeigt die Freigabe');
    }
    const s = redgifs({ SOCIALAPI_REDGIFS: 'alle' });
    assert.equal((await s.get('/v1/redgifs/search?q=dance&adult=1', KEYS.plain)).body.error.code, 'adult_scope');   // ohne Recht „adult“ kein 18+
    const r = await s.get('/v1/redgifs/search?q=dance&adult=1', KEYS.web); assert.equal(r.status, 200); assert.deepEqual(r.body.items.map(i => i.id), ['alphabeta', 'bild']);
    s.app.panicSet(true);
    assert.equal((await s.get('/v1/redgifs/search?q=dance&adult=1', KEYS.owner)).body.error.code, 'adult_paused');   // Not-Aus gilt auch hier
});

test('Freigabe im Zwischenspeicher: „besitzerin“-Ergebnisse liegen nie unter „alle“', async () => {
    const s = redgifs({ SOCIALAPI_REDGIFS: 'besitzerin' });
    await s.get('/v1/redgifs/search?q=dance&adult=1', KEYS.owner);
    const keys = []; for (const k of ['alle', 'besitzerin']) keys.push(await s.cache.delPrefix('v1|redgifs|search|api|' + k + '|'));
    assert.deepEqual(keys, [0, 1]);
    // Arctic Shift: Liste unter „besitzerin“ wird nach Umschalten auf „alle“ nicht wiederverwendet
    const routes = [[/arctic-shift\.photon-reddit\.com\/api\/posts\/search/, { json: { data: [{ id: 'aa1', title: 'Hallo', subreddit: 'VRChat', author: 'x', over_18: false, created_utc: 1796385600, permalink: '/r/VRChat/comments/aa1/h/' }] } }]];
    const a = mk({ env: { SOCIALAPI_ARCTICSHIFT: 'besitzerin' }, routes });
    await a.get('/v1/reddit/bulk/vrchat/new', KEYS.owner);
    assert.equal(await a.cache.delPrefix('v1|arcticshift|bulk|vrchat|new||arcticshift|besitzerin'), 1);
});

test('Arctic Shift „alle“: normaler Schlüssel bekommt Reddit-Listen; 18+ nur mit Recht adult', async () => {
    const routes = [[/arctic-shift\.photon-reddit\.com\/api\/posts\/search/, { json: { data: [
        { id: 'aa1', title: 'Hallo', subreddit: 'VRChat', author: 'x', over_18: false, created_utc: 1796385600, permalink: '/r/VRChat/comments/aa1/h/' },
        { id: 'aa2', title: '18', subreddit: 'VRChat', author: 'y', over_18: true, created_utc: 1796385600, permalink: '/r/VRChat/comments/aa2/h/' }] } }]];
    const s = mk({ env: { SOCIALAPI_ARCTICSHIFT: 'alle' }, routes });
    let r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.plain); assert.deepEqual([r.status, r.body.via, r.body.items.map(i => i.id)], [200, 'arcticshift', ['aa1']]);
    r = await s.get('/v1/reddit/bulk/vrchat/new?nsfw=1', KEYS.web); assert.deepEqual(r.body.items.map(i => i.id), ['aa1', 'aa2']);
    assert.equal((await s.get('/v1/reddit/bulk/vrchat/new?nsfw=1', KEYS.plain)).body.error.code, 'adult_scope');
    assert.equal((await s.get('/v1/providers', KEYS.plain)).body.providers.find(p => p.id === 'arcticshift').access, 'alle');
    // reddit-app bleibt auch dann nur Besitzerin (kein „alle“): ein normaler Schlüssel bekommt nur arcticshift
    const b = mk({ env: { SOCIALAPI_ARCTICSHIFT: 'aus' }, routes });
    assert.equal((await b.get('/v1/reddit/bulk/vrchat/new', KEYS.web)).status, 503);
});

test('RedGIFs: Schlüssel holen, wiederverwenden, nie ausliefern; Abbildung, Werbung raus, Seiten', async () => {
    const s = redgifs();
    let r = await s.get('/v1/redgifs/search?q=fox%20dance&adult=1&sort=top7&limit=20&type=gifs', KEYS.web);
    assert.equal(r.status, 200);
    const u = s.calls.find(c => c.url.includes('/v2/gifs/search')).url;
    assert.equal(u, 'https://api.redgifs.com/v2/gifs/search?query=fox%20dance&order=top7&count=20&page=1&type=g');
    r = await s.get('/v1/redgifs/search?q=big_tits&adult=1&sort=top&limit=5&type=gifs', KEYS.web);
    assert.ok(s.calls.some(c => c.url.includes('/v2/gifs/search?query=big%20tits&order=top&count=5')), 'Unterstriche werden zu Leerzeichen');
    assert.deepEqual(r.body.items.map(i => i.id), ['alphabeta', 'bild']);                      // „werbung“ (cta), boosted, promoted verworfen
    assert.equal(r.body.cursor, '2');
    const a = r.body.items[0];
    assert.deepEqual([a.url, a.author.handle, a.nsfw, a.media[0].type, a.media[0].url, a.media[0].sd, a.media[0].preview, a.media[0].audio, a.media[0].duration],
        ['https://www.redgifs.com/watch/alphabeta', 'anna_x', true, 'video', 'https://media.redgifs.com/alphabeta.mp4', 'https://media.redgifs.com/alphabeta-mobile.mp4', 'https://media.redgifs.com/alphabeta-poster.jpg', true, 12.5]);
    assert.deepEqual(a.tags, ['Cute', 'Dance', 'dance-niche']);
    assert.equal(r.body.items[1].media[0].type, 'image');
    await s.get('/v1/redgifs/search?q=fox%20dance&adult=1&sort=top7&limit=20&cursor=2', KEYS.web);
    assert.ok(s.calls.some(c => c.url.includes('&page=2&type=g')));
    assert.equal(s.st.tokens, 1, 'Schlüssel wird wiederverwendet');
    const all = JSON.stringify(r.body) + JSON.stringify(s.logs) + JSON.stringify((await s.get('/v1/status', KEYS.owner)).body);
    assert.ok(!all.includes(TOKEN), 'Schlüssel nie in Antworten, Status oder Protokoll');
    assert.equal((await s.get('/v1/redgifs/search?q=x&adult=1&sort=quatsch', KEYS.web)).status, 400);
    assert.equal((await s.get('/v1/redgifs/search?q=x&adult=1&type=users', KEYS.web)).status, 400);
});

test('RedGIFs: 401 (WrongSender/abgelaufen) ⇒ einmal neu holen; zweimal ⇒ 502; abgelaufener Schlüssel wird erneuert', async () => {
    let s = redgifs(); s.st.reject = 1;
    let r = await s.get('/v1/redgifs/search?q=a1&adult=1', KEYS.web);
    assert.deepEqual([r.status, s.st.tokens], [200, 2]);
    s = redgifs(); s.st.reject = 2;
    r = await s.get('/v1/redgifs/search?q=a2&adult=1', KEYS.web);
    assert.deepEqual([r.status, r.body.error.code], [502, 'provider_refused']);
    s = redgifs();
    await s.get('/v1/redgifs/search?q=a3&adult=1', KEYS.web);
    s.clock.t += 21 * 3600 * 1000;
    await s.get('/v1/redgifs/search?q=a4&adult=1', KEYS.web);
    assert.equal(s.st.tokens, 2);
});

test('RedGIFs: Ersteller, Ersteller-Beiträge, einzelnes GIF (ID oder Adresse), 404, Schlagwörter, Vorschläge', async () => {
    const s = redgifs();
    let r = await s.get('/v1/redgifs/user/anna_x?adult=1', KEYS.web);
    assert.deepEqual([r.status, r.body.item.handle, r.body.item.statistics.posts, r.body.item.url], [200, 'anna_x', 42, 'https://www.redgifs.com/users/anna_x']);
    assert.equal((await s.get('/v1/redgifs/user/anna_x', KEYS.web)).body.error.code, 'adult_required');
    r = await s.get('/v1/redgifs/feed/anna_x?adult=1&sort=top&type=images', KEYS.web);
    assert.deepEqual([r.body.items.map(i => i.id), r.body.cursor], [['vonanna'], '2']);
    assert.ok(s.calls.some(c => c.url === 'https://api.redgifs.com/v2/users/anna_x/search?order=top&count=25&page=1&type=i'));
    await s.get('/v1/redgifs/feed/anna_x?adult=1', KEYS.web);   // Vorgabe trending ⇒ bei Erstellern „neueste“
    assert.ok(s.calls.some(c => c.url.includes('/v2/users/anna_x/search?order=new&')));
    r = await s.get('/v1/redgifs/post/' + encodeURIComponent('https://www.redgifs.com/watch/AlphaBeta') + '?adult=1', KEYS.web);
    assert.deepEqual([r.status, r.body.id, r.body.item.media[0].url], [200, 'alphabeta', 'https://media.redgifs.com/alphabeta.mp4']);
    assert.equal((await s.get('/v1/redgifs/post/weg?adult=1', KEYS.web)).status, 404);
    assert.equal((await s.get('/v1/redgifs/post/' + encodeURIComponent('https://evil.example/watch/abc') + '?adult=1', KEYS.web)).status, 400);
    r = await s.get('/v1/redgifs/tags?adult=1&limit=5', KEYS.web);
    assert.deepEqual(r.body.items.map(i => [i.value, i.followers]), [['Oft', 900], ['Selten', 3]]);
    r = await s.get('/v1/redgifs/autocomplete?q=fox&adult=1', KEYS.web);
    assert.deepEqual(r.body.items.map(i => i.value), ['Fox Dance']);
    assert.equal((await s.get('/v1/redgifs/tags/x', KEYS.web)).status, 404);
});

test('FxTwitter (X): Freigabe besitzerin als Vorgabe, Abbildung, Cursor, Medien-Rückfall, Beitrag, Profil', async () => {
    const st = (id, extra = {}) => Object.assign({ type: 'status', id, url: 'https://x.com/nasa/status/' + id, text: 'Text ' + id, author: { screen_name: 'NASA', name: 'NASA', avatar_url: 'https://pbs.twimg.com/profile_images/1/a_200x200.jpg', id: '11348282' },
        created_timestamp: 1796411968, likes: 3, replies: 1, reposts: 2, quotes: 1, views: 100, lang: 'en', possibly_sensitive: false }, extra);
    const video = { all: [{ type: 'video', url: 'https://video.twimg.com/v/1080.mp4', thumbnail_url: 'https://pbs.twimg.com/media/T.jpg', width: 1080, height: 1920, duration: 91.6,
        formats: [{ url: 'https://video.twimg.com/v/pl.m3u8?tag=29', container: 'm3u8' }, { url: 'https://video.twimg.com/v/320.mp4', bitrate: 632000, container: 'mp4' }, { url: 'https://video.twimg.com/v/720.mp4', bitrate: 2176000, container: 'mp4' }, { url: 'https://evil.example/v.mp4', bitrate: 2000000, container: 'mp4' }, { url: 'https://video.twimg.com/v/1080.mp4', bitrate: 10368000, container: 'mp4' }] }] };
    const photo = { all: [{ type: 'photo', url: 'https://pbs.twimg.com/media/P.jpg?name=orig', width: 100, height: 50, altText: 'Galaxie' }] };
    const s = mk({ routes: [
        [/\/2\/profile\/nasa\/statuses/, (u) => ({ json: { code: 200, results: [st('1000001', { media: video }), st('1000002', { media: photo }), st('1000003'), st('1000004', { possibly_sensitive: undefined, media: photo })], cursor: { top: 'T', bottom: /cursor=/.test(u) ? null : 'B0TT0M_cursor-1' } } })],
        [/\/2\/profile\/nasa\/media/, { status: 404, json: { code: 404, results: [], cursor: { top: null, bottom: null } } }],
        [/\/2\/profile\/nasa$/, { json: { code: 200, message: 'OK', user: { screen_name: 'NASA', name: 'NASA', id: '11348282', followers: 9, following: 1, statuses: 7, media_count: 3, description: 'Space', avatar_url: 'https://pbs.twimg.com/a.jpg', joined: 'Thu Apr 03 20:34:05 +0000 2025' } } }],
        [/\/2\/profile\/weg$/, { status: 404, json: { code: 404, message: 'User not found' } }],
        [/\/2\/status\/1000001$/, { json: { code: 200, status: st('1000001', { media: video }) } }]] });
    for (const k of ['web', 'bot', 'plain']) assert.equal((await s.get('/v1/fxtwitter/feed/NASA', KEYS[k])).body.error.code, 'grauzone_only');
    let r = await s.get('/v1/fxtwitter/feed/%40NASA', KEYS.owner);
    assert.deepEqual([r.status, r.body.source, r.body.access, r.body.items.map(i => i.id), r.body.cursor, r.body.adult_filtered], [200, 'nasa', 'besitzerin', ['1000001', '1000002', '1000003'], 'B0TT0M_cursor-1', 1]);
    assert.ok(s.calls[0].url.startsWith('https://api.fxtwitter.com/2/profile/nasa/statuses?count=25'));
    const v = r.body.items[0].media[0];
    assert.deepEqual([v.type, v.url, v.sd, v.hls, v.preview, v.duration], ['video', 'https://video.twimg.com/v/720.mp4', 'https://video.twimg.com/v/320.mp4', 'https://video.twimg.com/v/pl.m3u8?tag=29', 'https://pbs.twimg.com/media/T.jpg', 91.6]);
    const p = r.body.items[1];
    assert.deepEqual([p.url, p.author.handle, p.media[0].url, p.media[0].preview, p.media[0].alt, p.statistics.shares], ['https://x.com/NASA/status/1000002', '@NASA', 'https://pbs.twimg.com/media/P.jpg?name=orig', 'https://pbs.twimg.com/media/P.jpg?name=small', 'Galaxie', 3]);
    r = await s.get('/v1/fxtwitter/feed/nasa?adult=1&cursor=B0TT0M_cursor-1', KEYS.owner);
    assert.ok(s.calls.some(c => c.url.endsWith('&cursor=B0TT0M_cursor-1')));
    assert.equal(r.body.items.find(i => i.id === '1000004').nsfw, true, 'ohne Kennzeichen gilt der Beitrag als 18+');
    r = await s.get('/v1/fxtwitter/feed/nasa?type=media', KEYS.owner);
    assert.deepEqual(r.body.items.map(i => i.id), ['1000001', '1000002']);   // /media 404 ⇒ Rückfall auf Beiträge mit Medien
    r = await s.get('/v1/fxtwitter/post/' + encodeURIComponent('https://x.com/NASA/status/1000001?s=20'), KEYS.owner);
    assert.deepEqual([r.status, r.body.id], [200, '1000001']);
    r = await s.get('/v1/fxtwitter/user/NASA', KEYS.owner); assert.deepEqual([r.body.item.handle, r.body.item.statistics.followers], ['@NASA', 9]);
    assert.equal((await s.get('/v1/fxtwitter/user/weg', KEYS.owner)).status, 404);
    assert.equal((await s.get('/v1/fxtwitter/feed/' + encodeURIComponent('a b'), KEYS.owner)).status, 400);
    assert.equal((await s.get('/v1/fxtwitter/search?q=nasa', KEYS.owner)).status, 501);
    const a = mk({ env: { SOCIALAPI_FXTWITTER: 'alle' }, routes: [[/statuses/, { json: { code: 200, results: [st('1000003')], cursor: {} } }]] });
    assert.equal((await a.get('/v1/fxtwitter/feed/nasa', KEYS.web)).status, 200);
    assert.equal((await mk({ env: { SOCIALAPI_FXTWITTER: 'aus' } }).get('/v1/fxtwitter/feed/nasa', KEYS.owner)).status, 503);
});

test('Reddit-Medien: Video mit HLS, GIF als mp4, imgur .gifv, Galerie mit Vorschau, RedGIFs-Link, &amp; entschlüsselt', async () => {
    const d = (id, extra) => Object.assign({ id, title: 't' + id, subreddit: 'VRChat', author: 'x', over_18: true, created_utc: 1796385600, permalink: '/r/VRChat/comments/' + id + '/h/' }, extra);
    const routes = [[/arctic-shift\.photon-reddit\.com\/api\/posts\/search/, { json: { data: [
        d('v1', { is_video: true, media: { reddit_video: { fallback_url: 'https://v.redd.it/abc/CMAF_720.mp4?source=fallback', hls_url: 'https://v.redd.it/abc/HLSPlaylist.m3u8?a=1&amp;b=2', has_audio: true, duration: 18, width: 720, height: 1280 } },
            preview: { images: [{ source: { url: 'https://preview.redd.it/v.jpg?a=1&amp;s=2', width: 720, height: 1280 }, resolutions: [] }] } }),
        d('g1', { url: 'https://i.redd.it/x.gif', post_hint: 'image', preview: { images: [{ source: { url: 'https://preview.redd.it/x.gif?s=1', width: 300, height: 200 }, resolutions: [{ url: 'https://preview.redd.it/x.gif?width=320', width: 320 }], variants: { mp4: { source: { url: 'https://preview.redd.it/x.gif?format=mp4&amp;s=3' } } } }] } }),
        d('i1', { url: 'https://i.imgur.com/AbCdE12.gifv' }),
        d('ga', { is_gallery: true, gallery_data: { items: [{ media_id: 'm1', caption: 'eins' }, { media_id: 'm2' }, { media_id: 'm3', is_deleted: true }] }, media_metadata: {
            m1: { e: 'Image', s: { u: 'https://preview.redd.it/m1.jpg?s=1', x: 800, y: 600 }, p: [{ u: 'https://preview.redd.it/m1.jpg?width=108', x: 108 }, { u: 'https://preview.redd.it/m1.jpg?width=320&amp;s=9', x: 320 }] },
            m2: { e: 'AnimatedImage', s: { gif: 'https://i.redd.it/m2.gif', mp4: 'https://preview.redd.it/m2.gif?format=mp4', x: 10, y: 10 }, p: [] },
            m3: { e: 'Image', s: { u: 'https://preview.redd.it/m3.jpg', x: 1, y: 1 } } } }),
        d('rg', { url: 'https://www.redgifs.com/watch/alphabeta', preview: { images: [{ source: { url: 'https://external-preview.redd.it/rg.jpg', width: 1, height: 1 }, resolutions: [] }], reddit_video_preview: { fallback_url: 'https://v.redd.it/rgv/DASH_480.mp4' } } })] } }]];
    const s = mk({ env: { SOCIALAPI_ARCTICSHIFT: 'besitzerin' }, routes });
    const r = await s.get('/v1/reddit/bulk/vrchat/new?nsfw=1', KEYS.owner);
    const by = Object.fromEntries(r.body.items.map(i => [i.id, i.media]));
    assert.deepEqual([by.v1[0].type, by.v1[0].url, by.v1[0].hls, by.v1[0].audio, by.v1[0].duration, by.v1[0].preview],
        ['video', 'https://v.redd.it/abc/CMAF_720.mp4?source=fallback', 'https://v.redd.it/abc/HLSPlaylist.m3u8?a=1&b=2', true, 18, 'https://preview.redd.it/v.jpg?a=1&s=2']);
    assert.deepEqual([by.g1[0].type, by.g1[0].url, by.g1[0].preview], ['gif', 'https://preview.redd.it/x.gif?format=mp4&s=3', 'https://preview.redd.it/x.gif?width=320']);
    assert.deepEqual([by.i1[0].type, by.i1[0].url], ['gif', 'https://i.imgur.com/AbCdE12.mp4']);
    assert.deepEqual(by.ga.map(m => [m.type, m.url, m.preview, m.alt]), [['image', 'https://preview.redd.it/m1.jpg?s=1', 'https://preview.redd.it/m1.jpg?width=320&s=9', 'eins'], ['gif', 'https://preview.redd.it/m2.gif?format=mp4', 'https://i.redd.it/m2.gif', '']]);
    assert.deepEqual([by.rg[0].type, by.rg[0].url, by.rg[0].sd], ['link', 'https://www.redgifs.com/watch/alphabeta', 'https://v.redd.it/rgv/DASH_480.mp4']);
});
