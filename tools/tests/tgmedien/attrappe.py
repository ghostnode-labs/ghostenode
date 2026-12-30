# SPDX-License-Identifier: AGPL-3.0-only
# Für medien_tg_test.php: der echte Lese-Dienst (gntg.Server) auf einem Unix-Socket, dahinter ein Attrappen-Client – nie Telegram.
#   python3 attrappe.py SOCKET STEUERDATEI PROTOKOLL [VORSCHAUBILD]   Steuerdatei: ''|flood|sitzung|haengt|neu|drossel ; Protokoll: eine Zeile je Abfrage
# Neben der Steuerdatei (alle freiwillig): .auswahl (JSON, ersetzt die Kanal-Auswahl sofort), .bild/.video (Inhalt für Fotos bzw. Dateien),
# .aenderung (JSON {"weg": [Nummern], "text": {"Nummer": Beschriftung}}, gilt bei Telegram sofort – der Zwischenspeicher des Dienstes
# merkt es erst beim nächsten Nachfragen), .beim_holen (Kanal-Auswahl, die beim nächsten Datei-Abruf in Kraft tritt), .socket_weg (beim nächsten
# Datei-Abruf verschwindet der Socket nach SOCKET.weg), .beim_nachsehen (JSON-Befehl, läuft beim nächsten Nachsehen nach Nummern)
import asyncio
import copy
import json
import os
import subprocess
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import test_tgmedien as tm  # noqa: E402
from test_tgmedien import K, dokument, foto, gntg  # noqa: E402

SOCK, STEUER, PROTOKOLL = sys.argv[1:4]
AUSWAHL = {"c5": {"hash": 1, "titel": "Fuchsbau", "stufe": "sfw"}, "c6": {"hash": 2, "titel": "Nachtkanal", "stufe": "18"},
           "c7": {"hash": 3, "titel": "Loli Club", "stufe": "sfw"}, "g8": {"hash": 0, "titel": "Kleine Gruppe", "stufe": "sfw"}}


def chat(t):
    return K("Channel", title=t, noforwards=False)


def datei(n):
    return K("DocumentAttributeFilename", file_name=n)


NACHRICHTEN = [
    foto(1, "Hallo Fuchs #wald", kanal=5),
    foto(2, "süße l\u043eli Bilder", kanal=5),                      # kyrillisches o
    foto(3, "Neu #fuchs #s\u04bbota", kanal=5),
    dokument(4, "video/mp4", [datei("12yo_clip.mp4")], kanal=5),
    foto(5, gruppe=77, kanal=5), foto(6, "young girl", gruppe=77, kanal=5),
    dokument(9, "video/mp4", [datei("fuchs.mp4")], "Laufender Fuchs", groesse=700000),
    foto(10, "harmlos", kanal=5, chat=chat("Shota Fans")),
    foto(11, "weitergeleitet", kanal=5, fwd_from=K("MessageFwdHeader", from_name="Loli Fan", post_author=None)),
    foto(12, "signiert", kanal=5, post_author="Shota"),
    foto(13, "aus anderem Kanal", kanal=5, forward=K("Forward", chat=K("Channel", title="Harmlos", username="lolicon_bilder"), sender=None)),
    foto(14, "Kanal-Adresse", kanal=5, chat=K("Channel", title="Harmlos", username="young_girls", noforwards=False)),
    foto(17, "Mia ist 15", kanal=5),
    foto(18, "Lena is 12 and sweet", kanal=5),
    foto(15, "Album mit Herkunft", gruppe=88, kanal=5),
    foto(16, gruppe=88, kanal=5, forward=K("Forward", chat=K("Channel", title="she is 15", username=None), sender=None)),
    foto(21, "Nachtbild", kanal=6),
    foto(31, "im verbotenen Kanal", kanal=7),
    foto(41, "Gruppenbild", art="g", kanal=8),
    foto(50, "Einzel-Chat", art="u", kanal=8),
]
DATEN = bytes(range(256)) * 2735   # etwas über 700000 Bytes


class Client(tm.Client):
    def iter_download(self, ort, offset=0, **kw):
        if ort[2] == "m" and len(sys.argv) > 4:
            with open(sys.argv[4], "rb") as f:
                return tm.Iter(f.read(), offset, self)
        if ort[2] != "m" and os.path.exists(STEUER + ".beim_holen"):
            os.replace(STEUER + ".beim_holen", STEUER + ".auswahl")
        if ort[2] != "m" and os.path.exists(STEUER + ".socket_weg"):
            os.remove(STEUER + ".socket_weg")
            os.rename(SOCK, SOCK + ".weg")
        if ort[2] != "m":
            echt = STEUER + (".bild" if ort[3] else ".video")
            if os.path.exists(echt):
                with open(echt, "rb") as f:
                    it = tm.Iter(f.read(), offset, self)
                it.obj = ort[1]
                return it
        return super().iter_download(ort, offset, **kw)

    async def get_messages(self, peer, limit=None, offset_id=0, ids=None):
        befehl = STEUER + ".beim_nachsehen"
        if ids is not None and os.path.exists(befehl):
            with open(befehl) as f:
                argv = json.load(f)
            os.remove(befehl)
            subprocess.run(argv, check=True, timeout=10, stdout=subprocess.DEVNULL)
        return await super().get_messages(peer, limit=limit, offset_id=offset_id, ids=ids)

    async def tick(self):
        with open(PROTOKOLL, "a") as f:
            f.write(str(self.rufe[-1][0]) + "\n")
        with open(STEUER) as f:
            was = f.read().strip()
        if was == "haengt":
            await asyncio.sleep(3600)
        if was == "flood":
            self.fehler.append(tm.FloodWaitError(90))
        if was == "sitzung":
            self.fehler.append(tm.AuthKeyUnregisteredError())


def auswahl():
    try:
        with open(STEUER + ".auswahl") as f:
            return json.load(f)
    except OSError:
        return AUSWAHL


def nachrichten():
    liste = [copy.copy(m) for m in NACHRICHTEN]
    try:
        with open(STEUER + ".aenderung") as f:
            a = json.load(f)
    except OSError:
        return liste
    liste = [m for m in liste if m.id not in a.get("weg", [])]
    for m in liste:
        if str(m.id) in a.get("text", {}):
            m.message = a["text"][str(m.id)]
    return liste


async def main():
    client = Client(NACHRICHTEN, DATEN)
    dienst = None

    async def bedienen(r, w):
        nonlocal dienst
        with open(STEUER) as f:
            was = f.read().strip()
        client.nachrichten = nachrichten()
        if dienst is None or was == "neu":
            dienst = gntg.Dienst(client, tm.Bauer, auswahl, grenzen=gntg.Grenzen({"api": 100000, "datei": 100000, "holen": 100000}))
            if was == "neu":
                with open(STEUER, "w") as f:
                    f.write("")
        # „drossel“: die Grenze der api-Abfragen ist gerade erschöpft
        dienst.grenzen.je_minute["api"] = 1 if was == "drossel" else 100000
        if was == "drossel":
            dienst.grenzen.marken["api"].clear()
            dienst.grenzen.marken["api"].append(dienst.grenzen.uhr())
        await gntg.Server(dienst).bedienen(r, w)

    srv = await asyncio.start_unix_server(bedienen, path=SOCK)
    print("bereit", flush=True)
    async with srv:
        await srv.serve_forever()


asyncio.run(main())
