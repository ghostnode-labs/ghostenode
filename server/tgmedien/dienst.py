# SPDX-License-Identifier: AGPL-3.0-only
"""GhostNode Telegram-Medien: Dienst (systemd, Benutzer gn-tgmedien). Anschluss nur über den Unix-Socket, den systemd übergibt.

Zugang: systemd-Credential „zugang“ (verschlüsselt auf der Platte), sonst die Datei in GN_TG_ZUSTAND (0600). Nichts davon erscheint in
Ausgabe oder Protokoll.
"""
import asyncio
import os
import socket
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))   # mit python -I ist der eigene Ordner sonst nicht im Suchpfad

import gntg  # noqa: E402


def zugang(zustand):
    pfade = []
    if os.environ.get("CREDENTIALS_DIRECTORY"):
        pfade.append(os.path.join(os.environ["CREDENTIALS_DIRECTORY"], "zugang"))
    pfade.append(os.path.join(zustand, "zugang.json"))
    for p in pfade:
        try:
            with open(p, "r", encoding="utf-8") as f:
                return gntg.zugang_lesen(f.read())
        except OSError:
            continue
    return None


def anschluss():
    """Von systemd übergebener Socket (LISTEN_FDS) – selbst wird nie ein Socket geöffnet."""
    if os.environ.get("LISTEN_PID") != str(os.getpid()) or os.environ.get("LISTEN_FDS") != "1":
        raise SystemExit("Start nur über ghostnode-tgmedien.socket.")
    s = socket.socket(fileno=3)
    s.setblocking(False)
    return s


async def lauf(sock, dienst):
    server = gntg.Server(dienst)
    horch = await asyncio.start_unix_server(server.bedienen, sock=sock, limit=16384)
    async with horch:
        while True:
            await asyncio.sleep(30)
            try:
                await dienst.leerlauf()
            except Exception:
                pass


async def start():
    zustand = os.environ.get("GN_TG_ZUSTAND", "/var/lib/ghostnode-tgmedien")
    datei = os.path.join(zustand, "kanaele.json")
    z = zugang(zustand)
    client = bauer = None
    if z is not None:
        import bibliothek
        client, bauer = bibliothek.client_bauen("dienst", z["api_id"], z["api_hash"], z["session"]), bibliothek.Bauer
    dienst = gntg.Dienst(client, bauer, lambda: gntg.auswahl_lesen(datei), angemeldet=z is not None)
    await lauf(anschluss(), dienst)


if __name__ == "__main__":
    try:
        asyncio.run(start())
    except KeyboardInterrupt:
        pass
    except SystemExit:
        raise
    except BaseException as e:   # nur die Art, nie Inhalte
        sys.exit("Telegram-Medien: Dienst beendet (%s)." % type(e).__name__)
