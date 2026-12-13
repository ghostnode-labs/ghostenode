# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-matrixbruecke: geladen von server/ghostnode-root.sh direkt nach 71-matrix.sh (braucht dessen mx_*-Funktionen).

# 🔗 GhostChat-Brücken (optional – „ghostnode matrix bruecke discord|telegram an“): einzelne GhostChat-Räume mit einem Discord-Kanal bzw. einer
# Telegram-Gruppe verbinden. Brücken mautrix-discord und mautrix-telegram (beide AGPL-3.0, Tulir Asokan und Beitragende) in den OFFIZIELLEN Abbildern
# von dock.mau.dev (Registry des Projekts, Finnland), fest mit Tag UND Digest des Multi-Arch-Index. Stand 2026-12-13:
#   mautrix-discord v0.7.7  (16.08.2026; ältere Bauart „mautrix-go legacy“, Anmeldung über die Bereitstellungs-Schnittstelle /_matrix/provision/v1)
#   mautrix-telegram v0.2611.0 (16.11.2026; Neufassung in Go auf „bridgev2“, Anmeldung /_matrix/provision/v3; v0.2612.0 kommt erst am 16.12.)
# Neuer Stand: Tag aus „git ls-remote --tags https://github.com/mautrix/discord“ bzw. …/telegram (CHANGELOG.md lesen), Digest:
#   Token  https://mau.dev/jwt/auth?service=container_registry&scope=repository:mautrix/<discord|telegram>:pull
#   HEAD   https://dock.mau.dev/v2/mautrix/<…>/manifests/<tag> (Accept: application/vnd.docker.distribution.manifest.list.v2+json) → docker-content-digest
# dann „ghostnode matrix update“ (Backup → neuer Stand). „ghostnode update“ wechselt den Stand NIE von selbst.
MXB_DISCORD_VERSION=v0.7.7
MXB_DISCORD_IMAGE=dock.mau.dev/mautrix/discord:v0.7.7@sha256:065405ca2f961b2687ca577c4eb65592c139d641342a9611d98b5394f30cf84a
MXB_TELEGRAM_VERSION=v0.2611.0
MXB_TELEGRAM_IMAGE=dock.mau.dev/mautrix/telegram:v0.2611.0@sha256:fe78dbce96dca82f077371f429776ab1fee3b65ddc83924a257279b142160945

# >>> gn-matrixbruecke (🔗 GhostChat ↔ Discord/Telegram – Tests lösen diesen Block heraus: tools/tests/matrixbruecke_root_test.sh)
# Eigene Umsetzung. Gelesen (nichts übernommen): mautrix-discord v0.7.7 example-config.yaml, commands.go (login-token, bridge, unbridge, set-relay),
# provisioning.go (/v1/login/token, /v1/logout, /v1/ping), user.go (Bot-Anmeldung, DM-Portale), docker-run.sh; mautrix-telegram v0.2611.0
# pkg/connector/example-config.yaml, login.go + loginbot.go (Anmeldung „bot“ – meldet den Bot bei der Bot-API ab!), ids/ids.go (Kennungen),
# docker-run.sh; mautrix-go v0.33.0 bridgev2/matrix/mxmain/example-config.yaml (relay, portal_create_filter, kick_matrix_users, permissions),
# bridgev2/commands/managechat.go + relay.go (bridge/unbridge/set-relay), bridgev2/matrix/provisioning*.go (/v3/login/start|step, /v3/logins,
# /v3/logout); Synapse v1.166.0 docs/admin_api/rooms.md (state, members, block, make_room_admin, Delete Room v2), docs/application_services.md,
# synapse/api/auth/internal.py (gesperrte Konten: jede Client-Anfrage → M_USER_LOCKED, sie können also nichts senden, das weitergeleitet würde).
#   Betrieb     zusätzliche Dienste im Compose-Projekt ghostnode-matrix (bruecke-discord, bruecke-telegram), Port nur 127.0.0.1 (18131/18132, nur für
#               die Anmeldung über die Bereitstellungs-Schnittstelle); eigene Datenbank + eigener Benutzer im PostgreSQL von GhostChat
#   Appservice  Registrierung + Brücken-Einstellungen schreibt NUR dieses Modul (as_token/hs_token/Bereitstellungs-Geheimnis zufällig, 0600, nie in argv
#               oder Protokoll). Namensraum nur Geister „discord_<Zahl>“ bzw. „telegram_<Zahl>“/„telegram_channel-<Zahl>“ + eigener Brücken-Bot – nie
#               gnsystem, nie echte Konten, keine Räume, keine Aliasse
#   Nur Relay   keine persönliche Anmeldung: Bridge-Rechte „relay“ für alle Konten dieses Servers, „admin“ NUR das System-Konto gnsystem; das meldet
#               sich mit einem BOT-Token an (Discord: eigene Bot-Anwendung; Telegram: Bot von @BotFather + api_id/api_hash von my.telegram.org).
#               Matrix → außen: Discord über einen Webhook je Kanal, Telegram über den Bot (Name des Absenders vorn); keine Puppets mit Nutzer-Tokens
#   Je Raum     nur Räume, die ein Superuser ausdrücklich verbindet („verbinden RAUM KANAL“ hier oder Zentrale → Server, Passwort + 2FA, Geräte-Freigabe);
#               Prüfung beim Verbinden UND jede Minute (Timer „bruecke“): nie 🔞 (Ausschluss-Liste $MX_EXCLUDE, Zustand dev.ghostnode-labs.adult,
#               Eltern-Space), nie verschlüsselt (Ende-zu-Ende ginge sonst kaputt – die Brücke müsste mitlesen), nie Spaces, nur Räume dieses Servers,
#               nie blockierte. Verstoß → sofort getrennt (Brücken-Bot + Geister verlassen den Raum über den Appservice – auch bei gestoppter Brücke).
#               Ausschluss-Liste nicht lesbar → Brücken angehalten (fail closed), Verbinden abgelehnt. Beim Trennen immer „unbridge“ an die Brücke
#               (außer in Räumen der 🔞-Ausschluss-Liste – die sind verschlüsselt und nur auf Einladung); danach 30 Tage „Nachsorge“: kommen Geister
#               wieder in den Raum (öffentliche Räume, Portal der Brücke noch da, z. B. weil sie beim Trennen nicht lief), entfernt die Wache sie
#   Geister     Anzeigename immer mit „(Discord)“/„(Telegram)“; Namensraum beim Einschalten geprüft: kein bestehendes Konto darin (sonst aus)
#   Hinweis     beim Verbinden: Hinweis im Raum (keine Ende-zu-Ende-Verschlüsselung, Discord/Telegram = externe Anbieter, Discord: USA/CLOUD Act) +
#               Zustand dev.ghostnode-labs.bridge (Anzeige)
#   Not-Aus     der Webseite → Brücken-Container gestoppt und aus dem Compose genommen (auch nach Neustart aus), danach wieder an
#   Backup      Hook backup.d/matrix-bruecken.sh: pg_dump je Brücken-Datenbank (verschlüsselt mit ghostnode-backup); Geheimnisse in /etc/ghostnode
MXB_CONF=${MXB_CONF:-$CONF_DIR/matrix-bruecken.conf}
MXB_ENV=${MXB_ENV:-$CONF_DIR/matrix-bruecken.env}
MXB_LINKS=${MXB_LINKS:-$MX_HOME/bruecken.json}                       # verbundene Räume (0600 root)
MXB_STATE=${MXB_STATE:-/var/lib/ghostnode/matrix-bruecken.json}       # Stand für die Zentrale (ohne Geheimnisse, 0640 root:Web)
MXB_LOCKF=${MXB_LOCKF:-/run/ghostnode-matrix-bruecke.lock}
MXB_HOOK=${MXB_HOOK:-$CONF_DIR/backup.d/matrix-bruecken.sh}
MXB_UID=1337                                                          # Benutzer im Brücken-Abbild (UID/GID 1337)
MXB_NAMES=(discord telegram)
MXB_CONF_VARS=(MXB_DISCORD_ON MXB_TELEGRAM_ON MXB_DISCORD_RUN MXB_TELEGRAM_RUN MXB_DISCORD_LOGIN MXB_TELEGRAM_LOGIN)
MXB_ENV_VARS=(MXB_DISCORD_AS MXB_DISCORD_HS MXB_DISCORD_PROV MXB_DISCORD_DBPASS MXB_DISCORD_AVKEY MXB_TELEGRAM_AS MXB_TELEGRAM_HS MXB_TELEGRAM_PROV MXB_TELEGRAM_DBPASS MXB_TELEGRAM_API_ID MXB_TELEGRAM_API_HASH)

mxb_name_ok() { case "${1:-}" in discord|telegram) return 0 ;; esac; return 1; }
mxb_up() { printf '%s' "$1" | tr 'a-z' 'A-Z'; }
mxb_p() {   # mxb_p NAME SCHLÜSSEL → fester Wert der Brücke
    case "$1:$2" in
        discord:label) echo Discord ;;          telegram:label) echo Telegram ;;
        discord:port) echo 29334 ;;             telegram:port) echo 29317 ;;
        discord:hostport) echo 18131 ;;         telegram:hostport) echo 18132 ;;
        discord:prefix) echo '!discord' ;;      telegram:prefix) echo '!tg' ;;
        discord:ghost) echo 'discord_[1-9][0-9]{14,20}' ;;   telegram:ghost) echo 'telegram_(channel-)?[0-9]{1,20}' ;;   # Discord: Snowflake (15–21 Stellen)
        discord:anbieter) echo 'Discord ist ein externer Anbieter mit Sitz in den USA (CLOUD Act: US-Behörden können Daten verlangen)' ;;
        telegram:anbieter) echo 'Telegram ist ein externer Anbieter (Sitz Dubai, Server weltweit)' ;;
        *:bot) echo "gnbruecke_$1" ;;
        *:svc) echo "bruecke-$1" ;;
        *:db) echo "mautrix_$1" ;;
        *:dbuser) echo "mxb_$1" ;;
        *:as_id) echo "ghostnode-$1" ;;
        *) return 1 ;;
    esac
}
mxb_image() { local v; v=MXB_$(mxb_up "$1")_IMAGE; echo "${!v}"; }
mxb_run_image() { local v; v=MXB_$(mxb_up "$1")_RUN; echo "${!v:-$(mxb_image "$1")}"; }
mxb_on() { local v; v=MXB_$(mxb_up "$1")_ON; [ "${!v:-0}" = 1 ]; }
mxb_any_on() { local n; for n in "${MXB_NAMES[@]}"; do mxb_on "$n" && return 0; done; return 1; }
mxb_img_ok() { [[ "${1:-}" =~ ^dock\.mau\.dev/mautrix/(discord|telegram):v[0-9]{1,2}\.[0-9]{1,5}\.[0-9]{1,3}@sha256:[0-9a-f]{64}$ ]]; }
mxb_pins_ok() {
    local bad=0 n v
    for n in "${MXB_NAMES[@]}"; do
        v=MXB_$(mxb_up "$n")_VERSION
        { mxb_img_ok "$(mxb_image "$n")" && [[ "$(mxb_image "$n")" == "dock.mau.dev/mautrix/$n:${!v}@sha256:"* ]]; } \
            || { echo "  ✖ Abbild der $(mxb_p "$n" label)-Brücke nicht fest (offizielles Abbild dock.mau.dev/mautrix/$n, Tag ${!v:-?} + Digest nötig)" >&2; bad=1; }
    done
    return $bad
}
mxb_bot_id() { echo "@$(mxb_p "$1" bot):$MX_SERVER_NAME"; }
mxb_gn_id() { echo "${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}"; }
mxb_sn_re() { printf '%s' "$MX_SERVER_NAME" | sed 's/\./\\./g'; }   # Servername ist geprüft ([a-z0-9.-]) – nur Punkte maskieren
mxb_ns_re() { echo "^@$(mxb_p "$1" ghost):$(mxb_sn_re)\$"; }      # Namensraum der Geister (exklusiv)

mxb_load() {
    mx_load
    # shellcheck source=/dev/null
    if [ -f "$MXB_CONF" ] && conf_source_ok "$MXB_CONF"; then . "$MXB_CONF"; fi
    local n v
    for n in "${MXB_NAMES[@]}"; do
        v=MXB_$(mxb_up "$n")_ON; [ "${!v:-0}" = 1 ] || printf -v "$v" 0
        v=MXB_$(mxb_up "$n")_RUN; mxb_img_ok "${!v:-}" && [[ "${!v}" == "dock.mau.dev/mautrix/$n:"* ]] || printf -v "$v" ''
        v=MXB_$(mxb_up "$n")_LOGIN; [[ "${!v:-}" =~ ^[A-Za-z0-9._@#-]{1,64}$ ]] || printf -v "$v" ''
    done
    MXB_LINKS=${MXB_LINKS:-$MX_HOME/bruecken.json}
    return 0
}
mxb_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MXB_CONF" "${MXB_CONF_VARS[@]}"; chmod 640 "$MXB_CONF"; }

# ---- Geheimnisse ($MXB_ENV, 0600 root:root): nur über diese Funktionen – Werte nie als Programm-Argument
mxb_env_get() { [ -f "$MXB_ENV" ] || return 0; sed -n "s/^$1='\\(.*\\)'\$/\\1/p" "$MXB_ENV" | tail -n 1; }
mxb_env_set() {   # mxb_env_set SCHLÜSSEL=WERT … (Shell-Funktion – kein neuer Prozess, nichts in argv)
    # shellcheck disable=SC2034   # werden über "${MXB_ENV_VARS[@]}" (save_kv) gelesen
    local MXB_DISCORD_AS MXB_DISCORD_HS MXB_DISCORD_PROV MXB_DISCORD_DBPASS MXB_DISCORD_AVKEY MXB_TELEGRAM_AS MXB_TELEGRAM_HS MXB_TELEGRAM_PROV MXB_TELEGRAM_DBPASS MXB_TELEGRAM_API_ID MXB_TELEGRAM_API_HASH kv k
    for k in "${MXB_ENV_VARS[@]}"; do printf -v "$k" '%s' "$(mxb_env_get "$k")"; done
    for kv in "$@"; do k=${kv%%=*}; case " ${MXB_ENV_VARS[*]} " in *" $k "*) printf -v "$k" '%s' "${kv#*=}" ;; *) die "Unbekannter Schlüssel $k" ;; esac; done
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$MXB_ENV" "${MXB_ENV_VARS[@]}" ); chmod 600 "$MXB_ENV"; chown root:root "$MXB_ENV" 2>/dev/null || true
}
mxb_secret() { mxb_env_get "MXB_$(mxb_up "$1")_$2"; }
mxb_env_ensure() {   # Appservice-Tokens, Bereitstellungs-Geheimnis, Datenbank-Passwort einmal erzeugen (nie überschrieben)
    local k
    for k in AS HS PROV DBPASS AVKEY; do
        [ "$1:$k" = telegram:AVKEY ] && continue
        [[ "$(mxb_secret "$1" "$k")" =~ ^[0-9a-f]{64}$ ]] || mxb_env_set "MXB_$(mxb_up "$1")_$k=$(mx_hex 32)"
    done
}

# ---- erzeugte Dateien (nur Text)
mxb_reg_yaml() {   # Appservice-Registrierung für Synapse (enthält as_token/hs_token – 0600)
    local n=$1
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat-Brücke $(mxb_p "$n" label) (Appservice). Nicht von Hand ändern. Enthält Geheimnisse: nur 0600, nie ins Git.
id: $(mxb_p "$n" as_id)
url: "http://$(mxb_p "$n" svc):$(mxb_p "$n" port)"
as_token: "$(mxb_secret "$n" AS)"
hs_token: "$(mxb_secret "$n" HS)"
sender_localpart: "$(mxb_p "$n" bot)"
rate_limited: false
namespaces:
  users:
    - exclusive: true
      regex: '$(mxb_ns_re "$n")'
  aliases: []
  rooms: []
receive_ephemeral: true
de.sorunome.msc2409.push_ephemeral: true
EOF
}
mxb_perm_yaml() {   # Rechte: nur gnsystem admin, Konten dieses Servers relay – niemand meldet sich persönlich an
    printf '%s\n' "$1\"$(mxb_gn_id)\": admin" "$1\"$MX_SERVER_NAME\": relay"
}
mxb_cfg_discord() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat ↔ Discord (mautrix-discord $(mxb_run_image discord | sed 's/@.*//; s/.*://')). Nicht von Hand ändern (wird neu geschrieben).
# Enthält Geheimnisse: nur UID $MXB_UID (Brücke im Container), 0600. Nur Relay: persönliche Anmeldungen gibt es nicht (Rechte unten).
homeserver:
    address: http://synapse:8008
    domain: "$MX_SERVER_NAME"
    software: standard
    async_media: false
    websocket: false
appservice:
    address: "http://$(mxb_p discord svc):$(mxb_p discord port)"
    hostname: 0.0.0.0
    port: $(mxb_p discord port)
    database:
        type: postgres
        uri: "postgres://$(mxb_p discord dbuser):$(mxb_secret discord DBPASS)@db/$(mxb_p discord db)?sslmode=disable"
        max_open_conns: 5
        max_idle_conns: 1
    id: $(mxb_p discord as_id)
    bot:
        username: $(mxb_p discord bot)
        displayname: "GhostChat ↔ Discord"
        avatar: ""
    ephemeral_events: true
    async_transactions: false
    as_token: "$(mxb_secret discord AS)"
    hs_token: "$(mxb_secret discord HS)"
bridge:
    username_template: "discord_{{.}}"
    # Geister immer mit „(Discord)“ – niemand von außen sieht in GhostChat aus wie ein Konto dieses Servers (Vorgabe der Brücke + Zusatz)
    displayname_template: '{{if .Webhook}}Webhook{{else}}{{or .GlobalName .Username}}{{if .Bot}} (bot){{end}}{{end}} (Discord)'
    public_address: null
    avatar_proxy_key: "$(mxb_secret discord AVKEY)"
    startup_private_channel_create_limit: 0
    delivery_receipts: false
    message_status_events: false
    message_error_notices: true
    restricted_rooms: false
    mute_channels_on_create: false
    sync_direct_chat_list: false
    resend_bridge_info: false
    delete_portal_on_channel_delete: false
    delete_guild_on_leave: true
    federate_rooms: false
    prefix_webhook_messages: true
    enable_webhook_avatars: false
    forbid_dming_strangers: true
    cache_media: unencrypted
    direct_media:
        enabled: false
    double_puppet_server_map: {}
    double_puppet_allow_discovery: false
    login_shared_secret_map: {}
    command_prefix: "$(mxb_p discord prefix)"
    backfill:
        forward_limits:
            initial: {dm: 0, channel: 0, thread: 0}
            missed: {dm: 0, channel: 0, thread: 0}
    encryption:
        allow: false
        default: false
        appservice: false
        require: false
    provisioning:
        prefix: /_matrix/provision
        shared_secret: "$(mxb_secret discord PROV)"
        debug_endpoints: false
    permissions:
$(mxb_perm_yaml '        ')
logging:
    min_level: info
    writers:
    - type: stdout
      format: json
EOF
}
mxb_cfg_telegram() {
    local api_id api_hash
    api_id=$(mxb_secret telegram API_ID); [[ "$api_id" =~ ^[1-9][0-9]{3,11}$ ]] || api_id=0
    api_hash=$(mxb_secret telegram API_HASH); [[ "$api_hash" =~ ^[0-9a-f]{32}$ ]] || api_hash=""
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostChat ↔ Telegram (mautrix-telegram $(mxb_run_image telegram | sed 's/@.*//; s/.*://')). Nicht von Hand ändern (wird neu geschrieben).
# Enthält Geheimnisse: nur UID $MXB_UID (Brücke im Container), 0600. Nur Relay-Bot: persönliche Anmeldungen gibt es nicht (Rechte unten).
network:
    api_id: $api_id
    api_hash: "$api_hash"
    device_info:
        device_model: GhostChat
    sync:
        update_limit: 0
        create_limit: 0
        login_sync_limit: 0
        direct_chats: false
    takeout:
        dialog_sync: false
    contact_avatars: false
    contact_names: false
    bridge_communities: false
    # Geister immer mit „(Telegram)“ – niemand von außen sieht in GhostChat aus wie ein Konto dieses Servers
    displayname_template: "{{ if .Deleted }}Gelöschtes Konto {{ .UserID }}{{ else }}{{ .FullName }}{{ end }} (Telegram)"
bridge:
    command_prefix: "$(mxb_p telegram prefix)"
    personal_filtering_spaces: false
    bridge_matrix_leave: false
    kick_matrix_users: false
    cleanup_on_logout:
        enabled: false
    relay:
        enabled: true
        admin_only: true
        prefer_default: false
        allow_bridge: false
        default_relays: []
    portal_create_filter:
        mode: allow
        list: []
        always_deny_from_login: []
    permissions:
$(mxb_perm_yaml '        ')
database:
    type: postgres
    uri: "postgres://$(mxb_p telegram dbuser):$(mxb_secret telegram DBPASS)@db/$(mxb_p telegram db)?sslmode=disable"
    max_open_conns: 5
    max_idle_conns: 1
homeserver:
    address: http://synapse:8008
    domain: "$MX_SERVER_NAME"
    software: standard
    async_media: false
    websocket: false
appservice:
    address: "http://$(mxb_p telegram svc):$(mxb_p telegram port)"
    hostname: 0.0.0.0
    port: $(mxb_p telegram port)
    id: $(mxb_p telegram as_id)
    bot:
        username: $(mxb_p telegram bot)
        displayname: "GhostChat ↔ Telegram"
        avatar: ""
    ephemeral_events: true
    async_transactions: false
    as_token: "$(mxb_secret telegram AS)"
    hs_token: "$(mxb_secret telegram HS)"
    username_template: "telegram_{{.}}"
matrix:
    message_status_events: false
    delivery_receipts: false
    message_error_notices: true
    sync_direct_chat_list: false
    federate_rooms: false
analytics:
    token: null
    url: ""
provisioning:
    shared_secret: "$(mxb_secret telegram PROV)"
    allow_matrix_auth: false
    debug_endpoints: false
public_media:
    enabled: false
direct_media:
    enabled: false
backfill:
    enabled: false
double_puppet:
    servers: {}
    allow_discovery: false
    secrets: {}
encryption:
    allow: false
    default: false
    require: false
    appservice: false
logging:
    min_level: info
    writers:
    - type: stdout
      format: json
EOF
}
mxb_compose_services() {   # eingefügt in mx_compose_yml (71-matrix.sh) – nur eingeschaltete Brücken, nie während Not-Aus
    mxb_load_quiet
    if [ -f "$MX_HOME/bruecke-panik" ] || [ -f "$MX_HOME/bruecke-halt" ]; then return 0; fi   # Not-Aus / Ausschluss nicht lesbar: kein Brücken-Dienst
    local n
    for n in "${MXB_NAMES[@]}"; do
        mxb_on "$n" || continue
        cat <<EOF
  $(mxb_p "$n" svc):
    image: $(mxb_run_image "$n")
    restart: unless-stopped
    networks: [external_network, internal_network]
    depends_on: [db, synapse]
    security_opt: ['no-new-privileges:true']
    ports:
      - '127.0.0.1:$(mxb_p "$n" hostport):$(mxb_p "$n" port)'
    volumes:
      - $MX_DATA/bruecke-$n:/data
EOF
    done
}
mxb_load_quiet() {   # nur die Schalter (ohne mx_load – aus mx_compose_yml/mx_hs_yaml heraus aufgerufen)
    # shellcheck source=/dev/null
    if [ -f "$MXB_CONF" ] && conf_source_ok "$MXB_CONF" 2>/dev/null; then . "$MXB_CONF"; fi
    return 0
}
mxb_hs_yaml() {   # eingefügt in mx_hs_yaml (71-matrix.sh): Registrierungen der eingeschalteten Brücken
    mxb_load_quiet
    local n out=""
    for n in "${MXB_NAMES[@]}"; do
        mxb_on "$n" && [[ "$(mxb_secret "$n" AS)" =~ ^[0-9a-f]{64}$ ]] && out+="  - /data/appservices/$n.yaml"$'\n'
    done
    [ -n "$out" ] && printf 'app_service_config_files:\n%s' "$out"
    return 0
}
mxb_hook_text() {   # backup.d/matrix-bruecken.sh ($W = Arbeitsordner von ghostnode-backup)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): Datenbanken der GhostChat-Brücken (Discord/Telegram)
if [ -f $MX_CONF ] && [ -f $MX_COMPOSE_DIR/docker-compose.yml ]; then
    for _mxb in $(mxb_p discord db) $(mxb_p telegram db); do
        docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml exec -T db psql -U $MX_DB_USER -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '\$_mxb'" 2>/dev/null | grep -q 1 || continue
        docker compose -p $MX_PROJECT -f $MX_COMPOSE_DIR/docker-compose.yml exec -T db pg_dump -U $MX_DB_USER -Fc "\$_mxb" > "\$W/matrix-\$_mxb.dump" && [ -s "\$W/matrix-\$_mxb.dump" ] \\
            || { echo "GhostChat-Brücken-Backup (\$_mxb) fehlgeschlagen" >&2; MXB_BACKUP_FEHLER=1; }
    done
fi
EOF
}

# ---- Dateien schreiben, Datenbank anlegen
mxb_write() {   # mxb_write DATEI MODUS UID < Inhalt – atomar (Ordner muss existieren)
    local f=$1 tmp
    tmp=$(umask 077; mktemp "$(dirname "$f")/.mxb.XXXXXX") || return 1
    cat > "$tmp" && chmod "$2" "$tmp" && { chown "$3:$3" "$tmp" 2>/dev/null || true; } && mv -f "$tmp" "$f" || { rm -f "$tmp"; return 1; }
}
mxb_files() {   # mxb_files NAME – Registrierung (Synapse + Brücke) und Einstellungen der Brücke; MXB_CHANGED=1, wenn sich etwas geändert hat
    local n=$1 d=$MX_DATA/bruecke-$1 sum old
    install -d -m 0750 -o "$MX_UID" -g "$MX_UID" "$MX_DATA/synapse/appservices"
    install -d -m 0700 -o "$MXB_UID" -g "$MXB_UID" "$d"
    mxb_reg_yaml "$n" | mxb_write "$MX_DATA/synapse/appservices/$n.yaml" 600 "$MX_UID" || return 1
    mxb_reg_yaml "$n" | mxb_write "$d/registration.yaml" 600 "$MXB_UID" || return 1
    # Die Brücke schreibt ihre Einstellungen beim Start selbst um (fehlende Vorgaben ergänzt) – verglichen wird darum mit dem, was WIR zuletzt schrieben
    sum=$("mxb_cfg_$n" | sha256sum | cut -c1-64); old=$(cat "$MX_HOME/bruecke-$n.sum" 2>/dev/null || true)
    if [ "$sum" != "$old" ] || [ ! -s "$d/config.yaml" ]; then
        "mxb_cfg_$n" | mxb_write "$d/config.yaml" 600 "$MXB_UID" || return 1
        install -d -m 0700 "$MX_HOME"; ( umask 077; echo "$sum" > "$MX_HOME/bruecke-$n.sum" )
        MXB_CHANGED=1
    fi
    return 0
}
mxb_db() {   # mxb_db NAME – eigene Datenbank + Benutzer im PostgreSQL von GhostChat (Passwort nur über stdin an psql, nie argv)
    local n=$1 have
    have=$(mx_dc exec -T db psql -U "$MX_DB_USER" -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '$(mxb_p "$n" db)'" 2>>"$MX_LOG") || return 1
    # Fehler-Protokoll des Servers ohne Anweisungstext (sonst stünde das Passwort bei einem Fehler im Container-Protokoll); fremde Konten kommen
    # nie in die Datenbank von Synapse oder der anderen Brücke (CONNECT nur für die Besitzer – Synapse selbst ist Superuser)
    { printf '%s\n' "\\set ON_ERROR_STOP on" "SET log_min_error_statement TO panic;" "SET log_statement TO 'none';" \
        "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$(mxb_p "$n" dbuser)') THEN CREATE ROLE $(mxb_p "$n" dbuser) LOGIN; END IF; END \$\$;"
      printf "ALTER ROLE %s WITH LOGIN PASSWORD '%s';\n" "$(mxb_p "$n" dbuser)" "$(mxb_secret "$n" DBPASS)"
      [ "$(printf '%s' "$have" | tr -cd 1)" = 1 ] || printf "CREATE DATABASE %s OWNER %s ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C' TEMPLATE template0;\n" "$(mxb_p "$n" db)" "$(mxb_p "$n" dbuser)"
      printf 'REVOKE CONNECT ON DATABASE %s FROM PUBLIC;\n' "$(mxb_p "$n" db)" "$MX_DB_NAME"
    } | mx_dc exec -T db psql -q -U "$MX_DB_USER" -d postgres >/dev/null 2>>"$MX_LOG"
}
mxb_compose_write() {   # nur die Compose-Datei neu (Not-Aus an/aus) – gleicher Text wie mx_files
    local tmp; tmp=$(mktemp "$MX_COMPOSE_DIR/.compose.XXXXXX") || return 1
    mx_compose_yml > "$tmp" && chmod 640 "$tmp" && mv -f "$tmp" "$MX_COMPOSE_DIR/docker-compose.yml" || { rm -f "$tmp"; return 1; }
}
mxb_svcs_on() { local n; for n in "${MXB_NAMES[@]}"; do if mxb_on "$n"; then mxb_p "$n" svc; fi; done; return 0; }
mxb_healthy() {   # mxb_healthy NAME – /_matrix/mau/live der Brücke (nur 127.0.0.1)
    local i
    for i in $(seq 1 "${MXB_WAIT:-30}"); do
        curl --noproxy '*' -fs -m 5 -o /dev/null "${MXB_PROV_BASE:-http://127.0.0.1:$(mxb_p "$1" hostport)}/_matrix/mau/live" 2>/dev/null && return 0
        [ "$i" -lt "${MXB_WAIT:-30}" ] && sleep 2
    done
    return 1
}
mxb_units() {
    [ "${HAS_SYSTEMD:-1}" = 1 ] || return 0
    mx_timer_texts bruecke 1min
    systemctl daemon-reload; systemctl enable ghostnode-matrix-bruecke.timer >/dev/null 2>&1 || true; systemctl start ghostnode-matrix-bruecke.timer >/dev/null 2>&1 || true
}
mxb_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    mxb_hook_text > "$MXB_HOOK.tmp" && chmod 640 "$MXB_HOOK.tmp" && mv -f "$MXB_HOOK.tmp" "$MXB_HOOK"
}

# ---- Anbindung an „ghostnode matrix install|update“ (Aufrufe in 71-matrix.sh)
mxb_vorbereiten() {   # mxb_vorbereiten SWITCH(0|1) – vor mx_files: Stand, Einstellungen, Registrierungen der eingeschalteten Brücken
    mxb_load
    mxb_any_on || return 0
    mxb_pins_ok || { warn "GhostChat-Brücken: Stand nicht fest eingetragen – Brücken bleiben, wie sie sind."; return 1; }
    local n v
    for n in "${MXB_NAMES[@]}"; do
        mxb_on "$n" || continue
        v=MXB_$(mxb_up "$n")_RUN
        if [ "${1:-0}" = 1 ] || [ -z "${!v:-}" ]; then printf -v "$v" '%s' "$(mxb_image "$n")"
        elif [ "${!v}" != "$(mxb_image "$n")" ]; then warn "$(mxb_p "$n" label)-Brücke: neuer fester Stand wartet – einspielen mit: ghostnode matrix update"; fi
        mxb_env_ensure "$n"
        mxb_files "$n" || warn "$(mxb_p "$n" label)-Brücke: Einstellungen nicht geschrieben."
    done
    mxb_save
}
mxb_nach_start() {   # nach mx_units: Datenbanken, Timer, Backup-Hook; Brücken neu starten, wenn sich ihre Einstellungen änderten
    mxb_load
    mxb_any_on || return 0
    local n svcs=()
    for n in "${MXB_NAMES[@]}"; do
        mxb_on "$n" || continue
        mxb_db "$n" || { warn "$(mxb_p "$n" label)-Brücke: Datenbank nicht angelegt (Protokoll: $MX_LOG)."; continue; }
        svcs+=("$(mxb_p "$n" svc)")
    done
    mxb_units; mxb_hook
    if [ "${#svcs[@]}" -gt 0 ] && [ ! -f "$MX_HOME/bruecke-panik" ]; then mx_log mx_dc up -d "${svcs[@]}" || true; [ "${MXB_CHANGED:-0}" = 1 ] && { mx_log mx_dc restart "${svcs[@]}" || true; }; fi
    mxb_state || true
    return 0
}
mxb_entfernen() {   # aus mx_remove: Timer + Hook weg (Datenbanken liegen im PostgreSQL von GhostChat und bleiben mit dessen Daten)
    [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl disable --now ghostnode-matrix-bruecke.timer >/dev/null 2>&1 || true; }
    rm -f "$MX_UNIT_DIR/ghostnode-matrix-bruecke.service" "$MX_UNIT_DIR/ghostnode-matrix-bruecke.timer" "$MXB_HOOK" "$MXB_STATE"
    [ -f "$MXB_CONF" ] && mv -f "$MXB_CONF" "$MXB_CONF.entfernt-$(date +%Y%m%d)"
    return 0
}

# ---- Matrix-Seite: kleines Python (nur 127.0.0.1, ohne Proxy). Eingaben – auch Tokens – NUR über stdin als JSON.
#   pruefen   {base, token, sn, gn, room, excl, site}                → {"ok":bool,"grund":…,"name":…}
#   verbinden {… , br:{name,as,bot,ns,prefix,remote,relay,ok_bridge,ok_relay,notice}, wait} → {"ok":bool,"grund":…,"text":…,"gn_joined":bool}
#   trennen   {… , br, gn_joined, still, grund}                    → {"ok":bool,"entfernt":n}
#   wache     {… , brs:{name:br}, links:[{bridge,room,gn_joined}], excl, site} → {"verstoss":[{bridge,room,grund}],"fremd":n,"geloescht":n,"fehler":[…]}
#   login_discord {prov, secret, user, token} · login_telegram {prov, secret, user, token} · abmelden {prov, secret, user, name} · login_stand {…}
MXB_PY='import json, re, sys, time, secrets, urllib.error, urllib.parse, urllib.request
def http(base, method, path, token=None, body=None, timeout=20):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method)
    if token: req.add_header("Authorization", "Bearer " + token)
    if data is not None: req.add_header("Content-Type", "application/json")
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=timeout) as r:
            j = json.loads(r.read().decode() or "{}"); return r.status, j if isinstance(j, dict) else {}
    except urllib.error.HTTPError as e:
        try: j = json.loads(e.read().decode() or "{}")
        except Exception: j = {}
        return e.code, j if isinstance(j, dict) else {}
    except Exception: return 0, {}
q = lambda s: urllib.parse.quote(s, safe="")
ROOMRE = re.compile(r"!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?)")
FLAG, MARK = "dev.ghostnode-labs.adult", "dev.ghostnode-labs.bridge"
cmd = sys.argv[1]; inp = json.load(sys.stdin)
B, T, SN, GN = inp.get("base", ""), inp.get("token", ""), inp.get("sn", ""), inp.get("gn", "")
WAIT = float(inp.get("wait", 30))
EXCL = set(inp["excl"]) if isinstance(inp.get("excl"), list) else None
SITE = inp.get("site") if isinstance(inp.get("site"), dict) else None
out = lambda d: print("GNBR=" + json.dumps(d, ensure_ascii=False))
def adm(m, p, b=None): return http(B, m, p, T, b)
def asc(br, m, p, uid=None, b=None):
    return http(B, m, p + (("&" if "?" in p else "?") + "user_id=" + q(uid) if uid else ""), br["as"], b)
def state(rid):
    s, j = adm("GET", "/_synapse/admin/v1/rooms/%s/state" % q(rid))
    if s != 200 or not isinstance(j.get("state"), list): return None
    return {(e.get("type"), e.get("state_key")): e for e in j["state"] if isinstance(e, dict)}
def cont(ev, t, k=""):
    c = ((ev or {}).get((t, k)) or {}).get("content"); return c if isinstance(c, dict) else {}
def memb(ev, uid): return cont(ev, "m.room.member", uid).get("membership")
def dom(uid): return uid.split(":", 1)[1] if isinstance(uid, str) and ":" in uid else ""
def in_ns(br, uid): return isinstance(uid, str) and (uid == br["bot"] or bool(re.fullmatch(br["ns"], uid)))
def clean(s): return " ".join(re.sub(r"[`*_<>\[\]]", "", str(s)).split())[:200]
def check(rid, ev=None):   # → (Grund oder "", Zustand)
    if not isinstance(rid, str) or not ROOMRE.fullmatch(rid): return "id", None
    if EXCL is None: return "ausschluss", None
    if rid in EXCL: return "18", None
    if SITE is not None and SITE.get(rid) is not True: return "webseite", None
    ev = ev if ev is not None else state(rid)
    if ev is None or ("m.room.create", "") not in ev: return "unlesbar", None
    if cont(ev, "m.room.create").get("type") == "m.space": return "space", ev
    if dom(ev[("m.room.create", "")].get("sender", "")) != SN: return "fremd", ev
    if any(t == FLAG for (t, k) in ev): return "18", ev
    if any(t == "m.space.parent" and k in EXCL for (t, k) in ev): return "18", ev
    if cont(ev, "m.room.encryption").get("algorithm"): return "e2e", ev
    s, j = adm("GET", "/_synapse/admin/v1/rooms/%s/block" % q(rid))
    if s != 200 or j.get("block") is not False: return "blockiert", ev
    return "", ev
def gn_room(ev): return (ev or {}).get(("m.room.create", ""), {}).get("sender") == GN
def set_level(rid, uid, lvl):
    ev = state(rid); pl = dict(cont(ev, "m.room.power_levels")); users = dict(pl.get("users") or {})
    if lvl is None:
        if uid not in users: return True
        users.pop(uid)
    else:
        if isinstance(users.get(uid), int) and users[uid] >= lvl: return True
        users[uid] = lvl
    pl["users"] = users
    s, _ = adm("PUT", "/_matrix/client/v3/rooms/%s/state/m.room.power_levels/" % q(rid), pl)
    return s == 200
def need_level(rid):
    ev = state(rid); pl = cont(ev, "m.room.power_levels"); evs = pl.get("events") or {}
    n = lambda v, d: v if isinstance(v, int) and not isinstance(v, bool) else d
    own = n((pl.get("users") or {}).get(GN), 100)
    return min(max(50, n(pl.get("state_default"), 50), n(evs.get("m.bridge"), 0), n(evs.get("uk.half-shot.bridge"), 0)), own)
def send(rid, body, notice=False):
    s, j = adm("PUT", "/_matrix/client/v3/rooms/%s/send/m.room.message/gnb%s" % (q(rid), secrets.token_hex(8)), {"msgtype": "m.notice" if notice else "m.text", "body": body})
    return j.get("event_id") if s == 200 else None
def reply(rid, eid, bot, wait):
    end = time.time() + wait
    while True:
        s, j = adm("GET", "/_matrix/client/v3/rooms/%s/messages?dir=b&limit=30" % q(rid))
        got = []
        if s == 200:
            for e in j.get("chunk", []):
                if e.get("event_id") == eid: break
                if e.get("sender") == bot and e.get("type") == "m.room.message": got.append(str((e.get("content") or {}).get("body", "")))
        if got: return got[-1]
        if time.time() >= end: return None
        time.sleep(1)
def cleanup(br, rid):   # Brücken-Bot + Geister verlassen den Raum (über den Appservice – braucht die Brücke nicht)
    ev = state(rid) or {}; n = 0; bad = 0
    for (t, k), e in sorted(ev.items(), key=lambda x: str(x[0])):
        if t == "m.room.member" and in_ns(br, k) and (e.get("content") or {}).get("membership") in ("join", "invite", "knock"):
            s, _ = asc(br, "POST", "/_matrix/client/v3/rooms/%s/leave" % q(rid), k, {})
            if s == 200: n += 1
            else: bad += 1
    if not ev:   # Zustand nicht lesbar: wenigstens der Bot geht
        s, _ = asc(br, "POST", "/_matrix/client/v3/rooms/%s/leave" % q(rid), br["bot"], {}); n += 1 if s == 200 else 0
    return n, bad
def gn_leave(rid):
    ev = state(rid)
    if ev is None or gn_room(ev) or rid in (EXCL or set()) or memb(ev, GN) != "join": return
    set_level(rid, GN, None)
    adm("POST", "/_matrix/client/v3/rooms/%s/leave" % q(rid), {})
def trennen(br, rid, gn_joined, still, grund):
    ev = state(rid); excl = rid in (EXCL or set()) or gn_room(ev)
    if ev is not None and memb(ev, GN) == "join" and not excl and not still:
        eid = send(rid, br["prefix"] + " unbridge")
        if eid: reply(rid, eid, br["bot"], WAIT / 3)
    n, bad = cleanup(br, rid)
    ev = state(rid)
    if ev is not None and memb(ev, GN) == "join" and not excl:
        set_level(rid, br["bot"], None)
        adm("PUT", "/_matrix/client/v3/rooms/%s/state/%s/%s" % (q(rid), q(MARK), q(br["name"])), {})
        send(rid, "🔗 Verbindung zu %s getrennt%s – Nachrichten aus diesem Raum gehen nicht mehr nach außen." % (br["label"], (" (" + grund + ")") if grund else ""), True)
        if gn_joined: gn_leave(rid)
    return n, bad
if cmd == "pruefen":
    why, ev = check(inp["room"])
    out({"ok": why == "", "grund": why, "name": clean(cont(ev, "m.room.name").get("name", "")) if ev else ""}); sys.exit(0 if why == "" else 1)
elif cmd == "verbinden":
    br, rid = inp["br"], inp["room"]
    why, ev = check(rid)
    if why: out({"ok": False, "grund": why}); sys.exit(1)
    if any(t == MARK and (e.get("content") or {}) for (t, k), e in ev.items()): out({"ok": False, "grund": "schon"}); sys.exit(1)
    joined = False
    def fail(g, text=""):
        cleanup(br, rid); set_level(rid, br["bot"], None)
        if joined: gn_leave(rid)
        out({"ok": False, "grund": g, "text": clean(text)}); sys.exit(1)
    if memb(ev, GN) != "join":
        s, _ = adm("POST", "/_synapse/admin/v1/rooms/%s/make_room_admin" % q(rid), {"user_id": GN})
        if s != 200: out({"ok": False, "grund": "admin", "text": "make_room_admin %d" % s}); sys.exit(1)
        if memb(state(rid), GN) != "join":
            s, _ = adm("POST", "/_matrix/client/v3/join/%s" % q(rid), {})
            if s != 200: out({"ok": False, "grund": "beitritt", "text": "join %d" % s}); sys.exit(1)
        joined = True
    if memb(state(rid), br["bot"]) != "join":
        if memb(state(rid), br["bot"]) != "invite":
            s, _ = adm("POST", "/_matrix/client/v3/rooms/%s/invite" % q(rid), {"user_id": br["bot"]})
            if s != 200: fail("einladen", "invite %d" % s)
        s, _ = asc(br, "POST", "/_matrix/client/v3/join/%s" % q(rid), br["bot"], {})
        if s != 200: fail("bot", "join %d" % s)
    if not set_level(rid, br["bot"], need_level(rid)): fail("rechte")
    eid = send(rid, "%s bridge %s" % (br["prefix"], br["remote"]))
    r = reply(rid, eid, br["bot"], WAIT) if eid else None
    if not r or not any(p in r for p in br["ok_bridge"]): fail("bruecke", r or "keine Antwort der Brücke")
    eid = send(rid, "%s %s" % (br["prefix"], br["relay"]))
    r2 = reply(rid, eid, br["bot"], WAIT) if eid else None
    if not r2 or not any(p in r2 for p in br["ok_relay"]):
        e2 = send(rid, br["prefix"] + " unbridge")
        if e2: reply(rid, e2, br["bot"], WAIT / 3)
        fail("relay", r2 or "keine Antwort der Brücke")
    adm("PUT", "/_matrix/client/v3/rooms/%s/state/%s/%s" % (q(rid), q(MARK), q(br["name"])),
        {"v": 1, "bridge": br["name"], "remote": br["remote"], "e2e": False, "extern": br["label"], "since": int(time.time())})
    send(rid, br["notice"], True)
    out({"ok": True, "name": clean(cont(ev, "m.room.name").get("name", "")), "gn_joined": joined})
elif cmd == "trennen":
    n, bad = trennen(inp["br"], inp["room"], bool(inp.get("gn_joined")), bool(inp.get("still")), str(inp.get("grund", ""))[:80])
    out({"ok": bad == 0, "entfernt": n}); sys.exit(0 if bad == 0 else 1)
elif cmd == "wache":
    rep = {"verstoss": [], "ok": [], "fremd": 0, "geloescht": 0, "nachsorge": 0, "fehler": []}
    brs = inp["brs"]; linked = {}
    for L in inp.get("links", []):
        br = brs.get(L.get("bridge"))
        if not br: continue
        linked.setdefault(L["bridge"], set()).add(L["room"])
        why, _ = check(L["room"])
        if why in ("", "unlesbar", "ausschluss"):
            (rep["ok"] if why == "" else rep["fehler"]).append(L["room"] if why == "" else "Raum %s nicht prüfbar (%s)" % (L["room"][:40], why)); continue
        n, bad = trennen(br, L["room"], bool(L.get("gn_joined")), L["room"] in EXCL, {"18": "🔞-Raum", "e2e": "Raum ist jetzt verschlüsselt", "space": "Space", "fremd": "fremder Raum",
                         "webseite": "von der Webseite gesperrt", "blockiert": "Raum blockiert", "id": "ungültig"}.get(why, why))
        rep["verstoss"].append({"bridge": L["bridge"], "room": L["room"], "grund": why})
        if bad: rep["fehler"].append("Raum %s: %d Brücken-Konto(en) nicht entfernt" % (L["room"][:40], bad))
    for name, br in sorted(brs.items()):
        s, j = asc(br, "GET", "/_matrix/client/v3/joined_rooms", br["bot"])
        if s != 200: rep["fehler"].append("%s: Räume des Brücken-Bots nicht lesbar (%d)" % (name, s)); continue
        for rid in j.get("joined_rooms", []):
            if not isinstance(rid, str) or rid in linked.get(name, set()): continue
            ev = state(rid)
            if ev is not None and ev.get(("m.room.create", ""), {}).get("sender") == br["bot"] and rid not in (EXCL or set()):
                s, _ = adm("DELETE", "/_synapse/admin/v2/rooms/%s" % q(rid), {"purge": True, "block": False, "message": "Nur ausdrücklich verbundene Räume werden überbrückt."})
                if s == 200: rep["geloescht"] += 1
                else: rep["fehler"].append("Raum der Brücke nicht gelöscht (%d)" % s)
            else:
                cleanup(br, rid); rep["fremd"] += 1
                if rid in (EXCL or set()): rep["verstoss"].append({"bridge": name, "room": rid, "grund": "18"})
        for N in inp.get("nachsorge", []):   # getrennte Räume: Geister träten bei öffentlichen Räumen sonst wieder bei, wenn die Brücke ihr Portal noch kennt
            if not isinstance(N, dict) or N.get("bridge") != name or not isinstance(N.get("room"), str) or N["room"] in linked.get(name, set()) or N["room"] in (EXCL or set()): continue
            ev = state(N["room"])
            if ev and any(t == "m.room.member" and in_ns(br, k) and (e.get("content") or {}).get("membership") in ("join", "invite", "knock") for (t, k), e in ev.items()):
                cleanup(br, N["room"]); rep["nachsorge"] += 1
                rep["fehler"].append("Raum %s: %s-Konten nach dem Trennen wieder im Raum – entfernt (Portal der Brücke prüfen: ghostnode matrix bruecke logs %s)" % (N["room"][:40], name, name))
        for rid in sorted(EXCL or set()):   # 🔞-Räume: kein Konto einer Brücke, auch nicht eingeladen
            ev = state(rid)
            if ev and any(t == "m.room.member" and in_ns(br, k) and (e.get("content") or {}).get("membership") in ("join", "invite", "knock") for (t, k), e in ev.items()):
                cleanup(br, rid); rep["verstoss"].append({"bridge": name, "room": rid, "grund": "18"})
    out(rep)
elif cmd in ("login_discord", "login_telegram", "abmelden", "login_stand"):
    P, S, U = inp["prov"], inp["secret"], inp["user"]
    uq = "user_id=" + q(U)
    if cmd == "login_discord":
        s, j = http(P, "POST", "/_matrix/provision/v1/login/token?" + uq, S, {"token": "Bot " + inp["token"]}, 60)
        if s == 200 and j.get("success"): out({"ok": True, "id": str(j.get("id", ""))[:24], "name": clean(j.get("username", ""))[:40]})
        else: out({"ok": False, "grund": "schon" if s == 409 else "abgelehnt", "status": s}); sys.exit(1)
    elif cmd == "login_telegram":
        s, j = http(P, "POST", "/_matrix/provision/v3/login/start/bot?" + uq, S, {}, 60)
        if s != 200 or j.get("type") != "user_input" or not j.get("login_id"): out({"ok": False, "grund": "start", "status": s}); sys.exit(1)
        fid = ((j.get("user_input") or {}).get("fields") or [{}])[0].get("id", "fi.mau.telegram.login.bot_token")
        s, k = http(P, "POST", "/_matrix/provision/v3/login/step/%s/%s/user_input?txn_id=%s&%s" % (q(j["login_id"]), q(j.get("step_id", "")), q(j.get("txn_id", "")), uq), S, {fid: inp["token"]}, 120)
        lid = str(((k.get("complete") or {}).get("user_login_id")) or "")
        if s == 200 and k.get("type") == "complete" and re.fullmatch(r"[0-9]{1,20}", lid): out({"ok": True, "id": lid, "name": lid})
        else: out({"ok": False, "grund": "abgelehnt", "status": s}); sys.exit(1)
    elif cmd == "abmelden":
        if inp["name"] == "discord": s, _ = http(P, "POST", "/_matrix/provision/v1/logout?" + uq, S, {})
        else: s, _ = http(P, "POST", "/_matrix/provision/v3/logout/all?" + uq, S, {})
        out({"ok": s == 200}); sys.exit(0 if s == 200 else 1)
    else:
        if inp["name"] == "discord":
            s, j = http(P, "GET", "/_matrix/provision/v1/ping?" + uq, S); d = j.get("discord") or {}
            out({"ok": s == 200, "login": bool(d.get("logged_in")), "verbunden": bool(d.get("connected"))})
        else:
            s, j = http(P, "GET", "/_matrix/provision/v3/logins?" + uq, S)
            out({"ok": s == 200, "login": bool(j.get("login_ids")), "verbunden": bool(j.get("login_ids"))})
else: sys.exit(2)'
mxb_py() { python3 -I -c "$MXB_PY" "$@"; }   # mxb_py BEFEHL < JSON (Tokens nur auf stdin)
mxb_res() { sed -n 's/^GNBR=//p' | tail -1; }
mxb_jget() { python3 -I -c 'import json,sys; v=json.loads(sys.argv[1]).get(sys.argv[2]); print("1" if v is True else "0" if v is False else "" if v is None else v)' "$1" "$2" 2>/dev/null; }

# ---- Ausschluss: Datei des 🔞-Abgleichs (mx_bridge_ok) + Liste der Webseite
mxb_excl_json() {   # → JSON-Liste der ausgeschlossenen Raum-IDs; Rückgabe 1 = nicht lesbar (dann gilt: nichts darf verbunden sein)
    [ -f "$MX_EXCLUDE" ] && [ ! -L "$MX_EXCLUDE" ] || return 1
    python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); assert j.get("v")==1 and isinstance(j.get("rooms"),list) and all(isinstance(x,str) and x.startswith("!") for x in j["rooms"]); print(json.dumps(j["rooms"]))' "$MX_EXCLUDE" 2>/dev/null
}
mxb_site_json() {   # mxb_site_json RAUM… → {"!raum": true|false} von der Webseite (mx_bridge_allowed) oder leer (Webseite nicht hier/nicht lesbar)
    want web && [ -f "$WEB_DIR/$MX_TOOL" ] || return 1
    local out
    out=$(mx_web timeout 30 php "$WEB_DIR/$MX_TOOL" bruecke-pruefen "$@" 2>/dev/null) || return 1
    printf '%s' "$out" | python3 -I -c 'import json,sys
j=json.load(sys.stdin); assert j.get("v")==1 and isinstance(j.get("erlaubt"),dict)
print(json.dumps({k: v is True for k, v in j["erlaubt"].items() if isinstance(k, str)}))' 2>/dev/null
}

# ---- verbundene Räume ($MXB_LINKS, 0600)
mxb_links() { local s; s=$(cat "$MXB_LINKS" 2>/dev/null) || s='{}'; python3 -I -c 'import json,sys,time
try: d=json.loads(sys.argv[1])
except Exception: d={}
L=[x for x in (d.get("links") or []) if isinstance(x,dict) and x.get("bridge") in ("discord","telegram") and isinstance(x.get("room"),str)]
N=[x for x in (d.get("nachsorge") or []) if isinstance(x,dict) and x.get("bridge") in ("discord","telegram") and isinstance(x.get("room"),str) and isinstance(x.get("since"),int) and x["since"] > time.time() - 30 * 86400][-100:]
print(json.dumps({"v":1,"links":L,"entfernt":[x for x in (d.get("entfernt") or []) if isinstance(x,dict)][-20:],"nachsorge":N}))' "$s"; }
mxb_links_put() { install -d -m 0700 "$(dirname "$MXB_LINKS")"; printf '%s\n' "$1" | mx_strip_write "$MXB_LINKS" 600; }
mxb_link_find() { python3 -I -c 'import json,sys; d=json.loads(sys.argv[1]); m=[x for x in d["links"] if x["room"]==sys.argv[2] and (not sys.argv[3] or x["bridge"]==sys.argv[3])]; print(json.dumps(m[0]) if m else "")' "$(mxb_links)" "$1" "${2:-}"; }

mxb_br_json() {   # mxb_br_json NAME [FERN] – Angaben einer Brücke für das Python (mit as_token: nur über die Umgebung an python → stdin)
    local n=$1 notice
    notice="🔗 Dieser Raum ist mit $(mxb_p "$n" label) verbunden – keine Ende-zu-Ende-Verschlüsselung; $(mxb_p "$n" anbieter). Was hier geschrieben wird, geht an $(mxb_p "$n" label) (Name vorn). Eingerichtet von der Server-Verwaltung."
    MX_J_N=$n MX_J_L="$(mxb_p "$n" label)" MX_J_AS="$(mxb_secret "$n" AS)" MX_J_BOT="$(mxb_bot_id "$n")" MX_J_NS="$(mxb_ns_re "$n" | sed 's/^\^//; s/\$$//')" \
    MX_J_PF="$(mxb_p "$n" prefix)" MX_J_RM="${2:-}" MX_J_NO="$notice" python3 -I -c 'import json,os
e=os.environ; n=e["MX_J_N"]
print(json.dumps({"name": n, "label": e["MX_J_L"], "as": e["MX_J_AS"], "bot": e["MX_J_BOT"], "ns": e["MX_J_NS"], "prefix": e["MX_J_PF"], "remote": e["MX_J_RM"],
    "relay": "set-relay --create GhostChat" if n == "discord" else "set-relay",
    "ok_bridge": ["Room successfully bridged"] if n == "discord" else ["Successfully plumbed"],
    "ok_relay": ["Saved webhook"] if n == "discord" else ["will now be relayed"], "notice": e["MX_J_NO"]}, ensure_ascii=False))'
}
mxb_call() {   # mxb_call BEFEHL [JSON-Zusatz] – Grund-Eingaben (Basis, gnsystem-Token, Ausschluss, Webseite) + Zusatz → stdout: Ergebnis-JSON
    local cmd=$1 extra=${2:-'{}'}
    MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_SN=$MX_SERVER_NAME MX_J_GN=$(mxb_gn_id) MX_J_X=${MXB_EXCL:-null} MX_J_S=${MXB_SITE:-null} \
    MX_J_W=${MXB_ANTWORT_WAIT:-30} MX_J_E=$extra python3 -I -c 'import json,os
e=os.environ; d={"base": e["MX_J_B"], "token": e["MX_J_T"], "sn": e["MX_J_SN"], "gn": e["MX_J_GN"], "excl": json.loads(e["MX_J_X"]), "site": json.loads(e["MX_J_S"]), "wait": float(e["MX_J_W"])}
d.update(json.loads(e["MX_J_E"])); print(json.dumps(d))' | mxb_py "$cmd" 2>>"$MX_LOG" | mxb_res
}
mxb_grund_text() {
    case "$1" in
        18) echo "🔞-Raum (Ausschluss-Liste, Markierung dev.ghostnode-labs.adult oder im 🔞-Space) – nie mit einer Brücke" ;;
        e2e) echo "Raum ist Ende-zu-Ende-verschlüsselt – eine Brücke müsste mitlesen; nur unverschlüsselte Räume (neuen Raum ohne Verschlüsselung anlegen)" ;;
        space) echo "das ist ein Space – nur einzelne Räume" ;;
        fremd) echo "Raum gehört nicht zu diesem Server" ;;
        webseite) echo "die Webseite erlaubt diesen Raum nicht (🔞-Liste) oder war nicht erreichbar" ;;
        ausschluss) echo "Ausschluss-Liste der 🔞-Räume nicht lesbar ($MX_EXCLUDE) – erst ghostnode matrix strip sync" ;;
        blockiert) echo "Raum ist auf dem Server blockiert" ;;
        unlesbar) echo "Raum nicht gefunden bzw. Zustand nicht lesbar (Raum-ID prüfen, läuft Synapse?)" ;;
        id) echo "ungültige Raum-ID (Form !… – in Element: Raumeinstellungen → Erweitert)" ;;
        schon) echo "Raum ist schon mit einer Brücke verbunden" ;;
        admin|beitritt) echo "System-Konto kam nicht in den Raum" ;;
        einladen|bot) echo "Brücken-Bot kam nicht in den Raum" ;;
        rechte) echo "Rechte des Brücken-Bots im Raum nicht gesetzt" ;;
        bruecke) echo "Brücke hat abgelehnt" ;;
        relay) echo "Weiterleitung (Relay) nicht eingerichtet – Verbindung zurückgenommen" ;;
        *) echo "$1" ;;
    esac
}

# ---- Befehle
mxb_ready() {   # mxb_ready NAME – Brücke an, läuft, kein Not-Aus
    mxb_on "$1" || die "$(mxb_p "$1" label)-Brücke ist aus – zuerst: ghostnode matrix bruecke $1 an"
    [ -f "$MX_HOME/bruecke-panik" ] && die "Not-Aus der Webseite ist an – Brücken sind angehalten."
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || die "GhostChat hat kein System-Konto (ghostnode matrix install)."
    return 0
}
mxb_remote_ok() {   # mxb_remote_ok NAME WERT → Kennung für den Befehl „bridge“ auf stdout
    case "$1" in
        discord) [[ "$2" =~ ^[0-9]{15,21}$ ]] && echo "$2" ;;
        telegram) if [[ "$2" =~ ^-100([0-9]{5,15})$ ]]; then echo "channel:${BASH_REMATCH[1]}"
                  elif [[ "$2" =~ ^-([0-9]{1,15})$ ]]; then echo "chat:${BASH_REMATCH[1]}"
                  elif [[ "$2" =~ ^(channel|chat):[0-9]{1,15}$ ]]; then echo "$2"; else return 1; fi ;;
        *) return 1 ;;
    esac
}
mxb_room_ok() { [[ "${1:-}" =~ ^!([A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(:[0-9]{1,5})?)$ ]] && [ "${#1}" -le 255 ]; }
mxb_check_env() {   # setzt MXB_EXCL / MXB_SITE für mxb_call (Verbinden: beides Pflicht, sofern die Webseite hier läuft)
    MXB_EXCL=$(mxb_excl_json) || MXB_EXCL=""
    MXB_SITE=$(mxb_site_json "$@") || MXB_SITE=""
    if want web && [ -f "$WEB_DIR/$MX_TOOL" ] && [ -z "$MXB_SITE" ]; then MXB_SITE='{}'; fi   # Webseite hier, aber keine Antwort → alles gesperrt
    MXB_EXCL=${MXB_EXCL:-null}; MXB_SITE=${MXB_SITE:-null}
}
mxb_an() {
    local n=$1 v ex
    mx_installed || die "GhostChat ist nicht eingerichtet – zuerst: ghostnode matrix install"
    mxb_pins_ok || die "Brücken-Stand nicht fest eingetragen (siehe oben) – nichts eingeschaltet."
    [ -f "$MX_HOME/bruecke-panik" ] && die "Not-Aus der Webseite ist an – Brücken bleiben aus."
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || die "GhostChat hat kein System-Konto (ghostnode matrix install)."
    ex=$(mxb_bot_frei "$n") || die "Konto $(mxb_bot_id "$n") oder ein Konto im Namensraum $(mxb_p "$n" ghost) gibt es schon (nicht von der Brücke) bzw. nicht prüfbar – Brücke nicht eingeschaltet."
    step "🔗 GhostChat ↔ $(mxb_p "$n" label): einschalten (Relay-Bot, nur ausdrücklich verbundene Räume)"
    mxb_env_ensure "$n"
    v=MXB_$(mxb_up "$n")_ON; printf -v "$v" 1
    v=MXB_$(mxb_up "$n")_RUN; [ -n "${!v:-}" ] || printf -v "$v" '%s' "$(mxb_image "$n")"
    mxb_save
    mxb_files "$n" || die "Einstellungen der Brücke nicht geschrieben."
    mx_files   # homeserver.yaml (Registrierung) + Compose (Dienst)
    mx_log mx_dc up -d db || die "Datenbank von GhostChat startet nicht – Protokoll: $MX_LOG"
    mx_log mx_dc exec -T db pg_isready -U "$MX_DB_USER" >/dev/null 2>&1 || sleep 3
    mxb_db "$n" || die "Datenbank der Brücke nicht angelegt (Protokoll: $MX_LOG)."
    mx_log mx_dc up -d --remove-orphans || die "GhostChat startet nicht – Protokoll: $MX_LOG"
    [ "${MX_HS_CHANGED:-0}" = 1 ] && { mx_log mx_dc restart synapse || true; }   # Synapse liest Appservices nur beim Start
    [ "${MXB_CHANGED:-0}" = 1 ] && { mx_log mx_dc restart "$(mxb_p "$n" svc)" || true; }
    mxb_units; mxb_hook
    if mxb_healthy "$n"; then ok "$(mxb_p "$n" label)-Brücke läuft ($(mxb_run_image "$n" | sed 's/@.*//'))"; else warn "$(mxb_p "$n" label)-Brücke antwortet (noch) nicht – ghostnode matrix bruecke status"; fi
    mxb_state || true
    echo "  Weiter: ghostnode matrix bruecke $n zugang   (Bot-Token verdeckt eingeben$([ "$n" = telegram ] && echo ', dazu api_id/api_hash'))"
}
mxb_bot_frei() {   # Bot-Name UND Namensraum der Geister dürfen kein echtes Konto sein (sonst handelte der Appservice für einen Menschen – exklusiv
    #                    sperrt Synapse nur NEUE Konten; ein schon bestehendes „discord_…“/„telegram_…“ der Webseite gehörte sonst der Brücke)
    local out
    out=$(MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_U=$(mxb_bot_id "$1") MX_J_A=$(mxb_p "$1" as_id) MX_J_NS=$(mxb_ns_re "$1") MX_J_P="$1_" python3 -I -c 'import json,os,re,urllib.request,urllib.parse,urllib.error
e=os.environ; op=urllib.request.build_opener(urllib.request.ProxyHandler({}))
def get(p):
    r=urllib.request.Request(e["MX_J_B"]+p); r.add_header("Authorization","Bearer "+e["MX_J_T"])
    try: return 200, json.loads(op.open(r,timeout=20).read().decode() or "{}")
    except urllib.error.HTTPError as x: return x.code, {}
    except Exception: return 0, {}
def mine(uid):   # → "frei" (gibt es nicht oder gehört dem Appservice) / "belegt" / "fehler"
    s, d = get("/_synapse/admin/v2/users/"+urllib.parse.quote(uid,safe=""))
    return "frei" if s == 404 or (s == 200 and d.get("appservice_id") == e["MX_J_A"]) else "belegt" if s == 200 else "fehler"
res = mine(e["MX_J_U"]); frm = "0"
for _ in range(50):   # Konten mit „<name>_“ im Namen (Admin-API, seitenweise) → im Namensraum? dann muss es dem Appservice gehören
    if res != "frei": break
    s, d = get("/_synapse/admin/v2/users?guests=false&limit=500&from=%s&name=%s" % (urllib.parse.quote(frm), urllib.parse.quote(e["MX_J_P"])))
    if s != 200 or not isinstance(d.get("users"), list): res = "fehler"; break
    for u in d["users"]:
        uid = u.get("name") if isinstance(u, dict) else None
        if isinstance(uid, str) and re.fullmatch(e["MX_J_NS"], uid): res = mine(uid)
        if res != "frei": break
    frm = d.get("next_token")
    if frm is None: break
    frm = str(frm)
else: res = "fehler"
print(res)' 2>/dev/null)
    [ "$out" = frei ]
}
mxb_aus() {
    local n=$1 v L r
    mxb_on "$n" || { ok "$(mxb_p "$n" label)-Brücke ist schon aus."; return 0; }
    step "🔗 GhostChat ↔ $(mxb_p "$n" label): ausschalten (alle Räume trennen, Dienst + Appservice weg – Anmeldung und Datenbank bleiben)"
    mxb_check_env
    local rooms=(); mapfile -t rooms < <(python3 -I -c 'import json,sys; [print(x["room"]) for x in json.loads(sys.argv[1])["links"] if x["bridge"]==sys.argv[2]]' "$(mxb_links)" "$n")
    for r in "${rooms[@]}"; do
        L=$(mxb_link_find "$r" "$n"); mxb_trennen_eins "$n" "$r" "$(mxb_jget "$L" gn_joined)" "Brücke ausgeschaltet" || warn "Raum $r: nicht sauber getrennt (Brücken-Konten bleiben evtl. – nächster Lauf der Wache)."
    done
    v=MXB_$(mxb_up "$n")_ON; printf -v "$v" 0; mxb_save
    rm -f "$MX_DATA/synapse/appservices/$n.yaml"
    mx_files
    mx_log mx_dc up -d --remove-orphans || warn "Compose nicht übernommen – Protokoll: $MX_LOG"
    [ "${MX_HS_CHANGED:-0}" = 1 ] && { mx_log mx_dc restart synapse || true; }
    mxb_state || true
    ok "$(mxb_p "$n" label)-Brücke aus (Anmeldung + Datenbank bleiben – wieder an: ghostnode matrix bruecke $n an)"
}
mxb_zugang() {   # Bot-Token (Telegram: + api_id/api_hash) verdeckt lesen → Anmeldung über die Bereitstellungs-Schnittstelle (nur 127.0.0.1)
    local n=$1 tok id hash out
    mxb_ready "$n"
    [ -t 0 ] || die "Nur im Terminal (verdeckte Eingabe) – Tokens nie als Argument, nie über die Webseite."
    if [ "$n" = telegram ]; then
        echo "  Telegram braucht eine eigene App (api_id + api_hash) von https://my.telegram.org/apps (einmal mit einem Telegram-Konto der Besitzerin)"
        echo "  und einen EIGENEN Bot von @BotFather – nicht den Bot des Social-Bots: die Brücke meldet den Bot bei der Bot-API ab."
        read -r -p "  api_id (Zahl): " id
        [[ "$id" =~ ^[1-9][0-9]{3,11}$ ]] || die "api_id ist eine Zahl (4–12 Stellen)."
        read -rs -p "  api_hash (Eingabe unsichtbar): " hash; echo
        [[ "$hash" =~ ^[0-9a-f]{32}$ ]] || { hash=""; die "api_hash hat 32 Hex-Zeichen."; }
        mxb_env_set MXB_TELEGRAM_API_ID="$id" MXB_TELEGRAM_API_HASH="$hash"; hash=""
        mxb_files telegram || die "Einstellungen der Brücke nicht geschrieben."
        mx_log mx_dc restart "$(mxb_p telegram svc)" || true
        mxb_healthy telegram || die "Telegram-Brücke antwortet nicht – ghostnode matrix bruecke status"
        read -rs -p "  Bot-Token von @BotFather (Eingabe unsichtbar): " tok; echo
        [[ "$tok" =~ ^[0-9]{5,15}:[A-Za-z0-9_-]{35}$ ]] || { tok=""; die "Das sieht nicht wie ein Bot-Token aus (123456789:AA…)."; }
    else
        echo "  Discord: EIGENE Bot-Anwendung (https://discord.com/developers/applications – nicht der GhostNode-Bot), „Message Content Intent“ an;"
        echo "  Bot mit den Rechten Kanäle ansehen, Nachrichten lesen/senden, Webhooks verwalten, Dateien anhängen in den Discord-Server einladen."
        read -rs -p "  Discord-Bot-Token (Eingabe unsichtbar): " tok; echo
        [[ "$tok" =~ ^[A-Za-z0-9_-]{20,40}\.[A-Za-z0-9_-]{4,10}\.[A-Za-z0-9_-]{20,80}$ ]] || { tok=""; die "Das sieht nicht wie ein Discord-Bot-Token aus."; }
    fi
    mxb_healthy "$n" || { tok=""; die "$(mxb_p "$n" label)-Brücke antwortet nicht – ghostnode matrix bruecke status"; }
    out=$(MX_J_P="${MXB_PROV_BASE:-http://127.0.0.1:$(mxb_p "$n" hostport)}" MX_J_S="$(mxb_secret "$n" PROV)" MX_J_U="$(mxb_gn_id)" MX_J_T=$tok python3 -I -c 'import json,os
e=os.environ; print(json.dumps({"prov": e["MX_J_P"], "secret": e["MX_J_S"], "user": e["MX_J_U"], "token": e["MX_J_T"]}))' | mxb_py "login_$n" 2>>"$MX_LOG" | mxb_res)
    tok=""
    if [ "$(mxb_jget "$out" ok)" = 1 ]; then
        printf -v "MXB_$(mxb_up "$n")_LOGIN" '%s' "$(mxb_jget "$out" name | tr -cd 'A-Za-z0-9._@#-' | cut -c1-64)"; mxb_save; mxb_state || true
        ok "$(mxb_p "$n" label)-Brücke angemeldet als Bot $(mxb_jget "$out" name) (Token nur in der Datenbank der Brücke)"
        echo "  Verbinden: ghostnode matrix bruecke $n verbinden '!RAUM-ID' $([ "$n" = discord ] && echo KANAL-ID || echo CHAT-ID)"
    elif [ "$(mxb_jget "$out" grund)" = schon ]; then die "Schon angemeldet – neu: ghostnode matrix bruecke $n abmelden, dann zugang."
    else die "Anmeldung abgelehnt (Token falsch? Telegram: api_id/api_hash?) – Protokoll der Brücke: ghostnode matrix bruecke logs $n"; fi
}
mxb_abmelden() {
    local n=$1 out
    mxb_ready "$n"
    out=$(MX_J_P="${MXB_PROV_BASE:-http://127.0.0.1:$(mxb_p "$n" hostport)}" MX_J_S="$(mxb_secret "$n" PROV)" MX_J_U="$(mxb_gn_id)" MX_J_N=$n python3 -I -c 'import json,os
e=os.environ; print(json.dumps({"prov": e["MX_J_P"], "secret": e["MX_J_S"], "user": e["MX_J_U"], "name": e["MX_J_N"]}))' | mxb_py abmelden 2>>"$MX_LOG" | mxb_res)
    [ "$(mxb_jget "$out" ok)" = 1 ] || die "Abmelden fehlgeschlagen – läuft die Brücke?"
    printf -v "MXB_$(mxb_up "$n")_LOGIN" '%s' ""; mxb_save; mxb_state || true
    ok "$(mxb_p "$n" label)-Bot abgemeldet (verbundene Räume leiten nichts mehr weiter, bis wieder: ghostnode matrix bruecke $n zugang)"
}
mxb_verbinden() {   # mxb_verbinden NAME RAUM FERN
    local n=$1 room=$2 remote out
    mxb_ready "$n"
    mxb_room_ok "$room" || die "Ungültige Raum-ID „$(printf '%s' "$room" | tr -cd '[:alnum:]!:._-' | cut -c1-60)“ – Form !… (Element: Raumeinstellungen → Erweitert)."
    remote=$(mxb_remote_ok "$n" "${3:-}") || die "$([ "$n" = discord ] && echo 'Discord-Kanal-ID: 15–21 Ziffern (Entwicklermodus → Rechtsklick auf den Kanal → ID kopieren)' || echo 'Telegram-Chat-ID: -100… (Supergruppe), -… (Gruppe) oder channel:N/chat:N')."
    [ -z "$(mxb_link_find "$room")" ] || die "Raum ist schon verbunden – erst trennen: ghostnode matrix bruecke $(mxb_jget "$(mxb_link_find "$room")" bridge) trennen '$room'"
    mxb_check_env "$room"
    [ "$MXB_EXCL" != null ] || die "Nicht verbunden: $(mxb_grund_text ausschluss)"
    step "🔗 Raum $room ↔ $(mxb_p "$n" label) $remote"
    out=$(mxb_call verbinden "$(mxb_br_json "$n" "$remote" | python3 -I -c 'import json,sys; b=json.load(sys.stdin); print(json.dumps({"br": b, "room": sys.argv[1]}))' "$room")")
    if [ "$(mxb_jget "$out" ok)" != 1 ]; then
        local g; g=$(mxb_jget "$out" grund)
        die "Nicht verbunden: $(mxb_grund_text "${g:-fehler}")$([ -n "$(mxb_jget "$out" text)" ] && echo " – Brücke: $(mxb_jget "$out" text)")"
    fi
    mxb_links_put "$(python3 -I -c 'import json,sys,time; d=json.loads(sys.argv[1]); d["links"].append({"bridge": sys.argv[2], "room": sys.argv[3], "remote": sys.argv[4], "name": sys.argv[5][:80], "gn_joined": sys.argv[6] == "1", "since": int(time.time())})
d["nachsorge"]=[x for x in d["nachsorge"] if not (x["room"]==sys.argv[3] and x["bridge"]==sys.argv[2])]; print(json.dumps(d, ensure_ascii=False))' \
        "$(mxb_links)" "$n" "$room" "$remote" "$(mxb_jget "$out" name)" "$(mxb_jget "$out" gn_joined)")" || warn "Liste der verbundenen Räume nicht gespeichert ($MXB_LINKS)."
    mxb_state || true
    ok "Raum $room$([ -n "$(mxb_jget "$out" name)" ] && echo " („$(mxb_jget "$out" name)“)") ist mit $(mxb_p "$n" label) $remote verbunden (Hinweis im Raum gesendet; geprüft wird jede Minute)"
}
mxb_trennen_eins() {   # mxb_trennen_eins NAME RAUM GN_JOINED GRUND [still] – ohne die globale Prüfung; entfernt den Eintrag
    local n=$1 room=$2 out
    out=$(mxb_call trennen "$(mxb_br_json "$n" | python3 -I -c 'import json,sys; b=json.load(sys.stdin); print(json.dumps({"br": b, "room": sys.argv[1], "gn_joined": sys.argv[2] == "1", "grund": sys.argv[3], "still": sys.argv[4] == "1"}))' "$room" "${3:-0}" "${4:-}" "${5:-0}")")
    mxb_links_put "$(python3 -I -c 'import json,sys,time; d=json.loads(sys.argv[1]); d["links"]=[x for x in d["links"] if not (x["room"]==sys.argv[2] and x["bridge"]==sys.argv[3])]
d["nachsorge"]=[x for x in d["nachsorge"] if not (x["room"]==sys.argv[2] and x["bridge"]==sys.argv[3])][-99:]+[{"bridge": sys.argv[3], "room": sys.argv[2], "since": int(time.time())}]
print(json.dumps(d, ensure_ascii=False))' "$(mxb_links)" "$room" "$n")" || true
    [ "$(mxb_jget "$out" ok)" = 1 ]
}
mxb_trennen() {
    local n=$1 room=$2 L
    mxb_on "$n" || die "$(mxb_p "$n" label)-Brücke ist aus."
    mxb_room_ok "$room" || die "Ungültige Raum-ID."
    L=$(mxb_link_find "$room" "$n"); [ -n "$L" ] || die "Raum ist nicht mit $(mxb_p "$n" label) verbunden (ghostnode matrix bruecke status)."
    mxb_check_env
    if mxb_trennen_eins "$n" "$room" "$(mxb_jget "$L" gn_joined)" "von der Server-Verwaltung"; then ok "Raum $room von $(mxb_p "$n" label) getrennt (Brücken-Bot + Geister haben den Raum verlassen)"
    else warn "Raum $room: Eintrag entfernt, aber nicht alle Brücken-Konten verließen den Raum – die Wache versucht es jede Minute erneut."; fi
    mxb_state || true
}
mxb_pruefen() {
    local room=$1 out
    mxb_room_ok "$room" || die "Ungültige Raum-ID."
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || die "GhostChat hat kein System-Konto (ghostnode matrix install)."
    mxb_check_env "$room"
    out=$(mxb_call pruefen "$(python3 -I -c 'import json,sys; print(json.dumps({"room": sys.argv[1]}))' "$room")")
    if [ "$(mxb_jget "$out" ok)" = 1 ]; then ok "Raum $room$([ -n "$(mxb_jget "$out" name)" ] && echo " („$(mxb_jget "$out" name)“)") darf verbunden werden (unverschlüsselt, kein 🔞, dieser Server)"
    else local g; g=$(mxb_jget "$out" grund); warn "Raum $room darf NICHT verbunden werden: $(mxb_grund_text "${g:-unlesbar}")"; return 1; fi
}

# ---- Wache (jede Minute, Timer „bruecke“, eigene Sperre): Not-Aus, Ausschluss lesbar, 🔞/E2E/fremde Räume
mxb_panik_apply() {   # mxb_panik_apply 1|0
    local mark=$MX_HOME/bruecke-panik svcs
    mapfile -t svcs < <(mxb_svcs_on)
    if [ "$1" = 1 ]; then
        [ -f "$mark" ] && return 0
        install -d -m 0700 "$MX_HOME"; ( umask 077; date +%s > "$mark" )
        [ "${#svcs[@]}" -gt 0 ] && { mx_log mx_dc stop "${svcs[@]}" || true; mx_log mx_dc rm -f "${svcs[@]}" || true; }
        mxb_compose_write || true   # ohne Brücken – auch ein Neustart des Servers startet sie nicht
        warn "Not-Aus der Webseite: GhostChat-Brücken angehalten (nichts geht mehr nach Discord/Telegram)"
    elif [ -f "$mark" ]; then
        rm -f "$mark"; mxb_compose_write || true
        if [ ! -f "$MX_HOME/bruecke-halt" ] && [ "${#svcs[@]}" -gt 0 ]; then mx_log mx_dc up -d "${svcs[@]}" || true; fi
        ok "Not-Aus vorbei: GhostChat-Brücken laufen wieder$([ -f "$MX_HOME/bruecke-halt" ] && echo ' (aber angehalten: Ausschluss-Liste nicht lesbar)')"
    fi
}
mxb_halt_apply() {   # Ausschluss-Liste nicht lesbar → Brücken angehalten (Marke bruecke-halt), lesbar → wieder an
    local mark=$MX_HOME/bruecke-halt svcs
    mapfile -t svcs < <(mxb_svcs_on)
    if [ "$1" = 1 ]; then
        [ -f "$mark" ] && return 0
        install -d -m 0700 "$MX_HOME"; ( umask 077; date +%s > "$mark" )
        [ "${#svcs[@]}" -gt 0 ] && { mx_log mx_dc stop "${svcs[@]}" || true; mx_log mx_dc rm -f "${svcs[@]}" || true; }
        mxb_compose_write || true
        warn "GhostChat-Brücken angehalten: Ausschluss-Liste der 🔞-Räume nicht lesbar ($MX_EXCLUDE) – fail closed"
    elif [ -f "$mark" ]; then
        rm -f "$mark"; mxb_compose_write || true
        if [ ! -f "$MX_HOME/bruecke-panik" ] && [ "${#svcs[@]}" -gt 0 ]; then mx_log mx_dc up -d "${svcs[@]}" || true; fi
        ok "Ausschluss-Liste wieder lesbar: GhostChat-Brücken laufen wieder"
    fi
}
mxb_wache() {   # mxb_wache [auto]
    mx_installed || return 0
    mxb_load
    mxb_any_on || { [ -f "$MXB_STATE" ] && mxb_state; return 0; }
    local p out brs links nach rooms n
    if p=$(mx_panik_lesen 2>/dev/null); then mxb_panik_apply "$p"; fi   # unbekannt → nichts ändern (wie die Wache von GhostChat)
    if MXB_EXCL=$(mxb_excl_json); then mxb_halt_apply 0; else MXB_EXCL=null; mxb_halt_apply 1; fi
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || { mxb_state; return 0; }
    mapfile -t rooms < <(python3 -I -c 'import json,sys; [print(x["room"]) for x in json.loads(sys.argv[1])["links"]]' "$(mxb_links)")
    MXB_SITE=""; [ "${#rooms[@]}" -gt 0 ] && { MXB_SITE=$(mxb_site_json "${rooms[@]}") || MXB_SITE=""; }
    MXB_SITE=${MXB_SITE:-null}   # Webseite nicht lesbar → im Dauerlauf kein Grund zum Trennen (Datei + Zustand prüfen weiter)
    brs='{}'
    for n in "${MXB_NAMES[@]}"; do
        mxb_on "$n" && [[ "$(mxb_secret "$n" AS)" =~ ^[0-9a-f]{64}$ ]] || continue
        brs=$(python3 -I -c 'import json,sys; d=json.loads(sys.argv[1]); b=json.load(sys.stdin); d[b["name"]]=b; print(json.dumps(d, ensure_ascii=False))' "$brs" < <(mxb_br_json "$n"))
    done
    links=$(python3 -I -c 'import json,sys; print(json.dumps(json.loads(sys.argv[1])["links"]))' "$(mxb_links)")
    nach=$(python3 -I -c 'import json,sys; print(json.dumps(json.loads(sys.argv[1])["nachsorge"]))' "$(mxb_links)")
    out=$(MXB_ANTWORT_WAIT=${MXB_ANTWORT_WAIT:-6} mxb_call wache "$(MX_J_BR=$brs MX_J_LI=$links MX_J_NA=$nach python3 -I -c 'import json,os; e=os.environ; print(json.dumps({"brs": json.loads(e["MX_J_BR"]), "links": json.loads(e["MX_J_LI"]), "nachsorge": json.loads(e["MX_J_NA"])}))')")
    if [ -z "$out" ]; then [ "${1:-}" = auto ] || warn "Brücken-Wache: Prüfung fehlgeschlagen (läuft Synapse? Protokoll: $MX_LOG)."; mxb_state; return 1; fi
    # getrennte Räume aus der Liste nehmen (mit Grund, die letzten 20 bleiben für die Anzeige)
    mxb_links_put "$(python3 -I -c 'import json,sys,time; d=json.loads(sys.argv[1]); r=json.loads(sys.argv[2]); v={(x["bridge"],x["room"]):x["grund"] for x in r["verstoss"]}
d["entfernt"]=(d.get("entfernt") or [])+[{"bridge":x["bridge"],"room":x["room"],"grund":v[(x["bridge"],x["room"])],"time":int(time.time())} for x in d["links"] if (x["bridge"],x["room"]) in v]
d["nachsorge"]=[x for x in d["nachsorge"] if (x["bridge"],x["room"]) not in v]+[{"bridge":b,"room":r,"since":int(time.time())} for (b,r) in sorted(v) if (b,r) in {(x["bridge"],x["room"]) for x in d["links"]}]
d["nachsorge"]=d["nachsorge"][-100:]; d["links"]=[x for x in d["links"] if (x["bridge"],x["room"]) not in v]; d["entfernt"]=d["entfernt"][-20:]; print(json.dumps(d, ensure_ascii=False))' "$(mxb_links)" "$out")" || true
    python3 -I -c 'import json,sys; r=json.loads(sys.argv[1])
for x in r["verstoss"]: print("WARN 🔗 %s-Brücke aus Raum %s entfernt (%s)" % (x["bridge"], x["room"][:44], x["grund"]))
for f in r["fehler"]: print("WARN 🔗 " + f)' "$out" | while IFS= read -r l; do warn "${l#WARN }"; done
    MXB_LAST=$out mxb_state
    return 0
}
mxb_state() {   # Stand für die Zentrale (ohne Geheimnisse)
    install -d -m 0750 -o root -g "${APP_USER:-root}" "$(dirname "$MXB_STATE")" 2>/dev/null || true
    MX_J_L=$(mxb_links) MX_J_W=${MXB_LAST:-} python3 -I -c 'import json,os,sys,time
e=os.environ; a=sys.argv; d=json.loads(e["MX_J_L"])
try: w=json.loads(e["MX_J_W"]) if e["MX_J_W"] else {}
except Exception: w={}
br={}
for i, n in enumerate(("discord", "telegram")):
    on, run, pin, login = a[1+i*4:5+i*4]
    br[n]={"on": on == "1", "version": run.split("@")[0].rsplit(":",1)[-1] if run else "", "pinned": pin.split("@")[0].rsplit(":",1)[-1], "login": login != "", "bot": login}
print(json.dumps({"v": 1, "time": int(time.time()), "panik": a[9] == "1", "halt": a[10] == "1", "bridges": br,
    "links": [{"bridge": x["bridge"], "room": x["room"], "remote": str(x.get("remote", ""))[:40], "name": str(x.get("name", ""))[:80], "since": int(x.get("since", 0))} for x in d["links"]],
    "entfernt": d.get("entfernt", [])[-10:], "fehler": [str(f)[:160] for f in (w.get("fehler") or [])][:10]}, ensure_ascii=False))' \
        "${MXB_DISCORD_ON:-0}" "$(if mxb_on discord; then mxb_run_image discord; fi)" "$MXB_DISCORD_IMAGE" "${MXB_DISCORD_LOGIN:-}" \
        "${MXB_TELEGRAM_ON:-0}" "$(if mxb_on telegram; then mxb_run_image telegram; fi)" "$MXB_TELEGRAM_IMAGE" "${MXB_TELEGRAM_LOGIN:-}" \
        "$([ -f "$MX_HOME/bruecke-panik" ] && echo 1 || echo 0)" "$([ -f "$MX_HOME/bruecke-halt" ] && echo 1 || echo 0)" > "$MXB_STATE.tmp" || { rm -f "$MXB_STATE.tmp"; return 1; }
    chown root:"${APP_USER:-root}" "$MXB_STATE.tmp" 2>/dev/null || true; chmod 640 "$MXB_STATE.tmp"; mv -f "$MXB_STATE.tmp" "$MXB_STATE"
}
mxb_status() {
    mx_installed || { echo "💬 GhostChat ist nicht eingerichtet."; return 0; }
    mxb_load
    local n
    echo "🔗 GhostChat-Brücken (nur Relay-Bot, nur ausdrücklich verbundene Räume, nie 🔞, nie verschlüsselte Räume)"
    for n in "${MXB_NAMES[@]}"; do
        printf '  %-9s %s\n' "$(mxb_p "$n" label):" "$(mxb_on "$n" && echo "an · $(mxb_run_image "$n" | sed 's/@.*//; s/.*://') (fest: $(mxb_image "$n" | sed 's/@.*//; s/.*://')) · Bot: $(v=MXB_$(mxb_up "$n")_LOGIN; echo "${!v:-nicht angemeldet – zugang}")" || echo "aus – einschalten: ghostnode matrix bruecke $n an")"
    done
    echo "  Not-Aus:   $([ -f "$MX_HOME/bruecke-panik" ] && echo 'an – Brücken angehalten' || echo aus)$([ -f "$MX_HOME/bruecke-halt" ] && echo ' · ANGEHALTEN: Ausschluss-Liste nicht lesbar')"
    printf '  %-32s %s\n' ghostnode-matrix-bruecke.timer "$(is_active ghostnode-matrix-bruecke.timer && echo läuft || echo aus)"
    python3 -I -c 'import json,sys,time; d=json.loads(sys.argv[1])
for x in d["links"]: print("  verbunden: %s  %s ↔ %s %s" % (x["room"], ("„" + x.get("name","") + "“") if x.get("name") else "", x["bridge"], x.get("remote","")))
if not d["links"]: print("  verbunden: noch kein Raum – ghostnode matrix bruecke discord|telegram verbinden !RAUM-ID KANAL-ID")
for x in d.get("entfernt", [])[-5:]: print("  getrennt (Wache): %s %s – %s, %s" % (x["bridge"], x["room"], x["grund"], time.strftime("%d.%m. %H:%M", time.localtime(x.get("time", 0)))))' "$(mxb_links)" 2>/dev/null || true
}
mxb_bruecke_sperre() { ( flock -w "${MXB_LOCK_WAIT:-120}" 9 || { warn "Sperre $MXB_LOCKF belegt – später erneut."; exit 1; }; "$@" ) 9>"$MXB_LOCKF"; }
mxb_cmd() {   # ghostnode matrix bruecke [status|auto|pruefen RAUM|discord|telegram an|aus|zugang|abmelden|verbinden RAUM KANAL|trennen RAUM|logs]
    local a1=${ARGS[1]:-status} a2=${ARGS[2]:-}
    case "$a1" in
        status|'') mxb_status; return 0 ;;
        auto) MXB_LOCK_WAIT=${MXB_WACHE_WAIT:-50} mxb_bruecke_sperre mxb_wache auto || true; return 0 ;;
        wache) mx_installed || die "GhostChat ist nicht eingerichtet."; mxb_bruecke_sperre mxb_wache; return ;;
        pruefen|prüfen) mx_installed || die "GhostChat ist nicht eingerichtet."; mxb_load; mxb_pruefen "$a2"; return ;;
        discord|telegram) ;;
        *) die "Aufruf: ghostnode matrix bruecke [status|pruefen !RAUM|discord|telegram an|aus|zugang|abmelden|verbinden !RAUM KANAL-ID|trennen !RAUM|logs] – 🔗 GhostChat ↔ Discord/Telegram" ;;
    esac
    mx_installed || die "GhostChat ist nicht eingerichtet – zuerst: ghostnode matrix install"
    mxb_load
    case "$a2" in
        an|ein) mxb_bruecke_sperre mxb_an "$a1" ;;
        aus) mxb_bruecke_sperre mxb_aus "$a1" ;;
        zugang|login) mxb_zugang "$a1" ;;
        abmelden|logout) mxb_bruecke_sperre mxb_abmelden "$a1" ;;
        verbinden|link) mxb_bruecke_sperre mxb_verbinden "$a1" "${ARGS[3]:-}" "${ARGS[4]:-}" ;;
        trennen|unlink) mxb_bruecke_sperre mxb_trennen "$a1" "${ARGS[3]:-}" ;;
        logs|log) mx_dc logs --no-color --tail 60 "$(mxb_p "$a1" svc)" 2>&1 | cut -c1-240 | LC_ALL=C sed -E 's/[\x00-\x08\x0b-\x1f\x7f]//g; s/(access_token|as_token|hs_token|password|secret|token|api_hash)([=:"]+ *)[^ ,;&"]{6,}/\1\2•••/Ig; s#(postgres://[^:]+:)[^@]+@#\1•••@#g; s/[0-9]{5,15}:[A-Za-z0-9_-]{35}/•••/g' || true ;;
        *) die "Aufruf: ghostnode matrix bruecke $a1 an|aus|zugang|abmelden|verbinden !RAUM KANAL-ID|trennen !RAUM|logs" ;;
    esac
}
# <<< gn-matrixbruecke
