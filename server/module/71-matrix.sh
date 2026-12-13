# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-matrix: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# 💬 GhostChat (optional – „ghostnode matrix install“): eigener Matrix-Homeserver für Gruppenchats. Homeserver Synapse (element-hq, AGPL-3.0-only)
# im offiziellen Abbild, fest mit Tag UND Digest; Web-Client Element Web (AGPL-3.0-only / GPL-3.0-only) als fester Release mit SHA-256.
# Stand 2026-12-13: Synapse v1.166.0 (24.11.2026; v1.167.0 vom 08.12. ist jünger als zwei Wochen und bringt keine Sicherheitskorrektur),
# Element Web v1.12.36 (24.11.2026, Signatur mit dem Element-Release-Schlüssel 712BFBEE92DCA45252DB17D7C7BE97EFA179B100 geprüft).
# Neuer Stand: Synapse-Tag aus „git ls-remote --tags https://github.com/element-hq/synapse“ (ohne rc), CHANGES.md + docs/upgrade.md lesen,
# Digest des Multi-Arch-Index: Token https://auth.docker.io/token?service=registry.docker.io&scope=repository:matrixdotorg/synapse:pull, dann
# HEAD https://registry-1.docker.io/v2/matrixdotorg/synapse/manifests/<tag> (Accept: application/vnd.oci.image.index.v1+json) → docker-content-digest.
# Element: element-<tag>.tar.gz + .asc von den GitHub-Releases, Signatur gegen https://packages.element.io/element-release-key.asc prüfen,
# sha256sum eintragen. Dann „ghostnode matrix update“ (Backup → neuer Stand). „ghostnode update“ wechselt den Stand NIE von selbst.
MX_VERSION=v1.166.0
MX_IMAGE=docker.io/matrixdotorg/synapse:v1.166.0@sha256:2cdc84f1de4687af89e4b7b1fe7b5f93e0ee7913243b63f79b05319cb6a8f525
MX_PG_IMAGE=docker.io/library/postgres:17.12-alpine@sha256:f9cf3e1f0066f0eb0c48707d864f0ac5941e9ff454a072077d97a4d278d07d73   # PostgreSQL-Lizenz (gleiches Abbild wie Mastodon)
MX_ELEMENT_VERSION=v1.12.36
MX_ELEMENT_SHA256=505a513b5d7957ddec9d6a443b683ec0bf2cf550b9297f4efffb32bde770be48

# >>> gn-matrix (💬 GhostChat: Synapse auf matrix.<domain>, Element Web auf chat.<domain> – Tests lösen diesen Block heraus: tools/tests/matrix_root_test.sh)
# Eigene Umsetzung nach der offiziellen Doku (nur gelesen, nichts übernommen): Synapse v1.166.0 docs/usage/configuration/config_documentation.md
# (listeners, database, oidc_providers, password_config, federation_domain_whitelist, trusted_key_servers, registration_shared_secret_path),
# docs/admin_api/ (users v2: locked/admin, auth_providers/<idp>/users/<sub>, rooms, register mit HMAC), docs/reverse_proxy.md, docs/delegate.md;
# Quelltext synapse/config/oidc.py (idp_id bekommt „oidc-“ vorn), synapse/handlers/sso.py (Kennung = OIDC-„sub“ in user_external_ids, freier
# Name wird mit Zahl ergänzt); Element Web v1.12.36 docs/config.md + docs/install.md; Matrix-Spezifikation (Server Discovery, .well-known).
#   Adressen    Homeserver matrix.<domain> (--domain=), Web-Client chat.<domain> (--web=) – beide nur beim ersten Einrichten wählbar;
#               Konten heißen @name:<domain> (server_name = Hauptdomain, fest für immer) – /.well-known/matrix/* liefert die Webseite (matrixwk.php)
#   Betrieb     Docker Compose (offizielle, unveränderte Abbilder), Projekt ghostnode-matrix, Dienst ghostnode-matrix.service, Port 127.0.0.1:18130;
#               PostgreSQL im eigenen Container (eigene Datenbank „synapse“, eigener Benutzer, nur im internen Netz)
#   Anmeldung   nur „Mit GhostNode anmelden“ (OIDC der Webseite, App „matrix“, Recht chat.access); eigene Registrierung und Passwörter aus.
#               Abgleich alle 5 min: Konten ohne Recht → in Synapse gesperrt („locked“, Sitzungen wirkungslos), mit Recht wieder frei (nur selbst
#               gesperrte); Superuser der Webseite → Synapse-Admin (nur über die OIDC-Zuordnung, entzogen wird nur selbst vergebenes)
#   System      lokales Admin-Konto „gnsystem“ (über das gemeinsame Geheimnis angelegt, Passwort zufällig und verworfen) – nur sein Token
#               (in $MX_ENV) spricht die Admin-Schnittstelle an; /_synapse/admin ist von außen nie erreichbar
#   Föderation  Standard AUS (federation_domain_whitelist: [] + kein Federation-Listener + nginx 404). --foederation=an [--erlaubt=a.org,b.org]
#               = Delegation über /.well-known/matrix/server auf matrix.<domain>:443 – Port 8448 bleibt zu; trusted_key_servers: [] (nie matrix.org)
#   Jugendfrei  keine 18+-Räume/-Flags; öffentliche Raumliste nur durch Admins (Synapse-Standard); Not-Aus der Webseite → nginx 503 (1 min)
#   Backup      Hook in /etc/ghostnode/backup.d: pg_dump + Signaturschlüssel/homeserver.yaml/Medien + Einstellungen (verschlüsselt ghostnode-backup)
#   Geheimnisse nie in argv, nie im Protokoll, nie im Stand für die Webseite; nur $MX_ENV (0640 root), $MX_DB_ENV (0600) und homeserver.yaml (0600, UID 991)
MX_REPO=${MX_REPO:-docker.io/matrixdotorg/synapse}
MX_ELEMENT_URL=${MX_ELEMENT_URL:-https://github.com/element-hq/element-web/releases/download}
MX_CONF=${MX_CONF:-$CONF_DIR/matrix.conf}
MX_ENV=${MX_ENV:-$CONF_DIR/matrix.env}
MX_DB_ENV=${MX_DB_ENV:-$CONF_DIR/matrix-db.env}
MX_STATE=${MX_STATE:-/var/lib/ghostnode/matrix.json}
MX_SAFETY=${MX_SAFETY:-/var/lib/ghostnode/safety.json}
MX_LOG=${MX_LOG:-/var/log/ghostnode-matrix.log}
MX_COMPOSE_DIR=${MX_COMPOSE_DIR:-/opt/ghostnode/matrix}
MX_DATA=${MX_DATA:-/var/lib/ghostnode-matrix}
MX_HOME=${MX_HOME:-$MX_DATA/gn}                       # Marken + Abgleich-Stand (0700 root)
MX_WEB_ROOT=${MX_WEB_ROOT:-/var/www/ghostnode-chat}   # Element Web (statisch, root:root, nur lesbar)
MX_UNIT_DIR=${MX_UNIT_DIR:-/etc/systemd/system}
MX_NGINX_DIR=${MX_NGINX_DIR:-/etc/nginx}
MX_LE_LIVE=${MX_LE_LIVE:-/etc/letsencrypt/live}
MX_BACKUPS=${MX_BACKUPS:-/var/backups/ghostnode}
MX_BACKUP_BIN=${MX_BACKUP_BIN:-/usr/local/sbin/ghostnode-backup}
MX_LOCK=${MX_LOCK:-/run/ghostnode-matrix.lock}
MX_TOOL=${MX_TOOL:-tools/matrix-oidc.php}
MX_PORT=${MX_PORT:-18130}
MX_UNIT=ghostnode-matrix
MX_PROJECT=ghostnode-matrix
MX_SITE=ghostnode-matrix.conf
MX_PG_DIR=postgres17
MX_DB_NAME=synapse
MX_DB_USER=synapse
MX_UID=991                                            # Benutzer im Synapse-Abbild (UID/GID 991)
MX_IDP=ghostnode                                      # idp_id → auth_provider „oidc-ghostnode“ (nie ändern: Konten hängen daran)
MX_BOT=gnsystem
MX_SYNC_MAX=${MX_SYNC_MAX:-25}                        # mehr Sperren ohne Recht auf einmal → nichts tun (Schutz bei falscher Antwort der Webseite)
MX_CONF_VARS=(MX_HOST MX_WEB_HOST MX_SERVER_NAME MX_INSTALLED MX_IMAGE_RUN MX_ELEMENT_RUN MX_FED MX_FED_ALLOW MX_SSO MX_UPLOAD_MB MX_BOT_ID)
MX_ENV_VARS=(MX_DB_PASS MX_MACAROON MX_FORM MX_OIDC_CLIENT_ID MX_OIDC_SECRET MX_ADMIN_TOKEN)

mx_installed() { [ -f "$MX_CONF" ]; }
mx_dom_ok() { [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ]; }
mx_host_ok() { mx_dom_ok "${1:-}" && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]; }   # eigene Subdomain, nie die Hauptdomain
mx_img_ok() { [[ "${1:-}" =~ ^[a-z0-9.-]+(/[a-z0-9._-]+)+:v[0-9]{1,2}\.[0-9]{1,4}\.[0-9]{1,3}@sha256:[0-9a-f]{64}$ ]]; }
mx_allow_ok() {   # Komma-Liste von Domains (höchstens 50), leer = ok
    local d n=0; [ -z "${1:-}" ] && return 0
    [ "${#1}" -le 4000 ] || return 1
    IFS=, read -ra _mx_a <<<"$1"
    for d in "${_mx_a[@]}"; do mx_dom_ok "$d" || return 1; n=$((n + 1)); done
    [ "$n" -le 50 ]
}
mx_load() {
    # shellcheck source=/dev/null
    if [ -f "$MX_CONF" ] && conf_source_ok "$MX_CONF"; then . "$MX_CONF"; fi
    if [ ! -f "$MX_CONF" ]; then   # Adressen nur beim ersten Einrichten
        [ -n "${MX_WANT_HOST:-}" ] && MX_HOST=$MX_WANT_HOST
        [ -n "${MX_WANT_WEB:-}" ] && MX_WEB_HOST=$MX_WANT_WEB
    fi
    MX_HOST=${MX_HOST:-matrix.${DOMAIN:-example.org}}; MX_WEB_HOST=${MX_WEB_HOST:-chat.${DOMAIN:-example.org}}
    MX_SERVER_NAME=${MX_SERVER_NAME:-${DOMAIN:-example.org}}   # fest ab dem ersten Einrichten (Matrix-IDs @name:<server_name>)
    [ "${MX_FED:-0}" = 1 ] || MX_FED=0                         # Föderation: Standard AUS
    mx_allow_ok "${MX_FED_ALLOW:-}" || MX_FED_ALLOW=""
    [[ "${MX_UPLOAD_MB:-}" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$MX_UPLOAD_MB" -le 200 ] || MX_UPLOAD_MB=50
    [ "${MX_SSO:-0}" = 1 ] || MX_SSO=0
    mx_img_ok "${MX_IMAGE_RUN:-}" || MX_IMAGE_RUN=""
    [[ "${MX_ELEMENT_RUN:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || MX_ELEMENT_RUN=""
    [[ "${MX_BOT_ID:-}" =~ ^@[a-z0-9._=-]{1,64}:[a-z0-9.-]{1,200}$ ]] || MX_BOT_ID=""
    mx_log_init
    return 0
}
mx_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MX_CONF" "${MX_CONF_VARS[@]}"; chmod 640 "$MX_CONF"; }
mx_log() { ( umask 077; "$@" >>"$MX_LOG" 2>&1 ); }   # Ausgaben nur ins Protokoll (0600)
mx_log_init() { [ -e "$MX_LOG" ] || ( umask 077; : >> "$MX_LOG" ) 2>/dev/null; chmod 600 "$MX_LOG" 2>/dev/null || true; }   # auch „2>>$MX_LOG“ anderer Befehle schreibt nie in eine lesbare Datei
mx_dc() { docker compose -p "$MX_PROJECT" -f "$MX_COMPOSE_DIR/docker-compose.yml" "$@"; }
mx_hex() { od -An -tx1 -N"$1" /dev/urandom | tr -d ' \n'; }

# ---- Geheimnisse ($MX_ENV, 0640 root:root): nur über diese Funktionen – Werte nie als Programm-Argument
mx_env_get() { [ -f "$MX_ENV" ] || return 0; sed -n "s/^$1='\\(.*\\)'\$/\\1/p" "$MX_ENV" | tail -n 1; }
mx_env_set() {   # mx_env_set SCHLÜSSEL=WERT … (Shell-Funktion – kein neuer Prozess, nichts in argv)
    # shellcheck disable=SC2034   # werden über "${MX_ENV_VARS[@]}" (save_kv) gelesen
    local MX_DB_PASS MX_MACAROON MX_FORM MX_OIDC_CLIENT_ID MX_OIDC_SECRET MX_ADMIN_TOKEN kv k
    for k in "${MX_ENV_VARS[@]}"; do printf -v "$k" '%s' "$(mx_env_get "$k")"; done
    for kv in "$@"; do k=${kv%%=*}; case " ${MX_ENV_VARS[*]} " in *" $k "*) printf -v "$k" '%s' "${kv#*=}" ;; *) die "Unbekannter Schlüssel $k" ;; esac; done
    install -d -m 0750 "$CONF_DIR"
    ( umask 027; save_kv "$MX_ENV" "${MX_ENV_VARS[@]}" ); chmod 640 "$MX_ENV"; chown root:root "$MX_ENV" 2>/dev/null || true
}
mx_env_ensure() {   # Datenbank-Passwort, Macaroon- und Formular-Schlüssel einmal erzeugen (nie überschrieben); Compose-Datei der Datenbank (0600)
    local k
    for k in MX_DB_PASS MX_MACAROON MX_FORM; do [[ "$(mx_env_get "$k")" =~ ^[0-9a-f]{64}$ ]] || mx_env_set "$k=$(mx_hex 32)"; done
    ( umask 077; printf '%s\n' "# erzeugt von ghostnode-root.sh – PostgreSQL für GhostChat (nur root, nie ins Git)" "POSTGRES_USER=$MX_DB_USER" "POSTGRES_DB=$MX_DB_NAME" \
        "POSTGRES_PASSWORD=$(mx_env_get MX_DB_PASS)" "POSTGRES_INITDB_ARGS=--encoding=UTF8 --lc-collate=C --lc-ctype=C" > "$MX_DB_ENV.tmp" )
    chmod 600 "$MX_DB_ENV.tmp"; chown root:root "$MX_DB_ENV.tmp" 2>/dev/null || true; mv -f "$MX_DB_ENV.tmp" "$MX_DB_ENV"
}

# ---- feste Werte prüfen (ohne gültigen Pin wird nichts installiert)
mx_pins_ok() {
    local bad=0
    [[ "${MX_VERSION:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,4}\.[0-9]{1,3}$ ]] || { echo "  ✖ MX_VERSION ungültig: ${MX_VERSION:-leer}" >&2; bad=1; }
    { mx_img_ok "${MX_IMAGE:-}" && [[ "$MX_IMAGE" == "$MX_REPO:$MX_VERSION@sha256:"* ]]; } || { echo "  ✖ MX_IMAGE nicht fest (offizielles Abbild $MX_REPO, Tag $MX_VERSION + Digest nötig)" >&2; bad=1; }
    [[ "${MX_PG_IMAGE:-}" =~ ^docker\.io/library/postgres:[0-9]{2}\.[0-9]{1,2}-alpine@sha256:[0-9a-f]{64}$ ]] || { echo "  ✖ MX_PG_IMAGE nicht fest (Tag + Digest nötig)" >&2; bad=1; }
    [[ "${MX_ELEMENT_VERSION:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ MX_ELEMENT_VERSION ungültig" >&2; bad=1; }
    [[ "${MX_ELEMENT_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || { echo "  ✖ MX_ELEMENT_SHA256 ungültig (64 Hex-Zeichen nötig)" >&2; bad=1; }
    [ "${MX_ELEMENT_URL:-}" = https://github.com/element-hq/element-web/releases/download ] || { echo "  ✖ MX_ELEMENT_URL ist nicht die offizielle Quelle" >&2; bad=1; }
    return $bad
}
mx_img() { echo "${MX_IMAGE_RUN:-$MX_IMAGE}"; }      # Abbild, das läuft (Wechsel nur mit „ghostnode matrix update“)
mx_run_version() { local i; i=$(mx_img); i=${i%@*}; echo "${i##*:}"; }
mx_element_ver() { echo "${MX_ELEMENT_RUN:-$MX_ELEMENT_VERSION}"; }

# ---- erzeugte Dateien (nur Text – geschrieben von mx_files)
mx_compose_yml() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat: Synapse $(mx_run_version) für @…:$MX_SERVER_NAME (nicht von Hand ändern; wird bei install/update neu geschrieben)
# Port nur an 127.0.0.1 – von außen geht es nur über nginx (HTTPS). Daten: $MX_DATA (bleibt bei update/remove).
name: $MX_PROJECT
services:
  db:
    image: $MX_PG_IMAGE
    restart: always
    shm_size: 256mb
    env_file: $MX_DB_ENV
    networks: [internal_network]
    healthcheck:
      test: ['CMD', 'pg_isready', '-U', '$MX_DB_USER', '-d', '$MX_DB_NAME']
    volumes:
      - $MX_DATA/$MX_PG_DIR:/var/lib/postgresql/data
  synapse:
    image: $(mx_img)
    restart: always
    environment:
      SYNAPSE_CONFIG_PATH: /data/homeserver.yaml
    networks: [external_network, internal_network]
    extra_hosts:
      - "${DOMAIN:-$MX_SERVER_NAME}:host-gateway"
    ports:
      - '127.0.0.1:$MX_PORT:8008'
    depends_on: [db]
    volumes:
      - $MX_DATA/synapse:/data
networks:
  external_network:
  internal_network:
    internal: true
EOF
}
mx_hs_yaml() {   # homeserver.yaml – enthält Geheimnisse (Datei 0600, Besitzer UID 991); Werte vorher geprüft (Hex/Hosts)
    local res='[client]' fed='' oidc='' sec
    if [ "${MX_FED:-0}" = 1 ]; then
        res='[client, federation]'
        if [ -n "${MX_FED_ALLOW:-}" ]; then fed=$'federation_domain_whitelist:\n'; local d; IFS=, read -ra _mx_a <<<"$MX_FED_ALLOW"; for d in "${_mx_a[@]}"; do fed+="  - \"$d\""$'\n'; done; fi
    else fed=$'federation_domain_whitelist: []\n'; fi
    sec=$(mx_env_get MX_OIDC_SECRET)
    if [ "${MX_SSO:-0}" = 1 ] && [[ "$(mx_env_get MX_OIDC_CLIENT_ID)" =~ ^gnc_[0-9a-f]{24}$ ]] && [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]]; then
        oidc=$(cat <<EOF
oidc_providers:
  - idp_id: $MX_IDP
    idp_name: "GhostNode"
    discover: true
    issuer: "https://${DOMAIN:-$MX_SERVER_NAME}"
    client_id: "$(mx_env_get MX_OIDC_CLIENT_ID)"
    client_secret: "$sec"
    client_auth_method: client_secret_basic
    pkce_method: always
    scopes: ["openid", "profile"]
    allow_existing_users: false
    enable_registration: true
    user_mapping_provider:
      config:
        subject_template: "{{ user.sub }}"
        localpart_template: "{{ user.preferred_username }}"
        display_name_template: "{{ user.name }}"
sso:
  client_whitelist: ["https://$MX_WEB_HOST/"]
  update_profile_information: true
EOF
)
    fi
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat (Synapse $(mx_run_version)). Nicht von Hand ändern (wird bei install/update neu geschrieben).
# Enthält Geheimnisse: nur UID $MX_UID (Synapse im Container), 0600. Nie weitergeben, nie ins Git.
server_name: "$MX_SERVER_NAME"
public_baseurl: "https://$MX_HOST/"
web_client_location: "https://$MX_WEB_HOST/"
serve_server_wellknown: false
pid_file: /data/homeserver.pid
listeners:
  - port: 8008
    tls: false
    type: http
    x_forwarded: true
    bind_addresses: ['0.0.0.0']
    resources:
      - names: $res
        compress: false
database:
  name: psycopg2
  args:
    user: "$MX_DB_USER"
    password: "$(mx_env_get MX_DB_PASS)"
    database: "$MX_DB_NAME"
    host: db
    port: 5432
    cp_min: 2
    cp_max: 10
media_store_path: /data/media_store
max_upload_size: ${MX_UPLOAD_MB}M
url_preview_enabled: false
enable_registration: false
registration_shared_secret_path: /data/registration.secret
password_config:
  enabled: false
enable_3pid_changes: false
enable_3pid_lookup: false
macaroon_secret_key: "$(mx_env_get MX_MACAROON)"
form_secret: "$(mx_env_get MX_FORM)"
signing_key_path: /data/signing.key
trusted_key_servers: []
suppress_key_server_warning: true
report_stats: false
${fed}allow_public_rooms_over_federation: false
allow_public_rooms_without_auth: false
require_auth_for_profile_requests: true
limit_profile_requests_to_users_who_share_rooms: true
encryption_enabled_by_default_for_room_type: invite
user_directory:
  enabled: true
  search_all_users: true
  prefer_local_users: true
redaction_retention_period: 7d
$oidc
EOF
}
mx_element_json() {   # config.json von Element Web – keine Geheimnisse; nichts von US-Clouds (keine Integrationen, Analyse, Karten, Jitsi/Element-Call von element.io)
    local base="https://${DOMAIN:-$MX_SERVER_NAME}"
    MX_J_HS="https://$MX_HOST" MX_J_SN="$MX_SERVER_NAME" MX_J_WEB="https://$MX_WEB_HOST" MX_J_BASE="$base" MX_J_FED="${MX_FED:-0}" python3 -I -c '
import json, os
e = os.environ
c = {"default_server_config": {"m.homeserver": {"base_url": e["MX_J_HS"], "server_name": e["MX_J_SN"]}},
     "disable_custom_urls": True, "disable_guests": True, "disable_3pid_login": True, "disable_login_language_selector": False,
     "brand": "GhostChat", "default_theme": "dark", "default_country_code": "DE", "default_device_display_name": "GhostChat (Web)",
     "permalink_prefix": e["MX_J_WEB"], "room_directory": {"servers": [e["MX_J_SN"]]}, "default_federate": e["MX_J_FED"] == "1",
     "sso_redirect_options": {"on_welcome_page": True, "on_login_page": True}, "logout_redirect_url": e["MX_J_BASE"] + "/",
     "help_url": e["MX_J_BASE"] + "/hilfe.php", "terms_and_conditions_links": [{"text": "Datenschutz", "url": e["MX_J_BASE"] + "/datenschutz.php"}, {"text": "Regeln", "url": e["MX_J_BASE"] + "/moderation.php"}],
     "integrations_ui_url": None, "integrations_rest_url": None, "integrations_widgets_urls": None,
     "element_call": {"disable": True}, "show_labs_settings": False, "mobile_guide_toast": False, "enable_presence_by_hs_url": {e["MX_J_HS"]: True},
     "setting_defaults": {"UIFeature.voip": False, "UIFeature.widgets": False, "UIFeature.locationSharing": False, "UIFeature.identityServer": False,
                          "UIFeature.thirdPartyId": False, "UIFeature.registration": False, "UIFeature.passwordReset": False, "UIFeature.deactivate": False,
                          "UIFeature.feedback": False, "UIFeature.shareSocial": False, "UIFeature.urlPreviews": False}}
print(json.dumps(c, indent=2, ensure_ascii=False))'
}
mx_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat (Docker Compose, Projekt $MX_PROJECT)
[Unit]
Description=GhostChat Matrix $MX_HOST (GhostNode)
After=docker.service network-online.target
Requires=docker.service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$MX_COMPOSE_DIR
ExecStart=/usr/bin/docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml up -d --remove-orphans
ExecStop=/usr/bin/docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml down
TimeoutStartSec=600
TimeoutStopSec=120

[Install]
WantedBy=multi-user.target
EOF
}
mx_timer_texts() {   # mx_timer_texts NAME INTERVALL → Dienst + Timer („ghostnode matrix NAME auto“)
    printf '%s\n' "# erzeugt von ghostnode-root.sh – GhostChat: $1" "[Unit]" "Description=GhostChat: $1 (GhostNode)" "" "[Service]" "Type=oneshot" \
        "ExecStart=${MX_GHOSTNODE_BIN:-/usr/local/bin/ghostnode} matrix $1 auto" "TimeoutStartSec=300" > "$MX_UNIT_DIR/ghostnode-matrix-$1.service"
    printf '%s\n' "# erzeugt von ghostnode-root.sh – GhostChat: $1" "[Unit]" "Description=GhostChat: $1 alle $2 (GhostNode)" "" "[Timer]" "OnBootSec=2min" \
        "OnUnitActiveSec=$2" "AccuracySec=15s" "" "[Install]" "WantedBy=timers.target" > "$MX_UNIT_DIR/ghostnode-matrix-$1.timer"
}
mx_notaus() { if [ -n "${MX_NOTAUS:-}" ]; then [ "$MX_NOTAUS" = 1 ]; else [ -f "$MX_HOME/panik-down" ]; fi; }
mx_nginx_sec() {   # Kopfzeilen (in jeder location mit add_header wiederholt – nginx erbt sie sonst nicht)
    echo "$1add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "$1add_header X-Content-Type-Options nosniff always;"
    echo "$1add_header Referrer-Policy no-referrer always;"
}
mx_nginx_text() {   # mx_nginx_text MIT_TLS(0|1) → nginx-Blöcke für matrix.<domain> und chat.<domain>
    local tls=${1:-0} cert=$MX_LE_LIVE/$MX_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – GhostChat $MX_HOST + $MX_WEB_HOST (nicht von Hand ändern; neu: ghostnode matrix install)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $MX_HOST $MX_WEB_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"GhostChat: HTTPS-Zertifikat fehlt noch (ghostnode matrix install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    local s
    for s in hs web; do
        echo "server {"
        echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
        echo "    server_name $([ "$s" = hs ] && echo "$MX_HOST" || echo "$MX_WEB_HOST");"
        echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
        echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
        mx_nginx_sec "    "
        echo "    access_log /var/log/nginx/ghostnode-matrix-$s.access.log;"; echo "    error_log /var/log/nginx/ghostnode-matrix-$s.error.log error;"
        echo "    charset utf-8;"
        if mx_notaus; then   # Not-Aus der Webseite: nichts erreicht Synapse (auch keine Föderation), Element zeigt die Wartung
            echo "    # GN-MATRIX-NOTAUS (ghostnode matrix wache) – aufgehoben, sobald der Not-Aus der Webseite aus ist"
            if [ "$s" = hs ]; then
                echo "    location / { default_type application/json; add_header Access-Control-Allow-Origin \"*\" always; add_header Retry-After 600 always; return 503 '{\"errcode\":\"M_UNKNOWN\",\"error\":\"GhostChat ist gerade in Wartung.\"}'; }"
            else echo "    location / { default_type text/plain; add_header Retry-After 600 always; return 503 \"GhostChat ist gerade in Wartung.\"; }"; fi
            echo "}"; continue
        fi
        if [ "$s" = hs ]; then
            echo "    client_max_body_size $((MX_UPLOAD_MB + 5))m;"
            echo "    location ^~ /_synapse/admin { return 404; }"   # Admin-Schnittstelle nur lokal (127.0.0.1:$MX_PORT)
            [ "${MX_FED:-0}" = 1 ] || echo "    location ~ ^/_matrix/(federation|key)/ { return 404; }"   # Föderation aus: kein fremder Server spricht mit uns
            # Identitätsserver: Synapse würde dafür fremde, vom Client genannte Server anfragen (3PID aus) – nie
            echo "    location ~ ^/_matrix/client/[^/]+/account/3pid/(bind|unbind)\$ { default_type application/json; return 403 '{\"errcode\":\"M_FORBIDDEN\",\"error\":\"Identitätsserver sind aus.\"}'; }"
            echo "    location ~ ^(/_matrix|/_synapse/client) {"
            echo "        proxy_pass http://127.0.0.1:$MX_PORT;"
            echo "        proxy_http_version 1.1;"
            echo "        proxy_set_header Host \$host;"
            echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
            echo "        proxy_set_header X-Forwarded-Proto https;"
            echo "        proxy_set_header Connection \"\";"
            echo "        proxy_read_timeout 600s;"
            echo "    }"
            echo "    location / { return 302 https://$MX_WEB_HOST/; }"
        else
            echo "    root $MX_WEB_ROOT/current;"; echo "    index index.html;"; echo "    client_max_body_size 1k;"
            echo "    add_header X-Frame-Options SAMEORIGIN always;"; echo "    add_header Content-Security-Policy \"frame-ancestors 'self'\" always;"
            echo "    location / { limit_except GET HEAD { deny all; } try_files \$uri \$uri/ =404; }"
            echo "    location ~ ^/(config[^/]*\\.json|index\\.html|version|i18n/.*)\$ { expires -1; add_header Cache-Control no-cache always; add_header X-Frame-Options SAMEORIGIN always;"
            echo "        add_header Content-Security-Policy \"frame-ancestors 'self'\" always;"; mx_nginx_sec "        "; echo "        try_files \$uri =404; }"
            echo "    location ~ /\\. { deny all; }"
        fi
        echo "}"
    done
}
mx_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): GhostChat (Datenbank, Signaturschlüssel + homeserver.yaml + Medien, Einstellungen)
if [ -f $MX_CONF ] && [ -f $MX_COMPOSE_DIR/docker-compose.yml ]; then
    { docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml exec -T db pg_dump -U $MX_DB_USER -Fc $MX_DB_NAME > "\$W/matrix-datenbank.dump" \\
      && [ -s "\$W/matrix-datenbank.dump" ] \\
      && tar -czf "\$W/matrix-daten.tar.gz" -C $MX_DATA --exclude=./synapse/media_store/remote_content --exclude=./synapse/media_store/remote_thumbnail --exclude=./synapse/media_store/url_cache --exclude=./synapse/media_store/url_cache_thumbnails ./synapse \\
      && tar -czf "\$W/matrix-einstellungen.tar.gz" -C $CONF_DIR $(basename "$MX_CONF") $(basename "$MX_ENV") $(basename "$MX_DB_ENV"); } \\
        || { echo "GhostChat-Backup fehlgeschlagen (läuft der Datenbank-Container? ghostnode matrix status)" >&2; MX_BACKUP_FEHLER=1; }
fi
EOF
}

# ---- kleines Python für die Admin-Schnittstelle (nur 127.0.0.1, ohne Proxy). Eingaben (auch Token/Geheimnis) NUR über stdin als JSON.
#   register  {base, secret, user}                → {"ok":true,"user_id":…,"token":…}  (gemeinsames Geheimnis, HMAC-SHA1 wie in der Admin-API-Doku)
#   token     {base, token}                       → {"ok":true,"user_id":…} wenn Token gültig UND Admin
#   zahlen    {base, token}                       → {"users":n,"locked":n,"rooms":n}
#   sync      {base, token, idp, allowed, blocked, mine, max, keep, want_admin, prev_admin}
#             → Zeilen GNLOCK={off,hard,on,ueber,mine} und GNSYNC={managed,granted,revoked,admins}
MX_PY='import hashlib, hmac, json, secrets, sys, urllib.error, urllib.parse, urllib.request
def http(base, method, path, token=None, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method)
    if token: req.add_header("Authorization", "Bearer " + token)
    if data is not None: req.add_header("Content-Type", "application/json")
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=30) as r: return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try: j = json.loads(e.read().decode() or "{}")
        except Exception: j = {}
        return e.code, j
q = lambda s: urllib.parse.quote(s, safe="")
def users(base, tok):
    out, frm = [], 0
    while True:
        st, j = http(base, "GET", "/_synapse/admin/v2/users?from=%d&limit=100&guests=false&deactivated=false&locked=true" % frm, tok)
        if st != 200: raise SystemExit("users %d" % st)
        out += j.get("users", [])
        if not j.get("next_token"): return out
        frm = int(j["next_token"])
cmd = sys.argv[1]; inp = json.load(sys.stdin); base = inp["base"]
if cmd == "register":
    st, j = http(base, "GET", "/_synapse/admin/v1/register")
    if st != 200: print(json.dumps({"ok": False, "status": st})); sys.exit(1)
    nonce, user, pw = j["nonce"], inp["user"], secrets.token_hex(32)
    mac = hmac.new(inp["secret"].encode(), digestmod=hashlib.sha1)
    for part in (nonce.encode(), b"\x00", user.encode(), b"\x00", pw.encode(), b"\x00", b"admin"): mac.update(part)
    st, j = http(base, "POST", "/_synapse/admin/v1/register", body={"nonce": nonce, "username": user, "password": pw, "admin": True, "mac": mac.hexdigest(), "displayname": "GhostNode-System"})
    if st != 200 or "access_token" not in j: print(json.dumps({"ok": False, "status": st, "errcode": str(j.get("errcode", ""))[:40]})); sys.exit(1)
    print(json.dumps({"ok": True, "user_id": j["user_id"], "token": j["access_token"]}))
elif cmd == "token":
    st, j = http(base, "GET", "/_matrix/client/v3/account/whoami", inp["token"])
    if st != 200: print(json.dumps({"ok": False})); sys.exit(1)
    st2, _ = http(base, "GET", "/_synapse/admin/v2/users/" + q(j["user_id"]), inp["token"])
    print(json.dumps({"ok": st2 == 200, "user_id": j["user_id"]})); sys.exit(0 if st2 == 200 else 1)
elif cmd == "zahlen":
    us = users(base, inp["token"])
    st, j = http(base, "GET", "/_synapse/admin/v1/rooms?limit=1", inp["token"])
    print(json.dumps({"users": len(us), "locked": sum(1 for u in us if u.get("locked")), "rooms": int(j.get("total_rooms", -1)) if st == 200 else -1}))
elif cmd == "sync":
    tok, idp, keep = inp["token"], inp["idp"], inp["keep"]
    allowed, blocked = set(inp["allowed"]), set(inp["blocked"]); mine = set(inp["mine"])
    hard, soft, on, by_sub, info = [], [], [], {}, {}
    for u in users(base, tok):
        uid = u["name"]
        if uid == keep: continue
        st, d = http(base, "GET", "/_synapse/admin/v2/users/" + q(uid), tok)
        if st != 200: continue
        ext = [e["external_id"] for e in d.get("external_ids", []) if e.get("auth_provider") == idp]
        if not ext: continue
        sub = str(ext[0]); by_sub[sub] = uid; info[uid] = d
        ok = sub in allowed and sub not in blocked
        if not ok and not d.get("locked"): (hard if sub in blocked else soft).append(uid)
        elif ok and d.get("locked") and uid in mine: on.append(uid)
    over = len(soft) if len(soft) > int(inp["max"]) else 0
    off = hard if over else hard + soft
    for uid in off:
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"locked": True})
        if st == 200: mine.add(uid); info[uid]["locked"] = True
    for uid in on:
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"locked": False})
        if st == 200: mine.discard(uid); info[uid]["locked"] = False
    print("GNLOCK=" + json.dumps({"off": len(off), "hard": len(hard), "on": len(on), "ueber": over, "mine": sorted(mine)}))
    prev = [str(x) for x in inp["prev_admin"]]; managed, granted, revoked, admins = [], [], [], []
    for sub in inp["want_admin"]:
        uid = by_sub.get(str(sub))
        if not uid or info[uid].get("locked"): continue
        if info[uid].get("admin"):
            if uid in prev: managed.append(uid)
            admins.append(str(sub)); continue
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"admin": True})
        if st == 200: managed.append(uid); granted.append(str(sub)); admins.append(str(sub))
    rev = {v: k for k, v in by_sub.items()}
    for uid in prev:
        if uid in managed or uid == keep: continue
        st, d = http(base, "GET", "/_synapse/admin/v2/users/" + q(uid), tok)
        if st != 200 or not d.get("admin"): continue
        st, _ = http(base, "PUT", "/_synapse/admin/v2/users/" + q(uid), tok, {"admin": False})
        if st == 200: revoked.append(rev.get(uid, ""))
        else: managed.append(uid)
    print("GNSYNC=" + json.dumps({"managed": managed, "granted": granted, "revoked": revoked, "admins": admins}))
else: sys.exit(2)'
mx_py() { python3 -I -c "$MX_PY" "$@"; }   # mx_py BEFEHL < JSON (Token/Geheimnis nur auf stdin)
mx_base() { echo "${MX_API_BASE:-http://127.0.0.1:$MX_PORT}"; }
mx_tok_json() { MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) python3 -I -c 'import json,os; print(json.dumps({"base": os.environ["MX_J_B"], "token": os.environ["MX_J_T"]}))'; }   # Umgebung eines Kindprozesses von root – nie argv
mx_healthy() { local i; for i in $(seq 1 "${MX_WAIT:-90}"); do [ "$(curl --noproxy '*' -s -m 5 "$(mx_base)/health" 2>/dev/null)" = OK ] && return 0; [ "$i" -lt "${MX_WAIT:-90}" ] && sleep 2; done; return 1; }

# ---- Einrichten: Bausteine
mx_args() {   # --domain=matrix.D, --web=chat.D, --foederation=an|aus, --erlaubt=a.org,b.org, --upload-mb=1…200
    local a
    for a in "${ARGS[@]}"; do case "$a" in
        --domain=*) MX_WANT_HOST=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z'); mx_host_ok "$MX_WANT_HOST" || die "--domain=matrix.${DOMAIN:-example.org} (eigene Subdomain, nicht die Hauptdomain)" ;;
        --web=*) MX_WANT_WEB=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z'); mx_host_ok "$MX_WANT_WEB" || die "--web=chat.${DOMAIN:-example.org} (eigene Subdomain, nicht die Hauptdomain)" ;;
        --foederation=*|--föderation=*) case "${a#*=}" in an) MX_ARG_FED=1 ;; aus) MX_ARG_FED=0 ;; *) die "--foederation=an|aus" ;; esac ;;
        --erlaubt=*) MX_ARG_ALLOW=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z' | tr -d ' '); [ "$MX_ARG_ALLOW" = - ] && MX_ARG_ALLOW=""
            mx_allow_ok "$MX_ARG_ALLOW" || die "--erlaubt=a.org,b.org (höchstens 50 Domains, „-“ = Liste leeren)"; MX_ARG_ALLOW_SET=1 ;;
        --upload-mb=*) MX_ARG_UP=${a#*=}; [[ "$MX_ARG_UP" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$MX_ARG_UP" -le 200 ] || die "--upload-mb=1…200" ;;
        --yes|-y|--daten-loeschen|auto|install|update|status|remove|entfernen|backup|sichern|sync|abgleich|wache|logs|log|pflege) ;;
        *) die "Unbekannte Angabe „$(printf '%s' "$a" | tr -cd '[:alnum:]=._-' | cut -c1-40)“ – Hilfe: ghostnode help" ;;
    esac; done
    return 0
}
mx_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: ghostnode install"
    mx_pins_ok || die "GhostChat-Stand nicht fest eingetragen (siehe oben) – nichts installiert."
    mx_host_ok "$MX_HOST" || die "Ungültige Adresse „$MX_HOST“ (Subdomain wie matrix.${DOMAIN:-example.org})."
    mx_host_ok "$MX_WEB_HOST" || die "Ungültige Adresse „$MX_WEB_HOST“ (Subdomain wie chat.${DOMAIN:-example.org})."
    [ "$MX_HOST" != "$MX_WEB_HOST" ] || die "Homeserver und Web-Client brauchen zwei verschiedene Adressen (matrix.… und chat.…)."
    mx_dom_ok "$MX_SERVER_NAME" || die "Ungültiger Servername „$MX_SERVER_NAME“."
    if [ -n "${DOMAIN:-}" ] && [ "$MX_SERVER_NAME" != "$DOMAIN" ]; then warn "GhostChat-Konten heißen weiter @…:$MX_SERVER_NAME (fest seit dem ersten Einrichten) – die Hauptdomain ist jetzt $DOMAIN."; fi
    [ "${FRONT:-nginx}" = nginx ] || die "GhostChat braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Das offizielle Synapse-Abbild gibt es nur für amd64/arm64." ;; esac
    local mem; mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MX_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    [ "${mem:-0}" -ge 1900 ] || warn "Nur ${mem:-?} MB RAM – Synapse mit PostgreSQL braucht für eine kleine Gemeinschaft etwa 1–2 GB."
    if [ "${MX_FED:-0}" = 1 ] && [ -z "${MX_FED_ALLOW:-}" ]; then warn "Föderation an OHNE Erlaubt-Liste: Räume können mit jedem Matrix-Server geteilt werden (Daten verlassen den Server). Eingrenzen: --erlaubt=a.org,b.org"; fi
    return 0
}
mx_docker() {   # Docker CE + Compose wie bei Mastodon/Panel (gleiche Paketquelle)
    if declare -F mstdn_docker >/dev/null; then mstdn_docker; return; fi
    command -v docker >/dev/null && docker compose version >/dev/null 2>&1 || die "Docker mit Compose fehlt (Modul gn-mastodon/gn-pelican nicht geladen)."
}
mx_files() {   # Compose, homeserver.yaml (0600, UID 991), Datenordner
    install -d -m 0750 "$MX_COMPOSE_DIR" "$MX_DATA"
    install -d -m 0700 "$MX_DATA/$MX_PG_DIR" "$MX_HOME"
    install -d -m 0750 -o "$MX_UID" -g "$MX_UID" "$MX_DATA/synapse"
    local tmp; tmp=$(mktemp "$MX_COMPOSE_DIR/.compose.XXXXXX")
    mx_compose_yml > "$tmp"; chmod 640 "$tmp"; mv -f "$tmp" "$MX_COMPOSE_DIR/docker-compose.yml"
    tmp=$(umask 077; mktemp "$MX_DATA/synapse/.homeserver.XXXXXX")
    mx_hs_yaml > "$tmp"; chmod 600 "$tmp"; chown "$MX_UID:$MX_UID" "$tmp" 2>/dev/null || true
    if cmp -s "$tmp" "$MX_DATA/synapse/homeserver.yaml"; then rm -f "$tmp"; MX_HS_CHANGED=0; else mv -f "$tmp" "$MX_DATA/synapse/homeserver.yaml"; MX_HS_CHANGED=1; fi
}
mx_element() {   # Element Web: fester Release, SHA-256 geprüft, entpackt nach $MX_WEB_ROOT/element-<v>, „current“ zeigt darauf; config.json immer neu
    local v=$1 dir=$MX_WEB_ROOT/element-$1 tmp out
    install -d -m 0755 "$MX_WEB_ROOT"
    if [ ! -f "$dir/index.html" ]; then
        tmp=$(mktemp -d); out=$tmp/element.tar.gz
        curl -fsSL --proto '=https' --tlsv1.2 --max-filesize 209715200 -m 600 -o "$out" "$MX_ELEMENT_URL/$v/element-$v.tar.gz" 2>>"$MX_LOG" \
            || { rm -rf "$tmp"; warn "Element Web $v ließ sich nicht laden (Netz?) – Web-Client bleibt, wie er ist."; return 1; }
        if [ "$(sha256sum "$out" | cut -d' ' -f1)" != "$MX_ELEMENT_SHA256" ]; then rm -rf "$tmp"; warn "Element Web $v: Prüfsumme stimmt NICHT – nicht installiert."; return 1; fi
        tar -tzf "$out" 2>/dev/null | grep -qvE "^element-$v(/|\$)" && { rm -rf "$tmp"; warn "Element Web $v: Archiv enthält fremde Pfade – nicht installiert."; return 1; }
        tar -xzf "$out" -C "$tmp" --no-same-owner --no-same-permissions 2>>"$MX_LOG" && [ -f "$tmp/element-$v/index.html" ] \
            || { rm -rf "$tmp"; warn "Element Web $v: Entpacken fehlgeschlagen."; return 1; }
        rm -rf "$dir"; mv "$tmp/element-$v" "$dir"; rm -rf "$tmp"
        chmod -R u=rwX,go=rX "$dir"; chown -R root:root "$dir" 2>/dev/null || true
        ok "Element Web $v (SHA-256 geprüft)"
    fi
    mx_element_json > "$dir/config.json.tmp" && chmod 644 "$dir/config.json.tmp" && mv -f "$dir/config.json.tmp" "$dir/config.json"
    ln -sfn "element-$v" "$MX_WEB_ROOT/current"
    local d; for d in "$MX_WEB_ROOT"/element-*; do [ -d "$d" ] && [ "$d" != "$dir" ] && rm -rf "$d"; done   # alte Stände weg (Release liegt jederzeit wieder bei Element)
    MX_ELEMENT_RUN=$v
    return 0
}
mx_nginx_write() {   # schreiben, prüfen, bei Fehler zurücknehmen → 0 ok, 1 Fehler (Grund in MX_NGINX_WHY); „leise“ = ohne ok-Zeile
    local f=$MX_NGINX_DIR/sites-available/$MX_SITE tls=0 bak=""
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] && [ -s "$MX_LE_LIVE/$MX_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 "$MX_NGINX_DIR/sites-available" "$MX_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    mx_nginx_text "$tls" > "$f"
    ln -sf "$f" "$MX_NGINX_DIR/sites-enabled/$MX_SITE"
    if ! MX_NGINX_WHY=$(nginx -t 2>&1); then
        MX_NGINX_WHY=$(printf '%s' "$MX_NGINX_WHY" | tail -n 2 | tr '\n' ' ' | cut -c1-200)
        if [ -n "$bak" ]; then mv -f "$bak" "$f"; else rm -f "$MX_NGINX_DIR/sites-enabled/$MX_SITE" "$f"; fi
        return 1
    fi
    rm -f "$bak"
    svc reload nginx 9>&- 2>/dev/null || svc restart nginx 9>&- 2>/dev/null || true
    [ "${1:-}" = leise ] || ok "nginx: $MX_HOST → 127.0.0.1:$MX_PORT, $MX_WEB_HOST → Element Web$([ "$tls" = 1 ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')"
    return 0
}
mx_mit_sperre() { ( flock -w "${MX_LOCK_WAIT:-120}" 9 || { warn "Sperre $MX_LOCK belegt – später erneut."; exit 1; }; "$@" ) 9>"$MX_LOCK"; }
mx_cert() {   # ein Zertifikat für matrix.<domain> + chat.<domain> (Webroot wie „certs“)
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $MX_HOST"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat. Erst: ghostnode certs, dann: ghostnode matrix install"; return 0; }
    local h; for h in "$MX_HOST" "$MX_WEB_HOST"; do
        dns_ok "$h" || { warn "$h zeigt (noch) nicht auf diesen Server ($(public_ip)) – DNS-Eintrag „${h%%.*}“ (A/AAAA) setzen, dann: ghostnode matrix install"; return 0; }
    done
    command -v certbot >/dev/null || install_quiet certbot || { warn "certbot fehlt."; return 0; }
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$MX_HOST" -d "$MX_HOST" -d "$MX_WEB_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $MX_HOST/$MX_WEB_HOST nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode matrix install"; return 0; }
    ok "Zertifikat für $MX_HOST + $MX_WEB_HOST (Verlängerung automatisch)"
}
mx_web() { ( cd /tmp && setsid -w runuser -u "$APP_USER" -- "$@" ) </dev/null 200>&- 9>&-; }   # Werkzeug der Webseite als Web-Benutzer
mx_sso() {   # OIDC-App „matrix“ auf der Webseite (Recht chat.access) → Zugang in $MX_ENV + homeserver.yaml; ohne Webseite/HTTPS bleibt es aus
    MX_SSO=0
    if ! want web; then warn "Webseite läuft nicht auf diesem Server – „Mit GhostNode anmelden“ bleibt aus (niemand kann sich anmelden)."; return 0; fi
    [ -f "$WEB_DIR/$MX_TOOL" ] || { warn "Webseite zu alt für GhostChat – zuerst: ghostnode update"; return 0; }
    [ -s "$MX_LE_LIVE/$MX_HOST/fullchain.pem" ] || { warn "„Mit GhostNode anmelden“ erst mit HTTPS für $MX_HOST."; return 0; }
    local rot=() out cid sec
    [ -n "$(mx_env_get MX_OIDC_SECRET)" ] || rot=(--rotate)
    out=$(mx_web php "$WEB_DIR/$MX_TOOL" ensure "--url=https://$MX_HOST" "--web=https://$MX_WEB_HOST" "--foederation=${MX_FED:-0}" "${rot[@]}" 2>>"$MX_LOG") || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung bleibt aus."; return 0; }
    cid=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
    sec=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] || { warn "OIDC-App: unerwartete Antwort der Webseite – Anmeldung bleibt aus."; return 0; }
    [ -z "$sec" ] || [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "OIDC-App: Geheimnis hat ein unerwartetes Format – Anmeldung bleibt aus."; return 0; }
    if [ -n "$sec" ]; then mx_env_set MX_OIDC_CLIENT_ID="$cid" MX_OIDC_SECRET="$sec"; else mx_env_set MX_OIDC_CLIENT_ID="$cid"; fi
    [[ "$(mx_env_get MX_OIDC_SECRET)" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "OIDC-Geheimnis fehlt oder ist ungültig – Anmeldung bleibt aus."; return 0; }
    MX_SSO=1
    ok "„Mit GhostNode anmelden“ (nur Konten mit Recht chat.access; gesperrte/gebannte nie)"
}
mx_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    mx_backup_hook_text > "$CONF_DIR/backup.d/matrix.sh"; chmod 640 "$CONF_DIR/backup.d/matrix.sh"
    if [ -f "$MX_BACKUP_BIN" ] && ! grep -q 'backup.d' "$MX_BACKUP_BIN"; then want cron && setup_cron; fi
    ok "tägliches Backup enthält GhostChat (Datenbank, Signaturschlüssel, Medien, Einstellungen)"
}
mx_units() {
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        mx_unit_text > "$MX_UNIT_DIR/$MX_UNIT.service"
        mx_timer_texts wache 1min; mx_timer_texts sync 5min
        systemctl daemon-reload; systemctl enable "$MX_UNIT" ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer >/dev/null 2>&1 || true
        systemctl start ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer >/dev/null 2>&1 || true
        if is_active "$MX_UNIT"; then
            mx_log mx_dc up -d --remove-orphans || die "GhostChat startet nicht – Protokoll: $MX_LOG"
            if [ "${MX_HS_CHANGED:-0}" = 1 ]; then mx_log mx_dc restart synapse || true; fi   # neue Einstellungen (Föderation, Anmeldung …) – Synapse liest sie nur beim Start
        else systemctl start "$MX_UNIT" || die "GhostChat startet nicht – journalctl -u $MX_UNIT; ghostnode matrix logs"; fi
    else
        mx_log mx_dc up -d --remove-orphans || die "GhostChat startet nicht – Protokoll: $MX_LOG"
    fi
    ok "Dienst $MX_UNIT (Docker Compose) + Not-Aus-Wache (1 min) + Zugangs-Abgleich (5 min)"
}
mx_bot() {   # System-Admin „gnsystem“: Token prüfen, sonst über das gemeinsame Geheimnis neu anlegen → Token nur in $MX_ENV
    local tok out sec f=$MX_DATA/synapse/registration.secret u
    tok=$(mx_env_get MX_ADMIN_TOKEN)
    if [ -n "$tok" ] && mx_tok_json | mx_py token >/dev/null 2>&1; then return 0; fi
    [ -L "$f" ] && { warn "GhostChat: $f ist ein Link – wird nicht gelesen (Datenordner prüfen)."; return 1; }   # Ordner gehört dem Container-Benutzer
    sec=$(head -c 512 "$f" 2>/dev/null | tr -d '\n' || true)
    [ -n "$sec" ] || { warn "GhostChat: gemeinsames Geheimnis ($f) fehlt – Admin-Abgleich aus. Synapse läuft? ghostnode matrix logs"; return 1; }
    for u in "$MX_BOT" "$MX_BOT-$(mx_hex 3)"; do   # Name vergeben (Token verloren)? → neuer System-Name
        out=$(MX_J_B=$(mx_base) MX_J_S=$sec MX_J_U=$u python3 -I -c 'import json,os; print(json.dumps({"base": os.environ["MX_J_B"], "secret": os.environ["MX_J_S"], "user": os.environ["MX_J_U"]}))' | mx_py register 2>>"$MX_LOG") || out=""
        case "$out" in *'"ok": true'*) break ;; esac
    done
    tok=$(printf '%s' "$out" | python3 -I -c 'import sys,json; d=json.load(sys.stdin); print(d["token"] if d.get("ok") else "")' 2>/dev/null) || tok=""
    [[ "$tok" =~ ^[A-Za-z0-9_.~+/=-]{20,300}$ ]] || { warn "GhostChat: System-Admin nicht angelegt (Protokoll: $MX_LOG)."; return 1; }
    mx_env_set MX_ADMIN_TOKEN="$tok"
    MX_BOT_ID=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["user_id"])' 2>/dev/null) || MX_BOT_ID=""
    mx_save
    ok "GhostChat: System-Admin ${MX_BOT_ID:-$MX_BOT} angelegt (Token nur in $MX_ENV)"
}

# ---- Not-Aus der Webseite → Wartung (jede Minute, Timer „wache“; eigene Sperre, nie die globale)
mx_panik_lesen() {   # → „1“/„0“ auf stdout, Rückgabe 1 = unbekannt (dann ändert die Wache nichts)
    local out
    if want web && [ -f "$WEB_DIR/$MX_TOOL" ]; then
        out=$(mx_web timeout 20 php "$WEB_DIR/$MX_TOOL" zustand 2>/dev/null) || out=""
        case "$out" in *'"panik":true'*) echo 1; return 0 ;; *'"panik":false'*) echo 0; return 0 ;; esac
    fi
    [ -f "$MX_SAFETY" ] || return 1   # Rückfall: Stand des Agents (höchstens 30 min alt)
    [ $(( $(date +%s) - $(stat -c %Y "$MX_SAFETY" 2>/dev/null || echo 0) )) -le 1800 ] || return 1
    out=$(python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); p=j.get("panik"); print(1 if p is True else 0 if p is False else "")' "$MX_SAFETY" 2>/dev/null) || return 1
    [ -n "$out" ] || return 1
    echo "$out"
}
mx_wache_apply() {   # mx_wache_apply 1|0 – idempotent; nie „die“
    local mark=$MX_HOME/panik-down
    if [ "$1" = 1 ]; then
        if [ ! -f "$mark" ] || ! grep -q 'GN-MATRIX-NOTAUS' "$MX_NGINX_DIR/sites-available/$MX_SITE" 2>/dev/null; then
            install -d -m 0700 "$MX_HOME"; date +%s > "$mark"
            if MX_NOTAUS=1 mx_nginx_write leise; then ok "Not-Aus der Webseite: GhostChat gesperrt (nginx 503 – auch keine Föderation)"; mx_state || true
            else warn "Not-Aus: nginx-503-Block nicht übernommen (nginx -t: $MX_NGINX_WHY) – nächster Versuch in 1 min."; return 1; fi
        fi
    elif [ -f "$mark" ]; then
        MX_NOTAUS=0 mx_nginx_write leise || { warn "Not-Aus vorbei, aber nginx-Block nicht zurück (nginx -t: $MX_NGINX_WHY) – bleibt gesperrt, nächster Versuch in 1 min."; return 1; }
        rm -f "$mark"; ok "Not-Aus vorbei: GhostChat wieder erreichbar"; mx_state || true
    fi
    return 0
}
mx_wache() {
    mx_installed || return 0
    mx_load
    local p; p=$(mx_panik_lesen) || { [ "${1:-}" = auto ] || warn "Not-Aus-Stand der Webseite nicht lesbar – GhostChat bleibt, wie es ist."; return 0; }
    MX_LOCK_WAIT=${MX_WACHE_WAIT:-50} mx_mit_sperre mx_wache_apply "$p" || true
    return 0
}

# ---- Zugang abgleichen (alle 5 min): ohne Recht chat.access → in Synapse gesperrt; Superuser → Admin
mx_liste() {   # → Zeile 1: erlaubte „sub“, Zeile 2: sofort gesperrte „sub“ (Komma-Listen); Rückgabe 1 = nicht lesbar/ungültig
    local out
    out=$(mx_web timeout 60 php "$WEB_DIR/$MX_TOOL" liste 2>/dev/null) || { warn "Abgleich: Liste der Webseite nicht lesbar – nichts geändert."; return 1; }
    printf '%s' "$out" | python3 -I -c 'import json,re,sys
j=json.load(sys.stdin)
assert j.get("v")==1 and j.get("ok") is True and isinstance(j.get("subs"),list) and isinstance(j.get("gesperrt"),list)
for k in ("subs","gesperrt"):
    assert all(isinstance(x,str) and re.fullmatch(r"[0-9]{1,12}",x) for x in j[k])
print(",".join(j["subs"])); print(",".join(j["gesperrt"]))' 2>/dev/null || { warn "Abgleich: Antwort der Webseite ungültig – nichts geändert."; return 1; }
}
mx_sync() {   # mx_sync [auto] → 0 ok/nichts zu tun, 1 Fehler (Zustand unverändert)
    mx_installed || return 0
    mx_load
    if ! { want web && [ -f "$WEB_DIR/$MX_TOOL" ]; }; then [ "${1:-}" = auto ] || warn "Abgleich: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || { [ "${1:-}" = auto ] || warn "Abgleich: kein System-Admin (ghostnode matrix install)."; return 0; }
    local lists allowed blocked su="" want="" prev mine st=$MX_HOME/sync.json out lock res
    lists=$(mx_liste) || return 1
    allowed=$(sed -n 1p <<<"$lists"); blocked=$(sed -n 2p <<<"$lists")
    if declare -F sso_subs sso_state_get sso_state_put sso_json sso_valid sso_result sso_web_ok >/dev/null && sso_web_ok; then
        su=$(sso_subs matrix) || { warn "GhostChat-Admin für Superuser: Webseite nicht erreichbar – nur Zugang abgeglichen."; su=""; }
    fi
    want=$(python3 -I -c 'import sys
s=lambda x: {v for v in x.split(",") if v}
print(",".join(sorted(s(sys.argv[1]) & s(sys.argv[2]) - s(sys.argv[3]), key=int)))' "$su" "$allowed" "$blocked") || return 1
    prev='[]'; declare -F sso_state_get >/dev/null && prev=$(sso_json "$(sso_state_get matrix '{"managed":[],"granted":[],"revoked":[],"admins":[]}')" managed)
    [[ "$prev" =~ ^\[(\"@[^\"]{1,255}\"(,\"@[^\"]{1,255}\")*)?\]$ ]] || prev='[]'
    mine=$(cat "$st" 2>/dev/null || echo '[]'); [[ "$mine" =~ ^\[(\"@[^\"]{1,255}\"(,\"@[^\"]{1,255}\")*)?\]$ ]] || mine='[]'
    install -d -m 0700 "$MX_HOME"
    out=$(MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_A=$allowed MX_J_X=$blocked MX_J_M=$mine MX_J_N=$MX_SYNC_MAX MX_J_K="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" \
        MX_J_W=$want MX_J_P=$prev python3 -I -c 'import json,os
e=os.environ; L=lambda k: [x for x in e[k].split(",") if x]
print(json.dumps({"base": e["MX_J_B"], "token": e["MX_J_T"], "idp": "oidc-'"$MX_IDP"'", "allowed": L("MX_J_A"), "blocked": L("MX_J_X"), "mine": json.loads(e["MX_J_M"]),
    "max": int(e["MX_J_N"]), "keep": e["MX_J_K"], "want_admin": L("MX_J_W"), "prev_admin": json.loads(e["MX_J_P"])}))' | mx_py sync 2>>"$MX_LOG") || true
    lock=$(sed -n 's/^GNLOCK=//p' <<<"$out" | tail -1); res=$(sed -n 's/^GNSYNC=//p' <<<"$out" | tail -1)
    [ -n "$lock" ] || { warn "Abgleich in GhostChat fehlgeschlagen (läuft Synapse? Protokoll: $MX_LOG)."; return 1; }
    printf '%s' "$lock" | python3 -I -c 'import json,sys; print(json.dumps(json.load(sys.stdin)["mine"], separators=(",", ":")))' > "$st.tmp" 2>/dev/null && { chmod 600 "$st.tmp"; mv -f "$st.tmp" "$st"; }
    printf '%s' "$lock" | python3 -I -c 'import json,sys,time; d=json.load(sys.stdin); print(json.dumps({"time": int(time.time()), "off": int(d["off"]), "hard": int(d["hard"]), "on": int(d["on"]), "ueber": int(d["ueber"])}))' > "$MX_HOME/sync-stand.json.tmp" 2>/dev/null \
        && { chmod 600 "$MX_HOME/sync-stand.json.tmp"; mv -f "$MX_HOME/sync-stand.json.tmp" "$MX_HOME/sync-stand.json"; }
    case "$lock" in *'"ueber": 0,'*|*'"ueber":0,'*) ;; *) warn "Abgleich: zu viele Konten ohne Recht auf einmal (mehr als $MX_SYNC_MAX) – NICHT gesperrt (gesperrte/gebannte schon). Webseite/Rollen prüfen." ;; esac
    if [ -n "$res" ] && declare -F sso_valid >/dev/null && sso_valid "$res"; then
        sso_state_put matrix "$res"
        { declare -F sso_web_ok >/dev/null && sso_web_ok && printf '%s' "$res" | sso_web_tool log --dienst=matrix >/dev/null 2>&1; } || true
        if [ "$(sso_json "$res" '#granted')$(sso_json "$res" '#revoked')" != 00 ] || [ "${MX_ADMIN_LAUT:-0}" = 1 ]; then
            ok "GhostChat-Admin für Superuser: $(sso_json "$res" '#admins') Admin(s) über GhostNode · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
        fi
    fi
    mx_state || true
    return 0
}
mx_admin_sync_now() { mx_installed || return 0; MX_ADMIN_LAUT=1 mx_sync; }   # aus „ghostnode sso admin-sync“ (auch nach „ghostnode superuser …“)

mx_state() {   # Stand für Admin → Server (ohne Geheimnisse; der Agent ergänzt Container/Timer)
    install -d -m 0750 -o root -g "${APP_USER:-root}" "$(dirname "$MX_STATE")" 2>/dev/null || true
    local z='{}' sy='{}'
    if [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ]; then z=$(mx_tok_json | mx_py zahlen 2>/dev/null) || z='{}'; fi
    sy=$(cat "$MX_HOME/sync-stand.json" 2>/dev/null) || sy='{}'
    MX_J_Z=$z MX_J_S=$sy python3 -I -c 'import json,os,sys,time
e=os.environ; a=sys.argv
def j(k):
    try: d=json.loads(e[k]); return d if isinstance(d, dict) else {}
    except Exception: return {}
z, s = j("MX_J_Z"), j("MX_J_S")
n = lambda d, k: d[k] if isinstance(d.get(k), int) and d[k] >= 0 else -1
print(json.dumps({"installed": True, "url": "https://" + a[1], "web_url": "https://" + a[2], "server_name": a[3], "version": a[4], "pinned": a[5],
    "element": a[6], "element_pinned": a[7], "sso": a[8] == "1", "federation": a[9] == "1", "federation_allow": [x for x in a[10].split(",") if x],
    "panik": a[11] == "1", "upload_mb": int(a[12]), "users": n(z, "users"), "users_locked": n(z, "locked"), "rooms": n(z, "rooms"),
    "sync_time": n(s, "time"), "sync_over": n(s, "ueber"), "updated": int(time.time())}))' "$MX_HOST" "$MX_WEB_HOST" "$MX_SERVER_NAME" "$(mx_run_version)" "$MX_VERSION" \
        "$(mx_element_ver)" "$MX_ELEMENT_VERSION" "${MX_SSO:-0}" "${MX_FED:-0}" "${MX_FED_ALLOW:-}" "$([ -f "$MX_HOME/panik-down" ] && echo 1 || echo 0)" "$MX_UPLOAD_MB" > "$MX_STATE.tmp" || { rm -f "$MX_STATE.tmp"; return 1; }
    chown root:"${APP_USER:-root}" "$MX_STATE.tmp" 2>/dev/null || true; chmod 640 "$MX_STATE.tmp"; mv -f "$MX_STATE.tmp" "$MX_STATE"
}

# ---- install / update / status / backup / remove
mx_install() {   # mx_install [neu|update|pflege] – „pflege“ (aus „ghostnode update“): nie den Synapse-/Element-Stand wechseln
    local mode=${1:-neu} fresh=0 brc switch=0
    [ "$mode" = pflege ] || mx_args   # „ghostnode update“: eigene Optionen nie als GhostChat-Angaben lesen
    mx_load
    [ -n "${MX_ARG_FED:-}" ] && MX_FED=$MX_ARG_FED
    [ -n "${MX_ARG_ALLOW_SET:-}" ] && MX_FED_ALLOW=$MX_ARG_ALLOW
    [ -n "${MX_ARG_UP:-}" ] && MX_UPLOAD_MB=$MX_ARG_UP
    if [ -n "${MX_FED_ALLOW:-}" ] && [ "${MX_FED:-0}" != 1 ]; then warn "--erlaubt gilt nur mit --foederation=an – Föderation bleibt aus."; fi
    mx_installed || fresh=1
    mx_preflight
    if [ "$fresh" = 1 ] || [ -z "${MX_IMAGE_RUN:-}" ]; then switch=1
    elif [ "$MX_IMAGE_RUN" != "$MX_IMAGE" ] || [ "$(mx_element_ver)" != "$MX_ELEMENT_VERSION" ]; then
        if [ "$mode" = update ]; then switch=1
        else warn "GhostChat: neuer fester Stand wartet (Synapse $MX_VERSION / Element $MX_ELEMENT_VERSION, läuft: $(mx_run_version) / $(mx_element_ver)) – einspielen mit: ghostnode matrix update"; fi
    fi
    step "💬 GhostChat (Synapse $([ "$switch" = 1 ] && echo "$MX_VERSION" || mx_run_version)) – $MX_WEB_HOST · $MX_HOST · Konten @name:$MX_SERVER_NAME"
    if [ "$switch" = 1 ] && [ "$fresh" = 0 ]; then   # nie ein Stand-Wechsel (Datenbank-Migration!) ohne geprüftes Backup
        if [ -x "$MX_BACKUP_BIN" ]; then
            brc=0; run_backup || brc=$?
            case $brc in 0|3) ok "Backup vor dem GhostChat-Update" ;; *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; die "Backup fehlgeschlagen (Code $brc) – GhostChat-Update abgebrochen (nichts verändert)." ;; esac
        else ( mx_backup_now ) || die "GhostChat-Backup fehlgeschlagen – Update abgebrochen (nichts verändert)."; fi
    fi
    mx_docker
    mx_env_ensure
    [ "$switch" = 1 ] && MX_IMAGE_RUN=$MX_IMAGE
    mx_save   # ab hier gilt GhostChat als eingerichtet (Wiederholung mit „ghostnode matrix install“ setzt fort)
    mx_mit_sperre mx_nginx_write leise || true
    mx_cert
    mx_mit_sperre mx_nginx_write || die "nginx-Konfiguration für $MX_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): ${MX_NGINX_WHY:-?}"
    mx_sso
    if [ "$switch" = 1 ] || [ ! -f "$MX_WEB_ROOT/current/index.html" ]; then mx_element "$MX_ELEMENT_VERSION" || [ -f "$MX_WEB_ROOT/current/index.html" ] || warn "Web-Client fehlt noch – erneut: ghostnode matrix install"
    else mx_element "$(mx_element_ver)" || true; fi
    mx_files
    mx_backup_hook
    mx_units
    if mx_healthy; then ok "Synapse antwortet ($(mx_base)/health)"
    else warn "Synapse antwortet (noch) nicht – ghostnode matrix logs"; fi
    MX_INSTALLED=$(mx_run_version); mx_save
    mx_bot || true
    mx_sync || true
    mx_state || true
    ok "GhostChat bereit: https://$MX_WEB_HOST · Homeserver https://$MX_HOST · Konten @name:$MX_SERVER_NAME · Föderation $([ "${MX_FED:-0}" = 1 ] && echo "an${MX_FED_ALLOW:+ (nur $MX_FED_ALLOW)}" || echo aus)"
    [ "${MX_SSO:-0}" = 1 ] || warn "Noch keine Anmeldung möglich – HTTPS + Webseite nötig, dann erneut: ghostnode matrix install"
    echo "  Zugang: Recht „chat.access“ in einer Rolle vergeben (Zentrale → Rollen); Firewall: nur 443 (Föderation läuft über 443, Port 8448 bleibt zu)."
}
mx_status() {
    if ! mx_installed; then echo "💬 GhostChat: nicht eingerichtet – ghostnode matrix install [--domain=matrix.${DOMAIN:-example.org}] [--web=chat.${DOMAIN:-example.org}]"; return 0; fi
    mx_load
    echo "💬 GhostChat  https://$MX_WEB_HOST  (Homeserver https://$MX_HOST, Konten @name:$MX_SERVER_NAME)"
    echo "  Stand:       Synapse $(mx_run_version) (fest: $MX_VERSION) · Element Web $(mx_element_ver) (fest: $MX_ELEMENT_VERSION)$([ "$(mx_img)" != "$MX_IMAGE" ] || [ "$(mx_element_ver)" != "$MX_ELEMENT_VERSION" ] && echo ' – einspielen: ghostnode matrix update')"
    echo "  Anmeldung:   $([ "${MX_SSO:-0}" = 1 ] && echo 'nur Mit GhostNode (Recht chat.access)' || echo 'aus (HTTPS/Webseite fehlt)')   Passwörter/Registrierung: aus   Upload bis ${MX_UPLOAD_MB} MB"
    echo "  Föderation:  $([ "${MX_FED:-0}" = 1 ] && echo "an${MX_FED_ALLOW:+ – nur: $MX_FED_ALLOW}" || echo 'aus (Standard)')"
    echo "  Not-Aus:     $([ -f "$MX_HOME/panik-down" ] && echo 'an – GhostChat gesperrt' || echo aus)"
    local u; for u in "$MX_UNIT" ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer; do printf '  %-32s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
    printf '  %-32s %s\n' "Synapse /health" "$(MX_WAIT=1 mx_healthy && echo OK || echo 'keine Antwort')"
    echo "  Backup:      täglich ($CONF_DIR/backup.d/matrix.sh) – jetzt: ghostnode matrix backup"
}
mx_rcpt_ok() {   # age-Empfänger nur, wenn Datei + Ordner root gehören und für niemand sonst schreibbar sind (wie ghostnode-backup)
    local f=${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} x
    [ -s "$f" ] && [ ! -L "$f" ] && command -v age >/dev/null || return 1
    for x in "$f" "$(dirname "$f")"; do [ "$(stat -c %u "$x" 2>/dev/null)" = 0 ] && (( ! (8#$(stat -c %a "$x") & 8#022) )) || return 1; done
    return 0
}
mx_backup_now() {   # eigenes GhostChat-Backup, geprüft (Hook ohne Fehler, Dump nicht leer, tar -t), mit den age-Empfängern verschlüsselt → MX_BACKUP_DATEI
    mx_installed || die "GhostChat ist hier nicht eingerichtet."
    mx_load
    [ -f "$CONF_DIR/backup.d/matrix.sh" ] && conf_source_ok "$CONF_DIR/backup.d/matrix.sh" || die "Backup-Hook $CONF_DIR/backup.d/matrix.sh fehlt – zuerst: ghostnode matrix install"
    install -d -m 0700 "$MX_BACKUPS"
    local w t out n=1; w=$(mktemp -d "$MX_BACKUPS/.matrix-XXXXXX"); t=$(date +%Y%m%d-%H%M%S); chmod 700 "$w"
    # shellcheck disable=SC2034   # W liest der Hook
    if ! ( W=$w; MX_BACKUP_FEHLER=0; # shellcheck source=/dev/null
           . "$CONF_DIR/backup.d/matrix.sh"; [ "$MX_BACKUP_FEHLER" = 0 ] ); then rm -rf "$w"; die "GhostChat-Backup fehlgeschlagen (Hook) – nichts gespeichert."; fi
    [ -s "$w/matrix-datenbank.dump" ] && tar -tzf "$w/matrix-daten.tar.gz" >/dev/null 2>&1 && tar -tzf "$w/matrix-einstellungen.tar.gz" >/dev/null 2>&1 \
        || { rm -rf "$w"; die "GhostChat-Backup unvollständig – nichts gespeichert."; }
    while [ -e "$MX_BACKUPS/matrix-$t.tar.age" ] || [ -e "$MX_BACKUPS/matrix-$t.tar" ]; do t=${t%%_*}_$n; n=$((n + 1)); done
    if mx_rcpt_ok; then
        out=$MX_BACKUPS/matrix-$t.tar.age
        ( umask 077; tar -cf - -C "$w" . | age -R "${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt}" -o "$out.tmp" ) && [ -s "$out.tmp" ] && mv -f "$out.tmp" "$out" \
            || { rm -rf "$w" "$out.tmp"; die "GhostChat-Backup: Verschlüsseln fehlgeschlagen – nichts gespeichert."; }
    else
        warn "GhostChat-Backup unverschlüsselt – öffentlichen age-Schlüssel in ${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} eintragen (server/SECURITY.md)."
        out=$MX_BACKUPS/matrix-$t.tar
        ( umask 077; tar -cf "$out.tmp" -C "$w" . ) && mv -f "$out.tmp" "$out" || { rm -rf "$w" "$out.tmp"; die "GhostChat-Backup: Archiv nicht geschrieben."; }
    fi
    chmod 600 "$out"; rm -rf "$w"
    MX_BACKUP_DATEI=$out
    ok "GhostChat-Backup geprüft und gespeichert: $out (Datenbank + Signaturschlüssel + Medien + Einstellungen$([[ "$out" == *.age ]] && echo ', verschlüsselt'))"
}
mx_remove() {   # Dienst, Container, nginx, Timer, Hook, OIDC-App weg – Daten + Schlüssel bleiben (außer --daten-loeschen nach geprüftem Backup)
    mx_installed || { ok "GhostChat ist nicht eingerichtet."; return 0; }
    mx_load
    local wipe=0 a ans u; for a in "${ARGS[@]}"; do [ "$a" = --daten-loeschen ] && wipe=1; done
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        read -r -p "  GhostChat abschalten$([ "$wipe" = 1 ] && echo ' UND alle Chats + Datenbank + Signaturschlüssel löschen')? Tippe ENTFERNEN: " ans; [ "$ans" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "💬 GhostChat entfernen"
    if [ "$wipe" = 1 ]; then ( mx_backup_now ) || die "GhostChat-Backup fehlgeschlagen – NICHTS entfernt, Daten bleiben."
    elif [ -x "$MX_BACKUP_BIN" ]; then if run_backup; then ok "Backup vorher"; else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi; fi
    for u in ghostnode-matrix-wache.timer ghostnode-matrix-sync.timer "$MX_UNIT.service"; do [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl disable --now "$u" >/dev/null 2>&1 || true; }; done
    [ -f "$MX_COMPOSE_DIR/docker-compose.yml" ] && { mx_log mx_dc down || true; }
    rm -f "$MX_UNIT_DIR/$MX_UNIT.service" "$MX_UNIT_DIR/ghostnode-matrix-"{wache,sync}.{service,timer}
    [ "${HAS_SYSTEMD:-1}" = 1 ] && systemctl daemon-reload
    rm -f "$MX_NGINX_DIR/sites-enabled/$MX_SITE" "$MX_NGINX_DIR/sites-available/$MX_SITE" "$CONF_DIR/backup.d/matrix.sh" "$MX_STATE"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 9>&- 2>/dev/null || true; }
    if want web && [ -f "$WEB_DIR/$MX_TOOL" ]; then mx_web php "$WEB_DIR/$MX_TOOL" remove >/dev/null 2>&1 && ok "OIDC-App auf der Webseite entfernt (.well-known/matrix aus)"; fi
    rm -rf "$MX_WEB_ROOT"
    if [ "$wipe" = 1 ]; then
        rm -rf "$MX_DATA" "$MX_COMPOSE_DIR"; rm -f "$MX_ENV" "$MX_DB_ENV"
        mv -f "$MX_CONF" "$MX_CONF.entfernt-$(date +%Y%m%d)"
        ok "GhostChat entfernt – Daten gelöscht. Letztes geprüftes Backup: ${MX_BACKUP_DATEI:-?}. Achtung: mit neuem Signaturschlüssel kennt kein anderer Server die alten Räume."
    else
        mv -f "$MX_CONF" "$MX_CONF.entfernt-$(date +%Y%m%d)"
        ok "GhostChat abgeschaltet. Erhalten: $MX_DATA (Datenbank, Signaturschlüssel, Medien), $MX_ENV (erneut einschalten: ghostnode matrix install)"
    fi
}
cmd_matrix() {
    local sub=${ARGS[0]:-status}
    case "$sub" in
        status) mx_status ;;
        install) mx_install neu ;;
        update) mx_installed || die "Nicht eingerichtet – zuerst: ghostnode matrix install"; mx_install update ;;
        remove|entfernen) mx_remove ;;
        backup|sichern) mx_backup_now ;;
        wache) mx_wache "${ARGS[1]:-}" ;;
        sync|abgleich) mx_sync "${ARGS[1]:-}" ;;
        logs|log) mx_installed || die "Nicht eingerichtet."; mx_load
            mx_dc logs --no-color --tail 60 synapse 2>&1 | cut -c1-240 | LC_ALL=C sed -E 's/[\x00-\x08\x0b-\x1f\x7f]//g; s/(access_token|password|secret|token)([=:"]+ *)[^ ,;&"]{6,}/\1\2•••/Ig' || true ;;
        *) die "Aufruf: ghostnode matrix [status|install|update [--domain=matrix.D] [--web=chat.D] [--foederation=an|aus] [--erlaubt=a.org,b.org] [--upload-mb=50]|sync|backup|remove [--daten-loeschen]|logs]" ;;
    esac
}
# <<< gn-matrix
