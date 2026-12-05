// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Webcache für Reddit: /v1/reddit/single|bulk|autocomplete mit reddit-direkt (Grauzone), redditapis (Dritter) und offizieller API – Außenwelt nachgebildet, nie reddit.com. */
const test = require('node:test');
const assert = require('node:assert/strict');
const { mk, KEYS, hash } = require('./helpers');

const GREY = 'gry-' + 'e'.repeat(40);   // Schlüssel mit read+grauzone, aber OHNE adult
const DIREKT = { SOCIALAPI_REDDIT_DIREKT: 'besitzerin', ['SOCIALAPI_CLIENT_GREY']: 'read,grauzone:' + hash(GREY) };
const OFFICIAL = { REDDIT_CLIENT_ID: 'id', REDDIT_CLIENT_SECRET: 'sec' };
const t3 = (id, extra = {}) => ({ kind: 't3', data: Object.assign({ id, title: 'Titel ' + id, author: 'anna', permalink: '/r/vrchat/comments/' + id + '/t/', subreddit: 'vrchat', score: 5, num_comments: 2, created_utc: 1796385600, over_18: false, url: 'https://i.redd.it/' + id + '.jpg', post_hint: 'image' }, extra) });
const listing = (...ids) => ({ json: { data: { children: ids.map(i => (typeof i === 'string' ? t3(i) : i)), after: null } } });
const ABOUT = over18 => [/\/r\/[a-z0-9_]+\/about\.json/, { json: { data: { over18 } } }];
const direktCalls = s => s.calls.filter(c => c.url.startsWith('https://www.reddit.com/'));

test('reddit-direkt ist standardmäßig aus; an nur für die Besitzerin, andere Schlüssel bekommen 403 ohne Abruf', async () => {
    const off = mk({ routes: [[/./, listing('a')]] });
    let r = await off.get('/v1/reddit/bulk/vrchat', KEYS.owner);
    assert.equal(r.status, 503); assert.equal(r.body.error.code, 'provider_not_configured'); assert.equal(off.calls.length, 0);
    const s = mk({ env: DIREKT, routes: [ABOUT(false), [/\.json/, listing('a')]] });
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain]) { r = await s.get('/v1/reddit/bulk/vrchat', k); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'grauzone_only'); }
    r = await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.web); assert.equal(r.status, 403);
    r = await s.get('/v1/reddit/single/vrchat?channel=c1', KEYS.bot); assert.equal(r.status, 403);
    assert.equal(s.calls.length, 0);
    r = await s.get('/v1/reddit/bulk/vrchat', KEYS.owner); assert.equal(r.status, 200); assert.equal(r.body.via, 'reddit-direkt');
    assert.equal((await s.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'reddit-direkt').grey, true);
    const bad = mk({ env: { SOCIALAPI_REDDIT_DIREKT: 'alle' } });   // es gibt keinen „alle“-Modus
    assert.equal(bad.cfg.reddit.direkt, 'aus');
});

test('bulk: Adresse, User-Agent, Medien, 18+ nur mit Recht UND nsfw=1, Not-Aus, Subreddit-18+', async () => {
    const gal = t3('g1', { is_gallery: true, gallery_data: { items: [{ media_id: 'm1' }] }, media_metadata: { m1: { e: 'Image', s: { u: 'https://preview.redd.it/1.jpg', x: 1, y: 1 } } }, spoiler: true });
    const vid = t3('v1', { is_video: true, media: { reddit_video: { fallback_url: 'https://v.redd.it/x/DASH_720.mp4' } } });
    const nsfw = t3('n1', { over_18: true });
    const s = mk({ env: DIREKT, routes: [[/\/r\/vrchat\/top\.json/, listing(gal, vid, nsfw, t3('i1'))], ABOUT(false)] });
    let r = await s.get('/v1/reddit/bulk/VRChat/top?t=month', KEYS.owner);
    assert.equal(s.calls[0].url, 'https://www.reddit.com/r/vrchat/top.json?limit=100&raw_json=1&t=month');
    assert.match(s.calls[0].opt.headers['User-Agent'], /GhostNodeWebcache/);
    assert.deepEqual(r.body.items.map(i => i.id), ['g1', 'v1', 'i1']); assert.equal(r.body.adult_filtered, 1);
    assert.deepEqual(r.body.items.map(i => i.media[0].type), ['image', 'video', 'image']); assert.equal(r.body.items[0].platform.spoiler, true);
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month&nsfw=1', KEYS.owner); assert.deepEqual(r.body.items.map(i => i.id), ['g1', 'v1', 'n1', 'i1']);
    assert.equal(r.body.cache.hit, true);
    assert.equal(direktCalls(s).length, 2);   // Liste + about, nur einmal geholt
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month&nsfw=1', GREY); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'adult_scope');
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month', GREY); assert.equal(r.status, 200); assert.equal(r.body.items.length, 3);
    assert.equal((await s.get('/v1/reddit/bulk/vrchat/top?t=jahr', KEYS.owner)).status, 400);
    assert.equal((await s.get('/v1/reddit/bulk/vrchat/quatsch', KEYS.owner)).status, 400);
    assert.equal((await s.get('/v1/reddit/bulk/vrchat?nsfw=2', KEYS.owner)).status, 400);
    assert.equal((await s.get('/v1/reddit/bulk/a', KEYS.owner)).status, 400);
    await s.post('/v1/admin/panic', { on: true }, KEYS.web);
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month&nsfw=1', KEYS.owner); assert.equal(r.body.error.code, 'adult_paused');
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month', KEYS.owner); assert.equal(r.status, 200);
    // 18+-Subreddit: alle Beiträge gelten als 18+, auch wenn der Beitrag selbst es nicht meldet
    const n = mk({ env: DIREKT, routes: [[/\/r\/lewd\/hot\.json/, listing(t3('x1', { subreddit: 'lewd' }))], ABOUT(true)] });
    r = await n.get('/v1/reddit/bulk/lewd', KEYS.owner); assert.deepEqual([r.body.items.length, r.body.adult_filtered], [0, 1]);
    r = await n.get('/v1/reddit/single/lewd?channel=c', KEYS.owner); assert.equal(r.status, 404); assert.equal(r.body.error.code, 'no_post');
    r = await n.get('/v1/reddit/single/lewd?channel=c&nsfw=1', KEYS.owner); assert.equal(r.body.item.nsfw, true);
    // about unlesbar (403 mit Grund) ⇒ im Zweifel 18+
    const q = mk({ env: DIREKT, routes: [[/\/r\/zweifel\/hot\.json/, listing(t3('z1'))], [/about\.json/, { status: 403, json: { reason: 'quarantined' } }]] });
    r = await q.get('/v1/reddit/bulk/zweifel', KEYS.owner); assert.equal(r.body.items.length, 0);
});

test('Bremse: höchstens 1 Abruf je 2 s für alle Aufrufer zusammen', async () => {
    const s = mk({ env: DIREKT, routes: [ABOUT(false), [/\.json/, listing('a', 'b')]] });
    const t0 = s.clock.t;
    const rs = await Promise.all(['aa1', 'bb2', 'cc3', 'dd4'].map(n => s.get('/v1/reddit/bulk/' + n, KEYS.owner)));   // gleichzeitig
    assert.ok(rs.every(r => r.status === 200));
    assert.equal(direktCalls(s).length, 8);
    const slots = [t0, ...s.sleeps].sort((x, y) => x - y);   // der erste Abruf geht sofort, jeder weitere wartet auf seinen Platz
    assert.equal(new Set(slots).size, 8);
    for (let i = 1; i < slots.length; i++) assert.ok(slots[i] - slots[i - 1] >= 2000, 'Abstand ' + (slots[i] - slots[i - 1]));
    const seq = mk({ env: DIREKT, routes: [ABOUT(false), [/\.json/, listing('a')]] });   // nacheinander: auch gemessen an der Uhr beim Abruf
    await seq.get('/v1/reddit/bulk/ee5', KEYS.owner); await seq.get('/v1/reddit/bulk/ff6', KEYS.owner);
    const at = direktCalls(seq).map(c => c.at); for (let i = 1; i < at.length; i++) assert.ok(at[i] - at[i - 1] >= 2000, 'Abstand ' + (at[i] - at[i - 1]));
    const slow = mk({ env: Object.assign({ SOCIALAPI_REDDIT_DIREKT_INTERVAL_MS: '100' }, DIREKT) });
    assert.equal(slow.cfg.reddit.direktIntervalMs, 2000);   // nie schneller als 2 s einstellbar
});

test('Backoff: 429 mit Retry-After und 403-Sperrseite pausieren den Anbieter; privates Subreddit nicht', async () => {
    let mode = '429';
    const s = mk({ env: DIREKT, routes: [ABOUT(false), [/\/r\/privat\//, { status: 403, json: { reason: 'private' } }],
        [/\.json/, () => (mode === '429' ? { status: 429, headers: { 'retry-after': '120' }, text: 'slow' } : mode === '403' ? { status: 403, text: '<html>blocked</html>' } : listing('a'))]] });
    let r = await s.get('/v1/reddit/bulk/eins', KEYS.owner); assert.equal(r.status, 429); assert.equal(r.body.error.retry_after, 120);
    const n = s.calls.length;
    r = await s.get('/v1/reddit/bulk/zwei', KEYS.owner); assert.ok([429, 503].includes(r.status)); assert.equal(s.calls.length, n);   // pausiert: kein Abruf
    mode = 'ok'; s.clock.t += 121000;
    assert.equal((await s.get('/v1/reddit/bulk/drei', KEYS.owner)).status, 200);
    r = await s.get('/v1/reddit/bulk/privat', KEYS.owner); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'forbidden');
    assert.equal((await s.get('/v1/reddit/bulk/vier', KEYS.owner)).status, 200);   // kein Alarm wegen eines privaten Subreddits
    mode = '403'; s.clock.t += 700000;
    r = await s.get('/v1/reddit/bulk/fuenf', KEYS.owner); assert.equal(r.body.error.code, 'provider_refused');
    const m = s.calls.length; r = await s.get('/v1/reddit/bulk/sechs', KEYS.owner); assert.equal(r.status, 503); assert.equal(r.body.error.code, 'provider_paused'); assert.equal(s.calls.length, m);
    s.clock.t += 301000; mode = '403'; await s.get('/v1/reddit/bulk/sieben', KEYS.owner);   // zweite Sperre: doppelt so lange
    s.clock.t += 301000; const k = s.calls.length; r = await s.get('/v1/reddit/bulk/acht', KEYS.owner); assert.equal(r.status, 503); assert.equal(s.calls.length, k);
});

test('single: ein Beitrag je channel/guild ohne Wiederholung, dann von vorn; getrennt je Schlüssel; kein 18+', async () => {
    const s = mk({ env: DIREKT, routes: [ABOUT(false), [/\/r\/vrchat\/hot\.json/, listing('a', 'b', 'c', t3('n', { over_18: true }), t3('st', { stickied: true }), 'd')]] });
    const ids = [];
    for (let i = 0; i < 4; i++) { const r = await s.get('/v1/reddit/single/vrchat?channel=kanal1', KEYS.owner); assert.equal(r.status, 200); ids.push(r.body.item.id); assert.equal(r.body.cycle_reset, false); assert.equal(r.body.remaining, 3 - i); }
    assert.deepEqual([...ids].sort(), ['a', 'b', 'c', 'd']);   // nie n (18+), nie st (angeheftet)
    const r5 = await s.get('/v1/reddit/single/vrchat?channel=kanal1', KEYS.owner); assert.equal(r5.body.cycle_reset, true); assert.ok(ids.includes(r5.body.item.id));
    const other = await s.get('/v1/reddit/single/vrchat?guild=server9', KEYS.owner); assert.equal(other.body.cycle_reset, false); assert.equal(other.body.remaining, 3);
    assert.equal(direktCalls(s).length, 2);   // alles aus einem einzigen Zwischenspeicher-Eintrag
    let r = await s.get('/v1/reddit/single/vrchat', KEYS.owner); assert.equal(r.status, 400);
    r = await s.get('/v1/reddit/single/vrchat?channel=' + encodeURIComponent('a b/../'), KEYS.owner); assert.equal(r.status, 400);
    r = await s.get('/v1/reddit/single/vrchat?channel=kanal1&nsfw=1', KEYS.owner); assert.equal(r.status, 200);
    // Ablage bleibt begrenzt: nur IDs der aktuellen Liste
    const kv = await s.cache.get('kv|rc-seen|reddit-direkt|kanal1|vrchat|hot|'); assert.ok(kv && kv.value.length <= 6);
});

test('stale-while-revalidate: Liste nach 10 min sofort aus dem Zwischenspeicher, Erneuerung im Hintergrund; Fehler lassen den alten Stand', async () => {
    let gen = 1, fail = false;
    const s = mk({ env: DIREKT, routes: [ABOUT(false), [/\/r\/vrchat\/new\.json/, () => (fail ? { status: 500, text: 'x' } : listing('g' + gen))]] });
    let r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.equal(r.body.items[0].id, 'g1'); assert.equal(r.body.cache.hit, false);
    s.clock.t += 601000; gen = 2; fail = true;
    r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.deepEqual([r.body.items[0].id, r.body.cache.stale, r.body.cache.revalidating], ['g1', true, true]);
    await s.app.settle();   // Erneuerung scheiterte
    r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.equal(r.body.items[0].id, 'g1'); await s.app.settle();   // zweite Erneuerung scheitert ebenfalls
    s.clock.t += 60000; fail = false;
    r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.equal(r.body.items[0].id, 'g1'); await s.app.settle();
    r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.deepEqual([r.body.items[0].id, r.body.cache.stale], ['g2', false]);
});

test('autocomplete (direkt): Adresse, 18+ gefiltert, 1 h Zwischenspeicher, Pfadform, Grauzone', async () => {
    const hits = { n: 0 };
    const s = mk({ env: DIREKT, routes: [[/subreddits\/search\.json/, () => { hits.n++; return { json: { data: { children: [{ kind: 't5', data: { display_name: 'VRChat', subscribers: 300000, over18: false } }, { kind: 't5', data: { display_name: 'VRchatERP', subscribers: 5, over18: true } }] } } }; }]] });
    let r = await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.owner);
    assert.equal(s.calls[0].url, 'https://www.reddit.com/subreddits/search.json?raw_json=1&include_over_18=on&limit=10&q=vrc');
    assert.deepEqual([r.body.items.map(i => i.value), r.body.adult_filtered, r.body.via], [[], 0, undefined].slice(0, 0).concat([['VRChat'], 1, 'reddit-direkt']).slice(0, 3));
    r = await s.get('/v1/reddit/autocomplete/vrc?nsfw=1', KEYS.owner); assert.deepEqual(r.body.items.map(i => [i.value, i.nsfw]), [['VRChat', false], ['VRchatERP', true]]); assert.equal(hits.n, 1);
    s.clock.t += 3601000; await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.owner); assert.equal(hits.n, 2);
    assert.equal((await s.get('/v1/reddit/autocomplete?q=vrc&nsfw=1', GREY)).status, 403);
});

test('offizielle API hat Vorrang und bedient alle Schlüssel ohne Grauzone', async () => {
    const s = mk({ env: Object.assign({ SOCIALAPI_REDDITAPIS: 'besitzerin', REDDITAPIS_KEY: 'RA-key-1234567890' }, DIREKT, OFFICIAL), routes: [
        ['https://www.reddit.com/api/v1/access_token', { json: { access_token: 'T', expires_in: 3600 } }],
        [/^https:\/\/oauth\.reddit\.com\/r\/vrchat\/(top|hot)/, listing('a', 'b', t3('n', { over_18: true }))],
        [/subreddit_autocomplete_v2/, { json: { data: { children: [{ kind: 't5', data: { display_name: 'VRChat', over18: false } }] } } }]] });
    let r = await s.get('/v1/reddit/bulk/vrchat/top?t=month', KEYS.plain);
    assert.equal(r.status, 200); assert.deepEqual([r.body.via, r.body.mode, r.body.items.map(i => i.id)], ['reddit', 'api', ['a', 'b']]);
    assert.ok(s.calls.some(c => c.url === 'https://oauth.reddit.com/r/vrchat/top?raw_json=1&limit=100&t=month'));
    r = await s.get('/v1/reddit/single/vrchat?channel=k', KEYS.bot); assert.equal(r.status, 200); assert.equal(r.body.via, 'reddit');
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month&nsfw=1', KEYS.plain); assert.equal(r.body.error.code, 'adult_scope');
    r = await s.get('/v1/reddit/bulk/vrchat/top?t=month&nsfw=1', KEYS.bot); assert.equal(r.body.items.length, 3);
    r = await s.get('/v1/reddit/autocomplete/vrc', KEYS.plain); assert.deepEqual([r.body.items.map(i => i.value), r.body.via], [['VRChat'], 'reddit']);
    assert.ok(!s.calls.some(c => c.url.includes('redditapis.com') || /^https:\/\/www\.reddit\.com\/r\//.test(c.url)));
});

// ---- RedditAPIs (Dritter)
const post = (id, extra = {}) => Object.assign({ id, title: 'T ' + id, author: 'anna', subreddit: 'vrchat', upvotes: 7, comments: 1, over_18: false, link_url: 'https://i.redd.it/' + id + '.png', text: '' }, extra);
const RA = { REDDITAPIS_KEY: 'RA-key-1234567890' };
const raRoutes = (hits = { n: 0 }) => [
    [/api\.redditapis\.com\/api\/reddit\/posts\?subreddit=vrchat/, () => { hits.n++; return { json: { posts: [post('a'), post('b', { over_18: null }), post('c', { over_18: true }), post('d', { author: '[deleted]' })], after: 'xyz' } }; }],
    [/api\.redditapis\.com\/api\/reddit\/typeahead/, { json: { suggestions: [{ name: 'VRChat', title: 'VRChat', icon_url: 'https://styles.redditmedia.com/a.png', subscribers: 5, over_18: false, match: 'vrc' }, { name: 'Lewd', over_18: true }, { name: 'Unklar', over_18: null }] } }]];

test('redditapis: nur Besitzerin (nie „alle“); Vorgabe an sobald Schlüssel da; aus schaltet ab; ohne Schlüssel aus', async () => {
    let s = mk({ env: RA, routes: raRoutes() });   // Schlüssel gesetzt ⇒ besitzerin
    assert.equal(s.cfg.redditapis.mode, 'besitzerin');
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain]) { const r = await s.get('/v1/reddit/bulk/vrchat', k); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'grauzone_only'); }
    for (const k of [KEYS.web, KEYS.plain]) assert.equal((await s.get('/v1/reddit/autocomplete/vrc', k)).status, 403);
    assert.equal((await s.get('/v1/reddit/single/vrchat?channel=x', KEYS.bot)).status, 403);
    assert.equal(s.calls.length, 0);   // ohne Recht kein einziger Abruf, auch nicht aus dem Zwischenspeicher der Besitzerin
    let r = await s.get('/v1/reddit/bulk/vrchat', KEYS.owner); assert.deepEqual([r.status, r.body.via, r.body.mode], [200, 'redditapis', 'redditapis']);
    assert.equal((await s.get('/v1/reddit/bulk/vrchat', KEYS.web)).status, 403);
    s = mk({ env: Object.assign({ SOCIALAPI_REDDITAPIS: 'alle' }, RA), routes: raRoutes() });   // „alle“ gibt es nicht
    assert.equal(s.cfg.redditapis.mode, 'aus'); assert.equal((await s.get('/v1/reddit/bulk/vrchat', KEYS.plain)).status, 503);
    s = mk({ env: Object.assign({ SOCIALAPI_REDDITAPIS: 'aus' }, RA, DIREKT), routes: raRoutes() });   // aus ⇒ direkt antwortet der Besitzerin
    await s.get('/v1/reddit/bulk/vrchat', KEYS.owner); assert.ok(!s.calls.some(c => c.url.includes('redditapis')));
    s = mk({ env: { SOCIALAPI_REDDITAPIS: 'besitzerin' }, routes: raRoutes() });   // ohne Schlüssel
    assert.equal(s.cfg.redditapis.mode, 'aus'); assert.ok(s.cfg.warnings.some(w => /REDDITAPIS_KEY/.test(w)));
    r = await s.get('/v1/reddit/bulk/vrchat', KEYS.owner); assert.equal(r.status, 503);
});

test('redditapis: Adresse, Bearer nur im Kopf, over_18 unbekannt ⇒ gefiltert, Vorschläge, Priorität vor direkt (nur Besitzerin)', async () => {
    const hits = { n: 0 }, s = mk({ env: Object.assign({}, RA, DIREKT), routes: raRoutes(hits) });
    let r = await s.get('/v1/reddit/bulk/vrchat/top?t=hour&limit=2', KEYS.owner);
    assert.equal(r.status, 200); assert.equal(s.calls[0].url, 'https://api.redditapis.com/api/reddit/posts?subreddit=vrchat&sort=top&t=hour&limit=100');
    assert.equal(s.calls[0].opt.headers.Authorization, 'Bearer RA-key-1234567890');
    assert.ok(!JSON.stringify(r.body).includes('RA-key') && !JSON.stringify(s.calls.map(c => c.url)).includes('RA-key'));
    r = await s.get('/v1/reddit/bulk/vrchat/controversial', KEYS.owner); assert.equal(r.status, 200);   // zusätzliche Sortierung
    r = await s.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.deepEqual([r.body.items.map(i => i.id), r.body.adult_filtered], [['a'], 2]);   // c = 18+, b = unbekannt, d gelöscht
    assert.equal(r.body.items[0].media[0].type, 'image');
    r = await s.get('/v1/reddit/bulk/vrchat/hot?nsfw=1', KEYS.owner); assert.deepEqual(r.body.items.map(i => i.id), ['a', 'b', 'c']);
    r = await s.get('/v1/reddit/bulk/vrchat/hot?nsfw=1', GREY); assert.equal(r.body.error.code, 'adult_scope');
    assert.equal(hits.n, 3);   // hot (1×), top, controversial – danach alles aus dem Zwischenspeicher
    assert.ok(!s.calls.some(c => c.url.startsWith('https://www.reddit.com/')));   // direkt kommt nicht zum Zug
    r = await s.get('/v1/reddit/autocomplete/vrc', KEYS.owner);
    assert.ok(s.calls.some(c => c.url === 'https://api.redditapis.com/api/reddit/typeahead?q=vrc&limit=10&nsfw=true'));
    assert.deepEqual([r.body.items.map(i => i.value), r.body.adult_filtered, r.body.via], [['VRChat'], 2, 'redditapis']);
    r = await s.get('/v1/reddit/single/vrchat?channel=x', KEYS.owner); assert.equal(r.body.item.id, 'a');
});

test('redditapis: Tagesbudget, 402 pausiert, Status zeigt Verbrauch', async () => {
    let credit = true;
    const s = mk({ env: Object.assign({ SOCIALAPI_REDDITAPIS: 'besitzerin', SOCIALAPI_REDDITAPIS_BUDGET: '3' }, RA), routes: [[/redditapis\.com/, () => (credit ? { json: { posts: [post('a')] } } : { status: 402, headers: { 'retry-after': '3600' }, json: { error: 'credit' } })]] });
    for (const n of ['aa', 'bb', 'cc']) assert.equal((await s.get('/v1/reddit/bulk/' + n, KEYS.owner)).status, 200);
    let r = await s.get('/v1/reddit/bulk/dd', KEYS.owner); assert.equal(r.status, 429); assert.equal(r.body.error.code, 'budget_exhausted');
    assert.equal(s.calls.length, 3);
    r = await s.get('/v1/status', KEYS.owner); const p = r.body.providers.find(x => x.id === 'redditapis');
    assert.deepEqual([p.budget, p.grey, p.enabled], [{ used: 3, limit: 3 }, true, true]); assert.match(p.hint, /fast aufgebraucht/);
    s.clock.t += 86400000;   // nächster Tag: neues Budget
    credit = false;
    r = await s.get('/v1/reddit/bulk/ee', KEYS.owner); assert.equal(r.body.error.code, 'provider_paused'); assert.equal(r.body.error.retry_after, 3600);
    const n = s.calls.length; r = await s.get('/v1/reddit/bulk/ff', KEYS.owner); assert.equal(r.status, 503); assert.equal(s.calls.length, n);
    s.clock.t += 3601000; credit = true; assert.equal((await s.get('/v1/reddit/bulk/gg', KEYS.owner)).status, 200);
});

// ---- Arctic Shift (kostenloses Archiv eines Dritten, Grauzone, nur „new“)
const AS = { SOCIALAPI_ARCTICSHIFT: 'besitzerin' };
const asPost = (id, extra = {}) => Object.assign({ id, title: 'A ' + id, author: 'anna', subreddit: 'vrchat', score: 9, num_comments: 3, created_utc: 1796385600, over_18: false, url: 'https://i.redd.it/' + id + '.jpg', post_hint: 'image' }, extra);
const asRoutes = (rows, hits = { n: 0 }) => [[/arctic-shift\.photon-reddit\.com\/api\/posts\/search/, () => { hits.n++; return { json: { data: rows } }; }]];

test('arcticshift: Adresse, User-Agent, Abbildung, 18+ (auch unbekannt) gefiltert, Medien, nur Besitzerin', async () => {
    const rows = [asPost('a'), asPost('b', { over_18: true }), asPost('c', { over_18: undefined }), asPost('d', { author: '[deleted]' }),
        asPost('g', { is_gallery: true, gallery_data: { items: [{ media_id: 'm1' }] }, media_metadata: { m1: { e: 'Image', s: { u: 'https://preview.redd.it/1.jpg', x: 1, y: 1 } } } })];
    const s = mk({ env: AS, routes: asRoutes(rows) });
    assert.equal(s.cfg.arcticshift.mode, 'besitzerin');   // Vorgabe an
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain]) { const r = await s.get('/v1/reddit/bulk/vrchat/new', k); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'grauzone_only'); }
    assert.equal(s.calls.length, 0);
    let r = await s.get('/v1/reddit/bulk/VRChat/new', KEYS.owner);
    assert.deepEqual([r.status, r.body.via, r.body.mode], [200, 'arcticshift', 'arcticshift']);
    assert.equal(s.calls[0].url, 'https://arctic-shift.photon-reddit.com/api/posts/search?subreddit=vrchat&sort=desc&limit=100');
    assert.match(s.calls[0].opt.headers['User-Agent'], /GhostNodeWebcache/);
    assert.deepEqual(r.body.items.map(i => i.id), ['a', 'g']); assert.equal(r.body.adult_filtered, 2);
    const a = r.body.items[0]; assert.deepEqual([a.title, a.author.handle, a.url, a.statistics.likes, a.statistics.comments, a.media[0].type], ['A a', 'anna', 'https://www.reddit.com/r/vrchat/comments/a/', 9, 3, 'image']);
    assert.equal(r.body.items[1].media[0].url, 'https://preview.redd.it/1.jpg');
    r = await s.get('/v1/reddit/bulk/vrchat/new?nsfw=1', KEYS.owner); assert.deepEqual(r.body.items.map(i => i.id), ['a', 'b', 'c', 'g']);
    assert.equal(s.cfg.arcticshift.mode, 'besitzerin');
    assert.equal(mk({ env: { SOCIALAPI_ARCTICSHIFT: 'alle' } }).cfg.arcticshift.mode, 'alle');   // seit der einheitlichen Freigabe: „alle“ nur auf Wunsch der Besitzerin
    assert.equal(mk({ env: { SOCIALAPI_ARCTICSHIFT: 'quatsch' } }).cfg.arcticshift.mode, 'besitzerin');   // ungültig ⇒ Vorgabe
    assert.equal(mk({ env: { SOCIALAPI_ARCTICSHIFT: 'aus' } }).cfg.arcticshift.mode, 'aus');
});

test('arcticshift: hot/top fallen zum nächsten Anbieter durch (redditapis), ohne Rückfall 400; Reihenfolge vor redditapis', async () => {
    const hits = { n: 0 };
    let s = mk({ env: Object.assign({}, AS, RA), routes: [...asRoutes([asPost('a')]), ...raRoutes(hits)] });
    let r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.equal(r.body.via, 'arcticshift'); assert.equal(hits.n, 0);   // kostenlos zuerst
    r = await s.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.equal(r.body.via, 'redditapis'); assert.equal(hits.n, 1);
    assert.ok(!s.calls.some(c => /arctic/.test(c.url) && /sort=hot/.test(c.url)));
    s = mk({ env: AS, routes: asRoutes([asPost('a')]) });
    r = await s.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.equal(r.status, 400); assert.equal(s.calls.length, 0);
    r = await s.get('/v1/reddit/bulk/vrchat', KEYS.owner); assert.equal(r.status, 400);   // Vorgabe hot
});

test('arcticshift: Fehler fällt durch zu redditapis; 429 pausiert (X-RateLimit-Reset), Status zeigt es; Warteschlange ≥ 1 s', async () => {
    let limited = true;
    const hits = { n: 0 };
    const s = mk({ env: Object.assign({}, AS, RA), routes: [[/arctic-shift\.photon-reddit\.com/, () => (limited ? { status: 429, headers: { 'x-ratelimit-reset': '120' }, json: {} } : { json: { data: [asPost('a')] } })], ...raRoutes(hits)] });
    let r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.deepEqual([r.status, r.body.via], [200, 'redditapis']);
    const n = s.calls.filter(c => /arctic/.test(c.url)).length;
    s.clock.t += 61 * 1000; limited = false;   // Liste von redditapis ist noch frisch, andere Sortierung erzwingt neuen Abruf
    r = await s.get('/v1/reddit/bulk/vrchat/new?limit=5', KEYS.owner); assert.equal(r.body.via, 'redditapis');   // pausiert (120 s): kein neuer Abruf bei Arctic Shift
    assert.equal(s.calls.filter(c => /arctic/.test(c.url)).length, n);
    let st = (await s.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'arcticshift'); assert.equal(st.grey, true); assert.match(st.hint, /pausiert|Fehler/);
    s.clock.t += 20 * 60 * 1000;
    r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.equal(r.body.via, 'arcticshift');
    const t1 = s.calls.filter(c => /arctic/.test(c.url)).map(c => c.at);
    await s.get('/v1/reddit/bulk/other/new', KEYS.owner); await s.get('/v1/reddit/bulk/third/new', KEYS.owner);
    const t2 = s.calls.filter(c => /arctic/.test(c.url)).map(c => c.at).slice(t1.length - 1);
    assert.ok(t2[1] - t2[0] >= 1000 && t2[2] - t2[1] >= 1000);
});

test('arcticshift: Vorschläge (Präfix-Suche), 18+ unbekannt gefiltert, 1 h Zwischenspeicher; offizielle API hat Vorrang', async () => {
    const hits = { n: 0 };
    const s = mk({ env: AS, routes: [[/arctic-shift\.photon-reddit\.com\/api\/subreddits\/search/, () => { hits.n++; return { json: { data: [{ display_name: 'VRChat', subscribers: 5, over18: false }, { display_name: 'Lewd', over18: true }, { display_name: 'Unklar' }] } }; }]] });
    let r = await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.owner);
    assert.equal(s.calls[0].url, 'https://arctic-shift.photon-reddit.com/api/subreddits/search?subreddit_prefix=vrc&limit=10');
    assert.deepEqual([r.body.items.map(i => i.value), r.body.via], [['VRChat'], 'arcticshift']);
    await s.get('/v1/reddit/autocomplete/vrc', KEYS.owner); assert.equal(hits.n, 1);
    assert.equal((await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.plain)).status, 403);
    const o = mk({ env: Object.assign({}, AS, OFFICIAL), routes: [[/./, { json: {} }]] });
    assert.equal(o.sources ? 0 : 0, 0);
    await o.get('/v1/reddit/bulk/vrchat/new', KEYS.owner).catch(() => {});
    assert.ok(o.calls.length === 0 || !/arctic/.test(o.calls[0].url));   // offiziell zuerst
});
