// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* X (offizielle API v2): Hashtag-Suche – Abfrage, Prüfung, Tagesbudget (auch gleichzeitig), Zwischenspeicher, Seiten, Medien, Freigabe.
 * Nur nachgebildete Antworten, kein Netz, keine echten Konten. */
const test = require('node:test');
const assert = require('node:assert/strict');
const { mk, KEYS } = require('./helpers');
const X = require('../lib/providers/x');
const { load } = require('../lib/config');

const tw = (id, x = {}) => Object.assign({ id, text: 'Text ' + id, author_id: '42', created_at: '2026-12-02T08:00:00.000Z', lang: 'de', possibly_sensitive: true,
    public_metrics: { like_count: 9, reply_count: 1, retweet_count: 2, quote_count: 1 }, attachments: { media_keys: ['3_1'] }, entities: { hashtags: [{ tag: 'Fox' }, { tag: 'bad tag!' }] } }, x);
const INC = { users: [{ id: '42', username: 'Artist_1', name: 'A' }], media: [
    { media_key: '3_1', type: 'photo', url: 'https://pbs.twimg.com/media/p.jpg', width: 100, height: 50, alt_text: 'Bild' },
    { media_key: '7_1', type: 'video', preview_image_url: 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/t.jpg', duration_ms: 12500, width: 1280, height: 720, variants: [
        { content_type: 'application/x-mpegURL', url: 'https://video.twimg.com/ext_tw_video/1/pu/pl/pl.m3u8?tag=12' },
        { content_type: 'video/mp4', bit_rate: 256000, url: 'https://video.twimg.com/ext_tw_video/1/pu/vid/320x180/a.mp4' },
        { content_type: 'video/mp4', bit_rate: 832000, url: 'https://video.twimg.com/ext_tw_video/1/pu/vid/640x360/b.mp4' },
        { content_type: 'video/mp4', bit_rate: 2176000, url: 'https://video.twimg.com/ext_tw_video/1/pu/vid/1280x720/c.mp4' },
        { content_type: 'video/mp4', bit_rate: 9000000, url: 'https://video.twimg.com/ext_tw_video/1/pu/vid/4k/d.mp4' },
        { content_type: 'video/mp4', bit_rate: 100, url: 'https://evil.example/x.mp4' }] },
    { media_key: '16_1', type: 'animated_gif', preview_image_url: 'https://pbs.twimg.com/tweet_video_thumb/g.jpg', variants: [{ content_type: 'video/mp4', bit_rate: 0, url: 'https://video.twimg.com/tweet_video/g.mp4' }] },
    { media_key: '7_2', type: 'video', preview_image_url: 'https://pbs.twimg.com/v2.jpg', variants: [] }] };
const ENV = { X_BEARER_TOKEN: 'XB', SOCIALAPI_X_DAILY_READS: '100', SOCIALAPI_X: 'alle' };
const search = (s, qs, key) => s.get('/v1/x/search?type=hashtags&' + qs, key);
const queryOf = url => new URL(url).searchParams;

test('X-Hashtags: Prüfung und Abfrage (ODER, nur Medien, keine Reposts, Sprache, 512 Zeichen)', () => {
    assert.deepEqual(X.hashtags('#Fox wolf  #fox,Füchse_2 狐'), ['fox', 'füchse_2', 'wolf', '狐']);
    for (const bad of ['', '#', 'a-b', 'x'.repeat(61), 'a.b', '#a#b', '<x>', 'from:elon', '(a', '"a"']) assert.throws(() => X.hashtags(bad), e => e.status === 400, bad);
    assert.throws(() => X.hashtags(Array.from({ length: 11 }, (_, i) => 't' + i).join(' ')), /Höchstens 10/);
    assert.equal(X.hashtagQuery(['fox']), '#fox has:media -is:retweet');
    assert.equal(X.hashtagQuery(['fox', 'wolf'], 'de'), '(#fox OR #wolf) has:media -is:retweet lang:de');
    assert.throws(() => X.hashtagQuery(['fox'], 'deu'), e => e.status === 400);
    assert.throws(() => X.hashtagQuery(Array.from({ length: 10 }, (_, i) => 'a'.repeat(59) + i)), e => e.code === 'query_too_long');
});

test('X-Hashtags: Medien (Foto, Video-Fassungen, GIF), Kennzeichen, Hashtags des Beitrags', () => {
    const v = X.mediaOf(INC.media[1]);
    assert.deepEqual([v.type, v.url, v.sd, v.hls, v.preview, v.duration], ['video', 'https://video.twimg.com/ext_tw_video/1/pu/vid/1280x720/c.mp4', 'https://video.twimg.com/ext_tw_video/1/pu/vid/640x360/b.mp4',
        'https://video.twimg.com/ext_tw_video/1/pu/pl/pl.m3u8?tag=12', 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/t.jpg', 12.5]);
    const g = X.mediaOf(INC.media[2]);
    assert.deepEqual([g.type, g.url, g.audio, g.hls], ['gif', 'https://video.twimg.com/tweet_video/g.mp4', false, undefined]);
    assert.equal(X.mediaOf(INC.media[3]), null);   // Video ohne Fassung: nie das Standbild als Video
    const p = X.mediaOf(INC.media[0]);
    assert.deepEqual([p.type, p.url, p.alt], ['image', 'https://pbs.twimg.com/media/p.jpg', 'Bild']);
});

test('X-Hashtags: Abruf, 18+-Filter, Cursor (next_token), Zwischenspeicher teilt gleiche Abfragen und kostet nichts', async () => {
    const s = mk({ env: ENV, routes: [[/api\.x\.com\/2\/tweets\/search\/recent\?/, u => ({ json: { data: [tw('1000000000000000001', { attachments: { media_keys: ['7_1', '3_1'] } }), tw('1000000000000000002', { possibly_sensitive: false })],
        includes: INC, meta: queryOf(u).get('next_token') ? {} : { next_token: 'b26v89c19zqg8o3fo7' } } })]] });
    let r = await search(s, 'q=' + encodeURIComponent('#Wolf fox') + '&source=de&limit=50&adult=1');
    assert.equal(r.status, 200, JSON.stringify(r.body));
    const q = queryOf(s.calls[0].url);
    assert.deepEqual([q.get('query'), q.get('max_results'), q.get('next_token')], ['(#fox OR #wolf) has:media -is:retweet lang:de', '25', null]);
    assert.ok(q.get('media.fields').includes('variants') && q.get('tweet.fields').includes('possibly_sensitive') && q.get('tweet.fields').includes('entities'));
    assert.equal(s.calls[0].opt.headers.Authorization, 'Bearer XB');
    assert.deepEqual([r.body.items.length, r.body.cursor], [2, 'b26v89c19zqg8o3fo7']);
    const it = r.body.items[0];
    assert.deepEqual([it.nsfw, it.tags, it.media.map(m => m.type), it.url], [true, ['fox'], ['video', 'image'], 'https://x.com/Artist_1/status/1000000000000000001']);
    assert.deepEqual((await s.get('/v1/status')).body.providers.find(p => p.id === 'x').budget, { used: 2, limit: 100 });   // 25 reserviert, 2 geliefert → 2 verbucht
    // gleiche Liste anders geschrieben/sortiert → gleicher Eintrag, kein Abruf, kein Budget
    r = await search(s, 'q=' + encodeURIComponent('fox #wolf') + '&source=de&limit=25&adult=1', KEYS.bot);
    assert.deepEqual([r.status, r.body.cache.hit, s.calls.length], [200, true, 1]);
    assert.equal((await s.get('/v1/status')).body.providers.find(p => p.id === 'x').budget.used, 2);
    // ohne adult: 18+ heraus
    r = await search(s, 'q=fox+wolf&source=de');
    assert.deepEqual([r.body.items.map(i => i.id), r.body.adult_filtered], [['1000000000000000002'], 1]);
    // nächste Seite
    r = await search(s, 'q=fox+wolf&source=de&adult=1&cursor=b26v89c19zqg8o3fo7');
    assert.equal(queryOf(s.calls.at(-1).url).get('next_token'), 'b26v89c19zqg8o3fo7');
    assert.equal(r.body.cursor, '');
    // ungültig: kein Abruf, kein Budget
    const n = s.calls.length;
    for (const qs of ['q=a-b', 'q=fox&source=deutsch', 'q=' + 'x'.repeat(701), 'q=fox&cursor=' + encodeURIComponent('a b')]) assert.equal((await search(s, qs)).status, 400, qs);
    assert.equal(s.calls.length, n);
    // TTL 30 min
    s.clock.t += 31 * 60000; await search(s, 'q=fox+wolf&source=de&adult=1'); assert.equal(s.calls.length, n + 1);
});

test('X-Hashtags: Tagesbudget wird auch bei gleichzeitigen Anfragen nie überschritten; Fehler buchen nichts', async () => {
    let inflight = 0, maxIn = 0;
    const s = mk({ env: Object.assign({}, ENV, { SOCIALAPI_X_DAILY_READS: '60' }), routes: [[/api\.x\.com\/2\/tweets\/search\/recent\?/, async u => {
        inflight++; maxIn = Math.max(maxIn, inflight); await new Promise(r => setTimeout(r, 5)); inflight--;
        if (queryOf(u).get('query').startsWith('#kaputt')) return { status: 500, json: {} };
        return { json: { data: Array.from({ length: 25 }, (_, i) => tw(String(2000000000000000000n + BigInt(i)))), includes: INC, meta: {} } };
    }]] });
    const tags = ['aa', 'bb', 'cc', 'dd', 'ee', 'ff'];
    const rs = await Promise.all(tags.map(t => search(s, 'q=' + t + '&adult=1')));
    const okN = rs.filter(r => r.status === 200).length;
    assert.equal(okN, 2);   // 60 / 25 = 2 volle Seiten
    assert.ok(rs.filter(r => r.status === 429).every(r => r.body.error.code === 'budget_exhausted'));
    assert.equal(s.calls.length, 2);   // abgelehnte Anfragen erreichen X nie
    const b = (await s.get('/v1/status')).body.providers.find(p => p.id === 'x').budget;
    assert.ok(b.used <= b.limit && b.used === 50, JSON.stringify(b));
    assert.ok(maxIn >= 1);
    // Fehler bei X: Reservierung zurück
    const s2 = mk({ env: Object.assign({}, ENV, { SOCIALAPI_X_DAILY_READS: '30' }), routes: [[/api\.x\.com\/2\/tweets\/search\/recent\?/, { status: 500, json: {} }]] });
    assert.notEqual((await search(s2, 'q=kaputt&adult=1')).status, 200);
    assert.equal((await s2.get('/v1/status')).body.providers.find(p => p.id === 'x').budget.used, 0);
});

test('X: Freigabe (Vorgabe besitzerin, alle, aus), ohne Token/Budget aus; mehrere Worker teilen das Budget fest auf', async () => {
    const r = [];
    for (const [mode, key, want] of [['', KEYS.web, 403], ['', KEYS.owner, 200], ['besitzerin', KEYS.bot, 403], ['alle', KEYS.bot, 200], ['aus', KEYS.owner, 503]]) {
        const s = mk({ env: { X_BEARER_TOKEN: 'XB', SOCIALAPI_X_DAILY_READS: '50', SOCIALAPI_X: mode }, routes: [[/api\.x\.com\//, { json: { data: [], meta: {} } }]] });
        const res = await search(s, 'q=fox', key);
        r.push([mode, res.status, s.calls.length]);
        assert.equal(res.status, want, mode + ' ' + JSON.stringify(res.body));
        if (want !== 200) assert.equal(s.calls.length, 0);
    }
    const st = (await mk({ env: { X_BEARER_TOKEN: 'XB' } }).get('/v1/providers')).body.providers.find(p => p.id === 'x');
    assert.deepEqual([st.enabled, st.access], [true, 'besitzerin']);
    assert.equal((await mk({ env: { X_BEARER_TOKEN: 'XB', SOCIALAPI_X_DAILY_READS: '0' } }).get('/v1/providers')).body.providers.find(p => p.id === 'x').enabled, false);
    assert.equal((await mk({ env: { SOCIALAPI_X: 'alle' } }).get('/v1/providers')).body.providers.find(p => p.id === 'x').enabled, false);
    const c = load({ X_BEARER_TOKEN: 'XB', SOCIALAPI_X_DAILY_READS: '100', SOCIALAPI_WORKERS: '3', SOCIALAPI_WORKER_SLOT: '2' });
    let stored = {};
    const kv = { async get(k) { return stored[k] ?? null; }, async set(k, v) { stored[k] = v; } };
    const p = X({ cfg: c, kv, now: () => Date.UTC(2026, 11, 5), http: async () => ({ data: { data: [], meta: {} } }) });
    assert.deepEqual(await p.budget(), { used: 0, limit: 33, workers: 3, total: 100 });
    await p.search('fox', { type: 'hashtags', limit: 25 });
    assert.deepEqual(Object.keys(stored), ['x-reads|2026-12-05|w2']);
});
