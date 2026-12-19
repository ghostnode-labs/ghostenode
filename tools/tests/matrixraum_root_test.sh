#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostChat-Konsolenräume. Die urllib-Attrappe prüft die tatsächlichen Requests ohne Netz und ohne Synapse.
# shellcheck disable=SC2034,SC2317,SC2319,SC1111
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
CONF_DIR=$T MX_LOG=$T/matrix.log MX_EXCLUDE=$T/exclude.json MX_HOME=$T DOMAIN=gn.example
eval "$(root_block matrix)"
conf_source_ok() { return 0; }
die() { echo "$*" >&2; exit 1; }
: > "$MX_CONF"
printf "MX_ADMIN_TOKEN='Platzhalter-Zugang'\n" > "$MX_ENV"
printf '{"v":1,"rooms":["!aus:gn.example"]}\n' > "$MX_EXCLUDE"
export REQUESTS=$T/requests
python3() { printf '%s\n' "$@" >> "$T/argv"; command python3 "$@"; }
MX_PY="$(cat <<'PY'
import os, urllib.request, json
from io import BytesIO
class Mock:
    def open(self, req, timeout):
        token = "Platzhalter-" + "Zugang"
        assert req.get_header("Authorization") == "Bearer " + token
        assert req.host == "127.0.0.1:18130"
        p, m = req.selector, req.get_method()
        body = json.loads(req.data) if req.data else {}
        with open(os.environ["REQUESTS"], "a") as f: print(m, p, json.dumps(body), file=f)
        r = BytesIO()
        r.status = 200
        if p == "/_matrix/client/v3/createRoom":
            assert m == "POST"
            assert body["creation_content"] == {"dev.ghostnode-labs.console": True}
            public = body["name"] == "Treff"
            mode = "public" if public else "private"
            assert body["visibility"] == mode and body["preset"] == mode + "_chat"
            if public: assert body["topic"] == "Ideen & Fragen"
            if body["name"] == "Gast":
                assert body["invite"] == ["@gast1:gn.example"] and body["power_level_content_override"] == {"users": {"@gnsystem:gn.example": 100, "@gast1:gn.example": 100}}
            else: assert "invite" not in body
            data = {"room_id":"!abend:gn.example"}
            if body["name"] == "Fehler":
                r.status, data = 403, {"error": token}
        elif p == "/_synapse/admin/v1/users/%40gnsystem%3Agn.example/joined_rooms":
            data = {"joined_rooms":["!"+x+":gn.example" for x in ("abend","aus","marke","parent","fremd","andere","thema","alt")]}
        elif p.endswith("/state"):
            assert m == "GET"
            kind = p.split("%21")[1].split("%3A")[0]
            def event(t, c, k=""):
                return {"type":t,"content":c,"state_key":k,"sender":"@gnsystem:gn.example"}
            first = event("m.room.create", {"dev.ghostnode-labs.console": kind != "andere"})
            if kind == "fremd": first["sender"] = "@gast:gn.example"
            state = [first, event("m.room.name", {"name":kind})]
            if kind == "marke": state.append(event("dev.ghostnode-labs.adult", {}, "x"))
            if kind == "parent": state.append(event("m.space.parent", {}, "!aus:gn.example"))
            if kind == "thema": state.append(event("m.room.topic", {"topic":"18 +"}))
            data = {"state":state}
        elif p.endswith("/block") and m == "GET": data = {"block":"%21alt" in p}
        elif p == "/_matrix/client/v3/directory/list/room/%21abend%3Agn.example":
            assert m == "PUT" and body == {"visibility":"private"}
            data = {}
        elif p == "/_synapse/admin/v1/rooms/%21abend%3Agn.example/block":
            assert m == "PUT" and body == {"block":True}
            data = {"block":True}
        else: raise AssertionError()
        r.write(json.dumps(data).encode())
        r.seek(0)
        return r
urllib.request.build_opener = lambda *a: Mock()
PY
)"$'\n'"$MX_PY"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS+1)); else FAILN=$((FAILN+1)); echo "✖ $2"; fi; }
run() { : > "$REQUESTS"; ( ARGS=(raum "$@"); cmd_matrix ) > "$T/out" 2>&1; local rc=$?; cat "$T/out" >> "$T/all"; return "$rc"; }
eval "$(sed -n '/^_ghostnode() {/,/^}/p' "$ROOT_ENTRY")"
COMP_WORDS=(ghostnode matrix raum neu Treff --); COMP_CWORD=5; COMPREPLY=()
_ghostnode
[[ " ${COMPREPLY[*]} " == *" --thema= "* && " ${COMPREPLY[*]} " == *" --oeffentlich "* ]]; t $(( $? == 0 )) "Tab-Vervollständigung nach Name"
run neu "Abend Runde" && grep -q '!abend:gn.example' "$T/out"; t $(( $? == 0 )) "privater Raum"
run neu Treff --oeffentlich '--thema=Ideen & Fragen'; t $(( $? == 0 )) "öffentlich mit Thema"
run neu Gast --einladen=@gast1:gn.example; t $(( $? == 0 )) "privater Raum mit Einladung, Eingeladene ist Raum-Admin"
for bad in 'gast1' '@Gast1:gn.example' '@a:b c' '@a;id:gn.example'; do
    ! run neu Gast "--einladen=$bad" && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Einladen nur mit gültiger Matrix-ID ($bad)"
done
! run neu Gast --einladen=@a:gn.example --einladen=@b:gn.example && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Einladen nur einmal"
for hint in '🔞' '18+' '１８ ＋' 'ab 18' 'Ü18' '18 and up' 'F.S.K. 18' '18 Plus' 'NSFW' 'Adult' 'nur für Erwachsene' 'GhostStrip'; do
    ! run neu "Team $hint" && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Name gesperrt ($hint)"
    ! run neu Team "--thema=$hint" --oeffentlich && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Thema gesperrt ($hint)"
done
for bad in '' '   ' --adult --18 $'Zeile\nZwei'; do
    ! run neu "$bad" && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Name ungültig"
done
! run neu Team --adult && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "keine zusätzlichen Schalter"
! run neu Fehler && grep -q 403 "$T/out"; t $(( $? == 0 )) "API-Fehler sichtbar"
run liste && [ "$(wc -l < "$T/out")" -eq 2 ] && grep -q 'aktiv.*abend' "$T/out" && grep -q 'archiviert.*alt' "$T/out" && ! grep -q '%21aus' "$REQUESTS"
t $(( $? == 0 )) "Liste nur erlaubte Konsolenräume mit Status"
for id in aus marke parent fremd andere thema; do
    ! run archiv "!$id:gn.example" && ! grep -Eq '^(PUT|DELETE|POST)' "$REQUESTS"; t $(( $? == 0 )) "Archiv verweigert ($id)"
done
run archiv '!abend:gn.example' && [ "$(grep -c '^PUT' "$REQUESTS")" -eq 2 ] && ! grep -q DELETE "$REQUESTS"
t $(( $? == 0 )) "Archiv entfernt nur Verzeichniseintrag und sperrt"
echo '{}' > "$MX_EXCLUDE"
! run archiv '!abend:gn.example' && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "defekte Ausschlussliste"
: > "$MX_ENV"
! run neu Treff && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "ohne Token kein Aufruf"
! grep -q 'Platzhalter-Zugang' "$T/all" "$T/argv" "$MX_LOG"; t $(( $? == 0 )) "Token nie in argv, Ausgabe oder Log"
echo "matrixraum_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" -eq 0 ]
