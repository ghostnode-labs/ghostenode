#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-matrixank“ (📣 Ankündigungen): nur Mocks – ein kleiner Python-Server auf 127.0.0.1 spielt die Synapse-Schnittstelle.
# Prüft: Einbindung, nur erlaubte Räume (nie 🔞/Ausschluss-Liste/Space/verschlüsselt/Brücke/blockiert), Aufträge streng geprüft (Schema, Text, HTML,
# Steuerzeichen, alt, Symlink), Senden als m.notice mit fester Transaktions-ID, Not-Aus sendet nichts, Ausschluss-Liste ungültig = nichts (fail closed),
# Limit 10 je Lauf, Token nie in Ausgabe. Aufruf: bash tools/tests/matrixank_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); SRV_PID=""
trap '[ -n "$SRV_PID" ] && kill "$SRV_PID" 2>/dev/null; rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
MOD="$HERE/../../server/module/72-matrixank.sh"; MXMOD="$HERE/../../server/module/71-matrix.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
bash -n "$MOD"; t $(( $? == 0 )) "bash -n 72-matrixank.sh"
grep -q '^gn_modul_ok 72-matrixank.sh && \. "\$GN_MOD_DIR/72-matrixank.sh"' "$RSRC" \
    && [ "$(grep -n 'gn_modul_ok 72-matrixank' "$RSRC" | cut -d: -f1)" -gt "$(grep -n 'gn_modul_ok 72-matrixbruecke' "$RSRC" | cut -d: -f1)" ]; t $(( $? == 0 )) "Modul wird nach 71/72-matrixbruecke geladen"
grep -q 'ank|ankuendigung' "$MXMOD" && grep -q 'mxank_units' "$MXMOD" && grep -q 'mxank_entfernen' "$MXMOD"; t $(( $? == 0 )) "Befehl, Timer und Entfernen in 71-matrix.sh eingehängt"
# Python-Block herauslösen
sed -n '/^MXANK_PY=/,/^print("GNANK=" + json.dumps(out))'"'"'$/p' "$MOD" | sed '1s/^MXANK_PY=.//; $s/.$//' > "$T/w.py"
python3 -I -m py_compile "$T/w.py"; t $(( $? == 0 )) "Python-Block übersetzbar"
cat > "$T/srv.py" <<'PY'
import http.server, json, sys, re
R = lambda c: "!" + c * 43
rooms = {}
def mk(rid, name, extra=(), create=None):
    st = [{"type": "m.room.create", "state_key": "", "sender": "@gnsystem:t", "content": create or {}},
          {"type": "m.room.name", "state_key": "", "content": {"name": name}}]
    st += list(extra); rooms[rid] = st
mk(R("a"), "Neuigkeiten")
mk(R("b"), "Privat", [{"type": "dev.ghostnode-labs.adult", "state_key": "", "content": {}}])
mk(R("c"), "Spaceding", create={"type": "m.space"})
mk(R("d"), "Geheim", [{"type": "m.room.encryption", "state_key": "", "content": {}}])
mk(R("e"), "Gebrückt", [{"type": "dev.ghostnode-labs.bridge", "state_key": "", "content": {}}])
mk(R("f"), "Gesperrt")
mk(R("g"), "Ausgeschlossen")
mk(R("h"), "Nur 18+ Chat")
mk(R("i"), "Unterraum", [{"type": "m.space.parent", "state_key": R("g"), "content": {}}])
mk(R("j"), "Fremdbruecke", [{"type": "m.bridge", "state_key": "x", "content": {}}])
blocked = {R("f")}
log = open(sys.argv[2], "a")
class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, obj):
        b = json.dumps(obj).encode(); self.send_response(code); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        p = self.path
        if p.startswith("/_synapse/admin/v1/users/") and p.endswith("/joined_rooms"): return self.send(200, {"joined_rooms": list(rooms)})
        m = re.fullmatch(r"/_synapse/admin/v1/rooms/(.+)/(state|block)", p)
        if m:
            rid = m.group(1).replace("%21", "!")
            if rid not in rooms: return self.send(404, {})
            return self.send(200, {"state": rooms[rid]} if m.group(2) == "state" else {"block": rid in blocked})
        self.send(404, {})
    def do_PUT(self):
        n = int(self.headers.get("Content-Length", 0)); body = json.loads(self.rfile.read(n) or b"{}")
        log.write(json.dumps([self.path, self.headers.get("Authorization"), body]) + "\n"); log.flush()
        if body.get("body") == "f429.png": return self.send(429, {})
        if body.get("body") == "f500.png": return self.send(500, {})
        self.send(200, {"event_id": "$e"})
    def do_POST(self):
        n = int(self.headers.get("Content-Length", 0)); body = self.rfile.read(n)
        if "f413" in self.path: return self.send(413, {})
        log.write(json.dumps([self.path, self.headers.get("Authorization"), {"bytes": len(body), "typ": self.headers.get("Content-Type")}]) + "\n"); log.flush()
        self.send(200, {"content_uri": "mxc://t/abc"})
s = http.server.HTTPServer(("127.0.0.1", 0), H)
open(sys.argv[1], "w").write(str(s.server_port)); s.serve_forever()
PY
python3 -I "$T/srv.py" "$T/port" "$T/puts.log" & SRV_PID=$!
for _ in $(seq 1 50); do [ -s "$T/port" ] && break; sleep 0.1; done
touch "$T/puts.log"; PORT=$(cat "$T/port"); TOKEN=syt_geheim_testtoken
R() { printf '!%s' "$(printf "%0.s$1" $(seq 1 43))"; }
echo "{\"v\":1,\"rooms\":[\"$(R g)\"]}" > "$T/ausschluss.json"
SP="$T/spool"; mkdir -p "$SP"
run() {   # run SENDEN RAEUME [AUSSCHLUSS]
    python3 -I -c 'import json,sys; print(json.dumps({"base":"http://127.0.0.1:%s"%sys.argv[1],"token":sys.argv[2],"bot":"@gnsystem:t","exclude":sys.argv[3],"strip":"'"$T"'/nix","spool":sys.argv[4],"senden":sys.argv[5]=="1","raeume":sys.argv[6]=="1"}))' \
        "$PORT" "$TOKEN" "${3:-$T/ausschluss.json}" "$SP" "$1" "$2" | python3 -I "$T/w.py"
}
item() {   # item NAMEIDX ROOM BODY HTML [AT] [KIND]
    local id; id=$(printf '%024x' "$1"); local at=${5:-$(date +%s)}
    python3 -I -c 'import json,sys; print(json.dumps({"v":1,"id":sys.argv[1],"room":sys.argv[2],"kind":sys.argv[6],"body":sys.argv[3],"html":sys.argv[4],"at":int(sys.argv[5])}))' "$id" "$2" "$3" "$4" "$at" "${6:-release}" > "$SP/20261219120000-$id.json"
}
# ---- Raumliste
OUT=$(run 0 1)
LIST=$(sed -n 's/^GNANKRAUM=//p' <<<"$OUT")
IDS=$(python3 -I -c 'import json,sys; print(" ".join(r["id"][1] for r in json.loads(sys.argv[1])["raeume"]))' "$LIST")
[ "$IDS" = "a" ]; t $(( $? == 0 )) "Raumliste: nur der normale Raum (nicht 🔞, Space, verschlüsselt, Brücke, gesperrt, ausgeschlossen, 18+-Name, Unterraum eines ausgeschlossenen Space) – bekommen: $IDS"
! grep -q "$TOKEN" <<<"$OUT"; t $(( $? == 0 )) "Token nie in der Ausgabe"
OUT=$(run 0 1 "$T/kaputt.json" 2>&1); echo "{kaputt" > "$T/kaputt.json"; OUT=$(run 0 1 "$T/kaputt.json"); grep -q GNANKFEHLER <<<"$OUT" && ! grep -q GNANKRAUM <<<"$OUT"; t $(( $? == 0 )) "Ausschluss-Liste ungültig → nichts (fail closed)"
# ---- Aufträge
GOOD_HTML='<b>🚀 Test</b><br><a href="https://ghostnode-labs.dev/changelog.php">ghostnode-labs.dev/changelog.php</a>'
item 1 "$(R a)" $'🚀 Test\nhttps://ghostnode-labs.dev/changelog.php' "$GOOD_HTML"
item 2 "$(R b)" "x" "x"                                              # 🔞-Raum
item 3 "$(R a)" "Text <script>" "<script>alert(1)</script>"          # HTML nicht erlaubt
item 4 "$(R a)" "alt" "alt" 1000                                      # zu alt
item 5 "$(R a)" "🔞 nsfw" "x"                                         # 18+ im Text
item 6 "$(R a)" $'zu\x01steuer' "x"                                   # Steuerzeichen
item 7 "$(R d)" "x" "x"                                              # verschlüsselter Raum
item 10 "$(R a)" "harmlos" "<b>n&#115;fw &#x1F51E;</b>"               # 18+ über HTML-Entities versteckt
item 11 "$(R j)" "x" "x"                                             # Raum mit fremder Brücke (m.bridge)
python3 -I -c 'import json,sys; print(json.dumps({"v":True,"id":sys.argv[1],"room":sys.argv[2],"kind":"test","body":"x","html":"x","at":True}))' "$(printf '%024x' 12)" "$(R a)" > "$SP/20261219120000-$(printf '%024x' 12).json"   # true statt Zahl
printf '{"v":2}' > "$SP/20261219120000-$(printf '%024x' 8).json"      # Schema
ln -s /etc/passwd "$SP/20261219120000-$(printf '%024x' 9).json"      # Symlink
printf 'x' > "$SP/ignoriert.txt"
OUT=$(run 0 0); [ "$(wc -l < "$T/puts.log")" = 0 ]; t $(( $? == 0 )) "Not-Aus (senden=0): nichts gesendet"
ls "$SP"/*.json >/dev/null 2>&1; t $(( $? == 0 )) "Not-Aus: Aufträge bleiben liegen"
OUT=$(run 1 0)
[ "$(wc -l < "$T/puts.log")" = 1 ]; t $(( $? == 0 )) "genau eine Mitteilung gesendet (alles andere abgelehnt)"
grep -q "m.notice" "$T/puts.log" && grep -q "gnank$(printf '%024x' 1)" "$T/puts.log" && grep -q "Bearer $TOKEN" "$T/puts.log"; t $(( $? == 0 )) "m.notice, feste Transaktions-ID, Token nur im Kopf"
[ -z "$(ls "$SP"/*.json 2>/dev/null)" ]; t $(( $? == 0 )) "alle Aufträge erledigt oder verworfen"
[ -f "$SP/ignoriert.txt" ]; t $(( $? == 0 )) "fremde Dateien bleiben unberührt"
! grep -q "$TOKEN" <<<"$OUT"; t $(( $? == 0 )) "Token nie in der Ausgabe (Senden)"
# ---- Limit je Lauf
: > "$T/puts.log"
for i in $(seq 20 34); do item "$i" "$(R a)" "Nr $i" "<b>Nr $i</b>"; done
run 1 0 >/dev/null; [ "$(wc -l < "$T/puts.log")" = 10 ] && [ "$(ls "$SP"/*.json | wc -l)" = 5 ]; t $(( $? == 0 )) "höchstens 10 je Lauf, Rest bleibt"
# ---- GhostMedia-Bilder (📤 Ablage medien-spool); eigene leere Text-Ablage, damit nichts von oben mitläuft
: > "$T/puts.log"; MD="$T/medien"; LEER="$T/leer"; mkdir -p "$MD" "$LEER"
runm() { python3 -I -c 'import json,sys; print(json.dumps({"base":"http://127.0.0.1:%s"%sys.argv[1],"token":sys.argv[2],"bot":"@gnsystem:t","exclude":sys.argv[3],"strip":sys.argv[3]+".nix","spool":sys.argv[4],"medien":sys.argv[5],"senden":sys.argv[6]=="1","raeume":False}))' \
    "$PORT" "$TOKEN" "$T/ausschluss.json" "$LEER" "$MD" "$1" | python3 -I "$T/w.py"; }
job() {   # job NR RAUM TEXT BIS NAME...
    python3 -I - "$MD" "$@" <<'PY'
import json, sys
d, nr, room, text, bis, *names = sys.argv[1:]
jid = "%024x" % int(nr); b = []
for i, n in enumerate(names):
    data = b"\x89PNG\r\n\x1a\nbild" if not n.startswith("kein") else b"<?php"
    open("%s/%s-%d.bin" % (d, jid, i), "wb").write(data)
    b.append({"datei": "%s-%d.bin" % (jid, i), "typ": "image/png", "name": n, "groesse": len(data), "w": 4, "h": 3})
open("%s/20261230120000-%s.json" % (d, jid), "w").write(json.dumps({"v": 1, "id": jid, "raum": room, "text": text, "bilder": b, "bis": int(bis)}))
PY
}
erg() { python3 -I -c 'import json,sys; print(",".join(json.load(open(sys.argv[1]))["bilder"]))' "$MD/20261230120000-$(printf '%024x' "$1").res"; }
LATER=$(($(date +%s) + 600))
job 1 "$(R a)" "Schau" "$LATER" a.png b.png
runm 0 >/dev/null; [ "$(wc -l < "$T/puts.log")" = 0 ] && ls "$MD"/*.json >/dev/null 2>&1; t $(( $? == 0 )) "Bilder bei Not-Aus: nichts gesendet, Auftrag bleibt"
OUT=$(runm 1)
[ "$(erg 1)" = ok,ok ] && [ "$(grep -c '_matrix/media/v3/upload' "$T/puts.log")" = 2 ] && grep -q '"m.image"' "$T/puts.log" && grep -q 'mxc://t/abc' "$T/puts.log" && grep -q '"body": "Schau"' "$T/puts.log"; t $(( $? == 0 )) "Text + zwei Bilder als echte Datei hochgeladen und gesendet"
[ -z "$(ls "$MD"/*.bin "$MD"/*.work "$MD"/*.json 2>/dev/null)" ]; t $(( $? == 0 )) "Bilddateien und Auftrag danach gelöscht"
! grep -q "$TOKEN" <<<"$OUT"; t $(( $? == 0 )) "Token nie in der Ausgabe (Bilder)"
: > "$T/puts.log"
job 2 "$(R b)" "" "$LATER" a.png; job 3 "$(R d)" "" "$LATER" a.png; job 4 "$(R e)" "" "$LATER" a.png; job 5 "$(R a)" "🔞 nsfw" "$LATER" a.png; job 6 "$(R a)" "" 1000 a.png
runm 1 >/dev/null
[ "$(erg 2)$(erg 3)$(erg 4)$(erg 5)$(erg 6)" = fehlerfehlerfehlerfehlerfehler ] && [ "$(wc -l < "$T/puts.log")" = 0 ]; t $(( $? == 0 )) "🔞-, verschlüsselter, Brücken-Raum, 18+-Text, abgelaufen: nichts gesendet"
job 7 "$(R a)" "" "$LATER" kein.png f413.png ok.png f500.png rest.png; job 8 "$(R a)" "" "$LATER" f429.png rest.png
runm 1 >/dev/null
[ "$(erg 7)" = fehler,fehler,ok,unklar,nicht ]; t $(( $? == 0 )) "Teilfehler: kein Bild, zu groß, ok, unklar, Rest nicht versucht – $(erg 7)"
[ "$(erg 8)" = nicht,nicht ]; t $(( $? == 0 )) "429: sicher nicht gesendet – $(erg 8)"
ln -s /etc/passwd "$MD/20261230120000-$(printf '%024x' 9).json"; runm 1 >/dev/null; [ "$(erg 9)" = fehler ] && [ -s /etc/passwd ]; t $(( $? == 0 )) "Symlink als Auftrag: abgelehnt, Ziel unberührt"
# ---- Wartung der Webseite (safety.json) hält den Root-Lauf an
( . "$MOD"; printf '{"wartung": true, "time": %s}' "$(date +%s)" > "$T/safety.json"; MX_SAFETY=$T/safety.json mxank_wartung ); t $(( $? == 0 )) "Wartung aktiv erkannt"
( . "$MOD"; printf '{"wartung": false, "time": %s}' "$(date +%s)" > "$T/safety.json"; ! MX_SAFETY=$T/safety.json mxank_wartung ); t $(( $? == 0 )) "keine Wartung → senden erlaubt"
grep -q 'mxank_wartung && post=0' "$MOD"; t $(( $? == 0 )) "mxank_run prüft die Wartung"
echo "$PASS bestanden, $FAILN fehlgeschlagen (matrixank_root_test)"
[ "$FAILN" = 0 ]
