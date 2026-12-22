#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für 💬 Browser-Chat auf dem Root-Server (Block „gn-gchat“, Modul 77) – nur Attrappen in einem Wegwerf-Ordner:
# nginx/certbot/dns/systemctl sind Platzhalter, nichts unter /etc oder /var.
#  1. einrichten ohne DNS (klare Meldung, nur 503 auf 80, nichts bricht ab), mit DNS (Zertifikat, vhost mit genau der Dateiliste)
#  2. update/auto (wiederholbar, abgewählt bleibt abgewählt), Fehler in nginx wird zurückgenommen, entfernen
#  3. Einbindung: Befehl, Hilfe, Vervollständigung, Optionen, Sperre, install/update, check
#  4. falls nginx + node da sind: der erzeugte Block läuft echt (nur 127.0.0.1) – was ausgeliefert wird und was nicht
# Aufruf: bash tools/tests/gchat_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/77-gchat.sh"
T=$(mktemp -d); NG_PID=''; FC_PID=''
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
cleanup() { [ -n "$NG_PID" ] && kill "$NG_PID" 2>/dev/null; [ -n "$FC_PID" ] && kill "$FC_PID" 2>/dev/null; rm -rf "${T:?}"; }
trap cleanup EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 77)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 77"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 77 $(head -c 300 "$T/sc")"; fi

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/web/inc/data" "$T/web/assets/js" "$T/web/assets/css" "$T/web/assets/img/brand"
GCH_NGINX_DIR=$T/nginx; GCH_LE_LIVE=$T/le; GCH_POOL=$T/pool.conf; GCH_SOCK=$T/fpm.sock; GCH_ACME=$T/acme
WEB_DIR=$T/web
cp "$REPO/inc/data/gchat-files.txt" "$WEB_DIR/inc/data/"
for f in gchat.php gchat-einlass.php gchatapi.php index.php admin.php; do echo '<?php' > "$WEB_DIR/$f"; done
echo 'js' > "$WEB_DIR/assets/js/gc-e2ecore.js"; echo 'css' > "$WEB_DIR/assets/css/gchat.css"; echo 'geheim' > "$WEB_DIR/assets/js/andere.js"; echo 'png' > "$WEB_DIR/assets/img/brand/wolf-32.png"
eval "$(root_func save_kv)"
eval "$(root_block voice)"    # kv_upsert (Block gn-voice)
eval "$(root_block gchat)"
declare -F gch_install gch_update gch_auto gch_status gch_remove gch_check cmd_gchat gch_nginx_conf >/dev/null; t $(( $? == 0 )) "gn-gchat-Block gefunden"
( unset GCH_ENV GCH_NGINX_DIR GCH_LE_LIVE GCH_SOCK GCH_ACME; CONF_DIR=/etc/ghostnode; eval "$(root_block gchat)"
  [ "$GCH_ENV" = /etc/ghostnode/gchat.env ] && [ "$GCH_NGINX_DIR" = /etc/nginx ] && [ "$GCH_SOCK" = /run/php/ghostnode.sock ] && [ "$GCH_ACME" = /var/www/letsencrypt ] ); t $(( $? == 0 )) "Vorgaben: gchat.env, Pool-Socket der Webseite"
GCH_ENV=$CONF_DIR/gchat.env
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
runuser() { echo "runuser $*" >> "$LOG"; }
chown() { :; }; svc() { echo "svc $*" >> "$LOG"; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; [ "$1" != delete ] || return 0; [ "${CERT_OK:-0}" = 1 ] || return 1; local h=${*: -1}; mkdir -p "$GCH_LE_LIVE/$h"; echo x > "$GCH_LE_LIVE/$h/fullchain.pem"; echo x > "$GCH_LE_LIVE/$h/privkey.pem"; }
gch_web_switch_off() { echo "switch-off" >> "$LOG"; }
DNS=0; dns_ok() { [ "$DNS" = 1 ]; }; public_ip() { echo 203.0.113.7; }
php_ver() { echo 8.3; }; nginx_h2_listen() { :; }; nginx_h2_on() { :; }
curl() { echo "curl $*" >> "$LOG"; case "$*" in *index.php) printf 404 ;; *gchatapi.php) printf 405 ;; *) printf 503 ;; esac; }
DOMAIN=example.org; ARGS=(); NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx
printf '[ghostnode]\nuser = ghostnode\nenv[GN_X] = "1"\n' > "$GCH_POOL"
printf "GN_DB='x'\n" > "$CONF_DIR/web.env"
NG=$GCH_NGINX_DIR/sites-available/ghostnode-gchat.conf

# ---- 1. ohne DNS
( gch_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "einrichten ohne DNS läuft durch"
has "$OUT" 'WARN Browser-Chat: dm\.example\.org zeigt \(noch\) nicht auf diesen Server – DNS: A-Eintrag „dm“ \(dm\.example\.org\) → 203\.0\.113\.7'; t $(( $? == 0 )) "ohne DNS: klare Meldung mit Eintrag"
! has "$LOG" '^certbot'; t $(( $? == 0 )) "ohne DNS kein certbot"
has "$NG" 'return 503;' && ! has "$NG" 'listen 443' && ! has "$NG" 'fastcgi_pass'; t $(( $? == 0 )) "ohne Zertifikat: nur ACME + 503, kein PHP über HTTP"
has "$GCH_POOL" '^env\[GN_GCHAT_HOST\] = "dm\.example\.org"$' && has "$GCH_POOL" '^env\[GN_X\]' && has "$CONF_DIR/web.env" "GN_GCHAT_HOST='dm\.example\.org'" && has "$CONF_DIR/web.env" "GN_DB='x'"; t $(( $? == 0 )) "Webseite kennt die Adresse (Pool + web.env, Rest unverändert)"
is "$(stat -c %a "$GCH_ENV")" "640" "gchat.env 0640"
( DNS=0; : > "$OUT"; GCH_ENV=$CONF_DIR/neu.env; gch_auto ); has "$OUT" 'optional, noch nicht eingerichtet' && [ ! -e "$CONF_DIR/neu.env" ]; t $(( $? == 0 )) "update ohne DNS und ohne Einrichtung: nur ein Hinweis"

# ---- 2. mit DNS + Zertifikat
DNS=1; CERT_OK=1; : > "$OUT"; : > "$LOG"
( gch_update ) > "$T/screen.txt" 2>&1; is "$?" "0" "update holt das Zertifikat nach"
has "$LOG" '^certbot certonly --webroot .*--cert-name dm\.example\.org -d dm\.example\.org'; t $(( $? == 0 )) "eigenes Zertifikat für dm"
[ -L "$GCH_NGINX_DIR/sites-enabled/ghostnode-gchat.conf" ] && has "$NG" 'listen 443 ssl;' && has "$NG" 'Strict-Transport-Security "max-age=31536000; includeSubDomains"'; t $(( $? == 0 )) "HTTPS mit HSTS"
# genau die Dateien der Liste, sonst 404
sed -n 's/^\(php\|js\|css\|img\) \(.*\)$/\/\2/p' "$WEB_DIR/inc/data/gchat-files.txt" | LC_ALL=C sort > "$T/soll"
sed -n 's/^ *location = \(\/[^ ]*\) {.*$/\1/p' "$NG" | grep -v '^/$' | LC_ALL=C sort > "$T/ist"
cmp -s "$T/soll" "$T/ist"; t $(( $? == 0 )) "Freigabeliste = inc/data/gchat-files.txt ($(diff "$T/soll" "$T/ist" | head -3))"
has "$NG" 'location / \{ return 404; \}' && ! has "$NG" 'proxy_pass' && ! has "$NG" 'try_files' && ! has "$NG" '^ *root [^$]*web' && ! has "$NG" 'location (~|\^~)'; t $(( $? == 0 )) "sonst 404: keine Muster, kein Proxy, kein Apache, keine Ordnerfreigabe"
is "$(grep -c 'access_log off;' "$NG")" "2" "kein Zugriffsprotokoll (80 + 443)"
! grep -v crit "$NG" | grep -q 'error_log'; t $(( $? == 0 )) "Fehlerprotokoll nur crit"
! grep -qE '\$(request_)?uri\b' "$NG" && has "$NG" 'return 301 https://dm\.example\.org/gchat\.php;'; t $(( $? == 0 )) "Weiterleitung auf https: festes Ziel, nie \$uri oder \$request_uri"
is "$(grep -c 'fastcgi_pass unix:' "$NG")" "3" "PHP nur über die drei Skripte"
has "$NG" "fastcgi_param SCRIPT_FILENAME $WEB_DIR/gchatapi\.php;" && has "$NG" 'client_max_body_size 20m;' && has "$NG" 'fastcgi_param HTTPS on;'; t $(( $? == 0 )) "fester SCRIPT_FILENAME, Uploads nur an der Schnittstelle"
cp "$NG" "$T/ng.good"; ( gch_update ) >/dev/null 2>&1; cmp -s "$NG" "$T/ng.good" && is "$(grep -c GN_GCHAT_HOST "$GCH_POOL")" "1" "update wiederholbar"
NGINX_OK=0; : > "$OUT"; ( gch_update ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && cmp -s "$NG" "$T/ng.good" && has "$OUT" 'fehlerhaft – zurückgenommen'; t $(( $? == 0 )) "nginx -t schlägt fehl → alter Stand zurück"
: > "$OUT"; gch_auto >/dev/null 2>&1; is "$?" "0" "gch_auto bricht das Update nie ab"
has "$OUT" 'WARN Browser-Chat: nicht aktualisiert'; t $(( $? == 0 )) "gch_auto meldet den Fehler"
NGINX_OK=1
# eigene Adresse, nie die der Webseite
: > "$OUT"; ( ARGS=(--host=example.org); gch_host ) >/dev/null 2>&1; t $(( $? != 0 )) "Adresse der Webseite abgelehnt"
( ARGS=(--host=www.example.org); gch_host ) >/dev/null 2>&1; t $(( $? != 0 )) "www der Webseite abgelehnt"
( ARGS=('--host=dm.x;rm'); gch_host ) >/dev/null 2>&1; t $(( $? != 0 )) "ungültige Zeichen abgelehnt"
is "$(ARGS=(--host=Chat.Example.org); gch_host)" "chat.example.org" "--host="
: > "$LOG"; ( gch_status ) > /dev/null 2>&1; has "$LOG" '--resolve dm\.example\.org:443:127\.0\.0\.1' && ! has "$LOG" 'curl .* (-k|--insecure)' && has "$OUT" 'OK andere Seiten: 404'; t $(( $? == 0 )) "status prüft mit geprüftem Zertifikat"
: > "$OUT"; gch_check; has "$OUT" 'OK Browser-Chat: dm\.example\.org'; t $(( $? == 0 )) "check"
: > "$OUT"; ( cmd_gchat ) >/dev/null 2>&1; has "$OUT" '^STEP 💬 Browser-Chat'; t $(( $? == 0 )) "Befehl ohne Unterbefehl = status"
( ARGS=(quatsch); cmd_gchat ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl"
( ARGS=(status --x); cmd_gchat ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannte Option"
cp "$NG" "$T/ng.live"
# leerer Host bricht ab, gchat.env bleibt
cp "$GCH_ENV" "$T/env.before"
for a in einrichten entfernen status update; do ( ARGS=("$a" --host=); cmd_gchat ) >/dev/null 2>&1; [ $? != 0 ] && cmp -s "$GCH_ENV" "$T/env.before" && [ -e "$NG" ]; t $(( $? == 0 )) "--host= leer: $a bricht ab, nichts geändert"; done
( gch_env_write '' 1 ) >/dev/null 2>&1; [ $? != 0 ] && cmp -s "$GCH_ENV" "$T/env.before"; t $(( $? == 0 )) "leere Adresse wird nie gespeichert"
# Kollision mit einem anderen nginx-Block
printf 'server {\n  listen 443 ssl;\n  server_name www.shop.example\n      Chat.Example.org;\n}\n# server_name frei.example.org;\n' > "$GCH_NGINX_DIR/sites-enabled/anderer.conf"
: > "$OUT"; ( ARGS=(einrichten --host=chat.example.org); cmd_gchat ) >/dev/null 2>&1; [ $? != 0 ] && has "$OUT" 'wird schon von .*anderer\.conf bedient' && cmp -s "$GCH_ENV" "$T/env.before" && cmp -s "$NG" "$T/ng.live"; t $(( $? == 0 )) "--host eines anderen Blocks abgelehnt, nichts geändert"
! gch_collision frei.example.org >/dev/null && ! gch_collision dm.example.org >/dev/null && ! gch_collision example.org >/dev/null; t $(( $? == 0 )) "Kommentare und der eigene Block zählen nicht"
rm -f "$GCH_NGINX_DIR/sites-enabled/anderer.conf"
# entfernen: eigenes Zertifikat gezielt
mkcert() { openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=x -addext "subjectAltName=$1" -keyout "$GCH_LE_LIVE/dm.example.org/privkey.pem" -out "$GCH_LE_LIVE/dm.example.org/fullchain.pem" >/dev/null 2>&1; }
GCH_APACHE_DIR=$T/apache; mkdir -p "$GCH_APACHE_DIR"
if command -v openssl >/dev/null 2>&1; then
    mkcert 'DNS:dm.example.org,DNS:example.org'; : > "$LOG"; : > "$OUT"; gch_cert_remove dm.example.org
    ! has "$LOG" '^certbot delete' && has "$OUT" 'WARN Zertifikat für dm\.example\.org bleibt'; t $(( $? == 0 )) "geteiltes Zertifikat: nie löschen, Hinweis"
    mkcert 'DNS:dm.example.org'; echo "ssl_certificate $GCH_LE_LIVE/live/dm.example.org/fullchain.pem;" > "$GCH_NGINX_DIR/sites-enabled/x.conf"; : > "$LOG"; gch_cert_remove dm.example.org
    ! has "$LOG" '^certbot delete'; t $(( $? == 0 )) "von einem anderen Block benutzt: bleibt"
    rm -f "$GCH_NGINX_DIR/sites-enabled/x.conf"
    # wie auf dem Server: sites-enabled enthält nur eine Verknüpfung
    echo "ssl_certificate $GCH_LE_LIVE/live/dm.example.org/fullchain.pem;" > "$GCH_NGINX_DIR/sites-available/fremd.conf"
    ln -s "$GCH_NGINX_DIR/sites-available/fremd.conf" "$GCH_NGINX_DIR/sites-enabled/fremd.conf"; : > "$LOG"; gch_cert_remove dm.example.org
    ! has "$LOG" '^certbot delete'; t $(( $? == 0 )) "Block nur als Verknüpfung in sites-enabled: Zertifikat bleibt"
    rm -f "$GCH_NGINX_DIR/sites-enabled/fremd.conf" "$GCH_NGINX_DIR/sites-available/fremd.conf"
fi
# entfernen mit fremdem --host: nichts anfassen
cp "$GCH_ENV" "$T/env.before"; : > "$LOG"; : > "$OUT"
( ARGS=(entfernen --host=shop.example.org); cmd_gchat ) >/dev/null 2>&1; [ $? != 0 ] && cmp -s "$GCH_ENV" "$T/env.before" && cmp -s "$NG" "$T/ng.live" && ! has "$LOG" '^certbot delete|^switch-off' && has "$OUT" 'gilt nur für die eingerichtete Adresse dm\.example\.org'; t $(( $? == 0 )) "entfernen --host=fremd: abgelehnt, nichts geändert"
( GCH_ENV=$CONF_DIR/leer.env; : > "$LOG"; ARGS=(entfernen); cmd_gchat ) >/dev/null 2>&1; [ $? != 0 ] && [ ! -e "$CONF_DIR/leer.env" ] && [ -e "$NG" ]; t $(( $? == 0 )) "entfernen ohne gespeicherte Adresse: nichts entfernt"
: > "$LOG"; : > "$OUT"
( ARGS=(entfernen); cmd_gchat ) >/dev/null 2>&1; is "$?" "0" "entfernen"
has "$LOG" '^switch-off$'; t $(( $? == 0 )) "entfernen schaltet den Schalter aus"
command -v openssl >/dev/null 2>&1 && { has "$LOG" '^certbot delete --non-interactive --cert-name dm\.example\.org$'; t $(( $? == 0 )) "eigenes Zertifikat gezielt gelöscht"; }
[ ! -e "$NG" ] && [ ! -e "$GCH_NGINX_DIR/sites-enabled/ghostnode-gchat.conf" ] && ! has "$GCH_POOL" 'GN_GCHAT_HOST' && ! has "$CONF_DIR/web.env" 'GN_GCHAT_HOST'; t $(( $? == 0 )) "entfernen: vhost und Werte der Webseite weg"
: > "$OUT"; : > "$LOG"; gch_auto; [ ! -e "$NG" ] && ! grep -v '^$' "$LOG" | grep -q .; t $(( $? == 0 )) "abgewählt bleibt beim update abgewählt"
( ARGS=(einrichten); cmd_gchat ) >/dev/null 2>&1; [ -e "$NG" ] && [ "$(gch_val GCHAT_AUS)" = 0 ]; t $(( $? == 0 )) "einrichten holt es zurück"

# ---- 3. Einbindung
has "$RSRC" '^gn_modul_ok 77-gchat\.sh && \. "\$GN_MOD_DIR/77-gchat\.sh"' && has "$RSRC" '^    gchat\) \[ -f "\$CONF" \].*cmd_gchat ;;'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
is "$(grep -c 'gch_auto || true' "$REPO/server/ghostnode-root.sh")" "2" "Teil von install und update"
has "$RSRC" 'gch_check   # ' && has "$RSRC" '\[ "\$CMD" = gchat \] && continue' && has "$RSRC" 'compgen -W "gchat update ' && has "$RSRC" 'compgen -W "status einrichten update entfernen"' && has "$RSRC" '^  gchat \[status\|einrichten\|update\|entfernen\]'; t $(( $? == 0 )) "check, Optionen, Vervollständigung, Hilfe"
eval "$(root_func gn_lock_readonly)"
( CMD=gchat; ARGS=(); gn_lock_readonly ) && ( CMD=gchat; ARGS=(status); gn_lock_readonly ) && ! ( CMD=gchat; ARGS=(einrichten); gn_lock_readonly ) && ! ( CMD=gchat; ARGS=(entfernen); gn_lock_readonly ); t $(( $? == 0 )) "status liest nur, der Rest nimmt die globale Sperre"

# ---- 4. echtes nginx (nur 127.0.0.1), PHP durch einen FastCGI-Schein ersetzt, der die übergebenen Parameter zurückgibt
NGBIN=$(type -P nginx || true)
if [ -n "$NGBIN" ] && command -v node >/dev/null 2>&1 && command -v openssl >/dev/null 2>&1; then
    unset -f curl nginx
    cat > "$T/fcgi.js" <<'EOS'
const net = require('net');
const len = (b, o) => b[o] >> 7 ? [b.readUInt32BE(o) & 0x7fffffff, o + 4] : [b[o], o + 1];
const rec = (type, data) => { const h = Buffer.alloc(8); h[0] = 1; h[1] = type; h.writeUInt16BE(1, 2); h.writeUInt16BE(data.length, 4); return Buffer.concat([h, data]); };
net.createServer(c => {
    let buf = Buffer.alloc(0), params = Buffer.alloc(0), done = false, got = 0;
    c.on('data', d => {
        buf = Buffer.concat([buf, d]);
        while (buf.length >= 8 && buf.length >= 8 + buf.readUInt16BE(4) + buf[6]) {
            const type = buf[1], n = buf.readUInt16BE(4), body = buf.subarray(8, 8 + n);
            buf = buf.subarray(8 + n + buf[6]);
            if (type === 4) params = Buffer.concat([params, body]);
            if (type === 5) got += n;
            if (type === 5 && n === 0 && !done) {
                done = true; const p = {};
                for (let o = 0; o < params.length;) { let k, v; [k, o] = len(params, o); [v, o] = len(params, o); p[params.toString('utf8', o, o + k)] = params.toString('utf8', o + k, o + k + v); o += k + v; }
                const out = 'Content-Type: text/plain\r\n\r\n' + [p.SCRIPT_FILENAME, p.HTTPS, p.GN_GCHAT_HOST, p.QUERY_STRING].join(' ') + (got ? ' body=' + got : '');
                c.end(Buffer.concat([rec(6, Buffer.from(out)), rec(3, Buffer.alloc(8))]));
            }
        }
    });
}).listen(process.argv[2]);
EOS
    node "$T/fcgi.js" "$T/fpm.sock" & FC_PID=$!
    P=$(node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})')
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=dm.example.org -addext 'subjectAltName=DNS:dm.example.org' \
        -keyout "$GCH_LE_LIVE/dm.example.org/privkey.pem" -out "$GCH_LE_LIVE/dm.example.org/fullchain.pem" >/dev/null 2>&1
    mkdir -p "$T/ngx/tmp" "$T/ngx/logs"; cp /etc/nginx/fastcgi_params "$T/ngx/"
    HP=$(node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})')
    awk '/^server \{/ {n++} n == 1' "$T/ng.live" | sed -e "s/listen 80;/listen 127.0.0.1:$HP;/" -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ngx/logs/#" > "$T/ngx/http.conf"
    awk '/^server \{/ {n++} n == 2' "$T/ng.live" | sed -e "s/listen 443 ssl;/listen 127.0.0.1:$P ssl;/" -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ngx/logs/#" > "$T/ngx/site.conf"
    { echo "daemon off; pid $T/ngx/pid; error_log $T/ngx/logs/main.log crit;"; [ "$(id -u)" = 0 ] && echo "user root;"
      echo "events {}"; echo "http { include /etc/nginx/mime.types; client_body_temp_path $T/ngx/tmp; fastcgi_temp_path $T/ngx/tmp; proxy_temp_path $T/ngx/tmp; uwsgi_temp_path $T/ngx/tmp; scgi_temp_path $T/ngx/tmp;"
      echo "include $T/ngx/http.conf; include $T/ngx/site.conf; }"; } > "$T/ngx/nginx.conf"
    "$NGBIN" -p "$T/ngx/" -c "$T/ngx/nginx.conf" > "$T/ngx/start.log" 2>&1 & NG_PID=$!
    for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$P") 2>/dev/null && break; command sleep 0.1; done
    g() { command curl --noproxy '*' -s --path-as-is --cacert "$GCH_LE_LIVE/dm.example.org/fullchain.pem" --resolve "dm.example.org:$P:127.0.0.1" -D "$T/h" -o "$T/b" -w '%{http_code}' "$@"; }
    u="https://dm.example.org:$P"
    is "$(g "$u/gchat.php?a=1")" "200" "nginx: gchat.php geht an PHP $(head -c 300 "$T/ngx/start.log")"
    is "$(cat "$T/b")" "$WEB_DIR/gchat.php on dm.example.org a=1" "nginx: fester Skriptpfad, HTTPS, Adresse"
    is "$(g "$u/assets/js/gc-e2ecore.js?v=1")" "200" "nginx: Chat-Skript"
    has "$T/h" '^Content-Type: text/javascript' && has "$T/h" "^Content-Security-Policy: default-src 'none'" && has "$T/h" '^X-Content-Type-Options: nosniff' && has "$T/h" '^Strict-Transport-Security'; t $(( $? == 0 )) "nginx: Kopfzeilen der Dateien"
    is "$(g "$u/assets/css/gchat.css")" "200" "nginx: Stil"
    is "$(g "$u/assets/img/brand/wolf-32.png")" "200" "nginx: Bild"
    is "$(g -X POST "$u/assets/js/gc-e2ecore.js")" "403" "nginx: Dateien nur lesen"
    bad=''
    for p in /index.php /admin.php /inc/data/gchat-files.txt /data/config.php /assets/js/andere.js /gchat.php/x /gchat.php/../admin.php /assets/js/../../admin.php /assets/js/%2e%2e/%2e%2e/admin.php \
             /gchat-gate.php /nexuschat.php /.git/config /favicon.ico /GCHAT.PHP /assets/js/ /assets/ /community.php; do
        c=$(g "$u$p"); case "$c" in 404|400) ;; 200) has "$T/b" "^$WEB_DIR/(gchat|gchatapi|gchat-einlass)\.php " || bad="$bad $p=$c" ;; *) bad="$bad $p=$c" ;; esac
        grep -q 'geheim\|<?php' "$T/b" && bad="$bad $p=Inhalt"
    done
    is "$bad" "" "nginx: alles andere 404"
    is "$(g "$u/admin.php")" "404" "nginx: admin.php ausdrücklich 404"
    for p in '/%0d%0aSet-Cookie:%20boese=1' '/a%0d%0aLocation:%20https://boese.example' '/x?y=%0d%0aSet-Cookie:%20boese=1' '/gchat.php%0d%0aX-Boese:%201'; do
        command curl --noproxy '*' -s --path-as-is -D "$T/h" -o "$T/b" -H 'Host: dm.example.org' "http://127.0.0.1:$HP$p"
        has "$T/h" '^HTTP/1\.1 301' && has "$T/h" '^Location: https://dm\.example\.org/gchat\.php.?$' && ! grep -qiE '^(Set-Cookie|X-Boese)' "$T/h" && [ "$(grep -ci '^Location' "$T/h")" = 1 ]
        t $(( $? == 0 )) "nginx Port 80: keine eingeschleusten Kopfzeilen ($p)"
    done
    head -c 2900000 /dev/zero | tr '\0' 'A' > "$T/big"
    is "$(g -X POST -H 'Content-Type: application/json' -H 'Expect:' --data-binary "@$T/big" "$u/gchatapi.php?a=backup_put")" "200" "nginx: Sicherung nahe 2 MB (2,9 MB Anfrage) geht durch"
    has "$T/b" ' body=2900000$'; t $(( $? == 0 )) "nginx: der Inhalt kommt vollständig bei PHP an"
    g "$u/gchat-einlass.php?t=TICKET123" >/dev/null; ! grep -rq 'TICKET123' "$T/ngx/logs"; t $(( $? == 0 )) "nginx: Ticket steht in keinem Protokoll"
    kill "$NG_PID" "$FC_PID" 2>/dev/null; wait "$NG_PID" "$FC_PID" 2>/dev/null; NG_PID=''; FC_PID=''
else
    echo "übersprungen: echter nginx-Lauf (nginx, node oder openssl fehlt)"
fi

echo; echo "gchat (Root-Server): $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
