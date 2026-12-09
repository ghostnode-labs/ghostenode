#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für 📤 GhostNode Upload auf dem Server (Block „gn-upload“, server/module/62-upload.sh): Einbindung in install/update/certs/check,
# Einrichtung mit Attrappen (Ordner, Rechte, statische Teile, upload.conf erst mit DNS) und – wenn nginx da ist – der echte Server-Block
# in einem Wegwerf-nginx auf 127.0.0.1: Köpfe, Content-Type ohne Raten, 451/410/404, kein PHP, keine Ordnerliste, nur GET/HEAD.
# Dateien legt die echte Webseite (PHP, SQLite im Wegwerf-Ordner) an. Nichts unter /etc. Aufruf: bash tools/tests/upload_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
T=$(mktemp -d); chmod 0755 "$T"
NGX_PID=""
cleanup() { [ -n "$NGX_PID" ] && kill "$NGX_PID" 2>/dev/null; rm -rf "${T:?}"; }
trap cleanup EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -q -- "$2" "$1"; t $(( $? == 0 )) "$3"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
bash -n "$REPO/server/module/62-upload.sh"; t $(( $? == 0 )) "bash -n 62-upload.sh"

# ---- Einbindung
E="$REPO/server/ghostnode-root.sh"
[ "$(grep -c '^gn_modul_ok 62-upload.sh && . "$GN_MOD_DIR/62-upload.sh"' "$E")" = 1 ]; t $(( $? == 0 )) "Modul genau einmal geladen"
[ "$(grep -c 'upl_web_setup || warn' "$E")" = 2 ]; t $(( $? == 0 )) "install und update richten GhostNode Upload ein"
has "$RSRC" 'want web && \[ "$FRONT" = nginx \]; then all+=("up.$DOMAIN"); fi' "Zertifikat: Name up.<domain>"
has "$RSRC" 'if declare -F upl_check >/dev/null; then upl_check; fi' "ghostnode check prüft GhostNode Upload"
has "$RSRC" 'if \[ "$kind" = upload \]; then upl_nginx_body "$port"; return; fi' "nginx_site kennt die Art „upload“"
! root_func upl_nginx_body | grep -vF 'return 302 https://$DOMAIN/upload.php' | grep -nE 'fastcgi_pass|proxy_pass|uwsgi_pass|scgi_pass|\.php|php-fpm|include '; t $(( $? == 0 )) "Server-Block ohne PHP und ohne Weiterleitung an Programme"

# ---- Block laden, Attrappen
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=nobody; id nobody >/dev/null 2>&1 || APP_USER=root; WU=$APP_USER; DOMAIN=gn.example.test; FRONT=nginx; CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; LE_EMAIL=""
GN_UPLOAD_DIR=$T/upl; GN_UPL_SRC=$REPO/server/upload-web
eval "$(root_block upload)"
declare -F upl_web_setup upl_nginx_body upl_check upl_host >/dev/null; t $(( $? == 0 )) "gn-upload-Block gefunden"
[ "$(upl_host)" = up.gn.example.test ] && [ "$UPL_DIR" = "$T/upl" ]; t $(( $? == 0 )) "Host up.<domain>, Ordner aus GN_UPLOAD_DIR"
NGX_CALLS=$T/ngx.calls
nginx_site() { printf '%s\n' "$*" >> "$NGX_CALLS"; }
DNS_OK=1; dns_ok() { [ "$DNS_OK" = 1 ]; }
setup_tls() { echo "TLS" >> "$OUT"; }

FRONT=apache; : > "$OUT"; upl_web_setup; t $(( $? == 0 )) "Apache vorne: kein Abbruch"
has "$OUT" 'WARN GhostNode Upload (up.gn.example.test) gibt es nur mit nginx' "Apache vorne: Hinweis, nichts eingerichtet"
[ ! -e "$T/upl" ]; t $(( $? == 0 )) "Apache vorne: kein Ordner angelegt"
FRONT=nginx
DNS_OK=0; : > "$OUT"; upl_web_setup
has "$NGX_CALLS" "^ghostnode-upload up.gn.example.test $T/upl/pub upload$" "nginx-Block: Name, Host, Ordner pub, Art upload"
has "$OUT" 'WARN up.gn.example.test zeigt (noch) nicht auf diesen Server – DNS-Eintrag (A/AAAA) „up“ anlegen' "ohne DNS: Hinweis auf den DNS-Eintrag"
[ ! -e "$T/upl/upload.conf" ]; t $(( $? == 0 )) "ohne DNS: keine upload.conf (Webseite nimmt nichts an)"
st() { stat -c '%U %a' "$1"; }
[ "$(st "$T/upl")" = "root 755" ] && [ "$(st "$T/upl/pub")" = "root 755" ] && [ "$(st "$T/upl/q")" = "$WU 700" ] && [ "$(st "$T/upl/pub/assets")" = "root 755" ]; t $(( $? == 0 )) "Ordner: Upload-Ordner und pub root 0755, q/ Web-Benutzer 0700, assets/ root"
ok_sub=1; for d in f t v b g; do [ "$(st "$T/upl/pub/$d")" = "$WU 755" ] || ok_sub=0; done; t $ok_sub "nur pub/f t v b g gehören dem Web-Benutzer ($WU)"
for f in up.css 404.html 410.html 451.html; do [ "$(st "$T/upl/pub/assets/$f")" = "root 644" ] || t 0 "assets/$f 0644 root"; done
! grep -q '@SITE@' "$T"/upl/pub/assets/*.html && grep -q 'https://gn.example.test/datenschutz.php' "$T/upl/pub/assets/451.html"; t $(( $? == 0 )) "Fehlerseiten: Link zur Webseite eingesetzt"
DNS_OK=1; : > "$OUT"; upl_web_setup
has "$OUT" 'OK GhostNode Upload: https://up.gn.example.test' "mit DNS (ohne Zertifikat): eingerichtet"
[ "$(cat "$T/upl/upload.conf")" = "$(printf 'host=up.gn.example.test\nsite=https://gn.example.test')" ] && [ "$(st "$T/upl/upload.conf")" = "root 644" ]; t $(( $? == 0 )) "upload.conf: host + site, root 0644"
: > "$OUT"; upl_web_setup; upl_web_setup; t $(( $(grep -c '^OK GhostNode Upload' "$OUT") == 2 )) "idempotent (zweimal ohne Fehler)"
DOMAIN='x;rm -rf /'; : > "$OUT"; upl_web_setup; has "$OUT" 'WARN GhostNode Upload: DOMAIN fehlt' "kaputte DOMAIN: nichts eingerichtet"; DOMAIN=gn.example.test
WANT="db"; : > "$NGX_CALLS"; upl_web_setup; [ ! -s "$NGX_CALLS" ]; t $(( $? == 0 )) "ohne Rolle web: nichts"; WANT="web"
# ghostnode check
http_code() { case "$2" in /assets/up.css) echo 200 ;; /index.php) echo 404 ;; *) echo 000 ;; esac; }
: > "$OUT"; upl_check; has "$OUT" 'OK GhostNode Upload https://up.gn.example.test (statisch)' "check: statisch erreichbar"; has "$OUT" 'OK GhostNode Upload: kein PHP (404)' "check: kein PHP"
http_code() { echo 200; }; : > "$OUT"; upl_check; has "$OUT" 'FAIL GhostNode Upload: /index.php → 200' "check: meldet, wenn PHP antworten würde"
DNS_OK=0; : > "$OUT"; upl_check; has "$OUT" 'WARN up.gn.example.test zeigt nicht auf diesen Server' "check: warnt ohne DNS"; DNS_OK=1

# ---- K1: root folgt nie symbolischen Links in Ordnern, die der Web-Benutzer verändern kann (echte Links, echte Besitzer)
mkdir -p "$T/victim"; echo geheim > "$T/victim/datei"; chmod 0600 "$T/victim/datei"; chmod 0700 "$T/victim"
vic() { stat -c '%U %a' "$T/victim" "$T/victim/datei" | tr '\n' ' '; }; V0=$(vic)
k1() {   # k1 NAME – Wegwerf-Upload-Ordner für einen Angriff
    UPL_DIR=$T/k1-$1/upl; mkdir -p "$T/k1-$1"; : > "$OUT"
}
# 1) alte Einrichtung: pub gehörte dem Web-Benutzer, darin pub/f → Ziel und assets mit Link auf eine fremde Datei
k1 alt; mkdir -p "$UPL_DIR/pub/assets"; chown "$WU:" "$UPL_DIR/pub" "$UPL_DIR/pub/assets"; ln -s "$T/victim/datei" "$UPL_DIR/pub/assets/up.css"; ln -s "$T/victim" "$UPL_DIR/pub/f"
upl_web_setup
[ "$(vic)" = "$V0" ] && [ "$(cat "$T/victim/datei")" = geheim ]; t $(( $? == 0 )) "alte Einrichtung mit Links: Ziel unverändert (Besitzer, Rechte, Inhalt)"
has "$OUT" "WARN GhostNode Upload: $UPL_DIR/pub/f ist ein symbolischer Link" "Link pub/f gemeldet, nicht eingerichtet"
[ "$(st "$UPL_DIR/pub")" = "root 755" ]; t $(( $? == 0 )) "pub zuerst auf root umgestellt"
[ ! -L "$UPL_DIR/pub/assets/up.css" ] && [ "$(st "$UPL_DIR/pub/assets")" = "root 755" ]; t $(( $? == 0 )) "fremder assets-Ordner (mit Link) neu angelegt, root-eigen"
[ ! -e "$UPL_DIR/upload.conf" ]; t $(( $? == 0 )) "bei Link: keine upload.conf"
rm -f "$UPL_DIR/pub/f"; : > "$OUT"; upl_web_setup; has "$OUT" 'OK GhostNode Upload' "nach Entfernen des Links: Umstellung fertig"
[ "$(st "$UPL_DIR/pub/f")" = "$WU 755" ] && [ "$(stat -c %U "$UPL_DIR/pub/assets/up.css")" = root ]; t $(( $? == 0 )) "alte Einrichtung umgestellt (pub/f Web-Benutzer, assets root)"
# 2) pub selbst ein Link
k1 pub; mkdir -p "$UPL_DIR"; ln -s "$T/victim" "$UPL_DIR/pub"; upl_web_setup
[ "$(vic)" = "$V0" ] && grep -q "pub ist ein symbolischer Link" "$OUT"; t $(( $? == 0 )) "pub als Link: abgebrochen, Ziel unverändert"
# 3) Upload-Ordner selbst ein Link
k1 top; ln -s "$T/victim" "$UPL_DIR"; upl_web_setup
[ "$(vic)" = "$V0" ] && grep -q "upl ist ein symbolischer Link" "$OUT"; t $(( $? == 0 )) "Upload-Ordner als Link: abgebrochen, Ziel unverändert"
# 4) q und assets als Link
k1 q; mkdir -p "$UPL_DIR"; ln -s "$T/victim" "$UPL_DIR/q"; upl_web_setup
[ "$(vic)" = "$V0" ] && grep -q "q ist ein symbolischer Link" "$OUT"; t $(( $? == 0 )) "q als Link: abgebrochen, Ziel unverändert"
k1 as; mkdir -p "$UPL_DIR/pub"; chown "$WU:" "$UPL_DIR/pub"; ln -s "$T/victim" "$UPL_DIR/pub/assets"; upl_web_setup
[ "$(vic)" = "$V0" ] && [ ! -e "$T/victim/up.css" ] && grep -q "assets ist ein symbolischer Link" "$OUT"; t $(( $? == 0 )) "assets als Link: abgebrochen, nichts ins Ziel geschrieben"
# 5) Datei statt Ordner
k1 file; mkdir -p "$UPL_DIR/pub"; : > "$UPL_DIR/pub/t"; upl_web_setup; grep -q "pub/t ist kein Ordner" "$OUT"; t $(( $? == 0 )) "Datei statt Ordner: abgebrochen"
! grep -nE '(^|[^-])chown [^-]|install -d .*-o "\$APP_USER"' <(root_block upload); t $(( $? == 0 )) "Block: chown nur mit -h, kein install -o für den Web-Benutzer"
UPL_DIR=$T/upl

# ---- Echter Server-Block in einem Wegwerf-nginx (nur wenn nginx installiert ist)
if ! command -v nginx >/dev/null 2>&1; then
    echo "übersprungen: nginx fehlt – Auslieferung nicht live geprüft"
else
    # Dateien legt die echte Webseite an (gleicher Ordner); SQLite im Wegwerf-Ordner
    mkdir -p "$T/site/data"
    cat > "$T/mk.php" <<'PHP'
<?php
[$_, $data, $upl, $cmd, $arg] = $argv + [4 => ''];
define('DATA_DIR', $data); define('UPL_DIR', $upl);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'gn.example.test';
require getenv('GN_REPO') . '/inc/core/pages.php';
require_once getenv('GN_REPO') . '/inc/modules/upload.php';
$db = site_db();
$uid = (int)$db->query("SELECT id FROM users WHERE username = 'rt'")->fetchColumn();
if (!$uid) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['RT']); $uid = auth_create('rt', 'Test-Passwort-123!', (int)$db->lastInsertId(), 'RT'); }
$u = user_load($uid);
switch ($cmd) {
    case 'png': $im = imagecreatetruecolor(30, 20); ob_start(); imagepng($im); $r = upl_store($u, (string)ob_get_clean(), 'a.png', '30d', '127.0.0.1'); echo $r['row']['id'], ' ', $r['row']['thumb_ext']; break;
    case 'block': echo upl_block($arg, $u, 'Test'); break;
    case 'unblock': echo upl_unblock($arg, $u); break;
    case 'delete': echo upl_delete($arg, 'mod', $u) ? 'ok' : 'nein'; break;
}
PHP
    mk() { GN_REPO=$REPO php "$T/mk.php" "$T/site/data" "$T/upl" "$@" 2>>"$T/php.err"; }
    read -r ID TEXT <<<"$(mk png)"
    [[ $ID =~ ^[0-9A-Za-z]{12}$ ]]; t $(( $? == 0 )) "Webseite legt Dateien im Upload-Ordner an ($ID)"
    chmod -R a+rX "$T/upl/pub"   # Test: nginx-Arbeiter (nobody) muss lesen können – auf dem Server läuft PHP mit festen Rechten (0755/0644)
    PORT=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
    mkdir -p "$T/ngx/tmp"
    { echo "worker_processes 1; pid $T/ngx/nginx.pid; error_log $T/ngx/error.log; daemon off;"
      echo "events { worker_connections 64; }"
      echo "http { client_body_temp_path $T/ngx/tmp; proxy_temp_path $T/ngx/tmp; fastcgi_temp_path $T/ngx/tmp; uwsgi_temp_path $T/ngx/tmp; scgi_temp_path $T/ngx/tmp;"
      echo "server { listen 127.0.0.1:$PORT; server_name up.gn.example.test;"
      sed "s#/var/log/nginx/ghostnode-upload.error.log#$T/ngx/error.log#" <(tls=""; upl_nginx_body "$T/upl/pub")
      echo "} }"; } > "$T/ngx/nginx.conf"
    nginx -t -p "$T/ngx" -c "$T/ngx/nginx.conf" > "$T/ngx/t.log" 2>&1; t $(( $? == 0 )) "nginx -t: Server-Block gültig $(tail -2 "$T/ngx/t.log" | tr '\n' ' ')"
    nginx -p "$T/ngx" -c "$T/ngx/nginx.conf" > "$T/ngx/run.log" 2>&1 &
    NGX_PID=$!
    for _ in $(seq 1 50); do curl --noproxy '*' -s -o /dev/null "http://127.0.0.1:$PORT/assets/up.css" && break; sleep 0.1; done
    G() { curl --noproxy '*' -s -D "$T/h" -o "$T/b" -w '%{http_code}' "$@"; }
    H() { grep -i "^$1:" "$T/h" | head -1 | cut -d: -f2- | tr -d '\r' | sed 's/^ //'; }
    sh=${ID:0:2}
    c=$(G "http://127.0.0.1:$PORT/$ID.png"); t $(( c == 200 )) "Bild → 200 ($c)"
    [ "$(H Content-Type)" = image/png ] && [ "$(H X-Content-Type-Options)" = nosniff ] && [ "$(H Cross-Origin-Resource-Policy)" = cross-origin ] && [ "$(H Content-Disposition)" = inline ]; t $(( $? == 0 )) "Bild: image/png, nosniff, CORP cross-origin, inline"
    [[ "$(H Content-Security-Policy)" == *"default-src 'none'"*sandbox* ]] && [ "$(H Cache-Control)" = "public, max-age=300" ] && [ "$(H X-Robots-Tag)" = "noindex, nofollow" ]; t $(( $? == 0 )) "Bild: strenge CSP mit sandbox, Zwischenspeicher, noindex"
    cmp -s "$T/b" "$T/upl/pub/f/$sh/$ID.png"; t $(( $? == 0 )) "Bild: Inhalt = gespeicherte Datei"
    ! grep -qi '^Set-Cookie' "$T/h"; t $(( $? == 0 )) "keine Cookies"
    c=$(G -I "http://127.0.0.1:$PORT/$ID.png"); t $(( c == 200 )) "HEAD erlaubt"
    c=$(G -X POST -d x=1 "http://127.0.0.1:$PORT/$ID.png"); t $(( c == 403 || c == 405 )) "POST abgelehnt ($c)"
    c=$(G "http://127.0.0.1:$PORT/t/$ID.$TEXT"); t $(( c == 200 )) "Vorschau → 200"; [ "$(H Content-Type)" = "image/$TEXT" ]; t $(( $? == 0 )) "Vorschau: image/$TEXT"
    c=$(G "http://127.0.0.1:$PORT/v/$ID"); t $(( c == 200 )) "Ansichtsseite → 200"
    [[ "$(H Content-Type)" == text/html* ]] && [ "$(H Content-Security-Policy)" = "default-src 'none'; img-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" ] && [ "$(H X-Frame-Options)" = DENY ] && [ "$(H Cache-Control)" = no-cache ]; t $(( $? == 0 )) "Ansichtsseite: text/html, CSP default-src 'none'; img-src 'self'; style-src 'self', DENY, no-cache"
    grep -q "/$ID.png" "$T/b" && ! grep -qi '<script' "$T/b"; t $(( $? == 0 )) "Ansichtsseite zeigt das Bild, ohne Skript"
    printf '%%PDF-1.4 x' > "$T/upl/pub/f/$sh/${sh}PDFPDFPDF.pdf"; chmod 0644 "$T/upl/pub/f/$sh/${sh}PDFPDFPDF.pdf"
    c=$(G "http://127.0.0.1:$PORT/${sh}PDFPDFPDF.pdf"); t $(( c == 404 )) "PDF (und alle anderen Arten) werden nie ausgeliefert ($c)"
    c=$(G "http://127.0.0.1:$PORT/assets/up.css"); t $(( c == 200 )) "Stil → 200"; [[ "$(H Content-Type)" == text/css* ]]; t $(( $? == 0 )) "Stil: text/css"
    # Content-Type nie geraten: HTML unter .png bleibt image/png (+ nosniff)
    printf '<html><script>alert(1)</script></html>' > "$T/upl/pub/f/$sh/${sh}ZZZZZZZZZZ.png"; chmod 0644 "$T/upl/pub/f/$sh/${sh}ZZZZZZZZZZ.png"
    c=$(G "http://127.0.0.1:$PORT/${sh}ZZZZZZZZZZ.png"); [ "$c" = 200 ] && [ "$(H Content-Type)" = image/png ] && [ "$(H X-Content-Type-Options)" = nosniff ]; t $(( $? == 0 )) "Content-Type aus der Endung, nie aus dem Inhalt geraten"
    # kein PHP, keine Ordner, nichts außerhalb der Muster
    printf '<?php echo "PHP-LAEUFT"; ?>' > "$T/upl/pub/f/$sh/x.php"; printf '<?php echo "PHP-LAEUFT"; ?>' > "$T/upl/pub/index.php"; chmod 0644 "$T/upl/pub/f/$sh/x.php" "$T/upl/pub/index.php"
    for p in /index.php "/f/$sh/x.php" "/f/$sh/$ID.png" /f/ "/f/$sh/" /upload.conf /../upload.conf /q/ /v/ /assets/ "/$ID.php" "/$ID.html" "/$ID.svg" "/$ID" "/v/$ID.html" "/${ID}x.png"; do
        c=$(G "http://127.0.0.1:$PORT$p"); { [ "$c" = 404 ] || [ "$c" = 403 ] || [ "$c" = 400 ]; } && ! grep -q 'PHP-LAEUFT\|Index of' "$T/b" || t 0 "nicht ausgeliefert: $p → $c"
    done
    t 1 "kein PHP, keine Ordnerliste, nur die festen Adress-Muster"
    c=$(G "http://127.0.0.1:$PORT/AAAAAAAAAAAA.png"); [ "$c" = 404 ] && grep -q 'Nicht gefunden' "$T/b"; t $(( $? == 0 )) "unbekannte Datei → 404 mit eigener Fehlerseite"
    c=$(G "http://127.0.0.1:$PORT/"); [ "$c" = 302 ] && [ "$(H Location)" = https://gn.example.test/upload.php ]; t $(( $? == 0 )) "Startseite → Weiterleitung zu upload.php"
    ln -s /etc/passwd "$T/upl/pub/f/$sh/${sh}LINKLINKLI.png"
    c=$(G "http://127.0.0.1:$PORT/${sh}LINKLINKLI.png"); [ "$c" != 200 ] && ! grep -q 'root:' "$T/b"; t $(( $? == 0 )) "symbolische Links werden nicht ausgeliefert ($c)"
    # Moderation über die Webseite → 451, Freigeben → 200, Löschen → 410
    mk block "$ID" > /dev/null; chmod -R a+rX "$T/upl/pub"
    c=$(G "http://127.0.0.1:$PORT/$ID.png"); [ "$c" = 451 ] && grep -q 'Aus rechtlichen Gründen nicht verfügbar' "$T/b"; t $(( $? == 0 )) "gesperrt → 451 mit Fehlerseite ($c)"
    [ "$(H Cache-Control)" = no-store ]; t $(( $? == 0 )) "451-Fehlerseite: no-store"
    c=$(G "http://127.0.0.1:$PORT/v/$ID"); t $(( c == 451 )) "gesperrt: Ansichtsseite → 451"
    c=$(G "http://127.0.0.1:$PORT/t/$ID.$TEXT"); t $(( c == 451 )) "gesperrt: Vorschau → 451"
    [ "$(H X-Content-Type-Options)" = nosniff ]; t $(( $? == 0 )) "Fehlerseite mit nosniff"
    mk unblock "$ID" > /dev/null; chmod -R a+rX "$T/upl/pub"
    c=$(G "http://127.0.0.1:$PORT/$ID.png"); t $(( c == 200 )) "freigegeben → wieder 200"
    mk delete "$ID" > /dev/null; chmod -R a+rX "$T/upl/pub"
    c=$(G "http://127.0.0.1:$PORT/$ID.png"); [ "$c" = 410 ] && grep -q 'Gelöscht' "$T/b"; t $(( $? == 0 )) "gelöscht → 410 mit Fehlerseite"
    c=$(G "http://127.0.0.1:$PORT/v/$ID"); t $(( c == 410 )) "gelöscht: Ansichtsseite → 410"
    [ ! -s "$T/php.err" ]; t $(( $? == 0 )) "PHP ohne Fehlerausgabe $(head -c 300 "$T/php.err")"
fi

echo "upload_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
