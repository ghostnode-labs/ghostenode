#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen
# Weiterleitungen nach „ghostnode docs umziehen“ mit ECHTEM nginx (eigener Wegwerf-Ordner, nur 127.0.0.1, eigene Ports, selbst signiertes
# Zertifikat, Attrappen statt CryptPad/Collabora). Mit Chromium (Playwright, falls vorhanden): der Teil hinter „#“ bleibt erhalten und
# alte Bild-Adressen (/blob/) lädt die neue Sandbox trotz Content-Security-Policy. Ohne nginx/openssl/python3: übersprungen.
# Aufruf: bash tools/tests/docs_nginx_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
for p in nginx openssl python3 curl; do command -v "$p" >/dev/null || { echo "docs_nginx_test: übersprungen ($p fehlt)"; exit 0; }; done
T=$(mktemp -d); NP=''; SP=''
trap '[ -n "$NP" ] && kill "$NP" 2>/dev/null; [ -n "$SP" ] && kill "$SP" 2>/dev/null; rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
free_port() { python3 -I -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'; }
HTTP=$(free_port); HTTPS=$(free_port); PAD=$(free_port); OFF=$(free_port)
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/le" "$T/log" "$T/conf.d" "$T/tmp"
DOCS_CONF=$CONF_DIR/docs.conf; NC_CONF=$CONF_DIR/nextcloud.conf; DOCS_LE_LIVE=$T/le; NC_LE_LIVE=$T/le; DOMAIN=example.org
conf_source_ok() { return 0; }; nginx_h2_listen() { :; }; nginx_h2_on() { :; }
eval "$(sed -n '/^save_kv() {/,/^}/p' "$RSRC")"
eval "$(sed -n '/^# >>> gn-docs/,/^# <<< gn-docs/p' "$RSRC")"
eval "$(sed -n '/^nc_office_proxy() {/,/^}/p; /^nc_office_nginx_conf() {/,/^}/p' "$RSRC")"
DOCS_PORT=$PAD; NC_OFFICE_PORT=$OFF; NC_HOST=cloud.example.org; NC_SUBNET=172.30.120.0/24

openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=example.org -addext 'subjectAltName=DNS:*.example.org' -keyout "$T/key.pem" -out "$T/cert.pem" >/dev/null 2>&1
for h in docs docs-sandbox cdocs cdocs-sandbox; do mkdir -p "$T/le/$h.example.org"; cp "$T/cert.pem" "$T/le/$h.example.org/fullchain.pem"; cp "$T/key.pem" "$T/le/$h.example.org/privkey.pem"; done

# ---- Attrappen: „CryptPad“ (Seiten mit CSP wie CryptPad, /blob/ mit CORS für die NEUE Sandbox) und „Collabora“
cat > "$T/stub.py" <<'PY'
import http.server, socketserver, sys, threading
PAD, OFF = int(sys.argv[1]), int(sys.argv[2])
CSP = "default-src 'none'; script-src 'unsafe-inline'; connect-src 'self' blob: https://cdocs.example.org"
class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_HEAD(self): self.do_GET()
    def do_GET(self):
        office = self.server.server_address[1] == OFF
        path = self.path.split('?')[0]
        head, body, typ = {}, b'', 'text/html; charset=utf-8'
        if office: body = ('collabora ' + self.path).encode()
        elif path.startswith('/blob/'):
            body, typ = b'BILD', 'application/octet-stream'
            head = {'Access-Control-Allow-Origin': 'https://cdocs-sandbox.example.org', 'Cross-Origin-Resource-Policy': 'cross-origin', 'Content-Security-Policy': CSP}
        else:
            body = b'<!doctype html><title>x</title><p id=p>x</p><script>document.getElementById("p").textContent = location.hash</script>'
            head = {'Content-Security-Policy': CSP}
        self.send_response(200)
        self.send_header('Content-Type', typ); self.send_header('Content-Length', str(len(body)))
        for k, v in head.items(): self.send_header(k, v)
        self.end_headers()
        if self.command != 'HEAD': self.wfile.write(body)
class S(socketserver.ThreadingMixIn, http.server.HTTPServer): daemon_threads = True; allow_reuse_address = True
a, b = S(('127.0.0.1', PAD), H), S(('127.0.0.1', OFF), H)
threading.Thread(target=b.serve_forever, daemon=True).start(); a.serve_forever()
PY
python3 -I "$T/stub.py" "$PAD" "$OFF" & SP=$!

render() {   # render office(0|1) – Konfiguration aus den echten Funktionen, Ports/Protokolle auf den Testordner umgebogen
    rm -f "$T/conf.d/"*
    printf "DOCS_HOST='cdocs.example.org'\nDOCS_SANDBOX='cdocs-sandbox.example.org'\nDOCS_ALT_HOST='docs.example.org'\nDOCS_ALT_SANDBOX='docs-sandbox.example.org'\n" > "$DOCS_CONF"
    printf "NC_OFFICE='%s'\nNC_OFFICE_HOST='docs.example.org'\n" "$1" > "$NC_CONF"
    ( DOCS_UPLOAD_MB=50; docs_load; docs_nginx_conf 1 > "$T/conf.d/docs.conf"; docs_alt_nginx_conf > "$T/conf.d/alt.conf"
      if [ "$1" = 1 ]; then NC_OFFICE_HOST=docs.example.org; nc_office_nginx_conf 1 > "$T/conf.d/office.conf"; fi )
    sed -i -e '/listen \[::\]/d' -e "s/listen 80;/listen 127.0.0.1:$HTTP;/" -e "s/listen 443 ssl/listen 127.0.0.1:$HTTPS ssl/" -e "s#/var/log/nginx/#$T/log/#" "$T/conf.d/"*
}
cat > "$T/nginx.conf" <<NGX
pid $T/nginx.pid; error_log $T/log/error.log; daemon off; worker_processes 1;
events {}
http { access_log off; client_body_temp_path $T/tmp; proxy_temp_path $T/tmp; fastcgi_temp_path $T/tmp; uwsgi_temp_path $T/tmp; scgi_temp_path $T/tmp;
  include $T/conf.d/*.conf; }
NGX
start() {
    [ -n "$NP" ] && { kill "$NP" 2>/dev/null; wait "$NP" 2>/dev/null; }
    nginx -p "$T" -c "$T/nginx.conf" -t > "$T/nt.txt" 2>&1; t $(( $? == 0 )) "nginx -t: $1 $(tail -2 "$T/nt.txt")"
    ! grep -qi 'conflicting server name\|duplicate' "$T/nt.txt"; t $(( $? == 0 )) "$1: kein doppelter server_name/location"
    nginx -p "$T" -c "$T/nginx.conf" 2>/dev/null & NP=$!
    local i; for i in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$HTTPS") 2>/dev/null && break; sleep 0.1; done
}
req() {   # req HOST PFAD [curl-Optionen] → „Code Ziel“
    local h=$1 p=$2; shift 2
    curl --noproxy '*' -s -o "$T/body" -D "$T/head" --cacert "$T/cert.pem" --resolve "$h:$HTTPS:127.0.0.1" -w '%{http_code} %{redirect_url}' "$@" "https://$h:$HTTPS$p"
}
loc() { sed -n 's/^[Ll]ocation: //p' "$T/head" | tr -d '\r'; }

pruefen() {   # pruefen NAME
    local p q
    for p in /pad/ /sheet/ /code/ /kanban/ /drive/ /file/ /form/ /slide/ /whiteboard/ /doc/ /presentation/ /diagram/ /login/ /register/ /profile/ /contacts/ /ssoauth /teams/ /settings/ /calendar/ /poll/ /pad /admin/ /customize/vorlagen/meeting-notizen.md /features.html; do
        req docs.example.org "$p?a=1&b=%2F" >/dev/null; is "$(loc)" "https://cdocs.example.org$p?a=1&b=%2F" "$1: $p → cdocs (gleicher Pfad + Abfrage)"
    done
    is "$(req docs.example.org /ssoauth?code=x | cut -d' ' -f1)" 302 "$1: 302 (nicht 301 – der Rückweg bliebe sonst hängen)"
    req docs-sandbox.example.org '/pad/inner.html?ver=1' >/dev/null; is "$(loc)" 'https://cdocs-sandbox.example.org/pad/inner.html?ver=1' "$1: Sandbox → neue Sandbox"
    # kein offener Redirect: Ziel beginnt immer mit dem festen neuen Namen
    for p in '//evil.test/pad/' '/pad//evil.test' '/pad/%0d%0aLocation:%20https://evil.test' '/pad/@evil.test' '/%2F%2Fevil.test' '/pad/?next=https://evil.test'; do
        : > "$T/head"; req docs.example.org "$p" --path-as-is >/dev/null; q=$(loc)
        { [ -z "$q" ] || [[ "$q" == https://cdocs.example.org/* ]] || [[ "$q" == https://cloud.example.org/* ]]; } && [ "$(grep -ci '^location:' "$T/head")" -le 1 ]; t $(( $? == 0 )) "$1: kein offener Redirect für $p ($q)"
    done
    : > "$T/head"; req docs.example.org /pad/ --request-target 'https://evil.test/pad/' >/dev/null; q=$(loc)
    { [ -z "$q" ] || [[ "$q" == https://cdocs.example.org/* ]] || [[ "$q" == https://cdocs-sandbox.example.org/* ]]; }; t $(( $? == 0 )) "$1: vollständige Adresse als Anfrageziel leitet nicht nach außen ($q)"
    is "$(req docs.example.org /blob/ab/abcdef | cut -d' ' -f1)/$(cat "$T/body")" "200/BILD" "$1: alte Bild-Adresse liefert weiter (keine Weiterleitung)"
    grep -qi '^access-control-allow-origin: https://cdocs-sandbox.example.org' "$T/head"; t $(( $? == 0 )) "$1: … mit CORS für die neue Sandbox"
    is "$(req docs.example.org /blob/ab/abcdef -X POST | cut -d' ' -f1)" 403 "$1: … nur lesen"
    req cdocs.example.org /pad/ >/dev/null
    grep -i '^content-security-policy:' "$T/head" | grep -q "connect-src https://docs.example.org 'self'\|connect-src [^;]*https://docs.example.org"
    t $(( $? == 0 )) "$1: CSP der neuen Adresse erlaubt zusätzlich die alte in connect-src"
    is "$(grep -ci '^content-security-policy:' "$T/head")/$(grep -ci '^strict-transport-security:' "$T/head")" 1/1 "$1: genau eine CSP und eine HSTS-Zeile"
}

render 0; start "nach dem Umzug"; pruefen "Umzug"
is "$(req docs.example.org /)" "302 https://cdocs.example.org/" "ohne Office: / → GhostPad"
is "$(req docs.example.org /gibtsnicht | cut -d' ' -f1)" 404 "unbekannter Pfad → 404"

browser() {   # browser NAME – echtes Chromium: „#“-Teil über die Weiterleitung, Laden alter Bild-Adressen trotz CSP
    command -v node >/dev/null || { echo "  (ohne node: Browser-Prüfung übersprungen)"; return 0; }
    local nm; nm=$(npm root -g 2>/dev/null)
    [ -d "$nm/playwright" ] || { echo "  (ohne Playwright: Browser-Prüfung übersprungen)"; return 0; }
    cat > "$T/b.js" <<'JS'
const { chromium } = require('playwright');
(async () => {
  const [port] = process.argv.slice(2);
  let browser;
  try { browser = await chromium.launch({ args: ['--host-resolver-rules=MAP *.example.org 127.0.0.1:' + port, '--proxy-server=direct://', '--proxy-bypass-list=*', '--ignore-certificate-errors'] }); }
  catch (e) { console.log('SKIP ' + e.message.split('\n')[0]); return; }
  const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  const hash = '#/2/pad/edit/Ab+c-d_e/p/';
  for (const [name, from, to] of [['pad', 'https://docs.example.org/pad/?x=1' + hash, 'https://cdocs.example.org/pad/?x=1' + hash],
                                  ['sandbox', 'https://docs-sandbox.example.org/pad/inner.html' + hash, 'https://cdocs-sandbox.example.org/pad/inner.html' + hash]]) {
    await page.goto(from);
    const seen = await page.locator('#p').textContent();
    console.log(name, page.url() === to && seen === hash ? 'OK' : 'FEHLER ' + page.url() + ' ' + seen);
  }
  // Bild aus einem alten Dokument: die neue Sandbox holt es per XHR von der alten Adresse (CSP + CORS)
  await page.goto('https://cdocs-sandbox.example.org/pad/inner.html');
  const get = (u) => page.evaluate((url) => new Promise((res) => { const x = new XMLHttpRequest(); x.open('GET', url); x.onload = () => res(x.status + ' ' + x.responseText); x.onerror = () => res('blockiert'); x.send(); }), u);
  const a = await get('https://docs.example.org/blob/ab/abc'); console.log('blob', a === '200 BILD' ? 'OK' : 'FEHLER ' + a);
  console.log('fremd', (await get('https://evil.example.org/blob/ab/abc')) === 'blockiert' ? 'OK' : 'FEHLER');   // Gegenprobe: CSP wirkt
  await browser.close();
})();
JS
    NODE_PATH=$nm timeout 90 node "$T/b.js" "$HTTPS" > "$T/b.txt" 2>&1
    if grep -q '^SKIP' "$T/b.txt"; then echo "  (Chromium startet nicht, Browser-Prüfung übersprungen: $(head -1 "$T/b.txt"))"; return 0; fi
    local n; for n in pad sandbox blob fremd; do grep -q "^$n OK" "$T/b.txt"; t $(( $? == 0 )) "Chromium $1: $n $(head -c 900 "$T/b.txt")"; done
}
browser "ohne Office"

render 1; start "Collabora auf docs."; pruefen "Office"
is "$(req docs.example.org /)" "302 https://cloud.example.org/apps/files/" "mit Office: / → GhostCloud"
for p in /browser/x.js /hosting/discovery /cool/abc; do
    req docs.example.org "$p" >/dev/null; is "$(cat "$T/body")" "collabora $p" "mit Office: $p → Collabora"
done
is "$(req docs.example.org /browser/dist/admin/admin.html | cut -d' ' -f1)" 404 "Collabora-Verwaltung bleibt gesperrt"
browser "mit Office"

echo; [ "$FAILN" = 0 ] && echo "docs_nginx_test: $PASS ok, 0 Fehler" || { echo "docs_nginx_test: $PASS ok, $FAILN Fehler"; exit 1; }
