#!/usr/bin/env bash
# „… | grep -q“ unter pipefail: grep endet beim ersten Treffer, der Schreiber bekommt SIGPIPE, die Kette gilt als gescheitert – zufällig
# „kein Treffer“ (z. B. „ufw inaktiv“). Darum im Root-Script „grep … >/dev/null“ (GNU grep liest die Eingabe dann zu Ende).
# Nur Attrappen. Aufruf: bash tools/tests/pipefail_root_test.sh   (läuft auch mit tools/tests/server_root_test.sh)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

# erlaubt bleiben nur Schreiber mit einer kurzen Zeile (head -1, curl-Zustandsabfrage, eine psql-Zahl) und Container-Prüfungen ohne pipefail
FUNDE=$(awk '
    /^[[:space:]]*#/ { vor = ""; next }
    { zeile = vor $0; if ($0 ~ /[^|]\|[[:space:]]*\\?$/) { vor = zeile " "; next } vor = "" }
    zeile ~ /[^|>]\|[[:space:]\\]*grep -[a-zA-Z]*q/ && zeile !~ /CMD-SHELL|psql -U|curl |head -(n )?1 / && zeile !~ /(^|[[:space:]])#.*\|[[:space:]]*grep/ { print zeile }
' "$ROOT_SERVER_DIR"/ghostnode-root.sh "$ROOT_SERVER_DIR"/module/*.sh)
[ -z "$FUNDE" ]; t $(( $? == 0 )) "keine „| grep -q“ hinter längeren Ausgaben: $(head -n 5 <<<"$FUNDE")"

# Gegenprobe mit sehr langer Ausgabe: Treffer in der ersten Zeile
lang() { echo "$1"; seq 1 200000; }
ufw() { lang "Status: active"; }
eval "$(grep -m1 '^lip_ufw_active() {' "$RSRC")"
n=0; for i in 1 2 3 4 5; do lip_ufw_active && n=$((n + 1)); done; [ "$n" = 5 ]; t $(( $? == 0 )) "lip_ufw_active: auch bei langer Ausgabe „aktiv“ ($n/5)"
dns_zones() { lang a.example; }
eval "$(grep -m1 '^dns_has_zone() {' "$RSRC")"
dns_has_zone a.example; t $(( $? == 0 )) "dns_has_zone: Treffer in der ersten Zeile"
! dns_has_zone b.example; t $(( $? == 0 )) "… ohne Treffer weiter „nein“"

echo "pipefail_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
