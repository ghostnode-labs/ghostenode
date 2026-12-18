// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// Einzel-Tests: Token-Prüfung (gnw1), Protokoll (Protobuf, Rahmen, Sprachpakete), Signatur der Webseiten-Aufrufe, Einstellungen.
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('crypto');
const Token = require('../lib/token');
const P = require('../lib/proto');
const { sign, Site } = require('../lib/site');
const { config } = require('../app');

const SEC = 'test-token-' + crypto.randomBytes(24).toString('hex');
const AUD = 'voiceweb.example.org';
const now = 1_800_000_000;
const pl = (o = {}) => ({ v: 1, uid: 12, ch: 3, mch: 5, iat: now, exp: now + 60, jti: 'abcdefghijklmnop0123', aud: AUD, ...o });

test('Token: gültig → Payload', () => {
    const r = Token.verify(Token.make(pl(), SEC), SEC, AUD, now + 10);
    assert.equal(r.ok, true); assert.equal(r.p.uid, 12); assert.equal(r.p.mch, 5);
});
test('Token: abgelaufen, falscher Empfänger, falscher Schlüssel, verändert, Zukunft, zu lange Laufzeit', () => {
    assert.equal(Token.verify(Token.make(pl(), SEC), SEC, AUD, now + 61).why, 'expired');
    assert.equal(Token.verify(Token.make(pl(), SEC), SEC, 'anderer.example.org', now).why, 'aud');
    assert.equal(Token.verify(Token.make(pl(), 'x'.repeat(40)), SEC, AUD, now).why, 'mac');
    const t = Token.make(pl(), SEC); const parts = t.split('.');
    const forged = 'gnw1.' + Token.b64u(Buffer.from(JSON.stringify(pl({ uid: 1 })))) + '.' + parts[2];
    assert.equal(Token.verify(forged, SEC, AUD, now).why, 'mac', 'anderes Konto mit alter Signatur');
    assert.equal(Token.verify(Token.make(pl({ iat: now + 100, exp: now + 160 }), SEC), SEC, AUD, now).why, 'time');
    assert.equal(Token.verify(Token.make(pl({ exp: now + 3600 }), SEC), SEC, AUD, now).why, 'time');
});
test('Token: Format, fehlende Felder, zu kurzer Schlüssel, gnv1 nicht verwechselbar', () => {
    assert.equal(Token.verify('', SEC, AUD, now).why, 'format');
    assert.equal(Token.verify('gnv1.' + Token.make(pl(), SEC).slice(5), SEC, AUD, now).why, 'format');
    assert.equal(Token.verify(Token.make(pl({ ch: 0 }), SEC), SEC, AUD, now).why, 'format');
    assert.equal(Token.verify(Token.make(pl({ jti: 'kurz' }), SEC), SEC, AUD, now).why, 'format');
    assert.equal(Token.verify(Token.make(pl({ v: 2 }), SEC), SEC, AUD, now).why, 'format');
    assert.equal(Token.verify(Token.make(pl(), SEC), 'kurz', AUD, now).why, 'config');
});
test('Token: jti nur einmal (SeenSet), Ablauf räumt auf, voller Speicher lehnt ab', () => {
    const s = new Token.SeenSet(2);
    assert.equal(s.add('a'.repeat(16), now + 60, now), true);
    assert.equal(s.add('a'.repeat(16), now + 60, now), false);
    assert.equal(s.add('b'.repeat(16), now + 60, now), true);
    assert.equal(s.add('c'.repeat(16), now + 60, now), false, 'voll → fail closed');
    assert.equal(s.add('c'.repeat(16), now + 60, now + 500), true, 'nach Ablauf wieder Platz');
});
test('Protokoll: Protobuf hin und zurück, unbekannte Felder übersprungen', () => {
    const b = P.encode('UserState', { session: 9, name: 'Ä€', channel_id: 5, self_mute: true });
    assert.deepEqual(P.decode('UserState', b), { session: 9, name: 'Ä€', channel_id: 5, self_mute: true });
    const extra = Buffer.concat([b, Buffer.from([0x78, 0x01])]);   // Feld 15 (varint) unbekannt
    assert.equal(P.decode('UserState', extra).session, 9);
    assert.throws(() => P.decode('UserState', Buffer.from([0x0a, 0x05, 0x41])), P.ProtoError);
});
test('Protokoll: Rahmen-Leser teilt und setzt zusammen, zu große Rahmen → Fehler', () => {
    const f1 = P.frame('Ping', { timestamp: 5 }), f2 = P.frame('UDPTunnel', Buffer.from([1, 2, 3]));
    const r = new P.FrameReader(); const all = Buffer.concat([f1, f2]);
    assert.equal(r.push(all.subarray(0, 4)).length, 0);
    const got = r.push(all.subarray(4));
    assert.deepEqual(got.map(f => f.name), ['Ping', 'UDPTunnel']);
    const big = Buffer.alloc(6); big.writeUInt16BE(1, 0); big.writeUInt32BE(5 * 1024 * 1024, 2);
    assert.throws(() => new P.FrameReader().push(big), P.ProtoError);
});
test('Protokoll: Sprachpaket Altformat (Opus, Endmarke, Mumble-Varints)', () => {
    for (const v of [0, 1, 127, 128, 16383, 16384, 2097151, 2097152, 268435455, 268435456, 4294967295]) assert.equal(P.mvarintDecode(P.mvarintEncode(v)).value, v);
    const opus = Buffer.from('opusdaten');
    const out = P.voiceOut(42, opus, true);
    assert.equal(out[0], 4 << 5, 'Typ Opus, Ziel 0');
    // Server-Richtung: Sitzung vorne einfügen
    const srv = Buffer.concat([out.subarray(0, 1), P.mvarintEncode(7), out.subarray(1)]);
    const v = P.voiceIn(srv);
    assert.deepEqual({ s: v.session, q: v.seq, e: v.end, o: v.opus.toString() }, { s: 7, q: 42, e: true, o: 'opusdaten' });
    assert.equal(P.voiceIn(Buffer.from([1 << 5, 0])), null, 'Ping/anderer Codec → null');
    assert.throws(() => P.voiceIn(Buffer.from([4 << 5, 7, 1, 50, 1])), P.ProtoError, 'abgeschnitten');
    assert.throws(() => P.voiceOut(1, Buffer.alloc(0x2000)), P.ProtoError, 'zu groß');
});
test('Webseite: Signatur wie vo_sync_sign (Zeit, Methode, Pfad, Inhalt), Schlüssel nie in der Adresse', async () => {
    const exp = crypto.createHmac('sha256', 'k'.repeat(40)).update('100\nPOST\nvoice/web/redeem\n{"token":"x"}').digest('hex');
    assert.equal(sign('k'.repeat(40), '100', 'post', 'voice/web/redeem', '{"token":"x"}'), exp);
    let seen = null;
    const s = new Site({ url: 'https://example.org/api.php', secret: 'k'.repeat(40), clock: () => 100, transport: async (u, h, raw) => { seen = { u, h, raw }; return { ok: true }; } });
    await s.redeem('x');
    assert.equal(seen.u, 'https://example.org/api.php?r=voice%2Fweb%2Fredeem');
    assert.equal(seen.h['X-GN-Voice-Signature'], exp);
    assert.ok(!seen.u.includes('k'.repeat(10)) && !JSON.stringify(seen.h).includes('k'.repeat(10)));
});
test('Einstellungen: Pflichtwerte, Schlüssel verschieden, Ziel-Adresse des Sprachservers (zweiter Host möglich)', () => {
    const base = { VOICEWEB_PUBLIC_HOST: 'voiceweb.example.org', VOICEWEB_ORIGINS: 'https://example.org', VOICEWEB_TOKEN_SECRET: 'a'.repeat(40), VOICEWEB_REDEEM_SECRET: 'b'.repeat(40), VOICEWEB_SITE_URL: 'https://example.org/api.php' };
    let r = config(base);
    assert.deepEqual(r.errs, []); assert.equal(r.c.mumbleHost, '127.0.0.1'); assert.equal(r.c.mumblePort, 64738); assert.equal(r.c.host, '127.0.0.1'); assert.equal(r.c.port, 18105);
    r = config({ ...base, VOICEWEB_MUMBLE_ADDR: 'voice.example.org:64738' }); assert.equal(r.c.mumbleHost, 'voice.example.org');
    assert.ok(config({ ...base, VOICEWEB_REDEEM_SECRET: 'a'.repeat(40) }).errs.some(e => /verschieden/.test(e)));
    assert.ok(config({ ...base, VOICEWEB_TOKEN_SECRET: 'kurz' }).errs.length);
    assert.ok(config({ ...base, VOICEWEB_ORIGINS: 'javascript:alert(1)' }).errs.length);
    assert.ok(config({ ...base, VOICEWEB_MUMBLE_ADDR: 'a b:1' }).errs.length);
});
