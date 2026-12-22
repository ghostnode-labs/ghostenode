#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostChat Standard-Space („ghostnode matrix standard“). Die urllib-Attrappe prüft die tatsächlichen Requests ohne Netz und ohne Synapse.
# shellcheck disable=SC2034,SC2317,SC2319,SC1111
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
CONF_DIR=$T MX_LOG=$T/matrix.log MX_EXCLUDE=$T/exclude.json MX_HOME=$T DOMAIN=gn.example MX_DATA=$T/data MX_STD_PAUSE=0
export MX_STD_PAUSE
eval "$(root_block matrix)"
conf_source_ok() { return 0; }
die() { echo "$*" >&2; exit 1; }
ok() { echo "OK $*"; }; warn() { echo "WARN $*"; }
chown() { :; }
install() { local a=() ; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m|-o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done; mkdir -p "${a[@]}"; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
mx_dc() { echo "dc $*" >> "$T/dc"; }
mx_hs_yaml() { echo "# stub"; echo "server_name: x"; mx_std_yaml; }   # echter Block-Aufruf: ${std} in mx_hs_yaml, unten gegen den Quelltext geprüft
MX_COMPOSE_DIR=$T/compose
mx_calls_files() { :; }; mx_raum_files() { :; }; mx_compose_yml() { echo "# compose stub"; }   # mx_std_apply geht über das echte mx_files
mkdir -p "$T/data/synapse"; echo "# alt" > "$T/data/synapse/homeserver.yaml"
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
        r = BytesIO(); r.status = 200
        bot = "@gnsystem:gn.example"
        def event(t, c, k="", s=bot): return {"type": t, "content": c, "state_key": k, "sender": s}
        data = {}
        if p == "/_matrix/client/v3/createRoom":
            assert m == "POST" and body["visibility"] == "private" and body["preset"] == "public_chat"
            assert body["creation_content"] == {"type": "m.space", "m.federate": False, "dev.ghostnode-labs.standard": True}
            assert body["power_level_content_override"] == {"events_default": 100}
            data = {"room_id": "!std:gn.example"}
        elif p.startswith("/_synapse/admin/v1/rooms/") and p.endswith("/state"):
            kind = p.split("%21")[1].split("%3A")[0]
            if kind == "weg": r.status, data = 404, {}
            elif kind in ("std", "stdaus"):
                cc = {"type": "m.space", "dev.ghostnode-labs.standard": True}
                if kind == "stdaus": cc = {"type": "m.space"}
                state = [event("m.room.create", cc), event("m.room.name", {"name": os.environ.get("MOCK_NAME", "GhostNode")})]
                state.append(event("m.space.child", {"via": ["gn.example"]}, "!abend:gn.example"))
                state.append(event("m.space.child", {}, "!alt:gn.example"))
                data = {"state": state}
            else:
                first = event("m.room.create", {"dev.ghostnode-labs.console": kind != "andere"})
                if kind == "fremd": first["sender"] = "@gast:gn.example"
                if kind == "spaceraum": first["content"]["type"] = "m.space"
                state = [first, event("m.room.name", {"name": kind})]
                if kind == "marke": state.append(event("dev.ghostnode-labs.adult", {}, "x"))
                if kind == "parent": state.append(event("m.space.parent", {}, "!aus:gn.example"))
                if kind == "thema": state.append(event("m.room.topic", {"topic": "18 +"}))
                data = {"state": state}
        elif p.endswith("/members"): data = {"members": ["@alt:gn.example", "@gnsystem:gn.example"]}
        elif p.startswith("/_synapse/admin/v1/rooms/%21std%3Agn.example") and m == "GET": data = {"joined_members": 5, "joined_local_members": 5}
        elif p.startswith("/_synapse/admin/v2/users?"):
            def u(n, **k): return dict({"name": "@%s:gn.example" % n}, **k)
            data = {"users": [u("gnsystem"), u("alt"), u("neu1"), u("neu2"), u("fehler"), u("discord_123456789012345678"), u("telegram_55"),
                              u("telegram_channel-77"), u("gnbruecke_discord"), u("gesperrt", locked=True), u("dienst", appservice_id="x"),
                              u("bot1", user_type="bot")]}
        elif p.startswith("/_synapse/admin/v1/join/"):
            assert m == "POST"
            if body["user_id"] == "@fehler:gn.example": r.status, data = 500, {}
        elif p.startswith("/_matrix/client/v3/rooms/%21std%3Agn.example/state/m.room.name"): assert m == "PUT"
        elif p.startswith("/_matrix/client/v3/rooms/%21std%3Agn.example/state/m.space.child/"): assert m == "PUT"
        elif p == "/_synapse/admin/v1/users/%40gnsystem%3Agn.example/joined_rooms":
            data = {"joined_rooms": ["!" + x + ":gn.example" for x in ("abend", "aus", "marke", "parent", "fremd", "andere", "thema", "spaceraum", "std")]}
        else: raise AssertionError(p)
        r.write(json.dumps(data).encode()); r.seek(0)
        return r
urllib.request.build_opener = lambda *a: Mock()
PY
)"$'\n'"$MX_PY"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS+1)); else FAILN=$((FAILN+1)); echo "✖ $2"; fi; }
run() { : > "$REQUESTS"; ( ARGS=(standard "$@"); cmd_matrix ) > "$T/out" 2>&1; local rc=$?; cat "$T/out" >> "$T/all"; mx_load_conf; return "$rc"; }
mx_load_conf() { MX_STD_ID=''; MX_STD_AUTO=''; . "$MX_CONF"; }
reqs() { grep -c "$1" "$REQUESTS"; }
# Tab-Vervollständigung und Hilfe
eval "$(sed -n '/^_ghostnode() {/,/^}/p' "$ROOT_ENTRY")"
COMP_WORDS=(ghostnode matrix standard ""); COMP_CWORD=3; COMPREPLY=(); _ghostnode
[[ " ${COMPREPLY[*]} " == *" einrichten "* && " ${COMPREPLY[*]} " == *" raum-dazu "* && " ${COMPREPLY[*]} " == *" aus "* ]]; t $(( $? == 0 )) "Tab-Vervollständigung standard"
COMP_WORDS=(ghostnode matrix standard einrichten --); COMP_CWORD=4; COMPREPLY=(); _ghostnode
[[ " ${COMPREPLY[*]} " == *" --name= "* ]]; t $(( $? == 0 )) "Tab-Vervollständigung --name="
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'matrix standard \[status|einrichten' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt matrix standard"
grep -q '\${std}\${mxb_as}\$oidc' "$(root_src_file)"; t $(( $? == 0 )) "homeserver.yaml-Erzeugung enthält den Standard-Space-Block"
# Einrichten
run einrichten; rc=$?; cp "$T/out" "$T/out1"
[ "$rc" -eq 0 ] && [ "$(reqs createRoom)" -eq 1 ] && [ "$MX_STD_ID" = '!std:gn.example' ] && [ "$MX_STD_AUTO" = 1 ]; t $(( $? == 0 )) "einrichten legt den Space an und speichert Zustand"
grep -q '^auto_join_rooms:' "$T/data/synapse/homeserver.yaml" && grep -q '"!std:gn.example"' "$T/data/synapse/homeserver.yaml" && grep -q '^autocreate_auto_join_rooms: false' "$T/data/synapse/homeserver.yaml"; t $(( $? == 0 )) "homeserver.yaml enthält auto_join_rooms"
[ "$(grep -c restart "$T/dc")" -eq 1 ]; t $(( $? == 0 )) "Synapse einmal neu gestartet"
for u in neu1 neu2 fehler; do grep -q "^POST /_synapse/admin/v1/join/%21std%3Agn.example {\"user_id\": \"@$u:gn.example\"}" "$REQUESTS"; t $(( $? == 0 )) "Bestandskonto geholt ($u)"; done
for u in alt gnsystem discord_123456789012345678 telegram_55 telegram_channel-77 gnbruecke_discord gesperrt dienst bot1; do ! grep -q "join/.*@$u:" "$REQUESTS"; t $(( $? == 0 )) "nicht geholt ($u)"; done
grep -q "2 geholt, 1 schon Mitglied, 8 übersprungen.*1 Fehler" "$T/out1"; t $(( $? == 0 )) "Zählung ohne Abbruch bei Fehler"
# idempotent
run einrichten; rc=$?
[ "$rc" -eq 0 ] && [ "$(reqs createRoom)" -eq 0 ] && [ "$(grep -c restart "$T/dc")" -eq 1 ] && ! grep -q "m.room.name" "$REQUESTS"; t $(( $? == 0 )) "einrichten idempotent (kein neuer Space, kein Neustart, kein Umbenennen)"
MOCK_NAME=Alt run einrichten --name=Neu; export MOCK_NAME=Alt
grep -q '^PUT /_matrix/client/v3/rooms/%21std%3Agn.example/state/m.room.name {"name": "Neu"}' "$REQUESTS" && [ "$(reqs createRoom)" -eq 0 ]; t $(( $? == 0 )) "Name änderbar"
unset MOCK_NAME
# Namen mit 18+-Hinweis, falsche Optionen
for hint in '🔞' '18+' 'ab 18' 'NSFW' 'GhostStrip' 'Adult'; do
    ! run einrichten "--name=Raum $hint" && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Name mit 18+-Hinweis abgelehnt ($hint)"
done
for bad in '--name=' '--name=   ' --x '--name=-n'; do ! run einrichten "$bad" && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "ungültige Angabe ($bad)"; done
# Raum dazu / weg
run raum-dazu '!abend:gn.example'
grep -q '^PUT /_matrix/client/v3/rooms/%21std%3Agn.example/state/m.space.child/%21abend%3Agn.example {"via": \["gn.example"\]}' "$REQUESTS"; t $(( $? == 0 )) "Konsolenraum wird Kind"
for id in aus marke parent fremd andere thema spaceraum std unbekannt; do
    ! run raum-dazu "!$id:gn.example" && ! grep -q '^PUT' "$REQUESTS"; t $(( $? == 0 )) "kein Kind: $id"
done
! run raum-dazu 'kein-id' && ! grep -q '^PUT' "$REQUESTS"; t $(( $? == 0 )) "ungültige Raum-ID"
run raum-weg '!abend:gn.example'; grep -q 'm.space.child/%21abend%3Agn.example {}$' "$REQUESTS"; t $(( $? == 0 )) "raum-weg entfernt das Kind"
# Status
run status; grep -q '!std:gn.example' "$T/out" && grep -q 'Name:  *GhostNode' "$T/out" && grep -q 'Mitglieder:  5' "$T/out" && grep -q 'Räume:  *1' "$T/out" && grep -q '!abend:gn.example' "$T/out" && ! grep -q '!alt:gn' "$T/out" && grep -q 'Automatisch beitreten: an' "$T/out"
t $(( $? == 0 )) "status zeigt Space, Name, Mitglieder, Kinder, auto_join"
# aus
run aus; rc=$?
[ "$rc" -eq 0 ] && grep -q '^auto_join_rooms: \[\]' "$T/data/synapse/homeserver.yaml" && ! grep -q '"!std' "$T/data/synapse/homeserver.yaml" && [ "$MX_STD_AUTO" = 0 ] && [ "$MX_STD_ID" = '!std:gn.example' ] && [ "$(grep -c restart "$T/dc")" -eq 2 ] && [ ! -s "$REQUESTS" ]
t $(( $? == 0 )) "aus: Liste leer, Space bleibt, nichts gelöscht"
run status; grep -q 'Automatisch beitreten: aus' "$T/out"; t $(( $? == 0 )) "status nach aus"
# Space darf nie 18+/ausgeschlossen sein
printf '{"v":1,"rooms":["!aus:gn.example","!std:gn.example"]}\n' > "$MX_EXCLUDE"
! run einrichten && ! grep -Eq '^(POST|PUT)' "$REQUESTS"; t $(( $? == 0 )) "Space in der Ausschlussliste: einrichten verweigert, niemand geholt"
MX_STD_AUTO=1 mx_std_yaml | grep -q '^auto_join_rooms: \[\]'; t $(( $? == 0 )) "ausgeschlossener Raum nie als auto_join"
printf '{"v":1,"rooms":["!aus:gn.example"]}\n' > "$MX_EXCLUDE"
# Not-Aus
: > "$T/panik-down"
! run einrichten && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "Not-Aus: nichts angelegt"
rm -f "$T/panik-down"
# kein Token
: > "$MX_ENV"; ! run einrichten && [ ! -s "$REQUESTS" ]; t $(( $? == 0 )) "ohne Token kein Aufruf"
! grep -q 'Platzhalter-Zugang' "$T/all" "$T/argv" "$MX_LOG" "$MX_CONF" "$T/data/synapse/homeserver.yaml"; t $(( $? == 0 )) "Token nie in argv, Ausgabe, Log oder Dateien"
echo "matrixstandard_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" -eq 0 ]
