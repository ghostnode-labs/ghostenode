# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-zweitdomain: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-zweitdomain (dauerhafte Zweit-Domain, z. B. ghostnode-labs.de – Tests: tools/tests/zweitdomain_root_test.sh)
# Eigene Umsetzung. Gelesen (nur Verhalten): certbot-Handbuch (certonly --webroot, --cert-name, --expand), nginx-Dokumentation
# (server_name, ssl_certificate), Mastodon-Dokumentation zu ALTERNATE_DOMAINS (Konfiguration → .env.production).
#   Was      „ghostnode zweitdomain [status|an DOMAIN|aus]“: die Webseite antwortet zusätzlich unter https://DOMAIN (www → DOMAIN).
#            KEINE Umleitung auf die Hauptdomain – die Zweit-Domain soll gerade dann gehen, wenn die Hauptdomain nicht erreichbar ist.
#   Wann     Erst, wenn DOMAIN und www.DOMAIN öffentlich (Namensauflösung dieses Servers) auf eine IP dieses Servers zeigen. Sonst
#            „DNS zeigt noch nicht hierher“: `an` merkt den Namen nur vor (Einstellung), alles andere bleibt unverändert (kein nginx, Zertifikat, Pool, Mastodon).
#            „ghostnode update“ richtet die vorgemerkte/eingeschaltete Zweit-Domain ein, sobald der DNS stimmt (idempotent) (nginx, Zertifikat, Mastodon, PHP-Umgebung).
#   Wo       Einstellung /etc/ghostnode/zweitdomain.conf (kein Geheimnis, Vorgabe: aus), eigener nginx-Block ghostnode-zweitdomain.conf mit
#            eigenem Zertifikat (certbot --cert-name ghostnode-zweitdomain, Verlängerung über den certbot-Timer + eigenen Hook).
#            Die Webseite erfährt den Namen nur aus dieser Server-Einstellung (PHP-FPM-Umgebung GN_ALT_DOMAIN) – nie aus dem Host-Kopf.
#   Mastodon Ist es eingerichtet: ALTERNATE_DOMAINS in mastodon.env (nur dieser Name wird ergänzt/entfernt, Neustart nur bei Änderung).
#   Mail     Wird NICHT automatisch eingerichtet; „status“ zeigt die DNS-Einträge (MX, SPF, DMARC, DKIM-Hinweis) als Text.
ZD_CONF=${ZD_CONF:-$CONF_DIR/zweitdomain.conf}
ZD_SITE=${ZD_SITE:-ghostnode-zweitdomain.conf}
ZD_CERT=${ZD_CERT:-ghostnode-zweitdomain}                    # Name des Zertifikats (certbot --cert-name)
ZD_LE_DIR=${ZD_LE_DIR:-/etc/letsencrypt}
ZD_NGINX_DIR=${ZD_NGINX_DIR:-/etc/nginx}
ZD_HOOK=${ZD_HOOK:-$ZD_LE_DIR/renewal-hooks/deploy/ghostnode-zweitdomain.sh}
ZD_CONF_VARS=(ZD_DOMAIN ZD_APPLIED ZD_SINCE)

zd_load() {
    ZD_DOMAIN=""; ZD_APPLIED=""; ZD_SINCE=""
    # shellcheck disable=SC1090   # eigene Datei (save_kv, 0640 root)
    if [ -f "$ZD_CONF" ] && conf_source_ok "$ZD_CONF"; then . "$ZD_CONF"; fi
    zd_domain_ok "${ZD_DOMAIN:-}" || { ZD_DOMAIN=""; ZD_APPLIED=""; }   # beschädigt/unsicher → wie „aus“
    return 0
}
zd_save() { install -d -m 0750 "$CONF_DIR" 2>/dev/null || true; save_kv "$ZD_CONF" "${ZD_CONF_VARS[@]}"; chmod 640 "$ZD_CONF"; }
zd_enabled() { zd_load; [ -n "$ZD_DOMAIN" ]; }

# ---- Prüfung des Namens (alles, was in nginx-Block, certbot-Aufruf und Umgebung landet, geht hier durch)
zd_domain_ok() {   # kleingeschriebener Name mit mindestens zwei Teilen, Endung nur Buchstaben, nicht die Hauptdomain (oder deren Untername)
    local d=${1:-}
    [[ "$d" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#d}" -le 200 ] || return 1
    [[ "$d" == www.* ]] && return 1
    if [ -n "${DOMAIN:-}" ]; then
        [ "$d" = "$DOMAIN" ] && return 1; [ "$d" = "www.$DOMAIN" ] && return 1
        [[ "$d" == *".$DOMAIN" ]] && return 1
    fi
    return 0
}
zd_domain_why() {   # warum nicht? (für die Meldung)
    local d=${1:-}
    [ -n "$d" ] || { echo "kein Name angegeben"; return; }
    [[ "$d" == www.* ]] && { echo "bitte ohne „www.“ angeben (www wird automatisch mitgenommen)"; return; }
    if [ -n "${DOMAIN:-}" ]; then
        { [ "$d" = "$DOMAIN" ] || [ "$d" = "www.$DOMAIN" ]; } && { echo "das ist die Hauptdomain"; return; }
        [[ "$d" == *".$DOMAIN" ]] && { echo "Unterdomain der Hauptdomain – dafür ist diese Funktion nicht gedacht"; return; }
    fi
    echo "kein gültiger Domain-Name (a–z, 0–9, Bindestrich, mindestens zwei Teile, z. B. beispiel.de)"
}

# ---- DNS: zeigt der Name (öffentlich, über die Namensauflösung dieses Servers) auf eine IP dieses Servers?
zd_resolve() { getent ahostsv4 "$1" 2>/dev/null | awk '{print $1}' | LC_ALL=C sort -u; return 0; }   # IPv4-Adressen des Namens, eine je Zeile
zd_local_ips() {   # IPv4-Adressen dieses Servers (Schnittstellen + Adresse der Standardroute)
    { ip -4 -o addr show 2>/dev/null | awk '{split($4, a, "/"); print a[1]}'; public_ip 2>/dev/null; } | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' | LC_ALL=C sort -u
    return 0
}
ZD_DNS_IPS=""
zd_dns_ok() {   # zd_dns_ok NAME → 0 = mindestens eine IP des Namens gehört diesem Server (ZD_DNS_IPS = alle Antworten)
    local n=$1 ip mine; ZD_DNS_IPS=$(zd_resolve "$n" | paste -sd' ' -); mine=$(zd_local_ips)
    for ip in $ZD_DNS_IPS; do grep -qxF "$ip" <<<"$mine" && return 0; done
    return 1
}
zd_dns_report() {   # zd_dns_report DOMAIN → Zeilen je Name; Rückgabe 0 = beide passen
    local n rc=0 mine; mine=$(zd_local_ips | paste -sd' ' -)
    for n in "$1" "www.$1"; do
        if zd_dns_ok "$n"; then echo "  ✔ $n → ${ZD_DNS_IPS}"
        else echo "  ✖ $n → ${ZD_DNS_IPS:-keine Antwort} (DNS zeigt noch nicht hierher; dieser Server: ${mine:-?})"; rc=1; fi
    done
    return $rc
}
zd_dns_hint() { echo "  Beim Anbieter nötig: „@ A <IP dieses Servers>“ und „* A <IP dieses Servers>“ (oder www gesondert). Danach: ghostnode zweitdomain an $1"; }

# ---- Zertifikat (Let's Encrypt wie für die Hauptdomain: certbot, Webroot, eigener Name)
zd_cert_dir() { echo "$ZD_LE_DIR/live/$ZD_CERT"; }
zd_cert_names() { openssl x509 -in "$(zd_cert_dir)/fullchain.pem" -noout -text 2>/dev/null | grep -o 'DNS:[^,[:space:]]*' | sed 's/^DNS://' | LC_ALL=C sort -u; return 0; }
zd_cert_has() { zd_cert_names | grep -qxF "$1"; }
zd_tls() {   # Zertifikat vorhanden und deckt DOMAIN + www.DOMAIN ab?
    local c; c=$(zd_cert_dir); [ -s "$c/fullchain.pem" ] && [ -s "$c/privkey.pem" ] && zd_cert_has "$1" && zd_cert_has "www.$1"
}
zd_cert_until() { local e; e=$(openssl x509 -in "$(zd_cert_dir)/fullchain.pem" -noout -enddate 2>/dev/null | sed 's/^notAfter=//'); [ -n "$e" ] && date -d "$e" '+%Y-%m-%d' 2>/dev/null; return 0; }
zd_cert() {   # zd_cert DOMAIN – holen/erweitern; Fehler: Warnung, nichts bricht
    local d=$1 out
    zd_tls "$d" && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $d"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat. Erst: ghostnode certs, dann: ghostnode zweitdomain an $d"; return 0; }
    command -v certbot >/dev/null || install_quiet certbot || { warn "certbot fehlt."; return 0; }
    install -d -m 0755 /var/www/letsencrypt 2>/dev/null || true
    out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$ZD_CERT" -d "$d" -d "www.$d" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $d nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode zweitdomain an $d"; return 0; }
    install -d -m 0755 "$(dirname "$ZD_HOOK")"
    printf '#!/bin/sh\n# erzeugt von ghostnode-root.sh – nginx nach Verlängerung des Zertifikats der Zweit-Domain neu laden\n[ "$RENEWED_LINEAGE" = "%s" ] || exit 0\n(systemctl try-reload-or-restart nginx || service nginx reload) >/dev/null 2>&1\nexit 0\n' "$(zd_cert_dir)" > "$ZD_HOOK"
    chmod 755 "$ZD_HOOK"
    ok "Zertifikat: $d www.$d (Verlängerung automatisch, certbot-Timer)"
}

# ---- nginx: eigener Block (HTTP: ACME + Umleitung auf https; HTTPS: Webseite über Apache, www → Domain); keine Umleitung auf die Hauptdomain
zd_nginx_sec() {   # in Blöcken mit eigenem add_header werden die des Servers nicht geerbt → überall gleich (HSTS ohne Unterdomains: nicht alle haben ein Zertifikat)
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
}
zd_nginx_tls() {   # zd_nginx_tls NAMEN
    local c v6=""; c=$(zd_cert_dir); [ -s /proc/net/if_inet6 ] && v6=1
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $1;"
    echo "    ssl_certificate $c/fullchain.pem;"; echo "    ssl_certificate_key $c/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
}
zd_nginx_text() {   # zd_nginx_text DOMAIN MIT_TLS(0|1) → nginx-Block
    local d=$1 tls=${2:-0} v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Zweit-Domain $d (nicht von Hand ändern; neu: ghostnode zweitdomain an $d)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $d www.$d;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://$d\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"HTTPS-Zertifikat fehlt noch (ghostnode zweitdomain an $d).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"; zd_nginx_tls "www.$d"; zd_nginx_sec; echo "    return 301 https://$d\$request_uri;"; echo "}"
    echo "server {"; zd_nginx_tls "$d"; zd_nginx_sec
    echo "    access_log /var/log/nginx/ghostnode-zweitdomain.access.log;"; echo "    error_log /var/log/nginx/ghostnode-zweitdomain.error.log;"
    echo "    client_max_body_size 70m;"
    # wie der Haupt-Block der Webseite (Block gn-web, nginx_site … web): Live-Dienst, alte Adresse, data/ nie, Fehlerseiten, Apache dahinter
    echo "    location /live/ {"
    echo "        proxy_pass http://127.0.0.1:${LIVE_PORT:-18090};"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_read_timeout 3600s;"
    echo "        proxy_send_timeout 3600s;"
    echo "    }"
    echo "    location = /con.php { return 301 /conplan.php\$is_args\$args; }"
    echo "    location ^~ /data/ { return 404; }"
    if [ -n "${WEB_DIR:-}" ]; then
        echo "    error_page 413 /__gn_err/413.html;"; echo "    error_page 500 /__gn_err/500.html;"; echo "    error_page 502 /__gn_err/502.html;"
        echo "    error_page 503 /__gn_err/503.html;"; echo "    error_page 504 /__gn_err/504.html;"
        echo "    location ^~ /__gn_err/ { internal; alias $WEB_DIR/errors/; add_header Cache-Control \"no-store\" always; add_header X-Robots-Tag \"noindex\" always; }"
    fi
    echo "    location / {"
    echo "        proxy_pass http://127.0.0.1:${BACKEND_PORT:-18080};"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_set_header X-Forwarded-Proto \$scheme;"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_hide_header Upgrade;"
    echo "        proxy_read_timeout 120s;"
    [ -e "${TEMPO_BROTLI_CONF:-/etc/nginx/conf.d/90-ghostnode-tempo-brotli.conf}" ] && echo '        proxy_set_header Accept-Encoding "";'
    echo "    }"
    echo "}"
}
zd_name_taken() {   # zd_name_taken DOMAIN → 0, wenn ein ANDERER nginx-Block den Namen schon bedient (Name auf die Ausgabe)
    local f n d=$1 hit=1
    for f in "$ZD_NGINX_DIR"/sites-enabled/* "$ZD_NGINX_DIR"/conf.d/*.conf; do
        [ -f "$f" ] || continue; [ "${f##*/}" = "$ZD_SITE" ] && continue
        for n in "$d" "www.$d"; do
            if grep -E '^[[:space:]]*server_name[[:space:]]' "$f" 2>/dev/null | tr -d ';' | tr -s ' \t' '\n\n' | grep -qxF "$n"; then echo "${f##*/}"; hit=0; break 2; fi
        done
    done
    return $hit
}
zd_nginx() {   # zd_nginx DOMAIN – schreiben, nginx -t, bei Fehler zurücknehmen; Neuladen nur bei Änderung
    local d=$1 f="$ZD_NGINX_DIR/sites-available/$ZD_SITE" l="$ZD_NGINX_DIR/sites-enabled/$ZD_SITE" bak='' tls=0 new
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    zd_tls "$d" && tls=1
    install -d -m 0755 "$ZD_NGINX_DIR/sites-available" "$ZD_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    new=$(mktemp); zd_nginx_text "$d" "$tls" > "$new"
    if [ -f "$f" ] && [ -L "$l" ] && cmp -s "$new" "$f"; then rm -f "$new"; return 0; fi
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    cat "$new" > "$f"; chmod 644 "$f"; rm -f "$new"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $d fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 1 ]; then ok "nginx: https://$d → Webseite (www → $d)"; else ok "nginx: $d (HTTP, noch ohne Zertifikat)"; fi
}
zd_nginx_off() {   # Block entfernen (Zertifikat bleibt), nginx -t, bei Fehler zurück
    local f="$ZD_NGINX_DIR/sites-available/$ZD_SITE" l="$ZD_NGINX_DIR/sites-enabled/$ZD_SITE" bak=''
    [ -e "$f" ] || [ -L "$l" ] || return 0
    [ -f "$f" ] && { bak=$(mktemp); cp -p "$f" "$bak"; }
    rm -f "$l" "$f"
    if command -v nginx >/dev/null && ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        [ -n "$bak" ] && { cp -p "$bak" "$f"; ln -sf "$f" "$l"; }; rm -f "$bak"
        die "nginx-Konfiguration nach dem Entfernen fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || true
    ok "nginx: Block der Zweit-Domain entfernt"
}

# ---- PHP-FPM-Umgebung: die Webseite kennt den zusätzlichen Host nur aus der Server-Einstellung (GN_ALT_DOMAIN)
zd_pool_file() { echo "${ZD_POOL:-/etc/php/$(php_ver)/fpm/pool.d/ghostnode.conf}"; }
zd_pool_line() {   # wird von setup_web beim Schreiben des Pools aufgerufen: Zeile nur, wenn die Zweit-Domain eingerichtet ist
    zd_load; [ -n "$ZD_DOMAIN" ] && [ "$ZD_APPLIED" = 1 ] && printf 'env[GN_ALT_DOMAIN] = "%s"\n' "$ZD_DOMAIN"
    return 0
}
zd_pool_sync() {   # zd_pool_sync DOMAIN|'' – Zeile setzen/entfernen, PHP-FPM nur bei Änderung neu laden
    local want=${1:-} p cur line=""; p=$(zd_pool_file)
    [ -f "$p" ] || { [ -z "$want" ] || warn "PHP-FPM-Pool nicht gefunden ($p) – die Webseite kennt den Namen erst nach: ghostnode update"; return 0; }
    [ -z "$want" ] || line=$(printf 'env[GN_ALT_DOMAIN] = "%s"' "$want")
    cur=$(grep -m1 '^env\[GN_ALT_DOMAIN\]' "$p" 2>/dev/null || true)
    [ "$cur" = "$line" ] && return 0
    local tmp; tmp=$(mktemp); grep -v '^env\[GN_ALT_DOMAIN\]' "$p" > "$tmp" || true
    [ -z "$line" ] || printf '%s\n' "$line" >> "$tmp"
    cat "$tmp" > "$p"; rm -f "$tmp"
    svc reload "php$(php_ver)-fpm" 2>/dev/null || svc restart "php$(php_ver)-fpm" 2>/dev/null || true
    if [ -n "$want" ]; then ok "Webseite: $want als zusätzlicher Host erlaubt (GN_ALT_DOMAIN)"; else ok "Webseite: zusätzlicher Host entfernt"; fi
}

# ---- Mastodon: ALTERNATE_DOMAINS (nur dieser Name wird ergänzt/entfernt, andere Einträge bleiben)
zd_mastodon() {   # zd_mastodon add|del DOMAIN
    declare -F mstdn_installed >/dev/null && mstdn_installed || return 0
    mstdn_load
    [ -f "$MSTDN_ENV" ] || return 0
    local mode=$1 d=$2 cur item out=() have=0 new
    cur=$(mstdn_env_get ALTERNATE_DOMAINS)
    local IFS=,; for item in $cur; do
        item=${item// /}; [ -n "$item" ] || continue
        if [ "$item" = "$d" ]; then have=1; [ "$mode" = add ] && out+=("$item"); else out+=("$item"); fi
    done
    [ "$mode" = add ] && [ "$have" = 0 ] && out+=("$d")
    new="${out[*]}"; unset IFS
    new=$(printf '%s' "$new" | tr ' ' ',')
    if mstdn_env_put ALTERNATE_DOMAINS "$new"; then
        if is_active "$MSTDN_UNIT"; then
            mstdn_run_log mstdn_dc up -d --force-recreate web sidekiq streaming || warn "Mastodon ließ sich nicht neu starten – Protokoll: $MSTDN_LOG"
        fi
        ok "Mastodon: ALTERNATE_DOMAINS ${new:-(leer)}"
    fi
    return 0
}

# ---- Ablauf
zd_apply() {   # zd_apply DOMAIN → 0 = eingerichtet, 3 = DNS zeigt noch nicht hierher (nichts geändert)
    local d=$1 t
    [ "${FRONT:-nginx}" = nginx ] || die "Die Zweit-Domain braucht nginx vorne (Rolle mit nginx)."
    if ! zd_dns_report "$d" >/dev/null; then return 3; fi
    t=$(zd_name_taken "$d") && die "$d wird schon von einem anderen nginx-Block bedient ($t) – dafür ist die Zweit-Domain nicht gedacht."
    step "Zweit-Domain $d"
    zd_nginx "$d"      # erst HTTP (ACME), dann Zertifikat, dann HTTPS
    zd_cert "$d"
    zd_nginx "$d"
    ZD_DOMAIN=$d; ZD_APPLIED=1; [ -n "${ZD_SINCE:-}" ] || ZD_SINCE=$(date +%F); zd_save
    zd_pool_sync "$d"
    zd_mastodon add "$d"
    if zd_tls "$d"; then ok "Zweit-Domain eingerichtet: https://$d (Prüfung: ghostnode zweitdomain status)"; else warn "Zweit-Domain: Zertifikat fehlt noch – nginx antwortet vorläufig nur mit einem Hinweis. Erneut: ghostnode zweitdomain an $d"; fi
    return 0
}
zd_an() {
    local d; d=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z'); d=${d%.}
    zd_domain_ok "$d" || die "Ungültige Zweit-Domain „${1:-}“: $(zd_domain_why "$d") – Aufruf: ghostnode zweitdomain an DOMAIN"
    zd_load
    [ -z "$ZD_DOMAIN" ] || [ "$ZD_DOMAIN" = "$d" ] || die "Zweit-Domain ist schon auf $ZD_DOMAIN eingestellt – zuerst: ghostnode zweitdomain aus"
    local rc=0; zd_apply "$d" || rc=$?
    if [ "$rc" = 3 ]; then
        ZD_DOMAIN=$d; [ -z "${ZD_SINCE:-}" ] && ZD_SINCE=$(date +%F); zd_save   # nur vormerken (ZD_APPLIED bleibt, wie es war)
        echo "⚠ DNS zeigt noch nicht hierher – $d ist vorgemerkt (wartet auf DNS). Eingerichtet wurde nichts: kein Zertifikat, kein nginx, keine PHP-Umgebung, kein Mastodon."
        zd_dns_report "$d"; zd_dns_hint "$d"
        echo "  Sobald DOMAIN und www.DOMAIN hierher zeigen, richtet „ghostnode update“ alles automatisch ein (oder erneut: ghostnode zweitdomain an $d)."
        return 0
    fi
    return "$rc"
}
zd_aus() {
    zd_load
    [ -n "$ZD_DOMAIN" ] || { ok "Zweit-Domain ist aus (nichts zu tun)"; return 0; }
    local d=$ZD_DOMAIN
    step "Zweit-Domain $d ausschalten"
    zd_nginx_off
    zd_pool_sync ""
    zd_mastodon del "$d"
    ZD_DOMAIN=""; ZD_APPLIED=""; ZD_SINCE=""; zd_save
    ok "Zweit-Domain aus. Das Zertifikat bleibt liegen (entfernen: certbot delete --cert-name $ZD_CERT, dazu $ZD_HOOK löschen)."
}
zd_update() {   # ghostnode update: eingeschaltete/vorgemerkte Zweit-Domain einrichten bzw. nachziehen – nur wenn der DNS stimmt, sonst Hinweis und nichts ändern
    zd_load; [ -n "$ZD_DOMAIN" ] || return 0
    local rc=0; zd_apply "$ZD_DOMAIN" || rc=$?
    if [ "$rc" = 3 ]; then warn "Zweit-Domain $ZD_DOMAIN: DNS zeigt noch nicht hierher – nichts geändert (Details: ghostnode zweitdomain status)"; return 0; fi
    return "$rc"
}
zd_selftest() {   # zd_selftest NAME ERWARTET → Zeile; Rückgabe 0 = ok. curl --resolve NAME:443:127.0.0.1 (prüft diesen Server, unabhängig vom DNS)
    local n=$1 want=$2 r code ver loc
    command -v curl >/dev/null || { echo "  – $n: curl fehlt, übersprungen"; return 0; }
    r=$(curl -sS -o /dev/null --max-time 10 --resolve "$n:443:127.0.0.1" -w '%{http_code} %{ssl_verify_result} %{redirect_url}' "https://$n/" 2>/dev/null || true)
    code=$(awk '{print $1}' <<<"$r"); ver=$(awk '{print $2}' <<<"$r"); loc=$(awk '{print $3}' <<<"$r")
    [ -n "$code" ] || code=000
    if [ "$code" = "$want" ] && [ "${ver:-1}" = 0 ]; then
        if [ "$want" = 301 ]; then [ "$loc" = "https://${n#www.}/" ] && { echo "  ✔ https://$n/ → HTTP 301 nach $loc, Zertifikat passt"; return 0; }
        else echo "  ✔ https://$n/ → HTTP $code, Zertifikat passt"; return 0; fi
    fi
    echo "  ✖ https://$n/ → HTTP $code (erwartet $want), Zertifikat ${ver:-?} (0 = passt)${loc:+, Ziel $loc}"; return 1
}
zd_mail_dns() {   # DNS-Einträge für Mail unter der Zweit-Domain – nur als Text (Mailcow wird hier NICHT eingerichtet)
    local d=$1 mh; mh=mail.$d
    cat <<EOF
Mail unter $d (wird NICHT automatisch eingerichtet) – DNS-Einträge beim Anbieter, wenn $d auch Mail-Adressen bekommen soll:
  $d.                 MX    10 $mh.
  $mh.            A     <IP dieses Servers>      (bei „* A“ schon abgedeckt)
  $d.                 TXT   "v=spf1 mx -all"
  _dmarc.$d.          TXT   "v=DMARC1; p=quarantine; adkim=s; aspf=s"
  dkim._domainkey.$d. TXT   (Schlüssel entsteht erst, wenn die Domain in Mailcow angelegt ist: ghostnode mailcow domain $d – zeigt den Wert)
  Rückwärts-Eintrag (PTR) der Server-IP und das Mailcow-Zertifikat für $mh sind getrennt zu klären (ghostnode mailcow status).
EOF
}
zd_status() {
    zd_load
    step "Zweit-Domain"
    if [ -z "$ZD_DOMAIN" ]; then
        echo "  Zweit-Domain: aus (Vorgabe) – einschalten: ghostnode zweitdomain an DOMAIN  (DNS beim Anbieter: @ A und * A auf diesen Server)"
        return 0
    fi
    local d=$ZD_DOMAIN bis f="$ZD_NGINX_DIR/sites-available/$ZD_SITE" dnsok=0 st=0
    echo "  Zweit-Domain: $d${ZD_SINCE:+ (seit $ZD_SINCE)} – $([ "$ZD_APPLIED" = 1 ] && echo 'eingerichtet' || echo 'vorgemerkt – wartet auf DNS bzw. auf „ghostnode update“')"
    echo "  DNS (öffentlich, dieser Server: $(zd_local_ips | paste -sd' ' -)):"
    if zd_dns_report "$d"; then dnsok=1; fi
    if zd_tls "$d"; then bis=$(zd_cert_until); echo "  Zertifikat: ja, gültig bis ${bis:-?} (Namen: $(zd_cert_names | paste -sd' ' -))"
    else echo "  Zertifikat: fehlt (oder deckt $d/www.$d nicht ab) – ghostnode zweitdomain an $d"; fi
    if [ -f "$f" ] && [ -L "$ZD_NGINX_DIR/sites-enabled/$ZD_SITE" ] && { ! command -v nginx >/dev/null || nginx -t >/dev/null 2>&1; } && is_active nginx; then echo "  nginx: aktiv (Block $ZD_SITE)"
    else echo "  nginx: Block fehlt/nicht aktiv"; st=1; fi
    if [ "$ZD_APPLIED" = 1 ] && zd_tls "$d" && [ "$st" = 0 ]; then
        echo "  Selbsttest (curl --resolve auf diesen Server):"
        zd_selftest "$d" 200 || st=1
        zd_selftest "www.$d" 301 || st=1
    fi
    if declare -F mstdn_installed >/dev/null && mstdn_installed; then mstdn_load; echo "  Mastodon: ALTERNATE_DOMAINS=$(mstdn_env_get ALTERNATE_DOMAINS)"; fi
    [ "$dnsok" = 1 ] || warn "DNS zeigt noch nicht hierher – $d greift erst, wenn der Name auf diesen Server zeigt (ghostnode update richtet es dann ein)"
    [ "$dnsok" = 0 ] || [ "$ZD_APPLIED" != 1 ] || [ "$st" = 0 ] || fail "Zweit-Domain $d: nicht vollständig – ghostnode zweitdomain an $d"
    echo; zd_mail_dns "$d"
}
cmd_zweitdomain() {   # ghostnode zweitdomain [status|an DOMAIN|aus]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) zd_status ;;
        an|on|ein) zd_an "${pos[1]:-}" ;;
        aus|off) zd_aus ;;
        *) die "Aufruf: ghostnode zweitdomain [status|an DOMAIN|aus]" ;;
    esac
}
# <<< gn-zweitdomain
