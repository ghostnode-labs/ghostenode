#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen/Funktionen werden vom eval-geladenen Block benutzt; „…“ ist Absicht
# Tests für die dauerhafte Zweit-Domain (Block „gn-zweitdomain“, Modul 65, ghostnode zweitdomain) – nur Attrappen in einem Wegwerf-Ordner:
# nichts unter /etc oder /var wird angefasst, kein echtes certbot/systemctl/docker, DNS-Antworten kommen aus einer Tabelle (erfundene Namen
# und Adressen aus den Dokumentationsbereichen 192.0.2.0/24, 198.51.100.0/24; Testname beispiel-zweit.test).
#  1. Eingaben (nur gültige Namen, nie die Hauptdomain), 2. DNS zeigt nicht hierher → NICHTS wird geändert, 3. eingeschaltet: nginx-Block
#  (keine Umleitung auf die Hauptdomain), Zertifikat, PHP-Umgebung, Mastodon; 4. idempotent, 5. Rückbau bei nginx-Fehler, 6. aus,
#  7. update, 8. status (DNS, Zertifikat gültig bis, nginx, Selbsttest, Mail-DNS-Text), 9. echter nginx -t (wenn nginx/openssl da sind).
# Aufruf: bash tools/tests/zweitdomain_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
bash -n "$REPO/server/module/65-zweitdomain.sh"; t $(( $? == 0 )) "bash -n Modul 65"
eval "$(root_func conf_source_ok)"
eval "$(root_func mstdn_env_get)"; eval "$(root_func mstdn_env_line)"; eval "$(root_func mstdn_env_put)"
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; chmod 750 "$CONF_DIR"
eval "$(root_block zweitdomain)"
declare -F zd_an zd_aus zd_update zd_status zd_apply zd_domain_ok cmd_zweitdomain zd_pool_line >/dev/null; t $(( $? == 0 )) "gn-zweitdomain-Block gefunden"

# ---- Umgebung (alles unter $T)
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; chmod 750 "$CONF_DIR"
ZD_CONF=$CONF_DIR/zweitdomain.conf; ZD_LE_DIR=$T/le; ZD_NGINX_DIR=$T/nginx; ZD_HOOK=$ZD_LE_DIR/renewal-hooks/deploy/ghostnode-zweitdomain.sh
ZD_POOL=$T/pool.conf; WEB_DIR=$T/web; mkdir -p "$WEB_DIR"
DOMAIN=ghostnode-labs.dev; FRONT=nginx; BACKEND_PORT=18080; LIVE_PORT=18090; LE_EMAIL=admin@example.org; NO_TLS=0; HAS_SYSTEMD=1
ZD=beispiel-zweit.test
OUT=$T/out.log; LOG=$T/act.log; : > "$OUT"; : > "$LOG"; FAILS=0; WARNINGS=()
ok() { echo "OK $*" >> "$OUT"; echo "OK $*"; }; warn() { echo "WARN $*" >> "$OUT"; echo "WARN $*"; }; fail() { echo "FAIL $*" >> "$OUT"; echo "FAIL $*"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; echo "DIE $*" >&2; exit 1; }; step() { echo "STEP $*" >> "$OUT"; }
save_kv() { local f=$1 v; shift; : > "$f.tmp"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f.tmp"; done; mv "$f.tmp" "$f"; }
install_quiet() { echo "apt $*" >> "$LOG"; }
public_ip() { echo 192.0.2.10; }
php_ver() { echo 8.3; }
nginx_h2_listen() { printf ' http2'; }; nginx_h2_on() { :; }
svc() { echo "svc $*" >> "$LOG"; }
NGX_UP=1; is_active() { { [ "$1" = nginx ] && [ "$NGX_UP" = 1 ]; } || [ "$1" = ghostnode-mastodon ]; }
NGX_FAIL=0
nginx() { echo "nginx $*" >> "$LOG"; case "${1:-}" in -t) [ "$NGX_FAIL" = 0 ] && return 0; echo "nginx: [emerg] Platzhalter-Fehler" >&2; return 1 ;; -v) echo "nginx version: nginx/1.24.0" >&2 ;; esac; return 0; }
# Tabelle: Name → IPv4-Adressen (leer = keine Antwort); eigene Adresse 192.0.2.10
declare -A DNS; DNS=()
zd_resolve() { local n=$1; [ -n "${DNS[$n]:-}" ] && tr ' ' '\n' <<<"${DNS[$n]}"; return 0; }
zd_local_ips() { echo 192.0.2.10; }
dns_ok_all() { DNS[$ZD]=192.0.2.10; DNS[www.$ZD]=192.0.2.10; }
CERT_MADE=0
certbot() {   # Attrappe: legt ein selbstsigniertes Zertifikat unter live/<cert-name> an (Namen aus -d)
    echo "certbot $*" >> "$LOG"
    local a names=() cn=""; while [ $# -gt 0 ]; do case "$1" in -d) names+=("$2"); shift 2 ;; --cert-name) cn=$2; shift 2 ;; *) shift ;; esac; done
    [ "${CERTBOT_FAIL:-0}" = 1 ] && { echo "Challenge failed (Platzhalter)"; return 1; }
    mkdir -p "$ZD_LE_DIR/live/$cn"; local san; san=$(printf 'DNS:%s,' "${names[@]}"); san=${san%,}
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 60 -subj "/CN=${names[0]}" -addext "subjectAltName=$san" \
        -keyout "$ZD_LE_DIR/live/$cn/privkey.pem" -out "$ZD_LE_DIR/live/$cn/fullchain.pem" >/dev/null 2>&1; CERT_MADE=$((CERT_MADE + 1))
}
CURL_ANS="200 0 "; CURL_WWW="301 0 https://$ZD/"
curl() { echo "curl $*" >> "$LOG"; case "$*" in *"www.$ZD:443"*) echo "$CURL_WWW" ;; *) echo "$CURL_ANS" ;; esac; }
# Mastodon-Attrappe (echte env-Funktionen aus dem Block gn-mastodon)
MSTDN_ENV=$T/mastodon.env; MSTDN_CONF=$T/mastodon.conf; MSTDN_UNIT=ghostnode-mastodon; MSTDN_LOG=$T/mstdn.log
mstdn_installed() { [ -f "$MSTDN_CONF" ]; }; mstdn_load() { :; }
mstdn_run_log() { echo "mstdn $*" >> "$LOG"; }; mstdn_dc() { :; }
printf 'LOCAL_DOMAIN=social.ghostnode-labs.dev\nSECRET_KEY_BASE=platzhalter\n' > "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"
printf "MSTDN_HOST='social.ghostnode-labs.dev'\n" > "$MSTDN_CONF"
printf '[ghostnode]\nuser = ghostnode\nenv[PATH] = /usr/local/bin:/usr/bin:/bin\n' > "$ZD_POOL"
mkdir -p "$ZD_NGINX_DIR/sites-available" "$ZD_NGINX_DIR/sites-enabled" "$ZD_NGINX_DIR/conf.d"
printf 'server {\n    listen 443 ssl;\n    server_name %s www.%s;\n}\n' "$DOMAIN" "$DOMAIN" > "$ZD_NGINX_DIR/sites-available/ghostnode.conf"; ln -s "$ZD_NGINX_DIR/sites-available/ghostnode.conf" "$ZD_NGINX_DIR/sites-enabled/ghostnode.conf"
ARGS=()

snap() { ( cd "$T" && { find etc le nginx -type f -o -type l 2>/dev/null | LC_ALL=C sort | while read -r f; do [ -L "$f" ] && echo "L $f" || { md5sum "$f"; }; done; md5sum pool.conf mastodon.env; } ); }
SITE=$ZD_NGINX_DIR/sites-available/$ZD_SITE

# ---- 1. Eingaben
for d in ghostnode-labs.de beispiel-zweit.test a.b-c.example.org xn--bcher-kva.example; do zd_domain_ok "$d"; t $(( $? == 0 )) "Name erlaubt: $d"; done
for d in "" ghostnode-labs.dev www.ghostnode-labs.dev x.ghostnode-labs.dev www.beispiel.de Beispiel.de foo a_b.de 'x.de;rm' '-x.de' 'x-.de' 1.2.3.4 'x.d' 'a..de' 'x.de/pfad' 'x.de y.de'; do
    zd_domain_ok "$d"; t $(( $? != 0 )) "Name abgelehnt: „$d“"
done
t $(( ${#ZD_CONF_VARS[@]} == 3 )) "nur drei Werte in der Einstellung (kein Geheimnis)"

# ---- 2. Vorgabe aus; DNS zeigt nicht hierher → nichts ändern
zd_enabled; t $(( $? != 0 )) "Vorgabe: aus (keine Einstellungsdatei)"
zd_status > "$T/s0.txt" 2>&1; grep -q 'Zweit-Domain: aus' "$T/s0.txt"; t $(( $? == 0 )) "status ohne Einstellung: aus"
[ ! -e "$ZD_CONF" ]; t $(( $? == 0 )) "status legt nichts an"
snap > "$T/vor.snap"; : > "$LOG"
DNS=(); zd_an "$ZD" > "$T/an0.txt" 2>&1; rc=$?
is "$rc" 0 "an ohne DNS: Rückgabe 0 (vorgemerkt)"
grep -q 'DNS zeigt noch nicht hierher' "$T/an0.txt" && grep -q 'vorgemerkt' "$T/an0.txt"; t $(( $? == 0 )) "an ohne DNS: deutlicher Hinweis „DNS zeigt noch nicht hierher“ + „vorgemerkt“"
grep -q '192.0.2.10' "$T/an0.txt"; t $(( $? == 0 )) "an ohne DNS: nennt die IP dieses Servers"
zd_load; is "$ZD_DOMAIN" "$ZD" "an ohne DNS: Name in der Einstellung vorgemerkt"; is "$ZD_APPLIED" "" "an ohne DNS: nicht als eingerichtet markiert"
is "$(zd_pool_line)" "" "an ohne DNS: keine Pool-Zeile"
zd_status > "$T/st0.txt" 2>&1; grep -q 'vorgemerkt' "$T/st0.txt"; t $(( $? == 0 )) "status zeigt „vorgemerkt“"
cp "$ZD_CONF" "$T/vorgemerkt.conf"; rm -f "$ZD_CONF"
snap > "$T/nach.snap"; cmp -s "$T/vor.snap" "$T/nach.snap"; t $(( $? == 0 )) "an ohne DNS: außer der Einstellung keine Datei verändert (nginx, Zertifikat, Pool, Mastodon)"
[ ! -s "$LOG" ]; t $(( $? == 0 )) "an ohne DNS: kein certbot/nginx/svc-Aufruf ($(tr '\n' ';' < "$LOG"))"
DNS[$ZD]=192.0.2.10; : > "$LOG"; zd_an "$ZD" > "$T/an1.txt" 2>&1; rc=$?
is "$rc" 0 "nur der Hauptname zeigt hierher (www fehlt): nur vorgemerkt"; rm -f "$ZD_CONF"; [ ! -s "$LOG" ] && [ ! -e "$SITE" ]; t $(( $? == 0 )) "… nichts eingerichtet"
DNS=([$ZD]="198.51.100.7" [www.$ZD]="198.51.100.7"); : > "$LOG"; zd_an "$ZD" > "$T/an2.txt" 2>&1; rc=$?
is "$rc" 0 "DNS zeigt auf eine fremde IP: nur vorgemerkt"; rm -f "$ZD_CONF"; grep -q '198.51.100.7' "$T/an2.txt"; t $(( $? == 0 )) "… Meldung nennt die gefundene fremde IP"; [ ! -s "$LOG" ]; t $(( $? == 0 )) "… nichts geändert"
# vorgemerkt → update richtet automatisch ein, sobald der DNS stimmt; vorher nicht
cp "$T/vorgemerkt.conf" "$ZD_CONF"; DNS=(); : > "$LOG"; ( zd_update ) > "$T/vm1.txt" 2>&1; is "$?" 0 "update bei vorgemerkter Domain ohne DNS: kein Abbruch"
[ ! -s "$LOG" ] && [ ! -e "$SITE" ]; t $(( $? == 0 )) "… nichts eingerichtet"
dns_ok_all; ( zd_update ) > "$T/vm2.txt" 2>&1; is "$?" 0 "update bei vorgemerkter Domain mit DNS: Erfolg"
[ -f "$SITE" ] && grep -q "ALTERNATE_DOMAINS=$ZD" "$MSTDN_ENV" && grep -q GN_ALT_DOMAIN "$ZD_POOL"; t $(( $? == 0 )) "… jetzt eingerichtet (nginx, Mastodon, Pool)"
zd_load; is "$ZD_APPLIED" 1 "… als eingerichtet markiert"
( zd_aus ) > /dev/null 2>&1; rm -f "$ZD_CONF"; rm -rf "$ZD_LE_DIR"; DNS=(); sed -i "/^ALTERNATE_DOMAINS=/d" "$MSTDN_ENV"
( zd_an ghostnode-labs.dev ) > "$T/an3.txt" 2>&1; rc=$?; is "$rc" 1 "an Hauptdomain: Abbruch"; grep -q 'Hauptdomain' "$T/an3.txt"; t $(( $? == 0 )) "… Meldung nennt die Hauptdomain"
( zd_an 'x.de;rm' ) > "$T/an4.txt" 2>&1; is "$?" 1 "an mit Sonderzeichen: Abbruch"
( zd_an '' ) > "$T/an5.txt" 2>&1; is "$?" 1 "an ohne Namen: Abbruch"
( zd_an "WWW.$ZD" ) > "$T/an6.txt" 2>&1; is "$?" 1 "an mit www.: Abbruch (Name ohne www angeben)"
( FRONT=apache; DNS=([$ZD]=192.0.2.10 [www.$ZD]=192.0.2.10); zd_an "$ZD" ) > "$T/an7.txt" 2>&1; is "$?" 1 "Apache vorne: Abbruch (nur mit nginx vorne)"
[ ! -e "$ZD_CONF" ] && [ ! -e "$SITE" ]; t $(( $? == 0 )) "Fehleingaben ändern nichts"

# ---- 3. DNS stimmt → einrichten
dns_ok_all; : > "$LOG"
zd_an "$ZD" > "$T/an8.txt" 2>&1; rc=$?; is "$rc" 0 "an mit passendem DNS: Erfolg"
[ -f "$SITE" ] && [ -L "$ZD_NGINX_DIR/sites-enabled/$ZD_SITE" ]; t $(( $? == 0 )) "nginx-Block geschrieben und aktiviert"
grep -qF "server_name $ZD www.$ZD;" "$SITE"; t $(( $? == 0 )) "nginx: HTTP-Block für Name + www"
grep -qF "server_name www.$ZD;" "$SITE" && grep -qF "return 301 https://$ZD\$request_uri;" "$SITE"; t $(( $? == 0 )) "nginx: www → Zweit-Domain (301)"
grep -qF "server_name $ZD;" "$SITE" && grep -qF "ssl_certificate $ZD_LE_DIR/live/$ZD_CERT/fullchain.pem;" "$SITE"; t $(( $? == 0 )) "nginx: HTTPS-Block mit eigenem Zertifikat"
grep -qF "proxy_pass http://127.0.0.1:18080;" "$SITE" && grep -qF 'proxy_set_header Host $host;' "$SITE"; t $(( $? == 0 )) "nginx: Webseite über Apache (Host-Kopf bleibt der Aufruf-Name)"
! grep -qF "$DOMAIN" "$SITE"; t $(( $? == 0 )) "nginx: KEINE Erwähnung/Umleitung der Hauptdomain im Block"
! grep -E 'return 30[12] ' "$SITE" | grep -vE "https://$ZD|/conplan.php" | grep -q . && [ "$(grep -cF "return 301 https://$ZD" "$SITE")" = 2 ]; t $(( $? == 0 )) "nginx: Umleitungen gehen nur auf die Zweit-Domain (http→https, www→Domain) bzw. con.php"
grep -qF 'location ^~ /data/ { return 404; }' "$SITE" && grep -qF 'location /live/ {' "$SITE" && grep -q 'Strict-Transport-Security' "$SITE" && ! grep -q includeSubDomains "$SITE"; t $(( $? == 0 )) "nginx: data/ gesperrt, Live-Dienst, HSTS ohne Unterdomains"
grep -qF "certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m $LE_EMAIL --keep-until-expiring --expand --cert-name $ZD_CERT -d $ZD -d www.$ZD" "$LOG"; t $(( $? == 0 )) "Zertifikat: certbot webroot für Name + www, eigener Name"
[ -x "$ZD_HOOK" ] && grep -q "RENEWED_LINEAGE" "$ZD_HOOK" && grep -q "nginx" "$ZD_HOOK"; t $(( $? == 0 )) "Verlängerung: Hook lädt nginx nach (nur für dieses Zertifikat)"
n_tls=$(grep -c '^nginx -t' "$LOG"); t $(( n_tls >= 2 )) "nginx -t vor jedem Neuladen ($n_tls×)"
grep -q "^svc reload nginx" "$LOG"; t $(( $? == 0 )) "nginx neu geladen"
zd_load; is "$ZD_DOMAIN" "$ZD" "Einstellung: Domain gespeichert"; is "$ZD_APPLIED" 1 "Einstellung: eingerichtet"; is "$(stat -c %a "$ZD_CONF")" 640 "Einstellung 0640"
! grep -qiE 'pass|secret|token|key' "$ZD_CONF"; t $(( $? == 0 )) "Einstellung enthält nichts Geheimes"
grep -qxF "env[GN_ALT_DOMAIN] = \"$ZD\"" "$ZD_POOL" && grep -q '^env\[PATH\]' "$ZD_POOL" && [ "$(grep -c GN_ALT_DOMAIN "$ZD_POOL")" = 1 ]; t $(( $? == 0 )) "PHP-FPM-Pool: GN_ALT_DOMAIN gesetzt (einmal), übriges unverändert"
grep -q '^svc reload php8.3-fpm' "$LOG"; t $(( $? == 0 )) "PHP-FPM neu geladen"
is "$(zd_pool_line)" "env[GN_ALT_DOMAIN] = \"$ZD\"" "setup_web-Zeile (zd_pool_line) = dieselbe Zeile"
grep -qx "ALTERNATE_DOMAINS=$ZD" "$MSTDN_ENV" && grep -q '^LOCAL_DOMAIN=social.ghostnode-labs.dev$' "$MSTDN_ENV" && grep -q '^SECRET_KEY_BASE=platzhalter$' "$MSTDN_ENV"; t $(( $? == 0 )) "Mastodon: ALTERNATE_DOMAINS gesetzt, andere Zeilen unverändert"
[ "$(stat -c %a "$MSTDN_ENV")" = 600 ]; t $(( $? == 0 )) "mastodon.env bleibt 0600"
grep -q '^mstdn mstdn_dc up -d --force-recreate web sidekiq streaming' "$LOG"; t $(( $? == 0 )) "Mastodon neu gestartet (Änderung)"
! grep -qiE 'mailcow|mcow|postfix|dovecot' "$LOG"; t $(( $? == 0 )) "Mail/Mailcow wird nicht angefasst"
! grep -qE 'https?://' <(grep -v "$ZD" "$T/an8.txt" || true); t $(( $? == 0 )) "Ausgabe ohne fremde Adressen"

# ---- 4. idempotent
snap > "$T/an.snap"; : > "$LOG"; cc=$CERT_MADE
zd_an "$ZD" > "$T/an9.txt" 2>&1; is "$?" 0 "zweites an: Erfolg"
snap > "$T/an2.snap"; cmp -s "$T/an.snap" "$T/an2.snap"; t $(( $? == 0 )) "zweites an: alle Dateien unverändert"
is "$CERT_MADE" "$cc" "zweites an: kein neues Zertifikat"
! grep -qE '^(certbot|svc reload|mstdn)' "$LOG"; t $(( $? == 0 )) "zweites an: kein certbot, kein Neuladen, kein Mastodon-Neustart ($(tr '\n' ';' < "$LOG"))"
: > "$LOG"; ( zd_update ) > "$T/up1.txt" 2>&1; is "$?" 0 "update bei passendem DNS: Erfolg"; snap > "$T/up.snap"; cmp -s "$T/an.snap" "$T/up.snap"; t $(( $? == 0 )) "update: idempotent (nichts verändert)"
! grep -qE '^(certbot|svc reload|mstdn)' "$LOG"; t $(( $? == 0 )) "update: kein certbot/Neuladen"
( zd_an andere-zweit.test ) > "$T/an10.txt" 2>&1; is "$?" 1 "andere Domain bei eingeschalteter Zweit-Domain: Abbruch"; grep -q 'zuerst: ghostnode zweitdomain aus' "$T/an10.txt"; t $(( $? == 0 )) "… Meldung nennt „aus“"

# ---- 5. update bei später ungültigem DNS: nichts ändern
DNS=(); snap > "$T/d0.snap"; : > "$LOG"; ( zd_update ) > "$T/up2.txt" 2>&1; is "$?" 0 "update ohne DNS: kein Abbruch"
grep -q 'DNS zeigt noch nicht hierher' "$T/up2.txt"; t $(( $? == 0 )) "update ohne DNS: Hinweis"
snap > "$T/d1.snap"; cmp -s "$T/d0.snap" "$T/d1.snap"; t $(( $? == 0 )) "update ohne DNS: nichts verändert"; [ ! -s "$LOG" ]; t $(( $? == 0 )) "update ohne DNS: keine Aufrufe"
dns_ok_all

# ---- 6. fremde ALTERNATE_DOMAINS bleiben; aus
printf 'ALTERNATE_DOMAINS=fremd.example\n' >> "$MSTDN_ENV"; mstdn_env_put ALTERNATE_DOMAINS "fremd.example"; : > "$LOG"
zd_an "$ZD" > /dev/null 2>&1; grep -qx "ALTERNATE_DOMAINS=fremd.example,$ZD" "$MSTDN_ENV"; t $(( $? == 0 )) "Mastodon: fremder Eintrag bleibt, Zweit-Domain wird ergänzt"
: > "$LOG"; zd_aus > "$T/aus1.txt" 2>&1; is "$?" 0 "aus: Erfolg"
[ ! -e "$SITE" ] && [ ! -e "$ZD_NGINX_DIR/sites-enabled/$ZD_SITE" ]; t $(( $? == 0 )) "aus: nginx-Block entfernt"
[ -s "$ZD_NGINX_DIR/sites-available/ghostnode.conf" ] && [ -L "$ZD_NGINX_DIR/sites-enabled/ghostnode.conf" ]; t $(( $? == 0 )) "aus: Haupt-Block unberührt"
! grep -q GN_ALT_DOMAIN "$ZD_POOL" && grep -q '^env\[PATH\]' "$ZD_POOL"; t $(( $? == 0 )) "aus: PHP-Umgebung ohne GN_ALT_DOMAIN"
grep -qx "ALTERNATE_DOMAINS=fremd.example" "$MSTDN_ENV"; t $(( $? == 0 )) "aus: nur die Zweit-Domain aus ALTERNATE_DOMAINS entfernt"
zd_enabled; t $(( $? != 0 )) "aus: Einstellung leer"; [ -s "$ZD_LE_DIR/live/$ZD_CERT/fullchain.pem" ]; t $(( $? == 0 )) "aus: Zertifikat bleibt liegen"
grep -q '^mstdn mstdn_dc up' "$LOG"; t $(( $? == 0 )) "aus: Mastodon-Neustart nur wegen der Änderung"
is "$(zd_pool_line)" "" "aus: setup_web schreibt keine Zeile"
: > "$LOG"; zd_aus > "$T/aus2.txt" 2>&1; is "$?" 0 "zweites aus: nichts zu tun"; [ ! -s "$LOG" ]; t $(( $? == 0 )) "zweites aus: keine Aufrufe"
( zd_update ) > /dev/null 2>&1; [ ! -e "$SITE" ]; t $(( $? == 0 )) "update bei „aus“: bringt nichts zurück"
# Mastodon-env ohne ALTERNATE_DOMAINS, wenn nur wir sie gesetzt hatten
sed -i '/^ALTERNATE_DOMAINS=/d' "$MSTDN_ENV"; zd_an "$ZD" > /dev/null 2>&1; zd_aus > /dev/null 2>&1; ! grep -q ALTERNATE_DOMAINS "$MSTDN_ENV"; t $(( $? == 0 )) "aus: Zeile ganz entfernt, wenn nur unsere drin war"

# ---- 7. nginx-Fehler: Rückbau, nichts bleibt liegen
rm -f "$ZD_CONF"; rm -rf "$ZD_LE_DIR"; DNS=(); dns_ok_all; NGX_FAIL=1; snap > "$T/f0.snap"
( zd_an "$ZD" ) > "$T/f1.txt" 2>&1; is "$?" 1 "nginx -t schlägt fehl: Abbruch"
grep -q 'zurückgenommen' "$T/f1.txt"; t $(( $? == 0 )) "… Meldung „zurückgenommen“"
[ ! -e "$SITE" ] && [ ! -e "$ZD_NGINX_DIR/sites-enabled/$ZD_SITE" ] && [ ! -e "$ZD_CONF" ]; t $(( $? == 0 )) "… kein Block, kein Link, keine Einstellung übrig"
NGX_FAIL=0; zd_an "$ZD" > /dev/null 2>&1; NGX_FAIL=1
printf '# alt\n' >> "$SITE"; cp "$SITE" "$T/site.alt"   # erneutes Schreiben schlägt fehl → alter Inhalt zurück
( zd_nginx "$ZD" ) > /dev/null 2>&1; cmp -s "$SITE" "$T/site.alt"; t $(( $? == 0 )) "Fehler beim Neuschreiben: alter Block wiederhergestellt"
NGX_FAIL=0
# fremder Block bedient den Namen schon
zd_aus > /dev/null 2>&1; printf 'server {\n    server_name %s;\n}\n' "$ZD" > "$ZD_NGINX_DIR/sites-available/fremd.conf"; ln -s "$ZD_NGINX_DIR/sites-available/fremd.conf" "$ZD_NGINX_DIR/sites-enabled/fremd.conf"
( zd_an "$ZD" ) > "$T/f2.txt" 2>&1; is "$?" 1 "Name schon von anderem nginx-Block bedient: Abbruch"; grep -q 'fremd.conf' "$T/f2.txt"; t $(( $? == 0 )) "… Meldung nennt den Block"; [ ! -e "$SITE" ]; t $(( $? == 0 )) "… nichts geschrieben"
rm -f "$ZD_NGINX_DIR/sites-enabled/fremd.conf" "$ZD_NGINX_DIR/sites-available/fremd.conf"
# Zertifikat nicht zu bekommen: nginx bleibt bei Hinweis, kein Abbruch
rm -rf "$ZD_LE_DIR" "$ZD_CONF"; CERTBOT_FAIL=1; ( zd_an "$ZD" ) > "$T/f3.txt" 2>&1; is "$?" 0 "certbot scheitert: kein Abbruch"
grep -q 'Zertifikat für .* nicht erhalten' "$T/f3.txt"; t $(( $? == 0 )) "… Warnung"
grep -qF 'return 503' "$SITE" && ! grep -q 'listen 443' "$SITE"; t $(( $? == 0 )) "… ohne Zertifikat: nur ACME + Hinweis auf Port 80, kein HTTPS-Block"
CERTBOT_FAIL=0; zd_an "$ZD" > /dev/null 2>&1; grep -q 'listen 443' "$SITE"; t $(( $? == 0 )) "… später mit Zertifikat: HTTPS-Block"
zd_aus > /dev/null 2>&1

# ---- 8. status
zd_an "$ZD" > /dev/null 2>&1; FAILS=0; : > "$LOG"
zd_status > "$T/st1.txt" 2>&1
for k in "Zweit-Domain: $ZD" "✔ $ZD → 192.0.2.10" "✔ www.$ZD → 192.0.2.10" "Zertifikat: ja, gültig bis 20" "nginx: aktiv" "Selbsttest" "https://$ZD/ → HTTP 200, Zertifikat passt" \
         "https://www.$ZD/ → HTTP 301 nach https://$ZD/, Zertifikat passt" "$ZD.                 MX    10 mail.$ZD." 'v=spf1 mx -all' "_dmarc.$ZD." 'v=DMARC1' "dkim._domainkey.$ZD." 'ghostnode mailcow domain'; do
    grep -qF -- "$k" "$T/st1.txt"; t $(( $? == 0 )) "status zeigt: $k"
done
is "$FAILS" 0 "status bei gesundem Stand: keine Fehler"
grep -q 'curl .*--resolve '"$ZD"':443:127.0.0.1' "$LOG"; t $(( $? == 0 )) "Selbsttest per curl --resolve auf diesen Server"
CURL_ANS="000 60 "; FAILS=0; zd_status > "$T/st2.txt" 2>&1; grep -q "✖ https://$ZD/ → HTTP 000" "$T/st2.txt" && [ "$FAILS" -ge 1 ]; t $(( $? == 0 )) "status: Zertifikat passt nicht → Fehler gemeldet"; CURL_ANS="200 0 "
DNS=(); FAILS=0; zd_status > "$T/st3.txt" 2>&1; grep -q 'DNS zeigt noch nicht hierher' "$T/st3.txt" && [ "$FAILS" = 0 ]; t $(( $? == 0 )) "status ohne DNS: Warnung „DNS zeigt noch nicht hierher“, kein Fehler"; dns_ok_all
NGX_UP=0; zd_status > "$T/st4.txt" 2>&1; grep -q 'nginx: Block fehlt/nicht aktiv' "$T/st4.txt"; t $(( $? == 0 )) "status: nginx nicht aktiv erkannt"; NGX_UP=1
rm -f "$ZD_LE_DIR/live/$ZD_CERT/fullchain.pem"; zd_status > "$T/st5.txt" 2>&1; grep -q 'Zertifikat: fehlt' "$T/st5.txt"; t $(( $? == 0 )) "status: fehlendes Zertifikat erkannt"
! grep -qiE 'password|passwort:|secret|token' "$T/st1.txt"; t $(( $? == 0 )) "status zeigt keine Geheimnisse"
zd_aus > /dev/null 2>&1; rm -rf "$ZD_LE_DIR"

# ---- 9. Einstellungsdatei: unsicher/beschädigt → wie „aus“ (nie ausführen)
printf "ZD_DOMAIN='x.de;touch %s/pwned'\nZD_APPLIED='1'\nZD_SINCE=''\n" "$T" > "$ZD_CONF"; chmod 640 "$ZD_CONF"
zd_enabled; t $(( $? != 0 )) "beschädigter Name in der Einstellung: wie aus"; [ ! -e "$T/pwned" ]; t $(( $? == 0 )) "nichts ausgeführt"
is "$(zd_pool_line)" "" "beschädigte Einstellung: keine Pool-Zeile"
rm -f "$ZD_CONF"

# ---- 10. Einbindung im Einstieg
grep -q '^gn_modul_ok 65-zweitdomain.sh && ' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Modul 65 wird geladen"
grep -qE '^[[:space:]]+zweitdomain\|' "$REPO/server/ghostnode-root.sh" && grep -q 'cmd_zweitdomain' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Befehl zweitdomain im Dispatch"
grep -q 'zd_enabled; then ( zd_update )' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "ghostnode update ruft zd_update (nur wenn eingeschaltet)"
grep -q 'zd_pool_line' "$REPO/server/module/04-web.sh"; t $(( $? == 0 )) "setup_web schreibt GN_ALT_DOMAIN in den Pool (bleibt nach update erhalten)"
grep -q '^  zweitdomain ' "$REPO/server/ghostnode-root.sh" && grep -q 'compgen -W "status an aus"' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Hilfe und Tab-Vervollständigung"
# Der Block selbst nennt weder die Hauptdomain als Ziel noch eine feste Adresse
! root_block zweitdomain | grep -vE '^[[:space:]]*#' | grep -qE 'ghostnode-labs\.(dev|de)|45\.93\.249\.81'; t $(( $? == 0 )) "Block enthält keine festen Domains/IPs"

# ---- 11. echter nginx -t mit dem erzeugten Block (wenn nginx + openssl da sind)
if command -v nginx >/dev/null 2>&1 && [ -x /usr/sbin/nginx ] || command -v /usr/sbin/nginx >/dev/null 2>&1; then
    if command -v openssl >/dev/null 2>&1; then
        NG=$T/ngx; mkdir -p "$NG/tmp" "$WEB_DIR/errors"; zd_domain_ok "$ZD"
        certbot certonly --webroot -d "$ZD" -d "www.$ZD" --cert-name "$ZD_CERT" > /dev/null 2>&1
        { echo "worker_processes 1; pid $NG/nginx.pid; error_log $NG/error.log; daemon off;"; echo "events { worker_connections 16; }"
          echo "http { client_body_temp_path $NG/tmp; proxy_temp_path $NG/tmp; fastcgi_temp_path $NG/tmp; uwsgi_temp_path $NG/tmp; scgi_temp_path $NG/tmp; access_log off;"
          zd_nginx_text "$ZD" 1 | sed "s#/var/log/nginx/#$NG/#g"; echo "}"; } > "$NG/nginx.conf"
        /usr/sbin/nginx -t -p "$NG" -c "$NG/nginx.conf" > "$NG/t.log" 2>&1; t $(( $? == 0 )) "echter nginx -t: Block gültig (HTTP + HTTPS) $(tail -2 "$NG/t.log" | tr '\n' ' ')"
        { echo "worker_processes 1; pid $NG/nginx.pid; error_log $NG/error.log; daemon off;"; echo "events { worker_connections 16; }"
          echo "http { client_body_temp_path $NG/tmp; proxy_temp_path $NG/tmp; fastcgi_temp_path $NG/tmp; uwsgi_temp_path $NG/tmp; scgi_temp_path $NG/tmp; access_log off;"
          zd_nginx_text "$ZD" 0 | sed "s#/var/log/nginx/#$NG/#g"; echo "}"; } > "$NG/nginx0.conf"
        /usr/sbin/nginx -t -p "$NG" -c "$NG/nginx0.conf" > "$NG/t0.log" 2>&1; t $(( $? == 0 )) "echter nginx -t: Block ohne Zertifikat gültig"
    else echo "übersprungen: openssl fehlt – echter nginx -t nicht geprüft"; fi
else echo "übersprungen: nginx fehlt – echter nginx -t nicht geprüft"; fi

echo "zweitdomain_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
