#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016,SC1111,SC2319,SC1091   # Variablen liest der eval-geladene Block; „…“ ist Absicht
# Tests: Rückspiel-Test („ghostnode backup test“) und Lösch-Protokoll-Abgleich (Block gn-backupcfg) – nur mit Wegwerf-Ordnern und,
# wenn MariaDB installiert ist, einem eigenen Wegwerf-Server (eigener Socket, eigener Datenordner). Aufruf: bash tools/tests/restoretest_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); MPID=
ende() { if [ -n "$MPID" ]; then kill "$MPID" 2>/dev/null; wait "$MPID" 2>/dev/null; fi; rm -rf "${T:?}"; }
trap ende EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
eval "$(root_block cloud)"
eval "$(root_block backupcfg)"
OUT=$T/out; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
cloud_say() { echo "SAY $*" >> "$OUT"; }; cloud_err() { echo "ERR $*" >> "$OUT"; }
WEB=1; want() { [ "$1" = web ] && [ "$WEB" = 1 ]; }
BACKUP_ARCH_DIR=$T/backups; BACKUP_RT_STATUS=$T/lib/rt.status; BACKUP_RT_LOCK=$T/rt.lock; BACKUP_LP_FILE=$T/lib/lp.tsv
DB_ENGINE=mariadb; DB_NAME=gn_live; CONF=$CONF_DIR/setup.conf; mkdir -p "$BACKUP_ARCH_DIR"

# ---- MariaDB (echt, wenn vorhanden – sonst Attrappe)
REAL=0
if command -v mariadbd >/dev/null 2>&1 && command -v mariadb-install-db >/dev/null 2>&1; then
    mariadb-install-db --no-defaults --user="$(id -un)" --datadir="$T/db" --auth-root-authentication-method=socket >"$T/install.log" 2>&1
    mysql() { command mysql --socket="$T/m.sock" "$@"; }   # sonst gewinnt der Socket aus /etc/mysql/my.cnf
    mariadbd --no-defaults --user="$(id -un)" --datadir="$T/db" --socket="$T/m.sock" --skip-networking >"$T/mariadb.log" 2>&1 &
    MPID=$!
    for _ in $(seq 1 60); do mysql --protocol=socket -uroot -e 'SELECT 1' >/dev/null 2>&1 && { REAL=1; break; }; sleep 0.5; done
    t $REAL "eigener MariaDB-Server läuft"
fi
[ "$REAL" = 1 ] || mysql() { case "$*" in *@@datadir*) echo "$T" ;; *-e*LIKE*) echo gn_users ;; *-e*information_schema.tables*) echo 3 ;; *-e*'COUNT(*)'*) echo 2 ;; *) cat >/dev/null ;; esac; }

# ---- Teile bauen
mk_teile() {   # mk_teile ORDNER
    local a=$1; rm -rf "$a" "$T/src"; mkdir -p "$a/datenbank-sqlite/webseite/db" "$T/src/etc/ghostnode" "$T/src/data/keys" "$T/src/data/json"
    echo "DOMAIN='x.test'" > "$T/src/etc/ghostnode/setup.conf"; tar -czf "$a/einstellungen.tar.gz" -C "$T/src" etc
    printf '<?php exit; ?>\n{}' > "$T/src/data/keys/.vrc_key_0a1b.php"; local i; for i in 1 2 3; do echo "inhalt $i" > "$T/src/data/json/datei $i.json"; done
    tar -czf "$a/webseite-data.tar.gz" -C "$T/src" data
    php -r '$d=new PDO("sqlite:".$argv[1]); $d->exec("CREATE TABLE users (id INTEGER)");' -- "$a/datenbank-sqlite/webseite/db/site_ab.sqlite"
    printf 'CREATE TABLE `gn_users` (id INT) ENGINE=InnoDB;\nINSERT INTO `gn_users` VALUES (1),(2);\n/*!50003 CREATE*/ /*!50020 DEFINER=`plesk`@`%%`*/ /*!50003 VIEW v AS SELECT 1 */;\n-- Dump completed on 2026-01-01\n' | gzip > "$a/datenbank.sql.gz"
}
mk_archiv() { tar -cf "$1" -C "$T/teile" .; }
lauf() { : > "$OUT"; ARGS=(test "$@"); local rc=0; bk_test >>"$OUT" 2>&1 || rc=$?; echo "$rc"; }
status() { sed -n "s/^$1=//p" "$BACKUP_RT_STATUS"; }
keine_reste() { [ -z "$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -name '.arbeit.*')" ] && { [ "$REAL" = 0 ] || [ -z "$(mysql --protocol=socket -uroot -N -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'gn\\_rt\\_%' UNION ALL SELECT user FROM mysql.user WHERE user LIKE 'gn\\_rt\\_%'")" ]; }; }

mk_teile "$T/teile"; A=$BACKUP_ARCH_DIR/ghostnode-2026-12-01_0317.tar; mk_archiv "$A"
r=$(lauf); t $(( r == 0 )) "gutes Archiv → ok ($r: $(cat "$OUT"))"
grep -q 'Datenbank eingespielt' "$BACKUP_RT_STATUS"; t $(( $? == 0 )) "Datenbank in Wegwerf-Datenbank eingespielt: $(status msg)"
grep -q 'Stichprobe 4 Dateien' "$BACKUP_RT_STATUS" && grep -q 'SQLite-Dateien ok' "$BACKUP_RT_STATUS"; t $(( $? == 0 )) "Stichprobe und SQLite: $(status msg)"
keine_reste; t $(( $? == 0 )) "restlos aufgeräumt"
[ "$(stat -c %a "$BACKUP_RT_STATUS")" = 640 ] && [ "$(status file)" = "${A##*/}" ]; t $(( $? == 0 )) "Status 640 mit Dateiname"

r=$(lauf --teile="$T/teile" --name=ghostnode-x.tar --monatlich); t $(( r == 0 && $(grep -c . "$OUT") == 0 )) "monatlich: frischer Stand → nichts"
sed -i "s/^time=.*/time=$(( $(date +%s) - 40 * 86400 ))/" "$BACKUP_RT_STATUS"
r=$(lauf --teile="$T/teile" --name=ghostnode-x.tar --monatlich); t $(( r == 0 )) "monatlich nach 40 Tagen → läuft ($(cat "$OUT"))"
[ -f "$T/teile/datenbank.sql.gz" ]; t $(( $? == 0 )) "Teile des Backups bleiben unverändert"; keine_reste; t $(( $? == 0 )) "… ohne Reste"

B=$T/kaputt.tar
head -c 3000 "$A" > "$B"; r=$(lauf "$B"); t $(( r == 1 )) "abgeschnittenes Archiv → Fehler ($r)"
mk_teile "$T/teile"; printf 'CREATE TABLE a (id INT);\n' | gzip > "$T/teile/datenbank.sql.gz"; mk_archiv "$B"
r=$(lauf "$B"); t $(( r == 1 )) "abgebrochener Dump → Fehler"; grep -q 'Schlusszeile' "$BACKUP_RT_STATUS"; t $(( $? == 0 )) "… Grund genannt"
if [ "$REAL" = 1 ]; then
    mk_teile "$T/teile"; printf 'CREATE TABLE gn_users (id INT;\n-- Dump completed\n' | gzip > "$T/teile/datenbank.sql.gz"; mk_archiv "$B"
    r=$(lauf "$B"); t $(( r == 1 )) "fehlerhaftes SQL → Fehler"; keine_reste; t $(( $? == 0 )) "… Wegwerf-Datenbank trotzdem weg"
    mysql --protocol=socket -uroot -e 'CREATE DATABASE gn_live; CREATE TABLE gn_live.wichtig (id INT)'
    mk_teile "$T/teile"; printf 'DROP TABLE gn_live.wichtig;\n-- Dump completed\n' | gzip > "$T/teile/datenbank.sql.gz"; mk_archiv "$B"
    r=$(lauf "$B"); [ "$r" = 1 ] && mysql --protocol=socket -uroot -e 'SELECT * FROM gn_live.wichtig' >/dev/null 2>&1; t $(( $? == 0 )) "ein Dump kommt nie an die laufende Datenbank"
fi
mk_teile "$T/teile"; rm "$T/teile/webseite-data.tar.gz"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 1 )) "fehlendes Teil → Fehler"
mk_teile "$T/teile"; echo kaputt > "$T/teile/datenbank-sqlite/webseite/db/site_ab.sqlite"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 1 )) "kaputte SQLite-Datei → Fehler"
mk_teile "$T/teile"; ln -s /etc/passwd "$T/teile/boese"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 1 )) "Link im Archiv → abgelehnt"
mk_teile "$T/teile"; rm -rf "$T/teile/datenbank-sqlite"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 2 )) "SQLite-Kopie fehlt → Warnung"
vorher=$(cat "$BACKUP_RT_STATUS")
printf 'age-encryption.org/v1\n-> X25519 abc\n--- x\nDATEN' > "$BACKUP_ARCH_DIR/ghostnode-2026-12-09_0317.tar.age"
r=$(lauf); t $(( r == 2 )) "verschlüsseltes Archiv → verständlicher Hinweis"
grep -q 'private Schlüssel liegt nie auf dem Server' "$OUT" && [ "$(cat "$BACKUP_RT_STATUS")" = "$vorher" ]; t $(( $? == 0 )) "… Stand des letzten Tests bleibt"
keine_reste; t $(( $? == 0 )) "am Ende keine Reste"

# ---- Lösch-Protokoll: Frist und Abgleich
BACKUP_CONF=$CONF_DIR/backup.conf
t $(( $(bk_lp_tage) == 21 )) "Frist: 14 Tage + 7"
mkdir -p "$CONF_DIR/cloud.d"; printf "CLOUD_KEEP='60'\nCLOUD_LOCK_DAYS='90'\n" > "$CONF_DIR/cloud.d/eins.conf"
t $(( $(bk_lp_tage) == 97 )) "Frist folgt der längsten Cloud-Aufbewahrung"
WEB_DIR=$T/web; APP_USER=$(id -un); mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/loeschprotokoll.php"
runuser() { echo "$*" >> "$T/runuser"; cat; printf '5\t1700000000\t2023-01-01 00:00:00\n'; }
printf '4\t1700000000\t2023-01-01 00:00:00\n' > "$T/lp.in"; mkdir -p "$T/lib"; cp "$T/lp.in" "$BACKUP_LP_FILE"
bk_lp_abgleich; t $(( $? == 0 && $(wc -l < "$BACKUP_LP_FILE") == 2 )) "Kopie außerhalb der Webseite abgeglichen"
[ "$(stat -c %a "$BACKUP_LP_FILE")" = 600 ] && grep -q 'abgleich --tage=97' "$T/runuser"; t $(( $? == 0 )) "… nur root, als Web-Benutzer aufgerufen"
runuser() { return 1; }; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 2 )) "Fehler → Kopie bleibt"

echo "Rückspiel-Test: $PASS ok, $FAILN Fehler (MariaDB $([ $REAL = 1 ] && echo echt || echo Attrappe))"
[ "$FAILN" = 0 ]
