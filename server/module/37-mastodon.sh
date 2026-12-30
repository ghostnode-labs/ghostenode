# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mastodon: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Mastodon (optional – „ghostnode mastodon install“): offizielle Abbilder, fest mit Tag UND Digest (Stand 2026-12-04, neueste stabile 4.7.7 – Sicherheitsupdate GHSA-5j82-r5fw-73xp, keine Migrationen laut Versionshinweisen).
# Neue Version: Tag aus „git ls-remote --tags https://github.com/mastodon/mastodon“ (ohne rc/beta), Release-Hinweise lesen (Migrationen,
# Mindestversionen PostgreSQL/Valkey), Digest des Multi-Arch-Index holen: Token von https://ghcr.io/token?scope=repository:mastodon/mastodon:pull,
# dann HEAD https://ghcr.io/v2/mastodon/mastodon/manifests/<tag> (Accept: application/vnd.oci.image.index.v1+json) → docker-content-digest;
# beide Mastodon-Zeilen + MSTDN_VERSION ändern, dann „ghostnode update“ (Backup vorher, Migrationen vor/nach dem Neustart).
# Ohne gültigen Tag+Digest (z. B. „TODO“) verweigert das Script die Installation.
MSTDN_VERSION=v5.0.4
MSTDN_IMAGE=ghcr.io/mastodon/mastodon:v5.0.4@sha256:43636fa58e4a441c44ad99aa2366de73f970b01517c69f1a32f8664d9067b526
MSTDN_STREAMING_IMAGE=ghcr.io/mastodon/mastodon-streaming:v5.0.4@sha256:575efd94b36bfd615a3542ee2b61bb3b1355b8e5ed65224410027a1fb4763d52
MSTDN_PG_IMAGE=docker.io/library/postgres:17.12-alpine@sha256:f9cf3e1f0066f0eb0c48707d864f0ac5941e9ff454a072077d97a4d278d07d73   # PostgreSQL-Lizenz; Mastodon braucht ≥ 14
MSTDN_KV_IMAGE=docker.io/valkey/valkey:8.1.12-alpine@sha256:9971099af41c36e887aabdfe22b80c0fe45df949163dfc9cb434febc57cfc3fc     # Valkey (BSD-3-Clause) statt Redis ≥ 7.4 (RSALv2/SSPL)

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
# R5d: Medien 18+-markierter Beiträge liegen in $MSTDN_DATA/private_media (nur über das Tor ausgeliefert, nie unter /system/)
MSTDN_PRIVATE_GROUP=www-data                  # Gruppe des Webservers auf dem Host: nginx liest per X-Accel-Redirect, schreibt nie
MSTDN_PRIVATE_APP=/mastodon/private_media     # Pfad im Container (GHOSTSOZIALS_PRIVATE_MEDIA_ROOT)
MSTDN_DB_USER=mastodon
MSTDN_UNIT_DIR=/etc/systemd/system
MSTDN_NGINX_DIR=/etc/nginx
MSTDN_CRON_FILE=/etc/cron.d/ghostnode-mastodon
MSTDN_PFLEGE=/usr/local/sbin/ghostnode-mastodon-pflege
MSTDN_BACKUP_BIN=/usr/local/sbin/ghostnode-backup
MSTDN_CONF_VARS=(MSTDN_HOST MSTDN_INSTALLED MSTDN_REG MSTDN_SSO MSTDN_MEDIA_BACKUP MSTDN_DB_READY MSTDN_THEME MSTDN_SSO_AUTO MSTDN_MASCOT
    MSTDN_SOURCE MSTDN_GN_SHA MSTDN_GN_VERSION MSTDN_GN_WEB_ID MSTDN_GN_STREAM_ID MSTDN_GN_BUILT MSTDN_GN_ROLLEN_CSS MSTDN_KOFI
    MSTDN_GN_TAG MSTDN_GN_TAGMODE MSTDN_GN_PREV MSTDN_UPDATE_CHECK MSTDN_AUTOUP MSTDN_AUTOUP_HOLD
    MSTDN_GN_BASE MSTDN_GN_UP MSTDN_AUTOUP_HOLD_UP MSTDN_UP_MAJOR_NOTE MSTDN_FORK_REWRITE_NOTE)   # Quelle: original|ghostnode (eigener Fork, siehe unten)

mstdn_installed() { [ -f "$MSTDN_CONF" ]; }
mstdn_load() {
    # shellcheck source=/dev/null
    if [ -f "$MSTDN_CONF" ] && conf_source_ok "$MSTDN_CONF"; then . "$MSTDN_CONF"; fi
    MSTDN_HOST=${MSTDN_HOST:-social.${DOMAIN:-example.org}}; MSTDN_REG=${MSTDN_REG:-zu}; MSTDN_SSO=${MSTDN_SSO:-0}
    MSTDN_MEDIA_BACKUP=${MSTDN_MEDIA_BACKUP:-0}; MSTDN_DB_READY=${MSTDN_DB_READY:-0}; MSTDN_THEME=${MSTDN_THEME:-1}; MSTDN_SSO_AUTO=${MSTDN_SSO_AUTO:-1}
    MSTDN_KOFI=${MSTDN_KOFI-ghostnodelabs}; [[ "$MSTDN_KOFI" =~ ^[A-Za-z0-9_-]{1,40}$ ]] || MSTDN_KOFI=''   # Ko-fi-Seite im Fuß (Fork); leer/ungültig = kein Link
    MSTDN_UPDATE_CHECK=${MSTDN_UPDATE_CHECK:-0}; [ "$MSTDN_UPDATE_CHECK" = 1 ] || MSTDN_UPDATE_CHECK=0   # R8: Update-Prüfung bei Mastodon GmbH (US-CDN Fastly) – nur auf ausdrücklichen Wunsch
    MSTDN_AUTOUP=${MSTDN_AUTOUP:-1}; [ "$MSTDN_AUTOUP" = 0 ] || MSTDN_AUTOUP=1   # R8: Zwischenspeicher des Schalters aus der Zentrale (Webseite ist maßgeblich)
    case "${MSTDN_GN_TAGMODE:-}" in tag|head) ;; *) MSTDN_GN_TAGMODE=auto ;; esac
    [[ "${MSTDN_GN_TAG:-}" =~ ^ghostsozial-v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ ]] || MSTDN_GN_TAG=''
    # Auto-Update aus Upstream (2026-12-20): BASE = freigegebener Fork-Commit, auf dem der laufende lokale Merge-Commit aufbaut (leer = der laufende Stand ist selbst freigegeben); UP = zuletzt zusammengeführter Upstream-Tag
    [[ "${MSTDN_GN_BASE:-}" =~ ^[0-9a-f]{40}$ ]] || MSTDN_GN_BASE=''
    [[ "${MSTDN_GN_UP:-}" =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ && -n "$MSTDN_GN_BASE" ]] || MSTDN_GN_UP=''
    [[ "${MSTDN_AUTOUP_HOLD_UP:-}" =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}@[0-9a-f]{12}$ ]] || MSTDN_AUTOUP_HOLD_UP=''
    [[ "${MSTDN_FORK_REWRITE_NOTE:-}" =~ ^[0-9a-f]{0,12}$ ]] || MSTDN_FORK_REWRITE_NOTE=''
    [[ "${MSTDN_UP_MAJOR_NOTE:-}" =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ ]] || MSTDN_UP_MAJOR_NOTE=''
    case "${MSTDN_SOURCE:-}" in ghostnode) ;; *) MSTDN_SOURCE=original ;; esac   # fehlt/unbekannt → offizielle Abbilder (alte Installationen unverändert)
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
    if [ -n "$2" ]; then line=$(GN_V=$2 mstdn_env_line "$1") || die "Ungültiger Wert für $1."; elif [ "${3:-}" = leer ]; then line="$1="; fi   # „leer“: Zeile „KEY=“ bleibt (leerer Wert ≠ Zeile fehlt)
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
    # Datenschutz: IP-Adressen und Sitzungen 90 Tage (Mastodon-Vorgabe 1 Jahr; app/workers/scheduler/ip_cleanup_scheduler.rb). Eigene Werte bleiben.
    mstdn_env_add IP_RETENTION_PERIOD 7776000 || true
    mstdn_env_add SESSION_RETENTION_PERIOD 7776000 || true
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
    # R5d: private Medien 18+-markierter Beiträge. Geheimnis für die kurzlebigen Adressen (/gn/m/…): einmal erzeugt, nie überschrieben, nie angezeigt.
    mstdn_env_add GHOSTSOZIALS_PRIVATE_MEDIA_ROOT "$MSTDN_PRIVATE_APP" || true
    mstdn_env_add GHOSTSOZIALS_MEDIA_SECRET "$(mstdn_hex 32)" || true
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
    local pn=''; mstdn_gn_on && pn=$'\n    pull_policy: never'   # GhostNode-Build: nur lokal, nie aus einer Registry ziehen (gleichnamiges fremdes Abbild)
    # Webseite (OIDC-Anmeldung, Discovery beim Start) über den nginx des Hosts statt über die öffentliche IP (Hairpin-NAT) – wie bei Nextcloud.
    # Ohne Antwort der Webseite bricht Mastodon (One-Click-SSO) beim Start ab (content_security_policy.rb → OIDC-Discovery).
    local xh="${MSTDN_MAIL_HOSTS:-}"
    if [ -n "${DOMAIN:-}" ]; then
        if [ -n "$xh" ]; then xh+=$'\n      - "'"$DOMAIN"':host-gateway"'; else xh=$'\n    extra_hosts:\n      - "'"$DOMAIN"':host-gateway"'; fi
    fi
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
    image: $(mstdn_img web)$pn
    restart: always
    env_file: $MSTDN_ENV
    command: bundle exec puma -C config/puma.rb
    networks: [external_network, internal_network${MSTDN_MAIL_NETS:-}]$xh
    healthcheck:
      test: ['CMD-SHELL', "curl -s --noproxy localhost localhost:3000/health | grep -q 'OK' || exit 1"]
    ports:
      - '127.0.0.1:$MSTDN_WEB_PORT:3000'
    depends_on: [db, redis]
    volumes:
      - $MSTDN_DATA/system:/mastodon/public/system
      - $MSTDN_DATA/private_media:$MSTDN_PRIVATE_APP
  streaming:
    image: $(mstdn_img streaming)$pn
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
    image: $(mstdn_img web)$pn
    restart: always
    env_file: $MSTDN_ENV
    command: bundle exec sidekiq
    networks: [external_network, internal_network${MSTDN_MAIL_NETS:-}]$xh
    depends_on: [db, redis]
    volumes:
      - $MSTDN_DATA/system:/mastodon/public/system
      - $MSTDN_DATA/private_media:$MSTDN_PRIVATE_APP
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
# GhostNode-Fork: „Anmelden“ führt direkt zu GhostNode (GHOSTNODE_ONE_CLICK_SSO + ONE_CLICK_SSO_LOGIN), die Passwort-Seite bleibt
# als Notzugang. Die offiziellen Abbilder kennen GHOSTNODE_ONE_CLICK_SSO nicht und werten ONE_CLICK_SSO_LOGIN nur mit OMNIAUTH_ONLY=true
# aus (bleibt false) – dort ändert sich also nichts. → 0 geändert (Neustart nötig), 1 unverändert
mstdn_one_click_env() {
    local v=false c=1; mstdn_sso_auto_on && v=true
    mstdn_env_put ONE_CLICK_SSO_LOGIN "$v" && c=0
    mstdn_env_put GHOSTNODE_ONE_CLICK_SSO "$v" && c=0
    return $c
}
# Ko-fi-Link im Fuß der linken Spalte (nur GhostNode-Fork): „☕ Tip Us (Ko-fi)“ → https://ko-fi.com/<Name>, target _blank, rel noopener noreferrer.
# Name steht als MSTDN_KOFI in der Modul-Konfiguration (Vorgabe ghostnodelabs; leer = Link aus) und kommt als GHOSTNODE_KOFI in mastodon.env;
# der Fork prüft den Namen ([A-Za-z0-9_-]{1,40}) und liefert die URL über den Anfangszustand – kein externes Skript, kein Logo.
# Der Quelltext-Patch (server/themes/mastodon-kofi-linkfooter.patch) wird beim Bau auf den signierten Fork-Stand gelegt (mstdn_gn_patch_kofi).
# Die offiziellen Abbilder kennen GHOSTNODE_KOFI nicht – dort ändert sich nichts. → 0 geändert (Neustart nötig), 1 unverändert
mstdn_kofi_env() { mstdn_env_put GHOSTNODE_KOFI "${MSTDN_KOFI:-}"; }
mstdn_nginx_sub_ok() { nginx -V 2>&1 | grep -- '--with-http_sub_module' >/dev/null; }   # Debian/Ubuntu „nginx“/„nginx-core“: ja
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
    echo "    # GhostID-Anmeldung als Standard – Notzugang mit Passwort: https://$MSTDN_HOST/auth/sign_in?lokal=1"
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
    echo "    # keine eigene Registrierung: neue Konten kommen nur über „Mit GhostID anmelden“ (Altersfrage auf der Webseite)"
    # Regex statt „location =“: Rails nimmt auch /auth/, /auth.json, /api/v1/accounts/ und /api/v1/accounts.json an (Schrägstrich am Ende
    # und Format-Endung) – die müssen ebenso gesperrt sein. Nur POST (Anlegen) sperren: PUT/PATCH/DELETE /auth = eigenes Konto bearbeiten/löschen,
    # GET /api/v1/accounts?id[]= = mehrere Konten abfragen. Einladungen (/invite/:code) führen zu /auth/sign_up und POST /auth – beides gesperrt.
    echo "    location ~* ^/auth/sign_up(/+|\\.[^/]*)?\$ { return 302 /auth/sign_in; }"
    echo "    location ~* ^/(auth|api/v1/accounts)/*(\\.[^/]*)?\$ {"
    echo "        if (\$request_method = POST) { return 403; }"
    mstdn_nginx_proxy
    echo "    }"
}
mstdn_nginx_inbox_defs() {   # R2: Zone für /inbox (10 Anfragen/s je IP) + Inhaltstyp-Prüfung (nur ActivityPub-JSON darf per POST in den Eingang)
    echo "limit_req_zone \$binary_remote_addr zone=gn_mstdn_inbox:10m rate=10r/s;"
    echo "limit_req_zone \$binary_remote_addr zone=gn_mstdn_media:10m rate=20r/s;"   # R5d: Medien hinter dem Tor – je IP 20/s (Spitze 40)
    echo "map \"\$request_method:\$content_type\" \$gn_mstdn_inbox_bad {"
    echo "    default 0;"
    echo "    \"~*^POST:application/(activity|ld)\\+json\\s*(;.*)?\$\" 0;"   # activity+json und ld+json (mit oder ohne profile/charset – PLAN §5a.2; ld+json ist kein „einfacher“ Typ, öffnet also kein CSRF)
    echo "    \"~^POST:\" 1;"
    echo "}"
}
mstdn_nginx_hardening_locations() {   # R2: Eingang begrenzt + nur ActivityPub (415), Medien (/system/) mit CSP sandbox
    echo "    # Eingang: höchstens 10 Anfragen/s je IP (Spitze 50), POST nur mit ActivityPub-Inhaltstyp – sonst 415"
    echo "    location ~ ^/(inbox|actor/inbox|users/[^/]+/inbox)\$ {"
    echo "        limit_req zone=gn_mstdn_inbox burst=50 nodelay;"
    echo "        limit_req_status 429;"
    echo "        if (\$gn_mstdn_inbox_bad) { return 415; }"
    mstdn_nginx_proxy
    echo "    }"
    # R5d: private Medien 18+-markierter Beiträge. /gn/m/ = signierte Kurzzeit-Adresse → Mastodon (prüft Signatur + Tor frisch, antwortet X-Accel-Redirect oder 404);
    # nie im Zwischenspeicher. /gn-private/ ist NUR intern erreichbar (kein direkter Zugriff von außen, nur per X-Accel-Redirect) – Kopfzeilen hier setzen
    # (add_header erbt nicht): nie zwischenspeichern, kein Typ-Raten, nie als Seite ausführbar, kein Referer, inline.
    echo "    location ^~ /gn/m/ {"
    echo "        access_log off;   # Kein Zugriffsprotokoll: die signierte Adresse enthält Konto-Nummer und Signatur"
    echo "        limit_req zone=gn_mstdn_media burst=40 nodelay;"
    echo "        limit_req_status 429;"
    echo "        proxy_no_cache 1;"
    echo "        proxy_cache_bypass 1;"
    echo "        add_header Cache-Control \"private, no-store\" always;"
    echo "        add_header Referrer-Policy \"no-referrer\" always;"
    echo "        add_header Strict-Transport-Security \"max-age=31536000\" always;"
    mstdn_nginx_proxy
    echo "    }"
    echo "    location ^~ /gn-private/ {"
    echo "        internal;"
    echo "        access_log off;   # Kein Zugriffsprotokoll (siehe /gn/m/)"
    echo "        disable_symlinks on;   # ein Link im privaten Ordner (Container schreibt dort) führt nie zu fremden Dateien"
    echo "        alias $MSTDN_DATA/private_media/;"
    echo "        add_header Cache-Control \"private, no-store\" always;"
    echo "        add_header X-Content-Type-Options \"nosniff\" always;"
    echo "        add_header Content-Security-Policy \"sandbox; default-src 'none'\" always;"
    echo "        add_header Referrer-Policy \"no-referrer\" always;"
    echo "        add_header Content-Disposition \"inline\" always;"
    echo "        add_header Cross-Origin-Resource-Policy \"same-site\" always;"   # nur hier: signierte Bilder auch auf der Hauptdomain (gleiche Site)
    echo "        add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    }"
    echo "    # hochgeladene/zwischengespeicherte Medien: nie als Seite ausführbar (sandbox), Kopfzeilen des Servers wiederholt (add_header erbt nicht)"
    echo "    location ^~ /system/ {"
    echo "        add_header Content-Security-Policy \"sandbox\" always;"
    echo "        add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "        add_header X-Content-Type-Options \"nosniff\" always;"
    echo "        proxy_hide_header Content-Security-Policy;"
    echo "        proxy_hide_header X-Content-Type-Options;"
    mstdn_nginx_proxy
    echo "    }"
}
mstdn_nginx_conf() {   # mstdn_nginx_conf TLS(0|1) – ohne Zertifikat nur ACME + Hinweis (keine Anmeldung über http)
    local tls=$1 cert=/etc/letsencrypt/live/$MSTDN_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Mastodon $MSTDN_HOST (nicht von Hand ändern)"
    echo "map \$http_upgrade \$gn_mstdn_conn { default upgrade; '' close; }"
    mstdn_nginx_inbox_defs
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
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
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
    mstdn_nginx_hardening_locations
    mstdn_nginx_ops_locations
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
    # R5d: private Medien 18+-markierter Beiträge (nur hier vorhanden, nicht unter system/) – immer mitsichern; die Sicherung ist so vertraulich wie die Medien selbst
    if [ -d $MSTDN_DATA/private_media ]; then
        MSTDN_TAR=0; tar --warning=no-file-changed --warning=no-file-removed -czf "\$W/mastodon-private-medien.tar.gz" -C $MSTDN_DATA private_media 2> "\$W/.mstdn-tar.err" || MSTDN_TAR=\$?
        if [ "\$MSTDN_TAR" = 1 ]; then echo "Hinweis: Mastodon private Medien – Dateien haben sich beim Sichern geändert (Archiv gespeichert): \$(head -n 3 "\$W/.mstdn-tar.err" | tr '\\n' ' ' | cut -c1-300)" >&2
        elif [ "\$MSTDN_TAR" != 0 ]; then cat "\$W/.mstdn-tar.err" >&2; echo "Mastodon-Backup (private Medien) fehlgeschlagen" >&2; MSTDN_BACKUP_FEHLER=1; fi
        rm -f "\$W/.mstdn-tar.err"
        chmod 600 "\$W/mastodon-private-medien.tar.gz" 2>/dev/null || true
    fi
fi
EOF
}
mstdn_pflege_text() {   # tägliche Aufräumarbeit (fremde Medien + Vorschaukarten) – Docs: admin/setup → „Cleaning up“
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh – Mastodon: private Medien abgleichen, zwischengespeicherte fremde Medien (> 14 Tage) und Vorschaubilder (> 30 Tage) löschen
dc="docker compose -p $MSTDN_PROJECT -f $MSTDN_COMPOSE_DIR/docker-compose.yml"
rc=0
# R5d: private Medien abgleichen (Dateien am Platz, den die Markierung verlangt; öffentliche Reste gesperrter Medien löschen) – als Mastodon-Benutzer im Container,
# fehlgeschlagen = Rückgabewert 1 (steht im Protokoll von ghostnode-run), die übrigen Aufräumarbeiten laufen trotzdem
\$dc exec -T web bin/rails runner 'Ghostnode::PrivateMedia.sweep' || rc=1
\$dc exec -T web bin/tootctl media remove --days 14 || rc=1
\$dc exec -T web bin/tootctl preview_cards remove --days 30 || rc=1
exit \$rc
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
    getent group "$MSTDN_PRIVATE_GROUP" >/dev/null 2>&1 || die "Gruppe $MSTDN_PRIVATE_GROUP (Webserver) fehlt – private Medien ($MSTDN_DATA/private_media) nicht eingerichtet."
    install -d -m 0750 "$MSTDN_COMPOSE_DIR"
    # 0710 root:Webserver-Gruppe: nginx darf durch den Ordner hindurch (nur Durchgang, kein Auflisten) zu private_media – 0750 root:root ließe jedes X-Accel-Redirect mit 403 scheitern
    install -d -m 0710 -o root -g "$MSTDN_PRIVATE_GROUP" "$MSTDN_DATA"
    install -d -m 0700 "$MSTDN_DATA/$MSTDN_PG_DIR" "$MSTDN_DATA/redis"
    install -d -m 0755 -o 991 -g 991 "$MSTDN_DATA/system"
    mstdn_private_dir
    local tmp; tmp=$(mktemp "$MSTDN_COMPOSE_DIR/.compose.XXXXXX")
    mstdn_compose_yml > "$tmp"; chmod 640 "$tmp"; mv "$tmp" "$MSTDN_COMPOSE_DIR/docker-compose.yml"
}
mstdn_private_dir() {   # R5d: Ordner für private Medien – 2750 (setgid: neue Unterordner erben die Gruppe), Besitzer UID 991 (Mastodon im Abbild), Gruppe = Webserver
    getent group "$MSTDN_PRIVATE_GROUP" >/dev/null 2>&1 || die "Gruppe $MSTDN_PRIVATE_GROUP (Webserver) fehlt – private Medien ($MSTDN_DATA/private_media) nicht eingerichtet."
    install -d -m 2750 -o 991 -g "$MSTDN_PRIVATE_GROUP" "$MSTDN_DATA/private_media"
    chown 991:"$MSTDN_PRIVATE_GROUP" "$MSTDN_DATA/private_media"; chmod 2750 "$MSTDN_DATA/private_media"   # auch bei schon vorhandenem Ordner (idempotent)
    [ -e "$MSTDN_DATA/private_media/.platzhalter" ] || { printf '%s\n' 'Private Medien (GhostSocials): wird nur über das Tor ausgeliefert. Nicht löschen.' > "$MSTDN_DATA/private_media/.platzhalter"; }
    chown 991:"$MSTDN_PRIVATE_GROUP" "$MSTDN_DATA/private_media/.platzhalter"; chmod 0640 "$MSTDN_DATA/private_media/.platzhalter"
}
mstdn_images_present() { local p; for p in "$(mstdn_img web)" "$(mstdn_img streaming)" "$MSTDN_PG_IMAGE" "$MSTDN_KV_IMAGE"; do docker image inspect "$p" >/dev/null 2>&1 || return 1; done; }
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
        mstdn_migrate_update || die "Update abgebrochen – Backup liegt in /var/backups/ghostnode. Protokoll: $MSTDN_LOG"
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
mstdn_migrate_update() {   # Migrationen wie beim Update: vor dem Neustart (ohne Post-Deployment), Neustart, danach – 0 ok, 1 Fehler (Text als Warnung)
    MSTDN_MIG_RAN=1   # R8: ab hier können Schema-Änderungen gelaufen sein (für die Entscheidung „Datenbank zurückspielen?“ beim automatischen Update)
    mstdn_run_log mstdn_dc run --rm -T -e SKIP_POST_DEPLOYMENT_MIGRATIONS=true web bundle exec rails db:migrate \
        || { warn "Migration (vor dem Neustart) fehlgeschlagen – Protokoll: $MSTDN_LOG"; return 1; }
    mstdn_run_log mstdn_dc up -d --remove-orphans || { warn "Mastodon startet nicht – Protokoll: $MSTDN_LOG"; return 1; }
    mstdn_run_log mstdn_dc run --rm -T web bundle exec rails db:migrate || { warn "Migration (nach dem Neustart) fehlgeschlagen – Protokoll: $MSTDN_LOG"; return 1; }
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
mstdn_sso() {   # „Mit GhostID anmelden“ (OIDC der Webseite, Recht social.access) – Mastodons eigene Anmeldung bleibt
    if mstdn_gate_on; then MSTDN_SSO=1; ok "Tor an: die GhostID-Anmeldung verwaltet „ghostnode mastodon tor“ (ghostnode mastodon tor status)"; return 0; fi   # R8: Update/Install darf die Tor-Umgebung nie zurückstellen
    local was=${MSTDN_SSO:-0}
    MSTDN_SSO=0
    if ! want web || [ ! -f "${WEB_DIR:-/nonexistent}/tools/mastodon-oidc.php" ]; then
        warn "Anmeldung mit GhostID bleibt aus (Webseite nicht auf diesem Server oder zu alt) – Mastodon nutzt eigene Konten."
    elif [ ! -s "${MSTDN_LE:-/etc/letsencrypt/live}/$MSTDN_HOST/fullchain.pem" ]; then
        warn "Anmeldung mit GhostID erst mit HTTPS für $MSTDN_HOST."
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
            mstdn_env_put OIDC_DISPLAY_NAME GhostID || true
            mstdn_env_put OIDC_ISSUER "https://$DOMAIN" || true
            mstdn_env_put OIDC_DISCOVERY true || true
            mstdn_env_put OIDC_AUTH_ENDPOINT "https://$DOMAIN/oauth/authorize" || true   # Start ohne Discovery-Abruf (CSP form-action), Discovery bleibt für die Anmeldung
            mstdn_env_put OIDC_SCOPE openid,profile,email || true
            mstdn_env_put OIDC_UID_FIELD sub || true
            mstdn_env_put OIDC_REDIRECT_URI "https://$MSTDN_HOST/auth/auth/openid_connect/callback" || true
            mstdn_env_put OIDC_USE_PKCE true || true
            mstdn_env_put OIDC_SECURITY_ASSUME_EMAIL_IS_VERIFIED false || true   # E-Mail bestätigt Mastodon selbst
            mstdn_env_put OMNIAUTH_ONLY false || true
            MSTDN_SSO=1
            mstdn_one_click_env || true
            ok "„Mit GhostID anmelden“ in Mastodon (nur Konten mit Recht „social.access“; Passwort-Anmeldung bleibt als Notzugang)"
        else
            warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostID bleibt aus (Mastodon nutzt eigene Konten)."
        fi
    fi
    if [ "$MSTDN_SSO" = 0 ] && [ "$was" = 1 ]; then mstdn_env_put OIDC_ENABLED false || true; fi
    return 0
}
# RootAdmin → Mastodon-Rolle „Admin“ (gn-sso): nur Konten mit einer Identity provider=openid_connect, uid = sub (OIDC_UID_FIELD=sub).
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
    subs=$(sso_subs mastodon) || { warn "Mastodon-Admin für RootAdmin: Webseite nicht erreichbar – übersprungen."; return 1; }
    prev=$(sso_state_get mastodon '{"managed":{},"granted":[],"revoked":[],"admins":[]}')
    out=$(mstdn_rails_in -e "GN_SUBS=$subs" -e "GN_PREV=$(sso_json "$prev" managed)" web bin/rails runner "$MSTDN_ADMIN_SYNC_RB" </dev/null 2>>"$MSTDN_LOG") || true
    res=$(sso_result "$out")
    sso_valid "$res" || { warn "Mastodon-Admin für RootAdmin: Abgleich fehlgeschlagen – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1; }
    sso_state_put mastodon "$res"
    printf '%s' "$res" | sso_web_tool log --dienst=mastodon >/dev/null 2>&1 || true
    mstdn_state
    ok "Mastodon-Admin für RootAdmin: $(sso_json "$res" '#admins') Admin(s) über GhostID · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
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
if other && other.user_id != u.id then puts "GNLINK=taken:" + other.user.account.username.to_s; exit end
if Identity.where(user_id: u.id, provider: "openid_connect").where.not(uid: sub).exists? then puts "GNLINK=other"; exit end
if other then puts "GNLINK=same" else Identity.create!(provider: "openid_connect", uid: sub, user: u); puts "GNLINK=ok" end'
mstdn_sso_link() {   # mstdn_sso_link @konto WEBSEITEN-NAME
    local acct=${1#@} web=${2#@} info sub mail out a
    [[ "$acct" =~ ^[A-Za-z0-9_]{1,30}$ ]] && [[ "$web" =~ ^[A-Za-z0-9_.@\ -]{2,60}$ ]] || die "Aufruf: ghostnode mastodon sso verknuepfen @mastodon-konto WEBSEITEN-NAME"
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet."
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || die "„Mit GhostID anmelden“ ist in Mastodon nicht eingerichtet – zuerst: ghostnode mastodon update"
    sso_web_ok || die "Webseite nicht auf diesem Server – verknüpfen geht nur hier."
    info=$(sso_web_tool user "$web" 2>/dev/null) || die "Keine aktive GhostID „$web“."
    sub=$(sso_json "$info" sub | tr -d '"'); mail=$(sso_json "$info" email | tr -d '"')
    [[ "$sub" =~ ^[0-9]{1,12}$ ]] || die "Webseite: unerwartete Antwort."
    out=$(mstdn_rails_in -e "GN_ACCT=$acct" -e GN_STEP=check -e "GN_MAIL=$mail" web bin/rails runner "$MSTDN_LINK_RB" </dev/null 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNLINK=nouser*) die "Kein lokales Mastodon-Konto @$acct." ;;
        *GNLINK=mail:gleich*) ;;
        *GNLINK=mail:anders*)
            [ -t 0 ] || die "E-Mail von @$acct und von der GhostID „$web“ sind verschieden – verknüpfen nur im Terminal mit Bestätigung."
            read -r -p "  E-Mail-Adressen sind verschieden. @$acct trotzdem mit der GhostID „$web“ (#$sub) verknüpfen? Tippe VERKNUEPFEN: " a
            [ "$a" = VERKNUEPFEN ] || die "Abgebrochen." ;;
        *) die "Mastodon antwortet nicht – läuft es? (ghostnode mastodon status)" ;;
    esac
    out=$(mstdn_rails_in -e "GN_ACCT=$acct" -e "GN_SUB=$sub" web bin/rails runner "$MSTDN_LINK_RB" </dev/null 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNLINK=ok*) ok "@$acct ist mit der GhostID „$web“ verknüpft – „Mit GhostID anmelden“ landet jetzt in diesem Konto (Passwort bleibt als Notzugang)." ;;
        *GNLINK=same*) ok "@$acct war schon mit „$web“ verknüpft." ;;
        *GNLINK=taken*) die "Die GhostID „$web“ gehört in Mastodon schon zu @$(printf '%s' "$out" | sed -n 's/.*GNLINK=taken:\([A-Za-z0-9_]*\).*/\1/p' | head -n1) (anderes Konto) – nichts verknüpft, nie automatisch zusammengeführt. Dort zuerst trennen (Mastodon → Einstellungen)." ;;
        *GNLINK=other*) die "@$acct ist schon mit einer anderen GhostID verknüpft." ;;
        *) die "Verknüpfen fehlgeschlagen – Protokoll: $MSTDN_LOG" ;;
    esac
    mstdn_admin_sync || true
}
mstdn_sso_cmd() {   # ghostnode mastodon sso [an|aus|status|verknuepfen @konto NAME]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-status}" in
        status) echo "Anmeldung in Mastodon: $(mstdn_sso_auto_on && echo 'nur GhostID (automatisch) – Notzugang https://'"$MSTDN_HOST"'/auth/sign_in?lokal=1' || { [ "${MSTDN_SSO:-0}" = 1 ] && echo 'GhostID + eigene (Knopf auf der Anmeldeseite)' || echo 'nur eigene Konten (GhostNode nicht eingerichtet)'; })"
            if declare -F sso_json >/dev/null; then echo "  RootAdmin = Mastodon-Admin (über GhostID-Anmeldung): $(sso_json "$(sso_state_get mastodon '{}')" '#admins') verknüpft · eigenes Konto verknüpfen: ghostnode mastodon sso verknuepfen @konto NAME"; fi ;;
        an|aus)
            [ "$1" = an ] && [ "${MSTDN_SSO:-0}" != 1 ] && die "„Mit GhostID anmelden“ ist in Mastodon nicht eingerichtet – zuerst: ghostnode mastodon update"
            MSTDN_SSO_AUTO=$([ "$1" = an ] && echo 1 || echo 0); mstdn_save; mstdn_nginx; mstdn_state
            if mstdn_one_click_env && mstdn_gn_on; then mstdn_run_log mstdn_dc up -d --force-recreate web || warn "Mastodon-Web ließ sich nicht neu starten – Protokoll: $MSTDN_LOG"; fi
            if [ "$1" = an ] && ! mstdn_nginx_sub_ok; then warn "nginx ohne Modul „sub“ – automatische Anmeldung nicht möglich, GhostID-Knopf bleibt."; fi
            ok "Mastodon-Anmeldung: $([ "$1" = an ] && echo 'nur GhostID (automatisch) · Notzugang /auth/sign_in?lokal=1' || echo 'GhostID + eigene (normale Anmeldeseite)')" ;;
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
    local gsha=''; mstdn_gn_on && [[ "${MSTDN_GN_SHA:-}" =~ ^[0-9a-f]{40}$ ]] && gsha=${MSTDN_GN_SHA:0:12}
    # R8: Update-Prüfung, Quell-Tag, Version, automatische Updates (nur geprüfte Kurzwerte – die Zentrale zeigt sie an)
    local stag='' gver='' alast='' alat=0 atick='' ahold=''
    mstdn_gn_on && stag=${MSTDN_GN_TAG:-}; [[ "$stag" =~ ^ghostsozial-v[0-9.]{1,20}$ ]] || stag=''
    [ -n "$stag" ] && gver=$(mstdn_tag_ver "$stag")
    alast=$(mstdn_autoup_get result); [[ "$alast" =~ ^[a-z_]{0,20}$ ]] || alast=''
    alat=$(mstdn_autoup_get at); [[ "$alat" =~ ^[0-9]{1,12}$ ]] || alat=0
    atick=$(mstdn_autoup_get tick); [[ "$atick" =~ ^[a-z_]{0,20}$ ]] || atick=''
    ahold=${MSTDN_AUTOUP_HOLD:-}; [[ "$ahold" =~ ^(ghostsozial-v[0-9.]{1,20}|[0-9a-f]{12})$ ]] || ahold=${MSTDN_AUTOUP_HOLD_UP:-}; ahold=${ahold%@*}; [[ "$ahold" =~ ^((ghostsozial-)?v[0-9.]{1,20}|[0-9a-f]{12})$ ]] || ahold=''
    local gbase='' gup=''; mstdn_gn_on && [[ "${MSTDN_GN_BASE:-}" =~ ^[0-9a-f]{40}$ ]] && gbase=${MSTDN_GN_BASE:0:12} && gup=${MSTDN_GN_UP:-}; [[ "$gup" =~ ^v[0-9.]{1,20}$ ]] || gup=''
    printf '{"installed":true,"url":"https://%s","domain":"%s","version":"%s","registrations":"%s","sso":%s,"sso_auto":%s,"admin_subs":%s,"media_backup":%s,"source":"%s","source_sha":"%s","source_tag":"%s","source_base":"%s","upstream_merged":"%s","gs_version":"%s","update_check":%s,"autoup":%s,"autoup_last":"%s","autoup_last_at":%s,"autoup_tick":"%s","autoup_hold":"%s","updated":%s}\n' \
        "$MSTDN_HOST" "$MSTDN_HOST" "${MSTDN_INSTALLED:-?}" "$MSTDN_REG" "$([ "$MSTDN_SSO" = 1 ] && echo true || echo false)" \
        "$(mstdn_sso_auto_on && mstdn_nginx_sub_ok && echo true || echo false)" "$admins" "$([ "$MSTDN_MEDIA_BACKUP" = 1 ] && echo true || echo false)" \
        "$(mstdn_gn_on && echo ghostnode || echo original)" "$gsha" "$stag" "$gbase" "$gup" "$gver" "$([ "${MSTDN_UPDATE_CHECK:-0}" = 1 ] && echo true || echo false)" \
        "$([ "${MSTDN_AUTOUP:-1}" = 1 ] && echo true || echo false)" "$alast" "$alat" "$atick" "$ahold" "$(date +%s)" > "$MSTDN_STATE.tmp"
    chown root:"$APP_USER" "$MSTDN_STATE.tmp" 2>/dev/null || true; chmod 640 "$MSTDN_STATE.tmp"; mv "$MSTDN_STATE.tmp" "$MSTDN_STATE"
}
mstdn_check() {
    mstdn_load
    if [ "$HAS_SYSTEMD" = 1 ]; then is_active "$MSTDN_UNIT" && ok "Mastodon-Dienst läuft" || fail "Mastodon-Dienst läuft nicht (journalctl -u $MSTDN_UNIT)"; fi
    local s run; run=$(mstdn_dc ps --status running --services 2>/dev/null || true)
    for s in db redis web streaming sidekiq; do grep -qx "$s" <<<"$run" || fail "Mastodon-Container „$s“ läuft nicht (ghostnode mastodon logs)"; done
    if ! mstdn_gn_on; then ok "Mastodon-Quelle: offizielle Abbilder ($MSTDN_VERSION, Tag + Digest)"
    elif mstdn_gn_pins_ok; then ok "Mastodon-Quelle: $(mstdn_src_name) – lokal gebaut, Abbild-IDs geprüft"
    else fail "Mastodon-Quelle GhostNode: $MSTDN_GN_WHY (neu bauen: ghostnode mastodon quelle ghostnode)"; fi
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
    mstdn_check_r8   # R8: Update-Prüfung, Quell-Link, Auto-Update, Backup-Teil
    if declare -F ff_check >/dev/null; then ff_check; fi   # 🤖 FediFetcher (nur wenn an)
    return 0
}

mstdn_install() {   # einrichten oder (wenn schon da) auf die festen Abbilder bringen
    # 🗄 Zusatzspeicher-Umzug läuft (Mastodon absichtlich angehalten): nichts starten – Container sähen sonst den alten Ordner
    if declare -F sp_move_running >/dev/null && sp_move_running; then warn "Mastodon: Zusatzspeicher-Umzug läuft – Einrichten/Update übersprungen (danach erneut: ghostnode mastodon install)."; return 1; fi
    mstdn_load
    if ! mstdn_autoup_lock -n; then   # R8: automatisches Mastodon-Update (03:30) läuft – nie zwei Umbauten gleichzeitig (Compose-Datei, Abbilder, Migrationen)
        if [ "${AUTO_RUN:-0}" = 1 ]; then warn "Mastodon: automatisches Update läuft gerade – hier übersprungen."; return 0; fi
        echo "  Warte auf das laufende automatische Mastodon-Update (höchstens 2 Stunden) …"
        mstdn_autoup_lock -w 7200 || die "Mastodon: automatisches Update läuft noch – nichts verändert, bitte später erneut."
    fi
    local fresh=0; mstdn_installed || fresh=1
    if [ "$fresh" = 1 ] && [ -z "${MSTDN_HOST_SET:-}" ]; then   # Vorgabe: früherer Name (Daten nach „remove“ behalten) oder social.<domain>
        local def; def=$(mstdn_env_get LOCAL_DOMAIN); def=${def:-social.$DOMAIN}
        MSTDN_HOST=""; ask MSTDN_HOST "Adresse für Mastodon (eigene Subdomain)" "$def"
    fi
    mstdn_preflight
    local tv=$MSTDN_VERSION   # Zielversion: feste Abbilder – beim GhostNode-Build die Version des Builds (Migrationen springen nie still)
    if mstdn_gn_on; then tv=${MSTDN_GN_VERSION:-${MSTDN_INSTALLED:-$MSTDN_VERSION}}; fi
    step "Mastodon $tv – $MSTDN_HOST$(mstdn_gn_on && echo " (GhostNode-Build ${MSTDN_GN_SHA:0:12})")"
    if mstdn_gn_on && [ "$tv" != "$MSTDN_VERSION" ]; then
        warn "Fest eingetragen ist Mastodon $MSTDN_VERSION, der GhostNode-Build ist $tv – Mastodon bleibt auf $tv. Wechsel: ghostnode mastodon quelle original → update → quelle ghostnode (Fork auf derselben Version)."
    fi
    if [ "$fresh" = 0 ] && [ "${MSTDN_INSTALLED:-}" != "$tv" ] && [ -x "$MSTDN_BACKUP_BIN" ]; then
        mstdn_backup_before "Mastodon-Update" || die "Mastodon-Update abgebrochen (nichts verändert)."
    fi
    mstdn_docker
    mstdn_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode mastodon install“ setzt fort)
    mstdn_env_ensure || true
    mstdn_kofi_env || true
    mstdn_flags_parse; mstdn_save
    mstdn_hardening_env || true   # R2: AUTHORIZED_FETCH, nie ALLOWED_PRIVATE_ADDRESSES/Proxy
    [ -n "${DOMAIN:-}" ] && { mstdn_sozapi_ensure || true; }   # R2: Verbindung Webseite ↔ GhostSocials (Geheimnis einmal erzeugt)
    mstdn_gn_env || true   # R8: Update-Prüfung aus (UPDATE_CHECK_URL leer), Quell-Link + Version passend zum laufenden Stand
    pf_mastodon_prepare || true   # 9.6: internes Postfach – Mails über das lokale Postfix (nur wenn eingerichtet; eigene SMTP-Werte bleiben)
    if mstdn_gn_on; then   # eigener Fork: neuer signierter Commit derselben Version → bauen + umschalten (mit Rücknahme); sonst bleibt das laufende Abbild
        mstdn_gn_refresh || true
        mstdn_gn_pins_ok || die "GhostNode-Abbilder: $MSTDN_GN_WHY – neu bauen: ghostnode mastodon quelle ghostnode · zurück: ghostnode mastodon quelle original"
    fi
    mstdn_files
    if ! mstdn_images_present; then
        local only=(); mstdn_gn_on && only=(db redis)   # GhostNode-Build: nur PostgreSQL/Valkey aus der Registry – Mastodon nie
        mstdn_run_log mstdn_dc pull -q "${only[@]}" || die "Abbilder nicht ladbar (ghcr.io / Docker Hub erreichbar?) – Protokoll: $MSTDN_LOG"
        ok "Abbilder geladen (Tag + Digest geprüft): $(mstdn_gn_on && echo PostgreSQL, Valkey || echo "Mastodon $MSTDN_VERSION, PostgreSQL, Valkey")"
    fi
    mstdn_env_tool_secrets
    mstdn_nginx; mstdn_cert; mstdn_nginx
    mstdn_sso
    mstdn_nginx   # GhostID-Anmeldung als Standard (nur mit eingerichtetem SSO + MSTDN_SSO_AUTO=1)
    if [ "${MSTDN_INSTALLED:-}" != "$tv" ] || [ "${MSTDN_DB_READY:-0}" != 1 ]; then mstdn_db; fi
    MSTDN_INSTALLED=$tv; mstdn_save
    mstdn_unit
    mstdn_autoup_cron   # R8: täglich 03:30 (nur mit GhostNode-Fork)
    if [ "$MSTDN_THEME" = 1 ]; then mstdn_theme_apply an || true; fi   # GhostNode-Look; ein Fehler hält das Update nie auf
    if [ "$MSTDN_THEME" = 1 ] && [ "${MSTDN_MASCOT:-fuchs}" != aus ]; then mstdn_mascot_apply "${MSTDN_MASCOT:-fuchs}" 0 || true; fi   # nur, wenn noch keins gesetzt ist
    mstdn_backup_hook
    mstdn_state
    if declare -F mstdn_admin_sync >/dev/null && declare -F sso_web_ok >/dev/null; then mstdn_admin_sync || true; fi   # RootAdmin → Mastodon-Admin
    if declare -F avs_sync >/dev/null; then avs_sync full || true; fi   # 9.6: Profilbilder → Mastodon (Block „gn-avatar“, GhostNode ist die einzige Quelle)
    mstdn_roles_sync full || true   # 9.6: Moderator/Admin/Owner aus der Webseite
    mstdn_iftas_sync auto || true   # 9.6: IFTAS-Sperrliste (an, solange in der Zentrale nicht ausgeschaltet)
    if declare -F ff_update >/dev/null; then ff_update || true; fi   # 🤖 FediFetcher: nur wenn an (feste Version, Units, offene Widerrufe)
    mstdn_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Mastodon:${c_0} https://$MSTDN_HOST   (Registrierung ist geschlossen)"
        echo "   1. Eigenes Admin-Konto: ghostnode mastodon admin @name DEINE-E-MAIL – das Passwort steht danach in $MSTDN_ADMIN_FILE."
        echo "   2. Webseite → Admin → Rollen: Recht „social.access“ an Rollen geben, die sich mit GhostID anmelden dürfen."
        echo "   3. Registrierung: ghostnode mastodon register zu|antrag|offen  (Mailversand nötig – SMTP_* in $MSTDN_ENV)."
    fi
    mstdn_autoup_unlock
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
    if mstdn_dc ps --status running --services 2>/dev/null | grep -x web >/dev/null; then mstdn_dc exec -T web bin/tootctl "$@"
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
    if mstdn_dc ps --status running --services </dev/null 2>/dev/null | grep -x web >/dev/null; then mstdn_dc exec -T "$@"
    else mstdn_dc run --rm -T "$@"; fi
}
mstdn_theme_apply() {   # mstdn_theme_apply an|aus → 0 gesetzt/unverändert, 1 Fehler (Mastodon bleibt, wie es war)
    local mode=$1 css out src=/dev/null
    if [ "$mode" = an ] && mstdn_gn_on; then   # GhostNode-Build: Look ist eingebaut – kein Abschnitt im eigenen CSS (ein alter wird entfernt)
        mstdn_css_strip ghostnode-theme "GhostNode-Look"; return
    fi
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
    if declare -F ff_remove_all >/dev/null; then ff_remove_all || true; fi   # 🤖 FediFetcher: Tokens widerrufen, solange Mastodon noch läuft
    if [ -x "$MSTDN_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MSTDN_BACKUP_BIN" || brc=$?
        if [ "$brc" = 0 ] || [ "$brc" = 3 ]; then ok "Backup vorher (/var/backups/ghostnode)"
        elif [ "$wipe" = 1 ]; then die "Backup fehlgeschlagen – Daten werden NICHT gelöscht."
        else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi
    elif [ "$wipe" = 1 ]; then die "Kein Backup möglich (ghostnode-backup fehlt) – Daten werden NICHT gelöscht."; fi
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$MSTDN_UNIT" >/dev/null 2>&1 || true; rm -f "$MSTDN_UNIT_DIR/$MSTDN_UNIT.service"; systemctl daemon-reload; fi
    [ -f "$MSTDN_COMPOSE_DIR/docker-compose.yml" ] && { mstdn_dc down --remove-orphans >/dev/null 2>&1 || warn "Container nicht sauber gestoppt – docker ps prüfen."; }
    rm -f "$MSTDN_CRON_FILE" "$MSTDN_AUTOUP_CRON" "$MSTDN_PFLEGE" "$MSTDN_NGINX_DIR/sites-enabled/ghostnode-mastodon.conf" "$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf"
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
    echo "  Quelle:       $(mstdn_src_name) (ghostnode mastodon quelle original|ghostnode)"
    echo "  Updates:      Update-Prüfung $(mstdn_update_check_label | cut -d' ' -f1) · automatisch: $(mstdn_autoup_summary)"
    echo "  Registrierung: $MSTDN_REG · Anmeldung: $(mstdn_sso_auto_on && echo 'nur GhostID (automatisch, Recht social.access) · Notzugang /auth/sign_in?lokal=1' || { [ "$MSTDN_SSO" = 1 ] && echo 'eigene Konten + mit GhostNode (Recht social.access)' || echo 'nur eigene Konten'; })"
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
    # Texte können Commit-Titel/Autoren des Forks enthalten: ungültiges UTF-8 ersetzen, Steuer- und Formatzeichen (Zeilenumbruch, ESC, Bidi-Umschalter) → Leerzeichen
    python3 -I -c 'import sys,json,unicodedata
def c(s): s = s.encode("utf-8", "surrogateescape").decode("utf-8", "replace"); return "".join(" " if unicodedata.category(x) in ("Cc", "Cf", "Cs", "Co") else x for x in s)
print(json.dumps({"events":[{"a":c(sys.argv[1])[:40],"d":c(sys.argv[2])[:300]}]}))' "$1" "$2" | mstdn_web_tool log >/dev/null 2>&1 || true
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
    if declare -F mstdn_autoup_busy >/dev/null && mstdn_autoup_busy; then return 0; fi   # R8: Update/Zurückspielen läuft – keine Wegwerf-Container dazwischen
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
# >>> Abzeichen + Rollen (2026-12-07): eigene Abzeichen-Emojis (server/themes/mastodon-abzeichen/*.png, eigene Zeichnung) und Rollen
# mit Farben (server/themes/mastodon-rollen.rb). Datei wird per „docker compose cp“ in den laufenden web-Container gelegt – kein
# Bind-Mount: fehlt die Quelle, legt Docker dort sonst einen leeren ORDNER an (genau das ist am 07.12. passiert).
mstdn_themes_dir() { echo "${MSTDN_THEMES_DIR:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes}"; }
mstdn_web_running() { mstdn_dc ps --status running --services </dev/null 2>/dev/null | grep -x web >/dev/null; }
mstdn_abzeichen() {   # alle gn_*.png als eigene Emojis (nicht in der Auswahl sichtbar); vorhandene gleiche Kürzel werden übersprungen
    local src tmp n
    src=$(mstdn_themes_dir)/mastodon-abzeichen
    n=$(ls "$src"/gn_*.png 2>/dev/null | wc -l)
    [ "$n" -gt 0 ] || die "Keine Abzeichen gefunden ($src)."
    mstdn_web_running || die "Mastodon (web) läuft nicht – zuerst: ghostnode mastodon status"
    tmp=$(mktemp -d); ( cd "$src" && tar -czf "$tmp/abzeichen.tar.gz" gn_*.png ) || { rm -rf "$tmp"; die "Paket ließ sich nicht packen."; }
    [ -f "$tmp/abzeichen.tar.gz" ] || { rm -rf "$tmp"; die "Paket fehlt."; }
    mstdn_dc cp "$tmp/abzeichen.tar.gz" web:/tmp/gn-abzeichen.tar.gz </dev/null >/dev/null 2>&1 || { rm -rf "$tmp"; die "Paket ließ sich nicht in den Container legen."; }
    rm -rf "$tmp"
    if mstdn_dc exec -T web bin/tootctl emoji import --unlisted --overwrite /tmp/gn-abzeichen.tar.gz </dev/null; then ok "$n Abzeichen-Emojis eingespielt (:gn_owner: :gn_admin: :gn_security: :gn_moderator: :gn_creator: :gn_partner: :gn_dj: :gn_vip: :gn_supporter: :gn_bot:) – nicht in der Auswahl sichtbar"
    else warn "Import meldete einen Fehler – Details oben"; fi
    mstdn_dc exec -T web rm -f /tmp/gn-abzeichen.tar.gz </dev/null >/dev/null 2>&1 || true
}
mstdn_rollen() {   # Rollen Owner/Admin/Moderator (nur Farbe + Abzeichen) und Creator/VIP/Bot (neu, ohne Rechte) + Farben im eigenen CSS
    local rb
    rb=$(mstdn_themes_dir)/mastodon-rollen.rb
    [ -f "$rb" ] || die "Rollen-Skript fehlt ($rb)."
    # GhostNode-Build: Rollen-Abzeichen sind eingebaut → Farben in der Datenbank ja, CSS-Abschnitt nein (GN_ROLLEN_CSS=0 entfernt einen alten)
    mstdn_rails_in -e "GN_ROLLEN_CSS=$(mstdn_gn_on && echo 0 || echo 1)" web bin/rails runner "$(cat "$rb")" </dev/null || die "Rollen ließen sich nicht einrichten – Details: ghostnode mastodon logs"
    if mstdn_gn_on; then MSTDN_GN_ROLLEN_CSS=1; mstdn_save; ok "Rollen-Farben eingerichtet – die Abzeichen zeigt der GhostNode-Build selbst (kein eigenes CSS; bei „quelle original“ wird es wieder geschrieben)"; return 0; fi
    ok "Rollen-Farben eingerichtet (Owner gold, Admin rot, Security dunkelrot, Moderator grün, Creator blau, Partner pink, DJ violett, VIP gelb, Supporter smaragd, Bot grau) – Abzeichen-Farben stehen im eigenen CSS (Abschnitt ghostnode-rollen); Browser einmal mit Strg+F5 neu laden"
}
# <<< Abzeichen + Rollen
# ---------------------------------------------------------------- Quelle: offizielle Abbilder oder eigener GhostNode-Fork (auf dem Server gebaut)
# „ghostnode mastodon quelle original|ghostnode“, „ghostnode mastodon bauen“. Fork: github.com/ghostnode-labs/mastodon, Zweig ghostnode
# (= Mastodon-Veröffentlichung + kleine GhostNode-Commits: Rollen-Abzeichen, eingebauter Look, Quell-Link – siehe GHOSTNODE.md dort).
#   Quelle      Zweig ghostnode, nur Fast-Forward, OHNE Signaturpflicht (Besitzerin 2026-12-20; gn_git_update mit GN_ALLOW_UNSIGNED=1 nur in mstdn_gn_fetch; Pin/Passkey und signierte Tags bleiben zusätzliche Wege), root-eigen
#   Version     lib/mastodon/version.rb des Forks muss genau der installierten Version entsprechen – sonst wird nichts gebaut/umgeschaltet
#   Bau         docker build auf dem Server (Dockerfile + streaming/Dockerfile aus „git archive“ des signierten Commits), lokale Namen
#               ghostnode/mastodon[-streaming]:<version>-gn-<sha12>, „pull_policy: never“ (nie aus einer Registry); geprüft über die
#               Abbild-ID statt Digest (lokale Abbilder haben keinen Registry-Digest). Basis-Abbilder (Ruby/Node) lädt der Bau aus
#               BASE_REGISTRY (Vorgabe des Dockerfiles: docker.io) – andere Quelle (z. B. EU-Spiegel): MSTDN_BUILD_REGISTRY=host[/pfad].
#   Umschalten  Backup → Compose auf die neuen Abbilder → Migrationen wie beim Update → Neustart → /health (Web + Streaming);
#               jeder Fehler: alte Compose-Datei + Einstellungen zurück, Neustart, Meldung – die Instanz bleibt nie unten.
# Gelesen (nur zur Orientierung): Dockerfile, streaming/Dockerfile, docker-compose.yml („build:“) und lib/mastodon/version.rb des Forks (v5.0.0).
MSTDN_GN_REPO=${MSTDN_GN_REPO:-https://github.com/ghostnode-labs/mastodon.git}
MSTDN_GN_BRANCH=${MSTDN_GN_BRANCH:-ghostnode}
MSTDN_GN_SRC=${MSTDN_GN_SRC:-/opt/ghostnode/mastodon-src}
MSTDN_GN_BUILD_DIR=${MSTDN_GN_BUILD_DIR:-/opt/ghostnode/mastodon-bau}
MSTDN_BUILD_LOG=${MSTDN_BUILD_LOG:-/var/log/ghostnode-mastodon-bau.log}
MSTDN_GN_MIN_MEM_MB=${MSTDN_GN_MIN_MEM_MB:-4000}      # freier RAM + freier Swap (Assets-Bau mit Node braucht viel)
MSTDN_GN_MIN_DISK_MB=${MSTDN_GN_MIN_DISK_MB:-15000}   # frei unter Dockers Datenordner (Bau-Zwischenstufen)
MSTDN_GN_MIN_BUILD_MB=${MSTDN_GN_MIN_BUILD_MB:-2000}  # frei im Bau-Ordner (entpackter Quelltext, Vorfall 21.12.2026: Platte voll → Bau/Umschalten scheitern)
MSTDN_GN_PRUNE_AGE=${MSTDN_GN_PRUNE_AGE:-168h}        # Docker-Bau-Zwischenspeicher älter als 7 Tage wird nach einem Umbau/nachts entfernt
MSTDN_HEALTH_TRIES=${MSTDN_HEALTH_TRIES:-36}           # × MSTDN_HEALTH_SLEEP s – Puma braucht nach dem Start bis ~1,5 min
MSTDN_HEALTH_SLEEP=${MSTDN_HEALTH_SLEEP:-5}
mstdn_gn_on() { [ "${MSTDN_SOURCE:-original}" = ghostnode ]; }
mstdn_gn_tag() {   # mstdn_gn_tag web|streaming VERSION SHA → lokaler Name (gibt es nur auf diesem Server)
    local n=mastodon; [ "$1" = streaming ] && n=mastodon-streaming
    printf 'ghostnode/%s:%s-gn-%s\n' "$n" "$2" "${3:0:12}"
}
mstdn_img() {   # mstdn_img web|streaming → Abbild, das Compose startet (original: Tag + Digest; ghostnode: lokaler Build)
    if mstdn_gn_on && [ -n "${MSTDN_GN_SHA:-}" ]; then mstdn_gn_tag "$1" "${MSTDN_GN_VERSION:-}" "$MSTDN_GN_SHA"
    elif [ "$1" = streaming ]; then echo "$MSTDN_STREAMING_IMAGE"
    else echo "$MSTDN_IMAGE"; fi
}
mstdn_src_name() {
    if mstdn_gn_on && [ -n "${MSTDN_GN_BASE:-}" ]; then echo "GhostNode-Fork ${MSTDN_GN_BASE:0:12} + Mastodon ${MSTDN_GN_UP:-?} (lokal zusammengeführt ${MSTDN_GN_SHA:0:12}; Mastodon ${MSTDN_GN_VERSION:-?}${MSTDN_GN_TAG:+, GhostSozial $(mstdn_tag_ver "$MSTDN_GN_TAG")})"
    elif mstdn_gn_on; then echo "GhostNode-Fork ${MSTDN_GN_SHA:0:12} (Mastodon ${MSTDN_GN_VERSION:-?}${MSTDN_GN_TAG:+, GhostSozial $(mstdn_tag_ver "$MSTDN_GN_TAG")})"
    else echo "offizielle Abbilder (ghcr.io, Mastodon $MSTDN_VERSION)"; fi
}
mstdn_img_id() { docker image inspect -f '{{.Id}}' "$1" 2>/dev/null </dev/null; }
mstdn_gn_ids_ok() {   # mstdn_gn_ids_ok VERSION SHA WEB-ID STREAM-ID → lokale Abbilder vorhanden und unverändert (gleiche ID wie beim Bau)?
    [[ "$1" =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ ]] && [[ "$2" =~ ^[0-9a-f]{40}$ ]] || return 1
    [[ "$3" =~ ^sha256:[0-9a-f]{64}$ ]] && [[ "$4" =~ ^sha256:[0-9a-f]{64}$ ]] || return 1
    [ "$(mstdn_img_id "$(mstdn_gn_tag web "$1" "$2")")" = "$3" ] && [ "$(mstdn_img_id "$(mstdn_gn_tag streaming "$1" "$2")")" = "$4" ]
}
mstdn_gn_pins_ok() {   # „Pin“-Prüfung für den GhostNode-Build: Commit, Version, Abbild-IDs → 0 ok, sonst Grund in MSTDN_GN_WHY
    MSTDN_GN_WHY=""
    mstdn_gn_on || return 0
    mstdn_gn_ids_ok "${MSTDN_GN_VERSION:-}" "${MSTDN_GN_SHA:-}" "${MSTDN_GN_WEB_ID:-}" "${MSTDN_GN_STREAM_ID:-}" && return 0
    MSTDN_GN_WHY="lokale Abbilder fehlen oder passen nicht zum gebauten Stand (${MSTDN_GN_SHA:0:12})"; return 1
}

# ---- Quelle holen (Zweig ghostnode, nur Fast-Forward, ohne Signaturpflicht), Version lesen und prüfen
mstdn_gn_fetch() {   # → 0 aktualisiert/aktuell, 1 Fehler, 2 keine neue Version; Text in GN_GIT_INFO (bei umgeschriebenem Verlauf mit „kein Nachfolger“)
    local mode='' rc=0
    if [ ! -d "$MSTDN_GN_SRC/.git" ]; then   # erster Abruf: leeres Repo + origin, dann dieselbe Prüfung wie bei jedem Update
        install -d -m 0755 "$(dirname "$MSTDN_GN_SRC")" "$MSTDN_GN_SRC"
        git -c init.defaultBranch="$MSTDN_GN_BRANCH" init -q "$MSTDN_GN_SRC" && git_v "$MSTDN_GN_SRC" remote add origin "$MSTDN_GN_REPO" \
            || { GN_GIT_INFO="git init fehlgeschlagen"; return 1; }
        mode=--hard
        echo "  Erster Abruf der GhostNode-Quelle (ganze Mastodon-Historie, einige 100 MB) …"
    fi
    git_v "$MSTDN_GN_SRC" remote set-url origin "$MSTDN_GN_REPO" 2>/dev/null || true
    # Besitzerin 2026-12-20 („es kann ja eigentlich keiner ändern bei uns“): der eigene Fork wird ohne Signatur geholt – aber nur der Zweig, nur Fast-Forward
    # (umgeschriebener Verlauf = Fehler „kein Nachfolger“, nie übernommen). Wer das Skript als root aufruft, gibt damit frei. Die Passkey-Freigabe (Pin) gilt weiter.
    GN_ALLOW_UNSIGNED=1 GN_GIT_PIN=${MSTDN_GN_PIN:-} GN_GIT_BRANCH=$MSTDN_GN_BRANCH gn_git_update "$MSTDN_GN_SRC" $mode || rc=$?   # ⬆️ MSTDN_GN_PIN nur bei „mastodon forkupdate“ (Passkey-Freigabe)
    chown -R root:root "$MSTDN_GN_SRC" 2>/dev/null || true
    return $rc
}
mstdn_gn_head() { git_v "$MSTDN_GN_SRC" rev-parse -q --verify HEAD 2>/dev/null; }
mstdn_gn_src_version() {   # mstdn_gn_src_version SHA [REPO] → vX.Y.Z aus lib/mastodon/version.rb (major/minor/patch; Vorabversion → Fehler); REPO: Standard die Fork-Quelle
    git_v "${2:-$MSTDN_GN_SRC}" show "$1:lib/mastodon/version.rb" 2>/dev/null | awk '
        /def (major|minor|patch)[[:space:]]*$/ { k = $2; next }
        /def default_prerelease[[:space:]]*$/ { k = "pre"; next }
        k != "" && k != "pre" && /^[[:space:]]*[0-9]+[[:space:]]*$/ { v[k] = $1 + 0; k = ""; next }
        k == "pre" && !/^[[:space:]]*(def|end)/ { pre = $0; gsub(/[^A-Za-z0-9.]/, "", pre); k = ""; next }
        /^[[:space:]]*def / { k = "" }
        END { if (!("major" in v) || !("minor" in v) || !("patch" in v) || pre != "") exit 1; printf "v%d.%d.%d\n", v["major"], v["minor"], v["patch"] }'
}
mstdn_gn_version_ok() {   # mstdn_gn_version_ok VERSION → gleiche Version oder Update innerhalb derselben Hauptversion (Backup + Migrationen); nie zurück
    local v=$1 i=${MSTDN_INSTALLED:-}
    if [ -n "$i" ] && [ "$v" = "$i" ]; then return 0; fi
    if [ -n "$i" ] && ! mstdn_ver_lt "$v" "$i" && [ "$(echo "${v#v}" | cut -d. -f1)" = "$(echo "${i#v}" | cut -d. -f1)" ]; then
        echo "  Update mit dem GhostNode-Fork: Mastodon $i → $v (Backup, Migrationen in zwei Stufen, Prüfung)"
        return 0
    fi
    warn "Version passt nicht: GhostNode-Fork $v, installiert ${i:-?} – nichts gebaut, nichts umgeschaltet."
    if [ -n "$i" ] && mstdn_ver_lt "$v" "$i"; then warn "Der Fork ist älter als die installierte Version – kein Rückschritt der Datenbank. Fork erst nachziehen."
    else echo "    Sprung der Hauptversion nur bewusst: ghostnode mastodon quelle original → MSTDN_VERSION=$v (ghostnode versionen update mastodon) → ghostnode mastodon quelle ghostnode"; fi
    return 1
}

# ---- Bau
mstdn_gn_space_ok() {   # freier Platz unter Dockers Datenordner ≥ MSTDN_GN_MIN_DISK_MB und im Bau-Ordner ≥ MSTDN_GN_MIN_BUILD_MB → 0 ok, 1 zu wenig (Grund in MSTDN_GN_SPACE_WHY; nichts verändert)
    local disk bdisk root bd=$MSTDN_GN_BUILD_DIR
    MSTDN_GN_SPACE_WHY=''
    root=${MSTDN_DOCKER_ROOT:-$(docker info -f '{{.DockerRootDir}}' 2>/dev/null </dev/null || true)}; root=${root:-/var/lib/docker}
    while [ ! -d "$root" ] && [ "$root" != / ]; do root=$(dirname "$root"); done
    while [ ! -d "$bd" ] && [ "$bd" != / ]; do bd=$(dirname "$bd"); done
    disk=$(df -Pm "$root" 2>/dev/null | awk 'NR==2{print $4}') || disk=0
    bdisk=$(df -Pm "$bd" 2>/dev/null | awk 'NR==2{print $4}') || bdisk=0
    [[ "$disk" =~ ^[0-9]+$ ]] || disk=0; [[ "$bdisk" =~ ^[0-9]+$ ]] || bdisk=0
    if [ "$disk" -lt "$MSTDN_GN_MIN_DISK_MB" ]; then
        MSTDN_GN_SPACE_WHY="Zu wenig Platz für den Bau: $(( disk / 1024 )) GB frei unter $root, nötig ≈ $(( MSTDN_GN_MIN_DISK_MB / 1024 )) GB – nichts gebaut, nichts verändert (aufräumen: docker builder prune -f --filter until=168h && docker image prune -f)."; return 1
    fi
    if [ "$bdisk" -lt "$MSTDN_GN_MIN_BUILD_MB" ]; then
        MSTDN_GN_SPACE_WHY="Zu wenig Platz im Bau-Ordner: $(( bdisk / 1024 )) GB frei unter $bd, nötig ≈ $(( MSTDN_GN_MIN_BUILD_MB / 1024 )) GB – nichts gebaut, nichts verändert."; return 1
    fi
}
mstdn_gn_resources_ok() {   # freier RAM + Swap ≥ MSTDN_GN_MIN_MEM_MB, dazu mstdn_gn_space_ok (Docker-Ordner + Bau-Ordner)
    local mem
    mem=$(awk '/^MemAvailable:/{a=$2} /^SwapFree:/{s=$2} END{print int((a+s)/1024)}' "${MSTDN_MEMINFO:-/proc/meminfo}" 2>/dev/null) || mem=0
    if [ "${mem:-0}" -lt "$MSTDN_GN_MIN_MEM_MB" ]; then
        warn "Zu wenig Arbeitsspeicher für den Bau: ${mem:-0} MB frei (RAM + Swap), nötig ≈ $MSTDN_GN_MIN_MEM_MB MB – nichts gebaut. Swap anlegen oder Dienste pausieren."; return 1
    fi
    mstdn_gn_space_ok || { warn "$MSTDN_GN_SPACE_WHY"; return 1; }
}
mstdn_gn_prune() {   # nach erfolgreichem Umbau und in der Nacht: Bau-Zwischenspeicher älter als MSTDN_GN_PRUNE_AGE + „dangling“-Abbilder (ohne Namen) entfernen – nie benannte Abbilder (laufender Stand, Rücknahme-Pins ghostnode/mastodon…:<version>-gn-<sha>); Fehler egal
    command -v docker >/dev/null 2>&1 || return 0
    ( umask 077; : >> "$MSTDN_BUILD_LOG" ) 2>/dev/null || true   # neues Bau-Protokoll nur für root lesbar
    { echo "== $(date '+%F %T') Aufräumen: Bau-Zwischenspeicher älter als $MSTDN_GN_PRUNE_AGE, Abbilder ohne Namen"
      docker builder prune -f --filter "until=$MSTDN_GN_PRUNE_AGE" </dev/null 2>&1 | tail -n 2
      docker image prune -f </dev/null 2>&1 | tail -n 2; } >>"$MSTDN_BUILD_LOG" 2>&1 || true
    return 0
}
mstdn_gn_docker_build() {   # mstdn_gn_docker_build ARGS… – niedrige CPU-/E/A-Priorität, Ausgabe nur ins Bau-Protokoll
    local pre=(); command -v nice >/dev/null && pre+=(nice -n 10); command -v ionice >/dev/null && pre+=(ionice -c 3)
    DOCKER_BUILDKIT=1 "${pre[@]}" docker build "$@" </dev/null >>"$MSTDN_BUILD_LOG" 2>&1
}
mstdn_gn_patch_kofi() {   # mstdn_gn_patch_kofi VERZEICHNIS → Ko-fi-Link-Patch auf den entpackten Fork legen; 0 angewendet/schon enthalten, 1 nicht angewendet (nur Warnung, nie Abbruch)
    local dir=$1 patch; patch=$(mstdn_themes_dir)/mastodon-kofi-linkfooter.patch
    [ -f "$patch" ] || { warn "Ko-fi-Link: Patch-Datei fehlt ($patch) – Mastodon wird ohne den Link gebaut."; return 1; }
    if grep -q ghostnodeKofiUrl "$dir/app/javascript/mastodon/features/ui/components/link_footer.tsx" 2>/dev/null; then ok "Ko-fi-Link: im Fork schon enthalten"; return 0; fi
    if ( cd "$dir" && git apply --check "$patch" ) >>"$MSTDN_BUILD_LOG" 2>&1 && ( cd "$dir" && git apply "$patch" ) >>"$MSTDN_BUILD_LOG" 2>&1; then
        ok "Ko-fi-Link im Fuß: Patch angewendet"; return 0
    fi
    warn "Ko-fi-Link: Patch passt nicht zu diesem Mastodon-Stand – Bau läuft ohne den Link weiter (Patch erneuern: server/themes/mastodon-kofi-linkfooter.patch)."
    return 1
}
mstdn_gn_built_already() {   # mstdn_gn_built_already SHA VERSION → 0, wenn genau dieser Stand schon gebaut ist (Abbild-IDs stimmen)
    local b=(); read -r -a b <<<"${MSTDN_GN_BUILT:-}"
    [ "${b[0]:-}" = "$1" ] && [ "${b[1]:-}" = "$2" ] && mstdn_gn_ids_ok "$2" "$1" "${b[2]:-}" "${b[3]:-}"
}
mstdn_gn_build() {   # mstdn_gn_build SHA VERSION → baut Web + Streaming (oder nutzt einen geprüften, schon gebauten Stand); Ergebnis in MSTDN_GN_BUILT
    local sha=$1 ver=$2 web st dir=$MSTDN_GN_BUILD_DIR rc=0 reg=() b=()
    if mstdn_gn_built_already "$sha" "$ver"; then
        ok "GhostNode-Build ${sha:0:12} ist schon gebaut (Abbild-IDs geprüft)"; return 0
    fi
    mstdn_gn_resources_ok || return 1
    web=$(mstdn_gn_tag web "$ver" "$sha"); st=$(mstdn_gn_tag streaming "$ver" "$sha")
    ( umask 077; : >> "$MSTDN_BUILD_LOG" ); chmod 600 "$MSTDN_BUILD_LOG" 2>/dev/null || true
    printf '\n==== %s Bau %s (Mastodon %s)\n' "$(date '+%F %T')" "$sha" "$ver" >> "$MSTDN_BUILD_LOG"
    echo "  Baue Mastodon $ver aus dem GhostNode-Fork (${sha:0:12}) – das dauert meist 20–30 Minuten. Protokoll: $MSTDN_BUILD_LOG"
    rm -rf "${dir:?}"; install -d -m 0700 "$dir"
    git_v "$MSTDN_GN_SRC" archive --format=tar "$sha" | tar -x -C "$dir" || { rm -rf "${dir:?}"; warn "Quelle ließ sich nicht entpacken – nichts gebaut."; return 1; }
    [ -f "$dir/Dockerfile" ] && [ -f "$dir/streaming/Dockerfile" ] || { rm -rf "${dir:?}"; warn "Dockerfile oder streaming/Dockerfile fehlt im Fork – nichts gebaut."; return 1; }
    mstdn_gn_patch_kofi "$dir" || true   # Zusatz-Patch; Fehler warnt nur, der Bau läuft ohne den Link weiter
    [[ "${MSTDN_BUILD_REGISTRY:-}" =~ ^[a-z0-9.-]+(:[0-9]{1,5})?(/[a-z0-9._-]+)*$ ]] && reg=(--build-arg "BASE_REGISTRY=$MSTDN_BUILD_REGISTRY")
    mstdn_gn_docker_build -f "$dir/Dockerfile" -t "$web" --build-arg "SOURCE_COMMIT=$sha" "${reg[@]}" "$dir" \
        && mstdn_gn_docker_build -f "$dir/streaming/Dockerfile" -t "$st" "${reg[@]}" "$dir" || rc=1
    rm -rf "${dir:?}"
    if [ "$rc" != 0 ]; then
        warn "Bau fehlgeschlagen – Mastodon läuft unverändert weiter. Protokoll: $MSTDN_BUILD_LOG"
        tail -n 8 "$MSTDN_BUILD_LOG" 2>/dev/null | cut -c1-200 | sed 's/^/    /' || true
        return 1
    fi
    b=("$sha" "$ver" "$(mstdn_img_id "$web")" "$(mstdn_img_id "$st")")
    mstdn_gn_ids_ok "$ver" "$sha" "${b[2]}" "${b[3]}" || { warn "Gebaute Abbilder nicht auffindbar – Protokoll: $MSTDN_BUILD_LOG"; return 1; }
    MSTDN_GN_BUILT="${b[*]}"; mstdn_save
    ok "Gebaut: $web + $st"
}

# ---- Umschalten mit Rücknahme
mstdn_backup_before() {   # mstdn_backup_before ANLASS → 0 Backup ok, 1 fehlgeschlagen/nicht möglich (Aufrufer ändert dann nichts)
    if [ "${MSTDN_BACKUP_FRESH:-0}" = 1 ]; then ok "Backup vor: $1 (eben erst gemacht)"; return 0; fi   # R8: das automatische Update hat es soeben selbst gemacht (nie ohne eigenes Backup gesetzt)
    [ -x "$MSTDN_BACKUP_BIN" ] || { warn "ghostnode-backup fehlt ($MSTDN_BACKUP_BIN) – ohne Backup keine Änderung ($1)."; return 1; }
    local brc=0; run_backup "$MSTDN_BACKUP_BIN" || brc=$?
    case $brc in
        0) ok "Backup vor: $1" ;;
        3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt. Weiter: $1." ;;
        *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2
           warn "Backup fehlgeschlagen (Code $brc, Grund oben) – $1 abgebrochen (nichts verändert)."; return 1 ;;
    esac
}
mstdn_health() {   # Web /health und Streaming-Health direkt an den lokalen Ports – beide „OK“ (wartet, bis Puma hochgefahren ist)
    local i w s
    for i in $(seq 1 "$MSTDN_HEALTH_TRIES"); do
        w=$(curl --noproxy '*' -s -m 10 -H "Host: $MSTDN_HOST" -H 'X-Forwarded-Proto: https' "http://127.0.0.1:$MSTDN_WEB_PORT/health" 2>/dev/null </dev/null) || w=""
        s=$(curl --noproxy '*' -s -m 10 "http://127.0.0.1:$MSTDN_STREAM_PORT/api/v1/streaming/health" 2>/dev/null </dev/null) || s=""
        if [[ "$w" == OK* && "$s" == OK* ]]; then
            [ "${MSTDN_HEALTH_DEEP:-0}" = 1 ] || return 0   # R8: beim automatischen Update zusätzlich Sidekiq + Akteur (/actor)
            mstdn_health_deep && return 0
        fi
        [ "$i" -lt "$MSTDN_HEALTH_TRIES" ] && sleep "$MSTDN_HEALTH_SLEEP"
    done
    return 1
}
mstdn_switch_vars() {   # mstdn_switch_vars QUELLE SHA VERSION WEB-ID STREAM-ID [TAG [BASIS [UPSTREAM-TAG]]] – setzt die Quelle (ohne zu speichern); TAG = Release-Tag ghostsozial-vX.Y.Z (R8) oder leer; BASIS/UPSTREAM-TAG nur bei einem lokalen Merge-Commit des Servers
    MSTDN_SOURCE=$1; MSTDN_GN_SHA=$2; MSTDN_GN_VERSION=$3; MSTDN_GN_WEB_ID=$4; MSTDN_GN_STREAM_ID=$5; MSTDN_GN_TAG=${6:-}; MSTDN_GN_BASE=${7:-}; MSTDN_GN_UP=${8:-}
}
mstdn_switch() {   # mstdn_switch QUELLE SHA VERSION WEB-ID STREAM-ID ZIELVERSION → 0 umgeschaltet + gesund, 1 abgebrochen/zurückgenommen
    local new_inst=$6 old_inst=${MSTDN_INSTALLED:-} yml=$MSTDN_COMPOSE_DIR/docker-compose.yml bak
    local old=("$MSTDN_SOURCE" "${MSTDN_GN_SHA:-}" "${MSTDN_GN_VERSION:-}" "${MSTDN_GN_WEB_ID:-}" "${MSTDN_GN_STREAM_ID:-}" "${MSTDN_GN_TAG:-}" "${MSTDN_GN_BASE:-}" "${MSTDN_GN_UP:-}")
    MSTDN_MIG_RAN=0; MSTDN_PAST_NORETURN=0
    [ -f "$yml" ] || { warn "Compose-Datei fehlt ($yml) – zuerst: ghostnode mastodon install"; return 1; }
    mstdn_backup_before "Umschalten der Mastodon-Quelle" || return 1
    MSTDN_SWITCH_TRIED=1
    bak=$(mktemp "$MSTDN_COMPOSE_DIR/.compose.vorher.XXXXXX"); cp -a "$yml" "$bak"
    ( umask 077; : >> "$MSTDN_LOG" ); chmod 600 "$MSTDN_LOG" 2>/dev/null || true
    mstdn_switch_vars "$1" "$2" "$3" "$4" "$5" "${MSTDN_GN_TAG_NEXT:-}" "${MSTDN_GN_BASE_NEXT:-}" "${MSTDN_GN_UP_NEXT:-}"
    mstdn_files
    mstdn_gn_env || true   # R8: SOURCE_TAG/GHOSTSOZIAL_VERSION/UPDATE_CHECK_URL passend zum neuen Stand (vor dem Neustart)
    echo "  Umschalten auf: $(mstdn_src_name) – Migrationen, Neustart, Prüfung (/health) …"
    if [ -n "$old_inst" ] && [ "$new_inst" != "$old_inst" ]; then mstdn_switch_upgrade "$new_inst" "$old_inst" "$bak" "${old[@]}"; return $?; fi
    if mstdn_run_log mstdn_dc up -d db redis && mstdn_db_wait && [ "$(mstdn_has_schema)" = t ] && mstdn_migrate_update && mstdn_health; then
        MSTDN_INSTALLED=$new_inst; mstdn_save; rm -f "$bak"; mstdn_state
        ok "Mastodon läuft mit: $(mstdn_src_name) – /health OK"
        return 0
    fi
    warn "Umschalten fehlgeschlagen – nehme zurück (alte Abbilder, alte Compose-Datei) …"
    mstdn_switch_vars "${old[@]}"; MSTDN_INSTALLED=$old_inst
    mv -f "$bak" "$yml"; mstdn_save; mstdn_gn_env || true
    mstdn_run_log mstdn_dc up -d --remove-orphans || true
    if mstdn_health; then warn "Zurückgenommen – Mastodon läuft wieder mit: $(mstdn_src_name). Protokoll: $MSTDN_LOG"
    else fail "Mastodon antwortet auch nach der Rücknahme nicht – Protokoll: $MSTDN_LOG · Backup: /var/backups/ghostnode · ghostnode mastodon logs"; fi
    mstdn_state
    return 1
}
# Versionswechsel beim Umschalten (z. B. Fork v5.0.0 → v5.0.1): Stufe 1 = Migrationen vor dem Neustart (abwärtsverträglich, so gebaut
# für laufende Updates), Neustart, /health – Fehler hier → Rücknahme auf die alten Abbilder ist sicher. Stufe 2 = Migrationen nach dem
# Neustart (Post-Deployment, passen nicht mehr zum alten Code) – Fehler hier → KEINE Rücknahme der Abbilder, klare Meldung + Backup-Pfad.
mstdn_switch_upgrade() {   # mstdn_switch_upgrade NEU ALT BAK ALTE-VARS… → 0 ok, 1 Fehler
    local new_inst=$1 old_inst=$2 bak=$3 yml=$MSTDN_COMPOSE_DIR/docker-compose.yml; shift 3
    if mstdn_run_log mstdn_dc up -d db redis && mstdn_db_wait && [ "$(mstdn_has_schema)" = t ] \
       && { MSTDN_MIG_RAN=1; mstdn_run_log mstdn_dc run --rm -T -e SKIP_POST_DEPLOYMENT_MIGRATIONS=true web bundle exec rails db:migrate; } \
       && mstdn_run_log mstdn_dc up -d --remove-orphans && mstdn_health; then
        MSTDN_INSTALLED=$new_inst; mstdn_save; rm -f "$bak"; mstdn_state
        MSTDN_PAST_NORETURN=1   # R8: neue Abbilder laufen und gelten – Rücknahme der Abbilder wäre ab hier unsicher (Post-Deployment-Migrationen)
        if mstdn_run_log mstdn_dc run --rm -T web bundle exec rails db:migrate && mstdn_health; then
            ok "Mastodon läuft mit: $(mstdn_src_name) – Update $old_inst → $new_inst, /health OK"; return 0
        fi
        fail "Update auf $new_inst: Migrationen nach dem Neustart fehlgeschlagen – $(mstdn_src_name) bleibt aktiv (Rücknahme wäre hier unsicher). Protokoll: $MSTDN_LOG · Backup: /var/backups/ghostnode"
        return 1
    fi
    warn "Update auf $new_inst fehlgeschlagen (vor den Post-Deployment-Migrationen) – nehme zurück (alte Abbilder, alte Compose-Datei) …"
    mstdn_switch_vars "$@"; MSTDN_INSTALLED=$old_inst
    mv -f "$bak" "$yml"; mstdn_save; mstdn_gn_env || true
    mstdn_run_log mstdn_dc up -d --remove-orphans || true
    if mstdn_health; then warn "Zurückgenommen – Mastodon läuft wieder mit: $(mstdn_src_name) ($old_inst). Protokoll: $MSTDN_LOG"
    else fail "Mastodon antwortet auch nach der Rücknahme nicht – Protokoll: $MSTDN_LOG · Backup: /var/backups/ghostnode · ghostnode mastodon logs"; fi
    mstdn_state
    return 1
}
MSTDN_CSS_STRIP_RB='n = ENV["GN_SECTION"].to_s; abort "GNSTRIP=bad" unless n.match?(/\Aghostnode-[a-z]+\z/)
a = "/* >>> #{n} */"; z = "/* <<< #{n} */"
old = Setting.custom_css.to_s.dup.force_encoding("UTF-8")
if old.include?(a) && old.include?(z)
  neu = old.gsub(/\s*#{Regexp.escape(a)}.*?#{Regexp.escape(z)}/m, "").strip
  Setting.custom_css = (neu.empty? ? nil : neu + "\n"); Rails.cache.delete(:setting_digest_custom_css); puts "GNSTRIP=removed"
else puts "GNSTRIP=same" end'
mstdn_css_strip() {   # mstdn_css_strip ABSCHNITT NAME – markierten Abschnitt aus dem eigenen CSS nehmen → 0 entfernt/nicht da (MSTDN_CSS_STRIPPED), 1 Fehler
    local out; MSTDN_CSS_STRIPPED=0
    out=$(mstdn_rails_in -e "GN_SECTION=$1" web bin/rails runner "$MSTDN_CSS_STRIP_RB" </dev/null 2>>"$MSTDN_LOG") || true
    case "$out" in
        *GNSTRIP=removed*) MSTDN_CSS_STRIPPED=1; ok "Mastodon: $2 ist im GhostNode-Build eingebaut – Abschnitt im eigenen CSS entfernt" ;;
        *GNSTRIP=same*) ok "Mastodon: $2 ist im GhostNode-Build eingebaut (kein eigenes CSS nötig)" ;;
        *) warn "Mastodon: eigenes CSS ($2) nicht geprüft – läuft Mastodon? Protokoll: $MSTDN_LOG"; return 1 ;;
    esac
}
mstdn_gn_after_switch() {   # nach dem Wechsel auf den Fork: eingebaute Teile nicht doppelt (Look + Rollen-Abzeichen aus dem eigenen CSS)
    mstdn_theme_apply an || true
    if mstdn_css_strip ghostnode-rollen "Rollen-Abzeichen" && [ "$MSTDN_CSS_STRIPPED" = 1 ]; then MSTDN_GN_ROLLEN_CSS=1; mstdn_save; fi
}
mstdn_orig_after_switch() {   # zurück auf die offiziellen Abbilder: Look wieder als eigenes CSS, Rollen-Abzeichen, falls vorher entfernt
    if [ "$MSTDN_THEME" = 1 ]; then mstdn_theme_apply an || true; fi
    if [ "${MSTDN_GN_ROLLEN_CSS:-0}" = 1 ]; then
        if ( mstdn_rollen ) >>"$MSTDN_LOG" 2>&1; then MSTDN_GN_ROLLEN_CSS=0; mstdn_save; ok "Rollen-Abzeichen wieder im eigenen CSS"
        else warn "Rollen-Abzeichen nicht wieder geschrieben – von Hand: ghostnode mastodon farben"; fi
    fi
}
mstdn_gn_activate() {   # mstdn_gn_activate SHA → Version prüfen, bauen (falls nötig), umschalten (mit Rücknahme)
    local sha=$1 ver b=() was_gn=0 old_sha=${MSTDN_GN_SHA:-} old_ver=${MSTDN_GN_VERSION:-}
    ver=$(mstdn_gn_src_version "$sha") || { warn "lib/mastodon/version.rb im Fork nicht lesbar (oder Vorabversion) – nichts gebaut."; return 1; }
    mstdn_gn_version_ok "$ver" || return 1
    mstdn_gn_build "$sha" "$ver" || return 1
    read -r -a b <<<"$MSTDN_GN_BUILT"
    mstdn_gn_on && was_gn=1
    MSTDN_GN_TAG_NEXT=$(mstdn_tag_at "${MSTDN_GN_BASE_NEXT:-$sha}")   # R8: Release-Tag auf diesem Commit (Quell-Link + Versionsanzeige); leer = Entwicklungsstand; bei einem lokalen Merge der Tag der freigegebenen Basis
    mstdn_switch ghostnode "$sha" "$ver" "${b[2]}" "${b[3]}" "$ver" || { MSTDN_GN_TAG_NEXT=''; return 1; }
    MSTDN_GN_TAG_NEXT=''
    mstdn_gn_after_switch
    if [ "$was_gn" = 1 ] && [ -n "$old_sha" ] && [ "$old_sha" != "$sha" ]; then   # vorheriger Build wird nicht mehr gebraucht (Platz)
        docker image rm "$(mstdn_gn_tag web "$old_ver" "$old_sha")" "$(mstdn_gn_tag streaming "$old_ver" "$old_sha")" </dev/null >/dev/null 2>&1 || true
    fi
    mstdn_gn_prune
}
mstdn_gn_refresh() {   # aus install/update (Quelle ghostnode): neuer Commit des Zweigs → bauen + umschalten; sonst bleibt das laufende Abbild
    local rc=0 head b=() cur
    # der nächtliche „update --auto“ holt den Fork nicht (er rollt ohnehin nichts aus): geholt wird nur im eigenen Zeitplan, und nur mit dem Schalter
    # „Automatische Updates“ an – aus = nichts wird geholt. Fehlt die Quelle ganz (Neuaufbau), wird sie auch nachts geholt.
    if [ "${AUTO_RUN:-0}" != 1 ] || [ ! -d "$MSTDN_GN_SRC/.git" ]; then
        mstdn_gn_fetch || rc=$?
        [ "$rc" = 0 ] || warn "GhostNode-Quelle: $GN_GIT_INFO – Mastodon bleibt auf ${MSTDN_GN_SHA:0:12}"
    fi
    if mstdn_up_local_missing; then   # lokaler Merge nicht in der Quelle (Neuaufbau des Servers, Quelle gelöscht) → Fork-Basis + Upstream-Tag neu zusammensetzen
        if [ "${AUTO_RUN:-0}" = 1 ] && mstdn_gn_pins_ok; then warn "Lokaler Merge ${MSTDN_GN_SHA:0:12} fehlt in der Quelle – Mastodon läuft weiter; neu zusammensetzen: ghostnode update (von Hand)"
        else mstdn_up_restore || warn "Mastodon: lokaler Merge nicht neu zusammengesetzt – siehe oben (ROOTSERVER.md → Mastodon-Fork, Neuaufbau)"; fi
    fi
    if [ "${AUTO_RUN:-0}" = 1 ]; then head=${MSTDN_GN_SHA:-}   # R8: der nächtliche „update --auto“ rollt keinen neuen Fork-Stand aus – das tut nur der eigene Zeitplan (ghostnode mastodon autoupdate)
    elif mstdn_gn_target; then head=$MSTDN_TARGET_SHA; else head=""; fi   # Zweigstand (MSTDN_GN_TAGMODE=tag: nur ein gültig signierter Release-Tag)
    cur=${MSTDN_GN_BASE:-${MSTDN_GN_SHA:-}}
    if [ -n "$head" ] && [ "$head" != "${MSTDN_GN_SHA:-}" ] && [ -n "$cur" ] && ! git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$cur" "$head" 2>/dev/null </dev/null; then
        # nie zurück, nie seitwärts – auch nicht, wenn die Quelle neu geholt wurde (erster Abruf ohne Vergleich) und der Fork inzwischen umgeschrieben ist
        warn "Fork-Stand ${head:0:12} ist kein Nachfolger des laufenden Stands ${cur:0:12} (Force-Push?) – nicht übernommen. Bewusst übernehmen: ghostnode mastodon quelle ghostnode"
        head=''
    fi
    if [ -n "$head" ] && [ "$head" != "${MSTDN_GN_SHA:-}" ]; then
        echo "  Neue Version des GhostNode-Forks: ${head:0:12} (läuft: ${MSTDN_GN_SHA:0:12})"
        mstdn_gn_activate "$head" || { warn "Mastodon bleibt auf ${MSTDN_GN_SHA:0:12}"; return 1; }
        return 0
    fi
    if ! mstdn_gn_pins_ok; then   # gleicher Stand, aber Abbilder weg (z. B. docker image prune) → denselben Commit neu bauen
        warn "GhostNode-Abbilder für ${MSTDN_GN_SHA:0:12} fehlen – baue denselben Stand neu"
        mstdn_gn_build "$MSTDN_GN_SHA" "$MSTDN_GN_VERSION" || return 1
        read -r -a b <<<"$MSTDN_GN_BUILT"; MSTDN_GN_WEB_ID=${b[2]}; MSTDN_GN_STREAM_ID=${b[3]}; mstdn_save
        return 0
    fi
    ok "GhostNode-Build ${MSTDN_GN_SHA:0:12} ist aktuell – kein Neubau"
}
mstdn_to_ghostnode() {   # „quelle ghostnode“
    local rc=0 head
    step "Mastodon-Quelle: GhostNode-Fork ($MSTDN_GN_REPO, Zweig $MSTDN_GN_BRANCH)"
    mstdn_gn_fetch || rc=$?
    case $rc in
        0) ok "Quelle: $GN_GIT_INFO" ;;
        2) warn "Quelle: $GN_GIT_INFO" ;;
        *) warn "Quelle nicht geholt: $GN_GIT_INFO – nichts geändert."; return 1 ;;
    esac
    if mstdn_up_local_missing; then   # Neuaufbau: lokaler Merge fehlt → Fork-Basis + Upstream-Tag neu zusammensetzen (gleiche Version); geht das nicht, bleibt der Zweigstand (Version ≥ installiert)
        mstdn_up_restore || warn "Lokaler Merge nicht neu zusammengesetzt – versuche den Zweigstand des Forks (nur mit Mastodon ≥ ${MSTDN_INSTALLED:-?})."
    fi
    mstdn_gn_target || { warn "Kein passender Stand des Forks – nichts gebaut, Mastodon bleibt bei: $(mstdn_src_name)."; return 1; }
    head=$MSTDN_TARGET_SHA
    if mstdn_gn_on && [ "$head" = "${MSTDN_GN_SHA:-}" ] && mstdn_gn_pins_ok; then ok "Mastodon läuft schon mit: $(mstdn_src_name)"; return 0; fi
    mstdn_gn_activate "$head"
}
mstdn_ver_lt() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "${1#v}" "${2#v}" | sort -V | head -n1)" = "${1#v}" ]; }
mstdn_to_original() {   # „quelle original“: zurück auf die festen offiziellen Abbilder (Tag + Digest)
    local p
    step "Mastodon-Quelle: offizielle Abbilder ($MSTDN_VERSION)"
    if ! mstdn_gn_on; then ok "Mastodon nutzt schon die offiziellen Abbilder ($MSTDN_VERSION)."; return 0; fi
    mstdn_pins_ok || { warn "Offizielle Abbilder nicht fest eingetragen – nichts geändert."; return 1; }
    if mstdn_ver_lt "$MSTDN_VERSION" "${MSTDN_INSTALLED:-v0.0.0}"; then
        warn "Fest eingetragen ist $MSTDN_VERSION, installiert ist ${MSTDN_INSTALLED:-?} – kein Rückschritt der Datenbank. Zuerst MSTDN_VERSION ≥ ${MSTDN_INSTALLED:-?} (ghostnode versionen update mastodon)."; return 1
    fi
    [ "$MSTDN_VERSION" = "${MSTDN_INSTALLED:-}" ] || echo "  Hinweis: zugleich Update ${MSTDN_INSTALLED:-?} → $MSTDN_VERSION (Migrationen nach dem Backup)."
    for p in "$MSTDN_IMAGE" "$MSTDN_STREAMING_IMAGE"; do
        docker image inspect "$p" </dev/null >/dev/null 2>&1 || mstdn_run_log docker pull -q "$p" </dev/null \
            || { warn "Abbild nicht ladbar ($p) – nichts geändert. Protokoll: $MSTDN_LOG"; return 1; }
    done
    MSTDN_GN_TAG_NEXT=''
    mstdn_switch original "" "" "" "" "$MSTDN_VERSION" || return 1
    mstdn_orig_after_switch
}
mstdn_quelle_cmd() {   # ghostnode mastodon quelle [status|original|ghostnode]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-status}" in
        status)
            echo "Mastodon-Quelle: $(mstdn_src_name)"
            if mstdn_gn_on; then if mstdn_gn_pins_ok; then echo "  Abbilder: $(mstdn_img web) · $(mstdn_img streaming) (IDs geprüft)"; else echo "  ⚠ $MSTDN_GN_WHY"; fi; fi
            if mstdn_gn_head >/dev/null; then echo "  Fork-Quelle: $MSTDN_GN_SRC ($(git_v "$MSTDN_GN_SRC" log -1 --format='%h %cs' 2>/dev/null), Zweig $MSTDN_GN_BRANCH)"
            else echo "  Fork-Quelle: noch nicht geholt (ghostnode mastodon quelle ghostnode)"; fi
            echo "  Ändern: ghostnode mastodon quelle original|ghostnode · nur bauen: ghostnode mastodon bauen" ;;
        ghostnode|fork) mstdn_to_ghostnode || exit 1; mstdn_autoup_cron ;;
        original|offiziell|upstream) mstdn_to_original || exit 1; mstdn_autoup_cron ;;
        *) die "Aufruf: ghostnode mastodon quelle [status|original|ghostnode]" ;;
    esac
}
mstdn_forkupdate_cmd() {   # ghostnode mastodon forkupdate – ⬆️ nur aus dem Root-Agent nach Passkey-Freigabe (update_commit mastodon): Fork-Quelle mit Einmal-Pin
    # holen, dann wie beim Update bauen + umschalten (gleiche Versionsregel: gleiche Hauptversion, nie zurück; Backup + Rücknahme wie immer)
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    mstdn_gn_on || die "Mastodon nutzt die offiziellen Abbilder – Fork-Updates nur mit „ghostnode mastodon quelle ghostnode“."
    local rc=0 head
    step "Mastodon: GhostNode-Fork aktualisieren (freigegebener Commit)"
    MSTDN_GN_PIN=mastodon mstdn_gn_fetch || rc=$?
    [ "$rc" = 0 ] || die "GhostNode-Quelle: $GN_GIT_INFO – Mastodon bleibt auf ${MSTDN_GN_SHA:0:12}"
    ok "Quelle: $GN_GIT_INFO"
    head=$(mstdn_gn_head) || die "Fork-Quelle ohne Stand – nichts gebaut."
    if [ "$head" = "${MSTDN_GN_SHA:-}" ] && mstdn_gn_pins_ok; then ok "GhostNode-Build ${head:0:12} läuft schon"; return 0; fi
    mstdn_gn_activate "$head" || { warn "Mastodon bleibt auf ${MSTDN_GN_SHA:0:12}"; exit 1; }
}
mstdn_bauen_cmd() {   # ghostnode mastodon bauen – Quelle holen, Version prüfen, Abbilder bauen (ohne umzuschalten)
    local rc=0 head ver
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    step "Mastodon: GhostNode-Fork bauen"
    mstdn_gn_fetch || rc=$?
    case $rc in 0) ok "Quelle: $GN_GIT_INFO" ;; 2) warn "Quelle: $GN_GIT_INFO" ;; *) die "Quelle nicht geholt: $GN_GIT_INFO" ;; esac
    mstdn_gn_target || die "Kein passender Stand des Forks – nichts gebaut."
    head=$MSTDN_TARGET_SHA
    ver=$(mstdn_gn_src_version "$head") || die "lib/mastodon/version.rb im Fork nicht lesbar (oder Vorabversion) – nichts gebaut."
    mstdn_gn_version_ok "$ver" || exit 1
    mstdn_gn_build "$head" "$ver" || exit 1
    if mstdn_gn_on && [ "$head" = "${MSTDN_GN_SHA:-}" ]; then echo "  Läuft bereits."; else echo "  Einschalten: ghostnode mastodon quelle ghostnode"; fi
}
# ---------------------------------------------------------------- R8 (2026-12-20): Betrieb – Release-Tags, Quell-Link (AGPL §13), Update-Prüfung aus, automatische Updates
# Eigene Umsetzung nach docs/PLAN.md §16 (Projekt ghostnode-labs/ghostsozials, Etappe R8) und der US-Prüfung R0 (docs/us-integrations.md im Fork).
#   Release      Tag ghostsozial-v<X.Y.Z> auf dem Zweig ghostnode (Quell-Link/Version/Sicherheitsmarke). Seit 2026-12-20 wird der Zweigstand übernommen
#                (MSTDN_GN_TAGMODE=auto|head); nur mit MSTDN_GN_TAGMODE=tag wird ausschließlich ein gültig signierter Tag gebaut (wie in R8).
#   Quell-Link   SOURCE_TAG = laufender Tag (sonst der volle Commit), GITHUB_REPOSITORY = ghostnode-labs/mastodon (AGPL §13: der Link zeigt genau den laufenden Stand).
#   Version      GHOSTSOZIAL_VERSION = Tag ohne Vorsatz (X.Y.Z, ohne Tag „0.0.0-dev.<sha12>“) → die Oberfläche zeigt „Mastodon v{Upstream} – GhostSozial v{unser}“ (Etappe R3 liest es).
#   Update-Prüfung UPDATE_CHECK_URL= (leer = aus): Mastodons Prüfung läuft über api.joinmastodon.org auf dem US-CDN Fastly (CLOUD Act) – nur mit --update-check=an.
#   Tag-Format   (Upstream-Workflow, verbindlich) annotierter Tag ghostsozial-v<MAJOR>.<MINOR>.<PATCH>; Nachricht: „GhostSocials 1.2.4 (Upstream Mastodon v5.0.5)“, Leerzeile,
#                „UPSTREAM: v5.0.5“, „SECURITY: yes“ – nur genau die Zeile „SECURITY: yes“ = Sicherheitsrelease; fehlt sie oder „SECURITY: no“ = normal.
#                Signatur: nur im Modus tag nötig; sonst keine (Besitzerin 2026-12-20: „es kann ja eigentlich keiner ändern bei uns“).
#   Auto-Update  täglich 03:30 (cron, nach dem Backup 03:17): neuer Fork-Stand im nächsten Lauf; Upstream: Patch nächste Nacht, Minor Nacht auf Freitag (Europe/Berlin), Major nie;
#                je Lauf: ghostnode-backup → bauen → eigener Datenbank-Dump (direkt vor den Migrationen) → Migrationen → Prüfung (Web, Streaming, Sidekiq, Akteur /actor) → sonst Rücknahme + Meldung.
MSTDN_TAG_RE='^ghostsozial-v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$'
MSTDN_SRC_SLUG=ghostnode-labs/mastodon
MSTDN_UPDATE_CHECK_URL=https://api.joinmastodon.org/update-check
MSTDN_AUTOUP_CRON=/etc/cron.d/ghostnode-mastodon-autoupdate
MSTDN_AUTOUP_STATE=$CONF_DIR/mastodon-autoupdate.json   # 0600 root: letzter Lauf {at,result,from,to,kind,tick_at,tick}
MSTDN_AUTOUP_DAY=5                                       # date +%u: 5 = Freitag (Nacht Donnerstag → Freitag)
MSTDN_AUTOUP_TZ=Europe/Berlin
mstdn_rollback_dir() { echo "${MSTDN_ROLLBACK_DIR:-$MSTDN_DATA/rollback}"; }   # Datenbank-Sicherungen vor Updates (0700, nie im Medien-Backup)
mstdn_tag_ok() { [[ "${1:-}" =~ $MSTDN_TAG_RE ]]; }
mstdn_tag_ver() { echo "${1#ghostsozial-v}"; }
mstdn_tag_sha() { mstdn_tag_ok "${1:-}" && git_v "$MSTDN_GN_SRC" rev-parse -q --verify "refs/tags/$1^{commit}" 2>/dev/null </dev/null; }
mstdn_tag_at() {   # mstdn_tag_at SHA → höchster Release-Tag auf diesem Commit (leer = keiner)
    local t best=''
    [[ "${1:-}" =~ ^[0-9a-f]{40}$ ]] || return 0
    for t in $(git_v "$MSTDN_GN_SRC" tag --points-at "$1" 2>/dev/null </dev/null); do
        mstdn_tag_ok "$t" || continue
        if [ -z "$best" ] || [ "$(printf '%s\n%s\n' "$(mstdn_tag_ver "$t")" "$(mstdn_tag_ver "$best")" | sort -V | tail -n1)" = "$(mstdn_tag_ver "$t")" ]; then best=$t; fi
    done
    echo "$best"
}
mstdn_tag_verified() {   # mstdn_tag_verified TAG SHA → 0 gültig signiert (Tag oder Commit; Schlüssel wie bei allen Modulen) oder Prüfung bewusst aus (--unsigned von Hand)
    [ "${GN_ALLOW_UNSIGNED:-0}" = 1 ] && return 0
    signing_configured || return 1
    git_v "$MSTDN_GN_SRC" verify-tag "refs/tags/$1" >/dev/null 2>&1 </dev/null && return 0
    git_v "$MSTDN_GN_SRC" verify-commit "$2" >/dev/null 2>&1 </dev/null
}
mstdn_tag_security() {   # mstdn_tag_security TAG SHA → 0 Sicherheitsrelease: Zeile „SECURITY: yes“ (genau so, am Zeilenanfang) in der Tag-Nachricht; fehlt sie oder „SECURITY: no“ = normal
    git_v "$MSTDN_GN_SRC" tag -l --format='%(contents)' "$1" 2>/dev/null </dev/null | grep -x 'SECURITY: yes' >/dev/null
}
mstdn_tag_upstream() {   # mstdn_tag_upstream TAG → Wert der Zeile „UPSTREAM: vX.Y.Z“ aus der Tag-Nachricht (leer, wenn keine/ungültig)
    local u; u=$(git_v "$MSTDN_GN_SRC" tag -l --format='%(contents)' "$1" 2>/dev/null </dev/null | sed -n 's/^UPSTREAM: \(v[0-9]\{1,3\}\.[0-9]\{1,3\}\.[0-9]\{1,4\}\)$/\1/p' | head -n1)
    echo "$u"
}
mstdn_gn_pick_tag() {   # → 0 Ziel gefunden (MSTDN_PICK_TAG/SHA/SEC; SHA = laufender Stand heißt „aktuell“), 1 Tags da, aber keiner gültig/passend, 2 überhaupt keine Release-Tags
    MSTDN_PICK_TAG=''; MSTDN_PICK_SHA=''; MSTDN_PICK_SEC=0
    local t sha ref inst=${MSTDN_GN_SHA:-} cur=${MSTDN_GN_BASE:-${MSTDN_GN_SHA:-}} tags=() s2   # cur = freigegebener Stand, auf dem der Betrieb steht (bei einem lokalen Merge die Fork-Basis, sonst der laufende Commit)
    ref=$(git_v "$MSTDN_GN_SRC" rev-parse -q --verify "refs/remotes/origin/$MSTDN_GN_BRANCH" 2>/dev/null </dev/null) || ref=""
    while IFS= read -r t; do mstdn_tag_ok "$t" && tags+=("$t"); done < <(git_v "$MSTDN_GN_SRC" tag --list 'ghostsozial-v*' --sort=-version:refname 2>/dev/null </dev/null)
    [ "${#tags[@]}" -gt 0 ] || return 2
    [ -n "$ref" ] || return 1
    for t in "${tags[@]}"; do   # höchste Version zuerst
        sha=$(mstdn_tag_sha "$t") || continue
        git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$sha" "$ref" 2>/dev/null </dev/null || { warn "Release $t liegt nicht auf dem Zweig $MSTDN_GN_BRANCH – ignoriert."; continue; }
        mstdn_tag_verified "$t" "$sha" || { warn "Release $t ist nicht gültig signiert – ignoriert."; continue; }
        if [ -n "$cur" ] && [ "$sha" != "$cur" ] && ! git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$cur" "$sha" 2>/dev/null </dev/null; then continue; fi   # nie zurück, nie seitwärts (neben einem lokalen Merge zählt die Fork-Basis; die Mastodon-Version prüft mstdn_gn_version_ok)
        MSTDN_PICK_TAG=$t; MSTDN_PICK_SHA=$sha; break
    done
    [ -n "$MSTDN_PICK_SHA" ] || return 1
    if [ "$MSTDN_PICK_SHA" = "$cur" ]; then MSTDN_PICK_SHA=$inst; return 0; fi   # schon freigegeben und im laufenden Stand enthalten = aktuell
    for t in "${tags[@]}"; do   # Sicherheitsmarke: irgendein gültiges Release zwischen dem laufenden Stand (ausschließlich) und dem Ziel (einschließlich)?
        s2=$(mstdn_tag_sha "$t") || continue
        git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$s2" "$MSTDN_PICK_SHA" 2>/dev/null </dev/null || continue
        if [ -n "$cur" ] && git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$s2" "$cur" 2>/dev/null </dev/null; then continue; fi
        mstdn_tag_verified "$t" "$s2" || continue
        if mstdn_tag_security "$t" "$s2"; then MSTDN_PICK_SEC=1; break; fi
    done
    return 0
}
mstdn_gn_sec_range() {   # mstdn_gn_sec_range VON BIS → 0, wenn ein Release-Tag ghostsozial-v… zwischen VON (ausschließlich) und BIS (einschließlich) die Zeile „SECURITY: yes“ trägt
    local from=${1:-} to=$2 t s2
    while IFS= read -r t; do
        mstdn_tag_ok "$t" || continue
        s2=$(mstdn_tag_sha "$t") || continue
        git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$s2" "$to" 2>/dev/null </dev/null || continue
        [ -z "$from" ] || ! git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$s2" "$from" 2>/dev/null </dev/null || continue
        if mstdn_tag_security "$t" "$s2"; then return 0; fi
    done < <(git_v "$MSTDN_GN_SRC" tag --list 'ghostsozial-v*' 2>/dev/null </dev/null)
    return 1
}
mstdn_gn_target() {   # → 0 MSTDN_TARGET_SHA/TAG/SEC gesetzt, 1 kein Ziel (Grund als Warnung); Standard (auto/head) = Zweigstand, tag = nur gültig signierte Release-Tags
    MSTDN_TARGET_SHA=''; MSTDN_TARGET_TAG=''; MSTDN_TARGET_SEC=0
    local rc=0 mode=${MSTDN_GN_TAGMODE:-auto} head cur=${MSTDN_GN_BASE:-${MSTDN_GN_SHA:-}}
    if [ "$mode" = tag ]; then
        mstdn_gn_pick_tag || rc=$?
        case $rc in
            0) MSTDN_TARGET_SHA=$MSTDN_PICK_SHA; MSTDN_TARGET_TAG=$MSTDN_PICK_TAG; MSTDN_TARGET_SEC=$MSTDN_PICK_SEC; return 0 ;;
            1) warn "Der Fork hat Release-Tags (ghostsozial-vX.Y.Z), aber keinen gültig signierten, der zum laufenden Stand passt – nichts gebaut, nichts umgeschaltet."; return 1 ;;
            *) warn "Der Fork hat noch kein Release-Tag ghostsozial-vX.Y.Z (MSTDN_GN_TAGMODE=tag) – nichts gebaut."; return 1 ;;
        esac
    fi
    head=$(mstdn_gn_head) || return 1
    [ -z "${MSTDN_GN_BASE:-}" ] || [ "$head" != "$MSTDN_GN_BASE" ] || mstdn_up_local_missing || head=${MSTDN_GN_SHA:-$head}   # der Zweigstand ist die Basis des lokalen Merges = aktuell (fehlt der Merge, bleibt es der Zweigstand)
    MSTDN_TARGET_SHA=$head; MSTDN_TARGET_TAG=$(mstdn_tag_at "$head")
    if mstdn_gn_sec_range "$cur" "$head"; then MSTDN_TARGET_SEC=1; fi
    return 0
}
# ---- Umgebung: Quell-Link, Version, Update-Prüfung → 0 geändert (Neustart nötig), 1 unverändert
mstdn_gn_env() {
    local c=1 tag=${MSTDN_GN_TAG:-} sha=${MSTDN_GN_SHA:-} src
    src=${MSTDN_GN_BASE:-$sha}   # Quell-Link: bei einem lokalen Merge der freigegebene Fork-Stand (der Merge-Commit selbst liegt nur auf dem Server; den Upstream-Tag nennen die Zeilen unten – AGPL §13)
    [ -f "$MSTDN_ENV" ] || return 1
    if [ "${MSTDN_UPDATE_CHECK:-0}" = 1 ]; then mstdn_env_put UPDATE_CHECK_URL "$MSTDN_UPDATE_CHECK_URL" && c=0
    else mstdn_env_put UPDATE_CHECK_URL "" leer && c=0; fi   # leerer Wert = Prüfung aus (SoftwareUpdate.check_enabled? ist dann false)
    if mstdn_gn_on && [[ "$sha" =~ ^[0-9a-f]{40}$ ]]; then
        mstdn_env_put GITHUB_REPOSITORY "$MSTDN_SRC_SLUG" && c=0
        mstdn_env_put SOURCE_TAG "${tag:-$src}" && c=0
        if [ -n "$tag" ]; then mstdn_env_put GHOSTSOZIAL_VERSION "$(mstdn_tag_ver "$tag")" && c=0
        else mstdn_env_put GHOSTSOZIAL_VERSION "0.0.0-dev.${src:0:12}" && c=0; fi
        mstdn_env_put GHOSTSOZIAL_UPSTREAM "${MSTDN_GN_VERSION:-}" && c=0   # Anzeige „Mastodon v{Upstream} – GhostSozial v{unser}“ (Upstream = lib/mastodon/version.rb des Builds)
    else
        mstdn_env_put GITHUB_REPOSITORY "" && c=0
        mstdn_env_put SOURCE_TAG "" && c=0
        mstdn_env_put GHOSTSOZIAL_VERSION "" && c=0
        mstdn_env_put GHOSTSOZIAL_UPSTREAM "" && c=0
    fi
    # AGPL §13 bei einem lokalen Merge (Lead 2026-12-21): der laufende Code = Fork-Commit + offizieller Upstream-Tag. Der Quell-Link (SOURCE_TAG) zeigt den
    # Fork-Commit; beide Teile stehen zusätzlich in GHOSTSOZIAL_UPSTREAM_TAG und in der Versionsangabe neben dem Link im Fuß
    # (MASTODON_VERSION_METADATA → „v5.2.0+ghostnode.fork-<sha12>.upstream-v5.2.0“). Ohne lokalen Merge: Zeilen weg (Vorgabe des Forks: „+ghostnode“).
    if mstdn_gn_on && [[ "$sha" =~ ^[0-9a-f]{40}$ && "${MSTDN_GN_BASE:-}" =~ ^[0-9a-f]{40}$ && "${MSTDN_GN_UP:-}" =~ $MSTDN_UP_TAG_RE ]]; then
        mstdn_env_put GHOSTSOZIAL_UPSTREAM_TAG "$MSTDN_GN_UP" && c=0
        mstdn_env_put MASTODON_VERSION_METADATA "ghostnode.fork-${MSTDN_GN_BASE:0:12}.upstream-$MSTDN_GN_UP" && c=0
    else
        mstdn_env_put GHOSTSOZIAL_UPSTREAM_TAG "" && c=0
        if [[ "$(mstdn_env_get MASTODON_VERSION_METADATA)" == ghostnode.fork-* ]]; then mstdn_env_put MASTODON_VERSION_METADATA "" && c=0; fi   # nur die eigene Angabe entfernen
    fi
    return $c
}
mstdn_update_check_label() {
    if [ "${MSTDN_UPDATE_CHECK:-0}" = 1 ]; then echo "an – ⚠ US-Anbieter (Fastly-CDN, CLOUD Act): sendet Versionsnummer, Server-IP und Kennung an api.joinmastodon.org (ghostnode mastodon update-check aus)"
    else echo "aus (Standard; api.joinmastodon.org läuft über das US-CDN Fastly, CLOUD Act – nur mit ghostnode mastodon update-check an)"; fi
}
mstdn_flags_parse() {   # --update-check=an|aus aus der Befehlszeile (install/update) → MSTDN_UPDATE_CHECK (wird mit mstdn_save gespeichert)
    local a v
    for a in "${ARGS[@]:-}"; do
        case "$a" in
            --update-check=*) v=${a#--update-check=}
                case "$v" in an|on) MSTDN_UPDATE_CHECK=1 ;; aus|off) MSTDN_UPDATE_CHECK=0 ;; *) die "--update-check=an|aus (an = Prüfung bei api.joinmastodon.org, US-CDN Fastly, CLOUD Act; Standard aus)" ;; esac ;;
        esac
    done
    return 0
}
mstdn_update_check_cmd() {   # ghostnode mastodon update-check [status|an|aus]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-status}" in
        status) echo "Update-Prüfung: $(mstdn_update_check_label)" ;;
        an|on|aus|off)
            case "$1" in an|on) MSTDN_UPDATE_CHECK=1 ;; *) MSTDN_UPDATE_CHECK=0 ;; esac
            mstdn_save
            if mstdn_gn_env; then mstdn_run_log mstdn_dc up -d --force-recreate web sidekiq || warn "Web/Sidekiq ließen sich nicht neu starten – Protokoll: $MSTDN_LOG"; fi
            mstdn_state; ok "Update-Prüfung: $(mstdn_update_check_label)" ;;
        *) die "Aufruf: ghostnode mastodon update-check [status|an|aus]" ;;
    esac
}
# ---- Prüfung nach dem Start (tief): Sidekiq läuft + der Instanz-Akteur (/actor, ActivityPub) antwortet lokal mit Schlüssel und Eingang
mstdn_health_deep() {
    local a
    mstdn_dc ps --status running --services </dev/null 2>/dev/null | grep -x sidekiq >/dev/null || return 1
    a=$(curl --noproxy '*' -s -m 10 -H "Host: $MSTDN_HOST" -H 'X-Forwarded-Proto: https' -H 'Accept: application/activity+json' "http://127.0.0.1:$MSTDN_WEB_PORT/actor" 2>/dev/null </dev/null) || return 1
    [[ "$a" == *'"inbox"'* && "$a" == *'"publicKey"'* ]]
}
# ---- Datenbank: Sicherung vor dem Update, Zurückspielen (nie ohne zweite Kopie des aktuellen Stands)
mstdn_autoup_space_ok() {   # genug Platz für eine Sicherung im Rollback-Ordner? (freier Platz ≥ 2 × Datenbankgröße + 1 GB; Größe unbekannt = ok)
    local d=$1 sz free
    sz=$(mstdn_dc exec -T db psql -U "$MSTDN_DB_USER" -d "$MSTDN_DB_NAME" -qAt -c "SELECT pg_database_size(current_database())/1048576" </dev/null 2>/dev/null | tr -dc '0-9')
    [ -n "$sz" ] || return 0
    free=$(df -Pm "$d" 2>/dev/null | awk 'NR==2 {print $4}'); [[ "$free" =~ ^[0-9]+$ ]] || return 0
    [ "$free" -ge $(( sz * 2 + 1024 )) ] || { warn "Zu wenig Platz für die Datenbank-Sicherung in $d (frei ${free} MB, Datenbank ${sz} MB)."; return 1; }
}
mstdn_autoup_dump() {   # → Pfad der Sicherung (stdout) oder 1; die letzten 2 bleiben
    local d f
    d=$(mstdn_rollback_dir); ( umask 077; install -d -m 0700 "$d" ) || return 1
    mstdn_autoup_space_ok "$d" >&2 || return 1
    f=$d/vorher-$(date +%Y%m%d-%H%M%S)-$RANDOM.dump
    ( umask 077; mstdn_dc exec -T db pg_dump -U "$MSTDN_DB_USER" -Fc "$MSTDN_DB_NAME" > "$f" 2>>"$MSTDN_LOG" ) && [ -s "$f" ] || { rm -f -- "$f"; return 1; }
    chmod 600 "$f"
    ls -1t "$d"/vorher-*.dump 2>/dev/null | tail -n +3 | while IFS= read -r old; do rm -f -- "$old"; done
    echo "$f"
}
mstdn_pg_admin() { mstdn_dc exec -T db psql -U "$MSTDN_DB_USER" -d postgres -v ON_ERROR_STOP=1 -qAt -c "$1" </dev/null >>"$MSTDN_LOG" 2>&1; }
mstdn_db_restore() {   # mstdn_db_restore DUMP → 0 zurückgespielt, 1 nichts/Fehler (Mastodon läuft danach wieder, soweit möglich)
    # Nie auf der laufenden Datenbank „--clean“: die Sicherung wird in eine NEUE Datenbank eingespielt (Abbruch beim ersten Fehler) und erst nach
    # Erfolg gegen die laufende getauscht (umbenennen). Scheitert das Einspielen, bleibt die laufende Datenbank unberührt. Die bisherige wird
    # vorher als vor-restore-*.dump gesichert und nach dem Tausch nur gelöscht, wenn diese Sicherung da ist (nie Daten ohne Kopie verwerfen).
    local dump=$1 d safety rc=0 neu=${MSTDN_DB_NAME}_gnneu alt=${MSTDN_DB_NAME}_gnalt
    [ -f "$dump" ] && [ -s "$dump" ] || { warn "Datenbank-Sicherung fehlt ($dump) – nichts zurückgespielt."; return 1; }
    d=$(mstdn_rollback_dir); ( umask 077; install -d -m 0700 "$d" ) || return 1
    if [ "$(mstdn_dc exec -T db psql -U "$MSTDN_DB_USER" -d postgres -qAt -c "SELECT 1 FROM pg_database WHERE datname = '$alt'" </dev/null 2>/dev/null | tr -dc '0-9')" = 1 ]; then
        warn "Datenbank $alt aus einem früheren Zurückspielen ist noch da – erst von Hand prüfen (nichts zurückgespielt)."; return 1
    fi
    mstdn_autoup_space_ok "$d" || return 1
    safety=$d/vor-restore-$(date +%Y%m%d-%H%M%S)-$RANDOM.dump   # der aktuelle Stand wird erst gesichert – nie Daten ohne Kopie verwerfen
    ( umask 077; mstdn_dc exec -T db pg_dump -U "$MSTDN_DB_USER" -Fc "$MSTDN_DB_NAME" > "$safety" 2>>"$MSTDN_LOG" ) && [ -s "$safety" ] \
        || { rm -f -- "$safety"; warn "Aktueller Stand ließ sich nicht sichern – nichts zurückgespielt."; return 1; }
    chmod 600 "$safety"
    ls -1t "$d"/vor-restore-*.dump 2>/dev/null | tail -n +4 | while IFS= read -r old; do rm -f -- "$old"; done
    mstdn_pg_admin "DROP DATABASE IF EXISTS $neu" && mstdn_pg_admin "CREATE DATABASE $neu OWNER $MSTDN_DB_USER" \
        || { warn "Neue Datenbank für das Zurückspielen nicht angelegt – nichts zurückgespielt (Protokoll: $MSTDN_LOG)."; return 1; }
    if ! mstdn_dc exec -T db pg_restore -U "$MSTDN_DB_USER" -d "$neu" --no-owner --no-acl --exit-on-error < "$dump" >>"$MSTDN_LOG" 2>&1; then
        mstdn_pg_admin "DROP DATABASE IF EXISTS $neu" || true
        warn "pg_restore gescheitert – die laufende Datenbank ist unverändert (Protokoll: $MSTDN_LOG)."; return 1
    fi
    mstdn_run_log mstdn_dc stop web streaming sidekiq || true
    mstdn_pg_admin "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname IN ('$MSTDN_DB_NAME', '$neu') AND pid <> pg_backend_pid()" || true
    if mstdn_pg_admin "ALTER DATABASE $MSTDN_DB_NAME RENAME TO $alt"; then
        if mstdn_pg_admin "ALTER DATABASE $neu RENAME TO $MSTDN_DB_NAME"; then
            mstdn_pg_admin "DROP DATABASE $alt" || warn "Bisherige Datenbank bleibt als $alt liegen (Sicherung: $safety)."
        else
            rc=1; mstdn_pg_admin "ALTER DATABASE $alt RENAME TO $MSTDN_DB_NAME" || fail "Datenbank heißt jetzt $alt – von Hand zurück umbenennen! (Sicherung: $safety)"
        fi
    else rc=1; fi
    [ "$rc" = 0 ] || mstdn_pg_admin "DROP DATABASE IF EXISTS $neu" || true
    mstdn_run_log mstdn_dc up -d --remove-orphans || true
    [ "$rc" = 0 ] || warn "Tausch der Datenbank gescheitert (Protokoll: $MSTDN_LOG) – Stand vor dem Zurückspielen: $safety"
    return $rc
}
# ---- Zustand + Meldung
MSTDN_AUTOUP_PY='import sys, json, re
try: d = json.load(open(sys.argv[1])) if sys.argv[1] != "-" else {}
except Exception: d = {}
if not isinstance(d, dict): d = {}
for kv in sys.argv[2:]:
    k, _, v = kv.partition("=")
    if k not in ("at", "result", "from", "to", "kind", "tick_at", "tick") or not re.fullmatch(r"[A-Za-z0-9._+-]{0,60}", v): sys.exit(1)
    d[k] = int(v) if k.endswith("at") and v.isdigit() else v
print(json.dumps({k: d.get(k, "") for k in ("at", "result", "from", "to", "kind", "tick_at", "tick") if k in d}, separators=(",", ":")))'
mstdn_autoup_put() {   # mstdn_autoup_put K=V … → Zustandsdatei ergänzen (0600 root); Fehler egal
    local cur new
    cur=$MSTDN_AUTOUP_STATE; [ -s "$cur" ] || cur=-
    new=$(python3 -I -c "$MSTDN_AUTOUP_PY" "$cur" "$@" 2>/dev/null) || return 0
    mstdn_st_put "$MSTDN_AUTOUP_STATE" "$new"
}
mstdn_autoup_get() { local st; st=$(mstdn_st_get "$MSTDN_AUTOUP_STATE" '{}'); mstdn_py get "$st" "$1" 2>/dev/null || true; }
mstdn_autoup_tick() { mstdn_autoup_put "tick_at=$(date +%s)" "tick=$1"; mstdn_state || true; }   # nur der Stand der nächtlichen Prüfung (kein Ereignis)
mstdn_autoup_note() {   # mstdn_autoup_note ERGEBNIS VON NACH ART TEXT → Ergebnis eines echten Laufs: Zustand + Meldung im Protokoll der Webseite (Admin → Protokoll)
    local res=$1 from=${2:-} to=${3:-} kind=${4:-} text=${5:-}
    mstdn_autoup_put "at=$(date +%s)" "result=$res" "from=${from//[^A-Za-z0-9._+-]/}" "to=${to//[^A-Za-z0-9._+-]/}" "kind=${kind//[^a-z]/}" "tick_at=$(date +%s)" "tick=$res"
    mstdn_state || true
    mstdn_web_log autoup "$text"
}
mstdn_autoup_enabled() {   # 0 an, 1 aus – die Webseite (Zentrale) ist maßgeblich, MSTDN_AUTOUP ist der Zwischenspeicher, falls sie nicht antwortet
    local cfg on
    if mstdn_web_ok && cfg=$(mstdn_web_tool autoup-config 2>/dev/null) && on=$(mstdn_py get "$cfg" on 2>/dev/null); then
        case "$on" in true) [ "$MSTDN_AUTOUP" = 1 ] || { MSTDN_AUTOUP=1; mstdn_save; } ;; false) [ "$MSTDN_AUTOUP" = 0 ] || { MSTDN_AUTOUP=0; mstdn_save; } ;; esac
    fi
    [ "${MSTDN_AUTOUP:-1}" = 1 ]
}
mstdn_autoup_wait_backup() {   # läuft gerade das tägliche Backup (03:17)? bis zu 20 Minuten warten, dann trotzdem weiter (eigenes Backup folgt)
    local i
    for i in $(seq 1 "${MSTDN_AUTOUP_BACKUP_TRIES:-120}"); do
        pgrep -f '^(/bin/)?(ba)?sh /usr/local/sbin/ghostnode-backup' >/dev/null 2>&1 || return 0
        sleep 10
    done
    return 0
}
mstdn_autoup_hold_set() { if [ -n "${MSTDN_UP_HOLDKEY:-}" ]; then MSTDN_AUTOUP_HOLD_UP=$MSTDN_UP_HOLDKEY; else MSTDN_AUTOUP_HOLD=$1; fi; mstdn_save; }   # Haltemarke: eigener Release-Tag bzw. (Upstream-Weg) Tag@Basis – getrennt, damit sich beide Wege nicht stören
mstdn_autoup_hold_clear() { if [ -n "${MSTDN_UP_HOLDKEY:-}" ]; then MSTDN_AUTOUP_HOLD_UP=''; else MSTDN_AUTOUP_HOLD=''; fi; mstdn_save; }
mstdn_autoup_running_label() {   # Anzeigename des laufenden Stands für Zustand + Meldung (nur A–Z a–z 0–9 . _ + -)
    local l
    if [ -n "${MSTDN_GN_BASE:-}" ]; then l="${MSTDN_GN_TAG:-${MSTDN_GN_BASE:0:12}}+${MSTDN_GN_UP:-up}"; else l=${MSTDN_GN_TAG:-${MSTDN_GN_SHA:0:12}}; fi
    echo "${l:-original}"
}
mstdn_autoup_apply() {   # mstdn_autoup_apply SHA TAG ART VERSION [BEZEICHNUNG] → 0 neu + gesund, 1 abgebrochen/zurückgenommen/Eingriff nötig (immer mit Zustand + Meldung); BEZEICHNUNG = Text in den Meldungen (Standard TAG)
    local sha=$1 tag=$2 kind=$3 ver=$4 lbl=${5:-$2} from dump='' rc=0 healthy=0
    from=$(mstdn_autoup_running_label)
    step "Automatisches Update ($kind): $from → $lbl (Mastodon $ver)"
    mstdn_autoup_wait_backup
    MSTDN_BACKUP_FRESH=0
    # Platz zuerst prüfen (Vorfall 21.12.2026: Platte voll → Bau/Umschalten brachen mitten drin ab): vor Backup und Bau, nichts verändert
    if ! mstdn_gn_built_already "$sha" "$ver" && ! mstdn_gn_space_ok; then mstdn_autoup_note abgebrochen "$from" "$tag" "$kind" "Automatisches Update auf $lbl abgebrochen: $MSTDN_GN_SPACE_WHY"; return 1; fi
    mstdn_backup_before "automatisches Update auf $lbl" || { mstdn_autoup_note abgebrochen "$from" "$tag" "$kind" "Automatisches Update auf $lbl abgebrochen: Backup fehlgeschlagen – nichts verändert."; return 1; }
    # erst bauen (20–30 min, Mastodon läuft weiter), DANN die Datenbank sichern: so liegt die Sicherung direkt vor den Migrationen und ein
    # Zurückspielen verliert nicht alles, was während des Baus geschrieben wurde
    mstdn_gn_build "$sha" "$ver" || { mstdn_autoup_hold_set "$tag"; mstdn_autoup_note abgebrochen "$from" "$tag" "$kind" "Automatisches Update auf $lbl abgebrochen: Bau fehlgeschlagen – $from läuft unverändert. Protokoll: $MSTDN_BUILD_LOG"; return 1; }
    dump=$(mstdn_autoup_dump) || { mstdn_autoup_note abgebrochen "$from" "$tag" "$kind" "Automatisches Update auf $lbl abgebrochen: Datenbank-Sicherung fehlgeschlagen (Platz?) – nichts verändert."; return 1; }
    MSTDN_BACKUP_FRESH=1; MSTDN_HEALTH_DEEP=1; MSTDN_SWITCH_TRIED=0; MSTDN_MIG_RAN=0; MSTDN_PAST_NORETURN=0; MSTDN_AUTOUP_DBRESTORED=0
    mstdn_gn_activate "$sha" || rc=$?
    MSTDN_BACKUP_FRESH=0
    if [ "$rc" = 0 ]; then
        MSTDN_HEALTH_DEEP=0
        mstdn_autoup_hold_clear
        mstdn_autoup_note ok "$from" "$tag" "$kind" "Automatisches Update ($kind): $from → $lbl, Prüfung bestanden (Web, Streaming, Sidekiq, Akteur).${MSTDN_UP_NOTE_EXTRA:+ $MSTDN_UP_NOTE_EXTRA}"
        ok "Automatisches Update fertig: $lbl"
        return 0
    fi
    mstdn_autoup_hold_set "$tag"   # dieses Release nicht jede Nacht neu versuchen (freigeben: ghostnode mastodon autoupdate freigeben)
    if [ "$MSTDN_PAST_NORETURN" = 1 ]; then   # Post-Deployment-Migrationen fehlgeschlagen: neue Abbilder laufen, Rücknahme wäre unsicher
        MSTDN_HEALTH_DEEP=0
        mstdn_autoup_note kritisch "$from" "$tag" "$kind" "EINGRIFF NÖTIG: Update auf $lbl – Migrationen nach dem Neustart fehlgeschlagen. Neue Version läuft weiter (Rücknahme wäre unsicher). Datenbank-Sicherung: $dump · zurückspielen nur von Hand: ghostnode mastodon autoupdate wiederherstellen --yes"
        warn "Eingriff nötig – siehe Meldung. Sicherung vor dem Update: $dump"
        return 1
    fi
    if mstdn_health && mstdn_health_deep; then healthy=1; fi
    if [ "$healthy" = 0 ] && [ "$MSTDN_MIG_RAN" = 1 ]; then   # Schema könnte verändert sein und der alte Code läuft nicht darauf → Datenbank aus der Sicherung vor dem Update
        warn "Alter Stand antwortet nicht – spiele die Datenbank aus der Sicherung vor dem Update zurück …"
        if mstdn_db_restore "$dump" && mstdn_health && mstdn_health_deep; then healthy=1; MSTDN_AUTOUP_DBRESTORED=1; fi
    fi
    MSTDN_HEALTH_DEEP=0
    if [ "$healthy" = 1 ]; then
        local res=zurueckgerollt txt="Automatisches Update auf $lbl fehlgeschlagen und zurückgenommen – $from läuft wieder."
        [ "$MSTDN_SWITCH_TRIED" = 1 ] || { res=abgebrochen; txt="Automatisches Update auf $lbl abgebrochen (Bau fehlgeschlagen) – $from läuft unverändert."; }
        [ "${MSTDN_AUTOUP_DBRESTORED:-0}" != 1 ] || txt="$txt Datenbank aus der Sicherung vor dem Update zurückgespielt (Stand davor: $(mstdn_rollback_dir)/vor-restore-*.dump)."
        mstdn_autoup_note "$res" "$from" "$tag" "$kind" "$txt Details: ghostnode mastodon logs · Protokoll: $MSTDN_LOG"
        return 1
    fi
    mstdn_autoup_note kritisch "$from" "$tag" "$kind" "EINGRIFF NÖTIG: Update auf $lbl fehlgeschlagen und Mastodon antwortet auch nach der Rücknahme nicht. Backup: /var/backups/ghostnode · Datenbank-Sicherung: $dump · ghostnode mastodon logs"
    return 1
}
# Eine Sperre für alles, was Mastodon umbaut: automatisches Update, install/update (auch das nächtliche „update --auto“), quelle, tor, Zurückspielen.
# Der minütliche Abgleich (mastodon auto) setzt aus, solange sie belegt ist (er startet sonst Wegwerf-Container mitten in Migration/Zurückspielen).
# Eigener Dateideskriptor 204 (7/8/9 nutzen andere Abgleiche im selben Prozess – „exec 7>“ würde die Sperre lösen).
MSTDN_AUTOUP_LOCK=${MSTDN_AUTOUP_LOCK:-$CONF_DIR/.mastodon-autoup.lock}
mstdn_autoup_lock() {   # mstdn_autoup_lock -n | -w SEKUNDEN → 0 Sperre gehalten (bis mstdn_autoup_unlock oder Prozessende), 1 belegt
    { exec 204>"$MSTDN_AUTOUP_LOCK"; } 2>/dev/null || return 0
    flock "$@" 204
}
mstdn_autoup_unlock() { { flock -u 204; exec 204>&-; } 2>/dev/null || true; }
mstdn_autoup_busy() { [ -e "$MSTDN_AUTOUP_LOCK" ] || return 1; ! ( exec 205<"$MSTDN_AUTOUP_LOCK" && flock -n 205 ) 2>/dev/null; }
mstdn_autoup_sig() {   # mstdn_autoup_sig CODE – Signal im Lauf: nur aufräumen, wenn WIR die Sperre halten (sonst gehört der Arbeitsordner einem anderen Lauf)
    if [ "${MSTDN_AUTOUP_GOT:-0}" = 1 ]; then mstdn_up_cleanup; mstdn_autoup_unlock; fi
    trap - TERM INT HUP; exit "$1"
}
mstdn_autoup_run() {   # mstdn_autoup_run auto|jetzt|probelauf → 0 (auch wenn nichts zu tun), 1 Fehler im Lauf
    local rc=0
    MSTDN_AUTOUP_GOT=0   # wird in mstdn_autoup_run_inner gesetzt, sobald die Sperre wirklich gehalten wird
    # Strg+C/TERM/HUP mitten im Zusammenführen: Arbeitsordner (mastodon-merge.*, auf Platte unter MSTDN_UP_TMP) und Sperre nicht liegen lassen (Vorfall 21.12.2026)
    trap 'mstdn_autoup_sig 130' INT; trap 'mstdn_autoup_sig 129' HUP; trap 'mstdn_autoup_sig 143' TERM
    mstdn_autoup_run_inner "$@" || rc=$?
    trap - TERM INT HUP
    if [ "$MSTDN_AUTOUP_GOT" = 1 ]; then   # nur mit eigener Sperre: nie den Arbeitsordner/das Aufräumen eines anderen, laufenden Updates anfassen
        mstdn_up_cleanup   # auch nach Fehlern vor/in mstdn_up_prepare (nur die eigenen Arbeitsordner; leer = nichts)
        if [ "${1:-auto}" = auto ] && mstdn_installed && mstdn_gn_on; then mstdn_gn_prune; fi   # nachts auch ohne Update (Reste fehlgeschlagener Bauten)
    fi
    mstdn_autoup_unlock
    return $rc
}
mstdn_autoup_run_inner() {
    local mode=${1:-auto} urc=0 t1 t2 tick
    mstdn_installed || return 0
    mstdn_load
    if ! mstdn_gn_on; then [ "$mode" = auto ] || warn "Mastodon läuft mit den offiziellen Abbildern – automatische Updates gibt es nur mit dem GhostNode-Fork (ghostnode mastodon quelle ghostnode)."; return 0; fi
    if declare -F sp_move_running >/dev/null && sp_move_running; then mstdn_autoup_tick uebersprungen; return 0; fi
    mstdn_autoup_lock -n || { [ "$mode" = auto ] || warn "Ein automatisches Update (oder ghostnode update/mastodon …) läuft schon."; return 0; }
    MSTDN_AUTOUP_GOT=1
    if [ "$mode" = auto ] && ! mstdn_autoup_enabled; then mstdn_autoup_tick pausiert; return 0; fi   # Schalter „Automatische Updates“ (Zentrale) / autoupdate aus: nichts wird übernommen
    MSTDN_AUTOUP_T1=''; MSTDN_AUTOUP_ACTED=0; MSTDN_AUTOUP_RC=0; MSTDN_AUTOUP_FORKRC=0; MSTDN_AUTOUP_FORKDONE=0; MSTDN_UP_TICK=''; MSTDN_UP_ACTED=0
    # Weg 1: neuer Stand des eigenen Forks (Zweig ghostnode, nur Fast-Forward) – ohne Signatur, ohne Passkey; Fehlschlag = nichts weiter in dieser Nacht
    mstdn_autoup_fork "$mode"
    [ "$MSTDN_AUTOUP_ACTED" != 1 ] || return "$MSTDN_AUTOUP_RC"
    # Weg 2: offizielle Mastodon-Tags, vom Server selbst mit dem laufenden Stand zusammengesetzt (danach, Basis = der eben übernommene Fork-Stand)
    mstdn_up_run "$mode" || urc=$?
    [ "$MSTDN_UP_ACTED" != 1 ] || return "$urc"
    if [ "$MSTDN_AUTOUP_FORKDONE" = 1 ]; then [ "$urc" = 0 ]; return; fi   # der Fork-Stand ist übernommen (Zustand + Meldung stehen schon)
    t1=$MSTDN_AUTOUP_T1; t2=$MSTDN_UP_TICK
    case "$t1" in
        wartet|angehalten) tick=$t1 ;;
        *) case "$t2" in wartet|angehalten|upstream_fehler|neue_hauptversion) tick=$t2 ;; *) tick=${t1:-$t2} ;; esac ;;
    esac
    mstdn_autoup_tick "${tick:-aktuell}"
    [ "$MSTDN_AUTOUP_FORKRC" = 0 ] && [ "$urc" = 0 ]
}
mstdn_autoup_fork_commits() {   # mstdn_autoup_fork_commits VON BIS LABEL → alle neuen Commits (Titel + Autor, Steuerzeichen entfernt) in die Konsole und ins Protokoll der Webseite
    local from=${1:-} to=$2 label=$3 line n=0 lines range=$2
    [ -z "$from" ] || range="$from..$to"
    lines=$(git_v "$MSTDN_GN_SRC" log -n 20 --format='%h %s (%an)' "$range" </dev/null 2>/dev/null | tr -d '\000-\011\013-\037\177' | cut -c1-200) || lines=''
    n=$(git_v "$MSTDN_GN_SRC" rev-list --count "$range" </dev/null 2>/dev/null) || n=''; [[ "$n" =~ ^[0-9]{1,7}$ ]] || n=$(printf '%s\n' "$lines" | grep -c . || true)
    mstdn_web_log autoup "Neuer Fork-Stand $label (${to:0:12}) wird übernommen – ${n}${n:+ }neue Commits (höchstens 20 gezeigt):"
    while IFS= read -r line; do
        [ -n "$line" ] || continue
        echo "  Commit: $line"
        mstdn_web_log autoup "Commit: $line"
    done <<<"$lines"
    return 0
}
mstdn_autoup_fork() {   # Weg 1: neuer Stand des eigenen Forks (Zweig ghostnode, nur Fast-Forward) – ohne Signatur und ohne Passkey (Besitzerin 2026-12-20: „es kann ja eigentlich keiner ändern bei uns“)
    local mode=${1:-auto} rc=0 ver kind tag sha cur label ref12 inst
    MSTDN_UP_HOLDKEY=''
    mstdn_gn_fetch || rc=$?
    if [ "$rc" != 0 ]; then
        if [[ "${GN_GIT_INFO:-}" == *Nachfolger* ]]; then   # Verlauf umgeschrieben (Force-Push): nie übernommen, nur Meldung (einmal je Stand)
            MSTDN_AUTOUP_T1=verlauf_umgeschrieben
            ref12=$(git_v "$MSTDN_GN_SRC" rev-parse -q --verify "refs/remotes/origin/$MSTDN_GN_BRANCH" 2>/dev/null </dev/null) || ref12=''; ref12=${ref12:0:12}
            [ "$mode" = auto ] || warn "Der Fork (Zweig $MSTDN_GN_BRANCH) wurde umgeschrieben (Force-Push?) – wird nie übernommen. Der laufende Stand bleibt."
            if [ "${MSTDN_FORK_REWRITE_NOTE:-}" != "$ref12" ]; then
                MSTDN_FORK_REWRITE_NOTE=$ref12; mstdn_save
                mstdn_web_log autoup "Der Fork (Zweig $MSTDN_GN_BRANCH, jetzt ${ref12:-?}) wurde umgeschrieben (Force-Push?) – wird nie übernommen; der laufende Stand bleibt. Lead prüft den Fork."
            fi
        else MSTDN_AUTOUP_T1=quelle_fehler; MSTDN_AUTOUP_FORKRC=1; [ "$mode" = auto ] || warn "Quelle nicht geholt: $GN_GIT_INFO"; fi
        return 0
    fi
    # lokaler Merge fehlt in der Quelle (Neuaufbau, aufgeräumt): erst neu zusammensetzen (gleiche Version), sonst laufen beide Wege ins Leere
    if [ "$mode" != probelauf ] && mstdn_up_local_missing; then mstdn_up_restore || true; mstdn_load; fi
    mstdn_gn_target || { MSTDN_AUTOUP_T1=kein_ziel; return 0; }
    sha=$MSTDN_TARGET_SHA; tag=$MSTDN_TARGET_TAG; label=${tag:-${sha:0:12}}
    if [ "$sha" = "${MSTDN_GN_SHA:-}" ]; then MSTDN_AUTOUP_T1=aktuell; [ "$mode" = auto ] || ok "Mastodon ist aktuell ($label)."; return 0; fi
    cur=${MSTDN_GN_BASE:-${MSTDN_GN_SHA:-}}
    if [ -n "$cur" ] && ! git_v "$MSTDN_GN_SRC" merge-base --is-ancestor "$cur" "$sha" 2>/dev/null </dev/null; then   # nie zurück, nie seitwärts
        MSTDN_AUTOUP_T1=kein_nachfolger; [ "$mode" = auto ] || warn "Der Fork-Stand ${sha:0:12} ist kein Nachfolger des laufenden Stands – nicht übernommen."; return 0
    fi
    kind=normal; [ "$MSTDN_TARGET_SEC" = 1 ] && kind=security
    if [ "$mode" = auto ] && [ "${MSTDN_AUTOUP_HOLD:-}" = "$label" ]; then MSTDN_AUTOUP_T1=angehalten; return 0; fi
    MSTDN_AUTOUP_ACTED=1; MSTDN_AUTOUP_RC=1
    ver=$(mstdn_gn_src_version "$sha") || { mstdn_autoup_note abgebrochen "$(mstdn_autoup_running_label)" "$label" "$kind" "Automatisches Update auf $label abgebrochen: Version im Fork nicht lesbar."; return 0; }
    if [ "$mode" != probelauf ]; then mstdn_autoup_fork_commits "$cur" "$sha" "$label"; fi
    inst=${MSTDN_INSTALLED:-}
    if [ -n "${MSTDN_GN_UP:-}" ] && mstdn_ver_lt "$ver" "${inst:-v0.0.0}" && [ "${ver%%.*}" = "${inst%%.*}" ]; then
        # der Fork hat noch das ältere Mastodon: den laufenden Upstream-Tag (schon einmal zusammengeführt) auf den neuen Fork-Stand legen
        mstdn_autoup_fork_remerge "$mode" "$sha" "$label" "$kind"; return 0
    fi
    mstdn_gn_version_ok "$ver" || {
        mstdn_autoup_hold_set "$label"   # nicht jede Nacht neu melden
        mstdn_autoup_note abgebrochen "$(mstdn_autoup_running_label)" "$label" "$kind" "Automatisches Update auf $label abgebrochen: Mastodon $ver im Fork passt nicht zur installierten (Hauptversion oder Fork älter – Fork muss Upstream nachziehen, Lead)."
        return 0; }
    if [ "$mode" = probelauf ]; then ok "Probelauf: würde Fork-Stand $label ($kind, Mastodon $ver) bauen und ausrollen – nichts geändert."; MSTDN_AUTOUP_RC=0; return 0; fi
    MSTDN_AUTOUP_RC=0; mstdn_autoup_apply "$sha" "$label" "$kind" "$ver" || MSTDN_AUTOUP_RC=1
    if [ "$MSTDN_AUTOUP_RC" = 0 ]; then MSTDN_AUTOUP_ACTED=0; MSTDN_AUTOUP_FORKDONE=1; mstdn_load; fi   # danach darf noch der Upstream-Weg laufen (Basis = neuer Stand)
    return 0
}
mstdn_autoup_fork_remerge() {   # mstdn_autoup_fork_remerge MODUS SHA LABEL ART – Fork-Stand SHA (älteres Mastodon) + der laufende Upstream-Tag → lokaler Merge; setzt ACTED/RC
    local mode=$1 sha=$2 label=$3 kind=$4 tag=${MSTDN_GN_UP:-} usha st from rc=0 to
    from=$(mstdn_autoup_running_label); to="${label}+$tag"
    MSTDN_UP_TAG=$tag
    if ! mstdn_up_prepare; then mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf Fork-Stand $label abgebrochen: $MSTDN_UP_WHY."; mstdn_up_cleanup; return 0; fi
    usha=$(mstdn_up_git "$MSTDN_UP_WORK" rev-parse -q --verify "refs/gn-up/$tag^{commit}" 2>/dev/null </dev/null) || usha=''
    st=$(mstdn_up_seen_state "$tag" "${usha:-x}")
    if [ "$st" != ok ] || ! mstdn_up_git "$MSTDN_UP_WORK" merge-base --is-ancestor "$usha" "${MSTDN_GN_SHA:-x}" 2>/dev/null </dev/null; then   # nur ein Tag, den dieser Server schon geprüft und eingemischt hat
        mstdn_autoup_hold_set "$label"; mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf Fork-Stand $label abgebrochen: Upstream-Tag $tag nicht mehr unverändert vorhanden (Merkbuch) – Fork muss Upstream nachziehen, Lead."; mstdn_up_cleanup; return 0
    fi
    MSTDN_UP_SHA=$usha; MSTDN_UP_MBASE=$sha
    mstdn_up_merge || rc=$?
    MSTDN_UP_MBASE=''
    if [ "$rc" != 0 ]; then
        mstdn_autoup_hold_set "$label"
        if [ "$rc" = 1 ]; then mstdn_autoup_note konflikt "$from" "$to" "$kind" "Konflikt – Lead muss nachziehen: Fork-Stand $label lässt sich nicht mit Upstream $tag zusammenführen${MSTDN_UP_CONFLICTS:+ (Dateien: $MSTDN_UP_CONFLICTS)}. $from läuft unverändert."
        else mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf Fork-Stand $label abgebrochen: Zusammenführen fehlgeschlagen (Protokoll: $MSTDN_LOG) – $from läuft unverändert."; fi
        mstdn_up_cleanup; return 0
    fi
    if [ "$mode" = probelauf ]; then ok "Probelauf: würde Fork-Stand $label mit Upstream $tag zusammenführen (Zusammenführen ok), bauen und ausrollen – nichts geändert."; MSTDN_AUTOUP_RC=0; mstdn_up_cleanup; return 0; fi
    if ! mstdn_up_publish; then mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf Fork-Stand $label abgebrochen: Merge-Commit nicht in die Quelle übernommen – nichts verändert."; mstdn_up_cleanup; return 0; fi
    MSTDN_GN_BASE_NEXT=$sha; MSTDN_GN_UP_NEXT=$tag
    MSTDN_UP_NOTE_EXTRA="Fork ${sha:0:12} + Upstream-Tag $tag (Commit ${usha:0:12}), Merge ${MSTDN_UP_MERGED:0:12}."
    MSTDN_AUTOUP_RC=0; mstdn_autoup_apply "$MSTDN_UP_MERGED" "$to" "$kind" "$tag" "Fork-Stand $label + Upstream $tag" || MSTDN_AUTOUP_RC=1
    [ "${MSTDN_GN_SHA:-}" != "$MSTDN_UP_MERGED" ] || mstdn_up_git "$MSTDN_GN_SRC" update-ref refs/gn/lokal "$MSTDN_UP_MERGED" </dev/null >/dev/null 2>&1 || true   # läuft der Merge (ok, auch „kritisch“ nach dem Neustart), bleibt er referenziert
    [ "$MSTDN_AUTOUP_RC" = 0 ] || mstdn_autoup_hold_set "$label"   # Haltemarke = Fork-Stand (nicht die Mischbezeichnung)
    MSTDN_GN_BASE_NEXT=''; MSTDN_GN_UP_NEXT=''; MSTDN_UP_NOTE_EXTRA=''
    mstdn_up_cleanup
    if [ "$MSTDN_AUTOUP_RC" = 0 ]; then MSTDN_AUTOUP_ACTED=0; MSTDN_AUTOUP_FORKDONE=1; mstdn_load; fi
    return 0
}
# ---------------------------------------------------------------- Auto-Update aus Upstream (Besitzerin 2026-12-20: „automatisch heißt ohne dass ich was machen muss“)
# Eigene Umsetzung. Der Server setzt das Update selbst aus zwei vertrauenswürdigen Teilen zusammen – es braucht keinen Schlüssel bei GitHub
# (der wäre verboten: wer auf GitHub schreiben kann, dürfte sonst Code auf den Server bringen):
#   Basis     der Stand, der gerade läuft (MSTDN_GN_SHA) – über Weg 1, „quelle ghostnode“, Passkey oder signierten Tag dorthin gekommen.
#             Dieser Weg holt selbst nie Fork-Code – das macht Weg 1 (mstdn_autoup_fork: Zweig ghostnode, Fast-Forward, ohne Signatur, 2026-12-20).
#   Upstream  die offizielle Mastodon-Version aus https://github.com/mastodon/mastodon, nur als stabiler Tag vX.Y.Z (nie -rc/-beta). Der Tag wird zum Commit
#             aufgelöst (peeled), im Protokoll der Webseite genannt und in $MSTDN_UP_SEEN gemerkt: zeigt ein bekannter Tag später auf einen anderen
#             Commit, wird er abgelehnt (verschobener Tag). Wer auf github.com/mastodon/mastodon schreiben kann, wird damit vertraut – wie bei der
#             bisherigen Installation der offiziellen Abbilder; das ist die Grenze dieses Weges.
#   Nachfolger  Basis-Upstream-Version = der höchste stabile Upstream-Tag, der Vorfahr des laufenden Commits ist. Ein Tag zählt nur, wenn seine Version höher ist,
#             die Hauptversion gleich bleibt, lib/mastodon/version.rb genau diese Version nennt und er – bei gleichem X.Y (Patch) – die Basis-Version als Vorfahr hat;
#             bei höherem Y (Minor) muss er gemeinsame Historie haben und darf nicht schon enthalten sein (Mastodon pflegt Patches auf Release-Zweigen,
#             die nicht immer in den Hauptzweig zurückfließen – deshalb dort keine strenge Vorfahren-Regel).
#   Zeitpunkt   Patch (gleiches X.Y, höheres Z) = Sicherheits-Update → nächste Nacht (03:30). Minor (höheres Y) → Nacht auf Freitag (Europe/Berlin). Major → nie,
#             nur eine Meldung. Vorzieher: steht in der CHANGELOG.md des Tags (Teil der Quelle, kein Dienst) zwischen laufender Version und Tag ein Abschnitt
#             „### Security“, läuft auch ein Minor in der nächsten Nacht. Sonst gilt nur die Regel oben.
#   Zusammenführen  in einem eigenen Arbeitsordner (nicht in /opt/ghostnode/mastodon-src): Basis auschecken, Upstream-Tag mit „git merge“ einmischen. Konflikt → Abbruch
#             (nichts wird gebaut, die alte Version läuft), Meldung „Konflikt – Lead muss nachziehen“. Der Merge-Commit wird nur lokal festgehalten (Ref
#             refs/gn/lokal in der Quelle + MSTDN_GN_BASE/_UP in mastodon.conf) und ist die Basis für das nächste Mal. Danach dieselbe Kette wie bei Weg 1
#             (Sperre, Backup → Bau → DB-Sicherung → Migrationen → Prüfung → Rücknahme, Platzprüfung, Schalter der Zentrale).
#   Neuer Fork-Stand daneben: er muss die Basis des lokalen Merges als Vorfahr haben; hat er ein älteres Mastodon, wird der laufende Upstream-Tag daraufgelegt (mstdn_autoup_fork_remerge), sonst pur ausgerollt.
MSTDN_UP_REPO=https://github.com/mastodon/mastodon.git   # fest (Host-Pin): nicht über die Umgebung änderbar; Weiterleitungen werden beim Abruf nicht verfolgt (Tests setzen ihn nach dem Laden)
MSTDN_UP_TAG_RE='^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$'
MSTDN_UP_SEEN=${MSTDN_UP_SEEN:-/var/lib/ghostnode/mastodon-upstream-seen}   # 0600 root: „TAG COMMIT“ (angenommen) bzw. „TAG COMMIT X“ (abgelehnt) je Zeile
MSTDN_UP_TMP=${MSTDN_UP_TMP:-/var/lib/ghostnode}                            # hier entstehen die Arbeitsordner mastodon-merge.XXXXXX (0700, nach jedem Lauf gelöscht)
MSTDN_UP_MIN_MB=${MSTDN_UP_MIN_MB:-2000}
MSTDN_UP_WORK=''
mstdn_up_git() {   # mstdn_up_git ORDNER ARGS… – git ohne Benutzer-/Systemkonfiguration und ohne Hooks; nur https/file, nie ext/git; Kennung für den Merge-Commit
    local d=$1; shift
    GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 git -c safe.directory="$d" -c safe.directory="$MSTDN_GN_SRC" -c core.hooksPath=/dev/null \
        -c protocol.ext.allow=never -c protocol.git.allow=never -c protocol.file.allow=always -c commit.gpgsign=false -c merge.gpgsign=false \
        -c user.name=GhostNode-Server -c user.email=server@ghostnode.invalid -C "$d" "$@"
}
mstdn_up_cleanup() {
    if [ -d "$MSTDN_GN_SRC/.git" ]; then mstdn_up_git "$MSTDN_GN_SRC" update-ref -d refs/gn/neu >/dev/null 2>&1 </dev/null || true; fi
    if [ -n "${MSTDN_UP_WORK:-}" ] && [[ "$MSTDN_UP_WORK" == "$MSTDN_UP_TMP"/mastodon-merge.* ]]; then rm -rf -- "$MSTDN_UP_WORK"; fi
    MSTDN_UP_WORK=''
}
mstdn_up_prepare() {   # mstdn_up_prepare [BASIS] → 0 Arbeitsordner MSTDN_UP_WORK bereit (Basis erreichbar, Upstream-Tags unter refs/gn-up/), 1 Fehler (Grund in MSTDN_UP_WHY); BASIS nur beim Neu-Zusammensetzen (mstdn_up_restore)
    MSTDN_UP_WHY=''
    local base=${1:-${MSTDN_GN_SHA:-}} free
    [[ "$base" =~ ^[0-9a-f]{40}$ ]] || { MSTDN_UP_WHY="laufender Commit unbekannt"; return 1; }
    mstdn_up_git "$MSTDN_GN_SRC" cat-file -e "$base^{commit}" 2>/dev/null </dev/null || { MSTDN_UP_WHY="Commit ${base:0:12} fehlt in der Quelle$([ -z "${1:-}" ] && [ -n "${MSTDN_GN_BASE:-}" ] && echo ' – ghostnode update setzt den lokalen Merge neu zusammen')"; return 1; }
    if [ -z "${1:-}" ] && [ -n "${MSTDN_GN_BASE:-}" ]; then mstdn_up_git "$MSTDN_GN_SRC" cat-file -e "$MSTDN_GN_BASE^{commit}" 2>/dev/null </dev/null || { MSTDN_UP_WHY="Basis ${MSTDN_GN_BASE:0:12} fehlt in der Quelle"; return 1; }; fi
    mstdn_gn_space_ok || { MSTDN_UP_WHY=${MSTDN_GN_SPACE_WHY%% – *}; return 1; }   # Platz für den späteren Bau zuerst: lieber vor dem Zusammenführen abbrechen (nichts verändert)
    install -d -m 0755 "$MSTDN_UP_TMP" 2>/dev/null || true
    find "$MSTDN_UP_TMP" -maxdepth 1 -type d -name 'mastodon-merge.*' -exec rm -rf {} + 2>/dev/null || true   # Reste eines abgebrochenen Laufs (die Sperre hält, es läuft kein zweiter)
    free=$(df -Pm "$MSTDN_UP_TMP" 2>/dev/null | awk 'NR==2 {print $4}'); [[ "$free" =~ ^[0-9]+$ ]] || free=999999
    [ "$free" -ge "$MSTDN_UP_MIN_MB" ] || { MSTDN_UP_WHY="zu wenig Platz für den Arbeitsordner (frei ${free} MB, nötig $MSTDN_UP_MIN_MB MB)"; return 1; }
    MSTDN_UP_WORK=$(mktemp -d "$MSTDN_UP_TMP/mastodon-merge.XXXXXX") || { MSTDN_UP_WHY="Arbeitsordner nicht angelegt"; return 1; }
    chmod 700 "$MSTDN_UP_WORK"
    # Objekte der Quelle werden nur mitgenutzt (--shared), nichts kopiert; die Quelle selbst bleibt unberührt
    mstdn_up_git "$MSTDN_UP_TMP" clone -q --shared --no-checkout "$MSTDN_GN_SRC" "$MSTDN_UP_WORK" </dev/null >>"$MSTDN_LOG" 2>&1 \
        || { MSTDN_UP_WHY="Arbeitsordner nicht angelegt (clone)"; return 1; }
    mstdn_up_git "$MSTDN_UP_WORK" -c http.followRedirects=false fetch -q --no-tags --force "$MSTDN_UP_REPO" '+refs/tags/*:refs/gn-up/*' </dev/null >>"$MSTDN_LOG" 2>&1 \
        || { MSTDN_UP_WHY="Upstream nicht erreichbar ($MSTDN_UP_REPO)"; return 1; }
}
mstdn_up_seen_state() {   # mstdn_up_seen_state TAG COMMIT → new | ok | rejected | moved (Tag war schon mit einem anderen Commit bekannt)
    [ -f "$MSTDN_UP_SEEN" ] || { echo new; return 0; }
    awk -v t="$1" -v s="$2" '$1 == t && $2 == s { r = ($3 == "X") ? "rejected" : "ok"; f = 1 } $1 == t && $2 != s { o = 1 } END { print f ? r : (o ? "moved" : "new") }' "$MSTDN_UP_SEEN"
}
mstdn_up_seen_add() {   # mstdn_up_seen_add TAG COMMIT [X]
    [[ "$1" =~ $MSTDN_UP_TAG_RE && "$2" =~ ^[0-9a-f]{40}$ ]] || return 0
    [ -d "$(dirname "$MSTDN_UP_SEEN")" ] || install -d -m 0750 "$(dirname "$MSTDN_UP_SEEN")" 2>/dev/null || true
    ( umask 077; printf '%s %s%s\n' "$1" "$2" "${3:+ X}" >> "$MSTDN_UP_SEEN" ) 2>/dev/null || true
    chmod 600 "$MSTDN_UP_SEEN" 2>/dev/null || true
}
mstdn_up_reject() {   # mstdn_up_reject TAG TEXT – einmal melden (Konsole + Protokoll der Webseite)
    warn "Upstream-Tag $1 abgelehnt: $2"
    mstdn_web_log autoup "Upstream-Tag $1 abgelehnt: $2 – nichts ausgerollt."
}
mstdn_up_sec_hint() {   # mstdn_up_sec_hint TAG COMMIT → 0, wenn die CHANGELOG.md dieses Tags zwischen laufender Upstream-Version (ausschließlich) und TAG (einschließlich) einen Abschnitt „### Security“ hat
    mstdn_up_git "$MSTDN_UP_WORK" show "$2:CHANGELOG.md" 2>/dev/null </dev/null | awk -v lo="${MSTDN_UP_BASEUP#v}" -v hi="${1#v}" '
        function vn(v,  a) { split(v, a, "."); return a[1] * 100000000 + a[2] * 10000 + a[3] }
        /^## \[/ { v = $0; sub(/^## \[/, "", v); sub(/\].*/, "", v); inr = (v ~ /^[0-9]+\.[0-9]+\.[0-9]+$/ && vn(v) > vn(lo) && vn(v) <= vn(hi)); next }
        inr && /^### Security[[:space:]]*$/ { found = 1 }
        END { exit !found }'
}
mstdn_up_pick() {   # mstdn_up_pick MODUS → MSTDN_UP_RES = ziel | aktuell | wartet | ohne_basis; bei „ziel“ MSTDN_UP_TAG/SHA/KIND; MSTDN_UP_MAJOR = neuere Hauptversion (nur Meldung)
    local mode=${1:-auto} w=$MSTDN_UP_WORK base=${MSTDN_GN_SHA:-} t sha all=() bmaj bmin bpat tmaj tmin tpat st ok friday=0 hi='' hisha='' pt='' ptsha=''
    MSTDN_UP_RES=aktuell; MSTDN_UP_TAG=''; MSTDN_UP_SHA=''; MSTDN_UP_KIND=normal; MSTDN_UP_BASEUP=''; MSTDN_UP_BASEUPSHA=''; MSTDN_UP_MAJOR=''
    while IFS= read -r t; do [[ "$t" =~ $MSTDN_UP_TAG_RE ]] && all+=("$t"); done < <(mstdn_up_git "$w" for-each-ref --format='%(refname:strip=2)' refs/gn-up </dev/null | sort -rV)   # nur stabile Tags (kein -rc/-beta)
    [ "${#all[@]}" -gt 0 ] || { MSTDN_UP_RES=ohne_basis; return 0; }
    for t in "${all[@]}"; do   # Basis-Upstream-Version: der höchste stabile Upstream-Tag, der Vorfahr des laufenden Commits ist
        sha=$(mstdn_up_git "$w" rev-parse -q --verify "refs/gn-up/$t^{commit}" 2>/dev/null </dev/null) || continue
        if mstdn_up_git "$w" merge-base --is-ancestor "$sha" "$base" 2>/dev/null </dev/null; then MSTDN_UP_BASEUP=$t; MSTDN_UP_BASEUPSHA=$sha; break; fi
    done
    [ -n "$MSTDN_UP_BASEUP" ] || { MSTDN_UP_RES=ohne_basis; return 0; }
    IFS=. read -r bmaj bmin bpat <<<"${MSTDN_UP_BASEUP#v}"
    for t in "${all[@]}"; do
        [ "$t" != "$MSTDN_UP_BASEUP" ] || break   # absteigend sortiert: ab hier nur noch gleiche/ältere Versionen
        mstdn_ver_lt "$MSTDN_UP_BASEUP" "$t" || continue
        IFS=. read -r tmaj tmin tpat <<<"${t#v}"
        if [ $((10#$tmaj)) -gt $((10#$bmaj)) ]; then [ -n "$MSTDN_UP_MAJOR" ] || MSTDN_UP_MAJOR=$t; continue; fi   # andere Hauptversion: nie automatisch
        [ $((10#$tmaj)) -eq $((10#$bmaj)) ] || continue
        sha=$(mstdn_up_git "$w" rev-parse -q --verify "refs/gn-up/$t^{commit}" 2>/dev/null </dev/null) || continue   # aufgelöst (peeled) auf den Commit
        st=$(mstdn_up_seen_state "$t" "$sha")
        case $st in
            rejected) continue ;;
            moved) mstdn_up_seen_add "$t" "$sha" X; mstdn_up_reject "$t" "der Tag zeigt jetzt auf einen anderen Commit (${sha:0:12}) als beim ersten Mal – verschobener Tag"; continue ;;
        esac
        ok=1
        if [ $((10#$tmin)) -eq $((10#$bmin)) ]; then   # Patch: gleiche Linie, die Basis-Version muss Vorfahr sein
            mstdn_up_git "$w" merge-base --is-ancestor "$MSTDN_UP_BASEUPSHA" "$sha" 2>/dev/null </dev/null || ok=0
        else   # Minor: gemeinsame Historie mit dem laufenden Stand, nicht schon enthalten
            mstdn_up_git "$w" merge-base "$base" "$sha" >/dev/null 2>&1 </dev/null || ok=0
            ! mstdn_up_git "$w" merge-base --is-ancestor "$sha" "$base" 2>/dev/null </dev/null || ok=0
        fi
        [ "$ok" = 1 ] && [ "$(mstdn_gn_src_version "$sha" "$w")" = "$t" ] || ok=0   # version.rb muss genau diese stabile Version nennen
        if [ "$ok" = 0 ]; then
            mstdn_up_seen_add "$t" "$sha" X
            mstdn_up_reject "$t" "kein Nachfolger der laufenden Upstream-Version $MSTDN_UP_BASEUP (Historie/Version passt nicht, Commit ${sha:0:12})"
            continue
        fi
        [ "$st" != new ] || mstdn_up_seen_add "$t" "$sha"
        [ -n "$hi" ] || { hi=$t; hisha=$sha; }
        if [ $((10#$tmin)) -eq $((10#$bmin)) ] && [ -z "$pt" ]; then pt=$t; ptsha=$sha; fi
    done
    if [ -z "$hi" ]; then MSTDN_UP_RES=aktuell; return 0; fi
    [ "$mode" = auto ] || friday=1   # jetzt/probelauf: Wochentag egal (wie bei Weg 1)
    [ "$(TZ=$MSTDN_AUTOUP_TZ date +%u)" != "$MSTDN_AUTOUP_DAY" ] || friday=1
    if [ "$friday" = 1 ]; then MSTDN_UP_TAG=$hi; MSTDN_UP_SHA=$hisha
    elif [ -n "$pt" ]; then MSTDN_UP_TAG=$pt; MSTDN_UP_SHA=$ptsha
    elif mstdn_up_sec_hint "$hi" "$hisha"; then MSTDN_UP_TAG=$hi; MSTDN_UP_SHA=$hisha
    else MSTDN_UP_RES=wartet; MSTDN_UP_TAG=$hi; MSTDN_UP_SHA=$hisha; return 0; fi
    IFS=. read -r tmaj tmin tpat <<<"${MSTDN_UP_TAG#v}"
    if [ $((10#$tmin)) -eq $((10#$bmin)) ] || mstdn_up_sec_hint "$MSTDN_UP_TAG" "$MSTDN_UP_SHA"; then MSTDN_UP_KIND=security; fi
    MSTDN_UP_RES=ziel
}
mstdn_up_merge() {   # → 0 Merge-Commit MSTDN_UP_MERGED (Zweig gn-merge im Arbeitsordner), 1 Konflikt (abgebrochen, Dateien in MSTDN_UP_CONFLICTS), 2 anderer Fehler
    local w=$MSTDN_UP_WORK base=${MSTDN_UP_MBASE:-${MSTDN_GN_SHA:-}} p1 p2   # MSTDN_UP_MBASE: neuer Fork-Stand statt des laufenden (Fork + laufender Upstream-Tag)
    MSTDN_UP_MERGED=''; MSTDN_UP_CONFLICTS=''
    mstdn_up_git "$w" checkout -q --detach "$base" </dev/null >>"$MSTDN_LOG" 2>&1 || return 2
    if ! mstdn_up_git "$w" merge -q --no-ff --no-edit -m "Upstream Mastodon $MSTDN_UP_TAG (automatisch vom Server zusammengeführt)

Basis: $base
Upstream: $MSTDN_UP_TAG $MSTDN_UP_SHA" "$MSTDN_UP_SHA" </dev/null >>"$MSTDN_LOG" 2>&1; then
        local unmerged conflict=0
        unmerged=$(mstdn_up_git "$w" diff --name-only --diff-filter=U </dev/null 2>/dev/null) || unmerged=''
        [ -z "$unmerged" ] || conflict=1
        MSTDN_UP_CONFLICTS=$(printf '%s\n' "$unmerged" | head -n 3 | tr '\n' ' ' | tr -cd 'A-Za-z0-9._/ -') || MSTDN_UP_CONFLICTS=''
        mstdn_up_git "$w" merge --abort </dev/null >>"$MSTDN_LOG" 2>&1 || mstdn_up_git "$w" reset -q --hard "$base" </dev/null >>"$MSTDN_LOG" 2>&1 || true
        [ "$conflict" = 0 ] || return 1
        return 2
    fi
    p1=$(mstdn_up_git "$w" rev-parse -q --verify 'HEAD^1' 2>/dev/null </dev/null) || return 2
    p2=$(mstdn_up_git "$w" rev-parse -q --verify 'HEAD^2' 2>/dev/null </dev/null) || return 2
    [ "$p1" = "$base" ] && [ "$p2" = "$MSTDN_UP_SHA" ] || return 2   # genau: laufender Stand + aufgelöster Upstream-Commit, sonst nichts
    [ "$(mstdn_gn_src_version HEAD "$w")" = "$MSTDN_UP_TAG" ] || return 2   # das Ergebnis muss genau die Upstream-Version tragen (stilles Überschreiben von version.rb fiele auf)
    MSTDN_UP_MERGED=$(mstdn_up_git "$w" rev-parse -q --verify HEAD 2>/dev/null </dev/null) || return 2
    mstdn_up_git "$w" branch -f gn-merge HEAD </dev/null >>"$MSTDN_LOG" 2>&1 || return 2
}
mstdn_up_publish() {   # Merge-Commit aus dem Arbeitsordner in die Quelle holen (nur Objekte + Ref refs/gn/neu; HEAD und Zweig der Quelle bleiben unberührt)
    mstdn_up_git "$MSTDN_GN_SRC" fetch -q "$MSTDN_UP_WORK" '+refs/heads/gn-merge:refs/gn/neu' </dev/null >>"$MSTDN_LOG" 2>&1 || return 1
    [ "$(mstdn_up_git "$MSTDN_GN_SRC" rev-parse -q --verify refs/gn/neu 2>/dev/null </dev/null)" = "$MSTDN_UP_MERGED" ]
}
mstdn_up_local_missing() {   # 0, wenn der laufende Stand ein lokaler Merge ist, dessen Commit in der Quelle fehlt (Server neu aufgesetzt, Quelle gelöscht/aufgeräumt)
    mstdn_gn_on && [[ "${MSTDN_GN_BASE:-}" =~ ^[0-9a-f]{40}$ && "${MSTDN_GN_SHA:-}" =~ ^[0-9a-f]{40}$ ]] || return 1
    [ -d "$MSTDN_GN_SRC/.git" ] || return 0
    ! mstdn_up_git "$MSTDN_GN_SRC" cat-file -e "$MSTDN_GN_SHA^{commit}" 2>/dev/null </dev/null
}
mstdn_up_restore() {   # Neuaufbau (Prüfer 2026-12-21): der lokale Merge-Commit steckt nicht im Backup. Fehlt er, wird freigegebene Fork-Basis + derselbe Upstream-Tag
    # neu zusammengeführt – gleiche Mastodon-Version (keine Migration nach vorn oder zurück), gleiche Prüfungen wie beim Upstream-Weg (Tag aufgelöst, Merkbuch,
    # version.rb, Eltern). Laufen die alten Abbilder noch: richtig umschalten (Backup, Prüfung, Rücknahme); sonst nur bauen und merken, Compose schreibt
    # danach install/update. Zwischenstände früherer Upstream-Merges (z. B. ein Patch, der im neueren Tag fehlt) gehen dabei verloren – Meldung im Protokoll.
    # → 0 neu zusammengesetzt, 1 nicht möglich (Grund als Warnung; nichts verändert)
    local b=${MSTDN_GN_BASE:-} tag=${MSTDN_GN_UP:-} old=${MSTDN_GN_SHA:-} usha st rc=0 bb=()
    [[ "$b" =~ ^[0-9a-f]{40}$ && "$tag" =~ $MSTDN_UP_TAG_RE ]] || { warn "Lokaler Merge ${old:0:12} fehlt, Basis/Upstream-Tag unbekannt – zurück: ghostnode mastodon quelle original (MSTDN_VERSION ≥ ${MSTDN_INSTALLED:-?})"; return 1; }
    [ "$tag" = "${MSTDN_GN_VERSION:-}" ] || { warn "Lokaler Merge ${old:0:12} fehlt und Upstream-Tag $tag ≠ Version ${MSTDN_GN_VERSION:-?} – nicht neu zusammengesetzt."; return 1; }
    echo "  Lokaler Merge ${old:0:12} fehlt in der Quelle – setze Fork ${b:0:12} + Mastodon $tag neu zusammen (gleiche Version) …"
    MSTDN_UP_TAG=$tag; MSTDN_UP_SHA=''
    if ! mstdn_up_prepare "$b"; then warn "Neu zusammensetzen nicht möglich: $MSTDN_UP_WHY"; mstdn_up_cleanup; return 1; fi
    usha=$(mstdn_up_git "$MSTDN_UP_WORK" rev-parse -q --verify "refs/gn-up/$tag^{commit}" 2>/dev/null </dev/null) || usha=''
    st=$(mstdn_up_seen_state "$tag" "${usha:-x}")
    if [ -z "$usha" ] || [ "$st" = moved ] || [ "$st" = rejected ] || [ "$(mstdn_gn_src_version "$usha" "$MSTDN_UP_WORK")" != "$tag" ]; then
        warn "Neu zusammensetzen nicht möglich: Upstream-Tag $tag fehlt, wurde verschoben oder nennt eine andere Version – nichts verändert."; mstdn_up_cleanup; return 1
    fi
    MSTDN_UP_SHA=$usha; MSTDN_UP_MBASE=$b
    mstdn_up_merge || rc=$?
    MSTDN_UP_MBASE=''
    if [ "$rc" != 0 ]; then warn "Neu zusammensetzen nicht möglich: Fork ${b:0:12} + $tag lassen sich nicht zusammenführen${MSTDN_UP_CONFLICTS:+ ($MSTDN_UP_CONFLICTS)} – nichts verändert."; mstdn_up_cleanup; return 1; fi
    mstdn_up_publish || { warn "Neu zusammensetzen: Merge-Commit nicht in die Quelle übernommen – nichts verändert."; mstdn_up_cleanup; return 1; }
    [ "$st" != new ] || mstdn_up_seen_add "$tag" "$usha"
    if mstdn_gn_pins_ok; then   # alte Abbilder laufen noch: wie ein Update umschalten (Backup, Migrationen derselben Version, Prüfung, Rücknahme)
        MSTDN_GN_BASE_NEXT=$b; MSTDN_GN_UP_NEXT=$tag
        mstdn_gn_activate "$MSTDN_UP_MERGED" || rc=1
        MSTDN_GN_BASE_NEXT=''; MSTDN_GN_UP_NEXT=''
    else
        if mstdn_gn_build "$MSTDN_UP_MERGED" "$tag"; then
            read -r -a bb <<<"$MSTDN_GN_BUILT"
            MSTDN_GN_SHA=$MSTDN_UP_MERGED; MSTDN_GN_WEB_ID=${bb[2]}; MSTDN_GN_STREAM_ID=${bb[3]}; mstdn_save
        else rc=1; fi
    fi
    [ "${MSTDN_GN_SHA:-}" != "$MSTDN_UP_MERGED" ] || mstdn_up_git "$MSTDN_GN_SRC" update-ref refs/gn/lokal "$MSTDN_UP_MERGED" </dev/null >/dev/null 2>&1 || true
    mstdn_up_cleanup
    if [ "$rc" = 0 ]; then
        mstdn_web_log autoup "Lokaler Merge ${old:0:12} fehlte (Neuaufbau?) – neu zusammengesetzt: Fork ${b:0:12} + Upstream-Tag $tag (Commit ${usha:0:12}), Merge ${MSTDN_UP_MERGED:0:12}. Frühere Zwischen-Merges sind nicht mehr enthalten."
        ok "Lokaler Merge neu zusammengesetzt: Fork ${b:0:12} + Mastodon $tag (Merge ${MSTDN_UP_MERGED:0:12})"
    fi
    return "$rc"
}
mstdn_up_run() {   # mstdn_up_run MODUS → Weg 2: setzt MSTDN_UP_TICK; MSTDN_UP_ACTED=1, wenn ein Update versucht wurde (Ergebnis dann in Zustand + Meldung); Rückgabe 0 / 1 (Fehler im Lauf)
    local mode=${1:-auto} rc=0
    MSTDN_UP_TICK=''; MSTDN_UP_ACTED=0; MSTDN_UP_HOLDKEY=''; MSTDN_UP_NOTE_EXTRA=''
    mstdn_up_run_inner "$mode" || rc=$?
    MSTDN_UP_HOLDKEY=''; MSTDN_UP_NOTE_EXTRA=''; MSTDN_GN_BASE_NEXT=''; MSTDN_GN_UP_NEXT=''
    mstdn_up_cleanup
    return $rc
}
mstdn_up_run_inner() {
    local mode=$1 tag sha kind key base=${MSTDN_GN_SHA:-} b lbl to from rc=0
    if ! mstdn_up_prepare; then MSTDN_UP_TICK=upstream_fehler; [ "$mode" = auto ] || warn "Upstream nicht geholt: $MSTDN_UP_WHY"; return 1; fi
    mstdn_up_pick "$mode"
    if [ -n "$MSTDN_UP_MAJOR" ]; then   # neue Hauptversion: nie automatisch – nur eine Meldung (einmal je Version)
        [ "$mode" = auto ] || warn "Neue Hauptversion von Mastodon: $MSTDN_UP_MAJOR – wird nie automatisch eingespielt."
        if [ "${MSTDN_UP_MAJOR_NOTE:-}" != "$MSTDN_UP_MAJOR" ]; then
            MSTDN_UP_MAJOR_NOTE=$MSTDN_UP_MAJOR; mstdn_save
            mstdn_web_log autoup "Neue Hauptversion von Mastodon: $MSTDN_UP_MAJOR (läuft: ${MSTDN_INSTALLED:-?}). Wird nie automatisch eingespielt – nur bewusst von Hand (ROOTSERVER.md, Mastodon-Fork)."
        fi
    fi
    case $MSTDN_UP_RES in
        ohne_basis) MSTDN_UP_TICK=ohne_basis; [ "$mode" = auto ] || warn "Der laufende Stand lässt sich keinem stabilen Upstream-Tag zuordnen – keine Upstream-Updates."; return 0 ;;
        aktuell) MSTDN_UP_TICK=aktuell; [ -z "$MSTDN_UP_MAJOR" ] || MSTDN_UP_TICK=neue_hauptversion; [ "$mode" = auto ] || ok "Mastodon ist aktuell (Upstream ${MSTDN_UP_BASEUP})."; return 0 ;;
        wartet) MSTDN_UP_TICK=wartet; [ "$mode" = auto ] || warn "Upstream $MSTDN_UP_TAG wartet auf die Nacht auf Freitag."; return 0 ;;
    esac
    tag=$MSTDN_UP_TAG; sha=$MSTDN_UP_SHA; kind=$MSTDN_UP_KIND; key="$tag@${base:0:12}"
    b=${MSTDN_GN_BASE:-$base}; to="${MSTDN_GN_TAG:-${b:0:12}}+$tag"; lbl="Upstream Mastodon $tag"; from=$(mstdn_autoup_running_label)
    if [ "$mode" = auto ] && [ "${MSTDN_AUTOUP_HOLD_UP:-}" = "$key" ]; then MSTDN_UP_TICK=angehalten; return 0; fi
    if [ "$mode" = probelauf ]; then
        MSTDN_UP_ACTED=1
        if mstdn_up_merge; then ok "Probelauf: würde Upstream $tag ($kind, Tag-Commit ${sha:0:12}) mit dem laufenden Stand zusammenführen (Zusammenführen ok), bauen und ausrollen – nichts geändert."; return 0; fi
        warn "Probelauf: Upstream $tag lässt sich nicht mit dem laufenden Stand zusammenführen${MSTDN_UP_CONFLICTS:+ (Konflikt: $MSTDN_UP_CONFLICTS)}."; return 1
    fi
    MSTDN_UP_ACTED=1; MSTDN_UP_HOLDKEY=$key
    mstdn_web_log autoup "Upstream-Update $tag ($kind) ausgewählt: Tag-Commit $sha, Basis ${base:0:12}."
    mstdn_gn_version_ok "$tag" || { mstdn_autoup_hold_set "$tag"; mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf $lbl abgebrochen: Version passt nicht zur installierten (Hauptversion?)."; return 1; }
    mstdn_up_merge || rc=$?
    case $rc in
        0) ;;
        1) mstdn_autoup_hold_set "$tag"
           mstdn_autoup_note konflikt "$from" "$to" "$kind" "Konflikt – Lead muss nachziehen: $lbl lässt sich nicht mit dem laufenden Stand ${from} zusammenführen${MSTDN_UP_CONFLICTS:+ (Dateien: $MSTDN_UP_CONFLICTS)}. $from läuft unverändert."
           return 1 ;;
        *) mstdn_autoup_hold_set "$tag"
           mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf $lbl abgebrochen: Zusammenführen fehlgeschlagen (Protokoll: $MSTDN_LOG) – $from läuft unverändert."
           return 1 ;;
    esac
    mstdn_up_publish || { mstdn_autoup_note abgebrochen "$from" "$to" "$kind" "Automatisches Update auf $lbl abgebrochen: Merge-Commit nicht in die Quelle übernommen – nichts verändert."; return 1; }
    MSTDN_GN_BASE_NEXT=$b; MSTDN_GN_UP_NEXT=$tag
    MSTDN_UP_NOTE_EXTRA="Tag-Commit ${sha:0:12}, Basis ${b:0:12}, Merge ${MSTDN_UP_MERGED:0:12}."
    mstdn_autoup_apply "$MSTDN_UP_MERGED" "$to" "$kind" "$tag" "$lbl" || rc=$?
    # erst wenn der Merge-Commit läuft (Erfolg – oder „kritisch“: Migrationen nach dem Neustart gescheitert, neuer Stand bleibt aktiv): er ist die Basis
    # für das nächste Mal und darf nie unreferenziert sein (sonst räumt git gc ihn weg und kein Neubau/Upstream-Weg ginge mehr)
    [ "${MSTDN_GN_SHA:-}" != "$MSTDN_UP_MERGED" ] || mstdn_up_git "$MSTDN_GN_SRC" update-ref refs/gn/lokal "$MSTDN_UP_MERGED" </dev/null >/dev/null 2>&1 || true
    return "$rc"
}
# ---- R2/R8: gehärtete Umgebung + Verbindung zur Webseite (sozapi)
# Härtung (docs/hardening-r2.md im Fork): AUTHORIZED_FETCH=true (nur signierte Abrufe), nie ALLOWED_PRIVATE_ADDRESSES, kein HTTP-Proxy für die App, RAILS_ENV nur production.
# Verbindung: Geheimnis einmal auf dem Server erzeugt (32 Zufallsbytes, base64url, 43 Zeichen), nie auf dem Bildschirm; beide Seiten bekommen dieselben Werte:
#   Webseite  /etc/ghostnode/ghostsozials-web.env (0640 root:<Web-Benutzer>)  GN_SOZAPI_URL (= https://<social-Host>, Pfad /siteapi), _KID, _SECRET, _KID_PREV, _SECRET_PREV
#   Mastodon  mastodon.env  GHOSTSOZIALS_SITE_URL (= https://<Hauptdomain>, Pfad /sozapi.php), _SITE_KID, _SITE_SECRET, _SITE_KID_PREV, _SITE_SECRET_PREV
# Schlüsselwechsel (sozapi rotieren): neue Kennung k<N+1> + neues Geheimnis, das bisherige bleibt als _PREV gültig (beide Seiten), bis „sozapi alt-entfernen“.
MSTDN_WEB_ENV=${MSTDN_WEB_ENV:-$CONF_DIR/ghostsozials-web.env}
mstdn_hardening_env() {   # → 0 geändert (Neustart nötig), 1 unverändert
    local c=1 k
    mstdn_env_put AUTHORIZED_FETCH true && c=0
    mstdn_env_put RAILS_ENV production && c=0
    for k in ALLOWED_PRIVATE_ADDRESSES http_proxy https_proxy HTTP_PROXY HTTPS_PROXY ALL_PROXY all_proxy; do mstdn_env_put "$k" "" && c=0; done   # leerer Wert entfernt die Zeile
    return $c
}
mstdn_secret_new() { head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n'; }
mstdn_secret_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9_-]{43,200}$ ]]; }
mstdn_kid_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9_-]{1,20}$ ]]; }
mstdn_webenv_get() { [ -f "$MSTDN_WEB_ENV" ] || return 0; sed -n "s/^$1='\\([^']*\\)'\$/\\1/p" "$MSTDN_WEB_ENV" | head -1; }
mstdn_webenv_text() {   # mstdn_webenv_text KID SECRET [PKID PSECRET] → Text der Datei
    printf '%s\n' "# erzeugt von ghostnode-root.sh – Verbindung Webseite ↔ GhostSocials (sozapi). Nur root + Webseiten-Benutzer lesen. Nie ins Git, nie anzeigen." \
        "GN_SOZAPI_URL='https://$MSTDN_HOST'" "GN_SOZAPI_KID='$1'" "GN_SOZAPI_SECRET='$2'"
    if [ -n "${3:-}" ] && [ -n "${4:-}" ]; then printf '%s\n' "GN_SOZAPI_KID_PREV='$3'" "GN_SOZAPI_SECRET_PREV='$4'"; fi
}
mstdn_sozapi_apply() {   # mstdn_sozapi_apply KID SECRET [PKID PSECRET] → beide Seiten auf diese Werte bringen → 0 geändert, 1 unverändert
    local c=1 tmp want
    want=$(mstdn_webenv_text "$@")
    if [ "$(cat "$MSTDN_WEB_ENV" 2>/dev/null)" != "$want" ]; then
        tmp=$(umask 077; mktemp "$MSTDN_WEB_ENV.XXXXXX"); printf '%s\n' "$want" > "$tmp"
        chmod 640 "$tmp"; chown root:"${APP_USER:-root}" "$tmp" 2>/dev/null || true; mv -f "$tmp" "$MSTDN_WEB_ENV"; c=0
    fi
    [ -n "${DOMAIN:-}" ] && { mstdn_env_put GHOSTSOZIALS_SITE_URL "https://$DOMAIN" && c=0; }
    mstdn_env_put GHOSTSOZIALS_SITE_KID "$1" && c=0
    mstdn_env_put GHOSTSOZIALS_SITE_SECRET "$2" && c=0
    mstdn_env_put GHOSTSOZIALS_SITE_KID_PREV "${3:-}" && c=0
    mstdn_env_put GHOSTSOZIALS_SITE_SECRET_PREV "${4:-}" && c=0
    return $c
}
mstdn_sozapi_ensure() {   # einmal erzeugen, nie überschrieben; fehlende/abweichende Seite wird angeglichen (Quelle: Webseiten-Datei, sonst Mastodon-Umgebung) → 0 geändert
    local kid sec pk ps
    kid=$(mstdn_webenv_get GN_SOZAPI_KID); sec=$(mstdn_webenv_get GN_SOZAPI_SECRET); pk=$(mstdn_webenv_get GN_SOZAPI_KID_PREV); ps=$(mstdn_webenv_get GN_SOZAPI_SECRET_PREV)
    if ! mstdn_kid_ok "$kid" || ! mstdn_secret_ok "$sec"; then
        kid=$(mstdn_env_get GHOSTSOZIALS_SITE_KID); sec=$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET); pk=$(mstdn_env_get GHOSTSOZIALS_SITE_KID_PREV); ps=$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET_PREV)
    fi
    if ! mstdn_kid_ok "$kid" || ! mstdn_secret_ok "$sec"; then kid=k1; sec=$(mstdn_secret_new); pk=''; ps=''; fi
    mstdn_kid_ok "$pk" && mstdn_secret_ok "$ps" || { pk=''; ps=''; }
    mstdn_sozapi_apply "$kid" "$sec" "$pk" "$ps"
}
mstdn_sozapi_cmd() {   # ghostnode mastodon sozapi [status|rotieren|alt-entfernen]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    local kid sec pk ps n
    kid=$(mstdn_webenv_get GN_SOZAPI_KID); sec=$(mstdn_webenv_get GN_SOZAPI_SECRET); pk=$(mstdn_webenv_get GN_SOZAPI_KID_PREV); ps=$(mstdn_webenv_get GN_SOZAPI_SECRET_PREV)
    case "${1:-status}" in
        status) mstdn_sozapi_status ;;
        rotieren|rotate)
            mstdn_kid_ok "$kid" && mstdn_secret_ok "$sec" || die "Noch keine Verbindung eingerichtet – ghostnode mastodon update"
            n=${kid//[^0-9]/}; n=${n:-0}; n=$(( 10#$n + 1 ))
            mstdn_sozapi_apply "k$n" "$(mstdn_secret_new)" "$kid" "$sec" || true
            mstdn_run_log mstdn_dc up -d --force-recreate web sidekiq || warn "Web/Sidekiq ließen sich nicht neu starten – Protokoll: $MSTDN_LOG"
            ok "Verbindungsschlüssel gewechselt: neu k$n, bisher $kid bleibt als _PREV gültig (Geheimnisse werden nie angezeigt). Danach: ghostnode mastodon sozapi alt-entfernen" ;;
        alt-entfernen)
            mstdn_kid_ok "$kid" && mstdn_secret_ok "$sec" || die "Noch keine Verbindung eingerichtet."
            mstdn_sozapi_apply "$kid" "$sec" "" "" || true
            mstdn_run_log mstdn_dc up -d --force-recreate web sidekiq || true
            ok "Bisheriger Verbindungsschlüssel entfernt (nur noch $kid)." ;;
        *) die "Aufruf: ghostnode mastodon sozapi [status|rotieren|alt-entfernen]" ;;
    esac
}
mstdn_sozapi_status() {   # nur Kennungen und Übereinstimmung – nie ein Geheimnis
    local kid sec pk ps mk ms
    kid=$(mstdn_webenv_get GN_SOZAPI_KID); sec=$(mstdn_webenv_get GN_SOZAPI_SECRET); pk=$(mstdn_webenv_get GN_SOZAPI_KID_PREV); ps=$(mstdn_webenv_get GN_SOZAPI_SECRET_PREV)
    mk=$(mstdn_env_get GHOSTSOZIALS_SITE_KID); ms=$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET)
    if ! mstdn_kid_ok "$kid" || ! mstdn_secret_ok "$sec"; then echo "Verbindung zur Webseite: nicht eingerichtet (ghostnode mastodon update)"; return 1; fi
    if [ "$mk" = "$kid" ] && [ "$ms" = "$sec" ] && [ "$(mstdn_env_get GHOSTSOZIALS_SITE_KID_PREV)" = "$pk" ] && [ "$(mstdn_env_get GHOSTSOZIALS_SITE_SECRET_PREV)" = "$ps" ]; then
        echo "Verbindung zur Webseite: Kennung $kid${pk:+ (bisher $pk noch gültig)} – beide Seiten stimmen überein"
    else echo "Verbindung zur Webseite: Seiten weichen ab (Webseite $kid, Mastodon ${mk:-?}) – ghostnode mastodon update gleicht an"; return 1; fi
}
# ---- Tor („Gate“) des Forks: GHOSTNODE_GATE=true (R1b) – Anmeldung nur mit GhostID, Rechte/Sperren/Panik von der Webseite; STANDARD AUS
# Eingeschaltet wird nur ALLES zusammen (sonst startet Mastodon mit dem Tor nicht): OIDC_REDIRECT_URI=https://<social>/auth/oidc/callback (statt /auth/auth/openid_connect/callback),
# neue OIDC-App der Webseite (tools/ghostsozials-oidc.php ensure), OIDC_ENABLED=true, https-Endpunkte, OMNIAUTH_ONLY=false, GHOSTNODE_ONE_CLICK_SSO + ONE_CLICK_SSO_LOGIN,
# Verbindung (sozapi) auf beiden Seiten gleich, GHOSTNODE_EMERGENCY_USER_IDS = lokales Owner-Konto (Notzugang; offen nur mit lokaler 2FA – ohne sie bleibt er zu, das Tor geht trotzdem an). Vorher prüft das Skript die Konfiguration
# und einen signierten Ping an die Webseite; scheitert etwas, bleibt alles wie es war (Umgebung wird zurückgelegt).
MSTDN_LE=${MSTDN_LE:-/etc/letsencrypt/live}   # Zertifikate (Tests: Wegwerf-Ordner)
MSTDN_VPN_CIDR=10.77.0.0/24   # GhostVPN (Modul vpn): /sidekiq und /pghero nur von localhost und aus dem VPN
MSTDN_TOR_RB='acct = ENV["GN_ACCT"].to_s
us = acct.empty? ? User.includes(:role).select { |x| x.role && x.role.position.to_i >= 1000 } : [Account.find_local(acct)&.user].compact
if us.empty? then puts "GNTOR=" + JSON.generate({ n: 0 }); exit end
if us.size > 1 then puts "GNTOR=" + JSON.generate({ n: us.size }); exit end
u = us.first
puts "GNTOR=" + JSON.generate({ n: 1, id: u.id, name: u.account.username, owner: (u.role.present? && u.role.position.to_i >= 1000), tfa: u.two_factor_enabled? })'
MSTDN_PING_RB='begin
  Ghostnode::SiteApi.call("state.get")
  puts "GNPING=ok"
rescue => e
  puts "GNPING=fail:" + e.class.name.to_s.split("::").last.to_s[0, 40]
end'
mstdn_gate_on() { grep -qx 'GHOSTNODE_GATE=true' "$MSTDN_ENV" 2>/dev/null; }
mstdn_tor_owner() {   # mstdn_tor_owner [KONTO] → 0: MSTDN_TOR_ID/NAME gesetzt; 1: Grund in MSTDN_TOR_WHY (nur lesend: rails runner)
    local acct=${1#@} out j n
    MSTDN_TOR_ID=''; MSTDN_TOR_NAME=''; MSTDN_TOR_WHY=''; MSTDN_TOR_TFA=0
    [ -z "$acct" ] || [[ "$acct" =~ ^[A-Za-z0-9_]{1,30}$ ]] || { MSTDN_TOR_WHY="Kontoname ungültig"; return 1; }
    out=$(mstdn_rails_in -e "GN_ACCT=$acct" web bin/rails runner "$MSTDN_TOR_RB" </dev/null 2>>"$MSTDN_LOG") || true
    j=$(printf '%s\n' "$out" | sed -n 's/^GNTOR=\({.*}\)[[:space:]]*$/\1/p' | tail -1)
    [ -n "$j" ] || { MSTDN_TOR_WHY="Mastodon antwortet nicht – läuft es? (ghostnode mastodon status)"; return 1; }
    n=$(mstdn_py get "$j" n 2>/dev/null) || n=""
    case "$n" in
        0) MSTDN_TOR_WHY="${acct:+Kein lokales Konto @$acct}${acct:-Kein lokales Konto mit der Rolle Owner} – zuerst: ghostnode mastodon admin @name E-MAIL"; return 1 ;;
        1) ;;
        *) MSTDN_TOR_WHY="Mehrere Owner-Konten – bitte eines nennen: ghostnode mastodon tor an @konto"; return 1 ;;
    esac
    [ "$(mstdn_py get "$j" owner)" = true ] || { MSTDN_TOR_WHY="@$(mstdn_py get "$j" name) hat nicht die Rolle Owner – der Notzugang gilt nur für den Owner."; return 1; }
    MSTDN_TOR_TFA=0; [ "$(mstdn_py get "$j" tfa)" = true ] && MSTDN_TOR_TFA=1   # Besitzerin 2026-12-20: lokale 2FA in GhostSocials nicht nötig – ohne sie bleibt nur der Notzugang zu (Hinweis in tor an), das Tor selbst geht trotzdem an
    MSTDN_TOR_ID=$(mstdn_py get "$j" id); MSTDN_TOR_NAME=$(mstdn_py get "$j" name)
    [[ "$MSTDN_TOR_ID" =~ ^[1-9][0-9]{0,18}$ ]] || { MSTDN_TOR_WHY="Konto-Nummer unerwartet"; return 1; }
    return 0
}
mstdn_tor_ping() {   # mstdn_tor_ping [fresh] → 0: signierter Ping (state.get) an die Webseite beantwortet; fresh = Wegwerf-Container mit der soeben geschriebenen Umgebung
    local out
    if [ "${1:-}" = fresh ]; then out=$(mstdn_dc run --rm --no-deps -T web bin/rails runner "$MSTDN_PING_RB" </dev/null 2>>"$MSTDN_LOG") || true
    else out=$(mstdn_rails_in web bin/rails runner "$MSTDN_PING_RB" </dev/null 2>>"$MSTDN_LOG") || true; fi
    MSTDN_PING_OUT=$(printf '%s\n' "$out" | sed -n 's/^GNPING=\(.*\)$/\1/p' | tail -1)
    [ "$MSTDN_PING_OUT" = ok ]
}
mstdn_tor_check() {   # mstdn_tor_check [fresh] → Anzahl Probleme (0 = ok); meldet Zeile für Zeile
    local bad=0 v h=https://$MSTDN_HOST
    chk() { if [ "$1" = ok ]; then ok "$2"; else fail "$2"; bad=$((bad + 1)); fi; }
    [ "$(mstdn_env_get OIDC_ENABLED)" = true ] && chk ok "Tor: OIDC an" || chk fail "Tor: OIDC_ENABLED ist nicht true"
    v=$(mstdn_env_get OIDC_ISSUER); [[ "$v" =~ ^https://[a-z0-9.-]+$ ]] && chk ok "Tor: OIDC_ISSUER https ($v)" || chk fail "Tor: OIDC_ISSUER fehlt oder nicht https"
    v=$(mstdn_env_get OIDC_AUTH_ENDPOINT); [ -z "$v" ] || [[ "$v" =~ ^https:// ]] && chk ok "Tor: OIDC-Endpunkt https" || chk fail "Tor: OIDC_AUTH_ENDPOINT nicht https"
    [ "$(mstdn_env_get OIDC_REDIRECT_URI)" = "$h/auth/oidc/callback" ] && chk ok "Tor: Rückkehr-Adresse $h/auth/oidc/callback" || chk fail "Tor: OIDC_REDIRECT_URI ist nicht $h/auth/oidc/callback (Mastodon startet sonst nicht)"
    [[ "$(mstdn_env_get OIDC_CLIENT_ID)" =~ ^gnc_[0-9a-f]{24}$ ]] && [ -n "$(mstdn_env_get OIDC_CLIENT_SECRET)" ] && chk ok "Tor: OIDC-App der Webseite eingetragen" || chk fail "Tor: OIDC_CLIENT_ID/_SECRET fehlen (ghostnode mastodon tor an)"
    [ "$(mstdn_env_get OMNIAUTH_ONLY)" = false ] && [ "$(mstdn_env_get GHOSTNODE_ONE_CLICK_SSO)" = true ] && [ "$(mstdn_env_get ONE_CLICK_SSO_LOGIN)" = true ] && chk ok "Tor: Direkt-Anmeldung an, OMNIAUTH_ONLY=false (Notzugang bleibt)" || chk fail "Tor: Direkt-Anmeldung/OMNIAUTH_ONLY falsch gesetzt"
    [ "$(mstdn_webenv_get GN_SOZAPI_URL)" = "$h" ] && [ "$(mstdn_env_get GHOSTSOZIALS_SITE_URL)" = "https://${DOMAIN:-}" ] && mstdn_sozapi_status >/dev/null 2>&1 && chk ok "Tor: Verbindung zur Webseite gleich auf beiden Seiten (GN_SOZAPI_URL=$h)" || chk fail "Tor: Verbindung (GN_SOZAPI_URL=$h / GHOSTSOZIALS_SITE_*) weicht ab – ghostnode mastodon sozapi status"
    [[ "$(mstdn_env_get GHOSTNODE_EMERGENCY_USER_IDS)" =~ ^[1-9][0-9]{0,18}$ ]] && chk ok "Tor: Notzugang für Konto Nr. $(mstdn_env_get GHOSTNODE_EMERGENCY_USER_IDS)" || chk fail "Tor: GHOSTNODE_EMERGENCY_USER_IDS fehlt"
    if mstdn_tor_ping "${1:-}"; then chk ok "Tor: signierter Ping an die Webseite beantwortet"; else chk fail "Tor: signierter Ping an die Webseite ohne gültige Antwort (${MSTDN_PING_OUT:-keine Antwort}) – Schlüssel/URL prüfen: ghostnode mastodon sozapi status"; fi
    return "$bad"
}
mstdn_tor_apply_env() {   # mstdn_tor_apply_env ID CLIENT_ID SECRET → schreibt alles auf einmal (mstdn.env); Secret leer = behalten
    mstdn_env_put OIDC_ENABLED true || true
    mstdn_env_put OIDC_DISPLAY_NAME GhostID || true
    mstdn_env_put OIDC_ISSUER "https://$DOMAIN" || true
    mstdn_env_put OIDC_DISCOVERY true || true
    mstdn_env_put OIDC_AUTH_ENDPOINT "https://$DOMAIN/oauth/authorize" || true
    mstdn_env_put OIDC_SCOPE openid,profile,email || true
    mstdn_env_put OIDC_UID_FIELD sub || true
    mstdn_env_put OIDC_REDIRECT_URI "https://$MSTDN_HOST/auth/oidc/callback" || true
    mstdn_env_put OIDC_USE_PKCE true || true
    mstdn_env_put OIDC_SECURITY_ASSUME_EMAIL_IS_VERIFIED false || true
    mstdn_env_put OMNIAUTH_ONLY false || true
    mstdn_env_put OIDC_CLIENT_ID "$2" || true
    if [ -n "$3" ]; then mstdn_env_put OIDC_CLIENT_SECRET "$3" || true; fi
    mstdn_env_put GHOSTNODE_ONE_CLICK_SSO true || true
    mstdn_env_put ONE_CLICK_SSO_LOGIN true || true
    mstdn_env_put GHOSTNODE_EMERGENCY_USER_IDS "$1" || true
    mstdn_env_put GHOSTNODE_GATE true || true
}
mstdn_tor_restart() { mstdn_run_log mstdn_dc up -d --force-recreate web streaming sidekiq && mstdn_health; }
mstdn_tor_on() {   # mstdn_tor_on [KONTO]
    local acct=${1:-} out cid sec rot=() envbak webbak='' hadweb=0
    mstdn_gn_on || die "Das Tor gibt es nur im GhostNode-Fork (ghostnode mastodon quelle ghostnode)."
    [ -n "${DOMAIN:-}" ] && want web && [ -f "${WEB_DIR:-/nonexistent}/tools/ghostsozials-oidc.php" ] || die "Die Webseite auf diesem Server fehlt oder ist zu alt (tools/ghostsozials-oidc.php) – nichts geändert."
    [ -s "$MSTDN_LE/$MSTDN_HOST/fullchain.pem" ] || die "Kein HTTPS-Zertifikat für $MSTDN_HOST – nichts geändert."
    mstdn_tor_owner "$acct" || die "Notzugang nicht möglich: $MSTDN_TOR_WHY (nichts geändert)"
    if [ "$MSTDN_TOR_TFA" = 1 ]; then echo "  Notzugang: Konto @$MSTDN_TOR_NAME (Nr. $MSTDN_TOR_ID, Owner, lokale 2FA ok)"
    else warn "Hinweis: @$MSTDN_TOR_NAME hat keine lokale Zwei-Faktor-Anmeldung in Mastodon. Der Notzugang ohne Webseite (/auth/sign_in?lokal=1) bleibt deshalb geschlossen, bis dort TOTP eingerichtet ist (Einstellungen → Sicherheit). Angemeldet wird dann nur über GhostID – mit der 2FA der Webseite. Damit das Owner-Konto erreichbar bleibt, es mit der eigenen GhostID verknüpfen: ghostnode mastodon owner-verknuepfen WEBSEITEN-NAME. Fällt die Webseite aus, kommt so niemand per Browser hinein – zurück jederzeit als root auf dem Server: ghostnode mastodon tor aus. Das Tor wird trotzdem eingeschaltet."; fi
    warn "Mit dem Tor werden ALLE bestehenden Mastodon-Sitzungen einmal beendet; danach nur noch „Mit GhostID anmelden“ (Notzugang: nur das Owner-Konto mit lokaler 2FA unter /auth/sign_in?lokal=1)."
    [ "${YES:-0}" = 1 ] || die "Bewusst einschalten: ghostnode mastodon tor an${acct:+ $acct} --yes"
    mstdn_backup_before "Tor einschalten" || die "Abgebrochen (nichts verändert)."
    envbak=$(mktemp "$MSTDN_COMPOSE_DIR/.env.vorher.XXXXXX") || die "Kein Arbeitsordner."; cp -a "$MSTDN_ENV" "$envbak"
    [ -f "$MSTDN_WEB_ENV" ] && { hadweb=1; webbak=$(mktemp "$MSTDN_COMPOSE_DIR/.webenv.vorher.XXXXXX"); cp -a "$MSTDN_WEB_ENV" "$webbak"; }
    tor_back() { cp -a "$envbak" "$MSTDN_ENV"; if [ "$hadweb" = 1 ]; then cp -a "$webbak" "$MSTDN_WEB_ENV"; else rm -f "$MSTDN_WEB_ENV"; fi; rm -f "$envbak" "$webbak"; }
    [ -n "$(mstdn_env_get OIDC_CLIENT_SECRET)" ] && [[ "$(mstdn_env_get OIDC_REDIRECT_URI)" == */auth/oidc/callback ]] || rot=(--rotate)   # neue App (anderer Rückkehr-Pfad) → neues Geheimnis
    if out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/ghostsozials-oidc.php" ensure "--url=https://$MSTDN_HOST" "${rot[@]}" 2>/dev/null); then
        cid=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
        sec=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    fi
    [[ "${cid:-}" =~ ^gnc_[0-9a-f]{24}$ ]] || { tor_back; die "OIDC-App der Webseite für GhostSocials nicht angelegt – nichts geändert."; }
    mstdn_sozapi_ensure || true
    mstdn_tor_apply_env "$MSTDN_TOR_ID" "$cid" "$sec"
    if ! mstdn_tor_check fresh; then
        tor_back; mstdn_load
        die "Prüfung gescheitert – Tor NICHT eingeschaltet, Umgebung zurückgelegt (Mastodon läuft unverändert)."
    fi
    if ! mstdn_tor_restart; then
        warn "Mastodon antwortet mit dem Tor nicht – lege die Umgebung zurück …"
        tor_back; mstdn_load; mstdn_run_log mstdn_dc up -d --force-recreate web streaming sidekiq || true
        mstdn_health && die "Zurückgenommen: Mastodon läuft ohne Tor (Protokoll: $MSTDN_LOG)." || die "Mastodon antwortet auch nach der Rücknahme nicht – ghostnode mastodon logs · Backup: /var/backups/ghostnode"
    fi
    rm -f "$envbak" "$webbak"; MSTDN_SSO=1; mstdn_save; mstdn_state   # erst nach Erfolg (bei Rücknahme bleibt mastodon.conf wie vorher)
    ok "Tor an: Anmeldung nur mit GhostID; Notzugang @$MSTDN_TOR_NAME ($([ "$MSTDN_TOR_TFA" = 1 ] && echo 'lokal, 2FA' || echo 'geschlossen, bis lokale 2FA eingerichtet ist')). Eigenes Owner-Konto mit der GhostID verknüpfen: ghostnode mastodon owner-verknuepfen WEBSEITEN-NAME"
}
mstdn_tor_off() {
    mstdn_gate_on || { ok "Das Tor ist schon aus."; return 0; }
    mstdn_backup_before "Tor ausschalten" || die "Abgebrochen (nichts verändert)."
    mstdn_env_put GHOSTNODE_GATE "" || true
    mstdn_env_put GHOSTNODE_EMERGENCY_USER_IDS "" || true
    mstdn_env_put OIDC_CLIENT_SECRET "" || true   # die App des Tors (anderer Rückkehr-Pfad) gilt nicht mehr → die bisherige Anmeldung bekommt eine eigene App
    mstdn_sso || true
    mstdn_save
    mstdn_tor_restart || warn "Mastodon antwortet nach dem Ausschalten nicht – ghostnode mastodon logs"
    mstdn_state; ok "Tor aus (Mastodon wie vorher; Anmeldung mit GhostID über die bisherige App)."
}
mstdn_tor_cmd() {   # ghostnode mastodon tor [status|an [@konto]|aus]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    case "${1:-status}" in
        status) if mstdn_gate_on; then echo "Tor: AN"; mstdn_tor_check || exit 1; else echo "Tor: aus (Standard; einschalten: ghostnode mastodon tor an [@owner-konto] --yes)"; fi ;;
        an|on) mstdn_tor_on "${2:-}" ;;
        aus|off) mstdn_tor_off ;;
        *) die "Aufruf: ghostnode mastodon tor [status|an [@konto]|aus]" ;;
    esac
}
mstdn_owner_link_cmd() {   # ghostnode mastodon owner-verknuepfen [@konto] WEBSEITEN-NAME → verknüpft das lokale Owner-Konto mit ihrer GhostID (nie automatisch zusammenführen)
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    local acct='' web=''
    if [ -n "${2:-}" ]; then acct=${1#@}; web=$2; else web=${1:-}; fi
    [ -n "$web" ] || die "Aufruf: ghostnode mastodon owner-verknuepfen [@konto] WEBSEITEN-NAME"
    if [ -z "$acct" ]; then mstdn_tor_owner "" || { [ "$MSTDN_TOR_WHY" != "${MSTDN_TOR_WHY#Mehrere}" ] && die "$MSTDN_TOR_WHY"; true; }; acct=$MSTDN_TOR_NAME; fi
    [ -n "$acct" ] || { mstdn_tor_owner "" ; die "Owner-Konto nicht gefunden${MSTDN_TOR_WHY:+: $MSTDN_TOR_WHY}"; }
    mstdn_sso_link "$acct" "$web"
}
mstdn_nginx_ops_locations() {   # /sidekiq und /pghero: nur localhost und GhostVPN (10.77.0.0/24) – sonst 403
    local p
    for p in sidekiq pghero; do
        echo "    location ^~ /$p {"
        echo "        allow 127.0.0.1;"; echo "        allow ::1;"; echo "        allow $MSTDN_VPN_CIDR;"; echo "        deny all;"
        mstdn_nginx_proxy
        echo "    }"
    done
}
mstdn_autoup_cron() {   # täglich 03:30 (Zeitzone des Servers = Europe/Berlin wie beim Backup 03:17); nur mit GhostNode-Fork, sonst Datei weg
    if ! mstdn_gn_on; then rm -f "$MSTDN_AUTOUP_CRON"; return 0; fi
    local run="bash $(readlink -f "$0") mastodon autoupdate auto"
    [ -x /usr/local/sbin/ghostnode-run ] && run="/usr/local/sbin/ghostnode-run mastodon-autoupdate $run"
    printf '# erzeugt von ghostnode-root.sh – Mastodon: automatische Updates (täglich 03:30 nach dem Backup 03:17; Sicherheit/Patch nächste Nacht, normal/Minor nur Nacht auf Freitag, Hauptversion nie; Schalter: Zentrale)\nSHELL=/bin/sh\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n30 3 * * * root %s >/dev/null 2>&1\n' "$run" > "$MSTDN_AUTOUP_CRON"
    chmod 644 "$MSTDN_AUTOUP_CRON"
}
mstdn_autoup_cmd() {   # ghostnode mastodon autoupdate [status|auto|jetzt|probelauf|an|aus|freigeben|wiederherstellen [DATEI]]
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    local sub=${1:-status} f
    case "$sub" in
        status) echo "Automatische Updates: $(mstdn_autoup_summary)" ;;
        auto|jetzt|probelauf) mstdn_autoup_run "$sub" || exit 1 ;;
        an|aus)
            if mstdn_web_ok && mstdn_web_tool autoup-set "$sub" >/dev/null 2>&1; then :; else warn "Webseite nicht erreichbar – nur der Zwischenspeicher wurde gesetzt (die Zentrale ist maßgeblich)."; fi
            MSTDN_AUTOUP=$([ "$sub" = an ] && echo 1 || echo 0); mstdn_save; mstdn_state
            ok "Automatische Updates: $sub" ;;
        freigeben) MSTDN_AUTOUP_HOLD=''; MSTDN_AUTOUP_HOLD_UP=''; mstdn_save
            [ ! -f "$MSTDN_UP_SEEN" ] || sed -i '/ X$/d' "$MSTDN_UP_SEEN"   # abgelehnte Upstream-Tags werden neu geprüft (ein verschobener Tag bleibt abgelehnt, solange sein alter Eintrag steht)
            ok "Angehaltene Releases (eigener Fork-Tag und Upstream-Update) und abgelehnte Upstream-Tags werden in der nächsten Nacht neu geprüft." ;;
        wiederherstellen)
            f=${2:-$(ls -1t "$(mstdn_rollback_dir)"/vorher-*.dump 2>/dev/null | head -n1)}
            [ -n "$f" ] || die "Keine Datenbank-Sicherung vor einem Update gefunden ($(mstdn_rollback_dir))."
            case "$f" in "$(mstdn_rollback_dir)"/*.dump) ;; *) die "Nur Sicherungen aus $(mstdn_rollback_dir) (Dateiname *.dump)." ;; esac
            [ "${YES:-0}" = 1 ] || die "Das ersetzt die Datenbank durch den Stand von $(basename "$f") (Beiträge seither gehen verloren; der aktuelle Stand wird vorher gesichert). Bewusst: ghostnode mastodon autoupdate wiederherstellen [DATEI] --yes"
            mstdn_autoup_lock -n || die "Ein automatisches Mastodon-Update läuft gerade – bitte danach erneut."
            mstdn_db_restore "$f" || die "Zurückspielen fehlgeschlagen – Protokoll: $MSTDN_LOG"
            mstdn_health && ok "Datenbank zurückgespielt ($(basename "$f")); Mastodon antwortet." || warn "Mastodon antwortet nach dem Zurückspielen nicht – ghostnode mastodon logs" ;;
        *) die "Aufruf: ghostnode mastodon autoupdate [status|auto|jetzt|probelauf|an|aus|freigeben|wiederherstellen [DATEI] --yes]" ;;
    esac
}
mstdn_autoup_summary() {   # eine Zeile: Schalter + letzter Lauf
    local on=aus r at; mstdn_autoup_enabled && on=an
    r=$(mstdn_autoup_get result); at=$(mstdn_autoup_get at)
    local s="$on (Sicherheit/Patch nächste Nacht 03:30, normal/Minor nur Nacht auf Freitag, neue Hauptversion nie)"
    if [ -n "$r" ]; then s+=" · letzter Lauf: $r $(mstdn_autoup_get from) → $(mstdn_autoup_get to)$([[ "$at" =~ ^[0-9]+$ ]] && date -d "@$at" '+ (%F %H:%M)' 2>/dev/null)"; else s+=" · noch kein Lauf"; fi
    [ -z "${MSTDN_AUTOUP_HOLD:-}" ] || s+=" · angehalten bei $MSTDN_AUTOUP_HOLD (ghostnode mastodon autoupdate freigeben)"
    [ -z "${MSTDN_AUTOUP_HOLD_UP:-}" ] || s+=" · Upstream angehalten bei ${MSTDN_AUTOUP_HOLD_UP%@*} (ghostnode mastodon autoupdate freigeben)"
    echo "$s"
}
mstdn_check_r8() {   # ghostnode mastodon check / ghostnode check: Update-Prüfung, Quell-Link, Auto-Update, Backup
    local v e want_tag
    v=$(mstdn_env_get UPDATE_CHECK_URL)
    if [ "${MSTDN_UPDATE_CHECK:-0}" = 1 ]; then warn "Update-Prüfung ist AN (US-CDN Fastly, CLOUD Act) – bewusst eingeschaltet (ghostnode mastodon update-check aus)"
    elif [ -f "$MSTDN_ENV" ] && grep -q '^UPDATE_CHECK_URL=$' "$MSTDN_ENV"; then ok "Update-Prüfung aus (UPDATE_CHECK_URL leer – kein Abruf bei api.joinmastodon.org)"
    else fail "Update-Prüfung nicht ausgeschaltet (UPDATE_CHECK_URL=${v:-fehlt} in mastodon.env) – ghostnode mastodon update-check aus"; fi
    if mstdn_gn_on; then
        want_tag=${MSTDN_GN_TAG:-${MSTDN_GN_BASE:-${MSTDN_GN_SHA:-}}}
        e=$(mstdn_env_get SOURCE_TAG)
        if [ -n "$want_tag" ] && [ "$e" = "$want_tag" ] && [ "$(mstdn_env_get GITHUB_REPOSITORY)" = "$MSTDN_SRC_SLUG" ]; then ok "Quell-Link (AGPL §13): $MSTDN_SRC_SLUG @ $e${MSTDN_GN_TAG:+ (Commit ${MSTDN_GN_SHA:0:12})}${MSTDN_GN_UP:+ + Mastodon $MSTDN_GN_UP (lokal zusammengeführt)}"
        else fail "Quell-Link passt nicht zum laufenden Stand (SOURCE_TAG=${e:-fehlt}, erwartet ${want_tag:-?}) – ghostnode mastodon update neu schreibt es"; fi
        [ -n "${MSTDN_GN_TAG:-}" ] && ok "Version: Mastodon ${MSTDN_GN_VERSION:-?} – GhostSozial $(mstdn_tag_ver "$MSTDN_GN_TAG")" \
            || warn "Der laufende Stand hat keinen Release-Tag ghostsozial-vX.Y.Z (Entwicklungsstand ${MSTDN_GN_SHA:0:12}) – GHOSTSOZIAL_VERSION=$(mstdn_env_get GHOSTSOZIAL_VERSION)"
        if [ -n "${MSTDN_GN_BASE:-}" ]; then
            if [ "$(mstdn_up_git "$MSTDN_GN_SRC" rev-parse -q --verify refs/gn/lokal 2>/dev/null </dev/null)" = "${MSTDN_GN_SHA:-}" ]; then ok "Lokaler Merge: Fork-Basis ${MSTDN_GN_BASE:0:12} + Mastodon ${MSTDN_GN_UP:-?} (Merge ${MSTDN_GN_SHA:0:12}, nur auf diesem Server – Ref refs/gn/lokal)"
            else warn "Lokaler Merge ${MSTDN_GN_SHA:0:12}: Ref refs/gn/lokal in $MSTDN_GN_SRC fehlt oder weicht ab – ghostnode update setzt Fork-Basis + Mastodon ${MSTDN_GN_UP:-?} neu zusammen (gleiche Version)"; fi
            if [ "$(mstdn_env_get GHOSTSOZIAL_UPSTREAM_TAG)" = "${MSTDN_GN_UP:-}" ] && [ "$(mstdn_env_get MASTODON_VERSION_METADATA)" = "ghostnode.fork-${MSTDN_GN_BASE:0:12}.upstream-${MSTDN_GN_UP:-}" ]; then
                ok "Quell-Angabe (AGPL §13) nennt beide Teile: Fork ${MSTDN_GN_BASE:0:12} + Upstream-Tag ${MSTDN_GN_UP:-?} (GHOSTSOZIAL_UPSTREAM_TAG, Version im Fuß)"
            else fail "Quell-Angabe nennt den eingemischten Upstream-Tag ${MSTDN_GN_UP:-?} nicht (GHOSTSOZIAL_UPSTREAM_TAG/MASTODON_VERSION_METADATA) – ghostnode mastodon update neu schreibt es"; fi
        fi
        local r; r=$(mstdn_autoup_get result)
        case "$r" in
            kritisch) fail "Automatisches Update: EINGRIFF NÖTIG ($(mstdn_autoup_get from) → $(mstdn_autoup_get to)) – ghostnode mastodon autoupdate status · logs" ;;
            konflikt) warn "Automatisches Update: Konflikt – Lead muss nachziehen ($(mstdn_autoup_get from) → $(mstdn_autoup_get to)); der laufende Stand läuft unverändert" ;;
            zurueckgerollt|abgebrochen) warn "Automatisches Update: $(mstdn_autoup_summary)" ;;
            *) if mstdn_autoup_enabled; then ok "Automatische Updates: $(mstdn_autoup_summary)"; else warn "Automatische Updates sind AUS (Zentrale → Mastodon): $(mstdn_autoup_summary)"; fi ;;
        esac
        [ -f "$MSTDN_AUTOUP_CRON" ] || warn "Zeitplan für automatische Updates fehlt ($MSTDN_AUTOUP_CRON) – ghostnode mastodon update"
    else ok "Automatische Updates: nur mit dem GhostNode-Fork (Quelle original)"; fi
    if grep -qx 'AUTHORIZED_FETCH=true' "$MSTDN_ENV" 2>/dev/null && ! grep -qiE '^(ALLOWED_PRIVATE_ADDRESSES|http_proxy|https_proxy|all_proxy)=' "$MSTDN_ENV" && grep -qx 'RAILS_ENV=production' "$MSTDN_ENV"; then ok "Härtung: AUTHORIZED_FETCH=true, kein ALLOWED_PRIVATE_ADDRESSES, kein Proxy, RAILS_ENV=production"
    else fail "Härtung der Mastodon-Umgebung unvollständig (AUTHORIZED_FETCH/ALLOWED_PRIVATE_ADDRESSES/Proxy/RAILS_ENV) – ghostnode mastodon update"; fi
    if [ -n "${DOMAIN:-}" ]; then local sz; if sz=$(mstdn_sozapi_status); then ok "$sz"; else fail "$sz"; fi; fi
    local ng=$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf
    if [ -f "$ng" ] && [ -s "${MSTDN_LE:-/etc/letsencrypt/live}/$MSTDN_HOST/fullchain.pem" ]; then
        if grep -q 'limit_req zone=gn_mstdn_inbox' "$ng" && grep -q 'return 415' "$ng" && grep -q 'Content-Security-Policy "sandbox"' "$ng"; then ok "nginx: /inbox begrenzt + nur ActivityPub (415), /system/ mit CSP sandbox"
        else fail "nginx: Härtung (limit_req für /inbox, 415, CSP sandbox für /system/) fehlt – ghostnode mastodon update"; fi
    fi
    if mstdn_gate_on; then mstdn_tor_check || true; else ok "Tor (GHOSTNODE_GATE) aus – Standard (ghostnode mastodon tor an)"; fi
    if [ -f "$ng" ] && [ -s "${MSTDN_LE:-/etc/letsencrypt/live}/$MSTDN_HOST/fullchain.pem" ]; then
        if grep -q 'location ^~ /sidekiq' "$ng" && grep -q 'location ^~ /pghero' "$ng" && grep -q "allow $MSTDN_VPN_CIDR" "$ng"; then ok "nginx: /sidekiq und /pghero nur von localhost + GhostVPN"
        else fail "nginx: /sidekiq und /pghero nicht gesperrt – ghostnode mastodon update"; fi
    fi
    if [ -f "$ng" ] && [ -s "${MSTDN_LE:-/etc/letsencrypt/live}/$MSTDN_HOST/fullchain.pem" ]; then
        local pblock; pblock=$(awk '/location \^~ \/gn-private\//{f=1} f{print} f&&/^    \}/{exit}' "$ng")
        if grep -q '^        internal;$' <<<"$pblock" && grep -q 'access_log off;' <<<"$pblock" && grep -q 'disable_symlinks on;' <<<"$pblock" && grep -qF 'Cross-Origin-Resource-Policy "same-site"' <<<"$pblock" && grep -qF "alias $MSTDN_DATA/private_media/;" <<<"$pblock" && grep -q 'limit_req zone=gn_mstdn_media' "$ng" && grep -q 'proxy_no_cache 1;' "$ng"; then ok "nginx: private Medien nur intern (X-Accel-Redirect, ohne Protokoll, ohne Links), /gn/m/ begrenzt + nie zwischengespeichert"
        else fail "nginx: private Medien (/gn-private/ intern, /gn/m/ begrenzt) fehlen – ghostnode mastodon update"; fi
    fi
    if [ -d "$MSTDN_DATA/private_media" ] && [ "$(stat -c '%a' "$MSTDN_DATA/private_media" 2>/dev/null)" = 2750 ] && [ "$(stat -c '%g' "$MSTDN_DATA/private_media" 2>/dev/null)" = "$(getent group "$MSTDN_PRIVATE_GROUP" | cut -d: -f3)" ] && grep -q '^GHOSTSOZIALS_MEDIA_SECRET=' "$MSTDN_ENV" 2>/dev/null; then
        ok "Private Medien: $MSTDN_DATA/private_media (2750, Gruppe $MSTDN_PRIVATE_GROUP), Geheimnis gesetzt"
        if command -v runuser >/dev/null 2>&1 && [ "$(id -u)" = 0 ]; then   # echte Leseprobe als Webserver-Benutzer (Durchgang durch $MSTDN_DATA + Datei)
            if runuser -u "$MSTDN_PRIVATE_GROUP" -- test -r "$MSTDN_DATA/private_media/.platzhalter"; then ok "Private Medien: Webserver ($MSTDN_PRIVATE_GROUP) kann lesen"
            else fail "Private Medien: Webserver ($MSTDN_PRIVATE_GROUP) kann $MSTDN_DATA/private_media nicht lesen (Rechte von $MSTDN_DATA: 0710 root:$MSTDN_PRIVATE_GROUP) – ghostnode mastodon update"; fi
        fi
    else fail "Private Medien: Ordner ($MSTDN_DATA/private_media, 2750) oder GHOSTSOZIALS_MEDIA_SECRET fehlt – ghostnode mastodon update"; fi
    if [ -f "$CONF_DIR/backup.d/mastodon.sh" ] && grep -q 'pg_dump' "$CONF_DIR/backup.d/mastodon.sh" && grep -q "$(basename "$MSTDN_ENV")" "$CONF_DIR/backup.d/mastodon.sh"; then
        ok "Backup-Teil Mastodon: Datenbank (pg_dump) + $(basename "$MSTDN_ENV")/$(basename "$MSTDN_DB_ENV")/$(basename "$MSTDN_CONF")$([ "$MSTDN_MEDIA_BACKUP" = 1 ] && echo ' + Medien' || echo ' (Medien nicht – ghostnode speicher an mastodon-medien)')"
    else fail "Backup-Teil Mastodon fehlt oder unvollständig ($CONF_DIR/backup.d/mastodon.sh) – ghostnode mastodon update"; fi
}
cmd_mastodon() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in --daten-loeschen) MSTDN_WIPE=1 ;; --host=*) MSTDN_HOST=${a#--host=}; MSTDN_HOST_SET=1 ;; -*) ;; *) pos+=("$a") ;; esac; done
    local sub=${pos[0]:-status}
    case "$sub" in status|logs|log) ;; *)   # 🗄 während eines Zusatzspeicher-Umzugs keine Container starten/ändern
        if declare -F sp_move_running >/dev/null && sp_move_running; then [ "$sub" = auto ] && return 0; die "Zusatzspeicher-Umzug läuft – „ghostnode mastodon $sub“ bitte danach (Stand: ghostnode speicher status)."; fi ;; esac
    local mut=0   # R8: Umbauten nie gleichzeitig mit einem automatischen Update (Anzeigen wie „… status“ bleiben frei)
    case "$sub" in bauen|build|owner-verknuepfen) mut=1 ;; quelle|source|tor|gate|update-check|sozapi) [ "${pos[1]:-status}" = status ] || mut=1 ;; esac
    if [ "$mut" = 1 ]; then mstdn_autoup_lock -n || die "Ein automatisches Mastodon-Update (oder ghostnode update) läuft gerade – „ghostnode mastodon $sub“ bitte danach."; fi
    case "$sub" in
        status) mstdn_status ;;
        kofi) mstdn_installed || die "Nicht eingerichtet."; mstdn_load
            case "${pos[1]:-status}" in
                status) echo "Ko-fi-Link im Fuß: $([ -n "$MSTDN_KOFI" ] && echo "https://ko-fi.com/$MSTDN_KOFI" || echo aus) (nur GhostNode-Fork; ändern: ghostnode mastodon kofi NAME|aus)" ;;
                aus|off) MSTDN_KOFI=''; mstdn_save; mstdn_kofi_env || true; ok "Ko-fi-Link aus" ;;
                *) [[ "${pos[1]}" =~ ^[A-Za-z0-9_-]{1,40}$ ]] || die "Ko-fi-Name: nur Buchstaben, Ziffern, _ und - (max. 40)."
                   MSTDN_KOFI=${pos[1]}; mstdn_save; mstdn_kofi_env || true; ok "Ko-fi-Link: https://ko-fi.com/$MSTDN_KOFI" ;;
            esac
            if mstdn_gn_on; then mstdn_run_log mstdn_dc up -d --force-recreate web || warn "Mastodon-Web ließ sich nicht neu starten – Protokoll: $MSTDN_LOG"; fi ;;
        abzeichen|badges) mstdn_installed || die "Nicht eingerichtet."; mstdn_load; mstdn_abzeichen ;;
        farben|rollenfarben) mstdn_installed || die "Nicht eingerichtet."; mstdn_load; mstdn_rollen ;;   # Farben/Abzeichen der Rollen (nicht der Abgleich „rollen“)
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
        quelle|source) mstdn_quelle_cmd "${pos[1]:-status}" ;;   # offizielle Abbilder oder eigener GhostNode-Fork (nicht verwechseln mit „rollen“/„farben“)
        bauen|build) mstdn_bauen_cmd ;;
        check|pruefen) mstdn_installed || die "Nicht eingerichtet."; mstdn_load; mstdn_check ;;   # R8: Update-Prüfung, Quell-Link, Auto-Update, Backup
        tor|gate) mstdn_tor_cmd "${pos[1]:-status}" "${pos[2]:-}" ;;   # R1b/R8: Tor (GHOSTNODE_GATE) – nur gemeinsam mit OIDC/Verbindung/Notzugang, Standard aus
        owner-verknuepfen|owner-link) mstdn_owner_link_cmd "${pos[1]:-}" "${pos[2]:-}" ;;   # lokales Owner-Konto mit der GhostID verknüpfen (nie zusammenführen)
        sozapi) mstdn_sozapi_cmd "${pos[1]:-status}" ;;   # R2/R8: Verbindung zur Webseite (Schlüssel: nie angezeigt) – status|rotieren|alt-entfernen
        update-check|updatecheck) mstdn_update_check_cmd "${pos[1]:-status}" ;;   # R8: Prüfung bei api.joinmastodon.org (US-CDN Fastly, CLOUD Act) – Standard aus
        autoupdate|auto-update|autoup) mstdn_autoup_cmd "${pos[1]:-status}" "${pos[2]:-}" ;;   # R8: automatische Updates (cron 03:30; Schalter in der Zentrale)
        forkupdate) mstdn_forkupdate_cmd ;;   # ⬆️ nur vom Root-Agent (Update-Freigabe per Passkey); ohne Pin wie ein normales Fork-Update
        rollen|roles) mstdn_roles_sync full || exit 1 ;;   # 9.6: Moderator/Admin/Owner aus der Webseite
        sperrliste|blocklist) mstdn_iftas_cmd "${pos[1]:-status}" ;;   # 9.6: IFTAS-Sperrliste
        fetcher|fedifetcher) ff_cmd "${pos[@]:1}" ;;   # 🤖 FediFetcher (Block „gn-fedifetcher“, Modul 59)
        konto|account) mstdn_installed || die "Nicht eingerichtet."; mstdn_account_cmd "${pos[1]:-}" "${pos[2]:-}" "${pos[3]:-}" "${pos[4]:-}" ;;   # 9.6: Hooks für den Bann-Abgleich
        auto) mstdn_auto ;;   # jede Minute über den Agent
        regeln) declare -F rz_cmd >/dev/null || die "Modul gn-regeln fehlt (server/module/73-regeln.sh)."; rz_cmd mastodon ;;   # 📜 Regel-Zentrale (Block „gn-regeln“)
        zahlen|benutzer|domain|pflege|admin-abgleich|einstellen) declare -F dst_cmd >/dev/null || die "Modul gn-dienste fehlt (server/module/70-dienste.sh)."
            dst_cmd mastodon "${ARGS[@]}" ;;   # 🧩 Zentrale → Dienste (Block „gn-dienste“)
        *) die "Aufruf: ghostnode mastodon [status|install|update|remove [--daten-loeschen]|logs|admin @name E-MAIL|register offen|antrag|zu|theme [an|aus]|maskottchen [fuchs|geist|aus]|sso [an|aus|status|verknuepfen @konto NAME]|rollen|farben|abzeichen|sperrliste [status|jetzt|an|aus|probelauf]|quelle [status|original|ghostnode]|kofi [NAME|aus|status]|bauen|check|tor [status|an [@konto] --yes|aus]|owner-verknuepfen [@konto] NAME|sozapi [status|rotieren|alt-entfernen]|update-check [status|an|aus]|autoupdate [status|jetzt|probelauf|an|aus|freigeben|wiederherstellen --yes]|fetcher [status|an|aus] [@konto]|konto sperren|freigeben …|zahlen|benutzer suche|antraege|rolle|sperren|entsperren|bestaetigen|freigeben …|domain liste|sperren|freigeben D|pflege cache|medien TAGE|admin-abgleich|einstellen --registrierung=…|regeln]" ;;
    esac
}
# <<< gn-mastodon
