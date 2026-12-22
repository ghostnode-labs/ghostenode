#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Datenschutz im Root-Script: nginx-Protokolle 14 Tage (Block „gn-weblogs“), Backup ohne Schlüssel laut und PHP ohne openssl = Fehler (Block „gn-check“).
# Nur Attrappen in einem Wegwerf-Ordner. Aufruf: bash tools/tests/datenschutz_root_test.sh < /dev/null
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
eval "$(root_block weblogs)"; eval "$(root_block check)"; eval "$(root_func conf_source_ok)"
D=$T/ds; mkdir -p "$D/d" "$D/logs" "$D/arch" "$D/bin"
O=$D/out; ok() { echo "OK $*" >> "$O"; }; warn() { echo "WARN $*" >> "$O"; }; fail() { echo "FAIL $*" >> "$O"; }; die() { echo "DIE $*" >> "$O"; exit 1; }
WL_DIR=$D/d; WL_CONF=$D/conf; WL_LOGS=$D/logs; printf 'include %s\n' "$D/d" > "$WL_CONF"
nginx() { :; }; VER=3.21.0; LR_ERR=
logrotate() { case "$1" in --version) echo "logrotate $VER" >&2 ;; -d) [ -z "$LR_ERR" ] || echo "$LR_ERR" >&2 ;; esac; return 0; }
: > "$O"; weblog_rotation; f=$WL_DIR/ghostnode-nginx
grep -qx "$D/logs/ghostnode-\*.log {" "$f" && grep -q '^	ignoreduplicates$' "$f" && grep -q '^	daily$' "$f" && grep -q '^	rotate 14$' "$f" && grep -q '^	maxage 14$' "$f" && grep -q '^	compress$' "$f"; t $(( $? == 0 )) "Webprotokolle: täglich, 14 Tage, komprimiert, nur ghostnode-*.log"
[ "$(stat -c %a "$f")" = 644 ]; t $(( $? == 0 )) "logrotate-Regel 0644"
[[ "ghostnode-nginx" < "nginx" ]]; t $(( $? == 0 )) "Name sortiert vor der Paketregel „nginx“"
: > "$O"; weblog_rotation; [ ! -s "$O" ]; t $(( $? == 0 )) "zweiter Lauf: nichts geändert"
echo '# eigene Regel' > "$f"; weblog_rotation; is "$(cat "$f")" "# eigene Regel" "eigene Regel der Besitzerin bleibt"
rm -f "$f"; LR_ERR="error: nginx:1 duplicate log entry for $D/logs/ghostnode-web.access.log"; : > "$O"; weblog_rotation
[ ! -e "$f" ] && grep -q '^WARN .*wieder entfernt' "$O"; t $(( $? == 0 )) "logrotate lehnt ab → Regel zurückgenommen (Paketregel bleibt heil)"
LR_ERR=; VER=3.19.0; : > "$O"; weblog_rotation; [ ! -e "$f" ] && grep -q '^WARN .*älter als 3.21' "$O"; t $(( $? == 0 )) "altes logrotate → keine zweite Regel, Hinweis"
# echtes logrotate (falls vorhanden): zusammen mit einer Paketregel für *.log kein Fehler, jede Datei genau einmal
unset -f logrotate; VER=
if command -v logrotate >/dev/null 2>&1 && wl_version_ok; then
    printf '%s/*.log {\n daily\n rotate 52\n}\n' "$D/logs" > "$D/d/nginx"; echo x > "$D/logs/access.log"; echo x > "$D/logs/ghostnode-web.access.log"
    : > "$O"; weblog_rotation
    out=$(logrotate -d -s "$D/state" "$WL_CONF" 2>&1); [ -f "$f" ] && ! grep -q '^error:' <<<"$out" && [ "$(grep -c '^considering log .*/ghostnode-web.access.log' <<<"$out")" = 1 ] && grep -q '^considering log .*/logs/access.log' <<<"$out"
    t $(( $? == 0 )) "echtes logrotate -d: kein doppelter Eintrag, access.log der Paketregel bleibt erfasst"
fi
BACKUP_RECIPIENTS=$D/rcpt; BACKUP_ARCH_DIR=$D/arch; BK_ROOT_UID=$(id -u)
age() { :; }
: > "$O"; bk_crypt_check
grep -q '^WARN BACKUPS UNVERSCHLÜSSELT' "$O" && grep -qF "echo 'age1…' >> $D/rcpt" "$O" && grep -q 'age-keygen -o' "$O" && grep -q 'ghostnode backup' "$O"; t $(( $? == 0 )) "ohne Schlüssel: laute Warnung mit genauen Befehlen"
echo quatsch > "$BACKUP_RECIPIENTS"; chmod 600 "$BACKUP_RECIPIENTS"; : > "$O"; bk_crypt_check; grep -q 'keinen gültigen öffentlichen Schlüssel' "$O"; t $(( $? == 0 )) "ungültiger Schlüssel wird gemeldet"
printf 'age1%s\n' "$(printf 'q%.0s' {1..58})" > "$BACKUP_RECIPIENTS"; chmod 666 "$BACKUP_RECIPIENTS"; : > "$O"; bk_crypt_check; grep -q 'für andere änderbar' "$O"; t $(( $? == 0 )) "beschreibbare Schlüsseldatei wird gemeldet"
chmod 600 "$BACKUP_RECIPIENTS"; : > "$O"; bk_crypt_check; grep -q '^OK Backups verschlüsselt' "$O" && ! grep -q '^WARN' "$O"; t $(( $? == 0 )) "mit Schlüssel: verschlüsselt"
echo geheim > "$D/arch/ghostnode-a.tar"; chmod 600 "$D/arch/ghostnode-a.tar"; : > "$O"; bk_crypt_check
! grep -q '^FAIL' "$O" && grep -q '1 unverschlüsselte Backup-Archive' "$O"; t $(( $? == 0 )) "Klartext-Archiv 0600: Hinweis, kein Fehler"
chmod 644 "$D/arch/ghostnode-a.tar"; : > "$O"; bk_crypt_check
grep -q '^FAIL 1 von 1' "$O" && [ "$(stat -c %a "$D/arch/ghostnode-a.tar")" = 644 ] && [ "$(cat "$D/arch/ghostnode-a.tar")" = geheim ]; t $(( $? == 0 )) "offene Rechte: Fehler mit Befehl, Archiv wird nicht angefasst"
php_ver() { echo 8.3; }; PHPRC_=0; php() { return "$PHPRC_"; }; FPM_M=$'Core\nopenssl\n'; php-fpm8.3() { printf '%s' "$FPM_M"; }
: > "$O"; php_openssl_check; grep -q '^OK PHP-Erweiterung openssl' "$O"; t $(( $? == 0 )) "openssl vorhanden"
PHPRC_=1; : > "$O"; php_openssl_check; grep -q '^FAIL PHP-Erweiterung openssl fehlt (CLI)' "$O"; t $(( $? == 0 )) "openssl fehlt (CLI) → Fehler"
PHPRC_=0; FPM_M=$'Core\njson\n'; : > "$O"; php_openssl_check; grep -q '^FAIL .*(PHP-FPM)' "$O"; t $(( $? == 0 )) "openssl fehlt (PHP-FPM) → Fehler"
echo "datenschutz_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
