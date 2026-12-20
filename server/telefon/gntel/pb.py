# SPDX-License-Identifier: AGPL-3.0-only
"""Winziger Protobuf-Kodierer/-Dekodierer (nur Varint + längenbegrenzte Felder) für die wenigen Mumble-Nachrichten, die die Brücke braucht.

Eigene Umsetzung nach der öffentlichen Protobuf-Kodierungsbeschreibung (protobuf.dev/programming-guides/encoding): Schlüssel = (Feldnummer << 3) | Wire-Typ,
Wire-Typ 0 = Varint, 2 = längenbegrenzt; 1 (64 Bit) und 5 (32 Bit) werden beim Lesen übersprungen. Kein fremder Code.
"""


class PbError(ValueError):
    pass


def enc_varint(n):
    if n < 0:
        raise PbError('negativer Varint')
    out = bytearray()
    while True:
        b = n & 0x7F
        n >>= 7
        if n:
            out.append(b | 0x80)
        else:
            out.append(b)
            return bytes(out)


def dec_varint(buf, pos):
    shift = 0
    val = 0
    while True:
        if pos >= len(buf) or shift > 63:
            raise PbError('Varint abgeschnitten')
        b = buf[pos]
        pos += 1
        val |= (b & 0x7F) << shift
        if not b & 0x80:
            return val, pos
        shift += 7


def encode(fields):
    """fields: Liste (Feldnummer, Wert); int/bool -> Varint, str/bytes -> längenbegrenzt."""
    out = bytearray()
    for num, v in fields:
        if isinstance(v, bool):
            v = int(v)
        if isinstance(v, int):
            out += enc_varint(num << 3) + enc_varint(v)
        else:
            raw = v.encode('utf-8') if isinstance(v, str) else bytes(v)
            out += enc_varint((num << 3) | 2) + enc_varint(len(raw)) + raw
    return bytes(out)


def decode(buf):
    """-> {Feldnummer: [Werte]} (Varint als int, längenbegrenzt als bytes). Ungültiges -> PbError."""
    out = {}
    pos = 0
    while pos < len(buf):
        key, pos = dec_varint(buf, pos)
        num, wt = key >> 3, key & 7
        if wt == 0:
            v, pos = dec_varint(buf, pos)
        elif wt == 2:
            n, pos = dec_varint(buf, pos)
            if pos + n > len(buf):
                raise PbError('Feld länger als die Nachricht')
            v = bytes(buf[pos:pos + n])
            pos += n
        elif wt == 1:
            pos += 8
            continue
        elif wt == 5:
            pos += 4
            continue
        else:
            raise PbError('unbekannter Wire-Typ %d' % wt)
        out.setdefault(num, []).append(v)
    return out


def first(d, num, default=None):
    v = d.get(num)
    return v[0] if v else default
