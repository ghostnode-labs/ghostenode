#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen/Funktionen werden vom eval-geladenen Quelltext benutzt
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Sicherheits-Kernfunktionen von server/ghostnode-root.sh (siehe server/ARCHITEKTUR.md, Abschnitt 5):
#   S5 ERR-Trap ohne Befehlstext · S2 Konfiguration nur aus sicheren Dateien · S3 Geheimnisse nicht exportiert
#   S1 globale Sperre · S4 NodeSource-Schlüssel mit festem Fingerabdruck · S6 Zustand von install/update
# Keine echten Dienste: alles unter einem Temp-Ordner, Funktionen aus dem Quelltext (root_func), externe Befehle als Platzhalter.
# Aufruf: bash tools/tests/kern_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
tz() { t $(( $1 == 0 )) "$2"; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { if grep -qF -- "$2" "$1"; then t 1 "$3"; else t 0 "$3 (fehlt: „$2“ in $(head -c 400 "$1"))"; fi; }
hasnt() { if grep -qF -- "$2" "$1"; then t 0 "$3 (unerwartet: „$2“)"; else t 1 "$3"; fi; }

# ---- S5: ERR-Trap zeigt Datei:Zeile + Funktion, nie den Befehl (der könnte ein Passwort enthalten)
hasnt "$RSRC" 'BASH_COMMAND' "S5: \$BASH_COMMAND kommt im Root-Script nicht mehr vor"
grep -q "^trap 'gn_err_trap \"\$LINENO\"' ERR\$" "$SCRIPT"; tz $? "S5: ERR-Trap ruft gn_err_trap mit der Zeile auf"
mkdir -p "$T/s5"
printf '%s\n' 'modfn() { local pw=GEHEIM-s5-123; false "--password=$pw"; }' > "$T/s5/99-test.sh"
{ echo 'set -Eeuo pipefail'; echo 'c_err=; c_0='; root_func gn_err_trap; echo "trap 'gn_err_trap \"\$LINENO\"' ERR"
  echo ". \"$T/s5/99-test.sh\""; echo 'aussen() { modfn; }'; echo 'aussen'; } > "$T/s5/main.sh"
bash "$T/s5/main.sh" > "$T/s5/out" 2>&1; t $(( $? != 0 )) "S5: Fehler bricht weiter ab"
hasnt "$T/s5/out" "GEHEIM-s5-123" "S5: Geheimnis aus dem Befehl erscheint nicht"
has "$T/s5/out" "Abbruch in 99-test.sh:1" "S5: Modul-Datei und Zeile genannt"
has "$T/s5/out" "Funktion modfn ← aussen" "S5: Funktion und Aufrufer genannt"
{ echo 'set -Eeuo pipefail'; echo 'c_err=; c_0='; root_func gn_err_trap; echo "trap 'gn_err_trap \"\$LINENO\"' ERR"; echo 'x=1'; echo 'false "GEHEIM-oben"'; } > "$T/s5/top.sh"
bash "$T/s5/top.sh" > "$T/s5/out2" 2>&1; L=$(grep -n '^false "GEHEIM-oben"$' "$T/s5/top.sh" | cut -d: -f1)
has "$T/s5/out2" "Abbruch in top.sh:$L (Funktion main)" "S5: Fehler außerhalb einer Funktion → Einstieg:Zeile (main)"
hasnt "$T/s5/out2" "GEHEIM-oben" "S5: auch dort kein Befehlstext"

echo "kern_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
