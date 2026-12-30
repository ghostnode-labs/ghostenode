# SPDX-License-Identifier: AGPL-3.0-only
# Tests für server/tgmedien – nur Attrappen, nie eine Verbindung zu Telegram.
#   python3 -m unittest discover -s tools/tests/tgmedien
# Ist die Bibliothek Telethon (gepinnte Version) installiert, laufen zusätzlich Prüfungen gegen die echte Bibliothek mit einem
# Absender ohne Netz; sonst werden sie übersprungen.
import asyncio
import datetime
import io
import json
import os
import socket
import sys
import tempfile
import time
import unittest
from contextlib import redirect_stderr, redirect_stdout

HIER = os.path.dirname(os.path.abspath(__file__))
SRV = os.path.abspath(os.path.join(HIER, "..", "..", "..", "server", "tgmedien"))
sys.path.insert(0, SRV)

import cli  # noqa: E402
import gntg  # noqa: E402


def K(name, **kw):
    """Attrappe mit dem Klassennamen der Bibliothek (nur der zählt)."""
    o = type(name, (), {})()
    o.__dict__.update(kw)
    return o


def anfrage(modul, name, **kw):
    cls = type(name, (), {"__module__": "telethon.tl.functions" + ("." + modul if modul else "")})
    o = cls()
    o.__dict__.update(kw)
    return o


def foto(nr, text="", gruppe=None, kanal=5, chat=None, art="c", **kw):
    p = K("Photo", id=1000 + nr, access_hash=1, file_reference=b"r", dc_id=2,
          sizes=[K("PhotoStrippedSize"), K("PhotoSize", w=320, h=240, type="m", size=4000), K("PhotoSizeProgressive", w=1280, h=960, type="y", sizes=[100, 90000])])
    return nachricht(nr, K("MessageMediaPhoto", photo=p, ttl_seconds=None), text, gruppe, kanal, chat, art, **kw)


def dokument(nr, mime, attrs=(), text="", groesse=3 * 1024 * 1024, **kw):
    d = K("Document", id=2000 + nr, access_hash=1, file_reference=b"r", dc_id=4, mime_type=mime, size=groesse, attributes=list(attrs),
          thumbs=[K("PhotoPathSize"), K("PhotoSize", w=320, h=180, type="m", size=3000)])
    return nachricht(nr, K("MessageMediaDocument", document=d, ttl_seconds=None), text, **kw)


def nachricht(nr, medien, text="", gruppe=None, kanal=5, chat=None, art="c", **kw):
    peer = K("PeerChannel", channel_id=kanal) if art == "c" else K("PeerChat", chat_id=kanal) if art == "g" else K("PeerUser", user_id=kanal)
    m = K("Message", id=nr, media=medien, message=text, grouped_id=gruppe, peer_id=peer, chat=chat or K("Channel", title="Testkanal", noforwards=False),
          date=datetime.datetime(2026, 1, 1, tzinfo=datetime.timezone.utc), noforwards=False)
    m.__dict__.update(kw)
    return m


class Iter:
    def __init__(self, daten, ab, client):
        self.daten, self.pos, self.client, self.zu = daten, ab, client, False

    def __aiter__(self):
        return self

    async def __anext__(self):
        c = self.client
        c.rufe.append(("datei", self.pos))
        await c.tick()
        if getattr(self, "obj", None) in c.veraltet:
            raise FileReferenceExpiredError()
        if c.fehler:
            raise c.fehler.pop(0)
        if self.pos >= len(self.daten):
            raise StopAsyncIteration
        teil = self.daten[self.pos:self.pos + gntg.CHUNK]
        self.pos += len(teil)
        return teil

    async def close(self):
        self.zu = True


class Client:
    def __init__(self, nachrichten=(), daten=b""):
        self.nachrichten, self.daten = list(nachrichten), daten
        self.rufe, self.fehler, self.verbunden, self.ok = [], [], False, True
        self.laufend = self.hoechstens = 0
        self.veraltet = set()

    def is_connected(self):
        return self.verbunden

    async def connect(self):
        self.verbunden = True

    async def disconnect(self):
        self.verbunden = False

    async def is_user_authorized(self):
        return self.ok

    async def tick(self):
        self.laufend += 1
        self.hoechstens = max(self.hoechstens, self.laufend)
        await asyncio.sleep(0.001)
        self.laufend -= 1

    async def get_messages(self, peer, limit=None, offset_id=0, ids=None):
        self.rufe.append(("nachrichten", peer, limit, offset_id, ids))
        await self.tick()
        if self.fehler:
            raise self.fehler.pop(0)
        # wie bei kleinen Gruppen: nach Nummern abgefragt kommt alles des Kontos, egal aus welchem Chat
        if ids is not None:
            r = [m for i in ids for m in self.nachrichten if m.id == i]
            for m in r:   # frisch geholt: neuer Datei-Verweis (neues Objekt)
                for art in ("photo", "document"):
                    o = getattr(m.media, art, None)
                    if o is not None and o.id in self.veraltet:
                        self.veraltet.discard(o.id)
                        setattr(m.media, art, K(type(o).__name__, **o.__dict__))
            return r
        nr = peer[1]
        eigene = [m for m in self.nachrichten if getattr(m.peer_id, "channel_id", getattr(m.peer_id, "chat_id", None)) == nr and (not offset_id or m.id < offset_id)]
        return sorted(eigene, key=lambda m: -m.id)[:limit]

    def iter_download(self, ort, offset=0, **kw):
        it = Iter(self.daten if ort[2] != "m" else b"JPEG" * 10, offset, self)
        it.obj = ort[1]
        return it


class Bauer:
    @staticmethod
    def peer(art, nr, zugriff):
        return (art, nr, zugriff)

    @staticmethod
    def ort(obj, typ, f):
        return ("ort", obj.id, typ, f)


AUSWAHL = {"c5": {"hash": 11, "titel": "Fuechse", "stufe": "sfw"}, "c6": {"hash": 12, "titel": "Nacht", "stufe": "18"},
           "g7": {"hash": 0, "titel": "Gruppe", "stufe": "sfw"}}


class FloodWaitError(Exception):
    def __init__(self, s):
        self.seconds = s


class AuthKeyUnregisteredError(Exception):
    pass


class FileReferenceExpiredError(Exception):
    pass


def neu(nachrichten=(), daten=b"", auswahl=None, **kw):
    c = Client(nachrichten, daten)
    a = dict(AUSWAHL if auswahl is None else auswahl)
    d = gntg.Dienst(c, Bauer, lambda: a, **kw)
    return c, d, a


def lauf(x):
    return asyncio.run(x)


class Positivliste(unittest.TestCase):
    ERLAUBT = [("messages", "GetHistoryRequest"), ("messages", "GetMessagesRequest"), ("channels", "GetMessagesRequest"), ("upload", "GetFileRequest"),
               ("auth", "ExportAuthorizationRequest"), ("auth", "ImportAuthorizationRequest"), ("help", "GetConfigRequest"), ("users", "GetUsersRequest"),
               ("updates", "GetStateRequest"), ("", "PingRequest"), ("", "PingDelayDisconnectRequest")]
    NIE = [("messages", "SendMessageRequest"), ("messages", "SendMediaRequest"), ("messages", "ForwardMessagesRequest"), ("messages", "SendReactionRequest"),
           ("messages", "ReadHistoryRequest"), ("channels", "ReadHistoryRequest"), ("messages", "ReadMessageContentsRequest"), ("messages", "GetMessagesViewsRequest"),
           ("channels", "JoinChannelRequest"), ("channels", "LeaveChannelRequest"), ("messages", "ImportChatInviteRequest"), ("messages", "DeleteMessagesRequest"),
           ("account", "UpdateStatusRequest"), ("account", "UpdatePasswordSettingsRequest"), ("auth", "LogOutRequest"), ("auth", "SendCodeRequest"),
           ("messages", "GetDialogsRequest"), ("updates", "GetDifferenceRequest"), ("upload", "SaveFilePartRequest"), ("account", "DeleteAccountRequest"),
           ("contacts", "GetContactsRequest"), ("account", "GetAuthorizationsRequest")]

    def test_dienst(self):
        for m, n in self.ERLAUBT:
            gntg.pruefe(anfrage(m, n), "dienst")
        for m, n in self.NIE:
            with self.assertRaises(gntg.Verboten, msg=n):
                gntg.pruefe(anfrage(m, n), "dienst")

    def test_andere_arten_nur_das_eigene(self):
        gntg.pruefe(anfrage("messages", "GetDialogsRequest"), "kanaele")
        gntg.pruefe(anfrage("auth", "SendCodeRequest"), "login")
        gntg.pruefe(anfrage("auth", "LogOutRequest"), "abmelden")
        for modus in ("kanaele", "login", "abmelden", "unsinn"):
            with self.assertRaises(gntg.Verboten):
                gntg.pruefe(anfrage("messages", "SendMessageRequest"), modus)
            with self.assertRaises(gntg.Verboten):
                gntg.pruefe(anfrage("messages", "GetHistoryRequest"), modus)

    def test_huellen_und_fremdes(self):
        h = lambda q: anfrage("", "InvokeWithLayerRequest", query=anfrage("", "InvokeWithoutUpdatesRequest", query=q))
        gntg.pruefe(h(anfrage("help", "GetConfigRequest")), "dienst")
        for q in (anfrage("messages", "SendMessageRequest"), None, anfrage("", "InvokeAfterMsgRequest", query=anfrage("help", "GetConfigRequest"))):
            with self.assertRaises(gntg.Verboten):
                gntg.pruefe(h(q), "dienst")
        with self.assertRaises(gntg.Verboten):
            gntg.pruefe(K("GetHistoryRequest"), "dienst")   # gleicher Name, anderes Modul

    def test_riegel_am_absender(self):
        gesendet = []

        class Absender:
            def send(self, request, ordered=False):
                gesendet.append(request)

        gntg.riegel(Absender, "dienst")
        gntg.riegel(Absender, "dienst")   # zweimal: nicht verschachteln
        a, b = anfrage("messages", "GetHistoryRequest"), anfrage("messages", "SendMessageRequest")
        Absender().send(a)
        for x in (b, [a, b]):
            with self.assertRaises(gntg.Verboten):
                Absender().send(x)
        self.assertEqual(gesendet, [a])
        gntg.riegel(Absender, "abmelden")
        with self.assertRaises(gntg.Verboten):
            Absender().send(a)


class Auswahl(unittest.TestCase):
    def test_datei(self):
        with tempfile.TemporaryDirectory() as d:
            p = os.path.join(d, "kanaele.json")
            self.assertEqual(gntg.auswahl_lesen(p), {})
            gntg.auswahl_schreiben(p, {"c5": {"hash": 1, "titel": "a\x1b[31m\u202eb", "stufe": "sfw"}, "c6": {"hash": 1, "titel": "x", "stufe": "aus"},
                                       "u9": {"hash": 1, "titel": "privat", "stufe": "18"}, "c7": {"titel": "ohne", "stufe": "18"}})
            self.assertEqual(oct(os.stat(p).st_mode & 0o777), "0o600")
            self.assertEqual(gntg.auswahl_lesen(p), {"c5": {"hash": 1, "titel": "a[31mb", "stufe": "sfw"}})
            with open(p, "w") as f:
                f.write("kaputt")
            self.assertEqual(gntg.auswahl_lesen(p), {})

    def test_nur_ausgewaehltes_und_umfang(self):
        c, d, a = neu([foto(1, kanal=6)])
        self.assertEqual([k["id"] for k in d.kanaele("sfw")], ["c5", "g7"])
        self.assertEqual([k["id"] for k in d.kanaele("all")], ["c5", "g7", "c6"])
        self.assertEqual(d.kanaele(""), [])
        for s, umfang in (("c6", "sfw"), ("c99", "all"), ("c5", ""), ("c5", "alles"), ("5", "all")):
            with self.assertRaises(gntg.Fehler) as f:
                lauf(d.seite(s, umfang))
            self.assertEqual(f.exception.status, 404)
        self.assertEqual(c.rufe, [], "abgelehnte Kennungen erreichen Telegram nie")
        self.assertEqual(len(lauf(d.seite("c6", "all"))["beitraege"]), 1)
        a["c6"] = dict(a["c6"], stufe="18")
        del a["c6"]
        with self.assertRaises(gntg.Fehler):
            lauf(d.seite("c6", "all"))

    def test_kennungen_raten(self):
        # Nachricht 50 liegt in einem Einzel-Chat, 51 in einem nicht gewählten Kanal, 52 in der gewählten Gruppe
        c, d, _a = neu([foto(50, art="u", kanal=7), foto(51, kanal=8), foto(52, art="g", kanal=7), foto(53, art="g", kanal=9)])
        for nr in (50, 51, 53, 54, 0, 2 ** 31):
            with self.assertRaises(gntg.Fehler, msg=nr):
                lauf(d.eins("g7", "sfw", nr))
        with self.assertRaises(gntg.Fehler):
            lauf(d.eins("c5", "sfw", 52))   # richtige Nummer, falscher Kanal
        self.assertEqual(lauf(d.eins("g7", "sfw", 52))[0]["id"], 52)


class Medien(unittest.TestCase):
    def test_arten(self):
        v = K("DocumentAttributeVideo", w=10, h=20, duration=3.4, round_message=False)
        self.assertEqual(gntg.medium(foto(1))["size"], 90000)
        self.assertEqual(gntg.medium(foto(1))["vorschau"], "m")
        self.assertEqual(gntg.medium(dokument(2, "video/mp4", [v]))["art"], "video")
        self.assertEqual(gntg.medium(dokument(3, "video/mp4", [v, K("DocumentAttributeAnimated")]))["art"], "gif")
        for m in (dokument(4, "text/html"), dokument(5, "image/svg+xml"), dokument(6, "audio/ogg"), dokument(7, "video/webm", [K("DocumentAttributeSticker")]),
                  dokument(8, "video/mp4", [K("DocumentAttributeVideo", w=1, h=1, duration=1, round_message=True)]), nachricht(9, None, "nur Text"),
                  nachricht(10, K("MessageMediaPaidMedia")), nachricht(11, K("MessageMediaWebPage"))):
            self.assertIsNone(gntg.medium(m), m.id)

    def test_geschuetzt_und_einmal_ansicht(self):
        einmal = foto(1)
        einmal.media.ttl_seconds = 10
        for m in (einmal, foto(2, noforwards=True), foto(3, chat=K("Channel", title="x", noforwards=True)),
                  foto(4, restriction_reason=[K("RestrictionReason", platform="all")])):
            self.assertIsNone(gntg.medium(m), m.id)
        self.assertIsNotNone(gntg.medium(foto(5, restriction_reason=[K("RestrictionReason", platform="ios")])))

    def test_album_und_hashtags_ueber_den_seitenrand(self):
        n = [foto(10, "Beschriftung #tag", gruppe=1), dokument(11, "video/mp4", [K("DocumentAttributeFilename", file_name="name.mp4")], gruppe=1),
             foto(12, gruppe=1)] + [foto(i) for i in range(13, 15)]
        c, d, _a = neu(n)
        r = lauf(d.seite("c5", "sfw", anzahl=3))
        nach = {b["id"]: b for b in r["beitraege"]}
        self.assertEqual(sorted(nach), [12, 13, 14])
        self.assertEqual(nach[12]["text"], "Beschriftung #tag")
        self.assertIn("name.mp4", nach[12]["pruef"])
        self.assertEqual(nach[13]["text"], "")
        self.assertEqual(lauf(d.eins("c5", "sfw", 12))[0]["text"], "Beschriftung #tag")
        self.assertEqual(r["weiter"], 12)

    def test_herkunft_in_pruef(self):
        def weiter(chat=None, sender=None):
            return K("Forward", chat=chat, sender=sender)
        kanal = K("Channel", title="Testkanal", username="kanalname", noforwards=False)
        n = [foto(1, gruppe=4, chat=kanal, post_author="Autorin A"),
             foto(2, gruppe=4, fwd_from=K("MessageFwdHeader", from_name="Verborgen B", post_author="Autor C"),
                  forward=weiter(K("Channel", title="Ursprung D", username="ursprung_e", usernames=[K("Username", username="zweit_f")]))),
             nachricht(3, None, "", gruppe=4, forward=weiter(sender=K("User", first_name="Vor", last_name="Nach", username="konto_g")))]
        c, d, _a = neu(n)
        for b in lauf(d.seite("c5", "sfw"))["beitraege"]:
            for x in ("Testkanal", "kanalname", "Autorin A", "Verborgen B", "Autor C", "Ursprung D", "ursprung_e", "zweit_f", "Vor Nach", "konto_g"):
                self.assertIn(x, b["pruef"], x)
        self.assertEqual(len(c.rufe), 1, "nur die Seite – keine Zusatzabfrage für Namen")

    def test_blaettern_ohne_medien(self):
        c, d, _a = neu([nachricht(i, None, "Text") for i in range(2, 22)] + [foto(1)])
        r = lauf(d.seite("c5", "sfw", anzahl=5))
        self.assertEqual((r["beitraege"], r["weiter"]), ([], 7))
        self.assertEqual(len(c.rufe), 3, "höchstens drei Abfragen je Aufruf")


class Grenzen(unittest.TestCase):
    def test_floodwait(self):
        c, d, _a = neu([foto(1)])
        zeit = [100.0]
        d.grenzen.uhr = lambda: zeit[0]
        c.fehler = [FloodWaitError(120)]
        with self.assertRaises(gntg.Fehler) as f:
            lauf(d.seite("c5", "sfw"))
        self.assertEqual((f.exception.status, f.exception.code, f.exception.sekunden), (429, "warte", 120))
        with self.assertRaises(gntg.Fehler) as f:
            lauf(d.seite("c5", "sfw"))
        self.assertEqual(f.exception.code, "warte")
        self.assertEqual(len(c.rufe), 1, "während der Wartezeit geht nichts an Telegram")
        zeit[0] += 121
        self.assertEqual(len(lauf(d.seite("c5", "sfw"))["beitraege"]), 1)

    def test_je_minute_und_eine_zur_zeit(self):
        c, d, _a = neu([foto(1)], grenzen=gntg.Grenzen({"api": 3, "datei": 5}))

        async def viele():
            return await asyncio.gather(*[d.seite("c5", "sfw") for _ in range(5)], return_exceptions=True)

        r = lauf(viele())
        self.assertEqual(sum(isinstance(x, gntg.Fehler) and x.code == "zuviel" for x in r), 2)
        self.assertEqual((len(c.rufe), c.hoechstens), (3, 1))

    def test_abgelaufene_sitzung(self):
        c, d, _a = neu([foto(1)])
        c.fehler = [AuthKeyUnregisteredError()]
        for _ in range(2):
            with self.assertRaises(gntg.Fehler) as f:
                lauf(d.seite("c5", "sfw"))
            self.assertEqual(f.exception.code, "sitzung")
        self.assertEqual(len(c.rufe), 1)
        c2, d2, _a = neu()
        c2.ok = False
        with self.assertRaises(gntg.Fehler) as f:
            lauf(d2.seite("c5", "sfw"))
        self.assertEqual(f.exception.code, "sitzung")
        self.assertFalse(gntg.Dienst(None, None, dict, angemeldet=False).angemeldet)

    def test_leerlauf_trennt(self):
        c, d, _a = neu([foto(1)])
        lauf(d.seite("c5", "sfw"))
        self.assertTrue(c.verbunden)
        d.zuletzt -= 1000
        lauf(d.leerlauf())
        self.assertFalse(c.verbunden)


def http(dienst, zeile, kopf=()):
    async def m():
        with tempfile.TemporaryDirectory() as ordner:
            pfad = os.path.join(ordner, "s")
            srv = await asyncio.start_unix_server(gntg.Server(dienst).bedienen, path=pfad)
            async with srv:
                r, w = await asyncio.open_unix_connection(pfad)
                w.write(("\r\n".join([zeile] + list(kopf)) + "\r\n\r\n").encode())
                roh = await r.read()
                w.close()
        k, _s, rumpf = roh.partition(b"\r\n\r\n")
        z = k.decode().split("\r\n")
        return int(z[0].split()[1]), dict(x.split(": ", 1) for x in z[1:]), rumpf

    return asyncio.run(m())


class Weitergabe(unittest.TestCase):
    """Speichern/Senden durch die Webseite: frisch nachsehen, eigene Datengrenze."""

    def setUp(self):
        self.daten = bytes(gntg.CHUNK * 12)
        self.c, self.d, self.a = neu([dokument(3, "video/mp4", [], "alt", groesse=len(self.daten)), foto(4, "harmlos")], self.daten,
                                     grenzen=gntg.Grenzen({"api": 30, "datei": 5, "holen": 100000}))

    def test_frisch(self):
        lauf(self.d.seite("c5", "sfw"))
        self.c.nachrichten[0].message = "neu"
        weg = "GET /v1/kanaele/c5/beitrag/3?umfang=sfw"
        self.assertEqual(json.loads(http(self.d, weg + " HTTP/1.1")[2])["text"], "alt", "ohne frisch: gemerkt")
        j = json.loads(http(self.d, weg + "&frisch=1 HTTP/1.1")[2])
        self.assertEqual((j["text"], j["frisch"], j["medium"], j["stand"]), ("neu", True, "2003", 0))
        self.c.nachrichten[0].edit_date = datetime.datetime(2026, 2, 1, tzinfo=datetime.timezone.utc)
        self.assertGreater(json.loads(http(self.d, weg + "&frisch=1 HTTP/1.1")[2])["stand"], 0)
        del self.c.nachrichten[0]
        self.assertEqual(http(self.d, weg + "&frisch=1 HTTP/1.1")[0], 404)
        self.assertIsNone(self.d.gemerkt("c5", 3), "gelöscht: auch nicht mehr aus dem Speicher")

    def test_frisch_gedrosselt(self):
        lauf(self.d.seite("c5", "sfw"))
        self.d.grenzen.je_minute["api"] = 1
        status, _k, rumpf = http(self.d, "GET /v1/kanaele/c5/beitrag/3?umfang=sfw&frisch=1 HTTP/1.1")
        self.assertEqual((status, json.loads(rumpf)["fehler"]), (429, "zuviel"), "nie Gemerktes als frisch ausgeben")

    def test_holen_eigene_grenze(self):
        weg = "GET /v1/kanaele/c5/datei/3?umfang=sfw"
        self.assertLess(len(http(self.d, weg + " HTTP/1.1")[2]), len(self.daten), "Anzeige: Grenze 5 bricht ab")
        self.d.grenzen.marken.clear()
        self.assertEqual(http(self.d, weg + "&holen=1 HTTP/1.1")[2], self.daten)
        self.assertEqual(len(self.d.grenzen.marken["datei"]), 0, "die Anzeige merkt nichts davon")

    def test_holen_wartet(self):
        self.d.grenzen.je_minute["holen"] = 1200   # alle ~0,05 s ein Stück
        ab = time.monotonic()
        self.assertEqual(http(self.d, "GET /v1/kanaele/c5/datei/3?umfang=sfw&holen=1 HTTP/1.1")[2], self.daten)
        self.assertGreater(time.monotonic() - ab, 0.5)
        self.assertEqual(gntg.Grenzen().je_minute["holen"], 360)


class Schnittstelle(unittest.TestCase):
    def setUp(self):
        self.daten = bytes(range(256)) * 5000   # 1,28 MB
        self.c, self.d, self.a = neu([dokument(3, "video/mp4", [], groesse=len(self.daten)), foto(4)], self.daten)

    def test_bereich(self):
        self.assertEqual(gntg.bereich(None, 10), (0, 9, False))
        self.assertEqual(gntg.bereich("bytes=2-", 10), (2, 9, True))
        self.assertEqual(gntg.bereich("bytes=2-4", 10), (2, 4, True))
        self.assertEqual(gntg.bereich("bytes=-3", 10), (7, 9, True))
        self.assertEqual(gntg.bereich("bytes=0-999", 10), (0, 9, True))
        self.assertEqual(gntg.bereich("bytes=0-1,3-4", 10), (0, 9, False))
        for x in ("bytes=10-", "bytes=5-2", "bytes=-0"):
            self.assertIsNone(gntg.bereich(x, 10))

    def test_datei_ganz_und_teile(self):
        url = "GET /v1/kanaele/c5/datei/3?umfang=sfw HTTP/1.1"
        st, h, b = http(self.d, url)
        self.assertEqual((st, h["Content-Type"], b == self.daten), (200, "video/mp4", True))
        for von, bis in ((0, 0), (524287, 524289), (600000, 1100000), (len(self.daten) - 5, len(self.daten) - 1)):
            st, h, b = http(self.d, url, ["Range: bytes=%d-%d" % (von, bis)])
            self.assertEqual((st, h["Content-Range"], b == self.daten[von:bis + 1]), (206, "bytes %d-%d/%d" % (von, bis, len(self.daten)), True), von)
        self.assertTrue(all(r[1] % gntg.CHUNK == 0 for r in self.c.rufe if r[0] == "datei"))
        self.assertEqual(http(self.d, url, ["Range: bytes=99999999-"])[0], 416)
        n = len(self.c.rufe)
        self.assertEqual(http(self.d, url.replace("GET", "HEAD"))[2], b"")
        self.assertEqual(len(self.c.rufe), n)

    def test_veralteter_verweis_und_wartezeit(self):
        url = "GET /v1/kanaele/c5/datei/3?umfang=sfw HTTP/1.1"
        http(self.d, url.replace("/datei/", "/beitrag/"))
        self.c.fehler = [FileReferenceExpiredError()]
        st, _h, b = http(self.d, url)
        self.assertEqual((st, b == self.daten), (200, True))
        self.c.fehler = [FloodWaitError(30)]
        st, _h, b = http(self.d, url)
        self.assertEqual((st, json.loads(b)), (429, {"fehler": "warte", "sekunden": 30}))

    def test_abgewaehlt_waehrend_des_abrufs(self):
        a = self.a

        async def stuecke():
            x = (await self.d.eins("c5", "sfw", 3))[1]
            n = 0
            try:
                async for _t in self.d.stuecke(x, 0, len(self.daten)):
                    n += 1
                    a.pop("c5", None)
                    self.d.kanal("c5", "sfw")
            except gntg.Fehler:
                return n

        self.assertEqual(lauf(stuecke()), 1)

    def test_vorschau_im_speicher(self):
        url = "GET /v1/kanaele/c5/vorschau/4?umfang=sfw HTTP/1.1"
        st, h, b = http(self.d, url)
        self.assertEqual((st, h["Content-Type"], b), (200, "image/jpeg", b"JPEG" * 10))
        n = len(self.c.rufe)
        http(self.d, url)
        self.assertEqual(len(self.c.rufe), n)

    def test_liste_und_abwehr(self):
        st, _h, b = http(self.d, "GET /v1/kanaele?umfang=sfw HTTP/1.1")
        self.assertEqual([k["id"] for k in json.loads(b)["kanaele"]], ["c5", "g7"])
        self.assertEqual(json.loads(http(self.d, "GET /v1/status HTTP/1.1")[2])["angemeldet"], True)
        for z in ("GET /v1/kanaele HTTP/1.1", "GET /v1/kanaele/c6/beitraege?umfang=sfw HTTP/1.1", "GET /v1/kanaele/c6/datei/3?umfang=sfw HTTP/1.1",
                  "GET /v1/kanaele/u5/beitraege?umfang=all HTTP/1.1", "GET /v1/kanaele/me/beitraege?umfang=all HTTP/1.1",
                  "GET /v1/kanaele/c5/datei?umfang=all HTTP/1.1", "GET /v1/kanaele/c5/beitraege/1?umfang=all HTTP/1.1",
                  "GET /v1/kanaele/c5/senden/1?umfang=all HTTP/1.1", "GET /etc/passwd?umfang=all HTTP/1.1"):
            self.assertEqual(http(self.d, z)[0], 404, z)
        for m in ("POST", "DELETE", "PUT"):
            self.assertEqual(http(self.d, m + " /v1/kanaele?umfang=all HTTP/1.1")[0], 405)
        self.assertEqual(self.c.rufe, [])


def galerie():
    """40 Medien: Einzelbilder, ein Album aus 6, ein Album aus 3 über Videos."""
    n = [foto(i) for i in range(1, 32)] + [foto(i, "Album" if i == 32 else "", gruppe=8) for i in range(32, 38)]
    v = K("DocumentAttributeVideo", w=10, h=10, duration=2, round_message=False)
    return n + [dokument(i, "video/mp4", [v], gruppe=9) for i in range(38, 41)]


async def viele(dienst, wege, **kw):
    """Alle Anfragen gleichzeitig an EINEN Server."""
    with tempfile.TemporaryDirectory() as ordner:
        pfad = os.path.join(ordner, "s")
        srv = await asyncio.start_unix_server(gntg.Server(dienst, **kw).bedienen, path=pfad)

        async def eine(weg):
            r, w = await asyncio.open_unix_connection(pfad)
            w.write(("GET %s HTTP/1.1\r\n\r\n" % weg).encode())
            roh = await r.read()
            w.close()
            return int(roh.split()[1])

        async with srv:
            return await asyncio.gather(*[eine(x) for x in wege])


class Gleichzeitig(unittest.TestCase):
    """Mit den ECHTEN Standard-Grenzen (30 API-Abfragen, 600 Datei-Stücke je Minute, 12 gleichzeitig)."""

    def test_seite_dann_alle_vorschauen(self):
        c, d, _a = neu(galerie())

        async def m():
            st = await viele(d, ["/v1/kanaele/c5/beitraege?umfang=sfw&anzahl=40"])
            st += await viele(d, ["/v1/kanaele/c5/vorschau/%d?umfang=sfw" % i for i in range(1, 41)])
            st += await viele(d, ["/v1/kanaele/c5/beitrag/%d?umfang=sfw" % i for i in range(1, 41)])
            st += await viele(d, ["/v1/kanaele/c5/datei/%d?umfang=sfw" % i for i in (1, 33, 39)])
            return st

        c.daten = b"x" * 90000
        for o in galerie_objekte(c):
            o.size = 90000
        st = lauf(m())
        self.assertEqual(sorted(set(st)), [200])
        api = [r for r in c.rufe if r[0] == "nachrichten"]
        self.assertLessEqual(len(api), 3, "Seite und höchstens ein Blick auf die Album-Ränder")
        self.assertEqual(c.hoechstens, 1)

    def test_veraltete_verweise_bei_vorschauen(self):
        c, d, _a = neu(galerie())
        lauf(d.seite("c5", "sfw", anzahl=40))
        c.veraltet = {o.id for o in galerie_objekte(c)}
        n = len([r for r in c.rufe if r[0] == "nachrichten"])
        st = lauf(viele(d, ["/v1/kanaele/c5/vorschau/%d?umfang=sfw" % i for i in range(1, 41)]))
        self.assertEqual(sorted(set(st)), [200])
        self.assertEqual(len([r for r in c.rufe if r[0] == "nachrichten"]) - n, 1, "alle Verweise in einer Abfrage erneuert")

    def test_wartende_begrenzt(self):
        c, d, _a = neu(galerie())
        lauf(d.seite("c5", "sfw", anzahl=40))
        st = lauf(viele(d, ["/v1/kanaele/c5/vorschau/%d?umfang=sfw" % i for i in range(1, 11)], gleichzeitig=1, wartende=3))
        self.assertEqual(st.count(429), 6)
        self.assertEqual(st.count(200), 4)


class Haengt(unittest.TestCase):
    """Telegram antwortet nicht mehr (echte Zeitlimits)."""

    def test_keine_anfrage_haengt_lange(self):
        c, d, a = neu(galerie())
        verschiebung = [0.0]
        d.grenzen.uhr = lambda: time.monotonic() + verschiebung[0]
        lauf(d.seite("c5", "sfw", anzahl=40))
        normal = c.tick

        async def nie():
            await asyncio.sleep(3600)

        c.tick = nie

        async def m():
            with tempfile.TemporaryDirectory() as ordner:
                pfad = os.path.join(ordner, "s")
                srv = await asyncio.start_unix_server(gntg.Server(d).bedienen, path=pfad)
                t0 = time.monotonic()

                async def eine(weg):
                    r, w = await asyncio.open_unix_connection(pfad)
                    w.write(("GET %s HTTP/1.1\r\n\r\n" % weg).encode())
                    roh = await asyncio.wait_for(r.read(), 30)
                    w.close()
                    return int(roh.split()[1]), time.monotonic() - t0

                async with srv:
                    haengend = [asyncio.ensure_future(eine("/v1/kanaele/c5/vorschau/%d?umfang=sfw" % i)) for i in range(1, 41)]
                    haengend.append(asyncio.ensure_future(eine("/v1/kanaele/c5/datei/40?umfang=sfw")))
                    await asyncio.sleep(0.2)
                    sofort = [await eine("/v1/kanaele?umfang=sfw"), await eine("/v1/status"), await eine("/v1/kanaele/c5/beitrag/40?umfang=sfw")]
                    fertig = await asyncio.gather(*haengend)
                    neue = time.monotonic()
                    st, _t = await eine("/v1/kanaele/c5/vorschau/39?umfang=sfw")
                    dauer = time.monotonic() - neue
                    verschiebung[0] = 31   # Pause vorbei: wieder normal
                    c.tick = normal
                    wieder = [x[0] for x in await asyncio.gather(*[eine("/v1/kanaele/c5/vorschau/%d?umfang=sfw" % i) for i in range(1, 41)])]
                    return sofort, fertig, st, dauer, wieder

        sofort, fertig, st, dauer, wieder = lauf(m())
        self.assertEqual([x[0] for x in sofort], [200, 200, 200])
        self.assertLess(max(x[1] for x in sofort), 2)
        self.assertTrue(set(x[0] for x in fertig) <= {429, 503}, fertig)
        self.assertLess(max(x[1] for x in fertig), 15)
        self.assertEqual(st, 503)
        self.assertLess(dauer, 1, "während der Pause sofort")
        self.assertEqual(set(wieder), {200})


class Aenderung(unittest.TestCase):
    def abgelaufen(self, aendern):
        c, d, a = neu(galerie())
        lauf(d.seite("c5", "sfw", anzahl=40))
        ziel = [m for m in c.nachrichten if m.id == 33][0]
        c.veraltet = {o.id for o in galerie_objekte(c)}
        aendern(c, ziel)
        return c, d, ziel

    def test_geaendert_endet_mit_404(self):
        def text(c, m):
            m.message, m.edit_date = "neuer Text", 5

        def medium_(c, m):
            m.media.photo = K("Photo", **dict(m.media.photo.__dict__, id=9999))

        def nur_zeit(c, m):
            m.edit_date = 7

        for aendern in (text, medium_, nur_zeit):
            for weg in ("vorschau", "datei"):
                c, d, _m = self.abgelaufen(aendern)
                self.assertEqual(lauf(viele(d, ["/v1/kanaele/c5/%s/33?umfang=sfw" % weg])), [404], (aendern.__name__, weg))
        c, d, _m = self.abgelaufen(text)
        lauf(viele(d, ["/v1/kanaele/c5/vorschau/33?umfang=sfw"]))
        self.assertIn("neuer Text", lauf(d.eins("c5", "sfw", 33))[0]["pruef"], "Angaben neu aufgebaut")
        self.assertIn("neuer Text", lauf(d.eins("c5", "sfw", 35))[0]["pruef"], "auch für das übrige Album")

    def test_albumteil_geaendert(self):
        def anderer(c, m):
            n = [x for x in c.nachrichten if x.id == 32][0]
            n.message, n.edit_date = "Album neu", 3

        c, d, _m = self.abgelaufen(anderer)
        self.assertEqual(lauf(viele(d, ["/v1/kanaele/c5/vorschau/33?umfang=sfw"])), [404])
        self.assertEqual(lauf(viele(d, ["/v1/kanaele/c5/vorschau/1?umfang=sfw"])), [200], "Unverändertes geht weiter")

    def test_abgewaehlt_waehrend_die_vorschau_wartet(self):
        c, d, a = neu([foto(1)])
        lauf(d.seite("c5", "sfw"))

        async def weg_damit():
            a.pop("c5", None)

        c.tick = weg_damit
        with self.assertRaises(gntg.Fehler) as f:
            lauf(d.vorschau("c5", "sfw", 1))
        self.assertEqual(f.exception.status, 404)
        self.assertEqual(len(d.vorschauen), 0)


def galerie_objekte(client):
    return [o for m in client.nachrichten for o in (getattr(m.media, "photo", None), getattr(m.media, "document", None)) if o is not None]


class Konsole(unittest.TestCase):
    def dialoge(self):
        k = lambda name, i, **kw: K("Dialog", entity=K(name, id=i, title=kw.pop("titel", "T%d" % i), **kw))
        return [k("User", 1, is_self=True), k("User", 2), k("Channel", 3, access_hash=33, left=False), k("Channel", 4, access_hash=44, noforwards=True),
                k("Chat", 5), k("Chat", 6, deactivated=True), k("ChatForbidden", 7), k("ChannelForbidden", 8), k("Channel", 9, access_hash=99, left=True),
                k("Chat", 10, migrated_to=K("InputChannel"))]

    def test_nur_kanaele_und_gruppen_neue_aus(self):
        l = cli.waehlbar(self.dialoge(), {})
        self.assertEqual(sorted(x["schluessel"] for x in l), ["c3", "c4", "g5"])
        self.assertEqual({x["stufe"] for x in l}, {"aus"})
        self.assertEqual(cli.als_auswahl(l), {})

    def test_waehlen(self):
        l = cli.waehlbar(self.dialoge(), {"c3": {"stufe": "sfw"}})
        nr = {x["schluessel"]: i for i, x in enumerate(l, 1)}
        ein = iter(["%d,%d 18" % (nr["c4"], nr["g5"]), "99 sfw", "senden", "l", ""])
        aus = []
        self.assertTrue(cli.waehlen(l, lambda _f: next(ein), aus.append))
        self.assertEqual(cli.als_auswahl(l), {"c3": {"hash": 33, "titel": "T3", "stufe": "sfw"}, "g5": {"hash": 0, "titel": "T5", "stufe": "18"}})
        self.assertFalse(cli.waehlen(l, lambda _f: "q", aus.append))

    def test_anmelden(self):
        class SessionPasswordNeededError(Exception):
            pass

        class C:
            def __init__(self):
                self.rufe = []

            async def send_code_request(self, n):
                self.rufe.append(("code", n))

            async def sign_in(self, nummer=None, code=None, password=None):
                self.rufe.append(("rein", nummer, code, password))
                if password is None:
                    raise SessionPasswordNeededError()

        c = C()
        antworten = iter(["+49 151 (000) 111", "12 345", "pw"])
        lauf(cli.anmelden(c, lambda _f: next(antworten)))
        self.assertEqual(c.rufe, [("code", "+49151000111"), ("rein", "+49151000111", "12345", None), ("rein", None, None, "pw")])
        with self.assertRaises(cli.Abbruch):
            lauf(cli.anmelden(C(), lambda _f: "keine nummer"))

    def test_pruefen(self):
        self.assertEqual(cli.main(["status", "--pruefen"]) if not os.path.exists(cli.SOCKET) else 1, 1)
        with tempfile.TemporaryDirectory() as d:
            self.assertEqual(cli.pruefen(os.path.join(d, "weg")), 1)

    def test_geheimnisse_nie_in_ausgabe(self):
        aus, err = io.StringIO(), io.StringIO()
        with redirect_stdout(aus), redirect_stderr(err):
            self.assertEqual(cli.main(["login", "--ausgabe-fd", "9"]), 1)   # kein Terminal
            self.assertEqual(cli.main(["login"]), 1)
        self.assertNotIn("api_hash:", aus.getvalue())
        self.assertIsNone(gntg.zugang_lesen('{"api_id":1,"api_hash":"zz","session":"x"}'))
        self.assertIsNotNone(gntg.zugang_lesen(json.dumps({"api_id": 1, "api_hash": "a" * 32, "session": "x"})))
        def lies(n):
            with open(os.path.join(SRV, n), encoding="utf-8") as f:
                return f.read()
        q = lies("cli.py")
        self.assertNotRegex(q, r"add_argument\(\"--(api|hash|nummer|code|passwort|session)")
        self.assertNotRegex(q + lies("dienst.py"), r"environ\[[\"'](API|GN_TG_(HASH|SESSION))")


try:
    import telethon
    import bibliothek
    ECHT = telethon.__version__ == bibliothek.VERSION
except ImportError:
    ECHT = False


@unittest.skipUnless(ECHT, "Telethon nicht installiert")
class EchteBibliothek(unittest.TestCase):
    """Die echte Bibliothek, aber der Absender hat kein Netz: er merkt sich die Anfragen und antwortet selbst."""

    def test_wege_nur_erlaubte_anfragen(self):
        from telethon.network.mtprotosender import MTProtoSender
        from telethon.tl import functions, types
        gesehen = []
        jetzt = datetime.datetime(2026, 1, 1, tzinfo=datetime.timezone.utc)

        def antwort(r):
            while type(r).__name__ in gntg._HUELLEN:
                r = r.query
            n = gntg.anfrage_name(r)
            gesehen.append(n)
            if n == "users.GetUsersRequest":
                return [types.User(id=1, is_self=True, access_hash=1, first_name="a")]
            if n == "updates.GetStateRequest":
                return types.updates.State(1, 1, jetzt, 1, 0)
            if n == "messages.GetHistoryRequest":
                return types.messages.Messages(messages=[], topics=[], chats=[], users=[])
            if n == "messages.GetDialogsRequest":
                return types.messages.Dialogs(dialogs=[], messages=[], chats=[], users=[])
            if n == "upload.GetFileRequest":
                return types.upload.File(types.storage.FileJpeg(), 0, b"abc")
            if n == "auth.LogOutRequest":
                return types.auth.LoggedOut()
            return None

        def ohne_netz(self, request, ordered=False):
            f = asyncio.get_running_loop().create_future()
            f.set_result(antwort(request))
            return f

        async def verbinden(self, connection):
            self._user_connected = True
            self.auth_key.key = b"k" * 256
            self._connection = connection
            self._MTProtoSender__disconnected = asyncio.get_running_loop().create_future()
            return True

        async def trennen(self):
            self._user_connected = False
            if not self._disconnected.done():
                self._disconnected.set_result(None)

        alt = (MTProtoSender.send, MTProtoSender.connect, MTProtoSender.disconnect, getattr(MTProtoSender, "gn_urspruenglich", None))
        MTProtoSender.send, MTProtoSender.connect, MTProtoSender.disconnect = ohne_netz, verbinden, trennen
        MTProtoSender.gn_urspruenglich = None
        try:
            async def m():
                c = bibliothek.client_bauen("dienst", 1, "0" * 32)
                await c.connect()
                self.assertTrue(await c.is_user_authorized())
                peer = bibliothek.Bauer.peer("c", 5, 1)
                self.assertEqual(list(await c.get_messages(peer, limit=5, offset_id=0)), [])
                ort = types.InputDocumentFileLocation(1, 2, b"", "")
                self.assertEqual([bytes(t) async for t in c.iter_download(ort, offset=0, request_size=gntg.CHUNK, chunk_size=gntg.CHUNK)], [b"abc"])
                for r in (functions.messages.SendMessageRequest(peer, "x"), functions.messages.ReadHistoryRequest(peer, 0),
                          functions.account.UpdateStatusRequest(False), functions.auth.LogOutRequest()):
                    with self.assertRaises(gntg.Verboten):
                        await c(r)
                with self.assertRaises(gntg.Verboten):
                    await c.send_message(peer, "x")
                with self.assertRaises(gntg.Verboten):
                    await c.send_read_acknowledge(peer, max_id=3)
                await c.disconnect()
                k = bibliothek.client_bauen("kanaele", 1, "0" * 32)
                await k.connect()
                self.assertEqual(list(await k.get_dialogs(limit=None)), [])
                await k.disconnect()
                a = bibliothek.client_bauen("abmelden", 1, "0" * 32)
                await a.connect()
                self.assertTrue(await a.log_out())

            asyncio.run(m())
        finally:
            MTProtoSender.send, MTProtoSender.connect, MTProtoSender.disconnect = alt[:3]
            MTProtoSender.gn_urspruenglich = alt[3]
        for n in gesehen:
            self.assertRegex(n, r"^(users\.GetUsers|updates\.GetState|help\.GetConfig|messages\.GetHistory|messages\.GetDialogs|upload\.GetFile|auth\.LogOut)Request$")


if __name__ == "__main__":
    unittest.main()
