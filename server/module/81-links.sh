# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-links: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-links (🔗 GhostLinks: eigene Kurz-Domain für Kurzlinks – Tests: tools/tests/links_root_test.sh)
# Eigene Umsetzung. Gelesen, nichts übernommen: nginx-Doku „server_name“ (Wildcard), „ngx_http_ssl_module“ (ssl_reject_handshake), „return“.
#   Wozu    Kurze Adressen für QR-Codes und Aushänge. Die Kurz-Domain liefert NUR die Links (l.php), ihre Stilvorlage und robots.txt; „/“ leitet
#           auf links.php der Webseite, feste Wörter wie /home oder /index.php auf ihre Seite (GL_SEITEN in ghostlinks.php) – keine andere Seite der Webseite, keine Sitzung, keine Cookies, kein Zugriffsprotokoll. Unterdomains: 444 bzw. kein TLS.
#   DNS     A-Eintrag für die Domain (und wahlweise www) → dieser Server. Fehlt er: nur eine Meldung, „ghostnode update“ läuft weiter.
#   Befehl  ghostnode links [status|einrichten|update|entfernen] [--domain=NAME]   (ohne --domain= gilt die gespeicherte)
#   Namen   ghostnode links name [liste|setzen NAME --ziel=URL [--did=DID|--did=aus]|entfernen NAME]: NAME.<Kurz-Domain> leitet per 302
#           auf das Ziel; mit DID zusätzlich /.well-known/atproto-did (AT-Protokoll-Handle, atproto.com/specs/handle – gelesen, nichts
#           übernommen). Liste $LNK_NAMEN („name ziel did|-“), eigener nginx-Block und eigenes Zertifikat je Name. DNS: A-Eintrag NAME oder *.
LNK_ENV=${LNK_ENV:-$CONF_DIR/links.env}
LNK_NGINX_DIR=${LNK_NGINX_DIR:-/etc/nginx}
LNK_LE_LIVE=${LNK_LE_LIVE:-/etc/letsencrypt/live}
LNK_SOCK=${LNK_SOCK:-/run/php/ghostnode.sock}     # PHP-Pool der Webseite (gn-web)
LNK_ACME=${LNK_ACME:-/var/www/letsencrypt}
LNK_NAME=ghostnode-links
LNK_NAMEN=${LNK_NAMEN:-$CONF_DIR/links.namen}
LNK_CERTS=${LNK_CERTS:-$CONF_DIR/links.certs}   # Namen, deren Zertifikat GhostLinks selbst geholt hat
lnk_val() { [ -f "$LNK_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$LNK_ENV" | tail -n 1; }   # Wert lesen, ohne die Datei auszuführen
# Kamera für links.php (Scanner) in Apache erlauben: vorhandene Einrichtungen, bei denen „ghostnode update“ die Datei nicht neu
# schreibt (setup_web läuft nur bei install/secrets) – idempotent, configtest + Rückbau. Neue bekommen es aus setup_web.
lnk_apache_migrate() {
    local f=${LNK_APACHE_CONF:-/etc/apache2/conf-available/ghostnode-security.conf} need="<ElseIf \"%{REQUEST_URI} == '/links.php'\">" rc=0 prog
    local deny='Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
    local cam='Header always set Permissions-Policy "camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
    [ -f "$f" ] || return 0
    grep -qF "== '/links.php'" "$f" && return 0
    grep -qi 'Permissions-Policy' "$f" || return 0   # keine eigene Zeile: die Webseite setzt den Kopf selbst
    if grep -qx '<Else>' "$f"; then   # Ausnahmen (alter18/community) sind da: eigene vor dem ersten <Else> einfügen
        prog='!d && $0 == "<Else>" { print "# Kamera auch auf links.php (🔗 GhostLinks: Scanner im Browser, Bilder bleiben dort)"
            print need; print cam; print "</ElseIf>"; d = 1 } { print }'
    elif grep -qxF "$deny" "$f"; then   # alte einzelne Zeile: Ausnahmen für alter18.php und links.php, sonst gesperrt
        prog='$0 == deny { print "<If \"%{REQUEST_URI} == '"'"'/alter18.php'"'"'\">"; print cam; print "</If>"
            print need; print cam; print "</ElseIf>"; print "<Else>"; print; print "</Else>"; next } { print }'
    else warn "Apache: Permissions-Policy-Zeile nicht erkannt – Kamera für links.php nicht freigegeben (Scanner: Bild oder Eingabe gehen weiter)."; return 1; fi
    apache_conf_umbauen "$f" "$need" awk -v deny="$deny" -v cam="$cam" -v need="$need" "$prog" || rc=$?
    case $rc in
        0) svc reload apache2 >/dev/null 2>&1 || true; ok "Apache: Kamera für links.php (GhostLinks-Scanner) erlaubt" ;;
        2) warn "Apache: Kamera-Freigabe für links.php nicht übernommen (configtest schlug fehl, alter Stand ist zurück)." ;;
        *) warn "Apache: Kamera-Freigabe für links.php nicht übernommen (Datei ließ sich nicht schreiben, alter Stand bleibt)." ;;
    esac
    return "$rc"
}
lnk_opt() { local a; for a in "${ARGS[@]}"; do case "$a" in --domain=*) printf '%s' "${a#--domain=}"; return 0 ;; esac; done; return 0; }
lnk_valid() { [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$ ]]; }
lnk_host() {   # --domain= > gespeichert; leer = nicht eingerichtet. Nie die Adresse der Webseite selbst.
    local h a; for a in "${ARGS[@]}"; do [ "$a" != "--domain=" ] || die "--domain= ist leer – nichts geändert."; done
    h=$(lnk_opt); [ -n "$h" ] || h=$(lnk_val LINKS_HOST); [ -n "$h" ] || return 0
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z'); h=${h#www.}
    lnk_valid "$h" || die "Ungültige Kurz-Domain: $h"
    [ "$h" != "${DOMAIN:-}" ] && [ "www.$h" != "${DOMAIN:-}" ] && [ "$h" != "www.${DOMAIN:-}" ] || die "Die Kurz-Domain muss eine EIGENE Adresse sein, nicht die der Webseite ($h)."
    printf '%s' "$h"
}
lnk_collision() {   # lnk_collision HOST → 0 = ein ANDERER nginx-Block bedient diesen Namen schon (Fundstelle auf stdout)
    local f n
    for f in "$LNK_NGINX_DIR"/sites-enabled/* "$LNK_NGINX_DIR"/conf.d/*.conf; do
        [ -f "$f" ] && [ "${f##*/}" != "$LNK_NAME.conf" ] && [ "${f##*/}" != "$LNK_NAME-namen.conf" ] || continue
        for n in "$1" "www.$1"; do
            if awk -v h="$n" '{ sub(/#.*/, ""); gsub(/[;{}]/, " ; "); c = split($0, w, /[ \t]+/); for (i = 1; i <= c; i++) { if (w[i] == "server_name") on = 1; else if (w[i] == ";") on = 0; else if (on && tolower(w[i]) == h) found = 1 } } END { exit !found }' "$f"; then printf '%s' "$f"; return 0; fi
        done
    done
    return 1
}
lnk_installed() { [ -f "$LNK_ENV" ] && [ "$(lnk_val LINKS_AUS)" != 1 ] && [ -n "$(lnk_val LINKS_HOST)" ]; }
lnk_web_ready() { [ -f "${WEB_DIR:-/nonexistent}/l.php" ] && [ -f "${WEB_DIR:-/nonexistent}/inc/modules/ghostlinks.php" ]; }
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
lnk_env_write() {   # lnk_env_write HOST AUS
    local LINKS_HOST=$1 LINKS_AUS=$2
    [ -n "$LINKS_HOST" ] || { warn "GhostLinks: keine Domain – links.env bleibt unverändert."; return 1; }
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$LNK_ENV" LINKS_HOST LINKS_AUS )
    chmod 640 "$LNK_ENV"
}
# shellcheck disable=SC2034   # kv_upsert liest die Werte über den Namen (Block gn-voice)
lnk_web_env() {   # lnk_web_env HOST|'' – die Webseite kennt Kurz-Domain und eigene Adresse (PHP-FPM-Pool + web.env); leer entfernt beide
    local GN_LINKS_HOST=${1:-} GN_LINKS_SITE='' pv pool ch=0
    [ -n "$GN_LINKS_HOST" ] && GN_LINKS_SITE="https://${DOMAIN:-}"
    pv=$(php_ver 2>/dev/null) || pv=""
    pool=${LNK_POOL:-/etc/php/$pv/fpm/pool.d/ghostnode.conf}
    if [ -n "$pv" ] && [ -f "$pool" ] && kv_upsert "$pool" pool GN_LINKS_HOST GN_LINKS_SITE; then ch=1; fi
    [ -f "$CONF_DIR/web.env" ] && { kv_upsert "$CONF_DIR/web.env" env GN_LINKS_HOST GN_LINKS_SITE || true; }
    if [ "$ch" = 1 ]; then svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null || true; fi
    return 0
}
lnk_names() {   # lnk_names HOST → Namen für das Zertifikat (www nur, wenn sein DNS passt)
    printf '%s' "$1"; if dns_ok "www.$1"; then printf ' www.%s' "$1"; fi
}
lnk_cert() {   # eigenes Zertifikat (Webroot); ohne DNS nur eine Meldung → 0 da, 1 fehlt
    local host=$1 out n args=() have
    local pem="$LNK_LE_LIVE/$host/fullchain.pem"
    if [ -s "$pem" ] && [ -s "$LNK_LE_LIVE/$host/privkey.pem" ]; then
        # schon da – nur neu anfragen, wenn www inzwischen per DNS passt und noch fehlt
        have=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null || true)
        { [ -z "$have" ] || ! dns_ok "www.$host" || grep -q "DNS:www\.$host" <<<"$have"; } && return 0
    fi
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode links einrichten"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host. Später: ghostnode certs, dann ghostnode links einrichten"; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    for n in $(lnk_names "$host"); do args+=(-d "$n"); done
    out=$(certbot certonly --webroot -w "$LNK_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$host" "${args[@]}" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode links einrichten"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
lnk_nginx_php() {   # lnk_nginx_php LOCATION HOST VIEW CODE PLUS – alle Wege führen nur zu l.php
    echo "    location $1 {"
    echo "        limit_except GET POST { deny all; }"
    echo "        client_max_body_size 16k;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/l.php;"
    echo "        fastcgi_param SCRIPT_NAME /l.php;"
    echo "        fastcgi_param DOCUMENT_ROOT $WEB_DIR;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_param HTTP_COOKIE \"\";"
    echo "        fastcgi_param GN_LINKS_SHORT 1;"
    echo "        fastcgi_param GN_LINKS_HOST $2;"
    echo "        fastcgi_param GN_LINKS_SITE https://${DOMAIN};"
    echo "        fastcgi_param GN_LINKS_VIEW \"$3\";"
    echo "        fastcgi_param GN_LINKS_CODE \"$4\";"
    echo "        fastcgi_param GN_LINKS_PLUS \"$5\";"
    echo "        fastcgi_hide_header Set-Cookie;"
    echo "        fastcgi_pass unix:$LNK_SOCK;"
    echo "        fastcgi_read_timeout 30s;"
    echo "    }"
}
lnk_reject_ok() { local v; v=$(nginx_ver 2>/dev/null || true); [ -z "$v" ] || [ "$(printf '%s\n1.19.4\n' "$v" | sort -V | head -n 1)" = 1.19.4 ]; }
lnk_nginx_conf() {   # lnk_nginx_conf HOST TLS(0|1) WWW(0|1) → vhost; ohne Zertifikat nur ACME + 503 (nie unverschlüsselt)
    local host=$1 www=$3 v6='' cert="$LNK_LE_LIVE/$1" names="$1 www.$1"; [ -s /proc/net/if_inet6 ] && v6=1
    local hsts='add_header Strict-Transport-Security "max-age=31536000" always;'
    echo "# erzeugt von ghostnode-root.sh – 🔗 GhostLinks für $host (nicht von Hand ändern, „ghostnode links einrichten“ schreibt neu)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $names;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$LNK_NAME.error.log crit;"
    echo "    location /.well-known/acme-challenge/ { root $LNK_ACME; }"
    if [ "$2" = 1 ]; then echo "    location / { return 301 https://$host\$request_uri; }"; else echo "    location / { return 503; }"; fi   # fester Host, $request_uri unverändert (keine Zeilenumbrüche möglich)
    echo "}"
    # Unterdomains werden nicht bedient
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name *.$host;"
    echo "    access_log off;"
    echo "    return 444;"
    echo "}"
    [ "$2" = 1 ] || return 0
    # Aufrufe zählen in der Datenbank – je Besucher (IP nur im Arbeitsspeicher) höchstens 20/s, Spitze 60 (ganzer Raum hinter einem Anschluss)
    echo "limit_req_zone \$binary_remote_addr zone=gn_links:5m rate=20r/s;"
    if lnk_reject_ok; then
        echo "server {"
        echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"
        echo "    server_name *.$host;"
        echo "    ssl_reject_handshake on;"
        echo "}"
    fi
    if [ "$www" = 1 ]; then
        echo "server {"
        echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
        echo "    server_name www.$host;"
        echo "    server_tokens off;"
        echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
        echo "    ssl_protocols TLSv1.2 TLSv1.3;"
        echo "    $hsts"
        echo "    access_log off;"
        echo "    error_log /var/log/nginx/$LNK_NAME.error.log crit;"
        echo "    return 301 https://$host\$request_uri;"
        echo "}"
    fi
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    $hsts"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$LNK_NAME.error.log crit;"
    echo "    client_max_body_size 1k;"
    echo "    limit_req zone=gn_links burst=60 nodelay;"; echo "    limit_req_status 429;"
    lnk_nginx_php "= /" "$host" "" "" ""
    lnk_nginx_php "= /_melden" "$host" melden "" ""
    lnk_nginx_php '~ "^/([A-Za-z0-9][A-Za-z0-9_-]{2,39})(\+?)/?$"' "$host" "" '$1' '$2'
    lnk_nginx_php '~ "^/([A-Za-z0-9]{2,30})\.php$"' "$host" seite '$1' ""   # nur feste Wörter (GL_SEITEN) → Webseite, sonst 404 aus l.php
    echo "    location = /gl.css {"
    echo "        limit_except GET { deny all; }"
    echo "        alias $WEB_DIR/assets/css/ghostlinks-short.css;"
    echo "        types { }"
    echo "        default_type \"text/css; charset=utf-8\";"
    echo "        $hsts"
    echo "        add_header X-Content-Type-Options nosniff always;"
    echo "    }"
    echo "    location = /robots.txt { default_type text/plain; return 200 \"User-agent: *\\nDisallow: /\\n\"; }"
    echo "    location / { return 404; }"
    echo "}"
}
lnk_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen → 0 ok, 1 Fehler
    local host=$1 f="$LNK_NGINX_DIR/sites-available/$LNK_NAME.conf" l="$LNK_NGINX_DIR/sites-enabled/$LNK_NAME.conf" bak='' tls=0 www=0 why
    command -v nginx >/dev/null || { warn "GhostLinks: nginx fehlt – zuerst: ghostnode install"; return 1; }
    if [ -s "$LNK_LE_LIVE/$host/fullchain.pem" ] && [ -s "$LNK_LE_LIVE/$host/privkey.pem" ]; then
        tls=1; openssl x509 -in "$LNK_LE_LIVE/$host/fullchain.pem" -noout -ext subjectAltName 2>/dev/null | grep "DNS:www\.$host" >/dev/null && www=1
    fi
    install -d -m 0755 "$LNK_NGINX_DIR/sites-available" "$LNK_NGINX_DIR/sites-enabled" "$LNK_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    lnk_nginx_conf "$host" "$tls" "$www" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        warn "GhostLinks: nginx-Konfiguration für $host fehlerhaft – zurückgenommen: $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostLinks: nginx ließ sich nicht neu laden."; return 1; }
    [ "$tls" = 1 ] && ok "nginx: https://$host/ → nur die Kurzlinks (sonst 404, kein Zugriffsprotokoll)" || warn "nginx: $host noch ohne Zertifikat – nur 503 (DNS prüfen, dann: ghostnode links einrichten)"
    return 0
}
# ---- Team-Namen: NAME.<Kurz-Domain>
lnk_name_ok() { local LC_ALL=C; [[ "$1" =~ ^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$ ]] || return 1; case "$1" in www|mail|ns|ns[0-9]*|autodiscover|autoconfig|mta-sts) return 1 ;; esac; }
lnk_ziel_ok() {   # nur https mit Rechnername, ohne Zugangsdaten; ohne Leer-/Steuerzeichen und ohne $ " \ ; { } < > (nginx kennt kein Maskieren von $)
    local LC_ALL=C re
    re="^https://[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+(:[0-9]{1,5})?([/?#][]A-Za-z0-9._~:/?#[@!&'()*+,=%-]*)?\$"
    [ ${#1} -le 500 ] && [[ "$1" =~ $re ]]
}
lnk_did_ok() { local LC_ALL=C; [[ "$1" =~ ^did:(plc:[a-z2-7]{24}|web:([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})$ ]]; }
lnk_namen_liste() {   # „name ziel did|-“ – nur Zeilen, die alle Prüfungen bestehen (die Datei könnte von Hand geändert sein)
    local n z d rest
    [ -f "$LNK_NAMEN" ] || return 0
    while read -r n z d rest || [ -n "$n" ]; do   # auch eine letzte Zeile ohne Zeilenende
        if [ -z "$rest" ] && lnk_name_ok "$n" && lnk_ziel_ok "$z" && { [ "$d" = - ] || lnk_did_ok "$d"; }; then printf '%s %s %s\n' "$n" "$z" "$d"; fi
    done < "$LNK_NAMEN"
}
lnk_namen_frei() {   # lnk_namen_frei VOLLER-NAME → 0 = weder Webseite noch ein anderer nginx-Block
    [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ] && ! lnk_collision "$1" >/dev/null
}
lnk_name_max() {   # längster server_name, den nginx mit der eingestellten server_names_hash_bucket_size aufnimmt (Vorgabe 64 → 46)
    local b
    b=$(cat "$LNK_NGINX_DIR/nginx.conf" "$LNK_NGINX_DIR"/conf.d/*.conf 2>/dev/null | sed -n 's/^[[:space:]]*server_names_hash_bucket_size[[:space:]]\{1,\}\([0-9]\{1,5\}\)[[:space:]]*;.*/\1/p' | tail -n 1)
    echo $(( ${b:-64} - 18 ))
}
lnk_name_block() {   # lnk_name_block VOLLER-NAME ZIEL DID|- – ohne Zertifikat nur ACME + 503
    local full=$1 v6='' cert="$LNK_LE_LIVE/$1" tls=0
    [ -s /proc/net/if_inet6 ] && v6=1
    [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] && tls=1
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $full;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$LNK_NAME.error.log crit;"
    echo "    if (\$request_method !~ \"^(GET|HEAD)\$\") { return 405; }"
    echo "    location /.well-known/acme-challenge/ { root $LNK_ACME; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://$full\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $full;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$LNK_NAME.error.log crit;"
    echo "    client_max_body_size 1k;"
    echo "    if (\$request_method !~ \"^(GET|HEAD)\$\") { return 405; }"
    [ "$3" = - ] || echo "    location = /.well-known/atproto-did { types { } default_type text/plain; return 200 \"$3\"; }"
    echo "    location = / { return 302 \"$2\"; }"
    echo "    location / { return 404; }"
    echo "}"
}
lnk_namen_conf() {   # lnk_namen_conf HOST → alle Blöcke (belegte Namen fehlen)
    local n z d
    while read -r n z d; do
        lnk_namen_frei "$n.$1" || continue
        lnk_name_block "$n.$1" "$z" "$d"
    done < <(lnk_namen_liste)
}
lnk_namen_nginx() {   # lnk_namen_nginx HOST – eigene Datei schreiben, prüfen, bei Fehler zurücknehmen; ohne Namen weg
    local host=$1 f="$LNK_NGINX_DIR/sites-available/$LNK_NAME-namen.conf" l="$LNK_NGINX_DIR/sites-enabled/$LNK_NAME-namen.conf" bak='' why body
    body=$(lnk_namen_conf "$host")
    if [ -z "$body" ]; then
        [ -e "$f" ] || [ -L "$l" ] || return 0
        rm -f "$l" "$f"; nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }; return 0
    fi
    install -d -m 0755 "$LNK_NGINX_DIR/sites-available" "$LNK_NGINX_DIR/sites-enabled" "$LNK_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    printf '# erzeugt von ghostnode-root.sh – 🔗 GhostLinks: Namen unter %s (nicht von Hand ändern)\n%s\n' "$host" "$body" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        warn "GhostLinks: nginx-Konfiguration der Namen fehlerhaft – zurückgenommen: $why"; return 1
    fi
    rm -f "$bak"
    local NGINX_RELOAD_OK=1   # svc meldet damit ein still gescheitertes Neuladen (wie bei GhostSky)
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostLinks: nginx ließ sich nicht neu laden."; return 1; }
    [ "$NGINX_RELOAD_OK" != 0 ] || { warn "GhostLinks: nginx hat die Namen nicht übernommen (Fehlerprotokoll ansehen)."; return 1; }
}
lnk_name_cert() {   # eigenes Zertifikat je Name (Webroot); Fehler nur als Meldung
    local full=$1 out
    [ -s "$LNK_LE_LIVE/$full/fullchain.pem" ] && [ -s "$LNK_LE_LIVE/$full/privkey.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $full."; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $full."; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$LNK_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$full" -d "$full" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $full nicht erhalten – Port 80 offen, DNS richtig?"; return 1; }
    grep -qxF "$full" "$LNK_CERTS" 2>/dev/null || echo "$full" >> "$LNK_CERTS"   # nur selbst geholte werden beim Entfernen gelöscht
    ok "Zertifikat für $full (Verlängerung automatisch)"
}
lnk_name_cert_remove() {   # lnk_name_cert_remove VOLLER-NAME – nur, was lnk_name_cert selbst geholt hat
    local full=$1 rest
    [ -e "$LNK_LE_LIVE/$full/fullchain.pem" ] || return 0
    grep -qxF "$full" "$LNK_CERTS" 2>/dev/null || { warn "Zertifikat für $full stammt nicht von GhostLinks – bleibt."; return 0; }
    lnk_cert_remove "$full"
    [ ! -e "$LNK_LE_LIVE/$full/fullchain.pem" ] || return 0
    rest=$(grep -vxF "$full" "$LNK_CERTS" || true); printf '%s\n' "$rest" > "$LNK_CERTS"
}
lnk_namen_apply() {   # lnk_namen_apply HOST – Blöcke, dann fehlende Zertifikate, dann Blöcke mit TLS
    local host=$1 n z d neu=0
    lnk_namen_nginx "$host" || return 1
    while read -r n z d; do
        [ ! -s "$LNK_LE_LIVE/$n.$host/fullchain.pem" ] || continue
        if ! lnk_namen_frei "$n.$host"; then warn "GhostLinks: $n.$host wird schon von einem anderen Dienst bedient – ausgelassen."
        elif ! dns_ok "$n.$host"; then warn "GhostLinks: $n.$host zeigt (noch) nicht auf diesen Server – eigener A-Eintrag „$n“ → $(public_ip 2>/dev/null) („*“ gilt nicht, wenn es für „$n“ schon Einträge wie TXT oder _atproto.$n gibt), dann: ghostnode links update"
        elif lnk_name_cert "$n.$host"; then neu=1; fi
    done < <(lnk_namen_liste)
    [ "$neu" = 0 ] || lnk_namen_nginx "$host"
}
lnk_namen_schreiben() {   # Liste atomar ersetzen (Inhalt auf stdin)
    local tmp
    install -d -m 0750 "$CONF_DIR"
    tmp=$(mktemp "$CONF_DIR/.links.XXXXXX") || return 1
    cat > "$tmp" && chmod 640 "$tmp" && mv -f "$tmp" "$LNK_NAMEN" || { rm -f "${tmp:?}"; return 1; }
}
lnk_name_konto() {   # lnk_name_konto VOLLER-NAME → DID des GhostSky-Kontos (ok/gesperrt), das genau diesen Handle führt
    [ -n "${SKY_KONTEN:-}" ] && [ -f "$SKY_KONTEN" ] || return 0
    awk -v k="$1" '$1==k && ($3=="ok" || $3=="gesperrt") {print $2}' "$SKY_KONTEN" | tail -n 1
}
lnk_name_haelt() {   # lnk_name_haelt VOLLER-NAME DID – Abbruch mit dem Rückweg-Befehl
    local alt
    alt=$(awk -v d="$2" '$2==d && $3=="alt" {print $1}' "$SKY_KONTEN" | tail -n 1)
    die "$1 ist der Handle eines Kontos – nichts geändert. Zuerst zurückstellen: ghostnode sky konto name $1 ${alt:-NEUER-HANDLE}"
}
lnk_name() {   # ghostnode links name [liste|setzen NAME --ziel=URL [--did=DID|aus]|entfernen NAME]
    local sub=${1:-liste} name host full a ziel='' did='' hat_ziel=0 hat_did=0 alt line n z d
    local use="Aufruf: ghostnode links name [liste|setzen NAME --ziel=https://… [--did=did:plc:…|--did=aus]|entfernen NAME]"
    lnk_installed || die "GhostLinks ist nicht eingerichtet – zuerst: ghostnode links einrichten --domain=NAME"
    host=$(lnk_val LINKS_HOST); lnk_valid "$host" || die "Gespeicherte Kurz-Domain ist ungültig ($LNK_ENV)."
    if [ "$sub" = liste ] || [ "$sub" = list ]; then
        step "🔗 Namen unter $host"
        [ -n "$(lnk_namen_liste)" ] || { echo "  Keine Namen – ghostnode links name setzen NAME --ziel=https://…"; return 0; }
        while read -r n z d; do
            printf '  %-40s → %s\n' "$n.$host" "$z"
            printf '      DID: %s · %s\n' "$([ "$d" = - ] && echo keine || echo "$d")" "$([ -s "$LNK_LE_LIVE/$n.$host/fullchain.pem" ] && echo 'Zertifikat da' || echo 'noch ohne Zertifikat')"
        done < <(lnk_namen_liste)
        return 0
    fi
    case "$sub" in setzen|entfernen|remove) ;; *) die "$use" ;; esac
    name=$(printf '%s' "${2:-}" | tr 'A-Z' 'a-z'); name=${name%".$host"}
    [ "$sub" != setzen ] || [ "$name" != labels ] || die "Der Name „labels“ ist für GhostLabels reserviert (ghostnode labels install --domain=labels.$host) – nichts geändert."
    lnk_name_ok "$name" || die "Ungültiger Name – 1 bis 32 Zeichen: a–z, 0–9, Bindestrich (nicht am Rand); nicht www, mail, ns…, autodiscover."
    full=$name.$host
    [ "${FRONT:-nginx}" = nginx ] && command -v nginx >/dev/null || die "Namen brauchen nginx vorne."
    alt=$(cat "$LNK_NAMEN" 2>/dev/null || true)
    line=$(lnk_namen_liste | awk -v n="$name" '$1==n' | tail -n 1)
    if [ "$sub" != setzen ]; then
        [ -n "$line" ] || die "Den Namen $full gibt es nicht."
        a=$(lnk_name_konto "$full"); [ -z "$a" ] || lnk_name_haelt "$full" "$a"
        awk -v n="$name" '$1!=n' <<<"$alt" | lnk_namen_schreiben || die "Liste nicht geschrieben – nichts geändert."
        lnk_namen_nginx "$host" || { printf '%s\n' "$alt" | lnk_namen_schreiben; die "nginx nicht aktualisiert – Name bleibt."; }
        lnk_name_cert_remove "$full"
        ok "$full entfernt$([ "${line##* }" = - ] || echo ' – ein Handle mit diesem Namen wird damit ungültig (ohne eigenen TXT-Eintrag)')"
        return 0
    fi
    for a in "${ARGS[@]}"; do
        case "$a" in
            --ziel=*) ziel=${a#--ziel=}; hat_ziel=1 ;;
            --did=*) did=${a#--did=}; hat_did=1 ;;
        esac
    done
    [ "$hat_ziel" = 1 ] || die "$use"
    lnk_ziel_ok "$ziel" || die "Ungültiges Ziel: nur https://rechner.domain/…, ohne Zugangsdaten, Leerzeichen und ohne \$ \" \\ ; { } < > (notfalls %-kodiert) – nichts geändert."
    a=${ziel#https://}; a=${a%%[/?#]*}; a=${a%%:*}
    [ "$(printf '%s' "$a" | tr 'A-Z' 'a-z')" != "$full" ] || die "Das Ziel zeigt auf den Namen selbst (Schleife) – nichts geändert."
    if [ "$hat_did" = 0 ]; then did=-; [ -z "$line" ] || did=${line##* }   # ohne --did= bleibt eine vorhandene DID
    elif [ "$did" = aus ]; then did=-
    else lnk_did_ok "$did" || die "Ungültige DID (did:plc:… oder did:web:…) – nichts geändert."; fi
    a=$(lnk_name_konto "$full")   # den Nachweis eines benutzten Handles weder entfernen noch ändern
    [ -z "$a" ] || [ "$did" = "$a" ] || { [ -n "$line" ] && [ "$did" = "${line##* }" ]; } || lnk_name_haelt "$full" "$a"
    if [ "$full" = "${DOMAIN:-}" ] || [ "$full" = "www.${DOMAIN:-}" ]; then die "$full ist die Adresse der Webseite – nichts geändert."; fi
    if a=$(lnk_collision "$full"); then die "$full wird schon von $a bedient – nichts geändert."; fi
    a=$(lnk_name_max)
    [ ${#full} -le "$a" ] || die "$full ist für nginx zu lang (höchstens $a Zeichen) – kürzeren Namen wählen oder „server_names_hash_bucket_size 128;“ in $LNK_NGINX_DIR/nginx.conf setzen. Nichts geändert."
    { [ -z "$alt" ] || awk -v n="$name" '$1!=n' <<<"$alt"; printf '%s %s %s\n' "$name" "$ziel" "$did"; } | lnk_namen_schreiben || die "Liste nicht geschrieben – nichts geändert."
    if ! lnk_namen_apply "$host"; then
        { [ -z "$alt" ] || printf '%s\n' "$alt"; } | lnk_namen_schreiben; lnk_namen_nginx "$host" || true
        die "nginx nicht aktualisiert – nichts geändert."
    fi
    if [ -s "$LNK_LE_LIVE/$full/fullchain.pem" ]; then ok "https://$full/ → $ziel$([ "$did" = - ] || echo ' (mit Handle-Nachweis)')"
    else warn "$full gespeichert, aber noch ohne Zertifikat (nur 503) – DNS prüfen, dann: ghostnode links update"; fi
    [ "$did" = - ] || echo "  Als Handle für ein GhostSky-Konto: ghostnode sky konto name KENNUNG $full"
}
lnk_namen_check() {   # nur DIDs prüfen, die auf dem eigenen Dienst liegen (Kontenliste von GhostSky)
    local host=$1 liste=${SKY_KONTEN:-} n z d konto andere
    [ -n "$liste" ] && [ -f "$liste" ] || return 0
    while read -r n z d; do
        [ "$d" != - ] || continue
        andere=$(awk -v k="$n.$host" '$1==k && ($3=="ok" || $3=="gesperrt") {print $2}' "$liste" | tail -n 1)
        konto=$(awk -v d="$d" '$2==d && ($3=="ok" || $3=="gesperrt") {print $1}' "$liste" | tail -n 1)
        if [ -n "$andere" ] && [ "$andere" != "$d" ]; then fail "GhostLinks: $n.$host liefert eine andere DID als das Konto mit diesem Handle – ghostnode links name setzen $n --did=$andere --ziel=…"
        elif [ -n "$konto" ] && [ "$konto" != "$n.$host" ]; then warn "GhostLinks: $n.$host nennt die DID des Kontos „$konto“, das diesen Handle nicht trägt – ghostnode sky konto name $konto $n.$host"
        fi
    done < <(lnk_namen_liste)
}
lnk_dns_hint() { echo "DNS: A-Einträge „@“ und „www“ für $1 → $(public_ip 2>/dev/null)"; }
lnk_apply() {   # gemeinsamer Teil von einrichten und update: Zertifikat, nginx, dann Webseite – wiederholbar
    local host=$1 other old
    [ -n "$host" ] || return 1
    old=$(lnk_val LINKS_HOST)
    if lnk_installed && [ "$old" != "$host" ]; then warn "GhostLinks läuft schon auf $old – gedruckte Codes dort gingen verloren. Bewusst wechseln: zuerst „ghostnode links entfernen“, dann einrichten. Nichts geändert."; return 1; fi
    if other=$(lnk_collision "$host"); then warn "GhostLinks: $host wird schon von $other bedient – nichts geändert."; return 1; fi
    lnk_env_write "$host" 0 || return 1
    if dns_ok "$host"; then lnk_cert "$host" || true
    else warn "GhostLinks: $host zeigt (noch) nicht auf diesen Server – $(lnk_dns_hint "$host"). Danach: ghostnode links einrichten (oder ghostnode update)."; fi
    lnk_nginx "$host" || return 1
    lnk_namen_apply "$host" || warn "GhostLinks: Namen nicht aktualisiert – ghostnode links name liste"
    # Links erst auf die Kurz-Domain zeigen lassen, wenn sie wirklich liefert
    if [ -s "$LNK_LE_LIVE/$host/fullchain.pem" ]; then lnk_web_env "$host"; else lnk_web_env ''; fi
}
lnk_install() {
    local host; host=$(lnk_host) || return 1
    [ -n "$host" ] || die "Aufruf: ghostnode links einrichten --domain=NAME (z. B. eine kurze eigene Domain)"
    step "🔗 GhostLinks – $host"
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    [ "${FRONT:-nginx}" = nginx ] || die "GhostLinks mit Kurz-Domain braucht nginx vorne."
    lnk_web_ready || die "Die Webseite auf diesem Server kennt GhostLinks noch nicht – zuerst: ghostnode update"
    lnk_apply "$host" || return 1
    echo "  Nächste Schritte:"
    dns_ok "$host" 2>/dev/null || echo "   • $(lnk_dns_hint "$host") – danach erneut: ghostnode links einrichten"
    echo "   • Prüfen: ghostnode links status"
    echo "   • Recht „GhostLinks“ vergeben: Zentrale → Benutzer → Einzelne Rechte (oder je Rolle)"
}
lnk_update() {
    lnk_installed || return 0
    lnk_web_ready || { warn "GhostLinks: Dateien der Webseite fehlen – nginx unverändert."; return 1; }
    step "🔗 GhostLinks"
    local host; host=$(lnk_host) || return 1
    lnk_apply "$host"
}
lnk_auto() {   # aus „install“/„update“: nur vorhandenen Stand nachziehen (neu eingerichtet wird nur von Hand mit --domain=)
    lnk_installed && lnk_web_ready || return 0
    [ "${FRONT:-nginx}" = nginx ] && [ -n "${DOMAIN:-}" ] || return 0
    ( lnk_update ) || warn "GhostLinks: nicht aktualisiert – Details: $0 links status"
    return 0
}
lnk_code() { curl -s -o /dev/null -m 8 -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1/$2" 2>/dev/null || true; }   # Status über diesen Server (Zertifikat geprüft)
lnk_status() {
    local host; host=$(lnk_host) || return 1
    step "🔗 GhostLinks"
    if ! lnk_installed; then warn "nicht eingerichtet – ghostnode links einrichten --domain=NAME (ohne Kurz-Domain laufen Links unter https://${DOMAIN:-domain}/l/…)"; return 0; fi
    ok "Kurz-Domain: $host"
    dns_ok "$host" 2>/dev/null && ok "DNS zeigt hierher" || warn "DNS zeigt nicht hierher – $(lnk_dns_hint "$host")"
    if [ -s "$LNK_LE_LIVE/$host/fullchain.pem" ]; then ok "Zertifikat vorhanden"; else warn "kein Zertifikat für $host – ghostnode links einrichten"; return 0; fi
    [ -f "$LNK_NGINX_DIR/sites-enabled/$LNK_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode links einrichten"
    [ "$(lnk_code "$host" '')" = 200 ] && ok "Startseite antwortet" || warn "Startseite antwortet nicht (Status $(lnk_code "$host" ''))"
    [ "$(lnk_code "$host" admin.php)" = 404 ] && ok "andere Seiten: 404" || warn "Prüfung „andere Seiten = 404“ nicht bestanden"
    [ -z "$(lnk_namen_liste)" ] || ok "Namen: $(lnk_namen_liste | wc -l | tr -d ' ') – ghostnode links name liste"
}
lnk_check() {   # für „ghostnode check“ (nur lesen)
    lnk_installed || return 0
    local host; host=$(lnk_val LINKS_HOST)
    [ -f "$LNK_NGINX_DIR/sites-enabled/$LNK_NAME.conf" ] && ok "GhostLinks: $host eingerichtet" || fail "GhostLinks: nginx-Block fehlt – ghostnode links einrichten"
    lnk_namen_check "$host"
}
lnk_cert_remove() {   # nur das eigene Zertifikat: gleicher Name, nur diese Domain(s), von keinem anderen Dienst benutzt
    local host=$1 pem="$LNK_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | grep -vxE "DNS:(www\.)?${host//./\\.}" || true)
    used=$(grep -RlF "/live/$host/" "$LNK_NGINX_DIR/sites-enabled" "$LNK_NGINX_DIR/conf.d" 2>/dev/null | head -n 1 || true)
    if [ "$host" != ghostnode ] && [ -z "$names" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt – bei Bedarf von Hand: certbot delete --cert-name $host"; fi
}
lnk_remove() {   # vhost, Werte der Webseite und eigenes Zertifikat weg; die Links in der Datenbank bleiben (laufen dann unter der Hauptdomain)
    local host a ja=0 anzahl ans=''; host=$(lnk_val LINKS_HOST)
    lnk_valid "$host" || { warn "GhostLinks: keine gespeicherte Kurz-Domain ($LNK_ENV) – nichts entfernt."; return 1; }
    for a in "${ARGS[@]}"; do
        case "$a" in --domain=*) [ "$(printf '%s' "${a#--domain=}" | tr 'A-Z' 'a-z')" = "$host" ] || die "„entfernen“ gilt nur für die eingerichtete Domain $host – nichts geändert." ;; esac
    done
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    anzahl=$(lnk_namen_liste | wc -l | tr -d ' ')
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „--ja“ – nichts geändert."
        echo "  Schaltet die Kurz-Domain $host ab (Namen darunter: $anzahl)."
        read -r -p "  Entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    step "🔗 GhostLinks entfernen"
    if [ -f "$LNK_NGINX_DIR/sites-available/$LNK_NAME.conf" ]; then
        rm -f "$LNK_NGINX_DIR/sites-enabled/$LNK_NAME.conf" "$LNK_NGINX_DIR/sites-available/$LNK_NAME.conf"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    fi
    lnk_web_env ''
    lnk_cert_remove "$host"
    local n z d
    if [ -f "$LNK_NGINX_DIR/sites-available/$LNK_NAME-namen.conf" ]; then
        rm -f "$LNK_NGINX_DIR/sites-enabled/$LNK_NAME-namen.conf" "$LNK_NGINX_DIR/sites-available/$LNK_NAME-namen.conf"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    fi
    while read -r n z d; do lnk_name_cert_remove "$n.$host"; done < <(lnk_namen_liste)
    [ -z "$(lnk_namen_liste)" ] || warn "Namen unter $host sind abgeschaltet (auch Handle-Nachweise), die Liste bleibt und gilt beim nächsten Einrichten wieder."
    lnk_env_write "$host" 1 || return 1
    ok "Kurz-Domain entfernt – gedruckte Kurzlinks auf $host funktionieren nicht mehr. Wieder an: ghostnode links einrichten"
}
cmd_links() {   # ghostnode links [status|einrichten|update|entfernen|name …] [--domain=…]
    local pos=() a use="Aufruf: ghostnode links [status|einrichten|update|entfernen [--ja]|name liste|setzen|entfernen] [--domain=NAME]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --domain=*|--ziel=*|--did=*|--ja) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in   # nie ein Wort still übergehen: „entfernen NAME“ ohne „name“ träfe sonst die ganze Kurz-Domain
        entfernen|remove|aus) [ ${#pos[@]} -le 1 ] || die "Meintest du: ghostnode links name entfernen ${pos[1]}? Nichts geändert." ;;
        name|namen)
            a=2; case "${pos[1]:-}" in setzen|entfernen|remove) a=3 ;; esac
            [ ${#pos[@]} -le "$a" ] || die "Zu viele Angaben: ${pos[*]:$a} – nichts geändert. ($use)" ;;
        *) [ ${#pos[@]} -le 1 ] || die "Zu viele Angaben: ${pos[*]:1} – nichts geändert. ($use)" ;;
    esac
    case "${pos[0]:-status}" in
        status) lnk_status ;;
        einrichten|install|an) lnk_install || exit 1 ;;
        update) lnk_update || exit 1 ;;
        entfernen|remove|aus) lnk_remove || exit 1 ;;
        name|namen) lnk_name "${pos[1]:-liste}" "${pos[2]:-}" ;;
        *) die "$use" ;;
    esac
}
# <<< gn-links
