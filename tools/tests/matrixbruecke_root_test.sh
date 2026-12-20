#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-matrixbruecke“ (🔗 GhostChat ↔ Discord/Telegram) – nur Mocks: kein Docker, kein Netz, keine echte Datenbank, kein echtes
# Synapse und keine echte Brücke (ein kleiner Python-Server auf 127.0.0.1 spielt Synapse-Client-/Admin-/Appservice-Schnittstelle und die
# Bereitstellungs-Schnittstelle der Brücken nach). Prüft Pins, Registrierung (Namensraum ohne gnsystem), Einstellungen (nur Relay), Compose,
# Einschalten, Anmeldung (Token nie in argv), Verbinden/Trennen, 🔞-/E2E-Ablehnung, Dauerprüfung (sofort trennen), Not-Aus, Ausschluss-Liste
# nicht lesbar (fail closed), fremde Räume des Bots, 🔞-Abgleich entfernt Brücken-Konten, Backup-Hook.
# Aufruf: bash tools/tests/matrixbruecke_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); SRV_PID=""
cleanup() { [ -n "$SRV_PID" ] && kill "$SRV_PID" 2>/dev/null; [ -n "${KEEP:-}" ] || rm -rf "$T"; }
trap cleanup EXIT; [ -n "${KEEP:-}" ] && echo "T=$T"
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
MOD="$HERE/../../server/module/72-matrixbruecke.sh"; MXMOD="$HERE/../../server/module/71-matrix.sh"
eval "$(root_func conf_source_ok)"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

# ---- Einbindung, Hilfe, Sperre, Vervollständigung
bash -n "$MOD"; t $(( $? == 0 )) "bash -n 72-matrixbruecke.sh"
grep -q '^gn_modul_ok 72-matrixbruecke.sh && \. "\$GN_MOD_DIR/72-matrixbruecke.sh"   # gn-matrixbruecke' "$RSRC" \
    && [ "$(grep -n 'gn_modul_ok 72-matrixbruecke' "$RSRC" | cut -d: -f1)" -gt "$(grep -n 'gn_modul_ok 71-matrix.sh' "$RSRC" | cut -d: -f1)" ]; t $(( $? == 0 )) "Modul wird nach 71-matrix.sh geladen"
grep -q 'bruecke|bruecken|brücke|brücken|bridge) declare -F mxb_cmd' "$MXMOD"; t $(( $? == 0 )) "Befehl „ghostnode matrix bruecke“"
grep -qE 'bruecke\|bruecken\) case "\$\{ARGS\[1\]:-status\}" in auto\|status\) return 0' "$RSRC"; t $(( $? == 0 )) "Wache (bruecke auto) ohne globale Sperre (eigene Sperre)"
grep -q 'compgen -W "an aus zugang abmelden verbinden trennen logs"' "$RSRC" && grep -q 'compgen -W "status pruefen discord telegram"' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'matrix bruecke \[status|pruefen !RAUM|discord|telegram an|aus|zugang' <<<"$HELP" && grep -q 'Discord: USA/CLOUD Act' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt den Befehl (und den CLOUD-Act-Hinweis)"
grep -q 'mxb_vorbereiten "\$switch"' "$MXMOD" && grep -q 'mxb_nach_start || true' "$MXMOD" && grep -q 'mxb_entfernen; fi' "$MXMOD"; t $(( $? == 0 )) "install/update/remove von GhostChat binden die Brücken ein"

# ---- feste Werte
eval "$(grep -E '^MXB_(DISCORD|TELEGRAM)_(VERSION|IMAGE)=' "$MOD")"
eval "$(grep -E '^MX_(VERSION|IMAGE|PG_IMAGE|ELEMENT_VERSION|ELEMENT_SHA256)=' "$MXMOD" | sed 's/[[:space:]]*#.*$//')"
[[ "$MXB_DISCORD_IMAGE" == dock.mau.dev/mautrix/discord:v0.7.7@sha256:* ]] && [[ "$MXB_TELEGRAM_IMAGE" == dock.mau.dev/mautrix/telegram:v0.2611.0@sha256:* ]]
t $(( $? == 0 )) "Brücken: offizielle Abbilder (dock.mau.dev) mit Tag + Digest"

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
MX_DATA=$T/data; MX_COMPOSE_DIR=$T/compose; MX_WEB_ROOT=$T/www/chat; MX_STATE=$T/state/matrix.json; MX_SAFETY=$T/state/safety.json; MX_LOG=$T/matrix.log
MX_RAUM_SRC=$HERE/../../server/libexec/gn_raumrechte.py   # 💬 Synapse-Modul „Räume erstellen“ aus dem Checkout
MX_STRIP_STATE=$T/state/matrix-strip.json; MX_EXCLUDE=$T/state/matrix-ausschluss.json; MX_STRIP_LOCKF=$T/strip.lock; MX_DR_PANIK=$T/dr-panik-down
MX_UNIT_DIR=$T/systemd; MX_NGINX_DIR=$T/nginx; MX_LE_LIVE=$T/le; MX_BACKUPS=$T/backups; MX_BACKUP_BIN=$T/ghostnode-backup; MX_LOCK=$T/matrix.lock
MXB_STATE=$T/state/matrix-bruecken.json; MXB_LOCKF=$T/bruecke.lock
mkdir -p "$T/state" "$MX_UNIT_DIR" "$T/web/tools" "$MX_BACKUPS" "$MX_COMPOSE_DIR"
eval "$(root_block matrix)"
eval "$(root_block matrixbruecke)"
declare -F mxb_cmd mxb_an mxb_verbinden mxb_trennen mxb_wache mxb_reg_yaml mxb_cfg_discord mxb_cfg_telegram mxb_compose_services >/dev/null; t $(( $? == 0 )) "gn-matrixbruecke-Block gefunden"
mxb_pins_ok 2>/dev/null; t $(( $? == 0 )) "Pins gültig"
( MXB_DISCORD_IMAGE=dock.mau.dev/mautrix/discord:latest; mxb_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Abbild ohne Digest → abgelehnt"
( MXB_TELEGRAM_IMAGE=docker.io/fremd/telegram:v0.2611.0@sha256:$(printf '%064d' 0); mxb_pins_ok 2>/dev/null ); t $(( $? != 0 )) "fremde Registry → abgelehnt"
( MXB_DISCORD_IMAGE=${MXB_DISCORD_IMAGE/v0.7.7/v0.7.6}; mxb_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Tag passt nicht zur Version → abgelehnt"

# ---- Umgebung (Mocks)
OUT=$T/out.log; ARGV=$T/argv.log; LOG=$T/act.log; : > "$OUT"; : > "$ARGV"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; step() { echo "STEP $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
DOMAIN=gn.example; HAS_SYSTEMD=1; YES=0; APP_USER=ghostnode; WEB_DIR=$T/web; : > "$WEB_DIR/tools/matrix-oidc.php"
WANT="web cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
svc() { echo "svc $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; echo "systemctl $*" >> "$ARGV"; return 0; }
ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }
chown() { :; }
install() { local a=(); while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m|-o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    local m; for m in "${a[@]}"; do mkdir -p "$m"; done; }
setsid() { [ "${1:-}" = -w ] && shift; "$@"; }
timeout() { shift; "$@"; }
sleep() { :; }
docker() { echo "docker $*" >> "$ARGV"; echo "docker $*" >> "$LOG"
    if [[ " $* " == *" exec -T db psql "* ]] && [[ " $* " != *" -tAc "* ]]; then cat >> "$T/psql.in"; fi
    [[ " $* " == *" -tAc "* ]] && echo "${DB_HAVE:-}"
    return 0; }
python3() { printf 'python3' >> "$ARGV"; printf ' %q' "$@" | cut -c1-400 >> "$ARGV"; echo >> "$ARGV"; command python3 "$@"; }
runuser() { while [ $# -gt 0 ] && [ "$1" != -- ]; do shift; done; shift; echo "$*" >> "$ARGV"; "$@"; }
PANIK=false; SITE_DENY=""
php() { case "$1" in
    *matrix-oidc.php) case "$2" in
        zustand) [ "$PANIK" = kaputt ] && return 1; echo "{\"v\":1,\"panik\":$PANIK,\"wartung\":false}" ;;
        bruecke-pruefen) [ "$SITE_DENY" = kaputt ] && return 1; shift 2; command python3 -I -c 'import json,sys; d=sys.argv[1].split(","); print(json.dumps({"v":1,"erlaubt":{r: r not in d for r in sys.argv[2:]}}))' "$SITE_DENY" "$@" ;;
        esac ;;
    esac; }

# ---- Attrappe: Synapse (Client/Admin/Appservice) + Bereitstellung der Brücken, Zustand in $T/syn.json
cat > "$T/fakesyn.py" <<'PY'
import json, re, sys, urllib.parse
from http.server import BaseHTTPRequestHandler, HTTPServer
F = sys.argv[1]
def load(): return json.load(open(F))
def save(d): json.dump(d, open(F, "w"))
class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, obj):
        b = json.dumps(obj).encode(); self.send_response(code); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
    def body(self):
        n = int(self.headers.get("Content-Length") or 0); return json.loads(self.rfile.read(n) or b"{}") if n else {}
    def who(self, d, qs):   # → (Benutzer, Appservice-Name|None) oder (None, None)
        a = self.headers.get("Authorization", "")[7:]
        if a in d["tokens"]: return d["tokens"][a], None
        for name, s in d.get("as", {}).items():
            if a == s["token"]:
                u = qs.get("user_id", [s["bot"]])[0]
                return (u, name) if u == s["bot"] or re.fullmatch(s["ns"], u) else (None, None)
        return None, None
    def m(self, r, u): return r["state"].get("m.room.member\x00" + u, {}).get("content", {}).get("membership")
    def setm(self, r, u, mem, by): r["state"]["m.room.member\x00" + u] = {"content": {"membership": mem}, "sender": by}
    def route(self, method):
        d = load(); p = urllib.parse.urlparse(self.path); path = urllib.parse.unquote(p.path); qs = urllib.parse.parse_qs(p.query)
        b = self.body() if method in ("POST", "PUT", "DELETE") else {}
        d.setdefault("calls", []).append([method, self.path, b]); save(d); d = load()
        if path == "/health": return self.send(200, {})
        if path == "/_matrix/mau/live": return self.send(200, {})
        if path.startswith("/_matrix/provision/"):
            if self.headers.get("Authorization", "") != "Bearer " + d.get("prov", ""): return self.send(401, {"errcode": "M_UNKNOWN_TOKEN"})
            if path == "/_matrix/provision/v1/login/token":
                if not b.get("token", "").startswith("Bot "): return self.send(401, {})
                d["logins"].append(["discord", qs.get("user_id", [""])[0], b["token"][4:]]); save(d); return self.send(200, {"success": True, "id": "99", "username": "GhostChatBruecke"})
            if path == "/_matrix/provision/v3/login/start/bot": return self.send(200, {"login_id": "L1", "type": "user_input", "step_id": "fi.mau.telegram.login.bot_token", "txn_id": "t1", "user_input": {"fields": [{"id": "fi.mau.telegram.login.bot_token"}]}})
            if path == "/_matrix/provision/v3/login/step/L1/fi.mau.telegram.login.bot_token/user_input":
                d["logins"].append(["telegram", qs.get("user_id", [""])[0], b.get("fi.mau.telegram.login.bot_token", "")]); save(d)
                return self.send(200, {"login_id": "L1", "type": "complete", "complete": {"user_login_id": "7654321"}})
            return self.send(404, {})
        me, asn = self.who(d, qs)
        if not me: return self.send(401, {"errcode": "M_UNKNOWN_TOKEN"})
        R = d["rooms"]
        if path == "/_synapse/admin/v2/users" and method == "GET":   # Liste (Filter „name“ = Teil des Namens)
            nm = qs.get("name", [""])[0]
            return self.send(200, {"users": [{"name": k} for k in sorted(d["users"]) if nm in k.split(":")[0]], "total": len(d["users"])})
        m = re.fullmatch(r"/_synapse/admin/v2/users/(.+)", path)
        if m and method == "GET":
            u = d["users"].get(m.group(1)); return self.send(200, u) if u is not None else self.send(404, {})
        m = re.fullmatch(r"/_synapse/admin/v1/users/(.+)/override_ratelimit", path)
        if m: return self.send(200, {})
        m = re.fullmatch(r"/_synapse/admin/v1/rooms/([^/]+)/(state|block|make_room_admin)", path)
        if m:
            rid = m.group(1); r = R.get(rid)
            if not r: return self.send(404, {"errcode": "M_NOT_FOUND"})
            if m.group(2) == "state": return self.send(200, {"state": [{"type": k.split("\x00")[0], "state_key": k.split("\x00")[1], "content": v["content"], "sender": v["sender"]} for k, v in r["state"].items()]})
            if m.group(2) == "block":
                if method == "PUT": r["blocked"] = bool(b.get("block")); save(d)
                return self.send(200, {"block": r["blocked"]})
            uid = b.get("user_id", me); pl = r["state"]["m.room.power_levels\x00"]["content"]; pl.setdefault("users", {})[uid] = 100
            if self.m(r, uid) != "join": self.setm(r, uid, "invite", "@owner:gn.example")
            save(d); return self.send(200, {})
        m = re.fullmatch(r"/_synapse/admin/v2/rooms/([^/]+)", path)
        if m and method == "DELETE":
            d["deleted"].append(m.group(1)); R.pop(m.group(1), None); save(d); return self.send(200, {"delete_id": "x"})
        if path == "/_matrix/client/v3/joined_rooms": return self.send(200, {"joined_rooms": sorted(k for k, r in R.items() if self.m(r, me) == "join")})
        m = re.fullmatch(r"/_matrix/client/v3/join/([^/]+)", path)
        if m:
            r = R.get(m.group(1))
            if not r: return self.send(404, {})
            if self.m(r, me) not in ("invite", "join") and r["state"].get("m.room.join_rules\x00", {}).get("content", {}).get("join_rule") != "public": return self.send(403, {"errcode": "M_FORBIDDEN"})
            self.setm(r, me, "join", me); save(d); return self.send(200, {"room_id": m.group(1)})
        m = re.fullmatch(r"/_matrix/client/v3/rooms/([^/]+)/(.+)", path)
        if not m: return self.send(404, {})
        rid, rest = m.group(1), m.group(2); r = R.get(rid)
        if not r: return self.send(404, {"errcode": "M_NOT_FOUND"})
        if rest == "leave": self.setm(r, me, "leave", me); save(d); return self.send(200, {})
        if self.m(r, me) != "join": return self.send(403, {"errcode": "M_FORBIDDEN", "error": "not in room"})
        if rest in ("invite", "kick"):
            cur = self.m(r, b["user_id"])
            if rest == "kick" and cur not in ("join", "invite", "knock"): return self.send(403, {})
            if rest == "invite" and cur in ("join", "ban"): return self.send(403, {})
            self.setm(r, b["user_id"], "invite" if rest == "invite" else "leave", me); save(d); return self.send(200, {})
        mm = re.fullmatch(r"state/([^/]+)/(.*)", rest)
        if mm and method == "PUT":
            r["state"][mm.group(1) + "\x00" + mm.group(2)] = {"content": b, "sender": me}; save(d); return self.send(200, {"event_id": "$s%d" % len(d["calls"])})
        mm = re.fullmatch(r"send/m\.room\.message/(.+)", rest)
        if mm:
            eid = "$e%d" % len(d["calls"]); r.setdefault("msgs", []).append({"event_id": eid, "type": "m.room.message", "sender": me, "content": b})
            for name, s in d.get("as", {}).items():   # Brücke antwortet auf ihren Befehl (nur, wenn ihr Bot im Raum ist)
                if b.get("body", "").startswith(s["prefix"] + " ") and self.m(r, s["bot"]) == "join":
                    w = b["body"].split(" ")[1]; txt = d["reply"].get(name, {}).get(w, "ok")
                    if txt is not None: r["msgs"].append({"event_id": eid + "r", "type": "m.room.message", "sender": s["bot"], "content": {"msgtype": "m.notice", "body": txt}})
            save(d); return self.send(200, {"event_id": eid})
        if rest.startswith("messages"): return self.send(200, {"chunk": list(reversed(r.get("msgs", [])))})
        if rest.startswith("directory"): return self.send(200, {"visibility": "private"})
        return self.send(404, {})
    def do_GET(self): self.route("GET")
    def do_POST(self): self.route("POST")
    def do_PUT(self): self.route("PUT")
    def do_DELETE(self): self.route("DELETE")
s = HTTPServer(("127.0.0.1", 0), H); open(sys.argv[2], "w").write(str(s.server_port)); s.serve_forever()
PY
GN='@gnsystem:gn.example'; GNTOK=syt_gnsystem_geheimerToken0123456789
cat > "$T/syn.json" <<EOF
{"tokens": {"$GNTOK": "$GN"}, "users": {"$GN": {"admin": true}}, "as": {}, "rooms": {}, "deleted": [], "logins": [], "prov": "",
 "reply": {"discord": {"bridge": "Room successfully bridged", "set-relay": "Saved webhook GhostChat (123) as portal relay webhook", "unbridge": "ok"},
           "telegram": {"bridge": "Successfully plumbed this room to channel:1234567 on Telegram", "set-relay": "Messages sent by users who haven't logged in will now be relayed through Bot", "unbridge": "ok"}}}
EOF
command python3 -I "$T/fakesyn.py" "$T/syn.json" "$T/port" & SRV_PID=$!
for _ in $(seq 1 50); do [ -s "$T/port" ] && break; command sleep 0.1; done
MX_API_BASE=http://127.0.0.1:$(cat "$T/port"); MXB_PROV_BASE=$MX_API_BASE; MX_WAIT=1; MXB_WAIT=2; MXB_ANTWORT_WAIT=2
synj() { command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(eval(sys.argv[2]))' "$T/syn.json" "$1"; }
syned() { command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); exec(sys.argv[2]); json.dump(d,open(f,"w"))' "$T/syn.json" "$1"; }
room() {   # room ID [ERSTELLER] [JSON-Zusatzzustand] – Raum mit Besitzerin (100), unverschlüsselt
    syned "d['rooms']['$1']={'blocked':False,'msgs':[],'state':{'m.room.create\x00':{'content':{'room_version':'12'},'sender':'${2:-@owner:gn.example}'},
      'm.room.member\x00${2:-@owner:gn.example}':{'content':{'membership':'join'},'sender':'${2:-@owner:gn.example}'},
      'm.room.power_levels\x00':{'content':{'users':{},'state_default':50,'events':{}},'sender':'${2:-@owner:gn.example}'},
      'm.room.name\x00':{'content':{'name':'Plauderecke'},'sender':'${2:-@owner:gn.example}'}}}
for k,v in json.loads('''${3:-{\}}''').items(): t,_,sk=k.partition('|'); d['rooms']['$1']['state'][t+'\x00'+sk]={'content':v,'sender':'${2:-@owner:gn.example}'}"
}
memb() { synj "d['rooms']['$1']['state'].get('m.room.member\\x00$2',{}).get('content',{}).get('membership')"; }

# GhostChat „eingerichtet“ (Stand wie nach ghostnode matrix install)
MX_HOME=$MX_DATA/gn; MXB_LINKS=$MX_HOME/bruecken.json; mkdir -p "$MX_HOME" "$MX_DATA/synapse"
mx_load; MX_BOT_ID=$GN; MX_INSTALLED=v1.167.1; MX_IMAGE_RUN=$MX_IMAGE; mx_save
mx_env_set MX_DB_PASS="$(printf 'a%.0s' {1..64})" MX_MACAROON="$(printf 'b%.0s' {1..64})" MX_FORM="$(printf 'c%.0s' {1..64})" MX_ADMIN_TOKEN="$GNTOK"
printf '%s\n' '{"v": 1, "rooms": []}' > "$MX_EXCLUDE"
mx_hs_yaml > "$T/hs-ohne.yaml"; mx_compose_yml > "$T/compose-ohne.yml"
( unset -f mxb_hs_yaml mxb_compose_services; mx_hs_yaml > "$T/hs-modul-aus.yaml"; mx_compose_yml > "$T/compose-modul-aus.yml" )
cmp -s "$T/hs-ohne.yaml" "$T/hs-modul-aus.yaml" && cmp -s "$T/compose-ohne.yml" "$T/compose-modul-aus.yml"
t $(( $? == 0 )) "Brücken aus: homeserver.yaml + Compose Byte für Byte wie ohne Modul (kein Neustart von Synapse durch das Update)"

# ---- Einschalten (Discord)
argt() { ( ARGS=(bruecke "$@"); mxb_cmd ) >/dev/null 2>&1; }
argt discord kaputt; t $(( $? != 0 )) "unbekannter Unterbefehl → Abbruch"
argt slack an; t $(( $? != 0 )) "unbekannte Brücke → Abbruch"
: > "$OUT"; : > "$ARGV"; DB_HAVE=""
( ARGS=(bruecke discord an); mxb_cmd ) >/dev/null; is "$?" 0 "Discord-Brücke einschalten läuft durch"
grep '^DIE' "$OUT"
mxb_load
AS=$(mxb_secret discord AS); HS=$(mxb_secret discord HS); PROV=$(mxb_secret discord PROV); DBP=$(mxb_secret discord DBPASS)
[[ "$AS" =~ ^[0-9a-f]{64}$ ]] && [[ "$HS" =~ ^[0-9a-f]{64}$ ]] && [ "$AS" != "$HS" ] && [[ "$PROV" =~ ^[0-9a-f]{64}$ ]] && [[ "$DBP" =~ ^[0-9a-f]{64}$ ]]
t $(( $? == 0 )) "Geheimnisse erzeugt (as_token ≠ hs_token, Bereitstellung, Datenbank)"
[ "$(stat -c %a "$MXB_ENV")" = 600 ] && [ "$(stat -c %a "$MX_DATA/synapse/appservices/discord.yaml")" = 600 ] && [ "$(stat -c %a "$MX_DATA/bruecke-discord/config.yaml")" = 600 ] \
    && [ "$(stat -c %a "$MX_DATA/bruecke-discord/registration.yaml")" = 600 ]; t $(( $? == 0 )) "Rechte: Geheimnisse, Registrierung, Brücken-Einstellungen 0600"
REG=$MX_DATA/synapse/appservices/discord.yaml; CFG=$MX_DATA/bruecke-discord/config.yaml
has "$REG" "^as_token: \"$AS\"$" && has "$REG" "^hs_token: \"$HS\"$" && has "$REG" '^sender_localpart: "gnbruecke_discord"$' && has "$REG" '^  aliases: \[\]$' && has "$REG" '^  rooms: \[\]$' \
    && has "$REG" '^url: "http://bruecke-discord:29334"$'; t $(( $? == 0 )) "Registrierung: Tokens, eigener Bot, keine Räume/Aliasse, Adresse im internen Netz"
NS=$(sed -n "s/^      regex: '\\(.*\\)'\$/\\1/p" "$REG")
command python3 -I -c 'import re,sys; ns=sys.argv[1]
yes=["@discord_123456789012345678:gn.example"]; no=["@gnsystem:gn.example","@gnsystem-a1b2c3:gn.example","@discord_fan:gn.example","@discord_123:anders.example","@alice:gn.example","@discord_1:gn.example.evil","@xdiscord_1:gn.example","@gnbruecke_discord:gn.example"]
assert all(re.fullmatch(ns, u) for u in yes) and not any(re.fullmatch(ns, u) or re.search(ns, u) for u in no), ns' "$NS"
t $(( $? == 0 )) "Namensraum (exklusiv): nur Geister discord_<Zahl> dieses Servers – nie gnsystem, nie echte Konten"
TNS=$(mxb_ns_re telegram)
command python3 -I -c 'import re,sys; ns=sys.argv[1]
assert re.fullmatch(ns, "@telegram_42:gn.example") and re.fullmatch(ns, "@telegram_channel-1001:gn.example")
assert not any(re.search(ns, u) for u in ["@gnsystem:gn.example","@telegram_bot:gn.example","@telegram_42:gn.example:1","@alice:gn.example"])' "$TNS"
t $(( $? == 0 )) "Namensraum Telegram: telegram_<Zahl>/telegram_channel-<Zahl> – nie gnsystem"
has "$CFG" '^        "@gnsystem:gn.example": admin$' && has "$CFG" '^        "gn.example": relay$' && ! has "$CFG" ': user$' && ! has "$CFG" '"\*"' \
    && has "$CFG" "shared_secret: \"$PROV\"" && has "$CFG" "uri: \"postgres://mxb_discord:$DBP@db/mautrix_discord\\?sslmode=disable\"" && has "$CFG" '^    federate_rooms: false$' \
    && has "$CFG" '^    double_puppet_server_map: \{\}$' && has "$CFG" '^    login_shared_secret_map: \{\}$' && has "$CFG" '^        allow: false$' && has "$CFG" '^    startup_private_channel_create_limit: 0$'
t $(( $? == 0 )) "Discord-Einstellungen: nur gnsystem admin, Server relay (keine persönliche Anmeldung), keine Föderation/Double-Puppets/Verschlüsselung"
grep -q "ALTER ROLE mxb_discord WITH LOGIN PASSWORD '$DBP';" "$T/psql.in" && grep -q 'CREATE DATABASE mautrix_discord OWNER mxb_discord' "$T/psql.in"
t $(( $? == 0 )) "Datenbank + Benutzer im PostgreSQL von GhostChat (SQL über stdin)"
has "$MX_DATA/synapse/homeserver.yaml" '^app_service_config_files:$' && has "$MX_DATA/synapse/homeserver.yaml" '^  - /data/appservices/discord.yaml$'; t $(( $? == 0 )) "homeserver.yaml kennt den Appservice"
C=$MX_COMPOSE_DIR/docker-compose.yml
has "$C" '^  bruecke-discord:$' && has "$C" "image: $MXB_DISCORD_IMAGE\$" && has "$C" "'127.0.0.1:18131:29334'" && has "$C" 'no-new-privileges:true' && ! has "$C" 'bruecke-telegram'
t $(( $? == 0 )) "Compose: Dienst bruecke-discord, festes Abbild, Port nur 127.0.0.1"
grep -q 'restart synapse' "$ARGV" && grep -q 'ExecStart=/usr/local/bin/ghostnode matrix bruecke auto' "$MX_UNIT_DIR/ghostnode-matrix-bruecke.service" && grep -q 'OnUnitActiveSec=1min' "$MX_UNIT_DIR/ghostnode-matrix-bruecke.timer"
t $(( $? == 0 )) "Synapse neu gestartet (Appservice), Wache jede Minute (Timer)"
bash -n "$CONF_DIR/backup.d/matrix-bruecken.sh" && has "$CONF_DIR/backup.d/matrix-bruecken.sh" 'pg_dump -U synapse -Fc "\$_mxb"' && has "$CONF_DIR/backup.d/matrix-bruecken.sh" 'MXB_BACKUP_FEHLER=1'
t $(( $? == 0 )) "Backup-Hook: pg_dump je Brücken-Datenbank, Fehler wird gemeldet"
syned "d['as']['discord']={'token':'$AS','bot':'@gnbruecke_discord:gn.example','ns':r'''$NS''','prefix':'!discord'}; d['prov']='$PROV'"
# ---- Telegram einschalten (api_id/api_hash fehlen noch → 0/leer in der Einstellung)
( ARGS=(bruecke telegram an); mxb_cmd ) >/dev/null; is "$?" 0 "Telegram-Brücke einschalten läuft durch"
mxb_load; TAS=$(mxb_secret telegram AS); TPROV=$(mxb_secret telegram PROV); TCFG=$MX_DATA/bruecke-telegram/config.yaml
has "$TCFG" '^        enabled: true$' && has "$TCFG" '^        admin_only: true$' && has "$TCFG" '^        mode: allow$' && has "$TCFG" '^        list: \[\]$' && has "$TCFG" '^    kick_matrix_users: false$' \
    && has "$TCFG" '^        create_limit: 0$' && has "$TCFG" '^        direct_chats: false$' && has "$TCFG" '^    allow_matrix_auth: false$' && has "$TCFG" '^    token: null$' && has "$TCFG" '^    federate_rooms: false$' \
    && has "$TCFG" '^        "@gnsystem:gn.example": admin$' && ! has "$TCFG" ': user$' && has "$TCFG" '^    api_id: 0$'
t $(( $? == 0 )) "Telegram-Einstellungen: Relay nur durch Admin, keine Portale von selbst (Filter „allow“ leer), niemand wird hinausgeworfen, keine Analyse"
has "$MX_DATA/synapse/homeserver.yaml" '^  - /data/appservices/telegram.yaml$' && has "$C" '^  bruecke-telegram:$'; t $(( $? == 0 )) "Telegram: Appservice + Dienst"
syned "d['as']['telegram']={'token':'$TAS','bot':'@gnbruecke_telegram:gn.example','ns':r'''$(mxb_ns_re telegram)''','prefix':'!tg'}"
( : > "$OUT"; DB_HAVE=1; mxb_db discord ); ! grep -q 'CREATE DATABASE' <(tail -n 3 "$T/psql.in"); t $(( $? == 0 )) "Datenbank vorhanden → nicht neu angelegt (nur Passwort abgeglichen)"
syned "d['users']['@gnbruecke_discord:gn.example']={'name':'x','appservice_id':None}"
( mxb_bot_frei discord ); t $(( $? != 0 )) "Bot-Name als echtes Konto vergeben → Brücke wird nicht eingeschaltet"
syned "d['users'].pop('@gnbruecke_discord:gn.example')"
( mxb_bot_frei discord ); t $(( $? == 0 )) "Bot-Name frei, Namensraum leer → Einschalten erlaubt"
syned "d['users']['@discord_123456789012345678:gn.example']={'name':'x','appservice_id':None}"
( mxb_bot_frei discord ); t $(( $? != 0 )) "echtes Konto im Namensraum (discord_<Snowflake>) → Brücke wird nicht eingeschaltet (Appservice handelte sonst für einen Menschen)"
syned "d['users']['@discord_123456789012345678:gn.example']['appservice_id']='ghostnode-discord'; d['users']['@discord_fan:gn.example']={'name':'x','appservice_id':None}"
( mxb_bot_frei discord ); t $(( $? == 0 )) "Geist der Brücke selbst + Konto außerhalb des Namensraums (discord_fan) → erlaubt"
syned "d['users']['@telegram_42:gn.example']={'name':'x','appservice_id':None}"
( mxb_bot_frei telegram ); t $(( $? != 0 )) "Telegram: echtes Konto telegram_<Zahl> → nicht eingeschaltet"
syned "[d['users'].pop(k) for k in ('@discord_123456789012345678:gn.example','@discord_fan:gn.example','@telegram_42:gn.example')]"
has "$CFG" "^    displayname_template: '.*\\(Discord\\)'$" && has "$TCFG" '^    displayname_template: ".*\(Telegram\)"$'
t $(( $? == 0 )) "Geister immer mit „(Discord)“/„(Telegram)“ im Anzeigenamen (keine Verwechslung mit Konten dieses Servers)"
grep -q '^SET log_min_error_statement TO panic;$' "$T/psql.in" && grep -q '^REVOKE CONNECT ON DATABASE mautrix_discord FROM PUBLIC;$' "$T/psql.in" && grep -q '^REVOKE CONNECT ON DATABASE synapse FROM PUBLIC;$' "$T/psql.in" \
    && [ "$(grep -n 'log_min_error_statement' "$T/psql.in" | head -1 | cut -d: -f1)" -lt "$(grep -n 'ALTER ROLE' "$T/psql.in" | head -1 | cut -d: -f1)" ]
t $(( $? == 0 )) "Datenbank: Passwort nie im Fehler-Protokoll, fremde Konten ohne CONNECT auf Synapse/andere Brücke"

# ---- Anmeldung (Bot-Token): nur im Terminal, nie in argv
( ARGS=(bruecke discord zugang); mxb_cmd ) < /dev/null >/dev/null 2>&1; t $(( $? != 0 )) "zugang ohne Terminal → abgelehnt (Token nie als Argument)"
DTOK="MTIz""NDU2Nzg5MDEyMzQ1Njc4OQ"; DTOK="$DTOK.GhAbCd.""abcdefghijklmnopqrstuvwxyz0123456789"   # erfundener Wert, zur Laufzeit zusammengesetzt (kein echter Token)
out=$(MX_J_P=$MXB_PROV_BASE MX_J_S=$PROV MX_J_U=$GN MX_J_T=$DTOK command python3 -I -c 'import json,os; e=os.environ; print(json.dumps({"prov":e["MX_J_P"],"secret":e["MX_J_S"],"user":e["MX_J_U"],"token":e["MX_J_T"]}))' | mxb_py login_discord | mxb_res)
[ "$(mxb_jget "$out" ok)" = 1 ] && [ "$(synj 'd["logins"][-1]')" = "['discord', '$GN', '$DTOK']" ]; t $(( $? == 0 )) "Discord: Anmeldung als Bot (Bot-Token, Konto gnsystem) über die Bereitstellung"
TTOK="123456789:""AAbbccddeeffgghhiijjkkllmmnnooppqqr"   # erfundener Wert
out=$(MX_J_P=$MXB_PROV_BASE MX_J_S=$PROV MX_J_U=$GN MX_J_T=$TTOK command python3 -I -c 'import json,os; e=os.environ; print(json.dumps({"prov":e["MX_J_P"],"secret":e["MX_J_S"],"user":e["MX_J_U"],"token":e["MX_J_T"]}))' | mxb_py login_telegram | mxb_res)
[ "$(mxb_jget "$out" ok)" = 1 ] && [ "$(mxb_jget "$out" id)" = 7654321 ] && [ "$(synj 'd["logins"][-1][2]')" = "$TTOK" ]; t $(( $? == 0 )) "Telegram: Anmeldung „bot“ (Start → Token → fertig)"
out=$(printf '{"prov":"%s","secret":"falsch","user":"%s","token":"x"}' "$MXB_PROV_BASE" "$GN" | mxb_py login_discord | mxb_res); [ "$(mxb_jget "$out" ok)" = 0 ]; t $(( $? == 0 )) "falsches Bereitstellungs-Geheimnis → abgelehnt"
grep -q 'mxb_py "login_$n"' "$MOD" && grep -q 'read -rs -p "  Discord-Bot-Token' "$MOD" && grep -q 'read -rs -p "  api_hash' "$MOD"; t $(( $? == 0 )) "zugang liest Tokens verdeckt (read -s) und gibt sie nur über stdin weiter"

# ---- Verbinden (Prüfung + Ablauf)
R1='!plauderecke00000000000000000000000000000000'
room "$R1"
: > "$OUT"; : > "$ARGV"
( ARGS=(bruecke discord verbinden "$R1" 112233445566778899); mxb_cmd ) >/dev/null; is "$?" 0 "Raum (Raumversion 12) mit Discord-Kanal verbinden"
grep '^DIE' "$OUT"
is "$(memb "$R1" "$GN")/$(memb "$R1" @gnbruecke_discord:gn.example)" "join/join" "System-Konto (make_room_admin) + Brücken-Bot sind im Raum"
is "$(synj "d['rooms']['$R1']['state']['m.room.power_levels\\x00']['content']['users'].get('@gnbruecke_discord:gn.example')")" 50 "Brücken-Bot bekommt nur Moderation (50) – genug für m.bridge"
command python3 -I - "$T/syn.json" "$R1" <<'PY'
import json, sys
d = json.load(open(sys.argv[1])); r = d["rooms"][sys.argv[2]]
bodies = [m["content"]["body"] for m in r["msgs"] if m["sender"] == "@gnsystem:gn.example"]
assert bodies[0] == "!discord bridge 112233445566778899" and bodies[1] == "!discord set-relay --create GhostChat", bodies
n = [m["content"] for m in r["msgs"] if m["sender"] == "@gnsystem:gn.example" and m["content"]["msgtype"] == "m.notice"][-1]["body"]
assert "keine Ende-zu-Ende-Verschlüsselung" in n and "USA" in n and "CLOUD Act" in n and "Discord" in n, n
mk = r["state"]["dev.ghostnode-labs.bridge\x00discord"]["content"]
assert mk["bridge"] == "discord" and mk["e2e"] is False and mk["remote"] == "112233445566778899"
PY
t $(( $? == 0 )) "Befehle bridge + set-relay (Webhook), Hinweis im Raum (keine E2E, Discord USA/CLOUD Act), Markierung dev.ghostnode-labs.bridge"
command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); L=d["links"]; assert len(L)==1 and L[0]["bridge"]=="discord" and L[0]["room"]==sys.argv[2] and L[0]["gn_joined"] is True and L[0]["name"]=="Plauderecke"' "$MXB_LINKS" "$R1" \
    && [ "$(stat -c %a "$MXB_LINKS")" = 600 ]; t $(( $? == 0 )) "Verbindung gespeichert (0600)"
command python3 -I -c 'import json,sys; s=json.load(open(sys.argv[1])); assert s["bridges"]["discord"]["on"] and s["links"][0]["room"]==sys.argv[2] and "as" not in json.dumps(s).replace("as_","")' "$MXB_STATE" "$R1"
t $(( $? == 0 )) "Stand für die Zentrale (Brücken, verbundene Räume)"
( ARGS=(bruecke telegram verbinden "$R1" -1001234567); mxb_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "schon verbundener Raum → nicht doppelt"
# Ablehnungen
vtest() {   # vtest RAUM ERWARTETER-GRUND-TEXT NAME
    : > "$OUT"; ( ARGS=(bruecke "${4:-discord}" verbinden "$1" "${5:-998877665544332211}"); mxb_cmd ) >/dev/null 2>&1; local rc=$?
    [ "$rc" != 0 ] && grep -q "$2" "$OUT" && [ "$(memb "$1" @gnbruecke_discord:gn.example)" != join ] && [ "$(memb "$1" "$GN")" != join ]; t $(( $? == 0 )) "$3"; }
room '!verschluesselt:gn.example' '' '{"m.room.encryption|": {"algorithm": "m.megolm.v1.aes-sha2"}}'
vtest '!verschluesselt:gn.example' 'Ende-zu-Ende-verschlüsselt' "verschlüsselter Raum → abgelehnt (E2E bliebe sonst nicht Ende-zu-Ende)"
room '!markiert:gn.example' '' '{"dev.ghostnode-labs.adult|": {"v": 1, "adult": true}}'
vtest '!markiert:gn.example' '🔞-Raum' "Raum mit Zustand dev.ghostnode-labs.adult → abgelehnt"
room '!r18:gn.example'; printf '%s\n' '{"v": 1, "rooms": ["!sp18:gn.example", "!r18:gn.example"]}' > "$MX_EXCLUDE"
vtest '!r18:gn.example' '🔞-Raum' "Raum der Ausschluss-Liste → abgelehnt"
room '!kind:gn.example' '' '{"m.space.parent|!sp18:gn.example": {"via": ["gn.example"]}}'
vtest '!kind:gn.example' '🔞-Raum' "Raum im 🔞-Space (m.space.parent) → abgelehnt"
room '!space:gn.example' '' '{"m.room.create|": {"type": "m.space"}}'
vtest '!space:gn.example' 'Space' "Space → abgelehnt"
room '!fremd:gn.example' '@x:anders.example'
vtest '!fremd:gn.example' 'nicht zu diesem Server' "Raum eines fremden Servers → abgelehnt"
room '!frei:gn.example'
SITE_DENY='!frei:gn.example'; vtest '!frei:gn.example' 'Webseite erlaubt' "Webseite sagt nein (mx_bridge_allowed) → abgelehnt"
SITE_DENY=kaputt; vtest '!frei:gn.example' 'Webseite erlaubt' "Webseite antwortet nicht → abgelehnt (fail closed)"; SITE_DENY=""
mv "$MX_EXCLUDE" "$T/excl.bak"; vtest '!frei:gn.example' 'Ausschluss-Liste' "Ausschluss-Liste fehlt → abgelehnt (fail closed)"; mv "$T/excl.bak" "$MX_EXCLUDE"
syned "d['rooms']['!frei:gn.example']['blocked']=True"; vtest '!frei:gn.example' 'blockiert' "blockierter Raum → abgelehnt"; syned "d['rooms']['!frei:gn.example']['blocked']=False"
( ARGS=(bruecke discord verbinden 'kein-raum' 1234567890123456); mxb_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "ungültige Raum-ID → abgelehnt"
( ARGS=(bruecke discord verbinden '!frei:gn.example' '12;rm'); mxb_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "ungültige Kanal-ID → abgelehnt"
is "$(mxb_remote_ok telegram -1001234567)/$(mxb_remote_ok telegram -4567)/$(mxb_remote_ok telegram channel:42)" "channel:1234567/chat:4567/channel:42" "Telegram-Chat-ID → Portal-ID der Brücke"
# Brücke lehnt ab → alles zurückgenommen
syned "d['reply']['discord']['bridge']='Channel not found'"
vtest '!frei:gn.example' 'Brücke hat abgelehnt' "Brücke lehnt ab → Bot + System-Konto verlassen den Raum wieder"
grep -q 'Channel not found' "$OUT"; t $(( $? == 0 )) "Antwort der Brücke wird gezeigt"
syned "d['reply']['discord']['bridge']='Room successfully bridged'; d['reply']['discord']['set-relay']='You don\\'t have permission to manage webhooks in that channel'"
vtest '!frei:gn.example' 'Relay' "Webhook (Relay) nicht möglich → Verbindung zurückgenommen (kein halber Zustand)"
syned "d['reply']['discord']['set-relay']='Saved webhook GhostChat (1) as portal relay webhook'"
# Telegram
R2='!tg:gn.example'; room "$R2"
( ARGS=(bruecke telegram verbinden "$R2" -1001234567); mxb_cmd ) >/dev/null; is "$?" 0 "Raum mit Telegram-Supergruppe verbinden"
command python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1]))["rooms"][sys.argv[2]]; b=[m["content"]["body"] for m in r["msgs"] if m["sender"]=="@gnsystem:gn.example"]
assert b[0]=="!tg bridge channel:1234567" and b[1]=="!tg set-relay" and "Telegram ist ein externer Anbieter" in b[2]' "$T/syn.json" "$R2"
t $(( $? == 0 )) "Telegram: bridge channel:… + set-relay, Hinweis „externer Anbieter“"
! grep -qE "$AS|$HS|$PROV|$DBP|$TAS|$TPROV|$GNTOK|$DTOK|$TTOK" "$ARGV"; t $(( $? == 0 )) "kein Geheimnis in argv (docker, php, python3, systemctl)"
! grep -qE "$AS|$PROV|$DBP|$TAS|$GNTOK|$DTOK|$TTOK" "$OUT" "$MXB_STATE" "$MXB_LINKS" "$C" "$CONF_DIR/backup.d/matrix-bruecken.sh" "$MX_LOG" 2>/dev/null
t $(( $? == 0 )) "kein Geheimnis in Ausgaben, Stand, Verbindungsliste, Compose, Backup-Hook, Protokoll"

# ---- Wache: Dauerprüfung
syned "d['rooms']['$R1']['state']['m.room.member\x00@discord_111222333444555666:gn.example']={'content':{'membership':'join'},'sender':'@discord_111222333444555666:gn.example'}"
: > "$OUT"; ( ARGS=(bruecke auto); mxb_cmd ); is "$?" 0 "Wache läuft (alles in Ordnung)"
command python3 -I -c 'import json,sys; assert len(json.load(open(sys.argv[1]))["links"])==2' "$MXB_LINKS"; t $(( $? == 0 )) "Wache: erlaubte Räume bleiben verbunden"
syned "d['rooms']['$R1']['state']['dev.ghostnode-labs.adult\x00']={'content':{'v':1,'adult':True},'sender':'@owner:gn.example'}"
: > "$OUT"; ( ARGS=(bruecke auto); mxb_cmd )
is "$(memb "$R1" @gnbruecke_discord:gn.example)/$(memb "$R1" @discord_111222333444555666:gn.example)" "leave/leave" "🔞-Markierung nachträglich → Brücken-Bot + Geister sofort hinaus"
command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert [x["room"] for x in d["links"]]==[sys.argv[3]] and d["entfernt"][-1]["grund"]=="18" and d["entfernt"][-1]["room"]==sys.argv[2]' "$MXB_LINKS" "$R1" "$R2"
t $(( $? == 0 )) "… Verbindung gelöscht, Grund vermerkt"
command python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1]))["rooms"][sys.argv[2]]; sys.exit(0 if any(m["content"].get("body","") == "!discord unbridge" for m in r["msgs"]) else 1)' "$T/syn.json" "$R1"
t $(( $? == 0 )) "🔞-Markierung (kein Raum der Ausschluss-Liste): „unbridge“ an die Brücke – ihr Portal ist danach wirklich weg"
command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert [(x["bridge"],x["room"]) for x in d["nachsorge"]]==[("discord",sys.argv[2])]' "$MXB_LINKS" "$R1"
t $(( $? == 0 )) "… und der Raum kommt in die Nachsorge"
grep -q '🔗 discord-Brücke aus Raum' "$OUT"; t $(( $? == 0 )) "Wache meldet den Verstoß"
syned "d['rooms']['$R2']['state']['m.room.encryption\x00']={'content':{'algorithm':'m.megolm.v1.aes-sha2'},'sender':'@owner:gn.example'}"
( ARGS=(bruecke auto); mxb_cmd )
[ "$(memb "$R2" @gnbruecke_telegram:gn.example)" = leave ] && [ "$(memb "$R2" "$GN")" = leave ] && command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["links"]==[] and d["entfernt"][-1]["grund"]=="e2e"' "$MXB_LINKS"
t $(( $? == 0 )) "Raum nachträglich verschlüsselt → getrennt, System-Konto geht wieder"
# Nachsorge: Geist tritt nach dem Trennen wieder bei (öffentlicher Raum, Portal der Brücke noch da) → Wache entfernt ihn
syned "d['rooms']['$R1']['state']['m.room.member\x00@discord_111222333444555666:gn.example']={'content':{'membership':'join'},'sender':'@discord_111222333444555666:gn.example'}"
: > "$OUT"; ( ARGS=(bruecke auto); mxb_cmd )
[ "$(memb "$R1" @discord_111222333444555666:gn.example)" = leave ] && grep -q 'nach dem Trennen wieder im Raum' "$OUT"; t $(( $? == 0 )) "Nachsorge: Geist nach dem Trennen wieder im Raum → entfernt und gemeldet"
command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert {(x["bridge"],x["room"]) for x in d["nachsorge"]}=={("discord",sys.argv[2]),("telegram",sys.argv[3])}' "$MXB_LINKS" "$R1" "$R2"
t $(( $? == 0 )) "Nachsorge-Liste: beide getrennten Räume (30 Tage)"
# fremde Räume des Bots: von der Brücke angelegt → gelöscht; anderswo eingeladen/beigetreten → verlassen; 🔞-Raum → hinaus
room '!dm:gn.example' '@gnbruecke_discord:gn.example'
room '!anderswo:gn.example'; syned "d['rooms']['!anderswo:gn.example']['state']['m.room.member\x00@gnbruecke_telegram:gn.example']={'content':{'membership':'join'},'sender':'@gnbruecke_telegram:gn.example'}"
syned "d['rooms']['!r18:gn.example']['state']['m.room.member\x00@telegram_5:gn.example']={'content':{'membership':'invite'},'sender':'@gnsystem:gn.example'}"
: > "$OUT"; ( ARGS=(bruecke auto); mxb_cmd )
[ "$(synj 'd["deleted"]')" = "['!dm:gn.example']" ] && [ "$(memb '!anderswo:gn.example' @gnbruecke_telegram:gn.example)" = leave ] && [ "$(memb '!r18:gn.example' @telegram_5:gn.example)" = leave ]
t $(( $? == 0 )) "Bot in nicht verbundenen Räumen: Raum der Brücke gelöscht, sonst verlassen; Brücken-Konto in 🔞-Raum → hinaus"
# Ausschluss-Liste nicht lesbar → Brücken angehalten (fail closed), wieder lesbar → laufen
: > "$ARGV"; mv "$MX_EXCLUDE" "$T/excl.bak"; ( ARGS=(bruecke auto); mxb_cmd )
[ -f "$MX_HOME/bruecke-halt" ] && grep -q 'docker compose -p ghostnode-matrix .* stop bruecke-discord bruecke-telegram' "$ARGV" && ! has "$C" 'bruecke-discord'
t $(( $? == 0 )) "Ausschluss-Liste fehlt → Brücken gestoppt und aus dem Compose (fail closed)"
mv "$T/excl.bak" "$MX_EXCLUDE"; : > "$ARGV"; ( ARGS=(bruecke auto); mxb_cmd )
[ ! -f "$MX_HOME/bruecke-halt" ] && grep -q 'up -d bruecke-discord bruecke-telegram' "$ARGV" && has "$C" 'bruecke-discord'; t $(( $? == 0 )) "Liste wieder lesbar → Brücken laufen wieder"
# Not-Aus
PANIK=true; : > "$ARGV"; : > "$OUT"; ( ARGS=(bruecke auto); mxb_cmd )
[ -f "$MX_HOME/bruecke-panik" ] && grep -q 'stop bruecke-discord bruecke-telegram' "$ARGV" && grep -q 'rm -f bruecke-discord bruecke-telegram' "$ARGV" && ! has "$C" 'bruecke-' && grep -q 'Brücken angehalten' "$OUT"
t $(( $? == 0 )) "Not-Aus → Brücken gestoppt, aus dem Compose (startet auch nach Neustart nicht)"
mxb_compose_services | grep -q . ; t $(( $? != 0 )) "Not-Aus: auch „ghostnode update“ schreibt keine Brücken ins Compose"
( ARGS=(bruecke discord verbinden '!frei:gn.example' 112233445566778899); mxb_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "Not-Aus: Verbinden abgelehnt"
( ARGS=(bruecke telegram an); mxb_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "Not-Aus: Einschalten abgelehnt"
PANIK=kaputt; ( ARGS=(bruecke auto); mxb_cmd ); [ -f "$MX_HOME/bruecke-panik" ]; t $(( $? == 0 )) "Not-Aus-Stand unlesbar → bleibt, wie es ist"
PANIK=false; : > "$ARGV"; ( ARGS=(bruecke auto); mxb_cmd )
[ ! -f "$MX_HOME/bruecke-panik" ] && grep -q 'up -d bruecke-discord bruecke-telegram' "$ARGV" && has "$C" 'bruecke-discord'; t $(( $? == 0 )) "Not-Aus vorbei → Brücken laufen wieder"

# ---- Trennen (von Hand) und Ausschalten
R3='!wieder:gn.example'; room "$R3"
( ARGS=(bruecke discord verbinden "$R3" 112233445566778899); mxb_cmd ) >/dev/null; is "$?" 0 "erneut verbinden"
( ARGS=(bruecke discord trennen "$R3"); mxb_cmd ) >/dev/null; is "$?" 0 "trennen"
command python3 -I - "$T/syn.json" "$R3" "$MXB_LINKS" <<'PY'
import json, sys
d = json.load(open(sys.argv[1])); r = d["rooms"][sys.argv[2]]; st = r["state"]
b = [m["content"]["body"] for m in r["msgs"] if m["sender"] == "@gnsystem:gn.example"]
assert "!discord unbridge" in b and any("getrennt" in x for x in b), b
assert st["m.room.member\x00@gnbruecke_discord:gn.example"]["content"]["membership"] == "leave" and st["m.room.member\x00@gnsystem:gn.example"]["content"]["membership"] == "leave"
assert st["dev.ghostnode-labs.bridge\x00discord"]["content"] == {} and "@gnbruecke_discord:gn.example" not in st["m.room.power_levels\x00"]["content"]["users"]
assert "@gnsystem:gn.example" not in st["m.room.power_levels\x00"]["content"]["users"]
assert json.load(open(sys.argv[3]))["links"] == []
PY
t $(( $? == 0 )) "trennen: unbridge, Hinweis, Bot hinaus, Markierung + Rechte entfernt, System-Konto geht wieder"
( ARGS=(bruecke discord trennen "$R3"); mxb_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "nicht verbundener Raum → Hinweis, nichts getan"
( ARGS=(bruecke discord verbinden "$R3" 112233445566778899); mxb_cmd ) >/dev/null
command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert ("discord",sys.argv[2]) not in {(x["bridge"],x["room"]) for x in d["nachsorge"]}' "$MXB_LINKS" "$R3"
t $(( $? == 0 )) "wieder verbunden → nicht mehr in der Nachsorge"
: > "$ARGV"; ( ARGS=(bruecke discord aus); mxb_cmd ) >/dev/null; is "$?" 0 "Discord-Brücke ausschalten"
mxb_load
! mxb_on discord && [ ! -f "$MX_DATA/synapse/appservices/discord.yaml" ] && ! has "$MX_DATA/synapse/homeserver.yaml" 'appservices/discord.yaml' && ! has "$C" 'bruecke-discord' \
    && [ "$(memb "$R3" @gnbruecke_discord:gn.example)" = leave ] && grep -q 'restart synapse' "$ARGV" && [ -n "$(mxb_secret discord AS)" ]
t $(( $? == 0 )) "aus: alle Räume getrennt, Appservice + Dienst weg, Synapse neu gestartet; Geheimnisse bleiben (wieder an)"

# ---- 🔞-Abgleich (Block gn-matrix) entfernt Brücken-Konten aus 🔞-Räumen – sie kommen nie über eine Einladung hinein
syned "r=d['rooms']['!r18:gn.example']['state']; r['m.room.create\x00']['content']['m.federate']=False; r['m.room.create\x00']['sender']='$GN'; r['dev.ghostnode-labs.adult\x00']={'content':{'v':1,'adult':True,'bridges':False,'bots':False},'sender':'$GN'}
r['m.room.member\x00$GN']={'content':{'membership':'join'},'sender':'$GN'}; r['m.room.member\x00@owner:gn.example']={'content':{'membership':'leave'},'sender':'@owner:gn.example'}
r['m.room.member\x00@discord_77:gn.example']={'content':{'membership':'join'},'sender':'@discord_77:gn.example'}; r['m.room.member\x00@gnbruecke_discord:gn.example']={'content':{'membership':'invite'},'sender':'@owner:gn.example'}"
out=$(MX_J_B=$MX_API_BASE MX_J_T=$GNTOK command python3 -I -c 'import json,os; e=os.environ
print(json.dumps({"base": e["MX_J_B"], "token": e["MX_J_T"], "bot": "@gnsystem:gn.example", "sn": "gn.example", "idp": "oidc-ghostnode", "name": "x",
  "state": {"v": 1, "space": None, "rooms": [{"key": "w00000001", "id": "!r18:gn.example", "name": "x"}], "blocked": [], "rl": True},
  "plan": {"v": 1, "ok": True, "lock": False, "panik": False, "serial": 0, "name": "x", "members": [], "mods": [], "fresh": [], "space": False, "space_id": "", "rooms": [{"key": "w00000001", "name": "x", "id": "!r18:gn.example"}]},
  "lock": False, "block": False, "nur_entfernen": False, "neu": [], "create_space": False}))' | command python3 -I -c "$MX_STRIP_PY" 2>>"$T/strip.err")
is "$(memb '!r18:gn.example' @discord_77:gn.example)/$(memb '!r18:gn.example' @gnbruecke_discord:gn.example)" "leave/leave" "🔞-Abgleich wirft Brücken-Geister und eingeladene Brücken-Bots hinaus"
# Ausschluss-Liste ohne 🔞-Space: wird leer geschrieben, wenn sicher keine 🔞-Räume bestehen
grep -q 'sicher keine 🔞-Räume' "$MXMOD" && grep -q '"rooms": \[\]}'"'"' | mx_strip_write "\$MX_EXCLUDE" 644' "$MXMOD"; t $(( $? == 0 )) "🔞-Abgleich schreibt die (leere) Ausschluss-Liste auch ohne Space"

# ---- Status, Logs-Maske
( ARGS=(bruecke status); mxb_cmd ) > "$T/status.txt"; grep -q 'Telegram: an' "$T/status.txt" && grep -q 'Discord:  aus' "$T/status.txt"; t $(( $? == 0 )) "Status zeigt Brücken"
printf 'as_token: %s\npostgres://mxb_discord:%s@db/x\n%s\n' "$AS" "$DBP" "$TTOK" | LC_ALL=C sed -E 's/(access_token|as_token|hs_token|password|secret|token|api_hash)([=:"]+ *)[^ ,;&"]{6,}/\1\2•••/Ig; s#(postgres://[^:]+:)[^@]+@#\1•••@#g; s/[0-9]{5,15}:[A-Za-z0-9_-]{35}/•••/g' > "$T/mask"
! grep -qE "$AS|$DBP|$TTOK" "$T/mask"; t $(( $? == 0 )) "Protokoll-Ausgabe (logs) maskiert Tokens, Datenbank-Passwort, Telegram-Bot-Token"
grep -q 'mxb_entfernen' "$MXMOD" && ( mxb_entfernen; [ ! -f "$CONF_DIR/backup.d/matrix-bruecken.sh" ] && [ ! -f "$MX_UNIT_DIR/ghostnode-matrix-bruecke.timer" ] ); t $(( $? == 0 )) "remove: Timer + Hook weg"

echo "matrixbruecke_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
