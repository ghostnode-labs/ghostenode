# SPDX-License-Identifier: AGPL-3.0-only
"""GhostNode Telegram-Medien: Befehle am Terminal (login, kanaele, abmelden, status) – aufgerufen von „ghostnode medien-telegram“.

Geheimnisse (api_id, api_hash, Nummer, Code, Passwort) nur verdeckt am Terminal; nie als Argument, Umgebung, Log oder Ausgabe.
"""
import argparse
import asyncio
import getpass
import json
import os
import re
import socket
import sys
import warnings

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import gntg  # noqa: E402

SOCKET = "/run/ghostnode-tgmedien/api.sock"


class Abbruch(Exception):
    pass


def geheim(frage):
    with warnings.catch_warnings():
        warnings.simplefilter("error", getpass.GetPassWarning)   # nie sichtbar einlesen
        try:
            wert = getpass.getpass(frage + " (verdeckt): ").strip()
        except getpass.GetPassWarning:
            raise Abbruch("Verdeckte Eingabe geht hier nicht – bitte an einem echten Terminal ausführen.")
    if not wert:
        raise Abbruch("Abgebrochen (leere Eingabe).")
    return wert


def lies_zugang(fd):
    with os.fdopen(fd, "r", encoding="utf-8") as f:
        z = gntg.zugang_lesen(f.read())
    if z is None:
        raise Abbruch("Nicht angemeldet – zuerst: ghostnode medien-telegram login")
    return z


async def anmelden(client, frage=geheim, fehler_passwort="SessionPasswordNeededError"):
    """Nummer → Code → ggf. Telegram-Passwort. Legt nie ein neues Konto an."""
    nummer = re.sub(r"[ ()/-]", "", frage("Telefonnummer mit Ländervorwahl, z. B. +49…"))
    if not re.match(r"^\+?[0-9]{6,17}$", nummer):
        raise Abbruch("Das ist keine Telefonnummer.")
    await client.send_code_request(nummer)
    code = re.sub(r"[ -]", "", frage("Code aus der Telegram-Nachricht"))
    try:
        await client.sign_in(nummer, code)
    except Exception as e:
        if type(e).__name__ != fehler_passwort:
            raise
        await client.sign_in(password=frage("Telegram-Passwort (Zwei-Schritte-Bestätigung)"))


async def login(ausgabe_fd):
    if not sys.stdin.isatty():
        raise Abbruch("login geht nur interaktiv am Terminal.")
    import bibliothek
    print("api_id und api_hash: https://my.telegram.org → „API development tools“.")
    api_id = geheim("api_id")
    api_hash = geheim("api_hash").lower()
    if not re.match(r"^[0-9]{1,12}$", api_id) or not re.match(r"^[0-9a-f]{32}$", api_hash):
        raise Abbruch("api_id (Zahl) oder api_hash (32 Zeichen) passt nicht.")
    client = bibliothek.client_bauen("login", int(api_id), api_hash)
    await client.connect()
    try:
        await anmelden(client)
        sitzung = client.session.save()
    finally:
        await client.disconnect()
    with os.fdopen(ausgabe_fd, "w", encoding="utf-8") as f:
        json.dump({"api_id": int(api_id), "api_hash": api_hash, "session": sitzung}, f)
    print("Angemeldet.")


def waehlbar(dialoge, bisher):
    """Nur Kanäle und Gruppen – nie Einzel-Chats, „Gespeicherte Nachrichten“ oder geheime Chats. → [Eintrag]"""
    aus = []
    for d in dialoge:
        e = getattr(d, "entity", None)
        art = type(e).__name__
        if art == "Channel" and isinstance(getattr(e, "access_hash", None), int) and not getattr(e, "left", False) and not getattr(e, "min", False):
            schluessel, zugriff = "c%d" % e.id, e.access_hash
        elif art == "Chat" and not getattr(e, "left", False) and not getattr(e, "deactivated", False) and not getattr(e, "migrated_to", None):
            schluessel, zugriff = "g%d" % e.id, 0
        else:
            continue
        sperre = "geschützt" if getattr(e, "noforwards", False) else "von Telegram gesperrt" if gntg._gesperrt_ueberall(e) else ""
        stufe = bisher.get(schluessel, {}).get("stufe", "aus") if not sperre else "aus"
        aus.append({"schluessel": schluessel, "hash": zugriff, "titel": gntg.sauber(e.title), "stufe": stufe, "sperre": sperre,
                    "gruppe": art == "Chat" or bool(getattr(e, "megagroup", False))})
    return sorted(aus, key=lambda x: (x["titel"].lower(), x["schluessel"]))


def waehlen(liste, eingabe=input, ausgabe=print):
    """Zeilen „3 sfw“, „5 18“, „3 aus“; leer = speichern, q = verwerfen. → True zum Speichern"""
    def zeigen():
        for i, x in enumerate(liste, 1):
            ausgabe("%4d  %-4s %-7s %s%s" % (i, x["stufe"], "Gruppe" if x["gruppe"] else "Kanal", x["titel"], "  [%s – nicht möglich]" % x["sperre"] if x["sperre"] else ""))
    zeigen()
    while True:
        z = eingabe("Nummer(n) und sfw|18|aus (leer = speichern, l = Liste, q = verwerfen): ").strip().lower()
        if z == "":
            return True
        if z == "q":
            return False
        if z == "l":
            zeigen()
            continue
        m = re.match(r"^([0-9][0-9, ]*?)\s+(sfw|18|aus)$", z)
        nummern = [int(n) for n in re.findall(r"[0-9]+", m.group(1))] if m else []
        if not nummern or any(not 1 <= n <= len(liste) for n in nummern):
            ausgabe("So nicht: z. B. „3 sfw“, „4,7 18“, „3 aus“.")
            continue
        for n in nummern:
            x = liste[n - 1]
            if x["sperre"] and m.group(2) != "aus":
                ausgabe("%d: %s – bleibt aus." % (n, x["sperre"]))
                continue
            x["stufe"] = m.group(2)
            ausgabe("%d: %s → %s" % (n, x["titel"], x["stufe"]))


def als_auswahl(liste):
    return {x["schluessel"]: {"hash": x["hash"], "titel": x["titel"], "stufe": x["stufe"]} for x in liste if x["stufe"] in gntg.STUFEN and not x["sperre"]}


async def kanaele(zugang_fd, datei):
    if not sys.stdin.isatty():
        raise Abbruch("kanaele geht nur interaktiv am Terminal.")
    z = lies_zugang(zugang_fd)
    import bibliothek
    client = bibliothek.client_bauen("kanaele", z["api_id"], z["api_hash"], z["session"])
    await client.connect()
    try:
        if not await client.is_user_authorized():
            raise Abbruch("Die Sitzung ist abgelaufen – neu anmelden: ghostnode medien-telegram login")
        liste = waehlbar(await client.get_dialogs(limit=None), gntg.auswahl_lesen(datei))
    finally:
        await client.disconnect()
    if waehlen(liste):
        a = als_auswahl(liste)
        gntg.auswahl_schreiben(datei, a)
        print("Gespeichert: %d sfw, %d 18. Alles andere ist aus." % (sum(k["stufe"] == "sfw" for k in a.values()), sum(k["stufe"] == "18" for k in a.values())))
    else:
        print("Nichts geändert.")


async def abmelden(zugang_fd):
    z = lies_zugang(zugang_fd)
    import bibliothek
    client = bibliothek.client_bauen("abmelden", z["api_id"], z["api_hash"], z["session"])
    await client.connect()
    try:
        if not await client.log_out():
            raise Abbruch("Telegram hat das Abmelden nicht bestätigt.")
    finally:
        await client.disconnect()
    print("Sitzung bei Telegram beendet.")


def dienst_status(pfad=SOCKET):
    """Stand des laufenden Dienstes (ohne Abfrage bei Telegram)."""
    s = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    s.settimeout(10)
    with s:
        s.connect(pfad)
        s.sendall(b"GET /v1/status HTTP/1.1\r\n\r\n")
        roh = b""
        while True:
            t = s.recv(65536)
            if not t:
                break
            roh += t
    return json.loads(roh.split(b"\r\n\r\n", 1)[1])


def status(datei, mit_dienst):
    a = gntg.auswahl_lesen(datei)
    print("  Auswahl:     %d sfw, %d 18" % (sum(k["stufe"] == "sfw" for k in a.values()), sum(k["stufe"] == "18" for k in a.values())))
    if mit_dienst:
        try:
            j = dienst_status()
            print("  Sitzung:     %s" % ("angemeldet" if j["angemeldet"] else "ABGELAUFEN – ghostnode medien-telegram login"))
            if j["warte"]:
                print("  Wartezeit:   Telegram verlangt noch %d s Pause" % j["warte"])
        except (OSError, ValueError, KeyError, IndexError):
            print("  Dienst:      antwortet nicht")


def pruefen(pfad=SOCKET):
    """Für „ghostnode check“: 0 = läuft und angemeldet, 2 = Sitzung abgelaufen, 1 = antwortet nicht."""
    try:
        return 0 if dienst_status(pfad)["angemeldet"] else 2
    except (OSError, ValueError, KeyError, IndexError, TypeError):
        return 1


def main(argv=None):
    p = argparse.ArgumentParser(prog="ghostnode medien-telegram", add_help=False)
    p.add_argument("befehl", choices=["login", "kanaele", "abmelden", "status"])
    p.add_argument("--zustand", default="/var/lib/ghostnode-tgmedien")
    p.add_argument("--ausgabe-fd", type=int, default=-1)
    p.add_argument("--zugang-fd", type=int, default=-1)
    p.add_argument("--dienst", action="store_true")
    p.add_argument("--pruefen", action="store_true")
    a = p.parse_args(argv)
    datei = os.path.join(a.zustand, "kanaele.json")
    try:
        if a.befehl == "login" and a.ausgabe_fd > 2:
            asyncio.run(login(a.ausgabe_fd))
        elif a.befehl == "kanaele" and a.zugang_fd > 2:
            asyncio.run(kanaele(a.zugang_fd, datei))
        elif a.befehl == "abmelden" and a.zugang_fd > 2:
            asyncio.run(abmelden(a.zugang_fd))
        elif a.befehl == "status" and a.pruefen:
            return pruefen()
        elif a.befehl == "status":
            status(datei, a.dienst)
        else:
            raise Abbruch("Bitte über „ghostnode medien-telegram %s“ aufrufen." % a.befehl)
    except Abbruch as e:
        print(e, file=sys.stderr)
        return 1
    except (KeyboardInterrupt, EOFError):
        print("\nAbgebrochen.", file=sys.stderr)
        return 1
    except Exception as e:   # Meldungen der Bibliothek können Eingaben enthalten – nur die Art
        warte = getattr(e, "seconds", None)
        print("Fehlgeschlagen: %s%s" % (type(e).__name__, " (Telegram verlangt %d s Pause)" % warte if warte else ""), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
