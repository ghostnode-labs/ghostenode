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
    await b.chat.groups.accept(g.id); await c.chat.groups.accept(g.id);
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
    await rejects(() => M.sealImage(png(30000, 30000)), 'huge');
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

// ---------------------------------------------------------------- Nachprüfung: Gegenbeispiele als feste Fälle
/** wie trio(), mit verstellbarer Uhr beim Admin (Wiederholungen haben Abstände) */
async function trioClock() {
    const box = F.mailbox();
    let ahead = 0;
    const a = await F.client(box, A, { now: () => Date.now() + ahead }), b = await F.client(box, B), c = await F.client(box, C);
    const g = await a.chat.groups.create('Rudel', [B, C]);
    await b.sync(); await c.sync();
    await b.chat.groups.accept(g.id); await c.chat.groups.accept(g.id);
    return { box, a, b, c, gid: g.id, conv: 'g:' + g.id, later: ms => { ahead += ms; } };
}
const netFail = (box, uid, act) => { let once = 0; box.fail = (u, x) => (u === uid && x === act && once++ === 0 ? F.err(503, 'x') : null); };
const acts = async (c, conv) => (await lines(c, conv)).map(m => m.act);
const rm = async (a, conv) => a.chat.remove(conv, (await msgs(a, conv)).pop().id);

t('H1 Netzfehler beim Entfernen: wird nachgeholt, bis es alle haben; bis dahin steht es dabei und an Entfernte geht nichts', async () => {
    const { box, a, b, c, gid, conv, later } = await trioClock();
    netFail(box, A, 'devices_many');
    const r = await a.chat.groups.manage(gid, { remove: [C] });
    box.fail = null;
    assert.deepStrictEqual(r.missed.sort(), [B, C].sort());
    assert.deepStrictEqual((await a.chat.groups.info(gid)).pending.sort(), [B, C].sort());
    later(60000); await a.sync(); await b.sync(); await c.sync();
    assert.deepStrictEqual((await a.chat.groups.info(gid)).pending, []);
    assert.ok((await c.chat.groups.info(gid)).left);
    await b.chat.send(conv, { text: 'ohne C' }); await c.sync();
    assert.ok(!(await msgs(c, conv)).some(m => m.text === 'ohne C'));
});
t('H1 Netzfehler beim Anlegen und beim Verlassen: Einladung bzw. Austritt kommen trotzdem an', async () => {
    const box = F.mailbox();
    let ahead = 0;
    const a = await F.client(box, A, { now: () => Date.now() + ahead }), b = await F.client(box, B);
    netFail(box, A, 'devices_many');
    const g = await a.chat.groups.create('G', [B]);
    box.fail = null;
    ahead += 60000; await a.sync(); await b.sync();
    assert.strictEqual((await b.chat.groups.all()).length, 1);
    await b.chat.groups.accept(g.id);
    netFail(box, A, 'devices_many');
    await a.chat.groups.leave(g.id);
    box.fail = null;
    ahead += 60000; await a.sync(); await b.sync();
    assert.deepStrictEqual((await b.chat.groups.info(g.id)).members, [B]);
});
t('H1 volle Gruppe: eine Person tauschen (51 Kennungen) erreicht alle', async () => {
    const { box, a, b, c } = await trio(), d = await F.client(box, D);
    const many = Array.from({ length: 47 }, (_, i) => 'usr_' + String(i).padStart(8, '0') + '-0000-4000-8000-000000000009');
    const g = await a.chat.groups.create('voll', [B, C].concat(many));
    await b.sync(); await c.sync();
    await a.chat.groups.manage(g.id, { remove: [C], add: [D] });
    await b.sync(); await c.sync(); await d.sync();
    assert.ok(!(await b.chat.groups.info(g.id)).members.includes(C) && (await c.chat.groups.info(g.id)).left && (await d.chat.groups.info(g.id)));
});
t('H2 zurückgehaltene alte Verwaltung holt niemanden zurück; alter Austritt nach Wieder-Aufnahme zählt nicht', async () => {
    const { box, a, b, c, gid } = await trio(), bDev = await b.id(), aDev = await a.id();
    await a.chat.groups.manage(gid, { name: 'Zwischenstand' });
    const held = box.inbox.filter(m => m.to === bDev); box.inbox = box.inbox.filter(m => m.to !== bDev);
    await a.chat.groups.manage(gid, { remove: [C] });
    await b.sync(); await c.sync();
    box.inbox.push(...held); await b.sync();
    assert.ok(!(await b.chat.groups.info(gid)).members.includes(C));
    // C verlässt, der Austritt hängt; der Admin nimmt C wieder auf
    await a.chat.groups.manage(gid, { add: [C] }); await c.sync();
    await c.chat.groups.leave(gid);
    const old = box.inbox.filter(m => m.to === aDev); box.inbox = box.inbox.filter(m => m.to !== aDev);
    await a.chat.groups.manage(gid, { remove: [C] });
    await a.chat.groups.manage(gid, { add: [C] });
    box.inbox.push(...old); await a.sync();
    assert.ok((await a.chat.groups.info(gid)).members.includes(C), 'veralteter Austritt');
});
t('H2 zwei eigene Geräte ändern gleichzeitig: Entfernen gewinnt überall', async () => {
    const { box, a, b, gid } = await trio(), a2 = await F.client(box, A);
    await a2.store.tx(async t2 => t2.put('grp', gid, { id: gid, name: 'Rudel', admin: A, members: [A, B, C], created: 1, at: 0, raw: 0, gone: {}, back: {} }));
    await a.chat.ownDevices(); await a.chat.decide(A, await a2.id(), true); await a2.chat.ownDevices(); await a2.chat.decide(A, await a.id(), true);
    await a.chat.groups.manage(gid, { remove: [C] });
    await a2.chat.groups.manage(gid, { name: 'Neu' });
    for (let i = 0; i < 2; i++) { await a.sync(); await a2.sync(); await b.sync(); }
    for (const x of [a, a2, b]) assert.deepStrictEqual((await x.chat.groups.info(gid)).members.sort(), [A, B].sort());
});
t('H2 Uhr in der Zukunft friert die Gruppe nicht ein', async () => {
    const { a, b, gid } = await trio();
    const old = (at, name) => a.chat.e2e.sendPayload(B, { t: 'gctl', op: 'sync', at, gid, name, admin: A, members: [A, B, C] });
    await old(Date.now() + 365 * 86400000, 'Zukunft'); await b.sync();
    await old(Date.now() + 6 * 60000, 'danach'); await b.sync();
    assert.strictEqual((await b.chat.groups.info(gid)).name, 'danach');
});
t('H3 nicht Erreichte stehen an der Nachricht', async () => {
    const { a, b, conv, box } = await trio();
    const s = await a.chat.safety(B);
    await a.chat.verify(B, true, s.shown);
    await b.chat.removeDevice(await b.id()).catch(() => {});
    await F.client(box, B);
    await a.chat.send(conv, { text: 'an alle' });
    assert.deepStrictEqual((await last(a, conv)).missed, [B]);
});
t('H3 Schlüssel und Nachricht eines neuen Mitglieds vor der Verwaltung: zurückgelegt mit Hinweis, danach gelesen', async () => {
    const { box, a, b, gid, conv } = await trio(), d = await F.client(box, D), bDev = await b.id();
    await a.chat.groups.manage(gid, { add: [D] });
    const sync = box.inbox.filter(m => m.to === bDev); box.inbox = box.inbox.filter(m => m.to !== bDev);
    await d.sync(); await d.chat.groups.accept(gid);
    await d.chat.send(conv, { text: 'hallo von D' });
    await b.sync();
    assert.ok((await acts(b, conv)).includes('wait'));
    box.inbox.push(...sync); await b.sync(); await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['hallo von D']);
    assert.ok(!(await acts(b, conv)).includes('wait'));
});
t('H3 unbekannte Gruppe: sichtbarer Hinweis; abgelaufen: „ließ sich nicht lesen“', async () => {
    const box = F.mailbox();
    let now = Date.now();
    const a = await F.client(box, A), b = await F.client(box, B, { now: () => now });
    const g = await a.chat.groups.create('G', [B]), conv = 'g:' + g.id;
    await b.sync(); await b.chat.groups.accept(g.id);
    await a.chat.send(conv, { text: 'eins' });
    const bDev = await b.id();
    box.inbox = box.inbox.filter(m => !(m.to === bDev && !m.body.startsWith('{"g"')));   // Schlüssel geht verloren
    await b.sync();
    assert.ok((await acts(b, conv)).includes('wait'));
    now += 8 * 86400000; await b.sync();
    assert.ok((await acts(b, conv)).includes('lost') && !(await acts(b, conv)).includes('wait'));
    const b2 = await F.client(box, B);
    await a.chat.send(conv, { text: 'zwei' });
    box.inbox = box.inbox.filter(m => m.body.startsWith('{"g"'));
    await b2.sync();
    assert.ok((await b2.store.list('msg')).some(x => x.value.act === 'unknown'));
});
t('H4 Zurückgelegtes in richtiger Reihenfolge: eine gelöschte Nachricht erscheint nie', async () => {
    for (let k = 0; k < 6; k++) {
        const { box, a, b, conv } = await trio();
        await a.chat.send(conv, { text: 'geheim' });
        await rm(a, conv);
        const bDev = await b.id(), env = box.inbox.filter(m => m.to === bDev && m.body.startsWith('{"g"')), rest = box.inbox.filter(m => m.to === bDev && !m.body.startsWith('{"g"'));
        box.inbox = env.slice(); await b.sync();
        box.inbox.push(...rest); await b.sync(); await b.sync();
        assert.ok(!(await msgs(b, conv)).some(m => m.text === 'geheim'));
    }
});
t('H4 Löschung vor der Nachricht: als gelöscht vorgemerkt', async () => {
    const { box, a, b, conv } = await trio();
    await a.chat.send(conv, { text: 'x' }); await b.sync();
    const bDev = await b.id();
    await a.chat.send(conv, { text: 'geheim' });
    const first = box.inbox.filter(m => m.to === bDev); box.inbox = box.inbox.filter(m => m.to !== bDev);
    await rm(a, conv);
    await b.sync();
    box.inbox.push(...first); await b.sync();
    const l = (await b.store.history(conv)).filter(m => !m.sys);
    assert.ok(!l.some(m => m.text === 'geheim') && l.some(m => m.deleted));
});
t('H5 riesiges Teilbild in kleinem GIF, APNG- und WebP-Teilbilder außerhalb, mehrere JPEG-Rahmen', async () => {
    const gif = require('./gchat_gifbomb.js');
    assert.strictEqual(M.imageProblem(new Uint8Array(gif(10, 10, 300, 200))), '');
    for (const [w, h] of [[9000, 9000], [16000, 16000], [30000, 30000]]) {
        const bomb = new Uint8Array(gif(10, 10, w, h));
        assert.strictEqual(M.imageProblem(bomb), 'huge');
        await rejects(() => M.sealImage(bomb), 'huge');
    }
    const fctl = Buffer.alloc(26); fctl.writeUInt32BE(9000, 4); fctl.writeUInt32BE(9000, 8);
    assert.strictEqual(M.imageProblem(png(10, 10, [chunk('fcTL', fctl)])), 'image');
    const webp = Buffer.alloc(54); webp.write('RIFF', 0); webp.writeUInt32LE(46, 4); webp.write('WEBPVP8X', 8); webp.writeUInt32LE(10, 16); webp.write('ANMF', 30); webp.writeUInt32LE(16, 34); webp.writeUIntLE(8999, 44, 3); webp.writeUIntLE(8999, 47, 3);
    assert.strictEqual(M.imageProblem(new Uint8Array(webp)), 'huge');
    const sof = [0xff, 0xc0, 0, 11, 8, 0, 9, 0, 7, 1, 0, 0, 0];
    assert.strictEqual(M.imageProblem(new Uint8Array([0xff, 0xd8, ...sof, ...sof, 0xff, 0xd9])), 'image');
});
t('M2 fremde Person flutet: nichts zurückgelegt; echte wartende Nachricht bleibt; kein Dauer-Nachprobieren', async () => {
    const { box, a, b, conv } = await trio(), d = await F.client(box, D), bDev = await b.id();
    await a.chat.send(conv, { text: 'echt' });
    const keys = box.inbox.filter(m => m.to === bDev && !m.body.startsWith('{"g"')); box.inbox = box.inbox.filter(m => !keys.includes(m));
    await b.sync();
    await b.chat.learn(D); await b.chat.decide(D, await d.id(), false);
    for (let i = 0; i < 305; i++) inject(box, bDev, D, await d.id(), JSON.stringify({ g: 'ab'.repeat(8), s: 'cd'.repeat(8), i, c: 'A'.repeat(200), sig: 'B'.repeat(88) }));
    await b.sync(); await b.sync();
    assert.strictEqual((await b.store.list('gpend')).length, 1);
    await b.chat.decide(D, await d.id(), true);
    for (let i = 0; i < 90; i++) inject(box, bDev, D, await d.id(), JSON.stringify({ g: 'ab'.repeat(8), s: 'ef'.repeat(8), i, c: 'A'.repeat(200), sig: 'B'.repeat(88) }));
    await b.sync();
    assert.ok((await b.store.list('gpend')).length <= 61);
    box.inbox.push(...keys); await b.sync(); await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['echt']);
});
t('M3 gleiche Empfängerzahl, andere Empfänger: kein „rueckgespult“', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), c = await F.client(box, C), d = await F.client(box, D);
    const g = await a.chat.groups.create('G', [B, C, D]), conv = 'g:' + g.id;
    await a.chat.send(conv, { text: 'eins' });
    const st = async (who, dev, v) => a.store.tx(async t2 => { const p = await t2.get('pin', who); p.dev[dev].st = v; t2.put('pin', who, p); });
    const bd = await b.id(), dd = await d.id();
    let n = 0, r = 0;
    box.fail = (uid, act, data) => (uid === A && act === 'send' && data.msgs.length === 3 && n++ === 0 ? F.err(503, 'x') : null);
    await a.chat.send(conv, { text: 'zwei' }).catch(() => {});
    await st(D, dd, 'no'); box.fail = (uid, act) => (uid === A && act === 'send' && r++ === 0 ? 'lost' : null); await a.chat.flush().catch(() => {});
    await st(D, dd, 'ok'); await st(B, bd, 'no'); box.fail = null;
    const inst = box.devs[await a.id()].inst;
    await a.chat.flush(); await a.sync();
    assert.strictEqual(box.devs[await a.id()].inst, inst);
    void c;
});
t('M4 weitergereichter fremder Sender-Schlüssel: die Nachricht wird nie einer anderen Person zugeschrieben', async () => {
    const { box, a, b, c, gid, conv } = await trio();
    await a.chat.send(conv, { text: 'eins' }); await c.sync(); await b.sync();
    const p = (await c.store.list('gpeer')).find(z => z.id.includes(A)), sid = p.id.split('|')[2];
    await c.chat.e2e.sendPayload(B, { t: 'gctl', op: 'key', gid, sid, ck: p.value.ck, idx: p.value.idx, sigPub: p.value.pub });
    await a.chat.send(conv, { text: 'das sagt A' });
    const env = bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop(), bDev = await b.id();
    box.inbox = box.inbox.filter(m => !(m.to === bDev && m.body === env.body)); await b.sync();
    inject(box, bDev, C, await c.id(), env.body); await b.sync();
    assert.ok(!(await msgs(b, conv)).some(m => m.from === C));
});
t('Viele Schlüsselwechsel eines noch nicht angenommenen Geräts: nach dem Annehmen ist alles lesbar', async () => {
    const { box, a, b, gid, conv } = await trio();
    const s = await b.chat.safety(A); await b.chat.verify(A, true, s.shown);
    const a2 = await F.client(box, A);
    await a2.store.tx(async t2 => t2.put('grp', gid, { id: gid, name: 'Rudel', admin: A, members: [A, B, C], created: 1 }));
    for (let i = 0; i < 9; i++) { await a2.chat.send(conv, { text: 'm' + i }); await a2.store.tx(async t2 => { const g = await t2.get('grp', gid); g.rotate = true; t2.put('grp', gid, g); }); }
    await b.sync(); await b.chat.decide(A, await a2.id(), true); await b.sync(); await b.sync();
    assert.strictEqual((await msgs(b, conv)).length, 9);
});
t('Ungefragte Gruppe: Einladung ohne Zähler, nichts geht hinaus; Verlassen übersteht eine Umbenennung', async () => {
    const box = F.mailbox(), a = await F.client(box, A), d = await F.client(box, D);
    const made = await d.chat.groups.create('Fremd', [A]);
    await d.chat.send('g:' + made.id, { text: 'kauf' }); await a.sync();
    assert.ok((await a.chat.groups.info(made.id)).invite);
    assert.deepStrictEqual(await a.chat.unread(), {});
    const before = bodies(box, A).length;
    await rejects(() => a.chat.send('g:' + made.id, { text: 'x' }), 'invite');
    assert.strictEqual(bodies(box, A).length, before);
    await a.chat.groups.leave(made.id);
    await d.chat.groups.manage(made.id, { name: 'wieder' }); await d.sync(); await a.sync();
    assert.strictEqual((await a.chat.groups.all()).length, 0);
});
t('Blockierte stehen nicht in der Liste eines Anhangs; Tippen erst nach eigener Antwort', async () => {
    const { box, a, conv } = await trio();
    box.blocks[A] = [C];
    await a.chat.sendImage(conv, png(5, 5), 'x');
    assert.deepStrictEqual([...Object.values(box.blobs)[0].allow].sort(), [A, B].sort());
    const box2 = F.mailbox(), x = await F.client(box2, A), y = await F.client(box2, B);
    await y.chat.send(A, { text: 'hi' }); await x.sync();
    assert.strictEqual(await x.chat.typing(B, true), false);
    await x.chat.send(B, { text: 'antwort' });
    assert.strictEqual(await x.chat.typing(B, true), true);
    void y;
});

// ---------------------------------------------------------------- Nachprüfung 2: Kennungen, Uhren, Absender, Reihenfolge
const BAD = 'usr_' + '-'.repeat(36);
t('N1 Admin mit unmöglicher Kennung in der Liste: Einladung ohne sie, Verlassen, Abruf läuft weiter', async () => {
    const box = F.mailbox(), v = await F.client(box, A), m = await F.client(box, B), c = await F.client(box, C);
    await c.chat.send(A, { text: 'hi' }); await v.sync(); await v.chat.send(C, { text: 'ho' }); await c.sync();
    await m.chat.e2e.sendPayload(A, { t: 'gctl', op: 'sync', gid: '7'.repeat(16), name: 'x', admin: B, members: [B, A, BAD], at: Date.now(), gone: { [BAD]: 1 }, back: {} });
    await v.sync();
    const g = (await v.chat.groups.all())[0];
    assert.deepStrictEqual(g.members.slice().sort(), [A, B].sort());
    await v.chat.groups.leave(g.id);
    await c.chat.send(A, { text: 'n' }); await v.sync(); await v.sync();
    assert.ok((await v.texts(C)).includes('n'));
    assert.strictEqual((await v.store.list('gnote')).length, 0);
});
t('N1 schon gespeicherte unmögliche Kennung: wird gestrichen, Senden und Abruf gehen; 400 je Person einzeln', async () => {
    const { box, a, b, c, gid, conv } = await trio();
    await a.store.tx(async t2 => { const g = await t2.get('grp', gid); g.members.push(BAD); t2.put('grp', gid, g); t2.put('gnote', gid + '|' + BAD, { payload: { op: 'sync', at: Date.now(), name: 'Rudel', admin: A, members: g.members }, since: Date.now() }); });
    await a.sync(); await a.chat.send(conv, { text: 'trotzdem' }); await b.sync();
    assert.deepStrictEqual(await b.texts(conv), ['trotzdem']);
    assert.strictEqual((await a.store.list('gnote')).length, 0);
    // der Server lehnt eine gültig aussehende Kennung ab: nur diese wird gestrichen, die anderen bekommen die Änderung
    box.fail = (u, act, body) => (u === A && (act === 'devices' || act === 'devices_many') && (body.uid === C || (body.uids || []).includes(C)) ? F.err(400, 'format') : null);
    await a.chat.groups.manage(gid, { name: 'Neu' }); await a.sync(); box.fail = null; await b.sync();
    assert.strictEqual((await b.chat.groups.info(gid)).name, 'Neu');
    assert.strictEqual((await a.store.list('gnote')).length, 0);
});
t('N1 Tippfehler-Kennung beim Anlegen und Hinzufügen wird genannt, nichts entsteht', async () => {
    const { box, a, gid } = await trio();
    for (const bad of [BAD, 'usr_aaaa', 'Robin']) await rejects(() => a.chat.groups.create('G', [B, bad]), 'uid');
    assert.strictEqual((await a.chat.groups.all()).length, 1);
    await rejects(() => a.chat.groups.manage(gid, { add: [BAD] }), 'uid');
    await rejects(async () => box.api(A)('devices', { uid: BAD }), 'format');
    await rejects(async () => box.api(A)('devices_many', { uids: [B, BAD] }), 'format');
});
const clock = ms => ({ now: () => Date.now() + ms });
for (const [label, skew] of [['3 min nach', -180000], ['1 h nach', -3600000], ['1 h vor', 3600000]]) {
    t('N5 Uhr des Austretenden geht ' + label + ': Austritt kommt an, Wieder-Aufnahme klappt, alte Verwaltung holt nicht zurück', async () => {
        const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), d = await F.client(box, D, clock(skew));
        const g = await a.chat.groups.create('G', [B]); await b.sync();
        await a.chat.groups.manage(g.id, { add: [D] }); await b.sync(); await d.sync();
        await d.chat.groups.accept(g.id);
        const dDev = await d.id();
        await a.chat.groups.manage(g.id, { name: 'alt' });
        const held = box.inbox.filter(m => m.to === dDev); box.inbox = box.inbox.filter(m => m.to !== dDev);
        await d.chat.groups.leave(g.id); await a.sync(); await b.sync();
        for (const who of [a, b]) assert.ok(!(await who.chat.groups.info(g.id)).members.includes(D), 'D noch dabei');
        box.inbox.push(...held); await d.sync();
        assert.strictEqual((await d.chat.groups.all()).length, 0, 'alte Verwaltung holt D zurück');
        await a.chat.groups.manage(g.id, { add: [D] }); await b.sync(); await d.sync();
        assert.strictEqual((await d.chat.groups.all()).length, 1, 'Wieder-Aufnahme kommt nicht an');
        assert.ok((await b.chat.groups.info(g.id)).members.includes(D));
        await d.chat.groups.accept(g.id);
        await a.chat.send('g:' + g.id, { text: 'willkommen' }); await d.sync(); await d.sync();
        assert.deepStrictEqual((await msgs(d, 'g:' + g.id)).map(m => m.text), ['willkommen']);
    });
}
t('N4 gefälschter Schlüssel zuerst, fremder Umschlag unter eigenem Namen: verworfen, der echte Absender bleibt', async () => {
    const { box, a, b, c, gid, conv } = await trio(), bDev = await b.id();
    await a.chat.send(conv, { text: 'eins' }); await c.sync();
    const p = (await c.store.list('gpeer')).find(z => z.id.includes(A)), sid = p.id.split('|')[2];
    box.inbox = box.inbox.filter(m => m.to !== bDev || !m.body.startsWith('{"g"'));
    const held = box.inbox.filter(m => m.to === bDev); box.inbox = box.inbox.filter(m => m.to !== bDev);
    await c.chat.e2e.sendPayload(B, { t: 'gctl', op: 'key', gid, sid, ck: p.value.ck, idx: p.value.idx, sigPub: p.value.pub, at: Date.now() }); await b.sync();
    box.inbox.push(...held); await b.sync();
    await a.chat.send(conv, { text: 'das sagt A' });
    const env = bodies(box, A).filter(m => m.body.startsWith('{"g"')).pop();
    box.inbox = box.inbox.filter(m => !(m.to === bDev && m.body === env.body));
    inject(box, bDev, C, await c.id(), env.body); await b.sync();
    assert.ok(!(await msgs(b, conv)).some(m => m.from === C), 'fremde Nachricht unter C gezeigt');
    inject(box, bDev, A, await a.id(), env.body); await b.sync();
    const got = (await msgs(b, conv)).filter(m => m.text === 'das sagt A');
    assert.deepStrictEqual(got.map(m => [m.from, !!m.unsure]), [[A, false]]);
});
t('N7 Bearbeitung im selben Abruf wie der verspätete Schlüssel: kommt an', async () => {
    const { box, a, b, conv } = await trio(), bDev = await b.id();
    await a.chat.send(conv, { text: 'falsch' }); const id = (await last(a, conv)).id;
    await a.chat.edit(conv, id, 'richtig');
    const mine = box.inbox.filter(m => m.to === bDev), grp = mine.filter(m => m.body.startsWith('{"g"')), rest = mine.filter(m => !m.body.startsWith('{"g"'));
    box.inbox = box.inbox.filter(m => m.to !== bDev).concat([grp[0]], rest, grp.slice(1));
    await b.sync(); await b.sync();
    assert.deepStrictEqual((await msgs(b, conv)).map(m => m.text), ['richtig']);
});
t('WebP: das Bild endet an der RIFF-Länge; fehlt etwas davon, ist es beschädigt', async () => {
    const webp = (riff, extra) => { const b = Buffer.alloc(30); b.write('RIFF', 0); b.writeUInt32LE(riff, 4); b.write('WEBPVP8X', 8); b.writeUInt32LE(10, 16); b[24] = 9; b[27] = 9; return new Uint8Array(Buffer.concat([b, extra || Buffer.alloc(0)])); };
    assert.strictEqual(M.imageProblem(webp(22)), '');
    assert.strictEqual(M.imageProblem(webp(22, Buffer.from('angehängt, kein Abschnitt'))), '');
    assert.strictEqual(M.imageProblem(webp(100)), 'image');
});

// ---------------------------------------------------------------- Dritte Prüfung: B1–B4
/** Uhr, die sich während des Tests stellen lässt */
const movable = ms => { const c = { off: ms }; c.now = () => Date.now() + c.off; return c; };
const sleep = ms => new Promise(r => setTimeout(r, ms));
const hold = (box, dev) => { const held = box.inbox.filter(m => m.to === dev); box.inbox = box.inbox.filter(m => m.to !== dev); return () => box.inbox.push(...held); };
const members = async (who, gid) => (await who.chat.groups.info(gid)).members.slice().sort();
t('B1 Mitglieder ändern sich während des Sendens: klare Meldung, nichts geht hinaus', async () => {
    const { box, a, c, gid, conv } = await trio();
    let done = false, p = null;
    box.fail = (u, act) => { if (u === A && act === 'blocks' && !done) { done = true; p = a.store.tx(async t2 => { const g = await t2.get('grp', gid); g.members = g.members.filter(x => x !== C); g.rotate = true; t2.put('grp', gid, g); }); } return null; };
    const n = bodies(box, A).filter(m => m.body.startsWith('{"g"')).length;
    const e = await rejects(() => a.chat.send(conv, { text: 'x' }), 'changed');
    await p;
    assert.strictEqual(e.message, 'Die Mitglieder haben sich gerade geändert, bitte noch einmal senden.');
    assert.strictEqual(bodies(box, A).filter(m => m.body.startsWith('{"g"')).length, n);
});
const MIN = 60000, zeroOpks = (box, dev) => { box.devs[dev].opks = Array.from({ length: 100 }, (_, i) => ({ id: 1000 + i, pub: Buffer.alloc(32).toString('base64') })); };
/** A mit stellbarer Uhr, B und C in einer Gruppe; C hat ein zweites Gerät */
async function trioAdj() {
    const clk = movable(0), box = F.mailbox(), a = await F.client(box, A, { now: clk.now }), b = await F.client(box, B), c = await F.client(box, C);
    const g = await a.chat.groups.create('Rudel', [B, C]); await b.sync(); await c.sync(); await b.chat.groups.accept(g.id); await c.chat.groups.accept(g.id);
    return { clk, box, a, b, c, gid: g.id, conv: 'g:' + g.id };
}
/** Schlüssel-Pakete für C zählen, ab 60 wie der Server ablehnen */
const limit = (box, n) => { box.fail = (u, act, d) => (act === 'bundles' && u === A && d.uid === C && ++n.c > n.max ? Object.assign(F.err(429, 'rate', 'Zu viele Anfragen'), { limit: 'bundles' }) : null); };
const gEnvs = box => bodies(box, A).filter(m => m.body.startsWith('{"g"'));
const sids = box => new Set(gEnvs(box).map(m => JSON.parse(m.body).s)).size;
t('B2 ein Gerät ohne Schlüssel-Paket: kein neuer Schlüssel je Nachricht; nach dem Abstand bekommt es ihn wirklich', async () => {
    const { clk, box, a, b, gid, conv } = await trioAdj();
    await a.chat.send(conv, { text: 'eins' }); await b.sync();
    const c2 = await F.client(box, C), dev = await c2.id();
    let asked = 0;
    box.view = (u, act, o) => { if (u === A && act === 'bundles') { asked++; o.bundles = o.bundles.filter(x => x.device !== dev); } return o; };
    await a.chat.send(conv, { text: 'zwei' });
    const g1 = await a.store.get('grp', gid);
    box.view = null;
    await a.chat.send(conv, { text: 'drei' }); await a.chat.send(conv, { text: 'vier' });
    assert.strictEqual((await a.store.get('grp', gid)).my.sid, g1.my.sid, 'neuer Schlüssel vor Ablauf');
    assert.strictEqual(asked, 1, 'Paket-Abfragen vor Ablauf');
    clk.off = 11 * MIN;
    await a.chat.send(conv, { text: 'fünf' });
    const g2 = await a.store.get('grp', gid);
    assert.ok(g2.my.sid === g1.my.sid && g2.my.devices.some(x => x.endsWith(dev)), 'der laufende Schlüssel geht nach – die anderen bekommen keinen neuen');
    assert.ok(gEnvs(box).some(m => m.dev === dev));
    assert.strictEqual((await a.store.list('gbad')).length, 0);
});
t('C1 Gerät mit unbrauchbaren Einmal-Schlüsseln und Grenze 60: 70 Nachrichten erreichen die anderen; auch nach Neuladen wenige Abfragen', async () => {
    const { clk, box, a, b, c, gid, conv } = await trioAdj();
    const c2 = await F.client(box, C), dev = await c2.id(), n = { c: 0, max: 60 };
    zeroOpks(box, dev); limit(box, n);
    for (let i = 0; i < 40; i++) await a.chat.send(conv, { text: 'm' + i });
    const again = await F.client(box, A, { browser: a.br, noSetup: true, now: clk.now });
    for (let i = 40; i < 70; i++) await again.chat.send(conv, { text: 'm' + i });
    assert.ok(n.c <= 2, 'Paket-Abfragen für C: ' + n.c);
    assert.ok(sids(box) <= 2, 'Schlüssel: ' + sids(box));
    for (let i = 0; i < 4; i++) { await b.sync(); await c.sync(); }
    assert.strictEqual((await msgs(b, conv)).length, 70);
    assert.strictEqual((await msgs(c, conv)).length, 70);
    // Abstand wächst: nach 11 min ein Versuch, danach erst nach 20 min wieder
    const before = n.c; clk.off = 11 * MIN; await again.chat.send(conv, { text: 'x' }); clk.off = 22 * MIN; await again.chat.send(conv, { text: 'y' });
    assert.strictEqual(n.c, before + 1);
    box.devs[dev].opks = []; clk.off = 33 * MIN; await again.chat.send(conv, { text: 'z' });
    assert.ok((await again.store.get('grp', gid)).my.devices.some(x => x.endsWith(dev)), 'repariertes Gerät bekommt den Schlüssel');
});
t('C1 429 für eine ganze Person: die übrigen bekommen die Nachricht, die Person steht als nicht erreicht da; später bekommt sie den Schlüssel', async () => {
    const { clk, box, a, b, gid, conv } = await trioAdj(), c2 = await F.client(box, C), dev = await c2.id(), n = { c: 0, max: 0 };
    limit(box, n);
    for (let i = 0; i < 5; i++) await a.chat.send(conv, { text: 'm' + i });
    assert.strictEqual(n.c, 1);
    await b.sync(); await b.sync();
    assert.strictEqual((await msgs(b, conv)).length, 5);
    assert.ok(!(await a.store.get('grp', gid)).my.devices.some(x => x.endsWith(dev)));
    box.fail = null; clk.off = 11 * MIN;
    await a.chat.send(conv, { text: 'wieder' });
    assert.ok((await a.store.get('grp', gid)).my.devices.some(x => x.endsWith(dev)));
});
t('C1 Entfernte bekommen auch nach dem Abstand nie einen Schlüssel', async () => {
    const { clk, box, a, gid, conv } = await trioAdj(), c2 = await F.client(box, C), dev = await c2.id();
    zeroOpks(box, dev);
    await a.chat.send(conv, { text: 'eins' });
    await a.chat.groups.manage(gid, { remove: [C] });
    box.devs[dev].opks = []; clk.off = 7 * 3600000;
    const n = gEnvs(box).length;
    await a.chat.send(conv, { text: 'ohne C' });
    assert.ok(!gEnvs(box).slice(n).some(m => m.to === C));
    assert.ok(!(await a.store.get('grp', gid)).my.devices.some(x => x.startsWith(C)));
});
for (const [label, ms] of [['1 h vor', 3600000], ['4 min vor', 240000]]) {
    t('B3 Uhr des Erstellers geht ' + label + ': ein zurückgehaltener alter Stand holt Entfernte nicht zurück', async () => {
        const clk = movable(ms), box = F.mailbox(), a = await F.client(box, A, { now: clk.now }), b = await F.client(box, B), c = await F.client(box, C), bd = await b.id();
        const g = await a.chat.groups.create('G', [B]); await b.sync(); await b.chat.groups.accept(g.id);
        await a.chat.groups.manage(g.id, { add: [C] }); await b.sync(); await c.sync();
        await a.chat.groups.manage(g.id, { name: 'Z' });
        const later = hold(box, bd);
        await a.chat.groups.manage(g.id, { remove: [C] }); await b.sync(); await sleep(20);
        await a.chat.groups.manage(g.id, { name: 'ZZ' }); await b.sync(); await sleep(20);
        later(); await b.sync();
        assert.deepStrictEqual(await members(b, g.id), [A, B].sort());
        assert.strictEqual((await b.chat.groups.info(g.id)).name, 'ZZ');
        await b.chat.send('g:' + g.id, { text: 'geheim' });
        const cd = await c.id();
        assert.strictEqual(bodies(box, B).filter(m => m.dev === cd).length, 0);
    });
}
t('B3 Uhr 1 h vor und danach richtig gestellt: nichts friert ein, Alte bleiben alt', async () => {
    const clk = movable(3600000), box = F.mailbox(), a = await F.client(box, A, { now: clk.now }), b = await F.client(box, B), c = await F.client(box, C), bd = await b.id();
    const g = await a.chat.groups.create('G', [B, C]); await b.sync(); await b.chat.groups.accept(g.id);
    await a.chat.groups.manage(g.id, { name: 'alt' });
    const later = hold(box, bd);
    clk.off = 0;
    await a.chat.groups.manage(g.id, { remove: [C] }); await b.sync();
    await a.chat.groups.manage(g.id, { name: 'neu' }); await b.sync();
    later(); await b.sync();
    assert.deepStrictEqual(await members(b, g.id), [A, B].sort());
    assert.strictEqual((await b.chat.groups.info(g.id)).name, 'neu');
    await a.chat.groups.manage(g.id, { add: [C] }); await b.sync();
    assert.ok((await members(b, g.id)).includes(C));
});
t('B4 alter Austritt (nie neu aufgenommen, Uhr 1 h vor) kommt nach der Wieder-Aufnahme an: sie gewinnt', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B), c = await F.client(box, C, { now: () => Date.now() + 3600000 });
    const g = await a.chat.groups.create('G', [B, C]); for (const z of [b, c]) { await z.sync(); await z.chat.groups.accept(g.id); }
    await c.chat.groups.leave(g.id);
    const later = hold(box, await b.id());
    await a.sync(); await a.chat.groups.manage(g.id, { add: [C] }); await b.sync(); await c.sync();
    later(); await b.sync();
    assert.ok((await members(b, g.id)).includes(C));
    assert.strictEqual((await c.chat.groups.all()).length, 1);
});
t('B4 wieder aufgenommen, während der eigene Austritt noch nicht zugestellt ist: er wird verworfen', async () => {
    const { box, a, b, c, gid } = await trio();
    box.fail = (u, act) => (u === C && (act === 'devices' || act === 'devices_many') ? F.err(503, 'x') : null);
    await c.chat.groups.leave(gid);
    assert.ok((await c.store.list('gnote')).length);
    await a.chat.groups.manage(gid, { remove: [C] }); await a.chat.groups.manage(gid, { add: [C] });
    await c.sync().catch(() => {});
    box.fail = null;
    assert.strictEqual((await c.chat.groups.all()).length, 1);
    assert.strictEqual((await c.store.list('gnote')).filter(x => x.value.payload.op === 'leave').length, 0);
    await sleep(3100); await c.sync(); await a.sync(); await b.sync();
    for (const who of [a, b]) assert.ok((await members(who, gid)).includes(C));
});

// ---------------------------------------------------------------- D1–D4: vorübergehende Fehler
const down = () => F.err(503, 'x', 'Fehler 503.');
t('D3 neues Gerät, dessen Paket-Abfrage mit 503 scheitert: das gute Gerät derselben Person bekommt weiter alles', async () => {
    const { box, a, b, c, conv } = await trioAdj();
    await a.chat.send(conv, { text: 'eins' }); await c.sync();
    await (await F.client(box, C)).id();
    let n = 0; box.fail = (u, x, d) => (u === A && x === 'bundles' && d.uid === C && n++ === 0 ? down() : null);
    for (let i = 0; i < 5; i++) await a.chat.send(conv, { text: 'm' + i });
    for (let i = 0; i < 2; i++) { await b.sync(); await c.sync(); }
    assert.strictEqual((await msgs(c, conv)).length, 6);
    assert.strictEqual((await msgs(b, conv)).length, 6);
    assert.deepStrictEqual((await msgs(a, conv)).map(m => (m.missed || []).length), [0, 0, 0, 0, 0, 0]);
});
t('D3 Zweiergruppe: nach einem 503 geht „noch einmal“ nach der kurzen Pause wieder', async () => {
    const box = F.mailbox(), clk = movable(0), a = await F.client(box, A, { now: clk.now }), b = await F.client(box, B);
    let n = 0; box.fail = (u, x) => (u === A && x === 'bundles' && n++ === 0 ? down() : null);
    const g = await a.chat.groups.create('G', [B]), conv = 'g:' + g.id;
    await a.chat.send(conv, { text: 'x' }).catch(() => {});
    clk.off = 6000;
    await a.chat.send(conv, { text: 'noch einmal' });
    await b.sync(); await b.chat.groups.accept(g.id); await b.sync();
    assert.ok((await msgs(b, conv)).some(m => m.text === 'noch einmal'));
    assert.strictEqual((await a.store.list('gbad')).length, 0, 'Vorübergehendes wird nicht gemerkt');
});
t('D Server kurz gestört, danach normal: nichts geht still verloren, die Person holt ohne neuen Schlüssel auf; 429 achtet Retry-After', async () => {
    const { clk, box, a, b, c, gid, conv } = await trioAdj();
    await a.chat.send(conv, { text: 'vorher' });
    await (await F.client(box, C)).id();
    let n = 0; box.fail = (u, x, d) => (u === A && x === 'bundles' && d.uid === C ? (n++, Object.assign(F.err(429, 'rate'), { retryAfter: 30 })) : null);
    await a.chat.send(conv, { text: 'm0' });
    const sid = (await a.store.get('grp', gid)).my.sid;
    clk.off = 10000; await a.chat.send(conv, { text: 'm1' });
    assert.strictEqual(n, 1, 'vor Ablauf von Retry-After keine neue Abfrage');
    box.fail = null; clk.off = 31000; await a.chat.send(conv, { text: 'm2' });
    const g = await a.store.get('grp', gid);
    assert.strictEqual(g.my.sid, sid);
    assert.strictEqual(g.my.devices.filter(x => x.startsWith(C)).length, 2);
    for (let i = 0; i < 2; i++) { await b.sync(); await c.sync(); }
    assert.strictEqual((await msgs(b, conv)).length, 4);
    assert.strictEqual((await msgs(c, conv)).length, 4);
});
t('D (Schutz) Aufholen nach dem Ausfall gibt Entfernten nie einen Schlüssel', async () => {
    const { clk, box, a, gid, conv } = await trioAdj();
    let fail = true; box.fail = (u, x, d) => (fail && u === A && x === 'bundles' && d.uid === C ? down() : null);
    await (await F.client(box, C)).id();
    await a.chat.send(conv, { text: 'eins' });
    await a.chat.groups.manage(gid, { remove: [C] }); fail = false; clk.off = 3600000;
    const n = gEnvs(box).length;
    await a.chat.send(conv, { text: 'ohne C' });
    assert.ok(!gEnvs(box).slice(n).some(m => m.to === C));
});

// ---------------------------------------------------------------- E1: wachsende kurze Pause, Einzelchat je Gerät
t('E1 wiederholtes Scheitern: die kurze Pause wächst (5, 10, 20, 40, 60 s) und beginnt nach Erfolg wieder bei 5', async () => {
    const { clk, box, a, conv } = await trioAdj();
    await a.chat.send(conv, { text: 'vorher' });
    await (await F.client(box, C)).id();
    let n = 0, bad = true; box.fail = (u, x, d) => (u === A && x === 'bundles' && d.uid === C && (n++, bad) ? down() : null);
    const at = async s => { clk.off = s * 1000; await a.chat.send(conv, { text: 'x' }); return n; };
    const seen = [];
    for (const s of [1, 5, 7, 12, 18, 30, 39, 72, 80, 134, 141]) seen.push(await at(s));
    //             1.  <5  2.  <10 3.  <20 4.  <40 5.   <60 nach dem fünften
    assert.deepStrictEqual(seen, [1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6]);
    bad = false; await at(200);
    const first = n;
    await (await F.client(box, C)).id();
    bad = true; await at(201); await at(207);
    assert.strictEqual(n, first + 2, 'nach Erfolg wieder 5 s');
});
t('E1 Einzelchat: ein neues Gerät ohne Paket hält das erreichbare alte nicht auf', async () => {
    const { box, a, b } = await pair();
    await (await F.client(box, B)).id();
    box.fail = (u, x, d) => (u === A && x === 'bundles' && d.uid === B ? down() : null);
    await a.chat.send(B, { text: 'kommt an' });
    await b.sync();
    assert.ok((await msgs(b, A)).some(m => m.text === 'kommt an'));
});
t('E1 (Schutz) Einzelchat: erreicht die Nachricht gar kein Gerät der Person, gibt es den Fehler', async () => {
    const box = F.mailbox(), a = await F.client(box, A), b = await F.client(box, B);
    await b.id();
    box.fail = (u, x) => (u === A && x === 'bundles' ? down() : null);
    await assert.rejects(() => a.chat.send(B, { text: 'x' }));
    assert.strictEqual((await msgs(a, B)).length, 0);
});

// ---------------------------------------------------------------- M1: im Einzelchat einzeln nachliefern
const failOnce = (box, uid, whom) => { let n = 0; box.fail = (u, x, d) => (u === uid && x === 'bundles' && d.uid === whom && n++ === 0 ? down() : null); };
const rounds = async (...who) => { for (let i = 0; i < 4; i++) for (const c of who) await c.sync(); };
t('M1 neues Gerät der Person, dessen Paket-Abfrage einmal scheitert: bekommt die Nachricht später', async () => {
    const { box, a, b } = await pair(), b2 = await F.client(box, B);
    failOnce(box, A, B);
    await a.chat.send(B, { text: 'während' });
    assert.ok((await a.store.list('redo')).length === 1);
    box.fail = null; await rounds(a, b, b2);
    assert.ok((await b.texts(A)).includes('während'));
    assert.deepStrictEqual(await b2.texts(A), ['während']);
    assert.strictEqual((await a.store.list('redo')).length, 0);
    const m = (await msgs(a, B)).pop();
    assert.ok(!m.unsent && !m.missed);
});
t('M1 eigenes zweites Gerät, dessen Paket-Abfrage einmal scheitert: bekommt die Kopie später', async () => {
    const { box, a } = await pair(), a2 = await F.client(box, A);
    await a.chat.ownDevices(); await a.chat.decide(A, await a2.id(), true); await a2.chat.ownDevices(); await a2.chat.decide(A, await a.id(), true);
    failOnce(box, A, A);
    await a.chat.send(B, { text: 'kopie' });
    box.fail = null; await rounds(a, a2);
    assert.ok((await a2.mine(B)).includes('kopie'));
});
for (const [label, undo] of [['abgelehnt', async (a, dev) => a.chat.decide(B, dev, false)], ['entfernt', async (a, dev, b2) => { await b2.chat.removeDevice(dev); }], ['blockiert', async (a, dev, b2, box) => { box.blocks[A] = [B]; }]]) {
    t('M1 (Rechte) vor dem Nachliefern ' + label + ': nichts geht mehr an das Gerät, der Eintrag ist weg', async () => {
        const { box, a } = await pair(), b2 = await F.client(box, B), dev = await b2.id();
        failOnce(box, A, B);
        await a.chat.send(B, { text: 'während' });
        box.fail = null;
        await undo(a, dev, b2, box);
        const before = bodies(box, A).filter(m => m.dev === dev).length;
        await rounds(a);
        assert.strictEqual(bodies(box, A).filter(m => m.dev === dev).length, before);
        assert.strictEqual((await a.store.list('redo')).length, 0);
    });
}
// ---------------------------------------------------------------- Vorgemerktes: nur die Nummer, Inhalt beim Nachliefern aus dem Verlauf
const stored = async a => JSON.stringify((await a.store.list('redo')).map(x => x.value));
/** A schreibt B, während das Paket des neuen Geräts nicht zu holen ist → { m, neu = neues Gerät, alt = bekanntes } */
async function outage(make, text) {
    let ahead = 0;
    const box = F.mailbox(), a = await F.client(box, A, { now: () => Date.now() + ahead }), b = await F.client(box, B);
    await a.chat.send(B, { text: 'hallo' }); await b.sync(); await b.chat.send(A, { text: 'zurück' }); await a.sync();
    const neu = await make(box, B), dev = await neu.id();
    const fail = () => { box.fail = (u, x, d) => (u === A && x === 'bundles' && d.uid === B ? down() : null); };
    fail();
    const m = await a.chat.send(B, { text });
    const heal = async () => { box.fail = null; for (let i = 0; i < 4; i++) { ahead += 61000; await a.sync(); await b.sync(); await neu.sync(); } };
    return { box, a, b, neu, dev, m, heal, later: ms => { ahead += ms; } };
}
const changedLate = async make => {
    for (const during of [true, false]) {
        const when = during ? 'während des Ausfalls' : 'nach dem Ausfall';
        const d = await outage(make, 'GEHEIM');
        assert.ok(!(await stored(d.a)).includes('GEHEIM'), 'vorgemerkt ist nur die Nummer');
        await d.a.chat.react(B, d.m.id, '👍');
        if (!during) d.box.fail = null;
        await d.a.chat.remove(B, d.m.id);
        assert.ok(!(await d.a.store.list('redo')).some(x => x.value.kind !== 'del'), when + ': mit dem Löschen sind die Einträge dazu weg');
        await d.heal();
        assert.deepStrictEqual(await d.neu.texts(A), [], when + ': gelöscht');
        assert.ok(!(await d.b.texts(A)).includes('GEHEIM'), when);
        assert.strictEqual((await d.a.store.list('redo')).length, 0, when);
        const e = await outage(make, 'GEHEIM');
        if (!during) e.box.fail = null;
        await e.a.chat.edit(B, e.m.id, 'KORRIGIERT');
        assert.ok(!(await stored(e.a)).includes('GEHEIM'), when);
        await e.heal();
        assert.deepStrictEqual(await e.neu.texts(A), ['KORRIGIERT'], when + ': bearbeitet');
        assert.strictEqual((await e.a.store.list('redo')).length, 0, when);
    }
};
t('Nachliefern (Browser): nach Löschen oder Bearbeiten geht nie der alte Inhalt hinaus', () => changedLate((box, uid) => F.client(box, uid)));
t('Nachliefern: ein älterer Eintrag mit Inhalt verliert ihn und folgt dem Verlauf', async () => {
    const d = await outage((box, uid) => F.client(box, uid), 'neu aus dem Verlauf');
    const [x] = await d.a.store.list('redo');
    await d.a.store.tx(async tx => { tx.put('redo', x.id, { to: B, device: d.dev, late: true, payload: { t: 'msg', id: d.m.id, at: d.m.at, conv: B, text: 'ALTER INHALT' } }); });
    await d.a.sync();   // die Abfrage scheitert noch: der Inhalt ist trotzdem schon weg
    assert.ok(!(await stored(d.a)).includes('ALTER INHALT'));
    await d.heal();
    assert.deepStrictEqual(await d.neu.texts(A), ['neu aus dem Verlauf']);
});
t('Nachliefern: je Abruf eine Blockierliste und eine Paket-Abfrage je Gerät, höchstens 20 Einträge', async () => {
    const d = await outage((box, uid) => F.client(box, uid), 'm0');
    for (let i = 1; i < 45; i++) await d.a.chat.send(B, { text: 'm' + i });
    const count = async name => { const n = d.box.calls.length; d.later(61000); await d.a.sync(); return d.box.calls.slice(n).filter(q => q.uid === A && q.a === name).length; };
    for (let i = 0; i < 3; i++) { const n = d.box.calls.length; d.later(61000); await d.a.sync(); const q = d.box.calls.slice(n).filter(c => c.uid === A); for (const name of ['blocks', 'bundles', 'devices']) assert.ok(q.filter(c => c.a === name).length <= 1, name + ' ' + q.map(c => c.a)); }
    assert.strictEqual((await d.a.store.list('redo')).length, 45);
    d.box.fail = null;
    d.later(6 * 3600000);
    assert.strictEqual(await count('blocks'), 1);
    assert.strictEqual((await d.a.store.list('redo')).length, 25, '20 je Abruf');
    await d.heal();
    assert.strictEqual((await d.a.store.list('redo')).length, 0);
    assert.deepStrictEqual(await d.neu.texts(A), Array.from({ length: 45 }, (_, i) => 'm' + i), 'in der Reihenfolge');
});

t('Nachliefern: nicht mehr im Verlauf und nicht gelöscht → eine Hinweiszeile je Gerät mit Anzahl; Gelöschtes bleibt still', async () => {
    const d = await outage((box, uid) => F.client(box, uid), 'eins');
    const zwei = await d.a.chat.send(B, { text: 'zwei' }), drei = await d.a.chat.send(B, { text: 'drei' });
    await d.a.chat.remove(B, drei.id);
    const gone = (await d.a.store.history(B)).filter(m => m.id === d.m.id || m.id === zwei.id);
    await d.a.store.tx(async tx => { for (const m of gone) { tx.delMessage(B, m); tx.del('mid', B + '|' + m.id); } });
    await d.heal();
    const l = (await lines(d.a, B)).filter(m => m.kind === 'lost');
    assert.deepStrictEqual(l.map(m => [m.n, m.from, m.text.includes('nicht mehr nachgeliefert')]), [[2, B, true]]);
    assert.strictEqual((await d.a.store.list('redo')).length, 0);
    assert.deepStrictEqual(await d.neu.texts(A), []);
    const e = await outage((box, uid) => F.client(box, uid), 'weg');
    await e.a.chat.remove(B, e.m.id); await e.heal();
    assert.strictEqual((await lines(e.a, B)).filter(m => m.kind === 'lost').length, 0);
});
const quotes = async make => {
    const d = await outage(make, 'GEHEIM');
    await d.heal();
    await d.b.chat.send(A, { text: 'dazu', reply: { id: d.m.id, text: 'GEHEIM', me: false } }); await d.a.sync();
    await d.a.chat.send(B, { text: 'selbst', reply: { id: d.m.id, text: 'GEHEIM', me: true } }); await d.b.sync();
    const all = async c => JSON.stringify(await c.store.history(c === d.b ? A : B));
    assert.ok((await all(d.a)).includes('GEHEIM') && (await all(d.b)).includes('GEHEIM'));
    await d.a.chat.remove(B, d.m.id); await d.b.sync();
    assert.ok(!(await all(d.a)).includes('GEHEIM'), 'beim Löschen: eigener Verlauf');
    assert.ok(!(await all(d.b)).includes('GEHEIM'), 'beim Empfang der Löschung');
    await d.b.chat.send(A, { text: 'spät', reply: { id: d.m.id, text: 'GEHEIM', me: false } }); await d.a.sync();
    assert.ok(!(await all(d.a)).includes('GEHEIM'), 'ein später eintreffendes Zitat bleibt leer');
};
t('Löschen leert die Zitate der Nachricht im Verlauf, auch beim Empfänger', () => quotes((box, uid) => F.client(box, uid)));
t('Zitat einer Nachricht, deren Löschung vor ihr ankam: bleibt leer', async () => {
    const d = await outage((box, uid) => F.client(box, uid), 'GEHEIM');
    d.box.fail = null;
    await d.a.chat.remove(B, d.m.id); await d.neu.sync();
    await d.a.chat.send(B, { text: 'später', reply: { id: d.m.id, text: 'GEHEIM', me: true } }); await d.neu.sync();
    assert.deepStrictEqual(await d.neu.texts(A), ['später']);
    assert.ok(!JSON.stringify(await d.neu.store.history(A)).includes('GEHEIM'));
});
t('Senden: ein Gerät in der Wartezeit wird gleich vorgemerkt, ohne sein Paket neu abzufragen', async () => {
    const d = await outage((box, uid) => F.client(box, uid), 'eins');
    d.later(61000); await d.a.sync();   // Nachliefern scheitert → Wartezeit läuft
    const n = d.box.calls.length;
    await d.a.chat.send(B, { text: 'zwei' });
    assert.strictEqual(d.box.calls.slice(n).filter(q => q.uid === A && q.a === 'bundles').length, 0);
    assert.strictEqual((await d.a.store.list('redo')).length, 2);
    await d.heal();
    assert.deepStrictEqual(await d.neu.texts(A), ['eins', 'zwei']);
    assert.ok((await d.b.texts(A)).includes('zwei'));
});

t('Gruppe: fehlt einem eigenen anderen Gerät der Schlüssel, steht einmal ein Hinweis in der Gruppe', async () => {
    const { box, a, conv } = await trio(), a2 = await F.client(box, A), dev = await a2.id();
    await a.chat.ownDevices(); await a.chat.decide(A, dev, true);
    box.view = (u, x, o) => { if (u === A && x === 'bundles') o.bundles = o.bundles.filter(z => z.device !== dev); return o; };
    for (let i = 0; i < 3; i++) await a.chat.send(conv, { text: 'm' + i });
    assert.deepStrictEqual((await lines(a, conv)).filter(m => m.act === 'own').map(m => m.device), [dev]);
});
t('Anhang: lässt sich der Verlauf nach einem Sendefehler nicht lesen, bleibt der Anhang beim Server', async () => {
    const { box, a } = await pair();
    box.fail = (u, x) => { if (u === A && x === 'blob_put') a.store.history = async () => { throw Object.assign(new Error('gesperrt'), { code: 'locked' }); }; return u === A && x === 'bundles' ? down() : null; };
    await (await F.client(box, B)).id();
    box.fail = (u, x) => { if (u === A && x === 'blob_put') a.store.history = async () => { throw Object.assign(new Error('gesperrt'), { code: 'locked' }); }; return null; };
    const real = a.store.tx.bind(a.store);
    let broken = false;
    a.store.tx = async fn => { if (broken) throw Object.assign(new Error('gesperrt'), { code: 'locked' }); return real(fn); };
    const put = box.fail; box.fail = (u, x) => { const r = put(u, x); if (u === A && x === 'blob_put') broken = true; return r; };
    await a.chat.sendImage(B, png(20, 20), 'x').then(() => assert.fail('ging doch'), () => {});
    assert.strictEqual(Object.keys(box.blobs).length, 1);
});

// ---------------------------------------------------------------- Rundlauf gegen die App
const APP = process.env.GCHAT_APP_BACKEND, OLD = process.env.GCHAT_OLD_BACKEND;
if (APP) {
    const { Chat } = require(path.resolve(APP, 'chat.js'));
    const appClient = (box, uid, Kind = Chat, mem = {}) => {
        const app = { db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: 't', account: { vrc_id: uid } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } };
        const c = new Kind(app, { encrypt: s => s, decrypt: s => s });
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
    t('Nachliefern (App-Gerät als Empfänger): nach Löschen oder Bearbeiten geht nie der alte Inhalt hinaus', () => changedLate(async (box, uid) => appClient(box, uid)));
    t('App: eine alte zurückgehaltene Verwaltung des Browsers – der neue Stand holt Entfernte nicht zurück', async () => {
        const { box, a, x } = await both(), c = await F.client(box, C);
        const g = await a.chat.groups.create('G', [B, C]);
        await x.sync(); await c.sync();
        const xd = await x.id();
        await a.chat.groups.manage(g.id, { name: 'Z' });
        const held = box.inbox.filter(m => m.to === xd); box.inbox = box.inbox.filter(m => m.to !== xd);
        await a.chat.groups.manage(g.id, { remove: [C] });
        await x.sync(); box.inbox.push(...held); await x.sync();
        // ein älterer App-Stand nimmt die alte Liste noch an – das behebt erst die neue App
        const newApp = require('fs').readFileSync(path.resolve(APP, 'chat.js'), 'utf8').includes('gTombs');
        assert.strictEqual(x.app.groups()[g.id].members.includes(C), !newApp);
    });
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
    if (OLD) {
        const Old = require(path.resolve(OLD, 'chat.js')).Chat;
        for (const [label, First, Second] of [['neue App legt an, alte liest', Chat, Old], ['alte App legt an, neue liest', Old, Chat]]) t('App ↔ App (' + label + '): Gruppe, Nachrichten, Mitgliedswechsel, Verlassen', async () => {
            const box = F.mailbox(), x = appClient(box, A, First), y = appClient(box, B, Second), z = appClient(box, C, First);
            await x.id(); await y.id(); await z.id();
            const conv = (await x.app.action('chat_group_create', { name: 'G', members: B + ' ' + C })).uid;
            const all = async () => { for (const p of [x, y, z, x, y, z]) await p.sync(); };
            await all();
            await x.app.send(conv, 'eins'); await all();
            await y.app.send(conv, 'zwei'); await all();
            for (const p of [x, y, z]) assert.deepStrictEqual(p.texts(conv), ['eins', 'zwei']);
            await x.app.action('chat_group_members', { uid: conv, remove: C }); await all();
            await x.app.send(conv, 'ohne C'); await all();
            assert.ok(y.texts(conv).includes('ohne C') && !z.texts(conv).includes('ohne C'));
            await y.app.action('chat_group_leave', { uid: conv }); await all();
            assert.deepStrictEqual(x.app.groups()[conv.slice(2)].members, [A]);
        });
        t('N4 ältere App ohne „by“: derselbe Schlüssel unter zwei Namen wird nie stillschweigend zugeordnet', async () => {
            const box = F.mailbox(), x = appClient(box, A, Old), b = await F.client(box, B), c = await F.client(box, C);
            await x.id(); await b.id(); await c.id();
            const conv = (await x.app.action('chat_group_create', { name: 'G', members: B + ' ' + C })).uid, gid = conv.slice(2);
            await b.sync(); await c.sync(); await b.chat.groups.accept(gid); await c.chat.groups.accept(gid);
            await x.app.send(conv, 'vorher'); await b.sync(); await b.sync(); await c.sync(); await c.sync();
            assert.deepStrictEqual((await msgs(b, conv)).map(m => [m.text, !!m.unsure]), [['vorher', false]]);
            const p = (await c.store.list('gpeer')).find(z => z.id.includes(A)), sid = p.id.split('|')[2];
            await c.chat.e2e.sendPayload(B, { t: 'gctl', op: 'key', gid, sid, ck: p.value.ck, idx: p.value.idx, sigPub: p.value.pub, at: Date.now() }); await b.sync();
            assert.deepStrictEqual((await msgs(b, conv)).map(m => !!m.unsure), [true], 'schon Gezeigtes bleibt ungekennzeichnet');
            await x.app.send(conv, 'nachher'); await b.sync(); await b.sync();
            assert.ok((await msgs(b, conv)).every(m => m.unsure));
        });
        t('Verträglichkeit: alte App, neue App und Browser in einer Gruppe, jede Seite als Ersteller', async () => {
            for (const admin of ['alt', 'neu', 'web']) {
                const box = F.mailbox(), o = appClient(box, A, Old), n = appClient(box, B), w = await F.client(box, C);
                await o.id(); await n.id();
                const appSide = (x, u) => ({ u, sync: x.sync, send: (c, text) => x.app.send(c, text), texts: async c => x.texts(c),
                    act: (c, text, p) => x.app.control(c, Object.assign({ ref: x.list(c).find(m => m.text === text).id }, p)),
                    mem: (c, add, remove) => x.app.action('chat_group_members', { uid: c, add, remove }),
                    create: async m => (await x.app.action('chat_group_create', { name: 'M', members: m.join(' ') })).uid });
                const P = { alt: appSide(o, A), neu: appSide(n, B), web: { u: C, sync: () => w.sync(), send: (c, text) => w.chat.send(c, { text }), texts: async c => (await msgs(w, c)).map(m => m.text),
                    act: async (c, text, p) => { const id = (await msgs(w, c)).find(m => m.text === text).id; return p.t === 'edit' ? w.chat.edit(c, id, p.text) : w.chat.remove(c, id); },
                    mem: (c, add, remove) => w.chat.groups.manage(c.slice(2), { add: add ? [add] : [], remove: remove ? [remove] : [] }),
                    create: async m => 'g:' + (await w.chat.groups.create('M', m)).id } };
                const all = async () => { for (let i = 0; i < 3; i++) for (const k in P) await P[k].sync(); };
                const others = Object.keys(P).filter(k => k !== admin), conv = await P[admin].create(others.map(k => P[k].u));
                await all();
                if ((await w.chat.groups.info(conv.slice(2))).invite) await w.chat.groups.accept(conv.slice(2));
                for (const k in P) {
                    await P[k].send(conv, 'von ' + k); await P[k].send(conv, 'weg ' + k); await P[k].send(conv, 'alt ' + k); await all();
                    await P[k].act(conv, 'weg ' + k, { t: 'del' }); await P[k].act(conv, 'alt ' + k, { t: 'edit', text: 'neu ' + k }); await all();
                }
                const want = ['von alt', 'neu alt', 'von neu', 'neu neu', 'von web', 'neu web'].sort();
                for (const k in P) assert.deepStrictEqual((await P[k].texts(conv)).sort(), want, admin + ': ' + k);
                const victim = others[0];
                await P[admin].mem(conv, '', P[victim].u); await all();
                for (const k in P) if (k !== victim) await P[k].send(conv, 'geheim ' + k);
                await all();
                assert.ok(!(await P[victim].texts(conv)).some(x => x.startsWith('geheim')), admin + ': Entfernte liest mit');
                await P[admin].mem(conv, P[victim].u, ''); await all();
                for (const k in P) if (k !== victim) await P[k].send(conv, 'zurück ' + k);
                await all();
                // eine alte App als Mitglied bleibt nach dem Entfernen „raus“ (ihr Stand); alle anderen lesen nach der Wieder-Aufnahme wieder
                if (victim !== 'alt') assert.ok((await P[victim].texts(conv)).some(x => x.startsWith('zurück')), admin + ': ' + victim + ' liest nach Wieder-Aufnahme nicht');
            }
        });
        const skewed = async (ms, fn) => { const real = Date.now; Date.now = () => real() + ms; try { return await fn(); } finally { Date.now = real; } };
        t('C2 Ersteller-App mit Uhr 1 Tag vor, Uhr gestellt, App aktualisiert: die neuen Änderungen wirken sofort', async () => {
            const box = F.mailbox(), mem = {}, a0 = appClient(box, A, Old, mem), b = await F.client(box, B); await a0.id(); await b.id(); await (await F.client(box, D)).id(); await (await F.client(box, C)).id();
            const conv = (await skewed(86400000, () => a0.app.action('chat_group_create', { name: 'G', members: B + ' ' + C }))).uid, gid = conv.slice(2); await b.sync(); await b.chat.groups.accept(gid);
            const a = appClient(box, A, undefined, mem);
            await a.app.action('chat_group_members', { uid: conv, add: D, name: 'neu' }); await b.sync();
            assert.strictEqual((await b.chat.groups.info(gid)).name, 'neu');
            assert.ok((await members(b, gid)).includes(D));
            await a.app.action('chat_group_members', { uid: conv, remove: C }); await b.sync();
            assert.ok(!(await members(b, gid)).includes(C));
        });
        t('C2 Sicherung am Gerät des Erstellers zurückgespielt (Uhr war 1 Tag vor): der neue Stand gilt', async () => {
            const box = F.mailbox(), mem = {}, a = appClient(box, A, undefined, mem), b = await F.client(box, B), d = await F.client(box, D); await a.id(); await b.id(); await d.id();
            const conv = (await a.app.action('chat_group_create', { name: 'G', members: B })).uid, gid = conv.slice(2); await b.sync(); await b.chat.groups.accept(gid);
            const key = Object.keys(mem).find(k => k.startsWith('chat_groups')), old = mem[key];
            await skewed(86400000, () => a.app.action('chat_group_members', { uid: conv, name: 'Zukunft' })); await b.sync();
            mem[key] = old;
            await a.app.action('chat_group_members', { uid: conv, add: D, name: 'nachher' }); await b.sync();
            assert.strictEqual((await b.chat.groups.info(gid)).name, 'nachher');
            assert.strictEqual((await members(b, gid)).length, 3);
        });
        t('C2 ein alter Stand, noch einmal zugestellt, hebt auch bei vorgehender Uhr keine Entfernung auf', async () => {
            const box = F.mailbox(), a = appClient(box, A), b = await F.client(box, B), c = await F.client(box, C); await a.id(); const bd = await b.id(); await c.id();
            const conv = (await a.app.action('chat_group_create', { name: 'G', members: B + ' ' + C })).uid, gid = conv.slice(2); await b.sync(); await b.chat.groups.accept(gid);
            await a.app.action('chat_group_members', { uid: conv, name: 'vorher' });
            const later = hold(box, bd);
            await skewed(3600000, () => a.app.action('chat_group_members', { uid: conv, remove: C })); await b.sync();
            later(); await b.sync();
            assert.ok(!(await members(b, gid)).includes(C));
            await b.chat.send(conv, { text: 'geheim' });
            assert.ok(!bodies(box, B).some(m => m.to === C && m.body.startsWith('{"g"')));
        });
        t('C4 verpasste Aufnahme über den neuen Ersteller nachgeholt: der spätere Austritt wirkt', async () => {
            const box = F.mailbox(), mem = {}, a0 = appClient(box, A, Old, mem), b = await F.client(box, B), d = await F.client(box, D); await a0.id(); const bd = await b.id(); await d.id();
            const conv = (await a0.app.action('chat_group_create', { name: 'G', members: B })).uid, gid = conv.slice(2); await b.sync(); await b.chat.groups.accept(gid);
            await a0.app.action('chat_group_members', { uid: conv, add: D });
            box.inbox = box.inbox.filter(m => m.to !== bd); await d.sync(); await d.chat.groups.accept(gid);
            const a = appClient(box, A, undefined, mem);
            await a.app.send(conv, 'von neuer App'); await b.sync(); await d.sync();
            assert.ok((await members(b, gid)).includes(D));
            await d.chat.groups.leave(gid); await b.sync();
            assert.ok(!(await members(b, gid)).includes(D));
        });
        t('B4 Ersteller auf altem Stand: Austritt trotz falscher Uhr wie bisher (Rückfall auf die Uhr)', async () => {
            for (const ms of [3600000, -30000]) {
                const box = F.mailbox(), x = appClient(box, A, Old), b = await F.client(box, B), c = await F.client(box, C, { now: () => Date.now() + ms });
                await x.id(); await b.id(); await c.id();
                const conv = (await x.app.action('chat_group_create', { name: 'G', members: B + ' ' + C })).uid, gid = conv.slice(2);
                await b.sync(); await c.sync(); await b.chat.groups.accept(gid); await c.chat.groups.accept(gid);
                await c.chat.groups.leave(gid); await b.sync();
                assert.ok(!(await members(b, gid)).includes(C), 'Uhr ' + ms);
            }
        });
        t('D4 (Schutz) Zufallsläufe: Uhren springen, der Server hält zurück und vertauscht – Entfernte kommen nie zurück', async () => {
            let s = 1;
            const rnd = () => (s = (s * 1103515245 + 12345) % 2147483648) / 2147483648, E = F.U('e');
            let back = 0, steps = 0;
            for (let run = 0; run < 40; run++) {
                const clk = movable(0), box = F.mailbox(), a = await F.client(box, A, { now: clk.now }), b = await F.client(box, B), x = appClient(box, C), d = await F.client(box, D);
                const bd = await b.id(), xd = await x.id(); await d.id();
                const g = await a.chat.groups.create('G', [B, C]); await b.sync(); await x.sync();
                const ops = [];
                for (let k = 0; k < 7; k++) {
                    clk.off = [0, 0, 3600000, 86400000, -7200000, 240000, 3e10][Math.floor(rnd() * 7)];
                    const mem = (await a.chat.groups.info(g.id)).members, who = rnd() < 0.5 ? D : E, n0 = box.nextId, r = rnd();
                    await a.chat.groups.manage(g.id, r < 0.25 ? { name: 'n' + k } : mem.includes(who) ? { remove: [who] } : { add: [who] });
                    ops.push({ members: (await a.chat.groups.info(g.id)).members, ids: box.inbox.filter(m => m.id >= n0) });
                }
                for (const [dev, who, have] of [[bd, b, async () => (await b.chat.groups.info(g.id)).members], [xd, x, async () => x.app.groups()[g.id].members]]) {
                    const mine = ops.map((o, k) => ({ k, m: o.ids.filter(m => m.to === dev) })).filter(z => z.m.length);
                    for (let i = mine.length - 1; i > 0; i--) { const j = Math.floor(rnd() * (i + 1)); if (rnd() < 0.6) [mine[i], mine[j]] = [mine[j], mine[i]]; }
                    box.inbox = box.inbox.filter(m => m.to !== dev);
                    let top = -1;
                    for (const z of mine) {
                        box.inbox.push(...z.m); await who.sync(); steps++;
                        if (z.k > top) top = z.k;
                        back += (await have()).filter(u => !ops[top].members.includes(u)).length;
                    }
                }
            }
            assert.ok(steps > 300, String(steps));
            assert.strictEqual(back, 0);
        });
        t('D4 (Grenze) Ersteller spielt einen Stand zurück, D war bei vorgehender Uhr aufgenommen: Wieder-Aufnehmen wirkt erst nach dieser Zeit', async () => {
            const box = F.mailbox(), mem = {}, a = appClient(box, A, undefined, mem), b = await F.client(box, B), d = await F.client(box, D); await a.id(); await b.id(); await d.id();
            const conv = (await a.app.action('chat_group_create', { name: 'G', members: B })).uid, gid = conv.slice(2); await b.sync(); await b.chat.groups.accept(gid);
            const key = Object.keys(mem).find(k => k.startsWith('chat_groups')), old = mem[key];
            const real = Date.now, later = async (ms, fn) => { Date.now = () => real() + ms; try { return await fn(); } finally { Date.now = real; } };
            await later(86400000, () => a.app.action('chat_group_members', { uid: conv, add: D })); await b.sync();
            mem[key] = old;
            await a.app.action('chat_group_members', { uid: conv, name: 'x' }); await b.sync();
            await a.app.action('chat_group_members', { uid: conv, add: D }); await b.sync();
            assert.ok(!(await members(b, gid)).includes(D), 'bekannte Grenze');
            await later(2 * 86400000, async () => { await a.app.action('chat_group_members', { uid: conv, remove: D }); await a.app.action('chat_group_members', { uid: conv, add: D }); }); await b.sync();
            assert.ok((await members(b, gid)).includes(D));
        });
        t('Alte App ↔ Browser: Gruppe in beide Richtungen', async () => {
            const box = F.mailbox(), a = await F.client(box, A), x = appClient(box, B, Old);
            await x.id(); await a.chat.send(B, { text: 'hallo' }); await x.sync(); await x.app.send(A, 'zurück'); await a.sync();
            const made = (await x.app.action('chat_group_create', { name: 'Alt', members: A })).uid;
            await a.sync();
            await x.app.send(made, 'von alt'); await a.sync(); await a.sync();
            await a.chat.send(made, { text: 'vom Browser' }); await x.sync(); await x.sync();
            assert.deepStrictEqual(x.texts(made), ['von alt', 'vom Browser']);
            const g = await a.chat.groups.create('Web', [B]);
            await x.sync(); await x.sync();
            await a.chat.send('g:' + g.id, { text: 'w1' }); await x.sync(); await x.sync();
            assert.deepStrictEqual(x.texts('g:' + g.id), ['w1']);
        });
    }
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
