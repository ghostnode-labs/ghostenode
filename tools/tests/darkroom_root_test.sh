#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-darkroom“ (🔞 zweite Pixelfed-Instanz auf darkroom.<domain>, server/module/68-darkroom.sh) – nur Mocks: kein apt,
# kein git-Netz, keine MariaDB, kein echtes Pixelfed, kein systemd. Prüft: Tor (auth_request) vor JEDEM Ort im nginx-Block (auch Medien),
# Ausnahmen nur die Tor-Pfade, echter „nginx -t“ in einem Wegwerf-Ordner, Föderation/Registrierung/Mail aus, eigene Namen (nichts von
# pixel.<domain> wird berührt), Tor-Schlüssel (0640, nie in argv/Ausgaben), fail closed ohne Webseite/auth_request/Werkzeug, Not-Aus → Wartung,
# Abgleich, Backup nur verschlüsselt, Entfernen. Aufruf: bash tools/tests/darkroom_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); [ -n "${KEEP:-}" ] || trap 'rm -rf "$T"' EXIT; [ -n "${KEEP:-}" ] && echo "T=$T"
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
MOD="$HERE/../../server/module/68-darkroom.sh"
eval "$(root_func conf_source_ok)"
PASS=0; FAILN=0
t() { [ -n "${VERBOSE:-}" ] && echo "· $2"; if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

# ---- Einbindung ins Root-Script
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 68-darkroom.sh)"
grep -q '^gn_modul_ok 68-darkroom.sh && \. "\$GN_MOD_DIR/68-darkroom.sh"   # gn-darkroom$' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
grep -qE '^    darkroom\) \[ -f "\$CONF" \] \|\| die .*cmd_darkroom ;;' "$RSRC"; t $(( $? == 0 )) "Befehl „ghostnode darkroom“ (nur nach ghostnode install)"
grep -qE 'if dr_installed; then dr_run pxf_install "\$\{UPD_STAND:-pflege\}" \|\| warn' "$RSRC"; t $(( $? == 0 )) "„ghostnode update“ pflegt den Darkroom (Modus pflege, eigene Subshell)"
grep -qE '\[ "\$CMD" = darkroom \] && continue' "$RSRC"; t $(( $? == 0 )) "Optionen von „darkroom“ werden durchgereicht"
grep -q 'darkroom) case "$sub" in wache) return 0' "$HERE/../../server/lib/30-sperre.sh"; t $(( $? == 0 )) "Not-Aus-Wache nimmt nie die globale Sperre"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'darkroom \[status|install|update \[--domain=darkroom.D\]' <<<"$HELP" && grep -q '🔞 Darkroom: zweite Pixelfed-Instanz' <<<"$HELP" && grep -q -- '--registrierung=aus|pruefung|offen\] \[--sperre=hart|weich\]' <<<"$HELP"
t $(( $? == 0 )) "Hilfe nennt den Befehl (mit --sperre und --registrierung=offen)"

# ---- Umgebung (Mocks) – wie pixelfed_root_test.sh, aber mit eigenen Pfaden der zweiten Instanz
eval "$(grep -E '^PXF_(VERSION|COMMIT|REPO|COMPOSER_VERSION|COMPOSER_SHA256|PHP|PHP_MIN|PHP_MIN_AB)=' "$HERE/../../server/module/66-pixelfed.sh")"
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
PXF_BIN=$T/bin; PXF_UNIT_DIR=$T/systemd; PXF_NGINX_DIR=$T/nginx; PXF_LE_LIVE=$T/le; PXF_PHP_ETC=$T/php; PXF_PHP_BIN_DIR=$T/usrbin; PXF_SAFETY=$T/state/safety.json
PXF_BACKUPS=$T/backups; PXF_BACKUP_BIN=$T/ghostnode-backup; PXF_GHOSTNODE_BIN=/usr/local/bin/ghostnode
DR_DIR=$T/www/darkroom; DR_HOMEDIR=$T/lib/darkroom; DR_STATE=$T/state/darkroom.json; DR_LOG=$T/darkroom.log; DR_CRON=$T/cron.d/ghostnode-darkroom; DR_STRIP_DIR=$T/strip; DR_STRIP_EVERY=110   # 🔞 GhostStrip-Export nur im Wegwerf-Ordner
DR_KV_RUN=$T/run/dkv; DR_LOCK=$T/darkroom.lock; DR_WEB_SOCK=$T/web.sock
printf '#!/bin/sh\n# backup.d\n' > "$T/ghostnode-backup"; chmod 755 "$T/ghostnode-backup"; mkdir -p "$T/state" "$T/cron.d" "$T/usrbin" "$T/web/tools" "$T/web/inc/modules" "$PXF_BACKUPS"; : > "$DR_WEB_SOCK"
eval "$(root_block pixelfed)"
eval "$(root_block darkroom)"
declare -F dr_ctx dr_run dr_nginx_text dr_dotenv_plain dr_backup_hook_text dr_tor_env cmd_darkroom pxf_install >/dev/null; t $(( $? == 0 )) "gn-darkroom-Block gefunden (nutzt gn-pixelfed)"
OUT=$T/out.log; ARGV=$T/argv.log; LOG=$T/act.log; : > "$OUT"; : > "$ARGV"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; step() { echo "STEP $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
DOMAIN=gn.example; LE_EMAIL=admin@gn.example; NO_TLS=0; FRONT=nginx; HAS_SYSTEMD=1; YES=0; ID=debian; TZ_NAME=Europe/Berlin
APP_USER=ghostnode; WEB_DIR=$T/web
for f in darkroom-gate.php tools/darkroom-tor.php tools/darkroom-oidc.php inc/modules/darkroom.php tools/pixelfed-oidc.php; do : > "$WEB_DIR/$f"; done
WANT="web cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
RC=0; rand() { RC=$((RC + 1)); printf 'Zz%02dGeheim%s' "$RC" "$(printf '%0200d' "$RC")" | cut -c1-"${1:-32}"; }
php_ver() { echo 8.2; }
install_quiet() { echo "apt $*" >> "$LOG"; local p; for p in "$@"; do : > "$T/pkg-$p"; done; }
APT=" php8.4-fpm:8.4.16 valkey-server:8.0.2 "; apt-cache() { local pk=${2:-} v; v=$(tr ' ' '\n' <<<"$APT" | sed -n "s/^$pk://p"); echo "  Candidate: ${v:-(none)}"; }
dpkg() { [ "${1:-}" = -s ] && [ -e "$T/pkg-$2" ]; }
svc() { echo "svc $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; return 0; }
ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }
useradd() { echo "useradd $*" >> "$LOG"; : > "$T/user-made-${*: -1}"; }
id() { case "${1:-}" in -u) if [ -n "${2:-}" ]; then [ -e "$T/user-made-$2" ] && echo 991 || return 1; else command id -u; fi ;; *) command id "$@" ;; esac; }
chown() { :; }
install() { local a=() mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    if [ "${#a[@]}" = 2 ] && [ -f "${a[0]}" ]; then cp "${a[0]}" "${a[1]}"; return; fi
    local m; for m in "${a[@]}"; do mkdir -p "$m"; done; }
nginx() { echo "nginx $*" >> "$LOG"; if [ "${1:-}" = -V ]; then echo "nginx version: nginx/1.24.0"; [ "${NGINX_NO_AUTHREQ:-0}" = 1 ] && echo "configure arguments: --with-http_ssl_module" || echo "configure arguments: --with-http_ssl_module --with-http_auth_request_module"; return 0; fi
    [ "${NGINX_FAIL:-0}" = 1 ] && { echo "nginx: [emerg] Testfehler" >&2; return 1; }; return 0; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
dns_ok() { return 0; }; public_ip() { echo 203.0.113.7; }
certbot() { echo "certbot $*" >> "$LOG"; return 0; }
gn_path_traverse() { :; }
setsid() { [ "${1:-}" = -w ] && shift; "$@"; }
pel_php_repo() { :; }
run_backup() { echo "run_backup" >> "$LOG"; return 0; }
pf_enabled() { [ "${PF_ON:-0}" = 1 ]; }
mysql() { echo "mysql $*" >> "$LOG"; case " $* " in *" -e "*) return 0 ;; esac; cat >> "$T/mysql.in"; return 0; }
mysqldump() { echo "mysqldump $*" >> "$LOG"; [ "${MYSQLDUMP_FAIL:-0}" = 1 ] && return 1; echo "-- dump $*"; }
age() { local o="" r=""; while [ $# -gt 0 ]; do case "$1" in -R) r=$2; shift 2 ;; -o) o=$2; shift 2 ;; *) shift ;; esac; done; echo "age -R $r" >> "$LOG"; { echo "AGE-VERSCHLUESSELT"; cat; } > "$o"; }
BACKUP_RECIPIENTS=$T/rcpt/backup-recipients.txt; BACKUP_CONF=$T/etc/backup.conf; echo "BACKUP_KEEP_DAYS='14'" > "$BACKUP_CONF"; mkdir -p "$T/rcpt"; chmod 755 "$T/rcpt"
curl() { local o=""; while [ $# -gt 0 ]; do [ "$1" = -o ] && { o=$2; shift; }; shift; done; [ -n "$o" ] && [ "$o" != /dev/null ] && printf 'composer-phar' > "$o"; echo "${CURL_OUT:-302 https://gn.example/darkroom-gate.php?r=%2F}"; return 0; }
printf '#!/bin/sh\n[ "$1" = -r ] && { cat "'"$T"'/phpver" 2>/dev/null || echo 8.5.12; exit 0; }\necho "[PHP Modules]"; for m in bcmath ctype curl exif gd iconv intl json mbstring openssl redis tokenizer xml zip pdo_mysql; do echo $m; done\n' > "$PXF_PHP_BIN_DIR/php8.4"; chmod 755 "$PXF_PHP_BIN_DIR/php8.4"
PXF_COMPOSER_SHA256=$(printf 'composer-phar' | sha256sum | cut -c1-64)
exec 200>"$T/globale.sperre"
TAG_COMMIT=$PXF_COMMIT; PANIK=false; SUBS='["5","7"]'; GESPERRT='["9","11"]'; SYNC_OUT='GNSYNC={"off":2,"hard":2,"on":0,"ueber":0,"mine":[12,13]}'
runuser() {
    while [ $# -gt 0 ] && [ "$1" != -- ]; do shift; done; shift
    echo "$*" >> "$ARGV"
    ( if [ "${1:-}" = env ]; then shift; [ "${1:-}" = -i ] && shift; while [[ "${1:-}" == *=* ]]; do export "${1?}"; shift; done; fi
      [ "${1:-}" = timeout ] && shift 2
      case "${1:-}" in
        git) shift; local d=""; while [ $# -gt 0 ]; do case "$1" in -C) d=$2; shift 2 ;; -c) shift 2 ;; *) break ;; esac; done
             case "$1 ${2:-}" in
               "init -q") mkdir -p "$d/.git" ;; "remote add") echo "$4" > "$d/.git/origin" ;; "remote get-url") cat "$d/.git/origin" ;;
               "fetch -q") echo "fetch ${*: -1}" >> "$LOG" ;; "rev-parse refs/tags/"*) echo "$TAG_COMMIT" ;; "rev-parse HEAD") cat "$d/.git/HEAD_C" 2>/dev/null || return 1 ;;
               "checkout -q") echo "${*: -1}" > "$d/.git/HEAD_C"; echo "checkout ${*: -1}" >> "$LOG"; mkdir -p "$d/public" "$d/storage/framework" "$d/storage/app/public"; : > "$d/artisan" ;;
               *) return 1 ;; esac ;;
        php) shift
             case "${1:-}" in
               artisan) echo "artisan ${*:2}" >> "$LOG"
                   case "${2:-}" in down) : > storage/framework/down ;; up) rm -f storage/framework/down ;; passport:keys) : > storage/oauth-private.key ;;
                     key:generate) grep -q '^APP_KEY=' .env && sed -i 's/^APP_KEY=.*/APP_KEY=base64:ZnJlbWQ=/' .env ;; esac ;;
               */composer) echo "composer ${*:2}" >> "$LOG" ;;
               -r) case "$2" in
                     *GNSET*) env | grep '^GN_' > "$T/set-env"; echo "GNSET=ok" ;;
                     *GNCSS*) cat > "$T/css-stdin"; echo "GNCSS=ok" ;;
                     *GNADMIN*) if [ -e "$T/admin-made" ]; then echo "GNADMIN=1"; else echo "GNADMIN=0"; fi ;;
                     *GNOK*) cat > "$T/admin-stdin"; echo "GNOK=1"; : > "$T/admin-made" ;;
                     *GNPW*) cat > "$T/pw-stdin"; env | grep '^GN_' > "$T/pw-env"; echo "GNPW=ok 21" ;;
                     *'"admins" =>'*) env | grep '^GN_' > "$T/adm-env"; echo "$ADM_OUT" ;;
                     *GNSYNC*) env | grep '^GN_' > "$T/sync-env"; echo "$SYNC_OUT" ;;
                   esac ;;
               *sso-admin.php) echo "sso-admin.php ${*:2}" >> "$ARGV"; case "$2" in subs) cat >/dev/null; echo "$SSO_SUBS" ;; log) cat > "$T/ssolog" ;; esac ;;
               *darkroom-oidc.php) case "$2" in
                     ensure) echo "droidc ${*:2}" >> "$LOG"; if [[ " $* " == *" --rotate "* ]]; then echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"gns_0123456789abcdef0123456789abcdef0123456789abcdef","created":true}'
                             else echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"","created":false}'; fi ;;
                     zustand) echo "{\"v\":1,\"panik\":$PANIK,\"wartung\":false}" ;;
                     sperre) echo "droidc sperre ${*:3}" >> "$LOG"; [ "${SPERRE_FAIL:-0}" = 1 ] && return 1
                             case " $* " in *" --modus=weich "*) echo weich > "$T/sperre" ;; *" --modus=hart "*) echo hart > "$T/sperre" ;; esac
                             echo "{\"v\":1,\"sperre\":\"$(cat "$T/sperre" 2>/dev/null || echo hart)\",\"geaendert\":false}" ;;
                     liste) echo "droidc liste" >> "$LOG"; echo "{\"v\":1,\"ok\":true,\"subs\":$SUBS,\"gesperrt\":$GESPERRT}" ;;
                     remove) echo '{"removed":true}'; echo "droidc remove" >> "$LOG" ;;
                   esac ;;
               *pixelfed-oidc.php) echo "FALSCHES WERKZEUG $*" >> "$LOG" ;;
             esac ;;
        *) "$@" ;;
      esac )
}

# ---- Texte der 18+-Instanz
NG1=$T/ng1; NG0=$T/ng0; NGN=$T/ngn; ENV1=$T/env1
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_NOTAUS=0; dr_nginx_text 1 > "$NG1"; dr_nginx_text 0 > "$NG0"; PXF_NOTAUS=1; dr_nginx_text 1 > "$NGN" )
# Blöcke des HTTPS-Servers: je location ein Datensatz „Kopf|enthält auth_request off|liefert Inhalt“
awk '/^server \{/{s++} s==2' "$NG1" > "$T/ng443"
grep -c '^    auth_request /_gn_tor/pruefen;$' "$T/ng443" | grep -qx 1; t $(( $? == 0 )) "Tor auf Server-Ebene: genau ein „auth_request /_gn_tor/pruefen“ (gilt für jeden Ort)"
has "$T/ng443" '^    error_page 401 = @gn_tor_anmelden;$' && has "$T/ng443" '^    error_page 403 = @gn_tor_verweigert;$'; t $(( $? == 0 )) "401 → Anmeldung über die Webseite, 403 → Kein Zugang"
awk '/^    location /{loc=$0; buf=""; d=0} loc!=""{buf=buf"\n"$0; d+=gsub(/\{/,"{"); d-=gsub(/\}/,"}"); if (d<=0) {print loc "\t" (buf ~ /auth_request off/ ? "OFF" : "on"); loc=""}}' "$T/ng443" > "$T/locs"
OFFS=$(grep -c 'OFF$' "$T/locs"); BAD=$(grep 'OFF$' "$T/locs" | grep -vE '^    location (= /_gn_tor/(pruefen|einlass|abmelden)|@gn_tor_(anmelden|verweigert)) ' || true)
[ "$OFFS" = 5 ] && [ -z "$BAD" ]; t $(( $? == 0 )) "Ausnahmen vom Tor NUR die fünf Tor-Orte (gefunden: $OFFS) $BAD"
[ "$(grep -c 'auth_request off' "$T/ng443")" = 5 ]; t $(( $? == 0 )) "kein weiteres „auth_request off“ im Block"
grep -E '^    location (/ |~ \\\.php|= /favicon|= /robots|~ /\\\.)' "$T/locs" | grep -q OFF; t $(( $? != 0 )) "Seiten, PHP, Medien/statische Dateien (try_files), favicon, robots, Punkt-Dateien: alle hinter dem Tor"
! grep -qE '^\s*(alias|proxy_pass)\b' "$T/ng443" && [ "$(grep -c '^\s*root ' "$T/ng443")" = 1 ]; t $(( $? == 0 )) "keine weiteren Datei-Wurzeln/Weiterleitungen am Tor vorbei (nur root public/ der Instanz)"
has "$T/ng443" "fastcgi_param SCRIPT_FILENAME $WEB_DIR/tools/darkroom-tor.php;" && [ "$(grep -c "fastcgi_pass unix:$DR_WEB_SOCK;" "$T/ng443")" = 4 ] && [ "$(grep -c 'fastcgi_pass unix:/run/php/darkroom.sock;' "$T/ng443")" = 1 ]
t $(( $? == 0 )) "Tor läuft im Pool der Webseite (4 Orte), Pixelfed nur im eigenen Pool darkroom.sock"
for a in pruefen einlass abmelden start; do has "$T/ng443" "fastcgi_param GN_DARKROOM_TOR $a;" || t 0 "Tor-Aktion $a fehlt"; done; t 1 "Tor-Aktionen fest von nginx gesetzt (pruefen, einlass, abmelden, start)"
awk '/location = \/_gn_tor\/pruefen/{f=1} f&&/internal;/{print "ok"; exit} f&&/^    }/{exit}' "$T/ng443" | grep -q ok; t $(( $? == 0 )) "Prüf-Ort ist intern (von außen nicht aufrufbar)"
awk '/location = \/_gn_tor\/einlass/{f=1} f&&/access_log off;/{print "ok"; exit} f&&/^    }/{exit}' "$T/ng443" | grep -q ok; t $(( $? == 0 )) "Einlass-Ort ohne Zugriffsprotokoll (Ticket im Link landet nie im Log)"
has "$T/ng443" 'add_header X-Robots-Tag "noindex, nofollow, noarchive, noimageindex, nosnippet" always;' && has "$T/ng443" 'Strict-Transport-Security'; t $(( $? == 0 )) "noindex auf jeder Antwort, HSTS"
has "$T/ng443" 'location = /register \{ try_files /_gn_gesperrt =404; \}' && has "$T/ng443" 'location \^~ /auth/sign_up \{ try_files /_gn_gesperrt =404; \}' && has "$T/ng443" 'if \(\$uri != /index\.php\) \{ return 404; \}'; t $(( $? == 0 )) "wie Pixelfed: keine Registrierung, nur index.php"
# „return“ läuft in nginx VOR auth_request (rewrite- vor access-Phase) – darf im Darkroom nur in den Tor-Orten und im Not-Aus-Block stehen
BADRET=$(grep -n 'return ' "$T/ng443" | grep -v 'if (\$uri != /index.php) { return 404; }' | grep -v 'location @gn_tor_verweigert' || true)
[ -z "$BADRET" ]; t $(( $? == 0 )) "kein „return“ am Tor vorbei (Registrierungs-/Passwort-Pfade sperren mit try_files nach der Prüfung) $BADRET"
awk '/^server \{/{s++} s==1' "$NG1" | grep -v acme-challenge | grep -qE 'fastcgi_pass|try_files|root /'; t $(( $? != 0 )) "Port 80: nur ACME + Umleitung auf HTTPS (kein Inhalt)"
grep -qE 'fastcgi_pass|try_files|listen 443' "$NG0"; t $(( $? != 0 )) "ohne Zertifikat: kein HTTPS-Block, kein Inhalt (503)"
has "$NGN" 'GN-PIXELFED-NOTAUS' && has "$NGN" 'return 503' && ! grep -qE 'fastcgi_pass|try_files' "$NGN"; t $(( $? == 0 )) "Not-Aus: alles 503, kein PHP, keine Dateien"
( PXF_HOST=pixel.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_PHPV=8.4; pxf_nginx_text 1 ) > "$T/pixel-ng"
! grep -q 'auth_request\|_gn_tor\|darkroom' "$T/pixel-ng" && has "$T/pixel-ng" 'fastcgi_pass unix:/run/php/pixelfed\.sock;'; t $(( $? == 0 )) "pixel.<domain> unverändert (kein Tor, eigener Pool – Werte außerhalb dr_ctx unberührt)"

# echter nginx -t mit dem erzeugten Block (Wegwerf-Ordner, selbst signiertes Zertifikat)
if command -v openssl >/dev/null && [ -x /usr/sbin/nginx ] && /usr/sbin/nginx -V 2>&1 | grep -q -- '--with-http_auth_request_module'; then
    N=$T/ngx; mkdir -p "$N/conf" "$N/logs" "$N/le/darkroom.gn.example" "$N/www/public" "$N/web/tools"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=darkroom.gn.example -keyout "$N/le/darkroom.gn.example/privkey.pem" -out "$N/le/darkroom.gn.example/fullchain.pem" >/dev/null 2>&1
    cp /etc/nginx/fastcgi_params "$N/conf/"
    ( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_NOTAUS=0; PXF_LE_LIVE=$N/le; PXF_DIR=$N/www; WEB_DIR=$N/web; DR_WEB_SOCK=$N/web.sock
      unset -f nginx_h2_listen nginx_h2_on; nginx_h2_listen() { :; }; nginx_h2_on() { :; }; dr_nginx_text 1 > "$N/conf/darkroom.conf"; PXF_NOTAUS=1; dr_nginx_text 1 > "$N/conf/notaus.conf" )
    for site in darkroom notaus; do
        printf 'pid %s/logs/nginx.pid;\nerror_log %s/logs/error.log;\nevents {}\nhttp {\n    access_log off;\n    include %s/conf/%s.conf;\n}\n' "$N" "$N" "$N" "$site" > "$N/conf/nginx-$site.conf"
        sed -i "s#/var/log/nginx/#$N/logs/#g; s#root /var/www/letsencrypt;#root $N/www;#" "$N/conf/$site.conf"
        out=$(/usr/sbin/nginx -t -p "$N" -c "$N/conf/nginx-$site.conf" 2>&1); rc=$?
        t $(( rc == 0 )) "echter „nginx -t“: Darkroom-Block ($site) gültig $( [ $rc = 0 ] || echo "$out" | tail -2)"
    done
    # echter nginx im Betrieb (Wegwerf-Ports): das Tor wird nachgebildet (Prüfung → kleiner Server, der immer 401 = keine Tor-Sitzung liefert,
    # Anmelden → 302 zur Webseite).
    # Ohne Tor-Sitzung muss JEDER Pfad – auch /register, /auth/sign_up, /password/…, /i/app-email-verify – zur Webseite umleiten (Registrierung aus UND pruefung)
    if [ "$(command id -u)" = 0 ] && command -v curl >/dev/null; then
        for reg in aus pruefung offen; do   # offen: nur mit Sperre weich wirksam – das Tor steht trotzdem vor /register usw.
            ( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_NOTAUS=0; PXF_LE_LIVE=$N/le; PXF_DIR=$N/www; WEB_DIR=$N/web; DR_WEB_SOCK=$N/web.sock
              PXF_REG=$reg; DR_SPERRE=weich; MC_ON=1; mcow_live() { [ "${MC_ON:-0}" = 1 ]; }; mcow_env_get() { echo NoReplyGeheim0123456789abcdefghijklmnopqrstuvwx; }
              unset -f nginx_h2_listen nginx_h2_on; nginx_h2_listen() { :; }; nginx_h2_on() { :; }; dr_nginx_text 1 ) \
              | awk -v sock="unix:$N/web.sock;" '/^    location = \/_gn_tor\/pruefen/{loc="p"} /^    location @gn_tor_anmelden/{loc="a"} /^    }/{loc=""}
                    index($0, "fastcgi_pass " sock) && loc=="p" { print "        proxy_pass http://127.0.0.1:18081;"; next }
                    index($0, "fastcgi_pass " sock) && loc=="a" { print "        return 302 https://gn.example/darkroom-gate.php?b=test;"; next } { print }' \
              | sed -e "s#/var/log/nginx/#$N/logs/#g; s#root /var/www/letsencrypt;#root $N/www;#; /listen \[::\]/d; s#listen 80;#listen 127.0.0.1:18080;#; s#listen 443 ssl#listen 127.0.0.1:18443 ssl#" > "$N/conf/run.conf"
            printf 'server { listen 127.0.0.1:18081; location / { return 401; } }\n' >> "$N/conf/run.conf"
            printf 'pid %s/logs/run.pid;\nerror_log %s/logs/run-error.log;\nevents {}\nhttp {\n    access_log off;\n    include %s/conf/run.conf;\n}\n' "$N" "$N" "$N" > "$N/conf/nginx-run.conf"
            if /usr/sbin/nginx -p "$N" -c "$N/conf/nginx-run.conf" 2>"$N/logs/start.err"; then
                bad=""
                # Review 2026-12-13: auch POST (Formulare), Schreibvarianten der Sperr-Orte, Mail-Links (E-Mail-Bestätigung, Antrag), OAuth/App-Registrierung
                for m in GET POST; do for p in / /login /register /register/ //register /REGISTER "/register;x" /auth/sign_up /auth/sign_up/confirm /auth/sign_up/concierge \
                         /auth/sign_up/resend-confirmation /password/reset /password/email /password/reset/abc /i/confirm-email/a/b /i/app-email-verify /api/v1.1/auth/iarpfc \
                         /api/v1/apps /oauth/token /oauth/authorize /storage/m/a.jpg /api/v1/instance /index.php /index.php/register /x.php; do
                    r=$(command curl --noproxy '*' -sk -X "$m" -m 5 -o /dev/null -w '%{http_code} %{redirect_url}' --path-as-is --resolve darkroom.gn.example:18443:127.0.0.1 "https://darkroom.gn.example:18443$p" 2>/dev/null) || r=000
                    case "$p:$r" in *:"302 https://gn.example/darkroom-gate.php"*) ;; /x.php:404*) ;; *) bad="$bad $m$p→$r" ;; esac   # *.php außer index.php: 404 ohne Inhalt (wie bisher)
                done; done
                /usr/sbin/nginx -p "$N" -c "$N/conf/nginx-run.conf" -s stop 2>/dev/null; sleep 0.3
                [ -z "$bad" ]; t $(( $? == 0 )) "echter nginx ($reg): ohne Tor-Sitzung leiten Seiten, Registrierung, Passwort, Medien, API zur Webseite um $bad"
            else
                echo "  (übersprungen: nginx ließ sich auf 127.0.0.1:18443 nicht starten – $(tail -1 "$N/logs/start.err"))"
            fi
        done
    fi
else
    echo "  (übersprungen: echter nginx mit auth_request oder openssl fehlt)"
fi

( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_SSO=1; PXF_FED=1; PF_ON=1; dr_dotenv_plain ) > "$ENV1"
for k in ACTIVITY_PUB=false AP_REMOTE_FOLLOW=false AP_INBOX=false AP_OUTBOX=false AP_SHAREDINBOX=false NODEINFO=false WEBFINGER=false ATOM_FEEDS=false OPEN_REGISTRATION=false \
         PF_ALLOW_APP_REGISTRATION=false PF_LOGIN_WITH_MASTODON_ENABLED=false INSTANCE_DISCOVER_PUBLIC=false INSTANCE_PUBLIC_LOCAL_TIMELINE=false INSTANCE_PUBLIC_HASHTAGS=false \
         INSTANCE_POST_EMBEDS=false INSTANCE_PROFILE_EMBEDS=false INSTANCE_LANDING_SHOW_DIRECTORY=false INSTANCE_LANDING_SHOW_EXPLORE=false PF_HIDE_NSFW_ON_PUBLIC_FEEDS=false \
         MAIL_MAILER=log MAIL_DRIVER=log APP_URL=https://darkroom.gn.example "REDIS_HOST=$DR_KV_RUN/kv.sock" DB_DATABASE=darkroom DB_USERNAME=darkroom PF_OIDC_ENABLED=true \
         PF_OIDC_LOGOUT_URL=https://darkroom.gn.example/_gn_tor/abmelden; do
    grep -qxF "$k" "$ENV1" || t 0 ".env (Darkroom): $k fehlt"; done
t 1 ".env: Föderation aus (auch mit PXF_FED=1), nichts öffentlich, Registrierung aus, sensible Medien erlaubt, eigene Datenbank/Valkey"
! grep -qE '^MAIL_HOST|^MAIL_PORT|^MAIL_USERNAME=[^n]|^MAIL_PASSWORD=[^n]|jugendfrei|GhostNode Bilder' "$ENV1" && grep -qx 'MAIL_PASSWORD=null' "$ENV1" && grep -qx 'APP_NAME="GhostNode Darkroom"' "$ENV1"
t $(( $? == 0 )) ".env: kein Mail-Versand (auch wenn das Postfach an ist), eigener Name, nichts Jugendfreies übernommen"
[ "$(cut -d= -f1 "$ENV1" | sort | uniq -d | wc -l)" = 0 ]; t $(( $? == 0 )) ".env: jeder Schlüssel genau einmal"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_CONF=$T/etc/darkroom.conf; dr_backup_hook_text ) > "$T/hook"
bash -n "$T/hook" && has "$T/hook" '^if gn_dr_rcpt_ok; then' && has "$T/hook" 'darkroom-datenbank\.sql\.gz' && has "$T/hook" 'DR_BACKUP_FEHLER=1' && ! has "$T/hook" 'PXF_BACKUP_FEHLER|pixelfed-da'
t $(( $? == 0 )) "Backup-Hook: Darkroom nur bei verschlüsseltem Archiv, eigene Dateinamen + Fehler-Variable"
( dr_ctx; dr_rules_json ) > "$T/rules"; python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1])); assert r[0].startswith("[Platzhalter darkroom.regeln") and any("Minderjährige" in x for x in r) and any("Einverständnis" in x for x in r)' "$T/rules"
t $(( $? == 0 )) "Regeln: Platzhalter (Text schreibt die Besitzerin) + feste Schutzsätze (keine Minderjährigen, Einverständnis)"
printf '["Eigene Regel A","Eigene Regel B"]' > "$T/etc/regeln.json"; chmod 600 "$T/etc/regeln.json"
( dr_ctx; DR_RULES_FILE=$T/etc/regeln.json; dr_rules_json ) > "$T/rules2"; python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1])); assert r[:2]==["Eigene Regel A","Eigene Regel B"] and len(r)==4' "$T/rules2"
t $(( $? == 0 )) "Regeln der Besitzerin aus der Datei – Schutzsätze trotzdem angehängt"
printf '"kaputt"' > "$T/etc/regeln.json"; ( dr_ctx; DR_RULES_FILE=$T/etc/regeln.json; dr_rules_json ) | grep -q 'Platzhalter'; t $(( $? == 0 )) "ungültige Regel-Datei → Platzhalter"

# ---- eigene Registrierung im Darkroom: „pruefung“ (Antrag hinter dem Tor); „offen“ nur bei Sperre weich (Besitzerin 2026-12-13), Mail nur dafür
mcow_live() { [ "${MC_ON:-0}" = 1 ]; }; MC_PW=NoReplyGeheim0123456789abcdefghijklmnopqrstuvwx
mcow_env_get() { [ "$1" = MCOW_NOREPLY_PASS ] && echo "$MC_PW"; return 0; }; mcow_load() { MCOW_HOST=mail.gn.example; MCOW_DOMAIN=gn.example; }
: > "$OUT"; ARGS=(install --sperre=locker); ( set -e; cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'DIE Darkroom: --sperre=hart\|weich'; t $(( $? == 0 )) "--sperre: nur hart|weich"
: > "$OUT"; ARGS=(backup --sperre=weich); ( set -e; cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'DIE Darkroom: --sperre= nur mit install oder update'; t $(( $? == 0 )) "--sperre nur mit install/update"
rm -f "$T/sperre"
( dr_ctx; PXF_REG=offen; MC_ON=1; DR_SPERRE=weich; [ "$(pxf_reg)" = offen ] ); t $(( $? == 0 )) "Sperre weich: Registrierung „offen“ wirkt"
( dr_ctx; PXF_REG=offen; MC_ON=1; DR_SPERRE=hart; [ "$(pxf_reg)" = pruefung ] ); t $(( $? == 0 )) "Sperre hart: „offen“ wirkt als „pruefung“"
( dr_ctx; PXF_REG=offen; MC_ON=1; [ "$(pxf_reg)" = pruefung ] ); t $(( $? == 0 )) "Sperre unbekannt: „offen“ wirkt als „pruefung“ (fail closed)"
( dr_ctx; PXF_REG=offen; MC_ON=0; DR_SPERRE=weich; [ "$(pxf_reg)" = aus ] ) && ( dr_ctx; PXF_REG=aus; MC_ON=1; DR_SPERRE=weich; [ "$(pxf_reg)" = aus ] ); t $(( $? == 0 )) "„aus“ bleibt aus; ohne Mailversand immer aus"
( dr_ctx; PXF_REG=offen; MC_ON=1; DR_SPERRE=weich; PXF_HOST=darkroom.gn.example; pxf_load; [ "$PXF_REG" = offen ] && [ "$DR_SPERRE" = weich ] ); t $(( $? == 0 )) "gespeichertes „offen“ bleibt gespeichert (Wunsch), Sperre der Webseite gelesen"
echo hart > "$T/sperre"; ( dr_ctx; PXF_CONF=$T/nicht-da.conf; PXF_REG=offen; MC_ON=1; pxf_load; [ "$PXF_REG" = offen ] && [ "$(pxf_reg)" = pruefung ] ); t $(( $? == 0 )) "Webseite sagt hart → „offen“ gespeichert, wirksam „pruefung“"
echo weich > "$T/sperre"; ( dr_ctx; PXF_CONF=$T/nicht-da.conf; PXF_REG=offen; MC_ON=1; pxf_load; [ "$(pxf_reg)" = offen ] ); t $(( $? == 0 )) "Webseite sagt weich → „offen“ wirkt"
rm -f "$T/sperre"
: > "$OUT"; ( dr_ctx; MC_ON=1; PXF_ARG_REG=offen; DR_ARG_SPERRE=hart; pxf_reg_arg; [ "$PXF_REG" = offen ] && [ "$(pxf_reg)" = pruefung ] ) >/dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && has "$OUT" 'WARN Darkroom: Registrierung „offen“ gibt es nur bei --sperre=weich'; t $(( $? == 0 )) "--registrierung=offen --sperre=hart: herabgestuft auf pruefung, mit Hinweis"
: > "$OUT"; ( dr_ctx; MC_ON=1; PXF_ARG_REG=offen; DR_ARG_SPERRE=weich; pxf_reg_arg; [ "$(pxf_reg)" = offen ] ) >/dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && ! has "$OUT" 'WARN Darkroom: Registrierung'; t $(( $? == 0 )) "--registrierung=offen --sperre=weich: erlaubt, kein Hinweis"
: > "$OUT"; ( dr_ctx; MC_ON=1; PXF_REG=offen; DR_ARG_SPERRE=hart; pxf_reg_arg ) >/dev/null 2>&1; has "$OUT" 'WARN Darkroom: Registrierung „offen“'; t $(( $? == 0 )) "schon gespeichertes „offen“ + Sperre hart: Hinweis bei jedem Lauf"
: > "$OUT"; ( dr_ctx; PXF_ARG_REG=offen; DR_ARG_SPERRE=weich; pxf_reg_arg ) >/dev/null 2>&1; has "$OUT" 'DIE Darkroom: --registrierung=offen braucht Mailversand'; t $(( $? == 0 )) "offen ohne Mailversand → abgelehnt"
: > "$OUT"; ( dr_ctx; PXF_ARG_REG=pruefung; pxf_reg_arg ) >/dev/null 2>&1; has "$OUT" 'DIE Darkroom: --registrierung=pruefung braucht Mailversand'; t $(( $? == 0 )) "pruefung ohne Mailversand → abgelehnt"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_SSO=1; PF_ON=1; PXF_REG=pruefung; MC_ON=1; dr_dotenv_plain ) > "$T/envdrp"
for k in OPEN_REGISTRATION=false INSTANCE_CUR_REG=true ENFORCE_EMAIL_VERIFICATION=true INSTANCE_CUR_REG_NOTIFY_ADMIN_ON_VERIFY=false MAIL_MAILER=smtp MAIL_HOST=mail.gn.example MAIL_PORT=587 \
         MAIL_USERNAME=no-reply@gn.example MAIL_FROM_ADDRESS=no-reply@gn.example 'MAIL_FROM_NAME="GhostNode"' ACTIVITY_PUB=false; do grep -qxF "$k" "$T/envdrp" || t 0 ".env (Darkroom, pruefung): $k fehlt"; done
! grep -q "$MC_PW\|^MAIL_PASSWORD\|Darkroom.*MAIL\|^MAIL_FROM_NAME=.*Darkroom" "$T/envdrp" && [ "$(cut -d= -f1 "$T/envdrp" | sort | uniq -d | wc -l)" = 0 ]
t $(( $? == 0 )) ".env (Darkroom, pruefung): Antrag an, Mail über Mailcow mit neutralem Absender „GhostNode“, Passwort nicht in den verwalteten Zeilen"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PF_ON=1; RELAY=1; MC_ON=1; PXF_REG=aus; dr_dotenv_plain ) > "$T/envdra"
grep -qx 'MAIL_MAILER=log' "$T/envdra" && grep -qx 'MAIL_PASSWORD=null' "$T/envdra" && grep -qx 'INSTANCE_CUR_REG=false' "$T/envdra" && ! grep -q '^MAIL_HOST' "$T/envdra"; t $(( $? == 0 )) ".env (Darkroom, aus): kein Mailversand, auch wenn Mailcow da ist"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_NOTAUS=0; PXF_REG=pruefung; MC_ON=1; dr_nginx_text 1 ) > "$T/ngdrp"
awk '/^server \{/{s++} s==2' "$T/ngdrp" > "$T/ngdrp443"
grep -c '^    auth_request /_gn_tor/pruefen;$' "$T/ngdrp443" | grep -qx 1 && [ "$(grep -c 'auth_request off' "$T/ngdrp443")" = 5 ] && ! has "$T/ngdrp443" 'location = /register|location \^~ /password/|location \^~ /auth/sign_up' \
    && has "$T/ngdrp443" 'location \^~ /i/app-email-verify \{ try_files /_gn_gesperrt =404; \}'
t $(( $? == 0 )) "nginx (Darkroom, pruefung): Tor unverändert vor allem, Antrag/Passwort gehen hinter dem Tor an Pixelfed"
r=$( dr_ctx; PXF_REG=pruefung; MC_ON=1; DR_RULES_FILE=$T/nicht-da.json; rules=$(dr_rules_json); [ "$(pxf_reg)" = pruefung ] && python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); print(json.dumps([sys.argv[2]] + l, ensure_ascii=False))' "$rules" "$DR_RULE_REG" )
python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); assert "von der Moderation geprüft" in l[0] and any("Minderjährige" in x for x in l)' "$r"; t $(( $? == 0 )) "Regeln (pruefung): Hinweis „von der Moderation geprüft“ + Schutzsätze"
grep -q 'GN_RULES="$rules"' "$HERE/../../server/module/68-darkroom.sh" && grep -q 'pruefung) rules=.*"$DR_RULE_REG")' "$HERE/../../server/module/68-darkroom.sh" \
    && grep -q 'offen) rules=.*"$DR_RULE_REG_OFFEN")' "$HERE/../../server/module/68-darkroom.sh"; t $(( $? == 0 )) "dr_settings: Hinweis je nach wirksamer Registrierung (pruefung bzw. offen)"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_SSO=1; PF_ON=1; PXF_REG=offen; DR_SPERRE=weich; MC_ON=1; dr_dotenv_plain ) > "$T/envdro"
grep -qx 'OPEN_REGISTRATION=false' "$T/envdro" && grep -qx 'INSTANCE_CUR_REG=false' "$T/envdro" && grep -qx 'ENFORCE_EMAIL_VERIFICATION=true' "$T/envdro" && grep -qx 'MAIL_MAILER=smtp' "$T/envdro" \
    && grep -qx 'ACTIVITY_PUB=false' "$T/envdro" && [ "$(cut -d= -f1 "$T/envdro" | sort | uniq -d | wc -l)" = 0 ]; t $(( $? == 0 )) ".env (Darkroom, offen + weich): Mailversand mit E-Mail-Bestätigung, Föderation aus – OPEN_REGISTRATION in der .env immer false (offen schaltet nur ConfigCache)"
grep -q 's::put("pixelfed.open_registration", getenv("GN_REG") === "offen")' "$HERE/../../server/module/68-darkroom.sh" && ! grep -q 'OPEN_REGISTRATION=\$' "$HERE/../../server/module/68-darkroom.sh"
t $(( $? == 0 )) "Registrierung „offen“ nur über ConfigCache (dr_settings, Wache) – nie über die .env (Rückfall bleibt zu)"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_SSO=1; PF_ON=1; PXF_REG=offen; DR_SPERRE=hart; MC_ON=1; dr_dotenv_plain ) > "$T/envdroh"
grep -qx 'OPEN_REGISTRATION=false' "$T/envdroh" && grep -qx 'INSTANCE_CUR_REG=true' "$T/envdroh"; t $(( $? == 0 )) ".env (Darkroom, offen gespeichert + hart): wirkt als Antrag (pruefung)"
( dr_ctx; PXF_HOST=darkroom.gn.example; PXF_UPLOAD_BILD_MB=15; PXF_UPLOAD_VIDEO_MB=50; PXF_NOTAUS=0; PXF_REG=offen; DR_SPERRE=weich; MC_ON=1; dr_nginx_text 1 ) | awk '/^server \{/{s++} s==2' > "$T/ngdro443"
grep -c '^    auth_request /_gn_tor/pruefen;$' "$T/ngdro443" | grep -qx 1 && [ "$(grep -c 'auth_request off' "$T/ngdro443")" = 5 ] && ! has "$T/ngdro443" 'location = /register'
t $(( $? == 0 )) "nginx (Darkroom, offen): Tor unverändert vor allem (auch /register), Registrierung nur hinter dem Tor"
r=$( dr_ctx; PXF_REG=offen; DR_SPERRE=weich; MC_ON=1; echo "$DR_RULE_REG_OFFEN" ); case "$r" in *"durch das Tor"*"Verified 18+"*) t 1 "Regeln (offen): Hinweis „wer durch das Tor kommt (Verified 18+)“" ;; *) t 0 "Regeln (offen): Hinweis fehlt" ;; esac

# ---- fail closed: ohne Webseite / ohne auth_request / alte Webseite → nichts eingerichtet
mkdir -p "$PXF_LE_LIVE/darkroom.gn.example"; echo cert > "$PXF_LE_LIVE/darkroom.gn.example/fullchain.pem"; echo key > "$PXF_LE_LIVE/darkroom.gn.example/privkey.pem"
: > "$OUT"; ( WANT=cron; ARGS=(install); set -e; dr_run pxf_install neu ) >/dev/null 2>&1; [ ! -f "$T/etc/darkroom.conf" ] && has "$OUT" 'DIE Darkroom braucht die Webseite'; t $(( $? == 0 )) "ohne Webseite auf dem Server → Abbruch, nichts eingerichtet"
: > "$OUT"; ( NGINX_NO_AUTHREQ=1; ARGS=(install); set -e; dr_run pxf_install neu ) >/dev/null 2>&1; [ ! -f "$T/etc/darkroom.conf" ] && has "$OUT" 'DIE nginx ohne auth_request'; t $(( $? == 0 )) "nginx ohne auth_request → Abbruch"
mv "$WEB_DIR/tools/darkroom-tor.php" "$T/x"; : > "$OUT"; ( ARGS=(install); set -e; dr_run pxf_install neu ) >/dev/null 2>&1; mv "$T/x" "$WEB_DIR/tools/darkroom-tor.php"
[ ! -f "$T/etc/darkroom.conf" ] && has "$OUT" 'DIE Webseite zu alt'; t $(( $? == 0 )) "Webseite ohne Tor-Script → Abbruch"
: > "$OUT"; ARGS=(install --foederation=an); ( set -e; cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'DIE Darkroom: Föderation ist immer aus'; t $(( $? == 0 )) "--foederation wird abgelehnt"
: > "$OUT"; ( ARGS=(install --domain=pixel.gn.example); set -e; dr_run pxf_install neu ) >/dev/null 2>&1; has "$OUT" 'DIE darkroom.<domain> muss eine eigene Adresse'; t $(( $? == 0 )) "Adresse von Pixelfed wird abgelehnt"
[ ! -e "$T/etc/darkroom-tor.env" ]; t $(( $? == 0 )) "nach Abbrüchen kein Tor-Schlüssel"

# ---- Erstinstallation
: > "$OUT"; : > "$LOG"; : > "$ARGV"; ARGS=(install --domain=Darkroom.GN.Example)
( set -e; cmd_darkroom ) > "$T/screen1" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
DRC=$T/etc/darkroom.conf; TOR=$T/etc/darkroom-tor.env
has "$DRC" "^PXF_HOST='darkroom.gn.example'\$" && has "$DRC" "^PXF_FED='0'\$" && has "$DRC" "^PXF_SSO='1'\$"; t $(( $? == 0 )) "Einstellungen: eigene Datei, Adresse klein, Föderation 0, Anmeldung an"
[ "$(stat -c %a "$TOR")" = 640 ] && has "$TOR" "^DR_HOST='darkroom.gn.example'\$" && has "$TOR" "^DR_SITE='https://gn.example'\$" && has "$TOR" "^DR_KEY='[A-Za-z0-9]{64}'\$"
t $(( $? == 0 )) "Tor-Einstellung 0640: Host, Webseite, Schlüssel (64 Zeichen)"
KEY=$(sed -n "s/^DR_KEY='\(.*\)'\$/\1/p" "$TOR")
for u in ghostnode-darkroom-horizon.service ghostnode-darkroom-kv.service ghostnode-darkroom-wache.timer ghostnode-darkroom-sync.timer ghostnode-darkroom-wache.service ghostnode-darkroom-sync.service; do [ -f "$PXF_UNIT_DIR/$u" ] || t 0 "Einheit $u fehlt"; done
has "$PXF_UNIT_DIR/ghostnode-darkroom-wache.service" '^ExecStart=/usr/local/bin/ghostnode darkroom wache auto$' && has "$PXF_UNIT_DIR/ghostnode-darkroom-sync.service" '^ExecStart=/usr/local/bin/ghostnode darkroom sync auto$' \
    && has "$PXF_UNIT_DIR/ghostnode-darkroom-horizon.service" '^Requires=ghostnode-darkroom-kv.service$' && has "$PXF_UNIT_DIR/ghostnode-darkroom-horizon.service" "^User=darkroom\$"
t $(( $? == 0 )) "eigene Dienste/Timer (ghostnode-darkroom-*, Befehl „ghostnode darkroom“, Benutzer darkroom)"
! ls "$PXF_UNIT_DIR" | grep -q pixelfed && [ ! -e "$T/etc/pixelfed.conf" ] && [ ! -e "$CONF_DIR/backup.d/pixelfed.sh" ]; t $(( $? == 0 )) "nichts von pixel.<domain> angelegt oder berührt"
POOL=$PXF_PHP_ETC/8.4/fpm/pool.d/darkroom.conf
has "$POOL" '^\[darkroom\]$' && has "$POOL" '^user = darkroom$' && has "$POOL" '^listen = /run/php/darkroom\.sock$' && has "$POOL" "open_basedir\] = $DR_DIR:$DR_HOMEDIR/tmp:"; t $(( $? == 0 )) "eigener FPM-Pool [darkroom] mit eigenem Socket und open_basedir"
grep -q "CREATE DATABASE IF NOT EXISTS \`darkroom\`" "$T/mysql.in" && grep -q "GRANT ALL PRIVILEGES ON \`darkroom\`.\* TO 'darkroom'@'localhost'" "$T/mysql.in"; t $(( $? == 0 )) "eigene Datenbank + Benutzer darkroom (nur localhost)"
has "$PXF_NGINX_DIR/sites-available/ghostnode-darkroom.conf" '^    auth_request /_gn_tor/pruefen;$' && [ -L "$PXF_NGINX_DIR/sites-enabled/ghostnode-darkroom.conf" ]; t $(( $? == 0 )) "nginx-Block mit Tor aktiv"
has "$LOG" "^droidc ensure --url=https://darkroom\.gn\.example --rotate\$" && ! has "$LOG" 'FALSCHES WERKZEUG'; t $(( $? == 0 )) "OIDC-App über tools/darkroom-oidc.php (nie die Pixelfed-App)"
grep -qx 'GN_DESC=GhostNode Darkroom – nur mit Verified 18+.' "$T/set-env" && grep -q '^GN_RULES=.*Minderjährige' "$T/set-env"; t $(( $? == 0 )) "Admin-Werte: 18+-Beschreibung, Regeln mit Schutzsätzen, Föderation fest aus"
[ -f "$CONF_DIR/backup.d/darkroom.sh" ] && has "$CONF_DIR/backup.d/darkroom.sh" 'gn_dr_rcpt_ok'; t $(( $? == 0 )) "Backup-Hook backup.d/darkroom.sh (nur verschlüsselt)"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["url"]=="https://darkroom.gn.example" and d["federation"] is False' "$DR_STATE"; t $(( $? == 0 )) "Stand darkroom.json"
has "$OUT" 'OK Darkroom-Tor aktiv'; t $(( $? == 0 )) "Prüfung: ohne Anmeldung leitet jede Adresse zur Webseite um"
! has "$LOG" '^droidc sperre --modus' && [ ! -e "$T/sperre" ]; t $(( $? == 0 )) "install ohne --sperre: Sperre der Webseite unverändert (Standard hart)"
DBPW=$(sed -n "s/^PXF_DB_PASS='\(.*\)'\$/\1/p" "$T/etc/darkroom.env"); OIDCSEC=gns_0123456789abcdef0123456789abcdef0123456789abcdef
SECRETS_RX="$KEY|$DBPW|$OIDCSEC"
! grep -qE "$SECRETS_RX" "$ARGV" "$LOG"; t $(( $? == 0 )) "kein Geheimnis (Tor-Schlüssel, DB, OIDC) in argv oder Protokoll"
! grep -qE "$SECRETS_RX" "$OUT" "$T/screen1" "$DR_STATE" "$DRC"; t $(( $? == 0 )) "kein Geheimnis in Ausgaben, Stand oder darkroom.conf"
grep -q "$KEY" "$DR_DIR/.env" 2>/dev/null; t $(( $? != 0 )) "Tor-Schlüssel nie in der .env von Pixelfed (Pixelfed kennt ihn nicht)"
grep -qE "^APP_KEY=base64:[A-Za-z0-9+/]{43}=\$" "$DR_DIR/.env"; t $(( $? == 0 )) "Darkroom: APP_KEY von root erzeugt (base64, vorhanden)"
# --sperre=weich bei update: auf der Webseite gespeichert (Werkzeug als Web-Benutzer), vor dem Rest
: > "$OUT"; : > "$LOG"; ARGS=(update --sperre=weich); ( set -e; cmd_darkroom ) >/dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && has "$LOG" '^droidc sperre --modus=weich$' && [ "$(cat "$T/sperre")" = weich ] && has "$OUT" 'OK Darkroom-Sperre: weich' && grep -q 'darkroom-oidc.php sperre --modus=weich' "$ARGV"
t $(( $? == 0 )) "update --sperre=weich: auf der Webseite gespeichert $(grep DIE "$OUT")"
: > "$OUT"; ( SPERRE_FAIL=1; ARGS=(update --sperre=hart); set -e; cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'DIE Darkroom: Sperre „hart“ ließ sich auf der Webseite nicht speichern'; t $(( $? == 0 )) "Sperre nicht speicherbar → Abbruch"
ARGS=(status); cmd_darkroom > "$T/st0" 2>&1; grep -q 'Sperre:      weich – ohne Recht darkroom.access' "$T/st0"; t $(( $? == 0 )) "status zeigt die Sperre der Webseite"
# gespeichert „offen“ (Wunsch), Sperre weich → offen; Besitzerin schaltet in der Zentrale auf hart → Wache stellt binnen 1 min auf „pruefung“
MC_ON=1; : > "$OUT"; ARGS=(update --registrierung=offen); ( set -e; cmd_darkroom ) >/dev/null 2>&1
has "$DRC" "^PXF_REG='offen'\$" && grep -qx 'GN_REG=offen' "$T/set-env" && [ "$(cat "$DR_HOMEDIR/reg-wirksam")" = offen ] && ! has "$OUT" 'WARN Darkroom: Registrierung'
t $(( $? == 0 )) "update --registrierung=offen bei Sperre weich: offen wirksam $(grep -E 'DIE|WARN' "$OUT" | head -2)"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["reg"]=="offen" and d["reg_mail"] is True' "$DR_STATE"; t $(( $? == 0 )) "Stand darkroom.json: gespeicherte Registrierung + Mailweg (für die Anzeige in der Zentrale)"
echo hart > "$T/sperre"; : > "$T/set-env"; : > "$OUT"; PANIK=false; ARGS=(wache auto); cmd_darkroom
grep -qx 'GN_REG=pruefung' "$T/set-env" && [ "$(cat "$DR_HOMEDIR/reg-wirksam")" = pruefung ] && has "$OUT" 'OK Darkroom: Registrierung jetzt mit Prüfung'; t $(( $? == 0 )) "weich → hart (Zentrale): Wache stellt „offen“ auf „pruefung“"
: > "$T/set-env"; cmd_darkroom; [ ! -s "$T/set-env" ]; t $(( $? == 0 )) "Wache: nichts zu tun, solange sich nichts ändert"
has "$DRC" "^PXF_REG='offen'\$"; t $(( $? == 0 )) "gespeicherter Wunsch „offen“ bleibt"
: > "$OUT"; ARGS=(update); ( set -e; cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'WARN Darkroom: Registrierung „offen“ gibt es nur bei --sperre=weich' && grep -qx 'GN_REG=pruefung' "$T/set-env"
t $(( $? == 0 )) "update bei Sperre hart mit gespeichertem „offen“: Hinweis, wirksam pruefung"
: > "$OUT"; : > "$LOG"; : > "$T/set-env"; ARGS=(sperre weich); cmd_darkroom > "$T/sp" 2>&1
[ "$(cat "$T/sperre")" = weich ] && grep -qx 'GN_REG=offen' "$T/set-env" && grep -q 'Sperre:      weich' "$T/sp" && grep -q 'Registrierung: offen' "$T/sp"; t $(( $? == 0 )) "ghostnode darkroom sperre weich: gespeichert, Registrierung sofort wieder offen"
ARGS=(sperre); cmd_darkroom > "$T/sp2" 2>&1; grep -q 'Sperre:      weich' "$T/sp2"; t $(( $? == 0 )) "ghostnode darkroom sperre: zeigt die Sperre"
: > "$OUT"; ARGS=(sperre locker); ( cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode darkroom sperre'; t $(( $? == 0 )) "sperre: nur hart|weich"
ARGS=(sperre hart); cmd_darkroom >/dev/null 2>&1; ARGS=(update --registrierung=aus); ( set -e; cmd_darkroom ) >/dev/null 2>&1; has "$DRC" "^PXF_REG='aus'\$"; t $(( $? == 0 )) "zurück: Sperre hart, Registrierung aus"
MC_ON=0
# Idempotenz: Schlüssel bleibt
: > "$LOG"; ARGS=(install); ( set -e; cmd_darkroom ) >/dev/null 2>&1; is "$(sed -n "s/^DR_KEY='\(.*\)'\$/\1/p" "$TOR")" "$KEY" "zweiter install: gleicher Tor-Schlüssel (Sitzungen bleiben gültig)"
! has "$LOG" '^checkout ' && ! has "$LOG" 'artisan (key:generate|migrate)'; t $(( $? == 0 )) "zweiter install: kein Code-Wechsel, keine Migration"
: > "$LOG"; ( set -e; dr_run pxf_install pflege ) >/dev/null 2>&1; is "$?" "0" "„ghostnode update“ (pflege) läuft"

# ---- Härtung: LOG_LEVEL, neutrale 404-Seite, Föderation nie, kein Instanz-Akteur, PHP-Minimum, eigene CSS (darkroom-custom.css)
grep -qx 'LOG_LEVEL=warning' "$ENV1" && grep -qx 'LOG_CHANNEL=daily' "$ENV1" && grep -qx 'PAGE_404_HEADER="Seite nicht gefunden"' "$ENV1" && ! grep '^PAGE_404_' "$ENV1" | grep -qiE 'pixelfed|darkroom'; t $(( $? == 0 )) ".env (Darkroom): LOG_LEVEL=warning, neutrale 404-Seite"
( dr_ctx; unset PXF_FED; pxf_load; [ "$PXF_FED" = 0 ] ); t $(( $? == 0 )) "Darkroom: Föderation ohne Angabe = aus (der GhostPictures-Standard „an“ gilt hier nie)"
: > "$LOG"; : > "$T/curl-aufrufe"; ( dr_ctx; PXF_FED=1; curl() { echo c >> "$T/curl-aufrufe"; }; pxf_actor ); ! has "$LOG" 'instance:actor' && [ ! -s "$T/curl-aufrufe" ]; t $(( $? == 0 )) "Darkroom: nie Instanz-Akteur, kein /i/actor-Abruf"
echo 8.5.4 > "$T/phpver"; : > "$OUT"; : > "$LOG"; ARGS=(update); ( set -e; cmd_darkroom ) >/dev/null 2>&1; rc=$?
[ "$rc" = 1 ] && has "$OUT" '^DIE Darkroom: Update abgebrochen – Pixelfed v0\.15\.2 verlangt PHP ≥ 8\.5\.12' && has "$OUT" 'WARN Darkroom: PHP 8\.5\.4 .*Beheben: PHP 8\.5 einrichten' && ! has "$LOG" '^artisan down'; t $(( $? == 0 )) "update: PHP zu alt → Abbruch mit deutscher Warnung, nichts verändert"
: > "$OUT"; ( dr_run pxf_install pflege ) >/dev/null 2>&1; has "$OUT" 'WARN Darkroom: PHP 8\.5\.4'; t $(( $? == 0 )) "pflege: nur Warnung"
: > "$OUT"; ARGS=(status); cmd_darkroom >/dev/null 2>&1; has "$OUT" 'WARN Darkroom: PHP 8\.5\.4'; t $(( $? == 0 )) "status: Warnung"
echo 8.5.12 > "$T/phpver"
CSSF=$T/etc/darkroom-custom.css; DR_CSS_FILE=$CSSF; rm -f "$CSSF"; printf '.d { color: #eee }' > "$T/dr.css"; chmod 644 "$T/dr.css"
: > "$OUT"; : > "$T/css-stdin"; ARGS=(css datei "$T/dr.css"); ( set -e; cmd_darkroom ) >/dev/null 2>&1
[ "$(cat "$CSSF")" = ".d { color: #eee }" ] && [ "$(cat "$T/css-stdin")" = ".d { color: #eee }" ] && has "$OUT" '^OK Darkroom: eigene CSS gesetzt'; t $(( $? == 0 )) "darkroom css datei: eigene Datei darkroom-custom.css, gesetzt"
: > "$T/css-stdin"; ARGS=(update); ( set -e; cmd_darkroom ) >/dev/null 2>&1; [ "$(cat "$T/css-stdin")" = ".d { color: #eee }" ]; t $(( $? == 0 )) "darkroom update setzt die CSS erneut"
printf 'a{background:url(https://e.example/x)}' > "$T/dr2.css"; chmod 644 "$T/dr2.css"; : > "$OUT"; ARGS=(css datei "$T/dr2.css"); ( cmd_darkroom ) >/dev/null 2>&1; [ "$?" != 0 ] && has "$OUT" '^DIE Darkroom: CSS-Datei abgelehnt'; t $(( $? == 0 )) "darkroom css: externe url( abgelehnt"
ARGS=(css zeigen); cmd_darkroom 2>&1 | grep -q '\.d { color'; t $(( $? == 0 )) "darkroom css zeigen"
ARGS=(css entfernen); ( set -e; cmd_darkroom ) >/dev/null 2>&1; [ ! -e "$CSSF" ]; t $(( $? == 0 )) "darkroom css entfernen"

# ---- Not-Aus-Wache (gleiche Logik wie Pixelfed, eigene Namen)
NG=$PXF_NGINX_DIR/sites-available/ghostnode-darkroom.conf
: > "$LOG"; PANIK=true; ARGS=(wache auto); cmd_darkroom
[ -f "$DR_DIR/storage/framework/down" ] && has "$NG" 'GN-PIXELFED-NOTAUS' && ! has "$NG" 'fastcgi_pass' && [ ! -f "$POOL" ] && has "$LOG" '^systemctl stop ghostnode-darkroom-horizon'
t $(( $? == 0 )) "Not-Aus → Wartung, nginx 503, Pool aus, Horizon aus"
PANIK=false; : > "$LOG"; cmd_darkroom; [ ! -f "$DR_DIR/storage/framework/down" ] && has "$NG" '^    auth_request /_gn_tor/pruefen;$' && [ -f "$POOL" ]; t $(( $? == 0 )) "Not-Aus vorbei → wieder hinter dem Tor erreichbar"

# ---- Abgleich
: > "$LOG"; ARGS=(sync auto); cmd_darkroom
has "$LOG" '^droidc liste$' && grep -qx 'GN_SUBS=5,7' "$T/sync-env" && grep -qx 'GN_BLOCK=9,11' "$T/sync-env"; t $(( $? == 0 )) "Abgleich mit der Liste der Webseite (Darkroom-Werkzeug, Sofort-Sperren ohne Verified 18+)"
! has "$LOG" 'fetch-iftas'; t $(( $? == 0 )) "keine Föderations-Sperrliste (Föderation immer aus)"
# RootAdmin → Darkroom-Admin (#62): Recht darkroom.access + Verified 18+ prüft die Webseite (sso-admin.php --dienst=darkroom, Liste des Abgleichs)
eval "$(root_block sso)"; : > "$WEB_DIR/tools/sso-admin.php"; printf 'anna\nnora\n' > "$CONF_DIR/superusers"
SSO_SUBS='{"subs":{"anna":"5","nora":"9"}}'; ADM_OUT='GNSYNC={"managed":[21],"granted":["5"],"revoked":[],"admins":["5"]}'; : > "$T/adm-env"; : > "$OUT"
ARGS=(sync auto); cmd_darkroom
grep -qx 'GN_SUBS=5' "$T/adm-env" && grep -q 'sso-admin.php subs --dienst=darkroom' "$ARGV" && [ "$(stat -c %a "$CONF_DIR/sso-admin-darkroom.json")" = 600 ] && [ ! -e "$CONF_DIR/sso-admin-pixelfed.json" ] && has "$OUT" 'OK Darkroom-Admin für RootAdmin'
t $(( $? == 0 )) "Darkroom-Admin: nur RootAdmins mit Zugang (darkroom.access + Verified 18+; gesperrte 9 nie), eigener Stand sso-admin-darkroom.json"

# ---- lokales Passwort (#64): gleiche Funktion wie Pixelfed, Werte der 18+-Instanz
: > "$OUT"; ( ARGS=(passwort mara); cmd_darkroom ) </dev/null >/dev/null 2>&1; has "$OUT" 'DIE Passwort nur im Terminal'; t $(( $? == 0 )) "passwort: ohne Terminal abgelehnt"
PW='Darkroom-Geheim-0815'; : > "$OUT"; : > "$ARGV"
( pxf_tty() { return 0; }; logger() { :; }; ARGS=(passwort mara); cmd_darkroom ) <<<"$PW"$'\n'"$PW" >/dev/null 2>&1
[ "$(cat "$T/pw-stdin")" = "$PW" ] && grep -qx 'GN_NAME=mara' "$T/pw-env" && has "$OUT" 'OK Darkroom: Passwort für @mara gesetzt' && has "$DR_LOG" 'passwort: lokales Passwort für @mara \(Konto 21\)' && ! grep -qF "$PW" "$ARGV" "$OUT" "$DR_LOG" "$LOG"
t $(( $? == 0 )) "ghostnode darkroom passwort NAME: in der Darkroom-Instanz (eigenes Protokoll), Passwort nur über stdin"
grep -q 'compgen -W "status install update sperre passwort backup remove logs"' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung kennt passwort + sperre"

# ---- Backup: nur verschlüsselt
: > "$OUT"; ARGS=(backup); ( set -e; cmd_darkroom ) >/dev/null 2>&1; is "$?" "1" "Handbackup ohne age-Empfänger → Abbruch"
! ls "$PXF_BACKUPS" | grep -q '^darkroom-.*\.tar$' && ! ls -A "$PXF_BACKUPS" | grep -q '^\.darkroom-'; t $(( $? == 0 )) "kein unverschlüsseltes Darkroom-Backup, kein Arbeitsordner übrig"
W=$T/hookw; mkdir -p "$W"; ( DR_BACKUP_FEHLER=0; . "$CONF_DIR/backup.d/darkroom.sh"; echo "$DR_BACKUP_FEHLER" > "$T/hookrc" ) 2>/dev/null
[ "$(cat "$T/hookrc")" = 1 ] && [ -z "$(ls -A "$W")" ]; t $(( $? == 0 )) "täglicher Hook ohne age-Empfänger: nichts gesichert, Fehler gemeldet (Backup unvollständig statt Klartext)"
echo 'age1testschluessel' > "$BACKUP_RECIPIENTS"; chmod 644 "$BACKUP_RECIPIENTS"
if [ "$(command id -u)" = 0 ] && command -v age >/dev/null; then
    ( DR_BACKUP_FEHLER=0; . "$CONF_DIR/backup.d/darkroom.sh"; echo "$DR_BACKUP_FEHLER" > "$T/hookrc" ) 2>/dev/null
    [ "$(cat "$T/hookrc")" = 0 ] && [ -s "$W/darkroom-datenbank.sql.gz" ]; t $(( $? == 0 )) "Hook mit gültigen age-Empfängern: Darkroom-Daten im (verschlüsselten) Archiv"
fi
age() { local o="" r=""; while [ $# -gt 0 ]; do case "$1" in -R) r=$2; shift 2 ;; -o) o=$2; shift 2 ;; *) shift ;; esac; done; echo "age -R $r" >> "$LOG"; { echo "AGE-VERSCHLUESSELT"; cat; } > "$o"; }
if [ "$(command id -u)" = 0 ]; then
    mkdir -p "$DR_DIR/storage/app/public/m"; ( cd "$DR_DIR/storage/app/public/m" && seq 1 20000 | xargs touch )   # großes storage/: .env steht vorn im Archiv (SIGPIPE-Falle bei grep -q + pipefail)
    : > "$OUT"; : > "$LOG"; PATH_OLD=$PATH; mkdir -p "$T/fakebin"; printf '#!/bin/sh\nexit 0\n' > "$T/fakebin/age"; chmod 755 "$T/fakebin/age"; PATH=$T/fakebin:$PATH
    ARGS=(backup); ( set -e; cmd_darkroom ) >/dev/null 2>&1; rc=$?; PATH=$PATH_OLD
    B=$(ls -t "$PXF_BACKUPS"/darkroom-*.tar.age 2>/dev/null | head -1)
    [ "$rc" = 0 ] && [ -n "$B" ] && head -1 "$B" | grep -qx AGE-VERSCHLUESSELT && [ "$(stat -c %a "$B")" = 600 ]; t $(( $? == 0 )) "Handbackup mit age-Empfängern (auch mit 20 000 Medien-Dateien): verschlüsselt (0600) $(grep DIE "$OUT")"
fi

# ---- Status, Entfernen
ARGS=(status); cmd_darkroom > "$T/st" 2>&1; grep -q '🔞 Darkroom  https://darkroom.gn.example' "$T/st" && grep -q 'Tor: .*auth_request' "$T/st" && grep -q 'Föderation:  immer aus' "$T/st" && ! grep -qE "$SECRETS_RX" "$T/st"
t $(( $? == 0 )) "status: Adresse, Tor, Föderation aus, keine Geheimnisse"
ARGS=(quatsch); ( cmd_darkroom ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode darkroom \[status\|install'; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
YES=1; : > "$LOG"; ARGS=(remove); ( set -e; cmd_darkroom ) >/dev/null 2>&1
[ ! -f "$DRC" ] && [ ! -e "$TOR" ] && [ -d "$DR_DIR" ] && has "$LOG" '^droidc remove' && [ ! -e "$PXF_UNIT_DIR/ghostnode-darkroom-horizon.service" ] && [ ! -e "$CONF_DIR/backup.d/darkroom.sh" ] \
    && [ ! -e "$PXF_NGINX_DIR/sites-enabled/ghostnode-darkroom.conf" ] && ! has "$LOG" 'DROP DATABASE'
t $(( $? == 0 )) "remove: Dienste, nginx, Hook, OIDC-App, Tor-Schlüssel weg – Medien + Datenbank bleiben"

echo "darkroom_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" -eq 0 ]
