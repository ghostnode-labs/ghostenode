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

# ---------------------------------------------------------------- Ausgabe
c_ok=$'\e[32m'; c_warn=$'\e[33m'; c_err=$'\e[31m'; c_dim=$'\e[2m'; c_b=$'\e[1m'; c_0=$'\e[0m'
[ -t 1 ] || { c_ok=; c_warn=; c_err=; c_dim=; c_b=; c_0=; }
step() { echo; echo "${c_b}▶ $*${c_0}"; }
ok()   { echo "  ${c_ok}✔${c_0} $*"; }
warn() { echo "  ${c_warn}⚠${c_0} $*"; WARNINGS+=("$*"); }
fail() { echo "  ${c_err}✖${c_0} $*"; FAILS=$((FAILS+1)); }
die()  { echo "${c_err}✖ $*${c_0}" >&2; exit 1; }
WARNINGS=(); FAILS=0
trap 'echo "${c_err}✖ Abbruch in Zeile $LINENO: $BASH_COMMAND${c_0}" >&2' ERR

# >>> gn-socialapi-quellen (Tabelle der schaltbaren Social-API-Quellen – steuert Hilfe, Tab-Vervollständigung und Prüfung von
#     „ghostnode socialapi <quelle> an|aus|besitzerin|alle|status“; eine neue Quelle = eine Zeile hier, sonst nichts.)
# Spalten: Name | Variable in socialapi.env | Wert ohne Eintrag | Wert für „an“ | höchste Freigabe | Beschreibung
#   besitzerin = nur der Besitzerin-Schlüssel (Recht grauzone); alle = jeder Schlüssel der Social API (18+ nur mit Recht adult + Tor des Aufrufers)
SA_SOURCES=(
    "arcticshift|SOCIALAPI_ARCTICSHIFT|besitzerin|besitzerin|alle|Reddit über Arctic Shift (Archiv eines Dritten, Grauzone)"
    "fxtwitter|SOCIALAPI_FXTWITTER|besitzerin|besitzerin|alle|X über FxTwitter (Dritter, Grauzone)"
    "redgifs|SOCIALAPI_REDGIFS|alle|alle|alle|RedGIFs (offizielle API, nur 18+)"
    "pixiv|SOCIALAPI_PIXIV|aus|besitzerin|besitzerin|Pixiv (Platzhalter, Grauzone)"
    "openrss|SOCIALAPI_REDDIT_OPENRSS|besitzerin|besitzerin|besitzerin|Reddit über Open RSS (Grauzone)"
    "reddit-direkt|SOCIALAPI_REDDIT_DIREKT|aus|besitzerin|besitzerin|Reddit direkt (Grauzone)"
    "reddit-app|SOCIALAPI_REDDIT_APP|aus|besitzerin|besitzerin|Reddit über eine App-Kennung (Grauzone)"
    "redditapis|SOCIALAPI_REDDITAPIS||besitzerin|besitzerin|RedditAPIs (Dritter, bezahlt, Grauzone)"
)
sa_source_ids() { local r; for r in "${SA_SOURCES[@]}"; do printf '%s ' "${r%%|*}"; done; }
sa_source_row() {   # sa_source_row NAME → setzt SA_Q_VAR SA_Q_UNSET SA_Q_AN SA_Q_MAX SA_Q_LABEL; 1 = unbekannt
    local r n
    for r in "${SA_SOURCES[@]}"; do
        n=${r%%|*}; [ "$n" = "$1" ] || continue
        IFS='|' read -r _ SA_Q_VAR SA_Q_UNSET SA_Q_AN SA_Q_MAX SA_Q_LABEL <<<"$r"; return 0
    done
    return 1
}
sa_sources_help() { local r n v u a m l; for r in "${SA_SOURCES[@]}"; do IFS='|' read -r n v u a m l <<<"$r"; printf '                    %-14s %s – an = %s%s\n' "$n" "$l" "$a" "$([ "$m" = alle ] || echo ", kein „alle“")"; done; }
# <<< gn-socialapi-quellen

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

${b}Einstellungen${z}
  secrets           Schlüssel (Discord, HypeRate, SMTP …) ändern und übernehmen
  bungie            Bungie-Werte für D2 Nexus eintragen
  certs             Zertifikate (erneut) holen
  scriptload        eigene Skripte aus server/scripts (Git) auf den Server spielen → Befehle gn-NAME
  scripts           installierte eigene Skripte anzeigen      script NAME [arg]  eines ausführen
  musik-login [neu|aus]   YouTube-Anmeldung für die Bot-Musik („This video requires login“)
  sshkey [status|add|list|remove N|lock|unlock]   SSH-Schlüssel für root; „lock“ schaltet die Passwort-Anmeldung sicher ab
  agent-2fa [status|neu|reset|aus]  optionaler Server-Code (Authenticator) für Server-Aufträge aus dem Admin-Bereich
  superuser [@name|-d @name|list]  festlegen, welche Webseiten-Benutzer Server-Aufträge geben dürfen
                    (Superuser werden über die GhostNode-Anmeldung auch Admin im Panel und in Mastodon)
  admin-geraet [neu [@konto] [handy|uhr] [--tage=N] [--rechte=…]|liste [@konto]|sperren gnd_…]
                    📱 Admin-App (Handy/Uhr): Einmal-Code + QR zum Anmelden eines Geräts, Geräte anzeigen, sofort sperren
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
  webcache [...]    🗂️ Alias von „socialapi“: Webcache für Reddit (/v1/reddit/single|bulk|autocomplete) – z. B. „ghostnode webcache redditapis an“
  mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]  🧠 MCP-Server für den Obsidian-Vault:
                    https://mcp.<domain>/mcp für KI-Clients (Token je Client, nur Superuser stellen aus), Vault als Git-Klon (Deploy-Key mit Schreibrecht)
  fdroid [status|init|update|aus]  📦 eigene F-Droid-Paketquelle https://<domain>/fdroid/repo: init = Signier-Schlüssel (nur root) +
                    Fingerabdruck, update = Android-APKs der Releases prüfen (Größe, SHA-256, Prüfliste bzw. .sig) und signiert veröffentlichen (täglich)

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
        COMPREPLY=($(compgen -W "update versionen bot check bann bericht crons backup cloud mailcow secrets bungie socialapi webcache mcp certs scriptload scripts script musik-login sshkey agent-2fa superuser avatare firewall pma pelican mastodon login usedb olddb migrate mail postfach instagram fdroid sylvan zugang install cli help admin-geraet" -- "$cur"))
    elif [ "$prev" = mailcow ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update sync import umschalten domain theme zurueck logs remove" -- "$cur"))
    elif [ "$prev" = sylvan ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update import zugang remove" -- "$cur"))
    elif [ "$prev" = musik-login ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "neu aus" -- "$cur"))
    elif [ "$prev" = pelican ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status install update remove logs theme sso grenzen subuser-picker" -- "$cur"))
    elif [ "$prev" = theme ] || [ "$prev" = subuser-picker ] && [ "${COMP_WORDS[1]:-}" = pelican ] && [ "$COMP_CWORD" -eq 3 ]; then
        COMPREPLY=($(compgen -W "an aus" -- "$cur"))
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
    elif [ "$prev" = pma ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "status update rollback remove" -- "$cur"))
    elif [ "$prev" = login ] && [ "$COMP_CWORD" -eq 2 ]; then
        COMPREPLY=($(compgen -W "liste entsperren passwort 2fa-aus aktivieren" -- "$cur"))
    else
        COMPREPLY=($(compgen -W "--yes --no-tls --only= --skip= --rolle=panel --rolle=social --daten-loeschen --zugang-loeschen --von= --kommentar= --force --neu --unsigned --db= --files= --from= --src-db= --src-user= --src-port=" -- "$cur"))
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
           [ "$CMD" = backup ] && continue     # einstellen --tage= --zeit= | pruefen
           [ "$CMD" = mastodon ] && continue   # Unterbefehl, @name, E-Mail, --daten-loeschen, --host=
           [ "$CMD" = postfach ] && continue   # status|test ID|an|aus
           [ "$CMD" = mailcow ] && continue    # status|install|update|sync|import|umschalten|domain list|add D|zurueck|logs|remove
           case "$CMD" in sylvan|sylvanclub|woltlab|forum|zugang|zugaenge|notzugang) continue ;; esac   # status|install|import|zugang|remove, --domain=, --dateien=, --datenbank=
           [ "$CMD" = mail ] && continue       # 9.7: an|aus|dns|check [--leise]|relay an|aus|auto …
           [ "$CMD" = instagram ] && continue   # status|schluessel|update|zugang|aus
           [ "$CMD" = fdroid ] && continue   # status|init|update|aus
           case "$CMD" in versionen|versions) continue ;; esac   # liste|pruefen [--leise]|update WERKZEUG|alle [--ja]
           [ "$CMD" = socialapi ] && continue   # status|install|update|zugang|remove|reddit-direkt …|redditapis …
           [ "$CMD" = webcache ] && continue    # Alias von socialapi
           [ "$CMD" = mcp ] && continue         # status|install|update|token neu NAME --nur-lesen|token liste|token sperren ID|deploykey|remove
           case "$CMD" in avatare|avatar|profilbilder|bann|banne|social-api|admin-geraete|admin-device) continue ;; esac   # 9.6: Unterbefehle status|sync …
           [ "$CMD" = admin-geraet ] && continue   # neu|liste|sperren @konto handy|uhr --name= --tage= --rechte= --uhr-gefaehrlich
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

[ "$(id -u)" = 0 ] || die "Bitte als root ausführen (sudo bash $0 $CMD)."
. /etc/os-release 2>/dev/null || die "Unbekanntes System."
case "${ID:-}" in debian|ubuntu) ;; *) die "Nur Debian/Ubuntu werden unterstützt (gefunden: ${PRETTY_NAME:-?})." ;; esac
export DEBIAN_FRONTEND=noninteractive

# Läuft systemd? (In Containern ohne systemd werden Dienste mit „service“ bzw. direkt gestartet – nur zum Testen.)
if [ -d /run/systemd/system ]; then HAS_SYSTEMD=1; else HAS_SYSTEMD=0; fi

# ---------------------------------------------------------------- Einstellungen & Geheimnisse
rand() { local s; s=$(head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9'); printf '%s' "${s:0:${1:-32}}"; }   # ohne SIGPIPE (pipefail)
load_conf() {
    install -d -m 0750 "$CONF_DIR"
    [ -f "$CONF" ] && . "$CONF"
    [ -f "$SECRETS" ] && { set -a; . "$SECRETS"; set +a; }
    return 0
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
        if [ -x "/etc/init.d/$name" ]; then service "$name" "$act" >/dev/null 2>&1 || service "$name" start >/dev/null 2>&1 || true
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
    ( set -a; . "$env"; set +a; cd "$dir" && exec runuser -u "$APP_USER" -- node "$file" ) >>"/var/log/$name.log" 2>&1 &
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

# >>> gn-sec94
# 9.4 Sicherheit (Root-Server): signierte Updates, eigene Dienst-Benutzer, Code nur für root schreibbar, Docker hinter der Firewall,
# verschlüsselte Backups. Reine Hilfsfunktionen – getestet in tools/tests/server_root_test.sh (Block „gn-sec94“).
UPDATE_SIGNERS=${UPDATE_SIGNERS:-/etc/ghostnode/update-signers}      # erlaubte SSH-Signaturschlüssel (Format „allowed_signers“ von ssh-keygen)
UPDATE_GPG_KEYS=${UPDATE_GPG_KEYS:-/etc/ghostnode/update-keys.asc}   # oder: öffentliche GPG-Schlüssel (ASCII)
UPDATE_GNUPG=${UPDATE_GNUPG:-/etc/ghostnode/gnupg}                   # eigener Schlüsselbund nur für die Update-Prüfung
BACKUP_RECIPIENTS=${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt}   # öffentliche age-Schlüssel (age1…), der private liegt NIE auf dem Server
# 9.4: öffentlicher Backup-Schlüssel der Besitzerin (age, 29.11.2026) – öffentlich, darf in Git; den privaten Schlüssel hat nur sie offline
OWNER_BACKUP_RECIPIENT=${OWNER_BACKUP_RECIPIENT:-age1k3yaj2yfn4g8f8vfe8jkxj99m2sm62nupxe0yxgymfuzjhhaw95svsau93}
DOCKER_PORTS_CONF=${DOCKER_PORTS_CONF:-/etc/ghostnode/docker-ports.conf}       # von außen erreichbare Container-Ports (z. B. Spielserver)
GN_ALLOW_UNSIGNED=${GN_ALLOW_UNSIGNED:-0}
SVC_USERS=(gn-bot gn-live gn-hr gn-lava)                              # je Dienst ein eigener Systembenutzer (PHP-FPM bleibt $APP_USER)
signing_configured() { [ -s "$UPDATE_SIGNERS" ] || [ -s "$UPDATE_GPG_KEYS" ]; }
git_v() {   # git_v DIR ARGS… – git als root mit dem Prüf-Schlüsselbund und den erlaubten SSH-Signierern
    local dir=$1; shift
    GNUPGHOME=$UPDATE_GNUPG git -c safe.directory="$dir" -c gpg.ssh.allowedSignersFile="$UPDATE_SIGNERS" -C "$dir" "$@"
}
gpg_keys_import() {   # GPG-Schlüssel in den eigenen Schlüsselbund (idempotent)
    [ -s "$UPDATE_GPG_KEYS" ] || return 0
    install -d -m 0700 "$UPDATE_GNUPG"
    gpg --batch --quiet --homedir "$UPDATE_GNUPG" --import "$UPDATE_GPG_KEYS" >/dev/null 2>&1 || warn "GPG-Schlüssel aus $UPDATE_GPG_KEYS ließen sich nicht einlesen."
}
git_signed_target() {   # git_signed_target DIR REF → neuester Commit zwischen HEAD und REF (erste Eltern) mit gültiger Signatur (Commit oder Tag)
    local dir=$1 ref=$2 c t range
    range="HEAD..$ref"; git_v "$dir" rev-parse -q --verify HEAD >/dev/null 2>&1 || range=$ref   # 9.6: frisches Repo ohne Stand (erste Installation)
    for c in $(git_v "$dir" rev-list --first-parent --max-count=300 "$range" 2>/dev/null); do
        if git_v "$dir" verify-commit "$c" >/dev/null 2>&1; then echo "$c"; return 0; fi
        for t in $(git_v "$dir" tag --points-at "$c" 2>/dev/null); do
            if git_v "$dir" verify-tag "$t" >/dev/null 2>&1; then echo "$c"; return 0; fi
        done
    done
    return 1
}
gn_git_default_branch() {   # gn_git_default_branch DIR → Standard-Zweig von origin (HEAD des Remotes), sonst „main“
    local b
    b=$(git_v "$1" ls-remote --symref origin HEAD 2>/dev/null | sed -n 's#^ref: refs/heads/\(.*\)\tHEAD$#\1#p' | head -n1)
    echo "${b:-main}"
}
gn_git_update() {   # gn_git_update DIR [--hard] → 0 aktualisiert/aktuell, 1 Fehler, 2 keine freigegebene (signierte) Version; Text in GN_GIT_INFO
    local dir=$1 mode=${2:-} ref head target br
    GN_GIT_INFO=""
    # 9.5.3: Standard-Zweig des Repos statt fest „main“ (vrc_nexus hat kein main → vorher „git fetch fehlgeschlagen“)
    br=${GN_GIT_BRANCH:-$(gn_git_default_branch "$dir")}
    git_v "$dir" fetch -q --tags origin "+refs/heads/$br:refs/remotes/origin/$br" 2>/dev/null || { GN_GIT_INFO="git fetch fehlgeschlagen (Zweig $br)"; return 1; }
    ref=$(git_v "$dir" rev-parse -q --verify "refs/remotes/origin/$br" 2>/dev/null) || { GN_GIT_INFO="origin/$br fehlt"; return 1; }
    head=$(git_v "$dir" rev-parse -q --verify HEAD 2>/dev/null) || head=""
    if [ "$head" = "$ref" ]; then GN_GIT_INFO="schon aktuell"; return 0; fi
    if [ -n "$head" ] && ! git_v "$dir" merge-base --is-ancestor "$head" "$ref" 2>/dev/null; then
        GN_GIT_INFO="origin/$br ist kein Nachfolger des installierten Stands (Historie umgeschrieben?) – nichts geändert"; return 1
    fi
    if signing_configured && [ "$GN_ALLOW_UNSIGNED" != 1 ]; then
        target=$(git_signed_target "$dir" "$ref") || { GN_GIT_INFO="keine neue, gültig signierte Version (erlaubte Schlüssel: $UPDATE_SIGNERS / $UPDATE_GPG_KEYS)"; return 2; }
    elif [ "$GN_ALLOW_UNSIGNED" = 1 ]; then target=$ref
    else GN_GIT_INFO="Signaturprüfung nicht eingerichtet – automatische Updates sind aus (nur „ghostnode update“ von Hand)"; return 2; fi
    if [ "$mode" = --hard ]; then git_v "$dir" reset -q --hard "$target" || { GN_GIT_INFO="reset fehlgeschlagen"; return 1; }
    else git_v "$dir" merge -q --ff-only "$target" || { GN_GIT_INFO="Fast-Forward fehlgeschlagen (lokale Änderungen?)"; return 1; }; fi
    GN_GIT_INFO="$(git_v "$dir" log -1 --format='%h %s' | cut -c1-90)$([ "$target" != "$ref" ] && echo " (neuere, unsignierte Commits übersprungen)")"
    return 0
}
svc_user() {   # svc_user NAME – Systembenutzer ohne Anmeldung und ohne Home
    id -u "$1" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$1"
}
code_perms() {   # code_perms DIR [UNTERORDNER:BENUTZER]… – Code gehört root (für Dienste nur lesbar), die genannten Unterordner dem Dienst
    local dir=$1 sub prune=(); shift
    [ -d "$dir" ] || return 0
    for sub in "$@"; do prune+=(-path "$dir/${sub%%:*}" -prune -o); done
    find "$dir" "${prune[@]}" -exec chown -h root:root {} + 2>/dev/null || true
    find "$dir" "${prune[@]}" \( -type f -o -type d \) -perm /022 -exec chmod go-w {} + 2>/dev/null || true
    for sub in "$@"; do
        [ -d "$dir/${sub%%:*}" ] || install -d -m 0750 "$dir/${sub%%:*}"
        chown -R "${sub#*:}:${sub#*:}" "$dir/${sub%%:*}"
    done
}
docker_fw_rules() {   # docker_fw_rules IFACE "PORTS" [KETTE] → iptables-Befehle für die Kette DOCKER-USER (ein Befehl je Zeile, auf stdout)
    # Docker veröffentlicht Ports an ufw vorbei. Hier: von außen (IFACE) nur die freigegebenen Container-Ports, sonst verwerfen.
    # PORTS: Liste wie „25565 27015:27030 7777/udp“ (ohne /proto = tcp+udp). Ports werden nach DNAT über --ctorigdstport geprüft.
    local ifc=$1 spec p proto
    echo "-F DOCKER-USER"
    echo "-A DOCKER-USER -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN"
    echo "-A DOCKER-USER ! -i $ifc -j RETURN"
    for spec in $2; do
        p=${spec%%/*}; proto=${spec#*/}; [ "$proto" = "$spec" ] && proto="tcp udp"
        [[ "$p" =~ ^[0-9]{1,5}(:[0-9]{1,5})?$ ]] || continue
        for x in $proto; do
            case "$x" in tcp|udp) echo "-A DOCKER-USER -i $ifc -p $x -m conntrack --ctorigdstport $p -j RETURN" ;; esac
        done
    done
    [ -n "${3:-}" ] && echo "-A DOCKER-USER -i $ifc -j $3"   # 9.8: eigene Freigaben (ghostnode firewall, Kette GN-FW) vor dem DROP
    echo "-A DOCKER-USER -i $ifc -j DROP"
}
docker_ports_from_ps() {   # stdin: „docker ps --format {{.Ports}}“ → je veröffentlichtem Port „PORT[/proto]“ bzw. „VON:BIS/proto“
    tr ',' '\n' | sed -nE 's#^ *(0\.0\.0\.0|\[::\]|::):([0-9]+)(-([0-9]+))?->[^/]*/(tcp|udp).*$#\2:\4/\5#p' | sed -E 's#:/#/#' | sort -u
}
backup_encrypt_cmd() {   # backup_encrypt_cmd EINGABE AUSGABE → Befehl zum Verschlüsseln (age an alle Empfänger), leer ohne Schlüssel
    [ -s "$BACKUP_RECIPIENTS" ] && grep -qE '^(age1[0-9a-z]{58}|ssh-(ed25519|rsa) )' "$BACKUP_RECIPIENTS" || return 1
    printf 'age -R %q -o %q %q' "$BACKUP_RECIPIENTS" "$2" "$1"
}
# <<< gn-sec94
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

install_node() {
    local v; v=$(node -v 2>/dev/null | sed 's/^v//; s/\..*//' || true)
    if [ -n "$v" ] && [ "$v" -ge 22 ]; then ok "Node.js $(node -v) vorhanden"; return; fi
    step "Node.js 22 (NodeSource)"
    install -d -m 0755 /etc/apt/keyrings
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor --yes -o /etc/apt/keyrings/nodesource.gpg
    echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_22.x nodistro main" > /etc/apt/sources.list.d/nodesource.list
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

pma_site_db() {   # Name der MySQL-Datenbank, die die Webseite wirklich benutzt (leer = SQLite)
    local cfg="$WEB_DIR/data/config.php"
    [ -f "$cfg" ] || return 0
    php -r '$r = (string)file_get_contents($argv[1]); $j = json_decode(substr($r, (int)strpos($r, "\n") + 1), true); if (is_array($j) && ($j["driver"] ?? "") === "mysql") echo preg_replace("/[^A-Za-z0-9_]/", "", (string)($j["name"] ?? ""));' "$cfg" 2>/dev/null || true
}
pma_applicable() {   # 0 = phpMyAdmin passt hier (Webseite auf diesem Server + MariaDB/MySQL), sonst Grund in PMA_SKIP
    PMA_SKIP=""
    if ! want web; then PMA_SKIP="Webseite läuft nicht auf diesem Server (Rolle „${ROLE:-?}“)"; return 1; fi
    if [ "${DB_ENGINE:-}" != mariadb ]; then PMA_SKIP="Webseite nutzt SQLite – phpMyAdmin gibt es nur mit MariaDB/MySQL"; return 1; fi
    if [ -z "$(pma_site_db)" ]; then PMA_SKIP="Webseite nutzt (noch) SQLite (data/config.php) – erst auf MariaDB umziehen: $0 usedb"; return 1; fi
    return 0
}
pma_load() { [ -f "$PMA_ENV" ] && . "$PMA_ENV"; return 0; }
pma_save() { save_kv "$PMA_ENV" "${PMA_VARS[@]}"; chown root:"$APP_USER" "$PMA_ENV"; chmod 640 "$PMA_ENV"; }
pma_fetch() {   # pma_fetch VERSION ZIEL – herunterladen, Prüfsumme (fest + offizielle .sha256) und Signatur prüfen, entpacken
    local v=$1 dst=$2 w f sum gh st
    w=$(mktemp -d /var/tmp/ghostnode-pma.XXXXXX)
    f="phpMyAdmin-$v-all-languages.tar.gz"
    curl -fsSL --proto '=https' --tlsv1.2 -m 300 -o "$w/$f" "$PMA_URL/$v/$f" \
        && curl -fsSL --proto '=https' --tlsv1.2 -m 60 -o "$w/$f.sha256" "$PMA_URL/$v/$f.sha256" \
        || { rm -rf "$w"; warn "phpMyAdmin $v: Download von ${PMA_URL%%/phpMyAdmin*} fehlgeschlagen (Netz/Firewall?) – nichts geändert."; return 1; }
    sum=$(sha256sum "$w/$f" | awk '{print $1}')
    if [ "$sum" != "$(awk '{print $1; exit}' "$w/$f.sha256")" ]; then rm -rf "$w"; fail "phpMyAdmin $v: Prüfsumme passt NICHT zur offiziellen .sha256 – abgebrochen."; return 1; fi
    if [ "$v" = "$PMA_VERSION" ] && [ "$sum" != "$PMA_SHA256" ]; then rm -rf "$w"; fail "phpMyAdmin $v: Prüfsumme passt NICHT zur im Script festgelegten – abgebrochen."; return 1; fi
    ok "Prüfsumme SHA-256 stimmt ($sum)"
    if command -v gpg >/dev/null; then
        gh=$(mktemp -d "$w/gnupg.XXXX"); chmod 700 "$gh"
        if ! curl -fsSL --proto '=https' -m 60 -o "$w/$f.asc" "$PMA_URL/$v/$f.asc" || ! curl -fsSL --proto '=https' -m 60 -o "$w/pma.keyring" "$PMA_KEYRING_URL"; then
            rm -rf "$w"; fail "phpMyAdmin $v: Signatur/Schlüsselbund nicht abrufbar – abgebrochen (keine Installation ohne Prüfung)."; return 1
        fi
        GNUPGHOME=$gh gpg -q --batch --import "$w/pma.keyring" >/dev/null 2>&1 || true
        st=$(GNUPGHOME=$gh gpg --batch --status-fd 1 --verify "$w/$f.asc" "$w/$f" 2>/dev/null || true)
        if grep -qE '^\[GNUPG:\] (BADSIG|ERRSIG|EXPKEYSIG|REVKEYSIG)' <<<"$st" \
           || ! awk -v fpr="$PMA_GPG_FPR" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==fpr || $NF==fpr) {f=1} END {exit !f}' <<<"$st"; then
            rm -rf "$w"; fail "phpMyAdmin $v: Signatur ungültig oder nicht vom festgelegten Release-Schlüssel ($PMA_GPG_FPR) – abgebrochen."; return 1
        fi
        ok "Signatur gültig (Release-Schlüssel $PMA_GPG_FPR)"
    else warn "gpg fehlt – Signatur nicht geprüft (Prüfsumme ist im Script festgelegt und stimmt)"; fi
    # entpacken: nur der eine Ordner, keine absoluten Pfade/„..“, Dateien gehören root (Webseiten-Dienst kann den Code nicht ändern)
    tar -tzf "$w/$f" > "$w/list" || { rm -rf "$w"; fail "phpMyAdmin $v: Archiv unlesbar – abgebrochen."; return 1; }
    if grep -qvE "^phpMyAdmin-$v-all-languages(/|$)" "$w/list" || grep -qE '(^|/)\.\.(/|$)' "$w/list"; then rm -rf "$w"; fail "phpMyAdmin $v: Archiv enthält unerwartete Pfade – abgebrochen."; return 1; fi
    rm -rf "$dst.tmp"; mkdir -p "$dst.tmp"
    tar -xzf "$w/$f" -C "$dst.tmp" --strip-components=1 --no-same-owner --no-same-permissions || { rm -rf "$w" "$dst.tmp"; fail "phpMyAdmin $v: Entpacken fehlgeschlagen."; return 1; }
    chown -R root:root "$dst.tmp"; find "$dst.tmp" -type d -exec chmod 755 {} +; find "$dst.tmp" -type f -exec chmod 644 {} +
    rm -rf "$dst.tmp/setup" "$dst.tmp/test" 2>/dev/null || true   # Einrichtungs-Assistent wird nie gebraucht (zusätzlich per Apache gesperrt)
    rm -rf "$dst"; mv "$dst.tmp" "$dst"; rm -rf "$w"
    ok "phpMyAdmin $v entpackt nach $dst"
}
pma_config() {   # pma_config ORDNER – config.inc.php aus der Vorlage (enthält keine Geheimnisse: die werden zur Laufzeit aus /etc/ghostnode gelesen)
    local d=$1
    cat > "$d/config.inc.php.tmp" <<EOF
<?php
/* erzeugt von ghostnode-root.sh ($(date '+%d.%m.%Y %H:%M')) – Änderungen hier werden bei „ghostnode pma update“ überschrieben.
 * Anmeldung NUR über die Webseite (Admin → Datenbank (phpMyAdmin) → pma.php, Recht database.admin). Zugangsdaten stehen nie hier. */
\$gnBf = @file_get_contents('$PMA_BF');
\$cfg['blowfish_secret'] = (is_string(\$gnBf) && preg_match('/^[0-9a-f]{64}\$/', trim(\$gnBf))) ? sodium_hex2bin(trim(\$gnBf)) : random_bytes(32);
unset(\$gnBf);
\$gnHttps = (!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off') || ((\$_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
// Anmeldung der Webseite: Leerlauf > 24 min oder älter als 8 h → Sitzungsdatei löschen (phpMyAdmin schickt dann zurück zur Webseite)
\$gnSid = (string)(\$_COOKIE['$PMA_SESSION'] ?? '');
if (\$gnSid !== '' && preg_match('/^[A-Za-z0-9,-]{16,128}\$/', \$gnSid)) {
    \$gnF = '$PMA_SAVE_PATH/sess_' . \$gnSid;
    \$gnRaw = is_file(\$gnF) ? (string)@file_get_contents(\$gnF) : '';
    if (\$gnRaw !== '' && ((time() - (int)@filemtime(\$gnF) > 1440) || (preg_match('/gn_exp\|i:(\d+);/', \$gnRaw, \$gnM) && (int)\$gnM[1] < time()))) @unlink(\$gnF);
}
unset(\$gnSid, \$gnF, \$gnRaw, \$gnM);
\$i = 1;
\$cfg['Servers'][\$i]['auth_type'] = 'signon';
\$cfg['Servers'][\$i]['SignonSession'] = '$PMA_SESSION';
\$cfg['Servers'][\$i]['SignonURL'] = '/pma.php';
\$cfg['Servers'][\$i]['LogoutURL'] = '/pma.php?logout=1';
\$cfg['Servers'][\$i]['SignonCookieParams'] = ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => \$gnHttps, 'httponly' => true, 'samesite' => 'Strict'];
\$cfg['Servers'][\$i]['host'] = '$PMA_DB_HOST';
\$cfg['Servers'][\$i]['compress'] = false;
\$cfg['Servers'][\$i]['AllowRoot'] = false;
\$cfg['Servers'][\$i]['AllowNoPassword'] = false;
\$cfg['Servers'][\$i]['only_db'] = ['$PMA_DB_NAME'];
\$cfg['Servers'][\$i]['hide_db'] = '^(information_schema|performance_schema|mysql|sys)\$';
\$cfg['AllowArbitraryServer'] = false;
\$cfg['LoginCookieValidity'] = 1440;
\$cfg['LoginCookieStore'] = 0;
\$cfg['LoginCookieDeleteAll'] = true;
\$cfg['CookieSameSite'] = 'Strict';
\$cfg['SessionSavePath'] = '$PMA_SAVE_PATH';
\$cfg['TempDir'] = '$PMA_STATE/tmp';
\$cfg['UploadDir'] = '';
\$cfg['SaveDir'] = '';
\$cfg['ZeroConf'] = false;
\$cfg['PmaNoRelation_DisableWarning'] = true;
\$cfg['VersionCheck'] = false;
\$cfg['SendErrorReports'] = 'never';
\$cfg['ShowPhpInfo'] = false;
\$cfg['ShowChgPassword'] = false;
\$cfg['ShowCreateDb'] = false;
\$cfg['ShowGitRevision'] = false;
\$cfg['ThemeDefault'] = 'pmahomme';
\$cfg['DefaultLang'] = 'de';
unset(\$gnHttps);
EOF
    chown root:"$APP_USER" "$d/config.inc.php.tmp"; chmod 640 "$d/config.inc.php.tmp"; mv "$d/config.inc.php.tmp" "$d/config.inc.php"
}
pma_apache() {   # Include für den VirtualHost der Webseite schreiben, Konfiguration prüfen, bei Fehler alles zurücknehmen
    local vh=/etc/apache2/sites-available/ghostnode.conf new="$PMA_APACHE.new" bak="" vbak=""
    [ -f "$vh" ] || { fail "Apache-VirtualHost $vh fehlt – zuerst: $0 install"; return 1; }
    cat > "$new" <<EOF
# erzeugt von ghostnode-root.sh – phpMyAdmin nur unter einem geheimen Pfad und nur mit der Anmelde-Sitzung der Webseite (pma.php)
Alias "$PMA_PATH" "$PMA_LINK/"
<DirectoryMatch "^$PMA_BASE/phpmyadmin(-[0-9][0-9A-Za-z.-]*)?/">
    Options -Indexes +FollowSymLinks
    AllowOverride None
    DirectoryIndex index.php
    Require all granted
    <FilesMatch "(?i)(^(ChangeLog|LICENSE|README|RELEASE-DATE-.*|CONTRIBUTING\.md|composer\.(json|lock)|package\.json|yarn\.lock|config\.(sample\.)?inc\.php)$|\.(md|txt|lock|dist|sh|twig|sql|json|yml|xml)$)">
        Require all denied
    </FilesMatch>
</DirectoryMatch>
<DirectoryMatch "^$PMA_BASE/phpmyadmin(-[0-9][0-9A-Za-z.-]*)?/(setup|libraries|templates|vendor|sql|po|locale|test|tmp|examples)(/|$)">
    Require all denied
</DirectoryMatch>
<Location "$PMA_PATH">
    # ohne das Anmelde-Cookie der Webseite (nur pma.php setzt es) gibt es nichts – auch keine Bilder oder Skripte
    <If "%{HTTP_COOKIE} !~ /(^|;\\s*)$PMA_SESSION=[A-Za-z0-9,-]{16,128}(;|\$)/">
        Require all denied
    </If>
    Header always set X-Robots-Tag "noindex, nofollow, noarchive"
    Header always set Referrer-Policy "same-origin"
</Location>
EOF
    [ -f "$PMA_APACHE" ] && { bak=$(mktemp /var/tmp/ghostnode-pma-apache.XXXXXX); cp -a "$PMA_APACHE" "$bak"; }
    if ! grep -q 'ghostnode-pma' "$vh"; then
        vbak=$(mktemp /var/tmp/ghostnode-vhost.XXXXXX); cp -a "$vh" "$vbak"
        sed -i 's#^</VirtualHost>#    IncludeOptional /etc/apache2/ghostnode-pma*.conf\n</VirtualHost>#' "$vh"
    fi
    mv "$new" "$PMA_APACHE"; chmod 644 "$PMA_APACHE"
    if ! apache2ctl configtest >/dev/null 2>&1; then
        local why; why=$(apache2ctl configtest 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$PMA_APACHE"; else rm -f "$PMA_APACHE"; fi
        [ -n "$vbak" ] && mv "$vbak" "$vh"
        fail "Apache-Konfiguration für phpMyAdmin fehlerhaft – zurückgenommen, nichts verändert: $why"; return 1
    fi
    rm -f "$bak" "$vbak"
    svc reload apache2 2>/dev/null || svc restart apache2
    return 0
}
pma_probe() {   # ohne Anmelde-Cookie gesperrt? mit Cookie → phpMyAdmin schickt zur Anmeldung der Webseite?
    local c1 c2
    c1=$(http_code "$DOMAIN" "$PMA_PATH")
    c2=$(lcurl "$DOMAIN" "$PMA_PATH" -o /dev/null -w '%{http_code} %{redirect_url}' -H "Cookie: $PMA_SESSION=probe0000000000000000000000" 2>/dev/null) || true
    [ "$c1" = 403 ] && ok "phpMyAdmin ohne Anmeldung gesperrt (403)" || fail "phpMyAdmin ohne Anmeldung antwortet mit $c1 (erwartet 403)"
    [ "$(http_code "$DOMAIN" "${PMA_PATH}setup/")" = 403 ] && ok "setup/ gesperrt" || true
    [[ "$c2" =~ ^30[0-9].*pma\.php ]] && ok "phpMyAdmin läuft und schickt zur Anmeldung der Webseite (pma.php)" || warn "phpMyAdmin-Antwort mit Test-Cookie: ${c2:-000} (erwartet Weiterleitung auf /pma.php)"
}
setup_pma() {   # setup_pma [force] – idempotent: von install und update aufgerufen, außerdem „ghostnode pma update“
    step "phpMyAdmin $PMA_VERSION (Admin → Datenbank)"
    if ! pma_applicable; then ok "übersprungen: $PMA_SKIP"; return 0; fi
    command -v php >/dev/null || { warn "Kein PHP – phpMyAdmin später mit „$0 pma update“."; return 0; }
    local PV mods; PV=$(php_ver); mods=$(php -m)
    for m in mysqli mbstring xml zip gd sodium; do grep -qix "$m" <<<"$mods" || apt-get install -y -qq "php$PV-$([ "$m" = mysqli ] && echo mysql || echo "$m")" >/dev/null 2>&1 || true; done
    grep -qix mysqli <<<"$(php -m)" || { fail "PHP-Erweiterung mysqli fehlt (php$PV-mysql) – phpMyAdmin nicht eingerichtet."; return 0; }
    php -r 'exit(version_compare(PHP_VERSION, "8.4.0", ">=") ? 1 : 0);' || echo "  ℹ PHP $PV: phpMyAdmin $PMA_VERSION ist die neueste Version, offiziell aber nur bis PHP 8.3 freigegeben – die Funktionsprüfungen unten zeigen, ob es läuft. Neuere Version: PMA_VERSION/PMA_SHA256 im Script."   # Stand 2026-11: 5.2.3 ist aktuell (version.json: <8.4); kein Warnpunkt, solange es nichts Neueres gibt
    pma_load
    PMA_PINNED=$PMA_VERSION
    PMA_DB_NAME=$(pma_site_db); PMA_DB_HOST=${PMA_DB_HOST:-localhost}; PMA_DB_USER=ghostnode_pma
    [[ "${PMA_PATH:-}" =~ ^/pma-[A-Za-z0-9]{24,}/$ ]] || PMA_PATH="/pma-$(rand 32)/"
    [[ "${PMA_SESSION:-}" =~ ^GNPMA[A-Za-z0-9]{16,}$ ]] || PMA_SESSION="GNPMA$(rand 20)"
    local pw=${PMA_DB_PASS:-}; [ "${#pw}" -ge 24 ] || PMA_DB_PASS=$(rand 40)   # bleibt bei Updates erhalten
    PMA_SAVE_PATH=$PMA_STATE/sessions
    if [ ! -s "$PMA_BF" ]; then ( umask 077; openssl rand -hex 32 > "$PMA_BF.tmp" ) && mv "$PMA_BF.tmp" "$PMA_BF"; ok "Cookie-Schlüssel für phpMyAdmin erzeugt ($PMA_BF)"; fi
    chown root:"$APP_USER" "$PMA_BF"; chmod 640 "$PMA_BF"
    install -d -m 0750 -o root -g "$APP_USER" "$PMA_STATE"
    install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$PMA_STATE/sessions" "$PMA_STATE/tmp"
    install -d -m 0755 "$PMA_BASE"
    # Code: feste Version, alte Version bleibt für „ghostnode pma rollback“
    local dir=$PMA_BASE/phpmyadmin-$PMA_VERSION cur=""
    [ -L "$PMA_LINK" ] && cur=$(readlink -f "$PMA_LINK")
    if [ ! -f "$dir/index.php" ] || [ "${1:-}" = force ]; then
        pma_fetch "$PMA_VERSION" "$dir" || return 0
        PMA_UPDATED=$(date '+%Y-%m-%d %H:%M')
    fi
    [ -n "$cur" ] && [ "$cur" != "$dir" ] && [ -d "$cur" ] && PMA_PREV=${cur##*/phpmyadmin-}
    PMA_DIR=$PMA_LINK; PMA_INSTALLED=$PMA_VERSION; PMA_UPDATED=${PMA_UPDATED:-$(date '+%Y-%m-%d %H:%M')}
    pma_config "$dir"
    # Datenbank-Benutzer nur für die Datenbank der Webseite: ALL dort, kein GRANT, keine globalen Rechte
    if ! mysql --protocol=socket -uroot <<EOF
CREATE USER IF NOT EXISTS '$PMA_DB_USER'@'localhost' IDENTIFIED BY '$PMA_DB_PASS';
ALTER USER '$PMA_DB_USER'@'localhost' IDENTIFIED BY '$PMA_DB_PASS';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$PMA_DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$PMA_DB_NAME\`.* TO '$PMA_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    then fail "Datenbank-Benutzer $PMA_DB_USER konnte nicht angelegt werden (läuft MariaDB?)"; return 0; fi
    ok "Datenbank-Benutzer „$PMA_DB_USER“: nur Datenbank „$PMA_DB_NAME“, ohne GRANT und ohne globale Rechte"
    # Symlink umstellen (atomar) und Apache-Include; geht Apache nicht, zurück auf die alte Version
    ln -sfn "$dir" "$PMA_LINK.new" && mv -T "$PMA_LINK.new" "$PMA_LINK"
    if ! pma_apache; then [ -n "$cur" ] && [ -d "$cur" ] && { ln -sfn "$cur" "$PMA_LINK.new" && mv -T "$PMA_LINK.new" "$PMA_LINK"; }; return 0; fi
    pma_save   # erst jetzt: die Webseite zeigt „bereit“ nur, wenn Apache den Pfad wirklich ausliefert
    # alte Versionen aufräumen: aktuelle + eine vorherige bleiben
    local d; for d in "$PMA_BASE"/phpmyadmin-*; do [ -d "$d" ] || continue; case "${d##*/phpmyadmin-}" in "$PMA_VERSION"|"${PMA_PREV:-}") ;; *) rm -rf "$d" ;; esac; done
    # Sitzungen von phpMyAdmin und der Anmeldung: nach 1 h ohne Nutzung weg (Debian räumt eigene Sitzungsordner nicht auf)
    printf '# erzeugt von ghostnode-root.sh – alte phpMyAdmin-Sitzungen löschen\n*/15 * * * * root find %s -type f -name "sess_*" -mmin +60 -delete 2>/dev/null\n' "$PMA_STATE/sessions" > /etc/cron.d/ghostnode-pma
    chmod 644 /etc/cron.d/ghostnode-pma
    ok "phpMyAdmin $PMA_VERSION bereit – öffnen nur über Admin → 🗄 Datenbank (phpMyAdmin)$([ -n "${PMA_PREV:-}" ] && echo "; vorherige Version $PMA_PREV bleibt für „$0 pma rollback“")"
    pma_probe
}
cmd_pma() {   # ghostnode pma [status|update|rollback|remove]
    local sub=status a
    for a in "${ARGS[@]}"; do [[ "$a" == -* ]] || { sub=$a; break; }; done
    case "$sub" in
        status)
            step "phpMyAdmin"
            pma_load
            if ! pma_applicable; then ok "nicht eingerichtet: $PMA_SKIP"; return 0; fi
            if [ -f "${PMA_DIR:-$PMA_LINK}/index.php" ]; then
                ok "installiert: ${PMA_INSTALLED:-?} (im Script festgelegt: $PMA_VERSION$([ "${PMA_INSTALLED:-}" != "$PMA_VERSION" ] && echo " → „$0 pma update“"))"
                ok "letztes Update: ${PMA_UPDATED:-?} · vorherige Version: ${PMA_PREV:-keine} · DB-Benutzer: ${PMA_DB_USER:-?} → Datenbank ${PMA_DB_NAME:-?}"
                ok "Adresse: https://$DOMAIN${PMA_PATH:-?} (geheim; öffnen nur über Admin → 🗄 Datenbank (phpMyAdmin))"
                pma_probe
            else ok "noch nicht installiert – einrichten: $0 pma update"; fi ;;
        update|install) if [[ " ${ARGS[*]} " == *" --force "* ]]; then setup_pma force; else setup_pma; fi ;;
        rollback)
            pma_load
            [ -n "${PMA_PREV:-}" ] && [ -f "$PMA_BASE/phpmyadmin-$PMA_PREV/index.php" ] || die "Keine vorherige Version vorhanden."
            ln -sfn "$PMA_BASE/phpmyadmin-$PMA_PREV" "$PMA_LINK.new" && mv -T "$PMA_LINK.new" "$PMA_LINK"
            local t=${PMA_INSTALLED:-}; PMA_INSTALLED=$PMA_PREV; PMA_PREV=$t; PMA_UPDATED=$(date '+%Y-%m-%d %H:%M'); pma_config "$PMA_BASE/phpmyadmin-$PMA_INSTALLED"; pma_save
            svc reload apache2 2>/dev/null || true
            ok "phpMyAdmin zurück auf $PMA_INSTALLED (beim nächsten „update“ wieder $PMA_VERSION)" ;;
        remove|entfernen)
            if [ "$YES" != 1 ] && [ -t 0 ]; then read -r -p "  phpMyAdmin entfernen (Dateien, Apache-Eintrag, DB-Benutzer ghostnode_pma)? Daten der Webseite bleiben. [j/N] " a; [[ "$a" =~ ^[jJyY] ]] || { warn "abgebrochen"; return 0; }; fi
            pma_load
            rm -f "$PMA_APACHE" /etc/cron.d/ghostnode-pma
            apache2ctl configtest >/dev/null 2>&1 && { svc reload apache2 2>/dev/null || true; }
            mysql --protocol=socket -uroot -e "DROP USER IF EXISTS '${PMA_DB_USER:-ghostnode_pma}'@'localhost'" 2>/dev/null || true
            rm -rf "$PMA_LINK" "$PMA_BASE"/phpmyadmin-* "$PMA_STATE" "$PMA_ENV" "$PMA_BF"
            ok "phpMyAdmin entfernt (Webseiten-Daten unverändert)" ;;
        *) die "Aufruf: ghostnode pma [status|update|rollback|remove]" ;;
    esac
}

setup_web() {
    # Bot-Dashboard-Anmeldung über die Webseite (botdash.php): gemeinsamer Schlüssel, automatisch auf beiden Seiten
    local GN_BOT_SSO_SECRET="${BOT_SSO_SECRET:-}" GN_BOT_SSO_URL="https://${BOT_HOST:-discord.$DOMAIN}" GN_LIVE_SECRET="${LIVE_SECRET:-}"
    # Voice 2.0: Sprach-Host + Token-/Abgleich-Schlüssel für inc/modules/voice.php (Pterodactyl-Modus: kein Ice → leer, Sprachräume bleiben aus)
    local GN_VOICE_HOST="${VOICE_HOST:-}" GN_VOICE_AUTH_SECRET="${GN_VOICE_AUTH_SECRET:-}" GN_VOICE_SYNC_SECRET="${GN_VOICE_SYNC_SECRET:-}"
    [ "${PTERO:-0}" = 0 ] || { GN_VOICE_HOST=; GN_VOICE_AUTH_SECRET=; GN_VOICE_SYNC_SECRET=; }
    step "Webseite (Apache + PHP-FPM$([ "$FRONT" = nginx ] && echo ' hinter nginx'))"
    # Vorhandenes PHP (z. B. vom Pterodactyl-Panel) behalten: gleiche Version nachinstallieren, nichts umstellen
    local PV0="" pk; command -v php >/dev/null && PV0=$(php_ver)
    if [ -n "$PV0" ]; then pk="php$PV0-fpm php$PV0-cli php$PV0-sqlite3 php$PV0-mysql php$PV0-curl php$PV0-mbstring php$PV0-zip php$PV0-gd php$PV0-xml php$PV0-intl"
    else pk="php-fpm php-cli php-sqlite3 php-mysql php-curl php-mbstring php-zip php-gd php-xml php-intl"; fi
    # shellcheck disable=SC2086
    if [ "$FRONT" = nginx ]; then install_quiet apache2 $pk; else apt-get install -y -qq apache2 $pk >/dev/null; fi
    local PV; PV=$(php_ver)
    local mods; mods=$(php -m)
    for m in sodium pdo_sqlite pdo_mysql curl mbstring zip gd openssl; do grep -qix "$m" <<<"$mods" || die "PHP-Erweiterung $m fehlt."; done
    ok "PHP $PV mit allen Erweiterungen (sodium, pdo_sqlite, pdo_mysql, curl, mbstring, zip, gd)"

    # Code: Git-Checkout als Benutzer ghostnode (Updates = git pull, wie „Pull ausführen“ in Plesk)
    install -d -m 0755 "$WEB_DIR"
    # shellcheck disable=SC2010   # unten werden nur die festen Namen data/ und uploads/ geprüft
    if [ -d "$WEB_DIR/.git" ]; then
        local rc=0; gn_git_update "$WEB_DIR" || rc=$?   # 9.4: nur signierte Versionen (wenn eingerichtet), immer nur Fast-Forward
        case $rc in 0) ok "Webseite: $GN_GIT_INFO" ;; 2) warn "Webseite nicht aktualisiert: $GN_GIT_INFO" ;; *) warn "Webseite nicht aktualisiert: $GN_GIT_INFO (git -C $WEB_DIR status)" ;; esac
    elif [ -z "$(ls -A "$WEB_DIR" | grep -vxE 'data|uploads')" ]; then
        # leer (oder nur data/ und uploads/ aus einem früheren Lauf/Umzug) → in ein Zwischenverzeichnis holen und dazulegen
        local tmp; tmp=$(mktemp -d /var/tmp/ghostnode-web.XXXXXX); chown "$APP_USER:" "$tmp"
        git clone -q "$REPO_WEB" "$tmp/web" || { rm -rf "$tmp"; die "Webseite konnte nicht geholt werden ($REPO_WEB) – Internet/DNS prüfen."; }
        signing_configured && ! git_v "$tmp/web" verify-commit HEAD >/dev/null 2>&1 && warn "Frisch geholte Webseite ist nicht signiert – bitte prüfen (git -C $WEB_DIR log --show-signature -1)."
        cp -a -n "$tmp/web/." "$WEB_DIR/"; rm -rf "$tmp"
        ok "Webseite geholt ($REPO_WEB)"
    else warn "$WEB_DIR ist nicht leer und kein Git-Checkout – Code bleibt, wie er ist."; fi
    install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$WEB_DIR/data" "$WEB_DIR/data/keys"
    install -d -o "$APP_USER" -g "$APP_USER" -m 0755 "$WEB_DIR/uploads"
    # 9.4: Code gehört root (PHP als ghostnode kann ihn nicht ändern), nur data/ und uploads/ gehören ghostnode
    code_perms "$WEB_DIR" "data:$APP_USER" "uploads:$APP_USER"
    chmod 711 "$WEB_DIR/data"   # Apache muss nichts aus data/ lesen (per .htaccess gesperrt), PHP läuft als ghostnode

    # PHP-FPM-Pool: läuft als ghostnode, Grenzen für Uploads (Poster, Galerie), Umgebungsvariablen für die Seite
    local POOL=/etc/php/$PV/fpm/pool.d/ghostnode.conf pm_lines
    TUNE_READY=; pm_lines=$(tune_pm_lines "$POOL")   # vor dem Überschreiben (bei TUNE=off bleiben die vorhandenen Zeilen)
    {
        echo "; erzeugt von ghostnode-root.sh – Änderungen hier werden beim nächsten Lauf überschrieben"
        echo "[ghostnode]"
        echo "user = $APP_USER"; echo "group = $APP_USER"
        echo "listen = /run/php/ghostnode.sock"; echo "listen.owner = www-data"; echo "listen.group = www-data"; echo "listen.mode = 0660"
        printf '%s\n' "$pm_lines"   # Werte aus der Feinabstimmung (tune_pm_lines: Kerne, RAM, Worker-Größe; /etc/ghostnode/tune.conf)
        echo "php_admin_value[upload_max_filesize] = 64M"; echo "php_admin_value[post_max_size] = 70M"; echo "php_admin_value[memory_limit] = 384M"
        echo "php_admin_value[max_execution_time] = 120"; echo "php_admin_value[date.timezone] = $TZ_NAME"; echo "php_admin_flag[expose_php] = off"
        echo "php_admin_value[session.cookie_secure] = 1"; echo "php_admin_value[session.cookie_httponly] = 1"
        [ -x /usr/bin/msmtp ] && echo "php_admin_value[sendmail_path] = \"/usr/bin/msmtp -t -i\""
        for v in GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET STATUS_WEBHOOK REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET OPENRSS_TOKEN TWITCH_EXT_CLIENT_ID TWITCH_EXT_SECRET GN_BOT_SSO_SECRET GN_BOT_SSO_URL GN_LIVE_SECRET GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET GN_KOFI_TOKEN GN_GIST_TOKEN "${VOICE_WEB_VARS[@]}"; do
            [ -n "${!v:-}" ] && printf 'env[%s] = "%s"\n' "$v" "${!v//\"/}"
        done
        echo 'env[PATH] = /usr/local/bin:/usr/bin:/bin'
        echo "env[GN_HSTS_SUB] = ${HSTS_SUBDOMAINS:-1}"   # 9.4: HSTS mit Subdomains (0 = nur die Hauptdomain)
    } > "$POOL"
    chmod 640 "$POOL"
    # Standard-Pool „www“ bleibt (das Pterodactyl-Panel nutzt ihn); ältere Script-Versionen hatten ihn abgeschaltet → zurückholen
    if [ -f "/etc/php/$PV/fpm/pool.d/www.conf.aus" ] && [ ! -f "/etc/php/$PV/fpm/pool.d/www.conf" ]; then mv "/etc/php/$PV/fpm/pool.d/www.conf.aus" "/etc/php/$PV/fpm/pool.d/www.conf"; fi
    # gleiche Variablen für Cron (Kommandozeile)
    save_kv "$CONF_DIR/web.env" GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET STATUS_WEBHOOK REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET OPENRSS_TOKEN TWITCH_EXT_CLIENT_ID TWITCH_EXT_SECRET GN_BOT_SSO_SECRET GN_BOT_SSO_URL GN_LIVE_SECRET GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET GN_KOFI_TOKEN GN_GIST_TOKEN "${VOICE_WEB_VARS[@]}"
    chown root:"$APP_USER" "$CONF_DIR/web.env" "$CONF_DIR"; chmod 640 "$CONF_DIR/web.env"; chmod 750 "$CONF_DIR"
    setup_lic_key
    # Kommandozeilen-PHP: gleiche Grenzen
    printf 'memory_limit = 384M\ndate.timezone = %s\n%s\n' "$TZ_NAME" "$([ -x /usr/bin/msmtp ] && echo 'sendmail_path = "/usr/bin/msmtp -t -i"')" > "/etc/php/$PV/cli/conf.d/90-ghostnode.ini"
    svc restart "php$PV-fpm"

    a2enmod -q proxy proxy_fcgi proxy_http setenvif rewrite headers expires deflate ssl http2 mime >/dev/null
    a2dismod -q mpm_prefork >/dev/null 2>&1 || true; a2enmod -q mpm_event >/dev/null 2>&1 || true
    a2disconf -q "php$PV-fpm" >/dev/null 2>&1 || true
    cat > /etc/apache2/conf-available/ghostnode-security.conf <<'EOF'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
Header always set X-Content-Type-Options "nosniff"
Header always set Referrer-Policy "strict-origin-when-cross-origin"
# 9.4: zentrale Sicherheits-Header (die Webseite setzt dieselben als Rückfall; eigene, strengere Werte einzelner Seiten bleiben)
Header setifempty X-Frame-Options "SAMEORIGIN"
Header setifempty Content-Security-Policy "frame-ancestors 'self'; base-uri 'self'; object-src 'none'"
Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"
Header always set Cross-Origin-Opener-Policy "same-origin-allow-popups"
EOF
    a2enconf -q ghostnode-security >/dev/null

    local vh='*:80' extra='    Protocols h2 http/1.1'
    if [ "$FRONT" = nginx ]; then
        need_port "$BACKEND_PORT" apache2
        # Apache nur intern; nginx (vorne) reicht die echte Absender-IP und https weiter
        [ -f /etc/apache2/ports.conf.orig ] || cp /etc/apache2/ports.conf /etc/apache2/ports.conf.orig
        printf '# erzeugt von ghostnode-root.sh – Apache läuft hinter nginx\nListen 127.0.0.1:%s\n' "$BACKEND_PORT" > /etc/apache2/ports.conf
        a2enmod -q remoteip >/dev/null
        vh="127.0.0.1:$BACKEND_PORT"
        extra=$(printf '    RemoteIPHeader X-Forwarded-For\n    RemoteIPInternalProxy 127.0.0.1\n    SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on')
        for f in /etc/apache2/sites-available/ghostnode-hr.conf /etc/apache2/sites-available/ghostnode-bot.conf /etc/apache2/sites-available/ghostnode-turn.conf; do
            [ -f "$f" ] && { a2dissite -q "$(basename "$f" .conf)" >/dev/null 2>&1 || true; rm -f "$f"; }
        done
    fi
    cat > /etc/apache2/sites-available/ghostnode.conf <<EOF
# erzeugt von ghostnode-root.sh
<VirtualHost $vh>
    ServerName $DOMAIN
    ServerAlias www.$DOMAIN
    DocumentRoot $WEB_DIR
    DirectoryIndex index.php index.html
$extra
    <Directory $WEB_DIR>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
        CGIPassAuth On
    </Directory>
    # Git-Daten, Werkzeuge und Daten nie ausliefern (zusätzlich zur .htaccess)
    <DirectoryMatch "^$WEB_DIR/(\.git|data|inc|tools|server|ext)(/|$)">
        Require all denied
    </DirectoryMatch>
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/ghostnode.sock|fcgi://localhost"
    </FilesMatch>
    LimitRequestBody 73400320
    ErrorLog \${APACHE_LOG_DIR}/ghostnode-error.log
    CustomLog \${APACHE_LOG_DIR}/ghostnode-access.log combined
    # phpMyAdmin (geheimer Pfad, nur über pma.php) – Datei schreibt setup_pma, fehlt sie, passiert nichts
    IncludeOptional /etc/apache2/ghostnode-pma*.conf
    # 9.6: F-Droid-Paketquelle (nur statische Dateien, kein PHP) – Datei schreibt „ghostnode fdroid update“
    IncludeOptional /etc/apache2/ghostnode-fdroid*.conf
</VirtualHost>
EOF
    a2ensite -q ghostnode >/dev/null; a2dissite -q 000-default >/dev/null 2>&1 || true
    apache2ctl configtest >/dev/null 2>&1 || die "Apache-Konfiguration fehlerhaft: $(apache2ctl configtest 2>&1 | tail -3)"
    if [ "$FRONT" = nginx ]; then svc enable apache2; svc restart apache2; nginx_site ghostnode "$DOMAIN www.$DOMAIN" "$BACKEND_PORT" web
    else svc enable apache2; svc reload apache2 2>/dev/null || svc restart apache2; fi
    ok "Apache: $DOMAIN → $WEB_DIR$([ "$FRONT" = nginx ] && echo " (über nginx → 127.0.0.1:$BACKEND_PORT)")"
}

# nginx als Reverse Proxy vorne: ein Server-Block je Name, Ziel = interner Port (Apache, Bot, HypeRate, Panel-Zuweisung)
nginx_site() {   # nginx_site NAME "HOSTS" PORT web|sse|plain|redirect – schreibt HTTP + (mit Zertifikat) HTTPS selbst
    local name=$1 hosts=$2 port=$3 kind=$4 f=/etc/nginx/sites-available/$1.conf up
    up=$port; [[ "$up" == *:* ]] || up="127.0.0.1:$up"
    command -v nginx >/dev/null || { apt-get install -y -qq nginx >/dev/null; rm -f /etc/nginx/sites-enabled/default; }
    # HTTPS-Standard: unbekannte Namen ablehnen – sonst beantwortet der erste Block mit Zertifikat alles (z. B. die turn/voice-
    # Umleitung → Weiterleitungs-Schleife). Nur, wenn noch kein anderer default_server auf 443 existiert (z. B. Pterodactyl-Panel).
    local dflt=/etc/nginx/sites-available/00-ghostnode-default-tls.conf
    if [ ! -f "$dflt" ] && ! grep -rqs 'listen[^;]*443[^;]*default_server' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/; then
        { echo "# erzeugt von ghostnode-root.sh – unbekannte Namen auf HTTPS ablehnen"; echo "server {"; echo "    listen 443 ssl default_server;"
          [ -s /proc/net/if_inet6 ] && echo "    listen [::]:443 ssl default_server;"; echo "    server_name _;"; echo "    ssl_reject_handshake on;"; echo "}"; } > "$dflt"
        ln -sf "$dflt" /etc/nginx/sites-enabled/00-ghostnode-default-tls.conf
        nginx -t >/dev/null 2>&1 || rm -f /etc/nginx/sites-enabled/00-ghostnode-default-tls.conf "$dflt"   # zu altes nginx → weglassen
    fi
    # merken, damit „certs“ alle Blöcke mit HTTPS neu schreiben kann
    install -d -m 0750 "$CONF_DIR"; touch "$CONF_DIR/nginx-sites"
    grep -v "^$name|" "$CONF_DIR/nginx-sites" > "$CONF_DIR/nginx-sites.tmp" || true
    printf '%s|%s|%s|%s\n' "$name" "$hosts" "$port" "$kind" >> "$CONF_DIR/nginx-sites.tmp"; mv "$CONF_DIR/nginx-sites.tmp" "$CONF_DIR/nginx-sites"
    install -d -m 0755 /var/www/letsencrypt
    local cert=/etc/letsencrypt/live/ghostnode v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    local tls=""; [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] && tls=1
    body() {   # Inhalt eines Server-Blocks (gleich für HTTP ohne Zertifikat und HTTPS)
        if [ "$kind" = redirect ]; then echo "    location / { return 302 https://$DOMAIN\$request_uri; }"; return; fi
        echo "    access_log /var/log/nginx/$name.access.log;"; echo "    error_log /var/log/nginx/$name.error.log;"
        echo "    client_max_body_size 70m;"
        if [ "$kind" = web ]; then   # Live-Dienst (WebSocket) auf derselben Domain
            echo "    location /live/ {"
            echo "        proxy_pass http://127.0.0.1:$LIVE_PORT;"
            echo "        proxy_http_version 1.1;"
            echo "        proxy_set_header Upgrade \$http_upgrade;"
            echo "        proxy_set_header Connection \"upgrade\";"
            echo "        proxy_set_header Host \$host;"
            echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
            echo "        proxy_read_timeout 3600s;"
            echo "        proxy_send_timeout 3600s;"
            echo "    }"
        fi
        if [ "$kind" = web ] && [ -n "${WEB_DIR:-}" ]; then   # 9.3: Fehlerseiten, die auch ohne PHP/Apache erscheinen (errors/*.html, reines HTML)
            echo "    error_page 413 /__gn_err/413.html;"; echo "    error_page 500 /__gn_err/500.html;"; echo "    error_page 502 /__gn_err/502.html;"
            echo "    error_page 503 /__gn_err/503.html;"; echo "    error_page 504 /__gn_err/504.html;"
            echo "    location ^~ /__gn_err/ { internal; alias $WEB_DIR/errors/; add_header Cache-Control \"no-store\" always; add_header X-Robots-Tag \"noindex\" always; }"
        fi
        echo "    location / {"
        echo "        proxy_pass http://$up;"
        echo "        proxy_http_version 1.1;"
        echo "        proxy_set_header Host \$host;"
        echo "        proxy_set_header X-Real-IP \$remote_addr;"
        echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
        echo "        proxy_set_header X-Forwarded-Proto \$scheme;"
        echo "        proxy_set_header Connection \"\";"
        if [ "$kind" = sse ]; then echo "        proxy_buffering off;"; echo "        proxy_cache off;"; echo "        proxy_read_timeout 3600s;"; echo "        gzip off;"
        else echo "        proxy_read_timeout 120s;"; fi
        echo "    }"
    }
    {
        echo "# erzeugt von ghostnode-root.sh – HTTP$([ -n "$tls" ] && echo ' → HTTPS') für: $hosts (nicht von Hand ändern, wird bei install/certs neu geschrieben)"
        echo "server {"
        echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
        echo "    server_name $hosts;"
        echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
        if [ -n "$tls" ]; then echo "    location / { return 301 https://\$host\$request_uri; }"; else body; fi
        echo "}"
        if [ -n "$tls" ]; then
            echo "server {"
            echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
            echo "    server_name $hosts;"
            echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
            echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_cache shared:GhostNodeSSL:10m;"; echo "    ssl_session_timeout 1d;"
            echo "    add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always;"   # 9.4: mit Subdomains (HSTS_SUBDOMAINS=0 in setup.conf schaltet das ab)
            body
            echo "}"
        fi
    } > "$f"
    unset -f body
    ln -sf "$f" "/etc/nginx/sites-enabled/$name.conf"
    if ! nginx -t >/dev/null 2>&1; then
        # sofort zurücknehmen – nginx (und damit z. B. das Pterodactyl-Panel) läuft mit der alten Konfiguration weiter
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        rm -f "/etc/nginx/sites-enabled/$name.conf" "$f"
        die "nginx-Konfiguration fehlerhaft ($name) – zurückgenommen, nichts verändert: $why"
    fi
    if is_active nginx; then svc reload nginx 2>/dev/null || svc restart nginx; else svc enable nginx 2>/dev/null || true; svc restart nginx; fi   # z. B. frisch installiert, während Apache noch auf 80 lag
}
nginx_refresh() {   # alle gemerkten Blöcke neu schreiben (z. B. nach neuem Zertifikat → HTTPS überall)
    [ -f "$CONF_DIR/nginx-sites" ] || return 0
    local n h p k
    while IFS='|' read -r n h p k; do [ -n "$n" ] && [ -f "/etc/nginx/sites-available/$n.conf" ] && nginx_site "$n" "$h" "$p" "$k"; done < <(cat "$CONF_DIR/nginx-sites")
    return 0
}

write_db_cfg() {   # write_db_cfg PRÄFIX – data/config.php auf die lokale MariaDB
    local cfg="$WEB_DIR/data/config.php" j
    j=$(DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" PRE="$1" php -r 'echo json_encode(["driver"=>"mysql","host"=>"localhost","port"=>3306,"name"=>getenv("DB_NAME"),"user"=>getenv("DB_USER"),"pass"=>getenv("DB_PASS"),"prefix"=>getenv("PRE"),"socket"=>"/run/mysqld/mysqld.sock"], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);')
    install -d -o "$APP_USER" -g "$APP_USER" "$WEB_DIR/data"
    printf '<?php http_response_code(404); exit; ?>\n%s' "$j" > "$cfg"
    chown "$APP_USER:$APP_USER" "$cfg"; chmod 600 "$cfg"
}
mariadb_prefix() {   # Präfix der GhostNode-Tabellen in der MariaDB (z. B. gn_) – dort, wo roles, users und settings zusammen liegen
    mysql --protocol=socket -uroot -N -e "SELECT LEFT(r.table_name, LENGTH(r.table_name) - 5) FROM information_schema.tables r
        JOIN information_schema.tables u ON u.table_schema = r.table_schema AND u.table_name = CONCAT(LEFT(r.table_name, LENGTH(r.table_name) - 5), 'users')
        JOIN information_schema.tables s ON s.table_schema = r.table_schema AND s.table_name = CONCAT(LEFT(r.table_name, LENGTH(r.table_name) - 5), 'settings')
        WHERE r.table_schema = '$DB_NAME' AND r.table_name LIKE '%roles' ORDER BY LENGTH(r.table_name) LIMIT 1" 2>/dev/null || true
}
cmd_bericht() {   # Zustand zum Weitergeben (z. B. an Claude) – ohne Passwörter, Tokens oder Schlüssel
    local mask='s/(pass(word)?|secret|token|key|supw)([^=:]*)[=:]["'"'"' ]*[^"'"'"' ,}]+/\1\3=***/Ig'
    echo "===== GhostNode-Bericht $(date '+%d.%m.%Y %H:%M') ====="
    echo "System:     $(. /etc/os-release; echo "$PRETTY_NAME") · $(uname -r) · $(nproc) Kerne · RAM $(free -h | awk '/^Mem/{print $3"/"$2}') · Platte $(df -h / | awk 'NR==2{print $3"/"$2" ("$5")"}')"
    echo "Rolle:      ${ROLE:-?} · Domain ${DOMAIN:-?} · Datenbank ${DB_ENGINE:-?} · Betrieb ${RUN_MODE:-?} · Auto-Update ${AUTO_UPDATE:-1}"
    echo "Installer:  $(git -C "$(dirname "$(readlink -f "$0")")/.." log -1 --format='%h %cd' --date=short 2>/dev/null || echo ?)"
    want web && echo "Webseite:   $(git -c safe.directory='*' -C "$WEB_DIR" log -1 --format='%h %cd' --date=short 2>/dev/null || echo ?) · DB-Treiber $(grep -o '"driver": *"[a-z]*"' "$WEB_DIR/data/config.php" 2>/dev/null | cut -d'"' -f4 || echo ?) · Präfix $(grep -o '"prefix": *"[A-Za-z0-9_]*"' "$WEB_DIR/data/config.php" 2>/dev/null | cut -d'"' -f4)"
    [ -f /opt/ghostnode/discord-bot/package.json ] && echo "Bot:        $(grep -o '"version": *"[^"]*"' /opt/ghostnode/discord-bot/package.json | cut -d'"' -f4)"
    echo "PHP:        $(php -r 'echo PHP_VERSION;' 2>/dev/null) · Node $(node -v 2>/dev/null) · nginx $(nginx -v 2>&1 | cut -d/ -f2) · MariaDB $(mysql -V 2>/dev/null | grep -o 'Distrib [0-9.]*\|from [0-9.]*' | head -1)"
    [ -f /var/lib/ghostnode/old-db-imported ] && echo "Alte MySQL: übernommen am $(cat /var/lib/ghostnode/old-db-imported) · Spiegeln ${OLD_DB_MIRROR:-0}"
    if [ "$DB_ENGINE" = mariadb ] && want db; then
        local pre; pre=$(mariadb_prefix)
        echo "MariaDB:    $(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'" 2>/dev/null) Tabellen · Präfix ${pre:-–} · Konten: $(mysql --protocol=socket -uroot -N -e "SELECT GROUP_CONCAT(username SEPARATOR ', ') FROM \`$DB_NAME\`.\`${pre}users\`" 2>/dev/null)"
    fi
    echo; echo "--- Dienste"
    local u; for u in nginx apache2 "php$(php_ver 2>/dev/null)-fpm" mariadb ghostnode-live ghostnode-bot ghostnode-lavalink ghostnode-hr coturn mumble-server ghostnode-mumble-auth vsftpd cron fail2ban; do
        if [ -f "/lib/systemd/system/$u.service" ] || [ -f "/etc/systemd/system/$u.service" ] || [ -x "/etc/init.d/$u" ]; then printf '  %-22s %s\n' "$u" "$(is_active "$u" && echo läuft || echo AUS)"; fi
    done
    if mstdn_installed; then (mstdn_load; echo; echo "--- Mastodon"; echo "  https://$MSTDN_HOST · ${MSTDN_INSTALLED:-?} (fest $MSTDN_VERSION) · Registrierung $MSTDN_REG · SSO $MSTDN_SSO"
        mstdn_dc ps --format '{{.Service}} {{.State}}' 2>/dev/null | sed 's/^/  /'); fi
    _cl_names=$(cloud_names 2>/dev/null || true)
    if [ -n "$_cl_names" ]; then (echo; echo "--- Cloud-Kopie (je Ziel)"
        while IFS= read -r _n; do cloud_use "$_n" && cloud_load && cloud_last || continue
            echo "  $_n: $([ "$CLOUD_ENABLED" = 1 ] && echo an || echo aus) · ${CLOUD_TYPE:-?} · $CLOUD_REMOTE:$CLOUD_DIR · behalten $CLOUD_KEEP$([ "${CLOUD_LOCK_DAYS:-0}" -gt 0 ] && echo " · Object Lock $CLOUD_LOCK_DAYS T") · letzter Lauf $(cloud_when "$CL_TIME") rc=${CL_RC:-–} · letzter Erfolg $(cloud_when "$CL_OK")${CL_COUNT:+ · $CL_COUNT Backups}${CL_TOTAL:+ · $(cloud_size "$CL_TOTAL")}$([ "$CL_CLIENT" = standard ] && echo " · ⚠ Standard-client_id")"
        done <<<"$_cl_names"); fi
    if fd_enabled; then echo; echo "--- F-Droid-Paketquelle"; echo "  https://$DOMAIN/fdroid/repo · $(grep -oE '"updated":[0-9]+' "$(fd_web_dir)/status.json" 2>/dev/null | cut -d: -f2 | xargs -r -I{} date -d @{} '+%d.%m. %H:%M' || true) · $(ls "$FD_WORK"/repo/*.apk 2>/dev/null | wc -l) APKs"; fi
    echo; echo "--- Geplante Aufgaben"; for u in /var/lib/ghostnode/cron-*.status; do [ -f "$u" ] && { read -r t rc < "$u"; printf '  %-22s %s rc=%s\n' "$(basename "$u" .status | cut -c6-)" "$(date -d "@$t" '+%d.%m. %H:%M')" "$rc"; }; done
    echo; echo "--- Letzte Fehler Webseite (apache)"; tail -n 12 /var/log/apache2/ghostnode-error.log 2>/dev/null | cut -c1-300 | sed -E "$mask" | sed 's/^/  /'
    echo; echo "--- Letzte Fehler PHP-FPM"; tail -n 8 /var/log/php*-fpm.log 2>/dev/null | cut -c1-300 | sed -E "$mask" | sed 's/^/  /'
    for u in ghostnode-bot ghostnode-hr ghostnode-live ghostnode-mumble-auth; do echo; echo "--- $u (letzte Zeilen)"; journalctl -u "$u" -n 6 --no-pager -o cat 2>/dev/null | cut -c1-240 | sed -E "$mask" | sed 's/^/  /'; done
    echo; echo "--- Cron-Protokoll"; tail -n 10 /var/log/ghostnode-cron.log 2>/dev/null | sed 's/^/  /'
    echo "===== Ende (enthält keine Passwörter/Schlüssel) ====="
}
cmd_usedb() {   # Webseite auf die lokale MariaDB umschalten (z. B. nach Übernahme der alten MySQL)
    step "Webseite auf MariaDB umschalten"
    want web && [ "$DB_ENGINE" = mariadb ] || die "Nur mit Rolle „alles“ und MariaDB."
    local pre n cfg="$WEB_DIR/data/config.php"
    pre=$(mariadb_prefix)
    n=$(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'" 2>/dev/null || echo 0)
    [ "${n:-0}" -gt 0 ] && [ -n "$pre$(mysql --protocol=socket -uroot -N -e "SHOW TABLES IN \`$DB_NAME\` LIKE 'users'" 2>/dev/null)" ] || die "In MariaDB „$DB_NAME“ liegt noch keine GhostNode-Datenbank – zuerst: $0 olddb"
    ok "MariaDB „$DB_NAME“: $n Tabellen, Präfix „${pre:-–}“"
    echo "  Konten dort:"; mysql --protocol=socket -uroot -N -e "SELECT CONCAT('    ', username, IF(last_login IS NULL, '', CONCAT('  (zuletzt ', last_login, ')'))) FROM \`$DB_NAME\`.\`${pre}users\` ORDER BY username" 2>/dev/null | head -20
    if [ -f "$cfg" ] && grep -q '"driver": *"mysql"' "$cfg" && grep -q "\"prefix\": *\"$pre\"" "$cfg"; then ok "Webseite nutzt MariaDB bereits"; return 0; fi
    if [ "$YES" != 1 ] && [ -t 0 ]; then read -r -p "  Webseite jetzt auf diese Daten umschalten? (SQLite-Stand wird gesichert) [j/N] " a; [[ "$a" =~ ^[jJyY] ]] || { warn "abgebrochen"; return 0; }; fi
    [ -f "$cfg" ] && cp -a "$cfg" "$cfg.vor-umschalten-$(date +%Y%m%d-%H%M%S)"
    write_db_cfg "$pre"
    svc reload "php$(php_ver)-fpm" 2>/dev/null || true
    ok "Webseite nutzt jetzt MariaDB (Präfix „$pre“) – alte Einstellung gesichert als data/config.php.vor-umschalten-…"
    echo "  Anmelden mit deinem alten Konto (Passwort vergessen? $0 login passwort BENUTZER)"
}
sqlite_users() {   # Anzahl Benutzer in den SQLite-Dateien der Webseite (0 = leer/frisch)
    php -r '$n = 0; foreach (glob($argv[1] . "/data/{,db/}*.{sqlite,db}", GLOB_BRACE) ?: [] as $f) { try { $p = new PDO("sqlite:" . $f); $n += (int)$p->query("SELECT COUNT(*) FROM users")->fetchColumn(); } catch (Throwable $e) {} } echo $n;' "$WEB_DIR" 2>/dev/null || echo 0
}
setup_db() {
    step "Datenbank ($DB_ENGINE)"
    local cfg="$WEB_DIR/data/config.php"
    if [ "$DB_ENGINE" = sqlite ]; then
        [ -f "$cfg" ] || ok "SQLite – nichts einzurichten (Datei liegt in data/)"
        return
    fi
    local dbsvc=mariadb
    if dpkg -l 'mysql-server*' 2>/dev/null | grep -q '^ii'; then
        dbsvc=mysql; ok "vorhandene MySQL wird mitbenutzt (z. B. vom Pterodactyl-Panel) – nur eigene Datenbank + Benutzer"
    else apt-get install -y -qq mariadb-server >/dev/null; fi
    svc enable "$dbsvc"
    for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
    mysql --protocol=socket -uroot <<EOF
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    # Zugang für die Webseite – gleiches Format wie Admin → Datenbank (data/config.php)
    if [ -f "$cfg" ] && ! grep -q '"driver": *"mysql"' "$cfg"; then
        # SQLite-Einstellung vorhanden (z. B. weil die Seite vor der Datenbank aufgerufen wurde): umstellen, wenn dort noch nichts
        # Wichtiges liegt oder die alte MySQL übernommen wurde – sonst würde die Seite die MariaDB nie benutzen
        local n; n=$(sqlite_users)
        if [ -f /var/lib/ghostnode/old-db-imported ] || [ "$n" = 0 ]; then
            cp -a "$cfg" "$cfg.sqlite-$(date +%Y%m%d-%H%M%S)"; local p2; p2=$(mariadb_prefix); write_db_cfg "${p2:-gn_}"
            ok "Webseite von SQLite auf MariaDB umgestellt$([ "$n" != 0 ] && echo " (SQLite hatte $n Benutzer – MariaDB mit der übernommenen alten MySQL ist maßgeblich)")"
        else
            warn "data/config.php nutzt SQLite mit $n Benutzer(n) – nicht überschrieben. Zu MariaDB umziehen: Admin → Datenbank (Zugang steht in $CRED)."
        fi
    else
        local pre=gn_; [ -f "$cfg" ] && pre=$(grep -o '"prefix": *"[A-Za-z0-9_]*"' "$cfg" | sed -E 's/.*"([A-Za-z0-9_]*)"$/\1/')
        write_db_cfg "${pre:-gn_}"
    fi
    ok "MariaDB: Datenbank „$DB_NAME“, Benutzer „$DB_USER“ (nur lokal)"
}

# ---------------------------------------------------------------- Feinabstimmung: PHP-FPM + MariaDB nach Kernen und RAM
# >>> gn-tune (Block wird von tools/tests/server_tune_test.sh herausgelöst und mit Mocks geprüft – keine Abhängigkeit nach außen)
# Rechnung (alles in MB, ganzzahlig):
#   frei   = RAM − System (5 %, mind. 1024) − andere Dienste (20 %, höchstens 3072: Bot, Live, HypeRate, Lavalink, Mumble, nginx, Apache)
#            − Spielserver (50 %, nur wenn Pterodactyl-/Pelican-Wings da ist; TUNE_GAMES_PCT) − TUNE_RESERVE_MB; mindestens RAM/8
#   InnoDB = min(RAM/4, frei·2/5, 16384), auf 128 MB abgerundet (ab 2 GB auf 1024 MB), mindestens 128 – nur mit lokaler MariaDB/MySQL
#   PHP    = (frei − InnoDB)/2 ÷ Worker-Größe (Durchschnitt der laufenden ghostnode-Worker, auf 16 MB aufgerundet, sonst 64 MB),
#            höchstens 6 je Kern (max. 200), mindestens 4; Reserven: min = Kerne/2 (≥ 2), max = Kerne·2, Start = Mitte
#   max_connections = PHP-Worker + 64 (mind. 151 = MariaDB-Standard), damit Panel, Bot und Cron neben vollem PHP Platz haben
# Eigene Werte/abschalten: /etc/ghostnode/tune.conf (TUNE=off, TUNE_PHP=off, TUNE_DB=off, PHP_MAX_CHILDREN=…, DB_BUFFER_POOL_MB=… usw.)
TUNE_CONF=${TUNE_CONF:-${CONF_DIR:-/etc/ghostnode}/tune.conf}
TUNE_KEYS=(TUNE TUNE_PHP TUNE_DB PHP_MAX_CHILDREN PHP_START_SERVERS PHP_MIN_SPARE PHP_MAX_SPARE PHP_MAX_REQUESTS PHP_WORKER_MB DB_BUFFER_POOL_MB DB_MAX_CONNECTIONS TUNE_RESERVE_MB TUNE_GAMES_PCT)
tune_load() {   # tune.conf lesen – nur bekannte Schlüssel, nur on/off bzw. Zahlen; die Datei wird nie als Script ausgeführt
    local line k v
    for k in "${TUNE_KEYS[@]}"; do printf -v "T_$k" '%s' ''; done
    [ -r "$TUNE_CONF" ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%%#*}
        [[ "$line" =~ ^[[:space:]]*([A-Z_]+)[[:space:]]*=[[:space:]]*[\"\']?([A-Za-z0-9]*)[\"\']?[[:space:]]*$ ]] || continue
        k=${BASH_REMATCH[1]}; v=${BASH_REMATCH[2]}
        case " ${TUNE_KEYS[*]} " in *" $k "*) ;; *) continue ;; esac
        case "$k" in
            TUNE|TUNE_PHP|TUNE_DB) case "${v,,}" in on|an|1|ja|yes) v=on ;; off|aus|0|nein|no) v=off ;; *) continue ;; esac ;;
            *) [[ "$v" =~ ^[0-9]{1,7}$ ]] || continue; v=$((10#$v)) ;;
        esac
        printf -v "T_$k" '%s' "$v"
    done < "$TUNE_CONF"
    return 0
}
tune_mem_mb() { awk '/^MemTotal:/{printf "%d", $2/1024; f=1; exit} END{if(!f) print 0}' "${TUNE_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0; }
tune_cores() { local n=${TUNE_NPROC:-}; [ -n "$n" ] || n=$(nproc 2>/dev/null || echo 1); [[ "$n" =~ ^[0-9]+$ ]] && [ "$n" -ge 1 ] || n=1; echo "$n"; }
tune_worker_rss_kb() { ps -eo rss=,args= 2>/dev/null | awk '/php-fpm: pool ghostnode *$/ {print $1}' || true; }   # RSS je Worker (KB)
tune_worker() {   # → TUNE_WORKER_MB + TUNE_WORKER_SRC
    local n=0 sum=0 r avg
    if [ -n "${T_PHP_WORKER_MB:-}" ] && [ "$T_PHP_WORKER_MB" -ge 8 ]; then TUNE_WORKER_MB=$T_PHP_WORKER_MB; TUNE_WORKER_SRC="fest ($TUNE_CONF)"; return 0; fi
    while read -r r; do [[ "$r" =~ ^[0-9]+$ ]] && { n=$((n + 1)); sum=$((sum + r)); }; done < <(tune_worker_rss_kb)
    if [ "$n" -lt 3 ]; then TUNE_WORKER_MB=64; TUNE_WORKER_SRC="angenommen"; return 0; fi
    avg=$(( (sum / n + 1023) / 1024 )); avg=$(( (avg + 15) / 16 * 16 )); [ "$avg" -lt 32 ] && avg=32
    TUNE_WORKER_MB=$avg; TUNE_WORKER_SRC="gemessen, $n Worker"
}
tune_calc() {   # tune_calc RAM_MB KERNE WORKER_MB LOKALE_DB(0|1) SPIELSERVER(0|1) → TUNE_PM_* und TUNE_DB_*
    local mem=$1 cores=$2 wmb=$3 has_db=$4 games=$5
    [ "$cores" -ge 1 ] || cores=1; [ "$wmb" -ge 8 ] || wmb=64
    local os=$(( mem * 5 / 100 )) svc=$(( mem * 20 / 100 )) gpct=0
    [ "$os" -lt 1024 ] && os=1024; [ "$svc" -gt 3072 ] && svc=3072
    [ "$games" = 1 ] && gpct=50; [ -n "${T_TUNE_GAMES_PCT:-}" ] && gpct=$T_TUNE_GAMES_PCT; [ "$gpct" -gt 90 ] && gpct=90
    local avail=$(( mem - os - svc - mem * gpct / 100 - ${T_TUNE_RESERVE_MB:-0} ))
    [ "$avail" -lt $(( mem / 8 )) ] && avail=$(( mem / 8 ))
    local db=0 c
    if [ "$has_db" = 1 ]; then
        db=$(( mem / 4 )); c=$(( avail * 2 / 5 )); [ "$db" -gt "$c" ] && db=$c; [ "$db" -gt 16384 ] && db=16384
        if [ "$db" -ge 2048 ]; then db=$(( db / 1024 * 1024 )); else db=$(( db / 128 * 128 )); fi
        [ "$db" -lt 128 ] && db=128
        [ -n "${T_DB_BUFFER_POOL_MB:-}" ] && [ "$T_DB_BUFFER_POOL_MB" -ge 32 ] && db=$T_DB_BUFFER_POOL_MB
    fi
    local budget=$(( (avail - db) / 2 )); [ "$budget" -lt 0 ] && budget=0
    local ch=$(( budget / wmb )) cap=$(( cores * 6 ))
    [ "$cap" -gt 200 ] && cap=200; [ "$ch" -gt "$cap" ] && ch=$cap; [ "$ch" -lt 4 ] && ch=4
    [ -n "${T_PHP_MAX_CHILDREN:-}" ] && ch=$T_PHP_MAX_CHILDREN; [ "$ch" -lt 1 ] && ch=1
    local mins=$(( cores / 2 )) maxs=$(( cores * 2 ))
    [ "$mins" -lt 2 ] && mins=2; [ "$maxs" -lt $(( mins + 2 )) ] && maxs=$(( mins + 2 ))
    [ -n "${T_PHP_MIN_SPARE:-}" ] && mins=$T_PHP_MIN_SPARE; [ -n "${T_PHP_MAX_SPARE:-}" ] && maxs=$T_PHP_MAX_SPARE
    [ "$maxs" -gt "$ch" ] && maxs=$ch; [ "$mins" -gt "$maxs" ] && mins=$maxs; [ "$mins" -lt 1 ] && mins=1; [ "$maxs" -lt "$mins" ] && maxs=$mins
    local start=$(( mins + (maxs - mins) / 2 ))
    [ -n "${T_PHP_START_SERVERS:-}" ] && start=$T_PHP_START_SERVERS
    [ "$start" -lt "$mins" ] && start=$mins; [ "$start" -gt "$maxs" ] && start=$maxs
    local req=${T_PHP_MAX_REQUESTS:-1000}; [ "$req" -ge 0 ] || req=1000
    local conn=0
    if [ "$has_db" = 1 ]; then conn=$(( ch + 64 )); [ "$conn" -lt 151 ] && conn=151; [ -n "${T_DB_MAX_CONNECTIONS:-}" ] && [ "$T_DB_MAX_CONNECTIONS" -ge 10 ] && conn=$T_DB_MAX_CONNECTIONS; fi
    TUNE_AVAIL_MB=$avail TUNE_PM_MAX=$ch TUNE_PM_START=$start TUNE_PM_MIN=$mins TUNE_PM_MAXSPARE=$maxs TUNE_PM_REQ=$req TUNE_DB_POOL_MB=$db TUNE_DB_CONN=$conn
}
tune_has_db() { [ "${DB_ENGINE:-}" = mariadb ] && want db && command -v mysql >/dev/null 2>&1; }
tune_has_games() { [ "${PTERO:-0}" = 1 ] || [ -x "${PEL_WINGS_BIN:-/usr/local/bin/pelican-wings}" ]; }
tune_prepare() {   # Werte einmal je Lauf berechnen
    [ -n "${TUNE_READY:-}" ] && return 0
    tune_load; tune_worker
    TUNE_MEM_MB=$(tune_mem_mb); TUNE_CORES=$(tune_cores)
    local db=0 g=0; tune_has_db && db=1; tune_has_games && g=1
    TUNE_GAMES=$g
    tune_calc "$TUNE_MEM_MB" "$TUNE_CORES" "$TUNE_WORKER_MB" "$db" "$g"
    TUNE_READY=1
}
tune_pm_lines() {   # tune_pm_lines [POOL] – pm-Zeilen für den ghostnode-Pool (abgeschaltet: die vorhandenen Zeilen bzw. die alten Standardwerte)
    local pool=${1:-}
    tune_prepare
    if [ "${T_TUNE:-on}" = off ] || [ "${T_TUNE_PHP:-on}" = off ]; then
        if [ -n "$pool" ] && [ -f "$pool" ] && grep -qE '^pm\.max_children[[:space:]]*=' "$pool"; then
            grep -E '^pm(\.(max_children|start_servers|min_spare_servers|max_spare_servers|max_requests))?[[:space:]]*=' "$pool"; return 0
        fi
        printf '%s\n' "pm = dynamic" "pm.max_children = 24" "pm.start_servers = 4" "pm.min_spare_servers = 2" "pm.max_spare_servers = 8" "pm.max_requests = 1000"; return 0
    fi
    printf '%s\n' "pm = dynamic" "pm.max_children = $TUNE_PM_MAX" "pm.start_servers = $TUNE_PM_START" "pm.min_spare_servers = $TUNE_PM_MIN" \
        "pm.max_spare_servers = $TUNE_PM_MAXSPARE" "pm.max_requests = $TUNE_PM_REQ"
}
tune_pool_render() {   # tune_pool_render POOL – Pool-Datei mit neuen pm-Zeilen auf stdout (alles andere bleibt Zeichen für Zeichen)
    GN_PM_LINES=$(tune_pm_lines "$1") awk '
        /^pm(\.(max_children|start_servers|min_spare_servers|max_spare_servers|max_requests))?[[:space:]]*=/ { if (!d) { print ENVIRON["GN_PM_LINES"]; d = 1 }; next }
        { print } END { if (!d) print ENVIRON["GN_PM_LINES"] }' "$1"
}
tune_db_render() {
    echo "# erzeugt von ghostnode-root.sh (install/update) – eigene Werte bitte in $TUNE_CONF, nicht hier (wird überschrieben)"
    echo "# Grundlage: $TUNE_MEM_MB MB RAM, $TUNE_CORES Kerne$([ "${TUNE_GAMES:-0}" = 1 ] && echo ', Spielserver-Reserve')"
    echo "[mysqld]"
    echo "innodb_buffer_pool_size = ${TUNE_DB_POOL_MB}M"
    echo "max_connections = $TUNE_DB_CONN"
}
tune_backup() {   # tune_backup DATEI – Kopie DATEI.bak-ghostnode-ZEIT (Name endet nie auf .conf/.cnf → wird nicht mitgeladen); die letzten 3 bleiben
    local f=$1 old
    TUNE_LAST_BAK=; [ -f "$f" ] || return 0
    TUNE_LAST_BAK="$f.bak-ghostnode-$(date +%Y%m%d-%H%M%S)"; cp -a "$f" "$TUNE_LAST_BAK"
    while IFS= read -r old; do rm -f -- "$old"; done < <(ls -1t "$f".bak-ghostnode-* 2>/dev/null | tail -n +4)
}
tune_swap() {   # tune_swap DATEI NEU PRÜFBEFEHL… → 0 geändert+gültig, 2 unverändert, 1 ungültig (alter Stand ist zurück)
    local f=$1 new=$2 had=0; shift 2
    if [ -f "$f" ] && cmp -s "$f" "$new"; then rm -f "$new"; return 2; fi
    if [ -f "$f" ]; then had=1; tune_backup "$f"; cat "$new" > "$f"; else install -m 0644 "$new" "$f"; fi
    rm -f "$new"
    TUNE_LAST_ERR=$("$@" 2>&1 >/dev/null) && { TUNE_LAST_ERR=""; return 0; }
    if [ "$had" = 1 ]; then cat "$TUNE_LAST_BAK" > "$f"; rm -f "$TUNE_LAST_BAK"; else rm -f "$f"; fi   # Stand wie vorher → Kopie unnötig
    return 1
}
tune_fpm_test() { "${TUNE_FPM_BIN:-php-fpm$1}" -t; }
tune_php() {   # tune_php PHP-VERSION
    local pv=$1 pool=${TUNE_POOL:-/etc/php/$1/fpm/pool.d/ghostnode.conf} new rc=0 before
    [ -f "$pool" ] || { warn "PHP-FPM-Pool $pool fehlt – Feinabstimmung übersprungen (zuerst: $0 install)."; return 0; }
    before=$(awk -F'=' '/^pm\.max_children/{gsub(/ /,"",$2); print $2}' "$pool")
    new=$(mktemp); tune_pool_render "$pool" > "$new"
    tune_swap "$pool" "$new" tune_fpm_test "$pv" || rc=$?
    case $rc in
        2) ok "PHP-FPM: unverändert – max_children $TUNE_PM_MAX, Start $TUNE_PM_START, Reserve $TUNE_PM_MIN–$TUNE_PM_MAXSPARE, max_requests $TUNE_PM_REQ" ;;
        1) warn "PHP-FPM: neue Werte ungültig (php-fpm$pv -t) – alter Stand bleibt, nichts neu geladen." ;;
        0) if svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null; then
               ok "PHP-FPM: max_children ${before:-?} → $TUNE_PM_MAX, Start $TUNE_PM_START, Reserve $TUNE_PM_MIN–$TUNE_PM_MAXSPARE, max_requests $TUNE_PM_REQ (Sicherung: $pool.bak-ghostnode-…)"
           else
               cat "$TUNE_LAST_BAK" > "$pool"; svc restart "php$pv-fpm" 2>/dev/null || true
               warn "PHP-FPM ließ sich mit den neuen Werten nicht neu laden – alter Stand ist zurück."
           fi ;;
    esac
}
tune_db_cnf() {
    if [ -n "${TUNE_DB_CNF:-}" ]; then echo "$TUNE_DB_CNF"
    elif [ -d /etc/mysql/mariadb.conf.d ]; then echo /etc/mysql/mariadb.conf.d/90-ghostnode.cnf
    elif [ -d /etc/mysql/mysql.conf.d ]; then echo /etc/mysql/mysql.conf.d/90-ghostnode.cnf
    else echo /etc/mysql/conf.d/90-ghostnode.cnf; fi
}
tune_db_validate() {   # Konfiguration prüfen, ohne den laufenden Server anzufassen
    local bin; bin=$(command -v mariadbd || command -v mysqld || ls /usr/sbin/mariadbd /usr/sbin/mysqld 2>/dev/null | head -1 || true)
    [ -n "$bin" ] || return 1
    if ! "$bin" --version 2>/dev/null | grep -qi mariadb; then "$bin" --validate-config --user=mysql; return; fi   # MySQL ≥ 8.0.16
    # MariaDB: bricht bei unbekannten/falschen Einträgen ab. Als root mit --user=root: kein Benutzerwechsel nötig – auf manchen VPS
    # (Container ohne setuid/setgroups) scheitert --user=mysql sonst mit „Cannot change uid/gid (errno: 1)“, obwohl die Datei stimmt.
    local u=mysql; [ "$(id -u)" = 0 ] && u=root
    "$bin" --help --verbose --user="$u" >/dev/null
}
tune_db_sql() { mysql --protocol=socket -uroot -N -e "$1" 2>/dev/null; }
tune_db() {
    local f new rc=0 cur_pool cur_conn want_pool
    f=$(tune_db_cnf)
    [ -d "$(dirname "$f")" ] || { warn "MariaDB-Konfigurationsordner $(dirname "$f") fehlt – Datenbank-Feinabstimmung übersprungen."; return 0; }
    new=$(mktemp); tune_db_render > "$new"
    tune_swap "$f" "$new" tune_db_validate || rc=$?
    if [ "$rc" = 1 ]; then
        local why; why=$(printf '%s\n' "$TUNE_LAST_ERR" | grep -v '\[Warning\]' | grep -v '^[[:space:]]*$' | tail -3 | cut -c1-200)
        if tune_db_validate >/dev/null 2>&1; then
            warn "MariaDB: neue Einstellungen ungültig – $f bleibt beim alten Stand, Datenbank wurde nicht angefasst.${why:+ Grund: $why}"
        else
            # Prüfung scheitert auch mit dem alten Stand → ein Fehler in einer anderen Datei unter /etc/mysql, nicht in unseren Werten
            warn "MariaDB: Feinabstimmung übersprungen – die vorhandene MariaDB-Konfiguration besteht die Prüfung schon ohne GhostNode-Werte nicht (Datenbank läuft weiter wie bisher).${why:+ Meldung: $why} Prüfen: mariadbd --help --verbose --user=root >/dev/null"
        fi
        return 0
    fi
    # beide Werte sind zur Laufzeit änderbar → ohne Neustart übernehmen (InnoDB vergrößert/verkleinert den Puffer im Betrieb)
    want_pool=$(( TUNE_DB_POOL_MB * 1048576 ))
    cur_pool=$(tune_db_sql "SELECT @@innodb_buffer_pool_size" || true); cur_conn=$(tune_db_sql "SELECT @@max_connections" || true)
    if [[ "$cur_pool" =~ ^[0-9]+$ ]]; then
        if [ "$cur_pool" != "$want_pool" ] && ! tune_db_sql "SET GLOBAL innodb_buffer_pool_size = $want_pool" >/dev/null; then warn "MariaDB: Puffer wird erst beim nächsten Neustart der Datenbank aktiv"; fi
        if [ "$cur_conn" != "$TUNE_DB_CONN" ]; then tune_db_sql "SET GLOBAL max_connections = $TUNE_DB_CONN" >/dev/null || true; fi
        if [ "$rc" = 2 ] && [ "$cur_pool" = "$want_pool" ] && [ "$cur_conn" = "$TUNE_DB_CONN" ]; then ok "MariaDB: unverändert – innodb_buffer_pool_size $TUNE_DB_POOL_MB MB, max_connections $TUNE_DB_CONN"
        else ok "MariaDB: innodb_buffer_pool_size $(( cur_pool / 1048576 )) MB → $TUNE_DB_POOL_MB MB, max_connections ${cur_conn:-?} → $TUNE_DB_CONN (ohne Neustart; $f$([ "$rc" = 0 ] && echo ", Sicherung $f.bak-ghostnode-…"))"; fi
    else
        ok "MariaDB: innodb_buffer_pool_size $TUNE_DB_POOL_MB MB, max_connections $TUNE_DB_CONN in $f (gilt ab dem nächsten Start der Datenbank)"
    fi
}
tune_conf_example() {
    [ -e "$TUNE_CONF" ] && return 0
    cat > "$TUNE_CONF" <<'EOF'
# GhostNode – Feinabstimmung (ghostnode install/update). Leer = automatisch nach Kernen und RAM. Nur Zahlen bzw. on/off.
#TUNE=off                 # gar nichts anpassen (PHP-FPM und Datenbank bleiben, wie sie sind)
#TUNE_PHP=off             # nur PHP-FPM nicht anfassen
#TUNE_DB=off              # nur die Datenbank nicht anfassen
#PHP_MAX_CHILDREN=48
#PHP_START_SERVERS=12
#PHP_MIN_SPARE=6
#PHP_MAX_SPARE=24
#PHP_MAX_REQUESTS=1000
#PHP_WORKER_MB=64         # angenommene Größe eines PHP-Workers (sonst gemessen)
#DB_BUFFER_POOL_MB=8192   # innodb_buffer_pool_size in MB
#DB_MAX_CONNECTIONS=200
#TUNE_RESERVE_MB=4096     # zusätzlich freihalten (z. B. für andere Programme)
#TUNE_GAMES_PCT=50        # Anteil des RAM für Spielserver (Standard 50 mit Wings, sonst 0)
EOF
    chmod 644 "$TUNE_CONF"
}
tune_server() {   # von install und update: Werte berechnen, PHP-FPM-Pool und MariaDB-Drop-in schreiben, prüfen, nur bei Änderung neu laden
    step "Feinabstimmung (PHP-FPM, Datenbank)"
    tune_conf_example 2>/dev/null || true
    TUNE_READY=; tune_prepare
    if [ "${T_TUNE:-on}" = off ]; then ok "abgeschaltet (TUNE=off in $TUNE_CONF) – nichts geändert"; return 0; fi
    ok "Grundlage: $TUNE_CORES Kerne, $TUNE_MEM_MB MB RAM, PHP-Worker ≈ $TUNE_WORKER_MB MB ($TUNE_WORKER_SRC)$([ "$TUNE_GAMES" = 1 ] && echo ', Reserve für Spielserver') → für PHP + Datenbank $TUNE_AVAIL_MB MB"
    if want web; then
        if [ "${T_TUNE_PHP:-on}" = off ]; then ok "PHP-FPM: abgeschaltet (TUNE_PHP=off)"; else tune_php "$(php_ver)"; fi
    fi
    if tune_has_db; then
        if [ "${T_TUNE_DB:-on}" = off ]; then ok "MariaDB: abgeschaltet (TUNE_DB=off)"; else tune_db; fi
    elif want web; then ok "Datenbank: ${DB_ENGINE:-sqlite} – keine MariaDB-Einstellungen nötig"; fi
    ok "eigene Werte: $TUNE_CONF"
}
# <<< gn-tune

# ---------------------------------------------------------------- alte MySQL: einmal übernehmen, danach als Backup-Ziel
old_db_cnf() {   # Zugang zur alten MySQL (nur root lesbar)
    umask 077
    printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\ndefault-character-set=utf8mb4\n' "$OLD_DB_HOST" "${OLD_DB_PORT:-3306}" "$OLD_DB_USER" "${OLD_DB_PASS//\"/\\\"}" > "$CONF_DIR/old-db.cnf"
    chmod 600 "$CONF_DIR/old-db.cnf"; umask 022
}
setup_olddb() {
    [ -n "${OLD_DB_HOST:-}" ] && [ "$DB_ENGINE" = mariadb ] || return 0
    step "Alte MySQL ($OLD_DB_USER@$OLD_DB_HOST/$OLD_DB_NAME)"
    old_db_cnf
    local err
    if ! err=$(mysql --defaults-extra-file="$CONF_DIR/old-db.cnf" --connect-timeout=15 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()" "$OLD_DB_NAME" 2>&1); then
        warn "Alte MySQL nicht erreichbar: ${err##*: } – in Plesk beim Datenbank-Benutzer Fernzugriff erlauben (Host $(public_ip) oder beliebig), Port $OLD_DB_PORT beim alten Anbieter offen? Danach: $0 olddb"
        return 0
    fi
    ok "erreichbar – $err Tabellen"
    mkdir -p /var/lib/ghostnode
    if [ -f /var/lib/ghostnode/old-db-imported ]; then ok "schon übernommen am $(cat /var/lib/ghostnode/old-db-imported) – neu holen mit: $0 olddb --force"
    else
        ( MIG_DB_ONLY=1 MIG_FROM=$OLD_DB_HOST MIG_SRC_PORT=${OLD_DB_PORT:-3306} MIG_SRC_DB=$OLD_DB_NAME MIG_SRC_USER=$OLD_DB_USER MIG_SRC_PASS=$OLD_DB_PASS MIG_DB="" MIG_FILES=""; export MIG_SRC_PASS; cmd_migrate ) \
            && date '+%d.%m.%Y %H:%M' > /var/lib/ghostnode/old-db-imported \
            || { warn "Übernahme der alten MySQL fehlgeschlagen – vorheriger Stand ist wiederhergestellt. Erneut: $0 olddb"; return 0; }
        warn "Ohne die Schlüsseldateien aus Plesk (data/keys) lassen sich verschlüsselt gespeicherte Werte nicht lesen: im Admin „Mit Discord anmelden“ (Client-Secret) neu eintragen und das VRChat-Dienstkonto neu verbinden."
    fi
    [ "${OLD_DB_MIRROR:-0}" = 1 ] && ok "Alte MySQL ist ab jetzt Backup-Ziel: jede Nacht (03:17) wird die neue Datenbank dorthin gespiegelt" || ok "Alte MySQL bleibt unverändert (kein Spiegeln)"
}

setup_live() {
    step "Live-Dienst (Fernsteuerung in Echtzeit, https://$DOMAIN/live/)"
    local dir=/opt/ghostnode/live src=/opt/ghostnode/src/vrc_nexus rc=0
    install -d -m 0755 /opt/ghostnode /opt/ghostnode/src "$dir"
    svc_user gn-live   # 9.4: eigener Benutzer, Code gehört root
    if [ -d "$src/.git" ]; then git_v "$src" sparse-checkout add apps/nexus-live 2>/dev/null || true; gn_git_update "$src" || rc=$?; [ "$rc" = 0 ] || warn "vrc_nexus nicht aktualisiert: $GN_GIT_INFO – alte Version bleibt."
    else
        git clone -q --depth 1 --filter=blob:none --sparse "$REPO_NEXUS" "$src" || die "Live-Dienst konnte nicht geholt werden ($REPO_NEXUS)."
        git_v "$src" sparse-checkout set apps/hyperate-relay apps/nexus-live
    fi
    code_perms "$src"
    [ -f "$src/apps/nexus-live/live.js" ] || { warn "apps/nexus-live fehlt im Repo – Live-Dienst übersprungen (App nutzt den Briefkasten)."; return 0; }
    install -o root -g root -m 0644 "$src/apps/nexus-live/live.js" "$src/apps/nexus-live/package.json" "$dir/"
    code_perms "$dir"
    local PORT=$LIVE_PORT HOST=127.0.0.1 SITE_BACKEND="http://127.0.0.1:$BACKEND_PORT" SITE_HOST="$DOMAIN"
    save_kv "$CONF_DIR/live.env" LIVE_SECRET PORT HOST SITE_BACKEND SITE_HOST; chmod 600 "$CONF_DIR/live.env"
    need_port "$LIVE_PORT" node
    write_unit ghostnode-live "GhostNode Live (Echtzeit für VRC Nexus)" "$dir" live.js "$CONF_DIR/live.env" gn-live
    svc enable ghostnode-live; svc restart ghostnode-live
    ok "läuft auf 127.0.0.1:$LIVE_PORT → wss://$DOMAIN/live/ws"
}

setup_hr() {
    step "HypeRate-Weiterleitung ($HR_HOST)"
    if [ "$RUN_MODE" = egg ]; then
        nginx_site ghostnode-hr "$HR_HOST" "$HR_UPSTREAM" sse
        ok "läuft in Pterodactyl (Egg „GhostNode HypeRate-Weiterleitung“, Zuweisung $HR_UPSTREAM) → https://$HR_HOST"
        return 0
    fi
    local dir=/opt/ghostnode/hyperate-relay src=/opt/ghostnode/src/vrc_nexus rc=0
    install -d -m 0755 /opt/ghostnode /opt/ghostnode/src "$dir"
    svc_user gn-hr   # 9.4: eigener Benutzer, Code gehört root
    if [ -d "$src/.git" ]; then gn_git_update "$src" || rc=$?; [ "$rc" = 0 ] || warn "vrc_nexus nicht aktualisiert: $GN_GIT_INFO – alte Version bleibt."
    else
        rm -rf "$src"
        git clone -q --depth 1 --filter=blob:none --sparse "$REPO_NEXUS" "$src" || die "HypeRate-Weiterleitung konnte nicht geholt werden ($REPO_NEXUS)."
        git_v "$src" sparse-checkout set apps/hyperate-relay
    fi
    code_perms "$src"
    install -o root -g root -m 0644 "$src/apps/hyperate-relay/app.js" "$src/apps/hyperate-relay/package.json" "$dir/"
    code_perms "$dir"
    save_kv "$CONF_DIR/hr.env" HYPERATE_API_KEY; printf 'PORT=%s\nHOST=127.0.0.1\n' "$HR_PORT" >> "$CONF_DIR/hr.env"; chmod 600 "$CONF_DIR/hr.env"
    need_port "$HR_PORT" node
    write_unit ghostnode-hr "GhostNode HypeRate-Weiterleitung" "$dir" app.js "$CONF_DIR/hr.env" gn-hr
    proxy_vhost ghostnode-hr "$HR_HOST" "$HR_PORT" sse
    [ -n "${HYPERATE_API_KEY:-}" ] || warn "Kein HypeRate-Key – die Weiterleitung läuft, verbindet sich aber nicht (später: $0 secrets)."
    svc enable ghostnode-hr; svc restart ghostnode-hr
    ok "läuft auf 127.0.0.1:$HR_PORT → https://$HR_HOST"
}

setup_bot() {
    step "Discord-Bot ($BOT_HOST)"
    if [ "$RUN_MODE" = egg ]; then
        nginx_site ghostnode-bot "$BOT_HOST" "$BOT_UPSTREAM" plain
        ok "läuft in Pterodactyl (Egg „GhostNode Discord-Bot“, Zuweisung $BOT_UPSTREAM) → https://$BOT_HOST"
        want web && ok "Im Panel als Variable „Schlüssel GhostNode-Anmeldung“ (BOT_SSO_SECRET) eintragen – steht in $CRED"
        ok "Im Panel als Variable „Dashboard-Adresse“: https://$BOT_HOST – im Discord-Portal Redirect https://$BOT_HOST/callback"
        return 0
    fi
    local dir=/opt/ghostnode/discord-bot rc=0
    install -d -m 0755 /opt/ghostnode
    svc_user gn-bot   # 9.4: eigener Benutzer; Code gehört root, nur data/ gehört dem Bot
    local before=""; [ -f "$dir/package.json" ] && before=$(grep -o '"version": *"[^"]*"' "$dir/package.json" | cut -d'"' -f4)
    if [ -d "$dir/.git" ]; then
        # Fast-Forward (signiert, wenn eingerichtet) + reset: klappt auch, wenn am Server etwas an den Programmdateien geändert wurde (data/ und .env sind nicht im Git)
        gn_git_update "$dir" --hard || rc=$?
        case $rc in 0) ok "Code: $GN_GIT_INFO" ;; 2) warn "Bot bleibt: $GN_GIT_INFO" ;;
            *) if signing_configured; then warn "Git-Update (Bot) fehlgeschlagen ($GN_GIT_INFO) – Release-ZIP ist ohne Signatur, wird nicht genutzt."
               else warn "Git-Update (Bot) fehlgeschlagen – versuche die Release-ZIP."; bot_zip_update "$dir" || warn "Bot nicht aktualisiert – alte Version bleibt."; fi ;; esac
    elif [ -d "$dir" ] && [ -n "$(ls -A "$dir" 2>/dev/null)" ]; then
        if signing_configured; then warn "Bot ist kein Git-Checkout – ohne Signatur kein Update (einmal neu holen: Ordner sichern, data/ behalten, git clone $REPO_BOT)."
        else bot_zip_update "$dir" || warn "Bot nicht aktualisiert (kein Git-Checkout, ZIP nicht ladbar) – alte Version bleibt."; fi
    else install -d -m 0755 "$dir"; git clone -q "$REPO_BOT" "$dir" || die "Bot konnte nicht geholt werden ($REPO_BOT)."; fi
    local after; after=$(grep -o '"version": *"[^"]*"' "$dir/package.json" 2>/dev/null | cut -d'"' -f4)
    [ -n "$before" ] && [ "$before" != "$after" ] && ok "Version $before → $after" || ok "Version ${after:-?}"
    install -d -m 0750 "$dir/data"
    # 9.4: Status-Datei aus dem Code-Ordner in data/ (der Bot darf nur dort schreiben)
    [ -f "$dir/bot-state.json" ] && [ ! -f "$dir/data/bot-state.json" ] && mv -f "$dir/bot-state.json" "$dir/data/bot-state.json"
    code_perms "$dir" "data:gn-bot"
    local DASHBOARD_URL="https://$BOT_HOST" NEXUS_BASE="https://$DOMAIN" HYPERATE_RELAY="https://$HR_HOST" BOT_DATA="$dir/data" PORT=$BOT_PORT HOST=127.0.0.1 BOT_STATE="$dir/data/bot-state.json" XDG_CACHE_HOME="$dir/data/.cache"
    local LAVALINK_URL="" YTDLP="" YTDLP_COOKIES=""
    [ -n "${LAVALINK_PASSWORD:-}" ] || { LAVALINK_PASSWORD=$(rand 40); save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"; }
    if [[ ",$SKIP," != *",music,"* ]] && setup_lavalink; then
        LAVALINK_URL="http://127.0.0.1:$LAVALINK_PORT"
        if setup_ytdlp; then
            YTDLP=/usr/local/bin/yt-dlp
            if [ -f "$CONF_DIR/yt-cookies.txt" ]; then   # Kopie im Datenordner des Bots (dort darf der Dienst lesen/schreiben; /etc/ghostnode nicht)
                install -o gn-bot -g gn-bot -m 600 "$CONF_DIR/yt-cookies.txt" "$dir/data/yt-cookies.txt"; YTDLP_COOKIES="$dir/data/yt-cookies.txt"
            else rm -f "$dir/data/yt-cookies.txt"; fi
        fi
    fi
    save_kv "$CONF_DIR/bot.env" DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET DASHBOARD_URL NEXUS_BASE HYPERATE_RELAY BOT_DATA BOT_STATE XDG_CACHE_HOME PORT HOST BOT_SSO_SECRET LAVALINK_URL LAVALINK_PASSWORD YTDLP YTDLP_COOKIES
    chmod 600 "$CONF_DIR/bot.env"
    need_port "$BOT_PORT" node
    write_unit ghostnode-bot "GhostNode Discord-Bot (VRC Nexus)" "$dir" bot.js "$CONF_DIR/bot.env" gn-bot "$dir/data" "$CONF_DIR/socialapi-bot.env"
    proxy_vhost ghostnode-bot "$BOT_HOST" "$BOT_PORT"
    [ -n "${DISCORD_TOKEN:-}" ] || warn "Kein Bot-Token – der Bot zeigt nur eine Hinweisseite (später: $0 secrets)."
    [ -n "${DISCORD_CLIENT_SECRET:-}" ] || warn "Kein OAuth2-Secret – Dashboard-Anmeldung aus. Im Discord-Portal Redirect https://$BOT_HOST/callback eintragen."
    svc enable ghostnode-bot; svc restart ghostnode-bot
    ok "läuft auf 127.0.0.1:$BOT_PORT → https://$BOT_HOST"
    bot_check
}

self_update() {   # Auto-Updater: zuerst dieses Script selbst von GitHub holen, dann mit der neuen Fassung weitermachen
    local self_repo; self_repo=$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)
    if [ -z "${GN_SELF_UPDATED:-}" ] && [ -d "$self_repo/.git" ]; then
        step "Installer-Script aktualisieren"
        # 9.4: nur Fast-Forward auf eine gültig signierte Version (Schlüssel in $UPDATE_SIGNERS / $UPDATE_GPG_KEYS); ohne Schlüssel nur von Hand
        gpg_keys_import
        local rc=0; gn_git_update "$self_repo" --hard || rc=$?
        case $rc in 0) ok "$GN_GIT_INFO" ;; 2) warn "Installer: $GN_GIT_INFO – weiter mit der vorhandenen Fassung." ;; *) warn "Script-Update fehlgeschlagen ($GN_GIT_INFO) – weiter mit der vorhandenen Fassung." ;; esac
        GN_SELF_UPDATED=1 GN_ALLOW_UNSIGNED=$GN_ALLOW_UNSIGNED exec bash "$(readlink -f "$0")" "$1" "${ARGS[@]}"
    fi
}

LAVALINK_PORT=${LAVALINK_PORT:-2333}
gh_latest() {   # gh_latest OWNER/REPO → Tag der neuesten Veröffentlichung
    curl -fsSL -m 20 -H 'Accept: application/vnd.github+json' "https://api.github.com/repos/$1/releases/latest" 2>/dev/null | python3 -c 'import sys,json
try: print(json.load(sys.stdin).get("tag_name",""))
except Exception: print("")' || true
}
gh_asset_sha256() {   # gh_asset_sha256 OWNER/REPO TAG DATEI → SHA-256 laut GitHub (Feld „digest“ der Veröffentlichung), leer wenn unbekannt
    curl -fsSL -m 20 -H 'Accept: application/vnd.github+json' "https://api.github.com/repos/$1/releases/tags/$2" 2>/dev/null | python3 -c 'import sys,json
try:
    for a in json.load(sys.stdin).get("assets",[]):
        if a.get("name")==sys.argv[1] and str(a.get("digest","")).startswith("sha256:"): print(a["digest"][7:].lower()); break
except Exception: pass' "$3" || true
}
sha256_ok() {   # sha256_ok DATEI ERWARTET → 0 wenn gleich (ERWARTET leer → 1)
    [ -n "$2" ] && [ "$(sha256sum "$1" | cut -d' ' -f1)" = "$(printf '%s' "$2" | tr 'A-F' 'a-f')" ]
}
lavalink_yml() {   # lavalink_yml YOUTUBE-VERSION → application.yml (nur 127.0.0.1)
    echo "# erzeugt von ghostnode-root.sh – nur auf 127.0.0.1; Passwort steht nur hier und in $CONF_DIR/bot.env"
    echo "server:"
    echo "  port: $LAVALINK_PORT"
    echo "  address: 127.0.0.1"
    echo "lavalink:"
    if [ -n "$1" ]; then
        echo "  plugins:"
        echo "    - dependency: \"dev.lavalink.youtube:youtube-plugin:$1\""
        echo "      snapshot: false"
    fi
    echo "  server:"
    echo "    password: \"$LAVALINK_PASSWORD\""
    echo "    sources:"
    echo "      youtube: false"
    echo "      bandcamp: true"
    echo "      soundcloud: true"
    echo "      twitch: true"
    echo "      vimeo: true"
    echo "      http: true"
    echo "      local: false"
    echo "    bufferDurationMs: 400"
    echo "    frameBufferDurationMs: 5000"
    echo "    playerUpdateInterval: 5"
    echo "    soundcloudSearchEnabled: true"
    echo "plugins:"
    echo "  youtube:"
    echo "    enabled: true"
    echo "    allowSearch: true"
    echo "    allowDirectVideoIds: true"
    echo "    allowDirectPlaylistIds: true"
    # YouTube verlangt von Rechenzentrums-IPs oft eine Anmeldung („This video requires login“) → mehrere Clients, mit Anmeldung zuerst TV
    if [ "${YT_OAUTH:-0}" = 1 ]; then
        echo "    clients: [\"MUSIC\", \"TV\", \"ANDROID_VR\", \"WEB\", \"WEBEMBEDDED\", \"TVHTML5_SIMPLY\"]"
        echo "    oauth:"
        echo "      enabled: true"
        [ -n "${YT_REFRESH_TOKEN:-}" ] && echo "      refreshToken: \"$YT_REFRESH_TOKEN\""
    else
        echo "    clients: [\"MUSIC\", \"ANDROID_VR\", \"WEB\", \"WEBEMBEDDED\", \"TVHTML5_SIMPLY\"]"
    fi
    echo "logging:"
    echo "  file:"
    echo "    path: ./logs/"
    echo "  level:"
    echo "    root: WARN"
    echo "    lavalink: INFO"
    echo "    dev.lavalink.youtube.http.YoutubeOauth2Handler: INFO"
}
# ---------------------------------------------------------------- SSH-Schlüssel (Anmeldung ohne Passwort)
# ghostnode sshkey [status|add|list|remove N|lock|unlock] – Schlüssel für root verwalten, Passwort-Anmeldung sicher abschalten.
# „lock“ schreibt /etc/ssh/sshd_config.d/00-ghostnode.conf (gewinnt vor 50-cloud-init.conf), prüft mit sshd -t und
# stellt nach 120 s automatisch wieder auf Passwort zurück, wenn die Schlüssel-Anmeldung nicht bestätigt wird.
SSH_DROPIN=/etc/ssh/sshd_config.d/00-ghostnode.conf
SSH_AK=/root/.ssh/authorized_keys
ssh_valid_key() { [[ "$1" =~ ^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com)\ [A-Za-z0-9+/=]{40,}(\ .{0,200})?$ ]]; }
ssh_keys() { [ -f "$SSH_AK" ] && grep -E '^(ssh-|ecdsa-|sk-)' "$SSH_AK" || true; }
ssh_reload() {   # 1 = Konfiguration ungültig, 2 = Dienst ließ sich nicht neu laden
    mkdir -p /run/sshd
    sshd -t 2>/tmp/gn-sshd.err || { cat /tmp/gn-sshd.err >&2; return 1; }
    systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || service ssh reload >/dev/null 2>&1 || service sshd reload >/dev/null 2>&1 \
        || { local p; p=$(pgrep -o -x sshd || true); [ -n "$p" ] && kill -HUP "$p"; } || return 2
}
ssh_opt() { { sshd -T 2>/dev/null || true; } | awk -v k="$1" '$1==k{print $2}' || true; }
ssh_pw_state() { local v; v=$(ssh_opt passwordauthentication); echo "${v:-unbekannt}"; }
cmd_sshkey() {
    command -v sshd >/dev/null || die "OpenSSH-Server (sshd) nicht gefunden."
    local sub=${ARGS[0]:-status} n k line
    case "$sub" in
        status|"")
            step "SSH-Anmeldung"
            n=$(ssh_keys | wc -l)
            echo "  Schlüssel für root:        $n  (ghostnode sshkey list)"
            echo "  Passwort-Anmeldung:        $(ssh_pw_state)"
            echo "  Root-Anmeldung:            $(ssh_opt permitrootlogin)"
            if [ -f "$SSH_DROPIN" ]; then echo "  Einstellung von ghostnode: $SSH_DROPIN"; fi
            if [ "$n" -eq 0 ]; then echo "  → zuerst einen Schlüssel hinzufügen: ghostnode sshkey add"
            elif [ "$(ssh_pw_state)" != no ]; then echo "  → Passwort abschalten: ghostnode sshkey lock"; fi
            ;;
        add)
            mkdir -p /root/.ssh && chmod 700 /root/.ssh; touch "$SSH_AK"; chmod 600 "$SSH_AK"
            k=${ARGS[1]:-}
            if [ -z "$k" ]; then
                [ -t 0 ] || die "Aufruf: ghostnode sshkey add 'ssh-ed25519 AAAA… name'"
                echo "  Öffentlichen Schlüssel einfügen (PuTTYgen: Feld „Public key for pasting into OpenSSH authorized_keys file“, beginnt mit ssh-ed25519 …)."
                echo "  ${c_warn:-}Niemals den privaten Schlüssel (.ppk) einfügen!${c_0:-}"
                read -r -p "  Schlüssel: " k
            else k="${ARGS[*]:1}"; fi
            k=$(printf '%s' "$k" | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')
            case "$k" in *"PRIVATE KEY"*|PuTTY-User-Key-File*) die "Das ist ein PRIVATER Schlüssel – der bleibt auf deinem PC. Bitte den öffentlichen (ssh-ed25519 …) einfügen." ;; esac
            ssh_valid_key "$k" || die "Das sieht nicht nach einem öffentlichen SSH-Schlüssel aus (erwartet: ssh-ed25519 AAAA… [Name])."
            if grep -qF "$(printf '%s' "$k" | awk '{print $2}')" "$SSH_AK" 2>/dev/null; then ok "Schlüssel ist schon eingetragen."; return 0; fi
            printf '%s\n' "$k" >> "$SSH_AK"
            ok "Schlüssel hinzugefügt ($(printf '%s' "$k" | awk '{print $1, $3}')). Jetzt in PuTTY: Connection → SSH → Auth → Credentials → .ppk wählen, Sitzung speichern, in einem NEUEN Fenster testen."
            echo "  Klappt es: ghostnode sshkey lock"
            ;;
        list)
            n=0
            while IFS= read -r line; do n=$((n+1)); echo "  $n) $(printf '%s' "$line" | awk '{print $1}') …$(printf '%s' "$line" | awk '{print substr($2, length($2)-11)}')  $(printf '%s' "$line" | cut -d' ' -f3-)"; done < <(ssh_keys)
            if [ "$n" -eq 0 ]; then echo "  (keine Schlüssel – ghostnode sshkey add)"; fi
            ;;
        remove|rm)
            n=${ARGS[1]:-}; [[ "$n" =~ ^[0-9]+$ ]] || die "Aufruf: ghostnode sshkey remove NUMMER (siehe ghostnode sshkey list)"
            line=$(ssh_keys | sed -n "${n}p"); [ -n "$line" ] || die "Kein Schlüssel Nr. $n."
            if [ "$(ssh_keys | wc -l)" -le 1 ] && [ "$(ssh_pw_state)" = no ]; then die "Das ist der letzte Schlüssel und die Passwort-Anmeldung ist aus – du würdest dich aussperren. Erst: ghostnode sshkey unlock"; fi
            cp -a "$SSH_AK" "$SSH_AK.bak-$(date +%Y%m%d-%H%M%S)"
            grep -vxF "$line" "$SSH_AK" > "$SSH_AK.tmp" || true; mv "$SSH_AK.tmp" "$SSH_AK"; chmod 600 "$SSH_AK"
            ok "Schlüssel Nr. $n entfernt (Sicherung: $SSH_AK.bak-…)."
            ;;
        lock)
            [ "$(ssh_keys | wc -l)" -gt 0 ] || die "Noch kein Schlüssel eingetragen – erst: ghostnode sshkey add"
            step "Passwort-Anmeldung abschalten"
            echo "  ${c_warn:-}Lass DIESES Fenster offen!${c_0:-} Teste gleich in einem NEUEN PuTTY-Fenster die Anmeldung mit Schlüssel."
            mkdir -p /etc/ssh/sshd_config.d
            grep -qE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config.d/' /etc/ssh/sshd_config || sed -i '1i Include /etc/ssh/sshd_config.d/*.conf' /etc/ssh/sshd_config
            local had=0; [ -f "$SSH_DROPIN" ] && { cp -a "$SSH_DROPIN" "$SSH_DROPIN.prev"; had=1; }
            cat > "$SSH_DROPIN" <<'CONF'
# von „ghostnode sshkey lock“ – Anmeldung nur mit Schlüssel (rückgängig: ghostnode sshkey unlock)
PubkeyAuthentication yes
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
CONF
            chmod 644 "$SSH_DROPIN"
            local rc=0; ssh_reload || rc=$?
            if [ "$rc" != 0 ]; then rm -f "$SSH_DROPIN"; if [ "$had" = 1 ]; then mv "$SSH_DROPIN.prev" "$SSH_DROPIN"; fi; ssh_reload || true
                if [ "$rc" = 1 ]; then die "sshd-Konfiguration ungültig – nichts geändert."; else die "Der SSH-Dienst ließ sich nicht neu laden – nichts geändert."; fi; fi
            if [ "$(ssh_pw_state)" != no ]; then warn "sshd meldet weiterhin Passwort-Anmeldung = $(ssh_pw_state) – eine andere Datei überschreibt die Einstellung (grep -ri PasswordAuthentication /etc/ssh)."; fi
            ok "Passwort-Anmeldung ist aus."
            if [ "$YES" != 1 ] && [ -t 0 ]; then
                local a=''
                echo "  Jetzt in einem NEUEN Fenster mit Schlüssel anmelden. Klappt es, hier „ok“ eintippen (120 s Zeit, sonst wird zurückgestellt)."
                read -r -t 120 -p "  Anmeldung mit Schlüssel klappt? " a || true
                if [ "$a" != ok ]; then
                    rm -f "$SSH_DROPIN"; [ "$had" = 1 ] && mv "$SSH_DROPIN.prev" "$SSH_DROPIN"; ssh_reload || true
                    warn "Nicht bestätigt – Passwort-Anmeldung ist WIEDER AN. Schlüssel in PuTTY prüfen und erneut: ghostnode sshkey lock"; return 1
                fi
            fi
            rm -f "$SSH_DROPIN.prev"
            ok "Fertig: Anmeldung nur noch mit Schlüssel. Sicherheitskopie der .ppk aufheben! Notfall: Konsole beim Hoster → ghostnode sshkey unlock"
            ;;
        unlock)
            rm -f "$SSH_DROPIN" "$SSH_DROPIN.prev"; ssh_reload || die "SSH-Dienst ließ sich nicht neu laden (systemctl reload ssh)."
            ok "Passwort-Anmeldung ist wieder erlaubt (sofern keine andere Datei sie verbietet): $(ssh_pw_state)"
            ;;
        *) die "Aufruf: ghostnode sshkey [status|add|list|remove N|lock|unlock]" ;;
    esac
}
cmd_agent_2fa() {   # ghostnode agent-2fa [status|neu|reset] – 9.4: Server-Code (TOTP) für Server-Aufträge aus dem Admin-Bereich
    local key=$CONF_DIR/agent-otp.key sub=${ARGS[0]:-} secret uri code
    [ -n "$sub" ] || { [ -f "$key" ] && sub=status || sub=neu; }
    case "$sub" in
        status)
            if [ -f "$key" ]; then ok "Server-Code ist eingerichtet ($key, nur root). Neu: ghostnode agent-2fa reset"
            else ok "Server-Code ist aus (optional) – einschalten: ghostnode agent-2fa neu"; fi ;;
        neu|new|einrichten|reset)
            [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
            [ -f "$key" ] && [ "$sub" != reset ] && die "Schon eingerichtet – einen neuen Schlüssel gibt es mit: ghostnode agent-2fa reset"
            secret=$(python3 -c 'import base64,os; print(base64.b32encode(os.urandom(20)).decode().rstrip("="))')
            uri="otpauth://totp/GhostNode%20Server:$(hostname -s 2>/dev/null || echo server)?secret=$secret&issuer=GhostNode%20Server&digits=6&period=30"
            echo "In der Authenticator-App einen NEUEN Eintrag „GhostNode Server“ anlegen (nicht derselbe wie für die Webseite):"
            if command -v qrencode >/dev/null 2>&1; then qrencode -t ANSIUTF8 "$uri"; else echo "  Schlüssel (von Hand eintippen): $secret"; echo "  (QR-Code: apt-get install qrencode, dann erneut)"; fi
            read -r -p "  6-stelligen Code aus der App zur Probe: " code
            if ! python3 - "$secret" "$code" <<'PY'
import base64, hmac, hashlib, struct, sys, time
s = base64.b32decode(sys.argv[1] + '=' * (-len(sys.argv[1]) % 8)); c = sys.argv[2].strip(); now = int(time.time()) // 30
def t(step):
    h = hmac.new(s, struct.pack('>Q', step), hashlib.sha1).digest(); o = h[19] & 15
    return '%06d' % ((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000)
sys.exit(0 if any(hmac.compare_digest(t(now + d), c) for d in (-1, 0, 1)) else 1)
PY
            then die "Code stimmt nicht – nichts gespeichert. Uhrzeit von Handy und Server prüfen und erneut versuchen."; fi
            ( umask 077; printf '%s\n' "$secret" > "$key.tmp" ); chown root:root "$key.tmp"; chmod 600 "$key.tmp"; mv -f "$key.tmp" "$key"
            rm -f "$CONF_DIR/.agent-otp-last"
            ok "Server-Code eingerichtet. Im Admin-Bereich → 🖥 Server je Auftrag den Code aus „GhostNode Server“ eingeben." ;;
        aus|off|entfernen)
            rm -f "$key" "$CONF_DIR/.agent-otp-last"
            ok "Server-Code ausgeschaltet – Server-Aufträge aus dem Admin-Bereich brauchen nur noch den Admin-Login (Recht system.manage)." ;;
        *) die "Aufruf: ghostnode agent-2fa [status|neu|reset|aus]" ;;
    esac
}
cmd_superuser() {   # ghostnode superuser [name|-d name|list] – 9.5.3: wer Server-Aufträge aus dem Admin-Bereich geben darf
    local f=$CONF_DIR/superusers sub=${ARGS[0]:-list} name=${ARGS[1]:-}
    sub=${sub#@}; name=${name#@}   # auch als „@name“ (wie auf der Webseite)
    touch "$f"; chown root:root "$f"; chmod 644 "$f"
    case "$sub" in
        list|-l|liste)
            if grep -qv '^\s*\(#\|$\)' "$f" 2>/dev/null; then ok "Superuser (dürfen Server-Aufträge geben):"; grep -v '^\s*\(#\|$\)' "$f" | sed 's/^/    /'
            else ok "Keine Superuser eingetragen – alle Admins mit dem Recht system.manage dürfen Server-Aufträge geben. Eintragen: ghostnode superuser <Benutzername>"; fi ;;
        -d|--del|entfernen|weg)
            [ -n "$name" ] || die "Aufruf: ghostnode superuser -d <Benutzername>"
            grep -vix -- "$name" "$f" > "$f.tmp" || true; mv -f "$f.tmp" "$f"; chmod 644 "$f"
            ok "„$name“ ist kein Superuser mehr."
            ARGS=(admin-sync); sso_cmd || true ;;   # Admin in Panel/Mastodon wieder entziehen (nur, was der Abgleich vergeben hat)
        *)
            name=$sub
            [[ $name =~ ^[A-Za-z0-9_.@\ -]{2,60}$ ]] || die "Ungültiger Benutzername: $name"
            grep -qix -- "$name" "$f" || printf '%s\n' "$name" >> "$f"
            ok "„$name“ ist jetzt Superuser – nur noch eingetragene Superuser dürfen Server-Aufträge geben (Liste: ghostnode superuser list)."
            ARGS=(admin-sync); sso_cmd || true ;;   # Admin in Panel/Mastodon (sobald das Konto einmal über GhostNode angemeldet war)
    esac
}
# >>> gn-admindev
# GhostNode Admin-App (Handy + Uhr): „ghostnode admin-geraet neu|liste|sperren“ – nur root (wie „ghostnode sshkey“), die Webseite muss
# dafür nicht offen sein. Den Einmal-Code legt die Webseite an (tools/admin-devices.php als Benutzer der Webseite; 10 Minuten, einmal
# verwendbar); hier nur Ausgabe: Code + QR-Code im Terminal (qrencode, falls installiert). Die App erzeugt ihren Schlüssel selbst
# (Android Keystore) – hier entstehen keine privaten Schlüssel, und die Webseite speichert nur den öffentlichen Teil.
admdev_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/admin-devices.php" "$@"); }
admdev_get() {   # admdev_get FELD < JSON → Wert (Listen mit Komma)
    python3 -I -c 'import sys, json
try: d = json.loads(sys.stdin.read() or "{}")
except Exception: d = {}
v = d.get(sys.argv[1], "") if isinstance(d, dict) else ""
print(",".join(map(str, v)) if isinstance(v, list) else v)' "$1"
}
cmd_admin_geraet() {   # ghostnode admin-geraet neu [@konto] [handy|uhr] [--name=…] [--tage=N] [--rechte=a,b] [--uhr-gefaehrlich] | liste [@konto] | sperren gnd_…
    local sub=${ARGS[0]:-liste} name="" kind=handy out err code uri a
    local -a pass=()
    want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
    [ -f "${WEB_DIR:-/nonexistent}/tools/admin-devices.php" ] || die "tools/admin-devices.php fehlt – zuerst: ghostnode update"
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            handy|phone) kind=handy ;;
            uhr|watch) kind=uhr ;;
            --name=*|--tage=*|--rechte=*|--uhr-gefaehrlich) pass+=("$a") ;;
            -*) die "Unbekannte Option: $a (ghostnode admin-geraet neu [@konto] [handy|uhr] [--name=…] [--tage=N] [--rechte=read,panic,…] [--uhr-gefaehrlich])" ;;
            *) [ -z "$name" ] && name=$a ;;
        esac
    done
    name=${name#@}
    case "$sub" in
        neu|new)
            if [ -z "$name" ]; then
                [ -t 0 ] || die "Aufruf: ghostnode admin-geraet neu @konto [handy|uhr]"
                read -r -p "Webseiten-Konto (Admin), für das das Gerät gilt: " name; name=${name#@}
            fi
            [[ $name =~ ^[A-Za-z0-9_.\ -]{2,60}$ || $name =~ ^#?[0-9]{1,12}$ ]] || die "Ungültiger Kontoname: $name"
            out=$(admdev_web_tool neu "$name" "--art=$kind" "${pass[@]}" 2>/dev/null) || true
            err=$(admdev_get error <<<"$out"); code=$(admdev_get code <<<"$out"); uri=$(admdev_get uri <<<"$out")
            [ -n "$err" ] && die "Admin-Gerät: $err"
            [[ $code =~ ^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$ ]] || die "Admin-Gerät: Webseite nicht erreichbar oder unerwartete Antwort."
            ok "Admin-Gerät ($kind) für @$(admdev_get account <<<"$out") vorbereitet – Freigaben: $(admdev_get scopes <<<"$out")"
            echo "  Einmal-Code: $code   (10 Minuten gültig, nur einmal verwendbar)"
            if command -v qrencode >/dev/null 2>&1; then qrencode -t ANSIUTF8 "$uri"; else echo "  (QR-Code im Terminal: apt-get install qrencode – sonst den Code in der App eintippen)"; fi
            echo "  In der Admin-App: „Gerät anmelden“ → QR-Code scannen oder Code eintippen. Gerät: $(admdev_get device <<<"$out")" ;;
        liste|list|-l)
            if [ -n "$name" ]; then out=$(admdev_web_tool liste "$name" 2>/dev/null) || true; else out=$(admdev_web_tool liste 2>/dev/null) || true; fi
            err=$(admdev_get error <<<"$out"); [ -n "$err" ] && die "Admin-Gerät: $err"
            python3 -I -c 'import sys, json, time
try: d = json.loads(sys.stdin.read() or "{}").get("devices", [])
except Exception: print("  Webseite nicht erreichbar."); sys.exit(1)
if not d: print("  (keine Admin-Geräte – neu: ghostnode admin-geraet neu @konto)")
for x in d:
    t = lambda v: time.strftime("%d.%m.%Y", time.localtime(v)) if v else "–"
    print("  %-28s %-6s @%-16s %-10s zuletzt %-10s bis %-10s %s" % (x["id"], "Uhr" if x["kind"] == "watch" else "Handy", x["owner"][:16], x["state"], t(x["last_used"]), t(x["expires"]), ",".join(x["scopes"])))' <<<"$out" ;;
        sperren|revoke|widerrufen)
            [[ $name =~ ^gnd_[0-9a-f]{24}$ ]] || die "Aufruf: ghostnode admin-geraet sperren gnd_… (Kennung aus: ghostnode admin-geraet liste)"
            out=$(admdev_web_tool sperren "$name" 2>/dev/null) || true
            err=$(admdev_get error <<<"$out"); [ -n "$err" ] && die "Admin-Gerät: $err"
            [ "$(admdev_get ok <<<"$out")" = True ] || die "Admin-Gerät: Webseite nicht erreichbar."
            ok "Gerät $name gesperrt – es kann sich nicht mehr anmelden." ;;
        *) die "Aufruf: ghostnode admin-geraet neu|liste|sperren" ;;
    esac
}
# <<< gn-admindev
cmd_musik_login() {   # YouTube-Anmeldung für den Musik-Dienst (Google-Gerätecode; Zweitkonto empfohlen)
    local dir=/opt/ghostnode/lavalink yt
    [ -s "$dir/Lavalink.jar" ] || die "Musik-Dienst ist nicht eingerichtet (ghostnode bot)."
    yt=$(sed -n 's/.*youtube-plugin:\([^"]*\)".*/\1/p' "$dir/application.yml" 2>/dev/null | head -1)
    if [ "${ARGS[0]:-}" = aus ]; then
        YT_OAUTH=0; YT_REFRESH_TOKEN=""; save_kv "$CONF" "${CONF_VARS[@]}"; save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
        ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" ); chown "$APP_USER:$APP_USER" "$dir/application.yml"; chmod 600 "$dir/application.yml"
        svc restart ghostnode-lavalink; ok "YouTube-Anmeldung entfernt (Token gelöscht)."; return 0
    fi
    echo "  ${c_warn}Bitte ein ZWEIT-Google-Konto nehmen, nicht dein Hauptkonto – YouTube kann Konten sperren, die Bots nutzen.${c_0}"
    YT_OAUTH=1; [ "${ARGS[0]:-}" = neu ] && YT_REFRESH_TOKEN=""
    save_kv "$CONF" "${CONF_VARS[@]}"
    ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" ); chown "$APP_USER:$APP_USER" "$dir/application.yml"; chmod 600 "$dir/application.yml"
    if [ -n "${YT_REFRESH_TOKEN:-}" ]; then svc restart ghostnode-lavalink; ok "Anmeldung ist schon gespeichert – Musik-Dienst neu gestartet (neu anmelden: ghostnode musik-login neu)."; return 0; fi
    local since; since=$(date '+%Y-%m-%d %H:%M:%S')
    svc restart ghostnode-lavalink
    step "Warte auf den Anmelde-Code (bis zu 10 Minuten) …"
    local tok="" line shown=0 end=$((SECONDS + 600))
    while [ $SECONDS -lt $end ]; do
        while IFS= read -r line; do
            if [ $shown = 0 ] && echo "$line" | grep -qiE 'google\.com/device|enter (the )?code|code:'; then
                local code; code=$(echo "$line" | grep -oiE 'code[: ]+[A-Z0-9]{3,}(-[A-Z0-9]{2,})+' | grep -oE '[A-Z0-9]{3,}(-[A-Z0-9]{2,})+' | head -1 || true)
                echo; echo "  ${c_ok}➜ Im Browser öffnen: https://www.google.com/device${c_0}"
                if [ -n "$code" ]; then echo; echo "     Code:  ${c_ok}$code${c_0}"; echo
                else echo "$line" | sed 's/^.*OAUTH INTEGRATION: *//; s/^.*\]: //' | fold -s -w 100 | sed 's/^/  /'; fi
                echo "  Dort mit dem Zweitkonto anmelden und den Code eingeben. Ich warte …"; shown=1
            fi
            t=$(echo "$line" | grep -oE '1//[A-Za-z0-9_-]{20,}' | head -1 || true); [ -n "$t" ] && tok=$t
        done < <(journalctl -u ghostnode-lavalink --since "$since" --no-pager -o cat 2>/dev/null)
        [ -n "$tok" ] && break
        sleep 5
    done
    if [ -z "$tok" ]; then
        [ $shown = 1 ] || warn "Kein Code im Protokoll gefunden. Ansehen: journalctl -u ghostnode-lavalink -n 80"
        warn "Kein Token erhalten – nochmal: ghostnode musik-login"; return 1
    fi
    YT_REFRESH_TOKEN=$tok; save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" ); chown "$APP_USER:$APP_USER" "$dir/application.yml"; chmod 600 "$dir/application.yml"
    svc restart ghostnode-lavalink
    ok "YouTube-Anmeldung gespeichert (nur in $SECRETS und application.yml, beide nur für root/Dienst lesbar). Musik-Dienst neu gestartet."
}
setup_ytdlp() {   # yt-dlp + ffmpeg: Ausweichweg des Bots, wenn YouTube einen Titel über Lavalink verweigert (nur Streamen, nichts wird gespeichert)
    step "YouTube-Ausweichweg (yt-dlp + ffmpeg)"
    command -v ffmpeg >/dev/null 2>&1 || install_quiet ffmpeg || warn "ffmpeg ließ sich nicht installieren – yt-dlp läuft trotzdem (ohne Umwandlung)."
    command -v python3 >/dev/null 2>&1 || install_quiet python3 || { warn "python3 fehlt – yt-dlp übersprungen."; return 1; }
    local b=/usr/local/bin/yt-dlp
    if [ -x "$b" ]; then
        "$b" -U >/dev/null 2>&1 || true   # offizielles Selbst-Update (GitHub-Release von yt-dlp)
    else
        curl -fsSL -m 120 -o "$b.new" https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp && chmod 755 "$b.new" && mv -f "$b.new" "$b" || { rm -f "$b.new"; warn "yt-dlp nicht ladbar (GitHub nicht erreichbar?) – übersprungen."; return 1; }
    fi
    local v; v=$("$b" --version 2>/dev/null || true)
    [ -n "$v" ] || { warn "yt-dlp startet nicht (python3 ≥ 3.9 nötig)."; return 1; }
    # Optional: Cookies eines Zweit-Kontos (Netscape-Format) – nur auf dem Server, nie in Git
    if [ -f "$CONF_DIR/yt-cookies.txt" ]; then chmod 600 "$CONF_DIR/yt-cookies.txt"; ok "yt-dlp nutzt die Cookies aus $CONF_DIR/yt-cookies.txt"; fi
    ok "yt-dlp $v$(command -v ffmpeg >/dev/null 2>&1 && echo " · ffmpeg $(ffmpeg -version 2>/dev/null | head -1 | awk '{print $3}')")"
    return 0
}
setup_lavalink() {   # Musik-Dienst für den Bot (Lavalink ≥ 4.2 mit DAVE – Discord verlangt Ende-zu-Ende-Verschlüsselung in Sprachkanälen)
    step "Musik-Dienst (Lavalink)"
    if [ "$RUN_MODE" != systemd ] || [ "$HAS_SYSTEMD" != 1 ]; then warn "Musik braucht systemd (Lavalink als eigener Dienst) – übersprungen."; return 1; fi
    local glibc; glibc=$(ldd --version 2>/dev/null | head -1 | grep -oE '[0-9]+\.[0-9]+$' || echo 0.0)
    if ! python3 -c "import sys; a,b=map(int,'$glibc'.split('.')); sys.exit(0 if (a,b)>=(2,35) else 1)" 2>/dev/null; then
        warn "glibc $glibc < 2.35 – die Discord-Verschlüsselung (DAVE) braucht Ubuntu 22.04 / Debian 12 oder neuer. Musik übersprungen."; return 1
    fi
    if ! command -v java >/dev/null 2>&1 || ! java -version 2>&1 | grep -qE 'version "(1[7-9]|2[0-9])'; then
        install_quiet openjdk-21-jre-headless || install_quiet openjdk-17-jre-headless || { warn "Java 17+ ließ sich nicht installieren – Musik übersprungen."; return 1; }
    fi
    local dir=/opt/ghostnode/lavalink ver yt cur
    svc_user gn-lava   # 9.4: eigener Benutzer; Lavalink.jar gehört root, schreiben nur in plugins/ und logs/
    install -d -m 0755 "$dir"; install -d -o gn-lava -g gn-lava -m 0750 "$dir/plugins" "$dir/logs"
    # 9.4: feste Version + SHA-256 möglich (LAVALINK_VERSION / LAVALINK_SHA256 in setup.conf); sonst neueste Version, geprüft gegen die
    # Prüfsumme, die GitHub für die Datei angibt – ohne passende Prüfsumme wird nichts ersetzt
    ver=${LAVALINK_VERSION:-$(gh_latest lavalink-devs/Lavalink)}; yt=$(gh_latest lavalink-devs/youtube-source)
    # Ausweichweg ohne GitHub-API (Rate-Limit): Plugin-Version aus dem Maven-Verzeichnis von Lavalink
    [ -n "$yt" ] || yt=$(curl -fsSL -m 20 https://maven.lavalink.dev/releases/dev/lavalink/youtube/youtube-plugin/maven-metadata.xml 2>/dev/null | sed -n 's:.*<release>\(.*\)</release>.*:\1:p' | head -1)
    cur=$(cat "$dir/VERSION" 2>/dev/null || true)
    [ -n "$ver" ] || { [ -s "$dir/Lavalink.jar" ] || warn "Lavalink-Version nicht ermittelbar (GitHub nicht erreichbar) – ohne geprüfte Datei kein Download."; }
    if [ -n "$ver" ] && { [ "$ver" != "$cur" ] || [ ! -s "$dir/Lavalink.jar" ]; }; then
        local want_sum=${LAVALINK_SHA256:-}; [ -n "$want_sum" ] && [ -n "${LAVALINK_VERSION:-}" ] || want_sum=$(gh_asset_sha256 lavalink-devs/Lavalink "$ver" Lavalink.jar)
        if [ -z "$want_sum" ]; then warn "Lavalink $ver: keine Prüfsumme verfügbar – nicht geladen (fest eintragen: LAVALINK_VERSION + LAVALINK_SHA256 in $CONF)."
        elif curl -fsSL -m 300 -o "$dir/Lavalink.jar.new" "https://github.com/lavalink-devs/Lavalink/releases/download/$ver/Lavalink.jar" && sha256_ok "$dir/Lavalink.jar.new" "$want_sum"; then
            mv -f "$dir/Lavalink.jar.new" "$dir/Lavalink.jar"; echo "$ver" > "$dir/VERSION"; ok "Lavalink $ver geladen (SHA-256 geprüft)"
        else rm -f "$dir/Lavalink.jar.new"; warn "Lavalink $ver nicht ladbar oder Prüfsumme falsch – vorhandene Version bleibt."; fi
    fi
    [ -s "$dir/Lavalink.jar" ] || { warn "Lavalink.jar fehlt (GitHub nicht erreichbar?) – Musik übersprungen."; return 1; }
    case "$(cat "$dir/VERSION" 2>/dev/null)" in 3.*|4.0.*|4.1.*) warn "Lavalink $(cat "$dir/VERSION") kann noch kein DAVE – Musik in Sprachkanälen geht erst ab 4.2.";; esac
    [ -n "$yt" ] || yt=$(sed -n 's/.*youtube-plugin:\([^"]*\)".*/\1/p' "$dir/application.yml" 2>/dev/null | head -1)
    [ -n "$yt" ] || warn "YouTube-Erweiterung: Version nicht ermittelbar – Suche läuft dann über SoundCloud."
    ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" )
    code_perms "$dir" "plugins:gn-lava" "logs:gn-lava"; chown root:gn-lava "$dir/application.yml"; chmod 640 "$dir/application.yml"
    {
        echo "# erzeugt von ghostnode-root.sh – Musik-Dienst für den GhostNode-Bot (nur 127.0.0.1)"
        echo "[Unit]"; echo "Description=GhostNode Musik (Lavalink)"; echo "After=network-online.target"; echo "Wants=network-online.target"; echo
        echo "[Service]"; echo "User=gn-lava"; echo "Group=gn-lava"; echo "WorkingDirectory=$dir"; echo "UMask=0077"
        echo "ExecStart=$(command -v java || echo /usr/bin/java) -Xms128m -Xmx${LAVALINK_MEM:-512m} -jar Lavalink.jar"
        echo "Restart=always"; echo "RestartSec=10"; echo "NoNewPrivileges=true"; echo "ProtectSystem=strict"; echo "ProtectHome=true"; echo "ReadWritePaths=$dir/plugins $dir/logs"; echo "ProtectProc=invisible"; echo "ProcSubset=pid"
        echo "PrivateTmp=true"; echo "PrivateDevices=true"; echo "ProtectKernelTunables=true"; echo "ProtectControlGroups=true"; echo "RestrictSUIDSGID=true"; echo "LockPersonality=true"; echo
        echo "[Install]"; echo "WantedBy=multi-user.target"
    } > /etc/systemd/system/ghostnode-lavalink.service
    systemctl daemon-reload
    need_port "$LAVALINK_PORT" java
    svc enable ghostnode-lavalink; svc restart ghostnode-lavalink
    local i c=000
    for i in $(seq 1 45); do c=$(curl --noproxy '*' -s -o /dev/null -m 3 -w '%{http_code}' -H "Authorization: $LAVALINK_PASSWORD" "http://127.0.0.1:$LAVALINK_PORT/version" 2>/dev/null || true); [ "$c" = 200 ] && break; sleep 2; done
    if [ "$c" = 200 ]; then ok "Lavalink $(cat "$dir/VERSION") läuft auf 127.0.0.1:$LAVALINK_PORT${yt:+ (YouTube-Erweiterung $yt)}"
    else warn "Lavalink antwortet noch nicht (lädt beim ersten Start Erweiterungen) – später: journalctl -u ghostnode-lavalink -n 40"; fi
    return 0
}

bot_zip_update() {   # bot_zip_update ORDNER – neueste Release-ZIP von GitHub einspielen (data/, .env und bot-state.json bleiben)
    local dir=$1 api="https://api.github.com/repos/${REPO_BOT_GH:-ghostnode-labs/node_discord}/releases/latest" url tmp
    url=$(curl -fsSL -m 20 -H 'Accept: application/vnd.github+json' "$api" 2>/dev/null | python3 -c 'import sys,json
try:
    a=[x["browser_download_url"] for x in json.load(sys.stdin).get("assets",[]) if x.get("name")=="ghostnode-discord-bot.zip"]
    print(a[0] if a else "")
except Exception: print("")') || true
    [[ "$url" == https://github.com/* ]] || { warn "Release-ZIP des Bots nicht gefunden ($api)."; return 1; }
    tmp=$(mktemp -d)
    if ! curl -fsSL -m 120 -o "$tmp/bot.zip" "$url"; then warn "Download fehlgeschlagen: $url"; rm -rf "$tmp"; return 1; fi
    install -d "$tmp/x"; mig_extract "$tmp/bot.zip" "$tmp/x"
    local src="$tmp/x"; [ -f "$src/bot.js" ] || src=$(dirname "$(find "$tmp/x" -maxdepth 2 -name bot.js | head -1)")
    if [ ! -f "$src/bot.js" ] || [ ! -f "$src/package.json" ]; then warn "ZIP enthält keinen Bot (bot.js fehlt)."; rm -rf "$tmp"; return 1; fi
    # nur Programmdateien ersetzen – Daten und Schlüssel bleiben unangetastet
    find "$src" -maxdepth 1 -type f \( -name '*.js' -o -name '*.html' -o -name '*.json' -o -name '*.md' -o -name '*.service' \) ! -name 'bot-state.json' -exec cp -f {} "$dir/" \;
    code_perms "$dir" "data:gn-bot"
    rm -rf "$tmp"
    ok "Release-ZIP eingespielt ($(basename "$(dirname "$url")"))"
}

bot_check() {   # nach dem Neustart: läuft der Bot, ist er mit Discord verbunden, antwortet das Dashboard?
    [ "$RUN_MODE" = systemd ] || return 0
    local h="" i
    for i in $(seq 1 20); do h=$(curl --noproxy '*' -sS -m 3 "http://127.0.0.1:$BOT_PORT/health" 2>/dev/null) && [ -n "$h" ] && break; h=""; sleep 1; done
    # Hinweisseite (Bot startet ohne Token/App-ID): Antwort mit „error“ statt Version
    local miss; miss=$(printf '%s' "$h" | python3 -c 'import sys,json; d=json.load(sys.stdin); print(d.get("error","") if not d.get("version") else "")' 2>/dev/null || true)
    if [ -n "$miss" ]; then fail "Bot startet nicht richtig: $miss → $0 secrets"; return 0; fi
    if [ -z "$h" ]; then fail "Bot antwortet nicht auf /health – letzte Zeilen: journalctl -u ghostnode-bot -n 30"; journalctl -u ghostnode-bot -n 8 --no-pager -o cat 2>/dev/null | cut -c1-200 | sed 's/^/    /'; return 0; fi
    local v okk; v=$(printf '%s' "$h" | python3 -c 'import sys,json; d=json.load(sys.stdin); print(d.get("version","?"))' 2>/dev/null || echo "?")
    for i in $(seq 1 15); do okk=$(curl --noproxy '*' -fsS -m 3 "http://127.0.0.1:$BOT_PORT/health" 2>/dev/null | python3 -c 'import sys,json; print(1 if json.load(sys.stdin).get("ok") else 0)' 2>/dev/null || echo 0); [ "$okk" = 1 ] && break; sleep 1; done
    [ "$okk" = 1 ] && ok "Bot $v ist mit Discord verbunden" || warn "Bot $v läuft, ist aber (noch) nicht mit Discord verbunden – Token prüfen ($0 secrets) oder kurz warten."
    local c; c=$(curl --noproxy '*' -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$BOT_PORT/api/me" 2>/dev/null || true)
    [ "${c:-000}" = 401 ] && ok "Dashboard antwortet (Anmeldung nötig, wie erwartet)" || warn "Dashboard /api/me: HTTP ${c:-000}"
    local mu; mu=$(curl --noproxy '*' -s -m 3 "http://127.0.0.1:$BOT_PORT/health" 2>/dev/null | python3 -c 'import sys,json
try:
    m=json.load(sys.stdin).get("music") or {}
    print("an" if m.get("online") else ("verbindet" if m.get("enabled") else "aus"))
except Exception: print("?")' 2>/dev/null || echo "?")
    case "$mu" in
        an) ok "Musik: Bot ist mit Lavalink verbunden" ;;
        verbindet) warn "Musik: Bot verbindet sich noch mit Lavalink (beim ersten Start bis zu 1 Minute)" ;;
        aus) [[ ",$SKIP," == *",music,"* ]] || warn "Musik ist aus (Lavalink nicht eingerichtet)" ;;
    esac
}

write_unit() {   # write_unit NAME BESCHREIBUNG VERZEICHNIS DATEI ENV [BENUTZER] [SCHREIBBARE_ORDNER]
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    # 9.4: je Dienst ein eigener Benutzer; Code-Ordner nur lesbar, schreiben nur in den genannten Ordnern; fremde Prozesse unsichtbar
    local user=${6:-$APP_USER} rw=${7:-}
    cat > "/etc/systemd/system/$1.service" <<EOF
# erzeugt von ghostnode-root.sh – Geheimnisse stehen in $5 (chmod 600), nie hier
[Unit]
Description=$2
After=network-online.target
Wants=network-online.target

[Service]
User=$user
Group=$user
WorkingDirectory=$3
EnvironmentFile=$5
${8:+EnvironmentFile=-$8}
ExecStart=/usr/bin/node $4
Restart=always
RestartSec=5
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
$([ -n "$rw" ] && echo "ReadWritePaths=$rw")
ProtectProc=invisible
ProcSubset=pid
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectClock=true
ProtectHostname=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
CapabilityBoundingSet=
SystemCallArchitectures=native
PrivateTmp=true
PrivateDevices=true
ProtectKernelTunables=true
ProtectControlGroups=true
RestrictSUIDSGID=true
LockPersonality=true

[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload
}

proxy_vhost() {   # proxy_vhost NAME HOST PORT [sse]
    local name=$1 host=$2 port=$3 sse=${4:-}
    if [ "$FRONT" = nginx ]; then nginx_site "$name" "$host" "$port" "${sse:-plain}"; return 0; fi
    cat > "/etc/apache2/sites-available/$name.conf" <<EOF
# erzeugt von ghostnode-root.sh
<VirtualHost *:80>
    ServerName $host
    ProxyPreserveHost On
    ProxyRequests Off
    # echte Absender-IP fest setzen (nicht vom Browser übernehmen) – für Limits je IP
    RequestHeader set X-Real-IP "%{REMOTE_ADDR}s"
    RequestHeader set X-Forwarded-Proto "https"
$( [ -n "$sse" ] && printf '    # Server-Sent Events: nicht puffern, nicht komprimieren, lange offen halten\n    SetEnv no-gzip 1\n    ProxyTimeout 3600\n    ProxyPass / http://127.0.0.1:%s/ flushpackets=on keepalive=On\n' "$port" || printf '    ProxyTimeout 60\n    ProxyPass / http://127.0.0.1:%s/\n' "$port" )
    ProxyPassReverse / http://127.0.0.1:$port/
    ErrorLog \${APACHE_LOG_DIR}/$name-error.log
    CustomLog \${APACHE_LOG_DIR}/$name-access.log combined
</VirtualHost>
EOF
    a2ensite -q "$name" >/dev/null
    apache2ctl configtest >/dev/null 2>&1 || die "Apache-Konfiguration fehlerhaft ($name): $(apache2ctl configtest 2>&1 | tail -3)"
    svc reload apache2 2>/dev/null || svc restart apache2
}

setup_turn() {
    step "TURN/STUN für Anrufe ($TURN_HOST)"
    need_port 3478 turnserver; need_port 5349 turnserver
    apt-get install -y -qq coturn >/dev/null
    install -d -m 0750 -o root -g turnserver /etc/coturn/certs 2>/dev/null || install -d -m 0750 /etc/coturn/certs
    local tls=""; [ -s /etc/coturn/certs/fullchain.pem ] && tls=1
    cat > /etc/turnserver.conf <<EOF
# erzeugt von ghostnode-root.sh – Zugangsdaten werden von der Webseite je Konto für 6 h erzeugt (HMAC, use-auth-secret)
listening-port=3478
$( [ -n "$tls" ] && printf 'tls-listening-port=5349\ncert=/etc/coturn/certs/fullchain.pem\npkey=/etc/coturn/certs/privkey.pem\nno-tlsv1\nno-tlsv1_1\n' )
fingerprint
no-rfc5780
use-auth-secret
static-auth-secret=$TURN_SECRET
realm=$DOMAIN
server-name=$TURN_HOST
min-port=$TURN_MIN
max-port=$TURN_MAX
total-quota=200
user-quota=12
stale-nonce=600
no-cli
no-multicast-peers
no-loopback-peers
# keine Weiterleitung in private Netze (Schutz vor Missbrauch als Brücke ins Server-Netz)
denied-peer-ip=0.0.0.0-0.255.255.255
denied-peer-ip=10.0.0.0-10.255.255.255
denied-peer-ip=100.64.0.0-100.127.255.255
denied-peer-ip=127.0.0.0-127.255.255.255
denied-peer-ip=169.254.0.0-169.254.255.255
denied-peer-ip=172.16.0.0-172.31.255.255
denied-peer-ip=192.168.0.0-192.168.255.255
denied-peer-ip=::1
denied-peer-ip=fc00::-fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff
denied-peer-ip=fe80::-febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff
simple-log
EOF
    chmod 640 /etc/turnserver.conf; chgrp turnserver /etc/turnserver.conf 2>/dev/null || true
    [ -f /etc/default/coturn ] && sed -i 's/^#\?TURNSERVER_ENABLED=.*/TURNSERVER_ENABLED=1/' /etc/default/coturn
    # Webseite: TURN-Adressen + Geheimnis (data/keys/turn.json, nur für PHP lesbar)
    local urls="\"stun:$TURN_HOST:3478\",\"turn:$TURN_HOST:3478?transport=udp\",\"turn:$TURN_HOST:3478?transport=tcp\""
    [ -n "$tls" ] && urls="$urls,\"turns:$TURN_HOST:5349?transport=tcp\""
    if want web; then
        printf '{"urls":[%s],"secret":"%s"}\n' "$urls" "$TURN_SECRET" > "$WEB_DIR/data/keys/turn.json"
        chown "$APP_USER:$APP_USER" "$WEB_DIR/data/keys/turn.json"; chmod 600 "$WEB_DIR/data/keys/turn.json"
    else
        # Webseite liegt auf Plesk: Datei zum Hochladen nach data/keys/turn.json der Plesk-Seite
        printf '{"urls":[%s],"secret":"%s"}\n' "$urls" "$TURN_SECRET" > "$CONF_DIR/turn-fuer-plesk.json"; chmod 600 "$CONF_DIR/turn-fuer-plesk.json"
    fi
    svc enable coturn; svc restart coturn
    ok "coturn: 3478 (UDP/TCP)$([ -n "$tls" ] && echo ', 5349 (TLS)'), Relais-Ports $TURN_MIN–$TURN_MAX"
    if want web; then ok "Webseite kennt den Server (data/keys/turn.json)"
    else warn "Plesk: $CONF_DIR/turn-fuer-plesk.json als data/keys/turn.json in die Webseite hochladen (Dateimanager, Rechte 600) – dann gehen Anrufe über diesen Server."; fi
    [ -n "$tls" ] || warn "TURN ohne TLS – nach „$0 certs“ wird 5349 (TLS) automatisch ergänzt."
}

# >>> gn-voice (Voice 2.0: Ice-Authenticator; Tests lösen diesen Block heraus – tools/tests/server_root_test.sh)
kv_upsert() {   # kv_upsert DATEI pool|env VAR… – nur diese Zeilen ersetzen/anhängen (leer = entfernen); Werte über die Umgebung, nie auf der Kommandozeile
    local f=$1 fmt=$2; shift 2
    [ -f "$f" ] || return 1
    # shellcheck disable=SC2163   # Absicht: die genannten Variablen (nicht „$@“ selbst) für awk exportieren
    ( export "$@"; umask 077
      KV_NAMES="$*" KV_FMT="$fmt" awk '
        function line(n) { return ENVIRON["KV_FMT"] == "pool" ? "env[" n "] = \"" ENVIRON[n] "\"" : n "='"'"'" ENVIRON[n] "'"'"'" }
        function key(l,   m) { if (ENVIRON["KV_FMT"] == "pool") { if (match(l, /^env\[[A-Z_0-9]+\] = /)) return substr(l, 5, index(l, "]") - 5) }
                               else if (match(l, /^[A-Z_0-9]+=/)) return substr(l, 1, RLENGTH - 1)
                               return "" }
        BEGIN { n = split(ENVIRON["KV_NAMES"], names, " "); for (i = 1; i <= n; i++) want[names[i]] = 1 }
        { k = key($0); if (k in want) { if (!(k in done) && ENVIRON[k] != "") print line(k); done[k] = 1; next } print }
        END { for (i = 1; i <= n; i++) if (!(names[i] in done) && ENVIRON[names[i]] != "") print line(names[i]) }' "$f" > "$f.kvtmp" )
    if cmp -s "$f" "$f.kvtmp"; then rm -f "$f.kvtmp"; return 1; fi
    cat "$f.kvtmp" > "$f"; rm -f "$f.kvtmp"   # cat > behält Besitzer und Rechte der Datei
    return 0
}
voice_web_env() {   # bei „update“: Voice-Werte in den PHP-FPM-Pool und web.env der Webseite (ohne setup_web komplett neu zu schreiben)
    local GN_VOICE_HOST="${VOICE_HOST:-}" GN_VOICE_AUTH_SECRET="${GN_VOICE_AUTH_SECRET:-}" GN_VOICE_SYNC_SECRET="${GN_VOICE_SYNC_SECRET:-}" pv pool ch=0
    [ "${PTERO:-0}" = 0 ] || { GN_VOICE_HOST=; GN_VOICE_AUTH_SECRET=; GN_VOICE_SYNC_SECRET=; }
    pv=$(php_ver 2>/dev/null) || return 0
    pool=${VOICE_POOL:-/etc/php/$pv/fpm/pool.d/ghostnode.conf}
    if [ -f "$pool" ]; then
        if kv_upsert "$pool" pool "${VOICE_WEB_VARS[@]}"; then ch=1; fi
    fi
    kv_upsert "$CONF_DIR/web.env" env "${VOICE_WEB_VARS[@]}" || true
    if [ "$ch" = 1 ]; then svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm"; ok "Webseite kennt den Sprachserver ($VOICE_HOST)"; fi
    return 0
}
mumble_ini_set() {   # mumble_ini_set DATEI SCHLÜSSEL VARIABLE – Wert aus der Variablen (nie in der Prozessliste) → 0 geändert, 1 gleich
    local f=$1 k=$2
    [ -f "$f" ] || return 1
    ( umask 077; MI_K="$k" MI_V="${!3:-}" awk '
        BEGIN { k = ENVIRON["MI_K"]; v = ENVIRON["MI_V"] }
        index($0, k "=") == 1 || index($0, ";" k "=") == 1 { if (!d) print k "=" v; d = 1; next }
        { print } END { if (!d) print k "=" v }' "$f" > "$f.mitmp" )
    if cmp -s "$f" "$f.mitmp"; then rm -f "$f.mitmp"; return 1; fi
    cat "$f.mitmp" > "$f"; rm -f "$f.mitmp"
    return 0
}
voice_ice_config() {   # Ice nur an 127.0.0.1 mit Geheimnis, Serverpasswort als zweite Sperre (unbekannt, falls keins gewählt) → 0 geändert
    local ini=${1:-$(mumble_ini_path)} ch=1
    # shellcheck disable=SC2034   # Werte werden über den Namen gelesen (mumble_ini_set … VARIABLE)
    local MI_ICE="\"$MA_ICE\"" MI_SRVPW="${MUMBLE_PASS:-${MUMBLE_LOCK_PASS:-}}" MI_EMPTY=""
    # MUMBLE_LOCK_PASS='aus' in secrets.env schaltet die zweite Sperre ab (falls ein Server angenommene Konten trotzdem nach dem Serverpasswort fragt)
    if [ -z "${MUMBLE_PASS:-}" ] && [ "$MI_SRVPW" = aus ]; then MI_SRVPW=""; elif [ -z "$MI_SRVPW" ]; then MI_SRVPW=$(rand 40); fi
    mumble_ini_set "$ini" ice MI_ICE && ch=0
    mumble_ini_set "$ini" icesecretwrite MUMBLE_ICE_SECRET && ch=0
    mumble_ini_set "$ini" icesecretread MUMBLE_ICE_SECRET && ch=0
    mumble_ini_set "$ini" serverpassword MI_SRVPW && ch=0
    mumble_ini_set "$ini" dbus MI_EMPTY && ch=0   # D-Bus-Steuerung aus (nur Ice, nur lokal)
    chown root:mumble-server "$ini" 2>/dev/null || true; chmod 640 "$ini"
    return "$ch"
}
mumble_ini_path() {   # 1.5 (Debian 13, Ubuntu 24.04): /etc/mumble/mumble-server.ini; bis 1.4 (Debian 12): /etc/mumble-server.ini
    if [ -n "${MUMBLE_INI:-}" ]; then echo "$MUMBLE_INI"; return; fi
    local f; for f in /etc/mumble/mumble-server.ini /etc/mumble-server.ini; do [ -f "$f" ] && { echo "$f"; return; }; done
    echo /etc/mumble-server.ini
}
mumble_auth_src() { echo "$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/mumble-auth"; }
mumble_auth_install() {   # mumble_auth_install QUELLE ZIEL – Code root-eigen und nur lesbar ablegen (der Dienst kann nichts daran ändern) → 0 geändert
    local src=$1 dst=$2 new="$2.new"
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/gnauth" "$src/ghostnode-mumble-auth.py" "$src/COPYING" "$new/"
    find "$new" -name '__pycache__' -prune -exec rm -rf {} +
    if [ -d "$dst" ] && diff -rq -x __pycache__ "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    python3 -m compileall -q "$new" >/dev/null 2>&1 || true
    chown -R root:root "$new"; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
mumble_auth_env() {   # /etc/ghostnode/mumble-auth.env (0600 root) – auf dem Bildschirm steht nie ein Wert → 0 geändert
    local GN_VOICE_HOST="${VOICE_HOST:-}" GN_MUMBLE_ICE="$MA_ICE" GN_MUMBLE_ICE_SECRET="${MUMBLE_ICE_SECRET:-}" GN_VOICE_SYNC_URL GN_VOICE_SYNC_CONNECT=""
    local old=""
    if [ -f "${WEB_DIR:-/nonexistent}/api.php" ] || want web; then   # Webseite auf diesem Server: lokal verbinden (Absender 127.0.0.1, erlaubt in voice/sync)
        if [ -d /etc/letsencrypt/live/ghostnode ]; then GN_VOICE_SYNC_URL="https://$DOMAIN/api.php?r=voice/sync"; GN_VOICE_SYNC_CONNECT="127.0.0.1:443"
        else GN_VOICE_SYNC_URL="http://$DOMAIN/api.php?r=voice/sync"; GN_VOICE_SYNC_CONNECT="127.0.0.1:80"; fi
    else GN_VOICE_SYNC_URL="https://$DOMAIN/api.php?r=voice/sync"; fi   # Webseite woanders (Plesk): öffentlich, IP dieses Servers in Admin → Sprachräume freigeben
    [ -f "$MA_ENV" ] && old=$(cat "$MA_ENV")
    ( umask 077; save_kv "$MA_ENV" GN_VOICE_AUTH_SECRET GN_VOICE_SYNC_SECRET GN_VOICE_HOST GN_VOICE_SYNC_URL GN_VOICE_SYNC_CONNECT GN_MUMBLE_ICE GN_MUMBLE_ICE_SECRET )
    chown root:root "$MA_ENV" 2>/dev/null || true; chmod 600 "$MA_ENV"
    [ "$old" != "$(cat "$MA_ENV")" ]
}
mumble_auth_unit() {   # Inhalt der systemd-Unit (auf stdout; ohne Geheimnisse)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Schlüssel stehen in $MA_ENV (chmod 600, root), nie hier
[Unit]
Description=GhostNode Voice-Authenticator für mumble-server (Ice, nur 127.0.0.1)
After=network-online.target mumble-server.service
Wants=network-online.target

[Service]
Type=simple
User=$MA_USER
Group=$MA_USER
EnvironmentFile=$MA_ENV
ExecStart=/usr/bin/python3 -I -B $MA_DIR/ghostnode-mumble-auth.py
Restart=on-failure
RestartSec=5
RestartPreventExitStatus=78
StateDirectory=$MA_UNIT
StateDirectoryMode=0700
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictSUIDSGID=true
RestrictNamespaces=true
RestrictRealtime=true
LockPersonality=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
CapabilityBoundingSet=
AmbientCapabilities=
SystemCallArchitectures=native

[Install]
WantedBy=multi-user.target
EOF
}
voice_plesk_json() {   # nur in die Datei (0600): Schlüssel für data/keys/voice.json einer Webseite auf Plesk
    ( umask 077; printf '{"auth_secret":"%s","sync_secret":"%s"}\n' "$GN_VOICE_AUTH_SECRET" "$GN_VOICE_SYNC_SECRET" > "$CONF_DIR/voice-fuer-plesk.json" )
    chmod 600 "$CONF_DIR/voice-fuer-plesk.json"
}
setup_mumble_auth() {   # idempotent (install, update, certs): Paket, Benutzer, Code, Schlüssel, Dienst
    local src ch=0 unit=/etc/systemd/system/$MA_UNIT.service
    if ! python3 -c 'import Ice' >/dev/null 2>&1; then apt-get install -y -qq python3-zeroc-ice >/dev/null 2>&1 || true; fi
    [ -f /usr/share/ice/slice/Ice/SliceChecksumDict.ice ] || apt-get install -y -qq zeroc-ice-slice >/dev/null 2>&1 || true   # sonst eigener Ausweg im Dienst
    if ! python3 -c 'import Ice' >/dev/null 2>&1; then
        warn "Paket python3-zeroc-ice nicht verfügbar – der Voice-Authenticator läuft nicht. Mumble bleibt gesperrt (unbekanntes Serverpasswort, nur SuperUser). Paket nachinstallieren (Debian/Ubuntu: apt install python3-zeroc-ice), dann: $0 update"
        return 0
    fi
    src=$(mumble_auth_src)
    [ -f "$src/ghostnode-mumble-auth.py" ] || { warn "Voice-Authenticator: $src fehlt (Checkout unvollständig?)"; return 0; }
    id -u "$MA_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$MA_USER"
    mumble_auth_install "$src" "$MA_DIR" && ch=1
    mumble_auth_env && ch=1
    if [ "${PTERO:-0}" = 0 ] && ! { [ -f "${WEB_DIR:-/nonexistent}/api.php" ] || want web; }; then   # Webseite auf Plesk: Schlüssel als data/keys/voice.json hochladen
        voice_plesk_json
    fi
    if [ "$HAS_SYSTEMD" != 1 ]; then warn "ohne systemd: Voice-Authenticator nicht gestartet (nur Testbetrieb)"; return 0; fi
    mumble_auth_unit > "$unit.tmp"
    if cmp -s "$unit.tmp" "$unit"; then rm -f "$unit.tmp"; else mv "$unit.tmp" "$unit"; systemctl daemon-reload; ch=1; fi
    systemctl enable "$MA_UNIT" >/dev/null 2>&1 || true
    if [ "$ch" = 1 ] || ! is_active "$MA_UNIT"; then systemctl restart "$MA_UNIT"; fi
    ok "Voice-Authenticator ($MA_UNIT): nur GhostNode-Konten mit Einmal-Token, Ice nur 127.0.0.1; Schlüssel in $MA_ENV"
}
MUMBLE_TLS=${MUMBLE_TLS:-/etc/mumble/tls}   # eigene Zertifikatskopie: /etc/ghostnode ist für mumble-server nicht betretbar (root:Webbenutzer 0750)
mumble_tls() {   # mumble_tls INI – Let's-Encrypt-Kopie für Mumble bereitstellen und sslCert/sslKey darauf zeigen lassen → 0 geändert
    local ini=$1 src=${MUMBLE_TLS_SRC:-/etc/letsencrypt/live/ghostnode} ch=1
    [ -f "$ini" ] || return 1
    # shellcheck disable=SC2034   # Werte werden über den Namen gelesen (mumble_ini_set … VARIABLE)
    local MT_CERT="$MUMBLE_TLS/fullchain.pem" MT_KEY="$MUMBLE_TLS/privkey.pem" MT_EMPTY=""
    if [ -s "$src/fullchain.pem" ] && [ -s "$src/privkey.pem" ]; then
        install -d -m 0750 "$MUMBLE_TLS"
        if ! cmp -s "$src/fullchain.pem" "$MT_CERT" || ! cmp -s "$src/privkey.pem" "$MT_KEY"; then
            install -m 0640 "$src/fullchain.pem" "$src/privkey.pem" "$MUMBLE_TLS/"; ch=0
        fi
        chgrp mumble-server "$MUMBLE_TLS" "$MT_CERT" "$MT_KEY" 2>/dev/null || true
        mumble_ini_set "$ini" sslCert MT_CERT && ch=0
        mumble_ini_set "$ini" sslKey MT_KEY && ch=0
    elif grep -qE '^sslCert=/etc/ghostnode/' "$ini"; then
        # alter, für Mumble unlesbarer Pfad ohne Zertifikat zum Kopieren → leer (Mumble erzeugt ein eigenes), statt dass der Dienst nicht startet
        mumble_ini_set "$ini" sslCert MT_EMPTY && ch=0
        mumble_ini_set "$ini" sslKey MT_EMPTY && ch=0
    fi
    return $ch
}
voice_update() {   # „update“: Ice-Einstellungen + Authenticator; mumble-server nur neu starten, wenn sich die Konfiguration geändert hat
    [ "${PTERO:-0}" = 0 ] || return 0
    local ini; ini=$(mumble_ini_path)
    [ -f "$ini" ] || return 0
    step "Mumble-Sprachserver: Voice-Authenticator"
    local re=""
    voice_ice_config "$ini" && re=1
    # bestehende Server: Verlängerungs-Hook neu schreiben, damit er die Mumble-Kopie mit erneuert
    [ -f /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh ] && ! grep -q /etc/mumble/tls /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh && tls_deploy_hook
    mumble_tls "$ini" && re=1
    if [ -n "$re" ] || ! is_active mumble-server; then svc restart mumble-server; ok "Mumble: Einstellungen/Zertifikat aktualisiert (neu gestartet)"; fi
    setup_mumble_auth
}
voice_check() {   # für „check“: Authenticator läuft, ist angemeldet, Ice nur lokal
    local st=/var/lib/$MA_UNIT/status.json ice_bad
    if [ ! -f "/etc/systemd/system/$MA_UNIT.service" ]; then warn "Voice-Authenticator nicht eingerichtet (python3-zeroc-ice?) – Mumble ist gesperrt (nur SuperUser)"; return 0; fi
    is_active "$MA_UNIT" && ok "Voice-Authenticator läuft" || fail "Voice-Authenticator ($MA_UNIT) läuft nicht – journalctl -u $MA_UNIT"
    if [ -f "$st" ] && python3 -c 'import json,sys,time; d=json.load(open(sys.argv[1])); sys.exit(0 if d.get("ok") and d.get("attached") and time.time()-d.get("time",0) < 120 else 1)' "$st" 2>/dev/null; then
        ok "Authenticator an mumble-server angemeldet (Ice)"
        python3 -c 'import json,sys,time; d=json.load(open(sys.argv[1])); sys.exit(0 if time.time()-d.get("synced",0) < 600 else 1)' "$st" 2>/dev/null \
            && ok "Abgleich mit der Webseite läuft (Kanäle/ACL)" || warn "Kein Abgleich mit der Webseite seit über 10 min – journalctl -u $MA_UNIT"
    else fail "Authenticator nicht mit mumble-server verbunden – Anmeldungen sind gesperrt (journalctl -u $MA_UNIT)"; fi
    ice_bad=$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -E ':6502$' | grep -vE '^(127\.0\.0\.1|\[::1\]):6502$' || true)
    [ -z "$ice_bad" ] && ok "Ice nur auf 127.0.0.1" || fail "Ice (6502) lauscht nicht nur lokal: $ice_bad"
    grep -qE '^icesecretwrite=.+' "$(mumble_ini_path)" 2>/dev/null && ok "Ice mit Geheimnis (icesecretwrite)" || fail "Ice ohne Geheimnis – $0 update"
}
# <<< gn-voice
setup_voice() {
    step "Mumble-Sprachserver ($VOICE_HOST)"
    if [ "$PTERO" = 1 ]; then
        ok "Pterodactyl erkannt → im Panel einen Server mit dem mitgelieferten Egg „Mumble Server“ (Nest „Voice Servers“) anlegen,"
        ok "Zuweisung <Server-IP>:64738, DNS $VOICE_HOST auf diese IP. Mumble verbindet direkt (ohne nginx); Docker-Ports gehen an ufw vorbei."
        ok "Voice 2.0 (Anmeldung mit GhostNode-Konto) braucht Ice und läuft dort nicht – nur mit dem direkten Dienst."
        return 0
    fi
    need_port 64738 mumble-server murmurd
    install_quiet mumble-server   # nicht sofort starten (sonst erzeugt Mumble ein SuperUser-Passwort und schreibt es ins Protokoll)
    local ini bin
    ini=$(mumble_ini_path)
    bin=$(command -v mumble-server || command -v murmurd || echo /usr/sbin/murmurd)
    [ -f "$ini.orig" ] || cp "$ini" "$ini.orig"
    setini() { if grep -qE "^;?$1=" "$ini"; then sed -i "s|^;\?$1=.*|$1=$2|" "$ini"; else echo "$1=$2" >> "$ini"; fi; }
    setini port 64738
    setini users 100
    setini bandwidth 72000
    setini registerName "GhostNode"
    setini welcometext "\"<b>Willkommen bei GhostNode</b> – sei nett zueinander 💙\""
    setini allowhtml true
    # Voice 2.0: Ice nur lokal + Geheimnis, Serverpasswort (zweite Sperre) – Werte über die Umgebung, nicht über sed/Kommandozeile
    voice_ice_config "$ini" || true
    mumble_tls "$ini" || true
    # SuperUser-Passwort setzen (Verwaltung im Mumble-Client: als „SuperUser“ anmelden) – über stdin (-readsupw), damit es nie in der
    # Prozessliste oder einem Protokoll steht; vor dem Start, damit Mumble kein eigenes Zufallspasswort erzeugt und ins Protokoll schreibt
    mumble_supw() { printf '%s\n' "$MUMBLE_SUPW" | runuser -u mumble-server -- "$bin" -ini "$ini" -readsupw >/dev/null 2>&1; }
    mumble_supw_root() { printf '%s\n' "$MUMBLE_SUPW" | "$bin" -ini "$ini" -readsupw >/dev/null 2>&1; }   # erst nach dem Start (Datenbank gehört dann schon mumble-server)
    mumble_supw || { svc enable mumble-server; svc restart mumble-server; sleep 2; mumble_supw || mumble_supw_root; } \
        || warn "SuperUser-Passwort ließ sich nicht setzen – später: $bin -ini $ini -readsupw (Passwort steht in $CRED)"
    svc enable mumble-server; svc restart mumble-server
    ok "Mumble auf Port 64738 (TCP/UDP), Ice nur 127.0.0.1$([ -n "${MUMBLE_PASS:-}" ] && echo ', eigenes Serverpasswort' || echo ', Serverpasswort zufällig (niemandem bekannt)')$([ -s "$MUMBLE_TLS/fullchain.pem" ] && echo ', Zertifikat von Lets Encrypt'); SuperUser-Passwort in $CRED"
    setup_mumble_auth
}

setup_ftp() {
    step "FTPS-Eingang für Poster"
    need_port 21 vsftpd
    apt-get install -y -qq vsftpd libpam-pwdfile >/dev/null
    local inbox="$WEB_DIR/data/uploads/posters/inbox"
    install -d -o "$APP_USER" -g "$APP_USER" -m 0755 "$WEB_DIR/data/uploads" "$WEB_DIR/data/uploads/posters" "$inbox"
    install -d -m 0755 /etc/vsftpd
    # virtueller Benutzer → arbeitet als ghostnode, sieht nur den Poster-Eingang
    printf '%s:%s\n' "$FTP_USER" "$(printf '%s\n' "$FTP_PASS" | openssl passwd -6 -stdin)" > /etc/vsftpd/ftpd.passwd; chmod 600 /etc/vsftpd/ftpd.passwd
    printf 'auth required pam_pwdfile.so pwdfile=/etc/vsftpd/ftpd.passwd\naccount required pam_permit.so\n' > /etc/pam.d/vsftpd.ghostnode
    local cert=/etc/ssl/certs/ssl-cert-snakeoil.pem key=/etc/ssl/private/ssl-cert-snakeoil.key
    [ -s /etc/coturn/certs/fullchain.pem ] && { cert=/etc/ghostnode/tls/fullchain.pem; key=/etc/ghostnode/tls/privkey.pem; }
    [ -s "$cert" ] || { apt-get install -y -qq ssl-cert >/dev/null; make-ssl-cert generate-default-snakeoil --force-overwrite >/dev/null 2>&1 || true; }
    cat > /etc/vsftpd.conf <<EOF
# erzeugt von ghostnode-root.sh – nur der Poster-Eingang, nur verschlüsselt (FTPS)
listen=YES
listen_ipv6=NO
anonymous_enable=NO
local_enable=YES
write_enable=YES
local_umask=022
guest_enable=YES
guest_username=$APP_USER
virtual_use_local_privs=YES
local_root=$inbox
chroot_local_user=YES
allow_writeable_chroot=YES
pam_service_name=vsftpd.ghostnode
hide_ids=YES
dirmessage_enable=NO
xferlog_enable=YES
pasv_enable=YES
pasv_min_port=$FTP_PASV_MIN
pasv_max_port=$FTP_PASV_MAX
ssl_enable=YES
allow_anon_ssl=NO
force_local_data_ssl=YES
force_local_logins_ssl=YES
ssl_tlsv1=NO
ssl_sslv2=NO
ssl_sslv3=NO
require_ssl_reuse=NO
ssl_ciphers=HIGH
rsa_cert_file=$cert
rsa_private_key_file=$key
max_clients=20
max_per_ip=4
EOF
    svc enable vsftpd; svc restart vsftpd
    ok "FTPS: Benutzer „$FTP_USER“ (Passwort in $CRED), Ordner = Poster-Eingang (je Slot ein Unterordner)"
}

setup_mail() {
    step "Mailversand"
    if [ -z "${SMTP_HOST:-}" ]; then
        [ -f /etc/msmtprc ] && mv /etc/msmtprc /etc/msmtprc.aus
        warn "Kein SMTP-Server – Status-E-Mails werden nicht verschickt (später: $0 secrets)."; return 0
    fi
    if dpkg -s postfix >/dev/null 2>&1; then apt-get install -y -qq msmtp >/dev/null   # 9.6: Postfix (Postfach) stellt /usr/sbin/sendmail – msmtp-mta würde es entfernen
    else apt-get install -y -qq msmtp msmtp-mta >/dev/null; fi
    local starttls=on; [ "${SMTP_PORT:-587}" = 465 ] && starttls=off
    cat > /etc/msmtprc <<EOF
# erzeugt von ghostnode-root.sh
defaults
auth on
tls on
tls_starttls $starttls
tls_trust_file /etc/ssl/certs/ca-certificates.crt
syslog LOG_MAIL
account default
host $SMTP_HOST
port ${SMTP_PORT:-587}
from ${SMTP_FROM:-noreply@$DOMAIN}
user $SMTP_USER
password "$(printf '%s' "$SMTP_PASS" | sed 's/\\/\\\\/g; s/"/\\"/g')"
EOF
    chown root:"$APP_USER" /etc/msmtprc; chmod 640 /etc/msmtprc
    ok "msmtp → $SMTP_HOST:${SMTP_PORT:-587} (PHP mail() nutzt es automatisch)"
}

# 9.4: Backup-Schlüssel der Besitzerin eintragen (nur anhängen, nie bestehende Einträge löschen; Datei root-only)
ensure_backup_recipient() {
    local k=$OWNER_BACKUP_RECIPIENT
    [[ $k =~ ^age1[0-9a-z]{58}$ ]] || return 0
    mkdir -p "$(dirname "$BACKUP_RECIPIENTS")"
    if ! grep -qxF "$k" "$BACKUP_RECIPIENTS" 2>/dev/null; then
        printf '%s\n' "$k" >> "$BACKUP_RECIPIENTS" && ok "Backup-Schlüssel der Besitzerin eingetragen ($BACKUP_RECIPIENTS) – Backups ab jetzt verschlüsselt"
    fi
    chmod 600 "$BACKUP_RECIPIENTS" 2>/dev/null || true
}
setup_cron() {
    step "Aufgaben & Backups"
    if want web; then cat > /usr/local/sbin/ghostnode-cron <<EOF
#!/bin/sh
# Aufgabenplaner der Webseite (Feeds, Kalender, Status, Webhooks, Föderation, Backups der Seite …)
set -a; [ -r $CONF_DIR/web.env ] && . $CONF_DIR/web.env; set +a
exec /usr/bin/php $WEB_DIR/cron.php
EOF
    chmod 755 /usr/local/sbin/ghostnode-cron; fi
    command -v age >/dev/null || install_quiet age || warn "Paket „age“ fehlt – Backups bleiben unverschlüsselt."   # 9.4: Backup-Verschlüsselung
    ensure_backup_recipient
    cat > /usr/local/sbin/ghostnode-backup <<EOF
#!/bin/bash
# Server-Backup: (Webseite: Datenbank, data/, uploads/), Bot-Daten, Mumble, Einstellungen – 14 Tage aufbewahrt
# Pterodactyl-Server (Eggs) sichert das Panel selbst (Server → Backups).
set -euo pipefail
umask 077
D=/var/backups/ghostnode; T=\$(date +%Y-%m-%d_%H%M); W=\$(mktemp -d)
mkdir -p "\$D"
if [ "$(want web && echo 1)" = 1 ]; then
    if [ "$DB_ENGINE" = mariadb ]; then mysqldump --single-transaction --routines "$DB_NAME" | gzip > "\$W/datenbank.sql.gz"; fi
    # alte MySQL (z. B. Plesk) als zweites Backup-Ziel: Tabellen dort werden mit dem heutigen Stand überschrieben
    # neue Sortierregeln (MariaDB 11: utf8mb4_uca1400_*, MySQL 8: utf8mb4_0900_*) kennt die alte MySQL nicht → utf8mb4_unicode_ci
    if [ "${OLD_DB_MIRROR:-0}" = 1 ] && [ -r $CONF_DIR/old-db.cnf ]; then
        gunzip -c "\$W/datenbank.sql.gz" | sed -e '/^\/\*M!999999/d' -e 's/utf8mb4_uca1400_[a-z_]*/utf8mb4_unicode_ci/g' -e 's/utf8mb4_0900_[a-z_]*/utf8mb4_unicode_ci/g' | mysql --defaults-extra-file=$CONF_DIR/old-db.cnf --connect-timeout=20 "${OLD_DB_NAME:-}" \
            && echo "Spiegel in alte MySQL ($OLD_DB_HOST): ok" || { echo "Spiegel in alte MySQL ($OLD_DB_HOST) fehlgeschlagen" >&2; SPIEGEL_FEHLER=3; }
    fi
    tar -czf "\$W/webseite-data.tar.gz" -C "$WEB_DIR" data \$( [ -d "$WEB_DIR/uploads" ] && echo uploads )
fi
[ -d /var/lib/mumble-server ] && tar -czf "\$W/mumble.tar.gz" -C /var/lib mumble-server
[ -d /opt/ghostnode/discord-bot/data ] && tar -czf "\$W/bot-data.tar.gz" -C /opt/ghostnode/discord-bot data
# optionale Rollen (z. B. Gameserver-Panel) hängen sich über $CONF_DIR/backup.d/*.sh ein
for h in $CONF_DIR/backup.d/*.sh; do [ -r "\$h" ] && . "\$h"; done
tar -czf "\$W/einstellungen.tar.gz" -C / etc/ghostnode
# 9.4: verschlüsselt an die öffentlichen age-Schlüssel in $BACKUP_RECIPIENTS (privater Schlüssel liegt nur offline bei der Besitzerin)
if [ -s "$BACKUP_RECIPIENTS" ] && command -v age >/dev/null; then
    tar -cf - -C "\$W" . | age -R "$BACKUP_RECIPIENTS" -o "\$D/ghostnode-\$T.tar.age.tmp" && mv -f "\$D/ghostnode-\$T.tar.age.tmp" "\$D/ghostnode-\$T.tar.age"
else
    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in $BACKUP_RECIPIENTS eintragen (server/SECURITY.md)." >&2
    tar -cf "\$D/ghostnode-\$T.tar" -C "\$W" .
fi
chmod 600 "\$D"/ghostnode-* 2>/dev/null || true
rm -rf "\$W"
# Aufbewahrung aus $BACKUP_CONF („ghostnode backup einstellen“, 3–365 Tage, sonst 14) – BACKUP_KEEP_DAYS
K=\$(sed -n "s/^BACKUP_KEEP_DAYS='\\([0-9]*\\)'\$/\\1/p" "$BACKUP_CONF" 2>/dev/null | head -n 1 || true)
[[ "\$K" =~ ^[1-9][0-9]{0,2}\$ ]] && [ "\$K" -ge 3 ] && [ "\$K" -le 365 ] || K=14
find "\$D" \( -name 'ghostnode-*.tar' -o -name 'ghostnode-*.tar.age' \) -mtime +\$K -delete
# alte Klartext-Backups (vor der Verschlüsselung) laufen nach 14 Tagen ab – sofort löschen von Hand: find /var/backups/ghostnode -name 'ghostnode-*.tar' -delete
# 3 = Backup gespeichert, nur der Spiegel in die alte MySQL fehlte (Aufrufer dürfen weitermachen)
$(cloud_backup_hook)
EOF
    chmod 700 /usr/local/sbin/ghostnode-backup
    # optionale Cloud-Kopie: Upload-Script immer aktuell halten (tut nichts, solange „ghostnode cloud einrichten“ nicht lief)
    cloud_install_uploader || warn "Cloud-Kopie: Upload-Script ließ sich nicht schreiben ($CLOUD_UPLOADER)."
    cloud_migrate || warn "Cloud-Kopie: alte Einrichtung ließ sich nicht als Ziel „1“ übernehmen – ghostnode cloud ziele"
    if [ -n "$(cloud_enabled_names)" ]; then ( cloud_rclone_install ) || warn "Cloud-Kopie: rclone $RCLONE_VERSION ließ sich nicht installieren – Uploads bleiben aus, bis es klappt."; fi
    # Cron-Dienst: jeder Lauf wird protokolliert (/var/log/ghostnode-cron.log, letzter Stand in /var/lib/ghostnode/cron-*.status)
    cat > /usr/local/sbin/ghostnode-run <<'EOF2'
#!/bin/sh
# ghostnode-run NAME BEFEHL… – führt einen geplanten Job aus und protokolliert Dauer, Ergebnis und bei Fehlern die letzten Zeilen
n=$1; shift; S=/var/lib/ghostnode; L=/var/log/ghostnode-cron.log; mkdir -p "$S"
t0=$(date +%s); out=$("$@" 2>&1); rc=$?
echo "$(date '+%F %T') $n rc=$rc $(( $(date +%s) - t0 ))s" >> "$L"
# Passwörter/Schlüssel in Ausgaben unkenntlich machen (z. B. „Password for 'SuperUser' set to '…'“ aus einem Dienst-Protokoll)
mask() { sed -E "s/(pass(wor[dt])?|passwd|supw|secret|geheimnis|token|api[-_]?key)([^=:]{0,40}( set to |[=:] *))(['\"]?)[^ '\",;]{6,}/\1\3\5•••/Ig"; }
[ "$rc" -ne 0 ] && printf '%s\n' "$out" | tail -5 | mask | sed 's/^/    /' >> "$L"
echo "$(date +%s) $rc" > "$S/cron-$n.status"
[ -n "$GN_ECHO" ] && printf '%s\n' "$out" | mask   # Aufträge aus dem Admin-Panel zeigen die Ausgabe an
exit "$rc"
EOF2
    chmod 755 /usr/local/sbin/ghostnode-run
    # Wächter: alle 5 min – startet Dienste neu, die zweimal hintereinander nicht antworten (liest setup.conf beim Lauf)
    cat > /usr/local/sbin/ghostnode-watchdog <<'EOF2'
#!/bin/bash
# erzeugt von ghostnode-root.sh – prüft nginx, Webseite, Datenbank, Bot, HypeRate, TURN; Neustart nach 2 Fehlschlägen in Folge
S=/var/lib/ghostnode; mkdir -p "$S"; rc=0
[ -r /etc/ghostnode/setup.conf ] && . /etc/ghostnode/setup.conf
unit() { [ -f "/etc/systemd/system/$1.service" ] || [ -x "/etc/init.d/$1" ] || [ -f "/run/$1.pid" ]; }
restart() {
    for x in "$@"; do
        if [ -d /run/systemd/system ]; then systemctl restart "$x"
        elif [ -x "/etc/init.d/$x" ]; then service "$x" restart >/dev/null 2>&1
        else echo "  (ohne systemd: $x bitte von Hand starten)"; fi   # nur Testumgebung
    done
}
code() { local c; c=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "$@" 2>/dev/null) || true; echo "${c:-000}"; }
probe() {   # probe NAME 1|0 DIENSTE…
    local n=$1 ok=$2 c; shift 2
    if [ "$ok" = 1 ]; then rm -f "$S/wd-$n"; return; fi
    c=$(( $(cat "$S/wd-$n" 2>/dev/null || echo 0) + 1 )); echo "$c" > "$S/wd-$n"
    if [ "$c" -ge 2 ]; then echo "$n antwortet nicht – Neustart: $*"; restart "$@"; rm -f "$S/wd-$n"; rc=1; else echo "$n antwortet nicht (1. Mal)"; fi
}
yes_if() { "$@" >/dev/null 2>&1 && echo 1 || echo 0; }
probe nginx "$(yes_if pgrep -x nginx)" nginx
if [ "${ROLE:-}" = alles ]; then
    c=$(code -H "Host: ${DOMAIN:-localhost}" http://127.0.0.1:18080/)
    fpm=$(ls /etc/init.d 2>/dev/null | grep -m1 '^php.*-fpm$' || systemctl list-unit-files 'php*-fpm.service' 2>/dev/null | grep -om1 '^php[0-9.]*-fpm')
    probe webseite "$([[ "$c" =~ ^[234] ]] && echo 1 || echo 0)" ${fpm:-} apache2
    [ "${DB_ENGINE:-}" = mariadb ] && probe datenbank "$(yes_if mysqladmin ping)" mariadb
fi
if [ "${RUN_MODE:-systemd}" = systemd ]; then
    unit ghostnode-hr  && probe hyperate "$([ "$(code http://127.0.0.1:18091/health)" != 000 ] && echo 1 || echo 0)" ghostnode-hr
    unit ghostnode-bot && probe bot "$([ "$(code http://127.0.0.1:18092/health)" != 000 ] && echo 1 || echo 0)" ghostnode-bot
    unit ghostnode-live && probe live "$([ "$(code http://127.0.0.1:18093/live/health)" = 200 ] && echo 1 || echo 0)" ghostnode-live
fi
command -v turnserver >/dev/null && probe turn "$(yes_if pgrep -x turnserver)" coturn
exit $rc
EOF2
    chmod 700 /usr/local/sbin/ghostnode-watchdog
    # Server-Agent (root, jede Minute): Status für das Admin-Panel (🖥 Server) + erlaubte Aufträge aus der Webseite ausführen
    install -d -m 0750 -o root -g "$APP_USER" /var/lib/ghostnode/results
    install -d -m 1770 -o root -g "$APP_USER" /var/lib/ghostnode/requests
    chgrp "$APP_USER" /var/lib/ghostnode; chmod 0750 /var/lib/ghostnode
    cat > /usr/local/sbin/ghostnode-agent <<EOF2
#!/usr/bin/env python3
# erzeugt von ghostnode-root.sh – schreibt /var/lib/ghostnode/status.json und arbeitet Aufträge aus /var/lib/ghostnode/requests ab.
# Nur fest erlaubte Aufträge (Dienst neu starten, Backup, Update, Prüfung, Zertifikate, Wächter) – nie freie Befehle.
ROOT_SCRIPT = "$(readlink -f "$0")"
APP_GROUP = "$APP_USER"
EOF2
    cat >> /usr/local/sbin/ghostnode-agent <<'EOF2'
import json, os, re, sys, time, shutil, subprocess, glob, fcntl, grp, socket, hmac, hashlib, base64, struct, stat, ipaddress
S = '/var/lib/ghostnode'; REQ = S + '/requests'; RES = S + '/results'
# 9.4: Aufträge, die den Server verändern, brauchen zusätzlich einen Server-Code (TOTP, RFC 6238) aus einem Schlüssel, den nur root
# lesen kann (/etc/ghostnode/agent-otp.key, eingerichtet mit „ghostnode agent-2fa“). Wer nur als Web-Benutzer Dateien schreiben
# kann, kommt damit nicht an root. Ohne eingerichteten Schlüssel werden diese Aufträge abgelehnt.
OTP_KEY = '/etc/ghostnode/agent-otp.key'; OTP_LAST = '/etc/ghostnode/.agent-otp-last'
# 9.5.3 (Besitzerin): wer Server-Aufträge geben darf, legt root fest – „ghostnode superuser <name>“ (eine Zeile je Webseiten-Benutzername).
SUPERUSERS = '/etc/ghostnode/superusers'
def superuser_ok(by):
    # → (True|False, Grund). Nur eingetragene Superuser dürfen Aufträge geben; alle anderen Admins können nur schauen.
    try: st = os.stat(SUPERUSERS)
    except FileNotFoundError: return False, 'Noch kein Superuser eingetragen – auf dem Server: ghostnode superuser @' + by
    if st.st_uid != 0 or st.st_mode & 0o022: return False, 'Superuser-Liste hat falsche Rechte (nur root darf schreiben).'
    names = {l.strip().lstrip('@').lower() for l in open(SUPERUSERS) if l.strip() and not l.lstrip().startswith('#')}
    return (True, '') if by.strip().lower() in names else (False, 'Nur Superuser dürfen Server-Aufträge geben – auf dem Server: ghostnode superuser ' + by)
PLAIN = {'backup', 'check', 'watchdog', 'logs', 'backup_verify'}
# Aufträge, die root nur mit eingerichtetem Server-Code annimmt: alle anderen Prüfungen (Superuser, Passwort + 2FA) macht die Webseite –
# ein neues Ziel ist ein neuer Weg, auf dem Backups den Server verlassen, und „alle Zugänge löschen“ ist kaum rückgängig zu machen.
NEED_OTP = {'cloud_add', 'cloud_wipe'}   # backup_verify liest nur (Kopf/Größe des neuesten Archivs)
LOG = '/var/log/ghostnode-agent.log'
def otp_code(secret, step):
    h = hmac.new(secret, struct.pack('>Q', step), hashlib.sha1).digest(); o = h[19] & 15
    return '%06d' % ((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000)
def otp_check(code):
    # → (True|False, Grund). Schlüssel muss root gehören und darf für niemanden sonst lesbar sein; jeder Code nur einmal.
    try: st = os.stat(OTP_KEY)
    except FileNotFoundError: return True, ''   # 9.5.3 (Besitzerin): Server-Code ist optional – ohne Schlüssel keine Prüfung (Admin-Login + Recht system.manage reichen)
    if st.st_uid != 0 or st.st_mode & 0o077: return False, 'Schlüssel für den Server-Code hat falsche Rechte (nur root, 0600).'
    if not re.fullmatch(r'[0-9]{6}', code or ''): return False, 'Server-Code fehlt.'
    try:
        raw = open(OTP_KEY).read().strip().upper().replace(' ', '')
        secret = base64.b32decode(raw + '=' * (-len(raw) % 8))
    except Exception: return False, 'Schlüssel für den Server-Code ist kaputt – „ghostnode agent-2fa reset“.'
    now = int(time.time()) // 30
    try: last = int(open(OTP_LAST).read().strip() or 0)
    except Exception: last = 0
    for step in range(now - 6, now + 2):   # Agent läuft jede Minute → bis zu 3 Minuten alter Code zählt, aber nur einmal
        if step > last and hmac.compare_digest(otp_code(secret, step), code):
            fd = os.open(OTP_LAST + '.tmp', os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600); os.write(fd, str(step).encode()); os.close(fd); os.replace(OTP_LAST + '.tmp', OTP_LAST)
            return True, ''
    return False, 'Server-Code falsch oder schon benutzt.'
def log(line):
    try:
        fd = os.open(LOG, os.O_WRONLY | os.O_CREAT | os.O_APPEND, 0o600); os.write(fd, (time.strftime('%F %T ') + line + '\n').encode('utf-8', 'replace')); os.close(fd)
    except Exception: pass
SERVICES = ['nginx', 'apache2', 'php-fpm', 'mariadb', 'ghostnode-live', 'ghostnode-bot', 'ghostnode-hr', 'coturn', 'mumble-server', 'ghostnode-mumble-auth', 'vsftpd', 'cron', 'fail2ban', 'pelican-queue', 'pelican-wings', 'ghostnode-mastodon', 'postfix', 'rspamd']
ACTIONS = {'backup': ([ '/usr/local/sbin/ghostnode-backup'], 7200),   # 2 h: mit mehreren Cloud-Zielen dauert das Hochladen großer Backups länger
           'update': (['bash', ROOT_SCRIPT, 'update', '--yes'], 1800),
           'check': (['bash', ROOT_SCRIPT, 'check'], 300), 'certs': (['bash', ROOT_SCRIPT, 'certs', '--yes'], 600),
           'watchdog': (['/usr/local/sbin/ghostnode-watchdog'], 120),
           'backup_verify': (['bash', ROOT_SCRIPT, 'backup', 'pruefen'], 900)}   # 💾 neuestes Archiv prüfen (nie entschlüsseln)
CLOUD_CONF = '/etc/ghostnode/cloud.conf'; CLOUD_STATUS = S + '/cloud.status'; CLOUD_BIN = '/usr/local/bin/rclone'   # bis 9.5 (ein Ziel)
CLOUD_CONF_D = '/etc/ghostnode/cloud.d'; CLOUD_STATUS_D = S + '/cloud.d'                                          # ab 9.6: je Ziel <name>.conf/.status
CLOUD_KEYS_D = '/etc/ghostnode/cloud-keys'                                                                         # eigene SSH-Schlüssel (cloud neu --typ=sftp)
def cloud_target(name, conf, status):
    # ein Ziel: nur Einstellungen ohne Geheimnisse + letztes Ergebnis – rclone.conf wird nie gelesen
    c = {}
    for l in open(conf):
        m = re.match(r"^(CLOUD_[A-Z_]+)='([^']*)'$", l.strip())
        if m: c[m.group(1)] = m.group(2)
    num = lambda v: int(v) if re.fullmatch(r'[0-9]{1,18}', v or '') else None
    last = None
    try:
        st = {}
        for l in open(status):
            k, _, v = l.rstrip('\n').partition('=')
            if k in ('time', 'rc', 'size', 'count', 'ok_time', 'total', 'lock_days'): st[k] = num(v)
            elif k in ('file', 'msg'): st[k] = v[:300]
            elif k == 'client': st[k] = v if v in ('eigen', 'standard') else ''
        if st.get('time'): last = st
    except (FileNotFoundError, UnicodeDecodeError): pass
    typ = c.get('CLOUD_TYPE', '')
    extra = {}
    h, u, pt = c.get('CLOUD_HOST', ''), c.get('CLOUD_USER', ''), c.get('CLOUD_PORT', '')
    if re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9.-]{0,252}(:[0-9]{1,5})?', h): extra['host'] = h
    if re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{0,63}', u): extra['user'] = u
    if re.fullmatch(r'[1-9][0-9]{0,4}', pt): extra['port'] = int(pt)
    try:   # öffentlicher Teil des eigenen SSH-Schlüssels (cloud neu --typ=sftp) – der private Teil wird nie gelesen
        kp = CLOUD_KEYS_D + '/' + name + '.pub'
        if stat.S_ISREG(os.lstat(kp).st_mode):
            k = open(kp).read(600).strip()
            if re.fullmatch(r'ssh-ed25519 [A-Za-z0-9+/]{68} [A-Za-z0-9._@-]{1,80}', k): extra['pubkey'] = k
    except (OSError, UnicodeDecodeError): pass
    lp = status[:-7] + '.list' if status.endswith('.status') else ''
    try:   # letzte „cloud liste NAME“: Zeit|Größe|Name (nur Backup-Namen)
        if lp and stat.S_ISREG(os.lstat(lp).st_mode):
            files = []
            for l in open(lp).read(65536).splitlines()[:200]:
                t, _, rest = l.partition('|'); sz, _, n = rest.partition('|')
                if BACKUP_NAME_RE.fullmatch(n) and n.endswith('.age'):
                    files.append({'name': n, 'size': int(sz) if re.fullmatch(r'[0-9]{1,15}', sz) else 0, 'time': t if re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}', t) else ''})
            extra['listing'] = {'time': int(os.path.getmtime(lp)), 'files': files}
    except (OSError, UnicodeDecodeError): pass
    return dict(extra, **{'name': name, 'enabled': c.get('CLOUD_ENABLED') == '1', 'remote': c.get('CLOUD_REMOTE', '')[:64],
            'type': typ if re.fullmatch(r'[a-z0-9_-]{1,32}', typ) else '', 'dir': c.get('CLOUD_DIR', '')[:200], 'keep': num(c.get('CLOUD_KEEP')),
            'bwlimit': c.get('CLOUD_BWLIMIT', '')[:40], 'lock_days': num(c.get('CLOUD_LOCK_DAYS')) or 0, 'last': last,
            'ok_time': (last or {}).get('ok_time') or None, 'count': (last or {}).get('count'), 'total': (last or {}).get('total'),
            'client': (last or {}).get('client') or ''})
def cloud_info():
    # Cloud-Kopie der Backups (ghostnode cloud …): Liste „targets“ je Ziel; die alten Einzelfelder (erstes Ziel) bleiben für ältere Webseiten
    try: names = [f[:-5] for f in os.listdir(CLOUD_CONF_D) if f.endswith('.conf') and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_-]{0,31}', f[:-5])]
    except FileNotFoundError: names = []
    names.sort(key=lambda n: (not n.isdigit(), int(n) if n.isdigit() else 0, n))
    targets = [cloud_target(n, CLOUD_CONF_D + '/' + n + '.conf', CLOUD_STATUS_D + '/' + n + '.status') for n in names[:20]]
    if not targets and os.path.exists(CLOUD_CONF): targets = [cloud_target('1', CLOUD_CONF, CLOUD_STATUS)]   # noch nicht übernommen
    if not targets: return {'configured': False, 'targets': []}
    out = {'configured': True, 'rclone': os.path.exists(CLOUD_BIN), 'targets': targets}
    for k in ('enabled', 'remote', 'type', 'dir', 'keep', 'bwlimit', 'last', 'ok_time', 'count'): out[k] = targets[0][k]
    return out
# 💾 Backup-Bereich der Webseite: Aufträge je Cloud-Ziel – Name wie cloud_name_ok im Root-Script und nur eingerichtete Ziele
CLOUD_NAME_RE = re.compile(r'[A-Za-z0-9][A-Za-z0-9_-]{0,31}')
def cloud_name_known(name):
    if not CLOUD_NAME_RE.fullmatch(name or ''): return False
    p = CLOUD_CONF_D + '/' + name + '.conf'
    if os.path.isfile(p) and not os.path.islink(p): return True
    return name == '1' and os.path.isfile(CLOUD_CONF) and not os.path.islink(CLOUD_CONF) and not os.path.lexists(p)   # alte cloud.conf (noch nicht übernommen)
# 💾 Zentrale: Ziele anlegen/ändern/entfernen/auflisten – Argumente „NAME [schlüssel=wert …]“, jeder Wert wie im Root-Script geprüft
CLOUD_HOST_RE = re.compile(r'[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?')
def cloud_dir_ok(d):
    return bool(re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}', d)) and '/../' not in '/' + d + '/' and '/./' not in '/' + d + '/' and not d.endswith('/') and '//' not in d
CLOUD_CHECKS = {
    'host': lambda v: bool(CLOUD_HOST_RE.fullmatch(v)) and '..' not in v,
    'user': lambda v: bool(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{0,63}', v)),
    'port': lambda v: bool(re.fullmatch(r'[1-9][0-9]{0,4}', v)) and int(v) <= 65535,
    'dir': cloud_dir_ok,
    'keep': lambda v: bool(re.fullmatch(r'[1-9][0-9]{0,2}', v)) and int(v) <= 365,
    'bw': lambda v: bool(re.fullmatch(r'-|[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?(:[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?)?', v)),
    'lock': lambda v: bool(re.fullmatch(r'0|[1-9][0-9]{0,3}', v)) and int(v) <= 3650,
    'endpoint': lambda v: bool(re.fullmatch(r'[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?::[1-9][0-9]{0,4})?', v)) and '..' not in v,
    'region': lambda v: bool(re.fullmatch(r'-|[a-z0-9][a-z0-9-]{0,39}', v)),
    'an': lambda v: v in ('0', '1'),
}
CLOUD_FLAGS = {'host': '--host=', 'user': '--benutzer=', 'port': '--port=', 'dir': '--dir=', 'keep': '--keep=', 'bw': '--bwlimit=', 'lock': '--lock=',
               'endpoint': '--endpoint=', 'region': '--region=', 'an': '--an='}
def cloud_kv(tokens, allowed):
    out = {}
    for t in tokens:
        k, sep, v = t.partition('=')
        if not sep or k not in allowed or k in out or not CLOUD_CHECKS[k](v): return None
        out[k] = v
    return out
def cloud_flags(o): return [CLOUD_FLAGS[k] + o[k] for k in sorted(o)]
def cloud_name_free(name):
    # neuer Name: gültig, weder Ziel noch Link noch alte cloud.conf („1“)
    if not CLOUD_NAME_RE.fullmatch(name or ''): return False
    if os.path.lexists(CLOUD_CONF_D + '/' + name + '.conf'): return False
    return not (name == '1' and os.path.lexists(CLOUD_CONF))
CRED_RE = re.compile(r'[A-Za-z0-9+/=._~-]{8,128}')   # wie cloud_cred_ok im Root-Script
# S3-Zugangsdaten aus der Zentrale: die Webseite verschlüsselt sie (RSA-OAEP) an den öffentlichen Schlüssel aus status.json;
# entschlüsseln kann nur root (SEAL_KEY 0600). Klartext nur im Speicher und über stdin an „ghostnode cloud neu … --zugang-stdin“.
SEAL_KEY = '/etc/ghostnode/agent-seal.key'
def seal_key_ok():
    try: st = os.lstat(SEAL_KEY)
    except OSError: return False
    return stat.S_ISREG(st.st_mode) and st.st_uid == 0 and not st.st_mode & 0o077
def seal_pub():
    if not os.path.lexists(SEAL_KEY):
        tmp = SEAL_KEY + '.tmp'; old = os.umask(0o077)
        try:
            if os.path.lexists(tmp): os.unlink(tmp)
            rc, o = sh(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:4096', '-out', tmp], 300)
        finally: os.umask(old)
        if rc != 0 or not os.path.isfile(tmp): return ''
        os.chmod(tmp, 0o600); os.replace(tmp, SEAL_KEY)
    if not seal_key_ok(): return ''
    rc, o = sh(['openssl', 'pkey', '-in', SEAL_KEY, '-pubout'], 30)
    m = re.search(r'-----BEGIN PUBLIC KEY-----\n[A-Za-z0-9+/=\n]{300,1200}-----END PUBLIC KEY-----', o)
    return m.group(0) + '\n' if rc == 0 and m else ''
def seal_open(b64, rid, name):
    # → „ID\nGEHEIMNIS\n“ oder None. Gebunden an diesen Auftrag (id, Ziel, Zeit) – ein kopierter Umschlag nützt für nichts anderes.
    if not isinstance(b64, str) or not re.fullmatch(r'[A-Za-z0-9+/]{300,1400}={0,2}', b64) or not seal_key_ok(): return None
    try:
        ct = base64.b64decode(b64, validate=True)
        r = subprocess.run(['openssl', 'pkeyutl', '-decrypt', '-inkey', SEAL_KEY, '-pkeyopt', 'rsa_padding_mode:oaep'], input=ct, capture_output=True, timeout=30)
        if r.returncode != 0: return None
        d = json.loads(r.stdout.decode('utf-8'))
    except Exception: return None
    if not isinstance(d, dict) or d.get('rid') != rid or d.get('n') != name: return None
    try:
        if abs(time.time() - float(d.get('ts', 0))) > 900: return None
    except Exception: return None
    k, sec = str(d.get('k', '')), str(d.get('s', ''))
    if not CRED_RE.fullmatch(k) or not CRED_RE.fullmatch(sec): return None
    return k + '\n' + sec + '\n'
BACKUP_DIR = '/var/backups/ghostnode'; BACKUP_HOOKS_D = '/etc/ghostnode/backup.d'; BACKUP_RECIPIENTS = '/etc/ghostnode/backup-recipients.txt'
BACKUP_KEEP_DAYS = 14; BACKUP_SCHEDULE = '17 3 * * *'   # Standard wie ghostnode-backup und /etc/cron.d/ghostnode (ohne backup.conf)
BACKUP_CONF = '/etc/ghostnode/backup.conf'; BACKUP_VERIFY = S + '/backup-verify.status'   # „ghostnode backup einstellen|pruefen“
def backup_plan():
    # → (Tage, Cron-Zeit) aus backup.conf – gleiche Grenzen wie bk_days_ok/bk_time_ok im Root-Script
    keep, sched = BACKUP_KEEP_DAYS, BACKUP_SCHEDULE
    try:
        for l in open(BACKUP_CONF).read(4096).splitlines():
            m = re.fullmatch(r"BACKUP_KEEP_DAYS='([1-9][0-9]{0,2})'", l)
            if m and 3 <= int(m.group(1)) <= 365: keep = int(m.group(1))
            m = re.fullmatch(r"BACKUP_TIME='([01][0-9]|2[0-3]):([0-5][0-9])'", l)
            if m: sched = '%d %d * * *' % (int(m.group(2)), int(m.group(1)))
    except (OSError, UnicodeDecodeError): pass
    return keep, sched
def backup_recipient_keys():
    # öffentliche Empfänger der Backup-Verschlüsselung (age1… bzw. SSH-Schlüssel) – nicht geheim, gekürzt zur Anzeige
    keys = []
    try:
        for l in open(BACKUP_RECIPIENTS).read(65536).splitlines():
            l = l.strip()
            if re.fullmatch(r'age1[0-9a-z]{58}', l): keys.append(l[:12] + '…' + l[-6:])
            elif re.fullmatch(r'(ssh-ed25519|ssh-rsa) [A-Za-z0-9+/=]{40,800}( .*)?', l): keys.append(l.split()[0] + ' …' + l.split()[1][-8:])
    except (OSError, UnicodeDecodeError): pass
    return keys[:10]
def backup_verify_info():
    st = {}
    try:
        for l in open(BACKUP_VERIFY).read(4096).splitlines():
            k, _, v = l.partition('=')
            if k in ('time', 'rc', 'size') and re.fullmatch(r'[0-9]{1,15}', v): st[k] = int(v)
            elif k == 'file' and BACKUP_NAME_RE.fullmatch(v): st[k] = v
            elif k == 'msg': st[k] = v[:300]
    except (OSError, UnicodeDecodeError): return None
    return st if st.get('time') else None
BACKUP_NAME_RE = re.compile(r'ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?')
def backup_info():
    # Server-Backups für die Webseite: nur Name, Größe, Zeit (Archive werden nie geöffnet), Namen der Hooks, ob ein age-Empfänger eingetragen ist
    arch = []
    try: names = os.listdir(BACKUP_DIR)
    except (FileNotFoundError, NotADirectoryError, PermissionError): names = []
    for n in names:
        if not BACKUP_NAME_RE.fullmatch(n): continue
        try: st = os.lstat(os.path.join(BACKUP_DIR, n))
        except OSError: continue
        if not stat.S_ISREG(st.st_mode): continue   # keine Links, keine Ordner
        arch.append({'name': n, 'size': st.st_size, 'time': int(st.st_mtime), 'enc': n.endswith('.age')})
    arch.sort(key=lambda a: (a['time'], a['name']), reverse=True)
    try: hooks = sorted(f[:-3] for f in os.listdir(BACKUP_HOOKS_D) if f.endswith('.sh') and re.fullmatch(r'[a-z0-9_-]{1,40}', f[:-3]))
    except (FileNotFoundError, NotADirectoryError, PermissionError): hooks = []
    try: rcpt = os.path.getsize(BACKUP_RECIPIENTS) > 0
    except OSError: rcpt = False
    keep, sched = backup_plan()
    out = {'dir': BACKUP_DIR, 'keep_days': keep, 'schedule': sched, 'recipients': rcpt, 'recipient_keys': backup_recipient_keys(), 'hooks': hooks[:20],
           'archives': arch[:30], 'count': len(arch), 'total': sum(a['size'] for a in arch), 'mirror': conf().get('OLD_DB_MIRROR') == '1'}
    try: du = shutil.disk_usage(BACKUP_DIR); out['disk'] = {'total': du.total, 'free': du.free}
    except OSError: pass
    v = backup_verify_info()
    if v: out['verify'] = v
    return out
def sh(cmd, t=20, inp=None):
    # inp: nur für Zugangsdaten (über stdin, nie argv) – wird nie protokolliert
    try: r = subprocess.run(cmd, capture_output=True, text=True, timeout=t, input=inp, stdin=None if inp is not None else subprocess.DEVNULL); return r.returncode, (r.stdout + r.stderr)
    except Exception as e: return 1, str(e)
def conf():
    c = {}
    try:
        for l in open('/etc/ghostnode/setup.conf'):
            m = re.match(r"^([A-Z_]+)='(.*)'$", l.strip())
            if m: c[m.group(1)] = m.group(2)
    except Exception: pass
    return c
def fpm():
    u = sorted(os.path.basename(x)[:-8] for x in glob.glob('/lib/systemd/system/php*-fpm.service')) or sorted(os.path.basename(x) for x in glob.glob('/etc/init.d/php*-fpm'))
    own = [x for x in u if os.path.exists('/etc/php/%s/fpm/pool.d/ghostnode.conf' % x[3:-4])]   # die PHP-Version der Webseite (Panel kann eine zweite haben)
    u = own or u
    return u[-1] if u else 'php-fpm'
def unit(n): return fpm() if n == 'php-fpm' else n
def exists(n):
    u = unit(n)
    return any(os.path.exists(p) for p in ('/lib/systemd/system/%s.service' % u, '/etc/systemd/system/%s.service' % u, '/etc/init.d/' + u, '/run/%s.pid' % u))
def active(n):
    u = unit(n)
    if os.path.isdir('/run/systemd/system'): return sh(['systemctl', 'is-active', u], 5)[1].strip() == 'active'
    pidf = '/run/%s.pid' % u
    if os.path.exists(pidf):
        try: os.kill(int(open(pidf).read().strip()), 0); return True
        except Exception: return False
    proc = {'mariadb': 'mariadbd|mysqld', 'coturn': 'turnserver', 'mumble-server': 'murmurd|mumble-server', 'php-fpm': 'php-fpm'}.get(n, n)
    return sh(['pgrep', '-f', proc], 5)[0] == 0
def gitv(d):
    if not os.path.isdir(d + '/.git'): return None
    rc, o = sh(['git', '-c', 'safe.directory=*', '-C', d, 'log', '-1', '--format=%h|%cI|%s'], 10)
    if rc: return None
    h, t, m = (o.strip().split('|', 2) + ['', ''])[:3]
    return {'hash': h, 'date': t, 'msg': m[:120]}
AK = '/root/.ssh/authorized_keys'
KEYRE = re.compile(r'^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) [A-Za-z0-9+/=]{40,1000}( [\x20-\x7e]{0,100})?$')
def keys():
    out = []
    try: lines = open(AK).read().splitlines()
    except Exception: return out
    for l in lines:
        l = l.strip()
        if not l or l.startswith('#'): continue
        tmp = S + '/.k'; open(tmp, 'w').write(l + '\n'); rc, o = sh(['ssh-keygen', '-lf', tmp], 10); os.unlink(tmp)
        p = o.split()
        if rc == 0 and len(p) >= 2: out.append({'bits': p[0], 'fp': p[1], 'comment': ' '.join(p[2:-1])[:80], 'type': p[-1].strip('()')})
    return out
def sshd_opt(name):
    rc, o = sh(['sshd', '-T'], 10)
    for l in o.splitlines():
        k, _, v = l.partition(' ')
        if k == name: return v.strip()
    return ''
def ssh_info():
    unit = 'ssh' if os.path.exists('/lib/systemd/system/ssh.service') else 'sshd'
    info = {'active': active(unit) if exists(unit) else False, 'port': sshd_opt('port'), 'password': sshd_opt('passwordauthentication'),
            'root': sshd_opt('permitrootlogin'), 'keys': keys(), 'logins': [], 'failed_24h': None}
    # 9.6: Debian 13 hat kein „last“ mehr (util-linux) – dann „wtmpdb last“; fehlt beides, bleibt die Liste leer (keine Fehlermeldung)
    import shutil
    lastcmd = ['last', '-n', '12', '-i', '-w'] if shutil.which('last') else (['wtmpdb', 'last', '-n', '12'] if shutil.which('wtmpdb') else None)
    rc, o = sh(lastcmd, 10) if lastcmd else (1, '')
    info['logins'] = [l for l in o.splitlines() if l.strip() and not l.startswith('wtmp')][:12] if rc == 0 else []
    rc, o = sh(['journalctl', '-u', unit, '--since', '-24h', '--no-pager', '-o', 'cat'], 20)
    if rc == 0: info['failed_24h'] = len([l for l in o.splitlines() if 'Failed password' in l or 'Invalid user' in l])
    return info
def f2b_info():
    rc, o = sh(['fail2ban-client', 'status'], 10)
    if rc: return []
    m = re.search(r'Jail list:\s*(.*)', o); out = []
    for j in [x.strip() for x in (m.group(1) if m else '').split(',') if x.strip()]:
        rc, o2 = sh(['fail2ban-client', 'status', j], 10)
        b = re.search(r'Banned IP list:\s*(.*)', o2); t = re.search(r'Total banned:\s*(\d+)', o2)
        out.append({'jail': j, 'banned': (b.group(1).split() if b else [])[:50], 'total': int(t.group(1)) if t else 0})
    return out
def procs_snapshot(top=40):
    # 9.0: Top-Prozesse nach CPU für die Prozessanzeige der Webseite (Rückfall, wenn PHP /proc nicht lesen darf)
    import pwd
    hz = os.sysconf('SC_CLK_TCK'); page = os.sysconf('SC_PAGE_SIZE')
    def cpu():
        out = []
        for l in open('/proc/stat'):
            if not l.startswith('cpu'): continue
            v = [int(x) for x in l.split()[1:9]]; v += [0] * (8 - len(v))
            out.append((sum(v) - v[3] - v[4], sum(v)))
        return out
    def plist():
        r = {}
        for d in os.listdir('/proc'):
            if not d.isdigit(): continue
            try:
                raw = open('/proc/%s/stat' % d).read(); i = raw.rindex(')'); f = raw[i + 2:].split()
                r[int(d)] = (int(f[11]) + int(f[12]), int(f[19]), int(f[17]), int(f[21]), f[0], raw[raw.index('(') + 1:i])
            except Exception: pass
        return r
    c1, p1 = cpu(), plist(); time.sleep(1); c2, p2 = cpu(), plist()
    cores = [round(max(0.0, min(100.0, (b[0] - a[0]) * 100.0 / max(1, b[1] - a[1]))), 1) for a, b in zip(c1[1:], c2[1:])]
    wall = max(1, (c2[0][1] - c1[0][1]) / max(1, len(cores)))
    up = float(open('/proc/uptime').read().split()[0])
    mt = 1
    for l in open('/proc/meminfo'):
        if l.startswith('MemTotal:'): mt = int(l.split()[1]) * 1024
    rows = []; threads = 0; running = 0
    mask = re.compile(r'(--?(?:pass(?:word)?|pwd|token|secret|api[-_]?key|key|auth)(?:=|\s+))\S+', re.I)
    for pid, (ticks, thr, start, rss, st, comm) in p2.items():
        threads += thr; running += st == 'R'
        old = p1.get(pid)
        pc = (ticks - old[0]) * 100.0 / wall if old and old[2] == start else 0.0
        try: uid = os.stat('/proc/%d' % pid).st_uid; user = pwd.getpwuid(uid).pw_name
        except Exception: user = '?'
        try: cmd = open('/proc/%d/cmdline' % pid, 'rb').read().replace(b'\0', b' ').decode('utf-8', 'replace').strip()
        except Exception: cmd = ''
        rows.append({'pid': pid, 'user': user, 'cpu': round(pc, 1), 'mem': round(rss * page * 100.0 / mt, 1), 'rss': rss * page,
                     'time': max(0, int(up - start / hz)), 'state': st, 'threads': thr, 'cmd': mask.sub(r'\1•••', cmd or '[%s]' % comm)[:200]})
    rows.sort(key=lambda r: (r['cpu'], r['rss']), reverse=True)
    return {'time': int(time.time()), 'cores': cores, 'tasks': len(rows), 'threads': threads, 'running': running, 'list': rows[:top]}
def disks(c):   # je Dateisystem einmal: System, Webseite, Datenbank, Backups, Dienste, Spielserver (Warnung ab 80 % im Admin)
    out, seen = [], {}
    for label, p in (('System', '/'), ('Webseite', c.get('WEB_DIR', '/var/www/ghostnode')), ('Datenbank', '/var/lib/mysql'), ('Backups', '/var/backups/ghostnode'),
                     ('Dienste', '/opt/ghostnode'), ('Spielserver', '/var/lib/pelican'), ('Spielserver', '/var/lib/pterodactyl')):
        try:
            if not os.path.exists(p): continue
            dev = os.stat(p).st_dev
            if dev in seen:
                if label not in seen[dev]['labels']: seen[dev]['labels'].append(label)
                continue
            m = os.path.realpath(p)
            while m != '/' and not os.path.ismount(m): m = os.path.dirname(m)
            du = shutil.disk_usage(p)
            seen[dev] = {'mount': m, 'labels': [label], 'total': du.total, 'used': du.used, 'free': du.free}; out.append(seen[dev])
        except Exception: pass
    return out
def kv_on(f, key):
    # „KEY='1'“ in einer Einstellungsdatei des Root-Scripts (save_kv)?
    try: return any(l.strip() == "%s='1'" % key for l in open(f))
    except Exception: return False
def svc_wanted(n):
    # Postfix nur mit eingeschaltetem Postfach, rspamd nur mit Mailserver – sonst wären sie absichtlich aus und würden als Fehler gemeldet
    if n in ('postfix', 'rspamd'):   # 9.6: Mailcow hält die Mail-Ports → der eigene Stack ruht absichtlich
        try:
            if any(l.strip() == "MCOW_STAGE='live'" for l in open('/etc/ghostnode/mailcow.conf')): return False
        except Exception: pass
    if n == 'postfix': return kv_on('/etc/ghostnode/postfach.conf', 'PF_ON')
    if n == 'rspamd': return kv_on('/etc/ghostnode/mail.conf', 'MAIL_ON')
    return True
MAIL_COUNTS = S + '/mail-counts.json'
def mail_counts(now=None, journal=None):
    # 9.7: Zahlen der letzten 24 h aus dem Postfix-Protokoll (nur Summen, keine Adressen) – höchstens alle 5 Minuten neu gezählt
    now = time.time() if now is None else now
    try:
        if now - os.path.getmtime(MAIL_COUNTS) < 300: return json.load(open(MAIL_COUNTS))
    except Exception: pass
    if journal is None:
        rc, journal = sh(['journalctl', '-u', 'postfix@-', '--since', '-24h', '--no-pager', '-o', 'cat'], 60)
        if rc: return None
    c = {'in': 0, 'out': 0, 'rejected': 0, 'bounced': 0}
    for l in journal.splitlines():
        if 'status=sent' in l: c['in' if 'relay=gnpostfach' in l else 'out'] += 1
        elif 'status=bounced' in l: c['bounced'] += 1
        elif 'NOQUEUE: reject' in l or 'milter-reject' in l: c['rejected'] += 1
    try:
        with open(MAIL_COUNTS + '.tmp', 'w') as f: json.dump(c, f)
        os.replace(MAIL_COUNTS + '.tmp', MAIL_COUNTS)
    except Exception: pass
    return c
def mail_queue():
    rc, o = sh(['postqueue', '-j'], 20)
    return len([l for l in o.splitlines() if l.strip().startswith('{')]) if rc == 0 else None
def mail_info():
    m = json.load(open(S + '/mail.json'))
    if not isinstance(m, dict): return None
    keep = {k: m.get(k) for k in ('on', 'domain', 'relay', 'rbl', 'virus', 'tls', 'dkim', 'dkim_selector', 'dns', 'dns_time', 'updated', 'direct_ok')}
    keep['postfix'] = active('postfix') if exists('postfix') else None
    keep['rspamd'] = active('rspamd') if exists('rspamd') else None
    if keep.get('on'): keep['queue'] = mail_queue(); keep['last24'] = mail_counts()
    return keep
def net_stat(now):   # Netz (Admin-App/Uhr): Summe aller Schnittstellen ohne lo/Docker, Bytes und Rate seit der letzten Minute
    rx = tx = 0
    try:
        for l in open('/proc/net/dev').read().splitlines()[2:]:
            n, d = l.split(':', 1); n = n.strip()
            if n == 'lo' or n.startswith(('veth', 'docker', 'br-')): continue
            v = d.split(); rx += int(v[0]); tx += int(v[8])
    except Exception: return None
    out = {'rx': rx, 'tx': tx, 'rx_bps': None, 'tx_bps': None}
    try:
        t0, r0, x0 = [int(x) for x in open(S + '/net.prev').read().split()]
        if 0 < now - t0 <= 600 and rx >= r0 and tx >= x0: out['rx_bps'] = (rx - r0) // (now - t0); out['tx_bps'] = (tx - x0) // (now - t0)
    except Exception: pass
    try: open(S + '/net.prev', 'w').write('%d %d %d' % (now, rx, tx))
    except Exception: pass
    return out
def status():
    c = conf(); now = int(time.time())
    mem = {}
    for l in open('/proc/meminfo'):
        k, v = l.split(':', 1); mem[k] = int(v.split()[0]) * 1024
    du = shutil.disk_usage('/')
    out = {'time': now, 'host': socket.gethostname(), 'domain': c.get('DOMAIN', ''), 'role': c.get('ROLE', ''),
           'os': next((l.split('=', 1)[1].strip().strip('"') for l in open('/etc/os-release') if l.startswith('PRETTY_NAME=')), ''),
           'uptime': int(float(open('/proc/uptime').read().split()[0])), 'load': [float(x) for x in open('/proc/loadavg').read().split()[:3]],
           'cpus': os.cpu_count(), 'mem': {'total': mem.get('MemTotal', 0), 'avail': mem.get('MemAvailable', 0)},
           'swap': {'total': mem.get('SwapTotal', 0), 'free': mem.get('SwapFree', 0)},
           'disk': {'total': du.total, 'used': du.used, 'free': du.free}, 'disks': disks(c),
           'services': [{'name': n, 'active': active(n)} for n in SERVICES if exists(n) and svc_wanted(n)], 'cron': [], 'backups': [], 'versions': {}}
    out['net'] = net_stat(now)
    for f in sorted(glob.glob(S + '/cron-*.status')):
        try: t, rc = open(f).read().split(); out['cron'].append({'name': os.path.basename(f)[5:-7], 'time': int(t), 'rc': int(rc)})
        except Exception: pass
    bk = sorted(glob.glob('/var/backups/ghostnode/*'), key=os.path.getmtime, reverse=True)[:10]
    out['backups'] = [{'name': os.path.basename(b), 'size': os.path.getsize(b) if os.path.isfile(b) else 0, 'time': int(os.path.getmtime(b))} for b in bk]
    for k, d in (('webseite', c.get('WEB_DIR', '/var/www/ghostnode')), ('bot', '/opt/ghostnode/discord-bot'), ('hyperate', '/opt/ghostnode/src/vrc_nexus'),
                 ('installer', os.path.dirname(os.path.dirname(ROOT_SCRIPT)))):
        v = gitv(d)
        if v: out['versions'][k] = v
    dom = c.get('DOMAIN', '')
    for cert in ['/etc/letsencrypt/live/%s/fullchain.pem' % dom, '/etc/ghostnode/tls/fullchain.pem']:
        if os.path.exists(cert):
            rc, o = sh(['openssl', 'x509', '-enddate', '-noout', '-in', cert], 10)
            m = re.search(r'notAfter=(.*)', o)
            if m:
                rc2, o2 = sh(['date', '-d', m.group(1).strip(), '+%s'], 5)
                if rc2 == 0: out['cert'] = {'until': int(o2.strip()), 'file': cert}
            break
    # Paket-Updates nur alle 30 min zählen (apt ist langsam)
    cache = S + '/apt-upgradable'
    if not os.path.exists(cache) or now - os.path.getmtime(cache) > 1800:
        rc, o = sh(['apt-get', '-s', '-q', 'upgrade'], 120)
        open(cache, 'w').write(str(len([l for l in o.splitlines() if l.startswith('Inst ')])) if rc == 0 else '')
    try: out['apt_upgradable'] = int(open(cache).read() or -1)
    except Exception: pass
    try: out['cronlog'] = open('/var/log/ghostnode-cron.log').read().splitlines()[-25:]
    except Exception: out['cronlog'] = []
    out['reboot_required'] = os.path.exists('/var/run/reboot-required')
    try:   # Gameserver-Panel (Pelican): Versionen vom Root-Script, Dienste live
        p = json.load(open(S + '/pelican.json'))
        if p.get('installed'):
            p['queue'] = active('pelican-queue')
            p['wings'] = active('pelican-wings') if exists('pelican-wings') else None
            fu = str(p.get('fpm_unit', ''))
            p['fpm'] = active(fu) if re.fullmatch(r'php[0-9.]+-fpm', fu) else None
            out['pelican'] = p
    except Exception: pass
    try:   # Mastodon (optional): Stand vom Root-Script, Container live (Docker Compose, Projekt ghostnode-mastodon)
        m = json.load(open(S + '/mastodon.json'))
        if m.get('installed'):
            rc, o = sh(['docker', 'ps', '-a', '--filter', 'label=com.docker.compose.project=ghostnode-mastodon', '--format', '{{.Label "com.docker.compose.service"}} {{.State}}'], 10)
            m['containers'] = {} if rc else {l.split()[0]: l.split()[1] == 'running' for l in o.splitlines() if len(l.split()) == 2}
            m['unit'] = active('ghostnode-mastodon') if exists('ghostnode-mastodon') else None
            out['mastodon'] = m
    except Exception: pass
    try:   # 9.7: Mailserver (ghostnode mail …): Stand vom Root-Script + Dienste, Warteschlange, Zahlen der letzten 24 h
        mi = mail_info()
        if mi: out['mail'] = mi
    except Exception: pass
    try: out['cloud'] = cloud_info()
    except Exception as e: out['cloud'] = {'configured': False, 'error': str(e)[:200]}
    try: out['backup'] = backup_info()   # 💾 Backup-Bereich: Archive (Name/Größe/Zeit), Hooks, Verschlüsselung
    except Exception as e: out['backup'] = {'error': str(e)[:200]}
    try: out['seal_pub'] = seal_pub()   # 💾 öffentlicher Schlüssel für S3-Zugänge aus der Zentrale (privat nur root)
    except Exception: out['seal_pub'] = ''
    out['otp'] = os.path.exists(OTP_KEY)   # 9.6: Webseite zeigt das Feld „Server-Code“ nur, wenn der Agent ihn auch verlangt
    try: out['ssh'] = ssh_info()
    except Exception as e: out['ssh'] = {'error': str(e)[:200]}
    try: out['f2b'] = f2b_info()
    except Exception: out['f2b'] = []
    rc, o = sh(['ufw', 'status'], 10)
    out['ufw'] = o.strip().splitlines()[:40] if rc == 0 else []
    try:   # 9.8: eigene Freigaben (ghostnode firewall) + geschützte Ports
        fw = fw_info(out['ufw'])
        if fw: out['firewall'] = fw
    except Exception: pass
    try: out['procs'] = procs_snapshot()
    except Exception as e: out['procs'] = {'error': str(e)[:200]}
    try:   # 🔄 Updates (Block „gn-versionen“): Ergebnis der täglichen Prüfung – nur Anzeige, installiert wird nur von Hand
        out.update(ver_info())
    except Exception: pass
    tmp = S + '/status.json.tmp'
    with open(tmp, 'w') as f: json.dump(out, f)
    os.chmod(tmp, 0o640); os.chown(tmp, 0, grp.getgrnam(APP_GROUP).gr_gid); os.replace(tmp, S + '/status.json')
# 9.8: Firewall (Admin → Server → 🧱 Firewall). Die Webseite darf nur genau diese Formen anfragen; das Root-Script prüft alles noch einmal.
#   fw_open    „PORT[-PORT]/PROTO[,…] QUELLE [KOMMENTAR]“  (PROTO tcp|udp|beide, QUELLE „-“ = alle oder Adresse/Netz, höchstens 6 Angaben)
#   fw_close   „PORT[-PORT]/PROTO QUELLE“
#   fw_pelican „an“|„aus“
FW_STATE = S + '/firewall.json'; FW_CONF = '/etc/ghostnode/firewall.conf'
FW_SPEC = r'[1-9][0-9]{0,4}(?:-[1-9][0-9]{0,4})?/(?:tcp|udp|beide)'
FW_SRC = r'-|[0-9A-Fa-f.:]{2,39}(?:/[0-9]{1,3})?'
FW_CMT = r'[A-Za-z0-9 äöüÄÖÜß._:()-]{1,60}'
FW_OPEN_RE = re.compile(r'(%s(?:,%s){0,5}) (%s)(?: (%s))?' % (FW_SPEC, FW_SPEC, FW_SRC, FW_CMT))
FW_CLOSE_RE = re.compile(r'(%s) (%s)' % (FW_SPEC, FW_SRC))
def fw_spec_ok(spec):
    port = spec.split('/')[0]; a, dash, b = port.partition('-'); a = int(a); b = int(b) if dash else a
    return 1 <= a <= 65535 and b <= 65535 and (not dash or (a < b and b - a + 1 <= 1000))
def fw_src_ok(src):
    if src == '-': return True
    try: return ipaddress.ip_network(src, strict=False).prefixlen > 0
    except ValueError: return False
def fw_args(act, arg):
    # → Argumente für „ghostnode firewall …“ oder None (ungültig) – nie über eine Shell
    if act == 'fw_pelican': return ['pelican', arg] if arg in ('an', 'aus') else None
    m = (FW_OPEN_RE if act == 'fw_open' else FW_CLOSE_RE).fullmatch(arg) if act in ('fw_open', 'fw_close') else None
    if not m: return None
    specs, src = m.group(1).split(','), m.group(2)
    if not all(fw_spec_ok(x) for x in specs) or not fw_src_ok(src): return None
    if act == 'fw_close': return ['zu', specs[0], '--von=' + src]
    c = m.group(3) or ''
    if len(c.encode('utf-8')) > 60 or c != c.strip() or '  ' in c: return None
    return ['auf', ','.join(specs), '--von=' + src] + (['--kommentar=' + c] if c else [])
FW_RX = {'proto': r'tcp|udp|both', 'port': r'[1-9][0-9]{0,4}(?:-[1-9][0-9]{0,4})?', 'src': r'any|[0-9A-Fa-f.:]{2,39}(?:/[0-9]{1,3})?',
         'origin': r'manual|pelican:[0-9a-f-]{1,36}', 'comment': r'[A-Za-z0-9 äöüÄÖÜß._:()-]{0,60}'}
def fw_info(ufw_lines):
    # Stand von „ghostnode firewall“ (firewall.json) – nur geprüfte Felder; ufw an/aus live aus „ufw status“
    f = json.load(open(FW_STATE, encoding='utf-8'))
    if not isinstance(f, dict): return None
    ok = lambda r: isinstance(r, dict) and all(re.fullmatch(v, str(r.get(k, ''))) for k, v in FW_RX.items())
    rules = [{k: str(r.get(k, '')) for k in FW_RX} for r in (f.get('rules') or [])[:500] if ok(r)]
    prot = [{'port': str(p.get('port')), 'label': re.sub(r'[^A-Za-z0-9 ._:(),-]', '', str(p.get('label', '')))[:40]}
            for p in (f.get('protected') or [])[:40] if isinstance(p, dict) and re.fullmatch(FW_RX['port'], str(p.get('port', '')))]
    ls = f.get('last_sync'); ch = f.get('changes')
    return {'rules': rules, 'protected': prot, 'pelican_auto': f.get('pelican_auto') is True, 'pelican': f.get('pelican') is True,
            'ufw': f.get('ufw') if f.get('ufw') in (True, False) else None, 'docker': f.get('docker') is True, 'jump': f.get('jump') is True,
            'ok': f.get('ok') is True, 'changes': ch if isinstance(ch, int) else 0, 'last_sync': ls if isinstance(ls, int) else 0,
            'notes': [re.sub(r'[^\w .:()/,-]', '', str(x))[:200] for x in (f.get('notes') or [])[:10]],
            'ufw_active': bool(ufw_lines) and ufw_lines[0].strip() == 'Status: active'}
def fw_auto_on():
    # Pelican-Automatik: Standard an, sobald Pelican eingerichtet ist („ghostnode firewall pelican aus“ schaltet ab)
    if not os.path.exists('/etc/ghostnode/pelican.conf'): return False
    v = ''
    try:
        for l in open(FW_CONF):
            m = re.fullmatch(r"FW_PELICAN='([01])'", l.strip())
            if m: v = m.group(1)
    except FileNotFoundError: pass
    return v != '0'
def fw_tick():
    # jede Minute im Hintergrund „ghostnode firewall tick“ – das Root-Script wendet nur an, wenn sich die Zuweisungen geändert haben
    if not (fw_auto_on() or os.path.exists(S + '/firewall-pelican.hash')): return False
    subprocess.Popen(['bash', ROOT_SCRIPT, 'firewall', 'tick'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
SECRET_MASK = re.compile(r"(?i)(pass(?:wor[dt])?|passwd|supw|secret|geheimnis|token|api[-_]?key)([^\n=:]{0,40}?)(\sset to\s|\s*[=:]\s*)(['\"]?)([^\s'\",;]{6,})")
IPRE = re.compile(r'^([0-9]{1,3}\.){3}[0-9]{1,3}$|^[0-9a-fA-F:]{2,39}$')
def special_action(act, arg):
    # nur diese Aufträge mit Argument – jedes Argument wird streng geprüft, nie an eine Shell gegeben
    if act == 'ssh_key_add':
        if not KEYRE.match(arg.strip()): return (['sh', '-c', 'echo "Ungültiger SSH-Schlüssel (erwartet: ssh-ed25519 AAAA… Name)"; exit 1'], 10)
        return ([sys.executable, __file__, '--key-add', arg.strip()], 30)
    if act == 'ssh_key_del':
        if not re.fullmatch(r'SHA256:[A-Za-z0-9+/]{43}', arg): return (['sh', '-c', 'echo "Ungültiger Fingerabdruck"; exit 1'], 10)
        return ([sys.executable, __file__, '--key-del', arg], 30)
    if act == 'ssh_password':
        if arg not in ('on', 'off'): return (['sh', '-c', 'exit 1'], 5)
        return ([sys.executable, __file__, '--ssh-password', arg], 60)
    if act == 'f2b_unban':
        if not IPRE.match(arg): return (['sh', '-c', 'echo "Ungültige IP"; exit 1'], 5)
        return (['fail2ban-client', 'unban', arg], 30)
    if act == 'logs':
        if arg not in SERVICES: return (['sh', '-c', 'echo "Unbekannter Dienst"; exit 1'], 5)
        if arg == 'apache2': return (['tail', '-n', '80', '/var/log/apache2/ghostnode-error.log'], 20)
        return (['journalctl', '-u', unit(arg), '-n', '80', '--no-pager', '-o', 'short-iso'], 30)
    if act in ('pel_local_login', 'mstdn_local_login'):   # eigene Anmeldung ein-/ausblenden: „an“ = Name+Passwort zeigen (= SSO-Automatik aus)
        if arg not in ('an', 'aus'): return (['sh', '-c', 'echo "Ungültige Angabe (an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'pelican' if act == 'pel_local_login' else 'mastodon', 'sso', 'aus' if arg == 'an' else 'an'], 180)
    if act == 'mail_server':   # 9.7: öffentlicher Mailserver an/aus (ghostnode mail an|aus) – nur diese zwei Werte
        if arg not in ('an', 'aus'): return (['sh', '-c', 'echo "Ungültige Angabe (an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'mail', arg, '--yes'], 900)
    if act in ('fw_open', 'fw_close', 'fw_pelican'):   # 9.8: Firewall – nur streng geprüfte Ports/Quellen, Argumente einzeln (keine Shell)
        a = fw_args(act, arg)
        if a is None: return (['sh', '-c', 'echo "Ungültige Firewall-Angabe"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'firewall'] + a + ['--yes'], 300)
    if act in ('cloud_test', 'cloud_upload'):   # 💾 Backup: ein eingerichtetes Ziel testen / neuestes verschlüsseltes Backup hochladen
        if not cloud_name_known(arg): return (['sh', '-c', 'echo "Unbekanntes Cloud-Ziel"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'test' if act == 'cloud_test' else 'jetzt', arg], 900 if act == 'cloud_test' else 7200)
    if act == 'cloud_toggle':   # „NAME an|aus“ – Einrichten (Zugang) bleibt im Terminal
        p = arg.split(' ')
        if len(p) != 2 or p[1] not in ('an', 'aus') or not cloud_name_known(p[0]): return (['sh', '-c', 'echo "Ungültige Angabe (NAME an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', p[1], p[0]], 300)
    if act == 'cloud_add':   # „NAME sftp host=… user=… [port=…] dir=… keep=… [bw=…]“ | „NAME s3 endpoint=… [region=…] dir=… keep=… [bw=…] [lock=…]“ (+ Umschlag)
        p = arg.split(' ')
        if len(p) < 4 or not cloud_name_free(p[0]) or p[1] not in ('sftp', 's3'): return (['sh', '-c', 'echo "Ungültige Angabe (neues Ziel)"; exit 1'], 5)
        allowed, need = (('host', 'user', 'port', 'dir', 'keep', 'bw'), ('host', 'user', 'dir', 'keep')) if p[1] == 'sftp' else (('endpoint', 'region', 'dir', 'keep', 'bw', 'lock'), ('endpoint', 'dir', 'keep'))
        o = cloud_kv(p[2:], allowed)
        if o is None or any(k not in o for k in need): return (['sh', '-c', 'echo "Ungültige Angabe (neues Ziel)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'neu', p[0], '--typ=' + p[1]] + cloud_flags(o) + (['--zugang-stdin'] if p[1] == 's3' else []) + ['--yes'], 900)
    if act == 'cloud_edit':   # „NAME [dir=…] [keep=…] [bw=…] [lock=…] [an=0|1]“ – nur vorhandene Ziele
        p = arg.split(' ')
        o = cloud_kv(p[1:], ('dir', 'keep', 'bw', 'lock', 'an')) if len(p) >= 2 and cloud_name_known(p[0]) else None
        if not o: return (['sh', '-c', 'echo "Ungültige Angabe (Ziel ändern)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'aendern', p[0]] + cloud_flags(o) + ['--yes'], 300)
    if act == 'cloud_remove':   # „NAME“ oder „NAME zugang“ (Zugang + eigener SSH-Schlüssel löschen) – Backups in der Cloud bleiben
        p = arg.split(' ')
        if len(p) not in (1, 2) or not cloud_name_known(p[0]) or (len(p) == 2 and p[1] != 'zugang'): return (['sh', '-c', 'echo "Ungültige Angabe (Ziel entfernen)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'entfernen', p[0], '--yes'] + (['--zugang-loeschen'] if len(p) == 2 else []), 300)
    if act == 'cloud_list':   # Backups im Ziel auflisten (nur Namen/Größen/Zeiten → status.json)
        if not cloud_name_known(arg): return (['sh', '-c', 'echo "Unbekanntes Cloud-Ziel"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'liste', arg], 600)
    if act == 'cloud_wipe':   # alle Ziele aus + ALLE Zugänge löschen (rclone.conf, eigene SSH-Schlüssel) – nur mit „alle“
        if arg != 'alle': return (['sh', '-c', 'echo "Ungültige Angabe"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'aus', '--zugang-loeschen', '--yes'], 300)
    if act == 'backup_plan':   # „tage=N zeit=HH:MM“ (eins oder beides)
        o = {}
        for tkn in arg.split(' '):
            k, sep, v = tkn.partition('=')
            if not sep or k in o or k not in ('tage', 'zeit'): return (['sh', '-c', 'echo "Ungültige Angabe (tage=N zeit=HH:MM)"; exit 1'], 5)
            o[k] = v
        if not o or ('tage' in o and not (re.fullmatch(r'[1-9][0-9]{0,2}', o['tage']) and 3 <= int(o['tage']) <= 365)) \
                or ('zeit' in o and not re.fullmatch(r'([01][0-9]|2[0-3]):[0-5][0-9]', o['zeit'])):
            return (['sh', '-c', 'echo "Ungültige Angabe (tage=3–365, zeit=HH:MM)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'backup', 'einstellen'] + ['--%s=%s' % (k, o[k]) for k in sorted(o)], 120)
    if act == 'apt_upgrade': return (['sh', '-c', 'export DEBIAN_FRONTEND=noninteractive; apt-get update -q && apt-get -y -q -o Dpkg::Options::=--force-confold upgrade'], 1800)
    if act == 'reboot': return (['shutdown', '-r', '+1', 'GhostNode: Neustart aus dem Admin-Panel'], 30)
    return None
def key_add(line):
    os.makedirs('/root/.ssh', mode=0o700, exist_ok=True)
    have = open(AK).read() if os.path.exists(AK) else ''
    if line.split()[1] in have: print('Schlüssel ist schon eingetragen.'); return 0
    with open(AK, 'a') as f: f.write(('' if not have or have.endswith('\n') else '\n') + line + '\n')
    os.chmod(AK, 0o600); print('✔ SSH-Schlüssel hinzugefügt.'); return 0
def key_del(fp):
    if not os.path.exists(AK): print('Keine Schlüssel.'); return 1
    keep, gone = [], 0
    for l in open(AK).read().splitlines():
        tmp = S + '/.k'; open(tmp, 'w').write(l + '\n'); rc, o = sh(['ssh-keygen', '-lf', tmp], 10); os.unlink(tmp)
        if rc == 0 and fp in o.split(): gone += 1; continue
        keep.append(l)
    if not gone: print('Schlüssel nicht gefunden.'); return 1
    if not [l for l in keep if KEYRE.match(l.strip())] and sshd_opt('passwordauthentication') == 'no':
        print('Abgelehnt: das ist der letzte Schlüssel und Passwort-Login ist aus – du würdest dich aussperren.'); return 1
    open(AK, 'w').write('\n'.join(keep) + ('\n' if keep else '')); print('✔ SSH-Schlüssel entfernt.'); return 0
def ssh_password(mode):
    if mode == 'off' and not [k for k in keys()]:
        print('Abgelehnt: erst einen SSH-Schlüssel hinterlegen – sonst sperrst du dich aus.'); return 1
    d = '/etc/ssh/sshd_config.d'; os.makedirs(d, exist_ok=True); f = d + '/10-ghostnode.conf'
    open(f, 'w').write('# erzeugt von ghostnode-agent (Admin → Server)\nPasswordAuthentication %s\nKbdInteractiveAuthentication no\n' % ('yes' if mode == 'on' else 'no'))
    rc, o = sh(['sshd', '-t'], 10)
    if rc: os.unlink(f); print('sshd-Konfiguration fehlerhaft – zurückgenommen: ' + o[-300:]); return 1
    unitn = 'ssh' if os.path.exists('/lib/systemd/system/ssh.service') else 'sshd'
    sh(['systemctl', 'reload', unitn], 20)
    print('✔ Passwort-Login per SSH ist jetzt ' + ('an' if mode == 'on' else 'aus (nur noch mit Schlüssel)') + '.'); return 0
# Superuser → Admin im Gameserver-Panel / in Mastodon (über die GhostNode-Anmeldung): alle SSO_SYNC_EVERY Sekunden im Hintergrund
# „ghostnode sso admin-sync“ starten (nur, wenn eines der beiden eingerichtet ist; ein Lauf zur Zeit – Sperre im Root-Script).
SSO_SYNC_EVERY = 600; SSO_SYNC_MARK = S + '/.sso-admin-sync'
def sso_admin_tick(now=None):
    now = time.time() if now is None else now
    if not (os.path.exists('/etc/ghostnode/pelican.conf') or os.path.exists('/etc/ghostnode/mastodon.conf')): return False
    try:
        if now - os.path.getmtime(SSO_SYNC_MARK) < SSO_SYNC_EVERY: return False
    except FileNotFoundError: pass
    open(SSO_SYNC_MARK, 'w').close(); os.utime(SSO_SYNC_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'sso', 'admin-sync'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: Panel-Grenzen je Rolle (Block „gn-pellimits“): jede Minute „ghostnode pelican grenzen auto“ – das Root-Script fragt die Webseite
# und bootet das Panel nur, wenn sich der Soll-Stand geändert hat (Hash) oder der letzte volle Abgleich zu alt ist.
PLIM_EVERY = 55; PLIM_MARK = S + '/.pellimits-tick'
def plim_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/pelican.conf'): return False
    try:
        if now - os.path.getmtime(PLIM_MARK) < PLIM_EVERY: return False
    except FileNotFoundError: pass
    open(PLIM_MARK, 'w').close(); os.utime(PLIM_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'pelican', 'grenzen', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: Mastodon (Block „gn-mastodon“): jede Minute „ghostnode mastodon auto“ – Rollen (Hash, spätestens alle 5 Minuten), Löschfristen gesperrter
# Konten, IFTAS-Sperrliste (höchstens alle 24 h). Das Root-Script prüft selbst, ob es etwas zu tun gibt.
MSR_EVERY = 55; MSR_MARK = S + '/.mastodon-tick'
# 🔄 Updates (Block „gn-versionen“): einmal am Tag „ghostnode versionen pruefen --leise“ – NUR prüfen (Quellen lesen, Zwischenspeicher
# schreiben, Sicherheitsupdates ins Ereignis-Log). Aktualisieren geht ausschließlich von Hand im Terminal (ghostnode versionen update …).
VER_EVERY = 86400; VER_MARK = S + '/.versionen-tick'; VER_JSON = S + '/versionen.json'
VER_TOOL_IDS = ('mastodon', 'mailcow', 'pelican-panel', 'pelican-wings', 'composer', 'phpmyadmin', 'roundcube', 'rclone')
def ver_tick(now=None):
    now = time.time() if now is None else now
    try:
        if now - os.path.getmtime(VER_MARK) < VER_EVERY: return False
    except FileNotFoundError: pass
    open(VER_MARK, 'w').close(); os.utime(VER_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'versionen', 'pruefen', '--leise'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
def ver_info():
    # → {'available_updates': [...], 'versions_checked': ts} aus dem Zwischenspeicher des Root-Scripts (nur bekannte Felder, geprüft)
    j = json.load(open(VER_JSON))
    items = []
    for t in j.get('tools', [])[:20]:
        if not isinstance(t, dict) or t.get('tool') not in VER_TOOL_IDS or t.get('update') is not True: continue
        v = {k: str(t.get(k, ''))[:40] for k in ('tool', 'installed', 'pinned', 'newest')}
        if not all(re.fullmatch(r'[A-Za-z0-9._-]{0,40}', x) for x in v.values()): continue
        v['security'] = t.get('security') if t.get('security') in ('ja', 'nein', 'unbekannt') else 'unbekannt'
        v['major'] = t.get('major') is True; v['present'] = t.get('present') is True
        items.append(v)
    return {'available_updates': items, 'versions_checked': int(j.get('checked', 0))}
def msr_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/mastodon.conf'): return False
    try:
        if now - os.path.getmtime(MSR_MARK) < MSR_EVERY: return False
    except FileNotFoundError: pass
    open(MSR_MARK, 'w').close(); os.utime(MSR_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'mastodon', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: Profilbilder (Block „gn-avatar“): jede Minute „ghostnode avatare auto“ – das Root-Script fragt die Webseite und gleicht nur ab,
# wenn sich die Liste geändert hat (Hash) oder der letzte volle Abgleich älter als 10 Minuten ist (Änderungen direkt in Mastodon).
AVS_EVERY = 55; AVS_MARK = S + '/.avatar-tick'
def avs_tick(now=None):
    now = time.time() if now is None else now
    if not (os.path.exists('/etc/ghostnode/pelican.conf') or os.path.exists('/etc/ghostnode/mastodon.conf')): return False
    try:
        if now - os.path.getmtime(AVS_MARK) < AVS_EVERY: return False
    except FileNotFoundError: pass
    open(AVS_MARK, 'w').close(); os.utime(AVS_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'avatare', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: GhostNode-Bann (Block „gn-bann“): jede Minute „ghostnode bann auto“ – holt fällige Mastodon-Aufträge der Webseite (nur mit Mastodon)
BANN_EVERY = 55; BANN_MARK = S + '/.bann-tick'
def bann_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/mastodon.conf'): return False
    try:
        if now - os.path.getmtime(BANN_MARK) < BANN_EVERY: return False
    except FileNotFoundError: pass
    open(BANN_MARK, 'w').close(); os.utime(BANN_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'bann', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
def requests():
    lock = open('/run/ghostnode-agent.lock', 'w')
    try: fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError: return   # ein Auftrag läuft noch
    gid = grp.getgrnam(APP_GROUP).gr_gid
    for f in sorted(glob.glob(REQ + '/*.json'), key=lambda x: os.lstat(x).st_mtime):
        # 9.4: nur echte, kleine Dateien (keine Links), Felder streng geprüft
        try:
            fd = os.open(f, os.O_RDONLY | os.O_NOFOLLOW | getattr(os, 'O_NONBLOCK', 0)); st = os.fstat(fd)
            raw = os.read(fd, 8192) if stat.S_ISREG(st.st_mode) and st.st_size <= 8192 else b''; os.close(fd)
            r = json.loads(raw.decode('utf-8')) if raw else None
        except Exception: r = None
        try: os.unlink(f)
        except Exception: pass
        if not isinstance(r, dict): continue
        rid, act, by, arg, otp = str(r.get('id', '')), str(r.get('action', '')), str(r.get('by', ''))[:60], str(r.get('arg', ''))[:1200], str(r.get('otp', ''))[:6]
        seal = r.get('seal') if act == 'cloud_add' else None   # verschlüsselter S3-Zugang – nie in results/ oder ins Protokoll
        try: ts = float(r.get('ts', 0))
        except Exception: ts = 0
        if not re.fullmatch(r'[0-9a-f]{16}', rid) or not re.fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', act) or abs(time.time() - ts) > 900: continue
        by = re.sub(r'[^\w .@-]', '?', by)
        special = special_action(act, arg)
        if special is not None: cmd, t = special
        elif act.startswith('restart:') and act[8:] in SERVICES: cmd, t = ['systemctl', 'restart', unit(act[8:])] if os.path.isdir('/run/systemd/system') else ['service', unit(act[8:]), 'restart'], 120
        elif act in ACTIONS: cmd, t = ACTIONS[act]
        else: log('abgelehnt (unbekannt) %s von %s' % (act, by)); continue
        res = RES + '/' + rid + '.json'
        ok, why = superuser_ok(by)   # 9.5.3: jeder Auftrag nur von Superusern (ghostnode superuser @name)
        if ok and act not in PLAIN:
            ok, why = otp_check(otp)   # optionaler Server-Code (ghostnode agent-2fa)
        if ok and act in NEED_OTP and not os.path.exists(OTP_KEY):   # 💾 neue Ziele / alle Zugänge löschen: nur mit Server-Code (prüft root selbst)
            ok, why = False, 'Neue Cloud-Ziele und „alle Zugänge löschen“ gehen aus der Zentrale nur mit eingerichtetem Server-Code – auf dem Server: ghostnode agent-2fa'
        if not ok:
            log('abgelehnt %s von %s: %s' % (act, by, why))
            d = {'id': rid, 'action': act, 'arg': ('' if act == 'ssh_key_add' else arg[:100]), 'by': by, 'started': int(time.time()), 'finished': int(time.time()), 'rc': 1, 'state': 'abgelehnt', 'out': why}
            with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
            os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
            continue
        inp = None
        if '--zugang-stdin' in cmd:
            inp = seal_open(seal, rid, arg.split(' ')[0])
            if inp is None:
                log('abgelehnt %s von %s: Zugangsdaten nicht lesbar' % (act, by))
                d = {'id': rid, 'action': act, 'arg': arg[:100], 'by': by, 'started': int(time.time()), 'finished': int(time.time()), 'rc': 1, 'state': 'abgelehnt',
                     'out': 'Zugangsdaten nicht lesbar (Umschlag fehlt, abgelaufen oder gehört nicht zu diesem Auftrag) – bitte erneut eingeben.'}
                with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
                os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
                continue
        seal = None
        log('ausgeführt %s von %s' % (act, by))
        def write(d):
            with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
            os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
        d = {'id': rid, 'action': act, 'arg': ' '.join(arg.split()[2:])[:100] if act == 'ssh_key_add' else arg[:100], 'by': by, 'started': int(time.time()), 'state': 'läuft'}; write(d)
        rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-' + act.replace(':', '-')] + cmd, t, inp)
        inp = None
        log('fertig %s rc=%s' % (act, rc))
        o = SECRET_MASK.sub(r'\1\2\3\4•••', re.sub(r'\x1b\[[0-9;]*m', '', o))   # nie Passwörter/Schlüssel in results/ (für die Webseite lesbar)
        d.update({'finished': int(time.time()), 'rc': rc, 'state': 'ok' if rc == 0 else 'Fehler', 'out': '\n'.join(o.splitlines()[-60:])}); write(d)
    for f in glob.glob(RES + '/*.json'):
        if time.time() - os.path.getmtime(f) > 7 * 86400: os.unlink(f)
if __name__ == '__main__':
    if len(sys.argv) == 3 and sys.argv[1] == '--key-add': sys.exit(key_add(sys.argv[2]))
    if len(sys.argv) == 3 and sys.argv[1] == '--key-del': sys.exit(key_del(sys.argv[2]))
    if len(sys.argv) == 3 and sys.argv[1] == '--ssh-password': sys.exit(ssh_password(sys.argv[2]))
    try: status()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + repr(e) + '\n')
    try: sso_admin_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'sso: ' + repr(e) + '\n')
    try: fw_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'fw: ' + repr(e) + '\n')
    try: plim_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'pellimits: ' + repr(e) + '\n')
    try: avs_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'avatare: ' + repr(e) + '\n')
    try: bann_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'bann: ' + repr(e) + '\n')
    try: msr_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'mastodon: ' + repr(e) + '\n')
    try: ver_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'versionen: ' + repr(e) + '\n')
    requests()
EOF2
    chmod 700 /usr/local/sbin/ghostnode-agent
    {
        echo "# erzeugt von ghostnode-root.sh – Übersicht: $(readlink -f "$0") crons"; echo "SHELL=/bin/sh"; echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
        if want web; then echo "*/5 * * * * root ghostnode-run aufgaben runuser -u $APP_USER -- /usr/local/sbin/ghostnode-cron"; fi
        echo "*/5 * * * * root ghostnode-run waechter /usr/local/sbin/ghostnode-watchdog"
        echo "* * * * * root /usr/local/sbin/ghostnode-agent >/dev/null 2>&1"
        echo "$(bk_cron_spec) root ghostnode-run backup /usr/local/sbin/ghostnode-backup"   # Uhrzeit: ghostnode backup einstellen --zeit=HH:MM
        # 9.4: Auto-Update nur mit eingerichteter Signaturprüfung (sonst nur „ghostnode update“ von Hand)
        if [ "${AUTO_UPDATE:-1}" = 1 ] && signing_configured; then echo "41 4 * * * root ghostnode-run update bash $(readlink -f "$0") update --yes --auto"; fi
    } > /etc/cron.d/ghostnode
    printf '/var/log/ghostnode-cron.log {\n    weekly\n    rotate 8\n    compress\n    missingok\n    notifempty\n}\n' > /etc/logrotate.d/ghostnode-cron
    chmod 644 /etc/cron.d/ghostnode
    svc enable cron
    # Webseite auf „echten Cron“ stellen (nur möglich, wenn die Datenbank schon erreichbar ist)
    if ! want web; then ok "Webseiten-Aufgaben laufen auf Plesk (dort: Geplante Aufgaben → php cron.php alle 5 min)"
    elif runuser -u "$APP_USER" -- php -r 'chdir($argv[1]); $_SERVER["REMOTE_ADDR"]="127.0.0.1"; require "inc/core/pages.php"; set_setting("tasks_mode","cron"); echo "ok";' "$WEB_DIR" 2>/dev/null | grep ok >/dev/null; then
        ok "Aufgaben alle 5 min per Cron, Webseite steht auf „echter Cron“"
    else
        warn "Aufgabenplaner der Seite noch nicht umgestellt – nach dem ersten Login: Admin → System → Aufgaben → Modus „Cron“."
    fi
    ok "Backup täglich $(bk_conf_load; echo "$BACKUP_TIME") nach /var/backups/ghostnode ($(bk_conf_load; echo "$BACKUP_KEEP_DAYS") Tage)$(_cl=$(cloud_enabled_names 2>/dev/null | tr '\n' ' '); [ -n "$_cl" ] && echo " + Cloud-Kopie (Ziele: ${_cl% })")"
    ok "Wächter alle 5 min (Neustart nach 2 Fehlschlägen)$([ "${AUTO_UPDATE:-1}" = 1 ] && signing_configured && echo ", Auto-Update (nur signierte Versionen) täglich 04:41")"
    signing_configured || warn "Auto-Update ist aus, bis Signaturschlüssel eingerichtet sind ($UPDATE_SIGNERS) – Anleitung: server/SECURITY.md. Bis dahin: ghostnode update von Hand."
    [ -s "$BACKUP_RECIPIENTS" ] || warn "Backups sind noch unverschlüsselt – öffentlichen age-Schlüssel in $BACKUP_RECIPIENTS eintragen (Anleitung: server/SECURITY.md)."
    ok "Übersicht: $0 crons · Protokoll: /var/log/ghostnode-cron.log"
}
# ---------------------------------------------------------------- eigene Skripte (server/scripts → Server)
SCRIPTS_DST=${GN_SCRIPTS_DST:-/opt/ghostnode/scripts}; SCRIPTS_BIN=${GN_SCRIPTS_BIN:-/usr/local/bin}; SCRIPTS_CRON=${GN_SCRIPTS_CRON:-/etc/cron.d/ghostnode-scripts}; SCRIPTS_STATE=${GN_SCRIPTS_STATE:-/var/lib/ghostnode}
scripts_src() { echo "$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/scripts"; }
script_meta() { sed -n "s/^#[[:space:]]*gn-$2:[[:space:]]*//p" "$1" | head -1; }   # script_meta DATEI schlüssel → Wert aus „# gn-schlüssel: …“
scripts_sync() {   # Skripte aus dem Git-Ordner server/scripts installieren, Befehle gn-NAME, Cron und Einmal-Ausführung
    local src; src=$(scripts_src)
    step "Eigene Skripte (server/scripts)"
    [ -d "$src" ] || { ok "kein Ordner $src – nichts zu tun"; return 0; }
    install -d -m 0755 "$SCRIPTS_DST" "$SCRIPTS_STATE"
    local f name n=0 bad=0 cron="" state=$SCRIPTS_STATE/scripts.done keep=" "
    touch "$state"; chmod 600 "$state"
    for f in "$src"/*; do
        [ -f "$f" ] || continue
        name=$(basename "$f")
        case "$name" in _*|*.md|*.txt|README*) continue ;; esac          # _name = ausgeschaltet, Doku wird übersprungen
        [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || { warn "übersprungen (Name): $name"; bad=$((bad+1)); continue; }
        [ -L "$f" ] && { warn "übersprungen (symbolischer Link): $name"; bad=$((bad+1)); continue; }
        case "$name" in
            *.sh) bash -n "$f" 2>/dev/null || { warn "Syntaxfehler – nicht installiert: $name (bash -n $f)"; bad=$((bad+1)); continue; } ;;
            *.py) python3 -m py_compile "$f" 2>/dev/null || { warn "Syntaxfehler – nicht installiert: $name"; bad=$((bad+1)); continue; } ;;
        esac
        head -1 "$f" | grep -q '^#!' || { warn "übersprungen (erste Zeile braucht #!/bin/bash o. ä.): $name"; bad=$((bad+1)); continue; }
        install -m 0755 "$f" "$SCRIPTS_DST/$name"
        local cmd="gn-${name%.*}"
        ln -sfn "$SCRIPTS_DST/$name" "$SCRIPTS_BIN/$cmd"
        keep+="$name "
        local c r h; c=$(script_meta "$f" cron); r=$(script_meta "$f" run)
        if [ -n "$c" ]; then
            if [[ "$c" =~ ^(@(hourly|daily|weekly|monthly|reboot)|[0-9*/,-]+[[:space:]]+[0-9*/,-]+[[:space:]]+[0-9*/,-]+[[:space:]]+[0-9*/,-]+[[:space:]]+[0-9*/,-]+)$ ]]; then
                cron+="$c root $SCRIPTS_DST/$name >> /var/log/ghostnode-scripts.log 2>&1"$'\n'
            else warn "$name: ungültige Zeitangabe „gn-cron: $c“ – kein Cron"; fi
        fi
        h=$(sha256sum "$f" | cut -c1-16)
        if [ "$r" = always ] || { [ "$r" = once ] && ! grep -qx "$name $h" "$state"; }; then
            if "$SCRIPTS_DST/$name" >> "${GN_SCRIPTS_LOG:-/var/log/ghostnode-scripts.log}" 2>&1; then ok "$name ausgeführt ($r)"; else warn "$name ($r) endete mit Fehler – /var/log/ghostnode-scripts.log"; fi
            [ "$r" = once ] && { grep -v "^$name " "$state" > "$state.tmp" || true; echo "$name $h" >> "$state.tmp"; mv "$state.tmp" "$state"; }
        fi
        n=$((n+1)); ok "$cmd${c:+  · Cron: $c}${r:+  · Ausführen: $r}"
    done
    # entfernte Skripte aufräumen (nur, was wir selbst installiert haben)
    for f in "$SCRIPTS_DST"/*; do
        [ -f "$f" ] || continue; name=$(basename "$f")
        [[ "$keep" == *" $name "* ]] && continue
        rm -f "$f" "$SCRIPTS_BIN/gn-${name%.*}"; ok "entfernt: $name"
    done
    if [ -n "$cron" ]; then { echo "# erzeugt von ghostnode-root.sh (ghostnode scriptload) – Quelle: server/scripts im Git"; echo "SHELL=/bin/bash"; echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"; printf '%s' "$cron"; } > "$SCRIPTS_CRON"; chmod 644 "$SCRIPTS_CRON"
    else rm -f "$SCRIPTS_CRON"; fi
    ok "$n Skript(e) installiert$([ $bad -gt 0 ] && echo ", $bad übersprungen")"
}
cmd_scripts() {   # Liste der installierten eigenen Skripte
    local f
    [ -d "$SCRIPTS_DST" ] && ls "$SCRIPTS_DST" >/dev/null 2>&1 || { echo "Noch keine eigenen Skripte (Ordner server/scripts, dann: ghostnode scriptload)."; return 0; }
    for f in "$SCRIPTS_DST"/*; do [ -f "$f" ] || continue
        printf '  %-22s %s%s%s\n' "gn-$(basename "${f%.*}")" "$(script_meta "$f" desc)" "$(c=$(script_meta "$f" cron); [ -n "$c" ] && echo "  [Cron: $c]")" "$(r=$(script_meta "$f" run); [ -n "$r" ] && echo "  [$r]")"
    done
}

cmd_crons() {
    step "Geplante Aufgaben"
    local n st t rc
    for n in aufgaben waechter backup update; do
        grep -q "ghostnode-run $n " /etc/cron.d/ghostnode 2>/dev/null || continue
        st=/var/lib/ghostnode/cron-$n.status
        if [ -f "$st" ]; then read -r t rc < "$st"; [ "$rc" = 0 ] && ok "$n – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') ✔" || fail "$n – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') mit Fehler $rc"
        else ok "$n – noch nicht gelaufen"; fi
    done
    echo; echo "  Zeitplan (/etc/cron.d/ghostnode):"; grep -v '^#\|^SHELL\|^PATH' /etc/cron.d/ghostnode | sed 's/^/    /'
    echo; echo "  Letzte Einträge (/var/log/ghostnode-cron.log):"; tail -8 /var/log/ghostnode-cron.log 2>/dev/null | sed 's/^/    /' || true
}

setup_firewall() {
    step "Firewall & Schutz"
    apt-get install -y -qq ufw fail2ban unattended-upgrades >/dev/null
    install_quiet python3-systemd || true   # fail2ban liest SSH-Anmeldungen aus dem Journal (Debian 12 / Ubuntu 24 haben kein auth.log mehr)
    local ssh_port=""; command -v sshd >/dev/null && ssh_port=$(sshd -T 2>/dev/null | awk '/^port /{print $2; exit}' || true); ssh_port=${ssh_port:-22}
    local u=1 was=0
    ufw status 2>/dev/null | grep -q '^Status: active' && was=1
    # Nie zurücksetzen – vorhandene Regeln (Pterodactyl, Spielserver, eigene) bleiben, es kommen nur Regeln dazu
    {
        ufw allow "$ssh_port/tcp" comment 'SSH' && ufw allow 80/tcp comment 'HTTP' && ufw allow 443/tcp comment 'HTTPS'
    } >/dev/null 2>&1 || u=0
    if [ "$PTERO" = 1 ]; then
        { ufw allow "$WINGS_API/tcp" comment 'Pterodactyl Wings' && ufw allow "$WINGS_SFTP/tcp" comment 'Pterodactyl SFTP'; } >/dev/null 2>&1 || u=0
        ok "Pterodactyl erkannt: Wings $WINGS_API und SFTP $WINGS_SFTP bleiben offen (Spielserver-Ports laufen über Docker an ufw vorbei)"
    fi
    if want turn; then { ufw allow 3478 comment 'TURN' && ufw allow 5349/tcp comment 'TURN TLS' && ufw allow "$TURN_MIN:$TURN_MAX/udp" comment 'TURN Relais'; } >/dev/null 2>&1 || u=0; fi
    if want voice && [ "$PTERO" = 0 ]; then { ufw allow 64738 comment 'Mumble'; } >/dev/null 2>&1 || u=0; fi
    if want ftp; then { ufw allow 21/tcp comment 'FTPS' && ufw allow "$FTP_PASV_MIN:$FTP_PASV_MAX/tcp" comment 'FTPS passiv'; } >/dev/null 2>&1 || u=0; fi
    if [ "$was" = 0 ] && [ "$u" = 1 ]; then
        # ufw war aus: nur einschalten, wenn kein unbekannter Dienst öffentlich lauscht (sonst würde er plötzlich blockiert)
        local known=" $ssh_port 80 443 21 3478 5349 64738 ${WINGS_API:-} ${WINGS_SFTP:-} " other p
        if declare -F pf_mail_on >/dev/null && pf_mail_on; then known+="25 "; fi   # 9.7: öffentlicher Mailserver (eigene ufw-Regel in mail_apply_host)
        other=$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -vE '^(127\.|\[::1\]|\[::ffff:127\.)' | sed 's/.*://' | sort -un | while read -r p; do [[ "$known" == *" $p "* ]] || [ "$(port_owner "$p")" = docker-proxy ] || echo "$p"; done | paste -sd ' ' -)
        if [ -n "$other" ]; then u=0; warn "ufw bleibt aus: weitere öffentliche Ports ($other) würden sonst blockiert. Prüfen, mit „ufw allow …“ freigeben, dann „ufw enable“."; fi
    fi
    if [ "$u" = 1 ] && [ "$was" = 0 ]; then ufw default deny incoming >/dev/null; ufw default allow outgoing >/dev/null; ufw --force enable >/dev/null 2>&1 || warn "ufw ließ sich nicht einschalten (Container?) – auf dem Server: ufw status"; fi
    setup_docker_fw   # 9.4: Container-Ports (Spielserver) nicht mehr an ufw vorbei
    # Jails nur mit vorhandener Protokollquelle – sonst startet fail2ban gar nicht („aus“ im Dashboard)
    local lf=/etc/fail2ban/jail.d/ghostnode.conf
    {
        echo "# erzeugt von ghostnode-root.sh"
        echo "[sshd]"; echo "enabled = true"
        if [ -f /var/log/auth.log ]; then echo "backend = auto"; else echo "backend = systemd"; fi
        local jail logf
        for jail in apache-auth:/var/log/apache2/error.log nginx-http-auth:/var/log/nginx/error.log vsftpd:/var/log/vsftpd.log; do
            logf=${jail#*:}; jail=${jail%%:*}
            echo "[$jail]"
            case "$jail" in apache-auth) want web || logf="";; nginx-http-auth) [ "$FRONT" = nginx ] || logf="";; vsftpd) want ftp || logf="";; esac
            if [ -n "$logf" ] && [ -f "$logf" ]; then echo "enabled = true"; else echo "enabled = false"; fi
        done
    } > "$lf"
    svc enable fail2ban; svc restart fail2ban
    sleep 2
    if is_active fail2ban; then ok "fail2ban läuft ($(fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p'))"
    else warn "fail2ban startet nicht – Ursache: fail2ban-client -t ; journalctl -u fail2ban -n 30"; fi
    dpkg-reconfigure -f noninteractive unattended-upgrades >/dev/null 2>&1 || true
    if ufw status 2>/dev/null | grep -q '^Status: active'; then ok "ufw aktiv (SSH $ssh_port, 80, 443$(want turn && echo ', TURN')$(want voice && [ "$PTERO" = 0 ] && echo ', Mumble')$(want ftp && echo ', FTPS')$([ "$PTERO" = 1 ] && echo ', Wings'))"
    else warn "ufw ist aus – Regeln sind vorbereitet, einschalten mit: ufw enable"; fi
    ok "fail2ban, automatische Sicherheitsupdates"
}

# 9.4: Docker veröffentlicht Container-Ports an ufw vorbei. Die Kette DOCKER-USER lässt von außen nur die Ports aus
# $DOCKER_PORTS_CONF durch (beim ersten Lauf: die gerade veröffentlichten Ports, damit laufende Spielserver erreichbar bleiben).
# Neue Spielserver-Ports dort eintragen (z. B. „25565“, „27015:27030/udp“), dann: ghostnode update --only=fw
setup_docker_fw() {
    command -v docker >/dev/null 2>&1 && command -v iptables >/dev/null 2>&1 || return 0
    local ifc ports
    ifc=$(ip -4 route show default 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="dev") {print $(i+1); exit}}')
    [ -n "$ifc" ] || { warn "Docker-Firewall: Netzwerkschnittstelle nicht gefunden – übersprungen."; return 0; }
    if [ ! -f "$DOCKER_PORTS_CONF" ]; then
        { echo "# von außen erreichbare Container-Ports (Spielserver) – ein Eintrag je Zeile: PORT oder VON:BIS, optional /tcp bzw. /udp"
          echo "# erzeugt von ghostnode-root.sh aus den beim ersten Lauf veröffentlichten Ports"
          docker ps --format '{{.Ports}}' 2>/dev/null | docker_ports_from_ps
        } > "$DOCKER_PORTS_CONF"
        chmod 644 "$DOCKER_PORTS_CONF"
    fi
    ports=$(grep -vE '^[[:space:]]*(#|$)' "$DOCKER_PORTS_CONF" | tr '\n' ' ' || true)
    {
        echo "#!/bin/sh"
        echo "# erzeugt von ghostnode-root.sh – Kette DOCKER-USER: von außen ($ifc) nur freigegebene Container-Ports ($DOCKER_PORTS_CONF)"
        echo "iptables -N DOCKER-USER 2>/dev/null || true"
        echo "iptables -N $FW_CHAIN 2>/dev/null || true"
        docker_fw_rules "$ifc" "$ports" "$FW_CHAIN" | sed 's/^/iptables /'
        echo "if command -v ip6tables >/dev/null 2>&1 && ip6tables -L DOCKER-USER >/dev/null 2>&1; then"
        echo "    ip6tables -N $FW_CHAIN 2>/dev/null || true"
        docker_fw_rules "$ifc" "$ports" "$FW_CHAIN" | sed 's/^/    ip6tables /'
        echo "fi"
        echo "# 9.8: eigene Freigaben (ghostnode firewall) in $FW_CHAIN wiederherstellen"
        echo "if [ -x $FW_DOCKER_RESTORE ]; then $FW_DOCKER_RESTORE; fi"
    } > /usr/local/sbin/ghostnode-docker-fw
    chmod 700 /usr/local/sbin/ghostnode-docker-fw
    if [ "$HAS_SYSTEMD" = 1 ]; then
        printf '%s\n' "# erzeugt von ghostnode-root.sh" "[Unit]" "Description=GhostNode: Docker-Ports hinter der Firewall (DOCKER-USER)" "After=docker.service" "PartOf=docker.service" "" \
            "[Service]" "Type=oneshot" "RemainAfterExit=yes" "ExecStart=/usr/local/sbin/ghostnode-docker-fw" "" "[Install]" "WantedBy=docker.service" > /etc/systemd/system/ghostnode-docker-fw.service
        systemctl daemon-reload; systemctl enable ghostnode-docker-fw >/dev/null 2>&1 || true
    fi
    if /usr/local/sbin/ghostnode-docker-fw; then ok "Docker-Ports hinter der Firewall: von außen nur ${ports:-keine} ($DOCKER_PORTS_CONF)"
    else warn "Docker-Firewall (DOCKER-USER) ließ sich nicht setzen – iptables prüfen."; fi
}

tls_deploy_hook() {   # Verlängerungs-Hook (install/certs/update): Kopien für coturn, vsftpd, Mumble; Dienste neu laden
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    # Kopie für coturn und vsftpd (eigene Benutzer) – wird bei jeder Verlängerung erneuert
    cat > /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh <<'EOF'
#!/bin/sh
# Zertifikat für coturn und vsftpd bereitstellen (erzeugt von ghostnode-root.sh)
L=/etc/letsencrypt/live/ghostnode
install -d -m 0750 /etc/ghostnode/tls /etc/coturn/certs
install -m 0640 "$L/fullchain.pem" "$L/privkey.pem" /etc/ghostnode/tls/
install -m 0640 "$L/fullchain.pem" "$L/privkey.pem" /etc/coturn/certs/
chgrp -R turnserver /etc/coturn/certs 2>/dev/null || true
if getent group mumble-server >/dev/null 2>&1; then
    install -d -m 0750 -g mumble-server /etc/mumble/tls
    install -m 0640 -g mumble-server "$L/fullchain.pem" "$L/privkey.pem" /etc/mumble/tls/
fi
for s in coturn vsftpd mumble-server; do (systemctl try-restart "$s" || service "$s" restart) >/dev/null 2>&1 || true; done
(systemctl try-reload-or-restart postfix || true) >/dev/null 2>&1
(systemctl try-reload-or-restart dovecot || true) >/dev/null 2>&1
for s in apache2 nginx; do (systemctl try-reload-or-restart "$s" || service "$s" reload) >/dev/null 2>&1 || true; done
EOF
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh
}
setup_tls() {
    step "Zertifikate (Let's Encrypt)"
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: keine Zertifikate. Später: $0 certs"; return; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt angegeben – später: $0 certs"; return; }
    if [ "$FRONT" = nginx ]; then apt-get install -y -qq certbot >/dev/null; else apt-get install -y -qq certbot python3-certbot-apache >/dev/null; fi
    if [ "$FRONT" = nginx ] && want web && [ ! -f /etc/nginx/sites-available/ghostnode.conf ]; then
        warn "Die Webseite ist in nginx noch nicht eingerichtet – Zertifikate erst danach (sonst landen alle Namen in einem falschen Block). Zuerst: $0 install"; return 0
    fi
    local names=() n
    local all=("$HR_HOST" "$BOT_HOST" "$TURN_HOST" "$VOICE_HOST"); if want web; then all=("$DOMAIN" "www.$DOMAIN" "${all[@]}"); fi
    local mh=""; if want web && declare -F pf_mail_on >/dev/null && pf_mail_on; then mh=mail.$(pf_mail_domain); all+=("$mh"); fi   # 9.7: TLS für den Mailserver
    local mhr=$mh   # Name für die Umleitung im Block „ghostnode-turn“ – leer, wenn unter mail.<domain> der Webmailer läuft (eigener nginx-Block)
    if [ -n "$mh" ] && declare -F mp_on >/dev/null && mp_on; then   # 9.6: Mail-Programme – Namen für die automatische Einrichtung (nur wenn das DNS passt)
        all+=("autoconfig.$(pf_mail_domain)" "autodiscover.$(pf_mail_domain)"); if rcw_on; then mhr=""; fi
    fi
    for n in "${all[@]}"; do
        if dns_ok "$n"; then names+=(-d "$n"); else warn "$n zeigt (noch) nicht auf diesen Server – ausgelassen."; fi
    done
    [ ${#names[@]} -gt 0 ] || { warn "Kein Name zeigt auf diesen Server – DNS prüfen, dann $0 certs"; return; }
    # turn.<domain> braucht einen (leeren) Webserver-Eintrag für die Prüfung
    if [[ " ${names[*]} " == *" $TURN_HOST "* ]] || [[ " ${names[*]} " == *" $VOICE_HOST "* ]] || { [ -n "$mhr" ] && [[ " ${names[*]} " == *" $mhr "* ]]; }; then
        if [ "$FRONT" = nginx ]; then nginx_site ghostnode-turn "$TURN_HOST $VOICE_HOST${mhr:+ $mhr}" 0 redirect
        else
            printf '<VirtualHost *:80>\n    ServerName %s\n    Redirect 302 / https://%s/\n</VirtualHost>\n' "$TURN_HOST" "$DOMAIN" > /etc/apache2/sites-available/ghostnode-turn.conf
            a2ensite -q ghostnode-turn >/dev/null; svc reload apache2
        fi
    fi
    if [ "$FRONT" = nginx ]; then
        # nur das Zertifikat holen (Webroot) – die HTTPS-Blöcke schreibt das Script selbst, für jeden Namen
        install -d -m 0755 /var/www/letsencrypt
        local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --expand --keep-until-expiring --cert-name ghostnode "${names[@]}" 2>&1) \
            || { echo "$out" | tail -8 | sed 's/^/    /'; die "Zertifikat konnte nicht geholt werden – DNS aller Namen auf diesen Server? Port 80 offen?"; }
        nginx_refresh
    else
        certbot --apache --non-interactive --agree-tos -m "$LE_EMAIL" --redirect --expand --cert-name ghostnode "${names[@]}" >/dev/null
    fi
    tls_deploy_hook
    /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh
    if declare -F mp_on >/dev/null && mp_on; then ( mp_load; mp_auto_site 1; if rcw_on; then rcw_nginx; fi ) || true; fi   # 9.6: eigene nginx-Blöcke der Mail-Programme mit dem neuen Zertifikat
    ok "Zertifikat „ghostnode“ für: ${names[*]//-d /}; Verlängerung automatisch (certbot.timer)"
    # TURN/FTPS jetzt mit TLS neu schreiben
    if want turn; then setup_turn; fi
    if want ftp; then setup_ftp; fi
    if want voice && [ "$PTERO" = 0 ]; then setup_voice; fi
    return 0
}

write_credentials() {   # nur in die Datei (0600 von Anfang an), auf dem Bildschirm steht nur der Pfad
    install -d -m 0750 "$(dirname "$CRED")"
    ( umask 077; {
        echo "# GhostNode – erzeugte Zugänge ($(date '+%d.%m.%Y %H:%M')). Nur für root. Nicht weitergeben."
        [ "$DB_ENGINE" = mariadb ] && echo "Datenbank:   MariaDB, Name $DB_NAME, Benutzer $DB_USER, Passwort $DB_PASS (nur localhost)"
        want ftp && echo "Poster-FTPS: Server $DOMAIN, Port 21, explizites TLS, Benutzer $FTP_USER, Passwort $FTP_PASS"
        want turn && echo "TURN:        $TURN_HOST, Geheimnis steht in $SECRETS (wird nie direkt an Nutzer gegeben)$(want web || echo "; für Plesk: $CONF_DIR/turn-fuer-plesk.json → data/keys/turn.json")"
        if want voice && [ "$PTERO" = 0 ]; then echo "Mumble:      $VOICE_HOST:64738, SuperUser-Passwort $MUMBLE_SUPW$([ -n "${MUMBLE_PASS:-}" ] && echo ", Serverpasswort $MUMBLE_PASS")"; fi
        if want voice && [ "$PTERO" = 0 ]; then echo "Voice 2.0:   Anmeldung nur mit GhostNode-Konto (Dienst $MA_UNIT); Ice-Geheimnis, Token-/Abgleich-Schlüssel und das unbekannte Serverpasswort stehen nur in $SECRETS bzw. $MA_ENV$(want web || echo "; für Plesk: $CONF_DIR/voice-fuer-plesk.json → data/keys/voice.json")"; fi
        echo "Schlüssel:   $SECRETS (ändern mit: $0 secrets)"
        echo "Backups:     /var/backups/ghostnode"
    } > "$CRED.tmp" ) && chown root:root "$CRED.tmp" 2>/dev/null; chmod 600 "$CRED.tmp" && mv -f "$CRED.tmp" "$CRED"
    cred_migrate
}
cred_migrate() {   # alte /root/ghostnode-zugaenge.txt → $CRED (auch bei update), danach nur noch ein Verweis
    [ -n "${CRED_OLD:-}" ] && [ "$CRED_OLD" != "$CRED" ] || return 0
    if [ -f "$CRED_OLD" ] && [ ! -L "$CRED_OLD" ]; then
        [ -s "$CRED" ] || { ( umask 077; cp "$CRED_OLD" "$CRED" ) && chmod 600 "$CRED"; }
        rm -f "$CRED_OLD"
    fi
    [ -e "$CRED_OLD" ] || ln -s "$CRED" "$CRED_OLD" 2>/dev/null || true
    return 0
}

# ---------------------------------------------------------------- Prüfung
# lokale Anfrage an einen Namen – über HTTPS, sobald es ein Zertifikat gibt (sonst würde nur die Umleitung geprüft)
lcurl() { local host=$1 path=$2; shift 2
    if [ -d /etc/letsencrypt/live/ghostnode ]; then curl --noproxy "*" -s -k --max-time 10 --resolve "$host:443:127.0.0.1" "$@" "https://$host$path"
    else curl --noproxy "*" -s --max-time 10 -H "Host: $host" "$@" "http://127.0.0.1$path"; fi; }
http_code() { local c; c=$(lcurl "$1" "$2" -o /dev/null -w '%{http_code}' 2>/dev/null) || true; echo "${c:-000}"; }
check_all() {
    step "Prüfung"
    FAILS=0
    # 9.4: Sicherheits-Stand
    signing_configured && ok "Updates nur mit gültiger Signatur ($UPDATE_SIGNERS)" || warn "Signaturprüfung für Updates nicht eingerichtet – Auto-Update ist aus (server/SECURITY.md)"
    [ -s "$BACKUP_RECIPIENTS" ] && command -v age >/dev/null && ok "Backups verschlüsselt (age, Empfänger: $BACKUP_RECIPIENTS)" || warn "Backups unverschlüsselt – öffentlichen age-Schlüssel in $BACKUP_RECIPIENTS eintragen"
    [ -f "$CONF_DIR/agent-otp.key" ] && ok "Server-Code für Admin-Aufträge eingeschaltet (aus: ghostnode agent-2fa aus)" || ok "Server-Code aus (optional)"
    if [ -d /etc/letsencrypt/live/ghostnode ]; then   # HTTPS: leitet ein Name auf sich selbst um? (Schleife)
        local h u r
        for h in $(want web && echo "$DOMAIN") "$HR_HOST" "$BOT_HOST"; do
            [ -n "$h" ] || continue
            r=$(curl --noproxy '*' -sk -m 8 -o /dev/null -w '%{http_code} %{redirect_url}' --resolve "$h:443:127.0.0.1" "https://$h/" 2>/dev/null) || true
            u=${r#* }; r=${r:-000}
            if [[ "$r" =~ ^30 ]] && [ "${u%/}" = "https://$h" ]; then fail "https://$h leitet auf sich selbst um (Schleife) – Reparatur: $0 install --yes && $0 certs"
            elif [[ "$r" =~ ^000 ]]; then fail "https://$h antwortet nicht (kein HTTPS-Block für diesen Namen?) – Reparatur: $0 install --yes && $0 certs"
            else ok "https://$h → ${r%% *}"; fi
        done
    fi
    if want web && [ "$RUN_MODE" = systemd ] && [ -f /opt/ghostnode/live/live.js ]; then
        local lc; lc=$(curl -s -m 8 "http://127.0.0.1:$LIVE_PORT/live/health" 2>/dev/null) || true
        [[ "$lc" == *'"ghostnode-live"'* ]] && ok "Live-Dienst antwortet (Fernsteuerung in Echtzeit)" || fail "Live-Dienst antwortet nicht (journalctl -u ghostnode-live)"
        if [ -s /etc/letsencrypt/live/ghostnode/fullchain.pem ]; then lc=$(curl --noproxy '*' -sk -m 8 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/live/health" 2>/dev/null) || true
        else lc=$(curl --noproxy '*' -s -m 8 -H "Host: $DOMAIN" "http://127.0.0.1/live/health" 2>/dev/null) || true; fi
        [[ "$lc" == *'"ghostnode-live"'* ]] && ok "nginx leitet /live/ weiter" || fail "nginx leitet /live/ nicht weiter"
    fi
    local PV; PV=$(php_ver 2>/dev/null || echo "?")
    if want web; then
        is_active apache2 && ok "Apache läuft" || fail "Apache läuft nicht"
        is_active "php$PV-fpm" && ok "PHP-FPM $PV läuft" || fail "PHP-FPM läuft nicht"
        local c
        for p in "/" "/index.php" "/status.php" "/status.php?api=1" "/api.php/v2/status" "/Roadmap.php" "/changelog.php" "/market.php" "/dev.php" "/uebersetzen.php" "/oauth.php?r=meta" "/fed.php" "/fdroid.php" "/admin.php"; do
            c=$(http_code "$DOMAIN" "$p"); [[ "$c" =~ ^(200|301|302)$ ]] && ok "Seite $p → $c" || fail "Seite $p → $c"
        done
        for p in "/data/config.php" "/inc/core/common.php" "/.git/config" "/tools/db.php" "/server/ghostnode-root.sh"; do
            c=$(http_code "$DOMAIN" "$p"); [[ "$c" =~ ^(403|404)$ ]] && ok "gesperrt: $p ($c)" || fail "NICHT gesperrt: $p → $c"
        done
        c=$(lcurl "$DOMAIN" "/api.php?r=me" -H "Authorization: Bearer gnk_$(printf "%040d" 0)" 2>/dev/null || true)
        [[ "$c" == *"Ungültiger API-Schlüssel"* ]] && ok "Authorization-Kopfzeile kommt bei PHP an (API-Schlüssel)" || fail "Authorization-Kopfzeile kommt nicht an: $c"
        runuser -u "$APP_USER" -- php -r 'chdir($argv[1]); $_SERVER["REMOTE_ADDR"]="127.0.0.1"; require "inc/core/pages.php"; echo site_db()->getAttribute(PDO::ATTR_DRIVER_NAME);' "$WEB_DIR" 2>/dev/null | grep -E 'sqlite|mysql' >/dev/null \
            && ok "Datenbank erreichbar ($DB_ENGINE)" || fail "Datenbank nicht erreichbar"
        [ -w "$WEB_DIR/data" ] && [ "$(stat -c %U "$WEB_DIR/data")" = "$APP_USER" ] && ok "data/ gehört $APP_USER" || fail "data/ falsche Rechte"
        [ "$(stat -c %U "$WEB_DIR/index.php" 2>/dev/null)" = root ] && ok "Code der Webseite gehört root (PHP kann ihn nicht ändern)" || warn "Code der Webseite gehört nicht root – ghostnode update setzt die Rechte"
    fi
    if [ "$FRONT" = nginx ]; then
        nginx -t >/dev/null 2>&1 && ok "nginx-Konfiguration gültig (vorne auf 80/443)" || fail "nginx-Konfiguration fehlerhaft"
        is_active nginx && ok "nginx läuft" || fail "nginx läuft nicht"
        [ "$(port_owner 80)" = nginx ] && ok "Port 80 gehört nginx" || fail "Port 80 gehört nicht nginx"
        if want web; then
            [ "$(port_owner "$BACKEND_PORT")" = apache2 ] && ok "Apache nur intern auf 127.0.0.1:$BACKEND_PORT" || fail "Apache lauscht nicht auf 127.0.0.1:$BACKEND_PORT"
            c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 -H "Host: $DOMAIN" "http://127.0.0.1/status.php?api=1" 2>/dev/null) || true; c=${c:-000}
            [[ "$c" =~ ^(200|301|308)$ ]] && ok "Webseite über nginx erreichbar ($c$([[ "$c" =~ ^30 ]] && echo ' → HTTPS'))" || fail "Webseite über nginx → $c"
        fi
    fi
    if [ "$PTERO" = 1 ]; then
        if command -v wings >/dev/null || [ -x /usr/local/bin/wings ]; then is_active wings && ok "Pterodactyl Wings läuft weiter" || fail "Pterodactyl Wings läuft nicht"; fi
        [ -d /var/www/pterodactyl ] && { [ -f "/etc/php/$PV/fpm/pool.d/www.conf" ] && ok "PHP-Pool des Panels (www) unverändert aktiv" || fail "PHP-Pool „www“ fehlt – Panel braucht ihn"; }
    fi
    if want hr; then
        if [ "$RUN_MODE" = systemd ]; then is_active ghostnode-hr && ok "HypeRate-Weiterleitung läuft" || fail "HypeRate-Weiterleitung läuft nicht"; fi
        c=$(lcurl "$HR_HOST" /health 2>/dev/null || true)
        [[ "$c" == *'"ok"'* ]] && ok "https://$HR_HOST/health antwortet: $c" || fail "Weiterleitung /health: ${c:-keine Antwort}$([ "$RUN_MODE" = egg ] && echo " – läuft der Server im Panel auf $HR_UPSTREAM?")"
        if [ "$RUN_MODE" = systemd ]; then [ "$(ss -ltnH "sport = :$HR_PORT" | awk '{print $4}' | grep -c '^127\.0\.0\.1:' || true)" -ge 1 ] && ok "Weiterleitung nur intern (127.0.0.1:$HR_PORT)" || fail "Weiterleitung lauscht öffentlich auf $HR_PORT"; fi
    fi
    if want bot; then
        if [ "$RUN_MODE" = systemd ]; then is_active ghostnode-bot && ok "Discord-Bot läuft" || fail "Discord-Bot läuft nicht"; fi
        c=$(http_code "$BOT_HOST" "/health"); [[ "$c" =~ ^(200|503)$ ]] && ok "Bot /health → $c$([ "$c" = 503 ] && echo ' (ohne Token: Hinweisseite)')" || fail "Bot /health → $c$([ "$RUN_MODE" = egg ] && echo " – läuft der Server im Panel auf $BOT_UPSTREAM?")"
        if [ "$RUN_MODE" = systemd ]; then [ "$(ss -ltnH "sport = :$BOT_PORT" | awk '{print $4}' | grep -c '^127\.0\.0\.1:' || true)" -ge 1 ] && ok "Bot nur intern (127.0.0.1:$BOT_PORT)" || fail "Bot lauscht öffentlich auf $BOT_PORT"; fi
    fi
    if want turn; then
        is_active coturn && ok "coturn läuft" || fail "coturn läuft nicht"
        if want web; then [ -s "$WEB_DIR/data/keys/turn.json" ] && ok "Webseite kennt den TURN-Server" || fail "data/keys/turn.json fehlt"
        else [ -s "$CONF_DIR/turn-fuer-plesk.json" ] && ok "TURN-Zugang für Plesk liegt bereit ($CONF_DIR/turn-fuer-plesk.json)" || fail "turn-fuer-plesk.json fehlt"; fi
        [ -z "$(ss -ltnuH 2>/dev/null | awk '{print $5}' | grep -E ':(3479|5350)$' || true)" ] && ok "TURN ohne Zusatz-Ports (nur 3478/5349)" || fail "coturn öffnet Zusatz-Ports 3479/5350"
    fi
    if want voice && [ "$PTERO" = 0 ]; then
        is_active mumble-server && ok "Mumble läuft" || fail "Mumble läuft nicht"
        [ -n "$(port_owner 64738)" ] && ok "Mumble lauscht auf 64738" || fail "Mumble lauscht nicht auf 64738"
        voice_check
    fi
    if want ftp; then
        is_active vsftpd && ok "FTPS (vsftpd) läuft" || fail "vsftpd läuft nicht"
    fi
    if want cron; then
        [ -f /etc/cron.d/ghostnode ] && ok "Cron eingerichtet" || fail "Cron fehlt"
    fi
    if want cron && want web; then
        local out; out=$(cd /tmp && runuser -u "$APP_USER" -- /usr/local/sbin/ghostnode-cron 2>&1 || true)
        if grep -q '✖' <<<"$out"; then warn "Aufgabe(n) mit Fehler: $(grep '✖' <<<"$out" | awk '{print $2": "substr($0, index($0,$4))}' | paste -sd ';' -)"
        else ok "Aufgabenplaner läuft durch ($(head -1 <<<"$out"))"; fi
    fi
    if pel_installed; then pel_check; fi
    if mstdn_installed; then mstdn_check; fi
    if mcow_installed; then mcow_check; fi   # 9.6: Mailcow (Container, API, Zertifikat, Ports)
    cloud_check
    ver_check   # neuere stabile Versionen / Sicherheitsupdates der fest eingetragenen Werkzeuge (Zwischenspeicher ≤ 6 h, offline kein Fehler)
    want web && fd_check   # 9.6: F-Droid-Paketquelle (nur wenn eingerichtet)
    if [ -d /etc/letsencrypt/live/ghostnode ]; then
        local exp; exp=$(openssl x509 -enddate -noout -in /etc/letsencrypt/live/ghostnode/fullchain.pem | cut -d= -f2)
        ok "Zertifikat gültig bis $exp"
    else warn "Noch kein Zertifikat (HTTPS) – $0 certs"; fi
    echo
    if [ "$FAILS" = 0 ]; then echo "${c_ok}${c_b}✔ Alles in Ordnung.${c_0}"; else echo "${c_err}${c_b}✖ $FAILS Prüfung(en) fehlgeschlagen.${c_0}"; fi
    return "$FAILS"
}

summary() {
    echo
    echo "${c_b}════════ GhostNode ist eingerichtet ════════${c_0}"
    if want web; then echo "  Webseite:        https://$DOMAIN  → zuerst https://$DOMAIN/admin.php öffnen und das Besitzer-Konto anlegen"
    else echo "  Webseite:        bleibt auf Plesk (https://$DOMAIN)"; fi
    want hr  && echo "  HypeRate:        https://$HR_HOST/health"
    want bot && echo "  Bot-Dashboard:   https://$BOT_HOST  (Discord-Portal: Redirect https://$BOT_HOST/callback)"
    want turn && echo "  Anrufe (TURN):   $TURN_HOST:3478 / 5349$(want web || echo "  → Plesk: $CONF_DIR/turn-fuer-plesk.json als data/keys/turn.json hochladen")"
    want voice && echo "  Mumble:          $VOICE_HOST:64738$([ "$PTERO" = 1 ] && echo '  → im Panel mit dem Egg „Mumble Server“ anlegen')"
    want ftp && echo "  Poster-FTPS:     $DOMAIN:21 (Zugang in $CRED)"
    [ "$FRONT" = nginx ] && echo "  Webserver:       nginx vorne (80/443)$([ "$PTERO" = 1 ] && echo ', Pterodactyl unverändert')$(want web && echo "; Apache intern auf 127.0.0.1:$BACKEND_PORT")"
    [ "$RUN_MODE" = egg ] && echo "  Pterodactyl:     Eggs importieren (Admin → Nests → Import Egg): node_discord/pterodactyl/egg-ghostnode-discord-bot.json, vrc_nexus/apps/hyperate-relay/egg-ghostnode-hyperate-relay.json"
    echo "  Zugänge:         $CRED"
    echo "  Aktualisieren:   bash $0 update     ·  Prüfen: bash $0 check  ·  Backup: bash $0 backup"
    echo "  DNS (A-Einträge auf $(public_ip)): $(want web && echo "$DOMAIN, www.$DOMAIN, ")$HR_HOST, $BOT_HOST, $TURN_HOST, $VOICE_HOST"
    if [ ${#WARNINGS[@]} -gt 0 ]; then echo; echo "${c_warn}Hinweise:${c_0}"; for w in "${WARNINGS[@]}"; do echo "  ⚠ $w"; done; fi
}

# ---------------------------------------------------------------- Umzug von Plesk (MySQL + Dateien)
mig_extract() {   # mig_extract ARCHIV ZIEL – Zip oder Tar sicher entpacken (keine absoluten Pfade, kein „..“, keine Links)
    python3 - "$1" "$2" <<'PY'
import sys, os, zipfile, tarfile
src, dst = sys.argv[1], os.path.realpath(sys.argv[2])
def safe(n):
    p = os.path.realpath(os.path.join(dst, n))
    return p == dst or p.startswith(dst + os.sep)
if zipfile.is_zipfile(src):
    with zipfile.ZipFile(src) as z:
        for i in z.infolist():
            if not safe(i.filename) or (i.external_attr >> 16) & 0o170000 == 0o120000: continue
            z.extract(i, dst)
else:
    with tarfile.open(src) as t:
        for m in t.getmembers():
            if (m.isfile() or m.isdir()) and safe(m.name): t.extract(m, dst, set_attrs=False)
PY
}
mig_sql() {   # Datenbank-Export → $1 (reines SQL)
    local out=$1 tmp
    if [ -n "$MIG_FROM" ]; then
        [ -n "$MIG_SRC_DB" ] && [ -n "$MIG_SRC_USER" ] || die "Für --from bitte auch --src-db=NAME und --src-user=BENUTZER angeben."
        local pw="${MIG_SRC_PASS:-}"
        if [ -z "$pw" ]; then [ -t 0 ] || die "Passwort fehlt (MIG_SRC_PASS setzen oder im Terminal starten)."; read -r -s -p "  Passwort der Plesk-Datenbank ($MIG_SRC_USER@$MIG_FROM): " pw; echo; fi
        tmp=$(mktemp); chmod 600 "$tmp"
        printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\n' "$MIG_FROM" "$MIG_SRC_PORT" "$MIG_SRC_USER" "${pw//\"/\\\"}" > "$tmp"
        ok "Hole die Datenbank „$MIG_SRC_DB“ direkt von $MIG_FROM …"
        if ! mysqldump --defaults-extra-file="$tmp" --single-transaction --quick --skip-lock-tables --no-tablespaces --default-character-set=utf8mb4 "$MIG_SRC_DB" > "$out" 2>"$out.err"; then
            rm -f "$tmp"; die "Plesk-MySQL nicht erreichbar oder Zugang falsch: $(tail -1 "$out.err") – in Plesk für den Datenbank-Benutzer Fernzugriff erlauben (oder Export-Datei mit --db nutzen)."
        fi
        rm -f "$tmp" "$out.err"; return
    fi
    [ -f "$MIG_DB" ] || die "Datenbank-Export nicht gefunden: $MIG_DB"
    case "$MIG_DB" in
        *.gz) gunzip -c "$MIG_DB" > "$out" ;;
        *.zip)
            tmp=$(mktemp -d); mig_extract "$MIG_DB" "$tmp"
            local f; f=$(find "$tmp" -type f -name '*.sql' -printf '%s %p\n' | sort -rn | head -1 | cut -d' ' -f2-)
            [ -n "$f" ] || die "Im Zip ist keine .sql-Datei."
            mv "$f" "$out"; rm -r "$tmp" ;;
        *) cp "$MIG_DB" "$out" ;;
    esac
}
mig_src_from_archive() {   # Plesk-Datenbankzugang aus data/config.php im Datei-Archiv lesen → MIG_SRC_*
    local j
    j=$(python3 - "$MIG_FILES" <<'PY'
import sys, zipfile, tarfile, json, re
src = sys.argv[1]; raw = None
def pick(names): return next((n for n in names if re.search(r'(^|/)data/config\.php$', n)), None)
if zipfile.is_zipfile(src):
    z = zipfile.ZipFile(src); n = pick(z.namelist()); raw = z.read(n) if n else None
else:
    t = tarfile.open(src); n = pick(t.getnames()); raw = t.extractfile(n).read() if n else None
if not raw: sys.exit(2)
txt = raw.decode('utf-8', 'replace'); i = txt.find('{')
c = json.loads(txt[i:]) if i >= 0 else {}
if c.get('driver') != 'mysql': sys.exit(3)
print('\t'.join(str(c.get(k, '')) for k in ('host', 'port', 'name', 'user', 'pass', 'prefix')))
PY
) || case $? in 2) die "Kein Datenbank-Export angegeben und keine data/config.php im Archiv – bitte --db=/root/export.zip angeben." ;;
                 3) die "Die Webseite auf Plesk nutzt SQLite, nicht MySQL – dann reicht --files (die Datenbank liegt in data/)." ;;
                 *) die "data/config.php im Archiv nicht lesbar." ;; esac
    local h p
    IFS=$'\t' read -r h p MIG_SRC_DB MIG_SRC_USER MIG_SRC_PASS _ <<< "$j"
    MIG_SRC_PORT=${p:-3306}; export MIG_SRC_PASS
    if [ -z "$MIG_FROM" ]; then
        case "$h" in localhost|127.0.0.1|::1|"") die "Die Plesk-Datenbank lauscht dort nur lokal ($h). Adresse des Plesk-Servers mit --from=… angeben (z. B. --from=45.81.232.18) und in Plesk beim Datenbank-Benutzer Fernzugriff erlauben." ;; esac
        MIG_FROM=$h
    fi
    ok "Plesk-Datenbank aus data/config.php: $MIG_SRC_USER@$MIG_FROM:$MIG_SRC_PORT/$MIG_SRC_DB"
}
cmd_migrate() {
    [ -n "$MIG_DB$MIG_FROM$MIG_FILES" ] || die "Angeben: --db=/root/export.zip und/oder --files=/root/dateien.zip (Hilfe: --help)"
    [ -z "$MIG_FILES" ] || [ -f "$MIG_FILES" ] || die "Datei-Archiv nicht gefunden: $MIG_FILES"
    if [ ! -f "$CONF" ] || [ "${ROLE:-}" != alles ] || [ ! -d "$WEB_DIR/.git" ]; then
        step "Webseite auf diesem Server einrichten (Rolle „alles“)"
        if [ -f "$CONF" ]; then sed -i "s/^ROLE=.*/ROLE='alles'/" "$CONF"; grep -q '^ROLE=' "$CONF" || echo "ROLE='alles'" >> "$CONF"; fi
        local yes=(); [ "$YES" = 1 ] && yes=(--yes)
        ROLE=alles DB_ENGINE=mariadb bash "$0" install "${yes[@]}" --no-tls || warn "Einrichtung meldet offene Punkte (z. B. Bot/HypeRate noch ohne Schlüssel) – Umzug der Webseite geht weiter."
        load_conf; [ "${ROLE:-}" = alles ] && [ -d "${WEB_DIR:-/var/www/ghostnode}/.git" ] || die "Die Webseite wurde nicht eingerichtet – Ausgabe oben prüfen."   # Zertifikate erst nach der DNS-Umstellung (certs)
        exec bash "$0" migrate "${ARGS[@]}"
    fi
    [ "$DB_ENGINE" = mariadb ] || die "Die Webseite hier nutzt SQLite – für den MySQL-Umzug DB_ENGINE='mariadb' in $CONF setzen und „install“ erneut ausführen."
    command -v python3 >/dev/null || apt-get install -y -qq python3 >/dev/null
    local ts work sql cfg="$WEB_DIR/data/config.php" pre safety
    ts=$(date +%Y%m%d-%H%M%S); work=$(mktemp -d /root/ghostnode-umzug.XXXXXX); chmod 700 "$work"; sql="$work/datenbank.sql"
    step "Datenbank-Export lesen"
    if [ -z "$MIG_DB" ] && { [ -z "$MIG_SRC_DB" ] || [ -z "$MIG_SRC_USER" ]; }; then mig_src_from_archive; fi   # direkt von der Plesk-MySQL
    mig_sql "$sql"
    [ -s "$sql" ] || die "Der Export ist leer."
    pre=$(grep -m1 -oE 'CREATE TABLE (IF NOT EXISTS )?`[A-Za-z0-9_]*users`' "$sql" | sed -E 's/.*`([A-Za-z0-9_]*)users`/\1/' || true)
    grep -m1 -E 'CREATE TABLE (IF NOT EXISTS )?`[A-Za-z0-9_]*users`' "$sql" >/dev/null || die "Das sieht nicht nach der GhostNode-Datenbank aus (keine Tabelle …users)."
    ok "$(grep -c '^CREATE TABLE' "$sql" || true) Tabellen, Präfix „${pre:-–}“, $(du -h "$sql" | cut -f1)"
    if [ -n "$MIG_FROM" ]; then mkdir -p /var/backups/ghostnode; gzip -c "$sql" > "/var/backups/ghostnode/alte-mysql-$ts.sql.gz"; chmod 600 "/var/backups/ghostnode/alte-mysql-$ts.sql.gz"; ok "Kopie der alten Datenbank: /var/backups/ghostnode/alte-mysql-$ts.sql.gz"; fi
    sed -i -E 's/DEFINER=`[^`]*`@`[^`]*`//g; s/^SET @@GLOBAL\.GTID_PURGED.*$//; /^\/\*M!999999/d' "$sql"   # Plesk-Benutzer gibt es hier nicht; MariaDB-Sandbox-Zeile
    step "Sicherung vor dem Umzug"
    mkdir -p /var/backups/ghostnode; safety=/var/backups/ghostnode/vor-umzug-$ts
    mkdir -p "$safety"; chmod 700 "$safety"
    mysqldump --single-transaction "$DB_NAME" > "$safety/datenbank.sql"
    tar -czf "$safety/data.tar.gz" -C "$WEB_DIR" data $( [ -d "$WEB_DIR/uploads" ] && echo uploads ) 2>/dev/null || true
    ok "$safety"
    step "Datenbank übernehmen"
    svc stop apache2 >/dev/null 2>&1 || true   # kurz Wartung: nginx zeigt 502, nichts schreibt dazwischen
    mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost'; FLUSH PRIVILEGES;"
    if ! mysql --protocol=socket -uroot --default-character-set=utf8mb4 "$DB_NAME" < "$sql" 2>"$work/import.err"; then
        warn "Import fehlgeschlagen: $(tail -1 "$work/import.err") – stelle den vorherigen Stand wieder her."
        mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        mysql --protocol=socket -uroot "$DB_NAME" < "$safety/datenbank.sql"; svc start apache2 || true
        die "Umzug abgebrochen, alter Stand wiederhergestellt. Export prüfen (vollständig? richtige Datenbank?)."
    fi
    ok "$(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'") Tabellen importiert"
    if [ -f "$cfg" ] && ! grep -q '"driver": *"mysql"' "$cfg"; then cp -a "$cfg" "$cfg.sqlite-$ts"; fi
    write_db_cfg "${pre:-gn_}"; ok "Webseite nutzt MariaDB („$DB_NAME“, Präfix „${pre:-gn_}“)"
    if [ -n "$MIG_FILES" ]; then
        step "Dateien übernehmen (data/, uploads/)"
        local x="$work/dateien" d u
        mkdir -p "$x"; mig_extract "$MIG_FILES" "$x"
        d=$(find "$x" -maxdepth 4 -type d -name data \( -exec test -d '{}/keys' \; -o -exec test -d '{}/json' \; -o -exec test -d '{}/db' \; \) -print | head -1)
        u=$(find "$x" -maxdepth 4 -type d -name uploads -print | head -1)
        [ -z "$d" ] && [ -n "$(find "$x" -maxdepth 1 -mindepth 1 -name keys -o -maxdepth 1 -mindepth 1 -name json)" ] && d=$x   # Archiv enthält direkt den Inhalt von data/
        [ -n "$d$u" ] || die "Im Archiv weder data/ noch uploads/ gefunden."
        if [ -n "$d" ]; then
            rm -f "$d/config.php"   # Datenbank-Zugang dieses Servers behalten
            cp -a "$d/." "$WEB_DIR/data/"; ok "data/ übernommen (Schlüssel: $(ls "$d"/keys/.*_key_*.php 2>/dev/null | wc -l))"
            [ -d "$d/keys" ] || warn "Keine Schlüssel (data/keys) im Archiv – verschlüsselte Einstellungen (z. B. Discord-Secret) müssen neu eingetragen werden."
        fi
        if [ -n "$u" ]; then mkdir -p "$WEB_DIR/uploads"; cp -a "$u/." "$WEB_DIR/uploads/"; ok "uploads/ übernommen ($(find "$u" -type f | wc -l) Dateien)"; fi
        chown -R "$APP_USER:$APP_USER" "$WEB_DIR/data" "$WEB_DIR/uploads" 2>/dev/null || true
        chmod 600 "$cfg"
    elif [ -z "${MIG_DB_ONLY:-}" ]; then
        warn "Ohne --files: Schlüssel, JSON-Daten und Bilder aus Plesk fehlen (data/, uploads/) – später mit „migrate --db=… --files=…“ nachholen."
    fi
    svc start apache2
    rm -rf "$work"
    step "Ergebnis"
    local c; c=$(http_code "$DOMAIN" "/")
    [[ "$c" =~ ^(200|301|302)$ ]] && ok "Webseite antwortet ($c)" || fail "Webseite antwortet mit $c – Log: /var/log/apache2/ghostnode-error.log"
    echo
    echo "  ${c_b}Nächste Schritte:${c_0}"
    echo "   1. Anmelden testen:  in /etc/hosts deines PCs „$(public_ip) $DOMAIN www.$DOMAIN“ eintragen und https://$DOMAIN öffnen (oder erst nach DNS)."
    echo "   2. DNS: A-Einträge für $DOMAIN und www.$DOMAIN auf $(public_ip) (CNAMEs auf Plesk löschen)."
    echo "   3. Zertifikat:  bash $0 certs"
    echo "   4. Plesk erst abschalten, wenn alles läuft. Sicherung vom Stand vorher: $safety"
}

# ---------------------------------------------------------------- Gameserver-Panel (Pelican, optional)
# Eigene Umsetzung nach https://pelican.dev/docs (Panel: getting-started, webserver-config, panel-setup, update; Wings: install).
# Installiert nur mit „ghostnode pelican install“ (oder „install --rolle=panel“); danach hält „ghostnode update“ es auf den festen
# Versionen oben (PEL_*), mit Backup vorher. Die GhostNode-Dienste (Webseite, Bot, HypeRate, Live, Lavalink, Mumble) bleiben unberührt.
#   Panel      /var/www/pelican (Benutzer „pelican“, eigener PHP-FPM-Pool /run/php/pelican.sock, nginx-Block panel.<domain>)
#   PHP        Version der Webseite, wenn ≥ 8.4 – sonst PHP 8.4 daneben (eigener Pool); „php“ auf der Kommandozeile bleibt die der Webseite
#   Datenbank  eigene Datenbank „pelican_panel“ + Benutzer in der vorhandenen MariaDB (≥ 10.11) – sonst MariaDB installieren, sonst SQLite
#   Wings      /usr/local/bin/pelican-wings + Dienst „pelican-wings“ (Name bewusst ≠ „wings“, damit die Pterodactyl-Erkennung unverändert bleibt)
#   Geheimnisse /etc/ghostnode/pelican.env (0600), erster Admin-Zugang /etc/ghostnode/pelican-admin.txt (0600) – nie in Ausgaben/Protokollen
PEL_DIR=/var/www/pelican
PEL_USER=pelican
PEL_HOME=/var/lib/ghostnode-pelican
PEL_BIN=/opt/ghostnode/pelican-bin          # php (Verweis auf die Panel-PHP-Version) + composer – nur für Panel-Befehle im PATH
PEL_CONF=$CONF_DIR/pelican.conf
PEL_SECRETS=$CONF_DIR/pelican.env
PEL_ADMIN_FILE=$CONF_DIR/pelican-admin.txt
PEL_STATE=/var/lib/ghostnode/pelican.json
PEL_WINGS_BIN=/usr/local/bin/pelican-wings
PEL_DB_NAME=pelican_panel
PEL_DB_USER=pelican
PEL_CONF_VARS=(PEL_HOST PEL_PHPV PEL_DB PEL_PANEL_INSTALLED PEL_WINGS_INSTALLED PEL_WINGS_API PEL_WINGS_SFTP PEL_SSO PEL_SSO_AUTO PEL_SUBPICK PEL_THEME)
PEL_SECRET_VARS=(PEL_DB_PASS PEL_OIDC_CLIENT_ID PEL_OIDC_SECRET)

pel_installed() { [ -f "$PEL_CONF" ]; }
pel_load() {
    # shellcheck source=/dev/null
    if [ -f "$PEL_CONF" ]; then . "$PEL_CONF"; fi
    # shellcheck source=/dev/null
    if [ -f "$PEL_SECRETS" ]; then . "$PEL_SECRETS"; fi
    PEL_HOST=${PEL_HOST:-panel.${DOMAIN:-example.org}}; PEL_WINGS_API=${PEL_WINGS_API:-8080}; PEL_WINGS_SFTP=${PEL_WINGS_SFTP:-2022}; PEL_THEME=${PEL_THEME:-1}; PEL_SUBPICK=${PEL_SUBPICK:-1}; PEL_SSO_AUTO=${PEL_SSO_AUTO:-1}
    return 0
}
pel_save() {
    save_kv "$PEL_CONF" "${PEL_CONF_VARS[@]}"; chmod 640 "$PEL_CONF"
    save_kv "$PEL_SECRETS" "${PEL_SECRET_VARS[@]}"; chmod 600 "$PEL_SECRETS"
}
# Befehl als Panel-Benutzer im Panel-Ordner – mit leerer Umgebung (die Geheimnisse dieses Scripts gehen nie an das Panel)
pel_run() { ( cd "$PEL_DIR" && runuser -u "$PEL_USER" -- env -i PATH="$PEL_BIN:/usr/local/bin:/usr/bin:/bin" HOME="$PEL_HOME" COMPOSER_HOME="$PEL_HOME/composer" LANG=C.UTF-8 "$@" ); }
pel_artisan() { pel_run php artisan "$@"; }
# kleines PHP im gestarteten Panel (Laravel) – Werte nur über Umgebungsvariablen, nie in der Befehlszeile
pel_php_boot() { local code=$1; shift; pel_run "$@" php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$code"; }
pel_fetch() {   # pel_fetch URL SHA256 ZIEL – laden und prüfen; bei falscher Prüfsumme nichts behalten (fail closed)
    local url=$1 sum=$2 out=$3
    rm -f "$out"
    curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m 600 -o "$out" "$url" || { rm -f "$out"; die "Download fehlgeschlagen: $url"; }
    if ! echo "$sum  $out" | sha256sum -c --quiet - >/dev/null 2>&1; then
        rm -f "$out"; die "Prüfsumme stimmt nicht (erwartet $sum): $url – abgebrochen, nichts verändert."
    fi
}
pel_ver_ge() { dpkg --compare-versions "$1" ge "$2"; }

pel_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    if [ "$PTERO" = 1 ]; then
        echo "${c_warn}⚠ Auf diesem Server läuft Pterodactyl (Panel und/oder Wings). Pelican wird NICHT darüber installiert.${c_0}"
        echo "  Umstieg (Pelican-Doku: https://pelican.dev/docs/guides/migrating-from-pterodactyl):"
        echo "   1. Backup: Datenbank, /var/www/pterodactyl und /etc/pterodactyl (ghostnode backup sichert nur die GhostNode-Teile)."
        echo "   2. Panel: Pterodactyl offline nehmen (php artisan down, pteroq abschalten, schedule:run aus dem Cron), dann mit dem"
        echo "      offiziellen migrate-panel.sh (oder von Hand: .env übernehmen, php artisan migrate --seed --force) umziehen."
        echo "   3. Wings auf jedem Node: migrate-wings.sh (oder Binärdatei tauschen, /etc/pterodactyl/config.yml → /etc/pelican/config.yml)."
        echo "   Nutzer, Server, Nodes, Eggs, Datenbanken, Backups und API-Schlüssel werden übernommen; Themes/Änderungen nicht."
        echo "  Dieses Script richtet Pelican nur auf Servern ohne Pterodactyl ein (eigene Wings „pelican-wings“) – nach dem Umzug bitte selbst pflegen."
        return 1
    fi
    if [ -d "$PEL_DIR" ] && ! pel_installed; then die "$PEL_DIR gibt es schon, wurde aber nicht von diesem Script eingerichtet – nichts verändert. (Eigenes Pelican? Dann bitte selbst pflegen.)"; fi
    [ "$HAS_SYSTEMD" = 1 ] || warn "Ohne systemd (Container?) laufen Warteschlange und Wings nicht als Dienst – nur zum Testen."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    case "$(dpkg --print-architecture)" in amd64) PEL_ARCH=amd64; PEL_WINGS_SHA256=$PEL_WINGS_SHA256_AMD64 ;; arm64) PEL_ARCH=arm64; PEL_WINGS_SHA256=$PEL_WINGS_SHA256_ARM64 ;; *) die "Pelican Wings gibt es nur für amd64/arm64." ;; esac
    local virt; virt=$(systemd-detect-virt 2>/dev/null || true)
    case "$virt" in openvz|lxc|lxc-libvirt) warn "Virtualisierung „$virt“: Wings (Docker) läuft dort meist nicht – das Panel geht trotzdem." ;; esac
}

pel_db_choose() {   # → PEL_DB=mariadb|sqlite (sicherste dokumentierte Wahl: MariaDB ≥ 10.11 / MySQL ≥ 8.4, sonst SQLite)
    [ -n "${PEL_DB:-}" ] && return 0
    local v cand
    if command -v mysqladmin >/dev/null && mysqladmin --protocol=socket -uroot ping >/dev/null 2>&1; then
        v=$(mysql --protocol=socket -uroot -N -e 'SELECT VERSION()' 2>/dev/null || true)
        if [[ "$v" == *MariaDB* ]] && pel_ver_ge "${v%%-*}" 10.11; then PEL_DB=mariadb; ok "vorhandene MariaDB ${v%%-*} wird mitbenutzt (eigene Datenbank „$PEL_DB_NAME“)"; return 0; fi
        if [[ "$v" != *MariaDB* ]] && [ -n "$v" ] && pel_ver_ge "${v%%-*}" 8.4; then PEL_DB=mariadb; ok "vorhandene MySQL ${v%%-*} wird mitbenutzt"; return 0; fi
        warn "Datenbank-Server ${v:-?} ist älter als von Pelican verlangt (MariaDB 10.11 / MySQL 8.4) – Panel nutzt SQLite."
    elif ! dpkg -l 'mariadb-server' 'mysql-server*' 2>/dev/null | grep -q '^ii'; then
        cand=$(apt-cache policy mariadb-server 2>/dev/null | awk '/Candidate:/{print $2}' | sed 's/^[0-9]*://')
        if [ -n "$cand" ] && [ "$cand" != "(none)" ] && pel_ver_ge "$cand" 10.11; then
            apt-get install -y -qq mariadb-server >/dev/null; svc enable mariadb
            local i; for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
            PEL_DB=mariadb; ok "MariaDB $cand für das Panel installiert"; return 0
        fi
    fi
    v=$(dpkg-query -W -f='${Version}' libsqlite3-0 2>/dev/null || true)
    pel_ver_ge "${v:-0}" 3.35 || die "Weder MariaDB ≥ 10.11 noch SQLite ≥ 3.35 verfügbar – Pelican kann hier nicht laufen."
    PEL_DB=sqlite; apt-get install -y -qq sqlite3 >/dev/null || true
    ok "Panel nutzt SQLite ($v) – Datei $PEL_DIR/database/database.sqlite"
}

pel_php_repo() {   # PHP $PEL_PHP aus dem Paketquellen-Zusatz (Debian: packages.sury.org, Ubuntu: PPA ondrej/php) – nur für php$PEL_PHP*
    local cand; cand=$(apt-cache policy "php$PEL_PHPV-fpm" 2>/dev/null | awk '/Candidate:/{print $2}')
    [ -n "$cand" ] && [ "$cand" != "(none)" ] && return 0
    step "PHP $PEL_PHPV-Paketquelle (nur für das Panel)"
    install -d -m 0755 /etc/apt/keyrings
    local tmp origin; tmp=$(mktemp -d)
    if [ "$ID" = debian ]; then
        curl -fsSL --proto '=https' -m 60 -o "$tmp/k.deb" https://packages.sury.org/debsuryorg-archive-keyring.deb || { rm -rf "$tmp"; die "Schlüssel von packages.sury.org nicht ladbar."; }
        dpkg-deb -x "$tmp/k.deb" "$tmp/x"
        gpg --show-keys --with-colons "$tmp/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" 2>/dev/null | grep -q "^fpr:*:*:*:*:*:*:*:*:$PEL_SURY_FPR:" \
            || { rm -rf "$tmp"; die "Schlüssel von packages.sury.org hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
        install -m 0644 "$tmp/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" /etc/apt/keyrings/ghostnode-php.gpg
        echo "deb [signed-by=/etc/apt/keyrings/ghostnode-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/ghostnode-php.list
        origin='origin packages.sury.org'
    else
        curl -fsSL --proto '=https' -m 60 "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$PEL_ONDREJ_FPR" | gpg --dearmor > "$tmp/k.gpg" 2>/dev/null || true
        gpg --show-keys --with-colons "$tmp/k.gpg" 2>/dev/null | grep -q "^fpr:*:*:*:*:*:*:*:*:$PEL_ONDREJ_FPR:" || { rm -rf "$tmp"; die "PPA-Schlüssel (ondrej/php) hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
        install -m 0644 "$tmp/k.gpg" /etc/apt/keyrings/ghostnode-php.gpg
        echo "deb [signed-by=/etc/apt/keyrings/ghostnode-php.gpg] https://ppa.launchpadcontent.net/ondrej/php/ubuntu $VERSION_CODENAME main" > /etc/apt/sources.list.d/ghostnode-php.list
        origin='release o=LP-PPA-ondrej-php'
    fi
    rm -rf "$tmp"
    # Zusatzquelle nur für PHP $PEL_PHPV: alles andere (auch die PHP-Version der Webseite) bleibt beim System
    printf 'Package: *\nPin: %s\nPin-Priority: 100\n\nPackage: php%s php%s-* php-common\nPin: %s\nPin-Priority: 500\n' "$origin" "$PEL_PHPV" "$PEL_PHPV" "$origin" > /etc/apt/preferences.d/ghostnode-php
    apt-get update -qq
    ok "Paketquelle für PHP $PEL_PHPV eingetragen (Vorrang nur für php$PEL_PHPV-Pakete)"
}

pel_php_setup() {
    local site=""; command -v php >/dev/null && site=$(php_ver)
    if [ -z "${PEL_PHPV:-}" ]; then
        if [ -n "$site" ] && pel_ver_ge "$site" 8.4 && ! pel_ver_ge "$site" 8.6; then PEL_PHPV=$site; else PEL_PHPV=$PEL_PHP; fi
    fi
    pel_php_repo
    local p=php$PEL_PHPV
    # shellcheck disable=SC2086
    install_quiet $p-fpm $p-cli $p-gd $p-mysql $p-mbstring $p-bcmath $p-xml $p-curl $p-zip $p-intl $p-sqlite3 curl tar unzip git \
        || die "PHP $PEL_PHPV ließ sich nicht installieren (Paketabhängigkeiten?) – nichts weiter verändert. Details: apt-get install $p-fpm"
    # „php“ bleibt die Version der Webseite (Cron, Kommandozeile, setup_web)
    if [ -n "$site" ] && [ "$site" != "$PEL_PHPV" ] && [ -x "/usr/bin/php$site" ]; then update-alternatives --set php "/usr/bin/php$site" >/dev/null 2>&1 || warn "update-alternatives php → $site fehlgeschlagen – bitte prüfen: php -v"; fi
    local mods m; mods=$("/usr/bin/php$PEL_PHPV" -m)
    for m in gd pdo_mysql mbstring bcmath xml curl zip intl pdo_sqlite; do grep -qix "$m" <<<"$mods" || die "PHP $PEL_PHPV: Erweiterung $m fehlt."; done
    local pool=/etc/php/$PEL_PHPV/fpm/pool.d/pelican.conf new
    new=$(printf '%s\n' "; erzeugt von ghostnode-root.sh – Gameserver-Panel (Pelican), eigener Benutzer und Socket" "[pelican]" "user = $PEL_USER" "group = $PEL_USER" \
        "listen = /run/php/pelican.sock" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660" \
        "pm = dynamic" "pm.max_children = 12" "pm.start_servers = 2" "pm.min_spare_servers = 1" "pm.max_spare_servers = 4" "pm.max_requests = 1000" \
        "php_admin_value[upload_max_filesize] = 100M" "php_admin_value[post_max_size] = 100M" "php_admin_value[memory_limit] = 256M" \
        "php_admin_value[date.timezone] = $TZ_NAME" "php_admin_flag[expose_php] = off" "php_admin_value[session.cookie_secure] = 1")
    if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool"; chmod 644 "$pool"
        if is_active "php$PEL_PHPV-fpm"; then svc reload "php$PEL_PHPV-fpm" 2>/dev/null || svc restart "php$PEL_PHPV-fpm"; fi
    fi
    svc enable "php$PEL_PHPV-fpm"
    install -d -m 0755 "$PEL_BIN"; ln -sfn "/usr/bin/php$PEL_PHPV" "$PEL_BIN/php"
    ok "PHP $PEL_PHPV für das Panel (Pool „pelican“)$([ -n "$site" ] && [ "$site" != "$PEL_PHPV" ] && echo " – Webseite bleibt auf PHP $site")"
}

pel_composer() {
    if [ -x "$PEL_BIN/composer" ] && echo "$PEL_COMPOSER_SHA256  $PEL_BIN/composer" | sha256sum -c --quiet - >/dev/null 2>&1; then return 0; fi
    local tmp; tmp=$(mktemp)
    pel_fetch "https://getcomposer.org/download/$PEL_COMPOSER_VERSION/composer.phar" "$PEL_COMPOSER_SHA256" "$tmp"
    install -m 0755 "$tmp" "$PEL_BIN/composer"; rm -f "$tmp"
    ok "Composer $PEL_COMPOSER_VERSION (Prüfsumme geprüft)"
}

pel_user() {
    id "$PEL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$PEL_HOME" --shell /usr/sbin/nologin "$PEL_USER"
    install -d -o "$PEL_USER" -g "$PEL_USER" -m 0750 "$PEL_HOME"
}

pel_panel_files() {   # Release-Archiv laden, prüfen und (über die alte Fassung) entpacken – .env, storage/ und plugins/ bleiben
    local work; work=$(mktemp -d /var/tmp/ghostnode-pelican.XXXXXX)
    pel_fetch "https://github.com/pelican-dev/panel/releases/download/$PEL_PANEL_VERSION/panel.tar.gz" "$PEL_PANEL_SHA256" "$work/panel.tar.gz"
    # zusätzlich gegen die veröffentlichte checksum.txt prüfen (beide müssen stimmen)
    if curl -fsSL --proto '=https' -m 60 -o "$work/checksum.txt" "https://github.com/pelican-dev/panel/releases/download/$PEL_PANEL_VERSION/checksum.txt"; then
        grep -q "^$PEL_PANEL_SHA256 " "$work/checksum.txt" || { rm -rf "$work"; die "checksum.txt der Veröffentlichung passt nicht zur fest eingetragenen Prüfsumme – abgebrochen."; }
    fi
    if tar -tzf "$work/panel.tar.gz" | grep -qE '^/|(^|/)\.\.(/|$)'; then rm -rf "$work"; die "Archiv enthält unsichere Pfade – abgebrochen."; fi
    install -d -m 0755 "$PEL_DIR"
    tar -xzf "$work/panel.tar.gz" -C "$PEL_DIR" --no-same-owner --no-same-permissions
    rm -rf "$work"
    pel_perms
    pel_run php "$PEL_BIN/composer" install --no-dev --optimize-autoloader --no-interaction --quiet || die "composer install im Panel fehlgeschlagen."
    ok "Panel-Dateien $PEL_PANEL_VERSION in $PEL_DIR (SHA-256 geprüft)"
}

pel_perms() {   # Panel gehört „pelican“; andere Benutzer (auch nginx) sehen nur public/ – .env, storage/ (Sitzungen) bleiben privat
    chown -R "$PEL_USER:$PEL_USER" "$PEL_DIR"
    chmod -R u+rwX,g+rX,g-w,o-rwx "$PEL_DIR"
    chmod o+x "$PEL_DIR"; chmod -R o+rX "$PEL_DIR/public"
    if [ -d "$PEL_DIR/storage/app/public" ]; then chmod o+x "$PEL_DIR/storage" "$PEL_DIR/storage/app"; chmod -R o+rX "$PEL_DIR/storage/app/public"; fi
    [ -f "$PEL_DIR/.env" ] && chmod 600 "$PEL_DIR/.env"
    return 0
}

pel_env() {   # .env einmal anlegen (APP_KEY per artisan, Datenbank-Zugang zufällig) – danach nie überschreiben
    local env=$PEL_DIR/.env
    if [ ! -f "$env" ]; then
        PEL_DB_PASS=${PEL_DB_PASS:-$(rand 32)}
        ( umask 077
          printf '%s\n' "# erzeugt von ghostnode-root.sh – APP_KEY nie verlieren (verschlüsselte Daten hängen daran); gesichert im täglichen Backup" \
            "APP_ENV=production" "APP_DEBUG=false" "APP_KEY=" "APP_URL=https://$PEL_HOST" "APP_INSTALLED=true" "APP_LOCALE=de" "APP_TIMEZONE=$TZ_NAME"
          if [ "$PEL_DB" = mariadb ]; then printf '%s\n' "DB_CONNECTION=mariadb" "DB_HOST=localhost" "DB_PORT=3306" "DB_SOCKET=/run/mysqld/mysqld.sock" \
                "DB_DATABASE=$PEL_DB_NAME" "DB_USERNAME=$PEL_DB_USER" "DB_PASSWORD=$PEL_DB_PASS"
          else printf '%s\n' "DB_CONNECTION=sqlite" "DB_DATABASE=database.sqlite"; fi
          printf '%s\n' "CACHE_STORE=file" "SESSION_DRIVER=file" "SESSION_SECURE_COOKIE=true" "QUEUE_CONNECTION=database" "MAIL_MAILER=log"
        ) > "$env"
        chown "$PEL_USER:$PEL_USER" "$env"; chmod 600 "$env"
        ok ".env angelegt (Datenbank-Zugang zufällig, nur in $env und $PEL_SECRETS)"
    fi
    # 9.5.3: .env kann aus der Panel-Vorlage stammen (APP_URL=http://panel.test, Web-Installer an, kein DB-Zugang) → eigene Werte erzwingen
    if ! grep -qx "APP_URL=https://$PEL_HOST" "$env" || ! grep -qx 'APP_INSTALLED=true' "$env" || ! grep -qx 'APP_ENV=production' "$env"; then
        local kv
        for kv in APP_ENV=production APP_DEBUG=false "APP_URL=https://$PEL_HOST" APP_INSTALLED=true APP_LOCALE=de "APP_TIMEZONE=$TZ_NAME" \
                  CACHE_STORE=file SESSION_DRIVER=file SESSION_SECURE_COOKIE=true QUEUE_CONNECTION=database; do pel_env_set "${kv%%=*}" "${kv#*=}"; done
        [ "$PEL_DB" = sqlite ] && { pel_env_set DB_CONNECTION sqlite; pel_env_set DB_DATABASE database.sqlite; }
        pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
        ok ".env angepasst: Adresse https://$PEL_HOST, Web-Installer aus (Einrichtung macht dieses Script)"
    fi
    if [ "$PEL_DB" = sqlite ] && [ ! -f "$PEL_DIR/database/database.sqlite" ]; then install -o "$PEL_USER" -g "$PEL_USER" -m 0640 /dev/null "$PEL_DIR/database/database.sqlite"; fi
    if ! grep -q '^APP_KEY=base64:' "$env"; then pel_artisan key:generate --force --no-interaction >/dev/null || die "APP_KEY konnte nicht erzeugt werden."; ok "APP_KEY erzeugt"; fi
}

pel_env_set() {   # pel_env_set KEY WERT – Zeile in der Panel-.env setzen/ergänzen (Wert nie auf einer Kommandozeile, Datei bleibt 0600)
    local env=$PEL_DIR/.env tmp
    tmp=$(mktemp "$env.XXXXXX") || return 1
    K=$1 V=$2 awk 'BEGIN{k=ENVIRON["K"]; v=ENVIRON["V"]} index($0, k "=") == 1 { if (!d) print k "=" v; d=1; next } { print } END { if (!d) print k "=" v }' "$env" > "$tmp"
    chmod 600 "$tmp"; chown "$PEL_USER:$PEL_USER" "$tmp" 2>/dev/null || true; mv -f "$tmp" "$env"
}
pel_db_setup() {
    [ "$PEL_DB" = mariadb ] || return 0
    local env=$PEL_DIR/.env
    local envpw; envpw=$(sed -n 's/^DB_PASSWORD=//p' "$env" 2>/dev/null | head -n1 | sed "s/^[\"']//; s/[\"']\$//")
    PEL_DB_PASS=${envpw:-${PEL_DB_PASS:-}}   # 9.5.3: die .env gilt (das Panel liest nur sie); pel_save übernimmt den Wert
    # 9.5.3: Sonderzeichen ($, #, Leerzeichen …) liest Laravel anders als mysql (z. B. „$x“ als Variable) → Anmeldung scheitert.
    # Nur Buchstaben/Ziffern sind auf beiden Seiten gleich – sonst ein neues Passwort (wird unten in .env und MariaDB gesetzt).
    if [ -n "$PEL_DB_PASS" ] && [[ ! "$PEL_DB_PASS" =~ ^[A-Za-z0-9]{16,}$ ]]; then
        PEL_DB_PASS=$(rand 32); warn "Datenbank-Passwort des Panels enthielt Zeichen, die Laravel anders liest – neues erzeugt (nur in $env und $PEL_SECRETS)"
    fi
    if [ -z "$PEL_DB_PASS" ]; then   # 9.5.3: fehlt überall → neues zufälliges Passwort (wird unten per ALTER USER gesetzt)
        PEL_DB_PASS=$(rand 32); ok "Datenbank-Passwort des Panels fehlte – neues erzeugt (nur in $env und $PEL_SECRETS)"
    fi
    if [ -f "$env" ] && { [ "$envpw" != "$PEL_DB_PASS" ] || ! grep -qx 'DB_CONNECTION=mariadb' "$env"; }; then   # .env muss zum Passwort passen, das unten gesetzt wird
        pel_env_set DB_CONNECTION mariadb; pel_env_set DB_HOST localhost; pel_env_set DB_PORT 3306; pel_env_set DB_SOCKET /run/mysqld/mysqld.sock
        pel_env_set DB_DATABASE "$PEL_DB_NAME"; pel_env_set DB_USERNAME "$PEL_DB_USER"; pel_env_set DB_PASSWORD "$PEL_DB_PASS"
    fi
    mysql --protocol=socket -uroot <<EOF || die "Panel-Datenbank/-Benutzer konnte nicht eingerichtet werden (MariaDB als root über den Socket)."
CREATE DATABASE IF NOT EXISTS \`$PEL_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$PEL_DB_USER'@'localhost' IDENTIFIED BY '$PEL_DB_PASS';
ALTER USER '$PEL_DB_USER'@'localhost' IDENTIFIED BY '$PEL_DB_PASS';
GRANT ALL PRIVILEGES ON \`$PEL_DB_NAME\`.* TO '$PEL_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    # 9.5.3: zwischengespeicherte Laravel-Einstellungen (altes Passwort) verwerfen, Warteschlange mit neuem Zugang starten
    pel_artisan config:clear --no-interaction >/dev/null 2>&1 || true
    PEL_RESTART_QUEUE=1
    # Probe: Anmeldung so, wie das Panel sie macht (Passwort über die Umgebung, nie auf der Kommandozeile)
    MYSQL_PWD=$PEL_DB_PASS mysql --protocol=socket -S /run/mysqld/mysqld.sock -u"$PEL_DB_USER" -N -e 'SELECT 1' "$PEL_DB_NAME" >/dev/null 2>&1 \
        || die "Anmeldung als „$PEL_DB_USER“ an „$PEL_DB_NAME“ klappt nicht – bitte „ghostnode bericht“ schicken (enthält keine Passwörter)."
    ok "Datenbank „$PEL_DB_NAME“, Benutzer „$PEL_DB_USER“ (nur lokal, Anmeldung geprüft)"
}

pel_migrate() {
    pel_artisan migrate --seed --force --no-interaction >/dev/null || die "Datenbank-Migration des Panels fehlgeschlagen – Protokoll: $PEL_DIR/storage/logs/"
    pel_artisan storage:link --no-interaction >/dev/null 2>&1 || true
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    ok "Datenbank aktuell (migrate --seed)"
}

pel_admin() {   # erster Admin: Einmal-Passwort nur in $PEL_ADMIN_FILE (0600), nie auf dem Bildschirm
    local have out; out=$(pel_php_boot 'echo PHP_EOL, "GNCOUNT=", App\Models\User::count(), PHP_EOL;' 2>&1) || true
    have=$(sed -n 's/^GNCOUNT=//p' <<<"$out" | tail -1)
    if ! [[ "$have" =~ ^[0-9]+$ ]]; then   # 9.5.3: Grund zeigen (erste Fehlerzeile, Geheimnisse maskiert)
        grep -m3 -E 'SQLSTATE|Exception|Error|error' <<<"$out" | cut -c1-260 | sed -E 's/(pass(word)?|secret|token|key)([=:] *)[^ ,;]{6,}/\1\3•••/Ig; s/^/    /' >&2 || true
        die "Das Panel startet nicht (Benutzer nicht lesbar, Grund oben) – Protokoll: $PEL_DIR/storage/logs/"
    fi
    [ "$have" = 0 ] || { ok "Panel-Konten vorhanden ($have) – kein neuer Admin"; return 0; }
    local pw mail="${LE_EMAIL:-admin@$DOMAIN}"
    pw="$(rand 20)-$(rand 6)"
    pel_php_boot '$s = $app->make(App\Services\Users\UserCreationService::class); $s->handle(["email" => getenv("GN_MAIL"), "username" => "admin", "password" => getenv("GN_PW"), "root_admin" => true]); echo "ok";' \
        GN_MAIL="$mail" GN_PW="$pw" >/dev/null || die "Admin-Konto im Panel konnte nicht angelegt werden."
    ( umask 077; printf '%s\n' "# Pelican-Panel – erster Zugang ($(date '+%d.%m.%Y %H:%M')). Nur für root. Nach der ersten Anmeldung Passwort ändern," \
        "# Zwei-Faktor einschalten und diese Datei löschen." "Adresse:  https://$PEL_HOST" "Benutzer: admin" "E-Mail:   $mail" "Passwort: $pw" > "$PEL_ADMIN_FILE" )
    chmod 600 "$PEL_ADMIN_FILE"
    ok "Admin „admin“ angelegt – Einmal-Passwort steht in $PEL_ADMIN_FILE (bei der ersten Anmeldung ändern)"
}

pel_units() {   # Warteschlange als Dienst, Aufgabenplaner über den vorhandenen Cron
    if [ "$HAS_SYSTEMD" = 1 ]; then
        cat > /etc/systemd/system/pelican-queue.service <<EOF
# erzeugt von ghostnode-root.sh – Warteschlange des Gameserver-Panels (Pelican)
[Unit]
Description=Pelican-Panel Warteschlange (GhostNode)
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
User=$PEL_USER
Group=$PEL_USER
WorkingDirectory=$PEL_DIR
Environment=PATH=$PEL_BIN:/usr/local/bin:/usr/bin:/bin
ExecStart=/usr/bin/php$PEL_PHPV $PEL_DIR/artisan queue:work --tries=3 --sleep=3
Restart=always
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ProtectHome=true

[Install]
WantedBy=multi-user.target
EOF
        systemctl daemon-reload; svc enable pelican-queue
        if [ "${PEL_RESTART_QUEUE:-0}" = 1 ]; then systemctl restart pelican-queue || true; fi
    fi
    printf '# erzeugt von ghostnode-root.sh – Aufgabenplaner des Gameserver-Panels (Pelican)\nSHELL=/bin/sh\nPATH=%s:/usr/local/bin:/usr/bin:/bin\n* * * * * %s /usr/bin/php%s %s/artisan schedule:run >/dev/null 2>&1\n' \
        "$PEL_BIN" "$PEL_USER" "$PEL_PHPV" "$PEL_DIR" > /etc/cron.d/ghostnode-pelican
    chmod 644 /etc/cron.d/ghostnode-pelican
    ok "Warteschlange (pelican-queue) und Aufgabenplaner (Cron jede Minute)"
}

# GhostNode-Anmeldung als Standard im Panel (nur mit PEL_SSO=1 und PEL_SSO_AUTO=1, „ghostnode pelican sso an|aus“).
# Quelle gelesen (nur zur Orientierung): Pelican v1.0.0-rc.4 routes/auth.php (GET /auth/oauth/redirect/{driver}), Filament-Panels
# app (/login), admin (/admin/login), server (/server/login), Abmelden POST …/logout → Weiterleitung auf die Login-Seite;
# app/Http/Controllers/Auth/OAuthController.php (Fehler → /auth/login → /login, Erfolg → „/“). Plugin „Generic OIDC Providers“ 1.2.0:
# Anbieter-Kennung „ghostnode“ = {driver}.
#   GET …/login         → 302 /auth/oauth/redirect/ghostnode, außer: ?lokal=1 (Notzugang: normale Panel-Anmeldung für das Admin-Konto),
#                         Abmelde-Marke gn_pel_lo (nach „Abmelden“ bis zum Schließen des Browsers bzw. bis zum Klick auf „GhostNode“),
#                         Versuchs-Marke gn_pel_try (60 s – schlägt die Anmeldung fehl, zeigt das Panel seine Login-Seite mit Fehler
#                         statt einer Schleife), Livewire-Seitenwechsel (X-Livewire-Navigate) und alles außer GET.
#   POST …/logout        setzt gn_pel_lo (keine sofortige Neu-Anmeldung nach dem Abmelden).
#   GET /auth/oauth/redirect/ghostnode   löscht gn_pel_lo (die Person wählt die GhostNode-Anmeldung ausdrücklich).
#   /admin/login → nach der Anmeldung (das Panel leitet immer auf „/“) einmal weiter nach /admin (nur dieser feste Pfad).
pel_sso_auto_on() { [ "${PEL_SSO:-0}" = 1 ] && [ "${PEL_SSO_AUTO:-1}" = 1 ]; }
pel_nginx_sec() {   # Sicherheits-Header (in Blöcken mit eigenem add_header werden die des Servers nicht geerbt)
    echo "$1add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "$1add_header X-Content-Type-Options nosniff always;"
    echo "$1add_header Referrer-Policy strict-origin-when-cross-origin always;"
}
pel_nginx_front() {   # Anfrage direkt an index.php des Panels (Laravel liest REQUEST_URI)
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;"
    echo "        fastcgi_param SCRIPT_NAME /index.php;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:/run/php/pelican.sock;"
}
pel_nginx_sso_map() {   # http-Ebene (vor den server-Blöcken)
    echo "map \"\$request_method:\$arg_lokal:\$cookie_gn_pel_lo:\$cookie_gn_pel_try:\$http_x_livewire_navigate\" \$gn_pel_sso { default 0; \"GET::::\" 1; }"
    echo "map \$uri \$gn_pel_next { default \"\"; ~^/admin/ /admin; }"
    echo "map \"\$request_method:\$cookie_gn_pel_next\" \$gn_pel_go { default 0; \"GET:/admin\" 1; }"
}
pel_nginx_sso_locations() {   # im HTTPS-Block
    local ck="Path=/; Secure; HttpOnly; SameSite=Lax"
    echo "    # GhostNode-Anmeldung als Standard – Notzugang: https://$PEL_HOST/login?lokal=1"
    echo "    location ~ ^/(admin/|server/)?login\$ {"
    echo "        if (\$gn_pel_sso) {"
    echo "            add_header Set-Cookie \"gn_pel_try=1; Max-Age=60; $ck\" always;"
    echo "            add_header Set-Cookie \"gn_pel_next=\$gn_pel_next; Max-Age=300; $ck\" always;"
    echo "            add_header Cache-Control \"no-store\" always;"
    echo "            return 302 /auth/oauth/redirect/ghostnode;"
    echo "        }"
    echo "        try_files \$uri /index.php?\$query_string;"
    echo "    }"
    echo "    location = /auth/oauth/redirect/ghostnode {"
    echo "        add_header Set-Cookie \"gn_pel_lo=; Max-Age=0; $ck\" always;"
    pel_nginx_sec "        "
    pel_nginx_front
    echo "    }"
    echo "    location ~ ^/(admin/|server/)?logout\$ {"
    echo "        add_header Set-Cookie \"gn_pel_lo=1; $ck\" always;"
    pel_nginx_sec "        "
    pel_nginx_front
    echo "    }"
    echo "    location = / {"
    echo "        if (\$gn_pel_go) {"
    echo "            add_header Set-Cookie \"gn_pel_next=; Max-Age=0; $ck\" always;"
    echo "            return 302 /admin;"
    echo "        }"
    echo "        try_files \$uri /index.php?\$query_string;"
    echo "    }"
}

pel_nginx() {   # eigener Block für panel.<domain>: ohne Zertifikat nur ACME + Hinweis (kein Login über http), mit Zertifikat HTTPS
    local f=/etc/nginx/sites-available/ghostnode-pelican.conf cert=/etc/letsencrypt/live/$PEL_HOST v6="" tls="" bak=""
    [ -s /proc/net/if_inet6 ] && v6=1
    [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] && tls=1
    install -d -m 0755 /var/www/letsencrypt
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    {
        echo "# erzeugt von ghostnode-root.sh – Gameserver-Panel (Pelican) $PEL_HOST (nicht von Hand ändern)"
        if [ -n "$tls" ] && pel_sso_auto_on; then pel_nginx_sso_map; fi
        echo "server {"
        echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
        echo "    server_name $PEL_HOST;"
        echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
        if [ -n "$tls" ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
        else echo "    location / { default_type text/plain; return 503 \"Gameserver-Panel: HTTPS-Zertifikat fehlt noch (ghostnode pelican install).\"; }"; fi
        echo "}"
        if [ -n "$tls" ]; then
            echo "server {"
            echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
            echo "    server_name $PEL_HOST;"
            echo "    root $PEL_DIR/public;"
            echo "    index index.php;"
            echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
            echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
            echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
            echo "    add_header X-Content-Type-Options nosniff always;"
            echo "    add_header Referrer-Policy strict-origin-when-cross-origin always;"
            echo "    access_log /var/log/nginx/ghostnode-pelican.access.log;"; echo "    error_log /var/log/nginx/ghostnode-pelican.error.log error;"
            echo "    client_max_body_size 100m;"; echo "    client_body_timeout 120s;"; echo "    sendfile off;"
            if pel_sso_auto_on; then pel_nginx_sso_locations; fi
            echo "    location / { try_files \$uri \$uri/ /index.php?\$query_string; }"
            echo "    location ~ \\.php\$ {"
            echo "        fastcgi_split_path_info ^(.+\\.php)(/.+)\$;"
            echo "        fastcgi_pass unix:/run/php/pelican.sock;"
            echo "        fastcgi_index index.php;"
            echo "        include fastcgi_params;"
            echo "        fastcgi_param PHP_VALUE \"upload_max_filesize = 100M \\n post_max_size=100M\";"
            echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
            echo "        fastcgi_param HTTP_PROXY \"\";"
            echo "        fastcgi_intercept_errors off;"
            echo "        fastcgi_buffer_size 16k;"; echo "        fastcgi_buffers 4 16k;"
            echo "        fastcgi_connect_timeout 300;"; echo "        fastcgi_send_timeout 300;"; echo "        fastcgi_read_timeout 300;"
            echo "    }"
            echo "    location ~ /\\.(?!well-known) { deny all; }"
            echo "}"
        fi
    } > "$f"
    ln -sf "$f" /etc/nginx/sites-enabled/ghostnode-pelican.conf
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f /etc/nginx/sites-enabled/ghostnode-pelican.conf "$f"; fi
        die "nginx-Konfiguration für $PEL_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    ok "nginx: $PEL_HOST → $PEL_DIR/public$([ -n "$tls" ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')$([ -n "$tls" ] && pel_sso_auto_on && echo ' · Anmeldung: nur GhostNode (automatisch, Notzugang /login?lokal=1)')"
}

pel_cert() {   # eigenes Zertifikat für panel.<domain> (Name = Host, so wie Wings es erwartet), gleiches Webroot-Verfahren wie „certs“
    local cert=/etc/letsencrypt/live/$PEL_HOST
    if [ -s "$cert/fullchain.pem" ]; then return 0; fi
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $PEL_HOST – später: $0 pelican install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $PEL_HOST. Später: $0 certs, dann $0 pelican install"; return 0; }
    if ! dns_ok "$PEL_HOST"; then
        warn "$PEL_HOST zeigt (noch) nicht auf diesen Server ($(public_ip)) – erwartet über den Wildcard-Eintrag „*“ der Domain. DNS prüfen (getent hosts $PEL_HOST), dann: $0 pelican install"
        return 0
    fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$PEL_HOST" -d "$PEL_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $PEL_HOST nicht erhalten – Port 80 offen? Später: $0 pelican install"; return 0; }
    # Wings liest das Zertifikat beim Start – nach jeder Verlängerung neu starten
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    printf '#!/bin/sh\n# erzeugt von ghostnode-root.sh – Wings nach Verlängerung des Panel-Zertifikats neu starten\n[ "$RENEWED_LINEAGE" = "%s" ] || exit 0\n(systemctl try-restart pelican-wings || true) >/dev/null 2>&1\n(systemctl try-reload-or-restart nginx || service nginx reload) >/dev/null 2>&1\nexit 0\n' "$cert" > /etc/letsencrypt/renewal-hooks/deploy/ghostnode-pelican.sh
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode-pelican.sh
    ok "Zertifikat für $PEL_HOST (Verlängerung automatisch)"
}

pel_plugin_heal() {   # 9.5.3: Plugin-Tabelle fehlt → Panel bootet nicht (Plugin liest beim Start „generic_oidc_providers“).
    # Plugin kurz parken, Migrationen (Panel + Plugin) nachholen, zurücklegen. Klappt das nicht: Plugin bleibt geparkt, Panel läuft ohne GhostNode-Anmeldung.
    local p=$PEL_DIR/plugins/generic-oidc-providers park=$PEL_HOME/plugin-park out
    [ -d "$p" ] || return 0
    out=$(pel_php_boot 'echo PHP_EOL, "GNBOOT=ok", PHP_EOL;' 2>&1) || true
    grep -q '^GNBOOT=ok' <<<"$out" && return 0
    grep -q 'generic_oidc_providers' <<<"$out" || return 0
    warn "Plugin-Tabelle „generic_oidc_providers“ fehlt – wird nachgeholt (Plugin dafür kurz geparkt)."
    rm -rf "$park"; install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$park"
    mv "$p" "$park/"
    pel_artisan migrate --force --no-interaction >/dev/null 2>&1 || true
    if [ -d "$park/generic-oidc-providers/database/migrations" ]; then
        pel_artisan migrate --force --no-interaction --realpath --path="$park/generic-oidc-providers/database/migrations" >/dev/null 2>&1 || true
    fi
    mv "$park/generic-oidc-providers" "$PEL_DIR/plugins/"
    out=$(pel_php_boot 'echo PHP_EOL, "GNBOOT=ok", PHP_EOL;' 2>&1) || true
    if grep -q '^GNBOOT=ok' <<<"$out"; then ok "Plugin-Tabelle angelegt – Panel startet wieder"; rm -rf "$park"; return 0; fi
    mv "$p" "$park/"; PEL_SSO_SKIP=1
    warn "Plugin „Generic OIDC Providers“ geparkt ($park) – Panel läuft mit eigener Anmeldung; „Mit GhostNode anmelden“ bleibt aus."
}

pel_sso() {   # „Mit GhostNode anmelden“: offizielles Plugin „Generic OIDC Providers“ + OIDC-App auf der Webseite (Recht panel.access)
    PEL_SSO=0
    [ "${PEL_SSO_SKIP:-0}" = 1 ] && return 0
    if ! want web; then warn "Webseite läuft nicht auf diesem Server – Anmeldung mit GhostNode bitte später einrichten (Panel geht mit eigener Anmeldung)."; return 0; fi
    [ -f "$WEB_DIR/tools/pelican-oidc.php" ] || { warn "Webseite zu alt für die Panel-Anmeldung – zuerst: $0 update"; return 0; }
    [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ] || { warn "Anmeldung mit GhostNode erst mit HTTPS für $PEL_HOST."; return 0; }
    local tmp; tmp=$(mktemp -d)
    if [ ! -f "$PEL_DIR/plugins/generic-oidc-providers/plugin.json" ] || [ "$(cat "$PEL_DIR/plugins/.ghostnode-oidc-commit" 2>/dev/null)" != "$PEL_PLUGINS_COMMIT" ]; then
        git -c advice.detachedHead=false clone -q --filter=blob:none --no-checkout https://github.com/pelican-dev/plugins "$tmp/p" \
            && git -C "$tmp/p" -c advice.detachedHead=false checkout -q "$PEL_PLUGINS_COMMIT" -- generic-oidc-providers \
            && [ "$(git -C "$tmp/p" rev-parse "$PEL_PLUGINS_COMMIT^{commit}")" = "$PEL_PLUGINS_COMMIT" ] \
            || { rm -rf "$tmp"; warn "Plugin „Generic OIDC Providers“ nicht ladbar – Anmeldung mit GhostNode bleibt aus."; return 0; }
        rm -rf "$PEL_DIR/plugins/generic-oidc-providers"
        cp -a "$tmp/p/generic-oidc-providers" "$PEL_DIR/plugins/"
        echo "$PEL_PLUGINS_COMMIT" > "$PEL_DIR/plugins/.ghostnode-oidc-commit"
        chown -R "$PEL_USER:$PEL_USER" "$PEL_DIR/plugins"
    fi
    rm -rf "$tmp"
    pel_artisan p:plugin:install generic-oidc-providers --no-interaction >/dev/null 2>&1 || true   # meldet „already installed“, wenn schon da
    pel_artisan p:plugin:composer --no-interaction >/dev/null 2>&1 || true
    # OIDC-App auf der Webseite (idempotent); neues Geheimnis nur beim Anlegen oder wenn es hier fehlt
    local rot=() out cid sec
    [ -n "${PEL_OIDC_SECRET:-}" ] || rot=(--rotate)
    out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pelican-oidc.php" ensure "--panel-url=https://$PEL_HOST" "${rot[@]}") || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostNode bleibt aus."; return 0; }
    cid=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
    sec=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] || { warn "OIDC-App: unerwartete Antwort der Webseite – Anmeldung mit GhostNode bleibt aus."; return 0; }
    [ -n "$sec" ] && PEL_OIDC_SECRET=$sec
    PEL_OIDC_CLIENT_ID=$cid
    pel_save
    pel_php_boot '$m = Boy132\GenericOIDCProviders\Models\GenericOIDCProvider::firstOrNew(["id" => "ghostnode"]);
        $m->fill(["display_name" => "GhostNode", "display_color" => "#38d5e6", "base_url" => getenv("GN_BASE"), "client_id" => getenv("GN_CID"), "client_secret" => getenv("GN_SEC"),
            "create_missing_users" => true, "link_missing_users" => false, "verify_jwt" => true, "use_pkce" => true]);
        $m->save(); echo "ok";' GN_BASE="https://$DOMAIN" GN_CID="$PEL_OIDC_CLIENT_ID" GN_SEC="$PEL_OIDC_SECRET" >/dev/null 2>&1 \
        || { warn "OIDC-Anbieter im Panel nicht gespeichert (Plugin-Version?) – Anmeldung mit GhostNode bleibt aus. Protokoll: $PEL_DIR/storage/logs/"; return 0; }
    PEL_SSO=1
    ok "„Mit GhostNode anmelden“ im Panel (nur Konten mit Recht „panel.access“; Panel-Admin + 2FA bleiben als Rückfall)"
}

# >>> gn-sso (Superuser → Admin in Panel/Mastodon, GhostNode-Anmeldung als Standard – Tests: tools/tests/sso_root_test.sh)
# Wer auf der Webseite Superuser ist (/etc/ghostnode/superusers, „ghostnode superuser @name“), wird im Gameserver-Panel „Root Admin“
# und in Mastodon „Admin“ – aber nur das Konto, das über „Mit GhostNode anmelden“ mit genau diesem Webseiten-Konto verknüpft ist
# (OIDC-„sub“ = Konto-Nummer der Webseite, inc/modules/oidc.php). Entzogen wird nur, was dieser Abgleich selbst vergeben hat
# (Liste in /etc/ghostnode/sso-admin-<dienst>.json, 0600 root). Das lokale Panel-Konto „admin“ und Mastodon-„Owner“ bleiben unberührt.
# Läuft bei „ghostnode pelican|mastodon update“, nach „ghostnode superuser …“ und alle 10 Minuten über den Agent.
sso_superusers_text() { if [ -f "$CONF_DIR/superusers" ]; then grep -v '^[[:space:]]*\(#\|$\)' "$CONF_DIR/superusers" || true; fi; }
sso_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/sso-admin.php" "$@"); }
sso_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/sso-admin.php" ]; }
sso_subs() {   # sso_subs DIENST → Komma-Liste der „sub“ aller Superuser mit dem Recht des Dienstes (Rückgabe 1 = Webseite nicht erreichbar)
    local out
    out=$(sso_superusers_text | sso_web_tool subs "--dienst=$1" 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -I -c 'import sys,json,re; d=json.load(sys.stdin)["subs"]; print(",".join(sorted({str(v) for v in d.values() if re.fullmatch(r"\d{1,12}", str(v))})))' 2>/dev/null
}
sso_state_get() { local f=$CONF_DIR/sso-admin-$1.json; if [ -s "$f" ]; then cat "$f"; else echo "$2"; fi; }
sso_state_put() { local f=$CONF_DIR/sso-admin-$1.json; ( umask 077; printf '%s\n' "$2" > "$f.tmp" ); chmod 600 "$f.tmp"; chown root:root "$f.tmp" 2>/dev/null || true; mv -f "$f.tmp" "$f"; }
sso_result() { printf '%s\n' "$1" | sed -n 's/^GNSYNC=\({.*}\)[[:space:]]*$/\1/p' | tail -1; }   # JSON hinter „GNSYNC=“
sso_json() {   # sso_json JSON SCHLÜSSEL → Wert (Liste/Objekt als JSON, Zahl als Anzahl mit „#“)
    python3 -I -c 'import sys,json
d=json.loads(sys.argv[1]); k=sys.argv[2]
if k.startswith("#"): print(len(d.get(k[1:]) or []))
else: print(json.dumps(d.get(k, []), separators=(",", ":")))' "$1" "$2" 2>/dev/null
}
sso_valid() { python3 -I -c 'import sys,json; d=json.loads(sys.argv[1]); assert isinstance(d, dict) and all(k in d for k in ("managed","granted","revoked","admins"))' "$1" 2>/dev/null; }

# Panel (Laravel, im gestarteten Panel über pel_php_boot): Rolle „Root Admin“ (Pelican rc.4: app/Models/Role.php ROOT_ADMIN, Spatie-Rollen),
# Verknüpfung users.oauth->ghostnode = sub (OAuthService::linkUser). Nie die letzte Root-Admin-Rolle entziehen.
PEL_ADMIN_SYNC_PHP='$want = array_values(array_filter(explode(",", (string)getenv("GN_SUBS")), fn($s) => (bool)preg_match("/^[0-9]{1,12}$/", $s)));
$prev = array_values(array_map("intval", (array)(json_decode((string)getenv("GN_PREV"), true) ?: [])));
$role = App\Models\Role::getRootAdmin();
$managed = []; $granted = []; $revoked = []; $admins = [];
foreach ($want as $sub) {
    $u = App\Models\User::query()->whereJsonContains("oauth->ghostnode", $sub)->first();
    if (!$u) continue;
    if ($u->isRootAdmin()) { if (in_array((int)$u->id, $prev, true)) $managed[] = (int)$u->id; $admins[] = $sub; continue; }
    $u->assignRole($role); $managed[] = (int)$u->id; $granted[] = $sub; $admins[] = $sub;
}
foreach ($prev as $id) {
    if (in_array($id, $managed, true)) continue;
    $u = App\Models\User::find($id);
    if (!$u || !$u->isRootAdmin()) continue;
    if ($u->isLastRootAdmin()) { $managed[] = $id; continue; }
    $u->removeRole($role); $revoked[] = (string)(($u->oauth ?? [])["ghostnode"] ?? "");
}
echo PHP_EOL, "GNSYNC=", json_encode(["managed" => $managed, "granted" => $granted, "revoked" => $revoked, "admins" => $admins]), PHP_EOL;'
pel_admin_sync() {   # → 0 abgeglichen/nichts zu tun, 1 Fehler (nichts verändert am Zustand)
    pel_installed || return 0
    pel_load
    [ "${PEL_SSO:-0}" = 1 ] || return 0
    sso_web_ok || return 0
    local subs prev out res
    subs=$(sso_subs pelican) || { warn "Panel-Admin für Superuser: Webseite nicht erreichbar – übersprungen."; return 1; }
    prev=$(sso_state_get pelican '{"managed":[],"granted":[],"revoked":[],"admins":[]}')
    out=$(pel_php_boot "$PEL_ADMIN_SYNC_PHP" GN_SUBS="$subs" GN_PREV="$(sso_json "$prev" managed)" 2>&1) || true
    res=$(sso_result "$out")
    sso_valid "$res" || { warn "Panel-Admin für Superuser: Abgleich im Panel fehlgeschlagen (Protokoll: $PEL_DIR/storage/logs/)."; return 1; }
    sso_state_put pelican "$res"
    printf '%s' "$res" | sso_web_tool log --dienst=pelican >/dev/null 2>&1 || true
    pel_state
    ok "Panel-Admin für Superuser: $(sso_json "$res" '#admins') Admin(s) über GhostNode · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
}
pel_sso_cmd() {   # ghostnode pelican sso [an|aus|status]
    pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"
    pel_load
    case "${1:-status}" in
        status) echo "Anmeldung im Panel: $(pel_sso_auto_on && echo 'nur GhostNode (automatisch) – Notzugang https://'"$PEL_HOST"'/login?lokal=1' || { [ "${PEL_SSO:-0}" = 1 ] && echo 'GhostNode + eigene (Knopf auf der Login-Seite)' || echo 'nur eigene Panel-Konten (GhostNode nicht eingerichtet)'; })"
            echo "  Superuser = Panel-Admin (über GhostNode-Anmeldung): $(sso_json "$(sso_state_get pelican '{}')" '#admins') verknüpft · ändern: ghostnode pelican sso an|aus" ;;
        an|aus)
            [ "$1" = an ] && [ "${PEL_SSO:-0}" != 1 ] && die "„Mit GhostNode anmelden“ ist im Panel nicht eingerichtet – zuerst: ghostnode pelican update"
            local want_v; want_v=$([ "$1" = an ] && echo 1 || echo 0)
            PEL_SSO_AUTO=$want_v; pel_save; pel_nginx; pel_state
            ok "Panel-Anmeldung: $([ "$want_v" = 1 ] && echo 'nur GhostNode (automatisch) · Notzugang /login?lokal=1' || echo 'GhostNode + eigene (normale Login-Seite)')" ;;
        *) die "Aufruf: ghostnode pelican sso [an|aus|status]" ;;
    esac
}
sso_cmd() {   # ghostnode sso [status|admin-sync]
    case "${ARGS[0]:-status}" in
        admin-sync|abgleich)
            exec 9>/run/ghostnode-sso-sync.lock 2>/dev/null || exec 9>"$CONF_DIR/.sso-sync.lock"
            flock -n 9 || { ok "Abgleich läuft schon."; return 0; }
            local rc=0
            pel_admin_sync || rc=1
            if declare -F mstdn_admin_sync >/dev/null; then mstdn_admin_sync || rc=1; fi
            return $rc ;;
        status) pel_installed && pel_sso_cmd status; if mstdn_installed; then mstdn_sso_cmd status; fi; return 0 ;;
        *) die "Aufruf: ghostnode sso [status|admin-sync]" ;;
    esac
}
# <<< gn-sso

# >>> gn-pellimits (Panel-Grenzen je Rolle + Sperren bei entzogenem Panel-Recht – Tests: tools/tests/pellimits_root_test.sh)
# Gameserver-Panel (Pelican) mit dem Plugin „User Creatable Servers“ (Boy132, github.com/pelican-dev/plugins, GPL-3.0 – nur das
# Datenmodell gelesen, kein Code übernommen): Tabelle user_resource_limits (user_id eindeutig, cpu %, memory MiB, disk MiB,
# server_limit; 0/leer = unbegrenzt). Das Plugin prüft die Grenzen selbst beim Anlegen (auch die Server-Anzahl).
# Soll-Stand kommt von der Webseite (tools/pel-limits.php export, Superuser-Liste über stdin wie bei „gn-sso“): wer das Recht des
# Panels hat und welche Stufen passen; die höchste Stufe gewinnt (hier, plim_py plan). Verknüpfung Webseite ↔ Panel wie beim
# Superuser-Abgleich: users.oauth->ghostnode = OIDC-„sub“ = Konto-Nummer der Webseite.
#   • Grenzen: nur für verknüpfte Konten, nie für die als „manuell“ markierten (Liste aus der Admin-Karte); Einträge, die wir angelegt
#     haben, werden wieder entfernt, wenn das Recht weg ist (ohne Eintrag kann man im Plugin nichts anlegen).
#   • Recht entzogen / Konto gesperrt oder abgelaufen: alle Server der Person sperren – über Pelicans eigenen SuspensionService
#     (app/Services/Servers/SuspensionService.php in $PEL_PANEL_VERSION: setzt servers.status und meldet es an Wings). Nie löschen.
#     Recht zurück → nur die Server freigeben, die WIR gesperrt haben (Liste in $PLIM_STATE). Panel-Root-Admins werden nie gesperrt.
#   • Zu viele Server (z. B. Stufe gesenkt): nichts löschen, nur melden (Karte, Protokoll).
# Läuft bei „ghostnode update“ (pel_install), mit „ghostnode pelican grenzen sync“ und jede Minute über den Agent („auto“: nur bei
# geändertem Soll-Stand – Hash – oder spätestens alle $PLIM_FULL_EVERY Sekunden, damit neue Server gesperrter Personen auffallen).
PLIM_STATE=$CONF_DIR/pellimits-state.json          # 0600 root: Hash, von uns gesperrte Server, von uns gesetzte Grenzen
PLIM_STATUS=/var/lib/ghostnode/pellimits.json      # 0640 root:<Web-Benutzer>: Anzeige in Admin → Server
PLIM_LOG=/var/log/ghostnode-pellimits.log
PLIM_LOCK=/run/ghostnode-pellimits.lock
PLIM_FULL_EVERY=900
PLIM_MAX_IN=8000000                                # Obergrenze für den Soll-Stand (Zeichen) – geht über stdin ins Panel
plim_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$PLIM_LOG" 2>/dev/null || true; }
plim_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pel-limits.php" "$@"); }
plim_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/pel-limits.php" ]; }
plim_state_get() { if [ -s "$PLIM_STATE" ]; then cat "$PLIM_STATE"; else echo '{}'; fi; }
plim_state_put() { ( umask 077; printf '%s\n' "$1" > "$PLIM_STATE.tmp" ); chmod 600 "$PLIM_STATE.tmp"; chown root:root "$PLIM_STATE.tmp" 2>/dev/null || true; mv -f "$PLIM_STATE.tmp" "$PLIM_STATE"; }
plim_status_put() {
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$PLIM_STATUS")" 2>/dev/null || true
    printf '%s\n' "$1" > "$PLIM_STATUS.tmp"; chown root:"$APP_USER" "$PLIM_STATUS.tmp" 2>/dev/null || true; chmod 640 "$PLIM_STATUS.tmp"; mv -f "$PLIM_STATUS.tmp" "$PLIM_STATUS"
}
# Python-Helfer (streng: was nicht passt, wird abgelehnt – nie halb übernommen). Aufruf: plim_py BEFEHL [ARG …], Eingabe teils über stdin;
# ein ARG „@Datei“ wird aus der Datei gelesen (große JSON-Werte nie auf der Kommandozeile: Linux erlaubt dort höchstens 128 KiB je Wert).
#   plan              stdin = Antwort der Webseite → Soll-Stand {"users": {sub: {t, servers, cpu, memory, disk}}, "manual": [ids]} (sortiert)
#   input W S         Soll-Stand + alter Zustand → Eingabe fürs Panel {"want", "susp", "managed"}
#   valid R           Ergebnis des Panels prüfen (Exit 0/1)
#   state R S H N     neuer Zustand · weblog R S → nur Änderungen fürs Protokoll der Webseite (neue Überschreitungen)
#   lines R           Zeilen fürs Root-Protokoll · status R N → Anzeige für die Admin-Karte · sum R → Kurzmeldung · get J K → Wert
PLIM_PY='import sys, json, re
cmd = sys.argv[1]; a = [open(x[1:], encoding="utf-8").read() if x.startswith("@") else x for x in sys.argv[2:]]
SUB = re.compile(r"[0-9]{1,12}")
def idok(v): return type(v) is int and 0 < v <= 4294967295
def load(s):
    d = json.loads(s); assert isinstance(d, dict); return d
def out(d): print(json.dumps(d, sort_keys=True, separators=(",", ":"), ensure_ascii=False))
if cmd == "plan":
    d = load(sys.stdin.read())
    assert d.get("v") == 1 and d.get("ok") is True
    tiers = d["tiers"]; assert isinstance(tiers, list) and 1 <= len(tiers) <= 10
    order = []; tv = {}
    for t in tiers:
        assert isinstance(t, dict)
        k = t["key"]; assert isinstance(k, str) and re.fullmatch(r"[a-z]{1,20}", k) and k not in tv
        v = {}
        for f, mx in (("servers", 1000), ("cpu", 100000), ("memory", 4096 * 1024), ("disk", 100000 * 1024)):
            x = t[f]; assert type(x) is int and 0 <= x <= mx; v[f] = x
        tv[k] = v; order.append(k)
    users = d["users"]; assert isinstance(users, dict) and len(users) <= 100000
    res = {}
    for sub, cand in users.items():
        assert SUB.fullmatch(sub) and isinstance(cand, list)
        ks = [k for k in cand if isinstance(k, str) and k in tv]
        best = min(ks, key=order.index) if ks else order[-1]   # Recht da, aber keine Stufe erkannt → unterste Stufe
        res[sub] = dict(tv[best], t=best)
    man = d.get("manual", []); assert isinstance(man, list) and len(man) <= 500 and all(idok(i) for i in man)
    out({"users": res, "manual": sorted(set(man))})
elif cmd == "input":
    w = load(a[0]); s = load(a[1])
    susp = {k: v for k, v in (s.get("susp") or {}).items() if re.fullmatch(r"[0-9]{1,10}", k) and idok(v)}
    out({"want": w, "susp": susp, "managed": [i for i in (s.get("managed") or []) if idok(i)]})
elif cmd == "valid":
    r = load(a[0])
    for k in ("limits", "removed", "suspended", "unsuspended", "over", "users", "errors", "managed"): assert isinstance(r.get(k), list), k
    assert isinstance(r.get("susp"), dict) and isinstance(r.get("plugin"), bool)
    assert all(re.fullmatch(r"[0-9]{1,10}", k) and idok(v) for k, v in r["susp"].items()) and all(idok(i) for i in r["managed"])
elif cmd == "state":
    r = load(a[0]); s = load(a[1]); h = a[2]; now = int(a[3])
    assert re.fullmatch(r"[0-9a-f]{64}", h)
    full = now if not r["errors"] else now - int(a[4]) + 300   # bei Fehlern in 5 Minuten noch einmal
    over = sorted("%d:%d" % (int(x.get("user", 0)), int(x.get("servers", 0))) for x in r["over"] if isinstance(x, dict))
    out({"hash": h, "full": full, "susp": r["susp"], "managed": r["managed"], "over": over})
elif cmd == "weblog":
    r = load(a[0]); s = load(a[1]); prev = set(s.get("over") or [])
    o = [x for x in r["over"] if isinstance(x, dict) and "%d:%d" % (int(x.get("user", 0)), int(x.get("servers", 0))) not in prev]
    w = {"suspended": r["suspended"], "unsuspended": r["unsuspended"], "over": o, "limits": r["limits"]}
    out(w if any(w.values()) else {})
elif cmd == "lines":
    r = load(a[0])
    for x in r["suspended"]: print("GESPERRT Server #%d (Panel-Benutzer #%d, Webseite #%s): Panel-Recht entzogen/gesperrt" % (int(x.get("server", 0)), int(x.get("user", 0)), x.get("sub", "?")))
    for x in r["unsuspended"]: print("FREIGEGEBEN Server #%d (Panel-Benutzer #%d, Webseite #%s)" % (int(x.get("server", 0)), int(x.get("user", 0)), x.get("sub", "?")))
    for x in r["limits"]: print("GRENZEN Panel-Benutzer #%d → %s" % (int(x.get("user", 0)), x.get("tier", "?")))
    for x in r["removed"]: print("GRENZEN ENTFERNT Panel-Benutzer #%d (kein Panel-Recht)" % int(x.get("user", 0)))
    for x in r["over"]: print("ZU VIELE SERVER Panel-Benutzer #%d: %d von erlaubt %d (nichts gelöscht)" % (int(x.get("user", 0)), int(x.get("servers", 0)), int(x.get("allowed", 0))))
    for e in r["errors"]: print("FEHLER " + str(e)[:300].replace("\n", " "))
elif cmd == "status":
    r = load(a[0])
    out({"updated": int(a[1]), "plugin": r["plugin"], "users": r["users"][:300], "suspended_total": len(r["susp"]), "errors": [str(e)[:300] for e in r["errors"]][:10]})
elif cmd == "sum":
    r = load(a[0])
    print("%d Konto/Konten · %d Grenzen gesetzt · %d gesperrt · %d freigegeben · %d mit zu vielen Servern%s" % (len(r["users"]), len(r["limits"]), len(r["suspended"]), len(r["unsuspended"]), len(r["over"]), "" if r["plugin"] else " · Plugin „User Creatable Servers“ fehlt (nur Sperren)"))
elif cmd == "get":
    v = load(a[0]).get(a[1], ""); print(v if not isinstance(v, (dict, list)) else len(v))
'
plim_py() { python3 -I -c "$PLIM_PY" "$@" 2>/dev/null; }

# Panel-Teil (Laravel, über pel_php_boot): Eingabe nur als JSON über stdin (nie in den Code eingesetzt), Datenbank nur über
# Eloquent/Query-Builder mit gebundenen Werten. Schreibt nur user_resource_limits und die Sperre der Server (SuspensionService).
PEL_LIMITS_PHP='$in = json_decode((string)stream_get_contents(STDIN, 8000000), true);
$emit = function (array $r) { echo PHP_EOL, "GNPLIM=", json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL; };
if (!is_array($in) || !is_array($in["want"]["users"] ?? null)) { echo PHP_EOL, "GNPLIM-FEHLER=Eingabe", PHP_EOL; exit(1); }
$want = $in["want"]["users"];
$manual = array_values(array_filter(array_map("intval", (array)($in["want"]["manual"] ?? []))));
$prevManaged = array_values(array_filter(array_map("intval", (array)($in["managed"] ?? []))));
$plugin = Illuminate\Support\Facades\Schema::hasTable("user_resource_limits");
$svc = app(App\Services\Servers\SuspensionService::class);
$r = ["plugin" => $plugin, "limits" => [], "removed" => [], "suspended" => [], "unsuspended" => [], "over" => [], "users" => [], "errors" => [], "susp" => [], "managed" => []];
$susp = [];
foreach ((array)($in["susp"] ?? []) as $sid => $uid) { $s = App\Models\Server::find((int)$sid); if ($s && $s->isSuspended()) $susp[(int)$sid] = (int)$uid; }
$linked = [];
foreach (App\Models\User::query()->orderBy("id")->cursor() as $u) {
    $sub = (string)((is_array($u->oauth) ? $u->oauth : [])["ghostnode"] ?? "");
    if (preg_match("/^[0-9]{1,12}$/", $sub)) $linked[] = [$u, $sub];
}
$stop = !$want && $linked;
if ($stop) $r["errors"][] = "Sicherheitsstopp: die Webseite meldet niemanden mit Panel-Recht – nichts gesperrt.";
$toggle = function (App\Models\Server $s, bool $on) use ($svc, &$r): bool {
    if (!is_null($s->transfer)) { $r["errors"][] = "Server #" . $s->id . " wird gerade umgezogen – später noch einmal."; return false; }
    try { $svc->handle($s, $on ? App\Enums\SuspendAction::Suspend : App\Enums\SuspendAction::Unsuspend); }
    catch (Throwable $e) {
        $s->refresh();
        if ($s->isSuspended() !== $on) { $r["errors"][] = "Server #" . $s->id . ": " . mb_substr($e->getMessage(), 0, 200); return false; }
        $r["errors"][] = "Server #" . $s->id . ": im Panel " . ($on ? "gesperrt" : "freigegeben") . ", Wings nicht erreicht (" . mb_substr($e->getMessage(), 0, 120) . ")";
    }
    return true;
};
$managed = [];
foreach ($linked as [$u, $sub]) {
    $uid = (int)$u->id; $isManual = in_array($uid, $manual, true);
    $servers = App\Models\Server::query()->where("owner_id", $uid)->get();
    $row = ["id" => $uid, "username" => mb_substr((string)$u->username, 0, 60), "sub" => $sub, "tier" => "", "servers" => $servers->count(), "over" => false, "suspended" => 0, "manual" => $isManual];
    if ($isManual) { if (in_array($uid, $prevManaged, true)) $managed[] = $uid; $row["suspended"] = count(array_keys($susp, $uid, true)); $r["users"][] = $row; continue; }
    $w = $want[$sub] ?? null;
    if (is_array($w)) {
        $row["tier"] = preg_replace("/[^a-z]/", "", (string)($w["t"] ?? ""));
        $lim = ["cpu" => max(0, (int)($w["cpu"] ?? 0)), "memory" => max(0, (int)($w["memory"] ?? 0)), "disk" => max(0, (int)($w["disk"] ?? 0))];
        $cnt = max(0, (int)($w["servers"] ?? 0)); $lim["server_limit"] = $cnt > 0 ? $cnt : null;
        if ($plugin) {
            $cur = Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->first();
            $same = $cur && (int)$cur->cpu === $lim["cpu"] && (int)$cur->memory === $lim["memory"] && (int)$cur->disk === $lim["disk"] && (is_null($cur->server_limit) ? null : (int)$cur->server_limit) === $lim["server_limit"];
            if (!$cur) { Illuminate\Support\Facades\DB::table("user_resource_limits")->insert($lim + ["user_id" => $uid, "created_at" => now(), "updated_at" => now()]); }
            elseif (!$same) { Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->update($lim + ["updated_at" => now()]); }
            if (!$cur || !$same) $r["limits"][] = ["user" => $uid, "sub" => $sub, "tier" => $row["tier"]];
            if (!$cur || in_array($uid, $prevManaged, true) || !$same) $managed[] = $uid;
        }
        if ($cnt > 0 && $servers->count() > $cnt) { $row["over"] = true; $r["over"][] = ["user" => $uid, "sub" => $sub, "servers" => $servers->count(), "allowed" => $cnt]; }
        foreach ($servers as $s) {
            if (($susp[(int)$s->id] ?? null) !== $uid) continue;
            if (!$s->isSuspended()) { unset($susp[(int)$s->id]); continue; }
            if ($toggle($s, false)) { unset($susp[(int)$s->id]); $r["unsuspended"][] = ["server" => (int)$s->id, "user" => $uid, "sub" => $sub]; }
        }
    } else {
        if ($plugin && in_array($uid, $prevManaged, true)) {
            Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->delete();
            $r["removed"][] = ["user" => $uid, "sub" => $sub];
        }
        if (!$stop && !$u->isRootAdmin()) {
            foreach ($servers as $s) {
                if ($s->isSuspended()) continue;
                if ($toggle($s, true)) { $susp[(int)$s->id] = $uid; $r["suspended"][] = ["server" => (int)$s->id, "user" => $uid, "sub" => $sub]; }
            }
        } elseif (!$stop) { $r["errors"][] = "Panel-Benutzer #" . $uid . " hat kein Panel-Recht mehr, ist im Panel aber Root Admin – Server nicht gesperrt (bitte selbst prüfen)."; }
    }
    $row["suspended"] = count(array_keys($susp, $uid, true));
    $r["users"][] = $row;
}
$r["susp"] = (object)array_map("intval", $susp);
$r["managed"] = array_values(array_unique($managed));
$emit($r);'

plim_sync() {   # plim_sync [auto|full] → 0 abgeglichen/nichts zu tun, 1 Fehler (Zustand dann unverändert)
    local mode=${1:-full}
    pel_installed || return 0
    pel_load
    if ! plim_web_ok; then [ "$mode" = auto ] || warn "Panel-Grenzen: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    exec 8>"$PLIM_LOCK" 2>/dev/null || exec 8>"$CONF_DIR/.pellimits.lock"
    flock -n 8 || { [ "$mode" = auto ] || ok "Abgleich der Panel-Grenzen läuft schon."; return 0; }
    local tmp exp hash now out weblog
    tmp=$(mktemp -d) || return 1; chmod 700 "$tmp"
    exp=$(sso_superusers_text | plim_web_tool export 2>/dev/null) || { rm -rf "$tmp"; warn "Panel-Grenzen: Webseite nicht erreichbar – nichts geändert."; plim_log "FEHLER Webseite nicht erreichbar"; return 1; }
    if ! printf '%s' "$exp" | plim_py plan > "$tmp/want"; then rm -rf "$tmp"; warn "Panel-Grenzen: Antwort der Webseite ungültig – nichts geändert."; plim_log "FEHLER Antwort der Webseite ungültig"; return 1; fi
    hash=$(sha256sum < "$tmp/want" | cut -c1-64)
    plim_state_get > "$tmp/state"; plim_py get "@$tmp/state" hash >/dev/null || echo '{}' > "$tmp/state"
    now=$(date +%s)
    if [ "$mode" = auto ] && [ "$(plim_py get "@$tmp/state" hash)" = "$hash" ]; then
        local full; full=$(plim_py get "@$tmp/state" full) || full=0; [[ "$full" =~ ^[0-9]+$ ]] || full=0
        if [ $(( now - full )) -lt "$PLIM_FULL_EVERY" ]; then rm -rf "$tmp"; return 0; fi
    fi
    plim_py input "@$tmp/want" "@$tmp/state" > "$tmp/in" || { rm -rf "$tmp"; return 1; }
    if [ "$(wc -c < "$tmp/in")" -gt "$PLIM_MAX_IN" ]; then rm -rf "$tmp"; warn "Panel-Grenzen: Soll-Stand zu groß – nichts geändert."; plim_log "FEHLER Soll-Stand zu groß"; return 1; fi
    out=$(pel_php_boot "$PEL_LIMITS_PHP" < "$tmp/in" 2>&1) || true
    printf '%s\n' "$out" | sed -n 's/^GNPLIM=\({.*}\)[[:space:]]*$/\1/p' | tail -1 > "$tmp/res"
    if [ ! -s "$tmp/res" ] || ! plim_py valid "@$tmp/res"; then
        rm -rf "$tmp"
        warn "Panel-Grenzen: Abgleich im Panel fehlgeschlagen (Protokoll: $PEL_DIR/storage/logs/) – nichts gemerkt, nächster Versuch beim nächsten Lauf."
        plim_log "FEHLER Abgleich im Panel fehlgeschlagen"; return 1
    fi
    weblog=$(plim_py weblog "@$tmp/res" "@$tmp/state") || weblog='{}'
    plim_py state "@$tmp/res" "@$tmp/state" "$hash" "$now" "$PLIM_FULL_EVERY" > "$tmp/nstate" || { rm -rf "$tmp"; return 1; }
    plim_state_put "$(cat "$tmp/nstate")"
    plim_status_put "$(plim_py status "@$tmp/res" "$now")"
    plim_py lines "@$tmp/res" | while IFS= read -r l; do plim_log "$l"; done || true
    if [ -n "$weblog" ] && [ "$weblog" != '{}' ]; then printf '%s' "$weblog" | plim_web_tool log >/dev/null 2>&1 || true; fi
    if [ "$mode" != auto ] || { [ -n "$weblog" ] && [ "$weblog" != '{}' ]; }; then ok "Panel-Grenzen: $(plim_py sum "@$tmp/res")"; fi
    rm -rf "$tmp"
    return 0
}
plim_cmd() {   # ghostnode pelican grenzen [status|sync|auto]
    pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"
    case "${1:-status}" in
        sync|abgleich) plim_sync full ;;
        auto) plim_sync auto ;;
        status)
            local st="@$PLIM_STATUS"; plim_py get "$st" updated >/dev/null || st='{}'
            local up; up=$(plim_py get "$st" updated)
            echo "Panel-Grenzen je Rolle (Plugin „User Creatable Servers“) – einstellen: Webseite → Admin → Server → 🎮 Panel-Grenzen je Rolle"
            if [[ "$up" =~ ^[0-9]+$ ]]; then
                echo "  Letzter Abgleich: $(date -d "@$up" '+%d.%m.%Y %H:%M' 2>/dev/null || echo "$up") · Plugin: $([ "$(plim_py get "$st" plugin)" = True ] && echo installiert || echo 'fehlt (nur Sperren)')"
                echo "  Verknüpfte Konten: $(plim_py get "$st" users) · von uns gesperrte Server: $(plim_py get "$st" suspended_total) · Fehler: $(plim_py get "$st" errors)"
            else echo "  Noch kein Abgleich – jetzt: ghostnode pelican grenzen sync"; fi
            [ -f "$PLIM_LOG" ] && { echo "  Letzte Einträge ($PLIM_LOG):"; tail -n 8 "$PLIM_LOG" | sed 's/^/    /'; }
            return 0 ;;
        *) die "Aufruf: ghostnode pelican grenzen [status|sync]" ;;
    esac
}
# <<< gn-pellimits

# >>> gn-pelsub (eigenes Panel-Plugin „GhostNode Subuser Picker“ – Tests: tools/tests/pelsub_root_test.sh)
# Server → Benutzer → „Vorhandenes Konto hinzufügen“: Unterbenutzer aus vorhandenen Panel-Konten wählen (Suche nach Benutzername,
# ohne E-Mail-Adressen; Rechte-Prüfung und Anlage bleiben Pelicans eigene). Quelle server/pelican-plugins/ghostnode-subusers →
# $PEL_DIR/plugins/ghostnode-subusers. Wie der GhostNode-Look ohne „p:plugin:install“ (kein Composer, kein Build, keine Migration):
# „aktiviert“ ist nur meta.status in seiner plugin.json. plugins/ bleibt bei Panel-Updates erhalten (pel_panel_files), pel_install
# spielt die Quelle bei jedem „ghostnode update“ neu ein. Startet das Panel danach nicht → Plugin wieder weg (Pelicans Dialog bleibt).
PELSUB_ID=ghostnode-subusers
PELSUB_PROVIDER='GhostNode\\Subusers\\Providers\\GhostNodeSubusersPluginProvider'   # in PHP-"…": \\ → \
pelsub_src() { echo "${PELSUB_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/pelican-plugins/$PELSUB_ID}"; }
pelsub_dst() { echo "$PEL_DIR/plugins/$PELSUB_ID"; }
pelsub_off() {   # Plugin-Ordner weg (nur unserer) – Pelicans eigener „per E-Mail einladen“-Dialog bleibt
    local dst; dst=$(pelsub_dst)
    if [ -d "$dst" ]; then rm -rf "$dst"; pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi
    return 0
}
pelsub_loaded() {   # hat das Panel den ServiceProvider des Plugins wirklich geladen?
    local out; out=$(pel_php_boot 'echo PHP_EOL, "GNSUB=", $app->providerIsLoaded("'"$PELSUB_PROVIDER"'") ? "ok" : "fehlt", PHP_EOL;' 2>&1) || true
    grep -q '^GNSUB=ok' <<<"$out"
}
pelsub_json() {   # pelsub_json NEU ALT – plugin.json aus der Quelle + meta.status=enabled (vorhandene Meta-Werte wie load_order bleiben)
    python3 -I - "$1" "$2" <<'PY'
import json, sys
new = json.load(open(sys.argv[1], encoding='utf-8'))
if not isinstance(new, dict) or new.get('id') != 'ghostnode-subusers' or new.get('composer_packages'):
    sys.exit(1)
try:
    meta = json.load(open(sys.argv[2], encoding='utf-8')).get('meta') or {}
except Exception:
    meta = {}
meta['status'] = 'enabled'
meta['status_message'] = None
new['meta'] = meta
with open(sys.argv[1], 'w', encoding='utf-8') as f:
    json.dump(new, f, indent=4, ensure_ascii=False)
    f.write('\n')
PY
}
pelsub_apply() {   # pelsub_apply an|aus → 0 ok/aktuell, 1 nicht eingespielt (Panel läuft dann mit Pelicans eigenem Dialog)
    local mode=${1:-an} src dst tmp
    dst=$(pelsub_dst)
    if [ "$mode" = aus ]; then pelsub_off; ok "Panel: Konto-Auswahl für Unterbenutzer aus (nur Pelicans Einladung per E-Mail)"; return 0; fi
    src=$(pelsub_src)
    if [ ! -f "$src/plugin.json" ] || [ ! -f "$src/src/Providers/GhostNodeSubusersPluginProvider.php" ]; then
        warn "Plugin GhostNode Subuser Picker fehlt ($src) – übersprungen."; return 1
    fi
    if ! pel_boot_ok; then   # startet das Panel gerade nicht? Liegt es an einer alten Fassung des Plugins, kommt sie weg – sonst nichts anfassen
        if [ -d "$dst" ]; then pelsub_off; fi
        if ! pel_boot_ok; then warn "Panel startet schon ohne Konto-Auswahl nicht – Plugin übersprungen (erst das Panel reparieren: ghostnode pelican logs)."; return 1; fi
        warn "Panel startete mit der alten Fassung der Konto-Auswahl nicht – entfernt, neue Fassung wird geprüft."
    fi
    install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$PEL_DIR/plugins" "$PEL_HOME"
    tmp=$(mktemp -d "$PEL_HOME/$PELSUB_ID.XXXXXX") || return 1
    cp -a "$src/." "$tmp/"
    if ! pelsub_json "$tmp/plugin.json" "$dst/plugin.json"; then rm -rf "$tmp"; warn "plugin.json der Konto-Auswahl nicht lesbar – übersprungen."; return 1; fi
    if [ -d "$dst" ] && diff -rq "$tmp" "$dst" >/dev/null 2>&1; then
        rm -rf "$tmp"; ok "Panel: Konto-Auswahl für Unterbenutzer aktuell"; return 0
    fi
    chown -R "$PEL_USER:$PEL_USER" "$tmp"; chmod -R u+rwX,g+rX,g-w,o-rwx "$tmp"
    rm -rf "$dst"; mv "$tmp" "$dst"
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    if ! pel_boot_ok; then
        pelsub_off
        warn "Panel startete mit der Konto-Auswahl nicht – Plugin wieder entfernt, Pelicans eigener Dialog bleibt. Protokoll: $PEL_DIR/storage/logs/"
        return 1
    fi
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    if ! pelsub_loaded; then
        warn "Konto-Auswahl eingespielt, aber vom Panel nicht geladen (Panel → Admin → Plugins prüfen) – Pelicans eigener Dialog bleibt."
        return 1
    fi
    ok "Panel: Konto-Auswahl für Unterbenutzer aktiv (Server → Benutzer; ausschalten: ghostnode pelican subuser-picker aus)"
}
pelsub_cmd() {   # ghostnode pelican subuser-picker [an|aus]
    pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"
    pel_load
    case "${1:-}" in
        '') echo "Konto-Auswahl für Unterbenutzer im Panel: $([ "$PEL_SUBPICK" = 1 ] && echo an || echo aus)$([ "$PEL_SUBPICK" = 1 ] && [ ! -f "$(pelsub_dst)/plugin.json" ] && echo ' (nicht eingespielt)')  (ändern: ghostnode pelican subuser-picker an|aus)" ;;
        an|on) pelsub_apply an || exit 1; PEL_SUBPICK=1; pel_save ;;
        aus|off) pelsub_apply aus; PEL_SUBPICK=0; pel_save ;;
        *) die "Aufruf: ghostnode pelican subuser-picker [an|aus]" ;;
    esac
}
# <<< gn-pelsub

# >>> gn-avatar (9.6 Profilbilder: GhostNode ist die einzige Quelle – Tests: tools/tests/avatar_root_test.sh)
# Die Webseite (inc/modules/avatar.php) hat EIN Profilbild je Konto. Hier wird es in die Dienste gebracht – nur für Konten, die dort über
# „Mit GhostNode anmelden“ verknüpft sind (OIDC-„sub“ = Konto-Nummer der Webseite):
#   • Mastodon: Account-Avatar über Mastodons eigenen UpdateAccountService (app/services/update_account_service.rb in $MSTDN_VERSION,
#     nur gelesen) + Update an die Follower. Gesetzt wird, wenn sich die Version auf der Webseite ändert ODER das Bild in Mastodon
#     selbst geändert wurde (Fingerabdruck Dateiname|Zeit) – dann wird es wieder durch das GhostNode-Bild ersetzt (Besitzerin 2026-12-01).
#   • Gameserver-Panel: eigenes Plugin server/pelican-plugins/ghostnode-avatars (Avatar-Anbieter „GhostNode“ über Pelicans
#     AvatarService) + FILAMENT_AVATAR_PROVIDER=ghostnode, FILAMENT_UPLOADABLE_AVATARS=false (im Panel hochgeladene Bilder gelten nicht);
#     die signierten Bild-Adressen schreibt der Abgleich nach storage/app/ghostnode-avatars.json (nur bei Änderung).
#   • Roundcube: bewusst nicht – Roundcube kennt kein Konto-Bild (nur Kontaktfotos im Adressbuch); siehe server/ROOTSERVER.md.
# Läuft bei „ghostnode update“ (pel_install / mstdn_install), mit „ghostnode avatare sync“ und jede Minute über den Agent („auto“: nur
# wenn sich die Liste der Webseite geändert hat – Hash – oder spätestens alle $AVS_FULL_EVERY Sekunden, damit Änderungen in Mastodon auffallen).
AVS_STATE=$CONF_DIR/avatar-sync.json        # 0600 root: Hash, letzter voller Lauf, Mastodon {sub: {v, fp}}
AVS_LOG=/var/log/ghostnode-avatar.log
AVS_LOCK=/run/ghostnode-avatar.lock
AVS_FULL_EVERY=600
AVS_MAX_SET=40                              # höchstens so viele Mastodon-Bilder je Lauf (Rest beim nächsten)
AVS_PEL_ID=ghostnode-avatars
AVS_PEL_PROVIDER='GhostNode\\Avatars\\Providers\\GhostNodeAvatarsPluginProvider'   # in PHP-"…": \\ → \
avs_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$AVS_LOG" 2>/dev/null || true; }
avs_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/avatar-sync.php" "$@"); }
avs_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/avatar-sync.php" ]; }
avs_state_get() { if [ -s "$AVS_STATE" ]; then cat "$AVS_STATE"; else echo '{}'; fi; }
avs_state_put() { ( umask 077; printf '%s\n' "$1" > "$AVS_STATE.tmp" ); chmod 600 "$AVS_STATE.tmp"; chown root:root "$AVS_STATE.tmp" 2>/dev/null || true; mv -f "$AVS_STATE.tmp" "$AVS_STATE"; }
# Python-Helfer (streng: was nicht passt, wird abgelehnt). Große Werte nie auf der Kommandozeile – Dateien als Argumente.
#   norm              stdin = Liste der Webseite → geprüft und sortiert {"base","users":{sub:{v,path}}} (Exit 1 = ungültig)
#   pelmap N          Datei für das Panel-Plugin {"v":1,"base","users":{sub:path}}
#   mwant N           {sub: v} für Mastodon
#   mcheck W O        Ausgabe des Mastodon-Prüfschritts (Zeile „GNAV=…“) → {"need":[sub…] (höchstens AVS_MAX_SET), "linked":{sub:fp}}
#   mstate W P C S    neuer Mastodon-Zustand: verknüpfte Konten mit gesetzter Version (S = Zeilen „sub fp“ der gesetzten Bilder)
#   get J K           Wert aus JSON (Zahl/Text) · hash N → SHA-256 der Liste
AVS_PY='import sys, json, re, hashlib
SUB = re.compile(r"[0-9]{1,12}"); VER = re.compile(r"[0-9a-z]{1,16}"); FP = re.compile(r"[^\x00-\x1f]{0,300}")
PATH = re.compile(r"/avatar\.php\?u=([0-9]{1,12})&s=[0-9]{2,3}&v=([0-9a-z]{1,16})&k=[0-9a-f]{16}")
BASE = re.compile(r"https://[A-Za-z0-9.\-]+(:[0-9]{1,5})?")
def load(p):
    with open(p, encoding="utf-8") as f: return json.load(f)
def norm(d):
    if not isinstance(d, dict) or d.get("v") != 1 or not isinstance(d.get("base"), str) or not BASE.fullmatch(d["base"]) or not isinstance(d.get("users"), dict): raise ValueError("Liste")
    out = {}
    for k, u in d["users"].items():
        if not SUB.fullmatch(str(k)) or not isinstance(u, dict) or not isinstance(u.get("v"), str) or not VER.fullmatch(u["v"]) or not isinstance(u.get("path"), str): raise ValueError("Eintrag")
        m = PATH.fullmatch(u["path"])
        if not m or m.group(1) != str(k) or m.group(2) != u["v"]: raise ValueError("Pfad")
        out[str(k)] = {"v": u["v"], "path": u["path"]}
    return {"base": d["base"], "users": dict(sorted(out.items(), key=lambda x: int(x[0])))}
def lastline(txt, tag):
    for l in reversed(txt.splitlines()):
        if l.startswith(tag + "="): return json.loads(l[len(tag) + 1:])
    raise ValueError("keine Antwort")
c = sys.argv[1]; a = sys.argv[2:]
try:
    if c == "norm": print(json.dumps(norm(json.load(sys.stdin)), separators=(",", ":")))
    elif c == "hash": print(hashlib.sha256(open(a[0], "rb").read()).hexdigest())
    elif c == "pelmap":
        n = load(a[0]); print(json.dumps({"v": 1, "base": n["base"], "users": {k: u["path"] for k, u in n["users"].items()}}, separators=(",", ":")))
    elif c == "mwant": print(json.dumps({k: u["v"] for k, u in load(a[0])["users"].items()}, separators=(",", ":")))
    elif c == "mcheck":
        w = load(a[0]); r = lastline(open(a[1], encoding="utf-8", errors="replace").read(), "GNAV")
        need = [str(s) for s in r.get("need", []) if SUB.fullmatch(str(s)) and str(s) in w]
        linked = {str(k): str(v) for k, v in (r.get("linked") or {}).items() if SUB.fullmatch(str(k)) and str(k) in w and isinstance(v, str) and FP.fullmatch(v)}
        if not isinstance(r.get("need"), list) or not isinstance(r.get("linked"), dict): raise ValueError("Antwort")
        print(json.dumps({"need": sorted(set(need), key=int)[:int(a[2])], "linked": linked, "more": max(0, len(set(need)) - int(a[2]))}, separators=(",", ":")))
    elif c == "mstate":
        w = load(a[0]); p = load(a[1]) if a[1] != "-" else {}; ck = load(a[2]); done = {}
        for l in open(a[3], encoding="utf-8"):
            s, _, fp = l.rstrip("\n").partition(" ")
            if SUB.fullmatch(s) and FP.fullmatch(fp): done[s] = fp
        out = {}
        for s, fp in ck["linked"].items():
            if s in done: out[s] = {"v": w[s], "fp": done[s]}
            elif s not in ck["need"] and isinstance(p.get(s), dict): out[s] = {"v": str(p[s].get("v", "")), "fp": fp}
        print(json.dumps(dict(sorted(out.items(), key=lambda x: int(x[0]))), separators=(",", ":")))
    elif c == "get":
        v = json.loads(a[0]).get(a[1], ""); print(json.dumps(v, separators=(",", ":")) if isinstance(v, (dict, list)) else v)
    else: sys.exit(2)
except Exception as e:
    print("avs: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
avs_py() { python3 -I -c "$AVS_PY" "$@"; }

# ---- Mastodon (im laufenden „web“-Container, Bild über stdin – nie über die Befehlszeile)
MSTDN_AVATAR_RB='step = ENV["GN_STEP"].to_s
fpf = ->(a) { "#{a.avatar_file_name}|#{a.avatar_updated_at.to_i}" }
if step == "check"
  want = (JSON.parse($stdin.gets.to_s) rescue {}); prev = (JSON.parse($stdin.gets.to_s) rescue {})
  want = {} unless want.is_a?(Hash); prev = {} unless prev.is_a?(Hash)
  subs = want.keys.map(&:to_s).grep(/\A\d{1,12}\z/)
  need = []; linked = {}
  subs.each_slice(500) do |part|
    Identity.where(provider: "openid_connect", uid: part).includes(user: :account).each do |i|
      a = i.user&.account
      next if a.nil? || a.suspended?
      fp = fpf.(a); linked[i.uid] = fp
      p = prev[i.uid].is_a?(Hash) ? prev[i.uid] : {}
      need << i.uid if p["v"].to_s != want[i.uid].to_s || p["fp"].to_s != fp
    end
  end
  puts "GNAV=" + JSON.generate({need: need, linked: linked})
elsif step == "set"
  sub = ENV["GN_SUB"].to_s
  abort "GNAVSET=bad" unless sub.match?(/\A\d{1,12}\z/)
  a = Identity.find_by(provider: "openid_connect", uid: sub)&.user&.account
  if a.nil? then puts "GNAVSET=nouser"; exit end
  data = $stdin.binmode.read.to_s
  abort "GNAVSET=leer" if data.bytesize < 60 || data.byteslice(0, 8) != "\x89PNG\r\n\x1A\n".b
  require "tempfile"
  t = Tempfile.new(["ghostnode-avatar", ".png"]); t.binmode; t.write(data); t.flush; t.rewind
  ok = UpdateAccountService.new.call(a, { avatar: t }, raise_error: true)
  t.close!
  ActivityPub::UpdateDistributionWorker.perform_async(a.id) if ok && defined?(ActivityPub::UpdateDistributionWorker)
  a.reload
  puts "GNAVSET=" + fpf.(a)
end'
avs_mastodon() {   # avs_mastodon TMPDIR → 0 ok/nichts zu tun, 1 Fehler (Zustand bleibt)
    local d=$1 out n=0 s fp prev ms
    mstdn_installed || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    avs_py mwant "$d/norm.json" > "$d/want.json" || return 1
    prev=$(avs_py get "$(avs_state_get)" mastodon); [ -n "$prev" ] || prev='{}'
    printf '%s\n%s\n' "$(cat "$d/want.json")" "$prev" > "$d/check.in"
    mstdn_rails_in -e GN_STEP=check web bin/rails runner "$MSTDN_AVATAR_RB" < "$d/check.in" > "$d/check.out" 2>>"$MSTDN_LOG" || true
    if ! avs_py mcheck "$d/want.json" "$d/check.out" "$AVS_MAX_SET" > "$d/check.json"; then
        warn "Profilbilder → Mastodon: Prüfung fehlgeschlagen – läuft Mastodon? Protokoll: $MSTDN_LOG"; avs_log "mastodon: Prüfung fehlgeschlagen"; return 1
    fi
    printf '%s' "$prev" > "$d/prev.json"; : > "$d/set.txt"
    for s in $(avs_py get "$(cat "$d/check.json")" need | python3 -I -c 'import sys,json; print(" ".join(json.load(sys.stdin)))'); do
        [[ "$s" =~ ^[0-9]{1,12}$ ]] || continue
        if ! avs_web_tool png "--sub=$s" --size=512 > "$d/a.png" 2>/dev/null || [ ! -s "$d/a.png" ]; then avs_log "mastodon: Bild #$s nicht lesbar"; continue; fi
        out=$(mstdn_rails_in -e GN_STEP=set -e "GN_SUB=$s" web bin/rails runner "$MSTDN_AVATAR_RB" < "$d/a.png" 2>>"$MSTDN_LOG") || true
        fp=$(printf '%s\n' "$out" | sed -n 's/^GNAVSET=\(.*\)$/\1/p' | tail -1)
        case "$fp" in
            ''|bad|leer) avs_log "mastodon: #$s nicht gesetzt" ;;
            nouser) ;;
            *) printf '%s %s\n' "$s" "$fp" >> "$d/set.txt"; n=$((n + 1)) ;;
        esac
    done
    ms=$(avs_py mstate "$d/want.json" "$d/prev.json" "$d/check.json" "$d/set.txt") || { avs_log "mastodon: Zustand nicht berechenbar"; return 1; }
    AVS_NEW_MASTODON=$ms
    [ "$(avs_py get "$(cat "$d/check.json")" more)" = 0 ] || AVS_MORE=1   # Rest beim nächsten Lauf (Hash nicht merken)
    if [ "$n" -gt 0 ]; then
        python3 -I -c 'import sys,json; print(json.dumps({"applied":[l.split(" ")[0] for l in open(sys.argv[1]) if l.strip()]}))' "$d/set.txt" | avs_web_tool log --dienst=mastodon >/dev/null 2>&1 || true
        ok "Profilbilder → Mastodon: $n gesetzt (GhostNode-Bild)"; avs_log "mastodon: $n gesetzt"
    fi
    return 0
}

# ---- Gameserver-Panel: Plugin einspielen (bei update) + Zuordnungs-Datei schreiben (bei Änderung)
avs_pel_src() { echo "${AVS_PEL_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/pelican-plugins/$AVS_PEL_ID}"; }
avs_pel_dst() { echo "$PEL_DIR/plugins/$AVS_PEL_ID"; }
avs_pel_map() { echo "$PEL_DIR/storage/app/ghostnode-avatars.json"; }
avs_pel_off() { local dst; dst=$(avs_pel_dst); if [ -d "$dst" ]; then rm -rf "$dst"; pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi; return 0; }
avs_pel_loaded() { local out; out=$(pel_php_boot 'echo PHP_EOL, "GNAV=", $app->providerIsLoaded("'"$AVS_PEL_PROVIDER"'") ? "ok" : "fehlt", PHP_EOL;' 2>&1) || true; grep -q '^GNAV=ok' <<<"$out"; }
avs_pel_env() {   # Anbieter „ghostnode“, keine Uploads im Panel (GhostNode ist die einzige Quelle) → 0 unverändert, 10 geändert
    local ch=0
    [ "$(pel_env_get FILAMENT_AVATAR_PROVIDER)" = ghostnode ] || { pel_env_set FILAMENT_AVATAR_PROVIDER ghostnode; ch=1; }
    [ "$(pel_env_get FILAMENT_UPLOADABLE_AVATARS)" = false ] || { pel_env_set FILAMENT_UPLOADABLE_AVATARS false; ch=1; }
    [ "$ch" = 1 ] && return 10; return 0
}
avs_pel_plugin() {   # einspielen/aktualisieren → 0 ok/aktuell, 1 nicht eingespielt (Panel zeigt dann seine Standard-Bilder)
    local src dst tmp rc=0
    src=$(avs_pel_src); dst=$(avs_pel_dst)
    if [ ! -f "$src/plugin.json" ] || [ ! -f "$src/src/Providers/GhostNodeAvatarsPluginProvider.php" ]; then warn "Plugin GhostNode Avatars fehlt ($src) – übersprungen."; return 1; fi
    if ! pel_boot_ok; then
        if [ -d "$dst" ]; then avs_pel_off; fi
        if ! pel_boot_ok; then warn "Panel startet schon ohne GhostNode-Profilbilder nicht – übersprungen (ghostnode pelican logs)."; return 1; fi
        warn "Panel startete mit der alten Fassung der GhostNode-Profilbilder nicht – entfernt, neue Fassung wird geprüft."
    fi
    install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$PEL_DIR/plugins" "$PEL_HOME"
    tmp=$(mktemp -d "$PEL_HOME/$AVS_PEL_ID.XXXXXX") || return 1
    cp -a "$src/." "$tmp/"
    if ! python3 -I - "$tmp/plugin.json" "$dst/plugin.json" <<'PY'
import json, sys
new = json.load(open(sys.argv[1], encoding='utf-8'))
if not isinstance(new, dict) or new.get('id') != 'ghostnode-avatars' or new.get('composer_packages'):
    sys.exit(1)
try:
    meta = json.load(open(sys.argv[2], encoding='utf-8')).get('meta') or {}
except Exception:
    meta = {}
meta['status'] = 'enabled'
meta['status_message'] = None
new['meta'] = meta
with open(sys.argv[1], 'w', encoding='utf-8') as f:
    json.dump(new, f, indent=4, ensure_ascii=False)
    f.write('\n')
PY
    then rm -rf "$tmp"; warn "plugin.json der GhostNode-Profilbilder nicht lesbar – übersprungen."; return 1; fi
    avs_pel_env || rc=$?
    if [ -d "$dst" ] && diff -rq "$tmp" "$dst" >/dev/null 2>&1; then
        rm -rf "$tmp"
        if [ "$rc" = 10 ]; then pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi
        ok "Panel: Profilbilder von GhostNode aktuell"; return 0
    fi
    chown -R "$PEL_USER:$PEL_USER" "$tmp"; chmod -R u+rwX,g+rX,g-w,o-rwx "$tmp"
    rm -rf "$dst"; mv "$tmp" "$dst"
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    if ! pel_boot_ok; then
        avs_pel_off
        warn "Panel startete mit den GhostNode-Profilbildern nicht – Plugin wieder entfernt. Protokoll: $PEL_DIR/storage/logs/"
        return 1
    fi
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    if ! avs_pel_loaded; then warn "GhostNode-Profilbilder eingespielt, aber vom Panel nicht geladen (Panel → Admin → Plugins prüfen)."; return 1; fi
    ok "Panel: Profilbilder kommen von GhostNode (im Panel hochgeladene Bilder gelten nicht)"
}
avs_pelican() {   # avs_pelican TMPDIR – Zuordnungs-Datei schreiben, wenn anders (kein Panel-Start nötig)
    local d=$1 map rc=0
    pel_installed || return 0
    pel_load
    [ "${PEL_SSO:-0}" = 1 ] || return 0
    [ -f "$(avs_pel_dst)/plugin.json" ] || return 0   # Plugin (noch) nicht eingespielt – kommt mit „ghostnode update“
    map=$(avs_pel_map)
    avs_py pelmap "$d/norm.json" > "$d/pel.json" || return 1
    avs_pel_env || rc=$?
    if [ ! -f "$map" ] || ! cmp -s "$d/pel.json" "$map"; then
        install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$(dirname "$map")" 2>/dev/null || true
        install -m 0640 -o "$PEL_USER" -g "$PEL_USER" "$d/pel.json" "$map.tmp" 2>/dev/null || { cp "$d/pel.json" "$map.tmp"; chmod 640 "$map.tmp"; }
        mv -f "$map.tmp" "$map"
        avs_log "pelican: Zuordnung aktualisiert"
        ok "Profilbilder → Panel: Zuordnung aktualisiert"
    fi
    if [ "$rc" = 10 ]; then pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; avs_log "pelican: Avatar-Einstellungen wiederhergestellt"; fi
    return 0
}

avs_sync() {   # avs_sync auto|full → 0 ok, 1 Fehler
    local mode=${1:-full} d raw h st now full rc=0
    { mstdn_installed || pel_installed; } || return 0
    avs_web_ok || return 0
    exec 8>"$AVS_LOCK" 2>/dev/null || exec 8>"$CONF_DIR/.avatar-sync.lock"
    flock -n 8 || return 0
    d=$(mktemp -d) || return 1
    chmod 700 "$d"
    if ! raw=$(avs_web_tool list "--base=https://$DOMAIN" 2>/dev/null); then rm -rf "$d"; avs_log "Webseite nicht erreichbar"; [ "$mode" = auto ] || warn "Profilbilder: Webseite nicht erreichbar – übersprungen."; return 1; fi
    if ! printf '%s' "$raw" | avs_py norm > "$d/norm.json"; then rm -rf "$d"; avs_log "Liste ungültig"; warn "Profilbilder: unerwartete Antwort der Webseite – nichts geändert."; return 1; fi
    h=$(avs_py hash "$d/norm.json"); st=$(avs_state_get); now=$(date +%s)
    full=$(avs_py get "$st" full); [[ "$full" =~ ^[0-9]+$ ]] || full=0
    if [ "$mode" = auto ] && [ "$h" = "$(avs_py get "$st" hash)" ] && [ $((now - full)) -lt "$AVS_FULL_EVERY" ]; then rm -rf "$d"; return 0; fi
    AVS_NEW_MASTODON=''; AVS_MORE=0
    avs_pelican "$d" || rc=1
    avs_mastodon "$d" || rc=1
    [ -n "$AVS_NEW_MASTODON" ] || AVS_NEW_MASTODON=$(avs_py get "$st" mastodon); [ -n "$AVS_NEW_MASTODON" ] || AVS_NEW_MASTODON='{}'
    if [ "$rc" = 0 ]; then
        avs_state_put "$(python3 -I -c 'import sys,json; print(json.dumps({"hash":sys.argv[1],"full":int(sys.argv[2]),"mastodon":json.loads(sys.argv[3])},separators=(",",":")))' "$([ "$AVS_MORE" = 1 ] || echo "$h")" "$now" "$AVS_NEW_MASTODON")"
    fi
    rm -rf "$d"
    return $rc
}
avs_cmd() {   # ghostnode avatare [status|sync|auto]
    case "${1:-status}" in
        status)
            local st; st=$(avs_state_get)
            echo "Profilbilder (GhostNode ist die einzige Quelle): letzter voller Abgleich $(f=$(avs_py get "$st" full); [[ "$f" =~ ^[1-9][0-9]*$ ]] && date -d "@$f" '+%d.%m.%Y %H:%M' || echo nie)"
            echo "  Mastodon: $(python3 -I -c 'import sys,json; print(len(json.loads(sys.argv[1]).get("mastodon") or {}))' "$st" 2>/dev/null || echo 0) verknüpfte Konten abgeglichen"
            if pel_installed; then pel_load; echo "  Panel: $([ -f "$(avs_pel_dst)/plugin.json" ] && echo "Plugin eingespielt (Anbieter $(pel_env_get FILAMENT_AVATAR_PROVIDER))" || echo 'Plugin nicht eingespielt – ghostnode pelican update')"; fi
            echo "  Roundcube: kein Konto-Bild vorgesehen (nur Kontaktfotos) – nicht abgeglichen" ;;
        sync|abgleich) avs_sync full || exit 1 ;;
        auto) avs_sync auto || true ;;
        *) die "Aufruf: ghostnode avatare [status|sync]" ;;
    esac
}
# <<< gn-avatar

# >>> gn-bann (9.6 GhostNode-Bann → Mastodon – Tests: tools/tests/bann_root_test.sh)
# Die Webseite (inc/modules/bans.php) führt EINE Bann-Liste für alle Dienste. Für Mastodon legt sie Aufträge an (sperren, entsperren,
# mit Löschdatum – nur bei dauerhaftem Bann, Frist in der Zentrale, 0 = nie); hier werden sie abgeholt und ausgeführt:
#   php tools/bans.php export  → fällige Aufträge {id, action suspend|unsuspend, sub = Konto-Nummer (OIDC-„sub“), reason, delete = YYYY-MM-DD|nie}
#   Ausführung über die Hooks aus dem Mastodon-Block (nur mit declare -F):
#     mstdn_account_suspend SUB GRUND YYYY-MM-DD|nie   (entfernt Mastodons eigenen Löschauftrag; erneuter Aufruf aktualisiert nur das Datum)
#     mstdn_account_unsuspend SUB
#   Gelöscht wird vom Mastodon-Block selbst (mstdn_account_delete_due im Agent), sobald das Datum erreicht ist – nicht hier.
#   php tools/bans.php ack < {"done":[…],"failed":{id:"Meldung"}} – Fehler wiederholt die Webseite mit wachsender Wartezeit.
# Fehlen die Hooks noch, bleibt alles offen (nichts wird als erledigt gemeldet). Ohne Mastodon legt die Webseite keine Aufträge an.
# Läuft mit „ghostnode bann sync“ und jede Minute über den Agent („auto“). Grund und Nummern werden streng geprüft, nie über eval.
BANN_LOG=/var/log/ghostnode-bann.log
BANN_LOCK=/run/ghostnode-bann.lock
BANN_MAX=50
bann_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$BANN_LOG" 2>/dev/null || true; }
bann_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/bans.php" "$@"); }
bann_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/bans.php" ]; }
bann_hooks_ok() { declare -F mstdn_account_suspend >/dev/null && declare -F mstdn_account_unsuspend >/dev/null; }
# Python-Helfer: jobs N → Zeilen „id<TAB>aktion<TAB>sub<TAB>YYYY-MM-DD|nie<TAB>grund“ (Exit 1 = ungültige Liste) · ack DONE FAILED → JSON für „ack“
BANN_PY='import sys, json, re
SUB = re.compile(r"[0-9]{1,12}"); ACT = {"suspend", "unsuspend"}; DAY = re.compile(r"[0-9]{4}-[0-9]{2}-[0-9]{2}|nie"); BAD = re.compile(r"[^0-9A-Za-zÄÖÜäöüß .,:()+\-]")
c = sys.argv[1]
try:
    if c == "jobs":
        d = json.load(sys.stdin)
        if not isinstance(d, dict) or d.get("v") != 1 or not isinstance(d.get("jobs"), list): raise ValueError("Liste")
        for j in d["jobs"][:int(sys.argv[2])]:
            if not isinstance(j, dict) or not isinstance(j.get("id"), int) or j["id"] <= 0 or j.get("action") not in ACT: raise ValueError("Eintrag")
            if not isinstance(j.get("sub"), str) or not SUB.fullmatch(j["sub"]) or not isinstance(j.get("delete"), str) or not DAY.fullmatch(j["delete"]): raise ValueError("Eintrag")
            r = BAD.sub("", str(j.get("reason", "")))[:200].strip() or "GhostNode-Bann"
            print("%d\t%s\t%s\t%s\t%s" % (j["id"], j["action"], j["sub"], j["delete"], r))
    elif c == "ack":
        done = [int(x) for x in sys.argv[2].split()] if sys.argv[2].strip() else []
        failed = {}
        for l in open(sys.argv[3], encoding="utf-8"):
            i, _, m = l.rstrip("\n").partition(" ")
            if i.isdigit(): failed[i] = BAD.sub("", m)[:200]
        print(json.dumps({"done": done, "failed": failed}, separators=(",", ":")))
    else: sys.exit(2)
except Exception as e:
    print("bann: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
bann_py() { python3 -I -c "$BANN_PY" "$@"; }

bann_sync() {   # bann_sync auto|full → 0 ok, 1 Fehler
    local mode=${1:-full} d raw id act sub del reason out done='' rc=0 n=0
    bann_web_ok || return 0
    mstdn_installed || return 0
    exec 7>"$BANN_LOCK" 2>/dev/null || exec 7>"$CONF_DIR/.bann.lock"
    flock -n 7 || return 0
    if ! bann_hooks_ok; then bann_log "Mastodon-Hooks fehlen – Aufträge bleiben offen"; [ "$mode" = auto ] || warn "Bann: Mastodon-Hooks (mstdn_account_suspend/unsuspend) fehlen – Aufträge bleiben offen."; return 0; fi
    d=$(mktemp -d) || return 1
    chmod 700 "$d"
    if ! raw=$(bann_web_tool export 2>/dev/null); then rm -rf "$d"; bann_log "Webseite nicht erreichbar"; [ "$mode" = auto ] || warn "Bann: Webseite nicht erreichbar – übersprungen."; return 1; fi
    if ! printf '%s' "$raw" | bann_py jobs "$BANN_MAX" > "$d/jobs.tsv"; then rm -rf "$d"; bann_log "Liste ungültig"; warn "Bann: unerwartete Antwort der Webseite – nichts geändert."; return 1; fi
    : > "$d/failed"
    mstdn_load
    while IFS=$'\t' read -r id act sub del reason; do
        [[ "$id" =~ ^[0-9]+$ && "$sub" =~ ^[0-9]{1,12}$ && "$del" =~ ^([0-9]{4}-[0-9]{2}-[0-9]{2}|nie)$ ]] || continue
        n=$((n + 1))
        case "$act" in
            # Fehler, die eine Wiederholung nie löst, melden wir mit „MANUELL:“ – die Webseite hört dann sofort auf (Besitzerin 2026-12-04)
            suspend) if out=$(mstdn_account_suspend "$sub" "$reason" "$del" </dev/null 2>&1); then done+="$id "; bann_log "gesperrt #$sub (Löschung: $del)"
                elif printf '%s' "$out" | grep -q 'von Hand gesperrt'; then echo "$id MANUELL: Konto in Mastodon schon von Hand gesperrt" >> "$d/failed"; rc=1
                else echo "$id Sperren fehlgeschlagen" >> "$d/failed"; rc=1; fi
                printf '%s\n' "$out" >> "$BANN_LOG" 2>/dev/null || true ;;
            unsuspend) if out=$(mstdn_account_unsuspend "$sub" </dev/null 2>&1); then done+="$id "; bann_log "entsperrt #$sub"
                elif printf '%s' "$out" | grep -q 'schon gestartet'; then echo "$id MANUELL: Löschung in Mastodon war schon gestartet - keine Wiederherstellung" >> "$d/failed"; rc=1
                else echo "$id Entsperren fehlgeschlagen" >> "$d/failed"; rc=1; fi
                printf '%s\n' "$out" >> "$BANN_LOG" 2>/dev/null || true ;;
        esac
    done < "$d/jobs.tsv"
    if [ "$n" -gt 0 ]; then
        bann_py ack "$done" "$d/failed" > "$d/ack.json" && bann_web_tool ack < "$d/ack.json" >/dev/null 2>&1 || { bann_log "Rückmeldung an die Webseite fehlgeschlagen"; rc=1; }
    fi
    rm -rf "$d"
    return $rc
}
bann_cmd() {   # ghostnode bann [status|sync|auto]
    case "${1:-status}" in
        status)
            local s
            if bann_web_ok; then s=$(bann_web_tool status 2>/dev/null || echo '{}'); else s='{}'; fi
            echo "GhostNode-Bann: $(python3 -I -c 'import sys,json; d=json.loads(sys.argv[1] or "{}"); print("%s aktiv · %s Mastodon-Aufträge offen · Löschfrist %s" % (d.get("active","?"), d.get("open","?"), (str(d["delete_days"]) + " Tage") if d.get("delete_days") else "nie"))' "$s" 2>/dev/null || echo 'Webseite nicht erreichbar')"
            echo "  Mastodon: $(if ! mstdn_installed; then echo 'nicht eingerichtet'; elif bann_hooks_ok; then echo 'Hooks vorhanden – Abgleich jede Minute'; else echo 'Hooks fehlen (Block Mastodon) – Aufträge bleiben offen'; fi)"
            echo "  Protokoll: $BANN_LOG" ;;
        sync|abgleich) bann_sync full || exit 1 ;;
        auto) bann_sync auto || true ;;
        *) die "Aufruf: ghostnode bann [status|sync]" ;;
    esac
}
# <<< gn-bann

# GhostNode-Look: eigenes Theme-Plugin server/themes/pelican-ghostnode-theme → $PEL_DIR/plugins/ghostnode-theme.
# Bewusst OHNE „p:plugin:install“: für Plugins der Kategorie „theme“ ruft das Panel dabei „yarn install && yarn build“ auf (kein Node/yarn
# auf dem Server → Installation scheitert). Unser Plugin braucht weder Build noch Composer-Pakete, Migrationen oder Datenbank – „aktiviert“
# ist nur der Eintrag meta.status in seiner plugin.json (so liest das Panel den Status, app/Models/Plugin.php). Vorgabe-Thema über
# FILAMENT_DEFAULT_THEME in der Panel-.env (nur, wenn dort kein anderes Thema gewählt ist). Startet das Panel danach nicht → Plugin wieder weg.
pel_theme_src() { echo "${PEL_THEME_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes/pelican-ghostnode-theme}"; }
pel_boot_ok() { local out; out=$(pel_php_boot 'echo PHP_EOL, "GNBOOT=ok", PHP_EOL;' 2>&1) || true; grep -q '^GNBOOT=ok' <<<"$out"; }
pel_env_get() { [ -f "$PEL_DIR/.env" ] && sed -n "s/^$1=//p" "$PEL_DIR/.env" | tail -1; return 0; }
pel_theme_off() {   # Plugin-Ordner weg, Vorgabe-Thema zurück auf „none“ (nur wenn es unseres war)
    local dst=$PEL_DIR/plugins/ghostnode-theme changed=0
    if [ -d "$dst" ]; then rm -rf "$dst"; changed=1; fi
    if [ "$(pel_env_get FILAMENT_DEFAULT_THEME)" = ghostnode-theme ]; then pel_env_set FILAMENT_DEFAULT_THEME none; changed=1; fi
    if [ "$changed" = 1 ]; then pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi
    return 0
}
pel_theme() {   # pel_theme an|aus → 0 ok/aktuell, 1 nicht eingespielt (Panel läuft dann ohne GhostNode-Look)
    local mode=${1:-an} src dst=$PEL_DIR/plugins/ghostnode-theme tmp def
    if [ "$mode" = aus ]; then pel_theme_off; ok "Panel: GhostNode-Look aus (Panel-eigenes Aussehen)"; return 0; fi
    src=$(pel_theme_src)
    if [ ! -f "$src/plugin.json" ] || [ ! -f "$src/src/GhostNodeThemePlugin.php" ]; then warn "GhostNode-Look für das Panel fehlt ($src) – übersprungen."; return 1; fi
    if ! pel_boot_ok; then   # startet das Panel gerade nicht? Liegt es an einer alten Fassung des Looks, kommt sie weg – sonst nichts anfassen
        if [ -d "$dst" ]; then pel_theme_off; fi
        if ! pel_boot_ok; then warn "Panel startet schon ohne GhostNode-Look nicht – Look übersprungen (erst das Panel reparieren: ghostnode pelican logs)."; return 1; fi
        warn "Panel startete mit der alten Fassung des GhostNode-Looks nicht – entfernt, neue Fassung wird geprüft."
    fi
    install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$PEL_DIR/plugins" "$PEL_HOME"
    tmp=$(mktemp -d "$PEL_HOME/ghostnode-theme.XXXXXX") || return 1
    cp -a "$src/." "$tmp/"
    # plugin.json aus der Quelle + meta.status=enabled (vorhandene Meta-Werte wie load_order bleiben)
    if ! python3 -I - "$tmp/plugin.json" "$dst/plugin.json" <<'PY'
import json, sys
new = json.load(open(sys.argv[1], encoding='utf-8'))
try:
    meta = json.load(open(sys.argv[2], encoding='utf-8')).get('meta') or {}
except Exception:
    meta = {}
meta['status'] = 'enabled'
meta['status_message'] = None
new['meta'] = meta
with open(sys.argv[1], 'w', encoding='utf-8') as f:
    json.dump(new, f, indent=4, ensure_ascii=False)
    f.write('\n')
PY
    then rm -rf "$tmp"; warn "plugin.json des GhostNode-Looks nicht lesbar – übersprungen."; return 1; fi
    def=$(pel_env_get FILAMENT_DEFAULT_THEME)
    if [ -d "$dst" ] && diff -rq "$tmp" "$dst" >/dev/null 2>&1 && case "$def" in ''|none|default) false ;; *) true ;; esac; then
        rm -rf "$tmp"; ok "Panel: GhostNode-Look aktuell"; return 0
    fi
    chown -R "$PEL_USER:$PEL_USER" "$tmp"; chmod -R u+rwX,g+rX,g-w,o-rwx "$tmp"
    rm -rf "$dst"; mv "$tmp" "$dst"
    case "$def" in ''|none|default|ghostnode-theme) pel_env_set FILAMENT_DEFAULT_THEME ghostnode-theme ;; *) ok "Panel: eigenes Vorgabe-Thema „$def“ bleibt – GhostNode-Look ist wählbar (Benutzermenü)" ;; esac
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    if ! pel_boot_ok; then
        pel_theme_off
        warn "Panel startete mit dem GhostNode-Look nicht – Look wieder entfernt, Panel läuft im eigenen Aussehen. Protokoll: $PEL_DIR/storage/logs/"
        return 1
    fi
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    ok "Panel: GhostNode-Look aktiv (dunkel, Cyan/Gold; ausschalten: ghostnode pelican theme aus)"
}

pel_docker() {
    if command -v docker >/dev/null; then ok "Docker vorhanden ($(docker --version 2>/dev/null | cut -d, -f1))"; svc enable docker; return 0; fi
    step "Docker CE $PEL_DOCKER_MAJOR.x (offizielle Paketquelle)"
    install -d -m 0755 /etc/apt/keyrings
    local tmp; tmp=$(mktemp)
    curl -fsSL --proto '=https' -m 60 -o "$tmp" "https://download.docker.com/linux/$ID/gpg" || { rm -f "$tmp"; die "Docker-Schlüssel nicht ladbar."; }
    gpg --show-keys --with-colons "$tmp" 2>/dev/null | grep -q "^fpr:*:*:*:*:*:*:*:*:$PEL_DOCKER_FPR:" || { rm -f "$tmp"; die "Docker-Schlüssel hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
    install -m 0644 "$tmp" /etc/apt/keyrings/docker.asc; rm -f "$tmp"
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$ID $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list
    printf 'Package: docker-ce docker-ce-cli docker-ce-rootless-extras\nPin: version 5:%s.*\nPin-Priority: 1001\n' "$PEL_DOCKER_MAJOR" > /etc/apt/preferences.d/ghostnode-docker
    apt-get update -qq
    apt-get install -y -qq docker-ce docker-ce-cli containerd.io >/dev/null || die "Docker ließ sich nicht installieren."
    svc enable docker
    ok "Docker $(docker --version 2>/dev/null | cut -d, -f1 | awk '{print $3}')"
}

pel_wings() {
    if ! { [ -x "$PEL_WINGS_BIN" ] && echo "$PEL_WINGS_SHA256  $PEL_WINGS_BIN" | sha256sum -c --quiet - >/dev/null 2>&1; }; then
        local tmp; tmp=$(mktemp)
        pel_fetch "https://github.com/pelican-dev/wings/releases/download/$PEL_WINGS_VERSION/wings_linux_$PEL_ARCH" "$PEL_WINGS_SHA256" "$tmp"
        if curl -fsSL --proto '=https' -m 60 -o "$tmp.sums" "https://github.com/pelican-dev/wings/releases/download/$PEL_WINGS_VERSION/checksums.txt"; then
            grep -q "^$PEL_WINGS_SHA256  wings_linux_$PEL_ARCH\$" "$tmp.sums" || { rm -f "$tmp" "$tmp.sums"; die "checksums.txt von Wings passt nicht zur fest eingetragenen Prüfsumme – abgebrochen."; }
        fi
        rm -f "$tmp.sums"
        is_active pelican-wings && systemctl stop pelican-wings
        install -m 0755 "$tmp" "$PEL_WINGS_BIN"; rm -f "$tmp"
        PEL_WINGS_INSTALLED=$PEL_WINGS_VERSION; PEL_RESTART_WINGS=1
        ok "Wings $PEL_WINGS_VERSION ($PEL_ARCH, SHA-256 geprüft) → $PEL_WINGS_BIN"
    fi
    install -d -m 0755 /etc/pelican /var/lib/pelican
    if [ "$HAS_SYSTEMD" = 1 ]; then
        cat > /etc/systemd/system/pelican-wings.service <<EOF
# erzeugt von ghostnode-root.sh – Pelican Wings (Spielserver-Dienst des Gameserver-Panels)
[Unit]
Description=Pelican Wings (GhostNode)
After=docker.service
Requires=docker.service
PartOf=docker.service
ConditionPathExists=/etc/pelican/config.yml

[Service]
User=root
WorkingDirectory=/etc/pelican
LimitNOFILE=4096
RuntimeDirectory=wings
PIDFile=/var/run/wings/daemon.pid
ExecStart=$PEL_WINGS_BIN
Restart=on-failure
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
EOF
        systemctl daemon-reload
    fi
}

pel_node() {   # Node „GhostNode“ für diesen Server im Panel anlegen und Wings-Konfiguration schreiben (nur, wenn noch keine da ist)
    local yml=/etc/pelican/config.yml
    # 9.5.3: Datei aus der Zeit der Panel-Vorlage (remote: http://panel.test) → Wings findet das Panel nicht; beiseitelegen und neu erzeugen
    if [ -f "$yml" ] && ! grep -qE "^remote: *['\"]?https://$PEL_HOST/?['\"]? *\$" "$yml"; then
        mv -f "$yml" "$yml.alt-$(date +%Y%m%d-%H%M%S)"; chmod 600 "$yml".alt-* 2>/dev/null || true
        warn "Wings-Konfiguration zeigte nicht auf https://$PEL_HOST – wird neu erzeugt (alte Datei: $yml.alt-*)."
    fi
    if [ -f "$yml" ]; then
        PEL_WINGS_API=$(awk '/^api:/{a=1;next} a&&/^[^ ]/{a=0} a&&/^  port:/{print $2; exit}' "$yml"); PEL_WINGS_SFTP=$(awk '/bind_port:/{print $2; exit}' "$yml")
        PEL_WINGS_API=${PEL_WINGS_API:-8080}; PEL_WINGS_SFTP=${PEL_WINGS_SFTP:-2022}
    else
        [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ] || { warn "Node noch nicht angelegt (erst mit HTTPS-Zertifikat für $PEL_HOST) – danach: $0 pelican install"; return 0; }
        need_port "$PEL_WINGS_API" pelican-wings; need_port "$PEL_WINGS_SFTP" pelican-wings
        local mem disk id
        mem=$(awk '/^MemTotal:/{print int($2/1024)}' /proc/meminfo); disk=$(df -Pm /var/lib | awk 'NR==2{print $4}')
        id=$(pel_php_boot 'echo (int)App\Models\Node::where("fqdn", getenv("GN_FQDN"))->value("id");' GN_FQDN="$PEL_HOST" 2>/dev/null | tail -1) || true
        if [ "${id:-0}" = 0 ]; then
            pel_artisan p:node:make --no-interaction --name=GhostNode --description="Dieser Server (ghostnode-root.sh)" --fqdn="$PEL_HOST" --public=1 --scheme=https --proxy=0 --maintenance=0 \
                --maxMemory="$mem" --overallocateMemory=0 --maxDisk="$disk" --overallocateDisk=0 --maxCpu=0 --overallocateCpu=-1 --uploadSize=100 \
                --daemonListeningPort="$PEL_WINGS_API" --daemonConnectingPort="$PEL_WINGS_API" --daemonSFTPPort="$PEL_WINGS_SFTP" --daemonSFTPAlias="" --daemonBase=/var/lib/pelican/volumes >/dev/null \
                || { warn "Node konnte nicht automatisch angelegt werden – im Panel: Admin → Nodes → Neu (FQDN $PEL_HOST, Port $PEL_WINGS_API, SFTP $PEL_WINGS_SFTP), Konfiguration nach $yml."; return 0; }
            id=$(pel_php_boot 'echo (int)App\Models\Node::where("fqdn", getenv("GN_FQDN"))->value("id");' GN_FQDN="$PEL_HOST" 2>/dev/null | tail -1) || true
            [[ "$id" =~ ^[1-9][0-9]*$ ]] || { warn "Node angelegt, aber nicht gefunden – im Panel prüfen (Admin → Nodes)."; return 0; }
        fi
        ( umask 077; pel_artisan p:node:configuration "$id" --format=yaml --no-interaction > "$yml.tmp" ) && grep -q '^uuid:' "$yml.tmp" && mv "$yml.tmp" "$yml" \
            || { rm -f "$yml.tmp"; warn "Wings-Konfiguration nicht erzeugt – im Panel: Node → Konfiguration → nach $yml kopieren."; return 0; }
        chmod 600 "$yml"; PEL_RESTART_WINGS=1
        ok "Node „GhostNode“ (#$id, $PEL_HOST, API $PEL_WINGS_API, SFTP $PEL_WINGS_SFTP) – Wings-Konfiguration $yml"
    fi
    # Firewall: nur dazu, nie zurücksetzen – Spielserver-Ports veröffentlicht Docker selbst (an ufw vorbei)
    if command -v ufw >/dev/null; then
        { ufw allow "$PEL_WINGS_API/tcp" comment 'Pelican Wings' && ufw allow "$PEL_WINGS_SFTP/tcp" comment 'Pelican SFTP'; } >/dev/null 2>&1 || warn "ufw-Regeln für Wings nicht gesetzt – von Hand: ufw allow $PEL_WINGS_API/tcp; ufw allow $PEL_WINGS_SFTP/tcp"
    fi
    if [ "$HAS_SYSTEMD" = 1 ]; then
        svc enable pelican-wings
        if [ "${PEL_RESTART_WINGS:-0}" = 1 ]; then systemctl restart pelican-wings || warn "Wings startet nicht – journalctl -u pelican-wings -n 50"; fi   # Spielserver-Container laufen dabei weiter
    fi
    return 0
}

run_backup() {   # run_backup → Rückgabe von ghostnode-backup (0 ok, 3 nur Spiegel fehlgeschlagen); letzte Zeilen (Geheimnisse maskiert) in GN_BACKUP_OUT
    local out rc=0
    out=$("${1:-/usr/local/sbin/ghostnode-backup}" 2>&1) || rc=$?
    GN_BACKUP_OUT=$(printf '%s\n' "$out" | tail -n 5 | sed -E "s/(pass(wor[dt])?|passwd|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig")
    return $rc
}
pel_backup_hook() {   # eingebunden von ghostnode-backup: Panel-Datenbank + .env (APP_KEY!) – NICHT die Spielserver-Daten
    install -d -m 0750 "$CONF_DIR/backup.d"
    cat > "$CONF_DIR/backup.d/pelican.sh" <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Spielserver (Wings-Volumes) sichert das Panel selbst.
if [ -f $PEL_CONF ] && [ -d $PEL_DIR ]; then
    { if [ "$PEL_DB" = mariadb ]; then mysqldump --single-transaction --routines $PEL_DB_NAME | gzip > "\$W/pelican-datenbank.sql.gz"
      elif command -v sqlite3 >/dev/null; then sqlite3 $PEL_DIR/database/database.sqlite ".backup '\$W/pelican-datenbank.sqlite'"
      else cp $PEL_DIR/database/database.sqlite "\$W/pelican-datenbank.sqlite"; fi
      tar -czf "\$W/pelican-panel.tar.gz" -C $PEL_DIR .env plugins \$( [ -d $PEL_DIR/storage/app ] && echo storage/app ); } \\
        || { echo "Pelican-Backup fehlgeschlagen" >&2; PEL_BACKUP_FEHLER=1; }
fi
EOF
    chmod 640 "$CONF_DIR/backup.d/pelican.sh"
    # ältere ghostnode-backup ohne Einbindung → neu schreiben lassen
    if [ -f /usr/local/sbin/ghostnode-backup ] && ! grep -q 'backup.d' /usr/local/sbin/ghostnode-backup; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Panel-Datenbank + .env (nicht die Spielserver – die sichert das Panel unter Server → Backups)"
}

pel_state() {   # Status für Admin → Server (der Agent ergänzt, ob die Dienste laufen)
    install -d -m 0750 -o root -g "$APP_USER" /var/lib/ghostnode 2>/dev/null || true
    local admins; admins=$(sso_json "$(sso_state_get pelican '{}')" admins); [[ "$admins" =~ ^\[(\"[0-9]{1,12}\"(,\"[0-9]{1,12}\")*)?\]$ ]] || admins='[]'
    printf '{"installed":true,"url":"https://%s","panel_version":"%s","wings_version":"%s","php":"%s","fpm_unit":"php%s-fpm","db":"%s","sso":%s,"sso_auto":%s,"admin_subs":%s,"wings_config":%s,"updated":%s}\n' \
        "$PEL_HOST" "${PEL_PANEL_INSTALLED:-?}" "${PEL_WINGS_INSTALLED:-?}" "$PEL_PHPV" "$PEL_PHPV" "$PEL_DB" "$([ "${PEL_SSO:-0}" = 1 ] && echo true || echo false)" \
        "$(pel_sso_auto_on && echo true || echo false)" "$admins" "$([ -f /etc/pelican/config.yml ] && echo true || echo false)" "$(date +%s)" > "$PEL_STATE.tmp"
    chown root:"$APP_USER" "$PEL_STATE.tmp" 2>/dev/null || true; chmod 640 "$PEL_STATE.tmp"; mv "$PEL_STATE.tmp" "$PEL_STATE"
}

pel_check() {
    pel_load
    is_active pelican-queue && ok "Panel-Warteschlange läuft" || fail "Panel-Warteschlange läuft nicht (journalctl -u pelican-queue)"
    is_active "php$PEL_PHPV-fpm" && [ -S /run/php/pelican.sock ] && ok "PHP-FPM $PEL_PHPV für das Panel läuft" || fail "PHP-FPM-Pool des Panels fehlt (/run/php/pelican.sock)"
    if [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ]; then
        local c; c=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code}' --resolve "$PEL_HOST:443:127.0.0.1" "https://$PEL_HOST/login" 2>/dev/null) || true
        [[ "${c:-000}" =~ ^(200|302)$ ]] && ok "https://$PEL_HOST/login → $c" || fail "Panel antwortet mit ${c:-000} ($PEL_DIR/storage/logs/)"
    else warn "Panel noch ohne HTTPS ($PEL_HOST)"; fi
    if [ -f /etc/pelican/config.yml ]; then is_active pelican-wings && ok "Wings läuft (API $PEL_WINGS_API, SFTP $PEL_WINGS_SFTP)" || fail "Wings läuft nicht (journalctl -u pelican-wings)"
    else warn "Wings wartet auf die Node-Konfiguration (/etc/pelican/config.yml)"; fi
    return 0
}

pel_install() {   # einrichten oder (wenn schon da) auf die festen Versionen bringen
    pel_load; pel_preflight || return 1
    step "Gameserver-Panel (Pelican $PEL_PANEL_VERSION, Wings $PEL_WINGS_VERSION) – $PEL_HOST"
    local fresh=0; pel_installed || fresh=1
    if [ "$fresh" = 0 ] && [ "${PEL_PANEL_INSTALLED:-}" != "$PEL_PANEL_VERSION" ]; then
        if [ -x /usr/local/sbin/ghostnode-backup ]; then
            local brc=0; run_backup || brc=$?
            case $brc in
                0) ok "Backup vor dem Panel-Update" ;;
                3) warn "Backup gespeichert – nur der Spiegel in die alte MySQL ist fehlgeschlagen. Panel-Update läuft weiter." ;;
                *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2
                   die "Backup fehlgeschlagen (Code $brc, Grund oben; ganze Ausgabe: ghostnode backup) – Panel-Update abgebrochen (nichts verändert)." ;;
            esac
        fi
    fi
    pel_user
    pel_db_choose
    pel_php_setup
    pel_composer
    pel_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode pelican install“ setzt fort)
    if [ "${PEL_PANEL_INSTALLED:-}" != "$PEL_PANEL_VERSION" ] || [ ! -f "$PEL_DIR/artisan" ]; then
        if [ "$fresh" = 0 ] && [ -f "$PEL_DIR/artisan" ]; then
            pel_artisan down --no-interaction >/dev/null 2>&1 || true
            tar -czf "/var/backups/ghostnode/pelican-code-${PEL_PANEL_INSTALLED:-alt}-$(date +%Y%m%d-%H%M).tar.gz" -C "$PEL_DIR" --exclude=./vendor --exclude=./storage/logs . 2>/dev/null \
                && ok "alter Panel-Stand gesichert (/var/backups/ghostnode/pelican-code-*)" || warn "alter Panel-Stand nicht gesichert"
        fi
        pel_panel_files
        pel_env
        pel_db_setup
        pel_plugin_heal
        pel_artisan p:plugin:composer --no-interaction >/dev/null 2>&1 || true   # Composer-Pakete der Plugins nach dem Austausch
        pel_migrate
        pel_perms
        PEL_PANEL_INSTALLED=$PEL_PANEL_VERSION; PEL_RESTART_QUEUE=1; pel_save
        [ "$fresh" = 0 ] && { pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true; }
        pel_artisan up --no-interaction >/dev/null 2>&1 || true
    else
        pel_env; pel_db_setup; pel_plugin_heal
        ok "Panel ist auf $PEL_PANEL_VERSION"
    fi
    pel_admin
    pel_units
    pel_nginx; pel_cert; pel_nginx
    pel_sso
    pel_nginx   # GhostNode-Anmeldung als Standard (nur mit eingerichtetem SSO + PEL_SSO_AUTO=1)
    pf_pelican_mail || true   # 9.6: Panel-Mails ins interne Postfach (nur wenn eingerichtet und keine eigenen Mail-Werte)
    if [ "$PEL_THEME" = 1 ]; then pel_theme an || true; fi   # GhostNode-Look – ein Fehler hält das Panel nie auf
    if [ "$PEL_SUBPICK" = 1 ]; then pelsub_apply an || true; fi   # Konto-Auswahl für Unterbenutzer (Block „gn-pelsub“) – dito
    if [ "${PEL_SSO:-0}" = 1 ]; then avs_pel_plugin || true; fi   # 9.6: Profilbilder von GhostNode (Block „gn-avatar“) – dito
    pel_docker
    pel_wings
    pel_node
    pel_save
    pel_backup_hook
    pel_state
    pel_admin_sync || true   # Superuser → Panel-Admin (über die GhostNode-Anmeldung)
    plim_sync full || true   # 9.6: Panel-Grenzen je Rolle, Sperren bei entzogenem Panel-Recht (Block „gn-pellimits“)
    avs_sync full || true    # 9.6: Profilbilder → Panel (Block „gn-avatar“)
    pel_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Gameserver-Panel:${c_0} https://$PEL_HOST  (über den Wildcard-DNS-Eintrag der Domain)"
        [ -f "$PEL_ADMIN_FILE" ] && echo "   1. Erste Anmeldung: Zugang in $PEL_ADMIN_FILE – Passwort sofort ändern, 2FA einschalten, Datei löschen."
        echo "   2. Webseite → Admin → Rollen: Recht „panel.access“ an die Rollen geben, die das Panel nutzen dürfen (Administratoren haben es)."
        echo "   3. Panel → Admin → Nodes: Node „GhostNode“ prüfen (Ressourcen), Allocations (Spielserver-Ports) anlegen, dann Server erstellen."
        echo "   Spielserver-Daten liegen in /var/lib/pelican/volumes – sichert das Panel (Server → Backups), nicht ghostnode-backup."
    fi
}

pel_remove() {
    pel_installed || die "Das Gameserver-Panel ist hier nicht eingerichtet."
    pel_load
    if [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        local a; read -r -p "  Gameserver-Panel entfernen? Spielserver stoppen dabei. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Gameserver-Panel entfernen"
    [ -x /usr/local/sbin/ghostnode-backup ] && { run_backup && ok "Backup vorher" || warn "Backup fehlgeschlagen ($(printf '%s' "$GN_BACKUP_OUT" | tail -n1)) – weiter, Panel-Ordner wird nur verschoben."; }
    local u; for u in pelican-wings pelican-queue; do systemctl disable --now "$u" >/dev/null 2>&1 || true; rm -f "/etc/systemd/system/$u.service"; done
    [ "$HAS_SYSTEMD" = 1 ] && systemctl daemon-reload
    rm -f /etc/cron.d/ghostnode-pelican /etc/nginx/sites-enabled/ghostnode-pelican.conf /etc/nginx/sites-available/ghostnode-pelican.conf /etc/letsencrypt/renewal-hooks/deploy/ghostnode-pelican.sh
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    rm -f "/etc/php/$PEL_PHPV/fpm/pool.d/pelican.conf"; svc restart "php$PEL_PHPV-fpm" 2>/dev/null || true
    if want web && [ -f "$WEB_DIR/tools/pelican-oidc.php" ]; then (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pelican-oidc.php" remove >/dev/null) && ok "OIDC-App auf der Webseite entfernt"; fi
    local keep; keep=/var/backups/ghostnode/pelican-entfernt-$(date +%Y%m%d-%H%M)
    install -d -m 0700 /var/backups/ghostnode
    mv "$PEL_DIR" "$keep" && ok "Panel-Ordner (mit .env/APP_KEY) verschoben nach $keep"
    rm -f "$PEL_WINGS_BIN" "$PEL_STATE" "$CONF_DIR/backup.d/pelican.sh"
    mv "$PEL_CONF" "$PEL_CONF.entfernt"; mv "$PEL_SECRETS" "$PEL_SECRETS.entfernt"
    ok "Entfernt. Behalten (bitte selbst entscheiden): Datenbank „$PEL_DB_NAME“ (${PEL_DB}), Spielserver-Daten /var/lib/pelican, /etc/pelican, Docker, PHP $PEL_PHPV, Zertifikat $PEL_HOST."
    echo "  Ganz löschen: mysql -e 'DROP DATABASE $PEL_DB_NAME; DROP USER $PEL_DB_USER@localhost'; rm -rf /var/lib/pelican /etc/pelican; certbot delete --cert-name $PEL_HOST"
}

pel_status() {
    if ! pel_installed; then echo "Gameserver-Panel (Pelican): nicht eingerichtet – ghostnode pelican install"; return 0; fi
    pel_load
    echo "${c_b}Gameserver-Panel (Pelican)${c_0}  https://$PEL_HOST"
    echo "  Panel:      ${PEL_PANEL_INSTALLED:-?} (fest: $PEL_PANEL_VERSION) · PHP $PEL_PHPV · Datenbank $PEL_DB$([ "$PEL_DB" = mariadb ] && echo " ($PEL_DB_NAME)")"
    echo "  Wings:      ${PEL_WINGS_INSTALLED:-?} (fest: $PEL_WINGS_VERSION) · API $PEL_WINGS_API · SFTP $PEL_WINGS_SFTP · Konfiguration $([ -f /etc/pelican/config.yml ] && echo vorhanden || echo fehlt)"
    echo "  Anmeldung:  $(pel_sso_auto_on && echo 'nur GhostNode (automatisch, Recht panel.access) · Notzugang /login?lokal=1 · ghostnode pelican sso an|aus' || { [ "${PEL_SSO:-0}" = 1 ] && echo 'GhostNode (Recht panel.access) + eigene Panel-Konten · ghostnode pelican sso an|aus' || echo 'nur eigene Panel-Konten'; })"
    echo "  Aussehen:   GhostNode-Look $([ "$PEL_THEME" = 1 ] && echo an || echo aus)$([ "$PEL_THEME" = 1 ] && [ ! -f "$PEL_DIR/plugins/ghostnode-theme/plugin.json" ] && echo ' (nicht eingespielt – ghostnode pelican theme an)') · ghostnode pelican theme an|aus"
    echo "  Unterbenutzer: Konto-Auswahl $([ "$PEL_SUBPICK" = 1 ] && echo an || echo aus)$([ "$PEL_SUBPICK" = 1 ] && [ ! -f "$PEL_DIR/plugins/ghostnode-subusers/plugin.json" ] && echo ' (nicht eingespielt – ghostnode pelican subuser-picker an)') · ghostnode pelican subuser-picker an|aus"
    local u; for u in pelican-queue pelican-wings "php$PEL_PHPV-fpm" docker; do printf '  %-18s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
}

cmd_pelican() {
    local sub=${ARGS[0]:-status}
    case "$sub" in
        status) pel_status ;;
        install|update) if [ "$sub" = update ] && ! pel_installed; then die "Nicht eingerichtet – zuerst: ghostnode pelican install"; fi; pel_install || exit 1 ;;
        remove|entfernen) pel_remove ;;
        sso) pel_sso_cmd "${ARGS[1]:-status}" ;;
        grenzen|limits) plim_cmd "${ARGS[1]:-status}" ;;   # 9.6: Panel-Grenzen je Rolle (Block „gn-pellimits“)
        subuser-picker|kontowahl) pelsub_cmd "${ARGS[1]:-}" ;;   # eigenes Plugin: Unterbenutzer aus vorhandenen Konten (Block „gn-pelsub“)
        theme|design) pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"; pel_load
            case "${ARGS[1]:-}" in
                '') echo "GhostNode-Look im Panel: $([ "$PEL_THEME" = 1 ] && echo an || echo aus)  (ändern: ghostnode pelican theme an|aus)" ;;
                an) pel_theme an || exit 1; PEL_THEME=1; pel_save ;;
                aus) pel_theme aus; PEL_THEME=0; pel_save ;;
                *) die "Aufruf: ghostnode pelican theme [an|aus]" ;;
            esac ;;
        logs|log) pel_installed || die "Nicht eingerichtet."; pel_load
            journalctl -u pelican-queue -u pelican-wings -n 80 --no-pager 2>/dev/null || true
            local l; l=$(ls -t "$PEL_DIR"/storage/logs/*.log 2>/dev/null | head -1 || true)
            if [ -n "$l" ]; then echo "── $l"; tail -n 40 "$l"; fi ;;
        *) die "Aufruf: ghostnode pelican [status|install|update|remove|logs|theme [an|aus]|subuser-picker [an|aus]|sso [an|aus|status]|grenzen [status|sync]]" ;;
    esac
}

# >>> gn-mastodon (optionale Rolle „social“ – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mastodon_root_test.sh)
# ---------------------------------------------------------------- Soziales Netzwerk: Mastodon (optional)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): docs.joinmastodon.org – admin/install, admin/config
# (Umgebungsvariablen, OIDC), admin/tootctl, admin/upgrading, admin/backups, admin/migrating – sowie docker-compose.yml und
# lib/tasks/{db,mastodon}.rake der Veröffentlichung v4.7.6 (github.com/mastodon/mastodon), um Dienstnamen, Ports und die
# Reihenfolge der Migrationen zu verstehen.
# Installiert nur mit „ghostnode mastodon install“ (oder „install --rolle=social“); danach hält „ghostnode update“ es auf den festen
# Abbildern oben (MSTDN_*), mit Backup vor jedem Versionswechsel. Für Server ohne Mastodon ändert sich nichts.
#   Adresse     eigene Subdomain social.<domain> (LOCAL_DOMAIN = WEB_DOMAIN) – die Hauptdomain hat schon eigenes ActivityPub/WebFinger (ap.php)
#   Betrieb     Docker Compose (offizielle, unveränderte Abbilder), Projekt „ghostnode-mastodon“, Dienst ghostnode-mastodon.service
#   Ports       Web 127.0.0.1:18095, Streaming 127.0.0.1:18096 – nur lokal; nginx auf dem Host ist der einzige Weg nach außen (HTTPS)
#   Dateien     /opt/ghostnode/mastodon (Compose), /var/lib/ghostnode-mastodon (PostgreSQL, Valkey, Medien) – bleiben bei update/remove
#   Geheimnisse /etc/ghostnode/mastodon.env + mastodon-db.env (0600, einmal erzeugt, nie überschrieben, nie auf dem Bildschirm)
MSTDN_COMPOSE_DIR=/opt/ghostnode/mastodon
MSTDN_DATA=/var/lib/ghostnode-mastodon
MSTDN_CONF=$CONF_DIR/mastodon.conf
MSTDN_ENV=$CONF_DIR/mastodon.env
MSTDN_DB_ENV=$CONF_DIR/mastodon-db.env
MSTDN_ADMIN_FILE=$CONF_DIR/mastodon-admin.txt
MSTDN_STATE=/var/lib/ghostnode/mastodon.json
MSTDN_LOG=/var/log/ghostnode-mastodon.log
MSTDN_UNIT=ghostnode-mastodon
MSTDN_PROJECT=ghostnode-mastodon
MSTDN_WEB_PORT=18095
MSTDN_STREAM_PORT=18096
MSTDN_PG_DIR=postgres17                    # Ordner je PostgreSQL-Hauptversion (ein Wechsel braucht pg_dump/restore, siehe ROOTSERVER.md)
MSTDN_DB_NAME=mastodon_production
MSTDN_DB_USER=mastodon
MSTDN_UNIT_DIR=/etc/systemd/system
MSTDN_NGINX_DIR=/etc/nginx
MSTDN_CRON_FILE=/etc/cron.d/ghostnode-mastodon
MSTDN_PFLEGE=/usr/local/sbin/ghostnode-mastodon-pflege
MSTDN_BACKUP_BIN=/usr/local/sbin/ghostnode-backup
MSTDN_CONF_VARS=(MSTDN_HOST MSTDN_INSTALLED MSTDN_REG MSTDN_SSO MSTDN_MEDIA_BACKUP MSTDN_DB_READY MSTDN_THEME MSTDN_SSO_AUTO MSTDN_MASCOT)

mstdn_installed() { [ -f "$MSTDN_CONF" ]; }
mstdn_load() {
    # shellcheck source=/dev/null
    if [ -f "$MSTDN_CONF" ]; then . "$MSTDN_CONF"; fi
    MSTDN_HOST=${MSTDN_HOST:-social.${DOMAIN:-example.org}}; MSTDN_REG=${MSTDN_REG:-zu}; MSTDN_SSO=${MSTDN_SSO:-0}
    MSTDN_MEDIA_BACKUP=${MSTDN_MEDIA_BACKUP:-0}; MSTDN_DB_READY=${MSTDN_DB_READY:-0}; MSTDN_THEME=${MSTDN_THEME:-1}; MSTDN_SSO_AUTO=${MSTDN_SSO_AUTO:-1}
    return 0
}
mstdn_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MSTDN_CONF" "${MSTDN_CONF_VARS[@]}"; chmod 640 "$MSTDN_CONF"; }
mstdn_dc() { docker compose -p "$MSTDN_PROJECT" -f "$MSTDN_COMPOSE_DIR/docker-compose.yml" "$@"; }

mstdn_pins_ok() {   # alle Abbilder mit Tag UND Digest? (sonst – z. B. „TODO“ – wird nichts installiert)
    local p bad=0
    for p in "$MSTDN_IMAGE" "$MSTDN_STREAMING_IMAGE" "$MSTDN_PG_IMAGE" "$MSTDN_KV_IMAGE"; do
        [[ "$p" =~ ^[a-z0-9.-]+(/[a-z0-9._-]+)+:[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$ ]] || { echo "  ✖ Abbild nicht fest eingetragen (Tag + Digest nötig): ${p:-leer}" >&2; bad=1; }
    done
    [[ "$MSTDN_IMAGE" == *":$MSTDN_VERSION@sha256:"* && "$MSTDN_STREAMING_IMAGE" == *":$MSTDN_VERSION@sha256:"* ]] \
        || { echo "  ✖ Mastodon-Abbilder passen nicht zu MSTDN_VERSION=$MSTDN_VERSION" >&2; bad=1; }
    return $bad
}
mstdn_host_ok() {   # gültiger Name, nicht die Hauptdomain (dort antwortet die Webseite selbst auf WebFinger/ActivityPub)
    [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ] && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]
}
mstdn_reg_arg() {   # zu|antrag|offen → Wort für „tootctl settings registrations …“ (sonst Fehler)
    case "${1:-}" in
        zu|close|geschlossen) echo close ;;
        antrag|approved|freigabe) echo approved ;;
        offen|open) echo open ;;
        *) return 1 ;;
    esac
}
mstdn_reg_name() { case "$1" in close) echo zu ;; approved) echo antrag ;; open) echo offen ;; *) echo "$1" ;; esac; }

# ---- Geheimnisse (mastodon.env): Werte nur in der Datei; vorhandene Schlüssel werden nie verändert (außer den OIDC-Zeilen)
mstdn_env_get() { [ -f "$MSTDN_ENV" ] || return 0; sed -n "s/^$1=//p" "$MSTDN_ENV" | head -1 | sed "s/^'\\(.*\\)'\$/\\1/"; }
mstdn_env_line() {   # mstdn_env_line SCHLÜSSEL (Wert in GN_V) → Zeile im Format für Docker Compose (einfache Anführungszeichen, wenn nötig)
    case "$GN_V" in *"'"*|*$'\n'*) echo "  ✖ Wert für $1 darf kein ' und keinen Zeilenumbruch enthalten." >&2; return 1 ;; esac
    if [[ "$GN_V" =~ ^[A-Za-z0-9._@:/+=,-]*$ ]]; then printf '%s=%s\n' "$1" "$GN_V"; else printf "%s='%s'\n" "$1" "$GN_V"; fi
}
mstdn_env_add() {   # mstdn_env_add SCHLÜSSEL WERT → 0 = angehängt, 1 = schon vorhanden (bleibt unverändert)
    grep -q "^$1=" "$MSTDN_ENV" 2>/dev/null && return 1
    local line; line=$(GN_V=$2 mstdn_env_line "$1") || die "Ungültiger Wert für $1 in $MSTDN_ENV."
    printf '%s\n' "$line" >> "$MSTDN_ENV"
}
mstdn_env_put() {   # mstdn_env_put SCHLÜSSEL WERT – nur für veränderliche Zeilen (OIDC); leerer Wert entfernt die Zeile
    local line="" tmp
    if [ -n "$2" ]; then line=$(GN_V=$2 mstdn_env_line "$1") || die "Ungültiger Wert für $1."; fi
    [ "$(grep -m1 "^$1=" "$MSTDN_ENV" 2>/dev/null || true)" = "$line" ] && return 1
    tmp=$(umask 077; mktemp "$MSTDN_ENV.XXXXXX")
    GN_K=$1 GN_L=$line awk 'BEGIN{k=ENVIRON["GN_K"]"="; l=ENVIRON["GN_L"]} index($0,k)==1 {if(!d && l!="") print l; d=1; next} {print} END{if(!d && l!="") print l}' "$MSTDN_ENV" > "$tmp"
    chmod 600 "$tmp"; mv "$tmp" "$MSTDN_ENV"
}
mstdn_hex() { od -An -tx1 -N"$1" /dev/urandom | tr -d ' \n'; }
mstdn_env_ensure() {   # mastodon.env + mastodon-db.env anlegen bzw. ergänzen (idempotent) → 0 geändert, 1 unverändert
    local before=""; [ -f "$MSTDN_ENV" ] && before=$(cksum < "$MSTDN_ENV")
    install -d -m 0750 "$CONF_DIR"
    if [ ! -f "$MSTDN_ENV" ]; then
        ( umask 077; printf '%s\n' "# erzeugt von ghostnode-root.sh – Mastodon ($MSTDN_HOST). Nur root. Nicht weitergeben, nicht ins Git." \
            "# Geheimnisse hier NIE ändern (Datenverlust); SMTP_*-Zeilen dürfen angepasst werden (danach: ghostnode mastodon update)." > "$MSTDN_ENV" )
    fi
    chmod 600 "$MSTDN_ENV"; chown root:root "$MSTDN_ENV" 2>/dev/null || true
    local have; have=$(mstdn_env_get LOCAL_DOMAIN)
    if [ -n "$have" ] && [ "$have" != "$MSTDN_HOST" ]; then
        die "Mastodon läuft schon unter $have – LOCAL_DOMAIN lässt sich nachträglich nicht ändern (Föderation). MSTDN_HOST in $MSTDN_CONF zurück auf $have setzen."
    fi
    mstdn_env_add LOCAL_DOMAIN "$MSTDN_HOST" || true
    mstdn_env_add WEB_DOMAIN "$MSTDN_HOST" || true
    mstdn_env_add RAILS_ENV production || true
    mstdn_env_add NODE_ENV production || true
    mstdn_env_add DEFAULT_LOCALE de || true
    mstdn_env_add SINGLE_USER_MODE false || true
    mstdn_env_add RAILS_LOG_LEVEL warn || true
    mstdn_env_add DB_HOST mstdn-db || true
    case "$(mstdn_env_get DB_HOST)" in db|'') mstdn_env_put DB_HOST mstdn-db || true ;; esac   # 9.6: alte Namen umstellen (Namenskonflikt im Mail-Netz)
    mstdn_env_add DB_PORT 5432 || true
    mstdn_env_add DB_NAME "$MSTDN_DB_NAME" || true
    mstdn_env_add DB_USER "$MSTDN_DB_USER" || true
    mstdn_env_add DB_PASS "$(rand 40)" || true
    mstdn_env_add REDIS_HOST mstdn-redis || true
    case "$(mstdn_env_get REDIS_HOST)" in redis|'') mstdn_env_put REDIS_HOST mstdn-redis || true ;; esac   # 9.6: Mailcows Redis heißt im Mailcow-Netz auch „redis“
    mstdn_env_add REDIS_PORT 6379 || true
    mstdn_env_add ES_ENABLED false || true
    mstdn_env_add S3_ENABLED false || true
    mstdn_env_add SECRET_KEY_BASE "$(mstdn_hex 64)" || true
    # Mail: vorhandener Mailversand des Servers (secrets.env, Teil „mail“) – nur, wenn hier noch nichts steht
    if [ -n "${SMTP_HOST:-}" ] && ! grep -q '^SMTP_SERVER=' "$MSTDN_ENV"; then
        mstdn_env_add SMTP_SERVER "$SMTP_HOST" || true
        mstdn_env_add SMTP_PORT "${SMTP_PORT:-587}" || true
        mstdn_env_add SMTP_LOGIN "${SMTP_USER:-}" || true
        mstdn_env_add SMTP_PASSWORD "${SMTP_PASS:-}" || true
        mstdn_env_add SMTP_FROM_ADDRESS "${SMTP_FROM:-noreply@${DOMAIN:-$MSTDN_HOST}}" || true
        mstdn_env_add SMTP_AUTH_METHOD plain || true
        mstdn_env_add SMTP_OPENSSL_VERIFY_MODE peer || true
        if [ "${SMTP_PORT:-587}" = 465 ]; then mstdn_env_add SMTP_TLS true || true; else mstdn_env_add SMTP_ENABLE_STARTTLS auto || true; fi
    fi
    # Zugang der Datenbank für den PostgreSQL-Container – eigene Datei, damit er die übrigen Geheimnisse nie sieht
    if [ ! -f "$MSTDN_DB_ENV" ]; then
        local pw; pw=$(mstdn_env_get DB_PASS)
        ( umask 077; printf '%s\n' "# erzeugt von ghostnode-root.sh – nur für den PostgreSQL-Container von Mastodon (nicht ändern)" \
            "POSTGRES_USER=$MSTDN_DB_USER" "POSTGRES_DB=$MSTDN_DB_NAME" "POSTGRES_PASSWORD=$pw" > "$MSTDN_DB_ENV" )
    fi
    chmod 600 "$MSTDN_DB_ENV"; chown root:root "$MSTDN_DB_ENV" 2>/dev/null || true
    [ "$before" != "$(cksum < "$MSTDN_ENV")" ]
}
mstdn_env_tool_secrets() {   # Schlüssel, die Mastodon selbst erzeugt (Verschlüsselung, Web-Push) – Ausgabe wird nur gelesen, nie angezeigt
    local out k n=0
    if ! grep -q '^ACTIVE_RECORD_ENCRYPTION_PRIMARY_KEY=' "$MSTDN_ENV"; then
        out=$(mstdn_dc run --rm --no-deps -T web bin/rails db:encryption:init 2>/dev/null) || die "Mastodon-Schlüssel (db:encryption:init) nicht erzeugt – Details: ghostnode mastodon logs"
        for k in ACTIVE_RECORD_ENCRYPTION_DETERMINISTIC_KEY ACTIVE_RECORD_ENCRYPTION_KEY_DERIVATION_SALT ACTIVE_RECORD_ENCRYPTION_PRIMARY_KEY; do
            local v; v=$(printf '%s\n' "$out" | sed -n "s/^[[:space:]]*$k=\\([A-Za-z0-9]\\{32,\\}\\)[[:space:]]*\$/\\1/p" | head -1)
            [ -n "$v" ] || die "Mastodon-Schlüssel ($k) nicht erkannt – nichts gespeichert. Abbild-Version prüfen."
            mstdn_env_add "$k" "$v" || true; n=$((n+1))
        done
    fi
    if ! grep -q '^VAPID_PRIVATE_KEY=' "$MSTDN_ENV"; then
        out=$(mstdn_dc run --rm --no-deps -T web bundle exec rails mastodon:webpush:generate_vapid_key 2>/dev/null) || die "Web-Push-Schlüssel (VAPID) nicht erzeugt – Details: ghostnode mastodon logs"
        local priv pub
        priv=$(printf '%s\n' "$out" | sed -n 's/^[[:space:]]*VAPID_PRIVATE_KEY=\([A-Za-z0-9_=-]\{20,\}\)[[:space:]]*$/\1/p' | head -1)
        pub=$(printf '%s\n' "$out" | sed -n 's/^[[:space:]]*VAPID_PUBLIC_KEY=\([A-Za-z0-9_=-]\{20,\}\)[[:space:]]*$/\1/p' | head -1)
        [ -n "$priv" ] && [ -n "$pub" ] || die "Web-Push-Schlüssel nicht erkannt – nichts gespeichert."
        mstdn_env_add VAPID_PRIVATE_KEY "$priv" || true; mstdn_env_add VAPID_PUBLIC_KEY "$pub" || true; n=$((n+2))
    fi
    [ "$n" = 0 ] || ok "Mastodon-Schlüssel erzeugt ($n) – nur in $MSTDN_ENV"
    return 0
}

# ---- Dateien, die das Script schreibt (Text auf stdout – so prüfbar)
mstdn_compose_yml() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Mastodon $MSTDN_VERSION auf $MSTDN_HOST (nicht von Hand ändern; wird bei install/update neu geschrieben)
# Alle Ports nur an 127.0.0.1 – von außen geht es nur über nginx (HTTPS). Daten: $MSTDN_DATA (bleibt bei update/remove).
name: $MSTDN_PROJECT
services:
  db:
    image: $MSTDN_PG_IMAGE
    restart: always
    shm_size: 256mb
    command: ['postgres', '-c', 'shared_preload_libraries=pg_stat_statements', '-c', 'pg_stat_statements.track=all']   # 9.6: „Query Stats“ in Mastodons PgHero
    env_file: $MSTDN_DB_ENV
    networks:
      internal_network:
        aliases: [mstdn-db]   # 9.6: eindeutiger Name – im Mailcow-Netz heißt Mailcows Redis „redis“
    healthcheck:
      test: ['CMD', 'pg_isready', '-U', '$MSTDN_DB_USER', '-d', '$MSTDN_DB_NAME']
    volumes:
      - $MSTDN_DATA/$MSTDN_PG_DIR:/var/lib/postgresql/data
  redis:
    image: $MSTDN_KV_IMAGE
    restart: always
    networks:
      internal_network:
        aliases: [mstdn-redis]   # 9.6: eindeutiger Name (Mailcow-Netz hat einen eigenen „redis“)
    healthcheck:
      test: ['CMD', 'valkey-cli', 'ping']
    volumes:
      - $MSTDN_DATA/redis:/data
  web:
    image: $MSTDN_IMAGE
    restart: always
    env_file: $MSTDN_ENV
    command: bundle exec puma -C config/puma.rb
    networks: [external_network, internal_network${MSTDN_MAIL_NETS:-}]${MSTDN_MAIL_HOSTS:-}
    healthcheck:
      test: ['CMD-SHELL', "curl -s --noproxy localhost localhost:3000/health | grep -q 'OK' || exit 1"]
    ports:
      - '127.0.0.1:$MSTDN_WEB_PORT:3000'
    depends_on: [db, redis]
    volumes:
      - $MSTDN_DATA/system:/mastodon/public/system
  streaming:
    image: $MSTDN_STREAMING_IMAGE
    restart: always
    env_file: $MSTDN_ENV
    command: node ./streaming/index.js
    networks: [external_network, internal_network]
    healthcheck:
      test: ['CMD-SHELL', "curl -s --noproxy localhost localhost:4000/api/v1/streaming/health | grep -q 'OK' || exit 1"]
    ports:
      - '127.0.0.1:$MSTDN_STREAM_PORT:4000'
    depends_on: [db, redis]
  sidekiq:
    image: $MSTDN_IMAGE
    restart: always
    env_file: $MSTDN_ENV
    command: bundle exec sidekiq
    networks: [external_network, internal_network${MSTDN_MAIL_NETS:-}]${MSTDN_MAIL_HOSTS:-}
    depends_on: [db, redis]
    volumes:
      - $MSTDN_DATA/system:/mastodon/public/system
networks:
  external_network:
  internal_network:
    internal: true
${MSTDN_MAIL_NETDEF:-}
EOF
}
mstdn_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Mastodon (Docker Compose, Projekt $MSTDN_PROJECT)
[Unit]
Description=Mastodon $MSTDN_HOST (GhostNode)
After=docker.service network-online.target
Requires=docker.service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$MSTDN_COMPOSE_DIR
ExecStart=/usr/bin/docker compose -p $MSTDN_PROJECT -f $MSTDN_COMPOSE_DIR/docker-compose.yml up -d --remove-orphans
ExecStop=/usr/bin/docker compose -p $MSTDN_PROJECT -f $MSTDN_COMPOSE_DIR/docker-compose.yml down
TimeoutStartSec=900
TimeoutStopSec=180

[Install]
WantedBy=multi-user.target
EOF
}
# GhostNode-Anmeldung als Standard (nur mit MSTDN_SSO=1 und MSTDN_SSO_AUTO=1, „ghostnode mastodon sso an|aus“).
# Quelle gelesen (nur zur Orientierung): Mastodon v4.7.6 – app/views/auth/sessions/new.html.haml, app/helpers/application_helper.rb
# (provider_sign_in_link: POST), Gemfile (omniauth 2 + omniauth-rails_csrf_protection → Anmelde-Start NUR per POST mit CSRF-Token),
# app/controllers/application_controller.rb (after_sign_out_path_for: mit OMNIAUTH_ONLY=true → /auth/auth/openid_connect/logout, das ohne
# end_session_endpoint ins Leere läuft), config/initializers/content_security_policy.rb (script-src 'self').
# Darum bewusst NICHT OMNIAUTH_ONLY=true (das blendet die Passwort-Anmeldung aus – das lokale Owner-Konto käme nicht mehr hinein):
# nginx hängt an die Anmeldeseite /auth/sign_in ein kleines Skript vom eigenen Host (CSP 'self'), das den Knopf „GhostNode“ sofort
# auslöst (POST mit dem CSRF-Token der Seite) – außer: ?lokal=1 (Notzugang mit Passwort), Abmelde-Marke gn_mstdn_lo (nach „Abmelden“
# bis zum Schließen des Browsers oder bis zum Klick auf „GhostNode“), Versuchs-Marke gn_mstdn_try (60 s, keine Schleife bei Fehlern).
MSTDN_SSO_JS='(function(){if(/[?&]lokal=1/.test(location.search))return;var t=document.querySelector("meta[name=csrf-token]"),p=document.querySelector("meta[name=csrf-param]");if(!t||!p)return;var f=document.createElement("form");f.method="post";f.action="/auth/auth/openid_connect";var i=document.createElement("input");i.type="hidden";i.name=p.content;i.value=t.content;f.appendChild(i);document.body.appendChild(f);f.submit();})();'
mstdn_sso_auto_on() { [ "${MSTDN_SSO:-0}" = 1 ] && [ "${MSTDN_SSO_AUTO:-1}" = 1 ]; }
mstdn_nginx_sub_ok() { nginx -V 2>&1 | grep -q -- '--with-http_sub_module'; }   # Debian/Ubuntu „nginx“/„nginx-core“: ja
mstdn_nginx_proxy() {   # Weiterleitung an Mastodon-Web (gleiche Kopfzeilen wie location /)
    echo "        proxy_pass http://127.0.0.1:$MSTDN_WEB_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header Proxy \"\";"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_redirect off;"
    echo "        proxy_read_timeout 120s;"
}
mstdn_nginx_sso_map() {
    echo "map \"\$request_method:\$arg_lokal:\$cookie_gn_mstdn_lo:\$cookie_gn_mstdn_try\" \$gn_mstdn_sso_tag { default \"\"; \"GET:::\" '<script src=\"/ghostnode-sso.js\" defer></script>'; }"
}
mstdn_nginx_sso_locations() {
    local ck="Path=/; Secure; HttpOnly; SameSite=Lax"
    echo "    # GhostNode-Anmeldung als Standard – Notzugang mit Passwort: https://$MSTDN_HOST/auth/sign_in?lokal=1"
    echo "    location = /auth/sign_in {"
    mstdn_nginx_proxy
    echo "        proxy_set_header Accept-Encoding \"\";"
    echo "        sub_filter_once on;"
    echo "        sub_filter '</head>' '\$gn_mstdn_sso_tag</head>';"
    echo "    }"
    echo "    location = /ghostnode-sso.js {"
    echo "        default_type application/javascript;"
    echo "        add_header Cache-Control \"no-store\" always;"
    echo "        add_header X-Content-Type-Options nosniff always;"
    echo "        return 200 '$MSTDN_SSO_JS';"
    echo "    }"
    echo "    location = /auth/auth/openid_connect {"
    echo "        add_header Set-Cookie \"gn_mstdn_lo=; Max-Age=0; $ck\" always;"
    echo "        add_header Set-Cookie \"gn_mstdn_try=1; Max-Age=60; $ck\" always;"
    echo "        add_header Strict-Transport-Security \"max-age=31536000\" always;"
    mstdn_nginx_proxy
    echo "    }"
    echo "    location = /auth/sign_out {"
    echo "        add_header Set-Cookie \"gn_mstdn_lo=1; $ck\" always;"
    echo "        add_header Strict-Transport-Security \"max-age=31536000\" always;"
    mstdn_nginx_proxy
    echo "    }"
}
mstdn_noreg_on() { [ "${MSTDN_SSO:-0}" = 1 ]; }
mstdn_nginx_noreg_locations() {   # 9.6: neue Konten nur über die Webseite (Altersfrage dort) – keine Selbst-Registrierung in Mastodon
    echo "    # keine eigene Registrierung: neue Konten kommen nur über „Mit GhostNode anmelden“ (Altersfrage auf der Webseite)"
    # Regex statt „location =“: Rails nimmt auch /auth/, /auth.json, /api/v1/accounts/ und /api/v1/accounts.json an (Schrägstrich am Ende
    # und Format-Endung) – die müssen ebenso gesperrt sein. Nur POST (Anlegen) sperren: PUT/PATCH/DELETE /auth = eigenes Konto bearbeiten/löschen,
    # GET /api/v1/accounts?id[]= = mehrere Konten abfragen. Einladungen (/invite/:code) führen zu /auth/sign_up und POST /auth – beides gesperrt.
    echo "    location ~* ^/auth/sign_up(/+|\\.[^/]*)?\$ { return 302 /auth/sign_in; }"
    echo "    location ~* ^/(auth|api/v1/accounts)/*(\\.[^/]*)?\$ {"
    echo "        if (\$request_method = POST) { return 403; }"
    mstdn_nginx_proxy
    echo "    }"
}
mstdn_nginx_conf() {   # mstdn_nginx_conf TLS(0|1) – ohne Zertifikat nur ACME + Hinweis (keine Anmeldung über http)
    local tls=$1 cert=/etc/letsencrypt/live/$MSTDN_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Mastodon $MSTDN_HOST (nicht von Hand ändern)"
    echo "map \$http_upgrade \$gn_mstdn_conn { default upgrade; '' close; }"
    local sso=""; if [ "$tls" = 1 ] && mstdn_sso_auto_on && mstdn_nginx_sub_ok; then sso=1; mstdn_nginx_sso_map; fi
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $MSTDN_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Mastodon: HTTPS-Zertifikat fehlt noch (ghostnode mastodon install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
    echo "    server_name $MSTDN_HOST;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    access_log /var/log/nginx/ghostnode-mastodon.access.log;"; echo "    error_log /var/log/nginx/ghostnode-mastodon.error.log error;"
    echo "    client_max_body_size 100m;"   # Mastodon erlaubt Videos bis ~99 MB
    echo "    keepalive_timeout 70;"; echo "    tcp_nodelay on;"
    echo "    location ^~ /api/v1/streaming {"
    echo "        proxy_pass http://127.0.0.1:$MSTDN_STREAM_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \$gn_mstdn_conn;"
    echo "        proxy_buffering off;"; echo "        proxy_redirect off;"
    echo "        proxy_read_timeout 3600s;"; echo "        proxy_send_timeout 3600s;"
    echo "    }"
    if [ -n "$sso" ]; then mstdn_nginx_sso_locations; fi
    if mstdn_noreg_on; then mstdn_nginx_noreg_locations; fi
    echo "    location / {"
    echo "        proxy_pass http://127.0.0.1:$MSTDN_WEB_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header Proxy \"\";"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_redirect off;"
    echo "        proxy_read_timeout 120s;"
    echo "    }"
    echo "    location ~ /\\.(?!well-known) { deny all; }"
    echo "}"
}
mstdn_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Datenbank (pg_dump -Fc) + Einstellungen, Medien nur auf Wunsch
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Wiederherstellen: server/ROOTSERVER.md → Mastodon.
if [ -f $MSTDN_CONF ] && [ -f $MSTDN_COMPOSE_DIR/docker-compose.yml ]; then
    { docker compose -p $MSTDN_PROJECT -f $MSTDN_COMPOSE_DIR/docker-compose.yml exec -T db pg_dump -U $MSTDN_DB_USER -Fc $MSTDN_DB_NAME > "\$W/mastodon-datenbank.dump" \\
      && [ -s "\$W/mastodon-datenbank.dump" ] \\
      && tar -czf "\$W/mastodon-einstellungen.tar.gz" -C $CONF_DIR $(basename "$MSTDN_CONF") $(basename "$MSTDN_ENV") $(basename "$MSTDN_DB_ENV") \\
      && { ! grep -q "^MSTDN_MEDIA_BACKUP='1'" $MSTDN_CONF || tar -czf "\$W/mastodon-medien.tar.gz" -C $MSTDN_DATA system; }; } \\
        || { echo "Mastodon-Backup fehlgeschlagen (läuft der Datenbank-Container?)" >&2; MSTDN_BACKUP_FEHLER=1; }
fi
EOF
}
mstdn_pflege_text() {   # tägliche Aufräumarbeit (fremde Medien + Vorschaukarten) – Docs: admin/setup → „Cleaning up“
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh – Mastodon: zwischengespeicherte fremde Medien (> 14 Tage) und Vorschaubilder (> 30 Tage) löschen
set -e
dc="docker compose -p $MSTDN_PROJECT -f $MSTDN_COMPOSE_DIR/docker-compose.yml"
\$dc exec -T web bin/tootctl media remove --days 14
\$dc exec -T web bin/tootctl preview_cards remove --days 30
EOF
}

# ---- Schritte der Einrichtung
mstdn_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    mstdn_pins_ok || die "Mastodon-Abbilder sind nicht fest eingetragen (MSTDN_* oben im Script: Tag + sha256-Digest) – nichts installiert."
    mstdn_host_ok "$MSTDN_HOST" || die "Ungültige Adresse für Mastodon: $MSTDN_HOST (eigene Subdomain, z. B. social.${DOMAIN:-example.org} – nicht die Hauptdomain)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    [ "$HAS_SYSTEMD" = 1 ] || warn "Ohne systemd (Container?) startet Mastodon nicht automatisch – nur zum Testen."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Die offiziellen Mastodon-Abbilder gibt es nur für amd64/arm64." ;; esac
    local mem free; mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MSTDN_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    install -d -m 0755 "$(dirname "$MSTDN_DATA")"
    free=$(df -Pm "$(dirname "$MSTDN_DATA")" 2>/dev/null | awk 'NR==2{print $4}' || echo 0)
    [ "${mem:-0}" -ge 3900 ] || warn "Nur ${mem:-?} MB RAM – Mastodon braucht mit Datenbank und Sidekiq meist ≥ 4 GB (läuft, aber langsam/knapp)."
    [ "${free:-0}" -ge 20480 ] || warn "Nur $(( ${free:-0} / 1024 )) GB frei unter $(dirname "$MSTDN_DATA") – für Medien und Datenbank sind ≥ 20 GB empfohlen."
    return 0
}
mstdn_docker() {   # Docker CE wie beim Gameserver-Panel (gleiche Paketquelle, PEL_DOCKER_MAJOR) + Compose-Plugin
    pel_docker
    if ! docker compose version >/dev/null 2>&1; then
        apt-get install -y -qq docker-compose-plugin >/dev/null 2>&1 || apt-get install -y -qq docker-compose-v2 >/dev/null 2>&1 \
            || die "Docker Compose (Plugin „docker compose“) ließ sich nicht installieren."
    fi
    ok "Docker Compose $(docker compose version --short 2>/dev/null || echo '?')"
}
mstdn_files() {   # Compose-Datei, Datenordner (Medien gehören dem Mastodon-Benutzer im Abbild: UID 991)
    install -d -m 0750 "$MSTDN_COMPOSE_DIR" "$MSTDN_DATA"
    install -d -m 0700 "$MSTDN_DATA/$MSTDN_PG_DIR" "$MSTDN_DATA/redis"
    install -d -m 0755 -o 991 -g 991 "$MSTDN_DATA/system"
    local tmp; tmp=$(mktemp "$MSTDN_COMPOSE_DIR/.compose.XXXXXX")
    mstdn_compose_yml > "$tmp"; chmod 640 "$tmp"; mv "$tmp" "$MSTDN_COMPOSE_DIR/docker-compose.yml"
}
mstdn_images_present() { local p; for p in "$MSTDN_IMAGE" "$MSTDN_STREAMING_IMAGE" "$MSTDN_PG_IMAGE" "$MSTDN_KV_IMAGE"; do docker image inspect "$p" >/dev/null 2>&1 || return 1; done; }
mstdn_has_schema() { mstdn_dc exec -T db psql -U "$MSTDN_DB_USER" -d "$MSTDN_DB_NAME" -tAc "SELECT to_regclass('public.accounts') IS NOT NULL" 2>/dev/null | tr -d '[:space:]'; }
mstdn_db_wait() {
    local i
    for i in $(seq 1 "${MSTDN_WAIT:-60}"); do
        mstdn_dc exec -T db pg_isready -U "$MSTDN_DB_USER" -d "$MSTDN_DB_NAME" >/dev/null 2>&1 && return 0
        sleep 2
    done
    return 1
}
mstdn_run_log() { "$@" >>"$MSTDN_LOG" 2>&1; }   # Ausgaben der Rails-Aufgaben nur ins Protokoll (0600), nicht auf den Bildschirm
mstdn_db() {   # erste Einrichtung: db:setup; Update: Migrationen in der dokumentierten Reihenfolge (vor/nach dem Neustart)
    ( umask 077; : >> "$MSTDN_LOG" ); chmod 600 "$MSTDN_LOG"
    mstdn_run_log mstdn_dc up -d db redis || die "Datenbank/Valkey starten nicht – Protokoll: $MSTDN_LOG"
    mstdn_db_wait || die "PostgreSQL antwortet nicht – Protokoll: ghostnode mastodon logs"
    if [ "$(mstdn_has_schema)" = t ]; then
        mstdn_run_log mstdn_dc run --rm -T -e SKIP_POST_DEPLOYMENT_MIGRATIONS=true web bundle exec rails db:migrate \
            || die "Migration (vor dem Neustart) fehlgeschlagen – Backup liegt in /var/backups/ghostnode. Protokoll: $MSTDN_LOG"
        mstdn_run_log mstdn_dc up -d --remove-orphans || die "Mastodon startet nicht – Protokoll: $MSTDN_LOG"
        mstdn_run_log mstdn_dc run --rm -T web bundle exec rails db:migrate || die "Migration (nach dem Neustart) fehlgeschlagen – Protokoll: $MSTDN_LOG"
        MSTDN_DB_READY=1
        ok "Datenbank migriert (vor und nach dem Neustart)"
    else
        mstdn_run_log mstdn_dc run --rm -T web bundle exec rails db:setup || die "db:setup fehlgeschlagen – Protokoll: $MSTDN_LOG"
        MSTDN_DB_READY=1; MSTDN_REG=zu
        mstdn_run_log mstdn_dc run --rm -T web bin/tootctl settings registrations close || warn "Registrierung nicht geschlossen – bitte: ghostnode mastodon register zu"
        ok "Datenbank eingerichtet (Registrierung: geschlossen)"
    fi
    # 9.6: Abfrage-Statistik für PgHero (Administration → PgHero → Query Stats); harmlos, wenn schon vorhanden
    mstdn_run_log mstdn_dc exec -T db psql -U "$MSTDN_DB_USER" -d "$MSTDN_DB_NAME" -c 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements' \
        && ok "PgHero: Abfrage-Statistik (pg_stat_statements) an" || warn "PgHero-Abfrage-Statistik nicht eingeschaltet (nicht schlimm) – Protokoll: $MSTDN_LOG"
}
mstdn_unit() {
    if [ "$HAS_SYSTEMD" = 1 ]; then
        mstdn_unit_text > "$MSTDN_UNIT_DIR/$MSTDN_UNIT.service"
        systemctl daemon-reload; systemctl enable "$MSTDN_UNIT" >/dev/null 2>&1 || true
        # kein „restart“ (wäre down + up = Ausfall bei jedem nächtlichen Update): starten, falls aus; sonst nur geänderte Container neu erstellen
        if is_active "$MSTDN_UNIT"; then mstdn_run_log mstdn_dc up -d --remove-orphans || die "Mastodon startet nicht – Protokoll: $MSTDN_LOG"
        else systemctl start "$MSTDN_UNIT" || die "Mastodon startet nicht – journalctl -u $MSTDN_UNIT; ghostnode mastodon logs"; fi
    else
        mstdn_run_log mstdn_dc up -d --remove-orphans || die "Mastodon startet nicht – Protokoll: $MSTDN_LOG"
    fi
    mstdn_pflege_text > "$MSTDN_PFLEGE"; chmod 700 "$MSTDN_PFLEGE"
    local run=$MSTDN_PFLEGE; [ -x /usr/local/sbin/ghostnode-run ] && run="/usr/local/sbin/ghostnode-run mastodon-pflege $run"
    printf '# erzeugt von ghostnode-root.sh – Mastodon aufräumen (täglich 05:23)\nSHELL=/bin/sh\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n23 5 * * * root %s >/dev/null 2>&1\n' "$run" > "$MSTDN_CRON_FILE"
    chmod 644 "$MSTDN_CRON_FILE"
    ok "Dienst $MSTDN_UNIT (Docker Compose) + tägliches Aufräumen der Medien (05:23)"
}
mstdn_nginx() {
    local f="$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf" tls=0 bak=""
    [ -s "/etc/letsencrypt/live/$MSTDN_HOST/fullchain.pem" ] && [ -s "/etc/letsencrypt/live/$MSTDN_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 /var/www/letsencrypt
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    mstdn_nginx_conf "$tls" > "$f"
    ln -sf "$f" "$MSTDN_NGINX_DIR/sites-enabled/ghostnode-mastodon.conf"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$MSTDN_NGINX_DIR/sites-enabled/ghostnode-mastodon.conf" "$f"; fi
        die "nginx-Konfiguration für $MSTDN_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    ok "nginx: $MSTDN_HOST → 127.0.0.1:$MSTDN_WEB_PORT / Streaming :$MSTDN_STREAM_PORT$([ "$tls" = 1 ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')"
}
mstdn_cert() {   # eigenes Zertifikat für social.<domain> (Webroot wie beim Panel); Verlängerung lädt nginx über den vorhandenen Deploy-Hook neu
    [ -s "/etc/letsencrypt/live/$MSTDN_HOST/fullchain.pem" ] && return 0
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $MSTDN_HOST – später: $0 mastodon install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $MSTDN_HOST. Später: $0 certs, dann $0 mastodon install"; return 0; }
    if ! dns_ok "$MSTDN_HOST"; then warn "$MSTDN_HOST zeigt (noch) nicht auf diesen Server – DNS-Eintrag (A/AAAA oder Wildcard „*“) prüfen, dann: $0 mastodon install"; return 0; fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$MSTDN_HOST" -d "$MSTDN_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $MSTDN_HOST nicht erhalten – Port 80 offen? Später: $0 mastodon install"; return 0; }
    ok "Zertifikat für $MSTDN_HOST (Verlängerung automatisch)"
}
mstdn_sso() {   # „Mit GhostNode anmelden“ (OIDC der Webseite, Recht social.access) – Mastodons eigene Anmeldung bleibt
    local was=${MSTDN_SSO:-0}
    MSTDN_SSO=0
    if ! want web || [ ! -f "${WEB_DIR:-/nonexistent}/tools/mastodon-oidc.php" ]; then
        warn "Anmeldung mit GhostNode bleibt aus (Webseite nicht auf diesem Server oder zu alt) – Mastodon nutzt eigene Konten."
    elif [ ! -s "/etc/letsencrypt/live/$MSTDN_HOST/fullchain.pem" ]; then
        warn "Anmeldung mit GhostNode erst mit HTTPS für $MSTDN_HOST."
    else
        local rot=() out cid sec
        [ -n "$(mstdn_env_get OIDC_CLIENT_SECRET)" ] || rot=(--rotate)
        if out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mastodon-oidc.php" ensure "--url=https://$MSTDN_HOST" "${rot[@]}" 2>/dev/null); then
            cid=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
            sec=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
        fi
        if [[ "${cid:-}" =~ ^gnc_[0-9a-f]{24}$ ]]; then
            if [ -n "$sec" ]; then mstdn_env_put OIDC_CLIENT_SECRET "$sec" || true; fi
            mstdn_env_put OIDC_CLIENT_ID "$cid" || true
            mstdn_env_put OIDC_ENABLED true || true
            mstdn_env_put OIDC_DISPLAY_NAME GhostNode || true
            mstdn_env_put OIDC_ISSUER "https://$DOMAIN" || true
            mstdn_env_put OIDC_DISCOVERY true || true
            mstdn_env_put OIDC_SCOPE openid,profile,email || true
            mstdn_env_put OIDC_UID_FIELD sub || true
            mstdn_env_put OIDC_REDIRECT_URI "https://$MSTDN_HOST/auth/auth/openid_connect/callback" || true
            mstdn_env_put OIDC_USE_PKCE true || true
            mstdn_env_put OIDC_SECURITY_ASSUME_EMAIL_IS_VERIFIED false || true   # E-Mail bestätigt Mastodon selbst
            mstdn_env_put OMNIAUTH_ONLY false || true
            MSTDN_SSO=1
            ok "„Mit GhostNode anmelden“ in Mastodon (nur Konten mit Recht „social.access“; Passwort-Anmeldung bleibt als Notzugang)"
        else
            warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostNode bleibt aus (Mastodon nutzt eigene Konten)."
        fi
    fi
    if [ "$MSTDN_SSO" = 0 ] && [ "$was" = 1 ]; then mstdn_env_put OIDC_ENABLED false || true; fi
    return 0
}
# Superuser → Mastodon-Rolle „Admin“ (gn-sso): nur Konten mit einer Identity provider=openid_connect, uid = sub (OIDC_UID_FIELD=sub).
# Owner (höhere Rolle) und Konten, die schon Admin waren, bleiben unberührt; entzogen wird nur, was hier vergeben wurde (alte Rolle wieder).
MSTDN_ADMIN_SYNC_RB='want = ENV["GN_SUBS"].to_s.split(",").grep(/\A\d{1,12}\z/)
prev = (JSON.parse(ENV["GN_PREV"].to_s) rescue {}); prev = {} unless prev.is_a?(Hash)
admin = UserRole.find_by(name: "Admin")
if admin.nil? then puts "GNSYNC-FEHLER=keine Rolle Admin"; exit 1 end
managed = {}; granted = []; revoked = []; admins = []
want.each do |sub|
  u = Identity.find_by(provider: "openid_connect", uid: sub)&.user
  next if u.nil?
  k = u.id.to_s
  if u.role_id == admin.id
    managed[k] = prev[k] if prev.key?(k)
    admins << sub
    next
  end
  if u.role.position > admin.position then admins << sub; next end
  begin
    old = prev.key?(k) ? prev[k] : (u.role_id || 0)
    u.update!(role_id: admin.id)
    managed[k] = old; granted << sub; admins << sub
  rescue => e
    puts "GNSYNC-FEHLER=#{k} #{e.class}"
  end
end
prev.each do |k, old|
  next if managed.key?(k)
  u = User.find_by(id: k.to_i)
  next if u.nil? || u.role_id != admin.id
  begin
    u.update!(role_id: old.to_i > 0 ? old.to_i : nil)
    revoked << Identity.find_by(user_id: u.id, provider: "openid_connect")&.uid.to_s
  rescue => e
    managed[k] = old; puts "GNSYNC-FEHLER=#{k} #{e.class}"
  end
end
puts "GNSYNC=" + JSON.generate({managed: managed, granted: granted, revoked: revoked, admins: admins})'
mstdn_admin_sync() {   # → 0 abgeglichen/nichts zu tun, 1 Fehler
    mstdn_installed || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    sso_web_ok || return 0
    local subs prev out res
    subs=$(sso_subs mastodon) || { warn "Mastodon-Admin für Superuser: Webseite nicht erreichbar – übersprungen."; return 1; }
    prev=$(sso_state_get mastodon '{"managed":{},"granted":[],"revoked":[],"admins":[]}')
    out=$(mstdn_rails_in -e "GN_SUBS=$subs" -e "GN_PREV=$(sso_json "$prev" managed)" web bin/rails runner "$MSTDN_ADMIN_SYNC_RB" </dev/null 2>>"$MSTDN_LOG") || true
    res=$(sso_result "$out")
    sso_valid "$res" || { warn "Mastodon-Admin für Superuser: Abgleich fehlgeschlagen – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1; }
    sso_state_put mastodon "$res"
    printf '%s' "$res" | sso_web_tool log --dienst=mastodon >/dev/null 2>&1 || true
    mstdn_state
    ok "Mastodon-Admin für Superuser: $(sso_json "$res" '#admins') Admin(s) über GhostNode · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
}
# Eigenes (z. B. mit Passwort angelegtes Owner-)Konto mit dem GhostNode-Konto verknüpfen: Identity provider=openid_connect, uid=sub.
# Nur, wenn die E-Mail beider Konten gleich ist – sonst nur im Terminal nach ausdrücklicher Bestätigung. Nie ein fremdes sub übernehmen.
MSTDN_LINK_RB='u = Account.find_local(ENV["GN_ACCT"].to_s)&.user
if u.nil? then puts "GNLINK=nouser"; exit end
sub = ENV["GN_SUB"].to_s
if ENV["GN_STEP"] == "check"
  puts "GNLINK=mail:" + (u.email.to_s.casecmp?(ENV["GN_MAIL"].to_s) ? "gleich" : "anders"); exit
end
other = Identity.find_by(provider: "openid_connect", uid: sub)
if other && other.user_id != u.id then puts "GNLINK=taken"; exit end
if Identity.where(user_id: u.id, provider: "openid_connect").where.not(uid: sub).exists? then puts "GNLINK=other"; exit end
if other then puts "GNLINK=same" else Identity.create!(provider: "openid_connect", uid: sub, user: u); puts "GNLINK=ok" end'
mstdn_sso_link() {   # mstdn_sso_link @konto WEBSEITEN-NAME
    local acct=${1#@} web=${2#@} info sub mail out a
    [[ "$acct" =~ ^[A-Za-z0-9_]{1,30}$ ]] && [[ "$web" =~ ^[A-Za-z0-9_.@\ -]{2,60}$ ]] || die "Aufruf: ghostnode mastodon sso verknuepfen @mastodon-konto WEBSEITEN-NAME"
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet."
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || die "„Mit GhostNode anmelden“ ist in Mastodon nicht eingerichtet – zuerst: ghostnode mastodon update"
    sso_web_ok || die "Webseite nicht auf diesem Server – verknüpfen geht nur hier."
    info=$(sso_web_tool user "$web" 2>/dev/null) || die "Kein aktives Webseiten-Konto „$web“."
    sub=$(sso_json "$info" sub | tr -d '"'); mail=$(sso_json "$info" email | tr -d '"')
    [[ "$sub" =~ ^[0-9]{1,12}$ ]] || die "Webseite: unerwartete Antwort."
    out=$(mstdn_rails_in -e "GN_ACCT=$acct" -e GN_STEP=check -e "GN_MAIL=$mail" web bin/rails runner "$MSTDN_LINK_RB" </dev/null 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNLINK=nouser*) die "Kein lokales Mastodon-Konto @$acct." ;;
        *GNLINK=mail:gleich*) ;;
        *GNLINK=mail:anders*)
            [ -t 0 ] || die "E-Mail von @$acct und vom Webseiten-Konto „$web“ sind verschieden – verknüpfen nur im Terminal mit Bestätigung."
            read -r -p "  E-Mail-Adressen sind verschieden. @$acct trotzdem mit dem Webseiten-Konto „$web“ (#$sub) verknüpfen? Tippe VERKNUEPFEN: " a
            [ "$a" = VERKNUEPFEN ] || die "Abgebrochen." ;;
        *) die "Mastodon antwortet nicht – läuft es? (ghostnode mastodon status)" ;;
    esac
    out=$(mstdn_rails_in -e "GN_ACCT=$acct" -e "GN_SUB=$sub" web bin/rails runner "$MSTDN_LINK_RB" </dev/null 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNLINK=ok*) ok "@$acct ist mit dem GhostNode-Konto „$web“ verknüpft – „Mit GhostNode anmelden“ landet jetzt in diesem Konto (Passwort bleibt als Notzugang)." ;;
        *GNLINK=same*) ok "@$acct war schon mit „$web“ verknüpft." ;;
        *GNLINK=taken*) die "Das GhostNode-Konto „$web“ gehört in Mastodon schon zu einem anderen Konto – dort zuerst trennen (Mastodon → Einstellungen)." ;;
        *GNLINK=other*) die "@$acct ist schon mit einem anderen GhostNode-Konto verknüpft." ;;
        *) die "Verknüpfen fehlgeschlagen – Protokoll: $MSTDN_LOG" ;;
    esac
    mstdn_admin_sync || true
}
mstdn_sso_cmd() {   # ghostnode mastodon sso [an|aus|status|verknuepfen @konto NAME]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-status}" in
        status) echo "Anmeldung in Mastodon: $(mstdn_sso_auto_on && echo 'nur GhostNode (automatisch) – Notzugang https://'"$MSTDN_HOST"'/auth/sign_in?lokal=1' || { [ "${MSTDN_SSO:-0}" = 1 ] && echo 'GhostNode + eigene (Knopf auf der Anmeldeseite)' || echo 'nur eigene Konten (GhostNode nicht eingerichtet)'; })"
            if declare -F sso_json >/dev/null; then echo "  Superuser = Mastodon-Admin (über GhostNode-Anmeldung): $(sso_json "$(sso_state_get mastodon '{}')" '#admins') verknüpft · eigenes Konto verknüpfen: ghostnode mastodon sso verknuepfen @konto NAME"; fi ;;
        an|aus)
            [ "$1" = an ] && [ "${MSTDN_SSO:-0}" != 1 ] && die "„Mit GhostNode anmelden“ ist in Mastodon nicht eingerichtet – zuerst: ghostnode mastodon update"
            MSTDN_SSO_AUTO=$([ "$1" = an ] && echo 1 || echo 0); mstdn_save; mstdn_nginx; mstdn_state
            if [ "$1" = an ] && ! mstdn_nginx_sub_ok; then warn "nginx ohne Modul „sub“ – automatische Anmeldung nicht möglich, GhostNode-Knopf bleibt."; fi
            ok "Mastodon-Anmeldung: $([ "$1" = an ] && echo 'nur GhostNode (automatisch) · Notzugang /auth/sign_in?lokal=1' || echo 'GhostNode + eigene (normale Anmeldeseite)')" ;;
        verknuepfen|verknüpfen|link) mstdn_sso_link "${2:-}" "${3:-}" ;;
        *) die "Aufruf: ghostnode mastodon sso [an|aus|status|verknuepfen @konto WEBSEITEN-NAME]" ;;
    esac
}
mstdn_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    mstdn_backup_hook_text > "$CONF_DIR/backup.d/mastodon.sh"; chmod 640 "$CONF_DIR/backup.d/mastodon.sh"
    if [ -f "$MSTDN_BACKUP_BIN" ] && ! grep -q 'backup.d' "$MSTDN_BACKUP_BIN"; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Mastodon-Datenbank (pg_dump) + Schlüssel$([ "$MSTDN_MEDIA_BACKUP" = 1 ] && echo ' + Medien' || echo ' (Medien nicht – MSTDN_MEDIA_BACKUP=1 in mastodon.conf)')"
}
mstdn_state() {   # Status für Admin → Server (der Agent ergänzt die laufenden Container)
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$MSTDN_STATE")" 2>/dev/null || true
    local admins='[]'
    if declare -F sso_json >/dev/null; then admins=$(sso_json "$(sso_state_get mastodon '{}')" admins); [[ "$admins" =~ ^\[(\"[0-9]{1,12}\"(,\"[0-9]{1,12}\")*)?\]$ ]] || admins='[]'; fi
    printf '{"installed":true,"url":"https://%s","domain":"%s","version":"%s","registrations":"%s","sso":%s,"sso_auto":%s,"admin_subs":%s,"media_backup":%s,"updated":%s}\n' \
        "$MSTDN_HOST" "$MSTDN_HOST" "${MSTDN_INSTALLED:-?}" "$MSTDN_REG" "$([ "$MSTDN_SSO" = 1 ] && echo true || echo false)" \
        "$(mstdn_sso_auto_on && mstdn_nginx_sub_ok && echo true || echo false)" "$admins" "$([ "$MSTDN_MEDIA_BACKUP" = 1 ] && echo true || echo false)" "$(date +%s)" > "$MSTDN_STATE.tmp"
    chown root:"$APP_USER" "$MSTDN_STATE.tmp" 2>/dev/null || true; chmod 640 "$MSTDN_STATE.tmp"; mv "$MSTDN_STATE.tmp" "$MSTDN_STATE"
}
mstdn_check() {
    mstdn_load
    if [ "$HAS_SYSTEMD" = 1 ]; then is_active "$MSTDN_UNIT" && ok "Mastodon-Dienst läuft" || fail "Mastodon-Dienst läuft nicht (journalctl -u $MSTDN_UNIT)"; fi
    local s run; run=$(mstdn_dc ps --status running --services 2>/dev/null || true)
    for s in db redis web streaming sidekiq; do grep -qx "$s" <<<"$run" || fail "Mastodon-Container „$s“ läuft nicht (ghostnode mastodon logs)"; done
    if [ -s "/etc/letsencrypt/live/$MSTDN_HOST/fullchain.pem" ]; then
        local c i
        for i in $(seq 1 18); do   # 9.5.3: Web (Puma) braucht nach dem Start bis ~1,5 min – solange gibt nginx 502
            c=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code}' --resolve "$MSTDN_HOST:443:127.0.0.1" "https://$MSTDN_HOST/health" 2>/dev/null) || true
            [ "${c:-000}" = 200 ] && break
            [ "${c:-000}" = 502 ] || [ "${c:-000}" = 000 ] || break
            sleep 5
        done
        if [ "${c:-000}" = 200 ]; then ok "https://$MSTDN_HOST/health → 200"
        else
            fail "Mastodon antwortet mit ${c:-000} – letzte Zeilen von „web“ (ganz: ghostnode mastodon logs):"
            mstdn_dc logs --no-color --tail 12 web 2>&1 | cut -c1-220 | sed -E 's/(pass(word)?|secret|token|key)([=:] *)[^ ,;]{6,}/\1\3•••/Ig; s/^/    /' || true
        fi
    else warn "Mastodon noch ohne HTTPS ($MSTDN_HOST)"; fi
    return 0
}

mstdn_install() {   # einrichten oder (wenn schon da) auf die festen Abbilder bringen
    mstdn_load
    local fresh=0; mstdn_installed || fresh=1
    if [ "$fresh" = 1 ] && [ -z "${MSTDN_HOST_SET:-}" ]; then   # Vorgabe: früherer Name (Daten nach „remove“ behalten) oder social.<domain>
        local def; def=$(mstdn_env_get LOCAL_DOMAIN); def=${def:-social.$DOMAIN}
        MSTDN_HOST=""; ask MSTDN_HOST "Adresse für Mastodon (eigene Subdomain)" "$def"
    fi
    mstdn_preflight
    step "Mastodon $MSTDN_VERSION – $MSTDN_HOST"
    if [ "$fresh" = 0 ] && [ "${MSTDN_INSTALLED:-}" != "$MSTDN_VERSION" ] && [ -x "$MSTDN_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MSTDN_BACKUP_BIN" || brc=$?
        case $brc in
            0) ok "Backup vor dem Mastodon-Update" ;;
            3) warn "Backup gespeichert – nur der Spiegel in die alte MySQL ist fehlgeschlagen. Mastodon-Update läuft weiter." ;;
            *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2
               die "Backup fehlgeschlagen (Code $brc, Grund oben) – Mastodon-Update abgebrochen (nichts verändert)." ;;
        esac
    fi
    mstdn_docker
    mstdn_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode mastodon install“ setzt fort)
    mstdn_env_ensure || true
    pf_mastodon_prepare || true   # 9.6: internes Postfach – Mails über das lokale Postfix (nur wenn eingerichtet; eigene SMTP-Werte bleiben)
    mstdn_files
    if ! mstdn_images_present; then
        mstdn_run_log mstdn_dc pull -q || die "Abbilder nicht ladbar (ghcr.io / Docker Hub erreichbar?) – Protokoll: $MSTDN_LOG"
        ok "Abbilder geladen (Tag + Digest geprüft): Mastodon $MSTDN_VERSION, PostgreSQL, Valkey"
    fi
    mstdn_env_tool_secrets
    mstdn_nginx; mstdn_cert; mstdn_nginx
    mstdn_sso
    mstdn_nginx   # GhostNode-Anmeldung als Standard (nur mit eingerichtetem SSO + MSTDN_SSO_AUTO=1)
    if [ "${MSTDN_INSTALLED:-}" != "$MSTDN_VERSION" ] || [ "${MSTDN_DB_READY:-0}" != 1 ]; then mstdn_db; fi
    MSTDN_INSTALLED=$MSTDN_VERSION; mstdn_save
    mstdn_unit
    if [ "$MSTDN_THEME" = 1 ]; then mstdn_theme_apply an || true; fi   # GhostNode-Look; ein Fehler hält das Update nie auf
    if [ "$MSTDN_THEME" = 1 ] && [ "${MSTDN_MASCOT:-fuchs}" != aus ]; then mstdn_mascot_apply "${MSTDN_MASCOT:-fuchs}" 0 || true; fi   # nur, wenn noch keins gesetzt ist
    mstdn_backup_hook
    mstdn_state
    if declare -F mstdn_admin_sync >/dev/null && declare -F sso_web_ok >/dev/null; then mstdn_admin_sync || true; fi   # Superuser → Mastodon-Admin
    if declare -F avs_sync >/dev/null; then avs_sync full || true; fi   # 9.6: Profilbilder → Mastodon (Block „gn-avatar“, GhostNode ist die einzige Quelle)
    mstdn_roles_sync full || true   # 9.6: Moderator/Admin/Owner aus der Webseite
    mstdn_iftas_sync auto || true   # 9.6: IFTAS-Sperrliste (an, solange in der Zentrale nicht ausgeschaltet)
    mstdn_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Mastodon:${c_0} https://$MSTDN_HOST   (Registrierung ist geschlossen)"
        echo "   1. Eigenes Admin-Konto: ghostnode mastodon admin @name DEINE-E-MAIL – das Passwort steht danach in $MSTDN_ADMIN_FILE."
        echo "   2. Webseite → Admin → Rollen: Recht „social.access“ an Rollen geben, die sich mit GhostNode anmelden dürfen."
        echo "   3. Registrierung: ghostnode mastodon register zu|antrag|offen  (Mailversand nötig – SMTP_* in $MSTDN_ENV)."
    fi
}
mstdn_register() {
    local w; w=$(mstdn_reg_arg "${1:-}") || die "Aufruf: ghostnode mastodon register offen|antrag|zu"
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    mstdn_tootctl settings registrations "$w" >/dev/null 2>&1 || die "Einstellung nicht übernommen – läuft Mastodon? (ghostnode mastodon status)"
    MSTDN_REG=$(mstdn_reg_name "$w"); mstdn_save; mstdn_state
    ok "Registrierung: $MSTDN_REG"
}
mstdn_tootctl() {   # läuft „web“, dann im laufenden Container, sonst in einem Wegwerf-Container
    if mstdn_dc ps --status running --services 2>/dev/null | grep -qx web; then mstdn_dc exec -T web bin/tootctl "$@"
    else mstdn_dc run --rm -T web bin/tootctl "$@"; fi
}
# GhostNode-Look: server/themes/mastodon-ghostnode.css als markierter Abschnitt in der Einstellung custom_css (Admin → Darstellung → Eigenes CSS).
# Das CSS geht über stdin in den Container (nie über die Befehlszeile); eigenes CSS des Admins außerhalb des Abschnitts bleibt.
# Eine Einstellung „dunkles Thema als Standard“ gibt es in Mastodon 4.7 nicht (Farbschema ist je Konto: auto/hell/dunkel) –
# das CSS färbt deshalb beide Schemata (dunkel = GhostNode, hell = GhostNode „Schnee“).
mstdn_theme_css() { echo "${MSTDN_THEME_CSS:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes/mastodon-ghostnode.css}"; }
MSTDN_THEME_RB='b = "/* >>> ghostnode-theme */"; e = "/* <<< ghostnode-theme */"; on = ENV["GN_MODE"] == "an"
css = on ? $stdin.read.to_s.dup.force_encoding("UTF-8").strip : ""
abort "GNCSS=leer" if on && css.empty?
old = Setting.custom_css.to_s.dup.force_encoding("UTF-8")
rest = old.gsub(/#{Regexp.escape(b)}.*?#{Regexp.escape(e)}/m, "").strip
neu = [rest, (on ? b + "\n" + css + "\n" + e : "")].reject(&:empty?).join("\n\n")
neu += "\n" unless neu.empty?
if neu == old then puts "GNCSS=same"
else Setting.custom_css = (neu.empty? ? nil : neu); Rails.cache.delete(:setting_digest_custom_css); puts "GNCSS=changed" end
st = Setting.site_title.to_s.strip   # Servername nur ändern, solange er noch die Vorgabe ist – ein eigener Name des Admins bleibt
if on && (st.empty? || st.casecmp?("mastodon")) then Setting.site_title = "GhostNode Sozial"; puts "GNTITLE=changed" end'
mstdn_rails_in() {   # mstdn_rails_in ARGS… – im laufenden „web“-Container (sonst Wegwerf-Container); stdin wird durchgereicht
    if mstdn_dc ps --status running --services </dev/null 2>/dev/null | grep -qx web; then mstdn_dc exec -T "$@"
    else mstdn_dc run --rm -T "$@"; fi
}
mstdn_theme_apply() {   # mstdn_theme_apply an|aus → 0 gesetzt/unverändert, 1 Fehler (Mastodon bleibt, wie es war)
    local mode=$1 css out src=/dev/null
    if [ "$mode" = an ]; then
        css=$(mstdn_theme_css)
        [ -s "$css" ] || { warn "GhostNode-Look für Mastodon fehlt ($css) – übersprungen."; return 1; }
        src=$css
    fi
    out=$(mstdn_rails_in -e "GN_MODE=$mode" web bin/rails runner "$MSTDN_THEME_RB" < "$src" 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNCSS=changed*) ok "Mastodon: GhostNode-Look $([ "$mode" = an ] && echo eingeschaltet/aktualisiert || echo ausgeschaltet)" ;;
        *GNCSS=same*) ok "Mastodon: GhostNode-Look $([ "$mode" = an ] && echo aktuell || echo 'ist aus')" ;;
        *) warn "Mastodon: GhostNode-Look nicht $([ "$mode" = an ] && echo gesetzt || echo entfernt) – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1 ;;
    esac
}
# Maskottchen (Einstellung „Eigenes Maskottchen“ = SiteUpload var „mascot“, gelesen in Mastodon v4.7.6 app/models/site_upload.rb):
# eigene Zeichnungen server/themes/mastodon-maskottchen{-fuchs,}.png. Bei install/update nur setzen, wenn noch keins da ist –
# ein selbst hochgeladenes bleibt; „ghostnode mastodon maskottchen fuchs|geist|aus“ setzt/entfernt ausdrücklich.
mstdn_mascot_png() { local d; d=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes; case "$1" in geist) echo "${MSTDN_MASCOT_DIR:-$d}/mastodon-maskottchen.png" ;; *) echo "${MSTDN_MASCOT_DIR:-$d}/mastodon-maskottchen-fuchs.png" ;; esac; }
MSTDN_MASCOT_RB='kind = ENV["GN_MASCOT"].to_s; force = ENV["GN_FORCE"] == "1"
u = SiteUpload.find_by(var: "mascot")
if kind == "aus"
  if u then u.destroy!; puts "GNMASCOT=removed" else puts "GNMASCOT=same" end
else
  data = $stdin.binmode.read.to_s
  abort "GNMASCOT=leer" if data.bytesize < 100 || data.byteslice(0, 8) != "\x89PNG\r\n\x1A\n".b
  if u && u.file.present? && !force then puts "GNMASCOT=kept"
  else
    require "tempfile"
    t = Tempfile.new(["ghostnode-maskottchen", ".png"]); t.binmode; t.write(data); t.flush; t.rewind
    u ||= SiteUpload.new(var: "mascot"); u.file = t; u.save!; t.close!
    puts "GNMASCOT=changed"
  end
end'
mstdn_mascot_apply() {   # mstdn_mascot_apply fuchs|geist|aus [force] → 0 ok, 1 Fehler (nie fatal)
    local kind=$1 force=${2:-0} png src=/dev/null out
    if [ "$kind" != aus ]; then png=$(mstdn_mascot_png "$kind"); [ -s "$png" ] || { warn "Mastodon-Maskottchen fehlt ($png) – übersprungen."; return 1; }; src=$png; fi
    out=$(mstdn_rails_in -e "GN_MASCOT=$kind" -e "GN_FORCE=$force" web bin/rails runner "$MSTDN_MASCOT_RB" < "$src" 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNMASCOT=changed*) ok "Mastodon: Maskottchen „$([ "$kind" = geist ] && echo Geistling || echo Geisterfuchs)“ gesetzt" ;;
        *GNMASCOT=kept*) ok "Mastodon: eigenes Maskottchen bleibt (ändern: ghostnode mastodon maskottchen fuchs|geist|aus)" ;;
        *GNMASCOT=removed*) ok "Mastodon: Maskottchen entfernt (Mastodon-Standard)" ;;
        *GNMASCOT=same*) ok "Mastodon: kein Maskottchen gesetzt" ;;
        *) warn "Mastodon: Maskottchen nicht gesetzt – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1 ;;
    esac
}
mstdn_mascot_cmd() {   # ghostnode mastodon maskottchen [fuchs|geist|aus]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-}" in
        '') echo "Maskottchen bei install/update: ${MSTDN_MASCOT:-fuchs}  (ändern: ghostnode mastodon maskottchen fuchs|geist|aus)" ;;
        fuchs|geist|aus) mstdn_mascot_apply "$1" 1 || exit 1; MSTDN_MASCOT=$1; mstdn_save ;;
        *) die "Aufruf: ghostnode mastodon maskottchen [fuchs|geist|aus]" ;;
    esac
}
mstdn_theme_cmd() {   # ghostnode mastodon theme [an|aus]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-}" in
        '') echo "GhostNode-Look in Mastodon: $([ "$MSTDN_THEME" = 1 ] && echo an || echo aus)  (ändern: ghostnode mastodon theme an|aus)" ;;
        an|aus) mstdn_theme_apply "$1" || exit 1
            MSTDN_THEME=$([ "$1" = an ] && echo 1 || echo 0); mstdn_save ;;
        *) die "Aufruf: ghostnode mastodon theme [an|aus]" ;;
    esac
}
mstdn_admin() {   # mstdn_admin @name E-MAIL – Besitzer-Konto; Passwort nur in $MSTDN_ADMIN_FILE (0600)
    local name=${1:-} mail=${2:-} out pw
    name=${name#@}
    [[ "$name" =~ ^[A-Za-z0-9_]{1,30}$ ]] || die "Aufruf: ghostnode mastodon admin @name E-MAIL (Name: Buchstaben, Ziffern, _ – höchstens 30 Zeichen)"
    [[ "$mail" =~ ^[^[:space:]@\'\"]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] && [ "${#mail}" -le 200 ] || die "Aufruf: ghostnode mastodon admin @name E-MAIL (gültige E-Mail-Adresse)"
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    out=$(mstdn_tootctl accounts create "$name" --email "$mail" --confirmed --approve --role Owner 2>&1) || true
    pw=$(printf '%s\n' "$out" | sed -n 's/^New password: \([A-Za-z0-9]\{16,\}\)[[:space:]]*$/\1/p' | head -1)
    if [ -z "$pw" ]; then
        if grep -qi 'in use\|taken' <<<"$out"; then die "Der Name @$name ist schon vergeben."; fi
        die "Konto nicht angelegt – läuft Mastodon? E-Mail gültig? (ghostnode mastodon logs)"
    fi
    ( umask 077; printf '%s\n' "# Mastodon – Besitzer-Konto ($(date '+%d.%m.%Y %H:%M')). Nur für root. Nach der ersten Anmeldung Passwort ändern," \
        "# Zwei-Faktor einschalten und diese Datei löschen." "Adresse:  https://$MSTDN_HOST" "Konto:    @$name" "E-Mail:   $mail" "Passwort: $pw" > "$MSTDN_ADMIN_FILE" )
    chmod 600 "$MSTDN_ADMIN_FILE"
    ok "Konto @$name (Rolle Owner) angelegt – Zugang steht in $MSTDN_ADMIN_FILE (nur root). Passwort bei der ersten Anmeldung ändern."
}
mstdn_remove() {   # Dienst, Container, nginx weg – Daten + Schlüssel bleiben (außer mit --daten-loeschen nach zwei Bestätigungen und Backup)
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet."
    mstdn_load
    local wipe=0 a; [ "${MSTDN_WIPE:-0}" = 1 ] && wipe=1
    if [ "$wipe" = 1 ]; then
        [ -t 0 ] || die "Daten löschen geht nur im Terminal (zwei Bestätigungen) – --yes reicht dafür nicht."
        read -r -p "  ALLE Mastodon-Daten (Beiträge, Konten, Medien, Schlüssel) endgültig löschen? Tippe LÖSCHEN: " a; [ "$a" = LÖSCHEN ] || die "Abgebrochen."
        read -r -p "  Zur Sicherheit: tippe die Adresse ($MSTDN_HOST): " a; [ "$a" = "$MSTDN_HOST" ] || die "Abgebrochen."
    elif [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        read -r -p "  Mastodon abschalten und entfernen? Daten und Schlüssel bleiben. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Mastodon entfernen"
    if [ -x "$MSTDN_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MSTDN_BACKUP_BIN" || brc=$?
        if [ "$brc" = 0 ] || [ "$brc" = 3 ]; then ok "Backup vorher (/var/backups/ghostnode)"
        elif [ "$wipe" = 1 ]; then die "Backup fehlgeschlagen – Daten werden NICHT gelöscht."
        else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi
    elif [ "$wipe" = 1 ]; then die "Kein Backup möglich (ghostnode-backup fehlt) – Daten werden NICHT gelöscht."; fi
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$MSTDN_UNIT" >/dev/null 2>&1 || true; rm -f "$MSTDN_UNIT_DIR/$MSTDN_UNIT.service"; systemctl daemon-reload; fi
    [ -f "$MSTDN_COMPOSE_DIR/docker-compose.yml" ] && { mstdn_dc down --remove-orphans >/dev/null 2>&1 || warn "Container nicht sauber gestoppt – docker ps prüfen."; }
    rm -f "$MSTDN_CRON_FILE" "$MSTDN_PFLEGE" "$MSTDN_NGINX_DIR/sites-enabled/ghostnode-mastodon.conf" "$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    if want web && [ -f "${WEB_DIR:-/nonexistent}/tools/mastodon-oidc.php" ]; then (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mastodon-oidc.php" remove >/dev/null 2>&1) && ok "OIDC-App auf der Webseite entfernt"; fi
    rm -f "$MSTDN_STATE" "$CONF_DIR/backup.d/mastodon.sh"
    rm -rf "$MSTDN_COMPOSE_DIR"
    if [ "$wipe" = 1 ]; then
        rm -rf "$MSTDN_DATA"; rm -f "$MSTDN_ENV" "$MSTDN_DB_ENV" "$MSTDN_ADMIN_FILE" "$MSTDN_CONF"
        ok "Mastodon und alle Daten gelöscht (Backup: /var/backups/ghostnode). Zertifikat bleibt: certbot delete --cert-name $MSTDN_HOST"
    else
        mv "$MSTDN_CONF" "$MSTDN_CONF.entfernt"
        ok "Entfernt. Behalten: Daten $MSTDN_DATA, Schlüssel $MSTDN_ENV (+ mastodon-db.env), Docker, Zertifikat $MSTDN_HOST."
        echo "  Wieder einschalten: ghostnode mastodon install (nutzt Daten und Schlüssel weiter).  Ganz löschen: ghostnode mastodon remove --daten-loeschen"
    fi
}
mstdn_status() {
    if ! mstdn_installed; then echo "Mastodon: nicht eingerichtet – ghostnode mastodon install (optional, eigene Subdomain social.<domain>)"; return 0; fi
    mstdn_load
    echo "${c_b}Mastodon${c_0}  https://$MSTDN_HOST"
    echo "  Version:      ${MSTDN_INSTALLED:-?} (fest: $MSTDN_VERSION) · PostgreSQL ${MSTDN_PG_IMAGE##*:} · Valkey ${MSTDN_KV_IMAGE##*:}" | sed -E 's/@sha256:[0-9a-f]{64}//g'
    echo "  Registrierung: $MSTDN_REG · Anmeldung: $(mstdn_sso_auto_on && echo 'nur GhostNode (automatisch, Recht social.access) · Notzugang /auth/sign_in?lokal=1' || { [ "$MSTDN_SSO" = 1 ] && echo 'eigene Konten + mit GhostNode (Recht social.access)' || echo 'nur eigene Konten'; })"
    echo "  Backup:       Datenbank + Schlüssel täglich$([ "$MSTDN_MEDIA_BACKUP" = 1 ] && echo ' + Medien' || echo ' (ohne Medien)')"
    echo "  Aussehen:     GhostNode-Look $([ "$MSTDN_THEME" = 1 ] && echo an || echo aus) (ghostnode mastodon theme an|aus)"
    local run s; run=$(mstdn_dc ps --status running --services 2>/dev/null || true)
    for s in db redis web streaming sidekiq; do printf '  %-14s %s\n' "$s" "$(grep -qx "$s" <<<"$run" && echo läuft || echo aus)"; done
}
# ---------------------------------------------------------------- 9.6: Rollen, Altersfrage-Schutz, IFTAS-Sperrliste, Sperr-Hooks
# Eigene Umsetzung. Gelesen (nur zur Orientierung): docs.joinmastodon.org (admin/roles, admin/moderation, admin/tootctl) und
# github.com/mastodon/mastodon v4.7.6 (app/models/user_role.rb – Positionen Moderator 10 / Admin 100 / Owner 1000, domain_block.rb,
# app/services/unblock_domain_service.rb, app/models/account.rb suspend!/unsuspend!, app/workers/domain_block_worker.rb).
# IFTAS „Do Not Interact“-Liste (DNI): https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv (Mastodon-Importformat),
# Quelle von IFTAS (iftas.org), Abruf automatisch alle 24 h; Stand der Dokumentation 2026-12-04. Lizenz/Nutzungsbedingungen der Liste sind
# NICHT geklärt (offen, siehe server/ROOTSERVER.md) – deshalb nur Domain + Wirkung, kein Weiterverteilen, in der Zentrale abschaltbar.
MSTDN_ROLES_STATE=$CONF_DIR/mastodon-roles.json       # 0600 root: Hash, letzter voller Lauf, {Mastodon-Nutzer: vorherige Rolle} der selbst vergebenen Rollen
MSTDN_IFTAS_STATE=$CONF_DIR/mastodon-iftas.json       # 0600 root: von IFTAS verwaltete Domains {domain: Fingerabdruck}, adopted, last
MSTDN_SUSP_STATE=$CONF_DIR/mastodon-suspend.json      # 0600 root: von mstdn_account_suspend gesperrte Konten {sub: {since, delete_after, started}}
MSTDN_IFTAS_LOG=/var/log/ghostnode-mastodon-iftas.log
MSTDN_IFTAS_URL_DEFAULT=https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv
MSTDN_IFTAS_MAX_BYTES=5242880                          # Datei höchstens 5 MB
MSTDN_IFTAS_MAX_ROWS=20000                             # höchstens so viele Einträge (sonst Abbruch, nichts geändert)
MSTDN_IFTAS_MAX_NEW=500                                # höchstens so viele neue Sperren je Lauf (Rest beim nächsten)
MSTDN_IFTAS_EVERY=86400
MSTDN_ROLES_FULL_EVERY=300                             # auch ohne Änderung auf der Webseite alle 5 Minuten (neue Mastodon-Konten über die Anmeldung)
mstdn_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mastodon-roles.php" "$@"); }
mstdn_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/mastodon-roles.php" ]; }
mstdn_st_get() { if [ -s "$1" ]; then cat "$1"; else echo "$2"; fi; }
mstdn_st_put() { ( umask 077; printf '%s\n' "$2" > "$1.tmp" ); chmod 600 "$1.tmp"; chown root:root "$1.tmp" 2>/dev/null || true; mv -f "$1.tmp" "$1"; }
mstdn_iftas_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$MSTDN_IFTAS_LOG" 2>/dev/null || true; }
mstdn_web_log() {   # mstdn_web_log AKTION TEXT → Protokoll der Webseite (Admin → Protokoll); Fehler egal
    mstdn_web_ok || return 0
    python3 -I -c 'import sys,json; print(json.dumps({"events":[{"a":sys.argv[1],"d":sys.argv[2][:300]}]}))' "$1" "$2" | mstdn_web_tool log >/dev/null 2>&1 || true
}
# Python-Helfer (streng prüfen; große Werte nur über Dateien)
#   rplan             stdin = Export der Webseite → geprüft {"map":{…},"roles":{sub:name}} (Exit 1 = ungültig)
#   rvalid W          Ergebnis des Ruby-Laufs gültig? (managed/granted/revoked)
#   rstate H N M      neuer Zustand {hash, full, managed}
#   get J K · hash F  Wert aus JSON · SHA-256 einer Datei
#   ifcsv F OWN       IFTAS-CSV (Mastodon-Importformat) → [{d,s,m,r,o,c}] sortiert; Exit 1 bei Header-/Größenfehler; stderr: Zahl ungültiger Zeilen
#   ifplan L C S N    Plan: Liste, aktuelle Sperren, Zustand, höchstens N neue
#   ifstate P R NOW   neuer Zustand nach dem Anwenden (nur, was gelungen ist)
#   susp… / due       Zustand der Sperr-Hooks
MSTDN_PY='import sys, json, re, hashlib, csv, io
NAME = re.compile(r"[A-Za-z0-9 _-]{1,40}"); SUB = re.compile(r"[0-9]{1,12}")
DOM = re.compile(r"[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+")
SEV = ("silence", "suspend", "noop")
def load(p):
    with open(p, encoding="utf-8") as f: return json.load(f)
def fp(e): return "%s|%d|%d|%d" % (e["s"], e["m"], e["r"], e["o"])
def boo(v): return 1 if str(v).strip().lower() in ("true", "1", "yes", "ja") else 0
c = sys.argv[1]; a = sys.argv[2:]
try:
    if c == "rplan":
        d = json.load(sys.stdin)
        m = d.get("map"); r = d.get("roles")
        if d.get("v") != 1 or not isinstance(m, dict) or not isinstance(r, dict) or set(m) != {"moderator", "admin", "owner"}: raise ValueError("Export")
        if not all(isinstance(v, str) and NAME.fullmatch(v) for v in m.values()) or len(set(m.values())) != 3: raise ValueError("Namen")
        for k, v in r.items():
            if not SUB.fullmatch(str(k)) or v not in m.values(): raise ValueError("Rolle")
        print(json.dumps({"map": m, "roles": dict(sorted(((str(k), v) for k, v in r.items()), key=lambda x: int(x[0])))}, separators=(",", ":"), sort_keys=True))
    elif c == "rvalid":
        d = json.loads(a[0])
        if not (isinstance(d.get("managed"), dict) and isinstance(d.get("granted"), list) and isinstance(d.get("revoked"), list) and isinstance(d.get("errors"), int)): raise ValueError("Ergebnis")
    elif c == "rstate": print(json.dumps({"hash": a[0], "full": int(a[1]), "managed": json.loads(a[2])}, separators=(",", ":")))
    elif c == "get":
        v = json.loads(a[0]).get(a[1], ""); print(json.dumps(v, separators=(",", ":")) if isinstance(v, (dict, list)) else ("true" if v is True else "false" if v is False else v))
    elif c == "hash": print(hashlib.sha256(open(a[0], "rb").read()).hexdigest())
    elif c == "ifcsv":
        own = set(x for x in a[1].split(",") if x)
        raw = open(a[0], "rb").read()
        txt = raw.decode("utf-8", "replace").lstrip("﻿")
        rd = csv.reader(io.StringIO(txt))
        head = next(rd, None)
        if not head: raise ValueError("leer")
        h = [x.strip().lstrip("#").lower() for x in head]
        if "domain" not in h: raise ValueError("Kopfzeile ohne #domain")
        ix = {k: h.index(k) for k in ("domain", "severity", "reject_media", "reject_reports", "public_comment", "obfuscate") if k in h}
        out = {}; bad = 0; rows = 0
        for row in rd:
            if not row: continue
            rows += 1
            if rows > int(a[2]): raise ValueError("zu viele Einträge")
            g = lambda k: row[ix[k]].strip() if k in ix and ix[k] < len(row) else ""
            d = g("domain").lower()
            sv = g("severity").lower() or "suspend"
            if not DOM.fullmatch(d) or len(d) > 253 or sv not in SEV or d in own: bad += 1; continue
            cm = re.sub(r"[\x00-\x1f\x7f]", "", g("public_comment"))[:200]
            out[d] = {"d": d, "s": sv, "m": boo(g("reject_media")), "r": boo(g("reject_reports")), "o": boo(g("obfuscate")), "c": cm}
        print(json.dumps([out[k] for k in sorted(out)], separators=(",", ":"))); print(bad, file=sys.stderr)
    elif c == "ifplan":
        lst = load(a[0]); cur = load(a[1]); st = load(a[2]) if a[2] != "-" else {}; mx = int(a[3])
        want = {e["d"]: e for e in lst}; have = {b["d"]: b for b in cur}
        first = not st.get("adopted")
        old = st.get("managed") if isinstance(st.get("managed"), dict) else {}
        managed = {}; adopt = []; release = []; update = []; lift = []; skipped = 0
        for d, f in old.items():
            if d not in have: continue                       # Sperre gibt es nicht mehr: nur aus dem Zustand
            if fp(have[d]) != f: release.append(d); continue   # von Hand geändert: nie mehr anfassen
            managed[d] = f
        if first:
            for d, e in want.items():
                if d in have and d not in managed and fp(have[d]) == fp(e): managed[d] = fp(e); adopt.append(d)
        for d in sorted(managed):
            if d in want and fp(want[d]) != managed[d]: update.append(want[d])
        lift = sorted(d for d in managed if d not in want)
        cap = max(50, len(managed) // 4)
        if len(lift) > cap: skipped = len(lift); lift = []
        add = [want[d] for d in sorted(want) if d not in have][:mx]
        print(json.dumps({"first": first, "base": managed, "adopt": sorted(adopt), "release": sorted(release), "add": add, "update": update, "lift": lift, "skipped_lift": skipped,
                          "more": max(0, len([d for d in want if d not in have]) - mx), "total": len(want)}, separators=(",", ":")))
    elif c == "ifstate":
        p = load(a[0]); r = load(a[1]); m = dict(p["base"])
        for e in p["add"]:
            if e["d"] in r.get("add", []): m[e["d"]] = fp(e)
        for e in p["update"]:
            if e["d"] in r.get("update", []): m[e["d"]] = fp(e)
        for d in p["lift"]:
            if d in r.get("lift", []): m.pop(d, None)
        print(json.dumps({"adopted": True, "last": int(a[2]), "managed": dict(sorted(m.items()))}, separators=(",", ":")))
    elif c == "ifsum":
        p = load(a[0]); r = load(a[1]) if len(a) > 1 and a[1] != "-" else {"add": [], "update": [], "lift": []}
        if len(a) > 1 and a[1] == "-": r = {"add": [e["d"] for e in p["add"]], "update": [e["d"] for e in p["update"]], "lift": p["lift"]}   # Probelauf: der Plan
        print("%d neu, %d geändert, %d aufgehoben, %d übernommen, %d freigegeben%s%s" % (len(r.get("add", [])), len(r.get("update", [])), len(r.get("lift", [])), len(p["adopt"]), len(p["release"]),
              (", %d Aufhebungen zurückgehalten (zu viele auf einmal)" % p["skipped_lift"]) if p["skipped_lift"] else "", (", %d weitere beim nächsten Lauf" % p["more"]) if p["more"] else ""))
    elif c == "ifdiff":
        p = load(a[0]); print(json.dumps({k: [e["d"] if isinstance(e, dict) else e for e in p[k]][:20] for k in ("adopt", "release", "add", "update", "lift")}, ensure_ascii=False))
    elif c == "suspset":
        s = load(a[0]) if a[0] != "-" else {}; s[a[1]] = {"since": int(a[2]), "delete_after": a[3], "started": bool(s.get(a[1], {}).get("started"))}; print(json.dumps(s, separators=(",", ":"), sort_keys=True))
    elif c == "suspdel":
        s = load(a[0]); s.pop(a[1], None); print(json.dumps(s, separators=(",", ":"), sort_keys=True))
    elif c == "suspstart":
        s = load(a[0]); s[a[1]]["started"] = True; print(json.dumps(s, separators=(",", ":"), sort_keys=True))
    elif c == "suspdue":
        s = load(a[0]); print(" ".join(k for k, v in sorted(s.items()) if SUB.fullmatch(k) and not v.get("started") and v.get("delete_after") not in ("", "nie", None) and v["delete_after"] <= a[1]))
    elif c == "suspin": print("1" if a[1] in load(a[0]) else "0")
    elif c == "suspstarted": print("1" if load(a[0]).get(a[1], {}).get("started") else "0")
    else: sys.exit(2)
except Exception as e:
    print("mstdn: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
mstdn_py() { python3 -I -c "$MSTDN_PY" "$@"; }

# ---- Rollen: nur Konten mit Identity provider=openid_connect, uid = sub; nur selbst vergebene Rollen werden entzogen (zurück auf die vorherige);
# nie der letzte Owner; Rollen müssen in Mastodon existieren und die Positionen 10 / 100 / 1000 haben (sonst Fehler, nichts geändert).
MSTDN_ROLES_RB='want = (JSON.parse(ENV["GN_WANT"].to_s) rescue {}); prev = (JSON.parse(ENV["GN_PREV"].to_s) rescue {}); map = (JSON.parse(ENV["GN_MAP"].to_s) rescue {})
want = {} unless want.is_a?(Hash); prev = {} unless prev.is_a?(Hash)
abort "GNROLES-FEHLER=Zuordnung" unless map.is_a?(Hash) && %w[moderator admin owner].all? { |k| map[k].is_a?(String) }
pos = { map["moderator"] => 10, map["admin"] => 100, map["owner"] => 1000 }
roles = {}; errors = 0
pos.each do |name, p|
  r = UserRole.find_by(name: name)
  if r.nil? || r.position != p then errors += 1; puts "GNROLES-FEHLER=Rolle #{name}"; else roles[name] = r end
end
mgd = {}; granted = []; revoked = []
sole_owner = ->(u) { u.role_id && u.role.position >= 1000 && User.where(role_id: u.role_id).count <= 1 }
want.each do |sub, name|
  u = Identity.find_by(provider: "openid_connect", uid: sub.to_s)&.user
  next if u.nil?
  k = u.id.to_s
  target = roles[name]
  if target.nil? then mgd[k] = prev[k] if prev.key?(k); next end
  if u.role_id == target.id then mgd[k] = prev[k] if prev.key?(k); next end
  cur = u.role_id ? u.role.position : -1
  ours = prev.key?(k)
  next if cur > target.position && !ours
  next if !ours && cur == target.position
  if ours && sole_owner.(u) then mgd[k] = prev[k]; next end
  begin
    old = ours ? prev[k] : (u.role_id || 0)
    u.update!(role_id: target.id)
    mgd[k] = old; granted << sub.to_s
  rescue => e
    errors += 1; mgd[k] = prev[k] if ours; puts "GNROLES-FEHLER=#{k} #{e.class}"
  end
end
prev.each do |k, old|
  next if mgd.key?(k)
  u = User.find_by(id: k.to_i)
  next if u.nil? || u.role_id.nil? || !pos.key?(u.role.name)
  if sole_owner.(u) then mgd[k] = old; next end
  begin
    back = old.to_i > 0 && UserRole.exists?(id: old.to_i) ? old.to_i : nil
    u.update!(role_id: back)
    revoked << Identity.find_by(user_id: u.id, provider: "openid_connect")&.uid.to_s
  rescue => e
    errors += 1; mgd[k] = old; puts "GNROLES-FEHLER=#{k} #{e.class}"
  end
end
puts "GNROLES=" + JSON.generate({managed: mgd, granted: granted, revoked: revoked, errors: errors})'
mstdn_roles_sync() {   # mstdn_roles_sync [auto|full] → 0 abgeglichen/nichts zu tun, 1 Fehler (Zustand bleibt)
    local mode=${1:-full}
    mstdn_installed || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    if ! mstdn_web_ok; then [ "$mode" = auto ] || warn "Mastodon-Rollen: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    { exec 7>"$CONF_DIR/.mastodon-roles.lock"; } 2>/dev/null || true
    flock -n 7 || return 0
    local tmp exp hash now st prev out res
    tmp=$(mktemp -d) || return 1; chmod 700 "$tmp"
    exp=$(mstdn_web_tool export 2>/dev/null) || { rm -rf "$tmp"; warn "Mastodon-Rollen: Webseite nicht erreichbar – nichts geändert."; return 1; }
    printf '%s' "$exp" | mstdn_py rplan > "$tmp/want" || { rm -rf "$tmp"; warn "Mastodon-Rollen: Antwort der Webseite ungültig – nichts geändert."; return 1; }
    hash=$(mstdn_py hash "$tmp/want"); now=$(date +%s)
    st=$(mstdn_st_get "$MSTDN_ROLES_STATE" '{}'); mstdn_py get "$st" hash >/dev/null 2>&1 || st='{}'
    if [ "$mode" = auto ] && [ "$(mstdn_py get "$st" hash)" = "$hash" ]; then
        local full; full=$(mstdn_py get "$st" full); [[ "$full" =~ ^[0-9]+$ ]] || full=0
        if [ $(( now - full )) -lt "$MSTDN_ROLES_FULL_EVERY" ]; then rm -rf "$tmp"; return 0; fi
    fi
    prev=$(mstdn_py get "$st" managed); [ -n "$prev" ] || prev='{}'
    out=$(mstdn_rails_in -e "GN_WANT=$(mstdn_py get "$(cat "$tmp/want")" roles)" -e "GN_MAP=$(mstdn_py get "$(cat "$tmp/want")" map)" -e "GN_PREV=$prev" web bin/rails runner "$MSTDN_ROLES_RB" </dev/null 2>>"$MSTDN_LOG") || true
    res=$(printf '%s\n' "$out" | sed -n 's/^GNROLES=\({.*}\)[[:space:]]*$/\1/p' | tail -1)
    if [ -z "$res" ] || ! mstdn_py rvalid "$res" 2>/dev/null; then
        rm -rf "$tmp"; warn "Mastodon-Rollen: Abgleich fehlgeschlagen – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1
    fi
    mstdn_st_put "$MSTDN_ROLES_STATE" "$(mstdn_py rstate "$hash" "$now" "$(mstdn_py get "$res" managed)")"
    local g r e; g=$(mstdn_py get "$res" granted | python3 -I -c 'import sys,json; print(len(json.load(sys.stdin)))'); r=$(mstdn_py get "$res" revoked | python3 -I -c 'import sys,json; print(len(json.load(sys.stdin)))'); e=$(mstdn_py get "$res" errors)
    if [ "$g" != 0 ] || [ "$r" != 0 ] || [ "$e" != 0 ]; then
        mstdn_web_log roles "$g vergeben, $r entzogen, $e Fehler (verknüpfte Konten, Rollen Moderator/Admin/Owner)"
        ok "Mastodon-Rollen: $g vergeben · $r entzogen · $e Fehler"
    elif [ "$mode" != auto ]; then ok "Mastodon-Rollen: nichts zu ändern"; fi
    rm -rf "$tmp"
    return 0
}

# ---- IFTAS-Sperrliste (Domain-Sperren): Dump der vorhandenen Sperren, Plan (Python), Anwenden (Ruby, höchstens MSTDN_IFTAS_MAX_NEW neue je Lauf)
MSTDN_IFTAS_DUMP_RB='puts "GNIF=" + JSON.generate(DomainBlock.all.map { |b| { d: b.domain.to_s.downcase, s: b.severity.to_s, m: b.reject_media ? 1 : 0, r: b.reject_reports ? 1 : 0, o: b.obfuscate ? 1 : 0 } })'
MSTDN_IFTAS_APPLY_RB='plan = (JSON.parse($stdin.read.to_s) rescue nil)
abort "GNIFAPPLY=leer" unless plan.is_a?(Hash)
done = { "add" => [], "update" => [], "lift" => [] }; failed = []
attrs = ->(e) { { severity: e["s"], reject_media: e["m"] == 1, reject_reports: e["r"] == 1, obfuscate: e["o"] == 1, public_comment: e["c"].to_s } }
(plan["add"] || []).each do |e|
  begin
    next if DomainBlock.find_by(domain: e["d"])
    b = DomainBlock.create!({ domain: e["d"] }.merge(attrs.(e)))
    DomainBlockWorker.perform_async(b.id)
    done["add"] << e["d"]
  rescue => x
    failed << e["d"]
  end
end
(plan["update"] || []).each do |e|
  begin
    b = DomainBlock.find_by(domain: e["d"]); next if b.nil?
    b.update!(attrs.(e)); DomainBlockWorker.perform_async(b.id, true)
    done["update"] << e["d"]
  rescue => x
    failed << e["d"]
  end
end
(plan["lift"] || []).each do |d|
  begin
    b = DomainBlock.find_by(domain: d)
    if b then UnblockDomainService.new.call(b) end
    done["lift"] << d
  rescue => x
    failed << d
  end
end
puts "GNIFAPPLY=" + JSON.generate(done.merge("failed" => failed))'
mstdn_iftas_fetch() {   # mstdn_iftas_fetch URL DATEI → 0 ok (https, höchstens $MSTDN_IFTAS_MAX_BYTES)
    curl -fsSL --proto '=https' --proto-redir '=https' --max-filesize "$MSTDN_IFTAS_MAX_BYTES" -m 60 -A 'ghostnode-root' -o "$2" "$1" 2>/dev/null || return 1
    [ -s "$2" ] && [ "$(wc -c < "$2")" -le "$MSTDN_IFTAS_MAX_BYTES" ]
}
mstdn_iftas_url_ok() { [[ "$1" =~ ^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~%/?=\&+-]*)?$ ]] && [ "${#1}" -le 300 ]; }
mstdn_iftas_sync() {   # mstdn_iftas_sync [auto|jetzt|probelauf] → 0 ok/nichts zu tun, 1 Fehler (Mastodon bleibt, wie es war)
    local mode=${1:-auto}
    mstdn_installed || return 0
    mstdn_load
    local cfg on url st now tmp own
    cfg='{"on":true,"url":"'"$MSTDN_IFTAS_URL_DEFAULT"'"}'
    if mstdn_web_ok; then cfg=$(mstdn_web_tool iftas-config 2>/dev/null) || cfg='{"on":true,"url":"'"$MSTDN_IFTAS_URL_DEFAULT"'"}'; fi
    on=$(mstdn_py get "$cfg" on 2>/dev/null) || on=true; url=$(mstdn_py get "$cfg" url 2>/dev/null) || url=""
    mstdn_iftas_url_ok "$url" || url=$MSTDN_IFTAS_URL_DEFAULT
    if [ "$mode" = auto ] && [ "$on" != true ]; then return 0; fi
    if [ "$mode" != auto ] && [ "$on" != true ] && [ "$mode" = jetzt ]; then warn "Sperrliste ist ausgeschaltet (ghostnode mastodon sperrliste an) – „jetzt“ läuft trotzdem einmal."; fi
    { exec 6>"$CONF_DIR/.mastodon-iftas.lock"; } 2>/dev/null || true
    flock -n 6 || { [ "$mode" = auto ] || warn "Sperrliste: ein Lauf ist schon aktiv."; return 0; }
    now=$(date +%s); st=$(mstdn_st_get "$MSTDN_IFTAS_STATE" '{}'); mstdn_py get "$st" last >/dev/null 2>&1 || st='{}'
    if [ "$mode" = auto ]; then
        local last; last=$(mstdn_py get "$st" last); [[ "$last" =~ ^[0-9]+$ ]] || last=0
        [ $(( now - last )) -ge "$MSTDN_IFTAS_EVERY" ] || return 0
    fi
    tmp=$(mktemp -d) || return 1; chmod 700 "$tmp"
    own="${DOMAIN:-},${MSTDN_HOST:-}"
    if ! mstdn_iftas_fetch "$url" "$tmp/raw.csv"; then rm -rf "$tmp"; warn "Sperrliste: Abruf von ${url%%/[!/]*}… fehlgeschlagen – nichts geändert."; mstdn_iftas_log "FEHLER Abruf"; return 1; fi
    if ! mstdn_py ifcsv "$tmp/raw.csv" "$own" "$MSTDN_IFTAS_MAX_ROWS" > "$tmp/list.json" 2> "$tmp/bad"; then rm -rf "$tmp"; warn "Sperrliste: Datei ungültig oder zu groß (höchstens $MSTDN_IFTAS_MAX_ROWS Einträge) – nichts geändert."; mstdn_iftas_log "FEHLER Datei ungültig"; return 1; fi
    local out cur
    out=$(mstdn_rails_in -e GN_STEP=dump web bin/rails runner "$MSTDN_IFTAS_DUMP_RB" </dev/null 2>>"$MSTDN_LOG") || true
    cur=$(printf '%s\n' "$out" | sed -n 's/^GNIF=\(\[.*\]\)[[:space:]]*$/\1/p' | tail -1)
    if [ -z "$cur" ]; then rm -rf "$tmp"; warn "Sperrliste: Mastodon antwortet nicht – läuft es? Nichts geändert."; return 1; fi
    printf '%s' "$cur" > "$tmp/cur.json"; printf '%s' "$st" > "$tmp/state.json"
    mstdn_py ifplan "$tmp/list.json" "$tmp/cur.json" "$tmp/state.json" "$MSTDN_IFTAS_MAX_NEW" > "$tmp/plan.json" || { rm -rf "$tmp"; warn "Sperrliste: Plan nicht berechenbar – nichts geändert."; return 1; }
    local sum; sum=$(mstdn_py ifsum "$tmp/plan.json" -)
    if [ "$mode" = probelauf ]; then
        ok "Sperrliste (Probelauf, nichts geändert): $sum"
        mstdn_py ifdiff "$tmp/plan.json" | python3 -I -c 'import sys,json
for k, v in json.load(sys.stdin).items():
    if v: print("  %-8s %s%s" % (k, ", ".join(v), " …" if len(v) >= 20 else ""))'
        rm -rf "$tmp"; return 0
    fi
    out=$(mstdn_rails_in -e GN_STEP=apply web bin/rails runner "$MSTDN_IFTAS_APPLY_RB" < "$tmp/plan.json" 2>>"$MSTDN_LOG") || true
    local res; res=$(printf '%s\n' "$out" | sed -n 's/^GNIFAPPLY=\({.*}\)[[:space:]]*$/\1/p' | tail -1)
    if [ -z "$res" ] || ! mstdn_py get "$res" failed >/dev/null 2>&1; then rm -rf "$tmp"; warn "Sperrliste: Anwenden fehlgeschlagen – Zustand unverändert (Protokoll: $MSTDN_LOG)."; mstdn_iftas_log "FEHLER Anwenden"; return 1; fi
    printf '%s' "$res" > "$tmp/res.json"
    mstdn_st_put "$MSTDN_IFTAS_STATE" "$(mstdn_py ifstate "$tmp/plan.json" "$tmp/res.json" "$now")"
    sum=$(mstdn_py ifsum "$tmp/plan.json" "$tmp/res.json")
    mstdn_iftas_log "$sum (Einträge in der Liste: $(mstdn_py get "$(cat "$tmp/plan.json")" total), ungültige Zeilen: $(cat "$tmp/bad"))"
    mstdn_web_log iftas "$sum"
    ok "Sperrliste (IFTAS): $sum"
    rm -rf "$tmp"
    return 0
}
mstdn_iftas_cmd() {   # ghostnode mastodon sperrliste [status|jetzt|an|aus|probelauf]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-status}" in
        status)
            local st last n cfg; st=$(mstdn_st_get "$MSTDN_IFTAS_STATE" '{}'); last=$(mstdn_py get "$st" last 2>/dev/null); n=$(mstdn_py get "$st" managed 2>/dev/null | python3 -I -c 'import sys,json; print(len(json.load(sys.stdin)))' 2>/dev/null) || n=0
            cfg='{"on":true,"url":"'"$MSTDN_IFTAS_URL_DEFAULT"'"}'; if mstdn_web_ok; then cfg=$(mstdn_web_tool iftas-config 2>/dev/null) || true; fi
            echo "IFTAS-Sperrliste (DNI): $([ "$(mstdn_py get "$cfg" on 2>/dev/null)" = true ] && echo an || echo aus) · Quelle $(mstdn_py get "$cfg" url 2>/dev/null)"
            echo "  Von IFTAS verwaltete Sperren: ${n:-0} · letzter Lauf: $([[ "$last" =~ ^[0-9]+$ ]] && date -d "@$last" '+%d.%m.%Y %H:%M' 2>/dev/null || echo noch keiner) · von Hand gesetzte Sperren bleiben unberührt"
            echo "  Einstellen: Webseite → Admin → Server → Mastodon · Probelauf: ghostnode mastodon sperrliste probelauf"
            [ -f "$MSTDN_IFTAS_LOG" ] && { echo "  Letzte Einträge ($MSTDN_IFTAS_LOG):"; tail -n 5 "$MSTDN_IFTAS_LOG" | sed 's/^/    /'; }
            return 0 ;;
        jetzt|sync) mstdn_iftas_sync jetzt ;;
        probelauf|test) mstdn_iftas_sync probelauf ;;
        an|aus)
            mstdn_web_ok || die "Webseite nicht auf diesem Server – bitte in der Zentrale umschalten (Admin → Server → Mastodon)."
            mstdn_web_tool iftas-set "$1" >/dev/null || die "Konnte die Einstellung nicht speichern."
            ok "Sperrliste: $1 (gilt ab dem nächsten Lauf; sofort: ghostnode mastodon sperrliste jetzt)" ;;
        *) die "Aufruf: ghostnode mastodon sperrliste [status|jetzt|an|aus|probelauf]" ;;
    esac
}

# ---- Hooks für den Bann-Abgleich (Aufruf aus ghostnode-root.sh oder: ghostnode mastodon konto sperren|freigeben|faellig …)
#   mstdn_account_suspend <oidc-sub> <grund> [loeschen_ab=YYYY-MM-DD|nie]   sperrt das verknüpfte Mastodon-Konto (Account#suspend!) und entfernt
#       Mastodons eigenen Löschauftrag; die Löschung startet erst nach dem Datum (mstdn_account_delete_due, läuft jede Minute im Agent). 0 = ok/kein Konto, 1 = Fehler, 2 = Aufruf falsch.
#   mstdn_account_unsuspend <oidc-sub>                                      hebt NUR Sperren auf, die dieser Hook gesetzt hat (Zustand $MSTDN_SUSP_STATE); ist die Löschung
#       schon gestartet, bleibt das Konto weg (Rückgabe 1, Meldung).
MSTDN_SUSP_RB='sub = ENV["GN_SUB"].to_s
u = Identity.find_by(provider: "openid_connect", uid: sub)&.user
a = u&.account
if a.nil? then puts "GNSUSP=nouser"; exit end
case ENV["GN_STEP"]
when "suspend"
  if a.suspended? && ENV["GN_OURS"] != "1" then puts "GNSUSP=fremd"; exit end
  a.suspend!(origin: :local) unless a.suspended?
  a.deletion_request&.destroy
  puts "GNSUSP=ok"
when "unsuspend"
  if a.suspended? then a.unsuspend!; puts "GNSUSP=ok" else puts "GNSUSP=same" end
when "delete"
  if a.suspended? then Admin::AccountDeletionWorker.perform_async(a.id); puts "GNSUSP=ok" else puts "GNSUSP=same" end
else puts "GNSUSP=schritt" end'
mstdn_susp_run() {   # mstdn_susp_run SCHRITT SUB [ours] → Ausgabe: ok|same|nouser|fremd|fehler
    local out; out=$(mstdn_rails_in -e "GN_STEP=$1" -e "GN_SUB=$2" -e "GN_OURS=${3:-0}" web bin/rails runner "$MSTDN_SUSP_RB" </dev/null 2>>"$MSTDN_LOG") || true
    out=$(printf '%s\n' "$out" | sed -n 's/^GNSUSP=\([a-z]*\)$/\1/p' | tail -1)
    echo "${out:-fehler}"
}
mstdn_account_suspend() {
    local sub=${1:-} why=${2:-} del=${3:-nie} r ours=0 st
    [[ "$sub" =~ ^[0-9]{1,12}$ ]] || { warn "Mastodon-Sperre: ungültige Konto-Nummer."; return 2; }
    if [ "$del" != nie ]; then
        [[ "$del" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] && [ "$(date -d "$del" +%F 2>/dev/null)" = "$del" ] || { warn "Mastodon-Sperre: loeschen_ab muss YYYY-MM-DD oder „nie“ sein."; return 2; }
    fi
    why=$(printf '%s' "$why" | tr -d '\000-\037' | cut -c1-200)
    mstdn_installed || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    st=$(mstdn_st_get "$MSTDN_SUSP_STATE" '{}'); mstdn_py get "$st" x >/dev/null 2>&1 || st='{}'
    [ "$(mstdn_py suspin <(printf '%s' "$st") "$sub")" = 1 ] && ours=1
    r=$(mstdn_susp_run suspend "$sub" "$ours")
    case "$r" in
        ok) mstdn_st_put "$MSTDN_SUSP_STATE" "$(mstdn_py suspset <(printf '%s' "$st") "$sub" "$(date +%s)" "$del")"
            mstdn_web_log suspend "Konto #$sub in Mastodon gesperrt (Grund: ${why:-–}), Löschung: $del"
            ok "Mastodon: Konto #$sub gesperrt (Löschung: $del)"; return 0 ;;
        nouser) return 0 ;;
        fremd) warn "Mastodon: Konto #$sub ist schon von Hand gesperrt – unverändert."; return 1 ;;
        *) warn "Mastodon: Konto #$sub nicht gesperrt – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1 ;;
    esac
}
mstdn_account_unsuspend() {
    local sub=${1:-} st r
    [[ "$sub" =~ ^[0-9]{1,12}$ ]] || { warn "Mastodon-Freigabe: ungültige Konto-Nummer."; return 2; }
    mstdn_installed || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    st=$(mstdn_st_get "$MSTDN_SUSP_STATE" '{}'); mstdn_py get "$st" x >/dev/null 2>&1 || st='{}'
    [ "$(mstdn_py suspin <(printf '%s' "$st") "$sub")" = 1 ] || { ok "Mastodon: Konto #$sub wurde nicht von uns gesperrt – unverändert."; return 0; }
    if [ "$(mstdn_py suspstarted <(printf '%s' "$st") "$sub")" = 1 ]; then
        mstdn_st_put "$MSTDN_SUSP_STATE" "$(mstdn_py suspdel <(printf '%s' "$st") "$sub")"
        mstdn_web_log unsuspend "Konto #$sub: Löschung in Mastodon war schon gestartet – keine Wiederherstellung"
        warn "Mastodon: Löschung von #$sub war schon gestartet – das Konto lässt sich nicht wiederherstellen (Webseiten-Daten bleiben)."; return 1
    fi
    r=$(mstdn_susp_run unsuspend "$sub")
    case "$r" in
        ok|same|nouser) mstdn_st_put "$MSTDN_SUSP_STATE" "$(mstdn_py suspdel <(printf '%s' "$st") "$sub")"
            mstdn_web_log unsuspend "Konto #$sub in Mastodon freigegeben"; ok "Mastodon: Konto #$sub freigegeben"; return 0 ;;
        *) warn "Mastodon: Konto #$sub nicht freigegeben – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1 ;;
    esac
}
mstdn_account_delete_due() {   # startet Mastodons eigene Löschung für gesperrte Konten, deren Frist (loeschen_ab) erreicht ist
    mstdn_installed || return 0
    [ -s "$MSTDN_SUSP_STATE" ] || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    local st sub r rc=0
    st=$(cat "$MSTDN_SUSP_STATE")
    for sub in $(mstdn_py suspdue <(printf '%s' "$st") "$(date +%F)" 2>/dev/null); do
        [[ "$sub" =~ ^[0-9]{1,12}$ ]] || continue
        r=$(mstdn_susp_run delete "$sub")
        case "$r" in
            ok|same|nouser) st=$(mstdn_py suspstart <(printf '%s' "$st") "$sub"); mstdn_st_put "$MSTDN_SUSP_STATE" "$st"
                mstdn_web_log suspend "Konto #$sub: Löschung in Mastodon gestartet (Frist erreicht)"; ok "Mastodon: Löschung von #$sub gestartet" ;;
            *) warn "Mastodon: Löschung von #$sub nicht gestartet – nächster Versuch beim nächsten Lauf."; rc=1 ;;
        esac
    done
    return $rc
}
mstdn_auto() {   # jede Minute (Agent): Rollen (Hash/5 Minuten), Löschfristen, IFTAS (alle 24 h)
    mstdn_roles_sync auto || true
    mstdn_account_delete_due || true
    mstdn_iftas_sync auto || true
}
mstdn_account_cmd() {   # ghostnode mastodon konto sperren SUB GRUND [YYYY-MM-DD|nie] | freigeben SUB | faellig
    case "${1:-}" in
        sperren|suspend) mstdn_account_suspend "${2:-}" "${3:-}" "${4:-nie}" ;;
        freigeben|unsuspend) mstdn_account_unsuspend "${2:-}" ;;
        faellig|due) mstdn_account_delete_due ;;
        *) die "Aufruf: ghostnode mastodon konto sperren SUB GRUND [YYYY-MM-DD|nie] | freigeben SUB | faellig" ;;
    esac
}
cmd_mastodon() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in --daten-loeschen) MSTDN_WIPE=1 ;; --host=*) MSTDN_HOST=${a#--host=}; MSTDN_HOST_SET=1 ;; -*) ;; *) pos+=("$a") ;; esac; done
    local sub=${pos[0]:-status}
    case "$sub" in
        status) mstdn_status ;;
        install|update)
            if [ "$sub" = update ] && ! mstdn_installed; then die "Nicht eingerichtet – zuerst: ghostnode mastodon install"; fi
            mstdn_install ;;
        remove|entfernen) mstdn_remove ;;
        logs|log) mstdn_installed || die "Nicht eingerichtet."; mstdn_load
            journalctl -u "$MSTDN_UNIT" -n 20 --no-pager 2>/dev/null || true
            mstdn_dc logs --no-color --tail 60 web streaming sidekiq 2>&1 | sed -E "s/(pass(wor[dt])?|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig" || true
            [ -f "$MSTDN_LOG" ] && { echo "── $MSTDN_LOG"; tail -n 30 "$MSTDN_LOG"; } ;;
        admin) mstdn_admin "${pos[1]:-}" "${pos[2]:-}" ;;
        register|registrierung) mstdn_register "${pos[1]:-}" ;;
        theme|design) mstdn_theme_cmd "${pos[1]:-}" ;;
        maskottchen|mascot) mstdn_mascot_cmd "${pos[1]:-}" ;;
        sso) mstdn_sso_cmd "${pos[1]:-status}" "${pos[2]:-}" "${pos[3]:-}" ;;
        rollen|roles) mstdn_roles_sync full || exit 1 ;;   # 9.6: Moderator/Admin/Owner aus der Webseite
        sperrliste|blocklist) mstdn_iftas_cmd "${pos[1]:-status}" ;;   # 9.6: IFTAS-Sperrliste
        konto|account) mstdn_installed || die "Nicht eingerichtet."; mstdn_account_cmd "${pos[1]:-}" "${pos[2]:-}" "${pos[3]:-}" "${pos[4]:-}" ;;   # 9.6: Hooks für den Bann-Abgleich
        auto) mstdn_auto ;;   # jede Minute über den Agent
        *) die "Aufruf: ghostnode mastodon [status|install|update|remove [--daten-loeschen]|logs|admin @name E-MAIL|register offen|antrag|zu|theme [an|aus]|maskottchen [fuchs|geist|aus]|sso [an|aus|status|verknuepfen @konto NAME]|rollen|sperrliste [status|jetzt|an|aus|probelauf]|konto sperren|freigeben …]" ;;
    esac
}
# <<< gn-mastodon

# >>> gn-backupcfg (Einstellungen + Prüfung der Server-Backups – Tests lösen diesen Block heraus: tools/tests/cloud_root_test.sh)
# ghostnode backup einstellen [--tage=N] [--zeit=HH:MM]  Aufbewahrung (3–365 Tage) + Uhrzeit (/etc/ghostnode/backup.conf, Cron-Zeile)
# ghostnode backup pruefen                               neuestes Archiv prüfen: echte Datei, Größe > 0, age-Kopf (Empfänger + MAC-Zeile);
#                                                        unverschlüsselt nur „tar -t“. Es wird NIE entschlüsselt (privater Schlüssel liegt nie hier).
# Eigene Umsetzung. Gelesen (nur zur Orientierung): age-Format (github.com/C2SP/C2SP, age.md: Kopfzeile, Empfänger „-> “, MAC „--- “).
BACKUP_CONF=$CONF_DIR/backup.conf
BACKUP_ARCH_DIR=/var/backups/ghostnode
BACKUP_VERIFY_STATUS=/var/lib/ghostnode/backup-verify.status
BACKUP_CRON_FILE=/etc/cron.d/ghostnode
BACKUP_SCRIPT=/usr/local/sbin/ghostnode-backup
BK_OPT_TAGE=; BK_OPT_ZEIT=
bk_days_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$1" -ge 3 ] && [ "$1" -le 365 ]; }
bk_time_ok() { [[ "${1:-}" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]]; }
bk_conf_load() {   # nur bekannte Schlüssel, geprüft – die Datei wird nie ausgeführt
    BACKUP_KEEP_DAYS=14; BACKUP_TIME=03:17
    [ -r "$BACKUP_CONF" ] || return 0
    local k v
    k=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); bk_days_ok "$k" && BACKUP_KEEP_DAYS=$k
    v=$(sed -n "s/^BACKUP_TIME='\([0-9:]*\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); bk_time_ok "$v" && BACKUP_TIME=$v
    return 0
}
bk_cron_spec() { bk_conf_load; local h=${BACKUP_TIME%%:*} m=${BACKUP_TIME##*:}; echo "$((10#$m)) $((10#$h)) * * *"; }
bk_settings() {
    local a; for a in "${ARGS[@]}"; do case "$a" in --tage=*) BK_OPT_TAGE=${a#*=} ;; --zeit=*) BK_OPT_ZEIT=${a#*=} ;; esac; done
    bk_conf_load
    if [ -z "$BK_OPT_TAGE$BK_OPT_ZEIT" ]; then
        echo "Server-Backup: täglich $BACKUP_TIME · aufbewahrt $BACKUP_KEEP_DAYS Tage ($BACKUP_ARCH_DIR)"
        echo "  ändern: ghostnode backup einstellen --tage=N (3–365) --zeit=HH:MM"; return 0
    fi
    if [ -n "$BK_OPT_TAGE" ]; then bk_days_ok "$BK_OPT_TAGE" || die "Tage ungültig: „$BK_OPT_TAGE“ (3–365) – nichts verändert."; BACKUP_KEEP_DAYS=$((10#$BK_OPT_TAGE)); fi
    if [ -n "$BK_OPT_ZEIT" ]; then bk_time_ok "$BK_OPT_ZEIT" || die "Uhrzeit ungültig: „$BK_OPT_ZEIT“ (HH:MM) – nichts verändert."; BACKUP_TIME=$BK_OPT_ZEIT; fi
    mkdir -p "$(dirname "$BACKUP_CONF")"
    save_kv "$BACKUP_CONF" BACKUP_KEEP_DAYS BACKUP_TIME && chmod 640 "$BACKUP_CONF" || die "Speichern fehlgeschlagen ($BACKUP_CONF)."
    local spec tmp; spec=$(bk_cron_spec)
    if [ -f "$BACKUP_CRON_FILE" ] && grep -qE '^[0-9]{1,2} [0-9]{1,2} \* \* \* root ghostnode-run backup /usr/local/sbin/ghostnode-backup$' "$BACKUP_CRON_FILE"; then
        tmp=$(mktemp "$BACKUP_CRON_FILE.XXXXXX") || die "Cron-Datei: temporäre Datei fehlgeschlagen."
        sed -E "s#^[0-9]{1,2} [0-9]{1,2} \* \* \* (root ghostnode-run backup /usr/local/sbin/ghostnode-backup)\$#$spec \1#" "$BACKUP_CRON_FILE" > "$tmp" && chmod 644 "$tmp" && mv -f "$tmp" "$BACKUP_CRON_FILE" \
            || { rm -f "$tmp"; die "Cron-Datei ließ sich nicht schreiben."; }
    else warn "Cron-Zeile für das Backup nicht gefunden – gilt nach dem nächsten „ghostnode update“."; fi
    grep -q 'BACKUP_KEEP_DAYS' "$BACKUP_SCRIPT" 2>/dev/null || warn "Aufbewahrung gilt nach dem nächsten „ghostnode update“ (ghostnode-backup ist noch die alte Fassung)."
    ok "Server-Backup: täglich $BACKUP_TIME · aufbewahrt $BACKUP_KEEP_DAYS Tage (ältere Archive löscht der nächste Lauf)"
}
bk_verify_write() {   # bk_verify_write CODE DATEI GRÖSSE MELDUNG
    local d; d=$(dirname "$BACKUP_VERIFY_STATUS"); mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "size=${3:-0}"; echo "msg=$(printf '%s' "${4:-}" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cut -c1-300)"; } > "$BACKUP_VERIFY_STATUS.tmp" \
        && chmod 640 "$BACKUP_VERIFY_STATUS.tmp" && mv -f "$BACKUP_VERIFY_STATUS.tmp" "$BACKUP_VERIFY_STATUS"
}
bk_verify() {   # → 0 in Ordnung, 1 beschädigt/fehlt, 2 lesbar, aber Warnung (unverschlüsselt, deutlich kleiner als das vorige)
    local list f prev name size psize hdr rc=0 msg n
    list=$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null | sort -k1,1nr | cut -d' ' -f2- || true)
    f=$(sed -n 1p <<<"$list"); prev=$(sed -n 2p <<<"$list")
    if [ -z "$f" ]; then cloud_err "Kein Backup in $BACKUP_ARCH_DIR – zuerst: ghostnode backup"; bk_verify_write 1 "" 0 "kein Backup gefunden"; return 1; fi
    name=${f##*/}
    if [ -L "$f" ] || [ ! -f "$f" ]; then bk_verify_write 1 "$name" 0 "keine echte Datei"; cloud_err "$name ist keine echte Datei."; return 1; fi
    size=$(stat -c %s "$f" 2>/dev/null || echo 0)
    echo "Prüfe $name ($size Bytes) – ohne Entschlüsseln"
    if [ "${size:-0}" -le 0 ]; then bk_verify_write 1 "$name" 0 "Datei ist leer"; cloud_err "Datei ist leer."; return 1; fi
    if [[ "$name" == *.tar.age ]]; then
        hdr=$(head -c 65536 "$f" | tr -d '\000' | LC_ALL=C tr -c '\n -~' '?')
        if [ "$(head -n 1 <<<"$hdr")" != "age-encryption.org/v1" ]; then msg="kein age-Kopf – Datei beschädigt oder nicht verschlüsselt"; rc=1
        elif ! grep -qE '^-> [A-Za-z0-9+/=._-]+' <<<"$hdr"; then msg="age-Kopf ohne Empfänger – beschädigt"; rc=1
        elif ! grep -qE '^--- [A-Za-z0-9+/]{43}$' <<<"$hdr"; then msg="age-Kopf unvollständig (MAC fehlt) – beschädigt"; rc=1
        else n=$(grep -cE '^-> X25519 ' <<<"$hdr" || true); msg="ok: age-Kopf gültig (${n:-0} Schlüssel), $size Bytes"; fi
    else
        if n=$(tar -tf "$f" 2>/dev/null | wc -l) && [ "$n" -gt 0 ]; then
            msg="lesbar ($n Einträge), aber UNVERSCHLÜSSELT – age-Schlüssel in backup-recipients.txt eintragen"; rc=2
            tar -tf "$f" 2>/dev/null | grep -qE '(^|/)einstellungen\.tar\.gz$' || { msg="tar ohne einstellungen.tar.gz – unvollständig"; rc=1; }
        else msg="tar nicht lesbar – beschädigt"; rc=1; fi
    fi
    if [ "$rc" != 1 ] && [ -n "$prev" ]; then
        psize=$(stat -c %s "$prev" 2>/dev/null || echo 0)
        if [ "${psize:-0}" -gt 0 ] && [ $((size * 2)) -lt "$psize" ]; then msg="$msg · ⚠ weniger als halb so groß wie das vorige ($psize Bytes)"; rc=2; fi
    fi
    bk_verify_write "$rc" "$name" "$size" "$msg"
    case $rc in 0) cloud_say "✔ $msg" ;; 2) cloud_err "WARNUNG: $msg" ;; *) cloud_err "$msg" ;; esac
    return "$rc"
}
# <<< gn-backupcfg

# >>> gn-cloud (optionale Cloud-Kopie der Backups – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/cloud_root_test.sh)
# ---------------------------------------------------------------- Cloud-Kopie der täglichen Backups (optional, ab 9.6 mehrere Ziele)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): rclone.org/docs – commands/rclone_copyto, rclone_lsf,
# rclone_deletefile, rclone_cat, rclone_config, remote_setup („headless“: rclone authorize auf einem Rechner mit Browser), flags
# (--immutable, --bwlimit, --config), drive („Making your own client_id“), s3 (Object Lock). Werkzeug: rclone (MIT-Lizenz),
# feste Version RCLONE_VERSION oben, SHA-256 geprüft.
#   Regel    Nur verschlüsselte Backups (ghostnode-*.tar.age, age an die öffentlichen Schlüssel der Besitzerin) verlassen den Server.
#            Ist das neueste Backup unverschlüsselt, wird nichts hochgeladen. Gelöscht werden in der Cloud nur ghostnode-*.tar.age
#            im Zielordner (die neuesten CLOUD_KEEP bleiben; mit CLOUD_LOCK_DAYS > 0 nie eine Datei, die jünger als Sperrtage + 1 ist
#            oder deren Alter unbekannt ist) – nie etwas anderes.
#   Ziele    je Ziel eine Datei /etc/ghostnode/cloud.d/<name>.conf (ohne Geheimnisse: rclone-Zugang, Typ, Ordner, Anzahl,
#            Bandbreite, Object-Lock-Tage) und ein Ergebnis /var/lib/ghostnode/cloud.d/<name>.status. Jedes Ziel läuft in einer
#            eigenen Subshell – ein Fehler bei einem Ziel hält die anderen nicht auf; Gesamtcode = höchster Code der Ziele.
#            Bis 9.5 gab es nur /etc/ghostnode/cloud.conf: sie wird beim ersten Aufruf zu Ziel „1“ (Ergebnis kopiert,
#            alte Datei bleibt als cloud.conf.vor-9.6).
#   Zugang   /etc/ghostnode/rclone.conf (0600 root, von „rclone config“, für alle Ziele) – Tokens/Schlüssel erscheinen nie auf dem Bildschirm
#   Täglich  ghostnode-backup ruft nach einem erfolgreichen Backup (Code 0 oder 3) ghostnode-cloud-upload auf; Fehler der Cloud-Kopie
#            ändern den Code des Backups nicht (stehen im Ergebnis je Ziel, „ghostnode check“ warnt nach 2 Tagen ohne Erfolg).
CLOUD_OLD_CONF=$CONF_DIR/cloud.conf             # bis 9.5 (ein Ziel) – wird zu Ziel „1“
CLOUD_OLD_STATUS=/var/lib/ghostnode/cloud.status
CLOUD_CONF_D=$CONF_DIR/cloud.d
CLOUD_STATUS_D=/var/lib/ghostnode/cloud.d
CLOUD_RCLONE_CONF=$CONF_DIR/rclone.conf
CLOUD_BACKUP_DIR=/var/backups/ghostnode
CLOUD_BIN=/usr/local/bin/rclone
CLOUD_UPLOADER=/usr/local/sbin/ghostnode-cloud-upload
CLOUD_RECIPIENTS=${BACKUP_RECIPIENTS:-$CONF_DIR/backup-recipients.txt}
CLOUD_MAX_AGE=172800                       # „check“ warnt, wenn die letzte erfolgreiche Cloud-Kopie älter ist (2 Tage)
CLOUD_CONF_VARS=(CLOUD_ENABLED CLOUD_REMOTE CLOUD_TYPE CLOUD_DIR CLOUD_KEEP CLOUD_BWLIMIT CLOUD_LOCK_DAYS CLOUD_HOST CLOUD_USER CLOUD_PORT)   # HOST/USER/PORT nur zur Anzeige (ohne Geheimnisse)
CLOUD_KEYS_D=$CONF_DIR/cloud-keys            # „cloud neu --typ=sftp“: je Ziel ein eigener ed25519-Schlüssel (0700/0600, nur root)
CO_TYP=; CO_HOST=; CO_USER=; CO_PORT=; CO_DIR=; CO_KEEP=; CO_BW=; CO_LOCK=; CO_ENDPOINT=; CO_REGION=; CO_AN=; CO_STDIN=0   # Optionen für neu/aendern
CLOUD_WIPE=0
CLOUD_NAME=; CLOUD_CONF=; CLOUD_STATUS=; CLOUD_CLIENT=   # aktuelles Ziel (cloud_use NAME)

cloud_say() { echo "  $*"; }
cloud_err() { echo "  ✖ $*" >&2; }
cloud_mask() { sed -E "s/(pass(wor[dt])?|passwd|secret|token|key|signature|sig|credential)([^=:]{0,40}[=:] *)([\"']?)[^ \"',;&]{6,}/\1\3\4•••/Ig"; }
cloud_name_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$ ]]; }
cloud_use() {   # cloud_use NAME – Ziel wählen (Pfade für Einstellungen und Ergebnis)
    cloud_name_ok "${1:-}" || { cloud_err "Name des Ziels ungültig: „${1:-}“ (Buchstaben, Ziffern, _ -; höchstens 32 Zeichen)"; return 1; }
    CLOUD_NAME=$1; CLOUD_CONF=$CLOUD_CONF_D/$1.conf; CLOUD_STATUS=$CLOUD_STATUS_D/$1.status; CLOUD_CLIENT=
}
cloud_load() {   # Einstellungen des aktuellen Ziels lesen – nur bekannte Schlüssel, die Datei wird nie als Script ausgeführt
    CLOUD_ENABLED=0; CLOUD_REMOTE=; CLOUD_TYPE=; CLOUD_DIR=ghostnode-backups; CLOUD_KEEP=14; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=0; CLOUD_HOST=; CLOUD_USER=; CLOUD_PORT=
    [ -n "$CLOUD_CONF" ] && [ -r "$CLOUD_CONF" ] || return 0
    local line re="^(CLOUD_[A-Z_]+)='([^']*)'\$"
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ $re ]] || continue
        case " ${CLOUD_CONF_VARS[*]} " in *" ${BASH_REMATCH[1]} "*) printf -v "${BASH_REMATCH[1]}" '%s' "${BASH_REMATCH[2]}" ;; esac
    done < "$CLOUD_CONF"
    return 0
}
cloud_save() {   # Einstellungen des aktuellen Ziels schreiben (0640, ohne Geheimnisse)
    [ -n "$CLOUD_CONF" ] || return 1
    mkdir -p "$(dirname "$CLOUD_CONF")" && chmod 750 "$(dirname "$CLOUD_CONF")" 2>/dev/null
    save_kv "$CLOUD_CONF" "${CLOUD_CONF_VARS[@]}" && chmod 640 "$CLOUD_CONF"
}
cloud_migrate() {   # bis 9.5: /etc/ghostnode/cloud.conf → Ziel „1“ (einmalig; Ergebnis kopiert, alte Datei bleibt als cloud.conf.vor-9.6)
    [ -f "$CLOUD_OLD_CONF" ] || return 0
    local bak="$CLOUD_OLD_CONF.vor-9.6"
    if [ ! -e "$CLOUD_CONF_D/1.conf" ]; then
        ( CLOUD_CONF=$CLOUD_OLD_CONF; cloud_load; CLOUD_LOCK_DAYS=0; CLOUD_CONF=$CLOUD_CONF_D/1.conf; cloud_save ) || { cloud_err "Cloud-Kopie: Übernahme von $CLOUD_OLD_CONF fehlgeschlagen."; return 1; }
        if [ -f "$CLOUD_OLD_STATUS" ] && [ ! -e "$CLOUD_STATUS_D/1.status" ]; then
            mkdir -p "$CLOUD_STATUS_D" && cp -p "$CLOUD_OLD_STATUS" "$CLOUD_STATUS_D/1.status" && chmod 640 "$CLOUD_STATUS_D/1.status"
        fi
        cloud_say "Cloud-Kopie: bisherige Einrichtung als Ziel „1“ übernommen (alte Datei bleibt als ${bak##*/})."
    else
        cloud_say "Cloud-Kopie: Ziel „1“ gibt es schon – alte $CLOUD_OLD_CONF wird nur umbenannt."
    fi
    [ -e "$bak" ] && bak="$bak.$(date +%s)"
    mv -f "$CLOUD_OLD_CONF" "$bak"
}
cloud_names() {   # eingerichtete Ziele (Name je Zeile, sortiert); übernimmt vorher eine alte cloud.conf
    cloud_migrate >&2 || true
    local f n
    for f in "$CLOUD_CONF_D"/*.conf; do
        [ -f "$f" ] || continue
        n=${f##*/}; n=${n%.conf}; cloud_name_ok "$n" && printf '%s\n' "$n"
    done | sort -V
}
cloud_enabled_names() { local n; while IFS= read -r n; do [ -n "$n" ] || continue; ( cloud_use "$n" && cloud_load && [ "$CLOUD_ENABLED" = 1 ] ) && echo "$n"; done < <(cloud_names); return 0; }
cloud_valid() {   # Einstellungen prüfen → 0 gültig, sonst Grund auf stderr
    [[ "$CLOUD_REMOTE" =~ ^[A-Za-z0-9_][A-Za-z0-9_.+@-]{0,63}$ ]] || { cloud_err "rclone-Zugang ungültig: „${CLOUD_REMOTE}“ (Buchstaben, Ziffern, _ . + @ -)"; return 1; }
    [[ "$CLOUD_DIR" =~ ^[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}$ ]] && [[ "/$CLOUD_DIR/" != *"/../"* && "/$CLOUD_DIR/" != *"/./"* && "$CLOUD_DIR" != */ && "$CLOUD_DIR" != *//* ]] \
        || { cloud_err "Ordner ungültig: „${CLOUD_DIR}“ (z. B. ghostnode-backups oder bucket/ordner)"; return 1; }
    [[ "$CLOUD_KEEP" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$CLOUD_KEEP" -le 365 ] || { cloud_err "Anzahl ungültig: „${CLOUD_KEEP}“ (1–365)"; return 1; }
    [ -z "$CLOUD_BWLIMIT" ] || [[ "$CLOUD_BWLIMIT" =~ ^[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?(:[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?)?$ ]] \
        || { cloud_err "Bandbreite ungültig: „${CLOUD_BWLIMIT}“ (z. B. 10M = 10 MiB/s, 4M:20M = hoch:runter; leer = unbegrenzt)"; return 1; }
    [[ "$CLOUD_LOCK_DAYS" =~ ^(0|[1-9][0-9]{0,3})$ ]] && [ "$CLOUD_LOCK_DAYS" -le 3650 ] || { cloud_err "Object-Lock-Tage ungültig: „${CLOUD_LOCK_DAYS}“ (0 = aus, sonst 1–3650)"; return 1; }
    [ -z "$CLOUD_TYPE" ] || [[ "$CLOUD_TYPE" =~ ^[a-z0-9_-]{1,32}$ ]] || CLOUD_TYPE=
    [ -z "${CLOUD_HOST:-}" ] || cloud_endpoint_ok "$CLOUD_HOST" || { cloud_err "Host ungültig: „${CLOUD_HOST}“"; return 1; }
    [ -z "${CLOUD_USER:-}" ] || cloud_user_ok "$CLOUD_USER" || { cloud_err "Benutzer ungültig: „${CLOUD_USER}“"; return 1; }
    [ -z "${CLOUD_PORT:-}" ] || cloud_port_ok "$CLOUD_PORT" || { cloud_err "Port ungültig: „${CLOUD_PORT}“ (1–65535)"; return 1; }
    return 0
}
cloud_host_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] && [[ "$1" != *..* ]]; }
cloud_port_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,4}$ ]] && [ "$1" -le 65535 ]; }
cloud_endpoint_ok() { local h=${1:-} p=; [[ "$h" == *:* ]] && { p=${h##*:}; h=${h%:*}; cloud_port_ok "$p" || return 1; }; cloud_host_ok "$h"; }   # HOST[:PORT]
cloud_user_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$ ]]; }
cloud_region_ok() { [[ "${1:-}" =~ ^[a-z0-9][a-z0-9-]{0,39}$ ]]; }
cloud_cred_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9+/=._~-]{8,128}$ ]]; }   # S3-Schlüssel-ID/-Geheimnis: keine Leer-, Anführungs-, Kommentarzeichen (INI)
cloud_rc() { "$CLOUD_BIN" --config "$CLOUD_RCLONE_CONF" "$@"; }
cloud_target() { printf '%s:%s' "$CLOUD_REMOTE" "$CLOUD_DIR"; }
cloud_is_backup() { [[ "$1" == ghostnode-*.tar.age && "$1" != */* ]]; }   # nur solche Dateien zeigt/löscht die Cloud-Kopie
cloud_newest() {   # neuestes lokales Backup (verschlüsselt oder nicht) → Pfad
    { find "$CLOUD_BACKUP_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null || true; } \
        | sort -k1,1n -k2 | tail -n 1 | cut -d' ' -f2-
}
cloud_is_age() {   # beginnt die Datei mit einem age-Kopf? (zweite Sperre neben der Endung)
    local h; h=$(head -c 34 "$1" 2>/dev/null | tr -d '\000' || true)
    [[ "$h" == "age-encryption.org/v1"* || "$h" == "-----BEGIN AGE ENCRYPTED FILE-----"* ]]
}
cloud_remote_info() {   # cloud_remote_info ZUGANG → CR_TYPE (drive, s3, sftp … oder ?) und CR_CLIENT (bei drive: eigen|standard)
    # liest „rclone config show“ nur hier in der Funktion aus – Tokens, Schlüssel und client_id verlassen sie nie
    CR_TYPE='?'; CR_CLIENT=
    local out t
    out=$(cloud_rc config show "$1" 2>/dev/null) || return 0
    t=$(sed -n 's/^type[[:space:]]*=[[:space:]]*\([A-Za-z0-9_-]*\)[[:space:]]*$/\1/p' <<<"$out" | head -n 1)
    [[ "$t" =~ ^[a-z0-9_-]{1,32}$ ]] && CR_TYPE=$t
    if [ "$CR_TYPE" = drive ]; then
        if grep -qE '^client_id[[:space:]]*=[[:space:]]*[^[:space:]]' <<<"$out"; then CR_CLIENT=eigen; else CR_CLIENT=standard; fi
    fi
    return 0
}
cloud_remote_type() { cloud_remote_info "$1"; echo "$CR_TYPE"; }
cloud_client_hint() {   # Hinweis, wenn ein Google-Drive-Ziel die Standard-client_id von rclone nutzt (der Wert selbst wird nie gezeigt)
    echo "Ziel „$CLOUD_NAME“ (Google Drive) nutzt die Standard-client_id von rclone – sie wird 2026 abgeschaltet. Eigenen Client anlegen (Desktop-App, Bereich drive.file): server/ROOTSERVER.md → Cloud-Kopie, dann: ghostnode cloud einrichten $CLOUD_NAME"
}
cloud_last() {   # Ergebnis lesen → CL_TIME CL_RC CL_FILE CL_SIZE CL_COUNT CL_OK CL_MSG CL_TOTAL CL_CLIENT CL_LOCK (nur bekannte Schlüssel, Zahlen geprüft)
    CL_TIME=0; CL_RC=; CL_FILE=; CL_SIZE=0; CL_COUNT=; CL_OK=0; CL_MSG=; CL_TOTAL=; CL_CLIENT=; CL_LOCK=0
    [ -n "$CLOUD_STATUS" ] && [ -r "$CLOUD_STATUS" ] || return 0
    local k v
    while IFS='=' read -r k v; do
        case "$k" in
            time) [[ "$v" =~ ^[0-9]{1,12}$ ]] && CL_TIME=$v ;;
            rc) [[ "$v" =~ ^[0-9]{1,3}$ ]] && CL_RC=$v ;;
            size) [[ "$v" =~ ^[0-9]{1,15}$ ]] && CL_SIZE=$v ;;
            count) [[ "$v" =~ ^[0-9]{1,6}$ ]] && CL_COUNT=$v ;;
            ok_time) [[ "$v" =~ ^[0-9]{1,12}$ ]] && CL_OK=$v ;;
            total) [[ "$v" =~ ^[0-9]{1,18}$ ]] && CL_TOTAL=$v ;;
            client) [[ "$v" =~ ^(eigen|standard)$ ]] && CL_CLIENT=$v ;;
            lock_days) [[ "$v" =~ ^[0-9]{1,4}$ ]] && CL_LOCK=$v ;;
            file) CL_FILE=${v:0:120} ;;
            msg) CL_MSG=${v:0:300} ;;
        esac
    done < "$CLOUD_STATUS"
    return 0
}
cloud_status_write() {   # cloud_status_write CODE DATEI GRÖSSE ANZAHL MELDUNG [GESAMTGRÖSSE] – letzter Erfolg, Anzahl, Gesamtgröße bleiben bei Fehlern
    local okt cnt tot msg d
    cloud_last; okt=$CL_OK; cnt=${4:-$CL_COUNT}; tot=${6:-$CL_TOTAL}
    [ "$1" = 0 ] && okt=$(date +%s)
    msg=$(printf '%s' "${5:-}" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cloud_mask | cut -c1-300 || true)
    d=$(dirname "$CLOUD_STATUS"); [ -d "$d" ] || mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "size=${3:-0}"; echo "count=${cnt}"; echo "ok_time=${okt:-0}"
      echo "total=${tot}"; echo "client=${CLOUD_CLIENT:-$CL_CLIENT}"; echo "lock_days=${CLOUD_LOCK_DAYS:-0}"; echo "msg=$msg"; } > "$CLOUD_STATUS.tmp" \
        && chmod 640 "$CLOUD_STATUS.tmp" && mv -f "$CLOUD_STATUS.tmp" "$CLOUD_STATUS"
}
cloud_ready() {   # aktuelles Ziel eingerichtet + rclone + Zugang da? (für test/liste/jetzt)
    cloud_load
    [ -n "$CLOUD_CONF" ] && [ -f "$CLOUD_CONF" ] || { cloud_err "Ziel „${CLOUD_NAME:-?}“ ist nicht eingerichtet – zuerst: ghostnode cloud einrichten ${CLOUD_NAME}"; return 1; }
    cloud_valid || return 1
    [ -x "$CLOUD_BIN" ] || { cloud_err "rclone fehlt ($CLOUD_BIN) – ghostnode cloud einrichten oder ghostnode update"; return 1; }
    [ -s "$CLOUD_RCLONE_CONF" ] || { cloud_err "Zugang fehlt ($CLOUD_RCLONE_CONF) – ghostnode cloud einrichten"; return 1; }
    return 0
}
cloud_prune() {   # nur ghostnode-*.tar.age im Zielordner; die neuesten CLOUD_KEEP bleiben → CLOUD_COUNT, CLOUD_DELETED, CLOUD_TOTAL, CLOUD_LOCKED
    # S3 Object Lock (CLOUD_LOCK_DAYS > 0): nie löschen, was jünger als Sperrtage + 1 ist oder dessen Alter unbekannt ist
    local list t s p ts n=0 del=0 tot=0 tgt now lock; tgt=$(cloud_target); now=$(date +%s)
    lock=${CLOUD_LOCK_DAYS:-0}; [[ "$lock" =~ ^[0-9]{1,4}$ ]] || lock=0
    CLOUD_COUNT=; CLOUD_DELETED=0; CLOUD_TOTAL=; CLOUD_LOCKED=0
    list=$(cloud_rc lsf --files-only --format tsp --separator '|' "$tgt" 2>&1) || { CLOUD_ERR=$(printf '%s\n' "$list" | tail -n 2 | cloud_mask || true); return 1; }
    while IFS='|' read -r t s p; do
        cloud_is_backup "$p" || continue
        [[ "$s" =~ ^[0-9]{1,15}$ ]] || s=0
        n=$((n + 1))
        if [ "$n" -le "$CLOUD_KEEP" ]; then tot=$((tot + s)); continue; fi
        if [ "$lock" -gt 0 ]; then
            ts=; [ -n "$t" ] && ts=$(date -d "$t" +%s 2>/dev/null || true)
            if ! [[ "$ts" =~ ^[0-9]{1,12}$ ]] || [ $((now - ts)) -le $(( (lock + 1) * 86400 )) ]; then
                CLOUD_LOCKED=$((CLOUD_LOCKED + 1)); tot=$((tot + s)); continue
            fi
        fi
        if cloud_rc deletefile "$tgt/$p" >/dev/null 2>&1; then del=$((del + 1)); else cloud_err "Altes Backup in der Cloud ließ sich nicht löschen: $p"; tot=$((tot + s)); fi
    done < <(printf '%s\n' "$list" | sort -t'|' -k1,1r -k3,3r)
    CLOUD_COUNT=$((n - del)); CLOUD_DELETED=$del; CLOUD_TOTAL=$tot
    return 0
}
cloud_upload() {   # neuestes verschlüsseltes Backup ins aktuelle Ziel → 0 ok, 1 Fehler, 2 abgelehnt (unverschlüsselt/keins), 4 ausgeschaltet
    cloud_load
    if [ "$CLOUD_ENABLED" != 1 ]; then cloud_say "Ziel „$CLOUD_NAME“ ist aus – übersprungen (einschalten: ghostnode cloud an $CLOUD_NAME)"; return 4; fi
    if ! cloud_ready; then cloud_status_write 1 "" 0 "" "nicht bereit (Einstellungen, rclone oder Zugang fehlen)"; return 1; fi
    cloud_remote_info "$CLOUD_REMOTE"; CLOUD_CLIENT=$CR_CLIENT
    [ "$CLOUD_CLIENT" = standard ] && cloud_err "WARNUNG: $(cloud_client_hint)"
    local f name size out rs tgt bw=()
    f=$(cloud_newest); name=${f##*/}; tgt=$(cloud_target)
    if [ -z "$f" ]; then cloud_err "Kein Backup in $CLOUD_BACKUP_DIR – zuerst: ghostnode backup"; cloud_status_write 2 "" 0 "" "kein Backup gefunden"; return 2; fi
    if [[ "$name" != *.tar.age ]] || ! cloud_is_age "$f"; then
        cloud_err "WARNUNG: Das neueste Backup ($name) ist NICHT verschlüsselt – es wird nicht in die Cloud geladen."
        cloud_err "         Öffentlichen age-Schlüssel in $CLOUD_RECIPIENTS eintragen (server/SECURITY.md), dann: ghostnode backup"
        cloud_status_write 2 "$name" 0 "" "abgelehnt: neuestes Backup ist unverschlüsselt"; return 2
    fi
    [[ "$name" =~ ^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar\.age$ ]] || { cloud_err "Unerwarteter Dateiname: $name"; cloud_status_write 2 "" 0 "" "abgelehnt: unerwarteter Dateiname"; return 2; }
    size=$(stat -c %s "$f")
    [ -n "$CLOUD_BWLIMIT" ] && bw=(--bwlimit "$CLOUD_BWLIMIT")
    # --immutable: eine schon vorhandene Datei gleichen Namens wird nie überschrieben (gleich = übersprungen, anders = Fehler)
    if ! out=$(cloud_rc copyto "$f" "$tgt/$name" --immutable --retries 3 --low-level-retries 10 --stats 0 ${bw[@]+"${bw[@]}"} 2>&1); then
        out=$(printf '%s\n' "$out" | grep -v '^[[:space:]]*$' | tail -n 3 | cloud_mask || true)
        cloud_err "Hochladen fehlgeschlagen: $name → $tgt"; [ -n "$out" ] && printf '%s\n' "$out" | sed 's/^/    /' >&2
        cloud_status_write 1 "$name" "$size" "" "Hochladen fehlgeschlagen: ${out##*$'\n'}"; return 1
    fi
    rs=$(cloud_rc lsf --files-only --format s "$tgt/$name" 2>/dev/null | head -n 1 || true)
    if [ "$rs" != "$size" ]; then
        cloud_err "Prüfung nach dem Hochladen: Größe in der Cloud „${rs:-fehlt}“ ≠ lokal $size – Backup gilt nicht als kopiert."
        cloud_status_write 1 "$name" "$size" "" "Größe in der Cloud stimmt nicht (${rs:-fehlt} statt $size)"; return 1
    fi
    if ! cloud_prune; then
        cloud_err "Alte Backups in der Cloud konnten nicht aufgeräumt werden: ${CLOUD_ERR:-}"
        cloud_status_write 0 "$name" "$size" "" "hochgeladen; Aufräumen fehlgeschlagen"
    else
        cloud_status_write 0 "$name" "$size" "$CLOUD_COUNT" "ok" "$CLOUD_TOTAL"
    fi
    local extra=${CLOUD_COUNT:+ · $CLOUD_COUNT Backups in der Cloud}
    [ "${CLOUD_DELETED:-0}" -gt 0 ] && extra="$extra · $CLOUD_DELETED alte gelöscht"
    [ "${CLOUD_LOCKED:-0}" -gt 0 ] && extra="$extra · $CLOUD_LOCKED noch gesperrt (Object Lock $CLOUD_LOCK_DAYS Tage)"
    cloud_say "✔ Cloud-Kopie „$CLOUD_NAME“: $name ($size Bytes) → $tgt$extra"
    return 0
}
cloud_each() {   # cloud_each FUNKTION [NAME] – ein Ziel oder alle, jedes in einer eigenen Subshell → höchster Code (4 nur, wenn alle aus sind)
    local fn=$1 one=${2:-} n rc worst=0 off=0 names=()
    if [ -n "$one" ]; then
        cloud_name_ok "$one" || { cloud_use "$one"; return 1; }
        cloud_migrate >&2 || true
        [ -f "$CLOUD_CONF_D/$one.conf" ] || { cloud_err "Ziel „$one“ gibt es nicht (vorhanden: $(cloud_names | tr '\n' ' ')) – anlegen: ghostnode cloud einrichten $one"; return 1; }
        names=("$one")
    else
        mapfile -t names < <(cloud_names)
    fi
    [ "${#names[@]}" -gt 0 ] && [ -n "${names[0]}" ] || { cloud_err "Keine Cloud-Kopie eingerichtet – zuerst: ghostnode cloud einrichten"; return 1; }
    for n in "${names[@]}"; do
        [ -z "$one" ] && [ "${#names[@]}" -gt 1 ] && echo "── Ziel „$n“"
        rc=0; ( cloud_use "$n" && "$fn" ) || rc=$?
        if [ "$rc" = 4 ]; then off=$((off + 1)); continue; fi
        [ "$rc" -gt "$worst" ] && worst=$rc
    done
    [ "$worst" = 0 ] && [ "$off" -gt 0 ] && [ "$off" = "${#names[@]}" ] && return 4
    return "$worst"
}
cloud_auto_one() { cloud_load; [ "$CLOUD_ENABLED" = 1 ] || return 0; cloud_upload; }
cloud_auto() {   # vom täglichen Backup: nur nach Erfolg (0, oder 3 = nur der Spiegel in die alte MySQL fehlte), alle eingeschalteten Ziele
    case "${1:-}" in 0|3) ;; *) cloud_say "Cloud-Kopie übersprungen (Backup-Code ${1:-?})."; return 0 ;; esac
    [ -n "$(cloud_enabled_names)" ] || return 0
    cloud_each cloud_auto_one
}
cloud_uploader_script() {   # eigenständiges Script für das tägliche Backup – dieselben Funktionen wie „ghostnode cloud jetzt“
    local v
    echo '#!/bin/bash'
    echo '# erzeugt von ghostnode-root.sh (Block gn-cloud) – lädt das neueste VERSCHLÜSSELTE Backup in alle eingeschalteten Cloud-Ziele (rclone).'
    echo '# Aufruf: ghostnode-cloud-upload [--auto CODE | --ziel NAME]   (von Hand besser: ghostnode cloud jetzt [NAME])'
    echo 'set -uo pipefail'
    echo 'umask 077'
    for v in CLOUD_OLD_CONF CLOUD_OLD_STATUS CLOUD_CONF_D CLOUD_STATUS_D CLOUD_RCLONE_CONF CLOUD_BACKUP_DIR CLOUD_BIN CLOUD_RECIPIENTS; do printf '%s=%q\n' "$v" "${!v}"; done
    echo 'CLOUD_NAME=; CLOUD_CONF=; CLOUD_STATUS=; CLOUD_CLIENT='
    declare -p CLOUD_CONF_VARS
    echo 'die() { echo "  ✖ $*" >&2; exit 1; }'
    declare -f save_kv cloud_say cloud_err cloud_mask cloud_name_ok cloud_use cloud_load cloud_save cloud_migrate cloud_names cloud_enabled_names \
        cloud_valid cloud_host_ok cloud_port_ok cloud_endpoint_ok cloud_user_ok cloud_rc cloud_target cloud_is_backup cloud_newest cloud_is_age cloud_remote_info cloud_client_hint cloud_last \
        cloud_status_write cloud_ready cloud_prune cloud_upload cloud_each cloud_auto_one cloud_auto
    echo 'case "${1:-}" in --auto) cloud_auto "${2:-}" ;; --ziel) cloud_each cloud_upload "${2:-}" ;; *) cloud_each cloud_upload ;; esac'
}
cloud_install_uploader() {
    local tmp="$CLOUD_UPLOADER.tmp"
    mkdir -p "$(dirname "$CLOUD_UPLOADER")"
    cloud_uploader_script > "$tmp" && bash -n "$tmp" && chmod 700 "$tmp" && mv -f "$tmp" "$CLOUD_UPLOADER" || { rm -f "$tmp"; return 1; }
}
cloud_backup_hook() {   # Zeilen am Ende von ghostnode-backup (wörtlich eingefügt): nur nach erfolgreichem Backup; der Code bleibt der des Backups
    local up; up=$(printf '%q' "$CLOUD_UPLOADER")
    cat <<EOF
GN_RC=\${SPIEGEL_FEHLER:-0}
# optionale Cloud-Kopie („ghostnode cloud einrichten“): nur verschlüsselte Backups, nur eingeschaltete Ziele – Fehler ändern den Backup-Code nicht
if [ -x $up ]; then $up --auto "\$GN_RC" || echo "WARNUNG: Cloud-Kopie fehlgeschlagen (mindestens ein Ziel) – Details: ghostnode cloud status" >&2; fi
exit "\$GN_RC"
EOF
}

# rclone: feste Version, SHA-256 der offiziellen ZIP (fail closed – bei falscher Prüfsumme bleibt alles, wie es war)
cloud_arch() { case "$(uname -m)" in x86_64|amd64) echo amd64 ;; aarch64|arm64) echo arm64 ;; *) return 1 ;; esac; }
cloud_pin_sum() {   # cloud_pin_sum ARCH → eingetragene Prüfsumme (sonst Fehler, z. B. bei „TODO“)
    local s=
    case "$1" in amd64) s=${RCLONE_SHA256_AMD64:-} ;; arm64) s=${RCLONE_SHA256_ARM64:-} ;; esac
    [[ "${RCLONE_VERSION:-}" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ && "$s" =~ ^[0-9a-f]{64}$ ]] || return 1
    echo "$s"
}
cloud_download() { curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m 600 -o "$2" "$1"; }
cloud_rclone_ok() { [ -x "$CLOUD_BIN" ] && [ "$("$CLOUD_BIN" version 2>/dev/null | head -n 1 || true)" = "rclone $RCLONE_VERSION" ]; }
cloud_rclone_install() {   # → 0 installiert/aktuell, 1 Fehler (nichts verändert)
    cloud_rclone_ok && return 0
    local a sum w base
    a=$(cloud_arch) || { cloud_err "Prozessor $(uname -m) wird nicht unterstützt (rclone hier nur für amd64/arm64)."; return 1; }
    sum=$(cloud_pin_sum "$a") || { cloud_err "rclone ist nicht fest eingetragen (RCLONE_VERSION / RCLONE_SHA256_* oben im Script) – Installation verweigert."; return 1; }
    command -v unzip >/dev/null 2>&1 || { declare -F install_quiet >/dev/null && install_quiet unzip; } || { cloud_err "unzip fehlt."; return 1; }
    base="rclone-$RCLONE_VERSION-linux-$a"; w=$(mktemp -d)
    if ! cloud_download "https://github.com/rclone/rclone/releases/download/$RCLONE_VERSION/$base.zip" "$w/rclone.zip"; then
        rm -rf "$w"; cloud_err "Download von rclone $RCLONE_VERSION fehlgeschlagen."; return 1
    fi
    if ! echo "$sum  $w/rclone.zip" | sha256sum -c --quiet - >/dev/null 2>&1; then
        rm -rf "$w"; cloud_err "Prüfsumme von rclone stimmt nicht (erwartet $sum) – abgebrochen, nichts verändert."; return 1
    fi
    if ! unzip -q -o "$w/rclone.zip" "$base/rclone" -d "$w" >/dev/null 2>&1 || [ ! -s "$w/$base/rclone" ]; then
        rm -rf "$w"; cloud_err "rclone-ZIP ist unvollständig."; return 1
    fi
    mkdir -p "$(dirname "$CLOUD_BIN")"
    install -m 755 "$w/$base/rclone" "$CLOUD_BIN.new" && chown root:root "$CLOUD_BIN.new" 2>/dev/null; mv -f "$CLOUD_BIN.new" "$CLOUD_BIN"
    rm -rf "$w"
    cloud_rclone_ok || { cloud_err "rclone meldet eine andere Version als $RCLONE_VERSION."; return 1; }
    return 0
}
cloud_when() { if [ "${1:-0}" -gt 0 ]; then date -d "@$1" '+%d.%m.%Y %H:%M'; else echo "noch nie"; fi; }
cloud_size() { if [[ "${1:-}" =~ ^[0-9]+$ ]]; then numfmt --to=iec --suffix=B "$1" 2>/dev/null || echo "$1 B"; else echo "–"; fi; }

cloud_targets() {   # ghostnode cloud ziele – kurze Übersicht aller Ziele (ohne rclone-Aufruf, ohne Geheimnisse)
    local n names
    names=$(cloud_names)
    echo "Cloud-Ziele der Backups"
    if [ -z "$names" ]; then echo "  keine – anlegen: ghostnode cloud einrichten (Google Drive, OneDrive, Dropbox, S3/B2, Hetzner Storage Box …)"; return 0; fi
    printf '  %-12s %-4s %-9s %-34s %-9s %-17s %s\n' Name an? Typ "Zugang:Ordner" Behalten "Letzter Erfolg" "In der Cloud"
    while IFS= read -r n; do
        ( cloud_use "$n" && cloud_load && cloud_last
          printf '  %-12s %-4s %-9s %-34s %-9s %-17s %s\n' "$n" "$([ "$CLOUD_ENABLED" = 1 ] && echo an || echo aus)" "${CLOUD_TYPE:-?}" \
              "$(cloud_target)" "$CLOUD_KEEP" "$(cloud_when "$CL_OK")" "${CL_COUNT:-–} · $(cloud_size "$CL_TOTAL")" )
    done <<<"$names"
    echo "  Einzelheiten: ghostnode cloud status NAME · neues Ziel: ghostnode cloud einrichten NAME"
}
cloud_status_one() {   # Status des aktuellen Ziels
    cloud_load
    local typ="${CLOUD_TYPE:-?}"
    CR_CLIENT=
    if [ -x "$CLOUD_BIN" ] && [ -s "$CLOUD_RCLONE_CONF" ] && [ -n "$CLOUD_REMOTE" ]; then cloud_remote_info "$CLOUD_REMOTE"; typ=$CR_TYPE; fi
    echo "Ziel „$CLOUD_NAME“"
    echo "  Zustand:      $([ "$CLOUD_ENABLED" = 1 ] && echo "an (täglich nach dem Backup um 03:17)" || echo aus)"
    echo "  Ziel:         $CLOUD_REMOTE:$CLOUD_DIR (Typ: $typ)"
    echo "  Aufbewahren:  die neuesten $CLOUD_KEEP · Bandbreite: ${CLOUD_BWLIMIT:-unbegrenzt}$([ "${CLOUD_LOCK_DAYS:-0}" -gt 0 ] && echo " · Object Lock: $CLOUD_LOCK_DAYS Tage (jüngere Backups werden nie gelöscht)")"
    cloud_last
    if [ "${CL_TIME:-0}" -gt 0 ]; then
        echo "  Letzter Lauf: $(cloud_when "$CL_TIME") · $([ "$CL_RC" = 0 ] && echo ok || echo "FEHLER (Code $CL_RC)")${CL_FILE:+ · $CL_FILE}${CL_MSG:+ · $CL_MSG}"
        echo "  Letzter Erfolg: $(cloud_when "$CL_OK")${CL_COUNT:+ · $CL_COUNT Backups in der Cloud}${CL_TOTAL:+ · $(cloud_size "$CL_TOTAL") gesamt}"
    else echo "  Letzter Lauf: noch keiner (jetzt: ghostnode cloud jetzt $CLOUD_NAME)"; fi
    [ "${CR_CLIENT:-$CL_CLIENT}" = standard ] && echo "  ⚠ $(cloud_client_hint)"
    case "$typ" in s3|b2) [ "${CLOUD_LOCK_DAYS:-0}" -gt 0 ] || echo "  Tipp: Object Lock im Bucket schützt die Backups auch bei gestohlenem Zugang – Tage eintragen mit: ghostnode cloud einrichten $CLOUD_NAME" ;; esac
    return 0
}
cloud_status() {   # ghostnode cloud status [NAME]
    echo "Cloud-Kopie der Backups"
    local names ver; names=$(cloud_names)
    if [ -z "$names" ]; then echo "  nicht eingerichtet – ghostnode cloud einrichten (Google Drive, OneDrive, Dropbox, S3/B2, Hetzner Storage Box …)"; return 0; fi
    ver=$( { [ -x "$CLOUD_BIN" ] && "$CLOUD_BIN" version 2>/dev/null | head -n 1; } || true)
    echo "  rclone:       ${ver:-fehlt} (fest: $RCLONE_VERSION) · Zugang: $([ -s "$CLOUD_RCLONE_CONF" ] && echo "$CLOUD_RCLONE_CONF (nur root)" || echo fehlt)"
    [ -s "$CLOUD_RECIPIENTS" ] || echo "  ⚠ Backups sind unverschlüsselt – die Cloud-Kopie lehnt sie ab, bis ein age-Schlüssel in $CLOUD_RECIPIENTS steht."
    echo
    cloud_each cloud_status_one "${1:-}"
}
cloud_check() {   # für „ghostnode check“ (nur Warnungen, keine Fehler) – je Ziel
    local n names on=0 now; names=$(cloud_names); now=$(date +%s)
    [ -n "$names" ] || return 0
    while IFS= read -r n; do
        cloud_use "$n" || continue; cloud_load
        if [ "$CLOUD_ENABLED" != 1 ]; then ok "Cloud-Kopie „$n“ ist aus (an: ghostnode cloud an $n)"; continue; fi
        on=$((on + 1)); cloud_last
        if [ "${CL_OK:-0}" -gt 0 ] && [ $((now - CL_OK)) -le "$CLOUD_MAX_AGE" ]; then
            ok "Cloud-Kopie „$n“: zuletzt erfolgreich $(cloud_when "$CL_OK") → $CLOUD_REMOTE:$CLOUD_DIR${CL_COUNT:+ ($CL_COUNT Backups)}"
        else
            warn "Cloud-Kopie „$n“: letzte erfolgreiche $(cloud_when "$CL_OK") – älter als 2 Tage${CL_MSG:+ (zuletzt: $CL_MSG)}. Prüfen: ghostnode cloud test $n"
        fi
        [ "$CL_CLIENT" = standard ] && warn "$(cloud_client_hint)"
    done <<<"$names"
    [ "$on" -gt 0 ] && [ ! -x "$CLOUD_BIN" ] && warn "Cloud-Kopie: rclone fehlt – ghostnode update"
    return 0
}
cloud_test() {   # Verbindungstest des aktuellen Ziels: kleine Testdatei hochladen, zurücklesen, vergleichen, löschen
    cloud_ready || return 1
    local w name tgt rc=0
    w=$(mktemp -d); tgt=$(cloud_target); name="ghostnode-verbindungstest-$(date +%s)-$RANDOM.txt"
    printf 'GhostNode Verbindungstest %s %s\n' "$(date -u +%FT%TZ)" "$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')" > "$w/$name"
    echo "Verbindungstest „$CLOUD_NAME“ → $tgt"
    if ! cloud_rc copyto "$w/$name" "$tgt/$name" --stats 0 >/dev/null 2>"$w/err"; then cloud_err "Hochladen fehlgeschlagen: $(tail -n 2 "$w/err" | cloud_mask | tr '\n' ' ')"; rc=1
    elif ! cloud_rc cat "$tgt/$name" > "$w/back" 2>"$w/err" || ! cmp -s "$w/$name" "$w/back"; then cloud_err "Zurücklesen fehlgeschlagen oder Inhalt anders."; rc=1
    else cloud_say "✔ hochladen und zurücklesen ok"; fi
    if cloud_rc deletefile "$tgt/$name" >/dev/null 2>&1; then [ "$rc" = 0 ] && cloud_say "✔ Testdatei wieder gelöscht"
    elif [ "$rc" = 0 ]; then cloud_err "Testdatei ließ sich nicht löschen ($name) – fehlt das Recht zum Löschen? Dann räumt die Cloud-Kopie alte Backups nicht auf."; rc=1; fi
    rm -rf "$w"
    cloud_remote_info "$CLOUD_REMOTE"; [ "$CR_CLIENT" = standard ] && cloud_err "WARNUNG: $(cloud_client_hint)"
    return $rc
}
cloud_list() {   # Backups im aktuellen Ziel (nur ghostnode-*.tar.age); Ergebnis auch für die Zentrale (<name>.list: Zeit|Größe|Name, ohne Geheimnisse)
    cloud_ready || return 1
    local out t s p n=0 tgt lst; tgt=$(cloud_target)
    out=$(cloud_rc lsf --files-only --format tsp --separator '|' "$tgt" 2>&1) || { cloud_err "Liste fehlgeschlagen: $(printf '%s' "$out" | tail -n 2 | cloud_mask | tr '\n' ' ')"; return 1; }
    echo "Backups in $tgt (Ziel „$CLOUD_NAME“, neueste zuerst):"
    lst="$CLOUD_STATUS_D/$CLOUD_NAME.list"; mkdir -p "$CLOUD_STATUS_D"; : > "$lst.tmp"; chmod 640 "$lst.tmp"
    while IFS='|' read -r t s p; do
        cloud_is_backup "$p" || continue
        [[ "$p" =~ ^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar\.age$ ]] || continue
        [[ "$s" =~ ^[0-9]{1,15}$ ]] || s=0
        [[ "$t" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || t=
        n=$((n + 1)); printf '  %-40s %10s  %s\n' "$p" "$(cloud_size "$s")" "$t"
        [ "$n" -le 200 ] && printf '%s|%s|%s\n' "$t" "$s" "$p" >> "$lst.tmp"
    done < <(printf '%s\n' "$out" | sort -t'|' -k1,1r -k3,3r)
    mv -f "$lst.tmp" "$lst"
    [ "$n" -gt 0 ] || echo "  (noch keine)"
    echo "  $n Backup(s) · zurückholen: rclone --config $CLOUD_RCLONE_CONF copy \"$tgt/NAME\" /root/  · entschlüsseln nur auf deinem PC: age -d -i schluessel.txt NAME > backup.tar"
    return 0
}
cloud_next_name() { local i=1; while [ -e "$CLOUD_CONF_D/$i.conf" ]; do i=$((i + 1)); done; echo "$i"; }
cloud_setup() {   # nur im Terminal: rclone einrichten (Zugang), dann Ziel NAME (neu oder ändern): Zugang, Ordner, Anzahl, Bandbreite, Object Lock
    [ -t 0 ] || die "„ghostnode cloud einrichten“ nur direkt im Terminal (Eingaben nötig)."
    local names name r
    names=$(cloud_names)
    name=${1:-}
    if [ -z "$name" ]; then
        if [ -z "$names" ]; then name=1
        else
            echo "  Vorhandene Ziele: $(tr '\n' ' ' <<<"$names")"
            read -r -p "  Welches Ziel ändern – oder Name für ein neues Ziel? [$(cloud_next_name)]: " name; name=${name:-$(cloud_next_name)}
        fi
    fi
    cloud_use "$name" || die "Name ungültig – nichts verändert."
    cloud_load
    step "Cloud-Kopie der Backups einrichten – Ziel „$CLOUD_NAME“$([ -f "$CLOUD_CONF" ] && echo " (ändern)" || echo " (neu)")"
    cloud_rclone_install || die "rclone konnte nicht installiert werden – nichts verändert."
    ok "rclone $RCLONE_VERSION ($CLOUD_BIN)"
    mkdir -p "$(dirname "$CLOUD_RCLONE_CONF")"
    [ -f "$CLOUD_RCLONE_CONF" ] || ( umask 077; : > "$CLOUD_RCLONE_CONF" )
    chown root:root "$CLOUD_RCLONE_CONF" 2>/dev/null || true; chmod 600 "$CLOUD_RCLONE_CONF"
    cat <<EOF

  Gleich startet „rclone config“ (Zugänge landen nur in $CLOUD_RCLONE_CONF, 0600, nur root – alle Ziele teilen sich die Datei):
    n = neuer Zugang (Name z. B. gdrive, hetzner-s3, storagebox) · vorhandenen Zugang behalten: q
  Google Drive – mit EIGENEM Client (die Standard-client_id von rclone wird 2026 abgeschaltet):
    Google Cloud Console → Projekt → „Google Drive API“ aktivieren → OAuth-Zustimmungsbildschirm (extern, Bereich
    …/auth/drive.file, App veröffentlichen) → Anmeldedaten → OAuth-Client „Desktop-App“. client_id und client_secret bei rclone
    eintragen, scope = drive.file. „Use web browser …?“ mit n beantworten; auf deinem PC (mit Browser):
    rclone authorize "drive" "CLIENT_ID" "CLIENT_SECRET"  – den Token-Block hier einfügen. OneDrive/Dropbox genauso („onedrive“/„dropbox“).
  Hetzner Object Storage (S3): Typ s3, Provider „Hetzner“ (fehlt er in der Liste: „Other“), Endpoint z. B. fsn1.your-objectstorage.com,
    Schlüssel nur für diesen Bucket. Object Lock beim Anlegen des Buckets einschalten – die Tage fragt dieses Script gleich.
  Hetzner Storage Box: Typ sftp, Host uNNNNN.your-storagebox.de, Port 23, Benutzer uNNNNN, SSH-Schlüssel statt Passwort
    (vorher einmal: ssh-copy-id -p 23 -s uNNNNN@uNNNNN.your-storagebox.de).
  Die Backups sind schon mit age verschlüsselt – ein zusätzliches „crypt“-Ziel ist nicht nötig.

EOF
    cloud_rc config || warn "rclone config wurde mit Fehler beendet."
    chmod 600 "$CLOUD_RCLONE_CONF" 2>/dev/null || true
    local remotes first
    remotes=$(cloud_rc listremotes 2>/dev/null | sed 's/:$//' || true)
    [ -n "$remotes" ] || die "Kein Zugang angelegt – erneut: ghostnode cloud einrichten $CLOUD_NAME"
    first=${remotes%%$'\n'*}
    grep -qxF -- "$CLOUD_NAME" <<<"$remotes" && first=$CLOUD_NAME   # Zugang mit dem Namen des Ziels vorschlagen (sonst landet Enter beim ersten Zugang der Liste)
    [ -n "${CLOUD_REMOTE:-}" ] && ! grep -qxF -- "$CLOUD_REMOTE" <<<"$remotes" && CLOUD_REMOTE=""
    echo "  Vorhandene Zugänge: $(tr '\n' ' ' <<<"$remotes")"
    read -r -p "  Welcher Zugang für Ziel „$CLOUD_NAME“? [${CLOUD_REMOTE:-$first}]: " r; CLOUD_REMOTE=${r:-${CLOUD_REMOTE:-$first}}; CLOUD_REMOTE=${CLOUD_REMOTE%:}
    grep -qxF -- "$CLOUD_REMOTE" <<<"$remotes" || die "Zugang „$CLOUD_REMOTE“ gibt es nicht (vorhanden: $(tr '\n' ' ' <<<"$remotes"))."
    read -r -p "  Ordner im Ziel (bei S3/B2: bucket/ordner) [$CLOUD_DIR]: " r; CLOUD_DIR=${r:-$CLOUD_DIR}; CLOUD_DIR=${CLOUD_DIR#/}
    read -r -p "  Wie viele Backups in der Cloud behalten? [$CLOUD_KEEP]: " r; CLOUD_KEEP=${r:-$CLOUD_KEEP}
    read -r -p "  Bandbreite begrenzen (z. B. 10M; Enter = ${CLOUD_BWLIMIT:-unbegrenzt}, - = unbegrenzt): " r
    if [ "$r" = - ]; then CLOUD_BWLIMIT=; elif [ -n "$r" ]; then CLOUD_BWLIMIT=$r; fi
    cloud_remote_info "$CLOUD_REMOTE"; CLOUD_TYPE=$CR_TYPE; [ "$CLOUD_TYPE" = "?" ] && CLOUD_TYPE=
    case "$CLOUD_TYPE" in
        s3|b2) read -r -p "  Object Lock im Bucket – Sperrtage (0 = aus; alte Backups werden erst nach Sperrtage + 1 gelöscht) [$CLOUD_LOCK_DAYS]: " r
               CLOUD_LOCK_DAYS=${r:-$CLOUD_LOCK_DAYS} ;;
        *) CLOUD_LOCK_DAYS=0 ;;
    esac
    cloud_valid || die "Eingabe ungültig – nichts gespeichert."
    local other n
    other=$(while IFS= read -r n; do [ -n "$n" ] && [ "$n" != "$CLOUD_NAME" ] && ( cloud_use "$n" && cloud_load && [ "$(cloud_target)" = "$CLOUD_REMOTE:$CLOUD_DIR" ] ) && echo "$n"; done <<<"$names")
    [ -n "$other" ] && warn "Ziel „$other“ nutzt schon denselben Ordner $CLOUD_REMOTE:$CLOUD_DIR – beide räumen dort auf (anderen Ordner nehmen ist sicherer)."
    CLOUD_ENABLED=1; cloud_save || die "Einstellungen ließen sich nicht speichern ($CLOUD_CONF)."
    cloud_install_uploader || warn "Upload-Script ließ sich nicht schreiben ($CLOUD_UPLOADER)."
    ok "Gespeichert: Ziel „$CLOUD_NAME“ = $CLOUD_REMOTE:$CLOUD_DIR (Typ ${CLOUD_TYPE:-?}), behalten: $CLOUD_KEEP$([ "$CLOUD_LOCK_DAYS" -gt 0 ] && echo ", Object Lock $CLOUD_LOCK_DAYS Tage") – ab jetzt täglich nach dem Backup"
    [ "$CR_CLIENT" = standard ] && warn "$(cloud_client_hint)"
    if cloud_test; then ok "Verbindungstest bestanden"; else warn "Verbindungstest fehlgeschlagen – Zugang prüfen und erneut: ghostnode cloud test $CLOUD_NAME"; fi
    [ -s "$CLOUD_RECIPIENTS" ] || warn "Backups sind noch unverschlüsselt – die Cloud-Kopie lehnt sie ab, bis ein öffentlicher age-Schlüssel in $CLOUD_RECIPIENTS steht (server/SECURITY.md)."
    read -r -p "  Neuestes Backup jetzt in Ziel „$CLOUD_NAME“ hochladen? [j/N]: " r
    case "$r" in j|J|ja|y|yes) cloud_upload || true ;; esac
    return 0
}
cloud_on_one() {
    cloud_load
    [ -f "$CLOUD_CONF" ] || die "Ziel „$CLOUD_NAME“ ist nicht eingerichtet – zuerst: ghostnode cloud einrichten $CLOUD_NAME"
    cloud_valid || die "Einstellungen von „$CLOUD_NAME“ ungültig – ghostnode cloud einrichten $CLOUD_NAME"
    [ -s "$CLOUD_RCLONE_CONF" ] || die "Zugang fehlt ($CLOUD_RCLONE_CONF) – ghostnode cloud einrichten $CLOUD_NAME"
    CLOUD_ENABLED=1; cloud_save || die "Speichern fehlgeschlagen ($CLOUD_CONF)."
    ok "Cloud-Kopie „$CLOUD_NAME“ eingeschaltet ($CLOUD_REMOTE:$CLOUD_DIR)"
}
cloud_off_one() {
    cloud_load
    CLOUD_ENABLED=0; cloud_save || die "Speichern fehlgeschlagen ($CLOUD_CONF)."
    ok "Cloud-Kopie „$CLOUD_NAME“ ausgeschaltet – vorhandene Backups in der Cloud bleiben (wieder an: ghostnode cloud an $CLOUD_NAME)"
}
cloud_on() {   # ghostnode cloud an [NAME] – ohne Namen alle Ziele
    local rc=0
    cloud_each cloud_on_one "${1:-}" || rc=$?
    cloud_install_uploader || true
    return "$rc"
}
cloud_off() {   # ghostnode cloud aus [NAME] – ohne Namen alle Ziele; Zugang bleibt, außer mit --zugang-loeschen (alle Ziele, nur im Terminal, mit Bestätigung)
    local rc=0
    if [ -n "$(cloud_names)" ] || [ -n "${1:-}" ]; then cloud_each cloud_off_one "${1:-}" || rc=$?
    else echo "  Cloud-Kopie war nicht eingerichtet."; fi
    if [ "$CLOUD_WIPE" != 1 ]; then
        [ -f "$CLOUD_RCLONE_CONF" ] && echo "  Zugang bleibt in $CLOUD_RCLONE_CONF (löschen – gilt für alle Ziele: ghostnode cloud aus --zugang-loeschen)"
        return "$rc"
    fi
    [ -z "${1:-}" ] || die "--zugang-loeschen nur ohne Namen – der Zugang gilt für alle Ziele (ghostnode cloud aus --zugang-loeschen)."
    # Bestätigung: im Terminal „LÖSCHEN“ eintippen; aus der Zentrale (--yes über den Agent) hat die Webseite „LÖSCHEN“, Passwort + 2FA und ggf. den Server-Code geprüft
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "--zugang-loeschen nur direkt im Terminal (Bestätigung nötig) oder aus der Zentrale."
        [ -f "$CLOUD_RCLONE_CONF" ] || { echo "  Kein Zugang gespeichert."; return 0; }
        local a; read -r -p "  Zugang ($CLOUD_RCLONE_CONF mit Tokens/Schlüsseln, für ALLE Ziele) wirklich löschen? Zum Bestätigen LÖSCHEN eingeben: " a
        [ "$a" = "LÖSCHEN" ] || { echo "  Abgebrochen – Zugang bleibt."; return 0; }
    fi
    cloud_keys_wipe
    [ -f "$CLOUD_RCLONE_CONF" ] || { echo "  Kein Zugang gespeichert."; return 0; }
    shred -u "$CLOUD_RCLONE_CONF" 2>/dev/null || rm -f "$CLOUD_RCLONE_CONF"
    ok "Zugang gelöscht. Tipp: den Zugriff auch beim Anbieter widerrufen (z. B. Google-Konto → Sicherheit → Drittanbieter-Apps, S3-Schlüssel löschen)."
}
cloud_remove() {   # ghostnode cloud entfernen NAME – nur im Terminal, mit Bestätigung; die Datei wird nur umbenannt (nichts gelöscht)
    local name=${1:-} a stamp n used rem
    [ -n "$name" ] || die "Aufruf: ghostnode cloud entfernen NAME (Namen: ghostnode cloud ziele)"
    cloud_use "$name" || die "Name ungültig."
    cloud_migrate >&2 || true
    [ -f "$CLOUD_CONF" ] && [ ! -L "$CLOUD_CONF" ] || die "Ziel „$name“ gibt es nicht (vorhanden: $(cloud_names | tr '\n' ' '))."
    cloud_load; rem=$CLOUD_REMOTE
    echo "  Ziel „$name“: $(cloud_target) – wird nicht mehr beschickt. Backups in der Cloud bleiben$([ "$CLOUD_WIPE" = 1 ] && echo "; Zugang wird gelöscht" || echo " und der rclone-Zugang bleibt")."
    if [ "${YES:-0}" != 1 ]; then   # aus der Zentrale (--yes über den Agent): dort wurde der Name eingetippt + Passwort/2FA geprüft
        [ -t 0 ] || die "„ghostnode cloud entfernen“ nur direkt im Terminal (Bestätigung nötig) oder aus der Zentrale."
        read -r -p "  Zum Bestätigen den Namen des Ziels eingeben: " a
        [ "$a" = "$name" ] || { echo "  Abgebrochen – nichts verändert."; return 0; }
    fi
    stamp=$(date +%Y%m%d-%H%M%S)
    mv -f "$CLOUD_CONF" "$CLOUD_CONF.entfernt-$stamp" || die "Umbenennen fehlgeschlagen."
    [ -f "$CLOUD_STATUS" ] && mv -f "$CLOUD_STATUS" "$CLOUD_STATUS.entfernt-$stamp"
    ok "Ziel „$name“ entfernt (Einstellungen bleiben als ${CLOUD_CONF##*/}.entfernt-$stamp)."
    used=$(while IFS= read -r n; do [ -n "$n" ] && ( cloud_use "$n" && cloud_load && [ "$CLOUD_REMOTE" = "$rem" ] ) && echo "$n"; done < <(cloud_names))
    if [ "$CLOUD_WIPE" = 1 ]; then cloud_forget_access "$name" "$rem" "$used"
    elif [ -z "$used" ]; then echo "  Zugang „$rem“ nutzt kein anderes Ziel mehr – löschen, falls nicht mehr gebraucht: ghostnode cloud entfernen NAME --zugang-loeschen (oder rclone --config $CLOUD_RCLONE_CONF config delete $rem)"; fi
    return 0
}
# ---- 💾 Zentrale: Ziele ohne Browser-Anmeldung anlegen, ändern, entfernen (auch aus der Webseite über den Root-Agent)
# Eigene Umsetzung. Gelesen (nur zur Orientierung): rclone.org/sftp (key_file, known_hosts_file), rclone.org/s3 (provider Other,
# endpoint, no_check_bucket), Hetzner-Doku „Storage Box – SSH-Keys“ (Port 23). Regeln: nie freie Shell; Geheimnisse (S3-Schlüssel)
# kommen nur über stdin und landen nur in rclone.conf (0600 root, atomar ersetzt) – nie auf argv, im Protokoll oder im Status.
# Vorhandene Zugänge in rclone.conf werden nie überschrieben; neue Zugänge heißen gn-<ziel>.
cloud_rconf_has() { [ -f "$CLOUD_RCLONE_CONF" ] && grep -qxF "[$1]" "$CLOUD_RCLONE_CONF"; }
cloud_rconf_write() {   # cloud_rconf_write → neuer Inhalt kommt auf stdin; atomar (temporäre Datei 0600 im selben Ordner, dann umbenennen)
    local d tmp; d=$(dirname "$CLOUD_RCLONE_CONF"); mkdir -p "$d"
    tmp=$(umask 077; mktemp "$d/.rclone.conf.XXXXXX") || return 1
    if ! cat > "$tmp"; then rm -f "$tmp"; return 1; fi
    chmod 600 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$CLOUD_RCLONE_CONF"
}
cloud_rconf_append() {   # Abschnitt (stdin) anhängen – alter Inhalt bleibt unverändert davor
    local sec; sec=$(cat)
    { if [ -s "$CLOUD_RCLONE_CONF" ]; then cat "$CLOUD_RCLONE_CONF"; [ -n "$(tail -c 1 "$CLOUD_RCLONE_CONF")" ] && echo; echo; fi; printf '%s\n' "$sec"; } | cloud_rconf_write
}
cloud_rconf_drop() {   # Abschnitt [NAME] entfernen (nur genau diesen)
    [ -f "$CLOUD_RCLONE_CONF" ] || return 0
    awk -v n="[$1]" '$0==n{skip=1; next} /^\[/{skip=0} !skip' "$CLOUD_RCLONE_CONF" | cloud_rconf_write
}
cloud_keys_wipe() {   # alle eigenen SSH-Schlüssel der Cloud-Ziele löschen (nur Dateien in $CLOUD_KEYS_D, keine Links)
    local f
    for f in "$CLOUD_KEYS_D"/*; do [ -f "$f" ] && [ ! -L "$f" ] && { shred -u "$f" 2>/dev/null || rm -f "$f"; }; done
    return 0
}
cloud_forget_access() {   # cloud_forget_access ZIEL ZUGANG "ANDERE NUTZER" – Zugang eines entfernten Ziels löschen
    local name=$1 rem=$2 used=${3:-} f
    if [ -n "$used" ]; then warn "Zugang „$rem“ bleibt in rclone.conf – ihn nutzt noch: $(tr '\n' ' ' <<<"$used")"
    elif cloud_rconf_has "$rem"; then
        if cloud_rconf_drop "$rem"; then ok "Zugang „$rem“ aus $CLOUD_RCLONE_CONF gelöscht"; else cloud_err "Zugang „$rem“ ließ sich nicht löschen."; fi
    fi
    for f in "$CLOUD_KEYS_D/$name" "$CLOUD_KEYS_D/$name.pub" "$CLOUD_KEYS_D/$name.known_hosts"; do
        [ -f "$f" ] && [ ! -L "$f" ] && { shred -u "$f" 2>/dev/null || rm -f "$f"; }
    done
    echo "  Tipp: den Zugang auch beim Anbieter widerrufen (S3-Schlüssel löschen, SSH-Schlüssel aus der Storage Box entfernen)."
}
cloud_new() {   # ghostnode cloud neu NAME --typ=sftp|s3 … – nur neue Ziele; startet ausgeschaltet (S3: nach bestandenem Test an)
    local name=${1:-} remote key kh scan id= sec= ep
    cloud_use "$name" || die "Name ungültig – nichts verändert."
    cloud_migrate >&2 || true
    [ ! -e "$CLOUD_CONF" ] && [ ! -L "$CLOUD_CONF" ] || die "Ziel „$name“ gibt es schon – ändern: ghostnode cloud aendern $name"
    remote="gn-$name"
    cloud_rconf_has "$remote" && die "Zugang „$remote“ steht schon in $CLOUD_RCLONE_CONF – nichts verändert (alten Zugang zuerst löschen)."
    cloud_load
    CLOUD_REMOTE=$remote; CLOUD_ENABLED=0; CLOUD_LOCK_DAYS=0
    [ -z "$CO_DIR" ] || CLOUD_DIR=${CO_DIR#/}
    [ -z "$CO_KEEP" ] || CLOUD_KEEP=$CO_KEEP
    case "$CO_BW" in -|'') CLOUD_BWLIMIT= ;; *) CLOUD_BWLIMIT=$CO_BW ;; esac
    case "$CO_TYP" in
        sftp)
            cloud_host_ok "$CO_HOST" || die "Host ungültig: „$CO_HOST“ (z. B. u123456.your-storagebox.de)"
            cloud_user_ok "$CO_USER" || die "Benutzer ungültig: „$CO_USER“ (z. B. u123456 oder u123456-sub1)"
            CO_PORT=${CO_PORT:-23}; cloud_port_ok "$CO_PORT" || die "Port ungültig: „$CO_PORT“"
            [ -z "$CO_LOCK" ] || [ "$CO_LOCK" = 0 ] || die "Object Lock gibt es nur bei S3."
            CLOUD_TYPE=sftp; CLOUD_HOST=$CO_HOST; CLOUD_USER=$CO_USER; CLOUD_PORT=$CO_PORT ;;
        s3)
            ep=$CO_ENDPOINT; ep=${ep#https://}; ep=${ep%/}
            [[ "$CO_ENDPOINT" == http://* ]] && die "Endpoint nur mit https."
            cloud_endpoint_ok "$ep" || die "Endpoint ungültig: „$CO_ENDPOINT“ (z. B. fsn1.your-objectstorage.com)"
            [ -z "$CO_REGION" ] || [ "$CO_REGION" = - ] || cloud_region_ok "$CO_REGION" || die "Region ungültig: „$CO_REGION“"
            CLOUD_TYPE=s3; CLOUD_HOST=$ep; CLOUD_USER=; CLOUD_PORT=; CLOUD_LOCK_DAYS=${CO_LOCK:-0} ;;
        *) die "Typ fehlt: --typ=sftp (Hetzner Storage Box, SFTP) oder --typ=s3 (S3-kompatibel). Google Drive, OneDrive, Dropbox brauchen eine Anmeldung im Browser: ghostnode cloud einrichten $name" ;;
    esac
    cloud_valid || die "Eingabe ungültig – nichts gespeichert."
    if [ "$CLOUD_TYPE" = s3 ]; then   # Zugangsdaten nur über stdin (zwei Zeilen: Schlüssel-ID, Geheimnis) oder verdeckt im Terminal – nie über argv
        if [ "$CO_STDIN" = 1 ]; then IFS= read -r id || true; IFS= read -r sec || true
        elif [ -t 0 ]; then read -r -p "  Access Key ID: " id; read -r -s -p "  Secret Access Key (verdeckt): " sec; echo
        else die "S3-Zugang fehlt (im Terminal fragen oder --zugang-stdin)."; fi
        id=${id%$'\r'}; sec=${sec%$'\r'}
        cloud_cred_ok "$id" && cloud_cred_ok "$sec" || { id=; sec=; die "S3-Zugang ungültig (8–128 Zeichen: Buchstaben, Ziffern, + / = . _ ~ -) – nichts gespeichert."; }
    fi
    [ -x "$CLOUD_BIN" ] || ( cloud_rclone_install ) || warn "rclone $RCLONE_VERSION fehlt noch – Test und Uploads gehen erst danach (ghostnode update)."
    mkdir -p "$(dirname "$CLOUD_RCLONE_CONF")"
    if [ "$CLOUD_TYPE" = sftp ]; then
        install -d -m 700 "$CLOUD_KEYS_D"; chown root:root "$CLOUD_KEYS_D" 2>/dev/null || true
        key=$CLOUD_KEYS_D/$name; kh=$key.known_hosts
        [ -L "$key" ] || [ -L "$key.pub" ] || [ -L "$kh" ] && die "Schlüsseldatei ist ein Link – abgebrochen."
        if [ -e "$key" ] || [ -e "$key.pub" ]; then local st; st=$(date +%Y%m%d-%H%M%S); mv -f "$key" "$key.alt-$st" 2>/dev/null; mv -f "$key.pub" "$key.pub.alt-$st" 2>/dev/null; fi
        rm -f "$kh"
        scan=$(ssh-keyscan -T 10 -p "$CLOUD_PORT" -t ed25519,ecdsa,rsa "$CLOUD_HOST" 2>/dev/null | grep -E "^(\[${CLOUD_HOST//./\\.}\]:$CLOUD_PORT|${CLOUD_HOST//./\\.}) (ssh-ed25519|ecdsa-sha2-nistp[0-9]+|ssh-rsa) [A-Za-z0-9+/=]+\$" || true)
        [ -n "$scan" ] || die "Host-Schlüssel von $CLOUD_HOST:$CLOUD_PORT nicht abrufbar (Host/Port prüfen) – nichts gespeichert."
        ( umask 077; printf '%s\n' "$scan" > "$kh" ) || die "known_hosts ließ sich nicht schreiben."
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-cloud-$name" -f "$key" </dev/null >/dev/null ) || { rm -f "$kh"; die "SSH-Schlüssel ließ sich nicht erzeugen – nichts gespeichert."; }
        chmod 600 "$key" "$kh"; chmod 644 "$key.pub"
        printf '[%s]\ntype = sftp\nhost = %s\nuser = %s\nport = %s\nkey_file = %s\nknown_hosts_file = %s\n' "$remote" "$CLOUD_HOST" "$CLOUD_USER" "$CLOUD_PORT" "$key" "$kh" | cloud_rconf_append \
            || { rm -f "$key" "$key.pub" "$kh"; die "rclone.conf ließ sich nicht schreiben – nichts gespeichert."; }
    else
        { printf '[%s]\ntype = s3\nprovider = Other\nenv_auth = false\n' "$remote"
          printf 'access_key_id = %s\nsecret_access_key = %s\n' "$id" "$sec"
          printf 'endpoint = https://%s\n' "$CLOUD_HOST"
          [ -z "$CO_REGION" ] || [ "$CO_REGION" = - ] || printf 'region = %s\n' "$CO_REGION"
          printf 'acl = private\nno_check_bucket = true\n'; } | cloud_rconf_append || { id=; sec=; die "rclone.conf ließ sich nicht schreiben – nichts gespeichert."; }
        id=; sec=
    fi
    if ! cloud_save; then cloud_rconf_drop "$remote"; [ "$CLOUD_TYPE" = sftp ] && rm -f "$key" "$key.pub" "$kh"; die "Einstellungen ließen sich nicht speichern ($CLOUD_CONF) – Zugang wieder entfernt."; fi
    cloud_install_uploader || true
    ok "Ziel „$name“ angelegt: $CLOUD_TYPE · $(cloud_target) · behalten $CLOUD_KEEP$([ "$CLOUD_LOCK_DAYS" -gt 0 ] && echo " · Object Lock $CLOUD_LOCK_DAYS T") – noch aus"
    if [ "$CLOUD_TYPE" = sftp ]; then
        echo "  Öffentlicher Schlüssel (in der Storage Box eintragen):"
        echo "    $(cat "$key.pub")"
        echo "  Hetzner Console → Storage Box → (Sub-account) → SSH-Schlüssel hinzufügen, oder per SFTP in .ssh/authorized_keys ergänzen."
        echo "  Danach: ghostnode cloud test $name, dann: ghostnode cloud an $name"
    elif cloud_test; then
        CLOUD_ENABLED=1; cloud_save && ok "Verbindungstest bestanden – Ziel „$name“ ist an (täglich nach dem Backup)."
    else
        warn "Verbindungstest fehlgeschlagen – Ziel „$name“ bleibt aus. Angaben prüfen: ghostnode cloud test $name"
    fi
    return 0
}
cloud_edit() {   # ghostnode cloud aendern NAME [--dir=…] [--keep=N] [--bwlimit=…|-] [--lock=N] [--an|--aus] – nur die dokumentierten Einstellungen
    local name=${1:-} before
    cloud_use "$name" || die "Name ungültig – nichts verändert."
    cloud_migrate >&2 || true
    [ -f "$CLOUD_CONF" ] && [ ! -L "$CLOUD_CONF" ] || die "Ziel „$name“ gibt es nicht (vorhanden: $(cloud_names | tr '\n' ' '))."
    [ -n "$CO_DIR$CO_KEEP$CO_BW$CO_LOCK$CO_AN" ] || die "Nichts zu ändern – Aufruf: ghostnode cloud aendern NAME [--dir=ORDNER] [--keep=N] [--bwlimit=10M|-] [--lock=TAGE] [--an|--aus]"
    cloud_load
    before="$CLOUD_ENABLED|$CLOUD_DIR|$CLOUD_KEEP|$CLOUD_BWLIMIT|$CLOUD_LOCK_DAYS"
    [ -z "$CO_DIR" ] || CLOUD_DIR=${CO_DIR#/}
    [ -z "$CO_KEEP" ] || CLOUD_KEEP=$CO_KEEP
    case "$CO_BW" in '') ;; -) CLOUD_BWLIMIT= ;; *) CLOUD_BWLIMIT=$CO_BW ;; esac
    if [ -n "$CO_LOCK" ]; then
        case "$CLOUD_TYPE" in s3|b2) CLOUD_LOCK_DAYS=$CO_LOCK ;; *) [ "$CO_LOCK" = 0 ] || die "Object Lock gibt es nur bei S3/B2 – nichts verändert." ;; esac
    fi
    case "$CO_AN" in '') ;; 0|1) CLOUD_ENABLED=$CO_AN ;; *) die "--an/--aus ungültig." ;; esac
    cloud_valid || die "Eingabe ungültig – nichts verändert."
    if [ "$CLOUD_ENABLED" = 1 ]; then [ -s "$CLOUD_RCLONE_CONF" ] || die "Zugang fehlt ($CLOUD_RCLONE_CONF) – Ziel bleibt aus."; fi
    if [ "$before" = "$CLOUD_ENABLED|$CLOUD_DIR|$CLOUD_KEEP|$CLOUD_BWLIMIT|$CLOUD_LOCK_DAYS" ]; then echo "  Keine Änderung."; return 0; fi
    local other n
    other=$(while IFS= read -r n; do [ -n "$n" ] && [ "$n" != "$CLOUD_NAME" ] && ( cloud_use "$n" && cloud_load && [ "$(cloud_target)" = "$CLOUD_REMOTE:$CLOUD_DIR" ] ) && echo "$n"; done < <(cloud_names))
    [ -n "$other" ] && warn "Ziel „$other“ nutzt schon denselben Ordner $CLOUD_REMOTE:$CLOUD_DIR – beide räumen dort auf (anderen Ordner nehmen ist sicherer)."
    cloud_save || die "Speichern fehlgeschlagen ($CLOUD_CONF)."
    cloud_install_uploader || true
    ok "Ziel „$name“ geändert: $([ "$CLOUD_ENABLED" = 1 ] && echo an || echo aus) · $(cloud_target) · behalten $CLOUD_KEEP · Bandbreite ${CLOUD_BWLIMIT:-unbegrenzt}$([ "$CLOUD_LOCK_DAYS" -gt 0 ] && echo " · Object Lock $CLOUD_LOCK_DAYS T")"
}
cmd_cloud() {   # ghostnode cloud [ziele|status [NAME]|einrichten [NAME]|test|jetzt|liste [NAME]|an|aus [NAME] [--zugang-loeschen]|entfernen NAME]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do
        case "$a" in
            --zugang-loeschen) CLOUD_WIPE=1 ;; --zugang-stdin) CO_STDIN=1 ;;
            --typ=*) CO_TYP=${a#*=} ;; --host=*) CO_HOST=${a#*=} ;; --benutzer=*|--user=*) CO_USER=${a#*=} ;; --port=*) CO_PORT=${a#*=} ;;
            --dir=*|--ordner=*) CO_DIR=${a#*=} ;; --keep=*|--behalten=*) CO_KEEP=${a#*=} ;; --bwlimit=*) CO_BW=${a#*=}; [ -n "$CO_BW" ] || CO_BW=- ;;
            --lock=*) CO_LOCK=${a#*=} ;; --endpoint=*) CO_ENDPOINT=${a#*=} ;; --region=*) CO_REGION=${a#*=} ;;
            --an) CO_AN=1 ;; --aus) CO_AN=0 ;; --an=*) CO_AN=${a#*=} ;;
            -*) ;; *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        ziele|targets) cloud_targets ;;
        status) cloud_status "${pos[1]:-}" || exit 1 ;;
        einrichten|setup) cloud_setup "${pos[1]:-}" ;;
        test) cloud_each cloud_test "${pos[1]:-}" || exit 1 ;;
        jetzt|upload) cloud_each cloud_upload "${pos[1]:-}" || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        liste|list) cloud_each cloud_list "${pos[1]:-}" || exit 1 ;;
        an|on) cloud_on "${pos[1]:-}" || exit 1 ;;
        aus|off) cloud_off "${pos[1]:-}" || exit 1 ;;
        entfernen|remove) cloud_remove "${pos[1]:-}" ;;
        neu|new) cloud_new "${pos[1]:-}" ;;
        aendern|ändern|edit) cloud_edit "${pos[1]:-}" ;;
        *) die "Aufruf: ghostnode cloud [ziele|status [NAME]|einrichten [NAME]|neu NAME --typ=sftp|s3 …|aendern NAME …|test|jetzt|liste [NAME]|an|aus [NAME]|entfernen NAME [--zugang-loeschen]] (aus --zugang-loeschen löscht alle Zugänge)" ;;
    esac
}
# <<< gn-cloud
# >>> gn-postfach (9.6: internes Postfach – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/postfach_root_test.sh)
# Postfix nimmt NUR lokal Mails an (127.0.0.1 + Gateway des Docker-Netzes „ghostnode-mail“, über das Mastodon sendet) und
#   • stellt Mails an u<ID>@post.<domain> per Pipe an „php tools/inbox-deliver.php“ (als $APP_USER) ins 📬 Postfach der Webseite zu,
#   • gibt Mails an andere Domains über das vorhandene SMTP-Konto (SMTP_* aus secrets.env, wie msmtp) weiter – ohne SMTP-Konto: klare Ablehnung.
# Kein offenes Relay (mynetworks = Loopback + dieses Docker-Netz), Port 25 nie öffentlich in ufw, keine MX-Einträge nötig.
# msmtp bleibt für PHP mail() (sendmail_path im PHP-FPM-Pool/CLI zeigt schon auf msmtp, setup_web); Postfix ersetzt nur das Paket msmtp-mta.
# Phase 2 (9.7, Block „gn-mail“, „ghostnode mail an“): öffentlicher MX für <name>@<domain>, postscreen/rspamd, DKIM/SPF/DMARC. Ändert nur
# die „Eingang“-Funktionen (pf_in_interfaces, pf_in_domains) und schreibt main.cf/master.cf über mail_main_cf/mail_master_cf_merge –
# Zustellung (Pipe → tools/inbox-deliver.php) bleibt gleich. pf_in_networks (wer weiterleiten darf) bleibt immer lokal.
PF_CONF=$CONF_DIR/postfach.conf
PF_CONF_VARS=(PF_ON PF_DOMAIN PF_MSTDN_NET)
PF_POSTFIX_DIR=/etc/postfix
PF_SASL=$PF_POSTFIX_DIR/gn_sasl_passwd           # nur root (0600) – texthash: kein postmap nötig, nie auf dem Bildschirm
PF_TRANSPORT_MAP=$PF_POSTFIX_DIR/gn_transport
PF_TRANSPORT=gnpostfach                            # Pipe-Transport in master.cf
PF_MAX_BYTES=5242880                               # 5 MB (wie INBOX_MAX_BYTES der Webseite)
PF_NET_NAME=ghostnode-mail                         # Docker-Netz für Container, die Mails schicken (Mastodon)
PF_NET_SUBNET=10.95.25.0/28                        # außerhalb der Docker-Standardbereiche (172.17–31.x, 192.168.x)
PF_NET_GW=10.95.25.1
PF_NET_BRIDGE=gn-mail0                             # fester Name der Bridge → eindeutige Firewall-Regel
PF_DROPIN_DIR=/etc/systemd/system/postfix@-.service.d

MAIL_CONF=$CONF_DIR/mail.conf                      # Phase 2 (Block gn-mail): MAIL_ON='1' = öffentlicher Mailserver
pf_mail_on() { [ -f "$MAIL_CONF" ] && grep -qx "MAIL_ON='1'" "$MAIL_CONF"; }
pf_mail_domain() { local d; d=$(sed -n "s/^MAIL_DOMAIN='\([a-z0-9.-]*\)'$/\1/p" "$MAIL_CONF" 2>/dev/null | head -1); echo "${d:-${DOMAIN:-example.org}}"; }

pf_mcow_live() { grep -qx "MCOW_STAGE='live'" "${MCOW_CONF:-$CONF_DIR/mailcow.conf}" 2>/dev/null; }   # 9.6: Mailcow hält die Mail-Ports (ghostnode mailcow umschalten) → der eigene Stack ruht
pf_mcow_host() { local h; h=$(sed -n "s/^MCOW_HOST='\([a-z0-9.-]*\)'\$/\1/p" "${MCOW_CONF:-$CONF_DIR/mailcow.conf}" 2>/dev/null | head -1); echo "${h:-mail.$(pf_mail_domain)}"; }

pf_load() { if [ -f "$PF_CONF" ]; then . "$PF_CONF"; fi; PF_ON=${PF_ON:-1}; PF_DOMAIN=${PF_DOMAIN:-post.${DOMAIN:-example.org}}; PF_MSTDN_NET=${PF_MSTDN_NET:-0}; return 0; }
pf_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$PF_CONF" "${PF_CONF_VARS[@]}"; chmod 640 "$PF_CONF"; }
pf_enabled() { [ -f "$PF_CONF" ] && pf_load && [ "$PF_ON" = 1 ]; }
pf_net_exists() { command -v docker >/dev/null 2>&1 && docker network inspect "$PF_NET_NAME" >/dev/null 2>&1; }

# ---- Eingang (Phase 1: nur lokal) – die einzigen Stellen, die eine spätere öffentliche Annahme ändern müsste
pf_in_interfaces() {   # pf_in_interfaces MIT_BRIDGE(0|1) – Phase 1 nie 0.0.0.0/all; nur der öffentliche Mailserver (Phase 2) lauscht überall
    if pf_mail_on; then echo "all"; return; fi
    if [ "${1:-0}" = 1 ]; then echo "127.0.0.1, $PF_NET_GW"; else echo "127.0.0.1"; fi
}
pf_in_networks() {     # pf_in_networks MIT_BRIDGE(0|1) – wer weiterleiten darf: nur Loopback + Docker-Netz der Dienste
    if [ "${1:-0}" = 1 ]; then echo "127.0.0.0/8 $PF_NET_SUBNET"; else echo "127.0.0.0/8"; fi
}
pf_in_restrictions() { echo "permit_mynetworks, reject_unauth_destination"; }
pf_in_domains() { if pf_mail_on; then echo "$PF_DOMAIN $(pf_mail_domain)"; else echo "$PF_DOMAIN"; fi; }   # Domains, die Postfix annimmt und ins Postfach zustellt

pf_relay_ok() {   # SMTP-Konto für Mails nach außen brauchbar? (kein Leerzeichen/Zeilenumbruch in Benutzer/Passwort – texthash-Format)
    [ -n "${SMTP_HOST:-}" ] && [ -n "${SMTP_USER:-}" ] && [ -n "${SMTP_PASS:-}" ] || return 1
    [[ "$SMTP_HOST" =~ ^[A-Za-z0-9.-]+$ ]] && [[ "${SMTP_PORT:-587}" =~ ^[0-9]+$ ]] || return 1
    case "$SMTP_USER$SMTP_PASS" in *[[:space:]]*) return 1 ;; esac
    return 0
}

pf_main_cf() {   # pf_main_cf MIT_BRIDGE(0|1) RELAY(0|1) → main.cf auf stdout (enthält keine Geheimnisse)
    local br=${1:-0} relay=${2:-0}
    if pf_mail_on && declare -F mail_main_cf >/dev/null; then mail_main_cf "$br" "$relay"; return; fi   # Phase 2: eigener, öffentlicher Teil
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode postfach) – nicht von Hand ändern, wird bei install/update neu geschrieben
# Internes Postfach: nur lokale Annahme (127.0.0.1 + Docker-Netz $PF_NET_NAME), Zustellung u<ID>@$PF_DOMAIN → Webseite
compatibility_level = 3.6
myhostname = ${DOMAIN:-localhost}
mydomain = ${DOMAIN:-localhost}
myorigin = \$mydomain
mydestination =
local_recipient_maps =
local_transport = error:5.1.1 keine lokalen Postfaecher auf diesem Server
alias_maps =
alias_database =
biff = no
append_dot_mydomain = no
readme_directory = no
smtputf8_enable = no

# ---- Eingang (Phase 1: nur lokal)
inet_interfaces = $(pf_in_interfaces "$br")
inet_protocols = ipv4
mynetworks = $(pf_in_networks "$br")
smtpd_relay_restrictions = $(pf_in_restrictions)
smtpd_recipient_restrictions = $(pf_in_restrictions)
smtpd_helo_required = yes
disable_vrfy_command = yes
smtpd_banner = \$myhostname ESMTP
smtpd_tls_security_level = none
message_size_limit = $PF_MAX_BYTES
mailbox_size_limit = 0

# ---- Internes Postfach
relay_domains = $(pf_in_domains)
transport_maps = texthash:$PF_TRANSPORT_MAP
${PF_TRANSPORT}_destination_recipient_limit = 1
EOF
    if [ "$relay" = 1 ]; then
        pf_relay_cf
    else
        cat <<EOF

# ---- Nach außen: kein SMTP-Konto eingerichtet → klare Ablehnung statt Warteschlange
default_transport = error:5.7.1 Kein Mailversand nach aussen eingerichtet (ghostnode secrets: SMTP_HOST/SMTP_USER/SMTP_PASS)
relay_transport = error:5.7.1 Kein Mailversand nach aussen eingerichtet (ghostnode secrets: SMTP_HOST/SMTP_USER/SMTP_PASS)
EOF
    fi
}
pf_relay_cf() {   # Weitergabe nach außen über das SMTP-Konto (Phase 1 und Phase 2 mit MAIL_RELAY=1)
    local wrap=no lvl=encrypt; [ "${SMTP_PORT:-587}" = 465 ] && wrap=yes
    cat <<EOF

# ---- Nach außen: über das SMTP-Konto aus secrets.env (Zugang nur in $PF_SASL)
relayhost = [$SMTP_HOST]:${SMTP_PORT:-587}
smtp_sasl_auth_enable = yes
smtp_sasl_password_maps = texthash:$PF_SASL
smtp_sasl_security_options = noanonymous
smtp_sasl_tls_security_options = noanonymous
smtp_tls_security_level = $lvl
smtp_tls_wrappermode = $wrap
smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt
EOF
}
pf_master_block() {   # Pipe-Transport (master.cf) – läuft als Web-App-Benutzer, nie als root
    local php; php=$(command -v php 2>/dev/null || echo /usr/bin/php)
    cat <<EOF
# >>> ghostnode-postfach (erzeugt von ghostnode-root.sh)
$PF_TRANSPORT unix  -       n       n       -       4       pipe
  flags=Rq user=$APP_USER argv=$php $WEB_DIR/tools/inbox-deliver.php \${recipient}
# <<< ghostnode-postfach
EOF
}
pf_master_cf_merge() {   # pf_master_cf_merge DATEI → master.cf mit (erneuertem) eigenen Block auf stdout
    awk '/^# >>> ghostnode-postfach/{s=1; next} /^# <<< ghostnode-postfach/{s=0; next} !s' "$1"
    pf_master_block
}
pf_sasl_write() {   # Zugang nur in die Datei (0600 root) – Werte nie auf einer Befehlszeile
    local tmp; tmp=$(umask 077; mktemp "$PF_SASL.XXXXXX")
    printf '[%s]:%s %s:%s\n' "$SMTP_HOST" "${SMTP_PORT:-587}" "$SMTP_USER" "$SMTP_PASS" > "$tmp"
    chmod 600 "$tmp"; chown root:root "$tmp" 2>/dev/null || true; mv -f "$tmp" "$PF_SASL"
}
pf_dropin_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Postfix lauscht auch auf $PF_NET_GW (Bridge $PF_NET_BRIDGE): erst nach Docker starten, sonst neu versuchen
[Unit]
After=docker.service network-online.target
[Service]
Restart=on-failure
RestartSec=15
EOF
}
pf_ufw_rule() {   # einzige Regel für Port 25: nur über die Bridge des Docker-Netzes an die Gateway-Adresse
    echo "allow in on $PF_NET_BRIDGE to $PF_NET_GW port 25 proto tcp"
}
pf_docker_net() {   # Docker-Netz für Dienste anlegen (fester Bereich + Bridge-Name) → 0 vorhanden
    command -v docker >/dev/null 2>&1 || return 1
    pf_net_exists && return 0
    docker network create --driver bridge --subnet "$PF_NET_SUBNET" --gateway "$PF_NET_GW" \
        -o "com.docker.network.bridge.name=$PF_NET_BRIDGE" --label ghostnode=postfach "$PF_NET_NAME" >/dev/null 2>&1 \
        || { warn "Docker-Netz $PF_NET_NAME ($PF_NET_SUBNET) nicht angelegt – Bereich belegt? Postfach bleibt nur lokal (127.0.0.1)."; return 1; }
    ok "Docker-Netz $PF_NET_NAME ($PF_NET_SUBNET, Gateway $PF_NET_GW) für Mails aus Containern"
}
setup_postbox() {   # setup_postbox – idempotent (install/update mit Webseite); „ghostnode postfach aus“ schaltet es dauerhaft ab
    pf_load
    if pf_mcow_live; then ok "Mailcow hält die Mail-Ports – der eigene Mail-Stack (Postfix) ruht (zurück: ghostnode mailcow zurueck)"; return 0; fi
    if [ "$PF_ON" != 1 ]; then ok "Postfach ist aus (einschalten: ghostnode postfach an)"; return 0; fi
    step "Internes Postfach (Postfix, nur lokal) – u<ID>@$PF_DOMAIN"
    [ -f "$WEB_DIR/tools/inbox-deliver.php" ] || { warn "tools/inbox-deliver.php fehlt – zuerst die Webseite aktualisieren."; return 1; }
    local who; who=$(port_owner 25)
    case "$who" in ''|master|exim4|exim|sendmail|postfix) ;; *) warn "Port 25 ist von „$who“ belegt – Postfach nicht eingerichtet."; return 1 ;; esac
    if ! dpkg -s postfix >/dev/null 2>&1; then
        echo "postfix postfix/main_mailer_type select No configuration" | debconf-set-selections
        echo "postfix postfix/mailname string ${DOMAIN:-localhost}" | debconf-set-selections
        apt-get install -y -qq postfix >/dev/null || { warn "Postfix ließ sich nicht installieren."; return 1; }
        ok "Postfix installiert (msmtp-mta weicht, msmtp bleibt für PHP mail())"
    fi
    local br=0 relay=0
    if [ "${PF_MSTDN_NET:-0}" = 1 ] || mstdn_installed 2>/dev/null; then pf_docker_net && br=1; fi
    pf_net_exists && br=1
    PF_MSTDN_NET=$br
    local mon=0; pf_mail_on && declare -F mail_prepare >/dev/null && mon=1   # Phase 2: öffentlicher Mailserver
    local mpon=0; [ "$mon" = 1 ] && declare -F mp_on >/dev/null && mp_on && mpon=1   # 9.6: Mail-Programme (Block gn-mailprog) – nur mit Phase 2
    if pf_relay_ok; then relay=1; pf_sasl_write; else rm -f "$PF_SASL"; [ -n "${SMTP_HOST:-}" ] && warn "SMTP-Zugang ungeeignet (Leerzeichen?) – Mails nach außen werden abgelehnt."; fi
    if [ "$mon" = 1 ]; then mail_load; { [ "$MAIL_RELAY" = 1 ] && [ "$relay" = 1 ]; } || relay=0; fi   # Phase 2: direkt, außer MAIL_RELAY=1
    install -d -m 0755 "$PF_POSTFIX_DIR"
    { printf '# erzeugt von ghostnode-root.sh\n%s %s:\n' "$PF_DOMAIN" "$PF_TRANSPORT"; if [ "$mon" = 1 ]; then printf '%s %s:\n' "$(pf_mail_domain)" "$PF_TRANSPORT"; fi; if [ "$mpon" = 1 ]; then mp_transport_line; fi; } > "$PF_TRANSPORT_MAP"
    if [ "$mon" = 1 ]; then mail_prepare || { warn "Mailserver: Empfänger-Liste/Spamfilter nicht bereit – Postfix bleibt unverändert."; return 1; }; fi
    if [ "$mpon" = 1 ]; then mp_prepare || { warn "Mail-Programme: Dovecot/Listen nicht bereit – Postfix bleibt unverändert."; return 1; }; fi
    local bak; bak=$(mktemp -d)
    cp -p "$PF_POSTFIX_DIR/main.cf" "$PF_POSTFIX_DIR/master.cf" "$bak/" 2>/dev/null || true
    pf_main_cf "$br" "$relay" > "$PF_POSTFIX_DIR/main.cf.gn"; mv -f "$PF_POSTFIX_DIR/main.cf.gn" "$PF_POSTFIX_DIR/main.cf"
    if [ -f "$PF_POSTFIX_DIR/master.cf" ]; then
        pf_master_cf_merge "$PF_POSTFIX_DIR/master.cf" > "$PF_POSTFIX_DIR/master.cf.gn1"
        if declare -F mail_master_cf_merge >/dev/null; then mail_master_cf_merge "$PF_POSTFIX_DIR/master.cf.gn1" "$mon" > "$PF_POSTFIX_DIR/master.cf.gn"; rm -f "$PF_POSTFIX_DIR/master.cf.gn1"
        else mv -f "$PF_POSTFIX_DIR/master.cf.gn1" "$PF_POSTFIX_DIR/master.cf.gn"; fi
        if declare -F mp_master_cf_merge >/dev/null; then mp_master_cf_merge "$PF_POSTFIX_DIR/master.cf.gn" "$mpon" > "$PF_POSTFIX_DIR/master.cf.gn2"; mv -f "$PF_POSTFIX_DIR/master.cf.gn2" "$PF_POSTFIX_DIR/master.cf.gn"; fi
        mv -f "$PF_POSTFIX_DIR/master.cf.gn" "$PF_POSTFIX_DIR/master.cf"
    fi
    if ! postfix check >/dev/null 2>&1; then
        cp -p "$bak"/main.cf "$bak"/master.cf "$PF_POSTFIX_DIR/" 2>/dev/null || true; rm -rf "$bak"
        warn "Postfix-Konfiguration ungültig – alter Stand zurück (Details: postfix check)."; return 1
    fi
    rm -rf "$bak"
    if [ "$HAS_SYSTEMD" = 1 ]; then install -d "$PF_DROPIN_DIR"; pf_dropin_text > "$PF_DROPIN_DIR/ghostnode.conf"; systemctl daemon-reload; fi
    if [ "$br" = 1 ] && command -v ufw >/dev/null 2>&1; then
        # shellcheck disable=SC2046
        ufw $(pf_ufw_rule) comment 'Postfach (nur Docker-Netz)' >/dev/null 2>&1 || warn "ufw-Regel für $PF_NET_BRIDGE nicht gesetzt – Mastodon erreicht das Postfach dann nicht."
    fi
    if declare -F mail_apply_host >/dev/null; then mail_apply_host "$mon"; fi   # Phase 2: Port 25 öffentlich, Cron, fail2ban – oder alles davon wieder weg
    svc enable postfix; svc restart postfix
    if declare -F mp_apply_host >/dev/null; then mp_apply_host "$mpon"; fi   # 9.6: Dovecot, Ports 993/995/587/465, Autoconfig – oder alles davon wieder weg
    runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-domain="$PF_DOMAIN" >/dev/null 2>&1 || warn "Domain $PF_DOMAIN nicht in der Webseite gespeichert (Einstellung inbox_domain)."
    if declare -F mail_apply_host >/dev/null; then runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-mail-domain="$(if [ "$mon" = 1 ]; then pf_mail_domain; fi)" >/dev/null 2>&1 || warn "Mail-Domain nicht in der Webseite gespeichert (Einstellung mail_domain)."; fi
    pf_save
    if declare -F mail_state_write >/dev/null; then mail_state_write; fi
    local outw="abgelehnt (kein SMTP-Konto)"; [ "$mon" = 1 ] && outw="direkt (Port 25)"; [ "$relay" = 1 ] && outw="über $SMTP_HOST"
    if is_active postfix; then ok "Postfach: Postfix lauscht auf $(pf_in_interfaces "$br"), nach außen $outw"
    else warn "Postfix läuft nicht – journalctl -u postfix@- -n 30"; fi
}

# ---- Dienste auf das Postfach zeigen lassen (nur, wenn dort noch die Vorgaben dieses Scripts stehen)
pf_pelican_mail() {   # Gameserver-Panel (.env, Laravel-Mail: MAIL_MAILER/HOST/PORT/SCHEME/USERNAME/PASSWORD/FROM_* laut config/mail.php der festen Version)
    pf_enabled || return 0
    [ -f "$PEL_DIR/.env" ] || return 0
    local m h; m=$(pel_env_get MAIL_MAILER); h=$(pel_env_get MAIL_HOST)
    if [ -n "$m" ] && [ "$m" != log ] && ! { [ "$m" = smtp ] && [ "$h" = 127.0.0.1 ]; }; then ok "Panel-Mail: eigene Einstellung bleibt ($m)"; return 0; fi
    local kv ch=0
    for kv in MAIL_MAILER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=25 MAIL_SCHEME=smtp MAIL_USERNAME= MAIL_PASSWORD= "MAIL_FROM_ADDRESS=panel@$DOMAIN" 'MAIL_FROM_NAME="GhostNode Gameserver"'; do
        [ "$(pel_env_get "${kv%%=*}")" = "${kv#*=}" ] && continue
        pel_env_set "${kv%%=*}" "${kv#*=}"; ch=1
    done
    if [ "$ch" = 1 ]; then
        pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
        pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true
        ok "Panel-Mail → lokales Postfix (127.0.0.1:25, Absender panel@$DOMAIN)"
    fi
}
pf_mstdn_vars() {   # Compose-Zusatz für Mastodon (web + sidekiq im Netz $PF_NET_NAME) – leer, wenn das Postfach aus ist
    MSTDN_MAIL_NETS=""; MSTDN_MAIL_NETDEF=""; MSTDN_MAIL_HOSTS=""
    if pf_mcow_live; then   # 9.6: Mailcow aktiv → web + sidekiq ins Mailcow-Netz; mail.<domain> zeigt dort direkt auf dessen Postfix (Zertifikat passt zum Namen)
        MSTDN_MAIL_NETS=", mailcow_mail"
        MSTDN_MAIL_NETDEF=$'  mailcow_mail:\n    external: true\n    name: '"${MCOW_NET:-mailcowdockerized_mailcow-network}"
        MSTDN_MAIL_HOSTS=$'\n    extra_hosts:\n      - "'"$(pf_mcow_host):${MCOW_NET_PREFIX:-172.22.1}.253"'"'
        return 0
    fi
    pf_enabled && [ "${PF_MSTDN_NET:-0}" = 1 ] || return 0
    MSTDN_MAIL_NETS=", ghostnode_mail"
    MSTDN_MAIL_NETDEF=$'  ghostnode_mail:\n    external: true\n    name: '"$PF_NET_NAME"
}
pf_mastodon_mail() {   # mastodon.env: SMTP_* auf das Postfix am Gateway – nur, wenn dort nichts Eigenes steht
    pf_enabled && [ "${PF_MSTDN_NET:-0}" = 1 ] || return 0
    [ -f "$MSTDN_ENV" ] || return 0
    local s; s=$(mstdn_env_get SMTP_SERVER)
    if [ -n "$s" ] && [ "$s" != "${SMTP_HOST:-}" ] && [ "$s" != "$PF_NET_GW" ]; then ok "Mastodon-Mail: eigene Einstellung bleibt ($s)"; return 0; fi
    local ch=1 k
    mstdn_env_put SMTP_SERVER "$PF_NET_GW" && ch=0
    for k in "SMTP_PORT 25" "SMTP_AUTH_METHOD none" "SMTP_OPENSSL_VERIFY_MODE none" "SMTP_ENABLE_STARTTLS never" "SMTP_FROM_ADDRESS social@$DOMAIN"; do
        mstdn_env_put "${k%% *}" "${k#* }" && ch=0
    done
    for k in SMTP_LOGIN SMTP_PASSWORD SMTP_TLS SMTP_SSL; do mstdn_env_put "$k" "" && ch=0; done
    [ "$ch" = 0 ] && ok "Mastodon-Mail → Postfix auf $PF_NET_GW:25 (Absender social@$DOMAIN)"
    return 0
}
pf_mastodon_prepare() {   # aus mstdn_install: Netz anlegen (Postfix lauscht dann auch dort), SMTP-Zeilen setzen, Compose-Zusatz
    if pf_enabled; then
        if [ "${PF_MSTDN_NET:-0}" != 1 ] && pf_docker_net; then PF_MSTDN_NET=1; pf_save; ( setup_postbox ) || warn "Postfach: Postfix nicht neu eingerichtet – ghostnode postfach status"; fi
        pf_mastodon_mail
    fi
    pf_mstdn_vars
}

pf_status() {
    pf_load
    echo "  Postfach:      $([ "$PF_ON" = 1 ] && [ -f "$PF_CONF" ] && echo an || echo aus) – Adressen u<ID>@$PF_DOMAIN"
    echo "  Mailserver:    $(if pf_mail_on; then echo "an – <name>@$(pf_mail_domain) (Details: ghostnode mail status)"; else echo 'aus (nur lokal) – einschalten: ghostnode mail an'; fi)"
    echo "  Postfix:       $(is_active postfix && echo läuft || echo 'läuft nicht')"
    echo "  lauscht auf:   $(ss -ltnH 'sport = :25' 2>/dev/null | awk '{print $4}' | paste -sd ' ' - || true)"
    echo "  nach außen:    $([ -s "$PF_SASL" ] && echo "über ${SMTP_HOST:-?}" || echo 'abgelehnt (kein SMTP-Konto)')"
    echo "  Docker-Netz:   $(pf_net_exists && echo "$PF_NET_NAME ($PF_NET_SUBNET)" || echo '–')"
    echo "  Warteschlange: $(postqueue -p 2>/dev/null | tail -1 || true)"
    [ -f "$WEB_DIR/tools/inbox-deliver.php" ] && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --status 2>/dev/null | sed 's/^/  Webseite:      /' || true
    if [ -f "${PEL_DIR:-/nonexistent}/.env" ]; then echo "  Panel:         MAIL_MAILER=$(pel_env_get MAIL_MAILER) MAIL_HOST=$(pel_env_get MAIL_HOST)"; fi
    if [ -f "${MSTDN_ENV:-/nonexistent}" ]; then echo "  Mastodon:      SMTP_SERVER=$(mstdn_env_get SMTP_SERVER)"; fi
}
pf_test() {   # Testmail an u<ID>@post.<domain> über Postfix
    local id=${1:-1}
    [[ "$id" =~ ^[1-9][0-9]{0,9}$ ]] || die "Aufruf: ghostnode postfach test [KONTO-ID]"
    pf_enabled || die "Das Postfach ist aus – zuerst: ghostnode postfach an"
    is_active postfix || die "Postfix läuft nicht – ghostnode postfach status"
    printf 'From: GhostNode Server <server@%s>\nTo: u%s@%s\nSubject: Testnachricht vom Server\nContent-Type: text/plain; charset=utf-8\n\nDiese Testnachricht kam über das lokale Postfix (%s) ins Postfach.\n' \
        "$DOMAIN" "$id" "$PF_DOMAIN" "$(date '+%d.%m.%Y %H:%M')" | /usr/sbin/sendmail -f "server@$DOMAIN" "u$id@$PF_DOMAIN" || die "sendmail hat die Testmail nicht angenommen."
    ok "Testmail an u$id@$PF_DOMAIN übergeben – Webseite → 📬 Postfach (Konto $id) prüfen; Zustellung: journalctl -u postfix@- -n 20"
}
pf_off() {   # Postfach abschalten: Postfix aus, Dienste zurück auf die Vorgaben (Mails in der Webseite bleiben)
    if pf_mail_on && declare -F mail_off >/dev/null; then mail_off; fi   # ohne Postfach kein öffentlicher Mailserver
    pf_load; PF_ON=0; pf_save
    if [ -f "${PEL_DIR:-/nonexistent}/.env" ] && [ "$(pel_env_get MAIL_HOST)" = 127.0.0.1 ]; then pel_env_set MAIL_MAILER log; pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; ok "Panel-Mail wieder „log“"; fi
    if [ -f "${MSTDN_ENV:-/nonexistent}" ] && [ "$(mstdn_env_get SMTP_SERVER)" = "$PF_NET_GW" ]; then
        local k; for k in SMTP_SERVER SMTP_PORT SMTP_AUTH_METHOD SMTP_OPENSSL_VERIFY_MODE SMTP_ENABLE_STARTTLS SMTP_FROM_ADDRESS; do mstdn_env_put "$k" "" || true; done
        mstdn_env_ensure || true   # trägt das SMTP-Konto aus secrets.env wieder ein (falls vorhanden)
        ( mstdn_load; pf_mstdn_vars; mstdn_files; mstdn_run_log mstdn_dc up -d --remove-orphans ) || warn "Mastodon nicht neu gestartet – ghostnode mastodon install"
        ok "Mastodon-Mail wieder wie vorher"
    fi
    if command -v ufw >/dev/null 2>&1; then
        # shellcheck disable=SC2046
        ufw delete $(pf_ufw_rule) >/dev/null 2>&1 || true
    fi
    svc stop postfix || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable postfix >/dev/null 2>&1 || true
    ok "Postfach aus – Postfix gestoppt (Mails in der Webseite bleiben). Wieder an: ghostnode postfach an"
}
cmd_postfach() {   # ghostnode postfach [status|test [ID]|an|aus]
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "Die Webseite läuft nicht auf diesem Server – das Postfach gehört zur Webseite."
    local sub=${ARGS[0]:-status}
    if [ "$sub" != status ] && pf_mcow_live; then die "Mailcow hält die Mail-Ports – der eigene Mail-Stack ruht. Zuerst: ghostnode mailcow zurueck"; fi
    case "$sub" in
        status) pf_status ;;
        test) pf_test "${ARGS[1]:-1}" ;;
        an|ein|on) pf_load; PF_ON=1; pf_save; setup_postbox
                   if pel_installed; then ( pel_load; pf_pelican_mail ) || true; fi
                   if mstdn_installed; then ( mstdn_install ) || warn "Mastodon nicht angepasst – ghostnode mastodon install"; fi ;;
        aus|off) pf_off ;;
        *) die "Aufruf: ghostnode postfach [status|test [KONTO-ID]|an|aus]" ;;
    esac
}
# <<< gn-postfach
# >>> gn-mail (9.7: Phase 2 des Postfachs – öffentlicher Mailserver; Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mail_root_test.sh)
# „ghostnode mail an“: jedes Konto bekommt <name>@<domain> (u<ID>@post.<domain> bleibt), Postfix nimmt öffentlich auf Port 25 an
# (postscreen + strenge smtpd-Regeln, gültige Empfänger nur aus der Liste der Webseite), rspamd (Debian-Paket, Apache-2.0) filtert
# Spam als Milter und signiert ausgehende Mails mit DKIM (Selektor gn2026, 2048 Bit, Schlüssel nur für rspamd lesbar, 0600).
# Nie ein offenes Relay: weiterleiten dürfen nur Loopback + das Docker-Netz der Dienste (pf_in_networks) – keine SMTP-Anmeldung (Phase 3).
# Ausgang direkt über Port 25 (braucht PTR beim Server-Anbieter) oder über das SMTP-Konto (MAIL_RELAY=1, Standard wenn Port 25 nach außen zu ist).
# „ghostnode mail aus“ stellt Phase 1 wieder her (nur lokal, Port 25 zu). Vorbild für Abläufe waren die Postfix-Doku (postscreen, SMTPD_ACCESS,
# ADDRESS_VERIFICATION/relay_recipient_maps) und die rspamd-Doku (milter, dkim_signing) – kein fremder Code.
MAIL_CONF_VARS=(MAIL_ON MAIL_DOMAIN MAIL_RELAY MAIL_RBL MAIL_VIRUS MAIL_IPV6)
MAIL_STATE=/var/lib/ghostnode/mail.json            # für den Agent (Admin-Karte „📧 Mailserver“) – ohne Schlüssel
MAIL_DNS_CACHE=/var/lib/ghostnode/mail-dns.state   # Ergebnis von „ghostnode mail check“
MAIL_RCPT_MAP=$PF_POSTFIX_DIR/gn_recipients         # gültige Empfänger (texthash, aus der Webseite: inbox-deliver.php --export-addresses)
MAIL_SENDER_MAP=$PF_POSTFIX_DIR/gn_own_sender       # eigene Domains als Absender nur von hier (Schutz gegen Fälschung von außen)
MAIL_MAX_BYTES=10485760                             # 10 MB (wie INBOX_MAX_BYTES der Webseite)
MAIL_DKIM_SELECTOR=gn2026
MAIL_DKIM_DIR=/var/lib/rspamd/dkim
MAIL_RSPAMD_DIR=/etc/rspamd
MAIL_RSPAMD_USER=_rspamd
MAIL_MILTER=inet:127.0.0.1:11332
MAIL_CRON=/etc/cron.d/ghostnode-mail
MAIL_F2B=/etc/fail2ban/jail.d/ghostnode-mail.conf
MAIL_CERT_DIR=/etc/letsencrypt/live/ghostnode       # gemeinsames Zertifikat (setup_tls nimmt mail.<domain> dazu, solange der Mailserver an ist)
MAIL_PROBE_HOST=gmail-smtp-in.l.google.com          # nur Verbindungstest Port 25 (nichts wird gesendet)

mail_domain_ok() { [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ]; }
mail_load() {
    pf_load   # PF_DOMAIN (u<ID>@post.…) wird in DKIM/DNS/Status mitbenutzt – ohne das „PF_DOMAIN: unbound variable“
    if [ -f "$MAIL_CONF" ]; then . "$MAIL_CONF"; fi
    MAIL_ON=${MAIL_ON:-0}; MAIL_DOMAIN=${MAIL_DOMAIN:-${DOMAIN:-example.org}}; MAIL_RELAY=${MAIL_RELAY:-auto}
    MAIL_RBL=${MAIL_RBL:-0}; MAIL_VIRUS=${MAIL_VIRUS:-0}; MAIL_IPV6=${MAIL_IPV6:-0}
    MAIL_HOST=mail.$MAIL_DOMAIN; MAIL_DKIM_KEY=$MAIL_DKIM_DIR/$MAIL_DOMAIN.$MAIL_DKIM_SELECTOR.key
    return 0
}
mail_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MAIL_CONF" "${MAIL_CONF_VARS[@]}"; chmod 640 "$MAIL_CONF"; }
mail_tls_ok() { [ -s "$MAIL_CERT_DIR/fullchain.pem" ] && [ -s "$MAIL_CERT_DIR/privkey.pem" ]; }

mail_main_cf() {   # mail_main_cf MIT_BRIDGE(0|1) RELAY(0|1) → main.cf für den öffentlichen Mailserver (enthält keine Geheimnisse)
    local br=${1:-0} relay=${2:-0} protos=ipv4
    mail_load; [ "$MAIL_IPV6" = 1 ] && protos=all
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mail) – nicht von Hand ändern, wird bei install/update/„ghostnode mail …“ neu geschrieben
# Öffentlicher Mailserver: <name>@$MAIL_DOMAIN + u<ID>@$PF_DOMAIN → Webseite (Pipe), kein offenes Relay, keine SMTP-Anmeldung
compatibility_level = 3.6
myhostname = $MAIL_HOST
mydomain = $MAIL_DOMAIN
myorigin = \$mydomain
mydestination =
local_recipient_maps =
local_transport = error:5.1.1 keine lokalen Postfaecher auf diesem Server
alias_maps =
alias_database =
biff = no
append_dot_mydomain = no
readme_directory = no
smtputf8_enable = no
recipient_delimiter = +
authorized_submit_users = root, $APP_USER$(if declare -F mp_submit_users >/dev/null; then mp_submit_users; fi)

# ---- Eingang (öffentlich). Weiterleiten nur für mynetworks (Loopback + Docker-Netz der Dienste) – reject_unauth_destination vor allem anderen
inet_interfaces = $(pf_in_interfaces "$br")
inet_protocols = $protos
mynetworks = $(pf_in_networks "$br")
smtpd_relay_restrictions = $(pf_in_restrictions)
smtpd_recipient_restrictions = permit_mynetworks, reject_unauth_destination, reject_non_fqdn_recipient, reject_unlisted_recipient
smtpd_helo_required = yes
smtpd_helo_restrictions = permit_mynetworks, reject_invalid_helo_hostname, reject_non_fqdn_helo_hostname
smtpd_sender_restrictions = permit_mynetworks, reject_non_fqdn_sender, reject_unknown_sender_domain, check_sender_access texthash:$MAIL_SENDER_MAP
smtpd_data_restrictions = reject_unauth_pipelining, reject_multi_recipient_bounce
smtpd_reject_unlisted_recipient = yes
relay_recipient_maps = texthash:$MAIL_RCPT_MAP
disable_vrfy_command = yes
strict_rfc821_envelopes = yes
smtpd_banner = \$myhostname ESMTP
message_size_limit = $MAIL_MAX_BYTES
mailbox_size_limit = 0

# ---- Grenzen je Absender-Adresse (anvil) – lokale Dienste ausgenommen
anvil_rate_time_unit = 60s
smtpd_client_connection_count_limit = 10
smtpd_client_connection_rate_limit = 30
smtpd_client_message_rate_limit = 60
smtpd_client_recipient_rate_limit = 120
smtpd_client_event_limit_exceptions = \$mynetworks
smtpd_recipient_limit = 50
smtpd_soft_error_limit = 5
smtpd_hard_error_limit = 10
smtpd_error_sleep_time = 1s

# ---- postscreen (vor smtpd, master.cf): Bots, die zu früh senden, fliegen raus; Sperrlisten nur mit „ghostnode mail sperrlisten an“
postscreen_access_list = permit_mynetworks
postscreen_denylist_action = drop
postscreen_greet_action = enforce
EOF
    if [ "$MAIL_RBL" = 1 ]; then
        printf 'postscreen_dnsbl_sites = zen.spamhaus.org*3\npostscreen_dnsbl_threshold = 3\npostscreen_dnsbl_action = enforce\n'
    else
        printf 'postscreen_dnsbl_sites =\n'
    fi
    if mail_tls_ok; then
        cat <<EOF

# ---- TLS (Let's-Encrypt-Zertifikat „ghostnode“ mit $MAIL_HOST, erneuert über das Webroot-Verfahren von „ghostnode certs“)
smtpd_tls_cert_file = $MAIL_CERT_DIR/fullchain.pem
smtpd_tls_key_file = $MAIL_CERT_DIR/privkey.pem
smtpd_tls_security_level = may
smtpd_tls_protocols = !SSLv2, !SSLv3
smtpd_tls_mandatory_protocols = !SSLv2, !SSLv3, !TLSv1, !TLSv1.1
smtpd_tls_loglevel = 1
smtpd_tls_received_header = yes
EOF
    else
        printf '\n# ---- TLS: noch kein Zertifikat (ghostnode certs) – Annahme ohne Verschlüsselung\nsmtpd_tls_security_level = none\n'
    fi
    cat <<EOF

# ---- Spamfilter + DKIM-Signatur: rspamd als Milter (ein Ausfall hält Mails an, statt sie ungeprüft/unsigniert durchzulassen)
smtpd_milters = $MAIL_MILTER
non_smtpd_milters = \$smtpd_milters
milter_default_action = tempfail
milter_protocol = 6
milter_mail_macros = i {mail_addr} {client_addr} {client_name} {auth_authen}

# ---- Zustellung ins Postfach der Webseite
relay_domains = $(pf_in_domains)
transport_maps = texthash:$PF_TRANSPORT_MAP
${PF_TRANSPORT}_destination_recipient_limit = 1
EOF
    if [ "$relay" = 1 ]; then pf_relay_cf
    else
        cat <<EOF

# ---- Nach außen: direkt (Port 25, TLS wenn möglich) – braucht PTR $MAIL_HOST beim Server-Anbieter
smtp_tls_security_level = may
smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt
smtp_tls_loglevel = 1
smtp_helo_name = \$myhostname
smtp_address_preference = ipv4
EOF
    fi
    if declare -F mp_main_cf_extra >/dev/null; then mp_main_cf_extra; fi   # 9.6: Mail-Programme (Kopie nach Dovecot) – nur wenn an
}
mail_master_block() {   # postscreen vor smtpd (master.cf)
    cat <<'EOF'
# >>> ghostnode-mail (erzeugt von ghostnode-root.sh – öffentlicher Mailserver: postscreen vor smtpd)
smtp      inet  n       -       y       -       1       postscreen
smtpd     pass  -       -       y       -       -       smtpd
dnsblog   unix  -       -       y       -       0       dnsblog
tlsproxy  unix  -       -       y       -       0       tlsproxy
# <<< ghostnode-mail
EOF
}
mail_master_cf_merge() {   # mail_master_cf_merge DATEI AN(0|1) → master.cf: an = eigene smtp/smtpd/dnsblog/tlsproxy-Zeilen (alte auskommentiert), aus = Originale zurück
    awk -v on="${2:-0}" '
        /^# >>> ghostnode-mail/ { skip = 1; next }
        /^# <<< ghostnode-mail/ { skip = 0; next }
        skip { next }
        { line = $0; if (substr(line, 1, 10) == "#gn-mail# ") line = substr(line, 11) }
        on == 1 && line ~ /^(smtp[ \t]+inet|smtpd[ \t]+pass|dnsblog[ \t]+unix|tlsproxy[ \t]+unix)[ \t]/ { print "#gn-mail# " line; cont = 1; next }
        on == 1 && cont && line ~ /^[ \t]+[^ \t]/ { print "#gn-mail# " line; next }
        { cont = 0; print line }' "$1"
    if [ "${2:-0}" = 1 ]; then mail_master_block; fi
}
mail_ufw_rule() { echo "allow 25/tcp"; }   # die einzige öffentliche Port-25-Regel – nur, solange der Mailserver an ist

mail_sender_map() {   # eigene Domains als Absender (MAIL FROM) von außen ablehnen – lokale Dienste/Webseite sind vorher per permit_mynetworks durch
    printf '# erzeugt von ghostnode-root.sh (ghostnode mail)\n%s REJECT Absender dieser Domain nur ueber diesen Server\n%s REJECT Absender dieser Domain nur ueber diesen Server\n' "$MAIL_DOMAIN" "$PF_DOMAIN"
}
mail_sync() {   # Empfänger-Liste aus der Webseite (als Web-Benutzer, ohne DB-Zugang für Postfix) → texthash; nur bei Änderung neu laden
    mail_load
    local out tmp
    out=$(runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --export-addresses 2>/dev/null) || { warn "Empfänger-Liste nicht gelesen – die alte bleibt."; return 1; }
    out=$(printf '%s\n' "$out" | grep -E '^[a-z0-9._-]{1,64}@[a-z0-9.-]{4,200} OK$' || true)
    [ -n "$out" ] || { warn "Empfänger-Liste leer – die alte bleibt."; return 1; }
    if [ -f "$MAIL_RCPT_MAP" ] && [ "$(grep -v '^#' "$MAIL_RCPT_MAP")" = "$out" ]; then return 0; fi
    tmp=$(mktemp "$MAIL_RCPT_MAP.XXXXXX")
    { echo "# erzeugt von ghostnode-root.sh (ghostnode mail sync, alle 2 min) – gültige Empfänger aus der Webseite, nicht von Hand ändern"; printf '%s\n' "$out"; } > "$tmp"
    chmod 644 "$tmp"; mv -f "$tmp" "$MAIL_RCPT_MAP"
    if is_active postfix; then postfix reload >/dev/null 2>&1 || true; fi
    return 0
}
mail_dkim_key() {   # 2048-Bit-RSA, nur für rspamd lesbar (0600) – wird nie ausgegeben; vorhandener Schlüssel bleibt (DNS bleibt gültig)
    mail_load
    install -d -m 0750 "$MAIL_DKIM_DIR"; chown "$MAIL_RSPAMD_USER:$MAIL_RSPAMD_USER" "$MAIL_DKIM_DIR" 2>/dev/null || true
    if [ ! -s "$MAIL_DKIM_KEY" ]; then
        local tmp; tmp=$(umask 077; mktemp "$MAIL_DKIM_KEY.XXXXXX")
        openssl genrsa -out "$tmp" 2048 >/dev/null 2>&1 || { rm -f "$tmp"; warn "DKIM-Schlüssel ließ sich nicht erzeugen (openssl)."; return 1; }
        mv -f "$tmp" "$MAIL_DKIM_KEY"
        ok "DKIM-Schlüssel erzeugt (Selektor $MAIL_DKIM_SELECTOR, 2048 Bit) – DNS-Eintrag: ghostnode mail dns"
    fi
    chown "$MAIL_RSPAMD_USER:$MAIL_RSPAMD_USER" "$MAIL_DKIM_KEY" 2>/dev/null || true; chmod 600 "$MAIL_DKIM_KEY"
}
mail_dkim_pub() {   # öffentlicher Teil (Base64, eine Zeile) – der private Schlüssel verlässt die Datei nie
    openssl rsa -in "$MAIL_DKIM_KEY" -pubout 2>/dev/null | grep -v '^-----' | tr -d '\n'
}
mail_rspamd_files() {   # mail_rspamd_files ZIEL – eigene Einstellungen in local.d (Rest bleibt die Paket-Vorgabe)
    local d=$1/local.d
    install -d -m 0755 "$d"
    printf '# erzeugt von ghostnode-root.sh – Milter nur auf 127.0.0.1\nbind_socket = "127.0.0.1:11332";\nmilter = yes;\ntimeout = 120s;\nupstream "local" {\n  default = yes;\n  self_scan = yes;\n}\n' > "$d/worker-proxy.inc"
    printf '# erzeugt von ghostnode-root.sh – Steuerung nur über einen Unix-Socket (root/_rspamd), nie im Netz\nbind_socket = "/run/rspamd/controller.sock mode=0600";\n' > "$d/worker-controller.inc"
    printf '# erzeugt von ghostnode-root.sh – ab 15 Punkten abgelehnt, ab 6 als Spam markiert (Postfach: Ordner „Spam“); Greylisting aus (braucht Redis)\nreject = 15;\nadd_header = 6;\ngreylist = null;\n' > "$d/actions.conf"
    printf '# erzeugt von ghostnode-root.sh – X-Spam-Status setzen und fremde gleichnamige Kopfzeilen entfernen\nuse = ["x-spam-status", "authentication-results"];\nskip_local = false;\nskip_authenticated = true;\nextended_spam_headers = false;\nroutines {\n  x-spam-status { remove = 1; }\n  authentication-results { remove = 1; }\n}\n' > "$d/milter_headers.conf"
    printf '# erzeugt von ghostnode-root.sh – nur diese Netze gelten als „lokal“ (DKIM-Signatur): Loopback + Docker-Netz der Dienste\nlocal_addrs = ["127.0.0.0/8", "::1", "%s"];\n' "$PF_NET_SUBNET" > "$d/options.inc"
    cat > "$d/dkim_signing.conf" <<EOF
# erzeugt von ghostnode-root.sh – ausgehende Mails von $MAIL_DOMAIN (und Unterdomains wie $PF_DOMAIN) mit Selektor $MAIL_DKIM_SELECTOR signieren
enabled = true;
sign_local = true;
sign_authenticated = true;
use_domain = "header";
use_esld = true;
allow_username_mismatch = true;
allow_hdrfrom_mismatch = false;
selector = "$MAIL_DKIM_SELECTOR";
domain {
  "$MAIL_DOMAIN" {
    selector = "$MAIL_DKIM_SELECTOR";
    path = "$MAIL_DKIM_KEY";
  }
}
EOF
    printf '# erzeugt von ghostnode-root.sh – Greylisting braucht Redis (nicht eingerichtet)\nenabled = false;\n' > "$d/greylist.conf"
    if [ "$MAIL_RBL" = 1 ]; then rm -f "$d/rbl.conf"
    else printf '# erzeugt von ghostnode-root.sh – DNS-Sperrlisten aus (Nutzungsbedingungen der Listen prüfen; an: ghostnode mail sperrlisten an)\nenabled = false;\n' > "$d/rbl.conf"; fi
    if [ "$MAIL_VIRUS" = 1 ]; then
        printf '# erzeugt von ghostnode-root.sh – ClamAV (ghostnode mail virenscan an): Viren werden abgelehnt\nclamav {\n  type = "clamav";\n  action = "reject";\n  scan_mime_parts = true;\n  symbol = "CLAM_VIRUS";\n  servers = "/run/clamav/clamd.ctl";\n  log_clean = false;\n}\n' > "$d/antivirus.conf"
    else rm -f "$d/antivirus.conf"; fi
}
mail_init() {   # rspamd (Debian-Paket) + DKIM-Schlüssel + eigene Einstellungen; ClamAV nur mit MAIL_VIRUS=1
    mail_load
    mail_domain_ok "$MAIL_DOMAIN" || { warn "Ungültige Mail-Domain „$MAIL_DOMAIN“ (MAIL_DOMAIN in $MAIL_CONF)."; return 1; }
    if ! dpkg -s rspamd >/dev/null 2>&1; then
        apt-get install -y -qq rspamd >/dev/null || { warn "rspamd ließ sich nicht installieren."; return 1; }
        ok "rspamd installiert (Debian-Paket, Apache-2.0)"
    fi
    if [ "$MAIL_VIRUS" = 1 ] && ! dpkg -s clamav-daemon >/dev/null 2>&1; then
        apt-get install -y -qq clamav-daemon clamav-freshclam >/dev/null || { warn "ClamAV ließ sich nicht installieren – Virenscan bleibt aus."; MAIL_VIRUS=0; mail_save; }
    fi
    mail_dkim_key || return 1
    mail_rspamd_files "$MAIL_RSPAMD_DIR"
    if command -v rspamadm >/dev/null 2>&1 && ! rspamadm configtest >/dev/null 2>&1; then warn "rspamd-Einstellungen ungültig (rspamadm configtest)."; return 1; fi
    if [ "$MAIL_VIRUS" = 1 ]; then svc enable clamav-freshclam || true; svc enable clamav-daemon || true
    else svc stop clamav-daemon >/dev/null 2>&1 || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable clamav-daemon >/dev/null 2>&1 || true; fi
    svc enable rspamd; svc restart rspamd
    return 0
}
mail_prepare() {   # aus setup_postbox (nur Phase 2): Karten + rspamd bereit, bevor main.cf sie nennt
    mail_load
    mail_sender_map > "$MAIL_SENDER_MAP"; chmod 644 "$MAIL_SENDER_MAP"
    mail_sync || [ -s "$MAIL_RCPT_MAP" ] || return 1   # ohne Liste lieber gar nicht öffentlich annehmen
    [ -s "$MAIL_DKIM_KEY" ] && [ -f "$MAIL_RSPAMD_DIR/local.d/dkim_signing.conf" ] || mail_init || return 1
    local before after
    before=$(cat "$MAIL_RSPAMD_DIR"/local.d/* 2>/dev/null | md5sum)
    mail_rspamd_files "$MAIL_RSPAMD_DIR"
    after=$(cat "$MAIL_RSPAMD_DIR"/local.d/* 2>/dev/null | md5sum)
    if [ "$before" != "$after" ]; then svc restart rspamd || true; fi   # nur bei Änderung (z. B. nach einem Update)
    return 0
}
mail_cron_text() {
    local self; self=$(readlink -f "$0")
    printf '# erzeugt von ghostnode-root.sh (ghostnode mail) – Empfänger-Liste aus der Webseite, DNS-Prüfung stündlich\nSHELL=/bin/sh\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n*/2 * * * * root bash %s mail sync >/dev/null 2>&1\n23 * * * * root bash %s mail check --leise >/dev/null 2>&1\n' "$self" "$self"
}
mail_f2b_text() { printf '# erzeugt von ghostnode-root.sh (ghostnode mail) – wiederholte SMTP-Angriffe sperren\n[postfix]\nenabled = true\nbackend = systemd\nmode = aggressive\n'; }
mail_apply_host() {   # mail_apply_host AN(0|1) – Firewall, Cron, fail2ban passend zum Zustand (idempotent)
    # shellcheck disable=SC2046
    if [ "${1:-0}" = 1 ]; then
        if command -v ufw >/dev/null 2>&1; then ufw $(mail_ufw_rule) comment 'Mailserver (SMTP)' >/dev/null 2>&1 || warn "ufw-Regel für Port 25 nicht gesetzt."; fi
        mail_cron_text > "$MAIL_CRON"; chmod 644 "$MAIL_CRON"
        if [ -d "$(dirname "$MAIL_F2B")" ]; then mail_f2b_text > "$MAIL_F2B"; svc restart fail2ban >/dev/null 2>&1 || true; fi
    else
        if command -v ufw >/dev/null 2>&1; then ufw delete $(mail_ufw_rule) >/dev/null 2>&1 || true; fi
        rm -f "$MAIL_CRON"
        if [ -f "$MAIL_F2B" ]; then rm -f "$MAIL_F2B"; svc restart fail2ban >/dev/null 2>&1 || true; fi
    fi
}
mail_tcp_probe() {   # mail_tcp_probe HOST PORT → 0, wenn ein SMTP-Gruß (220) kommt; sendet nur QUIT
    timeout 10 bash -c 'exec 3<>"/dev/tcp/$1/$2" || exit 1; IFS= read -r -t 8 l <&3 || exit 1; printf "QUIT\r\n" >&3; case "$l" in 220*) exit 0 ;; *) exit 1 ;; esac' _ "$1" "$2" 2>/dev/null
}
mail_test_out() {   # Port 25 nach außen erreichbar? (nur Verbindung + Gruß, es wird nichts gesendet)
    if mail_tcp_probe "$MAIL_PROBE_HOST" 25; then ok "Port 25 nach außen offen ($MAIL_PROBE_HOST antwortet) – direkter Versand möglich (PTR $MAIL_HOST beim Server-Anbieter setzen)."; return 0; fi
    warn "Port 25 nach außen gesperrt oder gefiltert ($MAIL_PROBE_HOST antwortet nicht) – Versand über das SMTP-Konto nötig (MAIL_RELAY=1) oder beim Anbieter freischalten lassen."
    return 1
}
mail_public_ip6() { ip -6 route get 2001:4860:4860::8888 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -1; }
mail_dns() {   # DNS-Einträge zum Anlegen ausgeben (öffentlicher DKIM-Schlüssel, nie der private)
    mail_load
    local ip ip6 pub spf="v=spf1 mx -all"
    ip=$(public_ip); ip6=""; [ "$MAIL_IPV6" = 1 ] && ip6=$(mail_public_ip6)
    [ "$MAIL_RELAY" = 1 ] && spf="v=spf1 mx include:<SPF-Eintrag des SMTP-Anbieters ${SMTP_HOST:-?}> -all"
    pub=$( [ -s "$MAIL_DKIM_KEY" ] && mail_dkim_pub )
    echo "  DNS-Einträge für $MAIL_DOMAIN (beim DNS-Anbieter anlegen, TTL z. B. 3600):"
    printf '    %-34s %-5s %s\n' "$MAIL_HOST." A "${ip:-<öffentliche IPv4>}"
    [ -n "$ip6" ] && printf '    %-34s %-5s %s\n' "$MAIL_HOST." AAAA "$ip6"
    printf '    %-34s %-5s %s\n' "$MAIL_DOMAIN." MX "10 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "$PF_DOMAIN." MX "10 $MAIL_HOST."
    printf '    %-34s %-5s "%s"\n' "$MAIL_DOMAIN." TXT "$spf"
    printf '    %-34s %-5s "%s"\n' "$PF_DOMAIN." TXT "$spf"
    printf '    %-34s %-5s "%s"\n' "$MAIL_HOST." TXT "v=spf1 a -all"   # SPF für den HELO-Namen (sonst SPF_HELO_NONE)
    if [ -n "$pub" ]; then
        local v="v=DKIM1; k=rsa; p=$pub"
        printf '    %-34s %-5s "%s"\n' "$MAIL_DKIM_SELECTOR._domainkey.$MAIL_DOMAIN." TXT "$v"
        echo "      (viele Anbieter brauchen lange TXT-Werte in Stücken: $(printf '%s' "$v" | fold -w 250 | sed 's/.*/"&"/' | paste -sd ' ' -))"
    else echo "    DKIM: noch kein Schlüssel – zuerst: ghostnode mail init"; fi
    printf '    %-34s %-5s "%s"\n' "_dmarc.$MAIL_DOMAIN." TXT "v=DMARC1; p=quarantine; rua=mailto:postmaster@$MAIL_DOMAIN"
    echo "  PTR (Rückwärtsauflösung) – beim Server-Anbieter, nicht im DNS der Domain: ${ip:-<IPv4>} → $MAIL_HOST${ip6:+ und $ip6 → $MAIL_HOST}"
    echo "  ⚠ Der MX-Eintrag leitet ALLE Mails für $MAIL_DOMAIN hierher – Postfächer bei einem anderen Anbieter bekommen danach nichts mehr."
    [ "$MAIL_RELAY" = 1 ] && echo "  Versand läuft über das SMTP-Konto (${SMTP_HOST:-?}): dort muss $MAIL_DOMAIN als Absender-Domain erlaubt sein; den genauen SPF-include nennt der Anbieter."
    return 0
}
mail_txt() { dig +short TXT "$1" 2>/dev/null | sed 's/" "//g; s/^"//; s/"$//'; }
mail_check() {   # DNS prüfen (MX, A, SPF, DKIM = eigener Schlüssel, DMARC, PTR) → Ausgabe + Stand für die Admin-Karte
    mail_load
    local quiet=0 ip r k v pub; [ "${1:-}" = --leise ] && quiet=1
    command -v dig >/dev/null 2>&1 || apt-get install -y -qq bind9-dnsutils >/dev/null 2>&1 || apt-get install -y -qq dnsutils >/dev/null 2>&1 || true
    ip=$(public_ip)
    declare -A R
    r=$(dig +short MX "$MAIL_DOMAIN" 2>/dev/null); if [ -z "$r" ]; then R[mx]=fehlt; elif grep -qiE "(^| )$MAIL_HOST\.?$" <<<"$r"; then R[mx]=ok; else R[mx]=falsch; fi
    r=$(dig +short A "$MAIL_HOST" 2>/dev/null); if [ -z "$r" ]; then R[a]=fehlt; elif [ -n "$ip" ] && grep -qx "$ip" <<<"$r"; then R[a]=ok; else R[a]=falsch; fi
    r=$(mail_txt "$MAIL_DOMAIN" | grep -i '^v=spf1' || true); if [ -z "$r" ]; then R[spf]=fehlt; elif grep -qiE '(^| )(mx|a:'"$MAIL_HOST"'|ip4:'"${ip:-x}"')( |$)|include:' <<<"$r"; then R[spf]=ok; else R[spf]=falsch; fi
    r=$(mail_txt "$MAIL_DKIM_SELECTOR._domainkey.$MAIL_DOMAIN"); pub=$( [ -s "$MAIL_DKIM_KEY" ] && mail_dkim_pub )
    if [ -z "$r" ]; then R[dkim]=fehlt; elif [ -n "$pub" ] && [ "$(sed -n 's/.*p=\([A-Za-z0-9+\/=]*\).*/\1/p' <<<"${r// /}")" = "$pub" ]; then R[dkim]=ok; else R[dkim]=falsch; fi
    r=$(mail_txt "_dmarc.$MAIL_DOMAIN" | grep -i '^v=DMARC1' || true); if [ -z "$r" ]; then R[dmarc]=fehlt; else R[dmarc]=ok; fi
    r=$( [ -n "$ip" ] && dig +short -x "$ip" 2>/dev/null ); if [ -z "$r" ]; then R[ptr]=fehlt; elif grep -qix "$MAIL_HOST\.\?" <<<"$r"; then R[ptr]=ok; else R[ptr]=falsch; fi
    { for k in mx a spf dkim dmarc ptr; do echo "$k=${R[$k]}"; done; echo "time=$(date +%s)"; } > "$MAIL_DNS_CACHE.tmp" && mv -f "$MAIL_DNS_CACHE.tmp" "$MAIL_DNS_CACHE"
    mail_state_write
    if [ "$quiet" = 0 ]; then
        for k in mx a spf dkim dmarc ptr; do v=${R[$k]}; if [ "$v" = ok ]; then ok "$k: passt"; else warn "$k: $v"; fi; done
        echo "  Port 25 von außen lässt sich vom Server selbst nicht prüfen – mit einem externen SMTP-Test (z. B. Telnet von einem anderen Rechner) nachsehen."
    fi
    for k in mx a spf dkim dmarc ptr; do [ "${R[$k]}" = ok ] || return 1; done
    return 0
}
mail_state_write() {   # Stand für den Agent (Admin-Karte) – nur Ja/Nein-Werte, Domain und DNS-Ergebnisse, nie Schlüssel
    mail_load
    local d="" t=0 k v tls=false dkim=false
    if [ -f "$MAIL_DNS_CACHE" ]; then
        while IFS='=' read -r k v; do
            case "$k" in mx|a|spf|dkim|dmarc|ptr) [[ "$v" =~ ^(ok|fehlt|falsch)$ ]] && d+="${d:+,}\"$k\":\"$v\"" ;; time) [[ "$v" =~ ^[0-9]{1,12}$ ]] && t=$v ;; esac
        done < "$MAIL_DNS_CACHE"
    fi
    mail_tls_ok && tls=true; [ -s "$MAIL_DKIM_KEY" ] && dkim=true
    mail_domain_ok "$MAIL_DOMAIN" || return 0
    install -d -m 0750 "$(dirname "$MAIL_STATE")"
    printf '{"on":%s,"domain":"%s","relay":%s,"rbl":%s,"virus":%s,"tls":%s,"dkim":%s,"dkim_selector":"%s","dns":{%s},"dns_time":%s,"updated":%s}\n' \
        "$([ "$MAIL_ON" = 1 ] && echo true || echo false)" "$MAIL_DOMAIN" "$([ "$MAIL_RELAY" = 1 ] && echo true || echo false)" \
        "$([ "$MAIL_RBL" = 1 ] && echo true || echo false)" "$([ "$MAIL_VIRUS" = 1 ] && echo true || echo false)" "$tls" "$dkim" "$MAIL_DKIM_SELECTOR" "$d" "$t" "$(date +%s)" > "$MAIL_STATE.tmp"
    chmod 640 "$MAIL_STATE.tmp"; mv -f "$MAIL_STATE.tmp" "$MAIL_STATE"
}
mail_status() {
    mail_load
    echo "  Mailserver:    $([ "$MAIL_ON" = 1 ] && echo an || echo aus) – Adressen <name>@$MAIL_DOMAIN (+ u<ID>@$PF_DOMAIN)"
    echo "  Postfix:       $(is_active postfix && echo läuft || echo 'läuft nicht') · rspamd: $(is_active rspamd && echo läuft || echo 'läuft nicht')"
    echo "  Ausgang:       $(case "$MAIL_RELAY" in 1) echo "über das SMTP-Konto (${SMTP_HOST:-fehlt})" ;; 0) echo 'direkt (Port 25)' ;; *) echo 'automatisch (wird bei „mail an“ getestet)' ;; esac)"
    echo "  DKIM:          $([ -s "$MAIL_DKIM_KEY" ] && echo "Selektor $MAIL_DKIM_SELECTOR (Schlüssel vorhanden, 0$(stat -c '%a' "$MAIL_DKIM_KEY" 2>/dev/null))" || echo 'kein Schlüssel (ghostnode mail init)')"
    echo "  TLS:           $(mail_tls_ok && echo "$MAIL_CERT_DIR" || echo 'kein Zertifikat (ghostnode certs)')"
    echo "  Sperrlisten:   $([ "$MAIL_RBL" = 1 ] && echo an || echo aus) · Virenscan: $([ "$MAIL_VIRUS" = 1 ] && echo an || echo aus)"
    echo "  Empfänger:     $(grep -vc '^#' "$MAIL_RCPT_MAP" 2>/dev/null || echo 0) Adressen in der Liste"
    echo "  Warteschlange: $(postqueue -p 2>/dev/null | tail -1 || true)"
}
mail_on_cmd() {   # ghostnode mail an
    mail_load
    mail_domain_ok "$MAIL_DOMAIN" && [ "$MAIL_DOMAIN" != "$PF_DOMAIN" ] || die "Ungültige Mail-Domain „$MAIL_DOMAIN“ (MAIL_DOMAIN in $MAIL_CONF)."
    if [ "${YES:-0}" != 1 ] && [ -t 0 ]; then
        echo "  ⚠ Danach nimmt dieser Server Mails für $MAIL_DOMAIN an (Port 25 öffentlich). Der MX-Eintrag leitet ALLE Mails der Domain hierher –"
        echo "    Postfächer bei einem anderen Anbieter bekommen dann nichts mehr. DNS-Einträge: ghostnode mail dns"
        local a; read -r -p "  Mailserver einschalten? (ja/nein) " a; [ "$a" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    pf_load; PF_ON=1; pf_save
    step "Öffentlicher Mailserver – <name>@$MAIL_DOMAIN"
    mail_init || die "Spamfilter/DKIM nicht eingerichtet – Mailserver bleibt aus."
    if [ "$MAIL_RELAY" != 0 ] && [ "$MAIL_RELAY" != 1 ]; then   # automatisch: direkt, wenn Port 25 nach außen offen ist
        if mail_test_out; then MAIL_RELAY=0; elif pf_relay_ok; then MAIL_RELAY=1; ok "Versand nach außen über das SMTP-Konto ($SMTP_HOST)."
        else MAIL_RELAY=0; warn "Kein SMTP-Konto für den Versand (ghostnode secrets) – Mails nach außen bleiben in der Warteschlange, bis Port 25 frei ist."; fi
    fi
    MAIL_ON=1; mail_save
    ( mail_cert ) || warn "Kein Zertifikat für $MAIL_HOST – Mails kommen zunächst ohne TLS an (später: ghostnode certs)."
    if ! ( setup_postbox ); then
        MAIL_ON=0; mail_save; ( setup_postbox ) || true
        die "Mailserver nicht eingeschaltet – zurück auf das interne Postfach (Details oben)."
    fi
    mail_check --leise || warn "DNS noch nicht vollständig – Einträge: ghostnode mail dns · prüfen: ghostnode mail check"
    ok "Mailserver an – Adressen <name>@$MAIL_DOMAIN. Admin-Karte: 🖥 Server → 📧 Mailserver"
}
mail_off() {   # ghostnode mail aus – zurück auf Phase 1 (nur lokal, Port 25 zu); DKIM-Schlüssel bleibt (DNS bleibt gültig)
    if declare -F mp_on >/dev/null && mp_on; then mp_off_cmd; fi   # 9.6: ohne Mailserver keine Mail-Programme / kein Webmailer
    mail_load; MAIL_ON=0; mail_save
    if pf_enabled; then ( setup_postbox ) || warn "Postfix nicht neu eingerichtet – ghostnode postfach status"; fi
    mail_apply_host 0
    svc stop rspamd >/dev/null 2>&1 || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable rspamd >/dev/null 2>&1 || true
    svc stop clamav-daemon >/dev/null 2>&1 || true
    runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-mail-domain= >/dev/null 2>&1 || true
    mail_state_write
    ok "Mailserver aus – Postfix nimmt nur noch lokal an, Port 25 ist zu. Mails in den Postfächern bleiben. Wieder an: ghostnode mail an"
}
mail_cert() {   # mail.<domain> ins gemeinsame Zertifikat „ghostnode“ aufnehmen (gleiches Webroot-Verfahren wie „ghostnode certs“)
    mail_load
    if [ -s "$MAIL_CERT_DIR/fullchain.pem" ] && openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -text 2>/dev/null | grep -q "DNS:$MAIL_HOST\b"; then return 0; fi
    declare -F setup_tls >/dev/null || return 1
    setup_tls
}
mail_toggle() {   # mail_toggle VAR an|aus TEXT
    local var=$1 val
    case "${2:-}" in an|on|1) val=1 ;; aus|off|0) val=0 ;; *) die "Aufruf: ghostnode mail $3 an|aus" ;; esac
    mail_load; printf -v "$var" '%s' "$val"; mail_save
    if [ "$MAIL_ON" = 1 ]; then mail_init || warn "rspamd nicht neu eingerichtet."; ( setup_postbox ) || warn "Postfix nicht neu eingerichtet."; fi
    ok "$3: $([ "$val" = 1 ] && echo an || echo aus)"
}
cmd_mail() {   # ghostnode mail [status|an|aus|init|dns|check|test-ausgang|sync|relay an|aus|auto|virenscan an|aus|sperrlisten an|aus|programme …|webmail …]
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "Die Webseite läuft nicht auf diesem Server – der Mailserver gehört zum Postfach der Webseite."
    mail_load
    local sub=${ARGS[0]:-status}
    case "$sub" in status|dns|check|pruefen|prüfen|test-ausgang|ausgang) ;; *) if pf_mcow_live; then [ "$sub" = sync ] && exit 0; die "Mailcow hält die Mail-Ports – der eigene Mail-Stack ruht. Zuerst: ghostnode mailcow zurueck"; fi ;; esac
    case "$sub" in
        status) mail_status
            if declare -F mp_on >/dev/null; then echo "  Mail-Programme: $(mp_on && echo an || echo aus) · Webmail: $(rcw_on && echo an || echo aus) – Details: ghostnode mail programme status"; fi ;;
        programme|programm|mailprogramme) cmd_mailprog ;;
        webmail) cmd_webmail ;;
        an|ein|on) mail_on_cmd ;;
        aus|off) mail_off ;;
        init) mail_init || die "rspamd/DKIM nicht eingerichtet."; mail_state_write; mail_dns ;;
        dns) mail_dns; if declare -F mp_dns >/dev/null; then mp_dns; fi ;;
        check|pruefen|prüfen)
            local crc=0; mail_check "${ARGS[1]:-}" || crc=1
            if [ "${ARGS[1]:-}" != --leise ] && declare -F mp_check >/dev/null; then mp_check || crc=1; fi   # 9.6: nur Dienste/Ports/Zertifikat
            [ "$crc" = 0 ] || exit 1 ;;
        test-ausgang|ausgang) mail_test_out || exit 1 ;;
        sync) [ "$MAIL_ON" = 1 ] || exit 0; mail_sync || exit 1
            if declare -F mp_sync >/dev/null; then mp_sync || exit 1; fi ;;
        relay)
            case "${ARGS[1]:-}" in an|1) MAIL_RELAY=1 ;; aus|0) MAIL_RELAY=0 ;; auto) MAIL_RELAY=auto ;; *) die "Aufruf: ghostnode mail relay an|aus|auto" ;; esac
            [ "$MAIL_RELAY" = 1 ] && ! pf_relay_ok && warn "Kein brauchbares SMTP-Konto (ghostnode secrets) – Versand bleibt direkt."
            mail_save; if [ "$MAIL_ON" = 1 ]; then ( setup_postbox ) || warn "Postfix nicht neu eingerichtet."; fi; ok "Versand nach außen: MAIL_RELAY=$MAIL_RELAY" ;;
        virenscan|clamav) mail_toggle MAIL_VIRUS "${ARGS[1]:-}" Virenscan ;;
        sperrlisten|rbl) mail_toggle MAIL_RBL "${ARGS[1]:-}" Sperrlisten
            [ "$MAIL_RBL" = 1 ] && echo "  Hinweis: Spamhaus ist nur für kleine, nicht-kommerzielle Nutzung frei und blockt Anfragen über öffentliche Resolver (8.8.8.8 …) – Bedingungen prüfen." ;;
        *) die "Aufruf: ghostnode mail [status|an|aus|init|dns|check|test-ausgang|sync|relay an|aus|auto|virenscan an|aus|sperrlisten an|aus|programme [status|an|aus]|webmail [status|an|aus|update]]" ;;
    esac
}
# <<< gn-mail
# >>> gn-mailprog (9.6: Mail-Programme IMAP/POP3/SMTP + Webmailer Roundcube – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mailprog_root_test.sh)
# „ghostnode mail programme an“ (braucht „ghostnode mail an“ + Zertifikat für mail.<domain>):
#   • Dovecot (Debian-Pakete, MIT/LGPL-2.1): IMAP 993 + POP3 995 nur mit TLS, Maildir unter /var/vmail/u<ID> (Benutzer vmail), Filter (Sieve,
#     nur 127.0.0.1:4190 für den Webmailer). Die EIGENE dovecot.conf ersetzt die des Pakets ganz (keine System-Konten, kein PAM).
#   • Anmeldung nur mit App-Passwörtern der Webseite: passdb „checkpassword“ → Helfer gn-mail-auth → http://127.0.0.1:<Apache>/mailauth.php
#     (gemeinsames Geheimnis, nie das Webseiten-Passwort; Rechte, Bremse und Protokoll macht die Webseite – inc/modules/mailprog.php).
#   • Zustellung doppelt: jede Mail geht wie bisher ins Postfach der Webseite (Pipe) UND als Kopie per LMTP nach Dovecot –
#     über virtual_alias_maps „adresse → adresse, u<ID>@mailbox.ghostnode.invalid“ (Liste aus der Webseite, alle 2 min). Spam → Ordner „Junk“ (Sieve).
#   • Senden: Postfix 587 (STARTTLS) + 465 (TLS) mit Anmeldung über Dovecot, Absender nur die eigenen Adressen (smtpd_sender_login_maps),
#     höchstens 10 Empfänger je Mail, Tagesgrenze der Webseite (Policy-Dienst tools/mail-policy.php), DKIM über den vorhandenen rspamd-Milter.
#     Port 25 bleibt ohne Anmeldung (kein Relay) – alle SASL-Einstellungen stehen nur an den beiden Submission-Diensten in master.cf.
# „ghostnode mail webmail an“: Roundcube (GPL-3.0-or-later, feste Version + SHA-256 + Signatur des Release-Schlüssels) unter https://mail.<domain>/,
#   eigener PHP-FPM-Pool/Benutzer „roundcube“, SQLite in /var/lib/roundcube (0700), Anmeldung über „Mit GhostNode anmelden“ (Recht mail.webmail):
#   Roundcube bekommt von der Webseite ein 12-h-Sitzungspasswort (oauth_password_claim) – kein Master-Passwort, kein XOAUTH2.
# Nichts davon wird ohne den Befehl eingeschaltet; „ghostnode update“ hält nur, was an ist.
# Dovecot 2.3 (Debian 12, Ubuntu 22.04/24.04) UND 2.4 (Debian 13, Ubuntu 26.04) – erkannt über „dovecot --version“:
#   2.3: alte Konfigurations-Sprache, Anmeldung über passdb „checkpassword“ (Helfer gn-mail-auth: Shell + PHP).
#   2.4: neue Konfigurations-Sprache (dovecot_config_version, mail_driver/mail_path, ssl_server_cert_file, benannte Blöcke); „checkpassword“ gibt es
#        dort nicht mehr → passdb „lua“ (Paket dovecot-auth-lua) mit gn-mail-auth.lua: dieselbe Anfrage an mailauth.php über den eingebauten
#        HTTP-Client von Dovecot – kein fremdes Programm, nichts über Argumente, Geheimnis aus derselben Datei, auth-worker läuft als „dovecot“.
#   Andere Versionen werden abgelehnt statt halb eingerichtet. Vorbild für Abläufe: Dovecot-/Postfix-/Roundcube-Doku (siehe inc/modules/mailprog.php) – kein fremder Code.
MP_CONF=$CONF_DIR/mailprog.conf
MP_CONF_VARS=(MP_ON MP_QUOTA_MB RCW_ON RCW_INSTALLED RCW_PREV RCW_UPDATED)
MP_ENV=$CONF_DIR/mailprog.env                      # MP_AUTH_SECRET für die Webseite (0640 root:$APP_USER) – Hauptkopie, im Backup der Einstellungen
MP_RUN_DIR=/etc/ghostnode-mail                     # Arbeitskopien für dovecot/roundcube – die dürfen $CONF_DIR (0750 root:$APP_USER) nicht betreten; Ordner 0755, Dateien 0640 root:<Dienst>
MP_HELPER_SECRET=$MP_RUN_DIR/mail-auth.secret      # dieselbe Zeichenfolge für den Helfer (0640 root:dovecot) – nie auf dem Bildschirm
MP_LMTP_DOMAIN=mailbox.ghostnode.invalid           # interne Zustell-Domain (= MP_LMTP_DOMAIN der Webseite)
MP_VMAIL_USER=vmail
MP_VMAIL_DIR=/var/vmail
MP_DOVECOT_DIR=/etc/dovecot
MP_DOVECOT_USERS=$MP_DOVECOT_DIR/gn-users           # Postfach-Liste (passwd-file, ohne Passwörter; Zusatz: Hauptadresse für die Abwesenheitsnotiz)
MP_DOVECOT_GROUP=dovecot
MP_SIEVE_DIR=/var/lib/ghostnode/sieve
MP_LIB=/usr/local/lib/ghostnode
MP_HELPER=$MP_LIB/gn-mail-auth
MP_HELPER_LUA=$MP_LIB/gn-mail-auth.lua             # Dovecot 2.4: passdb lua
MP_ALIAS_MAP=$PF_POSTFIX_DIR/gn_mailprog_alias      # adresse → adresse, u<ID>@mailbox… (Kopie nach Dovecot)
MP_SENDER_MAP=$PF_POSTFIX_DIR/gn_mailprog_senders   # adresse → u<ID>@mailbox… (wer darf mit welchem Absender senden)
MP_F2B=/etc/fail2ban/jail.d/ghostnode-mailprog.conf
MP_F2B_FILTER=/etc/fail2ban/filter.d/ghostnode-dovecot.conf   # eigener Filter: der mitgelieferte „dovecot“-Filter (fail2ban 1.1) erkennt die Zeilen von Dovecot 2.4 nicht
MP_BACKUP_HOOK=$CONF_DIR/backup.d/mailprog.sh
MP_PORTS=(993 995 587 465)
MP_SIEVE_PORT=4190
MP_POLICY_RC=/usr/sbin/policy-rc.d                  # nur während der Installation von Dovecot (kein Start mit der Paket-Vorgabe)
MP_AUTO_SITE=/etc/nginx/sites-available/ghostnode-mailauto.conf   # autoconfig.<domain> / autodiscover.<domain> → Webseite (.htaccess → mailconfig.php)

RCW_DIR=/var/www/roundcube
RCW_STATE=/var/lib/roundcube                        # db/ (SQLite), temp/ – gehört dem Benutzer roundcube, 0700
RCW_LOG=/var/log/roundcube
RCW_USER=roundcube
RCW_ENV=$CONF_DIR/roundcube.env                     # RC_DES_KEY, RC_OIDC_CLIENT, RC_OIDC_SECRET – Hauptkopie (0600 root, im Backup der Einstellungen)
RCW_ENV_RUN=$MP_RUN_DIR/roundcube.env               # Arbeitskopie, die Roundcube zur Laufzeit liest (0640 root:roundcube)
RCW_SITE=/etc/nginx/sites-available/ghostnode-webmail.conf
RCW_SOCK=/run/php/roundcube.sock
RCW_PLUGINS=(archive zipdownload markasjunk managesieve)

mp_load() {
    mail_load
    if [ -f "$MP_CONF" ]; then . "$MP_CONF"; fi
    MP_ON=${MP_ON:-0}; MP_QUOTA_MB=${MP_QUOTA_MB:-1024}; RCW_ON=${RCW_ON:-0}; RCW_INSTALLED=${RCW_INSTALLED:-}; RCW_PREV=${RCW_PREV:-}; RCW_UPDATED=${RCW_UPDATED:-}
    [[ "$MP_QUOTA_MB" =~ ^[1-9][0-9]{1,5}$ ]] || MP_QUOTA_MB=1024
    return 0
}
mp_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MP_CONF" "${MP_CONF_VARS[@]}"; chmod 640 "$MP_CONF"; }
mp_on() { [ -f "$MP_CONF" ] && grep -qx "MP_ON='1'" "$MP_CONF" && pf_mail_on; }   # Mail-Programme nur zusammen mit dem öffentlichen Mailserver
rcw_on() { mp_on && grep -qx "RCW_ON='1'" "$MP_CONF"; }
mp_submit_users() { if mp_on; then printf ', %s' "$MP_VMAIL_USER"; fi; }   # Sieve (Abwesenheitsnotiz) übergibt als vmail an sendmail
mp_dovecot_major() { dovecot --version 2>/dev/null | sed -n 's/^\([0-9][0-9]*\.[0-9][0-9]*\).*/\1/p'; }
mp_site() { runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailprog.php" "$@"; }
mp_secret_new() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 48; }

mp_secret() {   # gemeinsames Geheimnis Helfer ↔ Webseite: einmal erzeugen, in zwei Dateien (je eine Gruppe) – Wert nie auf einer Befehlszeile
    local s=""
    if [ -s "$MP_ENV" ]; then s=$(sed -n "s/^MP_AUTH_SECRET='\([A-Za-z0-9]\{32,128\}\)'$/\1/p" "$MP_ENV" | head -1); fi
    if [ -z "$s" ]; then s=$(mp_secret_new); fi
    [ "${#s}" -ge 32 ] || { warn "Geheimnis für die Anmeldung der Mail-Programme ließ sich nicht erzeugen."; return 1; }
    install -d -m 0755 "$MP_RUN_DIR"
    ( umask 077; printf "MP_AUTH_SECRET='%s'\n" "$s" > "$MP_ENV.tmp"; printf '%s\n' "$s" > "$MP_HELPER_SECRET.tmp" )
    chown root:"$APP_USER" "$MP_ENV.tmp" 2>/dev/null || true; chmod 640 "$MP_ENV.tmp"; mv -f "$MP_ENV.tmp" "$MP_ENV"
    chown root:"$MP_DOVECOT_GROUP" "$MP_HELPER_SECRET.tmp" 2>/dev/null || true; chmod 640 "$MP_HELPER_SECRET.tmp"; mv -f "$MP_HELPER_SECRET.tmp" "$MP_HELPER_SECRET"
}
mp_helper_sh() {   # Dovecot (checkpassword) ruft dies als Benutzer „dovecot“ auf: Name+Passwort kommen auf Dateinummer 3, nie über Argumente
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – Anmeldung der Mail-Programme: fragt die Webseite (nur 127.0.0.1).
# Rückgabe nach dem checkpassword-Protokoll von Dovecot: 0 = weiter mit dem Antwort-Programm (\$@), 1 = abgelehnt, 111 = später nochmal.
[ "\${AUTHORIZED:-}" = 1 ] && exit 1          # Nachschlagen ohne Passwort gibt es hier nicht
[ -n "\${CREDENTIALS_LOOKUP:-}" ] && exit 1   # Passwörter werden nie herausgegeben
# pcre.jit=0: läuft auch, wenn der Dienst kein ausführbares Speicher-Mapping erlaubt (systemd: MemoryDenyWriteExecute) – sonst schlüge jede Anmeldung fehl
u=\$(/usr/bin/php -d pcre.jit=0 -d display_errors=0 -d log_errors=0 $MP_LIB/gn-mail-auth.php 2>/dev/null); rc=\$?
[ "\$rc" = 0 ] || { [ "\$rc" = 1 ] && exit 1; exit 111; }
case "\$u" in u[1-9]*@$MP_LMTP_DOMAIN) ;; *) exit 111 ;; esac
case "\$u" in *[!a-z0-9@.]*) exit 111 ;; esac
USER=\$u; export USER
exec "\$@"
EOF
}
mp_helper_php() {   # liest Name\0Passwort\0 von Dateinummer 3 und fragt mailauth.php direkt am internen Apache (nicht über nginx)
    cat <<EOF
<?php
// erzeugt von ghostnode-root.sh (ghostnode mail programme) – Teil von gn-mail-auth. Ausgabe: Postfach-Name. Rückgabe 0 ok, 1 abgelehnt, 111 Fehler.
\$in = @file_get_contents('php://fd/3', false, null, 0, 1024);
\$p = is_string(\$in) ? explode("\\0", \$in) : [];
if (count(\$p) < 2 || \$p[0] === '' || \$p[1] === '' || strlen(\$p[0]) > 254 || strlen(\$p[1]) > 128) exit(1);
\$secret = trim((string)@file_get_contents('$MP_HELPER_SECRET'));
if (strlen(\$secret) < 32) exit(111);
\$body = http_build_query(['user' => \$p[0], 'pass' => \$p[1], 'service' => (string)getenv('SERVICE'), 'ip' => (string)getenv('TCPREMOTEIP')]);
\$ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0,
    'header' => "Host: $DOMAIN\\r\\nX-GN-Mail-Auth: \$secret\\r\\nContent-Type: application/x-www-form-urlencoded\\r\\nConnection: close\\r\\n", 'content' => \$body]]);
\$r = @file_get_contents('http://127.0.0.1:$BACKEND_PORT/mailauth.php', false, \$ctx);
\$code = isset(\$http_response_header[0]) && preg_match('#^HTTP/\\S+ (\\d{3})#', \$http_response_header[0], \$m) ? (int)\$m[1] : 0;
if (\$code === 200 && is_string(\$r) && preg_match('/^OK (u[1-9][0-9]{0,9}@' . preg_quote('$MP_LMTP_DOMAIN', '/') . ')\\n?\$/', \$r, \$m)) { echo \$m[1]; exit(0); }
exit(\$code === 403 ? 1 : 111);
EOF
}
mp_sieve_text() {   # vor den eigenen Filtern: von rspamd markierter Spam → Ordner „Junk“
    printf '# erzeugt von ghostnode-root.sh – Spam (X-Spam-Status: Yes, gesetzt vom rspamd-Milter) in den Ordner Junk\nrequire ["fileinto", "mailbox"];\nif header :matches "X-Spam-Status" "Yes*" {\n    fileinto :create "Junk";\n    stop;\n}\n'
}
mp_helper_lua() {   # Dovecot 2.4 (passdb lua): fragt mailauth.php direkt am internen Apache – läuft im auth-worker (Benutzer dovecot)
    cat <<EOF
-- erzeugt von ghostnode-root.sh (ghostnode mail programme) – Anmeldung der Mail-Programme unter Dovecot 2.4 (passdb lua).
-- Fragt die Webseite (nur 127.0.0.1, gemeinsames Geheimnis aus $MP_HELPER_SECRET); das Passwort steht nie in einer Befehlszeile oder im Protokoll.
-- Antworten: 200 „OK <Postfach>“ = angenommen · 403 = abgelehnt · alles andere = vorübergehender Fehler (nie „falsches Passwort“).
-- Eigener Code für GhostNode Labs; gelesen wurde die Dovecot-Doku (Lua-Authentifizierung, dovecot.http.client).
local SECRET_FILE = "$MP_HELPER_SECRET"
local URL = "http://127.0.0.1:$BACKEND_PORT/mailauth.php"
local HOST = "$DOMAIN"
local MAILBOX = "^OK (u[1-9][0-9]*@${MP_LMTP_DOMAIN//./%.})\n?\$"
local client = nil

local function urlencode(s)
  return (tostring(s):gsub("[^%w%-%._~]", function(c) return string.format("%%%02X", string.byte(c)) end))
end
local function secret()
  local f = io.open(SECRET_FILE, "r")
  if not f then return nil end
  local s = f:read("*l")
  f:close()
  if not s or #s < 32 or s:find("[^%w]") then return nil end
  return s
end
local function field(req, name)
  local ok, v = pcall(function() return req[name] end)
  if ok and type(v) == "string" and v ~= "" then return v end
  return nil
end

function auth_password_verify(req, password)
  local user = field(req, "user") or ""
  if user == "" or #user > 254 or password == nil or password == "" or #password > 128 then
    return dovecot.auth.PASSDB_RESULT_PASSWORD_MISMATCH, ""
  end
  local s = secret()
  if not s then return dovecot.auth.PASSDB_RESULT_INTERNAL_FAILURE, "Geheimnis fehlt" end
  if not client then client = dovecot.http.client { request_timeout = "8s", request_max_attempts = 1, request_max_redirects = 0 } end
  local r = client:request { url = URL, method = "POST" }
  r:add_header("Host", HOST)
  r:add_header("X-GN-Mail-Auth", s)
  r:add_header("Content-Type", "application/x-www-form-urlencoded")
  r:set_payload("user=" .. urlencode(user) .. "&pass=" .. urlencode(password)
    .. "&service=" .. urlencode(field(req, "protocol") or field(req, "service") or "")
    .. "&ip=" .. urlencode(field(req, "remote_ip") or field(req, "rip") or ""))
  local resp = r:submit()
  local code = resp:status()
  if code == 200 then
    local u = string.match(resp:payload() or "", MAILBOX)
    if u then return dovecot.auth.PASSDB_RESULT_OK, { user = u } end
    return dovecot.auth.PASSDB_RESULT_INTERNAL_FAILURE, "unerwartete Antwort der Webseite"
  elseif code == 403 then
    return dovecot.auth.PASSDB_RESULT_PASSWORD_MISMATCH, ""
  end
  return dovecot.auth.PASSDB_RESULT_INTERNAL_FAILURE, "Webseite antwortet mit " .. tostring(code)
end

-- Nachschlagen ohne Passwort gibt es nicht (keine Passwörter herausgeben, keine anderen Anmelde-Verfahren)
function auth_passdb_lookup(req)
  return dovecot.auth.PASSDB_RESULT_USER_UNKNOWN, ""
end
EOF
}
mp_dovecot_conf24() {   # vollständige dovecot.conf in der Sprache von Dovecot 2.4 – enthält keine Geheimnisse
    mp_load
    local listen="*"; [ "$MAIL_IPV6" = 1 ] && listen="*, ::"
    local vuid; vuid=$(id -u "$MP_VMAIL_USER" 2>/dev/null || echo 5000)
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – nicht von Hand ändern, wird bei install/update neu geschrieben.
# Vollständige Konfiguration für Dovecot 2.4: conf.d/ des Pakets wird NICHT eingebunden (keine System-Konten, kein PAM). Original: dovecot.conf.gn-orig
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
protocols = imap pop3 lmtp sieve
listen = $listen
login_greeting = $MAIL_HOST bereit.

# ---- Anmeldung: nur mit TLS, nur App-Passwörter der Webseite (Lua fragt mailauth.php), keine Passwörter im Protokoll, kein Zwischenspeicher
ssl = required
ssl_server_cert_file = $MAIL_CERT_DIR/fullchain.pem
ssl_server_key_file = $MAIL_CERT_DIR/privkey.pem
ssl_min_protocol = TLSv1.2
auth_allow_cleartext = no
auth_mechanisms = plain login
auth_username_format = %{user | lower}
auth_failure_delay = 2 secs
auth_verbose = yes
auth_verbose_passwords = no
auth_cache_size = 0
passdb lua {
  lua_file = $MP_HELPER_LUA
}
userdb passwd-file {
  auth_username_format = %{user}
  passwd_file_path = $MP_DOVECOT_USERS
  fields {
    uid:default = $MP_VMAIL_USER
    gid:default = $MP_VMAIL_USER
    home:default = $MP_VMAIL_DIR/%{user | username}
  }
}

# ---- Postfächer: Maildir je Konto (u<ID>), nur der Benutzer $MP_VMAIL_USER
mail_driver = maildir
mail_path = ~/Maildir
mail_privileged_group =
first_valid_uid = $vuid
last_valid_uid = $vuid
recipient_delimiter = +
mail_plugins {
  quota = yes
}
quota "User quota" {
  storage_size = ${MP_QUOTA_MB}M
  storage_grace = $(( MP_QUOTA_MB / 10 ))M
}
namespace inbox {
  inbox = yes
  separator = /
  mailbox Drafts {
    special_use = \Drafts
    auto = subscribe
  }
  mailbox Sent {
    special_use = \Sent
    auto = subscribe
  }
  mailbox Junk {
    special_use = \Junk
    auto = subscribe
    autoexpunge = 30d
  }
  mailbox Trash {
    special_use = \Trash
    auto = subscribe
    autoexpunge = 30d
    quota_storage_extra = $(( MP_QUOTA_MB / 10 ))M
  }
  mailbox Archive {
    special_use = \Archive
    auto = subscribe
  }
}

# ---- Dienste: IMAP/POP3 nur verschlüsselt (993/995), Filter nur für den Webmailer (127.0.0.1), LMTP + Anmeldung für Postfix
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}
service pop3-login {
  inet_listener pop3 {
    port = 0
  }
  inet_listener pop3s {
    port = 995
    ssl = yes
  }
}
service managesieve-login {
  inet_listener sieve {
    listen = 127.0.0.1
    port = $MP_SIEVE_PORT
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
  unix_listener auth-userdb {
    mode = 0600
    user = $MP_VMAIL_USER
  }
}
service auth-worker {
  user = $MP_DOVECOT_GROUP
}
protocol imap {
  mail_plugins {
    imap_quota = yes
  }
  mail_max_userip_connections = 20
}
protocol pop3 {
  mail_max_userip_connections = 5
}
protocol lmtp {
  mail_plugins {
    sieve = yes
  }
  postmaster_address = postmaster@$MAIL_DOMAIN
}
protocol sieve {
  managesieve_max_line_length = 65536
}

# ---- Filter (Spam → Junk vor den eigenen Regeln; kein Weiterleiten nach außen)
sieve_script personal {
  driver = file
  path = ~/sieve
  active_path = ~/.dovecot.sieve
}
sieve_script spam {
  type = before
  driver = file
  path = $MP_SIEVE_DIR/spam.sieve
}
sieve_max_redirects = 0
sieve_max_script_size = 1M
sieve_quota_script_count = 20
sieve_quota_storage_size = 1M
sieve_vacation_min_period = 1d
sieve_vacation_send_from_recipient = yes
EOF
}
mp_dovecot_conf() {   # mp_dovecot_conf [VERSION] – dovecot.conf passend zur installierten Version (2.3 oder 2.4)
    case "${1:-$(mp_dovecot_major)}" in 2.4) mp_dovecot_conf24 ;; *) mp_dovecot_conf23 ;; esac
}
mp_dovecot_conf23() {   # vollständige dovecot.conf (Dovecot 2.3) – enthält keine Geheimnisse
    mp_load
    local listen="*"; [ "$MAIL_IPV6" = 1 ] && listen="*, ::"
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – nicht von Hand ändern, wird bei install/update neu geschrieben.
# Vollständige Konfiguration: conf.d/ des Pakets wird NICHT eingebunden (keine System-Konten, kein PAM). Original: dovecot.conf.gn-orig
protocols = imap pop3 lmtp sieve
listen = $listen
login_greeting = $MAIL_HOST bereit.

# ---- Anmeldung: nur mit TLS, nur App-Passwörter der Webseite (Helfer fragt mailauth.php), keine Passwörter im Protokoll
ssl = required
ssl_cert = <$MAIL_CERT_DIR/fullchain.pem
ssl_key = <$MAIL_CERT_DIR/privkey.pem
ssl_min_protocol = TLSv1.2
disable_plaintext_auth = yes
auth_mechanisms = plain login
auth_username_format = %Lu
auth_failure_delay = 2 secs
auth_verbose = yes
auth_verbose_passwords = no
auth_cache_size = 0
passdb {
  driver = checkpassword
  args = $MP_HELPER
}
userdb {
  driver = passwd-file
  args = username_format=%u $MP_DOVECOT_USERS
  default_fields = uid=$MP_VMAIL_USER gid=$MP_VMAIL_USER home=$MP_VMAIL_DIR/%n
}

# ---- Postfächer: Maildir je Konto (u<ID>), nur der Benutzer $MP_VMAIL_USER
mail_location = maildir:~/Maildir
mail_privileged_group =
first_valid_uid = $(id -u "$MP_VMAIL_USER" 2>/dev/null || echo 5000)
last_valid_uid = $(id -u "$MP_VMAIL_USER" 2>/dev/null || echo 5000)
recipient_delimiter = +
mail_plugins = \$mail_plugins quota
namespace inbox {
  inbox = yes
  separator = /
  mailbox Drafts {
    special_use = \\Drafts
    auto = subscribe
  }
  mailbox Sent {
    special_use = \\Sent
    auto = subscribe
  }
  mailbox Junk {
    special_use = \\Junk
    auto = subscribe
    autoexpunge = 30d
  }
  mailbox Trash {
    special_use = \\Trash
    auto = subscribe
    autoexpunge = 30d
  }
  mailbox Archive {
    special_use = \\Archive
    auto = subscribe
  }
}

# ---- Dienste: IMAP/POP3 nur verschlüsselt (993/995), Filter nur für den Webmailer (127.0.0.1), LMTP + Anmeldung für Postfix
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}
service pop3-login {
  inet_listener pop3 {
    port = 0
  }
  inet_listener pop3s {
    port = 995
    ssl = yes
  }
}
service managesieve-login {
  inet_listener sieve {
    address = 127.0.0.1
    port = $MP_SIEVE_PORT
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
  unix_listener auth-userdb {
    mode = 0600
    user = $MP_VMAIL_USER
  }
}
protocol imap {
  mail_plugins = \$mail_plugins imap_quota
  mail_max_userip_connections = 20
}
protocol pop3 {
  pop3_uidl_format = %08Xu%08Xv
  mail_max_userip_connections = 5
}
protocol lmtp {
  mail_plugins = \$mail_plugins sieve
  postmaster_address = postmaster@$MAIL_DOMAIN
}
protocol sieve {
  managesieve_max_line_length = 65536
}

# ---- Speichergrenze, Filter (Spam → Junk vor den eigenen Regeln; kein Weiterleiten nach außen)
plugin {
  quota = count:User quota
  quota_vsizes = yes
  quota_rule = *:storage=${MP_QUOTA_MB}M
  quota_rule2 = Trash:storage=+10%%
  quota_grace = 10%%
  sieve = file:~/sieve;active=~/.dovecot.sieve
  sieve_before = $MP_SIEVE_DIR/spam.sieve
  sieve_max_redirects = 0
  sieve_max_script_size = 1M
  sieve_quota_max_scripts = 20
  sieve_vacation_min_period = 1d
  sieve_vacation_send_from_recipient = yes
}
EOF
}
mp_master_block() {   # Submission 587 (STARTTLS) + 465 (TLS) mit Anmeldung über Dovecot; Policy-Dienst (Tagesgrenze der Webseite)
    local php o; php=$(command -v php 2>/dev/null || echo /usr/bin/php)
    o=$(cat <<EOF
  -o smtpd_tls_auth_only=yes
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_sasl_type=dovecot
  -o smtpd_sasl_path=private/auth
  -o smtpd_sasl_security_options=noanonymous
  -o smtpd_sasl_authenticated_header=yes
  -o smtpd_sender_login_maps=texthash:$MP_SENDER_MAP
  -o smtpd_client_restrictions=permit_sasl_authenticated,reject
  -o smtpd_helo_restrictions=
  -o smtpd_sender_restrictions=reject_non_fqdn_sender,reject_sender_login_mismatch
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o { smtpd_recipient_restrictions = reject_non_fqdn_recipient, check_policy_service unix:private/gnpolicy, permit_sasl_authenticated, reject }
  -o smtpd_reject_unlisted_recipient=no
  -o smtpd_recipient_limit=10
  -o smtpd_client_connection_count_limit=10
  -o milter_macro_daemon_name=ORIGINATING
EOF
)
    cat <<EOF
# >>> ghostnode-mailprog (erzeugt von ghostnode-root.sh – Mail-Programme: Senden nur angemeldet, nur mit TLS, nur eigene Absender)
587       inet  n       -       y       -       -       smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
$o
465       inet  n       -       y       -       -       smtpd
  -o syslog_name=postfix/submissions
  -o smtpd_tls_wrappermode=yes
$o
gnpolicy  unix  -       n       n       -       0       spawn
  user=$APP_USER argv=$php $WEB_DIR/tools/mail-policy.php
# <<< ghostnode-mailprog
EOF
}
mp_master_cf_merge() {   # mp_master_cf_merge DATEI AN(0|1) → master.cf: an = eigener Block (vorhandene submission/smtps-Zeilen auskommentiert), aus = Originale zurück
    awk -v on="${2:-0}" '
        /^# >>> ghostnode-mailprog/ { skip = 1; next }
        /^# <<< ghostnode-mailprog/ { skip = 0; next }
        skip { next }
        { line = $0; if (substr(line, 1, 14) == "#gn-mailprog# ") line = substr(line, 15) }
        on == 1 && line ~ /^(submission|submissions|smtps|587|465)[ \t]+inet[ \t]/ { print "#gn-mailprog# " line; cont = 1; next }
        on == 1 && cont && line ~ /^[ \t]+[^ \t]/ { print "#gn-mailprog# " line; next }
        { cont = 0; print line }' "$1"
    if [ "${2:-0}" = 1 ]; then mp_master_block; fi
}
mp_main_cf_extra() {   # Zusatz für main.cf (aus mail_main_cf): Kopie nach Dovecot, Laufzeit des Policy-Dienstes – keine SASL-Zeile (Port 25 bleibt ohne Anmeldung)
    mp_on || return 0
    cat <<EOF

# ---- Mail-Programme (ghostnode mail programme): jede Mail zusätzlich per LMTP nach Dovecot (IMAP/POP3)
virtual_alias_maps = texthash:$MP_ALIAS_MAP
gnpolicy_time_limit = 3600s
lmtp_destination_recipient_limit = 1
EOF
}
mp_transport_line() { if mp_on; then printf '%s lmtp:unix:private/dovecot-lmtp\n' "$MP_LMTP_DOMAIN"; fi; }

mp_sync() {   # Listen aus der Webseite → Zustell-Karte, Absender-Karte, Postfach-Liste; nur bei Änderung neu laden. Fehler → die alten bleiben.
    mp_on || return 0
    local out tmp alias senders users ch=0 a ids kind id t f new mains
    out=$(mp_site export 2>/dev/null) || { warn "Mail-Programme: Listen der Webseite nicht gelesen – die alten bleiben."; return 1; }
    out=$(printf '%s\n' "$out" | grep -E '^[a-z0-9._-]{1,64}@[a-z0-9.-]{4,200} [1-9][0-9]{0,9}(,[1-9][0-9]{0,9})* [mpr]$' || true)
    [ -n "$out" ] || { warn "Mail-Programme: Listen der Webseite leer – die alten bleiben."; return 1; }
    alias="# erzeugt von ghostnode-root.sh (ghostnode mail sync) – Kopie jeder Mail nach Dovecot, nicht von Hand ändern"
    senders="# erzeugt von ghostnode-root.sh (ghostnode mail sync) – erlaubte Absender je Anmeldung, nicht von Hand ändern"
    users=""; mains=$(awk '$3 == "m" && $2 !~ /,/ && !s[$2]++ { print $2, $1 }' <<<"$out")   # Konto-ID → Hauptadresse (für die Abwesenheitsnotiz)
    while read -r a ids kind; do
        t=""
        for id in ${ids//,/ }; do
            t+=", u$id@$MP_LMTP_DOMAIN"
            f=$(awk -v id="$id" '$1 == id { print $2; exit }' <<<"$mains")
            users+="u$id@$MP_LMTP_DOMAIN:::::::${f:+userdb_sieve_user_email=$f}"$'\n'   # passwd-file: 7 Doppelpunkte, dann Zusatzfelder
        done
        alias+=$'\n'"$a $a$t"
        if [ "$kind" != r ] && [[ "$ids" != *,* ]]; then senders+=$'\n'"$a u$ids@$MP_LMTP_DOMAIN"; fi
    done <<<"$out"
    users=$(printf '%s' "$users" | sort -u)
    for f in "$MP_ALIAS_MAP" "$MP_SENDER_MAP" "$MP_DOVECOT_USERS"; do
        case "$f" in "$MP_ALIAS_MAP") new=$alias ;; "$MP_SENDER_MAP") new=$senders ;; *) new=$users ;; esac
        if [ -f "$f" ] && [ "$(cat "$f")" = "$new" ]; then continue; fi
        install -d -m 0755 "$(dirname "$f")"
        tmp=$(mktemp "$f.XXXXXX"); printf '%s\n' "$new" > "$tmp"
        if [ "$f" = "$MP_DOVECOT_USERS" ]; then chown root:"$MP_DOVECOT_GROUP" "$tmp" 2>/dev/null || true; chmod 640 "$tmp"; else chmod 644 "$tmp"; ch=1; fi
        mv -f "$tmp" "$f"
    done
    if [ "$ch" = 1 ] && is_active postfix; then postfix reload >/dev/null 2>&1 || true; fi
    return 0
}
mp_ufw() {   # mp_ufw AN(0|1) – Ports der Mail-Programme (nur, solange sie an sind)
    command -v ufw >/dev/null 2>&1 || return 0
    local p
    for p in "${MP_PORTS[@]}"; do
        if [ "${1:-0}" = 1 ]; then ufw allow "$p/tcp" comment 'Mail-Programme' >/dev/null 2>&1 || warn "ufw-Regel für Port $p nicht gesetzt."
        else ufw delete allow "$p/tcp" >/dev/null 2>&1 || true; fi
    done
}
mp_f2b_text() { printf '# erzeugt von ghostnode-root.sh (ghostnode mail programme) – wiederholte falsche Anmeldungen an IMAP/POP3 sperren (SMTP: Jail „postfix“, aggressiv)\n[ghostnode-dovecot]\nenabled = true\nfilter = ghostnode-dovecot\nbackend = systemd\nport = 993,995\nmaxretry = 5\nfindtime = 10m\nbantime = 1h\n'; }
mp_f2b_filter_text() {   # Fehlanmeldungen von Dovecot 2.3 („Disconnected/Aborted login … (auth failed …)“) und 2.4 („Login aborted … (auth_failed)“).
    # Am Zeilenanfang verankert (nur Zeilen der Anmelde-Prozesse): Text aus Mails oder Benutzernamen kann keine fremde IP sperren lassen.
    cat <<'EOF'
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – eigener Filter für Dovecot 2.3 und 2.4
[Definition]
failregex = ^\s*(?:\S+\s+dovecot(?:\[\d+\])?:\s+)?(?:imap|pop3|managesieve)-login: (?:Info: )?(?:Login aborted|Aborted login|Disconnected)[^(]*\(auth failed, \d+ attempts[^)]*\)(?: \(auth_failed\))?: user=<[^>]*>, (?:method=[A-Za-z0-9_-]+, )?rip=<HOST>, lip=\S+
ignoreregex =
journalmatch = _SYSTEMD_UNIT=dovecot.service
EOF
}
mp_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Postfächer (Maildir) + Roundcube-Datenbank
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Wiederherstellen: server/ROOTSERVER.md → Mail-Programme.
if [ -d $MP_VMAIL_DIR ]; then
    tar -czf "\$W/mail-postfaecher.tar.gz" -C "$(dirname "$MP_VMAIL_DIR")" "$(basename "$MP_VMAIL_DIR")" || { echo "Backup der Postfächer ($MP_VMAIL_DIR) fehlgeschlagen" >&2; MAILPROG_BACKUP_FEHLER=1; }
fi
if [ -d $RCW_STATE/db ]; then
    tar -czf "\$W/webmail-datenbank.tar.gz" -C $RCW_STATE db || { echo "Backup der Webmail-Datenbank fehlgeschlagen" >&2; MAILPROG_BACKUP_FEHLER=1; }
fi
EOF
}
mp_auto_hosts() { echo "autoconfig.$MAIL_DOMAIN autodiscover.$MAIL_DOMAIN"; }
mp_auto_site() {   # mp_auto_site AN(0|1) – nginx-Block: autoconfig./autodiscover.<domain> → nur die zwei festen Pfade von mailconfig.php
    command -v nginx >/dev/null 2>&1 || return 0
    local f=$MP_AUTO_SITE en; en=/etc/nginx/sites-enabled/$(basename "$f")
    if [ "${1:-0}" != 1 ]; then
        if [ -e "$f" ] || [ -e "$en" ]; then rm -f "$f" "$en"; nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }; fi
        return 0
    fi
    local cert=$MAIL_CERT_DIR v6="" tls="" h names="" bak=""
    [ -s /proc/net/if_inet6 ] && v6=1
    for h in $(mp_auto_hosts); do   # HTTPS nur für Namen, die im Zertifikat stehen
        if [ -s "$cert/fullchain.pem" ] && openssl x509 -in "$cert/fullchain.pem" -noout -text 2>/dev/null | grep -q "DNS:$h\b"; then names+="${names:+ }$h"; fi
    done
    [ -n "$names" ] && tls=1
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    loc() {   # beide Pfade unverändert an den internen Apache – dort leitet die .htaccess der Webseite auf mailconfig.php (kein proxy_pass mit Pfad in einer Muster-Location)
        local px="proxy_pass http://127.0.0.1:$BACKEND_PORT; proxy_set_header Host $DOMAIN; proxy_set_header X-Forwarded-For \$remote_addr; proxy_set_header X-Forwarded-Proto \$scheme;"
        echo "    location = /mail/config-v1.1.xml { $px }"
        echo "    location ~* ^/autodiscover/autodiscover\\.xml\$ { $px client_max_body_size 16k; }"
        echo "    location / { return 404; }"
    }
    {
        echo "# erzeugt von ghostnode-root.sh – automatische Einrichtung der Mail-Programme (Thunderbird: autoconfig, Outlook: autodiscover); nicht von Hand ändern"
        echo "server {"
        echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
        echo "    server_name $(mp_auto_hosts);"
        echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
        loc
        echo "}"
        if [ -n "$tls" ]; then
            echo "server {"
            echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
            echo "    server_name $names;"
            echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
            echo "    ssl_protocols TLSv1.2 TLSv1.3;"
            loc
            echo "}"
        fi
    } > "$f"
    unset -f loc
    ln -sf "$f" "$en"
    if ! nginx -t >/dev/null 2>&1; then
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$en" "$f"; fi
        warn "nginx-Block für autoconfig/autodiscover fehlerhaft – zurückgenommen (die Einrichtung über https://$DOMAIN/.well-known/autoconfig/… geht trotzdem)."; return 0
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || true
}
mp_prepare() {   # aus setup_postbox (nur wenn an): Pakete, Benutzer, Helfer, Dovecot-Konfiguration, Listen – bevor main.cf/master.cf sie nennen
    mp_load
    mail_tls_ok || { warn "Mail-Programme: kein Zertifikat für $MAIL_HOST ($MAIL_CERT_DIR) – zuerst: ghostnode certs"; return 1; }
    [ -f "$WEB_DIR/tools/mailprog.php" ] && [ -f "$WEB_DIR/mailauth.php" ] || { warn "Mail-Programme: tools/mailprog.php fehlt – zuerst die Webseite aktualisieren."; return 1; }
    local p need=()
    for p in dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved; do dpkg -s "$p" >/dev/null 2>&1 || need+=("$p"); done
    if [ ${#need[@]} -gt 0 ]; then
        # Dovecot soll NICHT mit der Paket-Vorgabe (PAM, System-Konten, Port 143) anlaufen: Start während der Installation unterbinden
        # (policy-rc.d, Debian-Verfahren) – gestartet wird erst mit der eigenen Konfiguration (mp_apply_host).
        local prc=$MP_POLICY_RC made=0 irc=0
        if [ ! -e "$prc" ]; then printf '#!/bin/sh\n# vorübergehend von ghostnode-root.sh (Installation von Dovecot)\nexit 101\n' > "$prc" && chmod 755 "$prc" && made=1; fi
        apt-get install -y -qq "${need[@]}" >/dev/null || irc=1
        if [ "$made" = 1 ]; then rm -f "$prc"; fi
        [ "$irc" = 0 ] || { warn "Dovecot ließ sich nicht installieren (${need[*]})."; return 1; }
        MP_DOVECOT_CHANGED=1
        ok "Dovecot installiert (Debian-Pakete, MIT/LGPL-2.1): ${need[*]}"
    fi
    local v; v=$(mp_dovecot_major)
    case "$v" in
        2.3) ;;
        2.4)   # 2.4 kennt „checkpassword“ nicht mehr → Lua-Anbindung (eigenes Paket)
            if ! dpkg -s dovecot-auth-lua >/dev/null 2>&1; then
                apt-get install -y -qq dovecot-auth-lua >/dev/null || { warn "Paket dovecot-auth-lua ließ sich nicht installieren (Ubuntu: Paketquelle „universe“ nötig) – ohne es können sich Mail-Programme unter Dovecot 2.4 nicht anmelden. Mail-Programme bleiben aus."; return 1; }
                MP_DOVECOT_CHANGED=1; ok "dovecot-auth-lua installiert (Anmeldung der Mail-Programme unter Dovecot 2.4)"
            fi ;;
        *) warn "Dovecot ${v:-?} wird nicht unterstützt (nur 2.3 und 2.4). Mail-Programme bleiben aus."; return 1 ;;
    esac
    id -u "$MP_VMAIL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$MP_VMAIL_DIR" --no-create-home --shell /usr/sbin/nologin --user-group "$MP_VMAIL_USER" \
        || { warn "Benutzer $MP_VMAIL_USER ließ sich nicht anlegen."; return 1; }
    install -d -m 0700 -o "$MP_VMAIL_USER" -g "$MP_VMAIL_USER" "$MP_VMAIL_DIR"
    mp_secret || return 1
    install -d -m 0755 "$MP_LIB"
    if [ "$v" = 2.4 ]; then   # Lua-Datei wird beim Start von Dovecot geladen → bei Änderung neu starten
        if [ ! -f "$MP_HELPER_LUA" ] || [ "$(cat "$MP_HELPER_LUA")" != "$(mp_helper_lua)" ]; then
            mp_helper_lua > "$MP_HELPER_LUA.tmp" && chmod 644 "$MP_HELPER_LUA.tmp" && mv -f "$MP_HELPER_LUA.tmp" "$MP_HELPER_LUA"; MP_DOVECOT_CHANGED=1
        fi
        rm -f "$MP_HELPER" "$MP_LIB/gn-mail-auth.php"   # Helfer der 2.3-Fassung (nach einem Upgrade der Distribution)
    else
        mp_helper_php > "$MP_LIB/gn-mail-auth.php.tmp" && chmod 644 "$MP_LIB/gn-mail-auth.php.tmp" && mv -f "$MP_LIB/gn-mail-auth.php.tmp" "$MP_LIB/gn-mail-auth.php"
        mp_helper_sh > "$MP_HELPER.tmp" && chmod 755 "$MP_HELPER.tmp" && mv -f "$MP_HELPER.tmp" "$MP_HELPER"
        rm -f "$MP_HELPER_LUA"
    fi
    [ -f "$MP_DOVECOT_USERS" ] || { : > "$MP_DOVECOT_USERS"; chown root:"$MP_DOVECOT_GROUP" "$MP_DOVECOT_USERS" 2>/dev/null || true; chmod 640 "$MP_DOVECOT_USERS"; }
    mp_sync || [ -s "$MP_ALIAS_MAP" ] || return 1   # ohne Listen lieber gar nicht einschalten
    [ -f "$MP_SENDER_MAP" ] || : > "$MP_SENDER_MAP"
    local c=$MP_DOVECOT_DIR/dovecot.conf new before=""
    if [ -f "$c" ] && ! grep -q '^# erzeugt von ghostnode-root.sh' "$c" && [ ! -f "$c.gn-orig" ]; then cp -p "$c" "$c.gn-orig"; fi
    [ -f "$c" ] && before=$(cat "$c")
    new=$(mp_dovecot_conf "$v")
    if [ "$before" != "$new" ]; then
        printf '%s\n' "$new" > "$c.gn"; chmod 644 "$c.gn"
        if ! doveconf -c "$c.gn" -n >/dev/null 2>&1; then
            rm -f "$c.gn"; warn "Dovecot-Konfiguration ungültig – alter Stand bleibt (Details: doveconf -n)."; return 1
        fi
        mv -f "$c.gn" "$c"; MP_DOVECOT_CHANGED=1
    fi
    # Spam-Filter erst jetzt übersetzen (sievec liest die eben geschriebene dovecot.conf); root übersetzt, vmail liest nur
    install -d -m 0755 "$MP_SIEVE_DIR"
    if [ ! -f "$MP_SIEVE_DIR/spam.sieve" ] || [ "$(cat "$MP_SIEVE_DIR/spam.sieve")" != "$(mp_sieve_text)" ] || [ ! -f "$MP_SIEVE_DIR/spam.svbin" ]; then
        mp_sieve_text > "$MP_SIEVE_DIR/spam.sieve"; chmod 644 "$MP_SIEVE_DIR/spam.sieve"
        sievec "$MP_SIEVE_DIR/spam.sieve" >/dev/null 2>&1 || warn "Spam-Filter (Sieve) nicht übersetzt – Spam landet vorerst im Posteingang der Mail-Programme (sievec $MP_SIEVE_DIR/spam.sieve)."
    fi
    return 0
}
mp_apply_host() {   # mp_apply_host AN(0|1) – nach dem Postfix-Neustart: Dovecot, Firewall, fail2ban, Backup, Autoconfig, Webseite (idempotent)
    if [ "${1:-0}" = 1 ]; then
        svc enable dovecot
        if [ "${MP_DOVECOT_CHANGED:-0}" = 1 ]; then svc restart dovecot; MP_DOVECOT_CHANGED=0; fi
        mp_ufw 1
        if [ -d "$(dirname "$MP_F2B")" ] && [ -d "$(dirname "$MP_F2B_FILTER")" ] && { [ ! -f "$MP_F2B" ] || [ "$(cat "$MP_F2B")" != "$(mp_f2b_text)" ] || [ ! -f "$MP_F2B_FILTER" ] || [ "$(cat "$MP_F2B_FILTER")" != "$(mp_f2b_filter_text)" ]; }; then
            mp_f2b_filter_text > "$MP_F2B_FILTER"; mp_f2b_text > "$MP_F2B"; svc restart fail2ban >/dev/null 2>&1 || true
        fi
        install -d -m 0750 "$(dirname "$MP_BACKUP_HOOK")"; mp_backup_hook_text > "$MP_BACKUP_HOOK"; chmod 640 "$MP_BACKUP_HOOK"
        mp_auto_site 1
        mp_site set --programme=1 >/dev/null 2>&1 || warn "Mail-Programme nicht in der Webseite eingeschaltet (Einstellung mailprog_on)."
    else
        [ -f "$MP_CONF" ] || return 0   # nie eingerichtet → nichts anfassen
        mp_site set --programme=0 --webmail= >/dev/null 2>&1 || true
        mp_ufw 0
        if [ -f "$MP_F2B" ]; then rm -f "$MP_F2B" "$MP_F2B_FILTER"; svc restart fail2ban >/dev/null 2>&1 || true; fi
        mp_auto_site 0
        if dpkg -s dovecot-core >/dev/null 2>&1; then svc stop dovecot >/dev/null 2>&1 || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable dovecot >/dev/null 2>&1 || true; fi
    fi
    return 0
}
mp_port_open() { ss -ltnH "sport = :$1" 2>/dev/null | grep -q .; }
mp_status() {
    mp_load
    echo "  Mail-Programme: $(mp_on && echo an || echo aus) – Server $MAIL_HOST, Anmeldung: volle Adresse + App-Passwort aus dem Postfach der Webseite"
    echo "  Dovecot:        $(is_active dovecot && echo läuft || echo 'läuft nicht') ($(mp_dovecot_major || true)) · Speicher je Postfach: ${MP_QUOTA_MB} MB · Postfächer: $(grep -c . "$MP_DOVECOT_USERS" 2>/dev/null || echo 0)"
    local p; for p in "${MP_PORTS[@]}"; do printf '  Port %-5s      %s\n' "$p" "$(mp_port_open "$p" && echo offen || echo zu)"; done
    echo "  Zertifikat:     $(mail_tls_ok && echo "$MAIL_CERT_DIR" || echo 'fehlt (ghostnode certs)')"
    echo "  Webmail:        $(rcw_on && echo "an – https://$MAIL_HOST/ (Roundcube ${RCW_INSTALLED:-?})" || echo 'aus – einschalten: ghostnode mail webmail an')"
    [ -f "$WEB_DIR/tools/mailprog.php" ] && mp_site status 2>/dev/null | sed 's/^/  Webseite:       /' || true
}
mp_check() {   # nur Dienste, Ports und Zertifikat – nie eine Anmeldung mit echten Konten
    mp_on || return 0
    mp_load
    local p rc=0 end
    is_active dovecot && ok "Dovecot läuft" || { warn "Dovecot läuft nicht – journalctl -u dovecot -n 30"; rc=1; }
    for p in "${MP_PORTS[@]}"; do if mp_port_open "$p"; then ok "Port $p offen"; else warn "Port $p lauscht nicht"; rc=1; fi; done
    if mail_tls_ok && openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -text 2>/dev/null | grep -q "DNS:$MAIL_HOST\b"; then
        end=$(openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -enddate 2>/dev/null | cut -d= -f2)
        if openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -checkend 604800 >/dev/null 2>&1; then ok "Zertifikat für $MAIL_HOST gültig bis $end"; else warn "Zertifikat für $MAIL_HOST läuft in weniger als 7 Tagen ab ($end) – ghostnode certs"; rc=1; fi
    else warn "Zertifikat enthält $MAIL_HOST nicht – ghostnode certs"; rc=1; fi
    [ -S /var/spool/postfix/private/auth ] && [ -S /var/spool/postfix/private/dovecot-lmtp ] && ok "Postfix ↔ Dovecot (Anmeldung, Zustellung) verbunden" || { warn "Sockets für Postfix fehlen (private/auth, private/dovecot-lmtp)"; rc=1; }
    if rcw_on; then
        [ -S "$RCW_SOCK" ] && ok "Webmail: PHP-Pool läuft" || { warn "Webmail: PHP-Pool „roundcube“ läuft nicht"; rc=1; }
        [ "${RCW_INSTALLED:-}" = "$RC_VERSION" ] && ok "Webmail: Roundcube $RC_VERSION" || warn "Webmail: Roundcube ${RCW_INSTALLED:-?} – feste Version ist $RC_VERSION (ghostnode mail webmail update)"
    fi
    echo "  Anmeldung wird hier nicht getestet (keine echten Konten) – im Postfach ein App-Passwort erstellen und mit einem Mail-Programm prüfen."
    return $rc
}
mp_on_cmd() {   # ghostnode mail programme an
    mp_load
    [ "$MAIL_ON" = 1 ] || die "Zuerst den Mailserver einschalten: ghostnode mail an"
    ( mail_cert ) || true
    mail_tls_ok || die "Kein Zertifikat für $MAIL_HOST – Mail-Programme gibt es nur mit TLS. Zuerst: ghostnode certs"
    step "Mail-Programme – IMAP 993, POP3 995, SMTP 587/465 auf $MAIL_HOST"
    MP_ON=1; mp_save
    if ! ( setup_postbox ); then
        MP_ON=0; mp_save; ( setup_postbox ) || true; mp_apply_host 0
        die "Mail-Programme nicht eingeschaltet – der Mailserver läuft wie vorher (Details oben)."
    fi
    # autoconfig./autodiscover.<domain> ins Zertifikat aufnehmen – nur, wenn ein Name hierher zeigt und noch fehlt (sonst bleibt alles, wie es ist)
    local h ext=0
    for h in $(mp_auto_hosts); do
        if declare -F dns_ok >/dev/null && dns_ok "$h" && ! openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -text 2>/dev/null | grep -q "DNS:$h\b"; then ext=1; fi
    done
    if [ "$ext" = 1 ] && declare -F setup_tls >/dev/null && [ "${NO_TLS:-0}" != 1 ]; then ( setup_tls ) || warn "Zertifikat nicht um autoconfig/autodiscover erweitert – später: ghostnode certs"; fi
    ok "Mail-Programme an – Server $MAIL_HOST: IMAP 993 (SSL/TLS), POP3 995 (SSL/TLS), SMTP 465 (SSL/TLS) / 587 (STARTTLS)."
    echo "  Anmeldung: volle Adresse + App-Passwort (Webseite → 📬 Postfach → 📱 Mail-Programm). DNS für die automatische Einrichtung: ghostnode mail dns"
}
mp_off_cmd() {   # ghostnode mail programme aus – Postfächer (Maildir) bleiben liegen, nichts wird gelöscht
    mp_load
    if rcw_on; then rcw_off; fi
    MP_ON=0; mp_save
    if pf_enabled; then ( setup_postbox ) || warn "Postfix nicht neu eingerichtet – ghostnode postfach status"; fi
    mp_apply_host 0
    ok "Mail-Programme aus – Ports 993/995/587/465 zu, Dovecot gestoppt. Mails in $MP_VMAIL_DIR und im Postfach der Webseite bleiben. Wieder an: ghostnode mail programme an"
}
mp_dns() {   # zusätzliche (freiwillige) DNS-Einträge für die automatische Einrichtung
    mp_on || return 0
    local ip; ip=$(public_ip)
    echo "  Für die automatische Einrichtung der Mail-Programme (freiwillig – ohne sie trägt man Server und Ports von Hand ein):"
    printf '    %-34s %-5s %s\n' "autoconfig.$MAIL_DOMAIN." A "${ip:-<öffentliche IPv4>}   (Thunderbird; danach: ghostnode certs)"
    printf '    %-34s %-5s %s\n' "autodiscover.$MAIL_DOMAIN." A "${ip:-<öffentliche IPv4>}   (Outlook; danach: ghostnode certs)"
    printf '    %-34s %-5s %s\n' "_imaps._tcp.$MAIL_DOMAIN." SRV "0 1 993 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_pop3s._tcp.$MAIL_DOMAIN." SRV "10 1 995 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_submissions._tcp.$MAIL_DOMAIN." SRV "0 1 465 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_submission._tcp.$MAIL_DOMAIN." SRV "10 1 587 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_autodiscover._tcp.$MAIL_DOMAIN." SRV "0 1 443 autodiscover.$MAIL_DOMAIN."
    return 0
}

# ---------------------------------------------------------------- Webmailer (Roundcube) – feste Version, Prüfsumme + Signatur stehen oben im Script (RC_*)
rcw_fetch() {   # rcw_fetch ZIEL – Release-Archiv „complete“ von GitHub laden, SHA-256 (fest) + GPG-Signatur (fester Fingerabdruck) prüfen, entpacken
    local dst=$1 w f sum gh st
    w=$(mktemp -d /var/tmp/ghostnode-rc.XXXXXX)
    f="roundcubemail-$RC_VERSION-complete.tar.gz"
    curl -fsSL --proto '=https' --tlsv1.2 -m 300 -o "$w/$f" "$RC_URL/$RC_VERSION/$f" \
        && curl -fsSL --proto '=https' --tlsv1.2 -m 60 -o "$w/$f.asc" "$RC_URL/$RC_VERSION/$f.asc" \
        || { rm -rf "$w"; warn "Roundcube $RC_VERSION: Download von GitHub fehlgeschlagen (Netz/Firewall?) – nichts geändert."; return 1; }
    sum=$(sha256sum "$w/$f" | awk '{print $1}')
    if [ "$sum" != "$RC_SHA256" ]; then rm -rf "$w"; fail "Roundcube $RC_VERSION: Prüfsumme passt NICHT zur im Script festgelegten – abgebrochen."; return 1; fi
    ok "Prüfsumme SHA-256 stimmt ($sum)"
    command -v gpg >/dev/null || apt-get install -y -qq gnupg >/dev/null 2>&1 || true
    command -v gpg >/dev/null || { rm -rf "$w"; fail "Roundcube $RC_VERSION: gpg fehlt – abgebrochen (keine Installation ohne Signaturprüfung)."; return 1; }
    curl -fsSL --proto '=https' -m 60 -o "$w/rc.asc" "$RC_KEY_URL" || curl -fsSL --proto '=https' -m 60 -o "$w/rc.asc" "$RC_KEY_URL2" \
        || { rm -rf "$w"; fail "Roundcube $RC_VERSION: Release-Schlüssel nicht abrufbar – abgebrochen (keine Installation ohne Prüfung)."; return 1; }
    gh=$(mktemp -d "$w/gnupg.XXXX"); chmod 700 "$gh"
    GNUPGHOME=$gh gpg -q --batch --import "$w/rc.asc" >/dev/null 2>&1 || true
    st=$(GNUPGHOME=$gh gpg --batch --status-fd 1 --verify "$w/$f.asc" "$w/$f" 2>/dev/null || true)
    if grep -qE '^\[GNUPG:\] (BADSIG|ERRSIG|EXPKEYSIG|REVKEYSIG)' <<<"$st" \
       || ! awk -v fpr="$RC_GPG_FPR" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==fpr || $NF==fpr) {f=1} END {exit !f}' <<<"$st"; then
        rm -rf "$w"; fail "Roundcube $RC_VERSION: Signatur ungültig oder nicht vom festgelegten Release-Schlüssel ($RC_GPG_FPR) – abgebrochen."; return 1
    fi
    ok "Signatur gültig (Roundcube-Release-Schlüssel $RC_GPG_FPR)"
    # entpacken: nur der eine Ordner, keine absoluten Pfade/„..“; Code gehört root (der Webmail-Dienst kann ihn nicht ändern)
    tar -tzf "$w/$f" > "$w/list" || { rm -rf "$w"; fail "Roundcube $RC_VERSION: Archiv unlesbar – abgebrochen."; return 1; }
    if grep -qvE "^roundcubemail-$RC_VERSION(/|$)" "$w/list" || grep -qE '(^|/)\.\.(/|$)' "$w/list"; then rm -rf "$w"; fail "Roundcube $RC_VERSION: Archiv enthält unerwartete Pfade – abgebrochen."; return 1; fi
    rm -rf "$dst.tmp"; mkdir -p "$dst.tmp"
    tar -xzf "$w/$f" -C "$dst.tmp" --strip-components=1 --no-same-owner --no-same-permissions || { rm -rf "$w" "$dst.tmp"; fail "Roundcube $RC_VERSION: Entpacken fehlgeschlagen."; return 1; }
    chown -R root:root "$dst.tmp"; find "$dst.tmp" -type d -exec chmod 755 {} +; find "$dst.tmp" -type f -exec chmod 644 {} +
    chmod 755 "$dst.tmp"/bin/*.sh 2>/dev/null || true
    rm -rf "$dst.tmp/installer" "$dst.tmp/public_html/installer.php" "$dst.tmp/temp" "$dst.tmp/logs"   # Einrichtungs-Assistent nie; temp/logs liegen außerhalb des Codes
    rm -rf "$dst"; mv "$dst.tmp" "$dst"; rm -rf "$w"
    ok "Roundcube $RC_VERSION entpackt"
}
rcw_env_get() { [ -f "$RCW_ENV" ] && sed -n "s/^$1='\(.*\)'$/\1/p" "$RCW_ENV" | head -1; return 0; }
rcw_env_write() {   # rcw_env_write DES CLIENT SECRET – nur in Dateien (Hauptkopie 0600 root, Arbeitskopie 0640 root:roundcube), nie auf dem Bildschirm
    install -d -m 0750 "$CONF_DIR"; install -d -m 0755 "$MP_RUN_DIR"
    ( umask 077; printf "RC_DES_KEY='%s'\nRC_OIDC_CLIENT='%s'\nRC_OIDC_SECRET='%s'\n" "$1" "$2" "$3" > "$RCW_ENV.tmp"; cat "$RCW_ENV.tmp" > "$RCW_ENV_RUN.tmp" )
    chmod 600 "$RCW_ENV.tmp"; mv -f "$RCW_ENV.tmp" "$RCW_ENV"
    chown root:"$RCW_USER" "$RCW_ENV_RUN.tmp" 2>/dev/null || true; chmod 640 "$RCW_ENV_RUN.tmp"; mv -f "$RCW_ENV_RUN.tmp" "$RCW_ENV_RUN"
}
rcw_oidc() {   # OIDC-App „🌐 GhostNode-Webmail“ auf der Webseite (Recht mail.webmail); Geheimnis nur in $RCW_ENV
    local des cid sec out rot=()
    des=$(rcw_env_get RC_DES_KEY); cid=$(rcw_env_get RC_OIDC_CLIENT); sec=$(rcw_env_get RC_OIDC_SECRET)
    [[ "$des" =~ ^[A-Za-z0-9]{24}$ ]] || des=$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)
    [ "${#des}" = 24 ] || { warn "Webmail: Schlüssel (des_key) ließ sich nicht erzeugen."; return 1; }
    [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || rot=(--rotate)   # Geheimnis fehlt hier → neu ausstellen lassen
    out=$(mp_site oidc ensure --url="https://$MAIL_HOST" "${rot[@]}" 2>/dev/null) || { warn "Webmail: OIDC-App auf der Webseite nicht angelegt (php tools/mailprog.php oidc ensure)."; return 1; }
    local ncid nsec
    ncid=$(sed -n 's/.*"client_id":"\(gnc_[0-9a-f]\{24\}\)".*/\1/p' <<<"$out"); nsec=$(sed -n 's/.*"secret":"\(gns_[0-9a-f]\{48\}\)".*/\1/p' <<<"$out")
    [ -n "$ncid" ] || { warn "Webmail: Antwort der Webseite unlesbar (client_id fehlt)."; return 1; }
    [ -n "$nsec" ] && sec=$nsec
    [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "Webmail: kein Geheimnis für die OIDC-App erhalten."; return 1; }
    cid=$ncid
    rcw_env_write "$des" "$cid" "$sec"
}
rcw_config() {   # rcw_config ORDNER → config/config.inc.php (enthält keine Geheimnisse: die liest Roundcube zur Laufzeit aus $RCW_ENV_RUN)
    local d=$1 pl
    pl=$(printf "'%s', " "${RCW_PLUGINS[@]}")
    cat > "$d/config/config.inc.php.tmp" <<EOF
<?php
// erzeugt von ghostnode-root.sh (ghostnode mail webmail) – nicht von Hand ändern, wird bei install/update neu geschrieben.
// Geheimnisse (des_key, OIDC-Geheimnis) stehen NICHT hier, sondern in $RCW_ENV_RUN (0640 root:$RCW_USER).
\$gn = [];
foreach ((array)@file('$RCW_ENV_RUN', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as \$l) if (preg_match("/^(RC_[A-Z_]+)='([A-Za-z0-9_]*)'\$/", \$l, \$m)) \$gn[\$m[1]] = \$m[2];
\$tls = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => '$MAIL_HOST', 'cafile' => '/etc/ssl/certs/ca-certificates.crt']];
\$config = [];
\$config['db_dsnw'] = 'sqlite:///$RCW_STATE/db/roundcube.sqlite?mode=0600';
\$config['des_key'] = \$gn['RC_DES_KEY'] ?? '';
\$config['product_name'] = 'GhostNode Webmail';
\$config['support_url'] = 'https://$DOMAIN/postfach.php';
\$config['temp_dir'] = '$RCW_STATE/temp';
\$config['log_driver'] = 'file';
\$config['log_dir'] = '$RCW_LOG';
\$config['enable_installer'] = false;
\$config['language'] = 'de_DE';
\$config['timezone'] = 'auto';
\$config['skin'] = 'elastic';
\$config['plugins'] = [${pl}'ghostnode_look'];
\$config['use_https'] = true;
\$config['session_lifetime'] = 60;
\$config['login_autocomplete'] = 0;
\$config['x_frame_options'] = 'sameorigin';
\$config['identities_level'] = 3;
\$config['max_message_size'] = '10M';
\$config['max_recipients'] = 10;
// Dovecot und Postfix auf diesem Server – immer mit TLS, Zertifikat wird gegen $MAIL_HOST geprüft
\$config['imap_host'] = 'ssl://127.0.0.1:993';
\$config['imap_conn_options'] = \$tls;
\$config['smtp_host'] = 'ssl://127.0.0.1:465';
\$config['smtp_conn_options'] = \$tls;
\$config['smtp_user'] = '%u';
\$config['smtp_pass'] = '%p';
\$config['managesieve_host'] = 'tls://127.0.0.1:$MP_SIEVE_PORT';
\$config['managesieve_conn_options'] = \$tls;
\$config['managesieve_vacation'] = 1;
\$config['drafts_mbox'] = 'Drafts';
\$config['sent_mbox'] = 'Sent';
\$config['junk_mbox'] = 'Junk';
\$config['trash_mbox'] = 'Trash';
\$config['archive_mbox'] = 'Archive';
\$config['create_default_folders'] = true;
// Anmeldung nur über „Mit GhostNode anmelden“ (OIDC). Die Webseite liefert im userinfo die Mail-Adresse (gn_mail_address) und ein
// 12-h-Sitzungspasswort (gn_mail_pw) – damit meldet sich Roundcube ganz normal bei Dovecot an (kein XOAUTH2, kein Master-Passwort).
\$config['oauth_provider'] = 'generic';
\$config['oauth_provider_name'] = 'GhostNode';
\$config['oauth_client_id'] = \$gn['RC_OIDC_CLIENT'] ?? '';
\$config['oauth_client_secret'] = \$gn['RC_OIDC_SECRET'] ?? '';
\$config['oauth_config_uri'] = 'https://$DOMAIN/.well-known/openid-configuration';
\$config['oauth_issuer'] = 'https://$DOMAIN';
\$config['oauth_scope'] = 'openid profile';
\$config['oauth_pkce'] = 'S256';
\$config['oauth_identity_fields'] = ['gn_mail_address'];
\$config['oauth_password_claim'] = 'gn_mail_pw';
\$config['oauth_user_create_map'] = ['user_name' => ['name'], 'user_email' => ['gn_mail_address'], 'language' => ['locale']];
\$config['oauth_login_redirect'] = true;
\$config['oauth_cache'] = 'db';
\$config['oauth_verify_peer'] = true;
EOF
    chown root:"$RCW_USER" "$d/config/config.inc.php.tmp" 2>/dev/null || true; chmod 640 "$d/config/config.inc.php.tmp"
    mv -f "$d/config/config.inc.php.tmp" "$d/config/config.inc.php"
}
rcw_look_src() { echo "${RCW_LOOK_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes/roundcube-ghostnode}"; }
rcw_look() {   # rcw_look ORDNER – eigenes Plugin „ghostnode_look“ (Zusatz-CSS über Elastic) einspielen
    local src d=$1/plugins/ghostnode_look; src=$(rcw_look_src)
    [ -f "$src/ghostnode_look.php" ] && [ -f "$src/ghostnode.css" ] && [ -f "$src/ghostnode.js" ] || { warn "Webmail: GhostNode-Look fehlt ($src) – Roundcube läuft mit dem Standard-Aussehen."; return 1; }
    rm -rf "$d"; install -d -m 0755 "$d"
    install -m 0644 -o root -g root "$src/ghostnode_look.php" "$src/ghostnode.css" "$src/ghostnode.js" "$d/"
}
rcw_php() {   # PHP der Webseite + eigener FPM-Pool „roundcube“ (eigener Benutzer, eigener Socket)
    local v; v=$(php_ver)
    dpkg --compare-versions "$v" ge 8.1 || { warn "Webmail: Roundcube $RC_VERSION braucht PHP ≥ 8.1 (hier: $v)."; return 1; }
    local p=php$v
    # shellcheck disable=SC2086
    install_quiet $p-fpm $p-sqlite3 $p-mbstring $p-xml $p-intl $p-curl $p-zip $p-gd curl tar gnupg || { warn "Webmail: PHP-Pakete ($p-fpm …) ließen sich nicht installieren."; return 1; }
    id -u "$RCW_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir "$RCW_STATE" --shell /usr/sbin/nologin --user-group "$RCW_USER" || { warn "Benutzer $RCW_USER ließ sich nicht anlegen."; return 1; }
    install -d -m 0700 -o "$RCW_USER" -g "$RCW_USER" "$RCW_STATE" "$RCW_STATE/db" "$RCW_STATE/temp"
    install -d -m 0750 -o "$RCW_USER" -g adm "$RCW_LOG" 2>/dev/null || install -d -m 0750 -o "$RCW_USER" "$RCW_LOG"
    local pool=/etc/php/$v/fpm/pool.d/roundcube.conf new
    new=$(printf '%s\n' "; erzeugt von ghostnode-root.sh – Webmailer (Roundcube), eigener Benutzer und Socket" "[roundcube]" "user = $RCW_USER" "group = $RCW_USER" \
        "listen = $RCW_SOCK" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660" \
        "pm = ondemand" "pm.max_children = 8" "pm.process_idle_timeout = 60s" "pm.max_requests = 500" \
        "php_admin_value[open_basedir] = $RCW_DIR:$RCW_STATE:$RCW_LOG:$RCW_ENV_RUN:/etc/ssl/certs:/usr/share/zoneinfo:/tmp" \
        "php_admin_value[upload_max_filesize] = 12M" "php_admin_value[post_max_size] = 14M" "php_admin_value[memory_limit] = 128M" \
        "php_admin_value[upload_tmp_dir] = $RCW_STATE/temp" "php_admin_value[session.save_path] = $RCW_STATE/temp" \
        "php_admin_value[date.timezone] = ${TZ_NAME:-Europe/Berlin}" "php_admin_flag[expose_php] = off" "php_admin_flag[display_errors] = off" "php_admin_value[session.cookie_secure] = 1")
    if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool"; chmod 644 "$pool"
        if is_active "$p-fpm"; then svc reload "$p-fpm" 2>/dev/null || svc restart "$p-fpm"; fi
    fi
    svc enable "$p-fpm"
    RCW_PHP=$v
}
rcw_nginx_text() {   # rcw_nginx_text MIT_TLS(0|1) → eigener Block für mail.<domain>: nur public_html, nur index.php/static.php
    local v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Webmailer (Roundcube) $MAIL_HOST (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $MAIL_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "${1:-0}" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Webmail: HTTPS-Zertifikat fehlt noch (ghostnode certs).\"; }"; fi
    echo "}"
    [ "${1:-0}" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
    echo "    server_name $MAIL_HOST;"
    echo "    root $RCW_DIR/public_html;"
    echo "    index index.php;"
    echo "    ssl_certificate $MAIL_CERT_DIR/fullchain.pem;"; echo "    ssl_certificate_key $MAIL_CERT_DIR/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy same-origin always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "    access_log /var/log/nginx/ghostnode-webmail.access.log;"; echo "    error_log /var/log/nginx/ghostnode-webmail.error.log error;"
    echo "    client_max_body_size 14m;"
    echo "    location = /favicon.ico { rewrite ^ /static.php/skins/elastic/images/favicon.ico last; }"
    echo "    location / { try_files \$uri /index.php\$is_args\$args; }"
    echo "    location ~ ^/(index|static)\\.php(/|\$) {"
    echo "        fastcgi_split_path_info ^(.+\\.php)(/.*)\$;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
    echo "        fastcgi_param PATH_INFO \$fastcgi_path_info;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:$RCW_SOCK;"
    echo "        fastcgi_read_timeout 120;"
    echo "    }"
    echo "    location ~ \\.php(/|\$) { return 404; }"
    echo "    location ~ /\\.(?!well-known) { deny all; }"
    echo "}"
}
rcw_front() {   # rcw_front AN(0|1) – der Name mail.<domain> gehört entweder dem Webmailer oder (aus) der Umleitung im Block „ghostnode-turn“
    [ -f "$CONF_DIR/nginx-sites" ] || return 0
    local l n h p k new
    l=$(grep '^ghostnode-turn|' "$CONF_DIR/nginx-sites" | head -1) || true
    [ -n "$l" ] || return 0
    IFS='|' read -r n h p k <<<"$l"
    # shellcheck disable=SC2086
    new=$(printf '%s\n' $h | grep -vx "$MAIL_HOST" | paste -sd' ' -)
    if [ "${1:-0}" != 1 ]; then new="$new $MAIL_HOST"; fi
    [ "$new" = "$h" ] && return 0
    nginx_site "$n" "$new" "$p" "$k"
}
rcw_nginx() {   # nginx-Block schreiben, prüfen, bei Fehler zurücknehmen
    local f=$RCW_SITE en tls=0 bak=""; en=/etc/nginx/sites-enabled/$(basename "$f")
    mail_tls_ok && tls=1
    rcw_front 1
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    install -d -m 0755 /var/www/letsencrypt
    rcw_nginx_text "$tls" > "$f"
    ln -sf "$f" "$en"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$en" "$f"; fi
        warn "nginx-Konfiguration für den Webmailer fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
}
rcw_run() { ( cd "$RCW_DIR" && runuser -u "$RCW_USER" -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$RCW_STATE" LANG=C.UTF-8 "$@" ); }
rcw_install() {   # einrichten oder auf die feste Version bringen (idempotent); alte Fassung bleibt als $RCW_DIR.alt für „zurück“
    mp_load
    mp_on || { warn "Webmail braucht die Mail-Programme (Dovecot): zuerst ghostnode mail programme an"; return 1; }
    command -v nginx >/dev/null 2>&1 || { warn "Webmail braucht nginx vorn (Rolle der Webseite)."; return 1; }
    step "Webmailer – Roundcube $RC_VERSION unter https://$MAIL_HOST/"
    rcw_php || return 1
    if [ "${RCW_INSTALLED:-}" != "$RC_VERSION" ] || [ ! -f "$RCW_DIR/public_html/index.php" ]; then
        rcw_fetch "$RCW_DIR.neu" || return 1
        rcw_config "$RCW_DIR.neu" || { rm -rf "$RCW_DIR.neu"; return 1; }
        rcw_look "$RCW_DIR.neu" || true
        if [ -d "$RCW_DIR" ]; then rm -rf "$RCW_DIR.alt"; mv "$RCW_DIR" "$RCW_DIR.alt"; RCW_PREV=${RCW_INSTALLED:-}; fi
        mv "$RCW_DIR.neu" "$RCW_DIR"
        RCW_INSTALLED=$RC_VERSION; RCW_UPDATED=$(date +%s)
    else
        rcw_config "$RCW_DIR" || return 1
        rcw_look "$RCW_DIR" || true
    fi
    rcw_oidc || return 1
    # Datenbank: Roundcube legt die SQLite-Datei beim ersten Zugriff selbst an; nach einem Versionswechsel das Schema nachziehen
    if [ -s "$RCW_STATE/db/roundcube.sqlite" ] && [ -x "$RCW_DIR/bin/updatedb.sh" ]; then
        rcw_run "/usr/bin/php$RCW_PHP" bin/updatedb.sh --dir=SQL --package=roundcube >/dev/null 2>&1 || warn "Webmail: Datenbank-Schema nicht nachgezogen (bin/updatedb.sh) – Details: $RCW_LOG/errors.log"
    fi
    rcw_nginx || return 1
    RCW_ON=1; mp_save
    mp_site set --webmail="https://$MAIL_HOST" >/dev/null 2>&1 || warn "Webmail-Adresse nicht in der Webseite gespeichert (Einstellung webmail_url)."
    ok "Webmail an – https://$MAIL_HOST/ (Anmeldung über „Mit GhostNode anmelden“, Recht „mail.webmail“ in Admin → Rollen vergeben)."
}
rcw_off() {   # Webmailer abschalten: nginx-Block weg, OIDC-App weg (alle Anmeldungen enden) – Daten in $RCW_STATE bleiben
    mp_load
    rm -f "$RCW_SITE" "/etc/nginx/sites-enabled/$(basename "$RCW_SITE")"
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; fi
    rcw_front 0 || true
    mp_site oidc remove >/dev/null 2>&1 || true
    mp_site set --webmail= >/dev/null 2>&1 || true
    local v; v=$(php_ver 2>/dev/null || true)
    if [ -n "$v" ] && [ -f "/etc/php/$v/fpm/pool.d/roundcube.conf" ]; then rm -f "/etc/php/$v/fpm/pool.d/roundcube.conf"; svc reload "php$v-fpm" 2>/dev/null || true; fi
    RCW_ON=0; mp_save
    ok "Webmail aus – https://$MAIL_HOST/ ist abgeschaltet. Einstellungen/Adressbücher in $RCW_STATE bleiben. Wieder an: ghostnode mail webmail an"
}
rcw_status() {
    mp_load
    echo "  Webmail:     $(rcw_on && echo an || echo aus) – https://$MAIL_HOST/"
    echo "  Roundcube:   ${RCW_INSTALLED:-nicht installiert} (feste Version im Script: $RC_VERSION$([ -n "${RCW_PREV:-}" ] && echo ", vorher $RCW_PREV"))"
    echo "  Code:        $RCW_DIR (root, nur lesbar) · Daten: $RCW_STATE (0700 $RCW_USER) · Protokoll: $RCW_LOG"
    echo "  Anmeldung:   „Mit GhostNode anmelden“ (OIDC-App $( [ -n "$(rcw_env_get RC_OIDC_CLIENT)" ] && echo vorhanden || echo fehlt)), Recht mail.webmail"
    echo "  PHP-Pool:    $([ -S "$RCW_SOCK" ] && echo läuft || echo 'läuft nicht')"
}
mp_update() {   # aus „ghostnode update“: nur was an ist, auf den Stand des Scripts bringen (nie von selbst einschalten)
    mp_on || return 0
    pf_mcow_live && return 0   # 9.6: Mailcow aktiv – Roundcube/Dovecot ruhen
    if rcw_on; then ( rcw_install ) || warn "Webmail: Update übersprungen/fehlgeschlagen – Details: ghostnode mail webmail status"; fi
    return 0
}
cmd_mailprog() {   # ghostnode mail programme [status|an|aus]
    case "${ARGS[1]:-status}" in
        status) mp_status ;;
        an|ein|on) mp_on_cmd ;;
        aus|off) mp_off_cmd ;;
        *) die "Aufruf: ghostnode mail programme [status|an|aus]" ;;
    esac
}
cmd_webmail() {   # ghostnode mail webmail [status|an|aus|update]
    case "${ARGS[1]:-status}" in
        status) rcw_status ;;
        an|ein|on|update) rcw_install || die "Webmail nicht eingerichtet (Details oben) – nichts Halbes bleibt aktiv." ;;
        aus|off) rcw_off ;;
        *) die "Aufruf: ghostnode mail webmail [status|an|aus|update]" ;;
    esac
}
# <<< gn-mailprog
# >>> gn-mailcow (9.6: Mailcow statt eigenem Mail-Stack – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mailcow_root_test.sh)
# ---------------------------------------------------------------- Mailcow (optional, ersetzt Postfix/Dovecot/rspamd/Roundcube in Stufen)
# Eigene Umsetzung. Studiert (nur zur Orientierung, nichts übernommen): mailcow-dockerized $MCOW_VERSION (GPL-3.0, github.com/mailcow/
# mailcow-dockerized) – docs.mailcow.email (Installation, „Reverse Proxy“, „IP bindings“, „Disable IPv6“, API, Identity Provider, Backup),
# generate_config.sh (Namen der Einstellungen in mailcow.conf), docker-compose.yml (Ports, Netz, Volumes), data/web/json_api.php (Form der
# API-Aufrufe), Dovecot-Doku (doveadm import, Master-Benutzer). Mailcow selbst wird unverändert als eigenständiges Programm aus dem
# offiziellen Git-Repository geholt (fester Tag + Commit, MCOW_* oben) – in dieses Repository wird nichts davon kopiert.
#   Befehl      ghostnode mailcow [status|install|update|import|sync|umschalten|zurueck|logs|remove]
#   Stufen      1 install     Mailcow läuft NEBEN dem bisherigen Stack: Weboberfläche 127.0.0.1:18097 (hinter unserem nginx),
#                             Mail-Ports nur 127.0.0.1:10025/10465/10587/10993/10995/14190 – von außen ändert sich nichts.
#               2 import      Domains, Postfächer (aus den Webseiten-Konten), Aliasse, vorhandener DKIM-Schlüssel (DNS bleibt gültig),
#                             alte Mails (Maildir /var/vmail/u<ID> + Postfach der Webseite) – beliebig oft wiederholbar.
#               3 umschalten  braucht ein frisches „ghostnode backup“; hält Postfix/Dovecot/rspamd/Roundcube an (nichts wird gelöscht
#                             oder deinstalliert) und gibt Mailcow die Ports 25/465/587/993/995/4190.
#               4 zurueck     gibt die Ports zurück und startet den alten Stack wieder. Mailcow läuft parallel weiter.
#   Profilbilder    ghostnode mailcow avatar [an|aus|status] (Standard: an): SOGo zeigt die GhostNode-Profilbilder der Postfach-Konten (Gravatar-Adresse im
#                   SOGo-JavaScript → /gn-avatar/ → avatar-mail.php der Webseite; gravatar.com wird nie angefragt), siehe mcow_nginx_text/mcow_avatar_files.
#   GhostNode-Look  ghostnode mailcow theme [an|aus|status] (Standard: an; install/update setzen ihn von selbst): SOGo über die von Mailcow
#               dafür vorgesehene Datei data/conf/sogo/custom-theme.js (server/mailcow-theme/, docs.mailcow.email → SOGo „Themes“), die
#               Oberfläche (Anmeldung/Verwaltung) als Theme-Ordner data/web/css/themes/ghostnode/ (theme.css + dark.css), gewählt über
#               die Mailcow-API (edit/ui_theme = „System → Konfiguration → Anpassen“). Beides liegt außerhalb der Git-Dateien von Mailcow.
#   Netz        Mailcows nginx nur an 127.0.0.1; unser nginx ist der einzige Weg nach außen (mail.<domain>, unsere Zertifikate,
#               SKIP_LETS_ENCRYPT=y, Kopie nach data/assets/ssl + eigener Verlängerungs-Hook). Mail-Ports nach dem Umschalten nur
#               über IPv4 (0.0.0.0): mit IPv6 sähe Postfix im Container die Adresse des Docker-Netzes und würde ihr vertrauen
#               (offenes Relay, siehe Mailcow-Doku „Disable IPv6“) – deshalb ENABLE_IPV6=false UND keine IPv6-Bindung.
#   Geheimnisse /etc/ghostnode/mailcow.env (0640 root:Web-Benutzer): API-Schlüssel, Dovecot-Master-Passwort, no-reply-Passwort – einmal
#               erzeugt, nie überschrieben, nie auf dem Bildschirm, nie in Befehlszeilen (curl liest Kopfzeilen aus einer 0600-Datei,
#               JSON kommt über stdin). Mailcows eigene Datenbank-Passwörter stehen nur in /opt/ghostnode/mailcow/mailcow.conf (0600 root).
#   Firewall    die Mail-Ports bleiben System-Ports (ghostnode firewall kann sie weder öffnen noch schließen); weil Docker an ufw vorbei
#               veröffentlicht, stehen sie nach dem Umschalten zusätzlich in docker-ports.conf (Kette DOCKER-USER, ghostnode-docker-fw).
MCOW_REPO=${MCOW_REPO:-https://github.com/mailcow/mailcow-dockerized}
MCOW_DIR=/opt/ghostnode/mailcow
MCOW_CONF=$CONF_DIR/mailcow.conf                  # Stand der Rolle – ohne Geheimnisse
MCOW_ENV=$CONF_DIR/mailcow.env                    # Geheimnisse + Schalter für die Webseite (0640 root:$APP_USER)
MCOW_ADMIN_FILE=$CONF_DIR/mailcow-admin.txt          # erstes Admin-Passwort der Mailcow-Oberfläche (0600 root) – nie auf dem Bildschirm
MCOW_PREV=$CONF_DIR/mailcow-vorher.env            # Mail-Einstellungen von Panel/Mastodon vor dem Umschalten (0600 root) – für „zurueck“
MCOW_LOG=/var/log/ghostnode-mailcow.log
MCOW_UNIT=ghostnode-mailcow
MCOW_UNIT_DIR=/etc/systemd/system
MCOW_NGINX_DIR=/etc/nginx
MCOW_SITE=ghostnode-mailcow.conf
MCOW_HTTP_PORT=18097                              # nur 127.0.0.1 – Weboberfläche + API hinter unserem nginx
MCOW_HTTPS_PORT=18098                             # nur 127.0.0.1 – ungenutzt (TLS macht unser nginx), muss aber einen freien Port haben
MCOW_NET=mailcowdockerized_mailcow-network        # Docker-Netz von Mailcow (COMPOSE_PROJECT_NAME=mailcowdockerized)
MCOW_NET_PREFIX=172.22.1                          # IPV4_NETWORK in mailcow.conf; Gateway .1, Postfix .253
MCOW_LIVE_PORTS=(25 465 587 993 995 4190)         # gehören nach dem Umschalten Mailcow (TCP)
MCOW_OLD_UNITS=(postfix dovecot rspamd clamav-daemon)
MCOW_VMAIL_OLD=${MP_VMAIL_DIR:-/var/vmail}        # Maildirs des bisherigen Dovecot (u<ID>/Maildir) – werden nur gelesen
MCOW_IMPORT_DIR=/var/lib/ghostnode/mailcow-import # Mails aus der Datenbank der Webseite als Maildir (Zwischenablage für doveadm import)
MCOW_BACKUP_DIR=/var/backups/ghostnode
MCOW_BACKUP_BIN=/usr/local/sbin/ghostnode-backup
MCOW_BACKUP_MAX_AGE=21600                         # „umschalten“ verlangt ein Backup, das höchstens 6 Stunden alt ist
MCOW_MSMTPRC=/etc/msmtprc
MCOW_CERT_HOOK=/etc/letsencrypt/renewal-hooks/deploy/ghostnode-mailcow.sh
MCOW_LE_DIR=/etc/letsencrypt/live
MCOW_CRON=/etc/cron.d/ghostnode-mailcow
MCOW_MIN_RAM_MB=5900                              # Mailcow mit ClamAV, SOGo und Volltextsuche braucht ≥ 6 GB
MCOW_CONF_VARS=(MCOW_HOST MCOW_DOMAIN MCOW_INSTALLED MCOW_STAGE MCOW_OIDC MCOW_IMPORTED MCOW_SWITCHED MCOW_WAS_ACTIVE MCOW_WAS_SITES MCOW_UFW_ADDED MCOW_VMAIL_BACKUP MCOW_OIDC_BASE MCOW_THEME MCOW_THEME_UI MCOW_AVATAR)
MCOW_ENV_VARS=(MCOW_API_URL MCOW_API_KEY MCOW_HOST MCOW_LIVE MCOW_IMAP MCOW_SMTP MCOW_MASTER_USER MCOW_MASTER_PASS MCOW_NOREPLY_PASS)

mcow_installed() { [ -f "$MCOW_CONF" ]; }
mcow_live() { [ -f "$MCOW_CONF" ] && grep -qx "MCOW_STAGE='live'" "$MCOW_CONF"; }
mcow_load() {
    # shellcheck source=/dev/null
    if [ -f "$MCOW_CONF" ]; then . "$MCOW_CONF"; fi
    MCOW_DOMAIN=${MCOW_DOMAIN:-$(pf_mail_domain)}; MCOW_HOST=${MCOW_HOST:-mail.$MCOW_DOMAIN}; MCOW_STAGE=${MCOW_STAGE:-parallel}
    MCOW_OIDC=${MCOW_OIDC:-0}; MCOW_IMPORTED=${MCOW_IMPORTED:-0}; MCOW_SWITCHED=${MCOW_SWITCHED:-0}; MCOW_VMAIL_BACKUP=${MCOW_VMAIL_BACKUP:-1}
    MCOW_THEME=${MCOW_THEME:-an}; MCOW_THEME_UI=${MCOW_THEME_UI:-0}; MCOW_AVATAR=${MCOW_AVATAR:-an}
    MCOW_WAS_ACTIVE=${MCOW_WAS_ACTIVE:-}; MCOW_WAS_SITES=${MCOW_WAS_SITES:-}; MCOW_UFW_ADDED=${MCOW_UFW_ADDED:-}
    return 0
}
mcow_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MCOW_CONF" "${MCOW_CONF_VARS[@]}"; chmod 640 "$MCOW_CONF"; }
mcow_dc() {   # 9.6: ohne unsere exportierten Variablen – sonst überschreiben z. B. SMTP_PORT/SMTP_HOST aus secrets.env Mailcows .env (Port 25 doppelt belegt)
    ( cd "$MCOW_DIR" || exit 1
      local v; for v in $(sed -n 's/^\([A-Z][A-Z0-9_]*\)=.*/\1/p' mailcow.conf 2>/dev/null); do unset "$v" 2>/dev/null || true; done   # Mailcows .env gilt, nicht unsere Umgebung
      docker compose "$@" )
}
mcow_run_log() { "$@" >>"$MCOW_LOG" 2>&1; }
mcow_host_ok() { [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ] && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]; }
mcow_pins_ok() {   # fester Tag (JJJJ-MM[x]) UND voller Commit – sonst (z. B. „TODO“) wird nichts installiert
    [[ "${MCOW_VERSION:-}" =~ ^20[0-9]{2}-[0-9]{2}[a-z]?$ ]] && [[ "${MCOW_COMMIT:-}" =~ ^[0-9a-f]{40}$ ]] && [[ "$MCOW_REPO" == https://github.com/mailcow/mailcow-dockerized ]]
}

# ---- Geheimnisse (mailcow.env): einmal erzeugt, danach nie verändert; nur MCOW_LIVE/MCOW_IMAP/MCOW_SMTP folgen der Stufe
mcow_env_get() { [ -f "$MCOW_ENV" ] || return 0; sed -n "s/^$1='\\([^']*\\)'\$/\\1/p" "$MCOW_ENV" | head -1; }
mcow_env_write() {   # mcow_env_write parallel|live – fehlende Geheimnisse erzeugen, Schalter für die Webseite setzen (atomar, 0640 root:Web-Benutzer)
    local stage=${1:-parallel}
    local MCOW_API_KEY MCOW_MASTER_USER MCOW_MASTER_PASS MCOW_NOREPLY_PASS MCOW_API_URL MCOW_LIVE MCOW_IMAP MCOW_SMTP
    MCOW_API_KEY=$(mcow_env_get MCOW_API_KEY); MCOW_MASTER_USER=$(mcow_env_get MCOW_MASTER_USER)
    MCOW_MASTER_PASS=$(mcow_env_get MCOW_MASTER_PASS); MCOW_NOREPLY_PASS=$(mcow_env_get MCOW_NOREPLY_PASS)
    [[ "$MCOW_API_KEY" =~ ^[A-Za-z0-9-]{24,128}$ ]] || MCOW_API_KEY="gn-$(rand 44)"
    [[ "$MCOW_MASTER_USER" =~ ^[a-z0-9]{6,40}$ ]] || MCOW_MASTER_USER="gnm$(rand 14 | tr 'A-Z' 'a-z')"
    [[ "$MCOW_MASTER_PASS" =~ ^[A-Za-z0-9]{24,128}$ ]] || MCOW_MASTER_PASS=$(rand 48)
    [[ "$MCOW_NOREPLY_PASS" =~ ^[A-Za-z0-9]{24,128}$ ]] || MCOW_NOREPLY_PASS=$(rand 48)
    MCOW_API_URL="http://127.0.0.1:$MCOW_HTTP_PORT"
    if [ "$stage" = live ]; then MCOW_LIVE=1; MCOW_IMAP=127.0.0.1:993; MCOW_SMTP=127.0.0.1:587
    else MCOW_LIVE=0; MCOW_IMAP=127.0.0.1:10993; MCOW_SMTP=127.0.0.1:10587; fi
    install -d -m 0750 "$CONF_DIR"
    save_kv "$MCOW_ENV" "${MCOW_ENV_VARS[@]}"
    chown root:"$APP_USER" "$MCOW_ENV" 2>/dev/null || true; chmod 640 "$MCOW_ENV"
}

# ---- mailcow.conf (gehört Mailcow; wir legen sie einmal an und pflegen danach nur „unsere“ Zeilen)
mcow_conf_get() { [ -f "$MCOW_DIR/mailcow.conf" ] || return 0; sed -n "s/^$1=//p" "$MCOW_DIR/mailcow.conf" | head -1; }
mcow_conf_put() {   # mcow_conf_put SCHLÜSSEL (Wert in GN_V – nie als Argument) → 0 geändert, 1 unverändert
    local f=$MCOW_DIR/mailcow.conf tmp
    case "$GN_V" in *$'\n'*|*"'"*|*'"'*|*' '*|*'$'*) die "Ungültiger Wert für $1 in mailcow.conf." ;; esac
    [ "$(grep -m1 "^$1=" "$f" 2>/dev/null || true)" = "$1=$GN_V" ] && return 1
    tmp=$(umask 077; mktemp "$f.XXXXXX")
    GN_K=$1 awk 'BEGIN{k=ENVIRON["GN_K"]"="; l=k ENVIRON["GN_V"]} index($0,k)==1 {if(!d) print l; d=1; next} {print} END{if(!d) print l}' "$f" > "$tmp"
    chmod 600 "$tmp"; mv -f "$tmp" "$f"
}
mcow_conf_new() {   # erste mailcow.conf: Zufallspasswörter für Mailcows eigene Datenbank/Redis (bleiben nur dort), Rest setzt mcow_conf_apply
    local f=$MCOW_DIR/mailcow.conf
    [ -s "$f" ] && return 0
    ( umask 077; printf '%s\n' "# erzeugt von ghostnode-root.sh – Einstellungen für Mailcow $MCOW_VERSION (Datei gehört Mailcow; unsere Zeilen pflegt „ghostnode mailcow install“)." \
        "# Nur root. Passwörter hier NIE ändern (Datenverlust)." \
        "MAILCOW_PASS_SCHEME=BLF-CRYPT" "DBNAME=mailcow" "DBUSER=mailcow" "DBPASS=$(rand 32)" "DBROOT=$(rand 32)" "REDISPASS=$(rand 32)" \
        "SOGO_URL_ENCRYPTION_KEY=$(rand 16)" "COMPOSE_PROJECT_NAME=mailcowdockerized" "DOVEADM_PORT=127.0.0.1:19991" "SQL_PORT=127.0.0.1:13306" "REDIS_PORT=127.0.0.1:7654" \
        "NGINX_MAX_BODY_SIZE=128m" "ACL_ANYONE=disallow" "MAILDIR_GC_TIME=7200" "MAILDIR_SUB=Maildir" "SOGO_EXPIRE_SESSION=480" "LOG_LINES=9999" \
        "ADDITIONAL_SAN=" "AUTODISCOVER_SAN=n" "SKIP_IP_CHECK=y" "SKIP_HTTP_VERIFICATION=y" "SKIP_UNBOUND_HEALTHCHECK=n" "SKIP_OLEFY=n" "SKIP_SOGO=n" "SKIP_FTS=n" \
        "FTS_HEAP=128" "FTS_PROCS=1" "ALLOW_ADMIN_EMAIL_LOGIN=n" "USE_WATCHDOG=y" "WATCHDOG_NOTIFY_BAN=n" "WATCHDOG_NOTIFY_START=n" "WATCHDOG_EXTERNAL_CHECKS=n" \
        "WATCHDOG_VERBOSE=n" "IPV6_NETWORK=fd4d:6169:6c63:6f77::/64" "WEBAUTHN_ONLY_TRUSTED_VENDORS=n" "SPAMHAUS_DQS_KEY=" "DISABLE_NETFILTER_ISOLATION_RULE=n" > "$f" )
    chmod 600 "$f"
}
mcow_port_lines() {   # mcow_port_lines parallel|live → „SCHLÜSSEL WERT“ je Zeile (Bindungen der Mail-Ports)
    if [ "${1:-parallel}" = live ]; then
        printf '%s\n' "SMTP_PORT 0.0.0.0:25" "SMTPS_PORT 0.0.0.0:465" "SUBMISSION_PORT 0.0.0.0:587" "IMAPS_PORT 0.0.0.0:993" "POPS_PORT 0.0.0.0:995" "SIEVE_PORT 0.0.0.0:4190"
    else
        printf '%s\n' "SMTP_PORT 127.0.0.1:10025" "SMTPS_PORT 127.0.0.1:10465" "SUBMISSION_PORT 127.0.0.1:10587" "IMAPS_PORT 127.0.0.1:10993" "POPS_PORT 127.0.0.1:10995" "SIEVE_PORT 127.0.0.1:14190"
    fi
    printf '%s\n' "IMAP_PORT 127.0.0.1:10143" "POP_PORT 127.0.0.1:10110"   # unverschlüsselte Ports nie öffentlich
}
mcow_conf_apply() {   # mcow_conf_apply parallel|live → unsere Zeilen in mailcow.conf (→ 0, wenn sich etwas geändert hat)
    local stage=${1:-parallel} ch=1 k v mem clam=y
    mcow_conf_new
    ln -sfn mailcow.conf "$MCOW_DIR/.env"
    mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MCOW_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    [ "${mem:-0}" -ge 7600 ] && clam=n   # ClamAV braucht allein ~1,5 GB – erst ab 8 GB eingeschaltet (nur beim ersten Anlegen gesetzt)
    [ -n "$(mcow_conf_get SKIP_CLAMD)" ] || { GN_V=$clam mcow_conf_put SKIP_CLAMD && ch=0; }
    while read -r k v; do
        [ -n "$k" ] || continue
        GN_V=$v mcow_conf_put "$k" && ch=0
    done <<EOF
MAILCOW_HOSTNAME $MCOW_HOST
TZ ${TZ_NAME:-Europe/Berlin}
HTTP_BIND 127.0.0.1
HTTP_PORT $MCOW_HTTP_PORT
HTTPS_BIND 127.0.0.1
HTTPS_PORT $MCOW_HTTPS_PORT
HTTP_REDIRECT n
SKIP_LETS_ENCRYPT y
ENABLE_SSL_SNI n
ENABLE_IPV6 false
IPV4_NETWORK $MCOW_NET_PREFIX
API_ALLOW_FROM $MCOW_NET_PREFIX.1,127.0.0.1
$(mcow_port_lines "$stage")
EOF
    GN_V=$(mcow_env_get MCOW_API_KEY) mcow_conf_put API_KEY && ch=0
    GN_V=$(mcow_env_get MCOW_MASTER_USER) mcow_conf_put DOVECOT_MASTER_USER && ch=0
    GN_V=$(mcow_env_get MCOW_MASTER_PASS) mcow_conf_put DOVECOT_MASTER_PASS && ch=0
    return $ch
}
mcow_override_text() {   # docker-compose.override.yml (von Mailcow vorgesehen): alte Maildirs + Zwischenablage nur lesbar für „doveadm import“
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mailcow) – nicht von Hand ändern
services:
  dovecot-mailcow:
    volumes:
      - $MCOW_IMPORT_DIR:/ghostnode-import/web:ro
$( [ -d "$MCOW_VMAIL_OLD" ] && echo "      - $MCOW_VMAIL_OLD:/ghostnode-import/vmail:ro" )
EOF
}

# ---- GhostNode-Look (SOGo + Mailcow-Oberfläche). Eigene Umsetzung; Quellen siehe server/mailcow-theme/*. Nichts davon fasst Daten an.
MCOW_THEME_MARK=ghostnode-mailcow-theme
MCOW_THEME_CHANGED=0; MCOW_THEME_READY=0   # READY = Dateien des Looks liegen (nur dann wählt mcow_theme_live das Theme der Oberfläche)
mcow_theme_src() { echo "${MCOW_THEME_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/mailcow-theme}"; }
mcow_theme_put() {   # mcow_theme_put QUELLE ZIEL → 0 geschrieben, 1 unverändert, 2 Fehler (atomar: Temp-Datei + mv)
    if [ -f "$2" ] && cmp -s "$1" "$2"; then return 1; fi
    install -d -m 0755 "$(dirname "$2")" && cp "$1" "$2.gn-tmp" && chmod 644 "$2.gn-tmp" && mv -f "$2.gn-tmp" "$2" || { rm -f "$2.gn-tmp"; return 2; }
    return 0
}
mcow_theme_files() {   # mcow_theme_files an|aus – nur Dateien (vor „up“); setzt MCOW_THEME_CHANGED=1, wenn die SOGo-Datei neu ist
    local mode=${1:-an} src js bak ui rc=0
    src=$(mcow_theme_src); js=$MCOW_DIR/data/conf/sogo/custom-theme.js; bak=$js.vor-ghostnode; ui=$MCOW_DIR/data/web/css/themes/ghostnode
    MCOW_THEME_CHANGED=0; MCOW_THEME_READY=0
    if [ "$mode" = an ]; then
        if ! [ -s "$src/custom-theme.js" ] || ! [ -s "$src/theme.css" ] || ! [ -s "$src/theme.json" ]; then warn "GhostNode-Look für Mailcow fehlt ($src) – übersprungen."; return 1; fi
        if [ -f "$js" ] && ! grep -q "$MCOW_THEME_MARK" "$js" && [ ! -e "$bak" ]; then cp -a "$js" "$bak" && ok "Vorhandene SOGo-Datei gesichert: $bak"; fi
        mcow_theme_put "$src/custom-theme.js" "$js" || rc=$?
        case $rc in 0) MCOW_THEME_CHANGED=1 ;; 1) ;; *) warn "SOGo-Look nicht geschrieben ($js)."; return 1 ;; esac
        mcow_theme_put "$src/theme.css" "$ui/theme.css" || [ $? = 1 ] || { warn "Mailcow-Look nicht geschrieben ($ui)."; return 1; }
        mcow_theme_put "$src/theme.css" "$ui/dark.css" || [ $? = 1 ] || { warn "Mailcow-Look (dunkel) nicht geschrieben ($ui)."; return 1; }
        mcow_theme_put "$src/theme.json" "$ui/theme.json" || [ $? = 1 ] || return 1
        MCOW_THEME_READY=1
    else
        if [ -f "$bak" ]; then
            if ! cmp -s "$bak" "$js"; then mv -f "$bak" "$js"; MCOW_THEME_CHANGED=1; else rm -f "$bak"; fi
        elif [ -f "$js" ] && grep -q "$MCOW_THEME_MARK" "$js"; then
            printf '/* SOGo-Vorgabe – GhostNode-Look aus (ghostnode mailcow theme an schaltet ihn wieder ein) */\n' > "$js.gn-tmp" && mv -f "$js.gn-tmp" "$js"; MCOW_THEME_CHANGED=1   # leer = Mailcow-Vorgabe; die Datei muss bleiben (der Compose-Mount würde sonst einen Ordner anlegen)
        fi
        [ -n "$MCOW_DIR" ] && rm -rf "$MCOW_DIR/data/web/css/themes/ghostnode"
    fi
    return 0
}
mcow_theme_live() {   # mcow_theme_live FRISCH – nach „up“ und bereiter API: SOGo neu starten (nur bei geänderter Datei), Oberfläche wählen/abwählen
    local fresh=${1:-0} body
    if [ "$MCOW_THEME_CHANGED" = 1 ] && [ "$fresh" != 1 ]; then
        mcow_run_log mcow_dc restart sogo-mailcow && ok "SOGo neu gestartet (Look/Profilbilder geändert; Browser-Cache leeren)" || warn "SOGo nicht neu gestartet – Protokoll: $MCOW_LOG"
    fi
    MCOW_THEME_CHANGED=0
    if [ "$MCOW_THEME" = an ] && [ "$MCOW_THEME_READY" = 1 ] && [ "${MCOW_THEME_UI:-0}" != 1 ]; then
        body='{"items":["ghostnode"],"attr":{"ui_theme":"ghostnode"}}'
        if printf '%s' "$body" | mcow_api POST edit/ui_theme | mcow_api_ok; then MCOW_THEME_UI=1; mcow_save; ok "Mailcow-Oberfläche: Theme „ghostnode“ gewählt"
        else warn "Theme der Mailcow-Oberfläche nicht gewählt (Verwaltung → System → Konfiguration → Anpassen → „GhostNode“) – SOGo-Look gilt trotzdem."; fi
    elif [ "$MCOW_THEME" != an ] && [ "${MCOW_THEME_UI:-0}" = 1 ]; then
        body='{"items":["ghostnode"],"attr":{"ui_theme":""}}'
        if printf '%s' "$body" | mcow_api POST edit/ui_theme | mcow_api_ok; then MCOW_THEME_UI=0; mcow_save; ok "Mailcow-Oberfläche: Vorgabe-Theme"
        else warn "Theme der Mailcow-Oberfläche nicht zurückgesetzt – Verwaltung → System → Konfiguration → Anpassen."; fi
    fi
    return 0
}
mcow_theme_cmd() {   # ghostnode mailcow theme [an|aus|status]
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    case "${1:-status}" in
        status|"") echo "  GhostNode-Look für Mailcow/SOGo: $MCOW_THEME (Oberfläche gewählt: $([ "$MCOW_THEME_UI" = 1 ] && echo ja || echo nein))" ;;
        an|aus) MCOW_THEME=$1; mcow_save
            mcow_theme_files "$MCOW_THEME" || return 1
            mcow_theme_live 0
            [ "$MCOW_THEME" = an ] && ok "GhostNode-Look an" || ok "GhostNode-Look aus – SOGo/Mailcow zeigen die Vorgabe" ;;
        *) die "Aufruf: ghostnode mailcow theme [an|aus|status]" ;;
    esac
}

# ---- Profilbilder im Webmail: SOGo muss Gravatar „anhaben“ (Vorgabe in SoObjects/SOGo/SOGoDefaults.plist: SOGoGravatarEnabled = NO). Mailcow kennt dafür
#      keine Zusatzdatei (bootstrap-sogo.sh liest nur data/conf/sogo/sogo.conf) – wir setzen eine markierte Zeile; vor einem Tag-Wechsel wird die Datei
#      zurückgesetzt (mcow_fetch), danach neu gesetzt. Eigene Umsetzung; studiert: Alinto/sogo (Gravatar.service.js, sgAvatarImage.directive.js).
MCOW_AVATAR_MARK=ghostnode-mailcow-avatar
mcow_avatar_files() {   # mcow_avatar_files an|aus → setzt MCOW_THEME_CHANGED=1, wenn sich sogo.conf geändert hat (dann startet mcow_theme_live SOGo neu)
    local mode=${1:-an} f=$MCOW_DIR/data/conf/sogo/sogo.conf tmp
    [ -f "$f" ] || return 0
    tmp=$f.gn-tmp
    if [ "$mode" = an ]; then
        grep -q "$MCOW_AVATAR_MARK" "$f" && return 0
        if grep -Eq '^[[:space:]]*SOGoGravatarEnabled[[:space:]]*=' "$f"; then warn "SOGo-Profilbilder: sogo.conf setzt SOGoGravatarEnabled schon selbst – nicht angefasst."; return 0; fi
        if ! grep -Eq '^[[:space:]]*SOGoMailAuxiliaryUserAccountsEnabled' "$f"; then warn "SOGo-Profilbilder: Ankerzeile in sogo.conf nicht gefunden (neue Mailcow-Version?) – bitte prüfen."; return 1; fi
        cp -a "$f" "$tmp" && awk -v m="$MCOW_AVATAR_MARK" '{ print } /^[[:space:]]*SOGoMailAuxiliaryUserAccountsEnabled/ && !d { print "    // " m " – Profilbilder von GhostNode statt gravatar.com (nginx tauscht die Adresse)"; print "    SOGoGravatarEnabled = YES;"; d = 1 }' "$f" > "$tmp" \
            && mv -f "$tmp" "$f" || { rm -f "$tmp"; warn "SOGo-Profilbilder: sogo.conf nicht geschrieben."; return 1; }
        MCOW_THEME_CHANGED=1; ok "SOGo: Profilbilder von GhostNode eingeschaltet (sogo.conf)"
    elif grep -q "$MCOW_AVATAR_MARK" "$f"; then
        cp -a "$f" "$tmp" && sed "/$MCOW_AVATAR_MARK/,+1d" "$f" > "$tmp" && mv -f "$tmp" "$f" || { rm -f "$tmp"; warn "SOGo-Profilbilder: sogo.conf nicht zurückgesetzt."; return 1; }
        MCOW_THEME_CHANGED=1; ok "SOGo: Profilbilder von GhostNode ausgeschaltet (sogo.conf wie bei Mailcow)"
    fi
    return 0
}
mcow_avatar_cmd() {   # ghostnode mailcow avatar [an|aus|status]
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    case "${1:-status}" in
        status|"") echo "  Profilbilder im Webmail (SOGo): $MCOW_AVATAR (sogo.conf: $(grep -q "$MCOW_AVATAR_MARK" "$MCOW_DIR/data/conf/sogo/sogo.conf" 2>/dev/null && echo gesetzt || echo 'nicht gesetzt'))" ;;
        an|aus) MCOW_AVATAR=$1; mcow_save
            mcow_avatar_files "$MCOW_AVATAR" || return 1
            ( mcow_nginx ) || true
            mcow_theme_live 0
            [ "$MCOW_AVATAR" = an ] && ok "Profilbilder im Webmail an (Browser-Cache leeren)" || ok "Profilbilder im Webmail aus – SOGo zeigt wieder die Vorgabe" ;;
        *) die "Aufruf: ghostnode mailcow avatar [an|aus|status]" ;;
    esac
}

# ---- Quelle: offizielles Git-Repository, fester Tag, Commit geprüft (fail closed)
mcow_fetch() {
    local head
    install -d -m 0750 "$(dirname "$MCOW_DIR")"
    if [ ! -d "$MCOW_DIR/.git" ]; then
        [ -e "$MCOW_DIR" ] && [ -n "$(ls -A "$MCOW_DIR" 2>/dev/null)" ] && die "$MCOW_DIR existiert, ist aber kein Mailcow-Checkout – bitte prüfen (nichts verändert)."
        mcow_run_log git clone --quiet --no-checkout "$MCOW_REPO" "$MCOW_DIR" || die "Mailcow nicht ladbar ($MCOW_REPO) – Protokoll: $MCOW_LOG"
    else
        [ "$(git -C "$MCOW_DIR" config --get remote.origin.url 2>/dev/null)" = "$MCOW_REPO" ] || die "$MCOW_DIR zeigt auf eine andere Quelle als $MCOW_REPO – nichts verändert."
        if [ "$(git -C "$MCOW_DIR" rev-parse HEAD 2>/dev/null || true)" != "$MCOW_COMMIT" ]; then
            mcow_run_log git -C "$MCOW_DIR" fetch --quiet --tags origin || die "Mailcow-Update nicht ladbar – Protokoll: $MCOW_LOG"
            # unsere SOGo-Datei zurück auf den Stand des Checkouts, damit der Wechsel nicht an einer „eigenen Änderung“ scheitert (der Look wird danach neu gesetzt)
            if grep -q "$MCOW_THEME_MARK\|SOGo-Vorgabe – GhostNode-Look aus" "$MCOW_DIR/data/conf/sogo/custom-theme.js" 2>/dev/null; then git -C "$MCOW_DIR" checkout --quiet -- data/conf/sogo/custom-theme.js 2>/dev/null || true; fi
            if grep -q "$MCOW_AVATAR_MARK" "$MCOW_DIR/data/conf/sogo/sogo.conf" 2>/dev/null; then git -C "$MCOW_DIR" checkout --quiet -- data/conf/sogo/sogo.conf 2>/dev/null || true; fi   # dito: markierte Zeile für die Profilbilder
        fi
    fi
    head=$(git -C "$MCOW_DIR" rev-parse "refs/tags/$MCOW_VERSION^{commit}" 2>/dev/null || true)
    [ "$head" = "$MCOW_COMMIT" ] || die "Mailcow-Tag $MCOW_VERSION zeigt auf ${head:-nichts} statt auf den eingetragenen Commit $MCOW_COMMIT – nichts installiert."
    if [ "$(git -C "$MCOW_DIR" rev-parse HEAD 2>/dev/null || true)" != "$MCOW_COMMIT" ] || [ ! -f "$MCOW_DIR/docker-compose.yml" ]; then
        mcow_run_log git -C "$MCOW_DIR" checkout --quiet --detach "$MCOW_COMMIT" || die "Mailcow $MCOW_VERSION ließ sich nicht auschecken (eigene Änderungen in $MCOW_DIR?) – Protokoll: $MCOW_LOG"
    fi
    [ "$(git -C "$MCOW_DIR" rev-parse HEAD)" = "$MCOW_COMMIT" ] && [ -f "$MCOW_DIR/docker-compose.yml" ] || die "Mailcow-Checkout stimmt nicht mit $MCOW_COMMIT überein."
    chmod 750 "$MCOW_DIR"
    ok "Mailcow $MCOW_VERSION (Commit ${MCOW_COMMIT:0:12}, geprüft) in $MCOW_DIR"
}

# ---- Zertifikat: unseres (Let's Encrypt über unser nginx) → Kopie für Postfix/Dovecot/nginx in den Containern
mcow_cert_names() { openssl x509 -in "$1" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2; }
mcow_cert_src() {   # → Ordner mit fullchain.pem + privkey.pem, dessen Zertifikat mail.<domain> enthält (eigenes vor dem gemeinsamen); sonst Rückgabe 1
    local d
    for d in "$MCOW_LE_DIR/$MCOW_HOST" "$MCOW_LE_DIR/ghostnode"; do
        if [ -s "$d/fullchain.pem" ] && [ -s "$d/privkey.pem" ] && mcow_cert_names "$d/fullchain.pem" | grep -qx "$MCOW_HOST"; then echo "$d"; return 0; fi
    done
    return 1
}
mcow_cert_get() {   # eigenes Zertifikat nur, wenn mail.<domain> in keinem vorhandenen steht (Webroot wie bei Mastodon)
    mcow_cert_src >/dev/null && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $MCOW_HOST – später: ghostnode mailcow install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $MCOW_HOST."; return 0; }
    dns_ok "$MCOW_HOST" || { warn "$MCOW_HOST zeigt (noch) nicht auf diesen Server – DNS-Eintrag (A) anlegen, dann: ghostnode mailcow install"; return 0; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local names=(-d "$MCOW_HOST") n out
    for n in "autoconfig.$MCOW_DOMAIN" "autodiscover.$MCOW_DOMAIN"; do dns_ok "$n" && names+=(-d "$n"); done
    out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$MCOW_HOST" "${names[@]}" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $MCOW_HOST nicht erhalten – Port 80 offen? Später: ghostnode mailcow install"; return 0; }
    ok "Zertifikat für $MCOW_HOST (Verlängerung automatisch)"
}
mcow_cert_hook_text() {   # Verlängerungs-Hook (wie tls_deploy_hook): Kopie erneuern, betroffene Container neu starten
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode mailcow) – Zertifikat für Mailcow bereitstellen (Postfix, Dovecot, nginx im Container)
D=$MCOW_DIR
[ -f "\$D/mailcow.conf" ] || exit 0
for L in $MCOW_LE_DIR/$MCOW_HOST $MCOW_LE_DIR/ghostnode; do
    if [ -s "\$L/fullchain.pem" ] && [ -s "\$L/privkey.pem" ] && openssl x509 -in "\$L/fullchain.pem" -noout -text 2>/dev/null | grep -q "DNS:$MCOW_HOST\\b"; then
        install -d -m 0755 "\$D/data/assets/ssl"
        cmp -s "\$L/fullchain.pem" "\$D/data/assets/ssl/cert.pem" && cmp -s "\$L/privkey.pem" "\$D/data/assets/ssl/key.pem" && exit 0
        install -m 0644 "\$L/fullchain.pem" "\$D/data/assets/ssl/cert.pem.neu" && install -m 0600 "\$L/privkey.pem" "\$D/data/assets/ssl/key.pem.neu" || exit 1
        mv -f "\$D/data/assets/ssl/cert.pem.neu" "\$D/data/assets/ssl/cert.pem"; mv -f "\$D/data/assets/ssl/key.pem.neu" "\$D/data/assets/ssl/key.pem"
        (cd "\$D" && docker compose restart postfix-mailcow dovecot-mailcow nginx-mailcow) >/dev/null 2>&1 || true
        exit 0
    fi
done
exit 0
EOF
}
mcow_certs() {   # Zertifikat in data/assets/ssl; ohne eigenes ein selbst erzeugtes (nur damit die Container starten – Warnung)
    local ssl=$MCOW_DIR/data/assets/ssl src
    install -d -m 0755 "$ssl"
    [ -s "$ssl/dhparams.pem" ] || { [ -s "$MCOW_DIR/data/assets/ssl-example/dhparams.pem" ] && install -m 0644 "$MCOW_DIR/data/assets/ssl-example/dhparams.pem" "$ssl/dhparams.pem"; } || true
    install -d -m 0755 "$(dirname "$MCOW_CERT_HOOK")"
    mcow_cert_hook_text > "$MCOW_CERT_HOOK"; chmod 755 "$MCOW_CERT_HOOK"
    if src=$(mcow_cert_src); then
        if ! cmp -s "$src/fullchain.pem" "$ssl/cert.pem" || ! cmp -s "$src/privkey.pem" "$ssl/key.pem"; then
            install -m 0644 "$src/fullchain.pem" "$ssl/cert.pem"; install -m 0600 "$src/privkey.pem" "$ssl/key.pem"; MCOW_CERT_CHANGED=1
        fi
        ok "Zertifikat für $MCOW_HOST → Mailcow (Kopie aus $src, Verlängerung über $(basename "$MCOW_CERT_HOOK"))"
    elif [ ! -s "$ssl/cert.pem" ] || [ ! -s "$ssl/key.pem" ]; then
        ( umask 077; openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=$MCOW_HOST" -keyout "$ssl/key.pem" -out "$ssl/cert.pem" >/dev/null 2>&1 ) || die "Vorläufiges Zertifikat ließ sich nicht erzeugen (openssl)."
        chmod 644 "$ssl/cert.pem"; MCOW_CERT_CHANGED=1
        warn "Noch kein gültiges Zertifikat für $MCOW_HOST – Mailcow startet mit einem vorläufigen, selbst erzeugten. Vor dem Umschalten: DNS + ghostnode certs, dann ghostnode mailcow install"
    fi
    return 0
}

# ---- nginx: mail.<domain> → Mailcow (127.0.0.1); der API-Schlüssel-Kopf von außen wird nie durchgereicht
mcow_nginx_text() {   # mcow_nginx_text ZERT-ORDNER|"" "NAMEN"
    local v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Mailcow $MCOW_HOST (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $2;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ -n "$1" ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Mail: HTTPS-Zertifikat fehlt noch (ghostnode certs).\"; }"; fi
    echo "}"
    [ -n "$1" ] || return 0
    [ "${MCOW_AVATAR:-an}" = aus ] || echo "limit_req_zone \$binary_remote_addr zone=gn_mailavatar:2m rate=30r/s;   # Profilbilder im Webmail: je Besucher höchstens 30/s (+ Spitze)"
    echo "server {"
    echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
    echo "    server_name $2;"
    echo "    ssl_certificate $1/fullchain.pem;"; echo "    ssl_certificate_key $1/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "    access_log /var/log/nginx/ghostnode-mailcow.access.log;"; echo "    error_log /var/log/nginx/ghostnode-mailcow.error.log error;"
    echo "    client_max_body_size 128m;"
    if [ "${MCOW_AVATAR:-an}" != aus ]; then   # Profilbilder: nur die Webseite liefert sie, nur 32 Hex-Zeichen (MD5) werden weitergereicht, kein Cookie
        echo "    location ~ \"^/gn-avatar/([0-9a-f]{32})\$\" {"
        echo "        limit_req zone=gn_mailavatar burst=80 nodelay; limit_req_status 429;"
        echo "        proxy_pass https://127.0.0.1/avatar-mail.php?h=\$1&s=\$arg_s&d=\$arg_d;"
        echo "        proxy_http_version 1.1; proxy_ssl_server_name on; proxy_ssl_name ${DOMAIN:-localhost};"
        echo "        proxy_set_header Host ${DOMAIN:-localhost}; proxy_set_header Connection \"\"; proxy_set_header Cookie \"\"; proxy_set_header Authorization \"\"; proxy_set_header X-API-Key \"\";"
        echo "        proxy_hide_header Set-Cookie;"
        echo "    }"
        echo "    location /gn-avatar/ { return 404; }"
    fi
    echo "    location / {"
    echo "        proxy_pass http://127.0.0.1:$MCOW_HTTP_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$http_host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header X-API-Key \"\";"
    echo "        proxy_set_header Accept-Encoding \"\";   # 9.6: für sub_filter unkomprimiert"
    if [ "${MCOW_AVATAR:-an}" != aus ]; then
        echo "        sub_filter_types application/javascript text/javascript application/x-javascript; sub_filter_once off;   # text/html gilt immer"
        echo "        sub_filter 'https://www.gravatar.com/avatar/' 'https://\$host/gn-avatar/';   # SOGo (Gravatar.service.js) fragt sonst gravatar.com – stattdessen die Profilbilder von GhostNode"
    else
        echo "        sub_filter_types text/html; sub_filter_once off;"
    fi
    echo "        sub_filter '</i> Single Sign-On</a>' '</i> Mit GhostNode anmelden</a>';   # Mailcows SSO-Knopf (= OIDC der Webseite) beschriften"
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "        proxy_connect_timeout 75; proxy_send_timeout 3650; proxy_read_timeout 3650;"
    echo "        proxy_buffer_size 128k; proxy_buffers 64 512k; proxy_busy_buffers_size 512k;"
    echo "    }"
    echo "}"
}
mcow_site_enabled() { [ -e "$MCOW_NGINX_DIR/sites-enabled/$1" ]; }
mcow_nginx() {   # nginx-Block schreiben und einschalten – solange Roundcube unter mail.<domain> läuft (vor dem Umschalten) nur schreiben
    local f=$MCOW_NGINX_DIR/sites-available/$MCOW_SITE en=$MCOW_NGINX_DIR/sites-enabled/$MCOW_SITE src="" hosts=$MCOW_HOST n bak="" was=0
    src=$(mcow_cert_src) || src=""
    if [ -n "$src" ]; then for n in "autoconfig.$MCOW_DOMAIN" "autodiscover.$MCOW_DOMAIN"; do mcow_cert_names "$src/fullchain.pem" | grep -qx "$n" && hosts+=" $n"; done; fi
    install -d -m 0755 /var/www/letsencrypt "$MCOW_NGINX_DIR/sites-available" "$MCOW_NGINX_DIR/sites-enabled"
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    mcow_site_enabled "$MCOW_SITE" && was=1
    mcow_nginx_text "$src" "$hosts" > "$f"
    if [ "$MCOW_STAGE" != live ] && mcow_site_enabled "$(basename "${RCW_SITE:-ghostnode-webmail.conf}")"; then
        rm -f "$en"; rm -f "$bak"
        ok "nginx: Block für $MCOW_HOST vorbereitet – bis zum Umschalten bleibt dort der bisherige Webmailer. Vorher ansehen: ssh -L $MCOW_HTTP_PORT:127.0.0.1:$MCOW_HTTP_PORT root@SERVER → http://127.0.0.1:$MCOW_HTTP_PORT"
        return 0
    fi
    if [ "$MCOW_STAGE" = live ]; then   # mail./autoconfig./autodiscover. gehören jetzt Mailcow – alte Blöcke nur abschalten (Dateien bleiben für „zurueck“)
        for n in "$(basename "${RCW_SITE:-ghostnode-webmail.conf}")" "$(basename "${MP_AUTO_SITE:-ghostnode-mailauto.conf}")"; do rm -f "$MCOW_NGINX_DIR/sites-enabled/$n"; done
    fi
    if declare -F rcw_front >/dev/null; then ( MAIL_HOST=$MCOW_HOST; rcw_front 1 ) || true; fi   # Name aus der Umleitung im Block „ghostnode-turn“ nehmen
    ln -sf "$f" "$en"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; [ "$was" = 1 ] || rm -f "$en"; else rm -f "$en" "$f"; fi
        warn "nginx-Konfiguration für $MCOW_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    ok "nginx: $hosts → 127.0.0.1:$MCOW_HTTP_PORT$([ -n "$src" ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')"
}

mcow_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Mailcow $MCOW_VERSION (Docker Compose in $MCOW_DIR)
[Unit]
Description=GhostNode: Mailcow (Docker Compose)
Requires=docker.service
After=docker.service network-online.target
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$MCOW_DIR
ExecStart=/usr/bin/docker compose up -d --remove-orphans
ExecStop=/usr/bin/docker compose down
TimeoutStartSec=900
TimeoutStopSec=300

[Install]
WantedBy=multi-user.target
EOF
}
mcow_up() {   # Container (neu) erstellen – nur geänderte werden ersetzt; mit systemd als Dienst für den Neustart des Servers
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then
        mcow_unit_text > "$MCOW_UNIT_DIR/$MCOW_UNIT.service"
        systemctl daemon-reload; systemctl enable "$MCOW_UNIT" >/dev/null 2>&1 || true
    fi
    mcow_run_log mcow_dc up -d --remove-orphans || return 1
    if [ "${MCOW_CERT_CHANGED:-0}" = 1 ]; then mcow_run_log mcow_dc restart postfix-mailcow dovecot-mailcow nginx-mailcow || true; MCOW_CERT_CHANGED=0; fi
    return 0
}

# ---- Mailcow-API vom Server aus (nur 127.0.0.1): Schlüssel aus einer 0600-Datei, Daten über stdin – nie in Argumenten
mcow_api() {   # mcow_api GET|POST PFAD [JSON auf stdin] → Antwort auf stdout; Rückgabe 0 nur bei HTTP 2xx
    local m=$1 path=$2 hdr out rc=0 code
    [[ "$path" =~ ^(get|add|edit)/[A-Za-z0-9_./@,-]{1,200}$ ]] && [[ "$path" != *..* ]] || return 2
    hdr=$(umask 077; mktemp "${MCOW_RUN_DIR:-/run}/gn-mailcow.XXXXXX") || return 1
    { printf 'X-API-Key: %s\n' "$(mcow_env_get MCOW_API_KEY)"; printf 'Host: %s\n' "$MCOW_HOST"; printf 'Accept: application/json\n'; } > "$hdr"
    if [ "$m" = GET ]; then out=$(curl --noproxy '*' -sS -m "${MCOW_API_TIMEOUT:-60}" -H @"$hdr" -w '\n%{http_code}' "http://127.0.0.1:$MCOW_HTTP_PORT/api/v1/$path" 2>/dev/null) || rc=1
    else out=$(curl --noproxy '*' -sS -m "${MCOW_API_TIMEOUT:-60}" -H @"$hdr" -H 'Content-Type: application/json' -X POST --data-binary @- -w '\n%{http_code}' "http://127.0.0.1:$MCOW_HTTP_PORT/api/v1/$path" 2>/dev/null) || rc=1; fi
    rm -f "$hdr"
    code=${out##*$'\n'}; [[ "$out" == *$'\n'* ]] && out=${out%$'\n'*} || out=""
    printf '%s\n' "$out"
    [ "$rc" = 0 ] && [[ "$code" =~ ^2[0-9][0-9]$ ]]
}
mcow_api_ok() {   # stdin: Antwort eines Schreibaufrufs → 0, wenn kein Eintrag vom Typ danger/error dabei ist
    python3 -I -c 'import json, sys
try: r = json.load(sys.stdin)
except Exception: sys.exit(1)
r = r if isinstance(r, list) else [r]
sys.exit(1 if (not r or any(isinstance(x, dict) and x.get("type") in ("danger", "error") for x in r)) else 0)'
}
mcow_api_wait() {   # nach dem Start: bis die API antwortet (Datenbank-Schema, PHP-FPM) – höchstens MCOW_WAIT × 5 s
    local i
    for i in $(seq 1 "${MCOW_WAIT:-60}"); do
        mcow_api GET get/status/version >/dev/null 2>&1 && return 0
        sleep "${MCOW_WAIT_SLEEP:-5}"
    done
    return 1
}
mcow_site() { ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailcow.php" "$@" ); }
mcow_site_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/mailcow.php" ]; }

mcow_oidc() {   # „Mit GhostNode anmelden“: OIDC-App der Webseite ↔ generischer OIDC-Anbieter in Mailcow (Geheimnis nur über Pipes)
    if ! mcow_site_ok; then warn "Anmeldung mit GhostNode bleibt aus (Webseite nicht auf diesem Server oder zu alt)."; return 0; fi
    if ! mcow_cert_src >/dev/null; then MCOW_OIDC=0; warn "Anmeldung mit GhostNode wartet auf das Zertifikat für $MCOW_HOST (ghostnode certs, dann ghostnode mailcow install)."; return 0; fi
    local rot=() j base="https://$DOMAIN"
    [ "$MCOW_OIDC" = 1 ] || rot=(--rotate)
    [ "${MCOW_OIDC_BASE:-}" = "$base" ] || rot=(--rotate)   # 9.6: Adresse der Webseite neu/anders (früher: aus der Kommandozeile falsch berechnet) → Anbieter neu eintragen
    j=$(mcow_site oidc ensure --url="https://$MCOW_HOST" --base="$base" "${rot[@]}" 2>/dev/null) || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostNode bleibt aus."; return 0; }
    if printf '%s' "$j" | grep -q '"secret":""'; then ok "Anmeldung mit GhostNode: unverändert (Rechte mail.webmail / mail.send)"; return 0; fi
    if printf '%s' "$j" | python3 -I -c 'import json, sys
d = json.load(sys.stdin)
for k in ("client_id", "secret", "authorize_url", "token_url", "userinfo_url", "redirect_url"):
    if not isinstance(d.get(k), str) or not d[k]: sys.exit(1)
print(json.dumps({"items": ["identity-provider"], "attr": {"authsource": "generic-oidc", "authorize_url": d["authorize_url"], "token_url": d["token_url"],
    "userinfo_url": d["userinfo_url"], "client_id": d["client_id"], "client_secret": d["secret"], "redirect_url": d["redirect_url"],
    "client_scopes": "openid profile email", "ignore_ssl_error": False, "login_provisioning": False}}))' | mcow_api POST edit/identity-provider | mcow_api_ok; then
        MCOW_OIDC=1; MCOW_OIDC_BASE=$base; mcow_save
        mcow_site oidc an >/dev/null 2>&1 || true
        ok "Anmeldung mit GhostNode eingerichtet (Mailcow-Oberfläche + SOGo; Rechte mail.webmail / mail.send)"
    else
        MCOW_OIDC=0; mcow_save
        warn "Mailcow hat die Anmeldung mit GhostNode nicht übernommen – erneut: ghostnode mailcow install"
    fi
    j=""
    return 0
}
mcow_admin_pw() {   # Mailcow kommt mit dem bekannten Start-Passwort (admin/moohoo) – sofort durch ein zufälliges ersetzen (nur in $MCOW_ADMIN_FILE, 0600 root)
    [ -s "$MCOW_ADMIN_FILE" ] && return 0
    local pw; pw="$(rand 28)-$(rand 4)9"
    if GN_PW=$pw python3 -I -c 'import json, os
p = os.environ["GN_PW"]
print(json.dumps({"items": ["admin"], "attr": {"password": p, "password2": p, "active": 1}}))' | mcow_api POST edit/admin | mcow_api_ok; then
        ( umask 077; printf 'Mailcow-Verwaltung https://%s/admin\nBenutzer: admin\nPasswort: %s\n(erzeugt von ghostnode-root.sh am %s – nach der ersten Anmeldung Zwei-Faktor einrichten)\n' "$MCOW_HOST" "$pw" "$(date '+%d.%m.%Y %H:%M')" > "$MCOW_ADMIN_FILE" )
        chmod 600 "$MCOW_ADMIN_FILE"
        ok "Start-Passwort der Mailcow-Verwaltung ersetzt – Zugang steht in $MCOW_ADMIN_FILE (nur root)"
    else
        warn "Start-Passwort der Mailcow-Verwaltung NICHT ersetzt (admin/moohoo gilt noch!) – erneut: ghostnode mailcow install; bis dahin bleibt $MCOW_HOST gesperrt."; pw=""; return 1
    fi
    pw=""
}
mcow_dkim_import() {   # vorhandenen DKIM-Schlüssel (rspamd, Selektor gn2026) nach Mailcow – der DNS-Eintrag bleibt gültig; der Schlüssel geht nur über eine Pipe
    declare -F mail_load >/dev/null || return 0
    mail_load
    [ -s "${MAIL_DKIM_KEY:-/nonexistent}" ] || { ok "Kein vorhandener DKIM-Schlüssel – Mailcow erzeugt beim Anlegen der Domain einen eigenen (DNS-Eintrag: Mailcow-Oberfläche → Domain → DKIM)"; return 0; }
    local have pub
    pub=$(mail_dkim_pub)
    have=$(mcow_api GET "get/dkim/$MCOW_DOMAIN" 2>/dev/null | python3 -I -c 'import json, sys
try: d = json.load(sys.stdin)
except Exception: d = {}
print((d.get("dkim_selector") or "") + " " + (d.get("pubkey") or "") if isinstance(d, dict) else " ")' 2>/dev/null || true)
    if [ -n "$pub" ] && [ "$have" = "$MAIL_DKIM_SELECTOR $pub" ]; then ok "DKIM: Mailcow signiert mit dem vorhandenen Schlüssel (Selektor $MAIL_DKIM_SELECTOR)"; return 0; fi
    if GN_F=$MAIL_DKIM_KEY GN_D=$MCOW_DOMAIN GN_S=$MAIL_DKIM_SELECTOR python3 -I -c 'import json, os
print(json.dumps({"domain": os.environ["GN_D"], "dkim_selector": os.environ["GN_S"], "overwrite_existing": 1, "private_key_file": open(os.environ["GN_F"]).read()}))' \
        | mcow_api POST add/dkim_import | mcow_api_ok; then ok "DKIM-Schlüssel übernommen (Selektor $MAIL_DKIM_SELECTOR) – der vorhandene DNS-Eintrag bleibt gültig"
    else warn "DKIM-Schlüssel nicht übernommen – in der Mailcow-Oberfläche (Domain → DKIM → Importieren) nachholen, sonst passt der DNS-Eintrag nicht mehr."; return 1; fi
}
mcow_sync() {   # Abgleich Webseite → Mailcow (Domains, Postfächer, Aliasse, Admin-Postfach) – die Logik liegt in der Webseite (inc/modules/mailcow.php)
    mcow_site_ok || { warn "Abgleich braucht die Webseite auf diesem Server (tools/mailcow.php)."; return 1; }
    local out rc=0
    out=$(mcow_site sync 2>&1) || rc=$?
    printf '%s\n' "$out" | cut -c1-300 | sed 's/^/    /'
    [ "$rc" = 0 ] && ok "Abgleich Webseite → Mailcow" || warn "Abgleich mit Fehlern – Details oben; erneut: ghostnode mailcow sync"
    return $rc
}

# ---- Übernahme alter Mails (nur lesen): /var/vmail/u<ID>/Maildir + Postfach der Webseite → doveadm import (überspringt schon vorhandene)
mcow_import() {
    mcow_load
    mcow_site_ok || { warn "Übernahme braucht die Webseite auf diesem Server."; return 1; }
    local boxes uid addr state n=0 bad=0 old web q date
    boxes=$(mcow_site boxes 2>/dev/null) || { warn "Liste der Postfächer nicht gelesen."; return 1; }
    [ -n "$boxes" ] || { warn "Noch keine Postfächer in Mailcow – zuerst: ghostnode mailcow sync"; return 1; }
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$MCOW_IMPORT_DIR")" 2>/dev/null || true
    install -d -m 0750 -o "$APP_USER" -g "$APP_USER" "$MCOW_IMPORT_DIR"
    mcow_site maildir --dir="$MCOW_IMPORT_DIR" >>"$MCOW_LOG" 2>&1 || warn "Mails aus der Datenbank der Webseite nicht vollständig bereitgestellt – Protokoll: $MCOW_LOG"
    chmod -R a+rX "$MCOW_IMPORT_DIR" 2>/dev/null || true   # im Container liest der Benutzer vmail (5000); von außen schützt /var/lib/ghostnode (0750)
    local ov=$MCOW_DIR/docker-compose.override.yml
    if [ -f "$ov" ] && ! grep -q 'erzeugt von ghostnode-root.sh' "$ov"; then warn "Eigene docker-compose.override.yml in $MCOW_DIR – Übernahme übersprungen (Ordner /ghostnode-import dort selbst einhängen)."; return 1; fi
    if [ "$(mcow_override_text)" != "$(cat "$ov" 2>/dev/null || true)" ]; then mcow_override_text > "$ov"; chmod 640 "$ov"; mcow_run_log mcow_dc up -d dovecot-mailcow || { warn "Dovecot-Container nicht neu erstellt – Protokoll: $MCOW_LOG"; return 1; }; sleep "${MCOW_WAIT_SLEEP:-5}"; fi
    while read -r uid addr state; do
        [[ "$uid" =~ ^[1-9][0-9]{0,9}$ ]] && [[ "$addr" =~ ^[a-z0-9]([a-z0-9._-]{0,62}[a-z0-9])?@[a-z0-9.-]{4,200}$ ]] && [ "${state:-0}" != 0 ] || continue
        old=$MCOW_VMAIL_OLD/u$uid/Maildir; web=$MCOW_IMPORT_DIR/$addr/Maildir; q=(all)
        if [ -d "$old" ]; then
            mcow_run_log mcow_dc exec -T dovecot-mailcow doveadm import -s -u "$addr" "maildir:/ghostnode-import/vmail/u$uid/Maildir" "" all || { bad=$((bad+1)); continue; }
            # Mails, die schon als Kopie im alten Maildir lagen, nicht ein zweites Mal aus der Datenbank holen: nur was älter ist als dessen älteste Mail
            date=$(find "$old/cur" "$old/new" -type f -printf '%T@\n' 2>/dev/null | sort -n | head -1 | cut -d. -f1)
            if [[ "$date" =~ ^[0-9]{6,12}$ ]]; then q=(BEFORE "$(LC_ALL=C date -d "@$date" '+%d-%b-%Y')"); fi
        fi
        if [ -d "$web/cur" ] && [ -n "$(ls -A "$web/cur" 2>/dev/null)" ]; then
            mcow_run_log mcow_dc exec -T dovecot-mailcow doveadm import -s -u "$addr" "maildir:/ghostnode-import/web/$addr/Maildir" "" "${q[@]}" || { bad=$((bad+1)); continue; }
        fi
        n=$((n+1))
    done <<<"$boxes"
    MCOW_IMPORTED=$(date +%s); mcow_save
    if [ "$bad" = 0 ]; then ok "Alte Mails übernommen: $n Postfächer (Quelle bleibt unverändert: $MCOW_VMAIL_OLD, Postfach der Webseite)"
    else warn "Alte Mails: $n Postfächer übernommen, $bad mit Fehlern – Protokoll: $MCOW_LOG; erneut: ghostnode mailcow import"; return 1; fi
}

# ---- Backup: Mailcows eigenes Sicherungs-Script (helper-scripts/backup_and_restore.sh) im täglichen ghostnode-backup
mcow_backup_hook_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Wiederherstellen: server/ROOTSERVER.md → Mailcow.
if [ -f $MCOW_CONF ] && [ -x $MCOW_DIR/helper-scripts/backup_and_restore.sh ]; then
    mkdir -p "\$W/mailcow"
    WAS="crypt redis rspamd postfix mysql"
    if grep -q "^MCOW_VMAIL_BACKUP='1'" $MCOW_CONF; then WAS="\$WAS vmail"; fi
    { MAILCOW_BACKUP_LOCATION="\$W/mailcow" THREADS=2 $MCOW_DIR/helper-scripts/backup_and_restore.sh backup \$WAS >/dev/null 2>&1 \\
      && tar -czf "\$W/mailcow-einstellungen.tar.gz" -C $CONF_DIR $(basename "$MCOW_CONF") $(basename "$MCOW_ENV") -C $MCOW_DIR mailcow.conf; } \\
        || { echo "Mailcow-Backup fehlgeschlagen (laufen die Container? ghostnode mailcow status)" >&2; MAILCOW_BACKUP_FEHLER=1; }
fi
EOF
}
mcow_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    mcow_backup_hook_text > "$CONF_DIR/backup.d/mailcow.sh"; chmod 640 "$CONF_DIR/backup.d/mailcow.sh"
    ok "tägliches Backup enthält Mailcow (Datenbank, Schlüssel, Einstellungen$([ "$MCOW_VMAIL_BACKUP" = 1 ] && echo ', Postfächer' || echo ' – ohne Postfächer: MCOW_VMAIL_BACKUP=1 in mailcow.conf'))"
}
mcow_backup_fresh() {   # gibt es ein Backup, das höchstens MCOW_BACKUP_MAX_AGE Sekunden alt ist?
    local f age
    f=$(ls -t "$MCOW_BACKUP_DIR"/ghostnode-* 2>/dev/null | head -1) || true
    [ -n "$f" ] && [ -s "$f" ] || return 1
    age=$(( $(date +%s) - $(stat -c %Y "$f" 2>/dev/null || echo 0) ))
    [ "$age" -ge 0 ] && [ "$age" -le "$MCOW_BACKUP_MAX_AGE" ]
}

# ---- Firewall: Mail-Ports bleiben System-Ports; Docker-Kette (DOCKER-USER) lässt sie nach dem Umschalten von außen durch
mcow_port_busy() { ss -ltnH "sport = :$1" 2>/dev/null | grep -q .; }
mcow_fw() {   # mcow_fw AN(0|1)
    local p f=${DOCKER_PORTS_CONF:-/etc/ghostnode/docker-ports.conf} tmp
    if command -v ufw >/dev/null 2>&1; then
        if [ "${1:-0}" = 1 ]; then
            local have; have=$(ufw status 2>/dev/null || true)
            for p in "${MCOW_LIVE_PORTS[@]}"; do
                grep -qE "^$p/tcp +ALLOW" <<<"$have" && continue   # Regel des bisherigen Stacks – bleibt unverändert
                if ufw allow "$p/tcp" comment 'Mailcow' >/dev/null 2>&1; then [[ " ${MCOW_UFW_ADDED:-} " == *" $p "* ]] || MCOW_UFW_ADDED="${MCOW_UFW_ADDED:+$MCOW_UFW_ADDED }$p"; else warn "ufw-Regel für Port $p nicht gesetzt."; fi
            done
        else
            for p in ${MCOW_UFW_ADDED:-}; do [[ "$p" =~ ^[0-9]{1,5}$ ]] && { ufw delete allow "$p/tcp" >/dev/null 2>&1 || true; }; done   # nur, was Mailcow selbst geöffnet hat
            MCOW_UFW_ADDED=""
        fi
        mcow_save
    fi
    [ -f "$f" ] || { [ "${1:-0}" = 1 ] && declare -F setup_docker_fw >/dev/null && setup_docker_fw; }
    if [ -f "$f" ]; then
        tmp=$(mktemp "$f.XXXXXX")
        grep -v ' # gn-mailcow$' "$f" > "$tmp" || true
        if [ "${1:-0}" = 1 ]; then for p in "${MCOW_LIVE_PORTS[@]}"; do echo "$p/tcp # gn-mailcow" >> "$tmp"; done; fi
        chmod 644 "$tmp"; mv -f "$tmp" "$f"
        if declare -F setup_docker_fw >/dev/null; then setup_docker_fw >/dev/null 2>&1 || warn "Docker-Firewall nicht neu geschrieben – ghostnode update --only=fw"; fi
    fi
    FW_PROT_CACHE=""
    return 0
}

# ---- System-Mails (Webseite, Panel, Mastodon) über no-reply@ per Submission; vorherige Einstellungen bleiben für „zurueck“ erhalten
mcow_msmtp_text() {
    local pw; pw=$(mcow_env_get MCOW_NOREPLY_PASS)
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mailcow umschalten) – System-Mails über Mailcow als no-reply@$MCOW_DOMAIN
defaults
auth on
tls on
tls_starttls on
tls_trust_file /etc/ssl/certs/ca-certificates.crt
syslog LOG_MAIL
account default
host $MCOW_HOST
port 587
from no-reply@$MCOW_DOMAIN
user no-reply@$MCOW_DOMAIN
password "$pw"
EOF
}
mcow_prev_put() {   # mcow_prev_put SCHLÜSSEL (Wert in GN_V) – einmal merken, nie überschreiben (damit „zurueck“ den Stand VOR Mailcow kennt)
    grep -q "^$1=" "$MCOW_PREV" 2>/dev/null && return 0
    ( umask 077; printf '%s=%s\n' "$1" "$(printf '%s' "$GN_V" | base64 -w0)" >> "$MCOW_PREV" )
}
mcow_prev_get() { [ -f "$MCOW_PREV" ] || return 1; local v; v=$(sed -n "s/^$1=//p" "$MCOW_PREV" | head -1); grep -q "^$1=" "$MCOW_PREV" || return 1; printf '%s' "$v" | base64 -d 2>/dev/null; }
mcow_sysmail() {   # mcow_sysmail AN(0|1)
    local k v pw
    if [ "${1:-0}" = 1 ]; then
        if [ -f "$MCOW_MSMTPRC" ] && ! grep -q 'ghostnode mailcow umschalten' "$MCOW_MSMTPRC"; then cp -a "$MCOW_MSMTPRC" "$MCOW_MSMTPRC.vor-mailcow"; fi
        command -v msmtp >/dev/null 2>&1 || apt-get install -y -qq msmtp >/dev/null 2>&1 || true
        ( umask 077; mcow_msmtp_text > "$MCOW_MSMTPRC.tmp" ); chown root:"$APP_USER" "$MCOW_MSMTPRC.tmp" 2>/dev/null || true; chmod 640 "$MCOW_MSMTPRC.tmp"; mv -f "$MCOW_MSMTPRC.tmp" "$MCOW_MSMTPRC"
        ok "System-Mails der Webseite → $MCOW_HOST:587 als no-reply@$MCOW_DOMAIN"
        if declare -F pel_installed >/dev/null && pel_installed && [ -f "${PEL_DIR:-/nonexistent}/.env" ]; then
            for k in MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_SCHEME MAIL_USERNAME MAIL_PASSWORD MAIL_FROM_ADDRESS; do GN_V=$(pel_env_get "$k") mcow_prev_put "PEL_$k"; done
            pw=$(mcow_env_get MCOW_NOREPLY_PASS)
            pel_env_set MAIL_MAILER smtp; pel_env_set MAIL_HOST "$MCOW_HOST"; pel_env_set MAIL_PORT 587; pel_env_set MAIL_SCHEME smtp
            pel_env_set MAIL_USERNAME "no-reply@$MCOW_DOMAIN"; pel_env_set MAIL_PASSWORD "$pw"; pel_env_set MAIL_FROM_ADDRESS "no-reply@$MCOW_DOMAIN"
            pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true
            ok "Panel-Mail → Mailcow (no-reply@$MCOW_DOMAIN)"
        fi
        if declare -F mstdn_installed >/dev/null && mstdn_installed && [ -f "${MSTDN_ENV:-/nonexistent}" ]; then
            for k in SMTP_SERVER SMTP_PORT SMTP_LOGIN SMTP_PASSWORD SMTP_FROM_ADDRESS SMTP_AUTH_METHOD SMTP_OPENSSL_VERIFY_MODE SMTP_ENABLE_STARTTLS SMTP_TLS SMTP_SSL; do GN_V=$(mstdn_env_get "$k") mcow_prev_put "MSTDN_$k"; done
            pw=$(mcow_env_get MCOW_NOREPLY_PASS)
            mstdn_env_put SMTP_SERVER "$MCOW_HOST" || true; mstdn_env_put SMTP_PORT 587 || true; mstdn_env_put SMTP_LOGIN "no-reply@$MCOW_DOMAIN" || true
            mstdn_env_put SMTP_PASSWORD "$pw" || true; mstdn_env_put SMTP_FROM_ADDRESS "no-reply@$MCOW_DOMAIN" || true; mstdn_env_put SMTP_AUTH_METHOD plain || true
            mstdn_env_put SMTP_OPENSSL_VERIFY_MODE peer || true; mstdn_env_put SMTP_ENABLE_STARTTLS always || true; mstdn_env_put SMTP_TLS "" || true; mstdn_env_put SMTP_SSL "" || true
            ( mstdn_load; pf_mstdn_vars; mstdn_files; mstdn_run_log mstdn_dc up -d --remove-orphans ) || warn "Mastodon nicht neu gestartet – ghostnode mastodon install"
            ok "Mastodon-Mail → Mailcow (no-reply@$MCOW_DOMAIN, über das Mailcow-Netz)"
        fi
    else
        if [ -f "$MCOW_MSMTPRC.vor-mailcow" ]; then mv -f "$MCOW_MSMTPRC.vor-mailcow" "$MCOW_MSMTPRC"; ok "msmtp wieder wie vor dem Umschalten"
        elif grep -q 'ghostnode mailcow umschalten' "$MCOW_MSMTPRC" 2>/dev/null; then rm -f "$MCOW_MSMTPRC"; if declare -F setup_mail >/dev/null && want mail; then ( setup_mail ) || true; fi; fi
        if declare -F pel_installed >/dev/null && pel_installed && [ -f "${PEL_DIR:-/nonexistent}/.env" ] && [ "$(pel_env_get MAIL_HOST)" = "$MCOW_HOST" ]; then
            for k in MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_SCHEME MAIL_USERNAME MAIL_PASSWORD MAIL_FROM_ADDRESS; do if v=$(mcow_prev_get "PEL_$k"); then pel_env_set "$k" "$v"; fi; done
            pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true
            ok "Panel-Mail wieder wie vor dem Umschalten"
        fi
        if declare -F mstdn_installed >/dev/null && mstdn_installed && [ -f "${MSTDN_ENV:-/nonexistent}" ] && [ "$(mstdn_env_get SMTP_SERVER)" = "$MCOW_HOST" ]; then
            for k in SMTP_SERVER SMTP_PORT SMTP_LOGIN SMTP_PASSWORD SMTP_FROM_ADDRESS SMTP_AUTH_METHOD SMTP_OPENSSL_VERIFY_MODE SMTP_ENABLE_STARTTLS SMTP_TLS SMTP_SSL; do if v=$(mcow_prev_get "MSTDN_$k"); then mstdn_env_put "$k" "$v" || true; fi; done
            ( mstdn_load; pf_mstdn_vars; mstdn_files; mstdn_run_log mstdn_dc up -d --remove-orphans ) || warn "Mastodon nicht neu gestartet – ghostnode mastodon install"
            ok "Mastodon-Mail wieder wie vor dem Umschalten"
        fi
    fi
    return 0
}

# ---- alter Stack: nur anhalten/wieder starten – Pakete, Einstellungen, Maildirs und die Mails der Webseite bleiben unangetastet
mcow_old_stop() {
    local u act="" sites="" n
    for u in "${MCOW_OLD_UNITS[@]}"; do if is_active "$u"; then act+="${act:+ }$u"; fi; done
    for n in "$(basename "${RCW_SITE:-ghostnode-webmail.conf}")" "$(basename "${MP_AUTO_SITE:-ghostnode-mailauto.conf}")"; do mcow_site_enabled "$n" && sites+="${sites:+ }$n"; done
    [ -n "${MCOW_WAS_ACTIVE:-}" ] || MCOW_WAS_ACTIVE=${act:-keine}
    [ -n "${MCOW_WAS_SITES:-}" ] || MCOW_WAS_SITES=${sites:-keine}
    mcow_save
    for u in $act; do
        svc stop "$u" >/dev/null 2>&1 || true
        if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl disable "$u" >/dev/null 2>&1 || true; fi
    done
    [ -f "${MAIL_CRON:-/nonexistent}" ] && mv -f "$MAIL_CRON" "$MAIL_CRON.pause"   # Namen mit Punkt übergeht cron – kein „postfix reload“ alle 2 min
    ok "Bisheriger Mail-Stack angehalten (${act:-lief nicht}) – nichts gelöscht, nichts deinstalliert"
}
mcow_old_start() {
    local u n
    [ -f "${MAIL_CRON:-/nonexistent}.pause" ] && mv -f "$MAIL_CRON.pause" "$MAIL_CRON"
    for u in ${MCOW_WAS_ACTIVE:-}; do
        [ "$u" = keine ] && continue
        if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl enable "$u" >/dev/null 2>&1 || true; fi
        svc start "$u" >/dev/null 2>&1 || warn "$u startet nicht – journalctl -u $u"
    done
    for n in ${MCOW_WAS_SITES:-}; do
        [ "$n" = keine ] && continue
        [ -f "$MCOW_NGINX_DIR/sites-available/$n" ] && ln -sf "$MCOW_NGINX_DIR/sites-available/$n" "$MCOW_NGINX_DIR/sites-enabled/$n"
    done
    ok "Bisheriger Mail-Stack läuft wieder (${MCOW_WAS_ACTIVE:-nichts})"
}

mcow_switch() {   # ghostnode mailcow umschalten
    mcow_installed || die "Mailcow ist hier nicht eingerichtet – zuerst: ghostnode mailcow install"
    mcow_load
    [ "$MCOW_STAGE" != live ] || { ok "Mailcow hat die Mail-Ports schon (umgeschaltet am $(date -d "@${MCOW_SWITCHED:-0}" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?'))."; return 0; }
    [ "${MCOW_INSTALLED:-}" = "$MCOW_VERSION" ] || die "Mailcow ist nicht fertig eingerichtet – zuerst: ghostnode mailcow install"
    mcow_cert_src >/dev/null || die "Für $MCOW_HOST gibt es noch kein gültiges Zertifikat – zuerst DNS + ghostnode certs, dann ghostnode mailcow install. Nichts umgeschaltet."
    mcow_api GET get/status/version >/dev/null 2>&1 || die "Die Mailcow-API antwortet nicht – ghostnode mailcow status. Nichts umgeschaltet."
    mcow_backup_fresh || die "Vor dem Umschalten bitte ein frisches Backup: ghostnode backup (höchstens $((MCOW_BACKUP_MAX_AGE / 3600)) Stunden alt). Nichts umgeschaltet."
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Umschalten bitte im Terminal ausführen oder --yes angeben."
        echo "  ⚠ Danach nimmt Mailcow alle Mails an (Ports ${MCOW_LIVE_PORTS[*]}). Postfix, Dovecot, rspamd und der bisherige Webmailer werden angehalten"
        echo "    (nicht gelöscht). Bisherige App-Passwörter der Webseite gelten dann nicht mehr – neue gibt es in der Mailcow-Oberfläche. Zurück: ghostnode mailcow zurueck"
        local a; read -r -p "  Jetzt auf Mailcow umschalten? Tippe UMSCHALTEN: " a; [ "$a" = UMSCHALTEN ] || die "Abgebrochen – nichts geändert."
    fi
    step "Mailcow übernimmt die Mail-Ports – $MCOW_HOST"
    ( mcow_sync ) || die "Abgleich der Postfächer fehlgeschlagen – nichts umgeschaltet."
    ( mcow_dkim_import ) || warn "DKIM bitte vor dem Umschalten prüfen (siehe oben)."
    ( mcow_import ) || warn "Alte Mails nicht vollständig übernommen – nachholen mit: ghostnode mailcow import (die Quelle bleibt erhalten)"
    mcow_old_stop
    local p busy=""
    for p in "${MCOW_LIVE_PORTS[@]}"; do if mcow_port_busy "$p"; then busy+=" $p"; fi; done
    if [ -n "$busy" ]; then mcow_old_start; MCOW_WAS_ACTIVE=""; MCOW_WAS_SITES=""; mcow_save; die "Port(s)$busy sind noch belegt (ss -ltnp) – alter Stack läuft wieder, nichts umgeschaltet."; fi
    MCOW_STAGE=live; mcow_conf_apply live || true
    if ! mcow_up; then
        MCOW_STAGE=parallel; mcow_conf_apply parallel || true; mcow_up || true; mcow_old_start; MCOW_WAS_ACTIVE=""; MCOW_WAS_SITES=""; mcow_save
        die "Mailcow ließ sich nicht an die Mail-Ports binden – alter Stack läuft wieder (Protokoll: $MCOW_LOG)."
    fi
    MCOW_SWITCHED=$(date +%s); mcow_save
    mcow_env_write live
    mcow_fw 1
    mcow_nginx || warn "nginx für $MCOW_HOST nicht umgestellt – ghostnode mailcow install"
    mcow_sysmail 1
    if mcow_site_ok && [ -f "$WEB_DIR/tools/mailprog.php" ]; then ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailprog.php" set --programme=0 --webmail= >/dev/null 2>&1 ) || true; fi
    mcow_state
    ok "Umgeschaltet: Mailcow nimmt jetzt Mails an. Prüfen: ghostnode mailcow status · ghostnode mail check · Testmail von außen."
    echo "  Zurück (alter Stack wieder aktiv, Mailcow läuft parallel weiter): ghostnode mailcow zurueck"
}
mcow_back() {   # ghostnode mailcow zurueck
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    [ "$MCOW_STAGE" = live ] || { ok "Der bisherige Mail-Stack ist aktiv – nichts zurückzuschalten."; return 0; }
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Zurückschalten bitte im Terminal ausführen oder --yes angeben."
        echo "  ⚠ Mails, die seit dem Umschalten nur in Mailcow angekommen sind, bleiben dort (Weboberfläche über den SSH-Tunnel, siehe ROOTSERVER.md)."
        local a; read -r -p "  Zurück zum bisherigen Mail-Stack? Tippe ZURUECK: " a; [ "$a" = ZURUECK ] || die "Abgebrochen – nichts geändert."
    fi
    step "Zurück zum bisherigen Mail-Stack"
    MCOW_STAGE=parallel; mcow_conf_apply parallel || true
    mcow_up || warn "Mailcow nicht neu gebunden – Protokoll: $MCOW_LOG"
    local p busy=""
    for p in "${MCOW_LIVE_PORTS[@]}"; do if mcow_port_busy "$p"; then busy+=" $p"; fi; done
    [ -z "$busy" ] || warn "Port(s)$busy sind noch belegt – der alte Stack startet evtl. nicht (ss -ltnp)."
    mcow_save
    mcow_env_write parallel
    mcow_fw 0
    rm -f "$MCOW_NGINX_DIR/sites-enabled/$MCOW_SITE"
    mcow_sysmail 0
    mcow_old_start
    ( mcow_nginx ) || true
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; fi
    if mcow_site_ok && [ -f "$WEB_DIR/tools/mailprog.php" ]; then
        local args=()
        declare -F mp_on >/dev/null && mp_on && args+=(--programme=1)
        declare -F rcw_on >/dev/null && rcw_on && args+=(--webmail="https://$MCOW_HOST")
        [ ${#args[@]} -eq 0 ] || ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailprog.php" set "${args[@]}" >/dev/null 2>&1 ) || true
    fi
    MCOW_WAS_ACTIVE=""; MCOW_WAS_SITES=""; mcow_save
    mcow_state
    ok "Zurückgeschaltet: der bisherige Stack nimmt wieder Mails an; Mailcow läuft parallel weiter (nur 127.0.0.1). Erneut: ghostnode mailcow umschalten"
}

mcow_state() {   # Stand für Admin → Server (ohne Geheimnisse)
    install -d -m 0750 -o root -g "$APP_USER" /var/lib/ghostnode 2>/dev/null || true
    local f=${MCOW_STATE:-/var/lib/ghostnode/mailcow.json}
    printf '{"installed":true,"url":"https://%s","domain":"%s","version":"%s","stage":"%s","oidc":%s,"imported":%s,"switched":%s,"updated":%s}\n' \
        "$MCOW_HOST" "$MCOW_DOMAIN" "${MCOW_INSTALLED:-?}" "$MCOW_STAGE" "$([ "$MCOW_OIDC" = 1 ] && echo true || echo false)" "${MCOW_IMPORTED:-0}" "${MCOW_SWITCHED:-0}" "$(date +%s)" > "$f.tmp"
    chown root:"$APP_USER" "$f.tmp" 2>/dev/null || true; chmod 640 "$f.tmp"; mv -f "$f.tmp" "$f"
}
mcow_services() { echo "unbound-mailcow mysql-mailcow redis-mailcow rspamd-mailcow php-fpm-mailcow sogo-mailcow dovecot-mailcow postfix-mailcow nginx-mailcow"; }
mcow_check() {   # für „ghostnode check“: Container, API, Zertifikat, Ports – nie eine Anmeldung mit echten Konten
    mcow_load
    local s run p
    run=$(mcow_dc ps --status running --services 2>/dev/null || true)
    for s in $(mcow_services); do grep -qx "$s" <<<"$run" || fail "Mailcow-Container „$s“ läuft nicht (ghostnode mailcow logs)"; done
    if mcow_api GET get/status/version >/dev/null 2>&1; then ok "Mailcow-API antwortet (127.0.0.1:$MCOW_HTTP_PORT)"; else fail "Mailcow-API antwortet nicht (ghostnode mailcow logs)"; fi
    if mcow_cert_src >/dev/null; then ok "Zertifikat für $MCOW_HOST"; else warn "Mailcow noch ohne gültiges Zertifikat ($MCOW_HOST)"; fi
    if [ "$MCOW_STAGE" = live ]; then
        for p in "${MCOW_LIVE_PORTS[@]}"; do mcow_port_busy "$p" || fail "Mail-Port $p ist nicht offen (Mailcow sollte ihn halten)"; done
        if ss -ltnH 'sport = :25' 2>/dev/null | grep -q '\[::\]\|\*:25'; then fail "Port 25 lauscht auch über IPv6 – mit ENABLE_IPV6=false wäre das ein offenes Relay. Bindungen in $MCOW_DIR/mailcow.conf prüfen (0.0.0.0:25)."; fi
        for s in postfix dovecot; do if is_active "$s"; then warn "$s (alter Stack) läuft trotz Mailcow – ghostnode mailcow status"; fi; done
    else ok "Mailcow läuft parallel (Mail-Ports nur 127.0.0.1) – Umschalten: ghostnode mailcow umschalten"; fi
    return 0
}
mcow_status() {
    if ! mcow_installed; then echo "Mailcow: nicht eingerichtet – ghostnode mailcow install (optional, ersetzt in Stufen den eigenen Mail-Stack; RAM ≥ 6 GB)"; return 0; fi
    mcow_load
    echo "${c_b}Mailcow${c_0}  https://$MCOW_HOST"
    echo "  Version:    ${MCOW_INSTALLED:-?} (fest: $MCOW_VERSION, Commit ${MCOW_COMMIT:0:12})"
    echo "  Stufe:      $([ "$MCOW_STAGE" = live ] && echo "umgeschaltet – Mailcow hält die Ports ${MCOW_LIVE_PORTS[*]} (seit $(date -d "@${MCOW_SWITCHED:-0}" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?'))" || echo 'parallel – Mail-Ports nur 127.0.0.1 (10025/10465/10587/10993/10995/14190); der bisherige Stack nimmt die Mails an')"
    echo "  Anmeldung:  $([ "$MCOW_OIDC" = 1 ] && echo 'mit GhostNode (Rechte mail.webmail / mail.send)' || echo 'noch nicht eingerichtet (braucht das Zertifikat)')"
    echo "  Übernahme:  $([ "${MCOW_IMPORTED:-0}" -gt 0 ] 2>/dev/null && date -d "@$MCOW_IMPORTED" '+alte Mails zuletzt am %d.%m.%Y %H:%M' || echo 'alte Mails noch nicht übernommen (ghostnode mailcow import)')"
    echo "  Zertifikat: $(mcow_cert_src 2>/dev/null || echo 'fehlt (vorläufiges, selbst erzeugtes)')"
    echo "  Backup:     täglich über $CONF_DIR/backup.d/mailcow.sh$([ "$MCOW_VMAIL_BACKUP" = 1 ] && echo ' (mit Postfächern)' || echo ' (ohne Postfächer)')"
    if mcow_site_ok; then mcow_site status 2>/dev/null | sed 's/^/  Webseite:   /' || true; fi
    local run s; run=$(mcow_dc ps --status running --services 2>/dev/null || true)
    for s in $(mcow_services); do printf '  %-20s %s\n' "$s" "$(grep -qx "$s" <<<"$run" && echo läuft || echo aus)"; done
    [ "$MCOW_STAGE" = live ] || echo "  Nächste Schritte: ghostnode mailcow sync → ghostnode mailcow import → ghostnode backup → ghostnode mailcow umschalten"
}

mcow_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    mcow_pins_ok || die "Mailcow ist nicht fest eingetragen (MCOW_VERSION + MCOW_COMMIT oben im Script) – nichts installiert."
    want web || die "Die Webseite läuft nicht auf diesem Server – Mailcow gehört zum Postfach der Webseite."
    mail_domain_ok "$MCOW_DOMAIN" || die "Ungültige Mail-Domain: $MCOW_DOMAIN"
    mcow_host_ok "$MCOW_HOST" || die "Ungültiger Name für Mailcow: $MCOW_HOST (erwartet mail.$MCOW_DOMAIN)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    [ "${HAS_SYSTEMD:-0}" = 1 ] || warn "Ohne systemd (Container?) startet Mailcow nicht automatisch – nur zum Testen."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Mailcow-Abbilder gibt es nur für amd64/arm64." ;; esac
    local mem free p
    mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MCOW_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    [ "${mem:-0}" -ge "$MCOW_MIN_RAM_MB" ] || die "Nur ${mem:-?} MB RAM – Mailcow braucht mindestens 6 GB (mit ClamAV 8 GB). Nichts installiert."
    free=$(df -Pm /var/lib 2>/dev/null | awk 'NR==2{print $4}' || echo 0)
    [ "${free:-0}" -ge 20480 ] || warn "Nur $(( ${free:-0} / 1024 )) GB frei unter /var/lib – für Mailcow (Abbilder + Postfächer) sind ≥ 20 GB empfohlen."
    if ! mcow_installed; then
        for p in "$MCOW_HTTP_PORT" "$MCOW_HTTPS_PORT" 10025 10465 10587 10143 10993 10110 10995 14190; do
            mcow_port_busy "$p" && die "Port $p (für Mailcow, nur 127.0.0.1) ist schon belegt – nichts installiert."
        done
    fi
    return 0
}
mcow_install() {   # einrichten oder (wenn schon da) auf die feste Version bringen – läuft immer in der aktuellen Stufe weiter (nie von selbst umschalten)
    mcow_load
    local fresh=0; mcow_installed || fresh=1
    mcow_preflight
    step "Mailcow $MCOW_VERSION – $MCOW_HOST ($([ "$MCOW_STAGE" = live ] && echo umgeschaltet || echo 'parallel zum bisherigen Mail-Stack'))"
    if [ "$fresh" = 0 ] && [ "${MCOW_INSTALLED:-}" != "$MCOW_VERSION" ] && [ -x "$MCOW_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MCOW_BACKUP_BIN" || brc=$?
        case $brc in
            0) ok "Backup vor dem Mailcow-Update" ;;
            3) warn "Backup gespeichert – nur der Spiegel in die alte MySQL ist fehlgeschlagen. Mailcow-Update läuft weiter." ;;
            *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2
               die "Backup fehlgeschlagen (Code $brc, Grund oben) – Mailcow-Update abgebrochen (nichts verändert)." ;;
        esac
    fi
    mstdn_docker
    command -v git >/dev/null 2>&1 || apt-get install -y -qq git >/dev/null
    mcow_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode mailcow install“ setzt fort)
    mcow_fetch
    mcow_env_write "$MCOW_STAGE"
    mcow_conf_apply "$MCOW_STAGE" || true
    mcow_cert_get
    mcow_certs
    mcow_theme_files "$MCOW_THEME" || true
    mcow_avatar_files "$MCOW_AVATAR" || true   # nach dem Look (der setzt MCOW_THEME_CHANGED zurück)
    if [ "${MCOW_INSTALLED:-}" != "$MCOW_VERSION" ]; then
        mcow_run_log mcow_dc pull -q || die "Mailcow-Abbilder nicht ladbar (ghcr.io erreichbar?) – Protokoll: $MCOW_LOG"
        ok "Abbilder geladen (wie in docker-compose.yml des geprüften Commits festgelegt)"
    fi
    mcow_up || die "Mailcow startet nicht – Protokoll: $MCOW_LOG; ghostnode mailcow logs"
    mcow_api_wait || die "Die Mailcow-API antwortet nicht (erster Start braucht einige Minuten) – später erneut: ghostnode mailcow install"
    mcow_admin_pw || die "Mailcow läuft (nur 127.0.0.1), wird aber erst nach außen freigegeben, wenn das Start-Passwort ersetzt ist."
    MCOW_INSTALLED=$MCOW_VERSION; mcow_save
    mcow_theme_live "$fresh" || true
    ( mcow_nginx ) || true
    if mcow_site_ok && [ -f "$WEB_DIR/tools/inbox-deliver.php" ] && ! pf_mail_on; then   # ohne bisherigen Mailserver: Domain der Adressen in der Webseite setzen
        ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-mail-domain="$MCOW_DOMAIN" >/dev/null 2>&1 ) || warn "Mail-Domain nicht in der Webseite gespeichert."
    fi
    mcow_oidc
    ( mcow_sync ) || true
    ( mcow_dkim_import ) || true
    mcow_backup_hook
    if [ "$MCOW_STAGE" = live ]; then mcow_fw 1; fi
    mcow_state
    mcow_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Mailcow läuft parallel${c_0} – von außen hat sich nichts geändert. Weiter in dieser Reihenfolge:"
        echo "   1. Webseite → Admin → Rollen: Rechte „mail.webmail“/„mail.send“ (Postfach mit Anmeldung) und „mail.admin“ (Admin-Postfach) vergeben."
        echo "   2. ghostnode mailcow sync      Postfächer, Aliasse, Admin-Postfach anlegen (läuft danach alle 5 min von selbst)"
        echo "   3. ghostnode mailcow import    alte Mails übernehmen (wiederholbar, Quelle bleibt)"
        echo "   4. ghostnode backup && ghostnode mailcow umschalten     · zurück jederzeit: ghostnode mailcow zurueck"
        echo "  Zugang zur Mailcow-Verwaltung (Benutzer admin): $MCOW_ADMIN_FILE – dort Zwei-Faktor einrichten. Einzelheiten: server/ROOTSERVER.md → Mailcow"
    fi
}
mcow_remove() {   # Container + nginx + Dienst weg – Postfächer (Docker-Volumes), Schlüssel und Einstellungen bleiben; nur im parallelen Betrieb
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    [ "$MCOW_STAGE" != live ] || die "Mailcow hält gerade die Mail-Ports – zuerst: ghostnode mailcow zurueck"
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        local a; read -r -p "  Mailcow abschalten und entfernen? Postfächer (Docker-Volumes) und Schlüssel bleiben. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Mailcow entfernen"
    if [ -x "$MCOW_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MCOW_BACKUP_BIN" || brc=$?
        if [ "$brc" = 0 ] || [ "$brc" = 3 ]; then ok "Backup vorher ($MCOW_BACKUP_DIR)"; else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi
    fi
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl disable "$MCOW_UNIT" >/dev/null 2>&1 || true; rm -f "$MCOW_UNIT_DIR/$MCOW_UNIT.service"; systemctl daemon-reload; fi
    [ -f "$MCOW_DIR/docker-compose.yml" ] && { mcow_run_log mcow_dc down --remove-orphans || warn "Container nicht sauber gestoppt – docker ps prüfen."; }   # ohne -v: die Volumes (Postfächer, Datenbank) bleiben
    rm -f "$MCOW_NGINX_DIR/sites-enabled/$MCOW_SITE" "$MCOW_NGINX_DIR/sites-available/$MCOW_SITE" "$MCOW_CERT_HOOK" "$CONF_DIR/backup.d/mailcow.sh" "${MCOW_STATE:-/var/lib/ghostnode/mailcow.json}"
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; fi
    if ! { declare -F rcw_on >/dev/null && rcw_on; }; then if declare -F rcw_front >/dev/null; then ( MAIL_HOST=$MCOW_HOST; rcw_front 0 ) || true; fi; fi
    if mcow_site_ok; then mcow_site oidc remove >/dev/null 2>&1 && ok "OIDC-App auf der Webseite entfernt"; fi
    mv -f "$MCOW_ENV" "$MCOW_ENV.entfernt" 2>/dev/null || true   # die Webseite erkennt Mailcow an dieser Datei – ohne sie läuft alles mit dem bisherigen Stack
    chmod 600 "$MCOW_ENV.entfernt" 2>/dev/null || true
    mv -f "$MCOW_CONF" "$MCOW_CONF.entfernt"
    ok "Entfernt. Behalten: Postfächer und Datenbank (Docker-Volumes mailcowdockerized_*), $MCOW_DIR (mailcow.conf), Schlüssel $MCOW_ENV.entfernt, $MCOW_ADMIN_FILE, Zertifikat."
    echo "  Wieder einschalten: mv $MCOW_ENV.entfernt $MCOW_ENV; ghostnode mailcow install   ·   Ganz löschen (von Hand, endgültig): cd $MCOW_DIR && docker compose down -v"
}
# ---- Zusatzdomains (z. B. eine alte Projekt-Domain): Domain + DKIM in Mailcow anlegen, DNS-Einträge ausgeben. Postfächer dort
# verwaltet man in Mailcow selbst – der Abgleich fasst fremde Domains nie an (inc/modules/mailcow.php: mcow_extra_domain).
mcow_domain_dns() {   # mcow_domain_dns DOMAIN SELEKTOR DKIM-TXT → Einträge für die DNS-Verwaltung der Domain
    local d=$1 sel=$2 txt=$3 h; h=${MCOW_HOST:-$(pf_mcow_host)}
    echo "  DNS-Einträge für $d (beim Anbieter der Domain eintragen):"
    echo "    $d.                 MX    10 $h."
    echo "    $d.                 TXT   \"v=spf1 mx -all\"   (alle Mails gehen über $h)"
    echo "    _dmarc.$d.          TXT   \"v=DMARC1; p=quarantine; adkim=s; aspf=s\""
    if [ -n "$txt" ]; then echo "    $sel._domainkey.$d. TXT   \"$txt\""; else echo "    $sel._domainkey.$d. TXT   (Schlüssel: Mailcow-Admin → Konfiguration → ARC/DKIM-Schlüssel)"; fi
    echo "    _imaps._tcp.$d.        SRV 0 1 993 $h.   (optional: Mail-Programme finden den Server selbst)"
    echo "    _submissions._tcp.$d.  SRV 10 1 587 $h.   (optional)"
    echo "    _autodiscover._tcp.$d. SRV 0 1 443 $h.   (optional, Outlook – kein CNAME: das Zertifikat gilt nur für $h)"
    echo "  Langer DKIM-Wert: lehnt das Panel ihn ab, in Stücke von höchstens 255 Zeichen teilen (\"…\" \"…\")."
    mcow_live || echo "  Hinweis: Mailcow läuft noch parallel – Mails für $d kommen erst nach „ghostnode mailcow umschalten“ an (Port 25)."
}
mcow_domain_cmd() {   # ghostnode mailcow domain [list|add DOMAIN]
    mcow_installed || die "Mailcow ist nicht eingerichtet – zuerst: ghostnode mailcow install"
    mcow_load
    mcow_site_ok || die "Braucht die Webseite auf diesem Server (tools/mailcow.php)."
    local what=${1:-list} d=${2:-} out k v sel=dkim txt="" created=0 dk=0
    case "$what" in
        list|liste|"")
            out=$(mcow_site domain list 2>&1) || { printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /'; die "Mailcow-API nicht erreichbar."; }
            echo "  Domains in Mailcow (Domain · Art · Stand · Postfächer):"; printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /' ;;
        add|neu|hinzufuegen|hinzufügen)
            d=$(printf '%s' "$d" | tr 'A-Z' 'a-z')
            mail_domain_ok "$d" || die "Aufruf: ghostnode mailcow domain add DOMAIN (z. B. sylvanclub.eu)"
            step "Zusatzdomain $d in Mailcow"
            out=$(mcow_site domain add "$d" 2>&1) || { printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /'; die "Domain $d nicht angelegt – Details oben."; }
            while IFS='=' read -r k v; do case "$k" in created) created=$v ;; dkim_created) dk=$v ;; selector) [[ "$v" =~ ^[A-Za-z0-9_-]{1,40}$ ]] && sel=$v ;; dkim_txt) txt=$v ;; esac; done <<<"$out"
            if [ "$created" = 1 ]; then ok "Domain $d angelegt"; else ok "Domain $d war schon da"; fi
            [ "$dk" = 1 ] && ok "DKIM-Schlüssel erzeugt (Selektor „$sel“, 2048 Bit)"
            mcow_domain_dns "$d" "$sel" "$txt"
            echo "  Postfächer/Aliasse für $d: https://${MCOW_HOST:-$(pf_mcow_host)}/admin → E-Mail → Konfiguration (alte Mails: dort „Sync-Jobs“ vom alten Anbieter)." ;;
        *) die "Aufruf: ghostnode mailcow domain [list|add DOMAIN]" ;;
    esac
}

cmd_mailcow() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    local sub=${pos[0]:-status}
    [ "$sub" = status ] || [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    case "$sub" in
        status) mcow_status ;;
        install|update)
            if [ "$sub" = update ] && ! mcow_installed; then die "Nicht eingerichtet – zuerst: ghostnode mailcow install"; fi
            mcow_install ;;
        sync|abgleich) mcow_installed || die "Nicht eingerichtet."; mcow_load; mcow_sync || exit 1 ;;
        import|uebernehmen|übernehmen) mcow_installed || die "Nicht eingerichtet."; mcow_load; step "Alte Mails nach Mailcow übernehmen"; ( mcow_sync ) || true; ( mcow_dkim_import ) || true; mcow_import || exit 1 ;;
        umschalten|switch) mcow_switch ;;
        domain|domains|domaene|domäne) mcow_domain_cmd "${pos[1]:-list}" "${pos[2]:-}" ;;   # Zusatzdomains (z. B. alte Projekt-Domain)
        zurueck|zurück|rollback) mcow_back ;;
        remove|entfernen) mcow_remove ;;
        theme|look) mcow_theme_cmd "${pos[1]:-status}" ;;
        avatar|avatare|profilbilder) mcow_avatar_cmd "${pos[1]:-status}" ;;
        logs|log) mcow_installed || die "Nicht eingerichtet."; mcow_load
            mcow_dc logs --no-color --tail 40 nginx-mailcow php-fpm-mailcow postfix-mailcow dovecot-mailcow 2>&1 | cut -c1-300 | sed -E "s/(pass(wor[dt])?|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig" || true
            if [ -f "$MCOW_LOG" ]; then echo "── $MCOW_LOG"; tail -n 30 "$MCOW_LOG"; fi ;;
        *) die "Aufruf: ghostnode mailcow [status|install|update|sync|import|umschalten|domain|zurueck|theme|avatar|logs|remove]" ;;
    esac
}
# <<< gn-mailcow
# >>> gn-zugang (Notzugang: gespeicherte Zugänge aller Dienste anzeigen – Tests: tools/tests/zugang_root_test.sh)
# Nur root, nur im Terminal, nur in einer SSH-Sitzung, und nur wenn der SSH-Server KEINE Passwörter annimmt (nur Schlüssel) –
# dieselbe Prüfung wie „update ohne Signatur“ (ssh_key_only_session). Jede Anzeige landet im Systemprotokoll (ohne Geheimnis).
zug_file_ok() { [ -f "$1" ] && [ -s "$1" ]; }
zug_items() {   # NAME|Beschreibung – nur, was es auf diesem Server gibt
    [ -n "${DB_PASS:-}" ] && [ "${DB_ENGINE:-}" = mariadb ] && echo "webseite-db|Datenbank der Webseite (MariaDB, $DB_NAME)"
    want web 2>/dev/null && echo "webseite|Anmeldung an der Webseite (Notfall: Sperre lösen, Passwort, Zwei-Faktor → ghostnode login)"
    zug_file_ok "${MCOW_ADMIN_FILE:-/nonexistent}" && echo "mailcow|Mailcow-Verwaltung (admin)"
    zug_file_ok "${MSTDN_ADMIN_FILE:-/nonexistent}" && echo "mastodon|Mastodon-Besitzerkonto"
    zug_file_ok "${PEL_ADMIN_FILE:-/nonexistent}" && echo "pelican|Gameserver-Panel (erstes Admin-Konto)"
    { [ -f "${SYL_SECRETS:-/nonexistent}" ] && [ -f "${SYL_CONF:-/nonexistent}" ]; } && echo "sylvan|Sylvan-Club-Forum: Datenbank (für WoltLab)"
    [ -n "${MUMBLE_SUPW:-}" ] && echo "mumble|Mumble-SuperUser"
    [ -n "${FTP_PASS:-}" ] && want ftp 2>/dev/null && echo "ftp|Poster-FTPS"
    command -v mysql >/dev/null && { local u; u=$(zug_dbr_until); echo "datenbank|Datenbank-Root für ${ZUG_DBR_MIN} Minuten (neues Passwort, löscht sich selbst)${u:+ – AKTIV bis $(date -d "@$u" '+%H:%M')}"; }
    zug_file_ok "${CRED:-/nonexistent}" && echo "alle|Übersicht aller erzeugten Zugänge ($CRED)"
    return 0
}
zug_gate() {   # → 0 erlaubt; sonst Grund in ZUG_WHY (nicht per $(…) aufrufen: dort ist stdout kein Terminal)
    ZUG_WHY=""
    [ "$(id -u)" = 0 ] || { ZUG_WHY="nur als root"; return 1; }
    [ -t 0 ] && [ -t 1 ] || { ZUG_WHY="nur direkt im Terminal (nie in Protokolle/Pipes)"; return 1; }
    ssh_key_only_session || { ZUG_WHY="nur in einer SSH-Sitzung, wenn der SSH-Server keine Passwörter annimmt (PasswordAuthentication no, KbdInteractiveAuthentication no) – Prüfen: sshd -T | grep -i authentication; einrichten: ghostnode sshkey"; return 1; }
    return 0
}
zug_show() {   # zug_show NAME
    local n=$1
    case "$n" in
        webseite-db) echo "  Datenbank der Webseite: MariaDB auf localhost, Datenbank $DB_NAME, Benutzer $DB_USER"; echo "  Passwort: $DB_PASS" ;;
        webseite) echo "  Die Webseite speichert keine Passwörter im Klartext. Notfall-Zugang:"; echo "    ghostnode login            (Sperre lösen, neues Passwort, Zwei-Faktor zurücksetzen)" ;;
        mailcow) sed 's/^/  /' "$MCOW_ADMIN_FILE" ;;
        mastodon) sed 's/^/  /' "$MSTDN_ADMIN_FILE" ;;
        pelican) sed 's/^/  /' "$PEL_ADMIN_FILE" ;;
        sylvan) syl_load; echo "  Sylvan Club – Datenbank: localhost, $SYL_DB_NAME, Benutzer $SYL_DB_USER"; echo "  Passwort: $SYL_DB_PASS" ;;
        mumble) echo "  Mumble ($VOICE_HOST:64738) – Benutzer SuperUser"; echo "  Passwort: $MUMBLE_SUPW" ;;
        ftp) echo "  Poster-FTPS: $DOMAIN, Port 21, explizites TLS, Benutzer $FTP_USER"; echo "  Passwort: $FTP_PASS" ;;
        alle) sed 's/^/  /' "$CRED" ;;
        datenbank) zug_dbr_on ;;
        *) return 1 ;;
    esac
}
# ---- Datenbank-Root auf Zeit: eigener MariaDB-Benutzer mit allen Rechten (ohne GRANT OPTION), nur localhost/127.0.0.1,
# Passwort nur einmal im Terminal. Abschalten nach ZUG_DBR_MIN Minuten über einen dauerhaften systemd-Timer (feste Uhrzeit,
# Persistent=true: auch nach einem Neustart), zusätzlich bei jedem „ghostnode update“/„zugang“, wenn die Zeit abgelaufen ist.
ZUG_DBR_USER=${ZUG_DBR_USER:-gn_notroot}
ZUG_DBR_MIN=${ZUG_DBR_MIN:-30}
ZUG_DBR_STATE=${ZUG_DBR_STATE:-/var/lib/ghostnode/db-notroot.until}
ZUG_DBR_UNIT_DIR=${ZUG_DBR_UNIT_DIR:-/etc/systemd/system}
zug_dbr_ok() { command -v mysql >/dev/null && mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1; }
zug_dbr_until() { [ -f "$ZUG_DBR_STATE" ] && sed -n 's/^\([0-9]\{9,11\}\)$/\1/p' "$ZUG_DBR_STATE" | head -1; }
zug_dbr_off() {   # zug_dbr_off [Grund] – Sitzungen beenden, Benutzer löschen, Timer weg (ohne Sperre: Abschalten ist immer erlaubt)
    local id
    if zug_dbr_ok; then
        for id in $(mysql --protocol=socket -uroot -N -e "SELECT ID FROM information_schema.PROCESSLIST WHERE USER='$ZUG_DBR_USER'" 2>/dev/null); do
            [[ "$id" =~ ^[0-9]+$ ]] && mysql --protocol=socket -uroot -e "KILL CONNECTION $id" >/dev/null 2>&1
        done
        mysql --protocol=socket -uroot -e "DROP USER IF EXISTS '$ZUG_DBR_USER'@'localhost', '$ZUG_DBR_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" >/dev/null 2>&1 \
            || { warn "Datenbank-Root „$ZUG_DBR_USER“ ließ sich nicht löschen – von Hand: mysql -e \"DROP USER '$ZUG_DBR_USER'@'localhost', '$ZUG_DBR_USER'@'127.0.0.1'\""; return 1; }
    fi
    rm -f "$ZUG_DBR_STATE"
    if [ -f "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.timer" ]; then
        systemctl disable --now ghostnode-db-notroot-off.timer >/dev/null 2>&1 || true
        rm -f "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.timer" "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.service"
        systemctl daemon-reload >/dev/null 2>&1 || true
    fi
    command -v logger >/dev/null && logger -t ghostnode -p auth.notice "Datenbank-Root „$ZUG_DBR_USER“ abgeschaltet (${1:-von Hand})" 2>/dev/null || true
    ok "Datenbank-Root „$ZUG_DBR_USER“ abgeschaltet (${1:-von Hand}) – Sitzungen beendet"
}
zug_dbr_cleanup() {   # abgelaufen? → abschalten (update, zugang, Timer)
    local u; u=$(zug_dbr_until)
    [ -n "$u" ] && [ "$(date +%s)" -ge "$u" ] && zug_dbr_off "Zeit abgelaufen"
    return 0
}
zug_dbr_on() {   # nur hinter zug_gate aufrufen
    zug_dbr_ok || die "MariaDB als root über den Socket nicht erreichbar."
    local pw until when self
    pw=$(rand 32); [[ "$pw" =~ ^[A-Za-z0-9]{32}$ ]] || die "Zufallspasswort fehlerhaft."
    until=$(( $(date +%s) + ZUG_DBR_MIN * 60 )); when=$(date -u -d "@$until" '+%Y-%m-%d %H:%M:%S UTC')
    self=$(readlink -f "$0" 2>/dev/null || echo /usr/local/sbin/ghostnode)
    # erst den Abschalt-Timer, dann den Benutzer – fehlt der Timer, gibt es keinen Benutzer
    install -d -m 0755 "$ZUG_DBR_UNIT_DIR" "$(dirname "$ZUG_DBR_STATE")"
    printf '%s\n' "[Unit]" "Description=GhostNode: Datenbank-Root auf Zeit abschalten" "[Service]" "Type=oneshot" "ExecStart=$self zugang datenbank aus --zeit" > "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.service"
    printf '%s\n' "[Unit]" "Description=GhostNode: Datenbank-Root auf Zeit abschalten ($when)" "[Timer]" "OnCalendar=$when" "Persistent=true" "AccuracySec=15s" "[Install]" "WantedBy=timers.target" > "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.timer"
    systemctl daemon-reload && systemctl enable --now ghostnode-db-notroot-off.timer >/dev/null 2>&1 || { rm -f "$ZUG_DBR_UNIT_DIR"/ghostnode-db-notroot-off.*; die "Abschalt-Timer ließ sich nicht einrichten – kein Datenbank-Root angelegt."; }
    printf '%s\n' "$until" > "$ZUG_DBR_STATE"; chmod 600 "$ZUG_DBR_STATE"
    mysql --protocol=socket -uroot <<SQL >/dev/null 2>&1 || { zug_dbr_off "Fehler beim Anlegen"; die "Datenbank-Root ließ sich nicht anlegen."; }
DROP USER IF EXISTS '$ZUG_DBR_USER'@'localhost', '$ZUG_DBR_USER'@'127.0.0.1';
CREATE USER '$ZUG_DBR_USER'@'localhost' IDENTIFIED BY '$pw' WITH MAX_USER_CONNECTIONS 5;
CREATE USER '$ZUG_DBR_USER'@'127.0.0.1' IDENTIFIED BY '$pw' WITH MAX_USER_CONNECTIONS 5;
GRANT ALL PRIVILEGES ON *.* TO '$ZUG_DBR_USER'@'localhost';
GRANT ALL PRIVILEGES ON *.* TO '$ZUG_DBR_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    echo "  Datenbank-Root für $ZUG_DBR_MIN Minuten – gilt bis $(date -d "@$until" '+%H:%M') Uhr, danach gelöscht (laufende Sitzungen werden beendet)"
    echo "    Benutzer: $ZUG_DBR_USER   (alle Rechte, nur localhost / 127.0.0.1, höchstens 5 Verbindungen)"
    echo "    Passwort: $pw"
    echo "    Auf dem Server:   mysql -u $ZUG_DBR_USER -p"
    echo "    Vom PC (HeidiSQL/DBeaver): SSH-Tunnel zu diesem Server, Ziel 127.0.0.1:3306"
    echo "    Früher abschalten: ghostnode zugang datenbank aus"
    pw=""
}
cmd_zugang() {   # ghostnode zugang [liste|NAME]
    local n=${ARGS[0]:-liste}
    [ "$n" = zugang ] && n=${ARGS[1]:-liste}
    zug_dbr_cleanup
    if [ "$n" = datenbank ] && { [ "${ARGS[1]:-}" = aus ] || [ "${ARGS[1]:-}" = off ]; }; then   # Abschalten: immer erlaubt (auch vom Timer)
        [ "$(id -u)" = 0 ] || die "nur als root"
        zug_dbr_off "$([[ " ${ARGS[*]} " == *" --zeit "* ]] && echo 'Zeit abgelaufen' || echo 'von Hand')"; return
    fi
    if [ "$n" = liste ] || [ "$n" = list ]; then
        echo "  Notzugang – vorhanden auf diesem Server (anzeigen: ghostnode zugang NAME):"
        zug_items | while IFS='|' read -r a b; do printf '    %-12s %s\n' "$a" "$b"; done
        zug_gate || echo "  Anzeige gesperrt: $ZUG_WHY"
        return 0
    fi
    zug_items | cut -d'|' -f1 | grep -qx -- "$n" || die "Unbekannt oder hier nicht vorhanden: $n (Liste: ghostnode zugang)"
    zug_gate || die "Notzugang gesperrt: $ZUG_WHY"
    command -v logger >/dev/null && logger -t ghostnode -p auth.notice "Notzugang „$n“ angezeigt (root, SSH ${SSH_CONNECTION%% *})" 2>/dev/null || true
    zug_show "$n"
    echo "  (Angezeigt nur hier im Terminal; im Systemprotokoll steht nur, DASS „$n“ angezeigt wurde.)"
}
# <<< gn-zugang
# >>> gn-sylvan (Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain – Tests lösen diesen Block heraus: tools/tests/sylvan_root_test.sh)
# Eigener Benutzer, eigener PHP-FPM-Pool (open_basedir), eigene MariaDB-Datenbank, eigener nginx-Block + Zertifikat, tägliches Backup.
# WoltLab Suite (kommerziell, Lizenz der Besitzerin) wird NICHT mitgeliefert: entweder das Installationspaket hochladen (install.php +
# WCFSetup.tar.gz nach $SYL_DIR) oder ein vorhandenes Forum übernehmen (ghostnode sylvan import). Die nginx-Regeln sind eigene, nach
# WoltLabs Dokumentation zur URL-Umschreibung (manual.woltlab.com, „URL-Umschreibung/nginx“) geschrieben.
# privat.<domain> / hr.<domain> (alte Rückfall-Adressen der Apps, apps/vrc-nexus/backend/servers.js) zeigen auf die Webseite bzw.
# die HypeRate-Weiterleitung dieses Servers.
SYL_CONF=${SYL_CONF:-$CONF_DIR/sylvan.conf}
SYL_SECRETS=${SYL_SECRETS:-$CONF_DIR/sylvan.env}
SYL_DIR=${SYL_DIR:-/var/www/sylvanclub}
SYL_STATE=${SYL_STATE:-/var/lib/ghostnode-sylvan}
SYL_USER=${SYL_USER:-sylvan}
SYL_SOCK=${SYL_SOCK:-/run/php/sylvan.sock}
SYL_PHP_DIR=${SYL_PHP_DIR:-$SYL_STATE/php}   # Container-PHP: Dockerfile, Pool, compose.yml
SYL_RUN_DIR=${SYL_RUN_DIR:-$SYL_STATE/run}   # Container-PHP: Socket (0750 sylvan:www-data)
SYL_SITE=${SYL_SITE:-ghostnode-sylvan.conf}
SYL_NGINX_DIR=${SYL_NGINX_DIR:-/etc/nginx}
SYL_LE_LIVE=${SYL_LE_LIVE:-/etc/letsencrypt/live}
SYL_CONF_VARS=(SYL_DOMAIN SYL_ALIAS SYL_PHPV SYL_PHP_FIX SYL_PHP_MODE SYL_DB_NAME SYL_DB_USER SYL_INSTALLED)

syl_installed() { [ -f "$SYL_CONF" ]; }
syl_load() {
    if [ -f "$SYL_CONF" ]; then . "$SYL_CONF"; fi
    if [ -f "$SYL_SECRETS" ]; then SYL_DB_PASS=$(sed -n "s/^SYL_DB_PASS='\([A-Za-z0-9]*\)'\$/\1/p" "$SYL_SECRETS" | head -1); fi
    SYL_DOMAIN=${SYL_DOMAIN:-sylvanclub.eu}; SYL_ALIAS=${SYL_ALIAS:-1}
    SYL_DB_NAME=${SYL_DB_NAME:-sylvan_wcf}; SYL_DB_USER=${SYL_DB_USER:-sylvan}; SYL_DB_PASS=${SYL_DB_PASS:-}
}
syl_save() {
    install -d -m 0750 "$CONF_DIR"; save_kv "$SYL_CONF" "${SYL_CONF_VARS[@]}"; chmod 640 "$SYL_CONF"
    ( umask 077; printf "# erzeugt von ghostnode-root.sh – Zugang des Forums zur eigenen Datenbank (nur root)\nSYL_DB_PASS='%s'\n" "$SYL_DB_PASS" > "$SYL_SECRETS.tmp" )
    mv "$SYL_SECRETS.tmp" "$SYL_SECRETS"; chmod 600 "$SYL_SECRETS"
}
syl_domain_ok() { mail_domain_ok "${1:-}" && [ "$1" != "${DOMAIN:-}" ] && [[ "$1" != *".${DOMAIN:-none.invalid}" ]]; }
syl_names() {   # alle Namen des Blocks: Domain, www., (Rückfall-Adressen der Apps)
    local n="$SYL_DOMAIN www.$SYL_DOMAIN"
    [ "${SYL_ALIAS:-1}" = 1 ] && n="$n privat.$SYL_DOMAIN hr.$SYL_DOMAIN"
    echo "$n"
}
syl_cert_dir() { echo "$SYL_LE_LIVE/$SYL_DOMAIN"; }
syl_tls() { local c; c=$(syl_cert_dir); [ -s "$c/fullchain.pem" ] && [ -s "$c/privkey.pem" ]; }
syl_cert_has() {   # syl_cert_has NAME – steht der Name im Zertifikat?
    openssl x509 -in "$(syl_cert_dir)/fullchain.pem" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2 | grep -qx "$1"
}
syl_apps() {   # WoltLab-Anwendungen in Unterordnern (forum/, gallery/ …): Ordner mit eigener index.php – nur einfache Namen
    local d n
    [ -d "$SYL_DIR" ] || return 0
    for d in "$SYL_DIR"/*/; do
        n=$(basename "$d")
        [[ "$n" =~ ^[A-Za-z0-9_-]{1,40}$ ]] || continue
        case "$n" in acp|lib|log|tmp|cache|templates|language|attachments|images|icon|style|font|fonts|js|media_files|_data) continue ;; esac
        [ -f "$d/index.php" ] && echo "$n"
    done
    return 0
}

syl_sock() { if [ "${SYL_PHP_MODE:-host}" = docker ]; then echo "$SYL_RUN_DIR/php.sock"; else echo "$SYL_SOCK"; fi; }
syl_user_dirs() {
    id -u "$SYL_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir "$SYL_STATE" --shell /usr/sbin/nologin --user-group "$SYL_USER" \
        || die "Benutzer $SYL_USER ließ sich nicht anlegen."
    install -d -m 0755 -o "$SYL_USER" -g "$SYL_USER" "$SYL_DIR"
    install -d -m 0700 -o "$SYL_USER" -g "$SYL_USER" "$SYL_STATE" "$SYL_STATE/tmp" "$SYL_STATE/sessions"
    chmod 0711 "$SYL_STATE"   # nginx muss bis zum Socket-Ordner (run/) durchgehen dürfen, lesen kann es hier nichts
}
syl_php() {   # PHP-FPM + Erweiterungen, die WoltLab Suite verlangt – vom System, oder (feste Version, die das System nicht hat) als Container
    local v sys; sys=$(php_ver 2>/dev/null || true)
    v=${SYL_PHP_FIX:-}; [ -n "$v" ] || v=$sys   # --php=8.4: feste Version (WoltLab unterstützt nicht jede neue PHP-Version)
    [ -n "$v" ] || { install_quiet php-cli || die "PHP fehlt und ließ sich nicht installieren."; v=$(php_ver); sys=$v; }
    dpkg --compare-versions "$v" ge 8.1 || die "WoltLab Suite braucht PHP ≥ 8.1 (hier: $v)."
    syl_user_dirs
    local cand=""; [ "$v" = "$sys" ] || cand=$(apt-cache policy "php$v-fpm" 2>/dev/null | awk '/Candidate:/{print $2}')
    if [ "$v" != "$sys" ] && { [ -z "$cand" ] || [ "$cand" = "(none)" ]; }; then
        syl_php_docker "$v"; return
    fi
    syl_php_docker_off
    local p=php$v
    install_quiet "$p-fpm" "$p-mysql" "$p-mbstring" "$p-xml" "$p-intl" "$p-curl" "$p-zip" "$p-gd" "$p-gmp" || die "PHP-Pakete für das Forum ($p-fpm, $p-mysql …) ließen sich nicht installieren."
    install_quiet "$p-imagick" >/dev/null 2>&1 || true   # optional (bessere Bildverarbeitung), WoltLab nimmt sonst GD
    local pool=/etc/php/$v/fpm/pool.d/sylvan.conf new
    new=$(SYL_PHP_MODE=host syl_pool_text)
    if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool"; chmod 644 "$pool"
        if is_active "$p-fpm"; then svc reload "$p-fpm" 2>/dev/null || svc restart "$p-fpm"; fi
    fi
    syl_host_pool_off "$v"
    svc enable "$p-fpm"; is_active "$p-fpm" || svc restart "$p-fpm"
    SYL_PHPV=$v; SYL_PHP_MODE=host
    ok "PHP $v: eigener Pool „sylvan“ (Benutzer $SYL_USER, nur $SYL_DIR)"
}
syl_host_pool_off() {   # syl_host_pool_off [AUSSER-VERSION] – Pools „sylvan“ anderer System-PHP-Versionen entfernen
    local f d ver
    for f in /etc/php/*/fpm/pool.d/sylvan.conf; do
        [ -f "$f" ] || continue
        d=${f%/fpm/pool.d/sylvan.conf}; ver=${d##*/}
        [ "$ver" = "${1:-}" ] && continue
        rm -f "$f"; svc reload "php$ver-fpm" 2>/dev/null || true
    done
}
syl_pool_text() {   # Pool „sylvan“; im Container ohne Benutzerwechsel (läuft schon als sylvan), Socket-Ordner schützt der Host (0750 sylvan:www-data)
    printf '%s\n' "; erzeugt von ghostnode-root.sh – Sylvan Club (WoltLab-Forum), eigener Benutzer und Socket" "[sylvan]"
    if [ "${SYL_PHP_MODE:-host}" = docker ]; then printf '%s\n' "listen = $(syl_sock)" "listen.mode = 0666" "clear_env = yes" "catch_workers_output = yes" "decorate_workers_output = no"
    else printf '%s\n' "user = $SYL_USER" "group = $SYL_USER" "listen = $(syl_sock)" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660"; fi
    printf '%s\n' "pm = ondemand" "pm.max_children = 12" "pm.process_idle_timeout = 60s" "pm.max_requests = 500" \
        "php_admin_value[open_basedir] = $SYL_DIR:$SYL_STATE/tmp:$SYL_STATE/sessions:/etc/ssl/certs:/usr/share/zoneinfo:/dev/urandom" \
        "php_admin_value[upload_tmp_dir] = $SYL_STATE/tmp" "php_admin_value[sys_temp_dir] = $SYL_STATE/tmp" "php_admin_value[session.save_path] = $SYL_STATE/sessions" \
        "php_admin_value[upload_max_filesize] = 64M" "php_admin_value[post_max_size] = 70M" "php_admin_value[memory_limit] = 256M" \
        "php_admin_value[max_execution_time] = 120" "php_admin_value[date.timezone] = ${TZ_NAME:-Europe/Berlin}" \
        "php_admin_flag[expose_php] = off" "php_admin_flag[display_errors] = off" "php_admin_value[session.cookie_secure] = 1" \
        "php_admin_value[pdo_mysql.default_socket] = /run/mysqld/mysqld.sock" "php_admin_value[mysqli.default_socket] = /run/mysqld/mysqld.sock"
}

# ---- PHP-Version, die das System nicht hat (z. B. 8.4 auf Ubuntu 26.04): offizielles PHP-Abbild (fest per Prüfsumme) + WoltLabs Erweiterungen.
# Läuft als Benutzer sylvan, ohne Rechte (cap_drop ALL, no-new-privileges), sieht nur Forum-Ordner, Zwischenordner, MariaDB-Socket.
syl_php_base() {   # syl_php_base VERSION → Basis-Abbild (fest) oder Rückgabe 1
    case "$1" in
        8.4) echo "php:8.4-fpm-bookworm@sha256:54ce0ded7582385bf6b522aff920d2eff5ec60da9476d8c52ce6aa69c9c5c7cb" ;;   # 8.4.28 (2026-11)
        *) return 1 ;;
    esac
}
syl_dockerfile_text() {   # syl_dockerfile_text BASIS
    printf '%s\n' "# erzeugt von ghostnode-root.sh – PHP für den Sylvan Club (WoltLab-Erweiterungen); Basis fest per Prüfsumme" "FROM $1" \
        'RUN set -eux; apt-get update; apt-get install -y --no-install-recommends libicu-dev libgmp-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev; \' \
        '    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \' \
        '    docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli intl gmp zip gd exif opcache; \' \
        '    rm -rf /var/lib/apt/lists/* /usr/local/etc/php-fpm.d/*'
}
syl_compose_text() {   # syl_compose_text ABBILD UID GID
    cat <<EOF
# erzeugt von ghostnode-root.sh – PHP $SYL_PHPV für den Sylvan Club (nicht von Hand ändern; neu: ghostnode sylvan install)
services:
  php:
    image: $1
    restart: unless-stopped
    user: "$2:$3"
    command: ["php-fpm", "-F", "-y", "/usr/local/etc/php-fpm.d/00-global.conf"]
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    volumes:
      - $SYL_DIR:$SYL_DIR
      - $SYL_STATE/tmp:$SYL_STATE/tmp
      - $SYL_STATE/sessions:$SYL_STATE/sessions
      - $SYL_RUN_DIR:$SYL_RUN_DIR
      - $SYL_PHP_DIR/fpm.d:/usr/local/etc/php-fpm.d:ro
      - /run/mysqld:/run/mysqld
    logging:
      driver: json-file
      options: {max-size: "10m", max-file: "3"}
EOF
}
syl_dc() { docker compose -p ghostnode-sylvan-php -f "$SYL_PHP_DIR/compose.yml" "$@"; }
syl_php_docker() {   # syl_php_docker VERSION
    local v=$1 base tag h uid gid i
    base=$(syl_php_base "$v") || die "PHP $v gibt es weder vom System noch als Container-Vorlage (möglich: 8.4). Zurück: ghostnode sylvan install --php=auto"
    step "PHP $v als Container (System hat nur $(php_ver 2>/dev/null || echo '?'))"
    command -v docker >/dev/null || { declare -F mstdn_docker >/dev/null && mstdn_docker; }
    command -v docker >/dev/null && docker compose version >/dev/null 2>&1 || die "Docker (mit Compose) fehlt."
    svc enable docker; is_active docker || svc restart docker
    install -d -m 0750 "$SYL_PHP_DIR" "$SYL_PHP_DIR/fpm.d"
    install -d -m 0750 -o "$SYL_USER" -g www-data "$SYL_RUN_DIR"
    syl_dockerfile_text "$base" > "$SYL_PHP_DIR/Dockerfile"
    h=$(sha256sum "$SYL_PHP_DIR/Dockerfile" | cut -c1-12); tag="ghostnode/sylvan-php:$v-$h"
    if ! docker image inspect "$tag" >/dev/null 2>&1; then
        docker build -q -t "$tag" "$SYL_PHP_DIR" >/dev/null 2>"$SYL_PHP_DIR/build.log" || { tail -5 "$SYL_PHP_DIR/build.log" | sed 's/^/    /'; die "PHP-Abbild ließ sich nicht bauen (Protokoll: $SYL_PHP_DIR/build.log)."; }
        ok "Abbild $tag gebaut (Basis $(echo "$base" | cut -d@ -f1), fest per Prüfsumme)"
    fi
    uid=$(id -u "$SYL_USER"); gid=$(id -g "$SYL_USER")
    SYL_PHPV=$v; SYL_PHP_MODE=docker
    printf '%s\n' "; erzeugt von ghostnode-root.sh" "[global]" "error_log = /proc/self/fd/2" "daemonize = no" "include = /usr/local/etc/php-fpm.d/sylvan.conf" > "$SYL_PHP_DIR/fpm.d/00-global.conf"
    syl_pool_text > "$SYL_PHP_DIR/fpm.d/sylvan.conf"
    syl_compose_text "$tag" "$uid" "$gid" > "$SYL_PHP_DIR/compose.yml"
    chmod 0644 "$SYL_PHP_DIR/fpm.d/"*.conf; chmod 0755 "$SYL_PHP_DIR" "$SYL_PHP_DIR/fpm.d"
    syl_dc up -d --remove-orphans >/dev/null 2>&1 || die "PHP-Container startet nicht – Protokoll: docker compose -p ghostnode-sylvan-php logs"
    i=0; while [ $i -lt 30 ] && [ ! -S "$(syl_sock)" ]; do sleep 1; i=$((i + 1)); done
    [ -S "$(syl_sock)" ] || die "PHP-Container läuft, aber kein Socket in $SYL_RUN_DIR – Protokoll: docker compose -p ghostnode-sylvan-php logs"
    syl_host_pool_off
    docker image ls --format '{{.Repository}}:{{.Tag}}' ghostnode/sylvan-php 2>/dev/null | grep -vx "$tag" | xargs -r docker image rm >/dev/null 2>&1 || true   # alte Fassungen
    ok "PHP $(docker run --rm --entrypoint php "$tag" -r 'echo PHP_VERSION;' 2>/dev/null || echo "$v") im Container (Benutzer $SYL_USER, ohne Rechte, nur $SYL_DIR)"
}
syl_php_docker_off() {   # Container stoppen (Wechsel zurück zum System-PHP) – Abbild bleibt für ein schnelles Zurück
    [ -f "$SYL_PHP_DIR/compose.yml" ] || return 0
    command -v docker >/dev/null && syl_dc down >/dev/null 2>&1 || true
    rm -f "$SYL_PHP_DIR/compose.yml"
}

syl_db() {   # eigene Datenbank + Benutzer (nur localhost); Passwort nur Buchstaben/Ziffern, nur in $SYL_SECRETS
    if ! mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1; then
        install_quiet mariadb-server || die "MariaDB fehlt und ließ sich nicht installieren."
        svc enable mariadb; svc restart mariadb
        mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1 || die "MariaDB als root über den Socket nicht erreichbar."
    fi
    [[ "${SYL_DB_PASS:-}" =~ ^[A-Za-z0-9]{24,}$ ]] || SYL_DB_PASS=$(rand 32)
    [[ "$SYL_DB_NAME" =~ ^[a-z0-9_]{1,32}$ ]] && [[ "$SYL_DB_USER" =~ ^[a-z0-9_]{1,32}$ ]] || die "Ungültiger Datenbank-Name/-Benutzer in $SYL_CONF."
    mysql --protocol=socket -uroot <<EOF || die "Datenbank für das Forum ließ sich nicht einrichten."
CREATE DATABASE IF NOT EXISTS \`$SYL_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$SYL_DB_USER'@'localhost' IDENTIFIED BY '$SYL_DB_PASS';
ALTER USER '$SYL_DB_USER'@'localhost' IDENTIFIED BY '$SYL_DB_PASS';
GRANT ALL PRIVILEGES ON \`$SYL_DB_NAME\`.* TO '$SYL_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    MYSQL_PWD=$SYL_DB_PASS mysql --protocol=socket -u"$SYL_DB_USER" -N -e 'SELECT 1' "$SYL_DB_NAME" >/dev/null 2>&1 \
        || die "Anmeldung als „$SYL_DB_USER“ an „$SYL_DB_NAME“ klappt nicht."
    ok "Datenbank „$SYL_DB_NAME“, Benutzer „$SYL_DB_USER“ (nur lokal, Anmeldung geprüft)"
}

syl_cert() {   # ein Zertifikat für alle Namen, die schon auf diesen Server zeigen (Webroot wie bei „certs“); später erweitert
    local n want=() missing=0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $SYL_DOMAIN"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat. Erst: ghostnode certs, dann: ghostnode sylvan install"; return 0; }
    for n in $(syl_names); do
        if dns_ok "$n"; then want+=("$n"); syl_tls && ! syl_cert_has "$n" && missing=1
        else warn "$n zeigt (noch) nicht auf diesen Server ($(public_ip)) – DNS-Eintrag (A/AAAA) setzen, dann: ghostnode sylvan install"; fi
    done
    [ ${#want[@]} -gt 0 ] || return 0
    [[ " ${want[*]} " == *" $SYL_DOMAIN "* ]] || { warn "Ohne $SYL_DOMAIN selbst kein Zertifikat (Name des Zertifikats)."; return 0; }
    if syl_tls && [ "$missing" = 0 ]; then return 0; fi
    command -v certbot >/dev/null || install_quiet certbot || { warn "certbot fehlt."; return 0; }
    install -d -m 0755 /var/www/letsencrypt
    local args=() out; for n in "${want[@]}"; do args+=(-d "$n"); done
    out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$SYL_DOMAIN" "${args[@]}" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $SYL_DOMAIN nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode sylvan install"; return 0; }
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    printf '#!/bin/sh\n# erzeugt von ghostnode-root.sh – nginx nach Verlängerung des Sylvan-Club-Zertifikats neu laden\n[ "$RENEWED_LINEAGE" = "%s" ] || exit 0\n(systemctl try-reload-or-restart nginx || service nginx reload) >/dev/null 2>&1\nexit 0\n' "$(syl_cert_dir)" \
        > /etc/letsencrypt/renewal-hooks/deploy/ghostnode-sylvan.sh
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode-sylvan.sh
    ok "Zertifikat: ${want[*]} (Verlängerung automatisch)"
}

syl_nginx_sec() {   # in Blöcken mit eigenem add_header werden die des Servers nicht geerbt → überall gleich
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy strict-origin-when-cross-origin always;"
}
syl_nginx_tls() {   # syl_nginx_tls NAMEN
    local c; c=$(syl_cert_dir)
    echo "    listen 443 ssl;"; [ -n "${SYL_V6:-}" ] && echo "    listen [::]:443 ssl;"
    echo "    server_name $1;"
    echo "    ssl_certificate $c/fullchain.pem;"; echo "    ssl_certificate_key $c/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
}
syl_nginx_text() {   # syl_nginx_text MIT_TLS(0|1) → nginx-Block (HTTP: ACME + Umleitung; HTTPS: Forum, www → Domain, Rückfall-Adressen)
    local tls=${1:-0} a names; names=$(syl_names)
    SYL_V6=""; [ -s /proc/net/if_inet6 ] && SYL_V6=1
    local hr_up=${HR_UPSTREAM:-127.0.0.1:${HR_PORT:-18091}}; [[ "$hr_up" == *:* ]] || hr_up="127.0.0.1:$hr_up"
    echo "# erzeugt von ghostnode-root.sh – Sylvan Club ($names) (nicht von Hand ändern; neu: ghostnode sylvan install)"
    echo "server {"
    echo "    listen 80;"; [ -n "$SYL_V6" ] && echo "    listen [::]:80;"
    echo "    server_name $names;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Sylvan Club: HTTPS-Zertifikat fehlt noch (ghostnode sylvan install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    if syl_cert_has "www.$SYL_DOMAIN"; then
        echo "server {"; syl_nginx_tls "www.$SYL_DOMAIN"; syl_nginx_sec; echo "    return 301 https://$SYL_DOMAIN\$request_uri;"; echo "}"
    fi
    if [ "${SYL_ALIAS:-1}" = 1 ] && [ -n "${DOMAIN:-}" ] && syl_cert_has "privat.$SYL_DOMAIN"; then   # alte Rückfall-Adresse der Apps → Webseite
        echo "server {"; syl_nginx_tls "privat.$SYL_DOMAIN"
        echo "    client_max_body_size 64m;"
        echo "    location / {"
        echo "        proxy_pass http://127.0.0.1:${BACKEND_PORT:-18080};"
        echo "        proxy_http_version 1.1;"
        echo "        proxy_set_header Host $DOMAIN;"
        echo "        proxy_set_header X-Real-IP \$remote_addr;"
        echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
        echo "        proxy_set_header X-Forwarded-Proto https;"
        echo "        proxy_set_header Connection \"\";"
        echo "        proxy_read_timeout 120s;"
        echo "    }"
        echo "}"
    fi
    if [ "${SYL_ALIAS:-1}" = 1 ] && syl_cert_has "hr.$SYL_DOMAIN"; then   # alte Rückfall-Adresse der HypeRate-Weiterleitung (SSE)
        echo "server {"; syl_nginx_tls "hr.$SYL_DOMAIN"
        echo "    location / {"
        echo "        proxy_pass http://$hr_up;"
        echo "        proxy_http_version 1.1;"
        echo "        proxy_set_header Host ${HR_HOST:-hr.${DOMAIN:-localhost}};"
        echo "        proxy_set_header X-Real-IP \$remote_addr;"
        echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
        echo "        proxy_set_header X-Forwarded-Proto https;"
        echo "        proxy_set_header Connection \"\";"
        echo "        proxy_buffering off;"; echo "        proxy_cache off;"; echo "        proxy_read_timeout 3600s;"; echo "        gzip off;"
        echo "    }"
        echo "}"
    fi
    echo "server {"; syl_nginx_tls "$SYL_DOMAIN"; syl_nginx_sec
    echo "    root $SYL_DIR;"
    echo "    index index.php index.html;"
    echo "    client_max_body_size 70m;"; echo "    client_body_timeout 120s;"
    echo "    access_log /var/log/nginx/ghostnode-sylvan.access.log;"; echo "    error_log /var/log/nginx/ghostnode-sylvan.error.log error;"
    echo "    location ~ /\\.(?!well-known) { deny all; }"
    # interne Ordner/Dateien von WoltLab nie direkt ausliefern (Klassen, Vorlagen, Protokolle, private Anhänge)
    echo "    location ~ ^/(?:[^/]+/)*(?:lib|log|templates|language|attachments|media_files|_data/private)/ { deny all; }"
    echo "    location ~* \\.(?:tpl|sql|log|bak|inc|sh)\$ { deny all; }"
    # PHP nur für Einstiegsdateien im Hauptordner, in Anwendungs-Ordnern und deren acp/ – nie in Upload-/Bild-/Zwischen-Ordnern
    echo "    location ~ ^/(?:[^/]+/)*(?:tmp|cache|_data|images|icon|style|font|fonts|js|media_files|attachments)/.*\\.php\$ { deny all; }"
    echo "    location ~ ^/(?:[A-Za-z0-9_-]+/)?(?:acp/)?[A-Za-z0-9_.-]+\\.php\$ {"
    echo "        try_files \$uri =404;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:$(syl_sock);"
    echo "        fastcgi_read_timeout 300;"
    echo "        fastcgi_buffer_size 32k;"; echo "        fastcgi_buffers 8 32k;"
    echo "    }"
    echo "    location ~ \\.php\$ { return 404; }"
    echo "    location ~* \\.(?:css|js|mjs|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|eot|mp3|mp4|webm)\$ { try_files \$uri =404; expires 30d; add_header Cache-Control \"public\"; access_log off; }"
    # schöne Adressen: alles, was keine Datei ist, an index.php des jeweiligen Ordners (Pfad als Abfrage, wie WoltLabs .htaccess)
    for a in $(syl_apps); do
        echo "    location /$a/ { try_files \$uri \$uri/ @wcf_$a; }"
        echo "    location @wcf_$a { rewrite ^/$a/(.*)\$ /$a/index.php?\$1 last; }"
    done
    echo "    location / { try_files \$uri \$uri/ @wcf; }"
    echo "    location @wcf { rewrite ^/(.*)\$ /index.php?\$1 last; }"
    echo "}"
}
syl_nginx() {   # schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$SYL_NGINX_DIR/sites-available/$SYL_SITE" l="$SYL_NGINX_DIR/sites-enabled/$SYL_SITE" bak='' tls=0
    [ "${FRONT:-nginx}" = nginx ] || die "Das Forum braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    syl_tls && tls=1
    install -d -m 0755 "$SYL_NGINX_DIR/sites-available" "$SYL_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    syl_nginx_text "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $SYL_DOMAIN fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "${1:-}" = leise ]; then :
    elif [ "$tls" = 1 ]; then ok "nginx: https://$SYL_DOMAIN → $SYL_DIR$(a=$(syl_apps | paste -sd, -); [ -n "$a" ] && echo " (Anwendungen: $a)")"
    else warn "nginx: $SYL_DOMAIN noch ohne Zertifikat – DNS prüfen, dann: ghostnode sylvan install"; fi
}

syl_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Datenbank + Forum-Dateien (ohne Zwischenspeicher)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): Sylvan Club (WoltLab-Forum)
if [ -f $SYL_CONF ] && [ -d $SYL_DIR ]; then
    { mysqldump --single-transaction --routines --default-character-set=utf8mb4 $SYL_DB_NAME | gzip > "\$W/sylvan-datenbank.sql.gz"
      tar -czf "\$W/sylvan-forum.tar.gz" -C $SYL_DIR --exclude=./tmp --exclude=./cache --exclude='./*/cache' . ; } \\
        || { echo "Sylvan-Club-Backup fehlgeschlagen" >&2; SYL_BACKUP_FEHLER=1; }
fi
EOF
}
syl_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    syl_backup_hook_text > "$CONF_DIR/backup.d/sylvan.sh"; chmod 640 "$CONF_DIR/backup.d/sylvan.sh"
    if [ -f /usr/local/sbin/ghostnode-backup ] && ! grep -q 'backup.d' /usr/local/sbin/ghostnode-backup; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Forum-Datenbank + Dateien"
}

syl_perms() {   # Dateien gehören dem Forum-Benutzer; Zugangsdaten (config.inc.php) nur für ihn
    chown -R "$SYL_USER:$SYL_USER" "$SYL_DIR" 2>/dev/null || true
    chmod 0755 "$SYL_DIR"
    # als root hochgeladen/entpackt (z. B. 0700/0600) → nginx sieht die Dateien nicht (404), PHP kann sie nicht lesen
    find "$SYL_DIR" -mindepth 1 -type d ! -perm -0755 -exec chmod u+rwx,go+rx,go-w {} + 2>/dev/null || true
    find "$SYL_DIR" -mindepth 1 -type f ! -name config.inc.php ! -perm -0644 -exec chmod u+rw,go+r,go-w {} + 2>/dev/null || true
    local p=$SYL_DIR; while [ "$p" != / ] && [ -n "$p" ]; do p=$(dirname "$p"); [ -d "$p" ] && chmod o+x "$p" 2>/dev/null; done   # Weg zum Ordner für nginx begehbar
    find "$SYL_DIR" -maxdepth 3 -name config.inc.php -type f -exec chmod 0600 {} + 2>/dev/null || true
}
syl_config_files() {   # WoltLab-Konfigurationen mit Datenbank-Zugang (Kern: config.inc.php mit $dbName)
    [ -d "$SYL_DIR" ] || return 0
    find "$SYL_DIR" -maxdepth 3 -name config.inc.php -type f -exec grep -l '^\$dbName *=' {} + 2>/dev/null || true
}
syl_config_rewrite() {   # syl_config_rewrite DATEI – Datenbank-Zugang auf diesen Server umstellen (Passwort nur Buchstaben/Ziffern → sed-sicher)
    local f=$1
    [[ "$SYL_DB_PASS" =~ ^[A-Za-z0-9]+$ ]] || die "Ungültiges Datenbank-Passwort (intern)."
    sed -i -E "s/^\\\$dbHost *=.*/\$dbHost = 'localhost';/; s/^\\\$dbPort *=.*/\$dbPort = 0;/; s/^\\\$dbUser *=.*/\$dbUser = '$SYL_DB_USER';/; s/^\\\$dbPassword *=.*/\$dbPassword = '$SYL_DB_PASS';/; s/^\\\$dbName *=.*/\$dbName = '$SYL_DB_NAME';/" "$f"
}
syl_import() {   # ghostnode sylvan import --dateien=ARCHIV(.tar.gz|.tgz|.tar|.zip) --datenbank=DUMP(.sql|.sql.gz) [--ueberschreiben]
    local files="" dump="" force=0 a
    for a in "${ARGS[@]}"; do case "$a" in --dateien=*) files=${a#*=} ;; --datenbank=*) dump=${a#*=} ;; --ueberschreiben|--überschreiben) force=1 ;; esac; done
    [ -n "$files$dump" ] || die "Aufruf: ghostnode sylvan import --dateien=/root/forum.tar.gz --datenbank=/root/forum.sql.gz [--ueberschreiben]"
    syl_installed || die "Zuerst: ghostnode sylvan install"
    syl_load
    [ -z "$files" ] || [ -f "$files" ] || die "Datei nicht gefunden: $files"
    [ -z "$dump" ] || [ -f "$dump" ] || die "Datei nicht gefunden: $dump"
    if [ -n "$files" ] && [ -n "$(ls -A "$SYL_DIR" 2>/dev/null)" ] && [ "$force" != 1 ]; then
        die "$SYL_DIR ist nicht leer – mit --ueberschreiben ersetzen (vorher wird gesichert)."
    fi
    step "Sylvan Club: altes Forum übernehmen"
    local bk; bk=/var/backups/ghostnode/sylvan-vor-import-$(date +%Y%m%d-%H%M%S); install -d -m 0700 "$bk"
    ( W=$bk; . "$CONF_DIR/backup.d/sylvan.sh" ) 2>/dev/null || true
    ok "Sicherung des bisherigen Stands: $bk"
    if [ -n "$files" ]; then
        local stage="$SYL_STATE/import" top
        rm -rf "$stage"; install -d -m 0700 -o "$SYL_USER" -g "$SYL_USER" "$stage"
        case "$files" in
            *.zip) command -v unzip >/dev/null || install_quiet unzip || die "unzip fehlt."
                   runuser -u "$SYL_USER" -- unzip -q "$files" -d "$stage" || die "Archiv ließ sich nicht entpacken." ;;
            *) runuser -u "$SYL_USER" -- tar -xf "$files" -C "$stage" --no-same-owner --no-same-permissions || die "Archiv ließ sich nicht entpacken." ;;
        esac
        find "$stage" -type l -delete 2>/dev/null || true   # keine Verweise aus dem Archiv (WoltLab braucht keine; nginx würde ihnen folgen)
        # Hauptordner = der flachste Ordner mit index.php UND config.inc.php (z. B. httpdocs/ aus Plesk)
        top=$(find "$stage" -maxdepth 4 -name config.inc.php -type f -printf '%d %h\n' 2>/dev/null | sort -n | while read -r _ d; do [ -f "$d/index.php" ] && { echo "$d"; break; }; done)
        [ -n "$top" ] || { rm -rf "$stage"; die "Im Archiv kein WoltLab-Forum gefunden (index.php + config.inc.php)."; }
        find "$SYL_DIR" -mindepth 1 -maxdepth 1 -exec rm -rf {} + 2>/dev/null || true
        cp -a "$top/." "$SYL_DIR/" || die "Dateien ließen sich nicht kopieren."
        rm -rf "$stage"
        ok "Dateien übernommen ($(du -sh "$SYL_DIR" 2>/dev/null | cut -f1))"
    fi
    if [ -n "$dump" ]; then
        local cat=cat; case "$dump" in *.gz) cat="gzip -dc" ;; esac
        # USE/CREATE DATABASE aus fremden Dumps entfernen – sonst landet alles in einer anderen Datenbank
        if $cat "$dump" | sed -E '/^(USE|CREATE DATABASE|DROP DATABASE)[[:space:]]/Id' | mysql --protocol=socket -uroot --default-character-set=utf8mb4 "$SYL_DB_NAME"; then
            ok "Datenbank übernommen ($(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$SYL_DB_NAME'" 2>/dev/null) Tabellen)"
        else die "Import der Datenbank fehlgeschlagen – der vorige Stand liegt in $bk."; fi
    fi
    local f n=0
    while read -r f; do [ -n "$f" ] || continue; syl_config_rewrite "$f"; n=$((n + 1)); done < <(syl_config_files)
    [ "$n" -gt 0 ] && ok "Datenbank-Zugang in $n config.inc.php auf diesen Server umgestellt" || warn "Keine config.inc.php mit \$dbName gefunden – Zugang von Hand eintragen (ghostnode sylvan zugang)."
    find "$SYL_DIR" -maxdepth 3 -path '*/cache/*' -type f -name '*.php' -delete 2>/dev/null || true   # Zwischenspeicher vom alten Server
    syl_perms
    syl_nginx
    echo "  Fertig. Prüfen: https://$SYL_DOMAIN – zeigt es noch auf die alte Adresse, im ACP unter Anwendungen die Domain anpassen."
}

syl_zugang() {   # Datenbank-Zugang für den WoltLab-Installer anzeigen – nur im Terminal (nie in Protokolle)
    syl_installed || die "Zuerst: ghostnode sylvan install"
    zug_gate || die "Notzugang gesperrt: $ZUG_WHY"
    syl_load
    echo "  Für den WoltLab-Installer (https://$SYL_DOMAIN/install.php):"
    echo "    Datenbank-Server: localhost"
    echo "    Datenbank:        $SYL_DB_NAME"
    echo "    Benutzer:         $SYL_DB_USER"
    echo "    Passwort:         $SYL_DB_PASS"
}
syl_status() {
    if ! syl_installed; then echo "  Sylvan Club: nicht eingerichtet (ghostnode sylvan install [--domain=sylvanclub.eu])"; return 0; fi
    syl_load
    local n st
    echo "  Sylvan Club (WoltLab-Forum) – $SYL_DOMAIN"
    echo "    Ordner:     $SYL_DIR ($(if [ -f "$SYL_DIR/index.php" ]; then echo 'Forum vorhanden'; elif [ -f "$SYL_DIR/install.php" ]; then echo 'Installer bereit'; else echo 'leer – Paket hochladen oder ghostnode sylvan import'; fi))"
    if [ "${SYL_PHP_MODE:-host}" = docker ]; then
        echo "    PHP:        ${SYL_PHPV:-?} im Container ($(syl_dc ps --status running -q 2>/dev/null | grep -q . && echo läuft || echo 'läuft nicht'); Socket $(syl_sock))"
    else echo "    PHP:        ${SYL_PHPV:-?} (Pool sylvan, $(is_active "php${SYL_PHPV:-x}-fpm" && echo läuft || echo 'läuft nicht'))"; fi
    echo "    Datenbank:  $SYL_DB_NAME (Benutzer $SYL_DB_USER)"
    for n in $(syl_names); do
        if syl_tls && syl_cert_has "$n"; then st="HTTPS"; elif dns_ok "$n"; then st="DNS ok, noch ohne Zertifikat"; else st="DNS zeigt noch nicht hierher"; fi
        echo "    $n: $st"
    done
    echo "    Backup:     täglich ($CONF_DIR/backup.d/sylvan.sh)"
}
syl_install() {
    step "Sylvan Club (WoltLab-Forum)"
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: ghostnode install"
    syl_load
    local a; for a in "${ARGS[@]}"; do case "$a" in --domain=*) SYL_DOMAIN=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z') ;; --ohne-rueckfall) SYL_ALIAS=0 ;; --mit-rueckfall) SYL_ALIAS=1 ;;
        --php=*) SYL_PHP_FIX=${a#*=}; [ "$SYL_PHP_FIX" = auto ] && SYL_PHP_FIX=""; [ -z "$SYL_PHP_FIX" ] || [[ "$SYL_PHP_FIX" =~ ^8\.[0-9]$ ]] || die "--php=8.x oder --php=auto" ;; esac; done
    syl_domain_ok "$SYL_DOMAIN" || die "Ungültige Domain „$SYL_DOMAIN“ (nicht die GhostNode-Domain selbst)."
    syl_php
    syl_db
    SYL_INSTALLED=$(date +%Y-%m-%d)
    syl_save
    syl_nginx leise  # erst HTTP (ACME), dann Zertifikat, dann HTTPS
    syl_cert
    syl_nginx
    syl_perms
    syl_backup_hook
    if [ ! -f "$SYL_DIR/index.php" ] && [ ! -f "$SYL_DIR/install.php" ]; then
        echo "  Nächster Schritt – eins von beiden:"
        echo "    • Neues Forum: install.php + WCFSetup.tar.gz (WoltLab-Paket) nach $SYL_DIR hochladen (Besitzer $SYL_USER), dann"
        echo "      https://$SYL_DOMAIN/install.php öffnen – Datenbank-Zugang: ghostnode sylvan zugang"
        echo "    • Altes Forum übernehmen: ghostnode sylvan import --dateien=/root/forum.tar.gz --datenbank=/root/forum.sql.gz"
    fi
    echo "  GhostNode-Pakete fürs Forum (Marktplatz → ⭐ Start → WoltLab Suite, im ACP: Pakete → Paket hochladen):"
    echo "    GhostNode-WoltLab-VRC-Nexus.tar (VRChat-BBCodes, Profilfeld, Online-Box, GhostNode-Konto) · GhostNode-WoltLab-Style-SylvanClub.tar"
    return 0
}
syl_remove() {   # Block, Pool und Hooks weg – Dateien, Datenbank und Zugang bleiben (Daten nie stillschweigend löschen)
    syl_installed || { ok "Nicht eingerichtet."; return 0; }
    syl_load
    rm -f "$SYL_NGINX_DIR/sites-enabled/$SYL_SITE" "$SYL_NGINX_DIR/sites-available/$SYL_SITE" /etc/letsencrypt/renewal-hooks/deploy/ghostnode-sylvan.sh "$CONF_DIR/backup.d/sylvan.sh"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    syl_host_pool_off; syl_php_docker_off
    mv "$SYL_CONF" "$SYL_CONF.entfernt-$(date +%Y%m%d)"
    ok "Sylvan Club abgeschaltet. Erhalten: $SYL_DIR, Datenbank $SYL_DB_NAME, $SYL_SECRETS (erneut einschalten: ghostnode sylvan install)"
}
cmd_sylvan() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) syl_status ;;
        install|update) syl_install ;;
        import|uebernehmen|übernehmen) syl_import ;;
        zugang) syl_zugang ;;
        remove|entfernen|aus) syl_remove ;;
        *) die "Aufruf: ghostnode sylvan [status|install [--domain=…] [--ohne-rueckfall] [--php=8.4|auto]|import --dateien=… --datenbank=…|zugang|remove]" ;;
    esac
}
# <<< gn-sylvan
# >>> gn-instagram (9.6: optionale Instagram-Brücke aus dem privaten Repo – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/instagram_root_test.sh)
# Zugriff nur über einen Deploy-Key (nur Lesen) für dieses eine Repo; GitHubs Host-Schlüssel sind fest eingetragen (kein „trust on first use“).
# Updates nach derselben Regel wie die Webseite (gn_git_update: nur Fast-Forward, mit Schlüsseln in update-signers nur signierte Versionen).
# Installiert wird nach $WEB_DIR/ext/instagram (root-eigen, für den Web-Benutzer nur lesbar); „aus“ entfernt nur diesen Ordner –
# Daten (Tabellen ig_*), Zugang (instagram.env) und Deploy-Key bleiben.
IG_REPO=${IG_REPO:-git@github.com:ghostnode-labs/instagramm-bridge.git}
IG_DEPLOY_DIR=${IG_DEPLOY_DIR:-$CONF_DIR/deploy}
IG_DEPLOY_KEY=${IG_DEPLOY_KEY:-$IG_DEPLOY_DIR/instagramm-bridge}
IG_KNOWN_HOSTS=${IG_KNOWN_HOSTS:-$IG_DEPLOY_DIR/github_known_hosts}
IG_SRC=${IG_SRC:-/opt/ghostnode/src/instagramm-bridge}
IG_ENV_FILE=${IG_ENV_FILE:-$CONF_DIR/instagram.env}
IG_CRON_FILE=${IG_CRON_FILE:-/etc/cron.d/ghostnode-instagram}
IG_ENV_VARS=(IG_API_HOST IG_USER_ID IG_TOKEN IG_TOKEN_KIND IG_TOKEN_EXPIRES IG_TOKEN_UPDATED IG_APP_ID IG_APP_SECRET)
# GitHubs veröffentlichte SSH-Host-Schlüssel (docs.github.com → „GitHub's SSH key fingerprints“, Stand 2026-11-30), Fingerabdrücke:
#   Ed25519 SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU · ECDSA SHA256:p2QAMXNIC1TJYWeIOttrVc98/R1BUFWu3/LiyKgUfQM · RSA SHA256:uNiVztksCsDhcc0u9e8BujQXVUpKZIDTMczCvj3tD2s
# Wechselt GitHub die Schlüssel, hier nach der Doku neu eintragen – bis dahin lehnt ssh ab (StrictHostKeyChecking=yes), nichts wird blind übernommen.
IG_GITHUB_HOSTKEYS=(
    "github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl"
    "github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/++Tpockg="
    "github.com ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQCj7ndNxQowgcQnjshcLrqPEiiphnt+VTTvDP6mHBL9j1aNUkY4Ue1gvwnGLVlOhGeYrnZaMgRK6+PKCUXaDbC7qtbW8gIkhL7aGCsOr/C56SJMy/BCZfxd1nWzAOxSDPgVsmerOBYfNqltV9/hWCqBywINIR+5dIg6JTJ72pcEpEjcYgXkE2YEFXV1JHnsKgbLWNlhScqb2UmyRkQyytRLtL+38TGxkxCflmO+5Z8CSSNY7GidjMIZ7Q4zMjA2n1nGrlTDkzwDCsw+wqFPGQA179cnfGWOWRVruj16z6XyvxvjJwbz0wQZ75XK5tKSb7FNyeIEs4TT4jk+S4dhPeAUC5y+bDYirYgM4GC7uEnztnZyaVWQ7B381AK4Qdrwt51ZqExKbQpTUNn+EjqoTwvqNj4kqx5QUCI0ThS/YkOxJCXmPUWZbhjpCg56i+2aB6CmK2JGhn57K5mj0MNdBXA4/WnwH6XoPWJzK5Nyu2zB3nAZp+S5hpQs+p1vN1/wsjk="
)
ig_web_dir() { echo "$WEB_DIR/ext/instagram"; }
ig_known_hosts_write() {   # feste known_hosts-Datei nur mit GitHubs Schlüsseln (ohne Platzhalter → sonst verweigern)
    local k
    for k in "${IG_GITHUB_HOSTKEYS[@]}"; do [[ "$k" =~ ^github\.com\ (ssh-ed25519|ecdsa-sha2-nistp256|ssh-rsa)\ AAAA[A-Za-z0-9+/=]{40,}$ ]] || { warn "GitHub-Host-Schlüssel fehlen/ungültig – Abruf verweigert."; return 1; }; done
    install -d -m 0700 "$IG_DEPLOY_DIR"
    printf '%s\n' "${IG_GITHUB_HOSTKEYS[@]}" > "$IG_KNOWN_HOSTS.tmp" && chmod 644 "$IG_KNOWN_HOSTS.tmp" && mv -f "$IG_KNOWN_HOSTS.tmp" "$IG_KNOWN_HOSTS"
}
ig_ssh_cmd() {   # Befehl für GIT_SSH_COMMAND: nur dieser Schlüssel, nur die festen Host-Schlüssel, nie nachfragen
    printf 'ssh -i %q -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=%q -o GlobalKnownHostsFile=/dev/null -o BatchMode=yes' "$IG_DEPLOY_KEY" "$IG_KNOWN_HOSTS"
}
ig_key() {   # „schluessel“: Deploy-Key anlegen (falls fehlend), nur den ÖFFENTLICHEN Schlüssel zeigen
    install -d -m 0700 "$IG_DEPLOY_DIR"; chown root:root "$IG_DEPLOY_DIR" 2>/dev/null || true
    if [ ! -s "$IG_DEPLOY_KEY" ]; then
        command -v ssh-keygen >/dev/null || install_quiet openssh-client || die "ssh-keygen fehlt (Paket openssh-client)."
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-deploy-instagramm-bridge@$(hostname -s 2>/dev/null || echo server)" -f "$IG_DEPLOY_KEY" </dev/null >/dev/null 2>&1 ) || die "Deploy-Key ließ sich nicht anlegen."
        ok "Deploy-Key angelegt: $IG_DEPLOY_KEY (nur root)"
    fi
    chown root:root "$IG_DEPLOY_KEY" "$IG_DEPLOY_KEY.pub" 2>/dev/null || true
    chmod 600 "$IG_DEPLOY_KEY"; chmod 644 "$IG_DEPLOY_KEY.pub"
    ig_known_hosts_write || return 1
    echo
    echo "  Öffentlicher Schlüssel (nur diesen bei GitHub eintragen):"
    echo
    echo "  $(cat "$IG_DEPLOY_KEY.pub")"
    echo
    echo "  GitHub → Repo ghostnode-labs/instagramm-bridge → Settings → Deploy keys → Add deploy key"
    echo "  Titel z. B. „GhostNode-Server“, „Allow write access“ NICHT ankreuzen (nur Lesen). Danach: ghostnode instagram update"
}
ig_configured() { [ -s "$IG_DEPLOY_KEY" ] && [ -d "$IG_SRC/.git" ]; }
ig_fetch() {   # Quelle holen/aktualisieren → 0 ok, 1 Fehler, 2 keine freigegebene (signierte) Version; Text in GN_GIT_INFO
    local mode='' rc=0
    [ -s "$IG_DEPLOY_KEY" ] || { GN_GIT_INFO="kein Deploy-Key – zuerst: ghostnode instagram schluessel"; return 1; }
    ig_known_hosts_write || { GN_GIT_INFO="GitHub-Host-Schlüssel fehlen"; return 1; }
    if [ ! -d "$IG_SRC/.git" ]; then   # erste Installation: leeres Repo + origin, dann dieselbe Prüfung wie bei jedem Update
        install -d -m 0755 "$IG_SRC"
        git -c init.defaultBranch=main init -q "$IG_SRC" && git_v "$IG_SRC" remote add origin "$IG_REPO" || { GN_GIT_INFO="git init fehlgeschlagen"; return 1; }
        mode=--hard
    fi
    GIT_SSH_COMMAND="$(ig_ssh_cmd)" gn_git_update "$IG_SRC" $mode || rc=$?
    return $rc
}
ig_install_web() {   # Stand aus der Quelle (nur eingecheckte Dateien, ohne Tests) nach $WEB_DIR/ext/instagram – root-eigen, nur lesbar
    local dst new
    dst=$(ig_web_dir); new="$WEB_DIR/ext/.instagram.new"
    [ -n "$WEB_DIR" ] && [ -d "$WEB_DIR" ] || { warn "Webseiten-Ordner fehlt."; return 1; }
    git_v "$IG_SRC" cat-file -e HEAD:module.php 2>/dev/null || { warn "Instagram-Modul: module.php fehlt im Repo."; return 1; }
    install -d -m 0755 "$WEB_DIR/ext"; chown root:root "$WEB_DIR/ext" 2>/dev/null || true
    printf 'Require all denied\n' > "$WEB_DIR/ext/.htaccess"; chmod 644 "$WEB_DIR/ext/.htaccess"
    rm -rf "$new"; install -d -m 0755 "$new"
    git_v "$IG_SRC" archive --format=tar HEAD | tar -x -C "$new" || { rm -rf "$new"; warn "Instagram-Modul: Entpacken fehlgeschlagen."; return 1; }
    rm -rf "${new:?}/tests" "$new/.gitignore" "$new/CLAUDE.md"
    chown -R root:root "$new" 2>/dev/null || true
    find "$new" -type d -exec chmod 755 {} +; find "$new" -type f -exec chmod 644 {} +
    rm -rf "$dst.old"; [ -d "$dst" ] && mv "$dst" "$dst.old"
    mv "$new" "$dst" && rm -rf "$dst.old"
}
ig_cron_write() {   # Token täglich erneuern (als root; liest/schreibt nur $IG_ENV_FILE; Ausgabe ohne Token, über ghostnode-run protokolliert)
    local dst; dst=$(ig_web_dir)
    cat > "$IG_CRON_FILE.tmp" <<EOF
# GhostNode – Instagram-Brücke: langlebiges Token erneuern (erzeugt von ghostnode-root.sh, „ghostnode instagram aus“ entfernt es)
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
23 5 * * * root [ -f $dst/bin/refresh-token.php ] && [ -f $IG_ENV_FILE ] && ghostnode-run instagram-token php $dst/bin/refresh-token.php --env=$IG_ENV_FILE
EOF
    chmod 644 "$IG_CRON_FILE.tmp"; mv -f "$IG_CRON_FILE.tmp" "$IG_CRON_FILE"
}
ig_update() {   # „update“ (auch aus „ghostnode update“): holen, prüfen, einspielen, Cron
    local rc=0
    step "Instagram-Modul"
    ig_fetch || rc=$?
    case $rc in
        0) ok "Quelle: $GN_GIT_INFO" ;;
        2) warn "Instagram-Modul bleibt: $GN_GIT_INFO"; [ -f "$(ig_web_dir)/module.php" ] || return 2 ;;
        *) warn "Instagram-Modul: $GN_GIT_INFO"; return 1 ;;
    esac
    git_v "$IG_SRC" rev-parse -q --verify HEAD >/dev/null 2>&1 || { warn "Instagram-Modul: noch kein freigegebener Stand."; return 2; }
    ig_install_web || return 1
    ig_cron_write
    ok "Instagram-Modul eingespielt: $(ig_web_dir) ($(git_v "$IG_SRC" log -1 --format='%h %cs' 2>/dev/null))"
    [ -f "$IG_ENV_FILE" ] || echo "  Zugang fehlt noch: ghostnode instagram zugang"
    return 0
}
ig_zugang() {   # Zugang eintragen (Eingaben unsichtbar, nie auf dem Bildschirm oder in der Prozessliste) → $IG_ENV_FILE 0640 root:$APP_USER
    local v nv lbl st days
    [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
    for v in "${IG_ENV_VARS[@]}"; do printf -v "$v" '%s' ""; done
    [ -f "$IG_ENV_FILE" ] && . "$IG_ENV_FILE"
    echo "Instagram Graph API (Meta-App, Business-/Creator-Konto) – Enter = Wert behalten. Anleitung: docs/plan-9.6.md"
    for v in IG_API_HOST IG_USER_ID IG_TOKEN_KIND IG_APP_ID IG_APP_SECRET IG_TOKEN; do
        case $v in
            IG_API_HOST) lbl="Anmeldung: graph.facebook.com (Facebook Login, Seite) oder graph.instagram.com (Instagram Login)";;
            IG_USER_ID) lbl="Instagram-Konto-ID (Zahl, z. B. 1784…)";;
            IG_TOKEN_KIND) lbl="Art des Tokens: page (Seiten-Token), user oder instagram";;
            IG_APP_ID) lbl="Meta-App-ID";;
            IG_APP_SECRET) lbl="Meta-App-Geheimnis";;
            IG_TOKEN) lbl="langlebiges Token";;
        esac
        [ -n "${!v:-}" ] && st="gesetzt" || st="leer"
        if [ "$v" = IG_APP_SECRET ] || [ "$v" = IG_TOKEN ]; then read -r -s -p "  $lbl ($st, unsichtbar): " nv; echo; else read -r -p "  $lbl ($st${!v:+: ${!v}}): " nv; fi
        nv=$(printf '%s' "$nv" | tr -d '[:space:]')
        [ -n "$nv" ] || continue
        [ "$v" = IG_TOKEN ] && { IG_TOKEN_UPDATED=$(date +%s); read -r -p "  Token gültig für wie viele Tage? (0 = läuft nicht ab, Seiten-Token) [60]: " days; days=${days:-60}; [[ "$days" =~ ^[0-9]{1,4}$ ]] || days=60
            if [ "$days" = 0 ]; then IG_TOKEN_EXPIRES=0; else IG_TOKEN_EXPIRES=$(( $(date +%s) + days * 86400 )); fi; }
        printf -v "$v" '%s' "$nv"
    done
    case "${IG_API_HOST:-}" in graph.instagram.com) IG_TOKEN_KIND=${IG_TOKEN_KIND:-instagram} ;; *) IG_API_HOST=graph.facebook.com; IG_TOKEN_KIND=${IG_TOKEN_KIND:-page} ;; esac
    [[ "${IG_USER_ID:-}" =~ ^[0-9]{5,30}$ ]] || warn "Die Konto-ID ist eine lange Zahl – bitte prüfen."
    [ "${#IG_TOKEN}" -ge 20 ] || warn "Kein (gültiges) Token eingetragen."
    install -d -m 0750 "$CONF_DIR"
    save_kv "$IG_ENV_FILE" "${IG_ENV_VARS[@]}"; chown root:"$APP_USER" "$IG_ENV_FILE" 2>/dev/null || true; chmod 640 "$IG_ENV_FILE"
    ok "Gespeichert: $IG_ENV_FILE (0640, root:$APP_USER) – im Admin steht nur „Token gültig bis …“."
}
ig_status() {
    local dst env_mode exp
    dst=$(ig_web_dir)
    step "Instagram-Modul"
    if [ -s "$IG_DEPLOY_KEY" ]; then ok "Deploy-Key: $IG_DEPLOY_KEY ($(stat -c %a "$IG_DEPLOY_KEY"), $(ssh-keygen -lf "$IG_DEPLOY_KEY.pub" 2>/dev/null | awk '{print $2}'))"; else warn "Kein Deploy-Key – ghostnode instagram schluessel"; fi
    [ -s "$IG_KNOWN_HOSTS" ] && ok "GitHub-Host-Schlüssel fest eingetragen ($IG_KNOWN_HOSTS)" || warn "known_hosts fehlt (wird beim nächsten update geschrieben)"
    if git_v "$IG_SRC" rev-parse -q --verify HEAD >/dev/null 2>&1; then ok "Quelle: $IG_SRC ($(git_v "$IG_SRC" log -1 --format='%h %cs %s' | cut -c1-80))"; else warn "Quelle noch nicht geholt – ghostnode instagram update"; fi
    if [ -f "$dst/module.php" ]; then ok "Eingespielt: $dst (Version $(sed -n "s/^const IG_MODULE_VERSION = '\([^']*\)';/\1/p" "$dst/module.php"))"; else warn "Nicht eingespielt (Admin zeigt „Modul nicht installiert“)"; fi
    if [ -f "$IG_ENV_FILE" ]; then
        env_mode=$(stat -c '%a %U:%G' "$IG_ENV_FILE"); exp=$(sed -n "s/^IG_TOKEN_EXPIRES='\([0-9]*\)'$/\1/p" "$IG_ENV_FILE")
        ok "Zugang: $IG_ENV_FILE ($env_mode) · Token $( [ "${exp:-0}" -gt 0 ] 2>/dev/null && echo "gültig bis $(date -d "@$exp" +%F)" || echo "ohne Ablauf/unbekannt")"
    else warn "Zugang fehlt – ghostnode instagram zugang"; fi
    [ -f "$IG_CRON_FILE" ] && ok "Token-Erneuerung: täglich ($IG_CRON_FILE)" || warn "Token-Erneuerung nicht geplant"
}
ig_off() {   # „aus“: nur den Modul-Ordner der Webseite + Cron entfernen; Daten, Zugang, Quelle und Deploy-Key bleiben
    local dst; dst=$(ig_web_dir)
    [ -n "$WEB_DIR" ] && [ "$dst" = "$WEB_DIR/ext/instagram" ] || die "Webseiten-Ordner unklar – nichts gelöscht."
    rm -rf "${dst:?}" "$dst.old" "$WEB_DIR/ext/.instagram.new"; rm -f "$IG_CRON_FILE"
    ok "Instagram-Modul aus der Webseite entfernt (Admin zeigt „Modul nicht installiert“). Daten, Zugang ($IG_ENV_FILE) und Deploy-Key bleiben – wieder an: ghostnode instagram update"
}
cmd_instagram() {   # ghostnode instagram [status|schluessel|update|zugang|aus]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) ig_status ;;
        schluessel|schlüssel|key) ig_key ;;
        update) ig_update || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        zugang|token) ig_zugang ;;
        aus|off|remove) ig_off ;;
        *) die "Aufruf: ghostnode instagram [status|schluessel|update|zugang|aus]" ;;
    esac
}
# <<< gn-instagram
# >>> gn-fdroid (9.6: eigene F-Droid-Paketquelle https://<domain>/fdroid/repo – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/fdroid_root_test.sh)
# Werkzeug: fdroidserver aus den Debian/Ubuntu-Paketen (AGPL-3.0-or-later, eigenständiges Programm; das Script ruft nur „fdroid update“ auf).
# Signiert wird NUR auf diesem Server: Schlüsselbund /etc/ghostnode/fdroid/keystore.p12 (0600 root), Passwort zufällig in
# /etc/ghostnode/fdroid/secrets.env (0600 root) – nie auf dem Bildschirm, nie in der Prozessliste (keytool/fdroid lesen es aus der Umgebung).
# Apps: die Android-APKs der GitHub-Releases von ghostnode-labs/vrc_nexus (feste Namensmuster), Größe + SHA-256 geprüft, mit .sig
# (Ed25519, Format wie backend/updsig.js der App) auch die Signatur. Die letzten 3 Versionen je App bleiben. Veröffentlicht wird
# atomar (Kopie + Umbenennen eines Links) nach $WEB_DIR/fdroid/repo – root-eigen, nur statische Dateien, PHP dort nie ausführbar.
# Ideen (nicht Code) aus der Doku „Setup an F-Droid App Repo“ (f-droid.org/docs) und fdroidserver/examples/config.yml.
FD_DIR=${FD_DIR:-$CONF_DIR/fdroid}
FD_KEYSTORE=${FD_KEYSTORE:-$FD_DIR/keystore.p12}
FD_SECRETS=${FD_SECRETS:-$FD_DIR/secrets.env}
FD_WORK=${FD_WORK:-/var/lib/ghostnode-fdroid}
FD_CRON_FILE=${FD_CRON_FILE:-/etc/cron.d/ghostnode-fdroid}
FD_APACHE=${FD_APACHE:-/etc/apache2/ghostnode-fdroid.conf}
FD_VHOST=${FD_VHOST:-/etc/apache2/sites-available/ghostnode.conf}
FD_ALIAS=ghostnode-repo
FD_KEEP=${FD_KEEP:-3}                      # Versionen je App
FD_MAX_MB=${FD_MAX_MB:-400}                # größte erlaubte APK
FD_MIN_TOOL=2.2                            # fdroidserver ≥ 2.2: index-v2 (aktuelle F-Droid-Apps) und Anti-Feature „NSFW“ (Debian 12, Ubuntu 24.04)
FD_SRC_REPO=ghostnode-labs/vrc_nexus
FD_API_URL=${FD_API_URL:-https://api.github.com/repos/$FD_SRC_REPO/releases?per_page=30}
# öffentlicher Update-Schlüssel der Apps (= UPDATE_PUBKEY in apps/vrc-nexus/backend/updsig.js, Ed25519/SPKI Base64)
FD_UPD_PUBKEY=${FD_UPD_PUBKEY:-MCowBQYDK2VwAyEAZz6/mQzDyA8cGmgXO0PpdjxWTB4nDPNaZhIj3gUsu9A=}
# Dateiname → App-ID (aus capacitor.config.json bzw. den build.gradle-Dateien im App-Repo); nur diese Namen werden je geladen
FD_APPS=(
    '^VRC-Nexus-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})-android\.apk$ de.ghostnode.vrcnexus'
    '^VRC-Nexus-Watch-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})-wearos\.apk$ dev.ghostnode.nexuswatch'
    '^VRC-Nexus-WatchFace-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})-wearos\.apk$ dev.ghostnode.nexuswatch.face'
    '^Nexus-Pet-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})\.apk$ dev.ghostnode.nexuspet'
)
fd_web_dir() { echo "$WEB_DIR/fdroid"; }
fd_enabled() { [ -s "$FD_KEYSTORE" ] && [ -s "$FD_SECRETS" ]; }
fd_ver_ok() { [ -n "$1" ] && [ "$(printf '%s\n%s\n' "$FD_MIN_TOOL" "$1" | sort -V | head -1)" = "$FD_MIN_TOOL" ]; }
fd_tools() {   # fdroidserver + keytool/openssl/rsync/curl/python3; Version prüfen → FD_TOOL_VERSION
    command -v fdroid >/dev/null || install_quiet fdroidserver || { warn "Paket „fdroidserver“ ließ sich nicht installieren."; return 1; }
    command -v keytool >/dev/null || install_quiet default-jre-headless || { warn "keytool fehlt (Paket default-jre-headless)."; return 1; }
    local c; for c in openssl rsync curl python3; do command -v "$c" >/dev/null || install_quiet "$c" || { warn "$c fehlt."; return 1; }; done
    FD_TOOL_VERSION=$(fdroid --version 2>/dev/null | grep -oE '[0-9]+(\.[0-9]+)+' | head -1)
    fd_ver_ok "$FD_TOOL_VERSION" || { warn "fdroidserver ${FD_TOOL_VERSION:-?} ist zu alt – nötig ist mindestens $FD_MIN_TOOL (index-v2, Anti-Feature NSFW): Debian 12/13 oder Ubuntu 24.04."; return 1; }
}
fd_env() { set -a; # shellcheck source=/dev/null
    . "$FD_SECRETS"; set +a; }   # nur in Subshells aufrufen: FD_KS_PASS liegt dann in der Umgebung, nie auf argv
fd_fingerprint() {   # SHA-256 des Signier-Zertifikats (DER), klein geschrieben – das ist der F-Droid-Fingerabdruck der Paketquelle
    local fp
    fp=$( ( fd_env; keytool -exportcert -rfc -keystore "$FD_KEYSTORE" -storetype PKCS12 -alias "$FD_ALIAS" -storepass:env FD_KS_PASS 2>/dev/null ) \
        | openssl x509 -outform DER 2>/dev/null | openssl dgst -sha256 -r 2>/dev/null | awk '{print tolower($1)}')
    [[ "$fp" =~ ^[0-9a-f]{64}$ ]] || return 1
    echo "$fp"
}
fd_init() {   # „init“: Schlüsselbund einmalig anlegen (nie überschreiben – sonst müssten alle die Quelle neu hinzufügen), Fingerabdruck zeigen
    local fp
    fd_tools || return 1
    install -d -m 0700 "$FD_DIR"; chown root:root "$FD_DIR" 2>/dev/null || true; chmod 700 "$FD_DIR"
    if [ -s "$FD_KEYSTORE" ] && [ ! -s "$FD_SECRETS" ]; then die "Schlüsselbund $FD_KEYSTORE ohne Passwort-Datei – nichts überschrieben (Backup: /etc/ghostnode im Server-Backup)."; fi
    if [ ! -s "$FD_KEYSTORE" ]; then
        ( umask 077; printf "FD_KS_PASS='%s'\n" "$(rand 48)" > "$FD_SECRETS.tmp" ) && mv -f "$FD_SECRETS.tmp" "$FD_SECRETS"
        chown root:root "$FD_SECRETS" 2>/dev/null || true; chmod 600 "$FD_SECRETS"
        rm -f "$FD_KEYSTORE.tmp"
        ( umask 077; fd_env; keytool -genkeypair -noprompt -keystore "$FD_KEYSTORE.tmp" -storetype PKCS12 -alias "$FD_ALIAS" -keyalg RSA -keysize 4096 \
            -sigalg SHA256withRSA -validity 10000 -dname "CN=GhostNode F-Droid Repo, O=GhostNode Labs" -storepass:env FD_KS_PASS -keypass:env FD_KS_PASS ) </dev/null >/dev/null 2>&1 \
            && [ -s "$FD_KEYSTORE.tmp" ] || { rm -f "$FD_KEYSTORE.tmp"; die "Schlüsselbund ließ sich nicht anlegen (keytool)."; }
        mv -f "$FD_KEYSTORE.tmp" "$FD_KEYSTORE"
        ok "Signier-Schlüssel angelegt: $FD_KEYSTORE (nur root)"
    else ok "Signier-Schlüssel vorhanden: $FD_KEYSTORE (bleibt – der Fingerabdruck ändert sich nie)"; fi
    chown root:root "$FD_KEYSTORE" 2>/dev/null || true; chmod 600 "$FD_KEYSTORE" "$FD_SECRETS"
    fp=$(fd_fingerprint) || die "Fingerabdruck ließ sich nicht lesen (keytool/openssl)."
    echo
    echo "  Fingerabdruck der Paketquelle (SHA-256):  $fp"
    echo "  Adresse für F-Droid:  https://${DOMAIN:-<domain>}/fdroid/repo?fingerprint=${fp^^}"
    echo "  Weiter: ghostnode fdroid update   (danach täglich automatisch; QR-Code auf https://${DOMAIN:-<domain>}/fdroid.php)"
}
fd_config_write() {   # config.yml (0600) – Passwörter nur als Verweis auf die Umgebung
    [[ "${DOMAIN:-}" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || { warn "F-Droid: Domain fehlt/ungültig."; return 1; }
    ( umask 077; cat > "$FD_WORK/config.yml.tmp" <<EOF
# erzeugt von ghostnode-root.sh (ghostnode fdroid) – nicht von Hand ändern
repo_url: https://$DOMAIN/fdroid/repo
repo_name: GhostNode
repo_icon: ghostnode.png
repo_description: >-
  GhostNode-Apps (VRC Nexus, Nexus Watch, Zifferblatt, Nexus Pet) direkt vom GhostNode-Server – signiert, Updates automatisch.
  GhostNode apps (VRC Nexus, Nexus Watch, watch face, Nexus Pet) straight from the GhostNode server – signed, updated automatically.
archive_older: 0
keystore: $FD_KEYSTORE
repo_keyalias: $FD_ALIAS
keystorepass: {env: FD_KS_PASS}
keypass: {env: FD_KS_PASS}
keydname: CN=GhostNode F-Droid Repo, O=GhostNode Labs
EOF
    ) && chmod 600 "$FD_WORK/config.yml.tmp" && mv -f "$FD_WORK/config.yml.tmp" "$FD_WORK/config.yml"
    local ic; for ic in "${WEB_DIR:-}/assets/img/pwa-512.png" "$(cd "$(dirname "$(readlink -f "$0")")/.." 2>/dev/null && pwd)/assets/img/pwa-512.png"; do   # Webseite, sonst Checkout des Scripts
        if [ -f "$ic" ]; then install -d -m 0755 "$FD_WORK/repo/icons"; install -m 0644 "$ic" "$FD_WORK/repo/icons/ghostnode.png"; break; fi
    done
}
fd_yq() { local v=${1//\\/\\\\}; v=${v//\"/\\\"}; printf '"%s"' "$v"; }   # YAML-Text in doppelten Anführungszeichen
fd_meta() {   # fd_meta ID NAME "KATEGORIEN" "ANTI-FEATURES" SUMMARY_DE SUMMARY_EN DESC_DE DESC_EN
    local id=$1 name=$2 cats=$3 af=$4 c l d=$FD_WORK/metadata
    install -d -m 0755 "$d/$id/de-DE" "$d/$id/en-US"
    {   echo "# erzeugt von ghostnode-root.sh (ghostnode fdroid)"
        echo "Categories:"; for c in $cats; do echo "  - ${c//_/ }"; done
        echo "License: AGPL-3.0-only"
        echo "AuthorName: GhostNode Labs"
        echo "WebSite: https://$DOMAIN/"
        echo "SourceCode: https://github.com/$FD_SRC_REPO"
        echo "IssueTracker: https://github.com/$FD_SRC_REPO/issues"
        echo "Changelog: https://$DOMAIN/changelog.php"
        echo "Name: $(fd_yq "$name")"
        if [ -n "$af" ]; then echo "AntiFeatures:"; for c in $af; do echo "  - $c"; done; fi
        echo "Summary: $(fd_yq "$6")"   # in Anführungszeichen: „: “ im Text wäre sonst ein YAML-Fehler
        echo "Description: |-"; printf '%s\n' "$8" | sed 's/^\(.\)/  \1/'   # Leerzeilen ohne Leerzeichen (yamllint: trailing spaces)
    } > "$d/$id.yml"
    printf '%s\n' "$5" > "$d/$id/de-DE/summary.txt"; printf '%s\n' "$7" > "$d/$id/de-DE/description.txt"
    printf '%s\n' "$6" > "$d/$id/en-US/summary.txt"; printf '%s\n' "$8" > "$d/$id/en-US/description.txt"
    for l in de-DE en-US; do printf '%s\n' "$name" > "$d/$id/$l/name.txt"; done
}
fd_metadata_write() {   # Beschreibungen (Deutsch + Englisch). 🔞: nur „***“ – Details stehen ausschließlich in CHANGELOG-NSFW.md der App
    rm -rf "${FD_WORK:?}/metadata"; install -d -m 0755 "$FD_WORK/metadata"
    fd_meta de.ghostnode.vrcnexus "VRC Nexus" "Internet Multimedia" "NSFW NonFreeNet" \
        "Begleiter für VRChat: Freunde, Welten, Verlauf und mehr" \
        "Companion for VRChat: friends, worlds, history and more" \
        "$(printf '%s\n' "VRC Nexus von GhostNode Labs – die eigenständige Android-Version des VRChat-Begleiters (ohne PC-Funktionen)." "" \
            "* Freunde und Orte, Verlauf und Statistiken" "* Welten, Avatare und Gruppen" "* Daten bleiben lokal auf dem Gerät" "" \
            "Die App nutzt die VRChat-API (ein nicht freier Netzdienst)." "🔞 *** nur nach Altersprüfung." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "VRC Nexus by GhostNode Labs – the standalone Android version of the VRChat companion (without PC features)." "" \
            "* Friends and locations, history and statistics" "* Worlds, avatars and groups" "* Data stays local on the device" "" \
            "The app uses the VRChat API (a non-free network service)." "🔞 *** only after age verification." "" "Source code: AGPL-3.0-only.")"
    fd_meta dev.ghostnode.nexuswatch "VRC Nexus Watch" "Sports_&_Health Connectivity" "NSFW" \
        "Wear-OS-App zu VRC Nexus: Puls, Panic, Schnellaktionen" \
        "Wear OS app for VRC Nexus: heart rate, panic, quick actions" \
        "$(printf '%s\n' "Die Uhr-App zu VRC Nexus (Wear OS 3 oder neuer): Puls messen, Panic-Taste, Schnellaktionen und Akkustände." "Verbindet sich im Heimnetz mit der VRC-Nexus-App auf dem PC." "🔞 *** nur, wenn am PC nach Altersprüfung freigeschaltet." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "The watch app for VRC Nexus (Wear OS 3 or newer): heart rate, panic button, quick actions and battery levels." "Connects to the VRC Nexus desktop app on your local network." "🔞 *** only when unlocked on the PC after age verification." "" "Source code: AGPL-3.0-only.")"
    fd_meta dev.ghostnode.nexuswatch.face "VRC Nexus Zifferblatt" "Theming Time" "" \
        "Zifferblatt „VRC Nexus“ für Wear OS" \
        "VRC Nexus watch face for Wear OS" \
        "$(printf '%s\n' "Das Zifferblatt „VRC Nexus“ im GhostNode-Look (Wear OS 4 oder neuer)." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "The “VRC Nexus” watch face in the GhostNode look (Wear OS 4 or newer)." "" "Source code: AGPL-3.0-only.")"
    fd_meta dev.ghostnode.nexuspet "Nexus Pet" "Games" "" \
        "Virtuelles Haustier: zieh deinen Geistling auf" \
        "Virtual pet: raise your own little ghost" \
        "$(printf '%s\n' "Nexus Pet: füttern, spielen, putzen – dein Geistling entwickelt sich in 13 Formen, mit Widget." "Funktioniert ohne Konto und ohne Internet." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "Nexus Pet: feed, play, clean – your little ghost evolves into 13 forms, with a widget." "Works without an account and without internet." "" "Source code: AGPL-3.0-only.")"
}
fd_releases() {   # → Pfad einer Release-Liste: der Zwischenspeicher der Webseite (≤ 6 h), sonst die GitHub-API (eigener Zwischenspeicher 1 h)
    local site="$WEB_DIR/data/cache/releases_vrc.json" own="$FD_WORK/releases.json" now; now=$(date +%s)
    if [ -s "$site" ] && [ $(( now - $(stat -c %Y "$site") )) -lt 21600 ] && [ "$(stat -c %s "$site")" -lt 5242880 ]; then
        cp -f "$site" "$FD_WORK/releases-site.json" && { echo "$FD_WORK/releases-site.json"; return 0; }
    fi
    if [ -s "$own" ] && [ $(( now - $(stat -c %Y "$own") )) -lt 3600 ]; then echo "$own"; return 0; fi
    if curl --proto '=https' --proto-redir '=https' -fsSL --max-time 30 --max-filesize 5242880 -H 'Accept: application/vnd.github+json' -H 'User-Agent: GhostNode-FDroid' \
        -o "$own.tmp" "$FD_API_URL" 2>/dev/null && [ -s "$own.tmp" ]; then mv -f "$own.tmp" "$own"; echo "$own"; return 0; fi
    rm -f "$own.tmp"
    [ -s "$own" ] && { echo "$own"; return 0; }   # GitHub weg → alter Stand
    return 1
}
fd_plan() {   # fd_plan RELEASES.json → je APK eine Zeile (Tab): APP VERSION RELEASE NAME URL GRÖSSE SHA256|- SIG-URL|- SHA-URL|- SIG-PFLICHT LISTEN-URL|-
    local p a; p=""; for a in "${FD_APPS[@]}"; do p+="$a"$'\n'; done
    python3 -I - "$1" "$FD_KEEP" "$FD_SRC_REPO" "$p" <<'PY'
import json, re, sys
src, keep, slug, pats = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4]
APPS = [(re.compile(l.rsplit(' ', 1)[0]), l.rsplit(' ', 1)[1]) for l in pats.splitlines() if l.strip()]
VER = re.compile(r'\d{1,6}\.\d{1,6}\.\d{1,6}')
LISTRX = re.compile(r'[A-Za-z0-9][A-Za-z0-9._-]{0,180}-signaturen\.json')
TAG = re.compile(r'vrc-nexus-v(\d{1,6}\.\d{1,6}\.\d{1,6})')
URL = re.compile(r'https://github\.com/' + re.escape(slug) + r'/releases/download/[A-Za-z0-9._-]{1,80}/([A-Za-z0-9][A-Za-z0-9._-]{0,199})')
try:
    with open(src, 'rb') as f: data = json.loads(f.read(5242881).decode('utf-8'))
except Exception: sys.exit(1)
rels = []
for r in data if isinstance(data, list) else []:
    if not isinstance(r, dict): continue
    if 'tag_name' in r:   # GitHub-API
        m = TAG.fullmatch(str(r.get('tag_name', '')))
        if r.get('draft') or r.get('prerelease') or not m: continue
        rv, assets = m.group(1), []
        for a in r.get('assets') or []:
            if not isinstance(a, dict): continue
            dg = str(a.get('digest') or '')
            assets.append({'name': a.get('name'), 'url': a.get('browser_download_url'), 'size': a.get('size'), 'sha256': dg[7:] if dg.startswith('sha256:') else ''})
    elif 'v' in r and 'assets' in r:   # Zwischenspeicher der Webseite (rel_parse in inc/modules/releases.php)
        rv = str(r.get('v'))
        if r.get('pre') or not VER.fullmatch(rv) or not isinstance(r.get('assets'), list): continue
        assets = [a for a in r['assets'] if isinstance(a, dict)]
    else: continue
    rels.append((tuple(int(x) for x in rv.split('.')), rv, assets))
rels.sort(key=lambda x: x[0], reverse=True)
seen, count = set(), {}
for _, rv, assets in rels:
    by = {}
    for a in assets:
        n, u = str(a.get('name') or ''), str(a.get('url') or '')
        m = URL.fullmatch(u)
        if m and m.group(1) == n: by[n] = a
    def app_of(n):
        for rx, app in APPS:
            m = rx.fullmatch(n)
            if m: return app, m.group(1)
        return None
    apks = [n for n in by if app_of(n)]
    lists = sorted(n for n in by if LISTRX.fullmatch(n))   # Prüfliste „…-signaturen.json“ (Format v2) hat Vorrang vor den einzelnen .sig-Dateien
    list_url = by[lists[0]]['url'] if lists else '-'
    need_sig = list_url != '-' or any(n + '.sig' in by for n in apks)   # hat dieses Release signierte APKs, müssen alle APKs signiert sein
    for n in sorted(apks):
        app, ver = app_of(n)
        size = by[n].get('size')
        if n in seen or not isinstance(size, int) or size <= 0 or count.get(app, 0) >= keep: continue
        seen.add(n); count[app] = count.get(app, 0) + 1
        sha = str(by[n].get('sha256') or '').lower()
        print('\t'.join([app, ver, rv, n, by[n]['url'], str(size), sha if re.fullmatch(r'[0-9a-f]{64}', sha) else '-',
                         by[n + '.sig']['url'] if n + '.sig' in by else '-', by[n + '.sha256']['url'] if n + '.sha256' in by else '-', '1' if need_sig else '0', list_url]))
PY
}
fd_get() {   # fd_get URL ZIEL MAX_BYTES – nur https (auch nach Weiterleitungen)
    curl --proto '=https' --proto-redir '=https' -fsSL --max-time 900 --max-filesize "$3" -H 'User-Agent: GhostNode-FDroid' -o "$2" "$1" 2>/dev/null && [ -s "$2" ] \
        && [ "$(stat -c %s "$2")" -le "$3" ]
}
fd_sig_check() {   # fd_sig_check SIG-DATEI NAME GRÖSSE SHA256 VERSION… → 0 = gültige Ed25519-Signatur über
    #   ghostnode-update-v1 \n app \n version \n datei \n größe \n sha256   (wie backend/updsig.js der App, eigene Umsetzung mit openssl)
    local sig=$1 name=$2 size=$3 sha=$4 d rc; shift 4
    [[ "$FD_UPD_PUBKEY" =~ ^MCowBQYDK2VwAyEA[A-Za-z0-9+/]{43}=$ ]] || return 1
    d=$(mktemp -d "$FD_WORK/tmp/sig.XXXXXX") || return 1
    python3 -I - "$sig" "$name" "$size" "$sha" "$d" "$@" <<'PY' || { rm -rf "$d"; return 1; }
import base64, json, re, sys
f, name, size, sha, d = sys.argv[1:6]; vers = sys.argv[6:]
try:
    with open(f, 'rb') as fh: raw = fh.read(4097)
    s = json.loads(raw.decode('utf-8')) if len(raw) <= 4096 else None
except Exception: s = None
if not isinstance(s, dict) or s.get('v') != 1 or s.get('alg') != 'ed25519' or not isinstance(s.get('sig'), str): sys.exit(1)
app, ver = str(s.get('app', '')), str(s.get('version', ''))
if not re.fullmatch(r'[a-z0-9-]{1,40}', app) or not re.fullmatch(r'\d{1,6}\.\d{1,6}\.\d{1,6}', ver) or ver not in vers: sys.exit(1)
if str(s.get('file')) != name or not isinstance(s.get('size'), int) or str(s.get('size')) != size or str(s.get('sha256')) != sha: sys.exit(1)
try: sig = base64.b64decode(s['sig'], validate=True)
except Exception: sys.exit(1)
if len(sig) != 64: sys.exit(1)
with open(d + '/msg', 'wb') as fh: fh.write('\n'.join(['ghostnode-update-v1', app, ver, name, size, sha]).encode('utf-8'))
with open(d + '/sig', 'wb') as fh: fh.write(sig)
PY
    printf -- '-----BEGIN PUBLIC KEY-----\n%s\n-----END PUBLIC KEY-----\n' "$FD_UPD_PUBKEY" > "$d/pub.pem"
    openssl pkeyutl -verify -pubin -inkey "$d/pub.pem" -rawin -in "$d/msg" -sigfile "$d/sig" >/dev/null 2>&1; rc=$?
    rm -rf "$d"; return $rc
}
fd_list_load() {   # fd_list_load RELEASE LISTEN-URL → 0 = Prüfliste (Format v2, signaturen.json) geladen und Ed25519-Signatur gültig; je Release nur einmal geprüft
    #   Signierter Text: ghostnode-update-list-v2 \n app \n version \n signed_at \n Anzahl \n je Datei „Name<TAB>Größe<TAB>sha256“ (nach Name sortiert) – eigene Umsetzung mit openssl
    local rv=$1 url=$2 dir="$FD_WORK/tmp/lists" f d rc
    install -d -m 0700 "$dir"
    [ -s "$dir/$rv.tsv" ] && return 0
    [ -e "$dir/$rv.bad" ] && return 1
    [[ "$FD_UPD_PUBKEY" =~ ^MCowBQYDK2VwAyEA[A-Za-z0-9+/]{43}=$ ]] || { : > "$dir/$rv.bad"; return 1; }
    f="$dir/$rv.json"
    fd_get "$url" "$f" 65536 || { rm -f "$f"; : > "$dir/$rv.bad"; warn "F-Droid: Release $rv – Prüfliste nicht ladbar."; return 1; }
    d=$(mktemp -d "$FD_WORK/tmp/lst.XXXXXX") || return 1
    python3 -I - "$f" "$rv" "$d" <<'PY' || { rm -rf "$d" "$f"; : > "$dir/$rv.bad"; warn "F-Droid: Release $rv – Prüfliste ungültig (Form)."; return 1; }
import base64, json, re, sys
f, rv, d = sys.argv[1:4]
try:
    with open(f, 'rb') as fh: raw = fh.read(65537)
    s = json.loads(raw.decode('utf-8')) if len(raw) <= 65536 else None
except Exception: s = None
if not isinstance(s, dict) or s.get('v') != 2 or s.get('alg') != 'ed25519' or not isinstance(s.get('sig'), str) or not isinstance(s.get('files'), dict): sys.exit(1)
app, ver, at = s.get('app'), s.get('version'), s.get('signed_at')
if not all(isinstance(x, str) for x in (app, ver, at)): sys.exit(1)
if not re.fullmatch(r'[a-z0-9-]{1,40}', app) or ver != rv or not re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', at) or len(s['files']) > 500: sys.exit(1)
rows = []
for n, e in s['files'].items():
    if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{0,199}', n) or not isinstance(e, dict): sys.exit(1)
    z, h = e.get('size'), e.get('sha256')
    if type(z) is not int or z < 0 or not isinstance(h, str) or not re.fullmatch(r'[0-9a-f]{64}', h): sys.exit(1)
    rows.append((n.encode('utf-8'), n, z, h))
rows.sort()   # Bytereihenfolge
try: sig = base64.b64decode(s['sig'], validate=True)
except Exception: sys.exit(1)
if len(sig) != 64: sys.exit(1)
lines = ['ghostnode-update-list-v2', app, ver, at, str(len(rows))] + ['%s\t%d\t%s' % (n, z, h) for _, n, z, h in rows]
with open(d + '/msg', 'wb') as fh: fh.write('\n'.join(lines).encode('utf-8'))
with open(d + '/sig', 'wb') as fh: fh.write(sig)
with open(d + '/tsv', 'w') as fh: fh.write(''.join('%s\t%d\t%s\n' % (n, z, h) for _, n, z, h in rows))
PY
    printf -- '-----BEGIN PUBLIC KEY-----\n%s\n-----END PUBLIC KEY-----\n' "$FD_UPD_PUBKEY" > "$d/pub.pem"
    openssl pkeyutl -verify -pubin -inkey "$d/pub.pem" -rawin -in "$d/msg" -sigfile "$d/sig" >/dev/null 2>&1; rc=$?
    if [ "$rc" = 0 ] && [ -s "$d/tsv" ]; then mv -f "$d/tsv" "$dir/$rv.tsv"; else : > "$dir/$rv.bad"; warn "F-Droid: Release $rv – Prüfliste hat keine gültige Signatur, Release abgelehnt."; rc=1; fi
    rm -rf "$d" "$f"; return "$rc"
}
fd_list_has() {   # fd_list_has RELEASE NAME GRÖSSE SHA256 → 0 = steht genau so in der geprüften Liste
    awk -F'\t' -v n="$2" -v z="$3" -v h="$4" '$1 == n && $2 == z && $3 == h { f = 1 } END { exit !f }' "$FD_WORK/tmp/lists/$1.tsv"
}
fd_fetch() {   # fd_fetch APP VERSION RELEASE NAME URL GRÖSSE SHA SIG-URL SHA-URL PFLICHT LISTEN-URL → APK geprüft nach repo/ (0), abgelehnt (1)
    local app=$1 ver=$2 rv=$3 name=$4 url=$5 size=$6 sha=$7 sigurl=$8 shaurl=$9 need=${10} listurl=${11:--} tmp h want
    [ -s "$FD_WORK/repo/$name" ] && return 0   # schon geprüft und übernommen
    tmp="$FD_WORK/tmp/$name.part"; rm -f "$tmp" "$tmp".*
    if [ "$listurl" != - ]; then fd_list_load "$rv" "$listurl" || { warn "F-Droid: $name abgelehnt – Prüfliste des Releases ungültig."; return 1; }; fi   # schlechte Liste = Release abgelehnt, nichts wird geladen
    fd_get "$url" "$tmp" $(( FD_MAX_MB * 1048576 )) || { rm -f "$tmp"; warn "F-Droid: $name ließ sich nicht laden."; return 1; }
    [ "$(stat -c %s "$tmp")" = "$size" ] || { rm -f "$tmp"; warn "F-Droid: $name abgelehnt – Größe passt nicht zum Release."; return 1; }
    h=$(sha256sum "$tmp" | awk '{print $1}')
    if [ "$sha" != - ] && [ "$h" != "$sha" ]; then rm -f "$tmp"; warn "F-Droid: $name abgelehnt – SHA-256 passt nicht zu GitHub."; return 1; fi
    if [ "$shaurl" != - ]; then
        fd_get "$shaurl" "$tmp.sha256" 4096 || { rm -f "$tmp" "$tmp.sha256"; warn "F-Droid: $name abgelehnt – $name.sha256 nicht ladbar."; return 1; }
        want=$(grep -oE '\b[0-9a-fA-F]{64}\b' "$tmp.sha256" | head -1 | tr 'A-F' 'a-f'); rm -f "$tmp.sha256"
        [ -n "$want" ] && [ "$want" = "$h" ] || { rm -f "$tmp"; warn "F-Droid: $name abgelehnt – passt nicht zu $name.sha256."; return 1; }
    fi
    if [ "$listurl" != - ]; then
        fd_list_has "$rv" "$name" "$size" "$h" || { rm -f "$tmp"; warn "F-Droid: $name abgelehnt – steht nicht (mit Größe + SHA-256) in der signierten Prüfliste."; return 1; }
        sigurl=list   # nur für die Meldung unten
    elif [ "$sigurl" != - ]; then
        fd_get "$sigurl" "$tmp.sig" 4096 || { rm -f "$tmp" "$tmp.sig"; warn "F-Droid: $name abgelehnt – Signatur nicht ladbar."; return 1; }
        fd_sig_check "$tmp.sig" "$name" "$size" "$h" "$ver" "$rv" || { rm -f "$tmp" "$tmp.sig"; warn "F-Droid: $name abgelehnt – Signatur ungültig."; return 1; }
        rm -f "$tmp.sig"
    elif [ "$need" = 1 ]; then rm -f "$tmp"; warn "F-Droid: $name abgelehnt – unsigniert, obwohl das Release signierte APKs hat."; return 1; fi
    chmod 644 "$tmp"; mv -f "$tmp" "$FD_WORK/repo/$name"
    ok "F-Droid: $name übernommen ($app $ver$([ "$sigurl" != - ] && echo ', Signatur ✓'))"
}
fd_prune() {   # je App nur die neuesten $FD_KEEP Versionen; fremde Dateien (nicht nach Muster) fliegen raus
    local f n a rx keep_list=() cnt
    for a in "${FD_APPS[@]}"; do
        rx=${a% *}; cnt=0
        while IFS= read -r n; do
            [ -n "$n" ] || continue
            cnt=$((cnt + 1)); if [ "$cnt" -le "$FD_KEEP" ]; then keep_list+=("$n"); else rm -f "$FD_WORK/repo/$n"; fi
        done < <(for f in "$FD_WORK"/repo/*.apk; do [ -e "$f" ] || continue; n=${f##*/}; if [[ "$n" =~ $rx ]]; then printf '%s %s\n' "${BASH_REMATCH[1]}" "$n"; fi; done | sort -V -r -k1,1 | awk '{print $2}')
    done
    for f in "$FD_WORK"/repo/*.apk; do
        [ -e "$f" ] || continue; n=${f##*/}
        [[ " ${keep_list[*]} " == *" $n "* ]] || rm -f "$f"
    done
}
fd_htaccess() {   # nur statische Dateien: kein PHP/CGI, JSON erlaubt (die Webseite sperrt *.json sonst), richtige Typen
    cat <<'EOF'
# erzeugt von ghostnode-root.sh (ghostnode fdroid) – F-Droid-Paketquelle: nur statische Dateien, PHP wird hier nie ausgeführt
Options -Indexes -ExecCGI -Includes +FollowSymLinks
<FilesMatch "(?i)\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|shtml)$">
    SetHandler none
    Require all denied
</FilesMatch>
<FilesMatch "^\.(htaccess|user\.ini)$">
    Require all denied
</FilesMatch>
<FilesMatch "\.json$">
    Require all granted
</FilesMatch>
<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php7.c>
    php_flag engine off
</IfModule>
AddType application/vnd.android.package-archive .apk
AddType application/java-archive .jar
AddType application/json .json
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    Header set Access-Control-Allow-Origin "*"
</IfModule>
EOF
}
fd_apache() {   # dieselben Regeln fest im VirtualHost (zusätzlich zur .htaccess); bei Fehler zurück
    [ -f "$FD_VHOST" ] && command -v apache2ctl >/dev/null || return 0
    local new="$FD_APACHE.tmp" bak=""
    { echo "<Directory \"$WEB_DIR/fdroid\">"; fd_htaccess | grep -v '^#' | sed 's/^/    /'; echo "</Directory>"; } > "$new"
    if [ -f "$FD_APACHE" ] && cmp -s "$new" "$FD_APACHE" && grep -q 'ghostnode-fdroid' "$FD_VHOST"; then rm -f "$new"; return 0; fi
    [ -f "$FD_APACHE" ] && { bak="$FD_APACHE.bak"; cp -a "$FD_APACHE" "$bak"; }
    grep -q 'ghostnode-fdroid' "$FD_VHOST" || sed -i 's#^</VirtualHost>#    IncludeOptional /etc/apache2/ghostnode-fdroid*.conf\n</VirtualHost>#' "$FD_VHOST"
    mv -f "$new" "$FD_APACHE"; chmod 644 "$FD_APACHE"
    if ! apache2ctl configtest >/dev/null 2>&1; then
        if [ -n "$bak" ]; then mv -f "$bak" "$FD_APACHE"; else rm -f "$FD_APACHE"; fi
        warn "F-Droid: Apache-Regeln ungültig – zurückgenommen (die .htaccess im Ordner gilt weiter)."; return 0
    fi
    rm -f "$bak"; svc reload apache2 2>/dev/null || true
}
fd_publish() {   # repo/ atomar veröffentlichen: Kopie in .snap/<Zeit>, dann Link „repo“ per rename umhängen; Status für die Webseite
    local dst ts cur prev s fp
    dst=$(fd_web_dir)
    [ -n "$WEB_DIR" ] && [ -d "$WEB_DIR" ] || { warn "Webseiten-Ordner fehlt."; return 1; }
    [ -s "$FD_WORK/repo/index-v2.json" ] && [ -s "$FD_WORK/repo/entry.jar" ] || { warn "F-Droid: kein vollständiger Index (index-v2.json/entry.jar) – nichts veröffentlicht."; return 1; }
    fp=$(fd_fingerprint) || { warn "F-Droid: Fingerabdruck nicht lesbar."; return 1; }
    install -d -m 0755 "$dst" "$dst/.snap"; chown root:root "$dst" "$dst/.snap" 2>/dev/null || true
    fd_htaccess > "$dst/.htaccess.tmp" && chmod 644 "$dst/.htaccess.tmp" && mv -f "$dst/.htaccess.tmp" "$dst/.htaccess"
    ts=$(date +%Y%m%d-%H%M%S)-$$
    cur=$(readlink "$dst/repo" 2>/dev/null || true); prev=""; [ -n "$cur" ] && [ -d "$dst/$cur" ] && prev="$dst/$cur"
    rsync -a --delete --chmod=D0755,F0644 --exclude='*.php' --exclude='*.php[0-9]' --exclude='*.phtml' --exclude='*.phar' --exclude='.htaccess' --exclude='.user.ini' \
        ${prev:+--link-dest="$prev"} "$FD_WORK/repo/" "$dst/.snap/$ts/" || { rm -rf "${dst:?}/.snap/$ts"; warn "F-Droid: Kopieren fehlgeschlagen."; return 1; }
    chown -R root:root "$dst/.snap/$ts" 2>/dev/null || true
    if [ -e "$dst/repo" ] && [ ! -L "$dst/repo" ]; then mv "$dst/repo" "$dst/.snap/alt-$ts"; fi   # alter Ordner statt Link
    ln -sfn ".snap/$ts" "$dst/.repo.lnk" && mv -Tf "$dst/.repo.lnk" "$dst/repo" || { warn "F-Droid: Umschalten fehlgeschlagen."; return 1; }
    for s in "$dst"/.snap/*; do   # aktueller + vorheriger Stand bleiben
        [ -d "$s" ] || continue
        [ "$s" = "$dst/.snap/$ts" ] || [ "$s" = "$prev" ] || rm -rf "${s:?}"
    done
    printf '{"fingerprint":"%s","repo_url":"https://%s/fdroid/repo","updated":%s,"tool":"%s","keep":%s}\n' "$fp" "$DOMAIN" "$(date +%s)" "${FD_TOOL_VERSION:-}" "$FD_KEEP" > "$dst/status.json.tmp"
    chmod 644 "$dst/status.json.tmp"; mv -f "$dst/status.json.tmp" "$dst/status.json"
    fd_apache
}
fd_cron_write() {
    cat > "$FD_CRON_FILE.tmp" <<'EOF'
# GhostNode – F-Droid-Paketquelle täglich aktualisieren (erzeugt von ghostnode-root.sh, „ghostnode fdroid aus“ entfernt es)
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
52 5 * * * root [ -x /usr/local/bin/ghostnode ] && ghostnode-run fdroid /usr/local/bin/ghostnode fdroid update
EOF
    chmod 644 "$FD_CRON_FILE.tmp"; mv -f "$FD_CRON_FILE.tmp" "$FD_CRON_FILE"
}
fd_update() {   # „update“ (auch aus „ghostnode update“ und dem Cron): Releases prüfen, APKs laden, Index signieren, veröffentlichen
    local json plan line bad=0 n=0 rc=0
    step "F-Droid-Paketquelle"
    fd_enabled || { warn "F-Droid: nicht eingerichtet – zuerst: ghostnode fdroid init"; return 2; }
    fd_tools || return 1
    install -d -m 0700 "$FD_WORK"; install -d -m 0755 "$FD_WORK/repo"; install -d -m 0700 "$FD_WORK/tmp"
    rm -f "$FD_WORK"/tmp/*.part "$FD_WORK"/tmp/*.part.* 2>/dev/null
    fd_config_write || return 1
    fd_metadata_write
    json=$(fd_releases) || { warn "F-Droid: Release-Liste nicht erreichbar (GitHub)."; return 1; }
    plan=$(fd_plan "$json") || { warn "F-Droid: Release-Liste unlesbar."; return 1; }
    while IFS=$'\t' read -r -a line; do
        [ "${#line[@]}" = 11 ] || continue
        n=$((n + 1)); fd_fetch "${line[@]}" || bad=$((bad + 1))
    done <<< "$plan"
    [ "$n" -gt 0 ] || warn "F-Droid: keine passenden APKs in den Releases gefunden."
    rm -rf "$FD_WORK/tmp/lists"
    fd_prune
    ( cd "$FD_WORK" && fd_env && exec fdroid update ) > "$FD_WORK/fdroid-update.log" 2>&1 || rc=$?
    chmod 600 "$FD_WORK/fdroid-update.log" 2>/dev/null || true
    if [ "$rc" != 0 ]; then
        warn "F-Droid: „fdroid update“ fehlgeschlagen (Protokoll: $FD_WORK/fdroid-update.log) – alter Stand bleibt online."
        grep -E 'ERROR|CRITICAL|Error|error:|Traceback|Exception|No such|not found' "$FD_WORK/fdroid-update.log" 2>/dev/null | grep -viE 'pass(word)?=' | tail -6 | cut -c1-220 | sed 's/^/      /'
        return 1
    fi
    fd_publish || return 1
    fd_cron_write
    ok "F-Droid-Paketquelle veröffentlicht: https://$DOMAIN/fdroid/repo ($(ls "$FD_WORK"/repo/*.apk 2>/dev/null | wc -l) APKs)"
    [ "$bad" = 0 ] || { warn "F-Droid: $bad APK(s) abgelehnt (siehe oben) – nicht in der Paketquelle."; return 3; }
    return 0
}
fd_status() {
    local dst; dst=$(fd_web_dir)
    step "F-Droid-Paketquelle"
    if [ -s "$FD_KEYSTORE" ]; then ok "Signier-Schlüssel: $FD_KEYSTORE ($(stat -c '%a %U' "$FD_KEYSTORE"))$([ -s "$FD_SECRETS" ] && echo " · Passwort-Datei $(stat -c %a "$FD_SECRETS")")"
    else warn "Nicht eingerichtet – ghostnode fdroid init"; return 0; fi
    local fp; fp=$(fd_fingerprint 2>/dev/null) && ok "Fingerabdruck: $fp" || warn "Fingerabdruck nicht lesbar"
    command -v fdroid >/dev/null && ok "fdroidserver $(fdroid --version 2>/dev/null | grep -oE '[0-9]+(\.[0-9]+)+' | head -1)" || warn "fdroidserver fehlt (wird beim update installiert)"
    if [ -s "$dst/status.json" ]; then ok "Veröffentlicht: https://$DOMAIN/fdroid/repo · Stand $(date -d "@$(grep -oE '"updated":[0-9]+' "$dst/status.json" | cut -d: -f2)" '+%d.%m.%Y %H:%M' 2>/dev/null)"
    else warn "Noch nicht veröffentlicht – ghostnode fdroid update"; fi
    [ -L "$dst/repo" ] && [ -s "$dst/repo/index-v2.json" ] && python3 -I - "$dst/repo/index-v2.json" <<'PY' 2>/dev/null | sed 's/^/  /'
import json, sys
try: d = json.load(open(sys.argv[1], encoding='utf-8'))
except Exception: sys.exit(0)
for pid, p in sorted((d.get('packages') or {}).items()):
    vs = sorted(((v.get('manifest') or {}).get('versionCode', 0), (v.get('manifest') or {}).get('versionName', '?')) for v in (p.get('versions') or {}).values())
    print(pid + ': ' + ', '.join(str(n) for _, n in reversed(vs)))
PY
    [ -f "$FD_CRON_FILE" ] && ok "Täglich aktualisiert ($FD_CRON_FILE)" || warn "Kein täglicher Lauf geplant"
}
fd_check() {   # für „ghostnode check“
    fd_enabled || return 0
    local m t
    m=$(stat -c %a "$FD_KEYSTORE"); [ "$m" = 600 ] && [ "$(stat -c %a "$FD_SECRETS")" = 600 ] && ok "F-Droid: Signier-Schlüssel nur für root" || fail "F-Droid: Signier-Schlüssel hat Rechte $m (soll 600)"
    t=$(grep -oE '"updated":[0-9]+' "$(fd_web_dir)/status.json" 2>/dev/null | cut -d: -f2)
    if [ -n "$t" ] && [ $(( $(date +%s) - t )) -lt 172800 ]; then ok "F-Droid-Paketquelle aktuell ($(date -d "@$t" '+%d.%m. %H:%M'))"; else warn "F-Droid-Paketquelle seit über 2 Tagen nicht aktualisiert – ghostnode fdroid update"; fi
    local c; c=$(http_code "$DOMAIN" "/fdroid/repo/index-v2.json"); [ "$c" = 200 ] && ok "F-Droid-Index erreichbar" || fail "F-Droid-Index /fdroid/repo/index-v2.json → $c"
}
fd_off() {   # „aus“: aus der Webseite nehmen + Cron weg; Schlüssel und Arbeitsordner bleiben (gleicher Fingerabdruck beim Wiedereinschalten)
    local dst; dst=$(fd_web_dir)
    [ -n "$WEB_DIR" ] && [ "$dst" = "$WEB_DIR/fdroid" ] || die "Webseiten-Ordner unklar – nichts gelöscht."
    rm -rf "${dst:?}"; rm -f "$FD_CRON_FILE"
    if [ -f "$FD_APACHE" ]; then rm -f "$FD_APACHE"; command -v apache2ctl >/dev/null && apache2ctl configtest >/dev/null 2>&1 && { svc reload apache2 2>/dev/null || true; }; fi
    ok "F-Droid-Paketquelle aus der Webseite genommen. Schlüssel ($FD_DIR) und Arbeitsordner bleiben – wieder an: ghostnode fdroid update"
}
cmd_fdroid() {   # ghostnode fdroid [status|init|update|aus]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) fd_status ;;
        init|einrichten) fd_init ;;
        update) fd_update || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        aus|off|remove) fd_off ;;
        *) die "Aufruf: ghostnode fdroid [status|init|update|aus]" ;;
    esac
}
# <<< gn-fdroid
# >>> gn-fw (9.8: Firewall im Admin-Bereich + Pelican-Ports automatisch – Tests lösen diesen Block heraus: tools/tests/fw_root_test.sh)
# Eigene Umsetzung (gelesen zur Orientierung: ufw(8) „show added“/„delete“, iptables-extensions(8) conntrack --ctorigdstport + comment,
# Docker-Doku „Packet filtering and firewalls“ zur Kette DOCKER-USER). Regeln stehen in $FW_RULES (0644 root), eine je Zeile:
#   PROTO(tcp|udp|both) PORT|VON-BIS QUELLE(any|Netz) HERKUNFT(manual|pelican:<id>) KOMMENTAR
# Angewendet auf ZWEI Ebenen, jeweils Soll ↔ Ist (fehlende dazu, eigene nicht mehr gewollte weg, fremde Regeln nie anfassen):
#   ufw     „ufw allow …“ mit Kommentar „gn-fw:<schlüssel> …“ – nur Regeln mit dieser Markierung werden je entfernt
#   Docker  eigene Kette GN-FW (iptables + ip6tables), aus DOCKER-USER vor dem DROP angesprungen (ghostnode-docker-fw): Spielserver-
#           Ports (Pelican/Wings) laufen per DNAT an ufw vorbei, deshalb dort zusätzlich ACCEPT über --ctorigdstport
# Geschützte Ports (SSH, 80, 443, Mail, TURN, FTPS, Wings, eigener Mumble) lassen sich hierüber weder öffnen noch schließen.
FW_RULES=${FW_RULES:-/etc/ghostnode/firewall.rules}
FW_CONF=${FW_CONF:-/etc/ghostnode/firewall.conf}
FW_STATE=${FW_STATE:-/var/lib/ghostnode/firewall.json}
FW_HASH=${FW_HASH:-/var/lib/ghostnode/firewall-pelican.hash}
FW_LOCK=${FW_LOCK:-/run/ghostnode-fw.lock}
FW_DOCKER_RESTORE=${FW_DOCKER_RESTORE:-/usr/local/sbin/ghostnode-fw-docker}
FW_DOCKER_FW=${FW_DOCKER_FW:-/usr/local/sbin/ghostnode-docker-fw}
FW_CHAIN=GN-FW
FW_MAX_RANGE=1000      # höchstens so viele Ports je Bereich
FW_MAX_RULES=500       # höchstens so viele Regeln in der Datei (Rest wird ignoriert)
FW_MAX_SPECS=6         # höchstens so viele Ports/Bereiche in einem Auftrag (z. B. Satisfactory: 3)

fw_port_norm() {   # fw_port_norm PORT|VON-BIS → „P“ bzw. „A-B“ (1–65535, A<B, höchstens FW_MAX_RANGE Ports); sonst Rückgabe 1
    local a b
    if [[ "$1" =~ ^([1-9][0-9]{0,4})$ ]]; then
        a=${BASH_REMATCH[1]}; (( a <= 65535 )) || return 1; echo "$a"; return 0
    fi
    [[ "$1" =~ ^([1-9][0-9]{0,4})[-:]([1-9][0-9]{0,4})$ ]] || return 1
    a=${BASH_REMATCH[1]}; b=${BASH_REMATCH[2]}
    (( b <= 65535 && a < b && b - a + 1 <= FW_MAX_RANGE )) || return 1
    echo "$a-$b"
}
fw_proto_norm() {   # tcp|udp|beide → tcp|udp|both
    case "$1" in tcp|TCP) echo tcp ;; udp|UDP) echo udp ;; beide|both|BEIDE|tcp+udp) echo both ;; *) return 1 ;; esac
}
fw_src_norm() {   # fw_src_norm QUELLE → „any“ oder geprüftes Netz (IPv4/IPv6; einzelne Adresse ohne /32 bzw. /128); sonst Rückgabe 1
    case "$1" in ''|-|any|alle) echo any; return 0 ;; esac
    [[ "$1" =~ ^[0-9A-Fa-f.:]{2,39}(/[0-9]{1,3})?$ ]] || return 1
    python3 -I -c 'import ipaddress, sys
n = ipaddress.ip_network(sys.argv[1], strict=False)
if n.prefixlen == 0: sys.exit(1)
print(n.network_address if n.prefixlen == n.max_prefixlen else n)' "$1" 2>/dev/null
}
fw_origin_ok() { [ "$1" = manual ] || [[ "$1" =~ ^pelican:([0-9]{1,10}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$ ]]; }
fw_comment_clean() {   # nur [A-Za-z0-9 äöüÄÖÜß._:()-], Leerraum zusammengefasst, höchstens 60 Bytes (abgeschnittene Umlaute fallen weg)
    local keep='s/(ä|ö|ü|Ä|Ö|Ü|ß|[A-Za-z0-9 ._:()-])|./\1/g'
    printf '%s' "$1" | LC_ALL=C tr '\n\r\t' '   ' | LC_ALL=C sed -E "$keep; s/  +/ /g; s/^ //" | LC_ALL=C head -c 60 | LC_ALL=C sed -E "$keep; s/ +\$//"
}
fw_bounds() { case "$1" in *-*) echo "${1%-*} ${1#*-}" ;; *) echo "$1 $1" ;; esac; }
fw_protected() {   # → „PORT|VON-BIS BESCHREIBUNG“ je Zeile (alle Protokolle) – Ports, die das Script selbst öffnet
    if [ -z "${FW_PROT_CACHE:-}" ]; then
        local ssh="" w
        if command -v sshd >/dev/null 2>&1; then ssh=$( { sshd -T 2>/dev/null || true; } | awk '$1=="port"{print $2; exit}'); fi
        [[ "$ssh" =~ ^[1-9][0-9]{0,4}$ ]] || ssh=22
        FW_PROT_CACHE="$ssh SSH"$'\n'"80 HTTP"$'\n'"443 HTTPS (Webseite, Panel)"$'\n'"25 Mail (SMTP)"$'\n'"3478 TURN"$'\n'"5349 TURN-TLS"
        FW_PROT_CACHE+=$'\n'"${TURN_MIN:-49160}-${TURN_MAX:-49400} TURN-Relais"$'\n'"21 FTPS"$'\n'"${FTP_PASV_MIN:-40000}-${FTP_PASV_MAX:-40050} FTPS passiv"
        # Mumble nur, wenn der eigene mumble-server läuft (sonst darf z. B. ein Mumble-Gameserver 64738 bekommen)
        if [ -e "${FW_MUMBLE_UNIT:-/lib/systemd/system/mumble-server.service}" ] || [ -e /etc/init.d/mumble-server ]; then FW_PROT_CACHE+=$'\n'"64738 Mumble"; fi
        # 9.6: Mail-Programme (IMAP/POP3/SMTP mit Anmeldung) – System-Ports, solange „ghostnode mail programme“ an ist
        local mpc=${MP_CONF:-${CONF_DIR:-/etc/ghostnode}/mailprog.conf} mlc=${MAIL_CONF:-${CONF_DIR:-/etc/ghostnode}/mail.conf}
        if [ -f "$mpc" ] && grep -qx "MP_ON='1'" "$mpc" && [ -f "$mlc" ] && grep -qx "MAIL_ON='1'" "$mlc"; then
            FW_PROT_CACHE+=$'\n'"993 IMAP (Mail-Programme)"$'\n'"995 POP3 (Mail-Programme)"$'\n'"587 SMTP mit Anmeldung (Mail-Programme)"$'\n'"465 SMTP mit Anmeldung, TLS (Mail-Programme)"
        fi
        # 9.6: Mailcow hält die Mail-Ports (ghostnode mailcow umschalten) – System-Ports, über „ghostnode firewall“ weder zu öffnen noch zu schließen
        if grep -qx "MCOW_STAGE='live'" "${MCOW_CONF:-${CONF_DIR:-/etc/ghostnode}/mailcow.conf}" 2>/dev/null; then
            FW_PROT_CACHE+=$'\n'"465 Mail (Mailcow)"$'\n'"587 Mail (Mailcow)"$'\n'"993 Mail (Mailcow)"$'\n'"995 Mail (Mailcow)"$'\n'"4190 Mail-Filter (Mailcow)"
        fi
        for w in "${PEL_WINGS_API:-}" "${WINGS_API:-}"; do [[ "$w" =~ ^[1-9][0-9]{0,4}$ ]] && FW_PROT_CACHE+=$'\n'"$w Wings-API"; done
        for w in "${PEL_WINGS_SFTP:-}" "${WINGS_SFTP:-}"; do [[ "$w" =~ ^[1-9][0-9]{0,4}$ ]] && FW_PROT_CACHE+=$'\n'"$w Wings-SFTP"; done
    fi
    printf '%s\n' "$FW_PROT_CACHE" | awk '!s[$1]++'
}
fw_conflict() {   # fw_conflict PORT|VON-BIS → geschützter Port, der sich überschneidet („22 (SSH)“, Rückgabe 0), sonst Rückgabe 1
    local a b c d p l
    read -r a b <<<"$(fw_bounds "$1")"
    while read -r p l; do
        [ -n "$p" ] || continue
        read -r c d <<<"$(fw_bounds "$p")"
        if (( a <= d && c <= b )); then echo "$p ($l)"; return 0; fi
    done < <(fw_protected)
    return 1
}
fw_rules_read() {   # gültige Zeilen aus $FW_RULES, normalisiert („PROTO PORT QUELLE HERKUNFT [KOMMENTAR]“); ungültige → Warnung
    [ -f "$FW_RULES" ] || return 0
    local proto port src origin comment n=0
    while read -r proto port src origin comment || [ -n "$proto" ]; do
        case "$proto" in ''|'#'*) continue ;; esac
        if ! proto=$(fw_proto_norm "$proto") || ! port=$(fw_port_norm "$port") || ! src=$(fw_src_norm "$src") || ! fw_origin_ok "$origin"; then
            warn "Firewall: ungültige Zeile in $FW_RULES übersprungen" >&2; continue
        fi
        n=$((n + 1))
        if [ "$n" -gt "$FW_MAX_RULES" ]; then warn "Firewall: mehr als $FW_MAX_RULES Regeln – Rest ignoriert" >&2; break; fi
        comment=$(fw_comment_clean "$comment")
        echo "$proto $port $src $origin${comment:+ $comment}"
    done < "$FW_RULES"
}
fw_rules_write() {   # stdin (Regelzeilen) → $FW_RULES atomar (0644 root)
    local tmp="$FW_RULES.tmp.$$"
    mkdir -p "$(dirname "$FW_RULES")"
    { echo "# erzeugt von ghostnode-root.sh (ghostnode firewall) – PROTO(tcp|udp|both) PORT|VON-BIS QUELLE(any|Netz) HERKUNFT(manual|pelican:ID) KOMMENTAR"
      awk 'NF' ; } > "$tmp"
    chmod 0644 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$FW_RULES"
}
fw_entries() {   # Regelzeilen (stdin) → je Protokoll „SCHLÜSSEL PROTO PORT QUELLE KOMMENTAR“ (doppelte und geschützte fallen weg)
    local proto port src origin comment p c
    while read -r proto port src origin comment; do
        [ -n "$proto" ] || continue
        if c=$(fw_conflict "$port"); then warn "Firewall: $port überschneidet den geschützten Port $c – nicht angewendet" >&2; continue; fi
        for p in tcp udp; do
            if [ "$proto" = both ] || [ "$proto" = "$p" ]; then echo "$p,$port,$src $p $port $src ${comment:-$origin}"; fi
        done
    done | awk '!s[$1]++'
}
fw_key_ok() {   # fw_key_ok SCHLÜSSEL → Teile in FW_K (proto port src), nur wenn gültig und schon normalisiert
    local p port src
    IFS=, read -r p port src <<<"$1"
    [[ "$p" =~ ^(tcp|udp)$ ]] && port=$(fw_port_norm "$port") && src=$(fw_src_norm "$src") || return 1
    [ "$1" = "$p,$port,$src" ] || return 1
    FW_K=("$p" "$port" "$src")
}
fw_ufw_spec() {   # fw_ufw_spec PROTO PORT QUELLE → Regel für ufw (ohne „allow“)
    local port=${2/-/:}
    if [ "$3" = any ]; then echo "$port/$1"; else echo "from $3 to any port $port proto $1"; fi
}
fw_ufw_current() {   # → „SCHLÜSSEL<TAB>REGEL“ je allow-Regel aus „ufw show added“ (SCHLÜSSEL leer = fremde Regel)
    local l
    ufw show added 2>/dev/null | sed -n 's/^ufw allow //p' | while IFS= read -r l; do
        printf '%s\t%s\n' "$(printf '%s' "$l" | sed -n "s/.* comment 'gn-fw:\([a-z]*,[0-9-]*,[0-9A-Za-z.:\/]*\)[ '].*/\1/p")" "${l%% comment \'*}"
    done
}
fw_apply_ufw() {   # fw_apply_ufw EINTRÄGE-DATEI – nur Regeln mit Markierung „gn-fw:“ werden entfernt
    FW_UFW=0
    command -v ufw >/dev/null 2>&1 || return 0
    FW_UFW=1
    local cur own foreign key spec p port src cmt rc=0 a
    cur=$(fw_ufw_current)
    own=$(printf '%s\n' "$cur" | awk -F'\t' '$1 != ""{print $1}')
    foreign=$(printf '%s\n' "$cur" | awk -F'\t' '$1 == "" && $2 != ""{print $2}')
    while IFS= read -r key; do
        [ -n "$key" ] || continue
        awk -v k="$key" '$1 == k{f=1} END{exit !f}' "$1" && continue
        if ! fw_key_ok "$key"; then warn "Firewall: unbekannte ufw-Regel gn-fw:$key nicht angefasst"; continue; fi
        if fw_conflict "${FW_K[1]}" >/dev/null; then warn "Firewall: gn-fw:$key liegt auf einem geschützten Port – bleibt"; continue; fi
        read -ra a <<<"$(fw_ufw_spec "${FW_K[@]}")"
        if ufw delete allow "${a[@]}" >/dev/null 2>&1; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: ufw-Regel ${a[*]} ließ sich nicht entfernen"; rc=1; fi
    done <<<"$own"
    while read -r key p port src cmt; do
        [ -n "$key" ] || continue
        grep -qxF -- "$key" <<<"$own" && continue
        spec=$(fw_ufw_spec "$p" "$port" "$src")
        if grep -qxF -- "$spec" <<<"$foreign"; then FW_NOTES+=("ufw: $spec ist schon ohne gn-fw-Markierung freigegeben – bleibt so"); continue; fi
        read -ra a <<<"$spec"
        if ufw allow "${a[@]}" comment "gn-fw:$key $cmt" >/dev/null 2>&1; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: ufw allow $spec fehlgeschlagen"; rc=1; fi
    done < "$1"
    return $rc
}
fw_docker_families() {   # iptables/ip6tables mit vorhandener Kette DOCKER-USER (Docker läuft)
    local f
    for f in iptables ip6tables; do
        if command -v "$f" >/dev/null 2>&1 && "$f" -n -L DOCKER-USER >/dev/null 2>&1; then echo "$f"; fi
    done
    return 0
}
fw_fam_match() {   # fw_fam_match iptables|ip6tables QUELLE → passt die Quelle zur Adressfamilie?
    [ "$2" = any ] && return 0
    case "$1" in iptables) [[ "$2" != *:* ]] ;; *) [[ "$2" == *:* ]] ;; esac
}
fw_docker_rule() {   # fw_docker_rule PROTO PORT QUELLE SCHLÜSSEL KOMMENTAR → Argumente in FW_A (ohne „-A KETTE“)
    FW_A=()
    [ "$3" = any ] || FW_A+=(-s "$3")
    FW_A+=(-p "$1" -m conntrack --ctorigdstport "${2/-/:}" -m comment --comment "gn-fw:$4 $5" -j ACCEPT)
}
fw_docker_current() {   # fw_docker_current FAMILIE → „NUMMER SCHLÜSSEL“ je eigener Regel in GN-FW (Nummer wie bei „-D KETTE NUMMER“)
    "$1" -S "$FW_CHAIN" 2>/dev/null | awk '/^-A /{n++; if (match($0, /gn-fw:[a-z]+,[0-9-]+,[0-9A-Za-z.:\/]+/)) print n, substr($0, RSTART + 6, RLENGTH - 6)}'
}
fw_docker_jump() {   # Sprung DOCKER-USER → GN-FW: steht im erzeugten Script ghostnode-docker-fw; ältere Scripts werden neu erzeugt
    if [ -f "$FW_DOCKER_FW" ] && grep -q -- "-j $FW_CHAIN" "$FW_DOCKER_FW"; then
        iptables -S DOCKER-USER 2>/dev/null | grep -q -- "-j $FW_CHAIN" && return 0
        "$FW_DOCKER_FW" >/dev/null 2>&1 && return 0
        return 1
    fi
    if [ -f "$FW_DOCKER_FW" ] && declare -F setup_docker_fw >/dev/null; then setup_docker_fw >/dev/null 2>&1 && return 0; fi
    return 1
}
fw_apply_docker() {   # fw_apply_docker EINTRÄGE-DATEI – nur die eigene Kette GN-FW wird verändert
    local fams f n key p port src cmt rc=0 cur seen dels
    fams=$(fw_docker_families)
    FW_DOCKER=0; FW_JUMP=0
    [ -n "$fams" ] || return 0
    FW_DOCKER=1
    for f in $fams; do
        "$f" -N "$FW_CHAIN" >/dev/null 2>&1 || true
        cur=$(fw_docker_current "$f"); seen=" "; dels=""
        while read -r n key; do
            [ -n "$key" ] || continue
            if [[ "$seen" == *" $key "* ]] || ! awk -v k="$key" '$1 == k{f=1} END{exit !f}' "$1" || ! fw_fam_match "$f" "${key##*,}"; then dels+="$n "; else seen+="$key "; fi
        done <<<"$cur"
        # shellcheck disable=SC2086   # Nummern, absichtlich getrennt
        for n in $(printf '%s\n' $dels | sort -rn); do   # von hinten löschen, damit die Nummern stimmen
            if "$f" -D "$FW_CHAIN" "$n"; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: $f -D $FW_CHAIN $n fehlgeschlagen"; rc=1; fi
        done
        while read -r key p port src cmt; do
            [ -n "$key" ] || continue
            fw_fam_match "$f" "$src" || continue
            [[ "$seen" == *" $key "* ]] && continue
            fw_docker_rule "$p" "$port" "$src" "$key" "$cmt"
            if "$f" -A "$FW_CHAIN" "${FW_A[@]}"; then FW_CHANGES=$((FW_CHANGES + 1)); else warn "Firewall: $f -A $FW_CHAIN ($key) fehlgeschlagen"; rc=1; fi
        done < "$1"
    done
    if fw_docker_jump; then FW_JUMP=1; else warn "Firewall: Sprung DOCKER-USER → $FW_CHAIN fehlt – einrichten mit: ghostnode update --only=fw"; fi
    return $rc
}
fw_docker_restore_write() {   # fw_docker_restore_write EINTRÄGE-DATEI → $FW_DOCKER_RESTORE (stellt GN-FW nach einem Neustart wieder her)
    local f key p port src cmt tmp="$FW_DOCKER_RESTORE.tmp.$$"
    {
        echo "#!/bin/sh"
        echo "# erzeugt von ghostnode-root.sh (ghostnode firewall) – Kette $FW_CHAIN aus $FW_RULES; aufgerufen von ghostnode-docker-fw"
        for f in iptables ip6tables; do
            echo "if command -v $f >/dev/null 2>&1 && $f -n -L DOCKER-USER >/dev/null 2>&1; then"
            echo "    $f -N $FW_CHAIN 2>/dev/null || true"
            echo "    $f -F $FW_CHAIN"
            while read -r key p port src cmt; do
                [ -n "$key" ] && fw_fam_match "$f" "$src" || continue
                fw_docker_rule "$p" "$port" "$src" "$key" "$cmt"
                printf '    %s -A %s' "$f" "$FW_CHAIN"; printf " '%s'" "${FW_A[@]}"; echo
            done < "$1"
            echo "fi"
        done
    } > "$tmp"
    chmod 0700 "$tmp"; mv -f "$tmp" "$FW_DOCKER_RESTORE"
}
fw_conf_get() {   # FW_PELICAN aus $FW_CONF (wird nicht ausgeführt – nur 0/1)
    FW_PELICAN=""
    if [ -f "$FW_CONF" ]; then FW_PELICAN=$(sed -n "s/^FW_PELICAN='\([01]\)'\$/\1/p" "$FW_CONF" | tail -n 1); fi
    return 0
}
fw_pel_installed() { declare -F pel_installed >/dev/null && pel_installed; }
fw_pelican_on() {   # Automatik an? Standard: an, sobald Pelican eingerichtet ist
    fw_pel_installed || return 1
    fw_conf_get; [ "$FW_PELICAN" != 0 ]
}
fw_pelican_allocs() {   # nur lesend: Zuweisungen mit Server → „SERVER-ID PORT NAME“ (geprüft); Rückgabe 1 = Abfrage fehlgeschlagen
    local db pfx q out id port name
    db=$(pel_env_get DB_DATABASE | tr -d "\"' "); pfx=$(pel_env_get DB_PREFIX | tr -d "\"' ")
    [[ "$pfx" =~ ^[A-Za-z0-9_]{0,20}$ ]] || return 1
    q="SELECT a.server_id, a.port, s.name FROM ${pfx}allocations a JOIN ${pfx}servers s ON s.id = a.server_id WHERE a.server_id IS NOT NULL ORDER BY a.server_id, a.port"
    if [ "${PEL_DB:-mariadb}" = sqlite ]; then
        out=$(sqlite3 -readonly -batch -noheader -separator "$(printf '\t')" "$PEL_DIR/database/database.sqlite" "$q" 2>/dev/null) || return 1
    else
        db=${db:-$PEL_DB_NAME}
        [[ "$db" =~ ^[A-Za-z0-9_]{1,64}$ ]] || return 1
        out=$(mysql --protocol=socket -uroot -N -B -D "$db" -e "$q" 2>/dev/null) || return 1
    fi
    while IFS=$'\t' read -r id port name; do
        [[ "$id" =~ ^[1-9][0-9]{0,9}$ ]] && [[ "$port" =~ ^[1-9][0-9]{0,4}$ ]] && (( port <= 65535 )) || continue
        name=$(fw_comment_clean "$name"); name=${name:0:40}
        echo "$id $port ${name:-Server $id}"
    done <<<"$out"
}
fw_pelican_sync() {   # fw_pelican_sync [force] → 0 Regeldatei neu geschrieben, 2 unverändert (Hash), 1 Fehler (Regeln bleiben, wie sie sind)
    local on=0 allocs="" hash old="" id port name
    FW_PEL_HASH_NEW=""
    if fw_pelican_on; then
        on=1
        allocs=$(fw_pelican_allocs) || { warn "Firewall: Pelican-Datenbank nicht lesbar – Pelican-Ports bleiben unverändert"; return 1; }
    fi
    hash=$(printf '%s\n%s\n' "$on" "$allocs" | sha256sum | cut -c1-64)
    if [ -f "$FW_HASH" ]; then old=$(head -c 64 "$FW_HASH"); fi
    FW_PEL_HASH_NEW=$hash
    if [ "${1:-}" != force ] && [ "$hash" = "$old" ]; then return 2; fi
    {
        fw_rules_read | awk '$4 == "manual"'
        if [ "$on" = 1 ]; then
            while read -r id port name; do [ -n "$id" ] && echo "both $port any pelican:$id Pelican: $name"; done <<<"$allocs" | head -n "$FW_MAX_RULES"
        fi
    } | fw_rules_write
    return 0
}
fw_hash_save() { [ -n "${FW_PEL_HASH_NEW:-}" ] || return 0; mkdir -p "$(dirname "$FW_HASH")"; printf '%s\n' "$FW_PEL_HASH_NEW" > "$FW_HASH"; }
fw_json_list() {   # fw_json_list rules|protected → JSON-Liste (alle Werte vorher geprüft – nur erlaubte Zeichen, keine Anführungszeichen)
    local proto port src origin comment label
    if [ "$1" = rules ]; then
        fw_rules_read 2>/dev/null | while read -r proto port src origin comment; do
            printf '{"proto":"%s","port":"%s","src":"%s","origin":"%s","comment":"%s"}\n' "$proto" "$port" "$src" "$origin" "$comment"
        done | paste -sd, -
    else
        fw_protected | while read -r port label; do printf '{"port":"%s","label":"%s"}\n' "$port" "$label"; done | paste -sd, -
    fi
}
fw_state_write() {   # Stand für den Agent (Admin → Server → 🧱 Firewall) – keine Geheimnisse
    local b=false d=false j=false pi=false u=null n notes=""
    fw_pelican_on && b=true; fw_pel_installed && pi=true
    [ "${FW_DOCKER:-0}" = 1 ] && d=true; [ "${FW_JUMP:-0}" = 1 ] && j=true
    [ "${FW_UFW:-}" = 1 ] && u=true; [ "${FW_UFW:-}" = 0 ] && u=false
    for n in "${FW_NOTES[@]}"; do n=$(printf '%s' "$n" | LC_ALL=C tr -cd 'A-Za-z0-9 ._:()/,-' | head -c 200); notes+="${notes:+,}\"$n\""; done
    mkdir -p "$(dirname "$FW_STATE")"
    printf '{"rules":[%s],"protected":[%s],"pelican_auto":%s,"pelican":%s,"ufw":%s,"docker":%s,"jump":%s,"ok":%s,"changes":%s,"notes":[%s],"last_sync":%s}\n' \
        "$(fw_json_list rules)" "$(fw_json_list protected)" "$b" "$pi" "$u" "$d" "$j" "$([ "${FW_LAST_RC:-0}" = 0 ] && echo true || echo false)" \
        "${FW_CHANGES:-0}" "$notes" "$(date +%s)" > "$FW_STATE.tmp"
    chown root:"${APP_USER:-root}" "$FW_STATE.tmp" 2>/dev/null || true; chmod 640 "$FW_STATE.tmp"; mv -f "$FW_STATE.tmp" "$FW_STATE"
}
fw_apply() {   # Soll (Regeldatei) → ufw + Docker-Kette, Stand schreiben; Rückgabe 1 bei Fehlern
    local ent rc=0
    FW_CHANGES=0; FW_NOTES=()
    fw_protected >/dev/null   # einmal ermitteln (sshd -T), dann aus dem Zwischenspeicher
    ent=$(mktemp)
    fw_rules_read | fw_entries > "$ent"
    fw_apply_ufw "$ent" || rc=1
    fw_apply_docker "$ent" || rc=1
    if command -v iptables >/dev/null 2>&1; then fw_docker_restore_write "$ent" || rc=1; fi
    rm -f "$ent"
    FW_LAST_RC=$rc; fw_state_write
    return $rc
}
fw_lock() {   # fw_lock [warten] – ein Lauf zur Zeit (Agent, Webseite, Terminal)
    exec 9>"$FW_LOCK"
    if [ "${1:-}" = warten ]; then flock -w 120 9; else flock -n 9; fi
}
fw_sync() {   # alles abgleichen (update, „firewall sync“): Pelican neu lesen (ohne Hash-Abkürzung), dann anwenden
    local rc=0
    fw_lock warten || { warn "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)"; return 1; }
    fw_pelican_sync force || rc=$?
    if [ "$rc" = 1 ]; then FW_PEL_HASH_NEW=""; fi
    if fw_apply; then fw_hash_save; return 0; fi
    return 1
}
fw_tick() {   # vom Agent jede Minute (im Hintergrund): nur anwenden, wenn sich die Pelican-Zuweisungen geändert haben
    local rc=0
    fw_lock || return 0
    fw_pelican_on || [ -f "$FW_HASH" ] || return 0
    fw_pelican_sync || rc=$?
    case $rc in
        0) if fw_apply; then fw_hash_save; fi ;;
        2) if [ -n "$(fw_docker_families)" ] && ! iptables -n -L "$FW_CHAIN" >/dev/null 2>&1; then fw_apply || true; fi ;;
        *) return 1 ;;
    esac
    return 0
}
fw_parse_specs() {   # fw_parse_specs LISTE [PROTO] → „PROTO PORT“ je Zeile; LISTE = „25565“ oder „7777/udp,15000/udp“
    local s port proto parts n=0
    IFS=', ' read -ra parts <<<"$1"
    for s in "${parts[@]}"; do
        [ -n "$s" ] || continue
        n=$((n + 1)); [ "$n" -le "$FW_MAX_SPECS" ] || { echo "höchstens $FW_MAX_SPECS Ports/Bereiche auf einmal" >&2; return 1; }
        if [[ "$s" == */* ]]; then proto=${s#*/}; s=${s%%/*}; else proto=${2:-}; fi
        port=$(fw_port_norm "$s") || { echo "ungültiger Port/Bereich: ${s:0:20} (1–65535, VON<BIS, höchstens $FW_MAX_RANGE Ports)" >&2; return 1; }
        proto=$(fw_proto_norm "$proto") || { echo "Protokoll fehlt oder ungültig (tcp|udp|beide)" >&2; return 1; }
        echo "$proto $port"
    done
    [ "$n" -gt 0 ] || { echo "kein Port angegeben" >&2; return 1; }
}
fw_open() {   # fw_open LISTE PROTO QUELLE KOMMENTAR → neue manuelle Regel(n); geschützte Ports und ungültige Angaben werden abgelehnt
    local specs src cmt proto port c new="" have
    specs=$(fw_parse_specs "$1" "$2") || return 1
    src=$(fw_src_norm "$3") || { echo "ungültige Quelle: ${3:0:45} (IPv4/IPv6-Adresse oder Netz, z. B. 203.0.113.0/24)" >&2; return 1; }
    cmt=$(fw_comment_clean "$4")
    while read -r proto port; do
        if c=$(fw_conflict "$port"); then echo "abgelehnt: $port überschneidet den geschützten Port $c" >&2; return 1; fi
    done <<<"$specs"
    have=$(fw_rules_read)
    while read -r proto port; do
        if awk -v p="$proto" -v o="$port" -v s="$src" '$2 == o && $3 == s && $4 == "manual" && ($1 == p || $1 == "both"){f=1} END{exit !f}' <<<"$have"; then
            echo "  schon freigegeben: $port/$proto"; continue
        fi
        new+="$proto $port $src manual${cmt:+ $cmt}"$'\n'
        echo "  + $port/$proto$([ "$src" = any ] || echo " von $src")${cmt:+ ($cmt)}"
    done <<<"$specs"
    [ -n "$new" ] || return 0
    printf '%s\n%s' "$have" "$new" | fw_rules_write
}
fw_close() {   # fw_close PORT PROTO [QUELLE] → manuelle Regeln entfernen (both − tcp → udp bleibt); Pelican-Regeln nur über die Automatik
    local port proto src="" c have out
    port=$(fw_port_norm "$1") || { echo "ungültiger Port/Bereich: ${1:0:20}" >&2; return 1; }
    proto=$(fw_proto_norm "$2") || { echo "Protokoll fehlt oder ungültig (tcp|udp|beide)" >&2; return 1; }
    if [ -n "${3:-}" ]; then src=$(fw_src_norm "$3") || { echo "ungültige Quelle" >&2; return 1; }; fi
    if c=$(fw_conflict "$port"); then echo "abgelehnt: $port ist geschützt ($c) und wird hier nie geschlossen" >&2; return 1; fi
    have=$(fw_rules_read)
    out=$(awk -v o="$port" -v p="$proto" -v s="$src" '
        NF && $2 == o && $4 == "manual" && (s == "" || $3 == s) {
            if (p == "both" || $1 == p) { n++; next }
            if ($1 == "both") { $1 = (p == "tcp" ? "udp" : "tcp"); n++ }
        }
        NF { print } END { print "#N " n + 0 }' <<<"$have")
    if [ "$(tail -n 1 <<<"$out")" = "#N 0" ]; then
        if awk -v o="$port" '$2 == o && $4 ~ /^pelican:/{f=1} END{exit !f}' <<<"$have"; then echo "Port $port wird automatisch von Pelican verwaltet (ausschalten: ghostnode firewall pelican aus)" >&2
        else echo "keine passende manuelle Regel für $port/$proto" >&2; fi
        return 1
    fi
    sed '$d' <<<"$out" | fw_rules_write
    echo "  − $port/$proto$([ -z "$src" ] || [ "$src" = any ] || echo " von $src")"
}
fw_status() {
    local proto port src origin comment u="nicht installiert" d="keine Kette DOCKER-USER (kein Docker)"
    if command -v ufw >/dev/null 2>&1; then u=$(ufw status 2>/dev/null | head -n 1 | sed 's/^Status: //'); fi
    if [ -n "$(fw_docker_families)" ]; then
        d="DOCKER-USER → $FW_CHAIN $(iptables -S DOCKER-USER 2>/dev/null | grep -q -- "-j $FW_CHAIN" && echo aktiv || echo 'fehlt (ghostnode update --only=fw)')"
    fi
    echo "${c_b:-}🧱 Firewall${c_0:-}   ufw: ${u:-?} · Docker: $d"
    echo "  Pelican-Automatik: $(if fw_pelican_on; then echo an; elif fw_pel_installed; then echo aus; else echo '– (Pelican nicht eingerichtet)'; fi)"
    echo "  Freigegeben ($FW_RULES):"
    fw_rules_read | while read -r proto port src origin comment; do
        printf '    %-11s %-5s %-20s %-16s %s\n' "$port" "$proto" "$([ "$src" = any ] && echo alle || echo "$src")" "$origin" "$comment"
    done
    echo "  Geschützt (nie über diesen Befehl): $(fw_protected | awk '{print $1}' | paste -sd' ' -)"
}
cmd_firewall() {   # ghostnode firewall [status|auf …|zu …|sync|tick|pelican [an|aus]]
    local sub=${ARGS[0]:-status} a src="" cmt="" have_src=0 pos=() rc=0 list proto port rest=()
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            --von=*) src=${a#--von=}; have_src=1 ;;
            --kommentar=*) cmt=${a#--kommentar=} ;;
            --yes|-y|--leise) ;;
            *) pos+=("$a") ;;
        esac
    done
    [ "$(id -u)" = 0 ] || die "Nur als root."
    if fw_pel_installed; then pel_load; fi
    fw_protected >/dev/null
    case "$sub" in
        status|'') fw_status ;;
        auf|open|allow)
            [ "${#pos[@]}" -ge 1 ] || die "Aufruf: ghostnode firewall auf <port[-port]> <tcp|udp|beide> [kommentar] [--von=CIDR]"
            list=${pos[0]}; proto=""
            if [[ "$list" == */* ]]; then rest=("${pos[@]:1}"); else proto=${pos[1]:-}; rest=("${pos[@]:2}"); fi
            [ -n "$cmt" ] || cmt="${rest[*]}"
            fw_lock warten || die "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)."
            fw_open "$list" "$proto" "$src" "$cmt" || die "Firewall: nichts geändert."
            fw_apply || rc=1
            if [ "$rc" = 0 ]; then ok "Firewall angewendet (ufw + Docker-Kette)"; else echo "  ✖ Firewall: nicht alles ließ sich anwenden (siehe oben)"; exit 1; fi ;;
        zu|close|deny)
            port=${pos[0]:-}; proto=${pos[1]:-}
            if [[ "$port" == */* ]]; then proto=${port#*/}; port=${port%%/*}; fi
            [ -n "$port" ] && [ -n "$proto" ] || die "Aufruf: ghostnode firewall zu <port[-port]> <tcp|udp|beide> [--von=CIDR]"
            if [ "$have_src" = 1 ] && [ -z "$src" ]; then src=-; fi   # --von= (leer/-) = nur Regeln ohne Quelle; ohne --von = alle Quellen
            fw_lock warten || die "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)."
            fw_close "$port" "$proto" "$src" || die "Firewall: nichts geändert."
            fw_apply || rc=1
            if [ "$rc" = 0 ]; then ok "Firewall angewendet (ufw + Docker-Kette)"; else echo "  ✖ Firewall: nicht alles ließ sich anwenden (siehe oben)"; exit 1; fi ;;
        sync|abgleich) fw_sync || exit 1; ok "Firewall abgeglichen (${FW_CHANGES:-0} Änderungen)" ;;
        tick) fw_tick || exit 1 ;;
        pelican)
            case "${pos[0]:-}" in
                '') echo "Pelican-Ports automatisch freigeben: $(fw_pelican_on && echo an || echo aus)  (ändern: ghostnode firewall pelican an|aus)" ;;
                an|aus)
                    fw_pel_installed || [ "${pos[0]}" = aus ] || die "Pelican ist nicht eingerichtet (ghostnode pelican install)."
                    mkdir -p "$(dirname "$FW_CONF")"
                    printf "# erzeugt von ghostnode-root.sh (ghostnode firewall pelican an|aus)\nFW_PELICAN='%s'\n" "$([ "${pos[0]}" = an ] && echo 1 || echo 0)" > "$FW_CONF.tmp"
                    chmod 0644 "$FW_CONF.tmp"; mv -f "$FW_CONF.tmp" "$FW_CONF"
                    fw_sync || exit 1
                    ok "Pelican-Ports automatisch freigeben: ${pos[0]}" ;;
                *) die "Aufruf: ghostnode firewall pelican [an|aus]" ;;
            esac ;;
        *) die "Aufruf: ghostnode firewall [status|auf <port[-port]> <tcp|udp|beide> [kommentar] [--von=CIDR]|zu <port[-port]> <tcp|udp|beide>|sync|pelican [an|aus]]" ;;
    esac
}
# <<< gn-fw
# >>> gn-socialapi (Social API: ein Dienst mit Zwischenspeicher vor Reddit, Bluesky, Mastodon, YouTube, X – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/socialapi_root_test.sh)
# Konzept und Rechtsprüfung je Plattform: docs/social-api.md. Code: server/socialapi/ (Node.js, nur eingebaute Module) → $SA_DIR, root-eigen.
# Netz:        nur 127.0.0.1:$SA_PORT – kein nginx-Block, von außen nicht erreichbar. Apps sprechen mit der Webseite, nicht mit dem Dienst.
# Geheimnisse: $SA_ENV (0600 root): Zugangsdaten der Plattformen + je Aufrufer NUR der SHA-256 seines Schlüssels.
#              Klartext-Schlüssel nur beim Aufrufer: $SA_WEB_ENV (0640 root:Web-Benutzer), $SA_BOT_ENV (0640 root:gn-bot). Nie auf dem Bildschirm.
# Grauzone:    Wege gegen Nutzungsbedingungen (z. B. Reddit über Open RSS) sind nur mit dem Besitzerin-Schlüssel nutzbar
#              (SOCIALAPI_REDDIT_OPENRSS=besitzerin ist die Vorgabe; „alle“ erst mit schriftlicher Erlaubnis).
SA_UNIT=ghostnode-socialapi
SA_USER=gn-social
SA_PORT=${SA_PORT:-18094}                                  # nur 127.0.0.1
SA_DIR=${SA_DIR:-/opt/ghostnode/socialapi}
SA_DATA=${SA_DATA:-/var/lib/ghostnode-socialapi}           # Zwischenspeicher (SQLite) + Not-Aus-Merker, gehört dem Dienst (0700)
SA_ENV=${SA_ENV:-$CONF_DIR/socialapi.env}
SA_WEB_ENV=${SA_WEB_ENV:-$CONF_DIR/socialapi-web.env}
SA_BOT_ENV=${SA_BOT_ENV:-$CONF_DIR/socialapi-bot.env}
SA_SECRET_VARS=(REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET REDDITAPIS_KEY REDDIT_APP_CLIENT_ID REDDIT_APP_USER_AGENT REDDIT_APP_HEADERS OPENRSS_TOKEN YOUTUBE_API_KEY X_BEARER_TOKEN SOCIALAPI_MASTODON_TOKEN)
SA_PLAIN_VARS=(SOCIALAPI_REDDIT_OPENRSS SOCIALAPI_REDDIT_DIREKT SOCIALAPI_REDDIT_APP SOCIALAPI_REDDITAPIS SOCIALAPI_REDDITAPIS_BUDGET SOCIALAPI_ARCTICSHIFT SOCIALAPI_REDGIFS SOCIALAPI_FXTWITTER SOCIALAPI_PIXIV SOCIALAPI_REDDIT_SFW SOCIALAPI_MASTODON_DEFAULT SOCIALAPI_MASTODON_HOSTS SOCIALAPI_X_DAILY_READS SOCIALAPI_YOUTUBE_SEARCH_PER_DAY SOCIALAPI_WORKERS SOCIALAPI_ADULT SOCIALAPI_GREY_PIXIV SOCIALAPI_REDIS_URL)
SA_CLIENT_VARS=(SOCIALAPI_CLIENT_WEB SOCIALAPI_CLIENT_BOT SOCIALAPI_CLIENT_OWNER SOCIALAPI_CLIENT_BOTOWNER)
sa_src() { echo "${SA_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/socialapi}"; }
sa_installed() { [ -f "$SA_DIR/app.js" ] && [ -f "$SA_ENV" ]; }
sa_install_code() {   # sa_install_code QUELLE ZIEL – nur Laufzeit-Dateien (ohne Tests), root-eigen und nur lesbar, atomar getauscht → 0 geändert, 1 unverändert, 2 Fehler
    local src=$1 dst=$2 new="$2.new"
    [ -f "$src/app.js" ] && [ -d "$src/lib/providers" ] && [ -f "$src/package.json" ] || { warn "Social API: Quelle unvollständig ($src)."; return 2; }
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/app.js" "$src/package.json" "$src/lib" "$new/" || { rm -rf "$new"; return 2; }
    [ -f "$src/README.md" ] && cp "$src/README.md" "$new/"
    if command -v node >/dev/null 2>&1; then
        ( cd "$new" && find . -name '*.js' -print0 | xargs -0 -n1 node --check ) >/dev/null 2>&1 || { rm -rf "$new"; warn "Social API: Code fehlerhaft – alte Version bleibt."; return 2; }
    fi
    if [ -d "$dst" ] && diff -rq "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    chown -R root:root "$new" 2>/dev/null || true; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
sa_sha256() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
sa_file_val() {   # sa_file_val DATEI VAR → Wert aus einer save_kv-Datei (VAR='wert'), ohne die Datei auszuführen
    [ -f "$1" ] || return 0
    sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1
}
sa_client() {   # sa_client NAME RECHTE DATEI VARIABLE – Schlüssel behalten, wenn Datei und Eintrag zusammenpassen; sonst neu würfeln. Nie eine Ausgabe des Schlüssels.
    local name=$1 scopes=$2 file=$3 var=$4 key cur cvar="SOCIALAPI_CLIENT_$1"
    key=$(sa_file_val "$file" "$var"); cur=${!cvar:-}
    if [[ "$key" =~ ^[A-Za-z0-9_-]{40,128}$ ]] && [ "${cur##*:}" = "$(sa_sha256 "$key")" ]; then printf -v "$cvar" '%s' "$scopes:${cur##*:}"; SA_KEY=$key; return 0; fi
    key=$(openssl rand -base64 48 | tr -d '\n=' | tr '+/' '-_')
    [ "${#key}" -ge 60 ] || die "Social API: Schlüssel ließ sich nicht erzeugen (openssl)."
    printf -v "$cvar" '%s' "$scopes:$(sa_sha256 "$key")"; SA_KEY=$key; SA_KEYS_NEW=1
}
sa_env_write() {   # $SA_ENV (0600 root) + Schlüsseldateien der Aufrufer; vorhandene Werte bleiben, Fehlendes kommt aus secrets.env bzw. Vorgaben
    local v GN_SOCIALAPI_URL GN_SOCIALAPI_KEY GN_SOCIALAPI_OWNER_KEY SOCIALAPI_URL SOCIALAPI_KEY SOCIALAPI_OWNER_KEY OWNER_ID SA_KEY='' grp
    local PORT=$SA_PORT HOST=127.0.0.1 SOCIALAPI_DATA=$SA_DATA NODE_OPTIONS=--disable-warning=ExperimentalWarning
    install -d -m 0750 "$CONF_DIR"
    for v in "${SA_SECRET_VARS[@]}"; do local "g_$v"; printf -v "g_$v" '%s' "${!v:-}"; done   # Werte aus secrets.env merken, bevor die Namen lokal werden
    for v in "${SA_SECRET_VARS[@]}" "${SA_PLAIN_VARS[@]}" "${SA_CLIENT_VARS[@]}"; do
        local "sa_$v"; printf -v "sa_$v" '%s' "$(sa_file_val "$SA_ENV" "$v")"
        local "$v"                                                                              # nie die globalen Werte verändern
    done
    for v in "${SA_SECRET_VARS[@]}" "${SA_PLAIN_VARS[@]}" "${SA_CLIENT_VARS[@]}"; do          # Rang: „zugang“ → eigene Datei → secrets.env (REDDIT_*, OPENRSS_TOKEN)
        local nv="sa_$v" gv="g_$v"
        if [ -n "${SA_SET[$v]+x}" ]; then printf -v "$v" '%s' "${SA_SET[$v]}"; elif [ -n "${!nv}" ]; then printf -v "$v" '%s' "${!nv}"; else printf -v "$v" '%s' "${!gv:-}"; fi
    done
    # Übernahme alter Schalter: SOCIALAPI_GREY_PIXIV=1 (vor der einheitlichen Freigabe) ⇒ SOCIALAPI_PIXIV=besitzerin
    [ -z "${SOCIALAPI_PIXIV:-}" ] && [ "${SOCIALAPI_GREY_PIXIV:-}" = 1 ] && SOCIALAPI_PIXIV=besitzerin
    # Freigabe je Quelle nach der Tabelle SA_SOURCES: aus | besitzerin | alle; „an“ = Vorgabe der Quelle; „alle“ nur, wo erlaubt,
    # sonst (und bei Unsinn) der Wert ohne Eintrag (Grauzonen-Wege ohne „alle“ fallen so nie auf „alle“). redditapis: leer = Dienst entscheidet.
    local q_r q_n q_v q_u q_a q_m q_cur
    for q_r in "${SA_SOURCES[@]}"; do
        IFS='|' read -r q_n q_v q_u q_a q_m _ <<<"$q_r"; q_cur=${!q_v:-}
        case "$q_cur" in an) q_cur=$q_a ;; aus|besitzerin) ;; alle) [ "$q_m" = alle ] || q_cur=$q_u ;; *) q_cur=$q_u ;; esac
        printf -v "$q_v" '%s' "$q_cur"
    done
    [ -n "${SOCIALAPI_REDDITAPIS_BUDGET:-}" ] || SOCIALAPI_REDDITAPIS_BUDGET=500
    [ -n "${SOCIALAPI_REDDIT_SFW:-}" ] || SOCIALAPI_REDDIT_SFW=vrchat
    [ -n "${SOCIALAPI_X_DAILY_READS:-}" ] || SOCIALAPI_X_DAILY_READS=200
    [ -n "${SOCIALAPI_ADULT:-}" ] || SOCIALAPI_ADULT=1
    [ -n "${SOCIALAPI_WORKERS:-}" ] || SOCIALAPI_WORKERS=1
    if [ -z "${SOCIALAPI_MASTODON_DEFAULT:-}" ] && declare -F mstdn_installed >/dev/null && mstdn_installed; then SOCIALAPI_MASTODON_DEFAULT=$( (mstdn_load >/dev/null 2>&1; echo "${MSTDN_HOST:-}") ); fi
    SA_KEYS_NEW=0
    GN_SOCIALAPI_URL="http://127.0.0.1:$SA_PORT"; SOCIALAPI_URL=$GN_SOCIALAPI_URL
    sa_client WEB read,adult,panic "$SA_WEB_ENV" GN_SOCIALAPI_KEY; GN_SOCIALAPI_KEY=$SA_KEY
    sa_client OWNER read,adult,grauzone,admin "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY; GN_SOCIALAPI_OWNER_KEY=$SA_KEY
    sa_client BOT read,adult "$SA_BOT_ENV" SOCIALAPI_KEY; SOCIALAPI_KEY=$SA_KEY
    save_kv "$SA_WEB_ENV" GN_SOCIALAPI_URL GN_SOCIALAPI_KEY GN_SOCIALAPI_OWNER_KEY
    chown root:"$APP_USER" "$SA_WEB_ENV" 2>/dev/null || true; chmod 640 "$SA_WEB_ENV"
    # 2.11: Grauzone im Bot nur für die Besitzerin (OWNER_ID = ihre Discord-ID; der Bot nutzt den Schlüssel nur für sie) – ohne ID kein Schlüssel
    OWNER_ID=${SA_SET[OWNER_ID]-$(sa_file_val "$SA_BOT_ENV" OWNER_ID)}
    if [[ "$OWNER_ID" =~ ^[1-9][0-9]{16,19}$ ]]; then
        sa_client BOTOWNER read,adult,grauzone "$SA_BOT_ENV" SOCIALAPI_OWNER_KEY; SOCIALAPI_OWNER_KEY=$SA_KEY
        save_kv "$SA_BOT_ENV" SOCIALAPI_URL SOCIALAPI_KEY SOCIALAPI_OWNER_KEY OWNER_ID
    else
        OWNER_ID=''; SOCIALAPI_CLIENT_BOTOWNER=''
        save_kv "$SA_BOT_ENV" SOCIALAPI_URL SOCIALAPI_KEY
    fi
    grp=root; id -u gn-bot >/dev/null 2>&1 && grp=gn-bot
    chown root:"$grp" "$SA_BOT_ENV" 2>/dev/null || true; chmod 640 "$SA_BOT_ENV"
    save_kv "$SA_ENV" PORT HOST SOCIALAPI_DATA NODE_OPTIONS "${SA_CLIENT_VARS[@]}" "${SA_SECRET_VARS[@]}" "${SA_PLAIN_VARS[@]}"
    chown root:root "$SA_ENV" 2>/dev/null || true; chmod 600 "$SA_ENV"
}
declare -A SA_SET=()
sa_health() { [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$SA_PORT/health" 2>/dev/null)" = 200 ]; }
sa_api() {   # sa_api WEG – Abruf mit dem Besitzerin-Schlüssel; der Schlüssel geht über stdin an curl, nie über die Befehlszeile
    local key; key=$(sa_file_val "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY)
    [ -n "$key" ] || return 1
    printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 8 -K - "http://127.0.0.1:$SA_PORT$1" 2>/dev/null
}
sa_install() {   # „install“: Node, Benutzer, Code, Einstellungen, Dienst – wiederholbar
    local rc=0
    step "Social API (ein Dienst vor Reddit, Bluesky, Mastodon, YouTube, X – nur 127.0.0.1:$SA_PORT)"
    [ "$HAS_SYSTEMD" = 1 ] || die "Die Social API braucht systemd."
    install_node
    install -d -m 0755 /opt/ghostnode
    svc_user "$SA_USER"
    sa_install_code "$(sa_src)" "$SA_DIR" || rc=$?
    [ "$rc" = 2 ] && { [ -f "$SA_DIR/app.js" ] || die "Social API: Code ließ sich nicht einspielen."; }
    install -d -m 0700 "$SA_DATA"; chown "$SA_USER:$SA_USER" "$SA_DATA" 2>/dev/null || true
    sa_env_write
    need_port "$SA_PORT" node
    write_unit "$SA_UNIT" "GhostNode Social API (Zwischenspeicher vor fremden Plattformen)" "$SA_DIR" app.js "$SA_ENV" "$SA_USER" "$SA_DATA"
    svc enable "$SA_UNIT"; svc restart "$SA_UNIT"
    local i=0; while [ $i -lt 10 ] && ! sa_health; do sleep 1; i=$((i + 1)); done
    if sa_health; then ok "läuft auf 127.0.0.1:$SA_PORT (von außen nicht erreichbar)"; else warn "Social API antwortet noch nicht – Protokoll: journalctl -u $SA_UNIT -n 30"; fi
    [ "$SA_KEYS_NEW" = 1 ] && ok "Schlüssel der Aufrufer erzeugt: $SA_WEB_ENV (Webseite), $SA_BOT_ENV (Bot) – stehen nie auf dem Bildschirm"
    ok "Einstellungen: $SA_ENV (0600) – Zugänge eintragen: ghostnode socialapi zugang"
    echo "  Grauzonen-Wege (Reddit über Open RSS, reddit-direkt, reddit-app, RedditAPIs) laufen nur mit dem Besitzerin-Schlüssel (Superuser auf der Webseite)."
}
sa_provider_hint() {   # sa_provider_hint ID – Zeile aus dem Dienststatus des Anbieters (pausiert / letzter Fehler), still wenn der Dienst nicht antwortet
    local j; j=$(sa_api /v1/status 2>/dev/null) || return 0
    [ -n "$j" ] && command -v node >/dev/null 2>&1 || return 0
    printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const p=(JSON.parse(s).providers||[]).find(x=>x.id===process.argv[1]);if(p)console.log("  Dienst: "+(p.enabled?"an":"aus")+" – "+String(p.hint||"").replace(/[^\x20-\x7e]/g,"").slice(0,160))}catch(e){}})' "$1" 2>/dev/null || true
}
sa_switch() {   # sa_switch QUELLE ARG – Freigabe einer Quelle aus der Tabelle SA_SOURCES setzen/anzeigen: an | aus | besitzerin | alle | status
    local sub=$1 arg=${2:-status} cur var
    sa_source_row "$sub" || die "Unbekannte Quelle „$sub“ – möglich: $(sa_source_ids)"
    var=$SA_Q_VAR
    sa_installed || die "Social API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    case "$arg" in
        status) cur=$(sa_file_val "$SA_ENV" "$var"); echo "  $sub: ${cur:-(Vorgabe ${SA_Q_UNSET:-Dienst entscheidet})}  – $SA_Q_LABEL; Übersicht: ghostnode socialapi status"
            sa_provider_hint "$([ "$sub" = openrss ] && echo reddit || echo "$sub")"; return 0 ;;
        an) SA_SET[$var]=$SA_Q_AN ;;
        besitzerin) SA_SET[$var]=besitzerin ;;
        aus) SA_SET[$var]=aus ;;
        alle) [ "$SA_Q_MAX" = alle ] || die "„alle“ gibt es nicht für $sub: dieser Grauzonen-Weg ist nur für die Besitzerin (Schlüssel mit Recht grauzone)."
              SA_SET[$var]=alle ;;
        *) die "Aufruf: ghostnode socialapi $sub an|aus|besitzerin|alle|status" ;;
    esac
    if [ "$var" = SOCIALAPI_REDDITAPIS ] && [ "${SA_SET[$var]}" = besitzerin ] && [ -z "$(sa_file_val "$SA_ENV" REDDITAPIS_KEY)" ] && [ -z "${REDDITAPIS_KEY:-}" ]; then warn "RedditAPIs: noch kein Schlüssel – ghostnode socialapi zugang (REDDITAPIS_KEY)"; fi
    if [ "$var" = SOCIALAPI_REDDIT_APP ] && [ "${SA_SET[$var]}" = besitzerin ] && { [ -z "$(sa_file_val "$SA_ENV" REDDIT_APP_CLIENT_ID)" ] || [ -z "$(sa_file_val "$SA_ENV" REDDIT_APP_USER_AGENT)" ]; }; then warn "Reddit-App: noch nicht eingerichtet (Client-ID und User-Agent) – ghostnode socialapi zugang"; fi
    sa_env_write
    svc restart "$SA_UNIT"
    case "${SA_SET[$var]}" in
        alle) ok "$sub: alle – jedes Konto mit 18+-Freigabe der Webseite (Not-Aus und 18+-Tor gelten weiter) – Dienst neu gestartet" ;;
        besitzerin) ok "$sub: besitzerin (nur Besitzerin) – Dienst neu gestartet" ;;
        *) ok "$sub: aus – Dienst neu gestartet" ;;
    esac
}
sa_update() {   # „update“ (auch aus „ghostnode update“): Code abgleichen, nur bei Änderung neu starten
    local rc=0
    sa_installed || { warn "Social API ist nicht eingerichtet – ghostnode socialapi install"; return 1; }
    step "Social API"
    sa_install_code "$(sa_src)" "$SA_DIR" || rc=$?
    case $rc in
        0) sa_env_write; write_unit "$SA_UNIT" "GhostNode Social API (Zwischenspeicher vor fremden Plattformen)" "$SA_DIR" app.js "$SA_ENV" "$SA_USER" "$SA_DATA"; svc restart "$SA_UNIT"; ok "aktualisiert und neu gestartet" ;;
        1) ok "unverändert" ;;
        *) return 1 ;;
    esac
}
sa_zugang() {   # Zugangsdaten der Plattformen eintragen (unsichtbar, nie auf dem Bildschirm oder in der Prozessliste) → $SA_ENV
    local v nv lbl st
    [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
    sa_installed || die "Social API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    echo "Zugänge der Social API – Enter = Wert behalten, ein einzelnes Minus (-) = Wert löschen. Hinweise je Plattform: docs/social-api.md"
    for v in "${SA_SECRET_VARS[@]}" SOCIALAPI_MASTODON_DEFAULT SOCIALAPI_X_DAILY_READS SOCIALAPI_REDDIT_OPENRSS SOCIALAPI_REDDITAPIS_BUDGET; do
        case $v in
            REDDIT_CLIENT_ID) lbl="Reddit: Client-ID (offizielle Data API)";;
            REDDIT_CLIENT_SECRET) lbl="Reddit: Client-Secret";;
            REDDIT_APP_CLIENT_ID) lbl="Reddit-App: Client-ID einer öffentlichen Mobil-App (Grauzone, nur Besitzerin; kein Benutzerkonto, kein Passwort)";;
            REDDIT_APP_USER_AGENT) lbl="Reddit-App: User-Agent der App";;
            REDDIT_APP_HEADERS) lbl="Reddit-App: weitere Köpfe als JSON (optional, z. B. {\"Kopf\":\"Wert\"})";;
            REDDITAPIS_KEY) lbl="RedditAPIs: API-Schlüssel (Dritter, bezahlt je Abruf – Grauzone, nur Besitzerin; nie Reddit-Passwörter)";;
            SOCIALAPI_REDDITAPIS_BUDGET) lbl="RedditAPIs: Tagesbudget in Abrufen (Vorgabe 500)";;
            OPENRSS_TOKEN) lbl="Open RSS: Token (Grauzone – nur Besitzerin)";;
            YOUTUBE_API_KEY) lbl="YouTube: API-Schlüssel (Data API v3)";;
            X_BEARER_TOKEN) lbl="X: Bearer-Token (offizielle API, kostet je Abruf)";;
            SOCIALAPI_MASTODON_TOKEN) lbl="Mastodon: Token der eigenen Instanz (read:statuses, read:search; optional)";;
            SOCIALAPI_MASTODON_DEFAULT) lbl="Mastodon: eigene Instanz (z. B. social.$DOMAIN)";;
            SOCIALAPI_X_DAILY_READS) lbl="X: Tagesbudget in Lesezugriffen (0 = aus)";;
            SOCIALAPI_REDDIT_OPENRSS) lbl="Reddit über Open RSS: aus | besitzerin (Grauzone – nur Besitzerin)";;
        esac
        nv=$(sa_file_val "$SA_ENV" "$v"); [ -n "$nv" ] && st="gesetzt" || st="leer"
        case " ${SA_SECRET_VARS[*]} " in
            *" $v "*) read -r -s -p "  $lbl ($st, unsichtbar): " nv; echo ;;
            *) read -r -p "  $lbl ($st${nv:+: $nv}): " nv ;;
        esac
        nv=$(printf '%s' "$nv" | tr -d '[:space:]')
        [ -n "$nv" ] || continue
        [ "$nv" = - ] && nv=''
        SA_SET[$v]=$nv
    done
    nv=$(sa_file_val "$SA_BOT_ENV" OWNER_ID)
    read -r -p "  Discord-Bot: deine Discord-ID (Grauzonen-Quellen im Bot nur für dich; ${nv:-leer}): " v
    v=$(printf '%s' "$v" | tr -d '[:space:]')
    if [ "$v" = - ]; then SA_SET[OWNER_ID]=''; elif [[ "$v" =~ ^[1-9][0-9]{16,19}$ ]]; then SA_SET[OWNER_ID]=$v; elif [ -n "$v" ]; then warn "Keine gültige Discord-ID – unverändert."; fi
    sa_env_write
    svc restart "$SA_UNIT"
    ok "Gespeichert: $SA_ENV (0600) – Dienst neu gestartet. Stand: ghostnode socialapi status"
}
sa_status() {
    local j
    step "Social API"
    if ! sa_installed; then warn "nicht eingerichtet – ghostnode socialapi install"; return 0; fi
    is_active "$SA_UNIT" && ok "Dienst $SA_UNIT läuft" || warn "Dienst $SA_UNIT läuft nicht (journalctl -u $SA_UNIT -n 30)"
    sa_health && ok "antwortet auf 127.0.0.1:$SA_PORT" || warn "antwortet nicht auf 127.0.0.1:$SA_PORT"
    ok "Einstellungen: $SA_ENV ($(stat -c '%a %U:%G' "$SA_ENV" 2>/dev/null))"
    [ -f "$SA_WEB_ENV" ] && ok "Schlüssel Webseite: $SA_WEB_ENV ($(stat -c '%a %U:%G' "$SA_WEB_ENV" 2>/dev/null))" || warn "Schlüssel der Webseite fehlt – ghostnode socialapi install"
    [ -f "$SA_BOT_ENV" ] && ok "Schlüssel Bot: $SA_BOT_ENV ($(stat -c '%a %U:%G' "$SA_BOT_ENV" 2>/dev/null))"
    j=$(sa_api /v1/status) || j=''
    if [ -n "$j" ] && command -v node >/dev/null 2>&1; then
        printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const j=JSON.parse(s);if(!j.ok)throw 0;
console.log("  Zwischenspeicher: "+j.cache.backend+" · 18+ "+(j.adult?"möglich (nur mit Recht und Tor des Aufrufers)":"AUS"+(j.panic?" (Not-Aus)":"")));
for(const p of j.providers)console.log("  "+(p.enabled?"✔":"–")+" "+p.label.padEnd(9)+" "+((p.grey?"Grauzone – ":"offiziell – ")+({alle:"für alle",besitzerin:"nur Besitzerin",aus:"aus"}[p.access||(p.grey?"besitzerin":"alle")]||"?")).padEnd(26)+" "+String(p.hint||"").replace(/[^\x20-\x7e -￿]/g,"").slice(0,120)+(p.budget?" · heute "+p.budget.used+"/"+p.budget.limit:""));
for(const w of j.warnings||[])console.log("  ⚠ "+String(w).slice(0,160));}catch(e){console.log("  (Status nicht lesbar)")}})' 2>/dev/null || true
    fi
}
sa_remove() {   # Dienst und Code entfernen, Schlüssel der Aufrufer löschen (Webseite/Bot nutzen dann wieder ihre eigenen Wege); Einstellungen bleiben
    step "Social API entfernen"
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$SA_UNIT" >/dev/null 2>&1 || true; rm -f "/etc/systemd/system/$SA_UNIT.service"; systemctl daemon-reload 2>/dev/null || true; fi
    [ -n "$SA_DIR" ] && [ "$(basename "$SA_DIR")" = socialapi ] || die "Ordner unklar – nichts gelöscht."
    rm -rf "${SA_DIR:?}" "$SA_DIR.new" "$SA_DIR.old"
    rm -f "$SA_WEB_ENV" "$SA_BOT_ENV"
    [ -d "$SA_DATA" ] && rm -rf "${SA_DATA:?}/cache.sqlite" "$SA_DATA/cache.sqlite-wal" "$SA_DATA/cache.sqlite-shm" "$SA_DATA/cache"
    ok "Dienst, Code, Zwischenspeicher und die Schlüssel der Aufrufer entfernt. Zugänge bleiben in $SA_ENV – wieder an: ghostnode socialapi install"
}
sa_reddit() {   # sa_reddit SUBREDDIT [neu|hot|top] [--nsfw] – erste 10 Beiträge über den Webcache (Besitzerin-Schlüssel, Grauzone). Schlüssel nur über stdin an curl, nie auf der Befehlszeile, nie auf dem Bildschirm.
    local sub=${1:-} sort=${2:-hot} nsfw=0 a key j
    for a in "${ARGS[@]}"; do [ "$a" = --nsfw ] && nsfw=1; done
    sub=${sub#/}; sub=${sub#r/}
    [[ "$sub" =~ ^[A-Za-z0-9_]{2,21}$ ]] || die "Aufruf: ghostnode socialapi reddit <subreddit> [neu|hot|top] [--nsfw]"
    case "$sort" in neu|new) sort=new ;; hot|top) ;; --*) sort=hot ;; *) die "Sortierung: neu, hot oder top" ;; esac
    sa_installed || die "Social API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    key=$(sa_file_val "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY); [ -n "$key" ] || die "Besitzerin-Schlüssel fehlt – ghostnode socialapi install"
    j=$(printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 25 -K - "http://127.0.0.1:$SA_PORT/v1/reddit/bulk/$sub/$sort?nsfw=$nsfw&limit=10" 2>/dev/null) || j=''
    [ -n "$j" ] || die "Die Social API antwortet nicht (ghostnode socialapi status)."
    command -v node >/dev/null 2>&1 || die "Node.js fehlt – Ausgabe nicht möglich."
    printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){console.log("  Antwort nicht lesbar");process.exit(1)}
const c=x=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,200);
if(!j.ok){const e=j.error||{};const m={provider_not_configured:"keine Quelle eingerichtet (ghostnode socialapi zugang)",budget_exhausted:"Tageskontingent aufgebraucht",grauzone_only:"Zugang darf die Grauzone nicht nutzen",rate_limited:"Quelle bremst gerade"};console.log("  Fehler: "+(m[e.code]||c(e.message||e.code||"unbekannt")));process.exit(1)}
const it=(j.items||[]).slice(0,10);if(!it.length)console.log("  Keine Beiträge.");
it.forEach((p,i)=>{const u=String(p.url||"");console.log(String(i+1).padStart(2)+". "+(p.nsfw?"[18+] ":"")+c(p.title)+"\n    u/"+c(p.author&&p.author.handle)+" · "+(p.statistics&&p.statistics.likes!=null?p.statistics.likes:"?")+" Punkte · "+(/^https:\/\//.test(u)?c(u):""))})})'
}
sa_get_owner() {   # sa_get_owner WEG → JSON mit dem Besitzerin-Schlüssel (nur über stdin an curl, nie auf Befehlszeile oder Bildschirm)
    local key
    sa_installed || die "Social API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    key=$(sa_file_val "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY); [ -n "$key" ] || die "Besitzerin-Schlüssel fehlt – ghostnode socialapi install"
    printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 25 -K - "http://127.0.0.1:$SA_PORT$1" 2>/dev/null || true
}
sa_print_list() {   # JSON (stdin) einer Social-API-Liste → kompakte Tabelle; keine Medien, nur Text und Links
    command -v node >/dev/null 2>&1 || die "Node.js fehlt – Ausgabe nicht möglich."
    node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){console.log("  Die Social API antwortet nicht (ghostnode socialapi status).");process.exit(1)}
const c=(x,n)=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,n||200);
if(!j.ok){const e=j.error||{};const m={provider_not_configured:"Quelle ist aus (ghostnode socialapi <quelle> an)",grauzone_only:"Zugang darf diese Quelle nicht nutzen",adult_paused:"18+ ist abgeschaltet (Not-Aus)",rate_limited:"Quelle bremst gerade",upstream_budget:"Quelle bremst gerade",not_found:"nicht gefunden",provider_refused:"Quelle verweigert den Zugriff"};console.log("  Fehler: "+(m[e.code]||c(e.message||e.code||"unbekannt")));process.exit(1)}
const mode=process.argv[1];
if(mode==="tags"){const it=(j.items||[]);console.log("  "+it.map(t=>c(t.value,40)+" ("+(t.followers||0)+")").join(" · "));return}
if(j.item&&!j.items&&!j.item.media){const u=j.item;console.log("  "+c(u.handle)+" – "+c(u.name)+" · "+(u.statistics.followers==null?"?":u.statistics.followers)+" Folgende · "+(u.statistics.posts==null?"?":u.statistics.posts)+" Beiträge\n  "+c(u.url));return}
const it=(j.items||(j.item?[j.item]:[])).slice(0,20);if(!it.length)console.log("  Keine Beiträge"+(j.adult_filtered?" ("+j.adult_filtered+" 18+ ausgeblendet – --nsfw)":"")+".");
it.forEach((p,i)=>{const m=(p.media||[])[0]||{};const kind=m.type==="video"?"▶ Video"+(m.duration?" "+Math.round(m.duration)+" s":""):m.type==="gif"?"GIF":m.type==="image"?"Bild":"Text";
console.log(String(i+1).padStart(2)+". "+(p.nsfw?"[18+] ":"")+c(p.title||p.description,90)+"\n    "+c(p.author&&p.author.handle,40)+" · "+kind+((p.media||[]).length>1?" (+"+((p.media||[]).length-1)+")":"")+((p.tags||[]).length?" · "+c(p.tags.slice(0,4).join(", "),60):"")+" · "+(/^https:\/\//.test(String(p.url||""))?c(p.url):""))});
if(j.cursor)console.log("  … weitere Seite: "+(mode==="redgifs"?"--seite="+c(j.cursor,6):"(Cursor vorhanden)"))})' "${1:-}"
}
sa_redgifs() {   # sa_redgifs suche <text> [--sort=] [--seite=] | creator <name> | tags | gif <id|adresse>  – nur Text/Links, nie Downloads
    local sub=${1:-} arg=${2:-} a sort=trending seite=1 q j
    for a in "${ARGS[@]}"; do case "$a" in --sort=*) sort=${a#--sort=} ;; --seite=*) seite=${a#--seite=} ;; esac; done
    case "$sort" in trending|top|top7|top28|latest) ;; *) die "Sortierung: trending, top, top7, top28 oder latest" ;; esac
    [[ "$seite" =~ ^[1-9][0-9]{0,3}$ ]] || die "--seite= muss eine Zahl sein"
    case "$sub" in
        suche) q=$(printf '%s ' "${@:2}" | sed 's/ *$//'); [ -n "$q" ] && [ "${#q}" -le 100 ] || die "Aufruf: ghostnode socialapi redgifs suche <text> [--sort=…] [--seite=N]"
               q=$(printf '%s' "$q" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>process.stdout.write(encodeURIComponent(s)))')
               j=$(sa_get_owner "/v1/redgifs/search?q=$q&adult=1&limit=20&sort=$sort&cursor=$seite"); printf '%s' "$j" | sa_print_list redgifs ;;
        creator) [[ "$arg" =~ ^@?[A-Za-z0-9_.-]{2,60}$ ]] || die "Aufruf: ghostnode socialapi redgifs creator <name>"; arg=${arg#@}
               j=$(sa_get_owner "/v1/redgifs/user/$arg?adult=1"); printf '%s' "$j" | sa_print_list redgifs
               j=$(sa_get_owner "/v1/redgifs/feed/$arg?adult=1&limit=20&sort=latest&cursor=$seite"); printf '%s' "$j" | sa_print_list redgifs ;;
        tags) j=$(sa_get_owner "/v1/redgifs/tags?adult=1&limit=60"); printf '%s' "$j" | sa_print_list tags ;;
        gif) arg=$(printf '%s' "$arg" | sed -E 's#^https://(www\.|v3\.)?redgifs\.com/(watch|ifr)/##; s#[?\#].*$##')
             [[ "$arg" =~ ^[A-Za-z]{3,80}$ ]] || die "Aufruf: ghostnode socialapi redgifs gif <id|https://www.redgifs.com/watch/…>"
             j=$(sa_get_owner "/v1/redgifs/post/${arg,,}?adult=1"); printf '%s' "$j" | sa_print_list redgifs ;;
        *) die "Aufruf: ghostnode socialapi redgifs suche <text> [--sort=…] [--seite=N] | creator <name> | tags | gif <id|adresse>" ;;
    esac
}
sa_fxtwitter() {   # sa_fxtwitter konto <name> | post <id|adresse>  [--nsfw]
    local sub=${1:-} arg=${2:-} a nsfw=0 j
    for a in "${ARGS[@]}"; do [ "$a" = --nsfw ] && nsfw=1; done
    case "$sub" in
        konto) arg=${arg#@}; [[ "$arg" =~ ^[A-Za-z0-9_]{1,15}$ ]] || die "Aufruf: ghostnode socialapi fxtwitter konto <name>"
               j=$(sa_get_owner "/v1/fxtwitter/user/$arg?adult=$nsfw"); printf '%s' "$j" | sa_print_list x
               j=$(sa_get_owner "/v1/fxtwitter/feed/$arg?adult=$nsfw&limit=20"); printf '%s' "$j" | sa_print_list x ;;
        post) arg=$(printf '%s' "$arg" | sed -E 's#^https://(www\.)?(x|twitter)\.com/[A-Za-z0-9_]{1,15}/status/##; s#[/?\#].*$##')
              [[ "$arg" =~ ^[0-9]{5,25}$ ]] || die "Aufruf: ghostnode socialapi fxtwitter post <id|https://x.com/…/status/…>"
              j=$(sa_get_owner "/v1/fxtwitter/post/$arg?adult=$nsfw"); printf '%s' "$j" | sa_print_list x ;;
        *) die "Aufruf: ghostnode socialapi fxtwitter konto <name> | post <id|adresse> [--nsfw]" ;;
    esac
}
cmd_socialapi() {   # ghostnode socialapi|webcache [status|install|update|zugang|remove|reddit-direkt …|redditapis …]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) sa_status ;;
        install|an) sa_install ;;
        update) sa_update || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        zugang) sa_zugang ;;
        remove|aus) sa_remove ;;
        reddit) sa_reddit "${pos[1]:-}" "${pos[2]:-hot}" ;;
        redgifs) case "${pos[1]:-status}" in suche|creator|tags|gif) sa_redgifs "${pos[@]:1}" ;; *) sa_switch redgifs "${pos[1]:-status}" ;; esac ;;
        fxtwitter) case "${pos[1]:-status}" in konto|post) sa_fxtwitter "${pos[@]:1}" ;; *) sa_switch fxtwitter "${pos[1]:-status}" ;; esac ;;
        *) if sa_source_row "${pos[0]}"; then sa_switch "${pos[0]}" "${pos[1]:-status}"
           else die "Aufruf: ghostnode socialapi [status|install|update|zugang|remove|reddit <subreddit> [neu|hot|top] [--nsfw]|<quelle> an|aus|besitzerin|alle|status]  Quellen: $(sa_source_ids)(Alias: ghostnode webcache …)"; fi ;;
    esac
}
# <<< gn-socialapi
# >>> gn-mcp (MCP-Server für den Obsidian-Vault – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mcp_root_test.sh)
# Code: server/mcpvault/ (Node.js, nur eingebaute Module + git) → $MCP_DIR, root-eigen. Anleitung: server/ROOTSERVER.md → „MCP-Server für den Obsidian-Vault“.
# Netz:        Dienst nur auf 127.0.0.1:$MCP_PORT; von außen nur https://mcp.<domain>/mcp über nginx (TLS, HSTS, Größen- und Ratenbremse).
#              Ohne Zertifikat wird nichts weitergeleitet (Token nie über http). Firewall unverändert (nur 443).
# Vault:       Git-Klon von $MCP_REPO in $MCP_DATA/vault – Deploy-Key MIT Schreibrecht nur für dieses Repo (öffentlicher Teil: ghostnode mcp deploykey),
#              GitHubs Host-Schlüssel fest eingetragen (dieselben wie bei der Instagram-Brücke, IG_GITHUB_HOSTKEYS). Nie force-push.
# Geheimnisse: $MCP_ENV (0600 root) mit NUR dem SHA-256 des Verwaltungsschlüssels; Klartext nur in $MCP_WEB_ENV (0640 root:Web-Benutzer) für die Zentrale.
#              Tokens der KI-Clients liegen im Dienst nur als SHA-256 ($MCP_DATA/tokens.json, 0600); der Klartext erscheint genau einmal beim Ausstellen.
MCP_UNIT=ghostnode-mcp
MCP_USER=gn-mcp
MCP_PORT=${MCP_PORT:-18099}                                # nur 127.0.0.1
MCP_DIR=${MCP_DIR:-/opt/ghostnode/mcpvault}
MCP_DATA=${MCP_DATA:-/var/lib/ghostnode-mcp}               # Klon, Tokens, Audit-Log, Deploy-Key – gehört dem Dienst (0700)
MCP_ENV=${MCP_ENV:-$CONF_DIR/mcp.env}
MCP_WEB_ENV=${MCP_WEB_ENV:-$CONF_DIR/mcp-web.env}
MCP_REPO=${MCP_REPO:-git@github.com:ghostnode-labs/obsidian-vault.git}
MCP_NGINX_DIR=${MCP_NGINX_DIR:-/etc/nginx}
MCP_LE_LIVE=${MCP_LE_LIVE:-/etc/letsencrypt/live}
mcp_host() { echo "${MCP_HOST:-mcp.$DOMAIN}"; }
mcp_key() { echo "$MCP_DATA/ssh/deploy_key"; }
mcp_src() { echo "${MCP_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/mcpvault}"; }
mcp_installed() { [ -f "$MCP_DIR/app.js" ] && [ -f "$MCP_ENV" ]; }
mcp_sha256() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
mcp_val() { [ -f "$1" ] || return 0; sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1; }   # Wert aus einer save_kv-Datei lesen, ohne sie auszuführen
mcp_install_code() {   # mcp_install_code QUELLE ZIEL – nur Laufzeit-Dateien (ohne Tests), root-eigen, geprüft, atomar → 0 geändert, 1 unverändert, 2 Fehler
    local src=$1 dst=$2 new="$2.new"
    [ -f "$src/app.js" ] && [ -f "$src/lib/mcp.js" ] && [ -f "$src/package.json" ] || { warn "MCP-Server: Quelle unvollständig ($src)."; return 2; }
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/app.js" "$src/package.json" "$src/lib" "$new/" || { rm -rf "$new"; return 2; }
    [ -f "$src/README.md" ] && cp "$src/README.md" "$new/"
    if command -v node >/dev/null 2>&1; then
        ( cd "$new" && find . -name '*.js' -print0 | xargs -0 -n1 node --check ) >/dev/null 2>&1 || { rm -rf "$new"; warn "MCP-Server: Code fehlerhaft – alte Version bleibt."; return 2; }
    fi
    if [ -d "$dst" ] && diff -rq "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    chown -R root:root "$new" 2>/dev/null || true; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
mcp_known_hosts() {   # feste GitHub-Host-Schlüssel (aus dem Instagram-Block) – ohne gültige Einträge kein Abruf
    local k f="$MCP_DATA/ssh/github_known_hosts"
    [ "${#IG_GITHUB_HOSTKEYS[@]}" -ge 1 ] || { warn "GitHub-Host-Schlüssel fehlen."; return 1; }
    for k in "${IG_GITHUB_HOSTKEYS[@]}"; do [[ "$k" =~ ^github\.com\ (ssh-ed25519|ecdsa-sha2-nistp256|ssh-rsa)\ AAAA[A-Za-z0-9+/=]{40,}$ ]] || { warn "GitHub-Host-Schlüssel ungültig – Abruf verweigert."; return 1; }; done
    printf '%s\n' "${IG_GITHUB_HOSTKEYS[@]}" > "$f.tmp" && chmod 644 "$f.tmp" && mv -f "$f.tmp" "$f"
}
mcp_deploykey() {   # Deploy-Key anlegen (falls fehlend) – gehört dem Dienst (er pusht), zeigt nur den ÖFFENTLICHEN Schlüssel
    local key; key=$(mcp_key)
    svc_user "$MCP_USER"
    install -d -m 0700 "$MCP_DATA" "$MCP_DATA/ssh"
    if [ ! -s "$key" ]; then
        command -v ssh-keygen >/dev/null || install_quiet openssh-client || die "ssh-keygen fehlt (Paket openssh-client)."
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-mcp-obsidian-vault@$(hostname -s 2>/dev/null || echo server)" -f "$key" </dev/null >/dev/null 2>&1 ) || die "Deploy-Key ließ sich nicht anlegen."
        ok "Deploy-Key angelegt: $key (nur der Dienst $MCP_USER)"
    fi
    mcp_known_hosts || return 1
    chown -R "$MCP_USER:$MCP_USER" "$MCP_DATA/ssh" 2>/dev/null || true; chown "$MCP_USER:$MCP_USER" "$MCP_DATA" 2>/dev/null || true
    chmod 600 "$key"; chmod 644 "$key.pub"
    echo
    echo "  Öffentlicher Schlüssel (nur diesen bei GitHub eintragen – der private Teil verlässt den Server nie):"
    echo
    echo "  $(cat "$key.pub")"
    echo
    local r=${MCP_REPO#git@github.com:}; r=${r%.git}
    echo "  GitHub → Repo $r → Settings → Deploy keys → Add deploy key"
    echo "  Titel z. B. „GhostNode MCP“, „Allow write access“ ANKREUZEN (der MCP-Server speichert Änderungen als Commits). Danach: ghostnode mcp status"
}
mcp_env_write() {   # $MCP_ENV (0600 root) + $MCP_WEB_ENV (0640 root:Web-Benutzer); Verwaltungsschlüssel bleibt, wenn Datei und Hash zusammenpassen
    local GN_MCP_URL GN_MCP_ADMIN_KEY PORT=$MCP_PORT HOST=127.0.0.1 MCPVAULT_DATA=$MCP_DATA MCPVAULT_REPO MCPVAULT_BRANCH MCPVAULT_SSH_KEY MCPVAULT_KNOWN_HOSTS
    local MCPVAULT_ADMIN_KEY_SHA256 MCPVAULT_PUBLIC_URL MCPVAULT_AUTHOR_EMAIL MCPVAULT_PROTECTED MCPVAULT_WRITES_PER_MIN MCPVAULT_WRITES_PER_HOUR key cur
    install -d -m 0750 "$CONF_DIR"
    key=$(mcp_val "$MCP_WEB_ENV" GN_MCP_ADMIN_KEY); cur=$(mcp_val "$MCP_ENV" MCPVAULT_ADMIN_KEY_SHA256)
    if ! [[ "$key" =~ ^[A-Za-z0-9_-]{40,128}$ ]] || [ "$cur" != "$(mcp_sha256 "$key")" ]; then
        key=$(openssl rand -base64 48 | tr -d '\n=' | tr '+/' '-_')
        [ "${#key}" -ge 60 ] || die "MCP-Server: Schlüssel ließ sich nicht erzeugen (openssl)."
    fi
    GN_MCP_ADMIN_KEY=$key; GN_MCP_URL="http://127.0.0.1:$MCP_PORT"; MCPVAULT_ADMIN_KEY_SHA256=$(mcp_sha256 "$key")
    MCPVAULT_REPO=$(mcp_val "$MCP_ENV" MCPVAULT_REPO); [ -n "$MCPVAULT_REPO" ] || MCPVAULT_REPO=$MCP_REPO
    MCPVAULT_BRANCH=$(mcp_val "$MCP_ENV" MCPVAULT_BRANCH); [[ "$MCPVAULT_BRANCH" =~ ^[A-Za-z0-9._/-]{1,80}$ ]] || MCPVAULT_BRANCH=main
    MCPVAULT_PROTECTED=$(grep -q '^MCPVAULT_PROTECTED=' "$MCP_ENV" 2>/dev/null && mcp_val "$MCP_ENV" MCPVAULT_PROTECTED || echo 00-Core)   # bewusst leer gesetzt bleibt leer
    MCPVAULT_WRITES_PER_MIN=$(mcp_val "$MCP_ENV" MCPVAULT_WRITES_PER_MIN); [[ "$MCPVAULT_WRITES_PER_MIN" =~ ^[0-9]{1,4}$ ]] || MCPVAULT_WRITES_PER_MIN=20
    MCPVAULT_WRITES_PER_HOUR=$(mcp_val "$MCP_ENV" MCPVAULT_WRITES_PER_HOUR); [[ "$MCPVAULT_WRITES_PER_HOUR" =~ ^[0-9]{1,6}$ ]] || MCPVAULT_WRITES_PER_HOUR=200
    MCPVAULT_SSH_KEY=$(mcp_key); MCPVAULT_KNOWN_HOSTS="$MCP_DATA/ssh/github_known_hosts"
    MCPVAULT_PUBLIC_URL="https://$(mcp_host)"; MCPVAULT_AUTHOR_EMAIL="mcp@$DOMAIN"
    save_kv "$MCP_WEB_ENV" GN_MCP_URL GN_MCP_ADMIN_KEY
    chown root:"$APP_USER" "$MCP_WEB_ENV" 2>/dev/null || true; chmod 640 "$MCP_WEB_ENV"
    save_kv "$MCP_ENV" PORT HOST MCPVAULT_DATA MCPVAULT_REPO MCPVAULT_BRANCH MCPVAULT_SSH_KEY MCPVAULT_KNOWN_HOSTS MCPVAULT_ADMIN_KEY_SHA256 MCPVAULT_PUBLIC_URL MCPVAULT_AUTHOR_EMAIL MCPVAULT_PROTECTED MCPVAULT_WRITES_PER_MIN MCPVAULT_WRITES_PER_HOUR
    chown root:root "$MCP_ENV" 2>/dev/null || true; chmod 600 "$MCP_ENV"
}
mcp_cert() {   # eigenes Zertifikat für mcp.<domain> (Webroot wie Panel/Mastodon); Verlängerung lädt nginx über den vorhandenen Deploy-Hook neu
    local host; host=$(mcp_host)
    [ -s "$MCP_LE_LIVE/$host/fullchain.pem" ] && return 0
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode mcp install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host. Später: ghostnode certs, dann ghostnode mcp install"; return 0; }
    if ! dns_ok "$host"; then warn "$host zeigt (noch) nicht auf diesen Server – DNS: A-Eintrag „mcp“ → $(public_ip) (oder Wildcard „*“), dann: ghostnode mcp install"; return 0; fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode mcp install"; return 0; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
mcp_nginx_conf() {   # mcp_nginx_conf TLS(0|1) → Inhalt des vhosts; ohne Zertifikat nur ACME + 503 (das Token geht nie über http)
    local host v6='' cert; host=$(mcp_host); cert="$MCP_LE_LIVE/$host"; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – MCP-Server (Obsidian-Vault) für $host (nicht von Hand ändern, „ghostnode mcp install“ schreibt neu)"
    echo "limit_req_zone \$binary_remote_addr zone=gnmcp:10m rate=5r/s;"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$1" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$1" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
    echo "    server_name $host;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy no-referrer always;"
    echo "    access_log /var/log/nginx/ghostnode-mcp.access.log;"; echo "    error_log /var/log/nginx/ghostnode-mcp.error.log;"
    echo "    client_max_body_size 2m;"
    echo "    limit_req zone=gnmcp burst=40 nodelay;"; echo "    limit_req_status 429;"
    echo "    location = /mcp {"
    echo "        proxy_pass http://127.0.0.1:$MCP_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto \$scheme;"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_buffering off;"; echo "        proxy_cache off;"; echo "        proxy_read_timeout 300s;"; echo "        gzip off;"
    echo "    }"
    echo "    location = /health { proxy_pass http://127.0.0.1:$MCP_PORT; proxy_set_header X-Real-IP \$remote_addr; access_log off; }"
    echo "    location / { return 404; }"
    echo "}"
}
mcp_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf" l="$MCP_NGINX_DIR/sites-enabled/ghostnode-mcp.conf" bak='' tls=0 host; host=$(mcp_host)
    [ "${FRONT:-nginx}" = nginx ] || die "Der MCP-Server braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    [ -s "$MCP_LE_LIVE/$host/fullchain.pem" ] && [ -s "$MCP_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$MCP_NGINX_DIR/sites-available" "$MCP_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    mcp_nginx_conf "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $host fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 1 ]; then ok "nginx: https://$host/mcp → 127.0.0.1:$MCP_PORT (HSTS, 2 MB, 5 Anfragen/s je Adresse)"
    else warn "nginx: $host noch ohne Zertifikat – der MCP-Server ist erst mit HTTPS erreichbar (DNS prüfen, dann: ghostnode mcp install)"; fi
}
mcp_health() { [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$MCP_PORT/health" 2>/dev/null)" = 200 ]; }
mcp_api() {   # mcp_api METHODE WEG [JSON] – Verwaltung des Dienstes; der Schlüssel geht über stdin an curl, nie über die Befehlszeile
    local key; key=$(mcp_val "$MCP_WEB_ENV" GN_MCP_ADMIN_KEY)
    [ -n "$key" ] || return 1
    if [ -n "${3:-}" ]; then printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 30 -K - -X "$1" -H 'Content-Type: application/json' --data-binary "$3" "http://127.0.0.1:$MCP_PORT/admin/$2" 2>/dev/null
    else printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 30 -K - -X "$1" "http://127.0.0.1:$MCP_PORT/admin/$2" 2>/dev/null; fi
}
mcp_install() {   # „install“: Node, Benutzer, Code, Deploy-Key, Einstellungen, Dienst, Zertifikat, nginx – wiederholbar
    local rc=0 host; host=$(mcp_host)
    step "MCP-Server für den Obsidian-Vault ($host → nur 127.0.0.1:$MCP_PORT)"
    [ "$HAS_SYSTEMD" = 1 ] || die "Der MCP-Server braucht systemd."
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    install_node
    command -v git >/dev/null || install_quiet git || die "git fehlt."
    install -d -m 0755 /opt/ghostnode
    svc_user "$MCP_USER"
    mcp_install_code "$(mcp_src)" "$MCP_DIR" || rc=$?
    [ "$rc" = 2 ] && { [ -f "$MCP_DIR/app.js" ] || die "MCP-Server: Code ließ sich nicht einspielen."; }
    install -d -m 0700 "$MCP_DATA"; chown "$MCP_USER:$MCP_USER" "$MCP_DATA" 2>/dev/null || true
    mcp_deploykey >/dev/null || warn "Deploy-Key: GitHub-Host-Schlüssel fehlen – Abruf des Vaults nicht möglich."
    mcp_env_write
    need_port "$MCP_PORT" node
    write_unit "$MCP_UNIT" "GhostNode MCP-Server (Obsidian-Vault)" "$MCP_DIR" app.js "$MCP_ENV" "$MCP_USER" "$MCP_DATA"
    svc enable "$MCP_UNIT"; svc restart "$MCP_UNIT"
    local i=0; while [ $i -lt 10 ] && ! mcp_health; do sleep 1; i=$((i + 1)); done
    if mcp_health; then ok "Dienst läuft auf 127.0.0.1:$MCP_PORT"; else warn "MCP-Server antwortet noch nicht – Protokoll: journalctl -u $MCP_UNIT -n 30"; fi
    mcp_cert
    mcp_nginx
    ok "Einstellungen: $MCP_ENV (0600) · Schlüssel der Zentrale: $MCP_WEB_ENV (0640, steht nie auf dem Bildschirm)"
    echo "  Nächste Schritte:"
    dns_ok "$host" 2>/dev/null || echo "   • DNS: A-Eintrag „mcp“ (bzw. $host) → $(public_ip 2>/dev/null) – oder Wildcard „*“; danach erneut: ghostnode mcp install"
    echo "   • Deploy-Key bei GitHub eintragen (mit Schreibrecht): ghostnode mcp deploykey"
    echo "   • Token ausstellen: Zentrale → „🧠 MCP-Zugänge“ oder ghostnode mcp token neu NAME [--nur-lesen]"
    echo "   • Im KI-Client: Name ghostnode-vault · URL https://$host/mcp · Token ins Feld für das Token (Anleitung: server/ROOTSERVER.md)"
}
mcp_update() {   # „update“ (auch aus „ghostnode update“): Code abgleichen, nur bei Änderung neu starten
    local rc=0
    mcp_installed || { warn "MCP-Server ist nicht eingerichtet – ghostnode mcp install"; return 1; }
    step "MCP-Server (Obsidian-Vault)"
    mcp_install_code "$(mcp_src)" "$MCP_DIR" || rc=$?
    case $rc in
        0) mcp_env_write; write_unit "$MCP_UNIT" "GhostNode MCP-Server (Obsidian-Vault)" "$MCP_DIR" app.js "$MCP_ENV" "$MCP_USER" "$MCP_DATA"; svc restart "$MCP_UNIT"; ok "aktualisiert und neu gestartet" ;;
        1) ok "unverändert" ;;
        *) return 1 ;;
    esac
}
mcp_status() {
    local j host key; host=$(mcp_host); key=$(mcp_key)
    step "MCP-Server (Obsidian-Vault)"
    if ! mcp_installed; then warn "nicht eingerichtet – ghostnode mcp install"; return 0; fi
    is_active "$MCP_UNIT" && ok "Dienst $MCP_UNIT läuft" || warn "Dienst $MCP_UNIT läuft nicht (journalctl -u $MCP_UNIT -n 30)"
    mcp_health && ok "antwortet auf 127.0.0.1:$MCP_PORT" || warn "antwortet nicht auf 127.0.0.1:$MCP_PORT"
    if [ -s "$MCP_LE_LIVE/$host/fullchain.pem" ]; then ok "Adresse für KI-Clients: https://$host/mcp"; else warn "kein Zertifikat für $host – DNS (A-Eintrag „mcp“) prüfen, dann: ghostnode mcp install"; fi
    if [ -s "$key" ]; then ok "Deploy-Key: $(ssh-keygen -lf "$key.pub" 2>/dev/null | awk '{print $2}') (öffentlicher Teil: ghostnode mcp deploykey)"; else warn "kein Deploy-Key – ghostnode mcp deploykey"; fi
    j=$(mcp_api GET status) || j=''
    if [ -n "$j" ] && command -v node >/dev/null 2>&1; then
        printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const j=JSON.parse(s);if(!j.ok)throw 0;const c=x=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,200);
console.log("  Vault: "+(j.vault.ready?"bereit, Stand "+c(j.vault.head):"noch nicht geholt")+(j.vault.last_error?" · letzter Fehler: "+c(j.vault.last_error):""));
console.log("  Tokens: "+j.tokens.active+" aktiv, "+j.tokens.revoked+" gesperrt · Sitzungen: "+j.sessions+" · geschützt: "+(j.protected.join(", ")||"nichts"))}catch(e){console.log("  (Status nicht lesbar)")}})' 2>/dev/null || true
    fi
}
mcp_token() {   # mcp_token neu NAME [--nur-lesen] | liste | sperren ID
    local sub=${1:-liste} name=${2:-} write=true j a re='^[[:alnum:] ._()-]{1,40}$'
    mcp_installed || die "MCP-Server ist nicht eingerichtet – zuerst: ghostnode mcp install"
    command -v node >/dev/null 2>&1 || die "Node.js fehlt."
    case "$sub" in
        neu|new)
            for a in "${ARGS[@]}"; do [ "$a" = --nur-lesen ] || [ "$a" = --read-only ] && write=false; done
            [[ "$name" =~ $re ]] || die "Aufruf: ghostnode mcp token neu NAME [--nur-lesen]  (Name: 1–40 Zeichen, z. B. claude-desktop)"
            j=$(mcp_api POST tokens "{\"name\":\"$name\",\"write\":$write,\"by\":\"root (ghostnode mcp)\"}") || j=''
            [ -n "$j" ] || die "Der MCP-Server antwortet nicht (ghostnode mcp status)."
            printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){console.log("  Antwort nicht lesbar");process.exit(1)}
if(!j.ok){console.log("  Fehler: "+String(j.message||j.error).slice(0,200));process.exit(1)}
console.log("\n  Token für „"+j.entry.name+"“ ("+(j.entry.scopes.includes("write")?"lesen + schreiben":"nur lesen")+", ID "+j.entry.id+") – wird NUR JETZT angezeigt:\n\n  "+j.token+"\n\n  Im KI-Client ins Feld für das Token eintragen (Authorization: Bearer). Sperren: ghostnode mcp token sperren "+j.entry.id+"\n")})' || exit 1 ;;
        liste|list|"")
            j=$(mcp_api GET tokens) || j=''
            [ -n "$j" ] || die "Der MCP-Server antwortet nicht (ghostnode mcp status)."
            printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){process.exit(1)}const c=x=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,60);const d=t=>t?new Date(t*1000).toISOString().slice(0,16).replace("T"," "):"–";
if(!(j.tokens||[]).length){console.log("  Noch keine Tokens – ghostnode mcp token neu NAME");return}
for(const t of j.tokens)console.log("  "+c(t.id).padEnd(16)+" "+c(t.name).padEnd(24)+" "+(t.scopes.includes("write")?"lesen+schreiben":"nur lesen").padEnd(16)+" zuletzt "+d(t.last_used).padEnd(17)+" "+(t.revoked?"GESPERRT "+d(t.revoked):"aktiv"))})' ;;
        sperren|revoke)
            [[ "$name" =~ ^t_[0-9a-f]{12}$ ]] || die "Aufruf: ghostnode mcp token sperren ID  (IDs: ghostnode mcp token liste)"
            j=$(mcp_api POST tokens/revoke "{\"id\":\"$name\",\"by\":\"root (ghostnode mcp)\"}") || j=''
            [[ "$j" == *'"ok":true'* ]] && ok "Token $name gesperrt – Verbindungen damit enden sofort." || die "Sperren fehlgeschlagen: $(printf '%s' "$j" | tr -cd '[:print:]' | cut -c1-200)" ;;
        *) die "Aufruf: ghostnode mcp token neu NAME [--nur-lesen] | liste | sperren ID" ;;
    esac
}
mcp_remove() {   # Dienst, Code, vhost und Schlüssel der Zentrale entfernen; Daten (Klon, Tokens, Audit-Log, Deploy-Key) bleiben
    step "MCP-Server entfernen"
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$MCP_UNIT" >/dev/null 2>&1 || true; rm -f "/etc/systemd/system/$MCP_UNIT.service"; systemctl daemon-reload 2>/dev/null || true; fi
    [ -n "$MCP_DIR" ] && [ "$(basename "$MCP_DIR")" = mcpvault ] || die "Ordner unklar – nichts gelöscht."
    rm -rf "${MCP_DIR:?}" "$MCP_DIR.new" "$MCP_DIR.old"
    if [ -f "$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf" ]; then
        rm -f "$MCP_NGINX_DIR/sites-enabled/ghostnode-mcp.conf" "$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    fi
    rm -f "$MCP_WEB_ENV"
    ok "Dienst, Code, nginx-Block und Schlüssel der Zentrale entfernt. Daten bleiben in $MCP_DATA (Vault-Klon, Tokens, Audit-Log, Deploy-Key) – wieder an: ghostnode mcp install"
}
cmd_mcp() {   # ghostnode mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) mcp_status ;;
        install|an) mcp_install ;;
        update) mcp_update || exit $? ;;
        token|tokens) mcp_token "${pos[1]:-liste}" "${pos[2]:-}" ;;
        liste) mcp_token liste ;;
        sperren) mcp_token sperren "${pos[1]:-}" ;;
        deploykey|deploy-key|schluessel) mcp_deploykey ;;
        remove|aus) mcp_remove ;;
        *) die "Aufruf: ghostnode mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]" ;;
    esac
}
# <<< gn-mcp

# >>> gn-versionen (Updater für die fest eingetragenen Werkzeuge – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/versionen_root_test.sh)
# „ghostnode versionen“: je Werkzeug installiert · fest eingetragen · neueste stabile Veröffentlichung · Sicherheitshinweis (eigene Umsetzung;
# Quellen nur die offiziellen: GitHub-Tags per „git ls-remote“, Release-Hinweise über die öffentliche GitHub-API, ghcr.io-Manifeste,
# phpmyadmin.net/version.json, getcomposer.org/versions, die SHA-256-/Signaturdateien der Veröffentlichungen).
# „ghostnode versionen update WERKZEUG|alle [--ja]“: neue Version UND ihre Prüfdaten aus der offiziellen Quelle holen und bestätigen
# (Mastodon: Digest des Multi-Arch-Index, selbst nachgerechnet · Mailcow: Commit des Tags · Pelican/Composer: offizielle Prüfsummendatei ·
# phpMyAdmin/Roundcube/rclone: SHA-256 + GPG-Signatur mit festem Fingerabdruck), Unterschied + Release-Hinweise zeigen, nur nach „ja“
# (Hauptversionen zusätzlich „hauptversion“, nie mit --ja), Backup vorher, dann die neuen Festlegungen nach $VER_FILE (0600 root) und
# den Update-Weg des Werkzeugs. Schlägt er fehl, gilt wieder die alte Datei.
# $VER_FILE wird NIE ausgeführt („source“): nur bekannte Variablen, nur gültige Formen, nur NEUER als das Script und im selben Kanal
# (stabil bleibt stabil) – sonst gelten die Werte oben im Script. Der Agent ruft täglich nur „versionen pruefen“ auf (installiert nie etwas).
VER_FILE=$CONF_DIR/versions.env
VER_STATE=/var/lib/ghostnode
VER_TMP=/var/tmp
VER_BACKUP_BIN=/usr/local/sbin/ghostnode-backup
VER_MAX_AGE=21600                         # „ghostnode check“: Zwischenspeicher höchstens 6 h alt
VER_OWNER_UID=0
VER_SELF=$(readlink -f "$0")
VER_TOOLS=(mastodon mailcow pelican-panel pelican-wings composer phpmyadmin roundcube rclone)
RCLONE_GPG_FPR=FBF737ECE9F8AB18604BD2AC93935E02FF3B54FA   # Nick Craig-Wood (rclone-Release-Schlüssel, signiert SHA256SUMS)
RCLONE_KEY_URL=https://keys.openpgp.org/vks/v1/by-fingerprint/$RCLONE_GPG_FPR   # es zählt allein der Fingerabdruck
VER_SEC_RE='GHSA-[0-9a-z]{4}-|CVE-[0-9]{4}-[0-9]+|[Ss]ecurity|[Ss]icherheit'

ver_say_err() { echo "  ${c_warn:-}⚠${c_0:-} $*" >&2; }
ver_name() {
    case "$1" in
        mastodon) echo "Mastodon" ;; mailcow) echo "Mailcow" ;; pelican-panel) echo "Pelican-Panel" ;; pelican-wings) echo "Pelican-Wings" ;;
        composer) echo "Composer (Panel)" ;; phpmyadmin) echo "phpMyAdmin" ;; roundcube) echo "Roundcube (Webmail)" ;; rclone) echo "rclone (Cloud-Kopie)" ;;
        *) return 1 ;;
    esac
}
ver_vars() {   # Variablen einer Festlegung – die erste ist immer die Version
    case "$1" in
        mastodon) echo MSTDN_VERSION MSTDN_DIGEST MSTDN_STREAMING_DIGEST ;;
        mailcow) echo MCOW_VERSION MCOW_COMMIT ;;
        pelican-panel) echo PEL_PANEL_VERSION PEL_PANEL_SHA256 ;;
        pelican-wings) echo PEL_WINGS_VERSION PEL_WINGS_SHA256_AMD64 PEL_WINGS_SHA256_ARM64 ;;
        composer) echo PEL_COMPOSER_VERSION PEL_COMPOSER_SHA256 ;;
        phpmyadmin) echo PMA_VERSION PMA_SHA256 ;;
        roundcube) echo RC_VERSION RC_SHA256 ;;
        rclone) echo RCLONE_VERSION RCLONE_SHA256_AMD64 RCLONE_SHA256_ARM64 ;;
        *) return 1 ;;
    esac
}
ver_val_re() {   # erlaubte Form je Variable (alles andere wird abgelehnt)
    case "$1" in
        MSTDN_VERSION|RCLONE_VERSION) echo '^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$' ;;
        PEL_PANEL_VERSION|PEL_WINGS_VERSION) echo '^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}(-(rc|beta|alpha)\.?[0-9]{1,3})?$' ;;
        MCOW_VERSION) echo '^20[0-9]{2}-[0-9]{2}[a-z]?$' ;;
        PEL_COMPOSER_VERSION|PMA_VERSION|RC_VERSION) echo '^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$' ;;
        MCOW_COMMIT) echo '^[0-9a-f]{40}$' ;;
        MSTDN_DIGEST|MSTDN_STREAMING_DIGEST) echo '^sha256:[0-9a-f]{64}$' ;;
        PEL_PANEL_SHA256|PEL_WINGS_SHA256_AMD64|PEL_WINGS_SHA256_ARM64|PEL_COMPOSER_SHA256|PMA_SHA256|RC_SHA256|RCLONE_SHA256_AMD64|RCLONE_SHA256_ARM64) echo '^[0-9a-f]{64}$' ;;
        *) return 1 ;;
    esac
}
ver_var_ok() { local re; re=$(ver_val_re "$1") || return 1; [[ "${2:-}" =~ $re ]]; }
ver_vervar() { local v; read -r v _ <<<"$(ver_vars "$1")"; echo "$v"; }
ver_cur() {   # aktueller Wert einer Variablen (Mastodon-Digests stecken in MSTDN_*IMAGE)
    case "$1" in
        MSTDN_DIGEST) echo "${MSTDN_IMAGE##*@}" ;;
        MSTDN_STREAMING_DIGEST) echo "${MSTDN_STREAMING_IMAGE##*@}" ;;
        *) echo "${!1:-}" ;;
    esac
}
ver_set() {   # ver_set VAR WERT – nur bekannte Variablen; Mastodon: Abbild aus Tag (MSTDN_VERSION, vorher gesetzt) + Digest
    ver_var_ok "$1" "$2" || return 1
    case "$1" in
        MSTDN_DIGEST) MSTDN_IMAGE="ghcr.io/mastodon/mastodon:$MSTDN_VERSION@$2" ;;
        MSTDN_STREAMING_DIGEST) MSTDN_STREAMING_IMAGE="ghcr.io/mastodon/mastodon-streaming:$MSTDN_VERSION@$2" ;;
        *) printf -v "$1" '%s' "$2" ;;
    esac
}
ver_pin() { local v; v=$(ver_vervar "$1") && echo "${!v:-}"; }
ver_pre() { [[ "${1:-}" =~ -(rc|beta|alpha) ]]; }
ver_norm() { local v=${1#v}; v=${v/-rc/~rc}; v=${v/-beta/~beta}; v=${v/-alpha/~alpha}; printf '%s' "${v//-/.}"; }
ver_gt() { dpkg --compare-versions "$(ver_norm "$1")" gt "$(ver_norm "$2")"; }
ver_is_major() {   # TOOL ALT NEU → 0 = neue Hauptversion (Mailcow zählt nach Datum: keine Hauptversionen)
    [ "$1" = mailcow ] && return 1
    local a=${2#v} b=${3#v}; [ "${a%%.*}" != "${b%%.*}" ]
}
ver_repo() {
    case "$1" in
        mastodon) echo mastodon/mastodon ;; mailcow) echo mailcow/mailcow-dockerized ;; pelican-panel) echo pelican-dev/panel ;;
        pelican-wings) echo pelican-dev/wings ;; composer) echo composer/composer ;; roundcube) echo roundcube/roundcubemail ;; rclone) echo rclone/rclone ;;
        *) return 1 ;;
    esac
}
ver_notes() {   # Link zu den Release-Hinweisen
    case "$1" in
        phpmyadmin) echo "https://www.phpmyadmin.net/files/$2/" ;;
        *) echo "https://github.com/$(ver_repo "$1")/releases/tag/$2" ;;
    esac
}
ver_kv() { [ -f "$1" ] || return 0; sed -n "s/^$2='\\([^']*\\)'\$/\\1/p" "$1" | tail -n 1; }   # nur lesen, nie ausführen
ver_installed() {   # installierte Version (leer = auf diesem Server nicht eingerichtet)
    local v=""
    case "$1" in
        mastodon) v=$(ver_kv "$MSTDN_CONF" MSTDN_INSTALLED) ;;
        mailcow) v=$(ver_kv "$MCOW_CONF" MCOW_INSTALLED) ;;
        pelican-panel) v=$(ver_kv "$PEL_CONF" PEL_PANEL_INSTALLED) ;;
        pelican-wings) v=$(ver_kv "$PEL_CONF" PEL_WINGS_INSTALLED) ;;
        composer) if [ -f "$PEL_CONF" ] && [ -f "$PEL_BIN/composer" ]; then
                      if [ "$(sha256sum "$PEL_BIN/composer" | awk '{print $1}')" = "$PEL_COMPOSER_SHA256" ]; then v=$PEL_COMPOSER_VERSION; else v=anders; fi
                  fi ;;
        phpmyadmin) v=$(ver_kv "$PMA_ENV" PMA_INSTALLED) ;;
        roundcube) [ "$(ver_kv "$MP_CONF" RCW_ON)" = 1 ] && v=$(ver_kv "$MP_CONF" RCW_INSTALLED) ;;
        rclone) [ -x "$CLOUD_BIN" ] && v=$("$CLOUD_BIN" version 2>/dev/null | head -n 1 | awk '$1=="rclone" {print $2}') ;;
    esac
    [[ "$v" =~ ^[A-Za-z0-9._-]{0,40}$ ]] || v=anders
    echo "$v"
}

# ---- Festlegungen aus $VER_FILE (beim Start; nie ausgeführt)
ver_overrides_load() {
    declare -gA VER_SCRIPT_PIN=() VER_OVR=() VER_OVR_NOTE=()
    VER_OVR_TOOLS=()
    local t k v line
    for t in "${VER_TOOLS[@]}"; do VER_SCRIPT_PIN[$t]=$(ver_pin "$t"); done
    [ -e "$VER_FILE" ] || [ -L "$VER_FILE" ] || return 0
    if [ -L "$VER_FILE" ] || [ ! -f "$VER_FILE" ] || [ "$(stat -c '%u %a' "$VER_FILE" 2>/dev/null)" != "$VER_OWNER_UID 600" ]; then
        ver_say_err "$VER_FILE gehört nicht root oder ist nicht 0600 – ignoriert, es gelten die Versionen im Script."; return 0
    fi
    local -A kv=()
    while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in ''|'#'*) continue ;; esac
        if [[ "$line" =~ ^([A-Z0-9_]{1,40})=\'([^\']{0,100})\'$ ]] && k=${BASH_REMATCH[1]} && v=${BASH_REMATCH[2]} && ver_var_ok "$k" "$v"; then kv[$k]=$v
        else ver_say_err "$VER_FILE: ungültige Zeile – ganze Datei ignoriert, es gelten die Versionen im Script."; return 0; fi
    done < "$VER_FILE"
    for t in "${VER_TOOLS[@]}"; do
        local vars n=0 have=0 nv sp
        read -r -a vars <<<"$(ver_vars "$t")"
        for k in "${vars[@]}"; do n=$((n + 1)); [ -n "${kv[$k]+x}" ] && have=$((have + 1)); done
        [ "$have" = 0 ] && continue
        if [ "$have" != "$n" ]; then VER_OVR_NOTE[$t]="unvollständig – ignoriert"; ver_say_err "$VER_FILE: $t unvollständig – ignoriert."; continue; fi
        nv=${kv[${vars[0]}]}; sp=${VER_SCRIPT_PIN[$t]}
        if ver_pre "$nv" && ! ver_pre "$sp"; then VER_OVR_NOTE[$t]="Vorabversion $nv, Script ist stabil – ignoriert"; ver_say_err "$VER_FILE: $t $nv ist eine Vorabversion, das Script ist stabil – ignoriert."; continue; fi
        if ! ver_gt "$nv" "$sp"; then VER_OVR_NOTE[$t]="$nv nicht neuer als das Script ($sp) – ignoriert"; continue; fi
        for k in "${vars[@]}"; do ver_set "$k" "${kv[$k]}"; VER_OVR[$k]=${kv[$k]}; done
        VER_OVR_TOOLS+=("$t")
    done
    return 0
}
ver_overrides_write() {   # alle aktiven Festlegungen atomar schreiben (0600 root), jede Zeile noch einmal geprüft
    local t k tmp
    [ -d "$(dirname "$VER_FILE")" ] || install -d -m 0750 "$(dirname "$VER_FILE")"
    tmp=$(mktemp "$VER_FILE.XXXXXX") || return 1
    chmod 600 "$tmp"
    {
        echo "# erzeugt von „ghostnode versionen update“ ($(date '+%Y-%m-%d %H:%M')) – wird nur gelesen, nie ausgeführt. Löschen = Versionen im Script."
        for t in "${VER_OVR_TOOLS[@]}"; do
            for k in $(ver_vars "$t"); do
                ver_var_ok "$k" "${VER_OVR[$k]:-}" || { rm -f "$tmp"; return 1; }
                printf "%s='%s'\n" "$k" "${VER_OVR[$k]}"
            done
        done
    } > "$tmp" || { rm -f "$tmp"; return 1; }
    mv -f "$tmp" "$VER_FILE"
}

# ---- Quellen (nur lesen)
ver_get() { curl -fsSL --proto '=https' --tlsv1.2 -m "${2:-20}" "$1"; }
ver_dl() { curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m "${3:-300}" -o "$2" "$1"; }
ver_git() { GIT_TERMINAL_PROMPT=0 git -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=20 "$@"; }
ver_candidates() {   # TOOL → Versionen, wie die offizielle Quelle sie nennt (eine je Zeile)
    local out
    case "$1" in
        phpmyadmin) out=$(ver_get "https://www.phpmyadmin.net/home_page/version.json" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["version"])' 2>/dev/null) || return 1 ;;
        composer) out=$(ver_get "https://getcomposer.org/versions" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["stable"][0]["version"])' 2>/dev/null) || return 1 ;;
        *) out=$(ver_git ls-remote --tags --refs "https://github.com/$(ver_repo "$1")" 2>/dev/null | awk '{sub("^refs/tags/", "", $2); print $2}') || return 1 ;;
    esac
    [ -n "$out" ] || return 1
    printf '%s\n' "$out"
}
ver_pick() {   # TOOL FESTGELEGT < Kandidaten → neueste gültige im selben Kanal (stabil; Vorabversionen nur, wenn schon eine festgelegt ist)
    local re c best=""
    re=$(ver_val_re "$(ver_vervar "$1")") || return 1
    while IFS= read -r c; do
        [[ "$c" =~ $re ]] || continue
        if ver_pre "$c" && ! ver_pre "$2"; then continue; fi
        if [ -z "$best" ] || ver_gt "$c" "$best"; then best=$c; fi
    done
    [ -n "$best" ] && echo "$best"
}
ver_security() {   # TOOL ALT NEU KANDIDATEN → ja | nein | unbekannt (Release-Hinweise aller Versionen zwischen ALT und NEU, höchstens 6)
    local repo c body unk=0 re list=()
    repo=$(ver_repo "$1") || { echo unbekannt; return 0; }
    re=$(ver_val_re "$(ver_vervar "$1")")
    while IFS= read -r c; do
        [[ "$c" =~ $re ]] || continue
        if ver_gt "$c" "$2" && ! ver_gt "$c" "$3"; then list+=("$c"); fi
    done <<<"$4"
    [ ${#list[@]} -gt 0 ] || list=("$3")
    mapfile -t list < <(printf '%s\n' "${list[@]}" | sort -r -V -u | head -n 6)
    for c in "${list[@]}"; do
        body=$(ver_get "https://api.github.com/repos/$repo/releases/tags/$c" | python3 -I -c 'import json,sys; print(json.load(sys.stdin).get("body") or "")' 2>/dev/null) || { unk=1; continue; }
        if grep -qE "$VER_SEC_RE" <<<"$body"; then echo ja; return 0; fi
    done
    [ "$unk" = 1 ] && echo unbekannt || echo nein
}

# ---- Prüfen + Zwischenspeicher (Zeile „Werkzeug|installiert|festgelegt|neueste|Update 0/1|Sicherheit|Hauptversion 0/1“ – „|“ statt Tab, damit leere Felder bleiben)
ver_scan() {   # → VER_ROWS; 0 = alle Quellen erreicht, 1 = mindestens eine nicht (kein Fehler für „check“)
    local t pin inst new sec maj upd cands bad=0
    VER_ROWS=()
    for t in "${VER_TOOLS[@]}"; do
        pin=$(ver_pin "$t"); inst=$(ver_installed "$t"); new=""; sec=-; maj=0; upd=0
        if cands=$(ver_candidates "$t") && new=$(ver_pick "$t" "$pin" <<<"$cands"); then
            if ver_gt "$new" "$pin"; then
                upd=1; sec=$(ver_security "$t" "$pin" "$new" "$cands")
                if ver_is_major "$t" "$pin" "$new"; then maj=1; fi
            fi
        else new=""; bad=1; fi
        VER_ROWS+=("$t|$inst|$pin|$new|$upd|$sec|$maj")
    done
    ver_cache_write
    return $bad
}
ver_cache_write() {   # $VER_STATE/versionen.tsv (für „check“) + versionen.json (für den Agent → status.json „available_updates“)
    local r t inst pin new upd sec maj first=1 tmp
    [ -d "$VER_STATE" ] || mkdir -p "$VER_STATE" 2>/dev/null || return 0
    printf '%s\n' "${VER_ROWS[@]}" > "$VER_STATE/versionen.tsv.tmp" && mv -f "$VER_STATE/versionen.tsv.tmp" "$VER_STATE/versionen.tsv"
    tmp=$VER_STATE/versionen.json.tmp
    {
        printf '{"checked":%s,"tools":[' "$(date +%s)"
        for r in "${VER_ROWS[@]}"; do
            IFS='|' read -r t inst pin new upd sec maj <<<"$r"
            [ "$first" = 1 ] || printf ','; first=0
            printf '{"tool":"%s","name":"%s","installed":"%s","pinned":"%s","newest":"%s","update":%s,"security":"%s","major":%s,"present":%s,"notes":"%s","cmd":"ghostnode versionen update %s"}' \
                "$t" "$(ver_name "$t")" "$inst" "$pin" "$new" "$([ "$upd" = 1 ] && echo true || echo false)" "$sec" \
                "$([ "$maj" = 1 ] && echo true || echo false)" "$([ -n "$inst" ] && echo true || echo false)" "$([ -n "$new" ] && ver_notes "$t" "$new")" "$t"
        done
        printf ']}\n'
    } > "$tmp" && chmod 644 "$tmp" && mv -f "$tmp" "$VER_STATE/versionen.json"
}
ver_cache_read() {   # → VER_ROWS aus dem Zwischenspeicher (Update neu gegen die aktuelle Festlegung bewertet); 1 = zu alt/fehlt
    local f=$VER_STATE/versionen.tsv r t inst pin new upd sec maj
    [ -f "$f" ] || return 1
    [ $(( $(date +%s) - $(stat -c %Y "$f" 2>/dev/null || echo 0) )) -lt "$VER_MAX_AGE" ] || return 1
    VER_ROWS=()
    while IFS='|' read -r t inst pin new upd sec maj; do
        ver_name "$t" >/dev/null 2>&1 || continue
        pin=$(ver_pin "$t"); inst=$(ver_installed "$t")
        if [ -n "$new" ] && ver_var_ok "$(ver_vervar "$t")" "$new" && ver_gt "$new" "$pin"; then upd=1; else upd=0; fi
        VER_ROWS+=("$t|$inst|$pin|$new|$upd|$sec|$maj")
    done < "$f"
    [ ${#VER_ROWS[@]} -gt 0 ]
}
ver_table() {
    local r t inst pin new upd sec maj hint
    printf '  %-22s %-14s %-24s %-16s %s\n' "Werkzeug" "installiert" "festgelegt" "neueste stabile" "Hinweis"
    for r in "${VER_ROWS[@]}"; do
        IFS='|' read -r t inst pin new upd sec maj <<<"$r"
        if [ -z "$new" ]; then hint="Quelle nicht erreichbar"
        elif [ "$upd" = 1 ]; then
            hint="Update: ghostnode versionen update $t"
            case "$sec" in ja) hint="Sicherheitsupdate · $hint" ;; unbekannt) hint="$hint (Sicherheit: unbekannt)" ;; esac
            [ "$maj" = 1 ] && hint="$hint · Hauptversion – Upgrade-Hinweise lesen"
        else hint="aktuell"; fi
        [ -n "$inst" ] && [ "$inst" != "$pin" ] && hint="$hint · installiert ≠ festgelegt → ghostnode update"
        [ -n "${VER_OVR_NOTE[$t]:-}" ] && hint="$hint · versions.env: ${VER_OVR_NOTE[$t]}"
        printf '  %-22s %-14s %-24s %-16s %s\n' "$(ver_name "$t")" "${inst:-–}" "$pin$([[ " ${VER_OVR_TOOLS[*]} " == *" $t "* ]] && echo ' (versions.env)')" "${new:-?}" "$hint"
    done
}
ver_check() {   # aus „ghostnode check“: Hinweis auf neuere stabile Versionen (Zwischenspeicher ≤ 6 h; offline kein Fehler)
    local r t inst pin new upd sec maj n=0
    for t in "${VER_OVR_TOOLS[@]}"; do ok "Eigene Festlegung aktiv: $(ver_name "$t") $(ver_pin "$t") ($VER_FILE)"; done
    VER_ROWS=()
    ver_cache_read || ver_scan >/dev/null 2>&1 || true
    if ! printf '%s\n' "${VER_ROWS[@]}" | awk -F'|' '$4 != "" {f=1} END {exit !f}'; then ok "Versionen: nicht geprüft (Quellen nicht erreichbar)"; return 0; fi
    for r in "${VER_ROWS[@]}"; do
        IFS='|' read -r t inst pin new upd sec maj <<<"$r"
        [ -n "$inst" ] && [ "$upd" = 1 ] || continue
        n=$((n + 1))
        warn "$([ "$sec" = ja ] && echo "Sicherheitsupdate: " || echo "Neuere Version: ")$(ver_name "$t") $pin → $new$([ "$maj" = 1 ] && echo " (Hauptversion)") – ghostnode versionen update $t"
    done
    [ "$n" = 0 ] && ok "Versionen: eingerichtete Werkzeuge auf der neuesten stabilen Version (ghostnode versionen)"
    return 0
}
ver_events() {   # Sicherheitsupdates einmal je Werkzeug + Version ins Ereignis-Log der Webseite (Stufe warn)
    local r t inst pin new upd sec maj seen=$VER_STATE/versionen-gemeldet
    { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/versionen.php" ]; } || return 0
    for r in "${VER_ROWS[@]}"; do
        IFS='|' read -r t inst pin new upd sec maj <<<"$r"
        [ -n "$inst" ] && [ "$upd" = 1 ] && [ "$sec" = ja ] || continue
        grep -qxF "$t $new" "$seen" 2>/dev/null && continue
        if ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/versionen.php" ereignis "$t" "$new" "$pin" ) >/dev/null 2>&1; then echo "$t $new" >> "$seen"; fi
    done
    return 0
}

# ---- Neue Version + Prüfdaten auflösen (→ VER_NEW[VAR]); jede Quelle wie im Installationsweg des Werkzeugs
ver_gpg() {   # ver_gpg ORDNER SCHLÜSSELDATEI FINGERABDRUCK gpg-Argumente… → 0 nur bei gültiger Signatur genau dieses Schlüssels
    local w=$1 key=$2 fpr=$3 gh st; shift 3
    command -v gpg >/dev/null 2>&1 || return 1
    gh=$(mktemp -d "$w/gnupg.XXXX"); chmod 700 "$gh"
    GNUPGHOME=$gh gpg -q --batch --import "$key" >/dev/null 2>&1 || true
    st=$(GNUPGHOME=$gh gpg --batch --status-fd 1 "$@" 2>/dev/null || true)
    grep -qE '^\[GNUPG:\] (BADSIG|ERRSIG|EXPKEYSIG|REVKEYSIG)' <<<"$st" && return 1
    awk -v fpr="$fpr" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==fpr || $NF==fpr) {f=1} END {exit !f}' <<<"$st"
}
ver_ghcr_digest() {   # REPO TAG ORDNER → Digest des Multi-Arch-Index (Header UND selbst nachgerechnet)
    local tok d
    tok=$(ver_get "https://ghcr.io/token?scope=repository:$1:pull" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["token"])' 2>/dev/null) && [ -n "$tok" ] || return 1
    ( umask 077; printf 'Authorization: Bearer %s\n' "$tok" > "$3/auth.h" )   # Anmeldung nie auf der Befehlszeile
    curl -fsSL --proto '=https' --tlsv1.2 -m 60 -H @"$3/auth.h" -H 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json' \
        -D "$3/h" -o "$3/m" "https://ghcr.io/v2/$1/manifests/$2" || return 1
    d=$(tr -d '\r' < "$3/h" | awk 'tolower($0) ~ /^docker-content-digest:/ {sub(/^[^:]*: */, ""); print}' | tail -n 1)
    [[ "$d" =~ ^sha256:[0-9a-f]{64}$ ]] || return 1
    [ "sha256:$(sha256sum "$3/m" | awk '{print $1}')" = "$d" ] || return 1
    grep -q '"manifests"' "$3/m" || return 1   # Index (amd64 + arm64), kein Einzel-Manifest
    echo "$d"
}
ver_resolve() {   # TOOL VERSION → VER_NEW[…] (bestätigt) oder 1 (nichts übernommen)
    local t=$1 v=$2 w rc=0 s a out c k
    declare -gA VER_NEW=()
    w=$(mktemp -d "$VER_TMP/ghostnode-ver.XXXXXX") || return 1
    VER_NEW[$(ver_vervar "$t")]=$v
    case "$t" in
        mastodon)
            s=$(ver_ghcr_digest mastodon/mastodon "$v" "$w") && VER_NEW[MSTDN_DIGEST]=$s || rc=1
            [ "$rc" = 0 ] && { s=$(ver_ghcr_digest mastodon/mastodon-streaming "$v" "$w") && VER_NEW[MSTDN_STREAMING_DIGEST]=$s || rc=1; } ;;
        mailcow)
            out=$(ver_git ls-remote --tags https://github.com/mailcow/mailcow-dockerized "refs/tags/$v" "refs/tags/$v^{}" 2>/dev/null) || rc=1
            c=$(awk -v p="refs/tags/$v^{}" '$2==p {print $1}' <<<"$out"); [ -n "$c" ] || c=$(awk -v p="refs/tags/$v" '$2==p {print $1}' <<<"$out")
            VER_NEW[MCOW_COMMIT]=$c ;;
        pelican-panel)
            ver_dl "https://github.com/pelican-dev/panel/releases/download/$v/checksum.txt" "$w/sum" 60 && ver_dl "https://github.com/pelican-dev/panel/releases/download/$v/panel.tar.gz" "$w/p" || rc=1
            if [ "$rc" = 0 ]; then s=$(sha256sum "$w/p" | awk '{print $1}'); grep -q "^$s " "$w/sum" && VER_NEW[PEL_PANEL_SHA256]=$s || rc=1; fi ;;
        pelican-wings)
            ver_dl "https://github.com/pelican-dev/wings/releases/download/$v/checksums.txt" "$w/sum" 60 || rc=1
            for a in AMD64 ARM64; do
                s=$(awk -v n="wings_linux_${a,,}" '$2==n {print $1}' "$w/sum" 2>/dev/null | head -n 1)
                VER_NEW[PEL_WINGS_SHA256_$a]=$s
            done ;;
        composer)
            ver_dl "https://getcomposer.org/download/$v/composer.phar.sha256sum" "$w/sum" 60 && ver_dl "https://getcomposer.org/download/$v/composer.phar" "$w/c" || rc=1
            if [ "$rc" = 0 ]; then s=$(sha256sum "$w/c" | awk '{print $1}'); [ "$(awk '{print $1; exit}' "$w/sum")" = "$s" ] && VER_NEW[PEL_COMPOSER_SHA256]=$s || rc=1; fi ;;
        phpmyadmin)
            a="phpMyAdmin-$v-all-languages.tar.gz"
            ver_dl "$PMA_URL/$v/$a" "$w/$a" && ver_dl "$PMA_URL/$v/$a.sha256" "$w/$a.sha256" 60 && ver_dl "$PMA_URL/$v/$a.asc" "$w/$a.asc" 60 && ver_dl "$PMA_KEYRING_URL" "$w/k" 60 || rc=1
            if [ "$rc" = 0 ]; then
                s=$(sha256sum "$w/$a" | awk '{print $1}')
                if [ "$(awk '{print $1; exit}' "$w/$a.sha256")" = "$s" ] && ver_gpg "$w" "$w/k" "$PMA_GPG_FPR" --verify "$w/$a.asc" "$w/$a"; then VER_NEW[PMA_SHA256]=$s; else rc=1; fi
            fi ;;
        roundcube)
            a="roundcubemail-$v-complete.tar.gz"
            ver_dl "$RC_URL/$v/$a" "$w/$a" && ver_dl "$RC_URL/$v/$a.asc" "$w/$a.asc" 60 || rc=1
            if [ "$rc" = 0 ]; then { ver_dl "$RC_KEY_URL" "$w/k" 60 || ver_dl "$RC_KEY_URL2" "$w/k" 60; } || rc=1; fi
            if [ "$rc" = 0 ]; then
                if ver_gpg "$w" "$w/k" "$RC_GPG_FPR" --verify "$w/$a.asc" "$w/$a"; then VER_NEW[RC_SHA256]=$(sha256sum "$w/$a" | awk '{print $1}'); else rc=1; fi
            fi ;;
        rclone)
            ver_dl "https://github.com/rclone/rclone/releases/download/$v/SHA256SUMS" "$w/sums" 60 && ver_dl "$RCLONE_KEY_URL" "$w/k" 60 || rc=1
            if [ "$rc" = 0 ] && ver_gpg "$w" "$w/k" "$RCLONE_GPG_FPR" --output "$w/plain" --decrypt "$w/sums"; then   # nur der signierte Text zählt
                for a in AMD64 ARM64; do VER_NEW[RCLONE_SHA256_$a]=$(awk -v n="rclone-$v-linux-${a,,}.zip" '$2==n {print $1}' "$w/plain" | head -n 1); done
            else rc=1; fi ;;
        *) rc=1 ;;
    esac
    rm -rf "$w"
    [ "$rc" = 0 ] || return 1
    for k in $(ver_vars "$t"); do ver_var_ok "$k" "${VER_NEW[$k]:-}" || return 1; done   # dieselben Formen wie beim Laden
    return 0
}

# ---- Update-Weg je Werkzeug (die vorhandenen Installationswege prüfen den Download noch einmal gegen die neue Festlegung)
ver_sub() { bash "$VER_SELF" "$@"; }   # eigener Lauf: liest die eben geschriebene $VER_FILE beim Start (geprüft), „set -e“ wirkt dort voll
ver_tool_update() {   # → 0 ok, sonst Fehler; VER_PINS_ONLY=1, wenn das Werkzeug hier nicht eingerichtet ist
    VER_PINS_ONLY=0
    if [ -z "$(ver_installed "$1")" ]; then VER_PINS_ONLY=1; return 0; fi
    case "$1" in
        mastodon) ver_sub mastodon update ;;
        mailcow) ver_sub mailcow update ;;
        pelican-panel|pelican-wings|composer) ver_sub pelican update ;;
        phpmyadmin) ver_sub pma update ;;
        roundcube) ver_sub mail webmail update ;;
        rclone) cloud_rclone_install ;;   # liefert Rückgabewerte statt „die“
        *) return 1 ;;
    esac
}
ver_tty() { [ -t 0 ]; }
ver_ask() { local a=""; read -r -p "  $1 " a || return 1; [ "$a" = "$2" ]; }
ver_update_one() {   # TOOL JA(0/1) ALLE(0/1) → 0 ok/aktuell/abgebrochen, 1 Fehler (alte Festlegung gilt)
    local t=$1 jaok=$2 multi=$3 pin new cands sec maj=0 k urc=0 had=0
    local -A oldv=() oldo=()
    pin=$(ver_pin "$t")
    step "$(ver_name "$t") – festgelegt: $pin"
    if ! cands=$(ver_candidates "$t") || ! new=$(ver_pick "$t" "$pin" <<<"$cands"); then warn "$(ver_name "$t"): offizielle Quelle nicht erreichbar – nichts geändert."; return 1; fi
    if ! ver_gt "$new" "$pin"; then ok "aktuell ($pin ist die neueste $(ver_pre "$pin" && echo Version || echo "stabile Version"))"; return 0; fi
    ver_is_major "$t" "$pin" "$new" && maj=1
    if [ "$maj" = 1 ] && [ "$multi" = 1 ]; then warn "$(ver_name "$t") $new ist eine neue Hauptversion – nie mit „alle“: einzeln mit ghostnode versionen update $t (vorher die Upgrade-Hinweise lesen: $(ver_notes "$t" "$new"))"; return 0; fi
    if ! ver_resolve "$t" "$new"; then fail "$(ver_name "$t") $new: Prüfdaten aus der offiziellen Quelle nicht bestätigt (Digest/Commit/Prüfsumme/Signatur) – nichts geändert."; return 1; fi
    sec=$(ver_security "$t" "$pin" "$new" "$cands")
    echo "  Neu: $new$([ "$sec" = ja ] && echo "  ${c_warn:-}⚠ Sicherheitsupdate laut Release-Hinweisen${c_0:-}")"
    for k in $(ver_vars "$t"); do echo "    $k: $(ver_cur "$k") → ${VER_NEW[$k]}"; done
    echo "  Release-Hinweise: $(ver_notes "$t" "$new")"
    if [ "$maj" = 1 ]; then
        echo "  ${c_warn:-}⚠ Hauptversion $pin → $new: vorher die Upgrade-Hinweise lesen (Migrationen, Mindestversionen, geänderte Einstellungen).${c_0:-}"
        ver_ask "Zum Bestätigen der Hauptversion „hauptversion“ eintippen:" hauptversion || { ok "abgebrochen – nichts geändert."; return 0; }
    fi
    if [ "$jaok" != 1 ] || [ "$maj" = 1 ]; then ver_ask "Übernehmen? „ja“ eintippen:" ja || { ok "abgebrochen – nichts geändert."; return 0; }; fi
    if [ "${VER_BACKUP_DONE:-0}" != 1 ]; then
        [ -x "$VER_BACKUP_BIN" ] || { fail "Backup nicht eingerichtet ($VER_BACKUP_BIN) – ohne Backup kein Update, nichts geändert."; return 1; }
        local brc=0; run_backup "$VER_BACKUP_BIN" || brc=$?
        case $brc in
            0) ok "Backup vor dem Update" ;;
            3) warn "Backup gespeichert – nur der Spiegel in die alte MySQL ist fehlgeschlagen. Update läuft weiter." ;;
            *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; fail "Backup fehlgeschlagen (Code $brc) – Update abgebrochen, nichts geändert."; return 1 ;;
        esac
        VER_BACKUP_DONE=1
    fi
    # neue Festlegung schreiben (alte Datei bleibt als .vorher, bis das Update durch ist)
    [ -f "$VER_FILE" ] && { cp -p "$VER_FILE" "$VER_FILE.vorher" && had=1 || { fail "$VER_FILE nicht sicherbar – nichts geändert."; return 1; }; }
    for k in $(ver_vars "$t"); do oldv[$k]=$(ver_cur "$k"); [ -n "${VER_OVR[$k]+x}" ] && oldo[$k]=${VER_OVR[$k]}; done
    for k in $(ver_vars "$t"); do ver_set "$k" "${VER_NEW[$k]}"; VER_OVR[$k]=${VER_NEW[$k]}; done
    [[ " ${VER_OVR_TOOLS[*]} " == *" $t "* ]] || VER_OVR_TOOLS+=("$t")
    if ver_overrides_write; then ok "Neue Festlegung gespeichert: $VER_FILE"
    else urc=1; fi
    [ "$urc" = 0 ] && { ver_tool_update "$t" || urc=$?; }
    if [ "$urc" = 0 ] && [ "$VER_PINS_ONLY" = 0 ] && [ "$(ver_installed "$t")" != "$new" ]; then urc=1; fi
    if [ "$urc" != 0 ]; then   # zurück: alte Datei + alte Werte in diesem Lauf
        if [ "$had" = 1 ]; then mv -f "$VER_FILE.vorher" "$VER_FILE"; else rm -f "$VER_FILE"; fi
        for k in $(ver_vars "$t"); do ver_set "$k" "${oldv[$k]}"; if [ -n "${oldo[$k]+x}" ]; then VER_OVR[$k]=${oldo[$k]}; else unset "VER_OVR[$k]"; fi; done
        [ -n "${oldo[$(ver_vervar "$t")]+x}" ] || { local keep=() x; for x in "${VER_OVR_TOOLS[@]}"; do [ "$x" = "$t" ] || keep+=("$x"); done; VER_OVR_TOOLS=("${keep[@]}"); }
        fail "$(ver_name "$t"): Update auf $new fehlgeschlagen – die alte Festlegung ($pin) gilt wieder. Was der Update-Weg schon getan hat, steht oben; das Backup von eben ist in /var/backups/ghostnode."
        return 1
    fi
    rm -f "$VER_FILE.vorher"
    if [ "$VER_PINS_ONLY" = 1 ]; then ok "$(ver_name "$t"): festgelegt auf $new – hier nicht eingerichtet, gilt bei der Einrichtung."
    else ok "$(ver_name "$t") ist jetzt auf $new"; fi
    return 0
}
ver_update_cmd() {   # ghostnode versionen update WERKZEUG|alle [--ja]
    local target=${1:-} jaok=${2:-0} t rc=0 tools=()
    ver_tty || die "„ghostnode versionen update“ nur im Terminal (von Hand) – nie aus dem Admin-Bereich, per Cron oder mit umgeleiteter Eingabe."
    case "$target" in
        alle|all) for t in "${VER_TOOLS[@]}"; do if [ -n "$(ver_installed "$t")" ]; then tools+=("$t"); fi; done
                  [ ${#tools[@]} -gt 0 ] || { ok "Keins der Werkzeuge ist hier eingerichtet – einzeln festlegen: ghostnode versionen update WERKZEUG"; return 0; } ;;
        '') die "Aufruf: ghostnode versionen update ${VER_TOOLS[*]// /|}|alle [--ja]" ;;
        *) ver_name "$target" >/dev/null 2>&1 || die "Unbekanntes Werkzeug: $target (möglich: ${VER_TOOLS[*]}, alle)"; tools=("$target") ;;
    esac
    VER_BACKUP_DONE=0
    for t in "${tools[@]}"; do ver_update_one "$t" "$jaok" "$([ "$target" = alle ] || [ "$target" = all ] && echo 1 || echo 0)" || rc=1; done
    ver_scan >/dev/null 2>&1 || true   # Zwischenspeicher (Admin → Server) auf den neuen Stand
    return $rc
}
cmd_versionen() {   # ghostnode versionen [liste|pruefen [--leise]|update WERKZEUG|alle [--ja]]
    local pos=() a jaok=0 leise=0
    for a in "${ARGS[@]}"; do case "$a" in --ja) jaok=1 ;; --leise) leise=1 ;; -*) die "Unbekannte Option: $a" ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-liste}" in
        liste|status|list) echo "Versionen der fest eingetragenen Werkzeuge (Quellen: offizielle Veröffentlichungen)"; ver_scan || true; ver_table
            echo "  Aktualisieren: ghostnode versionen update WERKZEUG|alle  (fragt nach „ja“, Backup vorher; eigene Festlegungen: $VER_FILE)" ;;
        pruefen|check)   # vom Agent (täglich): nur prüfen, nie installieren
            ver_scan || true; ver_events
            [ "$leise" = 1 ] || ver_table ;;
        update|aktualisieren) [ "$leise" = 0 ] || die "--leise gibt es nur bei „pruefen“."; ver_update_cmd "${pos[1]:-}" "$jaok" || exit 1 ;;
        *) die "Aufruf: ghostnode versionen [liste|pruefen|update WERKZEUG|alle [--ja]]  (Werkzeuge: ${VER_TOOLS[*]})" ;;
    esac
}
# <<< gn-versionen

# ---------------------------------------------------------------- Befehle
load_conf
detect_env
if [ -f "$CONF" ]; then apply_role; fi
ver_overrides_load   # eigene Festlegungen aus /etc/ghostnode/versions.env (nur geprüfte, neuere Werte bekannter Variablen – nie ausgeführt)
case "$CMD" in
    install)
        case "$ROLLE_OPT" in ''|panel|social) ;; *) die "Unbekannte Rolle: $ROLLE_OPT (möglich: --rolle=panel, --rolle=social)" ;; esac
        if [ "$ROLLE_OPT" = panel ] && [ -f "$CONF" ]; then pel_install || exit 1; exit 0; fi   # schon eingerichtet → nur das Panel dazu
        if [ "$ROLLE_OPT" = social ] && [ -f "$CONF" ]; then mstdn_install || exit 1; exit 0; fi   # schon eingerichtet → nur Mastodon dazu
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
        check_all || true
        summary ;;
    update)
        [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
        if [ "$AUTO_RUN" = 1 ] && ! signing_configured; then die "Automatisches Update ist aus: keine Signaturschlüssel eingerichtet ($UPDATE_SIGNERS). Von Hand: ghostnode update"; fi
        [ -n "${GN_UNSIGNED_WHY:-}" ] && [ -z "${GN_SELF_UPDATED:-}" ] && warn "$GN_UNSIGNED_WHY"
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
        want fw   && setup_firewall   # nur hinzufügen, nie zurücksetzen; fail2ban mit passender Protokollquelle
        scripts_sync || true          # eigene Skripte aus server/scripts
        { want web && want postfach; } && { setup_postbox || warn "Postfach: nicht eingerichtet – Details: $0 postfach status"; }   # 9.6: internes Postfach (vor Panel/Mastodon)
        { want web && want postfach && declare -F mp_update >/dev/null; } && { mp_update || true; }   # 9.6: Mail-Programme/Webmail – nur, wenn eingeschaltet (feste Roundcube-Version)
        if pel_installed; then ( pel_install ) || warn "Gameserver-Panel: Update übersprungen/fehlgeschlagen – Details: $0 pelican install"; fi   # nur wenn eingerichtet: feste Versionen, Backup vor Updates (eigene Subshell: Fehler stoppen das übrige Update nicht)
        if mstdn_installed; then ( mstdn_install ) || warn "Mastodon: Update übersprungen/fehlgeschlagen – Details: $0 mastodon install"; fi   # nur wenn eingerichtet: feste Abbilder, Backup vor Versionswechsel
        if mcow_installed; then ( mcow_install ) || warn "Mailcow: Update übersprungen/fehlgeschlagen – Details: $0 mailcow install"; fi
        ( zug_dbr_cleanup ) || true   # Datenbank-Root auf Zeit: abgelaufen → weg (zusätzlich zum Timer)
        if syl_installed; then ( syl_install ) || warn "Sylvan Club: Update übersprungen/fehlgeschlagen – Details: $0 sylvan status"; fi   # nur wenn eingerichtet: Pool, nginx (neue Anwendungen), Zertifikat   # nur wenn eingerichtet: fester Tag + Commit, Backup vor Versionswechsel, Stufe bleibt
        want fw && { ( if pel_installed; then pel_load; fi; fw_sync ) || warn "Firewall: eigene Regeln nicht vollständig angewendet – Details: $0 firewall status"; }   # 9.8: firewall.rules + Pelican-Ports (ufw + Docker-Kette)
        install_cli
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
    check)  [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; check_all || exit 1 ;;
    migrate) cmd_migrate ;;
    crons) cmd_crons ;;
    bericht|report) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_bericht ;;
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
    sso) sso_cmd ;;
    avatare|avatar|profilbilder) avs_cmd "${ARGS[0]:-status}" ;;   # 9.6: Profilbilder → Mastodon/Panel (Block „gn-avatar“)
    bann|banne) bann_cmd "${ARGS[0]:-status}" ;;   # 9.6: GhostNode-Bann → Mastodon (Block „gn-bann“)
    pma|phpmyadmin) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_pma; [ "${FAILS:-0}" -eq 0 ] || exit 1 ;;
    pelican|panel) cmd_pelican ;;
    mastodon|social) cmd_mastodon ;;
    cloud) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_cloud ;;
    versionen|versions) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_versionen ;;   # Block „gn-versionen“
    postfach|mailbox) cmd_postfach ;;
    mailcow) cmd_mailcow ;;
    sylvan|sylvanclub|woltlab|forum) cmd_sylvan ;;
    zugang|zugaenge|notzugang) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_zugang ;;   # Notzugang (Block „gn-zugang“): nur SSH-Schlüssel-Sitzung   # Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain (Block „gn-sylvan“)
    mail|mailserver) cmd_mail ;;
    firewall|fw) cmd_firewall ;;
    fdroid|f-droid) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_fdroid ;;
    socialapi|social-api|webcache) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_socialapi ;;
    mcp) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_mcp ;;   # MCP-Server für den Obsidian-Vault (Block „gn-mcp“)
    instagram|insta) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."; cmd_instagram ;;
    musik-login) [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"; cmd_musik_login ;;
    cli) install_cli; ok "Befehl angelegt: ghostnode → $(readlink -f "$0")"; echo "  Tab-Vervollständigung gilt ab der nächsten Anmeldung (oder sofort: source /etc/bash_completion.d/ghostnode)." ;;
    *) die "Unbekannter Befehl: $CMD – Hilfe: ghostnode help" ;;
esac
