#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-zugang“ (Notzugang: gespeicherte Zugänge anzeigen) in server/ghostnode-root.sh – nur Platzhalter-Werte.
# Ein echtes Terminal liefert „script“ (util-linux); die SSH-Prüfung wird über einen Platzhalter für sshd -T gesteuert.
# Aufruf: bash tools/tests/zugang_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=${KEEP_T:-$(mktemp -d)}; [ -n "${KEEP_T:-}" ] || trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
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
chmod +x "$T/bin/sshd" "$T/bin/logger"
printf 'Mailcow-Verwaltung https://mail.example.org/admin\nBenutzer: admin\nPasswort: MailcowGeheim123\n' > "$T/etc/mailcow-admin.txt"
printf '# Übersicht\nDatenbank: geheim\n' > "$T/etc/zugaenge.txt"
cat > "$T/run.sh" <<EOF
set -uo pipefail
export PATH="$T/bin:\$PATH"
CONF_DIR=$T/etc; AUTO_RUN=0; WANT="web voice"; want() { [[ " \$WANT " == *" \$1 "* ]]; }
die() { echo "DIE \$*"; exit 1; }; ok() { :; }; warn() { :; }
id() { if [ "\${1:-}" = -u ]; then echo "\${MOCK_UID:-0}"; else command id "\$@"; fi; }
DB_ENGINE=mariadb; DB_NAME=ghostnode; DB_USER=ghostnode; DB_PASS=WebDbGeheim456; MUMBLE_SUPW=MumbleGeheim789; VOICE_HOST=voice.example.org; DOMAIN=example.org
MCOW_ADMIN_FILE=$T/etc/mailcow-admin.txt; MSTDN_ADMIN_FILE=$T/etc/none; PEL_ADMIN_FILE=$T/etc/none; CRED=$T/etc/zugaenge.txt; SYL_SECRETS=$T/etc/none; SYL_CONF=$T/etc/none
eval "\$(sed -n '/^ssh_key_only_session() {/,/^}/p' "$SCRIPT")"
eval "\$(sed -n '/^# >>> gn-zugang/,/^# <<< gn-zugang/p' "$SCRIPT")"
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

# Hauptskript: Befehl, Parser, Vervollständigung; sylvan zugang nutzt dieselbe Sperre
grep -q 'zugang|zugaenge|notzugang) \[ -f "$CONF" \]' "$SCRIPT" && grep -q 'sylvan|sylvanclub|woltlab|forum|zugang|zugaenge|notzugang) continue' "$SCRIPT" && grep -q 'fdroid sylvan zugang install cli' "$SCRIPT"
t $(( $? == 0 )) "Hauptskript: Befehl, Parser, Vervollständigung"
grep -A2 '^syl_zugang()' "$SCRIPT" | grep -q 'zug_gate'; t $(( $? == 0 )) "ghostnode sylvan zugang nutzt dieselbe SSH-Sperre"

echo; [ "$FAILN" = 0 ] && echo "zugang_root_test: $PASS ok, 0 Fehler" || { echo "zugang_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
