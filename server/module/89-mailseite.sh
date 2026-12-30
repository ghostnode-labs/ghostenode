# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mailseite: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-mailseite (✉️ Startseite mit Anmeldung für eine zweite Mail-Domain – Tests: tools/tests/mailseite_root_test.sh)
# Eigene Umsetzung nach dem Muster von gn-links. Gelesen, nichts übernommen: nginx-Doku „server_name“, „location“, certbot „certonly --webroot“.
#   Wozu    https://<Mail-Domain>/ zeigt nur Verweise (Webmail, „Postfach anlegen“ auf der Hauptseite, Mail-Programm, Impressum, Datenschutz).
#           nginx liefert dort ausschließlich mailstart.php, /start.css, /bild.svg, /robots.txt – sonst 404. Keine Sitzung, keine Cookies.
#   Rührt nicht an: MX/SPF/DKIM, Mailcow, mail./autoconfig./autodiscover. – nur die Namen <domain> und (bei passendem DNS) www.<domain>.
#           Ein Block eines anderen mit diesem Namen wird nie überschrieben.
#   Befehl  ghostnode mailcow domain seite <domain> an|aus|status          („ghostnode update“ pflegt eingeschaltete Seiten weiter)
MS_STATE=${MS_STATE:-$CONF_DIR/mailseite.domains}   # eine eingeschaltete Domain je Zeile (kein Geheimnis)
MS_NGINX_DIR=${MS_NGINX_DIR:-/etc/nginx}
MS_LE_LIVE=${MS_LE_LIVE:-/etc/letsencrypt/live}
MS_SOCK=${MS_SOCK:-/run/php/ghostnode.sock}        # PHP-Pool der Webseite (gn-web)
MS_ACME=${MS_ACME:-/var/www/letsencrypt}
MS_MARK="# erzeugt von ghostnode-root.sh – ✉️ GhostMail-Startseite"
# Modul 91 (persönliche Seite unter eigener Domain) nutzt diese Funktionen mit: es setzt MS_ART, MS_STATE, MS_MARK und die Texte als
# lokale Variablen (MS_WAS, MS_WIEDER, MS_CONF_FN, MS_OKTEXT, MS_NACH) – ohne sie gilt die Mail-Startseite.
ms_name() { printf 'ghostnode-%s-%s' "${MS_ART:-mailseite}" "$1"; }
ms_cert_name() { printf 'gn-%s-%s' "${MS_ART:-mailseite}" "$1"; }   # eigener Zertifikatsname: nie das Zertifikat eines anderen Dienstes anfassen
ms_valid() {   # Name, der in nginx-Block, certbot-Aufruf und Dateinamen landen darf
    [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$ ]] && [ "${#1}" -le 200 ] && [[ "$1" != www.* ]]
}
ms_domains() { [ -f "$MS_STATE" ] || return 0; local d; while IFS= read -r d; do if ms_valid "$d"; then printf '%s\n' "$d"; fi; done < "$MS_STATE"; }
ms_has() { ms_domains | grep -xF -- "$1" >/dev/null; }
ms_state() {   # ms_state add|del DOMAIN (atomar)
    local tmp
    install -d -m 0750 "$CONF_DIR" || return 1
    tmp=$(mktemp "$MS_STATE.XXXXXX") || return 1
    { ms_domains | grep -vxF -- "$2" || true; [ "$1" != add ] || printf '%s\n' "$2"; } > "$tmp" && chmod 640 "$tmp" && mv "$tmp" "$MS_STATE" || { rm -f "$tmp"; return 1; }
}
ms_ours() { [ -f "$1" ] && head -n 1 "$1" | grep -qF -- "$MS_MARK"; }
ms_collision() {   # ms_collision DOMAIN → 0 = ein Block, der nicht von uns stammt, bedient die Domain schon (Fundstelle auf stdout)
    local f own; own="$(ms_name "$1").conf"
    for f in "$MS_NGINX_DIR/sites-available/$own" "$MS_NGINX_DIR/sites-enabled/$own"; do
        if [ -e "$f" ] && ! ms_ours "$f"; then printf '%s' "$f"; return 0; fi
    done
    for f in "$MS_NGINX_DIR"/sites-enabled/* "$MS_NGINX_DIR"/conf.d/*.conf; do
        [ -f "$f" ] && [ "${f##*/}" != "$own" ] || continue
        if awk -v h="$1" '{ sub(/#.*/, ""); gsub(/[;{}]/, " ; "); c = split($0, w, /[ \t]+/); for (i = 1; i <= c; i++) { if (w[i] == "server_name") on = 1; else if (w[i] == ";") on = 0;
                else if (on) { n = tolower(w[i]); gsub(/["\047]/, "", n); if (n == h || n == "www." h || n == "." h || n == "*." h) found = 1 } } } END { exit !found }' "$f"; then printf '%s' "$f"; return 0; fi
    done
    return 1
}
ms_web_ready() { [ -f "${WEB_DIR:-/nonexistent}/mailstart.php" ] && [ -f "${WEB_DIR:-/nonexistent}/inc/modules/mailstart.php" ]; }
ms_dns_hint() { echo "DNS: A-Eintrag „@“ (und wahlweise „www“) für $1 → $(public_ip 2>/dev/null); MX, SPF, DKIM bleiben, wie sie sind"; }
ms_has_cert() { local d; d="$MS_LE_LIVE/$(ms_cert_name "$1")"; [ -s "$d/fullchain.pem" ] && [ -s "$d/privkey.pem" ]; }
ms_cert_www() { openssl x509 -in "$MS_LE_LIVE/$(ms_cert_name "$1")/fullchain.pem" -noout -ext subjectAltName 2>/dev/null | grep "DNS:www\.${1//./\\.}" >/dev/null; }
ms_cert() {   # eigenes Zertifikat (Webroot); ohne DNS nur eine Meldung → 0 da, 1 fehlt
    local host=$1 out args=(-d "$1")
    if ms_has_cert "$host" && { ! dns_ok "www.$host" || ms_cert_www "$host"; }; then return 0; fi
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host. Zuerst: ghostnode certs"; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    if dns_ok "www.$host"; then args+=(-d "www.$host"); fi
    out=$(certbot certonly --webroot -w "$MS_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$(ms_cert_name "$host")" "${args[@]}" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, A/AAAA-Eintrag richtig? Später: ${MS_WIEDER:-ghostnode mailcow domain seite} $host an"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
ms_nginx_conf() {   # ms_nginx_conf DOMAIN TLS(0|1) WWW-DNS(0|1) WWW-IM-ZERTIFIKAT(0|1) → vhost; ohne Zertifikat nur ACME + 503
    local host=$1 v6='' names=$1 cert zone
    cert="$MS_LE_LIVE/$(ms_cert_name "$host")"; zone="gn_ms_$(printf '%s' "$host" | cksum | cut -d' ' -f1)"
    [ -s /proc/net/if_inet6 ] && v6=1
    { [ "$3" = 1 ] || [ "$4" = 1 ]; } && names="$host www.$host"
    local head=('add_header Strict-Transport-Security "max-age=31536000" always;' 'add_header X-Content-Type-Options nosniff always;' 'add_header X-Frame-Options DENY always;')
    echo "$MS_MARK für $host (nicht von Hand ändern, „ghostnode mailcow domain seite $host an“ schreibt neu)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $names;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    location /.well-known/acme-challenge/ { root $MS_ACME; }"
    if [ "$2" = 1 ]; then echo "    location / { return 301 https://$host\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$2" = 1 ] || return 0
    echo "limit_req_zone \$binary_remote_addr zone=$zone:1m rate=10r/s;"
    if [ "$4" = 1 ]; then
        echo "server {"
        echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
        echo "    server_name www.$host;"
        echo "    server_tokens off;"
        echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
        echo "    ssl_protocols TLSv1.2 TLSv1.3;"
        echo "    ${head[0]}"
        echo "    access_log off;"
        echo "    return 301 https://$host\$request_uri;"
        echo "}"
    fi
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    printf '    %s\n' "${head[@]}"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/ghostnode-mailseite.error.log crit;"
    echo "    client_max_body_size 1k;"
    echo "    limit_req zone=$zone burst=30 nodelay;"; echo "    limit_req_status 429;"
    echo "    location = / {"
    echo "        limit_except GET { deny all; }"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/mailstart.php;"
    echo "        fastcgi_param SCRIPT_NAME /mailstart.php;"
    echo "        fastcgi_param DOCUMENT_ROOT $WEB_DIR;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_param HTTP_COOKIE \"\";"
    echo "        fastcgi_param GN_MAILSTART_DOMAIN $host;"
    echo "        fastcgi_param GN_MAILSTART_SITE https://${DOMAIN};"
    echo "        fastcgi_hide_header Set-Cookie;"
    echo "        fastcgi_hide_header Strict-Transport-Security;"
    echo "        fastcgi_hide_header X-Content-Type-Options;"
    echo "        fastcgi_hide_header X-Frame-Options;"
    echo "        fastcgi_pass unix:$MS_SOCK;"
    echo "        fastcgi_read_timeout 30s;"
    echo "    }"
    local pf ff tf
    for pf in "start.css assets/css/mailstart.css text/css;charset=utf-8" "bild.svg assets/img/pages/ghostmail.svg image/svg+xml"; do
        read -r ff tf pf <<<"$pf"
        echo "    location = /$ff {"
        echo "        limit_except GET { deny all; }"
        echo "        alias $WEB_DIR/$tf;"
        echo "        types { }"
        echo "        default_type \"$pf\";"
        echo "    }"
    done
    echo "    location = /robots.txt { default_type text/plain; return 200 \"User-agent: *\\nAllow: /\\n\"; }"
    echo "    location / { return 404; }"
    echo "}"
}
ms_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen → 0 ok, 1 Fehler
    local host=$1 f l bak='' tls=0 wd=0 wc=0 was=0 why
    f="$MS_NGINX_DIR/sites-available/$(ms_name "$host").conf"; l="$MS_NGINX_DIR/sites-enabled/$(ms_name "$host").conf"
    command -v nginx >/dev/null || { warn "${MS_WAS:-Mail-Startseite}: nginx fehlt – zuerst: ghostnode install"; return 1; }
    if ms_has_cert "$host"; then tls=1; ms_cert_www "$host" && wc=1; fi
    dns_ok "www.$host" && wd=1
    install -d -m 0755 "$MS_NGINX_DIR/sites-available" "$MS_NGINX_DIR/sites-enabled" "$MS_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    [ -e "$l" ] && was=1
    "${MS_CONF_FN:-ms_nginx_conf}" "$host" "$tls" "$wd" "$wc" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; [ "$was" = 1 ] || rm -f "$l"; else rm -f "$l" "$f"; fi
        warn "${MS_WAS:-Mail-Startseite}: nginx-Konfiguration für $host fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"; return 1
    fi
    if ! svc reload nginx 2>/dev/null && ! svc restart nginx 2>/dev/null; then
        # nichts Halbes liegen lassen: alter Block zurück bzw. neuen wieder weg
        if [ -n "$bak" ]; then mv "$bak" "$f"; [ "$was" = 1 ] || rm -f "$l"; else rm -f "$l" "$f"; fi
        svc restart nginx 2>/dev/null || true   # der gescheiterte Neustart kann nginx beendet haben: mit dem alten Stand wieder an
        warn "${MS_WAS:-Mail-Startseite}: nginx ließ sich nicht neu laden – Änderung für $host zurückgenommen."; return 1
    fi
    rm -f "$bak"
    if [ "$tls" = 1 ]; then ok "nginx: https://$host/ → ${MS_OKTEXT:-nur die Startseite (sonst 404)}"; else warn "nginx: $host noch ohne Zertifikat – nur 503"; fi
}
ms_apply() {   # gemeinsamer Teil von „an“ und „update“: Kollision, Zertifikat, nginx – wiederholbar
    local host=$1 other
    if other=$(ms_collision "$host"); then warn "${MS_WAS:-Mail-Startseite}: $host wird schon von $other bedient (nicht von dieser Funktion) – nichts geändert. Diesen Block zuerst selbst entfernen oder umbenennen."; return 1; fi
    if dns_ok "$host"; then ms_cert "$host" || true
    elif ! ms_has_cert "$host"; then warn "${MS_WAS:-Mail-Startseite}: $host zeigt (noch) nicht auf diesen Server – $(ms_dns_hint "$host"). Danach: ${MS_WIEDER:-ghostnode mailcow domain seite} $host an"; fi
    ms_nginx "$host"
}
ms_in_mailcow() {   # ms_in_mailcow DOMAIN → 0 da, 1 nicht in Mailcow, 2 Mailcow nicht abfragbar
    local out
    out=$(mcow_site domain list 2>/dev/null) || return 2
    awk -v d="$1" '$1 == d { f = 1 } END { exit !f }' <<<"$out"
}
ms_on() {
    local host=$1 rc=0 neu=0 other
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    [ "$host" != "$DOMAIN" ] && [ "www.$host" != "$DOMAIN" ] && [ "$host" != "www.$DOMAIN" ] || die "$host ist die Adresse der Webseite – die Startseite ist für eine ZWEITE Mail-Domain."
    mcow_installed || die "Mailcow ist nicht eingerichtet – zuerst: ghostnode mailcow install"
    mcow_load
    [ "$host" != "${MCOW_HOST:-}" ] || die "$host ist die Adresse des Mailservers – dort läuft Mailcow."
    [ "${FRONT:-nginx}" = nginx ] || die "Die Mail-Startseite braucht nginx vorne."
    mcow_site_ok && ms_web_ready || die "Die Webseite auf diesem Server kennt die Mail-Startseite noch nicht – zuerst: ghostnode update"
    ms_in_mailcow "$host" || rc=$?
    case $rc in
        1) die "$host ist keine Domain in Mailcow – zuerst: ghostnode mailcow domain add $host" ;;
        2) die "Mailcow-API nicht erreichbar – nichts geändert." ;;
    esac
    step "✉️ Mail-Startseite – $host"
    if other=$(ms_collision "$host"); then warn "Mail-Startseite: $host wird schon von $other bedient (nicht von dieser Funktion) – nichts geändert."; return 1; fi
    ms_has "$host" || { neu=1; ms_state add "$host" || die "Einstellung nicht gespeichert ($MS_STATE)."; }
    if ! ms_apply "$host"; then [ "$neu" != 1 ] || ms_state del "$host" || true; return 1; fi
    echo "  Prüfen: ghostnode mailcow domain seite $host status"
    echo "  „Postfach anlegen“ erscheint nur, wenn $host unter Zentrale → GhostMail-Anträge als Domain eingetragen und die Funktion an ist."
}
ms_off() {
    local host=$1 f l pem used
    f="$MS_NGINX_DIR/sites-available/$(ms_name "$host").conf"; l="$MS_NGINX_DIR/sites-enabled/$(ms_name "$host").conf"
    if ! ms_has "$host" && ! ms_ours "$f"; then ok "Für $host ist keine ${MS_WAS:-Mail-Startseite} eingeschaltet – nichts geändert."; return 0; fi
    step "${MS_ZEICHEN:-✉️} ${MS_WAS:-Mail-Startseite} aus – $host"
    if ms_ours "$f"; then
        rm -f "$l" "$f"
        if nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true
        else warn "nginx meldet einen Fehler in einer anderen Einstellung – nicht neu geladen, die Seite läuft bis dahin weiter. Prüfen: nginx -t"; fi
    elif [ -e "$f" ]; then warn "$f stammt nicht von dieser Funktion – bleibt."; fi
    pem="$MS_LE_LIVE/$(ms_cert_name "$host")/fullchain.pem"
    if [ -e "$pem" ]; then
        used=$(grep -RlF "/live/$(ms_cert_name "$host")/" "$MS_NGINX_DIR/sites-enabled" "$MS_NGINX_DIR/conf.d" 2>/dev/null | head -n 1 || true)
        if [ -z "$used" ] && certbot delete --non-interactive --cert-name "$(ms_cert_name "$host")" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
        else warn "Zertifikat $(ms_cert_name "$host") bleibt – bei Bedarf: certbot delete --cert-name $(ms_cert_name "$host")"; fi
    fi
    ms_state del "$host" || return 1
    ok "${MS_WAS:-Mail-Startseite} für $host aus – ${MS_NACH:-Mail (MX, Postfächer) ist davon nicht betroffen.}"
}
ms_code() { curl -s -o /dev/null -m 8 -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1/$2" 2>/dev/null || true; }
ms_status() {
    local host=$1 other
    step "✉️ Mail-Startseite – $host"
    if ! ms_has "$host"; then
        warn "aus – einschalten: ghostnode mailcow domain seite $host an"
        if other=$(ms_collision "$host"); then warn "$host wird schon von $other bedient"; fi
        return 0
    fi
    dns_ok "$host" 2>/dev/null && ok "DNS zeigt hierher" || warn "DNS zeigt nicht hierher – $(ms_dns_hint "$host")"
    if ! ms_has_cert "$host"; then warn "kein Zertifikat – ghostnode mailcow domain seite $host an"; return 0; fi
    ok "Zertifikat vorhanden"
    [ -f "$MS_NGINX_DIR/sites-enabled/$(ms_name "$host").conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode mailcow domain seite $host an"
    [ "$(ms_code "$host" '')" = 200 ] && ok "Startseite antwortet" || warn "Startseite antwortet nicht (Status $(ms_code "$host" ''))"
    [ "$(ms_code "$host" admin.php)" = 404 ] && ok "andere Pfade: 404" || warn "Prüfung „andere Pfade = 404“ nicht bestanden"
}
ms_auto() {   # aus „install“/„update“: eingeschaltete Seiten nachziehen, bricht nie ab
    [ -n "$(ms_domains)" ] && ms_web_ready || return 0
    [ "${FRONT:-nginx}" = nginx ] && [ -n "${DOMAIN:-}" ] || return 0
    local h
    for h in $(ms_domains); do
        ( step "✉️ Mail-Startseite – $h"; ms_apply "$h" ) || warn "Mail-Startseite $h nicht aktualisiert – Details: ghostnode mailcow domain seite $h status"
    done
    return 0
}
ms_check() {   # für „ghostnode check“ (nur lesen)
    local h
    for h in $(ms_domains); do
        [ -f "$MS_NGINX_DIR/sites-enabled/$(ms_name "$h").conf" ] && ok "Mail-Startseite: $h eingerichtet" || fail "Mail-Startseite: nginx-Block für $h fehlt – ghostnode mailcow domain seite $h an"
    done
}
mseite_cmd() {   # mseite_cmd DOMAIN an|aus|status   („status“ ohne Domain: alle)
    local d w=${2:-status} use="Aufruf: ghostnode mailcow domain seite <domain> an|aus|status"
    d=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z')
    if [ -z "$d" ] || [ "$d" = status ]; then
        if [ -z "$(ms_domains)" ]; then echo "  Keine Mail-Startseite eingeschaltet. $use"; return 0; fi
        for d in $(ms_domains); do ms_status "$d"; done
        return 0
    fi
    ms_valid "$d" || die "Ungültige Domain: $d (ohne „www.“). $use"
    case "$w" in
        status) ms_status "$d" ;;
        an|ein|on) ms_on "$d" || exit 1 ;;
        aus|off) ms_off "$d" || exit 1 ;;
        *) die "$use" ;;
    esac
}
# <<< gn-mailseite
