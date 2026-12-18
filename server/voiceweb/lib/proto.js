// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web (ghostvoice-bridge) – Mumble-Protokoll, nur der Teil, den die Brücke braucht.
 *
 * Grundlage: die offizielle Protokoll-Beschreibung „Mumble Protocol“ (https://mumble-protocol.readthedocs.io/en/latest/,
 * Abschnitte „Establishing a connection“, „Protocol stack (TCP)“, „Voice data“) und die Nachrichten-Definitionen in
 * mumble-voip/mumble src/Mumble.proto (BSD-3-Clause, nur als Spezifikation gelesen – keine Zeile übernommen).
 * Der kleine Protobuf-Kodierer und die Mumble-Varints sind eine gekürzte Fassung der eigenen GhostNode-Umsetzung aus
 * ghostnode-labs/vrc_nexus apps/vrc-nexus/backend/mumble.js (eigener Code, AGPL-3.0-only, Stand Dezember 2026).
 *
 *  • TCP-Rahmen: u16 Typ · u32 Länge (Big Endian) · Inhalt (Protobuf; bei UDPTunnel das rohe Sprachpaket)
 *  • Sprachpakete im Altformat (Mumble ≤ 1.4, das ein 1.5-Server für Clients mit Version < 1.5 weiter spricht):
 *    Kopf-Byte (Typ << 5 | Ziel) · [Server→Client: Sitzung als Mumble-Varint] · Folgenummer · Opus-Kopf (Länge | 0x2000 = Ende) · Opus
 */

const MAX_FRAME = 1024 * 1024;   // größere Rahmen → Verbindung trennen
const MAX_OPUS = 0x1fff;          // 13 Bit Länge im Opus-Kopf
const OPUS_END = 0x2000;          // Endmarke (letztes Paket einer Sprech-Phase)
const T_OPUS = 4;                 // Pakettyp Opus im Altformat
const T_PING = 1;

class ProtoError extends Error {}

// ---------------------------------------------------------------- Protobuf (Teilmenge)
const F = (key, type, rep = false) => ({ key, type, rep });
const SCHEMA = {
    Version: { 1: F('version_v1', 'u32'), 2: F('release', 'str'), 3: F('os', 'str'), 4: F('os_version', 'str') },
    Authenticate: { 1: F('username', 'str'), 2: F('password', 'str'), 3: F('tokens', 'str', true), 5: F('opus', 'bool') },
    Ping: { 1: F('timestamp', 'u64') },
    Reject: { 1: F('type', 'i32'), 2: F('reason', 'str') },
    ServerSync: { 1: F('session', 'u32'), 2: F('max_bandwidth', 'u32'), 3: F('welcome_text', 'str') },
    ChannelRemove: { 1: F('channel_id', 'u32') },
    ChannelState: { 1: F('channel_id', 'u32'), 2: F('parent', 'u32'), 3: F('name', 'str') },
    UserRemove: { 1: F('session', 'u32'), 2: F('actor', 'u32'), 3: F('reason', 'str'), 4: F('ban', 'bool') },
    UserState: { 1: F('session', 'u32'), 2: F('actor', 'u32'), 3: F('name', 'str'), 4: F('user_id', 'u32'), 5: F('channel_id', 'u32'), 6: F('mute', 'bool'),
        7: F('deaf', 'bool'), 8: F('suppress', 'bool'), 9: F('self_mute', 'bool'), 10: F('self_deaf', 'bool'), 19: F('recording', 'bool') },
    PermissionDenied: { 1: F('permission', 'u32'), 2: F('channel_id', 'u32'), 3: F('session', 'u32'), 4: F('reason', 'str'), 5: F('type', 'i32') },
    CodecVersion: { 4: F('opus', 'bool') },
};
const TYPES = { 0: 'Version', 1: 'UDPTunnel', 2: 'Authenticate', 3: 'Ping', 4: 'Reject', 5: 'ServerSync', 6: 'ChannelRemove', 7: 'ChannelState',
    8: 'UserRemove', 9: 'UserState', 12: 'PermissionDenied', 15: 'CryptSetup', 21: 'CodecVersion' };
const TYPE_ID = Object.fromEntries(Object.entries(TYPES).map(([k, v]) => [v, Number(k)]));
const REJECT_DE = { 1: 'Die Server-Version passt nicht.', 2: 'Ungültiger Benutzername.', 3: 'Anmeldung abgelehnt (Zugang ungültig oder abgelaufen).',
    4: 'Anmeldung abgelehnt.', 5: 'Der Name ist auf dem Server schon angemeldet.', 6: 'Der Sprachserver ist voll.', 7: 'Der Server verlangt ein Zertifikat.',
    8: 'Die Anmeldung am Sprachserver ist gerade gestört.', 9: 'Der Sprachserver nimmt gerade keine neuen Verbindungen an.' };

const wireOf = t => (t === 'str' || t === 'bytes' ? 2 : 0);
function pushVarint(out, v) {
    if (typeof v === 'bigint') { v = BigInt.asUintN(64, v); while (v > 0x7fn) { out.push(Number(v & 0x7fn) | 0x80); v >>= 7n; } out.push(Number(v)); return; }
    if (!Number.isSafeInteger(v) || v < 0) throw new ProtoError('Ungültige Zahl für Varint.');
    while (v > 0x7f) { out.push((v % 128) | 0x80); v = Math.floor(v / 128); }
    out.push(v);
}
const varintBytes = v => { const a = []; pushVarint(a, v); return Buffer.from(a); };
function encodeScalar(type, v) {
    switch (type) {
        case 'u32': return varintBytes(Number(v) >>> 0);
        case 'u64': return varintBytes(Math.max(0, Math.floor(Number(v) || 0)));
        case 'i32': { const n = Number(v) | 0; return varintBytes(n < 0 ? BigInt.asUintN(64, BigInt(n)) : n); }
        case 'bool': return Buffer.from([v ? 1 : 0]);
        case 'str': { const b = Buffer.from(String(v), 'utf8'); return Buffer.concat([varintBytes(b.length), b]); }
        default: throw new ProtoError('Unbekannter Feldtyp.');
    }
}
function encode(name, obj) {
    const sch = SCHEMA[name];
    if (!sch) throw new ProtoError('Unbekannte Nachricht: ' + name);
    const parts = [];
    for (const [num, f] of Object.entries(sch)) {
        const v = obj ? obj[f.key] : undefined;
        if (v === undefined || v === null) continue;
        for (const x of (f.rep ? (Array.isArray(v) ? v : [v]) : [v])) { parts.push(varintBytes(Number(num) * 8 + wireOf(f.type)), encodeScalar(f.type, x)); }
    }
    return Buffer.concat(parts);
}
function readVarint(b, st) {
    let v = 0n, shift = 0n;
    for (let n = 0; n < 10; n++) {
        if (st.i >= b.length) throw new ProtoError('Varint abgeschnitten.');
        const c = b[st.i++];
        v |= BigInt(c & 0x7f) << shift;
        if (!(c & 0x80)) return BigInt.asUintN(64, v);
        shift += 7n;
    }
    throw new ProtoError('Varint zu lang.');
}
function scalar(type, v) {
    if (type === 'u32') return Number(BigInt.asUintN(32, v));
    if (type === 'u64') return v <= BigInt(Number.MAX_SAFE_INTEGER) ? Number(v) : Number.MAX_SAFE_INTEGER;
    if (type === 'i32') return Number(BigInt.asIntN(32, v));
    if (type === 'bool') return v !== 0n;
    throw new ProtoError('Falscher Wire-Typ.');
}
/** Nachricht lesen; unbekannte Felder werden übersprungen */
function decode(name, buf) {
    const sch = SCHEMA[name];
    if (!sch) throw new ProtoError('Unbekannte Nachricht: ' + name);
    const st = { i: 0 }, out = {};
    const put = (f, v) => { if (f.rep) (out[f.key] = out[f.key] || []).push(v); else out[f.key] = v; };
    while (st.i < buf.length) {
        const tag = readVarint(buf, st), num = Number(tag >> 3n), wt = Number(tag & 7n);
        if (num === 0) throw new ProtoError('Ungültiges Feld 0.');
        const f = sch[num];
        if (wt === 0) { const v = readVarint(buf, st); if (f && wireOf(f.type) === 0) put(f, scalar(f.type, v)); }
        else if (wt === 1) { st.i += 8; if (st.i > buf.length) throw new ProtoError('Feld abgeschnitten.'); }
        else if (wt === 5) { st.i += 4; if (st.i > buf.length) throw new ProtoError('Feld abgeschnitten.'); }
        else if (wt === 2) {
            const n = readVarint(buf, st);
            if (n > BigInt(buf.length - st.i)) throw new ProtoError('Feld abgeschnitten.');
            const b = buf.subarray(st.i, st.i + Number(n)); st.i += Number(n);
            if (!f) continue;
            if (f.type === 'str') put(f, b.toString('utf8'));
            else if (f.rep && wireOf(f.type) === 0) { const p = { i: 0 }; while (p.i < b.length) put(f, scalar(f.type, readVarint(b, p))); }
        } else throw new ProtoError('Unbekannter Wire-Typ ' + wt + '.');
    }
    return out;
}

// ---------------------------------------------------------------- TCP-Rahmen
function frame(type, payload) {
    const id = typeof type === 'number' ? type : TYPE_ID[type];
    if (id === undefined) throw new ProtoError('Unbekannter Nachrichtentyp.');
    const body = Buffer.isBuffer(payload) ? payload : encode(TYPES[id], payload || {});
    const h = Buffer.alloc(6); h.writeUInt16BE(id, 0); h.writeUInt32BE(body.length, 2);
    return Buffer.concat([h, body]);
}
class FrameReader {
    constructor(max = MAX_FRAME) { this.max = max; this.buf = Buffer.alloc(0); }
    push(chunk) {
        this.buf = this.buf.length ? Buffer.concat([this.buf, chunk]) : chunk;
        const out = [];
        while (this.buf.length >= 6) {
            const type = this.buf.readUInt16BE(0), len = this.buf.readUInt32BE(2);
            if (len > this.max) throw new ProtoError('Rahmen zu groß (' + len + ' Byte).');
            if (this.buf.length < 6 + len) break;
            out.push({ type, name: TYPES[type] || '', body: this.buf.subarray(6, 6 + len) });
            this.buf = this.buf.subarray(6 + len);
        }
        return out;
    }
}

// ---------------------------------------------------------------- Mumble-Varint (Sprachpakete)
function mvarintEncode(v) {
    if (!Number.isSafeInteger(v) || v < 0) throw new ProtoError('Ungültige Zahl.');
    if (v < 0x80) return Buffer.from([v]);
    if (v < 0x4000) return Buffer.from([0x80 | (v >> 8), v & 0xff]);
    if (v < 0x200000) return Buffer.from([0xc0 | (v >> 16), (v >> 8) & 0xff, v & 0xff]);
    if (v < 0x10000000) return Buffer.from([0xe0 | (v >>> 24), (v >>> 16) & 0xff, (v >>> 8) & 0xff, v & 0xff]);
    if (v <= 0xffffffff) { const b = Buffer.alloc(5); b[0] = 0xf0; b.writeUInt32BE(v, 1); return b; }
    const b = Buffer.alloc(9); b[0] = 0xf4; b.writeBigUInt64BE(BigInt(v), 1); return b;
}
/** → { value, size }; negative Werte (0xf8/0xfc) braucht die Brücke nicht → Fehler */
function mvarintDecode(buf, off = 0) {
    const need = n => { if (off + n > buf.length) throw new ProtoError('Varint abgeschnitten.'); };
    need(1);
    const c = buf[off];
    if (c < 0x80) return { value: c, size: 1 };
    if (c < 0xc0) { need(2); return { value: ((c & 0x3f) << 8) | buf[off + 1], size: 2 }; }
    if (c < 0xe0) { need(3); return { value: ((c & 0x1f) << 16) | (buf[off + 1] << 8) | buf[off + 2], size: 3 }; }
    if (c < 0xf0) { need(4); return { value: (((c & 0x0f) << 24) | (buf[off + 1] << 16) | (buf[off + 2] << 8) | buf[off + 3]) >>> 0, size: 4 }; }
    const k = c & 0xfc;
    if (k === 0xf0) { need(5); return { value: buf.readUInt32BE(off + 1), size: 5 }; }
    if (k === 0xf4) { need(9); const v = buf.readBigUInt64BE(off + 1); if (v > BigInt(Number.MAX_SAFE_INTEGER)) throw new ProtoError('Zahl zu groß.'); return { value: Number(v), size: 9 }; }
    throw new ProtoError('Negativer Varint im Sprachpaket.');
}

// ---------------------------------------------------------------- Sprachpakete (Altformat)
/** Client → Server: ein Opus-Paket, Ziel 0 (normal sprechen), ohne Positionsdaten */
function voiceOut(seq, opus, end) {
    if (!Buffer.isBuffer(opus) || opus.length > MAX_OPUS) throw new ProtoError('Opus-Paket zu groß.');
    return Buffer.concat([Buffer.from([(T_OPUS << 5) | 0]), mvarintEncode(seq), mvarintEncode(opus.length | (end ? OPUS_END : 0)), opus]);
}
/** Server → Client: → { session, seq, opus, end, target } oder null (anderer Codec, Ping) */
function voiceIn(pkt) {
    if (!Buffer.isBuffer(pkt) || pkt.length < 1) throw new ProtoError('Leeres Sprachpaket.');
    const type = pkt[0] >> 5, target = pkt[0] & 0x1f;
    if (type !== T_OPUS) return null;   // CELT/Speex/Ping: nicht unterstützt bzw. nicht nötig
    let off = 1;
    const s = mvarintDecode(pkt, off); off += s.size;
    const q = mvarintDecode(pkt, off); off += q.size;
    const h = mvarintDecode(pkt, off); off += h.size;
    const len = h.value & MAX_OPUS;
    if (off + len > pkt.length) throw new ProtoError('Opus-Daten abgeschnitten.');
    return { session: s.value, seq: q.value, end: !!(h.value & OPUS_END), target, opus: pkt.subarray(off, off + len) };
}

module.exports = { SCHEMA, TYPES, TYPE_ID, REJECT_DE, MAX_OPUS, OPUS_END, T_OPUS, T_PING, ProtoError, encode, decode, frame, FrameReader, mvarintEncode, mvarintDecode, voiceOut, voiceIn };
