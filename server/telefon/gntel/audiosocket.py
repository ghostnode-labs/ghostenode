# SPDX-License-Identifier: AGPL-3.0-only
"""AudioSocket-Protokoll von Asterisk (app_audiosocket): Rahmen = Art (1 Byte) + Länge (2 Byte, Big-Endian) + Nutzdaten.

Eigene Umsetzung nach der öffentlichen Beschreibung (docs.asterisk.org „AudioSocket“, Projekt-Wiki „AudioSocket Protocol“): 0x01 = Kennung (16 Byte, kommt zuerst),
0x03 = Tastenton (DTMF), 0x10 = Audio (signed linear 16 Bit, 8 kHz, mono, little-endian), 0x00 = Auflegen, 0x20 = Fehler. Kein fremder Code.

Die Kennung ist ein Träger für die Anrufernummer: das Wählprogramm (server/module/76-telefon.sh) baut daraus „ca“ + Ziffern der Nummer + „f“ als Auffüller
(32 Hexzeichen), damit die Brücke die Nummer ohne weitere Schnittstelle bekommt (kein AMI/ARI nötig, kein System()-Aufruf im Wählprogramm).
"""
KIND_HANGUP, KIND_UUID, KIND_DTMF, KIND_AUDIO, KIND_ERROR = 0x00, 0x01, 0x03, 0x10, 0x20
MARKER = 'ca'
MAX_PAYLOAD = 4096


def frame(kind, payload=b''):
    if len(payload) > 0xFFFF:
        raise ValueError('Nutzdaten zu groß')
    return bytes([kind]) + len(payload).to_bytes(2, 'big') + payload


class FrameReader:
    """Byteströme -> vollständige Rahmen (Art, Nutzdaten). Zu große Rahmen -> ValueError (Verbindung kappen)."""

    def __init__(self):
        self.buf = bytearray()

    def feed(self, data):
        self.buf += data
        out = []
        while len(self.buf) >= 3:
            n = int.from_bytes(self.buf[1:3], 'big')
            if n > MAX_PAYLOAD:
                raise ValueError('AudioSocket-Rahmen zu groß')
            if len(self.buf) < 3 + n:
                break
            out.append((self.buf[0], bytes(self.buf[3:3 + n])))
            del self.buf[:3 + n]
        return out


def number_from_uuid(raw):
    """16 Kennungs-Bytes -> Ziffernfolge der Anrufernummer ('' = unbekannt/anonym oder fremde Kennung)."""
    h = raw.hex() if isinstance(raw, (bytes, bytearray)) else ''
    if len(h) != 32 or not h.startswith(MARKER):
        return None          # nicht von unserem Wählprogramm -> abweisen
    digits = ''
    for c in h[2:]:
        if c.isdigit():
            digits += c
        else:
            break
    return digits
