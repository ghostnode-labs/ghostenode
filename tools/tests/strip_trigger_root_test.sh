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
for f in dr_strip_trigger_sql dr_strip_db dr_strip_trigger_da dr_strip_trigger_mangel dr_strip_trigger; do
    [ "$f" != dr_strip_db ] || continue; eval "$(root_func "$f")"; done
eval "$(root_src | grep '^dr_strip_db() ')"; eval "$(root_src | grep '^dr_strip_trigger_da() ')"
dr_installed() { return 0; }
PXF_HOME=$T/home; mkdir -p "$PXF_HOME"; ANSICHT=1
dr_strip_subs() { printf '%s' "$ANSICHT" > "$PXF_HOME/strip-ansicht"; }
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

n() { M -N "$@"; }
trigger() { n -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = 'darkroom'"; }
melde() { M darkroom -e "INSERT INTO reports (user_id, object_id, object_type) VALUES (1, 50, 'App\\\\Status')" 2>>"$T/melde.log"; }   # ohne „type“: auch nach Umbenennen gültig
# ---- ohne Rechte: saubere Meldung, nichts „aktiv“, Melden geht weiter
: > "$OUT"; MYSQL_USER=klein; dr_strip_trigger; rc=$?; MYSQL_USER=root
[ "$rc" = 0 ] && grep -q '^WARN GhostStrip: Meldeprotokoll nicht aktiv – der Betrieb läuft weiter' "$OUT" && ! grep -q '^OK' "$OUT" && [ "$(trigger)" = 0 ]; t $(( $? == 0 )) "fehlende Trigger-Rechte: Meldung mit Grund, Rückgabe 0"
melde; t $(( $? == 0 )) "… Melden geht weiterhin"

# ---- anlegen, zweimal (idempotent)
: > "$OUT"; dr_strip_trigger; dr_strip_trigger
[ "$(grep -c '^OK GhostStrip: Meldeprotokoll in der Datenbank aktiv' "$OUT")" = 2 ] && ! grep -q WARN "$OUT"; t $(( $? == 0 )) "install/update legt das Meldeprotokoll an (auch mit Binärprotokoll), wiederholt ohne Fehler"
: > "$OUT"; dr_strip_trigger auto; [ ! -s "$OUT" ] && [ "$(trigger)" = 1 ]; t $(( $? == 0 )) "Prüfung im Export-Lauf: still, solange alles stimmt"
M darkroom -e 'DELETE FROM reports'
M darkroom <<'SQL'
INSERT INTO reports (id, user_id, object_id, object_type, type) VALUES (10, 1, 50, 'App\\Status', 'underage'), (11, 1, 51, 'App\\Models\\Status', 'violence'),
    (12, 1, 50, 'App\\Profile', 'underage'), (13, 1, 50, 'App\\Status', 'spam'), (14, 1, 999, 'App\\Status', 'underage');
SQL
t $(( $? == 0 )) "Meldungen lassen sich einfügen"
[ "$(n darkroom -e 'SELECT GROUP_CONCAT(rid, ":", sid, ":", profile_id, ":", type ORDER BY rid) FROM gn_report_log')" = "10:50:7:underage,11:51:8:violence" ]; t $(( $? == 0 )) "festgehalten: Nummer, Beitrag, Konto, Art (nur Beiträge, nur die vier Arten)"
[ "$(n -e "SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = 'darkroom' AND table_name = 'gn_report_log'")" = "rid,sid,profile_id,type,created_at" ]; t $(( $? == 0 )) "keine Inhalte im Protokoll"
M darkroom -e 'DELETE FROM reports WHERE id < 20; DELETE FROM statuses WHERE id = 51'
[ "$(n darkroom -e 'SELECT COUNT(*) FROM gn_report_log')" = 2 ]; t $(( $? == 0 )) "Selbstlöschung von Beitrag und Meldung lässt das Protokoll stehen"

# ---- ein kaputter Trigger darf das Melden nie blockieren (T1), und die Prüfung entfernt ihn
kaputt() {   # kaputt NAME KAPUTTMACHEN HEILEN ERWARTET(Trigger nach der Prüfung) TEXT
    dr_strip_trigger >/dev/null 2>&1; M darkroom -e "$2"; melde; t $(( $? == 0 )) "$1: Melden geht trotz Trigger (Handler)"
    : > "$OUT"; dr_strip_trigger auto
    [ "$(trigger)" = "$4" ] && ! grep -q 'aktiv$\|in der Datenbank aktiv' "$OUT" && grep -q "$5" "$OUT"; t $(( $? == 0 )) "$1: Prüfung entfernt den Trigger, meldet den Grund, nie „aktiv“ ($(cat "$OUT" | cut -c1-200))"
    M darkroom -e "$3"; melde; t $(( $? == 0 )) "$1: Melden geht auch danach"
}
kaputt "statuses.profile_id umbenannt" 'ALTER TABLE statuses RENAME COLUMN profile_id TO pid' 'ALTER TABLE statuses RENAME COLUMN pid TO profile_id' 0 'statuses.profile_id'
kaputt "reports.type umbenannt" 'ALTER TABLE reports RENAME COLUMN type TO kind' 'ALTER TABLE reports RENAME COLUMN kind TO type' 0 'reports.type'
dr_strip_trigger >/dev/null; M darkroom -e 'DROP TABLE gn_report_log'; melde; t $(( $? == 0 )) "Protokoll-Tabelle fehlt: Melden geht trotzdem"
: > "$OUT"; dr_strip_trigger auto; [ "$(trigger)" = 1 ] && [ "$(n -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'darkroom' AND table_name = 'gn_report_log'")" = 1 ]; t $(( $? == 0 )) "… und die Prüfung legt sie wieder an"
dr_strip_trigger >/dev/null; M darkroom -e 'ALTER TABLE gn_report_log DROP COLUMN sid'; melde; t $(( $? == 0 )) "Protokoll-Tabelle unvollständig: Melden geht trotzdem"
: > "$OUT"; dr_strip_trigger auto; [ "$(trigger)" = 0 ] && grep -q 'unvollständig' "$OUT"; t $(( $? == 0 )) "… Trigger entfernt, gemeldet"; M darkroom -e 'DROP TABLE gn_report_log'
# fehlendes Konto des Besitzers: dagegen hilft kein Handler – die Prüfung entfernt den Trigger
M -e "CREATE USER 'weg'@'localhost'; GRANT ALL ON darkroom.* TO 'weg'@'localhost'"
DR_STRIP_DEFINER=weg@localhost; dr_strip_trigger >/dev/null; melde; t $(( $? == 0 )) "Trigger mit eigenem Konto läuft"
M -e "DROP USER 'weg'@'localhost'"; melde; t $(( $? != 0 )) "(Gegenbeispiel: fehlt das Konto, scheitert das Melden trotz Handler)"
: > "$OUT"; dr_strip_trigger auto; [ "$(trigger)" = 0 ] && grep -q 'Konto weg@localhost fehlt' "$OUT" && melde; t $(( $? == 0 )) "Konto fehlt: Prüfung entfernt den Trigger, Melden geht wieder"
unset DR_STRIP_DEFINER; dr_strip_trigger >/dev/null
[ "$(n -e "SELECT DEFINER FROM information_schema.triggers WHERE trigger_schema = 'darkroom'")" = 'root@localhost' ]; t $(( $? == 0 )) "angelegt wird er auf root@localhost"
# ---- nur bei eingeschalteter Ansicht
ANSICHT=0; : > "$OUT"; dr_strip_trigger; [ "$(trigger)" = 0 ] && grep -q 'entfernt (interne Ansicht ist aus)' "$OUT"; t $(( $? == 0 )) "Ansicht aus: Trigger wird entfernt"
: > "$OUT"; dr_strip_trigger; [ "$(trigger)" = 0 ] && [ ! -s "$OUT" ]; t $(( $? == 0 )) "Ansicht aus: keiner wird angelegt"
ANSICHT=1
# ---- nach einem Pixelfed-Update neu aufgebaute Tabelle: wird wieder angelegt
dr_strip_trigger >/dev/null; M darkroom -e 'DROP TRIGGER gn_report_log_ai'; : > "$OUT"; dr_strip_trigger auto; grep -q '^OK' "$OUT" && [ "$(trigger)" = 1 ]; t $(( $? == 0 )) "verlorener Trigger wird wieder angelegt"
grep -q 'pxf_install() { dr__pxf_install "$@"; local rc=$?; dr_strip_trigger; return "$rc"; }' <<<"$(root_block darkroom)"; t $(( $? == 0 )) "Darkroom install/update ruft die Prüfung auf"

echo "strip_trigger_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
