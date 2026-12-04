// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* reddit-app (anonymer App-Client, Grauzone): Token holen/zwischenspeichern/erneuern, Pausen, Reihenfolge, Rechte, keine Zugangsdaten in Ausgaben.
 * Außenwelt nachgebildet – nie reddit.com. Client-ID/Köpfe unten sind erfundene Prüfwerte. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'); const os = require('os'); const path = require('path');
const { mk, KEYS } = require('./helpers');

const CID = 'TESTCLIENTID123', UA = 'TestApp/1.0 (test)', HDR = { 'X-Test-Kopf': 'geheimer-wert-42' };
const ENV = { SOCIALAPI_REDDIT_APP: 'besitzerin', REDDIT_APP_CLIENT_ID: CID, REDDIT_APP_USER_AGENT: UA, REDDIT_APP_HEADERS: JSON.stringify(HDR) };
const t3 = (id, extra = {}) => ({ kind: 't3', data: Object.assign({ id, title: 'Titel ' + id, author: 'anna', permalink: '/r/vrchat/comments/' + id + '/t/', subreddit: 'vrchat', score: 5, num_comments: 2, created_utc: 1796385600, over_18: false, url: 'https://i.redd.it/' + id + '.jpg', post_hint: 'image' }, extra) });
const listing = (...ids) => ({ json: { data: { children: ids.map(i => t3(i)), after: null } } });
const TOKEN = (expires = 3600, n = { c: 0 }) => ['https://www.reddit.com/api/v1/access_token', () => { n.c++; return { json: { access_token: 'TOK' + n.c, expires_in: expires } }; }];
const ABOUT = [/\/r\/[a-z0-9_]+\/about\.json/, { json: { data: { over18: false } } }];
const appCalls = s => s.calls.filter(c => c.url.startsWith('https://oauth.reddit.com/'));
const tokenCalls = s => s.calls.filter(c => c.url.startsWith('https://www.reddit.com/api/v1/access_token'));

test('nicht eingerichtet / aus: kein Abruf, Rückfall bzw. 503; kein Modus „alle“', async () => {
    for (const env of [{ SOCIALAPI_REDDIT_APP: 'besitzerin' }, { SOCIALAPI_REDDIT_APP: 'besitzerin', REDDIT_APP_CLIENT_ID: CID }, { REDDIT_APP_CLIENT_ID: CID, REDDIT_APP_USER_AGENT: UA }]) {
        const s = mk({ env, routes: [TOKEN(), [/./, listing('a')]] });
        const r = await s.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner);
        assert.equal(r.status, 503); assert.equal(r.body.error.code, 'provider_not_configured'); assert.equal(s.calls.length, 0);
    }
    assert.equal(mk({ env: { SOCIALAPI_REDDIT_APP: 'alle' } }).cfg.redditApp.mode, 'aus');
    const st = (await mk({ env: { SOCIALAPI_REDDIT_APP: 'besitzerin' } }).get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'reddit-app');
    assert.equal(st.enabled, false); assert.match(st.hint, /nicht eingerichtet/);
});

test('Token: installed_client, Basic nur mit Client-ID, device_id bleibt gleich, Token wird zwischengespeichert und nach Ablauf erneuert', async () => {
    const n = { c: 0 };
    const s = mk({ env: ENV, routes: [TOKEN(3600, n), ABOUT, [/\/r\/vrchat\/hot\.json/, listing('a')], [/\/r\/vrchat\/top\.json/, listing('b')], [/\/r\/vrchat\/rising\.json/, listing('c')]] });
    let r = await s.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner);
    assert.equal(r.status, 200); assert.equal(r.body.via, 'reddit-app'); assert.deepEqual(r.body.items.map(i => i.id), ['a']);
    const tc = tokenCalls(s)[0];
    assert.equal(tc.opt.method, 'POST');
    assert.match(tc.opt.body, /^grant_type=https%3A%2F%2Foauth\.reddit\.com%2Fgrants%2Finstalled_client&device_id=[A-Za-z0-9]{20,30}$/);
    assert.equal(tc.opt.headers.Authorization, 'Basic ' + Buffer.from(CID + ':').toString('base64'));
    assert.equal(tc.opt.headers['User-Agent'], UA); assert.equal(tc.opt.headers['X-Test-Kopf'], HDR['X-Test-Kopf']);
    const a = appCalls(s)[0]; assert.equal(a.opt.headers.Authorization, 'Bearer TOK1'); assert.match(a.url, /\/r\/vrchat\/hot\.json\?limit=100&raw_json=1$/);
    await s.get('/v1/reddit/bulk/vrchat/top', KEYS.owner);   // zweites Subreddit/Sort: gleiches Token
    assert.equal(tokenCalls(s).length, 1); assert.match(appCalls(s).at(-1).url, /top\.json\?limit=100&raw_json=1&t=week/);
    s.clock.t += 3600 * 1000;   // Token abgelaufen → neu, gleiche device_id
    r = await s.get('/v1/reddit/bulk/vrchat/rising', KEYS.owner); assert.equal(r.status, 200);
    assert.equal(tokenCalls(s).length, 2); assert.equal(appCalls(s).at(-1).opt.headers.Authorization, 'Bearer TOK2');
    assert.equal(tokenCalls(s)[1].opt.body.split('device_id=')[1], tc.opt.body.split('device_id=')[1]);
});

test('device_id wird im Datenordner dauerhaft gemerkt (0600)', async () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ra-'));
    const a = mk({ env: ENV, dir, routes: [TOKEN(), ABOUT, [/\.json/, listing('a')]] });
    await a.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner);
    const f = path.join(dir, 'reddit-app-device.json'); assert.equal(fs.statSync(f).mode & 0o777, 0o600);
    const id = JSON.parse(fs.readFileSync(f, 'utf8')).id; assert.ok(tokenCalls(a)[0].opt.body.endsWith('device_id=' + id));
    const b = mk({ env: ENV, dir, routes: [TOKEN(), ABOUT, [/\.json/, listing('a')]] });
    b.clock.t += 7200 * 1000; await b.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner);   // neuer Dienst-Start, gleicher Ordner: gleiche Kennung
    assert.equal(JSON.parse(fs.readFileSync(f, 'utf8')).id, id);
    fs.rmSync(dir, { recursive: true, force: true });
});

test('höchstens 1 Abruf je 2 s (auch das Token), Pause bei 429 nach Retry-After', async () => {
    const s = mk({ env: ENV, routes: [TOKEN(), ABOUT, [/\/r\/a\w*\/hot/, listing('x')]] });
    for (const n of ['aa', 'ab', 'ac']) await s.get('/v1/reddit/bulk/' + n + '/hot', KEYS.owner);
    const at = s.calls.map(c => c.at); for (let i = 1; i < at.length; i++) assert.ok(at[i] - at[i - 1] >= 2000, 'Abstand ' + (at[i] - at[i - 1]));
    assert.equal(mk({ env: Object.assign({ SOCIALAPI_REDDIT_APP_INTERVAL_MS: '10' }, ENV) }).cfg.redditApp.intervalMs, 2000);
    const t = mk({ env: ENV, routes: [TOKEN(), ABOUT, [/\/r\/lim\/hot/, { status: 429, headers: { 'retry-after': '120' } }]] });
    let r = await t.get('/v1/reddit/bulk/lim/hot', KEYS.owner); assert.equal(r.status, 429);
    const n = t.calls.length;
    r = await t.get('/v1/reddit/bulk/lim2/hot', KEYS.owner); assert.equal(t.calls.length, n);   // pausiert: kein Abruf
    assert.match((await t.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'reddit-app').hint, /pausiert/);
});

test('403-Sperrseite: wachsende Pause, kein Abruf währenddessen; privates Subreddit löst keine Pause aus', async () => {
    let mode = 'block';
    const s = mk({ env: ENV, routes: [TOKEN(), ABOUT, [/\/r\/blk\/hot/, () => (mode === 'block' ? { status: 403, text: '<html>blocked</html>' } : listing('a'))], [/\/r\/priv\/hot/, { status: 403, json: { reason: 'private' } }]] });
    let r = await s.get('/v1/reddit/bulk/blk/hot', KEYS.owner); assert.equal(r.status, 502); assert.equal(r.body.error.code, 'provider_refused');
    const n = s.calls.length; r = await s.get('/v1/reddit/bulk/blk/hot', KEYS.owner); assert.equal(s.calls.length, n);
    s.clock.t += 6 * 60000; mode = 'ok'; r = await s.get('/v1/reddit/bulk/blk/hot', KEYS.owner); assert.equal(r.status, 200);
    const p = mk({ env: ENV, routes: [TOKEN(), [/\/r\/priv\/hot/, { status: 403, json: { reason: 'private' } }], [/\/r\/ok\/hot/, listing('a')], ABOUT] });
    r = await p.get('/v1/reddit/bulk/priv/hot', KEYS.owner); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'forbidden');
    r = await p.get('/v1/reddit/bulk/ok/hot', KEYS.owner); assert.equal(r.status, 200);
    const t = mk({ env: ENV, routes: [['https://www.reddit.com/api/v1/access_token', { status: 403, text: 'nein' }]] });   // Token-Endpunkt sperrt
    r = await t.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.equal(r.status, 502); const m = t.calls.length;
    await t.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.equal(t.calls.length, m);
});

test('Reihenfolge: arcticshift (nur new) → reddit-app (hot/top/rising) → redditapis → direkt; Rückfall bei Fehler/Pause', async () => {
    const env = Object.assign({ SOCIALAPI_ARCTICSHIFT: 'besitzerin', SOCIALAPI_REDDIT_DIREKT: 'besitzerin' }, ENV);
    const routes = [[/arctic-shift/, { json: { data: [{ id: 'n1', title: 'neu', subreddit: 'vrchat', over_18: false, created_utc: 1796385600 }] } }], TOKEN(), ABOUT, [/oauth\.reddit\.com\/r\/vrchat\/hot/, listing('h')], [/www\.reddit\.com\/r\/vrchat\//, listing('d')]];
    const s = mk({ env, routes });
    let r = await s.get('/v1/reddit/bulk/vrchat/new', KEYS.owner); assert.equal(r.body.via, 'arcticshift'); assert.equal(appCalls(s).length, 0);
    r = await s.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.equal(r.body.via, 'reddit-app');
    r = await s.get('/v1/reddit/single/vrchat/hot?channel=c1', KEYS.owner); assert.equal(r.body.via, 'reddit-app');
    const f = mk({ env, routes: [TOKEN(), [/oauth\.reddit\.com\/r\/vrchat\/hot/, { status: 429, headers: { 'retry-after': '60' } }], ABOUT, [/www\.reddit\.com\/r\/vrchat\/hot/, listing('d')]] });
    r = await f.get('/v1/reddit/bulk/vrchat/hot', KEYS.owner); assert.equal(r.status, 200); assert.equal(r.body.via, 'reddit-direkt');
});

test('Rechte: nur Schlüssel mit „grauzone“; 18+ weiterhin nur mit adult+nsfw=1; Vorschläge', async () => {
    const hits = { n: 0 };
    const s = mk({ env: ENV, routes: [TOKEN(), ABOUT, [/subreddits\/search\.json/, () => { hits.n++; return { json: { data: { children: [{ kind: 't5', data: { display_name: 'VRChat', subscribers: 3, over18: false } }, { kind: 't5', data: { display_name: 'Heiss', subscribers: 1, over18: true } }] } } }; }], [/\/r\/vrchat\/rising/, { json: { data: { children: [t3('s'), t3('n', { over_18: true })] } } }]] });
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain]) { const r = await s.get('/v1/reddit/bulk/vrchat/rising', k); assert.equal(r.status, 403); assert.equal(r.body.error.code, 'grauzone_only'); }
    assert.equal((await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.web)).status, 403); assert.equal(s.calls.length, 0);
    let r = await s.get('/v1/reddit/bulk/vrchat/rising', KEYS.owner); assert.deepEqual(r.body.items.map(i => i.id), ['s']); assert.equal(r.body.adult_filtered, 1);
    r = await s.get('/v1/reddit/bulk/vrchat/rising?nsfw=1', KEYS.owner); assert.deepEqual(r.body.items.map(i => i.id), ['s', 'n']);
    r = await s.get('/v1/reddit/autocomplete?q=vrc', KEYS.owner); assert.deepEqual(r.body.items.map(i => i.value), ['VRChat']); assert.equal(r.body.via, 'reddit-app');
    assert.match(appCalls(s).at(-1).url, /subreddits\/search\.json\?raw_json=1&include_over_18=on&limit=10&q=vrc$/);
});

test('keine Zugangsdaten in Status, Antworten oder Protokoll; ungültige Köpfe werden verworfen', async () => {
    const s = mk({ env: ENV, routes: [TOKEN(), ABOUT, [/\/r\/lim\/hot/, { status: 429 }], [/\/r\/vrchat\/hot/, listing('a')]] });
    const out = [];
    for (const p of ['/v1/reddit/bulk/vrchat/hot', '/v1/reddit/bulk/lim/hot', '/v1/status', '/v1/providers']) out.push(JSON.stringify((await s.get(p, KEYS.owner)).body));
    out.push(JSON.stringify(s.logs));
    for (const v of [CID, HDR['X-Test-Kopf'], 'TOK1', UA, Buffer.from(CID + ':').toString('base64')]) assert.ok(!out.join('\n').includes(v), 'Wert tauchte auf: ' + v);
    const bad = mk({ env: { REDDIT_APP_HEADERS: JSON.stringify({ Authorization: 'x', Cookie: 'y', 'User-Agent': 'z', 'X-Ok': 'ja', 'Bad Name': 'q' }) } });
    assert.deepEqual(bad.cfg.redditApp.headers, { 'X-Ok': 'ja' });
    assert.ok(bad.cfg.warnings.every(w => !/Authorization: x|=y/.test(w)));
    assert.deepEqual(mk({ env: { REDDIT_APP_HEADERS: '{kaputt' } }).cfg.redditApp.headers, {});
});
