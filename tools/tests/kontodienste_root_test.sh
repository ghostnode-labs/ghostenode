#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2046,SC1010,SC1111,SC2317,SC2329   # Variablen/Attrappen werden indirekt genutzt; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Kontolöschung in den Diensten (Block „gn-kontodienste“) – nur Attrappen: keine Webseite, kein Dienst, keine echten Konten.
# GhostChat läuft gegen einen kleinen lokalen HTTP-Server (nur 127.0.0.1), der die Antworten der Synapse-Admin-API nachstellt.
# Aufruf: bash tools/tests/kontodienste_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); SPID=''; trap '[ -z "$SPID" ] || kill "$SPID" 2>/dev/null; rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
no() { local f; for f in "$@"; do [ -e "$f" ] && { echo 0; return; }; done; echo 1; }
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n"

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/web/tools"; OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
WANT=web; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; : > "$WEB_DIR/tools/konto-dienste.php"
eval "$(root_block kontodienste)"
KDL_LOG=$T/kdl.log; KDL_LOCK=$T/kdl.lock; GN_LOCK_FILE=$T/global.lock; KDL_BREMSE_N=1000   # Bremse: eigener Abschnitt unten
declare -F kdl_sync kdl_cmd kdl_do_nextcloud kdl_do_mastodon kdl_do_pixelfed kdl_do_strip kdl_do_matrix kdl_do_pelican kdl_do_docs kdl_do_postfach kdl_do_vpn >/dev/null; t $(( $? == 0 )) "Block gefunden"

# ---- Webseite als Attrappe
runuser() { shift 3; "$@"; }
php() { case "${2:-}" in
    export) [ ! -e "$T/web-weg" ] || return 1; cat "$T/export.json" ;;
    ack) [ ! -e "$T/ack-weg" ] || return 1; cat >> "$T/acks"; echo ok ;;
    darf) echo "$3" >> "$T/gefragt"; [ -e "$T/darf-nicht" ] && { echo nein; return 1; }; echo "${DARF:-frei}" ;;
    mail) echo "$3" >> "$T/mail"; echo 'Text der Webseite'; return "$(cat "$T/mail-rc" 2>/dev/null || echo 0)" ;;
    bremse) echo x >> "$T/bremse-gemeldet" ;;
    nachlegen) echo "$3" >> "$T/nachgelegt" ;;
    status) echo '{"offen":4,"pruefen":2}' ;; esac; }
jobs() { python3 -I -c 'import json,sys; a=sys.argv[1:]; print(json.dumps({"v":1,"an":True,"jobs":[{"id":i+1,"dienst":x.split(":")[0],"sub":x.split(":")[1],"adresse":(x.split(":")+[""])[2]} for i,x in enumerate(a)]}))' "$@" > "$T/export.json"; rm -f "$T/acks"; }
ack() { python3 -I - "$T/acks" "$1" <<'PY'
import json, sys
w = "fehlt"
try:
    for l in open(sys.argv[1], encoding="utf-8"):
        d = json.loads(l); i = sys.argv[2]
        if int(i) in d["done"]: w = "done"
        for k in ("wait", "failed", "manual"):
            if i in d[k]: w = k + ":" + d[k][i]
except FileNotFoundError: pass
print(w)
PY
}
hat() { case "$1" in "$2"*) t 1 "$3" ;; *) t 0 "$3 (erwartet „$2…“, bekommen „$1“)" ;; esac; }

# ---- Dienste zunächst alle nicht eingerichtet
mstdn_installed() { [ -e "$T/i-mastodon" ]; }; mstdn_load() { MSTDN_LOG=$T/m.log; }; nc_installed() { [ -e "$T/i-nextcloud" ]; }; nc_load() { :; }
mx_installed() { [ -e "$T/i-matrix" ]; }; mx_load() { :; }; pel_installed() { [ -e "$T/i-pelican" ]; }; pel_load() { :; }
pxf_installed() { [ -e "$T/i-${PXF_ID:-pixelfed}" ]; }; pxf_load() { :; }; docs_installed() { [ -e "$T/i-docs" ]; }; docs_load() { :; }; vpn_installed() { [ -e "$T/i-vpn" ]; }
dr_run() { ( PXF_ID=darkroom; "$@" ); }
MP_VMAIL_DIR=$T/vmail; RCW_STATE=$T/rcw; RCW_DIR=$T/rcwdir; NC_ADMIN_NAME=notfall-admin; PXF_ADMIN_NAME=gnnotfall; PXF_DIR=$T/pxf; PXF_LOG=$T/pxf.log; mkdir -p "$PXF_DIR"; : > "$PXF_DIR/artisan"

jobs nextcloud:12 matrix:12 mastodon:12 pixelfed:12 strip:12 docs:12 pelican:12 postfach:12 vpn:12
kdl_sync full; is "$?" 0 "nichts eingerichtet: Lauf ok"
for i in 1 2 3 4 5 6 7 8 9; do is "$(ack $i)" done "nicht eingerichtet = erledigt ($i)"; done
WANT=bot; rm -f "$T/acks"; kdl_sync full; t "$(no "$T/acks")" "ohne Webseite: nichts"; WANT=web

# ---- ungültige Listen: nichts ausführen
for bad in '{"v":2,"jobs":[]}' 'kein json' '{"v":1,"an":true,"jobs":[{"id":1,"dienst":"nextcloud","sub":"1; rm -rf /","adresse":""}]}' '{"v":1,"an":true,"jobs":[{"id":1,"dienst":"nextcloud","sub":12,"adresse":""}]}' \
    '{"v":1,"an":true,"jobs":[{"id":1,"dienst":"rm","sub":"12","adresse":""}]}' '{"v":1,"an":true,"jobs":[{"id":1,"dienst":"postfach","sub":"12","adresse":"a@b.de; id"}]}' '{"v":1,"an":true,"jobs":[{"id":1,"dienst":"postfach","sub":"0","adresse":""}]}' \
    '{"v":1,"an":true,"jobs":[{"id":true,"dienst":"nextcloud","sub":"12","adresse":""}]}' '{"v":1,"an":true,"jobs":[{"id":1,"dienst":"postfach","sub":"12","adresse":"--host=x@b.de"}]}'; do
    printf '%s' "$bad" > "$T/export.json"; rm -f "$T/acks"; kdl_sync auto; rc=$?; t $(( rc == 1 && $(no "$T/acks") == 1 )) "abgelehnt: ${bad:0:70}"
done
jobs nextcloud:12; touch "$T/web-weg"; kdl_sync auto; is "$?" 1 "Webseite weg"; rm -f "$T/web-weg"

# ---- GhostCloud
: > "$T/i-nextcloud"; mkdir -p "$T/nc"
nc_dc() { [ ! -e "$T/nc-aus" ] && echo app; }; nc_run_log() { "$@" >/dev/null 2>&1; }
nc_occ() { case "$1" in
    user:info) [ "$3" = -- ] || return 9; [ -f "$T/nc/$4" ] && cat "$T/nc/$4" || { echo "user not found"; return 1; } ;;
    user:delete) [ "$2" = -- ] || return 9; echo "$3" >> "$T/nc-geloescht"; [ -e "$T/nc-klemmt" ] || rm -f "$T/nc/$3" ;; esac; }
ncu() { printf '{"user_id":"%s","display_name":"x","groups":[%s],"backend":"%s"}\n' "$1" "$3" "$2" > "$T/nc/$1"; }
ncu 12 user_oidc ''; ncu 13 user_oidc '"admin"'; ncu 14 Database ''
jobs nextcloud:12 nextcloud:13 nextcloud:14 nextcloud:15; kdl_sync full; rc=$?
is "$(ack 1)" done "GhostCloud: Konto gelöscht"; is "$(cat "$T/nc-geloescht")" 12 "GhostCloud: nur dieses Konto"
hat "$(ack 2)" "manual:" "GhostCloud: Admin nie gelöscht"; hat "$(ack 3)" "manual:" "GhostCloud: gleiche Kennung, aber kein GhostID-Konto → prüfen"
is "$(ack 4)" done "GhostCloud: kein Konto = erledigt"; is "$rc" 0 "von Hand zählt nicht als Fehler"
jobs nextcloud:12; kdl_sync full; is "$(ack 1)" done "GhostCloud: doppelter Lauf"
ncu 12 user_oidc ''; touch "$T/nc-aus"; kdl_sync full; rc=$?; hat "$(ack 1)" "failed:" "GhostCloud steht: Fehler, wird wiederholt"; is "$rc" 1 "Fehler → Exit 1"; rm -f "$T/nc-aus"
touch "$T/nc-klemmt"; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "failed:" "GhostCloud: nach dem Löschen noch da → Fehler"; rm -f "$T/nc-klemmt"
printf 'Fatal error' > "$T/nc/12"; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "failed:" "GhostCloud: unlesbare Antwort → Fehler, nichts gelöscht"

# ---- GhostSocials: Dienst löst die Verknüpfung zuerst (Abbruch mittendrin)
: > "$T/i-mastodon"
mstdn_rails_in() { local step sub id a; for a in "$@"; do case "$a" in GN_STEP=*) step=${a#*=} ;; GN_SUB=*) sub=${a#*=} ;; GN_ID=*) id=${a#*=} ;; esac; done
    [ ! -e "$T/m-aus" ] || return 1
    echo "$step $sub $id" >> "$T/m-calls"
    if [ "$step" = suche ]; then
        [ -f "$T/m-$sub" ] && { echo "GNKDL=$(cat "$T/m-$sub")"; return; }
        [ -n "$id" ] && [ -f "$T/m-rest-$id" ] && { echo "GNKDL=da:$id"; return; }; echo "GNKDL=keins:0"
    else rm -f "$T/m-$sub"; if [ -e "$T/m-bricht" ]; then : > "$T/m-rest-$id"; return 1; fi; rm -f "$T/m-rest-$id"; echo "GNKDL=fertig:$id"; fi; }
echo da:900 > "$T/m-12"; echo admin:901 > "$T/m-13"; echo unklar:0 > "$T/m-14"
touch "$T/m-bricht"; jobs mastodon:12 mastodon:13 mastodon:14 mastodon:15; kdl_sync full
hat "$(ack 1)" "failed:" "GhostSocials: Abbruch mittendrin → Fehler"; is "$(kdl_get mastodon:12)" 900 "GhostSocials: interne Nummer gemerkt"
hat "$(ack 2)" "manual:" "GhostSocials: Verwaltungsrechte → prüfen"; hat "$(ack 3)" "manual:" "GhostSocials: uneindeutig → prüfen"; is "$(ack 4)" done "GhostSocials: kein Konto"
rm -f "$T/m-bricht"; jobs mastodon:12; kdl_sync full; is "$(ack 1)" done "GhostSocials: zweiter Lauf führt zu Ende (Verknüpfung schon weg)"
is "$(tail -n 1 "$T/m-calls")" "loeschen 12 900" "GhostSocials: gemerkte Nummer benutzt"; is "$(kdl_get mastodon:12)" "" "Zwischenstand aufgeräumt"
is "$(stat -c %a "$KDL_STATE")" 600 "Zwischenstand 0600"
touch "$T/m-aus"; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "failed:" "GhostSocials weg → Fehler, nie erledigt"; rm -f "$T/m-aus"
grep -q '13 901\|loeschen 13\|loeschen 14' "$T/m-calls"; t $(( $? != 0 )) "GhostSocials: Admin/uneindeutig nie gelöscht"

# ---- GhostPictures + zweite Instanz: Hintergrund-Löschung
: > "$T/i-pixelfed"
pxf_php_boot() { local code=$1 a step sub id; shift; for a in "$@"; do case "$a" in GN_STEP=*) step=${a#*=} ;; GN_SUB=*) sub=${a#*=} ;; GN_ID=*) id=${a#*=} ;; esac; done
    local f=$T/p-${PXF_ID:-pixelfed}-$sub; echo "${PXF_ID:-pixelfed} $step $sub $id" >> "$T/p-calls"
    case "$step" in suche) [ -f "$f" ] && echo "GNKDL=$(cat "$f")" || echo "GNKDL=keins:0" ;; *) echo "laeuft:77" > "$f"; echo "GNKDL=laeuft:$id" ;; esac; }
PXF_ID=pixelfed
echo da:77 > "$T/p-pixelfed-12"; echo admin:78 > "$T/p-pixelfed-13"; jobs pixelfed:12 pixelfed:13; kdl_sync full
hat "$(ack 1)" "wait:" "GhostPictures: läuft im Hintergrund"; hat "$(ack 2)" "manual:" "GhostPictures: Admin nie"; hat "$(kdl_get pixelfed:12)" "77-" "GhostPictures: Nummer gemerkt"
jobs pixelfed:12; kdl_sync full; hat "$(ack 1)" "wait:" "GhostPictures: läuft noch"; is "$(grep -c 'loeschen 12' "$T/p-calls")" 1 "GhostPictures: nicht doppelt gestartet"
kdl_set pixelfed:12 "77-$(( $(date +%s) - 4000 ))"; rm -f "$T/acks"; kdl_sync full; is "$(grep -c 'erneut 12 77' "$T/p-calls")" 1 "GhostPictures: nach einer Stunde neu angestoßen"
echo fertig:77 > "$T/p-pixelfed-12"; rm -f "$T/acks"; kdl_sync full; is "$(ack 1)" done "GhostPictures: fertig"; is "$(kdl_get pixelfed:12)" "" "GhostPictures: Zwischenstand weg"
: > "$T/i-darkroom"; echo da:5 > "$T/p-darkroom-12"; jobs strip:12; kdl_sync full; hat "$(ack 1)" "wait:" "zweite Instanz: eigener Kontext"; hat "$(kdl_get strip:12)" "5-" "zweite Instanz: eigener Zwischenstand"
# Programmtext: PHP gültig, Schutz enthalten
printf '<?php %s' "$KDL_PXF_PHP" > "$T/pxf.php"; printf '<?php %s' "$KDL_PEL_PHP" > "$T/pel.php"; printf '<?php %s' "$KDL_RCW_PHP" > "$T/rcw.php"
for f in pxf pel rcw; do command php -l "$T/$f.php" >/dev/null 2>&1; t $(( $? == 0 )) "PHP gültig: $f"; done
command php "$HERE/kontodienste_dienstcode_test.php"; t $(( $? == 0 )) "Programmtext für Pixelfed und Panel gegen Nachbauten"
if command -v ruby >/dev/null; then ruby "$HERE/kontodienste_mastodon_test.rb"; t $(( $? == 0 )) "Programmtext für Mastodon gegen Nachbauten"; fi

# ---- GhostChat gegen eine Attrappe der Synapse-Admin-API
: > "$T/i-matrix"
eval "$(root_block matrix | awk '/^MX_PY=/ {f=1} f {print} f && /^mx_py\(\)/ {exit}')"
cat > "$T/syn.py" <<'PY'
import json, sys, os, urllib.parse as up
from http.server import BaseHTTPRequestHandler, HTTPServer
D = sys.argv[1]; S = json.load(open(D + "/syn.json"))
class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def go(self):
        n = int(self.headers.get("Content-Length") or 0); b = json.loads(self.rfile.read(n) or b"{}") if n else {}
        p = up.unquote(self.path); open(D + "/syn-calls", "a").write(self.command + " " + p + " " + json.dumps(b) + "\n")
        def r(c, j): o = json.dumps(j).encode(); self.send_response(c); self.send_header("Content-Length", str(len(o))); self.end_headers(); self.wfile.write(o)
        if self.headers.get("Authorization") != "Bearer tok123": return r(401, {"errcode": "M_UNKNOWN_TOKEN"})
        if os.path.exists(D + "/syn-500"): return r(500, {})
        if "/auth_providers/oidc-ghostnode/users/" in p:
            for u, d in S.items():
                if any(e["external_id"] == p.rsplit("/", 1)[1] for e in d["external_ids"]): return r(200, {"user_id": u})
            return r(404, {"errcode": "M_NOT_FOUND"})
        if "/redact_status/" in p: return r(200, {"status": "active" if os.path.exists(D + "/syn-zieht") else "complete", "failed_redactions": {}})
        u = next((x for x in S if x in p), None)
        if not u: return r(404, {"errcode": "M_NOT_FOUND"})
        d = S[u]
        if p.endswith("/redact"): return r(200, {"redact_id": "RedactAbc"})
        if "/media" in p: k = d["media"]; d["media"] = max(0, k - 100); return r(200, {"deleted_media": ["m"] * min(100, k), "total": k})
        if "/v1/deactivate/" in p: d["deactivated"] = True; d["erased"] = bool(b.get("erase")); return r(200, {})
        if self.command == "PUT": d.update(b); return r(200, d)
        return r(200, d)
    do_GET = do_POST = do_PUT = do_DELETE = go
s = HTTPServer(("127.0.0.1", 0), H); open(D + "/syn-port", "w").write(str(s.server_port)); s.serve_forever()
PY
python3 -I -c 'import json,sys
def u(s, **k): d = {"admin": False, "deactivated": False, "erased": False, "media": 0, "external_ids": [{"auth_provider": "oidc-ghostnode", "external_id": s}]}; d.update(k); return d
json.dump({"@mia:gn.example": u("12", media=150), "@chef:gn.example": u("13", admin=True), "@gnsystem:gn.example": u("14"), "@fern:woanders.example": u("16")}, open(sys.argv[1], "w"))' "$T/syn.json"
python3 "$T/syn.py" "$T" 7>&- & SPID=$!   # Sperre des letzten Laufs nicht erben
for _ in $(seq 50); do [ -s "$T/syn-port" ] && break; sleep 0.1; done
MX_LOG=$T/mx.log; MX_IDP=ghostnode; MX_BOT=gnsystem; MX_BOT_ID=@gnsystem:gn.example; MX_SERVER_NAME=gn.example
mx_env_get() { [ "$1" = MX_ADMIN_TOKEN ] && echo tok123; }; mx_base() { echo "http://127.0.0.1:$(cat "$T/syn-port")"; }
touch "$T/syn-zieht"; jobs matrix:12 matrix:13 matrix:14 matrix:15 matrix:16; kdl_sync full
hat "$(ack 1)" "wait:" "GhostChat: Nachrichten werden zurückgezogen"; hat "$(ack 2)" "manual:" "GhostChat: Admin nie"; hat "$(ack 3)" "manual:" "GhostChat: System-Konto nie"
is "$(ack 4)" done "GhostChat: kein Konto"; hat "$(ack 5)" "manual:" "GhostChat: fremder Server → prüfen"; is "$(kdl_get matrix:12)" RedactAbc "GhostChat: Vorgang gemerkt"
jobs matrix:12; kdl_sync full; hat "$(ack 1)" "wait:" "GhostChat: läuft noch"; is "$(grep -c 'POST.*/redact ' "$T/syn-calls")" 1 "GhostChat: Zurückziehen nur einmal gestartet"
grep -q deactivate "$T/syn-calls"; t $(( $? != 0 )) "GhostChat: vorher nichts deaktiviert"
rm -f "$T/syn-zieht" "$T/acks"; kdl_sync full; is "$(ack 1)" done "GhostChat: fertig"
grep -q 'POST /_synapse/admin/v1/deactivate/@mia:gn.example {"erase": true}' "$T/syn-calls"; t $(( $? == 0 )) "GhostChat: mit erase"
is "$(grep -c 'DELETE.*media' "$T/syn-calls")" 3 "GhostChat: alle Medien"; is "$(grep -c 'PUT.*@mia:gn.example {"external_ids": \[\]}' "$T/syn-calls")" 1 "GhostChat: Zuordnung entfernt"
rm -f "$T/acks"; kdl_sync full; is "$(ack 1)" done "GhostChat: doppelter Lauf"; is "$(grep -c deactivate "$T/syn-calls")" 1 "GhostChat: nicht noch einmal"
touch "$T/syn-500"; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "failed:" "GhostChat gestört → Fehler"; rm -f "$T/syn-500"
kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; SPID=''; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "failed:" "GhostChat weg → Fehler"
grep -rq tok123 "$KDL_LOG" "$T/acks" "$MX_LOG" 2>/dev/null; t $(( $? != 0 )) "Token nie im Protokoll"

# ---- GhostServers
: > "$T/i-pelican"; pel_php_boot() { [ "$2" = GN_SUB="$(cat "$T/pel-sub")" ] || echo falsch >> "$T/pel-falsch"; cat "$T/pel-antwort"; }
echo 12 > "$T/pel-sub"
for x in "fertig:0|done" "keins:0|done" "admin:3|manual:" "unklar:0|manual:" "mitnutzer:2|manual:2 Gameserver mit Mitnutzern gesperrt" "serverfehler:1|failed:" "|failed:"; do
    { [ -n "${x%%|*}" ] && echo "GNKDL=${x%%|*}" || echo "PHP Fatal"; } > "$T/pel-antwort"; jobs pelican:12; kdl_sync full; hat "$(ack 1)" "${x#*|}" "GhostServers: ${x%%|*}"
done
t "$(no "$T/pel-falsch")" "GhostServers: Nummer als Umgebung"
grep -q 'withForce\|forceDelete' <<<"$KDL_PEL_PHP"; t $(( $? != 0 )) "GhostServers: nie erzwungen"

# ---- GhostPad: nur nachsehen
: > "$T/i-docs"; DOCS_DATA=$T/docs; DOCS_HOST=pad.example; mkdir -p "$DOCS_DATA/data/sso_user/GhostID/12" "$DOCS_DATA/data/sso_block/ab"; : > "$DOCS_DATA/data/sso_user/GhostID/12/12.json"
echo '{"id":"12","provider":"GhostID"}' > "$DOCS_DATA/data/sso_block/ab/abSCHLUESSEL=.json"; echo '{"id":"99","provider":"GhostID"}' > "$DOCS_DATA/data/sso_block/ab/abANDERER=.json"
jobs docs:12 docs:7; kdl_sync full; hat "$(ack 1)" "manual:GhostPad" "GhostPad: Handarbeit statt Improvisation"; is "$(ack 2)" done "GhostPad: nie angemeldet = erledigt"
t $(( $(no "$DOCS_DATA/data/sso_user/GhostID/12/12.json") == 0 )) "GhostPad: nichts angefasst"
p=$(kdl_cmd pad 12); grep -q "abSCHLUESSEL=" <<<"$p" && ! grep -q ANDERER <<<"$p"; t $(( $? == 0 )) "pad: nur der Block dieses Kontos"
( kdl_cmd pad '../12' ) >/dev/null 2>&1; t $(( $? != 0 )) "pad: nur Nummern"

# ---- Postfach + Webmail
mkdir -p "$MP_VMAIL_DIR/u12/Maildir" "$MP_VMAIL_DIR/u123" "$T/ziel" "$RCW_STATE/db" "$RCW_DIR/bin"; ln -s "$T/ziel" "$MP_VMAIL_DIR/u14"; : > "$T/ziel/wichtig"
echo x > "$RCW_STATE/db/roundcube.sqlite"; : > "$RCW_DIR/bin/deluser.sh"; chmod +x "$RCW_DIR/bin/deluser.sh"; echo "mia@gn.example" > "$T/rc-users"; echo "tom@gn.example" >> "$T/rc-users"
rcw_run() { if [ "$1" = php ]; then echo "GNKDL=anzahl:$(grep -cx -- "${*: -1}" "$T/rc-users")"; else sed -i "/^$2\$/d" "$T/rc-users"; fi; }
jobs postfach:12:mia@gn.example postfach:14 postfach:15; kdl_sync full
is "$(ack 1)" done "Postfach: gelöscht"; t "$(no "$MP_VMAIL_DIR/u12")" "Maildir u12 weg"; t $(( $(no "$MP_VMAIL_DIR/u123") == 0 )) "Maildir u123 bleibt"; is "$(cat "$T/rc-users")" "tom@gn.example" "Webmail: nur diese Adresse"
hat "$(ack 2)" "manual:" "Postfach: Verknüpfung nie verfolgt"; t $(( $(no "$T/ziel/wichtig") == 0 )) "Ziel der Verknüpfung unberührt"; is "$(ack 3)" done "Postfach: keins"

# ---- GhostVPN: nur über KONTO_ID, nie über den Namen
: > "$T/i-vpn"; VPN_LOCK=$T/vpn.lock; mkdir -p "$T/peers"; echo 12 > "$T/peers/handy"; echo 13 > "$T/peers/mia-12"
vpn_peer_names() { ls "$T/peers"; }; vpn_peer_get() { cat "$T/peers/$1"; }; vpn_peer_file() { echo "$T/peers/$1"; }; vpn_peer_remove() { rm -f "$T/peers/$1"; }
jobs vpn:12; kdl_sync full; is "$(ack 1)" done "GhostVPN: erledigt"; is "$(ls "$T/peers")" mia-12 "GhostVPN: gleichnamiges Gerät eines anderen Kontos bleibt"

# ---- Rückmeldung geht verloren → Auftrag bleibt bei der Webseite offen, zweiter Lauf harmlos
ncu 12 user_oidc ''; jobs nextcloud:12; touch "$T/ack-weg"; kdl_sync full; is "$?" 1 "Rückmeldung verloren → Exit 1"; rm -f "$T/ack-weg"; kdl_sync full; is "$(ack 1)" done "danach: erledigt"
# „exit“/die in einem Dienst beendet nie den Lauf
nc_load() { die "kaputt"; }; jobs nextcloud:12 docs:7; kdl_sync full; hat "$(ack 1)" "failed:" "die im Dienst → Fehler"; is "$(ack 2)" done "nächster Auftrag läuft trotzdem"; nc_load() { :; }
# Text wird bereinigt
printf '7\t1\tböse $(rm) `x` <b>\n' > "$T/r.tsv"; x=$(kdl_py ack "$T/r.tsv"); <<<"$x" grep -q '"7":"b.*se (rm) x b"'; t $(( $? == 0 )) "Texte an die Webseite bereinigt"

# ---- Dienst nach „remove“ wieder da → Konten aus dem Lösch-Protokoll noch einmal
rm -f "$T/nachgelegt" "$T/i-docs"; jobs docs:7; kdl_sync auto; t "$(no "$T/nachgelegt")" "Dienst weg: nichts nachgelegt"
: > "$T/i-docs"; kdl_sync auto; is "$(cat "$T/nachgelegt" 2>/dev/null)" docs "Dienst wieder da: einmal nachgelegt"; kdl_sync auto; is "$(grep -c . "$T/nachgelegt")" 1 "… und nur einmal"

# ---- Schalter: fail closed
ncu 12 user_oidc ''; : > "$T/nc-geloescht"
for an in 'false' '1' '"true"' 'null'; do printf '{"v":1,"an":%s,"jobs":[{"id":1,"dienst":"nextcloud","sub":"12","adresse":""}]}' "$an" > "$T/export.json"; rm -f "$T/acks"; kdl_sync full; t $(( $(no "$T/acks") == 1 && ! $(wc -c < "$T/nc-geloescht") )) "Schalter $an: nichts ausgeführt"; done
printf '{"v":1,"jobs":[{"id":1,"dienst":"nextcloud","sub":"12","adresse":""}]}' > "$T/export.json"; kdl_sync full; t $(( ! $(wc -c < "$T/nc-geloescht") )) "Schalter fehlt in der Antwort: nichts"
jobs nextcloud:12; touch "$T/darf-nicht"; rm -f "$T/gefragt"; kdl_sync full; t $(( $(no "$T/acks") == 1 && ! $(wc -c < "$T/nc-geloescht") )) "angehalten/ausgeschaltet zwischen Liste und Ausführung: nichts"; is "$(cat "$T/gefragt")" 1 "vor dem Auftrag gefragt"; rm -f "$T/darf-nicht"
DARF="frei?"; kdl_sync full; t $(( ! $(wc -c < "$T/nc-geloescht") )) "nur ein genaues „frei“ zählt"; DARF=frei
# ---- Bremse: höchstens 10 Konten in 24 Stunden
KDL_BREMSE_N=10; rm -f "$KDL_BREMSE_F" "$T/bremse-gemeldet"; for i in $(seq 21 33); do ncu "$i" user_oidc ''; done; : > "$T/nc-geloescht"
jobs $(for i in $(seq 21 33); do echo "nextcloud:$i"; done) docs:21; : > "$OUT"; kdl_sync full
is "$(wc -l < "$T/nc-geloescht")" 10 "Bremse: genau 10 Konten"; is "$(ack 11)" fehlt "elftes Konto bleibt offen"; is "$(ack 14)" done "weiterer Dienst eines schon gezählten Kontos läuft"
t $(( $(no "$T/bremse-gemeldet") == 0 )) "der Webseite gemeldet"; grep -q "WARN Konto-Dienste angehalten" "$OUT"; t $(( $? == 0 )) "Warnung"; is "$(stat -c %a "$KDL_BREMSE_F")" 600 "Zähler 0600"
kdl_sync full; is "$(sort -u "$T/nc-geloescht" | wc -l)" 10 "nächster Lauf: weiter angehalten"
python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d={k:v-86401 for k,v in d.items()}; json.dump(d,open(f,"w"))' "$KDL_BREMSE_F"; jobs nextcloud:31 nextcloud:32 nextcloud:33; kdl_sync full; is "$(sort -u "$T/nc-geloescht" | wc -l)" 13 "nach 24 Stunden geht es weiter"
ncu 40 user_oidc ''; jobs nextcloud:40; for x in 'kaputt' '[]' '{"40":"x"}'; do echo "$x" > "$KDL_BREMSE_F"; kdl_sync full; done; grep -qx 40 "$T/nc-geloescht"; t $(( $? != 0 )) "Zähler unlesbar: nichts gelöscht"
rm -f "$KDL_BREMSE_F"; ln -s "$T/woanders" "$KDL_BREMSE_F"; kdl_sync full; grep -qx 40 "$T/nc-geloescht"; t $(( $? != 0 )) "Zähler als Verknüpfung: nichts gelöscht"; rm -f "$KDL_BREMSE_F"; KDL_BREMSE_N=1000
# ---- Zeitgrenze je Auftrag; eigene Sperre
kdl_do_alt=$(declare -f kdl_do_docs); kdl_do_docs() { ( sleep 30.7171; echo spaet > "$T/spaet" ) & wait; }
KDL_ZEIT=1; jobs docs:7 nextcloud:40; t0=$(date +%s); kdl_sync full; t $(( $(date +%s) - t0 < 15 )) "Zeitgrenze greift"; hat "$(ack 1)" "wait:Zeitgrenze" "Zeitgrenze → läuft noch, wird wiederholt"; is "$(ack 2)" done "nächster Auftrag läuft trotzdem"
pgrep -f "sleep 30[.]7171" >/dev/null; t $(( $? != 0 )) "Kindprozesse beendet"; eval "$kdl_do_alt"; KDL_ZEIT=600
mkdir -p "$T/ncd/data/41"; NC_DATA=$T/ncd; jobs nextcloud:41; kdl_sync full; hat "$(ack 1)" "wait:GhostCloud: Dateien" "GhostCloud: Konto weg, Dateien noch da → läuft noch, nicht erledigt"; rmdir "$T/ncd/data/41"; rm -f "$T/acks"; kdl_sync full; is "$(ack 1)" done "GhostCloud: Dateien weg → erledigt"
exec 210>"$GN_LOCK_FILE"; flock -n 210; ncu 42 user_oidc ''
for x in "nextcloud update" "update " "nc werkzeug"; do printf '1 %s 5\n' "$x" > "$GN_LOCK_FILE"; jobs nextcloud:42; kdl_sync full; is "$(ack 1)" fehlt "GhostCloud ausgelassen während: $x"; done
printf '1 mastodon update 5\n' > "$GN_LOCK_FILE"; jobs mastodon:12 nextcloud:42; echo da:900 > "$T/m-12"; : > "$T/m-calls"; kdl_sync full; is "$(ack 2)" done "Update eines anderen Dienstes hält die GhostCloud nicht auf"; t $(( ! $(wc -c < "$T/m-calls") )) "GhostSocials ausgelassen, solange es aktualisiert wird"
flock -u 210; exec 210>&-; rm -f "$T/acks"; kdl_sync full; is "$(ack 1)" done "danach läuft GhostSocials"
( eval "$(root_func gn_lock_readonly)"; CMD=konto-dienste; for a in auto sync status pad; do ARGS=("$a"); gn_lock_readonly || exit 1; done ); t $(( $? == 0 )) "nimmt nie die globale Sperre"
# ---- Postfach über die Webseite
jobs mailcow:12; kdl_sync full; is "$(ack 1)" done "GhostMail: angestoßen"; is "$(cat "$T/mail")" 1 "GhostMail: nur die Auftragsnummer"; echo 3 > "$T/mail-rc"; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "manual:Text der Webseite" "GhostMail: von Hand"; echo 9 > "$T/mail-rc"; rm -f "$T/acks"; kdl_sync full; hat "$(ack 1)" "failed:" "GhostMail: alles andere ist ein Fehler"
x=$(root_grep -A3 -F 'ghostnode-konto-dienste.log {'); grep -q 'rotate 14' <<<"$x"; t $(( $? == 0 )) "Protokoll: 14 Tage"

# ---- Einbindung
s=$(kdl_cmd status); grep -q "4 offen · 2 von Hand" <<<"$s"; t $(( $? == 0 )) "status"
grep -q 'konto-dienste) kdl_cmd' "$RSRC"; t $(( $? == 0 )) "Befehl im Verteiler"
root_grep -q "\['bash', ROOT_SCRIPT, 'konto-dienste', 'auto'\]" && root_grep -q "    try: kdl_tick()"; t $(( $? == 0 )) "Agent: jede Minute"
grep -q '\beval\b' <(root_block kontodienste | grep -v '^#'); t $(( $? != 0 )) "kein eval im Block"
echo "kontodienste_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
