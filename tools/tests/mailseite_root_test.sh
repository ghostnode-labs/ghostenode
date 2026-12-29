#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für ✉️ „ghostnode mailcow domain seite“ (Block „gn-mailseite“, Modul 89) – nur Attrappen in einem Wegwerf-Ordner.
#  1. an ohne/mit DNS, update wiederholbar, aus, fremder Block, Fehler zurückgenommen  2. Einbindung  3. falls nginx + node da sind: echter Lauf
# Aufruf: bash tools/tests/mailseite_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/89-mailseite.sh"
T=$(mktemp -d); NG_PID=''; FC_PID=''
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
cleanup() { [ -n "$NG_PID" ] && kill "$NG_PID" 2>/dev/null; [ -n "$FC_PID" ] && kill "$FC_PID" 2>/dev/null; rm -rf "${T:?}"; }
trap cleanup EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 89"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck Modul 89 $(head -c 300 "$T/sc")"; fi

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/web/inc/modules" "$T/web/assets/css" "$T/web/assets/img/pages"
MS_NGINX_DIR=$T/nginx; MS_LE_LIVE=$T/le; MS_SOCK=$T/fpm.sock; MS_ACME=$T/acme; WEB_DIR=$T/web
echo '<?php' > "$WEB_DIR/mailstart.php"; echo '<?php' > "$WEB_DIR/inc/modules/mailstart.php"; echo 'body{}' > "$WEB_DIR/assets/css/mailstart.css"
echo '<svg/>' > "$WEB_DIR/assets/img/pages/ghostmail.svg"; echo '<?php geheim' > "$WEB_DIR/admin.php"
eval "$(root_block mailseite)"
eval "$(root_func mcow_domain_cmd)"
declare -F mseite_cmd ms_on ms_off ms_auto ms_status ms_check ms_nginx_conf >/dev/null; t $(( $? == 0 )) "gn-mailseite-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "svc $*" >> "$LOG"; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
CERT_OK=1; certbot() { echo "certbot $*" >> "$LOG"; local h='' sans='' a; [ "$1" != delete ] || { while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && rm -rf "${MS_LE_LIVE:?}/$2"; shift; done; return 0; }
    [ "$CERT_OK" = 1 ] || return 1
    while [ $# -gt 0 ]; do case "$1" in --cert-name) h=$2; shift ;; -d) sans+="DNS:$2, "; shift ;; esac; shift; done
    mkdir -p "$MS_LE_LIVE/$h"; echo "$sans" > "$MS_LE_LIVE/$h/fullchain.pem"; echo x > "$MS_LE_LIVE/$h/privkey.pem"; }
openssl() { local a f=''; while [ $# -gt 0 ]; do [ "$1" = -in ] && f=$2; shift; done; cat "$f"; }
DNS=0; DNSWWW=0; dns_ok() { case "$1" in www.*) [ "$DNSWWW" = 1 ] ;; *) [ "$DNS" = 1 ] ;; esac; }; public_ip() { echo 203.0.113.7; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
INSTALLED=1; mcow_installed() { [ "$INSTALLED" = 1 ]; }; mcow_load() { MCOW_HOST=mail.example.org; }
API=1; mcow_site() { [ "$API" = 1 ] || return 1; printf 'example.org ghostnode an 3\nzweit.test zusatz an 1\n'; }; mcow_site_ok() { true; }
DOMAIN=example.org; ARGS=(); NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx
NG=$MS_NGINX_DIR/sites-available/ghostnode-mailseite-zweit.test.conf
EN=$MS_NGINX_DIR/sites-enabled/ghostnode-mailseite-zweit.test.conf
cmd() { ( mcow_domain_cmd seite "$@" ) >/dev/null 2>&1; }

( ms_auto ); [ ! -e "$CONF_DIR/mailseite.domains" ] && ! has "$LOG" certbot; t $(( $? == 0 )) "update ohne Einrichtung: nichts"
cmd '' status; is "$?" "0" "status ohne Einrichtung läuft"
for d in www.zweit.test 'a b.de' x '-a.de' 'zweit.test;rm' '../etc'; do cmd "$d" an; t $(( $? != 0 )) "Domain abgelehnt: $d"; done
: > "$OUT"; for d in example.org mail.example.org; do cmd "$d" an; t $(( $? != 0 )) "Adresse der Webseite/des Mailservers abgelehnt: $d"; done
: > "$OUT"; cmd fremd.test an; [ $? != 0 ] && has "$OUT" 'keine Domain in Mailcow'; t $(( $? == 0 )) "nur Domains aus Mailcow"
: > "$OUT"; API=0; cmd zweit.test an; [ $? != 0 ] && has "$OUT" 'API nicht erreichbar'; t $(( $? == 0 )) "Mailcow nicht erreichbar: nichts"; API=1
INSTALLED=0; cmd zweit.test an; t $(( $? != 0 )) "ohne Mailcow abgelehnt"; INSTALLED=1
cmd zweit.test quatsch; t $(( $? != 0 )) "unbekanntes Wort abgelehnt"
[ ! -e "$CONF_DIR/mailseite.domains" ] && [ ! -e "$NG" ]; t $(( $? == 0 )) "nichts geschrieben"

# ---- ohne DNS
: > "$OUT"; cmd Zweit.Test an; is "$?" "0" "an ohne DNS läuft durch"
has "$OUT" 'WARN Mail-Startseite: zweit\.test zeigt \(noch\) nicht auf diesen Server'; t $(( $? == 0 )) "klare Meldung"
has "$NG" 'return 503;' && ! has "$NG" 'listen 443' && ! has "$NG" 'fastcgi_pass' && has "$NG" 'server_name zweit\.test;'; t $(( $? == 0 )) "ohne Zertifikat: nur ACME + 503, ohne www"
is "$(cat "$CONF_DIR/mailseite.domains")" "zweit.test" "Domain gemerkt"

# ---- mit DNS, ohne www
DNS=1; : > "$LOG"; ( ms_auto ) >/dev/null 2>&1
has "$LOG" '^certbot certonly --webroot .*--cert-name gn-mailseite-zweit\.test -d zweit\.test$'; t $(( $? == 0 )) "eigenes Zertifikat, www ohne DNS nicht"
! has "$NG" 'www\.zweit' && has "$NG" 'listen 443 ssl;'; t $(( $? == 0 )) "kein www-Block ohne DNS"
# ---- www-DNS kommt dazu
DNSWWW=1; : > "$LOG"; ( ms_auto ) >/dev/null 2>&1
has "$LOG" '\-d zweit\.test -d www\.zweit\.test$' && has "$NG" 'server_name www\.zweit\.test;' && has "$NG" 'return 301 https://zweit\.test\$request_uri;'; t $(( $? == 0 )) "www erst mit DNS: Zertifikat + Umleitung"
is "$(grep -c 'fastcgi_pass' "$NG")" "1" "genau ein Weg zu PHP"
has "$NG" 'location = / \{' && has "$NG" "SCRIPT_FILENAME $WEB_DIR/mailstart\.php;" && has "$NG" 'GN_MAILSTART_DOMAIN zweit\.test;' && has "$NG" 'GN_MAILSTART_SITE https://example\.org;'; t $(( $? == 0 )) "nur die Startseite, Werte aus dem Block"
! has "$NG" 'proxy_pass|try_files|^ *root [^$]*web' && has "$NG" 'location / \{ return 404; \}' && has "$NG" 'acme-challenge'; t $(( $? == 0 )) "kein Proxy, keine Ordnerfreigabe, sonst 404, ACME bleibt"
! has "$NG" 'autoconfig|autodiscover|includeSubDomains' && has "$NG" 'max-age=31536000' && has "$NG" 'X-Frame-Options DENY'; t $(( $? == 0 )) "keine Mail-Namen, HSTS ohne Unterdomains"
cp "$NG" "$T/ng.good"; cp "$NG" "$T/ng.live"; : > "$LOG"; ( ms_auto ) >/dev/null 2>&1; cmp -s "$NG" "$T/ng.good" && ! has "$LOG" certbot; t $(( $? == 0 )) "update wiederholbar, kein neues Zertifikat"
NGINX_OK=0; : > "$OUT"; ( ms_auto ) >/dev/null 2>&1; NGINX_OK=1; cmp -s "$NG" "$T/ng.good" && [ -e "$EN" ] && has "$OUT" 'zurückgenommen'; t $(( $? == 0 )) "nginx-Fehler: alter Block bleibt"
: > "$OUT"; cmd zweit.test status; is "$?" "0" "status läuft"; has "$OUT" 'OK nginx-Block aktiv'; t $(( $? == 0 )) "status zeigt den Block"
: > "$OUT"; ( ms_check ) >/dev/null 2>&1; has "$OUT" 'OK Mail-Startseite: zweit\.test'; t $(( $? == 0 )) "check"

# ---- fremder Block: nie überschreiben
cmd zweit.test aus; [ ! -e "$NG" ] && [ ! -e "$EN" ] && [ ! -e "$MS_LE_LIVE/gn-mailseite-zweit.test" ] && [ -z "$(cat "$CONF_DIR/mailseite.domains")" ]; t $(( $? == 0 )) "aus: Block, eigenes Zertifikat, Eintrag weg"
: > "$OUT"; cmd zweit.test aus; is "$?" "0" "zweites „aus“ harmlos"; has "$OUT" 'nichts geändert'; t $(( $? == 0 )) "…und sagt es"
for line in 'server_name zweit.test;' 'server_name www.zweit.test;' 'server_name .zweit.test;' 'server_name a.test
    zweit.test;'; do
    printf 'server {\n    listen 80;\n    %s\n}\n' "$line" > "$MS_NGINX_DIR/sites-enabled/fremd.conf"
    : > "$OUT"; cmd zweit.test an; [ $? != 0 ] && has "$OUT" 'wird schon von .*fremd\.conf bedient' && [ ! -e "$NG" ] && [ -z "$(cat "$CONF_DIR/mailseite.domains")" ]; t $(( $? == 0 )) "fremder Block: nichts geändert (${line%%$'\n'*})"
done
rm "$MS_NGINX_DIR/sites-enabled/fremd.conf"
printf 'server { server_name autoconfig.zweit.test mail.zweit.test; }\n' > "$MS_NGINX_DIR/sites-enabled/auto.conf"
cmd zweit.test an; is "$?" "0" "autoconfig./mail.-Blöcke stören nicht"; rm "$MS_NGINX_DIR/sites-enabled/auto.conf"; cmd zweit.test aus
echo '# von Hand' > "$NG"; : > "$OUT"; cmd zweit.test an; [ $? != 0 ] && is "$(cat "$NG")" "# von Hand" "gleichnamige fremde Datei bleibt"
cmd zweit.test aus; is "$(cat "$NG")" "# von Hand" "aus räumt nur Eigenes weg"; rm "$NG"
# Block taucht nach dem Einschalten auf: update fasst nichts an
cmd zweit.test an; cp "$NG" "$T/ng.own"; printf 'server { server_name zweit.test; }\n' > "$MS_NGINX_DIR/sites-enabled/fremd.conf"; : > "$OUT"
( ms_auto ) >/dev/null 2>&1; is "$?" "0" "update bricht nie ab"; cmp -s "$NG" "$T/ng.own" && has "$OUT" 'bedient'; t $(( $? == 0 )) "update meldet fremden Block"
rm "$MS_NGINX_DIR/sites-enabled/fremd.conf"; INSTALLED=0; cmd zweit.test aus; [ $? = 0 ] && [ ! -e "$NG" ]; t $(( $? == 0 )) "aus geht auch ohne Mailcow"; INSTALLED=1
: > "$LOG"; ( ms_auto ) >/dev/null 2>&1; [ ! -e "$NG" ]; t $(( $? == 0 )) "update richtet Ausgeschaltetes nicht wieder ein"

# ---- „fueralle“: zweite Adresse für alle (Logik: Webseite – tools/tests/mailzweit_test.php)
mail_domain_ok() { ms_valid "$1"; }; mcow_sync() { echo "sync" >> "$LOG"; }; mcow_site() { echo "site $*" >> "$LOG"; }
for a in 'zweit.test' 'zweit.test vielleicht' 'x an'; do read -r d w <<<"$a"; ( mcow_domain_cmd fueralle "$d" "$w" ) >/dev/null 2>&1; t $(( $? != 0 )) "fueralle abgelehnt: $a"; done
: > "$LOG"; ( mcow_domain_cmd fueralle Zweit.Test an ) >/dev/null 2>&1; is "$(paste -sd'|' "$LOG")" "site domain fueralle zweit.test an|sync" "fueralle: speichern, dann Abgleich"

# ---- 2. Einbindung
has "$RSRC" '^gn_modul_ok 89-mailseite\.sh && \. "\$GN_MOD_DIR/89-mailseite\.sh"'; t $(( $? == 0 )) "Modul geladen"
is "$(grep -c 'ms_auto || true' "$REPO/server/ghostnode-root.sh")" "2" "Teil von install und update"
has "$RSRC" 'want web && ms_check' && has "$RSRC" 'seite DOMAIN an\|aus\|status' && has "$RSRC" 'mcow_domain_cmd "\$\{pos\[1\]:-list\}" "\$\{pos\[2\]:-\}" "\$\{pos\[3\]:-\}"'; t $(( $? == 0 )) "check, Hilfe, Aufruf verdrahtet"

# ---- 3. echtes nginx (nur 127.0.0.1), PHP durch einen FastCGI-Schein ersetzt
NGBIN=$(type -P nginx || true)
if [ -n "$NGBIN" ] && command -v node >/dev/null 2>&1; then
    unset -f nginx openssl
    cat > "$T/fcgi.js" <<'EOS'
const net = require('net');
const len = (b, o) => b[o] >> 7 ? [b.readUInt32BE(o) & 0x7fffffff, o + 4] : [b[o], o + 1];
const rec = (type, data) => { const h = Buffer.alloc(8); h[0] = 1; h[1] = type; h.writeUInt16BE(1, 2); h.writeUInt16BE(data.length, 4); return Buffer.concat([h, data]); };
net.createServer(c => {
    let buf = Buffer.alloc(0), params = Buffer.alloc(0), done = false;
    c.on('data', d => {
        buf = Buffer.concat([buf, d]);
        while (buf.length >= 8 && buf.length >= 8 + buf.readUInt16BE(4) + buf[6]) {
            const type = buf[1], n = buf.readUInt16BE(4), body = buf.subarray(8, 8 + n);
            buf = buf.subarray(8 + n + buf[6]);
            if (type === 4) params = Buffer.concat([params, body]);
            if (type === 5 && n === 0 && !done) {
                done = true; const p = {};
                for (let o = 0; o < params.length;) { let k, v; [k, o] = len(params, o); [v, o] = len(params, o); p[params.toString('utf8', o, o + k)] = params.toString('utf8', o + k, o + k + v); o += k + v; }
                const out = 'Content-Type: text/plain\r\nSet-Cookie: x=1\r\n\r\n' + [p.SCRIPT_FILENAME, p.GN_MAILSTART_DOMAIN, p.GN_MAILSTART_SITE, 'cookie=' + (p.HTTP_COOKIE || '')].join('|');
                c.end(Buffer.concat([rec(6, Buffer.from(out)), rec(3, Buffer.alloc(8))]));
            }
        }
    });
}).listen(process.argv[2]);
EOS
    node "$T/fcgi.js" "$T/fpm.sock" & FC_PID=$!
    port() { node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})'; }
    P=$(port); HP=$(port); L="$MS_LE_LIVE/gn-mailseite-zweit.test"
    mkdir -p "$L" "$T/ngx/tmp" "$T/ngx/logs"
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=zweit.test -addext 'subjectAltName=DNS:zweit.test,DNS:www.zweit.test' -keyout "$L/privkey.pem" -out "$L/fullchain.pem" >/dev/null 2>&1
    cp /etc/nginx/fastcgi_params "$T/ngx/"
    sed -e "s/listen 80;/listen 127.0.0.1:$HP;/" -e "s/listen 443 ssl;/listen 127.0.0.1:$P ssl;/" -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ngx/logs/#" "$T/ng.live" > "$T/ngx/site.conf"
    { echo "daemon off; pid $T/ngx/pid; error_log $T/ngx/logs/main.log crit;"; [ "$(id -u)" = 0 ] && echo "user root;"
      echo "events {}"; echo "http { include /etc/nginx/mime.types; client_body_temp_path $T/ngx/tmp; fastcgi_temp_path $T/ngx/tmp; proxy_temp_path $T/ngx/tmp; uwsgi_temp_path $T/ngx/tmp; scgi_temp_path $T/ngx/tmp;"
      echo "include $T/ngx/site.conf; }"; } > "$T/ngx/nginx.conf"
    "$NGBIN" -p "$T/ngx/" -c "$T/ngx/nginx.conf" > "$T/ngx/start.log" 2>&1 & NG_PID=$!
    for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$P") 2>/dev/null && break; command sleep 0.1; done
    g() { command curl --noproxy '*' -s --path-as-is --cacert "$L/fullchain.pem" --resolve "zweit.test:$P:127.0.0.1" -D "$T/h" -o "$T/b" -w '%{http_code}' "$@"; }
    u="https://zweit.test:$P"
    is "$(g -H 'Cookie: a=b' "$u/")" "200" "nginx: Startseite $(head -c 300 "$T/ngx/start.log")"
    is "$(cat "$T/b")" "$WEB_DIR/mailstart.php|zweit.test|https://example.org|cookie=" "nginx: → mailstart.php ohne Cookie"
    ! grep -qi '^Set-Cookie' "$T/h" && has "$T/h" '^Strict-Transport-Security: max-age=31536000.?$' && has "$T/h" '^X-Content-Type-Options: nosniff'; t $(( $? == 0 )) "nginx: kein Cookie, HSTS, nosniff"
    for p in start.css bild.svg robots.txt; do is "$(g "$u/$p")" "200" "nginx: /$p"; done
    bad=''
    for p in /admin.php /index.php /mailstart.php /inc/modules/mailstart.php /me.php /data/x /.git/config /mail/config-v1.1.xml /autodiscover/autodiscover.xml /../admin.php /%2e%2e/admin.php /favicon.ico; do
        c=$(g "$u$p"); case "$c" in 404|400) ;; *) bad="$bad $p=$c" ;; esac
    done
    is "$bad" "" "nginx: alles andere 404"
    is "$(g -X POST "$u/")" "403" "nginx: kein POST"
    mkdir -p "$MS_ACME/.well-known/acme-challenge"; echo tok > "$MS_ACME/.well-known/acme-challenge/t1"
    is "$(command curl --noproxy '*' -s -H 'Host: zweit.test' "http://127.0.0.1:$HP/.well-known/acme-challenge/t1")" "tok" "nginx: ACME auf Port 80"
    kill "$NG_PID" "$FC_PID" 2>/dev/null; wait "$NG_PID" "$FC_PID" 2>/dev/null; NG_PID=''; FC_PID=''
else
    echo "übersprungen: echter nginx-Lauf (nginx oder node fehlt)"
fi
echo; echo "mailseite (Root-Server): $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
