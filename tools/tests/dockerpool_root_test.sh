#!/usr/bin/env bash
# Tests für pel_docker_pools (server/module/30-pelican.sh): Docker-Adressbereich für automatisch angelegte Netze – nur Wegwerf-Dateien, nie /etc.
# Aufruf: bash tools/tests/dockerpool_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
OUT=$T/out; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
eval "$(root_func pel_docker_pools)"
declare -F pel_docker_pools >/dev/null; t $(( $? == 0 )) "pel_docker_pools gefunden"
GN_DOCKER_POOL=172.24.0.0/14; GN_DOCKER_POOL2=172.17.0.0/16; GN_DOCKER_DAEMON=$T/docker/daemon.json
pool() { python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d["default-address-pools"][0]["base"], d["default-address-pools"][0]["size"])' "$GN_DOCKER_DAEMON"; }

: > "$OUT"; pel_docker_pools; [ "$(pool)" = "172.24.0.0/14 24" ]; t $(( $? == 0 )) "ohne daemon.json: Datei mit Adressbereich angelegt"
grep -q "nächsten Docker-Neustart" "$OUT"; t $(( $? == 0 )) "Hinweis: gilt ab dem nächsten Docker-Neustart"
[ "$(stat -c %a "$GN_DOCKER_DAEMON")" = 644 ]; t $(( $? == 0 )) "Rechte 0644"

printf '{"log-driver":"journald","live-restore":true}\n' > "$GN_DOCKER_DAEMON"; : > "$OUT"; pel_docker_pools
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["log-driver"]=="journald" and d["live-restore"] is True and d["default-address-pools"][0]["base"]=="172.24.0.0/14" else 1)' "$GN_DOCKER_DAEMON"
t $(( $? == 0 )) "vorhandene Einstellungen bleiben erhalten, Bereich kommt dazu"

printf '{"default-address-pools":[{"base":"10.200.0.0/16","size":24}]}\n' > "$GN_DOCKER_DAEMON"; : > "$OUT"; pel_docker_pools
[ "$(pool)" = "10.200.0.0/16 24" ] && grep -q "bleibt" "$OUT"; t $(( $? == 0 )) "eigener Bereich der Besitzerin wird nicht überschrieben"

beide() { python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(" ".join(p["base"]+"/"+str(p["size"]) for p in d["default-address-pools"]))' "$GN_DOCKER_DAEMON"; }
printf '{"log-driver":"journald","default-address-pools":[{"base":"172.24.0.0/14","size":24}]}\n' > "$GN_DOCKER_DAEMON"; : > "$OUT"; pel_docker_pools
[ "$(beide)" = "172.24.0.0/14/24 172.17.0.0/16/24" ] && grep -q journald "$GN_DOCKER_DAEMON"; t $(( $? == 0 )) "früherer Einzelbereich: zweiter Bereich kommt dazu (sonst startet Docker mit alten /16-Netzen nicht)"
cp "$GN_DOCKER_DAEMON" "$T/vorher"; : > "$OUT"; pel_docker_pools; cmp -s "$T/vorher" "$GN_DOCKER_DAEMON" && grep -q '^OK' "$OUT"; t $(( $? == 0 )) "zweiter Lauf ändert nichts"
eval "$(root_func pel_docker_lebt)"; HAS_SYSTEMD=1; LAEUFT=0; is_active() { [ "$LAEUFT" = 1 ]; }; systemctl() { :; }; journalctl() { echo 'failed to start daemon: Error initializing network controller'; }
: > "$OUT"; pel_docker_lebt; [ $? = 1 ] && grep -q '^WARN Docker startet nicht: failed to start daemon: Error init' "$OUT"; t $(( $? == 0 )) "Docker startet nicht: eine klare Meldung mit Grund"
LAEUFT=1; : > "$OUT"; pel_docker_lebt && [ ! -s "$OUT" ]; t $(( $? == 0 )) "Docker läuft: still"

printf '{kaputt' > "$GN_DOCKER_DAEMON"; : > "$OUT"; pel_docker_pools; rc=$?
[ "$(cat "$GN_DOCKER_DAEMON")" = '{kaputt' ] && grep -q "^WARN" "$OUT" && [ "$rc" = 0 ]; t $(( $? == 0 )) "kaputtes JSON: nicht verändert, Warnung, kein Abbruch"

printf '[1,2]' > "$GN_DOCKER_DAEMON"; : > "$OUT"; pel_docker_pools
[ "$(cat "$GN_DOCKER_DAEMON")" = '[1,2]' ] && grep -q "^WARN" "$OUT"; t $(( $? == 0 )) "JSON ohne Objekt: nicht verändert"

: > "$GN_DOCKER_DAEMON"; : > "$OUT"; pel_docker_pools; [ "$(pool)" = "172.24.0.0/14 24" ]; t $(( $? == 0 )) "leere daemon.json: Bereich gesetzt"

# Bereich überlappt keine festen Netze (Mailcow 172.22.1.0/24, Wings 172.18.0.0/16, Nextcloud 172.30.120–122, Postfach 10.95.25.0/28)
python3 - "$GN_DOCKER_POOL" <<'PY'; t $(( $? == 0 )) "Bereich überlappt keine festen Netze"
import ipaddress, sys
p = ipaddress.ip_network(sys.argv[1])
fixed = ['172.22.1.0/24', '172.18.0.0/16', '172.30.120.0/24', '172.30.121.0/24', '172.30.122.0/24', '10.95.25.0/28', '172.17.0.0/16']   # 172.17 = GN_DOCKER_POOL2
sys.exit(1 if any(p.overlaps(ipaddress.ip_network(f)) for f in fixed) else 0)
PY
grep -q 'GN_DOCKER_POOL=${GN_DOCKER_POOL:-172.24.0.0/14}' "$(root_src_file)" 2>/dev/null || grep -rq 'GN_DOCKER_POOL=${GN_DOCKER_POOL:-172.24.0.0/14}' "$HERE/../../server/module/30-pelican.sh"; t $(( $? == 0 )) "Script nutzt den geprüften Bereich"

echo "dockerpool_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
