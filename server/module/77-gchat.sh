# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-gchat: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-gchat (💬 Browser-Chat: eigene Adresse dm.<domain> mit Einlass – Tests: tools/tests/gchat_root_test.sh, tools/tests/gchat_tor_test.php)
# Eigene Umsetzung. Gelesen, nichts übernommen: nginx-Doku „location“, „ngx_http_fastcgi_module“, „add_header“.
#   Wozu    Die Schlüssel des verschlüsselten Chats liegen im Speicher des Browsers, gebunden an die Adresse. Eigene Adresse = eine Lücke auf
#           irgendeiner anderen Seite der Webseite kommt nicht an sie heran.
#   nginx   liefert dort NUR die Dateien aus $WEB_DIR/inc/data/gchat-files.txt (PHP direkt an den Pool der Webseite, Rest als Datei), sonst 404.
#           Kein Zugriffsprotokoll (der Einlass-Link trägt ein Ticket), Fehlerprotokoll nur „crit“ (keine Adressen mit Kennungen). Kein Apache.
#   Zugang  inc/modules/gchat_tor.php (Ticket von der Hauptseite, eigenes Cookie). Der Schalter in der Zentrale ist getrennt und Standard AUS.
#   DNS     A-Eintrag „dm“ → dieser Server (oder Wildcard). Fehlt er: nur eine Meldung, „ghostnode update“ läuft normal weiter.
#   Befehl  ghostnode gchat [status|einrichten|update|entfernen] [--host=dm.DOMAIN]   (install/remove gehen auch)
GCH_ENV=${GCH_ENV:-$CONF_DIR/gchat.env}
GCH_NGINX_DIR=${GCH_NGINX_DIR:-/etc/nginx}
GCH_LE_LIVE=${GCH_LE_LIVE:-/etc/letsencrypt/live}
GCH_SOCK=${GCH_SOCK:-/run/php/ghostnode.sock}     # PHP-Pool der Webseite (gn-web)
GCH_ACME=${GCH_ACME:-/var/www/letsencrypt}
GCH_NAME=ghostnode-gchat
gch_val() { [ -f "$GCH_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GCH_ENV" | tail -n 1; }   # Wert lesen, ohne die Datei auszuführen
gch_opt() { local a; for a in "${ARGS[@]}"; do case "$a" in "--$1="*) printf '%s' "${a#--"$1"=}"; return 0 ;; esac; done; return 0; }
gch_host() {   # --host= > gespeichert > dm.<domain>; nie die Adresse der Webseite selbst
    local h a; for a in "${ARGS[@]}"; do [ "$a" != "--host=" ] || die "--host= ist leer – nichts geändert."; done
    h=$(gch_opt host); [ -n "$h" ] || h=$(gch_val GCHAT_HOST); [ -n "$h" ] || h="dm.$DOMAIN"
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    [[ "$h" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "Ungültige Chat-Adresse: $h"
    [ "$h" != "$DOMAIN" ] && [ "$h" != "www.$DOMAIN" ] || die "Die Chat-Adresse muss eine EIGENE Adresse sein, nicht die der Webseite ($h)."
    printf '%s' "$h"
}
gch_collision() {   # gch_collision HOST → 0 = ein ANDERER nginx-Block bedient diesen Namen schon (Fundstelle auf stdout)
    local f
    for f in "$GCH_NGINX_DIR"/sites-enabled/* "$GCH_NGINX_DIR"/conf.d/*.conf; do
        [ -f "$f" ] && [ "${f##*/}" != "$GCH_NAME.conf" ] || continue
        if awk -v h="$1" '{ sub(/#.*/, "") } /(^|[;{}])[ \t]*server_name[ \t]/ { on = 1 } on { line = $0; gsub(/;/, " ; ", line); n = split(line, w, /[ \t{}]+/); for (i = 1; i <= n; i++) { if (w[i] == ";") on = 0; else if (on && tolower(w[i]) == h) found = 1 } } END { exit !found }' "$f"; then printf '%s' "$f"; return 0; fi
    done
    return 1
}
gch_installed() { [ -f "$GCH_ENV" ] && [ "$(gch_val GCHAT_AUS)" != 1 ]; }
gch_removed() { [ "$(gch_val GCHAT_AUS)" = 1 ]; }
gch_files() {   # gch_files ART → Pfade aus der einen Liste (nur geprüfte Formen)
    local f="${WEB_DIR:-/nonexistent}/inc/data/gchat-files.txt"
    [ -f "$f" ] || return 0
    case "$1" in
        php) sed -n 's/^php \(gchat[a-z-]*\.php\)$/\1/p' "$f" ;;
        *) sed -nE "s#^$1 (assets/(js|css|img)/([a-z0-9_-]+/)?[a-z0-9_-]+\.(js|css|png|webp|svg))\$#\1#p" "$f" ;;
    esac
}
gch_web_ready() { [ -f "${WEB_DIR:-/nonexistent}/gchat.php" ] && [ -n "$(gch_files php)" ]; }
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
gch_env_write() {   # gch_env_write HOST AUS
    local GCHAT_HOST=$1 GCHAT_AUS=$2
    [ -n "$GCHAT_HOST" ] || { warn "Browser-Chat: keine Adresse – gchat.env bleibt unverändert."; return 1; }
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$GCH_ENV" GCHAT_HOST GCHAT_AUS )
    chmod 640 "$GCH_ENV"
}
# shellcheck disable=SC2034   # kv_upsert liest die Werte über den Namen (Block gn-voice)
gch_web_env() {   # gch_web_env HOST|'' – die Webseite kennt die Chat-Adresse (PHP-FPM-Pool + web.env); leer entfernt sie
    local GN_GCHAT_HOST=${1:-} pv pool ch=0
    pv=$(php_ver 2>/dev/null) || pv=""
    pool=${GCH_POOL:-/etc/php/$pv/fpm/pool.d/ghostnode.conf}
    if [ -n "$pv" ] && [ -f "$pool" ] && kv_upsert "$pool" pool GN_GCHAT_HOST; then ch=1; fi
    [ -f "$CONF_DIR/web.env" ] && { kv_upsert "$CONF_DIR/web.env" env GN_GCHAT_HOST || true; }
    if [ "$ch" = 1 ]; then svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null || true; fi
    return 0
}
gch_cert() {   # eigenes Zertifikat (Webroot); ohne DNS nur eine Meldung → 0 da, 1 fehlt
    local host=$1 out
    [ -s "$GCH_LE_LIVE/$host/fullchain.pem" ] && [ -s "$GCH_LE_LIVE/$host/privkey.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode gchat einrichten"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host. Später: ghostnode certs, dann ghostnode gchat einrichten"; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$GCH_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode gchat einrichten"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
gch_nginx_php() {   # gch_nginx_php DATEI HOST MAXBODY
    echo "    location = /$1 {"
    echo "        client_max_body_size $3;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/$1;"
    echo "        fastcgi_param SCRIPT_NAME /$1;"
    echo "        fastcgi_param DOCUMENT_ROOT $WEB_DIR;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_param GN_GCHAT_HOST $2;"
    echo "        fastcgi_pass unix:$GCH_SOCK;"
    echo "        fastcgi_read_timeout 120s;"
    echo "    }"
}
gch_nginx_static() {   # gch_nginx_static PFAD MIME HSTS
    echo "    location = /$1 {"
    echo "        limit_except GET { deny all; }"
    echo "        alias $WEB_DIR/$1;"
    echo "        types { }"
    echo "        default_type \"$2\";"
    echo "        add_header Strict-Transport-Security \"$3\" always;"
    echo "        add_header X-Content-Type-Options nosniff always;"
    echo "        add_header Referrer-Policy no-referrer always;"
    echo "        add_header Cross-Origin-Resource-Policy same-origin always;"
    echo "        add_header Content-Security-Policy \"default-src 'none'; require-trusted-types-for 'script'\" always;"
    echo "        add_header Cache-Control \"no-cache\" always;"
    echo "    }"
}
gch_nginx_conf() {   # gch_nginx_conf HOST TLS(0|1) → vhost; ohne Zertifikat nur ACME + 503 (nie unverschlüsselt)
    local host=$1 v6='' cert="$GCH_LE_LIVE/$1" f hsts; [ -s /proc/net/if_inet6 ] && v6=1
    hsts="max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')"
    echo "# erzeugt von ghostnode-root.sh – 💬 Browser-Chat für $host (nicht von Hand ändern, „ghostnode gchat einrichten“ schreibt neu)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$GCH_NAME.error.log crit;"
    echo "    location /.well-known/acme-challenge/ { root $GCH_ACME; }"
    if [ "$2" = 1 ]; then echo "    location / { return 301 https://$host/gchat.php; }"; else echo "    location / { return 503; }"; fi   # festes Ziel: nichts aus der Anfrage (sonst %0d%0a → eigene Kopfzeilen)
    echo "}"
    [ "$2" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"$hsts\" always;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$GCH_NAME.error.log crit;"
    echo "    client_max_body_size 1k;"
    echo "    location = / { return 302 https://$host/gchat.php; }"
    while IFS= read -r f; do
        case "$f" in gchatapi.php) gch_nginx_php "$f" "$host" 20m ;; *) gch_nginx_php "$f" "$host" 4k ;; esac
    done < <(gch_files php)
    while IFS= read -r f; do gch_nginx_static "$f" "text/javascript; charset=utf-8" "$hsts"; done < <(gch_files js)
    while IFS= read -r f; do gch_nginx_static "$f" "text/css; charset=utf-8" "$hsts"; done < <(gch_files css)
    while IFS= read -r f; do
        case "$f" in *.png) gch_nginx_static "$f" image/png "$hsts" ;; *.webp) gch_nginx_static "$f" image/webp "$hsts" ;; *.svg) gch_nginx_static "$f" image/svg+xml "$hsts" ;; esac
    done < <(gch_files img)
    echo "    location / { return 404; }"
    echo "}"
}
gch_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter) → 0 ok, 1 Fehler
    local host=$1 f="$GCH_NGINX_DIR/sites-available/$GCH_NAME.conf" l="$GCH_NGINX_DIR/sites-enabled/$GCH_NAME.conf" bak='' tls=0 why
    command -v nginx >/dev/null || { warn "Browser-Chat: nginx fehlt – zuerst: ghostnode install"; return 1; }
    [ -s "$GCH_LE_LIVE/$host/fullchain.pem" ] && [ -s "$GCH_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$GCH_NGINX_DIR/sites-available" "$GCH_NGINX_DIR/sites-enabled" "$GCH_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    gch_nginx_conf "$host" "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        warn "Browser-Chat: nginx-Konfiguration für $host fehlerhaft – zurückgenommen: $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "Browser-Chat: nginx ließ sich nicht neu laden."; return 1; }
    [ "$tls" = 1 ] && ok "nginx: https://$host/ → nur die Chat-Dateien (sonst 404, kein Zugriffsprotokoll)" || warn "nginx: $host noch ohne Zertifikat – nur 503 (DNS prüfen, dann: ghostnode gchat einrichten)"
    return 0
}
gch_dns_hint() { echo "DNS: A-Eintrag „${1%%.*}“ ($1) → $(public_ip 2>/dev/null) (oder Wildcard „*“)"; }
gch_apply() {   # gemeinsamer Teil von einrichten und update: Umgebung, Zertifikat, nginx – wiederholbar
    local host=$1 other
    [ -n "$host" ] || return 1
    if other=$(gch_collision "$host"); then warn "Browser-Chat: $host wird schon von $other bedient – nichts geändert. Andere Adresse: ghostnode gchat einrichten --host=NAME"; return 1; fi
    gch_env_write "$host" 0 || return 1
    gch_web_env "$host"
    if dns_ok "$host"; then gch_cert "$host" || true
    else warn "Browser-Chat: $host zeigt (noch) nicht auf diesen Server – $(gch_dns_hint "$host"). Danach: ghostnode gchat einrichten (oder ghostnode update)."; fi
    gch_nginx "$host"
}
gch_install() {
    local host; host=$(gch_host) || return 1; [ -n "$host" ] || return 1
    step "💬 Browser-Chat – $host"
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    [ "${FRONT:-nginx}" = nginx ] || die "Der Browser-Chat braucht nginx vorne."
    gch_web_ready || die "Die Webseite auf diesem Server kennt den Browser-Chat noch nicht – zuerst: ghostnode update"
    gch_apply "$host" || return 1
    echo "  Nächste Schritte:"
    dns_ok "$host" 2>/dev/null || echo "   • $(gch_dns_hint "$host") – danach erneut: ghostnode gchat einrichten"
    echo "   • Prüfen: ghostnode gchat status"
    echo "   • Einschalten: Admin-Zentrale → Server → „Browser-Chat“ (Standard aus, Selbsttest vorher)"
}
gch_update() {
    gch_installed || return 0
    gch_web_ready || { warn "Browser-Chat: Dateien der Webseite fehlen – nginx unverändert."; return 1; }
    step "💬 Browser-Chat"
    local host; host=$(gch_host) || return 1
    gch_apply "$host"
}
gch_auto() {   # aus „install“/„update“: vorhandenen Stand nachziehen; neu einrichten nur, wenn der DNS schon passt; abgewählt bleibt abgewählt
    gch_removed && return 0
    gch_web_ready || return 0
    [ "${FRONT:-nginx}" = nginx ] && [ -n "${DOMAIN:-}" ] || return 0
    if gch_installed; then ( gch_update ) || warn "Browser-Chat: nicht aktualisiert – Details: $0 gchat status"; return 0; fi
    local host; host=$(gch_host) || return 0; [ -n "$host" ] || return 0
    if dns_ok "$host"; then ( gch_install ) || warn "Browser-Chat: nicht eingerichtet – Details: $0 gchat status"
    else ok "Browser-Chat (optional, noch nicht eingerichtet): $(gch_dns_hint "$host"), dann: ghostnode gchat einrichten"; fi
    return 0
}
gch_code() {   # gch_code HOST PFAD → HTTP-Status über diesen Server (Zertifikat wird geprüft)
    curl -s -o /dev/null -m 8 -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1/$2" 2>/dev/null || true
}
gch_status() {
    local host; host=$(gch_host) || return 1
    step "💬 Browser-Chat"
    if ! gch_installed; then warn "nicht eingerichtet – ghostnode gchat einrichten"; return 0; fi
    ok "Adresse: $host"
    dns_ok "$host" 2>/dev/null && ok "DNS zeigt hierher" || warn "DNS zeigt nicht hierher – $(gch_dns_hint "$host")"
    if [ -s "$GCH_LE_LIVE/$host/fullchain.pem" ]; then ok "Zertifikat vorhanden"; else warn "kein Zertifikat für $host – ghostnode gchat einrichten"; return 0; fi
    [ -f "$GCH_NGINX_DIR/sites-enabled/$GCH_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode gchat einrichten"
    [ "$(gch_code "$host" index.php)" = 404 ] && ok "andere Seiten: 404" || warn "Prüfung „andere Seiten = 404“ nicht bestanden"
    [ "$(gch_code "$host" gchatapi.php)" = 405 ] && ok "Schnittstelle antwortet" || warn "Schnittstelle antwortet nicht wie erwartet (Status $(gch_code "$host" gchatapi.php))"
    case "$(gch_code "$host" gchat.php)" in
        503) ok "Seite antwortet (Schalter in der Zentrale: aus)" ;;
        200|303) ok "Seite antwortet (Schalter in der Zentrale: an)" ;;
        *) warn "gchat.php antwortet nicht wie erwartet" ;;
    esac
}
gch_check() {   # für „ghostnode check“ (nur lesen)
    gch_installed || return 0
    local host; host=$(gch_host) || return 0
    [ -f "$GCH_NGINX_DIR/sites-enabled/$GCH_NAME.conf" ] && ok "Browser-Chat: $host eingerichtet" || fail "Browser-Chat: nginx-Block fehlt – ghostnode gchat einrichten"
}
gch_web_switch_off() {   # Schalter „gchat_enabled“ der Webseite aus (Tests ersetzen die Funktion)
    [ -n "${WEB_DIR:-}" ] && [ -f "$WEB_DIR/inc/core/common.php" ] && command -v php >/dev/null 2>&1 || return 1
    # shellcheck disable=SC2016   # PHP-Code, keine Shell-Variablen
    GN_GCH_WEB=$WEB_DIR runuser -u "${APP_USER:-ghostnode}" -- timeout 20 php -d display_errors=0 -r '
        chdir(getenv("GN_GCH_WEB")); $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        require_once "inc/core/common.php"; require_once "inc/core/site.php"; set_setting("gchat_enabled", "0"); echo "ok";' >/dev/null 2>&1
}
gch_cert_remove() {   # nur das eigene Zertifikat: gleicher Name, gilt nur für diese Adresse, von keinem anderen Dienst benutzt
    local host=$1 pem="$GCH_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | sort -u || true)
    used=$(grep -RlF "/live/$host/" "$GCH_NGINX_DIR/sites-enabled" "$GCH_NGINX_DIR/conf.d" "${GCH_APACHE_DIR:-/etc/apache2/sites-enabled}" 2>/dev/null | head -n 1 || true)
    if [ "$host" != ghostnode ] && [ "$names" = "DNS:$host" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt (geteilt, noch benutzt${used:+ in $used} oder nicht eindeutig) – bei Bedarf von Hand: certbot delete --cert-name $host"; fi
}
gch_remove() {   # Schalter aus, vhost, Werte der Webseite und eigenes Zertifikat weg; Daten in der Datenbank bleiben
    # Nur die GESPEICHERTE Adresse: ein abweichendes --host= dürfte sonst ein fremdes Zertifikat treffen
    local host a; host=$(gch_val GCHAT_HOST)
    [[ "$host" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || { warn "Browser-Chat: keine gespeicherte Adresse ($GCH_ENV) – nichts entfernt."; return 1; }
    for a in "${ARGS[@]}"; do
        case "$a" in --host=*) [ "$(printf '%s' "${a#--host=}" | tr 'A-Z' 'a-z')" = "$host" ] || die "„entfernen“ gilt nur für die eingerichtete Adresse $host – nichts geändert." ;; esac
    done
    step "💬 Browser-Chat entfernen"
    if [ -f "$GCH_NGINX_DIR/sites-available/$GCH_NAME.conf" ]; then
        rm -f "$GCH_NGINX_DIR/sites-enabled/$GCH_NAME.conf" "$GCH_NGINX_DIR/sites-available/$GCH_NAME.conf"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    fi
    if gch_web_switch_off; then ok "Schalter in der Zentrale ausgeschaltet"
    else warn "Schalter ließ sich nicht setzen – bitte in der Zentrale (Server → „Browser-Chat“) ausschalten."; fi
    gch_web_env ''
    gch_cert_remove "$host"
    gch_env_write "$host" 1 || return 1
    ok "nginx-Block entfernt – „ghostnode update“ richtet ihn nicht wieder ein. Daten in der Datenbank bleiben (Mitglieder löschen sie unter „Mein Bereich → Datenschutz“). Wieder an: ghostnode gchat einrichten"
}
cmd_gchat() {   # ghostnode gchat [status|einrichten|update|entfernen] [--host=…]
    local pos=() a use="Aufruf: ghostnode gchat [status|einrichten|update|entfernen] [--host=dm.DOMAIN]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --host=*) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) gch_status ;;
        einrichten|install|an) gch_install || exit 1 ;;
        update) gch_update || exit 1 ;;
        entfernen|remove|aus) gch_remove || exit 1 ;;
        *) die "$use" ;;
    esac
}
# <<< gn-gchat
