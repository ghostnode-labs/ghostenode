# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-nextcloud: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Nextcloud (optional – „ghostnode nextcloud install“): offizielles Abbild „nextcloud“ (Docker Official Image, Variante apache), fest mit Tag UND
# Digest des Multi-Arch-Index (Stand 2026-12-08: 34.0.6 = Kanal „production/stable“ von Nextcloud; 35.0.3 ist „latest“, kommt mit dem nächsten
# Hauptversions-Schritt). Neue Version: Tags auf hub.docker.com/_/nextcloud (nur X.Y.Z-apache), Versionshinweise lesen (nextcloud.com/changelog),
# Digest holen: Token von https://auth.docker.io/token?service=registry.docker.io&scope=repository:library/nextcloud:pull, dann
# HEAD https://registry-1.docker.io/v2/library/nextcloud/manifests/<tag> (Accept: application/vnd.oci.image.index.v1+json) → docker-content-digest;
# NC_VERSION + NC_IMAGE ändern (höchstens EINE Hauptversion weiter), dann „ghostnode update“ (Backup + Sicherungspunkt + Rücknahme bei Fehlern).
# user_oidc (AGPL-3.0-or-later): Release-Archiv von github.com/nextcloud-releases/user_oidc, fest mit Version + SHA-256 (Stand 2026-12-08: 8.13.0,
# laut App-Store für Nextcloud 29–36). Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
NC_VERSION=34.0.6
NC_IMAGE=docker.io/library/nextcloud:34.0.6-apache@sha256:143c5910670b7364debbbbe99a82924d96dfe0a5fcc00c2c8639b366ffc4916c
NC_KV_IMAGE=docker.io/valkey/valkey:8.1.12-alpine@sha256:c3b7a10e8080c9de0c61791a78c791b293fa440e791d7b67bcd2be968f3446a7   # Valkey (BSD-3-Clause) statt Redis ≥ 7.4 (RSALv2/SSPL, nicht OSI)
NC_OIDC_APP_VERSION=8.13.0
NC_OIDC_APP_URL=https://github.com/nextcloud-releases/user_oidc/releases/download/v8.13.0/user_oidc-v8.13.0.tar.gz
NC_OIDC_APP_SHA256=6f13fa0477144a6812d8648626c64cee91807d1d0b60ca41424543086b9e2775
# Office (optional – „ghostnode nextcloud office an“): Collabora Online Development Edition (CODE, MPL-2.0) als eigener Container – NICHT die App
# „Built-in CODE Server“ (richdocumentscode: laut Hersteller nur für Tests, läuft als AppImage im PHP-Container). Abbild collabora/code (Docker Hub,
# offiziell von Collabora), fest mit Tag UND Digest des Multi-Arch-Index (Stand 2026-12-09: 26.04.6.2.1 = „latest“). Neue Version: Tags auf
# hub.docker.com/r/collabora/code (nur Zahlen-Tags wie 26.04.6.2.1), Digest wie bei NC_IMAGE (Token von auth.docker.io mit scope
# repository:collabora/code:pull, HEAD /v2/collabora/code/manifests/<tag> mit Accept application/vnd.docker.distribution.manifest.list.v2+json →
# docker-content-digest); NC_OFFICE_IMAGE ändern, dann „ghostnode update“ (richdocuments 11.x verlangt eine passende Collabora-Version: Hinweise in
# den Release-Notes von github.com/nextcloud/richdocuments lesen). richdocuments (Nextcloud Office, AGPL-3.0-or-later): Release-Archiv von
# github.com/nextcloud-releases/richdocuments, fest mit Version + SHA-256 (Stand 2026-12-09: 11.1.4, laut App-Store nur für Nextcloud 34;
# bei einem Nextcloud-Sprung 35 eine passende Version fest eintragen). Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
NC_OFFICE_IMAGE=docker.io/collabora/code:26.04.6.2.1@sha256:a2f5d4e88addd46033d8440f7a13b82f7e6fe444bf8c6b5a3eadc789f0b5342b
NC_OFFICE_APP_VERSION=11.1.4
NC_OFFICE_APP_URL=https://github.com/nextcloud-releases/richdocuments/releases/download/v11.1.4/richdocuments-v11.1.4.tar.gz
NC_OFFICE_APP_SHA256=11f9ddde12e799fb008050dc491e67739f11719667551fd9baf35d8d07f974f0

# >>> gn-nextcloud (☁️ Nextcloud auf cloud.<domain> – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/nextcloud_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): docs.nextcloud.com (Admin-Handbuch: reverse proxy, occ-Befehle,
# Hintergrundjobs/cron, Upgrade „nur eine Hauptversion je Schritt“, Härtung, files_external), github.com/nextcloud/docker (entrypoint.sh und
# .config/*.config.php der Variante 34/apache: Kopieren des Codes + „occ upgrade“ beim Start eines neueren Abbilds, REDIS_HOST,
# APACHE_DISABLE_REWRITE_IP, PHP_UPLOAD_LIMIT, APACHE_BODY_LIMIT) und das Release-Archiv user_oidc 8.13.0 (README, lib/Command/UpsertProvider.php,
# appinfo/routes.php: Weiterleitung /apps/user_oidc/code, soft_auto_provision, allow_multiple_user_backends, --clientsecret-env).
#   Adresse     eigene Subdomain cloud.<domain>
#   Betrieb     Docker Compose (offizielle, unveränderte Abbilder), Projekt „ghostnode-nextcloud“, Dienst ghostnode-nextcloud.service;
#               Variante „apache“ statt „fpm“: der nginx auf dem Host leitet nur weiter (TLS, Kopfzeilen) – die von Nextcloud gepflegten
#               Regeln (.htaccess: Sicherheits-Kopfzeilen, Rewrites, gesperrte Ordner) bleiben im Abbild und passen immer zur Version.
#               Bei „fpm“ müsste der Host-nginx Nextclouds lange, versionsabhängige nginx-Vorlage nachbauen und den Code-Ordner lesen.
#   Port        127.0.0.1:$NC_PORT → Apache im Container (nur lokal; nach außen nur nginx mit HTTPS)
#   Datenbank   eigene Datenbank + eigener Benutzer in der MariaDB des Hosts – angebunden über den Unix-Socket (/run/mysqld nur lesbar
#               eingehängt): kein Netzwerk-Port, die bind-address der MariaDB bleibt unverändert. Darum kein eigener PostgreSQL-Container.
#   Cache       eigener Valkey-Container (nur internes Netz, nur Cache/Sperren, nichts auf der Platte)
#   Dateien     /opt/ghostnode/nextcloud (Compose), $NC_DATA/html (Code + config.php + custom_apps), $NC_DATA/data (Daten – nie im
#               Web-Ordner), $NC_DATA/rollback (Sicherungspunkt vor Updates) – bleiben bei update/remove
#   Geheimnisse $NC_ENV (0600 root, einmal erzeugt): Datenbank-Passwort, Notfall-Admin, OIDC-Zugang. Nie in argv (außer den Wegwerf-
#               Passwörtern der allerersten Installation, die sofort ersetzt werden), nie im Protokoll, nie im Stand für die Webseite.
#   Anmeldung   „Mit GhostNode anmelden“ (user_oidc, fest eingetragen) gegen die OIDC der Webseite, App „nextcloud“, Recht cloud.access.
#               Kennung in Nextcloud = OIDC-„sub“ (feste Konto-Nummer der Webseite) – ein umbenanntes oder neu vergebenes GhostNode-Konto
#               bekommt nie die Dateien eines anderen; angezeigt wird der GhostNode-Name. Keine Gruppen, kein Admin über die Anmeldung;
#               soft_auto_provision aus → ein GhostNode-Konto kann nie ein vorhandenes lokales Konto (z. B. den Notfall-Admin) übernehmen.
#   Abgleich    alle 10 Minuten (ghostnode-nextcloud-sync.timer): Konten ohne cloud.access (oder gesperrt/gebannt) werden in Nextcloud
#               deaktiviert (App-Passwörter gelöscht), mit Recht wieder aktiviert – nur die, die der Abgleich selbst deaktiviert hat.
#   Notzugang   lokales Konto „$NC_ADMIN_NAME“ (Passwort einmal im Terminal + $NC_ADMIN_FILE, 0600): https://cloud.<domain>/login?direct=1
#   Grenze root ↔ Container: Der Container läuft ohne eigene User-Namespaces – www-data im Container (UID 33) ist www-data des Hosts. Darum
#               schreibt, kopiert, verschiebt oder ändert root NIE etwas unter $NC_DATA/html oder $NC_DATA/data (Ordner gehören UID 33; root würde
#               dort gelegten Links folgen). Alles darin läuft im Container als www-data (docker compose exec/run -u www-data); root arbeitet nur in
#               eigenen 0700-Ordnern ($NC_DATA/rollback, mktemp) und reicht Daten über stdin/stdout durch.
#   MariaDB     nicht der Socket der MariaDB selbst (root im Container = UID 0 → „unix_socket“-Anmeldung als MariaDB-root), sondern eine
#               Weiterleitung als eigener Systembenutzer gn-ncdb (socat, ghostnode-nextcloud-db.service) – MariaDB sieht nur gn-ncdb.
#   Nie 18+     Nextcloud ist ein normaler Bereich: keine NSFW-Verknüpfung, kein 18+-Schalter; Not-Aus/Alterssperren bleiben unberührt.
NC_DIR=${NC_DIR:-/opt/ghostnode/nextcloud}
NC_DATA=${NC_DATA:-/var/lib/ghostnode-nextcloud}
NC_CONF=${NC_CONF:-$CONF_DIR/nextcloud.conf}
NC_ENV=${NC_ENV:-$CONF_DIR/nextcloud.env}
NC_ADMIN_FILE=${NC_ADMIN_FILE:-$CONF_DIR/nextcloud-admin.txt}
NC_SP_ENV=${NC_SP_ENV:-$CONF_DIR/nextcloud-speicher.env}   # Zugang zum externen Speicher (eigener Sub-Account der Storage Box, 0600 root)
NC_HB_CRED=${NC_HB_CRED:-$CONF_DIR/nextcloud-hauptspeicher.cred}   # Zugang zum Hauptspeicher (SMB, eigener Sub-Account, 0600 root; Format von mount.cifs)
NC_HB_MNT=${NC_HB_MNT:-/mnt/gnnextcloud}                    # Einhängepunkt der Storage Box (Hauptspeicher); Daten in $NC_HB_MNT/ncdata
NC_STATE=${NC_STATE:-/var/lib/ghostnode/nextcloud.json}
NC_USAGE=${NC_USAGE:-$(dirname "$NC_STATE")/nextcloud-nutzung.json}   # Belegung + Summe der Quotas (vom 10-Minuten-Abgleich, 0640 root:Web) – keine Namen
NC_LOG=${NC_LOG:-/var/log/ghostnode-nextcloud.log}
NC_GRENZE=${NC_GRENZE:-$CONF_DIR/nextcloud-grenze.tsv}   # Zustand der harten Budget-Grenze (0600 root): Kopfzeile + je Konto „Kennung TAB ursprüngliche Quota TAB gesetzte Quota“
NC_UNIT=ghostnode-nextcloud
NC_PROJECT=ghostnode-nextcloud
NC_UNIT_DIR=${NC_UNIT_DIR:-/etc/systemd/system}
NC_NGINX_DIR=${NC_NGINX_DIR:-/etc/nginx}
NC_LE_LIVE=${NC_LE_LIVE:-/etc/letsencrypt/live}
NC_BACKUP_BIN=${NC_BACKUP_BIN:-/usr/local/sbin/ghostnode-backup}
NC_DB_SOCK=${NC_DB_SOCK:-/run/mysqld/mysqld.sock}          # Socket der Host-MariaDB (nur für root auf dem Host: Dumps, Benutzer anlegen)
NC_DBPROXY_DIR=${NC_DBPROXY_DIR:-/run/ghostnode-ncdb}        # Weiterleitung als gn-ncdb – nur dieser Ordner wird (nur lesbar) in den Container gehängt
NC_DBPROXY_USER=gn-ncdb
NC_PORT=${NC_PORT:-18120}
NC_SUBNET=${NC_SUBNET:-172.30.120.0/24}                    # festes Netz des Containers → genau ein vertrauter Proxy (Gateway .1)
NC_GW=${NC_GW:-172.30.120.1}
NC_DB_NAME=nextcloud
NC_DB_USER=nextcloud
NC_ADMIN_NAME=notfall-admin
NC_PROVIDER=ghostnode                                      # Kennung des OIDC-Anbieters in user_oidc
NC_UPLOAD=16G
# Office: ZWEI Server, Nextcloud nutzt immer nur EINEN (richdocuments: wopi_url): der eigene Collabora-Container „office“ (Standard, wenn „office an“) und der
# ERSATZ – die in Nextcloud eingebaute CODE (App richdocumentscode, Proxy <cloud>/custom_apps/richdocumentscode/proxy.php?req=). Der Ersatz bleibt installiert
# (Updates nur im App-Store-Fenster). „office ersatz“ schaltet von Hand um; der 10-Minuten-Abgleich (nc_office_watch) schaltet bei kaltem Container selbst.
# Container „office“ im selben Compose-Projekt, eigenes festes Netz. Collabora ruft Nextcloud über den Host-nginx zurück (WOPI, extra_hosts
# host-gateway); Nextcloud erreicht Collabora über docs.<domain> bzw. office.<domain> (öffentliche Adresse, HTTPS, Zertifikat wird geprüft – kein
# „allow_local_remote_servers“, kein disable_certificate_verification). wopi_allowlist = nur das Netz des Office-Containers.
NC_OFFICE_PORT=${NC_OFFICE_PORT:-18121}
NC_OFFICE_SUBNET=${NC_OFFICE_SUBNET:-172.30.121.0/24}
NC_OFFICE_GW=${NC_OFFICE_GW:-172.30.121.1}
NC_OFFICE_MEM=${NC_OFFICE_MEM:-3g}                          # Speichergrenze des Containers (RAM = Swap-Grenze: kein Auslagern)
NC_OFFICE_WAIT=${NC_OFFICE_WAIT:-45}                        # × 4 s: Start von Collabora (Schriften, Vorlagen)
NC_OFFICE_STATE=${NC_OFFICE_STATE:-$CONF_DIR/nextcloud-office.state}   # 0640 root: Wechsel-Zustand (Modus, Zähler, letzter Wechsel) – keine Geheimnisse
NC_OFFICE_STRIKES=${NC_OFFICE_STRIKES:-2}                   # so oft hintereinander ungesund (bzw. gesund beim Rückweg), bevor der Abgleich umschaltet
NC_OFFICE_HOLD=${NC_OFFICE_HOLD:-1800}                      # Flatterschutz: Mindestabstand zwischen zwei Wechseln in Sekunden (30 min)
NC_WAIT=${NC_WAIT:-90}                                     # × 2 s: Start des Containers (Code kopieren)
NC_WAIT_UP=${NC_WAIT_UP:-360}                              # × 5 s: Upgrade beim Start eines neuen Abbilds (bis 30 min)
# Apps, die nach außen telefonieren oder hier nichts nützen (US-Dienste, Nextcloud-Server, Wetter, App-Store-Hilfen) – aus; App-Store selbst aus
NC_APPS_OFF="nextcloud_announcements updatenotification survey_client support firstrunwizard recommendations weather_status app_api lookup_server_connector user_ldap"
# PHP-Namensräume dieser Apps – ihre Hintergrundjobs bleiben nach app:disable eingetragen und erzeugen sonst bei jedem Cron-Lauf eine Warnung
NC_APPS_OFF_NS="NextcloudAnnouncements UpdateNotification Survey_Client Support FirstRunWizard Recommendations WeatherStatus AppAPI LookupServerConnector User_LDAP"
NC_SYNC_STATE=${NC_SYNC_STATE:-$CONF_DIR/nextcloud-sync.json}   # 0600 root: vom Abgleich deaktivierte Konten (nur die werden wieder aktiviert)
NC_SYNC_MAX=${NC_SYNC_MAX:-25}                             # mehr Sperren auf einmal → nichts tun (Schutz bei einer fehlerhaften Antwort der Webseite)
NC_BK_MARK=${NC_BK_MARK:-$(dirname "$NC_STATE")/nc-backup-wartung}   # Wartung kam vom Backup (nach --off gelöscht)
NC_CONF_VARS=(NC_HOST NC_INSTALLED NC_IMAGE_RUN NC_PREV_IMAGE NC_PREV_VERSION NC_READY NC_SSO NC_SSO_AUTO NC_MAIL NC_SPEICHER NC_DATA_BACKUP NC_OIDC_APP NC_PUSH NC_APPSTORE_BIS NC_OFFICE NC_OFFICE_HOST NC_OFFICE_APP NC_HAUPTSPEICHER NC_HB_HOST NC_HB_USER NC_HB_SMB NC_HB_APPDATA NC_HB_ALT NC_HB_BUDGET NC_HB_GRENZE NC_AUFBEWAHRUNG)
NC_ENV_VARS=(NC_DB_PASS NC_ADMIN_PASS NC_OIDC_CLIENT_ID NC_OIDC_SECRET)

nc_installed() { [ -f "$NC_CONF" ]; }
nc_load() {
    # shellcheck source=/dev/null
    if [ -f "$NC_CONF" ] && conf_source_ok "$NC_CONF"; then . "$NC_CONF"; fi
    if [ ! -f "$NC_CONF" ] && [ -n "${NC_WANT_HOST:-}" ]; then NC_HOST=$NC_WANT_HOST; fi   # --domain= nur beim ersten Einrichten
    NC_HOST=${NC_HOST:-cloud.${DOMAIN:-example.org}}
    NC_OFFICE=${NC_OFFICE:-0}; NC_OFFICE_APP=${NC_OFFICE_APP:-}; NC_OFFICE_HOST=${NC_OFFICE_HOST:-office.${DOMAIN:-example.org}}
    [ "$NC_OFFICE" = 1 ] || NC_OFFICE=0
    NC_READY=${NC_READY:-0}; NC_SSO=${NC_SSO:-0}; NC_SSO_AUTO=${NC_SSO_AUTO:-1}; NC_MAIL=${NC_MAIL:-0}; NC_SPEICHER=${NC_SPEICHER:-0}; NC_DATA_BACKUP=${NC_DATA_BACKUP:-0}; NC_PUSH=${NC_PUSH:-0}; NC_APPSTORE_BIS=${NC_APPSTORE_BIS:-0}
    [[ "$NC_APPSTORE_BIS" =~ ^[0-9]{1,12}$ ]] || NC_APPSTORE_BIS=0
    NC_IMAGE_RUN=${NC_IMAGE_RUN:-$NC_IMAGE}
    case "${NC_AUFBEWAHRUNG:-}" in an|aus) ;; *) NC_AUFBEWAHRUNG='' ;; esac   # Löschfristen: an = selbst setzen (Neuinstallation), leer = Bestand (nie von selbst)
    [ "${NC_HAUPTSPEICHER:-}" = storagebox ] || NC_HAUPTSPEICHER=lokal
    NC_HB_HOST=${NC_HB_HOST:-}; NC_HB_USER=${NC_HB_USER:-}; NC_HB_SMB=${NC_HB_SMB:-3.1.1}; NC_HB_APPDATA=${NC_HB_APPDATA:-}; NC_HB_ALT=${NC_HB_ALT:-0}
    [[ "${NC_HB_BUDGET:-}" =~ ^[1-9][0-9]{0,17}$ ]] || NC_HB_BUDGET=''   # Cloud-Budget in Bytes (leer = ganze Box)
    case "${NC_HB_GRENZE:-}" in an|aus) ;; *) NC_HB_GRENZE='' ;; esac   # harte Grenze: leer = an, sobald ein Budget gesetzt ist
    # Werte landen in Mount-Unit, Compose und Prüfbefehlen – auch aus der eigenen Datei nur in strenger Form (sonst leer → Befehle brechen ab)
    [[ "$NC_HB_HOST" =~ ^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$ ]] && [[ "$NC_HB_HOST" != *..* ]] || NC_HB_HOST=''
    [[ "$NC_HB_USER" =~ ^u[0-9]{3,12}-sub[0-9]{1,4}$ ]] || NC_HB_USER=''
    [[ "$NC_HB_SMB" =~ ^3\.(0|0\.2|1\.1)$ ]] || NC_HB_SMB=3.1.1
    [[ "$NC_HB_APPDATA" =~ ^appdata_[a-z0-9]{6,40}$ ]] || NC_HB_APPDATA=''
    [ "$NC_HB_ALT" = 1 ] || NC_HB_ALT=0
    return 0
}
nc_store_open() { [ "${NC_APPSTORE_BIS:-0}" -gt "$(date +%s)" ]; }   # App-Store-Fenster gerade offen?
nc_net_val() { { [ "${NC_PUSH:-0}" = 1 ] || nc_store_open; } && echo true || echo false; }   # has_internet_connection: Push ODER offenes App-Store-Fenster
nc_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$NC_CONF" "${NC_CONF_VARS[@]}"; chmod 640 "$NC_CONF"; }
nc_dc() { docker compose -p "$NC_PROJECT" -f "$NC_DIR/docker-compose.yml" "$@"; }
nc_x() { if [ "${NC_OFFLINE:-0}" = 1 ]; then nc_dc run --rm --no-deps -T "$@"; else nc_dc exec -T "$@"; fi; }   # Befehl im Container (Erstinstallation: Wegwerf-Container ohne Netz)
nc_occ() { nc_x -u www-data app php occ "$@"; }
nc_run_log() { ( umask 077; "$@" >>"$NC_LOG" 2>&1 ); }   # Ausgaben nur ins Protokoll (0600, auch wenn es neu entsteht), nicht auf den Bildschirm
nc_quiet() { "$@" >/dev/null 2>&1; }   # Befehle, deren Ausgabe Geheimnisse enthalten könnte (files_external:import, user_oidc:provider): nirgends hin
# occ mit Geheimnissen: die ganze Befehlszeile geht als JSON über stdin an einen kleinen PHP-Starter im Container, der $_SERVER['argv'] setzt
# und Nextclouds console.php lädt (genau das macht die Datei „occ“). In /proc/<pid>/cmdline steht nur der Starter – nie ein Passwort.
# Argumente der Form --name=@VAR werden erst im JSON durch den Wert der Umgebungsvariable VAR ersetzt (auch python sieht nur den Platzhalter).
NC_OCC_STDIN_PHP='$s = json_decode((string)stream_get_contents(STDIN), true);
if (!is_array($s) || !isset($s["a"]) || !is_array($s["a"])) { fwrite(STDERR, "Eingabe ungueltig\n"); exit(2); }
$_SERVER["argv"] = $argv = array_merge(["occ"], array_map("strval", $s["a"])); $_SERVER["argc"] = $argc = count($argv);
require "/var/www/html/console.php";'
nc_occ_secret() {   # nc_occ_secret ARG… (Geheimnisse als --name=@VAR, Wert in der Umgebung) → occ im Container, nichts davon in argv
    python3 -I -c 'import json,os,re,sys
a=[]
for x in sys.argv[1:]:
    m=re.fullmatch(r"(--[a-z-]+=)@([A-Z][A-Z0-9_]*)", x)
    a.append(m.group(1) + os.environ[m.group(2)] if m else x)
print(json.dumps({"a": a}))' "$@" | nc_x -u www-data -w /var/www/html app php -r "$NC_OCC_STDIN_PHP"
}
nc_img_ok() { [[ "${1:-}" =~ ^[a-z0-9.-]+(/[a-z0-9._-]+)+:[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$ ]]; }
nc_pins_ok() {   # Abbilder mit Tag UND Digest, Version passt zum Tag, user_oidc mit Version + SHA-256 – sonst wird nichts installiert
    local p bad=0
    for p in "$NC_IMAGE" "$NC_KV_IMAGE"; do nc_img_ok "$p" || { echo "  ✖ Abbild nicht fest eingetragen (Tag + Digest nötig): ${p:-leer}" >&2; bad=1; }; done
    [[ "${NC_VERSION:-}" =~ ^[0-9]{2,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ NC_VERSION ungültig: ${NC_VERSION:-leer}" >&2; bad=1; }
    [[ "$NC_IMAGE" == *"/nextcloud:$NC_VERSION-apache@sha256:"* ]] || { echo "  ✖ Nextcloud-Abbild passt nicht zu NC_VERSION=$NC_VERSION (Variante apache)" >&2; bad=1; }
    [[ "${NC_OIDC_APP_VERSION:-}" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ NC_OIDC_APP_VERSION ungültig" >&2; bad=1; }
    [[ "${NC_OIDC_APP_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || { echo "  ✖ NC_OIDC_APP_SHA256 ungültig (64 Hex-Zeichen nötig)" >&2; bad=1; }
    [[ "${NC_OIDC_APP_URL:-}" == "https://github.com/nextcloud-releases/user_oidc/releases/download/v$NC_OIDC_APP_VERSION/user_oidc-v$NC_OIDC_APP_VERSION.tar.gz" ]] \
        || { echo "  ✖ NC_OIDC_APP_URL passt nicht zur Version $NC_OIDC_APP_VERSION" >&2; bad=1; }
    nc_img_ok "${NC_OFFICE_IMAGE:-}" && [[ "${NC_OFFICE_IMAGE:-}" == docker.io/collabora/code:* ]] || { echo "  ✖ Office-Abbild nicht fest eingetragen (collabora/code mit Tag + Digest nötig): ${NC_OFFICE_IMAGE:-leer}" >&2; bad=1; }
    [[ "${NC_OFFICE_APP_VERSION:-}" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ NC_OFFICE_APP_VERSION ungültig" >&2; bad=1; }
    [[ "${NC_OFFICE_APP_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || { echo "  ✖ NC_OFFICE_APP_SHA256 ungültig (64 Hex-Zeichen nötig)" >&2; bad=1; }
    [[ "${NC_OFFICE_APP_URL:-}" == "https://github.com/nextcloud-releases/richdocuments/releases/download/v${NC_OFFICE_APP_VERSION:-}/richdocuments-v${NC_OFFICE_APP_VERSION:-}.tar.gz" ]] \
        || { echo "  ✖ NC_OFFICE_APP_URL passt nicht zur Version $NC_OFFICE_APP_VERSION" >&2; bad=1; }
    return $bad
}
nc_host_ok() {   # gültige Subdomain, nicht die Hauptdomain
    [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ] && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]
}
nc_major() { printf '%s' "${1%%.*}"; }
nc_ver_lt() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n1)" = "$1" ]; }
nc_step_ok() {   # nc_step_ok VON NACH → 0 gleich oder erlaubter Schritt (höchstens eine Hauptversion, nie zurück); Grund in NC_STEP_WHY
    local from=$1 to=$2
    NC_STEP_WHY=''
    [ "$from" = "$to" ] && return 0
    if nc_ver_lt "$to" "$from"; then NC_STEP_WHY="Nextcloud $from ist neuer als die feste Version $to – zurück geht nie (nur über ein Backup)."; return 1; fi
    if [ "$(nc_major "$to")" -gt $(( $(nc_major "$from") + 1 )) ]; then
        NC_STEP_WHY="Von $from nach $to wären mehr als eine Hauptversion – Nextcloud erlaubt nur einen Schritt: zuerst die neueste $(( $(nc_major "$from") + 1 )).x fest eintragen und updaten."
        return 1
    fi
    return 0
}

# ---- Geheimnisse ($NC_ENV): nur über diese Funktionen; Werte nie als Programm-Argument
nc_env_get() { [ -f "$NC_ENV" ] || return 0; sed -n "s/^$1='\\(.*\\)'\$/\\1/p" "$NC_ENV" | tail -n 1; }
nc_env_set() {   # nc_env_set SCHLÜSSEL=WERT … (Shell-Funktion – kein neuer Prozess, nichts in argv)
    local NC_DB_PASS NC_ADMIN_PASS NC_OIDC_CLIENT_ID NC_OIDC_SECRET kv k
    for k in "${NC_ENV_VARS[@]}"; do printf -v "$k" '%s' "$(nc_env_get "$k")"; done
    for kv in "$@"; do k=${kv%%=*}; case " ${NC_ENV_VARS[*]} " in *" $k "*) printf -v "$k" '%s' "${kv#*=}" ;; *) die "Unbekannter Schlüssel $k" ;; esac; done
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$NC_ENV" "${NC_ENV_VARS[@]}" ); chmod 600 "$NC_ENV"; chown root:root "$NC_ENV" 2>/dev/null || true
}
nc_env_ensure() {   # fehlende Passwörter erzeugen (vorhandene bleiben)
    local db adm
    db=$(nc_env_get NC_DB_PASS); adm=$(nc_env_get NC_ADMIN_PASS)
    [[ "$db" =~ ^[A-Za-z0-9]{32,}$ ]] || db=$(rand 40)
    [[ "$adm" =~ ^[A-Za-z0-9]{24,}$ ]] || adm=$(rand 32)
    nc_env_set NC_DB_PASS="$db" NC_ADMIN_PASS="$adm"
}
# config.php-Werte mit Geheimnissen: JSON über stdin in eine Datei IM Container (0600, sofort gelöscht) → „occ config:import“
nc_cfg_import() {   # stdin: {"system": {…}} → 0 ok
    nc_dc exec -T -u www-data app sh -c 'umask 077; f=$(mktemp); cat > "$f"; php occ config:import "$f"; r=$?; rm -f "$f"; exit $r'
}
nc_json() { python3 -I -c "$1"; }
nc_set() { nc_run_log nc_occ config:system:set "$@" </dev/null; }   # nur Werte OHNE Geheimnis (stehen in argv)
nc_set_neu() {   # nur setzen, wenn noch nichts eingetragen ist (eigene Werte der Besitzerin bleiben)
    local k=$1; shift
    nc_occ config:system:get "$k" </dev/null >/dev/null 2>&1 && return 0
    nc_set "$k" "$@"
}
# ---- 🧹 Löschfristen für Papierkorb und Versionen (Nextcloud-Doku config.sample.php: trashbin_/versions_retention_obligation; nur gelesen)
NC_RET_PAPIER='30, 60'    # ≥ 30 Tage, spätestens nach 60 Tagen endgültig weg
NC_RET_VERS='auto, 180'   # älter als 180 Tage weg, jüngere dünnt Nextcloud wie bisher aus; benannte Versionen bleiben
nc_ret_setzen() {
    nc_set_neu trashbin_retention_obligation --value="$NC_RET_PAPIER" && nc_set_neu versions_retention_obligation --value="$NC_RET_VERS"
}
nc_ret_wert() { nc_occ config:system:get "$1" </dev/null 2>/dev/null; }   # Rückgabe ≠ 0 = nichts eingetragen
nc_ret_fehlt() { ! nc_ret_wert trashbin_retention_obligation >/dev/null || ! nc_ret_wert versions_retention_obligation >/dev/null; }
nc_ret_sql() {   # nc_ret_sql papier|versionen PRÄFIX JETZT → SQL: Anzahl und Bytes dessen, was die Frist sofort löschen würde (lokaler Speicher)
    local t="${2}filecache"
    case "$1" in
        papier) printf "SELECT COUNT(*), COALESCE(SUM(GREATEST(size,0)),0) FROM %s WHERE path LIKE 'files_trashbin/files/%%' AND path NOT LIKE 'files_trashbin/files/%%/%%' AND name REGEXP '[.]d[0-9]+\$' AND CAST(SUBSTRING_INDEX(name,'.d',-1) AS UNSIGNED) < %s;\n" "$t" "$(($3 - 60 * 86400))" ;;
        versionen) printf "SELECT COUNT(*), COALESCE(SUM(GREATEST(size,0)),0) FROM %s WHERE path LIKE 'files_versions/%%' AND name REGEXP '[.]v[0-9]+\$' AND CAST(SUBSTRING_INDEX(name,'.v',-1) AS UNSIGNED) < %s;\n" "$t" "$(($3 - 180 * 86400))" ;;
    esac
}
nc_ret_zahl() {   # nc_ret_zahl papier|versionen → „N Einträge, GRÖSSE“ oder „nicht ermittelbar“
    local pre out n b
    pre=$(nc_ret_wert dbtableprefix) || pre=oc_
    [[ "$pre" =~ ^[A-Za-z0-9_]{0,20}$ ]] || { echo 'nicht ermittelbar'; return 0; }
    out=$(nc_ret_sql "$1" "$pre" "$(date +%s)" | mysql --protocol=socket -uroot -N "$NC_DB_NAME" 2>/dev/null) || out=''
    read -r n b <<<"$out" || true
    [[ "${n:-}" =~ ^[0-9]+$ ]] && [[ "${b:-}" =~ ^[0-9]+$ ]] || { echo 'nicht ermittelbar'; return 0; }
    echo "$n Einträge, $(numfmt --to=iec --suffix=B "$b" 2>/dev/null || echo "$b Bytes")"
}
nc_ret_status() {
    local p v
    p=$(nc_ret_wert trashbin_retention_obligation) || p=''
    v=$(nc_ret_wert versions_retention_obligation) || v=''
    echo "🧹 GhostCloud – Löschfristen"
    echo "  Papierkorb: ${p:-keine eigene (Nextcloud-Standard: 30 Tage, danach nur bei Platzmangel)}"
    echo "  Versionen:  ${v:-keine eigene (Nextcloud-Standard: ausdünnen, nichts wird allein wegen des Alters gelöscht)}"
    if [ -z "$p" ] || [ -z "$v" ]; then
        echo "  „ghostnode nextcloud aufbewahrung einrichten“ würde beim nächsten Lauf endgültig löschen:"
        [ -n "$p" ] || echo "    Papierkorb (älter als 60 Tage): $(nc_ret_zahl papier)"
        [ -n "$v" ] || echo "    Versionen (älter als 180 Tage, höchstens – benannte bleiben): $(nc_ret_zahl versionen)"
    fi
}
nc_ret_cmd() {   # ghostnode nextcloud aufbewahrung [status|einrichten|aus] [--ja]
    local sub=${1:-status} ja=${YES:-0} a k w ans
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    case "$sub" in status|einrichten|aus) ;; *) die "Aufruf: ghostnode nextcloud aufbewahrung [status|einrichten|aus] [--ja] – 🧹 Löschfristen für Papierkorb und Dateiversionen" ;; esac
    nc_installed || die "Nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    nc_occ status </dev/null >/dev/null 2>&1 || die "Nextcloud antwortet nicht (occ) – ghostnode nextcloud status"
    case "$sub" in
        status) nc_ret_status ;;
        einrichten)
            nc_ret_status
            if nc_ret_fehlt; then
                echo "  ⚠ Gelöschte Dateien und alte Versionen lassen sich danach nicht zurückholen (höchstens aus einem früheren Backup)."
                if [ "$ja" != 1 ]; then
                    [ -t 0 ] || die "Bestätigen: im Terminal ausführen oder --ja angeben – nichts verändert."
                    read -r -p "  Löschfristen einschalten? Tippe LÖSCHEN: " ans; [ "$ans" = LÖSCHEN ] || die "Abgebrochen – nichts verändert."
                fi
                nc_ret_setzen || die "Löschfristen nicht (vollständig) gesetzt – Protokoll: $NC_LOG"
                ok "Löschfristen gesetzt: Papierkorb „$NC_RET_PAPIER“, Versionen „$NC_RET_VERS“ (vorhandene eigene Werte blieben)"
            else ok "Beide Fristen sind schon eingetragen – nichts verändert."; fi
            NC_AUFBEWAHRUNG=an; nc_save ;;
        aus)
            for k in trashbin_retention_obligation:"$NC_RET_PAPIER" versions_retention_obligation:"$NC_RET_VERS"; do
                w=$(nc_ret_wert "${k%%:*}") || continue
                if [ "$w" = "${k#*:}" ]; then nc_run_log nc_occ config:system:delete "${k%%:*}" </dev/null || die "${k%%:*} nicht entfernt – Protokoll: $NC_LOG"
                else warn "${k%%:*} = „$w“ ist ein eigener Wert – bleibt."; fi
            done
            NC_AUFBEWAHRUNG=aus; nc_save
            ok "Löschfristen aus – es gilt der Nextcloud-Standard (bereits Gelöschtes kommt nicht zurück)" ;;
    esac
}
nc_cfg_fp() {   # Fingerabdruck der Grundwerte von config.php (Werte nie ausgegeben) – ändert config:import sie, ist etwas schiefgegangen
    local k v out=''
    for k in instanceid passwordsalt secret datadirectory dbname dbtype; do
        v=$(nc_occ config:system:get "$k" </dev/null 2>/dev/null) || return 1
        [ -n "$v" ] || return 1
        out+="$k=$v;"
    done
    printf '%s' "$out" | sha256sum | cut -c1-64
}
nc_cfg_secret() {   # nc_cfg_secret SCHLÜSSEL (stdin: {"system": {…}} mit Geheimnis) → 0 übernommen und geprüft; sonst config.php zurück + 1
    # Kopie von config.php: im Container als www-data gelesen, von root nur in den eigenen 0700-Ordner geschrieben; zurück ebenso im Container
    local rb=$NC_DATA/rollback bak before after
    install -d -m 0700 "$rb"; bak=$rb/config.php.vor-import
    before=$(nc_cfg_fp) || { warn "config.php: Grundwerte nicht lesbar – nichts geändert."; return 1; }
    ( umask 077; nc_dc exec -T -u www-data app cat /var/www/html/config/config.php </dev/null > "$bak" ) 2>>"$NC_LOG"
    [ -s "$bak" ] || { rm -f "$bak"; warn "config.php nicht lesbar – nichts geändert."; return 1; }
    if nc_run_log nc_cfg_import && after=$(nc_cfg_fp) && [ "$after" = "$before" ] && [ -n "$(nc_occ config:system:get "$1" </dev/null 2>/dev/null)" ]; then
        rm -f "$bak"; return 0
    fi
    nc_run_log nc_dc exec -T -u www-data app sh -c 'umask 027; cat > /var/www/html/config/config.php.gn-zurueck && mv -f /var/www/html/config/config.php.gn-zurueck /var/www/html/config/config.php' < "$bak" \
        || warn "config.php konnte nicht zurückgesetzt werden – Kopie: $bak"
    [ -f "$bak" ] && rm -f "$bak"
    warn "config:import hat config.php nicht wie erwartet geändert (Schlüssel $1 fehlt oder Grundwerte verändert) – config.php zurückgesetzt."
    return 1
}

# ---- Dateien, die das Script schreibt (Text auf stdout – so prüfbar)
nc_extra_hosts() {   # die Webseite (OIDC) über den nginx des Hosts erreichen – ohne Umweg über die öffentliche IP (Hairpin-NAT)
    [[ "${DOMAIN:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || return 0
    printf '\n    extra_hosts:\n      - "%s:host-gateway"' "$DOMAIN"
}
nc_ports() {   # Port nur, wenn die Einrichtung fertig und geprüft ist (NC_READY=1) – vorher ist Nextcloud nur aus dem Container erreichbar
    [ "${NC_READY:-0}" = 1 ] && printf "    ports:\n      - '127.0.0.1:%s:80'" "$NC_PORT"
    return 0
}
nc_dbproxy_unit_text() {   # MariaDB-Weiterleitung als gn-ncdb: der Container sieht nie den echten Socket (dort meldet unix_socket UID 0 als root an)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Nextcloud ↔ MariaDB: Socket-Weiterleitung als eigener Benutzer $NC_DBPROXY_USER (nie root)
[Unit]
Description=Nextcloud: Weiterleitung zur MariaDB (ohne root)
After=mariadb.service
Wants=mariadb.service

[Service]
User=$NC_DBPROXY_USER
Group=$NC_DBPROXY_USER
RuntimeDirectory=$(basename "$NC_DBPROXY_DIR")
RuntimeDirectoryMode=0755
RuntimeDirectoryPreserve=yes
ExecStart=/usr/bin/socat UNIX-LISTEN:$NC_DBPROXY_DIR/mysqld.sock,fork,unlink-early,mode=0666 UNIX-CONNECT:$NC_DB_SOCK
Restart=always
RestartSec=2
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
ReadWritePaths=$NC_DBPROXY_DIR
RestrictAddressFamilies=AF_UNIX
CapabilityBoundingSet=
AmbientCapabilities=
LockPersonality=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
SystemCallArchitectures=native

[Install]
WantedBy=multi-user.target
EOF
}
nc_app_net() {   # Erstinstallation (NC_OFFLINE=1): gar kein Netz – niemand erreicht den Web-Installer; MariaDB geht über den eingehängten Socket
    if [ "${NC_OFFLINE:-0}" = 1 ]; then printf '    network_mode: none'; return 0; fi
    nc_ports; [ "${NC_READY:-0}" = 1 ] && echo
    printf '    networks: [nc_front, nc_internal]\n    depends_on: [redis]'; nc_extra_hosts
}
nc_office_on() { [ "${NC_OFFICE:-0}" = 1 ] && [ "${NC_OFFLINE:-0}" != 1 ]; }   # Office-Container im Compose? (nie in der netzlosen Erstinstallation)
nc_office_service() {   # Collabora-Container (nur wenn Office an ist) – Text auf stdout, sonst nichts
    nc_office_on || return 0
    cat <<EOF
  office:
    image: $NC_OFFICE_IMAGE
    restart: always
    environment:
      aliasgroup1: 'https://$NC_HOST:443'
      server_name: '$NC_OFFICE_HOST'
      dictionaries: 'de_DE en_US'
      DONT_GEN_SSL_CERT: '1'
      extra_params: '$(nc_office_params)'
    # Fähigkeiten laut Datei-Fähigkeiten der Programme im Abbild (coolforkit-caps: CHOWN, FOWNER, SYS_CHROOT; MKNOD sicherheitshalber für die Jails).
    # Keine Sperre für neue Rechte: die Datei-Fähigkeiten der Programme würden damit wirkungslos. Mehr Rechte gibt es nicht (coolmount fällt auf coolforkit-caps zurück).
    cap_drop: [ALL]
    cap_add: [CHOWN, FOWNER, SYS_CHROOT, MKNOD]
    mem_limit: $NC_OFFICE_MEM
    memswap_limit: $NC_OFFICE_MEM
    ports:
      - '127.0.0.1:$NC_OFFICE_PORT:9980'
    networks: [office_net]
    extra_hosts:
      - "$NC_HOST:host-gateway"
    healthcheck:
      test: ['CMD', '/usr/bin/coolwsd', '--probe', '--use-env-vars']   # wie im Abbild (das Abbild hat keine Shell)
      interval: 30s
      timeout: 10s
      retries: 3
      start_period: 120s
EOF
}
nc_office_network() {
    nc_office_on || return 0
    cat <<EOF
  office_net:
    ipam:
      config:
        - subnet: $NC_OFFICE_SUBNET
          gateway: $NC_OFFICE_GW
EOF
}
# coolwsd-Optionen (als --o:<Schlüssel>=<Wert>; Quelle: coolwsd.xml und coolwsd 26.04 aus dem Abbild, Schlüssel dort geprüft – „extra_params“ hängt das
# Abbild über --use-env-vars an die Befehlszeile): TLS macht der Host-nginx; Admin-Konsole aus (ohne Benutzername wäre sie ohnehin aus – kein Passwort
# nötig); Willkommens-Dialog und Update-Hinweis im Editor aus; fetch_update_check=0 (coolwsd.xml.in, Zweig distro/collabora/co-25.04: „Every number of hours will fetch latest version data“; in wsd/COOLWSD.cpp
# wird nur bei > 0 geprüft) = der Server fragt nicht bei Collabora nach neuen Versionen; nur Warnungen ins Protokoll. Rückfragen an rating.collaboraonline.com (Willkommens-,
# Feedback-, Update-Seite im Editor) macht der BROWSER der Nutzer; ganz abschalten geht in Collabora nur mit home_mode.enable (dann höchstens 20
# Verbindungen/10 Dokumente und nur für private Nutzung vorgesehen) – darum aus.
nc_office_params() { printf '%s' '--o:ssl.enable=false --o:ssl.termination=true --o:admin_console.enable=false --o:welcome.enable=false --o:allow_update_popup=false --o:fetch_update_check=0 --o:logging.level=warning'; }
nc_hb_on() { [ "${NC_HAUPTSPEICHER:-lokal}" = storagebox ]; }   # liegt der Datenordner auf der Storage Box?
nc_data_volumes() {   # Datenordner im Container (/srv/ncdata): lokal ODER Storage Box (nie ein Ordner, den Docker selbst anlegt) + Vorschau-Cache lokal
    if ! nc_hb_on; then printf '      - %s:/srv/ncdata' "$NC_DATA/data"; return 0; fi
    printf '      - type: bind\n        source: %s\n        target: /srv/ncdata\n        bind:\n          create_host_path: false\n' "$NC_HB_MNT/ncdata"
    printf '      - type: bind\n        source: %s\n        target: /srv/ncdata/%s\n        bind:\n          create_host_path: false' "$NC_DATA/data/$NC_HB_APPDATA" "$NC_HB_APPDATA"
}
nc_compose_yml() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Nextcloud ${NC_RUN_VERSION:-$NC_VERSION} auf $NC_HOST (nicht von Hand ändern; wird bei install/update neu geschrieben)
# Port nur an 127.0.0.1 – von außen nur über nginx (HTTPS). Daten: $NC_DATA (bleiben bei update/remove). Keine Geheimnisse in dieser Datei.
name: $NC_PROJECT
services:
  app:
    image: $NC_IMAGE_RUN
    restart: always
    environment:
$([ "${NC_OFFLINE:-0}" = 1 ] || printf '      REDIS_HOST: nc-redis')
      APACHE_DISABLE_REWRITE_IP: '1'
      PHP_UPLOAD_LIMIT: '$NC_UPLOAD'
      PHP_MEMORY_LIMIT: '1024M'
      APACHE_BODY_LIMIT: '0'
$(nc_app_net)
    security_opt: ['no-new-privileges:true']
    cap_drop: [ALL]
    cap_add: [CHOWN, DAC_OVERRIDE, FOWNER, SETUID, SETGID, NET_BIND_SERVICE, KILL, AUDIT_WRITE]   # Einstieg (rsync --chown, su) + Apache (Port 80, Kinder)
    volumes:
      - $NC_DATA/html:/var/www/html
$(nc_data_volumes)
      - $NC_DBPROXY_DIR:/run/mysqld:ro
  redis:
    image: $NC_KV_IMAGE
    restart: always
    user: '999:999'
    read_only: true
    security_opt: ['no-new-privileges:true']
    cap_drop: [ALL]
    command: ['valkey-server', '--save', '', '--appendonly', 'no']
    networks:
      nc_internal:
        aliases: [nc-redis]
    healthcheck:
      test: ['CMD', 'valkey-cli', 'ping']
$(nc_office_service)
networks:
  nc_front:
    ipam:
      config:
        - subnet: $NC_SUBNET
          gateway: $NC_GW
  nc_internal:
    internal: true
$(nc_office_network)
EOF
}
nc_unit_text() {
    local aft='' req='' pre=''
    if nc_hb_on; then   # Hauptspeicher auf der Storage Box: ohne eingehängte Box startet Nextcloud NIE (sonst schriebe es in den leeren lokalen Ordner)
        aft=" $(nc_hb_unit)"
        req=$'\n'"BindsTo=$(nc_hb_unit)"$'\n'"RequiresMountsFor=$NC_HB_MNT"
        pre=$'\n'"ExecStartPre=$(nc_hb_check_cmd)"
    fi
    cat <<EOF
# erzeugt von ghostnode-root.sh – Nextcloud (Docker Compose, Projekt $NC_PROJECT)
[Unit]
Description=Nextcloud $NC_HOST (GhostNode)
After=docker.service network-online.target mariadb.service $NC_UNIT-db.service$aft
Requires=docker.service $NC_UNIT-db.service
Wants=network-online.target$req

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$NC_DIR$pre
ExecStart=/usr/bin/docker compose -p $NC_PROJECT -f $NC_DIR/docker-compose.yml up -d --remove-orphans
ExecStop=/usr/bin/docker compose -p $NC_PROJECT -f $NC_DIR/docker-compose.yml down
TimeoutStartSec=1800
TimeoutStopSec=180

[Install]
WantedBy=multi-user.target
EOF
}
nc_cron_service_text() {   # Hintergrundjobs: cron.php im laufenden Container (statt AJAX-Cron), alle 5 Minuten über den Timer
    cat <<EOF
# erzeugt von ghostnode-root.sh – Nextcloud-Hintergrundjobs (cron.php im Container, Benutzer www-data)
[Unit]
Description=Nextcloud-Hintergrundjobs ($NC_HOST)
After=$NC_UNIT.service
Requisite=$NC_UNIT.service

[Service]
Type=oneshot
UMask=0077
ExecStart=/usr/bin/docker compose -p $NC_PROJECT -f $NC_DIR/docker-compose.yml exec -T -u www-data app php -f /var/www/html/cron.php
TimeoutStartSec=1800
EOF
}
nc_sync_service_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Abgleich Recht cloud.access → Nextcloud-Konten (deaktivieren/aktivieren)
[Unit]
Description=Nextcloud: Zugang mit der Webseite abgleichen ($NC_HOST)
After=$NC_UNIT.service
Requisite=$NC_UNIT.service

[Service]
Type=oneshot
UMask=0077
ExecStart=${NC_GHOSTNODE_BIN:-/usr/local/bin/ghostnode} nextcloud sync auto
TimeoutStartSec=600
EOF
}
nc_sync_timer_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – alle 10 Minuten Zugang abgleichen
[Unit]
Description=Nextcloud: Zugang alle 10 Minuten abgleichen

[Timer]
OnBootSec=7min
OnUnitActiveSec=10min
AccuracySec=1min
Unit=$NC_UNIT-sync.service

[Install]
WantedBy=timers.target
EOF
}
nc_cron_timer_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – alle 5 Minuten Nextcloud-Hintergrundjobs
[Unit]
Description=Nextcloud-Hintergrundjobs alle 5 Minuten

[Timer]
OnBootSec=5min
OnUnitActiveSec=5min
AccuracySec=30s
Unit=$NC_UNIT-cron.service

[Install]
WantedBy=timers.target
EOF
}
nc_nginx_proxy() {
    echo "        proxy_pass http://127.0.0.1:$NC_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header X-Forwarded-Host \$host;"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_redirect off;"
    echo "        proxy_buffering off;"
    echo "        proxy_request_buffering off;   # große Uploads direkt durchreichen (kein Zwischenspeicher auf der Platte von nginx)"
    echo "        proxy_max_temp_file_size 0;"
    echo "        proxy_read_timeout 3600s;"
    echo "        proxy_send_timeout 3600s;"
}
# nginx: eigene Fassung nach dem Admin-Handbuch („Reverse proxy“). Sicherheits-Kopfzeilen (X-Content-Type-Options, X-Frame-Options, Referrer-Policy,
# X-Robots-Tag, X-Permitted-Cross-Domain-Policies) setzt Nextcloud selbst (.htaccess + PHP) – nginx ergänzt nur HSTS (Nextcloud prüft ≥ 180 Tage),
# damit keine Kopfzeile doppelt kommt. Ohne fertige Einrichtung (NC_READY) antwortet 443 nur mit 503: der Web-Installer ist nie erreichbar.
nc_nginx_conf() {   # nc_nginx_conf TLS(0|1) BEREIT(0|1)
    local tls=$1 ready=${2:-0} cert=$NC_LE_LIVE/$NC_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Nextcloud $NC_HOST (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $NC_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Nextcloud: HTTPS-Zertifikat fehlt noch (ghostnode nextcloud install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $NC_HOST;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"; echo "    ssl_session_tickets off;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    access_log /var/log/nginx/ghostnode-nextcloud.access.log;"; echo "    error_log /var/log/nginx/ghostnode-nextcloud.error.log error;"
    echo "    client_max_body_size $NC_UPLOAD;"
    echo "    client_body_timeout 3600s;"
    echo "    client_body_buffer_size 512k;"
    echo "    keepalive_timeout 70;"
    if [ "$ready" != 1 ]; then
        echo "    location / { default_type text/plain; return 503 \"Nextcloud wird eingerichtet (ghostnode nextcloud install).\"; }"
        echo "}"; return 0
    fi
    echo "    location = /.well-known/carddav { return 301 https://\$host/remote.php/dav/; }"
    echo "    location = /.well-known/caldav { return 301 https://\$host/remote.php/dav/; }"
    echo "    location / {"
    nc_nginx_proxy
    echo "    }"
    echo "}"
}
# Adresse (NC_OFFICE_HOST): docs.<domain> (GhostDocs), solange GhostPad nicht (mehr) dort läuft, sonst office.<domain>; umstellen mit
# „ghostnode nextcloud office umziehen“. War dort früher GhostPad, liegen dessen Weiterleitungen + /blob/ im SELBEN server-Block (docs_old_locations).
# nginx für Collabora: nur die Pfade, die Nextcloud-Office braucht (Oberfläche /browser, Erkennung /hosting/*, WebSockets /cool/…);
# alles andere 404. Admin-Konsole (/browser/dist/admin, /cool/adminws) und Zahlen (/cool/getMetrics) sind von außen gesperrt (zusätzlich in Collabora aus).
# Keine eigenen X-Frame-Options/CSP-Kopfzeilen: Collabora setzt frame-ancestors selbst auf die eingetragene Nextcloud – nginx ergänzt nur HSTS.
nc_office_proxy() {
    echo "        proxy_pass http://127.0.0.1:$NC_OFFICE_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$http_host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
}
nc_office_nginx_conf() {   # nc_office_nginx_conf TLS(0|1)
    local tls=$1 h=$NC_OFFICE_HOST cert=$NC_LE_LIVE/$NC_OFFICE_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Nextcloud Office (Collabora) $h (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $h;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Office: HTTPS-Zertifikat fehlt noch (ghostnode nextcloud office an).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $h;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"; echo "    ssl_session_tickets off;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    access_log /var/log/nginx/ghostnode-nextcloud-office.access.log;"; echo "    error_log /var/log/nginx/ghostnode-nextcloud-office.error.log error;"
    echo "    client_max_body_size 100m;"
    echo "    # gesperrt: Admin-Konsole und Zahlen (länger als die erlaubten Pfade darunter → gewinnen)"
    echo "    location ^~ /browser/dist/admin { return 404; }"
    echo "    location ^~ /cool/adminws { return 404; }"
    echo "    location ^~ /cool/getMetrics { return 404; }"
    echo "    location ~ ^/cool/(convert-to|extract-|transform-|render-search-result) {   # Umwandlungsdienst nur intern"
    echo "        allow $NC_SUBNET; allow 127.0.0.1; deny all;"
    nc_office_proxy
    echo "    }"
    echo "    location ^~ /browser {"; nc_office_proxy; echo "    }"
    echo "    location ^~ /hosting/discovery {"; nc_office_proxy; echo "    }"
    echo "    location ^~ /hosting/capabilities {"; nc_office_proxy; echo "    }"
    echo "    location ~ ^/cool/.+/ws\$ {   # WebSocket der Bearbeitung"
    nc_office_proxy
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"Upgrade\";"
    echo "        proxy_read_timeout 36000s;"
    echo "    }"
    echo "    location /cool/ {   # Hochladen/Herunterladen/Vorschau"
    nc_office_proxy
    echo "        proxy_read_timeout 3600s;"
    echo "    }"
    if declare -F docs_old_host >/dev/null && [ "$(docs_old_host)" = "$h" ]; then ( docs_load; docs_old_locations ); fi   # früher GhostPad
    echo "    location = / { return 302 https://$NC_HOST/apps/files/; }   # Collabora hat keine Startseite: Dateien in GhostCloud"
    echo "    location / { return 404; }"
    echo "}"
}
nc_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Datenbank + config/ + App-Liste (Wartungsmodus nur während des Dumps)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Nextcloud: Datenbank (Wartungsmodus während des Dumps),
# config/ (nextcloud-config.tar.gz) + Einstellungen + App-Liste. Der Datenordner $NC_DATA/data ist NICHT dabei (groß) – außer mit NC_DATA_BACKUP='1' in $NC_CONF
# und nur, solange er lokal liegt (Hauptspeicher Storage Box: Dateien nur durch die Snapshots der Box gesichert).
if [ -f $NC_CONF ] && [ -f $NC_DIR/docker-compose.yml ]; then
    NC_BK_DC="docker compose -p $NC_PROJECT -f $NC_DIR/docker-compose.yml"
    # Wartung nur für den Dump. War sie schon an (z. B. über die Werkzeuge der Zentrale), bleibt sie an – außer die Marke zeigt, dass ein
    # früheres, abgebrochenes Backup sie eingeschaltet hat: dann beendet dieses Backup sie wieder.
    NC_BK_MARK=$NC_BK_MARK; NC_BK_MM=0
    if [ -e "\$NC_BK_MARK" ] || ! \$NC_BK_DC exec -T -u www-data app php occ maintenance:mode 2>/dev/null | grep -q "currently enabled"; then
        : > "\$NC_BK_MARK"; if \$NC_BK_DC exec -T -u www-data app php occ maintenance:mode --on >/dev/null 2>&1; then NC_BK_MM=1; else rm -f "\$NC_BK_MARK"; fi
    fi
    { mysqldump --protocol=socket -uroot --single-transaction --default-character-set=utf8mb4 $NC_DB_NAME > "\$W/nextcloud-datenbank.sql" \\
      && [ -s "\$W/nextcloud-datenbank.sql" ] && gzip -f "\$W/nextcloud-datenbank.sql"; } \\
        || { echo "Nextcloud-Backup: Datenbank-Dump fehlgeschlagen" >&2; NC_BACKUP_FEHLER=1; }
    [ "\$NC_BK_MM" = 1 ] && { \$NC_BK_DC exec -T -u www-data app php occ maintenance:mode --off >/dev/null 2>&1 && rm -f "\$NC_BK_MARK" || echo "Nextcloud: Wartungsmodus nicht beendet – ghostnode nextcloud occ maintenance:mode --off" >&2; }
    \$NC_BK_DC exec -T -u www-data app php occ app:list --output=json > "\$W/nextcloud-apps.json" 2>/dev/null || true
    # config/ und Daten liest www-data im Container (root folgt nie Links in Ordnern von www-data); root schreibt nur ins Arbeitsverzeichnis
    { \$NC_BK_DC exec -T -u www-data app tar -czf - -C /var/www/html config > "\$W/nextcloud-config.tar.gz" && [ -s "\$W/nextcloud-config.tar.gz" ]; } \\
        || { echo "Nextcloud-Backup: config/ fehlgeschlagen" >&2; NC_BACKUP_FEHLER=1; }
    tar -czf "\$W/nextcloud-einstellungen.tar.gz" -C $CONF_DIR $(basename "$NC_CONF") $(basename "$NC_ENV") \\
        || { echo "Nextcloud-Backup: Einstellungen fehlgeschlagen" >&2; NC_BACKUP_FEHLER=1; }
    if grep -q "^NC_DATA_BACKUP='1'" $NC_CONF && ! grep -q "^NC_HAUPTSPEICHER='storagebox'" $NC_CONF; then   # Daten auf der Storage Box: nur deren Snapshots
        \$NC_BK_DC exec -T -u www-data app tar --warning=no-file-changed -czf - -C /srv/ncdata . > "\$W/nextcloud-daten.tar.gz" || { echo "Nextcloud-Backup: Datenordner fehlgeschlagen" >&2; NC_BACKUP_FEHLER=1; }
    fi
fi
EOF
}

# ---- Schritte der Einrichtung
nc_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    nc_pins_ok || die "Nextcloud ist nicht fest eingetragen (NC_* oben im Modul: Tag + sha256-Digest, user_oidc Version + SHA-256) – nichts installiert."
    nc_host_ok "$NC_HOST" || die "Ungültige Adresse für Nextcloud: $NC_HOST (eigene Subdomain, z. B. cloud.${DOMAIN:-example.org} – nicht die Hauptdomain)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    [ "${FRONT:-nginx}" = nginx ] || die "Nextcloud braucht nginx vorne (Rolle mit nginx)."
    [ "$HAS_SYSTEMD" = 1 ] || die "Nextcloud braucht systemd (Dienst + Timer für die Hintergrundjobs)."
    [ -S "$NC_DB_SOCK" ] || die "MariaDB-Socket $NC_DB_SOCK fehlt – Nextcloud nutzt die MariaDB dieses Servers (zuerst: $0 install mit Datenbank)."
    mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1 </dev/null || die "MariaDB antwortet nicht als root über den Socket – Nextcloud braucht eine eigene Datenbank dort."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Die offiziellen Nextcloud-Abbilder gibt es hier nur für amd64/arm64." ;; esac
    local mem free; mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${NC_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    install -d -m 0755 "$(dirname "$NC_DATA")"
    free=$(df -Pm "$(dirname "$NC_DATA")" 2>/dev/null | awk 'NR==2{print $4}' || echo 0)
    [ "${mem:-0}" -ge 1900 ] || warn "Nur ${mem:-?} MB RAM – Nextcloud braucht meist ≥ 2 GB (läuft, aber langsam)."
    [ "${free:-0}" -ge 20480 ] || warn "Nur $(( ${free:-0} / 1024 )) GB frei unter $(dirname "$NC_DATA") – für Dateien sind ≥ 20 GB empfohlen."
    return 0
}
nc_docker() {   # Docker CE wie beim Gameserver-Panel/Mastodon (gleiche Paketquelle) + Compose-Plugin
    if declare -F mstdn_docker >/dev/null; then mstdn_docker; return 0; fi
    pel_docker
    docker compose version >/dev/null 2>&1 || apt-get install -y -qq docker-compose-plugin >/dev/null 2>&1 || die "Docker Compose ließ sich nicht installieren."
}
nc_files() {   # Ordner + Compose-Datei (Code/Daten gehören www-data im Abbild: UID 33)
    install -d -m 0750 "$NC_DIR"
    install -d -m 0700 "$NC_DATA" "$NC_DATA/rollback"
    install -d -m 0750 -o 33 -g 33 "$NC_DATA/html"
    install -d -m 0770 -o 33 -g 33 "$NC_DATA/data"
    local tmp; tmp=$(mktemp "$NC_DIR/.compose.XXXXXX")
    nc_compose_yml > "$tmp"; chmod 640 "$tmp"; mv "$tmp" "$NC_DIR/docker-compose.yml"
}
nc_dbproxy() {   # Socket-Weiterleitung als gn-ncdb (socat) – vor dem ersten Start des Containers
    command -v socat >/dev/null 2>&1 || apt-get install -y -qq socat >/dev/null 2>&1 || die "socat ließ sich nicht installieren (Weiterleitung zur MariaDB)."
    svc_user "$NC_DBPROXY_USER"
    local f="$NC_UNIT_DIR/$NC_UNIT-db.service" i
    if ! [ -f "$f" ] || ! cmp -s <(nc_dbproxy_unit_text) "$f"; then nc_dbproxy_unit_text > "$f"; chmod 644 "$f"; systemctl daemon-reload; systemctl restart "$NC_UNIT-db" 2>/dev/null || true; fi
    systemctl enable --now "$NC_UNIT-db" >/dev/null 2>&1 || true
    for i in $(seq 1 15); do [ -S "$NC_DBPROXY_DIR/mysqld.sock" ] && break; sleep 1; done
    [ -S "$NC_DBPROXY_DIR/mysqld.sock" ] || die "MariaDB-Weiterleitung startet nicht (journalctl -u $NC_UNIT-db)."
    ok "MariaDB für Nextcloud nur über die Weiterleitung als $NC_DBPROXY_USER ($NC_DBPROXY_DIR) – nie der Socket der MariaDB selbst"
}
nc_db_pw() {   # nc_db_pw PASSWORT – Datenbank + Benutzer anlegen bzw. Passwort setzen (SQL nur über stdin; nur Buchstaben/Ziffern)
    [[ "${1:-}" =~ ^[A-Za-z0-9]{24,}$ ]] || die "Datenbank-Passwort für Nextcloud ungültig."
    mysql --protocol=socket -uroot <<EOF || die "Nextcloud-Datenbank/-Benutzer konnte nicht eingerichtet werden (MariaDB als root über den Socket)."
CREATE DATABASE IF NOT EXISTS \`$NC_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS '$NC_DB_USER'@'localhost' IDENTIFIED BY '$1';
ALTER USER '$NC_DB_USER'@'localhost' IDENTIFIED BY '$1';
GRANT ALL PRIVILEGES ON \`$NC_DB_NAME\`.* TO '$NC_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
}
nc_status_json() { nc_occ status --output=json 2>/dev/null </dev/null | sed -n '/^{/,$p'; }
nc_st() {   # nc_st JSON SCHLÜSSEL → Wert (true/false als 1/0)
    GN_J=$1 GN_K=$2 python3 -I -c 'import json,os
try: d=json.loads(os.environ["GN_J"])
except Exception: raise SystemExit(1)
v=d.get(os.environ["GN_K"])
print(1 if v is True else 0 if v is False else ("" if v is None else v))' 2>/dev/null
}
nc_wait_occ() {   # bis occ antwortet (der Einstieg des Abbilds kopiert beim ersten Start den Code) → 0 ok
    local i j
    for i in $(seq 1 "$NC_WAIT"); do
        j=$(nc_status_json) && [ -n "$(nc_st "$j" installed)" ] && return 0
        sleep 2
    done
    return 1
}
nc_ready_ver() {   # nc_ready_ver VERSION → 0, wenn installiert, ohne Wartung/offenes Upgrade und genau diese Version läuft
    local j; j=$(nc_status_json) || return 1
    [ "$(nc_st "$j" installed)" = 1 ] && [ "$(nc_st "$j" maintenance)" = 0 ] && [ "$(nc_st "$j" needsDbUpgrade)" = 0 ] && [ "$(nc_st "$j" versionstring)" = "$1" ]
}
nc_wait_ver() {   # nc_wait_ver VERSION – wartet auf das Upgrade im Einstieg; bricht ab, wenn der Container nicht mehr läuft
    local i
    for i in $(seq 1 "$NC_WAIT_UP"); do
        nc_ready_ver "$1" && return 0
        if [ "$i" -gt 3 ] && ! nc_dc ps --status running --services </dev/null 2>/dev/null | grep -qx app; then return 1; fi
        sleep 5
    done
    return 1
}
nc_first_install() {   # occ maintenance:install – Passwörter nur über stdin (nc_occ_secret), nie in argv; nur auf nachweislich leerem Stand
    local real adm
    [ "${NC_PRE_FRESH:-0}" = 1 ] && [ -z "${NC_INSTALLED:-}" ] || die "Erstinstallation nur auf leerem Stand (keine config.php, Datenbank ohne Tabellen, Datenordner leer) – nichts verändert."
    NC_OWN_INSTALL=1
    real=$(nc_env_get NC_DB_PASS); adm=$(nc_env_get NC_ADMIN_PASS)
    nc_db_pw "$real"
    GN_S_DB=$real GN_S_ADM=$adm nc_run_log nc_occ_secret maintenance:install -n --database=mysql --database-name="$NC_DB_NAME" --database-host=localhost:/run/mysqld/mysqld.sock \
        --database-user="$NC_DB_USER" --database-pass=@GN_S_DB --admin-user="$NC_ADMIN_NAME" --admin-pass=@GN_S_ADM --data-dir=/srv/ncdata \
        || die "Nextcloud-Installation (occ maintenance:install) fehlgeschlagen – Protokoll: $NC_LOG"
    [ "$(nc_occ config:system:get dbpassword </dev/null 2>/dev/null)" = "$real" ] && [ "$(nc_occ config:system:get dbuser </dev/null 2>/dev/null)" = "$NC_DB_USER" ] \
        || { nc_fresh_wipe; die "config.php: Datenbank-Zugang nach der Installation nicht wie erwartet – Installation verworfen. Protokoll: $NC_LOG"; }
    nc_fresh_assert || { nc_fresh_wipe; die "Nach der Installation gibt es unerwartete Konten/Admins oder keine MariaDB – Installation verworfen (Port war noch nicht offen). Protokoll: $NC_LOG"; }
    ok "Nextcloud eingerichtet (Datenbank „$NC_DB_NAME“ über die Weiterleitung, Notfall-Admin „$NC_ADMIN_NAME“, geprüft: einziges Konto, einziger Admin)"
    NC_FIRST=1
}
nc_pre_record() {   # Befund VOR jedem Start (root, folgt keinen Links): gab es schon config.php, Daten, Tabellen? → NC_PRE_*
    local t
    [ -L "$NC_DATA" ] || [ -L "$NC_DATA/html" ] || [ -L "$NC_DATA/data" ] && die "$NC_DATA (bzw. html/ oder data/) ist ein Link – bitte prüfen, nichts verändert."
    t=$(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$NC_DB_NAME'" </dev/null 2>/dev/null) || t=''
    t=$(printf '%s' "$t" | tr -d '[:space:]')
    [[ "$t" =~ ^[0-9]+$ ]] || die "MariaDB: Tabellen der Datenbank „$NC_DB_NAME“ nicht zählbar – nichts verändert."
    NC_PRE_TABLES=$t
    NC_PRE_CFG=0; [ -n "$(find "$NC_DATA/html" -mindepth 2 -maxdepth 2 -path "$NC_DATA/html/config/config.php" -print -quit 2>/dev/null)" ] && NC_PRE_CFG=1
    NC_PRE_DATA=0; [ -n "$(find "$NC_DATA/data" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ] && NC_PRE_DATA=1
    NC_PRE_FRESH=0; [ "$t" = 0 ] && [ "$NC_PRE_CFG" = 0 ] && [ "$NC_PRE_DATA" = 0 ] && NC_PRE_FRESH=1
    return 0
}
nc_adopt_assert() {   # behaltene Daten übernehmen: nur der Notfall-Admin ist Admin, MariaDB mit unserem Benutzer – sonst nur mit --uebernehmen
    local d rc=0
    d=$(mktemp -d)
    nc_occ group:list --output=json </dev/null > "$d/g" 2>/dev/null || rc=1
    nc_occ config:system:get dbtype </dev/null > "$d/t" 2>/dev/null || rc=1
    nc_occ config:system:get dbuser </dev/null > "$d/u" 2>/dev/null || rc=1
    [ "$rc" = 0 ] && python3 -I -c 'import json,sys
d=sys.argv[1]; a=sys.argv[2]
g=json.load(open(d+"/g"))
assert isinstance(g, dict) and set(g.get("admin", [])) <= {a}
assert open(d+"/t").read().strip() == "mysql" and open(d+"/u").read().strip() == sys.argv[3]' "$d" "$NC_ADMIN_NAME" "$NC_DB_USER" 2>>"$NC_LOG" || rc=1
    rm -rf "$d"
    [ "$rc" = 0 ] && return 0
    if [[ " ${ARGS[*]} " == *" --uebernehmen "* ]]; then warn "Behaltene Daten mit weiteren Admins/anderem Datenbank-Zugang – auf ausdrücklichen Wunsch (--uebernehmen) übernommen."; return 0; fi
    die "Behaltene Daten: weitere Admins neben $NC_ADMIN_NAME oder anderer Datenbank-Zugang – nicht übernommen (nichts gelöscht). Prüfen (ghostnode nextcloud occ group:list), dann bewusst: ghostnode nextcloud install --uebernehmen"
}
nc_fresh_assert() {   # direkt nach der Erstinstallation (Port noch nicht veröffentlicht): nur der Notfall-Admin, nur er ist Admin, MariaDB → 0 ok
    local d rc=0
    d=$(mktemp -d)   # 0700, gehört root
    nc_occ user:list --output=json </dev/null > "$d/u" 2>/dev/null || rc=1
    nc_occ group:list --output=json </dev/null > "$d/g" 2>/dev/null || rc=1
    nc_occ config:system:get dbtype </dev/null > "$d/t" 2>/dev/null || rc=1
    [ "$rc" = 0 ] && python3 -I -c 'import json,sys
d=sys.argv[1]; a=sys.argv[2]
u=json.load(open(d+"/u")); g=json.load(open(d+"/g")); t=open(d+"/t").read().strip()
assert isinstance(u, dict) and list(u) == [a], "Konten"
assert isinstance(g, dict) and sorted(g.get("admin", [])) == [a], "Admins"
assert t == "mysql", "Datenbank"' "$d" "$NC_ADMIN_NAME" 2>>"$NC_LOG" || rc=1
    rm -rf "$d"
    nc_run_log nc_occ user:auth-tokens:delete "$NC_ADMIN_NAME" --last-used-before="$(date -d tomorrow +%F 2>/dev/null || date +%F)" </dev/null || true
    return $rc
}
nc_fresh_wipe() {   # frische, verdächtige Installation verwerfen – NUR, was dieser Lauf selbst angelegt hat (vorher leer, eigene Installation)
    local conf_inst=''
    [ -f "$NC_CONF" ] && conf_inst=$(sed -n "s/^NC_INSTALLED='\(.*\)'\$/\1/p" "$NC_CONF" | tail -n 1)
    if [ "${NC_PRE_FRESH:-0}" != 1 ] || [ "${NC_PRE_TABLES:-x}" != 0 ] || [ "${NC_PRE_CFG:-1}" != 0 ] || [ "${NC_PRE_DATA:-1}" != 0 ] || [ "${NC_OWN_INSTALL:-0}" != 1 ] || [ -n "$conf_inst" ]; then
        nc_run_log nc_dc down --remove-orphans || true
        die "Verdächtige Installation NICHT verworfen: dieser Lauf hat sie nicht nachweislich selbst auf leerem Stand angelegt – nichts gelöscht, Container gestoppt. Bitte $NC_DATA und die Datenbank „$NC_DB_NAME“ von Hand prüfen."
    fi
    nc_run_log nc_dc down --remove-orphans || true
    printf 'DROP DATABASE IF EXISTS `%s`; CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;\n' "$NC_DB_NAME" "$NC_DB_NAME" | mysql --protocol=socket -uroot 2>>"$NC_LOG" || true
    [ "$(basename "$NC_DATA")" = ghostnode-nextcloud ] && rm -rf "${NC_DATA:?}/html" "${NC_DATA:?}/data"
    NC_INSTALLED=''; NC_READY=0; NC_OFFLINE=0; nc_save
}
nc_configure() {   # feste Einstellungen (idempotent) – ohne Geheimnisse, je Schlüssel mit „occ config:system:set“ (keine Annahmen über config:import)
    local bad=0 h=$NC_HOST a i
    nc_set trusted_domains 0 --value="$h" || bad=1
    for i in 1 2 3 4 5; do nc_run_log nc_occ config:system:delete trusted_domains "$i" </dev/null || true; done   # z. B. „localhost“ der Installation
    nc_set overwriteprotocol --value=https || bad=1
    nc_set overwritehost --value="$h" || bad=1
    nc_set overwrite.cli.url --value="https://$h" || bad=1
    nc_set trusted_proxies 0 --value="$NC_GW" || bad=1
    nc_set forwarded_for_headers 0 --value=HTTP_X_FORWARDED_FOR || bad=1
    nc_set htaccess.RewriteBase --value=/ || bad=1
    nc_set default_phone_region --value=DE || bad=1
    nc_set default_language --value=de || bad=1
    nc_set default_locale --value=de_DE || bad=1
    nc_set logtimezone --value=Europe/Berlin || bad=1
    nc_set loglevel --type=integer --value=2 || bad=1
    # Datenschutz (nur, wenn noch nichts eingetragen ist): Protokolldatei ab 10 MB umbrechen (eine alte bleibt). Papierkorb-/Versionsfristen
    # löschen beim ersten Lauf vorhandene Dateien – von selbst nur bei Neuinstallation, sonst: ghostnode nextcloud aufbewahrung einrichten
    nc_set_neu log_rotate_size --type=integer --value=10485760 || bad=1
    if [ "${NC_AUFBEWAHRUNG:-}" = an ]; then nc_ret_setzen || bad=1; fi
    nc_set auth.bruteforce.protection.enabled --type=boolean --value=true || bad=1
    nc_set appstoreenabled --type=boolean --value="$(nc_store_open && echo true || echo false)" || bad=1   # nur im Fenster (ghostnode nextcloud appstore an)
    nc_set updatechecker --type=boolean --value=false || bad=1
    nc_set upgrade.disable-web --type=boolean --value=true || bad=1
    if [[ "${DOMAIN:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then nc_set connectivity_check_domains 0 --value="$DOMAIN" || bad=1; fi
    nc_set lookup_server --value= || bad=1
    nc_set gs.enabled --type=boolean --value=false || bad=1
    nc_set maintenance_window_start --type=integer --value=1 || bad=1
    nc_set skeletondirectory --value= || bad=1
    nc_set templatedirectory --value= || bad=1
    nc_set lost_password_link --value=disabled || bad=1
    nc_set allow_user_to_change_display_name --type=boolean --value=false || bad=1
    nc_set user_oidc auto_provision --type=boolean --value=true || bad=1
    nc_set user_oidc soft_auto_provision --type=boolean --value=false || bad=1
    nc_set user_oidc single_logout --type=boolean --value=false || bad=1
    nc_set user_oidc login_label --value="Mit GhostID anmelden" || bad=1
    nc_set user_oidc enable_default_claims --type=boolean --value=false || bad=1   # nur die festgelegten Claims – keine E-Mail, keine Gruppen
    # Push über den Push-Proxy von Nextcloud (leitet an Apple/Google weiter – US-Anbieter, CLOUD Act) nur auf Wunsch: ghostnode nextcloud push an.
    # Nextcloud kennt dafür keinen eigenen Schalter; „has_internet_connection = false“ hält den Versand an (und App-Store/Verbindungsprüfung).
    nc_set has_internet_connection --type=boolean --value="$(nc_net_val)" || bad=1
    nc_run_log nc_occ config:app:set core shareapi_restrict_user_enumeration_full_match_email --value=no </dev/null || bad=1
    [ "$bad" = 0 ] || die "Nextcloud-Einstellungen nicht (vollständig) übernommen – Protokoll: $NC_LOG"
    nc_db_isolation
    nc_run_log nc_occ background:cron </dev/null || warn "Hintergrundjobs nicht auf „Cron“ gestellt – Protokoll: $NC_LOG"
    for a in $NC_APPS_OFF; do nc_run_log nc_occ app:disable "$a" </dev/null || true; done
    nc_orphan_jobs
    nc_set serverid --type=integer --value=1 || true   # ein einzelner Server – stillt den Hinweis „Server-ID nicht eingerichtet“
    nc_run_log nc_occ maintenance:update:htaccess </dev/null || true
    ok "Nextcloud-Einstellungen: $NC_HOST, HTTPS hinter nginx, Brute-Force-Schutz, App-Store + Update-Meldungen aus, Hintergrundjobs per Cron, Apps mit Verbindungen nach außen aus"
}
nc_orphan_jobs() {   # Hintergrundjobs abgeschalteter Apps entfernen (sonst „Could not resolve …BackgroundJob“ bei jedem Cron-Lauf)
    local ids id
    ids=$(nc_occ background-job:list --output=json --limit=5000 </dev/null 2>/dev/null | GN_NS="$NC_APPS_OFF_NS" python3 -I -c '
import json, os, sys
ns = os.environ.get("GN_NS", "").split()
try: d = json.load(sys.stdin)
except Exception: d = []
for j in d if isinstance(d, list) else []:
    c = str(j.get("class", "")) if isinstance(j, dict) else ""
    i = str(j.get("id", "")) if isinstance(j, dict) else ""
    if i.isdigit() and any(c.startswith("OCA\\" + n + "\\") for n in ns): print(i)
' 2>/dev/null) || ids=''
    for id in $ids; do [[ $id =~ ^[0-9]+$ ]] && nc_run_log nc_occ background-job:delete "$id" </dev/null || true; done
    return 0
}
# Nextcloud verlangt „READ COMMITTED“. Statt die MariaDB des Hosts (auch die der Webseite) umzustellen: je Verbindung über dbdriveroptions
# (PDO-Option MYSQL_ATTR_INIT_COMMAND, Wert aus dem PHP des Abbilds). Klappt danach keine Datenbank-Abfrage, wird die Option wieder entfernt.
nc_db_isolation() {
    local k
    k=$(nc_dc exec -T -u www-data app php -d error_reporting=0 -r 'echo defined("Pdo\\Mysql::ATTR_INIT_COMMAND") ? constant("Pdo\\Mysql::ATTR_INIT_COMMAND") : PDO::MYSQL_ATTR_INIT_COMMAND;' </dev/null 2>/dev/null) || k=''
    if ! [[ "$k" =~ ^[0-9]{3,5}$ ]]; then warn "MariaDB: Isolationsstufe nicht gesetzt (PDO-Konstante nicht lesbar) – Hinweise in Nextcloud → Verwaltung → Übersicht beachten."; return 0; fi
    nc_set dbdriveroptions "$k" --value="SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED" || { warn "MariaDB: Isolationsstufe nicht gesetzt – Protokoll: $NC_LOG"; return 0; }
    if nc_run_log nc_occ user:list --limit=1 </dev/null; then ok "MariaDB: READ COMMITTED je Verbindung (dbdriveroptions) – globale Einstellungen unverändert"
    else nc_run_log nc_occ config:system:delete dbdriveroptions </dev/null || true; warn "MariaDB: Isolationsstufe je Verbindung ging nicht – wieder entfernt (Hinweis in Nextcloud → Verwaltung → Übersicht)."; fi
}
nc_after_upgrade() {   # nach einem Versionswechsel/der Erstinstallation: fehlende Indizes/Spalten (Hinweise in der Verwaltung)
    nc_run_log nc_occ db:add-missing-indices || true
    nc_run_log nc_occ db:add-missing-columns || true
    nc_run_log nc_occ db:add-missing-primary-keys || true
    nc_run_log nc_occ maintenance:repair --include-expensive || true
}
nc_app_pinned() {   # nc_app_pinned ID VERSION URL SHA256 [1 = neuere schon installierte Version behalten] → 0 ok (NC_APP_HAVE = laufende Version), 1 Fehler
    # Archiv fest per SHA-256, geprüft in einem root-eigenen 0700-Ordner, eingespielt im Container als www-data (root fasst custom_apps nie an).
    # Schon vorhanden (z. B. über den App-Store): gleiche Version → nur einschalten; neuere → (bei 1) weiterverwenden; ältere → auf die feste Version.
    local id=$1 ver=$2 url=$3 sha=$4 keep=${5:-0} have='' have_old='' tmp d
    NC_APP_HAVE=''
    have=$(nc_dc exec -T -u www-data app sed -n '/<version>/{s#.*<version>\([0-9.]*\)</version>.*#\1#p;q}' "/var/www/html/custom_apps/$id/appinfo/info.xml" "/var/www/html/apps/$id/appinfo/info.xml" </dev/null 2>/dev/null) || true
    [[ "$have" =~ ^[0-9]+(\.[0-9]+)*$ ]] || have=''   # (nur die erste gefundene Zeile; fehlt einer der beiden Ordner, meldet sed 2 – die Zeile zählt trotzdem)
    if [ -n "$have" ] && [ "$have" != "$ver" ] && [ "$keep" = 1 ] && nc_ver_lt "$ver" "$have"; then
        ok "$id $have schon installiert (neuer als die feste Version $ver) – wird weiterverwendet"
    elif [ "$have" != "$ver" ]; then
        tmp=$(mktemp -d)
        curl -fsSL --proto '=https' --tlsv1.2 -m 120 --max-filesize 52428800 -o "$tmp/a.tgz" "$url" 2>>"$NC_LOG" \
            || { rm -rf "$tmp"; warn "$id $ver nicht ladbar (github.com erreichbar?) – $id bleibt, wie es ist."; return 1; }
        echo "$sha  $tmp/a.tgz" | sha256sum -c --quiet - >/dev/null 2>&1 \
            || { rm -rf "$tmp"; warn "$id: SHA-256 passt NICHT zum festen Wert – nicht eingespielt."; return 1; }
        tar -tzf "$tmp/a.tgz" > "$tmp/liste" 2>/dev/null || : > "$tmp/liste"
        if [ ! -s "$tmp/liste" ] || grep -qvE "^$id(/|\$)" "$tmp/liste" || grep -qE '(^|/)\.\.(/|$)' "$tmp/liste"; then
            rm -rf "$tmp"; warn "$id: unerwarteter Inhalt im Archiv – nicht eingespielt."; return 1
        fi
        mkdir "$tmp/x"; tar -xzf "$tmp/a.tgz" -C "$tmp/x" --no-same-owner --no-same-permissions || { rm -rf "$tmp"; warn "$id: Archiv nicht lesbar."; return 1; }
        d=$(sed -n 's#.*<version>\([0-9.]*\)</version>.*#\1#p' "$tmp/x/$id/appinfo/info.xml" 2>/dev/null | head -1) || d=""
        [ "$d" = "$ver" ] || { rm -rf "$tmp"; warn "$id: Version im Archiv (${d:-?}) ≠ $ver – nicht eingespielt."; return 1; }
        # geprüften Ordner als Datenstrom in den Container; dort entpackt und tauscht www-data selbst (root fasst custom_apps nie an)
        if ! tar -czf - -C "$tmp/x" "$id" | nc_run_log nc_dc exec -T -u www-data app sh -c 'set -e; umask 022; c=/var/www/html/custom_apps; id=$1; mkdir -p "$c"; cd "$c"
rm -rf "$id.neu" "$id.alt"; mkdir "$id.neu"; tar -xzf - -C "$id.neu"; [ -f "$id.neu/$id/appinfo/info.xml" ]
if [ -d "$id" ]; then mv "$id" "$id.alt"; fi; mv "$id.neu/$id" "$id"; rmdir "$id.neu"; rm -rf "$id.alt"' sh "$id"; then
            rm -rf "$tmp"; warn "$id: Einspielen im Container fehlgeschlagen – Protokoll: $NC_LOG"; return 1
        fi
        rm -rf "$tmp"
        ok "$id $ver eingespielt (SHA-256 geprüft)"
        have_old=$have; have=$ver
    fi
    nc_run_log nc_occ app:enable "$id" || { warn "$id ließ sich nicht einschalten – Protokoll: $NC_LOG"; return 1; }
    [ -n "$have_old" ] && { nc_run_log nc_occ upgrade || warn "occ upgrade nach dem $id-Update meldet einen Fehler – Protokoll: $NC_LOG"; }
    NC_APP_HAVE=$have
    return 0
}
nc_oidc_app() {   # user_oidc (feste Version + SHA-256)
    nc_app_pinned user_oidc "$NC_OIDC_APP_VERSION" "$NC_OIDC_APP_URL" "$NC_OIDC_APP_SHA256" 0 || return 1
    NC_OIDC_APP=$NC_OIDC_APP_VERSION
    return 0
}
nc_sso_backends() {   # automatische Weiterleitung zu GhostNode (0) oder Anmeldeseite mit Knopf + lokale Konten (1)
    nc_run_log nc_occ config:app:set --type=string --value="$([ "${NC_SSO_AUTO:-1}" = 1 ] && echo 0 || echo 1)" user_oidc allow_multiple_user_backends
}
nc_sso() {   # „Mit GhostID anmelden“: OIDC-App „nextcloud“ der Webseite (Recht cloud.access) ↔ Anbieter „ghostnode“ in user_oidc
    local was=${NC_SSO:-0} out='' cid='' sec='' rot=()
    NC_SSO=0
    if ! want web || [ ! -f "${WEB_DIR:-/nonexistent}/tools/nextcloud-oidc.php" ]; then
        warn "Anmeldung mit GhostID bleibt aus (Webseite nicht auf diesem Server oder zu alt) – nur der Notfall-Admin kann sich anmelden."
    elif [ ! -s "$NC_LE_LIVE/$NC_HOST/fullchain.pem" ]; then
        warn "Anmeldung mit GhostID erst mit HTTPS für $NC_HOST."
    elif [ "${NC_OIDC_APP:-}" != "$NC_OIDC_APP_VERSION" ]; then
        warn "Anmeldung mit GhostID bleibt aus – user_oidc fehlt (Hinweis oben)."
    else
        [ -n "$(nc_env_get NC_OIDC_SECRET)" ] || rot=(--rotate)
        if out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/nextcloud-oidc.php" ensure "--url=https://$NC_HOST" "${rot[@]}" 2>/dev/null); then
            cid=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
            sec=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
        fi
        if [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] && { [ -z "$sec" ] || [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]]; }; then
            if [ -n "$sec" ]; then nc_env_set NC_OIDC_CLIENT_ID="$cid" NC_OIDC_SECRET="$sec"; else nc_env_set NC_OIDC_CLIENT_ID="$cid"; fi
            sec=$(nc_env_get NC_OIDC_SECRET)
            # Geheimnis nur über stdin (nc_occ_secret); Ausgabe verworfen. Keine E-Mail: die Webseite prüft E-Mail-Adressen nicht (sonst könnte
            # jemand über eine fremde Adresse an Freigaben/Benachrichtigungen kommen) – Nextcloud fragt nur openid + profile an.
            if GN_S_OIDC=$sec nc_quiet nc_occ_secret user_oidc:provider "$NC_PROVIDER" \
                    --clientid="$cid" --clientsecret=@GN_S_OIDC --discoveryuri="https://$DOMAIN/.well-known/openid-configuration" --scope="openid profile" \
                    --unique-uid=0 --mapping-uid=sub --mapping-display-name=preferred_username --mapping-avatar=picture \
                    --group-provisioning=0 --check-bearer=0 --bearer-provisioning=0 --send-id-token-hint=0 \
               && nc_sso_backends; then
                NC_SSO=1
                ok "„Mit GhostID anmelden“ in Nextcloud (nur Konten mit Recht „cloud.access“; Kennung = feste Konto-Nummer, Anzeige = GhostNode-Name; nie Admin über die Anmeldung)"
            else warn "Anbieter „$NC_PROVIDER“ in user_oidc nicht eingetragen – Protokoll: $NC_LOG"; fi
        else
            warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostID bleibt aus."
        fi
    fi
    [ "$NC_SSO" = 0 ] && [ "$was" = 1 ] && warn "Anmeldung mit GhostID war an und ist jetzt aus – Details oben."
    return 0
}
nc_mail() {   # Mailversand über die eingerichtete (umgeschaltete) Mailcow – sonst nur Hinweis. Passwort nur über stdin → config.php
    NC_MAIL=0
    if declare -F mcow_live >/dev/null && mcow_live && declare -F mcow_env_get >/dev/null; then
        mcow_load
        local pw; pw=$(mcow_env_get MCOW_NOREPLY_PASS)
        if [ -n "$pw" ] && GN_PW=$pw GN_H=$MCOW_HOST GN_D=$MCOW_DOMAIN nc_json 'import json,os
E=os.environ
print(json.dumps({"system": {"mail_smtpmode": "smtp", "mail_smtphost": E["GN_H"], "mail_smtpport": 587, "mail_smtpsecure": "", "mail_smtpauth": True,
  "mail_smtpname": "no-reply@" + E["GN_D"], "mail_smtppassword": E["GN_PW"], "mail_from_address": "no-reply", "mail_domain": E["GN_D"]}}))' | nc_cfg_secret mail_smtppassword; then
            NC_MAIL=mailcow; ok "Nextcloud-Mails über Mailcow ($MCOW_HOST:587, STARTTLS) als no-reply@$MCOW_DOMAIN"; return 0
        fi
        warn "Mailversand über Mailcow nicht eingerichtet – Protokoll: $NC_LOG"; return 0
    fi
    if declare -F mcow_installed >/dev/null && mcow_installed; then
        warn "Mailversand: Mailcow läuft noch parallel (nur 127.0.0.1) – Nextcloud verschickt erst nach „ghostnode mailcow umschalten“ + „ghostnode nextcloud update“ Mails."
    else
        warn "Mailversand: keine Mailcow eingerichtet – Nextcloud verschickt keine Mails (Benachrichtigungen erscheinen nur in Nextcloud). Später: ghostnode mailcow install … umschalten, dann ghostnode nextcloud update."
    fi
    return 0
}
nc_cert() {   # nc_cert [HOST] – eigenes Zertifikat für cloud.<domain> (bzw. HOST, z. B. office.<domain>; Webroot wie Mastodon/Dokumente); Verlängerung lädt nginx über den vorhandenen Deploy-Hook neu
    local NC_HOST=${1:-$NC_HOST}
    [ -s "$NC_LE_LIVE/$NC_HOST/fullchain.pem" ] && return 0
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $NC_HOST – später: ghostnode nextcloud install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $NC_HOST. Später: ghostnode certs, dann ghostnode nextcloud install"; return 0; }
    if ! dns_ok "$NC_HOST"; then
        warn "DNS FEHLT: $NC_HOST zeigt (noch) nicht auf diesen Server. Beim DNS-Anbieter eintragen: $NC_HOST  A  $(public_ip 2>/dev/null || echo '<Server-IP>') (oder Wildcard „*“) – dann: ghostnode nextcloud install"
        return 0
    fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$NC_HOST" -d "$NC_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $NC_HOST nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode nextcloud install"; return 0; }
    ok "Zertifikat für $NC_HOST (Verlängerung automatisch)"
}
nc_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$NC_NGINX_DIR/sites-available/ghostnode-nextcloud.conf" l="$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud.conf" bak='' tls=0
    [ -s "$NC_LE_LIVE/$NC_HOST/fullchain.pem" ] && [ -s "$NC_LE_LIVE/$NC_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 "$NC_NGINX_DIR/sites-available" "$NC_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    nc_nginx_conf "$tls" "${NC_READY:-0}" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $NC_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 1 ] && [ "${NC_READY:-0}" = 1 ]; then ok "nginx: https://$NC_HOST → 127.0.0.1:$NC_PORT (HSTS, Uploads bis $NC_UPLOAD)"
    elif [ "$tls" = 1 ]; then ok "nginx: https://$NC_HOST vorbereitet (503, bis die Einrichtung fertig ist)"
    else warn "nginx: $NC_HOST noch ohne Zertifikat – Nextcloud ist erst mit HTTPS erreichbar"; fi
}
nc_office_nginx() {   # Office-vhost schreiben, prüfen, bei Fehler zurücknehmen; ohne Zertifikat nur Port 80 mit 503
    local f="$NC_NGINX_DIR/sites-available/ghostnode-nextcloud-office.conf" l="$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud-office.conf" bak='' tls=0
    [ -s "$NC_LE_LIVE/$NC_OFFICE_HOST/fullchain.pem" ] && [ -s "$NC_LE_LIVE/$NC_OFFICE_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 "$NC_NGINX_DIR/sites-available" "$NC_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    nc_office_nginx_conf "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $NC_OFFICE_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"
    fi
    rm -f "$bak"
    nc_docs_alt
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 0 ] && [ "${1:-}" = leise ]; then return 0; fi   # erster Durchgang vor dem Zertifikat: nur Port 80 für die Prüfung
    if [ "$tls" = 1 ]; then ok "nginx: https://$NC_OFFICE_HOST → 127.0.0.1:$NC_OFFICE_PORT (nur Office-Pfade, Admin-Konsole gesperrt)"
    else warn "nginx: $NC_OFFICE_HOST noch ohne Zertifikat – Office geht erst mit HTTPS (DNS: $NC_OFFICE_HOST A $(public_ip 2>/dev/null || echo '<Server-IP>'), dann: ghostnode nextcloud office an)"; fi
}
nc_office_certs() {   # von „ghostnode certs“ (setup_tls) gerufen: Zertifikat + nginx-Block für office.<domain> – NUR wenn Office an ist; sonst nichts, auch kein DNS-Hinweis
    nc_installed || return 0
    ( nc_load; [ "${NC_OFFICE:-0}" = 1 ] || exit 0
      nc_host_ok "$NC_OFFICE_HOST" || exit 0
      nc_office_cert_ok || nc_office_nginx leise
      nc_cert "$NC_OFFICE_HOST"; nc_office_nginx ) || warn "Office: Zertifikat/nginx für office.<domain> nicht vollständig – ghostnode nextcloud office status"
    return 0
}
nc_office_nginx_off() { rm -f "$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud-office.conf" "$NC_NGINX_DIR/sites-available/ghostnode-nextcloud-office.conf"; nc_docs_alt; nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }; return 0; }
# Frühere GhostPad-Adressen neu schreiben: liegt Collabora dort, gehört ihr Block dem Office, sonst wieder der Weiterleitung (Block „gn-docs“)
nc_docs_alt() {
    declare -F docs_alt_nginx >/dev/null || return 0
    ( docs_installed || exit 0; docs_load; docs_alt_nginx ) || warn "Weiterleitung der früheren GhostPad-Adresse nicht geschrieben – ghostnode docs install"
    return 0
}
# Belegt GhostPad diesen Namen noch (eingerichtet, Haupt- oder Sandbox-Adresse)?
nc_office_taken_by_pad() {
    local c=${DOCS_CONF:-$CONF_DIR/docs.conf} h s
    [ -f "$c" ] || return 1
    h=$(sed -n "s/^DOCS_HOST='\(.*\)'\$/\1/p" "$c" | tail -n 1); s=$(sed -n "s/^DOCS_SANDBOX='\(.*\)'\$/\1/p" "$c" | tail -n 1)
    [ "${h:-docs.${DOMAIN:-example.org}}" = "$1" ] || [ "${s:-docs-sandbox.${DOMAIN:-example.org}}" = "$1" ]
}
nc_office_pick_host() {   # Adresse beim Einschalten: --domain=, sonst eine selbst gewählte behalten, sonst docs.<domain>, wenn frei
    local d=docs.${DOMAIN:-example.org} o=office.${DOMAIN:-example.org}
    if [ -n "${NC_WANT_OFFICE:-}" ]; then NC_OFFICE_HOST=$NC_WANT_OFFICE; return 0; fi
    [ "$NC_OFFICE_HOST" = "$o" ] || [ "$NC_OFFICE_HOST" = "$d" ] || return 0
    if nc_office_taken_by_pad "$d"; then
        NC_OFFICE_HOST=$o
        echo "  Hinweis: Auf $d läuft noch GhostPad – GhostDocs kommt auf $o. Für $d: ghostnode docs umziehen, dann ghostnode nextcloud office umziehen"
    else NC_OFFICE_HOST=$d; fi
}
nc_web_office() {   # Webseite: GhostDocs anzeigen (Adresse) oder ausblenden – nie mit Geheimnissen
    want web && [ -f "${WEB_DIR:-/nonexistent}/tools/nextcloud-oidc.php" ] || return 0
    local arg=--aus
    [ "${NC_OFFICE:-0}" = 1 ] && arg=--url=https://$NC_OFFICE_HOST
    (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/nextcloud-oidc.php" office "$arg") >/dev/null 2>&1 || warn "Webseite: GhostDocs-Eintrag nicht aktualisiert (Webseite zu alt?)."
    return 0
}
nc_unit() {   # Compose-Dienst + Timer für cron.php
    nc_unit_text > "$NC_UNIT_DIR/$NC_UNIT.service"
    nc_cron_service_text > "$NC_UNIT_DIR/$NC_UNIT-cron.service"
    nc_cron_timer_text > "$NC_UNIT_DIR/$NC_UNIT-cron.timer"
    nc_sync_service_text > "$NC_UNIT_DIR/$NC_UNIT-sync.service"
    nc_sync_timer_text > "$NC_UNIT_DIR/$NC_UNIT-sync.timer"
    chmod 644 "$NC_UNIT_DIR/$NC_UNIT.service" "$NC_UNIT_DIR/$NC_UNIT-cron.service" "$NC_UNIT_DIR/$NC_UNIT-cron.timer" "$NC_UNIT_DIR/$NC_UNIT-sync.service" "$NC_UNIT_DIR/$NC_UNIT-sync.timer"
    systemctl daemon-reload
    systemctl enable "$NC_UNIT" >/dev/null 2>&1 || true
    is_active "$NC_UNIT" || systemctl start "$NC_UNIT" || die "Nextcloud startet nicht – journalctl -u $NC_UNIT; ghostnode nextcloud logs"
    systemctl enable --now "$NC_UNIT-cron.timer" >/dev/null 2>&1 || warn "Timer für die Hintergrundjobs nicht eingeschaltet – systemctl status $NC_UNIT-cron.timer"
    systemctl enable --now "$NC_UNIT-sync.timer" >/dev/null 2>&1 || warn "Timer für den Zugangs-Abgleich nicht eingeschaltet – systemctl status $NC_UNIT-sync.timer"
    ok "Dienst $NC_UNIT (Docker Compose) + Hintergrundjobs alle 5 Minuten ($NC_UNIT-cron.timer) + Zugangs-Abgleich alle 10 Minuten ($NC_UNIT-sync.timer)"
}
nc_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    nc_backup_hook_text > "$CONF_DIR/backup.d/nextcloud.sh"; chmod 640 "$CONF_DIR/backup.d/nextcloud.sh"
    if [ -f "$NC_BACKUP_BIN" ] && ! grep -q 'backup.d' "$NC_BACKUP_BIN"; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Nextcloud-Datenbank + config/ + App-Liste$([ "$NC_DATA_BACKUP" = 1 ] && echo ' + Datenordner' || echo " (Datenordner $NC_DATA/data NICHT – zu groß; NC_DATA_BACKUP='1' in $NC_CONF schaltet ihn dazu)")"
}
nc_state() {   # Stand für Admin → Server (der Agent ergänzt Dienst + Container) – ohne Geheimnisse
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$NC_STATE")" 2>/dev/null || install -d -m 0750 "$(dirname "$NC_STATE")"
    printf '{"installed":true,"url":"https://%s","version":"%s","pinned":"%s","sso":%s,"sso_auto":%s,"mail":"%s","speicher":%s,"data_backup":%s,"ready":%s,"updated":%s,"gesperrt":%s,"office":%s,"office_host":"%s",%s,%s}\n' \
        "$NC_HOST" "${NC_INSTALLED:-?}" "$NC_VERSION" "$([ "$NC_SSO" = 1 ] && echo true || echo false)" "$([ "$NC_SSO_AUTO" = 1 ] && echo true || echo false)" \
        "$([ "$NC_MAIL" = mailcow ] && echo mailcow || echo aus)" "$([ "$NC_SPEICHER" = 1 ] && echo true || echo false)" "$([ "$NC_DATA_BACKUP" = 1 ] && echo true || echo false)" \
        "$([ "$NC_READY" = 1 ] && echo true || echo false)" "$(date +%s)" "$(nc_sync_count)" "$([ "${NC_OFFICE:-0}" = 1 ] && echo true || echo false)" "$NC_OFFICE_HOST" "$(nc_office_json)" "$(nc_hb_json)" > "$NC_STATE.tmp"
    chown root:"$APP_USER" "$NC_STATE.tmp" 2>/dev/null || true; chmod 640 "$NC_STATE.tmp"; mv "$NC_STATE.tmp" "$NC_STATE"
}
nc_health() {   # status.php direkt am lokalen Port → 0, wenn eingerichtet und nicht in Wartung
    local b
    b=$(curl --noproxy '*' -s -m 10 -H "Host: $NC_HOST" "http://127.0.0.1:$NC_PORT/status.php" 2>/dev/null) || return 1
    [ "$(nc_st "$b" installed)" = 1 ] && [ "$(nc_st "$b" maintenance)" = 0 ]
}
nc_check() {
    nc_load
    is_active "$NC_UNIT" && ok "Nextcloud-Dienst läuft" || fail "Nextcloud-Dienst läuft nicht (journalctl -u $NC_UNIT)"
    local s run; run=$(nc_dc ps --status running --services 2>/dev/null </dev/null || true)
    for s in app redis; do grep -qx "$s" <<<"$run" || fail "Nextcloud-Container „$s“ läuft nicht (ghostnode nextcloud logs)"; done
    if [ "$NC_OFFICE" = 1 ]; then
        grep -qx office <<<"$run" && ok "Office-Container (Collabora) läuft" || fail "Office-Container „office“ läuft nicht (ghostnode nextcloud logs)"
        dns_ok "$NC_OFFICE_HOST" || warn "DNS FEHLT: $NC_OFFICE_HOST zeigt (noch) nicht auf diesen Server – Eintrag $NC_OFFICE_HOST A $(public_ip 2>/dev/null || echo '<Server-IP>'), dann: ghostnode nextcloud office an"
        [ -s "$NC_LE_LIVE/$NC_OFFICE_HOST/fullchain.pem" ] || warn "Office noch ohne Zertifikat ($NC_OFFICE_HOST) – DNS prüfen, dann: ghostnode nextcloud office an"
        nc_office_st_load
        if [ "$OFS_MODE" = ersatz ]; then
            warn "Office läuft auf dem ERSATZ (eingebaute CODE) seit $(date -d "@$OFS_SWITCHED" '+%d.%m.%Y %H:%M') ($([ "$OFS_BY" = auto ] && echo "automatisch umgeschaltet: Collabora-Container war ungesund" || echo 'von Hand umgeschaltet')) – eigener Server wieder aktiv: ghostnode nextcloud office an · Einzelheiten: ghostnode nextcloud office status"
        elif [ "$OFS_HEALTHY" = 0 ]; then
            warn "Office: der letzte Abgleich fand Collabora ungesund ($OFS_FAILS× hintereinander; $([ "$OFS_AUTO" = 1 ] && echo "ab $NC_OFFICE_STRIKES× schaltet die Automatik auf den Ersatz" || echo 'Automatik aus'))"
        fi
    fi
    if nc_hb_on; then
        nc_hb_mounted && ok "Hauptspeicher: Storage Box eingehängt ($NC_HB_MNT, SMB verschlüsselt)" || fail "Hauptspeicher: Storage Box NICHT eingehängt ($NC_HB_MNT) – Nextcloud startet so nicht (systemctl status $(nc_hb_unit))"
        while read -r lv txt; do case "$lv" in rot) fail "$txt (ab 90 %)" ;; warn) warn "$txt" ;; *) ok "$txt" ;; esac; done < <(nc_hb_fill_lines)
        warn "Hauptspeicher Storage Box: die Dateien sind NICHT im täglichen Backup – nur die Snapshots der Box sichern sie (Hetzner Console → Storage Box → Snapshots: automatische Snapshots einschalten)"
    fi
    if [ "${NC_AUFBEWAHRUNG:-}" != aus ] && grep -qx app <<<"$run" && nc_ret_fehlt; then warn "Nextcloud: Papierkorb/Versionen ohne feste Löschfrist – ansehen (mit Anzahl/Größe): ghostnode nextcloud aufbewahrung status · einschalten: … einrichten · nie mehr erinnern: … aus"; fi
    is_active "$NC_UNIT-cron.timer" && ok "Nextcloud-Hintergrundjobs: Timer aktiv" || warn "Nextcloud-Hintergrundjobs: Timer $NC_UNIT-cron.timer nicht aktiv"
    if [ -s "$NC_LE_LIVE/$NC_HOST/fullchain.pem" ]; then
        local c b
        b=$(curl --noproxy '*' -sk -m 10 --resolve "$NC_HOST:443:127.0.0.1" "https://$NC_HOST/status.php" 2>/dev/null) || b=''
        [ -n "$b" ] || b='{}'
        if [ "$(nc_st "$b" installed)" = 1 ] && [ "$(nc_st "$b" maintenance)" = 0 ]; then ok "https://$NC_HOST/status.php → eingerichtet, keine Wartung ($(nc_st "$b" versionstring))"
        else fail "Nextcloud antwortet über https://$NC_HOST nicht richtig (Wartungsmodus? ghostnode nextcloud logs)"; fi
        c=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code}' --resolve "$NC_HOST:443:127.0.0.1" "https://$NC_HOST/.well-known/caldav" 2>/dev/null) || c=000
        [ "$c" = 301 ] && ok "CalDAV/CardDAV-Weiterleitung (.well-known) → 301" || warn "https://$NC_HOST/.well-known/caldav antwortet mit $c (erwartet 301)"
    else warn "Nextcloud noch ohne HTTPS ($NC_HOST) – DNS prüfen, dann: ghostnode nextcloud install"; fi
    return 0
}
nc_backup_before() {   # nc_backup_before ANLASS → 0 Backup ok (oder nur SQLite-Kopie fehlt), sonst 1
    [ -x "$NC_BACKUP_BIN" ] || { warn "$1: ghostnode-backup fehlt – ohne tägliches Backup kein Versionswechsel."; return 1; }
    local brc=0; run_backup "$NC_BACKUP_BIN" || brc=$?
    case $brc in
        0) ok "Backup vor dem $1" ;;
        3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt. $1 läuft weiter." ;;
        *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; warn "Backup fehlgeschlagen (Code $brc, Grund oben)."; return 1 ;;
    esac
}
nc_snapshot() {   # Sicherungspunkt für die Rücknahme: Datenbank (root, Host) + Code/config/custom_apps (gelesen im Container als www-data) → 0 ok
    local rb=$NC_DATA/rollback
    install -d -m 0700 "$rb"
    rm -f "$rb/db.sql.gz.tmp" "$rb/html.tar.gz.tmp"
    ( umask 077; mysqldump --protocol=socket -uroot --single-transaction --default-character-set=utf8mb4 "$NC_DB_NAME" </dev/null | gzip > "$rb/db.sql.gz.tmp" ) 2>>"$NC_LOG" || return 1
    [ -s "$rb/db.sql.gz.tmp" ] || return 1
    ( umask 077; nc_dc exec -T -u www-data app tar -czf - -C /var/www html </dev/null > "$rb/html.tar.gz.tmp" ) 2>>"$NC_LOG" || return 1
    [ -s "$rb/html.tar.gz.tmp" ] || return 1
    mv -f "$rb/db.sql.gz.tmp" "$rb/db.sql.gz"; mv -f "$rb/html.tar.gz.tmp" "$rb/html.tar.gz"
    ( umask 077; printf 'version=%s\nimage=%s\nzeit=%s\n' "${NC_INSTALLED:-?}" "${NC_IMAGE_RUN:-?}" "$(date +%s)" > "$rb/stand" )
}
nc_rollback() {   # nc_rollback ABBILD VERSION – Code + config + Datenbank vom Sicherungspunkt, altes Abbild → 0 läuft wieder
    local img=$1 ver=$2 rb=$NC_DATA/rollback
    [ -s "$rb/db.sql.gz" ] && [ -s "$rb/html.tar.gz" ] || { warn "Kein Sicherungspunkt in $rb – Rücknahme nur über das Backup (/var/backups/ghostnode)."; return 1; }
    nc_run_log nc_dc stop app || true
    NC_IMAGE_RUN=$img; NC_RUN_VERSION=$ver; nc_files   # altes Abbild – auch für die Wegwerf-Container unten
    # Fehlversuch zur Ansicht sichern, Code-Ordner leeren, Sicherungspunkt zurückspielen – alles als www-data in Wegwerf-Containern
    ( umask 077; nc_dc run --rm --no-deps -T -u www-data --entrypoint tar app -czf - -C /var/www html </dev/null > "$rb/html.fehler.tar.gz" ) 2>>"$NC_LOG" || true
    nc_run_log nc_dc run --rm --no-deps -T -u www-data --entrypoint sh app -c 'set -e; cd /var/www/html; find . -mindepth 1 -maxdepth 1 -exec rm -rf {} +; tar -xzf - -C /var/www' < "$rb/html.tar.gz" \
        || { warn "Code/config nicht zurückgespielt."; return 1; }
    { printf 'DROP DATABASE IF EXISTS `%s`; CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;\n' "$NC_DB_NAME" "$NC_DB_NAME" \
        | mysql --protocol=socket -uroot; } 2>>"$NC_LOG" || { warn "Datenbank nicht neu angelegt."; return 1; }
    { gzip -dc "$rb/db.sql.gz" | mysql --protocol=socket -uroot "$NC_DB_NAME"; } 2>>"$NC_LOG" || { warn "Datenbank nicht zurückgespielt."; return 1; }
    nc_db_pw "$(nc_env_get NC_DB_PASS)"
    # Der Sicherungspunkt entstand im Wartungsmodus (config.php: maintenance = true) – VOR dem Start ausschalten, sonst wartet nc_wait_ver vergeblich
    nc_run_log nc_dc run --rm --no-deps -T -u www-data app php occ maintenance:mode --off || { warn "Wartungsmodus nach der Rücknahme nicht ausgeschaltet."; return 1; }
    rm -f "$NC_TOOL_WSEIT" "$NC_BK_MARK"   # eine Wartung über die Werkzeuge/das Backup ist damit auch vorbei (N6)
    nc_run_log nc_dc up -d --remove-orphans || return 1
    nc_wait_ver "$ver" || return 1
    return 0
}
nc_upgrade() {   # NC_INSTALLED → NC_VERSION: Backup → Wartung → Sicherungspunkt → neues Abbild (Einstieg macht „occ upgrade“) → Prüfung → sonst Rücknahme
    local from=${NC_INSTALLED:-} to=$NC_VERSION old=$NC_IMAGE_RUN
    nc_step_ok "$from" "$to" || die "$NC_STEP_WHY"
    step "Nextcloud-Update $from → $to"
    nc_backup_before "Nextcloud-Update" || die "Nextcloud-Update abgebrochen (nichts verändert)."
    nc_run_log docker pull -q "$NC_IMAGE" || die "Abbild $NC_VERSION nicht ladbar (Docker Hub erreichbar?) – nichts verändert. Protokoll: $NC_LOG"
    nc_run_log nc_occ maintenance:mode --on || die "Wartungsmodus nicht eingeschaltet – nichts verändert. Protokoll: $NC_LOG"
    if ! nc_snapshot; then nc_run_log nc_occ maintenance:mode --off || true; die "Sicherungspunkt nicht angelegt – nichts verändert (Wartungsmodus wieder aus). Protokoll: $NC_LOG"; fi
    ok "Sicherungspunkt: Datenbank + Code/config ($NC_DATA/rollback), Wartungsmodus an"
    nc_run_log nc_dc stop app || true
    # „occ upgrade“ verweigert im Wartungsmodus – bei gestopptem Container (niemand schreibt) mit dem ALTEN Abbild ausschalten
    nc_run_log nc_dc run --rm --no-deps -T -u www-data app php occ maintenance:mode --off || true
    rm -f "$NC_TOOL_WSEIT" "$NC_BK_MARK"   # eine Wartung über die Werkzeuge/das Backup ist damit auch vorbei (N6)
    NC_PREV_IMAGE=$old; NC_PREV_VERSION=$from; NC_IMAGE_RUN=$NC_IMAGE; NC_RUN_VERSION=$to; nc_save; nc_files
    nc_run_log nc_dc up -d --remove-orphans || true
    if nc_wait_ver "$to"; then
        NC_INSTALLED=$to; nc_save
        nc_after_upgrade
        rm -f "$NC_DATA/rollback/html.fehler.tar.gz"
        ok "Nextcloud $to läuft (vorher $from; Sicherungspunkt bleibt bis zum nächsten Update in $NC_DATA/rollback)"
        return 0
    fi
    warn "Nextcloud $to startet nicht sauber – Rücknahme auf $from (Abbild, Code/config, Datenbank). Protokoll: $NC_LOG"
    if nc_rollback "$old" "$from"; then
        NC_IMAGE_RUN=$old; NC_INSTALLED=$from; nc_save
        die "Update auf $to zurückgenommen – Nextcloud läuft wieder mit $from. Fehlversuch: $NC_DATA/rollback/html.fehler.tar.gz, Protokoll: $NC_LOG"
    fi
    NC_IMAGE_RUN=$old; nc_save
    die "Rücknahme fehlgeschlagen – Nextcloud bleibt im Wartungsmodus/aus. Wiederherstellen: Sicherungspunkt $NC_DATA/rollback oder Backup /var/backups/ghostnode (server/ROOTSERVER.md → Nextcloud)."
}
nc_admin_note() {   # Notfall-Admin: Zugang in $NC_ADMIN_FILE (0600) – das Passwort erscheint genau einmal im Terminal (erste Einrichtung)
    local pw; pw=$(nc_env_get NC_ADMIN_PASS)
    ( umask 077; printf '%s\n' "# Nextcloud – lokaler Notfall-Admin ($(date '+%d.%m.%Y %H:%M')). Nur für root. Anmeldung ohne GhostNode:" \
        "#   https://$NC_HOST/login?direct=1" "Konto:    $NC_ADMIN_NAME" "Passwort: $pw" \
        "# Nach der ersten Anmeldung: Zwei-Faktor (TOTP) einschalten. Passwort ändern: ghostnode nextcloud occ user:resetpassword $NC_ADMIN_NAME" > "$NC_ADMIN_FILE" )
    chmod 600 "$NC_ADMIN_FILE"; chown root:root "$NC_ADMIN_FILE" 2>/dev/null || true
    echo
    echo "  ${c_b}Notfall-Admin (nur EINMAL angezeigt, steht auch in $NC_ADMIN_FILE – 0600, nur root):${c_0}"
    echo "    https://$NC_HOST/login?direct=1   Konto: $NC_ADMIN_NAME   Passwort: $pw"
}

# ---- Zugang abgleichen: Recht cloud.access auf der Webseite → Nextcloud-Konten (Kennung = OIDC-„sub“ = Konto-Nummer der Webseite).
# Deaktiviert werden nur Konten aus der GhostNode-Anmeldung (Kennung nur Ziffern) ohne Recht bzw. gesperrt/gebannt; der Notfall-Admin und
# lokale Konten nie. Wieder aktiviert werden nur Konten, die dieser Abgleich selbst deaktiviert hat ($NC_SYNC_STATE) – eine Sperre von Hand
# in Nextcloud bleibt. Beim Deaktivieren werden auch die App-Passwörter (Sync-Clients) gelöscht.
NC_SYNC_PY='import json, os, sys, re
mode = sys.argv[1]; mx = int(sys.argv[2]); admin = sys.argv[3]
d = sys.argv[4]
try:
    web = json.load(open(d + "/web"))
    assert web.get("ok") is True and isinstance(web.get("subs"), list)
    allow = {str(x) for x in web["subs"] if re.fullmatch(r"[0-9]{1,12}", str(x))}
except Exception:
    print("FEHLER webseite"); sys.exit(0)
try:
    users = json.load(open(d + "/nc"))
    assert isinstance(users, dict)
except Exception:
    print("FEHLER nextcloud"); sys.exit(0)
try: st = json.load(open(d + "/st"))
except Exception: st = {}
ours = [str(x) for x in st.get("deaktiviert", []) if re.fullmatch(r"[0-9]{1,12}", str(x))]
oidc = {}
for uid, info in users.items():
    if uid == admin or not re.fullmatch(r"[0-9]{1,12}", uid): continue
    info = info if isinstance(info, dict) else {}
    if str(info.get("backend", "")) != "user_oidc": continue   # nur Konten der GhostID-Anmeldung – im Zweifel nie anfassen
    oidc[uid] = info.get("enabled", True) is not False
dis = sorted(u for u, en in oidc.items() if u not in allow and en and u not in ours)
ena = sorted(u for u in ours if u in allow and u in oidc)
keep = sorted(u for u in ours if u in oidc and u not in allow)
if len(dis) > mx and mode != "alle":
    print("ZUVIEL %d" % len(dis)); sys.exit(0)
for u in dis: print("D " + u)
for u in ena: print("E " + u)
print("K " + ",".join(keep))'
nc_sync_count() { [ -s "$NC_SYNC_STATE" ] && python3 -I -c 'import json,sys; print(len(json.load(open(sys.argv[1])).get("deaktiviert", [])))' "$NC_SYNC_STATE" 2>/dev/null || echo 0; }
nc_sync() {   # nc_sync [auto|jetzt|alle|status] → 0 abgeglichen/nichts zu tun, 1 Fehler (nichts verändert)
    local mode=${1:-jetzt} tmp plan line u done_d=() done_e=() keep=() keep_k=() fehl=0 tomorrow
    nc_load
    [ "$mode" = auto ] && { nc_office_watch || true; }   # Office-Wächter (Collabora ↔ Ersatz) im selben 10-Minuten-Lauf
    [ "$mode" = status ] || nc_store_expire
    if [ "$mode" = status ]; then
        echo "Zugangs-Abgleich (Recht cloud.access → Nextcloud), alle 10 Minuten: vom Abgleich deaktiviert: $(nc_sync_count)"
        [ -s "$NC_SYNC_STATE" ] && python3 -I -c 'import json,sys,time; d=json.load(open(sys.argv[1])); print("  zuletzt: " + time.strftime("%d.%m.%Y %H:%M", time.localtime(d.get("zeit", 0))) + " · deaktiviert: " + (", ".join(d.get("deaktiviert", [])) or "–"))' "$NC_SYNC_STATE" 2>/dev/null
        return 0
    fi
    if ! want web || [ ! -f "${WEB_DIR:-/nonexistent}/tools/nextcloud-oidc.php" ]; then [ "$mode" = auto ] || warn "Zugangs-Abgleich: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    nc_dc ps --status running --services </dev/null 2>/dev/null | grep -qx app || { [ "$mode" = auto ] || warn "Zugangs-Abgleich: Nextcloud läuft nicht – übersprungen."; return 0; }
    tmp=$(mktemp -d)   # 0700 root – Listen können groß sein, darum Dateien statt Umgebung (E2BIG)
    if ! (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/nextcloud-oidc.php" liste) > "$tmp/web" 2>/dev/null; then rm -rf "$tmp"; warn "Zugangs-Abgleich: Webseite antwortet nicht – nichts verändert."; return 1; fi
    if ! nc_occ user:list --info --output=json --limit=100000 </dev/null 2>/dev/null | sed -n '/^{/,$p' > "$tmp/nc"; then rm -rf "$tmp"; warn "Zugangs-Abgleich: Nextcloud-Konten nicht lesbar – nichts verändert."; return 1; fi
    nc_usage_write "$tmp/nc" || true   # Belegung + Quotas für Status/Zentrale (aus derselben Kontenliste)
    nc_hb_grenze "$tmp/nc" || true   # harte Budget-Grenze: bei 100 % keine neuen Uploads, Freigabe unter 98 %
    if [ -s "$NC_SYNC_STATE" ]; then cp "$NC_SYNC_STATE" "$tmp/st"; else echo '{}' > "$tmp/st"; fi
    plan=$(python3 -I -c "$NC_SYNC_PY" "$mode" "$NC_SYNC_MAX" "$NC_ADMIN_NAME" "$tmp") || plan='FEHLER python'
    rm -rf "$tmp"
    case "$plan" in
        FEHLER*) warn "Zugangs-Abgleich: unerwartete Antwort (${plan#FEHLER }) – nichts verändert."; return 1 ;;
        ZUVIEL*) warn "Zugangs-Abgleich: ${plan#ZUVIEL } Konten würden auf einmal deaktiviert (Grenze $NC_SYNC_MAX) – nichts verändert. Prüfen, dann: ghostnode nextcloud sync alle"; return 1 ;;
    esac
    tomorrow=$(date -d tomorrow +%F 2>/dev/null || date +%F)
    while IFS= read -r line; do
        u=${line#? }
        case "$line" in
            "D "*) if nc_run_log nc_occ user:disable "$u" </dev/null; then
                       done_d+=("$u")
                       nc_run_log nc_occ user:auth-tokens:delete "$u" --last-used-before="$tomorrow" </dev/null || warn "Nextcloud-Konto $u deaktiviert; App-Passwörter nicht gelöscht (sind mit dem deaktivierten Konto ohnehin wirkungslos)."
                   else fehl=1; fi ;;
            "E "*) if nc_run_log nc_occ user:enable "$u" </dev/null; then done_e+=("$u"); else fehl=1; keep+=("$u"); fi ;;
            "K "*) [ -n "$u" ] && IFS=, read -r -a keep_k <<<"$u" && keep+=("${keep_k[@]}") ;;
        esac
    done <<<"$plan"
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; GN_L="${keep[*]:-} ${done_d[*]:-}" python3 -I -c 'import json,os,time; l=sorted(set(x for x in os.environ["GN_L"].split() if x.isdigit())); print(json.dumps({"deaktiviert": l, "zeit": int(time.time())}))' > "$NC_SYNC_STATE.tmp" ) \
        && chmod 600 "$NC_SYNC_STATE.tmp" && mv -f "$NC_SYNC_STATE.tmp" "$NC_SYNC_STATE"
    if [ "${#done_d[@]}" -gt 0 ] || [ "${#done_e[@]}" -gt 0 ] || [ "$mode" != auto ]; then
        ok "Nextcloud-Zugang abgeglichen: ${#done_d[@]} deaktiviert, ${#done_e[@]} wieder aktiviert (Recht cloud.access)"
        nc_state
    fi
    return $fehl
}
nc_selfcheck() {   # nach install/update: laut, wenn etwas nicht stimmt → 0 ok, 1 Fehler (Gründe als „fail“)
    local bad=0 j td b o
    j=$(nc_status_json) || j=''; [ -n "$j" ] || j='{}'
    if [ "$(nc_st "$j" installed)" = 1 ] && [ "$(nc_st "$j" maintenance)" = 0 ] && [ "$(nc_st "$j" versionstring)" = "${NC_INSTALLED:-}" ]; then ok "Selbsttest: occ status – Nextcloud ${NC_INSTALLED}, keine Wartung"
    else fail "Selbsttest: occ status meldet nicht „eingerichtet, keine Wartung, Version ${NC_INSTALLED:-?}“"; bad=1; fi
    td=$(nc_occ config:system:get trusted_domains </dev/null 2>/dev/null) || td=''
    if [ "$td" = "$NC_HOST" ]; then ok "Selbsttest: trusted_domains = $NC_HOST"; else fail "Selbsttest: trusted_domains ist nicht genau $NC_HOST"; bad=1; fi
    if [ "${NC_SSO:-0}" = 1 ]; then
        if nc_occ user_oidc:provider </dev/null 2>/dev/null | grep -qw "$NC_PROVIDER"; then ok "Selbsttest: Anbieter „$NC_PROVIDER“ in user_oidc eingetragen"
        else fail "Selbsttest: Anbieter „$NC_PROVIDER“ fehlt in user_oidc"; bad=1; fi
        o=$(nc_dc exec -T -u www-data app php -d error_reporting=0 -r '$c = stream_context_create(["http" => ["timeout" => 10]]); echo (string)@file_get_contents("https://'"$DOMAIN"'/.well-known/openid-configuration", false, $c);' </dev/null 2>/dev/null) || o=''
        if [ "$(nc_st "${o:-x}" issuer)" = "https://$DOMAIN" ]; then ok "Selbsttest: Container erreicht die Anmeldung der Webseite (https://$DOMAIN)"
        else fail "Selbsttest: Container erreicht https://$DOMAIN/.well-known/openid-configuration nicht (extra_hosts/host-gateway, Firewall 443?)"; bad=1; fi
    fi
    if [ -s "$NC_LE_LIVE/$NC_HOST/fullchain.pem" ]; then
        b=$(curl --noproxy '*' -sk -m 15 --resolve "$NC_HOST:443:127.0.0.1" "https://$NC_HOST/status.php" 2>/dev/null) || b=''
        if [ "$(nc_st "${b:-x}" installed)" = 1 ] && [ "$(nc_st "$b" maintenance)" = 0 ]; then ok "Selbsttest: https://$NC_HOST/status.php über nginx"
        else fail "Selbsttest: https://$NC_HOST/status.php antwortet über nginx nicht richtig"; bad=1; fi
    else warn "Selbsttest: ohne Zertifikat keine Prüfung über https://$NC_HOST (DNS prüfen, dann: ghostnode nextcloud install)"; fi
    if [ "${NC_OFFICE:-0}" = 1 ]; then nc_office_selfcheck || bad=1; fi
    return $bad
}

nc_install() {   # einrichten oder (wenn schon da) auf die feste Version bringen – wiederholbar
    nc_load
    local fresh=0; nc_installed || fresh=1
    if [ "$fresh" = 0 ] && [ -n "${NC_WANT_HOST:-}" ] && [ "$NC_WANT_HOST" != "$NC_HOST" ]; then
        die "Nextcloud läuft schon unter $NC_HOST – die Adresse lässt sich nachträglich nicht ändern (Freigabe-Links, Clients, trusted_domains)."
    fi
    nc_preflight
    nc_hb_guard   # Hauptspeicher Storage Box: ohne eingehängte, geprüfte Box kein Start (sonst nichts)
    if [ -z "${NC_INSTALLED:-}" ]; then   # behaltene Daten (nach „remove“) einer anderen Version: nie still vom Einstieg des Abbilds upgraden lassen
        local kept; [ -L "$NC_DATA/html/version.php" ] && die "$NC_DATA/html/version.php ist ein Link – bitte prüfen (Code-Ordner gehört www-data)."
        kept=$(sed -n "s/^[$]OC_VersionString = '\([0-9.]*\)';.*/\1/p" "$NC_DATA/html/version.php" 2>/dev/null | head -1) || kept=""
        if [ -n "$kept" ] && [ "$kept" != "$NC_VERSION" ]; then
            die "Hier liegen noch Daten von Nextcloud $kept ($NC_DATA), fest eingetragen ist $NC_VERSION – ohne Sicherungspunkt wird nichts umgestellt. Erst mit Version $kept wieder einrichten (dann ghostnode nextcloud update) oder die Daten bewusst entfernen."
        fi
    fi
    NC_PRE_FRESH=0; NC_PRE_CFG=0; NC_OWN_INSTALL=0
    if [ -z "${NC_INSTALLED:-}" ]; then nc_pre_record; fi   # VOR jedem Start festhalten, was schon da war (root, ohne Links zu folgen)
    step "Nextcloud $NC_VERSION – $NC_HOST"
    nc_docker
    need_port "$NC_PORT" docker-proxy
    : >> "$NC_LOG"; chmod 600 "$NC_LOG"
    nc_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode nextcloud install“ setzt fort)
    nc_env_ensure
    NC_FIRST=0
    if [ -n "${NC_INSTALLED:-}" ] && [ "$NC_INSTALLED" != "$NC_VERSION" ]; then
        nc_step_ok "$NC_INSTALLED" "$NC_VERSION" || die "$NC_STEP_WHY"
    fi
    if [ -z "${NC_INSTALLED:-}" ]; then   # noch nie fertig installiert (oder nach „remove“): neues Abbild
        NC_IMAGE_RUN=$NC_IMAGE; NC_RUN_VERSION=$NC_VERSION
        nc_db_pw "$(nc_env_get NC_DB_PASS)"
    else NC_RUN_VERSION=$NC_INSTALLED; fi
    nc_dbproxy
    nc_files
    if ! docker image inspect "$NC_IMAGE_RUN" >/dev/null 2>&1 || ! docker image inspect "$NC_KV_IMAGE" >/dev/null 2>&1; then
        nc_run_log nc_dc pull -q || die "Abbilder nicht ladbar (Docker Hub erreichbar?) – Protokoll: $NC_LOG"
        ok "Abbilder geladen (Tag + Digest geprüft)"
    fi
    nc_nginx   # Port 80 (ACME) + 503 auf 443 – der Web-Installer ist nie erreichbar
    local j
    if [ -z "${NC_INSTALLED:-}" ] && [ "$NC_PRE_CFG" = 0 ]; then
        # Erstinstallation komplett ohne Netz (Wegwerf-Container, network_mode none): Code kopieren, installieren, prüfen – erst danach der
        # normale Stapel mit Netz. So kann niemand (auch kein Prozess auf dem Server über die Bridge-IP) den Web-Installer vorher benutzen.
        [ "$NC_PRE_FRESH" = 1 ] || die "Keine frühere Nextcloud-Installation erkennbar, aber die Datenbank „$NC_DB_NAME“ hat schon $NC_PRE_TABLES Tabelle(n) bzw. $NC_DATA/data ist nicht leer – es wird NICHTS installiert und NICHTS gelöscht. Bitte prüfen (Reste einer alten Installation? Backup?) und bewusst bereinigen, dann erneut: ghostnode nextcloud install"
        nc_dc down --remove-orphans >/dev/null 2>&1 || true   # kein Container mit Netz aus einem abgebrochenen früheren Lauf darf weiterlaufen
        NC_OFFLINE=1; nc_files
        nc_run_log nc_dc run --rm --no-deps -T -e NEXTCLOUD_UPDATE=1 app true || die "Nextcloud-Code nicht eingerichtet (Container ohne Netz) – Protokoll: $NC_LOG"
        j=$(nc_status_json) || j=''; [ -n "$j" ] || j='{}'
        [ "$(nc_st "$j" installed)" = 1 ] && die "Nextcloud meldet sich als eingerichtet, obwohl vorher keine Installation da war und dieser Lauf noch nichts installiert hat – wird NICHT übernommen und nichts gelöscht. Bitte $NC_DATA und die Datenbank „$NC_DB_NAME“ prüfen."
        nc_first_install
        NC_AUFBEWAHRUNG=${NC_AUFBEWAHRUNG:-an}   # neue, leere Installation: Löschfristen gleich mitsetzen (nichts da, was wegfallen könnte)
        NC_INSTALLED=$NC_VERSION; NC_IMAGE_RUN=$NC_IMAGE; nc_save
        NC_OFFLINE=0; nc_files
        nc_run_log nc_dc up -d --remove-orphans || die "Nextcloud startet nicht – Protokoll: $NC_LOG"
        nc_wait_ver "$NC_VERSION" || die "Nextcloud antwortet nach der Installation nicht – Protokoll: $NC_LOG"
    else
        nc_run_log nc_dc up -d --remove-orphans || die "Nextcloud startet nicht – Protokoll: $NC_LOG"
        nc_wait_occ || die "Nextcloud antwortet nicht (occ) – Protokoll: ghostnode nextcloud logs"
        j=$(nc_status_json) || j='{}'
        if [ -z "${NC_INSTALLED:-}" ]; then   # Daten von früher (nach „remove“ behalten) – nur, weil VOR dem Start schon config.php da war
            [ "$(nc_st "$j" installed)" = 1 ] || die "Behaltene Daten in $NC_DATA, aber Nextcloud meldet sich nicht als eingerichtet – nichts verändert. Bitte prüfen (ghostnode nextcloud logs)."
            nc_adopt_assert
            NC_INSTALLED=$(nc_st "$j" versionstring); nc_save
            ok "Behaltene Nextcloud-Daten übernommen ($NC_INSTALLED)"
        fi
    fi
    if [ "$NC_INSTALLED" != "$NC_VERSION" ]; then nc_upgrade
    elif [ "$NC_IMAGE_RUN" != "$NC_IMAGE" ]; then   # gleiche Version, neu gebautes Abbild (Sicherheitsupdates der Basis): nur Container ersetzen
        nc_run_log docker pull -q "$NC_IMAGE" || die "Abbild nicht ladbar – Nextcloud bleibt, wie es war."
        NC_IMAGE_RUN=$NC_IMAGE; nc_files; nc_run_log nc_dc up -d --remove-orphans || die "Nextcloud startet nicht – Protokoll: $NC_LOG"
        nc_wait_ver "$NC_VERSION" || die "Nextcloud antwortet nach dem Abbild-Wechsel nicht – Protokoll: $NC_LOG"
        nc_save; ok "Abbild erneuert (gleiche Version $NC_VERSION, neuer Digest)"
    fi
    nc_configure
    [ "$NC_FIRST" = 1 ] && nc_after_upgrade
    nc_oidc_app || true
    nc_cert
    nc_sso
    nc_mail
    if [ "$NC_READY" != 1 ]; then   # erst jetzt (eingerichtet + geprüft) bekommt der Container seinen Port – vorher nur im Container erreichbar
        NC_READY=1; nc_save; nc_files
        nc_run_log nc_dc up -d --remove-orphans || die "Nextcloud startet mit Port nicht – Protokoll: $NC_LOG"
        nc_wait_ver "$NC_INSTALLED" || die "Nextcloud antwortet nach dem Freigeben des Ports nicht – Protokoll: $NC_LOG"
    fi
    nc_save
    nc_nginx
    nc_unit
    nc_backup_hook
    if [ "${NC_OFFICE:-0}" = 1 ]; then nc_office_apply update || warn "Office: nicht vollständig eingerichtet – Hinweise oben (ghostnode nextcloud office status)"; fi   # solange Office an ist: bei install/update nachziehen
    nc_sync jetzt || true
    nc_state
    nc_check
    if [ "$fresh" = 1 ] || [ "$NC_FIRST" = 1 ]; then
        [ "$NC_FIRST" = 1 ] && nc_admin_note
        echo
        echo "  ${c_b}Nextcloud:${c_0} https://$NC_HOST"
        echo "   1. DNS: $NC_HOST  A  $(public_ip 2>/dev/null || echo '<Server-IP>')  – ohne Eintrag kein Zertifikat (dann erneut: ghostnode nextcloud install)."
        echo "   2. Webseite → Zentrale → Rollen: Recht „cloud.access“ an die Rollen geben, die Nextcloud nutzen dürfen (auch dir selbst)."
        echo "   3. Anmeldung: https://$NC_HOST → „Mit GhostID anmelden“ (Notzugang: /login?direct=1 mit dem Notfall-Admin)."
        echo "   4. Optional: Externer Speicher (Storage Box, EIGENER Sub-Account): ghostnode nextcloud speicher an --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN"
    fi
    nc_selfcheck || die "Nextcloud-Selbsttest fehlgeschlagen – Gründe oben (ghostnode nextcloud logs). Einrichtung ist sonst durchgelaufen; nach der Korrektur: ghostnode nextcloud update"
}
nc_push_cmd() {   # ghostnode nextcloud push [an|aus|status] – Push-Benachrichtigungen der Handy-Apps (US-Anbieter dahinter)
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    local a
    case "${1:-status}" in
        status) echo "Push an Handy-Apps: $([ "$NC_PUSH" = 1 ] && echo an || echo 'aus (Standard)') – über den Push-Proxy von Nextcloud und dann Apple (APNs) bzw. Google (FCM)" ;;
        an)
            echo "  Push läuft über push-notifications.nextcloud.com und von dort über Apple/Google – US-Anbieter (CLOUD Act/FISA: US-Behörden"
            echo "  können Zugriff verlangen). Inhalte sind Ende-zu-Ende-verschlüsselt, Metadaten (wann, welches Gerät) nicht. Ohne Push holen"
            echo "  die Apps neue Nachrichten beim Öffnen. Zusätzlich geht damit has_internet_connection auf true (App-Store bleibt aus)."
            if [[ " ${ARGS[*]} " != *" --ja "* ]]; then [ -t 0 ] || die "Bestätigen: im Terminal ausführen oder --ja angeben."; read -r -p "  Trotzdem einschalten? Tippe ja: " a; [ "$a" = ja ] || die "Abgebrochen."; fi
            NC_PUSH=1 ;;
        aus) NC_PUSH=0 ;;
        *) die "Aufruf: ghostnode nextcloud push [an|aus|status]" ;;
    esac
    nc_set has_internet_connection --type=boolean --value="$(nc_net_val)" || die "Einstellung nicht übernommen – läuft Nextcloud?"
    nc_save; nc_state
    ok "Push an Handy-Apps: $([ "$NC_PUSH" = 1 ] && echo an || echo aus)"
}
nc_store_apply() {   # App-Store-Schalter + Internet-Schalter nach NC_APPSTORE_BIS/NC_PUSH setzen
    nc_set appstoreenabled --type=boolean --value="$(nc_store_open && echo true || echo false)" && nc_set has_internet_connection --type=boolean --value="$(nc_net_val)"
}
nc_store_expire() {   # vom Abgleich-Timer (alle 10 Minuten): abgelaufenes App-Store-Fenster schließen – auch nach Neustart/abgebrochenem Befehl
    [ "${NC_APPSTORE_BIS:-0}" -gt 0 ] && ! nc_store_open || return 0
    NC_APPSTORE_BIS=0
    nc_store_apply >/dev/null 2>&1 || { warn "App-Store-Fenster abgelaufen, Schließen fehlgeschlagen – nächster Versuch in 10 Minuten."; NC_APPSTORE_BIS=1; return 0; }
    nc_save; logger -t ghostnode "Nextcloud: App-Store-Fenster abgelaufen und geschlossen" 2>/dev/null || true
    return 0
}
nc_appstore_cmd() {   # ghostnode nextcloud appstore [status|an [--minuten=N]|aus] – App-Store nur für ein Zeitfenster (Standard 60, höchstens 480 Minuten)
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    local min=${NC_STORE_MIN:-60}
    case "${1:-status}" in
        status)
            if nc_store_open; then echo "App-Store: offen bis $(date -d "@$NC_APPSTORE_BIS" '+%d.%m.%Y %H:%M') – schließt sich dann selbst (ghostnode nextcloud appstore aus = sofort)"
            else echo "App-Store: zu (Standard) – öffnen für eine Stunde: ghostnode nextcloud appstore an [--minuten=N]"; fi
            return 0 ;;
        an|auf)
            [[ "$min" =~ ^[0-9]{1,3}$ ]] && [ "$min" -ge 5 ] && [ "$min" -le 480 ] || die "--minuten=5 … 480"
            NC_APPSTORE_BIS=$(( $(date +%s) + min * 60 ))
            echo "  App-Store (apps.nextcloud.com, Nextcloud GmbH, Deutschland) für $min Minuten offen: Apps unter Apps → Entdecken/Kategorien."
            echo "  Apps sind von Nextcloud signiert, kommen aber von Dritten – nur bekannte Apps installieren. Solange das Fenster offen ist,"
            echo "  steht has_internet_connection auf true (Verbindungsprüfung; mit eingeschaltetem Push auch Push über US-Anbieter)."
            echo "  Updates der installierten Store-Apps im Fenster: ghostnode nextcloud occ app:update --all" ;;
        aus|zu) NC_APPSTORE_BIS=0 ;;
        *) die "Aufruf: ghostnode nextcloud appstore [status|an [--minuten=N]|aus]" ;;
    esac
    nc_store_apply || die "Einstellung nicht übernommen – läuft Nextcloud?"
    nc_save; nc_state
    if nc_store_open; then ok "App-Store offen bis $(date -d "@$NC_APPSTORE_BIS" '+%H:%M') – schließt sich danach selbst"; else ok "App-Store zu"; fi
}
# ---- Office (Collabora + Ersatz): ghostnode nextcloud office [an|aus|ersatz|auto an|aus|status|pruefen]
nc_office_wait() {   # bis Collabora am lokalen Port antwortet → 0 ok
    local i
    for i in $(seq 1 "$NC_OFFICE_WAIT"); do
        [ "$(curl --noproxy '*' -s -m 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$NC_OFFICE_PORT/hosting/discovery" 2>/dev/null)" = 200 ] && return 0
        sleep 4
    done
    return 1
}
nc_office_reach() {   # kann der Nextcloud-Container Collabora über die öffentliche Adresse erreichen (HTTPS, Zertifikat geprüft)? → 0 ja
    local o
    nc_host_ok "$NC_OFFICE_HOST" || return 1
    o=$(nc_dc exec -T -u www-data app php -d error_reporting=0 -r '$c = stream_context_create(["http" => ["timeout" => 10]]); echo (string)@file_get_contents("https://'"$NC_OFFICE_HOST"'/hosting/discovery", false, $c);' </dev/null 2>/dev/null) || o=''
    [[ "$o" == *wopi-discovery* ]]
}
nc_office_wait_once() { [ "$(curl --noproxy '*' -s -m 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$NC_OFFICE_PORT/hosting/discovery" 2>/dev/null)" = 200 ]; }
nc_svc_running() { local r; r=$(nc_dc ps --status running --services 2>/dev/null </dev/null) || r=''; grep -qx "$1" <<<"$r"; }   # (Zwischenspeicher statt Pipe: grep -q + pipefail meldet sonst „Fehler“)
nc_office_running() { nc_svc_running office; }
nc_office_cert_ok() { [ -s "$NC_LE_LIVE/$NC_OFFICE_HOST/fullchain.pem" ] && [ -s "$NC_LE_LIVE/$NC_OFFICE_HOST/privkey.pem" ]; }
nc_office_healthy() {   # „gesund“: Container läuft, Collabora antwortet lokal (/hosting/discovery) und – mit Zertifikat – Nextcloud erreicht es über die öffentliche Adresse → 0 gesund
    nc_office_running && nc_office_wait_once || return 1
    if nc_office_cert_ok; then nc_office_reach || return 1; fi
    return 0
}
# Zustand des Office-Wechsels: eigene kleine Datei (0640 root:root, Zeilen „Schlüssel=Wert“, beim Lesen streng geprüft) – so bleibt nextcloud.conf in Ruhe.
# mode: eigen = Nextcloud nutzt den eigenen Collabora-Container · ersatz = die eingebaute CODE (App richdocumentscode) · leer = noch nie von hier eingestellt
# by: auto = der Abgleich hat umgeschaltet (darf auch zurückschalten) · manual = von Hand (bleibt, bis jemand „office an“ sagt)
nc_office_st_load() {
    OFS_MODE=''; OFS_AUTO=1; OFS_BY=manual; OFS_FAILS=0; OFS_OKS=0; OFS_SWITCHED=0; OFS_REASON=''; OFS_CHECKED=0; OFS_HEALTHY=''
    [ -s "$NC_OFFICE_STATE" ] || return 0
    local k v
    while IFS='=' read -r k v; do
        case "$k" in
            mode) [[ "$v" =~ ^(eigen|ersatz)$ ]] && OFS_MODE=$v ;;
            auto) [[ "$v" =~ ^[01]$ ]] && OFS_AUTO=$v ;;
            by) [[ "$v" =~ ^(auto|manual)$ ]] && OFS_BY=$v ;;
            fails) [[ "$v" =~ ^[0-9]{1,6}$ ]] && OFS_FAILS=$v ;;
            oks) [[ "$v" =~ ^[0-9]{1,6}$ ]] && OFS_OKS=$v ;;
            switched) [[ "$v" =~ ^[0-9]{1,12}$ ]] && OFS_SWITCHED=$v ;;
            checked) [[ "$v" =~ ^[0-9]{1,12}$ ]] && OFS_CHECKED=$v ;;
            reason) [[ "$v" =~ ^[a-z_]{1,24}$ ]] && OFS_REASON=$v ;;   # nur feste Kennwörter, nie freier Text
            healthy) [[ "$v" =~ ^[01]$ ]] && OFS_HEALTHY=$v ;;
        esac
    done < "$NC_OFFICE_STATE"
    return 0
}
nc_office_st_save() {
    install -d -m 0750 "$CONF_DIR"
    ( umask 027; printf 'mode=%s\nauto=%s\nby=%s\nfails=%s\noks=%s\nswitched=%s\nreason=%s\nchecked=%s\nhealthy=%s\n' \
        "$OFS_MODE" "$OFS_AUTO" "$OFS_BY" "$OFS_FAILS" "$OFS_OKS" "$OFS_SWITCHED" "$OFS_REASON" "$OFS_CHECKED" "$OFS_HEALTHY" > "$NC_OFFICE_STATE.tmp" ) \
        && chmod 640 "$NC_OFFICE_STATE.tmp" && mv -f "$NC_OFFICE_STATE.tmp" "$NC_OFFICE_STATE"
}
nc_office_log() { printf '%s [office] %s\n' "$(date '+%F %T')" "$*" >> "$NC_LOG" 2>/dev/null || true; }   # jeder Wechsel/Befund ins Nextcloud-Protokoll (keine Geheimnisse)
nc_office_json() {   # Felder für die Zentrale (nextcloud.json) – nur Kennwörter und Zahlen
    nc_office_st_load
    printf '"office_mode":"%s","office_auto":%s,"office_by":"%s","office_switched":%s,"office_reason":"%s","office_healthy":%s,"office_checked":%s,"office_warn":%s' \
        "${OFS_MODE:-}" "$([ "$OFS_AUTO" = 1 ] && echo true || echo false)" "$OFS_BY" "$OFS_SWITCHED" "$OFS_REASON" \
        "$([ "$OFS_HEALTHY" = 1 ] && echo true || { [ "$OFS_HEALTHY" = 0 ] && echo false || echo null; })" "$OFS_CHECKED" \
        "$({ [ "${NC_OFFICE:-0}" = 1 ] && { { [ "$OFS_MODE" = ersatz ] && [ "$OFS_BY" = auto ]; } || [ "$OFS_HEALTHY" = 0 ]; }; } && echo true || echo false)"
}
nc_app_ver() {   # nc_app_ver ID → Version der installierten App (custom_apps oder apps), sonst nichts
    local v
    v=$(nc_dc exec -T -u www-data app sed -n '/<version>/{s#.*<version>\([0-9.]*\)</version>.*#\1#p;q}' "/var/www/html/custom_apps/$1/appinfo/info.xml" "/var/www/html/apps/$1/appinfo/info.xml" </dev/null 2>/dev/null) || true
    if [[ "$v" =~ ^[0-9]+(\.[0-9]+)*$ ]]; then printf '%s' "$v"; fi
    return 0
}
nc_office_code_app() {   # Id der installierten eingebauten CODE (Ersatz): richdocumentscode (x86_64) bzw. richdocumentscode_arm64 → 0; sonst 1
    local a
    for a in richdocumentscode richdocumentscode_arm64; do
        if [ -n "$(nc_app_ver "$a")" ]; then printf '%s' "$a"; return 0; fi
    done
    return 1
}
nc_rd_set() { nc_run_log nc_occ config:app:set richdocuments "$1" --value="$2" </dev/null; }
nc_rd_del() { nc_run_log nc_occ config:app:delete richdocuments "$1" </dev/null || true; }
nc_office_allowlist() {   # wopi_allowlist (eigener Server): nur das Netz des Office-Containers – Collabora ruft über host-gateway zurück, nie über die öffentliche IP
    printf '%s' "$NC_OFFICE_SUBNET"
}
nc_office_allowlist_ersatz() {   # wopi_allowlist (Ersatz): die eingebaute CODE ruft aus dem App-Container zurück – App-Netz, localhost und (Hairpin) die eigene öffentliche Adresse; nie leer
    local ip; ip=$(public_ip 2>/dev/null) || ip=''
    printf '%s,127.0.0.1,::1' "$NC_SUBNET"
    [[ "$ip" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] && printf ',%s' "$ip"
    return 0
}
nc_office_set_eigen() {   # richdocuments → eigener Collabora-Server (nur Werte ohne Geheimnis) → 0 ok
    local bad=0 code u="https://$NC_OFFICE_HOST"
    nc_rd_set wopi_url "$u" || bad=1
    nc_rd_set public_wopi_url "$u" || bad=1
    nc_rd_set wopi_allowlist "$(nc_office_allowlist)" || bad=1
    nc_rd_set disable_certificate_verification no || bad=1
    [ "$bad" = 0 ] && { nc_run_log nc_occ richdocuments:activate-config </dev/null || bad=1; }
    # die eingebaute CODE im Modus „eigen“ ausschalten: ihr proxy.php ist sonst ohne Anmeldung erreichbar und startet coolwsd im App-Container (set_ersatz schaltet sie wieder ein)
    if [ "$bad" = 0 ] && code=$(nc_office_code_app 2>/dev/null); then nc_run_log nc_occ app:disable "$code" </dev/null || warn "Office: eingebaute CODE ($code) nicht ausgeschaltet – ghostnode nextcloud occ app:disable $code"; fi
    return $bad
}
nc_office_set_ersatz() {   # nc_office_set_ersatz APP → dieselben Werte wie die Nextcloud-Option „eingebaute CODE verwenden“ (AdminSettings.vue: wopi_url = <Adresse der App>/proxy.php?req=, Zertifikatsprüfung an) → 0 ok
    local app=$1 bad=0
    nc_run_log nc_occ app:enable "$app" </dev/null || bad=1
    nc_rd_set wopi_url "https://$NC_HOST/custom_apps/$app/proxy.php?req=" || bad=1
    nc_rd_del public_wopi_url
    nc_rd_set wopi_allowlist "$(nc_office_allowlist_ersatz)" || bad=1   # nie leer: sonst nähme WOPI im Ersatz Anfragen von überall an
    nc_rd_set disable_certificate_verification no || bad=1
    [ "$bad" = 0 ] && { nc_run_log nc_occ richdocuments:activate-config </dev/null || bad=1; }
    return $bad
}
nc_office_apply_mode() {   # nc_office_apply_mode eigen|ersatz BY GRUND → stellt richdocuments um und merkt es sich (Zähler zurück) → 0 ok, 1 Fehler (nichts gemerkt), 2 kein Ersatz installiert
    local to=$1 by=$2 why=$3 code
    case "$to" in
        eigen) nc_office_set_eigen || return 1 ;;
        ersatz) code=$(nc_office_code_app) || return 2; nc_office_set_ersatz "$code" || return 1 ;;
        *) return 1 ;;
    esac
    OFS_MODE=$to; OFS_BY=$by; OFS_REASON=$why; OFS_SWITCHED=$(date +%s); OFS_FAILS=0; OFS_OKS=0
    nc_office_st_save; nc_office_log "Wechsel: $to ($by, $why)"; nc_state
}
nc_office_mode_text() {   # kurzer Text: was nutzt Nextcloud gerade
    local v
    case "${OFS_MODE:-}" in
        eigen) v=${NC_OFFICE_IMAGE#*code:}; echo "eigener Collabora-Server (Collabora ${v%@*})" ;;
        ersatz) v=$(nc_office_code_app 2>/dev/null) || v=richdocumentscode; echo "Ersatz – eingebaute CODE ($v $(nc_app_ver "$v"))" ;;
        *) echo "nicht von hier eingestellt" ;;
    esac
}
nc_office_infra() {   # Zertifikat, nginx, Container, richdocuments (idempotent) → 0 ok, 1 Teilfehler (Hinweise oben)
    nc_host_ok "$NC_OFFICE_HOST" && [ "$NC_OFFICE_HOST" != "$NC_HOST" ] || die "Ungültige Adresse für Office: $NC_OFFICE_HOST (eigene Subdomain, z. B. office.${DOMAIN:-example.org})."
    local rc=0
    nc_office_cert_ok || nc_office_nginx leise   # zuerst Port 80 (Prüfung des Zertifikats), dann das Zertifikat, dann der vollständige Block
    nc_cert "$NC_OFFICE_HOST"
    nc_office_nginx
    nc_files
    if ! docker image inspect "$NC_OFFICE_IMAGE" >/dev/null 2>&1; then
        nc_run_log nc_dc pull -q || { warn "Office-Abbild nicht ladbar (Docker Hub erreichbar?) – Protokoll: $NC_LOG"; return 1; }
        ok "Office-Abbild geladen (Tag + Digest geprüft)"
    fi
    nc_run_log nc_dc up -d --remove-orphans || { warn "Collabora startet nicht – Protokoll: $NC_LOG"; return 1; }
    if nc_office_wait; then ok "Collabora läuft (127.0.0.1:$NC_OFFICE_PORT, RAM-Grenze $NC_OFFICE_MEM)"; else warn "Collabora antwortet noch nicht (ghostnode nextcloud logs) – beim nächsten update erneut geprüft."; rc=1; fi
    if nc_app_pinned richdocuments "$NC_OFFICE_APP_VERSION" "$NC_OFFICE_APP_URL" "$NC_OFFICE_APP_SHA256" 1; then NC_OFFICE_APP=$NC_APP_HAVE; else rc=1; fi
    nc_save; nc_state
    return $rc
}
nc_office_to_eigen() {   # auf den eigenen Server umstellen, ERST wenn er gesund antwortet; bei Fehler zurück auf den Stand davor → 0 ok, 1 nichts geändert/zurückgenommen
    local prev=$OFS_MODE by=${1:-manual} why=${2:-manuell} rc
    if [ -z "$NC_OFFICE_APP" ]; then warn "Office: richdocuments fehlt – Nextcloud unverändert."; return 1; fi
    if ! nc_office_cert_ok; then warn "Office: noch ohne Zertifikat für $NC_OFFICE_HOST (DNS: $NC_OFFICE_HOST A $(public_ip 2>/dev/null || echo '<Server-IP>')) – Nextcloud unverändert, dann: ghostnode nextcloud office an"; return 1; fi
    if ! nc_office_healthy; then warn "Office: Collabora antwortet nicht gesund (lokal oder über https://$NC_OFFICE_HOST) – Nextcloud unverändert (ghostnode nextcloud logs)."; return 1; fi
    if nc_office_apply_mode eigen "$by" "$why"; then rc=0; else rc=$?; fi
    if [ "$rc" != 0 ]; then
        warn "Office: Umstellen auf https://$NC_OFFICE_HOST fehlgeschlagen (richdocuments) – Rücknahme auf den Stand davor."
        if [ "$prev" != eigen ] && nc_office_code_app >/dev/null 2>&1; then nc_office_set_ersatz "$(nc_office_code_app)" || warn "Rücknahme auf den Ersatz ebenfalls fehlgeschlagen – ghostnode nextcloud office status"; fi
        return 1
    fi
    ok "Office: Nextcloud nutzt jetzt den eigenen Collabora-Server https://$NC_OFFICE_HOST (wopi_url + public_wopi_url, WOPI nur aus $(nc_office_allowlist), Zertifikatsprüfung an)"
}
nc_office_apply() {   # nc_office_apply an|update – Office einrichten bzw. bei install/update nachziehen (idempotent) → 0 ok, 1 Teilfehler
    local kind=${1:-update} rc=0
    step "Nextcloud Office (Collabora) – $NC_OFFICE_HOST"
    nc_office_infra || rc=1
    nc_office_st_load
    if [ "$kind" = update ] && [ "$OFS_MODE" = ersatz ]; then
        ok "Office: Nextcloud läuft auf dem Ersatz (eingebaute CODE) – zurück zum eigenen Server: ghostnode nextcloud office an$([ "$OFS_BY" = auto ] && [ "$OFS_AUTO" = 1 ] && echo ' (oder automatisch, sobald er wieder gesund ist)')"
    elif [ "$kind" = update ] && [ "$OFS_MODE" = eigen ]; then
        if nc_office_healthy; then nc_office_set_eigen || { warn "Office: Einstellungen von richdocuments nicht (vollständig) übernommen – Protokoll: $NC_LOG"; rc=1; }
        else warn "Office: Collabora ist nicht gesund – Einstellungen unverändert (der 10-Minuten-Abgleich entscheidet über den Ersatz)."; rc=1; fi
    else
        nc_office_to_eigen manual manuell || rc=1
    fi
    nc_save; nc_state; nc_web_office
    return $rc
}
nc_office_selfcheck() {   # → 0 ok, 1 Fehler (Gründe als „fail“)
    local bad=0
    if nc_office_running; then ok "Selbsttest: Collabora-Container läuft"; else fail "Selbsttest: Collabora-Container läuft nicht (ghostnode nextcloud logs)"; bad=1; fi
    if nc_office_cert_ok; then
        if nc_office_reach; then ok "Selbsttest: Nextcloud erreicht https://$NC_OFFICE_HOST/hosting/discovery (Zertifikat geprüft)"
        else fail "Selbsttest: Nextcloud erreicht https://$NC_OFFICE_HOST nicht (DNS-Eintrag $NC_OFFICE_HOST? Der Server muss seine eigene öffentliche Adresse aus dem Container erreichen; Firewall 443?)"; bad=1; fi
    else warn "Selbsttest: Office ohne Zertifikat – DNS: $NC_OFFICE_HOST A $(public_ip 2>/dev/null || echo '<Server-IP>'), dann: ghostnode nextcloud office an"; fi
    return $bad
}
nc_office_watch() {   # Wächter im 10-Minuten-Abgleich: Container prüfen; 2× hintereinander ungesund → Ersatz + Warnung; 2× gesund → zurück (nur wenn die Automatik umgeschaltet hat) → immer 0
    nc_load
    [ "${NC_OFFICE:-0}" = 1 ] && [ "${NC_READY:-0}" = 1 ] || return 0
    nc_office_st_load
    [ "$OFS_AUTO" = 1 ] || return 0
    nc_svc_running app || return 0   # Nextcloud selbst steht (Update/Wartung): nichts werten
    local now h=0 prev_h=$OFS_HEALTHY since
    now=$(date +%s); since=$((now - OFS_SWITCHED))
    nc_office_healthy && h=1
    if [ "$h" = 1 ]; then OFS_OKS=$((OFS_OKS + 1)); OFS_FAILS=0; else OFS_FAILS=$((OFS_FAILS + 1)); OFS_OKS=0; nc_office_log "Collabora ungesund ($OFS_FAILS. Prüfung hintereinander)"; fi
    OFS_HEALTHY=$h; OFS_CHECKED=$now
    if [ "$OFS_MODE" = eigen ] && [ "$h" = 0 ] && [ "$OFS_FAILS" -ge "$NC_OFFICE_STRIKES" ]; then
        if ! nc_office_code_app >/dev/null 2>&1; then
            [ "$OFS_FAILS" = "$NC_OFFICE_STRIKES" ] && { warn "Office: Collabora $OFS_FAILS× ungesund, aber kein Ersatz installiert (App richdocumentscode über das App-Store-Fenster: ghostnode nextcloud appstore an)."; nc_office_log "kein Ersatz installiert – kein Wechsel"; }
        elif [ "$OFS_BY" = auto ] && [ "$since" -lt "$NC_OFFICE_HOLD" ]; then
            nc_office_log "Wechsel auf den Ersatz aufgeschoben (Flatterschutz: letzter Wechsel vor ${since}s, Mindestabstand ${NC_OFFICE_HOLD}s)"
        elif nc_office_apply_mode ersatz auto ungesund; then
            warn "Office: Collabora $NC_OFFICE_STRIKES× hintereinander ungesund – Nextcloud nutzt jetzt den ERSATZ (eingebaute CODE). Prüfen: ghostnode nextcloud office status · Zurück erfolgt automatisch."
        else warn "Office: Umschalten auf den Ersatz fehlgeschlagen (Protokoll: $NC_LOG)."; fi
    elif [ "$OFS_MODE" = ersatz ] && [ "$OFS_BY" = auto ] && [ "$h" = 1 ] && [ "$OFS_OKS" -ge "$NC_OFFICE_STRIKES" ]; then
        if [ "$since" -lt "$NC_OFFICE_HOLD" ]; then nc_office_log "Rückwechsel aufgeschoben (Flatterschutz: letzter Wechsel vor ${since}s, Mindestabstand ${NC_OFFICE_HOLD}s)"
        elif nc_office_apply_mode eigen auto gesund; then ok "Office: Collabora $NC_OFFICE_STRIKES× hintereinander gesund – Nextcloud nutzt wieder den eigenen Server."
        else warn "Office: Rückwechsel auf den eigenen Server fehlgeschlagen – bleibt auf dem Ersatz (Protokoll: $NC_LOG)."; fi
    fi
    nc_office_st_save
    [ "$prev_h" = "$h" ] || nc_state
    return 0
}
nc_office_off() {   # Container + nginx-Block weg; Nextcloud bleibt auf dem Ersatz (falls vorhanden), sonst richdocuments aus – Daten, Zertifikat und App-Dateien bleiben
    local code=''
    code=$(nc_office_code_app 2>/dev/null) || code=''
    nc_office_st_load
    if [ -n "$code" ]; then nc_office_apply_mode ersatz manual aus || warn "Umstellen auf den Ersatz fehlgeschlagen – ghostnode nextcloud office ersatz"
    else nc_run_log nc_occ app:disable richdocuments </dev/null || warn "richdocuments ließ sich nicht ausschalten (läuft Nextcloud?) – ghostnode nextcloud occ app:disable richdocuments"; OFS_MODE=''; nc_office_st_save; fi
    NC_OFFICE=0; nc_save
    nc_office_nginx_off
    nc_files
    nc_run_log nc_dc up -d --remove-orphans || warn "Collabora nicht sauber gestoppt – docker ps prüfen."
    nc_run_log docker network rm "${NC_PROJECT}_office_net" || true
    nc_office_log "Office aus (Container + nginx-Block entfernt, Nextcloud: ${code:+Ersatz $code}${code:-richdocuments aus})"
    nc_state; nc_web_office
    [ -n "$code" ]   # Rückgabe: 0 = Nextcloud bleibt auf dem Ersatz
}
nc_office_status() {
    local run ver code g
    nc_office_st_load
    ver=$(nc_app_ver richdocuments); code=$(nc_office_code_app 2>/dev/null) || code=''
    echo "${c_b}Nextcloud Office${c_0}  eigener Server (Collabora): $([ "$NC_OFFICE" = 1 ] && echo "an – https://$NC_OFFICE_HOST" || echo 'aus (Standard) – einschalten: ghostnode nextcloud office an')"
    echo "  Nextcloud nutzt: $(nc_office_mode_text)"
    echo "  Ersatz:      $([ -n "$code" ] && echo "bereit – $code $(nc_app_ver "$code") (Updates im App-Store-Fenster: ghostnode nextcloud appstore an)" || echo 'nicht installiert (App richdocumentscode über das App-Store-Fenster: ghostnode nextcloud appstore an)')"
    echo "  App:         richdocuments ${ver:-–} (fest: $NC_OFFICE_APP_VERSION)"
    if [ "$NC_OFFICE" = 1 ]; then
        run=$(nc_dc ps --status running --services 2>/dev/null </dev/null || true)
        echo "  Container:   $(grep -qx office <<<"$run" && echo läuft || echo aus) · ${NC_OFFICE_IMAGE%@*} (Tag + Digest fest) · RAM-Grenze $NC_OFFICE_MEM · nur 127.0.0.1:$NC_OFFICE_PORT"
        echo "  Zustand:     Collabora $(nc_office_wait_once && echo 'antwortet' || echo 'antwortet NICHT') lokal · Nextcloud erreicht es: $(nc_office_reach && echo ja || echo nein)"
        nc_office_cert_ok || echo "  ⚠ noch ohne Zertifikat – DNS: $NC_OFFICE_HOST A $(public_ip 2>/dev/null || echo '<Server-IP>'), dann: ghostnode nextcloud office an"
    fi
    g="Automatik:   $([ "$OFS_AUTO" = 1 ] && echo "an (alle 10 min; $NC_OFFICE_STRIKES× ungesund → Ersatz, $NC_OFFICE_STRIKES× gesund → zurück, Mindestabstand $((NC_OFFICE_HOLD / 60)) min)" || echo 'aus (ghostnode nextcloud office auto an)')"
    echo "  $g"
    echo "  Zähler:      ungesund $OFS_FAILS · gesund $OFS_OKS$([ "$OFS_CHECKED" -gt 0 ] && echo " · zuletzt geprüft $(date -d "@$OFS_CHECKED" '+%d.%m.%Y %H:%M')")"
    if [ "$OFS_SWITCHED" -gt 0 ]; then
        echo "  Letzter Wechsel: $(date -d "@$OFS_SWITCHED" '+%d.%m.%Y %H:%M') → $OFS_MODE ($([ "$OFS_BY" = auto ] && echo automatisch || echo 'von Hand'), $OFS_REASON)"
    else echo "  Letzter Wechsel: –"; fi
    [ "$OFS_MODE" = ersatz ] && [ "$OFS_BY" = auto ] && echo "  ⚠ Nextcloud läuft wegen eines kranken Collabora-Containers auf dem ERSATZ – Ursache: ghostnode nextcloud logs"
    return 0
}
nc_office_move_apply() {   # nc_office_move_apply HOST – nginx, Container (server_name), richdocuments; läuft in einer Subshell, jeder Schritt geprüft
    NC_OFFICE_HOST=$1; nc_save || return 1
    nc_office_nginx || return 1
    nc_files || return 1
    nc_run_log nc_dc up -d --remove-orphans || { warn "Collabora startet nicht – Protokoll: $NC_LOG"; return 1; }
    nc_office_wait || { warn "Collabora antwortet nicht."; return 1; }
    nc_office_st_load
    if [ "$OFS_MODE" = eigen ]; then
        nc_office_set_eigen || { warn "richdocuments nicht umgestellt."; return 1; }
        nc_office_reach || { warn "Nextcloud erreicht https://$NC_OFFICE_HOST nicht."; return 1; }
    fi
    nc_state
}
nc_office_move() {   # ghostnode nextcloud office umziehen [zurueck] [--domain=docs.D]
    local new old a
    [ "$NC_OFFICE" = 1 ] || die "Office ist aus – einschalten genügt: ghostnode nextcloud office an (nimmt docs.<domain>, wenn GhostPad dort nicht läuft)."
    [ "${NC_READY:-0}" = 1 ] || die "Nextcloud ist noch nicht fertig eingerichtet."
    case "${1:-}" in '') new=${NC_WANT_OFFICE:-docs.${DOMAIN:-example.org}} ;; zurueck|zurück) new=${NC_WANT_OFFICE:-office.${DOMAIN:-example.org}} ;; *) die "Aufruf: ghostnode nextcloud office umziehen [zurueck] [--domain=docs.${DOMAIN:-example.org}]" ;; esac
    old=$NC_OFFICE_HOST
    if [ "$new" = "$old" ]; then ok "Office läuft schon unter https://$old."; nc_office_nginx; nc_web_office; return 0; fi
    nc_host_ok "$new" && [ "$new" != "$NC_HOST" ] || die "Ungültige Adresse für Office: $new"
    nc_office_taken_by_pad "$new" && die "Auf $new läuft noch GhostPad – zuerst: ghostnode docs umziehen"
    [ "$NO_TLS" != 1 ] && [ -n "${LE_EMAIL:-}" ] || die "Der Umzug braucht HTTPS (Let's Encrypt, E-Mail in setup.conf)."
    nc_office_healthy || die "Collabora ist gerade nicht gesund – zuerst beheben (ghostnode nextcloud office status)."
    step "Office umziehen: $old → $new"
    echo "  DNS $new: $(dns_ok "$new" 2>/dev/null && echo 'zeigt auf diesen Server' || echo "fehlt – A $(public_ip 2>/dev/null || echo '<Server-IP>')")"
    echo "  Schritte: DNS, Zertifikat, nginx, Container, richdocuments, prüfen – bei Fehler zurück auf $old. Offene Dokumente vorher schließen."
    if [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Umziehen bitte im Terminal ausführen oder --yes angeben (nichts verändert)."
        read -r -p "  Jetzt umziehen? Tippe UMZIEHEN: " a; [ "$a" = UMZIEHEN ] || die "Abgebrochen – nichts verändert."
    fi
    if declare -F docs_dns >/dev/null; then ( DOCS_HOST=$new; DOCS_SANDBOX=$new; docs_dns ); fi
    dns_ok "$new" || die "DNS: $new zeigt noch nicht auf diesen Server – nichts verändert. Eintrag setzen, ein paar Minuten warten, Befehl wiederholen."
    if [ ! -s "$NC_LE_LIVE/$new/fullchain.pem" ]; then
        local f="$NC_NGINX_DIR/sites-available/ghostnode-office-umzug.conf" l="$NC_NGINX_DIR/sites-enabled/ghostnode-office-umzug.conf"
        { echo "server {"; echo "    listen 80;"; [ -s /proc/net/if_inet6 ] && echo "    listen [::]:80;"; echo "    server_name $new;"
          echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"; echo "    location / { return 503; }"; echo "}"; } > "$f"
        ln -sf "$f" "$l"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || svc restart nginx; }
        nc_cert "$new"
        rm -f "$l" "$f"; nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
        [ -s "$NC_LE_LIVE/$new/fullchain.pem" ] || die "Zertifikat für $new nicht erhalten – Office bleibt auf $old."
    fi
    local rc=0
    ( nc_office_move_apply "$new" ) || rc=$?
    if [ "$rc" != 0 ]; then
        warn "Office-Umzug fehlgeschlagen – zurück auf $old …"
        ( nc_office_move_apply "$old" ) || warn "Zurückstellen unvollständig – ghostnode nextcloud office an"
        NC_OFFICE_HOST=$old; nc_save; nc_state
        die "Office-Umzug fehlgeschlagen – Office läuft weiter auf $old (Grund oben)."
    fi
    nc_load; nc_web_office
    nc_office_log "Umzug: $old → $new"
    ok "Office läuft jetzt auf https://$new. Zertifikat $old bleibt: certbot delete --cert-name $old"
}
nc_office_cmd() {   # ghostnode nextcloud office [an|aus|ersatz|auto an|aus|status|pruefen]
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    local code
    case "${1:-status}" in
        status) nc_office_status ;;
        an)
            nc_pins_ok || die "Office ist nicht fest eingetragen (NC_OFFICE_* oben im Modul) – nichts installiert."
            [ "${NC_READY:-0}" = 1 ] || die "Nextcloud ist noch nicht fertig eingerichtet – zuerst: ghostnode nextcloud install"
            if [ "$NC_OFFICE" != 1 ]; then nc_office_pick_host
            elif [ -n "${NC_WANT_OFFICE:-}" ] && [ "$NC_WANT_OFFICE" != "$NC_OFFICE_HOST" ]; then die "Office läuft schon unter $NC_OFFICE_HOST – Adresse wechseln: ghostnode nextcloud office umziehen --domain=$NC_WANT_OFFICE"; fi
            nc_host_ok "$NC_OFFICE_HOST" && [ "$NC_OFFICE_HOST" != "$NC_HOST" ] || die "Ungültige Adresse für Office: $NC_OFFICE_HOST (eigene Subdomain, z. B. docs.${DOMAIN:-example.org})."
            ! nc_office_taken_by_pad "$NC_OFFICE_HOST" || die "Auf $NC_OFFICE_HOST läuft GhostPad – andere Adresse wählen oder zuerst: ghostnode docs umziehen"
            NC_OFFICE=1; nc_save
            nc_office_apply an || true
            nc_office_st_load
            echo
            echo "  ${c_b}Office:${c_0} https://$NC_OFFICE_HOST (Dokumente öffnen sich in Nextcloud → Dateien)"
            echo "   1. DNS: $NC_OFFICE_HOST  A  $(public_ip 2>/dev/null || echo '<Server-IP>')  – ohne Eintrag kein Zertifikat (dann erneut: ghostnode nextcloud office an)."
            echo "   2. Wer Nextcloud nutzen darf (Recht cloud.access), darf auch Office; Gruppen-Beschränkungen von Nextcloud Office bleiben unberührt."
            echo "   3. Fällt der Container aus, schaltet der Abgleich selbst auf den Ersatz (eingebaute CODE) und später zurück: ghostnode nextcloud office auto aus schaltet das ab."
            nc_office_selfcheck || die "Office-Selbsttest fehlgeschlagen – Gründe oben (ghostnode nextcloud logs)."
            [ "$OFS_MODE" = eigen ] || die "Nextcloud nutzt den eigenen Collabora-Server noch nicht – Hinweise oben, danach: ghostnode nextcloud office an" ;;
        ersatz)
            [ "${NC_READY:-0}" = 1 ] || die "Nextcloud ist noch nicht fertig eingerichtet – zuerst: ghostnode nextcloud install"
            code=$(nc_office_code_app) || die "Ersatz fehlt: die App richdocumentscode (eingebaute CODE) ist nicht installiert – über das App-Store-Fenster holen: ghostnode nextcloud appstore an, dann in Nextcloud → Apps „Built-in CODE Server“ installieren."
            [ -n "$(nc_app_ver richdocuments)" ] || nc_app_pinned richdocuments "$NC_OFFICE_APP_VERSION" "$NC_OFFICE_APP_URL" "$NC_OFFICE_APP_SHA256" 1 || die "richdocuments fehlt und ließ sich nicht installieren."
            nc_office_st_load
            nc_office_apply_mode ersatz manual manuell || die "Umschalten auf den Ersatz fehlgeschlagen – Protokoll: $NC_LOG"
            ok "Nextcloud nutzt jetzt den ERSATZ (eingebaute CODE, $code). Der Collabora-Container bleibt$([ "$NC_OFFICE" = 1 ] && echo ' und läuft weiter' || echo ' aus'); die Automatik schaltet nicht von selbst zurück – zurück: ghostnode nextcloud office an" ;;
        aus|off)
            nc_office_off && ok "Office-Container aus (Container + nginx-Block entfernt) – Nextcloud bleibt auf dem Ersatz (eingebaute CODE). Zertifikat $NC_OFFICE_HOST bleibt: certbot delete --cert-name $NC_OFFICE_HOST" \
                || warn "Office-Container aus – ohne Ersatz ist richdocuments ausgeschaltet (Dateien/App-Dateien bleiben). Zertifikat $NC_OFFICE_HOST bleibt: certbot delete --cert-name $NC_OFFICE_HOST" ;;
        auto)
            nc_office_st_load
            case "${2:-}" in
                an|on) OFS_AUTO=1; OFS_FAILS=0; OFS_OKS=0 ;;
                aus|off) OFS_AUTO=0; OFS_FAILS=0; OFS_OKS=0; [ "$OFS_MODE" = ersatz ] && OFS_BY=manual ;;   # bleibt dann, wo es ist
                *) die "Aufruf: ghostnode nextcloud office auto an|aus" ;;
            esac
            nc_office_st_save; nc_state; nc_office_log "Automatik ${2:-}"
            ok "Automatischer Wechsel: $([ "$OFS_AUTO" = 1 ] && echo an || echo aus)" ;;
        umziehen|umzug) nc_office_move "${2:-}" ;;
        pruefen|watch) nc_office_watch; nc_office_st_load; ok "Office geprüft: $(nc_office_mode_text), ungesund $OFS_FAILS · gesund $OFS_OKS" ;;
        *) die "Aufruf: ghostnode nextcloud office [an [--domain=docs.D]|aus|ersatz|umziehen [zurueck]|auto an|aus|status|pruefen]" ;;
    esac
}
nc_sso_cmd() {   # ghostnode nextcloud sso [an|aus|status]
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    case "${1:-status}" in
        status) echo "Anmeldung in Nextcloud: $([ "$NC_SSO" = 1 ] && { [ "$NC_SSO_AUTO" = 1 ] && echo "nur GhostID (automatische Weiterleitung, Recht cloud.access) – Notzugang https://$NC_HOST/login?direct=1" || echo 'GhostID-Knopf + lokale Konten auf der Anmeldeseite'; } || echo 'nur lokale Konten (GhostNode nicht eingerichtet – ghostnode nextcloud update)')" ;;
        an|aus)
            [ "$1" = an ] && [ "$NC_SSO" != 1 ] && die "„Mit GhostID anmelden“ ist in Nextcloud nicht eingerichtet – zuerst: ghostnode nextcloud update"
            NC_SSO_AUTO=$([ "$1" = an ] && echo 1 || echo 0)
            if [ "$NC_SSO" = 1 ]; then nc_sso_backends || die "Einstellung in user_oidc nicht übernommen – läuft Nextcloud? (ghostnode nextcloud status)"; fi
            nc_save; nc_state
            ok "Nextcloud-Anmeldung: $([ "$1" = an ] && echo 'nur GhostID (automatisch) · Notzugang /login?direct=1' || echo 'GhostID-Knopf + lokale Konten')" ;;
        *) die "Aufruf: ghostnode nextcloud sso [an|aus|status]" ;;
    esac
}
# ---- Externer Speicher: Hetzner Storage Box (SFTP) mit einem EIGENEN Sub-Account – nie der Backup-Zugang (ghostnode cloud), nie der
# Zusatzspeicher (ghostnode speicher). Sichtbar nur für die Gruppe „admin“ in Nextcloud (Freigabe an andere Gruppen in der Verwaltung).
NC_SP_MOUNT="/Storage Box"
nc_sp_val() { [ -f "$1" ] || return 0; sed -n "s/^$2='\\(.*\\)'\$/\\1/p" "$1" | tail -n 1; }
nc_sp_used_by() {   # nc_sp_used_by BENUTZER [extern|haupt = eigener Bereich] → Bereich, der diesen Zugang schon nutzt (Backup-Kopie, Zusatzspeicher,
    local f u      # externer Speicher, Hauptspeicher) oder leer
    for f in "$CONF_DIR"/cloud.d/*.conf "$CONF_DIR/cloud.conf"; do [ -f "$f" ] || continue; u=$(nc_sp_val "$f" CLOUD_USER); [ -n "$u" ] && [ "$u" = "$1" ] && { echo "Backup-Kopie (ghostnode cloud)"; return 0; }; done
    u=$(nc_sp_val "$CONF_DIR/speicher/speicher.conf" SP_USER); [ -n "$u" ] && [ "$u" = "$1" ] && { echo "Zusatzspeicher (ghostnode speicher)"; return 0; }
    if [ "${2:-}" != extern ]; then u=$(nc_sp_val "$NC_SP_ENV" NCS_USER); [ -n "$u" ] && [ "$u" = "$1" ] && { echo "externer Speicher in Nextcloud (ghostnode nextcloud speicher)"; return 0; }; fi
    if [ "${2:-}" != haupt ]; then u=$(nc_sp_val "$NC_CONF" NC_HB_USER); [ -n "$u" ] && [ "$u" = "$1" ] && { echo "Hauptspeicher von Nextcloud (ghostnode nextcloud hauptspeicher)"; return 0; }; fi
    if declare -F ma_konto >/dev/null; then u=$(ma_konto) || u=''; [ -n "$u" ] && [ "$u" = "$1" ] && { echo "Medien-Ablage (Webseite → Medien → Einstellungen)"; return 0; }; fi
    if declare -F mbx_konto >/dev/null; then u=$(mbx_konto) || u=''; [ -n "$u" ] && [ "$u" = "$1" ] && { echo "Medien-Galerie, nur lesen (Webseite → Medien → Einstellungen)"; return 0; }; fi
    return 0
}
nc_speicher_cmd() {   # ghostnode nextcloud speicher [status|an --host=H --user=U [--port=23] [--stdin]|aus]
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    local a host='' user='' port='' stdin=0 pw used js id
    for a in "${ARGS[@]}"; do case "$a" in --host=*) host=${a#--host=} ;; --user=*|--benutzer=*) user=${a#*=} ;; --port=*) port=${a#--port=} ;; --stdin) stdin=1 ;; esac; done
    case "${1:-status}" in
        status)
            echo "Externer Speicher in Nextcloud: $([ "$NC_SPEICHER" = 1 ] && echo "an – „$NC_SP_MOUNT“ (SFTP $(nc_sp_val "$NC_SP_ENV" NCS_USER)@$(nc_sp_val "$NC_SP_ENV" NCS_HOST):$(nc_sp_val "$NC_SP_ENV" NCS_PORT), nur Gruppe admin)" || echo aus)"
            echo "  Eigener Sub-Account nötig – nie den Backup-Zugang (sub1) oder den Zusatzspeicher (sub2). Inhalte sind NICHT im täglichen Backup." ;;
        an|on)
            host=${host:-$(nc_sp_val "$NC_SP_ENV" NCS_HOST)}; user=${user:-$(nc_sp_val "$NC_SP_ENV" NCS_USER)}; port=${port:-$(nc_sp_val "$NC_SP_ENV" NCS_PORT)}; port=${port:-23}
            [[ "$host" =~ ^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$ ]] && [[ "$host" != *..* ]] || die "Aufruf: ghostnode nextcloud speicher an --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN [--port=23]"
            [[ "$user" =~ ^u[0-9]{3,12}-sub[0-9]{1,4}$ ]] || die "Nur ein Sub-Account der Storage Box (Form uNNNNN-subN) – nie das Hauptkonto (es sieht alle Sub-Accounts, auch das Backup)."
            [[ "$port" =~ ^[1-9][0-9]{0,4}$ ]] && [ "$port" -le 65535 ] || die "Port ungültig: $port"
            used=$(nc_sp_used_by "$user" extern)
            [ -z "$used" ] || die "Der Zugang $user gehört schon zu: $used – für Nextcloud bitte einen EIGENEN Sub-Account anlegen (Hetzner Robot → Storage Box → Sub-Accounts)."
            pw=$(nc_sp_val "$NC_SP_ENV" NCS_PASS)
            if [ "$stdin" = 1 ]; then IFS= read -r pw || true
            elif [ -t 0 ]; then read -r -s -p "  Passwort des Sub-Accounts $user (unsichtbar, Enter = behalten): " a; echo; [ -n "$a" ] && pw=$a
            fi
            [ -n "$pw" ] || die "Kein Passwort – im Terminal ausführen oder mit --stdin übergeben."
            case "$pw" in *"'"*|*$'\n'*) die "Passwort darf kein ' enthalten." ;; esac
            local NCS_HOST=$host NCS_USER=$user NCS_PORT=$port NCS_PASS=$pw
            install -d -m 0750 "$CONF_DIR"; ( umask 077; save_kv "$NC_SP_ENV" NCS_HOST NCS_USER NCS_PORT NCS_PASS ); chmod 600 "$NC_SP_ENV"; chown root:root "$NC_SP_ENV" 2>/dev/null || true
            nc_run_log nc_occ app:enable files_external || die "App „files_external“ ließ sich nicht einschalten – Protokoll: $NC_LOG"
            for id in $(nc_occ files_external:list --output=json 2>/dev/null </dev/null | GN_M=$NC_SP_MOUNT python3 -I -c 'import json,os,sys
try: d=json.load(sys.stdin)
except Exception: d=[]
print(" ".join(str(m["mount_id"]) for m in d if isinstance(m, dict) and m.get("mount_point") == os.environ["GN_M"]))' 2>/dev/null); do
                [[ "$id" =~ ^[0-9]+$ ]] && nc_run_log nc_occ files_external:delete --yes "$id" || true
            done
            js=$(GN_H=$host GN_U=$user GN_P=$port GN_PW=$pw GN_M=$NC_SP_MOUNT nc_json 'import json,os
E=os.environ
print(json.dumps([{"mount_point": E["GN_M"], "storage": "\\OCA\\Files_External\\Lib\\Storage\\SFTP", "authentication_type": "password::password",
  "configuration": {"host": E["GN_H"] + ":" + E["GN_P"], "root": "", "user": E["GN_U"], "password": E["GN_PW"]},
  "options": {"enable_sharing": False, "encrypt": False, "previews": True, "filesystem_check_changes": 1},
  "applicable_users": [], "applicable_groups": ["admin"]}]))') || die "Einstellung nicht erzeugt (python3)."
            printf '%s\n' "$js" | nc_quiet nc_dc exec -T -u www-data app sh -c 'umask 077; f=$(mktemp); cat > "$f"; php occ files_external:import "$f"; r=$?; rm -f "$f"; exit $r' \
                || die "Externer Speicher nicht eingetragen – Protokoll: $NC_LOG"
            id=$(nc_occ files_external:list --output=json 2>/dev/null </dev/null | GN_M=$NC_SP_MOUNT python3 -I -c 'import json,os,sys
try: d=json.load(sys.stdin)
except Exception: d=[]
m=[x for x in d if isinstance(x, dict) and x.get("mount_point") == os.environ["GN_M"] and "sftp" in str(x.get("storage", "")).lower()]
print(m[0]["mount_id"] if len(m) == 1 else "")' 2>/dev/null) || id=''
            [[ "$id" =~ ^[0-9]+$ ]] || die "Externer Speicher: nach dem Import nicht (eindeutig) als SFTP-Mount „$NC_SP_MOUNT“ vorhanden – bitte in Nextcloud → Verwaltung → Externer Speicher prüfen. Protokoll: $NC_LOG"
            nc_run_log nc_occ files_external:verify "$id" </dev/null && ok "Externer Speicher: Verbindung geprüft" || warn "Externer Speicher eingetragen, Verbindung aber nicht bestätigt (Passwort/Host prüfen) – Protokoll: $NC_LOG"
            NC_SPEICHER=1; nc_save; nc_state
            ok "Externer Speicher „$NC_SP_MOUNT“: SFTP $user@$host:$port (nur Gruppe admin, Zugang nur in $NC_SP_ENV und verschlüsselt in Nextcloud). Inhalte NICHT im täglichen Backup." ;;
        aus|off)
            for id in $(nc_occ files_external:list --output=json 2>/dev/null </dev/null | GN_M=$NC_SP_MOUNT python3 -I -c 'import json,os,sys
try: d=json.load(sys.stdin)
except Exception: d=[]
print(" ".join(str(m["mount_id"]) for m in d if isinstance(m, dict) and m.get("mount_point") == os.environ["GN_M"]))' 2>/dev/null); do
                [[ "$id" =~ ^[0-9]+$ ]] && nc_run_log nc_occ files_external:delete --yes "$id" || true
            done
            NC_SPEICHER=0; nc_save; nc_state
            ok "Externer Speicher aus (Daten auf der Storage Box bleiben; Zugang bleibt in $NC_SP_ENV – löschen: rm $NC_SP_ENV)" ;;
        *) die "Aufruf: ghostnode nextcloud speicher [status|an --host=H --user=U [--port=23] [--stdin]|aus]" ;;
    esac
}
# ---- Hauptspeicher: Datenordner auf einer Hetzner Storage Box (SMB/CIFS, eigener Sub-Account) statt lokal – „ghostnode nextcloud hauptspeicher …“
# Eigene Umsetzung. Gelesen (nur zur Orientierung): docs.hetzner.com/storage/storage-box/access/access-samba-cifs (Freigabe //uNNNNN-subN.your-storagebox.de/
# uNNNNN-subN, Option „seal“ für Verschlüsselung, Zugang über eine credentials-Datei statt pass=, cache=none gegen Fehler bei Dateien ≥ 4 GB),
# man mount.cifs, man systemd.mount/systemd.unit (BindsTo, RequiresMountsFor), Compose-Spezifikation (bind.create_host_path).
#   Einhängen  systemd-Mount $NC_HB_MNT (Unit-Name aus dem Pfad), SMB 3.x mit seal (verschlüsselt), uid/gid 33 (www-data im Container), 0770.
#              Zugang nur in $NC_HB_CRED (0600 root, Format von mount.cifs) – nie in argv, nie im Protokoll, nie im Stand.
#   Schutz     Nextcloud startet NIE ohne die Box: leerer, unveränderlicher Einhängepunkt (chmod 000 + chattr +i), Prüfdatei auf der Box
#              ($NC_HB_MARK, auch im Datenordner), Compose-Bind ohne create_host_path, ghostnode-nextcloud.service mit BindsTo + RequiresMountsFor +
#              ExecStartPre-Prüfung, „ghostnode nextcloud update“ prüft vor jedem Start (nc_hb_guard).
#   Daten      Box: $NC_HB_MNT/ncdata → /srv/ncdata (Pfad im Container bleibt gleich: keine Änderung an config.php, kein files:scan nötig).
#              Vorschau-/App-Cache (appdata_<instanceid>) bleibt lokal in $NC_DATA/data (eigener Bind über dem Box-Ordner) – schnell, kein SMB.
#   Umzug      Backup → Prüfungen (Platz, Box leer/unsere) → Wartung → App-Container aus → rsync --delete als www-data im Wegwerf-Container → Prüflauf
#              (rsync -n) → Compose/Dienst umstellen → Start → Prüfung → Wartung aus. Bei Fehlern zurück auf den alten Stand. Der alte lokale
#              Ordner bleibt als Kopie, bis die Besitzerin ihn mit „alte-kopie-loeschen“ löscht (nie automatisch).
#   Rückweg    „lokal“: gleiche Schritte in die Gegenrichtung (rsync --delete, appdata bleibt), Box-Daten bleiben als Kopie.
NC_HB_MARK=.ghostnode-hauptspeicher
nc_hb_unit() { local p=${NC_HB_MNT#/}; printf '%s.mount' "${p//\//-}"; }   # systemd-Name des Mounts (Pfad nur [a-z0-9/], siehe nc_hb_path_ok)
nc_hb_path_ok() { [[ "$NC_HB_MNT" =~ ^/[a-z0-9]+(/[a-z0-9]+)+$ ]]; }
nc_dd_marker() { [ -f "$1/.ncdata" ] || [ -f "$1/.ocdata" ]; }   # Prüfdatei des Datenordners: .ncdata (neuere Nextcloud) oder .ocdata (ältere)
nc_hb_check_cmd() { printf "/bin/sh -c 'mountpoint -q %s && test -f %s/%s && { test -f %s/ncdata/.ncdata || test -f %s/ncdata/.ocdata; } && test -f %s/ncdata/%s'" "$NC_HB_MNT" "$NC_HB_MNT" "$NC_HB_MARK" "$NC_HB_MNT" "$NC_HB_MNT" "$NC_HB_MNT" "$NC_HB_MARK"; }
nc_hb_mounted() {   # eingehängt UND wirklich die SMB-Freigabe (nicht nur ein Ordner)
    mountpoint -q "$NC_HB_MNT" 2>/dev/null || return 1
    [ "$(findmnt -no FSTYPE --target "$NC_HB_MNT" 2>/dev/null | head -n 1)" = cifs ]
}
nc_hb_free() { df -PB1 "$1" 2>/dev/null | awk 'NR==2{print $4}'; }   # freie Bytes am Pfad
nc_hb_json() {   # Felder für die Zentrale (nextcloud.json) – keine Geheimnisse
    local m=null; nc_hb_on && { nc_hb_mounted && m=true || m=false; }
    local used=null total=null d
    if [ "$m" = true ]; then d=$(nc_hb_df) && read -r used total <<<"$d"; fi
    printf '"hauptspeicher":"%s","hauptspeicher_eingehaengt":%s,"hauptspeicher_pfad":"%s","hauptspeicher_alte_kopie":%s,"box_belegt":%s,"box_gesamt":%s,"budget":%s,"grenze":"%s","budget_gesperrt":%s,"budget_gesperrt_seit":%s' \
        "$NC_HAUPTSPEICHER" "$m" "$(nc_hb_on && echo "$NC_HB_MNT")" "$([ "${NC_HB_ALT:-0}" = 1 ] && nc_hb_on && echo true || echo false)" "$used" "$total" "${NC_HB_BUDGET:-null}" "$(nc_hb_grenze_on && echo an || echo aus)" "$([ -s "$NC_GRENZE" ] && echo true || echo false)" "$(nc_hb_grenze_seit)"
}
nc_hb_df() { timeout 20 df -PB1 "$NC_HB_MNT" 2>/dev/null | awk 'NR==2 && $3 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+$/ && $2 > 0 {print $3, $2; f=1} END{exit !f}'; }   # „belegt gesamt“ der ganzen Box (Snapshots zählen mit)
nc_size_parse() {   # nc_size_parse 10T|500G|ganz → Bytes (Basis 1024, wie Nextcloud) bzw. leer für „ganz“; sonst Rückgabe 1
    local LC_ALL=C v=${1^^}; [ "$v" = GANZ ] && { echo ''; return 0; }
    [[ "$v" =~ ^([1-9][0-9]{0,5})(G|GB|T|TB)$ ]] || return 1   # höchstens 999999 TB (kein Überlauf in 64 Bit)
    case "${BASH_REMATCH[2]}" in G|GB) echo $(( BASH_REMATCH[1] * 1073741824 )) ;; *) echo $(( BASH_REMATCH[1] * 1099511627776 )) ;; esac
}
nc_hr() { awk -v b="${1:-0}" 'BEGIN{ split("B KB MB GB TB PB",u," "); i=1; while (b>=1024 && i<6) { b/=1024; i++ } printf (i==1 ? "%d %s" : "%.1f %s"), b, u[i] }'; }   # Bytes → lesbar
nc_pct_level() { [ "${2:-0}" -gt 0 ] 2>/dev/null || { echo ok; return; }; local p=$(( $1 * 100 / $2 )); if [ "$p" -ge 90 ]; then echo rot; elif [ "$p" -ge 80 ]; then echo warn; else echo ok; fi; }
NC_USAGE_PY='import json, re, sys, time
U = {"B": 1, "KB": 1024, "MB": 1024**2, "GB": 1024**3, "TB": 1024**4, "PB": 1024**5}
def size(v):   # "10 GB" | "none" | "default" | Zahl → Bytes, None = unbegrenzt, "default"
    if isinstance(v, bool): return None
    if isinstance(v, (int, float)): return int(v) if v >= 0 else None
    v = str(v or "").strip()
    if v.lower() in ("", "none", "unlimited"): return None
    if v.lower() == "default": return "default"
    m = re.fullmatch(r"([0-9]+(?:\.[0-9]+)?)\s*([KMGTP]?B)?", v.upper())
    return int(float(m.group(1)) * U[m.group(2) or "B"]) if m else None
try: d = json.load(open(sys.argv[1]))
except Exception: raise SystemExit(1)
if not isinstance(d, dict): raise SystemExit(1)
dq = size(sys.argv[2]) if sys.argv[2] else None
dq = None if dq == "default" else dq
used = 0; qsum = 0; unb = 0; n = 0; known = 0
for uid, i in d.items():
    if not isinstance(i, dict) or i.get("enabled", True) is False or uid == sys.argv[3]: continue   # Notfall-Admin zählt nicht
    n += 1
    st = i.get("storage") if isinstance(i.get("storage"), dict) else {}
    if isinstance(st.get("used"), (int, float)) and st["used"] >= 0: used += int(st["used"]); known += 1
    q = size(i.get("quota", "default"))
    if q == "default": q = dq
    if q is None: unb += 1
    else: qsum += q
print(json.dumps({"zeit": int(time.time()), "konten": n, "belegt": used if known else None, "quota_summe": qsum, "unbegrenzt": unb}))'
nc_usage_write() {   # nc_usage_write KONTENLISTE (occ user:list --info --output=json) → $NC_USAGE (nur Zahlen, keine Kennungen)
    local dq out
    dq=$(nc_occ config:app:get files default_quota </dev/null 2>/dev/null | head -n 1) || dq=''
    out=$(python3 -I -c "$NC_USAGE_PY" "$1" "$dq" "$NC_ADMIN_NAME" 2>/dev/null) || return 1
    install -d -m 0750 "$(dirname "$NC_USAGE")" 2>/dev/null || true
    printf '%s\n' "$out" > "$NC_USAGE.tmp" && chown root:"$APP_USER" "$NC_USAGE.tmp" 2>/dev/null; chmod 640 "$NC_USAGE.tmp" && mv -f "$NC_USAGE.tmp" "$NC_USAGE"
}
nc_usage_val() { [ -s "$NC_USAGE" ] && python3 -I -c 'import json,sys; v=json.load(open(sys.argv[1])).get(sys.argv[2]); print("" if v is None else v)' "$NC_USAGE" "$1" 2>/dev/null; }
nc_hb_fill_lines() {   # Füllstand der Box (ganz) + Cloud-Budget + Summe der Quotas – je Zeile „STUFE Text“ (STUFE ok|warn|rot)
    local d used total b nb q unb lv
    if nc_hb_on && nc_hb_mounted && d=$(nc_hb_df); then
        read -r used total <<<"$d"; lv=$(nc_pct_level "$used" "$total")
        echo "$lv Storage Box gesamt: $(nc_hr "$used") von $(nc_hr "$total") belegt ($(( used * 100 / total )) %, Snapshots zählen mit)"
    fi
    nb=$(nc_usage_val belegt); q=$(nc_usage_val quota_summe); unb=$(nc_usage_val unbegrenzt)
    b=${NC_HB_BUDGET:-}; [ -z "$b" ] && nc_hb_on && [ -n "${total:-}" ] && b=$total
    if [[ "$nb" =~ ^[0-9]+$ ]] && [ -n "$b" ]; then
        lv=$(nc_pct_level "$nb" "$b")
        echo "$lv GhostCloud-Budget: $(nc_hr "$nb") von $(nc_hr "$b") genutzt ($(( nb * 100 / b )) %$([ -z "${NC_HB_BUDGET:-}" ] && echo ', Budget = ganze Box'))"
    elif [[ "$nb" =~ ^[0-9]+$ ]]; then echo "ok GhostCloud genutzt: $(nc_hr "$nb") (kein Budget gesetzt)"; fi
    if [ -s "$NC_GRENZE" ]; then echo "rot Harte Grenze: Uploads GESPERRT (Budget voll, seit $(date -d "@$(nc_hb_grenze_seit)" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?')) – Lesen, Herunterladen und Löschen gehen; Freigabe automatisch unter 98 %"
    elif [ -n "${NC_HB_BUDGET:-}" ] && nc_hb_grenze_on; then echo "ok Harte Grenze: an (keine neuen Uploads ab 100 % des Budgets, Freigabe unter 98 %)"
    elif [ -n "${NC_HB_BUDGET:-}" ]; then echo "warn Harte Grenze: aus (Budget ist nur eine Warnung) – einschalten: ghostnode nextcloud hauptspeicher grenze an"; fi
    if [[ "$q" =~ ^[0-9]+$ ]]; then
        lv=ok; [ -n "$b" ] && [ "$q" -gt "$b" ] && lv=warn; [ "${unb:-0}" -gt 0 ] 2>/dev/null && [ -n "$b" ] && lv=warn
        echo "$lv Vergebene Quotas: $(nc_hr "$q")$([ -n "$b" ] && echo " für $(nc_hr "$b") Budget$([ "$q" -gt "$b" ] && echo ' – ÜBERBUCHT')")$([ "${unb:-0}" -gt 0 ] 2>/dev/null && echo " · $unb Konto/Konten ohne Grenze")"
    fi
    return 0
}
# ---- Harte Budget-Grenze (Besitzerin, 2026-12-19): ab 100 % des GhostCloud-Budgets keine neuen Uploads mehr, bis die Belegung unter 98 % fällt.
# Weg: Nextcloud-Kontingente über occ – kein schreibgeschützter Datenordner (Nextcloud liefe in Fehler), kein Wartungsmodus (sperrte auch Lesen/Löschen).
# Jedes aktive Konto (außer dem Notfall-Admin) bekommt als Quota seine aktuelle Belegung (aufgerundet auf ganze MB): Lesen, Herunterladen, Löschen gehen,
# Hochladen/Anlegen scheitert mit „nicht genug Speicher“; die Standard-Quota (neue Konten) wird auf 1 MB gesetzt. Die ursprünglichen Werte stehen in
# $NC_GRENZE (0600) und werden bei Freigabe zurückgesetzt – nur wo die Quota noch unser Wert ist (eine Änderung von Hand bleibt). Solange die Sperre
# gilt, zieht jeder 10-Minuten-Lauf die Quota nach unten, wenn jemand löscht (sonst könnte man das Gelöschte wieder füllen), und sperrt neue Konten.
# Belege (Nextcloud-Administrationshandbuch, docs.nextcloud.com): Quota-Werte „500 MB“, „5 GB“ (Benutzerverwaltung → Kontingent);
# occ user:setting UID APP SCHLÜSSEL WERT und „--delete“ (occ_users.html, Beispiel „user:setting layla settings email --delete“);
# occ config:app:get|set|delete (occ_apps.html, Beispiele „config:app:set files_sharing … --value="yes"“). Der Schlüssel „files quota“ / App-Wert
# „files default_quota“ steht im Handbuch nicht als occ-Beispiel; er ist der, den Nextcloud selbst für Kontingente nutzt (Benutzerverwaltung) und den
# dieses Skript schon für „werkzeug quota“ und die Standard-Quota liest. In echt nicht ausprobiert – nur mit Mock-occ getestet.
nc_hb_grenze_on() { [ -n "${NC_HB_BUDGET:-}" ] && [ "${NC_HB_GRENZE:-}" != aus ]; }   # Standard an, sobald ein Budget gesetzt ist
nc_hb_grenze_seit() { local v; v=$(sed -n 's/^#seit\t\([0-9]\{1,12\}\)$/\1/p' "$NC_GRENZE" 2>/dev/null | head -n 1); echo "${v:-null}"; }
nc_grenze_log() { printf '%s [grenze] %s\n' "$(date '+%F %T')" "$*" >> "$NC_LOG" 2>/dev/null || true; }
NC_GRENZE_PY='import json, re, sys
try: d = json.load(open(sys.argv[1]))
except Exception: raise SystemExit(1)
if not isinstance(d, dict): raise SystemExit(1)
for uid, i in d.items():
    if not isinstance(i, dict) or i.get("enabled", True) is False or uid == sys.argv[2]: continue
    if not re.fullmatch(r"[A-Za-z0-9_.@-]{1,64}", uid): print("!\t" + re.sub(r"[^ -~]", "?", uid)[:64]); continue
    st = i.get("storage") if isinstance(i.get("storage"), dict) else {}
    u = st.get("used"); u = int(u) if isinstance(u, (int, float)) and not isinstance(u, bool) and u >= 0 else 0
    q = str(i.get("quota", "default")); q = q if re.fullmatch(r"[0-9A-Za-z .-]{1,24}", q) else "?"
    print("%s\t%s\t%d" % (uid, q, u))'
nc_grenze_norm() { local x=${1// /}; echo "${x,,}"; }
nc_grenze_mb() { local m=$(( ($1 + 1048575) / 1048576 )); [ "$m" -ge 1 ] || m=1; echo "$m"; }   # Bytes → ganze MB, aufgerundet, mindestens 1
nc_hb_grenze_write() {   # nc_hb_grenze_write STANDARD-QUOTA SEIT – Zustand aus den Feldern ORIG[]/SET[] (Reihenfolge ORDER[]) atomar schreiben
    local u; install -d -m 0750 "$CONF_DIR"
    ( umask 077; { printf '#default\t%s\n#seit\t%s\n' "$1" "$2"; for u in "${ORDER[@]}"; do [ -n "${SET[$u]:-}" ] && printf '%s\t%s\t%s\n' "$u" "${ORIG[$u]}" "${SET[$u]}"; done; } > "$NC_GRENZE.tmp" ) \
        && chmod 600 "$NC_GRENZE.tmp" && mv -f "$NC_GRENZE.tmp" "$NC_GRENZE"
}
nc_hb_grenze() {   # nc_hb_grenze KONTENLISTE (occ user:list --info --output=json) – vom 10-Minuten-Lauf; sperrt/hebt auf/zieht nach → 0
    local list=$1 locked=0 b nb tab rows
    tab=$'\t'; [ -s "$NC_GRENZE" ] && locked=1
    b=${NC_HB_BUDGET:-}; nb=$(nc_usage_val belegt)
    if ! nc_hb_grenze_on; then [ "$locked" = 1 ] && nc_hb_grenze_free "$list" "Schalter aus"; return 0; fi
    [[ "$nb" =~ ^[0-9]+$ ]] || return 0   # Belegung unbekannt → nichts ändern
    rows=$(python3 -I -c "$NC_GRENZE_PY" "$list" "$NC_ADMIN_NAME" 2>/dev/null) || { nc_grenze_log "Kontenliste nicht lesbar – Grenze unverändert"; return 0; }
    if [ "$locked" = 1 ]; then
        if [ $(( nb * 100 )) -lt $(( b * 98 )) ]; then nc_hb_grenze_free "$list" "Belegung $(nc_hr "$nb") unter 98 % von $(nc_hr "$b")"; return 0; fi
        nc_hb_grenze_apply "$rows"; return 0
    fi
    [ "$nb" -ge "$b" ] || return 0
    nc_grenze_log "Budget voll: $(nc_hr "$nb") von $(nc_hr "$b") – Uploads werden gesperrt"
    warn "GhostCloud-Budget voll ($(nc_hr "$nb") von $(nc_hr "$b")): Uploads gesperrt, Lesen/Löschen gehen. Freigabe automatisch unter 98 %."
    nc_hb_grenze_apply "$rows" new
}
nc_hb_grenze_apply() {   # nc_hb_grenze_apply ZEILEN [new] – jedes Konto auf seine Belegung begrenzen (neu sperren, nachziehen, von Hand Geändertes zurücksetzen)
    local rows=$1 mode=${2:-} line u q used want cur dq seit n_new=0 n_t=0 n_r=0 raw v tab=$'\t'
    declare -A ORIG=() SET=(); local -a ORDER=()
    if [ "$mode" = new ]; then
        dq=$(nc_occ config:app:get files default_quota </dev/null 2>/dev/null | head -n 1) || dq=''
        [[ "$dq" =~ ^[0-9A-Za-z\ .]{1,24}$ ]] || dq=-
        seit=$(date +%s); nc_hb_grenze_write "$dq" "$seit"   # zuerst der ursprüngliche Standardwert, dann erst ändern
        nc_run_log nc_occ config:app:set files default_quota --value="1 MB" </dev/null || warn "Standard-Quota nicht auf 1 MB gesetzt – Protokoll: $NC_LOG"
    else
        dq=$(sed -n 's/^#default\t//p' "$NC_GRENZE" | head -n 1); seit=$(sed -n 's/^#seit\t//p' "$NC_GRENZE" | head -n 1)
        while IFS=$'\t' read -r u raw v; do case "$u" in '#'*|'') ;; *) ORDER+=("$u"); ORIG[$u]=$raw; SET[$u]=$v ;; esac; done < "$NC_GRENZE"
    fi
    while IFS=$'\t' read -r u q used; do
        [ -n "$u" ] || continue
        if [ "$u" = '!' ]; then nc_grenze_log "Konto mit ungewöhnlicher Kennung übersprungen: $q"; continue; fi
        want="$(nc_grenze_mb "$used") MB"
        if [ -z "${SET[$u]:-}" ]; then   # neu sperren: ursprüngliche Quota (roh gespeichert) merken, DANN setzen
            raw=$(nc_occ user:setting -- "$u" files quota </dev/null 2>/dev/null | head -n 1) || raw=''
            [[ "$raw" =~ ^[0-9A-Za-z\ .]{1,24}$ ]] || raw=-
            ORDER+=("$u"); ORIG[$u]=$raw; SET[$u]=$want
            ( umask 077; printf '%s\t%s\t%s\n' "$u" "$raw" "$want" >> "$NC_GRENZE" )
            nc_run_log nc_occ user:setting -- "$u" files quota "$want" </dev/null || nc_grenze_log "Quota für Konto $u nicht gesetzt"
            n_new=$((n_new + 1))
        elif [ "$(nc_grenze_norm "$q")" != "$(nc_grenze_norm "${SET[$u]}")" ]; then   # von Hand geändert → zurück auf die Sperre
            SET[$u]=$want; nc_run_log nc_occ user:setting -- "$u" files quota "$want" </dev/null || nc_grenze_log "Quota für Konto $u nicht gesetzt"
            n_r=$((n_r + 1))
        elif [ "${want% MB}" -lt "${SET[$u]% MB}" ]; then   # jemand hat gelöscht → Quota nachziehen
            SET[$u]=$want; nc_run_log nc_occ user:setting -- "$u" files quota "$want" </dev/null || nc_grenze_log "Quota für Konto $u nicht gesetzt"
            n_t=$((n_t + 1))
        fi
    done <<<"$rows"
    nc_hb_grenze_write "$dq" "$seit"
    [ "$n_new$n_t$n_r" = 000 ] || nc_grenze_log "Sperre: $n_new Konten gesperrt, $n_t nachgezogen, $n_r zurückgesetzt"
    nc_state
    return 0
}
nc_hb_grenze_free() {   # nc_hb_grenze_free KONTENLISTE GRUND – ursprüngliche Quotas zurück (nur wo noch unser Wert), Standard-Quota zurück
    local list=$1 why=$2 rows u raw v cur q used dq left=0 now=0 back=0 tab=$'\t'
    declare -A ORIG=() SET=() CUR=(); local -a ORDER=()
    rows=$(python3 -I -c "$NC_GRENZE_PY" "$list" "$NC_ADMIN_NAME" 2>/dev/null) || { nc_grenze_log "Freigabe: Kontenliste nicht lesbar – Sperre bleibt"; return 1; }
    while IFS=$'\t' read -r u q used; do [ -n "$u" ] && CUR[$u]=$q; done <<<"$rows"
    dq=$(sed -n 's/^#default\t//p' "$NC_GRENZE" | head -n 1)
    while IFS=$'\t' read -r u raw v; do case "$u" in '#'*|'') ;; *) ORDER+=("$u"); ORIG[$u]=$raw; SET[$u]=$v ;; esac; done < "$NC_GRENZE"
    for u in "${ORDER[@]}"; do
        if [ -z "${CUR[$u]+x}" ] || [ "$(nc_grenze_norm "${CUR[$u]}")" != "$(nc_grenze_norm "${SET[$u]}")" ]; then SET[$u]=''; now=$((now + 1)); continue; fi   # Konto weg/deaktiviert oder von Hand geändert → nicht anfassen
        if [ "${ORIG[$u]}" = - ]; then nc_run_log nc_occ user:setting --delete -- "$u" files quota </dev/null; else nc_run_log nc_occ user:setting -- "$u" files quota "${ORIG[$u]}" </dev/null; fi \
            && { SET[$u]=''; back=$((back + 1)); } || left=$((left + 1))
    done
    if [ "$left" -gt 0 ]; then   # nicht alles zurück → Sperre bleibt (nur die offenen Konten), nächster Lauf versucht es wieder
        nc_hb_grenze_write "$dq" "$(nc_hb_grenze_seit)"; nc_grenze_log "Freigabe unvollständig: $left Konten nicht zurückgesetzt – nächster Versuch in 10 Minuten"
        warn "GhostCloud-Grenze: Freigabe unvollständig ($left Konten) – nächster Versuch in 10 Minuten."; nc_state; return 1
    fi
    cur=$(nc_occ config:app:get files default_quota </dev/null 2>/dev/null | head -n 1) || cur=''
    if [ "$(nc_grenze_norm "$cur")" = 1mb ]; then   # nur wenn die Standard-Quota noch unser Wert ist
        if [ "$dq" = - ] || [ -z "$dq" ]; then nc_run_log nc_occ config:app:delete files default_quota </dev/null; else nc_run_log nc_occ config:app:set files default_quota --value="$dq" </dev/null; fi \
            || { nc_grenze_log "Freigabe: Standard-Quota nicht zurückgesetzt – nächster Versuch in 10 Minuten"; nc_state; return 1; }
    fi
    rm -f "$NC_GRENZE"
    nc_grenze_log "Sperre aufgehoben ($why): $back Quotas zurückgesetzt, $now von Hand geändert/verschwunden (unberührt)"
    ok "GhostCloud-Grenze aufgehoben ($why) – Uploads sind wieder möglich."
    nc_state
    return 0
}
nc_hb_grenze_now() {   # sofort prüfen (nach „grenze an|aus“): Kontenliste holen, dann wie der 10-Minuten-Lauf
    local tmp rc=0; tmp=$(mktemp -d)
    if nc_occ user:list --info --output=json --limit=100000 </dev/null 2>/dev/null | sed -n '/^{/,$p' > "$tmp/nc" && [ -s "$tmp/nc" ]; then
        nc_usage_write "$tmp/nc" || true; nc_hb_grenze "$tmp/nc" || rc=1
    else warn "Nextcloud-Konten nicht lesbar (läuft Nextcloud?) – die Grenze wird im nächsten 10-Minuten-Lauf geprüft."; rc=1; fi
    rm -rf "$tmp"; return "$rc"
}
nc_hb_mount_text() {   # systemd-Mount der Storage Box (SMB 3.x, verschlüsselt mit seal) – Zugang nur über die credentials-Datei
    cat <<EOF
# erzeugt von ghostnode-root.sh – Hauptspeicher von Nextcloud: Storage Box (SMB, eigener Sub-Account). Nicht von Hand ändern.
[Unit]
Description=Nextcloud-Hauptspeicher (Storage Box $NC_HB_USER)
After=network-online.target
Wants=network-online.target

[Mount]
What=//$NC_HB_HOST/$NC_HB_USER
Where=$NC_HB_MNT
Type=cifs
Options=credentials=$NC_HB_CRED,vers=$NC_HB_SMB,seal,uid=33,gid=33,forceuid,forcegid,file_mode=0770,dir_mode=0770,iocharset=utf8,cache=none,nosuid,nodev,noexec,_netdev
TimeoutSec=90

[Install]
WantedBy=remote-fs.target
EOF
}
nc_hb_immutable() {   # nc_hb_immutable an|aus – leerer Einhängepunkt (nur wenn NICHT eingehängt): unveränderlich, niemand schreibt lokal hinein
    nc_hb_mounted && return 0
    if [ "$1" = an ]; then chmod 000 "$NC_HB_MNT" 2>/dev/null || true; chattr +i "$NC_HB_MNT" 2>/dev/null || warn "chattr +i auf $NC_HB_MNT nicht möglich – der leere Einhängepunkt ist nur per chmod 000 geschützt (die übrigen Sperren gelten weiter)."
    else chattr -i "$NC_HB_MNT" 2>/dev/null || true; fi
    return 0
}
nc_hb_mount() {   # Mount-Unit schreiben + einhängen → 0 eingehängt
    local u; u=$(nc_hb_unit)
    command -v mount.cifs >/dev/null 2>&1 || apt-get install -y -qq cifs-utils >/dev/null 2>&1 || die "cifs-utils ließ sich nicht installieren (SMB-Einbindung)."
    if ! nc_hb_mounted; then
        if [ -d "$NC_HB_MNT" ] && [ -n "$(find "$NC_HB_MNT" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]; then
            die "$NC_HB_MNT ist nicht leer und nicht eingehängt – bitte prüfen (nichts verändert)."
        fi
        [ -L "$NC_HB_MNT" ] && die "$NC_HB_MNT ist ein Link – bitte prüfen (nichts verändert)."
        install -d -m 0755 "$(dirname "$NC_HB_MNT")"; [ -d "$NC_HB_MNT" ] || install -d -m 0000 "$NC_HB_MNT"
        nc_hb_immutable an
    fi
    nc_hb_mount_text > "$NC_UNIT_DIR/$u.tmp"; chmod 644 "$NC_UNIT_DIR/$u.tmp"; mv -f "$NC_UNIT_DIR/$u.tmp" "$NC_UNIT_DIR/$u"
    systemctl daemon-reload
    systemctl enable "$u" >/dev/null 2>&1 || true
    nc_hb_mounted || systemctl start "$u" >/dev/null 2>&1 || true
    nc_hb_mounted
}
nc_hb_guard() {   # vor jedem Start (install/update): Hauptspeicher Storage Box → eingehängt + Prüfdateien da, sonst Abbruch (nichts gestartet)
    nc_hb_on || return 0
    nc_hb_path_ok || die "Einhängepunkt ungültig: $NC_HB_MNT"
    nc_hb_mounted || systemctl start "$(nc_hb_unit)" >/dev/null 2>&1 || true
    nc_hb_mounted || die "Hauptspeicher: Storage Box nicht eingehängt ($NC_HB_MNT) – Nextcloud wird NICHT gestartet. Prüfen: systemctl status $(nc_hb_unit); Zugang neu: ghostnode nextcloud hauptspeicher storagebox --host=$NC_HB_HOST --user=$NC_HB_USER"
    [ -f "$NC_HB_MNT/$NC_HB_MARK" ] && nc_dd_marker "$NC_HB_MNT/ncdata" && [ -f "$NC_HB_MNT/ncdata/$NC_HB_MARK" ] \
        || die "Hauptspeicher: auf der Storage Box fehlen die Prüfdateien ($NC_HB_MARK, ncdata/.ncdata bzw. .ocdata) – falsche Box/falscher Sub-Account? Nextcloud wird NICHT gestartet."
    [[ "$NC_HB_APPDATA" =~ ^appdata_[a-z0-9]{6,40}$ ]] && [ -d "$NC_DATA/data/$NC_HB_APPDATA" ] || die "Hauptspeicher: lokaler Vorschau-Cache ($NC_DATA/data/${NC_HB_APPDATA:-?}) fehlt – Nextcloud wird NICHT gestartet."
}
nc_hb_size() {   # nc_hb_size → Bytes des Datenordners im laufenden Container (ohne Vorschau-Cache), gelesen als www-data
    nc_dc exec -T -u www-data app du -sb --exclude='appdata_*' /srv/ncdata </dev/null 2>/dev/null | awk 'NR==1{print $1}'
}
nc_hb_rsync() {   # nc_hb_rsync zur-box|zurueck – als www-data in einem Wegwerf-Container (root fasst die Dateien nie an), danach Prüflauf
    # Immer mit --delete: die Quelle ist maßgeblich (sonst kämen lokal gelöschte Dateien aus einer früheren Teil-/Box-Kopie bei files:scan zurück).
    # Die Box wird als GANZER Einhängepunkt gebunden (der immer existiert – Docker legt nie einen Ordner an) und im Container VOR rsync geprüft:
    # fehlt die Prüfdatei der Box-Wurzel (nicht eingehängt: leerer Ordner 000 + unveränderlich), läuft rsync nie – kein --delete gegen eine leere Quelle.
    local dir=$1 diff src dst lro='' bro=''
    local f=(-rt --modify-window=2 --delete --exclude="/appdata_*/*" --exclude="/$NC_HB_MARK")
    case "$dir" in zur-box) src=/gn-lokal dst=/gn-box/ncdata lro=:ro ;; zurueck) src=/gn-box/ncdata dst=/gn-lokal bro=:ro ;; *) return 1 ;; esac
    local run=(nc_dc run --rm --no-deps -T -u www-data -v "$NC_DATA/data:/gn-lokal$lro" -v "$NC_HB_MNT:/gn-box$bro" --entrypoint sh app -c \
        'b=$1 m=$2; shift 2; test -f "$b/$m" && test -d "$b/ncdata" || { echo "Storage Box nicht eingehängt/ohne Prüfdatei – kein rsync" >&2; exit 97; }; exec rsync "$@"' \
        sh /gn-box "$NC_HB_MARK")
    nc_hb_mounted || return 1
    nc_run_log "${run[@]}" "${f[@]}" "$src/" "$dst/" </dev/null || return 1
    nc_hb_mounted || return 1
    diff=$("${run[@]}" "${f[@]}" -n -i "$src/" "$dst/" </dev/null 2>>"$NC_LOG") || return 1
    diff=$(grep -v '^\.d' <<<"$diff" | grep -c . || true)
    [ "${diff:-1}" = 0 ] || { echo "rsync-Prüflauf: $diff Abweichung(en)" >> "$NC_LOG"; return 1; }
}
nc_hb_mark_ncdata() {   # nc_hb_mark_ncdata INSTANCEID – Prüfdatei im Datenordner der Box, geschrieben als www-data im Container: der Ordner gehört
    # Nextcloud (uid 33) – schriebe root dort, könnte ein dort abgelegter Link root auf eine Datei des Servers umlenken.
    nc_run_log nc_dc run --rm --no-deps -T -u www-data -v "$NC_HB_MNT:/gn-box" --entrypoint sh app -c \
        'test -f "$1/$2" && test -d "$1/ncdata" || exit 97; rm -f "$1/ncdata/$2" && umask 077 && printf "instanceid=%s\n" "$3" > "$1/ncdata/$2"' \
        sh /gn-box "$NC_HB_MARK" "$1" </dev/null
}
nc_hb_switch() {   # nc_hb_switch lokal|storagebox – Compose + Dienst umstellen, starten, prüfen, Wartung aus → 0 ok (bei 1 bleibt die Wartung an)
    NC_HAUPTSPEICHER=$1
    if nc_hb_on; then   # nie auf einen leeren/fremden Ordner umstellen (Compose zeigte sonst auf den lokalen Einhängepunkt)
        nc_hb_mounted && [ -f "$NC_HB_MNT/$NC_HB_MARK" ] && nc_dd_marker "$NC_HB_MNT/ncdata" && [ -f "$NC_HB_MNT/ncdata/$NC_HB_MARK" ] \
            || { NC_HAUPTSPEICHER=lokal; echo "Storage Box nicht eingehängt/ohne Prüfdateien – nicht umgestellt" >> "$NC_LOG"; return 1; }
    fi
    nc_save; nc_files
    nc_unit_text > "$NC_UNIT_DIR/$NC_UNIT.service"; chmod 644 "$NC_UNIT_DIR/$NC_UNIT.service"; systemctl daemon-reload
    nc_run_log nc_dc up -d --remove-orphans || return 1
    nc_wait_occ || return 1
    if nc_hb_on; then nc_dc exec -T -u www-data app test -f "/srv/ncdata/$NC_HB_MARK" </dev/null >/dev/null 2>&1 || return 1
    else ! nc_dc exec -T -u www-data app test -e "/srv/ncdata/$NC_HB_MARK" </dev/null >/dev/null 2>&1 || return 1; fi
    nc_dc exec -T -u www-data app sh -c 'test -f /srv/ncdata/.ncdata || test -f /srv/ncdata/.ocdata' </dev/null >/dev/null 2>&1 || return 1
    nc_run_log nc_occ maintenance:mode --off </dev/null || return 1
    local j; j=$(nc_status_json) || j='{}'
    [ "$(nc_st "$j" installed)" = 1 ] && [ "$(nc_st "$j" maintenance)" = 0 ]
}
nc_hb_stop_app() {   # Wartung an, App-Container aus (Valkey bleibt) → 0 ok
    nc_run_log nc_occ maintenance:mode --on </dev/null || return 1
    nc_run_log nc_dc stop app </dev/null
}
nc_hb_cmd() {   # ghostnode nextcloud hauptspeicher [status|storagebox --host=H --user=U [--smb=3.1.1|3.0] [--stdin]|lokal|alte-kopie-loeschen]
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    nc_hb_path_ok || die "Einhängepunkt ungültig: $NC_HB_MNT (nur /a-z0-9-Pfade, z. B. /mnt/gnnextcloud)"
    local a host='' user='' smb='' stdin=0 pw='' used need free iid u budget='-'
    for a in "${ARGS[@]}"; do case "$a" in --host=*) host=${a#--host=} ;; --user=*|--benutzer=*) user=${a#*=} ;; --smb=*) smb=${a#--smb=} ;; --stdin) stdin=1 ;; --budget=*) budget=${a#--budget=} ;; esac; done
    if [ "$budget" != - ]; then a=$budget; budget=$(nc_size_parse "$a") || die "Budget ungültig: $a (z. B. --budget=10T, 500G oder ganz)"; fi
    case "${1:-status}" in
        status)
            if nc_hb_on; then
                echo "Hauptspeicher von Nextcloud: Storage Box //$NC_HB_HOST/$NC_HB_USER (SMB $NC_HB_SMB, verschlüsselt) → $NC_HB_MNT – $(nc_hb_mounted && echo eingehängt || echo 'NICHT eingehängt (Nextcloud startet so nicht)')"
                echo "  Vorschau-/App-Cache lokal: $NC_DATA/data/$NC_HB_APPDATA · Dateisperren: $(! nc_svc_running app && echo '? (Nextcloud läuft nicht)' || { nc_occ config:system:get memcache.locking 2>/dev/null </dev/null | grep -qi redis && echo 'Valkey (Redis-Protokoll)' || echo 'NICHT über Valkey – bitte prüfen'; })"
                echo "  Backup: Datenbank + config/ täglich lokal – die DATEIEN sind NICHT im täglichen Backup, nur die Snapshots der Storage Box sichern sie."
                echo "          Hetzner Console → Storage Box → Snapshots: automatische Snapshots einschalten (z. B. täglich, 14 behalten)."
                [ "$NC_HB_ALT" = 1 ] && echo "  Alte lokale Kopie (Stand vor dem Umzug): $NC_DATA/data – nach Prüfung: ghostnode nextcloud hauptspeicher alte-kopie-loeschen"
                while read -r lv txt; do echo "  $([ "$lv" = rot ] && echo '⛔ ')$([ "$lv" = warn ] && echo '⚠ ')$txt"; done < <(nc_hb_fill_lines)
                echo "  Budget ändern: ghostnode nextcloud hauptspeicher budget 10T (oder „ganz“ = ganze Box) · Warnung ab 80 %, rot ab 90 % (Budget und Box) · harte Grenze ab 100 %: ghostnode nextcloud hauptspeicher grenze an|aus"
            else
                echo "Hauptspeicher von Nextcloud: lokal ($NC_DATA/data)"
                echo "  Auf eine Storage Box umziehen (EIGENER Sub-Account mit SMB): ghostnode nextcloud hauptspeicher storagebox --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN"
            fi
            return 0 ;;
        storagebox|box)
            [ "$NC_READY" = 1 ] && nc_svc_running app || die "Nextcloud läuft nicht fertig eingerichtet – zuerst: ghostnode nextcloud update (dann erneut)."
            host=${host:-$NC_HB_HOST}; user=${user:-$NC_HB_USER}; smb=${smb:-$NC_HB_SMB}
            [[ "$host" =~ ^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$ ]] && [[ "$host" != *..* ]] || die "Aufruf: ghostnode nextcloud hauptspeicher storagebox --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN [--stdin]"
            [[ "$user" =~ ^u[0-9]{3,12}-sub[0-9]{1,4}$ ]] || die "Nur ein Sub-Account der Storage Box (Form uNNNNN-subN) – nie das Hauptkonto (es sieht alle Sub-Accounts, auch das Backup)."
            [[ "$smb" =~ ^3\.(0|0\.2|1\.1)$ ]] || die "SMB-Version ungültig: $smb (3.1.1, 3.0.2 oder 3.0 – nur SMB 3 kann verschlüsseln)"
            used=$(nc_sp_used_by "$user" haupt)
            [ -z "$used" ] || die "Der Zugang $user gehört schon zu: $used – für den Hauptspeicher bitte einen EIGENEN Sub-Account anlegen (Hetzner Console → Storage Box → Sub-Accounts, SMB erlauben)."
            if nc_hb_on; then
                [ "$user" = "$NC_HB_USER" ] && [ "$host" = "$NC_HB_HOST" ] || die "Der Hauptspeicher liegt schon auf //$NC_HB_HOST/$NC_HB_USER – Wechsel nur über: ghostnode nextcloud hauptspeicher lokal, dann neu."
            fi
            [ "$stdin" = 1 ] && { IFS= read -r pw || true; }
            if [ -z "$pw" ] && [ "$stdin" != 1 ] && [ -t 0 ]; then read -r -s -p "  Passwort des Sub-Accounts $user (unsichtbar, Enter = behalten): " pw; echo; fi
            if [ -z "$pw" ]; then
                [ -s "$NC_HB_CRED" ] && grep -qx "username=$user" "$NC_HB_CRED" || die "Kein Passwort – im Terminal ausführen oder mit --stdin übergeben."
            else
                case "$pw" in *$'\n'*|*$'\r'*) die "Passwort ungültig (Zeilenumbruch)." ;; esac
                install -d -m 0750 "$CONF_DIR"
                ( umask 077; printf 'username=%s\npassword=%s\n' "$user" "$pw" > "$NC_HB_CRED.tmp" ) && chmod 600 "$NC_HB_CRED.tmp" && mv -f "$NC_HB_CRED.tmp" "$NC_HB_CRED"
                chown root:root "$NC_HB_CRED" 2>/dev/null || true
            fi
            pw=''
            NC_HB_HOST=$host; NC_HB_USER=$user; NC_HB_SMB=$smb; [ "$budget" != - ] && NC_HB_BUDGET=$budget
            nc_hb_mount || { nc_hb_on || systemctl disable "$(nc_hb_unit)" >/dev/null 2>&1 || true; nc_save; die "Storage Box nicht eingehängt (//$host/$user, SMB $smb) – Nextcloud bleibt unverändert lokal. Prüfen: Passwort, SMB für den Sub-Account erlaubt (Hetzner Console), Port 445 erreichbar; ältere Gegenstelle: --smb=3.0. Einzelheiten: journalctl -u $(nc_hb_unit)"; }
            nc_save
            ok "Storage Box eingehängt: //$host/$user → $NC_HB_MNT (SMB $smb, verschlüsselt)"
            if nc_hb_on; then nc_hb_guard; nc_unit_text > "$NC_UNIT_DIR/$NC_UNIT.service"; systemctl daemon-reload; nc_state; ok "Hauptspeicher liegt schon auf der Storage Box – Einbindung erneuert."; return 0; fi
            # ---- Umzug lokal → Storage Box
            iid=$(nc_occ config:system:get instanceid </dev/null 2>/dev/null | head -n 1) || iid=''
            [[ "$iid" =~ ^[a-z0-9]{6,40}$ ]] || die "instanceid von Nextcloud nicht lesbar – nichts umgezogen."
            [ -d "$NC_DATA/data/appdata_$iid" ] || die "Vorschau-Cache $NC_DATA/data/appdata_$iid fehlt – nichts umgezogen."
            nc_dc exec -T -u www-data app sh -c 'test -f /srv/ncdata/.ncdata || test -f /srv/ncdata/.ocdata' </dev/null >/dev/null 2>&1 || die "Datenordner ohne Prüfdatei .ncdata/.ocdata – nichts umgezogen (ghostnode nextcloud logs)."
            if [ -e "$NC_HB_MNT/$NC_HB_MARK" ]; then
                grep -qx "instanceid=$iid" "$NC_HB_MNT/$NC_HB_MARK" 2>/dev/null || die "Auf der Storage Box liegt schon ein GhostCloud-Datenordner einer ANDEREN Nextcloud – nichts verändert. Bitte prüfen (anderer Sub-Account?)."
            elif [ -d "$NC_HB_MNT/ncdata" ] && [ -n "$(find "$NC_HB_MNT/ncdata" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]; then
                die "Auf der Storage Box liegt schon ein nicht leerer Ordner ncdata ohne GhostNode-Prüfdatei – nichts verändert. Bitte prüfen."
            fi
            need=$(nc_hb_size); free=$(nc_hb_free "$NC_HB_MNT")
            [[ "$need" =~ ^[0-9]+$ ]] && [[ "$free" =~ ^[0-9]+$ ]] || die "Größe/Platz nicht ermittelbar – nichts umgezogen."
            [ "$free" -gt $(( need + need / 10 + 1073741824 )) ] || die "Zu wenig Platz auf der Storage Box: nötig $(( need / 1048576 )) MB + 10 % + 1 GB, frei $(( free / 1048576 )) MB – nichts umgezogen."
            ok "Platz: $(( need / 1048576 )) MB Daten, $(( free / 1048576 )) MB frei auf der Box"
            nc_occ config:system:get memcache.locking </dev/null 2>/dev/null | grep -qi redis && ok "Dateisperren über Valkey (Redis-Protokoll) – keine Sperren im SMB-Ordner" \
                || warn "Dateisperren laufen NICHT über Valkey (memcache.locking) – auf SMB langsam/unsicher. Bitte prüfen: ghostnode nextcloud occ config:system:get memcache.locking"
            nc_backup_before "Umzug des Datenordners" || die "Ohne frisches Backup kein Umzug – erst „ghostnode backup“ reparieren, dann erneut. Nichts umgezogen."
            step "Datenordner → Storage Box (Wartungsmodus)"
            ( umask 077; printf 'instanceid=%s\nseit=%s\n' "$iid" "$(date +%s)" > "$NC_HB_MNT/$NC_HB_MARK" ) || die "Prüfdatei auf der Storage Box nicht schreibbar – nichts umgezogen."
            install -d "$NC_HB_MNT/ncdata" 2>/dev/null || mkdir -p "$NC_HB_MNT/ncdata" || die "Ordner ncdata auf der Storage Box nicht anlegbar – nichts umgezogen."
            NC_HB_APPDATA=appdata_$iid; nc_save
            nc_hb_stop_app || { nc_run_log nc_dc up -d; nc_run_log nc_occ maintenance:mode --off </dev/null; die "Wartungsmodus/Stopp fehlgeschlagen – nichts umgezogen, Nextcloud läuft weiter lokal."; }
            if ! nc_hb_rsync zur-box; then
                nc_hb_switch lokal || die "Kopieren fehlgeschlagen UND Neustart lokal fehlgeschlagen – Wartungsmodus bleibt an. Protokoll: $NC_LOG"
                die "Kopieren auf die Storage Box fehlgeschlagen/ungleich – Nextcloud läuft unverändert lokal weiter (Teilkopie bleibt auf der Box; erneuter Aufruf setzt fort). Protokoll: $NC_LOG"
            fi
            ok "Daten kopiert und geprüft (rsync-Prüflauf ohne Abweichung)"
            nc_hb_mark_ncdata "$iid" || { nc_hb_switch lokal; die "Prüfdatei im Datenordner der Box nicht schreibbar – Nextcloud läuft lokal weiter."; }
            if ! nc_hb_switch storagebox; then
                warn "Nextcloud startet mit der Storage Box nicht sauber – zurück auf den lokalen Ordner (unverändert seit Beginn der Wartung)."
                nc_run_log nc_dc stop app </dev/null || true
                nc_hb_switch lokal || die "Rücknahme fehlgeschlagen – Wartungsmodus bleibt an. Lokale Daten unverändert in $NC_DATA/data. Protokoll: $NC_LOG"
                nc_state; die "Umzug zurückgenommen – Nextcloud läuft wieder lokal. Protokoll: $NC_LOG"
            fi
            NC_HB_ALT=1; nc_save; nc_state
            ok "Hauptspeicher jetzt auf der Storage Box (//$host/$user). Vorschau-Cache bleibt lokal ($NC_DATA/data/$NC_HB_APPDATA)."
            echo "  Die alte lokale Kopie bleibt in $NC_DATA/data, bis du sie löschst: ghostnode nextcloud hauptspeicher alte-kopie-loeschen"
            echo "  WICHTIG: die Dateien sind ab jetzt NICHT im täglichen Backup – Hetzner Console → Storage Box → Snapshots: automatische Snapshots einschalten."
            return 0 ;;
        lokal|local)
            nc_hb_on || { echo "Hauptspeicher ist schon lokal ($NC_DATA/data)."; return 0; }
            nc_hb_guard
            nc_svc_running app || die "Nextcloud läuft nicht – zuerst: ghostnode nextcloud update (dann erneut)."
            need=$(nc_hb_size); free=$(nc_hb_free "$NC_DATA")
            [[ "$need" =~ ^[0-9]+$ ]] && [[ "$free" =~ ^[0-9]+$ ]] || die "Größe/Platz nicht ermittelbar – nichts verändert."
            [ "$free" -gt $(( need + need / 10 + 1073741824 )) ] || die "Zu wenig Platz lokal ($NC_DATA): nötig $(( need / 1048576 )) MB + 10 % + 1 GB, frei $(( free / 1048576 )) MB – nichts verändert."
            nc_backup_before "Rückweg des Datenordners" || die "Ohne frisches Backup kein Rückweg – nichts verändert."
            step "Datenordner Storage Box → lokal (Wartungsmodus)"
            nc_hb_stop_app || { nc_run_log nc_dc up -d; nc_run_log nc_occ maintenance:mode --off </dev/null; die "Wartungsmodus/Stopp fehlgeschlagen – nichts verändert."; }
            if ! nc_hb_rsync zurueck; then
                nc_hb_switch storagebox || die "Zurückkopieren fehlgeschlagen UND Neustart mit der Box fehlgeschlagen – Wartungsmodus bleibt an. Protokoll: $NC_LOG"
                die "Zurückkopieren fehlgeschlagen/ungleich – Nextcloud läuft weiter mit der Storage Box. Protokoll: $NC_LOG"
            fi
            if ! nc_hb_switch lokal; then
                nc_run_log nc_dc stop app </dev/null || true
                nc_hb_switch storagebox || die "Rücknahme fehlgeschlagen – Wartungsmodus bleibt an. Daten unverändert auf der Storage Box. Protokoll: $NC_LOG"
                nc_state; die "Rückweg zurückgenommen – Nextcloud läuft weiter mit der Storage Box. Protokoll: $NC_LOG"
            fi
            NC_HB_ALT=0; nc_save
            u=$(nc_hb_unit); systemctl disable --now "$u" >/dev/null 2>&1 || true
            nc_state
            ok "Hauptspeicher wieder lokal ($NC_DATA/data). Die Daten auf der Storage Box bleiben als Kopie (Sub-Account $NC_HB_USER bleibt dafür reserviert)."
            echo "  Box-Kopie später löschen: in der Hetzner Console (Sub-Account) – Zugang hier entfernen: rm $NC_HB_CRED $NC_UNIT_DIR/$u"
            return 0 ;;
        budget)   # ghostnode nextcloud hauptspeicher budget 10T|500G|ganz – Anteil der Box für GhostCloud (Warnung 80 %, rot 90 %)
            a=${NC_HB_POS2:-}; [ -n "$a" ] || { echo "GhostCloud-Budget: $([ -n "$NC_HB_BUDGET" ] && nc_hr "$NC_HB_BUDGET" || echo 'ganze Box')"; return 0; }
            budget=$(nc_size_parse "$a") || die "Budget ungültig: $a (z. B. 10T, 500G oder ganz)"
            NC_HB_BUDGET=$budget; nc_save; nc_state
            ok "GhostCloud-Budget: $([ -n "$NC_HB_BUDGET" ] && nc_hr "$NC_HB_BUDGET" || echo 'ganze Box') – Warnung ab 80 %, rot ab 90 % (gemessen: von Nextcloud genutzter Platz, alle 10 Minuten)"
            return 0 ;;
        grenze)   # ghostnode nextcloud hauptspeicher grenze [an|aus] – harte Budget-Grenze (Standard an, sobald ein Budget gesetzt ist)
            a=${NC_HB_POS2:-}
            case "$a" in
                '') echo "Harte Budget-Grenze: $(nc_hb_grenze_on && echo 'an' || echo 'aus')$([ -z "$NC_HB_BUDGET" ] && echo ' (kein Budget gesetzt – ghostnode nextcloud hauptspeicher budget 10T)')$([ -s "$NC_GRENZE" ] && echo ' · Uploads sind GERADE GESPERRT')"; return 0 ;;
                an|aus) NC_HB_GRENZE=$a; nc_save; nc_state
                    ok "Harte Budget-Grenze: $a$([ "$a" = an ] && echo ' – ab 100 % des Budgets keine neuen Uploads (Lesen/Löschen gehen), Freigabe unter 98 %; geprüft alle 10 Minuten')"
                    nc_hb_grenze_now || true; return 0 ;;
                *) die "Aufruf: ghostnode nextcloud hauptspeicher grenze an|aus" ;;
            esac ;;
        alte-kopie-loeschen)
            nc_hb_on && [ "$NC_HB_ALT" = 1 ] || die "Keine alte lokale Kopie vorhanden (Hauptspeicher: $NC_HAUPTSPEICHER)."
            nc_hb_guard
            nc_dc exec -T -u www-data app test -f "/srv/ncdata/$NC_HB_MARK" </dev/null >/dev/null 2>&1 \
                || die "Nextcloud läuft nicht sichtbar auf der Storage Box (Prüfdatei in /srv/ncdata fehlt) – nichts gelöscht."
            [ -t 0 ] || die "Löschen geht nur im Terminal (Bestätigung)."
            echo "  Löscht die alte lokale Kopie in $NC_DATA/data (alles außer dem Vorschau-Cache $NC_HB_APPDATA). Die Dateien auf der Storage Box bleiben."
            read -r -p "  Tippe LÖSCHEN: " a; [ "$a" = LÖSCHEN ] || die "Abgebrochen."
            nc_run_log nc_dc run --rm --no-deps -T -u www-data -v "$NC_DATA/data:/gn-alt" --entrypoint find app /gn-alt -mindepth 1 -maxdepth 1 ! -name "$NC_HB_APPDATA" -exec rm -rf {} + </dev/null \
                || die "Alte Kopie nicht vollständig gelöscht – Protokoll: $NC_LOG"
            NC_HB_ALT=0; nc_save; nc_state
            ok "Alte lokale Kopie gelöscht (Vorschau-Cache bleibt)." ;;
        *) die "Aufruf: ghostnode nextcloud hauptspeicher [status|storagebox --host=uNNNNN-subN.your-storagebox.de --user=uNNNNN-subN [--smb=3.1.1|3.0] [--budget=10T] [--stdin]|budget 10T|500G|ganz|grenze an|aus|lokal|alte-kopie-loeschen]" ;;
    esac
}
# ---- ☁️ Werkzeuge für die Zentrale (Admin → Server → ☁️ Nextcloud → Werkzeuge): feste occ-Aufgaben, jeder Wert streng geprüft.
# Nie ein freier occ-Befehl: der Root-Agent ruft nur „ghostnode nextcloud werkzeug NAME [WERT …]“ mit genau diesen Namen auf (gleiche Prüfungen
# im Agent – nct_action – und auf der Webseite – nct_arg_ok). Werte gehen einzeln als Argumente an occ (hinter „--“), nie durch eine Shell.
# Ausgabe gekürzt (NC_TOOL_MAX Zeilen à 300 Zeichen), ohne Farb-/Steuerzeichen, Geheimnisse geschwärzt. Lange Läufe (scan alle, reparieren teuer,
# papierkorb/versionen alle) laufen im Hintergrund (systemd-run), Stand in $NC_TOOL_JOB → status.json → Zentrale.
# Absichtlich nicht dabei: user:resetpassword/user:add (Passwörter nie über die Webseite – Konten kommen über „Mit GhostNode anmelden“, Notfall-Admin
# nur im Terminal), user:delete, app:install/enable/disable/remove (Apps nur bewusst im Terminal), config:* (Einstellungen setzt nur das Root-Script),
# encryption:*, db:convert-type, upgrade (macht ghostnode update mit Sicherungspunkt), group:add/delete, Gruppe „admin“ (nie Admin über die Webseite).
NC_TOOL_JOB=${NC_TOOL_JOB:-$(dirname "$NC_STATE")/nextcloud-werkzeug.json}
NC_TOOL_UNIT=ghostnode-nc-werkzeug
NC_TOOL_MAX=${NC_TOOL_MAX:-58}
NC_SYSTEMD_RUN=${NC_SYSTEMD_RUN:-/run/systemd/system}   # gibt es nur mit laufendem systemd (sonst laufen lange Aufgaben im Vordergrund)
NC_TOOL_LOCK=${NC_TOOL_LOCK:-/run/ghostnode-nc-werkzeug.lock}   # eigene Sperre der Hintergrund-Läufe (nie die globale Sperre über Stunden halten)
NC_TOOL_WSEIT=${NC_TOOL_WSEIT:-$(dirname "$NC_STATE")/nc-wartung-seit}   # Zeitpunkt „wartung an“ über die Werkzeuge (Anzeige „Wartung an seit …“)
# Wer ruft? Der Root-Agent setzt GN_NCT_VON=web für jeden Auftrag aus der Zentrale und GN_NCT_SU=1 nur, wenn er den Auftraggeber selbst als RootAdmin
# geprüft hat (Liste nur root). Aus dem root-Terminal (ohne GN_NCT_VON) ist alles erlaubt.
nc_tool_su() { [ "${GN_NCT_VON:-}" != web ] || [ "${GN_NCT_SU:-}" = 1 ]; }
NC_2FA_PROVIDERS="totp backup_codes twofactor_webauthn email twofactor_nextcloud_notification"   # bekannte Anbieter-Kennungen (occ twofactorauth:disable UID ANBIETER)
nc_uid_ok() { local LC_ALL=C; [[ "${1:-}" =~ ^[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}$ ]] && { [ "${1,,}" != alle ] || [ "$1" = alle ]; }; }   # Nextcloud-Kennung (SSO = Konto-Nummer, lokal z. B. notfall-admin); „ALLE“/„Alle“ nie
nc_group_ok() { local LC_ALL=C; [[ "${1:-}" =~ ^[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}$ ]] && [ "${1,,}" != admin ]; }   # nie die Gruppe admin
nc_mail_ok() {
    local LC_ALL=C
    [ "${#1}" -le 254 ] && [[ "$1" =~ ^[A-Za-z0-9_%+]([A-Za-z0-9._%+-]{0,62}[A-Za-z0-9_%+-])?@([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$ ]] && [[ "$1" != *..* ]]
}
nc_quota_ok() { local LC_ALL=C; [[ "${1:-}" =~ ^(none|default|[1-9][0-9]{0,4}(MB|GB|TB))$ ]]; }   # → occ: „none“, „default“ oder „10 GB“
nc_tool_clean() {   # stdin → höchstens NC_TOOL_MAX Zeilen à 300 Zeichen, ohne Farbcodes/Steuerzeichen, Geheimnisse geschwärzt
    sed -E 's/\x1b\[[0-9;?]*[A-Za-z]//g' | tr -d '\000-\010\013-\037\177' \
        | sed -E "s/(pass(wor[dt])?|passwd|secret|token|api[-_]?key|clientsecret)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig; s/gn[sc]_[0-9a-f]{6,}/gn•_•••/g; s#(\\\\?/(index\.php\\\\?/)?s\\\\?/)[A-Za-z0-9]{4,}#\1•••#g" \
        | awk -v m="$NC_TOOL_MAX" '{ if (NR <= m) { if (length($0) > 300) $0 = substr($0, 1, 300) "…"; print } } END { if (NR > m) printf "… gekürzt: %d von %d Zeilen – vollständig im Terminal (ghostnode nextcloud occ …)\n", m, NR }'
}
nc_tool_run() { local rc; nc_occ "$@" </dev/null 2>&1 | nc_tool_clean; rc=${PIPESTATUS[0]}; return "$rc"; }   # occ im Container → gekürzte Ausgabe, Rückgabe von occ
nc_tool_job() {   # nc_tool_job ZUSTAND TEXT [AUSGABE-DATEI] → $NC_TOOL_JOB (atomar, ohne Geheimnisse: Ausgabe nur gekürzt/geschwärzt)
    local d f; d=$(dirname "$NC_TOOL_JOB"); install -d -m 0750 "$d" 2>/dev/null || true
    f=$(mktemp "$d/.nc-werkzeug.XXXXXX") || return 1
    GN_S=$1 GN_M=$2 GN_O=${3:-} python3 -I -c 'import json,os,time
E=os.environ; out=""
if E["GN_O"]:
    try: out=open(E["GN_O"], encoding="utf-8", errors="replace").read()[-4000:]
    except OSError: out=""
print(json.dumps({"state": E["GN_S"], "msg": E["GN_M"][:200], "time": int(time.time()), "out": out}, ensure_ascii=False))' > "$f" || { rm -f "$f"; return 1; }
    chown root:"$APP_USER" "$f" 2>/dev/null || true; chmod 640 "$f"; mv -f "$f" "$NC_TOOL_JOB"
}
nc_tool_lock() {   # nc_tool_lock WARTEN – eigene Sperre der langen Läufe (fd 201) → 0 bekommen
    command -v flock >/dev/null 2>&1 || return 0
    { ( umask 077; : >> "$NC_TOOL_LOCK" ) && exec 201<> "$NC_TOOL_LOCK"; } 2>/dev/null || return 0
    if [ "$1" = 0 ]; then flock -n 201; else flock -w "$1" 201; fi
}
nc_tool_bg() {   # nc_tool_bg NAME WERT… – startet den Lauf im Hintergrund (systemd-run) und kehrt sofort zurück; ohne systemd hier im Vordergrund (→ 1)
    command -v systemd-run >/dev/null 2>&1 && [ -d "$NC_SYSTEMD_RUN" ] || return 1
    nc_tool_lock 0 || die "Es läuft schon ein Nextcloud-Werkzeug im Hintergrund – Stand: ghostnode nextcloud werkzeug hintergrund"
    systemctl is-active --quiet "$NC_TOOL_UNIT" 2>/dev/null && die "Es läuft schon ein Nextcloud-Werkzeug im Hintergrund – Stand: ghostnode nextcloud werkzeug hintergrund"
    local env=(--setenv=GN_NCT_BG=1); [ -n "${GN_NCT_VON:-}" ] && env+=(--setenv=GN_NCT_VON="$GN_NCT_VON"); [ "${GN_NCT_SU:-}" = 1 ] && env+=(--setenv=GN_NCT_SU=1)
    # den Stand „läuft“ schreibt erst der Lauf selbst (sonst könnte ein schneller Lauf sein „ok“ vor unserem „läuft“ schreiben)
    systemd-run --unit="$NC_TOOL_UNIT" --collect --quiet -p RuntimeMaxSec=21600 "${env[@]}" -- bash "$(readlink -f "$0")" nextcloud werkzeug "$@" >/dev/null \
        || { nc_tool_job Fehler "$* – Start im Hintergrund fehlgeschlagen"; die "Hintergrund-Lauf ließ sich nicht starten."; }
    ok "Läuft im Hintergrund ($*) – Stand: Zentrale → Server → ☁️ Nextcloud → Werkzeuge bzw. ghostnode nextcloud werkzeug hintergrund"
    return 0
}
nc_tool_long() {   # nc_tool_long NAME WERT… -- OCC-ARG… – im Hintergrund starten oder (im Hintergrund-Lauf/ohne systemd) hier ausführen + Stand schreiben
    local spec=() rc o
    while [ $# -gt 0 ] && [ "$1" != -- ]; do spec+=("$1"); shift; done; shift
    if [ -z "${GN_NCT_BG:-}" ] && nc_tool_bg "${spec[@]}"; then return 0; fi
    nc_tool_lock 60 || die "Es läuft schon ein Nextcloud-Werkzeug im Hintergrund (Sperre $NC_TOOL_LOCK) – dessen Stand bleibt stehen."
    # abgebrochen (systemctl stop, Zeitlimit, Strg+C): Endstand statt eines ewigen „läuft“ (SIGKILL fängt die Anzeige ab: „läuft“ ohne aktive Einheit)
    o=$(mktemp) || die "mktemp"; rc=0
    # N5: occ im Container läuft nach einem Abbruch evtl. weiter – das sagt der Endstand ehrlich; die Zwischendatei wird gelöscht
    trap 'rm -f "'"$o"'"; nc_tool_job Fehler "'"${spec[*]}"' – abgebrochen (occ läuft im Container evtl. noch weiter)"; exit 143' TERM INT HUP
    nc_tool_job läuft "${spec[*]}"   # erst nach dem trap: ein Abbruch im ersten Moment hinterließ sonst ein ewiges „läuft“
    nc_tool_run "$@" > "$o" || rc=$?
    cat "$o"
    if [ "$rc" = 0 ]; then nc_tool_job ok "${spec[*]} – fertig" "$o"; else nc_tool_job Fehler "${spec[*]} – Fehler (rc=$rc)" "$o"; fi
    trap - TERM INT HUP
    rm -f "$o"; return "$rc"
}
nc_tool_target() {   # nc_tool_target UID → NC_T_ID (echte Kennung laut Nextcloud), NC_T_ADMIN (1 = in Gruppe admin); stirbt, wenn es das Konto nicht gibt
    local j r
    j=$(nc_occ user:info --output=json -- "$1" </dev/null 2>/dev/null) || die "Konto „$1“ gibt es in Nextcloud nicht."
    r=$(printf '%s' "$j" | python3 -I -c 'import json,re,sys
try: d=json.load(sys.stdin)
except Exception: sys.exit(1)
u=d.get("user_id") if isinstance(d, dict) else None
g=d.get("groups") if isinstance(d, dict) else None
if not isinstance(u, str) or not re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}", u) or not isinstance(g, list): sys.exit(1)
print(u, 1 if any(isinstance(x, str) and x.lower() == "admin" for x in g) else 0)' 2>/dev/null) || die "Konto „$1“: Angaben von Nextcloud nicht lesbar – nichts geändert."
    read -r NC_T_ID NC_T_ADMIN <<<"$r"
    [ "${NC_T_ID,,}" = "${1,,}" ] || die "Konto „$1“: Nextcloud meldet ein anderes Konto – nichts geändert."
}
nc_tool_guard() {   # nc_tool_guard AUFGABE UID – echte Kennung holen; Notfall-Admin + Konten der Gruppe admin schützen
    nc_tool_target "$2"
    if [ "$1" = deaktivieren ] && { [ "${NC_T_ID,,}" = "${NC_ADMIN_NAME,,}" ] || [ "${2,,}" = "${NC_ADMIN_NAME,,}" ]; }; then
        die "Der Notfall-Admin ($NC_ADMIN_NAME) wird nie über die Werkzeuge deaktiviert – er ist der Notzugang."
    fi
    if [ "$NC_T_ADMIN" = 1 ] || [ "${NC_T_ID,,}" = "${NC_ADMIN_NAME,,}" ]; then
        nc_tool_su || die "Konto „$NC_T_ID“ ist in Nextcloud Admin (Gruppe admin) – das dürfen nur RootAdmins ändern."
    fi
}
nc_tool_extern() {   # files_external:list ohne Zugangsdaten: nur Nummer, Ordner, Art, Anmeldeart, für wen
    local j; j=$(nc_occ files_external:list --output=json </dev/null 2>/dev/null) || { echo "Externer Speicher: App files_external aus oder Nextcloud antwortet nicht."; return 1; }
    printf '%s' "$j" | python3 -I -c 'import json,sys
try: d=json.load(sys.stdin)
except Exception: print("keine Angaben"); sys.exit(0)
if not d: print("Kein externer Speicher eingetragen.")
for m in d if isinstance(d, list) else []:
    if not isinstance(m, dict): continue
    st=str(m.get("storage","")).rsplit("\\",1)[-1]; au=str(m.get("authentication_type","")).split("::")[0]
    who=", ".join([str(x) for x in (m.get("applicable_users") or [])] + ["Gruppe " + str(x) for x in (m.get("applicable_groups") or [])]) or "alle"
    print("#%s  %s  (%s, %s) – %s" % (m.get("mount_id","?"), str(m.get("mount_point",""))[:80], st[:30], au[:30], who[:120]))' | nc_tool_clean
}
nc_tool_apps() {   # app:list als kurze Liste: aktive Apps mit Version, abgeschaltete nur als Namen
    local j; j=$(nc_occ app:list --output=json </dev/null 2>/dev/null) || { echo "Nextcloud antwortet nicht."; return 1; }
    printf '%s' "$j" | python3 -I -c 'import json,sys,textwrap
try: d=json.load(sys.stdin)
except Exception: print("keine Angaben"); sys.exit(0)
en=d.get("enabled") or {}; di=d.get("disabled") or {}
print("Aktiv (%d):" % len(en))
for k in sorted(en): print("  %s %s" % (k[:60], str(en[k])[:20]))
print("Aus (%d):" % len(di))
for l in textwrap.wrap(", ".join(sorted(di)), 110): print("  " + l)' | nc_tool_clean
}
nc_tool_list() {
    cat <<'TXT'
Nextcloud-Werkzeuge (auch in der Zentrale → Server → ☁️ Nextcloud → Werkzeuge) – ghostnode nextcloud werkzeug NAME [WERT …]
 lesen:    status · pruefen · apps · app_updates · benutzer [SEITE] · benutzer_info UID · gruppen · log [ZEILEN 1-50] · jobs · extern
           zweifaktor_status UID · hintergrund
 wartung:  wartung an|aus · db · reparieren [teuer] · scan UID|alle · aufraeumen · papierkorb UID|alle · versionen UID|alle
           app_update (nur bei offenem App-Store) · appstore status|an [MINUTEN]|aus · mimetype
 benutzer: aktivieren UID · deaktivieren UID · email UID ADRESSE · quota UID none|default|10GB · gruppe_rein UID GRUPPE · gruppe_raus UID GRUPPE
           zweifaktor_aus UID
 Nie hier: Passwörter (Anmeldung über GhostID, Notzugang /login?direct=1), Konten anlegen/löschen, Apps installieren, Gruppe „admin“.
 Aus der Zentrale nur RootAdmins: log, gruppe_rein, zweifaktor_aus, „alle“-Läufe und Konten der Nextcloud-Gruppe admin (im root-Terminal immer).
TXT
}
nc_tool_job_show() {
    [ -s "$NC_TOOL_JOB" ] || { echo "Kein Hintergrund-Lauf bisher."; return 0; }
    python3 -I -c 'import json,sys,time
try: j=json.load(open(sys.argv[1]))
except Exception: print("Stand nicht lesbar."); sys.exit(0)
st=j.get("state","?")
if st == "läuft" and sys.argv[2] != "active": st = "abgebrochen (Lauf endete ohne Abschluss)"
print("Hintergrund: %s – %s (%s)" % (st, j.get("msg",""), time.strftime("%d.%m.%Y %H:%M", time.localtime(int(j.get("time",0))))))
if j.get("out"): print(j["out"])' "$NC_TOOL_JOB" "$(systemctl is-active "$NC_TOOL_UNIT" 2>/dev/null || echo inactive)" | nc_tool_clean
}
nc_tool_bad() { die "Ungültige Angabe für „$1“ – ghostnode nextcloud werkzeug liste"; }
nc_tool_cmd() {   # ghostnode nextcloud werkzeug NAME [WERT …] – nur feste Aufgaben (siehe nc_tool_list)
    local name=${1:-liste}; [ $# -gt 0 ] && shift
    local v=("$@") n=$# p rc=0 x lines min
    case "$name" in
        liste|hilfe|help) nc_tool_list; return 0 ;;
        hintergrund) [ "$n" = 0 ] || nc_tool_bad "$name"; nc_tool_job_show; return 0 ;;
    esac
    nc_installed || die "Nextcloud ist hier nicht eingerichtet – zuerst: ghostnode nextcloud install"
    nc_load
    [ "$NC_READY" = 1 ] || die "Nextcloud ist noch nicht fertig eingerichtet – ghostnode nextcloud status"
    nc_dc ps --status running --services 2>/dev/null </dev/null | grep -qx app || die "Nextcloud läuft nicht – ghostnode nextcloud status (Dienst neu starten: systemctl restart $NC_UNIT)"
    case "$name" in
        status|pruefen|apps|app_updates|gruppen|jobs|extern|db|aufraeumen|app_update|mimetype) [ "$n" = 0 ] || nc_tool_bad "$name" ;;
        benutzer_info|zweifaktor_status|aktivieren|deaktivieren|zweifaktor_aus) [ "$n" = 1 ] && nc_uid_ok "${v[0]}" || nc_tool_bad "$name" ;;
        scan|papierkorb|versionen) [ "$n" = 1 ] && nc_uid_ok "${v[0]}" || nc_tool_bad "$name" ;;   # „alle“ ist auch eine gültige Form
        benutzer) [ "$n" = 0 ] || { [ "$n" = 1 ] && [[ "${v[0]}" =~ ^[1-9][0-9]{0,2}$ ]]; } || nc_tool_bad "$name" ;;
        log) [ "$n" = 0 ] || { [ "$n" = 1 ] && [[ "${v[0]}" =~ ^[1-9][0-9]?$ ]] && [ "${v[0]}" -le 50 ]; } || nc_tool_bad "$name" ;;
        wartung) [ "$n" = 1 ] && [[ "${v[0]}" =~ ^(an|aus)$ ]] || nc_tool_bad "$name" ;;
        reparieren) [ "$n" = 0 ] || { [ "$n" = 1 ] && [ "${v[0]}" = teuer ]; } || nc_tool_bad "$name" ;;
        appstore) { [ "$n" = 1 ] && [[ "${v[0]}" =~ ^(status|an|aus)$ ]]; } || { [ "$n" = 2 ] && [ "${v[0]}" = an ] && [[ "${v[1]}" =~ ^[0-9]{1,3}$ ]] && [ "${v[1]}" -ge 5 ] && [ "${v[1]}" -le 480 ]; } || nc_tool_bad "$name" ;;
        email) [ "$n" = 2 ] && nc_uid_ok "${v[0]}" && nc_mail_ok "${v[1]}" || nc_tool_bad "$name" ;;
        quota) [ "$n" = 2 ] && nc_uid_ok "${v[0]}" && nc_quota_ok "${v[1]}" || nc_tool_bad "$name" ;;
        gruppe_rein|gruppe_raus) [ "$n" = 2 ] && nc_uid_ok "${v[0]}" && nc_group_ok "${v[1]}" || nc_tool_bad "$name" ;;
        *) die "Unbekanntes Werkzeug „$name“ – ghostnode nextcloud werkzeug liste" ;;
    esac
    [ "$name" = deaktivieren ] && [ "${v[0],,}" = "${NC_ADMIN_NAME,,}" ] && die "Der Notfall-Admin ($NC_ADMIN_NAME) wird nie über die Werkzeuge deaktiviert – er ist der Notzugang."
    case "$name" in   # nur RootAdmins (aus der Zentrale; gleiche Liste wie Agent und Webseite) – aus dem root-Terminal immer
        log|gruppe_rein|zweifaktor_aus) nc_tool_su || die "„$name“ dürfen aus der Zentrale nur RootAdmins." ;;
        scan|papierkorb|versionen) [ "${v[0]}" != alle ] || nc_tool_su || die "„$name alle“ dürfen aus der Zentrale nur RootAdmins." ;;
    esac
    case "$name" in   # Konto-Aufgaben: echte Kennung von Nextcloud (Groß-/Kleinschreibung!), Notfall-Admin + Admins geschützt
        aktivieren|deaktivieren|email|quota|gruppe_rein|gruppe_raus|zweifaktor_aus) nc_tool_guard "$name" "${v[0]}"; v[0]=$NC_T_ID ;;
        papierkorb|versionen) [ "${v[0]}" = alle ] || { nc_tool_guard "$name" "${v[0]}"; v[0]=$NC_T_ID; } ;;
    esac
    case "$name" in
        status|pruefen|apps|app_updates|benutzer|benutzer_info|gruppen|log|jobs|extern|zweifaktor_status) ;;
        appstore) [ "${v[0]}" = status ] || logger -t ghostnode "Nextcloud-Werkzeug: $name ${v[*]}" 2>/dev/null || true ;;
        *) logger -t ghostnode "Nextcloud-Werkzeug: $name ${v[*]}" 2>/dev/null || true ;;   # ändernde Aufgaben ins Systemprotokoll (die Webseite schreibt ihr Audit-Log)
    esac
    case "$name" in
        status) nc_tool_run status ;;
        pruefen) nc_tool_run setupchecks ;;
        apps) nc_tool_apps ;;
        app_updates)
            if nc_store_open; then nc_tool_run app:update --all --showonly
            else echo "App-Store ist zu – Updates der Store-Apps lassen sich nur im App-Store-Fenster prüfen (Werkzeug appstore an)."; fi ;;
        benutzer) p=${v[0]:-1}; nc_tool_run user:list --limit=50 --offset=$(( (p - 1) * 50 )) ;;
        benutzer_info) nc_tool_run user:info -- "${v[0]}" ;;
        gruppen) nc_tool_run group:list ;;
        log) lines=${v[0]:-30}; nc_tool_run log:tail -- "$lines" ;;
        jobs) nc_tool_run background-job:list --limit=40 ;;
        extern) nc_tool_extern ;;
        zweifaktor_status) nc_tool_run twofactorauth:state -- "${v[0]}" ;;
        wartung)
            # Wartung gehört ab jetzt den Werkzeugen: Marke eines abgebrochenen Backups weg (sonst beendete das nächste Backup diese Wartung)
            if [ "${v[0]}" = an ]; then nc_tool_run maintenance:mode --on || return 1; rm -f "$NC_BK_MARK"; { date +%s > "$NC_TOOL_WSEIT.tmp" && mv -f "$NC_TOOL_WSEIT.tmp" "$NC_TOOL_WSEIT"; } 2>/dev/null || true
            else nc_tool_run maintenance:mode --off || return 1; rm -f "$NC_TOOL_WSEIT" "$NC_BK_MARK"; fi ;;
        db) for x in db:add-missing-indices db:add-missing-columns db:add-missing-primary-keys; do echo "── $x"; nc_tool_run "$x" || rc=1; done; return "$rc" ;;
        reparieren) if [ "${v[0]:-}" = teuer ]; then nc_tool_long reparieren teuer -- maintenance:repair --include-expensive; else nc_tool_run maintenance:repair; fi ;;
        scan) if [ "${v[0]}" = alle ]; then nc_tool_long scan alle -- files:scan --all; else nc_tool_run files:scan -- "${v[0]}"; fi ;;
        aufraeumen) nc_tool_run files:cleanup ;;
        papierkorb) if [ "${v[0]}" = alle ]; then nc_tool_long papierkorb alle -- trashbin:cleanup --all-users; else nc_tool_run trashbin:cleanup -- "${v[0]}"; fi ;;
        versionen) if [ "${v[0]}" = alle ]; then nc_tool_long versionen alle -- versions:cleanup; else nc_tool_run versions:cleanup -- "${v[0]}"; fi ;;
        app_update)
            nc_store_open || die "App-Store ist zu – zuerst das Fenster öffnen (Werkzeug „appstore an“, schließt sich selbst), dann app_update."
            nc_tool_run app:update --all ;;
        appstore) min=${v[1]:-60}; NC_STORE_MIN=$min nc_appstore_cmd "${v[0]}" 2>&1 | nc_tool_clean; return "${PIPESTATUS[0]}" ;;
        mimetype) nc_tool_run maintenance:mimetype:update-db && nc_tool_run maintenance:mimetype:update-js ;;
        aktivieren) nc_tool_run user:enable -- "${v[0]}" ;;
        deaktivieren) nc_tool_run user:disable -- "${v[0]}" ;;
        email) nc_tool_run user:setting -- "${v[0]}" settings email "${v[1]}" ;;
        quota) x=${v[1]}; [[ "$x" =~ ^[0-9] ]] && x="${x%[MGT]B} ${x: -2}"; nc_tool_run user:setting -- "${v[0]}" files quota "$x" ;;
        gruppe_rein) nc_tool_run group:adduser -- "${v[1]}" "${v[0]}" ;;
        gruppe_raus) nc_tool_run group:removeuser -- "${v[1]}" "${v[0]}" ;;
        zweifaktor_aus)
            for p in $NC_2FA_PROVIDERS; do echo "── $p"; nc_tool_run twofactorauth:disable -- "${v[0]}" "$p" || true; done
            nc_tool_run twofactorauth:state -- "${v[0]}" ;;
    esac
}
nc_remove() {   # Dienst, Container, nginx, OIDC-App weg – Daten, Datenbank und Schlüssel bleiben (außer --daten-loeschen nach zwei Bestätigungen + Backup)
    nc_installed || die "Nextcloud ist hier nicht eingerichtet."
    nc_load
    local wipe=0 a; [ "${NC_WIPE:-0}" = 1 ] && wipe=1
    nc_hb_on && die "Die Dateien liegen auf der Storage Box (Hauptspeicher) – zuerst zurückholen: ghostnode nextcloud hauptspeicher lokal, dann entfernen."
    if [ "$wipe" = 1 ]; then
        [ -t 0 ] || die "Daten löschen geht nur im Terminal (zwei Bestätigungen) – --yes reicht dafür nicht."
        read -r -p "  ALLE Nextcloud-Daten (Dateien, Kalender, Kontakte, Datenbank, Schlüssel) endgültig löschen? Tippe LÖSCHEN: " a; [ "$a" = LÖSCHEN ] || die "Abgebrochen."
        read -r -p "  Zur Sicherheit: tippe die Adresse ($NC_HOST): " a; [ "$a" = "$NC_HOST" ] || die "Abgebrochen."
        if [ "${NC_DATA_BACKUP:-0}" != 1 ]; then   # die Dateien selbst sind nicht im täglichen Backup – nur mit ausdrücklichem Satz
            echo "  ACHTUNG: Die Dateien in $NC_DATA/data sind NICHT im Backup (NC_DATA_BACKUP ist aus) – nach dem Löschen sind sie endgültig weg."
            read -r -p "  Tippe DATEIEN-OHNE-BACKUP-LOESCHEN: " a; [ "$a" = DATEIEN-OHNE-BACKUP-LOESCHEN ] || die "Abgebrochen."
        fi
    elif [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        read -r -p "  Nextcloud abschalten und entfernen? Daten, Datenbank und Schlüssel bleiben. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Nextcloud entfernen"
    if [ -x "$NC_BACKUP_BIN" ]; then
        local brc=0; run_backup "$NC_BACKUP_BIN" || brc=$?
        if [ "$brc" = 0 ] || [ "$brc" = 3 ]; then ok "Backup vorher (/var/backups/ghostnode)"
        elif [ "$wipe" = 1 ]; then die "Backup fehlgeschlagen – Daten werden NICHT gelöscht."
        else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi
    elif [ "$wipe" = 1 ]; then die "Kein Backup möglich (ghostnode-backup fehlt) – Daten werden NICHT gelöscht."; fi
    systemctl disable --now "$NC_UNIT-cron.timer" >/dev/null 2>&1 || true
    systemctl disable --now "$NC_UNIT-sync.timer" >/dev/null 2>&1 || true
    systemctl disable --now "$NC_UNIT" >/dev/null 2>&1 || true
    systemctl disable --now "$NC_UNIT-db" >/dev/null 2>&1 || true
    rm -f "$NC_UNIT_DIR/$NC_UNIT-db.service" "$NC_UNIT_DIR/$NC_UNIT.service" "$NC_UNIT_DIR/$NC_UNIT-cron.service" "$NC_UNIT_DIR/$NC_UNIT-cron.timer" "$NC_UNIT_DIR/$NC_UNIT-sync.service" "$NC_UNIT_DIR/$NC_UNIT-sync.timer"; systemctl daemon-reload 2>/dev/null || true
    [ -f "$NC_DIR/docker-compose.yml" ] && { nc_run_log nc_dc down --remove-orphans || warn "Container nicht sauber gestoppt – docker ps prüfen."; }
    rm -f "$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud.conf" "$NC_NGINX_DIR/sites-available/ghostnode-nextcloud.conf" "$NC_NGINX_DIR/sites-enabled/ghostnode-nextcloud-office.conf" "$NC_NGINX_DIR/sites-available/ghostnode-nextcloud-office.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    NC_OFFICE=0; nc_web_office
    if want web && [ -f "${WEB_DIR:-/nonexistent}/tools/nextcloud-oidc.php" ]; then (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/nextcloud-oidc.php" remove >/dev/null 2>&1) && ok "OIDC-App auf der Webseite entfernt (Anmeldungen widerrufen)"; fi
    rm -f "$NC_STATE" "$CONF_DIR/backup.d/nextcloud.sh"
    [ "$(basename "$NC_DIR")" = nextcloud ] || die "Ordner unklar ($NC_DIR) – nicht gelöscht."
    rm -rf "${NC_DIR:?}"
    if [ "$wipe" = 1 ]; then
        printf 'DROP DATABASE IF EXISTS `%s`; DROP USER IF EXISTS '"'"'%s'"'"'@'"'"'localhost'"'"';\n' "$NC_DB_NAME" "$NC_DB_USER" | mysql --protocol=socket -uroot 2>>"$NC_LOG" || warn "Datenbank/Benutzer nicht gelöscht – von Hand: mysql -e 'DROP DATABASE $NC_DB_NAME'"
        [ "$(basename "$NC_DATA")" = ghostnode-nextcloud ] && rm -rf "${NC_DATA:?}"
        rm -f "$NC_ENV" "$NC_ADMIN_FILE" "$NC_SP_ENV" "$NC_CONF"
        ok "Nextcloud und alle Daten gelöscht (Backup: /var/backups/ghostnode). Zertifikat bleibt: certbot delete --cert-name $NC_HOST"
    else
        mv -f "$NC_CONF" "$NC_CONF.entfernt"
        ok "Entfernt. Behalten: Daten + Code $NC_DATA, Datenbank „$NC_DB_NAME“, Schlüssel $NC_ENV, Zertifikat $NC_HOST, Docker."
        echo "  Wieder einschalten: ghostnode nextcloud install (nutzt alles weiter).  Ganz löschen: ghostnode nextcloud remove --daten-loeschen"
    fi
    nc_docs_alt   # ohne Office gehört eine frühere GhostPad-Adresse wieder ganz der Weiterleitung
}
nc_status() {
    if ! nc_installed; then echo "Nextcloud: nicht eingerichtet – ghostnode nextcloud install (optional, eigene Subdomain cloud.<domain>)"; return 0; fi
    nc_load
    echo "${c_b}Nextcloud${c_0}  https://$NC_HOST"
    echo "  Version:     ${NC_INSTALLED:-?} (fest: $NC_VERSION, Abbild apache, Tag + Digest) · user_oidc ${NC_OIDC_APP:-–} (fest: $NC_OIDC_APP_VERSION) · Valkey ${NC_KV_IMAGE##*:}" | sed -E 's/@sha256:[0-9a-f]{64}//g'
    echo "  Dienst:      $(is_active "$NC_UNIT" && echo läuft || echo aus) · $(nc_health && echo 'antwortet' || echo 'antwortet nicht') auf 127.0.0.1:$NC_PORT · Hintergrundjobs: $(is_active "$NC_UNIT-cron.timer" && echo 'Timer aktiv' || echo 'Timer aus')"
    echo "  Anmeldung:   $([ "$NC_SSO" = 1 ] && { [ "$NC_SSO_AUTO" = 1 ] && echo 'nur GhostID (automatisch, Recht cloud.access)' || echo 'GhostID-Knopf + lokale Konten'; } || echo 'nur lokale Konten') · Notzugang /login?direct=1 ($NC_ADMIN_NAME, $NC_ADMIN_FILE)"
    echo "  Mail:        $([ "$NC_MAIL" = mailcow ] && echo 'über Mailcow (no-reply)' || echo 'aus (keine umgeschaltete Mailcow)')"
    if nc_hb_on; then
        echo "  Speicher:    Hauptspeicher Storage Box //$NC_HB_HOST/$NC_HB_USER → $NC_HB_MNT ($(nc_hb_mounted && echo eingehängt || echo 'NICHT eingehängt – Nextcloud startet so nicht')) · Vorschau-Cache lokal ($NC_HB_APPDATA) · externer Speicher: $([ "$NC_SPEICHER" = 1 ] && echo an || echo aus)"
        echo "  Backup:      Datenbank + config/ + App-Liste täglich – Dateien NUR durch die Snapshots der Storage Box gesichert (Hetzner Console → Snapshots, automatisch einschalten)"
        [ "$NC_HB_ALT" = 1 ] && echo "  Alte Kopie:  $NC_DATA/data (Stand vor dem Umzug) – nach Prüfung löschen: ghostnode nextcloud hauptspeicher alte-kopie-loeschen"
        while read -r lv txt; do echo "  Füllstand:   $([ "$lv" = rot ] && echo '⛔ ')$([ "$lv" = warn ] && echo '⚠ ')$txt"; done < <(nc_hb_fill_lines)
    else
        echo "  Speicher:    Daten lokal $NC_DATA/data ($(du -sh "$NC_DATA/data" 2>/dev/null | cut -f1 || echo ?)) · externer Speicher (Storage Box): $([ "$NC_SPEICHER" = 1 ] && echo an || echo aus)"
        echo "  Backup:      Datenbank + config/ + App-Liste täglich$([ "$NC_DATA_BACKUP" = 1 ] && echo ' + Datenordner' || echo " – Datenordner NICHT im täglichen Backup (NC_DATA_BACKUP='1' in $NC_CONF)")"
    fi
    echo "  Verschlüsselung: serverseitige Verschlüsselung aus (Schlüssel lägen auf demselben Server) · Datenträger/Storage Box: siehe server/ROOTSERVER.md"
    echo "  Office:      $([ "$NC_OFFICE" = 1 ] && echo "an – https://$NC_OFFICE_HOST (richdocuments ${NC_OFFICE_APP:-–}, Collabora ${NC_OFFICE_IMAGE#*code:})" || echo 'aus – ghostnode nextcloud office an') " | sed -E 's/@sha256:[0-9a-f]{64}//g'
    local run s; run=$(nc_dc ps --status running --services 2>/dev/null </dev/null || true)
    [ "$NC_OFFICE" = 1 ] && printf '  %-12s %s\n' office "$(grep -qx office <<<"$run" && echo läuft || echo aus)"
    for s in app redis; do printf '  %-12s %s\n' "$s" "$(grep -qx "$s" <<<"$run" && echo läuft || echo aus)"; done
    [ -s "$NC_LE_LIVE/$NC_HOST/fullchain.pem" ] || echo "  ⚠ noch ohne Zertifikat – DNS: $NC_HOST A $(public_ip 2>/dev/null || echo '<Server-IP>'), dann: ghostnode nextcloud install"
    return 0
}
nc_logs() {
    nc_installed || die "Nicht eingerichtet."
    nc_load
    journalctl -u "$NC_UNIT" -u "$NC_UNIT-cron" -n 20 --no-pager 2>/dev/null || true
    nc_dc logs --no-color --tail 60 app 2>&1 | sed -E "s/(pass(wor[dt])?|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig; s/gns_[0-9a-f]{6,}/gns_•••/g" || true
    [ -f "$NC_LOG" ] && { echo "── $NC_LOG"; tail -n 30 "$NC_LOG" | sed -E "s/(pass(wor[dt])?|secret)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig; s/gns_[0-9a-f]{6,}/gns_•••/g"; }
    return 0
}
nc_occ_cmd() {   # ghostnode nextcloud occ … – direkt im laufenden Container (als www-data)
    nc_installed || die "Nicht eingerichtet."
    nc_load
    local t=(-T); [ -t 0 ] && [ -t 1 ] && t=()
    nc_dc exec "${t[@]}" -u www-data app php occ "$@"
}
cmd_nextcloud() {   # ghostnode nextcloud [status|install|update|remove [--daten-loeschen]|logs|occ …|sso [an|aus|status]|speicher [an|aus|status]]
    local pos=() a i=0 sub=''
    for a in "${ARGS[@]}"; do
        if [ -z "$sub" ] && [[ "$a" != -* ]]; then sub=$a; i=$((i + 1)); continue; fi
        [[ "$sub" =~ ^(occ|werkzeug|tool)$ ]] && break   # Rest geht unverändert an occ bzw. an die geprüften Werkzeuge
        case "$a" in --daten-loeschen) NC_WIPE=1 ;; --domain=*) NC_WANT_HOST=${a#--domain=}; [[ "$sub" =~ ^(office|collabora)$ ]] && NC_WANT_OFFICE=${a#--domain=} ;; --minuten=*) NC_STORE_MIN=${a#--minuten=} ;; -*) ;; *) pos+=("$a") ;; esac
        i=$((i + 1))
    done
    case "${sub:-status}" in
        status) nc_status ;;
        install|an) nc_install ;;
        update) nc_installed || die "Nicht eingerichtet – zuerst: ghostnode nextcloud install"; nc_install ;;
        remove|entfernen) nc_remove ;;
        logs|log) nc_logs ;;
        occ) nc_occ_cmd "${ARGS[@]:$i}" ;;
        werkzeug|tool) nc_tool_cmd "${ARGS[@]:$i}" ;;
        sso|anmeldung) nc_sso_cmd "${pos[0]:-status}" ;;
        speicher|storage) nc_speicher_cmd "${pos[0]:-status}" ;;
        hauptspeicher|datenordner) NC_HB_POS2=${pos[1]:-} nc_hb_cmd "${pos[0]:-status}" ;;
        push) nc_push_cmd "${pos[0]:-status}" ;;
        aufbewahrung|retention) nc_ret_cmd "${pos[0]:-status}" ;;
        office|collabora) nc_office_cmd "${pos[0]:-status}" "${pos[1]:-}" ;;
        appstore|apps) nc_appstore_cmd "${pos[0]:-status}" ;;
        sync|abgleich) nc_installed || die "Nicht eingerichtet."; nc_sync "${pos[0]:-jetzt}" || exit 1 ;;
        *) die "Aufruf: ghostnode nextcloud [status|install [--domain=cloud.D]|update|remove [--daten-loeschen]|logs|occ BEFEHL …|sso [an|aus|status]|speicher [status|an --host=H --user=U [--port=23]|aus]|hauptspeicher [status|storagebox --host=H --user=U [--budget=10T] [--stdin]|budget 10T|ganz|grenze an|aus|lokal|alte-kopie-loeschen]|sync [jetzt|alle|status]|push [an|aus|status]|aufbewahrung [status|einrichten|aus]|appstore [an [--minuten=N]|aus|status]|werkzeug NAME …|office [an [--domain=docs.D]|aus|ersatz|umziehen [zurueck]|auto an|aus|status|pruefen]]" ;;
    esac
}
# <<< gn-nextcloud
