// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Anbieter: Abruf-Adressen, Umsetzung ins einheitliche Modell, 18+-Kennzeichen, Gelöschtes, Budgets. Antworten sind erfundene Beispiele. */
const test = require('node:test');
const assert = require('node:assert/strict');
const { mk, KEYS } = require('./helpers');

const urls = s => s.calls.map(c => c.url);

test('Reddit (offizielle API): Anmeldung, Medien, Profil, Suche, Vorschläge', async () => {
    const post = { kind: 't3', data: { id: 'g1', title: 'Galerie', author: 'anna', permalink: '/r/VRChat/comments/g1/x/', subreddit: 'VRChat', score: 10, num_comments: 3, created_utc: 1796385600, over_18: false,
        is_gallery: true, gallery_data: { items: [{ media_id: 'm1' }, { media_id: 'm2' }] }, media_metadata: { m1: { e: 'Image', s: { u: 'https://preview.redd.it/1.jpg?s=1', x: 800, y: 600 } }, m2: { e: 'AnimatedImage', s: { gif: 'https://i.redd.it/2.gif', x: 10, y: 10 } } }, link_flair_text: 'Hilfe' } };
    const video = { kind: 't3', data: { id: 'v1', title: 'Video', author: '[deleted]', permalink: '/r/VRChat/comments/v1/x/', subreddit: 'VRChat', is_video: true, media: { reddit_video: { fallback_url: 'https://v.redd.it/x/DASH_720.mp4', width: 1280, height: 720 } } } };
    const link = { kind: 't3', data: { id: 'l1', title: 'Link', author: 'bob', permalink: '/r/VRChat/comments/l1/x/', subreddit: 'VRChat', url: 'https://example.org/artikel', over_18: true } };
    const s = mk({ env: { REDDIT_CLIENT_ID: 'id', REDDIT_CLIENT_SECRET: 'sec' }, routes: [
        ['https://www.reddit.com/api/v1/access_token', (u, o) => { assert.equal(o.method, 'POST'); assert.ok(o.headers.Authorization.startsWith('Basic ')); assert.match(o.headers['User-Agent'], /ghostnode/i); return { json: { access_token: 'T', expires_in: 3600 } }; }],
        [/\/r\/vrchat\/top/, { json: { data: { children: [post, video, link], after: null } } }],
        [/\/user\/anna\/about/, { json: { data: { id: 'u1', name: 'Anna', created_utc: 1600000000, total_karma: 42, icon_img: 'https://styles.redditmedia.com/a.png', subreddit: { title: 'Anna A.', public_description: 'Hallo', subscribers: 7, over_18: false } } } }],
        [/\/user\/gesperrt\/about/, { json: { data: { name: 'gesperrt', is_suspended: true } } }],
        [/\/r\/vrchat\/search/, { json: { data: { children: [post] } } }],
        [/subreddit_autocomplete_v2/, { json: { data: { children: [{ kind: 't5', data: { display_name: 'VRChat', subscribers: 300000, over18: false } }, { kind: 't5', data: { display_name: 'VRchatERP', subscribers: 5, over18: true } }] } } }]] });
    let r = await s.get('/v1/reddit/feed/r%2FVRChat?sort=top&limit=5&adult=1');
    assert.equal(r.status, 200);
    assert.ok(urls(s).some(u => u === 'https://oauth.reddit.com/r/vrchat/top?raw_json=1&limit=5&t=week'));
    assert.equal(s.calls[1].opt.headers.Authorization, 'Bearer T');
    assert.deepEqual(r.body.items.map(i => i.id), ['g1', 'l1']);                         // gelöschter Autor fällt heraus
    const g = r.body.items[0];
    assert.deepEqual(g.media.map(m => [m.type, m.url]), [['image', 'https://preview.redd.it/1.jpg?s=1'], ['gif', 'https://i.redd.it/2.gif']]);
    assert.deepEqual([g.url, g.author.handle, g.statistics.likes, g.statistics.comments, g.platform.flair, g.created_at], ['https://www.reddit.com/r/VRChat/comments/g1/x/', 'anna', 10, 3, 'Hilfe', '2026-12-04T12:00:00.000Z']);
    assert.deepEqual([r.body.items[1].media[0].type, r.body.items[1].nsfw], ['link', true]);
    await s.get('/v1/reddit/feed/vrchat?sort=top&limit=6&adult=1');
    assert.equal(urls(s).filter(u => u.includes('access_token')).length, 1);             // Token wird wiederverwendet
    r = await s.get('/v1/reddit/user/anna'); assert.deepEqual([r.body.item.handle, r.body.item.name, r.body.item.statistics.followers, r.body.item.platform.karma], ['Anna', 'Anna A.', 7, 42]);
    assert.equal((await s.get('/v1/reddit/user/gesperrt')).status, 410);
    r = await s.get('/v1/reddit/search?q=avatar&source=VRChat'); assert.equal(r.body.items.length, 1); assert.ok(urls(s).some(u => u.includes('/r/vrchat/search?restrict_sr=1') && u.endsWith('q=avatar')));
    r = await s.get('/v1/reddit/autocomplete?q=vrc'); assert.deepEqual(r.body.items.map(i => i.value), ['VRChat']); assert.equal(r.body.adult_filtered, 1);
    r = await s.get('/v1/reddit/autocomplete?q=vrc&adult=1'); assert.deepEqual(r.body.items.map(i => [i.value, i.nsfw]), [['VRChat', false], ['VRchatERP', true]]);
    assert.deepEqual((await s.get('/v1/reddit/autocomplete?q=v')).body.items, []);       // ein Zeichen: kein Abruf
});

test('Bluesky: Profil, Feed ohne Reposts, Beitrag, 18+-Label, Suche verweigert', async () => {
    const author = { did: 'did:plc:abcdefghijklmnopqrstuvwx', handle: 'anna.bsky.social', displayName: 'Anna', avatar: 'https://cdn.bsky.app/a.jpg' };
    const p = (rkey, extra = {}) => Object.assign({ uri: 'at://' + author.did + '/app.bsky.feed.post/' + rkey, author, record: { text: 'Hallo ' + rkey, createdAt: '2026-12-01T10:00:00Z', langs: ['de'] }, likeCount: 4, replyCount: 1, repostCount: 2, quoteCount: 1 }, extra);
    const s = mk({ routes: [
        [/app\.bsky\.actor\.getProfile\?actor=anna\.bsky\.social/, { json: Object.assign({ description: 'Bio', followersCount: 10, followsCount: 3, postsCount: 99 }, author) }],
        [/app\.bsky\.actor\.getProfile/, { status: 400, json: { error: 'InvalidRequest', message: 'Profile not found' } }],
        [/app\.bsky\.feed\.getAuthorFeed/, { json: { cursor: '2026-11-30T00:00:00Z', feed: [
            { post: p('3aaa', { embed: { $type: 'app.bsky.embed.images#view', images: [{ fullsize: 'https://cdn.bsky.app/img/full.jpg', thumb: 'https://cdn.bsky.app/img/t.jpg', alt: 'Bild', aspectRatio: { width: 4, height: 3 } }] } }) },
            { post: p('3bbb'), reason: { $type: 'app.bsky.feed.defs#reasonRepost' } },
            { post: p('3ccc', { labels: [{ val: 'porn' }], embed: { $type: 'app.bsky.embed.recordWithMedia#view', media: { $type: 'app.bsky.embed.video#view', playlist: 'https://video.bsky.app/x/playlist.m3u8', thumbnail: 'https://video.bsky.app/x/t.jpg' } } }) }] } }],
        [/getPostThread.*3aaa/, { json: { thread: { $type: 'app.bsky.feed.defs#threadViewPost', post: p('3aaa') } } }],
        [/getPostThread/, { json: { thread: { $type: 'app.bsky.feed.defs#notFoundPost', notFound: true } } }],
        [/searchPosts/, { status: 403, text: '<html>nein</html>' }],
        [/searchActorsTypeahead/, { json: { actors: [author] } }]] });
    let r = await s.get('/v1/bluesky/user/@Anna.bsky.social'); assert.deepEqual([r.body.item.id, r.body.item.url, r.body.item.statistics.posts], [author.did, 'https://bsky.app/profile/anna.bsky.social', 99]);
    assert.ok(s.calls[0].url.startsWith('https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile?actor=anna.bsky.social'));
    assert.equal((await s.get('/v1/bluesky/user/weg.bsky.social')).status, 404);
    r = await s.get('/v1/bluesky/feed/anna.bsky.social');
    assert.deepEqual([r.body.items.map(i => i.id), r.body.adult_filtered, r.body.cursor], [[author.did + '/3aaa'], 1, '2026-11-30T00:00:00Z']);
    const a = r.body.items[0];
    assert.deepEqual([a.url, a.description, a.statistics.shares, a.lang, a.media[0].type, a.media[0].alt, a.media[0].width], ['https://bsky.app/profile/anna.bsky.social/post/3aaa', 'Hallo 3aaa', 3, 'de', 'image', 'Bild', 4]);
    r = await s.get('/v1/bluesky/feed/anna.bsky.social?adult=1'); assert.deepEqual(r.body.items.map(i => [i.nsfw, i.media[0] && i.media[0].type]), [[false, 'image'], [true, 'video']]);
    r = await s.get('/v1/bluesky/post/anna.bsky.social/3aaa'); assert.equal(r.body.item.id, author.did + '/3aaa');
    assert.ok(urls(s).some(u => u.includes('uri=' + encodeURIComponent('at://anna.bsky.social/app.bsky.feed.post/3aaa'))));
    assert.equal((await s.get('/v1/bluesky/post/' + encodeURIComponent('https://bsky.app/profile/anna.bsky.social/post/3zzz'))).status, 404);
    r = await s.get('/v1/bluesky/search?q=vrchat'); assert.deepEqual([r.status, r.body.error.code], [502, 'provider_refused']);
    r = await s.get('/v1/bluesky/autocomplete?q=ann'); assert.deepEqual(r.body.items.map(i => [i.kind, i.value]), [['user', 'anna.bsky.social']]);
    assert.equal((await s.get('/v1/bluesky/feed/kein_handle')).status, 400);
});

test('Bluesky: Suche über eigenen Rechner mit Hashtag-Parameter und Cursor, „media“ filtert mit höchstens 3 Abrufen', async () => {
    const author = { did: 'did:plc:abcdefghijklmnopqrstuvwx', handle: 'anna.bsky.social' };
    const p = (rkey, embed) => ({ uri: 'at://' + author.did + '/app.bsky.feed.post/' + rkey, author, embed,
        record: { text: 'Hallo', createdAt: '2026-12-01T10:00:00Z', tags: ['extra'], facets: [{ features: [{ $type: 'app.bsky.richtext.facet#tag', tag: 'furryart' }] }] } });
    const video = { $type: 'app.bsky.embed.video#view', playlist: 'https://video.bsky.app/watch/x/playlist.m3u8', thumbnail: 'https://video.bsky.app/watch/x/thumbnail.jpg' };
    const s = mk({ routes: [
        [/searchPosts.*cursor=c4/, { json: { posts: [] } }],
        [/searchPosts.*cursor=c1/, { json: { cursor: 'c2', posts: [p('3two', video)] } }],
        [/searchPosts.*cursor=c2/, { json: { cursor: 'c3', posts: [p('3three')] } }],
        [/searchPosts.*cursor=c3/, { json: { cursor: 'c4', posts: [p('3four', video)] } }],
        [/searchPosts/, { json: { cursor: 'c1', posts: [p('3one')] } }],
        [/getAuthorFeed/, { json: { cursor: 'f1', feed: [{ post: p('3img', video) }, { post: p('3txt') }] } }]] });
    let r = await s.get('/v1/bluesky/search?type=media&q=' + encodeURIComponent('#furryart #fox') + '&limit=10');
    assert.equal(r.status, 200);
    assert.ok(s.calls[0].url.startsWith('https://api.bsky.app/xrpc/app.bsky.feed.searchPosts?'));
    assert.match(s.calls[0].url, /q=%23furryart%20%23fox&tag=furryart&tag=fox&limit=10&sort=latest$/);
    assert.equal(s.calls.length, 3);   // höchstens 3 Abrufe, Cursor trotzdem weiter
    assert.deepEqual([r.body.items.map(i => i.id.split('/')[1]), r.body.cursor], [['3two'], 'c3']);
    assert.deepEqual([r.body.items[0].tags, r.body.items[0].media[0].hls], [['furryart', 'extra'], video.playlist]);
    r = await s.get('/v1/bluesky/search?type=media&q=%23furryart&limit=10&cursor=c3');
    assert.ok(s.calls[3].url.includes('cursor=c3'));
    assert.deepEqual(r.body.items.map(i => i.id.split('/')[1]), ['3four']);
    s.calls.length = 0;
    r = await s.get('/v1/bluesky/feed/anna.bsky.social?type=media&limit=1');
    assert.ok(s.calls[0].url.startsWith('https://public.api.bsky.app/') && s.calls[0].url.endsWith('filter=posts_with_media'));
    assert.deepEqual([r.body.items.map(i => i.id.split('/')[1]), r.body.cursor], [['3img'], 'f1']);
    const nur = (neg) => ({ ...p('3nur', video), author: { ...author, labels: [{ val: '!no-unauthenticated', ...(neg ? { neg: true } : {}) }] } });
    const zu = mk({ routes: [[/searchPosts/, { json: { posts: [nur(), nur(true)] } }], [/getPostThread/, { json: { thread: { post: nur() } } }]] });
    assert.equal((await zu.get('/v1/bluesky/search?type=media&q=hallo')).body.items.length, 1, 'nur für Angemeldete: weggelassen');
    assert.equal((await zu.get('/v1/bluesky/post/anna.bsky.social/3nur')).status, 404);
    const kz = (val, am) => ({ ...p('3' + val.replace(/[^a-z]/g, ''), video), ...(am === 'konto' ? { author: { ...author, labels: [{ val }] } } : { labels: [{ val }] }) });
    const kn = mk({ routes: [[/searchPosts/, { json: { posts: [kz('sexual-figurative'), kz('!hide'), kz('!hide', 'konto'), p('3ok', { ...video, alt: 'x'.repeat(900) })] } }]] });
    r = await kn.get('/v1/bluesky/search?type=media&q=hallo');
    assert.deepEqual([r.body.items.map(i => i.id.split('/')[1]), r.body.items[0].media[0].alt.length], [['3ok'], 900], 'gezeichnete 18+ nicht ohne adult, Verborgenes nie, Alt-Text lang');
    assert.equal((await kn.get('/v1/bluesky/search?type=media&q=hallo&adult=1')).body.items.length, 2);
    const own = mk({ env: { SOCIALAPI_BLUESKY_SEARCH_HOST: 'suche.example.org' }, routes: [[/searchPosts/, { json: { posts: [] } }]] });
    await own.get('/v1/bluesky/search?q=hallo');
    assert.ok(own.calls[0].url.startsWith('https://suche.example.org/'));
    assert.equal(mk({ env: { SOCIALAPI_BLUESKY_SEARCH_HOST: 'kein host/x' } }).cfg.bluesky.searchHost, 'api.bsky.app');
});

test('Mastodon: eigene und fremde Instanz, nur Öffentliches, Token nur an die eigene Instanz', async () => {
    const acct = { id: '109', username: 'anna', acct: 'anna', display_name: 'Anna', url: 'https://social.example.org/@anna', note: '<p>Bio <a href="https://x.example">Link</a></p>', avatar_static: 'https://social.example.org/a.png', followers_count: 5, following_count: 2, statuses_count: 12, created_at: '2024-01-01T00:00:00.000Z' };
    const st = (id, extra = {}) => Object.assign({ id, url: 'https://social.example.org/@anna/' + id, visibility: 'public', content: '<p>Hallo <strong>Welt</strong></p><script>x()</script>', account: acct, created_at: '2026-12-01T09:00:00.000Z', favourites_count: 3, replies_count: 1, reblogs_count: 2, language: 'de', sensitive: false, spoiler_text: '',
        media_attachments: [{ type: 'gifv', url: 'https://social.example.org/m.mp4', preview_url: 'https://social.example.org/m.png', description: 'Alt', meta: { original: { width: 320, height: 240 } } }] }, extra);
    const s = mk({ env: { SOCIALAPI_MASTODON_DEFAULT: 'social.example.org', SOCIALAPI_MASTODON_TOKEN: 'MTOKEN' }, routes: [
        [/^https:\/\/social\.example\.org\/api\/v1\/accounts\/lookup\?acct=anna$/, { json: acct }],
        [/^https:\/\/social\.example\.org\/api\/v1\/accounts\/109\/statuses/, { json: [st('5'), st('4', { visibility: 'private' }), st('3', { visibility: 'direct' }), st('2', { sensitive: true, spoiler_text: 'CW' })] }],
        [/^https:\/\/social\.example\.org\/api\/v1\/statuses\/4$/, { json: st('4', { visibility: 'private' }) }],
        [/^https:\/\/fremd\.example\.net\/api\/v1\/timelines\/tag\/vrchat/, { json: [st('9', { account: Object.assign({}, acct, { acct: 'bob', username: 'bob' }) })] }],
        [/^https:\/\/social\.example\.org\/api\/v2\/search/, { json: { accounts: [acct], statuses: [st('7')] } }]] });
    let r = await s.get('/v1/mastodon/feed/anna?adult=1');
    assert.deepEqual(r.body.items.map(i => i.id), ['5@social.example.org', '2@social.example.org']);   // privat/direkt nie
    const a = r.body.items[0];
    assert.deepEqual([a.description, a.author.handle, a.media[0].type, a.media[0].alt, a.statistics.likes, a.platform.visibility, r.body.cursor], ['Hallo Welt', '@anna@social.example.org', 'gif', 'Alt', 3, 'public', '2']);
    assert.deepEqual([r.body.items[1].nsfw, r.body.items[1].title], [true, 'CW']);
    assert.equal(s.calls[0].opt.headers.Authorization, 'Bearer MTOKEN');
    assert.equal((await s.get('/v1/mastodon/feed/anna')).body.adult_filtered, 1);
    assert.equal(s.calls.filter(c => c.url.includes('accounts/lookup')).length, 1);                  // Konto-ID gemerkt
    r = await s.get('/v1/mastodon/post/4'); assert.equal(r.status, 404);                              // nicht öffentlich → gibt es für uns nicht
    r = await s.get('/v1/mastodon/feed/' + encodeURIComponent('tag:VRChat@fremd.example.net'));
    assert.deepEqual([r.body.source, r.body.items[0].id, r.body.items[0].author.handle], ['tag:vrchat@fremd.example.net', '9@fremd.example.net', '@bob@fremd.example.net']);
    assert.equal(s.calls[s.calls.length - 1].opt.headers.Authorization, undefined);                   // Token nie an fremde Instanzen
    r = await s.get('/v1/mastodon/user/anna'); assert.deepEqual([r.body.item.handle, r.body.item.description, r.body.item.statistics.followers], ['@anna@social.example.org', 'Bio Link', 5]);
    r = await s.get('/v1/mastodon/search?q=hallo'); assert.equal(r.body.items[0].id, '7@social.example.org');
    r = await s.get('/v1/mastodon/search?q=hallo&source=fremd.example.net'); assert.equal(r.status, 501);
    r = await s.get('/v1/mastodon/autocomplete?q=an'); assert.equal(r.body.items[0].value, 'anna@social.example.org');
    for (const bad of ['anna@127.0.0.1', 'anna@localhost', 'anna@a@b', 'an na', 'anna@intern']) assert.equal((await s.get('/v1/mastodon/feed/' + encodeURIComponent(bad))).status, 400, bad);
    const only = mk({ env: { SOCIALAPI_MASTODON_HOSTS: 'social.example.org' } });
    assert.equal((await only.get('/v1/mastodon/feed/anna@fremd.example.net')).status, 403);
    assert.equal((await only.get('/v1/mastodon/feed/anna')).status, 400);                              // keine eigene Instanz eingestellt
    assert.equal(only.calls.length, 0);
});

test('YouTube mit Schlüssel: Kanal, Uploads, Statistik, Altersbeschränkung, Such-Budget', async () => {
    const CH = 'UC' + 'a'.repeat(22), vid = (id, extra = {}) => Object.assign({ id, snippet: { title: 'Video ' + id, description: 'Text', channelId: CH, channelTitle: 'Kanal', publishedAt: '2026-11-30T12:00:00Z', thumbnails: { high: { url: 'https://i.ytimg.com/vi/' + id + '/hq.jpg' } } }, statistics: { viewCount: '100', likeCount: '7', commentCount: '2' }, contentDetails: { duration: 'PT3M', contentRating: {} } }, extra);
    let searches = 0;
    const s = mk({ env: { YOUTUBE_API_KEY: 'YTKEY', SOCIALAPI_YOUTUBE_SEARCH_PER_DAY: '2' }, routes: [
        [/youtube\/v3\/channels\?/, u => (u.includes('forHandle=%40kanal') || u.includes('id=' + CH) ? { json: { items: [{ id: CH, snippet: { title: 'Kanal', customUrl: '@kanal', description: 'Über', publishedAt: '2020-01-01T00:00:00Z', thumbnails: { default: { url: 'https://yt3.ggpht.com/a.jpg' } } }, statistics: { subscriberCount: '1000', videoCount: '20', viewCount: '5' }, contentDetails: { relatedPlaylists: { uploads: 'UU' + 'a'.repeat(22) } } }] } } : { json: { items: [] } })],
        [/youtube\/v3\/playlistItems\?/, { json: { nextPageToken: 'NEXT', items: [{ contentDetails: { videoId: 'aaaaaaaaaa1' } }, { contentDetails: { videoId: 'bbbbbbbbbb2' } }, { contentDetails: { videoId: 'geloescht03' } }] } }],
        [/youtube\/v3\/videos\?.*id=nichtda0000/, { json: { items: [] } }],
        [/youtube\/v3\/videos\?/, { json: { items: [vid('aaaaaaaaaa1'), vid('bbbbbbbbbb2', { contentDetails: { contentRating: { ytRating: 'ytAgeRestricted' } } })] } }],
        [/youtube\/v3\/search\?/, u => { searches++; return { json: { items: [{ id: { videoId: 'aaaaaaaaaa1' }, snippet: vid('x').snippet }] } }; }]] });
    let r = await s.get('/v1/youtube/feed/@kanal?limit=3');
    assert.deepEqual([r.body.mode, r.body.items.map(i => i.id), r.body.adult_filtered, r.body.cursor], ['api', ['aaaaaaaaaa1'], 1, 'NEXT']);
    const v = r.body.items[0];
    assert.deepEqual([v.url, v.title, v.statistics.views, v.statistics.likes, v.media[0].type, v.media[0].preview, v.author.url, v.platform.duration], ['https://www.youtube.com/watch?v=aaaaaaaaaa1', 'Video aaaaaaaaaa1', 100, 7, 'video', 'https://i.ytimg.com/vi/aaaaaaaaaa1/hq.jpg', 'https://www.youtube.com/channel/' + CH, 'PT3M']);
    assert.ok(urls(s).every(u => (u.includes('key=YTKEY') && u.startsWith('https://www.googleapis.com/youtube/v3/')) || u === 'https://www.youtube.com/feeds/videos.xml?channel_id=' + CH));   // Kanal-Feed nur für die Shorts-Marke, ohne Schlüssel
    assert.equal(v.platform.short, null);   // Feed hier nicht erreichbar (egal), Dauer 3 min → unbekannt
    r = await s.get('/v1/youtube/user/' + CH); assert.deepEqual([r.body.item.name, r.body.item.handle, r.body.item.statistics.followers], ['Kanal', '@kanal', 1000]);
    assert.equal((await s.get('/v1/youtube/user/@gibtsnicht')).status, 404);
    assert.equal((await s.get('/v1/youtube/post/nichtda0000')).status, 404);
    r = await s.get('/v1/youtube/post/bbbbbbbbbb2'); assert.equal(r.body.error.code, 'adult_required');
    r = await s.get('/v1/youtube/search?q=eins'); assert.equal(r.status, 200); assert.ok(urls(s).some(u => u.includes('safeSearch=strict')));
    assert.deepEqual(r.body.items.map(i => [i.id, i.platform.nsfw_known, i.statistics.views]), [['aaaaaaaaaa1', true, 100]]);   // Suche lädt contentDetails nach (Altersbeschränkung bekannt)
    assert.equal((await s.get('/v1/youtube/search?q=eins')).body.cache.hit, true);
    assert.equal((await s.get('/v1/youtube/search?q=zwei&adult=1')).status, 200); assert.ok(urls(s).some(u => u.includes('safeSearch=none')));
    r = await s.get('/v1/youtube/search?q=drei'); assert.deepEqual([r.status, r.body.error.code], [429, 'budget_exhausted']); assert.equal(searches, 2);
    assert.equal((await s.get('/v1/youtube/autocomplete?q=abc')).status, 501);
    assert.equal((await s.get('/v1/youtube/feed/kein-kanal')).status, 400);
});
test('YouTube ohne Schlüssel: nur der öffentliche Kanal-Feed', async () => {
    const CH = 'UC' + 'b'.repeat(22);
    const feed = '<?xml version="1.0"?><feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns:media="http://search.yahoo.com/mrss/" xmlns="http://www.w3.org/2005/Atom"><title>Kanal B</title>'
        + '<entry><id>yt:video:ccccccccc03</id><yt:videoId>ccccccccc03</yt:videoId><title>Neu</title><link rel="alternate" href="https://www.youtube.com/watch?v=ccccccccc03"/><author><name>Kanal B</name></author><published>2026-12-03T10:00:00+00:00</published>'
        + '<media:group><media:thumbnail url="https://i4.ytimg.com/vi/ccccccccc03/hqdefault.jpg" width="480" height="360"/><media:description>Beschreibung</media:description><media:community><media:starRating count="11" average="5.00"/><media:statistics views="250"/></media:community></media:group></entry></feed>';
    const s = mk({ routes: [['https://www.youtube.com/feeds/videos.xml?channel_id=' + CH, { text: feed }]] });
    const r = await s.get('/v1/youtube/feed/' + CH);
    assert.deepEqual([r.body.mode, r.body.items.length], ['feed', 1]);
    const v = r.body.items[0];
    assert.deepEqual([v.id, v.title, v.description, v.statistics.views, v.statistics.likes, v.media[0].preview, v.created_at, v.platform.nsfw_known], ['ccccccccc03', 'Neu', 'Beschreibung', 250, 11, 'https://i4.ytimg.com/vi/ccccccccc03/hqdefault.jpg', '2026-12-03T10:00:00.000Z', false]);
    assert.equal((await s.get('/v1/youtube/feed/@handle')).status, 501);
    assert.equal((await s.get('/v1/youtube/post/ccccccccc03')).status, 501);
    assert.equal((await mk({ env: { SOCIALAPI_YOUTUBE: '0' } }).get('/v1/youtube/feed/' + CH)).status, 503);
});
test('YouTube Shorts: Marke aus dem Kanal-Feed (Link /shorts/), sonst Dauer bis 60 s', async () => {
    const CH = 'UC' + 'c'.repeat(22);
    const entry = (id, kind) => '<entry><yt:videoId>' + id + '</yt:videoId><title>' + id + '</title><link rel="alternate" href="https://www.youtube.com/' + (kind === 'shorts' ? 'shorts/' + id : 'watch?v=' + id) + '"/><published>2026-12-03T10:00:00+00:00</published></entry>';
    const feed = '<?xml version="1.0"?><feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns="http://www.w3.org/2005/Atom"><title>C</title>' + entry('aaaaaaaaaa1', 'shorts') + entry('bbbbbbbbbb2', 'watch') + '</feed>';
    const rss = ['https://www.youtube.com/feeds/videos.xml?channel_id=' + CH, { text: feed }];
    let r = await mk({ routes: [rss] }).get('/v1/youtube/feed/' + CH);
    assert.deepEqual(r.body.items.map(i => i.platform.short), [true, false]);   // ohne Schlüssel
    const vid = (id, duration) => ({ id, snippet: { title: id, channelId: CH, channelTitle: 'C', publishedAt: '2026-11-30T12:00:00Z', thumbnails: {} }, contentDetails: { duration, contentRating: {} } });
    const ids = ['aaaaaaaaaa1', 'bbbbbbbbbb2', 'ccccccccc03', 'ddddddddd04', 'eeeeeeeee05'];
    const s = mk({ env: { YOUTUBE_API_KEY: 'K' }, routes: [rss,
        [/youtube\/v3\/channels\?/, { json: { items: [{ id: CH, snippet: { title: 'C' }, contentDetails: { relatedPlaylists: { uploads: 'UU' + 'c'.repeat(22) } } }] } }],
        [/youtube\/v3\/playlistItems\?/, { json: { items: ids.map(videoId => ({ contentDetails: { videoId } })) } }],
        [/youtube\/v3\/videos\?/, { json: { items: [vid(ids[0], 'PT2M'), vid(ids[1], 'PT30S'), vid(ids[2], 'PT1M'), vid(ids[3], 'PT61S'), vid(ids[4], 'P0D')] } }],
        [/youtube\/v3\/search\?/, { json: { items: [ids[2], ids[3]].map(videoId => ({ id: { videoId } })) } }]] });
    r = await s.get('/v1/youtube/feed/' + CH);
    assert.deepEqual(r.body.items.map(i => i.platform.short), [true, false, true, null, null]);   // Feed geht vor, sonst Dauer
    r = await s.get('/v1/youtube/search?q=kurz');
    assert.deepEqual(r.body.items.map(i => i.platform.short), [true, null]);   // Suche: nur die Dauer
});

test('YouTube sparsam: Kanal-Feed + videos.list nur für unbekannte Videos (Kontingent), Rückweg bei kaputtem Feed', async () => {
    const CH = 'UC' + 'd'.repeat(22), ids = ['aaaaaaaaaa1', 'bbbbbbbbbb2', 'ccccccccc03'];
    let feedIds = ids.slice(0, 2), broken = false;
    const feed = () => (broken ? { status: 500 } : { text: '<?xml version="1.0"?><feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns="http://www.w3.org/2005/Atom"><title>D</title>'
        + feedIds.map(id => '<entry><yt:videoId>' + id + '</yt:videoId><title>x</title><link rel="alternate" href="https://www.youtube.com/watch?v=' + id + '"/></entry>').join('') + '</feed>' });
    const vid = id => ({ id, snippet: { title: id, channelId: CH, channelTitle: 'D', thumbnails: {} }, contentDetails: { duration: 'PT5M', contentRating: id === ids[1] ? { ytRating: 'ytAgeRestricted' } : {} } });
    const asked = [];
    const s = mk({ env: { YOUTUBE_API_KEY: 'K' }, routes: [
        [/feeds\/videos\.xml/, () => feed()],
        [/youtube\/v3\/videos\?/, u => { const want = decodeURIComponent(/[?&]id=([^&]+)/.exec(u)[1]).split(','); asked.push(want); return { json: { items: want.filter(i => i !== 'geloescht04').map(vid) } }; }],
        [/youtube\/v3\/channels\?/, { json: { items: [{ id: CH, snippet: { title: 'D' }, contentDetails: { relatedPlaylists: { uploads: 'UU' + 'd'.repeat(22) } } }] } }],
        [/youtube\/v3\/playlistItems\?/, { json: { items: [{ contentDetails: { videoId: ids[0] } }] } }]] });
    const api = () => urls(s).filter(u => u.includes('googleapis')).length;
    let r = await s.get('/v1/youtube/feed/' + CH + '?limit=15');
    assert.deepEqual([r.body.items.map(i => [i.id, i.platform.nsfw_known, i.platform.short]), r.body.adult_filtered, api(), asked], [[[ids[0], true, false]], 1, 1, [ids.slice(0, 2)]]);   // 1 Einheit, nur videos.list
    s.clock.t += 16 * 60000;   // Listen-Speicher abgelaufen, Videos noch gemerkt
    r = await s.get('/v1/youtube/feed/' + CH + '?limit=15');
    assert.deepEqual([r.body.items.length, api()], [1, 1]);   // 0 Einheiten
    s.clock.t += 16 * 60000; feedIds = [ids[2], 'geloescht04', ids[0]];
    r = await s.get('/v1/youtube/feed/' + CH + '?limit=15');
    assert.deepEqual([r.body.items.map(i => i.id), asked[1], api()], [[ids[2], ids[0]], [ids[2], 'geloescht04'], 2]);   // nur Neues, Gelöschtes fällt weg
    s.clock.t += 13 * 3600000;
    await s.get('/v1/youtube/feed/' + CH + '?limit=15');
    assert.equal(asked[2].length, 3);   // nach 12 h neu geprüft
    let before = api();
    await s.get('/v1/youtube/feed/' + CH + '?limit=16');
    assert.ok(urls(s).slice(-4).some(u => u.includes('playlistItems')) && api() > before);   // größere Listen: bisheriger Weg
    s.clock.t += 2 * 3600000; broken = true; before = urls(s).length;
    r = await s.get('/v1/youtube/feed/' + CH + '?limit=15');
    assert.ok(urls(s).slice(before).some(u => u.includes('playlistItems')), 'Kanal-Feed kaputt ⇒ bisheriger Weg');
    assert.equal(r.status, 200);
});

test('YouTube: Kanal-Listen haben eine eigene Bremse; das Suchbudget zählt nur gelungene Suchen (auch gleichzeitig)', async () => {
    let fail = true;
    const s = mk({ env: { YOUTUBE_API_KEY: 'K', SOCIALAPI_YOUTUBE_SEARCH_PER_DAY: '2', SOCIALAPI_UPSTREAM_YOUTUBE_FEED_PER_MIN: '1' }, routes: [
        [/youtube\/v3\/search\?/, () => (fail ? { status: 403, json: { error: { errors: [{ reason: 'quotaExceeded' }] } } } : { json: { items: [] } })]] });
    for (const q of ['aa', 'bb', 'cc']) { const r = await s.get('/v1/youtube/search?q=' + q); assert.equal(r.body.error.code, 'budget_exhausted'); }
    assert.equal(urls(s).filter(u => u.includes('search?')).length, 3);   // abgelehnt ⇒ zurückgebucht, das eigene Budget (2) blieb frei
    fail = false;
    const all = await Promise.all(['d1', 'd2', 'd3', 'd4'].map(q => s.get('/v1/youtube/search?q=' + q)));
    assert.deepEqual(all.map(r => r.status).sort(), [200, 200, 429, 429]);
    await s.get('/v1/youtube/feed/UC' + 'e'.repeat(22) + '?limit=15');
    const r = await s.get('/v1/youtube/feed/UC' + 'f'.repeat(22) + '?limit=15');
    assert.equal(r.body.error.code, 'upstream_budget');   // Listen gebremst …
    fail = false;
    const t = mk({ env: { YOUTUBE_API_KEY: 'K', SOCIALAPI_UPSTREAM_YOUTUBE_FEED_PER_MIN: '1' }, routes: [[/youtube\/v3\/search\?/, { json: { items: [] } }]] });
    await t.get('/v1/youtube/feed/UC' + 'e'.repeat(22) + '?limit=15');
    assert.equal((await t.get('/v1/youtube/search?q=frei')).status, 200);   // … die Suche nicht
});

test('X: aus ohne Token; mit Token offizielle API, Tagesbudget wird eingehalten', async () => {
    assert.equal((await mk().get('/v1/x/feed/ghostnode')).body.error.code, 'provider_not_configured');
    const tw = id => ({ id, text: 'Text ' + id, author_id: '42', created_at: '2026-12-02T08:00:00.000Z', lang: 'de', possibly_sensitive: id === '1000000000000000002', public_metrics: { like_count: 9, reply_count: 1, retweet_count: 2, quote_count: 1 }, attachments: { media_keys: ['3_1'] } });
    const inc = { users: [{ id: '42', username: 'GhostNode', name: 'Ghost Node', profile_image_url: 'https://pbs.twimg.com/a.jpg' }], media: [{ media_key: '3_1', type: 'photo', url: 'https://pbs.twimg.com/media/x.jpg', width: 100, height: 50 }] };
    const s = mk({ env: { X_BEARER_TOKEN: 'XB', SOCIALAPI_X_DAILY_READS: '22', SOCIALAPI_X: 'alle' }, routes: [
        [/api\.x\.com\/2\/users\/by\/username\/ghostnode\?/, { json: { data: { id: '42', username: 'GhostNode', name: 'Ghost Node', public_metrics: { followers_count: 50, following_count: 5, tweet_count: 500 }, created_at: '2020-05-05T00:00:00.000Z' } } }],
        [/api\.x\.com\/2\/users\/by\/username\//, { json: { errors: [{ type: 'https://api.twitter.com/2/problems/resource-not-found', detail: 'Could not find user' }] } }],
        [/api\.x\.com\/2\/users\/42\/tweets\?/, { json: { data: [tw('1000000000000000001'), tw('1000000000000000002')], includes: inc, meta: { next_token: 'NT' } } }],
        [/api\.x\.com\/2\/tweets\/1000000000000000001\?/, { json: { data: tw('1000000000000000001'), includes: inc } }]] });
    let r = await s.get('/v1/x/feed/@GhostNode?limit=50');
    assert.equal(r.status, 200);
    assert.ok(urls(s)[1].includes('max_results=20&exclude=retweets,replies'));                         // Seitengröße gedeckelt (Kosten)
    assert.equal(s.calls[0].opt.headers.Authorization, 'Bearer XB');
    assert.deepEqual([r.body.items.map(i => i.id), r.body.adult_filtered, r.body.cursor], [['1000000000000000001'], 1, 'NT']);
    const t = r.body.items[0];
    assert.deepEqual([t.url, t.author.handle, t.statistics.shares, t.media[0].type, t.media[0].url], ['https://x.com/GhostNode/status/1000000000000000001', '@GhostNode', 3, 'image', 'https://pbs.twimg.com/media/x.jpg']);
    assert.deepEqual((await s.get('/v1/status')).body.providers.find(p => p.id === 'x').budget, { used: 3, limit: 22 });   // 1 Profil + 2 Beiträge
    assert.equal((await s.get('/v1/x/user/ghostnode')).body.item.statistics.followers, 50);            // aus der Ablage, kostet nichts
    assert.equal((await s.get('/v1/x/post/1000000000000000001')).status, 200);
    assert.equal((await s.get('/v1/x/user/niemand')).status, 404);                                     // nichts geliefert → nichts verbucht
    const before = s.calls.length;
    r = await s.get('/v1/x/feed/ghostnode?limit=19');                                                  // 4 + 19 > 22 → kein Abruf
    assert.deepEqual([r.status, r.body.error.code, s.calls.length], [429, 'budget_exhausted', before]);
    assert.equal((await s.get('/v1/x/feed/ghostnode?limit=50')).status, 200);                          // der gemerkte Stand bleibt nutzbar
    s.clock.t += 86400000; assert.equal((await s.get('/v1/x/feed/ghostnode?limit=5')).status, 200);    // neuer Tag, neues Budget
    assert.equal((await s.get('/v1/x/autocomplete?q=gh')).status, 501);
    assert.equal((await s.get('/v1/x/post/abc')).status, 400);
});

test('GhostSocials (eigenes Mastodon): nur der eigene Rechner, öffentliche Zeitleiste, Token nur dorthin', async () => {
    const acct = { id: '7', username: 'ghost', acct: 'ghost', display_name: 'Ghost', url: 'https://social.example.org/@ghost', note: '<p>Hi</p>', followers_count: 1 };
    const st = (id, vis = 'public') => ({ id, url: 'https://social.example.org/@ghost/' + id, visibility: vis, content: '<p>Neu ' + id + '</p>', account: acct, created_at: '2026-12-01T09:00:00.000Z', media_attachments: [] });
    const s = mk({ env: { SOCIALAPI_MASTODON_DEFAULT: 'social.example.org', SOCIALAPI_MASTODON_TOKEN: 'MTOKEN' }, routes: [
        [/^https:\/\/social\.example\.org\/api\/v1\/timelines\/public\?local=true/, { json: [st('11'), st('10', 'private')] }],
        [/^https:\/\/social\.example\.org\/api\/v1\/accounts\/lookup\?acct=ghost$/, { json: acct }]] });
    const p = (await s.get('/v1/providers')).body.providers.find(x => x.id === 'ghostsocials');
    assert.deepEqual([p.label, p.enabled], ['GhostSocials', true]);
    let r = await s.get('/v1/ghostsocials/feed/' + encodeURIComponent('timeline:lokal'));
    assert.deepEqual(r.body.items.map(i => [i.provider, i.id]), [['ghostsocials', '11@social.example.org']]);
    assert.equal(s.calls[0].opt.headers.Authorization, 'Bearer MTOKEN');
    r = await s.get('/v1/ghostsocials/user/ghost'); assert.equal(r.body.item.provider, 'ghostsocials');
    for (const bad of ['ghost@fremd.example.net', 'ghost@social.example.net']) assert.equal((await s.get('/v1/ghostsocials/feed/' + encodeURIComponent(bad))).status, 403, bad);
    assert.ok(s.calls.every(c => c.url.startsWith('https://social.example.org/')));
});

test('GhostPictures (eigenes Pixelfed v0.15.2): Token nötig außer Profil, Bild-Beiträge, nie ein anderer Rechner', async () => {
    const acct = { id: '42', username: 'pic', acct: 'pic', display_name: 'Pic', url: 'https://pixel.example.org/pic', note: 'Bilder', followers_count: 3, statuses_count: 5 };
    const st = (id, extra = {}) => Object.assign({ id, url: 'https://pixel.example.org/p/pic/' + id, visibility: 'public', content: '<p>Foto</p>', sensitive: false, account: acct, created_at: '2026-12-02T10:00:00.000Z',
        media_attachments: [{ type: 'image', url: 'https://pixel.example.org/storage/a.jpg', preview_url: 'https://pixel.example.org/storage/a_t.jpg', description: 'Alt' }] }, extra);
    const routes = [
        [/^https:\/\/pixel\.example\.org\/api\/v1\/accounts\/lookup\?acct=pic$/, { json: acct }],
        [/^https:\/\/pixel\.example\.org\/api\/v1\/accounts\/42\/statuses/, { json: [st('900'), st('899', { visibility: 'private' })] }],
        [/^https:\/\/pixel\.example\.org\/api\/v1\/statuses\/900$/, { json: st('900') }],
        [/^https:\/\/pixel\.example\.org\/api\/v1\/timelines\/public\?local=true/, { json: [st('901')] }],
        [/^https:\/\/pixel\.example\.org\/api\/v2\/search/, { json: { accounts: [acct], statuses: [st('900')] } }]];
    const ohne = mk({ env: { SOCIALAPI_GHOSTPICTURES_HOST: 'pixel.example.org' }, routes });
    assert.ok(ohne.cfg.warnings.some(w => /GHOSTPICTURES_TOKEN/.test(w)));
    assert.equal((await ohne.get('/v1/ghostpictures/user/pic')).body.item.handle, '@pic@pixel.example.org');            // Profil geht offen
    for (const path of ['/v1/ghostpictures/feed/pic', '/v1/ghostpictures/post/900', '/v1/ghostpictures/feed/' + encodeURIComponent('timeline:lokal')]) assert.equal((await ohne.get(path)).status, 501, path);
    assert.ok(ohne.calls.every(c => !(c.opt.headers && c.opt.headers.Authorization)));
    const s = mk({ env: { SOCIALAPI_GHOSTPICTURES_HOST: 'pixel.example.org', SOCIALAPI_GHOSTPICTURES_TOKEN: 'GPTOKEN' }, routes });
    let r = await s.get('/v1/ghostpictures/feed/pic');
    assert.deepEqual(r.body.items.map(i => [i.provider, i.id, i.media[0].type, i.media[0].alt]), [['ghostpictures', '900@pixel.example.org', 'image', 'Alt']]);
    assert.ok(s.calls.filter(c => c.url.includes('/statuses')).every(c => c.opt.headers.Authorization === 'Bearer GPTOKEN'));
    assert.equal((await s.get('/v1/ghostpictures/post/900')).body.item.url, 'https://pixel.example.org/p/pic/900');
    r = await s.get('/v1/ghostpictures/feed/' + encodeURIComponent('timeline:lokal')); assert.deepEqual(r.body.items.map(i => i.id), ['901@pixel.example.org']);
    r = await s.get('/v1/ghostpictures/search?q=foto&source=pixel.example.org'); assert.equal(r.status, 200);
    assert.equal((await s.get('/v1/ghostpictures/feed/' + encodeURIComponent('pic@fremd.example.net'))).status, 403);
    assert.ok(s.calls.every(c => c.url.startsWith('https://pixel.example.org/')));
});

test('GhostStrip (18+-Instanz) ist nie eine Quelle: weder Anbieter noch Einstellung kann auf den Darkroom-Rechner zeigen', async () => {
    const routes = [[/./, { json: [] }]];
    for (const bad of ['darkroom.example.org', 'ghoststrip.example.org', 'strip.example.org', 'x-nsfw.example.org']) {
        const s = mk({ env: { SOCIALAPI_GHOSTPICTURES_HOST: bad, SOCIALAPI_GHOSTPICTURES_TOKEN: 'T', SOCIALAPI_GHOSTSOCIALS_HOST: bad, SOCIALAPI_MASTODON_DEFAULT: bad, SOCIALAPI_MASTODON_HOSTS: bad }, routes });
        assert.deepEqual([s.cfg.ghostpictures.on, s.cfg.ghostsocials.on, s.cfg.mastodon.defaultHost, s.cfg.mastodon.hosts], [false, false, '', []], bad);
        assert.equal((await s.get('/v1/mastodon/feed/' + encodeURIComponent('anna@' + bad))).status, 403, bad);
        assert.equal((await s.get('/v1/ghostpictures/feed/anna')).status, 503, bad);   // nicht eingerichtet
        assert.equal(s.calls.length, 0, bad);
    }
    // beliebiger Rechnername, den das Root-Script aus der Darkroom-Einrichtung meldet
    const t = mk({ env: { SOCIALAPI_GHOSTPICTURES_HOST: 'bilder.example.org', SOCIALAPI_GHOSTPICTURES_TOKEN: 'T', SOCIALAPI_DENY_HOSTS: 'bilder.example.org', SOCIALAPI_MASTODON_DEFAULT: 'social.example.org' }, routes });
    assert.equal(t.cfg.ghostpictures.on, false);
    assert.equal((await t.get('/v1/mastodon/feed/' + encodeURIComponent('a@bilder.example.org'))).status, 403);
    assert.equal(t.calls.length, 0);
    // aus der Anbieterliste/Quelltext: keine Anbieter-Kennung für GhostStrip
    assert.ok(!(await t.get('/v1/providers')).body.providers.some(p => /strip|darkroom/i.test(p.id + p.label)));
});

test('GhostStrip-Sperre robust: Unter-Rechner, Punkt am Ende, Groß/klein, IP-Literal, Weiterleitung, föderierte Beiträge', async () => {
    const { deniedHost } = require('../lib/config');
    const deny = ['bilder.example.org'];
    for (const h of ['bilder.example.org', 'BILDER.Example.ORG', 'bilder.example.org.', 'cdn.bilder.example.org', '203.0.113.5', '[::1]', 'bïlder.example.org'])
        assert.equal(deniedHost(h, deny), true, h);
    for (const h of ['pixel.example.org', 'xbilder.example.org', 'social.example.org']) assert.equal(deniedHost(h, deny), false, h);
    // eine (fremde oder eigene) Instanz leitet auf die 18+-Instanz um → Abbruch, kein Abruf dort
    const acct = { id: '7', username: 'ghost', acct: 'ghost', url: 'https://social.example.org/@ghost' };
    const s = mk({ env: { SOCIALAPI_MASTODON_DEFAULT: 'social.example.org', SOCIALAPI_DENY_HOSTS: 'bilder.example.org' }, routes: [
        [/^https:\/\/social\.example\.org\/api\/v1\/accounts\/lookup/, { status: 302, headers: { location: 'https://cdn.bilder.example.org/api/v1/accounts/lookup?acct=ghost' } }],
        [/^https:\/\/fremd\.example\.net\/api\/v1\/accounts\/lookup/, { status: 302, headers: { location: 'https://bilder.example.org/api/v1/accounts/lookup?acct=x' } }],
        [/bilder\.example\.org/, { json: acct }]] });
    assert.notEqual((await s.get('/v1/ghostsocials/user/ghost')).status, 200);
    assert.notEqual((await s.get('/v1/mastodon/user/' + encodeURIComponent('x@fremd.example.net'))).status, 200);
    assert.ok(s.calls.every(c => !/bilder\.example\.org/.test(c.url)), 'nie ein Abruf beim Darkroom');
    // GhostSocials leitet auch nicht auf einen anderen (erlaubten) Rechner um
    const s2 = mk({ env: { SOCIALAPI_MASTODON_DEFAULT: 'social.example.org' }, routes: [
        [/^https:\/\/social\.example\.org\//, { status: 301, headers: { location: 'https://anders.example.net/api/v1/accounts/lookup?acct=ghost' } }], [/anders/, { json: acct }]] });
    assert.notEqual((await s2.get('/v1/ghostsocials/user/ghost')).status, 200);
    assert.ok(s2.calls.every(c => c.url.startsWith('https://social.example.org/')));
    // föderierte Beiträge/Konten der 18+-Instanz in einer Zeitleiste der eigenen Instanz werden ausgefiltert
    const own = { id: '1', username: 'a', acct: 'a', url: 'https://social.example.org/@a' }, dr = { id: '2', username: 'b', acct: 'b@bilder.example.org', url: 'https://bilder.example.org/b' };
    const st = (id, account, media = []) => ({ id, url: 'https://social.example.org/@x/' + id, visibility: 'public', content: 'x', account, media_attachments: media });
    const s3 = mk({ env: { SOCIALAPI_MASTODON_DEFAULT: 'social.example.org', SOCIALAPI_MASTODON_TOKEN: 'M', SOCIALAPI_DENY_HOSTS: 'bilder.example.org' }, routes: [
        [/timelines\/tag\//, { json: [st('1', own), st('2', dr), st('3', own, [{ type: 'image', url: 'https://bilder.example.org/s/a.jpg' }])] }],
        [/api\/v2\/search/, { json: { accounts: [own, dr], statuses: [] } }]] });
    let r = await s3.get('/v1/mastodon/feed/' + encodeURIComponent('tag:foto@social.example.org'));
    assert.deepEqual(r.body.items.map(i => i.id), ['1@social.example.org']);
    r = await s3.get('/v1/mastodon/search?q=b&type=users&source=social.example.org');
    assert.deepEqual(r.body.items.map(i => i.id), ['a@social.example.org']);
    r = await s3.get('/v1/mastodon/autocomplete?q=ab&source=social.example.org');
    assert.deepEqual(r.body.items.map(i => i.value), ['a@social.example.org']);
});
