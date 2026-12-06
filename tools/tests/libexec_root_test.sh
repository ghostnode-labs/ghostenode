#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen; Einfachanführungen mit „$“ sind Absicht
# Tests für server/libexec/* (Programme, die ghostnode-root.sh nach /usr/local/sbin installiert: ghostnode-cron, -backup, -run, -watchdog, -agent)
# und gn_libexec_install (server/module/23-cron.sh). Alles in einem Wegwerf-Ordner, nichts außerhalb wird angelegt; keine echten Dienste.
#  1. Syntax: bash -n + shellcheck -S error (falls vorhanden) für die Shell-Programme, Python-Übersetzung des Agents (ohne Dateien zu schreiben).
#  2. Platzhalter: nur die erlaubten @NAME@, je Programm; der Agent behält die Marker gn-superuser-agent.
#  3. BEWEIS „byte-genau wie früher“: die alte setup_cron aus der Git-Geschichte (OLD_REV, Heredocs) und die neue erzeugen mit denselben
#     Werten (auch mit Leerzeichen, /, &, $, \, Anführungszeichen, mehrzeiliger Cloud-Hook, ohne Webseite) dieselben Dateien (cmp) und Rechte.
#     Zusätzlich: die alte Ausgabe mit Platzhalter-Werten ist exakt der Inhalt von server/libexec/*.
# Aufruf: bash tools/tests/libexec_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"
LX=$ROOT_SERVER_DIR/libexec; MOD=$ROOT_SERVER_DIR/module/23-cron.sh
REPO=$(cd "$HERE/../.." && pwd)
OLD_REV=33f650d5859a0789a9b549804a10a81b3a153736   # letzter Stand mit den Heredocs in 23-cron.sh
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

# ---- 1. Syntax
PROGS=(ghostnode-cron.sh ghostnode-backup.sh ghostnode-run.sh ghostnode-watchdog.sh ghostnode-agent.py)
for f in "${PROGS[@]}"; do [ -f "$LX/$f" ]; t $(( $? == 0 )) "libexec/$f vorhanden"; done
[ "$(find "$LX" -type f | wc -l)" = "${#PROGS[@]}" ]; t $(( $? == 0 )) "libexec enthält genau die erwarteten Programme"
for f in "${PROGS[@]}"; do case "$f" in *.sh) bash -n "$LX/$f" 2> "$T/syn.err"; t $(( $? == 0 )) "bash -n $f $(head -c 200 "$T/syn.err")";; esac; done
if command -v shellcheck >/dev/null 2>&1; then
    for f in "${PROGS[@]}"; do case "$f" in *.sh) shellcheck -S error "$LX/$f" > "$T/sc.out" 2>&1; t $(( $? == 0 )) "shellcheck -S error $f $(head -c 300 "$T/sc.out")";; esac; done
else echo "(shellcheck fehlt – übersprungen)"; fi
python3 -I -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "$LX/ghostnode-agent.py" 2> "$T/py.err"; t $(( $? == 0 )) "Python übersetzt: ghostnode-agent.py $(head -c 200 "$T/py.err")"
head -n1 "$LX/ghostnode-agent.py" | grep -qx '#!/usr/bin/env python3'; t $(( $? == 0 )) "Agent: Shebang"
for f in ghostnode-cron.sh ghostnode-run.sh; do head -n1 "$LX/$f" | grep -qx '#!/bin/sh'; t $(( $? == 0 )) "$f: Shebang /bin/sh"; done
for f in ghostnode-backup.sh ghostnode-watchdog.sh; do head -n1 "$LX/$f" | grep -qx '#!/bin/bash'; t $(( $? == 0 )) "$f: Shebang /bin/bash"; done
grep -q '^# >>> gn-superuser-agent' "$LX/ghostnode-agent.py" && grep -q '^# <<< gn-superuser-agent$' "$LX/ghostnode-agent.py"; t $(( $? == 0 )) "Agent: Marker gn-superuser-agent bleiben in der Python-Datei"
# Tests (root_src/root_block/root_agent_body) finden Texte und Marker weiter
root_grep -q 'ROOT_SCRIPT = "@ROOT_SCRIPT@"'; t $(( $? == 0 )) "root_src enthält server/libexec"
bash -n "$(root_src_file)"; t $(( $? == 0 )) "bash -n über root_src (mit libexec als Heredoc-Text)"
[ "$(root_agent_body | head -n1 | cut -c1-6)" = "import" ]; t $(( $? == 0 )) "root_agent_body beginnt hinter dem Kopf"

# ---- 2. Platzhalter (erlaubt je Programm)
declare -A ALLOW=(
    [ghostnode-cron.sh]="CONF_DIR WEB_DIR"
    [ghostnode-backup.sh]="BACKUP_CONF BACKUP_RECIPIENTS CLOUD_BACKUP_HOOK CONF_DIR DB_ENGINE DB_NAME OLD_DB_HOST OLD_DB_MIRROR OLD_DB_NAME WANT_WEB WEB_DIR"
    [ghostnode-run.sh]="" [ghostnode-watchdog.sh]="" [ghostnode-agent.py]="APP_USER ROOT_SCRIPT")
for f in "${PROGS[@]}"; do
    got=$(grep -oE '@[A-Z][A-Z_]*@' "$LX/$f" | tr -d '@' | LC_ALL=C sort -u | tr '\n' ' '); got=${got% }
    [ "$got" = "${ALLOW[$f]}" ]; t $(( $? == 0 )) "Platzhalter in $f: „$got“ (erwartet „${ALLOW[$f]}“)"
done
for k in WANT_WEB CLOUD_BACKUP_HOOK; do [ "$(grep -c "@$k@" "$LX/ghostnode-backup.sh")" = 1 ]; t $(( $? == 0 )) "Backup: @$k@ genau einmal"; done
[ "$(grep -c '@ROOT_SCRIPT@' "$LX/ghostnode-agent.py")" = 1 ] && [ "$(grep -c '@APP_USER@' "$LX/ghostnode-agent.py")" = 1 ]; t $(( $? == 0 )) "Agent: Platzhalter je genau einmal (Kopf)"
grep -q '/usr/local/sbin/ghostnode-\(cron\|backup\|run\|watchdog\|agent\)' "$MOD"; t $(( $? == 0 )) "23-cron.sh nennt die Zielpfade"
grep -q 'cat > /usr/local/sbin/ghostnode-\|<<.\?EOF2\?' "$MOD"; t $(( $? != 0 )) "23-cron.sh enthält keine Programm-Heredocs mehr"

# ---- 3. Gleichheit alt ↔ neu
if ! git -C "$REPO" cat-file -e "$OLD_REV:server/module/23-cron.sh" 2>/dev/null; then
    echo "(Git-Stand $OLD_REV nicht verfügbar, z. B. flacher Klon – Gleichheitsbeweis übersprungen)"
else
    git -C "$REPO" show "$OLD_REV:server/module/23-cron.sh" > "$T/old23.sh"
    # Nur die Schreibziele der Programme werden in den Wegwerf-Ordner gelenkt (nicht der Text in den Heredocs)
    redirect() { sed -E "s#((cat >>? )|(chmod [0-9]+ )|(gn_libexec_install [a-z.-]+ ))/usr/local/sbin/(ghostnode-[a-z]+)( <<|\$|;| )#\\1$2/sbin/\\5\\6#"; }
    mkfn() {   # mkfn OUT → $T/fn.old.sh / $T/fn.new.sh
        { awk '/^setup_cron\(\) \{/{f=1} f{print} f && /^    chmod 700 \/usr\/local\/sbin\/ghostnode-agent$/{exit}' "$T/old23.sh"; echo '}'; } | redirect x "$1" > "$T/fn.old.sh"
        { awk '/^gn_libexec_install\(\) \{/{f=1} f{print} f && /^}$/{exit}' "$MOD"
          awk '/^setup_cron\(\) \{/{f=1} f{print} f && /gn_libexec_install ghostnode-agent\.py /{exit}' "$MOD" | redirect x "$1"; echo '}'; } > "$T/fn.new.sh"
    }
    cat > "$T/run.sh" <<'EOS'
set -Eeuo pipefail
# $1 = old|new, $2 = Ausgabeordner; alle Werte kommen aus der Umgebung
MODE=$1; OUT=$2; mkdir -p "$OUT/sbin"
step() { :; }; install_quiet() { :; }; warn() { :; }; ok() { :; }; die() { echo "DIE: $*" >&2; exit 9; }; ensure_backup_recipient() { :; }
cloud_install_uploader() { :; }; cloud_migrate() { :; }; cloud_enabled_names() { :; }; cloud_rclone_install() { :; }
cloud_backup_hook() { printf '%b' "$HOOK"; }
chgrp() { :; }
chmod() { case "${2:-}" in /var/lib/*) ;; *) command chmod "$@" ;; esac; }
readlink() { printf '%s\n' "$FAKE_RS"; }
want() { if [ -n "${SENTINEL:-}" ] && [ "$BASHPID" != "$$" ]; then printf '@WANT_WEB@'; return 1; fi; [ "$1" = web ] && [ "$WANT_WEB" = 1 ]; }
install() {   # ersetzt install(1): -d tut nichts; sonst -m MODE -o U -g G QUELLE ZIEL (Besitzer nur auf echtem Server)
    local mode='' a; local -a args=()
    while [ $# -gt 0 ]; do case "$1" in -d) return 0 ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) args+=("$1"); shift ;; esac; done
    cp "${args[0]}" "${args[1]}"; command chmod "$mode" "${args[1]}"
}
GN_MOD_DIR=$MODDIR; APP_USER=${APP_USER:-ghostnode}
. "$FN"
setup_cron
EOS
    CASES=(A B C D E)
    caseenv() {   # setzt die Werte des Falls (Ausgabe: env-Zuweisungen, eine je Zeile)
        case "$1" in
            A) printf '%s\n' CONF_DIR=/etc/ghostnode WEB_DIR=/var/www/ghostnode DB_ENGINE=mariadb DB_NAME=ghostnode OLD_DB_MIRROR=1 OLD_DB_NAME=olddb OLD_DB_HOST=old.example.net \
                BACKUP_RECIPIENTS=/etc/ghostnode/backup-recipients.txt BACKUP_CONF=/etc/ghostnode/backup.conf FAKE_RS=/opt/ghostnode/server/ghostnode-root.sh WANT_WEB=1 \
                'HOOK=if true; then\n    echo "cloud"\nfi\n' ;;
            B) printf '%s\n' 'CONF_DIR=/etc/my ghost & node/$x' 'WEB_DIR=/var/www/gn site/\1&/$(id)/`x`' 'DB_ENGINE=mari adb' "DB_NAME=db'name\"q" OLD_DB_MIRROR=1 'OLD_DB_NAME=o\ld & db' \
                'OLD_DB_HOST=host ${HOME} @WEB_DIR@' 'BACKUP_RECIPIENTS=/etc/g n/rec & ip.txt' 'BACKUP_CONF=/etc/g\\n/b*.conf' 'FAKE_RS=/opt/gn dir/&/root.sh' WANT_WEB=1 \
                'HOOK=# Cloud & \\1 $HOME `id` "q" '"'"'s'"'"'\nline2 @CONF_DIR@\n\n' ;;
            C) printf '%s\n' CONF_DIR=/etc/ghostnode WEB_DIR=/var/www/ghostnode DB_ENGINE=sqlite DB_NAME=ghostnode OLD_DB_MIRROR=0 OLD_DB_NAME= OLD_DB_HOST=- \
                BACKUP_RECIPIENTS=/etc/ghostnode/rec.txt BACKUP_CONF=/etc/ghostnode/backup.conf FAKE_RS=/usr/local/bin/ghostnode WANT_WEB=0 HOOK= ;;   # ohne Webseite: kein ghostnode-cron
            D) printf '%s\n' CONF_DIR=/e WEB_DIR=/w DB_ENGINE=mariadb DB_NAME=n OLD_DB_MIRROR=1 OLD_DB_NAME=x OLD_DB_HOST=h BACKUP_RECIPIENTS=/r BACKUP_CONF=/c FAKE_RS=/s WANT_WEB=1 \
                'APP_USER=app user&1' 'HOOK=a\\\\b &&\n' ;;   # Benutzer mit Leerzeichen/&; Backslashes im Hook (als %b: „a\\b“ → „a\b“)
            E) printf '%s\n' CONF_DIR=/etc/ghostnode WEB_DIR=/var/www/ghostnode DB_ENGINE=mariadb DB_NAME=ghostnode OLD_DB_HOST=h BACKUP_RECIPIENTS=/r BACKUP_CONF=/c FAKE_RS=/s WANT_WEB=1 HOOK=x ;;   # OLD_DB_MIRROR/NAME ungesetzt → Vorgaben 0/leer
        esac
    }
    runcase() {   # runcase old|new FALL OUT
        mkfn "$3"
        local fn=$T/fn.$1.sh; local -a ev=(); local l
        while IFS= read -r l; do ev+=("$l"); done < <(caseenv "$2")
        ( cd "$T" && env -i PATH="$PATH" HOME="$T" FN="$fn" MODDIR="$ROOT_SERVER_DIR/module" "${ev[@]}" bash "$T/run.sh" "$1" "$3" > "$3.log" 2>&1 )
    }
    later() {   # spätere, gewollte Änderungen nach dem Umzug auf die alte Ausgabe anwenden – alles andere muss weiter byte-gleich sein
        [ -f "$1" ] || return 0
        python3 -I - "$1" <<'PYL'
import sys
p = sys.argv[1]; s = open(p).read()
old = "    for f in sorted(glob.glob(REQ + '/*.json'), key=lambda x: os.lstat(x).st_mtime):\n"
new = ("    def _mtime(x):   # Datei kann zwischen glob und lstat verschwinden (Web-Benutzer räumt auf) – nie den ganzen Lauf abbrechen\n"
       "        try: return os.lstat(x).st_mtime\n"
       "        except OSError: return 0\n"
       "    for f in sorted(glob.glob(REQ + '/*.json'), key=_mtime):\n")
if s.count(old) == 1: s = s.replace(old, new)
o2 = "        rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-' + act.replace(':', '-')] + cmd, t, inp)\n"
n2 = ("        # S1: läuft gerade ein anderer ghostnode-Lauf (z. B. Update), wartet der Auftrag bis zur halben Zeit auf die globale Sperre statt sofort zu scheitern\n"
      "        os.environ['GN_LOCK_WAIT'] = str(max(30, t // 2))\n"
      "        try: rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-' + act.replace(':', '-')] + cmd, t, inp)\n"
      "        finally: os.environ.pop('GN_LOCK_WAIT', None)   # Hintergrund-Läufe (Ticks) sollen bei Sperre weiter still überspringen\n")
if s.count(o2) == 1: s = s.replace(o2, n2)
open(p, 'w').write(s)
PYL
    }
    for c in "${CASES[@]}"; do
        runcase old "$c" "$T/o$c"; ro=$?; later "$T/o$c/sbin/ghostnode-agent"; runcase new "$c" "$T/n$c"; rn=$?
        t $(( ro == 0 && rn == 0 )) "Fall $c: alte und neue setup_cron laufen durch (alt rc=$ro: $(head -c 200 "$T/o$c.log"); neu rc=$rn: $(head -c 300 "$T/n$c.log"))"
        n=0
        for f in ghostnode-cron ghostnode-backup ghostnode-run ghostnode-watchdog ghostnode-agent; do
            if [ -e "$T/o$c/sbin/$f" ] || [ -e "$T/n$c/sbin/$f" ]; then
                cmp -s "$T/o$c/sbin/$f" "$T/n$c/sbin/$f"; t $(( $? == 0 )) "Fall $c: $f byte-gleich (alt ↔ neu)"
                [ "$(stat -c %a "$T/o$c/sbin/$f")" = "$(stat -c %a "$T/n$c/sbin/$f")" ]; t $(( $? == 0 )) "Fall $c: $f gleiche Rechte ($(stat -c %a "$T/o$c/sbin/$f" 2>/dev/null) ↔ $(stat -c %a "$T/n$c/sbin/$f" 2>/dev/null))"
                n=$((n + 1))
            fi
        done
        [ "$c" = C ] && { [ ! -e "$T/oC/sbin/ghostnode-cron" ] && [ ! -e "$T/nC/sbin/ghostnode-cron" ]; t $(( $? == 0 )) "Fall C: ohne Webseite keine ghostnode-cron (alt wie neu)"; }
        echo "  Fall $c: $n Dateien verglichen"
    done
    # alte Ausgabe mit Platzhalter-Werten == libexec-Dateien (Beleg, dass nichts außer den Platzhaltern geändert wurde)
    mkfn "$T/oS"
    ( cd "$T" && env -i PATH="$PATH" HOME="$T" FN="$T/fn.old.sh" MODDIR="$ROOT_SERVER_DIR/module" SENTINEL=1 \
        CONF_DIR=@CONF_DIR@ WEB_DIR=@WEB_DIR@ DB_ENGINE=@DB_ENGINE@ DB_NAME=@DB_NAME@ OLD_DB_MIRROR=@OLD_DB_MIRROR@ OLD_DB_NAME=@OLD_DB_NAME@ OLD_DB_HOST=@OLD_DB_HOST@ \
        BACKUP_RECIPIENTS=@BACKUP_RECIPIENTS@ BACKUP_CONF=@BACKUP_CONF@ APP_USER=@APP_USER@ FAKE_RS=@ROOT_SCRIPT@ WANT_WEB=1 HOOK=@CLOUD_BACKUP_HOOK@ \
        bash "$T/run.sh" old "$T/oS" > "$T/oS.log" 2>&1 ); rs=$?; later "$T/oS/sbin/ghostnode-agent"; t $(( rs == 0 )) "Platzhalter-Lauf der alten setup_cron $(head -c 200 "$T/oS.log")"
    for f in cron.sh backup.sh run.sh watchdog.sh agent.py; do
        cmp -s "$T/oS/sbin/ghostnode-${f%.*}" "$LX/ghostnode-$f"; t $(( $? == 0 )) "libexec/ghostnode-$f == alte Heredoc-Ausgabe mit Platzhaltern"
    done
fi
echo "libexec_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
