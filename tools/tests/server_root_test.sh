#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; $? nach Bedingungen ist Absicht
# Tests für server/ghostnode-root.sh – nur mit Mocks (falsches /proc/meminfo, Kernzahl, Worker-Größen, php-fpm/MariaDB als Platzhalter).
# Fasst nie /etc, laufende Dienste oder echte Datenbanken an. Aufruf: bash tools/tests/server_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

# ---- Syntax
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block „gn-tune“ herauslösen, Umgebung nachbilden
eval "$(root_block tune)"
declare -F tune_calc >/dev/null; t $(( $? == 0 )) "gn-tune-Block gefunden"
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; TUNE_CONF=$CONF_DIR/tune.conf
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
SVC_LOG=$T/svc.log; : > "$SVC_LOG"; svc() { echo "$*" >> "$SVC_LOG"; }
WANT="web db"; want() { [[ " $WANT " == *" $1 "* ]]; }
php_ver() { echo 8.2; }
tune_worker_rss_kb() { :; }   # keine laufenden Worker → 64 MB angenommen
calc() { tune_load; tune_calc "$@"; echo "$TUNE_PM_MAX/$TUNE_PM_START/$TUNE_PM_MIN/$TUNE_PM_MAXSPARE/$TUNE_PM_REQ db=$TUNE_DB_POOL_MB conn=$TUNE_DB_CONN"; }

# ---- Formel (Zielserver: 16 Kerne, 62 GB = 63488 MB)
is "$(calc 63488 16 64 1 0)" "96/20/8/32/1000 db=15360 conn=160" "16 Kerne/62 GB, MariaDB, ohne Spielserver"
is "$(calc 63488 16 64 1 1)" "96/20/8/32/1000 db=9216 conn=160" "16 Kerne/62 GB, MariaDB, mit Wings (50 % Reserve)"
is "$(calc 63488 16 64 0 0)" "96/20/8/32/1000 db=0 conn=0" "16 Kerne/62 GB, SQLite (keine DB-Werte)"
is "$(calc 63488 16 400 1 1)" "20/14/8/20/1000 db=9216 conn=151" "große Worker (400 MB) → RAM begrenzt statt Kerne"
is "$(calc 2048 2 64 1 0)" "4/3/2/4/1000 db=128 conn=151" "kleiner Server 2 GB/2 Kerne"
is "$(calc 4096 2 64 1 0)" "10/3/2/4/1000 db=896 conn=151" "4 GB/2 Kerne"
is "$(calc 1024 1 64 1 0)" "4/3/2/4/1000 db=128 conn=151" "1 GB/1 Kern: Mindestwerte, keine negativen Zahlen"
is "$(calc 262144 64 64 1 0)" "200/80/32/128/1000 db=16384 conn=264" "256 GB/64 Kerne: Obergrenzen (200 Worker, 16 GB Puffer)"

# ---- Einlesen von /proc/meminfo + nproc (Mock) und Worker-Messung
printf 'MemTotal:       65011712 kB\nMemFree:         1000000 kB\nMemAvailable:   50000000 kB\n' > "$T/meminfo"
TUNE_MEMINFO=$T/meminfo TUNE_NPROC=16; export TUNE_MEMINFO TUNE_NPROC
is "$(tune_mem_mb)" "63488" "MemTotal aus Mock-meminfo"
is "$(tune_cores)" "16" "Kerne aus TUNE_NPROC"
tune_worker_rss_kb() { printf '%s\n' 81000 92000 95000 70000; }
tune_load; tune_worker; is "$TUNE_WORKER_MB" "96" "Worker-Größe gemessen: Ø 83 MB → auf 16 MB aufgerundet = 96"
tune_worker_rss_kb() { printf '%s\n' 20000 21000 19000; }
tune_worker; is "$TUNE_WORKER_MB" "32" "kleine Worker → mindestens 32 MB"
tune_worker_rss_kb() { printf '%s\n' 50000 abc; }
tune_worker; is "$TUNE_WORKER_MB/$TUNE_WORKER_SRC" "64/angenommen" "zu wenige Messwerte → 64 MB angenommen"
tune_worker_rss_kb() { :; }
PTERO=0; PEL_WINGS_BIN=$T/keine-wings; DB_ENGINE=sqlite
TUNE_READY=; tune_prepare; is "$TUNE_PM_MAX/$TUNE_DB_POOL_MB/$TUNE_GAMES" "96/0/0" "tune_prepare mit Mock-Werten (SQLite, keine Spielserver)"

# ---- tune.conf: Übersteuern, Abschalten, fremde Inhalte werden nie ausgeführt
cat > "$TUNE_CONF" <<'EOF'
PHP_MAX_CHILDREN=48   # Kommentar
DB_BUFFER_POOL_MB="8192"
PHP_MAX_REQUESTS=500
EVIL=$(touch /tmp/gn-tune-evil)
PHP_MIN_SPARE=$(touch /tmp/gn-tune-evil2)
UNBEKANNT=5
TUNE_DB=aus
EOF
is "$(calc 63488 16 64 1 0)" "48/20/8/32/500 db=8192 conn=151" "tune.conf: feste Werte (Worker, Puffer, max_requests), max_connections mind. 151"
tune_load; is "$T_TUNE_DB" "off" "tune.conf: TUNE_DB=aus → off"
[ ! -e /tmp/gn-tune-evil ] && [ ! -e /tmp/gn-tune-evil2 ]; t $(( $? == 0 )) "tune.conf wird nicht ausgeführt"
[ -z "${T_UNBEKANNT:-}" ]; t $(( $? == 0 )) "unbekannte Schlüssel ignoriert"
printf 'PHP_MAX_CHILDREN=2\nPHP_MIN_SPARE=9\nPHP_MAX_SPARE=1\n' > "$TUNE_CONF"
r=$(calc 63488 16 64 0 0); is "${r%% *}" "2/1/1/1/1000" "unsinnige Reserve-Werte → gültige Reihenfolge min ≤ start ≤ max ≤ max_children"
rm -f "$TUNE_CONF"

# ---- PHP-FPM-Pool: nur pm-Zeilen ersetzen, prüfen, bei Fehler zurück, nur bei Änderung neu laden
POOL=$T/pool.d/ghostnode.conf; mkdir -p "$T/pool.d"
printf '%s\n' '; erzeugt von ghostnode-root.sh' '[ghostnode]' 'user = ghostnode' 'pm = dynamic' 'pm.max_children = 24' 'pm.start_servers = 4' \
    'pm.min_spare_servers = 2' 'pm.max_spare_servers = 8' 'pm.max_requests = 1000' 'php_admin_value[memory_limit] = 384M' 'env[GN_X] = "geheim"' > "$POOL"
cp "$POOL" "$T/pool.orig"; export TUNE_POOL=$POOL
TUNE_READY=; tune_prepare
TUNE_FPM_BIN=false tune_php 8.2
cmp -s "$POOL" "$T/pool.orig"; t $(( $? == 0 )) "php-fpm -t schlägt fehl → Pool unverändert zurück"
grep -q '^WARN PHP-FPM: neue Werte ungültig' "$OUT"; t $(( $? == 0 )) "Warnung bei ungültigem Pool"
[ ! -s "$SVC_LOG" ]; t $(( $? == 0 )) "kein Neuladen bei ungültigem Pool"
: > "$OUT"; TUNE_FPM_BIN=true tune_php 8.2
grep -q '^pm.max_children = 96$' "$POOL" && grep -q '^pm.start_servers = 20$' "$POOL" && grep -q '^pm.min_spare_servers = 8$' "$POOL" && grep -q '^pm.max_spare_servers = 32$' "$POOL"
t $(( $? == 0 )) "Pool: neue pm-Werte"
is "$(grep -c '^pm' "$POOL")" "6" "Pool: jede pm-Zeile genau einmal"
grep -q '^env\[GN_X\] = "geheim"$' "$POOL" && grep -q 'memory_limit\] = 384M' "$POOL"; t $(( $? == 0 )) "Pool: übrige Zeilen unverändert"
is "$(ls "$POOL".bak-ghostnode-* 2>/dev/null | wc -l | tr -d ' ')" "1" "Pool: Sicherung angelegt (Name endet nicht auf .conf)"
grep -q '^reload php8.2-fpm$' "$SVC_LOG"; t $(( $? == 0 )) "Pool geändert → php-fpm neu geladen"
grep -q 'max_children 24 → 96' "$OUT"; t $(( $? == 0 )) "Zusammenfassung zeigt alt → neu"
: > "$SVC_LOG"; : > "$OUT"; TUNE_FPM_BIN=true tune_php 8.2
[ ! -s "$SVC_LOG" ] && grep -q 'PHP-FPM: unverändert' "$OUT"; t $(( $? == 0 )) "zweiter Lauf: idempotent, kein Neuladen"
printf 'TUNE_PHP=off\n' > "$TUNE_CONF"; TUNE_READY=
is "$(tune_pm_lines "$POOL" | grep max_children)" "pm.max_children = 96" "TUNE_PHP=off: vorhandene Pool-Zeilen bleiben (setup_web)"
is "$(tune_pm_lines "$T/fehlt.conf" | grep max_children)" "pm.max_children = 24" "TUNE_PHP=off ohne Pool: alte Standardwerte"
rm -f "$TUNE_CONF"; TUNE_READY=

# ---- MariaDB-Drop-in: prüfen ohne Server anzufassen, Werte zur Laufzeit setzen (Mock-SQL)
export TUNE_DB_CNF=$T/mariadb.conf.d/90-ghostnode.cnf; mkdir -p "$T/mariadb.conf.d"
SQL_LOG=$T/sql.log; : > "$SQL_LOG"
tune_db_sql() { echo "$1" >> "$SQL_LOG"; case "$1" in "SELECT @@innodb_buffer_pool_size") echo 134217728 ;; "SELECT @@max_connections") echo 151 ;; esac; }
tune_db_validate() { return 1; }
DB_ENGINE=mariadb; mysql() { :; }; TUNE_READY=; tune_prepare; : > "$OUT"
tune_db
[ ! -e "$TUNE_DB_CNF" ] && ! grep -q 'SET GLOBAL' "$SQL_LOG"; t $(( $? == 0 )) "ungültige DB-Konfiguration → Datei entfernt, nichts gesetzt"
tune_db_validate() { return 0; }; : > "$OUT"
tune_db
grep -q '^innodb_buffer_pool_size = 15360M$' "$TUNE_DB_CNF" && grep -q '^max_connections = 160$' "$TUNE_DB_CNF" && grep -q '^\[mysqld\]$' "$TUNE_DB_CNF"
t $(( $? == 0 )) "Drop-in mit 15360M / 160"
! grep -qi 'instances\|log_file_size' "$TUNE_DB_CNF"; t $(( $? == 0 )) "keine innodb_buffer_pool_instances/innodb_log_file_size (MariaDB ≥ 10.6 kennt instances nicht mehr)"
grep -q 'SET GLOBAL innodb_buffer_pool_size = 16106127360' "$SQL_LOG" && grep -q 'SET GLOBAL max_connections = 160' "$SQL_LOG"; t $(( $? == 0 )) "Werte ohne Neustart übernommen"
grep -q '128 MB → 15360 MB' "$OUT"; t $(( $? == 0 )) "Zusammenfassung DB alt → neu"
printf 'innodb_buffer_pool_size = 1G\n' > "$TUNE_DB_CNF"; cp "$TUNE_DB_CNF" "$T/cnf.orig"
tune_db_validate() { return 1; }; tune_db
cmp -s "$TUNE_DB_CNF" "$T/cnf.orig"; t $(( $? == 0 )) "ungültig bei vorhandener Datei → alter Stand zurück"
tune_db_validate() { echo "[ERROR] unknown variable 'foo=1'" >&2; return 1; }; : > "$OUT"; tune_db
grep -q 'schon ohne GhostNode-Werte' "$OUT" && grep -q "unknown variable 'foo=1'" "$OUT"; t $(( $? == 0 )) "Fehler auch mit altem Stand → Hinweis auf andere Datei, Meldung sichtbar"
tune_db_validate() { if grep -q max_connections "$TUNE_DB_CNF" 2>/dev/null; then echo "[ERROR] bad max_connections" >&2; return 1; fi; return 0; }; : > "$OUT"; tune_db
grep -q 'neue Einstellungen ungültig' "$OUT" && grep -q 'Grund: \[ERROR\] bad max_connections' "$OUT"; t $(( $? == 0 )) "nur neue Werte ungültig → Grund angezeigt"

# ---- tune_server: TUNE=off fasst nichts an
printf 'TUNE=off\n' > "$TUNE_CONF"; cp "$POOL" "$T/pool.before"; : > "$SVC_LOG"; : > "$OUT"
tune_server
cmp -s "$POOL" "$T/pool.before" && [ ! -s "$SVC_LOG" ] && grep -q 'abgeschaltet (TUNE=off' "$OUT"; t $(( $? == 0 )) "TUNE=off: nichts geändert"
rm -f "$TUNE_CONF"; : > "$OUT"; tune_server
grep -q '^OK Grundlage: 16 Kerne, 63488 MB RAM' "$OUT"; t $(( $? == 0 )) "tune_server: Zusammenfassung"
[ -f "$TUNE_CONF" ] && ! grep -qv '^#' "$TUNE_CONF"; t $(( $? == 0 )) "Beispiel-tune.conf angelegt (nur Kommentare)"

# ---- Geheimnisse: keine Ausgabe von Passwörtern auf dem Bildschirm (landet sonst in Cron-/Update-Protokollen)
SECRET_RE='\$\{?(DB_PASS|FTP_PASS|MUMBLE_SUPW|MUMBLE_PASS|MUMBLE_ICE_SECRET|MUMBLE_LOCK_PASS|MI_SRVPW|TURN_SECRET|LIVE_SECRET|BOT_SSO_SECRET|LAVALINK_PASSWORD|SMTP_PASS|OLD_DB_PASS|PEL_DB_PASS|SYL_DB_PASS|PEL_OIDC_SECRET|DNS_TSIG_SECRET|DISCORD_TOKEN|DISCORD_CLIENT_SECRET|HYPERATE_API_KEY|YT_REFRESH_TOKEN|GN_[A-Z_]*(SECRET|TOKEN|KEY))\b'
# Zeilen mit echo/ok/warn/printf und einer Geheimnis-Variable sind nur in Funktionen erlaubt, die ausschließlich in Dateien schreiben
ALLOWED=' write_credentials lavalink_yml setup_web setup_mail old_db_cnf mig_sql pel_admin setup_turn setup_ftp voice_plesk_json pf_sasl_write syl_save '
# Notzugang: zeigt bewusst Passwörter – nur hinter zug_gate (root, Terminal, SSH-Schlüssel-Sitzung), eigener Test zugang_root_test.sh
ALLOWED="$ALLOWED zug_show syl_zugang vw_web_env "
# nicht gemeint: reine Tests [ -n "${X:-}" ], Weitergabe per Pipe an ein Programm (printf … "$X" | prog) und Umgebungsvariablen für ein Programm (GN_SEC="$X" prog)
leaks=$(grep -nE "(^|[;&|{(]|then|else|do)[[:space:]]*(echo|ok|warn|fail|step|die|printf)[[:space:]].*$SECRET_RE" "$RSRC" | while IFS= read -r l; do
    c=$(sed -E 's/\[ -n "\$\{[A-Z_]+:-\}" \]//g; s/printf .%s\\n. "\$[A-Z_]+" \|//g; s/ [A-Z_]+="\$[A-Z_]+"//g' <<<"$l")
    grep -qE "$SECRET_RE" <<<"$c" || continue
    n=${l%%:*}; fn=$(awk -v n="$n" 'NR<=n && /^[a-z_][a-z_0-9]*\(\)/ {f=$1} END{sub(/\(\).*/, "", f); print f}' "$RSRC")
    [[ "$ALLOWED" == *" $fn "* ]] || echo "$fn: $l"; done)
[ -z "$leaks" ]; t $(( $? == 0 )) "kein echo/ok/warn mit Passwort/Geheimnis auf stdout${leaks:+:
$leaks}"
eval "$(sed -n '/^write_credentials() {/,/^}/p; /^cred_migrate() {/,/^}/p' "$RSRC")"
CRED=$T/etc/zugaenge.txt; CRED_OLD=$T/root-zugaenge.txt; DB_ENGINE=mariadb DB_NAME=gn DB_USER=gn DB_PASS='DbGeheim123' FTP_USER=p FTP_PASS='FtpGeheim456'
DOMAIN=example.org TURN_HOST=turn.example.org VOICE_HOST=voice.example.org MUMBLE_SUPW='SupwGeheim789' MUMBLE_PASS='' PTERO=0 SECRETS=$T/etc/secrets.env
MUMBLE_LOCK_PASS='LockGeheim246' MUMBLE_ICE_SECRET='IceGeheim135' MA_UNIT=ghostnode-mumble-auth MA_ENV=$T/etc/mumble-auth.env MA_USER=mumble-auth MA_DIR=/opt/ghostnode-mumble-auth
WANT="web db ftp turn voice"; printf 'alt\n' > "$CRED_OLD"
shown=$(write_credentials 2>&1)
! grep -qE 'DbGeheim123|FtpGeheim456|SupwGeheim789|LockGeheim246|IceGeheim135' <<<"$shown"; t $(( $? == 0 )) "write_credentials: keine Passwörter auf dem Bildschirm"
! grep -qE 'LockGeheim246|IceGeheim135' "$CRED"; t $(( $? == 0 )) "write_credentials: Ice-Geheimnis und unbekanntes Serverpasswort nicht in der Zugangsdatei"
grep -q 'Voice 2.0:' "$CRED"; t $(( $? == 0 )) "write_credentials: Hinweis auf den Voice-Authenticator (nur Pfade)"
grep -q 'SupwGeheim789' "$CRED" && grep -q 'DbGeheim123' "$CRED"; t $(( $? == 0 )) "write_credentials: Zugänge in der Datei"
is "$(stat -c %a "$CRED")" "600" "Zugangsdatei chmod 600"
[ -L "$CRED_OLD" ] && [ "$(readlink "$CRED_OLD")" = "$CRED" ]; t $(( $? == 0 )) "alte Datei in /root → Verweis auf die neue"
root_grep -q -- '-readsupw'; t $(( $? == 0 )) "Mumble: SuperUser-Passwort über stdin (nicht in der Prozessliste)"
root_grep -qE 'openssl passwd -6 -stdin'; t $(( $? == 0 )) "FTP: Passwort über stdin an openssl"


# ---- Voice 2.0: Ice-Authenticator (Block „gn-voice“ + Schlüssel) – nur Dateien unter $T, keine Dienste
eval "$(sed -n '/^# >>> gn-voice/,/^# <<< gn-voice/p; /^rand() {/p; /^voice_secrets_gen() {/,/^}/p; /^save_kv() {/,/^}/p' "$RSRC")"
declare -F setup_mumble_auth voice_ice_config kv_upsert mumble_auth_unit voice_secrets_gen >/dev/null; t $(( $? == 0 )) "gn-voice-Block gefunden"
die() { echo "DIE $*" >> "$OUT"; return 1; }
: > "$OUT"; GN_VOICE_AUTH_SECRET='' GN_VOICE_SYNC_SECRET='' MUMBLE_ICE_SECRET='' MUMBLE_LOCK_PASS=''; MA_ICE="tcp -h 127.0.0.1 -p 6502"
voice_secrets_gen
[ ${#GN_VOICE_AUTH_SECRET} -ge 32 ] && [ ${#GN_VOICE_SYNC_SECRET} -ge 32 ] && [ "$GN_VOICE_AUTH_SECRET" != "$GN_VOICE_SYNC_SECRET" ] && [ ${#MUMBLE_ICE_SECRET} -ge 32 ] && [ -n "$MUMBLE_LOCK_PASS" ]
t $(( $? == 0 )) "Voice-Schlüssel erzeugt: Token ≠ Abgleich, je ≥ 32 Zeichen, Ice-Geheimnis, Sperr-Passwort"
a1=$GN_VOICE_AUTH_SECRET s1=$GN_VOICE_SYNC_SECRET i1=$MUMBLE_ICE_SECRET l1=$MUMBLE_LOCK_PASS; voice_secrets_gen
[ "$a1|$s1|$i1|$l1" = "$GN_VOICE_AUTH_SECRET|$GN_VOICE_SYNC_SECRET|$MUMBLE_ICE_SECRET|$MUMBLE_LOCK_PASS" ]; t $(( $? == 0 )) "Voice-Schlüssel: zweiter Lauf behält alles (idempotent)"
GN_VOICE_SYNC_SECRET=$GN_VOICE_AUTH_SECRET; voice_secrets_gen
[ "$GN_VOICE_SYNC_SECRET" != "$GN_VOICE_AUTH_SECRET" ]; t $(( $? == 0 )) "gleicher Abgleich-/Token-Schlüssel → Abgleich-Schlüssel neu"
GN_VOICE_SYNC_SECRET=$s1

# mumble-server.ini (Mock nach Debian-Vorlage)
INI=$T/mumble-server.ini
printf '%s\n' '; Murmur-Konfiguration' ';ice="tcp -h 127.0.0.1 -p 6502"' ';icesecretread=' 'icesecretwrite=' 'dbus=session' 'serverpassword=' 'serverpassword=doppelt' 'users=100' > "$INI"
chmod 600 "$INI"; : > "$OUT"
shown=$(voice_ice_config "$INI" 2>&1); rc=$?
is "$rc" "0" "voice_ice_config: erster Lauf ändert die ini"
grep -qx 'ice="tcp -h 127.0.0.1 -p 6502"' "$INI"; t $(( $? == 0 )) "ini: Ice nur an 127.0.0.1:6502"
grep -qx "icesecretwrite=$MUMBLE_ICE_SECRET" "$INI" && grep -qx "icesecretread=$MUMBLE_ICE_SECRET" "$INI"; t $(( $? == 0 )) "ini: icesecretwrite/icesecretread gesetzt"
grep -qx "serverpassword=$MUMBLE_LOCK_PASS" "$INI"; t $(( $? == 0 )) "ini: Serverpasswort = unbekanntes Sperr-Passwort"
is "$(grep -c '^serverpassword=' "$INI")" "1" "ini: Serverpasswort nur eine Zeile (doppelte entfernt)"
grep -qx 'dbus=' "$INI"; t $(( $? == 0 )) "ini: D-Bus aus"
grep -qx 'users=100' "$INI"; t $(( $? == 0 )) "ini: übrige Zeilen unverändert"
is "$(stat -c %a "$INI")" "640" "ini: chmod 640 (Geheimnis nicht für alle lesbar)"
! grep -qE "$MUMBLE_ICE_SECRET|$MUMBLE_LOCK_PASS" <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "voice_ice_config: keine Geheimnisse auf dem Bildschirm"
cp "$INI" "$T/ini.1"; voice_ice_config "$INI"; rc=$?
is "$rc" "1" "voice_ice_config: zweiter Lauf ohne Änderung (kein Neustart von Mumble)"
cmp -s "$INI" "$T/ini.1"; t $(( $? == 0 )) "ini: zweiter Lauf identisch"
MUMBLE_PASS='EigenesPw1'; voice_ice_config "$INI"; grep -qx 'serverpassword=EigenesPw1' "$INI"; t $(( $? == 0 )) "eigenes Serverpasswort hat Vorrang"
MUMBLE_PASS=; MUMBLE_LOCK_PASS=aus; voice_ice_config "$INI"; grep -qx 'serverpassword=' "$INI"; t $(( $? == 0 )) "MUMBLE_LOCK_PASS=aus → zweite Sperre abgeschaltet"
MUMBLE_LOCK_PASS=$l1; voice_ice_config "$INI"

is "$(MUMBLE_INI=$INI mumble_ini_path)" "$INI" "mumble_ini_path: feste Vorgabe hat Vorrang"
(MUMBLE_INI=''; p=$(mumble_ini_path); [[ "$p" == /etc/mumble/mumble-server.ini || "$p" == /etc/mumble-server.ini ]]); t $(( $? == 0 )) "mumble_ini_path: 1.5-Pfad (/etc/mumble/…) oder alter Pfad"
grep -q 'SystemCallFilter=@system-service' <<<"$(mumble_auth_unit)"; t $(( $? == 0 )) "Unit: Systemaufrufe begrenzt"

# mumble_tls: eigene Zertifikatskopie (mumble-server darf /etc/ghostnode nicht betreten → „Failed to read …/fullchain.pem“)
LE=$T/le; mkdir -p "$LE"; printf 'CERT\n' > "$LE/fullchain.pem"; printf 'KEY\n' > "$LE/privkey.pem"
INI3=$T/mumble3.ini; printf '%s\n' 'sslCert=/etc/ghostnode/tls/fullchain.pem' 'sslKey=/etc/ghostnode/tls/privkey.pem' 'users=100' > "$INI3"
MUMBLE_TLS=$T/mtls MUMBLE_TLS_SRC=$LE mumble_tls "$INI3"; is "$?" "0" "mumble_tls: alter Pfad → geändert"
grep -qx "sslCert=$T/mtls/fullchain.pem" "$INI3" && grep -qx "sslKey=$T/mtls/privkey.pem" "$INI3"; t $(( $? == 0 )) "mumble_tls: ini zeigt auf die eigene Kopie"
cmp -s "$LE/privkey.pem" "$T/mtls/privkey.pem" && [ "$(stat -c %a "$T/mtls")" = 750 ] && [ "$(stat -c %a "$T/mtls/privkey.pem")" = 640 ]; t $(( $? == 0 )) "mumble_tls: Kopie vorhanden, Ordner 750, Schlüssel 640"
MUMBLE_TLS=$T/mtls MUMBLE_TLS_SRC=$LE mumble_tls "$INI3"; is "$?" "1" "mumble_tls: zweiter Lauf ohne Änderung (kein Neustart)"
printf 'NEU\n' > "$LE/fullchain.pem"; MUMBLE_TLS=$T/mtls MUMBLE_TLS_SRC=$LE mumble_tls "$INI3"; is "$?" "0" "mumble_tls: verlängertes Zertifikat → neu kopiert"
INI4=$T/mumble4.ini; printf '%s\n' 'sslCert=/etc/ghostnode/tls/fullchain.pem' 'sslKey=/etc/ghostnode/tls/privkey.pem' > "$INI4"
MUMBLE_TLS=$T/mtls2 MUMBLE_TLS_SRC=$T/fehlt mumble_tls "$INI4"; grep -qx 'sslCert=' "$INI4" && grep -qx 'sslKey=' "$INI4"; t $(( $? == 0 )) "mumble_tls: ohne Zertifikat → alter Pfad geleert (Mumble startet mit eigenem)"

# kv_upsert: PHP-FPM-Pool und web.env der Webseite
VOICE_WEB_VARS=(GN_VOICE_HOST GN_VOICE_AUTH_SECRET GN_VOICE_SYNC_SECRET)
P2=$T/pool2.conf; printf '%s\n' '[ghostnode]' 'env[GN_X] = "1"' 'env[GN_VOICE_HOST] = "alt.example.org"' 'env[PATH] = /usr/bin' > "$P2"
GN_VOICE_HOST=voice.example.org kv_upsert "$P2" pool "${VOICE_WEB_VARS[@]}"; rc=$?
is "$rc" "0" "kv_upsert: Pool geändert"
grep -qx 'env\[GN_VOICE_HOST\] = "voice.example.org"' "$P2" && grep -qx "env\[GN_VOICE_AUTH_SECRET\] = \"$GN_VOICE_AUTH_SECRET\"" "$P2" && grep -qx 'env\[GN_X\] = "1"' "$P2"
t $(( $? == 0 )) "kv_upsert: Voice-Werte im Pool, andere Zeilen bleiben"
GN_VOICE_HOST=voice.example.org kv_upsert "$P2" pool "${VOICE_WEB_VARS[@]}"; is "$?" "1" "kv_upsert: zweiter Lauf ohne Änderung (kein Neuladen)"
E2=$T/web2.env; printf "GN_X='1'\n" > "$E2"; GN_VOICE_HOST=voice.example.org kv_upsert "$E2" env "${VOICE_WEB_VARS[@]}"
grep -qx "GN_VOICE_SYNC_SECRET='$GN_VOICE_SYNC_SECRET'" "$E2" && grep -qx "GN_X='1'" "$E2"; t $(( $? == 0 )) "kv_upsert: web.env im Format VAR='wert'"
GN_VOICE_HOST='' GN_VOICE_AUTH_SECRET='' GN_VOICE_SYNC_SECRET='' kv_upsert "$E2" env "${VOICE_WEB_VARS[@]}"
! grep -q GN_VOICE "$E2"; t $(( $? == 0 )) "kv_upsert: leerer Wert entfernt die Zeile (Pterodactyl-Modus)"

# Dienst: Schlüsseldatei, Unit, Code
WEB_DIR=$T/web; mkdir -p "$WEB_DIR"; : > "$WEB_DIR/api.php"; WANT="web voice"
: > "$OUT"; shown=$(mumble_auth_env 2>&1); rc=$?
is "$rc" "0" "mumble-auth.env angelegt"
is "$(stat -c %a "$MA_ENV")" "600" "mumble-auth.env chmod 600"
grep -qx "GN_VOICE_AUTH_SECRET='$GN_VOICE_AUTH_SECRET'" "$MA_ENV" && grep -qx "GN_MUMBLE_ICE_SECRET='$MUMBLE_ICE_SECRET'" "$MA_ENV" && grep -qx "GN_MUMBLE_ICE='tcp -h 127.0.0.1 -p 6502'" "$MA_ENV"
t $(( $? == 0 )) "mumble-auth.env: Schlüssel, Ice nur lokal"
grep -qx "GN_VOICE_SYNC_CONNECT='127.0.0.1:80'" "$MA_ENV" && grep -qx "GN_VOICE_SYNC_URL='http://example.org/api.php?r=voice/sync'" "$MA_ENV"; t $(( $? == 0 )) "Webseite auf diesem Server: Abgleich lokal über 127.0.0.1"
! grep -qE "$GN_VOICE_AUTH_SECRET|$GN_VOICE_SYNC_SECRET|$MUMBLE_ICE_SECRET" <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "mumble_auth_env: keine Geheimnisse auf dem Bildschirm"
mumble_auth_env; is "$?" "1" "mumble-auth.env: zweiter Lauf unverändert (kein Neustart)"
UNIT_TXT=$(mumble_auth_unit)
for l in 'User=mumble-auth' 'Restart=on-failure' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'ProtectHome=true' 'PrivateTmp=true' "EnvironmentFile=$MA_ENV" \
         'ExecStart=/usr/bin/python3 -I -B /opt/ghostnode-mumble-auth/ghostnode-mumble-auth.py' 'StateDirectory=ghostnode-mumble-auth' 'CapabilityBoundingSet=' 'RestartPreventExitStatus=78'; do
    grep -qxF "$l" <<<"$UNIT_TXT"; t $(( $? == 0 )) "Unit: $l"
done
! grep -qE "$GN_VOICE_AUTH_SECRET|$GN_VOICE_SYNC_SECRET|$MUMBLE_ICE_SECRET|$MUMBLE_LOCK_PASS" <<<"$UNIT_TXT"; t $(( $? == 0 )) "Unit enthält keine Geheimnisse"
SRC=$(cd "$HERE/../../server/mumble-auth" && pwd); DST=$T/opt/mumble-auth; mkdir -p "$T/opt"
mumble_auth_install "$SRC" "$DST"; is "$?" "0" "Authenticator-Code installiert"
[ -f "$DST/ghostnode-mumble-auth.py" ] && [ -f "$DST/gnauth/core.py" ] && [ -f "$DST/COPYING" ] && [ ! -e "$DST/tests" ]; t $(( $? == 0 )) "Code: Programm + Lizenz, ohne Tests"
mumble_auth_install "$SRC" "$DST"; is "$?" "1" "Code: zweiter Lauf unverändert (idempotent)"
head -3 "$SRC/gnauth/core.py" | grep -q 'SPDX-License-Identifier: GPL-2.0-or-later'; t $(( $? == 0 )) "Authenticator: Lizenzkopf GPL-2.0-or-later"
! root_grep -nE 'ufw allow[^#]*6502' >/dev/null; t $(( $? == 0 )) "Ice-Port 6502 wird nie in der Firewall geöffnet"
! grep -nE '(-supw|setini serverpassword|setini icesecret)' "$RSRC" >/dev/null; t $(( $? == 0 )) "kein Passwort/Ice-Geheimnis auf einer Kommandozeile (-supw, sed)"
if command -v python3 >/dev/null; then
    (cd "$SRC" && python3 -B -m unittest -q >"$T/py.log" 2>&1); t $(( $? == 0 )) "Python-Tests des Authenticators$( [ -s "$T/py.log" ] && grep -q FAILED "$T/py.log" && echo ": $(tail -3 "$T/py.log")")"
fi

# ---- 9.5.3: Panel-.env reparieren (fehlendes Datenbank-Passwort) – nur Wegwerf-Datei
eval "$(sed -n '/^pel_env_set()/,/^}/p' "$RSRC")"
PEL_DIR=$T/pelenv; PEL_USER=$(id -un); mkdir -p "$PEL_DIR"; printf 'APP_KEY=base64:x\nDB_PASSWORD=\nDB_HOST=a\n' > "$PEL_DIR/.env"; chmod 600 "$PEL_DIR/.env"
pel_env_set DB_PASSWORD 'ab/&c'; pel_env_set DB_SOCKET /run/mysqld/mysqld.sock
is "$(grep -c '^DB_PASSWORD=' "$PEL_DIR/.env")/$(sed -n 's/^DB_PASSWORD=//p' "$PEL_DIR/.env")/$(grep -c '^DB_SOCKET=' "$PEL_DIR/.env")/$(stat -c %a "$PEL_DIR/.env")" "1/ab/&c/1/600" "Panel-.env: Passwort ersetzt (keine doppelte Zeile), fehlende Zeile ergänzt, bleibt 0600"
root_grep -q 'enthielt Zeichen, die Laravel anders liest' && root_grep -qF '[[ ! "$PEL_DB_PASS" =~ ^[A-Za-z0-9]{16,}$ ]]'; t $(( $? == 0 )) "Panel: Passwort mit Sonderzeichen wird durch ein reines Buchstaben/Ziffern-Passwort ersetzt"
root_grep -q 'Datenbank-Passwort des Panels fehlte – neues erzeugt' && ! root_grep -q 'die "Datenbank-Passwort des Panels fehlt'; t $(( $? == 0 )) "Panel-Update: fehlendes Datenbank-Passwort bricht nicht mehr ab"
# ---- 9.5.3: Plugin-Tabelle fehlt → Plugin parken, Migration nachholen (Panel-Befehle nachgebildet)
eval "$(sed -n '/^pel_plugin_heal()/,/^}/p' "$RSRC")"
PEL_DIR=$T/pelheal; PEL_HOME=$T/pelhome; PEL_USER=$(id -un); mkdir -p "$PEL_DIR/plugins/generic-oidc-providers/database/migrations" "$PEL_HOME"; : > "$T/heal.log"
install() { command install "${@/#-o/-v}" 2>/dev/null || mkdir -p "${@: -1}"; }
pel_php_boot() { if [ -f "$T/heal.migrated" ] || [ ! -d "$PEL_DIR/plugins/generic-oidc-providers" ]; then echo; echo GNBOOT=ok; else echo "SQLSTATE[42S02] Table 'x.generic_oidc_providers' doesn't exist"; fi; }
pel_artisan() { echo "artisan $* | plugin-da=$([ -d "$PEL_DIR/plugins/generic-oidc-providers" ] && echo ja || echo nein)" >> "$T/heal.log"; [[ "$*" == *--path=*generic-oidc-providers/database/migrations* ]] && touch "$T/heal.migrated"; return 0; }
ok() { :; }; warn() { :; }
PEL_SSO_SKIP=0; pel_plugin_heal
[ -d "$PEL_DIR/plugins/generic-oidc-providers" ] && [ "$PEL_SSO_SKIP" = 0 ] && grep -q 'realpath --path=.*plugin-park/generic-oidc-providers/database/migrations | plugin-da=nein' "$T/heal.log"; t $(( $? == 0 )) "Panel: fehlende Plugin-Tabelle wird bei geparktem Plugin nachgeholt, Plugin danach zurück"
rm -f "$T/heal.migrated"; rm -rf "$PEL_DIR/plugins/generic-oidc-providers/database"; PEL_SSO_SKIP=0; pel_plugin_heal
[ ! -d "$PEL_DIR/plugins/generic-oidc-providers" ] && [ "$PEL_SSO_SKIP" = 1 ]; t $(( $? == 0 )) "Panel: klappt das Nachholen nicht, bleibt das Plugin geparkt und die GhostID-Anmeldung aus (Panel startet)"
unset -f install pel_php_boot pel_artisan ok warn
root_grep -q 'Wings-Konfiguration zeigte nicht auf https://\$PEL_HOST'; t $(( $? == 0 )) "Wings: Konfiguration mit falscher Panel-Adresse (panel.test) wird neu erzeugt"
# ---- GhostNode-Look im Panel: eigenes Theme-Plugin (Panel-Befehle nachgebildet; kein echtes Pelican)
eval "$(sed -n '/^pel_theme_src()/,/^pel_docker() {/p' "$RSRC" | sed '$d')"
declare -F pel_theme pel_theme_off pel_boot_ok >/dev/null; t $(( $? == 0 )) "Panel-Theme: Funktionen gefunden"
TH="$HERE/../../server/themes/pelican-ghostnode-theme"
PEL_DIR=$T/pelth; PEL_HOME=$T/pelthhome; PEL_USER=$(id -un); mkdir -p "$PEL_DIR/plugins" "$PEL_HOME"; printf 'APP_KEY=base64:x\nAPP_ENV=production\n' > "$PEL_DIR/.env"; chmod 600 "$PEL_DIR/.env"
install() { command install "${@/#-o/-v}" 2>/dev/null || mkdir -p "${@: -1}"; }
chown() { :; }
pel_php_boot() { if [ -e "$PEL_DIR/plugins/ghostnode-theme/BREAK" ]; then echo "PHP Fatal error: Class not found"; else echo; echo GNBOOT=ok; fi; }
pel_artisan() { echo "artisan $*" >> "$T/th.log"; return 0; }
TH_OUT=$T/th.out; ok() { echo "OK $*" >> "$TH_OUT"; }; warn() { echo "WARN $*" >> "$TH_OUT"; }
: > "$T/th.log"; : > "$TH_OUT"; PEL_THEME_SRC=$TH pel_theme an; rc=$?
is "$rc" "0" "Panel-Theme an: eingespielt"
D=$PEL_DIR/plugins/ghostnode-theme
[ -f "$D/src/GhostNodeThemePlugin.php" ] && [ -f "$D/resources/css/ghostnode.css" ]; t $(( $? == 0 )) "Panel-Theme: Dateien in plugins/ghostnode-theme"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["id"]=="ghostnode-theme" and d["category"]=="theme" and d["meta"]["status"]=="enabled" and d["api_version"]==1 and not d.get("composer_packages")' "$D/plugin.json"
t $(( $? == 0 )) "Panel-Theme: plugin.json gültig, Kategorie theme, Status enabled (ohne Composer-Pakete)"
grep -qx 'FILAMENT_DEFAULT_THEME=ghostnode-theme' "$PEL_DIR/.env" && is "$(stat -c %a "$PEL_DIR/.env")" "600" "Panel-Theme: Vorgabe-Thema in .env, .env bleibt 0600"
grep -q 'artisan optimize:clear' "$T/th.log" && ! grep -q 'p:plugin:install\|yarn' "$T/th.log"; t $(( $? == 0 )) "Panel-Theme: Cache geleert, kein p:plugin:install (würde yarn build verlangen)"
: > "$T/th.log"; : > "$TH_OUT"; PEL_THEME_SRC=$TH pel_theme an; rc=$?
[ "$rc" = 0 ] && [ ! -s "$T/th.log" ] && grep -q 'GhostNode-Look aktuell' "$TH_OUT"; t $(( $? == 0 )) "Panel-Theme: zweiter Lauf ohne Änderung (idempotent)"
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["meta"]["load_order"]=7; json.dump(d,open(p,"w"))' "$D/plugin.json"
PEL_THEME_SRC=$TH pel_theme an >/dev/null; python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["meta"]["load_order"]==7 and d["meta"]["status"]=="enabled"' "$D/plugin.json"
t $(( $? == 0 )) "Panel-Theme: Update behält meta (z. B. load_order)"
pel_env_set FILAMENT_DEFAULT_THEME nord-theme; : > "$TH_OUT"; PEL_THEME_SRC=$TH pel_theme an >/dev/null
grep -qx 'FILAMENT_DEFAULT_THEME=nord-theme' "$PEL_DIR/.env"; t $(( $? == 0 )) "Panel-Theme: anderes Vorgabe-Thema des Admins bleibt"
pel_env_set FILAMENT_DEFAULT_THEME ghostnode-theme
# Panel startet mit dem Look nicht → wieder entfernen
cp -a "$TH" "$T/thbroken"; : > "$T/thbroken/BREAK"; : > "$TH_OUT"; : > "$T/th.log"; PEL_THEME_SRC=$T/thbroken pel_theme an; rc=$?
t $(( rc != 0 )) "Panel-Theme: Start-Prüfung scheitert → Rückgabe ≠ 0"
[ ! -d "$D" ] && grep -qx 'FILAMENT_DEFAULT_THEME=none' "$PEL_DIR/.env"; t $(( $? == 0 )) "Panel-Theme: Plugin wieder entfernt, Vorgabe-Thema zurück auf none (Panel startet)"
grep -q '^WARN Panel startete mit dem GhostNode-Look nicht' "$TH_OUT"; t $(( $? == 0 )) "… mit Warnung"
# alte kaputte Fassung blockiert den Start → wird vor dem Einspielen entfernt
mkdir -p "$D"; cp -a "$T/thbroken/." "$D/"; : > "$TH_OUT"; PEL_THEME_SRC=$TH pel_theme an; rc=$?
[ "$rc" = 0 ] && [ ! -e "$D/BREAK" ] && [ -f "$D/plugin.json" ]; t $(( $? == 0 )) "Panel-Theme: kaputte alte Fassung wird ersetzt"
# Panel startet auch ohne Look nicht → nichts anfassen
pel_php_boot() { echo "SQLSTATE[HY000] connection refused"; }
rm -rf "$D"; : > "$TH_OUT"; PEL_THEME_SRC=$TH pel_theme an; rc=$?
[ "$rc" != 0 ] && [ ! -d "$D" ] && grep -q 'Panel startet schon ohne GhostNode-Look nicht' "$TH_OUT"; t $(( $? == 0 )) "Panel-Theme: Panel kaputt ohne Look → nichts eingespielt"
pel_php_boot() { echo; echo GNBOOT=ok; }
PEL_THEME_SRC=$TH pel_theme an >/dev/null; pel_theme aus >/dev/null
[ ! -d "$D" ] && grep -qx 'FILAMENT_DEFAULT_THEME=none' "$PEL_DIR/.env"; t $(( $? == 0 )) "Panel-Theme aus: Plugin weg, Vorgabe-Thema none"
( PEL_THEME_SRC=$T/gibtsnicht; pel_theme an ) >/dev/null 2>&1; t $(( $? != 0 )) "Panel-Theme: fehlende Quelle → Rückgabe ≠ 0"
unset -f install chown pel_php_boot pel_artisan ok warn
# Plugin selbst: keine Datenbank, keine fremden Quellen, Kontrast der Paletten
TP=$TH/src/GhostNodeThemePlugin.php; TC=$TH/resources/css/ghostnode.css
TPCODE=$(php -r 'foreach (token_get_all(file_get_contents($argv[1])) as $x) { if (!is_array($x) || !in_array($x[0], [T_COMMENT, T_DOC_COMMENT], true)) echo is_array($x) ? $x[1] : $x; }' "$TP" 2>/dev/null || sed 's|^ *\*.*||; s|//.*||' "$TP")
[ -n "$TPCODE" ] && ! grep -qE 'DB::|Schema::|Illuminate\\Database|Eloquent|->table\(|Model|Setting|getCustomization|user\(\)|\bquery\(' <<<"$TPCODE" && [ ! -d "$TH/database" ]; t $(( $? == 0 )) "Panel-Theme-Plugin fasst die Datenbank nie an (kein Model, keine Migration)"
! grep -qiE '@import|url\(|https?://' "$TC" && ! grep -qF '</' "$TC"; t $(( $? == 0 )) "Panel-Theme-CSS: keine Importe/fremden Adressen, kein „</“"
! grep -qiE '(pass(wor[dt])?|secret|token|api[-_]?key)[[:space:]]*[:=]' "$TP" "$TC" "$TH/plugin.json"; t $(( $? == 0 )) "Panel-Theme: keine Geheimnisse"
grep -q 'return null;' <<<"$(sed -n '/function getThemeFont/,/}/p' "$TP")" && grep -q 'return null;' <<<"$(sed -n '/function getThemeViteEntry/,/}/p' "$TP")"; t $(( $? == 0 )) "Panel-Theme: keine Web-Schrift (Bunny) und kein Vite-Build"
CR=$(python3 -I "$HERE/theme_contrast.py" pelican "$TP"); rc=$?
t $(( rc == 0 )) "Panel-Theme: Text-, Hilfstext-, Cyan-, Gold-, Rot- und Knopf-Paare ≥ 4.5:1 (dunkel + hell) $(grep -m3 '^FAIL' <<<"$CR" | tr '\n' ' ')"
grep -qE '^PAARE=[0-9]{2,3} FEHLER=0$' <<<"$CR"; t $(( $? == 0 )) "Panel-Theme: Kontrast-Prüfung hat die Paletten gefunden"
[ "$(grep -c '^ok .* Verwaltung ' <<<"$CR")" -ge 40 ] && [ "$(grep -c '^ok .* Abzeichen ' <<<"$CR")" -ge 8 ] && grep -q '^ok .*dunkel+Kontrast Verwaltung --gn-muted' <<<"$CR"
t $(( $? == 0 )) "Panel-Theme: Verwaltung (Seitenleiste, aktiver Eintrag, Tabellen, Abzeichen) in hell/dunkel/erhöhtem Kontrast geprüft"
# Verwaltung: Plugin gilt für ALLE Filament-Bereiche (admin, app, server) – Pelican rc.4 Plugin::shouldLoad filtert „panels“ nur bei Kategorie plugin
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["panels"] is None and d["category"]=="theme"' "$TH/plugin.json"
t $(( $? == 0 )) "Panel-Theme: gilt für alle Bereiche (panels null, Kategorie theme) – auch panel/admin"
miss=""; for sel in '.fi-sidebar-group-label' '.fi-sidebar-item.fi-active > .fi-sidebar-item-btn::before' '.fi-topbar-item.fi-active' '.fi-tabs-item.fi-active' '.fi-ta-header-cell' '.fi-ta-row' '.fi-section' '.fi-modal-window' '.fi-btn.fi-color-primary'; do grep -qF -- "$sel" "$TC" || miss="$miss $sel"; done
[ -z "$miss" ]; t $(( $? == 0 )) "Panel-Theme-CSS: Seitenleiste, Kopfleiste, Reiter, Tabellen, Abschnitte, Fenster, Hauptknopf gestaltet$miss"
! grep -oiE 'font-size:[^;]+' "$TC" | grep -vqE 'font-size: *(0\.75rem|0\.8125rem|0\.875rem|1rem|inherit)$'; t $(( $? == 0 )) "Panel-Theme-CSS: keine Schrift unter 12px"
! grep -qE '@layer|!important *;? *}' <(sed -n '/==== Seitenleiste/,/weniger Bewegung/p' "$TC"); t $(( $? == 0 )) "Panel-Theme-CSS: Verwaltung ohne @layer/!important (Filament-Updates bleiben vorne)"
if command -v php >/dev/null; then   # Plugin-Klasse mit nachgebildeten Panel/Filament-Klassen laden
    cat > "$T/thstub.php" <<'PHP'
<?php
namespace App\Contracts\Plugins { interface HasTheme { } }
namespace Filament { class Panel { public $mode; public function defaultThemeMode($m) { $this->mode = $m; return $this; } } }
namespace Filament\Enums { enum ThemeMode: string { case System = 'system'; case Light = 'light'; case Dark = 'dark'; } }
namespace Filament\Support\Colors { class Color { public static function hex(string $c): array { return [500 => $c]; } } }
namespace Filament\View { class PanelsRenderHook { const STYLES_AFTER = 'panels::styles.after'; } }
namespace {
    require $argv[1];
    $p = new GhostNode\Theme\GhostNodeThemePlugin();
    $panel = new Filament\Panel(); $p->register($panel);
    $c = $p->getThemeColors(); $h = $p->getThemeRenderHooks();
    $html = $h['panels::styles.after']();
    $plugin = json_decode(file_get_contents($argv[2]), true);
    echo json_encode(['id' => $p->getId() === $plugin['id'], 'cls' => get_class($p) === $plugin['namespace'] . '\\' . $plugin['class'],
        'keys' => array_keys($c), 'p400' => $c['primary'][400], 'w400' => $c['warning'][400], 'd400' => $c['danger'][400], 'g950' => $c['gray'][950],
        'style' => str_starts_with($html, '<style id="ghostnode-theme">') && str_contains($html, '--font-family') && str_ends_with($html, '</style>'),
        'dark' => $panel->mode === Filament\Enums\ThemeMode::Dark, 'font' => $p->getThemeFont(), 'vite' => $p->getThemeViteEntry()]), "\n";
}
PHP
    J=$(php "$T/thstub.php" "$TP" "$TH/plugin.json" 2>&1)
    python3 -I -c 'import json,sys; d=json.loads(sys.argv[1]); assert d["id"] and d["cls"], d; assert {"gray","primary","warning","danger","success","info"} <= set(d["keys"]), d; assert (d["p400"],d["w400"],d["d400"],d["g950"])==("#38d5e6","#f3c262","#ff5555","#040609"), d; assert d["style"] and d["dark"] and d["font"] is None and d["vite"] is None, d' "$J" 2>/dev/null
    t $(( $? == 0 )) "Panel-Theme-Plugin lädt (Stub): Id/Klasse passen zu plugin.json, Cyan/Gold/Rot/Hintergrund aus den Tokens, Stylesheet-Hook, Vorgabe dunkel ($J)"
fi
grep -q 'if \[ "\$PEL_THEME" = 1 \]; then pel_theme an || true; fi' "$RSRC" && [ "$(grep -n 'pel_theme an || true' "$RSRC" | cut -d: -f1)" -gt "$(root_grep -n '^    pel_sso$' | cut -d: -f1)" ]
t $(( $? == 0 )) "pel_install: Look nach pel_sso, Fehler halten das Panel nicht auf"
root_grep -q 'PEL_CONF_VARS=(.* PEL_THEME)' && root_grep -q 'PEL_THEME=${PEL_THEME:-1}'; t $(( $? == 0 )) "Panel-Theme: Zustand in pelican.conf, Standard an"
# ---- 9.4: Block „gn-sec94“ (signierte Updates, Rechte, Docker-Firewall, Backup) – nur Wegwerf-Repos und Testschlüssel
eval "$(root_block sec94)"
declare -F gn_git_update >/dev/null; t $(( $? == 0 )) "gn-sec94-Block gefunden"
R=$(docker_fw_rules eth0 "25565 27015:27030/udp bad;rm 7777/tcp")
grep -q -- "-A DOCKER-USER -i eth0 -p tcp -m conntrack --ctorigdstport 25565 -j RETURN" <<<"$R" && grep -q -- "-p udp -m conntrack --ctorigdstport 25565 " <<<"$R"; t $(( $? == 0 )) "Docker-Firewall: Port ohne Protokoll = tcp + udp"
grep -q -- "-p udp -m conntrack --ctorigdstport 27015:27030 -j RETURN" <<<"$R" && ! grep -q -- "-p tcp -m conntrack --ctorigdstport 27015" <<<"$R"; t $(( $? == 0 )) "Docker-Firewall: Bereich nur udp"
! grep -q "bad\|rm" <<<"$R"; t $(( $? == 0 )) "Docker-Firewall: ungültiger Eintrag wird ignoriert"
[ "$(tail -1 <<<"$R")" = "-A DOCKER-USER -i eth0 -j DROP" ] && [ "$(sed -n 2p <<<"$R")" = "-A DOCKER-USER -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN" ]; t $(( $? == 0 )) "Docker-Firewall: Antworten erlaubt, Rest von außen verworfen"
is "$(printf '0.0.0.0:25565->25565/tcp, :::25565->25565/tcp, 0.0.0.0:27015-27020->27015-27020/udp, 127.0.0.1:9000->9000/tcp' | docker_ports_from_ps | paste -sd' ' -)" "25565/tcp 27015:27020/udp" "Docker-Ports aus docker ps (nur öffentliche)"
BACKUP_RECIPIENTS=$T/none; backup_encrypt_cmd a b >/dev/null; t $(( $? != 0 )) "Backup: ohne Empfänger keine Verschlüsselung"
if command -v age-keygen >/dev/null; then
    age-keygen -o "$T/bk.key" 2>/dev/null; age-keygen -y "$T/bk.key" > "$T/bk.pub"; BACKUP_RECIPIENTS=$T/bk.pub
    echo geheim > "$T/plain.tar"; eval "$(backup_encrypt_cmd "$T/plain.tar" "$T/enc.age")"
    ! grep -q geheim "$T/enc.age" && [ "$(age -d -i "$T/bk.key" "$T/enc.age")" = geheim ]; t $(( $? == 0 )) "Backup: mit age verschlüsselt, nur mit dem privaten Schlüssel lesbar"
fi
# Rechte: Code root (hier: aktueller Benutzer), Unterordner bleiben
mkdir -p "$T/code/data" "$T/code/sub"; echo x > "$T/code/a.php"; chmod 666 "$T/code/a.php"; chmod 777 "$T/code/data"
chown() { echo "chown $*" >> "$T/chown.log"; }; : > "$T/chown.log"
code_perms "$T/code" "data:gn-bot"
[ "$(stat -c %a "$T/code/a.php")" = 644 ] && [ "$(stat -c %a "$T/code/data")" = 777 ]; t $(( $? == 0 )) "Rechte: Code nicht mehr für andere schreibbar, data/ unberührt"
grep -q "chown -R gn-bot:gn-bot $T/code/data" "$T/chown.log" && ! grep -q "root:root $T/code/data" "$T/chown.log"; t $(( $? == 0 )) "Rechte: data/ gehört dem Dienst, wird nicht an root gegeben"
unset -f chown
# Signierte Updates mit Wegwerf-GPG-Schlüssel
if command -v gpg >/dev/null && command -v git >/dev/null; then
    export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1   # keine Git-Einstellungen des Rechners (z. B. SSH-Signatur)
    export GNUPGHOME=$T/gpg-sign; mkdir -m 700 "$GNUPGHOME"
    gpg --batch --quiet --passphrase '' --quick-gen-key "Test Signer <test@example.invalid>" ed25519 sign never 2>/dev/null
    FPR=$(gpg --batch --with-colons --list-secret-keys | awk -F: '/^fpr/{print $10; exit}')
    gpg --batch --armor --export "$FPR" > "$T/keys.asc"
    G() { git -c user.name=t -c user.email=test@example.invalid -c commit.gpgsign=false "$@"; }
    G init -q -b main "$T/up"; (cd "$T/up" && echo 1 > f && G add f && G commit -q -m eins)
    G clone -q "$T/up" "$T/inst" 2>/dev/null
    (cd "$T/up" && echo 2 > f && G commit -qam zwei -S"$FPR" && echo 3 > f && G commit -qam "drei unsigniert")
    unset GNUPGHOME
    UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/keys.asc; UPDATE_GNUPG=$T/gpg-check; GN_ALLOW_UNSIGNED=0
    gpg_keys_import
    rc=0; gn_git_update "$T/inst" || rc=$?
    is "$rc/$(git -C "$T/inst" log -1 --format=%s)" "0/zwei" "Update: nur bis zum neuesten signierten Commit, unsignierte obendrauf übersprungen"
    (cd "$T/up" && echo 4 > f && G commit -qam "vier unsigniert")
    rc=0; gn_git_update "$T/inst" || rc=$?
    is "$rc/$(git -C "$T/inst" log -1 --format=%s)" "2/zwei" "Update: ohne neue Signatur bleibt alles, wie es ist"
    GNUPGHOME=$T/gpg-other; export GNUPGHOME; mkdir -m 700 "$GNUPGHOME"; gpg --batch --quiet --passphrase '' --quick-gen-key "Fremd <x@example.invalid>" ed25519 sign never 2>/dev/null
    F2=$(gpg --batch --with-colons --list-secret-keys | awk -F: '/^fpr/{print $10; exit}'); (cd "$T/up" && echo 5 > f && G commit -qam "fremd signiert" -S"$F2"); unset GNUPGHOME
    rc=0; gn_git_update "$T/inst" || rc=$?
    is "$rc/$(git -C "$T/inst" log -1 --format=%s)" "2/zwei" "Update: Signatur mit fremdem Schlüssel zählt nicht"
    # Tag-Name als Option („--help“): verify-tag --help gibt rc 0 – darf nie als Signatur zählen
    (cd "$T/up" && G update-ref refs/tags/--help HEAD && G update-ref refs/tags/-h HEAD)
    rc=0; gn_git_update "$T/inst" || rc=$?
    is "$rc/$(git -C "$T/inst" log -1 --format=%s)" "2/zwei" "Update: Tag „--help“/„-h“ gilt nicht als Signatur"
    git -C "$T/inst" tag --points-at origin/main 2>/dev/null | grep -qx -- '--help'; t $(( $? == 0 )) "Update: Tag „--help“ wurde tatsächlich mitgeholt (Test greift)"
    (cd "$T/up" && G update-ref -d refs/tags/--help && G update-ref -d refs/tags/-h); git -C "$T/inst" update-ref -d refs/tags/--help; git -C "$T/inst" update-ref -d refs/tags/-h
    (cd "$T/up" && G tag -s v9 -m frei -u "$FPR" HEAD 2>/dev/null) || (cd "$T/up" && GNUPGHOME=$T/gpg-sign G tag -s v9 -m frei -u "$FPR" HEAD)
    rc=0; gn_git_update "$T/inst" || rc=$?
    is "$rc/$(git -C "$T/inst" log -1 --format=%s)" "0/fremd signiert" "Update: signierter Tag gibt einen Commit frei"
    (cd "$T/up" && G reset -q --hard HEAD~3 && echo 9 > f && GNUPGHOME=$T/gpg-sign G commit -qam umgeschrieben -S"$FPR")
    rc=0; gn_git_update "$T/inst" || rc=$?
    is "$rc/$(git -C "$T/inst" log -1 --format=%s)" "1/fremd signiert" "Update: umgeschriebene Historie wird nicht übernommen (nur Fast-Forward)"
    UPDATE_GPG_KEYS=$T/none; GN_ALLOW_UNSIGNED=0; rc=0; gn_git_update "$T/inst" || rc=$?; t $(( rc != 0 )) "Update: ohne Schlüssel und ohne „von Hand“ kein automatisches Update"
    # 9.5.3: Repo ohne „main“ (Standard-Zweig anders benannt, flacher Sparse-Klon wie auf dem Server)
    G init -q -b claude/x "$T/up2"; (cd "$T/up2" && mkdir -p apps/a && echo 1 > apps/a/f && G add . && G commit -q -m eins)
    G clone -q --depth 1 --filter=blob:none --sparse "file://$T/up2" "$T/inst2" 2>/dev/null; git -C "$T/inst2" sparse-checkout set apps/a
    (cd "$T/up2" && echo 2 > apps/a/f && G commit -qam zwei)
    is "$(gn_git_default_branch "$T/inst2")" "claude/x" "Update: Standard-Zweig des Repos wird erkannt"
    UPDATE_GPG_KEYS=$T/none; GN_ALLOW_UNSIGNED=1; rc=0; gn_git_update "$T/inst2" || rc=$?
    is "$rc/$(git -C "$T/inst2" log -1 --format=%s)/$(cat "$T/inst2/apps/a/f")" "0/zwei/2" "Update: Repo ohne main wird aktualisiert (kein „git fetch fehlgeschlagen“)"
    GN_ALLOW_UNSIGNED=0
    unset GIT_CONFIG_GLOBAL GIT_CONFIG_NOSYSTEM
fi
# Agent: Server-Code (TOTP) – Python-Teil des Agents mit Testpfaden
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
python3 - "$T" <<'PY' > "$T/otp.log" 2>&1
import sys, os, base64, time, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
a.OTP_KEY = T + '/otp.key'; a.OTP_LAST = T + '/otp.last'; a.LOG = T + '/agent.log'
print('missing', a.otp_check('123456')[0])
sec = os.urandom(20); open(a.OTP_KEY, 'w').write(base64.b32encode(sec).decode().rstrip('=')); os.chmod(a.OTP_KEY, 0o644)
print('badperm', a.otp_check(a.otp_code(sec, int(time.time()) // 30))[0])
os.chmod(a.OTP_KEY, 0o600)
c = a.otp_code(sec, int(time.time()) // 30)
print('ok', a.otp_check(c)[0], 'replay', a.otp_check(c)[0])
print('old', a.otp_check(a.otp_code(sec, int(time.time()) // 30 - 20))[0], 'wrong', a.otp_check('000000' if c != '000000' else '111111')[0])
print('plain', 'backup' in a.PLAIN and 'ssh_key_add' not in a.PLAIN and 'update' not in a.PLAIN)
PY
grep -q "missing True" "$T/otp.log"; t $(( $? == 0 )) "Agent: Server-Code ist optional (ohne Schlüssel keine Prüfung)"
grep -q "badperm False" "$T/otp.log"; t $(( $? == 0 )) "Agent: Schlüssel mit lesbaren Rechten wird abgelehnt"
grep -q "ok True replay False" "$T/otp.log"; t $(( $? == 0 )) "Agent: richtiger Code einmal gültig, zweites Mal abgelehnt"
grep -q "old False wrong False" "$T/otp.log"; t $(( $? == 0 )) "Agent: alter oder falscher Code abgelehnt"
grep -q "plain True" "$T/otp.log"; t $(( $? == 0 )) "Agent: nur Backup/Prüfung/Wächter/Protokolle ohne Server-Code $(head -c 300 "$T/otp.log")"
grep -q '41 4 \* \* \* root ghostnode-run update bash .* update --yes --auto"; fi' "$RSRC" && grep -q 'signing_configured; then echo "41 4' "$RSRC"; t $(( $? == 0 )) "Cron: Auto-Update nur mit Signaturprüfung (--auto)"
root_grep -q "ProtectProc=invisible" && root_grep -q 'write_unit ghostnode-bot .* gn-bot "\$dir/data"'; t $(( $? == 0 )) "Dienste: eigene Benutzer, Prozesse unsichtbar"

# 9.6: jeder Befehl mit Unterbefehl muss am Options-Parser vorbeikommen (vorher: „Unbekannte Option: status“ bei avatare/bann)
if command -v runuser >/dev/null 2>&1 && id nobody >/dev/null 2>&1; then
    for c in "avatare status" "avatar sync" "profilbilder status" "bann status" "banne sync" "socialapi status" "social-api status" "webcache reddit vrchat neu" \
             "admin-geraet liste" "admin-geraete liste" "mailcow status" "cloud ziele" "cloud test 1" "cloud jetzt 1" "cloud an 1" "cloud aus 1" "mastodon sperrliste status" "firewall status" "fdroid status" "instagram status" "postfach status" "mail check" "pelican status" "sso status" "versionen pruefen --leise" "versions liste" "versionen update mastodon --ja" "tempo status" "tempo check" "tempo an brotli bbr" "mcp status" "mcp token neu test --nur-lesen" "nitter status" "nitter konto liste" "nitter konto --stdin" "speicher status" "speicher bereich an alle --ja" "dns import example.org --datei=/root/zone.txt" "dns sekundaer einrichten --datei=/root/kopplung" "nameserver import example.org --datei=/root/z" "wing config --datei=/root/c.yml" "knoten firewall --ports=7777" "nextcloud occ user:add --email=a@example.org"; do
        o=$(cd / && runuser -u nobody -- bash "$SCRIPT" $c 2>&1 | head -n 3)
        case "$o" in *"Unbekannte Option"*) t 0 "Parser lässt „ghostnode $c“ nicht durch" ;; *) t 1 "" ;; esac
    done
fi
# 9.6: „ghostnode update“ ohne --unsigned nur für root, im Terminal, über SSH, wenn der SSH-Server nur Schlüssel erlaubt – nie für Cron (--auto)
eval "$(root_func ssh_key_only_session)"
sshd() { printf 'passwordauthentication %s\nkbdinteractiveauthentication no\n' "$SSHD_PW"; }
id() { echo 0; }
TSK=$(mktemp); { declare -f ssh_key_only_session sshd id; echo 'ssh_key_only_session'; } > "$TSK"
r() { SSHD_PW=$1 AUTO_RUN=$2 SSH_CONNECTION=$3 script -qec "bash $TSK" /dev/null >/dev/null 2>&1; }
if command -v script >/dev/null 2>&1; then
    export SSHD_PW AUTO_RUN SSH_CONNECTION
    r no 0 "1.2.3.4 5 6.7.8.9 22"; t $(( $? == 0 )) "SSH-Schlüssel-Sitzung als root: Update ohne --unsigned erlaubt"
    r yes 0 "1.2.3.4 5 6.7.8.9 22"; t $(( $? != 0 )) "SSH mit Passwort erlaubt: weiter nur mit --unsigned"
    r no 1 "1.2.3.4 5 6.7.8.9 22"; t $(( $? != 0 )) "Cron/Agent (--auto): nie ohne Signatur"
    r no 0 ""; t $(( $? != 0 )) "nicht über SSH (lokale Konsole): weiter nur mit --unsigned"
fi
unset -f sshd id r; rm -f "$TSK"
# Anmeldung mit Telegram (inc/modules/tglogin.php): Token nur als Geheimnis, nur für die Webseite (FPM-Pool + web.env 0640), über `ghostnode secrets` pflegbar
grep -qE '^SECRET_VARS=\(.*' "$RSRC" && awk '/^SECRET_VARS=\(/,/\)/' "$RSRC" | grep -q 'GN_TELEGRAM_LOGIN_TOKEN GN_TELEGRAM_LOGIN_BOT'; t $(( $? == 0 )) "Telegram-Anmeldung: Token in SECRET_VARS (secrets.env 0600)"
grep -E '^\s*for v in HYPERATE_API_KEY .*; do' "$RSRC" | grep -q 'GN_TELEGRAM_LOGIN_TOKEN'; t $(( $? == 0 )) "Telegram-Anmeldung: in der Liste von „ghostnode secrets“"
[ "$(grep -cE "(for v in|save_kv \"\\\$CONF_DIR/web.env\") GN_DISCORD_CLIENT_ID .*GN_TELEGRAM_LOGIN_TOKEN GN_TELEGRAM_LOGIN_BOT" "$RSRC")" = 2 ]; t $(( $? == 0 )) "Telegram-Anmeldung: Token an PHP-FPM-Pool und web.env der Webseite"
grep -n 'GN_TELEGRAM_LOGIN_TOKEN' "$RSRC" | grep -vE 'SECRET_VARS|for v in|save_kv|GN_BOT_MATRIX_HS' | grep -qE 'echo|printf.*TELEGRAM_LOGIN_TOKEN\}'; t $(( $? != 0 )) "Telegram-Anmeldung: Token wird nirgends ausgegeben"
echo "server_root_test: $PASS ok, $FAILN Fehler"
# optionale Mastodon-Rolle (eigene Datei, gleiche Regeln: nur Mocks)
bash "$HERE/mastodon_root_test.sh"; MR=$?
# Mastodon-Quelle GhostNode-Fork (quelle/bauen: nur signierte Quelle, gleiche Version, Bau mit RAM/Platz-Prüfung, Umschalten mit Backup + Rücknahme)
bash "$HERE/mstdnfork_root_test.sh" < /dev/null; MFR=$?
# optionale Cloud-Kopie der Backups (eigene Datei, nur Mocks)
bash "$HERE/cloud_root_test.sh"; CR=$?
# internes Postfach (Block „gn-postfach“: Postfix nur lokal, Port 25 nie öffentlich, SASL 0600)
bash "$HERE/postfach_root_test.sh"; PR=$?
# 9.7: öffentlicher Mailserver (Block „gn-mail“: kein offenes Relay, postscreen, rspamd/DKIM 0600, Port 25 nur mit „mail an“)
bash "$HERE/mail_root_test.sh"; MLR=$?
# 9.6: optionale Instagram-Brücke (Block „gn-instagram“: Deploy-Key 0600, nur öffentlicher Schlüssel, feste GitHub-Host-Schlüssel)
bash "$HERE/instagram_root_test.sh"; IR=$?
# 9.6: eigene F-Droid-Paketquelle (Block „gn-fdroid“: Schlüssel 0600, Passwort nie auf argv, nur geprüfte APKs, atomar veröffentlicht)
bash "$HERE/fdroid_root_test.sh"; FR=$?
# GhostNode-Anmeldung als Standard (Panel + Mastodon), RootAdmin → Admin, Agent-Aufträge für die eigene Anmeldung (Block „gn-sso“)
bash "$HERE/sso_root_test.sh"; SR=$?
# 9.8: Firewall (Block „gn-fw“: Eingaben, geschützte Ports, nur gn-fw-Regeln auf ufw + Docker-Kette, Pelican-Abgleich, Agent-Aufträge)
bash "$HERE/fw_root_test.sh"; FWR=$?
# 9.6: Panel-Grenzen je Rolle + Sperren bei entzogenem Panel-Recht (Block „gn-pellimits“, Panel-PHP gegen Platzhalter-Klassen)
bash "$HERE/pellimits_root_test.sh"; PLR=$?
# eigenes Panel-Plugin „GhostNode Subuser Picker“ (Block „gn-pelsub“: einspielen/aktivieren/zurücknehmen, Befehl subuser-picker an|aus)
bash "$HERE/pelsub_root_test.sh"; PSR=$?
# Panel hängt im Wartungsmodus (artisan down ohne up): Selbstheilung + „pelican wartung“
bash "$HERE/pelup_root_test.sh"; PUR=$?
# Update-Signaturschlüssel: Ordner statt Datei / ohne gültigen Eintrag → nicht eingerichtet, Fehler in „check“
bash "$HERE/signers_root_test.sh"; SGR=$?
# 9.6: Mail-Programme + Webmailer (Block „gn-mailprog“: Dovecot nur TLS/kein PAM, Submission nur angemeldet, Roundcube mit Prüfsumme + Signatur)
bash "$HERE/mailprog_root_test.sh"; MPR=$?
# 9.6: Profilbilder → Mastodon + Gameserver-Panel (Block „gn-avatar“: GhostNode ist die einzige Quelle, nur bei Änderung, Bild über stdin)
bash "$HERE/avatar_root_test.sh"; AVR=$?
# 9.6: Mailcow statt eigenem Mail-Stack (Block „gn-mailcow“: fester Tag + Commit, Stufen parallel → umschalten → zurueck, Geheimnisse nie auf argv, nichts wird gelöscht)
bash "$HERE/mailcow_root_test.sh"; MCR=$?
# GhostSocial API (Block „gn-socialapi“: nur 127.0.0.1, Schlüssel je Aufrufer nur als SHA-256 im Dienst, Grauzone nur Besitzerin, Schlüssel nie auf argv/Bildschirm)
bash "$HERE/socialapi_root_test.sh"; SAR=$?
# 🐦 eigene Nitter-Instanz (Block „gn-nitter“: nur 127.0.0.1:18100, feste Abbilder, Cookies nur unsichtbar/stdin und 0600, nie auf Bildschirm/argv)
bash "$HERE/nitter_root_test.sh" < /dev/null; NTR=$?
# ⚡ Speedboost „ghostnode tempo“ (Block „gn-tempo“: OPcache, BBR, Brotli, Mastodon-Größen, zram, Slow-Logs – alles mit Rückbau und Prüfung vor dem Neuladen)
bash "$HERE/tempo_root_test.sh" < /dev/null; TPR=$?
# 9.6: GhostNode-Bann → Mastodon (Block „gn-bann“: Aufträge der Webseite, Hooks nur mit declare -F, nie vor dem Löschdatum, Grund bereinigt)
bash "$HERE/bann_root_test.sh"; BNR=$?
bash "$HERE/admindev_root_test.sh"; ADR=$?
# 🔄 Updater für die fest eingetragenen Werkzeuge (Block „gn-versionen“: versions.env nur gelesen/geprüft, nur Terminal, „ja“/„hauptversion“, Backup vorher, Rücknahme, Agent prüft nur)
bash "$HERE/versionen_root_test.sh"; VRR=$?
# MCP-Server für den Obsidian-Vault (Block „gn-mcp“: nur 127.0.0.1 + nginx mit TLS, Tokens nur als SHA-256, Deploy-Key nur öffentlich angezeigt)
bash "$HERE/mcp_root_test.sh"; MCR2=$?
# Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain (Block „gn-sylvan“: eigener Pool/DB/nginx, Import mit Sicherung, Zugang nur root)
bash "$HERE/sylvan_root_test.sh"; SYR=$?
# Notzugang (Block „gn-zugang“): nur root + Terminal + SSH-Schlüssel-Sitzung (Passwörter am SSH-Server aus), Protokoll ohne Geheimnis
bash "$HERE/zugang_root_test.sh"; ZGR=$?
# eigene Nameserver (Block „gn-dns“: Knot DNS, Einträge streng geprüft, kzonecheck vor dem Aktivieren, TSIG nie auf argv/Bildschirm, Kopplung 0600)
bash "$HERE/dns_root_test.sh" < /dev/null; DNR=$?
# 🌐 dauerhafte Zweit-Domain (Block „gn-zweitdomain“: nur bei passendem DNS, nginx-Block ohne Umleitung auf die Hauptdomain, eigenes Zertifikat, GN_ALT_DOMAIN nur aus der Server-Einstellung, Mastodon ALTERNATE_DOMAINS, Rückbau bei nginx-Fehler)
bash "$HERE/zweitdomain_root_test.sh" < /dev/null; ZDR=$?
# 👑 RootAdmin (Block „gn-superuser“ + Agent „gn-superuser-agent“): Namen wie auf der Webseite, letzter nur mit --force, nur RootAdmins (normale Admins auch mit Server-Code nie)
bash "$HERE/superuser_root_test.sh"; SUR=$?
# 🔐 Freigabe-Anfragen (Block „gn-freigabe“ + Agent approval_check): echte P-256-Signaturen, Liste nur root (0700/0600), einmalig, Ablauf
bash "$HERE/freigabe_root_test.sh" < /dev/null; FGR=$?
# 🔌 Claude-Konnektor „Server-Aktionen“ (Agent-Block „gn-claude-agent“): via=claude nur feste Liste, ändernde nur mit Geräte-Freigabe, alles andere nie
bash "$HERE/aktionen_root_test.sh" < /dev/null; AKR=$?
# ⬆️ Update-Freigabe per Passkey (Agent-Block „gn-update-agent“ + Einmal-Pin in gn_git_update + „ghostnode freigabe passkey“): WebAuthn-Prüfung im Agent, nur vorwärts auf dem Zweig
bash "$HERE/updfreigabe_root_test.sh" < /dev/null; UFR=$?
# 🗄 Zusatzspeicher (Block „gn-speicher“: nie derselbe Zugang wie die Backups, Schlüssel 0600, kopieren + prüfen + umschalten mit Rücknahme, fail closed)
bash "$HERE/speicher_root_test.sh" < /dev/null; SPR=$?
# 📥 Umzug aus einer Cloud (Block „gn-speicherimport“: eigener Sub-Account, Token nie in argv/Protokoll, nur copy, Prüfung)
bash "$HERE/speicherimport_root_test.sh" < /dev/null; SIR=$?
# Zweitserver für ns2 (server/ghostnode-ns2.sh): Hauptserver-Schlüssel nur von seiner IP, nie Aussperren, Firewall SSH zuerst
bash "$HERE/ns2_root_test.sh" < /dev/null; N2R=$?
# Basis-Blöcke (gn-web/gn-db/gn-unit/gn-tls): nginx-/Apache-Vhosts, systemd-Härtung, data/config.php 0600, Verlängerungs-Hook
bash "$HERE/basis_root_test.sh" < /dev/null; BAR=$?
# 🛰 externer Wächter (Block „gn-waechter“): Ausfall erst nach 2 Fehlschlägen, Erinnerung stündlich, eigenes Netz gestört → still, Zugänge nie in argv/conf/Ausgabe
bash "$HERE/waechter_root_test.sh" < /dev/null; WAR=$?
# 📝 Dokumente: CryptPad (Block „gn-docs“: feste Version + Commit, Bau als gn-docs, nur 127.0.0.1, gehärtete Unit, Geheimnis nur in Dateien 0600, CryptPad-Passwort Pflicht)
bash "$HERE/docs_root_test.sh" < /dev/null; DOR=$?
# ☁️ Nextcloud (Block „gn-nextcloud“: Abbilder fest per Tag + Digest, eigene Datenbank über den MariaDB-Socket, Geheimnisse nie in argv, Update mit Sicherungspunkt + Rücknahme, nie mehr als eine Hauptversion)
bash "$HERE/nextcloud_root_test.sh" < /dev/null; NCR=$?
# 🪟 Windows-App (Block „gn-uikatalog“): Katalog = nur vorhandene Befehle, ui-status-JSON, logs nur verwaltete Dienste, Geheimnisse geschwärzt
bash "$HERE/uikatalog_root_test.sh" < /dev/null; UKR=$?
# Basis-Blöcke (gn-pelican/pelcmd, gn-migrate, gn-scripts, gn-ssh, gn-check, gn-pma, gn-cron …): Marken, Pins + SHA-256, pel_ver_ge, Umzugs-Archiv, script_meta, ssh_valid_key, http_code
bash "$HERE/basis2_root_test.sh" < /dev/null; B2R=$?
# 🧪 Golden-Tests: Hilfe, Tab-Vervollständigung und Fingerabdruck des Scripts (tools/tests/golden/; Aktualisieren: --update)
bash "$HERE/golden_root_test.sh" < /dev/null; GOR=$?
# 🧩 Modul-Aufteilung (server/module/NN-NAME.sh): jedes Modul genau einmal an fester Stelle, fehlendes Modul → Abbruch, Rechte als root korrigiert
bash "$HERE/modul_root_test.sh" < /dev/null; MOR=$?
# 📦 Programme in server/libexec (ghostnode-agent/-backup/-cron/-run/-watchdog): Syntax, Platzhalter, gleich der alten Heredoc-Ausgabe (bis auf die genannten S2-Änderungen)
bash "$HERE/libexec_root_test.sh" < /dev/null; LXR=$?
# 🔒 S2: libexec-Programme laden/führen nur Dateien aus, die nur root (bzw. der ausführende Benutzer) ändern kann – Backup/Wächter melden laut und laufen weiter
bash "$HERE/libexec_trust_root_test.sh" < /dev/null; LTR=$?
# 🔒 Sicherheits-Kern (ERR-Trap ohne Befehlstext, Konfiguration nur aus sicheren Dateien, Geheimnisse nicht exportiert, globale Sperre, NodeSource-Fingerabdruck, Zustand von install/update)
bash "$HERE/kern_root_test.sh" < /dev/null; KRR=$?
# 🤖 FediFetcher für Mastodon (Block „gn-fedifetcher“: fester Commit + Hashes, Token nur 0600/LoadCredential, nur lesen, Not-Aus überspringt, Widerruf bei aus)
bash "$HERE/fedifetcher_root_test.sh" < /dev/null; FFR=$?
# 💾 SQLite-Kopie im Backup (ersetzt den Spiegel in die alte MySQL): Export als Web-Benutzer, im verschlüsselten Archiv, Fehler → Code 3, Hinweis OLD_DB_MIRROR
bash "$HERE/backupsqlite_root_test.sh" < /dev/null; BSR=$?
# 🪟 Windows-Wächter: kein verfolgter Pfad mit reserviertem Namen (con, nul, aux …) oder ungültigen Zeichen – das Repository muss unter Windows auscheckbar sein
php "$HERE/winpaths_test.php" < /dev/null; WPR=$?
# 🪧 Anmeldebild (Block „gn-motd“ + libexec/ghostnode-motd.py): an/aus stellt Ubuntus Zustand exakt wieder her, idempotent, Warnungen, keine Farben ohne Terminal/mit NO_COLOR, < 1 s, immer Code 0
bash "$HERE/motd_root_test.sh" < /dev/null; MTR=$?
bash "$HERE/emptyset_root_test.sh" < /dev/null; EMR=$?
# 📤 GhostDrop (Block „gn-upload“): Einrichtung mit Attrappen + echter Server-Block in einem Wegwerf-nginx (Köpfe, 451/410/404, kein PHP, nur GET/HEAD)
bash "$HERE/upload_root_test.sh" < /dev/null; UPR=$?
# 🎥 Video-Hilfe der 18+-Prüfung (Block „gn-videocheck“ + libexec/ghostnode-videocheck.py): feste Pakete/Modelle, Härtung, Einrichtung mit Attrappen, Python-Logik
bash "$HERE/videocheck_root_test.sh" < /dev/null; VCR=$?
# 🔐 Login-IP (Block „gn-loginip“): IP-Prüfung, echter Wegwerf-nginx mit zwei Adressen (Auswahlregel, nur Anmelde-Pfade), ufw ganz oben, Docker DOCKER-USER, an/aus
bash "$HERE/loginip_root_test.sh" < /dev/null; LIR=$?
# 📸 Pixelfed (Block „gn-pixelfed“): Pin (Tag + Commit), Pool/nginx/Valkey/Dienste, .env ohne Registrierung, Idempotenz, Update mit Rücknahme, Not-Aus-Wache, Abgleich, kein Geheimnis in argv
bash "$HERE/pixelfed_root_test.sh" < /dev/null; PXR=$?
# 🔞 Darkroom (Block „gn-darkroom“): Tor (auth_request) vor jedem Ort inkl. Medien, echter nginx -t, Föderation/Registrierung/Mail aus, eigene Namen, Tor-Schlüssel 0640, fail closed, Backup nur verschlüsselt
bash "$HERE/darkroom_root_test.sh" < /dev/null; DRR=$?
# 🔞 *** (Block „gn-darkroom“, Export für die geschlossene GhostStrip-API): Schlüssel, sicheres Kopieren, fail closed
bash "$HERE/strip_root_test.sh" < /dev/null; STR=$?
# 🧩 Dienste (Block „gn-dienste“ + Agent „gn-dienste-agent“): Whitelist/Werte, nur-RootAdmin, Darkroom ohne Föderation, Admin nur mit Tor-Liste, Abgleich-Rollen/Bann-Sperren bleiben
bash "$HERE/dienste_root_test.sh" < /dev/null; DSR=$?
# 🐳 Docker-Adressbereich (pel_docker_pools): automatisch angelegte Netze nie im Bereich von Mailcow/Wings/Nextcloud/Postfach, daemon.json behutsam ergänzt
bash "$HERE/dockerpool_root_test.sh" < /dev/null; DPR=$?
# 🎮 Game Hub (Block „gn-gamehub“): Befehle, Zeitplan (Cron), install/update, check, Sperre, Einbindung – nur Attrappen
bash "$HERE/gamehub_root_test.sh" < /dev/null; GHR=$?
# 🎬 GhostMovie (Block „gn-movie“): Befehle, Zugang (Schlüssel nie sichtbar, 0640), Zeitplan, install/update, check, Sperre, Einbindung – nur Attrappen
bash "$HERE/movie_root_test.sh" < /dev/null; MVR=$?
# 🎮 Zweiter Knoten „nur Wings“ (Block „gn-wings“): Eingaben, YAML-Prüfung (falsche Panel-URL, kaputte YAML, Token nie sichtbar), Firewall mit SSH zuerst (Aussperr-Schutz), Hooks (Port 80 nur für ACME), ganzer Ablauf auf Debian 12 + Ubuntu im Mount-Namespace (falsche SHA-256 → nichts eingebaut)
bash "$HERE/wings_root_test.sh" < /dev/null; WGR=$?
# 💬 GhostChat (Block „gn-matrix“): Pins (Tag + Digest, SHA-256), Föderation aus als Standard, OIDC-Anmeldung, Einrichten mit Attrappe der Synapse-Admin-API, Abgleich (Sperren/Admin), Not-Aus, kein Geheimnis in argv
bash "$HERE/matrix_root_test.sh" < /dev/null; MXR=$?
echo; echo "--- GhostChat-Brücken (Discord/Telegram)"
bash "$HERE/matrixbruecke_root_test.sh" < /dev/null; MBR=$?
echo; echo "--- GhostChat-Ankündigungen"
bash "$HERE/matrixank_root_test.sh" < /dev/null; MAR=$?
echo; echo "--- GhostChat-Standard-Space"
bash "$HERE/matrixstandard_root_test.sh" < /dev/null; MSR=$?
# ---- Datenschutz: nginx-Protokolle 14 Tage, Backup ohne Schlüssel laut, PHP ohne openssl = Fehler
(
    PASS=0; FAILN=0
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
    echo "datenschutz (server_root_test): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
); DSR_=$?; t $(( DSR_ == 0 )) "Datenschutz-Prüfungen (Protokolle, Backup-Schlüssel, openssl)"
# ⬆️ ghostnode update <dienst> | dienste | server (Block „gn-update“): Namen/Aliase, richtige Funktion je Dienst, kein apt bei Dienst/dienste, nur apt bei server, Agent + Webseite
bash "$HERE/update_root_test.sh" < /dev/null; UPR=$?
# 📜 Regel-Zentrale (Block „gn-regeln“): Export streng geprüft (18+ nie an jugendfreie Ziele), Regeltext nur über stdin, GhostChat-Regel-Raum/🔞-Räume mit Attrappe
echo; echo "--- Regel-Zentrale"
bash "$HERE/regeln_root_test.sh" < /dev/null; RZR=$?
echo; echo "--- 🛡 GhostVPN (WireGuard, Peers je Konto, Wand)"
bash "$HERE/vpn_root_test.sh" < /dev/null; VPR=$?
echo; echo "--- 🚨 Lockdown (SSH neuer Port, Firewall mangle, Web 503, Totmann)"
bash "$HERE/lockdown_root_test.sh" < /dev/null; LDR=$?
echo; echo "--- 🖥 GhostDesktop (xrdp nur über GhostVPN, Konto, Lockdown)"
bash "$HERE/desktop_root_test.sh" < /dev/null; DKR=$?
echo; echo "--- 🎙 Sprachraum im Browser (GhostVoice Web: Brücke, nginx, Unit, Schlüssel, Apache-Mikrofon, Node-Tests mit Schein-mumble-server)"
bash "$HERE/voiceweb_root_test.sh" < /dev/null; VWR=$?
[ "$FAILN" = 0 ] && [ "$VWR" = 0 ] && [ "$DNR" = 0 ] && [ "$AVR" = 0 ] && [ "$MR" = 0 ] && [ "$CR" = 0 ] && [ "$PR" = 0 ] && [ "$MLR" = 0 ] && [ "$IR" = 0 ] && [ "$FR" = 0 ] && [ "$SR" = 0 ] && [ "$FWR" = 0 ] && [ "$PLR" = 0 ] && [ "$PSR" = 0 ] && [ "$PUR" = 0 ] && [ "$MPR" = 0 ] && [ "$MCR" = 0 ] && [ "$SAR" = 0 ] && [ "$NTR" = 0 ] && [ "$BNR" = 0 ] && [ "$ADR" = 0 ] && [ "$VRR" = 0 ] && [ "$MCR2" = 0 ] && [ "$SYR" = 0 ] && [ "$ZGR" = 0 ] && [ "$SUR" = 0 ] && [ "$FGR" = 0 ] && [ "$UFR" = 0 ] && [ "$SPR" = 0 ] && [ "$SIR" = 0 ] && [ "$UPR" = 0 ] && [ "$N2R" = 0 ] && [ "$WAR" = 0 ] && [ "$DOR" = 0 ] && [ "$UKR" = 0 ] && [ "$B2R" = 0 ] && [ "$BAR" = 0 ] && [ "$GOR" = 0 ] && [ "$MOR" = 0 ] && [ "$LXR" = 0 ] && [ "$LTR" = 0 ] && [ "$KRR" = 0 ] && [ "$TPR" = 0 ] && [ "$FFR" = 0 ] && [ "$BSR" = 0 ] && [ "$MTR" = 0 ] && [ "$WPR" = 0 ] && [ "$NCR" = 0 ] && [ "$EMR" = 0 ] && [ "$VCR" = 0 ] && [ "$LIR" = 0 ] && [ "$ZDR" = 0 ] && [ "$GHR" = 0 ] && [ "$MVR" = 0 ]
[ "$FAILN" = 0 ] && [ "$VWR" = 0 ] && [ "$DNR" = 0 ] && [ "$AVR" = 0 ] && [ "$MR" = 0 ] && [ "$MFR" = 0 ] && [ "$CR" = 0 ] && [ "$PR" = 0 ] && [ "$MLR" = 0 ] && [ "$IR" = 0 ] && [ "$FR" = 0 ] && [ "$SR" = 0 ] && [ "$FWR" = 0 ] && [ "$PLR" = 0 ] && [ "$PSR" = 0 ] && [ "$PUR" = 0 ] && [ "$MPR" = 0 ] && [ "$MCR" = 0 ] && [ "$SAR" = 0 ] && [ "$NTR" = 0 ] && [ "$BNR" = 0 ] && [ "$ADR" = 0 ] && [ "$VRR" = 0 ] && [ "$MCR2" = 0 ] && [ "$SYR" = 0 ] && [ "$ZGR" = 0 ] && [ "$SUR" = 0 ] && [ "$FGR" = 0 ] && [ "$UFR" = 0 ] && [ "$AKR" = 0 ] && [ "$SPR" = 0 ] && [ "$SIR" = 0 ] && [ "$UPR" = 0 ] && [ "$N2R" = 0 ] && [ "$WAR" = 0 ] && [ "$DOR" = 0 ] && [ "$UKR" = 0 ] && [ "$B2R" = 0 ] && [ "$BAR" = 0 ] && [ "$GOR" = 0 ] && [ "$MOR" = 0 ] && [ "$LXR" = 0 ] && [ "$LTR" = 0 ] && [ "$KRR" = 0 ] && [ "$TPR" = 0 ] && [ "$SGR" = 0 ] && [ "$BSR" = 0 ] && [ "$MTR" = 0 ] && [ "$WPR" = 0 ] && [ "$NCR" = 0 ] && [ "$EMR" = 0 ] && [ "$VCR" = 0 ] && [ "$LIR" = 0 ] && [ "$ZDR" = 0 ] && [ "$PXR" = 0 ] && [ "$DRR" = 0 ] && [ "$DPR" = 0 ] && [ "$GHR" = 0 ] && [ "$WGR" = 0 ] && [ "$DSR" = 0 ] && [ "$MXR" = 0 ] && [ "$STR" = 0 ] && [ "$MBR" = 0 ] && [ "$MAR" = 0 ] && [ "$MSR" = 0 ] && [ "$RZR" = 0 ] && [ "$UPR" = 0 ] && [ "$MVR" = 0 ] && [ "$VPR" = 0 ] && [ "$LDR" = 0 ] && [ "$DKR" = 0 ]
