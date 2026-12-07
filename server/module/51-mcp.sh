# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mcp: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-mcp (MCP-Server für den Obsidian-Vault – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mcp_root_test.sh)
# Code: server/mcpvault/ (Node.js, nur eingebaute Module + git) → $MCP_DIR, root-eigen. Anleitung: server/ROOTSERVER.md → „MCP-Server für den Obsidian-Vault“.
# Netz:        Dienst nur auf 127.0.0.1:$MCP_PORT; von außen nur https://mcp.<domain>/mcp über nginx (TLS, HSTS, Größen- und Ratenbremse).
#              Ohne Zertifikat wird nichts weitergeleitet (Token nie über http). Firewall unverändert (nur 443).
# Vault:       Git-Klon von $MCP_REPO in $MCP_DATA/vault – Deploy-Key MIT Schreibrecht nur für dieses Repo (öffentlicher Teil: ghostnode mcp deploykey),
#              GitHubs Host-Schlüssel fest eingetragen (dieselben wie bei der Instagram-Brücke, IG_GITHUB_HOSTKEYS). Nie force-push.
# Geheimnisse: $MCP_ENV (0600 root) mit NUR dem SHA-256 des Verwaltungsschlüssels; Klartext nur in $MCP_WEB_ENV (0640 root:Web-Benutzer) für die Zentrale.
#              Tokens der KI-Clients liegen im Dienst nur als SHA-256 ($MCP_DATA/tokens.json, 0600); der Klartext erscheint genau einmal beim Ausstellen.
MCP_UNIT=ghostnode-mcp
MCP_USER=gn-mcp
MCP_PORT=${MCP_PORT:-18099}                                # nur 127.0.0.1
MCP_DIR=${MCP_DIR:-/opt/ghostnode/mcpvault}
MCP_DATA=${MCP_DATA:-/var/lib/ghostnode-mcp}               # Klon, Tokens, Audit-Log, Deploy-Key – gehört dem Dienst (0700)
MCP_ENV=${MCP_ENV:-$CONF_DIR/mcp.env}
MCP_WEB_ENV=${MCP_WEB_ENV:-$CONF_DIR/mcp-web.env}
MCP_REPO=${MCP_REPO:-git@github.com:ghostnode-labs/obsidian-vault.git}
MCP_NGINX_DIR=${MCP_NGINX_DIR:-/etc/nginx}
MCP_LE_LIVE=${MCP_LE_LIVE:-/etc/letsencrypt/live}
mcp_host() { echo "${MCP_HOST:-mcp.$DOMAIN}"; }
mcp_key() { echo "$MCP_DATA/ssh/deploy_key"; }
mcp_src() { echo "${MCP_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/mcpvault}"; }
mcp_installed() { [ -f "$MCP_DIR/app.js" ] && [ -f "$MCP_ENV" ]; }
mcp_sha256() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
mcp_val() { [ -f "$1" ] || return 0; sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1; }   # Wert aus einer save_kv-Datei lesen, ohne sie auszuführen
mcp_install_code() {   # mcp_install_code QUELLE ZIEL – nur Laufzeit-Dateien (ohne Tests), root-eigen, geprüft, atomar → 0 geändert, 1 unverändert, 2 Fehler
    local src=$1 dst=$2 new="$2.new"
    [ -f "$src/app.js" ] && [ -f "$src/lib/mcp.js" ] && [ -f "$src/package.json" ] || { warn "MCP-Server: Quelle unvollständig ($src)."; return 2; }
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/app.js" "$src/package.json" "$src/lib" "$new/" || { rm -rf "$new"; return 2; }
    [ -f "$src/README.md" ] && cp "$src/README.md" "$new/"
    if command -v node >/dev/null 2>&1; then
        ( cd "$new" && find . -name '*.js' -print0 | xargs -0 -n1 node --check ) >/dev/null 2>&1 || { rm -rf "$new"; warn "MCP-Server: Code fehlerhaft – alte Version bleibt."; return 2; }
    fi
    if [ -d "$dst" ] && diff -rq "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    chown -R root:root "$new" 2>/dev/null || true; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
mcp_known_hosts() {   # feste GitHub-Host-Schlüssel (aus dem Instagram-Block) – ohne gültige Einträge kein Abruf
    local k f="$MCP_DATA/ssh/github_known_hosts"
    [ "${#IG_GITHUB_HOSTKEYS[@]}" -ge 1 ] || { warn "GitHub-Host-Schlüssel fehlen."; return 1; }
    for k in "${IG_GITHUB_HOSTKEYS[@]}"; do [[ "$k" =~ ^github\.com\ (ssh-ed25519|ecdsa-sha2-nistp256|ssh-rsa)\ AAAA[A-Za-z0-9+/=]{40,}$ ]] || { warn "GitHub-Host-Schlüssel ungültig – Abruf verweigert."; return 1; }; done
    printf '%s\n' "${IG_GITHUB_HOSTKEYS[@]}" > "$f.tmp" && chmod 644 "$f.tmp" && mv -f "$f.tmp" "$f"
}
mcp_deploykey() {   # Deploy-Key anlegen (falls fehlend) – gehört dem Dienst (er pusht), zeigt nur den ÖFFENTLICHEN Schlüssel
    local key; key=$(mcp_key)
    svc_user "$MCP_USER"
    install -d -m 0700 "$MCP_DATA" "$MCP_DATA/ssh"
    if [ ! -s "$key" ]; then
        command -v ssh-keygen >/dev/null || install_quiet openssh-client || die "ssh-keygen fehlt (Paket openssh-client)."
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-mcp-obsidian-vault@$(hostname -s 2>/dev/null || echo server)" -f "$key" </dev/null >/dev/null 2>&1 ) || die "Deploy-Key ließ sich nicht anlegen."
        ok "Deploy-Key angelegt: $key (nur der Dienst $MCP_USER)"
    fi
    mcp_known_hosts || return 1
    chown -R "$MCP_USER:$MCP_USER" "$MCP_DATA/ssh" 2>/dev/null || true; chown "$MCP_USER:$MCP_USER" "$MCP_DATA" 2>/dev/null || true
    chmod 600 "$key"; chmod 644 "$key.pub"
    echo
    echo "  Öffentlicher Schlüssel (nur diesen bei GitHub eintragen – der private Teil verlässt den Server nie):"
    echo
    echo "  $(cat "$key.pub")"
    echo
    local r=${MCP_REPO#git@github.com:}; r=${r%.git}
    echo "  GitHub → Repo $r → Settings → Deploy keys → Add deploy key"
    echo "  Titel z. B. „GhostNode MCP“, „Allow write access“ ANKREUZEN (der MCP-Server speichert Änderungen als Commits). Danach: ghostnode mcp status"
}
mcp_env_write() {   # $MCP_ENV (0600 root) + $MCP_WEB_ENV (0640 root:Web-Benutzer); Verwaltungsschlüssel bleibt, wenn Datei und Hash zusammenpassen
    local GN_MCP_URL GN_MCP_ADMIN_KEY PORT=$MCP_PORT HOST=127.0.0.1 MCPVAULT_DATA=$MCP_DATA MCPVAULT_REPO MCPVAULT_BRANCH MCPVAULT_SSH_KEY MCPVAULT_KNOWN_HOSTS
    local MCPVAULT_ADMIN_KEY_SHA256 MCPVAULT_PUBLIC_URL MCPVAULT_AUTHOR_EMAIL MCPVAULT_PROTECTED MCPVAULT_WRITES_PER_MIN MCPVAULT_WRITES_PER_HOUR key cur
    install -d -m 0750 "$CONF_DIR"
    key=$(mcp_val "$MCP_WEB_ENV" GN_MCP_ADMIN_KEY); cur=$(mcp_val "$MCP_ENV" MCPVAULT_ADMIN_KEY_SHA256)
    if ! [[ "$key" =~ ^[A-Za-z0-9_-]{40,128}$ ]] || [ "$cur" != "$(mcp_sha256 "$key")" ]; then
        key=$(openssl rand -base64 48 | tr -d '\n=' | tr '+/' '-_')
        [ "${#key}" -ge 60 ] || die "MCP-Server: Schlüssel ließ sich nicht erzeugen (openssl)."
    fi
    GN_MCP_ADMIN_KEY=$key; GN_MCP_URL="http://127.0.0.1:$MCP_PORT"; MCPVAULT_ADMIN_KEY_SHA256=$(mcp_sha256 "$key")
    MCPVAULT_REPO=$(mcp_val "$MCP_ENV" MCPVAULT_REPO); [ -n "$MCPVAULT_REPO" ] || MCPVAULT_REPO=$MCP_REPO
    MCPVAULT_BRANCH=$(mcp_val "$MCP_ENV" MCPVAULT_BRANCH); [[ "$MCPVAULT_BRANCH" =~ ^[A-Za-z0-9._/-]{1,80}$ ]] || MCPVAULT_BRANCH=main
    MCPVAULT_PROTECTED=$(grep -q '^MCPVAULT_PROTECTED=' "$MCP_ENV" 2>/dev/null && mcp_val "$MCP_ENV" MCPVAULT_PROTECTED || echo 00-Core)   # bewusst leer gesetzt bleibt leer
    MCPVAULT_WRITES_PER_MIN=$(mcp_val "$MCP_ENV" MCPVAULT_WRITES_PER_MIN); [[ "$MCPVAULT_WRITES_PER_MIN" =~ ^[0-9]{1,4}$ ]] || MCPVAULT_WRITES_PER_MIN=20
    MCPVAULT_WRITES_PER_HOUR=$(mcp_val "$MCP_ENV" MCPVAULT_WRITES_PER_HOUR); [[ "$MCPVAULT_WRITES_PER_HOUR" =~ ^[0-9]{1,6}$ ]] || MCPVAULT_WRITES_PER_HOUR=200
    MCPVAULT_SSH_KEY=$(mcp_key); MCPVAULT_KNOWN_HOSTS="$MCP_DATA/ssh/github_known_hosts"
    MCPVAULT_PUBLIC_URL="https://$(mcp_host)"; MCPVAULT_AUTHOR_EMAIL="mcp@$DOMAIN"
    save_kv "$MCP_WEB_ENV" GN_MCP_URL GN_MCP_ADMIN_KEY
    chown root:"$APP_USER" "$MCP_WEB_ENV" 2>/dev/null || true; chmod 640 "$MCP_WEB_ENV"
    save_kv "$MCP_ENV" PORT HOST MCPVAULT_DATA MCPVAULT_REPO MCPVAULT_BRANCH MCPVAULT_SSH_KEY MCPVAULT_KNOWN_HOSTS MCPVAULT_ADMIN_KEY_SHA256 MCPVAULT_PUBLIC_URL MCPVAULT_AUTHOR_EMAIL MCPVAULT_PROTECTED MCPVAULT_WRITES_PER_MIN MCPVAULT_WRITES_PER_HOUR
    chown root:root "$MCP_ENV" 2>/dev/null || true; chmod 600 "$MCP_ENV"
}
mcp_cert() {   # eigenes Zertifikat für mcp.<domain> (Webroot wie Panel/Mastodon); Verlängerung lädt nginx über den vorhandenen Deploy-Hook neu
    local host; host=$(mcp_host)
    [ -s "$MCP_LE_LIVE/$host/fullchain.pem" ] && return 0
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode mcp install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host. Später: ghostnode certs, dann ghostnode mcp install"; return 0; }
    if ! dns_ok "$host"; then warn "$host zeigt (noch) nicht auf diesen Server – DNS: A-Eintrag „mcp“ → $(public_ip) (oder Wildcard „*“), dann: ghostnode mcp install"; return 0; fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode mcp install"; return 0; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
mcp_nginx_conf() {   # mcp_nginx_conf TLS(0|1) → Inhalt des vhosts; ohne Zertifikat nur ACME + 503 (das Token geht nie über http)
    local host v6='' cert; host=$(mcp_host); cert="$MCP_LE_LIVE/$host"; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – MCP-Server (Obsidian-Vault) für $host (nicht von Hand ändern, „ghostnode mcp install“ schreibt neu)"
    echo "limit_req_zone \$binary_remote_addr zone=gnmcp:10m rate=5r/s;"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$1" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$1" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy no-referrer always;"
    echo "    access_log /var/log/nginx/ghostnode-mcp.access.log;"; echo "    error_log /var/log/nginx/ghostnode-mcp.error.log;"
    echo "    client_max_body_size 2m;"
    echo "    limit_req zone=gnmcp burst=40 nodelay;"; echo "    limit_req_status 429;"
    echo "    location = /mcp {"
    echo "        proxy_pass http://127.0.0.1:$MCP_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto \$scheme;"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_buffering off;"; echo "        proxy_cache off;"; echo "        proxy_read_timeout 300s;"; echo "        gzip off;"
    echo "    }"
    echo "    location = /health { proxy_pass http://127.0.0.1:$MCP_PORT; proxy_set_header X-Real-IP \$remote_addr; access_log off; }"
    echo "    location / { return 404; }"
    echo "}"
}
mcp_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf" l="$MCP_NGINX_DIR/sites-enabled/ghostnode-mcp.conf" bak='' tls=0 host; host=$(mcp_host)
    [ "${FRONT:-nginx}" = nginx ] || die "Der MCP-Server braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    [ -s "$MCP_LE_LIVE/$host/fullchain.pem" ] && [ -s "$MCP_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$MCP_NGINX_DIR/sites-available" "$MCP_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    mcp_nginx_conf "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $host fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 1 ]; then ok "nginx: https://$host/mcp → 127.0.0.1:$MCP_PORT (HSTS, 2 MB, 5 Anfragen/s je Adresse)"
    else warn "nginx: $host noch ohne Zertifikat – der MCP-Server ist erst mit HTTPS erreichbar (DNS prüfen, dann: ghostnode mcp install)"; fi
}
mcp_health() { [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$MCP_PORT/health" 2>/dev/null)" = 200 ]; }
mcp_api() {   # mcp_api METHODE WEG [JSON] – Verwaltung des Dienstes; der Schlüssel geht über stdin an curl, nie über die Befehlszeile
    local key; key=$(mcp_val "$MCP_WEB_ENV" GN_MCP_ADMIN_KEY)
    [ -n "$key" ] || return 1
    if [ -n "${3:-}" ]; then printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 30 -K - -X "$1" -H 'Content-Type: application/json' --data-binary "$3" "http://127.0.0.1:$MCP_PORT/admin/$2" 2>/dev/null
    else printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 30 -K - -X "$1" "http://127.0.0.1:$MCP_PORT/admin/$2" 2>/dev/null; fi
}
mcp_install() {   # „install“: Node, Benutzer, Code, Deploy-Key, Einstellungen, Dienst, Zertifikat, nginx – wiederholbar
    local rc=0 host; host=$(mcp_host)
    step "MCP-Server für den Obsidian-Vault ($host → nur 127.0.0.1:$MCP_PORT)"
    [ "$HAS_SYSTEMD" = 1 ] || die "Der MCP-Server braucht systemd."
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    install_node
    command -v git >/dev/null || install_quiet git || die "git fehlt."
    install -d -m 0755 /opt/ghostnode
    svc_user "$MCP_USER"
    mcp_install_code "$(mcp_src)" "$MCP_DIR" || rc=$?
    [ "$rc" = 2 ] && { [ -f "$MCP_DIR/app.js" ] || die "MCP-Server: Code ließ sich nicht einspielen."; }
    install -d -m 0700 "$MCP_DATA"; chown "$MCP_USER:$MCP_USER" "$MCP_DATA" 2>/dev/null || true
    mcp_deploykey >/dev/null || warn "Deploy-Key: GitHub-Host-Schlüssel fehlen – Abruf des Vaults nicht möglich."
    mcp_env_write
    need_port "$MCP_PORT" node
    write_unit "$MCP_UNIT" "GhostNode MCP-Server (Obsidian-Vault)" "$MCP_DIR" app.js "$MCP_ENV" "$MCP_USER" "$MCP_DATA"
    svc enable "$MCP_UNIT"; svc restart "$MCP_UNIT"
    local i=0; while [ $i -lt 10 ] && ! mcp_health; do sleep 1; i=$((i + 1)); done
    if mcp_health; then ok "Dienst läuft auf 127.0.0.1:$MCP_PORT"; else warn "MCP-Server antwortet noch nicht – Protokoll: journalctl -u $MCP_UNIT -n 30"; fi
    mcp_cert
    mcp_nginx
    ok "Einstellungen: $MCP_ENV (0600) · Schlüssel der Zentrale: $MCP_WEB_ENV (0640, steht nie auf dem Bildschirm)"
    echo "  Nächste Schritte:"
    dns_ok "$host" 2>/dev/null || echo "   • DNS: A-Eintrag „mcp“ (bzw. $host) → $(public_ip 2>/dev/null) – oder Wildcard „*“; danach erneut: ghostnode mcp install"
    echo "   • Deploy-Key bei GitHub eintragen (mit Schreibrecht): ghostnode mcp deploykey"
    echo "   • Token ausstellen: Zentrale → „🧠 MCP-Zugänge“ oder ghostnode mcp token neu NAME [--nur-lesen]"
    echo "   • Im KI-Client: Name ghostnode-vault · URL https://$host/mcp · Token ins Feld für das Token (Anleitung: server/ROOTSERVER.md)"
}
mcp_update() {   # „update“ (auch aus „ghostnode update“): Code abgleichen, nur bei Änderung neu starten
    local rc=0
    mcp_installed || { warn "MCP-Server ist nicht eingerichtet – ghostnode mcp install"; return 1; }
    step "MCP-Server (Obsidian-Vault)"
    mcp_install_code "$(mcp_src)" "$MCP_DIR" || rc=$?
    case $rc in
        0) mcp_env_write; write_unit "$MCP_UNIT" "GhostNode MCP-Server (Obsidian-Vault)" "$MCP_DIR" app.js "$MCP_ENV" "$MCP_USER" "$MCP_DATA"; svc restart "$MCP_UNIT"; ok "aktualisiert und neu gestartet" ;;
        1) ok "unverändert" ;;
        *) return 1 ;;
    esac
}
mcp_status() {
    local j host key; host=$(mcp_host); key=$(mcp_key)
    step "MCP-Server (Obsidian-Vault)"
    if ! mcp_installed; then warn "nicht eingerichtet – ghostnode mcp install"; return 0; fi
    is_active "$MCP_UNIT" && ok "Dienst $MCP_UNIT läuft" || warn "Dienst $MCP_UNIT läuft nicht (journalctl -u $MCP_UNIT -n 30)"
    mcp_health && ok "antwortet auf 127.0.0.1:$MCP_PORT" || warn "antwortet nicht auf 127.0.0.1:$MCP_PORT"
    if [ -s "$MCP_LE_LIVE/$host/fullchain.pem" ]; then ok "Adresse für KI-Clients: https://$host/mcp"; else warn "kein Zertifikat für $host – DNS (A-Eintrag „mcp“) prüfen, dann: ghostnode mcp install"; fi
    if [ -s "$key" ]; then ok "Deploy-Key: $(ssh-keygen -lf "$key.pub" 2>/dev/null | awk '{print $2}') (öffentlicher Teil: ghostnode mcp deploykey)"; else warn "kein Deploy-Key – ghostnode mcp deploykey"; fi
    j=$(mcp_api GET status) || j=''
    if [ -n "$j" ] && command -v node >/dev/null 2>&1; then
        printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const j=JSON.parse(s);if(!j.ok)throw 0;const c=x=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,200);
console.log("  Vault: "+(j.vault.ready?"bereit, Stand "+c(j.vault.head):"noch nicht geholt")+(j.vault.last_error?" · letzter Fehler: "+c(j.vault.last_error):""));
console.log("  Tokens: "+j.tokens.active+" aktiv, "+j.tokens.revoked+" gesperrt · Sitzungen: "+j.sessions+" · geschützt: "+(j.protected.join(", ")||"nichts"))}catch(e){console.log("  (Status nicht lesbar)")}})' 2>/dev/null || true
    fi
}
mcp_token() {   # mcp_token neu NAME [--nur-lesen] | liste | sperren ID
    local sub=${1:-liste} name=${2:-} write=true j a re='^[[:alnum:] ._()-]{1,40}$'
    mcp_installed || die "MCP-Server ist nicht eingerichtet – zuerst: ghostnode mcp install"
    command -v node >/dev/null 2>&1 || die "Node.js fehlt."
    case "$sub" in
        neu|new)
            for a in "${ARGS[@]}"; do [ "$a" = --nur-lesen ] || [ "$a" = --read-only ] && write=false; done
            [[ "$name" =~ $re ]] || die "Aufruf: ghostnode mcp token neu NAME [--nur-lesen]  (Name: 1–40 Zeichen, z. B. claude-desktop)"
            j=$(mcp_api POST tokens "{\"name\":\"$name\",\"write\":$write,\"by\":\"root (ghostnode mcp)\"}") || j=''
            [ -n "$j" ] || die "Der MCP-Server antwortet nicht (ghostnode mcp status)."
            printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){console.log("  Antwort nicht lesbar");process.exit(1)}
if(!j.ok){console.log("  Fehler: "+String(j.message||j.error).slice(0,200));process.exit(1)}
console.log("\n  Token für „"+j.entry.name+"“ ("+(j.entry.scopes.includes("write")?"lesen + schreiben":"nur lesen")+", ID "+j.entry.id+") – wird NUR JETZT angezeigt:\n\n  "+j.token+"\n\n  Im KI-Client ins Feld für das Token eintragen (Authorization: Bearer). Sperren: ghostnode mcp token sperren "+j.entry.id+"\n")})' || exit 1 ;;
        liste|list|"")
            j=$(mcp_api GET tokens) || j=''
            [ -n "$j" ] || die "Der MCP-Server antwortet nicht (ghostnode mcp status)."
            printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){process.exit(1)}const c=x=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,60);const d=t=>t?new Date(t*1000).toISOString().slice(0,16).replace("T"," "):"–";
if(!(j.tokens||[]).length){console.log("  Noch keine Tokens – ghostnode mcp token neu NAME");return}
for(const t of j.tokens)console.log("  "+c(t.id).padEnd(16)+" "+c(t.name).padEnd(24)+" "+(t.scopes.includes("write")?"lesen+schreiben":"nur lesen").padEnd(16)+" zuletzt "+d(t.last_used).padEnd(17)+" "+(t.revoked?"GESPERRT "+d(t.revoked):"aktiv"))})' ;;
        sperren|revoke)
            [[ "$name" =~ ^t_[0-9a-f]{12}$ ]] || die "Aufruf: ghostnode mcp token sperren ID  (IDs: ghostnode mcp token liste)"
            j=$(mcp_api POST tokens/revoke "{\"id\":\"$name\",\"by\":\"root (ghostnode mcp)\"}") || j=''
            [[ "$j" == *'"ok":true'* ]] && ok "Token $name gesperrt – Verbindungen damit enden sofort." || die "Sperren fehlgeschlagen: $(printf '%s' "$j" | tr -cd '[:print:]' | cut -c1-200)" ;;
        *) die "Aufruf: ghostnode mcp token neu NAME [--nur-lesen] | liste | sperren ID" ;;
    esac
}
mcp_remove() {   # Dienst, Code, vhost und Schlüssel der Zentrale entfernen; Daten (Klon, Tokens, Audit-Log, Deploy-Key) bleiben
    step "MCP-Server entfernen"
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$MCP_UNIT" >/dev/null 2>&1 || true; rm -f "/etc/systemd/system/$MCP_UNIT.service"; systemctl daemon-reload 2>/dev/null || true; fi
    [ -n "$MCP_DIR" ] && [ "$(basename "$MCP_DIR")" = mcpvault ] || die "Ordner unklar – nichts gelöscht."
    rm -rf "${MCP_DIR:?}" "$MCP_DIR.new" "$MCP_DIR.old"
    if [ -f "$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf" ]; then
        rm -f "$MCP_NGINX_DIR/sites-enabled/ghostnode-mcp.conf" "$MCP_NGINX_DIR/sites-available/ghostnode-mcp.conf"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    fi
    rm -f "$MCP_WEB_ENV"
    ok "Dienst, Code, nginx-Block und Schlüssel der Zentrale entfernt. Daten bleiben in $MCP_DATA (Vault-Klon, Tokens, Audit-Log, Deploy-Key) – wieder an: ghostnode mcp install"
}
cmd_mcp() {   # ghostnode mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) mcp_status ;;
        install|an) mcp_install ;;
        update) mcp_update || exit $? ;;
        token|tokens) mcp_token "${pos[1]:-liste}" "${pos[2]:-}" ;;
        liste) mcp_token liste ;;
        sperren) mcp_token sperren "${pos[1]:-}" ;;
        deploykey|deploy-key|schluessel) mcp_deploykey ;;
        remove|aus) mcp_remove ;;
        *) die "Aufruf: ghostnode mcp [status|install|update|token neu NAME [--nur-lesen]|token liste|token sperren ID|deploykey|remove]" ;;
    esac
}
# <<< gn-mcp
