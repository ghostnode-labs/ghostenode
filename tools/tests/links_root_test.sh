#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für 🔗 GhostLinks auf dem Root-Server (Block „gn-links“, Modul 81) – nur Attrappen in einem Wegwerf-Ordner.
#  1. einrichten ohne/mit DNS, update wiederholbar, entfernen, Fehler zurückgenommen  2. Einbindung (Befehl, Hilfe, Optionen, Sperre)
#  3. falls nginx + node da sind: der erzeugte Block läuft echt (nur 127.0.0.1) – nur die Kurzlinks, sonst 404, Unterdomains nicht
# Aufruf: bash tools/tests/links_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/81-links.sh"
T=$(mktemp -d); NG_PID=''; FC_PID=''
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
cleanup() { [ -n "$NG_PID" ] && kill "$NG_PID" 2>/dev/null; [ -n "$FC_PID" ] && kill "$FC_PID" 2>/dev/null; rm -rf "${T:?}"; }
trap cleanup EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 81"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck Modul 81 $(head -c 300 "$T/sc")"; fi

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/web/inc/modules" "$T/web/assets/css"
LNK_NGINX_DIR=$T/nginx; LNK_LE_LIVE=$T/le; LNK_POOL=$T/pool.conf; LNK_SOCK=$T/fpm.sock; LNK_ACME=$T/acme
WEB_DIR=$T/web
echo '<?php' > "$WEB_DIR/l.php"; echo '<?php' > "$WEB_DIR/inc/modules/ghostlinks.php"; echo 'body{}' > "$WEB_DIR/assets/css/ghostlinks-short.css"; echo '<?php geheim' > "$WEB_DIR/admin.php"
eval "$(root_func save_kv)"
eval "$(root_block voice)"    # kv_upsert
eval "$(root_block links)"
eval "$(root_func apache_conf_umbauen)"
declare -F lnk_install lnk_update lnk_auto lnk_status lnk_remove lnk_check cmd_links lnk_nginx_conf >/dev/null; t $(( $? == 0 )) "gn-links-Block gefunden"
LNK_ENV=$CONF_DIR/links.env
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { :; }; svc() { echo "svc $*" >> "$LOG"; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; if [ "$1" = delete ]; then while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && rm -rf "${LNK_LE_LIVE:?}/${2:?}"; shift; done; return 0; fi; [ "${CERT_OK:-0}" = 1 ] || return 1; local h=''; while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && h=$2; shift; done; mkdir -p "$LNK_LE_LIVE/$h"; echo x > "$LNK_LE_LIVE/$h/fullchain.pem"; echo x > "$LNK_LE_LIVE/$h/privkey.pem"; }
openssl() { echo "DNS:kurz.test, DNS:www.kurz.test"; }
DNS=0; dns_ok() { [ "$DNS" = 1 ]; }; public_ip() { echo 203.0.113.7; }
php_ver() { echo 8.3; }; nginx_h2_listen() { :; }; nginx_h2_on() { :; }; nginx_ver() { echo 1.24.0; }
DOMAIN=example.org; ARGS=(); NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx
printf '[ghostnode]\nuser = ghostnode\nenv[GN_X] = "1"\n' > "$LNK_POOL"
printf "GN_DB='x'\n" > "$CONF_DIR/web.env"
NG=$LNK_NGINX_DIR/sites-available/ghostnode-links.conf

( lnk_auto ); [ ! -e "$LNK_ENV" ] && ! has "$LOG" certbot; t $(( $? == 0 )) "update ohne Einrichtung: nichts"
( cmd_links ) >/dev/null 2>&1; is "$?" "0" "status ohne Einrichtung läuft"; has "$OUT" 'WARN nicht eingerichtet'; t $(( $? == 0 )) "status sagt: nicht eingerichtet"
( ARGS=(einrichten); cmd_links ) >/dev/null 2>&1; is "$?" "1" "einrichten ohne --domain bricht ab"
for d in example.org www.example.org 'a b.de' 'x' '-a.de' 'kurz.test;rm'; do ( ARGS=(einrichten "--domain=$d"); cmd_links ) >/dev/null 2>&1; t $(( $? != 0 )) "Domain abgelehnt: $d"; done
[ ! -e "$LNK_ENV" ] && [ ! -e "$NG" ]; t $(( $? == 0 )) "nichts geschrieben"

# ---- ohne DNS
: > "$OUT"; ( ARGS=(einrichten --domain=Kurz.Test); cmd_links ) >/dev/null 2>&1; is "$?" "0" "einrichten ohne DNS läuft durch"
has "$OUT" 'WARN GhostLinks: kurz\.test zeigt \(noch\) nicht auf diesen Server'; t $(( $? == 0 )) "klare Meldung"
has "$NG" 'return 503;' && ! has "$NG" 'listen 443' && ! has "$NG" 'fastcgi_pass'; t $(( $? == 0 )) "ohne Zertifikat: nur ACME + 503"
! has "$CONF_DIR/web.env" 'GN_LINKS_HOST'; t $(( $? == 0 )) "Webseite zeigt noch nicht auf die Kurz-Domain"
is "$(stat -c %a "$LNK_ENV")" "640" "links.env 0640"

# ---- mit DNS + Zertifikat
DNS=1; CERT_OK=1; : > "$LOG"
( ARGS=(); lnk_auto ) >/dev/null 2>&1
has "$LOG" '^certbot certonly --webroot .*--cert-name kurz\.test -d kurz\.test -d www\.kurz\.test'; t $(( $? == 0 )) "Zertifikat für Domain und www"
has "$LNK_POOL" '^env\[GN_LINKS_HOST\] = "kurz\.test"$' && has "$LNK_POOL" '^env\[GN_LINKS_SITE\] = "https://example\.org"$' && has "$LNK_POOL" '^env\[GN_X\]' && has "$CONF_DIR/web.env" "GN_LINKS_HOST='kurz\.test'"; t $(( $? == 0 )) "Webseite kennt Kurz-Domain (Pool + web.env)"
has "$NG" 'add_header Strict-Transport-Security "max-age=31536000" always;' && ! has "$NG" 'includeSubDomains'; t $(( $? == 0 )) "HSTS ohne includeSubDomains"
has "$NG" 'server_name \*\.kurz\.test;' && has "$NG" 'return 444;' && has "$NG" 'ssl_reject_handshake on;'; t $(( $? == 0 )) "Unterdomains: 444 bzw. kein TLS"
! has "$NG" 'proxy_pass|try_files|^ *root [^$]*web' && has "$NG" 'location / \{ return 404; \}'; t $(( $? == 0 )) "kein Proxy, keine Ordnerfreigabe, sonst 404"
is "$(grep -c 'fastcgi_param SCRIPT_FILENAME' "$NG")" "4" "vier Wege, alle nach l.php"
is "$(grep 'SCRIPT_FILENAME' "$NG" | sort -u | grep -c "/l\.php;")" "1" "immer l.php"
! grep -q 'access_log /' "$NG" && [ "$(grep -c 'access_log off;' "$NG")" -ge 3 ]; t $(( $? == 0 )) "kein Zugriffsprotokoll"
cp "$NG" "$T/ng.good"; cp "$NG" "$T/ng.live"; ( lnk_update ) >/dev/null 2>&1; cmp -s "$NG" "$T/ng.good" && is "$(grep -c GN_LINKS_HOST "$LNK_POOL")" "1" "update wiederholbar"
NGINX_OK=0; : > "$OUT"; ( lnk_update ) >/dev/null 2>&1; NGINX_OK=1; cmp -s "$NG" "$T/ng.good" && has "$OUT" 'zurückgenommen'; t $(( $? == 0 )) "nginx-Fehler: alter Block bleibt"
# andere Domain ohne „entfernen“
: > "$OUT"; ( ARGS=(einrichten --domain=andere.test); cmd_links ) >/dev/null 2>&1; [ $? != 0 ] && cmp -s "$NG" "$T/ng.good" && has "$LNK_ENV" "LINKS_HOST='kurz\.test'" && has "$OUT" 'läuft schon auf kurz\.test'; t $(( $? == 0 )) "Domain-Wechsel nur bewusst (erst entfernen)"
# Kollision
mkdir -p "$LNK_NGINX_DIR/sites-enabled"; printf 'server { listen 80; server_name kurz.test; }\n' > "$LNK_NGINX_DIR/sites-enabled/fremd.conf"; : > "$OUT"
( lnk_update ) >/dev/null 2>&1; has "$OUT" 'wird schon von .*fremd\.conf bedient'; t $(( $? == 0 )) "belegter Name: nichts geändert"; rm "$LNK_NGINX_DIR/sites-enabled/fremd.conf"
( ARGS=(entfernen --domain=andere.test); cmd_links ) >/dev/null 2>&1; t $(( $? != 0 )) "entfernen mit fremder Domain abgelehnt"
( ARGS=(entfernen --ja); cmd_links ) >/dev/null 2>&1
[ ! -e "$NG" ] && ! has "$LNK_POOL" 'GN_LINKS' && ! has "$CONF_DIR/web.env" 'GN_LINKS' && has "$CONF_DIR/web.env" "GN_DB='x'"; t $(( $? == 0 )) "entfernen: Block und Werte weg, Rest bleibt"
: > "$LOG"; ( ARGS=(); lnk_auto ) >/dev/null 2>&1; [ ! -e "$NG" ]; t $(( $? == 0 )) "update richtet Entferntes nicht wieder ein"

# ---- 2. Einbindung
has "$RSRC" '^gn_modul_ok 81-links\.sh && \. "\$GN_MOD_DIR/81-links\.sh"' && has "$RSRC" 'links\|ghostlinks\) \[ -f "\$CONF" \].*cmd_links ;;'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
is "$(grep -c 'lnk_auto || true' "$REPO/server/ghostnode-root.sh")" "2" "Teil von install und update"
has "$RSRC" 'lnk_check   # ' && has "$RSRC" 'case "\$CMD" in links\|ghostlinks\) continue' && has "$RSRC" '^  links \[status\|einrichten\|update\|entfernen\]'; t $(( $? == 0 )) "check, Optionen, Hilfe"
eval "$(root_func gn_lock_readonly)"
( CMD=links; ARGS=(status); gn_lock_readonly ) && ! ( CMD=links; ARGS=(einrichten); gn_lock_readonly ); t $(( $? == 0 )) "status liest nur, einrichten nimmt die Sperre"
grep -q "links.php'" "$REPO/server/module/04-web.sh"; t $(( $? == 0 )) "Apache: Kamera auf links.php erlaubt"

# ---- Kamera-Kopfzeile: nur links.php (und alter18.php), auch für bestehende Einrichtungen mit „update“
CAM='Header always set Permissions-Policy "camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
DENY='Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
MIC='Header always set Permissions-Policy "camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()"'
# Ausdrücke mit camera=(self) in setup_web: genau die beiden Seiten
is "$(awk '/^<(If|ElseIf) /{e=$0} /^Header always set Permissions-Policy "camera=\(self\)/{print e}' "$REPO/server/module/04-web.sh" | grep -o "/[a-z0-9]*\.php" | sort | tr '\n' ' ')" "/alter18.php /links.php " "setup_web: camera=(self) nur alter18.php und links.php"
! grep -rh 'add_header Permissions-Policy' "$REPO/server/module" | grep -q 'camera=(self)' && ! has "$MOD" 'add_header Permissions-Policy'; t $(( $? == 0 )) "nginx: nirgends camera=(self), Kurz-Domain ohne Kamera"
grep -qF 'lnk_apache_migrate' "$REPO/server/module/73-update.sh" && grep -qF 'upd_run_webseite' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "„update“ zieht die Kamera-Freigabe nach"
LNK_APACHE_CONF=$T/security.conf; APACHE_OK=1; apachectl() { [ "$APACHE_OK" = 1 ]; }
# Stand mit alter18 + community (ohne links.php)
printf 'ServerTokens Prod\n<If "%%{REQUEST_URI} == %s">\n%s\n</If>\n<ElseIf "%%{REQUEST_URI} == %s">\n%s\n</ElseIf>\n<Else>\n%s\n</Else>\nProtocols http/1.1\n' "'/alter18.php'" "$CAM" "'/community.php'" "$MIC" "$DENY" > "$LNK_APACHE_CONF"
( lnk_apache_migrate ) >/dev/null 2>&1
awk '/alter18/{a=NR} /links\.php.">/{l=NR} /^<Else>/{e=NR} END{exit !(a && l>a && e>l)}' "$LNK_APACHE_CONF" && grep -A1 -F "== '/links.php'" "$LNK_APACHE_CONF" | grep -qxF "$CAM" && grep -qxF "$MIC" "$LNK_APACHE_CONF" && grep -qxF "$DENY" "$LNK_APACHE_CONF"; t $(( $? == 0 )) "Migration: Eintrag vor <Else>, Rest bleibt"
cp "$LNK_APACHE_CONF" "$T/sec.1"; ( lnk_apache_migrate ) >/dev/null 2>&1; cmp -s "$LNK_APACHE_CONF" "$T/sec.1"; t $(( $? == 0 )) "Migration wiederholbar"
printf 'ServerTokens Prod\n%s\nProtocols http/1.1\n' "$DENY" > "$LNK_APACHE_CONF"; ( lnk_apache_migrate ) >/dev/null 2>&1
is "$(grep -c -xF "$CAM" "$LNK_APACHE_CONF") $(grep -c -xF "$DENY" "$LNK_APACHE_CONF") $(grep -c '^<Else>' "$LNK_APACHE_CONF")" "2 1 1" "Migration aus einer einzelnen Zeile: alter18 + links, sonst gesperrt"
printf '%s\n' "$DENY" > "$LNK_APACHE_CONF"; APACHE_OK=0; ( lnk_apache_migrate ) >/dev/null 2>&1; APACHE_OK=1; is "$(cat "$LNK_APACHE_CONF")" "$DENY" "configtest-Fehler: alter Stand zurück"
printf 'ServerTokens Prod\n' > "$LNK_APACHE_CONF"; ( lnk_apache_migrate ) >/dev/null 2>&1; is "$(cat "$LNK_APACHE_CONF")" "ServerTokens Prod" "ohne eigene Zeile: nichts ändern"
printf 'Header always set Permissions-Policy "fremd=()"\n' > "$LNK_APACHE_CONF"; : > "$OUT"; ( lnk_apache_migrate ) >/dev/null 2>&1; has "$OUT" 'nicht erkannt' && is "$(wc -l < "$LNK_APACHE_CONF" | tr -d ' ')" "1" "unbekannte Zeile: nur Warnung"

# Schreibfehler beim Umbau: nie leeren, nie „OK“
printf 'ServerTokens Prod\n<Else>\n%s\n</Else>\n' "$DENY" > "$LNK_APACHE_CONF"; cp -a "$LNK_APACHE_CONF" "$T/sec.ok"; chmod 604 "$LNK_APACHE_CONF"
for kaputt in 'awk() { return 1; }' 'awk() { return 0; }' 'awk() { echo abgeschnitten; }' 'awk() { command awk "$@" | head -n 2; }' 'cp() { return 1; }' 'mv() { return 1; }' 'mktemp() { return 1; }'; do
    : > "$OUT"; ( eval "$kaputt"; lnk_apache_migrate ) >/dev/null 2>&1; rc=$?
    [ "$rc" != 0 ] && cmp -s "$LNK_APACHE_CONF" "$T/sec.ok" && ! has "$OUT" '^OK ' && has "$OUT" '^WARN Apache'; t $(( $? == 0 )) "Schreibfehler ($kaputt): alter Stand, keine OK-Meldung"
done
( lnk_apache_migrate ) >/dev/null 2>&1; is "$(stat -c %a "$LNK_APACHE_CONF")" "604" "Rechte der Datei bleiben"
[ -z "$(ls "$LNK_APACHE_CONF".* 2>/dev/null)" ]; t $(( $? == 0 )) "keine Zwischendateien bleiben liegen"

# ---- Team-Namen: NAME.<Kurz-Domain>
LNK_LE_LIVE=$T/le2; DID=did:plc:aaaaaaaaaaaaaaaaaaaaaaaa; DID2=did:plc:bbbbbbbbbbbbbbbbbbbbbbbb
NN=$LNK_NGINX_DIR/sites-available/ghostnode-links-namen.conf; L=$CONF_DIR/links.namen; SKY_KONTEN=$T/sky.konten
openssl() { local a p=''; for a in "$@"; do [[ "$a" == */fullchain.pem ]] && p=${a%/fullchain.pem}; done; p=${p##*/}; [ "$p" = kurz.test ] && echo "DNS:kurz.test, DNS:www.kurz.test" || echo "DNS:$p"; }
nm() { : > "$OUT"; ( ARGS=(name "$@"); cmd_links ) >/dev/null 2>&1; }
nm setzen alice --ziel=https://example.net/a; t $(( $? != 0 )) "Namen ohne eingerichtete Kurz-Domain abgelehnt"; [ ! -e "$L" ]; t $(( $? == 0 )) "… nichts geschrieben"
DNS=1; CERT_OK=1; ( ARGS=(einrichten --domain=kurz.test); cmd_links ) >/dev/null 2>&1; t $(( $? == 0 )) "wieder eingerichtet"
[ ! -e "$NN" ]; t $(( $? == 0 )) "ohne Namen keine eigene nginx-Datei"
for bad in www mail ns ns1 autodiscover _x -a a- 'a b' 'a.b' 'a;b' 'a"b' 'a$b' 'abcdefghijklmnopqrstuvwxyz0123456' ''; do
    nm setzen "$bad" --ziel=https://example.net/; t $(( $? != 0 )) "Name abgelehnt: $(printf '%q' "$bad")"
done
for bad in http://example.net https://user:pw@example.net/ https://user@example.net 'https://example.net/a b' $'https://example.net/a\nreturn 200;' $'https://example.net/\ta' 'https://example.net/";return 200 x;#' 'https://example.net/$request_uri' 'https://example.net/${x}' 'https://example.net/a;b' 'https://example.net/a{b' 'https://example.net/a}' 'https://example.net/a\b' 'https://example.net/<x>' 'https://example.net/ü' 'https://localhost/' 'https://' 'javascript:alert(1)' 'https://alice.kurz.test/x'; do
    nm setzen alice "--ziel=$bad"; t $(( $? != 0 )) "Ziel abgelehnt: $(printf '%q' "$bad")"
done
for bad in did:plc:abc 'did:plc:aaaaaaaaaaaaaaaaaaaaaaa1' "did:plc:aaaaaaaaaaaaaaaaaaaaaaaa\";" 'did:web:x";return 200 "' 'did:web:example.net/x' 'did:key:z6Mk' ''; do
    nm setzen alice --ziel=https://example.net/ "--did=$bad"; t $(( $? != 0 )) "DID abgelehnt: $(printf '%q' "$bad")"
done
nm setzen alice; t $(( $? != 0 )) "ohne --ziel abgelehnt"
[ ! -e "$L" ] && [ ! -e "$NN" ]; t $(( $? == 0 )) "… bei allen Ablehnungen nichts geschrieben"
: > "$LOG"; nm setzen Alice "--ziel=https://example.net/@alice?a=1&b=%20#x" "--did=$DID"; is "$?" "0" "Name setzen"
is "$(cat "$L")" "alice https://example.net/@alice?a=1&b=%20#x $DID" "Liste"; is "$(stat -c %a "$L")" "640" "Liste 0640"
has "$LOG" '^certbot certonly --webroot .*--cert-name alice\.kurz\.test -d alice\.kurz\.test$'; t $(( $? == 0 )) "eigenes Zertifikat je Name"
has "$NN" 'server_name alice\.kurz\.test;' && grep -qF 'return 302 "https://example.net/@alice?a=1&b=%20#x";' "$NN" && grep -qF "return 200 \"$DID\";" "$NN" && has "$NN" 'default_type text/plain'; t $(( $? == 0 )) "Weiterleitung 302 und Handle-Nachweis"
[ "$(grep -c 'access_log off;' "$NN")" = 2 ] && [ "$(grep -c 'return 405' "$NN")" = 2 ] && has "$NN" 'return 301 https://alice\.kurz\.test\$request_uri;' && ! has "$NN" 'fastcgi|proxy_pass|Set-Cookie'; t $(( $? == 0 )) "kein Protokoll, nur GET/HEAD, http nur weiter auf https"
cp "$NN" "$T/nn.good"; : > "$LOG"; nm setzen alice "--ziel=https://example.net/@alice?a=1&b=%20#x"; cmp -s "$NN" "$T/nn.good" && ! has "$LOG" 'certbot certonly'; t $(( $? == 0 )) "erneut ohne --did: DID bleibt, nichts neu"
nm liste; t $(( $? == 0 )) "liste läuft"
NGINX_OK=0; nm setzen bob --ziel=https://example.net/b; rc=$?; NGINX_OK=1; [ $rc != 0 ] && cmp -s "$NN" "$T/nn.good" && [ "$(wc -l < "$L" | tr -d ' ')" = 1 ] && ! grep -q '^bob ' "$L" && has "$OUT" 'zurückgenommen'; t $(( $? == 0 )) "nginx-Fehler: Rückbau, Liste wie vorher"
DNS=0; : > "$LOG"; nm setzen bob --ziel=https://example.net/b; t $(( $? == 0 )) "ohne DNS: gespeichert"
! has "$LOG" 'certbot certonly' && has "$OUT" 'WARN .*bob\.kurz\.test zeigt.*eigener A-Eintrag „bob“.*_atproto\.bob' && awk '/server_name bob/{b=1} b && /return 503/{ok=1} END{exit !ok}' "$NN" && [ "$(grep -c 'server_name bob' "$NN")" = 1 ]; t $(( $? == 0 )) "… nur Meldung, kein Zertifikat, nur 503"
DNS=1; : > "$LOG"; ( ARGS=(); lnk_auto ) >/dev/null 2>&1; has "$LOG" '[-]-cert-name bob\.kurz\.test' && [ "$(grep -c 'server_name bob' "$NN")" = 2 ]; t $(( $? == 0 )) "update holt das Zertifikat nach"
# fremder Block bleibt
mkdir -p "$LNK_NGINX_DIR/sites-enabled"; printf 'server { listen 80; server_name carl.kurz.test; }\n' > "$LNK_NGINX_DIR/sites-enabled/fremd.conf"; cp "$LNK_NGINX_DIR/sites-enabled/fremd.conf" "$T/fremd"
nm setzen carl --ziel=https://example.net/c; t $(( $? != 0 )) "belegter Name abgelehnt"; has "$OUT" 'fremd\.conf' && ! grep -q '^carl ' "$L" && cmp -s "$LNK_NGINX_DIR/sites-enabled/fremd.conf" "$T/fremd"; t $(( $? == 0 )) "… fremder Block unverändert"
echo "carl https://example.net/c -" >> "$L"; ( lnk_update ) >/dev/null 2>&1; ! has "$NN" 'carl\.kurz' && cmp -s "$LNK_NGINX_DIR/sites-enabled/fremd.conf" "$T/fremd"; t $(( $? == 0 )) "update: belegter Name ausgelassen"
rm "$LNK_NGINX_DIR/sites-enabled/fremd.conf"; sed -i '/^carl /d' "$L"
( DOMAIN=dora.kurz.test; ARGS=(name setzen dora --ziel=https://example.net/); cmd_links ) >/dev/null 2>&1; t $(( $? != 0 )) "Adresse der Webseite abgelehnt"
# von Hand verdorbene Zeilen werden nie in nginx geschrieben
printf 'evil https://example.net/";return 200 -\nevil2 https://example.net/ %s zuviel\nwww https://example.net/ -\n' "$DID" >> "$L"; ( lnk_update ) >/dev/null 2>&1; ! has "$NN" 'evil|server_name www'; t $(( $? == 0 )) "verdorbene Zeilen ignoriert"
sed -i '/^evil\|^www /d' "$L"
# check: nur DIDs, die auf dem eigenen Dienst liegen
chk() { : > "$OUT"; ( lnk_check ) >/dev/null 2>&1; }
rm -f "$SKY_KONTEN"; chk; ! has "$OUT" '^(WARN|FAIL) GhostLinks: alice'; t $(( $? == 0 )) "check ohne GhostSky: still"
echo "x $DID2 ok" > "$SKY_KONTEN"; chk; ! has "$OUT" 'alice\.kurz'; t $(( $? == 0 )) "check: fremde DID → still"
echo "alice.kurz.test $DID ok" > "$SKY_KONTEN"; chk; ! has "$OUT" 'alice\.kurz'; t $(( $? == 0 )) "check: DID und Handle passen → still"
echo "alice $DID ok" > "$SKY_KONTEN"; chk; has "$OUT" 'WARN .*alice\.kurz\.test nennt die DID des Kontos'; t $(( $? == 0 )) "check: Konto trägt den Handle (noch) nicht"
echo "alice.kurz.test $DID2 ok" > "$SKY_KONTEN"; chk; has "$OUT" 'FAIL .*alice\.kurz\.test liefert eine andere DID'; t $(( $? == 0 )) "check: falsche DID"
rm -f "$SKY_KONTEN"
nm setzen alice --ziel=https://example.net/neu --did=aus; ! has "$NN" 'atproto-did' && grep -qxF 'alice https://example.net/neu -' "$L"; t $(( $? == 0 )) "--did=aus"
nm setzen alice --ziel=https://example.net/neu "--did=$DID"
nm entfernen nobody; t $(( $? != 0 )) "unbekannten Namen entfernen"
: > "$LOG"; nm entfernen alice; is "$?" "0" "Name entfernen"
! has "$NN" 'alice' && ! grep -q '^alice ' "$L" && has "$NN" 'server_name bob' && has "$LOG" 'certbot delete .*--cert-name alice\.kurz\.test'; t $(( $? == 0 )) "… Block, Zeile, Zertifikat weg; der andere bleibt"
# überzählige Wörter: nie still übergehen
cp "$NN" "$T/nn.vor"; cp "$NG" "$T/ng.vor"; cp "$L" "$T/l.vor"
gleich() { cmp -s "$NN" "$T/nn.vor" && cmp -s "$NG" "$T/ng.vor" && cmp -s "$L" "$T/l.vor" && ! has "$LOG" 'certbot (delete|certonly)' && has "$LNK_ENV" "LINKS_AUS='0'"; }
for w in 'entfernen bob' 'remove bob --ja' 'aus bob' 'entfernen bob --ja' 'status x' 'update x' 'einrichten x' 'name liste x' 'name entfernen bob x' 'name setzen bob x --ziel=https://example.net/'; do
    : > "$OUT"; : > "$LOG"; ( ARGS=($w); cmd_links ) >/dev/null 2>&1 </dev/null; rc=$?; [ $rc != 0 ] && gleich; t $(( $? == 0 )) "überzählige Angabe abgelehnt, nichts geändert: $w"
done
: > "$OUT"; ( ARGS=(entfernen bob); cmd_links ) >/dev/null 2>&1; has "$OUT" 'Meintest du: ghostnode links name entfernen bob'; t $(( $? == 0 )) "… mit Hinweis auf den richtigen Befehl"
: > "$OUT"; : > "$LOG"; ( ARGS=(entfernen); cmd_links ) >/dev/null 2>&1 </dev/null; rc=$?; [ $rc != 0 ] && gleich && has "$OUT" '[-][-]ja'; t $(( $? == 0 )) "entfernen ohne Terminal und ohne --ja: Abbruch"
: > "$LOG"; ( ARGS=(entfernen --ja); cmd_links ) >/dev/null 2>&1; [ ! -e "$NN" ] && [ ! -e "$NG" ] && has "$LOG" 'certbot delete .*--cert-name bob\.kurz\.test' && grep -q '^bob ' "$L"; t $(( $? == 0 )) "links entfernen: Namen-Blöcke und Zertifikate weg, Liste bleibt"
( ARGS=(einrichten --domain=kurz.test); cmd_links ) >/dev/null 2>&1; has "$NN" 'server_name bob\.kurz\.test;'; t $(( $? == 0 )) "einrichten bringt die Namen wieder"
nm entfernen bob; [ ! -e "$NN" ] && [ ! -L "$LNK_NGINX_DIR/sites-enabled/ghostnode-links-namen.conf" ]; t $(( $? == 0 )) "letzter Name weg: eigene Datei weg"
# Namensregeln
for n in ns ns1 ns2-x autoconfig mta-sts www mail; do ( lnk_name_ok "$n" ); t $(( $? != 0 )) "gesperrt: $n"; done
for n in nsfw ns-team nina; do ( lnk_name_ok "$n" ); t $(( $? == 0 )) "erlaubt: $n"; done
# zu lang für nginx
is "$(lnk_name_max)" "46" "Vorgabe: höchstens 46 Zeichen"
printf 'http {\n\t# server_names_hash_bucket_size 128;\n\tserver_names_hash_bucket_size 32;\n}\n' > "$LNK_NGINX_DIR/nginx.conf"
nm setzen abcdefghij --ziel=https://example.net/; rc=$?; [ $rc != 0 ] && has "$OUT" 'zu lang .*höchstens 14' && ! grep -q '^abcdefghij ' "$L"; t $(( $? == 0 )) "zu langer Name: klare Meldung, nichts geändert"
printf 'http { server_names_hash_bucket_size 128; }\n' > "$LNK_NGINX_DIR/nginx.conf"; printf '    server_names_hash_bucket_size 128;\n' > "$LNK_NGINX_DIR/nginx.conf"
is "$(lnk_name_max)" "110" "größere Einstellung zählt"; rm "$LNK_NGINX_DIR/nginx.conf"
# Handle in Benutzung: Nachweis weder entfernen noch ändern
nm setzen alice --ziel=https://example.net/a "--did=$DID"
printf 'alice.kurz.test %s ok\nalice %s alt\n' "$DID" "$DID" > "$SKY_KONTEN"; cp "$L" "$T/l.vor"; cp "$NN" "$T/nn.vor"
for w in "entfernen alice" "setzen alice --ziel=https://example.net/a --did=aus" "setzen alice --ziel=https://example.net/a --did=$DID2"; do
    : > "$OUT"; ( ARGS=(name $w); cmd_links ) >/dev/null 2>&1; rc=$?
    [ $rc != 0 ] && cmp -s "$L" "$T/l.vor" && cmp -s "$NN" "$T/nn.vor" && has "$OUT" 'ghostnode sky konto name alice\.kurz\.test alice'; t $(( $? == 0 )) "Handle benutzt: abgelehnt mit Rückweg ($w)"
done
sed -i 's/ ok$/ gesperrt/' "$SKY_KONTEN"; nm entfernen alice; t $(( $? != 0 )) "auch bei gesperrtem Konto"
nm setzen alice --ziel=https://example.net/neu; t $(( $? == 0 )) "Ziel ändern bleibt möglich"
printf 'alice %s ok\n' "$DID" > "$SKY_KONTEN"; nm entfernen alice; t $(( $? == 0 )) "nach dem Zurückstellen entfernbar"; rm -f "$SKY_KONTEN"
# letzte Zeile ohne Zeilenende
printf 'eins https://example.net/1 -\nzwei https://example.net/2 -' > "$L"; is "$(lnk_namen_liste | wc -l | tr -d ' ')" "2" "letzte Zeile ohne Zeilenende zählt"
( lnk_update ) >/dev/null 2>&1; has "$NN" 'server_name zwei\.kurz\.test;'; t $(( $? == 0 )) "… und wird bedient"
# nginx übernimmt still nicht
: > "$OUT"; ( svc() { [ "$1 $2" != "reload nginx" ] || NGINX_RELOAD_OK=0; }; ARGS=(name setzen drei --ziel=https://example.net/3); cmd_links ) >/dev/null 2>&1; rc=$?
[ $rc != 0 ] && ! grep -q '^drei ' "$L" && has "$OUT" 'nicht übernommen'; t $(( $? == 0 )) "Neuladen still gescheitert: Fehler, Liste zurück"
( lnk_update ) >/dev/null 2>&1
# Rückbau auch bei „update“ (nur die Namen-Datei ist kaputt)
cp "$NN" "$T/nn.vor"; printf '\nvier https://example.net/4 -\n' >> "$L"; : > "$OUT"
( nginx() { ! grep -q 'server_name vier' "$NN"; }; lnk_update ) >/dev/null 2>&1; cmp -s "$NN" "$T/nn.vor" && has "$OUT" 'Namen fehlerhaft – zurückgenommen'; t $(( $? == 0 )) "update: kaputte Namen-Konfiguration wird zurückgenommen"
sed -i '/^vier /d;/^$/d' "$L"
# Adresse der Webseite wird nie von einem Namen übernommen
( DOMAIN=zwei.kurz.test; lnk_update ) >/dev/null 2>&1; ! has "$NN" 'server_name zwei\.kurz' && has "$NN" 'server_name eins\.kurz'; t $(( $? == 0 )) "update: Name = Adresse der Webseite ausgelassen"
( DOMAIN=zwei.kurz.test; lnk_namen_frei zwei.kurz.test ); t $(( $? != 0 )) "… auch ohne nginx-Block der Webseite"
# Zertifikate: nur selbst geholte löschen
mkdir -p "$LNK_LE_LIVE/fremdz.kurz.test"; echo x > "$LNK_LE_LIVE/fremdz.kurz.test/fullchain.pem"; echo x > "$LNK_LE_LIVE/fremdz.kurz.test/privkey.pem"
nm setzen fremdz --ziel=https://example.net/f; : > "$LOG"; nm entfernen fremdz; rc=$?; [ $rc = 0 ] && ! has "$LOG" 'certbot delete' && [ -e "$LNK_LE_LIVE/fremdz.kurz.test/fullchain.pem" ] && has "$OUT" 'nicht von GhostLinks'; t $(( $? == 0 )) "fremdes Zertifikat bleibt beim Entfernen"
: > "$LOG"; nm entfernen eins; has "$LOG" 'certbot delete .*[-]-cert-name eins\.kurz\.test' && ! grep -qx 'eins\.kurz\.test' "$CONF_DIR/links.certs"; t $(( $? == 0 )) "eigenes Zertifikat gelöscht und ausgetragen"
nm entfernen zwei
CMD=links; eval "$(root_func gn_lock_readonly)"; ARGS=(name liste); gn_lock_readonly; a=$?; ARGS=(name setzen x); gn_lock_readonly; b=$?; [ "$a" = 0 ] && [ "$b" != 0 ]; t $(( $? == 0 )) "name liste liest nur, name setzen nimmt die Sperre"
: > "$OUT"; ( ARGS=(name setzen labels --ziel=https://example.net/); cmd_links ) >/dev/null 2>&1; t $(( $? != 0 )) "Name „labels“ ist für GhostLabels reserviert"
grep -q 'für GhostLabels reserviert' "$OUT"; t $(( $? == 0 )) "… mit Hinweis"
LNK_LE_LIVE=$T/le; ARGS=()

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
                const out = 'Content-Type: text/plain\r\nSet-Cookie: x=1\r\n\r\n' + [p.SCRIPT_FILENAME, p.GN_LINKS_SHORT, p.GN_LINKS_VIEW, p.GN_LINKS_CODE, p.GN_LINKS_PLUS, p.QUERY_STRING, 'cookie=' + (p.HTTP_COOKIE || '')].join('|');
                c.end(Buffer.concat([rec(6, Buffer.from(out)), rec(3, Buffer.alloc(8))]));
            }
        }
    });
}).listen(process.argv[2]);
EOS
    node "$T/fcgi.js" "$T/fpm.sock" & FC_PID=$!
    port() { node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})'; }
    P=$(port); HP=$(port)
    mkdir -p "$LNK_LE_LIVE/kurz.test" "$T/ngx/tmp" "$T/ngx/logs"
    command openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=kurz.test -addext 'subjectAltName=DNS:kurz.test,DNS:www.kurz.test' \
        -keyout "$LNK_LE_LIVE/kurz.test/privkey.pem" -out "$LNK_LE_LIVE/kurz.test/fullchain.pem" >/dev/null 2>&1
    cp /etc/nginx/fastcgi_params "$T/ngx/"
    command openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=alice.kurz.test -addext 'subjectAltName=DNS:alice.kurz.test,DNS:ohne.kurz.test' \
        -keyout "$T/n.key" -out "$T/n.pem" >/dev/null 2>&1
    mkdir -p "$T/le3/alice.kurz.test" "$T/le3/ohne.kurz.test"
    for h in alice ohne; do cp "$T/n.pem" "$T/le3/$h.kurz.test/fullchain.pem"; cp "$T/n.key" "$T/le3/$h.kurz.test/privkey.pem"; done
    ( LNK_LE_LIVE=$T/le3; lnk_name_block alice.kurz.test 'https://example.net/@alice?a=1&b=%20#x' did:plc:aaaaaaaaaaaaaaaaaaaaaaaa; lnk_name_block ohne.kurz.test https://example.net/o - ) >> "$T/ng.live"
    sed -e "s/listen 80;/listen 127.0.0.1:$HP;/" -e "s/listen 443 ssl;/listen 127.0.0.1:$P ssl;/" -e '/listen \[::\]/d' -e "s#/var/log/nginx/#$T/ngx/logs/#" "$T/ng.live" > "$T/ngx/site.conf"
    { echo "daemon off; pid $T/ngx/pid; error_log $T/ngx/logs/main.log crit;"; [ "$(id -u)" = 0 ] && echo "user root;"
      echo "events {}"; echo "http { include /etc/nginx/mime.types; client_body_temp_path $T/ngx/tmp; fastcgi_temp_path $T/ngx/tmp; proxy_temp_path $T/ngx/tmp; uwsgi_temp_path $T/ngx/tmp; scgi_temp_path $T/ngx/tmp;"
      echo "server { listen 127.0.0.1:$P ssl default_server; ssl_reject_handshake on; }"; echo "include $T/ngx/site.conf; }"; } > "$T/ngx/nginx.conf"
    "$NGBIN" -p "$T/ngx/" -c "$T/ngx/nginx.conf" > "$T/ngx/start.log" 2>&1 & NG_PID=$!
    for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$P") 2>/dev/null && break; command sleep 0.1; done
    g() { command curl --noproxy '*' -s --path-as-is --cacert "$LNK_LE_LIVE/kurz.test/fullchain.pem" --resolve "kurz.test:$P:127.0.0.1" --resolve "www.kurz.test:$P:127.0.0.1" -D "$T/h" -o "$T/b" -w '%{http_code}' "$@"; }
    u="https://kurz.test:$P"
    is "$(g "$u/")" "200" "nginx: Startseite $(head -c 300 "$T/ngx/start.log")"
    is "$(cat "$T/b")" "$WEB_DIR/l.php|1|||||cookie=" "nginx: Startseite → l.php"
    ! grep -qi '^Set-Cookie' "$T/h" && has "$T/h" '^Strict-Transport-Security: max-age=31536000.?$'; t $(( $? == 0 )) "nginx: nie ein Cookie, HSTS"
    g -H 'Cookie: a=b' "$u/AbC-12_x?q=plakat1" >/dev/null; is "$(cat "$T/b")" "$WEB_DIR/l.php|1||AbC-12_x||q=plakat1|cookie=" "nginx: Kürzel + Kennung, Cookie wird nicht weitergereicht"
    g "$u/abc+" >/dev/null; is "$(cat "$T/b")" "$WEB_DIR/l.php|1||abc|+||cookie=" "nginx: Vorschau"
    g "$u/_melden" >/dev/null; is "$(cat "$T/b")" "$WEB_DIR/l.php|1|melden||||cookie=" "nginx: Melden"
    is "$(g "$u/gl.css")" "200" "nginx: Stil"; is "$(cat "$T/b")" "body{}" "nginx: Stildatei"
    is "$(g "$u/robots.txt")" "200" "nginx: robots.txt"
    bad=''
    for p in /inc/modules/ghostlinks.php /assets/css/ghostlinks-short.css /data/x /.git/config /ab /a.b /abc/def /inc/abc.php /abc.php/x /l.php /favicon.ico /_x; do
        c=$(g "$u$p"); case "$c" in 404|400) ;; *) bad="$bad $p=$c" ;; esac
        grep -q 'geheim\|<?php' "$T/b" && bad="$bad $p=Inhalt"
    done
    is "$bad" "" "nginx: alles andere 404"
    bad=''
    for p in admin index links datenschutz abc; do g "$u/$p.php" >/dev/null; [ "$(cat "$T/b")" = "$WEB_DIR/l.php|1|seite|$p|||cookie=" ] || bad="$bad $p"; done
    is "$bad" "" "nginx: /name.php landet immer bei l.php (Ansicht „seite“), nie bei der Datei selbst"
    is "$(g -X DELETE "$u/abc")" "403" "nginx: nur GET/POST"
    command curl --noproxy '*' -sk --resolve "www.kurz.test:$P:127.0.0.1" -D "$T/h" -o /dev/null "https://www.kurz.test:$P/abc"; has "$T/h" '^Location: https://kurz\.test/abc.?$'; t $(( $? == 0 )) "nginx: www → ohne www"
    command curl --noproxy '*' -sk --resolve "x.kurz.test:$P:127.0.0.1" -o /dev/null "https://x.kurz.test:$P/abc" 2>/dev/null; t $(( $? != 0 )) "nginx: Unterdomain ohne TLS"
    command curl --noproxy '*' -s -o /dev/null -H 'Host: x.kurz.test' "http://127.0.0.1:$HP/abc" 2>/dev/null; is "$?" "52" "nginx: Unterdomain auf 80 → 444 (leere Antwort)"
    command curl --noproxy '*' -s --path-as-is -D "$T/h" -o /dev/null -H 'Host: kurz.test' "http://127.0.0.1:$HP/abc%0d%0aSet-Cookie:%20boese=1"
    has "$T/h" '^HTTP/1\.1 301' && ! grep -qi '^Set-Cookie' "$T/h" && [ "$(grep -ci '^Location' "$T/h")" = 1 ]; t $(( $? == 0 )) "nginx Port 80: keine eingeschleusten Kopfzeilen"
    g "$u/geheimes-kuerzel" >/dev/null; ! grep -rq 'geheimes-kuerzel' "$T/ngx/logs"; t $(( $? == 0 )) "nginx: Kürzel steht in keinem Protokoll"
    command curl --noproxy '*' -sk --resolve "kurz.test:$P:127.0.0.1" -o /dev/null -w '%{http_code}\n' -Z --parallel-max 20 "$u/abc?q=[1-200]" 2>/dev/null | sort | uniq -c > "$T/flut"
    has "$T/flut" ' 429$' && has "$T/flut" ' 200$'; t $(( $? == 0 )) "nginx: viele Aufrufe auf einmal gebremst ($(tr '\n' ' ' < "$T/flut"))"
    n() { command curl --noproxy '*' -s --cacert "$T/n.pem" --resolve "$1:$P:127.0.0.1" -D "$T/h" -o "$T/b" -w '%{http_code}' -X "${3:-GET}" "https://$1:$P$2"; }
    is "$(n alice.kurz.test /)" "302" "nginx: Name leitet weiter"
    has "$T/h" '^Location: https://example\.net/@alice\?a=1&b=%20#x.?$' && ! grep -qi '^Set-Cookie' "$T/h" && has "$T/h" '^Strict-Transport-Security'; t $(( $? == 0 )) "nginx: Ziel unverändert, kein Cookie"
    is "$(n alice.kurz.test /.well-known/atproto-did)" "200" "nginx: atproto-did"; is "$(cat "$T/b")" "did:plc:aaaaaaaaaaaaaaaaaaaaaaaa" "nginx: nur die DID"
    has "$T/h" '^Content-Type: text/plain.?$'; t $(( $? == 0 )) "nginx: text/plain"
    is "$(n alice.kurz.test /x)" "404" "nginx: sonst 404"; is "$(n alice.kurz.test / POST)" "405" "nginx: kein POST"
    is "$(n ohne.kurz.test /.well-known/atproto-did)" "404" "nginx: ohne DID kein Nachweis"
    command curl --noproxy '*' -s -D "$T/h" -o /dev/null -H 'Host: alice.kurz.test' "http://127.0.0.1:$HP/y?z=1"; has "$T/h" '^Location: https://alice\.kurz\.test/y\?z=1.?$'; t $(( $? == 0 )) "nginx: http → https"
    kill "$NG_PID" "$FC_PID" 2>/dev/null; wait "$NG_PID" "$FC_PID" 2>/dev/null; NG_PID=''; FC_PID=''
else
    echo "übersprungen: echter nginx-Lauf (nginx oder node fehlt)"
fi
echo; echo "links (Root-Server): $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
