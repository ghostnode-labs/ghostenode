#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2317,SC1111
# SPDX-License-Identifier: AGPL-3.0-only
# Meldeprotokoll im Darkroom (Block „gn-darkroom“, dr_strip_trigger) gegen eine ECHTE MariaDB: eigene Wegwerf-Instanz (eigener Datenordner,
# nur Socket), wird am Ende beendet. Ohne MariaDB-Server wird übersprungen. Aufruf: bash tools/tests/strip_trigger_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
if ! command -v mariadbd >/dev/null || ! command -v mariadb-install-db >/dev/null; then echo "strip_trigger_root_test: übersprungen (kein MariaDB-Server)"; exit 0; fi
T=$(mktemp -d); SOCK=$T/s.sock; DBPID=
aufraeumen() { [ -z "$DBPID" ] || { kill "$DBPID" 2>/dev/null; wait "$DBPID" 2>/dev/null; }; rm -rf "$T"; }
trap aufraeumen EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
OUT=$T/out.log; : > "$OUT"; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
eval "$(root_func dr_strip_trigger_sql)"; eval "$(root_func dr_strip_trigger)"; dr_installed() { return 0; }
mariadb-install-db --no-defaults --user="$(id -un)" --datadir="$T/data" --auth-root-authentication-method=normal >"$T/install.log" 2>&1 || { cat "$T/install.log" | tail -5; echo "strip_trigger_root_test: Datenbank ließ sich nicht anlegen"; exit 1; }
mariadbd --no-defaults --user="$(id -un)" --datadir="$T/data" --socket="$SOCK" --pid-file="$T/p" --skip-networking --log-bin="$T/bin" >"$T/server.log" 2>&1 & DBPID=$!
M() { command mariadb --no-defaults --socket="$SOCK" -uroot "$@"; }
for _ in $(seq 1 60); do M -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
MYSQL_USER=root
mysql() { local a=(); for x in "$@"; do case "$x" in --protocol=*|-uroot) ;; *) a+=("$x") ;; esac; done; command mariadb --no-defaults --socket="$SOCK" -u"$MYSQL_USER" "${a[@]}"; }
M <<'SQL'
CREATE DATABASE darkroom; USE darkroom;
CREATE TABLE statuses (id BIGINT UNSIGNED PRIMARY KEY, profile_id BIGINT UNSIGNED NOT NULL, deleted_at DATETIME NULL);
CREATE TABLE reports (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED, object_id BIGINT UNSIGNED, object_type VARCHAR(255), type VARCHAR(255), admin_seen DATETIME NULL);
INSERT INTO statuses VALUES (50, 7, NULL), (51, 8, NULL);
CREATE USER 'klein'@'localhost'; GRANT SELECT, INSERT, CREATE ON darkroom.* TO 'klein'@'localhost';
SQL
PXF_DB_NAME=darkroom

# ---- ohne Rechte: saubere Meldung, Betrieb geht weiter, Melden funktioniert
MYSQL_USER=klein; dr_strip_trigger; rc=$?; MYSQL_USER=root
[ "$rc" = 0 ] && grep -q '^WARN GhostStrip: Meldeprotokoll nicht angelegt – der Betrieb läuft weiter' "$OUT"; t $(( $? == 0 )) "fehlende Trigger-Rechte: Meldung mit Grund, Rückgabe 0"
M darkroom -e "INSERT INTO reports (user_id, object_id, object_type, type) VALUES (1, 50, 'App\\\\Status', 'underage'); DELETE FROM reports"; t $(( $? == 0 )) "… Melden geht weiterhin"

# ---- anlegen, zweimal (idempotent)
: > "$OUT"; dr_strip_trigger; dr_strip_trigger
[ "$(grep -c '^OK GhostStrip: Meldeprotokoll in der Datenbank aktiv' "$OUT")" = 2 ] && ! grep -q WARN "$OUT"; t $(( $? == 0 )) "install/update legt das Meldeprotokoll an (auch mit Binärprotokoll), wiederholt ohne Fehler"
M darkroom <<'SQL'
INSERT INTO reports (id, user_id, object_id, object_type, type) VALUES (10, 1, 50, 'App\\Status', 'underage'), (11, 1, 51, 'App\\Models\\Status', 'violence'),
    (12, 1, 50, 'App\\Profile', 'underage'), (13, 1, 50, 'App\\Status', 'spam'), (14, 1, 999, 'App\\Status', 'underage');
SQL
t $(( $? == 0 )) "Meldungen lassen sich einfügen"
[ "$(M -N darkroom -e 'SELECT GROUP_CONCAT(rid, ":", sid, ":", profile_id, ":", type ORDER BY rid) FROM gn_report_log')" = "10:50:7:underage,11:51:8:violence" ]; t $(( $? == 0 )) "festgehalten: Nummer, Beitrag, Konto, Art (nur Beiträge, nur die vier Arten)"
[ "$(M -N darkroom -e "SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = 'darkroom' AND table_name = 'gn_report_log'")" = "rid,sid,profile_id,type,created_at" ]; t $(( $? == 0 )) "keine Inhalte im Protokoll"
M darkroom -e 'DELETE FROM reports; DELETE FROM statuses'
[ "$(M -N darkroom -e 'SELECT COUNT(*) FROM gn_report_log')" = 2 ]; t $(( $? == 0 )) "Selbstlöschung von Beitrag und Meldung lässt das Protokoll stehen"
# ---- nach einem Pixelfed-Update neu aufgebaute Tabelle: wird wieder angelegt
M darkroom -e 'DROP TRIGGER gn_report_log_ai'; : > "$OUT"; dr_strip_trigger; grep -q '^OK' "$OUT" && [ "$(M -N -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = 'darkroom'")" = 1 ]; t $(( $? == 0 )) "verlorener Trigger wird beim nächsten Update wieder angelegt"
declare -f >/dev/null; grep -q 'pxf_install() { dr__pxf_install "$@"; local rc=$?; dr_strip_trigger; return "$rc"; }' <<<"$(root_block darkroom)"; t $(( $? == 0 )) "Darkroom install/update ruft die Prüfung auf"

echo "strip_trigger_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
