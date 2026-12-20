# SPDX-License-Identifier: AGPL-3.0-only
"""Tests der Telefon-Brücke – nur Attrappen (kein Mumble, kein Asterisk, keine echten Nummern). Aufruf: cd server/telefon && python3 -m unittest discover -s tests"""
import array
import asyncio
import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..'))

from gntel import audiosocket as asock, pb, opus  # noqa: E402
from gntel.bridge import Bridge, Mixer, FRAME_BYTES  # noqa: E402
from gntel.calllog import CallLog, mask_number  # noqa: E402
from gntel.main import ConfigError, load_config  # noqa: E402
from gntel import mumble as mb  # noqa: E402


def uuid_for(digits):
    return bytes.fromhex(('ca' + digits + 'f' * 32)[:32])


class FakeCodec:
    def encode(self, a):
        return b'E' + bytes(len(a) // 80)

    def decode(self, d):
        return array.array('h', [1000] * 160)

    def close(self):
        pass


class FakeMumble:
    def __init__(self, ready=True, people=1):
        self.on_voice = None
        self._ready, self.people = ready, people
        self.sent, self.texts, self.listen = [], [], []

    def ready(self):
        return self._ready

    def people_in_channel(self):
        return self.people

    def send_voice(self, d, seq, last=False):
        self.sent.append((d, seq, last))

    def send_text(self, t):
        self.texts.append(t)

    def set_listening(self, on):
        self.listen.append(on)


class FakeWriter:
    def __init__(self):
        self.data = bytearray()
        self.closed = False

    def write(self, d):
        self.data += d

    def close(self):
        self.closed = True

    def is_closing(self):
        return self.closed


def reader_with(*chunks, eof=True):
    r = asyncio.StreamReader()
    for c in chunks:
        r.feed_data(c)
    if eof:
        r.feed_eof()
    return r


class Basics(unittest.TestCase):
    def test_protobuf_roundtrip(self):
        d = pb.decode(pb.encode([(1, 300), (2, 'Grüße'), (5, True), (3, b'\x00\x01')]))
        self.assertEqual((d[1], d[2], d[5], d[3]), ([300], ['Grüße'.encode()], [1], [b'\x00\x01']))
        with self.assertRaises(pb.PbError):
            pb.decode(b'\x12\x09ab')

    def test_mumble_varint(self):
        for n in (0, 5, 127, 128, 16383, 16384, 2 ** 21 - 1, 2 ** 21, 2 ** 28, 2 ** 32, 2 ** 40):
            v, pos = mb.mv_dec(mb.mv_enc(n) + b'x', 0)
            self.assertEqual((v, pos), (n, len(mb.mv_enc(n))))

    def test_voice_packet(self):
        p = mb.voice_packet(b'abc', 6, True)
        self.assertEqual(p[0], 0x80)
        srv = bytes([0x80]) + mb.mv_enc(7) + p[1:]          # Server stellt die Sitzung voran
        self.assertEqual(mb.parse_voice(srv), (7, 6, b'abc', True))
        self.assertIsNone(mb.parse_voice(bytes([0x80, 1, 2, 9, 1])))   # Länge größer als Rest
        self.assertIsNone(mb.parse_voice(b''))

    def test_mask(self):
        self.assertEqual(mask_number('491701234567'), '+49 1xx…67')
        self.assertEqual(mask_number('01701234567'), '+49 1xx…67')
        self.assertEqual(mask_number('00491701234567'), '+49 1xx…67')
        self.assertEqual(mask_number(''), 'unbekannte Nummer')
        self.assertEqual(mask_number('123'), 'unbekannte Nummer')
        self.assertNotIn('234', mask_number('491701234567'))

    def test_uuid_number(self):
        self.assertEqual(asock.number_from_uuid(uuid_for('491701234567')), '491701234567')
        self.assertEqual(asock.number_from_uuid(uuid_for('')), '')
        self.assertIsNone(asock.number_from_uuid(bytes(16)))
        self.assertIsNone(asock.number_from_uuid(b'short'))

    def test_framereader(self):
        r = asock.FrameReader()
        raw = asock.frame(0x10, b'ab') + asock.frame(0x00)
        out = r.feed(raw[:4]) + r.feed(raw[4:])
        self.assertEqual(out, [(0x10, b'ab'), (0x00, b'')])
        with self.assertRaises(ValueError):
            asock.FrameReader().feed(bytes([0x10, 0xFF, 0xFF]))

    def test_config(self):
        with self.assertRaises(ConfigError):
            load_config({})
        c = load_config({'GN_TEL_BRIDGE_SECRET': 'x' * 40})
        self.assertEqual((c['host'], c['port'], c['days'], c['verify']), ('127.0.0.1', 64738, 30, True))
        with self.assertRaises(ConfigError):
            load_config({'GN_TEL_BRIDGE_SECRET': 'x' * 40, 'TEL_MUMBLE_HOST': 'voice.example.invalid', 'TEL_MUMBLE_VERIFY': '0'})
        with self.assertRaises(ValueError):
            mb.MumbleClient('voice.example.invalid', 1, 'a', 'b', 'c', verify=False)

    def test_calllog_retention(self):
        with tempfile.TemporaryDirectory() as d:
            now = [2_000_000_000]
            lg = CallLog(os.path.join(d, 'a.log'), 30, clock=lambda: now[0])
            lg.add('+49 1xx…67', 10, 'ok')
            now[0] += 31 * 86400
            lg.add('+49 1xx…99', 5, 'ok')
            self.assertEqual(lg.prune(), 1)
            lines = open(lg.path, encoding='utf-8').read().splitlines()
            self.assertEqual(len(lines), 1)
            e = json.loads(lines[0])
            self.assertEqual(set(e), {'t', 'nummer', 'dauer_s', 'ergebnis'})
            self.assertEqual(e['nummer'], '+49 1xx…99')
            self.assertEqual(oct(os.stat(lg.path).st_mode & 0o777), '0o640')

    @unittest.skipUnless(os.path.exists('/lib/x86_64-linux-gnu/libopus.so.0') or True, '')
    def test_opus_roundtrip(self):
        try:
            enc, dec = opus.Encoder(), opus.Decoder()
        except opus.OpusError:
            self.skipTest('libopus fehlt')
        import math
        pcm = array.array('h', [int(8000 * math.sin(i * 0.3)) for i in range(160)])
        for _ in range(3):
            data = enc.encode(pcm)
        out = dec.decode(data)
        self.assertEqual(len(out), 160)
        self.assertGreater(max(abs(x) for x in out), 500)


class MumbleHandling(unittest.TestCase):
    def test_join_channel_and_people(self):
        m = mb.MumbleClient('127.0.0.1', 64738, 'GhostTelefon', 'x' * 40, '📞 Telefon-Support', verify=False)
        sent = []
        m._send = lambda t, p=b'': sent.append((t, pb.decode(p)))
        m.handle(mb.T_CHANSTATE, pb.encode([(1, 4), (3, '📞 Telefon-Support')]))
        self.assertEqual(sent, [])                           # noch nicht angemeldet
        m.handle(mb.T_SERVERSYNC, pb.encode([(1, 9)]))
        self.assertEqual(sent[-1][0], mb.T_USERSTATE)
        self.assertEqual((sent[-1][1][1], sent[-1][1][5]), ([9], [4]))
        m.handle(mb.T_USERSTATE, pb.encode([(1, 9), (3, 'GhostTelefon'), (5, 4)]))
        m.handle(mb.T_USERSTATE, pb.encode([(1, 12), (3, 'Mod'), (5, 4)]))
        m.handle(mb.T_USERSTATE, pb.encode([(1, 13), (3, 'Anderer'), (5, 0)]))
        m._w = FakeWriter()
        self.assertTrue(m.ready())
        self.assertEqual(m.people_in_channel(), 1)
        got = []
        m.on_voice = lambda *a: got.append(a)
        m.handle(mb.T_UDPTUNNEL, bytes([0x80]) + mb.mv_enc(12) + mb.mv_enc(0) + mb.mv_enc(2) + b'zz')
        m.handle(mb.T_UDPTUNNEL, bytes([0x80]) + mb.mv_enc(9) + mb.mv_enc(0) + mb.mv_enc(2) + b'zz')   # eigene Stimme ignorieren
        self.assertEqual(got, [(12, 0, b'zz', False)])
        m.handle(mb.T_USERREMOVE, pb.encode([(1, 12)]))
        self.assertEqual(m.people_in_channel(), 0)
        m.handle(mb.T_REJECT, pb.encode([(1, 3), (2, 'WrongPW')]))
        self.assertEqual(m.rejected, 'WrongPW')
        m.handle(mb.T_USERSTATE, pb.encode([(1, 9), (5, 0)]))   # aus dem Kanal geschoben
        self.assertFalse(m.ready())


class Calls(unittest.IsolatedAsyncioTestCase):
    def mk(self, d, **kw):
        m = FakeMumble(**kw)
        clock = [1000.0]
        b = Bridge(m, CallLog(os.path.join(d, 'a.log'), 30, clock=lambda: clock[0]), FakeCodec, FakeCodec, clock=lambda: clock[0], status_path=os.path.join(d, 's.json'))
        return m, b, clock

    def loud(self):
        return array.array('h', [5000] * 160).tobytes()

    async def test_call_flow(self):
        with tempfile.TemporaryDirectory() as d:
            m, b, clock = self.mk(d)
            w = FakeWriter()
            quiet = bytes(FRAME_BYTES)
            r = reader_with(asock.frame(1, uuid_for('491701234567')), asock.frame(0x10, self.loud()), asock.frame(0x10, quiet), asock.frame(0x00))
            await b.handle(r, w)
            self.assertEqual(m.texts[0], '📞 Anruf von +49 1xx…67')
            self.assertTrue(m.texts[-1].startswith('📞 Anruf beendet'))
            self.assertEqual(m.listen, [True, False])
            self.assertEqual([s[1] for s in m.sent][:2], [0, 2])           # Zähler in 10-ms-Einheiten
            self.assertTrue(m.sent[-1][2])                                   # Ende der Rede
            self.assertIsNone(b.call)
            log = open(os.path.join(d, 'a.log'), encoding='utf-8').read()
            self.assertIn('+49 1xx…67', log)
            self.assertNotIn('491701234567', log)
            self.assertNotIn('1701234567', json.dumps(b.status()))

    async def test_only_one_call(self):
        with tempfile.TemporaryDirectory() as d:
            m, b, _ = self.mk(d)
            b.call = object()                                               # läuft schon ein Anruf
            w = FakeWriter()
            await b.handle(reader_with(asock.frame(1, uuid_for('491701234567'))), w)
            self.assertTrue(w.closed)
            self.assertEqual(m.texts, [])
            self.assertIn('besetzt', open(os.path.join(d, 'a.log'), encoding='utf-8').read())

    async def test_rejects_without_mumble_or_wrong_uuid(self):
        with tempfile.TemporaryDirectory() as d:
            m, b, _ = self.mk(d, ready=False)
            w = FakeWriter()
            await b.handle(reader_with(asock.frame(1, uuid_for('491701234567'))), w)
            self.assertIn('nicht erreichbar', open(os.path.join(d, 'a.log'), encoding='utf-8').read())
            m2, b2, _ = self.mk(d)
            w2 = FakeWriter()
            await b2.handle(reader_with(asock.frame(1, bytes(16))), w2)
            self.assertTrue(w2.closed)
            self.assertIsNone(b2.call)
            self.assertEqual(m2.texts, [])

    async def test_mixer_and_return_audio(self):
        mx = Mixer(FakeCodec)
        self.assertEqual(mx.mix(), bytes(FRAME_BYTES))
        mx.push(1, b'a', False)
        self.assertEqual(mx.mix(), bytes(FRAME_BYTES))                       # Vorpuffer
        mx.push(1, b'a', False)
        mx.push(2, b'a', True)
        out = array.array('h', mx.mix())
        self.assertEqual(out[0], 2000)                                        # zwei Sprecher gemischt
        mx.push(3, b'a', True)
        big = Mixer(lambda: type('C', (FakeCodec,), {'decode': lambda s, d: array.array('h', [30000] * 160)})())
        for s in (1, 2):
            big.push(s, b'a', True)
        self.assertEqual(array.array('h', big.mix())[0], 32767)               # begrenzt

    async def test_time_limit_hangs_up(self):
        with tempfile.TemporaryDirectory() as d:
            m, b, clock = self.mk(d)
            b.max_s = 1
            w = FakeWriter()
            r = asyncio.StreamReader()
            r.feed_data(asock.frame(1, uuid_for('491701234567')))
            task = asyncio.ensure_future(b.handle(r, w))
            await asyncio.sleep(0.05)
            clock[0] += 5
            await asyncio.wait_for(task, 2)
            self.assertIn(asock.frame(asock.KIND_HANGUP), bytes(w.data))
            self.assertIsNone(b.call)


if __name__ == '__main__':
    unittest.main()
