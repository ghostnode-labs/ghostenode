#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für „ghostnode loona domain“ (Block „gn-loona“, Modul 91) – nur Attrappen in einem Wegwerf-Ordner, Domains nur Beispiele.
#  1. an/aus/update/Kollision/Ablehnung  2. Einbindung, Lockdown  3. falls nginx + php-cgi da sind: echter Lauf mit Wortsuche über alle Antworten
# Aufruf: bash tools/tests/loona_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/91-loona.sh"
T=$(mktemp -d); NG_PID=''; FC_PID=''
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
cleanup() { [ -n "$NG_PID" ] && kill "$NG_PID" 2>/dev/null; [ -n "$FC_PID" ] && kill "$FC_PID" 2>/dev/null; rm -rf "${T:?}"; }
trap cleanup EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 91"
if command -v shellcheck >/dev/null 2>&1; then LC_ALL=C.UTF-8 shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck Modul 91 $(head -c 300 "$T/sc")"; fi

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; WEB_DIR=$T/web; mkdir -p "$WEB_DIR"
cp -r "$REPO/loona.php" "$REPO/inc" "$REPO/assets" "$WEB_DIR/"; echo '<?php echo "geheim";' > "$WEB_DIR/admin.php"
MS_NGINX_DIR=$T/nginx; MS_LE_LIVE=$T/le; MS_SOCK=$T/fpm.sock; MS_ACME=$T/acme
eval "$(root_block mailseite)"
eval "$(root_block loona)"
declare -F cmd_loona lo_on lo_off lo_auto lo_status lo_check lo_nginx_conf >/dev/null; t $(( $? == 0 )) "gn-loona-Block gefunden"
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
chown() { :; }
DNS=0; DNSWWW=0; dns_ok() { case "$1" in www.*) [ "$DNSWWW" = 1 ] ;; *) [ "$DNS" = 1 ] ;; esac; }; public_ip() { echo 203.0.113.7; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
mcow_installed() { true; }; mcow_load() { MCOW_HOST=post.example.net; }
DOMAIN=example.org; ARGS=(); NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx; APP_USER=root
D=loona.example
NG=$MS_NGINX_DIR/sites-available/ghostnode-loona-$D.conf
EN=$MS_NGINX_DIR/sites-enabled/ghostnode-loona-$D.conf
PUB=$CONF_DIR/loona.public
cmd() { ( ARGS=(domain "$@"); cmd_loona ) >/dev/null 2>&1; }
ms_code() { echo 200; }   # „status“ fragt hier nichts über das Netz ab

# ---- 1. ohne Einrichtung, Ablehnungen
( lo_auto ); [ ! -e "$CONF_DIR/loona.domains" ] && ! has "$LOG" certbot; t $(( $? == 0 )) "update ohne Einrichtung: nichts"
cmd; is "$?" "0" "status ohne Einrichtung läuft"
for d in www.loona.example 'a b.de' x '-a.de' 'loona.example;rm' '../etc'; do cmd "$d" an; t $(( $? != 0 )) "Domain abgelehnt: $d"; done
for d in example.org loona.example.org a.b.example.org post.example.net; do : > "$OUT"; cmd "$d" an; [ $? != 0 ] && has "$OUT" 'gehört schon zur Webseite oder zum Mailserver'; t $(( $? == 0 )) "Webseite/Unterdomain/Mailserver abgelehnt: $d"; done
cmd $D quatsch; t $(( $? != 0 )) "unbekanntes Wort abgelehnt"
( ARGS=(quatsch); cmd_loona ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl abgelehnt"
[ ! -e "$CONF_DIR/loona.domains" ] && [ ! -e "$NG" ] && [ ! -e "$PUB" ]; t $(( $? == 0 )) "nichts geschrieben"

# ---- ohne DNS
: > "$OUT"; cmd Loona.Example an; is "$?" "0" "an ohne DNS läuft durch"
has "$OUT" 'WARN Eigene Domain: loona\.example zeigt \(noch\) nicht auf diesen Server'; t $(( $? == 0 )) "klare Meldung"
has "$NG" 'return 503;' && ! has "$NG" 'listen 443' && ! has "$NG" 'fastcgi_pass' && [ ! -e "$PUB" ]; t $(( $? == 0 )) "ohne Zertifikat: nur ACME + 503, Webseite erfährt nichts"
is "$(cat "$CONF_DIR/loona.domains")" "$D" "Domain gemerkt"
: > "$OUT"; cmd zwei.example an; [ $? != 0 ] && has "$OUT" 'Schon eine andere Domain'; t $(( $? == 0 )) "nur eine Domain"

# ---- mit DNS, dann www
DNS=1; : > "$LOG"; ( lo_auto ) >/dev/null 2>&1
has "$LOG" '^certbot certonly --webroot .*--cert-name gn-loona-loona\.example -d loona\.example$'; t $(( $? == 0 )) "eigenes Zertifikat nur für diese Domain"
is "$(cat "$PUB" 2>/dev/null)" "$D" "öffentliche Datei für die Webseite"; is "$(stat -c %a "$PUB")" "640" "Datei nur für root und Web"
! has "$NG" 'www\.loona' && has "$NG" 'listen 443 ssl;'; t $(( $? == 0 )) "kein www-Block ohne DNS"
DNSWWW=1; : > "$LOG"; ( lo_auto ) >/dev/null 2>&1
has "$LOG" '\-d loona\.example -d www\.loona\.example$' && has "$NG" 'server_name www\.loona\.example;' && has "$NG" 'return 301 https://loona\.example\$request_uri;'; t $(( $? == 0 )) "www erst mit DNS: Umleitung"
seiten=$(lo_seiten); [[ "$seiten" =~ ^[a-z]+(\|[a-z]+)+$ ]] && [[ "|$seiten|" == *'|ueber|'* ]] && [[ "|$seiten|" != *'|start|'* ]] && [[ "|$seiten|" != *flausch* ]]; t $(( $? == 0 )) "Unterseiten aus LOONA_SEITEN ($seiten)"
is "$(printf '%s\n' "$seiten" | tr '|' '\n' | wc -l)" "$(php -r 'require $argv[1]; echo count(LOONA_SEITEN) - 1;' "$WEB_DIR/inc/data/loona/seite.php")" "alle Unterseiten in der Liste"
grep -qF "location ~ \"^/($seiten)\$\"" "$NG"; t $(( $? == 0 )) "nginx-Positivliste"
! has "$NG" 'proxy_pass|try_files|alias|^ *root [^$]*web|includeSubDomains' && has "$NG" 'Referrer-Policy no-referrer' && has "$NG" "default-src 'none'" && ! has "$NG" 'unsafe-inline'; t $(( $? == 0 )) "keine Freigaben, strenge Köpfe"
is "$(grep -c 'access_log off;' "$NG")" "$(grep -c '^server {' "$NG")" "Zugriffsprotokoll überall aus"
is "$LO_LEER" "$(php -r 'require $argv[1]; echo LOONA_LEER;' "$WEB_DIR/inc/data/loona/domain.php")" "gleiche neutrale Antwort in nginx und PHP"
cp "$NG" "$T/ng.live"; : > "$LOG"; ( lo_auto ) >/dev/null 2>&1; cmp -s "$NG" "$T/ng.live" && ! has "$LOG" certbot; t $(( $? == 0 )) "update wiederholbar, kein neues Zertifikat"
NGINX_OK=0; : > "$OUT"; ( lo_auto ) >/dev/null 2>&1; NGINX_OK=1; cmp -s "$NG" "$T/ng.live" && [ -e "$EN" ] && has "$OUT" 'zurückgenommen' && [ -s "$PUB" ]; t $(( $? == 0 )) "nginx-Fehler: alter Block bleibt"
: > "$OUT"; cmd $D status; is "$?" "0" "status läuft"; has "$OUT" 'OK nginx-Block aktiv' && has "$OUT" 'OK Webseite kennt die Domain'; t $(( $? == 0 )) "status zeigt den Stand"
: > "$OUT"; ( lo_check ) >/dev/null 2>&1; has "$OUT" 'OK Persönliche Seite: loona\.example'; t $(( $? == 0 )) "check"
is "$(ms_name x) $(ms_cert_name x)" "ghostnode-mailseite-x gn-mailseite-x" "Namen der Mail-Startseite unverändert"

# ---- aus, fremde Blöcke
cmd $D aus; [ ! -e "$NG" ] && [ ! -e "$EN" ] && [ ! -e "$MS_LE_LIVE/gn-loona-$D" ] && [ ! -e "$PUB" ] && [ -z "$(cat "$CONF_DIR/loona.domains")" ]; t $(( $? == 0 )) "aus: Block, Zertifikat, Einträge weg"
cmd $D aus; is "$?" "0" "zweites „aus“ harmlos"
for line in 'server_name loona.example;' 'server_name www.loona.example;' 'server_name .loona.example;'; do
    printf 'server {\n    listen 80;\n    %s\n}\n' "$line" > "$MS_NGINX_DIR/sites-enabled/fremd.conf"
    : > "$OUT"; cmd $D an; [ $? != 0 ] && has "$OUT" 'wird schon von .*fremd\.conf bedient' && [ ! -e "$NG" ] && [ ! -e "$PUB" ]; t $(( $? == 0 )) "fremder Block: nichts geändert ($line)"
done
rm "$MS_NGINX_DIR/sites-enabled/fremd.conf"
printf '# erzeugt von ghostnode-root.sh – ✉️ GhostMail-Startseite\nserver { server_name loona.example; }\n' > "$MS_NGINX_DIR/sites-enabled/ghostnode-mailseite-$D.conf"
: > "$OUT"; cmd $D an; [ $? != 0 ] && has "$OUT" 'mailseite' && [ ! -e "$NG" ]; t $(( $? == 0 )) "Mail-Startseite auf derselben Domain: abgelehnt"
rm "$MS_NGINX_DIR/sites-enabled/ghostnode-mailseite-$D.conf"
cmd $D an; printf 'server { server_name loona.example; }\n' > "$MS_NGINX_DIR/sites-enabled/fremd.conf"; ( lo_auto ) >/dev/null 2>&1; [ $? = 0 ] && [ ! -e "$PUB" ]; t $(( $? == 0 )) "späterer fremder Block: keine Weiterleitung mehr"
rm "$MS_NGINX_DIR/sites-enabled/fremd.conf"; cmd $D aus

# ---- 2. Einbindung
has "$RSRC" '^gn_modul_ok 91-loona\.sh && \. "\$GN_MOD_DIR/91-loona\.sh"'; t $(( $? == 0 )) "Modul geladen"
is "$(grep -c 'lo_auto || true' "$REPO/server/ghostnode-root.sh")" "2" "Teil von install und update"
has "$RSRC" 'lo_check' && has "$RSRC" 'loona domain <domain> an\|aus\|status' && has "$RSRC" 'cmd_loona ;;'; t $(( $? == 0 )) "check, Hilfe, Aufruf verdrahtet"
# Lockdown: die Domain zeigt nie die 503-Seite der Webseite
(
    eval "$(root_block lockdown)"; LD_HTTP_PORT=81; LD_HTTPS_PORT=444
    ld_503_page() { echo "$T/seite503/503.html"; }
    ld_certs() { printf '%s\t%s\n' "$T/le/ghostnode" 'example.org' "$T/le/gn-loona-loona.example" 'loona.example'; }
    ld_nginx_text > "$T/ld.conf"
)
awk '/^server \{/{n++} n {print > (d "/ld." n)}' d="$T" "$T/ld.conf"
bad=0; n=0; for f in "$T"/ld.[0-9]*; do if grep -q 'server_name loona\.example;' "$f"; then n=$((n+1)); if grep -qE 'seite503|__gn_lockdown' "$f"; then bad=1; fi; fi; done
[ "$n" = 2 ] && [ "$bad" = 0 ]; t $(( $? == 0 )) "Lockdown: eigene Domain neutral auf 80 und 443 ($n Blöcke)"

# ---- 3. echtes nginx + echtes PHP (FastCGI, nur 127.0.0.1/Unix-Socket), Wegwerf-Datenbank
NGBIN=$(type -P nginx || true); CGI=$(type -P php-cgi || true)
if [ -n "$NGBIN" ] && [ -n "$CGI" ] && command -v node >/dev/null 2>&1; then
    DNS=1; DNSWWW=1; cmd $D an; cp "$NG" "$T/ng.live"
    unset -f nginx openssl chown
    setze() { ( cd "$WEB_DIR" && php -r '$_SERVER["REMOTE_ADDR"]="127.0.0.1"; require "inc/core/pages.php"; if (!auth_configured()) auth_create("besitzerin", "Test-Passwort-123!", 1, "Zzklarname Testperson"); set_setting("loona_public", $argv[1]);' "$1" ) >/dev/null 2>&1; }
    setze 0; t $(( $? == 0 )) "Test-Datenbank angelegt"
    PHP_FCGI_CHILDREN=2 "$CGI" -d display_errors=0 -b "$MS_SOCK" > "$T/cgi.log" 2>&1 & FC_PID=$!
    port() { node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})'; }
    P=$(port); HP=$(port); L="$MS_LE_LIVE/gn-loona-$D"
    mkdir -p "$L" "$T/ngx/tmp" "$T/ngx/logs"
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=$D -addext "subjectAltName=DNS:$D,DNS:www.$D" -keyout "$L/privkey.pem" -out "$L/fullchain.pem" >/dev/null 2>&1
    cp /etc/nginx/fastcgi_params "$T/ngx/"
    sed -e "s/listen 80;/listen 127.0.0.1:$HP;/" -e "s/listen 443 ssl;/listen 127.0.0.1:$P ssl;/" -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ngx/logs/#" -e 's#rate=10r/s#rate=1000r/s#' -e 's/burst=40/burst=1000/' "$T/ng.live" > "$T/ngx/site.conf"
    { echo "daemon off; pid $T/ngx/pid; error_log $T/ngx/logs/main.log crit;"; [ "$(id -u)" = 0 ] && echo "user root;"
      echo "events {}"; echo "http { include /etc/nginx/mime.types; client_body_temp_path $T/ngx/tmp; fastcgi_temp_path $T/ngx/tmp; proxy_temp_path $T/ngx/tmp; uwsgi_temp_path $T/ngx/tmp; scgi_temp_path $T/ngx/tmp;"
      echo "include $T/ngx/site.conf; }"; } > "$T/ngx/nginx.conf"
    "$NGBIN" -p "$T/ngx/" -c "$T/ngx/nginx.conf" > "$T/ngx/start.log" 2>&1 & NG_PID=$!
    for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$P") 2>/dev/null && [ -S "$MS_SOCK" ] && break; command sleep 0.1; done
    ALLE=$T/alle.txt; : > "$ALLE"
    g() { command curl --noproxy '*' -s --path-as-is --cacert "$L/fullchain.pem" --resolve "$D:$P:127.0.0.1" --resolve "www.$D:$P:127.0.0.1" -D "$T/h" -o "$T/b" -w '%{http_code}' "$@"; cat "$T/h" "$T/b" >> "$ALLE" 2>/dev/null; }
    u="https://$D:$P"
    is "$(g "$u/")" "404" "versteckt: / → 404 $(head -c 300 "$T/ngx/start.log")"
    is "$(cat "$T/b")" "$LO_LEER" "versteckt: neutrale Seite"
    cp "$T/b" "$T/leer"
    for p in ueber kontakt a/stil.css a/bild.svg gibtsnicht admin.php; do c=$(g "$u/$p"); [ "$c" = 404 ] && cmp -s "$T/b" "$T/leer"; t $(( $? == 0 )) "versteckt: /$p gleich wie jede fehlende Adresse ($c)"; done
    setze 1
    : > "$T/seiten"
    for p in '' $(printf '%s' "$seiten" | tr '|' ' '); do
        c=$(g -H 'Cookie: GHOSTNODE=abc; __Host-GHOSTNODE=abc' "$u/$p"); [ "$c" = 200 ] || echo "$p=$c" >> "$T/seiten"; cp "$T/b" "$T/seite-${p:-start}"
        ! grep -qiE '^(Set-Cookie|X-Powered-By):' "$T/h" || echo "$p:cookie" >> "$T/seiten"
        ! grep -qE '<form|lo-chefin|lo-bearbeiten| style=|<style|<script>|data-no-sitenav|loona\.php|<!--' "$T/b" || echo "$p:inhalt" >> "$T/seiten"
        grep -q '</html>' "$T/b" || echo "$p:abgebrochen" >> "$T/seiten"
    done
    is "$(cat "$T/seiten")" "" "öffentlich: alle Unterseiten 200, nur Lesen, ohne Cookie und Inline"
    has "$T/seite-ueber" "<link rel=\"canonical\" href=\"https://$D/ueber\">" && has "$T/seite-ueber" "og:url\" content=\"https://$D/ueber\"" && has "$T/seite-start" "href=\"https://$D/\"" && has "$T/seite-start" 'href="/ueber"'; t $(( $? == 0 )) "schöne Adressen, canonical und og:url auf die Domain"
    has "$T/seite-privatsphaere" 'keine Cookies, führt keine Statistik' && has "$T/seite-privatsphaere" 'keine Zugriffsprotokolle'; t $(( $? == 0 )) "Privatsphäre: Absatz zum Besuch"
    bad=''; for a in $(grep -ohE '(href|src)="/[^"]*"' "$T"/seite-* | sed 's/^[a-z]*="//; s/"$//; s/#.*//' | sort -u); do c=$(g "$u$a"); [ "$c" = 200 ] || bad="$bad $a=$c"; done; is "$bad" "" "alle eigenen Verweise laden"
    c=$(g "$u/a/b-hii.webp?v=1"); [ "$c" = 200 ] && [ "$(head -c 4 "$T/b")" = RIFF ]; t $(( $? == 0 )) "/a/b-hii.webp liefert das Bild ($c)"
    for p in a/b-nichts.webp a/b-HII.webp a/b-..%2fref.webp a/hii.webp assets/img/loona/hii.webp; do c=$(g "$u/$p"); [ "$c" = 404 ] && cmp -s "$T/b" "$T/leer"; t $(( $? == 0 )) "/$p → neutrale 404 ($c)"; done
    for p in grund.css stil.css menue.js bild.svg; do c=$(g "$u/a/$p?v=1"); cp "$T/b" "$T/d-$p"; [ "$c" = 200 ] && [ -s "$T/b" ] && ! grep -qE '/\*|<!--|SPDX|^\s*//' "$T/b"; t $(( $? == 0 )) "/a/$p ohne Kommentare ($c)"; done
    g "$u/a/grund.css" >/dev/null; has "$T/h" '^Content-Type: text/css' && ! has "$T/b" '\.gn-|--gn-'; t $(( $? == 0 )) "Grund-Stil: Typ und neutrale Namen"
    cp "$T/d-menue.js" "$T/d.js"; node --check "$T/d.js" 2>/dev/null; t $(( $? == 0 )) "bereinigtes Skript ist gültig"
    g "$u/" >/dev/null
    has "$T/h" '^Content-Security-Policy: default-src .none.; style-src .self.; script-src .self.; img-src .self.' && has "$T/h" '^Referrer-Policy: no-referrer' && has "$T/h" '^Strict-Transport-Security: max-age=31536000.?$' && has "$T/h" '^X-Frame-Options: DENY' && has "$T/h" '^Server: nginx.?$'; t $(( $? == 0 )) "Kopfzeilen"
    is "$(grep -ciE '^Content-Security-Policy|^Strict-Transport' "$T/h")" "2" "Köpfe nur einmal"
    bad=''
    for p in admin.php loona.php 'loona.php?seite=ueber' start flauschbande ueber/ Ueber inc/data/loona/seite.php inc/core/common.php assets/css/loona.css assets/css/hig.css data/config.php .git/config robots.txt favicon.ico a/ a/x.css /../admin.php %2e%2e/admin.php errors/503.html; do
        c=$(g "$u/$p"); case "$c" in 404|400) ;; *) bad="$bad $p=$c" ;; esac
    done
    is "$bad" "" "alles andere 404"
    is "$(g -X POST -d aktion=sichtbar -d wert=0 "$u/")" "403" "kein POST"; is "$(g -X DELETE "$u/ueber")" "403" "kein DELETE"
    is "$(g -I "$u/ueber")" "200" "HEAD geht"
    is "$(g -H 'Host: LOONA.EXAMPLE:1234' "$u/ueber")" "200" "Host-Kopf in anderer Schreibweise"; ! has "$T/b" ':1234|LOONA\.EXAMPLE' && has "$T/b" "href=\"https://$D/ueber\""; t $(( $? == 0 )) "…Adressen kommen nie aus dem Kopf"
    is "$(g "https://www.$D:$P/ueber")" "301" "www leitet um"; has "$T/h" "^Location: https://$D/ueber"; t $(( $? == 0 )) "…auf die Domain"
    is "$(g -H "Host: $D" "http://127.0.0.1:$HP/ueber")" "301" "Port 80 leitet um"
    mkdir -p "$MS_ACME/.well-known/acme-challenge"; echo tok > "$MS_ACME/.well-known/acme-challenge/t1"
    is "$(command curl --noproxy '*' -s -H "Host: $D" "http://127.0.0.1:$HP/.well-known/acme-challenge/t1")" "tok" "ACME auf Port 80"
    mv "$WEB_DIR/data" "$T/data.weg"; : > "$WEB_DIR/data"
    c=$(g "$u/ueber"); case "$c" in 404|500|503) t 1 "" ;; *) t 0 "ohne Datenbank: Status $c" ;; esac
    ! has "$T/b" 'Warning|Fatal|sqlite|/data'; t $(( $? == 0 )) "ohne Datenbank: nur neutrale Antwort ($(head -c 200 "$T/b"))"; rm "$WEB_DIR/data"; mv "$T/data.weg" "$WEB_DIR/data"
    grep -niE 'ghost|gravatar|github|nexus|sitenav|csrf|spdx|agpl|lizenz|besitzerin|zzklarname|(^|[^a-z])gn[-_]|--gn|X-Powered-By|Set-Cookie' "$ALLE" > "$T/verrat.txt"
    is "$(head -c 600 "$T/verrat.txt")" "" "keine verräterischen Wörter in allen Antworten ($(wc -l < "$ALLE") Zeilen geprüft)"
    [ -z "$(cat "$T"/ngx/logs/*access* 2>/dev/null)" ]; t $(( $? == 0 )) "kein Zugriffsprotokoll"
    kill "$NG_PID" "$FC_PID" 2>/dev/null; wait "$NG_PID" "$FC_PID" 2>/dev/null; NG_PID=''; FC_PID=''
else
    echo "übersprungen: echter nginx-Lauf (nginx, php-cgi oder node fehlt)"
fi
echo; echo "loona (Root-Server): $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
