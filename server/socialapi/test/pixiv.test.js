// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Pixiv (Grauzone, Login der Besitzerin) – nur nachgebildete Antworten, kein Netz, kein echtes Konto. */
const test = require('node:test');
const assert = require('node:assert/strict');
const { mk, KEYS } = require('./helpers');
const { masterOf, pximg } = require('../lib/providers/pixiv');

const SESSION = '4711_' + 'Zq9'.repeat(10);
const THUMB = id => 'https://i.pximg.net/c/250x250_80_a2/img-master/img/2026/12/05/22/14/46/' + id + '_p0_square1200.jpg';
const art = (id, extra = {}) => Object.assign({ id: String(id), title: 'Titel ' + id, illustType: 0, xRestrict: 0, restrict: 0, sl: 2, url: THUMB(id), description: '',
    tags: ['landscape', 'fox'], userId: '113535050', userName: 'Künstlerin', width: 1672, height: 941, pageCount: 1, alt: 'alt ' + id, createDate: '2026-12-05T22:14:46+09:00',
    aiType: 1, profileImageUrl: 'https://s.pximg.net/common/images/no_profile_s.png' }, extra);
const search = (data, lastPage = 3) => ({ json: { error: false, body: { illustManga: { data, total: data.length * lastPage, lastPage }, popular: {}, relatedTags: [] } } });

function px(env = {}, routes = []) {
    return mk({ env: Object.assign({ SOCIALAPI_PIXIV: 'besitzerin', PIXIV_PHPSESSID: SESSION }, env), routes });
}

test('Pixiv: Bild-Adressen – nur i.pximg.net, Vorschau → mittlere Fassung', () => {
    assert.equal(masterOf(THUMB(5)), 'https://i.pximg.net/img-master/img/2026/12/05/22/14/46/5_p0_master1200.jpg');
    assert.equal(masterOf('https://i.pximg.net/c/250x250_80_a2/custom-thumb/img/2026/12/05/22/14/46/5_p0_custom1200.jpg'), 'https://i.pximg.net/img-master/img/2026/12/05/22/14/46/5_p0_master1200.jpg');
    assert.equal(masterOf('https://evil.example/c/250x250_80_a2/img-master/img/2026/12/05/22/14/46/5_p0_square1200.jpg'), '');
    assert.equal(pximg('https://s.pximg.net/common/x.png'), '');
    assert.equal(pximg('http://i.pximg.net/a.jpg'), '');
    assert.equal(pximg('https://i.pximg.net.evil.example/a.jpg'), '');
    assert.equal(pximg('https://user:pw@i.pximg.net/a.jpg'), '');
});

test('Pixiv: Schalter, Login, nur Besitzerin (kein „alle“)', async () => {
    assert.equal(mk({ env: { SOCIALAPI_PIXIV: 'alle', PIXIV_PHPSESSID: SESSION } }).cfg.pixiv.mode, 'besitzerin');
    const bad = mk({ env: { SOCIALAPI_PIXIV: 'besitzerin', PIXIV_PHPSESSID: 'quatsch "x"' } });
    assert.equal(bad.cfg.pixiv.session, '');
    assert.ok(bad.cfg.warnings.some(w => /PIXIV_PHPSESSID/.test(w) && !/quatsch/.test(w)), 'Warnung ohne Wert');
    let st = (await bad.get('/v1/providers', KEYS.owner)).body.providers.find(p => p.id === 'pixiv');
    assert.deepEqual([st.enabled, st.access, st.verdict], [false, 'aus', 'grauzone']); assert.match(st.hint, /pixiv zugang/);
    const s = px({}, [[/\/ajax\/search\/artworks\//, search([art(1)])]]);
    st = (await s.get('/v1/providers', KEYS.plain)).body.providers.find(p => p.id === 'pixiv');
    assert.deepEqual([st.enabled, st.access], [true, 'besitzerin']);
    for (const k of ['web', 'bot', 'plain']) assert.equal((await s.get('/v1/pixiv/search?q=fox&adult=1', KEYS[k])).body.error.code, 'grauzone_only', k);
    assert.equal(s.calls.length, 0, 'ohne Recht „grauzone“ kein Abruf');
    assert.equal((await s.get('/v1/pixiv/search?q=fox', KEYS.owner)).status, 200);
});

test('Pixiv: Suche – Zuordnung, Modus r18/safe/all, Sortierung, Seiten, Cookie + Referer nur an www.pixiv.net', async () => {
    const s = px({}, [[/\/ajax\/search\/artworks\//, (u, o) => {
        assert.equal(o.headers.Cookie, 'PHPSESSID=' + SESSION); assert.equal(o.headers.Referer, 'https://www.pixiv.net/'); assert.match(o.headers['User-Agent'], /GhostNode/);
        return search([art(10), art(11, { xRestrict: 1, sl: 6, pageCount: 3, illustType: 1 }), art(12, { xRestrict: 2, sl: 6, illustType: 2 }), art('x9'), art(13, { url: 'https://evil.example/a.jpg' }), art(14, { isMasked: true })]);
    }]]);
    let r = await s.get('/v1/pixiv/search?q=fox%20girl&adult=1&type=r18&sort=date_d', KEYS.owner);
    assert.equal(r.status, 200);
    assert.match(s.calls[0].url, /^https:\/\/www\.pixiv\.net\/ajax\/search\/artworks\/fox%20girl\?word=fox%20girl&order=date_d&mode=r18&p=1&s_mode=s_tag&type=all/);
    assert.deepEqual(r.body.items.map(i => i.id), ['10', '11', '12'], 'ungültige ID, fremder Bild-Rechner und verdeckte Werke fallen weg');
    const [a, b, c] = r.body.items;
    assert.deepEqual([a.nsfw, b.nsfw, c.nsfw], [false, true, true]);
    assert.deepEqual([a.platform.x_restrict, b.platform.x_restrict, c.platform.x_restrict], [0, 1, 2]);
    assert.deepEqual([b.platform.kind, b.platform.pages, c.platform.kind], ['manga', 3, 'ugoira']);
    assert.equal(a.url, 'https://www.pixiv.net/artworks/10');
    assert.equal(a.media[0].url, 'https://i.pximg.net/img-master/img/2026/12/05/22/14/46/10_p0_master1200.jpg');
    assert.equal(a.media[0].preview, THUMB(10));
    assert.deepEqual([a.author.id, a.author.name, a.author.url, a.author.avatar], ['113535050', 'Künstlerin', 'https://www.pixiv.net/users/113535050', '']);
    assert.deepEqual(a.tags, ['landscape', 'fox']);
    assert.equal(r.body.cursor, '2');
    r = await s.get('/v1/pixiv/search?q=fox&type=r18&cursor=2', KEYS.owner);   // ohne adult=1: Pixiv wird nur „safe“ gefragt, 18+ fällt weg
    assert.match(s.calls[1].url, /mode=safe&p=2/);
    assert.deepEqual([r.body.items.length, r.body.adult_filtered], [1, 2]);
    assert.equal((await s.get('/v1/pixiv/search?q=fox&type=quatsch', KEYS.owner)).status, 400);
    assert.equal((await s.get('/v1/pixiv/search?q=fox&sort=quatsch', KEYS.owner)).status, 400);
    const before = s.calls.length;
    await s.get('/v1/pixiv/search?q=fox%20girl&adult=1&type=r18&sort=date_d', KEYS.owner);
    assert.equal(s.calls.length, before, 'zweite gleiche Suche kommt aus dem Zwischenspeicher');
});

test('Pixiv: „beliebt“ ohne Premium → neueste mit Hinweis', async () => {
    const s = px({}, [[/order=popular_d/, search([])], [/order=date_d/, search([art(20)], 1)]]);
    const r = await s.get('/v1/pixiv/search?q=fox&adult=1&sort=popular_d', KEYS.owner);
    assert.equal(r.status, 200);
    assert.deepEqual(r.body.items.map(i => i.id), ['20']);
    assert.match(r.body.note, /Premium/);
    assert.equal(r.body.cursor, '');
});

test('Pixiv: Einzelwerk mit mehreren Seiten, Ugoira nur erstes Bild', async () => {
    const urls = (id, p) => ({ thumb_mini: 'https://i.pximg.net/c/128x128/img-master/img/2026/01/01/00/00/00/' + id + '_p' + p + '_square1200.jpg', small: 'https://i.pximg.net/c/540x540_70/img-master/img/2026/01/01/00/00/00/' + id + '_p' + p + '_master1200.jpg', regular: 'https://i.pximg.net/img-master/img/2026/01/01/00/00/00/' + id + '_p' + p + '_master1200.jpg', original: 'https://i.pximg.net/img-original/img/2026/01/01/00/00/00/' + id + '_p' + p + '.png' });
    const s = px({}, [
        [/\/ajax\/illust\/30\/pages/, { json: { error: false, body: [0, 1, 2].map(p => ({ urls: urls(30, p), width: 800, height: 1200 })).concat([{ urls: { regular: 'https://evil.example/x.jpg' } }]) } }],
        [/\/ajax\/illust\/30/, { json: { error: false, body: { id: '30', illustId: '30', title: 'Mehrseitig', description: '<b>Hallo</b><br>Welt', illustType: 1, xRestrict: 1, sl: 6, pageCount: 3, width: 800, height: 1200,
            urls: urls(30, 0), tags: { tags: [{ tag: 'R-18' }, { tag: 'fox', translation: { en: 'fox' } }] }, userId: '7', userName: 'K', likeCount: 5, bookmarkCount: 9, viewCount: 100, createDate: '2026-01-01T00:00:00+09:00' } } }],
        [/\/ajax\/illust\/31/, { json: { error: false, body: { id: '31', title: 'Bewegt', illustType: 2, xRestrict: 0, sl: 2, pageCount: 1, urls: urls(31, 0), tags: { tags: [] }, userId: '7', userName: 'K' } } }],
        [/\/ajax\/illust\/32/, { status: 404, json: { error: true, message: 'Work has been deleted', body: [] } }]]);
    let r = await s.get('/v1/pixiv/post/30?adult=1', KEYS.owner);
    assert.equal(r.status, 200);
    assert.equal(r.body.item.media.length, 3, 'drei Seiten, fremder Rechner fällt weg');
    assert.deepEqual(r.body.item.media.map(m => m.url), [0, 1, 2].map(p => urls(30, p).regular));
    assert.deepEqual([r.body.item.description, r.body.item.tags, r.body.item.nsfw, r.body.item.platform.bookmarks], ['Hallo\nWelt', ['R-18', 'fox'], true, 9]);
    assert.equal((await s.get('/v1/pixiv/post/30', KEYS.owner)).body.error.code, 'adult_required');
    r = await s.get('/v1/pixiv/post/https%3A%2F%2Fwww.pixiv.net%2Fen%2Fartworks%2F31', KEYS.owner);
    assert.equal(r.status, 200);
    assert.deepEqual([r.body.item.media.length, r.body.item.platform.kind], [1, 'ugoira']);
    assert.ok(!s.calls.some(c => /illust\/31\/pages/.test(c.url)), 'Ugoira: keine Seiten-Abfrage');
    assert.equal((await s.get('/v1/pixiv/post/32?adult=1', KEYS.owner)).status, 404);
    assert.equal((await s.get('/v1/pixiv/post/abc', KEYS.owner)).status, 400);
});

test('Pixiv: Rangliste (r18 nur mit adult), Werke einer Person, Konto, Vorschläge', async () => {
    const rk = (mode) => ({ json: { contents: [{ illust_id: 40, title: 'Erster', url: 'https://i.pximg.net/c/240x480/img-master/img/2026/12/04/00/00/00/40_p0_master1200.jpg', tags: ['a'], user_id: 8, user_name: 'U', width: 10, height: 20, illust_page_count: '1', illust_type: '0', date: '2026年12月04日 00:00' }], mode, next: 2, page: 1 } });
    const s = px({}, [
        [/ranking\.php\?mode=daily_r18/, rk('daily_r18')], [/ranking\.php\?mode=daily&/, rk('daily')],
        [/\/ajax\/user\/8\/profile\/all/, { json: { error: false, body: { illusts: { 41: null, 43: null }, manga: { 42: null } } } }],
        [/\/ajax\/user\/8\/profile\/illusts/, (u) => ({ json: { error: false, body: { works: Object.fromEntries((u.match(/ids%5B%5D=(\d+)/g) || []).map(x => x.split('=')[1]).map(i => [i, art(i)])) } } })],
        [/\/ajax\/user\/8\?full=1/, { json: { error: false, body: { userId: '8', name: 'U', comment: 'Hi', image: 'https://i.pximg.net/user-profile/img/a.jpg', imageBig: 'https://i.pximg.net/user-profile/img/a_170.jpg', premium: false } } }],
        [/rpc\/cps\.php/, { json: { candidates: [{ tag_name: '風景', tag_translation: 'landscape', type: 'tag_translation' }, { tag_name: 5 }] } }]]);
    let r = await s.get('/v1/pixiv/feed/ranking-daily_r18', KEYS.owner);
    assert.deepEqual([r.status, r.body.items.length, r.body.adult_filtered], [200, 0, 1], 'R-18-Rangliste ohne adult=1: nichts');
    r = await s.get('/v1/pixiv/feed/ranking-daily_r18?adult=1', KEYS.owner);
    assert.deepEqual([r.body.items[0].id, r.body.items[0].nsfw, r.body.cursor, r.body.items[0].created_at], ['40', true, '2', '']);
    r = await s.get('/v1/pixiv/feed/ranking-daily', KEYS.owner);
    assert.deepEqual([r.body.items.length, r.body.items[0].nsfw], [1, false]);
    assert.equal((await s.get('/v1/pixiv/feed/ranking-r18g', KEYS.owner)).status, 400, 'R-18G-Rangliste gibt es nicht');
    r = await s.get('/v1/pixiv/feed/8?limit=2', KEYS.owner);
    assert.deepEqual([r.body.items.map(i => i.id), r.body.cursor], [['43', '42'], '2']);
    r = await s.get('/v1/pixiv/feed/8?limit=2&cursor=2', KEYS.owner);
    assert.deepEqual([r.body.items.map(i => i.id), r.body.cursor], [['41'], '']);
    assert.equal(s.calls.filter(c => /profile\/all/.test(c.url)).length, 1, 'Werkliste 30 min gemerkt');
    r = await s.get('/v1/pixiv/user/8', KEYS.owner);
    assert.deepEqual([r.body.item.name, r.body.item.avatar, r.body.item.url], ['U', 'https://i.pximg.net/user-profile/img/a_170.jpg', 'https://www.pixiv.net/users/8']);
    r = await s.get('/v1/pixiv/autocomplete?q=fu', KEYS.owner);
    assert.deepEqual(r.body.items.map(i => i.label), ['風景 (landscape)']);
});

test('Pixiv: Abstand ≥ 1,5 s zwischen Abrufen, Login abgelehnt → Pause, keine Weiterleitung, Cookie nie in Antwort oder Protokoll', async () => {
    const s = px({ SOCIALAPI_PIXIV_INTERVAL_MS: '100' }, [
        [/artworks\/a\?/, search([art(1)])], [/artworks\/b\?/, search([art(2)])], [/artworks\/c\?/, search([art(3)])],
        [/artworks\/login\?/, { status: 403, json: { error: true, message: 'Forbidden ' + SESSION } }],
        [/artworks\/umleitung\?/, { status: 302, headers: { location: 'https://accounts.pixiv.net/login' } }]]);
    assert.equal(s.cfg.pixiv.intervalMs, 1500, 'nie schneller als 1,5 s');
    const t0 = s.clock.t;
    await Promise.all(['a', 'b', 'c'].map(q => s.get('/v1/pixiv/search?q=' + q, KEYS.owner)));
    assert.equal(s.calls.length, 3);
    assert.deepEqual(s.sleeps, [t0 + 1500, t0 + 3000], 'Warteschlange: jeder weitere Abruf 1,5 s später');
    let r = await s.get('/v1/pixiv/search?q=umleitung', KEYS.owner);
    assert.equal(r.body.error.code, 'provider_refused');
    assert.ok(!s.calls.some(c => /accounts\.pixiv\.net/.test(c.url)), 'Weiterleitung wird nicht verfolgt');
    r = await s.get('/v1/pixiv/search?q=login', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code], [502, 'provider_refused']);
    r = await s.get('/v1/pixiv/search?q=neu', KEYS.owner);
    assert.equal(r.body.error.code, 'provider_paused', 'nach abgelehntem Login pausiert Pixiv');
    const st = await s.get('/v1/status', KEYS.owner);
    const all = JSON.stringify([st.body, r.body, s.logs]);
    assert.ok(!all.includes(SESSION) && !all.includes(SESSION.slice(5)), 'Cookie nie in Status, Fehlern oder Protokoll');
    assert.match(st.body.providers.find(p => p.id === 'pixiv').hint, /letzter Fehler: login/);
});

test('Pixiv: Cookie geht bei Weiterleitung nie an einen anderen Rechner (upstream)', async () => {
    const { createUpstream } = require('../lib/upstream');
    const seen = [];
    const up = createUpstream({ transport: async (url, o) => { seen.push([url, o.headers.Cookie]); return url.includes('pixiv.net') ? { status: 302, headers: { location: 'https://example.org/x' }, body: Buffer.from('') } : { status: 200, headers: {}, body: Buffer.from('{}') }; } });
    await up.request('t', 'https://www.pixiv.net/a', { headers: { Cookie: 'PHPSESSID=geheim' } });
    assert.deepEqual(seen, [['https://www.pixiv.net/a', 'PHPSESSID=geheim'], ['https://example.org/x', undefined]]);
    await assert.rejects(up.request('t', 'https://www.pixiv.net/b', { redirects: 0, headers: { Cookie: 'x' } }), /Weiterleitungen/);
});

test('Pixiv: Fehlerseiten als HTML – Grund bleibt erkennbar', async () => {
    const html = { status: 403, text: '<!DOCTYPE html><html></html>', headers: { 'content-type': 'text/html' } };
    let s = px({}, [[/ranking\.php\?mode=daily_r18/, html], [/\/ajax\/search\//, search([art(1)])]]);
    let r = await s.get('/v1/pixiv/feed/ranking-daily_r18?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code, r.body.error.reason], [502, 'provider_refused', 'r_adult_or_login']);
    assert.equal((await s.get('/v1/pixiv/search?q=fox', KEYS.owner)).status, 200, 'die Suche pausiert deswegen nicht');
    s = px({}, [[/\/ajax\/search\//, html]]);
    r = await s.get('/v1/pixiv/search?q=fox', KEYS.owner);
    assert.deepEqual([r.body.error.code, r.body.error.reason], ['provider_refused', 'login']);
    s = px({}, [[/\/ajax\/search\//, { text: '<html>Wartung</html>' }]]);
    r = await s.get('/v1/pixiv/search?q=fox', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code, r.body.error.reason], [502, 'upstream_error', 'bad_shape']);
});
