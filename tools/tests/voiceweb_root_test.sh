#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für 🎙 GhostVoice Web auf dem Root-Server (Block „gn-voiceweb“, Modul 74) – nur Attrappen in einem Wegwerf-Ordner:
# systemctl/useradd/nginx/certbot/apachectl sind Platzhalter, nichts unter /etc oder /var. Der eingespielte Dienst startet echt,
# aber nur auf 127.0.0.1 (ohne Sprachserver, ohne Webseite). Am Ende laufen die Node-Tests der Brücke (Attrappe statt mumble-server).
#  1. install: Code ohne Tests, root-eigen; Einstellungen 0640 mit zufälligen, verschiedenen Schlüsseln; Webseite (PHP-FPM-Pool + web.env);
#     Client-Zertifikat; Mumble-Auto-Sperre; Apache-Mikrofon nur für community.php; gehärtete Unit; nginx (ohne/mit Zertifikat); Dienst antwortet
#  2. update (idempotent, Schlüssel bleiben, kein Neustart ohne Änderung, fehlerhafter Code nie), --mumble= (zweiter Host), remove
#  3. Einbindung: Befehl, Hilfe, Vervollständigung, Optionen, Sperre, update, check, Apache-Vorlage (04-web), keine Firewall-Änderung
# Aufruf: bash tools/tests/voiceweb_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/74-voiceweb.sh"
T=$(mktemp -d); SVC_PID=''
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
trap '[ -n "$SVC_PID" ] && kill "$SVC_PID" 2>/dev/null; rm -rf "${T:?}"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 74)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 74"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 74 $(head -c 300 "$T/sc")"; fi

# ---- Block herauslösen, Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
VW_DIR=$T/opt/voiceweb; VW_DATA=$T/var/voiceweb; VW_SRC=$REPO/server/voiceweb; VW_NGINX_DIR=$T/nginx; VW_LE_LIVE=$T/le; VW_UNIT_DIR=$T/systemd
VW_APACHE_CONF=$T/apache-security.conf; VW_POOL=$T/pool.conf; MUMBLE_INI=$T/mumble.ini
mkdir -p "$T/opt" "$VW_UNIT_DIR" "$T/web"
VW_PORT=$(node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})')
eval "$(root_func save_kv)"
eval "$(root_block voice)"      # kv_upsert, mumble_ini_set, mumble_ini_path (Block gn-voice)
eval "$(root_block voiceweb)"
eval "$(root_func apache_conf_umbauen)"
declare -F vw_install vw_update vw_status vw_remove vw_env_write vw_web_env vw_mumble_ini vw_apache_migrate vw_unit vw_nginx vw_cert cmd_voice vw_check >/dev/null; t $(( $? == 0 )) "gn-voiceweb-Block gefunden (Funktionen vorhanden)"
( unset VW_PORT VW_DIR VW_DATA VW_ENV VW_NGINX_DIR VW_LE_LIVE VW_APACHE_CONF VW_UNIT_DIR; CONF_DIR=/etc/ghostnode; eval "$(root_block voiceweb)"
  [ "$VW_PORT" = 18105 ] && [ "$VW_DIR" = /opt/ghostnode/voiceweb ] && [ "$VW_DATA" = /var/lib/ghostnode-voiceweb ] && [ "$VW_ENV" = /etc/ghostnode/voiceweb.env ] \
  && [ "$VW_UNIT" = ghostnode-voiceweb ] && [ "$VW_USER" = gn-voiceweb ] && [ "$VW_APACHE_CONF" = /etc/apache2/conf-available/ghostnode-security.conf ] ); t $(( $? == 0 )) "Vorgaben: Port 18105, /opt/ghostnode/voiceweb, /etc/ghostnode/voiceweb.env, Dienst ghostnode-voiceweb (Benutzer gn-voiceweb)"
root_src | grep -oE '\b18105\b' | wc -l > "$T/pc"; [ "$(cat "$T/pc")" -ge 1 ] && ! root_src | grep -v '74-voiceweb\|VW_PORT\|voiceweb' | grep -qE '\b18105\b'; t $(( $? == 0 )) "Port 18105 nur vom Sprachraum benutzt"
VW_ENV=$CONF_DIR/voiceweb.env
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }; chgrp() { :; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; install_node() { echo "install_node" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; return 1; }
need_port() { echo "need_port $*" >> "$LOG"; }; ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
APACHE_OK=1; apachectl() { echo "apachectl $*" >> "$LOG"; [ "$APACHE_OK" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; return 1; }
DNS=0; dns_ok() { [ "$DNS" = 1 ]; }; public_ip() { echo 203.0.113.7; }
want() { return 0; }; php_ver() { echo 8.3; }
curl() { echo "curl $*" >> "$LOG"; command curl "$@"; }
sleep() { :; }
HAS_SYSTEMD=1; APP_USER=ghostnode; DOMAIN=example.org; VOICE_HOST=voice.example.org; WEB_DIR=$T/web; ARGS=(); NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx; PTERO=0
touch "$WEB_DIR/api.php"
printf '[www]\nuser = ghostnode\nenv[GN_VOICE_HOST] = "voice.example.org"\n' > "$VW_POOL"
printf "GN_DB='x'\n" > "$CONF_DIR/web.env"
printf 'port=64738\nusers=100\n' > "$MUMBLE_INI"
printf 'ServerTokens Prod\n# Kamera nur auf alter18.php\n<If "%%{REQUEST_URI} == '"'"'/alter18.php'"'"'">\nHeader always set Permissions-Policy "camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"\n</If>\n<Else>\nHeader always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"\n</Else>\nProtocols http/1.1\n' > "$VW_APACHE_CONF"

# ---- 1. install
( vw_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
[ -f "$VW_DIR/app.js" ] && [ -f "$VW_DIR/lib/bridge.js" ] && [ -f "$VW_DIR/lib/mumble.js" ] && [ ! -e "$VW_DIR/test" ]; t $(( $? == 0 )) "Code eingespielt, ohne Tests"
is "$(find "$VW_DIR" -perm /022 | wc -l | tr -d ' ')" "0" "Code für Gruppe/andere nicht schreibbar"
! grep -rqE "require\(['\"](ws|express|socket\.io|mumble|node-datachannel)" "$VW_DIR"; t $(( $? == 0 )) "nur eingebaute Node-Module (keine Fremdbibliothek, nichts herunterzuladen)"
E=$VW_ENV
is "$(stat -c %a "$E")" "640" "Einstellungen 0640"
has "$LOG" "^chown root:root $E\$"; t $(( $? == 0 )) "Einstellungen gehören root:root"
has "$E" "^HOST='127\.0\.0\.1'\$" && has "$E" "^PORT='$VW_PORT'\$"; t $(( $? == 0 )) "Dienst lauscht nur auf 127.0.0.1"
has "$E" "^VOICEWEB_PUBLIC_HOST='voiceweb\.example\.org'\$" && has "$E" "^VOICEWEB_ORIGINS='https://example\.org,https://www\.example\.org'\$"; t $(( $? == 0 )) "eigene Subdomain voiceweb.<domain>, Herkunft nur die Webseite"
has "$E" "^VOICEWEB_SITE_URL='http://example\.org/api\.php'\$" && has "$E" "^VOICEWEB_SITE_CONNECT='127\.0\.0\.1:80'\$"; t $(( $? == 0 )) "Webseite auf demselben Server: lokal verbinden (ohne Zertifikat http)"
has "$E" "^VOICEWEB_MUMBLE_ADDR='127\.0\.0\.1:64738'\$" && has "$E" "^VOICEWEB_MUMBLE_NAME='voice\.example\.org'\$"; t $(( $? == 0 )) "Sprachserver: jetziger Server (127.0.0.1:64738), Zertifikat gegen voice.<domain>"
TS=$(vw_val "$E" VOICEWEB_TOKEN_SECRET); RS=$(vw_val "$E" VOICEWEB_REDEEM_SECRET)
[ "${#TS}" -ge 43 ] && [ "${#RS}" -ge 43 ] && [ "$TS" != "$RS" ]; t $(( $? == 0 )) "zwei zufällige, verschiedene Schlüssel (≥ 43 Zeichen)"
! grep -qF "$TS" "$T/screen.txt" "$OUT" "$LOG" && ! grep -qF "$RS" "$T/screen.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Schlüssel weder auf dem Bildschirm noch in Befehlszeilen"
has "$VW_POOL" "^env\[GN_VOICEWEB_URL\] = \"wss://voiceweb\.example\.org/ws\"\$" && grep -qF "env[GN_VOICEWEB_TOKEN_SECRET] = \"$TS\"" "$VW_POOL" && grep -qF "env[GN_VOICEWEB_REDEEM_SECRET] = \"$RS\"" "$VW_POOL" && has "$VW_POOL" '^env\[GN_VOICE_HOST\]'; t $(( $? == 0 )) "Webseite: PHP-FPM-Pool kennt Adresse + dieselben Schlüssel (Rest unverändert)"
grep -qF "GN_VOICEWEB_TOKEN_SECRET='$TS'" "$CONF_DIR/web.env" && has "$CONF_DIR/web.env" "^GN_DB='x'\$"; t $(( $? == 0 )) "Webseite: web.env ergänzt"
has "$LOG" '^svc reload php8\.3-fpm$'; t $(( $? == 0 )) "PHP-FPM neu geladen"
if command -v openssl >/dev/null 2>&1; then
    [ -s "$VW_DATA/client.key" ] && [ -s "$VW_DATA/client.crt" ] && is "$(stat -c %a "$VW_DATA/client.key")" "600" "Client-Zertifikat der Brücke: Schlüssel 0600"
    openssl x509 -in "$VW_DATA/client.crt" -noout -subject 2>/dev/null | grep -q 'GhostVoice Web'; t $(( $? == 0 )) "Client-Zertifikat: CN GhostVoice Web"
    has "$LOG" "^chown gn-voiceweb:gn-voiceweb $VW_DATA/client\.key $VW_DATA/client\.crt\$"; t $(( $? == 0 )) "Client-Zertifikat gehört dem Dienst"
fi
has "$E" "^VOICEWEB_CERT='$VW_DATA/client\.crt'\$" && has "$E" "^VOICEWEB_KEY='$VW_DATA/client\.key'\$"; t $(( $? == 0 )) "Einstellungen zeigen auf das Client-Zertifikat"
has "$MUMBLE_INI" '^autobanSuccessfulConnections=false$' && has "$MUMBLE_INI" '^port=64738$' && has "$LOG" '^svc restart mumble-server$'; t $(( $? == 0 )) "Mumble: erfolgreiche Verbindungen der Brücke lösen keine Auto-Sperre aus (einmal neu gestartet)"
# Apache: Mikrofon NUR community.php, Kamera-Ausnahme bleibt
grep -qx "<ElseIf \"%{REQUEST_URI} == '/community.php'\">" "$VW_APACHE_CONF" && grep -qxF 'Header always set Permissions-Policy "camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()"' "$VW_APACHE_CONF" \
  && has "$VW_APACHE_CONF" 'camera=\(self\)' && grep -qxF 'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"' "$VW_APACHE_CONF" \
  && [ "$(grep -c 'microphone=(self)' "$VW_APACHE_CONF")" = 1 ] && has "$LOG" '^svc reload apache2$'; t $(( $? == 0 )) "Apache: Mikrofon nur für community.php (ElseIf), Kamera nur alter18.php, sonst gesperrt"
awk '/^<If/{a=NR} /^<ElseIf/{b=NR} /^<Else>/{c=NR} END{exit !(a<b && b<c)}' "$VW_APACHE_CONF"; t $(( $? == 0 )) "Apache: Reihenfolge If → ElseIf → Else"
# Unit
U=$VW_UNIT_DIR/ghostnode-voiceweb.service
has "$U" '^User=gn-voiceweb$' && has "$U" "^ExecStart=/usr/bin/node --disallow-code-generation-from-strings $VW_DIR/app\.js\$" && has "$U" "^EnvironmentFile=$E\$" \
  && has "$U" '^NoNewPrivileges=true$' && has "$U" '^ProtectSystem=strict$' && has "$U" "^ReadWritePaths=$VW_DATA\$" && has "$U" '^CapabilityBoundingSet=$' \
  && has "$U" '^SystemCallFilter=@system-service$' && has "$U" '^RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX$' && has "$U" '^MemoryMax=' && has "$U" '^PrivateTmp=true$' \
  && ! has "$U" 'MemoryDenyWriteExecute'; t $(( $? == 0 )) "Unit: eigener Benutzer, gehärtet (nur Daten-Ordner schreibbar, keine Rechte, Systemaufrufe gefiltert, Node ohne eval)"
! grep -qF "$TS" "$U" && ! grep -qF "$RS" "$U"; t $(( $? == 0 )) "Unit ohne Schlüssel"
has "$LOG" '^svc_user gn-voiceweb$' && has "$LOG" "^need_port $VW_PORT node\$" && has "$LOG" '^svc enable ghostnode-voiceweb$' && has "$LOG" '^svc restart ghostnode-voiceweb$'; t $(( $? == 0 )) "Benutzer, Port, Dienst an"
has "$OUT" 'WARN nginx: voiceweb\.example\.org noch ohne Zertifikat'; t $(( $? == 0 )) "ohne Zertifikat: Warnung"
has "$OUT" 'WARN voiceweb\.example\.org zeigt \(noch\) nicht auf diesen Server – DNS: A-Eintrag „voiceweb“ → 203\.0\.113\.7' && ! has "$LOG" '^certbot'; t $(( $? == 0 )) "Zertifikat erst, wenn DNS stimmt (kein certbot)"
grep -q 'A-Eintrag „voiceweb“' "$T/screen.txt" && grep -q 'community.php' "$T/screen.txt" && grep -q -- '--mumble=voice.example.org:64738' "$T/screen.txt"; t $(( $? == 0 )) "Hinweise: DNS, Test-Seite, späterer Umzug des Sprachservers"

# ---- nginx
NG=$VW_NGINX_DIR/sites-available/ghostnode-voiceweb.conf
[ -L "$VW_NGINX_DIR/sites-enabled/ghostnode-voiceweb.conf" ] && has "$NG" 'location / \{ return 503; \}' && ! has "$NG" 'proxy_pass' && ! has "$NG" 'listen 443'; t $(( $? == 0 )) "nginx ohne Zertifikat: nur ACME + 503, nichts unverschlüsselt weiterleiten"
mkdir -p "$VW_LE_LIVE/voiceweb.example.org"; echo x > "$VW_LE_LIVE/voiceweb.example.org/fullchain.pem"; echo x > "$VW_LE_LIVE/voiceweb.example.org/privkey.pem"
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
: > "$OUT"; ( vw_nginx ) >/dev/null 2>&1
has "$NG" 'listen 443 ssl;' && has "$NG" "ssl_certificate $VW_LE_LIVE/voiceweb\.example\.org/fullchain\.pem;" && has "$NG" 'Strict-Transport-Security "max-age=31536000; includeSubDomains" always' \
  && has "$NG" 'return 301 https://\$host\$request_uri' && has "$NG" 'location = /ws \{' && has "$NG" "proxy_pass http://127\.0\.0\.1:$VW_PORT;" \
  && has "$NG" 'proxy_set_header Upgrade \$http_upgrade;' && has "$NG" 'proxy_set_header Connection "upgrade";' && has "$NG" 'proxy_set_header X-Real-IP \$remote_addr;' \
  && has "$NG" '^limit_req_zone \$binary_remote_addr zone=gnvoiceweb:10m rate=20r/m;' && has "$NG" 'limit_req zone=gnvoiceweb burst=10 nodelay;' && has "$NG" 'limit_conn gnvoicewebc 8;' \
  && has "$NG" 'location / \{ return 404; \}' && ! has "$NG" '/health'; t $(( $? == 0 )) "nginx mit Zertifikat: HTTPS, HSTS, nur /ws (WebSocket), Bremse je Adresse, /health nie von außen"
has "$OUT" 'OK nginx: wss://voiceweb\.example\.org/ws'; t $(( $? == 0 )) "nginx geprüft und neu geladen"
cp "$NG" "$T/ng.good"; NGINX_OK=0; : > "$OUT"; ( vw_nginx ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && cmp -s "$NG" "$T/ng.good" && has "$OUT" 'DIE nginx-Konfiguration für voiceweb\.example\.org fehlerhaft – zurückgenommen'; t $(( $? == 0 )) "nginx -t schlägt fehl → alte Konfiguration zurück"
NGINX_OK=1
DNS=1; : > "$LOG"; : > "$OUT"; mv "$VW_LE_LIVE/voiceweb.example.org" "$T/le.bak"; ( vw_cert ) >/dev/null 2>&1
has "$LOG" "^certbot certonly --webroot -w /var/www/letsencrypt .*--cert-name voiceweb\.example\.org -d voiceweb\.example\.org" && has "$OUT" 'WARN Zertifikat für voiceweb\.example\.org nicht erhalten'; t $(( $? == 0 )) "DNS stimmt: certbot (Webroot), Fehler nur als Warnung"
mv "$T/le.bak" "$VW_LE_LIVE/voiceweb.example.org"; DNS=0

# ---- der eingespielte Dienst startet mit genau dieser Datei (ohne Webseite, ohne Sprachserver)
( set -a; . "$E"; set +a; exec node --disallow-code-generation-from-strings "$VW_DIR/app.js" ) > "$T/svc.log" 2>&1 & SVC_PID=$!
for _ in $(seq 1 50); do vw_health && break; command sleep 0.1; done
vw_health; t $(( $? == 0 )) "Dienst antwortet auf 127.0.0.1:$VW_PORT/health"
R=$(command curl -s "http://127.0.0.1:$VW_PORT/health"); [[ "$R" == *'"ok":true'* && "$R" == *'"sessions":0'* ]]; t $(( $? == 0 )) "health: ok, 0 Sitzungen"
is "$(command curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$VW_PORT/")" "404" "alles außer /health und /ws: 404"
is "$(command curl -s -o /dev/null -w '%{http_code}' -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' -H 'Origin: https://evil.example' "http://127.0.0.1:$VW_PORT/ws")" "403" "WebSocket von fremder Herkunft → 403"
! grep -qF "$TS" "$T/svc.log" && ! grep -qF "$RS" "$T/svc.log" && grep -q 'GhostVoice Web auf 127.0.0.1' "$T/svc.log"; t $(( $? == 0 )) "Dienst-Protokoll ohne Schlüssel"
kill "$SVC_PID" 2>/dev/null; wait "$SVC_PID" 2>/dev/null; SVC_PID=''
( set -a; . "$E"; set +a; VOICEWEB_REDEEM_SECRET=$VOICEWEB_TOKEN_SECRET; exec node "$VW_DIR/app.js" ) > "$T/svc2.log" 2>&1; rc=$?
is "$rc" "78" "gleiche Schlüssel → Dienst startet nicht (Exit 78, kein Neustart-Kreis)"

# ---- 2. update: idempotent, Schlüssel bleiben, neuer Code → Neustart, fehlerhafter Code nie
: > "$LOG"; : > "$OUT"; ( vw_update ) >/dev/null 2>&1; is "$?" "0" "update läuft durch"
! has "$LOG" '^svc restart ghostnode-voiceweb' && has "$OUT" '^OK unverändert$' && ! has "$LOG" '^svc restart mumble-server' && ! has "$LOG" '^svc reload apache2' && ! has "$LOG" '^svc reload php'; t $(( $? == 0 )) "update ohne Änderung: kein Neustart (Dienst, Mumble, Apache, PHP)"
is "$(vw_val "$E" VOICEWEB_TOKEN_SECRET)/$(vw_val "$E" VOICEWEB_REDEEM_SECRET)" "$TS/$RS" "Schlüssel bleiben bei update"
SRC2=$T/src2; cp -R "$VW_SRC" "$SRC2"; echo "// neu" >> "$SRC2/lib/bridge.js"; : > "$LOG"
( VW_SRC=$SRC2; vw_update ) >/dev/null 2>&1
has "$LOG" '^svc restart ghostnode-voiceweb$' && grep -q '^// neu$' "$VW_DIR/lib/bridge.js"; t $(( $? == 0 )) "update mit neuem Code: eingespielt und neu gestartet"
echo "das ist ( kein js" > "$SRC2/lib/bridge.js"; : > "$LOG"; : > "$OUT"
( VW_SRC=$SRC2; vw_update ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && grep -q '^// neu$' "$VW_DIR/lib/bridge.js" && ! has "$LOG" '^svc restart' && has "$OUT" 'WARN Sprachraum \(Web\): Code fehlerhaft'; t $(( $? == 0 )) "fehlerhafter Code wird nicht eingespielt"
sed -i "s/^VOICEWEB_REDEEM_SECRET='.*'\$/VOICEWEB_REDEEM_SECRET='$TS'/" "$E"; ( vw_env_write ) >/dev/null 2>&1
R2=$(vw_val "$E" VOICEWEB_REDEEM_SECRET); [ "$R2" != "$TS" ] && [ "${#R2}" -ge 43 ]; t $(( $? == 0 )) "Einlöse-Schlüssel gleich dem Token-Schlüssel → neu gewürfelt"
sed -i "s/^VOICEWEB_TOKEN_SECRET='.*'\$/VOICEWEB_TOKEN_SECRET='kurz'/" "$E"; ( vw_env_write ) >/dev/null 2>&1
[ "$(vw_val "$E" VOICEWEB_TOKEN_SECRET)" != kurz ]; t $(( $? == 0 )) "ungültiger Schlüssel → neu gewürfelt"
# Umzug: Sprachserver auf zweitem Host (Ziel-Adresse als Einstellung, bleibt bei update)
: > "$LOG"; ( ARGS=(web install --mumble=voice2.example.org:64738 --mumble-name=voice2.example.org); vw_env_write ) >/dev/null 2>&1
has "$E" "^VOICEWEB_MUMBLE_ADDR='voice2\.example\.org:64738'\$" && has "$E" "^VOICEWEB_MUMBLE_NAME='voice2\.example\.org'\$"; t $(( $? == 0 )) "--mumble= / --mumble-name=: Ziel-Adresse gespeichert"
( ARGS=(); vw_env_write ) >/dev/null 2>&1; has "$E" "^VOICEWEB_MUMBLE_ADDR='voice2\.example\.org:64738'\$"; t $(( $? == 0 )) "Ziel-Adresse bleibt bei update"
printf 'port=64738\n' > "$MUMBLE_INI"; : > "$LOG"; ( vw_mumble_ini ) >/dev/null 2>&1
! has "$MUMBLE_INI" autoban && ! has "$LOG" 'mumble-server'; t $(( $? == 0 )) "Sprachserver auf anderem Host: lokale murmur.ini bleibt unberührt"
: > "$OUT"; ( ARGS=(--mumble='a b:1;id'); vw_env_write ) >/dev/null 2>&1; has "$OUT" '^DIE Ungültige Ziel-Adresse'; t $(( $? == 0 )) "ungültige Ziel-Adresse abgelehnt"
: > "$OUT"; ( ARGS=(--host='x;rm -rf /'); vw_host ) >/dev/null 2>&1; has "$OUT" '^DIE Ungültige Adresse'; t $(( $? == 0 )) "ungültige --host= abgelehnt"
( ARGS=(--mumble=127.0.0.1:64738); vw_env_write ) >/dev/null 2>&1

# ---- Apache-Varianten
printf 'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"\n' > "$VW_APACHE_CONF"; : > "$LOG"
( vw_apache_migrate ) >/dev/null 2>&1
awk '/^<If .*alter18/{a=NR} /^<ElseIf .*community/{b=NR} /^<Else>/{c=NR} END{exit !(a && a<b && b<c)}' "$VW_APACHE_CONF" && has "$VW_APACHE_CONF" 'camera=\(self\)' && has "$VW_APACHE_CONF" 'microphone=\(self\)'; t $(( $? == 0 )) "Apache (alte einzelne Zeile): vollständiger Aufbau Kamera/Mikrofon/gesperrt"
cp "$VW_APACHE_CONF" "$T/a1"; : > "$LOG"; ( vw_apache_migrate ) >/dev/null 2>&1; cmp -s "$VW_APACHE_CONF" "$T/a1" && ! has "$LOG" 'apachectl'; t $(( $? == 0 )) "Apache: zweiter Lauf ändert nichts"
printf 'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"\n' > "$VW_APACHE_CONF"; cp "$VW_APACHE_CONF" "$T/a2"; APACHE_OK=0; : > "$OUT"
( vw_apache_migrate ) >/dev/null 2>&1; cmp -s "$VW_APACHE_CONF" "$T/a2" && has "$OUT" 'WARN Apache: Mikrofon-Freigabe nicht übernommen'; t $(( $? == 0 )) "Apache: configtest schlägt fehl → alter Stand zurück"
APACHE_OK=1
for kaputt in 'awk() { return 1; }' 'awk() { return 0; }' 'cp() { return 1; }'; do
    : > "$OUT"; ( eval "$kaputt"; vw_apache_migrate ) >/dev/null 2>&1; rc=$?
    [ "$rc" != 0 ] && cmp -s "$VW_APACHE_CONF" "$T/a2" && ! has "$OUT" '^OK ' && has "$OUT" '^WARN Apache'; t $(( $? == 0 )) "Apache: Schreibfehler ($kaputt) → alter Stand, keine OK-Meldung"
done
APACHE_OK=1; printf 'ServerTokens Prod\n' > "$VW_APACHE_CONF"; cp "$VW_APACHE_CONF" "$T/a3"; : > "$LOG"
( vw_apache_migrate ) >/dev/null 2>&1; cmp -s "$VW_APACHE_CONF" "$T/a3" && ! has "$LOG" apachectl; t $(( $? == 0 )) "Apache ohne Permissions-Policy: unverändert (die Webseite setzt den Kopf selbst)"

# ---- status, check, remove, Befehl
: > "$OUT"; ( vw_status ) >/dev/null 2>&1; has "$OUT" 'OK Adresse für den Browser: wss://voiceweb\.example\.org/ws' && has "$OUT" 'OK Sprachserver: 127\.0\.0\.1:64738'; t $(( $? == 0 )) "status: Adresse und Sprachserver"
: > "$OUT"; ACTIVE=0; ( vw_check ) >/dev/null 2>&1; has "$OUT" '^FAIL Sprachraum im Browser'; t $(( $? == 0 )) "check: Dienst aus → Fehler"; ACTIVE=1
: > "$OUT"; ( ARGS=(quatsch); cmd_voice ) >/dev/null 2>&1; has "$OUT" '^DIE Aufruf: ghostnode voice web'; t $(( $? == 0 )) "ghostnode voice (ohne web) → Aufruf-Hinweis"
: > "$OUT"; ( ARGS=(web quatsch); cmd_voice ) >/dev/null 2>&1; has "$OUT" '^DIE Aufruf: ghostnode voice web'; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
: > "$OUT"; ( ARGS=(web status --quatsch); cmd_voice ) >/dev/null 2>&1; has "$OUT" '^DIE Unbekannte Option: --quatsch'; t $(( $? == 0 )) "unbekannte Option abgelehnt"
: > "$OUT"; ( ARGS=(web); cmd_voice ) >/dev/null 2>&1; has "$OUT" '^STEP 🎙 Sprachraum im Browser'; t $(( $? == 0 )) "voice web = status"
: > "$OUT"; : > "$LOG"; ( vw_remove ) >/dev/null 2>&1
[ ! -e "$VW_DIR" ] && [ ! -e "$NG" ] && [ ! -e "$VW_NGINX_DIR/sites-enabled/ghostnode-voiceweb.conf" ] && [ ! -e "$E" ] && [ ! -e "$U" ] && ! has "$VW_POOL" GN_VOICEWEB && ! has "$CONF_DIR/web.env" GN_VOICEWEB \
  && has "$VW_POOL" '^env\[GN_VOICE_HOST\]'; t $(( $? == 0 )) "remove: Dienst, Code, vhost, Schlüssel und Werte der Webseite weg (Voice-Werte bleiben)"
if command -v openssl >/dev/null 2>&1; then [ -s "$VW_DATA/client.key" ]; t $(( $? == 0 )) "remove: Client-Zertifikat bleibt"; fi
( VW_DIR=$T/falsch; vw_remove ) >/dev/null 2>&1; has "$OUT" 'DIE Ordner unklar'; t $(( $? == 0 )) "remove löscht nur den eigenen Ordner"

# ---- 3. Einbindung
EN="$REPO/server/ghostnode-root.sh"
grep -q '^gn_modul_ok 74-voiceweb.sh && \. "\$GN_MOD_DIR/74-voiceweb.sh"   # gn-voiceweb' "$EN"; t $(( $? == 0 )) "Modul 74 wird geladen"
grep -q '^    voice|ghostvoice) \[ -f "\$CONF" \] || die .*want voice || die .*cmd_voice ;;' "$EN"; t $(( $? == 0 )) "Befehls-Verteilung: nur eingerichtet und mit Voice"
grep -q '^  voice web \[status|install|update|remove\]' "$EN" && grep -q -- '--mumble=HOST:PORT' "$EN"; t $(( $? == 0 )) "Hilfe nennt voice web und die Ziel-Adresse"
grep -q ' sshkey voice loginip ' "$EN" && grep -q '\[ "\$prev" = voice \] && \[ "\$COMP_CWORD" -eq 2 \]' "$EN" && grep -q 'compgen -W "status install update remove --host= --mumble= --mumble-name="' "$EN"; t $(( $? == 0 )) "Tab-Vervollständigung (Befehl, web, Unterbefehle, Optionen)"
grep -q 'case "\$CMD" in voice|ghostvoice) continue ;; esac' "$EN"; t $(( $? == 0 )) "Optionen (--host=, --mumble=, --mumble-name=) werden durchgereicht"
grep -q 'want voice && vw_installed && { vw_update || warn' "$EN"; t $(( $? == 0 )) "ghostnode update aktualisiert den Sprachraum (nur wenn eingerichtet)"
grep -q 'voice|ghostvoice) case "\$sub:\${ARGS\[1\]:-status}" in web:status) return 0' "$REPO/server/lib/30-sperre.sh"; t $(( $? == 0 )) "Sperre: nur „voice web status“ ohne globale Sperre"
grep -q 'vw_check' "$REPO/server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check ruft vw_check"
grep -qx "<ElseIf \"%{REQUEST_URI} == '/community.php'\">" "$REPO/server/module/04-web.sh" && grep -q 'camera=(self)' "$REPO/server/module/04-web.sh"; t $(( $? == 0 )) "neue Einrichtungen (setup_web): Mikrofon nur community.php, Kamera nur alter18.php"
! root_block voiceweb | grep -v '^ *#' | grep -qE 'ufw |iptables|fw_|0\.0\.0\.0|curl [^|]*-k'; t $(( $? == 0 )) "keine Firewall-Änderung (nur 443 über nginx), kein 0.0.0.0, keine abgeschaltete Zertifikatsprüfung"
grep -q 'ghostnode voice web' "$REPO/server/ROOTSERVER.md" && grep -q 'ghostnode-voiceweb' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md beschreibt den Sprachraum im Browser"
grep -qi 'GhostVoice Web' "$REPO/docs/third-party.md"; t $(( $? == 0 )) "docs/third-party.md: GhostVoice Web (keine Fremdbibliotheken) eingetragen"
C="$T/repo"; mkdir -p "$C/server"; cp -r "$REPO/server/." "$C/server/"; chmod -R go-w "$C/server"
out=$(bash "$C/server/ghostnode-root.sh" help 2>&1); echo "$out" | grep -q 'voice web \[status'; t $(( $? == 0 )) "ghostnode help zeigt voice web"

# ---- Node-Tests der Brücke (Token, Protokoll, Ende zu Ende mit Schein-mumble-server)
( cd "$REPO/server/voiceweb" && node --test test/*.test.js ) > "$T/node.log" 2>&1; rc=$?
t $(( rc == 0 )) "Brücke: node --test ($(grep -E '^# (pass|fail)' "$T/node.log" | tr '\n' ' '))"

echo "voiceweb_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
