# SPDX-License-Identifier: AGPL-3.0-only
"""GhostNode Telegram-Medien: Verbindung zur Bibliothek Telethon (MIT, unverändert aus PyPI). Nur hier wird sie importiert.

Jeder Client entsteht ausschließlich über client_bauen(): Riegel (Positivliste) am Absender, keine Updates, keine Hintergrund-Abfragen,
Sitzung nur im Arbeitsspeicher.
"""
import logging

import telethon
from telethon import TelegramClient
from telethon.network.mtprotosender import MTProtoSender
from telethon.sessions import StringSession
from telethon.tl import types

import gntg

VERSION = "1.46.0"


class _Ruhig(TelegramClient):
    async def _update_loop(self):   # nie im Hintergrund etwas abfragen
        return

    async def _on_login(self, user):   # Telethon würde hier den Update-Stand nachholen (GetDifference) – nicht nötig, nicht erlaubt
        self._mb_entity_cache.set_self_user(user.id, user.bot, user.access_hash)
        self._authorized = True
        return user


def client_bauen(modus, api_id, api_hash, session=""):
    if telethon.__version__ != VERSION:
        raise RuntimeError("Telethon-Version passt nicht.")
    logging.disable(logging.CRITICAL)   # die Bibliothek protokolliert sonst Anfragen
    gntg.riegel(MTProtoSender, modus)
    return _Ruhig(StringSession(session or None), api_id, api_hash, receive_updates=False, catch_up=False, flood_sleep_threshold=0,
                  request_retries=2, connection_retries=2, timeout=15, device_model="GhostNode Medien (nur lesen)",
                  system_version="Server", app_version="1.0", lang_code="de", system_lang_code="de")


class Bauer:
    @staticmethod
    def peer(art, nr, zugriff):
        return types.InputPeerChannel(nr, zugriff) if art == "c" else types.InputPeerChat(nr)

    @staticmethod
    def ort(obj, typ, foto):
        klasse = types.InputPhotoFileLocation if foto else types.InputDocumentFileLocation
        return klasse(id=obj.id, access_hash=obj.access_hash, file_reference=obj.file_reference, thumb_size=typ)
