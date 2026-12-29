#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC2015,SC1111,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für GhostLive (Block „gn-ghostlive“, server/module/83-live.sh) – nur mit Attrappen: systemctl, runuser, curl (nachgebaute
# Owncast-Schnittstelle), unshare, ip, nginx, ss, ufw sind Platzhalter in $T/bin; alle Pfade liegen in einem Wegwerf-Ordner; kein Netz,
# kein /etc, nie echte Konten.   bash tools/tests/ghostlive_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
hasf() { grep -qF -- "$2" "$1"; }
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

M=$HERE/../../server/module/83-live.sh
REAL_CURL=$(type -P curl); REAL_NGINX=$(type -P nginx || true)
export T LOG=$T/log OUT=$T/out REAL_CURL
: > "$LOG"; : > "$OUT"
mkdir -p "$T/bin" "$T/api" "$T/etc" "$T/opt" "$T/var" "$T/run" "$T/nginx" "$T/le" "$T/rel/v0.3.0" "$T/unit" "$T/sbin" "$T/cache"

# ---- Attrappen als Programme (gelten so auch in den erzeugten Skripten)
mock() { cat > "$T/bin/$1"; chmod +x "$T/bin/$1"; }
# die Webseite (tools/ghostlive.php): „pruefen“ nach $T/php_rc, „stopp“ nach $T/stopp_rc (ohne Datei: 0 = erlaubt bzw. frei)
mock php <<'EOF'
#!/bin/bash
echo "php $*" >> "$LOG"
f=$T/php_rc; ub=''
case " $* " in
    *" stopp "*) f=$T/stopp_rc ;;
    *" fest "*) f=$T/fest_rc; ub=" BESITZERIN:$(cat "$T/fest_own" 2>/dev/null || echo 1)" ;;
    *" merkmale "*) [ -f "$T/php_own" ] && ub=" BESITZERIN:$(cat "$T/php_own")"; [ -f "$T/php_ub" ] && ub=" BESITZERIN:1 UNBEGRENZT" ;;
esac
rc=0; [ -f "$f" ] && rc=$(cat "$f")
[ "$rc" = 0 ] && [ ! -f "$T/php_leer" ] && echo "GLIVE-OK$ub"
exit "$rc"
EOF
mock systemctl <<'EOF'
#!/bin/bash
echo "systemctl $*" >> "$LOG"
a="$*"
case "$a" in
    "is-active --quiet ghostnode-ghostlive") [ -f "$T/active" ] ;;
    "is-active --quiet ghostnode-ghostlive-wache"*) exit 0 ;;
    "restart ghostnode-ghostlive") [ -f "$T/restartfail" ] && exit 1; touch "$T/active"; rm -f "$T/api/online" ;;
    "stop ghostnode-ghostlive"|"disable --now ghostnode-ghostlive"|"kill -s KILL ghostnode-ghostlive") rm -f "$T/active" "$T/api/online" ;;
    "is-active --quiet ghostnode-ghostlive-rtmps") [ -f "$T/ractive" ] ;;
    "show -p MainPID --value ghostnode-ghostlive-rtmps") [ -f "$T/ractive" ] && echo 4242 || echo 0 ;;
    "restart ghostnode-ghostlive-rtmps") [ -f "$T/foreign1936" ] || [ -f "$T/rtmpsfail" ] || touch "$T/ractive" ;;
    "stop ghostnode-ghostlive-rtmps"|"disable --now ghostnode-ghostlive-rtmps"|"kill -s KILL ghostnode-ghostlive-rtmps") rm -f "$T/ractive" ;;
    *) exit 0 ;;
esac
EOF
mock runuser <<'EOF'
#!/bin/bash
echo "runuser $2 ${4:-}" >> "$LOG"
ls -l /proc/$$/fd 2>/dev/null | grep -q '/\.sperre' && echo "SPERRE-GEERBT $2" >> "$LOG"
shift 3
[ "$1 $2" = "test -x" ] && [ -e "$T/gesperrt" ] && exit 1
[ "$1" = env ] && exit 0   # der Erststart selbst: nur vermerken (die Schnittstelle spielt die curl-Attrappe)
exec "$@"
EOF
mock curl <<'EOF'
#!/bin/bash
[ -e "$T/api-weg" ] && { printf 000; exit 7; }
url=; o=; m=GET; cfg=; data=; w=0; prev=
# künstlich langsam: Start (api/status) bzw. Schlüssel setzen
for a in "$@"; do case "$a" in */api/status) [ -f "$T/langsam_start" ] && sleep 8 ;; */api/admin/config/streamkeys) [ -f "$T/langsam_key" ] && sleep 9 ;; esac; done
for a in "$@"; do
    case "$prev" in -o) o=$a ;; -X) m=$a ;; --config) cfg=$a ;; --data-binary) [ "$a" = @- ] && data=$(cat) ;; -w) w=1 ;; esac
    case "$a" in file://*|http://*|https://*) url=$a ;; esac
    prev=$a
done
case "$url" in file://*) exec "$REAL_CURL" "$@" ;; esac
echo "curl $* :: $m ${url#http://127.0.0.1:18160} $data" >> "$LOG"
path=${url#http://127.0.0.1:18160}; code=404; body='{}'
pw=$(cat "$T/api/pw" 2>/dev/null || echo abc123)
given=; [ -n "$cfg" ] && given=$(sed -n 's/^user = "admin:\(.*\)"$/\1/p' "$cfg") && [ "$(stat -c %a "$cfg")" != 600 ] && echo "CFG-OFFEN" >> "$LOG"
db=$GLIVE_DATA/data/owncast.db
case "$path" in
    https://*) code=$(cat "$T/ext_code" 2>/dev/null || echo 404) ;;
    /api/status) [ -f "$T/unhealthy" ] && code=500 || code=200 ;;
    /api/admin/*)
        if [ "$given" != "$pw" ]; then code=401
        else code=200
            case "$path" in
                /api/admin/status) online=false; [ -f "$T/api/online" ] && online=true
                    body="{\"online\":$online,\"broadcaster\":{\"streamDetails\":{\"videoBitrate\":$(cat "$T/api/kbit" 2>/dev/null || echo 0)}}}" ;;
                /api/admin/config/adminpass) printf '%s' "$data" | sed 's/.*"value":"\([^"]*\)".*/\1/' > "$T/api/pw"
                    python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("insert or replace into datastore values (?,?)",("admin_password_key",b"hash")); c.commit()' "$db" ;;
                /api/admin/config/streamkeys) printf '%s' "$data" > "$T/api/keys"
                    python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("insert or replace into datastore values (?,?)",("stream_keys",b"k")); c.commit()' "$db" ;;
                /api/admin/config/rtmpserverbindaddress)
                    python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("insert or replace into datastore values (?,?)",("rtmp_bind_address",b"\x0c\x0c\x00\t127.0.0.1")); c.commit()' "$db" ;;
            esac
        fi ;;
esac
[ -n "$o" ] && [ "$o" != /dev/null ] && printf '%s' "$body" > "$o"
[ "$w" = 1 ] && printf '%s' "$code"
exit 0
EOF
mock unshare <<'EOF'
#!/bin/bash
# vermerkt den Aufruf und führt das Skript OHNE Namensraum aus: eine frische Datenbank mit Werksvorgaben, dann das echte Skript
echo "unshare $1 $2 $3 $4 $5 $6 $7" >> "$LOG"
printf '%s' "${@: -1}" > "$T/ns.sh"
mkdir -p "$GLIVE_DATA/data"
if [ ! -f "$GLIVE_DATA/data/owncast.db" ]; then
    python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("create table datastore(key text primary key, value blob)"); c.execute("insert into datastore values (?,?)",("rtmp_bind_address",b"0.0.0.0")); c.commit()' "$GLIVE_DATA/data/owncast.db"
    rm -f "$T/api/pw"
fi
bash "$T/ns.sh"
EOF
mock ip <<'EOF'
#!/bin/bash
echo "ip $*" >> "$LOG"
EOF
mock nginx <<'EOF'
#!/bin/bash
echo "nginx $*" >> "$LOG"
case "$1" in
    -t) if [[ " $* " == *" -c "* ]]; then [ ! -f "$T/rtmps_bad" ]; else [ ! -f "$T/nginx_bad" ]; fi ;;
    -V) echo "configure arguments: --modules-path=$T/mods --with-stream_ssl_module --with-stream=dynamic" >&2 ;;
esac
EOF
mock apt-get <<'EOF'
#!/bin/bash
echo "apt-get $*" >> "$LOG"
if [ "$2" = -s ]; then cat "$T/aptsim" 2>/dev/null || echo "Inst libnginx-mod-stream (1.24 noble)"; else mkdir -p "$T/mods"; touch "$T/mods/ngx_stream_module.so"; fi
EOF
mock ss <<'EOF'
#!/bin/bash
case "$*" in
    *":1936 )"*) if [ -f "$T/foreign1936" ]; then echo 'LISTEN 0 511 0.0.0.0:1936 0.0.0.0:* users:(("java",pid=999,fd=6))'
                 elif [ -f "$T/ractive" ]; then echo 'LISTEN 0 511 0.0.0.0:1936 0.0.0.0:* users:(("nginx",pid=4243,fd=6),("nginx",pid=4242,fd=6))'; fi ;;
    *":1935 )"*) [ -f "$T/ss_weg" ] && exit 1; [[ "$*" == *"state established"* ]] && { cat "$T/ss1935" 2>/dev/null || true; } || cat "$T/ss" 2>/dev/null || true ;;
    *) cat "$T/ss" 2>/dev/null || true ;;
esac
EOF
for c in ufw certbot journalctl logger ffmpeg; do printf '#!/bin/bash\necho "%s $*" >> "$LOG"\n' "$c" | mock "$c"; done
export PATH=$T/bin:$PATH

# ---- Umgebung des Root-Scripts
CONF_DIR=$T/etc; CONF=$CONF_DIR/setup.conf; : > "$CONF"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $1" >> "$LOG"; }; need_port() { echo "need_port $*" >> "$LOG"; }
PORT_OWNER=nginx; port_owner() { printf '%s' "$PORT_OWNER"; }
DNS_OK=1; dns_ok() { [ "$DNS_OK" = 1 ]; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; apt-get install -y "$@"; }
is_active() { true; }; nginx_h2_listen() { :; }; nginx_h2_on() { echo "    http2 on;"; }
chown() { echo "chown $*" >> "$LOG"; }
rand() { local s; s=$(head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9'); printf '%s' "${s:0:${1:-32}}"; }
eval "$(root_func save_kv)"
DOMAIN=example.org; HAS_SYSTEMD=1; FRONT=nginx; NO_TLS=0; LE_EMAIL=x@example.invalid; ARGS=(); FAILS=0; APP_USER=www-data
export GLIVE_DIR=$T/opt/ghostlive GLIVE_DATA=$T/var/ghostnode-ghostlive GLIVE_RUN=$T/run/ghostnode-ghostlive
GLIVE_UNIT_DIR=$T/unit; GLIVE_DROPIN_DIR=$T/dropin; GLIVE_CLIP=$HERE/../../server/live-theme/ghostlive-offline.ts; GLIVE_NGINX_DIR=$T/nginx; GLIVE_RTMPS_CONF=$T/etc/ghostlive-rtmps.conf; GLIVE_RTMPS_RUN=$T/run/rtmps; GLIVE_LE_HOOK=$T/lehook/ghostnode-ghostlive.sh; GLIVE_LE_LIVE=$T/le; GLIVE_ACME=$T/acme; GLIVE_CACHE=$T/cache/ghostnode-ghostlive-cache; GLIVE_CACHE_ALT=$T/alt/ghostnode-ghostlive
GLIVE_HELPER=$T/sbin/ghostnode-ghostlive-wache; GLIVE_TOTMANN=$T/sbin/ghostnode-ghostlive-totmann; GLIVE_FEST=$T/var/ghostnode-ghostlive-fest/schluessel; GLIVE_UPTIME=$T/uptime; echo '1000.50 0' > "$T/uptime"; GLIVE_TTY=$T/tty; GLIVE_FREE_DIR=$T; GLIVE_BASE_URL=file://$T/rel; GLIVE_WAIT=1
mkdir -p "$T/nginx/modules-enabled" "$T/mods"; touch "$T/mods/ngx_stream_module.so"
# Release-Nachbau: ein Zip mit genau „owncast“
mkzip() { python3 -I -c 'import sys,zipfile; z=zipfile.ZipFile(sys.argv[1],"w"); z.writestr("owncast","#!/bin/sh\n"); z.close()' "$1"; }
mkzip "$T/rel/v0.3.0/owncast-0.3.0-linux-64bit.zip"
SHA=$(sha256sum "$T/rel/v0.3.0/owncast-0.3.0-linux-64bit.zip" | awk '{print $1}')
dpkg() { case "$1" in --print-architecture) echo amd64 ;; *) command dpkg "$@" ;; esac; }
eval "$(sed -n '/^GLIVE_[A-Z0-9_]*=[^$]/p' "$M" | grep -vE '^GLIVE_(BASE_URL|WAIT)=' | sed 's/[[:space:]]*#.*$//')"
eval "$(sed -n '/^GLIVE_[A-Z0-9_]*=\${/p' "$M" | sed 's/[[:space:]]*#.*$//')"
PIN=$GLIVE_SHA256_AMD64
eval "$(root_block ghostlive)"
[ "$PIN" = 8753c12ce58b7d1120c815e49d19f8fd3cc1a53dc8e0abb581e212694ca670d8 ] && [ "$GLIVE_VERSION" = 0.3.0 ] && [ "$GLIVE_SHA256_ARM64" = 81dddbe81122fb998a071035f50aa3f6cbfc0a39d72a7a37ecb80118846b4256 ]; t $(( $? == 0 )) "feste Version + Prüfsummen (0.3.0)"
[ "$GLIVE_PORT" = 18160 ] && [ "$GLIVE_RTMPS_PORT" = 1936 ] && [ "$GLIVE_USER" = gn-ghostlive ] && [ "$GLIVE_UNIT" = ghostnode-ghostlive ]; t $(( $? == 0 )) "Ports, Benutzer, Dienst (nicht die Namen von nexus-live)"
GLIVE_SHA256_AMD64=$SHA
mkdir -p "$T/le/live.example.org"; echo c > "$T/le/live.example.org/fullchain.pem"; echo k > "$T/le/live.example.org/privkey.pem"

# ---- Preflight und Prüfsumme
free_kb=1000000; df() { printf 'x x x %s x x\nx x x %s x x\n' "$free_kb" "$free_kb"; }
( glive_install ) >/dev/null 2>&1; t $(( $? != 0 )) "unter 2 GB frei: Abbruch"
[ ! -e "$GLIVE_DIR" ] && [ ! -e "$GLIVE_ENV" ] && has "$OUT" 'Zu wenig freier Platz'; t $(( $? == 0 )) "… ohne Änderung"
free_kb=99999999
( FRONT=apache; glive_install ) >/dev/null 2>&1; t $(( $? != 0 )) "Apache vorne: Abbruch mit Hinweis"
: > "$OUT"; ( GLIVE_SHA256_AMD64=$(printf '0%.0s' {1..64}); glive_install ) >/dev/null 2>&1; t $(( $? != 0 )) "falsche SHA-256: Abbruch"
has "$OUT" 'Prüfsumme .* stimmt NICHT' && [ ! -e "$GLIVE_DIR/owncast" ] && [ ! -e "$GLIVE_ENV" ]; t $(( $? == 0 )) "… nichts installiert"

# ---- Einrichten
: > "$OUT"; : > "$LOG"
( glive_install ) > "$T/stdout" 2>&1; t $(( $? == 0 )) "install läuft durch ($(tail -n 3 "$OUT"; tail -n 3 "$T/stdout"))"
[ -x "$GLIVE_DIR/owncast-0.3.0/owncast" ] && [ "$(readlink "$GLIVE_DIR/owncast")" = owncast-0.3.0/owncast ] && [ "$(glive_current)" = 0.3.0 ]; t $(( $? == 0 )) "Programm je Version, Verweis"
has "$LOG" 'svc_user gn-ghostlive' && has "$LOG" 'need_port 18160' && has "$LOG" 'need_port 1935' && ! has "$LOG" 'need_port 1936'; t $(( $? == 0 )) "eigener Benutzer, Ports geprüft"
PW=$(glive_env_val GLIVE_ADMIN_PASSWORD)
[ "${#PW}" -ge 32 ] && [ "$PW" != abc123 ] && [ "$(stat -c %a "$GLIVE_ENV")" = 640 ] && has "$LOG" 'chown root:www-data'; t $(( $? == 0 )) "Zugang: eigenes Passwort, 0640 root:Web-Benutzer"
has "$GLIVE_ENV" "^GLIVE_URL='https://live.example.org'$" && has "$GLIVE_ENV" "^GLIVE_LOCAL='http://127.0.0.1:18160'$"; t $(( $? == 0 )) "ghostlive.env: Adresse und lokal"
[ "$(cat "$T/api/pw")" = "$PW" ]; t $(( $? == 0 )) "Werkspasswort ersetzt"
! grep -qF "$PW" "$T/stdout" "$OUT" && ! grep -F "$PW" "$LOG" | grep -qv ':: POST /api/admin/config/adminpass'; t $(( $? == 0 )) "Passwort nie auf dem Bildschirm oder in Argumenten (nur per stdin)"
! sed 's/ :: .*//' "$LOG" | grep -qF "$PW" && ! grep -qF -- "$PW" "$T/ns.sh"; t $(( $? == 0 )) "Passwort nie in argv (auch nicht im Namensraum-Skript)"
! grep -q CFG-OFFEN "$LOG"; t $(( $? == 0 )) "Passwort nur über 0600-Datei"
has "$LOG" '^unshare --net --pid --fork --mount-proc --kill-child bash -c' && has "$LOG" '^ip link set lo up'; t $(( $? == 0 )) "Erststart in eigenem Netz- und Prozess-Namensraum"
has "$LOG" '^runuser gn-ghostlive env' ; t $(( $? == 0 )) "Erststart als Dienst-Benutzer"
P_PW=$(grep -n ':: POST /api/admin/config/adminpass' "$LOG" | head -1 | cut -d: -f1); P_BIND=$(grep -n ':: POST /api/admin/config/rtmpserverbindaddress' "$LOG" | head -1 | cut -d: -f1)
P_KEY=$(grep -n ':: POST /api/admin/config/streamkeys' "$LOG" | head -1 | cut -d: -f1)
[ -n "$P_PW" ] && [ -n "$P_BIND" ] && [ "$P_PW" -lt "$P_KEY" ] && [ "$P_KEY" -lt "$P_BIND" ]; t $(( $? == 0 )) "Reihenfolge: Passwort, Schlüssel, …, RTMP-Bindung zuletzt"
FIRST_RESTART=$(grep -n '^systemctl restart ghostnode-ghostlive' "$LOG" | head -1 | cut -d: -f1)
[ -n "$FIRST_RESTART" ] && [ "$P_BIND" -lt "$FIRST_RESTART" ]; t $(( $? == 0 )) "Dienst startet erst NACH der Einrichtung"
for s in 'chat/disable \{"value":true\}' 'directoryenabled \{"value":false\}' 'federation/enable \{"value":false\}' 'nsfw \{"value":false\}' 'disablesearchindexing \{"value":true\}' \
    'hideviewercount \{"value":true\}' 'notifications/discord \{"value":\{"enabled":false\}\}' 'notifications/browser \{"value":\{"enabled":false\}\}' 'socialhandles \{"value":\[\]\}' \
    'video/streamlatencylevel \{"value":1\}' 'video/streamoutputvariants \{"value":\[\{"name":"obs","videoPassthrough":true,"audioPassthrough":true' 'rtmpserverbindaddress \{"value":"127.0.0.1"\}'; do
    has "$LOG" ":: POST /api/admin/config/$s"; t $(( $? == 0 )) "Einstellung: $s"
done
has "$T/api/keys" '"key":"[A-Za-z0-9]{48}"'; t $(( $? == 0 )) "Platzhalter-Schlüssel 48 Zeichen (nie gezeigt)"
U=$GLIVE_UNIT_DIR/ghostnode-ghostlive.service
for l in 'User=gn-ghostlive' "ConditionPathExists=!$GLIVE_AUS" "ExecStartPre=+$GLIVE_HELPER vorstart" "ExecStart=$GLIVE_DIR/owncast -webserverip=127.0.0.1 -webserverport=18160" \
    'IPAddressDeny=any' 'IPAddressAllow=localhost' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'CapabilityBoundingSet=' 'MemoryMax=2G' 'CPUQuota=300%' 'CPUWeight=50' 'Nice=5' 'TimeoutStopSec=15'; do
    grep -qxF -- "$l" "$U"; t $(( $? == 0 )) "Unit: $l"
done
has "$U" "^TemporaryFileSystem=$GLIVE_DATA/data/hls:size=512M,mode=0700,uid="; t $(( $? == 0 )) "Unit: HLS-Stücke im tmpfs"
! grep -qE -- '-streamkey|-adminpassword|^User=root|0\.0\.0\.0|abc123' "$U"; t $(( $? == 0 )) "Unit: keine Geheimnisse als Argument, nie root/0.0.0.0"
[ "$(stat -c %a "$GLIVE_DATA")" = 700 ] && [ -x "$GLIVE_HELPER" ] && [ "$(stat -c %a "$GLIVE_HELPER")" = 700 ] && bash -n "$GLIVE_HELPER"; t $(( $? == 0 )) "Datenordner 0700, Wächter-Skript 0700"
! grep -qE 'abc123' "$GLIVE_HELPER" "$GLIVE_ENV" && ! grep -qF "$PW" "$GLIVE_HELPER"; t $(( $? == 0 )) "Wächter ohne Werksvorgabe und ohne Passwort"
has "$GLIVE_UNIT_DIR/ghostnode-ghostlive-wache.timer" 'OnUnitInactiveSec=30s' && has "$GLIVE_UNIT_DIR/ghostnode-ghostlive-wache.service" 'ghostnode-ghostlive-wache wache'; t $(( $? == 0 )) "Wächter-Timer"
has "$LOG" '^systemctl enable ghostnode-ghostlive$' && has "$LOG" '^systemctl enable --now ghostnode-ghostlive-wache.timer'; t $(( $? == 0 )) "Dienst und Timer eingeschaltet"
! grep -E '^ufw ' "$LOG" | grep -qv '1936' && has "$LOG" '^ufw allow 1936/tcp comment GhostLive RTMPS'; t $(( $? == 0 )) "Firewall: nur 1936, nie 1935"
! has "$LOG" '^apt-get install'; t $(( $? == 0 )) "Modul vorhanden: kein Paket"

# ---- nginx
N=$GLIVE_NGINX_DIR/sites-available/ghostnode-ghostlive.conf
S=$GLIVE_RTMPS_CONF; RU=$GLIVE_UNIT_DIR/ghostnode-ghostlive-rtmps.service
[ -L "$GLIVE_NGINX_DIR/sites-enabled/ghostnode-ghostlive.conf" ] && has "$N" 'server_name live.example.org;'; t $(( $? == 0 )) "nginx: eigener Block"
[ "$(grep -c "if (!-f $GLIVE_RUN/offen) { return 404; }" "$N")" = 3 ]; t $(( $? == 0 )) "nginx: ohne Sendefenster 404 (HLS und Bild)"
[ "$(grep -c 'proxy_pass ' "$N")" = 3 ] && [ "$(grep -c 'proxy_cache gnglive_mem;' "$N")" = 2 ] && hasf "$N" 'proxy_pass http://127.0.0.1:18160$uri;' && hasf "$N" 'location / { return 404; }'; t $(( $? == 0 )) "nginx: nur HLS + Vorschaubild, sonst 404"
! grep -qE '/admin|/api|/ws|preview\.gif' "$N"; t $(( $? == 0 )) "nginx: keine Verwaltungs-Pfade"
[ "$(grep -c 'access_log off;' "$N")" = 2 ] && has "$N" 'limit_conn gnglive_netzip 24;' && has "$N" 'limit_conn gnglive_all 1200;' && has "$N" 'limit_rate 3m;' && has "$N" 'proxy_cache gnglive_mem;'; t $(( $? == 0 )) "nginx: kein Zugriffsprotokoll, Grenzen, Zwischenspeicher"
has "$S" 'listen 1936 ssl;' && has "$S" 'proxy_pass 127.0.0.1:1935;' && has "$S" 'proxy_upload_rate 1250k;' && has "$S" 'ssl_protocols TLSv1.2 TLSv1.3;'; t $(( $? == 0 )) "RTMPS: 1936 → 127.0.0.1:1935 mit Obergrenze"
has "$S" "^load_module $T/mods/ngx_stream_module.so;" && has "$S" "^pid $GLIVE_RTMPS_RUN/nginx.pid;" && has "$S" '^user www-data;' && ! grep -qE '^[[:space:]]*http[[:space:]]*\{|include ' "$S"; t $(( $? == 0 )) "RTMPS: eigene vollständige Konfiguration, eigene PID, nur stream"
[ -z "$(ls -A "$GLIVE_NGINX_DIR/modules-enabled")" ] && ! grep -rqE 'stream[[:space:]]*\{|1936' "$GLIVE_NGINX_DIR"; t $(( $? == 0 )) "Haupt-nginx: weder stream-Block noch Port 1936"
for l in "ExecStart=/usr/sbin/nginx -c $S -g \"daemon off;\"" "ExecStartPre=/usr/sbin/nginx -t -q -c $S" "ConditionPathExists=!$GLIVE_AUS" 'Restart=on-failure' 'StartLimitBurst=5' \
    'NoNewPrivileges=true' 'ProtectSystem=strict' 'CapabilityBoundingSet=CAP_SETUID CAP_SETGID CAP_KILL' 'RuntimeDirectory=ghostnode-ghostlive-rtmps'; do
    grep -qxF -- "$l" "$RU"; t $(( $? == 0 )) "RTMPS-Unit: $l"
done
[ -x "$GLIVE_LE_HOOK" ] && has "$GLIVE_LE_HOOK" 'try-reload-or-restart ghostnode-ghostlive-rtmps.service' && hasf "$GLIVE_LE_HOOK" "$T/le/live.example.org" && sh -n "$GLIVE_LE_HOOK"; t $(( $? == 0 )) "Zertifikats-Verlängerung lädt nur die eigene Unit neu"
glive_nginx_conf live.example.org 0 > "$T/notls.conf"; ! hasf "$T/notls.conf" 'proxy_pass' && hasf "$T/notls.conf" 'return 503;' && ! hasf "$T/notls.conf" 'limit_conn_zone'; t $(( $? == 0 )) "ohne Zertifikat nur 503"
H=$GLIVE_HOOK; bash -n "$H" && [ "$(stat -c %a "$H")" = 640 ] && hasf "$H" 'ghostlive.db' && hasf "$H" 'GHOSTLIVE_BACKUP_FEHLER=1' && ! hasf "$H" 'data/hls'; t $(( $? == 0 )) "Backup-Haken: nur Datenbank, keine Videostücke"
( W=$T/bk; mkdir -p "$W"; GHOSTLIVE_BACKUP_FEHLER=0; . "$H"; [ "$GHOSTLIVE_BACKUP_FEHLER" = 0 ] && [ -s "$W/ghostlive.db" ] && python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); sys.exit(1 if c.execute("select 1 from datastore where key=?",("stream_keys",)).fetchone() else 0)' "$W/ghostlive.db" ); t $(( $? == 0 )) "Backup läuft, ohne Stream-Schlüssel"

# ---- echtes nginx (wenn vorhanden): beide Blöcke zusammen
MODS=/usr/lib/nginx/modules/ngx_stream_module.so
if [ -n "$REAL_NGINX" ] && [ -f "$MODS" ] && command -v openssl >/dev/null; then
    mkdir -p "$T/ng/le/live.example.org" "$T/ng/logs"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=live.example.org -keyout "$T/ng/le/live.example.org/privkey.pem" -out "$T/ng/le/live.example.org/fullchain.pem" 2>/dev/null
    ( GLIVE_LE_LIVE=$T/ng/le; GLIVE_CACHE=$T/ng/cache; nginx_h2_on() { :; }; glive_nginx_conf live.example.org 1 > "$T/ng/vhost.conf"; GLIVE_RTMPS_RUN=$T/ng/run; glive_rtmps_conf live.example.org > "$T/ng/stream.conf" )
    sed -i "s#/var/log/nginx/#$T/ng/logs/#" "$T/ng/vhost.conf" "$T/ng/stream.conf"
    mkdir -p "$T/ng/run"; sed -i "s#^load_module .*#load_module $MODS;#" "$T/ng/stream.conf"
    printf 'pid %s/ng/pid;\nerror_log %s/ng/logs/e.log;\nevents {}\nhttp { client_body_temp_path %s/ng/cb; proxy_temp_path %s/ng/pt; include %s/ng/vhost.conf; }\n' "$T" "$T" "$T" "$T" "$T" > "$T/ng/nginx.conf"
    "$REAL_NGINX" -t -c "$T/ng/nginx.conf" -p "$T/ng" > "$T/ng/t.log" 2>&1; t $(( $? == 0 )) "echtes nginx -t (vhost): $(tail -n 2 "$T/ng/t.log")"
    "$REAL_NGINX" -t -c "$T/ng/stream.conf" -p "$T/ng" > "$T/ng/t2.log" 2>&1; t $(( $? == 0 )) "echtes nginx -t (eigene RTMPS-Konfiguration): $(tail -n 3 "$T/ng/t2.log")"
else echo "  (übersprungen: echtes nginx mit stream-Modul fehlt)"; fi

# ---- Rücknahme bei Fehlern
cp "$N" "$T/n.alt"; : > "$OUT"; : > "$LOG"
touch "$T/nginx_bad"; ( glive_nginx live.example.org ) >/dev/null 2>&1; t $(( $? != 0 )) "nginx -t schlägt fehl: Rückgabe ≠ 0"
cmp -s "$N" "$T/n.alt" && has "$OUT" 'zurückgenommen'; t $(( $? == 0 )) "… alter Block bleibt"
rm -f "${T:?}/nginx_bad"
mainfiles() { find "$GLIVE_NGINX_DIR" -type f -exec sha256sum {} + | sort; }
MAIN=$(mainfiles)
cp "$S" "$T/s.alt"; : > "$OUT"; : > "$LOG"; touch "$T/rtmps_bad"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; t $(( $? != 0 )) "RTMPS-Konfiguration fehlerhaft"
cmp -s "$S" "$T/s.alt" && has "$OUT" 'nichts geändert' && ! has "$LOG" '^systemctl (restart|disable)|^svc '; t $(( $? == 0 )) "… alte Konfiguration und laufende Unit bleiben"
rm -f "${T:?}/rtmps_bad"
: > "$OUT"; : > "$LOG"; touch "$T/foreign1936"; rm -f "${T:?}/ractive"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; t $(( $? != 0 )) "1936 fremd belegt: RTMPS nicht eingerichtet"
[ ! -e "$S" ] && [ ! -e "$RU" ] && has "$OUT" '„java“ belegt' && ! has "$LOG" '^ufw allow|^svc ' && [ "$(mainfiles)" = "$MAIN" ]; t $(( $? == 0 )) "… Haupt-nginx unberührt, kein Firewall-Loch, Besitzer genannt"
: > "$OUT"; ( glive_status ) >/dev/null 2>&1; ! has "$OUT" '^OK RTMPS' && has "$OUT" '^WARN RTMPS nicht eingerichtet \(Port 1936: java\)'; t $(( $? == 0 )) "status: kein Häkchen bei fremdem Port"
: > "$OUT"; FAILS=0; : > "$LOG"; ( glive_install ) >/dev/null 2>&1; t $(( $? == 0 )) "update bei belegtem Port läuft durch (Webseite/Dienst wie gehabt)"
[ "$(mainfiles)" = "$MAIN" ] && [ ! -e "$S" ]; t $(( $? == 0 )) "… weiterhin nichts im Haupt-nginx"
rm -f "${T:?}/foreign1936"; : > "$OUT"; ( glive_install ) >/dev/null 2>&1; [ -e "$S" ] && [ -e "$RU" ] && [ -f "$T/ractive" ] && has "$OUT" '^OK RTMPS auf Port 1936'; t $(( $? == 0 )) "Port wieder frei: update richtet RTMPS ein"
: > "$OUT"; touch "$T/foreign1936"; FAILS=0; ( glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: Port 1936 gehört „java“'; t $(( $? == 0 )) "check: fremder Besitzer des Ports fällt auf (obwohl eingerichtet)"
: > "$OUT"; ( glive_status ) >/dev/null 2>&1; has "$OUT" 'gehört „java“' && ! has "$OUT" '^OK RTMPS'; t $(( $? == 0 )) "status: ebenso"
rm -f "${T:?}/foreign1936"; rm -f "${T:?}/ractive"; : > "$OUT"; FAILS=0; ( glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: auf Port 1936 lauscht nichts'; t $(( $? == 0 )) "check: toter RTMPS-Dienst fällt auf"
( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; : > "$LOG"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; ! has "$LOG" '^systemctl restart ghostnode-ghostlive-rtmps'; t $(( $? == 0 )) "unveränderte, laufende Unit wird nicht neu gestartet"
: > "$OUT"; rm -f "${T:?}/ractive"; ( touch "$T/rtmpsfail"; sleep() { :; }; glive_rtmps_apply live.example.org ) >/dev/null 2>&1; t $(( $? != 0 )) "Unit startet nicht: Rücknahme"
[ ! -e "$S" ] && [ ! -e "$RU" ] && [ "$(mainfiles)" = "$MAIN" ]; t $(( $? == 0 )) "… Unit und Konfiguration weg, Haupt-nginx unberührt"
rm -f "${T:?}/rtmpsfail"
: > "$OUT"; : > "$LOG"; rm -f "${T:?}/mods/ngx_stream_module.so"
printf 'Inst nginx [1.24] (1.26 noble)\nInst libnginx-mod-stream (1.26 noble)\n' > "$T/aptsim"
( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; t $(( $? != 0 )) "Modul-Paket würde nginx hochziehen: abgelehnt"
! has "$LOG" '^apt-get install -y libnginx|^install_quiet' && [ ! -e "$S" ] && has "$OUT" 'update server'; t $(( $? == 0 )) "… nichts installiert, Hinweis"
rm -f "${T:?}/aptsim"; : > "$LOG"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; t $(( $? == 0 )) "Modul fehlt: nachinstalliert"
has "$LOG" '^install_quiet libnginx-mod-stream' && [ -e "$S" ]; t $(( $? == 0 )) "… danach eingerichtet"
: > "$LOG"; ( GLIVE_LE_LIVE=$T/keins; glive_rtmps_apply live.example.org ) >/dev/null 2>&1; [ ! -e "$S" ] && [ ! -e "$RU" ] && [ ! -e "$GLIVE_LE_HOOK" ] && has "$LOG" '^ufw delete allow 1936/tcp'; t $(( $? == 0 )) "Zertifikat weg: RTMPS samt Unit, Hook und Regel weg"
( glive_rtmps_apply live.example.org ) >/dev/null 2>&1
# Rest eines früheren Stands (stream-Block im Haupt-nginx) wird aufgeräumt
echo 'stream { server { listen 1936; } }' > "$(glive_old_stream_file)"; : > "$OUT"; FAILS=0; ( glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: alter RTMPS-Block'; t $(( $? == 0 )) "check: alter Block fällt auf"
: > "$LOG"; ( glive_install ) >/dev/null 2>&1; [ ! -e "$(glive_old_stream_file)" ] && has "$LOG" '^svc reload nginx'; t $(( $? == 0 )) "update entfernt den alten Block und lädt das Haupt-nginx neu"

# ---- vorstart (das erzeugte Skript)
DB=$GLIVE_DATA/data/owncast.db
keys() { python3 -I -c 'import sqlite3,sys; print(sqlite3.connect(sys.argv[1]).execute("select count(*) from datastore where key=?",("stream_keys",)).fetchone()[0])' "$DB"; }
mkdir -p "$GLIVE_RUN"; echo 9999999999 > "$GLIVE_RUN/offen"
[ "$(keys)" = 1 ]; t $(( $? == 0 )) "vorher: Schlüssel in der Datenbank"
"$GLIVE_HELPER" vorstart >/dev/null 2>&1; t $(( $? == 0 )) "vorstart: ok"
[ "$(keys)" = 0 ] && [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "vorstart: alle Schlüssel gelöscht, Fenster zu"
setkey() { python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("pragma journal_mode=wal"); c.execute("insert or replace into datastore values (?,?)",("stream_keys",sys.argv[2].encode())); c.commit()' "$DB" "$1"; }
MARK=GEHEIMERSCHLUESSEL0123456789abcdefXYZ; setkey "$MARK"; mkdir -p "$GLIVE_DATA/data/backup"; cp "$DB" "$GLIVE_DATA/data/backup/owncast.db.gz"
grep -aqF "$MARK" "$DB" "$DB"-wal 2>/dev/null || cat "$DB" "$DB"-wal 2>/dev/null | grep -aqF "$MARK"; t $(( $? == 0 )) "Vorprüfung: Schlüssel steht in der Datenbank"
"$GLIVE_HELPER" vorstart >/dev/null 2>&1
! cat "$DB" "$DB"-wal 2>/dev/null | grep -aqF "$MARK"; t $(( $? == 0 )) "vorstart: Schlüssel auch nicht mehr in freien Seiten oder im WAL (secure_delete)"
[ -z "$(ls -A "$GLIVE_DATA/data/backup")" ]; t $(( $? == 0 )) "vorstart: Owncasts eigene Datenbank-Kopien weg"
setkey "$MARK"; ( W=$T/bk2; mkdir -p "$W"; GHOSTLIVE_BACKUP_FEHLER=0; . "$GLIVE_HOOK"; [ "$GHOSTLIVE_BACKUP_FEHLER" = 0 ] && [ -s "$W/ghostlive.db" ] && ! grep -aqF "$MARK" "$W/ghostlive.db" ); t $(( $? == 0 )) "Backup: Schlüssel auch nicht in freien Seiten (secure_delete + VACUUM)"
ls "$GLIVE_DATA"/.sicherung-* >/dev/null 2>&1; t $(( $? != 0 )) "Backup: Zwischenordner wieder weg"
cp "$DB" "$T/db.gut"
python3 -I -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("update datastore set value=? where key=?",(b"0.0.0.0","rtmp_bind_address")); c.commit()' "$DB"
"$GLIVE_HELPER" vorstart >/dev/null 2>&1; t $(( $? != 0 )) "vorstart: Werksdatenbank (RTMP 0.0.0.0) startet nie"
mv "$DB" "$T/db.weg"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1; t $(( $? != 0 )) "vorstart: ohne Datenbank kein Start"
cp "$T/db.gut" "$DB"; : > "$GLIVE_AUS"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1; t $(( $? != 0 )) "vorstart: nach Not-Stopp kein Start"; rm -f "${GLIVE_AUS:?}"

# ---- Sendefenster
: > "$OUT"; : > "$LOG"; : > "$T/tty"; touch "$T/active"
( glive_has_tty() { false; }; glive_senden an ) >/dev/null 2>&1; t $(( $? != 0 )) "senden an ohne Terminal: abgelehnt"
[ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "… kein Fenster"
glive_has_tty() { true; }
echo "AKTIV='1'" > "$GLIVE_LOCKDOWN"; ( glive_senden an ) >/dev/null 2>&1; t $(( $? != 0 )) "senden an im Lockdown: abgelehnt"; rm -f "${GLIVE_LOCKDOWN:?}"
: > "$GLIVE_AUS"; ( glive_senden an ) >/dev/null 2>&1; t $(( $? != 0 )) "senden an nach Not-Stopp: abgelehnt"; rm -f "${GLIVE_AUS:?}"
mv "$S" "$T/s.weg"; ( glive_senden an ) >/dev/null 2>&1; t $(( $? != 0 )) "senden an ohne RTMPS: abgelehnt"; mv "$T/s.weg" "$S"
: > "$LOG"; : > "$OUT"; ( glive_senden an ) > "$T/stdout" 2>&1; t $(( $? == 0 )) "senden an ($(tail -n 2 "$OUT"))"
KEY=$(awk '/Stream-Key/ {print $NF}' "$T/tty")
[[ "$KEY" =~ ^[A-Za-z0-9]{40}$ ]]; t $(( $? == 0 )) "Einmal-Schlüssel mit 40 Zeichen auf dem Terminal"
hasf "$T/tty" 'rtmps://live.example.org:1936/live'; t $(( $? == 0 )) "Terminal: OBS-Adresse"
! grep -qF "$KEY" "$T/stdout" "$OUT" && ! sed 's/ :: .*//' "$LOG" | grep -qF "$KEY" && ! grep -rqF "$KEY" "$GLIVE_RUN" "$CONF_DIR" "$GLIVE_UNIT_DIR"; t $(( $? == 0 )) "Schlüssel sonst nirgends (Bildschirm, argv, Dateien)"
hasf "$T/api/keys" "$KEY"; t $(( $? == 0 )) "genau dieser Schlüssel ist gesetzt"
now=$(date +%s); U_=$(glive_until); [ "$U_" -gt $((now + 7100)) ] && [ "$U_" -le $((now + 7200)) ] && [ "$(stat -c %a "$GLIVE_RUN/offen")" = 644 ]; t $(( $? == 0 )) "Merkdatei: Vorgabe 2 h, für nginx lesbar"
[ "$(cat "$GLIVE_RUN/sender")" = 1000 ] && f_=$(cat "$GLIVE_RUN/frist") && [ "$f_" -gt 8100 ] && [ "$f_" -le 8200 ]; t $(( $? == 0 )) "Stempel: Öffnen und monotone Frist"
for h in 4 8 12; do
    ( glive_senden an "$h" ) >/dev/null 2>&1; now=$(date +%s); U_=$(glive_until); [ "$U_" -gt $((now + h * 3600 - 100)) ] && [ "$U_" -le $((now + h * 3600)) ]; t $(( $? == 0 )) "senden an $h"
done
: > "$OUT"; ( glive_senden an unbegrenzt ) >/dev/null 2>&1; [ "$(glive_until)" = unbegrenzt ] && glive_window_open && [ ! -e "$GLIVE_RUN/frist" ] && hasf "$T/tty" 'Sendefenster unbegrenzt'; t $(( $? == 0 )) "senden an unbegrenzt (Terminal)"
: > "$OUT"; ( glive_senden ) >/dev/null 2>&1; has "$OUT" '^OK Sendefenster offen \(unbegrenzt\)'; t $(( $? == 0 )) "senden: Zustand unbegrenzt"
for h in 1 6 13 24 0 x '2;id'; do : > "$LOG"; ( glive_senden an "$h" ) >/dev/null 2>&1; r=$?; (( r != 0 )) && ! has "$LOG" 'streamkeys'; t $(( $? == 0 )) "senden an $h: abgelehnt"; done
( ARGS=(senden an 2 4); cmd_ghostlive ) >/dev/null 2>&1; t $(( $? != 0 )) "senden: zu viele Angaben"
( ARGS=(senden aus 4); cmd_ghostlive ) >/dev/null 2>&1; t $(( $? != 0 )) "senden aus mit Dauer: abgelehnt"
( ARGS=(senden an 8); cmd_ghostlive ) >/dev/null 2>&1; now=$(date +%s); [ "$(glive_until)" -gt $((now + 28700)) ]; t $(( $? == 0 )) "Befehl reicht die Dauer durch"
P_R=$(grep -n '^systemctl restart ghostnode-ghostlive' "$LOG" | head -1 | cut -d: -f1); P_K=$(grep -n ':: POST /api/admin/config/streamkeys' "$LOG" | head -1 | cut -d: -f1)
[ -n "$P_R" ] && [ "$P_R" -lt "$P_K" ]; t $(( $? == 0 )) "altes Fenster endet zuerst (Neustart), dann neuer Schlüssel"
( glive_senden bla ) >/dev/null 2>&1; t $(( $? != 0 )) "senden: unbekannter Unterbefehl"
: > "$LOG"; ( glive_senden aus ) >/dev/null 2>&1
[ ! -e "$GLIVE_RUN/offen" ] && has "$LOG" '^systemctl restart ghostnode-ghostlive'; t $(( $? == 0 )) "senden aus: 404 und Neustart (trennt sicher)"
: > "$LOG"; echo 1 > "$GLIVE_RUN/offen"; touch "$T/restartfail"; ( glive_zu ) >/dev/null 2>&1; has "$LOG" '^systemctl stop ghostnode-ghostlive' && [ ! -e "$T/active" ]; t $(( $? == 0 )) "Neustart scheitert: Dienst wird angehalten"
rm -f "${T:?}/restartfail"; touch "$T/active"

# ---- Wächter (erzeugtes Skript)
wache() { : > "$LOG"; "$GLIVE_HELPER" wache >/dev/null 2>&1; }
restarted() { has "$LOG" '^systemctl restart ghostnode-ghostlive'; }
open() { mkdir -p "$GLIVE_RUN"; echo $(($(date +%s) + ${1:-3600})) > "$GLIVE_RUN/offen"; touch "$T/active"; }
# ---- Wächter fällt aus: eigenes Skript (Ausfallschutz), nur das Lebenszeichen zählt, monotone Zeit
TM=$GLIVE_TOTMANN; TS=$GLIVE_UNIT_DIR/ghostnode-ghostlive-totmann
[ "$(grep -c '^RuntimeMaxSec=' "$U")" = 1 ] && has "$U" '^RuntimeMaxSec=13h$' && has "$U" '^Restart=always$'; t $(( $? == 0 )) "Unit: letzte Grenze 13 h (über dem längsten Fenster)"
[ -x "$TM" ] && [ "$(stat -c %a "$TM")" = 700 ] && bash -n "$TM" && ! grep -qE 'php|runuser|curl|ghostlive-wache|ghostlive\.env' <(grep -v '^#' "$TM"); t $(( $? == 0 )) "Ausfallschutz: eigenes Skript ohne Webseite, PHP und Wächter"
has "$TS.service" "^ExecStart=$TM$" && has "$TS.timer" '^OnUnitInactiveSec=60s$' && has "$TS.timer" '^OnBootSec=' && ! has "$TS.timer" 'OnCalendar'; t $(( $? == 0 )) "Ausfallschutz: eigener Zeitgeber, monoton"
up() { echo "$1.00 0" > "$T/uptime"; }
tot() { : > "$LOG"; "$TM" >/dev/null 2>&1; }
up 1000; rm -f "${GLIVE_RUN:?}/puls"; touch "$T/active"; glive_oeffnen $(($(date +%s) + 3600))
tot; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "frisch geöffnet, Wächter noch nicht gelaufen: bleibt"
up 1300; tot; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "5 min nach dem Öffnen: noch offen"
up 1301; tot; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "Wächter tot: nach 5 min Fenster zu und Neustart"
up 2000; touch "$T/active"; "$GLIVE_HELPER" wache >/dev/null 2>&1; [ "$(cat "$GLIVE_RUN/puls")" = 2000 ]; t $(( $? == 0 )) "Wächter schreibt sein Lebenszeichen"
glive_oeffnen unbegrenzt; setkey "$MARK"; up 2200; tot; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "unbegrenzt mit Lebenszeichen: bleibt"
up 2400; tot; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "unbegrenzt, Wächter tot: zu"
up 3000; echo 3000 > "$GLIVE_RUN/puls"; glive_oeffnen unbegrenzt; up 50; tot; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Stempel aus der Zukunft (nach Neustart): zählt nicht"
glive_oeffnen unbegrenzt; rm -f "${GLIVE_RUN:?}/puls" "${GLIVE_RUN:?}/sender"; up 4000; touch "$T/restartfail" "$T/active"; tot; [ ! -e "$GLIVE_RUN/offen" ] && has "$LOG" '^systemctl stop ghostnode-ghostlive' && [ ! -e "$T/active" ]; t $(( $? == 0 )) "kein Stempel: zu; Neustart scheitert: Dienst angehalten"
rm -f "${T:?}/restartfail"; touch "$T/active"; rm -f "${GLIVE_RUN:?}/offen"; tot; ! restarted; t $(( $? == 0 )) "ohne Fenster tut der Ausfallschutz nichts"
# die Unit-Zeile selbst: vorstart nach dem Neustart löscht die Schlüssel
glive_oeffnen unbegrenzt; setkey "$MARK"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1; [ ! -e "$GLIVE_RUN/offen" ] && [ "$(keys)" = 0 ]; t $(( $? == 0 )) "Neustart (vorstart): Fenster zu, Schlüssel weg"
up 1000; touch "$T/active"

# ---- Ohne Sender: nach 60 min zu (jedes Fenster), kurze Abrisse schaden nicht
rm -f "${T:?}/api/online"; echo 0 > "$T/api/kbit"
up 1000; glive_oeffnen unbegrenzt
up 4599; wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "ohne Sender 59 min: offen"
up 4600; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "ohne Sender 60 min: zu (auch unbegrenzt)"
up 1000; glive_oeffnen unbegrenzt; up 4000; touch "$T/api/online"; wache; rm -f "${T:?}/api/online"; up 7500; wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "Abriss nach langer Sendung: die 60 min zählen ab dem letzten Bild"
up 7601; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "… danach zu"
up 1000; glive_oeffnen $(($(date +%s) + 40000))
touch "$T/api-weg"; up 2000; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Schnittstelle kurz weg: Fenster bleibt"
up 4700; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "eine Stunde nicht abfragbar: zu"; rm -f "${T:?}/api-weg"
rm -f "${GLIVE_RUN:?}/sender"; touch "$T/active"; open 40000; up 9000; wache; [ -e "$GLIVE_RUN/offen" ] && [ "$(cat "$GLIVE_RUN/sender")" = 9000 ]; t $(( $? == 0 )) "Fenster aus altem Stand ohne Stempel: die Zählung beginnt jetzt"
# monotone Frist: eine zurückgestellte Uhr verlängert nichts
up 1000; glive_oeffnen $(($(date +%s) + 7200)); echo 9999999999 > "$GLIVE_RUN/offen"; up 8300; touch "$T/api/online"; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "Uhr zurück: die monotone Frist schließt trotzdem"
rm -f "${T:?}/api/online" "${GLIVE_RUN:?}/sender" "${GLIVE_RUN:?}/frist"; up 1000; touch "$T/active"

open; touch "$T/api/online"; echo 4500 > "$T/api/kbit"; wache; ! restarted && [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Wächter: normale Sendung läuft weiter"
echo 7900 > "$T/api/kbit"; wache; ! restarted && [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Wächter: 7900 kbit/s laufen weiter"
echo 9000 > "$T/api/kbit"; wache; restarted && [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Wächter: über 8000 kbit/s getrennt"
open; rm -f "${T:?}/api/online"; echo 9000 > "$T/api/kbit"; wache; restarted; t $(( $? == 0 )) "Wächter: Bitrate zählt auch, solange Owncast noch nicht „online“ meldet"
echo 2500 > "$T/api/kbit"; open -5; wache; restarted && [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Wächter: abgelaufenes Fenster (auch ohne „online“)"
open; echo "AKTIV='1'" > "$GLIVE_LOCKDOWN"; wache; restarted && [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Wächter: Lockdown schließt das Fenster"; rm -f "${GLIVE_LOCKDOWN:?}"
rm -f "${GLIVE_RUN:?}/offen"; touch "$T/active" "$T/api/online"; wache; restarted; t $(( $? == 0 )) "Wächter: Sendung ohne Fenster wird getrennt"
touch "$T/active"; rm -f "${T:?}/api/online"; wache; ! restarted; t $(( $? == 0 )) "Wächter: Ruhe ohne Fenster"
open; touch "$T/ractive"; : > "$GLIVE_AUS"; wache; [ ! -e "$T/active" ] && [ ! -e "$T/ractive" ] && [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Wächter: Not-Stopp hält den Dienst an"; rm -f "${GLIVE_AUS:?}"

# ---- Wunsch der Webseite (live.php): root entscheidet, die Webseite (php-Attrappe) sagt ja/nein/Fehler
WID=0123456789abcdef
wunsch() { mkdir -p "$GLIVE_RUN/web"; printf '%s\n' "$1" > "$GLIVE_RUN/web/soll"; wache; }
erg() { cat "$GLIVE_RUN/web-ergebnis" 2>/dev/null; }
rm -f "${GLIVE_RUN:?}/offen" "${T:?}/php_rc" "${T:?}/api/online"; touch "$T/active"
"$GLIVE_HELPER" vorstart >/dev/null 2>&1; [ -d "$GLIVE_RUN/web" ] && [ "$(stat -c %a "$GLIVE_RUN/web")" = 730 ]; t $(( $? == 0 )) "Ablage der Webseite: 0730"
wunsch "auf $WID $(($(date +%s) + 3600))"
[ "$(cat "$GLIVE_RUN/web-id" 2>/dev/null)" = "$WID" ] && [ -n "$(glive_until)" ] && [ "$(erg)" = "$WID offen" ] && [ ! -e "$GLIVE_RUN/web/soll" ] && restarted; t $(( $? == 0 )) "Wunsch auf: Neustart, Fenster offen, Antwort"
hasf "$LOG" "pruefen $WID merkmale"; t $(( $? == 0 )) "… vorher bei der Webseite geprüft"
wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "erlaubtes Fenster bleibt"
echo 1 > "$T/php_rc"; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "ein Fehler bei der Prüfung: noch offen"
wache; [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/web-id" ] && restarted; t $(( $? == 0 )) "zweiter Fehler in Folge: geschlossen"
rm -f "${T:?}/php_rc"; wunsch "auf $WID $(($(date +%s) + 3600))"; echo 3 > "$T/php_rc"; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "Rechteentzug: sofort beim nächsten Lauf zu"
: > "$LOG"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ ! -e "$GLIVE_RUN/offen" ] && [ "$(erg)" = "$WID abgelehnt" ] && ! restarted; t $(( $? == 0 )) "nicht erlaubt: abgelehnt, ohne Neustart"
rm -f "${T:?}/php_rc"; wunsch "auf $WID $(($(date +%s) + 999999))"; u=$(glive_until); [ "$u" -le $(($(date +%s) + 43200)) ] && [ "$u" -gt $(($(date +%s) + 43100)) ]; t $(( $? == 0 )) "Dauer höchstens 12 h, egal was gewünscht ist"
# „unbegrenzt“ nur mit Bestätigung der Prüfung, bei jedem Lauf
wunsch "zu $WID 0"; touch "$T/api/online"
wunsch "auf $WID unbegrenzt"; u=$(glive_until); [ "$u" != unbegrenzt ] && [ "$u" -le $(($(date +%s) + 43200)) ] && [ "$u" -gt $(($(date +%s) + 43100)) ] && [ "$(erg)" = "$WID offen" ]; t $(( $? == 0 )) "gefälschter Wunsch „unbegrenzt“: höchstens 12 h"
wunsch "zu $WID 0"; touch "$T/php_ub"
wunsch "auf $WID unbegrenzt"; [ "$(glive_until)" = unbegrenzt ] && [ "$(erg)" = "$WID offen" ]; t $(( $? == 0 )) "bestätigt: unbegrenzt"
touch "$T/api/online"; up 900000; wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "unbegrenzt: läuft nach Tagen weiter"
echo 1 > "$T/php_rc"; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "unbegrenzt: ein Fehler zählt erst beim zweiten Mal"
rm -f "${T:?}/php_rc"; wache; rm -f "${T:?}/php_ub"; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "Bestätigung fällt weg: sofort zu"
touch "$T/php_ub"; wunsch "auf $WID unbegrenzt"; echo 3 > "$T/php_rc"; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "unbegrenzt: Sperre/Entzug schließt wie sonst"
rm -f "${T:?}/php_rc"; wunsch "auf $WID unbegrenzt"; echo "AKTIV='1'" > "$GLIVE_LOCKDOWN"; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "unbegrenzt: Lockdown schließt"; rm -f "${GLIVE_LOCKDOWN:?}"
wunsch "auf $WID unbegrenzt"; echo 3 > "$T/stopp_rc"; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "unbegrenzt: Not-Stopp der Zentrale schließt"; rm -f "${T:?}/stopp_rc"
wunsch "auf $WID unbegrenzt"; echo 9000 > "$T/api/kbit"; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "unbegrenzt: Bitrate zählt"; echo 0 > "$T/api/kbit"
# ohne Sender: die Webseite erfährt den Grund
touch "$T/active"; up 1000; wunsch "auf $WID unbegrenzt"; rm -f "${T:?}/api/online"; up 4600; wache; [ "$(erg)" = "$WID leer" ] && [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "ohne Sender: zu, die Webseite erfährt „leer“"
rm -f "${T:?}/php_ub"; up 1000; touch "$T/active"
wunsch "auf $WID $(($(date +%s) + 3600))"
wunsch "zu fedcba9876543210 0"; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "„zu“ für ein anderes Fenster ändert nichts"
wunsch "zu $WID 0"; [ ! -e "$GLIVE_RUN/offen" ] && restarted && [ "$(erg)" = "$WID zu" ]; t $(( $? == 0 )) "Wunsch zu: geschlossen"
open; : > "$LOG"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ "$(erg)" = "$WID abgelehnt" ] && [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "Fenster aus dem Terminal hat Vorrang"
rm -f "${GLIVE_RUN:?}/offen"; echo "AKTIV='1'" > "$GLIVE_LOCKDOWN"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ ! -e "$GLIVE_RUN/offen" ] && [ "$(erg)" = "$WID abgelehnt" ]; t $(( $? == 0 )) "Lockdown: abgelehnt"; rm -f "${GLIVE_LOCKDOWN:?}"
rm -f "${GLIVE_RUN:?}/web-ergebnis"; for bad in "auf $WID" "auf XYZ 1" "rm -rf / 1" "auf $WID 99999999999999"; do wunsch "$bad"; done
[ ! -e "$GLIVE_RUN/offen" ] && [ -z "$(erg)" ] && [ ! -e "$GLIVE_RUN/web/soll" ]; t $(( $? == 0 )) "Unsinn in der Ablage: verworfen"
echo "auf $WID 9999999999" > "$T/fremd"; ln -s "$T/fremd" "$GLIVE_RUN/web/soll"; wache; [ ! -e "$GLIVE_RUN/offen" ] && [ ! -L "$GLIVE_RUN/web/soll" ] && [ -f "$T/fremd" ]; t $(( $? == 0 )) "Verknüpfung in der Ablage wird nie gelesen"
rm -f "${T:?}/active"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ ! -e "$GLIVE_RUN/offen" ] && [ "$(erg)" = "$WID abgelehnt" ]; t $(( $? == 0 )) "Dienst aus: abgelehnt"; touch "$T/active"
: > "$GLIVE_AUS"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/web/soll" ]; t $(( $? == 0 )) "Not-Stopp: Wunsch verworfen"; rm -f "${GLIVE_AUS:?}"; touch "$T/active"
has "$GLIVE_HELPER" 'GLIVE_APP=www-data' && has "$GLIVE_HELPER" 'GLIVE_TOOL=.*/tools/ghostlive\.php'; t $(( $? == 0 )) "Wächter kennt Web-Benutzer und Prüfprogramm"
( glive_nginx_conf live.example.org 1 ) > "$T/cors.conf"; has "$T/cors.conf" 'add_header Access-Control-Allow-Origin "\*" always;' && [ "$(grep -c 'proxy_hide_header Access-Control-Allow-Origin;' "$T/cors.conf")" = 3 ]; t $(( $? == 0 )) "nginx: Player der Webseite darf HLS laden"

# ---- Fester Schlüssel (nur ihr Konto bzw. root)
FN=$GLIVE_RUN/web/fest-neu; RID=00112233445566aa
fw() { mkdir -p "$GLIVE_RUN/web"; printf '%s\n' "$1" > "$GLIVE_RUN/web/fest-soll"; wache; }
ferg() { cat "$GLIVE_RUN/fest-ergebnis" 2>/dev/null; }
fkey() { awk '{print $3}' "$GLIVE_FEST" 2>/dev/null; }
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/sender"; up 1000; touch "$T/active"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1
echo 3 > "$T/fest_rc"; fw "neu $RID"; [ ! -e "$GLIVE_FEST" ] && [ ! -e "$FN" ] && [ "$(ferg)" = "$RID abgelehnt" ]; t $(( $? == 0 )) "nicht ihr Wunsch: kein Schlüssel"
echo 1 > "$T/fest_rc"; fw "neu $RID"; [ ! -e "$GLIVE_FEST" ] && [ "$(ferg)" = "$RID fehler" ]; t $(( $? == 0 )) "Prüfung gestört: kein Schlüssel"; rm -f "${T:?}/fest_rc"
touch "$T/php_leer"; fw "neu $RID"; [ ! -e "$GLIVE_FEST" ]; t $(( $? == 0 )) "Rückgabe 0 ohne das feste Wort: kein Schlüssel"; rm -f "${T:?}/php_leer"
for bad in "neu" "neu XYZ" "neu $RID; id" "zeig $RID"; do fw "$bad"; done; [ ! -e "$GLIVE_FEST" ] && [ ! -e "$GLIVE_RUN/web/fest-soll" ]; t $(( $? == 0 )) "Unsinn in der Ablage: verworfen"
echo "fremd" > "$T/opfer"; ln -sf "$T/opfer" "$FN"; fw "neu $RID"; K1=$(fkey)
[[ "$K1" =~ ^[A-Za-z0-9]{48}$ ]] && [ "$(stat -c %a "$GLIVE_FEST")" = 600 ] && [ "$(stat -c %a "$(dirname "$GLIVE_FEST")")" = 700 ] && [ "$(ferg)" = "$RID neu" ]; t $(( $? == 0 )) "erzeugt: 48 Zeichen, 0600, nur root"
[ "$(cat "$T/opfer")" = fremd ] && [ ! -L "$FN" ] && [ "$(cat "$FN")" = "$RID $K1" ] && [ "$(stat -c %a:%G "$FN")" = 640:www-data ]; t $(( $? == 0 )) "Übergabe: 0640 root:Web, untergeschobene Verknüpfung nie verfolgt"
case "$GLIVE_FEST" in "$CONF_DIR"/*) t 0 "Ablage außerhalb der gesicherten Einstellungen" ;; *) t 1 "" ;; esac
[ "$(cat "$GLIVE_RUN/fest-stand")" -gt 0 ] && [ "$(stat -c %a "$GLIVE_RUN/fest-stand")" = 644 ] && ! grep -qF "$K1" "$GLIVE_RUN/fest-stand" "$GLIVE_RUN/fest-ergebnis"; t $(( $? == 0 )) "Stand für die Webseite ohne Schlüssel"
! hasf "$T/api/keys" "$K1"; t $(( $? == 0 )) "ohne Sendefenster nicht in Owncast"
up 1299; wache; [ -e "$FN" ]; t $(( $? == 0 )) "Übergabe liegt kurz bereit"
up 1300; wache; [ ! -e "$FN" ] && [ "$(fkey)" = "$K1" ]; t $(( $? == 0 )) "nicht abgeholt: nach 5 min gelöscht, Schlüssel bleibt"
# nur in ihrem Fenster
up 2000; wunsch "auf $WID $(($(date +%s) + 3600))"; ! hasf "$T/api/keys" "$K1" && [ ! -e "$GLIVE_RUN/fest-aktiv" ]; t $(( $? == 0 )) "Fenster einer anderen Person: fester Schlüssel nie"
wunsch "zu $WID 0"; echo 7 > "$T/php_own"; echo 1 > "$T/fest_own"; rm -f "${GLIVE_RUN:?}/fest-stempel"
wunsch "auf $WID $(($(date +%s) + 3600))"; ! hasf "$T/api/keys" "$K1"; t $(( $? == 0 )) "Schlüssel eines früheren Kontos (andere ID): nicht gesetzt"
wunsch "zu $WID 0"; echo 1 > "$T/php_own"; : > "$LOG"; wunsch "auf $WID $(($(date +%s) + 3600))"
hasf "$T/api/keys" "$K1" && [ -e "$GLIVE_RUN/fest-aktiv" ] && [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "ihr Fenster: fester Schlüssel gilt von selbst"
! sed 's/ :: .*//' "$LOG" | grep -qF "$K1" && ! grep -rqF "$K1" "$GLIVE_RUN" "$CONF_DIR" "$GLIVE_UNIT_DIR" "$OUT"; t $(( $? == 0 )) "Schlüssel in keinem argv, Protokoll oder Ordner"
wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "bei jedem Lauf geprüft: bleibt"
rm -f "${T:?}/php_own"; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted && [ ! -e "$GLIVE_RUN/fest-aktiv" ]; t $(( $? == 0 )) "Konto gilt nicht mehr als Besitzerin: zu"
echo 1 > "$T/php_own"
# Neustart: aus Owncast weg, in der Ablage gleich
wunsch "auf $WID $(($(date +%s) + 3600))"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1; [ "$(keys)" = 0 ] && [ ! -e "$GLIVE_RUN/fest-aktiv" ] && [ "$(fkey)" = "$K1" ]; t $(( $? == 0 )) "Neustart: aus Owncast gelöscht, gespeichert bleibt er"
( glive_install ) >/dev/null 2>&1; [ "$(fkey)" = "$K1" ]; t $(( $? == 0 )) "Update: bleibt gleich"
( glive_hook_text ) > "$T/hook"; ! grep -q 'fest' "$T/hook"; t $(( $? == 0 )) "Backup-Haken fasst ihn nicht an"
# erneuern während ihres Fensters
touch "$T/active"; up 3000; wunsch "auf $WID $(($(date +%s) + 3600))"; : > "$LOG"; fw "neu $RID"; K2=$(fkey)
[ -n "$K2" ] && [ "$K2" != "$K1" ] && [ ! -e "$GLIVE_RUN/offen" ] && restarted && [ "$(erg)" = "$WID zu" ] && [ "$(cat "$FN")" = "$RID $K2" ]; t $(( $? == 0 )) "erneuern: alter sofort ungültig, Fenster zu"
wunsch "auf $WID $(($(date +%s) + 3600))"; hasf "$T/api/keys" "$K2" && ! hasf "$T/api/keys" "$K1"; t $(( $? == 0 )) "danach gilt nur der neue"
up 3050; fw "neu $RID"; [ "$(fkey)" = "$K2" ] && [ "$(ferg)" = "$RID zuschnell" ] && [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "höchstens eine Erneuerung je Minute"
# Fenster zu, Not-Stopp, Lockdown: verschwindet wie jeder andere
: > "$LOG"; wunsch "zu $WID 0"; restarted && [ ! -e "$GLIVE_RUN/fest-aktiv" ]; t $(( $? == 0 )) "schließen: Neustart (vorstart löscht alle Schlüssel)"
wunsch "auf $WID $(($(date +%s) + 3600))"; echo "AKTIV='1'" > "$GLIVE_LOCKDOWN"; wache; [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/fest-aktiv" ]; t $(( $? == 0 )) "Lockdown: zu"; rm -f "${GLIVE_LOCKDOWN:?}"
: > "$GLIVE_AUS"; fw "weg $RID"; [ ! -e "$GLIVE_FEST" ] && [ "$(ferg)" = "$RID weg" ] && [ ! -e "$GLIVE_RUN/fest-stand" ] && [ ! -e "$FN" ]; t $(( $? == 0 )) "löschen geht auch bei Not-Stopp"; rm -f "${GLIVE_AUS:?}"; touch "$T/active"
rm -f "${T:?}/php_own" "${T:?}/fest_own"
# Terminal
: > "$T/tty"; : > "$OUT"; : > "$LOG"; ( glive_schluessel neu ) >"$T/stdout" 2>&1; K3=$(fkey)
[[ "$K3" =~ ^[A-Za-z0-9]{48}$ ]] && hasf "$T/tty" "$K3" && ! grep -qF "$K3" "$T/stdout" "$OUT" "$LOG"; t $(( $? == 0 )) "schluessel neu: nur auf dem Terminal"
: > "$OUT"; ( glive_schluessel status ) >/dev/null 2>&1; has "$OUT" '^OK Fester Schlüssel eingerichtet am' && ! grep -qF "$K3" "$OUT"; t $(( $? == 0 )) "schluessel status: ohne Schlüssel"
( glive_has_tty() { false; }; glive_schluessel neu ) >/dev/null 2>&1; [ $? != 0 ] && [ "$(fkey)" = "$K3" ]; t $(( $? == 0 )) "ohne Terminal keine Erneuerung"
touch "$T/ractive"; : > "$T/tty"; ( glive_senden an 4 ) >/dev/null 2>&1; hasf "$T/api/keys" "$K3" && ! hasf "$T/tty" "$K3" && hasf "$T/tty" 'fester Schlüssel' && [ -e "$GLIVE_RUN/fest-aktiv" ]; t $(( $? == 0 )) "senden an (root): fester Schlüssel gilt, wird nicht gezeigt"
( glive_schluessel loeschen ) >/dev/null 2>&1; [ $? != 0 ] && [ -e "$GLIVE_FEST" ] && [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "offenes Fenster: löschen nur mit --ja"
( ARGS=(schluessel loeschen --ja); cmd_ghostlive ) >/dev/null 2>&1; [ ! -e "$GLIVE_FEST" ] && [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "mit --ja: gelöscht, Fenster zu"
( ARGS=(schluessel zeigen); cmd_ghostlive ) >/dev/null 2>&1; t $(( $? != 0 )) "schluessel: unbekannter Unterbefehl"
( glive_schluessel neu ) >/dev/null 2>&1

# ---- Prüf-Auflagen: je Punkt mit Gegenprobe
DF=$GLIVE_DROPIN_DIR/unbegrenzt.conf
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/sender" "${T:?}/php_own" "${T:?}/php_ub"; up 1000; touch "$T/active" "$T/ractive"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1
# M2: 7 Tage nur für ein bestätigt unbegrenztes Fenster, VOR dem öffnenden Neustart
pos() { grep -n "$1" "$LOG" | head -1 | cut -d: -f1; }
wunsch "auf $WID unbegrenzt"; [ ! -e "$DF" ]; t $(( $? == 0 )) "M2 unbestätigtes „unbegrenzt“: keine 7 Tage"
wunsch "zu $WID 0"; touch "$T/php_ub"; wunsch "auf $WID unbegrenzt"
has "$DF" '^RuntimeMaxSec=7d$' && has "$DF" '^\[Service\]$' && [ "$(stat -c %a "$DF")" = 644 ] && [ "$(pos '^systemctl daemon-reload')" -lt "$(pos '^systemctl restart ghostnode-ghostlive$')" ]; t $(( $? == 0 )) "M2 bestätigt: Drop-in 7d, neu geladen vor dem Neustart"
rm -f "${T:?}/php_ub"; wunsch "zu $WID 0"; [ ! -e "$DF" ]; t $(( $? == 0 )) "M2 Fensterende entfernt das Drop-in"
: > "$T/tty"; ( glive_senden an unbegrenzt ) >/dev/null 2>&1; [ -e "$DF" ]; t $(( $? == 0 )) "M2 senden an unbegrenzt: 7 Tage"
( glive_senden an 12 ) >/dev/null 2>&1; [ ! -e "$DF" ] && [ "$(glive_until)" != unbegrenzt ]; t $(( $? == 0 )) "M2 normales Fenster danach: wieder 13 h"
( glive_senden aus ) >/dev/null 2>&1
# M3: „nicht abfragbar“ ist nicht „kein Sender“
up 1000; glive_oeffnen unbegrenzt; touch "$T/api-weg"; echo 'ESTAB 0 0 127.0.0.1:1935 127.0.0.1:50000' > "$T/ss1935"
up 9000; wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted && [ "$(cat "$GLIVE_RUN/sender")" = 9000 ] && [ -e "$GLIVE_RUN/api-fehler" ]; t $(( $? == 0 )) "M3 Schnittstelle weg, Sender verbunden: bleibt, eigene Meldung"
touch "$T/ss_weg"; up 20000; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "M3 auch ss nicht abfragbar: bleibt"; rm -f "${T:?}/ss_weg"
rm -f "${T:?}/ss1935"; up 23601; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "M3 Gegenprobe: keine Verbindung: nach 60 min zu"
up 1000; glive_oeffnen unbegrenzt; rm -f "${T:?}/api-weg"; rm -f "${T:?}/api/online"; echo 'ESTAB 0 0 127.0.0.1:1935 127.0.0.1:50000' > "$T/ss1935"; up 4601; wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "M3 Schnittstelle sagt „offline“: die gilt"
rm -f "${T:?}/ss1935"; up 1000; touch "$T/active"
# M4: eine gemeinsame Sperre; Not-Stopp und „senden aus“ blockieren nie; alter Schlüssel im Fenster
( flock 9; sleep 8 ) 9>>"$GLIVE_RUN/.sperre" & H=$!; sleep 0.3
s0=$(date +%s); ( glive_senden aus ) >/dev/null 2>&1; r=$?; d=$(($(date +%s) - s0)); [ "$r" = 0 ] && [ "$d" -ge 6 ] && [ "$d" -le 30 ]; t $(( $? == 0 )) "M4 senden aus bei belegter Sperre: wartet, bis sie frei ist ($d s)"
kill "$H" 2>/dev/null; wait "$H" 2>/dev/null
( flock 9; sleep 2 ) 9>>"$GLIVE_RUN/.sperre" & H=$!; sleep 0.3; s0=$(date +%s); wache; [ $(($(date +%s) - s0)) -ge 1 ]; t $(( $? == 0 )) "M4 der Wächter wartet auf die Sperre"; wait "$H"
[ "$(stat -c %a "$GLIVE_RUN/.sperre")" = 600 ]; t $(( $? == 0 )) "M4 Sperrdatei nur für root"
( glive_schluessel neu ) >/dev/null 2>&1; : > "$T/tty"; ( glive_senden an 4 ) >/dev/null 2>&1; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "M4 Schlüssel passt zum Fenster: bleibt"
( glive_fest_neu 0 ) >/dev/null 2>&1; wache; [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/fest-aktiv" ] && restarted; t $(( $? == 0 )) "M4 Schlüsseldatei neuer als im Fenster: zu"
: > "$T/tty"; ( glive_senden an 4 ) >/dev/null 2>&1; rm -f "${GLIVE_FEST:?}"; wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "M4 Schlüsseldatei weg: zu"
# N1: Reste ohne „offen“, führende Null
echo "$WID" > "$GLIVE_RUN/web-id"; touch "$T/active"; wache; [ ! -e "$GLIVE_RUN/web-id" ] && restarted; t $(( $? == 0 )) "N1 web-id ohne offen: geschlossen"
: > "$GLIVE_RUN/fest-aktiv"; wache; [ ! -e "$GLIVE_RUN/fest-aktiv" ]; t $(( $? == 0 )) "N1 fest-aktiv ohne offen: weg"
wache; ! restarted; t $(( $? == 0 )) "N1 Gegenprobe: ohne Reste kein Neustart"
echo 0900 > "$GLIVE_RUN/sender"; [ -z "$(glive_zahl sender)" ]; t $(( $? == 0 )) "N1 führende Null ist keine Zahl (kein Oktal-Fehler)"
rm -f "${GLIVE_RUN:?}/sender"; wunsch "auf $WID 09999999999"; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "N1 Wunsch mit führender Null verworfen"
# N2: Ausfallschutz wiederholt einen gescheiterten Neustart
mv "$T/bin/systemctl" "$T/bin/systemctl.echt"; printf '#!/bin/bash\n[ -f "$T/sc_kaputt" ] && case "$1" in restart|stop) echo "systemctl $*" >> "$LOG"; exit 1 ;; esac\nexec "$T/bin/systemctl.echt" "$@"\n' > "$T/bin/systemctl"; chmod +x "$T/bin/systemctl"
glive_oeffnen unbegrenzt; rm -f "${GLIVE_RUN:?}/puls" "${GLIVE_RUN:?}/sender"; touch "$T/sc_kaputt" "$T/active"; tot
[ ! -e "$GLIVE_RUN/offen" ] && [ -e "$GLIVE_RUN/neustart-offen" ]; t $(( $? == 0 )) "N2 Neustart und Stopp scheitern: Merkdatei bleibt"
tot; restarted && [ -e "$GLIVE_RUN/neustart-offen" ]; t $(( $? == 0 )) "N2 nächster Lauf versucht es wieder"
rm -f "${T:?}/sc_kaputt"; tot; restarted && [ ! -e "$GLIVE_RUN/neustart-offen" ]; t $(( $? == 0 )) "N2 gelingt: Merkdatei weg"
tot; ! restarted; t $(( $? == 0 )) "N2 Gegenprobe: danach Ruhe"; mv -f "$T/bin/systemctl.echt" "$T/bin/systemctl"
# N3: Reste
( glive_schluessel neu ) >/dev/null 2>&1; : > "$GLIVE_RUN/.fest.AbC123"; : > "$GLIVE_FEST.neu"; wache; [ ! -e "$GLIVE_RUN/.fest.AbC123" ] && [ ! -e "$GLIVE_FEST.neu" ] && [ -f "$GLIVE_FEST" ]; t $(( $? == 0 )) "N3 Reste weg, der Schlüssel bleibt"
# M1: Not-Stopp und remove löschen die Schlüssel aus Owncasts Datenbank samt WAL und Kopien
setkey "$MARK"; mkdir -p "$GLIVE_DATA/data/backup"; cp "$DB" "$GLIVE_DATA/data/backup/kopie.db"; : > "$T/out"
( glive_stop ) >/dev/null 2>&1; [ "$(keys)" = 0 ] && ! cat "$DB" "$DB"-wal 2>/dev/null | grep -aqF "$MARK" && [ -z "$(ls -A "$GLIVE_DATA/data/backup")" ]; t $(( $? == 0 )) "M1 Not-Stopp: Schlüssel samt WAL und data/backup weg"
cp "$DB" "$T/db.m1"; echo kaputt > "$DB"; : > "$OUT"; rm -f "${GLIVE_AUS:?}"; touch "$T/active" "$T/ractive"
( set -Eeuo pipefail; glive_stop ) >/dev/null 2>&1; r=$?; [ "$r" = 0 ] && [ ! -e "$T/active" ] && [ -e "$GLIVE_AUS" ] && has "$OUT" '^WARN GhostLive: Schlüssel noch in der Datenbank'; t $(( $? == 0 )) "M1 Gegenprobe: Löschen scheitert: der Stopp gilt trotzdem"
cp "$T/db.m1" "$DB"; rm -f "$DB"-wal "$DB"-shm "${GLIVE_AUS:?}"; touch "$T/active" "$T/ractive"
up 1000

# ---- Nachprüfung A1–A5
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/zu-wunsch" "${T:?}/php_own" "${T:?}/php_ub"; up 1000; touch "$T/active" "$T/ractive"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1
nie_ohne_id() {   # beobachtet, ob je „offen“ ohne „web-id“ steht (= sähe aus wie ein Fenster aus dem Terminal)
    rm -f "${T:?}/ohne_id"; while [ -e "$T/beobachte" ]; do [ -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/web-id" ] && [ -e "$GLIVE_RUN/offen" ] && : > "$T/ohne_id"; sleep 0.05; done
}
# A1 (1): Start 8 s verzögert, dazwischen „senden aus“
touch "$T/langsam_start" "$T/beobachte"; nie_ohne_id & B=$!
mkdir -p "$GLIVE_RUN/web"; printf 'auf %s %s\n' "$WID" "$(($(date +%s) + 3600))" > "$GLIVE_RUN/web/soll"; "$GLIVE_HELPER" wache >/dev/null 2>&1 & W=$!
sleep 3; rm -f "${T:?}/langsam_start"; : > "$OUT"; ( glive_senden aus ) >/dev/null 2>&1; r=$?; wait "$W"; rm -f "${T:?}/beobachte"; wait "$B"
[ "$r" = 0 ] && has "$OUT" '^OK Sendefenster geschlossen' && [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/web-id" ] && [ "$(erg)" = "$WID zu" ] && [ ! -e "$T/ohne_id" ]; t $(( $? == 0 )) "A1 senden aus während des Starts: bleibt zu ($(erg))"
# A1 (2): Schlüssel-Anfrage 9 s verzögert
( glive_fest_neu 0 ) >/dev/null 2>&1; echo 1 > "$T/php_own"; touch "$T/active" "$T/langsam_key" "$T/beobachte"; rm -f "${GLIVE_RUN:?}/web-ergebnis"; nie_ohne_id & B=$!
printf 'auf %s %s\n' "$WID" "$(($(date +%s) + 3600))" > "$GLIVE_RUN/web/soll"; "$GLIVE_HELPER" wache >/dev/null 2>&1 & W=$!
sleep 4; : > "$OUT"; ( glive_senden aus ) >/dev/null 2>&1; r=$?; wait "$W"; rm -f "${T:?}/beobachte" "${T:?}/langsam_key"; wait "$B"
[ "$r" = 0 ] && [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/fest-aktiv" ] && [ "$(erg)" = "$WID zu" ] && [ ! -e "$T/ohne_id" ]; t $(( $? == 0 )) "A1 senden aus während des Schlüssels: nie offen ohne web-id ($(erg))"
rm -f "${T:?}/php_own" "${GLIVE_FEST:?}"
# Gegenproben: ein Wunsch NACH „senden aus“ geht wieder; ein noch unbearbeiteter davor verfällt
touch "$T/active"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ -e "$GLIVE_RUN/offen" ] && [ "$(erg)" = "$WID offen" ]; t $(( $? == 0 )) "A1 Gegenprobe: ein neuer Wunsch öffnet wieder"
printf 'auf %s %s\n' "$WID" "$(($(date +%s) + 3600))" > "$GLIVE_RUN/web/soll"; ( glive_senden aus ) >/dev/null 2>&1; [ ! -e "$GLIVE_RUN/web/soll" ]; t $(( $? == 0 )) "A1 unbearbeiteter Wunsch verfällt"
( flock 9; sleep 6 ) 9>>"$GLIVE_RUN/.sperre" & H=$!; sleep 0.3; : > "$OUT"; ( GLIVE_AUS_WARTEN=2; glive_senden aus ) >/dev/null 2>&1; r=$?; wait "$H"
[ "$r" != 0 ] && ! has "$OUT" '^OK Sendefenster geschlossen' && has "$OUT" '^FAIL Sendefenster noch nicht sicher geschlossen'; t $(( $? == 0 )) "A1 ohne Sperre nie „geschlossen“"
# A2: Dienst läuft länger als 13 h – beim Neuladen beendet ihn systemd; trotzdem Neustart
touch "$T/active" "$T/php_ub"; wunsch "auf $WID unbegrenzt"; rm -f "${T:?}/php_ub"; [ -e "$GLIVE_DROPIN_DIR/unbegrenzt.conf" ]; t $(( $? == 0 )) "A2 Ausgang: unbegrenzt mit Drop-in"
mv "$T/bin/systemctl" "$T/bin/systemctl.echt"; printf '#!/bin/bash\n[ "$1" = daemon-reload ] && [ -f "$T/alt13h" ] && rm -f "$T/active" "$T/alt13h"\n[ "$1" = restart ] && [ -f "$T/restartfail2" ] && case "$2" in ghostnode-ghostlive) echo "systemctl $*" >> "$LOG"; exit 1 ;; esac\nif [ "$1" = stop ] && [ -f "$T/restartfail2" ]; then echo "systemctl $*" >> "$LOG"; exit 1; fi\nexec "$T/bin/systemctl.echt" "$@"\n' > "$T/bin/systemctl"; chmod +x "$T/bin/systemctl"
touch "$T/alt13h"; : > "$LOG"; : > "$T/tty"; ( glive_senden an 4 ) >/dev/null 2>&1; r=$?; [ "$r" = 0 ] && restarted && [ -e "$T/active" ] && [ -e "$GLIVE_RUN/offen" ] && [ "$(glive_until)" != unbegrenzt ]; t $(( $? == 0 )) "A2 senden an 4 nach langem „unbegrenzt“: Dienst wird neu gestartet"
( glive_senden aus ) >/dev/null 2>&1; rm -f "${T:?}/active"; : > "$LOG"; ( glive_zu ) >/dev/null 2>&1; ! restarted; t $(( $? == 0 )) "A2 Gegenprobe: ein angehaltener Dienst wird nicht gestartet"
# A3: Neustart und Stopp scheitern – der Wunsch endet mit „fehler“, kein Fenster
touch "$T/active" "$T/restartfail2"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ "$(erg)" = "$WID fehler" ] && [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$GLIVE_RUN/web-id" ]; t $(( $? == 0 )) "A3 Neustart scheitert: „fehler“, nichts offen ($(erg))"
rm -f "${T:?}/restartfail2" "${GLIVE_RUN:?}/neustart-offen"; mv -f "$T/bin/systemctl.echt" "$T/bin/systemctl"
wunsch "auf $WID $(($(date +%s) + 3600))"; [ "$(erg)" = "$WID offen" ]; t $(( $? == 0 )) "A3 Gegenprobe: danach wieder offen"
( glive_senden aus ) >/dev/null 2>&1
# A4: löschen, während der Wächter die Sperre hält
( glive_fest_neu 0 ) >/dev/null 2>&1; ( flock 9; sleep 8 ) 9>>"$GLIVE_RUN/.sperre" & H=$!; sleep 0.3; : > "$OUT"; ( glive_schluessel loeschen ) >/dev/null 2>&1
[ ! -e "$GLIVE_FEST" ] && has "$OUT" '^WARN Fester Schlüssel gelöscht.*noch bis zu 30 s'; t $(( $? == 0 )) "A4 ohne Sperre: die Meldung nennt die 30 s"; kill "$H" 2>/dev/null; wait "$H" 2>/dev/null
( glive_fest_neu 0 ) >/dev/null 2>&1; : > "$OUT"; ( glive_schluessel loeschen ) >/dev/null 2>&1; has "$OUT" '^OK Fester Schlüssel gelöscht' && ! has "$OUT" '30 s'; t $(( $? == 0 )) "A4 Gegenprobe: mit Sperre ohne Zusatz"
# A5: fremde Benutzer erben die Sperre nie
( glive_fest_neu 0 ) >/dev/null 2>&1; : > "$LOG"; touch "$T/active"; wunsch "auf $WID $(($(date +%s) + 3600))"; has "$LOG" '^runuser www-data' && ! has "$LOG" 'SPERRE-GEERBT'; t $(( $? == 0 )) "A5 Prüfaufrufe ohne Sperr-Deskriptor"
: > "$LOG"; ( glive_sperren 1; glive_db_leeren; glive_as true ) >/dev/null 2>&1; has "$LOG" '^runuser gn-ghostlive' && ! has "$LOG" 'SPERRE-GEERBT'; t $(( $? == 0 )) "A5 auch Datenbank-Schritte nicht"
: > "$LOG"; ( glive_sperren 1; runuser -u x -- true ) >/dev/null 2>&1; has "$LOG" 'SPERRE-GEERBT'; t $(( $? == 0 )) "A5 Gegenprobe: ohne den Schutz würde sie vererbt"
( glive_senden aus ) >/dev/null 2>&1; rm -f "${GLIVE_FEST:?}" "${GLIVE_RUN:?}/zu-wunsch"; up 1000; touch "$T/active" "$T/ractive"

# ---- Bildqualität: feste Liste, im Wunsch und im Terminal
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id" "${GLIVE_RUN:?}/sender" "${T:?}/php_own" "${T:?}/php_ub"; up 1000; touch "$T/active" "$T/ractive"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1
[ "$(cat "$GLIVE_RUN/modul")" = 3 ]; t $(( $? == 0 )) "Server-Teil meldet Stand 3"
stufen() { grep ':: POST /api/admin/config/video/streamoutputvariants' "$LOG" | tail -1 | sed 's/.*streamoutputvariants //'; }
for m in $GLIVE_MODI; do
    j=$(glive_modus_json "$m"); printf '%s' "$j" | python3 -I -c 'import json,sys
v = json.load(sys.stdin); m = sys.argv[1]
want = {"obs": [("obs", None)], "obs-klein": [("obs", None), ("480p", 480)], "leistung": [("720p30", 720), ("480p", 480)], "ausgeglichen": [("1080p30", 0), ("480p", 480)], "qualitaet": [("1080p60", 0), ("480p", 480)]}[m]
assert [x["name"] for x in v] == [n for n, _ in want]
for x, (n, h) in zip(v, want):
    assert x["cpuUsageLevel"] == 1
    if n == "obs": assert x["videoPassthrough"] and x["audioPassthrough"]
    else: assert x.get("scaledHeight", 0) == h and x["videoBitrate"] <= 8000' "$m"; t $(( $? == 0 )) "Stufen für $m (1080p ohne Skalierung, superfast)"
    : > "$LOG"; wunsch "auf $WID $(($(date +%s) + 3600)) $m"; [ "$(erg)" = "$WID offen" ] && [ "$(stufen)" = "{\"value\":$j}" ] && [ "$(cat "$GLIVE_RUN/modus")" = "$m" ]; t $(( $? == 0 )) "Wunsch mit $m: eingestellt und offen"
    wunsch "zu $WID 0"
done
: > "$LOG"; wunsch "auf $WID $(($(date +%s) + 3600))"; [ "$(erg)" = "$WID offen" ] && [ "$(stufen)" = "{\"value\":$(glive_modus_json obs)}" ]; t $(( $? == 0 )) "Wunsch ohne Angabe (ältere Webseite): obs"
: > "$LOG"; ( glive_settings ) >/dev/null 2>&1; [ -z "$(stufen)" ]; t $(( $? == 0 )) "Update bei offenem Fenster lässt die Qualität stehen"
wunsch "zu $WID 0"; : > "$LOG"; ( glive_settings ) >/dev/null 2>&1; [ -n "$(stufen)" ]; t $(( $? == 0 )) "… ohne Fenster gilt wieder die Vorgabe"
rm -f "${GLIVE_RUN:?}/web-ergebnis"; for bad in ultra 'leistung;id' 'obs leistung' OBS; do wunsch "auf $WID $(($(date +%s) + 3600)) $bad"; done; [ ! -e "$GLIVE_RUN/offen" ] && [ -z "$(erg)" ]; t $(( $? == 0 )) "unbekannte Qualität im Wunsch: verworfen"
: > "$T/tty"; : > "$LOG"; ( glive_senden an 2 qualitaet ) >/dev/null 2>&1; [ "$(stufen)" = "{\"value\":$(glive_modus_json qualitaet)}" ] && hasf "$T/tty" 'Qualität   : qualitaet' && hasf "$T/tty" 'höchstens 8000 kbit/s'; t $(( $? == 0 )) "senden an 2 qualitaet"
for bad in ultra '*' 'obs leistung' ''; do [ -n "$bad" ] || continue; : > "$LOG"; ( glive_senden an 2 "$bad" ) >/dev/null 2>&1; r=$?; (( r != 0 )) && ! has "$LOG" 'streamkeys'; t $(( $? == 0 )) "senden an 2 „$bad“: abgelehnt"; done
( ARGS=(senden an 2 leistung); cmd_ghostlive ) >/dev/null 2>&1; [ "$(cat "$GLIVE_RUN/modus")" = leistung ]; t $(( $? == 0 )) "Befehl reicht die Qualität durch"
( glive_senden aus ) >/dev/null 2>&1; [ ! -e "$GLIVE_RUN/modus" ]; t $(( $? == 0 )) "Fensterende: Merkmal weg"

# ---- Q1 Abrufgrenzen, Q5 Zwischenspeicher im Arbeitsspeicher
( glive_nginx_conf live.example.org 1 ) > "$T/q1.conf"
hasf "$T/q1.conf" 'map $remote_addr $gnglive_netz {' && hasf "$T/q1.conf" 'limit_conn_zone $gnglive_netz zone=gnglive_netzip:2m;' && ! grep -q 'binary_remote_addr' "$T/q1.conf"; t $(( $? == 0 )) "Q1 alle Grenzen je Adresse bzw. IPv6-/64"
hasf "$T/q1.conf" 'limit_req_zone $gnglive_netz zone=gnglive_liste:2m rate=20r/s;' && hasf "$T/q1.conf" 'limit_req_zone $gnglive_netz zone=gnglive_stueck:2m rate=6r/s;' \
    && hasf "$T/q1.conf" 'limit_req_zone $server_name zone=gnglive_listen:1m rate=400r/s;' && has "$T/q1.conf" 'limit_req_status 429;'; t $(( $? == 0 )) "Q1 Raten 20 / 6 / 400 je Sekunde, 429"
m3u=$(sed -n '/\\\.m3u8\$" {/,/^    }/p' "$T/q1.conf"); [ "$(grep -o 'zone=gnglive_[a-z]*' <<<"$m3u" | tr '\n' ' ')" = "zone=gnglive_liste zone=gnglive_listen " ] && grep -q 'burst=60 nodelay' <<<"$m3u"; t $(( $? == 0 )) "Q1 Listen: erst je Adresse, dann gesamt (eine Flut zählt nicht mit)"
[ "$(grep -c 'limit_req zone=gnglive_stueck burst=40 nodelay;' "$T/q1.conf")" = 2 ]; t $(( $? == 0 )) "Q1 Stücke und Vorschaubild begrenzt"
if [ -n "$REAL_NGINX" ]; then   # echtes nginx: Zuordnung und Drosselung ohne Netz nach außen
    R=$T/rn; mkdir -p "$R/www" "$R/tmp"; echo x > "$R/www/index.html"; P=$((20000 + RANDOM % 20000))
    { printf 'user root; pid %s/p; error_log %s/e.log; daemon on; events {}\nhttp {\naccess_log off; client_body_temp_path %s/tmp/a; proxy_temp_path %s/tmp/b; fastcgi_temp_path %s/tmp/c; uwsgi_temp_path %s/tmp/d; scgi_temp_path %s/tmp/e;\n' "$R" "$R" "$R" "$R" "$R" "$R" "$R"
      sed -n '/^map /,/^}/p' "$T/q1.conf" | sed 's/^map $remote_addr \$gnglive_netz/map $arg_a $gnprobe/'
      sed -n '/^map /,/^}/p;/^limit_req_zone \$gnglive_netz zone=gnglive_liste/p' "$T/q1.conf"
      printf 'server { listen 127.0.0.1:%s; location = /netz { add_header X-Netz $gnprobe; root %s/www; try_files /index.html =404; } location / { limit_req zone=gnglive_liste burst=60 nodelay; limit_req_status 429; root %s/www; } }\n}\n' "$P" "$R" "$R"; } > "$R/c.conf"
    "$REAL_NGINX" -p "$R" -c "$R/c.conf" 2>"$R/start"; t $(( $? == 0 )) "Q1 erzeugte Zuordnung wird von nginx angenommen ($(cat "$R/start"))"
    netz() { "$REAL_CURL" --noproxy '*' -s -D - -o /dev/null "http://127.0.0.1:$P/netz?a=$1" | tr -d '\r' | sed -n 's/^X-Netz: //p'; }
    a=$(netz 2001:db8:1:2::10); b=$(netz 2001:db8:1:2:aaaa:bbbb:cccc:dddd); c=$(netz 2001:db8:1:3::10); d=$(netz 2001:db8::5)
    [ "$a" = 2001:db8:1:2 ] && [ "$b" = "$a" ] && [ "$c" = 2001:db8:1:3 ] && [ "$d" = 2001:db8:0:0 ]; t $(( $? == 0 )) "Q1 IPv6 je /64 ($a $b $c $d)"
    codes=$(for i in $(seq 100); do echo "url = \"http://127.0.0.1:$P/index.html\""; echo 'output = "/dev/null"'; done | "$REAL_CURL" --noproxy '*' -s -K - -w '%{http_code}\n')
    n200=$(grep -c '^200' <<<"$codes"); n429=$(grep -c '^429' <<<"$codes"); [ "$n200" -ge 61 ] && [ "$n200" -le 80 ] && [ "$n429" -ge 20 ]; t $(( $? == 0 )) "Q1 Flut einer Adresse: nach 60 kommt 429 ($n200/$n429)"
    [ "$("$REAL_CURL" --noproxy '*' -s -o /dev/null -w '%{http_code}' --interface 127.0.0.2 "http://127.0.0.1:$P/index.html")" = 200 ]; t $(( $? == 0 )) "Q1 andere Adresse gleichzeitig ungestört"
    kill "$(cat "$R/p")" 2>/dev/null || true
fi
# Startadresse → Webseite (auch ohne Sendefenster), sonst bleibt 404
rz=$(grep -F 'location = / ' "$T/q1.conf" | sort -u); [ "$rz" = "    location = / { return 302 https://${DOMAIN:?}/live.php; }" ] && [ "$(grep -c 'return 302' "$T/q1.conf")" = 2 ] && ! grep 'return 30' "$T/q1.conf" | grep -q '\$'; t $(( $? == 0 )) "Startadresse: 302 auf die Webseite, ohne Host-Kopf und Parameter ($rz)"
( glive_nginx_conf live.example.org 0 ) > "$T/q1n.conf"; ! grep -q 'return 302' "$T/q1n.conf" && [ "$(sed -n '1,/listen 443/p' "$T/q1.conf" | grep -c 'return 302')" = 1 ]; t $(( $? == 0 )) "… auch ohne https, aber erst mit Zertifikat"
( DOMAIN='a.example;x'; glive_nginx_conf live.example.org 1 ) > "$T/q1n.conf"; ! grep -q 'return 302' "$T/q1n.conf"; t $(( $? == 0 )) "… ungültige Einstellung: keine Weiterleitung"
if [ -n "$REAL_NGINX" ]; then
    W=$T/rw; mkdir -p "$W/tmp"; WPORT=$((20000 + RANDOM % 20000))
    { printf 'user root; pid %s/p; error_log %s/e.log; daemon on; events {}\nhttp {\naccess_log off; client_body_temp_path %s/tmp/a; proxy_temp_path %s/tmp/b; fastcgi_temp_path %s/tmp/c; uwsgi_temp_path %s/tmp/d; scgi_temp_path %s/tmp/e;\nserver { listen 127.0.0.1:%s;\n' "$W" "$W" "$W" "$W" "$W" "$W" "$W" "$WPORT"
      grep -E '^    location (= )?/ \{' <(sed -n '/listen 443/,$p' "$T/q1.conf"); echo '} }'; } > "$W/c.conf"
    "$REAL_NGINX" -p "$W" -c "$W/c.conf" 2>"$W/start"
    weg() { "$REAL_CURL" --noproxy '*' -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: boese.example' "http://127.0.0.1:$WPORT$1"; }
    [ "$(weg '/?next=//boese.example')" = "302 https://$DOMAIN/live.php" ] && [ "$(weg /admin)" = "404 " ] && [ "$(weg /index.html)" = "404 " ]; t $(( $? == 0 )) "… echtes nginx: / → live.php auch bei geschlossenem Fenster, fremder Host-Kopf egal, Rest 404 ($(weg /))"
    kill "$(cat "$W/p")" 2>/dev/null || true
fi

grep -qF 'send_timeout 10s;' "$T/q1.conf"; t $(( $? == 0 )) "R2 wer nichts abnimmt, gibt die Verbindung nach 10 s frei"

# ---- R1 Zonen im Haupt-nginx: Schlüssel, Pfad oder Größe geändert = neuer Name (sonst übernimmt nginx still nichts mehr)
# Zonen des Stands von main (835ca939), der auf Servern laufen kann
{ echo 'limit_conn_zone $binary_remote_addr zone=gnglive_ip:2m;'; echo 'limit_conn_zone $server_name zone=gnglive_all:1m;'
  echo "proxy_cache_path $T/rz/alt levels=1:2 keys_zone=gnglive:2m max_size=128m inactive=1m use_temp_path=off;"; } > "$T/zonen.main"
grep -E '^(limit_conn_zone|limit_req_zone|proxy_cache_path) ' "$T/q1.conf" | sed "s#^proxy_cache_path [^ ]*#proxy_cache_path $T/rz/neu#" > "$T/zonen.neu"
zname() { sed -nE 's/.*[ =](keys_)?zone=([a-z_]+):.*/\2/p' <<<"$1"; }
bad=''
while IFS= read -r a; do while IFS= read -r b; do
    [ "$(zname "$a")" != "$(zname "$b")" ] || [ "${a/$T\/rz\/alt/X}" = "${b/$T\/rz\/neu/X}" ] || bad="$bad $(zname "$a")"
done < "$T/zonen.neu"; done < "$T/zonen.main"
[ -z "$bad" ] && [ "$(wc -l < "$T/zonen.neu")" -ge 6 ]; t $(( $? == 0 )) "R1 gleicher Zonenname wie auf main nur bei gleichem Schlüssel, Pfad und Größe ($bad)"
if [ -n "$REAL_NGINX" ]; then
    Z=$T/rz; mkdir -p "$Z/tmp" "$Z/alt" "$Z/neu"; PA=$((20000 + RANDOM % 10000)); PB=$((PA + 10001))
    zconf() {   # zconf ZONENDATEI PORT…
        printf 'user root; pid %s/p; error_log %s/e.log; daemon on; events {}\nhttp {\naccess_log off; client_body_temp_path %s/tmp/a; proxy_temp_path %s/tmp/b; fastcgi_temp_path %s/tmp/c; uwsgi_temp_path %s/tmp/d; scgi_temp_path %s/tmp/e;\n' "$Z" "$Z" "$Z" "$Z" "$Z" "$Z" "$Z"
        sed -n '/^map /,/^}/p' "$T/q1.conf"; cat "$1"; shift
        local p; for p; do printf 'server { listen 127.0.0.1:%s; location / { return 200 ok; } }\n' "$p"; done; echo '}'
    }
    antwortet() { [ "$("$REAL_CURL" --noproxy '*' -s -m 2 "http://127.0.0.1:$1/")" = ok ]; }
    neuladen() {   # das echte svc aus dem Kern, systemctl schickt HUP an das eigene Test-nginx
        ( unset -f svc; . "$HERE/../../server/lib/50-dienste.sh"; HAS_SYSTEMD=1; NGINX_ERRLOG=$Z/e.log
          warn() { echo "WARN $*"; }; systemctl() { kill -HUP "$(cat "$Z/p")"; }; svc reload nginx; echo "greift=$NGINX_RELOAD_OK" ) > "$Z/out" 2>&1
    }
    zconf "$T/zonen.main" "$PA" > "$Z/c.conf"; "$REAL_NGINX" -p "$Z" -c "$Z/c.conf" 2>"$Z/start"
    : > "$Z/e.log"; zconf "$T/zonen.neu" "$PA" "$PB" > "$Z/c.conf"; neuladen
    antwortet "$PB" && ! grep -qF '[emerg]' "$Z/e.log" && grep -qx 'greift=1' "$Z/out"; t $(( $? == 0 )) "R1 main → neu: Neuladen greift, neuer Block antwortet, kein [emerg] ($(cat "$Z/start" "$Z/e.log" | tail -1))"
    : > "$Z/e.log"; zconf "$T/zonen.main" "$PA" > "$Z/c.conf"; neuladen; sleep 1
    ! antwortet "$PB" && antwortet "$PA" && ! grep -qF '[emerg]' "$Z/e.log" && grep -qx 'greift=1' "$Z/out"; t $(( $? == 0 )) "R1 zurück auf main: greift ebenfalls"
    : > "$Z/e.log"; sed 's/$binary_remote_addr zone=gnglive_ip:/$remote_addr zone=gnglive_ip:/' "$T/zonen.main" > "$Z/falsch"; zconf "$Z/falsch" "$PA" "$PB" > "$Z/c.conf"; neuladen
    ! antwortet "$PB" && grep -qx 'greift=0' "$Z/out" && grep -qF 'NICHT übernommen' "$Z/out"; t $(( $? == 0 )) "R1 Gegenprobe: gleicher Name, anderer Schlüssel → nicht übernommen, Root-Script warnt"
    kill "$(cat "$Z/p")" 2>/dev/null || true
fi
# Protokoll genau während des Neuladens rotiert: Fehler in der alten wie in der neuen Datei wird erkannt
rotiert() {   # rotiert ALTER-REST NEUER-INHALT → Ausgabe von svc
    printf 'viele alte Zeilen viele alte Zeilen viele alte Zeilen\n' > "$T/e.log"; rm -f "$T/e.log.1"
    ( unset -f svc; . "$HERE/../../server/lib/50-dienste.sh"; HAS_SYSTEMD=1; NGINX_ERRLOG=$T/e.log; warn() { echo "WARN $*"; }
      systemctl() { printf '%s' "$ALT" >> "$T/e.log"; mv "$T/e.log" "$T/e.log.1"; printf '%s' "$NEU" > "$T/e.log"; }; svc reload nginx; echo "greift=$NGINX_RELOAD_OK" ) 2>&1
}
ALT=$'[emerg] a\n' NEU='' rotiert | grep -qx 'greift=0' && ALT='' NEU=$'[emerg] b\n' rotiert | grep -qx 'greift=0' && ALT=$'[notice] a\n' NEU=$'[notice] b\n' rotiert | grep -qx 'greift=1'; t $(( $? == 0 )) "R1 Protokoll dazwischen rotiert: Fehler wird trotzdem erkannt, ohne Fehler keine Warnung"
printf 'worker_processes auto;\nevents {\n\tworker_connections 768;\n}\n' > "$T/ngx.conf"
[ "$(nproc() { echo 4; }; GLIVE_NGINX_CONF=$T/ngx.conf glive_verbindungen)" = 3072 ] && [ "$(nproc() { echo 1; }; GLIVE_NGINX_CONF=$T/ngx.conf glive_verbindungen)" = 768 ] && [ -z "$(GLIVE_NGINX_CONF=$T/gibtsnicht glive_verbindungen)" ]; t $(( $? == 0 )) "R2 Verbindungen des Haupt-nginx werden gelesen"
mkdir -p "${GLIVE_CACHE_ALT:?}"; : > "${GLIVE_CACHE_ALT:?}/alt"; touch "$T/active"
( svc() { [ "$1" != reload ] || NGINX_RELOAD_OK=0; }; glive_install ) >/dev/null 2>&1; [ -e "$GLIVE_CACHE_ALT/alt" ]; t $(( $? == 0 )) "R1 Neuladen ohne Wirkung: der alte Zwischenspeicher bleibt"
has "$M" '^GLIVE_CACHE=\$\{GLIVE_CACHE:-/run/ghostnode-ghostlive-cache\}' && has "$T/q1.conf" 'max_size=128m'; t $(( $? == 0 )) "Q5 Zwischenspeicher im Arbeitsspeicher (/run), 128 MB"
mkdir -p "$GLIVE_CACHE_ALT"; : > "$GLIVE_CACHE_ALT/alt"; touch "$T/active"; : > "$LOG"; ( glive_install ) >/dev/null 2>&1; [ ! -e "$GLIVE_CACHE_ALT" ]; t $(( $? == 0 )) "Q5 alter Ordner auf der Platte wird beim Update entfernt"

# ---- Q2 RTMPS nie mitten in der Sendung neu starten
RS=$GLIVE_UNIT_DIR/ghostnode-ghostlive-rtmps.service
rlog() { grep -c "^systemctl $1 ghostnode-ghostlive-rtmps" "$LOG"; }
touch "$T/active" "$T/ractive"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; open
: > "$LOG"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; [ "$(rlog restart)" = 0 ] && [ "$(rlog reload)" = 0 ]; t $(( $? == 0 )) "Q2 Sendung läuft, nichts geändert: weder neu laden noch neu starten"
echo '# alt' >> "$GLIVE_RTMPS_CONF"; : > "$LOG"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; [ "$(rlog restart)" = 0 ] && [ "$(rlog reload)" = 1 ] && [ -f "$T/ractive" ] && [ ! -e "$GLIVE_RUN/rtmps-neustart" ]; t $(( $? == 0 )) "Q2 nur Konfiguration neu: reload statt restart"
echo '# alt' >> "$RS"; : > "$LOG"; : > "$OUT"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; [ "$(rlog restart)" = 0 ] && [ "$(rlog reload)" = 0 ] && [ -e "$GLIVE_RUN/rtmps-neustart" ] && has "$OUT" '^WARN GhostLive: Sendefenster offen – der geänderte RTMPS-Dienst'; t $(( $? == 0 )) "Q2 Unit geändert: verschoben und gemeldet"
: > "$LOG"; wache; [ "$(rlog restart)" = 0 ] && [ -e "$GLIVE_RUN/rtmps-neustart" ]; t $(( $? == 0 )) "Q2 der Wächter wartet, solange das Fenster offen ist"
rm -f "${GLIVE_RUN:?}/offen"; wache; [ "$(rlog restart)" = 1 ] && [ ! -e "$GLIVE_RUN/rtmps-neustart" ]; t $(( $? == 0 )) "Q2 nach dem Fensterende: genau ein Neustart"
wache; [ "$(rlog restart)" = 0 ]; t $(( $? == 0 )) "Q2 Gegenprobe: danach Ruhe"
echo '# alt' >> "$GLIVE_RTMPS_CONF"; : > "$LOG"; ( glive_rtmps_apply live.example.org ) >/dev/null 2>&1; [ "$(rlog restart)" = 1 ] && [ "$(rlog reload)" = 0 ]; t $(( $? == 0 )) "Q2 Gegenprobe ohne Sendung: Neustart wie bisher"
# R4: ein Fenster wird direkt durch ein neues ersetzt – der verschobene Neustart wird dabei nachgeholt
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id"; touch "$T/active" "$T/ractive"; wunsch "auf $WID $(($(date +%s) + 3600))"
mkdir -p "$GLIVE_RUN"; : > "$GLIVE_RUN/rtmps-neustart"; wunsch "auf $WID $(($(date +%s) + 7200))"
[ "$(erg)" = "$WID offen" ] && [ -e "$GLIVE_RUN/offen" ] && [ "$(rlog restart)" = 1 ] && [ ! -e "$GLIVE_RUN/rtmps-neustart" ]; t $(( $? == 0 )) "R4 Fenster ersetzt: RTMPS dabei genau einmal neu gestartet"
: > "$GLIVE_RUN/rtmps-neustart"; : > "$LOG"; ( glive_senden an 2 ) >/dev/null 2>&1; [ "$(rlog restart)" = 1 ] && [ ! -e "$GLIVE_RUN/rtmps-neustart" ]; t $(( $? == 0 )) "R4 ebenso bei „senden an“ im Terminal"
( glive_senden aus ) >/dev/null 2>&1
touch "$T/active" "$T/ractive"; up 1000

# ---- eigener Offline-Clip: root-eigen, beim Dienst nur lesend
CL=$GLIVE_DIR/static/offline-v2.ts
cmp -s "$CL" "$HERE/../../server/live-theme/ghostlive-offline.ts" && [ "$(stat -c %a "$CL")" = 644 ] && [ "$(stat -c %a "$GLIVE_DIR/static")" = 755 ] && [ ! -e "$CL.neu" ]; t $(( $? == 0 )) "Clip liegt root-eigen neben dem Programm (0644)"
grep -qxF "BindReadOnlyPaths=-$GLIVE_DIR/static:$GLIVE_DATA/static" "$U" && [ -d "$GLIVE_DATA/static" ] && [ ! -e "$GLIVE_DATA/static/offline-v2.ts" ]; t $(( $? == 0 )) "Unit blendet ihn nur lesend ein; root schreibt nicht in den Datenordner"
glive_db_leeren >/dev/null 2>&1; [ -f "$CL" ]; t $(( $? == 0 )) "Aufräumen beim Stopp fasst den Clip nicht an"
( glive_hook_text ) > "$T/hook2"; ! grep -q 'offline\|static' "$T/hook2"; t $(( $? == 0 )) "Backup nimmt ihn nicht mit"
: > "$OUT"; ( GLIVE_CLIP=$T/fehlt.ts; rm -f "$CL"; glive_offline_clip ) >/dev/null 2>&1; [ ! -e "$CL" ] && has "$OUT" '^WARN GhostLive: eigener Offline-Clip nicht kopiert'; t $(( $? == 0 )) "fehlt der Clip: nur ein Hinweis"
( glive_offline_clip ) >/dev/null 2>&1; [ -f "$CL" ]; t $(( $? == 0 )) "… und beim nächsten Lauf wieder da"
info=$(ffprobe -v error -select_streams v:0 -show_entries stream=codec_name,width,height -of csv=p=0 "$CL" 2>/dev/null); [[ "$info" == h264,1280,720* ]] || ! command -v ffprobe >/dev/null; t $(( $? == 0 )) "Clip: H.264 1280×720"
up 1000; touch "$T/active" "$T/ractive"

# ---- Not-Stopp der Zentrale: beendet JEDE Sendung, auch Fenster aus dem Terminal (ohne web-id), auch kurz nach dem Verbinden
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/web-id"; open; rm -f "${T:?}/api/online"; echo 0 > "$T/api/kbit"; wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted && hasf "$LOG" 'ghostlive.php stopp'; t $(( $? == 0 )) "Terminal-Fenster ohne Not-Stopp: bleibt, Not-Stopp wird abgefragt"
echo 3 > "$T/stopp_rc"; wache; restarted && [ ! -e "$GLIVE_RUN/offen" ] && ! has "$LOG" '/api/admin/disconnect'; t $(( $? == 0 )) "Terminal-Fenster + Not-Stopp: Neustart (nicht disconnect), auch ohne „online“"
rm -f "${T:?}/stopp_rc"; open; touch "$T/php_leer"; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "Rückgabe 0 ohne das feste Wort: Fehler, beim ersten Mal noch offen"
wache; [ ! -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "… beim zweiten Mal zu (leere Datei gilt nie als frei)"; rm -f "${T:?}/php_leer"
rm -f "${T:?}/stopp_rc"; open; echo 1 > "$T/stopp_rc"; wache; [ -e "$GLIVE_RUN/offen" ] && ! restarted; t $(( $? == 0 )) "Not-Stopp nicht prüfbar: beim ersten Mal noch offen"
wache; [ ! -e "$GLIVE_RUN/offen" ] && restarted; t $(( $? == 0 )) "… beim zweiten Mal zu"
open; echo 0 > "$T/stopp_rc"; wache; echo 1 > "$T/stopp_rc"; wache; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "… ein einzelner Fehler nach einem guten Lauf zählt neu"
rm -f "${GLIVE_RUN:?}/offen" "${GLIVE_RUN:?}/stopp-fehler"
for rc in 3 1; do
    echo "$rc" > "$T/stopp_rc"; : > "$OUT"; : > "$T/tty"; touch "$T/active" "$T/ractive"; : > "$LOG"
    ( glive_senden an ) >/dev/null 2>&1; r=$?
    (( r != 0 )) && [ ! -e "$GLIVE_RUN/offen" ] && ! has "$T/tty" 'Stream-Key' && ! has "$LOG" 'POST /api/admin/config/streamkeys'; t $(( $? == 0 )) "senden an mit Not-Stopp-Antwort $rc: abgelehnt, kein Schlüssel"
done
rm -f "${T:?}/stopp_rc"
grep -qxF -- "ExecStopPost=-/bin/rm -f $GLIVE_DATA/data/tmp/thumbnail.jpg $GLIVE_DATA/data/tmp/preview.gif $GLIVE_DATA/data/thumbnail.jpg $GLIVE_DATA/data/preview.gif" "$U" && ! grep -q '^TemporaryFileSystem=.*data/tmp' "$U"; t $(( $? == 0 )) "Unit: Vorschaubilder nach dem Ende löschen, data/tmp kein tmpfs"
mkdir -p "${GLIVE_DATA:?}/data/tmp"; touch "${GLIVE_DATA:?}/data/tmp/thumbnail.jpg" "${GLIVE_DATA:?}/data/tmp/preview.gif"; "$GLIVE_HELPER" vorstart >/dev/null 2>&1
[ ! -e "$GLIVE_DATA/data/tmp/thumbnail.jpg" ] && [ ! -e "$GLIVE_DATA/data/tmp/preview.gif" ]; t $(( $? == 0 )) "vorstart: liegen gebliebene Vorschaubilder weg"
has "$GLIVE_HELPER" 'timeout 10 runuser'; t $(( $? == 0 )) "Frage an die Webseite höchstens 10 s"

# ---- Not-Stopp
open; touch "$T/ractive"; : > "$LOG"; : > "$OUT"; ( glive_stop ) >/dev/null 2>&1; t $(( $? == 0 )) "stop"
[ ! -e "$T/ractive" ] && has "$LOG" '^systemctl disable --now ghostnode-ghostlive-rtmps'; t $(( $? == 0 )) "Not-Stopp: auch RTMPS aus und abgeschaltet"
[ -e "$GLIVE_AUS" ] && [ ! -e "$GLIVE_RUN/offen" ] && [ ! -e "$T/active" ] && has "$LOG" '^systemctl disable --now ghostnode-ghostlive'; t $(( $? == 0 )) "Not-Stopp: Merkdatei, 404, Dienst aus und abgeschaltet"
: > "$LOG"; : > "$OUT"; ( glive_install ) >/dev/null 2>&1; t $(( $? == 0 )) "update nach Not-Stopp läuft"
[ -e "$GLIVE_AUS" ] && ! has "$LOG" '^systemctl restart ghostnode-ghostlive|^systemctl enable ghostnode-ghostlive$' && has "$OUT" 'bleibt aus'; t $(( $? == 0 )) "… bleibt aus"
! has "$LOG" '^systemctl restart ghostnode-ghostlive-rtmps'; t $(( $? == 0 )) "… auch RTMPS"
: > "$LOG"; ( glive_start ) >/dev/null 2>&1; [ ! -e "$GLIVE_AUS" ] && [ -e "$T/active" ] && [ -e "$T/ractive" ]; t $(( $? == 0 )) "start hebt den Not-Stopp auf (Dienst und RTMPS)"
has "$LOG" '^ufw allow 1936/tcp'; t $(( $? == 0 )) "start: Firewall-Regel für RTMPS"
: > "$OUT"; : > "$LOG"; touch "$T/active"
( glive_install ) >/dev/null 2>&1; t $(( $? == 0 )) "zweiter Lauf"
! has "$LOG" '^unshare' && [ "$(glive_env_val GLIVE_ADMIN_PASSWORD)" = "$PW" ]; t $(( $? == 0 )) "… kein neuer Erststart, Passwort bleibt"
open; : > "$LOG"; ( glive_install ) >/dev/null 2>&1; ! restarted && [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "offenes Sendefenster: Update reißt die Sendung nicht ab"
# Umstellung vom früheren Stand: Unit mit RuntimeMaxSec, laufendes Fenster ohne jeden Stempel
open; sed -i 's/^RuntimeMaxSec=.*/RuntimeMaxSec=21600/' "$GLIVE_UNIT_DIR/ghostnode-ghostlive.service"; rm -f "${GLIVE_RUN:?}/puls" "${GLIVE_RUN:?}/sender" "${GLIVE_RUN:?}/frist" "${GLIVE_TOTMANN:?}"
: > "$LOG"; ( glive_install ) >/dev/null 2>&1; ! restarted && [ -e "$GLIVE_RUN/offen" ] && has "$U" '^RuntimeMaxSec=13h$' && ! has "$U" '=21600' && has "$LOG" '^systemctl enable --now ghostnode-ghostlive-totmann.timer'; t $(( $? == 0 )) "Umstellung: keine Unterbrechung, Ausfallschutz an"
"$GLIVE_TOTMANN"; [ -e "$GLIVE_RUN/offen" ]; t $(( $? == 0 )) "… erster Lauf des Ausfallschutzes lässt die Sendung in Ruhe"
: > "$OUT"; : > "$LOG"; ( glive_status ) >/dev/null 2>&1; has "$OUT" '^OK Ausfallschutz aktiv'; t $(( $? == 0 )) "status nennt den Ausfallschutz"
: > "$OUT"; FAILS=0; ( is_active() { [[ "$1" != *totmann* ]]; }; glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: Ausfallschutz aus'; t $(( $? == 0 )) "check: fehlender Ausfallschutz fällt auf"
rm -f "${GLIVE_RUN:?}/offen"
echo falsch > "$T/api/pw"; : > "$LOG"; : > "$OUT"; ( glive_install ) >/dev/null 2>&1
has "$LOG" '^unshare' && has "$OUT" 'beiseitegelegt' && ls "$GLIVE_DATA/data/" | grep -q 'owncast.db.alt-' && [ "$(cat "$T/api/pw")" = "$PW" ]; t $(( $? == 0 )) "Datenbank passt nicht zum Zugang: beiseite, ohne Netz neu eingerichtet"
touch "$T/gesperrt"; echo falsch > "$T/api/pw"; : > "$LOG"; : > "$OUT"; ( glive_install ) > "$T/aus" 2>&1; rc=$?
[ "$rc" != 0 ] && grep -q 'nicht ausführen' "$OUT" "$T/aus" && ! has "$LOG" '^unshare'; t $(( $? == 0 )) "Dienst-Benutzer darf das Programm nicht ausführen: klare Meldung, nichts angefasst"
rm -f "${T:?}/gesperrt"; touch "$T/api-weg"; n=$(ls "$GLIVE_DATA/data" | grep -c 'alt-'); : > "$OUT"
( glive_first_setup ) > "$T/aus" 2>&1; rc=$?
[ "$rc" != 0 ] && ! grep -q 'beiseitegelegt' "$OUT" "$T/aus" && [ "$(ls "$GLIVE_DATA/data" | grep -c 'alt-')" = "$n" ]; t $(( $? == 0 )) "Programm startet beim Erststart nicht: Fehler, Datenbank bleibt liegen"
rm -f "${T:?}/api-weg"; printf '%s' "$PW" > "$T/api/pw"

# ---- Versionswechsel
mkdir -p "$T/rel/v0.3.1"; mkzip "$T/rel/v0.3.1/owncast-0.3.1-linux-64bit.zip"
SHA1=$(sha256sum "$T/rel/v0.3.1/owncast-0.3.1-linux-64bit.zip" | awk '{print $1}')
echo stand-alt > "$GLIVE_DATA/data/marke"
open; : > "$LOG"; : > "$OUT"; ( GLIVE_VERSION=0.3.1; GLIVE_SHA256_AMD64=$SHA1; glive_install ) >/dev/null 2>&1
[ "$(glive_current)" = 0.3.0 ] && has "$OUT" 'Versionswechsel auf 0.3.1 beim nächsten Lauf'; t $(( $? == 0 )) "Versionswechsel wartet auf das Ende der Sendung"
rm -f "${GLIVE_RUN:?}/offen"; : > "$OUT"; touch "$T/unhealthy"
( GLIVE_VERSION=0.3.1; GLIVE_SHA256_AMD64=$SHA1; glive_install ) >/dev/null 2>&1; t $(( $? != 0 )) "neue Version startet nicht: Fehler"
[ "$(glive_current)" = 0.3.0 ] && [ "$(cat "$GLIVE_DATA/data/marke" 2>/dev/null)" = stand-alt ] && [ ! -e "$GLIVE_WECHSEL" ]; t $(( $? == 0 )) "… Programm und Datenstand zurück"
rm -f "${T:?}/unhealthy"; : > "$OUT"; touch "$T/active"
( GLIVE_VERSION=0.3.1; GLIVE_SHA256_AMD64=$SHA1; glive_install ) >/dev/null 2>&1; t $(( $? == 0 )) "Versionswechsel gelingt"
[ "$(glive_current)" = 0.3.1 ] && [ ! -e "$GLIVE_DATA/vorher" ] && [ ! -e "$GLIVE_WECHSEL" ] && [ -d "$GLIVE_DIR/owncast-0.3.0" ]; t $(( $? == 0 )) "… vorige Version bleibt"
: > "$OUT"; ( glive_install ) >/dev/null 2>&1; [ "$(glive_current)" = 0.3.1 ] && has "$OUT" 'keine Rückstufung'; t $(( $? == 0 )) "nie zurückstufen"
# Versionswechsel während Not-Stopp: nicht wechseln (ohne laufenden Dienst kein Rückweg)
mkdir -p "$T/rel/v0.3.2"; mkzip "$T/rel/v0.3.2/owncast-0.3.2-linux-64bit.zip"; SHA2=$(sha256sum "$T/rel/v0.3.2/owncast-0.3.2-linux-64bit.zip" | awk '{print $1}')
( glive_stop ) >/dev/null 2>&1; : > "$OUT"; ( GLIVE_VERSION=0.3.2; GLIVE_SHA256_AMD64=$SHA2; glive_install ) >/dev/null 2>&1; t $(( $? == 0 )) "update mit neuer Version nach Not-Stopp läuft"
[ "$(glive_current)" = 0.3.1 ] && [ ! -e "$GLIVE_WECHSEL" ] && [ ! -e "$GLIVE_DATA/vorher" ] && has "$OUT" 'kein Versionswechsel'; t $(( $? == 0 )) "… kein Wechsel, Hinweis"
( glive_start ) >/dev/null 2>&1; touch "$T/unhealthy"; ( GLIVE_VERSION=0.3.2; GLIVE_SHA256_AMD64=$SHA2; glive_install ) >/dev/null 2>&1
[ "$(glive_current)" = 0.3.1 ] && [ -f "$GLIVE_DATA/data/marke" ]; t $(( $? == 0 )) "… danach wieder mit Rückweg"
rm -f "${T:?}/unhealthy"
# unterbrochener Wechsel: Vermerk + Sicherung, neue Version antwortet nicht
mv "$GLIVE_DATA/data" "$GLIVE_DATA/vorher"; mkdir -p "$GLIVE_DATA/data"; echo 0.3.0 > "$GLIVE_WECHSEL"; touch "$T/unhealthy"
( glive_recover ) >/dev/null 2>&1; [ "$(glive_current)" = 0.3.0 ] && [ -f "$GLIVE_DATA/data/marke" ]; t $(( $? == 0 )) "unterbrochener Wechsel: zurück auf den guten Stand"
rm -f "${T:?}/unhealthy" "${GLIVE_WECHSEL:?}"

# ---- Selbsttest
open -5; rm -f "${GLIVE_RUN:?}/offen"; touch "$T/active" "$T/ractive"; : > "$OUT"; FAILS=0; : > "$T/ss"; ( glive_check; [ "$FAILS" = 0 ] ) >/dev/null 2>&1; t $(( $? == 0 )) "check: alles gut ($(grep FAIL "$OUT"))"
echo 'LISTEN 0 128 0.0.0.0:1935 0.0.0.0:*' > "$T/ss"; : > "$OUT"; ( glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: Port .* von außen erreichbar'; t $(( $? == 0 )) "check: öffentlicher Port fällt auf"
: > "$T/ss"; echo 200 > "$T/ext_code"; : > "$OUT"; ( glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: /admin von außen erreichbar' && has "$OUT" '^FAIL GhostLive: Video ohne Sendefenster'; t $(( $? == 0 )) "check: offene Pfade fallen auf"
echo 000 > "$T/ext_code"; : > "$OUT"; FAILS=0; ( glive_check; [ "$FAILS" = 0 ] ) >/dev/null 2>&1; t $(( $? == 0 )) "check: Code 000 ist kein Fehlalarm"
has "$OUT" '^WARN GhostLive: /admin nicht prüfbar' && has "$OUT" '^WARN GhostLive: /hls/stream.m3u8 nicht prüfbar' && ! has "$OUT" 'von außen erreichbar'; t $(( $? == 0 )) "… „nicht prüfbar“"
rm -f "${T:?}/ext_code"; echo abc123 > "$T/api/pw"; : > "$OUT"; ( glive_check ) >/dev/null 2>&1; has "$OUT" '^FAIL GhostLive: Werkspasswort gilt'; t $(( $? == 0 )) "check: Werkspasswort fällt auf"
printf '%s' "$PW" > "$T/api/pw"

# ---- Adresse, Befehl, Entfernen
( ARGS=(--host=example.org); glive_host ) >/dev/null 2>&1; t $(( $? != 0 )) "Adresse der Webseite abgelehnt"
( ARGS=('--host=a b'); glive_host ) >/dev/null 2>&1; t $(( $? != 0 )) "kaputte Adresse abgelehnt"
( ARGS=(--quatsch); cmd_ghostlive ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannte Option abgelehnt"
: > "$LOG"; : > "$OUT"; setkey "$MARK"; mkdir -p "$GLIVE_DROPIN_DIR"; : > "$GLIVE_DROPIN_DIR/unbegrenzt.conf"; [ -f "$GLIVE_FEST" ] || ( glive_fest_neu 0 ) >/dev/null 2>&1
( ARGS=(remove --ja); cmd_ghostlive ) >/dev/null 2>&1; t $(( $? == 0 )) "remove"
[ "$(keys)" = 0 ] && ! cat "$DB" "$DB"-wal 2>/dev/null | grep -aqF "$MARK"; t $(( $? == 0 )) "M1 remove: Schlüssel aus der Datenbank"
[ ! -e "$GLIVE_DROPIN_DIR" ]; t $(( $? == 0 )) "M2 remove: Drop-in weg"
has "$OUT" '^WARN Der feste Stream-Schlüssel bleibt'; t $(( $? == 0 )) "N3 remove nennt den verbleibenden Schlüssel"
[ ! -e "$GLIVE_TOTMANN" ] && [ ! -e "$GLIVE_UNIT_DIR/ghostnode-ghostlive-totmann.timer" ] && [ ! -e "$GLIVE_UNIT_DIR/ghostnode-ghostlive-totmann.service" ]; t $(( $? == 0 )) "… auch der Ausfallschutz"
[ ! -e "$GLIVE_DIR" ] && [ ! -e "$GLIVE_HELPER" ] && [ ! -e "$S" ] && [ ! -e "$RU" ] && [ ! -e "$GLIVE_LE_HOOK" ] && [ ! -e "$T/ractive" ] && [ ! -e "$N" ] && [ ! -e "$GLIVE_UNIT_DIR/ghostnode-ghostlive.service" ] && [ ! -e "$GLIVE_HOOK" ] && [ ! -e "$GLIVE_RUN" ]; t $(( $? == 0 )) "… Programm, Dienst, nginx, Haken weg"
has "$LOG" '^ufw delete allow 1936/tcp' && [ -d "$GLIVE_DATA" ] && [ -f "$GLIVE_ENV" ]; t $(( $? == 0 )) "… Firewall zurück, Einstellungen bleiben"
! glive_installed; t $(( $? == 0 )) "… „update“ richtet nichts wieder ein"
[ -f "$GLIVE_FEST" ]; t $(( $? == 0 )) "… der feste Schlüssel bleibt wie die Einstellungen"
( glive_schluessel loeschen ) >/dev/null 2>&1; [ ! -e "$GLIVE_FEST" ]; t $(( $? == 0 )) "N4 löschen geht auch ohne Installation"
( glive_fest_neu 0 ) >/dev/null 2>&1
: > "$LOG"; ( ARGS=(remove --ja --daten-loeschen); cmd_ghostlive ) >/dev/null 2>&1; [ ! -e "$GLIVE_DATA" ] && [ ! -e "$GLIVE_ENV" ] && [ ! -e "$GLIVE_FEST" ]; t $(( $? == 0 )) "--daten-loeschen"
! has "$LOG" '^ufw '; t $(( $? == 0 )) "… ohne eigene RTMPS-Unit keine Firewall-Änderung"

# ---- wie im echten Root-Script: alle Wege unter „set -Eeuo pipefail“ (kein stiller Abbruch bei erwarteten Fehlschlägen)
printf '%s' "$PW" > "$T/api/pw"
strict() { ( set -Eeuo pipefail; trap 'echo "ERR Zeile $LINENO: $BASH_COMMAND"' ERR; "$@" ) >"$T/strict.log" 2>&1; }
glive_has_tty() { true; }
for c in "install" "install" "status" "senden an" "senden an unbegrenzt" "senden" "senden aus" "schluessel" "schluessel neu" "schluessel loeschen" "check" "stop" "install" "start" "remove --ja" "install" "remove --ja --daten-loeschen"; do
    [[ "$c" = "senden an"* ]] && touch "$T/active"
    read -r -a w <<<"$c"; FAILS=0; ARGS=("${w[@]}"); strict cmd_ghostlive; t $(( $? == 0 )) "set -e: ghostlive $c ($(tail -n 3 "$T/strict.log"))"
done
ARGS=()

# ---- Einbindung
has "$RSRC" '^gn_modul_ok 83-live\.sh && \. "\$GN_MOD_DIR/83-live\.sh"' && has "$RSRC" '^    ghostlive\) .*cmd_ghostlive'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
has "$RSRC" 'if glive_installed; then \( glive_install \) \|\| warn'; t $(( $? == 0 )) "„ghostnode update“ nur wenn eingerichtet, Fehler stoppt nichts"
eval "$(root_func gn_lock_readonly)"
ro() { ( CMD=ghostlive; ARGS=("$@"); gn_lock_readonly ); }
ro && ro status && ro check && ro logs && ro stop && ro senden && ro senden aus && ro schluessel && ro schluessel status && ro schluessel loeschen && ! ro schluessel neu && ! ro senden an && ! ro install && ! ro start && ! ro remove; t $(( $? == 0 )) "Sperre: Not-Stopp und „senden aus“ warten nie"
has "$RSRC" 'bot ghostlive translate matrix push sky code links' && has "$RSRC" 'fdroid sylvan zugang install cli help admin-geraet'; t $(( $? == 0 )) "Tab-Vervollständigung"
has "$RSRC" 'glive_rtmps_on; then \{ ufw allow "\$GLIVE_RTMPS_PORT/tcp"' && has "$RSRC" 'glive_rtmps_on; then known\+="\$GLIVE_RTMPS_PORT "'; t $(( $? == 0 )) "Firewall-Modul kennt 1936 nur bei eingerichtetem RTMPS"

echo "ghostlive_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
