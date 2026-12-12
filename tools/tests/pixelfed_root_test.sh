#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-pixelfed“ (📸 Pixelfed auf pixel.<domain>) in server/ghostnode-root.sh – nur Mocks: kein apt, kein git-Netz,
# keine MariaDB, kein echtes Pixelfed, kein systemd. Prüft Befehle, Hilfe, Pin + Prüfsumme, Dateien (Pool, nginx, Valkey, Dienste, .env),
# Idempotenz, Update mit Rücknahme, Not-Aus-Wache, Zugangs-Abgleich, Entfernen – und dass kein Geheimnis in argv, Protokollen oder Ausgaben steht.
# Aufruf: bash tools/tests/pixelfed_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); [ -n "${KEEP:-}" ] || trap 'rm -rf "$T"' EXIT; [ -n "${KEEP:-}" ] && echo "T=$T"
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
MOD="$HERE/../../server/module/66-pixelfed.sh"
eval "$(root_func conf_source_ok)"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

# ---- Syntax, Einbindung ins Root-Script, Hilfe
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 66-pixelfed.sh)"
grep -q '^gn_modul_ok 66-pixelfed.sh && \. "\$GN_MOD_DIR/66-pixelfed.sh"   # gn-pixelfed$' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
grep -qE '^    pixelfed\|pixel\) \[ -f "\$CONF" \] \|\| die .*cmd_pixelfed ;;' "$RSRC"; t $(( $? == 0 )) "Befehl „ghostnode pixelfed“ (nur nach ghostnode install)"
grep -qE 'if pxf_installed; then \( pxf_install pflege \)' "$RSRC"; t $(( $? == 0 )) "„ghostnode update“ pflegt Pixelfed (Modus pflege: nie Versionswechsel)"
grep -qE 'case "\$CMD" in pixelfed\|pixel\) continue ;; esac' "$RSRC"; t $(( $? == 0 )) "Optionen von „pixelfed“ werden durchgereicht"
grep -qE 'compgen -W "status install update backup remove logs"' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'pixelfed \[status|install \[--domain=pixel.D\]' <<<"$HELP" && grep -q '📸 Pixelfed (Bilder) auf pixel.<domain>' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt den Befehl"

# ---- feste Werte (vor dem Block) + Block
eval "$(grep -E '^PXF_(VERSION|COMMIT|REPO|COMPOSER_VERSION|COMPOSER_SHA256|PHP)=' "$MOD")"
is "$PXF_VERSION/$PXF_COMMIT" "v0.15.2/b19607f1315b45aead25bc827c5e691a62317894" "fester Stand: Tag v0.15.2 = Commit b19607f…"
[[ "$PXF_COMPOSER_SHA256" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "Composer fest mit SHA-256"
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
PXF_DIR=$T/www/pixelfed; PXF_HOME=$T/lib/pixelfed; PXF_BIN=$T/bin; PXF_STATE=$T/state/pixelfed.json; PXF_SAFETY=$T/state/safety.json; PXF_LOG=$T/pixelfed.log
PXF_UNIT_DIR=$T/systemd; PXF_NGINX_DIR=$T/nginx; PXF_LE_LIVE=$T/le; PXF_CRON=$T/cron.d/ghostnode-pixelfed; PXF_PHP_ETC=$T/php; PXF_PHP_BIN_DIR=$T/usrbin
PXF_KV_RUN=$T/run/kv; PXF_BACKUPS=$T/backups; PXF_BACKUP_BIN=$T/ghostnode-backup; PXF_GHOSTNODE_BIN=/usr/local/bin/ghostnode
printf '#!/bin/sh\n# backup.d\n' > "$T/ghostnode-backup"; chmod 755 "$T/ghostnode-backup"; mkdir -p "$T/state" "$T/cron.d" "$T/usrbin" "$T/web/tools" "$PXF_BACKUPS"
eval "$(root_block pixelfed)"
declare -F pxf_install pxf_wache pxf_sync pxf_remove pxf_status cmd_pixelfed pxf_nginx_text pxf_dotenv_plain >/dev/null; t $(( $? == 0 )) "gn-pixelfed-Block gefunden"
pxf_pins_ok 2>/dev/null; t $(( $? == 0 )) "Pin gültig (Tag, 40-stelliger Commit, offizielles Repository, Composer + SHA-256)"
( PXF_COMMIT=TODO; pxf_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Commit fehlt → abgelehnt"
( PXF_VERSION=dev; pxf_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Zweig statt Tag → abgelehnt"
( PXF_REPO=https://github.com/fremd/pixelfed; pxf_pins_ok 2>/dev/null ); t $(( $? != 0 )) "fremdes Repository → abgelehnt"
( PXF_COMPOSER_SHA256=abc; pxf_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Composer ohne gültige Prüfsumme → abgelehnt"

# ---- Umgebung (Mocks)
OUT=$T/out.log; ARGV=$T/argv.log; LOG=$T/act.log; : > "$OUT"; : > "$ARGV"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; step() { echo "STEP $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
DOMAIN=gn.example; LE_EMAIL=admin@gn.example; NO_TLS=0; FRONT=nginx; HAS_SYSTEMD=1; YES=0; ID=debian; TZ_NAME=Europe/Berlin
APP_USER=ghostnode; WEB_DIR=$T/web; : > "$WEB_DIR/tools/pixelfed-oidc.php"
WANT="web cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
RC=0; rand() { RC=$((RC + 1)); printf 'Zz%02dGeheim%s' "$RC" "$(printf '%040d' "$RC")" | cut -c1-"${1:-32}"; }
php_ver() { echo 8.2; }
install_quiet() { echo "apt $*" >> "$LOG"; local p; for p in "$@"; do : > "$T/pkg-$p"; done; }
APT=" php8.4-fpm:8.4.16 redis-server:5:7.0.15-1 "; apt-cache() { local pk=${2:-} v; v=$(tr ' ' '\n' <<<"$APT" | sed -n "s/^$pk://p"); echo "  Candidate: ${v:-(none)}"; }
dpkg() { [ "${1:-}" = -s ] && [ -e "$T/pkg-$2" ]; }
svc() { echo "svc $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; return 0; }
ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }
useradd() { echo "useradd $*" >> "$LOG"; : > "$T/user-made"; }
id() { case "${1:-}" in -u) [ -e "$T/user-made" ] && echo 990 || return 1 ;; *) command id "$@" ;; esac; }
chown() { :; }
install() { local a=() mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    if [ "${#a[@]}" = 2 ] && [ -f "${a[0]}" ]; then cp "${a[0]}" "${a[1]}"; return; fi
    local m; for m in "${a[@]}"; do mkdir -p "$m"; done; }
nginx() { echo "nginx $*" >> "$LOG"; return 0; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
dns_ok() { return 0; }; public_ip() { echo 203.0.113.7; }
certbot() { echo "certbot $*" >> "$LOG"; return 0; }
gn_path_traverse() { :; }
pel_php_repo() { echo "pel_php_repo $PEL_PHPV" >> "$LOG"; }
run_backup() { echo "run_backup" >> "$LOG"; return 0; }
pf_enabled() { [ "${PF_ON:-0}" = 1 ]; }
mysql() { echo "mysql $*" >> "$LOG"; case " $* " in *" -e "*) [ "${MYSQL_DOWN:-0}" = 1 ] && return 1; return 0 ;; esac; cat >> "$T/mysql.in"; return 0; }
mysqldump() { echo "mysqldump $*" >> "$LOG"; echo "-- dump $*"; }
curl() { local o=""; while [ $# -gt 0 ]; do [ "$1" = -o ] && { o=$2; shift; }; shift; done; [ -n "$o" ] && printf 'composer-phar' > "$o"; return 0; }
printf '#!/bin/sh\necho "[PHP Modules]"; for m in bcmath ctype curl exif gd iconv intl json mbstring openssl redis tokenizer xml zip pdo_mysql; do echo $m; done\n' > "$PXF_PHP_BIN_DIR/php8.4"
chmod 755 "$PXF_PHP_BIN_DIR/php8.4"
PXF_COMPOSER_SHA256=$(printf 'composer-phar' | sha256sum | cut -c1-64)   # nur für die Mocks (der echte Pin ist oben geprüft)
# runuser: argv protokollieren, dann „env -i VAR=… BEFEHL“ nachbilden (git, artisan, composer, php -r, Webseiten-Werkzeug)
TAG_COMMIT=$PXF_COMMIT; PANIK=false; ADMINS=0; FAIL_MIGRATE=0; SUBS='["5","7"]'; SYNC_OUT='GNSYNC={"off":1,"on":0,"mine":[12]}'
runuser() {
    while [ $# -gt 0 ] && [ "$1" != -- ]; do shift; done; shift
    echo "$*" >> "$ARGV"
    ( if [ "${1:-}" = env ]; then shift; [ "${1:-}" = -i ] && shift; while [[ "${1:-}" == *=* ]]; do export "${1?}"; shift; done; fi
      [ "${1:-}" = timeout ] && shift 2
      case "${1:-}" in
        git) shift; local d=""; while [ $# -gt 0 ]; do case "$1" in -C) d=$2; shift 2 ;; -c) shift 2 ;; *) break ;; esac; done
             case "$1 ${2:-}" in
               "init -q") mkdir -p "$d/.git" ;;
               "remote add") echo "$4" > "$d/.git/origin" ;;
               "remote get-url") cat "$d/.git/origin" ;;
               "fetch -q") echo "fetch ${*: -1}" >> "$LOG" ;;
               "rev-parse refs/tags/"*) echo "$TAG_COMMIT" ;;
               "rev-parse HEAD") cat "$d/.git/HEAD_C" 2>/dev/null || return 1 ;;
               "checkout -q") echo "${*: -1}" > "$d/.git/HEAD_C"; echo "checkout ${*: -1}" >> "$LOG"; mkdir -p "$d/public" "$d/storage/framework" "$d/storage/app/public"; : > "$d/artisan" ;;
               *) return 1 ;; esac ;;
        php) shift
             case "${1:-}" in
               artisan) echo "artisan ${*:2}" >> "$LOG"
                   case "${2:-}" in
                     down) : > storage/framework/down ;; up) rm -f storage/framework/down ;;
                     migrate) if [ "$FAIL_MIGRATE" = 1 ]; then return 1; fi ;;
                     passport:keys) : > storage/oauth-private.key ;;
                     key:generate) sed -i 's/^APP_KEY=.*//' .env; echo 'APP_KEY=base64:dGVzdA==' >> .env ;;
                   esac ;;
               */composer) echo "composer ${*:2}" >> "$LOG" ;;
               -r) case "$2" in
                     *GNSET*) echo "GNSET=ok" ;;
                     *GNADMIN*) if [ -e "$T/admin-made" ]; then echo "GNADMIN=1"; else echo "GNADMIN=0"; fi ;;
                     *GNOK*) cat > "$T/admin-stdin"; echo "GNOK=1"; : > "$T/admin-made" ;;
                     *GNSYNC*) env | grep '^GN_' > "$T/sync-env"; echo "$SYNC_OUT" ;;
                   esac ;;
               *pixelfed-oidc.php) case "$2" in
                     ensure) echo "oidc ${*:2}" >> "$LOG"; if [[ " $* " == *" --rotate "* ]]; then echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"gns_GEHEIMOIDC4711","created":true}'
                             else echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"","created":false}'; fi ;;
                     zustand) [ "$PANIK" = kaputt ] && return 1; echo "{\"v\":1,\"panik\":$PANIK,\"wartung\":false}" ;;
                     liste) echo "{\"v\":1,\"ok\":true,\"subs\":$SUBS}" ;;
                     remove) echo '{"removed":true}'; echo "oidc remove" >> "$LOG" ;;
                   esac ;;
             esac ;;
        *) "$@" ;;   # sh -c …, cat … (Dateien als pixelfed)
      esac )
}
sha_of() { sha256sum "$1" | cut -c1-64; }

# ---- Grenze root ↔ pixelfed: root schreibt/ändert nie selbst etwas unter $PXF_DIR (Verweise könnten root umlenken) – nur als pixelfed
! grep -vE '^\s*pxf_as |^pxf_dotenv_(read|write)\(\) ' "$MOD" | grep -nE '(chmod|chown|cp|mv|ln|tee)[^|;]*"\$PXF_DIR/|>>? *"\$PXF_DIR'; t $(( $? == 0 )) "root schreibt nie selbst in den Code-Ordner (.env, Rechte nur als pixelfed)"
grep -q 'install -d -m 0750 -o root -g "\$PXF_USER" "\$PXF_HOME"' "$MOD"; t $(( $? == 0 )) "Zustandsordner gehört root (pixelfed darf dort nichts anlegen)"
# ---- erzeugte Texte
PXF_HOST=pixel.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_PHPV=8.4; PXF_KV_BIN=/usr/bin/valkey-server
pxf_pool_text > "$T/pool"
has "$T/pool" '^\[pixelfed\]$' && has "$T/pool" '^user = pixelfed$' && has "$T/pool" '^listen = /run/php/pixelfed\.sock$' && has "$T/pool" 'upload_max_filesize\] = 50M' && has "$T/pool" 'display_errors\] = off' && has "$T/pool" 'cookie_secure\] = 1'
t $(( $? == 0 )) "Pool: eigener Benutzer + Socket, Upload-Grenze, keine Fehlerausgabe, sichere Cookies"
pxf_kv_conf_text > "$T/kv"
has "$T/kv" '^port 0$' && has "$T/kv" "^unixsocket $PXF_KV_RUN/kv.sock\$" && has "$T/kv" '^unixsocketperm 770$' && has "$T/kv" '^maxmemory-policy noeviction$' && ! has "$T/kv" '^bind'
t $(( $? == 0 )) "Valkey: kein Port, nur Unix-Socket (770), Warteschlange wird nie verdrängt"
pxf_kv_unit_text > "$T/kvu"; has "$T/kvu" '^User=pixelfed$' && has "$T/kvu" '^RestrictAddressFamilies=AF_UNIX$' && has "$T/kvu" "^ExecStart=/usr/bin/valkey-server $PXF_HOME/kv.conf\$"; t $(( $? == 0 )) "Valkey-Dienst: als pixelfed, nur AF_UNIX"
pxf_horizon_unit_text > "$T/hz"; has "$T/hz" '^User=pixelfed$' && has "$T/hz" "artisan horizon\$" && has "$T/hz" '^Requires=ghostnode-pixelfed-kv.service$'; t $(( $? == 0 )) "Horizon als systemd-Dienst (als pixelfed)"
pxf_cron_text > "$T/cron"; has "$T/cron" "^\* \* \* \* \* pixelfed /usr/bin/php8\.4 $PXF_DIR/artisan schedule:run"; t $(( $? == 0 )) "Cron: schedule:run jede Minute als pixelfed"
pxf_nginx_text 0 > "$T/ng0"; has "$T/ng0" 'return 503' && ! has "$T/ng0" 'listen 443' && ! has "$T/ng0" 'fastcgi_pass'; t $(( $? == 0 )) "nginx ohne Zertifikat: nur ACME + 503, kein PHP über http"
pxf_nginx_text 1 > "$T/ng1"
has "$T/ng1" "root $PXF_DIR/public;" && has "$T/ng1" 'client_max_body_size 55m;' && has "$T/ng1" 'fastcgi_pass unix:/run/php/pixelfed\.sock;' && has "$T/ng1" 'if \(\$uri != /index\.php\) \{ return 404; \}' \
    && has "$T/ng1" 'location = /register \{ return 302 /login; \}' && has "$T/ng1" 'Strict-Transport-Security' && has "$T/ng1" 'deny all'
t $(( $? == 0 )) "nginx HTTPS: Web-Root public/, Upload-Grenze > Limit, nur index.php, /register gesperrt, HSTS, Punkt-Dateien gesperrt"
PXF_SSO=1; pxf_dotenv_plain > "$T/env1"; PXF_SSO=0; pxf_dotenv_plain > "$T/env0"
for k in OPEN_REGISTRATION=false PF_ALLOW_APP_REGISTRATION=false PF_LOGIN_WITH_MASTODON_ENABLED=false PF_HIDE_NSFW_ON_PUBLIC_FEEDS=true ACTIVITY_PUB=true AP_REMOTE_FOLLOW=true OAUTH_ENABLED=true \
         MAX_PHOTO_SIZE=51200 "REDIS_HOST=$PXF_KV_RUN/kv.sock" REDIS_SCHEME=null QUEUE_DRIVER=redis APP_URL=https://pixel.gn.example PF_INSTANCE_USE_BEAGLE_API=false INSTANCE_NOTIFY_APP_GATEWAY=false MAIL_MAILER=log; do
    grep -qxF "$k" "$T/env1" || t 0 ".env: $k fehlt"; done
t 1 ".env: Registrierung aus, Mastodon-Anmeldung aus, sensible Medien ausgeblendet, ActivityPub, OAuth, Socket, keine Telefonate nach pixelfed.org"
grep -q '^INSTANCE_DESCRIPTION=.*jugendfrei: keine 18+-Inhalte' "$T/env1"; t $(( $? == 0 )) ".env: Instanz-Beschreibung jugendfrei"
grep -qx 'PF_OIDC_ENABLED=true' "$T/env1" && grep -qx 'PF_OIDC_AUTHORIZE_URL=https://gn.example/oauth/authorize' "$T/env1" && grep -qx 'PF_OIDC_TOKEN_URL=https://gn.example/oauth/token' "$T/env1" \
    && grep -qx 'PF_OIDC_PROFILE_URL=https://gn.example/oauth/userinfo' "$T/env1" && grep -qx 'PF_OIDC_FIELD_ID=sub' "$T/env1" && grep -qx 'PF_OIDC_ENABLED=false' "$T/env0" && ! grep -q '^PF_OIDC_AUTH' "$T/env0"
t $(( $? == 0 )) ".env: PF_OIDC_* (Kennung sub) nur mit eingerichteter Anmeldung"
! grep -qiE 'PASSWORD=[^n]|SECRET|CLIENT_ID' "$T/env1"; t $(( $? == 0 )) "verwaltete .env-Zeilen enthalten keine Geheimnisse (die kommen getrennt)"
PF_ON=1; pxf_dotenv_plain | grep -qx 'MAIL_HOST=127.0.0.1'; t $(( $? == 0 )) "Mail über das vorhandene Postfach (Postfix lokal), wenn eingeschaltet"; PF_ON=0
PXF_UPLOAD_VIDEO_MB=0; is "$(pxf_media_types)/$(pxf_upload_mb)" "image/jpeg,image/png,image/gif,image/webp/15" "--video-mb=0: keine Videos, Grenze = Bild"; PXF_UPLOAD_VIDEO_MB=50
pxf_backup_hook_text > "$T/hook"
has "$T/hook" 'mysqldump --single-transaction .* pixelfed \| gzip' && has "$T/hook" "tar -czf .*pixelfed-daten\.tar\.gz\" -C $PXF_DIR .*--exclude=\./storage/logs .* \.env storage"; t $(( $? == 0 )) "Backup-Hook: Datenbank + storage/ (ohne Protokolle/Zwischenspeicher) + .env"
unset PXF_HOST PXF_UPLOAD_BILD_MB PXF_UPLOAD_VIDEO_MB PXF_PHPV PXF_KV_BIN PXF_SSO

# ---- Erstinstallation (Mocks): Pin geholt, Datenbank, .env, Dienste, Anmeldung
mkdir -p "$PXF_LE_LIVE/pixel.gn.example"; echo cert > "$PXF_LE_LIVE/pixel.gn.example/fullchain.pem"; echo key > "$PXF_LE_LIVE/pixel.gn.example/privkey.pem"
ARGS=(install --domain=Pixel.GN.Example)
( set -e; pxf_install neu ) > "$T/screen1" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
pxf_load
is "$PXF_HOST/$PXF_INSTALLED/$PXF_PHPV/$PXF_SSO" "pixel.gn.example/v0.15.2/8.4/1" "Einstellungen: Adresse (klein), Stand, PHP 8.4 neben der Webseite (8.2), Anmeldung an"
has "$LOG" "^fetch refs/tags/v0\.15\.2:refs/tags/v0\.15\.2\$" && has "$LOG" "^checkout $PXF_COMMIT\$"; t $(( $? == 0 )) "Code: Tag geholt, fester Commit ausgecheckt"
is "$(cat "$PXF_DIR/.git/origin")" "https://github.com/pixelfed/pixelfed" "Quelle: offizielles Repository"
has "$LOG" '^apt php8\.4-fpm php8\.4-cli php8\.4-bcmath .*php8\.4-redis git unzip jpegoptim optipng pngquant ffmpeg$'; t $(( $? == 0 )) "Pakete: PHP-Erweiterungen + jpegoptim/optipng/pngquant/ffmpeg"
has "$LOG" '^apt redis-server$' && ! has "$LOG" '^apt valkey'; t $(( $? == 0 )) "ohne Valkey in den Quellen: Redis 7.0 (BSD) als eigene Instanz"
has "$LOG" '^systemctl disable --now redis-server$'; t $(( $? == 0 )) "Standard-Instanz des Pakets (Port 6379) abgeschaltet"
has "$PXF_CONF" "^PXF_KV_BIN='/usr/bin/redis-server'\$" && has "$PXF_UNIT_DIR/ghostnode-pixelfed-kv.service" '^ExecStart=/usr/bin/redis-server '; t $(( $? == 0 )) "Dienst nutzt den gewählten Server"
has "$PXF_PHP_ETC/8.4/fpm/pool.d/pixelfed.conf" '^\[pixelfed\]$'; t $(( $? == 0 )) "eigener FPM-Pool geschrieben"
grep -q "CREATE DATABASE IF NOT EXISTS \`pixelfed\` CHARACTER SET utf8mb4" "$T/mysql.in" && grep -q "GRANT ALL PRIVILEGES ON \`pixelfed\`.\* TO 'pixelfed'@'localhost'" "$T/mysql.in" && ! grep -q "'%'" "$T/mysql.in"
t $(( $? == 0 )) "Datenbank: utf8mb4, Rechte nur auf die eigene Datenbank, nur localhost"
DBPW=$(pxf_env_get PXF_DB_PASS); OIDCSEC=$(pxf_env_get PXF_OIDC_SECRET)
[[ "$DBPW" =~ ^[A-Za-z0-9]{32,}$ ]] && [ "$OIDCSEC" = gns_GEHEIMOIDC4711 ] && [ "$(pxf_env_get PXF_OIDC_CLIENT_ID)" = gnc_0123456789abcdef01234567 ]; t $(( $? == 0 )) "Geheimnisse in $CONF_DIR/pixelfed.env (DB-Passwort zufällig, OIDC-Zugang)"
is "$(stat -c %a "$PXF_ENV")" "640" "pixelfed.env 0640"
is "$(stat -c %a "$PXF_DIR/.env")" "600" ".env von Pixelfed 0600"
grep -qxF "DB_PASSWORD=$DBPW" "$PXF_DIR/.env" && grep -qxF "PF_OIDC_CLIENT_SECRET=$OIDCSEC" "$PXF_DIR/.env" && grep -qx 'PF_OIDC_CLIENT_ID=gnc_0123456789abcdef01234567' "$PXF_DIR/.env" && grep -q '^APP_KEY=base64:' "$PXF_DIR/.env"
t $(( $? == 0 )) ".env: Datenbank-Zugang, OIDC-Zugang, APP_KEY"
! grep -qiE "PASS|SECRET" "$PXF_CONF"; t $(( $? == 0 )) "pixelfed.conf ohne Geheimnisse"
awk '/^artisan key:generate/{k=NR} /^artisan migrate --force/{m=NR} /^artisan passport:keys/{p=NR} /^artisan instance:actor/{a=NR} /^artisan config:cache/{c=NR} /^composer install --no-dev --optimize-autoloader/{o=NR} END{exit !(o && k && m && p && a && c && o<k && k<m && m<p && p<a && a<c)}' "$LOG"
t $(( $? == 0 )) "Reihenfolge: composer install --no-dev -o → key:generate → migrate --force → passport:keys → instance:actor → Caches"
has "$LOG" "^oidc ensure --url=https://pixel\.gn\.example --rotate\$"; t $(( $? == 0 )) "OIDC-App „pixelfed“ auf der Webseite angelegt (neues Geheimnis nur beim ersten Mal)"
grep -qx "$(printf '%s' "$(cat "$T/admin-stdin")")" <<<"$(sed -n 's/^Passwort: //p' "$PXF_ADMIN_FILE")" && [ "$(stat -c %a "$PXF_ADMIN_FILE")" = 600 ]; t $(( $? == 0 )) "Notfall-Konto: Passwort nur über stdin an PHP, Zugang in 0600-Datei"
for u in ghostnode-pixelfed-horizon.service ghostnode-pixelfed-kv.service ghostnode-pixelfed-wache.timer ghostnode-pixelfed-sync.timer ghostnode-pixelfed-wache.service ghostnode-pixelfed-sync.service; do [ -f "$PXF_UNIT_DIR/$u" ] || t 0 "Einheit $u fehlt"; done
has "$PXF_UNIT_DIR/ghostnode-pixelfed-wache.service" '^ExecStart=/usr/local/bin/ghostnode pixelfed wache auto$' && has "$PXF_UNIT_DIR/ghostnode-pixelfed-wache.timer" '^OnUnitActiveSec=1min$' && has "$PXF_UNIT_DIR/ghostnode-pixelfed-sync.timer" '^OnUnitActiveSec=10min$'
t $(( $? == 0 )) "Timer: Not-Aus-Wache jede Minute, Abgleich alle 10 min (mit „auto“: bei laufender Sperre still übersprungen)"
[ -f "$PXF_CRON" ] && [ -f "$CONF_DIR/backup.d/pixelfed.sh" ] && [ -L "$PXF_NGINX_DIR/sites-enabled/ghostnode-pixelfed.conf" ]; t $(( $? == 0 )) "Cron, Backup-Hook, nginx-Block aktiv"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["installed"] and d["url"]=="https://pixel.gn.example" and d["version"]=="v0.15.2" and d["commit"]==sys.argv[2][:12] and d["sso"] is True and d["panik"] is False and d["upload_mb"]==50' "$PXF_STATE" "$PXF_COMMIT"
t $(( $? == 0 )) "Stand für die Webseite (pixelfed.json)"
SECRETS_RX="$DBPW|$OIDCSEC|$(sed -n 's/^Passwort: //p' "$PXF_ADMIN_FILE")"
! grep -qE "$SECRETS_RX" "$ARGV"; t $(( $? == 0 )) "kein Geheimnis in argv (runuser/env/php)"
! grep -qE "$SECRETS_RX" "$OUT" "$T/screen1" "$PXF_STATE" "$LOG"; t $(( $? == 0 )) "kein Geheimnis in Ausgaben, Stand oder Protokoll"
[ ! -e "$PXF_LOG" ] || ! grep -qE "$SECRETS_RX" "$PXF_LOG"; t $(( $? == 0 )) "kein Geheimnis im Pixelfed-Protokoll des Scripts"

# ---- Idempotenz: zweiter Lauf ändert nichts Wesentliches
cp "$PXF_DIR/.env" "$T/env.before"; : > "$LOG"; : > "$OUT"; ARGS=(install)
( set -e; pxf_install neu ) > "$T/screen2" 2>&1; is "$?" "0" "zweiter install läuft durch"
cmp -s "$PXF_DIR/.env" "$T/env.before"; t $(( $? == 0 )) "Idempotent: .env unverändert (gleiches DB-Passwort, gleicher APP_KEY)"
! has "$LOG" '^checkout ' && ! has "$LOG" '^fetch ' && ! has "$LOG" 'artisan (key:generate|passport:keys|migrate)' && ! has "$LOG" 'config:cache'; t $(( $? == 0 )) "Idempotent: kein Code-Wechsel, keine Schlüssel/Migrationen, keine Zwischenspeicher ohne Änderung"
has "$LOG" '^oidc ensure --url=https://pixel\.gn\.example$' && [ "$(pxf_env_get PXF_OIDC_SECRET)" = "$OIDCSEC" ]; t $(( $? == 0 )) "Idempotent: OIDC-App nur geprüft, Geheimnis bleibt"
! has "$LOG" '^useradd' && ! has "$LOG" '^apt redis-server' && [ "$(pxf_env_get PXF_DB_PASS)" = "$DBPW" ]; t $(( $? == 0 )) "Idempotent: Benutzer, Paket, Datenbank-Passwort bleiben"
[ "$(grep -c 'GNOK' "$ARGV")" = 1 ]; t $(( $? == 0 )) "Idempotent: kein zweites Notfall-Konto"

# ---- neuer Pin: „ghostnode update“ (pflege) wechselt nie, „ghostnode pixelfed update“ schon – mit Sicherungspunkt + Rücknahme
OLD=$PXF_COMMIT; PXF_VERSION=v0.16.0; PXF_COMMIT=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa; TAG_COMMIT=$PXF_COMMIT
: > "$LOG"; : > "$OUT"; ARGS=()
( set -e; pxf_install pflege ) >/dev/null 2>&1; is "$?" "0" "pflege läuft durch"
! has "$LOG" '^checkout ' && has "$OUT" 'WARN Pixelfed: neuer fester Stand v0\.16\.0 wartet .*ghostnode pixelfed update'; t $(( $? == 0 )) "„ghostnode update“: kein Versionswechsel, nur Hinweis"
TAG_COMMIT=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb; : > "$LOG"; : > "$OUT"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "1" "Tag zeigt auf anderen Commit → Update bricht ab"
has "$OUT" 'Tag v0\.16\.0 zeigt nicht auf den fest eingetragenen Commit' && ! has "$LOG" "^checkout $PXF_COMMIT" && has "$LOG" "^checkout $OLD\$" && has "$OUT" 'Rücknahme'; t $(( $? == 0 )) "falscher Tag: nichts Neues ausgecheckt, Rücknahme auf den alten Stand"
TAG_COMMIT=$PXF_COMMIT; FAIL_MIGRATE=1; : > "$LOG"; : > "$OUT"; : > "$T/mysql.in"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "1" "Migration schlägt fehl → Update meldet Fehler"
awk '/^run_backup/{b=NR} /^artisan down/{d=NR} /^mysqldump /{s=NR} /^checkout a+$/{n=NR} /^artisan migrate/{m=NR} END{exit !(b && d && s && n && m && b<d && d<s && s<n && n<m)}' "$LOG"
t $(( $? == 0 )) "Update: Backup → Wartung → Sicherungspunkt (Dump) → neuer Commit → Migration"
has "$LOG" "^checkout $OLD\$" && grep -q 'DROP DATABASE IF EXISTS `pixelfed`' "$T/mysql.in" && grep -q -- '-- dump' "$T/mysql.in" && has "$OUT" 'Rücknahme fertig'; t $(( $? == 0 )) "Rücknahme: alter Commit + Datenbank vom Sicherungspunkt"
pxf_load; is "$PXF_INSTALLED" "v0.15.2" "nach der Rücknahme bleibt der alte Stand eingetragen"
[ ! -f "$PXF_DIR/storage/framework/down" ] && has "$LOG" '^artisan up'; t $(( $? == 0 )) "nach der Rücknahme wieder erreichbar (Wartung aus)"
FAIL_MIGRATE=0; : > "$LOG"; : > "$OUT"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "0" "Update auf den neuen Stand klappt"
pxf_load; is "$PXF_INSTALLED/$(cat "$PXF_DIR/.git/HEAD_C")" "v0.16.0/$PXF_COMMIT" "neuer Stand eingetragen und ausgecheckt"
[ -s "$PXF_HOME/rollback/db.sql.gz" ] && [ "$(cat "$PXF_HOME/rollback/commit")" = "$OLD" ]; t $(( $? == 0 )) "Sicherungspunkt bleibt liegen (Code-Stand + Dump)"
MYSQL_DOWN=0

# ---- Not-Aus-Wache
: > "$LOG"; : > "$OUT"; PANIK=true
pxf_wache auto; [ -f "$PXF_DIR/storage/framework/down" ] && [ "$(cat "$PXF_HOME/panik-down")" = 1 ] && has "$LOG" '^artisan down' && has "$LOG" '^systemctl stop ghostnode-pixelfed-horizon'
t $(( $? == 0 )) "Not-Aus an → Wartung (artisan down) + Horizon angehalten (Föderation pausiert)"
python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["panik"] is True' "$PXF_STATE"; t $(( $? == 0 )) "Stand meldet Not-Aus"
: > "$LOG"; pxf_wache auto; ! has "$LOG" 'artisan'; t $(( $? == 0 )) "Not-Aus bleibt an → nichts doppelt"
: > "$LOG"; ( set -e; pxf_install pflege ) >/dev/null 2>&1; [ -f "$PXF_DIR/storage/framework/down" ] && ! has "$LOG" '^artisan up' && ! has "$LOG" '^systemctl restart ghostnode-pixelfed-horizon'; t $(( $? == 0 )) "während Not-Aus holt auch „ghostnode update“ Pixelfed nicht aus der Wartung"
PANIK=kaputt; : > "$LOG"; rm -f "$PXF_SAFETY"; pxf_wache auto; [ -f "$PXF_HOME/panik-down" ] && ! has "$LOG" 'artisan'; t $(( $? == 0 )) "Not-Aus-Stand unlesbar → nichts ändern (bleibt in Wartung)"
PANIK=false; : > "$LOG"; pxf_wache auto; [ ! -f "$PXF_DIR/storage/framework/down" ] && [ ! -f "$PXF_HOME/panik-down" ] && has "$LOG" '^artisan up' && has "$LOG" '^systemctl restart ghostnode-pixelfed-horizon'
t $(( $? == 0 )) "Not-Aus vorbei → wieder erreichbar, Horizon läuft"
: > "$PXF_DIR/storage/framework/down"; PANIK=true; pxf_wache auto; PANIK=false; : > "$LOG"; pxf_wache auto
[ -f "$PXF_DIR/storage/framework/down" ] && ! has "$LOG" '^artisan up'; t $(( $? == 0 )) "schon vorher in Wartung (z. B. von Hand) → nach dem Not-Aus nicht eingeschaltet"
rm -f "$PXF_DIR/storage/framework/down"
WANT="cron"; echo '{"time": 1, "panik": true, "wartung": false}' > "$PXF_SAFETY"; : > "$LOG"; pxf_wache auto
[ -f "$PXF_HOME/panik-down" ]; t $(( $? == 0 )) "ohne Webseite auf dem Server: Not-Aus aus safety.json des Agents (höchstens 30 min alt)"
touch -d '2 hours ago' "$PXF_SAFETY"; echo '{"time": 1, "panik": false, "wartung": false}' > "$T/s2"; cp "$T/s2" "$PXF_SAFETY"; touch -d '2 hours ago' "$PXF_SAFETY"; : > "$LOG"; pxf_wache auto
[ -f "$PXF_HOME/panik-down" ] && ! has "$LOG" artisan; t $(( $? == 0 )) "veralteter safety.json → nichts ändern"
WANT="web cron"; PANIK=false; pxf_wache auto; rm -f "$PXF_SAFETY"

# ---- Zugangs-Abgleich
: > "$OUT"; pxf_sync
grep -qx 'GN_SUBS=5,7' "$T/sync-env" && grep -qx 'GN_MINE=\[\]' "$T/sync-env" && grep -qx 'GN_MAX=25' "$T/sync-env" && [ "$(cat "$PXF_HOME/sync.json")" = '[12]' ] && [ "$(stat -c %a "$PXF_HOME/sync.json")" = 600 ]
t $(( $? == 0 )) "Abgleich: erlaubte Konten an Pixelfed, selbst deaktivierte gemerkt (0600)"
pxf_sync; grep -qx 'GN_MINE=\[12\]' "$T/sync-env"; t $(( $? == 0 )) "Abgleich: nur selbst deaktivierte Konten werden wieder aktiviert (Liste geht mit)"
SUBS='["5","x"]'; : > "$T/sync-env"; : > "$OUT"; pxf_sync; [ ! -s "$T/sync-env" ] && has "$OUT" 'Antwort der Webseite ungültig'; t $(( $? == 0 )) "ungültige Liste der Webseite → nichts geändert"
SUBS='["5"]'; SYNC_OUT='GNTOO=40'; : > "$OUT"; pxf_sync; has "$OUT" '40 Konten auf einmal zu sperren .* nichts geändert' && [ "$(cat "$PXF_HOME/sync.json")" = '[12]' ]; t $(( $? == 0 )) "zu viele Sperren auf einmal → nichts geändert"
: > "$PXF_HOME/panik-down"; : > "$T/sync-env"; pxf_sync; [ ! -s "$T/sync-env" ]; t $(( $? == 0 )) "während Not-Aus kein Abgleich"; rm -f "$PXF_HOME/panik-down"
grep -q 'GN_SUBS' "$ARGV" && ! grep -qE "$SECRETS_RX" "$ARGV"; t $(( $? == 0 )) "argv weiter ohne Geheimnisse"

# ---- Status, Befehle
ARGS=(status); cmd_pixelfed > "$T/st" 2>&1; grep -q 'https://pixel.gn.example' "$T/st" && grep -q 'Registrierung: aus' "$T/st" && ! grep -qE "$SECRETS_RX" "$T/st"; t $(( $? == 0 )) "status: Adresse, Registrierung aus, keine Geheimnisse"
ARGS=(quatsch); ( cmd_pixelfed ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode pixelfed \[status\|install'; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
: > "$OUT"; ARGS=(install --video-mb=900); ( set -e; pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'DIE --video-mb=0…500'; t $(( $? == 0 )) "ungültige Upload-Grenze abgelehnt"
: > "$OUT"; ARGS=(install --domain=gn.example); ( PXF_CONF=$T/nicht-da.conf; pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'DIE Ungültige Adresse'; t $(( $? == 0 )) "Hauptdomain als Adresse abgelehnt"
: > "$OUT"; ( PXF_CONF=$T/nicht-da2.conf; ARGS=(install); mkdir -p "$T/fremd"; : > "$T/fremd/x"; PXF_DIR=$T/fremd; PXF_HOME=$T/fremdhome; pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'nicht von diesem Script eingerichtet'; t $(( $? == 0 )) "fremder Ordner wird nie überschrieben"

# ---- Entfernen: Daten bleiben, außer ausdrücklich --daten-loeschen
YES=1; : > "$LOG"; : > "$T/mysql.in"; ARGS=(remove); ( set -e; pxf_remove ) >/dev/null 2>&1
[ -d "$PXF_DIR" ] && [ -f "$PXF_ENV" ] && [ ! -f "$PXF_CONF" ] && ! has "$LOG" 'DROP DATABASE' && has "$LOG" '^oidc remove' && [ ! -e "$PXF_NGINX_DIR/sites-enabled/ghostnode-pixelfed.conf" ] && [ ! -e "$CONF_DIR/backup.d/pixelfed.sh" ] && [ ! -e "$PXF_UNIT_DIR/ghostnode-pixelfed-horizon.service" ]
t $(( $? == 0 )) "remove: Dienste/nginx/Hook/OIDC-App weg – Code, Medien, Datenbank, Zugang bleiben"
rm -f "$PXF_CONF".entfernt-*; : > "$LOG"; : > "$OUT"; ARGS=(install); ( set -e; pxf_install neu ) >/dev/null 2>&1; is "$?" "0" "nach remove (Daten behalten) wieder einschalten $(grep DIE "$OUT")"
[ "$(pxf_env_get PXF_DB_PASS)" = "$DBPW" ] && ! has "$LOG" 'artisan (key:generate|passport:keys)' && [ -f "$PXF_CONF" ]; t $(( $? == 0 )) "wieder eingeschaltet: gleicher Datenbank-Zugang, APP_KEY + OAuth-Schlüssel bleiben"
YES=1; ARGS=(remove); ( set -e; pxf_remove ) >/dev/null 2>&1
mv "$PXF_CONF".entfernt-* "$PXF_CONF"; : > "$LOG"; ARGS=(remove --daten-loeschen); ( set -e; PXF_BACKUP_BIN=$T/fehlt; pxf_remove ) >/dev/null 2>&1
[ -d "$PXF_DIR" ] && ! has "$LOG" 'DROP DATABASE'; t $(( $? == 0 )) "--daten-loeschen ohne Backup-Programm → Daten bleiben trotzdem"
mv "$PXF_CONF".entfernt-* "$PXF_CONF"; : > "$LOG"; ( set -e; pxf_remove ) >/dev/null 2>&1
[ ! -d "$PXF_DIR" ] && [ ! -f "$PXF_ENV" ] && has "$LOG" '^run_backup' && has "$LOG" "DROP DATABASE IF EXISTS \`pixelfed\`"; t $(( $? == 0 )) "--daten-loeschen (mit --yes): Backup vorher, dann Datenbank + Ordner gelöscht"
YES=0; mv "$PXF_CONF".entfernt-* "$PXF_CONF" 2>/dev/null; ( set -e; pxf_remove < /dev/null ) >/dev/null 2>&1; [ -f "$PXF_CONF" ]; t $(( $? == 0 )) "remove ohne --yes und ohne Terminal → abgebrochen"

echo "pixelfed_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" -eq 0 ]
