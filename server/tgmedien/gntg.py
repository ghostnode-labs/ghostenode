# SPDX-License-Identifier: AGPL-3.0-only
"""GhostNode: Medien aus ausgewählten Telegram-Kanälen und -Gruppen des eigenen Kontos – nur lesen.

Eigene Umsetzung (Dienst hinter GhostMedia). Gelesen, nichts übernommen: Telethon 1.46.0 (network/mtprotosender.py, client/users.py,
client/downloads.py, client/messages.py, client/dialogs.py) und die Telegram-API-Beschreibung (core.telegram.org/api). Telethon (MIT) läuft
unverändert aus PyPI. Dieses Modul kommt ohne Telethon aus: die Bibliothek wird von dienst.py bzw. cli.py hineingereicht (Tests: Attrappen).

Sicherheit:
  * Positivliste: JEDE Anfrage an Telegram geht durch den Riegel am Absender (riegel()). Was nicht auf der Liste steht, wird nie gesendet.
    Kein Senden, Beitreten, Verlassen, Reagieren, „als gelesen“.
  * Nur ausgewählte Kanäle/Gruppen; die Kennung prüft dieser Dienst, nicht die Webseite. Einzel-Chats kommen nirgends vor.
  * Nichts wird gespeichert (Vorschaubilder höchstens kurz im Arbeitsspeicher), nichts protokolliert.
  * Höchstens eine Anfrage gleichzeitig, feste Obergrenzen je Minute, Wartezeiten von Telegram werden eingehalten.
"""
import asyncio
import collections
import json
import os
import re
import time
from urllib.parse import parse_qs, urlsplit

# ---------------------------------------------------------------- Positivliste

_HUELLEN = {"InvokeWithLayerRequest", "InvokeWithoutUpdatesRequest", "InitConnectionRequest"}
_IMMER = {"help.GetConfigRequest", "users.GetUsersRequest", "updates.GetStateRequest", "PingRequest", "PingDelayDisconnectRequest"}
ERLAUBT = {
    "dienst": {"messages.GetHistoryRequest", "messages.GetMessagesRequest", "channels.GetMessagesRequest", "upload.GetFileRequest",
               "auth.ExportAuthorizationRequest", "auth.ImportAuthorizationRequest"},
    "kanaele": {"messages.GetDialogsRequest"},
    "login": {"auth.SendCodeRequest", "auth.SignInRequest", "auth.CheckPasswordRequest", "account.GetPasswordRequest"},
    "abmelden": {"auth.LogOutRequest"},
}


class Verboten(Exception):
    """Anfrage steht nicht auf der Positivliste."""


def anfrage_name(r):
    """„messages.GetHistoryRequest“ – nur für Anfragen aus telethon.tl.functions, sonst ''."""
    teile = type(r).__module__.split(".")
    if teile[:3] != ["telethon", "tl", "functions"]:
        return ""
    return ".".join(teile[3:] + [type(r).__name__])


def pruefe(r, modus, tiefe=0):
    """Hüllen auspacken, dann muss die eigentliche Anfrage auf der Liste stehen."""
    name = anfrage_name(r)
    if name in _HUELLEN:
        if tiefe > 3 or getattr(r, "query", None) is None:
            raise Verboten(name)
        return pruefe(r.query, modus, tiefe + 1)
    if name not in _IMMER and name not in ERLAUBT.get(modus, set()):
        raise Verboten(name or type(r).__name__)


def riegel(absender_klasse, modus):
    """Den Riegel an die einzige Stelle setzen, durch die jede Anfrage geht: MTProtoSender.send."""
    urspruenglich = getattr(absender_klasse, "gn_urspruenglich", None) or absender_klasse.send

    def send(self, request, ordered=False):
        for r in (request if isinstance(request, (list, tuple)) else [request]):
            pruefe(r, modus)
        return urspruenglich(self, request, ordered=ordered)

    send.gn_riegel = modus
    absender_klasse.gn_urspruenglich = urspruenglich
    absender_klasse.send = send


# ---------------------------------------------------------------- Dateien (Auswahl, Zugang)

SCHLUESSEL = re.compile(r"^([cg])([0-9]{1,19})$")   # c = Kanal/Supergruppe, g = kleine Gruppe
STUFEN = ("sfw", "18")


def sauber(text, laenge=200):
    """Titel/Namen ohne Steuerzeichen (auch für die Konsole)."""
    return "".join(c for c in str(text or "") if c >= " " and not "\x7f" <= c <= "\x9f" and c not in "\u202a\u202b\u202c\u202d\u202e\u2066\u2067\u2068\u2069")[:laenge]


def auswahl_lesen(pfad):
    """→ {schluessel: {hash, titel, stufe}}; jeder Fehler = nichts ausgewählt."""
    try:
        with open(pfad, "r", encoding="utf-8") as f:
            roh = json.load(f)
        aus = {}
        for k, v in roh["kanaele"].items():
            if SCHLUESSEL.match(k) and v.get("stufe") in STUFEN and isinstance(v.get("hash"), int):
                aus[k] = {"hash": v["hash"], "titel": sauber(v.get("titel")), "stufe": v["stufe"]}
        return aus
    except (OSError, ValueError, KeyError, TypeError, AttributeError):
        return {}


def datei_schreiben(pfad, inhalt):
    """Atomar, nur für den Dienst-Benutzer (0600)."""
    tmp = pfad + ".neu"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        os.fchmod(f.fileno(), 0o600)
        f.write(inhalt)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, pfad)


def auswahl_schreiben(pfad, kanaele):
    datei_schreiben(pfad, json.dumps({"version": 1, "kanaele": kanaele}, ensure_ascii=False, indent=1))


def zugang_lesen(text):
    """→ {api_id, api_hash, session} oder None (nie etwas davon ausgeben)."""
    try:
        z = json.loads(text)
        if isinstance(z["api_id"], int) and re.match(r"^[0-9a-f]{32}$", z["api_hash"]) and isinstance(z["session"], str) and z["session"]:
            return z
    except (ValueError, KeyError, TypeError):
        pass
    return None


# ---------------------------------------------------------------- Nachrichten → Medien

MIME = {"image/jpeg": ("bild", "jpg"), "image/png": ("bild", "png"), "image/webp": ("bild", "webp"), "image/gif": ("gif", "gif"),
        "video/mp4": ("video", "mp4"), "video/webm": ("video", "webm")}


def _art(x):
    return type(x).__name__


def _groessen(sizes):
    """Echte Bildgrößen (ohne die winzigen Platzhalter) → [(breite, höhe, typ, bytes)] aufsteigend."""
    aus = []
    for s in sizes or []:
        if _art(s) == "PhotoSize":
            aus.append((s.w, s.h, s.type, s.size))
        elif _art(s) == "PhotoSizeProgressive" and s.sizes:
            aus.append((s.w, s.h, s.type, max(s.sizes)))
    return sorted(aus)


def _vorschau_typ(g):
    for w, _h, typ, _n in g:
        if w >= 240:
            return typ
    return g[-1][2] if g else ""


def _gesperrt_ueberall(obj):
    return any(getattr(r, "platform", "") == "all" for r in (getattr(obj, "restriction_reason", None) or []))


def medium(msg):
    """Nachricht → Beschreibung des Mediums oder None. Geschützte Inhalte, Einmal-Ansicht, Bezahl-Inhalte und Sticker nie."""
    if msg is None or getattr(msg, "noforwards", False) or _gesperrt_ueberall(msg):
        return None
    chat = getattr(msg, "chat", None)
    if getattr(chat, "noforwards", False) or _gesperrt_ueberall(chat):
        return None
    m = getattr(msg, "media", None)
    if getattr(m, "ttl_seconds", None):
        return None
    if _art(m) == "MessageMediaPhoto":
        p = getattr(m, "photo", None)
        g = _groessen(getattr(p, "sizes", None))
        if _art(p) != "Photo" or not g:
            return None
        w, h, typ, n = max(g, key=lambda x: x[0] * x[1])
        return {"art": "bild", "ext": "jpg", "mime": "image/jpeg", "size": int(n), "w": w, "h": h, "name": "", "dauer": 0,
                "obj": p, "typ": typ, "vorschau": _vorschau_typ(g), "dc": p.dc_id, "foto": True}
    if _art(m) == "MessageMediaDocument":
        d = getattr(m, "document", None)
        if _art(d) != "Document" or d.mime_type not in MIME or d.size <= 0:
            return None
        art, ext = MIME[d.mime_type]
        name, w, h, dauer = "", 0, 0, 0
        for a in d.attributes or []:
            k = _art(a)
            if k in ("DocumentAttributeSticker", "DocumentAttributeCustomEmoji", "DocumentAttributeAudio"):
                return None
            if k == "DocumentAttributeAnimated":
                art = "gif"
            elif k == "DocumentAttributeFilename":
                name = sauber(a.file_name, 255)
            elif k == "DocumentAttributeVideo":
                if getattr(a, "round_message", False):
                    return None
                w, h, dauer = a.w, a.h, int(a.duration or 0)
            elif k == "DocumentAttributeImageSize":
                w, h = a.w, a.h
        return {"art": art, "ext": ext, "mime": d.mime_type, "size": int(d.size), "w": w, "h": h, "name": name, "dauer": dauer,
                "obj": d, "typ": "", "vorschau": _vorschau_typ(_groessen(getattr(d, "thumbs", None))), "dc": d.dc_id, "foto": False}
    return None


def gehoert_zu(msg, schluessel):
    """Liegt die Nachricht wirklich in diesem Kanal? (Bei kleinen Gruppen sind Nachrichten-Nummern kontoweit – also auch Einzel-Chats.)"""
    peer = getattr(msg, "peer_id", None)
    art, nr = SCHLUESSEL.match(schluessel).groups()
    if art == "c":
        return getattr(peer, "channel_id", None) == int(nr)
    return getattr(peer, "chat_id", None) == int(nr)


def _namen(obj):
    """Titel, Vor-/Nachname und @Namen eines Chats oder Kontos aus der Antwort."""
    if obj is None:
        return []
    aus = [getattr(obj, "title", ""), " ".join(x for x in (getattr(obj, "first_name", ""), getattr(obj, "last_name", "")) if x), getattr(obj, "username", "")]
    aus += [getattr(u, "username", "") for u in (getattr(obj, "usernames", None) or [])]
    return [sauber(x, 255) for x in aus if x]


def herkunft(msg):
    """Alle Namen an einer Nachricht (Kanal, Weiterleitung, Autor) – nur was in der Antwort schon steckt, nie eine Zusatzabfrage."""
    weiter = getattr(msg, "forward", None)
    kopf = getattr(msg, "fwd_from", None)
    aus = _namen(getattr(msg, "chat", None)) + _namen(getattr(weiter, "chat", None)) + _namen(getattr(weiter, "sender", None))
    aus += [sauber(x, 255) for x in (getattr(kopf, "from_name", None), getattr(kopf, "post_author", None), getattr(msg, "post_author", None)) if x]
    return aus


def stand(msg):
    """Woran man eine Änderung erkennt: (Medium, Text, Bearbeitungszeit, Album)."""
    x = medium(msg)
    return (x["obj"].id if x else None, str(getattr(msg, "message", "") or ""), getattr(msg, "edit_date", None), getattr(msg, "grouped_id", None))


def _bearbeitet(m):
    """Bearbeitungszeit als Zahl, nur sichtbare Bearbeitungen (Reaktionen setzen sie mit edit_hide)."""
    d = getattr(m, "edit_date", None)
    if not d or getattr(m, "edit_hide", False):
        return 0
    return int(d.timestamp()) if hasattr(d, "timestamp") else int(d)


def beitraege(nachrichten, umfeld, schluessel):
    """Medien der Seite als Ausgabe; „text“ = Beschriftung des ganzen Albums, „pruef“ = alles, was der Jugendschutz-Filter sehen muss."""
    alben = collections.defaultdict(list)
    gesehen = set()
    for m in list(nachrichten) + list(umfeld):
        if m is not None and m.id not in gesehen and gehoert_zu(m, schluessel):
            gesehen.add(m.id)
            if getattr(m, "grouped_id", None):
                alben[m.grouped_id].append(m)
    aus = []
    for m in nachrichten:
        if m is None or not gehoert_zu(m, schluessel):
            continue
        x = medium(m)
        if x is None:
            continue
        gruppe = sorted(alben.get(getattr(m, "grouped_id", None), [m]), key=lambda n: n.id)
        texte, pruef = [], []
        for n in gruppe:
            pruef += [x for x in herkunft(n) if x not in pruef]
            t = str(getattr(n, "message", "") or "")
            if t and t not in texte:
                texte.append(t)
            for a in getattr(getattr(getattr(n, "media", None), "document", None), "attributes", None) or []:
                if _art(a) == "DocumentAttributeFilename":
                    pruef.append(sauber(a.file_name, 255))
        text = "\n".join(texte)[:4096]
        datum = getattr(m, "date", None)
        aus.append({"id": m.id, "art": x["art"], "ext": x["ext"], "mime": x["mime"], "size": x["size"], "w": x["w"], "h": x["h"],
                    "dauer": x["dauer"], "name": x["name"], "vorschau": bool(x["vorschau"]), "text": text,
                    "pruef": texte + pruef, "kanal": sauber(getattr(getattr(m, "chat", None), "title", "")),
                    "zeit": int(datum.timestamp()) if datum else 0, "medium": str(x["obj"].id),
                    "stand": _bearbeitet(m)})
    return aus


# ---------------------------------------------------------------- Grenzen und Zustand


class Fehler(Exception):
    def __init__(self, status, code, sekunden=0):
        super().__init__(code)
        self.status, self.code, self.sekunden = status, code, int(sekunden)


_SITZUNG = {"AuthKeyUnregisteredError", "AuthKeyError", "AuthKeyInvalidError", "AuthKeyPermEmptyError", "SessionRevokedError", "SessionExpiredError",
            "UserDeactivatedError", "UserDeactivatedBanError", "UnauthorizedError", "AuthKeyDuplicatedError"}


class Grenzen:
    """Obergrenzen je Minute und die von Telegram verlangte Wartezeit."""

    def __init__(self, je_minute=None, uhr=time.monotonic):
        # „holen“ (Speichern/Senden durch die Webseite): eigene Grenze, damit die Anzeige („datei“) nichts davon merkt
        self.je_minute = {"holen": 360, **dict(je_minute or {"api": 30, "datei": 600})}
        self.uhr = uhr
        self.marken = collections.defaultdict(collections.deque)
        self.warten_bis = 0.0
        self.stoerung_bis = 0.0

    def nimm(self, art):
        jetzt = self.uhr()
        self.stoerung()
        if jetzt < self.warten_bis:
            raise Fehler(429, "warte", self.warten_bis - jetzt + 1)
        q = self.marken[art]
        while q and q[0] <= jetzt - 60:
            q.popleft()
        if len(q) >= self.je_minute[art]:
            raise Fehler(429, "zuviel", q[0] + 60 - jetzt + 1)
        q.append(jetzt)

    def stoerung(self):
        """Nach Zeitüberschreitung/Netzfehler kurz Pause: sofort absagen, statt Anfragen zu stapeln."""
        rest = self.stoerung_bis - self.uhr()
        if rest > 0:
            raise Fehler(503, "netz", rest + 1)

    def ausfall(self):
        self.stoerung_bis = self.uhr() + STOERUNG_PAUSE

    def flood(self, sekunden):
        self.warten_bis = max(self.warten_bis, self.uhr() + max(1, int(sekunden)))


# ---------------------------------------------------------------- Dienst

CHUNK = 512 * 1024           # Vielfaches von 4096; Offsets immer Vielfaches davon
SEITE = 100                  # Nachrichten je Abfrage
SEITEN_JE_AUFRUF = 3         # so oft weiterblättern, wenn noch kein Medium dabei war
VORSCHAU_MAX = 32 * 1024 * 1024
VORSCHAU_ALTER = 600
META_ALTER = 600             # Angaben je Beitrag (Beschriftung, Datei-Verweis) nach dem Laden einer Seite
META_MAX = 1000
ZEITLIMIT = 12               # eine Abfrage bzw. ein Datei-Stück
STOERUNG_PAUSE = 30
_NETZ = {"ServerError", "RpcCallFailError", "RpcMcgetFailError", "TimedOutError", "InterdcCallErrorError", "InterdcCallRichErrorError", "ValueError"}


class Dienst:
    """client: Telethon-Client (oder Attrappe); bauer: baut Peer und Datei-Orte; auswahl: Funktion → aktuelle Kanalauswahl."""

    def __init__(self, client, bauer, auswahl, grenzen=None, angemeldet=True):
        self.client, self.bauer, self.auswahl = client, bauer, auswahl
        self.grenzen = grenzen or Grenzen()
        self.angemeldet = angemeldet and client is not None
        self.sperre = asyncio.Lock()          # nie zwei Anfragen an Telegram gleichzeitig
        self.zuletzt = time.monotonic()
        self.vorschauen = collections.OrderedDict()
        self.meta = collections.OrderedDict()   # (Kanal, Nummer) → (Zeit, Angaben, Medium)
        self.frisch_sperre = asyncio.Lock()
        self.holen_sperre = asyncio.Lock()
        self.holen_naechst = 0.0
        self.verbunden_geprueft = False

    # ---- Telegram (jeder Aufruf läuft hier durch)

    async def _verbinden(self):
        if not self.client.is_connected():
            self.verbunden_geprueft = False
            await self.client.connect()
        if not self.verbunden_geprueft:
            if not await self.client.is_user_authorized():
                self.angemeldet = False
                raise Fehler(503, "sitzung")
            self.verbunden_geprueft = True

    async def ruf(self, art, was):
        async with self.sperre:
            if not self.angemeldet:
                raise Fehler(503, "sitzung")
            self.grenzen.nimm(art)
            self.zuletzt = time.monotonic()
            try:
                async def lauf():
                    await self._verbinden()
                    return await was()
                return await asyncio.wait_for(lauf(), ZEITLIMIT)
            except (Fehler, StopAsyncIteration):
                raise
            except Verboten:
                raise Fehler(500, "verboten")
            except Exception as e:   # nie Inhalte oder Zugangsdaten weitergeben – nur die Art
                name = type(e).__name__
                if name.startswith("Flood") and getattr(e, "seconds", None) is not None:
                    self.grenzen.flood(e.seconds)
                    raise Fehler(429, "warte", e.seconds)
                if name in _SITZUNG or getattr(e, "code", None) == 401:
                    self.angemeldet = False
                    raise Fehler(503, "sitzung")
                if name.startswith("FileReference"):
                    raise Fehler(409, "veraltet")
                if name.startswith(("Channel", "Chat", "Peer", "MsgId", "MessageId")):
                    raise Fehler(404, "nichts")
                if isinstance(e, (asyncio.TimeoutError, TimeoutError, OSError)) or name in _NETZ:   # ValueError: Telethon nach allen Versuchen
                    self.grenzen.ausfall()
                raise Fehler(503, "netz")

    async def _holen_takt(self):
        """Holen zum Speichern/Senden: gleichmäßig höchstens „holen“ Stücke je Minute – warten statt abbrechen."""
        async with self.holen_sperre:
            rest = self.holen_naechst - time.monotonic()
            if rest > 0:
                await asyncio.sleep(rest)
            self.holen_naechst = time.monotonic() + 61.0 / self.grenzen.je_minute["holen"]

    async def leerlauf(self, nach=300):
        """Ohne Aufruf keine Verbindung."""
        if self.client is not None and self.client.is_connected() and time.monotonic() - self.zuletzt > nach and not self.sperre.locked():
            async with self.sperre:
                await self.client.disconnect()

    # ---- Auswahl

    def kanal(self, schluessel, umfang):
        """Nur Ausgewähltes; „18“ nur mit umfang=all. Alles andere gibt es nicht."""
        k = self.auswahl().get(schluessel)
        if umfang not in ("sfw", "all") or k is None or (k["stufe"] != "sfw" and umfang != "all"):
            raise Fehler(404, "nichts")
        return k

    def kanaele(self, umfang):
        aus = [{"id": s, "titel": k["titel"], "stufe": k["stufe"]} for s, k in self.auswahl().items()
               if umfang == "all" or (umfang == "sfw" and k["stufe"] == "sfw")]
        return sorted(aus, key=lambda k: (k["titel"].lower(), k["id"]))

    def _peer(self, schluessel, k):
        art, nr = SCHLUESSEL.match(schluessel).groups()
        return self.bauer.peer(art, int(nr), k["hash"])

    async def _nach_nummern(self, peer, nummern):
        nummern = [n for n in nummern if 0 < n < 2 ** 31]
        if not nummern:
            return []
        r = await self.ruf("api", lambda: self.client.get_messages(peer, ids=nummern))
        return [m for m in (r or []) if m is not None]

    async def seite(self, schluessel, umfang, vor=0, anzahl=40):
        k = self.kanal(schluessel, umfang)
        peer = self._peer(schluessel, k)
        anzahl = max(1, min(SEITE, anzahl))
        alle, weiter = [], 0
        for _ in range(SEITEN_JE_AUFRUF):
            ab = weiter or vor
            r = list(await self.ruf("api", lambda: self.client.get_messages(peer, limit=anzahl, offset_id=ab)) or [])
            alle += r
            weiter = min((m.id for m in r), default=0) if len(r) >= anzahl else 0
            if not weiter or any(medium(m) for m in r):
                break
        # Alben, die über den Rand der Seite reichen: Nachbarn dazuholen (Beschriftung steht oft nur an einem Teil)
        umfeld = []
        if alle:
            oben, unten = max(alle, key=lambda m: m.id), min(alle, key=lambda m: m.id)
            nach = []
            if getattr(oben, "grouped_id", None) and vor:
                nach += range(oben.id + 1, oben.id + 10)
            if getattr(unten, "grouped_id", None):
                nach += range(unten.id - 9, unten.id)
            umfeld = await self._nach_nummern(peer, list(nach))
        self.kanal(schluessel, umfang)   # während des Abrufs abgewählt?
        liste = beitraege(alle, umfeld, schluessel)
        nach_nr = {m.id: m for m in alle}
        for b in liste:   # Vorschaubilder und Dateien dieser Seite brauchen damit keine eigene Abfrage
            self._merken(schluessel, k, b, nach_nr[b["id"]])
        return {"kanal": {"id": schluessel, "titel": k["titel"], "stufe": k["stufe"]}, "beitraege": liste, "weiter": weiter}

    def gemerkt(self, schluessel, nr):
        alt = self.meta.get((schluessel, nr))
        return alt if alt and time.monotonic() - alt[0] < META_ALTER else None

    def _merken(self, schluessel, k, b, msg):
        info = dict(b, titel=k["titel"], stufe=k["stufe"])
        self.meta.pop((schluessel, b["id"]), None)
        self.meta[(schluessel, b["id"])] = (time.monotonic(), info, medium(msg), stand(msg))
        while len(self.meta) > META_MAX:
            self.meta.popitem(last=False)
        return info

    async def eins(self, schluessel, umfang, nr, frisch=False):
        """→ (Beschreibung für die Webseite, Medium) – 404, wenn es nicht in diesem ausgewählten Kanal liegt."""
        k = self.kanal(schluessel, umfang)
        if not 0 < nr < 2 ** 31:
            raise Fehler(404, "nichts")
        alt = self.gemerkt(schluessel, nr)
        if alt and not frisch:
            return alt[1], alt[2]
        peer = self._peer(schluessel, k)
        r = await self._nach_nummern(peer, [nr])
        msg = next((m for m in r if m.id == nr and gehoert_zu(m, schluessel)), None)
        if msg is None or medium(msg) is None:
            self.meta.pop((schluessel, nr), None)   # weg oder gesperrt: auch nicht mehr aus dem Speicher zeigen
            raise Fehler(404, "nichts")
        umfeld = await self._nach_nummern(peer, [i for i in range(nr - 9, nr + 10) if i != nr]) if getattr(msg, "grouped_id", None) else []
        self.kanal(schluessel, umfang)
        return self._merken(schluessel, k, beitraege([msg], umfeld, schluessel)[0], msg), medium(msg)

    async def auffrischen(self, schluessel, umfang, nr, alt):
        """Datei-Verweis abgelaufen: diesen und die übrigen gemerkten Beiträge des Kanals in EINER Abfrage neu holen.
        Wurde etwas geändert (Medium, Text, Bearbeitungszeit – auch an einem Albumteil), werden die Angaben samt Album neu aufgebaut und
        die laufende Auslieferung endet mit 404: die neuen Angaben muss zuerst der Filter der Webseite sehen."""
        async with self.frisch_sperre:
            da = self.meta.get((schluessel, nr))
            if da and da[2]["obj"] is not alt["obj"]:
                if da[2]["obj"].id != alt["obj"].id:
                    raise Fehler(404, "nichts")
                return da[2]   # inzwischen von einem anderen Abruf erneuert
            k = self.kanal(schluessel, umfang)
            andere = [n for s, n in reversed(self.meta) if s == schluessel and n != nr][:SEITE - 1]
            neu = {m.id: m for m in await self._nach_nummern(self._peer(schluessel, k), [nr] + andere) if gehoert_zu(m, schluessel)}
            geaendert, alben = set(), set()
            for n in [nr] + andere:
                e = self.meta.get((schluessel, n))
                if e and (n not in neu or medium(neu[n]) is None or stand(neu[n]) != e[3]):
                    geaendert.add(n)
                    if e[3][3]:
                        alben.add(e[3][3])
            geaendert |= {n for n in [nr] + andere if (schluessel, n) in self.meta and self.meta[(schluessel, n)][3][3] in alben}
            for n in [nr] + andere:
                e = self.meta.get((schluessel, n))
                if not e:
                    continue
                if n in geaendert:
                    del self.meta[(schluessel, n)]
                    self.vorschauen.pop((schluessel, n, e[2]["obj"].id), None)
                else:
                    self.meta[(schluessel, n)] = (e[0], e[1], medium(neu[n]), e[3])
            if nr in geaendert or (schluessel, nr) not in self.meta:
                if nr in neu:
                    await self.eins(schluessel, umfang, nr, frisch=True)   # gleich neu aufbauen; wirft 404, wenn es das Medium nicht mehr gibt
                raise Fehler(404, "nichts")
            return self.meta[(schluessel, nr)][2]

    async def vorschau(self, schluessel, umfang, nr):
        _info, x = await self.eins(schluessel, umfang, nr)
        if not x["vorschau"]:
            raise Fehler(404, "nichts")
        merk = (schluessel, nr, x["obj"].id)
        jetzt = time.monotonic()
        for s in [s for s, (t, _d) in self.vorschauen.items() if jetzt - t > VORSCHAU_ALTER]:
            del self.vorschauen[s]
        if merk in self.vorschauen:
            self.kanal(schluessel, umfang)
            return self.vorschauen[merk][1]
        try:
            daten = await self._vorschau_holen(x)
        except Fehler as e:
            if e.code != "veraltet":
                raise
            x = await self.auffrischen(schluessel, umfang, nr, x)
            daten = await self._vorschau_holen(x)
        self.kanal(schluessel, umfang)   # während des Wartens abgewählt oder umgestuft?
        self.vorschauen[merk] = (jetzt, daten)
        while sum(len(d) for _t, d in self.vorschauen.values()) > VORSCHAU_MAX:
            self.vorschauen.popitem(last=False)
        return daten

    async def _vorschau_holen(self, x):
        daten = bytearray()
        async for teil in self._teile(self.bauer.ort(x["obj"], x["vorschau"], x["foto"]), x["dc"], 0, None):
            daten += teil
            if len(daten) > 4 * 1024 * 1024:
                raise Fehler(404, "nichts")
        return bytes(daten)

    async def _teile(self, ort, dc, ab, groesse, holen=False):
        """Datei in Stücken von CHUNK ab „ab“ (Vielfaches von CHUNK); jedes Stück einzeln durch Sperre und Grenzen."""
        it = self.client.iter_download(ort, offset=ab, request_size=CHUNK, chunk_size=CHUNK, dc_id=dc, file_size=groesse)
        lauf = it.__aiter__()
        try:
            while True:
                if holen:
                    await self._holen_takt()
                try:
                    teil = await self.ruf("holen" if holen else "datei", lauf.__anext__)
                except StopAsyncIteration:
                    return
                yield bytes(teil)
                if len(teil) < CHUNK:
                    return
        finally:
            zu = getattr(it, "close", None)
            if zu is not None:
                try:
                    await asyncio.wait_for(zu(), 2)
                except Exception:
                    pass

    async def stuecke(self, x, von, laenge, holen=False):
        ab = von - von % CHUNK
        weg, rest = von - ab, laenge
        ort = self.bauer.ort(x["obj"], x["typ"], x["foto"])
        async for teil in self._teile(ort, x["dc"], ab, x["size"], holen):
            teil = teil[weg:weg + rest]
            weg = 0
            if teil:
                rest -= len(teil)
                yield teil
            if rest <= 0:
                return


def bereich(kopf, groesse):
    """Range-Kopf → (von, bis, teil?) – None = nicht erfüllbar. Mehrere Bereiche: ganze Datei."""
    m = re.match(r"^bytes=([0-9]{0,18})-([0-9]{0,18})$", (kopf or "").strip())
    if not m or (m.group(1) == "" and m.group(2) == ""):
        return 0, groesse - 1, False
    if m.group(1) == "":
        n = int(m.group(2))
        return (max(0, groesse - n), groesse - 1, True) if n else None
    von = int(m.group(1))
    bis = min(int(m.group(2)), groesse - 1) if m.group(2) else groesse - 1
    return (von, bis, True) if von <= bis and von < groesse else None


# ---------------------------------------------------------------- Unix-Socket (HTTP, nur GET/HEAD)

GRUND = {200: "OK", 206: "Partial Content", 400: "Bad Request", 404: "Not Found", 405: "Method Not Allowed", 409: "Conflict",
         416: "Range Not Satisfiable", 429: "Too Many Requests", 500: "Internal Server Error", 503: "Service Unavailable"}
WEG = re.compile(r"^/v1/kanaele/([cg][0-9]{1,19})/(beitraege|beitrag|vorschau|datei)(?:/([0-9]{1,10}))?$")


class Schlange:
    """Höchstens „frei“ gleichzeitig; weitere warten kurz. Zu viele Wartende oder zu lange → 429."""

    def __init__(self, frei, wartende=30, sekunden=8):
        self.plaetze = asyncio.Semaphore(frei)
        self.wartende, self.hoechstens, self.sekunden = 0, wartende, sekunden

    async def __aenter__(self):
        if self.plaetze.locked():
            if self.wartende >= self.hoechstens:
                raise Fehler(429, "zuviel", 5)
            self.wartende += 1
            try:
                await asyncio.wait_for(self.plaetze.acquire(), self.sekunden)
            except asyncio.TimeoutError:
                raise Fehler(429, "zuviel", 5)
            finally:
                self.wartende -= 1
        else:
            await self.plaetze.acquire()

    async def __aexit__(self, *_a):
        self.plaetze.release()


class Server:
    def __init__(self, dienst, gleichzeitig=12, stroeme=8, wartende=30, warten=8):
        self.dienst = dienst
        self.kurz = Schlange(gleichzeitig, wartende, warten)   # Listen, Angaben, Vorschauen
        self.lang = Schlange(stroeme, wartende, warten)        # Dateien (laufen lange – nehmen den Vorschauen keinen Platz)

    @staticmethod
    def _kopf(w, status, kopf, laenge):
        z = ["HTTP/1.1 %d %s" % (status, GRUND.get(status, "OK")), "Connection: close", "Content-Length: %d" % laenge] + ["%s: %s" % kv for kv in kopf.items()]
        w.write(("\r\n".join(z) + "\r\n\r\n").encode("ascii"))

    def _json(self, w, status, daten, kopf_nur=False):
        roh = json.dumps(daten, ensure_ascii=False).encode("utf-8", "replace")
        self._kopf(w, status, {"Content-Type": "application/json"}, len(roh))
        if not kopf_nur:
            w.write(roh)

    async def bedienen(self, r, w):
        gesendet = [False]
        try:
            roh = await asyncio.wait_for(r.readuntil(b"\r\n\r\n"), 10)
            zeilen = roh.decode("latin-1").split("\r\n")
            methode, ziel, _ = zeilen[0].split(" ", 2)
            if methode not in ("GET", "HEAD"):
                return self._json(w, 405, {"fehler": "methode"})
            kopf = {k.strip().lower(): v.strip() for k, _s, v in (z.partition(":") for z in zeilen[1:] if z)}
            if self._sofort(ziel):   # braucht Telegram nicht: nie anstellen
                await self._weg(w, methode, ziel, kopf, gesendet)
                return
            self.dienst.grenzen.stoerung()
            async with (self.lang if "/datei/" in ziel.split("?", 1)[0] else self.kurz):
                await self._weg(w, methode, ziel, kopf, gesendet)
        except Fehler as e:
            if not gesendet[0]:
                self._json(w, e.status, {"fehler": e.code, "sekunden": e.sekunden})
        except Exception:   # nichts protokollieren
            if not gesendet[0]:
                try:
                    self._json(w, 400, {"fehler": "anfrage"})
                except Exception:
                    pass
        finally:
            try:
                await w.drain()
                w.close()
            except Exception:
                pass

    def _sofort(self, ziel):
        """Stand, Kanalliste, gemerkte Angaben und Vorschaubilder kommen aus dem Arbeitsspeicher."""
        u = urlsplit(ziel)
        if u.path in ("/v1/status", "/v1/kanaele"):
            return True
        m = WEG.match(u.path)
        if not m or m.group(3) is None:
            return False
        da = self.dienst.gemerkt(m.group(1), int(m.group(3)))
        if not da or parse_qs(u.query).get("frisch") == ["1"]:
            return False
        return m.group(2) == "beitrag" or (m.group(2) == "vorschau" and (m.group(1), int(m.group(3)), da[2]["obj"].id) in self.dienst.vorschauen)

    async def _weg(self, w, methode, ziel, kopf, gesendet):
        u = urlsplit(ziel)
        q = {k: v[0] for k, v in parse_qs(u.query).items()}
        umfang = q.get("umfang", "")
        d = self.dienst
        nur_kopf = methode == "HEAD"
        if u.path == "/v1/status":
            warte = max(0, int(d.grenzen.warten_bis - d.grenzen.uhr()))
            return self._json(w, 200, {"angemeldet": d.angemeldet, "warte": warte, "kanaele": len(d.auswahl())}, nur_kopf)
        if umfang not in ("sfw", "all"):
            raise Fehler(404, "nichts")
        if u.path == "/v1/kanaele":
            return self._json(w, 200, {"angemeldet": d.angemeldet, "kanaele": d.kanaele(umfang)}, nur_kopf)
        m = WEG.match(u.path)
        if not m or (m.group(2) == "beitraege") != (m.group(3) is None):
            raise Fehler(404, "nichts")
        schluessel, was, nr = m.group(1), m.group(2), int(m.group(3) or 0)
        if was == "beitraege":
            vor = q.get("vor", "0")
            anzahl = q.get("anzahl", "40")
            vor = int(vor) if re.match(r"^[0-9]{1,10}$", vor) else 0
            anzahl = int(anzahl) if re.match(r"^[0-9]{1,3}$", anzahl) else 40
            return self._json(w, 200, await d.seite(schluessel, umfang, vor, anzahl), nur_kopf)
        if was == "beitrag":
            frisch = q.get("frisch") == "1"   # bei Telegram neu nachsehen (vor dem Speichern/Senden); die Antwort bestätigt es
            info, _x = await d.eins(schluessel, umfang, nr, frisch=frisch)
            return self._json(w, 200, dict(info, frisch=True) if frisch else info, nur_kopf)
        if was == "vorschau":
            daten = await d.vorschau(schluessel, umfang, nr)
            self._kopf(w, 200, {"Content-Type": "image/jpeg"}, len(daten))
            if not nur_kopf:
                w.write(daten)
            return
        await self._datei(w, schluessel, umfang, nr, kopf, nur_kopf, gesendet, q.get("holen") == "1")

    async def _datei(self, w, schluessel, umfang, nr, kopf, nur_kopf, gesendet, holen=False):
        d = self.dienst
        _info, x = await d.eins(schluessel, umfang, nr)
        b = bereich(kopf.get("range"), x["size"])
        if b is None:
            self._kopf(w, 416, {"Content-Range": "bytes */%d" % x["size"]}, 0)
            return
        von, bis, teil = b
        h = {"Content-Type": x["mime"], "Accept-Ranges": "bytes"}
        if teil:
            h["Content-Range"] = "bytes %d-%d/%d" % (von, bis, x["size"])
        laenge = bis - von + 1
        if nur_kopf:
            self._kopf(w, 206 if teil else 200, h, laenge)
            return
        strom = d.stuecke(x, von, laenge, holen)
        try:
            try:
                erstes = await strom.__anext__()
            except Fehler as e:
                if e.code != "veraltet":
                    raise
                await strom.aclose()   # Datei-Verweis abgelaufen: Nachricht neu holen, einmal wiederholen
                x = await d.auffrischen(schluessel, umfang, nr, x)
                strom = d.stuecke(x, von, laenge, holen)
                erstes = await strom.__anext__()
            except StopAsyncIteration:
                raise Fehler(503, "netz")
            self._kopf(w, 206 if teil else 200, h, laenge)
            gesendet[0] = True
            w.write(erstes)
            await w.drain()
            async for stueck in strom:
                d.kanal(schluessel, umfang)   # abgewählt oder umgestuft: sofort Schluss
                w.write(stueck)
                await w.drain()   # Leser weg → Ausnahme → Abruf endet
        finally:
            await strom.aclose()
