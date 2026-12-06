#!/usr/bin/env bash
# =====================================================================================================
#  GhostNode Root-Server – Einrichtung, Updates und Prüfung (Debian 12 / Ubuntu 22.04 / 24.04)
#
#  Rollen: „alles“ (Standard) – Webseite (GitHub ghostenode), MariaDB, Discord-Bot (node_discord), HypeRate-Weiterleitung
#          (vrc_nexus), TURN, Mumble, FTPS, Mail, Cron, Backup.   „dienste“ – Webseite bleibt woanders (z. B. Plesk).
#  nginx ist immer der Reverse Proxy vorne (80/443, TLS); Webseite (Apache intern), Bot und HypeRate-Weiterleitung laufen
#  dahinter als eigene Dienste. Umzug von Plesk: „migrate“ (MySQL-Export + data/ + uploads/).
#
#  Bausteine:
#    web   Webseite (Apache + PHP-FPM, eigener Benutzer „ghostnode“, Git-Checkout → Updates per git pull)
#    db    MariaDB (oder SQLite), Datenbank + Benutzer mit Zufallspasswort
#    tls   Let's-Encrypt-Zertifikate für alle Namen, automatische Verlängerung
#    hr    HypeRate-Weiterleitung (Node.js, hr.<domain>)
#    bot   GhostNode-Discord-Bot mit Web-Dashboard (Node.js, discord.<domain>)
#    turn  TURN/STUN-Server (coturn) für Sprach-/Videoanrufe im Nexus-Chat (turn.<domain>)
#    ftp   FTPS-Eingang für VRChat-Poster (nur der Poster-Eingangsordner, kein Zugriff auf die Seite)
#    mail  Mailversand über einen SMTP-Anbieter (Status-Meldungen per E-Mail)
#    voice Mumble-Sprachserver (voice.<domain>, ohne Pterodactyl als Dienst, mit Pterodactyl über dessen Egg)
#    cron  Aufgabenplaner der Webseite alle 5 Minuten (nur Rolle „alles“) + tägliches Server-Backup
#    fw    Firewall (ufw), fail2ban, automatische Sicherheitsupdates
#    panel Gameserver-Panel Pelican + Wings (optional: ghostnode pelican install / install --rolle=panel, panel.<domain>)
#    social Mastodon (optional: ghostnode mastodon install / install --rolle=social, social.<domain>, Docker Compose)
#    docs  Dokumente: CryptPad (optional: ghostnode docs install, docs.<domain> + docs-sandbox.<domain>, „Mit GhostNode anmelden“)
#    mailcow Mailcow (optional: ghostnode mailcow install → import → umschalten; ersetzt Postfix/Dovecot/rspamd/Roundcube, mail.<domain>)
#
#  Aufruf (als root):   ghostnode <befehl>   (Befehl wird bei install/update angelegt; sonst einmal: bash ghostnode-root.sh cli)
#    bash ghostnode-root.sh install            alles einrichten (fragt nach Domain, E-Mail und Schlüsseln)
#    bash ghostnode-root.sh update             Webseite, Weiterleitung und Bot aktualisieren, Dienste neu starten
#    bash ghostnode-root.sh bot                nur den Discord-Bot aktualisieren (Git oder neueste Release-ZIP), neu starten und prüfen
#    bash ghostnode-root.sh certs              Zertifikate (erneut) holen – z. B. wenn DNS beim install noch nicht stand
#    bash ghostnode-root.sh secrets            Schlüssel (Discord, HypeRate, SMTP …) ändern und übernehmen
#    bash ghostnode-root.sh bungie             nur die Bungie-Werte für D2 Nexus (Anmeldung + Chat) eintragen
#    bash ghostnode-root.sh check              alles prüfen (Dienste, Seiten, PHP-Erweiterungen, Zertifikate)
#    bash ghostnode-root.sh backup             Server-Backup jetzt (Datenbank, data/, Bot-Daten, Einstellungen)
#    bash ghostnode-root.sh versionen [update WERKZEUG|alle]   neueste stabile Versionen der fest eingetragenen Werkzeuge, geprüft aktualisieren
#    bash ghostnode-root.sh login …            Notfall-Zugang zur Webseite: liste | entsperren | passwort BENUTZER | 2fa-aus BENUTZER | aktivieren BENUTZER
#    bash ghostnode-root.sh bericht            Zustand zum Weitergeben (Versionen, Dienste, Datenbank, letzte Fehler) – ohne Passwörter
#    bash ghostnode-root.sh usedb              Webseite auf die MariaDB umschalten (zeigt vorher die Konten dort)
#    bash ghostnode-root.sh pma [status|update|rollback|remove]   phpMyAdmin (nur mit MariaDB/MySQL, Anmeldung über die Webseite)
#    bash ghostnode-root.sh olddb              alte MySQL (z. B. Plesk) übernehmen bzw. erneut holen (--force), Zugang ändern (--neu)
#    bash ghostnode-root.sh waechter …         externer Wächter auf einem Zweitserver (prüft diesen Server von außen, meldet über Discord/ntfy)
#    bash ghostnode-root.sh crons              geplante Aufgaben (Webseite, Wächter, Backup, Auto-Update) mit letztem Ergebnis
#    bash ghostnode-root.sh migrate …          Umzug von Plesk: MySQL-Datenbank + data/ + uploads/ (richtet die Webseite hier ein)
#        --db=/root/plesk-dump.zip            Datenbank-Export aus Plesk (.sql, .sql.gz oder .zip)
#        --from=HOST --src-db=NAME --src-user=BENUTZER [--src-port=3306]   … oder direkt von der Plesk-MySQL (Passwort wird gefragt)
#        --files=/root/httpdocs.zip           Zip/Tar des Plesk-Webordners (oder nur data/ + uploads/)
#        nur --files (+ --from=PLESK-IP): Datenbank-Zugang wird aus data/config.php im Archiv gelesen und direkt geholt
#  Optionen:
#    --yes            keine Rückfragen (Werte aus /etc/ghostnode/setup.conf bzw. Umgebung)
#    --no-tls         keine Zertifikate holen (Test / DNS noch nicht umgestellt)
#    --only=a,b       nur diese Teile (web,db,tls,hr,bot,turn,voice,ftp,mail,cron,fw,postfach) – „ghostnode mail an“ (9.7) gehört zu postfach
#    --skip=a,b       diese Teile auslassen (music = Musik-Dienst Lavalink für den Bot)
#
#  Neben Pterodactyl (Panel + Wings) oder einem anderen nginx: wird automatisch erkannt. Dann bleibt nginx vorne auf 80/443
#  (Panel unverändert), Apache läuft nur intern auf 127.0.0.1:18080, die Firewall wird nie zurückgesetzt, Wings-Ports bleiben
#  offen, PHP bleibt auf der Version des Panels, eine vorhandene MySQL wird mitbenutzt statt ersetzt.
#
#  Geheimnisse (Bot-Token, Client-Secrets, HypeRate-Key, SMTP-Passwort) werden nur auf dem Server abgefragt und
#  in /etc/ghostnode/secrets.env (chmod 600) gespeichert – nie im Repository. Erzeugte Zugangsdaten (Datenbank,
#  FTP, Mumble-SuperUser) stehen in /etc/ghostnode/zugaenge.txt (chmod 600, root) – auf dem Bildschirm und in Cron-/Update-
#  Protokollen erscheint immer nur der Pfad, nie ein Passwort.
# =====================================================================================================
set -Eeuo pipefail
SCRIPT_VERSION=1
umask 022
# Module (server/module/NN-NAME.sh) werden an genau der Stelle geladen, an der der Block früher im Einzelskript stand.
# Nur aus dem eigenen (signierten) Checkout; Module, die Gruppe/Andere beschreiben dürfen, setzt root vor dem Laden auf „nur root schreibt“.
GN_MOD_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)/module"
gn_modul_ok() {   # gn_modul_ok DATEI – Modul vorhanden? (fehlt → Abbruch) · für Gruppe/Andere beschreibbar → als root korrigieren
    local f="$GN_MOD_DIR/$1"
    [ -f "$f" ] || { echo "✖ Modul fehlt: $f – Checkout unvollständig (git -C \"${GN_MOD_DIR%/server/module}\" status)" >&2; exit 1; }
    [ -n "$(find "$f" -maxdepth 0 -perm /022 2>/dev/null)" ] || return 0
    # für Gruppe/Andere beschreibbar (z. B. Checkout per Archiv mit umask 002): als root sofort auf „nur root schreibt“ setzen, sonst nur warnen
    if [ "$(id -u)" = 0 ] && chown root:root "$f" 2>/dev/null && chmod go-w "$f" 2>/dev/null; then
        [ -n "${GN_MOD_WARNED:-}" ] || echo "⚠ Module waren für Gruppe/Andere beschreibbar – Rechte korrigiert (nur root schreibt). Checkout prüfen: git -C \"${GN_MOD_DIR%/server/module}\" status" >&2
    else [ -n "${GN_MOD_WARNED:-}" ] || echo "⚠ Module sind für Gruppe/Andere beschreibbar (als root: chmod -R go-w \"$GN_MOD_DIR\")" >&2; fi
    GN_MOD_WARNED=1
}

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

# Feste Versionen der Werkzeuge (Pelican, Composer, Mastodon, Mailcow, rclone hier; phpMyAdmin + Roundcube weiter unten): „ghostnode versionen“
# zeigt neuere stabile Veröffentlichungen, „ghostnode versionen update WERKZEUG“ holt Version + Prüfdaten aus der offiziellen Quelle und schreibt
# sie nach /etc/ghostnode/versions.env – die gilt nur für bekannte Variablen in gültiger Form und nur, wenn sie NEUER ist als die Werte hier.
# Gameserver-Panel (Pelican, optional – „ghostnode pelican install“): feste Versionen + SHA-256 (Stand 2026-11-29).
# Auf 1.0.0 final (oder neuer) umstellen: Tags aus „git ls-remote --tags https://github.com/pelican-dev/panel“ bzw. „…/wings“,
# Prüfsummen aus checksum.txt (Panel) und checksums.txt (Wings) der jeweiligen GitHub-Veröffentlichung hier eintragen, Release-Hinweise
# lesen, dann „ghostnode update“ (macht vorher ein Backup, aktualisiert Panel + Wings und migriert die Datenbank).
PEL_PANEL_VERSION=v1.0.0-rc.4
PEL_PANEL_SHA256=7017c8ee2a91ed687994e2b94ce51b29487bfcae70d92861d7afcc0e0caf65af
PEL_WINGS_VERSION=v1.0.0-rc.3
PEL_WINGS_SHA256_AMD64=36d62d41d6112e9cc855e0f75fd6cd07c3e541363c5ddb74df48c297a1af8bf4
PEL_WINGS_SHA256_ARM64=7ef63feaa5c869fa14fbc5cadcd3ad63cadfeda3e54a4c4a68450687e8babf8f
PEL_COMPOSER_VERSION=2.11.3                # getcomposer.org/download/<v>/composer.phar(.sha256sum)
PEL_COMPOSER_SHA256=04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec
PEL_PLUGINS_COMMIT=3a2a0bb42b4fdc1aede6a99659ba3eedab04018f   # github.com/pelican-dev/plugins (Generic OIDC Providers 1.2.0)
PEL_PHP=8.4                                # Panel braucht PHP 8.4/8.5; ältere PHP der Webseite bleibt, 8.4 kommt daneben
PEL_DOCKER_MAJOR=29                        # Docker CE aus download.docker.com, nur Updates innerhalb dieser Hauptversion
PEL_DOCKER_FPR=9DC858229FC7DD38854AE2D88D81803C0EBFCD88       # Docker-Paketschlüssel
PEL_SURY_FPR=15058500A0235D97F5D10063B188E2B695BD4743         # packages.sury.org (Debian, PHP)
PEL_ONDREJ_FPR=14AA40EC0831756756D7F66C4F4EA0AAE5267A6C       # PPA ondrej/php (Ubuntu)

# Mastodon (optional – „ghostnode mastodon install“): offizielle Abbilder, fest mit Tag UND Digest (Stand 2026-12-04, neueste stabile 4.7.7 – Sicherheitsupdate GHSA-5j82-r5fw-73xp, keine Migrationen laut Versionshinweisen).
# Neue Version: Tag aus „git ls-remote --tags https://github.com/mastodon/mastodon“ (ohne rc/beta), Release-Hinweise lesen (Migrationen,
# Mindestversionen PostgreSQL/Valkey), Digest des Multi-Arch-Index holen: Token von https://ghcr.io/token?scope=repository:mastodon/mastodon:pull,
# dann HEAD https://ghcr.io/v2/mastodon/mastodon/manifests/<tag> (Accept: application/vnd.oci.image.index.v1+json) → docker-content-digest;
# beide Mastodon-Zeilen + MSTDN_VERSION ändern, dann „ghostnode update“ (Backup vorher, Migrationen vor/nach dem Neustart).
# Ohne gültigen Tag+Digest (z. B. „TODO“) verweigert das Script die Installation.
MSTDN_VERSION=v4.7.7
MSTDN_IMAGE=ghcr.io/mastodon/mastodon:v4.7.7@sha256:1571ab45ca63a7a8c38df6fa9e1d673698d11c42e77e382e024bc420cf04b907
MSTDN_STREAMING_IMAGE=ghcr.io/mastodon/mastodon-streaming:v4.7.7@sha256:ecc60beb029739e17c32bbaffe9d5504791f96c2b272c95d4db6108aa13d1a81
MSTDN_PG_IMAGE=docker.io/library/postgres:17.12-alpine@sha256:f9cf3e1f0066f0eb0c48707d864f0ac5941e9ff454a072077d97a4d278d07d73   # PostgreSQL-Lizenz; Mastodon braucht ≥ 14
MSTDN_KV_IMAGE=docker.io/valkey/valkey:8.1.12-alpine@sha256:9971099af41c36e887aabdfe22b80c0fe45df949163dfc9cb434febc57cfc3fc     # Valkey (BSD-3-Clause) statt Redis ≥ 7.4 (RSALv2/SSPL)

# Mailcow (optional – „ghostnode mailcow install“, ersetzt in Stufen den eigenen Mail-Stack): mailcow-dockerized (GPL-3.0), offizielles
# Git-Repository, fest mit Tag UND vollem Commit (Stand 2026-12-04; neueste stabile 2026-11b). Die Abbilder legt docker-compose.yml dieses
# Commits fest. Neue Version: Tag aus „git ls-remote --tags https://github.com/mailcow/mailcow-dockerized“ (Form JJJJ-MM[x], kein nightly),
# Release-Hinweise lesen (neue Zeilen in mailcow.conf, Mindest-Docker), Commit des Tags hier eintragen, dann „ghostnode update“
# (Backup vorher). Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
MCOW_VERSION=2026-11b
MCOW_COMMIT=4721f2e7060e2bec35f1d8c2d32683d49ea78760

# Cloud-Kopie der Backups (optional – „ghostnode cloud einrichten“): rclone (MIT-Lizenz), offizielle Release-ZIP von GitHub, fest mit
# SHA-256 (Stand 2026-11-30; v1.76.0 vom 2026-11-06, SHA256SUMS mit der PGP-Signatur von Nick Craig-Wood FBF737EC…FF3B54FA geprüft).
# Neue Version: Tag aus „git ls-remote --tags https://github.com/rclone/rclone“ (nur vX.Y.Z), SHA256SUMS der Veröffentlichung laden,
# Signatur prüfen (gpg --verify SHA256SUMS), die Zeilen …-linux-amd64.zip / …-linux-arm64.zip hier eintragen, dann „ghostnode update“.
# Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
RCLONE_VERSION=v1.76.0
RCLONE_SHA256_AMD64=b00f00b3266c3764413afe599d3ec316f6f43b3e0ea8a0bc1d186d2133e46df7
RCLONE_SHA256_ARM64=ee169016675e23a69d77240565133ff7dbc9b33d16fa8f7053d4af39f1eaeb78

# Dokumente (optional – „ghostnode docs install“): CryptPad (AGPL-3.0-or-later) aus dem offiziellen Git-Repository github.com/cryptpad/cryptpad,
# fest mit Tag UND vollem Commit (Stand 2026-12-06: neueste stabile 2026.10.2 vom 2026-11-30, Sicherheitsupdate; npm-Abhängigkeiten über
# „npm ci“ mit den Prüfsummen aus package-lock.json). Dazu das offizielle SSO-Plugin github.com/cryptpad/sso (AGPL-3.0-or-later) 1.0.0 –
# laut Upgrade-Hinweisen von CryptPad 2026.10.0 die Version für den neuen Server. Neue Version: Tag aus
# „git ls-remote --tags https://github.com/cryptpad/cryptpad“ (Form JJJJ.M.N), CHANGELOG.md lesen (Upgrade-Hinweise, Plugin-Version),
# Commit des Tags hier eintragen, dann „ghostnode update“ (Backup vorher). Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
DOCS_VERSION=2026.10.2
DOCS_COMMIT=f48b74b81d5b43aa396c6a0d6bee008e0985fb2a
DOCS_SSO_VERSION=1.0.0
DOCS_SSO_COMMIT=c149256066f6684dfc0fef701d4096d6ef7bbd9c

# ---------------------------------------------------------------- Ausgabe
c_ok=$'\e[32m'; c_warn=$'\e[33m'; c_err=$'\e[31m'; c_dim=$'\e[2m'; c_b=$'\e[1m'; c_0=$'\e[0m'
[ -t 1 ] || { c_ok=; c_warn=; c_err=; c_dim=; c_b=; c_0=; }
step() { echo; echo "${c_b}▶ $*${c_0}"; [ -z "${GN_ZS_RUN:-}" ] || zs_step "$*"; }   # bei install/update: Schritt im Zustand vermerken (S6)
ok()   { echo "  ${c_ok}✔${c_0} $*"; }
warn() { echo "  ${c_warn}⚠${c_0} $*"; WARNINGS+=("$*"); }
fail() { echo "  ${c_err}✖${c_0} $*"; FAILS=$((FAILS+1)); }
die()  { echo "${c_err}✖ $*${c_0}" >&2; exit 1; }
WARNINGS=(); FAILS=0
# ERR-Trap: nur Datei:Zeile und Funktion – nie den Befehlstext (der kann Passwörter/Schlüssel aus Argumenten enthalten)
gn_err_trap() {   # gn_err_trap ZEILE – Ort des Fehlers (Modul-Datei bzw. Einstieg) + Funktionskette, ohne Befehl
    local src=${BASH_SOURCE[1]:-?} fn=${FUNCNAME[1]:-main} chain="" i
    for (( i = 2; i < ${#FUNCNAME[@]}; i++ )); do chain+="${chain:+ ← }${FUNCNAME[i]}"; done
    echo "${c_err}✖ Abbruch in ${src##*/}:${1:-?} (Funktion ${fn}${chain:+ ← $chain})${c_0}" >&2
}
trap 'gn_err_trap "$LINENO"' ERR

# Zustand von install/update (S6): je Lauf $GN_ZS_DIR/LAUF.laufend mit PID, Start und jedem Schritt (S Zeit Name / E Zeit Code Name).
# Bleibt die Datei nach dem Ende stehen, ist der Lauf abgebrochen – „ghostnode check“ und „bericht“ zeigen den Schritt; der nächste
# erfolgreiche Lauf räumt sie weg (LAUF.letzter = letzter erfolgreicher Lauf).
GN_ZS_DIR=${GN_ZS_DIR:-/var/lib/ghostnode/zustand}
GN_ZS_RUN=""
zs_open() { awk -F'\t' '$1 == "S" {n = $3} $1 == "E" {n = ""} END {print n}' "$1" 2>/dev/null; }   # offener Schritt (leer = keiner)
zs_start() {   # zs_start LAUF – Vermerk anlegen; nach dem Selbst-Update (exec, gleiche PID) weiter in derselben Datei
    local f="$GN_ZS_DIR/$1.laufend"
    ( umask 077; install -d -m 0700 "$GN_ZS_DIR" ) 2>/dev/null || return 0
    if [ -f "$f" ] && grep -qx "pid	$$" "$f"; then GN_ZS_RUN=$1; return 0; fi
    local t; if [ -f "$f" ]; then t=$(zs_text "$f"); [ -z "$t" ] || warn "$t – wird jetzt neu ausgeführt."; fi
    printf 'lauf\t%s\npid\t%s\nstart\t%s\n' "$1" "$$" "$(date +%s)" > "$f.tmp" && mv -f "$f.tmp" "$f" || return 0
    GN_ZS_RUN=$1
    trap 'zs_exit $?' EXIT
}
zs_step() {   # zs_step NAME – vorigen Schritt als fertig (0) schließen, neuen öffnen
    local f="$GN_ZS_DIR/$GN_ZS_RUN.laufend" o now; now=$(date +%s)
    [ -f "$f" ] || return 0
    o=$(zs_open "$f"); [ -z "$o" ] || printf 'E\t%s\t0\t%s\n' "$now" "$o" >> "$f"
    printf 'S\t%s\t%s\n' "$now" "${1//$'\t'/ }" >> "$f"
}
zs_ok() {   # erfolgreich fertig: Vermerk weg, nur „letzter erfolgreicher Lauf“ bleibt
    local f="$GN_ZS_DIR/$GN_ZS_RUN.laufend" o now; now=$(date +%s)
    [ -n "$GN_ZS_RUN" ] && [ -f "$f" ] || return 0
    o=$(zs_open "$f"); [ -z "$o" ] || printf 'E\t%s\t0\t%s\n' "$now" "$o" >> "$f"
    printf 'ende\t%s\t0\n' "$now" >> "$f"; mv -f "$f" "$GN_ZS_DIR/$GN_ZS_RUN.letzter" 2>/dev/null || true
    GN_ZS_RUN=""
}
zs_exit() {   # EXIT-Trap: Lauf endet ohne zs_ok → offenen Schritt mit dem Code schließen, Vermerk bleibt stehen
    local rc=$1 f="$GN_ZS_DIR/${GN_ZS_RUN:-}.laufend" o now; now=$(date +%s)
    [ -n "${GN_ZS_RUN:-}" ] && [ -f "$f" ] && grep -qx "pid	$$" "$f" || return 0
    o=$(zs_open "$f"); [ -z "$o" ] || printf 'E\t%s\t%s\t%s\n' "$now" "$rc" "$o" >> "$f"
    printf 'ende\t%s\t%s\n' "$now" "$rc" >> "$f"
}
zs_text() {   # zs_text DATEI – „Letzter Lauf „update“ (… ) abgebrochen bei Schritt „X“ (Code N)“ bzw. leer, wenn er gerade läuft
    local f=$1 lauf pid start last rc
    lauf=$(awk -F'\t' '$1 == "lauf" {print $2; exit}' "$f"); pid=$(awk -F'\t' '$1 == "pid" {print $2; exit}' "$f")
    start=$(awk -F'\t' '$1 == "start" {print $2; exit}' "$f")
    if ! grep -q '^ende	' "$f" && [[ "$pid" =~ ^[0-9]+$ ]] && [ "$pid" != "$$" ] && kill -0 "$pid" 2>/dev/null; then return 0; fi   # läuft gerade
    last=$(awk -F'\t' '$1 == "S" {n = $3} END {print n}' "$f"); rc=$(awk -F'\t' '$1 == "ende" {r = $3} END {print r}' "$f")
    printf 'Letzter Lauf „%s“ (gestartet %s) abgebrochen bei Schritt „%s“ (Code %s)' "${lauf:-?}" \
        "$( [[ "$start" =~ ^[0-9]+$ ]] && date -d "@$start" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?')" "${last:-vor dem ersten Schritt}" "${rc:-unbekannt}"
}
zs_hinweis() {   # für check/bericht: abgebrochene install/update-Läufe melden
    local f t
    for f in "$GN_ZS_DIR"/*.laufend; do
        [ -f "$f" ] || continue
        t=$(zs_text "$f"); [ -n "$t" ] || continue
        echo "  ${c_warn}⚠${c_0} $t – erneut: ghostnode $(awk -F'\t' '$1 == "lauf" {print $2; exit}' "$f")"
    done
    return 0
}

gn_modul_ok 01-socialapi-quellen.sh && . "$GN_MOD_DIR/01-socialapi-quellen.sh"   # gn-socialapi-quellen

# ---------------------------------------------------------------- Hilfe + Befehl „ghostnode“
show_help() {
    local b='' d='' z=''; [ -t 1 ] && { b=$'\e[1;36m'; d=$'\e[2m'; z=$'\e[0m'; }
    cat <<EOF
${b}ghostnode${z} – GhostNode Root-Server verwalten (als root)

${b}Aufruf:${z} ghostnode <befehl> [optionen]      ${d}(oder: bash $(readlink -f "$0") <befehl>)${z}

${b}Täglich${z}
  update            alles aktualisieren: Webseite, Bot, Musik (Lavalink, yt-dlp, ffmpeg), Firewall/fail2ban, Befehl – dann prüfen
                    (nur Fast-Forward; mit Schlüsseln in /etc/ghostnode/update-signers nur signierte Versionen, siehe server/SECURITY.md;
                     --unsigned = von Hand bewusst ohne Prüfung)
  bot               nur den Discord-Bot aktualisieren (Git oder neueste Release-ZIP), neu starten, prüfen
  check             alles prüfen (Dienste, Seiten, PHP-Erweiterungen, Zertifikate)
  bericht           Zustand zum Weitergeben (Versionen, Dienste, letzte Fehler) – ohne Passwörter
  crons             geplante Aufgaben mit letztem Ergebnis
  backup            Server-Backup jetzt
  versionen [liste|pruefen|update WERKZEUG|alle [--ja]]   🔄 neueste stabile Versionen der fest eingetragenen Werkzeuge (Mastodon,
                    Mailcow, Pelican, Composer, phpMyAdmin, Roundcube, rclone) mit Sicherheitshinweis; „update“ holt Version + Prüfdaten
                    (Digest/Commit/SHA-256/Signatur) aus der offiziellen Quelle, fragt nach „ja“, macht ein Backup und schreibt
                    /etc/ghostnode/versions.env (Hauptversionen nur einzeln mit „hauptversion“)
  cloud [ziele|status|einrichten|test|jetzt|liste|an|aus|entfernen] [NAME]   Kopie der verschlüsselten Backups in eine oder
                    mehrere Clouds (Google Drive, OneDrive, Dropbox, S3/B2, Hetzner Storage Box …) über rclone – optional; ohne NAME
                    alle Ziele; aus --zugang-loeschen löscht auch den Zugang
  cloud neu NAME --typ=sftp --host=H --benutzer=U [--port=23] | --typ=s3 --endpoint=E [--region=R] [--lock=TAGE]  [--dir=…] [--keep=N]
                    [--bwlimit=10M]   Ziel ohne Browser-Anmeldung anlegen (Storage Box: eigener SSH-Schlüssel; S3: Zugang verdeckt
                    oder --zugang-stdin) · cloud aendern NAME [--dir=…] [--keep=N] [--bwlimit=…|-] [--lock=N] [--an|--aus]
                    · cloud entfernen NAME [--zugang-loeschen]   (alles auch in der Zentrale → 💾 Backup)
  backup [einstellen [--tage=N] [--zeit=HH:MM]|pruefen]   Aufbewahrung (3–365 Tage) und Uhrzeit des täglichen Backups;
                    neuestes Archiv prüfen (age-Kopf/Größe, nie entschlüsseln)
  speicher [status|einrichten --host=H --user=U [--port=23]|test|an|aus|bereich liste|bereich an|aus NAME|alle [--ja]|entfernen]
                    🗄 Zusatzspeicher: Storage Box (eigener Sub-Account, nie der Backup-Zugang) per rclone mount; Bereiche
                    (F-Droid-Downloads, Mastodon-Medien, Spielserver-Backups) auslagern – kopieren, prüfen, umschalten; nie Datenbanken,
                    Mail oder Backups; Inhalte nicht im täglichen Backup (auch in der Zentrale → 💾 Backup & Speicher)

${b}Einstellungen${z}
  secrets           Schlüssel (Discord, HypeRate, SMTP …) ändern und übernehmen
  bungie            Bungie-Werte für D2 Nexus eintragen
  certs             Zertifikate (erneut) holen
  scriptload        eigene Skripte aus server/scripts (Git) auf den Server spielen → Befehle gn-NAME
  scripts           installierte eigene Skripte anzeigen      script NAME [arg]  eines ausführen
  musik-login [neu|aus]   YouTube-Anmeldung für die Bot-Musik („This video requires login“)
  sshkey [status|add|list|remove N|lock|unlock]   SSH-Schlüssel für root; „lock“ schaltet die Passwort-Anmeldung sicher ab
  agent-2fa [status|neu|reset|aus]  Server-Code (Authenticator) für normale Admins – nur damit dürfen sie Server-Aufträge geben;
                    Superuser brauchen keinen (Zugänge, Superuser, Ports öffnen bleiben Superusern vorbehalten)
  superuser [@name|add @name|-d @name [--force]|list]  festlegen, welche Webseiten-Benutzer Server-Aufträge geben dürfen
                    (Superuser werden über die GhostNode-Anmeldung auch Admin im Panel und in Mastodon; den letzten Superuser
                    entfernt nur „-d @name --force“; in der Zentrale → 🖥 Server → 👑 Superuser können Superuser das auch – mit Passwort + 2FA + Server-Code)
  admin-geraet [neu [@konto] [handy|uhr] [--tage=N] [--rechte=…]|liste [@konto]|sperren gnd_…]
                    📱 Admin-App (Handy/Uhr): Einmal-Code + QR zum Anmelden eines Geräts, Geräte anzeigen, sofort sperren
  freigabe [status|geraete|geraet add <fingerabdruck>|geraet entfernen <fingerabdruck>] [--yes]
                    🔐 Freigabe-Geräte (nur root, nur im Terminal): Superuser bestätigen Aufträge in der Admin-App, der Agent prüft die
                    Signatur selbst. Normale Admins können dann „Freigabe anfragen“ statt Server-Code; Superuser-Aufträge (Zugänge,
                    Superuser, Ports öffnen, DNS) brauchen ab dem ersten Gerät auch für Superuser eine Bestätigung auf dem Gerät
  firewall [status|auf <port[-port]> <tcp|udp|beide> [kommentar] [--von=CIDR]|zu <port[-port]> <tcp|udp|beide>|sync|pelican [an|aus]]
                    🧱 Ports freigeben/schließen (ufw + Docker-Kette für Spielserver); SSH, 80, 443 und eigene Dienst-Ports sind geschützt;
                    pelican an|aus = Ports der Pelican-Server automatisch freigeben (Standard: an, jede Minute abgeglichen)
  sso [status|admin-sync]   GhostNode-Anmeldung der Dienste · Superuser → Admin jetzt abgleichen (sonst alle 10 min)
  avatare [status|sync]     Profilbilder der Webseite → Mastodon + Gameserver-Panel (GhostNode ist die einzige Quelle; sonst automatisch)
  bann [status|sync]        GhostNode-Bann → Mastodon: sperren/entsperren, Löschung nach der Frist (sonst automatisch jede Minute)
  pma [status|update [--force]|rollback|remove]   phpMyAdmin (nur MariaDB/MySQL): feste, geprüfte Version; öffnen nur im Admin → 🗄 Datenbank
  pelican [status|install|update|remove|logs]     Gameserver-Panel (Pelican + Wings) auf panel.<domain> – optional
           theme [an|aus]                          GhostNode-Look im Panel (Standard: an)
           subuser-picker [an|aus]                 Unterbenutzer aus vorhandenen Panel-Konten wählen (Suche ohne E-Mail; Standard: an)
           sso [an|aus|status]                     Anmeldung nur über GhostNode (automatisch, Standard: an) – Notzugang /login?lokal=1
           grenzen [status|sync]                   Grenzen je Rolle (Server, CPU, RAM, Platte) ins Panel; Server ohne Panel-Recht sperren
  mastodon [status|install|update|remove|logs]    Mastodon auf social.<domain> – optional (Docker Compose)
           admin @name E-MAIL | register offen|antrag|zu    Besitzer-Konto anlegen · Registrierung (Standard: zu)
           theme [an|aus]                          GhostNode-Look (eigenes CSS; Standard: an)
           maskottchen [fuchs|geist|aus]           eigenes Maskottchen (Standard: Geisterfuchs, nur wenn noch keins da ist)
           sso [an|aus|status] | sso verknuepfen @konto WEBSEITEN-NAME   Anmeldung automatisch über GhostNode (Notzugang
                                                   /auth/sign_in?lokal=1) · eigenes Konto mit dem GhostNode-Konto verknüpfen
           remove --daten-loeschen                 auch Daten + Schlüssel löschen (Backup vorher, zwei Bestätigungen)
  docs [status|install [--domain=docs.D] [--sandbox=docs-sandbox.D]|update|remove|theme|logs]   📝 Dokumente: CryptPad (Ende-zu-Ende-
                    verschlüsselte Texte, Tabellen, Whiteboards, Formulare, Kanban, Code) mit „Mit GhostNode anmelden“ (Recht docs.access) – optional
       admin add|entfernen '[name@docs.D/…]' | admin liste    CryptPad-Admins (öffentlicher Signaturschlüssel aus CryptPad → Einstellungen)
       quota [MB] [--upload=MB] · office an|aus · sso nur|offen   Speicher je Konto · Tabellen/Word/Präsentationen · nur GhostNode-Konten
       theme an|aus|status                  GhostNode-Look in CryptPad (Farben dunkel + hell, Zeichen, Favicon, Startseitentexte; Standard an)
  postfach [status|test [ID]|an|aus]              📬 internes Postfach: Postfix nur lokal, Mails der Dienste an u<ID>@post.<domain> → Webseite
  mail [status|an|aus|init|dns|check|test-ausgang]  📧 öffentlicher Mailserver: <name>@<domain>, Port 25, rspamd (Spam + DKIM gn2026)
       relay an|aus|auto · virenscan an|aus · sperrlisten an|aus   Versand über das SMTP-Konto · ClamAV · Spamhaus (Bedingungen prüfen)
       programme [status|an|aus]            📱 Mail-Programme: IMAP 993, POP3 995, SMTP 587/465 auf mail.<domain> (Dovecot) – Anmeldung
                                            mit App-Passwörtern aus dem Postfach der Webseite, nie mit dem Webseiten-Passwort
       webmail [status|an|aus|update]       🌐 Webmailer Roundcube unter https://mail.<domain>/ – Anmeldung über „Mit GhostNode anmelden“
  mailcow [status|install|update|sync|import|umschalten|zurueck|logs|remove]
                    ✉️ Mailcow statt eigenem Mail-Stack, in Stufen: install = läuft parallel (nur 127.0.0.1), sync = Postfächer aus den
                    Webseiten-Konten, import = alte Mails übernehmen, umschalten = Mailcow bekommt 25/465/587/993/995/4190 (braucht ein
                    frisches „ghostnode backup“), zurueck = alter Stack wieder aktiv. Nie wird etwas gelöscht. RAM ≥ 6 GB.
  instagram [status|schluessel|update|zugang|aus]  📸 optionale Instagram-Brücke (privates Repo): Deploy-Key (nur Lesen), holen/einspielen
                    nach ext/instagram (signierte Versionen wie die Webseite), Zugang eintragen; aus = nur aus der Webseite nehmen
  socialapi [status|install|update|zugang|remove|reddit <subreddit> [neu|hot|top] [--nsfw]|<quelle> an|aus|besitzerin|alle|status]  🌐 Social API: ein Dienst mit Zwischenspeicher vor Reddit, Bluesky, Mastodon, YouTube, X, RedGIFs
                    (nur 127.0.0.1:18094, Schlüssel je Aufrufer; Grauzonen-Wege nur für die Besitzerin) – docs/social-api.md
                    „reddit <subreddit> [neu|hot|top] [--nsfw]“ zeigt die ersten 10 Beiträge (Titel, Autorin, Punkte, Link); --nsfw nur mit Absicht
                    Quellen (an = Vorgabe; besitzerin = nur du; alle = jedes Konto mit 18+-Freigabe der Webseite):
$(sa_sources_help)
                    „redgifs suche <text> [--sort=trending|top|top7|top28|latest] [--seite=N] | creator <name> | tags | gif <id|adresse>“ (🔞, kompakte Liste)
                    „fxtwitter konto <name> [--nsfw] | post <id|adresse> [--nsfw]“
                    „pixiv zugang [--stdin] | pixiv zugang loeschen“ – dein Pixiv-Login (Cookie PHPSESSID, unsichtbar; Zweitkonto mit R-18 empfohlen;
                    Grauzone: Pixiv verbietet automatisches Abrufen und kann das Konto sperren) – danach „pixiv besitzerin“
  webcache [...]    🗂️ Alias von „socialapi“: Webcache für Reddit (/v1/reddit/single|bulk|autocomplete) – z. B. „ghostnode webcache redditapis an“
  mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]  🧠 MCP-Server für den Obsidian-Vault:
                    https://mcp.<domain>/mcp für KI-Clients (Token je Client, nur Superuser stellen aus), Vault als Git-Klon (Deploy-Key mit Schreibrecht)
  dns [status|install|zone liste|domain add D|domain remove D|eintrag …|import D|uebernehmen D|dnssec an|aus|status D|sekundaer …|pruefen D|remove]
                    🌐 eigene Nameserver mit Knot DNS: ns1 = dieser Server (primär), ns2 = zweiter Server (sekundär, TSIG) und/oder externe
                    Sekundär-Nameserver des Hosters („sekundaer extern add NAME --ip=…“, AXFR/IXFR + NOTIFY); Einträge geprüft,
                    Serial automatisch, DNSSEC optional; „pruefen“ zeigt die Schritte beim Registrar (dort ändert GhostNode nie etwas) – ghostnode dns hilfe
  waechter [status|einrichten --ziel=DOMAIN [--ip=IPv4]|pruefen|test|check liste|add NAME TYP ZIEL|entfernen NAME|kanal discord|ntfy|an|aus|entfernen]
                    🛰 externer Wächter auf einem ZWEITEN Server (z. B. ns2): prüft Webseite, Status-Seite, Nameserver, Mail und HypeRate jede
                    Minute von außen, meldet Ausfälle (nach 2 Fehlschlägen, Erinnerung stündlich, Rückkehr mit Dauer) über Discord-Webhook
                    und/oder ntfy – Zugänge nur unsichtbar eingegeben (/etc/ghostnode/waechter.env, 0600) – ghostnode waechter hilfe
  fdroid [status|init|update|aus]  📦 eigene F-Droid-Paketquelle https://<domain>/fdroid/repo: init = Signier-Schlüssel (nur root) +
                    Fingerabdruck, update = Android-APKs der Releases prüfen (Größe, SHA-256, Prüfliste bzw. .sig) und signiert veröffentlichen (täglich)

  logs [DIENST] [--zeilen=N]   📜 letzte Zeilen eines von ghostnode verwalteten Dienstes (journalctl, Geheimnisse geschwärzt)
  ui-status | ui-katalog   🪟 für die Windows-App „GhostNode Admin“: Zustand bzw. Befehlskatalog als JSON (nur lesen)

${b}Notfall & Umzug${z}
  login liste | entsperren | passwort BENUTZER | 2fa-aus BENUTZER | aktivieren BENUTZER
  usedb             Webseite auf die MariaDB umschalten
  olddb [--force|--neu]   alte MySQL (z. B. Plesk) übernehmen
  migrate --db=… --files=… | --from=HOST --src-db=NAME --src-user=BENUTZER

${b}Einrichtung${z}
  install           alles einrichten (fragt nach Domain, E-Mail und Schlüsseln)
  install --rolle=panel   zusätzlich das Gameserver-Panel (Pelican) einrichten
  install --rolle=social  zusätzlich Mastodon (social.<domain>) einrichten
  cli               den Befehl „ghostnode“ (und Tab-Vervollständigung) neu anlegen
  help              diese Hilfe

${b}Optionen${z}
  --yes / -y        nicht nachfragen          --no-tls     ohne Zertifikate
  --only=teil,…     nur diese Teile           --skip=teil,…  diese Teile auslassen
  --warten=SEK      läuft schon ein anderer verändernder ghostnode-Lauf: so lange warten (Standard 600, 0 = sofort; danach Code 75)
  ${d}Teile: web db tls hr bot music turn ftp mail voice cron fw${z}

${b}Beispiele${z}
  ghostnode update            ghostnode bot            ghostnode check
  ghostnode update --skip=bot ghostnode login liste    ghostnode bericht
EOF
}
install_cli() {   # /usr/local/bin/ghostnode → dieses Script (bleibt nach Updates gültig, weil es auf den Git-Checkout zeigt)
    local self; self=$(readlink -f "$0")
    ln -sfn "$self" /usr/local/bin/ghostnode
    if [ -d /etc/bash_completion.d ]; then
        cat > /etc/bash_completion.d/ghostnode <<'EOF'
# erzeugt von ghostnode-root.sh
_ghostnode() {
    local cur=${COMP_WORDS[COMP_CWORD]} prev=${COMP_WORDS[1]:-}
    if [ "$COMP_CWORD" -eq 1 ]; then
        COMPREPLY=($(compgen -W "update versionen bot check bann bericht crons waechter backup cloud mailcow secrets bungie speicher socialapi webcache mcp certs freigabe scriptload scripts script docs logs ui-status ui-katalog musik-login sshkey agent-2fa superuser avatare firewall pma pelican mastodon login dns usedb olddb migrate mail postfach instagram fdroid sylvan zugang install cli help admin-geraet" -- "$cur"))
    elif [ "$prev" = mailcow ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update sync import umschalten domain theme zurueck logs remove" -- "$cur"))
    elif [ "$prev" = dns ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install zone domain eintrag import uebernehmen dnssec sekundaer pruefen remove hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = dns ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "$prev" in
            zone|domain) COMPREPLY=($(compgen -W "liste add remove" -- "$cur")) ;;
            eintrag) COMPREPLY=($(compgen -W "liste add del aendern" -- "$cur")) ;;
            dnssec) COMPREPLY=($(compgen -W "an aus status" -- "$cur")) ;;
            sekundaer) COMPREPLY=($(compgen -W "vorbereiten kopplung verbinden einrichten zonen-sync extern" -- "$cur")) ;;
        esac
    elif [ "${COMP_WORDS[1]:-}" = dns ] && [ "${COMP_WORDS[2]:-}" = sekundaer ] && [ "$prev" = extern ] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "add entfernen liste" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = dns ] && [ "${COMP_WORDS[3]:-}" = extern ] && [ "${COMP_WORDS[4]:-}" = add ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--ip= --transfer-ip= --tsig --ohne-tsig" -- "$cur"))
    elif [ "$prev" = waechter ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status einrichten pruefen test check kanal an aus entfernen hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "$prev" in check) COMPREPLY=($(compgen -W "liste add entfernen" -- "$cur")) ;; kanal) COMPREPLY=($(compgen -W "discord ntfy entfernen" -- "$cur")) ;;
                        einrichten) COMPREPLY=($(compgen -W "--ziel= --ip= --standard" -- "$cur")) ;; pruefen) COMPREPLY=($(compgen -W "--leise" -- "$cur")) ;; esac
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [ "${COMP_WORDS[2]:-}" = check ] && [ "${COMP_WORDS[3]:-}" = add ] && [ "$COMP_CWORD" -eq 5 ]; then
        COMPREPLY=($(compgen -W "https antwort status tcp smtp tls dns" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [ "${COMP_WORDS[2]:-}" = kanal ] && [ "$prev" = entfernen ]; then
        COMPREPLY=($(compgen -W "discord ntfy" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = waechter ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--ziel= --ip= --standard --leise --ja" -- "$cur"))
    elif [ "$prev" = sylvan ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update import zugang remove" -- "$cur"))
    elif [ "$prev" = musik-login ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "neu aus" -- "$cur"))
    elif [ "$prev" = pelican ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs theme sso grenzen subuser-picker" -- "$cur"))
    elif [ "$prev" = theme ] || [ "$prev" = subuser-picker ] && [ "${COMP_WORDS[1]:-}" = pelican ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "$prev" = docs ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs admin quota office sso theme" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = docs ] && [ "$COMP_CWORD" -eq 3 ]; then
        case "$prev" in admin) COMPREPLY=($(compgen -W "add entfernen liste" -- "$cur")) ;; office) COMPREPLY=($(compgen -W "an aus status" -- "$cur")) ;; sso) COMPREPLY=($(compgen -W "nur offen status" -- "$cur")) ;; esac
    elif [ "$prev" = mastodon ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs admin register theme" -- "$cur"))
    elif [ "$prev" = mastodon ] && [ "${COMP_WORDS[2]:-}" = register ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "zu antrag offen" -- "$cur"))
    elif [ "$prev" = theme ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "$prev" = firewall ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status auf zu sync pelican" -- "$cur"))
    elif [ "$prev" = firewall ] && [ "${COMP_WORDS[2]:-}" = pelican ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
    elif [ "$prev" = firewall ] && [[ "${COMP_WORDS[2]:-}" =~ ^(auf|zu)$ ]] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "tcp udp beide" -- "$cur"))
    elif [ "$prev" = admin-geraet ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "neu liste sperren" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = admin-geraet ] && [ "${COMP_WORDS[2]:-}" = neu ] && [ "$COMP_CWORD" -ge 4 ]; then
        COMPREPLY=($(compgen -W "handy uhr --name= --tage= --rechte= --uhr-gefaehrlich" -- "$cur"))
    elif [ "$prev" = sshkey ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status add list remove lock unlock" -- "$cur"))
    elif [ "$prev" = speicher ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status einrichten test an aus bereich entfernen hilfe" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "$prev" = bereich ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste an aus" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [ "${COMP_WORDS[2]:-}" = bereich ] && [ "$COMP_CWORD" -eq 4 ]; then
        COMPREPLY=($(compgen -W "alle fdroid mastodon-medien pelican-backups" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = speicher ] && [[ "$cur" == -* ]]; then
        COMPREPLY=($(compgen -W "--host= --user= --port= --pfad= --cache= --cache-max= --ja --lokal-behalten --hintergrund --trotzdem --uebernehmen" -- "$cur"))
    elif [ "$prev" = cloud ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "ziele status einrichten neu aendern test jetzt liste an aus entfernen" -- "$cur"))
    elif [ "$prev" = postfach ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status test an aus" -- "$cur"))
    elif [ "$prev" = mail ] && [ "${COMP_WORDS[2]:-}" = programme ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus" -- "$cur"))
    elif [ "$prev" = mail ] && [ "${COMP_WORDS[2]:-}" = webmail ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "status an aus update" -- "$cur"))
    elif [ "$prev" = mail ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status an aus init dns check test-ausgang relay virenscan sperrlisten programme webmail" -- "$cur"))
    elif [ "$prev" = instagram ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status schluessel update zugang aus" -- "$cur"))
    elif { [ "$prev" = socialapi ] || [ "$prev" = webcache ]; } && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update zugang remove reddit @SA_QUELLEN@" -- "$cur"))
    elif [ "$COMP_CWORD" -eq 4 ] && [ "${COMP_WORDS[2]}" = reddit ] && { [ "${COMP_WORDS[1]}" = socialapi ] || [ "${COMP_WORDS[1]}" = webcache ]; }; then
        COMPREPLY=($(compgen -W "neu hot top --nsfw" -- "$cur"))
    elif [ "$COMP_CWORD" -eq 3 ] && { [ "${COMP_WORDS[1]}" = socialapi ] || [ "${COMP_WORDS[1]}" = webcache ]; } && [[ " @SA_QUELLEN@ " == *" ${COMP_WORDS[2]} "* ]]; then
        case "${COMP_WORDS[2]}" in redgifs) COMPREPLY=($(compgen -W "an aus besitzerin alle status suche creator tags gif" -- "$cur")) ;;
                        fxtwitter) COMPREPLY=($(compgen -W "an aus besitzerin alle status konto post" -- "$cur")) ;;
                        pixiv) COMPREPLY=($(compgen -W "an aus besitzerin status zugang" -- "$cur")) ;;
                        *) COMPREPLY=($(compgen -W "an aus besitzerin alle status" -- "$cur")) ;; esac
    elif [ "$prev" = mcp ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update token deploykey remove" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = mcp ] && [ "$prev" = token ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "neu liste sperren" -- "$cur"))
    elif [ "$prev" = fdroid ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status init update aus" -- "$cur"))
    elif [ "$prev" = versionen ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "liste pruefen update" -- "$cur"))
    elif [ "$prev" = update ] && [ "${COMP_WORDS[1]:-}" = versionen ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "alle mastodon mailcow pelican-panel pelican-wings composer phpmyadmin roundcube rclone" -- "$cur"))
    elif [ "$prev" = freigabe ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status geraete geraet" -- "$cur"))
    elif [ "${COMP_WORDS[1]:-}" = freigabe ] && [ "$prev" = geraet ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "liste add entfernen" -- "$cur"))
    elif [ "$prev" = pma ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status update rollback remove" -- "$cur"))
    elif [ "$prev" = login ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "liste entsperren passwort 2fa-aus aktivieren" -- "$cur"))
    else
        COMPREPLY=($(compgen -W "--yes --no-tls --only= --skip= --warten= --rolle=panel --rolle=social --daten-loeschen --zugang-loeschen --von= --kommentar= --force --neu --unsigned --db= --files= --from= --src-db= --src-user= --src-port=" -- "$cur"))
    fi
}
complete -o nospace -F _ghostnode ghostnode
EOF
        sed -i "s/@SA_QUELLEN@/$(sa_source_ids | sed 's/ *$//')/g" /etc/bash_completion.d/ghostnode   # Quellen der Social API aus der Tabelle SA_SOURCES
    fi
}

# ---------------------------------------------------------------- Optionen
CMD=${1:-help}; [ $# -gt 0 ] && shift
case "$CMD" in -h|--help|help|hilfe|'?') show_help; exit 0 ;; esac
_gn_a=(); for _a in "$@"; do case "$_a" in --warten=*) GN_LOCK_WAIT=${_a#--warten=} ;; *) _gn_a+=("$_a") ;; esac; done   # S1: Wartezeit der globalen Sperre (gilt für jeden Befehl)
set -- ${_gn_a[@]+"${_gn_a[@]}"}; unset _gn_a _a
ARGS=("$@")
AUTO_RUN=0; GN_ALLOW_UNSIGNED=${GN_ALLOW_UNSIGNED:-0}; YES=0; NO_TLS=0; ONLY=""; SKIP=""; ROLLE_OPT=""; _rolle_next=0; MIG_DB=""; MIG_FILES=""; MIG_FROM=""; MIG_SRC_DB=""; MIG_SRC_USER=""; MIG_SRC_PORT=3306
for a in "$@"; do
    case "$a" in
        --yes|-y) YES=1 ;;
        --no-tls) NO_TLS=1 ;;
        --only=*) ONLY=${a#--only=} ;;
        --skip=*) SKIP=${a#--skip=} ;;
        --db=*) MIG_DB=${a#--db=} ;;
        --files=*) MIG_FILES=${a#--files=} ;;
        --from=*) MIG_FROM=${a#--from=} ;;
        --src-db=*) MIG_SRC_DB=${a#--src-db=} ;;
        --src-user=*) MIG_SRC_USER=${a#--src-user=} ;;
        --src-port=*) MIG_SRC_PORT=${a#--src-port=} ;;
        --force|--neu) ;;   # für olddb
        --auto) AUTO_RUN=1 ;;   # 9.4: vom Cron (Auto-Update) – nur mit eingerichteter Signaturprüfung
        --unsigned) [ -t 0 ] || die "--unsigned nur im Terminal (von Hand)."; GN_ALLOW_UNSIGNED=1 ;;   # 9.4: bewusst ohne Signaturprüfung aktualisieren
        --rolle=*) ROLLE_OPT=${a#--rolle=} ;;   # install --rolle=panel|social → zusätzlich Gameserver-Panel (Pelican) bzw. Mastodon
        --rolle) _rolle_next=1 ;;
        -h|--help) show_help; exit 0 ;;
        *) if [ "$_rolle_next" = 1 ]; then ROLLE_OPT=$a; _rolle_next=0; continue; fi
           [ "$CMD" = pelican ] && continue
           [ "$CMD" = sso ] && continue        # status|admin-sync
           [ "$CMD" = cloud ] && continue      # Unterbefehl, --zugang-loeschen, neu/aendern-Optionen
           case "$CMD" in speicher|zusatzspeicher) continue ;; esac   # status|einrichten --host= --user=|test|an|aus|bereich an|aus NAME|alle --ja …
           [ "$CMD" = backup ] && continue     # einstellen --tage= --zeit= | pruefen
           [ "$CMD" = mastodon ] && continue   # Unterbefehl, @name, E-Mail, --daten-loeschen, --host=
           [ "$CMD" = postfach ] && continue   # status|test ID|an|aus
           [ "$CMD" = mailcow ] && continue    # status|install|update|sync|import|umschalten|domain list|add D|zurueck|logs|remove
           case "$CMD" in sylvan|sylvanclub|woltlab|forum|zugang|zugaenge|notzugang) continue ;; esac   # status|install|import|zugang|remove, --domain=, --dateien=, --datenbank=
           case "$CMD" in dns|nameserver) continue ;; esac
           case "$CMD" in docs|dokumente|cryptpad) continue ;; esac   # status|install --domain= --sandbox=|admin add KEY|quota MB --upload=|office an --lizenz-ok|sso nur|offen
           case "$CMD" in waechter|watchdog) continue ;; esac   # einrichten --ziel= --ip= --standard|pruefen --leise|check add NAME TYP ZIEL|entfernen --ja …   # status|install|domain add D|eintrag add D NAME TYP WERT|… --ns1= --ttl= --datei= --namen= --aktivieren
           [ "$CMD" = mail ] && continue       # 9.7: an|aus|dns|check [--leise]|relay an|aus|auto …
           [ "$CMD" = instagram ] && continue   # status|schluessel|update|zugang|aus
           [ "$CMD" = fdroid ] && continue   # status|init|update|aus
           case "$CMD" in versionen|versions) continue ;; esac   # liste|pruefen [--leise]|update WERKZEUG|alle [--ja]
           [ "$CMD" = socialapi ] && continue   # status|install|update|zugang|remove|reddit-direkt …|redditapis …
           [ "$CMD" = webcache ] && continue    # Alias von socialapi
           [ "$CMD" = mcp ] && continue         # status|install|update|token neu NAME --nur-lesen|token liste|token sperren ID|deploykey|remove
           case "$CMD" in avatare|avatar|profilbilder|bann|banne|social-api|admin-geraete|admin-device) continue ;; esac   # 9.6: Unterbefehle status|sync …
           [ "$CMD" = admin-geraet ] && continue   # neu|liste|sperren @konto handy|uhr --name= --tage= --rechte= --uhr-gefaehrlich
           case "$CMD" in freigabe|freigaben) continue ;; esac
           case "$CMD" in ui-katalog|ui-status|logs|protokolle) continue ;; esac   # logs DIENST --zeilen=N (Block „gn-uikatalog“)   # status|geraete|geraet add|entfernen <fingerabdruck>
           [ "$CMD" = firewall ] && continue   # 9.8: auf|zu PORT PROTO [kommentar] --von=CIDR --kommentar=… | sync | tick | pelican an|aus
           [ "$CMD" = login ] || [ "$CMD" = musik-login ] || [ "$CMD" = script ] || [ "$CMD" = sshkey ] || [ "$CMD" = pma ] || [ "$CMD" = agent-2fa ] || [ "$CMD" = superuser ] || [ "$CMD" = superusers ] || die "Unbekannte Option: $a (Hilfe: --help)" ;;   # login: Unterbefehl + Benutzername
    esac
done
want() {   # want <teil> → läuft dieser Teil?
    local p=$1
    [[ ",$SKIP," == *",$p,"* ]] && return 1
    [ -z "$ONLY" ] && return 0
    [[ ",$ONLY," == *",$p,"* ]]
}

# ---------------------------------------------------------------- globale Sperre (S1)
# Befehle, die etwas verändern, laufen nie gleichzeitig: flock auf $GN_LOCK_FILE (fd 200), frei beim Ende des Prozesses.
# Ein zweiter Lauf wartet bis zu GN_LOCK_WAIT Sekunden (--warten=SEK, Standard 600) und bricht dann mit Code 75 ab („läuft schon“).
# Selbst-Update (exec) und Aufrufe aus einem gesperrten Lauf erben fd 200 und damit die Sperre – kein Warten auf sich selbst.
GN_LOCK_FILE=${GN_LOCK_FILE:-/run/ghostnode.lock}
GN_LOCK_FD=200
gn_lock_readonly() {   # 0 = Befehl liest nur (keine Sperre) – feste Liste, alles andere sperrt
    local sub=${ARGS[0]:-}
    case "$CMD" in
        -h|--help|help|hilfe|'?'|check|bericht|report|crons|scripts|ui-katalog|ui-status|logs|protokolle) return 0 ;;
        waechter|watchdog) case "$sub" in ''|status|pruefen|prüfen|run|hilfe|help|liste|list) return 0 ;; esac; return 1 ;;
    esac
    case "$sub" in status|liste|list|ziele|targets|logs|log) return 0 ;; esac
    case "$CMD:$sub" in
        versionen:pruefen|versionen:check|versions:pruefen|versions:check|dns:pruefen|dns:prüfen|dns:check|nameserver:pruefen|nameserver:prüfen|nameserver:check) return 0 ;;
        backup:pruefen|backup:prüfen|backup:verify|mail:check|mail:pruefen|mail:prüfen|mailserver:check|mailserver:pruefen|mailserver:prüfen) return 0 ;;
    esac
    return 1
}
gn_lock_tick() {   # 0 = regelmäßiger Hintergrund-Lauf (Agent/Wächter, jede Minute): bei laufender Sperre still überspringen statt warten
    local a
    case "$CMD:${ARGS[0]:-}" in dns:export|nameserver:export|speicher:waechter|zusatzspeicher:waechter|sso:admin-sync|firewall:tick|fw:tick) return 0 ;; esac
    for a in "${ARGS[@]}"; do [ "$a" = auto ] && return 0; done   # mastodon/avatare/bann auto, pelican grenzen auto, mastodon sperrliste auto
    return 1
}
gn_lock_info() {   # wer hält die Sperre? „PID 123: update, seit 04:41“
    local pid c t
    read -r pid c t < "$GN_LOCK_FILE" 2>/dev/null || true
    [[ "${pid:-}" =~ ^[0-9]+$ ]] || { echo "unbekannt"; return 0; }
    printf 'PID %s: %s, seit %s%s' "$pid" "${c:-?}" "$( [[ "${t:-}" =~ ^[0-9]+$ ]] && date -d "@$t" '+%H:%M' 2>/dev/null || echo '?')" \
        "$(kill -0 "$pid" 2>/dev/null || echo ' – Prozess beendet, ein von ihm gestarteter Prozess hält die Sperre noch')"
}
gn_lock() {   # globale Sperre für verändernde Befehle holen (Lesebefehle: sofort zurück)
    gn_lock_readonly && return 0
    command -v flock >/dev/null 2>&1 || { echo "⚠ flock fehlt (util-linux) – ohne globale Sperre weiter." >&2; return 0; }
    local w=${GN_LOCK_WAIT:-}
    if [ -z "$w" ]; then if gn_lock_tick; then w=0; else w=600; fi; fi
    [[ "$w" =~ ^[0-9]{1,6}$ ]] || die "--warten=SEK bzw. GN_LOCK_WAIT: Sekunden als Zahl (0 = nicht warten), nicht „$w“."
    # geerbt: Selbst-Update per exec, migrate → install, oder ein Aufruf aus einem gesperrten Lauf (gleiche offene Datei = Sperre schon unser)
    if [ -e "/proc/$$/fd/$GN_LOCK_FD" ] && [ "/proc/$$/fd/$GN_LOCK_FD" -ef "$GN_LOCK_FILE" ] && flock -n "$GN_LOCK_FD" 2>/dev/null; then return 0; fi
    if [ -L "$GN_LOCK_FILE" ]; then die "Sperrdatei $GN_LOCK_FILE ist eine Verknüpfung – bitte prüfen und löschen."; fi
    if ! { ( umask 077; : >> "$GN_LOCK_FILE" ) && exec 200<> "$GN_LOCK_FILE"; } 2>/dev/null; then
        echo "⚠ Sperrdatei $GN_LOCK_FILE nicht nutzbar – ohne globale Sperre weiter." >&2; return 0
    fi
    chmod 600 "$GN_LOCK_FILE" 2>/dev/null || true   # nur root öffnet sie – sonst könnte ein Benutzer die Sperre dauerhaft festhalten
    if ! flock -n "$GN_LOCK_FD"; then
        if [ "$w" = 0 ] && [ -z "${GN_LOCK_WAIT:-}" ]; then echo "Übersprungen: ein anderer ghostnode-Lauf ist aktiv ($(gn_lock_info))."; exit 0; fi
        [ "$w" = 0 ] || echo "⏳ Ein anderer ghostnode-Lauf ist aktiv ($(gn_lock_info)) – warte bis zu $w s (Strg+C bricht ab) …" >&2
        if ! flock -w "$w" "$GN_LOCK_FD"; then
            echo "${c_err}✖ ghostnode läuft schon ($(gn_lock_info)) – nach $w s Wartezeit abgebrochen, nichts geändert. Später erneut versuchen oder länger warten: --warten=SEK${c_0}" >&2
            exit 75
        fi
        echo "  ${c_ok}✔${c_0} Sperre frei – weiter." >&2
    fi
    printf '%s %s %s\n' "$$" "$CMD${ARGS[0]:+ ${ARGS[0]}}" "$(date +%s)" > "$GN_LOCK_FILE"
    return 0
}

[ "$(id -u)" = 0 ] || die "Bitte als root ausführen (sudo bash $0 $CMD)."
. /etc/os-release 2>/dev/null || die "Unbekanntes System."
case "${ID:-}" in debian|ubuntu) ;; *) die "Nur Debian/Ubuntu werden unterstützt (gefunden: ${PRETTY_NAME:-?})." ;; esac
export DEBIAN_FRONTEND=noninteractive

# Läuft systemd? (In Containern ohne systemd werden Dienste mit „service“ bzw. direkt gestartet – nur zum Testen.)
if [ -d /run/systemd/system ]; then HAS_SYSTEMD=1; else HAS_SYSTEMD=0; fi

# ---------------------------------------------------------------- Einstellungen & Geheimnisse
rand() { local s; s=$(head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9'); printf '%s' "${s:0:${1:-32}}"; }   # ohne SIGPIPE (pipefail)
conf_source_ok() {   # conf_source_ok DATEI – darf diese Einstellungsdatei als Bash geladen werden? 0 = ja; unsicher → Abbruch mit Hinweis
    # Nur Dateien, die root (bzw. dem ausführenden Benutzer, für Tests) gehören und die weder Gruppe noch Andere ändern können –
    # auch nicht über den Ordner (Datei ersetzen) oder eine Verknüpfung. Sonst könnte ein anderer Benutzer Befehle als root ausführen.
    local f=$1 me x o m
    me=$(id -u)
    [ -e "$f" ] || return 1
    for x in "$f" "$(dirname "$f")" "$(readlink -f "$f")" "$(dirname "$(readlink -f "$f")")"; do
        [ -n "$x" ] || continue
        o=$(stat -L -c '%u' -- "$x" 2>/dev/null) && m=$(stat -L -c '%a' -- "$x" 2>/dev/null) || die "Einstellungsdatei nicht lesbar: $f"
        if { [ "$o" != 0 ] && [ "$o" != "$me" ]; } || (( 8#$m & 8#022 )); then
            die "Unsichere Einstellungsdatei: $f ($x gehört uid $o, Rechte $m) – wird nicht geladen. Nur root darf sie ändern: chown root:root \"$x\"; chmod go-w \"$x\""
        fi
    done
    [ -f "$(readlink -f "$f")" ] || die "Einstellungsdatei ist keine normale Datei: $f"
    return 0
}
load_conf() {
    install -d -m 0750 "$CONF_DIR"
    if [ -f "$CONF" ] && conf_source_ok "$CONF"; then . "$CONF"; fi
    # Geheimnisse nur als Shell-Variablen, nie exportiert: sonst erbt sie jedes Kind (apt, curl, docker, composer, npm …).
    # Wer einen Wert braucht, bekommt ihn ausdrücklich (Datei 0600, stdin oder „VAR=… befehl“ nur für diesen einen Aufruf).
    if [ -f "$SECRETS" ] && conf_source_ok "$SECRETS"; then . "$SECRETS"; fi
    gn_secrets_unexport
    return 0
}
gn_secrets_unexport() {   # Exportmarke von allen Geheimnissen entfernen – auch von Werten, die schon aus der Umgebung des Aufrufers kamen
    local v
    for v in "${SECRET_VARS[@]}"; do export -n "$v" 2>/dev/null || true; done
}
ask() {   # ask VAR "Frage" [Vorgabe] [geheim]
    local var=$1 q=$2 def=${3:-} secret=${4:-} cur=${!1:-} ans
    [ -n "$cur" ] && return 0
    if [ "$YES" = 1 ] || [ ! -t 0 ]; then printf -v "$var" '%s' "$def"; return 0; fi
    if [ -n "$secret" ]; then read -r -s -p "  $q${def:+ [$def]}: " ans; echo; else read -r -p "  $q${def:+ [$def]}: " ans; fi
    printf -v "$var" '%s' "${ans:-$def}"
}
save_kv() {   # save_kv DATEI VAR... – Format VAR='wert', lesbar für bash und systemd (EnvironmentFile)
    local f=$1 v val; shift
    : > "$f.tmp"; chmod 600 "$f.tmp"
    for v in "$@"; do
        val=${!v:-}
        case "$val" in *"'"*|*$'\n'*) die "Wert für $v darf kein ' und keinen Zeilenumbruch enthalten." ;; esac
        printf "%s='%s'\n" "$v" "$val" >> "$f.tmp"
    done
    mv "$f.tmp" "$f"
}
SECRET_VARS=(HYPERATE_API_KEY DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET
             GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET SMTP_HOST SMTP_PORT SMTP_USER SMTP_PASS SMTP_FROM STATUS_WEBHOOK
             REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET OPENRSS_TOKEN TWITCH_EXT_CLIENT_ID TWITCH_EXT_SECRET DB_PASS TURN_SECRET FTP_PASS MUMBLE_SUPW MUMBLE_PASS MUMBLE_ICE_SECRET MUMBLE_LOCK_PASS GN_VOICE_AUTH_SECRET GN_VOICE_SYNC_SECRET BOT_SSO_SECRET OLD_DB_PASS LIVE_SECRET GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET LAVALINK_PASSWORD YT_REFRESH_TOKEN GN_KOFI_TOKEN GN_GIST_TOKEN)
CONF_VARS=(ROLE RUN_MODE DOMAIN LE_EMAIL WEB_DIR DB_ENGINE DB_NAME DB_USER HR_HOST BOT_HOST TURN_HOST VOICE_HOST HR_UPSTREAM BOT_UPSTREAM FTP_USER TZ_NAME OLD_DB_HOST OLD_DB_PORT OLD_DB_NAME OLD_DB_USER OLD_DB_MIRROR AUTO_UPDATE YT_OAUTH HSTS_SUBDOMAINS LAVALINK_VERSION LAVALINK_SHA256)

ask_config() {
    step "Einstellungen"
    ask ROLE      "Rolle: alles (Webseite + Dienste hier) oder dienste (Webseite bleibt auf Plesk)" "alles"
    ask DOMAIN    "Haupt-Domain der Webseite" "ghostnode-labs.dev"
    ask LE_EMAIL  "E-Mail für Let's Encrypt (Ablauf-Warnungen)" ""
    if [ "$ROLE" = alles ]; then
        ask WEB_DIR   "Verzeichnis der Webseite" "/var/www/ghostnode"
        ask DB_ENGINE "Datenbank: mariadb oder sqlite" "mariadb"
        if [ "$DB_ENGINE" = mariadb ]; then
            ask OLD_DB_HOST "Alte MySQL übernehmen (z. B. Plesk) – Adresse des alten Datenbank-Servers (leer = keine)" ""
            if [ -n "$OLD_DB_HOST" ]; then
                ask OLD_DB_PORT   "… Port" "3306"
                ask OLD_DB_NAME   "… Name der alten Datenbank" ""
                ask OLD_DB_USER   "… Benutzer der alten Datenbank" ""
                ask OLD_DB_MIRROR "Alte MySQL danach als Backup nutzen (jede Nacht die neue Datenbank dorthin spiegeln)? j/n" "j"
                case "$OLD_DB_MIRROR" in j|J|ja|y|yes|1) OLD_DB_MIRROR=1 ;; *) OLD_DB_MIRROR=0 ;; esac
                [ -n "$OLD_DB_NAME" ] && [ -n "$OLD_DB_USER" ] || die "Für die alte MySQL bitte Name und Benutzer angeben."
            fi
        fi
    fi
    ask AUTO_UPDATE "Automatische Updates von GitHub jede Nacht (Webseite, Bot, HypeRate, dieses Script)? 1/0" "1"
    ask HR_HOST    "Adresse der HypeRate-Weiterleitung" "hr.$DOMAIN"
    ask BOT_HOST   "Adresse des Discord-Bot-Dashboards" "discord.$DOMAIN"
    ask TURN_HOST  "Adresse des TURN-Servers (Anrufe)" "turn.$DOMAIN"
    ask VOICE_HOST "Adresse des Mumble-Servers" "voice.$DOMAIN"
    RUN_MODE=${RUN_MODE:-systemd}   # Weiterleitung & Bot laufen als eigene Dienste (keine Pterodactyl-Eggs mehr; egg nur noch per RUN_MODE=egg)
    if [ "$RUN_MODE" = egg ]; then
        ask HR_UPSTREAM  "Zuweisung des HypeRate-Servers im Panel (IP:Port, am besten 127.0.0.1:…)" "127.0.0.1:$HR_PORT"
        ask BOT_UPSTREAM "Zuweisung des Bot-Servers im Panel (IP:Port)" "127.0.0.1:$BOT_PORT"
    fi
    ask TZ_NAME   "Zeitzone" "Europe/Berlin"
    WEB_DIR=${WEB_DIR:-/var/www/ghostnode}; DB_ENGINE=${DB_ENGINE:-mariadb}
    DB_NAME=${DB_NAME:-ghostnode}; DB_USER=${DB_USER:-ghostnode}; FTP_USER=${FTP_USER:-poster}
    case "$ROLE" in dienste|alles) ;; *) die "Rolle muss dienste oder alles sein." ;; esac
    case "$RUN_MODE" in egg|systemd) ;; *) die "Betriebsart muss egg oder systemd sein." ;; esac
    case "$DB_ENGINE" in mariadb|sqlite) ;; *) die "Datenbank muss mariadb oder sqlite sein." ;; esac
    if [ "$RUN_MODE" = egg ]; then for u in "$HR_UPSTREAM" "$BOT_UPSTREAM"; do [[ "$u" =~ ^[0-9.]+:[0-9]{2,5}$ ]] || die "Zuweisung ungültig: $u (Form 127.0.0.1:18091)"; done; fi
    apply_role
    [[ "$DOMAIN" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || die "Domain ungültig: $DOMAIN"
    save_kv "$CONF" "${CONF_VARS[@]}"; chmod 640 "$CONF"
    ok "gespeichert in $CONF"
}
ask_secrets() {
    step "Schlüssel (leer lassen = Funktion bleibt aus, später mit „$0 secrets“ nachtragen)"
    [ "$RUN_MODE" = egg ] && ok "Weiterleitung & Bot laufen in Pterodactyl – ihre Schlüssel trägst du dort in den Egg-Variablen ein."
    if want hr && [ "$RUN_MODE" = systemd ]; then ask HYPERATE_API_KEY "HypeRate-API-Key" "" s; fi
    if want bot && [ "$RUN_MODE" = systemd ]; then
        ask DISCORD_TOKEN         "Discord-Bot-Token" "" s
        ask DISCORD_APP_ID        "Discord-Application-ID" ""
        ask DISCORD_GUILD_ID      "Discord-Server-ID (optional)" ""
        ask RELEASE_CHANNEL_ID    "Kanal-ID für Release-Meldungen (optional)" ""
        ask DISCORD_CLIENT_SECRET "OAuth2-Client-Secret für das Bot-Dashboard" "" s
    fi
    if want web; then
        ask GN_DISCORD_CLIENT_ID     "Discord-Client-ID für „Mit Discord anmelden“ auf der Webseite (optional, sonst im Admin)" ""
        ask GN_DISCORD_CLIENT_SECRET "… und das zugehörige Client-Secret" "" s
        ask STATUS_WEBHOOK           "Status-Webhook (z. B. Discord, optional)" ""
        ask GN_BUNGIE_KEY            "Bungie-API-Key (D2 Nexus: Anmeldung + Webseite, optional)" "" s
        ask GN_BUNGIE_CLIENT_ID      "… Bungie-OAuth-Client-ID" ""
        ask GN_BUNGIE_CLIENT_SECRET  "… Bungie-OAuth-Client-Secret" "" s
        ask GN_KOFI_TOKEN            "Ko-fi-Verification-Token für die VIP-Listen (optional, Ko-fi → Webhooks)" "" s
        ask GN_GIST_TOKEN            "GitHub-Token nur mit Recht „Gists“ für den VIP-Gist-Spiegel (optional)" "" s
    fi
    if want mail; then
        ask SMTP_HOST "SMTP-Server für E-Mails (leer = kein Mailversand)" ""
        if [ -n "${SMTP_HOST:-}" ]; then
            ask SMTP_PORT "SMTP-Port (587 = STARTTLS, 465 = TLS)" "587"
            ask SMTP_USER "SMTP-Benutzer" ""
            ask SMTP_PASS "SMTP-Passwort" "" s
            ask SMTP_FROM "Absender-Adresse" "noreply@$DOMAIN"
        fi
    fi
    if [ -n "${OLD_DB_HOST:-}" ]; then ask OLD_DB_PASS "Passwort der alten MySQL ($OLD_DB_USER@$OLD_DB_HOST)" "" s; fi
    if want voice && [ "$PTERO" = 0 ]; then ask MUMBLE_PASS "Mumble-Serverpasswort (leer = zufällig und niemandem bekannt – Anmeldung nur mit GhostNode-Konto)" "" s; fi
    DB_PASS=${DB_PASS:-$(rand 32)}; TURN_SECRET=${TURN_SECRET:-$(rand 48)}; FTP_PASS=${FTP_PASS:-$(rand 20)}; MUMBLE_SUPW=${MUMBLE_SUPW:-$(rand 24)}; BOT_SSO_SECRET=${BOT_SSO_SECRET:-$(rand 48)}; LAVALINK_PASSWORD=${LAVALINK_PASSWORD:-$(rand 40)}; LIVE_SECRET=${LIVE_SECRET:-$(rand 48)}
    voice_secrets_gen
    save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ok "gespeichert in $SECRETS (nur root lesbar)"
}
voice_secrets_gen() {   # Voice 2.0: nur erzeugen, was fehlt (idempotent) – Token-Schlüssel ≠ Abgleich-Schlüssel, Ice-Geheimnis, unbekanntes Serverpasswort
    GN_VOICE_AUTH_SECRET=${GN_VOICE_AUTH_SECRET:-$(rand 48)}
    GN_VOICE_SYNC_SECRET=${GN_VOICE_SYNC_SECRET:-$(rand 48)}
    while [ "$GN_VOICE_SYNC_SECRET" = "$GN_VOICE_AUTH_SECRET" ]; do GN_VOICE_SYNC_SECRET=$(rand 48); done
    MUMBLE_ICE_SECRET=${MUMBLE_ICE_SECRET:-$(rand 48)}
    MUMBLE_LOCK_PASS=${MUMBLE_LOCK_PASS:-$(rand 40)}
}
voice_secrets_ensure() {   # bei „update“: fehlende Voice-Schlüssel erzeugen und speichern (vorhandene bleiben unverändert)
    if [ -n "${GN_VOICE_AUTH_SECRET:-}" ] && [ -n "${GN_VOICE_SYNC_SECRET:-}" ] && [ "$GN_VOICE_AUTH_SECRET" != "$GN_VOICE_SYNC_SECRET" ] \
        && [ -n "${MUMBLE_ICE_SECRET:-}" ] && [ -n "${MUMBLE_LOCK_PASS:-}" ]; then return 0; fi
    voice_secrets_gen
    save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ok "Voice-Schlüssel erzeugt (in $SECRETS, nur root lesbar)"
}

# ---------------------------------------------------------------- Hilfen
svc() {   # svc start|restart|enable|reload NAME
    local act=$1 name=$2
    if [ "$HAS_SYSTEMD" = 1 ]; then
        case "$act" in
            enable) systemctl enable --now "$name" >/dev/null 2>&1 || systemctl restart "$name" ;;
            *) systemctl "$act" "$name" ;;
        esac
    else
        case "$act" in enable) act=restart ;; esac
        if [ -x "/etc/init.d/$name" ]; then service "$name" "$act" >/dev/null 2>&1 200>&- || service "$name" start >/dev/null 2>&1 200>&- || true   # Dienste erben die globale Sperre nicht
        elif declare -F "nosd_$act" >/dev/null; then "nosd_$act" "$name"; fi
    fi
}
is_active() {
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl is-active --quiet "$1"; return; fi
    case "$1" in
        ghostnode-hr|ghostnode-bot) [ -f "/run/$1.pid" ] && kill -0 "$(cat "/run/$1.pid")" 2>/dev/null ;;
        *) service "$1" status >/dev/null 2>&1 ;;
    esac
}
# ohne systemd: eigene Node-Dienste direkt starten (nur Testbetrieb)
nosd_restart() {
    local name=$1 dir env
    case "$name" in
        ghostnode-hr)  dir=/opt/ghostnode/hyperate-relay; env=$CONF_DIR/hr.env; file=app.js ;;
        ghostnode-bot) dir=/opt/ghostnode/discord-bot;    env=$CONF_DIR/bot.env; file=bot.js ;;
        ghostnode-live) dir=/opt/ghostnode/live;          env=$CONF_DIR/live.env; file=live.js ;;
        *) return 0 ;;
    esac
    [ -f "/run/$name.pid" ] && kill "$(cat "/run/$name.pid")" 2>/dev/null || true
    conf_source_ok "$env" || return 0; ( set -a; . "$env"; set +a; cd "$dir" && exec runuser -u "$APP_USER" -- node "$file" ) >>"/var/log/$name.log" 2>&1 200>&- &   # 200>&-: Dienst erbt die globale Sperre nicht
    echo $! > "/run/$name.pid"
}
nosd_start() { nosd_restart "$1"; }
php_ver() { php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'; }
public_ip() { ip -4 route get 1.1.1.1 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -1; }
dns_ok() {   # zeigt der Name auf diesen Server?
    local name=$1 ip; ip=$(getent ahostsv4 "$name" 2>/dev/null | awk 'NR==1{print $1}')
    [ -n "$ip" ] || return 1
    ip -4 addr | grep "inet $ip/" >/dev/null && return 0
    # hinter NAT: öffentliche IP vergleichen (nur wenn erreichbar)
    local pub; pub=$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || true)
    [ -n "$pub" ] && [ "$pub" = "$ip" ]
}
git_as() { runuser -u "$APP_USER" -- git "$@"; }

gn_modul_ok 02-sec94.sh && . "$GN_MOD_DIR/02-sec94.sh"   # gn-sec94
# von Hand (nicht --auto) und ohne eingerichtete Schlüssel: wie bisher ohne Signaturprüfung (mit Hinweis); Cron-Läufe nie
if [ "$AUTO_RUN" != 1 ] && ! signing_configured; then GN_ALLOW_UNSIGNED=1; fi
# 9.6 (Besitzerin, 2026-12-04): root, von Hand im Terminal über SSH, und der SSH-Server erlaubt NUR Schlüssel (keine Passwörter) →
# „ghostnode update“ ohne --unsigned. Cron/Agent (--auto, kein Terminal) prüfen weiter immer die Signatur.
ssh_key_only_session() {
    [ "$(id -u)" = 0 ] && [ -t 0 ] && [ "$AUTO_RUN" != 1 ] || return 1
    [ -n "${SSH_CONNECTION:-}${SSH_CLIENT:-}" ] || return 1
    local t; t=$(sshd -T 2>/dev/null | tr 'A-Z' 'a-z') || return 1
    grep -qx 'passwordauthentication no' <<<"$t" && grep -qx 'kbdinteractiveauthentication no' <<<"$t"
}
if [ "$GN_ALLOW_UNSIGNED" != 1 ] && [ "$CMD" = update ] && ssh_key_only_session; then
    GN_ALLOW_UNSIGNED=1; GN_UNSIGNED_WHY="Anmeldung als root per SSH-Schlüssel erkannt (Passwörter am SSH-Server aus) – ohne Signaturprüfung"
fi

# ---------------------------------------------------------------- Umgebung erkennen (Pterodactyl, nginx, MySQL)
FRONT=apache; PTERO=0; WINGS_API=""; WINGS_SFTP=""
detect_env() {
    { [ -d /var/www/pterodactyl ] || [ -f /etc/pterodactyl/config.yml ] || [ -x /usr/local/bin/wings ]; } && PTERO=1
    if [ -f /etc/pterodactyl/config.yml ]; then
        WINGS_API=$(awk '/^api:/{a=1;next} a&&/^[^ ]/{a=0} a&&/^  port:/{print $2; exit}' /etc/pterodactyl/config.yml)
        WINGS_SFTP=$(awk '/bind_port:/{print $2; exit}' /etc/pterodactyl/config.yml)
    fi
    [ "$PTERO" = 1 ] && { WINGS_API=${WINGS_API:-8080}; WINGS_SFTP=${WINGS_SFTP:-2022}; }
    # nginx belegt schon 80/443 (z. B. Pterodactyl-Panel) – oder wir haben schon im nginx-Modus eingerichtet → nginx bleibt vorne
    if ss -ltnpH 2>/dev/null | awk '$4 ~ /:(80|443)$/' | grep '"nginx"' >/dev/null || [ -f /etc/nginx/sites-available/ghostnode.conf ]; then FRONT=nginx; fi
    return 0
}
# Rolle „dienste“: Webseite bleibt auf Plesk → Teile der Webseite auslassen, nginx vorne
apply_role() {
    ROLE=${ROLE:-alles}; RUN_MODE=${RUN_MODE:-systemd}; VOICE_HOST=${VOICE_HOST:-voice.${DOMAIN:-example.org}}
    if [ "$ROLE" = dienste ]; then SKIP="${SKIP:+$SKIP,}web,db,ftp,mail"; fi
    FRONT=nginx   # immer nginx als Reverse Proxy vorne (80/443, TLS) – Webseite (Apache intern), Bot, HypeRate dahinter
    return 0
}
port_owner() { { ss -ltnupH "sport = :$1" 2>/dev/null | grep -o 'users:(("[^"]*"' | head -1 | cut -d'"' -f2; } || true; }
need_port() {   # need_port PORT ERLAUBTE_PROZESSE... → abbrechen, wenn ein fremdes Programm den Port belegt
    local p=$1 who; shift; who=$(port_owner "$p")
    [ -z "$who" ] && return 0
    for a in "$@"; do [ "$who" = "$a" ] && return 0; done
    die "Port $p ist schon von „$who“ belegt (Spielserver? anderes Programm?). Bitte freigeben oder den Teil mit --skip=… auslassen."
}
# Pakete installieren, ohne dass sich der Dienst sofort startet (Apache neben nginx würde sonst um Port 80 kämpfen)
install_quiet() {
    local made=0
    [ -e /usr/sbin/policy-rc.d ] || { printf '#!/bin/sh\nexit 101\n' > /usr/sbin/policy-rc.d; chmod 755 /usr/sbin/policy-rc.d; made=1; }
    apt-get install -y -qq "$@" >/dev/null; local rc=$?
    [ "$made" = 1 ] && rm -f /usr/sbin/policy-rc.d
    return $rc
}

# ---------------------------------------------------------------- Teile
base_packages() {
    step "System & Pakete"
    local i=0
    while { command -v fuser >/dev/null && fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock >/dev/null 2>&1; } || pgrep -x 'apt|apt-get|dpkg|unattended-upgr' >/dev/null; do
        [ $i = 0 ] && echo "  … warte auf laufende System-Updates"; i=$((i+1)); [ $i -gt 120 ] && die "Paketverwaltung blockiert."; sleep 5
    done
    find /var/lib/dpkg/updates -type f -size 0 -delete 2>/dev/null || true
    [ -z "$(ls -A /var/lib/dpkg/updates 2>/dev/null)$(dpkg --audit 2>/dev/null)" ] || { dpkg --configure -a && apt-get -f install -y -qq >/dev/null; } || die "Paketverwaltung defekt – „dpkg --configure -a“ von Hand ausführen."
    timedatectl set-timezone "$TZ_NAME" 2>/dev/null || ln -sf "/usr/share/zoneinfo/$TZ_NAME" /etc/localtime
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg git unzip zip acl openssl cron logrotate fonts-dejavu-core >/dev/null
    id "$APP_USER" >/dev/null 2>&1 || useradd --system --create-home --home-dir /home/$APP_USER --shell /bin/bash "$APP_USER"
    ok "Grundpakete, Benutzer „$APP_USER“, Zeitzone $TZ_NAME"
}

# NodeSource-Paketschlüssel (S4): fester Fingerabdruck des Hauptschlüssels „NSolid <nsolid-gpg@nodesource.com>“ (rsa2048, 2016-05-23).
# Stand 2026-12-06: berechnet aus https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key (gpg --show-keys), gleich bei keys.openpgp.org,
# und dieser Schlüssel signiert https://deb.nodesource.com/node_22.x/dists/nodistro/InRelease. NodeSource veröffentlicht den Fingerabdruck
# nicht ausdrücklich in seiner Anleitung (github.com/nodesource/distributions) – bei einem Schlüsselwechsel dort nachsehen und hier eintragen.
NODESOURCE_FPR=6F71F525282841EEDAF851B42F59B5F99B1BE0B4
NODESOURCE_KEY_URL=https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key
NODESOURCE_KEYRING=${NODESOURCE_KEYRING:-/etc/apt/keyrings/nodesource.gpg}
NODESOURCE_LIST=${NODESOURCE_LIST:-/etc/apt/sources.list.d/nodesource.list}
nodesource_key_ok() {   # nodesource_key_ok DATEI – genau ein Hauptschlüssel, und sein Fingerabdruck ist NODESOURCE_FPR (Datei wird nur gelesen)
    local g fprs n
    g=$(mktemp -d) || return 1
    fprs=$(GNUPGHOME=$g gpg --batch --no-tty --show-keys --with-colons "$1" 2>/dev/null \
        | awk -F: '/^pub:/ {w=1; next} /^sub:/ {w=0} /^fpr:/ && w {print toupper($10); w=0}') || true
    rm -rf "$g"
    n=$(printf '%s' "$fprs" | grep -c . || true)
    [ "$n" = 1 ] && [ "$fprs" = "$NODESOURCE_FPR" ]
}
install_node() {
    local v tmp; v=$(node -v 2>/dev/null | sed 's/^v//; s/\..*//' || true)
    if [ -n "$v" ] && [ "$v" -ge 22 ]; then ok "Node.js $(node -v) vorhanden"; return; fi
    step "Node.js 22 (NodeSource)"
    # erst laden und prüfen (Fingerabdruck), dann einbauen – bei Abweichung wird nichts geschrieben
    tmp=$(mktemp -d)
    if ! curl -fsSL -m 60 "$NODESOURCE_KEY_URL" -o "$tmp/key.asc"; then rm -rf "$tmp"; die "NodeSource-Schlüssel ließ sich nicht laden ($NODESOURCE_KEY_URL)."; fi
    if ! nodesource_key_ok "$tmp/key.asc"; then
        rm -rf "$tmp"; die "NodeSource-Schlüssel hat nicht den erwarteten Fingerabdruck $NODESOURCE_FPR – nichts eingebaut. Schlüsselwechsel? Siehe github.com/nodesource/distributions."
    fi
    gpg --batch --dearmor --yes -o "$tmp/nodesource.gpg" < "$tmp/key.asc" || { rm -rf "$tmp"; die "NodeSource-Schlüssel ließ sich nicht umwandeln."; }
    install -d -m 0755 "$(dirname "$NODESOURCE_KEYRING")"
    install -m 0644 "$tmp/nodesource.gpg" "$NODESOURCE_KEYRING"; rm -rf "$tmp"
    echo "deb [signed-by=$NODESOURCE_KEYRING] https://deb.nodesource.com/node_22.x nodistro main" > "$NODESOURCE_LIST"
    apt-get update -qq && apt-get install -y -qq nodejs >/dev/null
    ok "Node.js $(node -v)"
}

# 9.0: eigener Ed25519-Schlüssel der Webseite für Nexus-Lizenzen (Admin → 🔑 Lizenzen & Tags) – einmal erzeugen, danach nie überschreiben.
# Nur root und der Webseiten-Dienst dürfen ihn lesen; nie im Git, nie in der Datenbank (gesichert nur mit /etc/ghostnode im Server-Backup).
LIC_KEY=$CONF_DIR/nexus-lic.key
setup_lic_key() {
    local pub
    command -v php >/dev/null || { warn "Kein PHP – Lizenz-Schlüssel der Webseite später mit „$0 update“."; return 0; }
    if [ ! -s "$LIC_KEY" ]; then
        ( umask 077; php -r 'if (!function_exists("sodium_crypto_sign_seed_keypair")) exit(1); echo base64_encode(random_bytes(32)), "\n";' > "$LIC_KEY.tmp" ) \
            && [ -s "$LIC_KEY.tmp" ] && mv "$LIC_KEY.tmp" "$LIC_KEY" || { rm -f "$LIC_KEY.tmp"; warn "Lizenz-Schlüssel der Webseite konnte nicht erzeugt werden (PHP-Erweiterung sodium?)."; return 0; }
        ok "Lizenz-Schlüssel der Webseite erzeugt ($LIC_KEY)"
    fi
    chown root:"$APP_USER" "$LIC_KEY"; chmod 640 "$LIC_KEY"
    pub=$(php -r '$s = base64_decode(trim((string)file_get_contents($argv[1])), true); if (!is_string($s) || strlen($s) !== 32) exit(1); echo base64_encode(hex2bin("302a300506032b6570032100") . sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($s)));' "$LIC_KEY" 2>/dev/null) \
        || { warn "Lizenz-Schlüssel $LIC_KEY ist beschädigt – Datei prüfen (nicht einfach löschen: ausgestellte Schlüssel hängen daran)."; return 0; }
    ok "Lizenz-Schlüssel der Webseite bereit – öffentlicher Teil: $pub (in der App der Besitzerin unter 👑 Admin → 🔑 „Server-Schlüssel bestätigen“)"
}

# ---------------------------------------------------------------- phpMyAdmin (Admin → 🗄 Datenbank (phpMyAdmin), nur mit MariaDB/MySQL)
# Feste Version + Prüfsumme + Fingerabdruck des Release-Schlüssels stehen HIER (Lizenz: GPL-2.0, offizielle Dateien von files.phpmyadmin.net).
# Neue Version: PMA_VERSION und PMA_SHA256 ändern (Prüfsumme aus der offiziellen .sha256-Datei, Signatur mit gpg geprüft).
PMA_VERSION=5.2.3
PMA_SHA256=12ba1c425fa4071abbd4e7668c9ebdeac0b0755a467a6d6d5026122bb47c102b
PMA_GPG_FPR=3D06A59ECE730EB71B511C17CE752F178259BD92   # Isaac Bennetch (phpMyAdmin Release-Manager) – Hauptschlüssel
PMA_URL=${PMA_URL:-https://files.phpmyadmin.net/phpMyAdmin}
PMA_KEYRING_URL=${PMA_KEYRING_URL:-https://files.phpmyadmin.net/phpmyadmin.keyring}
PMA_BASE=/opt/ghostnode
PMA_LINK=$PMA_BASE/phpmyadmin
PMA_ENV=$CONF_DIR/pma.env                       # Pfad-Geheimnis, Sitzungsname, DB-Zugang – nur root + Webseiten-Dienst (0640 root:ghostnode)
PMA_BF=$CONF_DIR/pma-blowfish.secret            # Schlüssel für die Cookies von phpMyAdmin (einmal erzeugt, nie im Git)
PMA_STATE=/var/lib/ghostnode/pma                # sessions/ (Anmeldung) + tmp/ (Cache von phpMyAdmin)
PMA_APACHE=/etc/apache2/ghostnode-pma.conf      # wird im VirtualHost der Webseite eingebunden (IncludeOptional)
PMA_VARS=(PMA_INSTALLED PMA_PINNED PMA_PREV PMA_UPDATED PMA_PATH PMA_SESSION PMA_SAVE_PATH PMA_DIR PMA_DB_USER PMA_DB_PASS PMA_DB_HOST PMA_DB_NAME)

# ---------------------------------------------------------------- Roundcube (Webmailer, „ghostnode mail webmail an“ – Block gn-mailprog)
# Feste Version + Prüfsumme + Fingerabdruck des Release-Schlüssels stehen HIER (Lizenz: GPL-3.0-or-later, eigenständiges Programm, unverändert).
# Quelle: das „complete“-Archiv der neuesten stabilen Veröffentlichung auf https://github.com/roundcube/roundcubemail/releases (mit .asc-Signatur).
# Neue Version: RC_VERSION und RC_SHA256 ändern (Prüfsumme von roundcube.net/download bzw. der Release-Seite; Signatur mit gpg geprüft).
RC_VERSION=1.7.7
RC_SHA256=cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb
RC_GPG_FPR=F3E4C04BB3DB5D4215C45F7F5AB2BAA141C4F7D5    # „Roundcube Developers <devs@roundcube.net>“ – Hauptschlüssel (signiert wird mit einem Unterschlüssel davon)
RC_URL=${RC_URL:-https://github.com/roundcube/roundcubemail/releases/download}
RC_KEY_URL=${RC_KEY_URL:-https://roundcube.net/download/pubkey.asc}
RC_KEY_URL2=${RC_KEY_URL2:-https://keys.openpgp.org/vks/v1/by-fingerprint/$RC_GPG_FPR}   # Ausweich-Quelle; es zählt allein der Fingerabdruck oben

gn_modul_ok 03-pma.sh && . "$GN_MOD_DIR/03-pma.sh"   # gn-pma

gn_modul_ok 04-web.sh && . "$GN_MOD_DIR/04-web.sh"   # gn-web

gn_modul_ok 05-bericht.sh && . "$GN_MOD_DIR/05-bericht.sh"   # gn-bericht

gn_modul_ok 06-db.sh && . "$GN_MOD_DIR/06-db.sh"   # gn-db

# ---------------------------------------------------------------- Feinabstimmung: PHP-FPM + MariaDB nach Kernen und RAM
gn_modul_ok 07-tune.sh && . "$GN_MOD_DIR/07-tune.sh"   # gn-tune

gn_modul_ok 08-live.sh && . "$GN_MOD_DIR/08-live.sh"   # gn-live

gn_modul_ok 09-hr.sh && . "$GN_MOD_DIR/09-hr.sh"   # gn-hr

gn_modul_ok 10-bot.sh && . "$GN_MOD_DIR/10-bot.sh"   # gn-bot

LAVALINK_PORT=${LAVALINK_PORT:-2333}
gn_modul_ok 11-selfupdate.sh && . "$GN_MOD_DIR/11-selfupdate.sh"   # gn-selfupdate
gn_modul_ok 12-ssh.sh && . "$GN_MOD_DIR/12-ssh.sh"   # gn-ssh
gn_modul_ok 13-superuser.sh && . "$GN_MOD_DIR/13-superuser.sh"   # gn-superuser
gn_modul_ok 14-admindev.sh && . "$GN_MOD_DIR/14-admindev.sh"   # gn-admindev
gn_modul_ok 15-freigabe.sh && . "$GN_MOD_DIR/15-freigabe.sh"   # gn-freigabe
gn_modul_ok 16-musik.sh && . "$GN_MOD_DIR/16-musik.sh"   # gn-musik

gn_modul_ok 17-unit.sh && . "$GN_MOD_DIR/17-unit.sh"   # gn-unit

gn_modul_ok 18-turn.sh && . "$GN_MOD_DIR/18-turn.sh"   # gn-turn

gn_modul_ok 19-voice.sh && . "$GN_MOD_DIR/19-voice.sh"   # gn-voice
gn_modul_ok 20-mumble.sh && . "$GN_MOD_DIR/20-mumble.sh"   # gn-mumble

gn_modul_ok 21-ftp.sh && . "$GN_MOD_DIR/21-ftp.sh"   # gn-ftp

gn_modul_ok 22-msmtp.sh && . "$GN_MOD_DIR/22-msmtp.sh"   # gn-msmtp

gn_modul_ok 23-cron.sh && . "$GN_MOD_DIR/23-cron.sh"   # gn-cron
gn_modul_ok 24-scripts.sh && . "$GN_MOD_DIR/24-scripts.sh"   # gn-scripts

gn_modul_ok 25-firewall.sh && . "$GN_MOD_DIR/25-firewall.sh"   # gn-firewall

gn_modul_ok 26-tls.sh && . "$GN_MOD_DIR/26-tls.sh"   # gn-tls

gn_modul_ok 27-cred.sh && . "$GN_MOD_DIR/27-cred.sh"   # gn-cred

gn_modul_ok 28-check.sh && . "$GN_MOD_DIR/28-check.sh"   # gn-check

gn_modul_ok 29-migrate.sh && . "$GN_MOD_DIR/29-migrate.sh"   # gn-migrate

gn_modul_ok 30-pelican.sh && . "$GN_MOD_DIR/30-pelican.sh"   # gn-pelican

gn_modul_ok 31-sso.sh && . "$GN_MOD_DIR/31-sso.sh"   # gn-sso

gn_modul_ok 32-pellimits.sh && . "$GN_MOD_DIR/32-pellimits.sh"   # gn-pellimits

gn_modul_ok 33-pelsub.sh && . "$GN_MOD_DIR/33-pelsub.sh"   # gn-pelsub

gn_modul_ok 34-avatar.sh && . "$GN_MOD_DIR/34-avatar.sh"   # gn-avatar

gn_modul_ok 35-bann.sh && . "$GN_MOD_DIR/35-bann.sh"   # gn-bann

gn_modul_ok 36-pelcmd.sh && . "$GN_MOD_DIR/36-pelcmd.sh"   # gn-pelcmd

gn_modul_ok 37-mastodon.sh && . "$GN_MOD_DIR/37-mastodon.sh"   # gn-mastodon

gn_modul_ok 38-backupcfg.sh && . "$GN_MOD_DIR/38-backupcfg.sh"   # gn-backupcfg

gn_modul_ok 39-cloud.sh && . "$GN_MOD_DIR/39-cloud.sh"   # gn-cloud
gn_modul_ok 40-speicher.sh && . "$GN_MOD_DIR/40-speicher.sh"   # gn-speicher
gn_modul_ok 41-postfach.sh && . "$GN_MOD_DIR/41-postfach.sh"   # gn-postfach
gn_modul_ok 42-mail.sh && . "$GN_MOD_DIR/42-mail.sh"   # gn-mail
gn_modul_ok 43-mailprog.sh && . "$GN_MOD_DIR/43-mailprog.sh"   # gn-mailprog
gn_modul_ok 44-mailcow.sh && . "$GN_MOD_DIR/44-mailcow.sh"   # gn-mailcow
gn_modul_ok 45-zugang.sh && . "$GN_MOD_DIR/45-zugang.sh"   # gn-zugang
gn_modul_ok 46-sylvan.sh && . "$GN_MOD_DIR/46-sylvan.sh"   # gn-sylvan
gn_modul_ok 47-instagram.sh && . "$GN_MOD_DIR/47-instagram.sh"   # gn-instagram
gn_modul_ok 48-fdroid.sh && . "$GN_MOD_DIR/48-fdroid.sh"   # gn-fdroid
gn_modul_ok 49-fw.sh && . "$GN_MOD_DIR/49-fw.sh"   # gn-fw
gn_modul_ok 50-socialapi.sh && . "$GN_MOD_DIR/50-socialapi.sh"   # gn-socialapi
gn_modul_ok 51-mcp.sh && . "$GN_MOD_DIR/51-mcp.sh"   # gn-mcp
gn_modul_ok 52-docs.sh && . "$GN_MOD_DIR/52-docs.sh"   # gn-docs

gn_modul_ok 53-versionen.sh && . "$GN_MOD_DIR/53-versionen.sh"   # gn-versionen
gn_modul_ok 54-uikatalog.sh && . "$GN_MOD_DIR/54-uikatalog.sh"   # gn-uikatalog
gn_modul_ok 55-dns.sh && . "$GN_MOD_DIR/55-dns.sh"   # gn-dns
gn_modul_ok 56-waechter.sh && . "$GN_MOD_DIR/56-waechter.sh"   # gn-waechter

# ---------------------------------------------------------------- Befehle
gn_lock   # S1: globale Sperre für alle verändernden Befehle (Lesebefehle: keine), siehe gn_lock_readonly
# externer Wächter (Block „gn-waechter“): läuft auf dem Zweitserver ohne GhostNode-Installation und im gehärteten Dienst (/etc nur lesbar) –
# deshalb vor load_conf (das /etc/ghostnode anlegt) und ohne Rollen/Umgebungserkennung
case "$CMD" in waechter|watchdog) rc=0; cmd_waechter || rc=$?; exit "$rc" ;; esac
# Windows-App (Block „gn-uikatalog“): Katalog, Zustand, Protokolle – nur lesen, auch auf dem Zweitserver ohne Installation
case "$CMD" in ui-katalog|ui-status|logs|protokolle) rc=0; cmd_ui || rc=$?; exit "$rc" ;; esac
load_conf
detect_env
if [ -f "$CONF" ]; then apply_role; fi
ver_overrides_load   # eigene Festlegungen aus /etc/ghostnode/versions.env (nur geprüfte, neuere Werte bekannter Variablen – nie ausgeführt)
case "$CMD" in
    install)
        case "$ROLLE_OPT" in ''|panel|social) ;; *) die "Unbekannte Rolle: $ROLLE_OPT (möglich: --rolle=panel, --rolle=social)" ;; esac
        if [ "$ROLLE_OPT" = panel ] && [ -f "$CONF" ]; then pel_install || exit 1; exit 0; fi   # schon eingerichtet → nur das Panel dazu
        if [ "$ROLLE_OPT" = social ] && [ -f "$CONF" ]; then mstdn_install || exit 1; exit 0; fi   # schon eingerichtet → nur Mastodon dazu
        zs_start install   # S6: Zustand je Schritt (bleibt bei Abbruch stehen)
        ask_config; ask_secrets
        base_packages
        if { want hr || want bot; } && [ "$RUN_MODE" = systemd ]; then install_node; fi
        want mail && setup_mail
        want web  && setup_web
        want db   && setup_db
        { want web || want db; } && { tune_server || warn "Feinabstimmung übersprungen – erneut mit: $0 update"; }
        want web  && setup_olddb
        want web  && setup_pma   # phpMyAdmin nur mit MariaDB/MySQL (sonst Hinweis)
        want web  && [ "$RUN_MODE" = systemd ] && setup_live
        want hr   && setup_hr
        want bot  && setup_bot
        want turn && setup_turn
        want voice && setup_voice
        want ftp  && setup_ftp
        want cron && setup_cron
        want tls  && setup_tls
        want fw   && setup_firewall
        { want web && want postfach; } && { setup_postbox || warn "Postfach nicht eingerichtet – erneut: $0 postfach an"; }   # 9.6: internes Postfach (Postfix, nur lokal)
        want web && fd_enabled && { fd_update || warn "F-Droid-Paketquelle nicht aktualisiert – erneut: $0 fdroid update"; }   # 9.6: nur wenn eingerichtet
        write_credentials
        install_cli
        if [ "$ROLLE_OPT" = panel ] || pel_installed; then ( pel_install ) || warn "Gameserver-Panel nicht fertig eingerichtet – erneut: $0 pelican install"; fi
        if [ "$ROLLE_OPT" = social ] || mstdn_installed; then ( mstdn_install ) || warn "Mastodon nicht fertig eingerichtet – erneut: $0 mastodon install"; fi
        want fw && { ( if pel_installed; then pel_load; fi; fw_sync ) || warn "Firewall: eigene Regeln nicht vollständig angewendet – Details: $0 firewall status"; }   # 9.8: firewall.rules + Pelican-Ports
        zs_ok
        check_all || true
        summary ;;
    update)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        if [ "$AUTO_RUN" = 1 ] && ! signing_configured; then die "Automatisches Update ist aus: keine Signaturschlüssel eingerichtet ($UPDATE_SIGNERS). Von Hand: ghostnode update"; fi
        [ -n "${GN_UNSIGNED_WHY:-}" ] && [ -z "${GN_SELF_UPDATED:-}" ] && warn "$GN_UNSIGNED_WHY"
        zs_start update   # S6: Zustand je Schritt (bleibt bei Abbruch stehen; nach dem Selbst-Update gleiche Datei)
        self_update update
        cred_migrate   # Zugänge von /root/ghostnode-zugaenge.txt nach $CRED (nur root, 0600)
        voice_secrets_ensure   # Voice 2.0: fehlende Schlüssel erzeugen (vorhandene bleiben)
        if want web; then step "Webseite"; rc=0; gn_git_update "$WEB_DIR" || rc=$?
            case $rc in 0) ok "aktuell: $GN_GIT_INFO" ;; 2) warn "Webseite bleibt: $GN_GIT_INFO" ;; *) die "Update der Webseite fehlgeschlagen: $GN_GIT_INFO" ;; esac
            code_perms "$WEB_DIR" "data:$APP_USER" "uploads:$APP_USER"; svc reload apache2 || true; fi
        want web && setup_lic_key   # 9.0: Lizenz-Schlüssel der Webseite (idempotent, nie überschrieben)
        want web && voice_web_env   # Voice 2.0: Sprach-Host + Schlüssel für die Webseite (nur bei Änderung neu laden)
        want web && setup_pma       # phpMyAdmin: feste Version, geprüft; nur mit MariaDB/MySQL
        want web && ig_configured && { ig_update || warn "Instagram-Modul: nicht aktualisiert – Details: $0 instagram status"; }   # 9.6: nur wenn eingerichtet (Deploy-Key + Quelle)
        want web && fd_enabled && { fd_update || warn "F-Droid-Paketquelle: nicht (vollständig) aktualisiert – Details: $0 fdroid status"; }   # 9.6: nur wenn eingerichtet (ghostnode fdroid init)
        sa_installed && { sa_update || warn "Social API: nicht aktualisiert – Details: $0 socialapi status"; }   # nur wenn eingerichtet (ghostnode socialapi install)
        mcp_installed && { mcp_update || warn "MCP-Server: nicht aktualisiert – Details: $0 mcp status"; }   # nur wenn eingerichtet (ghostnode mcp install)
        { want web || want db; } && { tune_server || warn "Feinabstimmung übersprungen (PHP-FPM/Datenbank unverändert)."; }   # PHP-FPM + MariaDB nach Kernen/RAM
        want web && { dpkg -s fonts-dejavu-core >/dev/null 2>&1 || apt-get install -y -qq fonts-dejavu-core >/dev/null 2>&1 || true; }   # Schrift für Poster-Platzhalter
        want web && [ "$RUN_MODE" = systemd ] && setup_live
        want hr  && setup_hr
        want bot && setup_bot
        want voice && voice_update   # Voice 2.0: Ice-Einstellungen + Authenticator (mumble-server nur bei Änderung neu starten)
        want cron && setup_cron   # Wächter/Backup/Auto-Update mit dem neuesten Stand
        [ -f "$SP_CONF" ] && { ( sp_refresh ) || warn "Zusatzspeicher: Dienst-Dateien nicht aktualisiert – Details: $0 speicher status"; }   # 🗄 nur wenn eingerichtet
        want fw   && setup_firewall   # nur hinzufügen, nie zurücksetzen; fail2ban mit passender Protokollquelle
        scripts_sync || true          # eigene Skripte aus server/scripts
        { want web && want postfach; } && { setup_postbox || warn "Postfach: nicht eingerichtet – Details: $0 postfach status"; }   # 9.6: internes Postfach (vor Panel/Mastodon)
        { want web && want postfach && declare -F mp_update >/dev/null; } && { mp_update || true; }   # 9.6: Mail-Programme/Webmail – nur, wenn eingeschaltet (feste Roundcube-Version)
        if pel_installed; then ( pel_install ) || warn "Gameserver-Panel: Update übersprungen/fehlgeschlagen – Details: $0 pelican install"; fi   # nur wenn eingerichtet: feste Versionen, Backup vor Updates (eigene Subshell: Fehler stoppen das übrige Update nicht)
        if mstdn_installed; then ( mstdn_install ) || warn "Mastodon: Update übersprungen/fehlgeschlagen – Details: $0 mastodon install"; fi   # nur wenn eingerichtet: feste Abbilder, Backup vor Versionswechsel
        if docs_installed; then ( docs_install ) || warn "Dokumente (CryptPad): Update übersprungen/fehlgeschlagen – Details: $0 docs status"; fi   # nur wenn eingerichtet: feste Version + Commit, Backup vor Versionswechsel
        if mcow_installed; then ( mcow_install ) || warn "Mailcow: Update übersprungen/fehlgeschlagen – Details: $0 mailcow install"; fi
        ( zug_dbr_cleanup ) || true   # Datenbank-Root auf Zeit: abgelaufen → weg (zusätzlich zum Timer)
        if dns_installed; then ( dns_update ) || warn "DNS (Knot): Einstellungen nicht aktualisiert – Details: $0 dns status"; fi   # eigene Nameserver: knot.conf, Backup-Hook (idempotent)
        if syl_installed; then ( syl_install ) || warn "Sylvan Club: Update übersprungen/fehlgeschlagen – Details: $0 sylvan status"; fi   # nur wenn eingerichtet: Pool, nginx (neue Anwendungen), Zertifikat   # nur wenn eingerichtet: fester Tag + Commit, Backup vor Versionswechsel, Stufe bleibt
        want fw && { ( if pel_installed; then pel_load; fi; fw_sync ) || warn "Firewall: eigene Regeln nicht vollständig angewendet – Details: $0 firewall status"; }   # 9.8: firewall.rules + Pelican-Ports (ufw + Docker-Kette)
        install_cli
        zs_ok
        check_all ;;
    bot)   # nur der Discord-Bot: Code holen (Git oder Release-ZIP), Einstellungen schreiben, neu starten, prüfen
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        self_update bot
        want bot || die "Der Bot ist auf diesem Server abgeschaltet (--skip=bot / Rolle)."
        setup_bot
        [ "${FAILS:-0}" -eq 0 ] && ok "Fertig. Dashboard: https://$BOT_HOST" || exit 1 ;;
    certs)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        [ -n "${LE_EMAIL:-}" ] || { YES=0; ask LE_EMAIL "E-Mail für Let's Encrypt" ""; save_kv "$CONF" "${CONF_VARS[@]}"; }
        NO_TLS=0; setup_tls; check_all || true ;;
    bungie)
        # nur die drei Bungie-Werte für D2 Nexus (Anmeldung, Chat, Webseite) – Eingabe unsichtbar
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
        echo "Bungie-App für D2 Nexus (bungie.net/en/Application) – Enter = Wert behalten"
        for v in GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET; do
            case $v in GN_BUNGIE_KEY) lbl="API-Key";; GN_BUNGIE_CLIENT_ID) lbl="OAuth client_id";; *) lbl="OAuth client_secret (nur bei „Confidential“, sonst Enter)";; esac
            [ -n "${!v:-}" ] && st="gesetzt" || st="leer"
            if [ "$v" = GN_BUNGIE_CLIENT_ID ]; then read -r -p "  $lbl ($st): " nv; else read -r -s -p "  $lbl ($st, unsichtbar): " nv; echo; fi
            nv=$(printf '%s' "$nv" | tr -d '[:space:]')
            [ -n "$nv" ] && printf -v "$v" '%s' "$nv"
        done
        [[ "${GN_BUNGIE_KEY:-}" =~ ^[A-Fa-f0-9]{32}$ ]] || warn "Der API-Key hat normalerweise 32 Zeichen (0-9, a-f) – bitte prüfen."
        [[ "${GN_BUNGIE_CLIENT_ID:-}" =~ ^[0-9]+$ ]] || warn "Die client_id ist eine Zahl – bitte prüfen."
        if [ -z "${GN_BUNGIE_CLIENT_SECRET:-}" ]; then warn "Kein client_secret: geht mit einer Bungie-App vom Typ „Public“ – dann aber stündlich neu anmelden. Besser: Typ „Confidential“, dann erscheint das Secret."
        elif [ "${#GN_BUNGIE_CLIENT_SECRET}" -lt 16 ]; then warn "Das client_secret ist zu kurz – bitte prüfen."; fi
        save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
        want web && setup_web
        c=$(curl --noproxy '*' -sk --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' -X POST -H 'X-D2-Client: 0' -d '{}' "https://$DOMAIN/d2auth.php" || true)
        case "${c:-000}" in 403) ok "D2-Nexus-Anmeldung ist eingerichtet – in der App jetzt „Mit Bungie anmelden“.";; 503) warn "Es fehlt noch ein Wert – $0 bungie erneut ausführen.";; *) warn "Prüfung ergab HTTP ${c:-000} – Webseite erreichbar?";; esac ;;
    secrets)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        for v in HYPERATE_API_KEY DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET STATUS_WEBHOOK GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET GN_KOFI_TOKEN GN_GIST_TOKEN SMTP_HOST SMTP_PORT SMTP_USER SMTP_PASS SMTP_FROM; do
            [ -n "${!v:-}" ] && echo "  $v: gesetzt (Enter = behalten, - = löschen)" || echo "  $v: leer"
            if [ -t 0 ]; then read -r -s -p "  neuer Wert für $v: " nv; echo; [ "$nv" = "-" ] && printf -v "$v" '%s' "" || { [ -n "$nv" ] && printf -v "$v" '%s' "$nv"; }; fi
        done
        save_kv "$SECRETS" "${SECRET_VARS[@]}"
        want mail && setup_mail; want web && setup_web; want hr && setup_hr; want bot && setup_bot
        { want web && want postfach && pf_enabled; } && { setup_postbox || true; }   # 9.6: neues SMTP-Konto auch für das Postfach (Mails nach außen)
        check_all || true ;;
    check)  [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; zs_hinweis; check_all || exit 1 ;;
    migrate) cmd_migrate ;;
    crons) cmd_crons ;;
    bericht|report) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; zs_hinweis; cmd_bericht ;;
    usedb) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_usedb ;;
    login)   # Notfall-Zugang zur Webseite über SSH (Sperre aufheben, Passwort, Zwei-Faktor)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
        [ -f "$WEB_DIR/tools/login.php" ] || { gn_git_update "$WEB_DIR" || true; }
        [ -f "$WEB_DIR/tools/login.php" ] || die "tools/login.php fehlt – zuerst: $0 update"
        runuser -u "$APP_USER" -- php "$WEB_DIR/tools/login.php" "${ARGS[@]}" || exit $? ;;
    olddb)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        if [ -z "${OLD_DB_HOST:-}" ] || [[ " ${ARGS[*]} " == *" --neu "* ]]; then
            YES=0; OLD_DB_HOST=""; ask OLD_DB_HOST "Adresse der alten MySQL" ""; ask OLD_DB_PORT "Port" "3306"; ask OLD_DB_NAME "Datenbank" ""; ask OLD_DB_USER "Benutzer" ""
            OLD_DB_PASS=""; ask OLD_DB_PASS "Passwort" "" s; ask OLD_DB_MIRROR "Danach als Backup-Ziel nutzen? j/n" "j"
            case "$OLD_DB_MIRROR" in j|J|ja|y|yes|1) OLD_DB_MIRROR=1 ;; *) OLD_DB_MIRROR=0 ;; esac
            save_kv "$CONF" "${CONF_VARS[@]}"; save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
        fi
        [[ " ${ARGS[*]} " == *" --force "* ]] && rm -f /var/lib/ghostnode/old-db-imported
        setup_olddb; want cron && setup_cron ;;
    backup) case "${ARGS[0]:-}" in
                einstellen|settings) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; bk_settings; exit 0 ;;
                pruefen|prüfen|verify) bkv=0; bk_verify || bkv=$?; exit "$bkv" ;;
                ''|--yes|-y) ;; *) die "Aufruf: ghostnode backup [einstellen [--tage=N] [--zeit=HH:MM]|pruefen]" ;;
            esac
            [ -x /usr/local/sbin/ghostnode-backup ] || die "Backup nicht eingerichtet."; brc=0; /usr/local/sbin/ghostnode-backup || brc=$?
            case $brc in 0) ok "Backup: $(ls -t /var/backups/ghostnode/ghostnode-* | head -1)" ;;
                3) warn "Backup gespeichert ($(ls -t /var/backups/ghostnode/ghostnode-* | head -1)) – nur der Spiegel in die alte MySQL ist fehlgeschlagen." ;;
                *) die "Backup fehlgeschlagen (Code $brc) – Grund steht oben." ;; esac ;;
    scriptload) self_update scriptload; scripts_sync ;;
    scripts) cmd_scripts ;;
    script) n=${ARGS[0]:-}; [ -n "$n" ] || die "Aufruf: ghostnode script NAME [Argumente]"; [ -x "$SCRIPTS_DST/$n" ] || n=$(cd "$SCRIPTS_DST" 2>/dev/null && ls | grep -m1 "^${n}\\." || true)
        [ -n "$n" ] && [ -x "$SCRIPTS_DST/$n" ] || die "Skript nicht gefunden: ${ARGS[0]} (Liste: ghostnode scripts)"; exec "$SCRIPTS_DST/$n" "${ARGS[@]:1}" ;;
    sshkey|ssh-key|ssh) cmd_sshkey ;;
    agent-2fa|agent2fa) cmd_agent_2fa ;;
    superuser|superusers) cmd_superuser ;;
    admin-geraet|admin-geraete|admin-device) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_admin_geraet ;;   # Admin-App: Geräte (Block „gn-admindev“)
    freigabe|freigaben) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_freigabe ;;   # 🔐 Freigabe-Geräte (Block „gn-freigabe“), nur Terminal
    sso) sso_cmd ;;
    avatare|avatar|profilbilder) avs_cmd "${ARGS[0]:-status}" ;;   # 9.6: Profilbilder → Mastodon/Panel (Block „gn-avatar“)
    bann|banne) bann_cmd "${ARGS[0]:-status}" ;;   # 9.6: GhostNode-Bann → Mastodon (Block „gn-bann“)
    pma|phpmyadmin) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_pma; [ "${FAILS:-0}" -eq 0 ] || exit 1 ;;
    pelican|panel) cmd_pelican ;;
    mastodon|social) cmd_mastodon ;;
    docs|dokumente|cryptpad) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_docs ;;   # 📝 Dokumente: CryptPad (Block „gn-docs“)
    cloud) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_cloud ;;
    speicher|zusatzspeicher) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_speicher ;;   # 🗄 Zusatzspeicher (Block „gn-speicher“)
    versionen|versions) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_versionen ;;   # Block „gn-versionen“
    postfach|mailbox) cmd_postfach ;;
    mailcow) cmd_mailcow ;;
    sylvan|sylvanclub|woltlab|forum) cmd_sylvan ;;
    zugang|zugaenge|notzugang) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_zugang ;;   # Notzugang (Block „gn-zugang“): nur SSH-Schlüssel-Sitzung   # Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain (Block „gn-sylvan“)
    mail|mailserver) cmd_mail ;;
    dns|nameserver) cmd_dns ;;   # eigene Nameserver ns1/ns2 (Block „gn-dns“) – „sekundaer …“ läuft auch ohne GhostNode-Installation
    firewall|fw) cmd_firewall ;;
    fdroid|f-droid) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_fdroid ;;
    socialapi|social-api|webcache) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_socialapi ;;
    mcp) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_mcp ;;   # MCP-Server für den Obsidian-Vault (Block „gn-mcp“)
    instagram|insta) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_instagram ;;
    musik-login) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_musik_login ;;
    cli) install_cli; ok "Befehl angelegt: ghostnode → $(readlink -f "$0")"; echo "  Tab-Vervollständigung gilt ab der nächsten Anmeldung (oder sofort: source /etc/bash_completion.d/ghostnode)." ;;
    *) die "Unbekannter Befehl: $CMD – Hilfe: ghostnode help" ;;
esac
