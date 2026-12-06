#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-zugang“ (Notzugang: gespeicherte Zugänge anzeigen) in server/ghostnode-root.sh – nur Platzhalter-Werte.
# Ein echtes Terminal liefert „script“ (util-linux); die SSH-Prüfung wird über einen Platzhalter für sshd -T gesteuert.
# Aufruf: bash tools/tests/zugang_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=${KEEP_T:-$(mktemp -d)}; [ -n "${KEEP_T:-}" ] || trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
command -v script >/dev/null || { echo "zugang_root_test: übersprungen (script fehlt)"; exit 0; }

# Laufumgebung: Block + echte ssh_key_only_session aus dem Skript, sshd/logger/id als Platzhalter
mkdir -p "$T/bin" "$T/etc"
cat > "$T/bin/sshd" <<'EOF'
#!/bin/sh
[ "$1" = -T ] || exit 1
if [ "${MOCK_SSH_PW:-no}" = yes ]; then echo "passwordauthentication yes"; else echo "passwordauthentication no"; fi
echo "kbdinteractiveauthentication no"
EOF
printf '#!/bin/sh\necho "$*" >> "%s/syslog"\n' "$T" > "$T/bin/logger"
cat > "$T/bin/mysql" <<MYSQL
#!/bin/sh
echo "ARGS \$*" >> "$T/mysql.log"
case "\$*" in *PROCESSLIST*) echo 41; echo 42; exit 0 ;; esac
[ -t 0 ] || cat >> "$T/mysql.in"
exit 0
MYSQL
printf '#!/bin/sh\necho "$*" >> "%s/systemctl.log"\n' "$T" > "$T/bin/systemctl"
chmod +x "$T/bin/sshd" "$T/bin/logger" "$T/bin/mysql" "$T/bin/systemctl"
printf 'Mailcow-Verwaltung https://mail.example.org/admin\nBenutzer: admin\nPasswort: MailcowGeheim123\n' > "$T/etc/mailcow-admin.txt"
printf '# Übersicht\nDatenbank: geheim\n' > "$T/etc/zugaenge.txt"
cat > "$T/run.sh" <<EOF
set -uo pipefail
export PATH="$T/bin:\$PATH"
CONF_DIR=$T/etc; AUTO_RUN=0; WANT="web voice"; want() { [[ " \$WANT " == *" \$1 "* ]]; }
die() { echo "DIE \$*"; exit 1; }; ok() { :; }; warn() { :; }
id() { if [ "\${1:-}" = -u ]; then echo "\${MOCK_UID:-0}"; else command id "\$@"; fi; }
DB_ENGINE=mariadb; DB_NAME=ghostnode; DB_USER=ghostnode; DB_PASS=WebDbGeheim456; MUMBLE_SUPW=MumbleGeheim789; VOICE_HOST=voice.example.org; DOMAIN=example.org
ZUG_DBR_STATE=$T/etc/db-notroot.until; ZUG_DBR_UNIT_DIR=$T/units; rand() { head -c 300 /dev/urandom | LC_ALL=C tr -dc A-Za-z0-9 | head -c "\${1:-32}"; }
MCOW_ADMIN_FILE=$T/etc/mailcow-admin.txt; MSTDN_ADMIN_FILE=$T/etc/none; PEL_ADMIN_FILE=$T/etc/none; CRED=$T/etc/zugaenge.txt; SYL_SECRETS=$T/etc/none; SYL_CONF=$T/etc/none
eval "\$(sed -n '/^ssh_key_only_session() {/,/^}/p' "$RSRC")"
eval "\$(sed -n '/^# >>> gn-zugang/,/^# <<< gn-zugang/p' "$RSRC")"
ARGS=("\$@"); cmd_zugang
EOF
run() { local out=$1 arg=$2; shift 2; script -qec "env $* bash $T/run.sh $arg" /dev/null > "$out" 2>&1 < /dev/null; }

# Liste: nur Vorhandenes, nie ein Passwort
run "$T/l.txt" "" SSH_CONNECTION=203.0.113.9
has "$T/l.txt" 'webseite-db' && has "$T/l.txt" 'mailcow' && has "$T/l.txt" 'mumble' && has "$T/l.txt" 'alle' && ! has "$T/l.txt" 'mastodon ' && ! has "$T/l.txt" 'pelican '
t $(( $? == 0 )) "Liste: nur Dienste, die es hier gibt"
! grep -q 'Geheim' "$T/l.txt"; t $(( $? == 0 )) "Liste zeigt keine Passwörter"

# Erlaubt: root, Terminal, SSH-Sitzung, Passwörter am SSH-Server aus
: > "$T/syslog"; run "$T/a.txt" "webseite-db" SSH_CONNECTION=203.0.113.9
grep -q 'Passwort: WebDbGeheim456' "$T/a.txt"; t $(( $? == 0 )) "Schlüssel-Sitzung: Zugang wird angezeigt"
has "$T/syslog" 'Notzugang „webseite-db“ angezeigt' && ! grep -q Geheim "$T/syslog"; t $(( $? == 0 )) "Systemprotokoll: dass angezeigt wurde – ohne Passwort"
run "$T/m.txt" "mailcow" SSH_CONNECTION=203.0.113.9; grep -q 'Passwort: MailcowGeheim123' "$T/m.txt"; t $(( $? == 0 )) "Mailcow-Zugang aus der 0600-Datei"

# Gesperrt: SSH-Passwörter an
run "$T/p.txt" "webseite-db" SSH_CONNECTION=203.0.113.9 MOCK_SSH_PW=yes
has "$T/p.txt" 'DIE Notzugang gesperrt: nur in einer SSH-Sitzung, wenn der SSH-Server keine Passwörter annimmt' && ! grep -q Geheim "$T/p.txt"; t $(( $? == 0 )) "SSH-Passwörter an → gesperrt, nichts angezeigt"
# Gesperrt: keine SSH-Sitzung (z. B. Konsole/Agent)
run "$T/c.txt" "webseite-db" SSH_CONNECTION= SSH_CLIENT=
has "$T/c.txt" 'DIE Notzugang gesperrt' && ! grep -q Geheim "$T/c.txt"; t $(( $? == 0 )) "ohne SSH-Sitzung → gesperrt"
# Gesperrt: nicht root
run "$T/u.txt" "webseite-db" SSH_CONNECTION=203.0.113.9 MOCK_UID=1000
has "$T/u.txt" 'DIE Notzugang gesperrt: nur als root'; t $(( $? == 0 )) "nicht root → gesperrt"
# Gesperrt: kein Terminal (Pipe)
SSH_CONNECTION=203.0.113.9 bash "$T/run.sh" webseite-db < /dev/null > "$T/n.txt" 2>&1
has "$T/n.txt" 'DIE Notzugang gesperrt: nur direkt im Terminal' && ! grep -q Geheim "$T/n.txt"; t $(( $? == 0 )) "ohne Terminal → gesperrt"
# Unbekannt / nicht vorhanden
run "$T/x.txt" "mastodon" SSH_CONNECTION=203.0.113.9
has "$T/x.txt" 'DIE Unbekannt oder hier nicht vorhanden: mastodon'; t $(( $? == 0 )) "nicht vorhandener Dienst → klare Meldung"

# ---- Datenbank-Root auf Zeit
: > "$T/mysql.log"; : > "$T/mysql.in"; : > "$T/systemctl.log"
run "$T/d0.txt" "datenbank" SSH_CONNECTION=203.0.113.9 MOCK_SSH_PW=yes
! grep -q 'CREATE USER' "$T/mysql.in" && [ ! -e "$T/units/ghostnode-db-notroot-off.timer" ]; t $(( $? == 0 )) "Datenbank-Root: ohne SSH-Schlüssel-Sitzung wird nichts angelegt"
run "$T/d1.txt" "datenbank" SSH_CONNECTION=203.0.113.9
PW=$(tr -d '\r' < "$T/d1.txt" | sed -n 's/^ *Passwort: \([A-Za-z0-9]*\).*/\1/p' | head -1)
[ "${#PW}" = 32 ] && grep -q "gn_notroot" "$T/d1.txt" && grep -q 'gilt bis' "$T/d1.txt"; t $(( $? == 0 )) "Datenbank-Root: Passwort (32 Zeichen) einmal im Terminal, mit Ablaufzeit"
grep -qF "CREATE USER 'gn_notroot'@'localhost' IDENTIFIED BY '$PW' WITH MAX_USER_CONNECTIONS 5;" "$T/mysql.in" && grep -qF "CREATE USER 'gn_notroot'@'127.0.0.1'" "$T/mysql.in" \
  && grep -qF "GRANT ALL PRIVILEGES ON *.* TO 'gn_notroot'@'localhost';" "$T/mysql.in" && ! grep -qi "GRANT OPTION\|@'%'" "$T/mysql.in"
t $(( $? == 0 )) "Datenbank-Root: alle Rechte, aber ohne GRANT OPTION, nur localhost/127.0.0.1, höchstens 5 Verbindungen"
[ -n "$PW" ] && ! grep -qF "$PW" "$T/mysql.log" "$T/syslog" "$T/systemctl.log"; t $(( $? == 0 )) "Passwort nie auf einer Befehlszeile oder im Protokoll"
TM=$T/units/ghostnode-db-notroot-off.timer
has "$TM" '^OnCalendar=[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]{8} UTC$' && has "$TM" '^Persistent=true$' && has "$T/units/ghostnode-db-notroot-off.service" 'ExecStart=.* zugang datenbank aus --zeit$' && has "$T/systemctl.log" 'enable --now ghostnode-db-notroot-off.timer'
t $(( $? == 0 )) "Abschalt-Timer: feste Uhrzeit, übersteht Neustarts (Persistent), ruft „zugang datenbank aus“"
U=$(cat "$T/etc/db-notroot.until" 2>/dev/null || echo 0); N=$(date +%s); [ $((U - N)) -ge 1780 ] && [ $((U - N)) -le 1800 ]; t $(( $? == 0 )) "gilt 30 Minuten"
run "$T/l2.txt" "" SSH_CONNECTION=203.0.113.9; grep -q 'AKTIV bis' "$T/l2.txt"; t $(( $? == 0 )) "Liste zeigt: aktiv bis …"
# Abschalten durch den Timer: ohne Terminal, ohne SSH
: > "$T/mysql.log"; bash "$T/run.sh" datenbank aus --zeit < /dev/null > "$T/off.txt" 2>&1
grep -q 'KILL CONNECTION 41' "$T/mysql.log" && grep -q 'KILL CONNECTION 42' "$T/mysql.log" && grep -qF "DROP USER IF EXISTS 'gn_notroot'@'localhost', 'gn_notroot'@'127.0.0.1'" "$T/mysql.log" \
  && [ ! -e "$TM" ] && [ ! -e "$T/etc/db-notroot.until" ] && has "$T/syslog" 'abgeschaltet \(Zeit abgelaufen\)'
t $(( $? == 0 )) "Timer: Sitzungen beendet, Benutzer gelöscht, Timer + Zustand weg (auch ohne Terminal)"
# abgelaufen, Timer verpasst → nächster Aufruf räumt auf
echo $(( $(date +%s) - 5 )) > "$T/etc/db-notroot.until"; : > "$T/mysql.log"
run "$T/l3.txt" "" SSH_CONNECTION=203.0.113.9
grep -qF "DROP USER IF EXISTS 'gn_notroot'" "$T/mysql.log" && [ ! -e "$T/etc/db-notroot.until" ]; t $(( $? == 0 )) "abgelaufen ohne Timer → beim nächsten Aufruf gelöscht"
grep -qF '( zug_dbr_cleanup ) || true' "$RSRC"; t $(( $? == 0 )) "ghostnode update räumt abgelaufenen Datenbank-Root auf"

# Hauptskript: Befehl, Parser, Vervollständigung; sylvan zugang nutzt dieselbe Sperre
grep -q 'zugang|zugaenge|notzugang) \[ -f "$CONF" \]' "$RSRC" && grep -q 'sylvan|sylvanclub|woltlab|forum|zugang|zugaenge|notzugang) continue' "$RSRC" && root_grep -q 'fdroid sylvan zugang install cli'
t $(( $? == 0 )) "Hauptskript: Befehl, Parser, Vervollständigung"
root_grep -A2 '^syl_zugang()' | grep -q 'zug_gate'; t $(( $? == 0 )) "ghostnode sylvan zugang nutzt dieselbe SSH-Sperre"

echo; [ "$FAILN" = 0 ] && echo "zugang_root_test: $PASS ok, 0 Fehler" || { echo "zugang_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
