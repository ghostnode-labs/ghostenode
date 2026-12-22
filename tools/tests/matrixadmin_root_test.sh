#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für 🛠 GhostChat-Admin im Block „gn-matrix“ (ghostnode matrix admin an|aus|status): Pin (SHA-256, offizielle Quelle), Prüfung des
# Release-Archivs (Prüfsumme, fremde Pfade, Verweise), eigene index.html (kein Inline-Skript, keine fremden Links), config.json nur der eigene
# Filter, Einstellung für die Webseite (0640, Schlüssel nie in argv), nginx: Tor (auth_request) vor /admin/ UND /admin-api/, /_synapse/admin
# bleibt überall 404, Not-Aus ohne /admin/, echter „nginx -t“ + echter nginx im Betrieb (ohne Tor-Sitzung → Webseite, Not-Aus → 503),
# Standard aus, aus entfernt alles. Nur Attrappen: kein Netz, kein Docker, kein echtes Synapse.
# Aufruf: bash tools/tests/matrixadmin_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d)
cleanup() { [ -n "${KEEP:-}" ] || rm -rf "$T"; }
trap cleanup EXIT; [ -n "${KEEP:-}" ] && echo "T=$T"
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
MOD="$HERE/../../server/module/71-matrix.sh"
eval "$(root_func conf_source_ok)"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

# ---- Einbindung, Hilfe, Pin
grep -qE '^        admin\) mx_adm_cmd ;;' "$MOD"; t $(( $? == 0 )) "Befehl „ghostnode matrix admin“"
grep -qE 'compgen -W "status install update sync raum standard strip anrufe bruecke erweiterungen aufbewahrung admin backup remove logs"' "$RSRC" && grep -qE 'compgen -W "status an aus"' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung (admin an|aus|status)"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'admin \[status|an|aus\]' <<<"$HELP" && grep -q '🛠 GhostChat-Admin' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt „matrix admin“"
grep -qE '^    mx_adm_pflege   # ' "$MOD"; t $(( $? == 0 )) "„ghostnode update“ (mx_install) pflegt den GhostChat-Admin mit"
eval "$(grep -E '^MX_ADM_(VERSION|SHA256)=' "$MOD")"
[ "$MX_ADM_VERSION" = 0.11.4 ] && [[ "$MX_ADM_SHA256" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "fester Stand: Synapse Admin 0.11.4 mit SHA-256"

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
MX_DATA=$T/data; MX_COMPOSE_DIR=$T/compose; MX_WEB_ROOT=$T/www/chat; MX_STATE=$T/state/matrix.json; MX_SAFETY=$T/state/safety.json; MX_LOG=$T/matrix.log
MX_RAUM_SRC=$HERE/../../server/libexec/gn_raumrechte.py   # 💬 Synapse-Modul „Räume erstellen“ aus dem Checkout
MX_STRIP_STATE=$T/state/matrix-strip.json; MX_EXCLUDE=$T/state/matrix-ausschluss.json; MX_STRIP_LOCKF=$T/strip.lock; MX_DR_PANIK=$T/dr-panik-down
MX_UNIT_DIR=$T/systemd; MX_NGINX_DIR=$T/nginx; MX_LE_LIVE=$T/le; MX_BACKUPS=$T/backups; MX_BACKUP_BIN=$T/ghostnode-backup; MX_LOCK=$T/matrix.lock
MX_ADM_ROOT=$T/www/admin; MX_ADM_ENV=$CONF_DIR/matrix-admin.env; MX_ADM_SOCK=$T/php.sock; : > "$MX_ADM_SOCK"
mkdir -p "$T/state" "$MX_UNIT_DIR" "$T/web/tools" "$T/web/inc/modules" "$MX_LE_LIVE/matrix.gn.example"
echo cert > "$MX_LE_LIVE/matrix.gn.example/fullchain.pem"; echo key > "$MX_LE_LIVE/matrix.gn.example/privkey.pem"
eval "$(root_block matrix)"
declare -F mx_adm_cmd mx_adm_an mx_adm_aus mx_adm_status mx_adm_fetch mx_adm_nginx mx_adm_env >/dev/null; t $(( $? == 0 )) "Abschnitt GhostChat-Admin im Block gn-matrix"
mx_adm_pins_ok 2>/dev/null; t $(( $? == 0 )) "Pins gültig"
( MX_ADM_SHA256=abc; mx_adm_pins_ok 2>/dev/null ); t $(( $? != 0 )) "ohne gültige Prüfsumme → abgelehnt"
( MX_ADM_URL=https://example.org/sa; mx_adm_pins_ok 2>/dev/null ); t $(( $? != 0 )) "fremde Quelle → abgelehnt"

# ---- Umgebung (Mocks)
OUT=$T/out.log; ARGV=$T/argv.log; LOG=$T/act.log; : > "$OUT"; : > "$ARGV"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; step() { echo "STEP $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
DOMAIN=gn.example; FRONT=nginx; HAS_SYSTEMD=1; APP_USER=ghostnode; WEB_DIR=$T/web
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
rand() { local s; s=$(head -c 512 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9'); printf '%s' "${s:0:${1:-32}}"; }
svc() { echo "svc $*" >> "$LOG"; }; chown() { :; }
install() { local a=(); while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m|-o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done; local m; for m in "${a[@]}"; do mkdir -p "$m"; done; }
NGX_AR=1; nginx() { echo "nginx $*" >> "$LOG"; [ "${1:-}" = -V ] && { [ "$NGX_AR" = 1 ] && echo "configure arguments: --with-http_auth_request_module" >&2; return 0; }; return 0; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
python3() { printf 'python3' >> "$ARGV"; printf ' %q' "$@" >> "$ARGV"; echo >> "$ARGV"; command python3 "$@"; }
MX_HOST=matrix.gn.example; MX_WEB_HOST=chat.gn.example; MX_SERVER_NAME=gn.example; MX_SSO=1; MX_UPLOAD_MB=50; MX_FED=0
printf "MX_HOST='matrix.gn.example'\nMX_WEB_HOST='chat.gn.example'\nMX_SERVER_NAME='gn.example'\nMX_SSO='1'\nMX_BOT_ID='@gnsystem:gn.example'\n" > "$MX_CONF"; chmod 640 "$MX_CONF"
for f in chatadmin-gate.php tools/chatadmin-tor.php inc/modules/chatadmin.php; do : > "$WEB_DIR/$f"; done

# Release-Archive (klein, echt gepackt): gut, mit Verweis, mit fremdem Pfad, ohne index-*.js
mkrel() {   # mkrel NAME ART
    local d=$T/rel-$1 v=$MX_ADM_VERSION; rm -rf "$d"; mkdir -p "$d/synapse-admin-$v/assets"
    printf '<script>document.getElementById("version").textContent = __SYNAPSE_ADMIN_VERSION__</script><a href="https://github.com/x">x</a>\n' > "$d/synapse-admin-$v/index.html"
    echo '{}' > "$d/synapse-admin-$v/config.json"; echo 'console.log(1)' > "$d/synapse-admin-$v/assets/index-Ab12_c.js"; : > "$d/synapse-admin-$v/favicon.ico"
    case "$2" in link) ln -s /etc/passwd "$d/synapse-admin-$v/assets/x.js" ;; fremd) mkdir -p "$d/anderes"; echo x > "$d/anderes/x" ;; ohnejs) rm "$d/synapse-admin-$v/assets/index-Ab12_c.js" ;; esac
    local e=("synapse-admin-$v"); [ "$2" = fremd ] && e+=(anderes)
    tar -czf "$T/$1.tar.gz" -C "$d" "${e[@]}" 2>/dev/null
}
for k in gut link fremd ohnejs; do mkrel "$k" "$k"; done
REL=gut
curl() { local o="" u=""; while [ $# -gt 0 ]; do case "$1" in -o) o=$2; shift ;; https://*) u=$1 ;; esac; shift; done
    echo "curl $u" >> "$LOG"; [[ "$u" == "$MX_ADM_URL/$MX_ADM_VERSION/synapse-admin-$MX_ADM_VERSION.tar.gz" ]] || return 22; cp "$T/$REL.tar.gz" "$o"; }
REAL_SHA=$MX_ADM_SHA256
setsha() { MX_ADM_SHA256=$(sha256sum "$T/$1.tar.gz" | cut -c1-64); }

# ---- Standard aus
mx_adm_on; t $(( $? != 0 )) "Standard: aus (keine Einstellung)"
mx_nginx_text 1 > "$T/ng-aus"; ! has "$T/ng-aus" 'GN-MATRIX-ADMIN|location [=^~ ]*/admin|_gn_admin' && has "$T/ng-aus" 'location \^~ /_synapse/admin \{ return 404; \}'
t $(( $? == 0 )) "aus: kein /admin/ in nginx, /_synapse/admin weiter 404"
( ARGS=(admin); mx_adm_cmd ) > "$T/st0"; grep -q 'aus (Standard)' "$T/st0"; t $(( $? == 0 )) "status: aus (Standard)"

# ---- Archiv-Prüfung
for k in link fremd ohnejs; do
    setsha "$k"; REL=$k; : > "$OUT"; ( mx_adm_fetch "$MX_ADM_VERSION" ); rc=$?
    [ "$rc" != 0 ] && [ ! -e "$MX_ADM_ROOT/current" ] && grep -q WARN "$OUT"; t $(( $? == 0 )) "Archiv „$k“ → nicht installiert"
done
MX_ADM_SHA256=$REAL_SHA; REL=gut; : > "$OUT"; ( mx_adm_fetch "$MX_ADM_VERSION" ); rc=$?
[ "$rc" != 0 ] && grep -q 'Prüfsumme stimmt NICHT' "$OUT" && [ ! -e "$MX_ADM_ROOT/current" ]; t $(( $? == 0 )) "falsche Prüfsumme → nicht installiert"

# ---- an (Voraussetzungen)
setsha gut
( WANT=""; ARGS=(admin an); mx_adm_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "an ohne Webseite auf dem Server → Abbruch"
( NGX_AR=0; ARGS=(admin an); mx_adm_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "an ohne nginx-auth_request → Abbruch"
( rm -f "$WEB_DIR/tools/chatadmin-tor.php"; ARGS=(admin an); mx_adm_cmd ) >/dev/null 2>&1; rc=$?; : > "$WEB_DIR/tools/chatadmin-tor.php"; t $(( rc != 0 )) "an mit zu alter Webseite → Abbruch"
[ ! -f "$MX_ADM_ENV" ]; t $(( $? == 0 )) "nach Abbruch: weiter aus"

# ---- an
: > "$OUT"; : > "$ARGV"; : > "$LOG"
( ARGS=(admin an); mx_adm_cmd ) >/dev/null 2>&1; rc=$?
t $(( rc == 0 )) "ghostnode matrix admin an läuft durch $(grep -E 'DIE|WARN' "$OUT" | head -2)"
[ "$(stat -c %a "$MX_ADM_ENV")" = 640 ] && grep -qE "^MXA_KEY='[A-Za-z0-9]{64}'$" "$MX_ADM_ENV" && grep -qE "^MXA_GEN='[0-9a-f]{32}'$" "$MX_ADM_ENV" \
    && grep -qx "MXA_HOST='chat.gn.example'" "$MX_ADM_ENV" && grep -qx "MXA_HS='matrix.gn.example'" "$MX_ADM_ENV" && grep -qx "MXA_API='http://127.0.0.1:18130'" "$MX_ADM_ENV" \
    && grep -qx "MXA_BOT='@gnsystem:gn.example'" "$MX_ADM_ENV" && grep -qx "MXA_IDP='oidc-ghostnode'" "$MX_ADM_ENV" && grep -qx "MXA_SITE='https://gn.example'" "$MX_ADM_ENV"
t $(( $? == 0 )) "Einstellung für die Webseite: 0640, Schlüssel + Generation, Hosts, nur 127.0.0.1"
KEYV=$(sed -n "s/^MXA_KEY='\(.*\)'$/\1/p" "$MX_ADM_ENV"); GEN1=$(sed -n "s/^MXA_GEN='\(.*\)'$/\1/p" "$MX_ADM_ENV")
! grep -qF "$KEYV" "$ARGV" "$OUT" "$LOG" "$MX_LOG"; t $(( $? == 0 )) "Schlüssel nie in argv, Ausgabe oder Protokoll"
D=$MX_ADM_ROOT/current
[ -L "$D" ] && [ "$(readlink "$D")" = "synapse-admin-$MX_ADM_VERSION" ] && [ -f "$D/assets/index-Ab12_c.js" ]; t $(( $? == 0 )) "Dateien unter $MX_ADM_ROOT/current (fester Stand)"
grep -q '<script type="module" src="./assets/index-Ab12_c.js"></script>' "$D/index.html" && ! grep -qE 'textContent|__SYNAPSE|https?://' "$D/index.html" && grep -q 'Apache-2.0' "$D/index.html"
t $(( $? == 0 )) "eigene index.html: nur das Bündel, kein Inline-Skript, keine fremden Links, Lizenz-Hinweis"
[ "$(command python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1])))' "$D/config.json")" = "{'restrictBaseUrl': 'https://chat.gn.example'}" ]
t $(( $? == 0 )) "config.json: nur der eigene Filter (restrictBaseUrl), nichts sonst"
[ -f "$MX_EXCLUDE" ] && command python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); assert j["v"]==1 and j["rooms"]==[]' "$MX_EXCLUDE"
t $(( $? == 0 )) "🔞-Ausschluss-Liste angelegt (sonst sperrt die Webseite alle Raum-Funktionen)"
NG=$MX_NGINX_DIR/sites-available/$MX_SITE
has "$NG" 'GN-MATRIX-ADMIN'; t $(( $? == 0 )) "nginx neu geschrieben mit /admin/"
# Blöcke herauslösen
awk -v d="$T" '/^server \{/{n++} {print > (d "/srv" n)}' "$NG"
HS=$(grep -l 'server_name matrix.gn.example;' "$T"/srv* | grep -v srv1 | head -1); WEB=$(grep -l 'server_name chat.gn.example;' "$T"/srv* | grep -v srv1 | head -1)
! grep -qE 'location [=^~ ]*/admin|_gn_admin|auth_request' "$HS" && has "$HS" 'location \^~ /_synapse/admin \{ return 404; \}'; t $(( $? == 0 )) "matrix.<domain>: kein /admin/, /_synapse/admin weiter 404"
! grep -q "proxy_pass" "$WEB" && has "$WEB" 'location \^~ /_synapse/ \{ return 404; \}'; t $(( $? == 0 )) "chat.<domain>: kein proxy_pass (Schnittstelle nur über PHP), übriges /_synapse 404"
command python3 -I - "$WEB" <<'PY'; t $(( $? == 0 )) "Tor (auth_request + 401/403-Seiten) in /admin/ UND /admin-api/, Prüf-Ort intern, Tor-Pfade ohne Tor"
import re, sys
s = open(sys.argv[1]).read()
def block(head):
    i = s.index(head); d = 0
    for j in range(i, len(s)):
        if s[j] == "{": d += 1
        elif s[j] == "}":
            d -= 1
            if d == 0: return s[i:j + 1]
    raise SystemExit("kein Block " + head)
for loc in ("location ^~ /admin/ {", "location ^~ /admin-api/ {", "location ^~ /_matrix/client/ {", "location ^~ /_synapse/admin/ {"):
    b = block(loc)
    for need in ("auth_request /_gn_admin/pruefen;", "error_page 401 = @gn_adm_anmelden;", "error_page 403 = @gn_adm_verweigert;", "access_log off;"):
        assert need in b, (loc, need)
    assert "auth_request off" not in b
a = block("location ^~ /admin/ {"); api = block("location ^~ /admin-api/ {")
assert "limit_except GET HEAD { deny all; }" in a and "frame-ancestors 'none'" in a and "script-src 'self';" in a and "unsafe-eval" not in a and "X-Frame-Options DENY" in a
for b in (api, block("location ^~ /_matrix/client/ {"), block("location ^~ /_synapse/admin/ {")):   # Synapse Admin braucht einen Ursprung ohne Pfad
    assert "GN_CHATADMIN api;" in b and "client_max_body_size 64k;" in b and "chatadmin-tor.php" in b and "proxy_pass" not in b and "return" not in b
p = block("location = /_gn_admin/pruefen {"); assert "internal;" in p and "GN_CHATADMIN pruefen;" in p and "fastcgi_pass_request_body off;" in p
v = block("location @gn_adm_verweigert {"); assert "if ($gn_adm_why = panik)" in v and "return 503" in v
for named in ("location @gn_adm_anmelden {", "location @gn_adm_verweigert {", "location = /_gn_admin/einlass {"):
    assert "access_log off;" in block(named), named   # Adresse kann ?loginToken=… bzw. das Einlass-Ticket tragen
assert "return" not in a and "return" not in api   # Sperren nie mit „return“ (liefe vor auth_request)
PY
MX_NOTAUS=1 mx_nginx_text 1 > "$T/ng-notaus"; ! has "$T/ng-notaus" 'GN-MATRIX-ADMIN|location [=^~ ]*/admin|_gn_admin|chatadmin' && has "$T/ng-notaus" 'GN-MATRIX-NOTAUS'
t $(( $? == 0 )) "Not-Aus von GhostChat: kein /admin/ (alles 503)"
mx_nginx_text 0 > "$T/ng-ohne"; ! has "$T/ng-ohne" 'location [=^~ ]*/admin|_gn_admin'; t $(( $? == 0 )) "ohne Zertifikat: kein /admin/"
( ARGS=(admin status); mx_adm_cmd ) > "$T/st1"; grep -q 'GhostChat-Admin: an' "$T/st1" && grep -q '(0640' "$T/st1" && grep -q 'auth_request' "$T/st1"; t $(( $? == 0 )) "status: an, Einstellung 0640, Tor"
# Pflege (ghostnode update): gleiche Generation, gleicher Schlüssel; erneutes „an“: neue Generation
mx_adm_pflege; [ "$(sed -n "s/^MXA_GEN='\(.*\)'$/\1/p" "$MX_ADM_ENV")" = "$GEN1" ] && grep -qF "MXA_KEY='$KEYV'" "$MX_ADM_ENV"; t $(( $? == 0 )) "Pflege: Generation + Schlüssel bleiben (Sitzungen laufen weiter)"
( ARGS=(admin an); mx_adm_cmd ) >/dev/null 2>&1; [ "$(sed -n "s/^MXA_GEN='\(.*\)'$/\1/p" "$MX_ADM_ENV")" != "$GEN1" ]; t $(( $? == 0 )) "erneut „an“: neue Generation (alte Tor-Sitzungen enden)"
grep -c 'curl ' "$LOG" | grep -qx 1; t $(( $? == 0 )) "Archiv nur einmal geladen (danach liegt es geprüft auf dem Server)"

# ---- echter nginx -t + echter nginx im Betrieb
if command -v openssl >/dev/null && [ -x /usr/sbin/nginx ] && /usr/sbin/nginx -V 2>&1 | grep -q -- '--with-http_auth_request_module'; then
    N=$T/ngx; mkdir -p "$N/conf" "$N/logs" "$N/le/matrix.gn.example" "$N/www/current" "$N/adm"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=matrix.gn.example -keyout "$N/le/matrix.gn.example/privkey.pem" -out "$N/le/matrix.gn.example/fullchain.pem" >/dev/null 2>&1
    cp /etc/nginx/fastcgi_params "$N/conf/"
    ln -s "$D" "$N/adm/current"
    ( MX_LE_LIVE=$N/le; MX_WEB_ROOT=$N/www; MX_ADM_ROOT=$N/adm; MX_ADM_SOCK=$N/web.sock; WEB_DIR=$N/web; mx_nginx_text 1 > "$N/conf/an.conf" )
    printf 'pid %s/logs/nginx.pid;\nerror_log %s/logs/error.log;\nevents {}\nhttp {\n    access_log off;\n    include %s/conf/an.conf;\n}\n' "$N" "$N" "$N" > "$N/conf/nginx-an.conf"
    sed -i "s#/var/log/nginx/#$N/logs/#g; s#root /var/www/letsencrypt;#root $N/www;#" "$N/conf/an.conf"
    out=$(/usr/sbin/nginx -t -p "$N" -c "$N/conf/nginx-an.conf" 2>&1); rc=$?
    t $(( rc == 0 )) "echter „nginx -t“: GhostChat mit /admin/ gültig $( [ $rc = 0 ] || echo "$out" | tail -2)"
    if [ "$(command id -u)" = 0 ] && command -v curl >/dev/null; then
        for mode in keine panik offen; do   # Tor-Attrappe: keine Sitzung (401), Not-Aus (403 + X-Gn-Why), Sitzung gültig (204)
            awk -v sock="unix:$N/web.sock;" '/^    location = \/_gn_admin\/pruefen/{loc="p"} /^    location @gn_adm_anmelden/{loc="a"} /^    }/{loc=""}
                index($0, "fastcgi_pass " sock) && loc=="p" { print "        proxy_pass http://127.0.0.1:18091;"; next }
                index($0, "fastcgi_pass " sock) && loc=="a" { print "        return 302 https://gn.example/chatadmin-gate.php?b=test;"; next } { print }' "$N/conf/an.conf" \
              | sed -e "/listen \[::\]/d; s#listen 80;#listen 127.0.0.1:18090;#; s#listen 443 ssl#listen 127.0.0.1:18493 ssl#" > "$N/conf/run.conf"
            case $mode in keine) r='return 401;' ;; panik) r='add_header X-Gn-Why panik always; return 403;' ;; offen) r='return 204;' ;; esac
            printf 'server { listen 127.0.0.1:18091; location / { %s } }\n' "$r" >> "$N/conf/run.conf"
            printf 'user root;\npid %s/logs/run.pid;\nerror_log %s/logs/run-error.log;\nevents {}\nhttp {\n    access_log off;\n    include %s/conf/run.conf;\n}\n' "$N" "$N" "$N" > "$N/conf/nginx-run.conf"
            if /usr/sbin/nginx -p "$N" -c "$N/conf/nginx-run.conf" 2>"$N/logs/start.err"; then
                q() { command curl --noproxy '*' -sk -X "$1" -m 5 -o /dev/null -w '%{http_code} %{redirect_url}' --path-as-is --resolve "$2:18493:127.0.0.1" "https://$2:18493$3" 2>/dev/null || echo 000; }
                bad=""
                case $mode in
                keine)
                    for p in /admin/ /admin/index.html /admin/config.json /admin/assets/index-Ab12_c.js /admin-api/_synapse/admin/v2/users /admin-api/_matrix/client/r0/login /_synapse/admin/v1/server_version /_matrix/client/r0/login; do
                        r=$(q GET chat.gn.example "$p"); case "$r" in "302 https://gn.example/chatadmin-gate.php"*) ;; *) bad="$bad GET$p→$r" ;; esac; done
                    r=$(q POST chat.gn.example /admin-api/_synapse/admin/v1/deactivate/x); case "$r" in "302 https://gn.example/chatadmin-gate.php"*) ;; *) bad="$bad POST-api→$r" ;; esac ;;
                panik)
                    for p in /admin/ /admin-api/_synapse/admin/v2/users /_synapse/admin/v2/users /_matrix/client/r0/login; do r=$(q GET chat.gn.example "$p"); case "$r" in "503 "*) ;; *) bad="$bad $p→$r" ;; esac; done ;;
                offen)
                    r=$(q GET chat.gn.example /admin/); case "$r" in "200 "*) ;; *) bad="$bad /admin/→$r" ;; esac
                    r=$(q POST chat.gn.example /admin/); case "$r" in "403 "*) ;; *) bad="$bad POST/admin/→$r" ;; esac
                    for p in /admin-api/_synapse/admin/v2/users /_synapse/admin/v2/users /_matrix/client/r0/login; do r=$(q GET chat.gn.example "$p"); case "$r" in "502 "*) ;; *) bad="$bad api$p→$r(erwartet 502: PHP-Pool fehlt im Test)" ;; esac; done ;;
                esac
                for h in chat.gn.example matrix.gn.example; do for p in /_synapse/admin/v1/server_version /_synapse/admin/v2/users //_synapse/admin/v1/rooms "/_synapse/%61dmin/v2/users" "/_synapse%2Fadmin/v2/users" "/_matrix/../_synapse/admin/v2/users" "/_matrix/%2e%2e/_synapse/admin/v2/users" "/_SYNAPSE/admin/v2/users"; do
                    r=$(q GET "$h" "$p"); case "$h $r" in *" 404 "*|*" 503 "*|*" 302 https://chat.gn.example/"|"chat.gn.example 502 "*|"chat.gn.example 302 https://gn.example/chatadmin-gate.php"*) ;; *) bad="$bad $h$p→$r" ;; esac; done; done   # chat: 502/302 = nur PHP bzw. Tor (dort gibt es kein proxy_pass)   # 302 = nicht an Synapse (Groß/Klein: Synapse kennt nur /_synapse)
                /usr/sbin/nginx -p "$N" -c "$N/conf/nginx-run.conf" -s stop 2>/dev/null; sleep 0.3
                [ -z "$bad" ]; t $(( $? == 0 )) "echter nginx ($mode): $(case $mode in keine) echo 'ohne Tor-Sitzung → Webseite (auch API)';; panik) echo 'Not-Aus → 503';; offen) echo 'Sitzung gültig → Dateien, API nur an PHP';; esac); /_synapse/admin überall 404 $bad"
            else
                echo "  (übersprungen: nginx ließ sich nicht starten – $(tail -1 "$N/logs/start.err"))"
            fi
        done
    fi
else
    echo "  (übersprungen: echter nginx mit auth_request oder openssl fehlt)"
fi

# ---- aus
: > "$OUT"
( ARGS=(admin aus); mx_adm_cmd ) >/dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && [ ! -e "$MX_ADM_ENV" ] && [ ! -e "$MX_ADM_ROOT" ] && ! has "$NG" 'GN-MATRIX-ADMIN|location [=^~ ]*/admin|_gn_admin' && has "$NG" 'location \^~ /_synapse/admin \{ return 404; \}'
t $(( $? == 0 )) "aus: Einstellung (Tor zu), Dateien und /admin/ weg; /_synapse/admin weiter 404"
( ARGS=(admin kaputt); mx_adm_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl → Hinweis"

echo "matrixadmin_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
