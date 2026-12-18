# SPDX-License-Identifier: AGPL-3.0-only
"""💬 GhostChat: Räume/Spaces anlegen nur mit dem Recht chat.create (Besitzerin, 2026-12-14) – Synapse-Modul, eigene Umsetzung für GhostNode.

Gelesen (nichts übernommen): Synapse v1.167 docs/modules/spam_checker_callbacks.md („user_may_create_room“, ab v1.132 mit room_config),
synapse/module_api/callbacks/spamchecker_callbacks.py (Rückgabe NOT_SPAM / Codes / (Codes, dict); eine Ausnahme aus dem Rückruf wird NICHT
abgefangen und geht als Fehler an das Programm) und synapse/handlers/room.py (Server-Admins prüft Synapse beim Anlegen nicht; ein Raum-Upgrade
ruft denselben Rückruf auf).

Vom Root-Script (server/module/71-matrix.sh, mx_files) nach /data/gnmod/gn_raumrechte.py geschrieben (root, 0644 – Synapse liest nur) und in
homeserver.yaml als „modules“ eingetragen. Konfiguration:
    liste:   Datei mit der Erlaubt-Liste {"v": 1, "zeit": <Unix-Zeit>, "erlaubt": ["@name:domain", …]} – schreibt der Zugangs-Abgleich alle 5 min
    immer:   Matrix-IDs, die IMMER dürfen (gnsystem, Brücken-Bots)
    muster:  reguläre Ausdrücke für Konten, die immer dürfen (Namensräume der Brücken-Geister)
    max_alter: Sekunden, nach denen eine nicht erneuerte Liste nicht mehr gilt (Standard 3600)
Regeln (fail closed):
  - Liste fehlt, ist unlesbar, ungültig oder zu alt → nur „immer“/„muster“ dürfen anlegen.
  - Direktnachrichten (is_direct, höchstens eine eingeladene Person, nicht öffentlich, kein Alias, kein Space) gehen für alle.
  - Alles andere (Räume, Spaces, Raum-Upgrades) nur mit Eintrag in der Liste.
Die Meldung an das Programm ist deutsch und verständlich (403, M_FORBIDDEN).
"""
import json
import os
import re
import time

from synapse.module_api import NOT_SPAM
from synapse.module_api.errors import Codes, ConfigError, SynapseError

HINWEIS = "Räume erstellen ist für dein Konto nicht freigeschaltet. Direktnachrichten gehen weiterhin – frag ein Team-Mitglied, wenn du einen Raum brauchst."
MXID = re.compile(r"^@[a-z0-9._=/+-]{1,255}:[a-z0-9.-]{1,255}$")


def _ist_direkt(cfg):
    """Direktnachricht im Sinne der Erlaubnis: is_direct, höchstens eine Einladung, privat, kein Alias, kein Space."""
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
    return cfg.get("preset", "trusted_private_chat") in ("private_chat", "trusted_private_chat")


class GnRaumrechte:
    def __init__(self, config, api):
        self._cfg = config
        self._cache = (None, frozenset(), 0)   # (Kennzeichen der Datei, Erlaubt-Liste, Zeit der Liste)
        api.register_spam_checker_callbacks(user_may_create_room=self.user_may_create_room)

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
        return {"liste": liste, "immer": frozenset(immer), "muster": tuple(muster), "max_alter": alter}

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

    def darf(self, user_id, cfg=None):
        if user_id in self._cfg["immer"] or any(m.match(user_id) for m in self._cfg["muster"]):
            return True
        if _ist_direkt(cfg):
            return True
        return user_id in self._erlaubt()

    async def user_may_create_room(self, user_id, room_config=None):
        if self.darf(user_id, room_config):
            return NOT_SPAM
        # Ausnahme statt (Codes, dict): nur so kommt der deutsche Text beim Programm an (Synapse fängt sie hier nicht ab – siehe oben)
        raise SynapseError(403, HINWEIS, Codes.FORBIDDEN)
