#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für „ghostnode admin-geraet neu|liste|sperren“ (Block „gn-admindev“ in server/ghostnode-root.sh) – nur Mocks: keine Webseite
# (tools/admin-devices.php ist ein Platzhalter), keine echten Konten, kein qrencode. Aufruf: bash tools/tests/admindev_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -q -- "$2" "$1"; t $(( $? == 0 )) "$3"; }
hasnt() { grep -q -- "$2" "$1"; t $(( $? != 0 )) "$3"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Hilfe, Vervollständigung, Aufruf, Optionen
has "$RSRC" '^  admin-geraet \[neu \[@konto\] \[handy|uhr\]' "Hilfe: admin-geraet"
has "$RSRC" 'fdroid sylvan zugang install cli help admin-geraet"' "Vervollständigung: Befehl"
has "$RSRC" 'compgen -W "neu liste sperren"' "Vervollständigung: Unterbefehle"
has "$RSRC" '    admin-geraet|admin-geraete|admin-device) .*cmd_admin_geraet ;;' "Aufruf: cmd_admin_geraet"
has "$RSRC" '\[ "$CMD" = admin-geraet \] && continue' "Optionen: --name=/--tage=/handy|uhr durchgelassen"
# root-Prüfung gilt für alle Befehle (vor dem Aufruf)
n_root=$(grep -n '^\[ "$(id -u)" = 0 \] || die "Bitte als root' "$RSRC" | head -1 | cut -d: -f1)
n_call=$(grep -n '    admin-geraet|admin-geraete|admin-device)' "$RSRC" | head -1 | cut -d: -f1)
t $(( n_root > 0 && n_call > n_root )) "nur root (Prüfung vor dem Aufruf)"

# Agent: Netz (rx/tx + Rate) für die Übersicht der App
has "$RSRC" "^    out\['net'\] = net_stat(now)" "Agent: status.json enthält net"
sed -n '/^def net_stat(now):/,/^    return out$/p' "$RSRC" > "$T/net.py"
python3 -I -c 'import sys, time, os
S = sys.argv[1]
exec(open(sys.argv[2]).read())
a = net_stat(100); b = net_stat(160)
ok = a is not None and isinstance(a["rx"], int) and a["rx_bps"] is None and b["rx_bps"] is not None and b["rx_bps"] >= 0
sys.exit(0 if ok else 1)' "$T" "$T/net.py"; t $(( $? == 0 )) "Agent: net_stat liefert Bytes und (ab dem 2. Lauf) Rate"

# ---- Block laden
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }   # wie das echte die: bricht ab (run läuft in einer Unter-Shell)
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/admin-devices.php"
eval "$(root_block admindev)"
declare -F cmd_admin_geraet admdev_web_tool admdev_get >/dev/null; t $(( $? == 0 )) "gn-admindev-Block gefunden"

# Webseite als Platzhalter: Argumente mitschreiben, Antwort aus $T/resp.json
runuser() { shift 3; "$@"; }
php() { shift; printf '%s\n' "$*" >> "$T/calls"; cat "$T/resp.json"; }
reset() { rm -f "$T/calls" "$T/qr"; : > "$OUT"; }
run() { ARGS=("$@"); ( cmd_admin_geraet ) > "$T/stdout" 2>&1; }

echo '{"ok":true,"code":"ABCD-EFGH-JK23","uri":"gnadmin://pair?v=1&code=ABCDEFGHJK23&site=https%3A%2F%2Fgn.example","device":"gnd_0123456789abcdef01234567","valid_until":1,"account":"mia","kind":"watch","scopes":["read","panic","confirm"],"expires":2}' > "$T/resp.json"
# ohne qrencode
reset; PATH_SAVE=$PATH; command() { if [ "$1" = -v ] && [ "$2" = qrencode ]; then return 1; fi; builtin command "$@"; }
run neu @mia uhr --tage=30; rc=$?
t $(( rc == 0 )) "neu: Rückgabe 0"
has "$T/calls" '^neu mia --art=uhr --tage=30$' "neu: Konto ohne @, Art uhr, Optionen an die Webseite"
has "$T/stdout" 'Einmal-Code: ABCD-EFGH-JK23' "neu: Code im Terminal"
has "$T/stdout" 'apt-get install qrencode' "neu ohne qrencode: Hinweis statt QR"
has "$OUT" 'OK Admin-Gerät (uhr) für @mia vorbereitet – Freigaben: read,panic,confirm' "neu: Konto + Freigaben gemeldet"
# mit qrencode
reset; command() { if [ "$1" = -v ] && [ "$2" = qrencode ]; then return 0; fi; builtin command "$@"; }
qrencode() { printf '%s\n' "$*" > "$T/qr"; }
run neu mia; has "$T/qr" '^-t ANSIUTF8 gnadmin://pair?v=1&code=ABCDEFGHJK23' "neu mit qrencode: QR-Code im Terminal"
has "$T/calls" '^neu mia --art=handy$' "neu: Vorgabe Handy"
unset -f command qrencode
# Fehler der Webseite
echo '{"error":"Für dieses Konto geht das nicht (Admin-Recht entzogen)."}' > "$T/resp.json"
reset; run neu mia; rc=$?
t $(( rc != 0 )) "neu: Fehler → Rückgabe ≠ 0"; has "$OUT" 'DIE Admin-Gerät: Für dieses Konto geht das nicht' "neu: Meldung der Webseite"
echo 'kaputt' > "$T/resp.json"
reset; run neu mia; has "$OUT" 'DIE Admin-Gerät: Webseite nicht erreichbar' "neu: unerwartete Antwort → abgebrochen"
reset; run neu 'mi;a$(id)'; has "$OUT" 'DIE Ungültiger Kontoname' "neu: Kontoname geprüft"; t "$([ -e "$T/calls" ] && echo 0 || echo 1)" "neu: ungültiger Name → Webseite nicht gefragt"
reset; run neu mia --boese; has "$OUT" 'DIE Unbekannte Option: --boese' "neu: unbekannte Option abgelehnt"
reset; run neu < /dev/null; has "$OUT" 'DIE Aufruf: ghostnode admin-geraet neu @konto' "neu ohne Konto und ohne Terminal: Hinweis"
# liste
echo '{"devices":[{"id":"gnd_0123456789abcdef01234567","kind":"watch","owner":"mia","state":"aktiv","last_used":0,"expires":1893456000,"scopes":["read","panic"]}]}' > "$T/resp.json"
reset; run liste; has "$T/stdout" 'gnd_0123456789abcdef01234567 Uhr    @mia' "liste: Geräte als Tabelle"; has "$T/calls" '^liste$' "liste: alle"
reset; run liste @mia; has "$T/calls" '^liste mia$' "liste @konto"
# sperren
echo '{"ok":true,"device":"gnd_0123456789abcdef01234567"}' > "$T/resp.json"
reset; run sperren gnd_0123456789abcdef01234567; has "$T/calls" '^sperren gnd_0123456789abcdef01234567$' "sperren: an die Webseite"; has "$OUT" 'OK Gerät gnd_0123456789abcdef01234567 gesperrt' "sperren: bestätigt"
reset; run sperren 'gnd_x;rm'; has "$OUT" 'DIE Aufruf: ghostnode admin-geraet sperren gnd_' "sperren: Kennung geprüft"; t "$([ -e "$T/calls" ] && echo 0 || echo 1)" "sperren: ungültig → Webseite nicht gefragt"
# ohne Webseite
WANT="bot"; reset; run liste; has "$OUT" 'DIE Die Webseite läuft nicht auf diesem Server' "ohne Webseiten-Rolle: abgelehnt"
WANT="web"; rm -f "$WEB_DIR/tools/admin-devices.php"; reset; run liste; has "$OUT" 'DIE tools/admin-devices.php fehlt' "ohne CLI-Datei: Hinweis auf update"

echo "admindev_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" -eq 0 ]
