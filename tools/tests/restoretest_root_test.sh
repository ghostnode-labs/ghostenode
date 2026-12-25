#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016,SC1111,SC2319,SC1091   # Variablen liest der eval-geladene Block; „…“ ist Absicht
# Tests: Rückspiel-Test („ghostnode backup test“) und Lösch-Protokoll-Abgleich (Block gn-backupcfg) – nur mit Wegwerf-Ordnern und,
# wenn MariaDB installiert ist, einem eigenen Wegwerf-Server (eigener Socket, eigener Datenordner). Aufruf: bash tools/tests/restoretest_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); MPID=
chmod 755 "$T"   # der Dump-Client läuft als „nobody“ und muss den Socket erreichen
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
BACKUP_ARCH_DIR=$T/backups; BACKUP_RT_STATUS=$T/lib/rt.status; BACKUP_RT_HAND=$T/lib/rt-hand.status; BACKUP_RT_LOCK=$T/rt.lock; BACKUP_LP_FILE=$T/lib/lp.tsv
DB_ENGINE=mariadb; DB_NAME=gn_live; CONF=$CONF_DIR/setup.conf; mkdir -p "$BACKUP_ARCH_DIR"

# ---- MariaDB (echt, wenn vorhanden – sonst Attrappe)
REAL=0
if [ -z "${GN_TEST_OHNE_DB:-}" ] && command -v mariadbd >/dev/null 2>&1 && command -v mariadb-install-db >/dev/null 2>&1; then
    mariadb-install-db --no-defaults --user="$(id -un)" --datadir="$T/db" --auth-root-authentication-method=socket >"$T/install.log" 2>&1
    mysql() { command mysql --socket="$T/m.sock" "$@"; }   # sonst gewinnt der Socket aus /etc/mysql/my.cnf
    mariadbd --no-defaults --user="$(id -un)" --datadir="$T/db" --socket="$T/m.sock" --skip-networking --log-bin="$T/db/binlog" >"$T/mariadb.log" 2>&1 &
    MPID=$!
    BACKUP_RT_SOCKET=$T/m.sock
    for _ in $(seq 1 60); do mysql --protocol=socket -uroot -e 'SELECT 1' >/dev/null 2>&1 && { REAL=1; break; }; sleep 0.5; done
    t $REAL "eigener MariaDB-Server läuft"
fi
[ "$REAL" = 1 ] || mysql() { case "$*" in *@@datadir*) echo "$T" ;; *-e*LIKE*) echo gn_users ;; *-e*information_schema.tables*) echo 3 ;; *-e*'COUNT(*)'*) echo 2 ;; *) cat >/dev/null ;; esac; }
if [ "$REAL" = 0 ]; then   # der Dump-Client läuft als eigenes Programm (nobody): dieselbe Attrappe auch im PATH, sonst antwortet ein fremder mysql-Client
    mkdir -p "$T/bin"; printf '#!/bin/sh\ncat >/dev/null\n' > "$T/bin/mysql"; chmod 755 "$T/bin" "$T/bin/mysql"; PATH=$T/bin:$PATH
fi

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
status() { sed -n "s/^$1=//p" "${2:-$BACKUP_RT_HAND}"; }
sql() { mysql --protocol=socket -uroot -N "$@"; }
keine_reste() {
    [ -z "$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -name '.arbeit*')" ] || return 1
    [ "$REAL" = 0 ] || [ -z "$(sql -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'gn\\_rt\\_%' UNION ALL SELECT user FROM mysql.user WHERE user LIKE 'gn\\_rt\\_%'")" ]
}
alt() { sed -i "s/^time=.*/time=$(( $(date +%s) - $1 ))/" "$BACKUP_RT_STATUS"; }
monat() { lauf --teile="$T/teile" --name=ghostnode-x.tar --monatlich; }
dump() { printf 'CREATE TABLE `gn_users` (id INT) ENGINE=InnoDB;\nINSERT INTO `gn_users` VALUES (1);\n%s\n-- Dump completed on 2026-01-01\n' "$1" | gzip > "$T/teile/datenbank.sql.gz"; }

mk_teile "$T/teile"; A=$BACKUP_ARCH_DIR/ghostnode-2026-12-01_0317.tar; mk_archiv "$A"
r=$(lauf); t $(( r == 0 )) "gutes Archiv → ok ($r: $(cat "$OUT"))"
grep -q 'Datenbank eingespielt' "$BACKUP_RT_HAND"; t $(( $? == 0 )) "Datenbank in Wegwerf-Datenbank eingespielt: $(status msg)"
grep -q 'Stichprobe 4 Dateien' "$BACKUP_RT_HAND" && grep -q 'SQLite-Dateien ok' "$BACKUP_RT_HAND"; t $(( $? == 0 )) "Stichprobe und SQLite: $(status msg)"
keine_reste; t $(( $? == 0 )) "restlos aufgeräumt"
[ "$(stat -c %a "$BACKUP_RT_HAND")" = 640 ] && [ "$(status file)" = "${A##*/}" ]; t $(( $? == 0 )) "Status 640 mit Dateiname"
[ ! -e "$BACKUP_RT_STATUS" ]; t $(( $? == 0 )) "Hand-Test lässt den Monats-Status unberührt"

r=$(monat); t $(( r == 0 )) "Monatslauf läuft trotz frischem Hand-Test ($(cat "$OUT"))"; [ "$(status rc "$BACKUP_RT_STATUS")" = 0 ]; t $(( $? == 0 )) "… eigener Status"
r=$(monat); t $(( r == 0 && $(grep -c . "$OUT") == 0 )) "monatlich: frischer Stand → nichts"
alt $((2 * 86400)); r=$(monat); t $(( $(grep -c . "$OUT") == 0 )) "nach Erfolg nicht schon am nächsten Tag"
alt $((40 * 86400)); r=$(monat); t $(( r == 0 && $(grep -c . "$OUT") > 0 )) "monatlich nach 40 Tagen → läuft"
[ -f "$T/teile/datenbank.sql.gz" ]; t $(( $? == 0 )) "Teile des Backups bleiben unverändert"; keine_reste; t $(( $? == 0 )) "… ohne Reste"
sed -i 's/^rc=.*/rc=1/' "$BACKUP_RT_STATUS"; alt $((21 * 3600)); bk_rt_faellig; t $(( $? == 0 )) "nach Fehler am nächsten Tag erneut"
sed -i 's/^rc=.*/rc=2/; s/^state=.*/state=uebersprungen/' "$BACKUP_RT_STATUS"; bk_rt_faellig; t $(( $? == 0 )) "nach Überspringen am nächsten Tag erneut"
alt 3600; bk_rt_faellig; t $(( $? == 1 )) "… aber nicht sofort"

B=$T/kaputt.tar
head -c 3000 "$A" > "$B"; r=$(lauf "$B"); t $(( r == 1 )) "abgeschnittenes Archiv → Fehler ($r)"
mk_teile "$T/teile"; printf 'CREATE TABLE a (id INT);\n' | gzip > "$T/teile/datenbank.sql.gz"; mk_archiv "$B"
r=$(lauf "$B"); t $(( r == 1 )) "abgebrochener Dump → Fehler"; grep -q 'Schlusszeile' "$BACKUP_RT_HAND"; t $(( $? == 0 )) "… Grund genannt"

mk_teile "$T/teile"; mkdir -p "$T/leer"; tar -czf "$T/teile/dienst.tar.gz" -T /dev/null; mk_archiv "$B"
r=$(lauf "$B"); t $(( r == 0 )) "leeres Dienst-Archiv ist nicht „beschädigt“ ($(cat "$OUT"))"
r=$(lauf --teile="$T/teile"); t $(( r == 0 )) "… auch beim Monatslauf"
echo kaputt > "$T/teile/dienst.tar.gz"; mk_archiv "$B"
r=$(lauf "$B"); t $(( r == 1 )) "kaputtes Dienst-Archiv → Fehler ($(status msg))"
r=$(lauf --teile="$T/teile"); t $(( r == 1 )) "… auch in den Teilen"
mk_teile "$T/teile"; n="$T/src/data/json/a
-rw-r--r-- 0/0 5 2026-01-01 00:00 data"; mkdir -p "$n"; echo z > "$n/x.sqlite"; tar -czf "$T/teile/webseite-data.tar.gz" -C "$T/src" data
r=$(lauf --teile="$T/teile"); t $(( r == 0 )) "Dateiname mit Zeilenumbruch täuscht keine Einträge vor ($(cat "$OUT"))"

# Reste eines hart beendeten Laufs
mkdir -p "$BACKUP_ARCH_DIR/.arbeit-probe.alt"; mkdir -p "$BACKUP_ARCH_DIR/.arbeit.backup"
[ "$REAL" = 0 ] || sql -e 'CREATE DATABASE gn_rt_0123456789; CREATE USER gn_rt_0123456789@localhost; CREATE DATABASE gn_rt_bleibt'
mk_teile "$T/teile"; r=$(lauf --teile="$T/teile")
[ -d "$BACKUP_ARCH_DIR/.arbeit.backup" ] && [ ! -d "$BACKUP_ARCH_DIR/.arbeit-probe.alt" ]; t $(( $? == 0 )) "Reste entfernt, Arbeitsordner des Backups bleibt"
rmdir "$BACKUP_ARCH_DIR/.arbeit.backup"
if [ "$REAL" = 1 ]; then
    [ -n "$(sql -e "SHOW DATABASES LIKE 'gn\\_rt\\_bleibt'")" ]; t $(( $? == 0 )) "fremde Datenbank mit anderem Namensmuster bleibt"
    sql -e 'DROP DATABASE gn_rt_bleibt'; keine_reste; t $(( $? == 0 )) "Wegwerf-Datenbank und -Benutzer des alten Laufs entfernt"

    sql -e 'CREATE DATABASE gn_live; CREATE TABLE gn_live.wichtig (id INT)'
    live() { sql -e 'SELECT COUNT(*) FROM gn_live.wichtig' 2>/dev/null; }
    for boese in "\\! id > $T/eingedrungen" "system id > $T/eingedrungen" "\\! mysql --socket=$T/m.sock -uroot -e 'DROP TABLE gn_live.wichtig'" \
                 "CREATE TABLE f (a TEXT); LOAD DATA LOCAL INFILE '/etc/hostname' INTO TABLE f;" "DROP TABLE gn_live.wichtig;" "CREATE DATABASE IF NOT EXISTS gn_live; USE gn_live; DROP TABLE wichtig;"; do
        mk_teile "$T/teile"; dump "$boese"; r=$(lauf --teile="$T/teile")
        [ "$r" = 1 ] && [ ! -e "$T/eingedrungen" ] && [ "$(live)" = 0 ]; t $(( $? == 0 )) "Dump-Zeile wird nicht ausgeführt: ${boese:0:40} (rc $r)"
    done
    keine_reste; t $(( $? == 0 )) "… Wegwerf-Datenbank jedes Mal weg"

    mk_teile "$T/teile"; dump 'DELIMITER ;;
CREATE TRIGGER tr BEFORE INSERT ON gn_users FOR EACH ROW SET NEW.id=1;;
DELIMITER ;'
    r=$(lauf --teile="$T/teile"); [ "$r" = 2 ] && grep -q 'nicht vollständig prüfbar' "$BACKUP_RT_HAND"; t $(( $? == 0 )) "Trigger bei Binärprotokoll: nicht prüfbar statt Fehler ($r: $(status msg))"

    # alter Client ohne Sandbox: Datenbankteil wird übersprungen
    eval "orig_$(declare -f bk_rt_client_ok)"; bk_rt_client_ok() { return 1; }
    mk_teile "$T/teile"; r=$(lauf --teile="$T/teile"); [ "$r" = 2 ] && grep -q 'Sandbox-Modus' "$BACKUP_RT_HAND"; t $(( $? == 0 )) "ohne Sandbox-Client: übersprungen mit Warnung"
    eval "$(declare -f orig_bk_rt_client_ok | sed 's/^orig_//')"

    # Abbruch mitten im Einspielen
    mk_teile "$T/teile"; dump 'SELECT SLEEP(4);'
    for sig in TERM HUP KILL; do
        ( ARGS=(test --teile="$T/teile"); bk_test ) >"$T/sig.out" 2>&1 & p=$!; sleep 2
        kinder=$(pgrep -P "$p" || true); kill -"$sig" $p $kinder 2>/dev/null; wait "$p" 2>/dev/null; sleep 6
        if [ "$sig" = KILL ]; then [ "$(status state)" = laeuft ]; t $(( $? == 0 )) "SIGKILL: Status bleibt „läuft“"
        else keine_reste && [ "$(status state)" = abgebrochen ]; t $(( $? == 0 )) "SIG$sig: aufgeräumt, Status „abgebrochen“ ($(status msg))"; fi
    done
    mk_teile "$T/teile"; r=$(lauf --teile="$T/teile"); [ "$r" = 0 ] && keine_reste; t $(( $? == 0 )) "der nächste Lauf räumt die Reste weg ($r: $(cat "$OUT"))"
fi
mk_teile "$T/teile"; rm "$T/teile/webseite-data.tar.gz"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 1 )) "fehlendes Teil → Fehler"
mk_teile "$T/teile"; echo kaputt > "$T/teile/datenbank-sqlite/webseite/db/site_ab.sqlite"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 1 )) "kaputte SQLite-Datei → Fehler"
mk_teile "$T/teile"; ln -s /etc/passwd "$T/teile/boese"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 1 )) "Link im Archiv → abgelehnt"
mk_teile "$T/teile"; rm -rf "$T/teile/datenbank-sqlite"; mk_archiv "$B"; r=$(lauf "$B"); t $(( r == 2 )) "SQLite-Kopie fehlt → Warnung"
vorher=$(cat "$BACKUP_RT_HAND")
printf 'age-encryption.org/v1\n-> X25519 abc\n--- x\nDATEN' > "$BACKUP_ARCH_DIR/ghostnode-2026-12-09_0317.tar.age"
r=$(lauf); t $(( r == 2 )) "verschlüsseltes Archiv → verständlicher Hinweis"
grep -q 'private Schlüssel liegt nie auf dem Server' "$OUT" && [ "$(cat "$BACKUP_RT_HAND")" = "$vorher" ]; t $(( $? == 0 )) "… Stand des letzten Tests bleibt"
keine_reste; t $(( $? == 0 )) "am Ende keine Reste"

# ---- Lösch-Protokoll: Frist und Abgleich
BACKUP_CONF=$CONF_DIR/backup.conf
t $(( $(bk_lp_tage) == 14 )) "Server-Aufbewahrung 14 Tage"
mkdir -p "$CONF_DIR/cloud.d"; printf "CLOUD_KEEP='60'\nCLOUD_LOCK_DAYS='90'\n" > "$CONF_DIR/cloud.d/eins.conf"
t $(( $(bk_lp_tage) == 90 )) "längste Cloud-Aufbewahrung zählt"
WEB_DIR=$T/web; APP_USER=$(id -un); mkdir -p "$WEB_DIR/tools" "$T/lib"; : > "$WEB_DIR/tools/loeschprotokoll.php"
jetzt=$(date +%s)
printf '5\t%s\t2023-01-01 00:00:00\n6\t%s\t2023-02-01 00:00:00\n' "$jetzt" "$jetzt" > "$T/lp.in"
kopie() { cp "$T/lp.in" "$BACKUP_LP_FILE"; }
runuser() { echo "$*" >> "$T/runuser"; cat; printf '7\t%s\t2023-01-01 00:00:00\n' "$jetzt"; }
kopie; bk_lp_abgleich; t $(( $? == 0 && $(wc -l < "$BACKUP_LP_FILE") == 3 )) "Kopie außerhalb der Webseite abgeglichen"
[ "$(stat -c %a "$BACKUP_LP_FILE")" = 600 ] && grep -q 'abgleich --tage=90' "$T/runuser"; t $(( $? == 0 )) "… nur root, als Web-Benutzer aufgerufen"
runuser() { return 1; }; kopie; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 2 )) "Fehler ohne Ausgabe → Kopie bleibt"
runuser() { cat >/dev/null; }; kopie; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 2 )) "leere Ausgabe mit Code 0 → Kopie bleibt"
runuser() { head -n 1; }; kopie; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 2 )) "ein Eintrag fehlt → Kopie bleibt"
runuser() { head -n 1; printf '7\t%s\t2023-01-01 00:00:00\nkaputt\n' "$jetzt"; }; kopie; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 3 && $(grep -c '^[567]' "$BACKUP_LP_FILE") == 3 )) "ein alter fehlt, ein neuer kommt → beide in der Kopie, Unsinn nicht"
printf '8\t%s\t2020-01-01 00:00:00\n' $((jetzt - 95 * 86400)) > "$BACKUP_LP_FILE"; runuser() { return 1; }; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 1 )) "Webseite antwortet nicht → auch Älteres bleibt"
runuser() { cat; return 1; }; kopie; bk_lp_abgleich; t $(( $? == 1 && $(wc -l < "$BACKUP_LP_FILE") == 2 )) "Schreibfehler mit vollständiger Ausgabe → gemeldet, nichts verloren"
printf '8\t%s\t2020-01-01 00:00:00\n' $((jetzt - 200 * 86400)) > "$BACKUP_LP_FILE"; runuser() { cat >/dev/null; }; bk_lp_abgleich; t $(( $? == 0 && $(wc -l < "$BACKUP_LP_FILE") == 0 )) "Abgelaufenes darf verschwinden"

echo "Rückspiel-Test: $PASS ok, $FAILN Fehler (MariaDB $([ $REAL = 1 ] && echo echt || echo Attrappe))"
[ "$FAILN" = 0 ]
