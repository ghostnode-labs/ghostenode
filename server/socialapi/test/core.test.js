// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/* Kern: Modelle, Feed-Leser, Einstellungen, Zwischenspeicher (Speicher/SQLite/Dateien/Redis-Attrappe), Abrufe nach außen. Kein Netz. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'); const os = require('os'); const path = require('path'); const net = require('net');
const M = require('../lib/model');
const { parseFeed } = require('../lib/feedxml');
const { load } = require('../lib/config');
const { createCache, respParse, respEncode } = require('../lib/cache');
const { createUpstream, ipBlocked, checkUrl, resolvePublic, httpsTransport } = require('../lib/upstream');
const { hash } = require('./helpers');

const tmp = () => fs.mkdtempSync(path.join(os.tmpdir(), 'gnsa-'));

test('Modell: Texte, Adressen, Zeiten, Zahlen', () => {
    assert.equal(M.text('  a\u0000b\u0007 ', 10), 'ab');
    assert.equal(M.text('😀😀😀', 2), '😀😀');
    assert.equal(M.text({ x: 1 }), '');
    assert.equal(M.httpsUrl('http://example.org/a'), '');
    assert.equal(M.httpsUrl('https://u:p@example.org/a'), '');
    assert.equal(M.httpsUrl('javascript:alert(1)'), '');
    assert.equal(M.httpsUrl('https://example.org/a b'), 'https://example.org/a%20b');
    assert.equal(M.iso(1764849600), '2025-12-04T12:00:00.000Z');
    assert.equal(M.iso('Mon, 30 Nov 2026 10:00:00 GMT'), '2026-11-30T10:00:00.000Z');
    assert.equal(M.iso('quatsch'), '');
    assert.equal(M.count('12'), 12); assert.equal(M.count(-1), null); assert.equal(M.count(undefined), null);
});
test('Modell: HTML wird zu reinem Text, Skripte verschwinden', () => {
    const t = M.htmlToText('<p>Hallo <b>Welt</b> &amp; mehr</p><script>alert(1)</script><p>Zeile&nbsp;2 &lt;img src=x onerror=1&gt;</p>');
    assert.ok(!t.includes('<') && !t.includes('alert'));
    assert.ok(t.startsWith('Hallo Welt & mehr'));
});
test('Modell: SocialPost hat immer alle Felder, Unbekanntes ist null/leer', () => {
    const p = M.post({ provider: 'reddit', id: 'abc', url: 'https://www.reddit.com/x', media: [M.media('image', 'http://unsicher.example/x.png'), M.media('bild', 'https://ok.example/x.png')], platform: { flair: 'a', Bad: 1, tief: { x: 1 } } });
    assert.deepEqual(Object.keys(p), ['provider', 'id', 'url', 'author', 'title', 'description', 'media', 'statistics', 'nsfw', 'created_at', 'source', 'lang', 'platform']);
    assert.equal(p.media.length, 1); assert.equal(p.media[0].type, 'link');
    assert.deepEqual(p.statistics, { likes: null, comments: null, shares: null, views: null });
    assert.deepEqual(p.platform, { flair: 'a' });
    assert.equal(p.nsfw, false);
});
test('Feed-Leser: RSS, Atom, keine DTD/Entitäten', () => {
    const rss = '<?xml version="1.0"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>r/VRChat</title>'
        + '<item><title>Neu &amp; gut</title><link>https://www.reddit.com/r/VRChat/comments/abc123/x/</link><pubDate>Mon, 30 Nov 2026 10:00:00 GMT</pubDate><dc:creator>/u/anna</dc:creator>'
        + '<media:thumbnail url="https://preview.redd.it/x.jpg?a=1&amp;b=2"/><description><![CDATA[<p>Hi</p>]]></description></item></channel></rss>';
    const f = parseFeed(rss);
    assert.equal(f.title, 'r/VRChat'); assert.equal(f.entries.length, 1);
    assert.deepEqual([f.entries[0].title, f.entries[0].author, f.entries[0].image], ['Neu & gut', '/u/anna', 'https://preview.redd.it/x.jpg?a=1&b=2']);
    const atom = '<feed xmlns="http://www.w3.org/2005/Atom"><title>K</title><entry><id>yt:video:x</id><title>A</title><link rel="alternate" href="https://example.org/a"/><author><name>Bob</name><uri>https://example.org/bob</uri></author><published>2026-11-29T08:00:00+00:00</published></entry></feed>';
    const a = parseFeed(atom).entries[0];
    assert.deepEqual([a.id, a.link, a.author, a.authorUrl], ['yt:video:x', 'https://example.org/a', 'Bob', 'https://example.org/bob']);
    assert.throws(() => parseFeed('<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x;</title></item></channel></rss>'), /DTD/);
    assert.throws(() => parseFeed('<html><body>Anmelden</body></html>'), /kein RSS/);
});
test('Einstellungen: Aufrufer nur mit gültigem Eintrag, Vorgaben sicher', () => {
    const c = load({ SOCIALAPI_CLIENT_WEB: 'read,adult:' + hash('x'), SOCIALAPI_CLIENT_BAD: 'read:kurz', SOCIALAPI_CLIENT_NIX: 'quatsch:' + hash('y'), SOCIALAPI_TTL_REDDIT_FEED: '5', SOCIALAPI_TTL_X_FEED: '999999', SOCIALAPI_MASTODON_DEFAULT: 'Social.Example.org' });
    assert.deepEqual(c.clients.map(x => x.name), ['web']);
    assert.equal(c.warnings.length, 2);
    assert.equal(c.ttl.reddit.feed, 30); assert.equal(c.ttl.x.feed, 86400);
    assert.equal(c.reddit.openrss, 'besitzerin'); assert.equal(c.host, '127.0.0.1'); assert.equal(c.port, 18094);
    assert.equal(c.mastodon.defaultHost, 'social.example.org');
    assert.equal(load({ SOCIALAPI_REDDIT_OPENRSS: 'irgendwas' }).reddit.openrss, 'besitzerin');
    assert.equal(load({ SOCIALAPI_REDDIT_OPENRSS: 'alle' }).reddit.openrss, 'besitzerin');
    assert.equal(load({ SOCIALAPI_REDDIT_DIREKT: 'alle' }).reddit.direkt, 'aus'); assert.equal(load({}).reddit.direkt, 'aus');
    assert.deepEqual([load({}).redditapis.mode, load({ REDDITAPIS_KEY: 'k' }).redditapis.mode, load({ REDDITAPIS_KEY: 'k', SOCIALAPI_REDDITAPIS: 'alle' }).redditapis.mode, load({ REDDITAPIS_KEY: 'k', SOCIALAPI_REDDITAPIS: 'aus' }).redditapis.mode], ['aus', 'besitzerin', 'aus', 'aus']);
    assert.equal(load({ SOCIALAPI_ADULT: '0' }).adult, false);
    assert.ok(load({}).warnings.some(w => /Kein Aufrufer/.test(w)));
});
for (const backend of ['memory', 'sqlite', 'files']) {
    test('Zwischenspeicher (' + backend + '): frisch, alt, weg, Präfix löschen, aufräumen', async () => {
        const dir = backend === 'memory' ? '' : tmp(); let t = 1e12;
        const c = createCache({ backend, dir, now: () => t });
        assert.equal(c.backend, backend);
        assert.equal(await c.get('a|1'), null);
        await c.set('a|1', { x: 1 }, 60, 120); await c.set('a|2', { x: 2 }, 60, 0); await c.set('b|1%_', { x: 3 }, 60, 0);
        let e = await c.get('a|1'); assert.deepEqual([e.value, e.fresh, e.age, e.ttl], [{ x: 1 }, true, 0, 60]);
        t += 61000; e = await c.get('a|1'); assert.equal(e.fresh, false); assert.equal(e.age, 61);
        assert.equal(await c.get('a|2'), null);                       // ohne Nachlauf nach Ablauf weg
        t += 120000; assert.equal(await c.get('a|1'), null);           // Nachlauf vorbei
        await c.purge(); await c.set('a|3', 1, 60, 0); await c.set('a|4', 2, 60, 0); await c.set('b|1%_', 3, 60, 0);
        assert.equal(await c.delPrefix('a|'), 2);
        assert.equal(await c.get('a|3'), null); assert.equal((await c.get('b|1%_')).value, 3);
        t += 61000; await c.purge();
        const s = await c.stats(); assert.equal(s.memory, 0); if (backend !== 'memory') assert.equal(s.stored, 0);
        c.close();
        if (dir) fs.rmSync(dir, { recursive: true, force: true });
    });
}
test('Zwischenspeicher: zweite Instanz (anderer Worker) sieht den Eintrag über die Datei', async () => {
    const dir = tmp(), a = createCache({ dir }), b = createCache({ dir });
    await a.set('k', { v: 1 }, 60, 0);
    assert.deepEqual((await b.get('k')).value, { v: 1 });
    a.close(); b.close(); fs.rmSync(dir, { recursive: true, force: true });
});
test('RESP: Kodieren und Lesen (auch unvollständige Daten)', () => {
    assert.equal(respEncode(['SET', 'k', 'wört']).toString(), '*3\r\n$3\r\nSET\r\n$1\r\nk\r\n$5\r\nwört\r\n');
    assert.deepEqual(respParse(Buffer.from('+OK\r\n')), ['OK', 5]);
    assert.deepEqual(respParse(Buffer.from('$-1\r\n')), [null, 5]);
    assert.equal(respParse(Buffer.from('$5\r\nab')), null);
    assert.deepEqual(respParse(Buffer.from('*2\r\n$1\r\n0\r\n*1\r\n$1\r\na\r\n'))[0], ['0', ['a']]);
    assert.ok(respParse(Buffer.from('-ERR nein\r\n'))[0] instanceof Error);
});
test('Zwischenspeicher über Redis-Protokoll (Attrappe auf 127.0.0.1, kein echtes Redis)', async () => {
    const data = new Map(); let authed = false;
    const srv = net.createServer(s => { let buf = Buffer.alloc(0); s.on('data', d => { buf = Buffer.concat([buf, d]); for (let r; (r = respParse(buf)); ) { buf = buf.subarray(r[1]); const [c, ...a] = r[0]; let out;
        if (c === 'AUTH') { authed = a[a.length - 1] === 'geheim'; out = authed ? '+OK\r\n' : '-ERR falsch\r\n'; }
        else if (!authed) out = '-NOAUTH\r\n';
        else if (c === 'SET') { data.set(a[0], a[1]); out = '+OK\r\n'; }
        else if (c === 'GET') out = data.has(a[0]) ? '$' + Buffer.byteLength(data.get(a[0])) + '\r\n' + data.get(a[0]) + '\r\n' : '$-1\r\n';
        else if (c === 'DEL') { let n = 0; for (const k of a) if (data.delete(k)) n++; out = ':' + n + '\r\n'; }
        else if (c === 'SCAN') { const pre = a[2].replace(/\*$/, '').replace(/\\(.)/g, '$1'); const ks = [...data.keys()].filter(k => k.startsWith(pre)); out = '*2\r\n$1\r\n0\r\n*' + ks.length + '\r\n' + ks.map(k => '$' + Buffer.byteLength(k) + '\r\n' + k + '\r\n').join(''); }
        else if (c === 'DBSIZE') out = ':' + data.size + '\r\n';
        else out = '-ERR unbekannt\r\n';
        s.write(out); } }); });
    await new Promise(r => srv.listen(0, '127.0.0.1', r));
    const c = createCache({ redisUrl: 'redis://:geheim@127.0.0.1:' + srv.address().port + '/0', memMax: 1 });
    assert.equal(c.backend, 'redis');
    await c.set('v1|reddit|feed|a', { n: 1 }, 60, 0); await c.set('v1|reddit|feed|b', { n: 2 }, 60, 0);
    assert.ok([...data.keys()].every(k => k.startsWith('gnsa:')));
    assert.deepEqual((await c.get('v1|reddit|feed|a')).value, { n: 1 });        // nicht mehr im Arbeitsspeicher (memMax 1) → kommt aus „Redis“
    assert.equal(await c.delPrefix('v1|reddit|'), 2);
    assert.equal(data.size, 0);
    c.close(); await new Promise(r => srv.close(r));
});
test('Abruf nach außen: nur öffentliche https-Adressen', async () => {
    for (const ip of ['127.0.0.1', '10.0.0.5', '172.16.1.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', '::', 'fe80::1', 'fd12::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::7f00:1', 'kein-ip']) assert.equal(ipBlocked(ip), true, ip);
    for (const ip of ['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111']) assert.equal(ipBlocked(ip), false, ip);
    for (const u of ['http://example.org/', 'https://127.0.0.1/', 'https://[::1]/', 'https://localhost/', 'https://intern/', 'https://a.local/', 'https://u:p@example.org/', 'https://example.org:8443/', 'ftp://example.org/', 'https://example.org./']) assert.throws(() => checkUrl(u), u);
    assert.equal(checkUrl('https://example.org/a?b=1').hostname, 'example.org');
    await assert.rejects(resolvePublic('boese.example', async () => [{ address: '93.184.216.34', family: 4 }, { address: '10.0.0.1', family: 4 }]), /internes oder privates/);   // EINE private Adresse reicht zum Ablehnen
    await assert.rejects(resolvePublic('weg.example', async () => { throw new Error('ENOTFOUND'); }), /nicht auflösbar/);
    assert.equal((await resolvePublic('gut.example', async () => [{ address: '93.184.216.34', family: 4 }])).length, 1);
    await assert.rejects(httpsTransport('https://intern.example/x', { lookup: async () => [{ address: '127.0.0.1', family: 4 }] }), /internes oder privates/);   // verbindet gar nicht erst
});
test('Abruf nach außen: Weiterleitungen einzeln geprüft, Zugangsdaten nie an fremde Rechner', async () => {
    const seen = [];
    const up = createUpstream({ transport: async (url, o) => { seen.push([url, o.headers.Authorization || '']);
        if (url === 'https://a.example.org/1') return { status: 302, headers: { location: 'https://b.example.net/2' }, body: Buffer.from('') };
        if (url === 'https://a.example.org/intern') return { status: 302, headers: { location: 'https://127.0.0.1/geheim' }, body: Buffer.from('') };
        if (url === 'https://a.example.org/http') return { status: 301, headers: { location: 'http://b.example.net/' }, body: Buffer.from('') };
        if (url === 'https://a.example.org/schleife') return { status: 302, headers: { location: '/schleife' }, body: Buffer.from('') };
        return { status: 200, headers: {}, body: Buffer.from('{"ok":1}') }; } });
    const r = await up.request('t', 'https://a.example.org/1', { headers: { Authorization: 'Bearer geheim' } });
    assert.deepEqual(r.data, { ok: 1 });
    assert.deepEqual(seen, [['https://a.example.org/1', 'Bearer geheim'], ['https://b.example.net/2', '']]);
    await assert.rejects(up.request('t', 'https://a.example.org/intern'), e => e.code === 'upstream_error' && !/127\.0\.0\.1|geheim/.test(e.message));
    await assert.rejects(up.request('t', 'https://a.example.org/http'), e => e.code === 'upstream_error');
    await assert.rejects(up.request('t', 'https://a.example.org/schleife'), /Weiterleitungen/);
});
test('Abruf nach außen: Bremse je Anbieter, Sicherung mit wachsender Pause, Retry-After', async () => {
    let t = 1e12, status = 500, n = 0;
    const up = createUpstream({ now: () => t, perMin: { langsam: 2 }, transport: async () => { n++; return { status, headers: status === 429 ? { 'retry-after': '120' } : {}, body: Buffer.from('{}') }; } });
    for (let i = 0; i < 5; i++) await assert.rejects(up.request('p', 'https://a.example.org/x'), e => e.code === 'upstream_error');
    await assert.rejects(up.request('p', 'https://a.example.org/x'), e => e.code === 'provider_paused' && e.retry_after === 60);
    assert.equal(n, 5);                                                    // Sicherung offen: kein Abruf mehr
    assert.equal(up.state()['p|a.example.org'].open, true);
    t += 61000; await assert.rejects(up.request('p', 'https://a.example.org/x'), e => e.code === 'upstream_error');   // ein Versuch, wieder Fehler …
    await assert.rejects(up.request('p', 'https://a.example.org/x'), e => e.code === 'provider_paused' && e.retry_after === 120);   // … Pause verdoppelt
    t += 121000; status = 200; assert.equal((await up.request('p', 'https://a.example.org/x')).status, 200);
    assert.equal(up.state()['p|a.example.org'], undefined);                // nach Erfolg zurückgesetzt
    status = 429; await assert.rejects(up.request('p', 'https://b.example.org/x'), e => e.status === 429 && e.retry_after === 120);
    await assert.rejects(up.request('p', 'https://b.example.org/x'), e => e.code === 'provider_paused');
    status = 200; await up.request('langsam', 'https://c.example.org/'); await up.request('langsam', 'https://c.example.org/');
    await assert.rejects(up.request('langsam', 'https://c.example.org/'), e => e.code === 'upstream_budget' && e.retry_after > 0);
    t += 31000; await up.request('langsam', 'https://c.example.org/');     // nach 30 s wieder ein Abruf frei
});
test('Abruf nach außen: Fehlertexte nennen weder Adresse noch Schlüssel', async () => {
    const up = createUpstream({ transport: async () => { throw new Error('connect ECONNREFUSED https://api.example.org/x?key=GEHEIM123'); } });
    await assert.rejects(up.request('p', 'https://api.example.org/x?key=GEHEIM123'), e => e.code === 'upstream_error' && !/GEHEIM|example/.test(e.message));
    const up2 = createUpstream({ transport: async () => ({ status: 403, headers: {}, body: Buffer.from('{"error":"key GEHEIM123 invalid"}') }) });
    await assert.rejects(up2.request('p', 'https://api.example.org/x?key=GEHEIM123'), e => e.code === 'provider_refused' && !/GEHEIM/.test(e.message));
});
