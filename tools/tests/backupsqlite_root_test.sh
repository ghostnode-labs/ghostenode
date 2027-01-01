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
# df: mit MOCK_DF_KB=N meldet es N KB frei (sonst das echte df) – Platzprüfung des Backups
REALDF=$(command -v df)
printf '#!/bin/sh\nif [ -n "${MOCK_DF_KB:-}" ]; then echo "Filesystem 1024-blocks Used Available Capacity Mounted on"; echo "/dev/x 99999999 1 $MOCK_DF_KB 1%% /"; exit 0; fi\nexec "%s" "$@"\n' "$REALDF" > "$STUB/df"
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
    tpl=${tpl//"D=/var/backups/ghostnode"/"D=$R/bk"}; tpl=${tpl//"/run/ghostnode-backup.lock"/"$R/backup.lock"}; tpl=${tpl//"-C / etc/ghostnode"/"-C $R etc/ghostnode"}
    tpl=${tpl//"/var/lib/ghostnode/backup-groesse.status"/"$R/var/backup-groesse.status"}; tpl=${tpl//"/var/lib/ghostnode/backup-lauf.status"/"$R/var/backup-lauf.status"}; tpl=${tpl//"/usr/local/sbin/ghostnode-cloud-upload"/"$R/fehlt-uploader"}
    tpl=${tpl//"/usr/local/bin/ghostnode"/"$R/fehlt-ghostnode"}
    tpl=${tpl//"/var/lib/mumble-server"/"$R/fehlt-mumble"}; tpl=${tpl//"/opt/ghostnode/discord-bot/data"/"$R/fehlt-bot"}
    printf '%s' "$tpl" > "$R/backup.sh"; chmod 0700 "$R/backup.sh"
}
newroot() {   # Wegwerf-„Server“ mit Webseite (tools/db.php kennt export-sqlite), Einstellungen, Backup-Ordner
    local R; R=$(mktemp -d "$T/r.XXXX")
    mkdir -p "$R/etc/ghostnode/backup.d" "$R/www site/data" "$R/www site/tools" "$R/bk" "$R/tmp"; chmod 0700 "$R/bk"; chmod 0750 "$R/etc/ghostnode" "$R/etc/ghostnode/backup.d"
    printf "<?php\n        case 'export-sqlite':\n" > "$R/www site/tools/db.php"; echo x > "$R/www site/data/x"
    mkdir -p "$R/www site/data/cache/movie"; echo c > "$R/www site/data/cache/movie/bild"; mkdir -p "$R/www site/data/medien-box/cache"; echo c > "$R/www site/data/medien-box/cache/a"
    echo "$R"
}
runbk() {   # runbk R [MOCK_PHP] → Rückgabe; Ausgabe in $R/out, Aufrufe in $T/calls.log
    rm -f "$T/up.args"; : > "$T/calls.log"
    ( cd "$1" && env -i PATH="$STUB:$PATH" TMPDIR="$1/tmp" MOCK_PHP="${2:-ok}" MOCK_DF_KB="${MOCK_DF_KB:-}" bash "$1/backup.sh" ) > "$1/out" 2>&1; echo $?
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
[ -n "$A" ] && grep -qx './datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite' <<<"$(tar -tf "$A")" && grep -qx './datenbank-sqlite/webseite/LIESMICH.txt' <<<"$(tar -tf "$A")"
t $(( $? == 0 )) "Export ok: datenbank-sqlite/webseite/ im Archiv"
[ -n "$A" ] && tar -xOf "$A" ./datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite | grep -qx 'SQLite-Daten'; t $(( $? == 0 )) "Export ok: Inhalt unverändert im Archiv"
[ -n "$A" ] && grep -qx './webseite-data.tar.gz' <<<"$(tar -tf "$A")" && grep -qx './einstellungen.tar.gz' <<<"$(tar -tf "$A")"; t $(( $? == 0 )) "Export ok: übrige Teile wie bisher"
[ -n "$A" ] && ! grep -q 'sqlite.log' <<<"$(tar -tf "$A")"; t $(( $? == 0 )) "Export ok: kein Protokoll der Kopie im Archiv"
[ -n "$A" ] && grep -qx 'data/x' <<<"$(tar -xOf "$A" ./webseite-data.tar.gz | tar -tzf -)" && ! grep -qE '^data/(cache|medien-box)' <<<"$(tar -xOf "$A" ./webseite-data.tar.gz | tar -tzf -)"; t $(( $? == 0 )) "Export ok: data/cache und data/medien-box (nur Zwischenspeicher) nicht in webseite-data, data/ sonst schon"
[ -n "$A" ] && ! grep -q 'tar.err' <<<"$(tar -tf "$A")"; t $(( $? == 0 )) "Export ok: kein tar-Fehlerprotokoll im Archiv"
grep -q '^SQLite-Kopie der Webseite: ok (Fertig: 7 SQLite-Dateien' "$R/out"; t $(( $? == 0 )) "Export ok: gemeldet mit Zusammenfassung"
[ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 0" ]; t $(( $? == 0 )) "Export ok: Cloud-Kopie mit Code 0"
grep -qx "runuser -u gnweb -- php $R/www site/tools/db.php export-sqlite $R/bk-arbeit/\.arbeit\.[A-Za-z0-9]*/webseite" "$T/calls.log"
t $(( $? == 0 )) "Export: als Web-Benutzer (runuser -u gnweb), genau tools/db.php export-sqlite NEUER-ORDNER $(grep runuser "$T/calls.log" | head -c 300)"
grep -qx "chown gnweb $R/bk-arbeit/\.arbeit\.[A-Za-z0-9]*" "$T/calls.log"; t $(( $? == 0 )) "Export: nur der eigene Arbeitsordner gehört dem Web-Benutzer"
! grep -iE 'pass|secret|--pass|-p[^h]' "$T/calls.log" | grep -q .; t $(( $? == 0 )) "Export: kein Passwort auf der Kommandozeile"
[ -z "$(ls -A "$R/tmp")" ]; t $(( $? == 0 )) "Export: Arbeitsordner aufgeräumt ($(ls -A "$R/tmp" | tr '\n' ' '))"
! grep -q '^mysql ' "$T/calls.log"; t $(( $? == 0 )) "kein mysql-Aufruf (Spiegel weg)"

# ======================================================================== 2) MariaDB: Dump bleibt, Export kommt dazu
R=$(newroot); mkbackup "$R" 1 mariadb
mk_old() { printf '[client]\nhost=alt.example\n' > "$1/etc/ghostnode/old-db.cnf"; chmod 0600 "$1/etc/ghostnode/old-db.cnf"; }
mk_old "$R"   # alte Zugangsdatei liegt noch herum → wird nie benutzt
rc=$(runbk "$R"); A=$(arch "$R")
t $(( rc == 0 )) "MariaDB: Code 0 (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
[ -n "$A" ] && grep -qx './datenbank.sql.gz' <<<"$(tar -tf "$A")" && grep -qx './datenbank-sqlite/webseite/db/site_0123456789abcdef01234567.sqlite' <<<"$(tar -tf "$A")"
t $(( $? == 0 )) "MariaDB: Dump (datenbank.sql.gz) bleibt, SQLite-Kopie zusätzlich"
grep -q '^mysqldump ' "$T/calls.log" && ! grep -q '^mysql ' "$T/calls.log" && ! grep -q 'old-db' "$T/calls.log"; t $(( $? == 0 )) "MariaDB: old-db.cnf/mysql nicht benutzt (kein Spiegel)"

# ======================================================================== 3) Export scheitert → Archiv trotzdem, Code 3, Cloud-Kopie läuft
for mode in fail leer; do
    R=$(newroot); mkbackup "$R" 1 sqlite
    rc=$(runbk "$R" "$mode"); A=$(arch "$R")
    t $(( rc == 3 )) "Export $mode: Code 3 (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
    [ -n "$A" ] && grep -qx './einstellungen.tar.gz' <<<"$(tar -tf "$A")" && grep -qx './webseite-data.tar.gz' <<<"$(tar -tf "$A")"; t $(( $? == 0 )) "Export $mode: Archiv trotzdem gespeichert"
    [ -n "$A" ] && ! grep -q 'datenbank-sqlite' <<<"$(tar -tf "$A")"; t $(( $? == 0 )) "Export $mode: keine halbe Kopie im Archiv"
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
        [ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 2>/dev/null)" ] && [ -z "$(ls -A "$R/tmp")" ]; t $(( $? == 0 )) "tar-Rückgabe 2: Arbeitsordner trotz Abbruch aufgeräumt"
        grep -q 'file shrank' "$R/out"; t $(( $? == 0 )) "tar-Rückgabe 2: tar-Meldung ausgegeben"
    fi
done

# ======================================================================== sync scheitert → Code 2, kein Archiv, nichts bleibt liegen
R=$(newroot); mkbackup "$R" 1 sqlite; mkdir -p "$R/syncstub"; printf '#!/bin/bash\nexit 1\n' > "$R/syncstub/sync"; chmod 0755 "$R/syncstub/sync"
rc=$( ( cd "$R" && env -i PATH="$R/syncstub:$STUB:$PATH" TMPDIR="$R/tmp" MOCK_PHP=ok bash "$R/backup.sh" ) > "$R/out" 2>&1; echo $? )
[ "$rc" = 2 ] && grep -q 'nicht auf die Platte geschrieben' "$R/out" && [ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 2>/dev/null)" ]; t $(( $? == 0 )) "sync scheitert: Code 2, kein neues Archiv, aufgeräumt (ist $rc)"

# ======================================================================== 📸 backup.d-Hook meldet Fehler (<NAME>_BACKUP_FEHLER) → Archiv trotzdem, Code 4 (Aufrufer brechen vor Änderungen ab)
R=$(newroot); mkbackup "$R" 1 sqlite
printf 'echo hook-ok > "$W/teil-ok.txt"\n' > "$R/etc/ghostnode/backup.d/a-gut.sh"; chmod 0640 "$R/etc/ghostnode/backup.d/a-gut.sh"
rc=$(runbk "$R"); t $(( rc == 0 )) "Hook ohne Fehler: Code 0 (ist $rc: $(tail -n 2 "$R/out" | tr '\n' ' '))"
printf '{ false; } || { echo "Test-Backup fehlgeschlagen" >&2; TST_BACKUP_FEHLER=1; }\n' > "$R/etc/ghostnode/backup.d/b-kaputt.sh"; chmod 0640 "$R/etc/ghostnode/backup.d/b-kaputt.sh"
rm -f "$R"/bk/ghostnode-*; rc=$(runbk "$R"); A=$(arch "$R")
t $(( rc == 4 )) "Hook mit Fehler: Code 4 (ist $rc)"
[ -n "$A" ] && grep -qx './teil-ok.txt' <<<"$(tar -tf "$A")" && grep -q 'unvollständig – Teil-Backup fehlgeschlagen: TST_BACKUP_FEHLER' "$R/out"; t $(( $? == 0 )) "Hook mit Fehler: Archiv gespeichert, Fehler mit Namen gemeldet"
[ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 4" ]; t $(( $? == 0 )) "Hook mit Fehler: Cloud-Kopie bekommt Code 4"
printf 'TST_BACKUP_FEHLER=0\n' > "$R/etc/ghostnode/backup.d/b-kaputt.sh"; rc=$(runbk "$R"); t $(( rc == 0 )) "Variable = 0 gilt nicht als Fehler (ist $rc)"

# ======================================================================== 🧹 Arbeitsordner auf Platte (nicht /tmp), trap-Aufräumen, Platzprüfung, alte Reste (Vorfall 21.12.2026)
# 1) Arbeitsordner W liegt unter $D (.arbeit.*, 0700), nicht in $TMPDIR/„/tmp“; nach Erfolg alles weg
R=$(newroot); mkbackup "$R" 1 sqlite
printf 'echo "$W" > "%s/wpfad"; stat -c %%a "$W" > "%s/wmodus"\n' "$R" "$R" > "$R/etc/ghostnode/backup.d/a-w.sh"; chmod 0640 "$R/etc/ghostnode/backup.d/a-w.sh"
rc=$(runbk "$R"); t $(( rc == 0 )) "Arbeitsordner: Lauf ok (ist $rc)"
case "$(cat "$R/wpfad" 2>/dev/null)" in "$R"/bk/.arbeit.??????) t 1 ;; *) t 0 "Arbeitsordner: W unter \$D/.arbeit.XXXXXX (ist $(cat "$R/wpfad" 2>/dev/null))" ;; esac
[ "$(cat "$R/wmodus" 2>/dev/null)" = 700 ]; t $(( $? == 0 )) "Arbeitsordner: W nur für root (0700, ist $(cat "$R/wmodus" 2>/dev/null))"
[ -z "$(ls -A "$R/tmp")" ]; t $(( $? == 0 )) "Arbeitsordner: nichts in TMPDIR/tmp"
[ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 -name '.arbeit.*')" ]; t $(( $? == 0 )) "Arbeitsordner: nach Erfolg alles aufgeräumt"
[ "$(stat -c %a "$R/bk-arbeit")" = 711 ] && [ "$(stat -c %a "$R/bk")" = 700 ]; t $(( $? == 0 )) "Arbeitsordner: Übergabe-Ordner 0711, \$D bleibt 0700 (ist $(stat -c %a "$R/bk-arbeit") / $(stat -c %a "$R/bk"))"
# 2) Abbruch mitten im Lauf (Hook beendet das Programm mit Code 7 / bekommt TERM) → W und S weg, halbes Archiv weg, Code bleibt
for mode in exit7 term; do
    R=$(newroot); mkbackup "$R" 1 sqlite
    if [ "$mode" = exit7 ]; then printf 'echo teil > "$W/teil"; exit 7\n' > "$R/etc/ghostnode/backup.d/a-stop.sh"; want=7
    else printf 'echo teil > "$W/teil"; kill -TERM $$; sleep 5\n' > "$R/etc/ghostnode/backup.d/a-stop.sh"; want=143; fi
    chmod 0640 "$R/etc/ghostnode/backup.d/a-stop.sh"
    rc=$(runbk "$R"); t $(( rc == want )) "Abbruch $mode: Rückgabecode bleibt $want (ist $rc)"
    [ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 2>/dev/null)" ]; t $(( $? == 0 )) "Abbruch $mode: Arbeitsordner und halbe Archive weg ($(ls -A "$R/bk" "$R/bk-arbeit" 2>/dev/null | tr '\n' ' '))"
done
# Abbruch beim Schreiben des Archivs (tar-Attrappe scheitert nur für das Archiv in $D) → kein halbes Archiv, alles aufgeräumt
R=$(newroot); mkbackup "$R" 1 sqlite; mkdir -p "$R/tarstub"; RT=$(command -v tar)
printf '#!/bin/bash\ncase " $* " in *" -cf %s/bk/ghostnode-"*) for a; do case $a in */bk/ghostnode-*) echo halb > "$a" ;; esac; done; exit 2 ;; esac\nexec "%s" "$@"\n' "$R" "$RT" > "$R/tarstub/tar"; chmod 0755 "$R/tarstub/tar"
rm -f "$T/up.args"; : > "$T/calls.log"
rc=$( ( cd "$R" && env -i PATH="$R/tarstub:$STUB:$PATH" TMPDIR="$R/tmp" MOCK_PHP=ok bash "$R/backup.sh" ) > "$R/out" 2>&1; echo $? )
t $(( rc == 2 )) "tar scheitert beim Archiv: Code 2 (ist $rc)"
[ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 2>/dev/null)" ] && [ ! -e "$T/up.args" ]; t $(( $? == 0 )) "tar scheitert beim Archiv: nichts übrig, keine Cloud-Kopie ($(ls -A "$R/bk" | tr '\n' ' '))"
# 3) Platzprüfung: nötig = max(2 × letztes Archiv, 2 GB)
R=$(newroot); mkbackup "$R" 1 sqlite
rc=$(MOCK_DF_KB=1000000 runbk "$R")   # ~1 GB frei, nötig 2 GB
t $(( rc == 5 )) "Platz: zu wenig frei (1 GB) → Code 5 (ist $rc)"
grep -q '^FEHLER: Zu wenig freier Platz für das Backup' "$R/out" && grep -q 'frei 976 MB, nötig mindestens 2048 MB' "$R/out"; t $(( $? == 0 )) "Platz: klare deutsche Meldung mit Zahlen ($(head -c 200 "$R/out"))"
[ ! -s "$T/calls.log" ] && [ -z "$(ls -A "$R/bk")" ] && [ -z "$(ls -A "$R/bk-arbeit" 2>/dev/null)" ] && [ ! -e "$T/up.args" ]; t $(( $? == 0 )) "Platz: nichts gestartet (kein Dump, kein Export, kein Archiv, keine Cloud-Kopie)"
rc=$(MOCK_DF_KB=2200000 runbk "$R"); t $(( rc == 0 )) "Platz: 2,1 GB frei ohne früheres Archiv reicht (ist $rc)"
truncate -s 3G "$R/bk/ghostnode-alt.tar"; touch -d '1 hour ago' "$R/bk/ghostnode-alt.tar"   # letztes Archiv 3 GB → nötig 6 GB (das neue Archiv ist jünger; Datei entfernen)
rm -f "$R"/bk/ghostnode-20*; rc=$(MOCK_DF_KB=5000000 runbk "$R"); t $(( rc == 5 )) "Platz: letztes Archiv 3 GB → 4,8 GB frei reichen nicht (Code 5, ist $rc)"
grep -q 'nötig mindestens 6144 MB' "$R/out"; t $(( $? == 0 )) "Platz: 2 × letztes Archiv in der Meldung ($(head -c 160 "$R/out"))"
rc=$(MOCK_DF_KB=7000000 runbk "$R"); t $(( rc == 0 )) "Platz: 6,7 GB frei reichen für 2 × 3 GB (ist $rc)"
# 4) alte Reste: nur .arbeit.* älter als 1 Tag in $D und $D-arbeit; alte tmp.*-Ordner nur mit Backup-Teilen (und nur root-eigene)
R=$(newroot); mkbackup "$R" 1 sqlite; mkdir -p "$R/bk-arbeit"
mkdir -p "$R/bk/.arbeit.alt" "$R/bk/.arbeit.neu" "$R/bk/anderes.alt" "$R/bk-arbeit/.arbeit.alt2"
echo x > "$R/bk/.arbeit.alt/teil"; echo x > "$R/bk/anderes.alt/wichtig"
touch -d '3 days ago' "$R/bk/.arbeit.alt" "$R/bk/anderes.alt" "$R/bk-arbeit/.arbeit.alt2"
mkdir -p "$R/tmp/tmp.altA" "$R/tmp/tmp.altB" "$R/tmp/tmp.altC" "$R/tmp/fremd" "$R/tmp/ziel"; echo x > "$R/tmp/tmp.altA/datenbank.sql.gz"; echo x > "$R/tmp/tmp.altB/notizen.txt"
echo x > "$R/tmp/tmp.altC/einstellungen.tar.gz"; echo x > "$R/tmp/fremd/webseite-data.tar.gz"; echo x > "$R/tmp/ziel/webseite-data.tar.gz"; : > "$R/tmp/tmp.altD"
ln -s "$R/tmp/ziel" "$R/tmp/tmp.altE"
touch -d '3 days ago' "$R/tmp/tmp.altA" "$R/tmp/tmp.altB" "$R/tmp/fremd" "$R/tmp/ziel" "$R/tmp/tmp.altD"; touch -h -d '3 days ago' "$R/tmp/tmp.altE"
rc=$(runbk "$R"); t $(( rc == 0 )) "Reste: Lauf ok (ist $rc)"
[ ! -e "$R/bk/.arbeit.alt" ] && [ ! -e "$R/bk-arbeit/.arbeit.alt2" ]; t $(( $? == 0 )) "Reste: alte .arbeit.* (älter als 1 Tag) in \$D und \$D-arbeit entfernt"
[ -d "$R/bk/.arbeit.neu" ]; t $(( $? == 0 )) "Reste: junges .arbeit.* bleibt (kann ein laufendes Backup sein)"
[ -e "$R/bk/anderes.alt/wichtig" ]; t $(( $? == 0 )) "Reste: andere alte Ordner in \$D bleiben"
if [ "$(id -u)" = 0 ]; then
    [ ! -e "$R/tmp/tmp.altA" ]; t $(( $? == 0 )) "Reste: alter root-Ordner tmp.* mit Backup-Teil entfernt"
else t 1; echo "  (Hinweis: nicht als root – tmp.*-Entfernung nicht prüfbar)"; fi
[ -d "$R/tmp/tmp.altB" ] && [ -d "$R/tmp/tmp.altC" ] && [ -d "$R/tmp/fremd" ] && [ -f "$R/tmp/tmp.altD" ]; t $(( $? == 0 )) "Reste: tmp.* ohne Backup-Teile, junge, anders benannte und Dateien bleiben"
[ -L "$R/tmp/tmp.altE" ] && [ -f "$R/tmp/ziel/webseite-data.tar.gz" ]; t $(( $? == 0 )) "Reste: Verknüpfung auf einen Ordner wird nie angefasst"

# ======================================================================== Review-Nachbesserungen (Archiv schreiben, Sperre, halbe Dateien, Web-Reste)
# P1) Schreiben des Archivs scheitert (Platte voll): kein „erfolgreiches“ Backup, nichts übrig, keine Cloud-Kopie – verschlüsselt und unverschlüsselt
R=$(newroot); mkbackup "$R" 1 sqlite
echo "age1testschluessel" > "$R/etc/ghostnode/backup-recipients.txt"; chmod 0600 "$R/etc/ghostnode/backup-recipients.txt"
mkdir -p "$T/agestub"; printf '#!/bin/bash\nfor a; do case $a in *.tmp) echo halb > "$a" ;; esac; done\ncat > /dev/null\necho "age: write: No space left on device" >&2\nexit 1\n' > "$T/agestub/age"; chmod 0755 "$T/agestub/age"
rm -f "$T/up.args"; : > "$T/calls.log"
rc=$( ( cd "$R" && env -i PATH="$T/agestub:$STUB:$PATH" TMPDIR="$R/tmp" MOCK_PHP=ok bash "$R/backup.sh" ) > "$R/out" 2>&1; echo $? )
t $(( rc == 2 )) "age scheitert (Platte voll): Rückgabe 2, kein stilles Backup (ist $rc)"
grep -q '^FEHLER: Archiv nicht verschlüsselt/geschrieben' "$R/out" && [ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 2>/dev/null)" ] && [ ! -e "$T/up.args" ]; t $(( $? == 0 )) "age scheitert: Meldung, keine .tmp-Datei, kein Archiv, keine Cloud-Kopie ($(ls -A "$R/bk" | tr '\n' ' '))"
R=$(newroot); mkbackup "$R" 1 sqlite; mkdir -p "$R/tarstub"; RT=$(command -v tar)
printf '#!/bin/bash\ncase " $* " in *" -cf %s/bk/ghostnode-"*) for a; do case $a in *.tmp) echo halb > "$a" ;; esac; done; exit 2 ;; esac\nexec "%s" "$@"\n' "$R" "$RT" > "$R/tarstub/tar"; chmod 0755 "$R/tarstub/tar"
rm -f "$T/up.args"
rc=$( ( cd "$R" && env -i PATH="$R/tarstub:$STUB:$PATH" TMPDIR="$R/tmp" MOCK_PHP=ok bash "$R/backup.sh" ) > "$R/out" 2>&1; echo $? )
t $(( rc == 2 )) "tar scheitert (unverschlüsselt): Rückgabe 2 (ist $rc)"
grep -q '^FEHLER: Archiv nicht geschrieben' "$R/out" && [ -z "$(find "$R/bk" -mindepth 1 2>/dev/null)" ] && [ ! -e "$T/up.args" ]; t $(( $? == 0 )) "tar scheitert: nichts übrig, keine Cloud-Kopie"
# P7) der Aufräum-Trap löscht nur die eigene .tmp-Datei – nie ein gleichnamiges Archiv derselben Minute (Datum festgenagelt)
R=$(newroot); mkbackup "$R" 1 sqlite; echo "age1testschluessel" > "$R/etc/ghostnode/backup-recipients.txt"; chmod 0600 "$R/etc/ghostnode/backup-recipients.txt"
mkdir -p "$R/datestub"; printf '#!/bin/bash\ncase "$1" in +%%Y-%%m-%%d_%%H%%M) echo 2026-01-01_0000 ;; *) exec %s "$@" ;; esac\n' "$(command -v date)" > "$R/datestub/date"; chmod 0755 "$R/datestub/date"
echo "klartext-altes-backup" > "$R/bk/ghostnode-2026-01-01_0000.tar"
rc=$( ( cd "$R" && env -i PATH="$R/datestub:$T/agestub:$STUB:$PATH" TMPDIR="$R/tmp" MOCK_PHP=ok bash "$R/backup.sh" ) > "$R/out" 2>&1; echo $? )
[ "$rc" = 2 ] && [ "$(cat "$R/bk/ghostnode-2026-01-01_0000.tar" 2>/dev/null)" = klartext-altes-backup ]; t $(( $? == 0 )) "Abbruch im age-Zweig: ein Archiv gleicher Minute (.tar) bleibt unberührt (rc $rc)"
# P3) eigene Sperre: läuft schon ein Backup, wartet dieses (im Test 1 s) und endet mit 75 – ohne etwas anzufassen
R=$(newroot); mkbackup "$R" 1 sqlite; sed -i 's/flock -w 7200 9/flock -w 1 9/' "$R/backup.sh"
( exec 8>"$R/backup.lock"; flock 8; sleep 6 ) & HOLD=$!; sleep 1
rc=$(runbk "$R"); wait "$HOLD" 2>/dev/null
t $(( rc == 75 )) "zweites Backup bei gehaltener Sperre: Rückgabe 75 (ist $rc)"
grep -q 'Backup läuft schon' "$R/out" && [ -z "$(find "$R/bk" "$R/bk-arbeit" -mindepth 1 2>/dev/null)" ] && [ ! -s "$T/calls.log" ] && [ ! -e "$T/up.args" ]; t $(( $? == 0 )) "… Meldung, nichts angelegt, nichts gestartet, keine Cloud-Kopie"
rc=$(runbk "$R"); t $(( rc == 0 )) "danach (Sperre frei): Backup läuft (ist $rc)"
# alte halbe Dateien: ghostnode-*.tmp älter als 1 Tag werden entfernt, junge und echte Archive nicht
R=$(newroot); mkbackup "$R" 1 sqlite
echo x > "$R/bk/ghostnode-alt.XXXX.tmp"; echo x > "$R/bk/ghostnode-neu.YYYY.tmp"; echo x > "$R/bk/ghostnode-2025-01-01_0000.tar.age"; touch -d '3 days ago' "$R/bk/ghostnode-alt.XXXX.tmp" "$R/bk/ghostnode-2025-01-01_0000.tar.age"
rc=$(runbk "$R"); t $(( rc == 0 )) "alte .tmp: Lauf ok (ist $rc)"
[ ! -e "$R/bk/ghostnode-alt.XXXX.tmp" ] && [ -e "$R/bk/ghostnode-neu.YYYY.tmp" ] && [ -e "$R/bk/ghostnode-2025-01-01_0000.tar.age" ]; t $(( $? == 0 )) "alte .tmp (> 1 Tag) entfernt, junge .tmp und Archive bleiben"
# P9) Reste der alten Fassung, die der Web-Benutzer hinterließ (halbe SQLite-Kopie in tmp.*/webseite) – nur mit diesem Inhalt und Besitzer
if [ "$(id -u)" = 0 ] && id nobody >/dev/null 2>&1; then
    R=$(newroot); mkbackup "$R" 1 sqlite; sed -i 's/gnweb/nobody/g' "$R/backup.sh"
    mkdir -p "$R/tmp/tmp.webA/webseite/db" "$R/tmp/tmp.webB/anderes" "$R/tmp/tmp.webC/webseite"; chown -R nobody "$R/tmp/tmp.webA" "$R/tmp/tmp.webB" "$R/tmp/tmp.webC"
    mkdir -p "$R/tmp/tmp.rootD/webseite"; touch -d '3 days ago' "$R/tmp/tmp.webA" "$R/tmp/tmp.webB" "$R/tmp/tmp.rootD"
    rc=$(runbk "$R"); t $(( rc == 0 )) "Web-Reste: Lauf ok (ist $rc)"
    [ ! -e "$R/tmp/tmp.webA" ] && [ -d "$R/tmp/tmp.webB" ] && [ -d "$R/tmp/tmp.webC" ] && [ -d "$R/tmp/tmp.rootD" ]; t $(( $? == 0 )) "Web-Reste: alter web-eigener tmp.* mit webseite/ entfernt; ohne webseite/, junge und root-eigene ohne Backup-Teile bleiben"
else t 1; t 1; echo "  (Hinweis: nicht als root oder Benutzer nobody fehlt – Web-Reste nicht prüfbar)"; fi
# P12) riesiger freier Platz (10 TB als KiB-Text) wird richtig gelesen
R=$(newroot); mkbackup "$R" 1 sqlite; rc=$(MOCK_DF_KB=10000000000 runbk "$R"); t $(( rc == 0 )) "Platz: 10 TB frei (große Zahl) → ok (ist $rc)"

# ======================================================================== ghostnode check: /tmp > 80 % und Docker-Bau-Zwischenspeicher > 20 GB → Warnung mit Aufräum-Befehl
eval "$(root_func platz_check)"
ok() { echo "OK $*" >> "$T/chk.log"; }; warn() { echo "WARN $*" >> "$T/chk.log"; }
cat > "$STUB/docker" <<'DOCK'
#!/bin/bash
[ "$1 $2" = "system df" ] || exit 0
printf 'Images|1.2GB\nContainers|3MB\nLocal Volumes|9GB\nBuild Cache|%s\n' "$MOCK_CACHE"
DOCK
chmod +x "$STUB/docker"
df() { printf 'Filesystem 1K-blocks Used Available Use%% Mounted on\n/dev/x 100 1 1 %s%% /tmp\n' "$MOCK_TMP_PCT"; }
chk() { : > "$T/chk.log"; MOCK_TMP_PCT=$1 MOCK_CACHE=$2 PATH="$STUB:$PATH" platz_check; }
chk 96 39.2GB
grep -q '^WARN .*zu 96 % voll' "$T/chk.log" && grep -q 'räumt ghostnode backup selbst auf' "$T/chk.log" && ! grep -q 'rm -rf' "$T/chk.log"; t $(( $? == 0 )) "check: /tmp zu 96 % voll → Warnung mit Hinweis, kein pauschaler Lösch-Befehl"
grep -q '^WARN Docker-Bau-Zwischenspeicher belegt 39 GB (> 20 GB) – aufräumen: docker builder prune -f --filter until=168h' "$T/chk.log"; t $(( $? == 0 )) "check: Build-Cache 39 GB → Warnung mit Aufräum-Befehl"
chk 40 4.5GB
! grep -q '^WARN' "$T/chk.log" && grep -q '^OK .* zu 40 % belegt' "$T/chk.log" && grep -q '^OK Docker-Bau-Zwischenspeicher: 4 GB' "$T/chk.log"; t $(( $? == 0 )) "check: /tmp 40 % und 4,5 GB Cache → nur OK"
chk 80 800MB
! grep -q '^WARN' "$T/chk.log"; t $(( $? == 0 )) "check: genau 80 % ist noch keine Warnung (erst darüber)"
chk 10 1.1TB
grep -q '^WARN Docker-Bau-Zwischenspeicher belegt 1100 GB' "$T/chk.log"; t $(( $? == 0 )) "check: TB-Angabe wird richtig gelesen"
grep -q '    platz_check   #' "$RSRC"; t $(( $? == 0 )) "check_all ruft platz_check auf"
unset -f df
# ======================================================================== Drosselung: Umzug in einen eigenen systemd-Bereich (busctl-Attrappe); scheitert er, läuft das Backup trotzdem
DR=$(mktemp -d); mkdir "$DR/bin"
{ echo 'set -euo pipefail'; echo 'D=${DRD:-/var/backups/ghostnode}'; sed -n '/^gn_drossel() {/,/^fi$/p' "$B" | sed 's#\[ -d /run/systemd/system \]#[ -z "${OHNE_SD:-}" ]#'; echo 'echo "gesichert nice=$(nice)"; exit 3'; } > "$DR/teil.sh"
cat > "$DR/bin/busctl" <<'EOF'
#!/bin/bash
echo "$*" >> "$MERK"
[ -z "${HAENGT:-}" ] || sleep 300
[ -z "${BUS_FEHLER:-}" ] || exit 1
[ -z "${OHNE_OOM:-}" ] || [[ $* != *OOMPolicy* ]] || exit 1
[ -n "${KEIN_UMZUG:-}" ] || echo "0::/system.slice/$(grep -oE 'ghostnode-backup-[0-9]+b?\.scope' <<< "$*" | head -n 1)" > "$GN_CGROUP"
EOF
chmod +x "$DR/bin/busctl"
dr() { : > "$DR/merk"; : > "$DR/cg"; rc=0; out=$(env GN_CGROUP="$DR/cg" MERK="$DR/merk" PATH="$DR/bin:$PATH" "$@" bash "$DR/teil.sh" 2>&1) || rc=$?; n=$(wc -l < "$DR/merk"); }
dr; t $(( rc == 3 && n == 1 )) "Drosselung: ein Aufruf, das Backup läuft im selben Prozess weiter (rc=$rc, Aufrufe $n)"
[[ $out == *"höchstens 80 MB/s"*"gesichert nice=1"[5-9]* ]]; t $(( $? == 0 )) "Drosselung: Vorgabe 80 MB/s, niedrige Priorität, gemeldet ($out)"
grep -qE "StartTransientUnit ssa\(sv\)a\(sa\(sv\)\) ghostnode-backup-[0-9]+\.scope fail 7 PIDs au 1 [0-9]+ .*IOWriteBandwidthMax a\(st\) 1 /var/backups/ghostnode 80000000 OOMPolicy s continue 0$" "$DR/merk"; t $(( $? == 0 )) "Drosselung: eigener Prozess, Schreib-Grenze, OOMPolicy continue"
dr OHNE_OOM=1; t $(( rc == 3 && n == 2 )) "Drosselung: ohne OOMPolicy (ältere systemd-Fassung) zweiter Versuch"
tail -n 1 "$DR/merk" | grep -qE 'scope fail 6 .* 80000000 0$'; t $(( $? == 0 )) "Drosselung: Zahl der Eigenschaften stimmt auch ohne OOMPolicy"
dr KEIN_UMZUG=1; [[ $rc = 3 && $out == *"ohne Schreib-Grenze"*gesichert* ]]; t $(( $? == 0 )) "Drosselung: angenommen, aber nicht umgezogen → ehrlich gemeldet, Backup läuft"
dr GN_BACKUP_MBS=030; grep -q ' 30000000 ' "$DR/merk"; t $(( $? == 0 )) "Drosselung: Grenze einstellbar"
dr GN_BACKUP_MBS=0; t $(( rc == 3 && n == 0 )) "Drosselung: 0 = ohne Grenze"
dr BUS_FEHLER=1; [[ $rc = 3 && $out == *"ohne Schreib-Grenze"*gesichert* ]]; t $(( $? == 0 )) "Drosselung: systemd lehnt ab → Backup läuft trotzdem"
sed -i 's/timeout -k 5 40/timeout -k 1 1/' "$DR/teil.sh"; dr HAENGT=1; [[ $rc = 3 && $out == *gesichert* ]]; t $(( $? == 0 )) "Drosselung: systemd antwortet nicht → Zeitgrenze, Backup läuft trotzdem"
grep -q 'timeout -k 5 40 busctl' "$B"; t $(( $? == 0 )) "Drosselung: Zeitgrenze im Programm"
dr OHNE_SD=1; t $(( rc == 3 && n == 0 )) "Drosselung: ohne systemd läuft das Backup normal"
dr DRD=/tmp/x; t $(( rc == 3 && n == 0 )) "Drosselung: nur im echten Backup-Ordner (Tests legen nie echte Bereiche an)"
[ "$(grep -n '^if command -v sync >/dev/null && ! sync "\$GN_TMP"' "$B" | cut -d: -f1)" -lt "$(grep -n '^mv -f "\$GN_TMP" "\$GN_ZIEL"' "$B" | cut -d: -f1)" ]; t $(( $? == 0 )) "Archiv liegt auf der Platte, bevor es als Backup gilt"
rm -rf "${DR:?}"

# ======================================================================== Tage-Grenze bei „Archive nur in der Cloud“ und scheiterndem Upload
# Die Grenze (find -mtime) läuft nur nach einem geschriebenen Archiv – das letzte gute Archiv verschwindet so nie ohne Nachfolger.
R=$(newroot); mkbackup "$R" 1 sqlite
printf "BACKUP_KEEP_DAYS='3'\nBACKUP_LOCAL_NEWEST='1'\n" > "$R/etc/ghostnode/backup.conf"; chmod 0640 "$R/etc/ghostnode/backup.conf"
ALT=$R/bk/ghostnode-2026-01-01_0317.tar; echo gut > "$ALT"; touch -d '40 days ago' "$ALT"
printf '#!/bin/sh\necho "$@" > "%s/up.args"\nexit 1\n' "$T" > "$CLOUD_UPLOADER"   # Upload scheitert dauerhaft
rc=$(MOCK_DF_KB=10 runbk "$R"); t $(( rc == 5 )) "Tage-Grenze: kein Platz → Code 5 (ist $rc)"; [ -f "$ALT" ]; t $(( $? == 0 )) "… altes Archiv bleibt, obwohl älter als die Grenze"
mkbackup "$R" 1 sqlite; printf '#!/bin/sh\nexit 7\n' > "$R/etc/ghostnode/backup.d/kaputt.sh"; chmod 0640 "$R/etc/ghostnode/backup.d/kaputt.sh"
rc=$(runbk "$R"); t $(( rc != 0 )) "Tage-Grenze: Backup bricht ab (ist $rc)"; [ -f "$ALT" ]; t $(( $? == 0 )) "… altes Archiv bleibt"
rm "$R/etc/ghostnode/backup.d/kaputt.sh"
rc=$(runbk "$R"); t $(( rc == 0 )) "Tage-Grenze: Backup ok, Upload scheitert → Code 0 (ist $rc)"
[ ! -f "$ALT" ] && [ "$(find "$R/bk" -maxdepth 1 -name 'ghostnode-*.tar' | wc -l)" = 1 ]; t $(( $? == 0 )) "… das neue Archiv bleibt, nur das abgelaufene geht"
printf '#!/bin/sh\necho "$@" > "%s/up.args"\n' "$T" > "$CLOUD_UPLOADER"

echo "backupsqlite_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
