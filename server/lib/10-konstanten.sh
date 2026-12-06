# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 10-konstanten: Pfade, Repositorys, feste Ports (nur Zuweisungen).
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

CONF_DIR=/etc/ghostnode
CONF=$CONF_DIR/setup.conf
SECRETS=$CONF_DIR/secrets.env
CRED=$CONF_DIR/zugaenge.txt          # erzeugte Zugänge (Datenbank, FTP, Mumble) – nur root (0600), nie auf dem Bildschirm/in Protokollen
CRED_OLD=/root/ghostnode-zugaenge.txt   # früherer Ort → wird ein Verweis auf $CRED
# Voice 2.0: Authenticator für mumble-server (Python + ZeroC Ice, GPL-2.0-or-later, Quelle server/mumble-auth/)
MA_UNIT=ghostnode-mumble-auth
MA_USER=mumble-auth
MA_DIR=/opt/ghostnode-mumble-auth
MA_ENV=$CONF_DIR/mumble-auth.env       # Schlüssel des Dienstes – nur root (0600), systemd liest sie beim Start
MA_ICE="tcp -h 127.0.0.1 -p 6502"      # Ice nur lokal; Port 6502 wird nie in der Firewall geöffnet
MUMBLE_INI=${MUMBLE_INI:-}               # leer = automatisch (mumble_ini_path)
VOICE_WEB_VARS=(GN_VOICE_HOST GN_VOICE_AUTH_SECRET GN_VOICE_SYNC_SECRET)   # für die Webseite (PHP-FPM-Pool + web.env)
REPO_WEB=${REPO_WEB:-https://github.com/ghostnode-labs/ghostenode.git}
REPO_NEXUS=${REPO_NEXUS:-https://github.com/ghostnode-labs/vrc_nexus.git}
REPO_BOT=${REPO_BOT:-https://github.com/ghostnode-labs/node_discord.git}
APP_USER=ghostnode
HR_PORT=18091          # nur 127.0.0.1 – hohe Ports, damit sie nicht mit Spielserver-Ports (Pterodactyl) kollidieren
BOT_PORT=18092
LIVE_PORT=18093        # Live-Dienst (WebSocket, Fernsteuerung in Echtzeit) – nur 127.0.0.1, über nginx /live/
BACKEND_PORT=18080     # Apache hinter nginx (nur im nginx-Modus)
FTP_PASV_MIN=40000
FTP_PASV_MAX=40050
TURN_MIN=49160
TURN_MAX=49400

# Feste Versionen der Werkzeuge: stehen jetzt am Anfang des jeweiligen Moduls (Pelican + Composer: 30-pelican, phpMyAdmin: 03-pma, Roundcube: 43-mailprog,
# Mastodon: 37-mastodon, Mailcow: 44-mailcow, rclone: 39-cloud, CryptPad: 52-docs). „ghostnode versionen“ zeigt neuere stabile Veröffentlichungen, „ghostnode versionen update WERKZEUG“
# holt Version + Prüfdaten aus der offiziellen Quelle und schreibt sie nach /etc/ghostnode/versions.env – die gilt nur für bekannte Variablen in gültiger Form und nur, wenn sie NEUER ist als die Werte im Modul.
