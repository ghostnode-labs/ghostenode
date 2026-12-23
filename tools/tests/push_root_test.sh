#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für GhostPush (Block „gn-push“ + server/libexec/ghostnode-push.sh) – nur mit Attrappen: systemctl/runuser/curl/certbot/nginx sind
# Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc, nie echte Konten.   bash tools/tests/push_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
PUSH_DIR=$T/opt/ntfy; PUSH_CONF_DIR=$T/etc-gn-ntfy/gn-ntfy; PUSH_DATA=$T/var/ghostnode-ntfy; PUSH_UNIT_DIR=$T/systemd; PUSH_NGINX_DIR=$T/nginx
PUSH_LE_LIVE=$T/le; PUSH_ACME=$T/acme; PUSH_HELPER=$T/sbin/ghostnode-push-melden; PUSH_FREE_DIR=$T
mkdir -p "$T/opt" "$T/sbin" "$PUSH_UNIT_DIR" "$T/web/tools" "$T/rel/v2.39.0"; cp "$HERE/../ghostpush.php" "$T/web/tools/"
WEB_DIR=$T/web; APP_USER=ghostnode; DOMAIN=example.org; HAS_SYSTEMD=1; FRONT=nginx; NO_TLS=0; LE_EMAIL=x@example.invalid; ARGS=()
PUSH_BASE_URL=file://$T/rel
GN_MOD_DIR=$HERE/../../server/module
eval "$(root_func save_kv)"
eval "$(root_func gn_libexec_install)"
eval "$(sed -n '/^PUSH_[A-Z0-9_]*=/p' "$GN_MOD_DIR/80-push.sh" | grep -E '^PUSH_(VERSION|SHA256|PORT|USER|UNIT=|NAME)')"
eval "$(root_block push)"
declare -F cmd_push push_install push_nginx_conf push_remove push_accounts >/dev/null; t $(( $? == 0 )) "gn-push-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }; svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }
need_port() { echo "need_port $*" >> "$LOG"; }; is_active() { return 0; }; systemctl() { echo "systemctl $*" >> "$LOG"; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }; want() { return 0; }; sleep() { :; }
DNS=1; dns_ok() { [ "$DNS" = 1 ]; }
dpkg() { echo amd64; }
rand() { echo "Zufall$RANDOM$RANDOM"; }
certbot() { echo "certbot $*" >> "$LOG"; case "$*" in *certonly*) mkdir -p "$PUSH_LE_LIVE/push.example.org"; echo x > "$PUSH_LE_LIVE/push.example.org/fullchain.pem"; echo x > "$PUSH_LE_LIVE/push.example.org/privkey.pem" ;; esac; }
nginx() { return 0; }
TOK1=tk_$(printf 'a%.0s' {1..29}); TOK2=tk_$(printf 'b%.0s' {1..29})
API=000
curl() {   # Attrappe nur für den lokalen Dienst; Downloads (file://) laufen mit dem echten curl
    case "$*" in
        *file://*) command curl "$@" ;;
        *"/v1/health"*) echo "curl $*" >> "$LOG"; printf '{"healthy":true}' ;;
        *"/v1/users"*) echo "curl $*" >> "$LOG"; printf '%s' "$API" ;;
        *) echo "curl $*" >> "$LOG" ;;
    esac
}
runuser() {   # „runuser -u BENUTZER -- befehl …“ – Umgebung bleibt erhalten; Passwörter dürfen nie in Argumenten stehen
    local u=$2; shift 3; echo "runuser $u $*" >> "$LOG"; "$@"
}

# ---- ntfy-Attrappe als Release-Archiv
R=$T/rel/v2.39.0; mkdir -p "$T/pack/ntfy_2.39.0_linux_amd64"
cat > "$T/pack/ntfy_2.39.0_linux_amd64/ntfy" <<EOS
#!/bin/sh
echo "ntfy \$*" >> "$LOG"
case "\$1 \$4 \$5" in
    "user add --role=admin") printf '%s' "\$NTFY_PASSWORD" > "$T/pw-admin" ;;
    "user add gn-send") printf '%s' "\$NTFY_PASSWORD" > "$T/pw-send" ;;
    "token add gn-admin") echo "token $TOK1 created for user gn-admin, never expires" >&2 ;;
    "token add gn-send") echo "token $TOK2 created for user gn-send, never expires" >&2 ;;
esac
exit 0
EOS
chmod 755 "$T/pack/ntfy_2.39.0_linux_amd64/ntfy"
tar -czf "$R/ntfy_2.39.0_linux_amd64.tar.gz" -C "$T/pack" ntfy_2.39.0_linux_amd64
GOOD=$(sha256sum "$R/ntfy_2.39.0_linux_amd64.tar.gz" | cut -d' ' -f1)

# ---- Pins
[[ "$PUSH_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "$PUSH_SHA256_AMD64" =~ ^[0-9a-f]{64}$ && "$PUSH_SHA256_ARM64" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "Version und beide Prüfsummen fest eingetragen"
grep -q '18140' <<<"$PUSH_PORT"; t $(( $? == 0 )) "Port 18140"

# ---- falsche Prüfsumme → nichts installiert
( PUSH_SHA256_AMD64=$(printf '0%.0s' {1..64}); push_download ) 2>/dev/null; t $(( $? != 0 )) "falsche Prüfsumme bricht ab"
[ ! -e "$PUSH_DIR/ntfy" ] && [ ! -e "$PUSH_DIR/ntfy-2.39.0/ntfy" ] && has "$OUT" 'DIE Prüfsumme'; t $(( $? == 0 )) "… ohne etwas abzulegen"

# ---- Einrichten
PUSH_SHA256_AMD64=$GOOD
: > "$OUT"; : > "$LOG"
( push_install ) > "$T/stdout" 2>&1; t $(( $? == 0 )) "install läuft durch ($(cat "$T/stdout" | head -3))"
[ -x "$PUSH_DIR/ntfy-2.39.0/ntfy" ] && [ "$(readlink "$PUSH_DIR/ntfy")" = ntfy-2.39.0/ntfy ]; t $(( $? == 0 )) "Programm je Version, Verweis"
Y=$PUSH_CONF_DIR/server.yml
for l in 'auth-default-access: "deny-all"' 'listen-http: "127.0.0.1:18140"' 'enable-signup: false' 'enable-login: false' 'web-root: "disable"' 'cache-duration: "12h"' 'base-url: "https://push.example.org"' 'behind-proxy: true' 'log-level: "warn"'; do
    grep -qxF "$l" "$Y"; t $(( $? == 0 )) "server.yml: $l"
done
! grep -qE '^(upstream|attachment|web-push|smtp|firebase|twilio)' "$Y"; t $(( $? == 0 )) "server.yml: kein upstream zu ntfy.sh, keine Anhänge, kein Web-Push/SMTP"
U=$PUSH_UNIT_DIR/ghostnode-push.service
for l in 'User=gn-ntfy' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'CapabilityBoundingSet=' 'MemoryMax=256M' 'IPAddressDeny=any' 'IPAddressAllow=localhost'; do grep -qxF "$l" "$U"; t $(( $? == 0 )) "Unit: $l"; done
E=$CONF_DIR/ntfy.env
[ "$(stat -c %a "$E")" = 640 ] && has "$LOG" "chown root:ghostnode $E"; t $(( $? == 0 )) "ntfy.env 0640 root:ghostnode"
has "$E" "^PUSH_ADMIN_TOKEN='$TOK1'$" && has "$E" "^PUSH_SEND_TOKEN='$TOK2'$" && has "$E" "^PUSH_URL='https://push.example.org'$" && has "$E" "^PUSH_SITE='https://example.org'$"; t $(( $? == 0 )) "ntfy.env: Tokens und Adressen"
! grep -qE "$TOK1|$TOK2" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "Token nie auf dem Bildschirm, in Argumenten oder Protokollen"
PW1=$(cat "$T/pw-admin"); PW2=$(cat "$T/pw-send")
[ -n "$PW1" ] && [ -n "$PW2" ] && ! grep -qF -e "$PW1" -e "$PW2" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "Passwörter nur über die Umgebung"
has "$LOG" "ntfy access --config $Y gn-send gn_\* write-only"; t $(( $? == 0 )) "Sende-Konto darf nur gn_* schreiben"
[ -x "$PUSH_HELPER" ] && ! grep -q '@[A-Z_]*@' "$PUSH_HELPER" && grep -q "WEB=\${GNP_WEB:-$WEB_DIR}" "$PUSH_HELPER"; t $(( $? == 0 )) "Helfer installiert, Platzhalter ersetzt"
has "$PUSH_UNIT_DIR/ghostnode-push-lauf.timer" 'OnUnitInactiveSec=1min' && has "$LOG" 'enable --now ghostnode-push-lauf.timer'; t $(( $? == 0 )) "Timer jede Minute"
H=$CONF_DIR/backup.d/push.sh
bash -n "$H" && has "$H" 'push-benutzer.db' && ! has "$H" 'cache.db' && has "$H" 'PUSH_BACKUP_FEHLER=1'; t $(( $? == 0 )) "Backup-Haken: Benutzer und Einstellungen, keine Nachrichten"

# Backup-Haken wirklich ausführen
mkdir -p "$PUSH_DATA"; python3 -I -c 'import sqlite3, sys; c = sqlite3.connect(sys.argv[1]); c.execute("create table u(n)"); c.execute("insert into u values (1)"); c.commit()' "$PUSH_DATA/user.db"
( W=$T/bk; mkdir -p "$W"; PUSH_BACKUP_FEHLER=0; . "$H"; [ "$PUSH_BACKUP_FEHLER" = 0 ] && [ -s "$W/push-benutzer.db" ] && [ -s "$W/push-server.yml" ] ); t $(( $? == 0 )) "Backup-Haken kopiert die Datenbank"

# ---- nginx
N=$PUSH_NGINX_DIR/sites-available/ghostnode-push.conf
has "$N" 'server_name push.example.org;' && has "$N" 'return 404;' && has "$N" 'access_log off;'; t $(( $? == 0 )) "nginx: eigener Block, ohne Zugriffsprotokoll"
[ "$(grep -c 'proxy_pass ' "$N")" = 3 ] && [ "$(grep -c 'limit_except GET OPTIONS { deny all; }' "$N")" = 3 ]; t $(( $? == 0 )) "nginx: drei Weiterleitungen, alle nur lesend"
! grep -qE 'location[^{]*(users|account|metrics)|publish|location / \{ proxy' "$N"; t $(( $? == 0 )) "nginx: keine Verwaltung, keine Veröffentlichung"
has "$N" 'proxy_set_header X-Forwarded-For \$remote_addr;' && ! grep -q 'proxy_add_x_forwarded_for' "$N"; t $(( $? == 0 )) "nginx: Absender-IP nur aus der Verbindung"
grep -qF 'if ($request_uri !~ "^/([-_A-Za-z0-9/,]|%2[Cc])*(\?[^#]*)?$") { return 404; }' "$N"; t $(( $? == 0 )) "nginx: nur eindeutige Schreibweisen erreichen den Dienst"
has "$N" 'proxy_set_header Upgrade \$http_upgrade;' && has "$N" 'proxy_buffering off;'; t $(( $? == 0 )) "nginx: WebSocket und Streaming"
has "$LOG" 'certbot certonly .*-d push.example.org'; t $(( $? == 0 )) "eigenes Zertifikat"
push_nginx_conf push.example.org 0 > "$T/notls.conf"
! has "$T/notls.conf" 'proxy_pass' && has "$T/notls.conf" 'return 503;'; t $(( $? == 0 )) "ohne Zertifikat nur 503, nie unverschlüsselt weiterleiten"

# ---- wiederholbar: gültiger Zugang bleibt
API=200; : > "$LOG"
( push_install ) >/dev/null 2>&1; t $(( $? == 0 )) "zweiter Lauf"
! has "$LOG" 'ntfy user add' && ! has "$LOG" 'token'; t $(( $? == 0 )) "gültiger Zugang bleibt (keine neuen Konten/Token)"
: > "$LOG"; ( ARGS=(update --neu); push_install ) >/dev/null 2>&1; has "$LOG" 'user --config .* del gn-admin' && has "$LOG" 'token --config .* add gn-send'; t $(( $? == 0 )) "update --neu: frische Dienst-Zugänge"

# ---- Versionswechsel: neue Version startet nicht → zurück auf die alte samt Benutzer-Datenbank; gelungen → nur zwei Versionen bleiben
mkdir -p "$PUSH_DIR/ntfy-2.38.0" "$PUSH_DIR/ntfy-2.37.0"; cp "$PUSH_DIR/ntfy-2.39.0/ntfy" "$PUSH_DIR/ntfy-2.38.0/ntfy"; ln -sfn ntfy-2.38.0/ntfy "$PUSH_DIR/ntfy"
echo alt > "$PUSH_DATA/user.db"; : > "$OUT"
( push_health() { [ "$(readlink "$PUSH_DIR/ntfy")" = ntfy-2.38.0/ntfy ]; }; svc() { echo "svc $*" >> "$LOG"; [ "$1" != restart ] || [ "$(readlink "$PUSH_DIR/ntfy")" != ntfy-2.39.0/ntfy ] || echo neu > "$PUSH_DATA/user.db"; }; push_install ) >/dev/null 2>&1; t $(( $? != 0 )) "Versionswechsel gescheitert: Fehler"
[ "$(readlink "$PUSH_DIR/ntfy")" = ntfy-2.38.0/ntfy ] && [ "$(cat "$PUSH_DATA/user.db")" = alt ] && has "$OUT" 'zurück auf ntfy-2.38.0'; t $(( $? == 0 )) "… altes Programm und alte Benutzer-Datenbank gelten wieder"
: > "$LOG"; ( push_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Versionswechsel gelungen"
[ "$(readlink "$PUSH_DIR/ntfy")" = ntfy-2.39.0/ntfy ] && [ -d "$PUSH_DIR/ntfy-2.38.0" ] && [ ! -e "$PUSH_DIR/ntfy-2.37.0" ] && [ ! -e "$PUSH_DATA/user.db.vorher" ]; t $(( $? == 0 )) "… laufende und vorige Version bleiben, ältere weg"
! grep -E "user.db" "$LOG" | grep -vq '^runuser gn-ntfy '; t $(( $? == 0 )) "Dateien im Ordner des Dienstes fasst nur sein Benutzer an"
DNS=0; : > "$OUT"; rm -rf "$PUSH_LE_LIVE"; ( push_install ) >/dev/null 2>&1; has "$OUT" 'zeigt \(noch\) nicht'; t $(( $? == 0 )) "ohne DNS nur ein Hinweis"; DNS=1
( ARGS=(--host=example.org); push_host ) >/dev/null 2>&1; t $(( $? != 0 )) "Adresse der Webseite wird abgelehnt"
( ARGS=(--host='x y;rm'); push_host ) >/dev/null 2>&1; t $(( $? != 0 )) "ungültige Adresse abgelehnt"
[ "$(ARGS=(); push_host)" = push.example.org ]; t $(( $? == 0 )) "Standard push.<domain>"

# ---- entfernen
( ARGS=(); push_remove < /dev/null ) >/dev/null 2>&1; t $(( $? != 0 )) "ohne --ja nichts"
[ -f "$E" ]; t $(( $? == 0 )) "… alles noch da"
( ARGS=(--ja); push_remove ) >/dev/null 2>&1; t $(( $? == 0 )) "remove --ja"
[ ! -e "$E" ] && [ ! -e "$N" ] && [ ! -e "$U" ] && [ ! -e "$PUSH_HELPER" ] && [ ! -e "$H" ] && [ ! -e "$PUSH_DIR" ]; t $(( $? == 0 )) "Dienst, Zugang, nginx, Helfer, Haken, Programm weg"
mkdir -p "$PUSH_DATA"; ( ARGS=(--ja); push_remove ) >/dev/null 2>&1 && [ ! -e "$PUSH_DATA" ]; t $(( $? == 0 )) "abgebrochenes Entfernen lässt sich wiederholen"
( ARGS=(--ja); push_remove ) >/dev/null 2>&1; t $(( $? != 0 )) "… danach nichts mehr zu entfernen"
( push_installed ); t $(( $? != 0 )) "danach nicht eingerichtet (update richtet nicht wieder ein)"

# ---- Server-Helfer (Lauf als root)
H=$T/helper.sh; sed -e "s#@WEB_DIR@#$T/web#" -e 's#@APP_USER@#ghostnode#' -e "s#@PUSH_ENV@#$T/helper.env#" "$HERE/../../server/libexec/ghostnode-push.sh" > "$H"
: > "$T/helper.env"; mkdir -p "$T/bin" "$T/cron" "$T/bkdir" "$T/gnps"
cat > "$T/bin/runuser" <<EOS
#!/bin/sh
shift 3; echo "\$@" >> "$T/php.log"
EOS
cat > "$T/bin/systemctl" <<EOS
#!/bin/sh
case "\$1 \$3" in
    "is-enabled nginx") exit 0 ;; "is-enabled mariadb") exit 0 ;; "is-enabled "*) exit 1 ;;
    "is-active mariadb") [ ! -f "$T/db-down" ] ;; "is-active "*) exit 0 ;;
esac
EOS
cat > "$T/bin/df" <<EOS
#!/bin/sh
echo "Filesystem 1024-blocks Used Available Capacity Mounted"; echo "/dev/vda 100 90 10 \$(cat "$T/pct")% /"
EOS
cat > "$T/bin/fail2ban-client" <<EOS
#!/bin/sh
if [ -z "\$2" ]; then echo "  \\\`- Jail list:   sshd"; else echo "   |- Total banned: \$(cat "$T/bans")"; fi
EOS
chmod 755 "$T/bin/"*
echo 50 > "$T/pct"; echo 1 > "$T/bans"
run() { : > "$T/php.log"; rm -f "$T/gnps/last-slow"; env PATH="$T/bin:$PATH" GNP_STATE="$T/gnps" GNP_CRON_STATE="$T/cron" GNP_BACKUP_DIR="$T/bkdir" bash "$H" "${@:-lauf}"; }
melden() { grep -c -- "ghostpush.php melden $1" "$T/php.log" || true; }
run; t $(( $? == 0 )) "Helfer: Lauf ok"
grep -q 'ghostpush.php lauf' "$T/php.log" && [ "$(grep -c melden "$T/php.log")" = 0 ]; t $(( $? == 0 )) "alles gut: nur die Warteschlange"
touch "$T/db-down"; run; [ "$(melden 'dienst_aus datenbank')" = 0 ]; t $(( $? == 0 )) "1. Fehlschlag: noch nichts"
run; [ "$(melden 'dienst_aus datenbank')" = 1 ]; t $(( $? == 0 )) "2. Fehlschlag: Dienst ausgefallen"
run; [ "$(melden 'dienst_aus datenbank')" = 0 ]; t $(( $? == 0 )) "nicht doppelt"
rm "$T/db-down"; run; [ "$(melden 'dienst_ok datenbank')" = 1 ]; t $(( $? == 0 )) "läuft wieder"
echo "1700000000 2" > "$T/cron/cron-backup.status"; run; [ "$(melden backup_fehler)" = 1 ]; t $(( $? == 0 )) "Backup-Fehler aus dem Cron-Protokoll"
run; [ "$(melden backup_fehler)" = 0 ]; t $(( $? == 0 )) "gleicher Lauf nur einmal"
echo "1700000100 75" > "$T/cron/cron-backup.status"; run; [ "$(melden backup_fehler)" = 0 ]; t $(( $? == 0 )) "„läuft schon“ (75) ist kein Fehler"
echo "1700000200 1" > "$T/cron/cron-update.status"; run; [ "$(melden update_fehler)" = 1 ]; t $(( $? == 0 )) "Update-Fehler"
echo 90 > "$T/pct"; run; [ "$(melden platte_voll)" = 1 ]; t $(( $? == 0 )) "Platte ab 85 %"
run; [ "$(melden platte_voll)" = 0 ]; t $(( $? == 0 )) "… nur beim Ansteigen"
echo 97 > "$T/pct"; run; [ "$(melden platte_kritisch)" = 1 ]; t $(( $? == 0 )) "Platte ab 95 %"
echo 30 > "$T/bans"; run; [ "$(melden server_angriff)" = 1 ]; t $(( $? == 0 )) "fail2ban: viele neue Sperren als Sammelmeldung"
touch -d '3 days ago' "$T/bkdir/ghostnode-x.tar"; run; [ "$(melden backup_alt)" = 1 ]; t $(( $? == 0 )) "letztes Backup zu alt"
run; [ "$(melden backup_alt)" = 0 ]; t $(( $? == 0 )) "… höchstens einmal am Tag"
: > "$T/php.log"; env PATH="$T/bin:$PATH" GNP_STATE="$T/gnps" bash "$H" melden 'x;rm -rf' 'y z' ; [ ! -s "$T/php.log" ]; t $(( $? == 0 )) "Helfer: nur feste Formen"
rm "$T/helper.env"; : > "$T/php.log"; run; t $(( $? == 0 )) "ohne Einrichtung ruhig"; [ ! -s "$T/php.log" ]; t $(( $? == 0 )) "… nichts aufgerufen"

# ---- Verteilung und Einbindung
has "$RSRC" 'if push_installed; then \( push_install \)'; t $(( $? == 0 )) "ghostnode update nur, wenn eingerichtet"
has "$RSRC" '^    push\) .*cmd_push'; t $(( $? == 0 )) "Befehl ghostnode push"
has "$RSRC" 'push_check   # '; t $(( $? == 0 )) "ghostnode check prüft mit"

CMD=push; eval "$(root_func gn_lock_readonly)"
ARGS=(status); gn_lock_readonly && ARGS=(test) && gn_lock_readonly && ARGS=(check) && gn_lock_readonly; t $(( $? == 0 )) "status/check/test ohne globale Sperre"
ARGS=(update); ! gn_lock_readonly && ARGS=(remove) && ! gn_lock_readonly; t $(( $? == 0 )) "update/remove mit globaler Sperre"

echo "push_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
