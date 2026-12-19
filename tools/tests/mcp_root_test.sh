#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die MCP-Rolle in server/ghostnode-root.sh (Block „gn-mcp“) – nur mit Mocks:
# systemctl/useradd/nginx/certbot sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner. Der eingespielte Dienst läuft echt,
# aber nur auf 127.0.0.1 mit einem lokalen bare-Repo – kein Netz, kein /etc, kein GitHub.
# Aufruf: bash tools/tests/mcp_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); SVC_PID=''
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
trap '[ -n "$SVC_PID" ] && kill "$SVC_PID" 2>/dev/null; rm -rf "${T:?}"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen, Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
MCP_DIR=$T/opt/mcpvault; MCP_DATA=$T/var/mcp; MCP_SRC=$HERE/../../server/mcpvault; MCP_NGINX_DIR=$T/nginx; MCP_LE_LIVE=$T/le; mkdir -p "$T/opt"
MCP_PORT=$(node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})')
MCP_REPO=$T/remote.git
eval "$(root_func save_kv)"
eval "$(sed -n '/^IG_GITHUB_HOSTKEYS=(/,/^)/p' "$RSRC")"
eval "$(root_block mcp)"
declare -F mcp_install mcp_update mcp_status mcp_token mcp_remove mcp_env_write mcp_deploykey mcp_nginx mcp_cert cmd_mcp >/dev/null; t $(( $? == 0 )) "gn-mcp-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; install_node() { echo "install_node" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }
need_port() { echo "need_port $*" >> "$LOG"; }; is_active() { return 0; }
write_unit() { echo "write_unit $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; return 1; }
DNS=0; dns_ok() { [ "$DNS" = 1 ]; }; public_ip() { echo 203.0.113.7; }
curl() { echo "curl $*" >> "$LOG"; command curl "$@"; }   # echt (nur 127.0.0.1), Befehlszeilen werden mitgeschrieben
sleep() { :; }
if ! command -v ssh-keygen >/dev/null 2>&1; then   # Container ohne OpenSSH: Platzhalter, der dieselben Dateien anlegt
    ssh-keygen() { local f='' a prev=''; for a in "$@"; do [ "$prev" = -f ] && f=$a; prev=$a; done
        case " $* " in *" -lf "*) echo "256 SHA256:testfingerabdruck x (ED25519)"; return 0 ;; esac
        printf -- '-----BEGIN OPENSSH PRIVATE KEY-----\n%s\n-----END OPENSSH PRIVATE KEY-----\n' "$(head -c 48 /dev/urandom | base64 -w0)" > "$f"
        printf 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5%s ghostnode-mcp-test\n' "$(head -c 32 /dev/urandom | base64 -w0 | tr -d '=+/')" > "$f.pub"; }
fi
HAS_SYSTEMD=1; APP_USER=ghostnode; DOMAIN=example.org; ARGS=(); NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx
git init -q --bare -b main "$MCP_REPO"

# ---- install
( mcp_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
[ -f "$MCP_DIR/app.js" ] && [ -f "$MCP_DIR/lib/mcp.js" ] && [ -f "$MCP_DIR/lib/vault.js" ] && [ ! -e "$MCP_DIR/test" ]; t $(( $? == 0 )) "Code eingespielt, ohne Tests"
is "$(find "$MCP_DIR" -perm /022 | wc -l | tr -d ' ')" "0" "Code für Gruppe/andere nicht schreibbar"
E=$CONF_DIR/mcp.env; W=$CONF_DIR/mcp-web.env
is "$(stat -c %a "$E")/$(stat -c %a "$W")/$(stat -c %a "$MCP_DATA")/$(stat -c %a "$MCP_DATA/ssh")" "600/640/700/700" "Rechte: Einstellungen 0600, Schlüssel der Zentrale 0640, Daten 0700"
has "$LOG" "^chown root:ghostnode $W\$"; t $(( $? == 0 )) "Schlüssel der Zentrale gehört root:Web-Benutzer"
has "$LOG" "^write_unit ghostnode-mcp .* $MCP_DIR app.js $E gn-mcp $MCP_DATA\$" && has "$LOG" '^svc_user gn-mcp$' && has "$LOG" "^need_port $MCP_PORT node\$" && has "$LOG" '^svc enable ghostnode-mcp$'; t $(( $? == 0 )) "Unit: eigener Benutzer gn-mcp, schreibbar nur der Datenordner, Dienst an"
has "$E" "^HOST='127\.0\.0\.1'\$" && has "$E" "^PORT='$MCP_PORT'\$"; t $(( $? == 0 )) "Dienst lauscht nur auf 127.0.0.1"
has "$E" "^MCPVAULT_PUBLIC_URL='https://mcp\.example\.org'\$" && has "$E" "^MCPVAULT_AUTHOR_EMAIL='mcp@example\.org'\$" && has "$E" "^MCPVAULT_PROTECTED='00-Core'\$" && has "$E" "^MCPVAULT_BRANCH='main'\$"; t $(( $? == 0 )) "Adresse, Commit-Autor, geschützter Bereich, Zweig"
K=$(sed -n "s/^GN_MCP_ADMIN_KEY='\(.*\)'\$/\1/p" "$W")
[ "${#K}" -ge 60 ] && has "$E" "^MCPVAULT_ADMIN_KEY_SHA256='$(printf '%s' "$K" | sha256sum | cut -d' ' -f1)'\$" && ! grep -qF "$K" "$E"; t $(( $? == 0 )) "Verwaltungsschlüssel: im Dienst nur der SHA-256"
has "$W" "^GN_MCP_URL='http://127\.0\.0\.1:$MCP_PORT'\$"; t $(( $? == 0 )) "Adresse für die Zentrale (nur 127.0.0.1)"
! grep -qF "$K" "$T/screen.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Verwaltungsschlüssel weder auf dem Bildschirm noch in Befehlszeilen"
KEY=$MCP_DATA/ssh/deploy_key
[ -s "$KEY" ] && [ -s "$KEY.pub" ] && is "$(stat -c %a "$KEY")" "600" "Deploy-Key 0600"
has "$LOG" "^chown -R gn-mcp:gn-mcp $MCP_DATA/ssh\$"; t $(( $? == 0 )) "Deploy-Key gehört dem Dienst (er pusht)"
is "$(grep -c '^github\.com ' "$MCP_DATA/ssh/github_known_hosts")" "3" "GitHub-Host-Schlüssel fest eingetragen (kein trust on first use)"
has "$OUT" 'WARN nginx: mcp\.example\.org noch ohne Zertifikat'; t $(( $? == 0 )) "ohne Zertifikat: Warnung"
grep -q 'A-Eintrag „mcp“' "$T/screen.txt" && grep -q 'URL https://mcp.example.org/mcp' "$T/screen.txt" && grep -q 'Name ghostnode-vault' "$T/screen.txt"; t $(( $? == 0 )) "Hinweise: DNS (A-Eintrag mcp), Name + URL für den Client"
has "$OUT" 'WARN mcp\.example\.org zeigt \(noch\) nicht auf diesen Server – DNS: A-Eintrag „mcp“ → 203\.0\.113\.7'; t $(( $? == 0 )) "Zertifikat erst, wenn DNS stimmt"
! has "$LOG" '^certbot'; t $(( $? == 0 )) "ohne DNS kein certbot-Versuch"

# ---- nginx: ohne Zertifikat nichts weiterleiten; mit Zertifikat TLS, HSTS, Bremsen, nur /mcp + /health
NG=$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf
[ -L "$MCP_NGINX_DIR/sites-enabled/ghostnode-mcp.conf" ] && has "$NG" 'location / \{ return 503; \}' && ! has "$NG" 'proxy_pass' && ! has "$NG" 'listen 443'; t $(( $? == 0 )) "ohne Zertifikat: nur ACME + 503, kein Weiterleiten über http"
mkdir -p "$MCP_LE_LIVE/mcp.example.org"; echo x > "$MCP_LE_LIVE/mcp.example.org/fullchain.pem"; echo x > "$MCP_LE_LIVE/mcp.example.org/privkey.pem"
: > "$OUT"; ( mcp_nginx ) >/dev/null 2>&1
has "$NG" 'listen 443 ssl;' && has "$NG" "ssl_certificate $MCP_LE_LIVE/mcp\.example\.org/fullchain\.pem;" && has "$NG" 'Strict-Transport-Security "max-age=31536000; includeSubDomains" always' \
  && has "$NG" 'return 301 https://\$host\$request_uri' && has "$NG" 'client_max_body_size 2m;' && has "$NG" '^limit_req_zone \$binary_remote_addr zone=gnmcp:10m rate=5r/s;' \
  && has "$NG" 'limit_req zone=gnmcp burst=40 nodelay;' && has "$NG" 'limit_req_status 429;' && has "$NG" "proxy_pass http://127\.0\.0\.1:$MCP_PORT;" \
  && has "$NG" 'location = /mcp \{' && has "$NG" 'proxy_buffering off;' && has "$NG" 'location / \{ return 404; \}' && ! has "$NG" '/admin'; t $(( $? == 0 )) "mit Zertifikat: HTTPS, HSTS, 2 MB, Ratenbremse, nur /mcp und /health, /admin nie"
has "$LOG" '^svc reload nginx$' && has "$OUT" 'OK nginx: https://mcp\.example\.org/mcp'; t $(( $? == 0 )) "nginx geprüft und neu geladen"
cp "$NG" "$T/ng.good"; NGINX_OK=0; : > "$OUT"; ( mcp_nginx ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && cmp -s "$NG" "$T/ng.good" && has "$OUT" 'DIE nginx-Konfiguration für mcp\.example\.org fehlerhaft – zurückgenommen'; t $(( $? == 0 )) "nginx -t schlägt fehl → alte Konfiguration zurück"
NGINX_OK=1
DNS=1; : > "$LOG"; : > "$OUT"; rm -rf "$MCP_LE_LIVE/mcp.example.org"; ( mcp_cert ) >/dev/null 2>&1
has "$LOG" "^certbot certonly --webroot -w /var/www/letsencrypt .*--cert-name mcp\.example\.org -d mcp\.example\.org" && has "$OUT" 'WARN Zertifikat für mcp\.example\.org nicht erhalten'; t $(( $? == 0 )) "DNS stimmt: certbot (Webroot), Fehler nur als Warnung"
mkdir -p "$MCP_LE_LIVE/mcp.example.org"; echo x > "$MCP_LE_LIVE/mcp.example.org/fullchain.pem"; echo x > "$MCP_LE_LIVE/mcp.example.org/privkey.pem"; DNS=0

# ---- deploykey: nur der öffentliche Schlüssel, Hinweis auf Schreibrecht
( MCP_REPO=git@github.com:ghostnode-labs/obsidian-vault.git; mcp_deploykey ) > "$T/dk.txt" 2>&1
grep -qF "$(cat "$KEY.pub")" "$T/dk.txt" && ! grep -q 'PRIVATE KEY' "$T/dk.txt" && grep -q 'Allow write access“ ANKREUZEN' "$T/dk.txt" && grep -q 'Repo ghostnode-labs/obsidian-vault → Settings' "$T/dk.txt"; t $(( $? == 0 )) "deploykey: nur öffentlicher Schlüssel, Schreibrecht ankreuzen"
P1=$(cat "$KEY"); ( mcp_deploykey ) >/dev/null 2>&1; [ "$(cat "$KEY")" = "$P1" ]; t $(( $? == 0 )) "deploykey: vorhandener Schlüssel bleibt"

# ---- der eingespielte Dienst startet mit genau dieser Datei; Tokens über die Verwaltung (Schlüssel nur über stdin an curl)
( set -a; . "$E"; set +a; MCPVAULT_REPO=$MCP_REPO MCPVAULT_SSH_KEY='' exec node "$MCP_DIR/app.js" ) > "$T/svc.log" 2>&1 & SVC_PID=$!
for _ in $(seq 1 50); do mcp_health && break; command sleep 0.1; done
mcp_health; t $(( $? == 0 )) "Dienst antwortet auf 127.0.0.1:$MCP_PORT"
ARGS=(token neu claude-desktop); : > "$LOG"; ( cmd_mcp ) > "$T/tok.txt" 2>&1
TOK=$(grep -o 'gnmcp_[A-Za-z0-9_-]\{43\}' "$T/tok.txt" | head -1)
[ -n "$TOK" ] && grep -q 'lesen + schreiben' "$T/tok.txt" && grep -q 'NUR JETZT' "$T/tok.txt"; t $(( $? == 0 )) "token neu: Token einmal angezeigt, lesen + schreiben"
! grep -qF "$K" "$LOG" && grep -q -- '-K -' "$LOG"; t $(( $? == 0 )) "Verwaltungsschlüssel nur über stdin (curl -K -), nie auf der Befehlszeile"
! grep -rqF "$TOK" "$MCP_DATA/tokens.json" "$MCP_DATA/audit.log" "$E" "$W"; t $(( $? == 0 )) "Token nirgends im Klartext gespeichert"
ARGS=(token neu Gemini --nur-lesen); ( cmd_mcp ) > "$T/tok2.txt" 2>&1; grep -q 'nur lesen' "$T/tok2.txt"; t $(( $? == 0 )) "token neu --nur-lesen: nur lesen"
ARGS=(token neu 'böse"name'); : > "$OUT"; ( cmd_mcp ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode mcp token neu NAME'; t $(( $? == 0 )) "ungültiger Name abgelehnt (kein JSON-Einschleusen)"
R=$(command curl -s -X POST -H "Authorization: Bearer $TOK" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    --data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}' "http://127.0.0.1:$MCP_PORT/mcp")
[[ "$R" == *'"protocolVersion":"2025-06-18"'* ]] && [[ "$R" == *'ghostnode-vault'* ]]; t $(( $? == 0 )) "MCP-Handshake mit dem ausgestellten Token"
ARGS=(token liste); ( cmd_mcp ) > "$T/list.txt" 2>&1
ID=$(grep 'claude-desktop' "$T/list.txt" | awk '{print $1}')
[[ "$ID" =~ ^t_[0-9a-f]{12}$ ]] && grep -q 'Gemini .*nur lesen .*aktiv' "$T/list.txt" && ! grep -q gnmcp_ "$T/list.txt"; t $(( $? == 0 )) "token liste: ID, Name, Rechte, ohne Token"
ARGS=(token sperren "$ID"); : > "$OUT"; ( cmd_mcp ) >/dev/null 2>&1; has "$OUT" "OK Token $ID gesperrt"; t $(( $? == 0 )) "token sperren"
is "$(command curl -s -o /dev/null -w '%{http_code}' -X POST -H "Authorization: Bearer $TOK" --data '{}' "http://127.0.0.1:$MCP_PORT/mcp")" "401" "gesperrtes Token wird abgelehnt"
ARGS=(token sperren 'x;rm'); : > "$OUT"; ( cmd_mcp ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode mcp token sperren ID'; t $(( $? == 0 )) "sperren: nur gültige IDs"
: > "$OUT"; ( mcp_status ) > "$T/st.txt" 2>&1
has "$OUT" 'OK antwortet auf' && has "$OUT" 'OK Adresse für KI-Clients: https://mcp\.example\.org/mcp' && grep -q 'Tokens: 1 aktiv, 1 gesperrt' "$T/st.txt" && grep -q 'geschützt: 00-Core' "$T/st.txt"; t $(( $? == 0 )) "status: Dienst, Adresse, Tokens, geschützter Bereich $(cat "$T/st.txt")"
is "$(command curl -s -o /dev/null -w '%{http_code}' -H 'X-Real-IP: 198.51.100.1' -H "Authorization: Bearer $K" "http://127.0.0.1:$MCP_PORT/admin/tokens")" "404" "Verwaltung über einen Proxy (X-Real-IP) nie erreichbar"
kill "$SVC_PID" 2>/dev/null; wait "$SVC_PID" 2>/dev/null; SVC_PID=''

# ---- wiederholen: Schlüssel bleiben, unveränderter Code startet nicht neu; neuer Code ja; fehlerhafter Code nie
: > "$LOG"; ( mcp_update ) >/dev/null 2>&1; is "$?" "0" "update läuft durch"
! has "$LOG" '^svc restart'; t $(( $? == 0 )) "update ohne Änderung: kein Neustart"
( mcp_env_write ) >/dev/null 2>&1; is "$(sed -n "s/^GN_MCP_ADMIN_KEY='\(.*\)'\$/\1/p" "$W")" "$K" "Verwaltungsschlüssel bleibt"
SRC2=$T/src2; cp -R "$MCP_SRC" "$SRC2"; echo "// neu" >> "$SRC2/lib/tools.js"; : > "$LOG"
( MCP_SRC=$SRC2; mcp_update ) >/dev/null 2>&1
has "$LOG" '^svc restart ghostnode-mcp$' && grep -q '^// neu$' "$MCP_DIR/lib/tools.js"; t $(( $? == 0 )) "update mit neuem Code: eingespielt und neu gestartet"
echo "das ist ( kein js" > "$SRC2/lib/tools.js"; : > "$LOG"; : > "$OUT"
( MCP_SRC=$SRC2; mcp_update ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && grep -q '^// neu$' "$MCP_DIR/lib/tools.js" && ! has "$LOG" '^svc restart' && has "$OUT" 'WARN MCP-Server: Code fehlerhaft'; t $(( $? == 0 )) "fehlerhafter Code wird nicht eingespielt"
sed -i "s/^GN_MCP_ADMIN_KEY='.*'\$/GN_MCP_ADMIN_KEY='fremd-fremd-fremd-fremd-fremd-fremd-fremd-fremd-1234'/" "$W"; ( mcp_env_write ) >/dev/null 2>&1
K2=$(sed -n "s/^GN_MCP_ADMIN_KEY='\(.*\)'\$/\1/p" "$W")
[ "$K2" != "$K" ] && [[ "$K2" != fremd-* ]] && has "$E" "^MCPVAULT_ADMIN_KEY_SHA256='$(printf '%s' "$K2" | sha256sum | cut -d' ' -f1)'\$"; t $(( $? == 0 )) "passt der Schlüssel nicht zum Hash, wird neu gewürfelt"
sed -i "s/^MCPVAULT_PROTECTED='.*'\$/MCPVAULT_PROTECTED=''/; s/^MCPVAULT_REPO='.*'\$/MCPVAULT_REPO='git@github.com:ghostnode-labs\/anderes.git'/" "$E"; ( mcp_env_write ) >/dev/null 2>&1
has "$E" "^MCPVAULT_PROTECTED=''\$" && has "$E" "^MCPVAULT_REPO='git@github\.com:ghostnode-labs/anderes\.git'\$"; t $(( $? == 0 )) "bewusst gesetzte Werte (Schutz aus, anderes Repo) bleiben"

# ---- remove: Dienst, Code, vhost, Schlüssel der Zentrale weg – Daten bleiben
: > "$OUT"; ( mcp_remove ) >/dev/null 2>&1
[ ! -e "$MCP_DIR" ] && [ ! -e "$NG" ] && [ ! -e "$MCP_NGINX_DIR/sites-enabled/ghostnode-mcp.conf" ] && [ ! -e "$W" ] && [ -s "$KEY" ] && [ -f "$MCP_DATA/tokens.json" ]; t $(( $? == 0 )) "remove: Code/vhost/Schlüssel weg, Daten + Deploy-Key bleiben"
( MCP_DIR=$T/falsch; mcp_remove ) >/dev/null 2>&1; has "$OUT" 'DIE Ordner unklar'; t $(( $? == 0 )) "remove löscht nur den eigenen Ordner"

# ---- Befehl, Hilfe, Parser, Vervollständigung, Update-Haken; keine Firewall-Öffnung
: > "$OUT"; ( ARGS=(quatsch); cmd_mcp ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode mcp'; t $(( $? == 0 )) "unbekannter Unterbefehl → Hilfe"
grep -q '^    mcp) .*cmd_mcp ;;' "$RSRC" && grep -q '^  mcp \[status|install|update|token neu NAME \[--nur-lesen\]|token liste|token sperren ID|deploykey|remove\]' "$RSRC" \
  && grep -q '\[ "$CMD" = mcp \] && continue' "$RSRC" && root_grep -q 'socialapi webcache mcp certs'; t $(( $? == 0 )) "Befehl, Hilfe, Parser und Vervollständigung eingetragen"
grep -q 'mcp_installed && { mcp_update || warn' "$RSRC"; t $(( $? == 0 )) "ghostnode update aktualisiert den MCP-Server (nur wenn eingerichtet)"
! root_block mcp | grep -v '^#' | grep -qE 'ufw|iptables|fw_|0\.0\.0\.0|push .*--force|push -f'; t $(( $? == 0 )) "keine Firewall-Änderung, kein force-push, kein 0.0.0.0"

echo "mcp_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
