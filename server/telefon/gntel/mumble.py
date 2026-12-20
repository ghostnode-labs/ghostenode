# SPDX-License-Identifier: AGPL-3.0-only
"""Minimaler Mumble-Client für die Telefon-Brücke (nur Text/Kanal/Sprache über den TCP-Tunnel, kein UDP, keine Plugins).

Eigene Umsetzung nach der öffentlichen Protokollbeschreibung (mumble-voip.github.io/mumble-docs, „Protocol“: Nachrichtenrahmen, Mumble.proto,
Audio-Paketformat „legacy“). Zur Orientierung gelesen, nichts übernommen: mumsi (Apache-2.0, github.com/slomkowski/mumsi, seit 2018 ohne Pflege) –
nur die Idee „SIP-Gespräch als Mumble-Benutzer in einem Kanal“. Die Brücke meldet sich als Version 1.4 an, damit der Server das einfache
Audio-Paketformat (ohne Protobuf-Audio ab 1.5) nutzt.
Rahmen: 2 Byte Typ + 4 Byte Länge (je Big-Endian) + Nutzdaten. Audio (Typ 1, UDPTunnel): Kopfbyte (Art << 5 | Ziel), Mumble-Varint-Zähler, Opus-Daten.
"""
import asyncio
import logging
import ssl
import struct
import time

from . import pb

log = logging.getLogger('gntel.mumble')

T_VERSION, T_UDPTUNNEL, T_AUTH, T_PING, T_REJECT, T_SERVERSYNC, T_CHANREMOVE, T_CHANSTATE, T_USERREMOVE, T_USERSTATE, T_TEXT = 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 11
AUDIO_OPUS = 4
MAX_FRAME = 8 * 1024 * 1024
LOOPBACK = ('127.0.0.1', '::1', 'localhost')


def mv_enc(n):
    """Mumble-Varint (nicht der Protobuf-Varint), nur nichtnegative Zahlen."""
    if n < 0:
        raise ValueError('negativ')
    if n < 0x80:
        return bytes([n])
    if n < 0x4000:
        return bytes([0x80 | (n >> 8), n & 0xFF])
    if n < 0x200000:
        return bytes([0xC0 | (n >> 16), (n >> 8) & 0xFF, n & 0xFF])
    if n < 0x10000000:
        return bytes([0xE0 | (n >> 24), (n >> 16) & 0xFF, (n >> 8) & 0xFF, n & 0xFF])
    if n < 0x100000000:
        return b'\xF0' + struct.pack('>I', n)
    return b'\xF4' + struct.pack('>Q', n)


def mv_dec(buf, pos):
    if pos >= len(buf):
        raise ValueError('Varint abgeschnitten')
    b = buf[pos]
    if b < 0x80:
        need, val = 1, b
    elif b & 0xC0 == 0x80:
        need, val = 2, ((b & 0x3F) << 8) | (buf[pos + 1] if pos + 1 < len(buf) else 0)
    elif b & 0xE0 == 0xC0:
        need = 3
        val = ((b & 0x1F) << 16) | int.from_bytes(buf[pos + 1:pos + 3], 'big') if pos + 3 <= len(buf) else 0
    elif b & 0xF0 == 0xE0:
        need = 4
        val = ((b & 0x0F) << 24) | int.from_bytes(buf[pos + 1:pos + 4], 'big') if pos + 4 <= len(buf) else 0
    elif b == 0xF0:
        need, val = 5, int.from_bytes(buf[pos + 1:pos + 5], 'big')
    elif b == 0xF4:
        need, val = 9, int.from_bytes(buf[pos + 1:pos + 9], 'big')
    else:
        raise ValueError('negative/unbekannte Zahl')
    if pos + need > len(buf):
        raise ValueError('Varint abgeschnitten')
    return val, pos + need


def voice_packet(opus, seq, last=False, target=0):
    """Sprache an den Server (Client -> Server)."""
    return bytes([(AUDIO_OPUS << 5) | (target & 0x1F)]) + mv_enc(seq) + mv_enc(len(opus) | (0x2000 if last else 0)) + opus


def parse_voice(data):
    """Server -> Client: (Sitzung, Zähler, Opus-Daten, Ende) oder None (kein Opus-Sprachpaket / ungültig)."""
    try:
        if not data or data[0] >> 5 != AUDIO_OPUS:
            return None
        session, pos = mv_dec(data, 1)
        seq, pos = mv_dec(data, pos)
        size, pos = mv_dec(data, pos)
        last = bool(size & 0x2000)
        size &= 0x1FFF
        if pos + size > len(data):
            return None
        return session, seq, bytes(data[pos:pos + size]), last
    except ValueError:
        return None


def frame(mtype, payload):
    return struct.pack('>HI', mtype, len(payload)) + payload


class MumbleClient:
    def __init__(self, host, port, username, password, channel, sni=None, verify=True, on_voice=None, clock=time.monotonic):
        self.host, self.port, self.username, self.password = host, port, username, password
        self.channel_name, self.sni, self.verify = channel, sni or host, verify
        if not verify and host not in LOOPBACK:
            raise ValueError('Ohne Zertifikatsprüfung nur für 127.0.0.1')
        self.on_voice = on_voice
        self.clock = clock
        self.session = None
        self.channels = {}          # Kanal-ID -> Name
        self.users = {}             # Sitzung -> (Name, Kanal-ID)
        self.target = None          # Kanal-ID des Telefon-Kanals
        self.joined = False         # ServerSync erhalten UND im Telefon-Kanal
        self.connected = False
        self._w = None
        self._stop = False
        self.rejected = ''

    # ---------------------------------------------------------------- Zustand
    def people_in_channel(self):
        """Personen (ohne Brücke) im Telefon-Kanal."""
        if self.target is None:
            return 0
        return sum(1 for s, (_, ch) in self.users.items() if ch == self.target and s != self.session)

    def ready(self):
        return bool(self.connected and self.joined and self._w is not None)

    # ---------------------------------------------------------------- Senden
    def _send(self, mtype, payload=b''):
        w = self._w
        if w is None or w.is_closing():
            raise ConnectionError('nicht verbunden')
        w.write(frame(mtype, payload))

    def send_voice(self, opus, seq, last=False):
        self._send(T_UDPTUNNEL, voice_packet(opus, seq, last))

    def send_text(self, text):
        if self.target is None or not self.ready():
            return
        self._send(T_TEXT, pb.encode([(3, self.target), (5, text[:500])]))

    def set_listening(self, on):
        """Im Leerlauf stumm + taub (spart Bandbreite), im Gespräch offen."""
        if self.session is None or not self.connected:
            return
        self._send(T_USERSTATE, pb.encode([(1, self.session), (9, not on), (10, not on)]))

    def close(self):
        self._stop = True
        if self._w is not None:
            try:
                self._w.close()
            except Exception:   # noqa: BLE001
                pass

    # ---------------------------------------------------------------- Empfangen
    def handle(self, mtype, payload):
        """Eine Nachricht des Servers verarbeiten (auch von den Tests direkt aufgerufen)."""
        if mtype == T_UDPTUNNEL:
            v = parse_voice(payload)
            if v and self.on_voice and v[0] != self.session:
                self.on_voice(*v)
        elif mtype == T_SERVERSYNC:
            self.session = pb.first(pb.decode(payload), 1)
            self.connected = True
            self._enter()
        elif mtype == T_CHANSTATE:
            d = pb.decode(payload)
            cid, name = pb.first(d, 1), pb.first(d, 3)
            if cid is not None and name is not None:
                self.channels[cid] = name.decode('utf-8', 'replace')
                if self.channels[cid] == self.channel_name:
                    self.target = cid
                    self._enter()
        elif mtype == T_CHANREMOVE:
            cid = pb.first(pb.decode(payload), 1)
            self.channels.pop(cid, None)
            if cid == self.target:
                self.target, self.joined = None, False
        elif mtype == T_USERSTATE:
            d = pb.decode(payload)
            s = pb.first(d, 1)
            if s is None:
                return
            old = self.users.get(s, ('', None))
            name = pb.first(d, 3)
            ch = pb.first(d, 5, old[1])
            self.users[s] = (name.decode('utf-8', 'replace') if name is not None else old[0], ch)
            if s == self.session:
                self.joined = self.target is not None and ch == self.target
        elif mtype == T_USERREMOVE:
            s = pb.first(pb.decode(payload), 1)
            self.users.pop(s, None)
            if s == self.session:
                self.connected = self.joined = False
        elif mtype == T_REJECT:
            self.rejected = (pb.first(pb.decode(payload), 2, b'') or b'').decode('utf-8', 'replace')[:200]
            log.warning('Server hat die Anmeldung abgelehnt: %s', self.rejected)
        # Ping, CryptSetup, CodecVersion, PermissionQuery, ServerConfig … brauchen wir nicht

    def _enter(self):
        """In den Telefon-Kanal wechseln, sobald Anmeldung UND Kanal bekannt sind."""
        if self.session is None or self.target is None or not self.connected:
            return
        cur = self.users.get(self.session, ('', None))[1]
        if cur != self.target:
            self._send(T_USERSTATE, pb.encode([(1, self.session), (5, self.target)]))

    # ---------------------------------------------------------------- Verbindung
    def _ssl(self):
        ctx = ssl.create_default_context()
        if not self.verify:
            ctx.check_hostname = False
            ctx.verify_mode = ssl.CERT_NONE
        return ctx

    async def _session(self):
        r, w = await asyncio.open_connection(self.host, self.port, ssl=self._ssl(), server_hostname=self.sni if self.verify else None)
        self._w = w
        self.session, self.target, self.joined, self.connected = None, None, False, False
        self.channels.clear()
        self.users.clear()
        self.rejected = ''
        version = (1 << 16) | (4 << 8) | 0   # 1.4.0 -> einfaches Audioformat
        self._send(T_VERSION, pb.encode([(1, version), (2, 'GhostNode Telefon-Bruecke'), (3, 'Linux')]))
        self._send(T_AUTH, pb.encode([(1, self.username), (2, self.password), (5, True)]))
        ping = asyncio.ensure_future(self._pinger())
        try:
            while not self._stop:
                head = await r.readexactly(6)
                mtype, n = struct.unpack('>HI', head)
                if n > MAX_FRAME:
                    raise ConnectionError('Nachricht zu groß')
                payload = await r.readexactly(n) if n else b''
                try:
                    self.handle(mtype, payload)
                except (pb.PbError, ValueError) as e:
                    log.warning('Nachricht %d ungültig (%s)', mtype, e)
        finally:
            ping.cancel()
            self.connected = self.joined = False
            try:
                w.close()
            except Exception:   # noqa: BLE001
                pass
            self._w = None

    async def _pinger(self):
        while True:
            await asyncio.sleep(15)
            try:
                self._send(T_PING, pb.encode([(1, int(time.time()))]))
            except ConnectionError:
                return

    async def run(self):
        """Verbinden, bei Abbruch mit wachsender Pause (2–30 s) neu. Geheimnisse werden nie protokolliert."""
        delay = 2
        while not self._stop:
            t0 = self.clock()
            try:
                await self._session()
            except asyncio.CancelledError:
                raise
            except Exception as e:   # noqa: BLE001 – Netz/TLS/Abbruch: nur den Typ nennen
                log.warning('Mumble getrennt (%s)%s', type(e).__name__, (' – ' + self.rejected) if self.rejected else '')
            if self._stop:
                return
            delay = 2 if self.clock() - t0 > 60 else min(30, delay * 2)
            await asyncio.sleep(delay)
