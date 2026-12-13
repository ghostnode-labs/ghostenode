// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* X über Nitter-RSS (Grauzone, nur Besitzerin): strenger RSS-Leser, Medien-Rückführung, Rückfall/Zurückstellung, Bremse je Instanz,
 * Konfiguration, Rechte. Nur nachgebildete Antworten, kein Netz, nie echte Instanzen oder Konten. */
const test = require('node:test');
const assert = require('node:assert/strict');
const { mk, KEYS, hash } = require('./helpers');
const N = require('../lib/providers/nitter');
const { load, nitterInstances } = require('../lib/config');

const enc = s => encodeURIComponent(s);
const b64 = s => Buffer.from(s).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const item = (id, x = {}) => {
    const o = Object.assign({ title: 'Text ' + id, creator: '@Artist_1', guid: String(id), link: 'https://nitter.example/Artist_1/status/' + id + '#m', pub: 'Tue, 01 Dec 2026 10:00:00 GMT',
        desc: '<p>Hallo #Fuchs &amp; mehr</p>\n<img src="https://nitter.example/pic/' + enc('media/P' + id + '.jpg') + '" style="max-width:250px;" />' }, x);
    return '<item>\n<title>' + o.title + '</title>\n<dc:creator>' + o.creator + '</dc:creator>\n<description><![CDATA[' + o.desc + ']]></description>\n<pubDate>' + o.pub
        + '</pubDate>\n<guid isPermaLink="false">' + o.guid + '</guid>\n<link>' + o.link + '</link>\n</item>';
};
const rss = (...items) => '<?xml version="1.0" encoding="UTF-8"?>\n<rss xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/" version="2.0">\n<channel>\n<title>A / @Artist_1</title>\n'
    + items.join('\n') + '\n</channel>\n</rss>\n';
const ENV = { SOCIALAPI_NITTER: 'besitzerin', SOCIALAPI_NITTER_INSTANCES: 'a.example,b.example' };

test('Nitter: Konfiguration – nur gültige Rechnernamen, höchstens 10, Vorgabe aus, kein „alle“', () => {
    const w = [];
    assert.deepEqual(nitterInstances('nitter.example, https://B.Example/ ,a.example,a.example http://c.example 10.0.0.1 x localhost evil.local d.example:8443 e.example/path', w),
        ['nitter.example', 'b.example', 'a.example']);
    assert.equal(w.length, 7);
    assert.equal(nitterInstances(Array.from({ length: 12 }, (_, i) => 'n' + i + '.example').join(',')).length, 10);
    let c = load({});
    assert.deepEqual([c.nitter.mode, c.nitter.instances, c.nitter.intervalMs], ['aus', [], 2000]);
    c = load({ SOCIALAPI_NITTER: 'alle', SOCIALAPI_NITTER_INSTANCES: 'a.example', SOCIALAPI_NITTER_INTERVAL_MS: '100' });
    assert.deepEqual([c.nitter.mode, c.nitter.instances, c.nitter.intervalMs], ['besitzerin', ['a.example'], 2000]);   // „alle“ gibt es nicht; nie schneller als 2 s
    assert.equal(load({ SOCIALAPI_NITTER: 'an' }).nitter.mode, 'besitzerin');
});

test('Nitter: RSS-Leser – gültig, kaputt, riesig, DTD/Entitäten, fremdes Format', () => {
    const items = N.parseRss(rss(item(1000001), item(1000002, { title: 'A &lt;b&gt; &amp;amp; &#x1F98A; &nbsp;' })));
    assert.equal(items.length, 2);
    assert.deepEqual([items[0].guid, items[0].creator, items[0].pubDate], ['1000001', '@Artist_1', 'Tue, 01 Dec 2026 10:00:00 GMT']);
    assert.equal(items[1].title, 'A <b> &amp; 🦊 &nbsp;');   // nur feste Entitäten, keine Doppel-Auflösung, unbekannte bleiben wörtlich
    for (const bad of ['', 'kein xml', '<html><body>Bot-Schutz</body></html>', '<rss><item></item>', '{"ok":true}',
        '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x;</title></item></channel></rss>',
        '<rss><channel><!ENTITY a "b"></channel></rss>', '<?xml version="1.0"?><?xml-stylesheet href="x"?><rss><channel></channel></rss>',
        '<rss><channel>' + 'x'.repeat(2 * 1024 * 1024 + 10) + '</channel></rss>']) {
        assert.throws(() => N.parseRss(bad), e => e.status === 502, bad.slice(0, 40));
    }
    // verschachtelte Tags in einem Textfeld ⇒ Feld leer (kein HTML außerhalb von CDATA)
    const odd = N.parseRss(rss(item(1000003, { title: '<b>x</b>', creator: '<![CDATA[@a]]><![CDATA[b]]>' })));
    assert.deepEqual([odd[0].title, odd[0].creator], ['', '']);
    assert.equal(N.parseRss(rss(...Array.from({ length: 150 }, (_, i) => item(2000000 + i)))).length, 100);
});

test('Nitter: Medienadressen → pbs.twimg.com / video.twimg.com, sonst verworfen', () => {
    const P = 'https://nitter.example';
    assert.equal(N.originalOf(P + '/pic/' + enc('media/AbC_1.jpg')), 'https://pbs.twimg.com/media/AbC_1.jpg');
    assert.equal(N.originalOf('/pic/' + enc('media/AbC.jpg?format=jpg&name=small&evil=1')), 'https://pbs.twimg.com/media/AbC.jpg?format=jpg&name=small');
    assert.equal(N.originalOf(P + '/pic/orig/' + enc('media/AbC.jpg')), 'https://pbs.twimg.com/media/AbC.jpg?name=orig');
    assert.equal(N.originalOf(P + '/pic/enc/' + b64('media/Enc.png')), 'https://pbs.twimg.com/media/Enc.png');
    assert.equal(N.originalOf(P + '/pic/orig/enc/' + b64('https://pbs.twimg.com/media/E2.jpg')), 'https://pbs.twimg.com/media/E2.jpg?name=orig');
    assert.equal(N.originalOf(P + '/pic/' + enc('video.twimg.com/tweet_video/G.mp4')), 'https://video.twimg.com/tweet_video/G.mp4');
    assert.equal(N.originalOf(P + '/pic/' + enc('ext_tw_video_thumb/1/pu/img/t.jpg')), 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/t.jpg');
    assert.equal(N.originalOf(P + '/video/ABCDEF1234567/' + enc('https://video.twimg.com/ext_tw_video/1/pu/vid/720/v.mp4?tag=12')), 'https://video.twimg.com/ext_tw_video/1/pu/vid/720/v.mp4?tag=12');
    assert.equal(N.originalOf(P + '/video/enc/ABCDEF1234567/' + b64('https://video.twimg.com/amplify_video/1/vid/v.mp4')), 'https://video.twimg.com/amplify_video/1/vid/v.mp4');
    for (const bad of [P + '/pic/' + enc('https://evil.example/x.jpg'), P + '/pic/' + enc('http://pbs.twimg.com/media/a.jpg'), P + '/pic/' + enc('https://abs.twimg.com/a.jpg'),
        P + '/pic/' + enc('https://pbs.twimg.com.evil.example/a.jpg'), P + '/pic/' + enc('https://u:p@pbs.twimg.com/a.jpg'), P + '/pic/' + enc('https://pbs.twimg.com:8443/a.jpg'),
        P + '/pic/' + enc('media/../../x'), P + '/pic/' + enc('media/a b.jpg'), P + '/pic/' + enc('media/a".jpg'), P + '/pic/%E0%A4%A', P + '/pic/enc/!!!', P + '/video/sig/' + enc('https://pbs.twimg.com/a.mp4'),
        P + '/pic/' + enc('amplify_video/1/vid/x.mp4'), 'https://evil.example/x.jpg', 'javascript:alert(1)', 'data:image/png;base64,AAAA', P + '/other/a.jpg', '']) {
        assert.equal(N.originalOf(bad), '', bad);
    }
    const html = '<p>Text</p>\n<img src="https://n.example/pic/' + enc('media/A.jpg') + '" />\n<a href="https://n.example/a/status/1#m">\n<br>Video<br>\n  <img src="https://n.example/pic/' + enc('ext_tw_video_thumb/1/pu/img/t.jpg') + '" style="max-width:250px;" />\n</a>'
        + '\n<video poster="https://n.example/pic/' + enc('tweet_video_thumb/G.jpg') + '" autoplay muted loop style="max-width:250px;">\n  <source src="https://n.example/pic/' + enc('video.twimg.com/tweet_video/G.mp4') + '" type="video/mp4"></video>'
        + '\n<img src="https://evil.example/x.jpg" /><img src="https://n.example/pic/' + enc('https://evil.example/y.jpg') + '" />'
        + '\n<hr/>\n<blockquote><img src="https://n.example/pic/' + enc('media/QUOTE.jpg') + '" /></blockquote>';
    const m = N.mediaOfHtml(html);
    assert.deepEqual(m.map(x => [x.type, x.url]), [['image', 'https://pbs.twimg.com/media/A.jpg'], ['image', 'https://pbs.twimg.com/ext_tw_video_thumb/1/pu/img/t.jpg'], ['gif', 'https://video.twimg.com/tweet_video/G.mp4']]);
    assert.match(m[1].alt, /nur Vorschaubild/);
    assert.equal(m[2].preview, 'https://pbs.twimg.com/tweet_video_thumb/G.jpg');
});

test('Nitter: Beitrag – nur Text (entschärft), Adresse bei x.com, 18+ unbekannt ⇒ nsfw, Reposts raus', () => {
    const [a, rt, bad, old] = N.parseRss(rss(item(1000001, { desc: '<p>Hallo <b>#Fuchs</b> &lt;script&gt;alert(1)&lt;/script&gt;<script>x()</script> <a href="javascript:x">#Wolf</a></p><img src="https://n.example/pic/' + enc('media/A.jpg') + '"/>' }),
        item(1000002, { title: 'RT by @Artist_1: fremd' }), item(1000003, { creator: '@böse name' }),
        item(1000004, { guid: 'https://nitter.example/Artist_1/status/1000004#m', title: 'Pinned: Image', desc: '<img src="/pic/' + enc('media/B.jpg') + '"/>' })));
    const p = N.postOf(a, 'a.example');
    assert.equal(p.url, 'https://x.com/Artist_1/status/1000001');
    assert.equal(p.description, 'Hallo #Fuchs ‹script>alert(1)‹/script> #Wolf');
    assert.ok(!/<[a-z]/i.test(p.description));
    assert.deepEqual([p.nsfw, p.platform.nsfw_known, p.platform.via, p.platform.instance, p.author.handle, p.tags], [true, false, 'nitter', 'a.example', '@Artist_1', ['fuchs', 'wolf']]);
    assert.equal(p.created_at, '2026-12-01T10:00:00.000Z');
    assert.equal(N.postOf(rt, 'a.example'), null);
    assert.equal(N.postOf(bad, 'a.example'), null);
    const o = N.postOf(old, 'a.example');
    assert.deepEqual([o.id, o.description, o.platform.pinned, o.media[0].url], ['1000004', '', true, 'https://pbs.twimg.com/media/B.jpg']);
});

test('Nitter: nur der Besitzerin-Schlüssel der Webseite – nie Bot (auch nicht mit grauzone), nie andere; ohne 18+ nichts', async () => {
    const BOTOWNER = 'bto-' + 'e'.repeat(40);
    const s = mk({ env: Object.assign({ SOCIALAPI_CLIENT_BOTOWNER: 'read,adult,grauzone:' + hash(BOTOWNER) }, ENV), routes: [[/^https:\/\/a\.example\//, { text: rss(item(1000001)), headers: { 'min-id': 'CUR_1-x' } }]] });
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain, BOTOWNER]) assert.equal((await s.get('/v1/nitter/feed/Artist_1?adult=1', k)).body.error.code, 'grauzone_only');
    assert.equal(s.calls.length, 0);
    let r = await s.get('/v1/nitter/feed/Artist_1', KEYS.owner);   // ohne adult=1: RSS hat kein Kennzeichen ⇒ alles 18+ ⇒ gefiltert
    assert.deepEqual([r.status, r.body.items.length, r.body.adult_filtered], [200, 0, 1]);
    r = await s.get('/v1/nitter/feed/Artist_1?adult=1&type=media', KEYS.owner);
    assert.equal(r.status, 200);
    assert.equal(r.body.items[0].media[0].url, 'https://pbs.twimg.com/media/P1000001.jpg');
    assert.ok(s.calls.every(c => c.url.startsWith('https://a.example/')));
    assert.ok(s.calls.some(c => c.url === 'https://a.example/artist_1/media/rss'));
    assert.equal(r.body.cursor, 'CUR_1-x');
    // Not-Aus: keine 18+-Abrufe
    await s.post('/v1/admin/panic', { on: true });
    assert.equal((await s.get('/v1/nitter/feed/other?adult=1', KEYS.owner)).body.error.code, 'adult_paused');
    // aus ohne Instanzen / mit Freigabe aus
    for (const env of [{ SOCIALAPI_NITTER: 'besitzerin' }, { SOCIALAPI_NITTER: 'aus', SOCIALAPI_NITTER_INSTANCES: 'a.example' }]) {
        const t = mk({ env });
        assert.equal((await t.get('/v1/nitter/feed/x?adult=1', KEYS.owner)).body.error.code, 'provider_not_configured');
    }
});

test('Nitter: Rückfall über Instanzen, Zurückstellung, Status, alle 404 ⇒ nicht gefunden', async () => {
    let aMode = 'html';
    const s = mk({ env: Object.assign({}, ENV, { SOCIALAPI_NITTER_INSTANCES: 'a.example,b.example,c.example' }), routes: [
        [/^https:\/\/a\.example\//, () => aMode === 'html' ? { text: '<html>Bitte Captcha lösen</html>' } : { text: rss(item(1000009)) }],
        [/^https:\/\/b\.example\//, { status: 403, text: 'RSS feed is disabled' }],
        [/^https:\/\/c\.example\/artist_1\/rss/, { text: rss(item(1000001)) }],
        [/^https:\/\/c\.example\/nobody\/rss/, { status: 404, text: 'User "nobody" not found' }],
    ] });
    let r = await s.get('/v1/nitter/feed/Artist_1?adult=1', KEYS.owner);
    assert.equal(r.status, 200);
    assert.deepEqual(s.calls.map(c => new URL(c.url).hostname), ['a.example', 'b.example', 'c.example']);
    let st = (await s.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'nitter');
    assert.deepEqual(st.instances.map(i => [i.host, i.state, i.error]), [['a.example', 'zurueckgestellt', 'no_rss'], ['b.example', 'zurueckgestellt', 'http_403'], ['c.example', 'ok', '']]);
    assert.ok(st.instances[0].retry_after > 500 && st.instances[0].last_fail);
    assert.equal(st.access, 'besitzerin');
    assert.ok(!JSON.stringify(st).includes('artist'));   // Status ohne Konto- oder Suchnamen
    // zurückgestellte Instanzen werden übersprungen; c antwortet 404 ⇒ 404 (kurz gemerkt)
    s.calls.length = 0;
    r = await s.get('/v1/nitter/feed/nobody?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code], [404, 'not_found']);
    assert.deepEqual(s.calls.map(c => new URL(c.url).hostname), ['c.example']);
    // nach der Rückstellzeit ist a wieder dran (und liefert jetzt RSS)
    aMode = 'rss'; s.clock.t += 11 * 60000; s.calls.length = 0;
    r = await s.get('/v1/nitter/feed/someone?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.items[0].id, s.calls.length], [200, '1000009', 1]);
    // alle zurückgestellt ⇒ 503 mit Wartezeit, ohne Abruf
    const t = mk({ env: ENV, routes: [[/^https:\/\//, { status: 500, text: 'x' }]] });
    assert.equal((await t.get('/v1/nitter/feed/a1?adult=1', KEYS.owner)).body.error.code, 'upstream_error');
    t.calls.length = 0;
    r = await t.get('/v1/nitter/feed/a2?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code, t.calls.length], [503, 'provider_paused', 0]);
    assert.ok(r.body.error.retry_after > 0);
});

test('Nitter: Zeitüberschreitung und Weiterleitung ⇒ nächste Instanz; nie einer Weiterleitung folgen', async () => {
    const s = mk({ env: ENV, routes: [
        [/^https:\/\/a\.example\//, () => { throw require('../lib/model').err(504, 'upstream_timeout', 'zu langsam'); }],
        [/^https:\/\/b\.example\//, { status: 302, headers: { location: 'https://evil.example/' }, text: '' }],
    ] });
    const r = await s.get('/v1/nitter/feed/abc?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code], [502, 'upstream_error']);
    assert.ok(!s.calls.some(c => c.url.includes('evil.example')));
    const st = (await s.get('/v1/providers', KEYS.owner)).body.providers.find(p => p.id === 'nitter');
    assert.deepEqual(st.instances.map(i => i.error), ['timeout', 'upstream_error']);
});

test('Nitter: höchstens 1 Abruf je 2 s und Instanz; Hashtag-Suche mit Filtern, Cursor, geteilter Zwischenspeicher', async () => {
    const s = mk({ env: Object.assign({}, ENV, { SOCIALAPI_NITTER_INSTANCES: 'a.example' }), routes: [[/^https:\/\/a\.example\//, url => ({ text: rss(item(1000000 + s.calls.length)), headers: { 'min-id': 'C' + s.calls.length } })]] });
    for (const n of ['a1', 'a2', 'a3']) assert.equal((await s.get('/v1/nitter/feed/' + n + '?adult=1', KEYS.owner)).status, 200);
    const at = s.calls.map(c => c.at);
    assert.ok(at[1] - at[0] >= 2000 && at[2] - at[1] >= 2000, at.join(','));
    // gleichzeitig: trotzdem Abstand
    s.calls.length = 0;
    const before = s.sleeps.length;
    await Promise.all(['b1', 'b2'].map(n => s.get('/v1/nitter/feed/' + n + '?adult=1', KEYS.owner)));
    const sl = s.sleeps.slice(before);
    assert.equal(s.calls.length, 2);
    assert.ok(sl.length === 2 && Math.abs(sl[1] - sl[0]) >= 2000, sl.join(','));   // jeder Abruf bekam einen eigenen Zeitpunkt
    // Hashtags
    s.calls.length = 0;
    let r = await s.get('/v1/nitter/search?type=hashtags&q=' + enc('#Wolf fox') + '&source=de&adult=1', KEYS.owner);
    assert.equal(r.status, 200);
    const u = new URL(s.calls[0].url);
    assert.deepEqual([u.pathname, u.searchParams.get('f'), u.searchParams.get('q'), u.searchParams.get('f-media'), u.searchParams.get('e-nativeretweets')], ['/search/rss', 'tweets', '(#fox OR #wolf) lang:de', 'on', 'on']);
    r = await s.get('/v1/nitter/search?type=hashtags&q=' + enc('fox #wolf') + '&source=DE&adult=1', KEYS.owner);   // gleiche Liste ⇒ ein Eintrag
    assert.deepEqual([r.body.cache.hit, s.calls.length], [true, 1]);
    r = await s.get('/v1/nitter/search?type=hashtags&q=fox&adult=1&cursor=' + r.body.cursor, KEYS.owner);
    assert.equal(new URL(s.calls[1].url).searchParams.get('cursor'), 'C1');
    for (const [qs, code] of [['q=a.b', 'bad_request'], ['q=fox&source=deu', 'bad_request'], ['q=' + Array.from({ length: 10 }, (_, i) => 'a'.repeat(25) + i).join('+'), 'query_too_long'], ['q=fox&cursor=' + enc('a b'), 'bad_request']]) {
        assert.equal((await s.get('/v1/nitter/search?type=hashtags&adult=1&' + qs, KEYS.owner)).body.error.code, code, qs);
    }
    assert.equal((await s.get('/v1/nitter/search?type=posts&q=x&adult=1', KEYS.owner)).body.error.code, 'bad_request');
    assert.equal((await s.get('/v1/nitter/post/1234567', KEYS.owner)).body.error.code, 'not_supported');
    assert.equal(s.calls.length, 2);
});

test('Nitter: zu große Antwort und fremde Medien-Rechner werden verworfen', async () => {
    const s = mk({ env: Object.assign({}, ENV, { SOCIALAPI_NITTER_INSTANCES: 'a.example' }), routes: [[/^https:\/\/a\.example\/big/, { text: rss('x'.repeat(2 * 1024 * 1024)) }],
        [/^https:\/\/a\.example\/ok/, { text: rss(item(1000001, { desc: '<p>x</p><img src="https://evil.example/a.jpg"/><video poster="x"><source src="https://a.example/pic/' + enc('https://evil.example/v.mp4') + '"></video>' })) }]] });
    assert.equal((await s.get('/v1/nitter/feed/big?adult=1', KEYS.owner)).body.error.code, 'upstream_error');
    s.clock.t += 11 * 60000;
    const r = await s.get('/v1/nitter/feed/ok?adult=1', KEYS.owner);
    assert.deepEqual(r.body.items[0].media, []);
    assert.equal((await s.get('/v1/nitter/feed/ok?adult=1&type=media', KEYS.owner)).body.items.length, 0);   // ohne Medien nicht im Medien-Reiter
});

// ------------------------------------------------------------------ eigene Instanz (127.0.0.1, ghostnode nitter install)

const { createUpstream } = require('../lib/upstream');
const LENV = { SOCIALAPI_NITTER: 'besitzerin', SOCIALAPI_NITTER_LOCAL: '127.0.0.1:18100', SOCIALAPI_NITTER_INSTANCES: 'a.example' };

test('Nitter lokal: Konfiguration – nur genau 127.0.0.1:<Port 1024–65535>, nie die GhostSocial API selbst', () => {
    const { nitterLocal } = require('../lib/config');
    assert.deepEqual(nitterLocal('127.0.0.1:18100'), { host: '127.0.0.1', port: 18100, id: '127.0.0.1:18100' });
    assert.equal(nitterLocal(''), null);
    assert.equal(nitterLocal(' 127.0.0.1:18100 ').port, 18100);   // Leerraum außen wird geduldet
    for (const bad of ['localhost:18100', '127.0.0.2:18100', '[::1]:18100', '::1:18100', '127.0.0.1:80', '127.0.0.1:65536', '127.0.0.1:018100', '127.0.0.1:18100/x', 'http://127.0.0.1:18100',
        '10.0.0.1:18100', '127.0.0.1', '127.0.0.1:', 'a.example:18100', '0x7f.1:18100', '127.0.0.1:18100,a.example']) {
        const w = [];
        assert.equal(nitterLocal(bad, w), null, bad);
        assert.equal(w.length, 1, bad);
    }
    let c = load({ SOCIALAPI_NITTER: 'besitzerin', SOCIALAPI_NITTER_LOCAL: '127.0.0.1:18100' });
    assert.deepEqual([c.nitter.local && c.nitter.local.port, c.nitter.instances, c.nitter.localBackoffMs], [18100, [], 60000]);
    c = load({ SOCIALAPI_NITTER_LOCAL: '127.0.0.1:18094', PORT: '18094' });
    assert.equal(c.nitter.local, null);
    assert.ok(c.warnings.some(w => /GhostSocial API selbst/.test(w)));
    // localhost-Namen bleiben in der Liste fremder Instanzen weiterhin verboten
    assert.deepEqual(nitterInstances('127.0.0.1:18100,localhost,a.example'), ['a.example']);
});

test('Nitter lokal: SSRF-Schutz bleibt – Ausnahme nur für Bremse „nitter“, http://127.0.0.1 und genau den Port', async () => {
    const pub = [], loc = [];
    const transport = async url => { pub.push(url); return { status: 200, headers: {}, body: Buffer.from('ok') }; };
    const loopbackTransport = async url => { loc.push(url); return url.endsWith('/weiter') ? { status: 302, headers: { location: 'http://127.0.0.1:18100/anders' }, body: Buffer.from('') } : { status: 200, headers: {}, body: Buffer.from('lokal') }; };
    const up = createUpstream({ transport, loopbackTransport, loopback: { bucket: 'nitter', port: 18100 } });
    const r = await up.request('nitter', 'http://127.0.0.1:18100/a/rss', { as: 'text' });
    assert.deepEqual([r.data, loc, pub], ['lokal', ['http://127.0.0.1:18100/a/rss'], []]);
    for (const [bucket, url] of [['reddit', 'http://127.0.0.1:18100/x'], ['pixiv', 'http://127.0.0.1:18100/x'], ['nitter', 'http://127.0.0.1:18101/x'], ['nitter', 'http://localhost:18100/x'],
        ['nitter', 'https://127.0.0.1:18100/x'], ['nitter', 'http://u:p@127.0.0.1:18100/x'], ['nitter', 'http://127.0.0.2:18100/x'], ['nitter', 'http://127.0.0.1/x'], ['nitter', 'http://[::1]:18100/x'],
        ['nitter', 'http://0x7f.1:18100/x'], ['nitter', 'http://a.example/x']]) {
        await assert.rejects(up.request(bucket, url, { as: 'text' }), e => e.status === 502, bucket + ' ' + url);
    }
    assert.equal(loc.length + pub.length, 1);   // nichts davon wurde abgerufen
    // auch eine Weiterleitung der eigenen Instanz zurück auf 127.0.0.1 wird nicht verfolgt
    await assert.rejects(up.request('nitter', 'http://127.0.0.1:18100/weiter', { as: 'text', redirects: 3 }), e => e.status === 502);
    assert.ok(!loc.includes('http://127.0.0.1:18100/anders'));
    // ohne Einstellung – oder mit einer anderen Bremse als „nitter“ – gibt es keine Ausnahme
    for (const lb of [null, { bucket: 'reddit', port: 18100 }, { bucket: 'nitter', port: 80 }, { bucket: 'nitter', port: '18100' }]) {
        const u2 = createUpstream({ transport, loopbackTransport, loopback: lb });
        await assert.rejects(u2.request(lb && lb.bucket || 'nitter', 'http://127.0.0.1:18100/a/rss', { as: 'text' }), e => e.status === 502, JSON.stringify(lb));
    }
    assert.equal(loc.length, 2);
});

test('Nitter lokal: echter http-Transport nur auf 127.0.0.1 – läuft, aus ⇒ offline', async () => {
    const httpMod = require('http');
    const srv = httpMod.createServer((req, res) => { res.writeHead(200, { 'Content-Type': 'application/rss+xml' }); res.end('<rss></rss>'); });
    await new Promise(r => srv.listen(0, '127.0.0.1', r));
    const port = srv.address().port;
    const { loopbackTransport } = require('../lib/upstream');
    const r = await loopbackTransport('http://127.0.0.1:' + port + '/x/rss', { headers: {} });
    assert.deepEqual([r.status, r.body.toString()], [200, '<rss></rss>']);
    await new Promise(r2 => srv.close(r2));
    await assert.rejects(loopbackTransport('http://127.0.0.1:' + port + '/x/rss', {}), e => e.offline === true && e.code === 'upstream_error' && !/127\.0\.0\.1/.test(e.message));
    await assert.rejects(loopbackTransport('http://10.0.0.1:' + port + '/x', {}), e => e.status === 502 && !e.offline);
});

test('Nitter lokal: eigene Instanz zuerst, fremde als Rückfall; Medien ⇒ pbs.twimg.com; Status ohne Konten', async () => {
    const own = 'http://127.0.0.1:18100';
    const s = mk({ env: LENV, routes: [
        [own + '/artist_1/rss', { text: rss(item(1000001, { link: own + '/Artist_1/status/1000001#m', desc: '<p>Hi</p><img src="' + own + '/pic/' + enc('media/L1.jpg') + '" /><video poster="' + own + '/pic/' + enc('tweet_video_thumb/G.jpg') + '"><source src="' + own + '/pic/' + enc('video.twimg.com/tweet_video/G.mp4') + '"></video>' })), headers: { 'min-id': 'L1' } }],
        [own + '/down/rss', () => { throw require('../lib/model').err(502, 'upstream_error', 'Eigene Instanz nicht erreichbar.', { offline: true }); }],
        [/^https:\/\/a\.example\/down\/rss/, { text: rss(item(1000002)) }],
    ] });
    let r = await s.get('/v1/nitter/feed/Artist_1?adult=1', KEYS.owner);
    assert.equal(r.status, 200);
    assert.deepEqual(s.calls.map(c => c.url), [own + '/artist_1/rss']);
    assert.deepEqual(r.body.items[0].media.map(m => m.url), ['https://pbs.twimg.com/media/L1.jpg', 'https://video.twimg.com/tweet_video/G.mp4']);
    assert.equal(r.body.items[0].url, 'https://x.com/Artist_1/status/1000001');
    assert.ok(!JSON.stringify(r.body.items).includes('127.0.0.1:18100/'));   // keine Adresse der eigenen Instanz in Medien/Links
    // eigene Instanz aus ⇒ fremde Instanz liefert, eigene kurz (60 s) zurückgestellt
    s.calls.length = 0;
    r = await s.get('/v1/nitter/feed/down?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.items[0].id], [200, '1000002']);
    assert.deepEqual(s.calls.map(c => new URL(c.url).host), ['127.0.0.1:18100', 'a.example']);
    const st = (await s.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'nitter');
    assert.equal(st.local, true);
    assert.match(st.hint, /eigene Instanz zuerst, dann 1 fremde/);
    assert.deepEqual(st.instances.map(i => [i.host, i.local, i.state, i.error]), [['127.0.0.1:18100', true, 'zurueckgestellt', 'offline'], ['a.example', false, 'ok', '']]);
    assert.ok(st.instances[0].retry_after <= 60 && st.instances[0].retry_after > 0);
    // nach 61 s ist die eigene wieder dran
    s.clock.t += 61000; s.calls.length = 0;
    await s.get('/v1/nitter/feed/artist_1?adult=1&type=statuses&x=1', KEYS.owner);
    // (Zwischenspeicher: gleicher Schlüssel ⇒ kein Abruf) – anderer Name holt wieder zuerst lokal
    await s.get('/v1/nitter/feed/other?adult=1', KEYS.owner);
    assert.equal(new URL(s.calls[0].url).host, '127.0.0.1:18100');
    // Freigabe und Rechte unverändert: nur der Besitzerin-Schlüssel
    for (const k of [KEYS.web, KEYS.bot, KEYS.plain]) assert.equal((await s.get('/v1/nitter/feed/x2?adult=1', k)).body.error.code, 'grauzone_only');
    // nur eigene Instanz (ohne fremde) reicht zum Einschalten; „aus“ bleibt aus
    const only = mk({ env: { SOCIALAPI_NITTER: 'besitzerin', SOCIALAPI_NITTER_LOCAL: '127.0.0.1:18100' } });
    assert.equal((await only.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'nitter').enabled, true);
    const off = mk({ env: { SOCIALAPI_NITTER: 'aus', SOCIALAPI_NITTER_LOCAL: '127.0.0.1:18100' } });
    assert.equal((await off.get('/v1/nitter/feed/x?adult=1', KEYS.owner)).body.error.code, 'provider_not_configured');
});

test('Nitter lokal: Gründe für die Webseite – kein Konto, gebremst, aus; fremde blockieren (410/451/403 ⇒ nie „nicht gefunden“)', async () => {
    const own = 'http://127.0.0.1:18100';
    let mode = 'nosess';
    const s = mk({ env: Object.assign({}, LENV, { SOCIALAPI_NITTER_INSTANCES: 'a.example,b.example,c.example' }), routes: [
        [own + '/', () => mode === 'nosess' ? { status: 429, text: '<html><body><div class="error-panel"><span>Instance has no auth tokens, or is fully rate limited.<br>Use <a href="x">another instance</a></span></div></body></html>' }
            : mode === 'limited' ? { status: 429, text: '<html>Instance has been rate limited.</html>' } : { status: 500, text: 'An error occurred' }],
        [/^https:\/\/a\.example\//, { status: 410, text: 'Gone' }],
        [/^https:\/\/b\.example\//, { status: 451, text: 'Unavailable For Legal Reasons' }],
        [/^https:\/\/c\.example\//, { status: 403, text: 'RSS feed is disabled' }],
    ] });
    let r = await s.get('/v1/nitter/feed/abc?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code, r.body.error.reason, r.body.error.public], [502, 'upstream_error', 'local_no_sessions', 'public_blocked']);
    assert.match(r.body.error.message, /kein X-Konto hinterlegt \(auf dem Server: ghostnode nitter konto\)/);
    assert.ok(!/127\.0\.0\.1|a\.example|abc/.test(JSON.stringify(r.body.error)), 'keine Adressen oder Namen im Fehler');
    let st = (await s.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'nitter');
    assert.deepEqual(st.instances.map(i => i.error), ['no_sessions', 'http_410', 'http_451', 'http_403']);
    // alle zurückgestellt ⇒ 503, Grund bleibt (eigene Instanz ohne Konto)
    r = await s.get('/v1/nitter/feed/abd?adult=1', KEYS.owner);
    assert.deepEqual([r.status, r.body.error.code, r.body.error.reason, r.body.error.public], [503, 'provider_paused', 'local_no_sessions', 'all_paused']);
    // gebremst / Fehler 500
    for (const [m, want, code] of [['limited', 'local_rate_limited', 'rate_limited'], ['broken', 'local_error', 'http_500']]) {
        mode = m; s.clock.t += 11 * 60000;
        r = await s.get('/v1/nitter/feed/n' + m + '?adult=1', KEYS.owner);
        assert.equal(r.body.error.reason, want, m);
        st = (await s.get('/v1/status', KEYS.owner)).body.providers.find(p => p.id === 'nitter');
        assert.equal(st.instances[0].error, code);
    }
    // nur fremde Instanzen: Grund public_blocked
    const p = mk({ env: ENV, routes: [[/^https:\/\//, { status: 410, text: 'Gone' }]] });
    r = await p.get('/v1/nitter/feed/abc?adult=1', KEYS.owner);
    assert.deepEqual([r.body.error.code, r.body.error.reason, r.body.error.public], ['upstream_error', 'public_blocked', 'public_blocked']);
    // die Bremse der Plattform (429 von fremden Instanzen) bleibt wie bisher: kein Abruf-Sturm
    assert.equal(p.calls.length, 2);
});
