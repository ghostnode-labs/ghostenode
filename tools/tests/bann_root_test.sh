#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für 9.6 „GhostNode-Bann → Mastodon“ (Block „gn-bann“ in server/ghostnode-root.sh) – nur Mocks: keine Webseite, kein Mastodon,
# keine echten Konten. Die Webseite (tools/bans.php) und die Mastodon-Hooks sind kleine Platzhalter. Aufruf: bash tools/tests/bann_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
no() { local f; for f in "$@"; do [ -e "$f" ] && { echo 0; return; }; done; echo 1; }   # 1 = keine der Dateien da
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Block
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/bans.php"; DOMAIN=gn.example
eval "$(sed -n '/^# >>> gn-bann/,/^# <<< gn-bann/p' "$SCRIPT")"
declare -F bann_sync bann_cmd bann_py bann_web_tool bann_hooks_ok >/dev/null; t $(( $? == 0 )) "gn-bann-Block gefunden"
BANN_LOG=$T/bann.log; BANN_LOCK=$T/bann.lock
MSTDN_CONF=$CONF_DIR/mastodon.conf
mstdn_installed() { [ -f "$MSTDN_CONF" ]; }; mstdn_load() { :; }

# Webseite als Platzhalter: export = $T/export.json, ack = mitschreiben
runuser() { shift 3; "$@"; }
php() { case "$2" in
    export) echo x >> "$T/export.calls"; [ -e "$T/web-weg" ] && return 1; cat "$T/export.json" ;;
    ack) cat > "$T/ack.json"; echo '{"done":1,"failed":0}' ;;
    status) echo '{"active":2,"open":3,"delete_days":30}' ;;
    esac; }
hooks() {
    mstdn_account_suspend() { printf 'suspend|%s|%s|%s\n' "$1" "$2" "$3" >> "$T/hooks"; [ ! -e "$T/m-kaputt" ]; }
    mstdn_account_unsuspend() { printf 'unsuspend|%s\n' "$1" >> "$T/hooks"; [ ! -e "$T/m-kaputt" ]; }
}
reset() { rm -f "$T/hooks" "$T/ack.json" "$T/export.calls" "$T/m-kaputt" "$T/web-weg"; : > "$OUT"; }

# ---- ohne Webseite-Rolle / ohne Mastodon / ohne Hooks: nichts
echo '{"v":1,"jobs":[{"id":1,"action":"suspend","sub":"12","reason":"GhostNode: Spam","delete":"nie"}]}' > "$T/export.json"
WANT="bot"; reset; bann_sync full; is "$?" 0 "ohne Webseite: nichts zu tun"; t "$(no "$T/export.calls")" "ohne Webseite: kein Export"
WANT="web"; reset; bann_sync full; is "$?" 0 "ohne Mastodon: nichts zu tun"; t "$(no "$T/export.calls")" "ohne Mastodon: kein Export"
: > "$MSTDN_CONF"
reset; bann_sync full; t "$(no "$T/export.calls" "$T/ack.json")" "Hooks fehlen: nichts abgeholt, nichts als erledigt gemeldet"
grep -q "Hooks fehlen" "$BANN_LOG"; t $(( $? == 0 )) "Hooks fehlen: steht im Protokoll"
grep -q "WARN Bann: Mastodon-Hooks" "$OUT"; t $(( $? == 0 )) "Hooks fehlen: Warnung bei „sync“"

# ---- normaler Lauf
hooks
EVIL='GhostNode: Bann $(touch '"$T"'/boese); rm -rf / `id`'
python3 -I -c 'import json,sys; print(json.dumps({"v":1,"jobs":[
 {"id":5,"action":"suspend","sub":"12","reason":"GhostNode: Spam (bis 05.12.2026 10:00)","delete":"nie"},
 {"id":6,"action":"suspend","sub":"13","reason":sys.argv[1],"delete":"2027-01-03"},
 {"id":7,"action":"unsuspend","sub":"14","reason":"","delete":"nie"}]}))' "$EVIL" > "$T/export.json"
reset; bann_sync full; rc=$?
is "$(grep -c '' "$T/hooks")" 3 "drei Hooks aufgerufen"
grep -qx 'suspend|12|GhostNode: Spam (bis 05.12.2026 10:00)|nie' "$T/hooks"; t $(( $? == 0 )) "sperren: sub, Grund, Löschdatum „nie“ (zeitliche Sperre)"
grep -q "^suspend|13|GhostNode: Bann (touch .*rm -rf  id|2027-01-03\$" "$T/hooks"; t $(( $? == 0 )) "Grund bereinigt (kein \$, ;, Backtick, Slash) + Löschdatum YYYY-MM-DD als 3. Argument"
t "$(no "$T/boese")" "nichts aus dem Grund wurde ausgeführt"
grep -qx 'unsuspend|14' "$T/hooks"; t $(( $? == 0 )) "entsperren"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if sorted(d["done"])==[5,6,7] and not d["failed"] else 1)' "$T/ack.json"
t $(( $? == 0 )) "Rückmeldung: 5,6,7 erledigt"
is "$rc" 0 "alles erledigt → Exit 0"
touch "$T/m-kaputt"; bann_sync full; rc=$?
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if 5 not in d["done"] and "5" in d["failed"] and "7" in d["failed"] else 1)' "$T/ack.json"
t $(( $? == 0 )) "Mastodon klemmt: als fehlgeschlagen gemeldet (Webseite wiederholt)"
is "$rc" 1 "Lauf mit Fehler → Exit 1"
# Fehler, die Wiederholen nie löst → „MANUELL:“ (Webseite hält den Auftrag an); allgemeine Fehler ohne Kennzeichen
rm -f "$T/m-kaputt"
mstdn_account_suspend() { echo "WARN Mastodon: Konto #$1 ist schon von Hand gesperrt – unverändert."; return 1; }
mstdn_account_unsuspend() { if [ "$1" = 14 ]; then echo "WARN Mastodon: Löschung von #14 war schon gestartet – das Konto lässt sich nicht wiederherstellen."; else echo "WARN läuft Mastodon?"; fi; return 1; }
python3 -I -c 'import json; print(json.dumps({"v":1,"jobs":[{"id":5,"action":"suspend","sub":"12","reason":"x","delete":"nie"},{"id":7,"action":"unsuspend","sub":"14","reason":"","delete":"nie"},{"id":8,"action":"unsuspend","sub":"15","reason":"","delete":"nie"}]}))' > "$T/export.json"
reset; bann_sync full
python3 -I -c 'import json,sys; f=json.load(open(sys.argv[1]))["failed"]; sys.exit(0 if f["5"].startswith("MANUELL:") and "von Hand" in f["5"] and f["7"].startswith("MANUELL:") and "gestartet" in f["7"] and not f["8"].startswith("MANUELL") else 1)' "$T/ack.json"
t $(( $? == 0 )) "von Hand gesperrt / Löschung gestartet → „MANUELL:“, sonst allgemeiner Fehler"
grep -q "schon von Hand gesperrt" "$BANN_LOG"; t $(( $? == 0 )) "Ausgabe der Hooks steht im Bann-Protokoll"
grep -q 'ist schon von Hand gesperrt – unverändert' "$SCRIPT" && grep -q 'Löschung von #\$sub war schon gestartet' "$SCRIPT"; t $(( $? == 0 )) "Erkennung passt zu den Meldungen des Mastodon-Blocks"
hooks
# Hooks des Mastodon-Blocks wie gebaut: 3. Argument = Löschdatum, erneutes Sperren aktualisiert nur das Datum, Löschung macht der Mastodon-Block
grep -q '^mstdn_account_suspend() {' "$SCRIPT" && grep -q '^mstdn_account_unsuspend() {' "$SCRIPT" && grep -q '^mstdn_account_delete_due() {' "$SCRIPT"; t $(( $? == 0 )) "Mastodon-Block: suspend/unsuspend/delete_due vorhanden"
grep -q 'a.suspend!(origin: :local) unless a.suspended?' "$SCRIPT" && grep -q 's\[a\[1\]\] = {"since": int(a\[2\]), "delete_after": a\[3\]' "$SCRIPT"; t $(( $? == 0 )) "erneutes Sperren: nur Datum aktualisiert (kein zweites suspend!)"
sed -n '/^# >>> gn-bann/,/^# <<< gn-bann/p' "$SCRIPT" | grep -v '^#' | grep -q 'mstdn_account_delete\b'; t $(( $? != 0 )) "gn-bann löscht nie selbst"

# ---- ungültige Antworten
for bad in '{"v":2,"jobs":[]}' '{"v":1,"jobs":[{"id":1,"action":"suspend","sub":"1; rm -rf /","reason":"x","delete":"nie"}]}' \
           '{"v":1,"jobs":[{"id":"1","action":"suspend","sub":"1","reason":"x","delete":"nie"}]}' '{"v":1,"jobs":[{"id":1,"action":"delete","sub":"1","reason":"x","delete":"nie"}]}' \
           '{"v":1,"jobs":[{"id":1,"action":"suspend","sub":"1","reason":"x","delete":"2027-01-03; rm"}]}' '{"v":1,"jobs":[{"id":1,"action":"suspend","sub":"1","reason":"x","delete":0}]}' 'kein json'; do
    printf '%s' "$bad" > "$T/export.json"; reset; bann_sync full; rc=$?
    t $(( rc == 1 && $(no "$T/hooks" "$T/ack.json") == 1 )) "ungültige Liste abgelehnt, nichts ausgeführt: ${bad:0:40}"
done
reset; touch "$T/web-weg"; bann_sync auto; rc=$?; t $(( rc == 1 && $(no "$T/hooks") == 1 )) "Webseite weg: übersprungen"
echo '{"v":1,"jobs":[]}' > "$T/export.json"; reset; bann_sync auto; rc=$?; t $(( rc == 0 && $(no "$T/ack.json") == 1 )) "leere Liste: keine Rückmeldung"

# ---- Befehl, Agent, Hilfe
st=$(bann_cmd status); echo "$st" | grep -q "2 aktiv · 3 Mastodon-Aufträge offen · Löschfrist 30 Tage"; t $(( $? == 0 )) "ghostnode bann status"
echo "$st" | grep -q "Hooks vorhanden"; t $(( $? == 0 )) "status: Hooks vorhanden"
grep -q "bann|banne) bann_cmd" "$SCRIPT"; t $(( $? == 0 )) "Befehl „ghostnode bann“ im Verteiler"
grep -q "bann \[status|sync\]" "$SCRIPT"; t $(( $? == 0 )) "Hilfe-Text"
grep -q "\['bash', ROOT_SCRIPT, 'bann', 'auto'\]" "$SCRIPT" && grep -q "    try: bann_tick()" "$SCRIPT"; t $(( $? == 0 )) "Agent: jede Minute „ghostnode bann auto“ (nur mit Mastodon)"
grep -q "eval" <(sed -n '/^# >>> gn-bann/,/^# <<< gn-bann/p' "$SCRIPT" | grep -v '^#'); t $(( $? != 0 )) "kein eval im Block"

echo "bann_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
