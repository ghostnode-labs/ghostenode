// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B9 – Bilder, Sprachnachrichten, „schreibt gerade“ und Gruppen: node tools/tests/gchat_media_test.js [Filter]
// Echter Speicher, Kern und Ablauf je „Browser“ (IndexedDB im Speicher, gchat_fake.js), Schein-Briefkasten. Nur Testdaten.
// Mit GCHAT_APP_BACKEND=<App>/backend laufen zusätzlich die Rundläufe gegen die ECHTE Klasse Chat der App, in beide Richtungen.
'use strict';
const assert = require('assert');
const crypto = require('crypto');
const path = require('path');
const zlib = require('zlib');
const F = require('./gchat_fake.js');
const M = require('../../assets/js/gchat-media.js');

const A = F.U('a'), B = F.U('b'), C = F.U('c'), D = F.U('d');
const tests = [];
const t = (name, fn) => tests.push([name, fn]);
const rejects = async (fn, code) => { try { await fn(); } catch (e) { if (code) assert.strictEqual(e.code, code, e.stack); return e; } throw new Error('kein Fehler, erwartet ' + code); };

// ---------------------------------------------------------------- Testdaten
function crc(b) { let c, r = 0xffffffff; for (const x of b) { c = (r ^ x) & 0xff; for (let i = 0; i < 8; i++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; r = c ^ (r >>> 8); } return (r ^ 0xffffffff) >>> 0; }
function chunk(type, data) { const t0 = Buffer.from(type), o = Buffer.alloc(12 + data.length); o.writeUInt32BE(data.length, 0); t0.copy(o, 4); data.copy(o, 8); o.writeUInt32BE(crc(Buffer.concat([t0, data])), 8 + data.length); return o; }
function png(w, h, extra) {
    const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
    const raw = Buffer.alloc(Math.min(h, 64) * (1 + Math.min(w, 64) * 3), 7);
    return new Uint8Array(Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', ihdr), ...(extra || []), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]));
}
const webm = n => new Uint8Array(Buffer.concat([Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), crypto.randomBytes(n || 300)]));
const SVG = new Uint8Array(Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script></svg>'));
const HTML = new Uint8Array(Buffer.from('<!doctype html><script>alert(1)</script>                                   '));

const msgs = async (c, conv) => (await c.store.history(conv)).filter(m => !m.sys && !m.deleted);
const lines = async (c, conv) => (await c.store.history(conv)).filter(m => m.sys);
const last = async (c, conv) => (await msgs(c, conv)).slice(-1)[0];
async function pair() {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B);
    await a.chat.send(B, { text: 'hallo' });
    await b.sync();
    await b.chat.send(A, { text: 'zurück' });
    await a.sync();
    return { box, a, b };
}
/** drei Personen mit Browsern, die eine Gruppe von A teilen */
async function trio() {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), c = await F.client(box, C);
    const g = await a.chat.groups.create('Rudel', [B, C]);
    await b.sync(); await c.sync();
    return { box, a, b, c, gid: g.id, conv: 'g:' + g.id };
}
const bodies = (box, from) => box.calls.filter(x => x.a === 'send' && x.uid === from).flatMap(x => x.b.msgs);
/** ein Angreifer legt eine Zeile direkt in den Briefkasten */
const inject = (box, to, from, fromDev, body) => box.inbox.push({ id: box.nextId++, to, from, from_dev: fromDev, body, at: Math.floor(Date.now() / 1000) });

// ---------------------------------------------------------------- Bilder
t('Bild: nur Chiffretext beim Server, beim Empfang geprüft; Angaben wie die App; Löschen entfernt den Chiffretext', async () => {
    const { box, a, b } = await pair(), img = png(40, 30);
    await a.chat.sendImage(B, img, 'Ausblick');
    const [id, blob] = Object.entries(box.blobs)[0];
    assert.ok(!blob.data.includes(Buffer.from('PNG')) && blob.data.length === img.length + 16);
    assert.deepStrictEqual([...blob.allow].sort(), [A, B].sort());
    await b.sync();
    const m = await last(b, A);
    assert.deepStrictEqual(Object.keys(m.img).sort(), ['b', 'k', 'm', 'n', 's']);
    assert.strictEqual(m.text, 'Ausblick');
    const got = await b.chat.attachment(m);
    assert.strictEqual(got.mime, 'image/png');
    assert.deepStrictEqual(got.bytes, img);
    const put = box.calls.find(x => x.a === 'blob_put').b;
    assert.deepStrictEqual(Object.keys(put).sort(), ['allow', 'data'], 'kein Dateiname, keine Art an den Server');
    await a.chat.remove(B, (await last(a, B)).id);
    assert.ok(!box.blobs[id]);
    await b.sync();
    assert.ok((await b.store.history(A)).some(x => x.deleted && !x.img));
});
t('Angriffe auf Bilder: vertauscht, verkürzt, verändert, falsche Größe/Art, SVG und HTML getarnt, riesige Maße, übergroß', async () => {
    const { box, a, b } = await pair();
    await a.chat.sendImage(B, png(20, 20), 'eins');
    await a.chat.sendImage(B, png(30, 30), 'zwei');
    await b.sync();
    const [m1, m2] = (await msgs(b, A)).filter(m => m.img);
    const [d1, d2] = [box.blobs[m1.img.b].data, box.blobs[m2.img.b].data];
    box.blobs[m1.img.b].data = d2; box.blobs[m2.img.b].data = d1;
    await rejects(() => b.chat.attachment(m1), 'image');
    box.blobs[m1.img.b].data = d1.subarray(0, d1.length - 5);
    await rejects(() => b.chat.attachment(m1), 'image');
    const bad = Buffer.from(d1); bad[3] ^= 1; box.blobs[m1.img.b].data = bad;
    await rejects(() => b.chat.attachment(m1), 'image');
    box.blobs[m1.img.b].data = d1;
    await rejects(() => b.chat.attachment(Object.assign({}, m1, { img: Object.assign({}, m1.img, { m: 'image/jpeg' }) })), 'image');
    await rejects(() => b.chat.attachment(Object.assign({}, m1, { img: Object.assign({}, m1.img, { s: 5 }) })), 'image');
    // SVG/HTML, richtig verschlüsselt, als PNG ausgegeben
    for (const evil of [SVG, HTML]) {
        const key = crypto.randomBytes(32), iv = crypto.randomBytes(12), c = crypto.createCipheriv('aes-256-gcm', key, iv);
        const ct = Buffer.concat([c.update(evil), c.final(), c.getAuthTag()]);
        box.blobs['e'.repeat(32)] = { owner: A, allow: new Set([B]), data: ct };
        for (const m of ['image/png', 'image/svg+xml', 'text/html']) await rejects(() => b.chat.attachment({ img: { b: 'e'.repeat(32), k: key.toString('base64'), n: iv.toString('base64'), m, s: evil.length } }), 'image');
        await rejects(() => M.sealImage(evil), 'type');
    }
    await rejects(() => M.sealImage(png(30000, 30000)), 'image');
    await rejects(() => M.sealImage(new Uint8Array(M.IMG_MAX + 10).fill(0).map((x, i) => png(2, 2)[i] || 0)), 'big');
    // übergroßer Chiffretext wird gar nicht erst entschlüsselt
    await rejects(() => M.openImage(new Uint8Array(M.IMG_MAX + 17), m1.img), 'image');
});
t('Bildgröße aus dem Kopf: PNG, GIF, JPEG, WebP', async () => {
    assert.deepStrictEqual(M.imageSize(png(12, 34)), { w: 12, h: 34 });
    assert.deepStrictEqual(M.imageSize(new Uint8Array([...Buffer.from('GIF89a'), 5, 0, 6, 0, 0])), { w: 5, h: 6 });
    assert.deepStrictEqual(M.imageSize(new Uint8Array([0xff, 0xd8, 0xff, 0xe0, 0, 4, 0, 0, 0xff, 0xc0, 0, 11, 8, 0, 9, 0, 7, 1, 0, 0])), { w: 7, h: 9 });
    const vp8x = new Uint8Array(30); vp8x.set(Buffer.from('RIFF\0\0\0\0WEBPVP8X'), 0); vp8x[24] = 9; vp8x[27] = 19;
    assert.deepStrictEqual(M.imageSize(vp8x), { w: 10, h: 20 });
});
t('Sprachnachricht: Format wie die App (Prüfsumme, AAD), Angriffe: falsche Prüfsumme, verkürzt, andere Version, falsche Art', async () => {
    const { box, a, b } = await pair(), rec = webm(2000);
    await a.chat.sendVoice(B, rec, 4200, 'AAAA');
    await b.sync();
    const m = await last(b, A), v = m.voice;
    assert.deepStrictEqual(Object.keys(v).sort(), ['b', 'd', 'h', 'k', 'm', 'n', 's', 'v', 'w']);
    assert.strictEqual(v.d, 4200);
    assert.strictEqual(m.text, '');
    const got = await b.chat.attachment(m);
    assert.deepStrictEqual(got.bytes, rec);
    const data = box.blobs[v.b].data;
    assert.strictEqual(crypto.createHash('sha256').update(data).digest('hex'), v.h);
    box.blobs[v.b].data = Buffer.from(data.subarray(0, data.length - 1));
    await rejects(() => b.chat.attachment(m), 'voice');
    box.blobs[v.b].data = data;
    for (const change of [{ h: '0'.repeat(64) }, { v: 2 }, { m: 'audio/ogg' }, { s: 1 }]) await rejects(() => b.chat.attachment({ voice: Object.assign({}, v, change) }), 'voice');
    await rejects(() => a.chat.sendVoice(B, SVG, 1000, ''), 'nope');
    await rejects(() => a.chat.sendVoice(B, webm(100), 121000 + 2000, ''), 'long');
    await rejects(() => a.chat.sendVoice(B, webm(M.VOICE_MAX), 1000, ''), 'big2');
});
t('Not-Aus: kein Hochladen; gescheitertes Senden lässt keinen Chiffretext liegen', async () => {
    const { box, a } = await pair();
    box.panic = true;
    await rejects(() => a.chat.sendImage(B, png(5, 5), ''), 'panic');
    assert.strictEqual(Object.keys(box.blobs).length, 0);
    box.panic = false;
    await rejects(() => a.chat.sendImage(C, png(5, 5), ''), 'NODEV');   // C hat keinen Chat
    assert.strictEqual(Object.keys(box.blobs).length, 0);
});

// ---------------------------------------------------------------- schreibt gerade
t('Tippen: nur flüchtig (kein Sendezähler, nie im Briefkasten), Schlüssel über die Sitzung, gedrosselt; Empfänger sieht an/aus', async () => {
    const { box, a, b } = await pair();
    let now = Date.now();
    const seqs = () => box.calls.filter(x => x.a === 'send' && x.uid === A && x.b.seq !== undefined).map(x => x.b.seq);
    assert.strictEqual(await a.chat.typing(B, true), true);
    const before = seqs().length;
    assert.strictEqual(await a.chat.typing(B, true), false, 'höchstens alle 4 s');
    const eph = box.calls.filter(x => x.a === 'send' && x.uid === A && x.b.msgs.every(m => m.eph));
    assert.strictEqual(eph.length, 1);
    assert.strictEqual(eph[0].b.seq, undefined);
    assert.ok(!JSON.stringify(eph[0].b).includes('typing'));
    assert.strictEqual(seqs().length, before);
    await b.sync();
    assert.deepStrictEqual(b.typed, [[A, true]]);
    assert.strictEqual(await a.chat.typing(B, false), true);
    assert.strictEqual(await a.chat.typing(B, false), false);
    await b.sync();
    assert.deepStrictEqual(b.typed, [[A, true], [A, false]]);
    // Wiederholung und Fälschung werden verworfen
    const old = JSON.parse(eph[0].b.msgs[0].body);
    for (const body of [JSON.stringify(old), JSON.stringify(Object.assign({}, old, { c: Buffer.from('x'.repeat(40)).toString('base64') })), '{"p":"eph1","kid":"00000000"}', 'kaputt']) {
        box.eph.push({ to: eph[0].b.msgs[0].dev, from: A, from_dev: await a.id(), body, at: 1 });
    }
    await b.sync();
    assert.strictEqual(b.typed.length, 2);
    void now;
});
t('Tippen: nie an Blockierte, an unbestätigte Geräte, an App-Geräte oder ohne bestehende Unterhaltung', async () => {
    const { box, a, b } = await pair();
    const eph = () => box.calls.filter(x => x.a === 'send' && x.b.msgs.every(m => m.eph)).length;
    await a.chat.decide(B, await b.id(), false);
    assert.strictEqual(await a.chat.typing(B, true), false);
    await a.chat.decide(B, await b.id(), true);
    box.blocks[A] = [B];
    const a2 = await F.client(box, C);
    assert.strictEqual(await a2.chat.typing(B, true), false, 'ohne Unterhaltung');
    // Blockierte: eigener Blockierstand wird (höchstens eine Minute gemerkt) geholt
    const a3 = await F.client(box, D);
    await a3.chat.send(B, { text: 'x' });
    await b.sync();
    await b.chat.send(D, { text: 'y' });
    await a3.sync();
    box.blocks[D] = [B];
    assert.strictEqual(await a3.chat.typing(B, true), false, 'blockiert');
    // App-Gerät (ohne „web“): nichts
    for (const d of Object.values(box.devs)) if (d.uid === B) d.web = false;
    box.blocks[A] = [];
    const n = eph();
    assert.strictEqual(await a.chat.typing(B, true), false);
    assert.strictEqual(eph(), n);
});

// ---------------------------------------------------------------- Gruppen
t('Gruppe: anlegen, schreiben, reagieren, bearbeiten, löschen; nur eigene Nachrichten änderbar; ein Körper für alle Geräte', async () => {
    const { box, a, b, c, gid, conv } = await trio();
    assert.deepStrictEqual((await b.chat.groups.info(gid)).members.sort(), [A, B, C].sort());
    assert.strictEqual((await lines(b, conv))[0].act, 'joined');
    await a.chat.send(conv, { text: 'los' });
    await b.sync(); await c.sync();
    for (const x of [b, c]) assert.deepStrictEqual((await msgs(x, conv)).map(m => [m.text, m.from]), [['los', A]]);
    assert.deepStrictEqual(await b.chat.unread(), { [conv]: 1 });
    const envs = bodies(box, A).filter(m => m.body.startsWith('{"g"'));
    assert.strictEqual(new Set(envs.map(m => m.body)).size, 1);
    assert.ok(!envs[0].body.includes('los'));
    await b.chat.send(conv, { text: 'wuff', reply: { id: (await last(b, conv)).id, text: 'los', me: false } });
    await a.sync(); await c.sync();
    assert.deepStrictEqual((await msgs(c, conv)).map(m => m.text), ['los', 'wuff']);
    const first = (await msgs(c, conv))[0];
    await c.chat.react(conv, first.id, '🔥', true);
    await a.sync(); await b.sync();
    assert.deepStrictEqual((await msgs(a, conv))[0].reacts, { '🔥': [C] });
    // fremde Nachricht: Bearbeiten/Löschen wirkt bei niemandem
    await c.chat.edit(conv, first.id, 'gefälscht');
    await c.chat.remove(conv, first.id);
    await a.sync(); await b.sync();
    assert.deepStrictEqual((await msgs(a, conv)).map(m => m.text), ['los', 'wuff']);
    await a.chat.edit(conv, first.id, 'LOS');
    await a.chat.remove(conv, (await msgs(a, conv))[0].id);
    await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['wuff']);
});
t('Gruppe: Bilder und Sprachnachrichten, Chiffretext nur für Mitglieder', async () => {
    const { box, a, b, c, conv } = await trio(), outsider = await F.client(box, D);
    await a.chat.sendImage(conv, png(10, 10), 'im Rudel');
    await a.chat.sendVoice(conv, webm(), 1500, '');
    await b.sync(); await c.sync();
    const l = await msgs(b, conv);
    assert.ok(l[0].img && l[1].voice);
    assert.strictEqual((await b.chat.attachment(l[0])).mime, 'image/png');
    assert.strictEqual((await c.chat.attachment(l[1])).mime, 'audio/webm');
    await rejects(() => outsider.chat.attachment(l[0]), 'args');
    for (const z of Object.values(box.blobs)) assert.deepStrictEqual([...z.allow].sort(), [A, B, C].sort());
});
t('Gruppe: entfernte Person bekommt nichts Neues – auch nicht, wenn der Server ihr neue Nachrichten zuspielt; neue Schlüssel', async () => {
    const { box, a, b, c, gid, conv } = await trio();
    await a.chat.send(conv, { text: 'alle' });
    await b.sync(); await c.sync();
    const old = JSON.parse(bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop().body);
    await a.chat.groups.manage(gid, { remove: [C] });
    await b.sync(); await c.sync();
    assert.ok((await c.chat.groups.info(gid)).left);
    assert.ok((await lines(c, conv)).some(m => m.act === 'kicked'));
    await a.chat.send(conv, { text: 'ohne C' });
    await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['alle', 'ohne C']);
    const env = bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop();
    assert.ok(JSON.parse(env.body).s !== old.s, 'neuer Sender-Schlüssel');
    const cDev = await c.id();
    assert.ok(!bodies(box, A).filter(m => m.body === env.body).some(m => m.dev === cDev));
    inject(box, cDev, A, await a.id(), env.body);
    await c.sync();
    assert.deepStrictEqual((await msgs(c, conv)).map(m => m.text), ['alle']);
    await rejects(() => c.chat.send(conv, { text: 'x' }), 'group');
    // was die Entfernte selbst noch schickt, wird nirgends angenommen
    inject(box, await a.id(), C, cDev, env.body);
    await a.sync();
    assert.ok(!(await msgs(a, conv)).some(m => m.from === C));
});
t('Gruppe: Ex-Mitglied und fremde Gruppe – gefälschte Verwaltung, falsche Signatur, anderes Gerät, unbekannte Gruppe', async () => {
    const { box, a, b, c, gid, conv } = await trio(), d = await F.client(box, D);
    // Nicht-Admin ändert Mitglieder nicht; Außenstehende weder Mitglieder noch Schlüssel
    await c.chat.e2e.sendPayload(B, { t: 'gctl', op: 'sync', gid, name: 'übernommen', admin: C, members: [B, C] });
    await d.chat.e2e.sendPayload(B, { t: 'gctl', op: 'sync', gid, name: 'übernommen', admin: D, members: [B, D] });
    await d.chat.e2e.sendPayload(B, { t: 'gctl', op: 'key', gid, sid: '1'.repeat(16), ck: crypto.randomBytes(32).toString('base64'), idx: 0, sigPub: crypto.randomBytes(32).toString('base64') });
    await d.chat.e2e.sendPayload(B, { t: 'gctl', op: 'leave', gid });
    await b.sync();
    const g = await b.chat.groups.info(gid);
    assert.deepStrictEqual([g.name, g.admin, g.members.sort()], ['Rudel', A, [A, B, C].sort()]);
    assert.strictEqual((await b.store.list('gpeer')).filter(x => x.id.includes(D)).length, 0);
    // Gruppe, in der ich nicht stehe, oder deren „Admin“ nicht der Absender ist
    await d.chat.e2e.sendPayload(B, { t: 'gctl', op: 'sync', gid: '2'.repeat(16), name: 'x', admin: D, members: [D, C] });
    await d.chat.e2e.sendPayload(B, { t: 'gctl', op: 'sync', gid: '3'.repeat(16), name: 'x', admin: A, members: [D, B] });
    await b.sync();
    assert.strictEqual((await b.chat.groups.all()).length, 1);
    await a.chat.send(conv, { text: 'echt' });
    const env = bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop(), e = JSON.parse(env.body), bDev = await b.id();
    box.inbox = box.inbox.filter(m => !(m.to === bDev && m.body.startsWith('{"g"')));
    // verfälschte Signatur → Fehlerzeile, echte danach noch lesbar
    inject(box, bDev, A, await a.id(), JSON.stringify(Object.assign({}, e, { sig: crypto.randomBytes(64).toString('base64') })));
    // unter anderem Absender oder Gerät: nie
    inject(box, bDev, C, await c.id(), env.body);
    inject(box, bDev, A, await c.id(), env.body);
    inject(box, bDev, D, await d.id(), env.body);
    inject(box, bDev, A, await a.id(), env.body);
    await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => [m.text, m.from]), [['echt', A]]);
    // dieselbe noch einmal: doppelt zugestellt, nichts Neues
    inject(box, bDev, A, await a.id(), env.body);
    await b.sync();
    assert.strictEqual((await msgs(b, conv)).length, 1);
});
t('Gruppe: Nachricht vor dem Schlüssel wird zurückgelegt und später gelesen; abgelaufen fällt weg', async () => {
    const { box, a, b, conv } = await trio();
    await a.chat.send(conv, { text: 'eins' });
    const bDev = await b.id();
    const env = box.inbox.filter(m => m.to === bDev && m.body.startsWith('{"g"'));
    box.inbox = box.inbox.filter(m => !env.includes(m));
    const key = box.inbox.filter(m => m.to === bDev);
    box.inbox = box.inbox.filter(m => m.to !== bDev);
    box.inbox.push(...env);
    await b.sync();
    assert.strictEqual((await msgs(b, conv)).length, 0);
    assert.strictEqual((await b.store.list('gpend')).length, 1);
    box.inbox.push(...key);
    await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['eins']);
    assert.strictEqual((await b.store.list('gpend')).length, 0);
});
t('Gruppe: neues Gerät eines Mitglieds löst neue Schlüssel aus und liest ab dann mit; abgelehntes Gerät nichts', async () => {
    const { box, a, b, conv } = await trio();
    await a.chat.send(conv, { text: 'eins' });
    const b2 = await F.client(box, B);
    await a.chat.send(conv, { text: 'zwei' });
    await b.sync(); await b2.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['eins', 'zwei']);
    await b2.sync();
    await a.chat.decide(B, await b2.id(), false);
    await a.chat.send(conv, { text: 'drei' });
    const env = bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop();
    const b2Dev = await b2.id();
    assert.ok(!bodies(box, A).filter(m => m.body === env.body).some(m => m.dev === b2Dev));
});
t('Gruppe: Blockierte bekommen nichts; verlassen meldet es und löscht den Verlauf, die anderen nehmen neue Schlüssel', async () => {
    const { box, a, b, c, gid, conv } = await trio();
    await a.chat.send(conv, { text: 'eins' });
    await b.sync(); await c.sync();
    box.blocks[A] = [C];
    const cDev = await c.id(), before = bodies(box, A).filter(m => m.dev === cDev).length;
    await a.chat.send(conv, { text: 'ohne C' });
    assert.strictEqual(bodies(box, A).filter(m => m.dev === cDev).length, before);
    box.blocks[A] = [];
    await b.sync();
    await b.chat.groups.leave(gid);
    assert.deepStrictEqual(await b.chat.groups.all(), []);
    assert.deepStrictEqual(await b.store.history(conv), []);
    await a.sync(); await c.sync();
    assert.deepStrictEqual((await a.chat.groups.info(gid)).members.sort(), [A, C].sort());
    await a.chat.send(conv, { text: 'nach B' });
    const env = bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop(), bDev = await b.id();
    assert.ok(!bodies(box, A).filter(m => m.body === env.body).some(m => m.dev === bDev));
    await c.sync();
    assert.ok((await msgs(c, conv)).some(m => m.text === 'nach B'));
});
t('Gruppe: nach „rueckgespult“ neue Sender-Schlüssel und noch einmal gesendet', async () => {
    const { box, a, b, conv } = await trio();
    await a.chat.send(conv, { text: 'eins' });
    await b.sync();
    box.devs[await a.id()].seq += 50;
    await a.chat.send(conv, { text: 'zwei' });
    await a.sync(); await b.sync(); await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['eins', 'zwei']);
});
t('Gruppe: höchstens 50, Name nötig, nur Admin verwaltet; Gruppen aus der Kopplung werden übernommen', async () => {
    const { a, b, gid } = await trio();
    await rejects(() => a.chat.groups.create('', [B]), 'gname');
    await rejects(() => a.chat.groups.create('x', []), 'gmembers');
    const many = Array.from({ length: 50 }, (_, i) => 'usr_' + String(i).padStart(8, '0') + '-0000-4000-8000-000000000009');
    await rejects(() => a.chat.groups.create('x', many), 'gmax');
    await rejects(() => b.chat.groups.manage(gid, { name: 'neu' }), 'admin');
    await b.store.tx(async t2 => { t2.put('meta', 'groups', [{ id: '4'.repeat(16), name: 'aus App', admin: A, members: [A, B] }, { id: '5'.repeat(16), name: 'fremd', admin: A, members: [A, C] }, { id: 'kurz', members: [] }]); });
    await b.sync();
    assert.deepStrictEqual((await b.chat.groups.all()).map(g => g.name).sort(), ['Rudel', 'aus App']);
});

// ---------------------------------------------------------------- Rundlauf gegen die App
const APP = process.env.GCHAT_APP_BACKEND;
if (APP) {
    const { Chat } = require(path.resolve(APP, 'chat.js'));
    const appClient = (box, uid) => {
        const mem = {}, app = { db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: 't', account: { vrc_id: uid } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } };
        const c = new Chat(app, { encrypt: s => s, decrypt: s => s });
        c.call = box.api(uid);
        c.sig.available = () => false; c.sig.device = async () => null;
        c.blob = async id => (box.blobs[id] && box.blobs[id].allow.has(uid) ? box.blobs[id].data : null);
        const list = conv => c.convs()[conv] || [];
        return { app: c, uid, id: async () => (await c.device()).id, list, texts: conv => list(conv).filter(m => !m.sys && !m.deleted).map(m => m.text), sync: async () => { c.helloAt = 0; c.ownAt = Date.now(); await c.poll(); } };
    };
    const both = async () => {
        const box = F.mailbox(), a = await F.client(box, A), x = appClient(box, B);
        await x.id();
        await a.chat.send(B, { text: 'hallo' });
        await x.sync();
        await x.app.send(A, 'zurück');
        await a.sync();
        return { box, a, x };
    };
    t('App ↔ Browser: Bilder und Sprachnachrichten in beide Richtungen', async () => {
        const { a, x } = await both();
        const img = png(25, 25), voice = webm(900);
        await a.chat.sendImage(B, img, 'vom Browser');
        await a.chat.sendVoice(B, voice, 2000, 'AQID');
        await x.sync();
        const l = x.list(A).slice(-2);
        const got = await x.app.image(A + ':' + l[0].id);
        assert.strictEqual(got.status, 200);
        assert.deepStrictEqual(new Uint8Array(got.body), img);
        const played = await x.app.voice.play(A + ':' + l[1].id);
        assert.strictEqual(played.status, 200);
        assert.deepStrictEqual(new Uint8Array(played.body), voice);
        await x.app.sendImage(A, { buffer: Buffer.from(img) }, 'von der App');
        await x.app.voice.send(A, { buffer: Buffer.from(voice) }, { dur: 1234, wave: [1, 2, 3] });
        await a.sync();
        const w = (await msgs(a, B)).slice(-2);
        assert.strictEqual(w[0].text, 'von der App');
        assert.deepStrictEqual((await a.chat.attachment(w[0])).bytes, img);
        assert.deepStrictEqual((await a.chat.attachment(w[1])).bytes, voice);
        assert.strictEqual(w[1].voice.d, 1234);
        // Tippen: die App versteht es nicht – es geht nichts an sie
        assert.strictEqual(await a.chat.typing(B, true), false);
    });
    t('App ↔ Browser: Gruppe von der App, Nachrichten, Bild, Mitgliedswechsel, Verlassen', async () => {
        const { box, a, x } = await both(), c = await F.client(box, C);
        await a.chat.send(C, { text: 'da' });
        await c.sync();
        const made = await x.app.action('chat_group_create', { name: 'App-Gruppe', members: A + ' ' + C });
        const conv = made.uid, gid = conv.slice(2);
        await a.sync(); await c.sync();
        assert.strictEqual((await a.chat.groups.info(gid)).name, 'App-Gruppe');
        await x.app.send(conv, 'aus der App');
        await a.sync(); await c.sync(); await a.sync();
        assert.deepStrictEqual((await msgs(a, conv)).map(m => m.text), ['aus der App']);
        await a.chat.send(conv, { text: 'aus dem Browser' });
        await x.sync(); await x.sync(); await c.sync();
        assert.deepStrictEqual(x.texts(conv), ['aus der App', 'aus dem Browser']);
        assert.deepStrictEqual((await msgs(c, conv)).map(m => m.text), ['aus der App', 'aus dem Browser']);
        await a.chat.sendImage(conv, png(8, 8), 'Bild');
        await x.sync(); await x.sync();
        const m = x.list(conv).filter(y => y.img).pop();
        assert.strictEqual((await x.app.image(conv + ':' + m.id)).status, 200);
        await x.app.action('chat_group_members', { uid: conv, remove: C });
        await a.sync(); await c.sync();
        assert.ok((await c.chat.groups.info(gid)).left);
        await x.app.send(conv, 'ohne C');
        await a.sync(); await c.sync(); await a.sync();
        assert.ok((await msgs(a, conv)).some(y => y.text === 'ohne C'));
        assert.ok(!(await msgs(c, conv)).some(y => y.text === 'ohne C'));
        await x.app.action('chat_group_leave', { uid: conv });
        await a.sync();
        assert.deepStrictEqual((await a.chat.groups.info(gid)).members.sort(), [A].sort());
    });
    t('App ↔ Browser: Gruppe vom Browser, die App liest, schreibt, wird entfernt', async () => {
        const { x, a } = await both();
        const g = await a.chat.groups.create('Web-Gruppe', [B]);
        const conv = 'g:' + g.id;
        await x.sync(); await x.sync();
        assert.strictEqual(x.app.groups()[g.id].name, 'Web-Gruppe');
        await a.chat.send(conv, { text: 'vom Web' });
        await x.sync(); await x.sync();
        assert.deepStrictEqual(x.texts(conv), ['vom Web']);
        await x.app.send(conv, 'von App');
        await a.sync(); await a.sync();
        assert.deepStrictEqual((await msgs(a, conv)).map(m => m.text), ['vom Web', 'von App']);
        await a.chat.groups.manage(g.id, { remove: [B] });
        await x.sync(); await x.sync();
        assert.ok(x.app.groups()[g.id].left);
    });
} else console.log('--   Rundläufe mit der App übersprungen (GCHAT_APP_BACKEND nicht gesetzt)');

(async () => {
    let ok = 0, ran = 0;
    for (const [name, fn] of tests) {
        if (process.argv[2] && !name.includes(process.argv[2])) continue;
        ran++;
        try { await fn(); ok++; console.log('ok   ' + name); }
        catch (e) { console.log('FAIL ' + name + ' – ' + String(e.stack || e).split('\n').slice(0, 14).join('\n')); }
    }
    console.log(ok + '/' + ran + ' Prüfungen bestanden');
    process.exit(ok === ran ? 0 : 1);
})();
