// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Schnittstelle: Schlüssel, Rechte, 18+ und Not-Aus, Grauzone, Zwischenspeicher, Fehlerformat, Protokoll. Außenwelt nachgebildet. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'); const os = require('os'); const path = require('path'); const http = require('http');
const { mk, KEYS, ENV } = require('./helpers');
const { load } = require('../lib/config');
const { createServer } = require('../app');

const REDDIT = { REDDIT_CLIENT_ID: 'id', REDDIT_CLIENT_SECRET: 'RSECRET-xyz' };
const t3 = (id, extra = {}) => ({ kind: 't3', data: Object.assign({ id, name: 't3_' + id, title: 'Titel ' + id, author: 'anna', author_fullname: 't2_a', permalink: '/r/VRChat/comments/' + id + '/t/', subreddit: 'VRChat', selftext: 'Text', score: 5, num_comments: 2, created_utc: 1796385600, over_18: false, is_self: true }, extra) });
const redditRoutes = (children, hits = { n: 0 }) => [
    ['https://www.reddit.com/api/v1/access_token', { json: { access_token: 'TOKEN-abc', expires_in: 3600 } }],
    [/^https:\/\/oauth\.reddit\.com\/r\/VRChat\/new/i, () => { hits.n++; return typeof children === 'function' ? children() : { json: { data: { children, after: 't3_zzz' } } }; }],
];
const RSS = '<rss version="2.0"><channel><title>r/x</title><item><title>A</title><link>https://www.reddit.com/r/VRChat/comments/abc123/a/</link></item>'
    + '<item><title>Fremd</title><link>https://evil.example/r/VRChat/comments/zzz/</link></item></channel></rss>';

test('ohne oder mit falschem Schlüssel: 401, nichts wird abgerufen', async () => {
    const s = mk({ env: REDDIT, routes: redditRoutes([t3('a1')]) });
    for (const key of ['', 'falsch-' + 'x'.repeat(40), 'kurz']) { const r = await s.get('/v1/reddit/feed/VRChat', key); assert.equal(r.status, 401); assert.equal(r.body.error.code, 'unauthorized'); }
    assert.equal((await s.get('/v1/status', '')).status, 401);
    assert.equal(s.calls.length, 0);
    const h = await s.get('/health', ''); assert.equal(h.status, 200); assert.deepEqual(Object.keys(h.body), ['ok', 'service']);
});
test('Feed: einheitliche Antwort, zweiter Abruf kommt aus dem Zwischenspeicher', async () => {
    const hits = { n: 0 }, s = mk({ env: REDDIT, routes: redditRoutes([t3('a1'), t3('a2')], hits) });
    const r = await s.get('/v1/reddit/feed/vrchat?limit=10');
    assert.equal(r.status, 200);
    assert.deepEqual([r.body.ok, r.body.provider, r.body.type, r.body.source, r.body.mode, r.body.items.length, r.body.cursor, r.body.cache.hit], [true, 'reddit', 'feed', 'vrchat', 'api', 2, 't3_zzz', false]);
    assert.equal(r.headers['Cache-Control'], 'no-store');
    const r2 = await s.get('/v1/reddit/feed/VRChat?limit=10', KEYS.bot);
    assert.equal(r2.body.cache.hit, true); assert.equal(hits.n, 1);
    s.clock.t += 601000; await s.get('/v1/reddit/feed/vrchat?limit=10'); assert.equal(hits.n, 2);   // nach 10 Minuten neu
});
test('18+: ohne adult=1 gefiltert; adult=1 nur mit Recht; Not-Aus stoppt alles 18+', async () => {
    const s = mk({ env: REDDIT, routes: [...redditRoutes([t3('a1'), t3('n1', { over_18: true })]),
        [/api\/info\?.*t3_n1/, { json: { data: { children: [t3('n1', { over_18: true })] } } }]] });
    let r = await s.get('/v1/reddit/feed/vrchat');
    assert.deepEqual([r.body.items.map(i => i.id), r.body.adult_filtered], [['a1'], 1]);
    r = await s.get('/v1/reddit/feed/vrchat?adult=1', KEYS.plain); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'adult_scope');
    r = await s.get('/v1/reddit/feed/vrchat?adult=1', KEYS.bot); assert.deepEqual(r.body.items.map(i => i.id), ['a1', 'n1']);
    r = await s.get('/v1/reddit/feed/vrchat', KEYS.plain); assert.deepEqual(r.body.items.map(i => i.id), ['a1']);   // derselbe Eintrag, aber gefiltert
    r = await s.get('/v1/reddit/post/n1'); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'adult_required');
    r = await s.get('/v1/reddit/post/n1?adult=1'); assert.equal(r.body.item.nsfw, true);
    r = await s.post('/v1/admin/panic', { on: true }, KEYS.bot); assert.equal(r.status, 403);                      // Bot darf den Not-Aus nicht setzen/aufheben
    r = await s.post('/v1/admin/panic', { on: true }, KEYS.web); assert.deepEqual(r.body, { ok: true, adult: false });
    r = await s.get('/v1/reddit/feed/vrchat?adult=1', KEYS.bot); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'adult_paused');
    r = await s.get('/v1/reddit/post/n1?adult=1', KEYS.owner); assert.equal(r.body.error.code, 'adult_paused');
    r = await s.get('/v1/reddit/feed/vrchat'); assert.deepEqual(r.body.items.map(i => i.id), ['a1']);               // jugendfrei geht weiter
    assert.equal((await s.get('/v1/status')).body.panic, true);
    await s.post('/v1/admin/panic', { on: false }, KEYS.web);
    assert.equal((await s.get('/v1/reddit/feed/vrchat?adult=1', KEYS.bot)).status, 200);
    const off = mk({ env: Object.assign({ SOCIALAPI_ADULT: '0' }, REDDIT), routes: redditRoutes([t3('n1', { over_18: true })]) });
    assert.equal((await off.get('/v1/reddit/feed/vrchat?adult=1')).body.error.code, 'adult_paused');
});
test('Not-Aus überlebt Neustart; unlesbare Datei ⇒ im Zweifel aus', async () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'gnsa-'));
    const a = mk({ env: REDDIT, dir, routes: redditRoutes([t3('n1', { over_18: true })]) });
    await a.post('/v1/admin/panic', { on: true }, KEYS.web); a.cache.close();
    const b = mk({ env: REDDIT, dir, routes: redditRoutes([t3('n1', { over_18: true })]) });
    assert.equal((await b.get('/v1/reddit/feed/vrchat?adult=1')).body.error.code, 'adult_paused');
    fs.writeFileSync(path.join(dir, 'panic.json'), '{kaputt'); b.clock.t += 5000;
    assert.equal((await b.get('/v1/reddit/feed/vrchat?adult=1')).body.error.code, 'adult_paused');
    b.cache.close(); fs.rmSync(dir, { recursive: true, force: true });
});
test('Grauzone: Open RSS nur mit Recht „grauzone“; „alle“ gibt es nicht (fällt auf besitzerin), „aus“ = aus', async () => {
    const routes = [['https://openrss.org/feed/www.reddit.com/r/', { text: RSS }]];
    let s = mk({ routes });
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain]) { const r = await s.get('/v1/reddit/feed/vrchat', k); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'grauzone_only'); }
    assert.equal(s.calls.length, 0);                                                    // ohne Recht kein einziger Abruf
    let r = await s.get('/v1/reddit/feed/vrchat', KEYS.owner);
    assert.deepEqual([r.status, r.body.mode, r.body.items.length, r.body.items[0].id, r.body.items[0].nsfw], [200, 'openrss', 1, 'abc123', false]);
    r = await s.get('/v1/reddit/feed/vrchat', KEYS.web); assert.equal(r.status, 403);   // auch nicht aus dem Zwischenspeicher der Besitzerin
    r = await s.get('/v1/reddit/feed/unbekannt', KEYS.owner); assert.deepEqual([r.body.items.length, r.body.adult_filtered], [0, 1]);   // kein Kennzeichen ⇒ gilt als 18+
    r = await s.get('/v1/reddit/feed/unbekannt?adult=1', KEYS.owner); assert.equal(r.body.items[0].nsfw, true);
    r = await s.get('/v1/reddit/feed/vrchat?sort=hot', KEYS.owner); assert.equal(r.status, 501);
    r = await s.get('/v1/reddit/post/abc123', KEYS.owner); assert.equal(r.body.error.code, 'not_supported');
    assert.equal((await s.get('/v1/providers', KEYS.plain)).body.providers.find(p => p.id === 'reddit').verdict, 'grauzone');
    s = mk({ env: { SOCIALAPI_REDDIT_OPENRSS: 'alle', OPENRSS_TOKEN: 'ORTOKEN' }, routes });
    r = await s.get('/v1/reddit/feed/vrchat', KEYS.plain); assert.equal(r.status, 403); assert.equal(s.calls.length, 0);   // „alle“ ist kein Modus mehr
    r = await s.get('/v1/reddit/feed/vrchat', KEYS.owner); assert.equal(r.status, 200);
    assert.ok(s.calls[0].url.endsWith('?token=ORTOKEN'));
    s = mk({ env: { SOCIALAPI_REDDIT_OPENRSS: 'aus' }, routes });
    r = await s.get('/v1/reddit/feed/vrchat', KEYS.owner); assert.equal(r.status, 503); assert.equal(r.body.error.code, 'provider_not_configured');
    s = mk({ env: { SOCIALAPI_GREY_PIXIV: '1', PIXIV_PHPSESSID: '123_' + 'a'.repeat(32) }, routes: [[/\/ajax\/user\/123\/profile\/all/, { json: { error: false, body: { illusts: {}, manga: {} } } }]] });
    assert.equal((await s.get('/v1/pixiv/feed/123', KEYS.web)).body.error.code, 'grauzone_only');
    assert.equal((await s.get('/v1/pixiv/feed/123', KEYS.owner)).status, 200);
    assert.equal((await mk({ env: { SOCIALAPI_GREY_PIXIV: '1' } }).get('/v1/pixiv/feed/123', KEYS.owner)).status, 503);   // ohne Login aus
    assert.equal((await mk().get('/v1/pixiv/feed/123', KEYS.owner)).status, 503);        // ohne Schalter ganz aus
});
test('Plattform fällt aus: letzter Stand wird geliefert (stale), danach Fehler; 404/410 werden kurz gemerkt', async () => {
    let mode = 'ok'; const hits = { n: 0 };
    const s = mk({ env: REDDIT, routes: [...redditRoutes(() => (mode === 'ok' ? { json: { data: { children: [t3('a1')] } } } : { status: 500 }), hits),
        [/api\/info\?.*t3_weg/, () => ({ json: { data: { children: mode === 'da' ? [t3('weg')] : [t3('weg', { removed_by_category: 'moderator' })] } } })],
        [/api\/info/, { json: { data: { children: [] } } }]] });
    await s.get('/v1/reddit/feed/vrchat'); mode = 'kaputt'; s.clock.t += 700000;
    let r = await s.get('/v1/reddit/feed/vrchat');
    assert.deepEqual([r.status, r.body.cache.stale, r.body.cache.reason, r.body.items.length], [200, true, 'upstream_error', 1]);
    s.clock.t += 7 * 3600000; r = await s.get('/v1/reddit/feed/vrchat'); assert.equal(r.status, 502);               // Nachlauf (6 h) vorbei
    mode = 'da'; r = await s.get('/v1/reddit/post/weg'); assert.equal(r.status, 200);
    mode = 'entfernt'; s.clock.t += 601000;
    r = await s.get('/v1/reddit/post/weg'); assert.deepEqual([r.status, r.body.error.code], [410, 'gone']);          // entfernt → nie der alte Stand
    const before = s.calls.length; r = await s.get('/v1/reddit/post/weg'); assert.equal(r.status, 410); assert.equal(s.calls.length, before);   // gemerkt
    r = await s.get('/v1/reddit/post/gibtsnicht'); assert.equal(r.status, 404);
});
test('gleichzeitige gleiche Anfragen lösen nur einen Abruf aus', async () => {
    const hits = { n: 0 }, s = mk({ env: REDDIT, routes: redditRoutes(async () => { await new Promise(r => setTimeout(r, 20)); return { json: { data: { children: [t3('a1')] } } }; }, hits) });
    const rs = await Promise.all([1, 2, 3, 4].map(() => s.get('/v1/reddit/feed/vrchat')));
    assert.ok(rs.every(r => r.status === 200)); assert.equal(hits.n, 1);
});
test('Eingaben werden geprüft, bevor irgendetwas abgerufen wird', async () => {
    const s = mk({ env: REDDIT, routes: redditRoutes([t3('a1')]) });
    for (const p of ['/v1/reddit/feed/a', '/v1/reddit/feed/' + encodeURIComponent('../../x'), '/v1/reddit/feed/vrchat?limit=abc', '/v1/reddit/feed/vrchat?sort=boese', '/v1/reddit/post/' + encodeURIComponent('a b'),
        '/v1/reddit/search', '/v1/reddit/search?q=' + 'x'.repeat(101), '/v1/reddit/search?q=a&type=alles', '/v1/reddit/feed/vrchat?cursor=' + 'c'.repeat(201), '/v1/reddit/feed/%E0%A4%A', '/v1/reddit/feed']) {
        const r = await s.get(p); assert.equal(r.status, 400, p); assert.equal(r.body.ok, false);
    }
    assert.equal((await s.get('/v1/gibtsnicht/feed/x')).body.error.code, 'unknown_provider');
    assert.equal((await s.get('/v1/reddit/alles/x')).status, 404);
    assert.equal((await s.get('/v2/reddit/feed/x')).status, 404);
    assert.equal((await s.post('/v1/reddit/feed/vrchat', {}, KEYS.web)).status, 405);
    assert.equal(s.calls.length, 0);
    const r = await s.get('/v1/reddit/feed/vrchat?limit=9999'); assert.equal(r.status, 200); assert.ok(s.calls.some(c => /limit=50/.test(c.url)));   // gedeckelt
});
test('Bremse je Aufrufer: 429 mit Retry-After, andere Aufrufer nicht betroffen', async () => {
    const s = mk({ env: Object.assign({ SOCIALAPI_CLIENT_PER_MIN: '10' }, REDDIT), routes: redditRoutes([t3('a1')]) });
    for (let i = 0; i < 10; i++) assert.equal((await s.get('/v1/reddit/feed/vrchat')).status, 200);
    const r = await s.get('/v1/reddit/feed/vrchat'); assert.equal(r.status, 429); assert.equal(r.body.error.code, 'rate_limited'); assert.ok(Number(r.headers['Retry-After']) > 0);
    assert.equal((await s.get('/v1/reddit/feed/vrchat', KEYS.bot)).status, 200);
    s.clock.t += 60000; assert.equal((await s.get('/v1/reddit/feed/vrchat')).status, 200);
});
test('Zwischenspeicher leeren: nur mit Recht „admin“, gezielt je Quelle', async () => {
    const hits = { n: 0 }, s = mk({ env: REDDIT, routes: redditRoutes([t3('a1')], hits) });
    await s.get('/v1/reddit/feed/vrchat');
    assert.equal((await s.post('/v1/admin/invalidate', { provider: 'reddit' }, KEYS.web)).status, 403);
    assert.equal((await s.post('/v1/admin/invalidate', { provider: 'reddit', type: 'feed', source: 'anderes' })).body.removed, 0);
    assert.equal((await s.post('/v1/admin/invalidate', { provider: 'reddit', source: 'VRChat' })).body.removed, 1);
    await s.get('/v1/reddit/feed/vrchat'); assert.equal(hits.n, 2);
    assert.equal((await s.post('/v1/admin/invalidate', { provider: 'reddit' })).body.removed, 1);
    assert.equal((await s.post('/v1/admin/invalidate', { provider: 'nix' })).status, 404);
    assert.equal((await s.post('/v1/admin/invalidate', '{"kaputt', KEYS.owner)).status, 400);
});
test('nichts Geheimes in Antworten, Status oder Protokoll; Protokoll ohne Suchtext', async () => {
    const s = mk({ env: Object.assign({ YOUTUBE_API_KEY: 'YTKEY-geheim', X_BEARER_TOKEN: 'XBEARER-geheim', SOCIALAPI_MASTODON_TOKEN: 'MTOKEN-geheim', SOCIALAPI_GHOSTPICTURES_TOKEN: 'GPTOKEN-geheim', OPENRSS_TOKEN: 'ORTOKEN-geheim' }, REDDIT),
        routes: [...redditRoutes([t3('a1')]), [/oauth\.reddit\.com\/search/, { json: { data: { children: [t3('a1')] } } }], ['https://www.googleapis.com/', { status: 403, json: { error: { errors: [{ reason: 'forbidden' }], message: 'key YTKEY-geheim' } } }]] });
    const out = [await s.get('/v1/reddit/feed/vrchat'), await s.get('/v1/reddit/search?q=' + encodeURIComponent('sehr privater suchtext')), await s.get('/v1/youtube/post/dQw4w9WgXcQ'),
        await s.get('/v1/status'), await s.get('/v1/providers'), await s.get('/v1/x/feed/' + encodeURIComponent('a b'))];
    const all = JSON.stringify(out) + JSON.stringify(s.logs);
    for (const secret of ['RSECRET', 'TOKEN-abc', 'YTKEY', 'XBEARER', 'MTOKEN', 'GPTOKEN', 'ORTOKEN', KEYS.web, 'privater suchtext', ENV.SOCIALAPI_CLIENT_WEB.split(':')[1]]) assert.ok(!all.includes(secret), secret);
    const line = s.logs.find(l => l.event === 'request' && l.type === 'search');
    assert.deepEqual(Object.keys(line).sort(), ['client', 'event', 'hit', 'level', 'ms', 'provider', 'stale', 'status', 'type']);
    const st = out[3].body;
    assert.deepEqual(st.providers.map(p => p.id), ['reddit', 'reddit-direkt', 'reddit-app', 'redditapis', 'arcticshift', 'bluesky', 'mastodon', 'ghostsocials', 'ghostpictures', 'youtube', 'x', 'pixiv', 'redgifs', 'fxtwitter', 'nitter']);
    assert.equal(st.providers.find(p => p.id === 'x').budget.limit, 200);
    assert.ok(st.errors.length >= 1 && st.cache.backend === 'memory');
});
test('echter HTTP-Server auf 127.0.0.1: Kopfzeilen, 401, zu großer Körper', async () => {
    const cfg = load(ENV), { server } = createServer(cfg, { log: () => {} });
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    const port = server.address().port;
    const req = (method, p, headers = {}, body) => new Promise((resolve, reject) => { const q = http.request({ host: '127.0.0.1', port, path: p, method, headers }, res => { let d = ''; res.on('data', c => d += c); res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: d })); }); q.on('error', reject); q.end(body); });
    let r = await req('GET', '/health'); assert.equal(r.status, 200); assert.equal(r.headers['x-content-type-options'], 'nosniff'); assert.equal(JSON.parse(r.body).ok, true);
    r = await req('GET', '/v1/status'); assert.equal(r.status, 401);
    r = await req('GET', '/v1/providers', { Authorization: 'Bearer ' + KEYS.plain }); assert.equal(JSON.parse(r.body).providers.length, 15);
    await assert.rejects(req('POST', '/v1/admin/panic', { Authorization: 'Bearer ' + KEYS.web }, 'x'.repeat(10000)));   // Verbindung wird getrennt
    await new Promise(r2 => server.close(r2));
});
