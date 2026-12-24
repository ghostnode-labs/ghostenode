#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034   # Variablen werden von eval-geladenen Funktionen gelesen
# Tests für die 🔐 Login-IP (Block „gn-loginip“, Modul 64) – nur Attrappen in einem Wegwerf-Ordner: kein echtes ufw/iptables/ip, nichts unter /etc.
#  1. IP-Prüfung (öffentliche IPv4 in Normalform, nicht die Haupt-IP, muss auf einer Schnittstelle liegen – sonst netplan-Anleitung)
#  2. nginx-Text: nur Anmelde-Pfade, default_server je IP:Port, X-GN-Login-IP, keine Admin-/API-/Upload-/data-Pfade
#  3. ECHTER Wegwerf-nginx (wenn installiert): 127.0.0.1 = Haupt-IP mit „listen PORT ssl“-Blöcken wie auf dem Server, 127.0.0.2 = Login-IP –
#     beweist die Auswahlregel (IP:Port-Block ersetzt die Wildcard-Blöcke), Pfade, abgelehnte Subdomains/Host-Köpfe, Selbsttest
#  4. ufw-Attrappe: Regeln ganz oben (vor allow 22/80/443 …), Reihenfolge, idempotent, Neuordnung, altes ufw ohne prepend, aus = weg
#  5. iptables-Attrappe: Regel ganz oben in DOCKER-USER, idempotent, nach Neuaufbau (ghostnode-docker-fw) wieder oben, aus = weg
#  6. an/aus/update mit Attrappen (nginx -t-Fehler → nichts an der Firewall; IP-Wechsel räumt die alte IP ab)
#  7. Einbindung: Modul, install/update (nach der Firewall), Hilfe, Vervollständigung, Sperre, Verteilung, UI-Katalog, ghostnode-docker-fw
# Aufruf: bash tools/tests/loginip_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/64-loginip.sh"
T=$(mktemp -d); NGX_PID=''; trap '[ -n "$NGX_PID" ] && kill "$NGX_PID" 2>/dev/null; rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 64)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 64"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 64 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; DOMAIN=gn.example.test; FRONT=nginx; BACKEND_PORT=18080; WEB_DIR=$T/web; ARGS=()
NGINX_SITES_DIR=$T/nginx/sites-available; NGINX_ENABLED_DIR=$T/nginx/sites-enabled; mkdir -p "$NGINX_SITES_DIR" "$NGINX_ENABLED_DIR"
LIP_CERT=$T/le/ghostnode; mkdir -p "$LIP_CERT"; LIP_DOCKER_FW=$T/sbin/ghostnode-loginip-fw; mkdir -p "$T/sbin"
eval "$(root_block web)"; eval "$(root_block loginip)"
declare -F lip_on lip_off lip_auto lip_status lip_nginx_text lip_ufw_apply lip_docker_apply lip_selftest cmd_loginip >/dev/null; t $(( $? == 0 )) "gn-loginip-Block gefunden"
[ "$LIP_CONF" = "$CONF_DIR/loginip.conf" ]; t $(( $? == 0 )) "Einstellung in /etc/ghostnode/loginip.conf"

# ---- 1. IP-Prüfung
for ip in 45.81.234.104 45.93.249.81 1.1.1.1; do lip_ip_valid "$ip"; t $(( $? == 0 )) "gültig: $ip"; done
for ip in 045.81.234.104 45.81.234.1040 256.1.1.1 10.0.0.5 172.16.3.1 192.168.1.1 127.0.0.2 100.64.0.1 169.254.1.1 0.0.0.0 224.0.0.1 255.255.255.255 192.0.2.10 \
          '45.81.234.104 ' '45.81.234.104;id' '45.81.234.104/32' 2a01:4f8::1 '' abc; do
    ! lip_ip_valid "$ip"; t $(( $? == 0 )) "abgelehnt: „$ip“"
done
MAIN=45.93.249.81; LIP=45.81.234.104
IPADDR="2: eth0    inet $MAIN/22 brd 45.93.251.255 scope global eth0\\       valid_lft forever preferred_lft forever"
ip() {   # Attrappe: ip -o -4 addr show | ip -4 route show default
    case "$*" in
        "-o -4 addr show") printf '1: lo    inet 127.0.0.1/8 scope host lo\\       valid_lft forever\n%b\n' "$IPADDR" ;;
        "-4 route show default") echo "default via 45.93.248.1 dev eth0 proto static" ;;
        *) return 1 ;;
    esac
}
public_ip() { echo "$MAIN"; }
: > "$OUT"; ! lip_check_ip "$MAIN"; t $(( $? == 0 )) "Haupt-IP als Login-IP → abgelehnt"; grep -q 'die Haupt-IP' "$OUT"; t $(( $? == 0 )) "Haupt-IP: klare Meldung"
: > "$OUT"; lip_check_ip "$LIP" > "$T/hint" 2>&1; rc=$?
t $(( rc != 0 )) "IP nicht auf der Schnittstelle → abgelehnt"
grep -q 'liegt auf keiner Schnittstelle' "$OUT" && grep -q 'netplan try' "$T/hint" && grep -q "„- $LIP/32“" "$T/hint" && grep -q 'Schnittstelle eth0' "$T/hint" && grep -q 'MC-HOST24' "$T/hint"; t $(( $? == 0 )) "Anleitung für MC-HOST24/netplan (Schnittstelle, /32, netplan try)"
IPADDR="$IPADDR\n2: eth0    inet $LIP/32 scope global eth0\\       valid_lft forever preferred_lft forever"
lip_check_ip "$LIP" && [ "$LIP_IFC" = eth0 ] && [ "$LIP_MAIN" = "$MAIN" ]; t $(( $? == 0 )) "IP auf eth0 → erlaubt"
[ "$(lip_iface 45.81.234.10)" = "" ]; t $(( $? == 0 )) "kein Teiltreffer (45.81.234.10 ≠ 45.81.234.104)"

# ---- 2. nginx-Text
nginx() { if [ "${1:-}" = -v ]; then echo "nginx version: nginx/${NGXV:-1.24.0} (Ubuntu)" >&2; return 0; fi; command nginx "$@"; }
NGXV=1.26.0; lip_nginx_text "$LIP" > "$T/n.conf"
NGXV=1.24.0; lip_nginx_text "$LIP" > "$T/n124.conf"
NGXV=1.18.0; lip_nginx_text "$LIP" > "$T/n118.conf"
NGXV=1.24.0
has() { grep -qF -- "$2" "$1"; }
for k in "listen $LIP:80 default_server;" "listen $LIP:443 ssl default_server;" "listen $LIP:80;" "listen $LIP:443 ssl;" "    http2 on;" "ssl_reject_handshake on;" \
         "server_name $DOMAIN;" "proxy_set_header X-GN-Login-IP 1;" "proxy_set_header X-Forwarded-For \$remote_addr;" "location / { return 404; }" \
         "location / { return 301 https://$DOMAIN\$request_uri; }" "location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }" \
         "location = /.well-known/openid-configuration {" "location ~ ^/oauth/(authorize|token|userinfo|revoke|jwks)\$ {" "location = /oauth.php {" "location = /admin.php {" \
         "if (\$arg_next !~ \"^oauth\\.php(%3[Ff]|\\?)\") { return 404 \"Bitte dieses Fenster schliessen und die Anmeldung in der App neu starten.\\n\"; }" "location = /webauthn.php {" "if (\$args !~ \"^a=login_(options|finish)\$\") { return 404; }" "proxy_intercept_errors on;" "location @gn_lip_404 {" \
         "if (\$args ~ \"(^|&)[^=&]*(%|\\[)\") { return 404; }" "if (\$args ~* \"(^|&)next=.*&next=\") { return 404; }" \
         "ssl_certificate $LIP_CERT/fullchain.pem;" "proxy_pass http://127.0.0.1:18080;" "server_tokens off;"; do
    has "$T/n.conf" "$k"; t $(( $? == 0 )) "nginx: $k"
done
[ "$(grep -c 'return 444;' "$T/n.conf")" = 2 ]; t $(( $? == 0 )) "nginx: unbekannte Namen auf 80 und 443 → 444 (auch bei passendem SNI mit fremdem Host-Kopf)"
[ "$(grep -c 'default_server' "$T/n.conf")" = 2 ]; t $(( $? == 0 )) "nginx: genau ein default_server je IP:Port"
! grep -qE 'listen (80|443|\[::\])' "$T/n.conf" && ! grep -qE 'listen [^;]*:(80|443)' <(grep -v "listen $LIP:" "$T/n.conf"); t $(( $? == 0 )) "nginx: nur die Login-IP, nie Wildcard/IPv6"
! grep -qE '(/api\.php|adminapi|botapi|client\.php|upload|/data|pma|nexus|/live/|mcp|dashboard|index\.php|toyrelay|kofi|cron)' "$T/n.conf"; t $(( $? == 0 )) "nginx: keine Admin-/API-/Upload-/data-/Live-Pfade"
[ "$(grep -c 'proxy_pass' "$T/n.conf")" = 8 ] && [ "$(grep -c 'proxy_set_header X-GN-Login-IP 1;' "$T/n.conf")" = 8 ]; t $(( $? == 0 )) "nginx: jede Weitergabe setzt X-GN-Login-IP (8 Pfad-Gruppen)"
has "$T/n124.conf" "listen $LIP:443 ssl default_server http2;" && has "$T/n124.conf" "listen $LIP:443 ssl http2;" && ! has "$T/n124.conf" "http2 on;"; t $(( $? == 0 )) "nginx 1.24: http2 im listen (wie die übrigen Blöcke)"
! has "$T/n118.conf" "ssl_reject_handshake" && [ "$(grep -c "ssl_certificate $LIP_CERT/fullchain.pem;" "$T/n118.conf")" = 2 ] && has "$T/n118.conf" "listen $LIP:443 ssl default_server http2;"; t $(( $? == 0 )) "nginx < 1.19.4: Standard-Block mit Zertifikat + 444, http2 im listen"

# ---- 3. Echter Wegwerf-nginx: Haupt-IP 127.0.0.1 (Wildcard-Blöcke wie auf dem Server) + Login-IP 127.0.0.2
if ! command -v nginx >/dev/null 2>&1 || ! command -v openssl >/dev/null 2>&1; then
    echo "übersprungen: nginx/openssl fehlt – Auswahlregel nicht live geprüft"
else
    N=$T/ngx; mkdir -p "$N/tmp" "$WEB_DIR/errors"
    freeport() { python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'; }
    P443=$(freeport); P80=$(freeport); PB=$(freeport)
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=$DOMAIN" -addext "subjectAltName=DNS:$DOMAIN,DNS:www.$DOMAIN,DNS:social.$DOMAIN,DNS:panel.$DOMAIN" \
        -keyout "$LIP_CERT/privkey.pem" -out "$LIP_CERT/fullchain.pem" > /dev/null 2>&1
    export CURL_CA_BUNDLE=$LIP_CERT/fullchain.pem
    LIP_HTTP_PORT=$P80; LIP_HTTPS_PORT=$P443; BACKEND_PORT=$PB
    { echo "worker_processes 1; pid $N/nginx.pid; error_log $N/error.log; daemon off;"
      echo "events { worker_connections 64; }"
      echo "http { client_body_temp_path $N/tmp; proxy_temp_path $N/tmp; fastcgi_temp_path $N/tmp; uwsgi_temp_path $N/tmp; scgi_temp_path $N/tmp; access_log off;"
      # Hintergrund (statt Apache): zeigt Adresse, Methode, X-GN-Login-IP und X-Forwarded-For
      echo "server { listen 127.0.0.1:$PB; location = /assets/css/err500.css { return 500 \"GEHEIMER-FEHLER\\n\"; } location = /assets/css/err404.css { return 404 \"APACHE-404\\n\"; }"
      echo "  location / { default_type text/plain; return 200 \"BACKEND \$request_method \$request_uri login=\$http_x_gn_login_ip xff=\$http_x_forwarded_for\\n\"; } }"
      # wie auf dem Server: Blöcke mit „listen PORT ssl“ (ohne Adresse) für Hauptdomain und Subdomains, Standard lehnt ab
      echo "server { listen $P443 ssl default_server; server_name _; ssl_reject_handshake on; }"
      for h in "$DOMAIN www.$DOMAIN" "social.$DOMAIN" "panel.$DOMAIN"; do
          echo "server { listen $P443 ssl; listen $P80; server_name $h; ssl_certificate $LIP_CERT/fullchain.pem; ssl_certificate_key $LIP_CERT/privkey.pem; ssl_session_cache shared:GhostNodeSSL:10m;"
          echo "  location / { default_type text/plain; return 200 \"HAUPT ${h%% *}\\n\"; } }"
      done
      lip_nginx_text 127.0.0.2 | sed "s#/var/log/nginx/#$N/#g"
      echo "}"; } > "$N/nginx.conf"
    command nginx -t -p "$N" -c "$N/nginx.conf" > "$N/t.log" 2>&1; t $(( $? == 0 )) "nginx -t: Login-IP-Blöcke neben Wildcard-Blöcken gültig $(tail -2 "$N/t.log" | tr '\n' ' ')"
    { sed '/^server {$/,$d' "$N/nginx.conf"; NGXV=1.18.0 lip_nginx_text 127.0.0.2 | sed "s#/var/log/nginx/#$N/#g"; echo "}"; } > "$N/old.conf"
    command nginx -t -p "$N" -c "$N/old.conf" > "$N/t2.log" 2>&1; t $(( $? == 0 )) "nginx -t: Variante für altes nginx (Zertifikat + 444) gültig $(tail -2 "$N/t2.log" | tr '\n' ' ')"
    command nginx -p "$N" -c "$N/nginx.conf" > "$N/run.log" 2>&1 &
    NGX_PID=$!
    for _ in $(seq 1 50); do curl --noproxy '*' -s -o /dev/null "http://127.0.0.1:$PB/" && break; sleep 0.1; done
    C() {   # C ADRESSE HOST PFAD [curl-Optionen…] → Code; Inhalt in $N/b, Köpfe in $N/h
        local a=$1 h=$2 p=$3; shift 3
        curl --noproxy '*' -s --path-as-is -D "$N/h" -o "$N/b" -w '%{http_code}' --max-time 5 --resolve "$h:$P443:$a" "$@" "https://$h:$P443$p" 2>/dev/null || true
    }
    # Haupt-IP: alles wie bisher
    c=$(C 127.0.0.1 "$DOMAIN" /admin.php); [ "$c" = 200 ] && grep -q "HAUPT $DOMAIN" "$N/b"; t $(( $? == 0 )) "Haupt-IP: Hauptdomain wie bisher ($c)"
    c=$(C 127.0.0.1 "social.$DOMAIN" /); [ "$c" = 200 ] && grep -q "HAUPT social" "$N/b"; t $(( $? == 0 )) "Haupt-IP: Subdomain wie bisher ($c)"
    # Login-IP: die IP:Port-Blöcke ersetzen die Wildcard-Blöcke vollständig
    c=$(C 127.0.0.2 "$DOMAIN" /.well-known/openid-configuration); [ "$c" = 200 ] && grep -q '^BACKEND GET /.well-known/openid-configuration login=1 xff=127.0.0.1$' "$N/b"; t $(( $? == 0 )) "Login-IP: OpenID-Metadaten → Hintergrund mit X-GN-Login-IP 1 ($c $(head -c 90 "$N/b"))"
    c=$(C 127.0.0.2 "$DOMAIN" /admin.php -H 'X-GN-Login-IP: 0' -H 'X-Forwarded-For: 6.6.6.6'); t $(( c == 404 )) "Login-IP: /admin.php ohne App-Anmeldung → 404 ($c)"
    for p in '/admin.php?next=oauth.php%3Fr%3Dauthorize%26client_id%3Dx' '/admin.php?next=oauth.php%3Fr%3Dauthorize&msg=Best%C3%A4tigt' '/oauth.php?r=authorize&client_id=gn' '/oauth/authorize?x=1' \
             '/oauth/jwks' '/session.php?a=check' '/uebersetzen.php?js=1&v=abc' '/uebersetzen.php?js=1' '/assets/css/hud.css?v=1' '/assets/js/webauthn.js' '/assets/img/a/b.png'; do
        c=$(C 127.0.0.2 "$DOMAIN" "$p" -H 'X-GN-Login-IP: 0' -H 'X-Forwarded-For: 6.6.6.6'); [ "$c" = 200 ] && grep -q ' login=1 xff=127.0.0.1$' "$N/b"; t $(( $? == 0 )) "Login-IP erlaubt: $p → $c (Kopf vom Browser überschrieben)"
    done
    for p in /oauth/token /oauth.php '/admin.php?next=oauth.php%3Fr%3Dauthorize' '/webauthn.php?a=login_options' '/webauthn.php?a=login_finish' '/session.php?a=extend'; do
        c=$(C 127.0.0.2 "$DOMAIN" "$p" -X POST -d x=1); [ "$c" = 200 ] && grep -q '^BACKEND POST ' "$N/b"; t $(( $? == 0 )) "Login-IP erlaubt (POST): $p → $c"
    done
    for p in / /index.php /admin.php '/admin.php?tab=users' '/admin.php?next=admin.php' '/admin.php?next=dashboard.php' '/admin.php?next=oauth.php' '/admin.php?next=oauth.php%3F&next=admin.php' \
             '/admin.php?signup=1' '/dashboard.php' /api.php /adminapi.php /botapi.php /client.php /upload.php /pma.php /nexusacct.php /toyrelay.php /live/ /data/config.php /uploads/x.png \
             /.git/config /inc/core/auth.php /server/ghostnode-root.sh '/webauthn.php?a=reg_options' '/webauthn.php?a=login_options&a=reg_options' '/session.php' '/session.php?a=check&x=1' \
             '/uebersetzen.php' '/uebersetzen.php?js=1&v=<x>' '/oauth/register' '/oauth.php/x' '/assets/css/x.php' '/assets/vendor/a.js' '/assets/i18n/site.tsv' \
             '/oauth.php/../admin.php' '/assets/css/../../admin.php' '/assets/css/%2e%2e/%2e%2e/admin.php' '/assets/css%2f..%2f..%2fadmin.php' '/assets/css/a\..\b.css' '//oauth.php' \
             /.well-known/webfinger /mcp/server /favicon.ico '/assets/js/x.php/a.js' '/assets/css/a.PHP.css' '/assets/img/x.pHp/y.png' \
             '/admin.php?next=oauth.php%3Fr%3D1&n%65xt=admin.php' '/admin.php?next=oauth.php%3Fr%3D1&NEXT=admin.php' '/admin.php?next=oauth.php%3Fr%3D1&next%5B%5D=a' \
             '/admin.php?next=oauth.php%3Fr%3D1&next[]=a' '/admin.php?next=OAUTH.php%3Fr%3D1' '/webauthn.php?b=1&a=login_options'; do
        c=$(C 127.0.0.2 "$DOMAIN" "$p"); { [ "$c" = 404 ] || [ "$c" = 400 ] || [ "$c" = 403 ]; } && ! grep -q BACKEND "$N/b"; t $(( $? == 0 )) "Login-IP gesperrt: $p → $c"
    done
    for p in '/webauthn.php?a=reg_options' '/webauthn.php?a=reg_finish' '/webauthn.php?a=stepup_options' '/webauthn.php?a=login_options&a=reg_options' '/session.php?a=extend&a=x' '/admin.php?next=admin.php'; do
        c=$(C 127.0.0.2 "$DOMAIN" "$p" -X POST -d x=1); [ "$c" = 404 ] && ! grep -q BACKEND "$N/b"; t $(( $? == 0 )) "Login-IP gesperrt (POST): $p → $c"
    done
    c=$(C 127.0.0.2 "$DOMAIN" '/webauthn.php?a=login_options'); t $(( c == 403 )) "Login-IP: webauthn.php nur POST ($c)"
    c=$(C 127.0.0.2 "$DOMAIN" '/admin.php?error=x'); [ "$c" = 404 ] && grep -q 'Bitte dieses Fenster schliessen und die Anmeldung in der App neu starten.' "$N/b"; t $(( $? == 0 )) "Login-IP: admin.php ohne Rücksprung → kurze Seite „Fenster schließen“ ($c)"
    c=$(C 127.0.0.2 "$DOMAIN" '/assets/css/fehlt.css'); t $(( c == 200 )) "Kontrolle: Asset geht durch ($c)"
    for p in /assets/css/err500.css /assets/css/err404.css; do
        c=$(C 127.0.0.2 "$DOMAIN" "$p"); [ "$c" = 404 ] && grep -qx 'Nicht gefunden' "$N/b"; t $(( $? == 0 )) "Login-IP: Fehler des Hintergrunds bei Assets nie durchgereicht ($p → $c, eigene 404)"
    done
    c=$(C 127.0.0.2 "$DOMAIN" /oauth.php -X DELETE); t $(( c == 403 )) "Login-IP: andere Methoden → 403 ($c)"
    c=$(C 127.0.0.2 "$DOMAIN" /.well-known/openid-configuration -X POST -d x=1); t $(( c == 403 )) "Login-IP: OpenID-Metadaten nur GET ($c)"
    grep -qi '^Strict-Transport-Security: max-age=31536000' "$N/h"; t $(( $? == 0 )) "Login-IP: HSTS"
    for h in "social.$DOMAIN" "panel.$DOMAIN" "www.$DOMAIN" "unbekannt.$DOMAIN"; do
        c=$(C 127.0.0.2 "$h" /); t $(( c == 0 )) "Login-IP: $h → TLS abgelehnt ($c)"
    done
    c=$(C 127.0.0.2 "$DOMAIN" / -H "Host: social.$DOMAIN"); t $(( c == 0 )) "Login-IP: SNI Hauptdomain + Host-Kopf social → 444 ($c)"
    c=$(curl --noproxy '*' -s -o /dev/null -w '%{http_code} %{redirect_url}' --resolve "$DOMAIN:$P80:127.0.0.2" "http://$DOMAIN:$P80/admin.php?x=1" || true)
    [ "$c" = "301 https://$DOMAIN/admin.php?x=1" ]; t $(( $? == 0 )) "Login-IP http: Hauptdomain → 301 auf https ($c)"
    c=$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' --resolve "social.$DOMAIN:$P80:127.0.0.2" "http://social.$DOMAIN:$P80/" || true); t $(( c == 0 )) "Login-IP http: andere Namen → 444 ($c)"
    c=$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' --resolve "social.$DOMAIN:$P80:127.0.0.1" "http://social.$DOMAIN:$P80/" || true); t $(( c == 200 )) "Haupt-IP http: Subdomain wie bisher ($c)"
    # Selbsttest der Funktion gegen den Wegwerf-nginx
    printf 'social|social.%s|1|plain\npanel|panel.%s|2|plain\n' "$DOMAIN" "$DOMAIN" > "$CONF_DIR/nginx-sites"
    lip_selftest 127.0.0.2 > "$T/self" 2>&1; rc=$?
    t $(( rc == 0 )) "lip_selftest: alle Prüfungen bestanden $(grep '✖' "$T/self" | head -3 | tr '\n' ' ')"
    grep -q '✔ andere Subdomain https://social' "$T/self" && grep -q '✔ https://gn.example.test/.well-known/openid-configuration' "$T/self" && grep -q '✔ /admin.php → 404' "$T/self"; t $(( $? == 0 )) "lip_selftest: Metadaten, admin.php, Subdomains geprüft"
    lip_selftest 127.0.0.1 > "$T/self2" 2>&1; rc=$?
    t $(( rc != 0 )) "lip_selftest erkennt eine ungeschützte Adresse (Haupt-IP: admin.php 200, Subdomains offen)"
    kill "$NGX_PID" 2>/dev/null; wait "$NGX_PID" 2>/dev/null; NGX_PID=''
    unset CURL_CA_BUNDLE; LIP_HTTP_PORT=80; LIP_HTTPS_PORT=443; BACKEND_PORT=18080; rm -f "$CONF_DIR/nginx-sites"
fi

# ---- 4. ufw-Attrappe (Datei: AKTION|REGEL|KOMMENTAR; Reihenfolge = Auswertung)
UFW_DB=$T/ufw.rules; UFW_LOG=$T/ufw.log; UFW_ACTIVE=1; UFW_PREPEND=1
UFW_WATCH=''
ufw() { local r=0; _ufw "$@" || r=$?; case "$1" in prepend|insert|delete|--force|allow|deny) [ -n "$UFW_WATCH" ] && first_match "$LIP" 22/tcp >> "$UFW_WATCH";; esac; return $r; }
_ufw() {
    local a; echo "ufw $*" >> "$UFW_LOG"
    case "$1" in
        status) if [ "$UFW_ACTIVE" != 1 ]; then echo "Status: inactive"; return 0; fi
                echo "Status: active"
                if [ "${2:-}" = numbered ]; then echo; echo "     To                         Action      From"; echo "     --                         ------      ----"
                    # wie ufw: „[ 1] 45.81.234.104 80/tcp   ALLOW IN    Anywhere   # Kommentar“ (Ziel-Adresse vorn, ohne Leerzeichen davor)
                    awk -F'|' '{ to = $2; if (match(to, /^proto tcp from any to [0-9.]+ port [0-9]+$/)) { split(to, w, " "); to = w[6] " " w[8] "/tcp" } else if (match(to, /^from any to [0-9.]+$/)) { split(to, w, " "); to = w[4] }
                        printf "[%2d] %-26s %s IN    Anywhere%s\n", NR, to, toupper($1), ($3 != "" ? "                   # " $3 : "") }' "$UFW_DB"; fi ;;
        show) echo "Added user rules (see 'ufw status' for running firewall):"; [ -s "$UFW_DB" ] || { echo "(None)"; return 0; }
              awk -F'|' '{ printf "ufw %s %s%s\n", $1, $2, ($3 != "" ? " comment '"'"'" $3 "'"'"'" : "") }' "$UFW_DB" ;;
        --force) [ "$2" = delete ] && [[ "$3" =~ ^[0-9]+$ ]] || return 1
                 [ "$3" -le "$(wc -l < "$UFW_DB")" ] || return 1; sed -i "${3}d" "$UFW_DB" ;;
        delete) shift; a=$1; shift
                awk -F'|' -v a="$a" -v s="$*" '!d && $1 == a && $2 == s { d = 1; next } { print } END { exit !d }' "$UFW_DB" > "$UFW_DB.n"; local r=$?; mv "$UFW_DB.n" "$UFW_DB"; return $r ;;
        prepend|insert) local pos=1; if [ "$1" = prepend ]; then [ "$UFW_PREPEND" = 1 ] || { echo "ERROR: Invalid syntax" >&2; return 1; }; shift; else pos=$2; shift 2; [ -s "$UFW_DB" ] || { echo "ERROR: Invalid position" >&2; return 1; }; fi
                a=$1; shift; local c="${*: -1}" s="${*:1:$#-2}"; [ "${*: -2:1}" = comment ] || { c=''; s="$*"; }
                { head -n $((pos - 1)) "$UFW_DB"; printf '%s|%s|%s\n' "$a" "$s" "$c"; tail -n +"$pos" "$UFW_DB"; } > "$UFW_DB.n"; mv "$UFW_DB.n" "$UFW_DB" ;;
        allow|deny|limit) a=$1; shift; local c="${*: -1}" s="${*:1:$#-2}"; [ "${*: -2:1}" = comment ] || { c=''; s="$*"; }
                printf '%s|%s|%s\n' "$a" "$s" "$c" >> "$UFW_DB" ;;
        *) return 1 ;;
    esac
}
printf 'allow|22/tcp|SSH\nallow|80/tcp|HTTP\nallow|443/tcp|HTTPS\nallow|64738|Mumble\nallow|3478|TURN\nallow|21/tcp|FTPS\nallow|25/tcp|Mail\nallow|8080/tcp|Pterodactyl Wings\n' > "$UFW_DB"
cp "$UFW_DB" "$T/ufw.orig"
: > "$OUT"; lip_ufw_apply "$LIP"; t $(( $? == 0 )) "ufw: Regeln gesetzt $(cat "$OUT" | tail -2)"
head -3 "$UFW_DB" | cut -d'|' -f1,2 | tr '\n' ';' | grep -qx "allow|proto tcp from any to $LIP port 80;allow|proto tcp from any to $LIP port 443;deny|from any to $LIP;"; t $(( $? == 0 )) "ufw: erst 80, dann 443 (tcp, an die Login-IP), dann alles andere an die Login-IP gesperrt – $(head -3 "$UFW_DB" | tr '\n' ' ')"
[ "$(tail -n +4 "$UFW_DB")" = "$(cat "$T/ufw.orig")" ]; t $(( $? == 0 )) "ufw: vorhandene Regeln unverändert, alle NACH den Login-IP-Regeln (allow 22/tcp gilt für die Login-IP nicht mehr)"
first_match() {   # first_match ZIEL PORT/PROTO → Aktion der ersten passenden Regel (wie ufw: erste Regel gewinnt)
    local dst=$1 port=${2%/*} proto=${2#*/} a s
    while IFS='|' read -r a s _; do
        case "$s" in
            "proto $proto from any to $dst") echo "$a"; return ;;
            "proto tcp from any to "*) [ "$proto" = tcp ] && [ "$s" = "proto tcp from any to $dst port $port" ] && { echo "$a"; return; } ;;
            "from any to "*) [ "$s" = "from any to $dst" ] && { echo "$a"; return; } ;;
            */tcp) [ "$proto" = tcp ] && [ "${s%/tcp}" = "$port" ] && { echo "$a"; return; } ;;
            *) [ "$s" = "$port" ] && { echo "$a"; return; } ;;
        esac
    done < "$UFW_DB"; echo "deny (Standard)"
}
for pp in 80/tcp 443/tcp; do [ "$(first_match "$LIP" "$pp")" = allow ]; t $(( $? == 0 )) "erste passende Regel: $LIP $pp → allow"; done
for pp in 22/tcp 25/tcp 21/tcp 3478/udp 64738/udp 8080/tcp 443/udp 80/udp; do [ "$(first_match "$LIP" "$pp")" = deny ]; t $(( $? == 0 )) "erste passende Regel: $LIP $pp → deny"; done
for pp in 22/tcp 25/tcp 443/tcp 64738/udp; do [ "$(first_match "$MAIN" "$pp")" = allow ]; t $(( $? == 0 )) "Haupt-IP unverändert: $MAIN $pp → allow"; done
lip_ufw_ok "$LIP"; t $(( $? == 0 )) "lip_ufw_ok erkennt die richtige Reihenfolge"
: > "$UFW_LOG"; lip_ufw_apply "$LIP"; ! grep -qE '^ufw (prepend|insert|delete|--force|allow|deny)' "$UFW_LOG"; t $(( $? == 0 )) "ufw: zweiter Lauf ändert nichts (idempotent)"
# jemand schiebt eine Regel davor → update stellt die Reihenfolge wieder her
ufw prepend allow 2222/tcp comment Fremd >/dev/null
! lip_ufw_ok "$LIP"; t $(( $? == 0 )) "fremde Regel ganz oben erkannt"
lip_ufw_apply "$LIP" >/dev/null; lip_ufw_ok "$LIP" && [ "$(grep -c 'gn-loginip-' "$UFW_DB")" = 3 ] && grep -q '^allow|2222/tcp|Fremd$' "$UFW_DB"; t $(( $? == 0 )) "ufw: wieder ganz oben, keine Doppelten, fremde Regel bleibt"
# G7: Umsortieren ohne Lücke – nach JEDEM Schritt gilt für die Login-IP Port 22 weiter „deny“ (alte Folge: erst löschen → kurz offen)
cp "$T/ufw.orig" "$UFW_DB"; lip_ufw_apply "$LIP" >/dev/null; ufw prepend allow 2222/tcp comment Fremd >/dev/null; : > "$UFW_LOG"; : > "$T/watch"
UFW_WATCH=$T/watch; lip_ufw_apply "$LIP" >/dev/null; UFW_WATCH=''
lip_ufw_ok "$LIP" && [ -s "$T/watch" ] && ! grep -v '^deny' "$T/watch" | grep -q .; t $(( $? == 0 )) "Umsortieren ohne Lücke: Port 22 an die Login-IP nach jedem der $(wc -l < "$T/watch") Schritte gesperrt ($(sort "$T/watch" | uniq -c | tr '\n' ' '))"
! grep -q 'gn-loginip-tmp' "$UFW_DB" && [ "$(grep -c 'gn-loginip-' "$UFW_DB")" = 3 ]; t $(( $? == 0 )) "vorübergehende Sperre wieder entfernt, keine Doppelten"
! grep -qE '^ufw (--force )?delete [0-9]' "$UFW_LOG"; t $(( $? == 0 )) "G4: ufw-Regeln nur über die Regel gelöscht, nie über eine Nummer"
# alte ufw-Version ohne „prepend“ → insert 1
UFW_PREPEND=0; cp "$T/ufw.orig" "$UFW_DB"; lip_ufw_apply "$LIP" >/dev/null; lip_ufw_ok "$LIP" && [ "$(tail -n +4 "$UFW_DB")" = "$(cat "$T/ufw.orig")" ]; t $(( $? == 0 )) "ufw ohne prepend: insert 1 – gleiches Ergebnis"
# leere Liste: prepend/insert scheitern → anfügen
: > "$UFW_DB"; lip_ufw_apply "$LIP" >/dev/null; lip_ufw_ok "$LIP" && [ "$(wc -l < "$UFW_DB")" = 3 ]; t $(( $? == 0 )) "ufw mit leerer Regelliste: trotzdem 80, 443, Rest"
UFW_PREPEND=1
# entfernen: aktiv nach Nummer, nur eigene
cp "$T/ufw.orig" "$UFW_DB"; lip_ufw_apply "$LIP" >/dev/null; ufw allow 9999/tcp comment 'gn-loginipX fremd' >/dev/null
lip_ufw_remove "$LIP"; t $(( $? == 0 )) "ufw: entfernen ohne Fehler"; ! grep -qE '^ufw (--force )?delete [0-9]' "$UFW_LOG"; t $(( $? == 0 )) "ufw: entfernen über die Regel, nie über Nummern"
! grep -q 'gn-loginip-' "$UFW_DB" && grep -q 'gn-loginipX fremd' "$UFW_DB" && [ "$(head -n 8 "$UFW_DB")" = "$(cat "$T/ufw.orig")" ]; t $(( $? == 0 )) "ufw: nur gn-loginip-Regeln entfernt, Rest unverändert"
# ufw aus: Regeln werden trotzdem gesetzt (+ Warnung) und über die Regel entfernt
UFW_ACTIVE=0; cp "$T/ufw.orig" "$UFW_DB"; : > "$OUT"
lip_ufw_apply "$LIP"; rc=$?; t $(( rc == 2 )) "ufw aus: Regeln vorbereitet, Rückgabe 2 (nicht wirksam) ($rc)"; lip_ufw_ok "$LIP"; t $(( $? == 0 )) "ufw aus: Reihenfolge stimmt"
grep -q 'ufw ist AUS' "$OUT" && grep -q 'NICHT abgeschirmt' "$OUT"; t $(( $? == 0 )) "ufw aus: deutliche Warnung"
lip_ufw_remove "$LIP"; ! grep -q 'gn-loginip-' "$UFW_DB"; t $(( $? == 0 )) "ufw aus: entfernen über die Regel"
UFW_ACTIVE=1

# ---- 5. iptables-Attrappe (DOCKER-USER) – als Programm im PATH, weil das erzeugte Skript /bin/sh ist
mkdir -p "$T/bin"; IPT_DB=$T/ipt.rules; export IPT_DB
cat > "$T/bin/iptables" <<'SH'
#!/usr/bin/env bash
db=$IPT_DB; norm() { sed -E 's#(--ctorigdst [0-9.]+)/32 #\1 #'; }   # wie echtes iptables 1.8 (nachgemessen): conntrack zeigt eine einzelne Adresse ohne /32
[ "${1:-}" = -n ] && shift
case "$1" in
    -L) [ -f "$db" ] ;;
    -S) [ -f "$db" ] || exit 1; echo "-N DOCKER-USER"; sed 's/^/-A DOCKER-USER /' "$db" ;;
    -N) [ -f "$db" ] && exit 1; : > "$db" ;;
    -F) : > "$db" ;;
    -A) shift 2; echo "$*" | norm >> "$db" ;;
    -I) shift 3; r=$(echo "$*" | norm); { echo "$r"; cat "$db"; } > "$db.n"; mv "$db.n" "$db" ;;
    -D) shift 2; r=$(echo "$*" | norm); awk -v r="$r" '!d && $0 == r { d = 1; next } { print } END { exit !d }' "$db" > "$db.n"; s=$?; mv "$db.n" "$db"; exit $s ;;
    *) exit 1 ;;
esac
SH
chmod 755 "$T/bin/iptables"; PATH=$T/bin:$PATH
printf -- '-m conntrack --ctstate RELATED,ESTABLISHED -j RETURN\n! -i eth0 -j RETURN\n-i eth0 -p tcp -m conntrack --ctorigdstport 25 -j RETURN\n-i eth0 -p tcp -m conntrack --ctorigdstport 993 -j RETURN\n-i eth0 -j GN-FW\n-i eth0 -j DROP\n' > "$IPT_DB"
cp "$IPT_DB" "$T/ipt.orig"
: > "$OUT"; lip_docker_apply "$LIP"; t $(( $? == 0 )) "Docker: Regel gesetzt $(tail -1 "$OUT")"
[ "$(head -1 "$IPT_DB")" = "-m conntrack --ctorigdst $LIP -m comment --comment gn-loginip -j DROP" ] && [ "$(tail -n +2 "$IPT_DB")" = "$(cat "$T/ipt.orig")" ]; t $(( $? == 0 )) "Docker: DROP für die Login-IP ganz oben, vor den Freigaben (Mailcow 25/993 …) und vor RELATED/ESTABLISHED – $(head -1 "$IPT_DB")"
[ -x "$LIP_DOCKER_FW" ] && [ "$(stat -c %a "$LIP_DOCKER_FW")" = 700 ] && sh -n "$LIP_DOCKER_FW"; t $(( $? == 0 )) "Docker: Skript 0700, sh-Syntax gültig"
[ "$(lip_docker_state "$LIP")" = aktiv ]; t $(( $? == 0 )) "Docker: Zustand aktiv"
cp "$IPT_DB" "$T/ipt.1"; "$LIP_DOCKER_FW"; cmp -s "$IPT_DB" "$T/ipt.1"; t $(( $? == 0 )) "Docker: Skript erneut → unverändert (idempotent)"
sed -i "1s#$LIP #$LIP/32 #" "$IPT_DB"; [ "$(lip_docker_state "$LIP")" = aktiv ]; t $(( $? == 0 )) "Docker: Schreibweise mit /32 zählt auch als aktiv"
sed -i "1s#$LIP/32#45.81.234.105#" "$IPT_DB"; [ "$(lip_docker_state "$LIP")" = fehlt ]; t $(( $? == 0 )) "Docker: Regel für eine andere Adresse zählt nicht"
# ghostnode-docker-fw baut DOCKER-USER neu auf (-F, dann anhängen) und ruft danach das Skript → Regel wieder oben, nur einmal
cp "$T/ipt.orig" "$IPT_DB"; echo "-m conntrack --ctorigdst $LIP -m comment --comment gn-loginip -j DROP" >> "$IPT_DB"; "$LIP_DOCKER_FW"
[ "$(head -1 "$IPT_DB")" = "-m conntrack --ctorigdst $LIP -m comment --comment gn-loginip -j DROP" ] && [ "$(grep -c gn-loginip "$IPT_DB")" = 1 ]; t $(( $? == 0 )) "Docker: falsch einsortierte Regel → wieder ganz oben, nur einmal"
lip_docker_remove "$LIP"; cmp -s "$IPT_DB" "$T/ipt.orig" && [ ! -e "$LIP_DOCKER_FW" ]; t $(( $? == 0 )) "Docker: aus → Regel und Skript weg, Rest unverändert"
rm -f "$IPT_DB"; : > "$OUT"; lip_docker_apply "$LIP"; t $(( $? == 0 )) "ohne Docker: kein Fehler"; [ -x "$LIP_DOCKER_FW" ] && [ "$(lip_docker_state "$LIP")" = "ohne Docker" ]; t $(( $? == 0 )) "ohne Docker: Skript liegt bereit (ghostnode-docker-fw ruft es beim ersten Docker-Start)"
rm -f "$LIP_DOCKER_FW"; cp "$T/ipt.orig" "$IPT_DB"

# ---- 6. an / aus / update mit Attrappen
NGX_OK=1; NGX_LOG=$T/ngx.log; : > "$NGX_LOG"
nginx() { if [ "${1:-}" = -v ]; then echo "nginx version: nginx/1.24.0 (Ubuntu)" >&2; return 0; fi; echo "nginx $*" >> "$NGX_LOG"; [ "$NGX_OK" = 1 ] || { echo "nginx: [emerg] Test-Fehler"; return 1; }; }
svc() { echo "svc $*" >> "$NGX_LOG"; }
# Selbsttest: fremder Host-Kopf – 444 (000) und 421 (neuere nginx) sind abgelehnt, eine ausgelieferte Seite nicht
for x in "000 0" "421 0" "200 1" "404 1"; do
    r=$(curl() { case "$*" in *"Host: www."*) echo "${x% *}" ;; *) echo 000 ;; esac; }; lip_selftest "$LIP" | grep 'fremder Host-Kopf')
    case "$r" in *✖*) g=1 ;; *✔*) g=0 ;; *) g=fehlt ;; esac; [ "$g" = "${x#* }" ]; t $(( $? == 0 )) "Selbsttest: fremder Host-Kopf → ${x% *} richtig bewertet ($r)"
done
SELF_RC=0; lip_selftest() { echo "    selbsttest $1"; return "$SELF_RC"; }
[ -s "$LIP_CERT/fullchain.pem" ] || { echo x > "$LIP_CERT/fullchain.pem"; echo x > "$LIP_CERT/privkey.pem"; }
cp "$T/ufw.orig" "$UFW_DB"; : > "$OUT"
lip_auto; [ ! -e "$(lip_avail)" ] && cmp -s "$UFW_DB" "$T/ufw.orig" && ! grep -q STEP "$OUT"; t $(( $? == 0 )) "Vorgabe aus: update/install tun nichts"
# Haupt-IP / fremde IP → nichts geändert
lip_on "$MAIN" > /dev/null 2>&1; [ ! -e "$LIP_CONF" ] && [ ! -e "$(lip_avail)" ] && cmp -s "$UFW_DB" "$T/ufw.orig"; t $(( $? == 0 )) "an Haupt-IP → abgelehnt, nichts geändert"
lip_on 45.81.234.105 > "$T/on0" 2>&1; [ ! -e "$LIP_CONF" ] && cmp -s "$UFW_DB" "$T/ufw.orig" && grep -q 'netplan try' "$T/on0"; t $(( $? == 0 )) "an IP ohne Schnittstelle → abgelehnt + Anleitung, nichts geändert"
# nginx -t schlägt fehl → nichts an der Firewall, keine Einstellung, kein Block
NGX_OK=0; : > "$OUT"; lip_on "$LIP" > /dev/null 2>&1; rc=$?
t $(( rc != 0 )) "nginx -t-Fehler → an scheitert"
[ ! -e "$LIP_CONF" ] && [ ! -e "$(lip_avail)" ] && [ ! -L "$(lip_enabled)" ] && cmp -s "$UFW_DB" "$T/ufw.orig" && cmp -s "$IPT_DB" "$T/ipt.orig" && grep -q 'zurückgenommen' "$OUT"; t $(( $? == 0 )) "nginx -t-Fehler → Block zurückgenommen, Firewall und Einstellung unverändert"
NGX_OK=1; : > "$OUT"; : > "$NGX_LOG"
lip_on "$LIP" > "$T/on1" 2>&1; t $(( $? == 0 )) "an $LIP $(grep -E 'WARN|DIE' "$OUT" | head -2)"
[ "$(lip_conf_ip)" = "$LIP" ] && [ "$(stat -c %a "$LIP_CONF")" = 644 ] && grep -qx "LIP_IP='$LIP'" "$LIP_CONF"; t $(( $? == 0 )) "Einstellung gespeichert (0644, kein Geheimnis)"
[ "$(readlink "$(lip_enabled)")" = "$(lip_avail)" ] && cmp -s "$(lip_avail)" <(lip_nginx_text "$LIP") && grep -q '^nginx -t$' "$NGX_LOG" && grep -q '^svc reload nginx$' "$NGX_LOG"; t $(( $? == 0 )) "nginx-Block geschrieben, eingeschaltet, geprüft, neu geladen"
lip_ufw_ok "$LIP" && [ "$(head -1 "$IPT_DB")" = "$(lip_docker_expect "$LIP" | sed 's/^-A DOCKER-USER //')" ]; t $(( $? == 0 )) "ufw ganz oben + Docker-Regel gesetzt"
grep -q 'SSH weiter über die Haupt-IP 45.93.249.81' "$T/on1" && grep -q "selbsttest $LIP" "$T/on1"; t $(( $? == 0 )) "Hinweis SSH über die Haupt-IP, Selbsttest gelaufen"
# update: idempotent (kein Schreiben, kein Reload, keine ufw-Änderung)
: > "$NGX_LOG"; : > "$UFW_LOG"; cp "$IPT_DB" "$T/ipt.2"; lip_auto
! grep -q 'svc reload' "$NGX_LOG" && ! grep -qE '^ufw (prepend|insert|delete|--force)' "$UFW_LOG" && cmp -s "$IPT_DB" "$T/ipt.2"; t $(( $? == 0 )) "update bei eingeschalteter Login-IP: nichts zu tun (idempotent)"
# update stellt verlorene Teile wieder her
rm -f "$(lip_enabled)"; cp "$T/ufw.orig" "$UFW_DB"; cp "$T/ipt.orig" "$IPT_DB"; lip_auto
[ -L "$(lip_enabled)" ] && lip_ufw_ok "$LIP" && [ "$(lip_docker_state "$LIP")" = aktiv ]; t $(( $? == 0 )) "update: nginx-Block, ufw-Reihenfolge, Docker-Regel wiederhergestellt"
# Zustand
lip_selftest() { echo "    ✔ selbsttest"; return 0; }
lip_status > "$T/st" 2>&1; t $(( $? == 0 )) "status: alles ok $(grep '✖' "$T/st" | head -2 | tr '\n' ' ')"
grep -q "Login-IP: $LIP" "$T/st" && grep -q '✔ liegt auf der Schnittstelle eth0' "$T/st" && grep -q '✔ nginx-Block aktiv' "$T/st" && grep -q '✔ ufw: 80/443 erlaubt' "$T/st" && grep -q '✔ Docker' "$T/st" && grep -q 'SSH nur über die Haupt-IP' "$T/st"; t $(( $? == 0 )) "status zeigt IP, Schnittstelle, nginx, ufw, Docker, SSH-Hinweis"
ufw --force delete 2 >/dev/null; lip_status > "$T/st2" 2>&1; rc=$?; t $(( rc != 0 )) "status: fehlende ufw-Regel → Fehler"; grep -q '✖ ufw-Regeln fehlen' "$T/st2"; t $(( $? == 0 )) "status nennt die fehlende ufw-Regel"
lip_auto
# IP wechseln: alte Regeln weg
IPADDR="$IPADDR\n2: eth0    inet 45.81.234.105/32 scope global eth0\\       valid_lft forever"
lip_on 45.81.234.105 > /dev/null 2>&1; t $(( $? == 0 )) "an mit neuer IP"
! grep -q "to $LIP" "$UFW_DB" && lip_ufw_ok 45.81.234.105 && ! grep -q "$LIP/32" "$IPT_DB" && [ "$(lip_docker_state 45.81.234.105)" = aktiv ] && grep -q 'listen 45.81.234.105:443 ssl' "$(lip_avail)" && ! grep -q "$LIP" "$(lip_avail)"; t $(( $? == 0 )) "IP-Wechsel: alte IP aus ufw, Docker und nginx entfernt"
# G6: nginx -t-Fehler bei vorhandenem Block → Datei UND Einschalt-Verweis wie vorher
cp "$(lip_avail)" "$T/avail.alt"; IPADDR="$IPADDR\n2: eth0    inet 45.81.234.107/32 scope global eth0\\       valid_lft forever"
NGX_OK=0; lip_on 45.81.234.107 > /dev/null 2>&1; NGX_OK=1
cmp -s "$(lip_avail)" "$T/avail.alt" && [ "$(readlink "$(lip_enabled)")" = "$(lip_avail)" ] && [ "$(lip_conf_ip)" = 45.81.234.105 ] && lip_ufw_ok 45.81.234.105; t $(( $? == 0 )) "Rücknahme: alter Block, Verweis, Einstellung und Firewall unverändert"
rm -f "$(lip_enabled)"; NGX_OK=0; lip_on 45.81.234.107 > /dev/null 2>&1; NGX_OK=1
[ ! -e "$(lip_enabled)" ] && [ ! -L "$(lip_enabled)" ] && cmp -s "$(lip_avail)" "$T/avail.alt"; t $(( $? == 0 )) "Rücknahme: war der Block aus, bleibt er aus (kein neuer Verweis)"
lip_auto
# M2a: ufw aus → „an“ endet mit Fehler, kein „… an“
UFW_ACTIVE=0; : > "$OUT"; lip_on 45.81.234.105 > /dev/null 2>&1; rc=$?; UFW_ACTIVE=1
t $(( rc != 0 )) "an bei ausgeschaltetem ufw → Rückgabe ≠ 0"
! grep -q '^OK Login-IP 45.81.234.105 an' "$OUT" && grep -q 'NICHT vollständig an – ufw ist AUS' "$OUT"; t $(( $? == 0 )) "an bei ausgeschaltetem ufw: kein „an“, klare Warnung"
# M1: Login-IP wird zur Haupt-IP → update entfernt alles, setzt nie Regeln, Status ✖
MAIN=45.81.234.105; : > "$OUT"; lip_auto
[ ! -e "$(lip_avail)" ] && [ ! -L "$(lip_enabled)" ] && ! grep -q 'gn-loginip' "$UFW_DB" && ! grep -q 'gn-loginip' "$IPT_DB" && grep -q 'WARN ‼ Login-IP 45.81.234.105 ist jetzt die HAUPT-IP' "$OUT" && [ "$(lip_conf_ip)" = 45.81.234.105 ]; t $(( $? == 0 )) "Login-IP = Haupt-IP: update entfernt nginx-Block, ufw- und Docker-Regeln, warnt laut (Einstellung bleibt)"
: > "$UFW_LOG"; lip_auto; ! grep -qE '^ufw (prepend|insert|allow|deny)' "$UFW_LOG"; t $(( $? == 0 )) "Login-IP = Haupt-IP: nie neue ufw-Regeln"
lip_status > "$T/st4" 2>&1; rc=$?; t $(( rc != 0 )) "status: Login-IP = Haupt-IP → Fehler"; grep -q '✖ 45.81.234.105 ist jetzt die HAUPT-IP' "$T/st4"; t $(( $? == 0 )) "status: ✖ mit klarem Text"
MAIN=45.93.249.81; lip_auto; lip_ufw_ok 45.81.234.105 && [ -L "$(lip_enabled)" ]; t $(( $? == 0 )) "danach wieder zusätzliche IP → update richtet alles wieder ein"
grep -q 'nc -vz 45.81.234.105 22 muss scheitern' "$T/st"* 2>/dev/null || { lip_status > "$T/st5" 2>&1; grep -q 'nc -vz 45.81.234.105 22 muss scheitern' "$T/st5"; }; t $(( $? == 0 )) "G5: status nennt den Test von außen (nc -vz … 22)"
# M2c: --vorbereiten – Firewall vor netplan
: > "$OUT"; ARGS=(an 45.81.234.106 --vorbereiten); cmd_loginip > "$T/vb" 2>&1; rc=$?
t $(( rc == 0 )) "an IP --vorbereiten ohne Schnittstelle → ok $(grep WARN "$OUT" | head -2)"
[ "$(lip_conf_ip)" = 45.81.234.106 ] && lip_ufw_ok 45.81.234.106 && [ "$(lip_docker_state 45.81.234.106)" = aktiv ] && [ ! -e "$(lip_avail)" ] && ! grep -q 45.81.234.105 "$UFW_DB"; t $(( $? == 0 )) "vorbereiten: Firewall für die neue IP steht, alte IP und nginx-Block weg (nginx erst mit Schnittstelle)"
grep -q 'OK Login-IP 45.81.234.106 vorbereitet' "$OUT" && ! grep -q 'selbsttest' "$T/vb"; t $(( $? == 0 )) "vorbereiten: klare Meldung, kein Selbsttest"
: > "$OUT"; lip_auto; [ ! -e "$(lip_avail)" ] && lip_ufw_ok 45.81.234.106 && grep -q 'nur die Firewall ist gesetzt' "$OUT"; t $(( $? == 0 )) "update vor netplan: nur Firewall, Hinweis"
grep -q '0. Zuerst die Firewall' <(lip_netplan_hint 1.2.3.4); t $(( $? == 0 )) "Anleitung: erst --vorbereiten, dann netplan"
IPADDR="$IPADDR\n2: eth0    inet 45.81.234.106/32 scope global eth0\\       valid_lft forever"
lip_auto; [ -L "$(lip_enabled)" ] && grep -q 'listen 45.81.234.106:443 ssl' "$(lip_avail)"; t $(( $? == 0 )) "nach netplan: update richtet nginx ein"
# aus
: > "$NGX_LOG"; : > "$UFW_LOG"; : > "$OUT"; cmd_loginip_out=$T/off; ARGS=(aus); cmd_loginip > "$cmd_loginip_out" 2>&1
[ ! -e "$LIP_CONF" ] && [ ! -e "$(lip_avail)" ] && [ ! -L "$(lip_enabled)" ] && cmp -s "$UFW_DB" "$T/ufw.orig" && cmp -s "$IPT_DB" "$T/ipt.orig" && [ ! -e "$LIP_DOCKER_FW" ] && grep -q '^svc reload nginx$' "$NGX_LOG"; t $(( $? == 0 )) "aus: Einstellung, nginx-Block, ufw- und Docker-Regeln weg, Rest genau wie vorher"
grep -q 'liefert jetzt ALLES aus' "$OUT" && grep -q 'aus netplan nehmen' "$OUT"; t $(( $? == 0 )) "aus: laute Warnung – IP liefert jetzt alles aus, Empfehlung netplan/wieder an"
! grep -qE '^ufw (--force )?delete [0-9]' "$UFW_LOG"; t $(( $? == 0 )) "aus: ufw-Regeln über die Regel gelöscht"
: > "$OUT"; lip_auto; ! grep -q STEP "$OUT" && [ ! -e "$(lip_avail)" ]; t $(( $? == 0 )) "update nach aus: bleibt aus"
ARGS=(status); cmd_loginip > "$T/st3" 2>&1; grep -q 'Login-IP: aus' "$T/st3"; t $(( $? == 0 )) "status nach aus: aus"
ARGS=(an); : > "$OUT"; ( cmd_loginip ) > /dev/null 2>&1; grep -q 'DIE Aufruf: ghostnode loginip an IP' "$OUT"; t $(( $? == 0 )) "an ohne IP → Aufruf-Hinweis"
ARGS=(unsinn); : > "$OUT"; ( cmd_loginip ) > /dev/null 2>&1; grep -q 'DIE Aufruf: ghostnode loginip \[status|an IP \[--vorbereiten\]|aus\]' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
FRONT=apache; ARGS=(an "$LIP"); : > "$OUT"; ( cmd_loginip ) > /dev/null 2>&1; grep -q 'DIE Login-IP geht nur mit nginx' "$OUT" && [ ! -e "$LIP_CONF" ]; t $(( $? == 0 )) "ohne nginx vorne → abgelehnt"; FRONT=nginx
# Einstellungsdatei wird nie ausgeführt
printf "LIP_IP='\$(touch %s/pwned)'\nLIP_IP='1.2.3.4; id'\n" "$T" > "$LIP_CONF"; [ -z "$(lip_conf_ip)" ] && [ ! -e "$T/pwned" ]; t $(( $? == 0 )) "Einstellungsdatei: ungültige Zeilen ignoriert, nie ausgeführt"
rm -f "$LIP_CONF"
unset -f ip public_ip nginx svc ufw _ufw lip_selftest

# ---- 7. Einbindung
E="$REPO/server/ghostnode-root.sh"
grep -q '^gn_modul_ok 64-loginip.sh && \. "\$GN_MOD_DIR/64-loginip.sh"   # gn-loginip$' "$E"; t $(( $? == 0 )) "Modul 64 wird geladen"
[ "$(grep -c '^        want web && lip_auto ' "$E")" = 2 ]; t $(( $? == 0 )) "install UND update rufen lip_auto"
awk '/^    install\)/{i=1} i && /fw_sync/{f=NR} i && /lip_auto/{print (f && NR > f) ? "ok" : "falsch"; exit}' "$E" | grep -qx ok; t $(( $? == 0 )) "install: lip_auto nach fw_sync (ufw-Regeln bleiben ganz oben)"
awk '/^    update\)/{u=1} u && /fw_sync/{f=NR} u && /lip_auto/{print (f && NR > f) ? "ok" : "falsch"; exit}' "$E" | grep -qx ok; t $(( $? == 0 )) "update: lip_auto nach fw_sync und setup_firewall"
grep -q '^  loginip \[status|an IP \[--vorbereiten\]|aus\]' "$E"; t $(( $? == 0 )) "Hilfe nennt loginip"
grep -q ' loginip ' "$E" && grep -q '\[ "\$prev" = loginip \] && \[ "\$COMP_CWORD" -eq 2 \]' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung"
grep -q 'loginip|login-ip) case "\$sub" in' "$REPO/server/lib/30-sperre.sh"; t $(( $? == 0 )) "Sperre: status nur lesen, an/aus sperren"
grep -q '^    loginip|login-ip) \[ -f "\$CONF" \]' "$E" && grep -q 'case "\$CMD" in loginip|login-ip) continue ;; esac' "$E"; t $(( $? == 0 )) "Befehls-Verteilung + Argumente"
grep -q "C('loginip-status', 'system'" "$REPO/server/module/54-uikatalog.sh" && grep -q "nur_lesen=True" <(grep loginip-status "$REPO/server/module/54-uikatalog.sh") && ! grep -q "loginip an\|loginip aus" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: nur status (an/aus nur im Terminal)"
grep -qF 'echo "if [ -x ${LIP_DOCKER_FW:-/usr/local/sbin/ghostnode-loginip-fw} ]; then ${LIP_DOCKER_FW:-/usr/local/sbin/ghostnode-loginip-fw}; fi"' "$REPO/server/module/25-firewall.sh"; t $(( $? == 0 )) "ghostnode-docker-fw ruft das Login-IP-Skript nach dem Neuaufbau von DOCKER-USER"
grep -q 'auth_login_ip_gate' "$REPO/admin.php" && grep -q 'function auth_login_ip_gate' "$REPO/inc/core/auth.php"; t $(( $? == 0 )) "Webseite: admin.php prüft X-GN-Login-IP (tools/tests/loginip_test.php)"
grep -q 'ghostnode loginip' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md beschreibt die Login-IP"

echo "loginip_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
