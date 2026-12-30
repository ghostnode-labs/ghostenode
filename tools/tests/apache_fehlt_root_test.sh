#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016   # Variablen werden im eval-geladenen Heredoc gelesen
# Fehlende .php-Dateien laufen wie jede fehlende Adresse über „ErrorDocument 404 /go.php“ (nicht „File not found.“ von PHP-FPM), ohne
# vorhandene PHP-Dateien, PATH_INFO, Rewrite-Regeln oder den eigenen sozapi-Pool zu verändern. Echter Apache + echtes PHP-FPM mit dem
# VirtualHost aus setup_web und der .htaccess der Webseite (nur 127.0.0.1, Wegwerf-Ordner); die PHP-Dateien sind Attrappen.
# Aufruf: bash tools/tests/apache_fehlt_root_test.sh < /dev/null
#   GN_APACHE, GN_APACHE_MODULES, GN_PHP_FPM: andere Orte (sonst /usr/sbin); ohne Apache/FPM wird der echte Lauf übersprungen.
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
T=$(mktemp -d); AP_PID=''; FPM_PID=''
. "$HERE/lib/rootsrc.sh"
cleanup() { [ -n "$AP_PID" ] && kill "$AP_PID" 2>/dev/null; [ -n "$FPM_PID" ] && kill "$FPM_PID" 2>/dev/null; sleep 0.3; rm -rf "${T:?}"; }
trap cleanup EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
OUT=$T/out; : > "$OUT"; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; svc() { echo "$*" >> "$T/svc"; }
for f in web_php_fehlt_lines web_php_fehlt_migrate; do eval "$(root_func "$f")"; done
declare -F web_php_fehlt_lines web_php_fehlt_migrate >/dev/null; t $(( $? == 0 )) "Funktionen gefunden"

# ---- Nachziehen bei „update“ (Attrappen)
APACHE_OK=1; apachectl() { [ "$APACHE_OK" = 1 ]; }
SOZAPI_SITE=$T/site.conf
alt() { printf '<VirtualHost *:80>\n    <FilesMatch "\\.php$">\n        SetHandler "proxy:unix:/run/php/ghostnode.sock|fcgi://localhost"\n    </FilesMatch>\n</VirtualHost>\n' > "$SOZAPI_SITE"; cp "$SOZAPI_SITE" "$T/alt.conf"; }
alt; APACHE_OK=0; web_php_fehlt_migrate; rc=$?; [ "$rc" = 1 ] && cmp -s "$SOZAPI_SITE" "$T/alt.conf"; t $(( $? == 0 )) "configtest schlägt fehl → alter Stand"
APACHE_OK=1; : > "$T/svc"; web_php_fehlt_migrate; rc=$?
[ "$rc" = 0 ] && grep -qF -- '! -f %{REQUEST_FILENAME}' "$SOZAPI_SITE" && [ "$(tail -n 1 "$SOZAPI_SITE")" = '</VirtualHost>' ] && grep -q 'reload apache2' "$T/svc"; t $(( $? == 0 )) "Regel nachgezogen, neu geladen"
cp "$SOZAPI_SITE" "$T/neu.conf"; : > "$T/svc"; web_php_fehlt_migrate; cmp -s "$SOZAPI_SITE" "$T/neu.conf" && [ ! -s "$T/svc" ]; t $(( $? == 0 )) "zweiter Lauf: nichts geändert"
grep -q 'web_php_fehlt_migrate' <<<"$(root_func upd_run_webseite)"; t $(( $? == 0 )) "Teil von „update“"

# ---- VirtualHost aus setup_web (Heredoc ausgewertet)
DOMAIN=example.org; vh='127.0.0.1:@PORT@'; extra=''; WEB_DIR=$T/web; export APACHE_LOG_DIR=$T/log   # Apache liest ${APACHE_LOG_DIR} aus der Umgebung
body=$(root_func setup_web | awk '/cat > \/etc\/apache2\/sites-available\/ghostnode.conf <<EOF$/ {f=1; next} f && /^EOF$/ {exit} f {print}')
[ "$(printf '%s\n' "$body" | wc -l)" -gt 20 ] && grep -qF 'web_php_fehlt_lines' <<<"$body"; t $(( $? == 0 )) "VirtualHost in setup_web enthält die Regel"

APACHE=${GN_APACHE:-/usr/sbin/apache2}; MODS=${GN_APACHE_MODULES:-/usr/lib/apache2/modules}
FPM=${GN_PHP_FPM:-$(ls /usr/sbin/php-fpm* 2>/dev/null | tail -n 1)}
if [ -x "$APACHE" ] && [ -f "$MODS/mod_proxy_fcgi.so" ] && [ -x "$FPM" ]; then
    mkdir -p "$WEB_DIR/sub" "$T/log"; cp "$REPO/.htaccess" "$WEB_DIR/"
    printf '%s\n' '<?php http_response_code(404); echo "GO ", $_SERVER["REDIRECT_URL"] ?? "?";' > "$WEB_DIR/go.php"
    for f in index l sozapi u sub/da; do printf '%s\n' "<?php /* geheim */ echo 'RUN $f pool=', getenv('GN_POOL'), ' info=', \$_SERVER['PATH_INFO'] ?? '', ' q=', \$_SERVER['QUERY_STRING'] ?? '';" > "$WEB_DIR/$f.php"; done
    ln -s index.php "$WEB_DIR/link.php"
    P=$(python3 -I -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
    { echo "[global]"; echo "error_log = $T/log/fpm.log"
      for p in web:ghostnode sozapi:ghostnode-sozapi; do
          printf '[%s]\nlisten = %s\nlisten.mode = 0666\npm = static\npm.max_children = 2\nenv[GN_POOL] = %s\n' "${p%:*}" "$T/${p#*:}.sock" "${p%:*}"
          [ "$(id -u)" = 0 ] && printf 'user = root\ngroup = root\n'
      done; } > "$T/fpm.conf"
    "$FPM" -n -F -R -y "$T/fpm.conf" > "$T/log/fpm.out" 2>&1 & FPM_PID=$!
    {
        for m in mpm_event authz_core dir mime alias rewrite headers setenvif proxy proxy_fcgi; do [ -f "$MODS/mod_$m.so" ] && echo "LoadModule ${m}_module $MODS/mod_$m.so"; done
        echo "ServerName localhost"; echo "PidFile $T/apache.pid"; echo "ErrorLog $T/log/apache.log"; echo "DefaultRuntimeDir $T"
        echo "Listen 127.0.0.1:$P"; echo "TypesConfig /etc/mime.types"; echo 'LogFormat "%h %>s" combined'
        # als root braucht Apache einen anderen Benutzer für seine Arbeiter
        [ "$(id -u)" = 0 ] && printf 'User nobody\nGroup nogroup\n'
        eval "cat <<GNVH
$(printf '%s\n' "$body" | sed -e "s#/run/php/#$T/#g" -e '/IncludeOptional/d' -e '/Protocols /d')
GNVH"
    } | sed "s/@PORT@/$P/" > "$T/apache.conf"
    chmod -R a+rX "$T"
    for _ in $(seq 1 40); do [ -S "$T/ghostnode.sock" ] && [ -S "$T/ghostnode-sozapi.sock" ] && break; sleep 0.1; done
    "$APACHE" -f "$T/apache.conf" -DFOREGROUND > "$T/log/apache.out" 2>&1 & AP_PID=$!
    for _ in $(seq 1 40); do (exec 3<>"/dev/tcp/127.0.0.1/$P") 2>/dev/null && break; sleep 0.1; done
    erwarte() {   # erwarte PFAD CODE TEXT [curl-Optionen]
        local c; : > "$T/b"; c=$(curl --noproxy '*' -s -m 10 --path-as-is -o "$T/b" -w '%{http_code}' "${@:4}" "http://127.0.0.1:$P$1")
        [ "$c" = "$2" ] && grep -qF -- "$3" "$T/b" && ! grep -qE '<\?php|geheim|File not found' "$T/b"; t $(( $? == 0 )) "$1 → $2 „$3“ (bekommen $c „$(head -c 120 "$T/b")“)"
    }
    erwarte /index.php 200 'RUN index pool=web'
    erwarte / 200 'RUN index pool=web'
    erwarte /sub/da.php 200 'RUN sub/da pool=web'
    erwarte /link.php 200 'RUN index pool=web'
    erwarte /sozapi.php 200 'RUN sozapi pool=sozapi'
    erwarte /index.php/a/b 200 'info=/a/b'
    erwarte '/index.php?x=1' 200 'q=x=1'
    erwarte /l/abc 200 'RUN l pool=web'
    erwarte /u/name 200 'RUN u pool=web'
    erwarte /nope.php 404 'GO /nope.php'
    erwarte '/nope.php?x=1' 404 'GO /nope.php'
    erwarte /sub/nope.php 404 'GO /sub/nope.php'
    erwarte /nope.php/x 404 'GO /nope.php/x'
    erwarte /nope.php 404 'GO /nope.php' -X POST -d a=1
    erwarte /nope 404 'GO /nope'
    erwarte /wp-login.php 404 'GO /wp-login.php'
    [ "$FAILN" = 0 ] || tail -n 5 "$T"/log/*
else
    echo "übersprungen: echter Apache-Lauf (apache2 mit mod_proxy_fcgi oder php-fpm fehlt)"
fi
echo "apache_fehlt_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
