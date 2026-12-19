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

Vom Root-Script (server/module/71-matrix.sh, mx_files) nach /data/gnmod/gn_raumrechte.py geschrieben (root, 0644 – Synapse liest nur) und in
homeserver.yaml als „modules“ eingetragen. Konfiguration:
    liste:   Datei mit der Erlaubt-Liste {"v": 1, "zeit": <Unix-Zeit>, "erlaubt": ["@name:domain", …]} – schreibt der Zugangs-Abgleich alle 5 min
    immer:   Matrix-IDs, die IMMER dürfen (gnsystem, Brücken-Bots)
    muster:  reguläre Ausdrücke für Konten, die immer dürfen (Namensräume der Brücken-Geister)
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
        return {"liste": liste, "immer": frozenset(immer), "muster": tuple(muster), "max_alter": alter, "widgets": widgets}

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

    async def _klein(self, room_id):
        """True, wenn der Raum ein „kleiner Raum“ ist (mindestens ein Ersteller nicht berechtigt). Fehler/kein create → True (fail closed)."""
        st = await self._api.get_room_state(room_id, [("m.room.create", "")])
        ev = st.get(("m.room.create", "")) if isinstance(st, dict) else None
        if ev is None:
            return True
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
        if self.darf(user_id, room_config):
            return NOT_SPAM
        # Ausnahme statt (Codes, dict): nur so kommt der deutsche Text beim Programm an (Synapse fängt sie hier nicht ab – siehe oben)
        raise SynapseError(403, HINWEIS, Codes.FORBIDDEN)

    async def _einladung_ok(self, inviter, room_id, neu):
        if self._immer(inviter):
            return True
        try:
            if not await self._klein(room_id):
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
        if await self._einladung_ok(inviter, room_id, ("3pid", medium, address)):
            return NOT_SPAM
        raise SynapseError(403, HINWEIS_DM, Codes.FORBIDDEN)

    async def user_may_publish_room(self, user_id, room_id):
        if await self._ausgenommen(user_id):
            return NOT_SPAM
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

    async def check_event_for_spam(self, event):
        """Nur Zustände, die eine DM öffnen/verknüpfen würden, und Widgets – alle anderen Ereignisse sofort durch (kein Datenbankzugriff)."""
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
                return NOT_SPAM if event.sender in self._erlaubt() else HINWEIS
            if not await self._klein(event.room_id):
                return NOT_SPAM
        except Exception:
            log.warning("gn_raumrechte: Prüfung eines %s-Ereignisses fehlgeschlagen – abgelehnt", getattr(event, "type", "?"))
        # Text statt Codes: Synapse zeigt ihn als 403-Meldung (spamchecker_callbacks.py / handlers/message.py)
        return HINWEIS_DM
