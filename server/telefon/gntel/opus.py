# SPDX-License-Identifier: AGPL-3.0-only
"""Opus über libopus (Systempaket libopus0, BSD-3-Clause) per ctypes – Kodierer und Dekodierer mit 8 kHz, mono (Telefon-Qualität).

Opus nimmt 8 kHz direkt an (Bandbreitenstufe „Schmalband“): kein eigenes Umrechnen nötig, und Mumble-Programme dekodieren das ohne Besonderheiten.
Eigene Anbindung nach der öffentlichen API-Beschreibung (opus-codec.org/docs/opus_api-1.3.1: opus_encoder_create, opus_encode, opus_decoder_create,
opus_decode, opus_*_ctl, Fehlercodes). Kein fremder Code.
"""
import array
import ctypes
import ctypes.util

RATE = 8000
FRAME = 160                 # 20 ms bei 8 kHz
APPLICATION_VOIP = 2048
OPUS_SET_BITRATE = 4002
MAX_PACKET = 400
MAX_DECODE = 960            # 120 ms bei 8 kHz


class OpusError(RuntimeError):
    pass


_lib = None


def lib():
    global _lib
    if _lib is None:
        name = ctypes.util.find_library('opus') or 'libopus.so.0'
        try:
            L = ctypes.CDLL(name)
        except OSError as e:
            raise OpusError('libopus fehlt (Paket libopus0): %s' % e)
        L.opus_encoder_create.restype = ctypes.c_void_p
        L.opus_encoder_create.argtypes = [ctypes.c_int32, ctypes.c_int, ctypes.c_int, ctypes.POINTER(ctypes.c_int)]
        L.opus_encoder_destroy.argtypes = [ctypes.c_void_p]
        L.opus_encoder_ctl.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_int32]
        L.opus_encode.restype = ctypes.c_int32
        L.opus_encode.argtypes = [ctypes.c_void_p, ctypes.POINTER(ctypes.c_int16), ctypes.c_int, ctypes.c_char_p, ctypes.c_int32]
        L.opus_decoder_create.restype = ctypes.c_void_p
        L.opus_decoder_create.argtypes = [ctypes.c_int32, ctypes.c_int, ctypes.POINTER(ctypes.c_int)]
        L.opus_decoder_destroy.argtypes = [ctypes.c_void_p]
        L.opus_decode.restype = ctypes.c_int
        L.opus_decode.argtypes = [ctypes.c_void_p, ctypes.c_char_p, ctypes.c_int32, ctypes.POINTER(ctypes.c_int16), ctypes.c_int, ctypes.c_int]
        _lib = L
    return _lib


class Encoder:
    def __init__(self, bitrate=16000):
        err = ctypes.c_int(0)
        self._L = lib()
        self._h = self._L.opus_encoder_create(RATE, 1, APPLICATION_VOIP, ctypes.byref(err))
        if not self._h or err.value != 0:
            raise OpusError('Opus-Kodierer: Fehler %d' % err.value)
        self._L.opus_encoder_ctl(self._h, OPUS_SET_BITRATE, bitrate)

    def encode(self, pcm):
        """pcm: array('h') oder bytes mit genau FRAME Samples (little-endian) -> Opus-Paket."""
        a = pcm if isinstance(pcm, array.array) else array.array('h', pcm)
        if len(a) != FRAME:
            raise OpusError('Rahmen muss %d Samples haben' % FRAME)
        buf = ctypes.create_string_buffer(MAX_PACKET)
        n = self._L.opus_encode(self._h, (ctypes.c_int16 * FRAME).from_buffer(a), FRAME, buf, MAX_PACKET)
        if n < 0:
            raise OpusError('Opus-Kodierung: Fehler %d' % n)
        return buf.raw[:n]

    def close(self):
        if self._h:
            self._L.opus_encoder_destroy(self._h)
            self._h = None


class Decoder:
    def __init__(self):
        err = ctypes.c_int(0)
        self._L = lib()
        self._h = self._L.opus_decoder_create(RATE, 1, ctypes.byref(err))
        if not self._h or err.value != 0:
            raise OpusError('Opus-Dekodierer: Fehler %d' % err.value)

    def decode(self, data):
        """Opus-Paket (oder b'' = Paketverlust) -> array('h') bei 8 kHz."""
        out = (ctypes.c_int16 * MAX_DECODE)()
        n = self._L.opus_decode(self._h, data if data else None, len(data), out, MAX_DECODE if data else FRAME, 0)
        if n < 0:
            raise OpusError('Opus-Dekodierung: Fehler %d' % n)
        return array.array('h', out[:n])

    def close(self):
        if self._h:
            self._L.opus_decoder_destroy(self._h)
            self._h = None
