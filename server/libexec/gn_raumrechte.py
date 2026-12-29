# SPDX-License-Identifier: AGPL-3.0-only
"""💬 GhostChat: Räume/Spaces anlegen nur mit dem Recht chat.create (Besitzerin, 2026-12-14) – Synapse-Modul, eigene Umsetzung für GhostNode.

Gelesen (nichts übernommen) im Synapse-Quelltext v1.166.0 (gepinnt in server/module/71-matrix.sh, MX_IMAGE; github.com/element-hq/synapse,
Tag v1.166.0, AGPL-3.0-only), Stand 2026-12-18:
  - docs/modules/spam_checker_callbacks.md und synapse/module_api/callbacks/spamchecker_callbacks.py: Rückrufe user_may_create_room
    (ab v1.132 mit room_config), user_may_invite(inviter, invitee, room_id), user_may_send_3pid_invite(inviter, medium, address, room_id),
    user_may_publish_room(user_id, room_id), check_event_for_spam(event) – Rückgabe NOT_SPAM / Codes / (Codes, dict), bei
    check_event_for_spam auch ein Text (wird als 403-Meldung gezeigt). Eine Ausnahme aus dem Rückruf wird NICHT abgefangen und geht als
    Fehler an das Programm (so kommt der deutsche Text an).
  - synapse/handlers/room.py: Server-Admins prüft Synapse beim Anlegen nicht; ein Raum-Upgrade ruft user_may_create_room auf; „initial_state“
    beim Anlegen wird gebündelt gespeichert OHNE check_event_for_spam (daher prüft _ist_direkt die Startzustände selbst); trusted_private_chat
    macht ab Raumversion 12 (MSC4289) die Eingeladenen zu „additional_creators“; Einladungen beim Anlegen laufen über user_may_invite.
  - synapse/handlers/room_member.py: user_may_invite wird für Server-Admins NICHT aufgerufen (is_server_admin), sonst für jede Einladung.
  - synapse/handlers/message.py: check_event_for_spam läuft für jedes lokale Nicht-Mitglieds-Ereignis – auch für Server-Admins.
  - synapse/handlers/directory.py: user_may_publish_room läuft in edit_published_room_list für JEDEN Nutzer (auch Admins).
  - synapse/module_api/__init__.py: get_room_state(room_id, event_filter) (seit v1.47, Schlüssel (Typ, state_key) → Ereignis mit
    .type/.sender/.content) und is_user_admin(user_id) (seit v1.39).
  - synapse/events/__init__.py: is_creator() – Ersteller = sender des m.room.create plus content.additional_creators (MSC4289).

Gruppe „bots“ (Matrix-Konto von GhostBot, „ghostnode bot raeume an|aus“) – gelesen im Quelltext v1.167.1 (gepinnter Stand):
  - handlers/room.py create_room: user_may_create_room bekommt den ganzen /createRoom-Körper (Server-Admins: gar nicht – darum gibt das Root-Script
    das Recht nie an ein Admin-Konto). _send_events_for_new_room: create → Beitritt des Erstellers (noch ohne join_rules; event_auth.py wertet das
    als „invite“) → alle übrigen Zustände als EIN Paket. Steht m.room.join_rules in initial_state, wird die Vorgabe des Presets (public_chat =
    „public“) gar nicht erst erzeugt – es gibt also nie einen offenen Raum. initial_state: je (Typ, state_key) gilt der LETZTE Eintrag (darum hier
    keine Doppelten) und läuft nie durch check_event_for_spam (darum hier eine Erlaubt-Liste über den ganzen Körper).
  - public_chat ist nötig: private_chat verschlüsselt der Server von selbst (encryption_enabled_by_default_for_room_type).
  - handlers/room.py upgrade_room: ruft user_may_create_room ohne „preset“ auf → für den Bot abgelehnt.
  - handlers/message.py: jeder spätere Zustand (auch PUT /state und verzögerte Ereignisse) läuft durch check_event_for_spam.
  Recht: nur private, nicht föderierte Räume/Spaces mit join_rules „invite“; kein Alias, kein Raumverzeichnis, keine Widgets, keine
  additional_creators, keine 3pid-Einladungen. Der Bot ändert nirgends etwas in Richtung offen (join_rules, history_visibility world_readable,
  guest_access). „Bot-Raum“ (Ersteller ist ein Bot-Konto, m.federate false, keine weiteren Ersteller) ist kein „kleiner Raum“, bleibt aber für
  alle außer „immer“/„muster“/Server-Admins geschlossen. Nach „aus“ (bots_frueher) legt das Konto nichts mehr an und lädt dort wie vorher
  höchstens bis 2 Personen ein; seine alten Räume bleiben für Menschen nutzbar und weiterhin nicht öffnenbar.

Vom Root-Script (server/module/71-matrix.sh, mx_files) nach /data/gnmod/gn_raumrechte.py geschrieben (root, 0644 – Synapse liest nur) und in
homeserver.yaml als „modules“ eingetragen. Konfiguration:
    liste:   Datei mit der Erlaubt-Liste {"v": 1, "zeit": <Unix-Zeit>, "erlaubt": ["@name:domain", …]} – schreibt der Zugangs-Abgleich alle 5 min
    immer:   Matrix-IDs, die IMMER dürfen (gnsystem, Brücken-Bots)
    muster:  reguläre Ausdrücke für Konten, die immer dürfen (Namensräume der Brücken-Geister)
    bots:    (optional) Matrix-IDs mit dem eng begrenzten Bot-Recht (oben); bots_frueher: Konten, denen es wieder genommen wurde
    max_alter: Sekunden, nach denen eine nicht erneuerte Liste nicht mehr gilt (Standard 3600)
    widgets: (optional) 🧩 Widgets im Raum (Zustand im.vector.modular.widgets / m.widget) nur mit dieser Adress-Vorsilbe, z. B.
             "https://<domain>/ghostext.php?v=w&" (GhostExtensions); "" = gar keine Widgets; fehlt = keine Prüfung (Scalar). Entfernen
             (leerer Inhalt) geht immer; „immer“/„muster“ und Server-Admins sind ausgenommen. Grund: mit eingeschalteten Widgets könnten
             Moderatorinnen sonst per /addwidget beliebige fremde Seiten einbetten, und Elements Jitsi-Knopf legte ein Widget an, das ins Leere geht.
Regeln (fail closed):
  - Liste fehlt, ist unlesbar, ungültig oder zu alt → nur „immer“/„muster“ (und Server-Admins) gelten als berechtigt.
  - Direktnachrichten (is_direct, höchstens eine eingeladene Person, nicht öffentlich, kein Alias, kein Space, keine gefährlichen
    Startzustände) gehen für alle.
  - Alles andere (Räume, Spaces, Raum-Upgrades) nur mit Eintrag in der Liste.
  - „Kleiner Raum“: Raum, bei dem nicht ALLE Ersteller (sender von m.room.create + additional_creators) berechtigt sind. Er bleibt eine
    Direktnachricht: höchstens 2 Personen (beigetreten + eingeladen), join_rules nur „invite“, kein kanonischer Alias, keine
    Space-Verknüpfung (m.space.child/m.space.parent), nicht ins Raumverzeichnis. Sonst könnte eine DM nachträglich zum Gruppenraum werden.
    Ausgenommen sind Handelnde aus „immer“/„muster“ und Server-Admins.
  - Kann der Raumzustand nicht gelesen werden, wird abgelehnt (fail closed). Ein Fehler der Liste trifft normale DMs nicht: bis 2 Personen
    ist eine Einladung immer erlaubt.
Die Meldung an das Programm ist deutsch und verständlich (403, M_FORBIDDEN).
"""
import json
import logging
import os
import re
import time
from collections.abc import Mapping

from synapse.module_api import NOT_SPAM
from synapse.module_api.errors import Codes, ConfigError, SynapseError

log = logging.getLogger(__name__)

HINWEIS = "Räume erstellen ist für dein Konto nicht freigeschaltet. Direktnachrichten gehen weiterhin – frag ein Team-Mitglied, wenn du einen Raum brauchst."
HINWEIS_WIDGET = "Widgets gehen hier nur über GhostExtensions (Raum-Info → Erweiterungen) – fremde Seiten und Jitsi-Gruppenanrufe gibt es in GhostChat nicht."
WIDGET_TYPEN = ("im.vector.modular.widgets", "m.widget")
HINWEIS_DM = "Diese Unterhaltung ist eine Direktnachricht (höchstens 2 Personen, nicht öffentlich, kein Space). Für eine Gruppe braucht es einen Raum – frag ein Team-Mitglied."
MXID = re.compile(r"^@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,255}$")
MAX_PERSONEN = 2
HINWEIS_BOT = "Der Bot darf nur private Räume und Spaces anlegen, die allein per Einladung zugänglich sind."
HINWEIS_BOT_ZU = "Dieser Raum wurde von GhostBot angelegt und bleibt geschlossen (nur Einladung, kein Alias, kein Raumverzeichnis, keine Gäste)."
# Zustände, die einen Raum nach außen öffnen können (Gruppe „bots“ und Bot-Räume)
OFFEN_TYPEN = ("m.room.join_rules", "m.room.history_visibility", "m.room.guest_access", "m.room.canonical_alias", "m.room.aliases",
               "m.room.third_party_invite")
VERLAUF_ZU = ("shared", "invited", "joined")
BOT_SCHLUESSEL = frozenset(("preset", "visibility", "name", "topic", "initial_state", "creation_content", "power_level_content_override", "invite"))
# Zustände, die aus einer Direktnachricht einen offenen/verknüpften Raum machen
SPACE_TYPEN = ("m.space.child", "m.space.parent")


def _map(x):
    """Inhalt eines Ereignisses: in Synapse ein eingefrorenes JsonMapping (kein dict, Listen als Tupel) – sonst leer."""
    return x if isinstance(x, Mapping) else {}


def _zustand_gefaehrlich(typ, content):
    """True, wenn dieser Zustand in einem „kleinen Raum“ (DM) nicht erlaubt ist."""
    content = _map(content)
    if typ == "m.room.join_rules":
        return content.get("join_rule") != "invite"
    if typ in ("m.room.canonical_alias", "m.room.aliases", "m.room.third_party_invite") or typ in SPACE_TYPEN:
        return True
    if typ == "m.room.create":
        return content.get("type") is not None
    return False


def _ist_direkt(cfg):
    """Direktnachricht im Sinne der Erlaubnis: is_direct, höchstens eine Einladung, privat, kein Alias, kein Space, keine gefährlichen Startzustände."""
    if not isinstance(cfg, dict) or cfg.get("is_direct") is not True:
        return False
    inv = cfg.get("invite") or []
    inv3 = cfg.get("invite_3pid") or []
    if not isinstance(inv, list) or not isinstance(inv3, list) or len(inv) + len(inv3) > 1:
        return False
    if cfg.get("visibility", "private") != "private" or cfg.get("room_alias_name"):
        return False
    cc = cfg.get("creation_content") or {}
    if not isinstance(cc, dict) or cc.get("type") is not None:
        return False
    # initial_state speichert Synapse beim Anlegen ohne check_event_for_spam – hier selbst prüfen
    st = cfg.get("initial_state") or []
    if not isinstance(st, list):
        return False
    for s in st:
        if not isinstance(s, dict) or _zustand_gefaehrlich(s.get("type"), s.get("content")):
            return False
    return cfg.get("preset", "trusted_private_chat") in ("private_chat", "trusted_private_chat")


def _oeffnet(typ, content):
    """True, wenn dieser Zustand aus OFFEN_TYPEN den Raum nach außen öffnet (im Zweifel ja). Entfernen eines Alias (leer) öffnet nichts."""
    content = _map(content)
    if typ == "m.room.join_rules":
        return content.get("join_rule") != "invite"
    if typ == "m.room.history_visibility":
        return content.get("history_visibility") not in VERLAUF_ZU
    if typ == "m.room.guest_access":
        return content.get("guest_access") != "forbidden"
    return len(content) > 0


def _bot_anfrage_ok(cfg):
    """Gruppe „bots“: /createRoom nur in genau dieser Form (Erlaubt-Liste – jeder unbekannte Schlüssel/Zustand → nein)."""
    if not isinstance(cfg, dict) or not set(cfg) <= BOT_SCHLUESSEL:
        return False
    if cfg.get("preset") != "public_chat" or cfg.get("visibility") != "private" or cfg.get("invite", []) != []:
        return False
    if not all(isinstance(cfg.get(k, ""), str) for k in ("name", "topic")):
        return False
    cc = cfg.get("creation_content")
    if not isinstance(cc, dict) or not set(cc) <= {"m.federate", "type"} or cc.get("m.federate") is not False:
        return False
    if "type" in cc and cc["type"] != "m.space":
        return False
    pl = cfg.get("power_level_content_override", {})
    if not isinstance(pl, dict) or not set(pl) <= {"invite", "events_default"} or not all(type(v) is int and 0 <= v <= 100 for v in pl.values()):
        return False
    if pl.get("invite", 50) < 50:
        return False
    st = cfg.get("initial_state")
    if not isinstance(st, list):
        return False
    gesehen = set()
    for s in st:
        if not isinstance(s, dict) or not set(s) <= {"type", "state_key", "content"} or s.get("state_key", "") != "":
            return False
        typ, content = s.get("type"), s.get("content")
        if typ not in ("m.room.join_rules", "m.room.history_visibility", "m.room.guest_access") or typ in gesehen:
            return False
        if not isinstance(content, dict) or len(content) != 1 or _oeffnet(typ, content):
            return False
        gesehen.add(typ)
    return "m.room.join_rules" in gesehen


class GnRaumrechte:
    def __init__(self, config, api):
        self._cfg = config
        self._api = api
        self._cache = (None, frozenset(), 0)   # (Kennzeichen der Datei, Erlaubt-Liste, Zeit der Liste)
        api.register_spam_checker_callbacks(
            user_may_create_room=self.user_may_create_room,
            user_may_invite=self.user_may_invite,
            user_may_send_3pid_invite=self.user_may_send_3pid_invite,
            user_may_publish_room=self.user_may_publish_room,
            check_event_for_spam=self.check_event_for_spam,
            user_may_create_room_alias=self.user_may_create_room_alias,
        )

    @staticmethod
    def parse_config(config):
        if not isinstance(config, dict):
            raise ConfigError("gn_raumrechte: Konfiguration fehlt")
        liste = config.get("liste")
        if not isinstance(liste, str) or not liste.startswith("/"):
            raise ConfigError("gn_raumrechte: „liste“ muss ein absoluter Pfad sein")
        immer = [x for x in (config.get("immer") or []) if isinstance(x, str) and MXID.match(x)]
        muster = []
        for m in config.get("muster") or []:
            if not isinstance(m, str) or not m.startswith("^") or not m.endswith("$") or len(m) > 300:
                raise ConfigError("gn_raumrechte: Muster muss mit ^ beginnen und mit $ enden")
            muster.append(re.compile(m))
        alter = config.get("max_alter", 3600)
        if not isinstance(alter, int) or not 60 <= alter <= 86400:
            raise ConfigError("gn_raumrechte: max_alter 60…86400 Sekunden")
        widgets = config.get("widgets")
        if widgets is not None and (not isinstance(widgets, str) or len(widgets) > 300
                                    or (widgets != "" and not re.match(r"^https://[a-z0-9.-]+/[^\s]*$", widgets))):
            raise ConfigError("gn_raumrechte: „widgets“ muss leer oder eine https-Adress-Vorsilbe sein")
        gruppen = {}
        for name in ("bots", "bots_frueher"):
            ids = config.get(name, [])
            if not isinstance(ids, list) or not all(isinstance(x, str) and MXID.match(x) for x in ids):
                raise ConfigError("gn_raumrechte: „%s“ muss eine Liste von Matrix-IDs sein" % name)
            gruppen[name] = frozenset(ids)
        return {"liste": liste, "immer": frozenset(immer), "muster": tuple(muster), "max_alter": alter, "widgets": widgets,
                "bots": gruppen["bots"], "bots_frueher": gruppen["bots_frueher"] - gruppen["bots"]}

    def _erlaubt(self):
        """Erlaubt-Liste aus der Datei (gemerkt, solange sie sich nicht ändert); jeder Fehler → leer (fail closed)."""
        try:
            st = os.stat(self._cfg["liste"])
            key = (st.st_mtime_ns, st.st_size, st.st_ino)
            if self._cache[0] != key:
                if st.st_size > 4 * 1024 * 1024:
                    raise ValueError("zu groß")
                with open(self._cfg["liste"], encoding="utf-8") as f:
                    j = json.load(f)
                if not isinstance(j, dict) or j.get("v") != 1 or not isinstance(j.get("erlaubt"), list) or not isinstance(j.get("zeit"), int):
                    raise ValueError("Format")
                ids = frozenset(x for x in j["erlaubt"] if isinstance(x, str) and MXID.match(x))
                self._cache = (key, ids, j["zeit"])
            if time.time() - self._cache[2] > self._cfg["max_alter"]:
                return frozenset()
            return self._cache[1]
        except Exception:   # Datei fehlt/unlesbar/ungültig → niemand außer „immer“/„muster“
            self._cache = (None, frozenset(), 0)
            return frozenset()

    def _immer(self, user_id):
        return isinstance(user_id, str) and (user_id in self._cfg["immer"] or any(m.match(user_id) for m in self._cfg["muster"]))

    def _bot(self, user_id):
        return user_id in self._cfg["bots"]

    def _bot_ersteller(self, ev):
        """True, wenn das m.room.create-Ereignis zu einem Bot-Raum gehört (Bot-Konto, nicht föderiert, keine weiteren Ersteller)."""
        content = _map(ev.content)
        return (ev.sender in self._cfg["bots"] or ev.sender in self._cfg["bots_frueher"]) \
            and content.get("m.federate") is False and not content.get("additional_creators")

    async def _bot_raum(self, room_id):
        """Bot-Raum? Fehler werfen (der Aufrufer lehnt dann ab). Ohne Gruppe „bots“ kein Datenbankzugriff."""
        if not (self._cfg["bots"] or self._cfg["bots_frueher"]):
            return False
        st = await self._api.get_room_state(room_id, [("m.room.create", "")])
        ev = st.get(("m.room.create", "")) if isinstance(st, dict) else None
        return ev is not None and self._bot_ersteller(ev)

    def darf(self, user_id, cfg=None):
        if self._immer(user_id):
            return True
        if _ist_direkt(cfg):
            return True
        return user_id in self._erlaubt()

    async def _admin(self, user_id):
        """Server-Admin (Synapse-Datenbank)? Fehler → nein (fail closed)."""
        try:
            return bool(await self._api.is_user_admin(user_id))
        except Exception:
            log.warning("gn_raumrechte: Admin-Prüfung für %s fehlgeschlagen", user_id)
            return False

    async def _ausgenommen(self, user_id):
        """Handelnde, die in kleinen Räumen alles dürfen: immer/muster (gnsystem, Brücken) und Server-Admins."""
        return self._immer(user_id) or await self._admin(user_id)

    async def _berechtigt(self, user_id):
        return self._immer(user_id) or user_id in self._erlaubt() or await self._admin(user_id)

    async def _klein(self, room_id, wer=None):
        """True, wenn der Raum ein „kleiner Raum“ ist (mindestens ein Ersteller nicht berechtigt). Fehler/kein create → True (fail closed)."""
        st = await self._api.get_room_state(room_id, [("m.room.create", "")])
        ev = st.get(("m.room.create", "")) if isinstance(st, dict) else None
        if ev is None:
            return True
        # Bot-Raum: kein „kleiner Raum“ – außer für ein Konto, dem das Bot-Recht genommen wurde (dafür gilt wieder die alte Regel)
        if wer not in self._cfg["bots_frueher"] and self._bot_ersteller(ev):
            return False
        weitere = _map(ev.content).get("additional_creators") or []
        ersteller = [ev.sender] + (list(weitere) if isinstance(weitere, (list, tuple)) else [None])
        for uid in ersteller:   # alle Ersteller müssen berechtigt sein – sonst würde eine DM an eine berechtigte Person reichen
            if not isinstance(uid, str) or not await self._berechtigt(uid):
                return True
        return False

    async def _personen(self, room_id):
        """Matrix-IDs mit membership join oder invite."""
        st = await self._api.get_room_state(room_id, [("m.room.member", None)])
        out = set()
        for (typ, sk), ev in (st or {}).items():
            if typ == "m.room.member" and _map(ev.content).get("membership") in ("join", "invite"):
                out.add(sk)
        return out

    async def user_may_create_room(self, user_id, room_config=None):
        if self._bot(user_id):   # enger als jede andere Regel (auch wenn das Konto zusätzlich auf der Liste stünde)
            if _bot_anfrage_ok(room_config):
                return NOT_SPAM
            raise SynapseError(403, HINWEIS_BOT, Codes.FORBIDDEN)
        if self.darf(user_id, room_config):
            return NOT_SPAM
        # Ausnahme statt (Codes, dict): nur so kommt der deutsche Text beim Programm an (Synapse fängt sie hier nicht ab – siehe oben)
        raise SynapseError(403, HINWEIS, Codes.FORBIDDEN)

    async def _einladung_ok(self, inviter, room_id, neu):
        if self._immer(inviter):
            return True
        try:
            if not await self._klein(room_id, inviter):
                return True
            p = await self._personen(room_id)
        except Exception:
            log.warning("gn_raumrechte: Raumzustand von %s nicht lesbar – Einladung abgelehnt", room_id)
            return False
        return len(p | {neu}) <= MAX_PERSONEN

    async def user_may_invite(self, inviter, invitee, room_id):
        if await self._einladung_ok(inviter, room_id, invitee):
            return NOT_SPAM
        raise SynapseError(403, HINWEIS_DM, Codes.FORBIDDEN)

    async def user_may_send_3pid_invite(self, inviter, medium, address, room_id):
        if self._bot(inviter):
            raise SynapseError(403, HINWEIS_BOT_ZU, Codes.FORBIDDEN)
        if await self._einladung_ok(inviter, room_id, ("3pid", medium, address)):
            return NOT_SPAM
        raise SynapseError(403, HINWEIS_DM, Codes.FORBIDDEN)

    async def user_may_create_room_alias(self, user_id, room_alias):
        if self._bot(user_id):
            raise SynapseError(403, HINWEIS_BOT_ZU, Codes.FORBIDDEN)
        return NOT_SPAM

    async def user_may_publish_room(self, user_id, room_id):
        if self._bot(user_id):
            raise SynapseError(403, HINWEIS_BOT_ZU, Codes.FORBIDDEN)
        if await self._ausgenommen(user_id):
            return NOT_SPAM
        try:
            bot_raum = await self._bot_raum(room_id)
        except Exception:
            bot_raum = True
        if bot_raum:
            raise SynapseError(403, HINWEIS_BOT_ZU, Codes.FORBIDDEN)
        try:
            klein = await self._klein(room_id)
        except Exception:
            log.warning("gn_raumrechte: Raumzustand von %s nicht lesbar – Veröffentlichung abgelehnt", room_id)
            klein = True
        if not klein:
            return NOT_SPAM
        raise SynapseError(403, HINWEIS_DM, Codes.FORBIDDEN)

    async def _widget_ok(self, event):
        """🧩 Widget-Zustand erlaubt? Entfernen immer; sonst nur mit der Vorsilbe aus „widgets“ (oder ausgenommene Konten). Fehler → nein."""
        pre = self._cfg.get("widgets")
        if pre is None:
            return True
        content = _map(event.content)
        if not content:
            return True
        url = content.get("url")
        if pre and isinstance(url, str) and url.startswith(pre) and not any(c in url for c in "\r\n"):
            return True
        return await self._ausgenommen(event.sender)

    async def _bot_sperre(self, event):
        """Gruppe „bots“: Meldung, wenn dieser Zustand abzulehnen ist, sonst None (dann gelten die übrigen Regeln). Fehler → ablehnen."""
        if not (self._cfg["bots"] or self._cfg["bots_frueher"]):
            return None
        try:
            typ = event.type
            if not event.is_state():
                return None
            if typ in WIDGET_TYPEN:
                return HINWEIS_BOT_ZU if self._bot(event.sender) and _map(event.content) else None
            if typ not in OFFEN_TYPEN or not _oeffnet(typ, event.content):
                return None
            if self._bot(event.sender):
                return HINWEIS_BOT_ZU
            if await self._ausgenommen(event.sender) or not await self._bot_raum(event.room_id):
                return None
        except Exception:
            log.warning("gn_raumrechte: Prüfung eines %s-Ereignisses (Bot-Regel) fehlgeschlagen – abgelehnt", getattr(event, "type", "?"))
        return HINWEIS_BOT_ZU

    async def check_event_for_spam(self, event):
        """Nur Zustände, die eine DM öffnen/verknüpfen würden, und Widgets – alle anderen Ereignisse sofort durch (kein Datenbankzugriff)."""
        meldung = await self._bot_sperre(event)
        if meldung:
            return meldung
        try:
            typ = event.type
            if typ in WIDGET_TYPEN and event.is_state():
                return NOT_SPAM if await self._widget_ok(event) else HINWEIS_WIDGET
        except Exception:
            log.warning("gn_raumrechte: Prüfung eines Widget-Zustands fehlgeschlagen – abgelehnt")
            return HINWEIS_WIDGET
        try:
            typ = event.type
            if typ not in ("m.room.join_rules", "m.room.canonical_alias", "m.room.aliases", "m.room.third_party_invite", "m.room.create") \
                    and typ not in SPACE_TYPEN:
                return NOT_SPAM
            if not event.is_state():
                return NOT_SPAM
            if not _zustand_gefaehrlich(typ, event.content):
                return NOT_SPAM
            if await self._ausgenommen(event.sender):
                return NOT_SPAM
            if typ == "m.room.create":   # neuer Space: Raum gibt es noch nicht – es zählt, wer ihn anlegt
                if self._bot(event.sender):
                    return NOT_SPAM if _map(event.content).get("type") == "m.space" else HINWEIS
                return NOT_SPAM if event.sender in self._erlaubt() else HINWEIS
            if not await self._klein(event.room_id, event.sender):
                return NOT_SPAM
        except Exception:
            log.warning("gn_raumrechte: Prüfung eines %s-Ereignisses fehlgeschlagen – abgelehnt", getattr(event, "type", "?"))
        # Text statt Codes: Synapse zeigt ihn als 403-Meldung (spamchecker_callbacks.py / handlers/message.py)
        return HINWEIS_DM
