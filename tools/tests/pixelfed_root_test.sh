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
grep -qE 'if pxf_installed; then \( pxf_install "\$\{UPD_STAND:-pflege\}" \)' "$RSRC"; t $(( $? == 0 )) "„ghostnode update“ pflegt Pixelfed (Modus pflege: nie Versionswechsel)"
grep -qE 'case "\$CMD" in pixelfed\|pixel\) continue ;; esac' "$RSRC"; t $(( $? == 0 )) "Optionen von „pixelfed“ werden durchgereicht"
grep -qE 'compgen -W "status install update passwort backup remove logs"' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'pixelfed \[status|install|update \[--domain=pixel.D\]' <<<"$HELP" && grep -q '📸 Pixelfed (Bilder) auf pixel.<domain>' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt den Befehl"

# ---- feste Werte (vor dem Block) + Block
eval "$(grep -E '^PXF_(VERSION|COMMIT|REPO|COMPOSER_VERSION|COMPOSER_SHA256|PHP|PHP_MIN|PHP_MIN_AB)=' "$MOD")"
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
nginx() { echo "nginx $*" >> "$LOG"; [ "${NGINX_FAIL:-0}" = 1 ] && { echo "nginx: [emerg] Testfehler" >&2; return 1; }; return 0; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
dns_ok() { return 0; }; public_ip() { echo 203.0.113.7; }
certbot() { echo "certbot $*" >> "$LOG"; return 0; }
gn_path_traverse() { :; }
setsid() { [ "${1:-}" = -w ] && shift; "$@"; }   # eigene Sitzung – im Test nur durchreichen (runuser ist eine Attrappe)
PXF_LOCK=$T/pixelfed.lock
pel_php_repo() { echo "pel_php_repo $PEL_PHPV" >> "$LOG"; }
run_backup() { echo "run_backup" >> "$LOG"; return 0; }
pf_enabled() { [ "${PF_ON:-0}" = 1 ]; }
mysql() { echo "mysql $*" >> "$LOG"; case " $* " in *" -e "*) [ "${MYSQL_DOWN:-0}" = 1 ] && return 1; return 0 ;; esac; local in; in=$(cat); printf '%s\n' "$in" >> "$T/mysql.in"; [ "${MYSQL_RESTORE_FAIL:-0}" = 1 ] && [[ "$in" == *"-- dump"* ]] && return 1; return 0; }
mysqldump() { echo "mysqldump $*" >> "$LOG"; [ "${MYSQLDUMP_FAIL:-0}" = 1 ] && return 1; echo "-- dump $*"; }
age() { local o="" r=""; while [ $# -gt 0 ]; do case "$1" in -R) r=$2; shift 2 ;; -o) o=$2; shift 2 ;; *) shift ;; esac; done; echo "age -R $r" >> "$LOG"; { echo "AGE-VERSCHLUESSELT"; cat; } > "$o"; }
BACKUP_RECIPIENTS=$T/etc/backup-recipients.txt; BACKUP_CONF=$T/etc/backup.conf; echo "BACKUP_KEEP_DAYS='14'" > "$BACKUP_CONF"
curl() { local o=""; while [ $# -gt 0 ]; do [ "$1" = -o ] && { o=$2; shift; }; shift; done; [ -n "$o" ] && printf 'composer-phar' > "$o"; return 0; }
printf '#!/bin/sh\n[ "$1" = -r ] && { cat '"$T"'/phpver 2>/dev/null || echo 8.5.12; exit 0; }\necho "[PHP Modules]"; for m in bcmath ctype curl exif gd iconv intl json mbstring openssl redis tokenizer xml zip pdo_mysql; do echo $m; done\n' > "$PXF_PHP_BIN_DIR/php8.4"
chmod 755 "$PXF_PHP_BIN_DIR/php8.4"
PXF_COMPOSER_SHA256=$(printf 'composer-phar' | sha256sum | cut -c1-64)   # nur für die Mocks (der echte Pin ist oben geprüft)
# runuser: argv protokollieren, dann „env -i VAR=… BEFEHL“ nachbilden (git, artisan, composer, php -r, Webseiten-Werkzeug)
exec 200>"$T/globale.sperre"   # wie das Root-Script: fd 200 = /run/ghostnode.lock
TAG_COMMIT=$PXF_COMMIT; PANIK=false; ADMINS=0; FAIL_MIGRATE=0; SUBS='["5","7"]'; GESPERRT='["9"]'; SYNC_OUT='GNSYNC={"off":2,"hard":1,"on":0,"ueber":0,"mine":[12,13]}'; IFTAS_OUT='GNIF={"managed":["boese.example"],"neu":1}'
runuser() {
    while [ $# -gt 0 ] && [ "$1" != -- ]; do shift; done; shift
    echo "$*" >> "$ARGV"
    [ -e "/proc/$BASHPID/fd/200" ] && echo "fd200 $*" >> "$T/fd200.log"   # H1: Kindprozesse dürfen die globale Sperre nie erben
    [ -e "/proc/$BASHPID/fd/9" ] && echo "fd9 $*" >> "$T/fd200.log"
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
                     key:generate) grep -q '^APP_KEY=' .env && sed -i 's/^APP_KEY=.*/APP_KEY=base64:ZnJlbWQ=/' .env ;;   # wie Laravel: ohne APP_KEY-Zeile passiert nichts
                   esac ;;
               */composer) echo "composer ${*:2}" >> "$LOG" ;;
               -r) case "$2" in
                     *GNSET*) echo "GNSET=ok" ;;
                     *GNCSS*) cat > "$T/css-stdin"; echo "GNCSS=ok" ;;
                     *GNADMIN*) if [ -e "$T/admin-made" ]; then echo "GNADMIN=1"; else echo "GNADMIN=0"; fi ;;
                     *GNOK*) cat > "$T/admin-stdin"; echo "GNOK=1"; : > "$T/admin-made" ;;
                     *GNPW*) cat > "$T/pw-stdin"; env | grep '^GN_' > "$T/pw-env"; echo "$PW_OUT" ;;
                     *'"admins" =>'*) env | grep '^GN_' > "$T/adm-env"; echo "$ADM_OUT" ;;   # RootAdmin → Admin (vor dem Zugangs-Abgleich prüfen)
                     *GNSYNC*) env | grep '^GN_' > "$T/sync-env"; echo "$SYNC_OUT" ;;
                     *GNIF*) cat > "$T/iftas.in"; echo "$IFTAS_OUT" ;;
                   esac ;;
               *sso-admin.php) echo "sso-admin.php ${*:2}" >> "$ARGV"; case "$2" in subs) cat >/dev/null; echo "$SSO_SUBS" ;; log) cat > "$T/ssolog"; echo '{"logged":1}' ;; esac ;;
               *pixelfed-oidc.php) case "$2" in
                     ensure) echo "oidc ${*:2}" >> "$LOG"; if [[ " $* " == *" --rotate "* ]]; then echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"gns_0123456789abcdef0123456789abcdef0123456789abcdef","created":true}'
                             else echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"","created":false}'; fi ;;
                     zustand) [ "$PANIK" = kaputt ] && return 1; echo "{\"v\":1,\"panik\":$PANIK,\"wartung\":false}" ;;
                     liste) echo "{\"v\":1,\"ok\":true,\"subs\":$SUBS,\"gesperrt\":$GESPERRT}" ;;
                     remove) echo '{"removed":true}'; echo "oidc remove" >> "$LOG" ;;
                   esac ;;
             esac ;;
        test) if [ -n "${SIM_BIN_PARENT:-}" ] && [ -d "$SIM_BIN_PARENT" ] && [ $(( 0$(stat -c %a "$SIM_BIN_PARENT") & 1 )) = 0 ]; then return 1; fi; "$@" ;;   # Weg gesperrt, solange der Elternordner kein o+x hat
        *) "$@" ;;   # sh -c …, cat … (Dateien als pixelfed)
      esac )
}
# ---- /opt/ghostnode 0750 (echter Server): pxf_bin_access macht den Weg für den Dienst-Benutzer frei, sonst klarer Abbruch
( PXF_BIN=$T/optgn/pixelfed-bin; mkdir -p "$PXF_BIN"; : > "$PXF_BIN/php"; : > "$PXF_BIN/composer"; chmod 755 "$PXF_BIN/php" "$PXF_BIN/composer"
  chmod 0750 "$T/optgn"; SIM_BIN_PARENT=$T/optgn
  pxf_bin_ok; r0=$?; : > "$OUT"; pxf_bin_access; r1=$?; cp "$OUT" "$T/binacc.out"; m=$(stat -c %a "$T/optgn")
  [ "$r0" = 1 ] && [ "$r1" = 0 ] && [ "$m" = 755 ] && grep -q "durchgängig" "$T/binacc.out"; echo $? > "$T/binacc.rc"
  chmod 0750 "$T/optgn"; chmod() { [ "${1:-}" = 0755 ] && return 0; command chmod "$@"; }; : > "$OUT"; pxf_bin_access; echo $? > "$T/binacc2.rc"; grep -q "nicht lesen" "$OUT"; echo $? > "$T/binacc2.msg" )
is "$(cat "$T/binacc.rc")" 0 "PXF_BIN unlesbar (Elternordner 0750) → auf 0755 gesetzt, ok-Meldung"
[ "$(cat "$T/binacc2.rc")" = 1 ] && [ "$(cat "$T/binacc2.msg")" = 0 ]; t $(( $? == 0 )) "Weg bleibt gesperrt → klare Fehlermeldung statt composer-Absturz"
# ---- short_description: Texte der Besitzerin (Admin-Oberfläche) bleiben – gesetzt wird nur, wenn leer oder noch der alte Standardtext; Sicherheitswerte immer
cat > "$T/cfgstub.php" <<'PHP'
<?php
namespace App\Services { class ConfigCacheService { static $d = []; static function get($k) { return self::$d[$k] ?? null; } static function put($k, $v) { self::$d[$k] = $v; return $v; } } }
namespace { $code = file_get_contents($argv[1]); eval($code); echo "\n"; foreach (\App\Services\ConfigCacheService::$d as $k => $v) echo $k, "=", is_bool($v) ? ($v ? "true" : "false") : $v, "\n"; }
PHP
desc_run() {   # desc_run MODUL VORHER → gesetzte Werte (VORHER = bisheriger Wert von app.short_description, leer = keiner); nur die Logik – Texte werden unten geprüft
    local mod=$1 pre=$2
    sed -n '/\$s = App\\Services\\ConfigCacheService::class;/,/GNSET=ok/p' "$mod" | sed -e '1s/^[[:space:]]*pxf_php_boot .//' -e 's/GNSET=ok";.*$/GNSET=ok";/' > "$T/setcode.php"
    GN_PRE="$pre" GN_DESC="NEUER STANDARD" GN_DESC_OLD="$(printf '%s\n' 'alter Standard' 'Pixelfed - Photo sharing for everyone')" GN_RULES=r GN_TYPES=image/png GN_MAX=1 GN_FED=0 php -r 'namespace App\Services { class ConfigCacheService { static function get($k) { return $k === "app.short_description" && getenv("GN_PRE") !== "" ? getenv("GN_PRE") : null; } static function put($k, $v) { echo $k, "=", is_bool($v) ? ($v ? "true" : "false") : $v, "\n"; return $v; } } } namespace { eval(file_get_contents($argv[1])); }' "$T/setcode.php" 2>&1
}
for M in 66-pixelfed.sh 68-darkroom.sh; do
    MP="$HERE/../../server/module/$M"
    o1=$(desc_run "$MP" "GhostPictures – meine eigene Beschreibung"); o2=$(desc_run "$MP" ""); o3=$(desc_run "$MP" "alter Standard")
    ! grep -q '^app.short_description=' <<<"$o1" && grep -q '^pixelfed.open_registration=false' <<<"$o1" && grep -q '^instance.curated_registration.enabled=false' <<<"$o1" && grep -q '^pixelfed.media_types=image/png' <<<"$o1" && grep -q '^app.rules=r' <<<"$o1"
    t $(( $? == 0 )) "$M: eigene short_description bleibt, Sicherheitswerte (Registrierung, Regeln, Medien) werden trotzdem gesetzt"
    grep -q '^app.short_description=NEUER STANDARD' <<<"$o2" && grep -q '^app.short_description=NEUER STANDARD' <<<"$o3" && grep -q 'GN_DESC_OLD=' "$MP"; t $(( $? == 0 )) "$M: leere/alte Standard-short_description wird auf den Standardtext gesetzt"
    ! grep -qE '^app\.(name|description)=' <<<"$o1$o2$o3"; t $(( $? == 0 )) "$M: app.name und lange Beschreibung werden nie angefasst"
done
sha_of() { sha256sum "$1" | cut -c1-64; }

# ---- Grenze root ↔ pixelfed: root schreibt/ändert nie selbst etwas unter $PXF_DIR (Verweise könnten root umlenken) – nur als pixelfed
! grep -vE '^\s*pxf_as |^pxf_dotenv_(read|write)\(\) ' "$MOD" | grep -nE '(chmod|chown|cp|mv|ln|tee)[^|;]*"\$PXF_DIR/|>>? *"\$PXF_DIR'; t $(( $? == 0 )) "root schreibt nie selbst in den Code-Ordner (.env, Rechte nur als pixelfed)"
grep -q 'install -d -m 0750 -o root -g "\$PXF_USER" "\$PXF_HOME"' "$MOD"; t $(( $? == 0 )) "Zustandsordner gehört root (pixelfed darf dort nichts anlegen)"
# ---- erzeugte Texte
PXF_HOST=pixel.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_PHPV=8.4; PXF_KV_BIN=/usr/bin/valkey-server
pxf_pool_text > "$T/pool"
has "$T/pool" '^\[pixelfed\]$' && has "$T/pool" '^user = pixelfed$' && has "$T/pool" '^listen = /run/php/pixelfed\.sock$' && has "$T/pool" 'upload_max_filesize\] = 50M' && has "$T/pool" 'display_errors\] = off' && has "$T/pool" 'cookie_secure\] = 1'
t $(( $? == 0 )) "Pool: eigener Benutzer + Socket, Upload-Grenze, keine Fehlerausgabe, sichere Cookies"
has "$T/pool" "^php_admin_value\[open_basedir\] = $PXF_DIR:$PXF_HOME/tmp:" && has "$T/pool" '^php_admin_value\[disable_functions\] = exec,passthru,shell_exec,system,popen,pcntl_exec,dl' && ! grep -q 'proc_open' "$T/pool" && has "$T/pool" "sys_temp_dir\] = $PXF_HOME/tmp"
t $(( $? == 0 )) "Pool: open_basedir (Code + eigenes tmp), gefährliche Funktionen aus – proc_open bleibt (ffmpeg/jpegoptim über Symfony Process)"
pxf_kv_conf_text > "$T/kv"
has "$T/kv" '^port 0$' && has "$T/kv" "^unixsocket $PXF_KV_RUN/kv.sock\$" && has "$T/kv" '^unixsocketperm 770$' && has "$T/kv" '^maxmemory-policy noeviction$' && ! has "$T/kv" '^bind'
t $(( $? == 0 )) "Valkey: kein Port, nur Unix-Socket (770), Warteschlange wird nie verdrängt"
pxf_kv_unit_text > "$T/kvu"; has "$T/kvu" '^User=pixelfed$' && has "$T/kvu" '^RestrictAddressFamilies=AF_UNIX$' && has "$T/kvu" "^ExecStart=/usr/bin/valkey-server $PXF_HOME/kv.conf\$"; t $(( $? == 0 )) "Valkey-Dienst: als pixelfed, nur AF_UNIX"
pxf_horizon_unit_text > "$T/hz"; has "$T/hz" '^User=pixelfed$' && has "$T/hz" "artisan horizon\$" && has "$T/hz" '^Requires=ghostnode-pixelfed-kv.service$'; t $(( $? == 0 )) "Horizon als systemd-Dienst (als pixelfed)"
pxf_cron_text > "$T/cron"; has "$T/cron" "^\* \* \* \* \* pixelfed /usr/bin/php8\.4 $PXF_DIR/artisan schedule:run"; t $(( $? == 0 )) "Cron: schedule:run jede Minute als pixelfed"
pxf_nginx_text 0 > "$T/ng0"; has "$T/ng0" 'return 503' && ! has "$T/ng0" 'listen 443' && ! has "$T/ng0" 'fastcgi_pass'; t $(( $? == 0 )) "nginx ohne Zertifikat: nur ACME + 503, kein PHP über http"
pxf_nginx_text 1 > "$T/ng1"
has "$T/ng1" "root $PXF_DIR/public;" && has "$T/ng1" 'client_max_body_size 55m;' && has "$T/ng1" 'fastcgi_pass unix:/run/php/pixelfed\.sock;' && has "$T/ng1" 'if \(\$uri != /index\.php\) \{ return 404; \}' \
    && has "$T/ng1" 'location = /register \{ return 302 /login; \}' && has "$T/ng1" 'location \^~ /password/ \{ return 404; \}' && has "$T/ng1" 'Strict-Transport-Security' && has "$T/ng1" 'deny all'
t $(( $? == 0 )) "nginx HTTPS: Web-Root public/, Upload-Grenze > Limit, nur index.php, /register gesperrt, HSTS, Punkt-Dateien gesperrt"
PXF_SSO=1; pxf_dotenv_plain > "$T/env1"; PXF_SSO=0; pxf_dotenv_plain > "$T/env0"; PXF_FED=1; pxf_dotenv_plain > "$T/envfed"; unset PXF_FED
grep -qx 'ACTIVITY_PUB=false' "$T/env1" && grep -qx 'AP_INBOX=false' "$T/env1" && grep -qx 'ACTIVITY_PUB=true' "$T/envfed" && grep -qx 'AP_REMOTE_FOLLOW=true' "$T/envfed"; t $(( $? == 0 )) "Föderation: Standard AUS, nur mit PXF_FED=1 an"
( unset PXF_FED; pxf_load; [ "$PXF_FED" = 1 ] ); t $(( $? == 0 )) "pxf_load: GhostPictures ohne gespeicherte Wahl = Föderation an (Besitzerin 2026-12-13)"
( PXF_FED=0; pxf_load; [ "$PXF_FED" = 0 ] ); t $(( $? == 0 )) "pxf_load: gespeichert aus (--foederation=aus) bleibt aus"
( PXF_ID=darkroom; unset PXF_FED; pxf_load; [ "$PXF_FED" = 0 ] ); t $(( $? == 0 )) "pxf_load: Instanz „darkroom“ ohne Angabe = aus (nie an)"
# Härtung: LOG_LEVEL, neutrale 404-Seite (config/instance.php v0.15.2: PAGE_404_HEADER/BODY, kein „Pixelfed“)
grep -qx 'LOG_LEVEL=warning' "$T/env1" && grep -qx 'LOG_CHANNEL=daily' "$T/env1"; t $(( $? == 0 )) ".env: LOG_LEVEL=warning (LOG_CHANNEL bleibt)"
grep -qx 'PAGE_404_HEADER="Seite nicht gefunden"' "$T/env1" && grep -q '^PAGE_404_BODY="[^"]*"$' "$T/env1" && ! grep '^PAGE_404_' "$T/env1" | grep -qi pixelfed; t $(( $? == 0 )) ".env: 404-Seite deutsch und ohne „Pixelfed“"
for k in OPEN_REGISTRATION=false PF_ALLOW_APP_REGISTRATION=false PF_LOGIN_WITH_MASTODON_ENABLED=false PF_HIDE_NSFW_ON_PUBLIC_FEEDS=true OAUTH_ENABLED=true \
         MAX_PHOTO_SIZE=51200 "REDIS_HOST=$PXF_KV_RUN/kv.sock" REDIS_SCHEME=null QUEUE_DRIVER=redis APP_URL=https://pixel.gn.example PF_INSTANCE_USE_BEAGLE_API=false INSTANCE_NOTIFY_APP_GATEWAY=false MAIL_MAILER=log; do
    grep -qxF "$k" "$T/env1" || t 0 ".env: $k fehlt"; done
t 1 ".env: Registrierung aus, Mastodon-Anmeldung aus, sensible Medien ausgeblendet, OAuth, Socket, keine Telefonate nach pixelfed.org"
grep -q '^INSTANCE_DESCRIPTION=.*jugendfrei: keine 18+-Inhalte' "$T/env1"; t $(( $? == 0 )) ".env: Instanz-Beschreibung jugendfrei"
grep -qx 'PF_OIDC_ENABLED=true' "$T/env1" && grep -qx 'PF_OIDC_AUTHORIZE_URL=https://gn.example/oauth/authorize' "$T/env1" && grep -qx 'PF_OIDC_TOKEN_URL=https://gn.example/oauth/token' "$T/env1" \
    && grep -qx 'PF_OIDC_PROFILE_URL=https://gn.example/oauth/userinfo' "$T/env1" && grep -qx 'PF_OIDC_FIELD_ID=sub' "$T/env1" && grep -qx 'PF_OIDC_ENABLED=false' "$T/env0" && ! grep -q '^PF_OIDC_AUTH' "$T/env0"
t $(( $? == 0 )) ".env: PF_OIDC_* (Kennung sub) nur mit eingerichteter Anmeldung"
! grep -qiE 'PASSWORD=[^n]|SECRET|CLIENT_ID' "$T/env1"; t $(( $? == 0 )) "verwaltete .env-Zeilen enthalten keine Geheimnisse (die kommen getrennt)"
PF_ON=1; pxf_dotenv_plain > "$T/dbgmail"; grep -qx "MAIL_HOST=127.0.0.1" "$T/dbgmail"; t $(( $? == 0 )) "Mail über das vorhandene Postfach (Postfix lokal), wenn eingeschaltet"; PF_ON=0
# ---- Medien für nginx lesbar (echter Server: neue Uploads „No Preview Available“ – Flysystem schreibt „private“ = 0640/0750)
pxf_horizon_unit_text | grep -qx 'UMask=0022'; t $(( $? == 0 )) "Horizon schreibt mit UMask=0022"
MH=$T/mh; mkdir -p "$MH/storage/app/public/m/_v2/neu" "$T/geheim"; echo x > "$MH/storage/app/public/m/_v2/neu/bild.jpg"; echo y > "$MH/storage/app/public/m/_v2/neu/bild_thumb.jpg"
chmod 0750 "$MH/storage/app/public/m/_v2/neu"; chmod 0640 "$MH/storage/app/public/m/_v2/neu/bild.jpg" "$MH/storage/app/public/m/_v2/neu/bild_thumb.jpg"
echo s > "$T/geheim/privat.txt"; chmod 0600 "$T/geheim/privat.txt"; ln -s "$T/geheim/privat.txt" "$MH/storage/app/public/m/verweis.txt"; ln -s "$T/geheim" "$MH/storage/app/public/m/verweisordner"
n=$( PXF_DIR=$MH; pxf_media_heal )
[ "$n" = 3 ] && [ "$(stat -c %a "$MH/storage/app/public/m/_v2/neu")" = 755 ] && [ "$(stat -c %a "$MH/storage/app/public/m/_v2/neu/bild_thumb.jpg")" = 644 ] && [ "$(stat -c %a "$T/geheim/privat.txt")" = 600 ] && [ "$(stat -c %a "$T/geheim")" = 700 -o "$(stat -c %a "$T/geheim")" = 755 ]
t $(( $? == 0 )) "Selbstheilung: neue Ordner/Dateien (auch _thumb) o+r/o+x, Verweise nach außen unberührt (gefunden: $n)"
chmod 0700 "$T/geheim"; ( PXF_DIR=$MH; pxf_media_heal ) >/dev/null; [ "$(stat -c %a "$T/geheim")" = 700 ]; t $(( $? == 0 )) "Selbstheilung folgt keinem Ordner-Verweis"
is "$( PXF_DIR=$MH; pxf_media_heal )" 0 "Selbstheilung idempotent (zweiter Lauf: nichts zu tun)"
is "$( PXF_DIR=$MH; pxf_as() { [ "$1" = stat ] && { echo fuseblk; return 0; }; "$@"; }; pxf_media_heal )" 0 "auf FUSE (eingehängte Storage-Box) nichts anfassen"
setfacl() { echo "setfacl $*" >> "$LOG"; }; : > "$LOG"; ( PXF_DIR=$MH; pxf_media_acl ); grep -qx "setfacl -R -P -m u:www-data:rX -m d:u:www-data:rX $MH/storage/app/public" "$LOG"
t $(( $? == 0 )) "Standard-ACL für nginx (www-data r-x, vererbt) auf storage/app/public – ohne Verweisen zu folgen"
grep -q 'fd9 setfacl\|fd200 setfacl' "$T/fd200.log" 2>/dev/null; t $(( $? != 0 )) "ACL als pixelfed gesetzt (über runuser, ohne Sperren)"; unset -f setfacl
grep -q 'pxf_media_acl;$' <<<"$(declare -f pxf_perms)" && grep -q 'healed=$(pxf_media_heal);' <<<"$(declare -f pxf_sync)" && grep -q ' acl |' <<<"$(declare -f pxf_php_setup)"; t $(( $? == 0 )) "ACL bei install/update, Selbstheilung im 10-min-Abgleich, Paket acl"
if command -v setfacl >/dev/null && [ "$(command id -u)" = 0 ] && command id -u nobody >/dev/null 2>&1; then   # echte ACL: 0640/0750 (Flysystem „private“) bleibt für den nginx-Benutzer lesbar
    AD=/tmp/gn-acl-$$; mkdir -p "$AD/pub"; chmod 711 "$AD"
    if command setfacl -R -P -m u:nobody:rX -m d:u:nobody:rX "$AD/pub" 2>/dev/null; then
        mkdir "$AD/pub/neu"; chmod 0750 "$AD/pub/neu"; echo z > "$AD/pub/neu/f.jpg"; chmod 0640 "$AD/pub/neu/f.jpg"
        command runuser -u nobody -- cat "$AD/pub/neu/f.jpg" >/dev/null 2>&1; t $(( $? == 0 )) "echte ACL: Datei 0640 in neuem Ordner 0750 bleibt für nginx lesbar"
    fi
    rm -rf "$AD"
fi
# ---- eigene Registrierung (--registrierung=aus|pruefung|offen) – nur mit Mailversand nach außen (Mailcow oder Postfach mit Weg nach außen)
mcow_live() { [ "${MC_ON:-0}" = 1 ]; }; MC_PW=NoReplyGeheim0123456789abcdefghijklmnopqrstuvwx
mcow_env_get() { [ "$1" = MCOW_NOREPLY_PASS ] && echo "$MC_PW"; return 0; }; mcow_load() { MCOW_HOST=mail.gn.example; MCOW_DOMAIN=gn.example; }
pf_relay_ok() { [ "${RELAY:-0}" = 1 ]; }
( unset PXF_REG; pxf_load; [ "$PXF_REG" = aus ] ) && ( PXF_REG=quatsch; pxf_load; [ "$PXF_REG" = aus ] ); t $(( $? == 0 )) "Registrierung: Standard aus, ungültiger Wert → aus"
( PXF_REG=pruefung; [ "$(pxf_reg)" = aus ] ) && ( PXF_REG=offen; PF_ON=1; [ "$(pxf_reg)" = aus ] ); t $(( $? == 0 )) "ohne Mailweg nach außen (auch Postfach ohne SMTP-Konto) wirkt pruefung/offen als aus"
( PXF_REG=pruefung; MC_ON=1; [ "$(pxf_reg)" = pruefung ] ) && ( PXF_REG=offen; PF_ON=1; RELAY=1; [ "$(pxf_reg)" = offen ] && [ "$(pxf_mail_avail)" = postfach ] ); t $(( $? == 0 )) "mit Mailcow bzw. Postfach + SMTP-Konto wirkt die Einstellung"
: > "$OUT"; ( PXF_ARG_REG=pruefung; pxf_reg_arg ) >/dev/null 2>&1; rc=$?; [ "$rc" != 0 ] && has "$OUT" 'DIE .*--registrierung=pruefung braucht Mailversand'; t $(( $? == 0 )) "--registrierung=pruefung ohne Mail → klar abgelehnt"
( PXF_ARG_REG=offen; MC_ON=1; PXF_REG=aus; pxf_reg_arg; [ "$PXF_REG" = offen ] ) && ( PXF_ARG_REG=aus; PXF_REG=offen; pxf_reg_arg; [ "$PXF_REG" = aus ] ); t $(( $? == 0 )) "--registrierung=offen (mit Mail) / aus (immer) wird übernommen"
grep -q 'PXF_CONF_VARS=(.* PXF_REG)' "$MOD"; t $(( $? == 0 )) "Registrierung wird in pixelfed.conf gespeichert (wie --foederation)"
( PXF_REG=pruefung; MC_ON=1; pxf_dotenv_plain ) > "$T/envreg"
for k in OPEN_REGISTRATION=false INSTANCE_CUR_REG=true ENFORCE_EMAIL_VERIFICATION=true INSTANCE_CUR_REG_NOTIFY_ADMIN_ON_VERIFY=false PF_ALLOW_APP_REGISTRATION=false MAIL_MAILER=smtp \
         MAIL_HOST=mail.gn.example MAIL_PORT=587 MAIL_SCHEME=smtp MAIL_AUTO_TLS=true MAIL_USERNAME=no-reply@gn.example MAIL_FROM_ADDRESS=no-reply@gn.example; do
    grep -qxF "$k" "$T/envreg" || t 0 ".env (pruefung): $k fehlt"; done
! grep -q "$MC_PW\|^MAIL_PASSWORD" "$T/envreg" && [ "$(cut -d= -f1 "$T/envreg" | sort | uniq -d | wc -l)" = 0 ]; t $(( $? == 0 )) ".env (pruefung): Antrag an, Bestätigung Pflicht, Mailcow-Submission – Passwort nicht in den verwalteten Zeilen, jeder Schlüssel einmal"
( PXF_REG=offen; MC_ON=1; pxf_dotenv_plain ) > "$T/envoff"; grep -qx 'OPEN_REGISTRATION=true' "$T/envoff" && grep -qx 'INSTANCE_CUR_REG=false' "$T/envoff"; t $(( $? == 0 )) ".env (offen): offene Registrierung, kein Antrag"
( PXF_REG=pruefung; PF_ON=1; RELAY=1; pxf_dotenv_plain ) > "$T/envpf"; grep -qx 'MAIL_HOST=127.0.0.1' "$T/envpf" && grep -qx 'MAIL_FROM_ADDRESS=noreply@gn.example' "$T/envpf"; t $(( $? == 0 )) ".env (Postfach): lokales Postfix, Absender noreply@<domain>"
grep -qx 'MAIL_PASSWORD=null' "$T/env1" && grep -qx 'INSTANCE_CUR_REG=false' "$T/env1" && grep -qx 'OPEN_REGISTRATION=false' "$T/env1"; t $(( $? == 0 )) ".env (aus): keine Registrierung, kein Mail-Zugang bleibt stehen"
( PXF_REG=pruefung; MC_ON=1; PXF_SSO=0; PXF_DIR=$T/regdir; mkdir -p "$PXF_DIR"; : > "$ARGV"; pxf_dotenv; grep -qx "MAIL_PASSWORD=$MC_PW" "$PXF_DIR/.env" && [ "$(stat -c %a "$PXF_DIR/.env")" = 600 ] && ! grep -q "$MC_PW" "$ARGV" "$OUT" "$LOG" )
t $(( $? == 0 )) "Mailcow-Passwort nur in der .env (0600), nie in argv/Ausgabe/Protokoll"
( PXF_REG=pruefung; MC_ON=1; PXF_HOST=pixel.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; pxf_nginx_text 1 ) > "$T/ngreg"
! has "$T/ngreg" 'location = /register' && ! has "$T/ngreg" 'location \^~ /password/' && has "$T/ngreg" 'location \^~ /i/app-email-verify \{ return 404; \}'; t $(( $? == 0 )) "nginx (pruefung): /register + Passwort-Zurücksetzen an Pixelfed, App-Registrierung bleibt zu"
r=$( PXF_REG=pruefung; MC_ON=1; pxf_rules_reg "$PXF_RULES" ); python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); assert "von der Moderation geprüft" in l[-1] and len(l)==5' "$r"; t $(( $? == 0 )) "Regeln (pruefung): „Registrierung wird von der Moderation geprüft“"
[ "$( PXF_REG=pruefung; pxf_rules_reg "$PXF_RULES" )" = "$PXF_RULES" ]; t $(( $? == 0 )) "Regeln (ohne Mail = aus): unverändert"
for M in 66-pixelfed.sh 68-darkroom.sh; do
    MP="$HERE/../../server/module/$M"
    oa=$(GN_REG=aus desc_run "$MP" x); op=$(GN_REG=pruefung desc_run "$MP" x); oo=$(GN_REG=offen desc_run "$MP" x)
    grep -qx 'pixelfed.open_registration=false' <<<"$oa" && grep -qx 'instance.curated_registration.enabled=false' <<<"$oa" && grep -qx 'pixelfed.enforce_email_verification=true' <<<"$oa" \
      && grep -qx 'pixelfed.open_registration=false' <<<"$op" && grep -qx 'instance.curated_registration.enabled=true' <<<"$op" \
      && grep -qx 'pixelfed.open_registration=true' <<<"$oo" && grep -qx 'instance.curated_registration.enabled=false' <<<"$oo"
    t $(( $? == 0 )) "$M: Admin-Oberfläche folgt der Registrierung (aus/pruefung/offen), E-Mail-Bestätigung immer Pflicht"
done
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
has "$LOG" '^apt php8\.4-fpm php8\.4-cli php8\.4-bcmath .*php8\.4-redis git unzip jpegoptim optipng pngquant ffmpeg acl$'; t $(( $? == 0 )) "Pakete: PHP-Erweiterungen + jpegoptim/optipng/pngquant/ffmpeg + acl"
has "$LOG" '^apt redis-server$' && ! has "$LOG" '^apt valkey'; t $(( $? == 0 )) "ohne Valkey in den Quellen: Redis 7.0 (BSD) als eigene Instanz"
has "$LOG" '^systemctl disable --now redis-server$'; t $(( $? == 0 )) "Standard-Instanz des Pakets (Port 6379) abgeschaltet"
has "$PXF_CONF" "^PXF_KV_BIN='/usr/bin/redis-server'\$" && has "$PXF_UNIT_DIR/ghostnode-pixelfed-kv.service" '^ExecStart=/usr/bin/redis-server '; t $(( $? == 0 )) "Dienst nutzt den gewählten Server"
has "$PXF_PHP_ETC/8.4/fpm/pool.d/pixelfed.conf" '^\[pixelfed\]$'; t $(( $? == 0 )) "eigener FPM-Pool geschrieben"
grep -q "CREATE DATABASE IF NOT EXISTS \`pixelfed\` CHARACTER SET utf8mb4" "$T/mysql.in" && grep -q "GRANT ALL PRIVILEGES ON \`pixelfed\`.\* TO 'pixelfed'@'localhost'" "$T/mysql.in" && ! grep -q "'%'" "$T/mysql.in"
t $(( $? == 0 )) "Datenbank: utf8mb4, Rechte nur auf die eigene Datenbank, nur localhost"
DBPW=$(pxf_env_get PXF_DB_PASS); OIDCSEC=$(pxf_env_get PXF_OIDC_SECRET)
[[ "$DBPW" =~ ^[A-Za-z0-9]{32,}$ ]] && [ "$OIDCSEC" = gns_0123456789abcdef0123456789abcdef0123456789abcdef ] && [ "$(pxf_env_get PXF_OIDC_CLIENT_ID)" = gnc_0123456789abcdef01234567 ]; t $(( $? == 0 )) "Geheimnisse in $CONF_DIR/pixelfed.env (DB-Passwort zufällig, OIDC-Zugang)"
is "$(stat -c %a "$PXF_ENV")" "640" "pixelfed.env 0640"
is "$(stat -c %a "$PXF_DIR/.env")" "600" ".env von Pixelfed 0600"
grep -qxF "DB_PASSWORD=$DBPW" "$PXF_DIR/.env" && grep -qxF "PF_OIDC_CLIENT_SECRET=$OIDCSEC" "$PXF_DIR/.env" && grep -qx 'PF_OIDC_CLIENT_ID=gnc_0123456789abcdef01234567' "$PXF_DIR/.env" && grep -q '^APP_KEY=base64:' "$PXF_DIR/.env"
t $(( $? == 0 )) ".env: Datenbank-Zugang, OIDC-Zugang, APP_KEY"
grep -qE '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' "$PXF_DIR/.env" && [ "$(grep -c '^APP_KEY=' "$PXF_DIR/.env")" = 1 ]; t $(( $? == 0 )) "APP_KEY: von root erzeugt (base64, 32 Byte), genau eine Zeile – nicht über artisan key:generate"
! has "$LOG" 'key:generate'; t $(( $? == 0 )) "kein key:generate (ersetzt nur vorhandene Zeile)"
APPKEY=$(sed -n 's/^APP_KEY=//p' "$PXF_DIR/.env"); pxf_appkey_ok; t $(( $? == 0 )) "pxf_appkey_ok: APP_KEY gesetzt"
! grep -qF "$APPKEY" "$ARGV" "$LOG"; t $(( $? == 0 )) "APP_KEY nicht in argv oder Protokoll"
! grep -qiE "PASS|SECRET" "$PXF_CONF"; t $(( $? == 0 )) "pixelfed.conf ohne Geheimnisse"
awk '/^artisan migrate --force/{m=NR} /^artisan passport:keys/{p=NR} /^artisan instance:actor/{if(!a)a=NR} /^artisan config:cache/{c=NR} /^composer install --no-dev --optimize-autoloader/{o=NR} END{exit !(o && m && p && a && c && o<m && m<p && p<a && a<c)}' "$LOG"
t $(( $? == 0 )) "Reihenfolge: composer install --no-dev -o → migrate --force → passport:keys → instance:actor → Caches"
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
grep -qxF "APP_KEY=$APPKEY" "$PXF_DIR/.env"; t $(( $? == 0 )) "APP_KEY bleibt bei erneutem Lauf unverändert (nie neu erzeugt)"
cmp -s "$PXF_DIR/.env" "$T/env.before"; t $(( $? == 0 )) "Idempotent: .env unverändert (gleiches DB-Passwort, gleicher APP_KEY)"
! has "$LOG" '^checkout ' && ! has "$LOG" '^fetch ' && ! has "$LOG" 'artisan (key:generate|passport:keys|migrate)' && ! has "$LOG" 'config:cache'; t $(( $? == 0 )) "Idempotent: kein Code-Wechsel, keine Schlüssel/Migrationen, keine Zwischenspeicher ohne Änderung"
# ---- 🧩 einstellen (Zentrale → Dienste): Grenzen + Instagram-Import ohne Stand-Wechsel, bleiben in pixelfed.conf (update behält sie)
: > "$OUT"; ARGS=(einstellen --bio=500 --name=50 --bildtext=1500 --album=12 --import=an --yes)
( set -e; pxf_einstellen ) >/dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && grep -qx 'MAX_BIO_LENGTH=500' "$PXF_DIR/.env" && grep -qx 'MAX_NAME_LENGTH=50' "$PXF_DIR/.env" && grep -qx 'MAX_CAPTION_LENGTH=1500' "$PXF_DIR/.env" && grep -qx 'MAX_ALBUM_LENGTH=12' "$PXF_DIR/.env" \
  && grep -qx 'IMPORT_INSTAGRAM=true' "$PXF_DIR/.env" && grep -qx "PXF_BIO_LEN='500'" "$PXF_CONF" && grep -qx "PXF_IMPORT='1'" "$PXF_CONF" && grep -qxF "APP_KEY=$APPKEY" "$PXF_DIR/.env"
t $(( $? == 0 )) "einstellen: Grenzen + Import in .env und pixelfed.conf, APP_KEY bleibt (rc=$rc)"
for bad in --bio=2001 --bio=0 --name=101 --bildtext=5001 --album=21 --import=ja --sperre=weich '--bio=5;id'; do
    : > "$OUT"; ARGS=(einstellen "$bad"); ( set -e; pxf_einstellen ) >/dev/null 2>&1; rc=$?
    [ "$rc" != 0 ] && grep -q '^DIE' "$OUT" || { t 0 "einstellen: „$bad“ angenommen"; break; }
done; t 1 "einstellen: Werte außerhalb der Bereiche, fremde Optionen abgelehnt"
: > "$OUT"; ARGS=(einstellen); ( set -e; pxf_einstellen ) >/dev/null 2>&1; [ "$?" != 0 ] && grep -q 'DIE Aufruf: ghostnode pixelfed einstellen' "$OUT"; t $(( $? == 0 )) "einstellen ohne Angabe → Aufruf-Hinweis"
grep -qx "PXF_BIO_LEN='500'" "$PXF_CONF"; t $(( $? == 0 )) "abgelehnte Werte ändern nichts"
has "$LOG" '^oidc ensure --url=https://pixel\.gn\.example$' && [ "$(pxf_env_get PXF_OIDC_SECRET)" = "$OIDCSEC" ]; t $(( $? == 0 )) "Idempotent: OIDC-App nur geprüft, Geheimnis bleibt"
! has "$LOG" '^useradd' && ! has "$LOG" '^apt redis-server' && [ "$(pxf_env_get PXF_DB_PASS)" = "$DBPW" ]; t $(( $? == 0 )) "Idempotent: Benutzer, Paket, Datenbank-Passwort bleiben"
[ "$(grep -c 'GNOK' "$ARGV")" = 1 ]; t $(( $? == 0 )) "Idempotent: kein zweites Notfall-Konto"

# ---- neuer Pin: „ghostnode update“ (pflege) wechselt nie, „ghostnode pixelfed update“ schon – mit Sicherungspunkt + Rücknahme
OLD=$PXF_COMMIT; PXF_VERSION=v0.16.0; PXF_COMMIT=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa; TAG_COMMIT=$PXF_COMMIT
: > "$LOG"; : > "$OUT"; ARGS=()
( set -e; pxf_install pflege ) >/dev/null 2>&1; is "$?" "0" "pflege läuft durch"
! has "$LOG" '^checkout ' && has "$OUT" 'WARN Pixelfed: neuer fester Stand v0\.16\.0 wartet .*ghostnode pixelfed update'; t $(( $? == 0 )) "„ghostnode update“: kein Versionswechsel, nur Hinweis"
TAG_COMMIT=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb; : > "$LOG"; : > "$OUT"; : > "$T/mysql.in"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "1" "Tag zeigt auf anderen Commit → Update bricht ab"
has "$OUT" 'Tag v0\.16\.0 zeigt nicht auf den fest eingetragenen Commit' && ! has "$LOG" "^checkout $PXF_COMMIT" && has "$LOG" "^checkout $OLD\$" && has "$OUT" 'Rücknahme fertig'; t $(( $? == 0 )) "falscher Tag: nichts Neues ausgecheckt, Rücknahme auf den alten Stand"
! grep -q 'DROP DATABASE' "$T/mysql.in" && has "$OUT" 'Migration lief nicht – Datenbank unverändert'; t $(( $? == 0 )) "M1: Migration lief nicht → Datenbank NICHT zurückgespielt"
[ -z "$(ls -A "$PXF_HOME/rollback")" ]; t $(( $? == 0 )) "M4: nach erfolgreicher Rücknahme ist der Sicherungspunkt (Klartext) weg"
TAG_COMMIT=$PXF_COMMIT; FAIL_MIGRATE=1; : > "$LOG"; : > "$OUT"; : > "$T/mysql.in"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "1" "Migration schlägt fehl → Update meldet Fehler"
awk '/^run_backup/{b=NR} /^artisan down/{d=NR} /^mysqldump /{s=NR} /^checkout a+$/{n=NR} /^artisan migrate/{m=NR} END{exit !(b && d && s && n && m && b<d && d<s && s<n && n<m)}' "$LOG"
t $(( $? == 0 )) "Update: Backup → Wartung → Sicherungspunkt (Dump) → neuer Commit → Migration"
has "$LOG" "^checkout $OLD\$" && grep -q 'DROP DATABASE IF EXISTS `pixelfed`' "$T/mysql.in" && grep -q -- '-- dump' "$T/mysql.in" && has "$OUT" 'Rücknahme fertig'; t $(( $? == 0 )) "Rücknahme: alter Commit + Datenbank vom Sicherungspunkt (Migration lief)"
pxf_load; is "$PXF_INSTALLED" "v0.15.2" "nach der Rücknahme bleibt der alte Stand eingetragen"
[ ! -f "$PXF_DIR/storage/framework/down" ] && has "$LOG" '^artisan up'; t $(( $? == 0 )) "nach der Rücknahme wieder erreichbar (Wartung aus)"
# M1: Rücknahme scheitert (Datenbank lässt sich nicht zurückspielen) → bleibt in Wartung, Horizon aus, klare Meldung, Sicherungspunkt bleibt
MYSQL_RESTORE_FAIL=1; : > "$LOG"; : > "$OUT"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "1" "Rücknahme gescheitert → Fehler"
[ -f "$PXF_DIR/storage/framework/down" ] && ! has "$LOG" '^artisan up' && ! has "$LOG" '^systemctl restart ghostnode-pixelfed-horizon' && has "$LOG" '^systemctl stop ghostnode-pixelfed-horizon' \
    && [ -f "$PXF_HOME/rollback-fehlgeschlagen" ] && [ -s "$PXF_HOME/rollback/db.sql.gz" ] && has "$OUT" 'Rücknahme gescheitert – Pixelfed bleibt in Wartung \(Horizon aus\)'
t $(( $? == 0 )) "M1: gescheiterte Rücknahme → Wartung bleibt, Horizon aus, Sicherungspunkt bleibt, klare Meldung"
python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["rollback_failed"] is True' "$PXF_STATE"; t $(( $? == 0 )) "Stand meldet gescheiterte Rücknahme (Admin-Karte)"
MYSQL_RESTORE_FAIL=0; FAIL_MIGRATE=0; : > "$LOG"; ( set -e; pxf_install pflege ) >/dev/null 2>&1
[ -f "$PXF_DIR/storage/framework/down" ] && ! has "$LOG" '^artisan up'; t $(( $? == 0 )) "„ghostnode update“ holt Pixelfed nach gescheiterter Rücknahme NICHT aus der Wartung"
: > "$LOG"; : > "$OUT"
( set -e; pxf_install update ) >/dev/null 2>&1; is "$?" "0" "Update auf den neuen Stand klappt"
pxf_load; is "$PXF_INSTALLED/$(cat "$PXF_DIR/.git/HEAD_C")" "v0.16.0/$PXF_COMMIT" "neuer Stand eingetragen und ausgecheckt"
[ -z "$(ls -A "$PXF_HOME/rollback")" ] && [ ! -f "$PXF_HOME/rollback-fehlgeschlagen" ] && [ ! -f "$PXF_DIR/storage/framework/down" ]; t $(( $? == 0 )) "M4: nach erfolgreichem Update Sicherungspunkt geleert, Wartung aus"
MYSQL_DOWN=0

# ---- Härtung: Mindest-PHP (Konstante oben im Modul), Instanz-Akteur nach dem Cache-Leeren, eigene CSS
is "$PXF_PHP_MIN/$PXF_PHP_MIN_AB" "8.5.12/v0.15.2" "Mindest-PHP als Konstante (8.5.12, verlangt ab v0.15.2)"
pxf_ver_ge 8.5.12 8.5.12 && pxf_ver_ge 8.5.13 8.5.12 && pxf_ver_ge 8.10.0 8.5.12 && ! pxf_ver_ge 8.5.4 8.5.12 && ! pxf_ver_ge 8.4.30 8.5.12; t $(( $? == 0 )) "Versionsvergleich (8.5.4 < 8.5.12 < 8.10.0)"
echo 8.5.4 > "$T/phpver"; PXF_PHPV=8.4; : > "$OUT"; pxf_php_check; [ "$?" = 1 ] && has "$OUT" "^WARN Pixelfed: PHP 8\\.5\\.4 .* 8\\.5\\.12 .*Beheben: PHP 8\\.5 einrichten"; t $(( $? == 0 )) "PHP 8.5.4 (Pool 8.4) → Warnung mit Weg auf PHP 8.5"
cp "$PXF_PHP_BIN_DIR/php8.4" "$PXF_PHP_BIN_DIR/php8.5"; PXF_PHPV=8.5; : > "$OUT"; pxf_php_check; [ "$?" = 1 ] && has "$OUT" "apt install --only-upgrade 'php8\\.5\\*'"; t $(( $? == 0 )) "PHP 8.5.4 (Pool 8.5) → Warnung mit „apt install --only-upgrade 'php8.5*'“"
PXF_PHPV=8.4; echo 8.5.12 > "$T/phpver"; : > "$OUT"; pxf_php_check; [ "$?" = 0 ] && ! has "$OUT" WARN; t $(( $? == 0 )) "PHP 8.5.12 → keine Warnung"
echo "Kaputt" > "$T/phpver"; : > "$OUT"; pxf_php_check; [ "$?" = 0 ] && ! has "$OUT" WARN; t $(( $? == 0 )) "PHP-Version nicht ermittelbar → keine Warnung, kein Abbruch"
# Distro-Paket mit zurückportierten Sicherheitskorrekturen (Ubuntu 8.5.4-0ubuntu1.8 = Kandidat) → kein Abbruch, nur Hinweis
echo 8.5.4 > "$T/phpver"; PXF_PHPV=8.5
dpkg-query() { case "$*" in *php8.5-fpm*) printf '%s' "${DPKGV:-}"; [ -n "${DPKGV:-}" ];; *) return 1;; esac; }
APT_SAVE=$APT
DPKGV=8.5.4-0ubuntu1.8; APT=" php8.5-fpm:8.5.4-0ubuntu1.8 "; : > "$OUT"; pxf_php_check; [ "$?" = 0 ] && ! has "$OUT" WARN && has "$OUT" "Distro-Paket"; t $(( $? == 0 )) "PHP 8.5.4 aus Ubuntu-Paket (aktueller Kandidat) → kein Abbruch, Hinweis Distro-Paket"
DPKGV=8.5.4-0ubuntu1.7; APT=" php8.5-fpm:8.5.4-0ubuntu1.8 "; : > "$OUT"; pxf_php_check; [ "$?" = 1 ] && has "$OUT" WARN; t $(( $? == 0 )) "Ubuntu-Paket, aber neuerer Kandidat da → Warnung (apt upgrade fehlt)"
DPKGV=8.5.4-1+0~20261201.1+debian12~1.gbp~sury; APT=" php8.5-fpm:8.5.4-1+0~20261201.1+debian12~1.gbp~sury "; : > "$OUT"; pxf_php_check; [ "$?" = 1 ]; t $(( $? == 0 )) "Fremde Quelle (Sury) → keine Distro-Ausnahme"
unset -f dpkg-query; APT=$APT_SAVE; unset DPKGV
echo 8.5.4 > "$T/phpver"; : > "$OUT"; : > "$LOG"; pxf_status >/dev/null 2>&1; has "$OUT" 'WARN Pixelfed: PHP 8\.5\.4'; t $(( $? == 0 )) "status warnt vor zu altem PHP"
: > "$OUT"; pxf_check >/dev/null 2>&1; has "$OUT" 'WARN Pixelfed: PHP 8\.5\.4'; t $(( $? == 0 )) "check warnt vor zu altem PHP"
: > "$OUT"; : > "$LOG"; ARGS=(); ( set -e; pxf_install update ) >/dev/null 2>&1; rc=$?
[ "$rc" = 1 ] && has "$OUT" '^DIE Pixelfed: Update abgebrochen – Pixelfed v0\.16\.0 verlangt PHP ≥ 8\.5\.12' && ! has "$LOG" '^run_backup' && ! has "$LOG" '^artisan down'; t $(( $? == 0 )) "update: verlangender Stand + PHP zu alt → Abbruch vor Backup/Wartung"
: > "$OUT"; : > "$LOG"; ( set -e; pxf_install pflege ) >/dev/null 2>&1; [ "$?" = 0 ] && has "$OUT" 'WARN Pixelfed: PHP 8\.5\.4'; t $(( $? == 0 )) "„ghostnode update“ (pflege): nur Warnung, läuft weiter"
( PXF_PHP_MIN_AB=v9.0.0; : > "$OUT"; : > "$LOG"; set -e; pxf_install update ) >/dev/null 2>&1; [ "$?" = 0 ]; t $(( $? == 0 )) "update: Stand verlangt es (noch) nicht → nur Warnung, kein Abbruch"
echo 8.5.12 > "$T/phpver"
# Instanz-Akteur: nach dem Cache-Leeren, nur GhostPictures mit Föderation an, danach lokal abgerufen
CURLS=$T/curl.log; curl() { echo "curl $*" >> "$CURLS"; local o="" a=("$@") i; for ((i = 0; i < ${#a[@]}; i++)); do [ "${a[$i]}" = -o ] && o=${a[$((i + 1))]}; done; [ -n "$o" ] && [ "$o" != /dev/null ] && printf 'composer-phar' > "$o"; return "${CURL_RC:-0}"; }
PXF_VERSION=v0.16.1; PXF_COMMIT=cccccccccccccccccccccccccccccccccccccccc; TAG_COMMIT=$PXF_COMMIT
PXF_FED=1; : > "$LOG"; : > "$OUT"; : > "$CURLS"; ( set -e; pxf_install update ) >/dev/null 2>&1
awk '/^artisan optimize:clear/{c=NR} /^artisan config:cache/{k=NR} /^artisan instance:actor/{a=NR} END{exit !(c && k && a && c<k && k<a)}' "$LOG"; t $(( $? == 0 )) "Akteur: instance:actor läuft NACH optimize:clear/config:cache"
has "$CURLS" "--resolve pixel\\.gn\\.example:443:127\\.0\\.0\\.1 -H Accept: application/activity\\+json https://pixel\\.gn\\.example/i/actor" && has "$OUT" '^OK Pixelfed: Instanz-Akteur neu erzeugt, /i/actor antwortet'; t $(( $? == 0 )) "Akteur: /i/actor lokal mit Accept activity+json abgerufen (127.0.0.1), ok gemeldet"
[ "$(grep -c 'activity+json' "$CURLS")" -ge 1 ] && ! grep 'activity+json' "$CURLS" | grep -vq -- '--resolve pixel\.gn\.example:443:127\.0\.0\.1'; t $(( $? == 0 )) "Akteur: kein Aufruf nach außen"
: > "$OUT"; CURL_RC=22; pxf_actor; has "$OUT" '^WARN Pixelfed: Instanz-Akteur erzeugt, aber /i/actor antwortet'; t $(( $? == 0 )) "Akteur: Abruf scheitert → warn"; CURL_RC=0
PXF_FED=0; : > "$LOG"; : > "$CURLS"; pxf_actor; ! has "$LOG" 'instance:actor' && [ ! -s "$CURLS" ]; t $(( $? == 0 )) "Akteur: Föderation aus → nichts"
PXF_FED=1; ( PXF_ID=darkroom; : > "$LOG"; : > "$CURLS"; pxf_actor; ! has "$LOG" 'instance:actor' && [ ! -s "$CURLS" ] ); t $(( $? == 0 )) "Akteur: Darkroom nie"
PXF_FED=0
curl() { local o=""; while [ $# -gt 0 ]; do [ "$1" = -o ] && { o=$2; shift; }; shift; done; [ -n "$o" ] && printf 'composer-phar' > "$o"; return 0; }
# eigene CSS: Prüfung + Setzen über ConfigCacheService (Datei root, ≤ 5000 Bytes)
CSSF=$T/etc/pixelfed-custom.css; PXF_CSS_FILE=$CSSF
cssok() { printf '%s' "$1" > "$T/c.css"; chmod 644 "$T/c.css"; pxf_css_read "$T/c.css" 1 >/dev/null 2>&1; }
cssok '.btn { color: #123456; background: url(/img/x.png) } a > b { margin: 0 }' && cssok 'x { background: url("data:image/png;base64,AAAA") } y { background: url(#a) }'; t $(( $? == 0 )) "CSS: gültige Regeln (eigene url, data:image) angenommen"
for bad in 'a{}</style><script>' '@import url(/a.css);' '@IMPORT "x";' 'a{background:url(https://evil.example/x.png)}' 'a{background:url(//evil.example/x.png)}' 'a{background:URL( http://evil.example/x )}' \
           'a{background:url(/ok.png) url(https://e.example' 'a{background:image-set("//e.example/x" 1x)}' 'a{width:expression(alert(1))}' 'a{b:\75rl(http://e.example/x)}' 'a{background:url(data:text/html;base64,AAAA)}' '   ' ; do
    cssok "$bad" && { t 0 "CSS: „$bad“ angenommen"; }
done; t 1 "CSS: </style, @import, externe url( (auch //, Großbuchstaben, ohne schließende Klammer), image-set, expression, Escapes, fremde data:-Typen, leer → abgelehnt"
head -c 5001 /dev/zero | tr '\0' 'a' > "$T/gross.css"; chmod 644 "$T/gross.css"; ! pxf_css_read "$T/gross.css" 1 >/dev/null 2>&1; t $(( $? == 0 )) "CSS: mehr als 5000 Bytes abgelehnt"
head -c 5000 /dev/zero | tr '\0' 'a' > "$T/genau.css"; chmod 644 "$T/genau.css"; pxf_css_read "$T/genau.css" 1 >/dev/null 2>&1; t $(( $? == 0 )) "CSS: genau 5000 Bytes erlaubt"
printf 'a{}' > "$T/w.css"; chmod 666 "$T/w.css"; ! pxf_css_read "$T/w.css" 1 >/dev/null 2>&1 && pxf_css_read "$T/w.css" 0 >/dev/null 2>&1; t $(( $? == 0 )) "CSS: für andere schreibbare Datei abgelehnt (nur bei root-Prüfung)"
printf 'a{}' > "$T/real.css"; chmod 644 "$T/real.css"; ln -sf "$T/real.css" "$T/link.css"; ! pxf_css_read "$T/link.css" 0 >/dev/null 2>&1; t $(( $? == 0 )) "CSS: symbolischer Verweis abgelehnt"
rm -f "$CSSF"; : > "$LOG"; : > "$OUT"; : > "$T/css-stdin"; pxf_css_apply; [ "$?" = 0 ] && [ ! -s "$T/css-stdin" ] && ! has "$ARGV" GNCSS; t $(( $? == 0 )) "CSS: ohne Datei wird nichts angefasst"
printf '.x { color: #fff }\n' > "$CSSF"; chmod 644 "$CSSF"; : > "$OUT"; pxf_css_apply; rc=$?
[ "$rc" = 0 ] && [ "$(cat "$T/css-stdin")" = ".x { color: #fff }" ] && has "$OUT" '^OK Pixelfed: eigene CSS gesetzt'; t $(( $? == 0 )) "CSS: Datei → per stdin an ConfigCacheService (uikit.custom.css + uikit.show_custom.css)"
grep -q 'uikit.custom.css' "$MOD" && grep -q 'uikit.show_custom.css' "$MOD"; t $(( $? == 0 )) "CSS: Schlüssel uikit.custom.css / uikit.show_custom.css"
! has "$ARGV" '\.x \{ color'; t $(( $? == 0 )) "CSS: Inhalt nicht in argv"
printf 'a{}</style>' > "$CSSF"; : > "$T/css-stdin"; : > "$OUT"; pxf_css_apply; [ "$?" = 1 ] && has "$OUT" '^WARN Pixelfed: eigene CSS .* nicht gesetzt' && [ ! -s "$T/css-stdin" ]; t $(( $? == 0 )) "CSS: ungültige Datei → Warnung, nichts gesetzt"
printf '.y{margin:0}' > "$T/neu.css"; chmod 644 "$T/neu.css"; rm -f "$CSSF"; : > "$OUT"; ARGS=(css datei "$T/neu.css"); ( pxf_css_cmd ) >/dev/null 2>&1
[ "$(cat "$CSSF")" = ".y{margin:0}" ] && [ "$(stat -c %a "$CSSF")" = 644 ] && [ "$(cat "$T/css-stdin")" = ".y{margin:0}" ]; t $(( $? == 0 )) "css datei: geprüft, nach /etc kopiert (0644) und gesetzt"
ARGS=(css zeigen); pxf_css_cmd 2>&1 | grep -q '\.y{margin:0}'; t $(( $? == 0 )) "css zeigen: Inhalt"
printf 'a{b:url(http://e.example/)}' > "$T/boese.css"; chmod 644 "$T/boese.css"; : > "$OUT"; ARGS=(css datei "$T/boese.css"); ( pxf_css_cmd ) >/dev/null 2>&1; [ "$?" != 0 ] && has "$OUT" '^DIE .*abgelehnt' && [ "$(cat "$CSSF")" = ".y{margin:0}" ]; t $(( $? == 0 )) "css datei: unzulässige CSS abgelehnt, bestehende Datei bleibt"
ARGS=(css datei); : > "$OUT"; ( pxf_css_cmd ) >/dev/null 2>&1; [ "$?" != 0 ] && has "$OUT" 'DIE Aufruf: ghostnode pixelfed css datei PFAD'; t $(( $? == 0 )) "css datei ohne Pfad → Aufruf-Hinweis"
: > "$T/css-stdin"; : > "$OUT"; ARGS=(css entfernen); ( pxf_css_cmd ) >/dev/null 2>&1; [ ! -e "$CSSF" ] && has "$OUT" 'eigene CSS aus'; t $(( $? == 0 )) "css entfernen: Datei weg, in Pixelfed aus"
ARGS=(css quatsch); : > "$OUT"; ( pxf_css_cmd ) >/dev/null 2>&1; [ "$?" != 0 ]; t $(( $? == 0 )) "css: unbekannte Aktion abgelehnt"
printf '.z{}' > "$CSSF"; chmod 644 "$CSSF"; : > "$T/css-stdin"; ARGS=(einstellen --bio=500 --yes); ( set -e; pxf_einstellen ) >/dev/null 2>&1; [ "$(cat "$T/css-stdin")" = ".z{}" ]; t $(( $? == 0 )) "einstellen setzt die eigene CSS erneut"
: > "$T/css-stdin"; ( set -e; pxf_install pflege ) >/dev/null 2>&1; [ "$(cat "$T/css-stdin")" = ".z{}" ]; t $(( $? == 0 )) "install/update/pflege setzt die eigene CSS erneut"
rm -f "$CSSF"
grep -q '^        css) pxf_css_cmd' "$MOD" && grep -q 'css \[zeigen|datei PFAD|entfernen\]' "$MOD"; t $(( $? == 0 )) "Befehl „ghostnode pixelfed css“ im Modul + Hilfe"

# ---- Not-Aus-Wache (eigene Sperre, root-kontrollierter Kill-Switch: nginx 503 + FPM-Pool aus)
grep -q 'pixelfed|pixel) case "$sub" in wache) return 0' "$HERE/../../server/lib/30-sperre.sh"; t $(( $? == 0 )) "M2: Wache nimmt nie die globale Sperre (eigene /run/ghostnode-pixelfed.lock)"
NG=$PXF_NGINX_DIR/sites-available/ghostnode-pixelfed.conf; POOL=$PXF_PHP_ETC/8.4/fpm/pool.d/pixelfed.conf
: > "$LOG"; : > "$OUT"; PANIK=true
pxf_wache auto; [ -f "$PXF_DIR/storage/framework/down" ] && [ "$(cat "$PXF_HOME/panik-down")" = 1 ] && has "$LOG" '^artisan down' && has "$LOG" '^systemctl stop ghostnode-pixelfed-horizon'
t $(( $? == 0 )) "Not-Aus an → Wartung (artisan down) + Horizon angehalten (Föderation pausiert)"
has "$NG" 'GN-PIXELFED-NOTAUS' && has "$NG" 'return 503' && ! has "$NG" 'fastcgi_pass'; t $(( $? == 0 )) "M2: Not-Aus → nginx-Block 503 (kein PHP mehr erreichbar, als root)"
[ ! -f "$POOL" ] && [ -f "$POOL.notaus" ] && has "$LOG" '^systemctl stop php8\.4-fpm'; t $(( $? == 0 )) "M2: Not-Aus → FPM-Pool aus (einziger Pool dieser PHP-Version → php-fpm gestoppt)"
python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["panik"] is True' "$PXF_STATE"; t $(( $? == 0 )) "Stand meldet Not-Aus"
: > "$LOG"; pxf_wache auto; ! has "$LOG" 'artisan' && ! has "$LOG" '^nginx'; t $(( $? == 0 )) "Not-Aus bleibt an → nichts doppelt"
pxf_nginx_text 1 > "$NG"; : > "$LOG"; pxf_wache auto; has "$NG" 'GN-PIXELFED-NOTAUS'; t $(( $? == 0 )) "Wache stellt den 503-Block wieder her, falls etwas ihn überschrieb"
: > "$LOG"; ( set -e; pxf_install pflege ) >/dev/null 2>&1; [ -f "$PXF_DIR/storage/framework/down" ] && has "$NG" 'GN-PIXELFED-NOTAUS' && [ ! -f "$POOL" ] && ! has "$LOG" '^artisan up' && ! has "$LOG" '^systemctl restart ghostnode-pixelfed-horizon'
t $(( $? == 0 )) "während Not-Aus holt auch „ghostnode update“ Pixelfed nicht zurück (nginx 503, Pool aus, Wartung)"
PANIK=kaputt; : > "$LOG"; rm -f "$PXF_SAFETY"; pxf_wache auto; [ -f "$PXF_HOME/panik-down" ] && ! has "$LOG" 'artisan'; t $(( $? == 0 )) "Not-Aus-Stand unlesbar → nichts ändern (bleibt in Wartung)"
( flock 9; sleep 3 ) 9>"$PXF_LOCK" & LP=$!; sleep 0.5; PANIK=false; : > "$LOG"; PXF_WACHE_WAIT=1 pxf_wache auto; wait "$LP"
[ -f "$PXF_HOME/panik-down" ] && ! has "$LOG" artisan; t $(( $? == 0 )) "M2: eigene Sperre belegt → Wache überspringt (nichts halb geändert)"
PANIK=false; : > "$LOG"; pxf_wache auto; [ ! -f "$PXF_DIR/storage/framework/down" ] && [ ! -f "$PXF_HOME/panik-down" ] && has "$LOG" '^artisan up' && has "$LOG" '^systemctl restart ghostnode-pixelfed-horizon'
t $(( $? == 0 )) "Not-Aus vorbei → wieder erreichbar, Horizon läuft"
[ -f "$POOL" ] && [ ! -f "$POOL.notaus" ] && ! has "$NG" 'GN-PIXELFED-NOTAUS' && has "$NG" 'fastcgi_pass'; t $(( $? == 0 )) "Not-Aus vorbei → Pool + normaler nginx-Block zurück"
# N1: nginx -t schlägt fehl – die Wache bricht nie ab: „an“ sperrt trotzdem (Pool aus, Horizon aus, Wartung), „aus“ hebt erst auf, wenn nginx UND Pool zurück sind
PANIK=true; NGINX_FAIL=1; : > "$LOG"; : > "$OUT"; ( set -e; pxf_wache auto ); rc=$?
[ "$rc" = 0 ] && [ -f "$PXF_HOME/panik-down" ] && [ ! -f "$POOL" ] && [ -f "$PXF_DIR/storage/framework/down" ] && has "$LOG" '^systemctl stop ghostnode-pixelfed-horizon' && ! has "$NG" 'GN-PIXELFED-NOTAUS' && has "$OUT" 'nginx-503-Block nicht übernommen'
t $(( $? == 0 )) "N1: Not-Aus an + nginx -t kaputt → Pool aus, Horizon aus, Wartung trotzdem; Meldung, kein Abbruch"
awk '/^systemctl stop php8\.4-fpm/{p=NR} /^systemctl stop ghostnode-pixelfed-horizon/{h=NR} /^artisan down/{d=NR} /^nginx -t/{n=NR} END{exit !(p && h && d && n && p<h && h<d && d<n)}' "$LOG"; t $(( $? == 0 )) "N1: Reihenfolge an: Pool aus → Horizon → artisan down → nginx 503 zuletzt"
NGINX_FAIL=0; : > "$LOG"; ( set -e; pxf_wache auto ); has "$NG" 'GN-PIXELFED-NOTAUS'; t $(( $? == 0 )) "N1: nächster Lauf holt den 503-Block nach"
PANIK=false; NGINX_FAIL=1; : > "$LOG"; : > "$OUT"; ( set -e; pxf_wache auto ); rc=$?
[ "$rc" = 0 ] && [ -f "$PXF_HOME/panik-down" ] && has "$NG" 'GN-PIXELFED-NOTAUS' && [ -f "$PXF_DIR/storage/framework/down" ] && ! has "$LOG" '^artisan up' && has "$OUT" 'nginx-Block nicht zurück'
t $(( $? == 0 )) "N1: Not-Aus aus + nginx -t kaputt → Marke bleibt, weiter gesperrt (503, Wartung), kein Abbruch"
NGINX_FAIL=0; : > "$LOG"; ( set -e; pxf_wache auto ); [ ! -f "$PXF_HOME/panik-down" ] && ! has "$NG" 'GN-PIXELFED-NOTAUS' && [ -f "$POOL" ] && has "$LOG" '^artisan up'; t $(( $? == 0 )) "N1: nächster Lauf hebt den Not-Aus vollständig auf"
mkdir -p "$PXF_PHP_ETC/8.4/fpm/pool.d"; echo '[anderer]' > "$PXF_PHP_ETC/8.4/fpm/pool.d/pelican.conf"; PANIK=true; : > "$LOG"; pxf_wache auto
has "$LOG" '^svc reload php8\.4-fpm' && ! has "$LOG" '^systemctl stop php8\.4-fpm'; t $(( $? == 0 )) "Not-Aus mit weiterem Pool (z. B. Panel): nur unser Pool raus, php-fpm neu geladen"
PANIK=false; pxf_wache auto; rm -f "$PXF_PHP_ETC/8.4/fpm/pool.d/pelican.conf"
: > "$PXF_DIR/storage/framework/down"; PANIK=true; pxf_wache auto; PANIK=false; : > "$LOG"; pxf_wache auto
[ -f "$PXF_DIR/storage/framework/down" ] && ! has "$LOG" '^artisan up'; t $(( $? == 0 )) "schon vorher in Wartung (z. B. von Hand) → nach dem Not-Aus nicht eingeschaltet"
rm -f "$PXF_DIR/storage/framework/down"
WANT="cron"; echo '{"time": 1, "panik": true, "wartung": false}' > "$PXF_SAFETY"; : > "$LOG"; pxf_wache auto
[ -f "$PXF_HOME/panik-down" ]; t $(( $? == 0 )) "ohne Webseite auf dem Server: Not-Aus aus safety.json des Agents (höchstens 30 min alt)"
echo '{"time": 1, "panik": false, "wartung": false}' > "$PXF_SAFETY"; touch -d '2 hours ago' "$PXF_SAFETY"; : > "$LOG"; pxf_wache auto
[ -f "$PXF_HOME/panik-down" ] && ! has "$LOG" artisan; t $(( $? == 0 )) "veralteter safety.json → nichts ändern"
WANT="web cron"; PANIK=false; pxf_wache auto; rm -f "$PXF_SAFETY"

# ---- Zugangs-Abgleich (immer, sobald es Zuordnungen gibt; gesperrte/gebannte sofort, ohne Recht höchstens 25 je Lauf)
grep -q 'u->status = "suspended"; $u->remember_token = Illuminate\\Support\\Str::random(60)' "$MOD" && grep -q '"oauth_access_tokens"' "$MOD" && grep -q '"sessions"' "$MOD" && ! grep -q 'status = "disabled"' "$MOD"
t $(( $? == 0 )) "M3: sperrt mit „suspended“ (Login blockiert; „disabled“ hebt Pixelfed bei jeder Anmeldung auf), remember_token neu, Sitzungen + Tokens weg"
php -r 'preg_match("/PXF_SYNC_PHP=\x27(.*?)\x27\n/s", file_get_contents($argv[1]), $m); file_put_contents($argv[2], "<?php " . $m[1]);' "$MOD" "$T/sync.php" && php -l "$T/sync.php" >/dev/null
t $(( $? == 0 )) "Abgleich-PHP ist gültiges PHP"
PXF_SSO=0; save_kv "$PXF_CONF.x" PXF_SSO; sed -i "s/^PXF_SSO=.*/PXF_SSO='0'/" "$PXF_CONF"
: > "$OUT"; pxf_sync
grep -qx 'GN_SUBS=5,7' "$T/sync-env" && grep -qx 'GN_BLOCK=9' "$T/sync-env" && grep -qx 'GN_MINE=\[\]' "$T/sync-env" && grep -qx 'GN_MAX=25' "$T/sync-env" && [ "$(cat "$PXF_HOME/sync.json")" = '[12,13]' ] && [ "$(stat -c %a "$PXF_HOME/sync.json")" = 600 ]
t $(( $? == 0 )) "M3: Abgleich läuft auch mit ausgeschalteter Anmeldung; Recht + Sofort-Sperrliste an Pixelfed; selbst gesperrte gemerkt (0600)"
sed -i "s/^PXF_SSO=.*/PXF_SSO='1'/" "$PXF_CONF"; rm -f "$PXF_CONF.x"
pxf_sync; grep -qx 'GN_MINE=\[12,13\]' "$T/sync-env"; t $(( $? == 0 )) "Abgleich: nur selbst gesperrte Konten werden wieder aktiviert (Liste geht mit)"
SUBS='["5","x"]'; : > "$T/sync-env"; : > "$OUT"; pxf_sync; [ ! -s "$T/sync-env" ] && has "$OUT" 'Antwort der Webseite ungültig'; t $(( $? == 0 )) "ungültige Liste der Webseite → nichts geändert"
SUBS='["5"]'; GESPERRT='"9"'; : > "$T/sync-env"; : > "$OUT"; pxf_sync; [ ! -s "$T/sync-env" ]; t $(( $? == 0 )) "Sofort-Sperrliste fehlt/ungültig → nichts geändert"; GESPERRT='["9"]'
SYNC_OUT='GNSYNC={"off":1,"hard":1,"on":0,"ueber":40,"mine":[12,13]}'; : > "$OUT"; pxf_sync
has "$OUT" '40 Konten ohne Recht auf einmal .* NICHT gesperrt \(gesperrte/gebannte schon\)' && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["sync_over"]==40 and d["sync_hard"]==1' "$PXF_STATE"
t $(( $? == 0 )) "M3: Grenze überschritten → Warnung + Stand für die Admin-Karte (gesperrte/gebannte trotzdem gesperrt)"
: > "$PXF_HOME/panik-down"; : > "$T/sync-env"; pxf_sync; [ -s "$T/sync-env" ]; t $(( $? == 0 )) "M3: Abgleich auch während des Not-Aus (Sperren wirken sofort)"; rm -f "$PXF_HOME/panik-down"
SYNC_OUT='GNSYNC={"off":0,"hard":0,"on":0,"ueber":0,"mine":[12,13]}'
grep -q 'GN_SUBS' "$ARGV" && ! grep -qE "$SECRETS_RX" "$ARGV"; t $(( $? == 0 )) "argv weiter ohne Geheimnisse"

# ---- RootAdmin → Admin (#62): gleiche Quelle wie Panel/Mastodon (gn-sso), nur über die OIDC-Zuordnung, im 10-min-Zugangs-Abgleich
cat > "$T/admstub.php" <<'PHP'
<?php
namespace App\Models {
    class GnQ { public function __construct(public array $items) {} public function first() { return $this->items[0] ?? null; } public function get() { return $this->items; } }
    class UserOidcMapping { public $user_id; public $oidc_id; public static array $all = [];
        public static function where($k, $v) { return new GnQ(array_values(array_filter(self::$all, fn($m) => (string)$m->$k === (string)$v))); } }
    class User { public $id; public $username; public $is_admin = false; public $status = null; public static array $all = [];
        public static function find($id) { return self::$all[(int)$id] ?? null; }
        public static function where($k, $v) { return new GnQ(array_values(array_filter(self::$all, fn($u) => $u->$k === $v))); }
        public function save() { return true; } }
}
namespace {
    use App\Models\{User, UserOidcMapping};
    foreach ([[1, 'gnnotfall', false, null], [12, 'anna', false, null], [13, 'hand', true, null], [14, 'alt', true, null], [15, 'gesperrt', false, 'suspended'], [16, 'lokal', false, null], [17, 'raten', false, null]] as [$id, $n, $a, $s]) {
        $u = new User; $u->id = $id; $u->username = $n; $u->is_admin = $a; $u->status = $s; User::$all[$id] = $u; }
    foreach ([[12, '5'], [13, '6'], [14, '7'], [15, '8']] as [$uid, $sub]) { $m = new UserOidcMapping; $m->user_id = $uid; $m->oidc_id = $sub; UserOidcMapping::$all[] = $m; }
    eval(file_get_contents($argv[1]));
    foreach (User::$all as $u) echo "ADMIN ", $u->username, "=", $u->is_admin ? 1 : 0, "\n";
}
PHP
printf '%s' "$PXF_ADMIN_SYNC_PHP" > "$T/admcode.php"
o=$(GN_SUBS=5,8,99,x GN_PREV='[14,1]' GN_KEEP=gnnotfall php "$T/admstub.php" "$T/admcode.php" 2>&1)
r=$(sed -n 's/^GNSYNC=//p' <<<"$o")
grep -qx 'ADMIN anna=1' <<<"$o" && grep -qx 'ADMIN alt=0' <<<"$o" && grep -qx 'ADMIN hand=1' <<<"$o" && grep -qx 'ADMIN gnnotfall=1' <<<"$o" && grep -qx 'ADMIN gesperrt=0' <<<"$o" \
    && grep -qx 'ADMIN lokal=0' <<<"$o" && grep -qx 'ADMIN raten=0' <<<"$o" && [ "$r" = '{"managed":[12],"granted":["5"],"revoked":["7"],"admins":["5"]}' ]
t $(( $? == 0 )) "Admin-Abgleich (PHP): RootAdmin über sub → Admin, Entzug nur für selbst vergebene, Admins von Hand bleiben, gnnotfall immer Admin, gesperrte nie, nie über Namen ($r)"
o=$(GN_SUBS= GN_PREV='[12]' GN_KEEP=gnnotfall php "$T/admstub.php" "$T/admcode.php" 2>&1); grep -qx 'ADMIN gnnotfall=1' <<<"$o" && grep -q '"revoked":\[\]' <<<"$o"; t $(( $? == 0 )) "keine RootAdmins: nichts vergeben, Notfall-Konto bleibt Admin"
! grep -qE 'username|User::where\("(name|email)' <<<"$(sed 's/\$u->username === \$keep//g; s/User::where("username", \$keep)//; s/(string)\$u->username)/)/' <<<"$PXF_ADMIN_SYNC_PHP")"; t $(( $? == 0 )) "Zuordnung nur über user_oidc_mappings (Benutzername nur fürs Notfall-Konto und die Meldung im Terminal)"
# 🔞 Darkroom (GN_STRIKT): Admin nur Besitzerin/RootAdmin (GN_ROOTS) und Notfall-Konto
o=$(GN_SUBS=5 GN_PREV='[]' GN_KEEP=gnnotfall GN_STRIKT=1 GN_ROOTS=5,7 php "$T/admstub.php" "$T/admcode.php" 2>&1)
grep -qx 'ADMIN hand=0' <<<"$o" && grep -qx 'ADMIN alt=1' <<<"$o" && grep -qx 'ADMIN anna=1' <<<"$o" && grep -qx 'ADMIN gnnotfall=1' <<<"$o" && grep -qx 'GNHAND=hand' <<<"$o"
t $(( $? == 0 )) "Darkroom: von Hand vergebene Admins anderer werden entzogen, Besitzerin/RootAdmin und Notfall-Konto bleiben"
o=$(GN_SUBS= GN_PREV='[14,12]' GN_KEEP=gnnotfall GN_STRIKT=1 GN_ROOTS=5,7 php "$T/admstub.php" "$T/admcode.php" 2>&1)
grep -qx 'ADMIN alt=1' <<<"$o" && grep -qx 'ADMIN hand=0' <<<"$o" && grep -q '"revoked":\[\]' <<<"$o"
t $(( $? == 0 )) "Darkroom: leere Zugangs-Liste entzieht Besitzerin/RootAdmin nichts (auch selbst vergebene bleiben)"
eval "$(root_block sso)"
declare -F sso_subs >/dev/null && grep -q 'pxf_admin_sync_now || rc=1' <<<"$(declare -f sso_cmd)" && grep -q 'dr_run pxf_admin_sync_now || rc=1' <<<"$(declare -f sso_cmd)"; t $(( $? == 0 )) "ghostnode sso admin-sync (auch nach „ghostnode rootadmin …“): Pixelfed + Darkroom sofort mit"
: > "$WEB_DIR/tools/sso-admin.php"; printf '# RootAdmin\nanna\nbert\ncara\n' > "$CONF_DIR/superusers"
SSO_SUBS='{"subs":{"anna":"5","bert":"9","cara":"8"}}'; ADM_OUT='GNSYNC={"managed":[12],"granted":["5"],"revoked":[],"admins":["5"]}'
SUBS='["5","7","8"]'; GESPERRT='["9","8"]'; SYNC_OUT='GNSYNC={"off":0,"hard":0,"on":0,"ueber":0,"mine":[]}'
: > "$OUT"; : > "$T/adm-env"; rm -f "$CONF_DIR/sso-admin-pixelfed.json"; pxf_sync
grep -qx 'GN_SUBS=5' "$T/adm-env" && grep -qx 'GN_KEEP=gnnotfall' "$T/adm-env" && grep -qx 'GN_PREV=\[\]' "$T/adm-env" && grep -q 'sso-admin.php subs --dienst=pixelfed' "$ARGV"
t $(( $? == 0 )) "Abgleich: RootAdmin ∩ Zugang (erlaubt, nicht gesperrt) → nur sub 5 (9 + 8 gesperrt, 7 kein RootAdmin)"
[ "$(stat -c %a "$CONF_DIR/sso-admin-pixelfed.json")" = 600 ] && grep -q '"granted":\["5"\]' "$CONF_DIR/sso-admin-pixelfed.json" && grep -q '"granted":\["5"\]' "$T/ssolog" && has "$OUT" 'OK Pixelfed-Admin für RootAdmin: 1 Admin\(s\) .* 1 vergeben'
t $(( $? == 0 )) "Stand 0600 (wie Panel/Mastodon), Protokoll der Webseite, Meldung"
ADM_OUT='GNSYNC={"managed":[12],"granted":[],"revoked":[],"admins":["5"]}'; : > "$OUT"; pxf_sync; grep -qx 'GN_PREV=\[12\]' "$T/adm-env" && ! has "$OUT" 'Admin für RootAdmin'; t $(( $? == 0 )) "zweiter Lauf: vergebene Liste geht mit, ohne Änderung keine Meldung (alle 10 min still)"
cp "$CONF_DIR/sso-admin-pixelfed.json" "$T/adm.bak"; ADM_OUT='kaputt'; : > "$OUT"; pxf_sync; cmp -s "$CONF_DIR/sso-admin-pixelfed.json" "$T/adm.bak" && has "$OUT" 'WARN Pixelfed-Admin für RootAdmin: Abgleich fehlgeschlagen'; t $(( $? == 0 )) "kaputte Antwort → Stand unverändert, Warnung"
SSO_SUBS='nicht json'; : > "$T/adm-env"; : > "$OUT"; pxf_sync; [ ! -s "$T/adm-env" ] && has "$OUT" 'Webseite nicht erreichbar'; t $(( $? == 0 )) "RootAdmin-Liste nicht lesbar → kein Abgleich (nichts entzogen)"
SSO_SUBS='{"subs":{"anna":"5"}}'; ADM_OUT='GNSYNC={"managed":[12],"granted":[],"revoked":[],"admins":["5"]}'

# ---- Föderation an: IFTAS-Sperrliste (wiederverwendet aus dem Mastodon-Modul)
mstdn_iftas_fetch() { echo "fetch-iftas $1" >> "$LOG"; printf '#domain,#severity\nboese.example,suspend\n' > "$2"; }
mstdn_py() { [ "$1" = ifcsv ] && echo '[{"d":"boese.example","s":"suspend","m":0,"r":0,"o":0,"c":""}]'; }
: > "$LOG"; rm -f "$T/iftas.in"; ( PXF_FED=0; pxf_iftas ); [ ! -e "$T/iftas.in" ] && ! has "$LOG" fetch-iftas; t $(( $? == 0 )) "Föderation aus → keine Sperrliste geladen"
: > "$OUT"; ( PXF_FED=1; pxf_iftas ) ; python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["list"][0]["d"]=="boese.example" and d["managed"]==[]' "$T/iftas.in" \
    && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["managed"]==["boese.example"] and d["last"]>0' "$PXF_HOME/iftas.json" && [ "$(stat -c %a "$PXF_HOME/iftas.json")" = 600 ]
t $(( $? == 0 )) "M5: Föderation an → IFTAS-Liste (über stdin) an Pixelfed, selbst gesetzte Sperren gemerkt"
: > "$LOG"; ( PXF_FED=1; pxf_iftas ); ! has "$LOG" fetch-iftas; t $(( $? == 0 )) "Sperrliste höchstens einmal am Tag"
php -r 'preg_match("/PXF_IFTAS_PHP=\x27(.*?)\x27\n/s", file_get_contents($argv[1]), $m); file_put_contents($argv[2], "<?php " . $m[1]);' "$MOD" "$T/if.php" && php -l "$T/if.php" >/dev/null; t $(( $? == 0 )) "Sperrlisten-PHP ist gültiges PHP"

# ---- H1: keine Kindprozesse mit geerbter globaler Sperre (fd 200) oder eigener Sperre (fd 9)
[ ! -s "$T/fd200.log" ]; t $(( $? == 0 )) "H1: kein Aufruf als pixelfed/Web-Benutzer erbt fd 200 oder fd 9 $(head -c 300 "$T/fd200.log" 2>/dev/null)"
grep -c 'setsid -w runuser' "$MOD" | grep -qx '[4-9]'; t $(( $? == 0 )) "L2: runuser-Aufrufe in eigener Sitzung (setsid -w)"
! grep -nE 'runuser' "$MOD" | grep -v 'setsid -w runuser' | grep -v '^[0-9]*:#' | grep -q .; t $(( $? == 0 )) "H1/L2: jeder runuser-Aufruf über die Helfer (200>&-, setsid)"

# ---- N2/N3: eigene Sperre nicht an Dienste vererben; Einschalten nur unter der Sperre und nie bei Not-Aus/gescheiterter Rücknahme; remove nimmt die Sperre
grep -q '{ svc reload nginx 2>/dev/null || svc restart nginx; } 9>&-' "$MOD" && grep -q '{ svc reload "$fpm" 2>/dev/null || svc restart "$fpm"; } 9>&-' "$MOD"; t $(( $? == 0 )) "N2: nginx-/FPM-Neustart ohne fd 9"
[ "$(grep -c 'pxf_mit_sperre pxf_bringup' "$MOD")" = 3 ] && grep -q '^pxf_bringup() { pxf_held && return 0;' "$MOD" && ! grep -nE 'pxf_artisan up' "$MOD" | grep -vE 'pxf_bringup|wache_apply|war" = 1' | grep -q .
t $(( $? == 0 )) "N3: install/update schalten nur über pxf_bringup (unter Sperre, prüft pxf_held) ein"
grep -q 'exec 9>"$PXF_LOCK"; flock -w 120 9 || die' "$MOD"; t $(( $? == 0 )) "N3: remove nimmt die eigene Sperre"

# ---- Handbackup: geprüft, verschlüsselt, Aufbewahrung
echo 'age1testschluessel' > "$BACKUP_RECIPIENTS"; chmod 644 "$BACKUP_RECIPIENTS"
touch -d '40 days ago' "$PXF_BACKUPS/pixelfed-20200101-000000.tar.age"; : > "$LOG"; : > "$OUT"
( set -e; pxf_backup_now ) >/dev/null 2>&1; is "$?" "0" "Handbackup läuft $(grep DIE "$OUT")"
B=$(ls -t "$PXF_BACKUPS"/pixelfed-*.tar.age | head -1)
[ -n "$B" ] && head -1 "$B" | grep -qx AGE-VERSCHLUESSELT && [ "$(stat -c %a "$B")" = 600 ] && has "$LOG" "^age -R $BACKUP_RECIPIENTS" && [ ! -e "$PXF_BACKUPS/pixelfed-20200101-000000.tar.age" ] && ! ls -d "$PXF_BACKUPS"/.pixelfed-* >/dev/null 2>&1
t $(( $? == 0 )) "M4: Handbackup mit age-Empfängern verschlüsselt (0600), alte nach BACKUP_KEEP_DAYS gelöscht, Arbeitsordner weg"
n0=$(ls "$PXF_BACKUPS"/pixelfed-*.tar* | wc -l); date() { [ "${1:-}" = +%Y%m%d-%H%M%S ] && { echo 20991231-235959; return; }; command date "$@"; }
( set -e; pxf_backup_now; pxf_backup_now ) >/dev/null 2>&1; unset -f date
t $(( $(ls "$PXF_BACKUPS"/pixelfed-*.tar* | wc -l) == n0 + 2 )) "zwei Backups in derselben Sekunde: zwei Dateien, nichts überschrieben"
rm -f "$PXF_BACKUPS"/pixelfed-20991231-235959*
MYSQLDUMP_FAIL=1; : > "$OUT"; ( set -e; pxf_backup_now ) >/dev/null 2>&1; is "$?" "1" "H2: Hook meldet Fehler → Handbackup scheitert"; MYSQLDUMP_FAIL=0
chmod 666 "$BACKUP_RECIPIENTS"; : > "$OUT"; ( set -e; pxf_backup_now ) >/dev/null 2>&1; has "$OUT" 'unverschlüsselt'; t $(( $? == 0 )) "M4: für andere schreibbare Empfängerdatei wird nicht benutzt (Warnung)"; chmod 644 "$BACKUP_RECIPIENTS"

# ---- L1: Protokoll nur als pixelfed gelesen, Steuerzeichen entfernt
mkdir -p "$PXF_DIR/storage/logs"; printf 'zeile1\033[31mrot\001\n' > "$PXF_DIR/storage/logs/laravel.log"; journalctl() { :; }
ARGS=(logs); cmd_pixelfed > "$T/logs.out" 2>&1; grep -q 'zeile1\[31mrot' "$T/logs.out" && ! grep -q $'\033' "$T/logs.out" && grep -q "sh -c f=\$(ls -t" "$ARGV"
t $(( $? == 0 )) "L1: logs als pixelfed (pxf_as) gelesen, Steuerzeichen gefiltert"
unset -f journalctl

# ---- lokales Passwort (#64): ghostnode pixelfed passwort NAME – zweimal unsichtbar, nur über stdin an PHP, Mindestlänge 12, Protokoll ohne Passwort
PW='Sehr-Geheim-Pw-4711'; PW_OUT='GNPW=ok 12'; logger() { echo "logger $*" >> "$T/syslog"; }
: > "$OUT"; ( ARGS=(passwort anna); cmd_pixelfed ) </dev/null >/dev/null 2>&1; has "$OUT" 'DIE Passwort nur im Terminal'; t $(( $? == 0 )) "passwort: ohne Terminal abgelehnt (keine Pipe/Skript)"
pxf_tty() { return 0; }
: > "$OUT"; : > "$ARGV"; : > "$T/pw-stdin"; : > "$T/syslog"; rm -f "$T/pw-env"
( ARGS=(passwort @anna); cmd_pixelfed ) <<<"$PW"$'\n'"$PW" > "$T/pw-screen" 2>&1
[ "$(cat "$T/pw-stdin")" = "$PW" ] && grep -qx 'GN_NAME=anna' "$T/pw-env" && has "$OUT" 'OK Pixelfed: Passwort für @anna gesetzt' && has "$PXF_LOG" 'passwort: lokales Passwort für @anna \(Konto 12\) von root gesetzt' && has "$T/syslog" '^logger -p auth.notice -t ghostnode-pixelfed'
t $(( $? == 0 )) "passwort: Passwort nur über stdin an PHP, Konto über den Namen, Protokoll-Zeile (Datei + syslog)"
! grep -qF "$PW" "$ARGV" "$OUT" "$LOG" "$PXF_LOG" "$T/pw-screen" "$T/syslog" "$T/pw-env"; t $(( $? == 0 )) "passwort: nie in argv, Umgebung, Ausgabe oder Protokoll"
: > "$T/pw-stdin"; : > "$OUT"; ( ARGS=(passwort anna); cmd_pixelfed ) <<<"$PW"$'\n'"anders-${PW}" >/dev/null 2>&1; has "$OUT" 'DIE Die beiden Eingaben sind verschieden' && [ ! -s "$T/pw-stdin" ]; t $(( $? == 0 )) "passwort: zwei verschiedene Eingaben → nichts geändert"
: > "$OUT"; ( ARGS=(passwort anna); cmd_pixelfed ) <<<$'kurz-123\nkurz-123' >/dev/null 2>&1; has "$OUT" 'DIE Zu kurz \(mindestens 12 Zeichen\)' && [ ! -s "$T/pw-stdin" ]; t $(( $? == 0 )) "passwort: unter 12 Zeichen → abgelehnt, PHP nicht aufgerufen"
: > "$OUT"; PW_OUT='GNPW=nouser'; ( ARGS=(passwort niemand); cmd_pixelfed ) <<<"$PW"$'\n'"$PW" >/dev/null 2>&1; has "$OUT" 'DIE Kein Konto @niemand'; t $(( $? == 0 )) "passwort: unbekanntes Konto → klare Meldung"; PW_OUT='GNPW=ok 12'
: > "$OUT"; ( ARGS=(passwort 'a b;rm'); cmd_pixelfed ) </dev/null >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode pixelfed passwort NAME'; t $(( $? == 0 )) "passwort: ungültiger Name → Aufruf-Hinweis"
cat > "$T/pwstub.php" <<'PHP'
<?php
namespace Illuminate\Support\Facades { class Hash { public static function make($p) { return 'HASH(' . strlen($p) . ')'; } } }
namespace App\Models { class GnQ { public function __construct(public array $i) {} public function first() { return $this->i[0] ?? null; } }
    class User { public $id; public $username; public $password = 'alt'; public static array $all = []; public static function where($k, $v) { return new GnQ(array_values(array_filter(self::$all, fn($u) => $u->$k === $v))); } public function save() { echo "SAVE ", $this->username, "=", $this->password, "\n"; } } }
namespace { $u = new App\Models\User; $u->id = 12; $u->username = 'anna'; App\Models\User::$all[] = $u; eval(file_get_contents($argv[1])); }
PHP
printf '%s' "$PXF_PASSWORT_PHP" > "$T/pwcode.php"
o1=$(printf '%s\n' "$PW" | GN_NAME=anna php "$T/pwstub.php" "$T/pwcode.php"); o2=$(printf 'kurz\n' | GN_NAME=anna php "$T/pwstub.php" "$T/pwcode.php"); o3=$(printf '%s\n' "$PW" | GN_NAME=Anna php "$T/pwstub.php" "$T/pwcode.php")
grep -qx 'SAVE anna=HASH(19)' <<<"$o1" && grep -qx 'GNPW=ok 12' <<<"$o1" && grep -qx 'GNPW=kurz' <<<"$o2" && ! grep -q SAVE <<<"$o2$o3" && grep -qx 'GNPW=nouser' <<<"$o3"
t $(( $? == 0 )) "passwort (PHP): Hash über App\\\\Models\\\\User, Zeilenende nicht im Passwort, kurz/unbekannt → nichts gespeichert"
unset -f pxf_tty logger; eval "pxf_tty() { [ -t 0 ]; }"

# ---- Status, Befehle
ARGS=(status); cmd_pixelfed > "$T/st" 2>&1; grep -q 'https://pixel.gn.example' "$T/st" && grep -q 'Registrierung: aus' "$T/st" && ! grep -qE "$SECRETS_RX" "$T/st"; t $(( $? == 0 )) "status: Adresse, Registrierung aus, keine Geheimnisse"
ARGS=(quatsch); ( cmd_pixelfed ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode pixelfed \[status\|install'; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
: > "$OUT"; ARGS=(install --video-mb=900); ( set -e; pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'DIE --video-mb=0…500'; t $(( $? == 0 )) "ungültige Upload-Grenze abgelehnt"
: > "$OUT"; ARGS=(install --domain=gn.example); ( PXF_CONF=$T/nicht-da.conf; pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'DIE Ungültige Adresse'; t $(( $? == 0 )) "Hauptdomain als Adresse abgelehnt"
: > "$OUT"; ( PXF_CONF=$T/nicht-da2.conf; ARGS=(install); mkdir -p "$T/fremd"; : > "$T/fremd/x"; PXF_DIR=$T/fremd; PXF_HOME=$T/fremdhome; pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'nicht von diesem Script eingerichtet'; t $(( $? == 0 )) "fremder Ordner wird nie überschrieben"

# ---- Entfernen: Daten bleiben, außer ausdrücklich --daten-loeschen (dann nur nach eigenem, geprüftem Pixelfed-Backup)
YES=1; : > "$LOG"; : > "$T/mysql.in"; ARGS=(remove); ( set -e; pxf_remove ) >/dev/null 2>&1
[ -d "$PXF_DIR" ] && [ -f "$PXF_ENV" ] && [ ! -f "$PXF_CONF" ] && ! has "$LOG" 'DROP DATABASE' && has "$LOG" '^oidc remove' && [ ! -e "$PXF_NGINX_DIR/sites-enabled/ghostnode-pixelfed.conf" ] && [ ! -e "$CONF_DIR/backup.d/pixelfed.sh" ] && [ ! -e "$PXF_UNIT_DIR/ghostnode-pixelfed-horizon.service" ]
t $(( $? == 0 )) "remove: Dienste/nginx/Hook/OIDC-App weg – Code, Medien, Datenbank, Zugang bleiben"
rm -f "$PXF_CONF".entfernt-*; : > "$LOG"; : > "$OUT"; ARGS=(install); ( set -e; pxf_install neu ) >/dev/null 2>&1; is "$?" "0" "nach remove (Daten behalten) wieder einschalten $(grep DIE "$OUT")"
[ "$(pxf_env_get PXF_DB_PASS)" = "$DBPW" ] && ! has "$LOG" 'artisan (key:generate|passport:keys)' && [ -f "$PXF_CONF" ]; t $(( $? == 0 )) "wieder eingeschaltet: gleicher Datenbank-Zugang, APP_KEY + OAuth-Schlüssel bleiben"
MYSQLDUMP_FAIL=1; : > "$LOG"; : > "$OUT"; ARGS=(remove --daten-loeschen); ( set -e; pxf_remove ) >/dev/null 2>&1
[ -d "$PXF_DIR" ] && [ -f "$PXF_CONF" ] && ! has "$LOG" 'DROP DATABASE' && has "$OUT" 'Pixelfed-Backup fehlgeschlagen – NICHTS entfernt'; t $(( $? == 0 )) "H2: --daten-loeschen und eigenes Backup scheitert → nichts entfernt, nichts gelöscht"
MYSQLDUMP_FAIL=0; : > "$LOG"; : > "$OUT"; n0=$(ls "$PXF_BACKUPS"/pixelfed-*.tar* | wc -l); ( set -e; pxf_remove ) >/dev/null 2>&1
[ ! -d "$PXF_DIR" ] && [ ! -f "$PXF_ENV" ] && has "$LOG" "DROP DATABASE IF EXISTS \`pixelfed\`" && [ "$(ls "$PXF_BACKUPS"/pixelfed-*.tar* | wc -l)" -gt "$n0" ] && has "$OUT" 'Letztes geprüftes Backup: .*pixelfed-.*nach 14 Tagen \(BACKUP_KEEP_DAYS\) gelöscht'
t $(( $? == 0 )) "H2: --daten-loeschen: erst eigenes geprüftes Backup (neue Datei), dann Datenbank + Ordner gelöscht"
YES=0; mv "$PXF_CONF".entfernt-* "$PXF_CONF" 2>/dev/null; ( set -e; pxf_remove < /dev/null ) >/dev/null 2>&1; [ -f "$PXF_CONF" ]; t $(( $? == 0 )) "remove ohne --yes und ohne Terminal → abgebrochen"

echo "pixelfed_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" -eq 0 ]
