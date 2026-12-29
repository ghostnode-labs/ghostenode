#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-matrix“ (💬 GhostChat: Synapse + Element Web) – nur Mocks: kein Docker, kein apt, kein Netz, keine echte
# Datenbank, kein echtes Synapse (ein kleiner Python-Server auf 127.0.0.1 spielt die Admin-Schnittstelle nach). Prüft Befehle, Hilfe,
# Pins, Argumente, erzeugte Dateien (homeserver.yaml, Compose, nginx, Element-Konfiguration), Föderation aus als Standard, OIDC-Anmeldung,
# Einrichtung, Abgleich (Sperren/Freigeben/Admin), Not-Aus-Wache, Backup-Hook, Entfernen – und dass kein Geheimnis in argv steht.
# Aufruf: bash tools/tests/matrix_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); SRV_PID=""
cleanup() { [ -n "$SRV_PID" ] && kill "$SRV_PID" 2>/dev/null; [ -n "${KEEP:-}" ] || rm -rf "$T"; }
trap cleanup EXIT; [ -n "${KEEP:-}" ] && echo "T=$T"
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
MOD="$HERE/../../server/module/71-matrix.sh"
eval "$(root_func conf_source_ok)"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

# ---- Syntax, Einbindung ins Root-Script, Hilfe, Sperre
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 71-matrix.sh)"
grep -q '^gn_modul_ok 71-matrix.sh && \. "\$GN_MOD_DIR/71-matrix.sh"   # gn-matrix' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
grep -qE '^    matrix\|chat\|ghostchat\) \[ -f "\$CONF" \] \|\| die .*cmd_matrix ;;' "$RSRC"; t $(( $? == 0 )) "Befehl „ghostnode matrix“ (nur nach ghostnode install)"
grep -qE 'if mx_installed; then \( mx_install "\$\{UPD_STAND:-pflege\}" \)' "$RSRC"; t $(( $? == 0 )) "„ghostnode update“ pflegt GhostChat (Modus pflege: nie Versionswechsel)"
grep -qE 'case "\$CMD" in matrix\|chat\|ghostchat\) continue ;; esac' "$RSRC"; t $(( $? == 0 )) "Optionen von „matrix“ werden durchgereicht"
grep -qE 'compgen -W "status install update sync raum standard strip anrufe bruecke erweiterungen aufbewahrung admin backup remove logs"' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung"
grep -qE 'matrix\|chat\|ghostchat\) case "\$sub" in wache\|strip\|18\) return 0' "$RSRC"; t $(( $? == 0 )) "Not-Aus-Wache läuft ohne globale Sperre (eigene Sperre)"
grep -qE 'mx_admin_sync_now \|\| rc=1' "$RSRC"; t $(( $? == 0 )) "„ghostnode sso admin-sync“ gleicht GhostChat-Admins sofort ab"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'matrix \[status|install|update \[--domain=matrix.D\] \[--web=chat.D\] \[--foederation=an|aus\]' <<<"$HELP" && grep -q '💬 GhostChat (Matrix)' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt den Befehl"
grep -q "'matrix_update': (\['bash', ROOT_SCRIPT, 'matrix', 'update', '--yes'\]" "$RSRC" && grep -q "S + '/matrix.json'" "$RSRC"; t $(( $? == 0 )) "Agent: Aufträge matrix_update/matrix_backup + Stand für die Admin-Karte"

# ---- feste Werte + Block
eval "$(grep -E '^MX_(VERSION|IMAGE|PG_IMAGE|ELEMENT_VERSION|ELEMENT_SHA256)=' "$MOD" | sed 's/[[:space:]]*#.*$//')"
is "$MX_VERSION" "v1.167.1" "fester Stand: Synapse v1.167.1"
[[ "$MX_IMAGE" == docker.io/matrixdotorg/synapse:v1.167.1@sha256:* ]] && [[ "$MX_ELEMENT_SHA256" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "Synapse mit Tag + Digest, Element Web mit SHA-256"
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
MX_DATA=$T/data; MX_COMPOSE_DIR=$T/compose; MX_WEB_ROOT=$T/www/chat; MX_STATE=$T/state/matrix.json; MX_SAFETY=$T/state/safety.json; MX_LOG=$T/matrix.log
MX_RAUM_SRC=$HERE/../../server/libexec/gn_raumrechte.py   # 💬 Synapse-Modul „Räume erstellen“ aus dem Checkout
MX_STRIP_STATE=$T/state/matrix-strip.json; MX_EXCLUDE=$T/state/matrix-ausschluss.json; MX_STRIP_LOCKF=$T/strip.lock; MX_DR_PANIK=$T/dr-panik-down
MX_UNIT_DIR=$T/systemd; MX_NGINX_DIR=$T/nginx; MX_LE_LIVE=$T/le; MX_BACKUPS=$T/backups; MX_BACKUP_BIN=$T/ghostnode-backup; MX_LOCK=$T/matrix.lock
MX_TURN_CONF=$T/turnserver.conf; MX_TURN_CERT=$T/turn-fullchain.pem; MX_MEMINFO=$T/meminfo; printf 'MemTotal: 8000000 kB\n' > "$MX_MEMINFO"
mkdir -p "$T/state" "$MX_UNIT_DIR" "$T/web/tools" "$MX_BACKUPS"; printf '#!/bin/sh\n# backup.d\n' > "$MX_BACKUP_BIN"; chmod 755 "$MX_BACKUP_BIN"
eval "$(root_block matrix)"
eval "$(root_block sso)"
declare -F mx_install mx_wache mx_sync mx_remove mx_status cmd_matrix mx_hs_yaml mx_nginx_text mx_element_json >/dev/null; t $(( $? == 0 )) "gn-matrix-Block gefunden"
mx_pins_ok 2>/dev/null; t $(( $? == 0 )) "Pins gültig"
( MX_IMAGE=docker.io/matrixdotorg/synapse:latest; mx_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Abbild ohne Digest → abgelehnt"
( MX_IMAGE=docker.io/fremd/synapse:v1.167.1@sha256:$(printf '%064d' 0); mx_pins_ok 2>/dev/null ); t $(( $? != 0 )) "fremdes Abbild → abgelehnt"
( MX_IMAGE=${MX_IMAGE/v1.167.1/v1.166.0}; mx_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Tag passt nicht zu MX_VERSION → abgelehnt"
( MX_ELEMENT_SHA256=abc; mx_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Element ohne gültige Prüfsumme → abgelehnt"
( MX_ELEMENT_URL=https://example.org/element; mx_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Element aus fremder Quelle → abgelehnt"

# ---- Umgebung (Mocks)
OUT=$T/out.log; ARGV=$T/argv.log; LOG=$T/act.log; : > "$OUT"; : > "$ARGV"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; step() { echo "STEP $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
DOMAIN=gn.example; LE_EMAIL=admin@gn.example; NO_TLS=0; FRONT=nginx; HAS_SYSTEMD=1; YES=0
APP_USER=ghostnode; WEB_DIR=$T/web; : > "$WEB_DIR/tools/matrix-oidc.php"; : > "$WEB_DIR/tools/sso-admin.php"
WANT="web cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
install_quiet() { echo "apt $*" >> "$LOG"; }
dpkg() { [ "${1:-}" = --print-architecture ] && echo amd64; }
svc() { echo "svc $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; echo "systemctl $*" >> "$ARGV"; return 0; }
ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }
chown() { :; }
install() { local a=() mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    local m; for m in "${a[@]}"; do mkdir -p "$m"; done; }
NGINX_FAIL=0; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_FAIL" = 1 ] && { echo "nginx: [emerg] Testfehler" >&2; return 1; }; return 0; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
dns_ok() { return 0; }; public_ip() { echo 203.0.113.7; }
certbot() { echo "certbot $*" >> "$ARGV"; mkdir -p "$MX_LE_LIVE/matrix.gn.example"; echo cert > "$MX_LE_LIVE/matrix.gn.example/fullchain.pem"; echo key > "$MX_LE_LIVE/matrix.gn.example/privkey.pem"; return 0; }
setsid() { [ "${1:-}" = -w ] && shift; "$@"; }
timeout() { shift; "$@"; }
run_backup() { echo "run_backup" >> "$LOG"; return 0; }
setup_cron() { :; }
docker() { echo "docker $*" >> "$ARGV"; echo "docker $*" >> "$LOG"; return 0; }
python3() { printf 'python3' >> "$ARGV"; printf ' %q' "$@" >> "$ARGV"; echo >> "$ARGV"; command python3 "$@"; }
# Element-Release: echtes kleines Archiv (Pfad element-<v>/…); Prüfsumme nur für die Mocks ersetzt (der echte Pin ist oben geprüft)
mkdir -p "$T/rel/element-$MX_ELEMENT_VERSION"; echo '<html>Element</html>' > "$T/rel/element-$MX_ELEMENT_VERSION/index.html"
tar -czf "$T/element.tar.gz" -C "$T/rel" "element-$MX_ELEMENT_VERSION"; MX_ELEMENT_SHA256=$(sha256sum "$T/element.tar.gz" | cut -c1-64)
curl() { local o="" a; for a in "$@"; do :; done
    if [[ " $* " == *" https://github.com/element-hq/element-web/releases/download/"* ]]; then
        while [ $# -gt 0 ]; do [ "$1" = -o ] && { o=$2; shift; }; shift; done; echo "curl element" >> "$LOG"; cp "$T/element.tar.gz" "$o"; return 0; fi
    command curl "$@"; }
# Webseite (php als Web-Benutzer) – Antworten wie tools/matrix-oidc.php und tools/sso-admin.php
STRIP_PLAN='{"v":1,"ok":true,"lock":false,"panik":false,"serial":0,"name":"🔞 GhostStrip Chat","members":[],"mods":[],"fresh":[],"space":false,"space_id":"","rooms":[]}'
PANIK=false; SUBS='["11","13","14","15"]'; GESPERRT='["13"]'; SSO_SUBS='{"subs":{"carol":"14"}}'
OIDC_SEC=gns_0123456789abcdef0123456789abcdef0123456789abcdef
runuser() { while [ $# -gt 0 ] && [ "$1" != -- ]; do shift; done; shift; echo "$*" >> "$ARGV"; "$@"; }
php() { case "$1" in
    *matrix-oidc.php) case "$2" in
        ensure) echo "oidc ${*:2}" >> "$LOG"; if [[ " $* " == *" --rotate "* ]]; then echo "{\"client_id\":\"gnc_0123456789abcdef01234567\",\"secret\":\"$OIDC_SEC\",\"created\":true}"
                else echo '{"client_id":"gnc_0123456789abcdef01234567","secret":"","created":false}'; fi ;;
        zustand) [ "$PANIK" = kaputt ] && return 1; echo "{\"v\":1,\"panik\":$PANIK,\"wartung\":false}" ;;
        liste) echo "{\"v\":1,\"ok\":true,\"subs\":$SUBS,\"gesperrt\":$GESPERRT${ERSTELLER:+,\"ersteller\":$ERSTELLER}}" ;;
        remove) echo '{"removed":true}'; echo "oidc remove" >> "$LOG" ;;
        erweiterungen) echo "ext ${*:2}" >> "$LOG"; echo '{"v":1,"an":true}' ;;
        strip-plan) [ "$STRIP_PLAN" = kaputt ] && return 1; echo "$STRIP_PLAN" ;;
        strip-melden) cat > "$T/melden"; echo '{"v":1,"ok":true,"rooms":0}' ;;
        esac ;;
    *sso-admin.php) case "$2" in subs) cat >/dev/null; echo "$SSO_SUBS" ;; log) cat > "$T/ssolog"; echo '{"logged":1}' ;; esac ;;
    esac; }

# ---- Attrappe der Synapse-Admin-Schnittstelle (nur 127.0.0.1, Zustand in $T/syn.json)
REG_SECRET=regGeheim$(printf '%040d' 7)
cat > "$T/syn.json" <<EOF
{"secret": "$REG_SECRET", "tokens": {}, "rooms": 3, "puts": [],
 "users": {
  "@alice:gn.example": {"sub": "11", "admin": false, "locked": false},
  "@bob:gn.example":   {"sub": "12", "admin": false, "locked": false},
  "@eve:gn.example":   {"sub": "13", "admin": false, "locked": false},
  "@carol:gn.example": {"sub": "14", "admin": false, "locked": false},
  "@dave:gn.example":  {"sub": "15", "admin": false, "locked": true},
  "@frank:gn.example": {"sub": "16", "admin": true,  "locked": false}}}
EOF
cat > "$T/fakesyn.py" <<'PY'
import hashlib, hmac, json, re, sys, urllib.parse
from http.server import BaseHTTPRequestHandler, HTTPServer
F = sys.argv[1]
def load(): return json.load(open(F))
def save(d): json.dump(d, open(F, "w"))
class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, obj):
        b = (obj if isinstance(obj, str) else json.dumps(obj)).encode()
        self.send_response(code); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
    def me(self, d):
        a = self.headers.get("Authorization", "")
        return d["tokens"].get(a[7:]) if a.startswith("Bearer ") else None
    def user(self, d, uid):
        u = d["users"][uid]; ext = [{"auth_provider": "oidc-ghostnode", "external_id": u["sub"]}] if u.get("sub") else []
        return {"name": uid, "admin": u["admin"], "locked": u["locked"], "deactivated": False, "external_ids": ext}
    def do_GET(self):
        d = load(); p = urllib.parse.urlparse(self.path); path = p.path
        if path == "/health": return self.send(200, "OK")
        if path == "/_synapse/admin/v1/register": return self.send(200, {"nonce": "n0nce"})
        me = self.me(d)
        if path == "/_matrix/client/v3/account/whoami": return self.send(200, {"user_id": me}) if me else self.send(401, {"errcode": "M_UNKNOWN_TOKEN"})
        if not me or not d["users"].get(me, {}).get("admin"): return self.send(403, {"errcode": "M_FORBIDDEN"})
        if path == "/_synapse/admin/v2/users":
            q = urllib.parse.parse_qs(p.query); frm = int(q.get("from", ["0"])[0]); ids = sorted(d["users"])
            page = ids[frm:frm + 2]; r = {"users": [{"name": i, "locked": d["users"][i]["locked"]} for i in page], "total": len(ids)}
            if frm + 2 < len(ids): r["next_token"] = str(frm + 2)
            return self.send(200, r)
        if path.startswith("/_synapse/admin/v2/users/"):
            uid = urllib.parse.unquote(path.rsplit("/", 1)[1])
            return self.send(200, self.user(d, uid)) if uid in d["users"] else self.send(404, {})
        if path == "/_synapse/admin/v1/rooms": return self.send(200, {"rooms": [], "total_rooms": d["rooms"]})
        R = d.setdefault("mx", {})   # 🔞 Räume: {room_id: {"state": {"typ\\x00key": {content, sender}}, "blocked": bool, "public": bool}}
        m = re.fullmatch(r"/_synapse/admin/v1/rooms/([^/]+)/(state|block)", path)
        if m:
            rid = urllib.parse.unquote(m.group(1))
            if rid not in R: return self.send(404, {"errcode": "M_NOT_FOUND"})
            if m.group(2) == "block": return self.send(200, {"block": R[rid]["blocked"]})
            if R[rid].get("state_fail"): return self.send(500, {"errcode": "M_UNKNOWN"})
            return self.send(200, {"state": [{"type": k.split("\x00")[0], "state_key": k.split("\x00")[1], "content": v["content"], "sender": v["sender"]} for k, v in R[rid]["state"].items()]})
        m = re.fullmatch(r"/_synapse/admin/v1/auth_providers/([^/]+)/users/([^/]+)", path)
        if m:
            sub = urllib.parse.unquote(m.group(2))
            for uid, u in d["users"].items():
                if m.group(1) == "oidc-ghostnode" and u.get("sub") == sub: return self.send(200, {"user_id": uid})
            return self.send(404, {"errcode": "M_NOT_FOUND"})
        m = re.fullmatch(r"/_matrix/client/v3/directory/list/room/([^/]+)", path)
        if m:
            rid = urllib.parse.unquote(m.group(1))
            return self.send(200, {"visibility": "public" if R[rid]["public"] else "private"}) if rid in R else self.send(404, {})
        self.send(404, {})
    def do_POST(self):
        d = load(); body = json.loads(self.rfile.read(int(self.headers["Content-Length"])) or b"{}")
        if self.path == "/_synapse/admin/v1/register":
            mac = hmac.new(d["secret"].encode(), digestmod=hashlib.sha1)
            for x in (body["nonce"].encode(), b"\x00", body["username"].encode(), b"\x00", body["password"].encode(), b"\x00", b"admin" if body.get("admin") else b"notadmin"): mac.update(x)
            if not hmac.compare_digest(mac.hexdigest(), body["mac"]): return self.send(403, {"errcode": "M_FORBIDDEN"})
            uid = "@%s:gn.example" % body["username"]
            if uid in d["users"]: return self.send(400, {"errcode": "M_USER_IN_USE"})
            d["users"][uid] = {"sub": "", "admin": True, "locked": False}; tok = "syt_geheimerToken_" + body["username"]; d["tokens"][tok] = uid; save(d)
            return self.send(200, {"user_id": uid, "access_token": tok})
        me = self.me(d); R = d.setdefault("mx", {})
        if not me: return self.send(401, {"errcode": "M_UNKNOWN_TOKEN"})
        d.setdefault("calls", []).append([self.path, body])
        if self.path == "/_matrix/client/v3/createRoom":
            rid = "!r%d:gn.example" % (len(R) + 1)
            st = {"m.room.create\x00": {"content": dict(body.get("creation_content", {}), room_version=body.get("room_version", "10")), "sender": me},
                  "m.room.member\x00" + me: {"content": {"membership": "join"}, "sender": me},
                  "m.room.power_levels\x00": {"content": body.get("power_level_content_override", {}), "sender": me},
                  "m.room.name\x00": {"content": {"name": body.get("name", "")}, "sender": me}}
            for e in body.get("initial_state", []): st[e["type"] + "\x00" + e.get("state_key", "")] = {"content": e["content"], "sender": me}
            R[rid] = {"state": st, "blocked": False, "public": body.get("visibility") == "public"}
            save(d); return self.send(200, {"room_id": rid})
        m = re.fullmatch(r"/_matrix/client/v3/rooms/([^/]+)/(kick|invite)", self.path)
        if m:
            rid = urllib.parse.unquote(m.group(1)); r = R.get(rid)
            if not r or r["state"].get("m.room.member\x00" + me, {}).get("content", {}).get("membership") != "join": return self.send(403, {"errcode": "M_FORBIDDEN"})
            k = "m.room.member\x00" + body["user_id"]; cur = r["state"].get(k, {}).get("content", {}).get("membership")
            if m.group(2) == "kick":
                if cur not in ("join", "invite", "knock"): return self.send(403, {"errcode": "M_FORBIDDEN"})
                r["state"][k] = {"content": {"membership": "leave", "reason": body.get("reason", "")}, "sender": me}
            else:
                if r["blocked"]: return self.send(403, {"errcode": "M_UNKNOWN", "error": "This room has been blocked on this server"})
                if cur in ("join", "ban"): return self.send(403, {"errcode": "M_FORBIDDEN"})
                r["state"][k] = {"content": {"membership": "invite"}, "sender": me}
            save(d); return self.send(200, {})
        m = re.fullmatch(r"/_synapse/admin/v1/users/([^/]+)/login", self.path)   # 💬 Zentrale: „Als Benutzer anmelden“ (nur Admin, nie sich selbst)
        if m:
            uid = urllib.parse.unquote(m.group(1))
            if not d["users"].get(me, {}).get("admin") or uid not in d["users"]: return self.send(403, {"errcode": "M_FORBIDDEN"})
            if uid == me: return self.send(400, {"errcode": "M_UNKNOWN"})
            tok = "syt_puppet_%d_geheim" % (len(d.setdefault("puppets", {})) + 1); d["tokens"][tok] = uid; d["puppets"][tok] = body.get("valid_until_ms"); save(d)
            return self.send(200, {"access_token": tok})
        if self.path == "/_matrix/client/v3/logout":
            d["tokens"].pop(self.headers.get("Authorization", "")[7:], None); save(d); return self.send(200, {})
        m = re.fullmatch(r"/_synapse/admin/v1/users/([^/]+)/override_ratelimit", self.path)
        if m: d["ratelimit"] = urllib.parse.unquote(m.group(1)); save(d); return self.send(200, {"messages_per_second": 0, "burst_count": 0})
        self.send(404, {})
    def do_PUT(self):
        d = load(); body = json.loads(self.rfile.read(int(self.headers["Content-Length"])) or b"{}")
        me = self.me(d)
        if not me or not d["users"].get(me, {}).get("admin"): return self.send(403, {})
        R = d.setdefault("mx", {})
        m = re.fullmatch(r"/_matrix/client/v3/rooms/([^/]+)/state/([^/]+)/([^/]*)", self.path)
        if m:
            rid = urllib.parse.unquote(m.group(1)); r = R.get(rid)
            if not r or r["state"].get("m.room.member\x00" + me, {}).get("content", {}).get("membership") != "join": return self.send(403, {"errcode": "M_FORBIDDEN"})
            if m.group(2) == "m.room.power_levels" and me in body.get("users", {}): return self.send(400, {"errcode": "M_BAD_JSON", "error": "creator in users (v12)"})
            r["state"][urllib.parse.unquote(m.group(2)) + "\x00" + urllib.parse.unquote(m.group(3))] = {"content": body, "sender": me}
            d.setdefault("calls", []).append([self.path, body]); save(d); return self.send(200, {"event_id": "$x"})
        m = re.fullmatch(r"/_synapse/admin/v1/rooms/([^/]+)/block", self.path)
        if m:
            rid = urllib.parse.unquote(m.group(1))
            if rid not in R: return self.send(404, {})
            R[rid]["blocked"] = bool(body["block"]); save(d); return self.send(200, {"block": R[rid]["blocked"]})
        m = re.fullmatch(r"/_matrix/client/v3/directory/list/room/([^/]+)", self.path)
        if m:
            rid = urllib.parse.unquote(m.group(1)); R[rid]["public"] = body.get("visibility") == "public"; save(d); return self.send(200, {})
        uid = urllib.parse.unquote(self.path.rsplit("/", 1)[1])
        for k in ("locked", "admin"):
            if k in body: d["users"][uid][k] = bool(body[k])
        d["puts"].append([uid, body]); save(d); self.send(200, self.user(d, uid))
s = HTTPServer(("127.0.0.1", 0), H); open(sys.argv[2], "w").write(str(s.server_port)); s.serve_forever()
PY
command python3 -I "$T/fakesyn.py" "$T/syn.json" "$T/port" & SRV_PID=$!
for _ in $(seq 1 50); do [ -s "$T/port" ] && break; sleep 0.1; done
MX_API_BASE=http://127.0.0.1:$(cat "$T/port"); MX_WAIT=3
synj() { command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(eval(sys.argv[2]))' "$T/syn.json" "$1"; }

# ---- Argumente
argtest() { ( ARGS=(install "$@"); mx_args ); }
: > "$OUT"; argtest --domain=gn.example; t $(( $? != 0 )) "--domain = Hauptdomain → abgelehnt"
argtest --web=www.gn.example; t $(( $? != 0 )) "--web = www.<domain> → abgelehnt"
argtest --domain='matrix.gn.example;rm' ; t $(( $? != 0 )) "--domain mit Sonderzeichen → abgelehnt"
argtest --foederation=vielleicht; t $(( $? != 0 )) "--foederation nur an|aus"
argtest --erlaubt='a.org,b..org'; t $(( $? != 0 )) "--erlaubt mit ungültiger Domain → abgelehnt"
argtest --upload-mb=500; t $(( $? != 0 )) "--upload-mb über 200 → abgelehnt"
argtest --unbekannt=1; t $(( $? != 0 )) "unbekannte Angabe → abgelehnt"
argtest --domain=matrix.gn.example --web=chat.gn.example --foederation=an --erlaubt=a.org,b.org --upload-mb=20; t $(( $? == 0 )) "gültige Angaben angenommen"
( mx_load; [ "$MX_HOST/$MX_WEB_HOST/$MX_SERVER_NAME/$MX_FED/$MX_UPLOAD_MB" = "matrix.gn.example/chat.gn.example/gn.example/0/50" ] ); t $(( $? == 0 )) "Vorgaben: matrix./chat.<domain>, Konten @…:<domain>, Föderation AUS, 50 MB"

# ---- erzeugte Texte (Föderation aus = Standard)
mx_load
mx_env_set MX_DB_PASS="$(printf 'a%.0s' {1..64})" MX_MACAROON="$(printf 'b%.0s' {1..64})" MX_FORM="$(printf 'c%.0s' {1..64})" MX_OIDC_CLIENT_ID=gnc_0123456789abcdef01234567 MX_OIDC_SECRET="$OIDC_SEC"
MX_SSO=1; mx_hs_yaml > "$T/hs0.yaml"
has "$T/hs0.yaml" '^federation_domain_whitelist: \[\]$' && has "$T/hs0.yaml" 'names: \[client, openid\]$' && ! has "$T/hs0.yaml" 'federation\]' && has "$T/hs0.yaml" '^trusted_key_servers: \[\]$' \
    && has "$T/hs0.yaml" '^allow_public_rooms_over_federation: false$'
t $(( $? == 0 )) "homeserver.yaml: Föderation aus (leere Erlaubt-Liste, kein Federation-Listener, keine Schlüssel von matrix.org)"
has "$T/hs0.yaml" '^enable_registration: false$' && has "$T/hs0.yaml" '^  enabled: false$' && has "$T/hs0.yaml" '^report_stats: false$' && has "$T/hs0.yaml" '^url_preview_enabled: false$' \
    && has "$T/hs0.yaml" '^server_name: "gn.example"$' && has "$T/hs0.yaml" '^public_baseurl: "https://matrix.gn.example/"$' && has "$T/hs0.yaml" '^encryption_enabled_by_default_for_room_type: invite$'
t $(( $? == 0 )) "homeserver.yaml: Registrierung + Passwörter aus, keine Statistik, Konten @…:gn.example, E2E in privaten Räumen"
has "$T/hs0.yaml" '^  - idp_id: ghostnode$' && has "$T/hs0.yaml" 'issuer: "https://gn.example"$' && has "$T/hs0.yaml" 'client_id: "gnc_0123456789abcdef01234567"$' && has "$T/hs0.yaml" 'pkce_method: always$' \
    && has "$T/hs0.yaml" 'scopes: \["openid", "profile"\]$' && has "$T/hs0.yaml" 'subject_template: "\{\{ user.sub \}\}"$' && has "$T/hs0.yaml" 'localpart_template: "\{\{ user.preferred_username \}\}"$' \
    && has "$T/hs0.yaml" 'client_whitelist: \["https://chat.gn.example/"\]'
t $(( $? == 0 )) "homeserver.yaml: OIDC gegen die Webseite (Kennung sub, Name preferred_username, PKCE, nur openid+profile)"
has "$T/hs0.yaml" '^enable_3pid_changes: false$' && has "$T/hs0.yaml" '^enable_3pid_lookup: false$'; t $(( $? == 0 )) "homeserver.yaml: keine Anfragen an fremde Identitätsserver (3PID aus)"
( MX_SERVER_NAME=alt.example; mx_hs_yaml > "$T/hs-dom.yaml"; mx_compose_yml > "$T/compose-dom.yml" )
has "$T/hs-dom.yaml" 'issuer: "https://gn.example"$' && has "$T/hs-dom.yaml" '^server_name: "alt.example"$' && has "$T/compose-dom.yml" '"gn.example:host-gateway"'
t $(( $? == 0 )) "OIDC-Issuer + host-gateway = Adresse der Webseite (auch wenn die Konten noch @…:alte-domain heißen)"
MX_SSO=0; mx_hs_yaml > "$T/hs-nosso.yaml"; ! has "$T/hs-nosso.yaml" 'oidc_providers' && ! has "$T/hs-nosso.yaml" "$OIDC_SEC"; t $(( $? == 0 )) "ohne eingerichtete Anmeldung kein OIDC-Block (und kein Geheimnis)"
MX_SSO=1; MX_FED=1; MX_FED_ALLOW=a.org,b.org; mx_hs_yaml > "$T/hs1.yaml"
has "$T/hs1.yaml" 'names: \[client, federation\]$' && has "$T/hs1.yaml" '^  - "a.org"$' && has "$T/hs1.yaml" '^  - "b.org"$' && has "$T/hs1.yaml" '^trusted_key_servers: \[\]$'; t $(( $? == 0 )) "Föderation an mit Erlaubt-Liste (federation_domain_whitelist)"
MX_FED_ALLOW=""; mx_hs_yaml > "$T/hs2.yaml"; ! has "$T/hs2.yaml" 'federation_domain_whitelist'; t $(( $? == 0 )) "Föderation an ohne Liste: alle Server (nur bewusst)"
MX_FED=0
mx_compose_yml > "$T/compose.yml"
has "$T/compose.yml" "- '127.0.0.1:18130:8008'" && ! grep -E "^\s+- '?[0-9]" "$T/compose.yml" | grep -v "127.0.0.1" | grep -q . && has "$T/compose.yml" "image: $MX_IMAGE\$" && has "$T/compose.yml" "image: $MX_PG_IMAGE\$" \
    && has "$T/compose.yml" 'internal: true' && has "$T/compose.yml" '"gn.example:host-gateway"'
t $(( $? == 0 )) "Compose: Port nur 127.0.0.1, feste Abbilder, Datenbank nur im internen Netz, Webseite über host-gateway"
mx_nginx_text 0 > "$T/ng0"; has "$T/ng0" 'return 503' && ! has "$T/ng0" 'listen 443' && ! has "$T/ng0" 'proxy_pass'; t $(( $? == 0 )) "nginx ohne Zertifikat: nur ACME + 503"
mx_nginx_text 1 > "$T/ng1"
has "$T/ng1" 'location \^~ /_synapse/admin \{ return 404; \}' && has "$T/ng1" 'location ~ \^/_matrix/\(federation\|key\)/ \{ return 404; \}' && has "$T/ng1" 'proxy_pass http://127.0.0.1:18130;' \
    && has "$T/ng1" "root $MX_WEB_ROOT/current;" && has "$T/ng1" 'server_name chat.gn.example;' && has "$T/ng1" 'X-Frame-Options SAMEORIGIN' && has "$T/ng1" 'client_max_body_size 55m;'
t $(( $? == 0 )) "nginx: Admin-Schnittstelle nie von außen, Föderation aus = 404, Element statisch auf chat.<domain>"
grep -q 'location ~ ^/_matrix/client/\[^/\]+/account/3pid/(bind|unbind)\$ { default_type application/json; return 403' "$T/ng1"; t $(( $? == 0 )) "nginx: 3PID-Bindung an fremde Identitätsserver gesperrt"
MX_FED=1; mx_nginx_text 1 > "$T/ngf"; ! has "$T/ngf" '_matrix/\(federation'; t $(( $? == 0 )) "nginx: Föderation an → Federation-Pfade erreichbar (über 443)"; MX_FED=0
MX_NOTAUS=1 mx_nginx_text 1 > "$T/ngp"; has "$T/ngp" 'GN-MATRIX-NOTAUS' && has "$T/ngp" 'return 503' && ! has "$T/ngp" 'proxy_pass'; t $(( $? == 0 )) "nginx bei Not-Aus: 503, nichts erreicht Synapse"
# echter „nginx -t“ mit den erzeugten Blöcken (Wegwerf-Ordner, selbst signiertes Zertifikat) – normal, Föderation an, Not-Aus
if command -v openssl >/dev/null && [ -x /usr/sbin/nginx ]; then
    N=$T/ngx; mkdir -p "$N/conf" "$N/logs" "$N/le/matrix.gn.example" "$N/www/current"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=matrix.gn.example -keyout "$N/le/matrix.gn.example/privkey.pem" -out "$N/le/matrix.gn.example/fullchain.pem" >/dev/null 2>&1
    ( MX_LE_LIVE=$N/le; MX_WEB_ROOT=$N/www; mx_nginx_text 1 > "$N/conf/normal.conf"; MX_FED=1 mx_nginx_text 1 > "$N/conf/fed.conf"; MX_NOTAUS=1 mx_nginx_text 1 > "$N/conf/notaus.conf"; mx_nginx_text 0 > "$N/conf/ohne.conf" )
    for site in normal fed notaus ohne; do
        printf 'pid %s/logs/nginx.pid;\nerror_log %s/logs/error.log;\nevents {}\nhttp {\n    access_log off;\n    include %s/conf/%s.conf;\n}\n' "$N" "$N" "$N" "$site" > "$N/conf/nginx-$site.conf"
        sed -i "s#/var/log/nginx/#$N/logs/#g; s#root /var/www/letsencrypt;#root $N/www;#" "$N/conf/$site.conf"
        out=$(/usr/sbin/nginx -t -p "$N" -c "$N/conf/nginx-$site.conf" 2>&1); rc=$?
        t $(( rc == 0 )) "echter „nginx -t“: GhostChat-Block ($site) gültig $( [ $rc = 0 ] || echo "$out" | tail -2)"
    done
fi
mx_element_json > "$T/el.json"
command python3 -I -c 'import json,sys
c=json.load(open(sys.argv[1]))
assert c["default_server_config"]["m.homeserver"]["base_url"] == "https://matrix.gn.example" and c["brand"] == "GhostChat" and c["disable_custom_urls"] and c["disable_guests"]
assert c["default_federate"] is False and c["integrations_ui_url"] == "https://gn.example/ghostext.php" and c["integrations_widgets_urls"] == [] and "posthog" not in c and "bug_report_endpoint_url" not in c and c["element_call"]["disable"]
assert c["setting_defaults"]["UIFeature.registration"] is False and c["setting_defaults"]["UIFeature.locationSharing"] is False and c["setting_defaults"]["UIFeature.voip"] is False
assert "element.io" not in json.dumps(c) and "vector.im" not in json.dumps(c) and "matrix.org" not in json.dumps(c)' "$T/el.json"
t $(( $? == 0 )) "Element-Konfiguration: eigener Server fest, nur eigener Integrations-Manager (GhostExtensions), keine Analyse/Element-Call/Karten von Dritten, keine Registrierung"
mx_backup_hook_text > "$T/hook"
has "$T/hook" 'pg_dump -U synapse -Fc synapse' && has "$T/hook" 'matrix-daten.tar.gz' && has "$T/hook" '\./synapse' && has "$T/hook" 'MX_BACKUP_FEHLER=1' && has "$T/hook" 'matrix.env' && has "$T/hook" 'exclude=./synapse/media_store/remote_content'
t $(( $? == 0 )) "Backup-Hook: pg_dump + Synapse-Ordner (Signaturschlüssel, homeserver.yaml, Medien) + Einstellungen, Fehler wird gemeldet"
bash -n "$T/hook"; t $(( $? == 0 )) "Backup-Hook ist gültiges bash"

# ---- Einrichten (frisch) mit Attrappen
rm -f "$MX_ENV"; : > "$OUT"; : > "$ARGV"; : > "$LOG"
mkdir -p "$MX_DATA/synapse"; echo "$REG_SECRET" > "$MX_DATA/synapse/registration.secret"   # legt sonst Synapse beim ersten Start an
( ARGS=(install); mx_install neu ) >/dev/null; RC=$?
is "$RC" 0 "Einrichten läuft durch"
grep -q '^DIE' "$OUT" && sed -n '/^DIE/p' "$OUT"
[ -f "$MX_CONF" ] && [ "$(stat -c %a "$MX_ENV")" = 640 ] && [ "$(stat -c %a "$MX_DB_ENV")" = 600 ] && [ "$(stat -c %a "$MX_DATA/synapse/homeserver.yaml")" = 600 ]; t $(( $? == 0 )) "Rechte: matrix.env 0640, matrix-db.env 0600, homeserver.yaml 0600"
DBP=$(mx_env_get MX_DB_PASS); MAC=$(mx_env_get MX_MACAROON); FRM=$(mx_env_get MX_FORM); TOK=$(mx_env_get MX_ADMIN_TOKEN)
[[ "$DBP" =~ ^[0-9a-f]{64}$ ]] && [[ "$MAC" =~ ^[0-9a-f]{64}$ ]] && [ "$DBP" != "$MAC" ] && [ "$TOK" = syt_geheimerToken_gnsystem ]; t $(( $? == 0 )) "Geheimnisse erzeugt (Datenbank, Macaroon), System-Admin-Token in matrix.env"
grep -q "POSTGRES_PASSWORD=$DBP" "$MX_DB_ENV" && grep -q 'lc-collate=C' "$MX_DB_ENV"; t $(( $? == 0 )) "PostgreSQL: eigenes Passwort, C-Sortierung (Synapse-Pflicht)"
grep -q 'oidc ensure --url=https://matrix.gn.example --web=https://chat.gn.example --foederation=0 --rotate' "$LOG"; t $(( $? == 0 )) "OIDC-App angelegt (Weiterleitung matrix., Startseite chat., Föderation 0)"
grep -q "client_secret: \"$OIDC_SEC\"" "$MX_DATA/synapse/homeserver.yaml" && [ "$(mx_env_get MX_OIDC_SECRET)" = "$OIDC_SEC" ]; t $(( $? == 0 )) "OIDC-Geheimnis nur in matrix.env + homeserver.yaml"
[ -f "$MX_WEB_ROOT/current/index.html" ] && [ -f "$MX_WEB_ROOT/current/config.json" ] && grep -q "curl element" "$LOG"; t $(( $? == 0 )) "Element Web geladen, Prüfsumme ok, config.json geschrieben"
[ -f "$MX_UNIT_DIR/ghostnode-matrix.service" ] && grep -q 'ExecStart=/usr/local/bin/ghostnode matrix wache auto' "$MX_UNIT_DIR/ghostnode-matrix-wache.service" && grep -q 'OnUnitActiveSec=5min' "$MX_UNIT_DIR/ghostnode-matrix-sync.timer"
t $(( $? == 0 )) "Dienst + Timer (Wache 1 min, Abgleich 5 min)"
[ -f "$CONF_DIR/backup.d/matrix.sh" ] && has "$MX_NGINX_DIR/sites-available/ghostnode-matrix.conf" 'listen 443'; t $(( $? == 0 )) "Backup-Hook + nginx mit HTTPS"
grep -q 'certbot .* -d matrix.gn.example -d chat.gn.example' "$ARGV"; t $(( $? == 0 )) "ein Zertifikat für matrix. + chat."
# Abgleich beim Einrichten: eve (gesperrt auf der Webseite) + bob (ohne Recht) gesperrt, dave bleibt (nicht von uns gesperrt), carol (RootAdmin) Admin
is "$(synj 'd["users"]["@eve:gn.example"]["locked"], d["users"]["@bob:gn.example"]["locked"], d["users"]["@alice:gn.example"]["locked"], d["users"]["@dave:gn.example"]["locked"]')" "(True, True, False, True)" "Abgleich: gesperrt/gebannt + ohne Recht → gesperrt, erlaubt bleibt frei, fremde Sperre bleibt"
is "$(synj 'd["users"]["@carol:gn.example"]["admin"], d["users"]["@frank:gn.example"]["admin"], d["users"]["@alice:gn.example"]["admin"]')" "(True, True, False)" "RootAdmin → Admin; Admin von Hand bleibt; andere nie Admin"
grep -q '"granted": \["14"\]' "$T/ssolog" 2>/dev/null || grep -q '"granted":\["14"\]' "$T/ssolog"; t $(( $? == 0 )) "Admin-Vergabe ins Protokoll der Webseite"
command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["installed"] and d["url"]=="https://matrix.gn.example" and d["web_url"]=="https://chat.gn.example" and d["federation"] is False and d["users"]==7 and d["rooms"]==3 and d["sso"] is True' "$MX_STATE"
t $(( $? == 0 )) "Stand für die Admin-Karte (Adressen, Föderation aus, Konten, Räume)"
! grep -qE "$DBP|$MAC|$FRM|$OIDC_SEC|$TOK|$REG_SECRET" "$MX_STATE" "$MX_COMPOSE_DIR/docker-compose.yml" "$MX_WEB_ROOT/current/config.json" "$OUT" "$MX_UNIT_DIR"/* "$CONF_DIR/backup.d/matrix.sh"
t $(( $? == 0 )) "kein Geheimnis in Stand, Compose, Element-Konfiguration, Ausgaben, Diensten, Backup-Hook"
! grep -qE "$DBP|$MAC|$FRM|$OIDC_SEC|$TOK|$REG_SECRET" "$ARGV"; t $(( $? == 0 )) "kein Geheimnis in argv (docker, php, python3, certbot, systemctl)"
! grep -qE "$DBP|$OIDC_SEC|$TOK|$REG_SECRET" "$MX_LOG" 2>/dev/null; t $(( $? == 0 )) "kein Geheimnis im Protokoll"
[ "$(stat -c %a "$MX_LOG")" = 600 ]; t $(( $? == 0 )) "Protokoll nur für root lesbar (0600)"

# ---- zweiter Lauf: idempotent, kein neuer Download, Token bleibt, Geheimnis nicht neu
: > "$LOG"; : > "$OUT"
( ARGS=(install); mx_install neu ) >/dev/null; is "$?" 0 "zweiter Lauf ok"
! grep -q 'curl element' "$LOG" && ! grep -q -- '--rotate' "$LOG" && [ "$(mx_env_get MX_ADMIN_TOKEN)" = "$TOK" ] && [ "$(mx_env_get MX_DB_PASS)" = "$DBP" ]; t $(( $? == 0 )) "idempotent: kein Download, kein neues Geheimnis, Token bleibt"
# ---- 🧹 Aufbewahrung: Standard IPs 7 Tage + fremde Medien 90 Tage; eigene Medien/Nachrichten nie von selbst
HSR=$MX_DATA/synapse/homeserver.yaml
has "$HSR" '^user_ips_max_age: 7d$' && has "$HSR" '^  remote_media_lifetime: 90d$' && ! has "$HSR" 'local_media_lifetime' && ! has "$HSR" '^retention:'; t $(( $? == 0 )) "Aufbewahrung Standard: IPs 7 T, fremde Medien 90 T, eigene Medien + Nachrichten bleiben"
: > "$OUT"; ( ARGS=(aufbewahrung nachrichten 365); cmd_matrix ) < /dev/null > "$T/ret" 2>&1; t $(( $? != 0 )) "nachrichten ohne Terminal und ohne --ja → abgelehnt"
grep -q 'ENDGÜLTIG' "$T/ret" && ! has "$HSR" '^retention:'; t $(( $? == 0 )) "… mit Hinweis „endgültig“, nichts geändert"
( ARGS=(aufbewahrung nachrichten 1 --ja); cmd_matrix ) >/dev/null 2>&1; t $(( $? != 0 )) "nachrichten: unter 7 Tagen abgelehnt"
( ARGS=(aufbewahrung ips aus); cmd_matrix ) >/dev/null 2>&1; t $(( $? != 0 )) "ips aus gibt es nicht"
: > "$ARGV"; ( ARGS=(aufbewahrung nachrichten 365 --ja); cmd_matrix ) > "$T/ret" 2>&1; is "$?" 0 "nachrichten 365 --ja"
( ARGS=(aufbewahrung medien 180 --ja); cmd_matrix ) >/dev/null 2>&1
has "$HSR" '^retention:$' && has "$HSR" '^    max_lifetime: 365d$' && has "$HSR" '^  allowed_lifetime_max: 365d$' && has "$HSR" '^  local_media_lifetime: 180d$' && grep -q "^MX_RET_MSG_DAYS='365'$" "$MX_CONF"; t $(( $? == 0 )) "ausdrücklich eingeschaltet: Löschfristen in homeserver.yaml + gespeichert"
grep -q 'compose .* restart synapse' "$ARGV"; t $(( $? == 0 )) "Synapse wird neu gestartet (liest die Fristen beim Start)"
command python3 -I -c 'import sys
try: import yaml
except ImportError: sys.exit(0)
d=yaml.safe_load(open(sys.argv[1])); assert d["retention"]["enabled"] is True and d["media_retention"]=={"remote_media_lifetime":"90d","local_media_lifetime":"180d"} and d["user_ips_max_age"]=="7d"' "$HSR"; t $(( $? == 0 )) "homeserver.yaml bleibt gültiges YAML"
( mx_install pflege ) >/dev/null; has "$HSR" '^    max_lifetime: 365d$'; t $(( $? == 0 )) "Pflege (ghostnode update) behält die Fristen der Besitzerin"
( ARGS=(aufbewahrung nachrichten aus); cmd_matrix ) >/dev/null 2>&1; ( ARGS=(aufbewahrung medien aus); cmd_matrix ) >/dev/null 2>&1; ( ARGS=(aufbewahrung fremdmedien aus); cmd_matrix ) >/dev/null 2>&1; ( ARGS=(aufbewahrung ips 14); cmd_matrix ) >/dev/null 2>&1
( mx_install pflege ) >/dev/null
has "$HSR" '^user_ips_max_age: 14d$' && ! has "$HSR" '^media_retention:' && ! has "$HSR" '^retention:'; t $(( $? == 0 )) "ausschalten/ändern bleibt auch nach update (fremde Medien aus, IPs 14 T)"
( ARGS=(aufbewahrung fremdmedien 90); cmd_matrix ) >/dev/null 2>&1; ( ARGS=(aufbewahrung ips 7); cmd_matrix ) >/dev/null 2>&1
cp "$HSR" "$T/hs.ret"; ( mx_install pflege ) >/dev/null; cmp -s "$HSR" "$T/hs.ret"; t $(( $? == 0 )) "zweiter Lauf ändert nichts"
# Pflege mit neuem Pin: nie wechseln (nur Hinweis); update wechselt mit Backup
: > "$LOG"; : > "$OUT"
( MX_IMAGE=docker.io/matrixdotorg/synapse:v1.168.0@sha256:$(printf 'f%.0s' {1..64}); MX_VERSION=v1.168.0; ARGS=(--warten=5); mx_install pflege >/dev/null; mx_load; echo "$MX_IMAGE_RUN" > "$T/img" )
grep -q 'v1.167.1' "$T/img" && grep -q 'neuer fester Stand wartet' "$OUT" && ! grep -q run_backup "$LOG"; t $(( $? == 0 )) "Pflege (ghostnode update): kein Versionswechsel, fremde Optionen stören nicht"
( MX_IMAGE=docker.io/matrixdotorg/synapse:v1.168.0@sha256:$(printf 'f%.0s' {1..64}); MX_VERSION=v1.168.0; ARGS=(update); mx_install update >/dev/null; mx_load; echo "$MX_IMAGE_RUN" > "$T/img" )
grep -q 'v1.168.0' "$T/img" && grep -q run_backup "$LOG"; t $(( $? == 0 )) "update: Backup, dann neuer fester Stand"
# update ohne ghostnode-backup: eigenes geprüftes GhostChat-Backup – schlägt es fehl, wird nichts gewechselt
: > "$LOG"; : > "$OUT"
( MX_BACKUP_BIN=$T/fehlt; mx_backup_now() { echo "mx_backup_now" >> "$LOG"; return 1; }; MX_IMAGE=docker.io/matrixdotorg/synapse:v1.169.0@sha256:$(printf 'e%.0s' {1..64}); MX_VERSION=v1.169.0; ARGS=(update); mx_install update >/dev/null ); RC=$?
mx_load; [ "$RC" != 0 ] && grep -q mx_backup_now "$LOG" && grep -q 'Update abgebrochen' "$OUT" && [[ "$MX_IMAGE_RUN" != *v1.169.0* ]]; t $(( $? == 0 )) "update ohne Backup-Programm: eigenes Backup Pflicht, Fehler → Abbruch ohne Wechsel"
( ARGS=(update); mx_install update ) >/dev/null 2>&1   # zurück auf den Pin dieses Tests
# 🔐 Verschlüsselung neuer Räume: --verschluesselung=alle|privat (Standard privat = invite), bleibt bei späteren Läufen
argtest --verschluesselung=keine; t $(( $? != 0 )) "--verschluesselung nur alle|privat"
argtest --verschlüsselung=alle; t $(( $? == 0 )) "--verschlüsselung (mit Umlaut) angenommen"
( mx_load; [ "$MX_E2E" = privat ] && [ "$(mx_e2e_room_type)" = invite ] ); t $(( $? == 0 )) "Vorgabe: privat (encryption_enabled_by_default_for_room_type: invite)"
: > "$OUT"; ( ARGS=(update --verschluesselung=alle); mx_install update ) >/dev/null
has "$MX_DATA/synapse/homeserver.yaml" '^encryption_enabled_by_default_for_room_type: all$' && grep -q "^MX_E2E='alle'$" "$MX_CONF" && grep -q 'Brücken (Discord/Telegram) gehen nur' "$OUT"
t $(( $? == 0 )) "update --verschluesselung=alle → all, gespeichert, Hinweis zu Brücken"
( mx_install pflege ) >/dev/null; has "$MX_DATA/synapse/homeserver.yaml" '^encryption_enabled_by_default_for_room_type: all$'; t $(( $? == 0 )) "späteres Update (Pflege) behält „alle“"
mx_status > "$T/st-e2e.txt"; grep -q 'Verschlüsselung: alle neuen Räume' "$T/st-e2e.txt" && command python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["e2e"]=="alle"' "$MX_STATE"
t $(( $? == 0 )) "Status + Stand für die Admin-Karte zeigen die Verschlüsselung"
( ARGS=(update --verschluesselung=privat); mx_install update ) >/dev/null; has "$MX_DATA/synapse/homeserver.yaml" '^encryption_enabled_by_default_for_room_type: invite$'; t $(( $? == 0 )) "zurück auf privat"
# 📖 Raumverzeichnis: --verzeichnis=alle|admins|aus (Standard alle = Konten dieses Servers dürfen veröffentlichen)
argtest --verzeichnis=keine; t $(( $? != 0 )) "--verzeichnis nur alle|admins|aus"
HSY=$MX_DATA/synapse/homeserver.yaml
( ARGS=(update); mx_install update ) >/dev/null
command python3 -I -c 'import sys,re; t=open(sys.argv[1]).read(); m=re.search(r"^room_list_publication_rules:\n((?:  .*\n)+)", t, re.M); assert m, "Block fehlt"; b=m.group(1)
assert b.count("action: allow")==1 and b.count("action: deny")==1 and b.index("allow")<b.index("deny") and "@*:gn.example" in b' "$HSY"
t $(( $? == 0 )) "Raumverzeichnis Standard „alle“: erlaubt @*:Servername, danach alle anderen verboten"
grep -q "^MX_DIR='alle'$" "$MX_CONF"; t $(( $? == 0 )) "MX_DIR in matrix.conf gespeichert"
( ARGS=(update --verzeichnis=aus); mx_install update ) >/dev/null
command python3 -I -c 'import sys,re; t=open(sys.argv[1]).read(); m=re.search(r"^room_list_publication_rules:\n((?:  .*\n)+)", t, re.M); b=m.group(1); assert "allow" not in b and "action: deny" in b' "$HSY"
t $(( $? == 0 )) "--verzeichnis=aus: nur deny"
( ARGS=(update --verzeichnis=admins); mx_install update ) >/dev/null
command python3 -I -c 'import sys,re; t=open(sys.argv[1]).read(); m=re.search(r"^room_list_publication_rules:\n((?:  .*\n)+)", t, re.M); b=m.group(1); assert "@*:" not in b and b.count("allow")>=1 and b.rstrip().endswith("action: deny") and "@gnsystem:gn.example" in b' "$HSY"
t $(( $? == 0 )) "--verzeichnis=admins: nur Systembenutzer/Admins erlaubt, Rest deny"
( mx_install pflege ) >/dev/null; grep -q "^MX_DIR='admins'$" "$MX_CONF"; t $(( $? == 0 )) "späteres Update (Pflege) behält die Einstellung"
mx_status > "$T/st-dir.txt"; grep -q 'Raumverzeichnis: nur Server-Admins' "$T/st-dir.txt"; t $(( $? == 0 )) "Status zeigt das Raumverzeichnis"
( ARGS=(update --verzeichnis=alle); mx_install update ) >/dev/null; grep -q "^MX_DIR='alle'$" "$MX_CONF"; t $(( $? == 0 )) "zurück auf alle"
# 🧩 Integrations-Manager: Standard GhostExtensions (eigener Dienst), Scalar nur mit Bestätigung, aus; Not-Aus → Scalar weg
EL=$MX_WEB_ROOT/current/config.json
command python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); assert c["integrations_ui_url"]=="https://gn.example/ghostext.php" and c["integrations_rest_url"]=="https://gn.example/_matrix/integrations/v1" and c["integrations_widgets_urls"]==[] and c["setting_defaults"]["UIFeature.widgets"] is True and "vector.im" not in json.dumps(c)' "$EL" \
    && grep -q "^MX_EXT='ghostextensions'$" "$MX_CONF"
t $(( $? == 0 )) "Integrations-Manager: Standard GhostExtensions (Hauptdomain, Widget-Adressen ohne Manager-Token, nichts von Element)"
grep -q 'oidc ensure' "$LOG" && grep -q 'ext erweiterungen --an=1 --servername=gn.example --lokal=http://127.0.0.1:18130 --web=https://chat.gn.example --seite=https://gn.example' "$LOG"
t $(( $? == 0 )) "Einrichten meldet GhostExtensions an die Webseite (Servername, lokale Adresse nur 127.0.0.1, Element-Adresse)"
: > "$LOG"; ( ARGS=(erweiterungen aus); mx_integ_cmd ) >/dev/null
command python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); assert c["integrations_ui_url"] is None and c["setting_defaults"]["UIFeature.widgets"] is False' "$EL" && grep -q "^MX_EXT='aus'$" "$MX_CONF" && grep -q 'ext erweiterungen --an=0' "$LOG" \
    && command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["extensions"]=="aus" and d["integrations"] is False' "$MX_STATE"
t $(( $? == 0 )) "erweiterungen aus: kein Manager, keine Widgets, Webseite aus, Stand"
grep -qx '      widgets: ""' "$MX_DATA/synapse/homeserver.yaml"; t $(( $? == 0 )) "erweiterungen aus: Synapse-Modul lässt keine Widgets zu"
( mx_install pflege ) >/dev/null; grep -q "^MX_EXT='aus'$" "$MX_CONF"; t $(( $? == 0 )) "Pflege (ghostnode update) behält „aus“"
( ARGS=(erweiterungen ghostextensions); mx_integ_cmd ) >/dev/null; grep -q "^MX_EXT='ghostextensions'$" "$MX_CONF" && grep -q 'ghostext.php' "$EL"; t $(( $? == 0 )) "erweiterungen ghostextensions"
grep -qx '      widgets: "https://gn.example/ghostext.php?v=w&"' "$MX_DATA/synapse/homeserver.yaml"; t $(( $? == 0 )) "erweiterungen ghostextensions: Synapse-Modul nur mit eigener Widget-Seite (kein /addwidget fremder Seiten, kein Jitsi-Widget)"
( ARGS=(erweiterungen scalar); mx_integ_cmd ) < /dev/null >/dev/null 2>&1; t $(( $? != 0 )) "erweiterungen scalar ohne Terminal und ohne --ja → abgelehnt"
grep -q "^MX_EXT='ghostextensions'$" "$MX_CONF"; t $(( $? == 0 )) "abgelehnt → bleibt GhostExtensions"
( ARGS=(integrationen an); mx_integ_cmd ) < /dev/null >/dev/null 2>&1; t $(( $? != 0 )) "alter Name: integrationen an ohne Terminal und ohne --ja → abgelehnt"
( ARGS=(erweiterungen kaputt); mx_integ_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Modus → Fehler"
: > "$OUT"; ( ARGS=(integrationen an --ja); mx_integ_cmd ) >> "$OUT"; is "$?" 0 "integrationen an --ja (alter Name = scalar)"
! grep -q '^      widgets:' "$MX_DATA/synapse/homeserver.yaml"; t $(( $? == 0 )) "scalar: Synapse-Modul prüft Widgets nicht (Scalar bringt eigene Seiten)"
command python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); assert c["integrations_ui_url"]=="https://scalar.vector.im/" and c["integrations_rest_url"]=="https://scalar.vector.im/api" and "https://scalar.vector.im/_matrix/integrations/v1" in c["integrations_widgets_urls"] and c["setting_defaults"]["UIFeature.widgets"] is True and c["setting_defaults"]["UIFeature.voip"] is False' "$EL" \
    && grep -q "^MX_INTEG='1'$" "$MX_CONF" && grep -q "^MX_EXT='scalar'$" "$MX_CONF" && grep -q 'CLOUD Act' "$OUT" && command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["integrations"] is True and d["extensions"]=="scalar"' "$MX_STATE"
t $(( $? == 0 )) "scalar: Scalar (Element-Doku), Widgets an, gespeichert, Warnung (CLOUD Act), Stand für die Karte"
( mx_install pflege ) >/dev/null; command python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["integrations_ui_url"]=="https://scalar.vector.im/"' "$MX_WEB_ROOT/current/config.json"; t $(( $? == 0 )) "Pflege (ghostnode update) behält die Einstellung"
mx_load; PANIK=true; mx_wache auto
command python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); assert c["integrations_ui_url"]=="https://gn.example/ghostext.php" and "vector.im" not in json.dumps(c)' "$EL" && grep -q "^MX_INTEG='0'$" "$MX_CONF" && grep -q "^MX_EXT='ghostextensions'$" "$MX_CONF"
grep -qx '      widgets: "https://gn.example/ghostext.php?v=w&"' "$MX_DATA/synapse/homeserver.yaml"; t $(( $? == 0 )) "Not-Aus: Widget-Regel von GhostExtensions sofort im Synapse-Modul"
t $(( $? == 0 )) "Not-Aus → Scalar aus, GhostExtensions übernimmt (bleibt so)"
( ARGS=(integrationen an --ja); mx_integ_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "während Not-Aus Scalar nicht einschaltbar"
PANIK=false; mx_wache auto; mx_load; [ "$MX_INTEG" = 0 ] && [ "$MX_EXT" = ghostextensions ]; t $(( $? == 0 )) "nach dem Not-Aus bleibt Scalar aus"
# Übernahme alter Stände: MX_INTEG='1' ohne MX_EXT → scalar, sonst GhostExtensions
cp "$MX_CONF" "$T/conf.bak"
sed -i "/^MX_EXT=/d; s/^MX_INTEG=.*/MX_INTEG='1'/" "$MX_CONF"; ( unset MX_EXT MX_INTEG; mx_load; [ "$MX_EXT" = scalar ] ); t $(( $? == 0 )) "Übernahme: integrationen an (alt) → scalar"
sed -i "/^MX_EXT=/d; s/^MX_INTEG=.*/MX_INTEG='0'/" "$MX_CONF"; ( unset MX_EXT MX_INTEG; mx_load; [ "$MX_EXT" = ghostextensions ] ); t $(( $? == 0 )) "Übernahme: aus (alt) → GhostExtensions (neuer Standard)"
cp "$T/conf.bak" "$MX_CONF"; mx_load

# ---- Abgleich: Freigeben nur selbst gesperrter Konten, Grenze, Admin-Entzug
SUBS='["11","12","13","14","15"]'; : > "$OUT"
mx_sync; is "$(synj 'd["users"]["@bob:gn.example"]["locked"], d["users"]["@dave:gn.example"]["locked"]')" "(False, True)" "Recht wieder da → selbst gesperrtes Konto frei; fremde Sperre bleibt"
SSO_SUBS='{"subs":{}}'; mx_sync; is "$(synj 'd["users"]["@carol:gn.example"]["admin"], d["users"]["@frank:gn.example"]["admin"]')" "(False, True)" "kein RootAdmin mehr → selbst vergebener Admin entzogen, Admin von Hand bleibt"
SUBS='[]'; GESPERRT='["13"]'; MX_SYNC_MAX=2; : > "$OUT"; mx_sync
is "$(synj 'd["users"]["@alice:gn.example"]["locked"], d["users"]["@eve:gn.example"]["locked"]')" "(False, True)" "zu viele ohne Recht auf einmal → nichts gesperrt (gebannte trotzdem)"
grep -q 'zu viele Konten ohne Recht' "$OUT"; t $(( $? == 0 )) "Warnung bei zu vielen Sperren"
MX_SYNC_MAX=25; SUBS='["11","12","14","15"]'
( printf '{"v":1,"ok":true,"subs":["1;rm"],"gesperrt":[]}' > "$T/bad"; php() { cat "$T/bad"; }; mx_liste ); t $(( $? != 0 )) "ungültige Liste der Webseite → nichts geändert"

# ---- 💬 Zentrale: persönliche, kurzlebige Zugänge je Synapse-Admin aus dem Abgleich (nur bei „admin an“)
ZT=$CONF_DIR/matrix-admin.env.14.token; SSO_SUBS='{"subs":{"carol":"14"}}'
rm -f "$CONF_DIR/matrix-admin.env"; : > "$ARGV"; mx_sync; [ ! -e "$ZT" ]; t $(( $? == 0 )) "Zentrale: ohne „admin an“ kein Zugang"
: > "$CONF_DIR/matrix-admin.env"; : > "$CONF_DIR/matrix-admin.env.99.token"; mx_sync
ZTOK=$(cat "$ZT" 2>/dev/null)
[ "$(stat -c %a "$ZT")" = 640 ] && [ "$(synj "d['tokens'].get('$ZTOK')")" = "@carol:gn.example" ] && [ ! -e "$CONF_DIR/matrix-admin.env.99.token" ] \
    && [ "$(synj "d['puppets']['$ZTOK'] > 0")" = True ] && ! grep -q "$ZTOK" "$ARGV" "$OUT" "$MX_LOG"
t $(( $? == 0 )) "Zentrale: Admin aus dem Abgleich bekommt einen eigenen Zugang (0640, mit Ablauf, nie in argv/Protokoll); fremde Datei weg"
mx_sync; [ "$(cat "$ZT")" = "$ZTOK" ]; t $(( $? == 0 )) "Zentrale: frischer Zugang bleibt (kein neuer je Abgleich)"
touch -d '-40 minutes' "$ZT"; mx_sync; ZTOK2=$(cat "$ZT")
[ "$ZTOK2" != "$ZTOK" ] && [ "$(synj "d['tokens'].get('$ZTOK')")" = None ] && [ "$(synj "d['tokens'].get('$ZTOK2')")" = "@carol:gn.example" ]
t $(( $? == 0 )) "Zentrale: nach 30 min erneuert, alter Zugang abgemeldet"
echo unberuehrt > "$T/ziel"; ln -sf "$T/ziel" "$CONF_DIR/matrix-admin.env.14.token.neu"; touch -d '-40 minutes' "$ZT"; mx_sync
[ ! -L "$CONF_DIR/matrix-admin.env.14.token.neu" ] && [ "$(cat "$T/ziel")" = unberuehrt ] && [ ! -L "$ZT" ] && [ "$(stat -c %a "$ZT")" = 640 ]; t $(( $? == 0 )) "Zentrale: Verweis als Zwischendatei wird nicht befolgt"
ZTOK=$(cat "$ZT"); SSO_SUBS='{"subs":{}}'; mx_sync
[ ! -e "$ZT" ] && [ "$(synj "d['tokens'].get('$ZTOK')")" = None ]; t $(( $? == 0 )) "Zentrale: kein Synapse-Admin mehr → Zugang abgemeldet, Datei weg"
SSO_SUBS='{"subs":{"carol":"14"}}'; mx_sync; ZTOK=$(cat "$ZT"); rm -f "$CONF_DIR/matrix-admin.env"; mx_sync
[ ! -e "$ZT" ] && [ "$(synj "d['tokens'].get('$ZTOK')")" = None ]; t $(( $? == 0 )) "Zentrale: „admin aus“ → alle Zugänge abgemeldet"
SSO_SUBS='{"subs":{"carol":"14"}}'
# ---- 💬 Räume erstellen nur mit chat.create (Synapse-Modul gn_raumrechte, Erlaubt-Liste aus dem Abgleich)
RL=$MX_MOD_DIR/raum-erlaubt.json
has "$MX_COMPOSE_DIR/docker-compose.yml" '^      PYTHONPATH: /data/gnmod$'; t $(( $? == 0 )) "Compose: Synapse findet das Modul (PYTHONPATH=/data/gnmod)"
HSY=$MX_DATA/synapse/homeserver.yaml
has "$HSY" '^  - module: gn_raumrechte\.GnRaumrechte$' && has "$HSY" '^      liste: /data/gnmod/raum-erlaubt\.json$' && has "$HSY" '^      immer: \["@gnsystem:gn\.example"\]$' \
    && has "$HSY" '^      muster: \[\]$' && has "$HSY" '^      max_alter: 3600$'
t $(( $? == 0 )) "homeserver.yaml: Modul „Räume erstellen“ (Liste, gnsystem immer, ohne Brücken keine Muster, 1 h)"
cmp -s "$MX_MOD_DIR/gn_raumrechte.py" "$MX_RAUM_SRC" && [ "$(stat -c '%a %U' "$MX_MOD_DIR/gn_raumrechte.py")" = "644 root" ] && [ "$(stat -c '%a %U' "$MX_MOD_DIR")" = "755 root" ] && [ "$(stat -c %a "$RL")" = 640 ]
t $(( $? == 0 )) "Modul aus dem Checkout (root, 0644, Ordner root 0755), Liste 0640"
( MX_HS_CHANGED=0; mx_files; echo "$MX_HS_CHANGED" > "$T/hsch" ); is "$(cat "$T/hsch")" 0 "Modul unverändert → kein Neustart nötig"
( printf '# alt\n' > "$MX_MOD_DIR/gn_raumrechte.py"; mx_files; echo "$MX_HS_CHANGED" > "$T/hsch" ); is "$(cat "$T/hsch")" 1 "Modul geändert → Synapse-Neustart (lädt Module nur beim Start)"
cmp -s "$MX_MOD_DIR/gn_raumrechte.py" "$MX_RAUM_SRC"; t $(( $? == 0 )) "… und wieder der Stand aus dem Checkout"
mkdir -p "$T/fremd"; mv "$MX_MOD_DIR" "$T/modalt"; ln -s "$T/fremd" "$MX_MOD_DIR"; ( mx_files ) >/dev/null 2>&1
[ ! -L "$MX_MOD_DIR" ] && [ -d "$MX_MOD_DIR" ] && [ ! -e "$T/fremd/gn_raumrechte.py" ] && cmp -s "$MX_MOD_DIR/gn_raumrechte.py" "$MX_RAUM_SRC"
t $(( $? == 0 )) "Modul-Ordner als Verweis untergeschoben (Synapse-Benutzer) → ersetzt, nie dem Verweis gefolgt"
rm -rf "$MX_MOD_DIR"; mv "$T/modalt" "$MX_MOD_DIR"
raum() { command python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["v"]==1 and isinstance(d["zeit"],int); print(",".join(d["erlaubt"]))' "$RL"; }
ERSTELLER='["11","12","13","99"]'; GESPERRT='["13"]'; mx_sync
is "$(raum)" "@alice:gn.example,@bob:gn.example" "Abgleich: Liste = Konten mit chat.access UND chat.create (gesperrte/unbekannte nie)"
ERSTELLER='["11"]'; mx_sync; is "$(raum)" "@alice:gn.example" "Recht chat.create weg → beim nächsten Abgleich aus der Liste"
unset ERSTELLER; mx_sync; is "$(raum)" "" "Webseite ohne Feld „ersteller“ (zu alt) → leere Liste (nur gnsystem/Brücken)"
ERSTELLER='["11"]'; mx_sync; printf 'kaputt' > "$T/rl.bak"; cp "$RL" "$T/rl.ok"
( printf '{"v":1,"ok":true,"subs":["11"],"gesperrt":[],"ersteller":["1;rm"]}' > "$T/bad"; php() { cat "$T/bad"; }; mx_sync ) >/dev/null; cmp -s "$RL" "$T/rl.ok"; t $(( $? == 0 )) "ungültige Ersteller-Liste → Abgleich bricht ab, Liste unverändert"
GESPERRT='["13"]'
( mxb_on() { [ "$1" = discord ]; }; mxb_bot_id() { echo "@discordbot:gn.example"; }; mxb_ns_re() { echo '^@discord_.*:gn\.example$'; }; MXB_NAMES=(discord telegram); mx_raum_yaml > "$T/raum-br.yaml" )
has "$T/raum-br.yaml" 'immer: \["@gnsystem:gn\.example", "@discordbot:gn\.example"\]' && has "$T/raum-br.yaml" 'muster: \["\^@discord_\.\*:gn\\\\\.example\$"\]'; t $(( $? == 0 )) "Brücke an → Bot + Geister-Namensraum dürfen immer"
# Modul selbst (Attrappe von synapse.module_api – kein echtes Synapse)
mkdir -p "$T/pyfake/synapse/module_api"
printf 'NOT_SPAM = "NOT_SPAM"\n' > "$T/pyfake/synapse/module_api/__init__.py"; : > "$T/pyfake/synapse/__init__.py"
printf 'class Codes:\n    FORBIDDEN = "M_FORBIDDEN"\nclass SynapseError(Exception):\n    def __init__(self, code, msg, errcode=None):\n        super().__init__(msg); self.code, self.msg, self.errcode = code, msg, errcode\nclass ConfigError(Exception): pass\n' > "$T/pyfake/synapse/module_api/errors.py"
cp "$MX_RAUM_SRC" "$T/pyfake/"
cat > "$T/raumtest.py" <<'PY'
import asyncio, json, logging, os, sys, time
logging.disable(logging.CRITICAL)   # erwartete Warnungen des Moduls (fail closed) nicht in die Ausgabe
sys.path[:0] = [sys.argv[1]]
import gn_raumrechte as g
from synapse.module_api.errors import SynapseError, ConfigError
L = sys.argv[2]
from types import MappingProxyType as FZ   # Synapse liefert eingefrorene Inhalte (JsonMapping, Listen als Tupel)
class Ev:
    def __init__(self, typ, sender, content, room_id="!x:gn.example", sk=""):
        self.type, self.sender, self.content, self.room_id, self._sk = typ, sender, FZ(content), room_id, sk
    def is_state(self): return self._sk is not None
    @property
    def state_key(self): return self._sk
class Api:
    rooms = {}; admins = {"@root:gn.example"}; kaputt = False
    def register_spam_checker_callbacks(self, **kw): self.kw = kw; self.cb = kw["user_may_create_room"]
    async def is_user_admin(self, u):
        if self.kaputt: raise RuntimeError("db")
        return u in self.admins
    async def get_room_state(self, room_id, event_filter=None):
        if self.kaputt: raise RuntimeError("db")
        r = self.rooms.get(room_id, {}); out = {}
        for (t, k), ev in r.items():
            if any(t == ft and (fk is None or fk == k) for ft, fk in event_filter): out[(t, k)] = ev
        return out
api = Api()
def raum(rid, creator, members, extra=None):
    c = {"room_version": "12"}; c.update(extra or {})
    st = {("m.room.create", ""): Ev("m.room.create", creator, c, rid)}
    for u, mem in members.items(): st[("m.room.member", u)] = Ev("m.room.member", u, {"membership": mem}, rid, u)
    api.rooms[rid] = st
cfg = g.GnRaumrechte.parse_config({"liste": L, "immer": ["@gnsystem:gn.example"], "muster": ["^@discord_.*:gn\\.example$"], "max_alter": 3600})
m = g.GnRaumrechte(cfg, api)
def darf(u, c=None):
    try: return asyncio.run(api.cb(u, c or {})) == "NOT_SPAM"
    except SynapseError as e:
        assert e.code == 403 and e.errcode == "M_FORBIDDEN" and "nicht freigeschaltet" in e.msg; return False
def schreib(ids, zeit=None):
    with open(L, "w") as f: json.dump({"v": 1, "zeit": int(time.time()) if zeit is None else zeit, "erlaubt": ids}, f)
    os.utime(L, ns=(time.time_ns(), time.time_ns() + 1000))
out = []
schreib(["@alice:gn.example"])
out.append(darf("@alice:gn.example") and not darf("@bob:gn.example"))                           # 0 Liste
out.append(darf("@gnsystem:gn.example") and darf("@discord_123:gn.example") and not darf("@discord_1:fremd.org"))   # 1 immer/muster
dm = {"is_direct": True, "invite": ["@alice:gn.example"], "preset": "trusted_private_chat"}
out.append(darf("@bob:gn.example", dm))                                                           # 2 Direktnachricht
out.append(not darf("@bob:gn.example", dict(dm, invite=["@a:gn.example", "@c:gn.example"])) and not darf("@bob:gn.example", dict(dm, visibility="public"))
           and not darf("@bob:gn.example", dict(dm, creation_content={"type": "m.space"})) and not darf("@bob:gn.example", dict(dm, room_alias_name="x"))
           and not darf("@bob:gn.example", {"preset": "private_chat", "name": "Raum"}))              # 3 Raum/Space als DM getarnt
schreib(["@alice:gn.example"], zeit=int(time.time()) - 7200)
out.append(not darf("@alice:gn.example") and darf("@gnsystem:gn.example"))                        # 4 zu alt → fail closed
with open(L, "w") as f: f.write("{kaputt")
out.append(not darf("@alice:gn.example") and darf("@gnsystem:gn.example"))                        # 5 unlesbar → fail closed
os.remove(L)
out.append(not darf("@alice:gn.example") and darf("@discord_9:gn.example"))                       # 6 fehlt → fail closed
schreib(["@bob:gn.example"]); out.append(darf("@bob:gn.example"))                                 # 7 neue Liste gilt sofort
bad = 0
for c in ({"liste": "rel.json"}, {"liste": L, "muster": ["discord_.*"]}, {"liste": L, "max_alter": 5}):
    try: g.GnRaumrechte.parse_config(c)
    except ConfigError: bad += 1
out.append(bad == 3)                                                                               # 8 Konfiguration geprüft
# DM darf nicht nachträglich zum Gruppenraum werden (user_may_invite, check_event_for_spam, user_may_publish_room)
def ok(name, *a):
    try: return asyncio.run(api.kw[name](*a)) == "NOT_SPAM"
    except SynapseError as e:
        assert e.code == 403 and e.errcode == "M_FORBIDDEN" and "Direktnachricht" in e.msg; return False
def ev_ok(typ, sender, content, rid, sk=""):
    r = asyncio.run(api.kw["check_event_for_spam"](Ev(typ, sender, content, rid, sk)))
    assert r == "NOT_SPAM" or (isinstance(r, str) and ("Direktnachricht" in r or "nicht freigeschaltet" in r)), r
    return r == "NOT_SPAM"
schreib(["@alice:gn.example"])
B, A, C = "@bob:gn.example", "@alice:gn.example", "@carol:gn.example"
raum("!dm:gn.example", B, {B: "join"})                                                               # bob (ohne Recht) legt DM an
out.append(ok("user_may_invite", B, A, "!dm:gn.example") and ev_ok("m.room.join_rules", B, {"join_rule": "invite"}, "!dm:gn.example")
           and ev_ok("m.room.message", B, {"body": "hi"}, "!dm:gn.example", None) and ev_ok("m.room.name", B, {"name": "Wir"}, "!dm:gn.example"))   # 9 DM bleibt nutzbar
raum("!dm:gn.example", B, {B: "join", A: "invite"})
out.append(not ok("user_may_invite", B, C, "!dm:gn.example") and not ok("user_may_invite", A, C, "!dm:gn.example")
           and not ok("user_may_send_3pid_invite", B, "email", "c@x.example", "!dm:gn.example"))     # 10 dritte Person (auch durch Berechtigte, auch 3pid) → nein
out.append(not ev_ok("m.room.join_rules", B, {"join_rule": "public"}, "!dm:gn.example") and not ev_ok("m.room.join_rules", A, {"join_rule": "knock"}, "!dm:gn.example")
           and not ev_ok("m.room.join_rules", B, {"join_rule": "restricted", "allow": []}, "!dm:gn.example") and not ev_ok("m.room.canonical_alias", B, {"alias": "#x:gn.example"}, "!dm:gn.example")
           and not ev_ok("m.space.child", B, {"via": ["gn.example"]}, "!dm:gn.example", "!y:gn.example") and not ev_ok("m.space.parent", B, {"via": ["gn.example"]}, "!dm:gn.example", "!y:gn.example")
           and not ev_ok("m.room.create", B, {"type": "m.space"}, "!neu:gn.example") and ev_ok("m.room.join_rules", B, {"join_rule": "public"}, "!dm:gn.example", None))   # 11 öffnen/Alias/Space → nein
out.append(not ok("user_may_publish_room", B, "!dm:gn.example") and not ok("user_may_publish_room", A, "!dm:gn.example"))   # 12 Raumverzeichnis → nein
raum("!tp:gn.example", A, {A: "join", B: "invite"}, {"additional_creators": (B,)})                 # trusted_private_chat: bob ist Mit-Ersteller
out.append(not ok("user_may_invite", A, C, "!tp:gn.example") and not ev_ok("m.room.join_rules", A, {"join_rule": "public"}, "!tp:gn.example"))   # 13 alle Ersteller zählen
raum("!gr:gn.example", A, {A: "join", B: "join", C: "join", "@d:gn.example": "invite"})
out.append(ok("user_may_invite", B, "@e:gn.example", "!gr:gn.example") and ev_ok("m.room.join_rules", A, {"join_rule": "public"}, "!gr:gn.example")
           and ev_ok("m.room.canonical_alias", A, {"alias": "#g:gn.example"}, "!gr:gn.example") and ev_ok("m.space.child", A, {"via": ["gn.example"]}, "!gr:gn.example", "!z:gn.example")
           and ok("user_may_publish_room", A, "!gr:gn.example") and ev_ok("m.room.create", A, {"type": "m.space"}, "!sp:gn.example"))   # 14 berechtigter Ersteller darf alles
G, R = "@gnsystem:gn.example", "@root:gn.example"
out.append(ok("user_may_invite", G, C, "!dm:gn.example") and ok("user_may_invite", "@discord_7:gn.example", C, "!dm:gn.example")
           and ev_ok("m.room.join_rules", G, {"join_rule": "public"}, "!dm:gn.example") and ev_ok("m.space.parent", G, {"via": ["gn.example"]}, "!dm:gn.example", "!s:gn.example")
           and ok("user_may_publish_room", G, "!dm:gn.example") and ev_ok("m.room.canonical_alias", R, {"alias": "#a:gn.example"}, "!dm:gn.example")
           and ok("user_may_publish_room", R, "!dm:gn.example"))                                     # 15 gnsystem/Brücken/Server-Admins unberührt
raum("!gs:gn.example", G, {G: "join", A: "join", B: "join"}); raum("!ad:gn.example", R, {R: "join", A: "join", B: "join"})
out.append(ok("user_may_invite", B, C, "!gs:gn.example") and ok("user_may_invite", B, C, "!ad:gn.example"))   # 16 Räume von gnsystem/Admins sind keine DMs
with open(L, "w") as f: f.write("{kaputt")
raum("!dm2:gn.example", B, {B: "join"})
out.append(ok("user_may_invite", B, A, "!dm2:gn.example") and not ok("user_may_invite", B, C, "!gr:gn.example") and ok("user_may_invite", B, C, "!gs:gn.example")
           and darf(B, {"is_direct": True, "invite": [A], "preset": "trusted_private_chat"}))     # 17 Liste kaputt: DMs gehen, Räume ohne Liste-Ersteller fail closed
schreib(["@alice:gn.example"]); api.kaputt = True
out.append(not ok("user_may_invite", B, A, "!gr:gn.example") and not ev_ok("m.room.join_rules", B, {"join_rule": "public"}, "!gr:gn.example")
           and not ok("user_may_publish_room", B, "!gr:gn.example") and ok("user_may_invite", G, C, "!gr:gn.example") and ev_ok("m.room.message", B, {}, "!gr:gn.example", None))   # 18 Raumzustand unlesbar → nein (gnsystem weiter ja)
api.kaputt = False
dm = {"is_direct": True, "invite": [A], "preset": "trusted_private_chat"}
out.append(darf(B, dict(dm, initial_state=[{"type": "m.room.encryption", "state_key": "", "content": {"algorithm": "m.megolm.v1.aes-sha2"}}]))
           and not darf(B, dict(dm, initial_state=[{"type": "m.room.join_rules", "state_key": "", "content": {"join_rule": "public"}}]))
           and not darf(B, dict(dm, initial_state=[{"type": "m.space.parent", "state_key": "!s:gn.example", "content": {}}]))
           and not darf(B, dict(dm, initial_state=[{"type": "m.room.canonical_alias", "state_key": "", "content": {"alias": "#x:gn.example"}}])))   # 19 getarnte Startzustände beim Anlegen
# 🧩 Widgets: nur GhostExtensions-Seite, Entfernen immer, gnsystem/Admins ausgenommen, "" = keine, fehlt = keine Prüfung
W = "https://gn.example/ghostext.php?v=w&"
def w_ok(sender, content, typ="im.vector.modular.widgets", sk="w1"):
    r = asyncio.run(api.kw["check_event_for_spam"](Ev(typ, sender, content, "!gr:gn.example", sk)))
    assert r == "NOT_SPAM" or (isinstance(r, str) and "GhostExtensions" in r), r
    return r == "NOT_SPAM"
g.GnRaumrechte(g.GnRaumrechte.parse_config({"liste": L, "immer": ["@gnsystem:gn.example"], "widgets": W}), api)
out.append(w_ok(A, {"type": "m.custom", "url": W + "k=pad&room=$matrix_room_id#u=x"}) and w_ok(B, {}) and not w_ok(B, {"type": "m.custom", "url": "https://evil.example/"})
           and not w_ok(B, {"type": "jitsi", "url": "https://chat.gn.example/jitsi.html#conf"}) and not w_ok(B, {"type": "m.custom", "url": "https://gn.example/ghostext.php?v=x&"})
           and not w_ok(B, {"type": "m.custom", "url": W + "\nx"}) and not w_ok(B, {"type": "m.custom", "url": "https://evil.example/"}, "m.widget") and not w_ok(B, {"type": "m.custom"})
           and w_ok(G, {"type": "m.custom", "url": "https://evil.example/"}) and w_ok(R, {"type": "jitsi", "url": "https://x.example/"})
           and w_ok(B, {"url": "https://evil.example/"}, "im.vector.modular.widgets", None))           # 20 Widgets nur über GhostExtensions
g.GnRaumrechte(g.GnRaumrechte.parse_config({"liste": L, "widgets": ""}), api)
out.append(not w_ok(A, {"type": "m.custom", "url": W}) and w_ok(A, {}))                               # 21 widgets "" → keine (Entfernen geht)
api.kaputt = True; out.append(not w_ok(R, {"type": "jitsi", "url": "https://x.example/"})); api.kaputt = False   # 22 Admin-Prüfung kaputt → auch Server-Admin nein (fail closed)
g.GnRaumrechte(g.GnRaumrechte.parse_config({"liste": L}), api)
out.append(w_ok(B, {"type": "m.custom", "url": "https://evil.example/"}))                              # 23 ohne „widgets“ (Scalar) keine Prüfung
bad = 0
for c in ({"liste": L, "widgets": "http://gn.example/x"}, {"liste": L, "widgets": 5}, {"liste": L, "widgets": "https://gn.example/a b"}, {"liste": L, "widgets": "https://"}):
    try: g.GnRaumrechte.parse_config(c)
    except ConfigError: bad += 1
out.append(bad == 4)                                                                                 # 24 Widget-Konfiguration geprüft
# 🤖 Gruppe „bots“ („ghostnode bot raeume“) – die /createRoom-Körper genau so, wie GhostBot sie sendet (node_discord struktur.js makeRoom)
T_ = "@ghostbot:gn.example"
def zustand(typ, content): return {"type": typ, "state_key": "", "content": content}
def bot_req(name, space=False, topic="", history="shared", levels=None):
    b = {"preset": "public_chat", "visibility": "private", "name": name,
         "initial_state": [zustand("m.room.join_rules", {"join_rule": "invite"}), zustand("m.room.guest_access", {"guest_access": "forbidden"}), zustand("m.room.history_visibility", {"history_visibility": history})],
         "creation_content": dict({"m.federate": False}, **({"type": "m.space"} if space else {})),
         "power_level_content_override": dict({"invite": 50}, **(levels or {}))}
    if topic: b["topic"] = topic
    return b
with open(L, "w") as f: f.write("{kaputt")   # das Bot-Recht hängt nicht an der Erlaubt-Liste
bcfg = {"liste": L, "immer": ["@gnsystem:gn.example"], "widgets": W, "bots": [T_]}
g.GnRaumrechte(g.GnRaumrechte.parse_config(bcfg), api)
def bdarf(c, u=T_):
    try: return asyncio.run(api.kw["user_may_create_room"](u, c)) == "NOT_SPAM"
    except SynapseError as e:
        assert e.code == 403 and e.errcode == "M_FORBIDDEN"; return False
echt = [bot_req("Ticket #1", history="invited"), bot_req("Vorlage", space=True), bot_req("allgemein", topic="Thema"), bot_req("news", levels={"events_default": 50}), bot_req("Frei")]
out.append(all(bdarf(x) for x in echt) and not any(bdarf(x, B) for x in echt))                        # 25 echte Anfragen des Bots; andere Konten ohne Recht nie
def anders(**kw): return dict(bot_req("x"), **kw)
def mit(*st): return anders(initial_state=bot_req("x")["initial_state"][1:] + list(st))
jr = zustand("m.room.join_rules", {"join_rule": "invite"})
schlecht = [{}, None, anders(preset="private_chat"), anders(preset="trusted_private_chat"), anders(visibility="public"), anders(room_alias_name="x"), anders(invite=[A]), anders(invite_3pid=[{}]),
    anders(is_direct=True), anders(room_version="11"), anders(initial_state=[]), mit(), mit(zustand("m.room.join_rules", {"join_rule": "public"})), mit(jr, zustand("m.room.join_rules", {"join_rule": "public"})),
    mit(zustand("m.room.join_rules", {"join_rule": "knock"})), mit(dict(jr, state_key="x")), mit(jr, zustand("m.room.power_levels", {})), mit(jr, zustand("m.room.canonical_alias", {"alias": "#x:gn.example"})),
    mit(jr, zustand("im.vector.modular.widgets", {"url": W})), anders(initial_state=[jr, zustand("m.room.history_visibility", {"history_visibility": "world_readable"})]),
    anders(initial_state=[jr, zustand("m.room.guest_access", {"guest_access": "can_join"})]), anders(creation_content={}), anders(creation_content={"m.federate": True}),
    anders(creation_content={"m.federate": False, "additional_creators": [A]}), anders(creation_content={"m.federate": False, "type": "x"}), anders(power_level_content_override={"invite": 0}),
    anders(power_level_content_override={"invite": 50, "users": {A: 100}}), {"is_direct": True, "invite": [A], "preset": "trusted_private_chat"},
    {"creation_content": {"m.federate": False}, "initial_state": bot_req("x")["initial_state"]}]                # zuletzt: Raum-Upgrade (ohne preset)
out.append([i for i, x in enumerate(schlecht) if bdarf(x)] == [])                                      # 26 alles andere abgelehnt
def bok(name, *a):
    try: return asyncio.run(api.kw[name](*a)) == "NOT_SPAM"
    except SynapseError as e:
        assert e.code == 403 and e.errcode == "M_FORBIDDEN"; return False
def bev(typ, sender, content, rid, sk=""):
    return asyncio.run(api.kw["check_event_for_spam"](Ev(typ, sender, content, rid, sk))) == "NOT_SPAM"
schreib([A])
raum("!bot:gn.example", T_, {T_: "join", A: "join", B: "join"}, {"m.federate": False})
raum("!fremd:gn.example", A, {A: "join", T_: "join"})                                                  # Raum einer berechtigten Person, Bot als Mitglied
raum("!bdm:gn.example", B, {B: "join", T_: "join"})                                                    # DM mit dem Bot
out.append(bok("user_may_invite", T_, C, "!bot:gn.example") and bev("m.space.child", T_, {"via": ["gn.example"]}, "!bot:gn.example", "!y:gn.example")
           and bev("m.space.parent", T_, {"via": ["gn.example"], "canonical": True}, "!bot:gn.example", "!y:gn.example") and bev("m.room.create", T_, {"type": "m.space"}, "!neu:gn.example")
           and all(bev(t, T_, c, "!bot:gn.example") for t, c in (("m.room.power_levels", {"users": {}}), ("m.room.name", {"name": "n"}), ("m.room.topic", {"topic": "t"}), ("m.room.join_rules", {"join_rule": "invite"}))))   # 27 der Bot-Raum ist kein kleiner Raum
OEFFNEN = (("m.room.join_rules", {"join_rule": "public"}), ("m.room.join_rules", {"join_rule": "restricted", "allow": []}), ("m.room.join_rules", {}), ("m.room.history_visibility", {"history_visibility": "world_readable"}),
           ("m.room.history_visibility", {}), ("m.room.guest_access", {"guest_access": "can_join"}), ("m.room.canonical_alias", {"alias": "#x:gn.example"}), ("m.room.aliases", {"aliases": ["#x:gn.example"]}))
out.append(not any(bev(t, u, c, r) for t, c in OEFFNEN for u, r in ((T_, "!bot:gn.example"), (T_, "!fremd:gn.example"), (A, "!bot:gn.example"), (B, "!bot:gn.example"))))   # 28 nichts öffnen: Bot nirgends, Menschen nicht im Bot-Raum
out.append(all(bev(t, A, c, "!fremd:gn.example") for t, c in OEFFNEN) and all(bev(t, u, c, "!bot:gn.example") for t, c in OEFFNEN for u in (G, R))
           and bok("user_may_publish_room", A, "!fremd:gn.example") and bok("user_may_publish_room", R, "!bot:gn.example"))   # 29 andere Konten/Räume wie bisher, gnsystem/Admins unberührt
out.append(not bev("im.vector.modular.widgets", T_, {"url": W}, "!bot:gn.example", "w") and bev("im.vector.modular.widgets", T_, {}, "!bot:gn.example", "w")
           and bev("im.vector.modular.widgets", A, {"url": W}, "!bot:gn.example", "w") and not bok("user_may_publish_room", T_, "!bot:gn.example") and not bok("user_may_publish_room", A, "!bot:gn.example")
           and not bok("user_may_create_room_alias", T_, "#x:gn.example") and bok("user_may_create_room_alias", A, "#x:gn.example") and not bok("user_may_send_3pid_invite", T_, "email", "c@x.example", "!bot:gn.example"))   # 30 Widgets/Verzeichnis/Alias/3pid
out.append(not bok("user_may_invite", T_, C, "!bdm:gn.example") and bok("user_may_invite", T_, C, "!fremd:gn.example"))   # 31 fremde DM bleibt DM
raum("!fed:gn.example", T_, {T_: "join", A: "join"}); raum("!mit:gn.example", T_, {T_: "join", A: "join"}, {"m.federate": False, "additional_creators": (B,)})
out.append(not bok("user_may_invite", A, C, "!fed:gn.example") and not bok("user_may_invite", A, C, "!mit:gn.example"))   # 32 nur echte Bot-Räume (nicht föderiert, keine Mit-Ersteller)
api.kaputt = True
out.append(not bev("m.room.history_visibility", A, {"history_visibility": "world_readable"}, "!fremd:gn.example") and not bok("user_may_invite", T_, C, "!bot:gn.example")
           and bev("m.room.message", T_, {}, "!bot:gn.example", None))                                  # 33 Raumzustand unlesbar → nein
api.kaputt = False
g.GnRaumrechte(g.GnRaumrechte.parse_config({"liste": L, "bots_frueher": [T_]}), api)
out.append(not any(bdarf(x) for x in echt) and not bok("user_may_invite", T_, C, "!bot:gn.example") and bok("user_may_invite", A, C, "!bot:gn.example")
           and not bev("m.room.join_rules", A, {"join_rule": "public"}, "!bot:gn.example") and not bev("m.room.join_rules", T_, {"join_rule": "public"}, "!bot:gn.example")
           and bev("m.room.join_rules", T_, {"join_rule": "public"}, "!fremd:gn.example"))             # 34 nach „aus“: kein Anlegen/Einladen, alte Räume bleiben nutzbar und zu
g.GnRaumrechte(g.GnRaumrechte.parse_config({"liste": L}), api)
out.append(not any(bdarf(x) for x in echt) and bev("m.room.history_visibility", B, {"history_visibility": "world_readable"}, "!bdm:gn.example")
           and not bok("user_may_invite", A, C, "!bot:gn.example"))                                     # 35 ohne Gruppe „bots“: Verhalten wie vorher
bad = 0
for c in ({"liste": L, "bots": "x"}, {"liste": L, "bots": ["kaputt"]}, {"liste": L, "bots_frueher": [5]}):
    try: g.GnRaumrechte.parse_config(c)
    except ConfigError: bad += 1
out.append(bad == 3)                                                                                 # 36 Gruppe geprüft
print(json.dumps(out))
PY
is "$(command python3 -I "$T/raumtest.py" "$T/pyfake" "$T/raum-test.json" 2>&1)" "[$(printf 'true, %.0s' {1..36})true]" "Synapse-Modul: Gruppe bots (genau die Anfragen des Bots, nichts Offenes, Bot-Räume, nach „aus“), Liste, immer/Brücken, Direktnachrichten, keine getarnten Räume, fail closed (alt/kaputt/fehlt), Konfiguration geprüft, DM bleibt DM (Einladung/Öffnen/Alias/Space/Verzeichnis), Berechtigte/gnsystem/Admins unberührt"
command python3 -I -m py_compile "$MX_RAUM_SRC" && rm -rf "$(dirname "$MX_RAUM_SRC")/__pycache__"; t $(( $? == 0 )) "gn_raumrechte.py kompiliert"

# ---- 🤖 „ghostnode bot raeume an|aus|status“: Recht des Bot-Kontos im Synapse-Modul (Attrappe: whoami + Kontoabfrage)
grep -q 'bot raeume an|aus|status' <<<"$HELP" && ! grep -qE 'sudo [^ ]* bot raeume' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt „bot raeume“ (ohne sudo)"
grep -q 'compgen -W "heimserver raeume"' "$RSRC" && grep -q 'compgen -W "status an aus" -- "$cur"' "$RSRC" && grep -qE '"\$CMD" = bot \] && \[ "\$\{ARGS\[0\]:-\}" = raeume \] && continue' "$RSRC" \
    && grep -q 'cmd_bot_raeume; \[ "${FAILS:-0}" -eq 0 \] || exit 1' "$RSRC" && grep -q 'heimserver:status|raeume:status) return 0' "$HERE/../../server/lib/30-sperre.sh"
t $(( $? == 0 )) "Befehl eingebunden, Vervollständigung, Status ohne Sperre"
cp "$T/syn.json" "$T/syn.vor-bot"; cp "$MX_CONF" "$T/conf.vor-bot"
BTOK=syt_botGeheim_1234567890
synset() { command python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); exec(sys.argv[2]); json.dump(d, open(p,"w"))' "$T/syn.json" "$1"; }
synset "d['users']['@ghostbot:gn.example']={'sub':'','admin':False,'locked':False}; d['users']['@bot2:gn.example']={'sub':'','admin':False,'locked':False}; d['tokens']['$BTOK']='@ghostbot:gn.example'"
GN_BOT_MATRIX_HS=https://matrix.gn.example; GN_BOT_MATRIX_TOKEN=$BTOK; GN_BOT_MATRIX_ROOMS=""; RUN_MODE=systemd; : > "$CONF_DIR/bot.env"
HSY=$MX_DATA/synapse/homeserver.yaml
( mx_load; mx_files ) >/dev/null 2>&1
braum() { : > "$OUT"; : > "$LOG"; ( ARGS=(raeume "$@"); cmd_bot_raeume ) >> "$OUT" 2>&1; }
neu() { grep -c 'restart synapse' "$LOG"; }
cp "$HSY" "$T/hs.ohne"
braum status; grep -q 'Aus: GhostBot darf keine Räume' "$OUT" && [ "$(neu)" = 0 ]; t $(( $? == 0 )) "Status vorher: aus, verständlich, nichts neu gestartet"
nein() {   # nein GRUND-MUSTER TEXT – „an“ lehnt ab, homeserver.yaml bleibt, kein Neustart
    braum an; local rc=$?; [ "$rc" != 0 ] && grep -q "$1" "$OUT" && cmp -s "$HSY" "$T/hs.ohne" && [ "$(neu)" = 0 ]; t $(( $? == 0 )) "$2 (rc $rc: $(head -c 200 "$OUT"))"; }
ACTIVE=0; nein 'GhostChat läuft nicht' "an ohne laufendes GhostChat → nein"; ACTIVE=1
GN_BOT_MATRIX_TOKEN=""; nein 'nicht hinterlegt' "an ohne Token des Bots → nein"
GN_BOT_MATRIX_TOKEN=syt_falsch_1234567890; nein 'nimmt das Zugangs-Token' "an mit ungültigem Token → nein"; GN_BOT_MATRIX_TOKEN=$BTOK
GN_BOT_MATRIX_HS=https://matrix.fremd.example; nein 'nicht mit dem eigenen GhostChat' "an mit fremdem Homeserver → nein"; GN_BOT_MATRIX_HS=https://matrix.gn.example
rm "$CONF_DIR/bot.env"; nein 'noch nicht eingerichtet' "an ohne eingerichteten Bot → nein"; : > "$CONF_DIR/bot.env"
synset "d['tokens']['$BTOK']='@ghostbot:fremd.example'; d['users']['@ghostbot:fremd.example']={'sub':'','admin':False,'locked':False}"; nein 'kein Konto dieses GhostChat' "an mit fremdem Konto → nein"
synset "del d['users']['@ghostbot:fremd.example']; d['tokens']['$BTOK']='@frank:gn.example'"; nein 'Server-Admin' "an mit Server-Admin-Konto → nein (Synapse prüfte dann nichts)"
synset "d['tokens']['$BTOK']='@gnsystem:gn.example'"; nein 'System-Konto' "an mit dem System-Konto → nein"
synset "d['tokens']['$BTOK']='@ghostbot:gn.example'"
: > "$ARGV"
braum an --yes; RC=$?
is "$RC" 0 "an ok ($(head -c 300 "$OUT"))"
has "$HSY" '^      bots: \["@ghostbot:gn\.example"\]$' && ! has "$HSY" 'bots_frueher' && has "$HSY" '^      immer: \["@gnsystem:gn\.example"\]$' && [ "$(neu)" = 1 ]
t $(( $? == 0 )) "an: Gruppe bots in homeserver.yaml (nicht in „immer“), Synapse einmal neu"
grep -q "^MX_BOTR='@ghostbot:gn.example'$" "$MX_CONF"; t $(( $? == 0 )) "Einstellung gespeichert (matrix.conf)"
! grep -qF "$BTOK" "$ARGV" "$OUT" "$LOG" "$MX_LOG" "$MX_CONF" "$HSY"; t $(( $? == 0 )) "Token des Bots nie in argv, Ausgabe, Protokoll oder Einstellung"
braum an; [ "$(neu)" = 0 ]; t $(( $? == 0 )) "zweites „an“ → kein Neustart"
braum status; grep -q 'An: @ghostbot:gn.example darf private Räume' "$OUT" && grep -q 'Nur per Einladung' "$OUT" && ! grep -q WARN "$OUT"; t $(( $? == 0 )) "Status: an, erklärt die Grenzen"
( MX_E2E=alle; GN_BOT_MATRIX_ROOMS='!a:gn.example'; : > "$OUT"; mx_botr_hinweise ); [ "$(grep -c '^WARN' "$OUT")" = 2 ]; t $(( $? == 0 )) "Hinweise: alles verschlüsselt bzw. Raumliste des Bots"
# ghostnode update pflegt
: > "$OUT"; : > "$LOG"; ( mx_install pflege ) >/dev/null 2>&1
has "$HSY" '^      bots: \["@ghostbot:gn\.example"\]$' && grep -q 'Bot-Räume: @ghostbot:gn.example darf' "$OUT"; t $(( $? == 0 )) "„ghostnode update“ pflegt das Recht"
GN_BOT_MATRIX_TOKEN=syt_falsch_1234567890; : > "$OUT"; ( mx_load; mx_botr_pflege ) >/dev/null 2>&1
has "$HSY" '^      bots: ' && grep -q 'nicht prüfbar' "$OUT"; t $(( $? == 0 )) "Pflege: Konto gerade nicht prüfbar → Recht bleibt, Warnung"
GN_BOT_MATRIX_TOKEN=$BTOK; ATOK=$(mx_env_get MX_ADMIN_TOKEN); mx_env_set MX_ADMIN_TOKEN=syt_kaputt_1234567890; : > "$OUT"; ( mx_load; mx_botr_pflege ) >/dev/null 2>&1
has "$HSY" '^      bots: ' && grep -q 'nicht prüfbar' "$OUT"; t $(( $? == 0 )) "Pflege: Kontoabfrage scheitert (System-Zugang) → Recht bleibt, Warnung"
mx_env_set MX_ADMIN_TOKEN="$ATOK"; synset "d['tokens']['$BTOK']='@bot2:gn.example'"; : > "$OUT"; ( mx_load; mx_botr_pflege ) >/dev/null 2>&1
! has "$HSY" '^      bots: ' && has "$HSY" '^      bots_frueher: \["@ghostbot:gn\.example"\]$' && grep -q 'zurückgenommen' "$OUT" && ! has "$HSY" 'bot2'
t $(( $? == 0 )) "Pflege: Token gehört einem anderen Konto → Recht weg, nichts automatisch neu vergeben"
synset "d['tokens']['$BTOK']='@ghostbot:gn.example'"
braum an; has "$HSY" '^      bots: \["@ghostbot:gn\.example"\]$' && ! has "$HSY" 'bots_frueher'; t $(( $? == 0 )) "wieder an → nicht mehr unter „früher“"
# aus: ein laufendes Synapse verliert das Recht immer sofort
mkdir -p "$MX_HOME/.raeume.AbCdEf"
( mx_load; MX_BOTR_ALT=$MX_BOTR; MX_BOTR=""; mx_files ) >/dev/null 2>&1   # früheres „aus“ mitten drin abgebrochen: Datei schon neu, Synapse noch alt
braum aus; [ "$(neu)" = 1 ] && grep -q "^MX_BOTR=''$" "$MX_CONF" && [ ! -e "$MX_HOME/.raeume.AbCdEf" ]; t $(( $? == 0 )) "aus nach Abbruch: Synapse trotzdem neu gestartet, Reste weg"
braum an; ACTIVE=0; braum aus; [ "$(neu)" = 1 ]; t $(( $? == 0 )) "aus bei inaktiver Unit, Synapse antwortet noch → neu gestartet"; ACTIVE=1
braum an
braum aus; RC=$?
[ "$RC" = 0 ] && ! has "$HSY" '^      bots: ' && has "$HSY" '^      bots_frueher: \["@ghostbot:gn\.example"\]$' && [ "$(neu)" = 1 ] && grep -q 'Vorhandene Räume bleiben' "$OUT"
t $(( $? == 0 )) "aus: nur das Recht weg (Räume bleiben Bot-Räume), Neustart"
braum aus; [ "$(neu)" = 0 ] && grep -q 'Ist schon aus' "$OUT"; t $(( $? == 0 )) "zweites „aus“ → nichts zu tun"
# Rücknahme, wenn Synapse nicht hochkommt
cp "$HSY" "$T/hs.vorher"; : > "$T/kaputt"
( docker() { echo "docker $*" >> "$LOG"; if [[ " $* " == *" restart synapse "* ]] && [ -f "$T/kaputt" ]; then rm "$T/kaputt"; return 1; fi; return 0; }; : > "$OUT"; : > "$LOG"; ARGS=(raeume an); cmd_bot_raeume ) >/dev/null 2>&1; RC=$?
[ "$RC" != 0 ] && cmp -s "$HSY" "$T/hs.vorher" && [ "$(neu)" = 2 ] && grep -q 'zurückgenommen' "$OUT" && grep -q "^MX_BOTR=''$" "$MX_CONF" && [ -z "$(find "$MX_HOME" -name '.raeume.*')" ]
t $(( $? == 0 )) "Synapse kommt nicht hoch → homeserver.yaml + Einstellung wie vorher, zweiter Neustart"
for x in "status zuviel" "vielleicht"; do ( ARGS=(raeume $x); cmd_bot_raeume ) >/dev/null 2>&1; t $(( $? != 0 )) "Aufruf „$x“ → abgelehnt"; done
( MX_CONF=$T/keine.conf; : > "$OUT"; ARGS=(raeume an); cmd_bot_raeume ) >/dev/null 2>&1; [ $? != 0 ] && grep -q 'nicht eingerichtet' "$OUT"; t $(( $? == 0 )) "ohne GhostChat → nein"
cp "$T/conf.vor-bot" "$MX_CONF"; cp "$T/syn.vor-bot" "$T/syn.json"; unset GN_BOT_MATRIX_HS GN_BOT_MATRIX_TOKEN GN_BOT_MATRIX_ROOMS; rm -f "$CONF_DIR/bot.env"; ( mx_load; mx_files ) >/dev/null 2>&1; : > "$LOG"

# ---- Not-Aus-Wache
PANIK=true; : > "$OUT"; mx_wache auto
has "$MX_NGINX_DIR/sites-available/ghostnode-matrix.conf" 'GN-MATRIX-NOTAUS' && [ -f "$MX_HOME/panik-down" ]; t $(( $? == 0 )) "Not-Aus an → nginx 503 innerhalb einer Minute"
mx_wache auto; [ "$(grep -c 'GhostChat gesperrt' "$OUT")" = 1 ]; t $(( $? == 0 )) "Wache ist idempotent (keine doppelte Meldung)"
command python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["panik"] is True' "$MX_STATE"; t $(( $? == 0 )) "Stand zeigt den Not-Aus"
PANIK=kaputt; mx_wache auto; [ -f "$MX_HOME/panik-down" ]; t $(( $? == 0 )) "Not-Aus-Stand unlesbar → bleibt, wie es ist"
PANIK=false; mx_wache auto; ! has "$MX_NGINX_DIR/sites-available/ghostnode-matrix.conf" 'GN-MATRIX-NOTAUS' && [ ! -f "$MX_HOME/panik-down" ]; t $(( $? == 0 )) "Not-Aus aus → wieder erreichbar"
NGINX_FAIL=1; PANIK=true; mx_wache auto; [ -f "$MX_HOME/panik-down" ] && grep -q 'nicht übernommen' "$OUT"; t $(( $? == 0 )) "nginx-Fehler bei Not-Aus → Warnung, nächster Versuch"; NGINX_FAIL=0; PANIK=false; mx_wache auto

# ---- 🔞 GhostStrip Chat: Räume, Mitglieder nur durch gnsystem, Not-Aus, Ausschluss für Brücken (Attrappe: Synapse-Client- + Admin-API)
grep -q 'OnUnitActiveSec=1min' "$MX_UNIT_DIR/ghostnode-matrix-strip.timer" && grep -q 'ExecStart=/usr/local/bin/ghostnode matrix strip auto' "$MX_UNIT_DIR/ghostnode-matrix-strip.service"
t $(( $? == 0 )) "🔞 Timer: Abgleich der Räume jede Minute (ghostnode matrix strip auto)"
grep -q 'strip|18) mx_strip_cmd' "$MOD" && grep -q 'strip \[status|sync|einrichten|raum NAME\]' <<<"$HELP"; t $(( $? == 0 )) "🔞 Befehl „ghostnode matrix strip“ + Hilfe"
splan() {   # splan LOCK PANIK SERIAL MEMBERS MODS FRESH SPACE ROOMS
    STRIP_PLAN="{\"v\":1,\"ok\":true,\"lock\":$1,\"panik\":$2,\"serial\":$3,\"name\":\"🔞 GhostStrip Chat\",\"members\":$4,\"mods\":$5,\"fresh\":$6,\"space\":$7,\"space_id\":\"\",\"rooms\":$8}"; }
strip() { ( ARGS=(strip "$@"); mx_strip_cmd ); }
mem() { synj "d['mx']['$1']['state'].get('m.room.member\\x00$2',{}).get('content',{}).get('membership')"; }
setmem() { command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d["mx"][sys.argv[2]]["state"]["m.room.member\x00"+sys.argv[3]]={"content":{"membership":sys.argv[4]},"sender":sys.argv[5]}; json.dump(d,open(f,"w"))' "$T/syn.json" "$@"; }
setst() { command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d["mx"][sys.argv[2]]["state"][sys.argv[3]+"\x00"]={"content":json.loads(sys.argv[4]),"sender":"@eve:gn.example"}; json.dump(d,open(f,"w"))' "$T/syn.json" "$@"; }
ROOMS1='[{"key":"w00000001","name":"Plaudern","id":""}]'
: > "$OUT"; strip sync >/dev/null
[ "$(synj 'len(d.get("mx",{}))')" = 0 ] && grep -q '"rooms":0' "$MX_STRIP_STATE"; t $(( $? == 0 )) "🔞 ohne Wunsch: kein Space, keine Räume (nur Stand)"
splan false false 0 '["11","14"]' '["14"]' '[]' true "$ROOMS1"; : > "$OUT"
strip sync >/dev/null; is "$?" 0 "🔞 Abgleich mit Raum-Wunsch läuft durch"
SP='!r1:gn.example'; RM='!r2:gn.example'
command python3 -I - "$T/syn.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1])); cr = [b for p, b in d["calls"] if p == "/_matrix/client/v3/createRoom"]
assert len(cr) == 2, cr
sp, rm = cr
for b in cr:
    assert b["creation_content"]["m.federate"] is False and b["room_version"] == "12" and b["visibility"] == "private" and b["preset"] == "private_chat"
    st = {(e["type"], e.get("state_key", "")): e["content"] for e in b["initial_state"]}
    assert st[("m.room.join_rules", "")] == {"join_rule": "invite"} and st[("m.room.history_visibility", "")] == {"history_visibility": "joined"}
    assert st[("m.room.guest_access", "")] == {"guest_access": "forbidden"} and st[("dev.ghostnode-labs.adult", "")]["adult"] is True
    pl = b["power_level_content_override"]
    assert pl["invite"] == 100 and pl["users"] == {} and pl["state_default"] == 100 and pl["kick"] == 50
assert sp["creation_content"]["type"] == "m.space" and "type" not in rm["creation_content"]
st = {(e["type"], e.get("state_key", "")): e["content"] for e in rm["initial_state"]}
assert st[("m.room.encryption", "")]["algorithm"] == "m.megolm.v1.aes-sha2" and st[("m.space.parent", "!r1:gn.example")]["canonical"] is True
assert d["ratelimit"] == "@gnsystem:gn.example"
PY
t $(( $? == 0 )) "🔞 Space + Raum: nur Einladung, Verlauf ab Beitritt, keine Gäste, E2E, ohne Föderation, Raumversion 12, nur gnsystem lädt ein, Markierung für Brücken"
is "$(mem "$SP" @alice:gn.example)/$(mem "$RM" @alice:gn.example)/$(mem "$RM" @carol:gn.example)/$(mem "$RM" @bob:gn.example)" "invite/invite/invite/None" "🔞 eingeladen: genau die erlaubten Konten (Space + Raum)"
is "$(synj "d['mx']['$RM']['state']['m.room.power_levels\\x00']['content']['users']")" "{'@carol:gn.example': 50}" "🔞 Moderation (50) nur für Konten mit Recht + Tor"
synj "d['mx']['$SP']['state']['m.space.child\\x00$RM']['content']['via']" | grep -q gn.example; t $(( $? == 0 )) "🔞 Raum hängt im Space"
[ "$(stat -c %a "$MX_HOME/strip.json")" = 600 ] && grep -q "$RM" "$MX_EXCLUDE" && grep -q "$SP" "$MX_EXCLUDE"; t $(( $? == 0 )) "🔞 Stand 0600; Ausschluss-Liste für Brücken enthält Space + Raum"
mx_bridge_ok "$RM"; t $(( $? != 0 )) "🔞 mx_bridge_ok: 🔞-Raum → gesperrt"
mx_bridge_ok '!anders:gn.example'; t $(( $? == 0 )) "mx_bridge_ok: anderer Raum → erlaubt"
( MX_EXCLUDE=$T/fehlt.json; mx_bridge_ok '!anders:gn.example' ); t $(( $? != 0 )) "🔞 mx_bridge_ok: Liste fehlt → alles gesperrt (fail closed)"
command python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1])); assert r["v"]==1 and r["space"]["id"]=="!r1:gn.example" and r["rooms"][0]["key"]=="w00000001" and r["rooms"][0]["ok"] is True and r["invited"]==4 and r["notaus"] is False' "$T/melden"
t $(( $? == 0 )) "🔞 Bericht an die Webseite (Raum-IDs, Zahlen)"
command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d["mx"][sys.argv[2]]["state"]["im.vector.modular.widgets\x00w1"]={"content":{"type":"m.custom","url":"https://scalar.vector.im/x"},"sender":"@eve:gn.example"}; json.dump(d,open(f,"w"))' "$T/syn.json" "$RM"
strip sync >/dev/null; is "$(synj "d['mx']['$RM']['state']['im.vector.modular.widgets\\x00w1']['content']")" "{}" "🔞 Widgets (Integrations-Manager) in 🔞-Räumen werden entfernt"
! grep -q 'syt_geheimerToken' "$ARGV" "$T/melden" "$MX_STRIP_STATE" "$MX_EXCLUDE"; t $(( $? == 0 )) "🔞 Token nie in argv, Bericht, Stand oder Ausschluss-Liste"
# andere Wege hinein → hinaus; Einladung ohne Recht → zurückgenommen
setmem "$RM" @alice:gn.example join @alice:gn.example; setmem "$RM" @carol:gn.example join @carol:gn.example
setmem "$RM" @bob:gn.example join @bob:gn.example; setmem "$SP" @frank:gn.example invite @carol:gn.example
strip sync >/dev/null
is "$(mem "$RM" @bob:gn.example)/$(mem "$SP" @frank:gn.example)/$(mem "$RM" @alice:gn.example)" "leave/leave/join" "🔞 wer auf anderem Weg hineinkam → hinaus; erlaubte bleiben"
# Recht weg → Moderation weg; Zustimmung widerrufen → hinaus
splan false false 0 '["11","14"]' '[]' '[]' true "$ROOMS1"; strip sync >/dev/null
is "$(synj "d['mx']['$RM']['state']['m.room.power_levels\\x00']['content']['users']")" "{}" "🔞 Moderation entzogen, sobald Recht/Tor fehlt"
splan false false 0 '["14"]' '[]' '[]' true "$ROOMS1"; strip sync >/dev/null
is "$(mem "$RM" @alice:gn.example)/$(mem "$SP" @alice:gn.example)" "leave/leave" "🔞 Zustimmung widerrufen bzw. Tor zu → aus Space und Raum entfernt"
# selbst verlassen → nicht erneut einladen, außer frisch zugestimmt
splan false false 0 '["11","14"]' '[]' '[]' true "$ROOMS1"; setmem "$RM" @alice:gn.example leave @alice:gn.example; setmem "$SP" @alice:gn.example leave @alice:gn.example
strip sync >/dev/null; is "$(mem "$RM" @alice:gn.example)" "leave" "🔞 selbst verlassen → keine neue Einladung"
splan false false 0 '["11","14"]' '[]' '["11"]' true "$ROOMS1"; strip sync >/dev/null; is "$(mem "$RM" @alice:gn.example)" "invite" "🔞 „Einladungen erneut senden“ → wieder eingeladen"
# Einstellungen verändert → zurückgesetzt
setst "$RM" m.room.join_rules '{"join_rule":"public"}'; setst "$RM" m.room.history_visibility '{"history_visibility":"shared"}'; setst "$RM" m.room.guest_access '{"guest_access":"can_join"}'
command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d["mx"]["!r2:gn.example"]["public"]=True; json.dump(d,open(f,"w"))' "$T/syn.json"
strip sync >/dev/null
is "$(synj "d['mx']['$RM']['state']['m.room.join_rules\\x00']['content']['join_rule'], d['mx']['$RM']['state']['m.room.history_visibility\\x00']['content']['history_visibility'], d['mx']['$RM']['state']['m.room.guest_access\\x00']['content']['guest_access'], d['mx']['$RM']['public']")" \
    "('invite', 'joined', 'forbidden', False)" "🔞 veränderte Einstellungen (Beitritt, Verlauf, Gäste, Raumverzeichnis) → zurückgesetzt"
# Not-Aus der Webseite → alle hinaus, blockiert; Freigabe erst mit neuer Nummer der Besitzerin
setmem "$RM" @carol:gn.example join @carol:gn.example
splan true true 0 '[]' '[]' '[]' true "$ROOMS1"; : > "$OUT"; strip auto
is "$(mem "$RM" @carol:gn.example)/$(mem "$RM" @alice:gn.example)/$(synj "d['mx']['$RM']['blocked'], d['mx']['$SP']['blocked']")" "leave/leave/(True, True)" "🔞 Not-Aus → alle hinaus, Space + Räume blockiert"
[ -f "$MX_HOME/strip-lock" ] && [ "$(mem "$RM" @gnsystem:gn.example)" = join ]; t $(( $? == 0 )) "🔞 Sperr-Marke gesetzt; System-Konto bleibt"
splan false false 0 '["11","14"]' '[]' '[]' true "$ROOMS1"; strip auto
[ "$(synj "d['mx']['$RM']['blocked']")" = True ] && [ "$(mem "$RM" @carol:gn.example)" = leave ] && grep -q '"notaus": true' "$T/melden"; t $(( $? == 0 )) "🔞 Not-Aus vorbei, aber ohne Freigabe der Besitzerin → bleibt gesperrt (Webseite wird gesperrt)"
splan false false 1 '["11","14"]' '[]' '[]' true "$ROOMS1"; strip auto
[ "$(synj "d['mx']['$RM']['blocked']")" = False ] && [ ! -f "$MX_HOME/strip-lock" ] && [ "$(mem "$RM" @carol:gn.example)" = invite ]; t $(( $? == 0 )) "🔞 Freigabe der Besitzerin (neue Nummer) → frei, wieder eingeladen"
# Not-Aus des Darkrooms (Marke der Darkroom-Wache)
touch "$MX_DR_PANIK"; strip auto
[ "$(synj "d['mx']['$RM']['blocked']")" = True ] && [ "$(mem "$RM" @carol:gn.example)" = leave ] && grep -q '"notaus": true' "$T/melden"; t $(( $? == 0 )) "🔞 Not-Aus des Darkrooms → alle hinaus, Webseite wird gesperrt"
rm -f "$MX_DR_PANIK"; splan false false 2 '["11","14"]' '[]' '[]' true "$ROOMS1"; strip auto
# Webseite nicht lesbar → erst nichts, nach MX_STRIP_FAIL_MAX alle hinaus (ohne Sperre)
setmem "$RM" @carol:gn.example join @carol:gn.example
STRIP_PLAN=kaputt; MX_STRIP_FAIL_MAX=2; ( ARGS=(strip sync); mx_strip_cmd ) >/dev/null 2>&1; RC=$?
[ "$RC" != 0 ] && [ "$(mem "$RM" @carol:gn.example)" = join ]; t $(( $? == 0 )) "🔞 Plan einmal nicht lesbar → nichts geändert"
strip auto; [ "$(mem "$RM" @carol:gn.example)" = leave ] && [ ! -f "$MX_HOME/strip-lock" ]; t $(( $? == 0 )) "🔞 Plan wiederholt nicht lesbar → alle hinaus (fail closed, ohne Sperre)"
MX_STRIP_FAIL_MAX=5; STRIP_PLAN='{"v":1,"ok":true,"lock":false,"panik":false,"serial":2,"name":"x","members":["1;rm"],"mods":[],"fresh":[],"space":true,"space_id":"","rooms":[]}'
( ARGS=(strip sync); mx_strip_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "🔞 ungültiger Plan (Kennung) → abgelehnt"
STRIP_PLAN='{"v":1,"ok":true,"lock":true,"panik":false,"serial":2,"name":"x","members":["11"],"mods":[],"fresh":[],"space":true,"space_id":"","rooms":[]}'
( ARGS=(strip sync); mx_strip_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "🔞 Plan „gesperrt“ mit Mitgliedern → abgelehnt"
splan false false 2 '["11","14"]' '[]' '["14"]' true "$ROOMS1"; strip auto; is "$(mem "$RM" @carol:gn.example)" "invite" "🔞 Plan wieder lesbar → wieder eingeladen"
# fremder/unsicherer Raum im Stand → alle hinaus, blockiert, gemeldet
command python3 -I - "$T/syn.json" "$MX_HOME/strip.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
d["mx"]["!fremd:gn.example"] = {"blocked": False, "public": False, "state": {
    "m.room.create\x00": {"content": {"m.federate": True, "room_version": "12"}, "sender": "@eve:gn.example"},
    "m.room.member\x00@gnsystem:gn.example": {"content": {"membership": "join"}, "sender": "@gnsystem:gn.example"},
    "m.room.member\x00@alice:gn.example": {"content": {"membership": "join"}, "sender": "@alice:gn.example"}}}
json.dump(d, open(sys.argv[1], "w"))
s = json.load(open(sys.argv[2])); s["rooms"].append({"key": "r0000beef", "id": "!fremd:gn.example", "name": "Fremd"}); json.dump(s, open(sys.argv[2], "w"))
PY
strip auto
[ "$(mem '!fremd:gn.example' @alice:gn.example)" = leave ] && [ "$(synj "d['mx']['!fremd:gn.example']['blocked']")" = True ] && grep -q '"ok": false' "$T/melden"; t $(( $? == 0 )) "🔞 Raum mit fremdem Ersteller/Föderation → alle hinaus, blockiert, als unsicher gemeldet"
# Not-Aus, Zustand eines Raums gerade nicht lesbar → trotzdem ZUERST blockiert; sobald lesbar, alle hinaus
sflag() { command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); r=d["mx"][sys.argv[2]]; r["state_fail"]=sys.argv[3]=="1"; json.dump(d,open(f,"w"))' "$T/syn.json" "$@"; }
ncreate() { synj 'sum(1 for p, b in d["calls"] if p == "/_matrix/client/v3/createRoom")'; }
setmem "$RM" @carol:gn.example join @carol:gn.example; sflag "$RM" 1
splan true true 2 '[]' '[]' '[]' true "$ROOMS1"; strip auto
[ "$(synj "d['mx']['$RM']['blocked']")" = True ] && [ "$(mem "$RM" @carol:gn.example)" = join ]; t $(( $? == 0 )) "🔞 Not-Aus, Raum-Zustand nicht lesbar → trotzdem sofort blockiert"
sflag "$RM" 0; strip auto; is "$(mem "$RM" @carol:gn.example)" "leave" "🔞 … beim nächsten Lauf (Zustand lesbar) alle hinaus"
splan false false 3 '["11","14"]' '[]' '["14"]' true "$ROOMS1"; strip auto
[ "$(synj "d['mx']['$RM']['blocked']")" = False ]; t $(( $? == 0 )) "🔞 Freigabe (neue Nummer) → wieder frei"
# Stand-Datei verloren + Not-Aus → Räume aus dem Plan der Webseite (nur eigene mit 🔞-Markierung) werden trotzdem geräumt und blockiert
NC=$(ncreate); setmem "$RM" @carol:gn.example join @carol:gn.example; rm -f "$MX_HOME/strip.json"
PIDS="[{\"key\":\"w00000001\",\"name\":\"Plaudern\",\"id\":\"$RM\"}]"
STRIP_PLAN="{\"v\":1,\"ok\":true,\"lock\":true,\"panik\":true,\"serial\":3,\"name\":\"🔞 GhostStrip Chat\",\"members\":[],\"mods\":[],\"fresh\":[],\"space\":true,\"space_id\":\"$SP\",\"rooms\":$PIDS}"; strip auto
[ "$(synj "d['mx']['$RM']['blocked'], d['mx']['$SP']['blocked']")" = "(True, True)" ] && [ "$(mem "$RM" @carol:gn.example)" = leave ] && [ "$(ncreate)" = "$NC" ]
t $(( $? == 0 )) "🔞 Stand verloren + Not-Aus → bekannte Räume trotzdem geräumt und blockiert (nichts neu angelegt)"
STRIP_PLAN="{\"v\":1,\"ok\":true,\"lock\":false,\"panik\":false,\"serial\":4,\"name\":\"🔞 GhostStrip Chat\",\"members\":[\"11\",\"14\"],\"mods\":[],\"fresh\":[\"14\"],\"space\":true,\"space_id\":\"$SP\",\"rooms\":$PIDS}"; strip auto
[ "$(synj "d['mx']['$RM']['blocked']")" = False ] && [ "$(mem "$RM" @carol:gn.example)" = invite ] && [ "$(ncreate)" = "$NC" ] && grep -q "$RM" "$MX_EXCLUDE"
t $(( $? == 0 )) "🔞 … nach der Freigabe wieder frei, Stand + Ausschluss-Liste neu aufgebaut (Räume übernommen, nicht doppelt)"
# Einladung, die nicht vom System-Konto kommt (z. B. Synapse-Admin über make_room_admin) → zurückgenommen und als „fremd“ gemeldet
setmem "$RM" @bob:gn.example invite @frank:gn.example
command python3 -I -c 'import json,sys; f=sys.argv[1]; d=json.load(open(f)); d["mx"][sys.argv[2]]["state"]["m.space.child\x00!offen:gn.example"]={"content":{"via":["gn.example"]},"sender":"@frank:gn.example"}; json.dump(d,open(f,"w"))' "$T/syn.json" "$SP"
strip auto
is "$(synj "d['mx']['$SP']['state']['m.space.child\\x00!offen:gn.example']['content']")" "{}" "🔞 fremdes Kind im 🔞-Space (Raum ohne Tor) → entfernt"
[ "$(mem "$RM" @bob:gn.example)" = leave ] && command python3 -I -c 'import json,sys; r=json.load(open(sys.argv[1])); assert r["fremd"]>=1 and any("System-Konto" in f for f in r["fehler"])' "$T/melden"
t $(( $? == 0 )) "🔞 fremde Einladung → zurückgenommen, als „fremd“ gemeldet"
# Raum-ID der Webseite, die zwar gnsystem gehört, aber keine 🔞-Markierung trägt → nie übernommen (neuer Raum stattdessen)
command python3 -I - "$T/syn.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
d["mx"]["!ohne:gn.example"] = {"blocked": False, "public": False, "state": {
    "m.room.create\x00": {"content": {"m.federate": False, "room_version": "12"}, "sender": "@gnsystem:gn.example"},
    "m.room.member\x00@gnsystem:gn.example": {"content": {"membership": "join"}, "sender": "@gnsystem:gn.example"},
    "m.room.member\x00@alice:gn.example": {"content": {"membership": "join"}, "sender": "@alice:gn.example"}}}
json.dump(d, open(sys.argv[1], "w"))
PY
NC=$(ncreate); PIDS2="[{\"key\":\"w00000001\",\"name\":\"Plaudern\",\"id\":\"$RM\"},{\"key\":\"w0000000f\",\"name\":\"Ohne\",\"id\":\"!ohne:gn.example\"}]"
STRIP_PLAN="{\"v\":1,\"ok\":true,\"lock\":false,\"panik\":false,\"serial\":4,\"name\":\"🔞 GhostStrip Chat\",\"members\":[\"11\",\"14\"],\"mods\":[],\"fresh\":[],\"space\":true,\"space_id\":\"$SP\",\"rooms\":$PIDS2}"; strip auto
[ "$(mem '!ohne:gn.example' @alice:gn.example)" = join ] && [ "$(ncreate)" = $((NC + 1)) ] && ! grep -q '!ohne:gn.example' "$MX_HOME/strip.json"
t $(( $? == 0 )) "🔞 Raum ohne 🔞-Markierung wird nie übernommen (eigener neuer Raum)"
splan false false 4 '["11","14"]' '[]' '[]' true "$ROOMS1"
# Kommandozeile: weiterer Raum
: > "$OUT"; strip raum 'Nacht <b>' >/dev/null 2>&1; t $(( $? != 0 )) "🔞 raum: Name mit < > → abgelehnt"
strip raum 'Spätschicht' >/dev/null; [ "$(synj 'sum(1 for r in d["mx"].values() if r["state"].get("m.room.name\x00",{}).get("content",{}).get("name")=="Spätschicht")')" = 1 ] && grep -q 'Spätschicht' "$T/melden"
t $(( $? == 0 )) "🔞 ghostnode matrix strip raum NAME → Raum angelegt und der Webseite gemeldet"
strip status > "$T/ststatus"; grep -q 'GhostStrip Chat' "$T/ststatus" && grep -q 'Spätschicht' "$T/ststatus"; t $(( $? == 0 )) "🔞 strip status zeigt Space und Räume"
! grep -q 'syt_geheimerToken' "$ARGV" "$MX_LOG" "$T/ststatus"; t $(( $? == 0 )) "🔞 kein Token in argv/Protokoll/Ausgabe"
splan false false 2 '[]' '[]' '[]' false '[]'

# ---- 📞 Anrufe 1:1 über den eigenen TURN-Server (coturn) – fail closed ohne TURN, Geheimnis nie in argv/Protokoll/Stand
grep -q 'anrufe|anruf|calls) mx_calls_cmd' "$MOD" && grep -q 'anrufe \[status|an|aus\]' <<<"$HELP" && grep -qE 'compgen -W "status install update sync raum standard strip anrufe bruecke erweiterungen aufbewahrung admin backup remove logs"' "$RSRC"
t $(( $? == 0 )) "📞 Befehl „ghostnode matrix anrufe“ + Hilfe + Vervollständigung"
grep -qE 'anrufe\|anruf\|calls\) \[ "\$\{ARGS\[1\]:-status\}" = status \] && return 0' "$RSRC"; t $(( $? == 0 )) "📞 „anrufe status“ liest nur (ohne globale Sperre), an/aus sperren"
mx_load; : > "$OUT"; : > "$ARGV"
rm -f "$MX_TURN_CONF"; mx_turn_ready; t $(( $? != 0 )) "📞 ohne coturn-Einstellung: TURN nicht bereit"
is "$MX_TURN_STATE" fehlt "📞 Zustand „fehlt“"
mx_files; mx_hs_yaml > "$T/hs-nocall.yaml"
has "$T/hs-nocall.yaml" '^turn_uris: \[\]$' && ! has "$T/hs-nocall.yaml" 'turn_shared_secret' && [ ! -e "$MX_DATA/synapse/turn.secret" ] && has "$MX_DATA/synapse/homeserver.yaml" '^turn_uris: \[\]$'
t $(( $? == 0 )) "📞 ohne TURN: turn_uris leer, kein Geheimnis-Pfad (fail closed)"
mx_element_json > "$T/el-nocall.json"
command python3 -I -c 'import json,sys
c=json.load(open(sys.argv[1])); s=c["setting_defaults"]
assert s["UIFeature.voip"] is False and s["UIFeature.widgets"] is (c["integrations_ui_url"] is not None) and s["webRtcAllowPeerToPeer"] is False and c["element_call"]["disable"] is True
assert c["jitsi"] == {"preferred_domain": "chat.gn.example"} and c["voip"] == {"obey_asserted_identity": False}' "$T/el-nocall.json"
t $(( $? == 0 )) "📞 Element ohne TURN: kein Anruf-Knopf, Jitsi nie meet.element.io, kein Element Call"
mx_calls_hint; grep -q 'Anrufe bleiben AUS: kein eigener TURN-Server' "$OUT" && grep -q 'fremder STUN/TURN-Dienst wird nie benutzt' "$OUT"; t $(( $? == 0 )) "📞 klarer Hinweis, wenn TURN fehlt"
# coturn eingerichtet (wie gn-turn: use-auth-secret, 0640)
TSEC=TurnGeheim$(printf 'Q%.0s' {1..38})
printf '%s\n' '# erzeugt von ghostnode-root.sh' 'listening-port=3478' 'fingerprint' 'use-auth-secret' "static-auth-secret=$TSEC" 'realm=gn.example' 'server-name=turn.gn.example' > "$MX_TURN_CONF"; chmod 640 "$MX_TURN_CONF"
mx_turn_ready; t $(( $? == 0 )) "📞 coturn-Einstellung erkannt"; is "$(mx_turn_host)" turn.gn.example "📞 TURN-Adresse aus server-name"
mx_files; is "$MX_CALLS_SEC_CHANGED/$MX_HS_CHANGED" "1/1" "📞 Geheimnis neu → Synapse muss neu starten"
[ "$(cat "$MX_DATA/synapse/turn.secret")" = "$TSEC" ] && [ "$(stat -c %a "$MX_DATA/synapse/turn.secret")" = 600 ] && [ "$(stat -c %a "$MX_DATA/synapse/homeserver.yaml")" = 600 ]
t $(( $? == 0 )) "📞 turn.secret = Geheimnis von coturn (0600), homeserver.yaml bleibt 0600"
mx_files; is "$MX_CALLS_SEC_CHANGED/$MX_HS_CHANGED" "0/0" "📞 zweiter Lauf: nichts geändert, kein Neustart"
HS=$MX_DATA/synapse/homeserver.yaml
has "$HS" '^  - "turn:turn.gn.example:3478\?transport=udp"$' && has "$HS" '^  - "turn:turn.gn.example:3478\?transport=tcp"$' && ! has "$HS" 'turns:' && has "$HS" '^turn_shared_secret_path: /data/turn.secret$' \
    && has "$HS" '^turn_user_lifetime: 1h$' && has "$HS" '^turn_allow_guests: false$' && ! grep -q "$TSEC" "$HS" && ! has "$HS" 'stun:|google|matrix.org'
t $(( $? == 0 )) "📞 homeserver.yaml: nur eigener TURN (udp/tcp), Geheimnis nur als Datei, 1 h gültig, keine Gäste, kein fremder STUN"
echo cert > "$MX_TURN_CERT"; echo 'tls-listening-port=5349' >> "$MX_TURN_CONF"; mx_files
has "$HS" '^  - "turns:turn.gn.example:5349\?transport=tcp"$'; t $(( $? == 0 )) "📞 mit Zertifikat: zusätzlich turns: 5349"
mx_element_json > "$T/el-call.json"
command python3 -I -c 'import json,sys
c=json.load(open(sys.argv[1])); s=c["setting_defaults"]; j=json.dumps(c)
assert s["UIFeature.voip"] is True and s["enableLegacyCallsVoip"] is True and s["webRtcAllowPeerToPeer"] is False and s["UIFeature.widgets"] is (c["integrations_ui_url"] == "https://gn.example/ghostext.php")
assert c["element_call"]["disable"] is True and c["jitsi"]["preferred_domain"] == "chat.gn.example" and "widget_build_url" not in c and "audio_stream_url" not in c
for bad in ("element.io", "matrix.org", "google", "stun:", "jit.si", "vector.im"): assert bad not in j, bad' "$T/el-call.json"
t $(( $? == 0 )) "📞 Element mit TURN: 1:1-Anrufe an, nur Relais (keine IP an die Gegenseite), Widgets nur mit GhostExtensions, kein Jitsi von Dritten/Element Call, kein fremder ICE-Server"
# unsichere oder falsche coturn-Einstellung → aus
cp "$MX_TURN_CONF" "$T/turn.ok"
chmod 666 "$MX_TURN_CONF"; mx_turn_ready; t $(( $? != 0 )) "📞 für andere schreibbare TURN-Einstellung → nicht benutzt"; chmod 640 "$MX_TURN_CONF"
sed -i '/^use-auth-secret$/d' "$MX_TURN_CONF"; mx_turn_ready; t $(( $? != 0 )) "📞 ohne use-auth-secret → nicht benutzt"; is "$MX_TURN_STATE" ungueltig "📞 Zustand „ungueltig“"; cp "$T/turn.ok" "$MX_TURN_CONF"
sed -i 's/^static-auth-secret=.*/static-auth-secret=kurz/' "$MX_TURN_CONF"; mx_turn_ready; t $(( $? != 0 )) "📞 zu kurzes Geheimnis → nicht benutzt"; cp "$T/turn.ok" "$MX_TURN_CONF"
mv "$MX_TURN_CONF" "$T/turn.real"; ln -s "$T/turn.real" "$MX_TURN_CONF"; mx_turn_ready; t $(( $? != 0 )) "📞 TURN-Einstellung als Verknüpfung → nicht benutzt"; rm -f "$MX_TURN_CONF"; cp "$T/turn.ok" "$MX_TURN_CONF"; chmod 640 "$MX_TURN_CONF"
# Stand für die Admin-Karte
SS_OUT="udp UNCONN 0 0 0.0.0.0:3478 0.0.0.0:*"; ss() { echo "$SS_OUT"; }
mx_state
command python3 -I -c 'import json,sys
c=json.load(open(sys.argv[1]))["calls"]
assert c == {"wanted": True, "one_to_one": True, "turn": "bereit", "turn_host": "turn.gn.example", "turn_reachable": True, "turn_tls": True, "relay_only": True, "groups": False}, c' "$MX_STATE"
t $(( $? == 0 )) "📞 Stand: Anrufe an, TURN erreichbar, Gruppen aus"
ACTIVE=0; mx_state; ACTIVE=1
command python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1]))["calls"]; assert c["turn_reachable"] is False and c["one_to_one"] is True' "$MX_STATE"; t $(( $? == 0 )) "📞 Stand: coturn aus → nicht erreichbar"
SS_OUT=""; mx_turn_reachable; t $(( $? != 0 )) "📞 coturn lauscht nicht auf 3478 → nicht erreichbar"; SS_OUT="udp UNCONN 0 0 0.0.0.0:3478 0.0.0.0:*"
# ghostnode matrix anrufe aus|an|--gruppen=an
: > "$OUT"; : > "$ARGV"
( ARGS=(anrufe an --gruppen=an); mx_calls_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "📞 --gruppen=an → abgelehnt (noch nicht verfügbar)"
grep -q 'Synapse ≥ 1.167' "$OUT"; t $(( $? == 0 )) "📞 Grund für fehlende Gruppenanrufe genannt"
( ARGS=(anrufe vielleicht); mx_calls_cmd ) >/dev/null 2>&1; t $(( $? != 0 )) "📞 unbekannte Angabe → abgelehnt"
( ARGS=(anrufe aus); mx_calls_cmd ) >/dev/null; is "$?" 0 "📞 anrufe aus läuft durch"
grep -q "^MX_CALLS='0'" "$MX_CONF" && has "$HS" '^turn_uris: \[\]$' && [ ! -e "$MX_DATA/synapse/turn.secret" ] && grep -q 'restart synapse' "$ARGV" \
    && command python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["setting_defaults"]["UIFeature.voip"] is False' "$MX_WEB_ROOT/current/config.json"
t $(( $? == 0 )) "📞 aus: gespeichert, keine TURN-Adressen, Geheimnis-Datei weg, Element ohne Anruf-Knopf, Synapse neu gestartet"
( ARGS=(anrufe status); mx_calls_cmd ) > "$T/cstat"; grep -q 'aus (von Hand' "$T/cstat"; t $(( $? == 0 )) "📞 status zeigt „aus (von Hand)“"
( ARGS=(install); mx_install neu ) >/dev/null 2>&1; mx_load; is "$MX_CALLS" 0 "📞 install/update behält „aus“"
: > "$ARGV"; ( ARGS=(anrufe an); mx_calls_cmd ) >/dev/null; is "$?" 0 "📞 anrufe an läuft durch"
grep -q "^MX_CALLS='1'" "$MX_CONF" && has "$HS" 'turn_shared_secret_path' && [ -f "$MX_DATA/synapse/turn.secret" ] && grep -q 'restart synapse' "$ARGV" \
    && command python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["setting_defaults"]["UIFeature.voip"] is True' "$MX_WEB_ROOT/current/config.json"
t $(( $? == 0 )) "📞 an: TURN-Adressen, Geheimnis-Datei, Element mit Anruf-Knopf, Synapse neu gestartet"
( ARGS=(anrufe status); mx_calls_cmd ) > "$T/cstat"; grep -q 'an – nur über den eigenen TURN-Server turn.gn.example' "$T/cstat" && grep -q 'Gruppen:     aus' "$T/cstat"; t $(( $? == 0 )) "📞 status: an, TURN, Gruppen aus"
# 🏠 „matrix standard“ schreibt homeserver.yaml neu – Anrufe (turn_uris) müssen dabei bleiben
cp "$MX_CONF" "$T/mxconf.std"
( mx_load; MX_STD_ID='!std:gn.example'; MX_STD_AUTO=1; mx_save ); : > "$ARGV"
( unset MX_CALLS_OK MX_CALLS_SEC_CHANGED MX_RAUM_CHANGED; ARGS=(standard aus); cmd_matrix ) >/dev/null 2>&1   # wie ein eigener Aufruf: nichts aus früheren Läufen übrig
has "$HS" '^auto_join_rooms: \[\]$' && has "$HS" '^turn_shared_secret_path: /data/turn.secret$' && has "$HS" '^  - "turn:turn.gn.example:3478\?transport=udp"$' && ! has "$HS" '^turn_uris: \[\]$' && grep -q 'restart synapse' "$ARGV"
t $(( $? == 0 )) "🏠 standard aus: neue homeserver.yaml behält die Anrufe (turn_uris)"
cp "$T/mxconf.std" "$MX_CONF"; ( mx_files ) >/dev/null
mx_status > "$T/mxstat"; grep -q 'Anrufe 1:1:' "$T/mxstat"; t $(( $? == 0 )) "📞 ghostnode matrix status nennt die Anrufe"
! grep -qF "$TSEC" "$ARGV" "$MX_LOG" "$MX_STATE" "$OUT" "$T/cstat" "$T/mxstat" "$MX_WEB_ROOT/current/config.json" "$MX_COMPOSE_DIR/docker-compose.yml" "$MX_CONF" "$MX_ENV"
t $(( $? == 0 )) "📞 TURN-Geheimnis nie in argv, Protokoll, Stand, Ausgaben, Element-Konfiguration, Compose, Einstellungen"
# Not-Aus beendet laufende Anrufe (coturn-Neustart verwirft alle Relais-Zuteilungen) – nur einmal beim Übergang
: > "$LOG"; PANIK=true; mx_wache auto; mx_wache auto
[ "$(grep -c 'systemctl try-restart coturn' "$LOG")" = 1 ] && [ -f "$MX_HOME/panik-down" ]; t $(( $? == 0 )) "📞 Not-Aus: TURN-Server einmal neu gestartet (laufende Anrufe enden sofort)"
PANIK=false; mx_wache auto; [ "$(grep -c 'coturn' "$LOG")" = 1 ]; t $(( $? == 0 )) "📞 Not-Aus vorbei: kein weiterer Neustart"
mv "$MX_TURN_CONF" "$T/turn.weg"; : > "$LOG"; PANIK=true; mx_wache auto; PANIK=false; mx_wache auto; mv "$T/turn.weg" "$MX_TURN_CONF"
! grep -q 'coturn' "$LOG"; t $(( $? == 0 )) "📞 Not-Aus ohne coturn hier: kein Neustart-Versuch"
# Prüfen und Lesen über dieselbe geöffnete Datei
( stat() { if [ "${*: -1}" = "$MX_TURN_CONF" ]; then echo 1:1; else command stat "$@"; fi; }; mx_turn_secret >/dev/null ); t $(( $? != 0 )) "📞 geöffnete Datei ≠ Pfad (Tausch zwischen Prüfung und Lesen) → nicht benutzt"
mx_turn_secret > "$T/tsec.out"; is "$(cat "$T/tsec.out")" "$TSEC" "📞 Geheimnis über die geprüfte Datei gelesen"; rm -f "$T/tsec.out"
# coturn (Teil „turn“): kein offenes Relais, keine Brücke ins Server-Netz (SSRF), Zugangsdaten nur zeitlich begrenzt
TMOD="$HERE/../../server/module/18-turn.sh"
for l in use-auth-secret no-cli no-multicast-peers no-loopback-peers no-tcp-relay fingerprint 'realm=\$DOMAIN' 'user-quota=[0-9]+' 'total-quota=[0-9]+' \
    'denied-peer-ip=0\.0\.0\.0-0\.255\.255\.255' 'denied-peer-ip=10\.0\.0\.0-10\.255\.255\.255' 'denied-peer-ip=100\.64\.0\.0-100\.127\.255\.255' \
    'denied-peer-ip=127\.0\.0\.0-127\.255\.255\.255' 'denied-peer-ip=169\.254\.0\.0-169\.254\.255\.255' 'denied-peer-ip=172\.16\.0\.0-172\.31\.255\.255' \
    'denied-peer-ip=192\.168\.0\.0-192\.168\.255\.255' 'denied-peer-ip=::' 'denied-peer-ip=::1' 'denied-peer-ip=::ffff:0\.0\.0\.0-::ffff:255\.255\.255\.255' \
    'denied-peer-ip=fc00::-fdff(:ffff){7}' 'denied-peer-ip=fe80::-febf(:ffff){7}'; do
    grep -qxE "$l" "$TMOD" || { t 0 "📞 coturn-Einstellung enthält „$l“"; continue; }; t 1 "coturn $l"; done
grep -qF 'no-tlsv1\nno-tlsv1_1\n' "$TMOD" && ! grep -qE '^(allowed-peer-ip|lt-cred-mech|no-auth|cli-password)' "$TMOD"; t $(( $? == 0 )) "📞 coturn: kein TLS 1.0/1.1, keine Ausnahmen, keine Dauer-Passwörter, keine Konsole"

# 🔞-Räume: kein eigener Weg – dieselben (Ende-zu-Ende-)Regeln, kein Dienst außerhalb des Servers
! grep -qE 'jitsi|element_call|turn_|mx_calls|mx_turn' <(sed -n '/^mx_strip_sync()/,/^}/p' "$MOD"); t $(( $? == 0 )) "📞 🔞-Abgleich richtet keinen eigenen Anruf-Weg ein"

# ---- Entfernen (Daten bleiben)
: > "$LOG"; : > "$OUT"
( YES=1; ARGS=(remove); mx_remove ); is "$?" 0 "Entfernen läuft durch"
[ ! -f "$MX_UNIT_DIR/ghostnode-matrix-strip.timer" ] && [ ! -f "$MX_CONF" ] && [ -d "$MX_DATA/synapse" ] && [ -f "$MX_ENV" ] && [ ! -f "$CONF_DIR/backup.d/matrix.sh" ] && [ ! -f "$MX_NGINX_DIR/sites-available/ghostnode-matrix.conf" ] && grep -q 'oidc remove' "$LOG" && grep -q run_backup "$LOG"
t $(( $? == 0 )) "Entfernen: Dienst, nginx, Hook, OIDC-App weg – Datenbank, Signaturschlüssel, Geheimnisse bleiben (Backup vorher)"

# 🛠 GhostChat-Admin (Synapse Admin, Abschnitt im Block gn-matrix): eigener Test
bash "$HERE/matrixadmin_root_test.sh" < /dev/null; t $(( $? == 0 )) "GhostChat-Admin (matrixadmin_root_test.sh)"
echo "matrix_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
