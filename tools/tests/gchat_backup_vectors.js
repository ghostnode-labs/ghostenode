// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B6 – erzeugt fixtures/chat-e2e/gcb1.json: eine zweite, unabhängige Umsetzung des Formats GCB1 mit node:crypto
// (scryptSync, hkdfSync, AES-256-GCM). NUR TESTDATEN mit festen, erkennbar erfundenen Schlüsseln. Aufruf: node tools/tests/gchat_backup_vectors.js
'use strict';
const nc = require('crypto');
const fs = require('fs');
const path = require('path');

const PKCS8 = { X25519: '302e020100300506032b656e04220420', Ed25519: '302e020100300506032b657004220420' };
const b64 = b => Buffer.from(b).toString('base64');
const fill = n => Buffer.alloc(32, n);
function pair(curve, n) {
    const der = Buffer.concat([Buffer.from(PKCS8[curve], 'hex'), fill(n)]);
    const pub = nc.createPublicKey(nc.createPrivateKey({ key: der, format: 'der', type: 'pkcs8' })).export({ format: 'der', type: 'spki' }).subarray(-32);
    return { der, pub };
}
function gcm(key, iv, aad, plain) {
    const c = nc.createCipheriv('aes-256-gcm', key, iv);
    c.setAAD(aad);
    return Buffer.concat([iv, c.update(plain), c.final(), c.getAuthTag()]);
}
/** → Block; secret = Passwort bzw. der Code ohne Trennstriche */
function build({ secret, art, salt, ivs, idDh, idSig, created, payload, logN = 17, p = 1 }) {
    const device = nc.createHash('sha256').update(idSig.pub).digest().subarray(0, 8);
    const head = Buffer.alloc(41);
    head.write('GCB1'); head.set([logN, 8, p, art, 0], 4); salt.copy(head, 9); device.copy(head, 25); head.writeBigUInt64BE(BigInt(created), 33);
    const kb = nc.scryptSync(Buffer.from(secret.normalize('NFKC'), 'utf8'), salt, 32, { N: 2 ** logN, r: 8, p, maxmem: 600 << 20 });
    const sub = info => Buffer.from(nc.hkdfSync('sha256', kb, head, Buffer.from(info), 32));
    const kw = sub('gcb1|wrap'), kd = sub('gcb1|data'), aad = what => Buffer.concat([head, Buffer.from(what)]);
    const json = Buffer.from(JSON.stringify(Object.assign({ v: 1, device: device.toString('hex') }, payload, { ik_dh: b64(idDh.pub), ik_sig: b64(idSig.pub) })), 'utf8');
    const plain = Buffer.alloc(Math.ceil(json.length / 4096) * 4096, 0x20);
    json.copy(plain);
    return { blob: Buffer.concat([head, gcm(kw, ivs[0], aad('dh'), idDh.der), gcm(kw, ivs[1], aad('sig'), idSig.der), gcm(kd, ivs[2], aad('data'), plain)]), head, kb, kw, kd, device: device.toString('hex') };
}
/** Gegenstück für die Tests: öffnet einen Block und gibt das JSON und die Rohschlüssel zurück */
function read(blob, secret) {
    const head = blob.subarray(0, 41), salt = head.subarray(9, 25);
    const kb = nc.scryptSync(Buffer.from(secret.normalize('NFKC'), 'utf8'), salt, 32, { N: 2 ** head[4], r: head[5], p: head[6], maxmem: 600 << 20 });
    const sub = info => Buffer.from(nc.hkdfSync('sha256', kb, head, Buffer.from(info), 32));
    const open = (key, from, len, what) => {
        const part = blob.subarray(from, from + len), d = nc.createDecipheriv('aes-256-gcm', key, part.subarray(0, 12));
        d.setAAD(Buffer.concat([head, Buffer.from(what)])); d.setAuthTag(part.subarray(-16));
        return Buffer.concat([d.update(part.subarray(12, -16)), d.final()]);
    };
    return {
        idDh: open(sub('gcb1|wrap'), 41, 76, 'dh'), idSig: open(sub('gcb1|wrap'), 117, 76, 'sig'),
        payload: JSON.parse(open(sub('gcb1|data'), 193, blob.length - 193, 'data').toString('utf8')),
    };
}

const UID = 'usr_00000000-test-0000-0000-000000000001';
const CASES = [
    { name: 'eigenes-passwort', art: 1, secret: 'äöü ✓'.normalize('NFC'), typed: ['äöü ✓'.normalize('NFC'), 'äöü ✓'.normalize('NFD')], n: 1 },
    { name: 'code', art: 2, secret: '0123456789ABCDEFGHJKMNPQ', typed: ['0123-4567-89AB-CDEF-GHJK-MNPQ', 'o123 4567 89ab cdef ghjk mnpq'], n: 2 },
];
function vectors() {
    return {
        _: 'NUR TESTDATEN – erzeugt von tools/tests/gchat_backup_vectors.js (node:crypto)',
        format: 'GCB1',
        cases: CASES.map(c => {
            const idDh = pair('X25519', 16 + c.n), idSig = pair('Ed25519', 32 + c.n);
            const payload = { uid: UID, name: 'Testbrowser ' + c.n, rev: 3, at: 1766400000000, pins: { usr_b: { v: 1, verified: false, dev: { '0011223344556677': { ik_sig: b64(fill(5)), ik_dh: b64(fill(6)), st: 'ok', how: 'tofu', at: 1766300000000 } } } }, kv: { 'rc_read:r1': { n: 1 }, al_a1: { g: 2 } }, prefs: {} };
            const r = build({ secret: c.secret, art: c.art, salt: Buffer.alloc(16, 40 + c.n), ivs: [1, 2, 3].map(i => Buffer.alloc(12, 10 * c.n + i)), idDh, idSig, created: 1766400000, payload });
            return { name: c.name, kind: c.art === 1 ? 'password' : 'code', typed: c.typed, uid: UID, device: r.device, kb: b64(r.kb), kw: b64(r.kw), kd: b64(r.kd), idDh_pub: b64(idDh.pub), idSig_pub: b64(idSig.pub), payload, blob: b64(r.blob) };
        }),
    };
}
module.exports = { build, read, pair, vectors };
if (require.main === module) {
    const file = path.join(__dirname, 'fixtures', 'chat-e2e', 'gcb1.json');
    fs.writeFileSync(file, JSON.stringify(vectors(), null, 1) + '\n');
    console.log(file);
}
