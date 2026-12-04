#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2218   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die GhostNode-Anmeldung als Standard (Panel + Mastodon), „ghostnode … sso an|aus“, Superuser → Admin (Block „gn-sso“,
# mstdn_admin_sync, mstdn_sso_link) und die Agent-Aufträge pel_local_login / mstdn_local_login – nur mit Mocks: kein Panel, kein Docker,
# keine Dienste, alle Pfade in einem Wegwerf-Ordner. Ist nginx installiert, werden die erzeugten Blöcke zusätzlich mit „nginx -t“ geprüft
# (eigene Test-Konfiguration, kein laufender nginx). Aufruf: bash tools/tests/sso_root_test.sh (läuft auch in server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
REAL_NGINX=$(command -v nginx || true)

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Blöcke
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "SVC $*" >> "$OUT"; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
DOMAIN=example.org; APP_USER=ghostnode; HAS_SYSTEMD=0; YES=0; NO_TLS=1; c_b=; c_0=; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/sso-admin.php"
eval "$(sed -n '/^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-sso/,/^# <<< gn-sso/p' "$SCRIPT")"
declare -F sso_cmd pel_admin_sync pel_sso_cmd sso_subs >/dev/null; t $(( $? == 0 )) "gn-sso-Block gefunden"
# Panel: Konfiguration + nginx-Teil (Pfade in den Wegwerf-Ordner umgebogen)
PEL_CONF=$CONF_DIR/pelican.conf; PEL_SECRETS=$CONF_DIR/pelican.env; PEL_STATE=$T/state/pelican.json; PEL_DIR=$T/pelican; mkdir -p "$PEL_DIR/public" "$T/state"
eval "$(sed -n '/^PEL_CONF_VARS=/p; /^PEL_SECRET_VARS=/p; /^pel_installed() {/p; /^pel_load() {/,/^}/p; /^pel_save() {/,/^}/p; /^pel_state() {/,/^}/p' "$SCRIPT" | sed "s#/var/lib/ghostnode#$T/state#g")"
eval "$(sed -n '/^pel_sso_auto_on() {/,/^pel_nginx() {/p' "$SCRIPT" | sed '$d')"
eval "$(sed -n '/^pel_nginx() {/,/^}/p' "$SCRIPT" | sed "s#/etc/nginx#$T/nginx#g; s#/etc/letsencrypt#$T/le#g; s#/var/www/letsencrypt#$T/acme#g; s#/proc/net/if_inet6#$T/noipv6#g")"
mkdir -p "$T/nginx/sites-available" "$T/nginx/sites-enabled" "$T/le/live/panel.example.org"; echo x > "$T/le/live/panel.example.org/fullchain.pem"; echo x > "$T/le/live/panel.example.org/privkey.pem"
NGX_FAIL=0; nginx() { if [ "${1:-}" = -V ]; then echo "nginx version: x configure arguments: --with-http_sub_module"; return 0; fi; [ "$NGX_FAIL" = 0 ]; }
install() { command install "$@" 2>/dev/null || true; }   # install -o/-g ohne root
chown() { :; }
PF=$T/nginx/sites-available/ghostnode-pelican.conf

# ---- Panel: Weiterleitung nur mit SSO + Automatik
PEL_HOST=panel.example.org; PEL_SSO=0; PEL_SSO_AUTO=1; PEL_PHPV=8.4; PEL_DB=sqlite; pel_save
pel_nginx; ! grep -q 'gn_pel_sso\|oauth/redirect' "$PF"; t $(( $? == 0 )) "Panel ohne eingerichtetes SSO: keine Weiterleitung im nginx-Block"
PEL_SSO=1; PEL_SSO_AUTO=0; pel_nginx; ! grep -q 'gn_pel_sso\|return 302 /auth/oauth' "$PF"; t $(( $? == 0 )) "Panel mit SSO, eigene Anmeldung eingeblendet (sso aus): keine Weiterleitung"
PEL_SSO_AUTO=1; pel_save; pel_nginx; cp "$PF" "$T/pel-on.conf"
grep -q 'return 302 /auth/oauth/redirect/ghostnode;' "$PF" && grep -q 'location ~ ^/(admin/|server/)?login\$ {' "$PF"; t $(( $? == 0 )) "Panel sso an: GET /login, /admin/login, /server/login → /auth/oauth/redirect/ghostnode"
grep -q '"GET::::" 1;' "$PF" && grep -q 'map "\$request_method:\$arg_lokal:\$cookie_gn_pel_lo:\$cookie_gn_pel_try:\$http_x_livewire_navigate" \$gn_pel_sso' "$PF"
t $(( $? == 0 )) "Panel: Weiterleitung nur bei GET ohne ?lokal=1, ohne Abmelde-/Versuchs-Marke, ohne Livewire-Seitenwechsel"
grep -q 'gn_pel_try=1; Max-Age=60' "$PF"; t $(( $? == 0 )) "Panel: keine Schleife – Versuchs-Marke 60 s (Fehler → Login-Seite statt neuer Weiterleitung)"
awk '/location ~ \^\/\(admin\/\|server\/\)\?logout\$/,/^    }/' "$PF" | grep -q 'gn_pel_lo=1; Path=/; Secure; HttpOnly; SameSite=Lax'; t $(( $? == 0 )) "Panel: Abmelden setzt die Abmelde-Marke (kein sofortiges Neu-Anmelden)"
awk '/location = \/auth\/oauth\/redirect\/ghostnode/,/^    }/' "$PF" | grep -q 'gn_pel_lo=; Max-Age=0'; t $(( $? == 0 )) "Panel: Klick auf „GhostNode“ löscht die Abmelde-Marke"
for blk in 'location = /auth/oauth/redirect/ghostnode' 'location ~ ^/(admin/|server/)?logout$'; do
    awk -v b="$blk" 'index($0, b) {f=1} f {print} f && /^    }/ {exit}' "$PF" > "$T/blk"
    grep -q 'Strict-Transport-Security' "$T/blk" && grep -q 'fastcgi_param SCRIPT_FILENAME \$document_root/index.php;' "$T/blk" && grep -q 'fastcgi_pass unix:/run/php/pelican.sock;' "$T/blk"
    t $(( $? == 0 )) "Panel: „$blk“ geht direkt an index.php und behält die Sicherheits-Header"
done
grep -q '"GET:/admin" 1;' "$PF" && grep -q 'return 302 /admin;' "$PF" && grep -q 'map \$uri \$gn_pel_next { default ""; ~^/admin/ /admin; }' "$PF"; t $(( $? == 0 )) "Panel: /admin/login → nach der Anmeldung zurück nach /admin (nur fester Pfad, kein offener Redirect)"
grep -q 'login?lokal=1' "$PF"; t $(( $? == 0 )) "Panel: Notzugang ?lokal=1 dokumentiert"
pel_nginx; cmp -s "$PF" "$T/pel-on.conf"; t $(( $? == 0 )) "Panel: nginx-Block idempotent (zweiter Lauf gleich)"
: > "$OUT"; ( pel_sso_cmd an ); cmp -s "$PF" "$T/pel-on.conf" && grep -q "PEL_SSO_AUTO='1'" "$PEL_CONF"; t $(( $? == 0 )) "ghostnode pelican sso an: idempotent, Zustand in pelican.conf"
( pel_sso_cmd aus ); ! grep -q 'gn_pel_sso' "$PF" && grep -q "PEL_SSO_AUTO='0'" "$PEL_CONF" && grep -q '"sso_auto":false' "$PEL_STATE"; t $(( $? == 0 )) "ghostnode pelican sso aus: normale Login-Seite, Status sso_auto=false"
( pel_sso_cmd an ); cmp -s "$PF" "$T/pel-on.conf" && grep -q '"sso_auto":true' "$PEL_STATE"; t $(( $? == 0 )) "ghostnode pelican sso an: Weiterleitung wieder da"
PEL_SSO=0; pel_save; : > "$OUT"; ( pel_sso_cmd an ); grep -q 'DIE .*nicht eingerichtet' "$OUT"; t $(( $? == 0 )) "sso an ohne eingerichtetes SSO: abgelehnt"
PEL_SSO=1; pel_save
( pel_sso_cmd quatsch ); grep -q 'DIE Aufruf: ghostnode pelican sso' "$OUT"; t $(( $? == 0 )) "sso mit unbekanntem Wert: Aufruf-Hilfe"
NGX_FAIL=1; cp "$T/pel-on.conf" "$PF"; PEL_SSO_AUTO=0; ( pel_nginx ); cmp -s "$PF" "$T/pel-on.conf"; t $(( $? == 0 )) "nginx -t schlägt fehl → alter Block bleibt"; NGX_FAIL=0; PEL_SSO_AUTO=1
grep -q 'PEL_SSO_AUTO=${PEL_SSO_AUTO:-1}' "$SCRIPT"; t $(( $? == 0 )) "Standard nach dem Einrichten: eigene Anmeldung ausgeblendet (PEL_SSO_AUTO=1)"
sed -n '/^pel_install() {/,/^}/p' "$SCRIPT" | grep -A1 '^    pel_sso$' | grep -q '^    pel_nginx'; t $(( $? == 0 )) "pel_install: nach pel_sso nginx neu (Weiterleitung erst mit eingerichtetem SSO)"

# ---- Mastodon: Skript auf der Anmeldeseite nur mit SSO + Automatik
eval "$(sed -n '/^MSTDN_VERSION=/p; /^MSTDN_IMAGE=/p; /^MSTDN_STREAMING_IMAGE=/p; /^MSTDN_PG_IMAGE=/p; /^MSTDN_KV_IMAGE=/p; /^rand() {/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mastodon/,/^# <<< gn-mastodon/p' "$SCRIPT")"
MSTDN_CONF=$CONF_DIR/mastodon.conf; MSTDN_ENV=$CONF_DIR/mastodon.env; MSTDN_STATE=$T/state/mastodon.json; MSTDN_LOG=$T/mastodon.log
MSTDN_NGINX_DIR=$T/mnginx; mkdir -p "$MSTDN_NGINX_DIR/sites-available" "$MSTDN_NGINX_DIR/sites-enabled"
MF=$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf
DC_LOG=$T/dc.log; : > "$DC_LOG"
mstdn_dc() { echo "DC $*" >> "$DC_LOG"; return 0; }
eval "$(sed -n '/^mstdn_nginx() {/,/^}/p' "$SCRIPT" | sed "s#/etc/letsencrypt#$T/le#g; s#/var/www/letsencrypt#$T/acme#g")"
mkdir -p "$T/le/live/social.example.org"; echo x > "$T/le/live/social.example.org/fullchain.pem"; echo x > "$T/le/live/social.example.org/privkey.pem"
mstdn_load; MSTDN_HOST=social.example.org; MSTDN_SSO=0; mstdn_save
N=$(mstdn_nginx_conf 1); ! grep -q 'ghostnode-sso\|sub_filter' <<<"$N"; t $(( $? == 0 )) "Mastodon ohne SSO: kein Anmelde-Skript"
MSTDN_SSO=1; MSTDN_SSO_AUTO=0; N=$(mstdn_nginx_conf 1); ! grep -q 'sub_filter' <<<"$N"; t $(( $? == 0 )) "Mastodon sso aus: kein Anmelde-Skript"
MSTDN_SSO_AUTO=1; mstdn_save; N=$(mstdn_nginx_conf 1); printf '%s\n' "$N" > "$T/mst-on.conf"
grep -q 'location = /auth/sign_in {' <<<"$N" && grep -q "sub_filter '</head>' '\$gn_mstdn_sso_tag</head>';" <<<"$N" && grep -q 'proxy_set_header Accept-Encoding "";' <<<"$N"
t $(( $? == 0 )) "Mastodon sso an: Anmeldeseite bekommt das Skript (sub_filter, unkomprimiert)"
grep -q '"GET:::" '"'"'<script src="/ghostnode-sso.js" defer></script>'"'"';' <<<"$N"; t $(( $? == 0 )) "Mastodon: Skript nur bei GET ohne ?lokal=1 / Abmelde- / Versuchs-Marke"
grep -q 'f.action="/auth/auth/openid_connect"' <<<"$N" && grep -q 'meta\[name=csrf-token\]' <<<"$N" && grep -q '/\[?&\]lokal=1/' <<<"$N"; t $(( $? == 0 )) "Mastodon: Skript startet die Anmeldung per POST mit CSRF-Token (OmniAuth nur POST), ?lokal=1 auch im Skript"
! grep -q "\\\$" <<<"$(grep 'return 200' <<<"$N")"; t $(( $? == 0 )) "Mastodon: Skript ohne \$ (nginx würde Variablen einsetzen)"
awk '/location = \/auth\/sign_out/,/^    }/' <<<"$N" | grep -q 'gn_mstdn_lo=1;'; t $(( $? == 0 )) "Mastodon: Abmelden setzt die Abmelde-Marke"
awk '/location = \/auth\/auth\/openid_connect \{/,/^    }/' <<<"$N" | grep -q 'gn_mstdn_try=1; Max-Age=60' && awk '/location = \/auth\/auth\/openid_connect \{/,/^    }/' <<<"$N" | grep -q 'gn_mstdn_lo=; Max-Age=0'
t $(( $? == 0 )) "Mastodon: Anmelde-Start setzt Versuchs-Marke (keine Schleife) und löscht die Abmelde-Marke"
N0=$(mstdn_nginx_conf 0); ! grep -q 'sub_filter' <<<"$N0"; t $(( $? == 0 )) "Mastodon ohne Zertifikat: nichts davon"
nginx() { if [ "${1:-}" = -V ]; then echo "nginx version: x configure arguments: --with-http_ssl_module"; return 0; fi; return 0; }
N=$(mstdn_nginx_conf 1); ! grep -q 'sub_filter' <<<"$N"; t $(( $? == 0 )) "nginx ohne Modul „sub“: kein sub_filter (Konfiguration bleibt gültig)"
nginx() { if [ "${1:-}" = -V ]; then echo "nginx version: x configure arguments: --with-http_sub_module"; return 0; fi; [ "$NGX_FAIL" = 0 ]; }
grep -q "OMNIAUTH_ONLY false" <<<"$(sed -n '/^mstdn_sso() {/,/^}/p' "$SCRIPT")"; t $(( $? == 0 )) "Mastodon: OMNIAUTH_ONLY bleibt false (Passwort-Anmeldung des Owner-Kontos bleibt möglich)"
: > "$OUT"; ( mstdn_sso_cmd aus ); ! grep -q sub_filter "$MF" && grep -q "MSTDN_SSO_AUTO='0'" "$MSTDN_CONF" && grep -q '"sso_auto":false' "$MSTDN_STATE"; t $(( $? == 0 )) "ghostnode mastodon sso aus: Anmeldeseite normal, Zustand + Status"
( mstdn_sso_cmd an ); cp "$MF" "$T/m1"; ( mstdn_sso_cmd an ); cmp -s "$MF" "$T/m1" && grep -q sub_filter "$MF" && grep -q '"sso_auto":true' "$MSTDN_STATE"; t $(( $? == 0 )) "ghostnode mastodon sso an: idempotent"

# ---- echte nginx-Prüfung der erzeugten Blöcke (nur wenn nginx installiert ist)
if [ -n "$REAL_NGINX" ]; then
    mkdir -p "$T/ngx/logs"
    for f in "$T/pel-on.conf" "$T/mst-on.conf"; do
        sed "s#ssl_certificate .*#ssl_certificate $T/ngx/c.pem;#; s#ssl_certificate_key .*#ssl_certificate_key $T/ngx/k.pem;#; s#/var/log/nginx#$T/ngx/logs#g" "$f" > "$T/ngx/site.conf"
        [ -s "$T/ngx/c.pem" ] || openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=t -keyout "$T/ngx/k.pem" -out "$T/ngx/c.pem" -days 1 >/dev/null 2>&1
        printf 'pid %s/ngx/n.pid;\nerror_log %s/ngx/logs/e.log;\nevents {}\nhttp { include /etc/nginx/fastcgi_params; access_log off; include %s/ngx/site.conf; }\n' "$T" "$T" "$T" > "$T/ngx/n.conf"
        sed -i 's#include fastcgi_params;#include /etc/nginx/fastcgi_params;#' "$T/ngx/site.conf"
        "$REAL_NGINX" -t -q -p "$T/ngx" -c "$T/ngx/n.conf" 2> "$T/ngx/err"; rc=$?
        echo "NGXRAN $rc" >> "$T/ngxran"; t $(( rc == 0 )) "nginx -t: $(basename "$f") gültig $(head -c 300 "$T/ngx/err")"
    done
fi

# ---- Superuser → Panel-Admin (pel_php_boot + Webseite gemockt)
printf '%s\n' '# Superuser' anna bert > "$CONF_DIR/superusers"
runuser() { shift 3; "$@"; }   # runuser -u BENUTZER -- php … → Mock-php
php() {   # Mock der Webseite (tools/sso-admin.php)
    case "$2" in
        subs) cat > "$T/subs.in"; echo "{\"subs\":${MOCK_SUBS:-{\}}}" ;;
        log) cat >> "$T/weblog"; echo '{"logged":1}' ;;
        user) echo "${MOCK_USER:-}" ;;
    esac
}
pel_php_boot() { printf '%s\n' "$@" > "$T/boot.args"; printf 'Warnung: irgendwas\nGNSYNC=%s\n' "$MOCK_PEL"; }
pel_save
MOCK_SUBS='{"anna":"5","bert":"9"}'; MOCK_PEL='{"managed":[11],"granted":["5"],"revoked":[],"admins":["5"]}'
: > "$OUT"; pel_admin_sync; rc=$?
is "$rc" 0 "Panel-Admin-Abgleich läuft"
grep -qx 'anna' "$T/subs.in" && ! grep -q 'Superuser' "$T/subs.in"; t $(( $? == 0 )) "Superuser-Liste an die Webseite (ohne Kommentare)"
grep -qx 'GN_SUBS=5,9' "$T/boot.args" && grep -qx 'GN_PREV=\[\]' "$T/boot.args"; t $(( $? == 0 )) "Panel bekommt die subs über Umgebungsvariablen, erster Lauf ohne frühere Vergaben"
grep -q '"managed":\[11\]' "$CONF_DIR/sso-admin-pelican.json" && [ "$(stat -c %a "$CONF_DIR/sso-admin-pelican.json")" = 600 ]; t $(( $? == 0 )) "Zustand (wer vom Abgleich Admin wurde) in sso-admin-pelican.json, 0600"
grep -q '"granted":\["5"\]' "$T/weblog"; t $(( $? == 0 )) "Ergebnis geht ins Protokoll der Webseite"
grep -q '"admin_subs":\["5"\]' "$PEL_STATE"; t $(( $? == 0 )) "Status für die Admin-Karte: admin_subs"
grep -q 'OK Panel-Admin für Superuser: 1 Admin(s) über GhostNode · 1 vergeben · 0 entzogen' "$OUT"; t $(( $? == 0 )) "Meldung mit Anzahl"
MOCK_PEL='{"managed":[],"granted":[],"revoked":["5"],"admins":[]}'; pel_admin_sync
grep -qx 'GN_PREV=\[11\]' "$T/boot.args"; t $(( $? == 0 )) "zweiter Lauf: frühere Vergaben gehen mit (nur diese dürfen entzogen werden)"
cp "$CONF_DIR/sso-admin-pelican.json" "$T/st.bak"; MOCK_PEL='kaputt'; : > "$OUT"; pel_admin_sync; rc=$?
is "$rc" 1 "Panel antwortet nicht → Fehler"; cmp -s "$CONF_DIR/sso-admin-pelican.json" "$T/st.bak"; t $(( $? == 0 )) "Fehler: Zustand bleibt unverändert"
PEL_SSO=0; pel_save; : > "$T/boot.args"; pel_admin_sync; [ ! -s "$T/boot.args" ]; t $(( $? == 0 )) "ohne SSO im Panel: kein Abgleich"; PEL_SSO=1; pel_save
# PHP-Teil im Panel: Regeln (Text) – nur Konten mit Verknüpfung „ghostnode“, nie die letzte Root-Admin-Rolle, nur Eigenes entziehen
P=$(sed -n "/^PEL_ADMIN_SYNC_PHP='/,/PHP_EOL;'\$/p" "$SCRIPT")
grep -q 'whereJsonContains("oauth->ghostnode", $sub)' <<<"$P" && grep -q 'isLastRootAdmin()' <<<"$P" && grep -q 'Role::getRootAdmin()' <<<"$P" && ! grep -q "'" <<<"$(sed '1s/^PEL_ADMIN_SYNC_PHP=.//; $s/.$//' <<<"$P")"
t $(( $? == 0 )) "Panel-PHP: Root Admin nur für mit „ghostnode“ verknüpfte Konten, letzte Root-Admin-Rolle bleibt, keine ' im Code"
grep -q 'if ($u->isRootAdmin()) { if (in_array((int)$u->id, $prev, true)) $managed\[\] = (int)$u->id;' <<<"$P"; t $(( $? == 0 )) "Panel-PHP: wer schon Admin war (z. B. lokales admin), wird nie übernommen/entzogen"
if command -v php >/dev/null 2>&1 || [ -x /usr/bin/php ]; then
    PHPBIN=$(command -pv php || echo /usr/bin/php)
    printf '<?php\nfunction ok_lint() {\n%s\n}\n' "$(sed '1s/^PEL_ADMIN_SYNC_PHP=.//; $s/.$//' <<<"$P")" > "$T/lint.php"
    "$PHPBIN" -l "$T/lint.php" >/dev/null 2>&1; t $(( $? == 0 )) "Panel-PHP: Syntax (php -l)"
fi

# ---- Superuser → Mastodon-Admin (Rails runner gemockt)
mstdn_rails_in() { printf '%s\n' "$@" > "$T/rails.args"; printf '%s\n' "${MOCK_RB:-}"; }
MSTDN_SSO=1; mstdn_save
MOCK_SUBS='{"anna":"5"}'; MOCK_RB='GNSYNC={"managed":{"3":0},"granted":["5"],"revoked":[],"admins":["5"]}'
: > "$OUT"; mstdn_admin_sync; is "$?" 0 "Mastodon-Admin-Abgleich läuft"
grep -qx 'GN_SUBS=5' "$T/rails.args" && grep -qx 'GN_PREV={}' "$T/rails.args" && grep -qx 'runner' "$T/rails.args"; t $(( $? == 0 )) "Mastodon: Rails runner mit subs + früheren Vergaben (erster Lauf leer)"
grep -q '"managed":{"3":0}' "$CONF_DIR/sso-admin-mastodon.json" && grep -q '"admin_subs":\["5"\]' "$MSTDN_STATE"; t $(( $? == 0 )) "Mastodon: Zustand + Status für die Karte"
MOCK_RB='GNSYNC-FEHLER=keine Rolle Admin'; cp "$CONF_DIR/sso-admin-mastodon.json" "$T/m.bak"; mstdn_admin_sync; rc=$?
is "$rc" 1 "Mastodon ohne Rolle Admin → Fehler"; cmp -s "$CONF_DIR/sso-admin-mastodon.json" "$T/m.bak"; t $(( $? == 0 )) "Mastodon-Fehler: Zustand unverändert"
R=$(sed -n "/^MSTDN_ADMIN_SYNC_RB='/,/^puts \"GNSYNC=\"/p" "$SCRIPT")
grep -q 'Identity.find_by(provider: "openid_connect", uid: sub)' <<<"$R" && grep -q 'if u.role.position > admin.position then admins << sub; next end' <<<"$R" && grep -q 'next if u.nil? || u.role_id != admin.id' <<<"$R"
t $(( $? == 0 )) "Mastodon-Ruby: nur verknüpfte Konten, Owner/höhere Rolle nie angefasst, entzogen nur bei Rolle Admin (alte Rolle zurück)"
if command -v ruby >/dev/null; then printf '%s\n' "$(sed "1s/^MSTDN_ADMIN_SYNC_RB='//; \$s/'\$//" <<<"$R")" > "$T/s.rb"; ruby -c "$T/s.rb" >/dev/null 2>&1; t $(( $? == 0 )) "Mastodon-Ruby: Syntax (ruby -c)"
    L=$(sed -n "/^MSTDN_LINK_RB='/,/GNLINK=ok\" end'\$/p" "$SCRIPT"); printf '%s\n' "$(sed "1s/^MSTDN_LINK_RB='//; \$s/'\$//" <<<"$L")" > "$T/l.rb"; ruby -c "$T/l.rb" >/dev/null 2>&1; t $(( $? == 0 )) "Verknüpfen-Ruby: Syntax (ruby -c)"; fi

# ---- Mastodon: eigenes Konto verknüpfen (E-Mail-Abgleich)
MOCK_USER='{"sub":"5","username":"anna","email":"anna@example.org"}'
mstdn_rails_in() { printf '%s\n' "$@" >> "$T/link.args"; if printf '%s\n' "$@" | grep -qx 'GN_STEP=check'; then echo "GNLINK=mail:${MOCK_MAIL:-gleich}"; else echo "${MOCK_LINK:-GNLINK=ok}"; fi; }
MOCK_RB_SAVE=1; : > "$OUT"; : > "$T/link.args"
( mstdn_admin_sync() { :; }; mstdn_sso_link @chef anna ); grep -q 'OK @chef ist mit dem GhostNode-Konto „anna“ verknüpft' "$OUT" && grep -qx 'GN_SUB=5' "$T/link.args" && grep -qx 'GN_ACCT=chef' "$T/link.args"
t $(( $? == 0 )) "verknuepfen: gleiche E-Mail → Identity mit sub der Webseite"
: > "$OUT"; MOCK_MAIL=anders; ( mstdn_admin_sync() { :; }; mstdn_sso_link @chef anna ) </dev/null; grep -q 'DIE E-Mail von @chef' "$OUT"; t $(( $? == 0 )) "verknuepfen: andere E-Mail ohne Terminal → abgelehnt"
MOCK_MAIL=gleich; : > "$OUT"; MOCK_LINK=GNLINK=taken; ( mstdn_admin_sync() { :; }; mstdn_sso_link @chef anna ); grep -q 'DIE Das GhostNode-Konto „anna“ gehört in Mastodon schon' "$OUT"; t $(( $? == 0 )) "verknuepfen: sub schon bei anderem Konto → abgelehnt"
: > "$OUT"; ( mstdn_sso_link 'chef;rm' anna ); grep -q 'DIE Aufruf' "$OUT"; t $(( $? == 0 )) "verknuepfen: ungültiger Kontoname → abgelehnt"
unset MOCK_LINK

# ---- ghostnode sso admin-sync / superuser lösen den Abgleich aus
SD=$(sed -n '/^sso_cmd() {/,/^}/p' "$SCRIPT"); grep -q 'flock -n 9' <<<"$SD" && grep -q 'pel_admin_sync || rc=1' <<<"$SD" && grep -q 'mstdn_admin_sync || rc=1' <<<"$SD"; t $(( $? == 0 )) "ghostnode sso admin-sync: Panel + Mastodon, ein Lauf zur Zeit"
[ "$(sed -n '/^cmd_superuser() {/,/^}/p' "$SCRIPT" | grep -c 'ARGS=(admin-sync); sso_cmd || true')" = 2 ]; t $(( $? == 0 )) "ghostnode superuser @name / -d @name: Abgleich gleich danach"
grep -q '    sso) sso_cmd ;;' "$SCRIPT" && grep -q '\[ "\$CMD" = sso \] && continue' "$SCRIPT"; t $(( $? == 0 )) "Befehl „ghostnode sso“ eingehängt"
grep -q 'pel_admin_sync || true' <<<"$(sed -n '/^pel_install() {/,/^}/p' "$SCRIPT")"; t $(( $? == 0 )) "ghostnode pelican update: Abgleich"
grep -q 'mstdn_admin_sync || true' <<<"$(sed -n '/^mstdn_install() {/,/^}/p' "$SCRIPT")"; t $(( $? == 0 )) "ghostnode mastodon update: Abgleich"

# ---- Agent: Aufträge + 10-Minuten-Abgleich
AG=$T/agent.py
sed -n "/^def special_action(act, arg):/,/^    return None/p" "$SCRIPT" > "$T/sa.py"
sed -n "/^SSO_SYNC_EVERY = /,/^    return True/p" "$SCRIPT" > "$T/tick.py"
python3 -I - "$T" <<'PY' > "$T/agent.log" 2>&1
import sys, os, re, time, subprocess
T = sys.argv[1]
ROOT_SCRIPT = '/opt/x/ghostnode-root.sh'; S = T + '/state'; KEYRE = re.compile('x'); IPRE = re.compile('x'); SERVICES = {}
def unit(x): return x
exec(open(T + '/sa.py').read())
print('an', special_action('pel_local_login', 'an')[0])
print('aus', special_action('mstdn_local_login', 'aus')[0])
print('bad', special_action('pel_local_login', 'an; reboot')[0][0], special_action('mstdn_local_login', '')[0][0])
src = open(T + '/tick.py').read().replace("os.path.exists('/etc/ghostnode/pelican.conf')", "os.path.exists(T + '/etc/pelican.conf')").replace("os.path.exists('/etc/ghostnode/mastodon.conf')", "os.path.exists(T + '/etc/mastodon.conf')")
calls = []
class P:
    def __init__(self, a, **k): calls.append(a)
subprocess.Popen = P
exec(src)
os.makedirs(S, exist_ok=True)
for f in ('pelican.conf', 'mastodon.conf'):
    try: os.unlink(T + '/etc/' + f)
    except FileNotFoundError: pass
print('none', sso_admin_tick(1000))
open(T + '/etc/pelican.conf', 'w').close()
print('first', sso_admin_tick(1000), 'soon', sso_admin_tick(1300), 'later', sso_admin_tick(1700), calls[0])
PY
grep -q "^an \['bash', '/opt/x/ghostnode-root.sh', 'pelican', 'sso', 'aus'\]" "$T/agent.log"; t $(( $? == 0 )) "Agent: pel_local_login an → ghostnode pelican sso aus (eigene Anmeldung einblenden) $(head -c 400 "$T/agent.log")"
grep -q "^aus \['bash', '/opt/x/ghostnode-root.sh', 'mastodon', 'sso', 'an'\]" "$T/agent.log"; t $(( $? == 0 )) "Agent: mstdn_local_login aus → ghostnode mastodon sso an"
grep -q "^bad sh sh" "$T/agent.log"; t $(( $? == 0 )) "Agent: Argument außer an|aus abgelehnt"
grep -q "^none False" "$T/agent.log" && grep -q "^first True soon False later True \['bash', '/opt/x/ghostnode-root.sh', 'sso', 'admin-sync'\]" "$T/agent.log"; t $(( $? == 0 )) "Agent: Abgleich alle 10 Minuten (nur mit Panel/Mastodon), im Hintergrund"
grep -q "ok, why = superuser_ok(by)" "$SCRIPT" && grep -q "if act in ('pel_local_login', 'mstdn_local_login'):" "$SCRIPT"; t $(( $? == 0 )) "Agent: neue Aufträge laufen durch die Superuser-Prüfung wie alle anderen"
[[ "mstdn_local_login" =~ ^[a-z_]{2,20}$ ]]; t $(( $? == 0 )) "Agent: Auftragsnamen passen ins Muster [a-z_]{2,20}"

[ -n "$REAL_NGINX" ] && echo "  (nginx -t geprüft: $(grep -c "NGXRAN 0" "$T/ngxran" 2>/dev/null || echo 0) Blöcke)"
echo "sso_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
