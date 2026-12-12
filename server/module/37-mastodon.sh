# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mastodon: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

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
MSTDN_CONF_VARS=(MSTDN_HOST MSTDN_INSTALLED MSTDN_REG MSTDN_SSO MSTDN_MEDIA_BACKUP MSTDN_DB_READY MSTDN_THEME MSTDN_SSO_AUTO MSTDN_MASCOT
    MSTDN_SOURCE MSTDN_GN_SHA MSTDN_GN_VERSION MSTDN_GN_WEB_ID MSTDN_GN_STREAM_ID MSTDN_GN_BUILT MSTDN_GN_ROLLEN_CSS MSTDN_KOFI MSTDN_MEDIEN)   # Quelle: original|ghostnode (eigener Fork, siehe unten)

mstdn_installed() { [ -f "$MSTDN_CONF" ]; }
mstdn_load() {
    # shellcheck source=/dev/null
    if [ -f "$MSTDN_CONF" ] && conf_source_ok "$MSTDN_CONF"; then . "$MSTDN_CONF"; fi
    MSTDN_HOST=${MSTDN_HOST:-social.${DOMAIN:-example.org}}; MSTDN_REG=${MSTDN_REG:-zu}; MSTDN_SSO=${MSTDN_SSO:-0}
    MSTDN_MEDIA_BACKUP=${MSTDN_MEDIA_BACKUP:-0}; MSTDN_DB_READY=${MSTDN_DB_READY:-0}; MSTDN_THEME=${MSTDN_THEME:-1}; MSTDN_SSO_AUTO=${MSTDN_SSO_AUTO:-1}
    MSTDN_KOFI=${MSTDN_KOFI-ghostnodelabs}; [[ "$MSTDN_KOFI" =~ ^[A-Za-z0-9_-]{1,40}$ ]] || MSTDN_KOFI=''   # Ko-fi-Seite im Fuß (Fork); leer/ungültig = kein Link
    case "${MSTDN_SOURCE:-}" in ghostnode) ;; *) MSTDN_SOURCE=original ;; esac
    [ "${MSTDN_MEDIEN:-}" = lokal ] || MSTDN_MEDIEN=box   # Medien: Standard auf der Storage Box (Zusatzspeicher, Bereich mastodon-medien); lokal nur bewusst   # fehlt/unbekannt → offizielle Abbilder (alte Installationen unverändert)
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
    # 🗄 Medien auf der Storage Box (Bereich mastodon-medien aktiv ODER system/ eingehängt): nie ins lokale Backup tarren – auch nicht mit
    # MSTDN_MEDIA_BACKUP=1 (liefe über FUSE durch alle Medien, füllte die lokale Platte); stattdessen Hinweis-Datei + Ausgabe wie bei Pixelfed
    local bd=${SP_B_D:-$CONF_DIR/speicher/bereiche}
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Wiederherstellen: server/ROOTSERVER.md → Mastodon.
if [ -f $MSTDN_CONF ] && [ -f $MSTDN_COMPOSE_DIR/docker-compose.yml ]; then
    MSTDN_BOX=""; { [ -f $bd/mastodon-medien.conf ] || mountpoint -q -- $MSTDN_DATA/system 2>/dev/null; } && MSTDN_BOX=1
    [ -z "\$MSTDN_BOX" ] || echo "Mastodon-Medien (system/) liegen auf der Storage Box (Zusatzspeicher, Bereich mastodon-medien) und sind NICHT in diesem Backup." | tee "\$W/mastodon-medien-HINWEIS.txt"
    { docker compose -p $MSTDN_PROJECT -f $MSTDN_COMPOSE_DIR/docker-compose.yml exec -T db pg_dump -U $MSTDN_DB_USER -Fc $MSTDN_DB_NAME > "\$W/mastodon-datenbank.dump" \\
      && [ -s "\$W/mastodon-datenbank.dump" ] \\
      && tar -czf "\$W/mastodon-einstellungen.tar.gz" -C $CONF_DIR $(basename "$MSTDN_CONF") $(basename "$MSTDN_ENV") $(basename "$MSTDN_DB_ENV") \\
      && { [ -n "\$MSTDN_BOX" ] || ! grep -q "^MSTDN_MEDIA_BACKUP='1'" $MSTDN_CONF || tar -czf "\$W/mastodon-medien.tar.gz" -C $MSTDN_DATA system; }; } \\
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
            mstdn_env_put OIDC_AUTH_ENDPOINT "https://$DOMAIN/oauth/authorize" || true   # Start ohne Discovery-Abruf (CSP form-action), Discovery bleibt für die Anmeldung
            mstdn_env_put OIDC_SCOPE openid,profile,email || true
            mstdn_env_put OIDC_UID_FIELD sub || true
            mstdn_env_put OIDC_REDIRECT_URI "https://$MSTDN_HOST/auth/auth/openid_connect/callback" || true
            mstdn_env_put OIDC_USE_PKCE true || true
            mstdn_env_put OIDC_SECURITY_ASSUME_EMAIL_IS_VERIFIED false || true   # E-Mail bestätigt Mastodon selbst
            mstdn_env_put OMNIAUTH_ONLY false || true
            MSTDN_SSO=1
            mstdn_one_click_env || true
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
            if mstdn_one_click_env && mstdn_gn_on; then mstdn_run_log mstdn_dc up -d --force-recreate web || warn "Mastodon-Web ließ sich nicht neu starten – Protokoll: $MSTDN_LOG"; fi
            if [ "$1" = an ] && ! mstdn_nginx_sub_ok; then warn "nginx ohne Modul „sub“ – automatische Anmeldung nicht möglich, GhostNode-Knopf bleibt."; fi
            ok "Mastodon-Anmeldung: $([ "$1" = an ] && echo 'nur GhostNode (automatisch) · Notzugang /auth/sign_in?lokal=1' || echo 'GhostNode + eigene (normale Anmeldeseite)')" ;;
        verknuepfen|verknüpfen|link) mstdn_sso_link "${2:-}" "${3:-}" ;;
        *) die "Aufruf: ghostnode mastodon sso [an|aus|status|verknuepfen @konto WEBSEITEN-NAME]" ;;
    esac
}
mstdn_media_default() {   # mstdn_media_default neu|pflege – Bereich mastodon-medien des Zusatzspeichers (Block gn-speicher)
    mstdn_save   # --medien= gespeichert, bevor der Zusatzspeicher es liest
    declare -F sp_app_media >/dev/null || return 0
    sp_app_media mastodon-medien "$1"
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
    printf '{"installed":true,"url":"https://%s","domain":"%s","version":"%s","registrations":"%s","sso":%s,"sso_auto":%s,"admin_subs":%s,"media_backup":%s,"source":"%s","source_sha":"%s","updated":%s}\n' \
        "$MSTDN_HOST" "$MSTDN_HOST" "${MSTDN_INSTALLED:-?}" "$MSTDN_REG" "$([ "$MSTDN_SSO" = 1 ] && echo true || echo false)" \
        "$(mstdn_sso_auto_on && mstdn_nginx_sub_ok && echo true || echo false)" "$admins" "$([ "$MSTDN_MEDIA_BACKUP" = 1 ] && echo true || echo false)" \
        "$(mstdn_gn_on && echo ghostnode || echo original)" "$gsha" "$(date +%s)" > "$MSTDN_STATE.tmp"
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
    if declare -F ff_check >/dev/null; then ff_check; fi   # 🤖 FediFetcher (nur wenn an)
    return 0
}

mstdn_install() {   # einrichten oder (wenn schon da) auf die festen Abbilder bringen
    # 🗄 Zusatzspeicher-Umzug läuft (Mastodon absichtlich angehalten): nichts starten – Container sähen sonst den alten Ordner
    if declare -F sp_move_running >/dev/null && sp_move_running; then warn "Mastodon: Zusatzspeicher-Umzug läuft – Einrichten/Update übersprungen (danach erneut: ghostnode mastodon install)."; return 1; fi
    mstdn_load
    [ -z "${MSTDN_ARG_MEDIEN:-}" ] || MSTDN_MEDIEN=$MSTDN_ARG_MEDIEN   # --medien=box|lokal (install/update)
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
    pf_mastodon_prepare || true   # 9.6: internes Postfach – Mails über das lokale Postfix (nur wenn eingerichtet; eigene SMTP-Werte bleiben)
    if mstdn_gn_on; then   # eigener Fork: neuer signierter Commit derselben Version → bauen + umschalten (mit Rücknahme); sonst bleibt das laufende Abbild
        mstdn_gn_refresh || true
        mstdn_gn_pins_ok || die "GhostNode-Abbilder: $MSTDN_GN_WHY – neu bauen: ghostnode mastodon quelle ghostnode · zurück: ghostnode mastodon quelle original"
    fi
    local medien_neu=neu; [ -d "$MSTDN_DATA/system" ] && medien_neu=pflege   # erneut eingerichtet (nach „remove“, Daten behalten): nie still umziehen
    mstdn_files
    # 🗄 neu: Medien gleich auf die Storage Box (Standard, wenn der Zusatzspeicher an + eingehängt ist) – vor dem ersten Container-Start,
    # der leere Ordner ist schnell umgezogen; sonst Hinweis. Bestehende Medien zieht nie ein Update still um (unten nur ein Hinweis).
    [ "$fresh" = 0 ] || mstdn_media_default "$medien_neu"
    if ! mstdn_images_present; then
        local only=(); mstdn_gn_on && only=(db redis)   # GhostNode-Build: nur PostgreSQL/Valkey aus der Registry – Mastodon nie
        mstdn_run_log mstdn_dc pull -q "${only[@]}" || die "Abbilder nicht ladbar (ghcr.io / Docker Hub erreichbar?) – Protokoll: $MSTDN_LOG"
        ok "Abbilder geladen (Tag + Digest geprüft): $(mstdn_gn_on && echo PostgreSQL, Valkey || echo "Mastodon $MSTDN_VERSION, PostgreSQL, Valkey")"
    fi
    mstdn_env_tool_secrets
    mstdn_nginx; mstdn_cert; mstdn_nginx
    mstdn_sso
    mstdn_nginx   # GhostNode-Anmeldung als Standard (nur mit eingerichtetem SSO + MSTDN_SSO_AUTO=1)
    if [ "${MSTDN_INSTALLED:-}" != "$tv" ] || [ "${MSTDN_DB_READY:-0}" != 1 ]; then mstdn_db; fi
    MSTDN_INSTALLED=$tv; mstdn_save
    mstdn_unit
    if [ "$MSTDN_THEME" = 1 ]; then mstdn_theme_apply an || true; fi   # GhostNode-Look; ein Fehler hält das Update nie auf
    if [ "$MSTDN_THEME" = 1 ] && [ "${MSTDN_MASCOT:-fuchs}" != aus ]; then mstdn_mascot_apply "${MSTDN_MASCOT:-fuchs}" 0 || true; fi   # nur, wenn noch keins gesetzt ist
    mstdn_backup_hook
    mstdn_state
    if declare -F mstdn_admin_sync >/dev/null && declare -F sso_web_ok >/dev/null; then mstdn_admin_sync || true; fi   # Superuser → Mastodon-Admin
    if declare -F avs_sync >/dev/null; then avs_sync full || true; fi   # 9.6: Profilbilder → Mastodon (Block „gn-avatar“, GhostNode ist die einzige Quelle)
    mstdn_roles_sync full || true   # 9.6: Moderator/Admin/Owner aus der Webseite
    mstdn_iftas_sync auto || true   # 9.6: IFTAS-Sperrliste (an, solange in der Zentrale nicht ausgeschaltet)
    if declare -F ff_update >/dev/null; then ff_update || true; fi   # 🤖 FediFetcher: nur wenn an (feste Version, Units, offene Widerrufe)
    [ "$fresh" = 1 ] || mstdn_media_default pflege   # bestehende lokale Medien: nur Hinweis mit Befehl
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
    # 🗄 Medien auf der Storage Box (Bereich mastodon-medien): „rm -rf“ liefe durch den Bind und löschte sie dort ohne Backup – erst zurückholen
    if [ "$wipe" = 1 ] && { { declare -F sp_b_active >/dev/null && sp_b_active mastodon-medien; } || findmnt -rn -o TARGET 2>/dev/null | grep -qF "$MSTDN_DATA/"; }; then
        die "Mastodon-Medien liegen auf der Storage Box (oder unter $MSTDN_DATA ist etwas eingehängt) – NICHTS gelöscht. Erst: ghostnode speicher bereich aus mastodon-medien, dann erneut."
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
    rm -f "$MSTDN_CRON_FILE" "$MSTDN_PFLEGE" "$MSTDN_NGINX_DIR/sites-enabled/ghostnode-mastodon.conf" "$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    if want web && [ -f "${WEB_DIR:-/nonexistent}/tools/mastodon-oidc.php" ]; then (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mastodon-oidc.php" remove >/dev/null 2>&1) && ok "OIDC-App auf der Webseite entfernt"; fi
    rm -f "$MSTDN_STATE" "$CONF_DIR/backup.d/mastodon.sh"
    rm -rf "$MSTDN_COMPOSE_DIR"
    if [ "$wipe" = 1 ]; then
        rm -rf --one-file-system "$MSTDN_DATA"; rm -f "$MSTDN_ENV" "$MSTDN_DB_ENV" "$MSTDN_ADMIN_FILE" "$MSTDN_CONF"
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
# >>> Abzeichen + Rollen (2026-12-07): eigene Abzeichen-Emojis (server/themes/mastodon-abzeichen/*.png, eigene Zeichnung) und Rollen
# mit Farben (server/themes/mastodon-rollen.rb). Datei wird per „docker compose cp“ in den laufenden web-Container gelegt – kein
# Bind-Mount: fehlt die Quelle, legt Docker dort sonst einen leeren ORDNER an (genau das ist am 07.12. passiert).
mstdn_themes_dir() { echo "${MSTDN_THEMES_DIR:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes}"; }
mstdn_web_running() { mstdn_dc ps --status running --services </dev/null 2>/dev/null | grep -qx web; }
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
#   Quelle      nur gültig signierte Commits (gn_git_update, gleiche Regeln wie Webseite/Module; GN_ALLOW_UNSIGNED wie dort), root-eigen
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
    if mstdn_gn_on; then echo "GhostNode-Fork ${MSTDN_GN_SHA:0:12} (Mastodon ${MSTDN_GN_VERSION:-?})"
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

# ---- Quelle holen (nur signiert), Version lesen und prüfen
mstdn_gn_fetch() {   # → 0 aktualisiert/aktuell, 1 Fehler, 2 keine freigegebene (signierte) Version; Text in GN_GIT_INFO
    local mode='' rc=0
    if [ ! -d "$MSTDN_GN_SRC/.git" ]; then   # erster Abruf: leeres Repo + origin, dann dieselbe Prüfung wie bei jedem Update
        install -d -m 0755 "$(dirname "$MSTDN_GN_SRC")" "$MSTDN_GN_SRC"
        git -c init.defaultBranch="$MSTDN_GN_BRANCH" init -q "$MSTDN_GN_SRC" && git_v "$MSTDN_GN_SRC" remote add origin "$MSTDN_GN_REPO" \
            || { GN_GIT_INFO="git init fehlgeschlagen"; return 1; }
        mode=--hard
        echo "  Erster Abruf der GhostNode-Quelle (ganze Mastodon-Historie, einige 100 MB) …"
    fi
    git_v "$MSTDN_GN_SRC" remote set-url origin "$MSTDN_GN_REPO" 2>/dev/null || true
    GN_GIT_PIN=${MSTDN_GN_PIN:-} GN_GIT_BRANCH=$MSTDN_GN_BRANCH gn_git_update "$MSTDN_GN_SRC" $mode || rc=$?   # ⬆️ MSTDN_GN_PIN nur bei „mastodon forkupdate“ (Passkey-Freigabe)
    chown -R root:root "$MSTDN_GN_SRC" 2>/dev/null || true
    return $rc
}
mstdn_gn_head() { git_v "$MSTDN_GN_SRC" rev-parse -q --verify HEAD 2>/dev/null; }
mstdn_gn_src_version() {   # mstdn_gn_src_version SHA → vX.Y.Z aus lib/mastodon/version.rb (major/minor/patch; Vorabversion → Fehler)
    git_v "$MSTDN_GN_SRC" show "$1:lib/mastodon/version.rb" 2>/dev/null | awk '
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
mstdn_gn_resources_ok() {   # freier RAM + Swap ≥ MSTDN_GN_MIN_MEM_MB, freier Platz unter Dockers Datenordner ≥ MSTDN_GN_MIN_DISK_MB
    local mem disk root
    mem=$(awk '/^MemAvailable:/{a=$2} /^SwapFree:/{s=$2} END{print int((a+s)/1024)}' "${MSTDN_MEMINFO:-/proc/meminfo}" 2>/dev/null) || mem=0
    root=${MSTDN_DOCKER_ROOT:-$(docker info -f '{{.DockerRootDir}}' 2>/dev/null </dev/null || true)}; root=${root:-/var/lib/docker}
    while [ ! -d "$root" ] && [ "$root" != / ]; do root=$(dirname "$root"); done
    disk=$(df -Pm "$root" 2>/dev/null | awk 'NR==2{print $4}') || disk=0
    if [ "${mem:-0}" -lt "$MSTDN_GN_MIN_MEM_MB" ]; then
        warn "Zu wenig Arbeitsspeicher für den Bau: ${mem:-0} MB frei (RAM + Swap), nötig ≈ $MSTDN_GN_MIN_MEM_MB MB – nichts gebaut. Swap anlegen oder Dienste pausieren."; return 1
    fi
    if [ "${disk:-0}" -lt "$MSTDN_GN_MIN_DISK_MB" ]; then
        warn "Zu wenig Platz für den Bau: $(( ${disk:-0} / 1024 )) GB frei unter $root, nötig ≈ $(( MSTDN_GN_MIN_DISK_MB / 1024 )) GB – nichts gebaut (alte Abbilder: docker image prune)."; return 1
    fi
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
mstdn_gn_build() {   # mstdn_gn_build SHA VERSION → baut Web + Streaming (oder nutzt einen geprüften, schon gebauten Stand); Ergebnis in MSTDN_GN_BUILT
    local sha=$1 ver=$2 web st dir=$MSTDN_GN_BUILD_DIR rc=0 reg=() b=()
    read -r -a b <<<"${MSTDN_GN_BUILT:-}"
    if [ "${b[0]:-}" = "$sha" ] && [ "${b[1]:-}" = "$ver" ] && mstdn_gn_ids_ok "$ver" "$sha" "${b[2]:-}" "${b[3]:-}"; then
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
        [[ "$w" == OK* && "$s" == OK* ]] && return 0
        [ "$i" -lt "$MSTDN_HEALTH_TRIES" ] && sleep "$MSTDN_HEALTH_SLEEP"
    done
    return 1
}
mstdn_switch_vars() {   # mstdn_switch_vars QUELLE SHA VERSION WEB-ID STREAM-ID – setzt die Quelle (ohne zu speichern)
    MSTDN_SOURCE=$1; MSTDN_GN_SHA=$2; MSTDN_GN_VERSION=$3; MSTDN_GN_WEB_ID=$4; MSTDN_GN_STREAM_ID=$5
}
mstdn_switch() {   # mstdn_switch QUELLE SHA VERSION WEB-ID STREAM-ID ZIELVERSION → 0 umgeschaltet + gesund, 1 abgebrochen/zurückgenommen
    local new_inst=$6 old_inst=${MSTDN_INSTALLED:-} yml=$MSTDN_COMPOSE_DIR/docker-compose.yml bak
    local old=("$MSTDN_SOURCE" "${MSTDN_GN_SHA:-}" "${MSTDN_GN_VERSION:-}" "${MSTDN_GN_WEB_ID:-}" "${MSTDN_GN_STREAM_ID:-}")
    [ -f "$yml" ] || { warn "Compose-Datei fehlt ($yml) – zuerst: ghostnode mastodon install"; return 1; }
    mstdn_backup_before "Umschalten der Mastodon-Quelle" || return 1
    bak=$(mktemp "$MSTDN_COMPOSE_DIR/.compose.vorher.XXXXXX"); cp -a "$yml" "$bak"
    ( umask 077; : >> "$MSTDN_LOG" ); chmod 600 "$MSTDN_LOG" 2>/dev/null || true
    mstdn_switch_vars "$1" "$2" "$3" "$4" "$5"
    mstdn_files
    echo "  Umschalten auf: $(mstdn_src_name) – Migrationen, Neustart, Prüfung (/health) …"
    if [ -n "$old_inst" ] && [ "$new_inst" != "$old_inst" ]; then mstdn_switch_upgrade "$new_inst" "$old_inst" "$bak" "${old[@]}"; return $?; fi
    if mstdn_run_log mstdn_dc up -d db redis && mstdn_db_wait && [ "$(mstdn_has_schema)" = t ] && mstdn_migrate_update && mstdn_health; then
        MSTDN_INSTALLED=$new_inst; mstdn_save; rm -f "$bak"; mstdn_state
        ok "Mastodon läuft mit: $(mstdn_src_name) – /health OK"
        return 0
    fi
    warn "Umschalten fehlgeschlagen – nehme zurück (alte Abbilder, alte Compose-Datei) …"
    mstdn_switch_vars "${old[@]}"; MSTDN_INSTALLED=$old_inst
    mv -f "$bak" "$yml"; mstdn_save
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
       && mstdn_run_log mstdn_dc run --rm -T -e SKIP_POST_DEPLOYMENT_MIGRATIONS=true web bundle exec rails db:migrate \
       && mstdn_run_log mstdn_dc up -d --remove-orphans && mstdn_health; then
        MSTDN_INSTALLED=$new_inst; mstdn_save; rm -f "$bak"; mstdn_state
        if mstdn_run_log mstdn_dc run --rm -T web bundle exec rails db:migrate && mstdn_health; then
            ok "Mastodon läuft mit: $(mstdn_src_name) – Update $old_inst → $new_inst, /health OK"; return 0
        fi
        fail "Update auf $new_inst: Migrationen nach dem Neustart fehlgeschlagen – $(mstdn_src_name) bleibt aktiv (Rücknahme wäre hier unsicher). Protokoll: $MSTDN_LOG · Backup: /var/backups/ghostnode"
        return 1
    fi
    warn "Update auf $new_inst fehlgeschlagen (vor den Post-Deployment-Migrationen) – nehme zurück (alte Abbilder, alte Compose-Datei) …"
    mstdn_switch_vars "$@"; MSTDN_INSTALLED=$old_inst
    mv -f "$bak" "$yml"; mstdn_save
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
    mstdn_switch ghostnode "$sha" "$ver" "${b[2]}" "${b[3]}" "$ver" || return 1
    mstdn_gn_after_switch
    if [ "$was_gn" = 1 ] && [ -n "$old_sha" ] && [ "$old_sha" != "$sha" ]; then   # vorheriger Build wird nicht mehr gebraucht (Platz)
        docker image rm "$(mstdn_gn_tag web "$old_ver" "$old_sha")" "$(mstdn_gn_tag streaming "$old_ver" "$old_sha")" </dev/null >/dev/null 2>&1 || true
    fi
}
mstdn_gn_refresh() {   # aus install/update (Quelle ghostnode): neuer signierter Commit → bauen + umschalten; sonst bleibt das laufende Abbild
    local rc=0 head b=()
    mstdn_gn_fetch || rc=$?
    [ "$rc" = 0 ] || warn "GhostNode-Quelle: $GN_GIT_INFO – Mastodon bleibt auf ${MSTDN_GN_SHA:0:12}"
    head=$(mstdn_gn_head) || head=""
    if [ -n "$head" ] && [ "$head" != "${MSTDN_GN_SHA:-}" ]; then
        echo "  Neue signierte Version des GhostNode-Forks: ${head:0:12} (läuft: ${MSTDN_GN_SHA:0:12})"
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
    head=$(mstdn_gn_head) || { warn "Keine gültig signierte Version des Forks – nichts gebaut, Mastodon bleibt bei: $(mstdn_src_name)."; return 1; }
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
        ghostnode|fork) mstdn_to_ghostnode || exit 1 ;;
        original|offiziell|upstream) mstdn_to_original || exit 1 ;;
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
mstdn_bauen_cmd() {   # ghostnode mastodon bauen – signierte Quelle holen, Version prüfen, Abbilder bauen (ohne umzuschalten)
    local rc=0 head ver
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load
    step "Mastodon: GhostNode-Fork bauen"
    mstdn_gn_fetch || rc=$?
    case $rc in 0) ok "Quelle: $GN_GIT_INFO" ;; 2) warn "Quelle: $GN_GIT_INFO" ;; *) die "Quelle nicht geholt: $GN_GIT_INFO" ;; esac
    head=$(mstdn_gn_head) || die "Keine gültig signierte Version des Forks – nichts gebaut."
    ver=$(mstdn_gn_src_version "$head") || die "lib/mastodon/version.rb im Fork nicht lesbar (oder Vorabversion) – nichts gebaut."
    mstdn_gn_version_ok "$ver" || exit 1
    mstdn_gn_build "$head" "$ver" || exit 1
    if mstdn_gn_on && [ "$head" = "${MSTDN_GN_SHA:-}" ]; then echo "  Läuft bereits."; else echo "  Einschalten: ghostnode mastodon quelle ghostnode"; fi
}
cmd_mastodon() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in --daten-loeschen) MSTDN_WIPE=1 ;; --host=*) MSTDN_HOST=${a#--host=}; MSTDN_HOST_SET=1 ;;
        --medien=*) case "${a#*=}" in box|lokal) MSTDN_ARG_MEDIEN=${a#*=} ;; *) die "--medien=box|lokal" ;; esac ;; -*) ;; *) pos+=("$a") ;; esac; done
    local sub=${pos[0]:-status}
    case "$sub" in status|logs|log) ;; *)   # 🗄 während eines Zusatzspeicher-Umzugs keine Container starten/ändern
        if declare -F sp_move_running >/dev/null && sp_move_running; then [ "$sub" = auto ] && return 0; die "Zusatzspeicher-Umzug läuft – „ghostnode mastodon $sub“ bitte danach (Stand: ghostnode speicher status)."; fi ;; esac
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
        forkupdate) mstdn_forkupdate_cmd ;;   # ⬆️ nur vom Root-Agent (Update-Freigabe per Passkey); ohne Pin wie ein normales Fork-Update (nur signiert)
        rollen|roles) mstdn_roles_sync full || exit 1 ;;   # 9.6: Moderator/Admin/Owner aus der Webseite
        sperrliste|blocklist) mstdn_iftas_cmd "${pos[1]:-status}" ;;   # 9.6: IFTAS-Sperrliste
        fetcher|fedifetcher) ff_cmd "${pos[@]:1}" ;;   # 🤖 FediFetcher (Block „gn-fedifetcher“, Modul 59)
        konto|account) mstdn_installed || die "Nicht eingerichtet."; mstdn_account_cmd "${pos[1]:-}" "${pos[2]:-}" "${pos[3]:-}" "${pos[4]:-}" ;;   # 9.6: Hooks für den Bann-Abgleich
        auto) mstdn_auto ;;   # jede Minute über den Agent
        *) die "Aufruf: ghostnode mastodon [status|install|update [--medien=box|lokal]|remove [--daten-loeschen]|logs|admin @name E-MAIL|register offen|antrag|zu|theme [an|aus]|maskottchen [fuchs|geist|aus]|sso [an|aus|status|verknuepfen @konto NAME]|rollen|farben|abzeichen|sperrliste [status|jetzt|an|aus|probelauf]|quelle [status|original|ghostnode]|kofi [NAME|aus|status]|bauen|fetcher [status|an|aus] [@konto]|konto sperren|freigeben …]" ;;
    esac
}
# <<< gn-mastodon
