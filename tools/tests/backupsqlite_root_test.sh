#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2016   # Einfachanführungen mit „$“ sind Absicht (Text für erzeugte Dateien)
# SQLite-Kopie im Server-Backup (Besitzerin 2026-12-08, ersetzt den Spiegel in die alte MySQL, die es nicht mehr gibt):
#   ghostnode-backup ruft als Web-Benutzer „php tools/db.php export-sqlite NEU“ auf und legt das Ergebnis unter datenbank-sqlite/webseite
#   ins (verschlüsselte) Archiv; Fehler → Archiv trotzdem, Rückgabe 3 (= nur die SQLite-Kopie fehlt), Cloud-Kopie läuft.
#   Kein Spiegel mehr (kein mysql/old-db.cnf), Installer fragt OLD_DB_MIRROR nicht mehr, alte Einstellung → einmal Hinweis, Aufrufer-Meldungen.
# Alles in einem Wegwerf-Ordner mit Attrappen (runuser, php, chown, mysqldump, mysql) – nie gegen echte Dienste oder Datenbanken.
# Aufruf: bash tools/tests/backupsqlite_root_test.sh < /dev/null   (läuft am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"
LX=$ROOT_SERVER_DIR/libexec
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

# ---- Attrappen: protokollieren jeden Aufruf in $T/calls.log
STUB=$T/stub; mkdir -p "$STUB"
cat > "$STUB/runuser" <<EOF
#!/bin/bash
echo "runuser \$*" >> "$T/calls.log"
[ "\$1" = -u ] || exit 9
shift 2; [ "\${1:-}" = -- ] && shift
exec "\$@"
EOF
cat > "$STUB/php" <<EOF
#!/bin/bash
echo "php \$*" >> "$T/calls.log"
[ "\${2:-}" = export-sqlite ] || exit 8
case "\${MOCK_PHP:-ok}" in
    ok)    mkdir -p "\$3/db" && echo "SQLite-Daten" > "\$3/db/site_0123456789abcdef01234567.sqlite" && echo "LIES" > "\$3/LIESMICH.txt" \\
               && echo "Fertig: 7 SQLite-Dateien, 40 Tabellen, 123 Zeilen, 2 Dokumente (Quelle mysql) → \$3" ;;
    fail)  echo "Fehler: site/users: 2 Zeilen in der Kopie, Quelle hat 3" >&2; exit 1 ;;
    leer)  echo "Fertig ohne Ordner" ;;   # meldet Erfolg, legt aber nichts an → darf nicht als ok gelten
esac
EOF
printf '#!/bin/sh\necho "chown $*" >> "%s/calls.log"\nexit 0\n' "$T" > "$STUB/chown"
printf '#!/bin/sh\necho "mysqldump $*" >> "%s/calls.log"\necho "-- Dump"\n' "$T" > "$STUB/mysqldump"
printf '#!/bin/sh\necho "mysql $*" >> "%s/calls.log"\ncat >/dev/null\nexit 0\n' "$T" > "$STUB/mysql"
chmod 0755 "$STUB"/*
CLOUD_UPLOADER=$T/up-mock; printf '#!/bin/sh\necho "$@" > "%s/up.args"\n' "$T" > "$CLOUD_UPLOADER"; chmod 0700 "$CLOUD_UPLOADER"
eval "$(root_func cloud_backup_hook)"; HOOK=$(cloud_backup_hook)

mkbackup() {   # mkbackup R WANT_WEB DB_ENGINE → $R/backup.sh (Platzhalter wie gn_libexec_install, feste Systempfade in den Wegwerf-Ordner)
    local R=$1 tpl pair
    tpl=$(cat "$LX/ghostnode-backup.sh"; printf x); tpl=${tpl%x}
    for pair in "CONF_DIR=$R/etc/ghostnode" "WEB_DIR=$R/www site" "DB_ENGINE=$3" "DB_NAME=gn" "APP_USER=gnweb" \
                "BACKUP_RECIPIENTS=$R/etc/ghostnode/backup-recipients.txt" "BACKUP_CONF=$R/etc/ghostnode/backup.conf" "WANT_WEB=$2" "CLOUD_BACKUP_HOOK=$HOOK"; do
        tpl=${tpl//"@${pair%%=*}@"/"${pair#*=}"}
    done
    tpl=${tpl//"D=/var/backups/ghostnode"/"D=$R/bk"}; tpl=${tpl//"-C / etc/ghostnode"/"-C $R etc/ghostnode"}
    tpl=${tpl//"/var/lib/mumble-server"/"$R/fehlt-mumble"}; tpl=${tpl//"/opt/ghostnode/discord-bot/data"/"$R/fehlt-bot"}
    printf '%s' "$tpl" > "$R/backup.sh"; chmod 0700 "$R/backup.sh"
}
newroot() {   # Wegwerf-„Server“ mit Webseite (tools/db.php kennt export-sqlite), Einstellungen, Backup-Ordner
    local R; R=$(mktemp -d "$T/r.XXXX")
    mkdir -p "$R/etc/ghostnode/backup.d" "$R/www site/data" "$R/www site/tools" "$R/bk" "$R/tmp"; chmod 0750 "$R/etc/ghostnode" "$R/etc/ghostnode/backup.d"
    printf "<?php\n        case 'export-sqlite':\n" > "$R/www site/tools/db.php"; echo x > "$R/www site/data/x"
    mkdir -p "$R/www site/data/cache/movie"; echo c > "$R/www site/data/cache/movie/bild"
    echo "$R"
}
runbk() {   # runbk R [MOCK_PHP] → Rückgabe; Ausgabe in $R/out, Aufrufe in $T/calls.log
    rm -f "$T/up.args"; : > "$T/calls.log"
    ( cd "$1" && env -i PATH="$STUB:$PATH" TMPDIR="$1/tmp" MOCK_PHP="${2:-ok}" bash "$1/backup.sh" ) > "$1/out" 2>&1; echo $?
}
arch() { ls "$1"/bk/ghostnode-*.tar 2>/dev/null | head -n 1; }

# ======================================================================== Quelltext: Spiegel weg, Export da
B=$LX/ghostnode-backup.sh
! grep -qE 'old-db\.cnf|OLD_DB_|mysql --defaults-extra-file|Spiegel in alte MySQL' "$B"; t $(( $? == 0 )) "ghostnode-backup: kein Spiegel in die alte MySQL mehr (kein old-db.cnf, keine OLD_DB_*-Platzhalter)"
grep -q 'runuser -u "@APP_USER@" -- php "@WEB_DIR@/tools/db.php" export-sqlite' "$B"; t $(( $? == 0 )) "ghostnode-backup: Export als Web-Benutzer über tools/db.php export-sqlite"
grep -q '^# 3 = Backup gespeichert, nur die SQLite-Kopie der Webseiten-Datenbank fehlt' "$B"; t $(( $? == 0 )) "ghostnode-backup: Bedeutung von Rückgabe 3 beschrieben"
RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module + libexec) als Datei – grep -q darauf ohne SIGPIPE
grep -q -- 'gn_libexec_install ghostnode-backup.sh .*' "$RSRC" && grep -qE -- '^        APP_USER="\$APP_USER" BACKUP_RECIPIENTS=' "$RSRC" && ! grep -qE -- 'OLD_DB_MIRROR="\$\{OLD_DB_MIRROR' "$RSRC"; t $(( $? == 0 )) "setup_cron: übergibt APP_USER, keine OLD_DB_*-Werte mehr"

# ======================================================================== 1) Export ok → im Archiv, Code 0
R=$(newroot); mkbackup "$R" 1 sqlite
rc=$(runbk "$R"); A=$(arch "$R")
t $(( rc == 0 )) "Export ok: Code 0 (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
[ -n "$A" ] && tar -tf "$A" | grep -qx './datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite' && tar -tf "$A" | grep -qx './datenbank-sqlite/webseite/LIESMICH.txt'
t $(( $? == 0 )) "Export ok: datenbank-sqlite/webseite/ im Archiv"
[ -n "$A" ] && tar -xOf "$A" ./datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite | grep -qx 'SQLite-Daten'; t $(( $? == 0 )) "Export ok: Inhalt unverändert im Archiv"
[ -n "$A" ] && tar -tf "$A" | grep -qx './webseite-data.tar.gz' && tar -tf "$A" | grep -qx './einstellungen.tar.gz'; t $(( $? == 0 )) "Export ok: übrige Teile wie bisher"
[ -n "$A" ] && ! tar -tf "$A" | grep -q 'sqlite.log'; t $(( $? == 0 )) "Export ok: kein Protokoll der Kopie im Archiv"
[ -n "$A" ] && tar -xOf "$A" ./webseite-data.tar.gz | tar -tzf - | grep -qx 'data/x' && ! tar -xOf "$A" ./webseite-data.tar.gz | tar -tzf - | grep -q '^data/cache'; t $(( $? == 0 )) "Export ok: data/cache (nur Zwischenspeicher) nicht in webseite-data, data/ sonst schon"
[ -n "$A" ] && ! tar -tf "$A" | grep -q 'tar.err'; t $(( $? == 0 )) "Export ok: kein tar-Fehlerprotokoll im Archiv"
grep -q '^SQLite-Kopie der Webseite: ok (Fertig: 7 SQLite-Dateien' "$R/out"; t $(( $? == 0 )) "Export ok: gemeldet mit Zusammenfassung"
[ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 0" ]; t $(( $? == 0 )) "Export ok: Cloud-Kopie mit Code 0"
grep -qx "runuser -u gnweb -- php $R/www site/tools/db.php export-sqlite $R/tmp/tmp\.[A-Za-z0-9]*/webseite" "$T/calls.log"
t $(( $? == 0 )) "Export: als Web-Benutzer (runuser -u gnweb), genau tools/db.php export-sqlite NEUER-ORDNER $(grep runuser "$T/calls.log" | head -c 300)"
grep -qx "chown gnweb $R/tmp/tmp\.[A-Za-z0-9]*" "$T/calls.log"; t $(( $? == 0 )) "Export: nur der eigene Arbeitsordner gehört dem Web-Benutzer"
! grep -iE 'pass|secret|--pass|-p[^h]' "$T/calls.log" | grep -q .; t $(( $? == 0 )) "Export: kein Passwort auf der Kommandozeile"
[ -z "$(ls -A "$R/tmp")" ]; t $(( $? == 0 )) "Export: Arbeitsordner aufgeräumt ($(ls -A "$R/tmp" | tr '\n' ' '))"
! grep -q '^mysql ' "$T/calls.log"; t $(( $? == 0 )) "kein mysql-Aufruf (Spiegel weg)"

# ======================================================================== 2) MariaDB: Dump bleibt, Export kommt dazu
R=$(newroot); mkbackup "$R" 1 mariadb
mk_old() { printf '[client]\nhost=alt.example\n' > "$1/etc/ghostnode/old-db.cnf"; chmod 0600 "$1/etc/ghostnode/old-db.cnf"; }
mk_old "$R"   # alte Zugangsdatei liegt noch herum → wird nie benutzt
rc=$(runbk "$R"); A=$(arch "$R")
t $(( rc == 0 )) "MariaDB: Code 0 (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
[ -n "$A" ] && tar -tf "$A" | grep -qx './datenbank.sql.gz' && tar -tf "$A" | grep -qx './datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite'
t $(( $? == 0 )) "MariaDB: Dump (datenbank.sql.gz) bleibt, SQLite-Kopie zusätzlich"
grep -q '^mysqldump ' "$T/calls.log" && ! grep -q '^mysql ' "$T/calls.log" && ! grep -q 'old-db' "$T/calls.log"; t $(( $? == 0 )) "MariaDB: old-db.cnf/mysql nicht benutzt (kein Spiegel)"

# ======================================================================== 3) Export scheitert → Archiv trotzdem, Code 3, Cloud-Kopie läuft
for mode in fail leer; do
    R=$(newroot); mkbackup "$R" 1 sqlite
    rc=$(runbk "$R" "$mode"); A=$(arch "$R")
    t $(( rc == 3 )) "Export $mode: Code 3 (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
    [ -n "$A" ] && tar -tf "$A" | grep -qx './einstellungen.tar.gz' && tar -tf "$A" | grep -qx './webseite-data.tar.gz'; t $(( $? == 0 )) "Export $mode: Archiv trotzdem gespeichert"
    [ -n "$A" ] && ! tar -tf "$A" | grep -q 'datenbank-sqlite'; t $(( $? == 0 )) "Export $mode: keine halbe Kopie im Archiv"
    grep -q '^SQLite-Kopie der Webseiten-Datenbank fehlgeschlagen' "$R/out" && ! grep -q 'SQLite-Kopie der Webseite: ok' "$R/out"; t $(( $? == 0 )) "Export $mode: laut gemeldet"
    [ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 3" ]; t $(( $? == 0 )) "Export $mode: Cloud-Kopie mit Code 3 (Backup-Code bleibt 3)"
    [ -z "$(ls -A "$R/tmp")" ]; t $(( $? == 0 )) "Export $mode: Arbeitsordner aufgeräumt"
    if [ "$mode" = fail ]; then grep -q 'fehlgeschlagen: Fehler: site/users: 2 Zeilen in der Kopie, Quelle hat 3' "$R/out"; t $(( $? == 0 )) "Export fail: Grund aus tools/db.php in der Meldung"; fi
done

# ======================================================================== 4) Webseite zu alt (tools/db.php ohne export-sqlite) → Code 3 mit Hinweis, php nicht gestartet
R=$(newroot); mkbackup "$R" 1 sqlite; printf "<?php\n// alt\n" > "$R/www site/tools/db.php"
rc=$(runbk "$R"); t $(( rc == 3 )) "Webseite zu alt: Code 3 (ist $rc)"
grep -q 'fehlgeschlagen: Webseite zu alt (tools/db.php ohne export-sqlite) – ghostnode update' "$R/out" && ! grep -q '^php ' "$T/calls.log"; t $(( $? == 0 )) "Webseite zu alt: Hinweis, php nicht gestartet"

# ======================================================================== 5) ohne Webseite (Rolle dienste) → kein Export, Code 0
R=$(newroot); mkbackup "$R" "" sqlite
rc=$(runbk "$R"); t $(( rc == 0 )) "ohne Webseite: Code 0 (ist $rc)"
! grep -qE '^(runuser|php|chown) ' "$T/calls.log" && ! tar -tf "$(arch "$R")" | grep -q datenbank-sqlite; t $(( $? == 0 )) "ohne Webseite: kein Export versucht"

# ======================================================================== 6) verschlüsselt: SQLite-Kopie nur im age-Archiv
if command -v age >/dev/null && command -v age-keygen >/dev/null; then
    age-keygen -o "$T/id.txt" >/dev/null 2>&1; PUB=$(age-keygen -y "$T/id.txt")
    R=$(newroot); mkbackup "$R" 1 sqlite; printf '%s\n' "$PUB" > "$R/etc/ghostnode/backup-recipients.txt"; chmod 0640 "$R/etc/ghostnode/backup-recipients.txt"
    rc=$(runbk "$R"); E=$(ls "$R"/bk/ghostnode-*.tar.age 2>/dev/null | head -n 1)
    t $(( rc == 0 )) "age: Code 0 (ist $rc)"
    [ -n "$E" ] && [ -z "$(arch "$R")" ] && ! grep -aq 'SQLite-Daten' "$E" && age -d -i "$T/id.txt" "$E" | tar -tf - | grep -qx './datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite'
    t $(( $? == 0 )) "age: SQLite-Kopie nur verschlüsselt im Archiv (kein Klartext daneben)"
    [ "$(stat -c %a "$E")" = 600 ]; t $(( $? == 0 )) "age: Archiv 0600"
else echo "(age fehlt – Verschlüsselungs-Fall übersprungen)"; fi

# ======================================================================== 7) Aufbewahrung: wie das Archiv (keine eigenen Dateien neben den Archiven)
R=$(newroot); mkbackup "$R" 1 sqlite; runbk "$R" >/dev/null
[ "$(find "$R/bk" -mindepth 1 | wc -l)" = 1 ]; t $(( $? == 0 )) "Aufbewahrung: nur das Archiv in /var/backups/ghostnode (SQLite-Kopie wird mit ihm rotiert)"

# ======================================================================== 8) alte Einstellung OLD_DB_MIRROR=1: einmal Hinweis, dann still
eval "$(root_func old_mirror_notice)"
W_LOG=$T/warn.log; warn() { echo "WARN $*" >> "$W_LOG"; }
OLD_MIRROR_NOTE=$T/var/lib/ghostnode/old-db-spiegel-aus
: > "$W_LOG"; OLD_DB_MIRROR=0 old_mirror_notice; [ ! -s "$W_LOG" ] && [ ! -e "$OLD_MIRROR_NOTE" ]; t $(( $? == 0 )) "OLD_DB_MIRROR=0: kein Hinweis"
: > "$W_LOG"; ( unset OLD_DB_MIRROR; old_mirror_notice ); [ ! -s "$W_LOG" ]; t $(( $? == 0 )) "OLD_DB_MIRROR ungesetzt: kein Hinweis"
: > "$W_LOG"; OLD_DB_MIRROR=1 old_mirror_notice
grep -q '^WARN Spiegel in die alte MySQL ist aus: die alte MySQL gibt es nicht mehr – stattdessen SQLite-Kopie im Backup' "$W_LOG" && [ -s "$OLD_MIRROR_NOTE" ]; t $(( $? == 0 )) "OLD_DB_MIRROR=1: deutscher Hinweis, Merker angelegt"
: > "$W_LOG"; OLD_DB_MIRROR=1 old_mirror_notice; [ ! -s "$W_LOG" ]; t $(( $? == 0 )) "OLD_DB_MIRROR=1 beim zweiten Mal: still (einmalig)"
fn() { root_func "$1" > "$T/fn.$1"; echo "$T/fn.$1"; }   # Funktion als Datei (grep -q auf eine Pipe gäbe SIGPIPE + pipefail)
grep -qx '    old_mirror_notice' "$(fn setup_cron)"; t $(( $? == 0 )) "setup_cron (install/update) ruft den Hinweis auf"

# ======================================================================== 9) Installer/olddb fragen nicht mehr nach dem Spiegel; Einstellung wird nicht mehr gespeichert
! grep -q -- 'ask OLD_DB_MIRROR' "$RSRC" && grep -q -- 'ask OLD_DB_HOST' "$RSRC"; t $(( $? == 0 )) "Installer und „olddb --neu“ fragen OLD_DB_MIRROR nicht mehr (alte MySQL einmal übernehmen: weiter gefragt)"
grep -E -- '^CONF_VARS=\(' "$RSRC" > "$T/cv"; grep -q 'OLD_DB_HOST' "$T/cv" && ! grep -q 'OLD_DB_MIRROR' "$T/cv"; t $(( $? == 0 )) "CONF_VARS ohne OLD_DB_MIRROR (Einmal-Übernahme bleibt: OLD_DB_HOST …)"
F=$(fn setup_olddb); grep -q 'cmd_migrate' "$F" && grep -q 'kein Spiegel' "$F" && ! grep -q 'OLD_DB_MIRROR' "$F"; t $(( $? == 0 )) "06-db: Einmal-Übernahme unverändert, Meldung „kein Spiegel“"
F=$(fn cmd_bericht); grep -q 'Alte MySQL: übernommen am .*kein Spiegel mehr' "$F" && ! grep -q 'Spiegeln\|OLD_DB_MIRROR' "$F"; t $(( $? == 0 )) "Bericht: kein „Spiegeln“-Wert mehr"
! grep -q "OLD_DB_MIRROR\|'mirror'" "$LX/ghostnode-agent.py" && grep -q "'sqlite_copy': True" "$LX/ghostnode-agent.py"; t $(( $? == 0 )) "Agent: meldet sqlite_copy statt mirror"

# ======================================================================== 10) Aufrufer: Rückgabe 3 heißt überall „nur die SQLite-Kopie fehlt“, alle laufen weiter
! grep -q -- 'Spiegel in die alte MySQL ist fehlgeschlagen\|nur der Spiegel in die alte MySQL' "$RSRC"; t $(( $? == 0 )) "keine Meldung „Spiegel in die alte MySQL“ mehr"
n=$(grep -c -- '3) warn "Backup gespeichert.* – nur die SQLite-Kopie der Webseiten-Datenbank fehlt' "$RSRC"); t $(( n >= 6 )) "Aufrufer melden Code 3 als „nur die SQLite-Kopie fehlt“ (ghostnode backup, Pelican, Mastodon, Mailcow, Docs, Versionen: $n)"
for f in 30-pelican 37-mastodon 44-mailcow 52-docs 53-versionen; do
    grep -q '3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt\. .*\(läuft weiter\|Weiter:\)' "$ROOT_SERVER_DIR/module/$f.sh"; t $(( $? == 0 )) "$f: Code 3 → Warnung und weiter"
done
grep -qF 'case "${1:-}" in 0|3|4)' "$(fn cloud_auto)"; t $(( $? == 0 )) "Cloud-Kopie: Code 3 lädt weiter hoch"

# ======================================================================== tar: Rückgabe 1 (Datei beim Lesen geändert) = Hinweis, ≥2 = Abbruch
for want in 1 2; do
    R=$(newroot); mkbackup "$R" 1 sqlite
    mkdir -p "$R/tarstub"; RT=$(command -v tar)
    printf '#!/bin/bash\ncase " $* " in *webseite-data.tar.gz*) "%s" "$@"; echo "tar: data/x: file shrank by 1 byte" >&2; exit %s ;; esac\nexec "%s" "$@"\n' "$RT" "$want" "$RT" > "$R/tarstub/tar"; chmod 0755 "$R/tarstub/tar"
    rm -f "$T/up.args"; : > "$T/calls.log"
    rc=$( ( cd "$R" && env -i PATH="$R/tarstub:$STUB:$PATH" TMPDIR="$R/tmp" MOCK_PHP=ok bash "$R/backup.sh" ) > "$R/out" 2>&1; echo $? )
    if [ "$want" = 1 ]; then
        t $(( rc == 0 )) "tar-Rückgabe 1: Backup gespeichert, Code 0 (ist $rc: $(tail -n 2 "$R/out" | tr '\n' ' '))"
        grep -q 'Hinweis: webseite-data – Dateien haben sich beim Sichern geändert (Archiv gespeichert): tar: data/x: file shrank' "$R/out" && [ -n "$(arch "$R")" ]; t $(( $? == 0 )) "tar-Rückgabe 1: Hinweis nennt die Datei, Archiv da"
    else
        t $(( rc == 2 )) "tar-Rückgabe 2: Backup bricht ab (Code 2, ist $rc)"
        grep -q 'file shrank' "$R/out"; t $(( $? == 0 )) "tar-Rückgabe 2: tar-Meldung ausgegeben"
    fi
done

# ======================================================================== 📸 backup.d-Hook meldet Fehler (<NAME>_BACKUP_FEHLER) → Archiv trotzdem, Code 4 (Aufrufer brechen vor Änderungen ab)
R=$(newroot); mkbackup "$R" 1 sqlite
printf 'echo hook-ok > "$W/teil-ok.txt"\n' > "$R/etc/ghostnode/backup.d/a-gut.sh"; chmod 0640 "$R/etc/ghostnode/backup.d/a-gut.sh"
rc=$(runbk "$R"); t $(( rc == 0 )) "Hook ohne Fehler: Code 0 (ist $rc: $(tail -n 2 "$R/out" | tr '\n' ' '))"
printf '{ false; } || { echo "Test-Backup fehlgeschlagen" >&2; TST_BACKUP_FEHLER=1; }\n' > "$R/etc/ghostnode/backup.d/b-kaputt.sh"; chmod 0640 "$R/etc/ghostnode/backup.d/b-kaputt.sh"
rm -f "$R"/bk/ghostnode-*; rc=$(runbk "$R"); A=$(arch "$R")
t $(( rc == 4 )) "Hook mit Fehler: Code 4 (ist $rc)"
[ -n "$A" ] && tar -tf "$A" | grep -qx './teil-ok.txt' && grep -q 'unvollständig – Teil-Backup fehlgeschlagen: TST_BACKUP_FEHLER' "$R/out"; t $(( $? == 0 )) "Hook mit Fehler: Archiv gespeichert, Fehler mit Namen gemeldet"
[ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 4" ]; t $(( $? == 0 )) "Hook mit Fehler: Cloud-Kopie bekommt Code 4"
printf 'TST_BACKUP_FEHLER=0\n' > "$R/etc/ghostnode/backup.d/b-kaputt.sh"; rc=$(runbk "$R"); t $(( rc == 0 )) "Variable = 0 gilt nicht als Fehler (ist $rc)"

echo "backupsqlite_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
