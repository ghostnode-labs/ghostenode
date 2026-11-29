# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator (Voice 2.0, Etappe 7) – Copyright (C) 2026 GhostNode
#
# This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public
# License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later
# version. This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the
# implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License (COPYING).
"""GhostNode-Authenticator für mumble-server: prüft gnv1-Tokens, gleicht Kanäle/ACL/Einstellungen mit der Webseite ab.

Aufbau (die Logik ist ohne Ice testbar):
  token.py    – gnv1-Token offline prüfen (HMAC-SHA256, konstante Zeit, exp, aud)
  core.py     – Anmeldung (Einmal-Nutzung, keine Gäste, Gruppen), Fremd-Client-Regel, Sitzungsprüfung, ACL-Bau
  reconcile.py– Kanäle/ACL/Einstellungen gegen einen „Server“ (Adapter) abgleichen
  website.py  – voice/sync der Webseite (signiert mit GN_VOICE_SYNC_SECRET)
  iceglue.py  – echte Ice-Anbindung (MumbleServer bzw. älteres Murmur), nur auf dem Server benutzt
  service.py  – Hauptschleife
"""
__version__ = '1.0.0'
