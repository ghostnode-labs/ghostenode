// SPDX-License-Identifier: AGPL-3.0-only
// Tests: GhostCommunity E6-V – Testvektoren für 🔒-Kanäle und Foto-Alben, unabhängig nachgerechnet NUR mit WebCrypto (crypto.subtle),
// also mit dem, was der Browser auch kann: node tools/tests/e2e_vectors_test.js
// Die Vektoren (tools/tests/fixtures/e2e/*.json, nur Testdaten) stammen aus den App-Modulen (VRC Nexus apps/vrc-nexus/tests/tools/gc-vectors.js,
// Formate: backend/roomcrypt.js und backend/albums.js). Die Bildbereinigung ist keine Krypto: hier nur auf Unversehrtheit geprüft.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const { webcrypto } = require('crypto');
const C = require('../../assets/js/gc-e2ecore.js');   // nur für die gemeinsame Kürzung (cut)
const S = webcrypto.subtle;

const DIR = path.join(__dirname, 'fixtures', 'e2e');
const vec = n => JSON.parse(fs.readFileSync(path.join(DIR, n + '.json'), 'utf8'));
const utf8 = s => new TextEncoder().encode(s);
const text = b => new TextDecoder().decode(b);
const unhex = h => new Uint8Array(Buffer.from(h, 'hex'));
const hex = b => Buffer.from(b).toString('hex');
const un64 = s => new Uint8Array(Buffer.from(s, 'base64'));
const b64 = b => Buffer.from(b).toString('base64');
const cat = (...a) => new Uint8Array(Buffer.concat(a.map(x => Buffer.from(x))));

// ---------- Bausteine (nur WebCrypto) ----------
const sha = async d => hex(await S.digest('SHA-256', typeof d === 'string' ? utf8(d) : d));
const hmac = async (key, data) => new Uint8Array(await S.sign('HMAC', await S.importKey('raw', key, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']), data));
const hkdf = async (ikm, salt, info, len) => new Uint8Array(await S.deriveBits({ name: 'HKDF', hash: 'SHA-256', salt, info: utf8(info) }, await S.importKey('raw', ikm, 'HKDF', false, ['deriveBits']), len * 8));
const aes = key => S.importKey('raw', key, 'AES-GCM', false, ['encrypt', 'decrypt']);
const seal = async (key, iv, aad, plain) => new Uint8Array(await S.encrypt({ name: 'AES-GCM', iv, additionalData: utf8(aad), tagLength: 128 }, await aes(key), plain));
const open = async (key, iv, aad, ct) => new Uint8Array(await S.decrypt({ name: 'AES-GCM', iv, additionalData: utf8(aad), tagLength: 128 }, await aes(key), ct));
const edSign = async (pkcs8, data) => new Uint8Array(await S.sign('Ed25519', await S.importKey('pkcs8', un64(pkcs8), 'Ed25519', false, ['sign']), data));
async function edVerify(pub, data, sig) {
    const k = un64(pub), s = un64(sig);
    if (k.length !== 32 || s.length !== 64) return false;
    return S.verify('Ed25519', await S.importKey('raw', k, 'Ed25519', false, ['verify']), s, data);
}

// ---------- Raum (Format v1) ----------
const MAX_STEPS = 2000;
async function chain(ck0, idx0, i) {
    if (i < idx0 || i - idx0 > MAX_STEPS) throw new Error('außerhalb der Kette');
    let ck = un64(ck0);
    for (let k = idx0; k < i; k++) ck = await hmac(ck, new Uint8Array([2]));
    const mk = await hmac(ck, new Uint8Array([1])), okm = await hkdf(mk, new Uint8Array(32), 'NexusGroupMsg-v1', 44);
    return { ck, mk, key: okm.subarray(0, 32), iv: okm.subarray(32) };
}
const roomAad = (room, sid, i) => 'nexus-room|' + room + '|' + sid + '|' + i;
const rkeyOk = p => Number.isInteger(p.room) && p.room > 0 && /^[0-9a-f]{16}$/.test(p.sid) && un64(p.ck).length === 32 && un64(p.sigPub).length === 32;
/** wie roomcrypt.js decryptRow → { text, verified } oder { pending } oder wirft */
async function openRow(room, sid, ck0, idx0, sigPub, row, devices) {
    const env = row.env;
    if (env.s !== sid) return { pending: true };
    const aad = roomAad(room, env.s, env.i), ct = un64(env.c);
    if (ct.length < 17 || !(await edVerify(sigPub, cat(utf8(aad), ct), env.sig))) throw new Error('Signatur der Sitzung ungültig');
    const c = await chain(ck0, idx0, env.i);
    const msg = JSON.parse(text(await open(c.key, c.iv, aad, ct)));
    if (msg.mid !== row.mid) throw new Error('Nachrichten-ID passt nicht');
    const d = (devices[row.author] || []).find(x => x.device === row.device);
    const verified = !!d && await edVerify(d.ik_sig, utf8(await roomReport(room, msg.mid, msg.at, msg.text)), msg.rs);
    return { msg, text: msg.text, verified };
}
const roomReport = async (room, mid, ts, t) => 'nexus-room-v1\n' + room + '\n' + mid + '\n' + ts + '\n' + await sha(t);
const roomEpoch = async (room, ids) => (await sha('nexus-room-epoch|' + room + '|' + ids.join(','))).slice(0, 32);

// ---------- Album (Format 2) ----------
const kidOf = async k => hex(await hmac(un64(k), utf8('nexus-album-kid'))).slice(0, 16);
const albumAad = (album, kid, pid, part) => 'nexus-album2|' + album + '|' + kid + '|' + pid + '|' + part;
async function albumKeys(k, album, pid, part) {
    const okm = await hkdf(un64(k), unhex(pid), 'nexus-album2-' + part + '|' + album, 44);
    return { key: okm.subarray(0, 32), iv: okm.subarray(32) };
}
async function albumOpen(album, k, row, part, ct) {
    const x = await albumKeys(k, album, row.pid, part);
    return open(x.key, x.iv, albumAad(album, row.kid, row.pid, part), ct);
}
async function albumMeta(album, k, row) {
    const m = JSON.parse(text(await albumOpen(album, k, row, 'meta', un64(row.meta))));
    if (m.v !== 2) throw new Error('Unbekanntes Format');
    if (m.dev !== row.device) throw new Error('Gerät passt nicht zum Bild');
    return m;
}
async function albumPhoto(album, k, row, ct) {
    const meta = await albumMeta(album, k, row), body = await albumOpen(album, k, row, 'photo', ct);
    if (await sha(body) !== meta.sha) throw new Error('Prüfsumme passt nicht');
    return { meta, body };
}
const albumReport = (album, pid, ts, h) => 'nexus-album-v1\n' + album + '\n' + pid + '\n' + ts + '\n' + h;
const albumEpoch = async (album, gen, ids) => (await sha('nexus-album-epoch|' + album + '|' + gen + '|' + ids.join(','))).slice(0, 32);
const UID = /^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10})$/, UID_MV2 = /^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/;
async function checkMembers(album, info, maxGen, re = UID) {
    const gen = info.gen, ids = info.members.map(m => m.vrc_id);
    if (!Number.isInteger(gen) || gen < 0 || !ids.every(x => re.test(x)) || ids.join(',') !== [...ids].sort().join(',')) throw new Error('ungültige Liste');
    if (await albumEpoch(album, gen, ids) !== info.epoch) throw new Error('Epoche passt nicht');
    if (gen < maxGen) throw new Error('ältere Liste');
    return (await sha(ids.join(','))).slice(0, 32);
}
const plainOf = v => {
    if (v.in.clean !== undefined) return un64(v.in.clean);
    const r = v.in.plain_recipe, data = new Uint8Array(r.data_length);
    for (let i = 0; i < data.length; i++) data[i] = (i * 31 + 7) & 0xff;
    return cat(unhex(r.head_hex), data, unhex(r.tail_hex));
};

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + e.message); } }
const rejects = async (fn, name) => { try { await fn(); } catch (e) { return; } throw new Error('nicht abgelehnt: ' + name); };

(async () => {
    await t('Raumschlüssel: Kette (0, 1, 99, 2000, Anfangsindex), AES-Schlüssel und IV', async () => {
        for (const v of vec('raumschluessel').vectors.filter(x => x.op === 'chain')) for (const s of v.steps) {
            const c = await chain(v.in.ck0, v.in.idx0, s.index);
            assert.deepStrictEqual([hex(c.ck), hex(c.mk), hex(c.key), hex(c.iv)], [s.chain_key_hex, s.message_key_hex, s.aes_key_hex, s.iv_hex], v.name + ' ' + s.index);
        }
    });
    await t('Raumschlüssel: Steuernachricht und Wechsel (neue Sitzung = neue Kennung, Kette und Signaturschlüssel)', async () => {
        for (const v of vec('raumschluessel').vectors) {
            if (v.op === 'rkey') assert.ok(rkeyOk(v.payload), v.name);
            if (v.op !== 'rotation') continue;
            const p = v.in.previous, s = v.session;
            const due = v.in.force || p.epoch !== v.in.epoch || p.count >= 100 || v.in.now_ms - p.created >= 7 * 86400000;
            assert.strictEqual(due, v.new_session, v.name);
            assert.strictEqual(s.sid !== p.sid && s.ck0 !== p.ck0 && s.sig_pub !== p.sig_pub, v.new_session, v.name);
            assert.strictEqual(v.in.epoch, await roomEpoch(7, v.in.members), v.name);
            if (v.new_session) assert.ok(rkeyOk(v.payload) && v.payload.sid === s.sid && v.payload.ck === s.ck0, v.name);
            else assert.strictEqual(v.payload, null);
        }
    });
    await t('Raumschlüssel: ungültige Fälle abgelehnt', async () => {
        for (const v of vec('raumschluessel').invalid) {
            if (v.op === 'chain') await rejects(() => chain(v.ck0, v.idx0, v.index), v.name);
            else assert.strictEqual(rkeyOk(v.payload), false, v.name);
        }
    });
    await t('Raumnachricht: verschlüsseln ergibt bytegleich die App-Zeile, öffnen ergibt den Klartext', async () => {
        const M = vec('raumnachricht');
        const devs = Object.fromEntries(M.devices.map(d => [d.person, [{ device: d.device, ik_sig: d.pub }]]));
        for (const v of M.vectors.filter(x => x.op === 'message')) {
            const s = v.in.session, st = v.steps, c = await chain(s.ck0, 0, s.index), aad = roomAad(M.room, s.sid, s.index);
            assert.deepStrictEqual([aad, hex(c.mk), hex(c.key), hex(c.iv)], [st.aad, st.message_key_hex, st.aes_key_hex, st.iv_hex], v.name);
            // Klartext selbst bauen: Feldreihenfolge t, mid, at, text, dev, ref?, reply?, emoji?, rs
            const want = JSON.parse(st.plaintext_json), send = v.in.send, dev = M.devices.find(d => d.person === v.in.author);
            const body = C.cut(String(send.text || ''), 4000);
            const msg = { t: ['edit', 'react'].includes(send.t) ? send.t : 'msg', mid: want.mid, at: v.in.at, text: body, dev: dev.device };
            if (send.ref) msg.ref = send.ref;
            if (send.reply) msg.reply = send.reply;
            if (send.emoji) msg.emoji = send.emoji;
            const payload = await roomReport(M.room, msg.mid, msg.at, msg.text);
            assert.strictEqual(payload, st.device_signature_payload, v.name);
            msg.rs = b64(await edSign(dev.priv_pkcs8, utf8(payload)));
            assert.strictEqual(JSON.stringify(msg), st.plaintext_json, v.name);
            const ct = await seal(c.key, c.iv, aad, utf8(JSON.stringify(msg)));
            assert.strictEqual(b64(ct), v.row.env.c, v.name);
            assert.strictEqual(b64(await edSign(s.sig_priv_pkcs8, cat(utf8(aad), ct))), v.row.env.sig, v.name);
            const out = await openRow(M.room, s.sid, s.ck0, 0, s.sig_pub, v.row, devs);
            assert.ok(out.verified && out.text === body, v.name);
        }
        const hundert = vec('raumschluessel').vectors.find(x => x.op === 'message_index');
        const o = await openRow(hundert.in.room, hundert.row.env.s, hundert.in.ck0, 0, hundert.in.sig_pub, hundert.row, devs);
        assert.strictEqual(o.text, 'TEST 99');
        const r = M.vectors.find(x => x.op === 'report');
        assert.strictEqual(await roomReport(M.room, r.in.mid, r.body.ts, r.body.text), r.steps.device_signature_payload);
        assert.ok(await edVerify(r.in.author_pub, utf8(r.steps.device_signature_payload), r.body.rsig));
    });
    await t('Raumnachricht: ungültige Fälle abgelehnt (bzw. „fehlt“ / „nicht bestätigt“)', async () => {
        const M = vec('raumnachricht'), sid = M.vectors[0].in.session.sid;
        const devs = Object.fromEntries(M.devices.map(d => [d.person, [{ device: d.device, ik_sig: d.pub }]]));
        for (const v of M.invalid) {
            const run = () => openRow(v.room, sid, v.ck0, v.idx0, v.sig_pub, v.row, v.devices || devs);
            if (v.expect === 'abgelehnt') await rejects(run, v.name);
            else if (v.expect === 'fehlt') assert.ok((await run()).pending, v.name);
            else assert.strictEqual((await run()).verified, false, v.name);
        }
    });
    await t('Albumschlüssel: kid-Bindung, akey/akreq, ungültige abgelehnt', async () => {
        const K = vec('albumschluessel');
        const okKey = async x => /^[0-9a-f]{16}$/.test(x.kid) && un64(x.k).length === 32 && await kidOf(x.k) === x.kid;
        for (const v of K.vectors) {
            if (v.key) assert.strictEqual(await kidOf(v.key), v.kid, v.name);
            if (v.op === 'akey') { assert.strictEqual(v.payload.keys[0].kid, v.kid); for (const x of v.payload.keys) assert.ok(await okKey(x), v.name); assert.strictEqual(await checkMembers(K.album, v.in.info, 0).then(() => true), true); }
        }
        for (const v of K.invalid) {
            const accepted = [];
            for (const x of v.payload.keys) if (v.members.includes(v.from) && await okKey(x)) accepted.push(x);
            assert.strictEqual(accepted.length, 0, v.name);
        }
    });
    await t('Albumbild: Schlüsselableitung, Metadaten und Bild bytegleich (bis 12 MB), öffnen', async () => {
        const P = vec('albumbild');
        const devs = Object.fromEntries(P.devices.map(d => [d.person, d]));
        for (const v of P.vectors.filter(x => x.op === 'photo')) {
            const i = v.in, st = v.steps, plain = plainOf(v), dev = devs[i.author];
            assert.deepStrictEqual([plain.length, await sha(plain)], [st.plain_length, st.plain_sha256], v.name);
            for (const part of ['photo', 'meta']) {
                const x = await albumKeys(i.key, i.album, i.pid, part);
                assert.deepStrictEqual([hex(x.key), hex(x.iv), albumAad(i.album, i.kid, i.pid, part)], [st[part].aes_key_hex, st[part].iv_hex, st[part].aad], v.name);
            }
            const payload = albumReport(i.album, i.pid, i.at, st.plain_sha256);
            assert.strictEqual(payload, st.device_signature_payload, v.name);
            const meta = { v: 2, mime: 'image/png', size: plain.length, at: i.at, cap: C.cut(i.caption, 500), sha: st.plain_sha256, dev: dev.device, rs: b64(await edSign(dev.priv_pkcs8, utf8(payload))) };
            assert.strictEqual(JSON.stringify(meta), st.meta_json, v.name);
            const mk = await albumKeys(i.key, i.album, i.pid, 'meta'), pk = await albumKeys(i.key, i.album, i.pid, 'photo');
            assert.strictEqual(b64(await seal(mk.key, mk.iv, st.meta.aad, utf8(st.meta_json))), v.row.meta, v.name);
            const ct = await seal(pk.key, pk.iv, st.photo.aad, plain);
            assert.deepStrictEqual([ct.length, await sha(ct)], [st.ct_length, st.ct_sha256], v.name);
            if (v.ct) assert.strictEqual(b64(ct), v.ct, v.name);
            const out = await albumPhoto(i.album, i.key, v.row, ct);
            assert.strictEqual(await sha(out.body), st.plain_sha256, v.name);
            assert.ok(await edVerify(dev.pub, utf8(payload), out.meta.rs), v.name);
        }
        const r = P.vectors.find(x => x.op === 'report');
        assert.strictEqual(albumReport(r.in.album, r.in.pid, r.body.ts, await sha(un64(r.body.plain))), r.steps.device_signature_payload);
        assert.ok(await edVerify(r.in.author_pub, utf8(r.steps.device_signature_payload), r.body.rsig));
    });
    await t('Albumbild: ungültige Fälle abgelehnt (bzw. „nicht bestätigt“)', async () => {
        for (const v of vec('albumbild').invalid) {
            const run = () => albumPhoto(v.album, v.key, v.row, un64(v.ct));
            if (v.expect === 'abgelehnt') await rejects(run, v.name);
            else { const o = await run(); assert.strictEqual(await edVerify(v.author_pub, utf8(albumReport(v.album, v.row.pid, o.meta.at, o.meta.sha)), o.meta.rs), false, v.name); }
        }
    });
    await t('Mitgliederlisten: Raum- und Album-Epochen, Listen-Prüfsumme, ungültige abgelehnt', async () => {
        const G = vec('mitglieder');
        for (const v of G.vectors) {
            if (v.op === 'room_epoch') { assert.strictEqual(await roomEpoch(v.in.room, v.in.members), v.epoch, v.name); continue; }
            const h = await checkMembers(v.in.album, { gen: v.in.gen, epoch: v.epoch, members: v.in.members.map(x => ({ vrc_id: x })) }, v.in.max_gen_known, v.in.mv === 2 ? UID_MV2 : UID);
            assert.strictEqual(h, v.list_hash, v.name);
        }
        for (const v of G.invalid) await rejects(() => checkMembers(v.album, v.info, v.max_gen_known), v.name);
    });
    await t('Signaturen: Ed25519 (PKCS8/roh) bytegleich, Gerätekennung, ungültige abgelehnt', async () => {
        const G = vec('signaturen');
        for (const v of G.vectors) {
            if (v.op === 'device_id') { assert.strictEqual((await sha(un64(v.in.pub))).slice(0, 16), v.device); continue; }
            assert.strictEqual(b64(await edSign(v.in.priv_pkcs8, utf8(v.in.payload))), v.signature, v.name);
            assert.ok(await edVerify(v.in.pub, utf8(v.in.payload), v.signature), v.name);
        }
        for (const v of G.invalid) assert.strictEqual(await edVerify(v.pub, utf8(v.payload), v.signature), false, v.name);
    });
    await t('Bildbereinigung: Vektoren unversehrt (Umsetzung folgt mit gc-imgstrip.js)', async () => {
        const B = vec('bildbereinigung');
        for (const v of B.vectors) { assert.strictEqual(await sha(un64(v.out)), v.out_sha256, v.name); assert.ok(!Buffer.from(v.out, 'base64').includes('GEHEIM'), v.name); }
        assert.ok(B.invalid.length >= 3);
    });
    console.log((n - fails) + '/' + n + ' Tests bestanden');
    process.exit(fails ? 1 : 0);
})();
