#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2317,SC1111
# SPDX-License-Identifier: AGPL-3.0-only
# Eigener PHP-Pool + Apache-Zeile für die Server-Schnittstelle und das Schlüsselpaar zum Versiegeln, wie „ghostnode update“ sie nachzieht
# (web_sozapi_migrate, setup_beweis_key) – nur Attrappen und Wegwerf-Ordner. Aufruf: bash tools/tests/gwfeed_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
OUT=$T/out; : > "$OUT"; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
for f in sozapi_pool_text web_sozapi_migrate setup_beweis_key; do eval "$(root_func "$f")"; done
php_ver() { echo 8.4; }; svc() { echo "$*" >> "$T/svc"; }; chown() { :; }
FPM_OK=1; APACHE_OK=1
tune_fpm_test() { [ "$FPM_OK" = 1 ]; }; apachectl() { [ "$APACHE_OK" = 1 ]; }
PHP_POOL_DIR=$T/pool; SOZAPI_SITE=$T/site.conf; mkdir -p "$PHP_POOL_DIR"
printf '[ghostnode]\nuser = ghostnode\nlisten = /run/php/ghostnode.sock\npm = dynamic\npm.max_children = 96\nenv[GN_HSTS_SUB] = 1\n' > "$PHP_POOL_DIR/ghostnode.conf"
alt() { printf '<VirtualHost *:80>\n    <FilesMatch "\\.php$">\n        SetHandler "proxy:unix:/run/php/ghostnode.sock|fcgi://localhost"\n    </FilesMatch>\n    LimitRequestBody 73400320\n</VirtualHost>\n' > "$SOZAPI_SITE"; cp "$SOZAPI_SITE" "$T/alt.conf"; }
N=$PHP_POOL_DIR/ghostnode-sozapi.conf
SOZAPI_SOCK=$T/sozapi.sock; SOZAPI_WARTE=0.01
socke() { python3 -I -c 'import socket,sys; s=socket.socket(socket.AF_UNIX); s.bind(sys.argv[1])' "$SOZAPI_SOCK"; }

alt; FPM_OK=0; : > "$T/svc"; web_sozapi_migrate; rc=$?
[ "$rc" = 1 ] && [ ! -e "$N" ] && cmp -s "$SOZAPI_SITE" "$T/alt.conf" && ! grep -q reload "$T/svc"; t $(( $? == 0 )) "Pool ungültig → zurückgebaut, Apache unberührt, nichts neu geladen"
# W4: der neue Pool lauscht nicht → Apache bleibt, Pool zurückgebaut
FPM_OK=1; : > "$T/svc"; : > "$OUT"; web_sozapi_migrate; rc=$?
[ "$rc" = 1 ] && [ ! -e "$N" ] && cmp -s "$SOZAPI_SITE" "$T/alt.conf" && ! grep -q 'reload apache2' "$T/svc" && grep -q 'antwortet nicht' "$OUT"; t $(( $? == 0 )) "Pool-Socket fehlt → Apache nicht umgestellt, Rückbau"
( sleep 0.3; socke ) & SOZAPI_WARTE=0.2 web_sozapi_migrate >/dev/null; rc=$?; wait
[ "$rc" = 0 ] && grep -q 'ghostnode-sozapi.sock' "$SOZAPI_SITE"; t $(( $? == 0 )) "Socket kommt kurz danach → es wird gewartet und umgestellt"
alt; rm -f "$N"
FPM_OK=1; APACHE_OK=0; web_sozapi_migrate; rc=$?
[ "$rc" = 1 ] && [ -s "$N" ] && cmp -s "$SOZAPI_SITE" "$T/alt.conf"; t $(( $? == 0 )) "Apache-configtest schlägt fehl → alter Server-Block zurück"
APACHE_OK=1; : > "$T/svc"; web_sozapi_migrate; rc=$?
[ "$rc" = 0 ] && grep -qx '    <FilesMatch "^sozapi\\.php$">' "$SOZAPI_SITE" && grep -q 'ghostnode-sozapi.sock|fcgi://sozapi' "$SOZAPI_SITE" && grep -q 'LimitRequestBody' "$SOZAPI_SITE" && grep -q 'reload apache2' "$T/svc"; t $(( $? == 0 )) "Apache-Zeile nachgezogen (nach dem PHP-Block), neu geladen"
grep -qx '\[ghostnode-sozapi\]' "$N" && grep -qx 'pm = ondemand' "$N" && grep -q 'env\[GN_HSTS_SUB\]' "$N" && ! grep -q 'max_children = 96' "$N"; t $(( $? == 0 )) "Pool: eigene Grenzen, Umgebung wie die Webseite"
cp "$SOZAPI_SITE" "$T/neu.conf"; : > "$T/svc"; web_sozapi_migrate
cmp -s "$SOZAPI_SITE" "$T/neu.conf" && ! grep -q reload "$T/svc" && [ "$(grep -c sozapi.sock "$SOZAPI_SITE")" = 1 ]; t $(( $? == 0 )) "zweiter Lauf: nichts geändert, nichts neu geladen"
echo 'env[NEU] = "1"' >> "$PHP_POOL_DIR/ghostnode.conf"; : > "$T/svc"; web_sozapi_migrate; grep -q 'env\[NEU\]' "$N" && grep -q 'reload php8.4-fpm' "$T/svc"; t $(( $? == 0 )) "geänderte Umgebung wird übernommen"
rm "$PHP_POOL_DIR/ghostnode.conf" "$N"; web_sozapi_migrate; [ $? = 0 ] && [ ! -e "$N" ]; t $(( $? == 0 )) "keine eigene Webseite → nichts anlegen"

if php -r 'exit(function_exists("sodium_crypto_box_keypair") ? 0 : 1);' 2>/dev/null; then
    CONF_DIR=$T/etc; APP_USER=$(id -gn); mkdir -p "$CONF_DIR"; setup_beweis_key; k=$(cat "$CONF_DIR/beweis.key"); setup_beweis_key
    [ "$(cat "$CONF_DIR/beweis.key")" = "$k" ] && [ "$(stat -c %a "$CONF_DIR/beweis.key")" = 600 ] && [ "$(stat -c %a "$CONF_DIR/beweis.pub")" = 640 ]; t $(( $? == 0 )) "Schlüsselpaar: privat 0600 und nie ersetzt, öffentlich 0640"
fi
src=$(root_func upd_run_webseite); grep -q 'setup_beweis_key' <<<"$src" && grep -q 'web_sozapi_migrate || true' <<<"$src" && [ "$(grep -n '^ *voice_web_env' <<<"$src" | cut -d: -f1)" -lt "$(grep -n '^ *web_sozapi_migrate' <<<"$src" | cut -d: -f1)" ]; t $(( $? == 0 )) "update (auch „update webseite“) zieht Schlüssel, Pool und Apache-Zeile nach"

echo "gwfeed_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
