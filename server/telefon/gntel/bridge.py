# SPDX-License-Identifier: AGPL-3.0-only
"""Brücke: ein Telefonanruf (Asterisk/AudioSocket) <-> der Kanal „📞 Telefon-Support“ in GhostVoice (Mumble).

Regeln (v1): genau EIN Anruf gleichzeitig (jeder weitere wird sofort abgewiesen, das Wählprogramm spielt „besetzt“), keine ausgehenden Anrufe,
Anzeige „📞 Anruf von +49 1xx…34“ nur mit gekürzter Nummer, Protokoll nur Zeit/gekürzte Nummer/Dauer (30 Tage), kein Ton wird gespeichert.
Stimme: Telefon (8 kHz, 20-ms-Rahmen) -> Opus -> Mumble nur bei Sprache (einfache Pegel-Erkennung mit Nachlauf); Mumble -> Mischung aller Sprecher im
Kanal -> Telefon, alle 20 ms ein Rahmen (bei Stille ein Stille-Rahmen, damit die Telefonseite ihren Takt behält).
"""
import array
import asyncio
import json
import logging
import os
import time

from . import audiosocket as asock
from . import opus
from .calllog import mask_number

log = logging.getLogger('gntel.bridge')
FRAME_S = 0.02
FRAME_BYTES = opus.FRAME * 2
SPEECH_RMS = 350        # darunter gilt der Rahmen als Stille (von 32768)
HANGOVER = 12           # Rahmen (240 ms) Nachlauf nach Sprache
QUEUE_MAX = 25          # höchstens 500 ms Rückstand je Sprecher
PREBUFFER = 2           # erst ab 2 Rahmen abspielen
IDLE_NOTE = 'im Kanal ist gerade niemand'


def rms(a):
    if not len(a):
        return 0
    return (sum(s * s for s in a) / len(a)) ** 0.5


class Mixer:
    """Je Sprecher eine Warteschlange dekodierter 20-ms-Rahmen; mix() mischt einen Rahmen (Summe, begrenzt)."""

    def __init__(self, decoder_factory):
        self.factory = decoder_factory
        self.dec, self.q, self.play = {}, {}, {}

    def push(self, session, opus_data, last):
        d = self.dec.get(session)
        if d is None:
            if len(self.dec) >= 8:
                return
            d = self.dec[session] = self.factory()
            self.q[session] = array.array('h')
        if opus_data:
            try:
                pcm = d.decode(opus_data)
            except Exception as e:   # noqa: BLE001 – kaputtes Paket überspringen
                log.debug('Opus-Paket verworfen (%s)', type(e).__name__)
                return
            self.q[session].extend(pcm)
            over = len(self.q[session]) - QUEUE_MAX * opus.FRAME
            if over > 0:
                del self.q[session][:over]
        if last:
            self.play[session] = True

    def mix(self):
        out = [0] * opus.FRAME
        got = False
        for s, q in list(self.q.items()):
            if not self.play.get(s) and len(q) >= PREBUFFER * opus.FRAME:
                self.play[s] = True
            if not self.play.get(s):
                continue
            if not len(q):
                self.play[s] = False
                continue
            chunk = q[:opus.FRAME]
            del q[:opus.FRAME]
            for i, v in enumerate(chunk):
                out[i] += v
            got = True
        if not got:
            return bytes(FRAME_BYTES)
        return array.array('h', [max(-32768, min(32767, v)) for v in out]).tobytes()

    def close(self):
        for d in self.dec.values():
            try:
                d.close()
            except Exception:   # noqa: BLE001
                pass
        self.dec.clear()
        self.q.clear()
        self.play.clear()


class Call:
    def __init__(self, writer, masked, now):
        self.writer, self.masked, self.start = writer, masked, now
        self.enc = None
        self.pcm = bytearray()
        self.seq = 0
        self.talking = False
        self.quiet = 0
        self.mixer = None
        self.ended = False


class Bridge:
    def __init__(self, mumble, calllog, encoder_factory=opus.Encoder, decoder_factory=opus.Decoder, clock=time.time, max_minutes=60, status_path=None):
        self.mumble, self.log = mumble, calllog
        self.enc_f, self.dec_f, self.clock = encoder_factory, decoder_factory, clock
        self.max_s = max(1, int(max_minutes)) * 60
        self.status_path = status_path
        self.call = None
        mumble.on_voice = self.on_voice

    def on_voice(self, session, seq, opus_data, last):
        c = self.call
        if c is not None and c.mixer is not None:
            c.mixer.push(session, opus_data, last)

    def feed_phone(self, c, data):
        """PCM vom Telefon in 20-ms-Rahmen zerlegen, kodieren, nur bei Sprache senden."""
        c.pcm += data
        while len(c.pcm) >= FRAME_BYTES:
            a = array.array('h', bytes(c.pcm[:FRAME_BYTES]))
            del c.pcm[:FRAME_BYTES]
            loud = rms(a) >= SPEECH_RMS
            if loud:
                c.quiet = 0
            elif c.talking:
                c.quiet += 1
            if loud or (c.talking and c.quiet <= HANGOVER):
                self._send_opus(c, c.enc.encode(a), False)
                c.talking = True
            elif c.talking:
                self._send_opus(c, b'', True)
                c.talking = False

    def _send_opus(self, c, data, last):
        try:
            self.mumble.send_voice(data, c.seq, last)
            c.seq += 2                              # Mumble zählt in 10-ms-Einheiten
        except ConnectionError:
            pass

    async def handle(self, reader, writer):
        """Eine AudioSocket-Verbindung von Asterisk."""
        fr = asock.FrameReader()
        c = None
        try:
            number = None
            pending = []                                # Rahmen, die schon hinter der Kennung ankamen
            while number is None:
                data = await asyncio.wait_for(reader.read(512), 5)
                if not data:
                    return
                for kind, payload in fr.feed(data):
                    if number is not None:
                        pending.append((kind, payload))
                    elif kind == asock.KIND_UUID:
                        number = asock.number_from_uuid(payload)
                        if number is None:
                            log.warning('Verbindung ohne gültige Kennung abgewiesen')
                            return
            masked = mask_number(number)
            now = self.clock()
            if self.call is not None:
                self.log.add(masked, 0, 'besetzt')
                log.info('Anruf abgewiesen (besetzt)')
                return
            if not self.mumble.ready():
                self.log.add(masked, 0, 'nicht erreichbar')
                log.info('Anruf abgewiesen (Mumble nicht bereit)')
                return
            c = Call(writer, masked, now)
            c.enc = self.enc_f()
            c.mixer = Mixer(self.dec_f)
            self.call = c
            try:
                self.mumble.set_listening(True)
                self.mumble.send_text(('📞 Anruf von %s' % masked) + ('' if self.mumble.people_in_channel() else ' – ' + IDLE_NOTE))
            except ConnectionError:
                pass
            log.info('Anruf begonnen')
            self.write_status()
            tick = asyncio.ensure_future(self._tick(c))
            try:
                frames = pending
                while not c.ended:
                    for kind, payload in frames:
                        if kind == asock.KIND_AUDIO:
                            self.feed_phone(c, payload)
                        elif kind in (asock.KIND_HANGUP, asock.KIND_ERROR):
                            c.ended = True
                    if c.ended:
                        break
                    try:
                        data = await asyncio.wait_for(reader.read(2048), 1)   # alle 1 s nachsehen, ob die Tick-Aufgabe beendet hat
                    except asyncio.TimeoutError:
                        frames = []
                        continue
                    if not data:
                        break
                    frames = fr.feed(data)
            finally:
                c.ended = True
                tick.cancel()
        except (asyncio.TimeoutError, ValueError, ConnectionError, asyncio.IncompleteReadError):
            pass
        finally:
            if c is not None:
                self._finish(c, 'ok')
            try:
                writer.close()
            except Exception:   # noqa: BLE001
                pass

    def _finish(self, c, result):
        if self.call is not c:
            return
        self.call = None
        secs = max(0, int(self.clock() - c.start))
        if c.talking:
            self._send_opus(c, b'', True)
        self.log.add(c.masked, secs, result)
        try:
            self.mumble.send_text('📞 Anruf beendet (%d:%02d)' % (secs // 60, secs % 60))
            self.mumble.set_listening(False)
        except ConnectionError:
            pass
        for o in (c.enc, c.mixer):
            try:
                o.close()
            except Exception:   # noqa: BLE001
                pass
        log.info('Anruf beendet (%d s)', secs)
        self.write_status()

    async def _tick(self, c):
        """Alle 20 ms ein Rahmen zum Telefon; Zeitgrenze und Mumble-Ausfall beenden den Anruf."""
        nxt = time.monotonic()
        while not c.ended:
            nxt += FRAME_S
            await asyncio.sleep(max(0, nxt - time.monotonic()))
            if self.clock() - c.start > self.max_s or not self.mumble.ready():
                log.info('Anruf wird beendet (%s)', 'Zeitgrenze' if self.mumble.ready() else 'Mumble getrennt')
                try:
                    c.writer.write(asock.frame(asock.KIND_HANGUP))
                    c.writer.close()
                except Exception:   # noqa: BLE001
                    pass
                c.ended = True
                return
            try:
                c.writer.write(asock.frame(asock.KIND_AUDIO, c.mixer.mix()))
            except Exception:   # noqa: BLE001
                c.ended = True
                return

    def status(self):
        return {'v': 1, 'zeit': int(self.clock()), 'mumble': bool(self.mumble.ready()), 'anruf': self.call is not None,
                'im_kanal': self.mumble.people_in_channel(), 'anrufe_24h': self.log.last_24h()}

    def write_status(self):
        if not self.status_path:
            return
        tmp = self.status_path + '.tmp'
        try:
            with os.fdopen(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o640), 'w', encoding='utf-8') as f:
                json.dump(self.status(), f)
            os.replace(tmp, self.status_path)
        except OSError:
            pass
