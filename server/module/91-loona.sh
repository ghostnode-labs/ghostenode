# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-loona: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-loona (persönliche Seite der Besitzerin unter eigener Domain – Tests: tools/tests/loona_root_test.sh)
# Eigene Umsetzung nach dem Muster von gn-mailseite (dessen Funktionen ms_* hier mitgenutzt werden). Gelesen, nichts übernommen:
# nginx-Doku „location“, „limit_except“, „error_page“.
#   Wozu    https://<Domain>/ und /<Unterseite> zeigen die persönliche Seite als reine Leseansicht (loona.php, inc/data/loona/domain.php),
#           dazu nur /a/grund.css, /a/stil.css, /a/menue.js, /a/bild.svg, /a/b-<name>.webp – sonst eine neutrale 404. Nur GET/HEAD, kein Cookie, kein
#           Zugriffsprotokoll. Nichts davon darf auf das Projekt hinweisen. Die Domain steht nur in Dateien unter $CONF_DIR.
#           Fremde Namen und Aufrufe über die IP-Adresse bekommen hier nichts (444), auch wenn dieser Block der erste ist.
#           Unter der Hauptdomain sieht /loona.php nur die Besitzerin; „öffentlich“ gilt allein für diese Domain.
#   Befehl  ghostnode loona domain <domain> an|aus|status                  („ghostnode update“ pflegt die eingeschaltete Domain weiter)
LO_STATE=${LO_STATE:-$CONF_DIR/loona.domains}   # die eingeschaltete Domain (höchstens eine)
LO_PUBLIC=${LO_PUBLIC:-$CONF_DIR/loona.public}  # nur für den Hinweis an die Besitzerin auf /loona.php: erst da, wenn die Domain mit Zertifikat bedient wird
LO_MARK="# erzeugt von ghostnode-root.sh – persönliche Seite"
# dieselbe Antwort wie LOONA_LEER in inc/data/loona/domain.php (nginx und PHP sehen gleich aus)
LO_LEER='<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><meta name="color-scheme" content="light dark"><title>Nichts gefunden</title></head><body><p>Hier ist noch nichts.</p></body></html>'
# shellcheck disable=SC2034   # die ms_*-Funktionen lesen diese lokalen Werte
lo_env() {   # lo_env FUNKTION … – die ms_*-Funktionen mit den Werten dieser Seite ausführen
    local MS_ART=loona MS_STATE=$LO_STATE MS_MARK=$LO_MARK MS_ZEICHEN='🌙' MS_WAS='Eigene Domain' MS_WIEDER='ghostnode loona domain' \
        MS_CONF_FN=lo_nginx_conf MS_OKTEXT='nur die persönliche Seite (sonst 404)' MS_NACH='unter /loona.php der Webseite sieht sie weiterhin nur die Besitzerin.'
    "$@"
}
lo_domain() { lo_env ms_domains | head -n 1; }
lo_web_ready() { [ -f "${WEB_DIR:-/nonexistent}/loona.php" ] && [ -f "${WEB_DIR:-/nonexistent}/inc/data/loona/domain.php" ] && [ -n "$(lo_seiten)" ]; }
lo_seiten() {   # Unterseiten aus LOONA_SEITEN (nur a–z; „start“ ist „/“) als nginx-Auswahl a|b|c
    sed -n "/^const LOONA_SEITEN = \[/,/^\];/s/^ *'\([a-z]\{1,40\}\)' *=>.*/\1/p" "${WEB_DIR:-/nonexistent}/inc/data/loona/seite.php" 2>/dev/null | grep -vx start | paste -sd '|' -
}
lo_verboten() {   # lo_verboten DOMAIN → 0 = gehört schon zur Webseite bzw. zum Mailserver
    local h=$1 MCOW_HOST=${MCOW_HOST:-}
    { [ "$h" = "$DOMAIN" ] || [ "www.$h" = "$DOMAIN" ] || [[ "$h" == *".$DOMAIN" ]]; } && return 0
    if mcow_installed 2>/dev/null; then mcow_load; [ "$h" != "${MCOW_HOST:-}" ] || return 0; fi
    return 1
}
lo_fcgi() {   # lo_fcgi DOMAIN SEITE|DATEI WERT – Zeilen für den einzigen Weg zu PHP
    echo "        limit_except GET { deny all; }"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/loona.php;"
    echo "        fastcgi_param SCRIPT_NAME /loona.php;"
    echo "        fastcgi_param DOCUMENT_ROOT $WEB_DIR;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_param HTTP_COOKIE \"\";"
    echo "        fastcgi_param HTTP_HOST $1;"
    echo "        fastcgi_param HTTP_X_FORWARDED_PROTO \"\";"
    echo "        fastcgi_param HTTP_X_FORWARDED_FOR \"\";"
    echo "        fastcgi_param GN_LOONA_DOMAIN $1;"
    echo "        fastcgi_param GN_LOONA_$2 $3;"
    local h; for h in Set-Cookie X-Powered-By Strict-Transport-Security X-Content-Type-Options X-Frame-Options Referrer-Policy Content-Security-Policy; do
        echo "        fastcgi_hide_header $h;"
    done
    echo "        fastcgi_pass unix:$MS_SOCK;"
    echo "        fastcgi_read_timeout 30s;"
}
lo_nginx_conf() {   # lo_nginx_conf DOMAIN TLS(0|1) WWW-DNS(0|1) WWW-IM-ZERTIFIKAT(0|1) → vhost; ohne Zertifikat nur ACME + 503
    local host=$1 v6='' names=$1 cert zone seiten f
    cert="$MS_LE_LIVE/$(ms_cert_name "$host")"; zone="gn_lo_$(printf '%s' "$host" | cksum | cut -d' ' -f1)"; seiten=$(lo_seiten)
    [ -s /proc/net/if_inet6 ] && v6=1
    { [ "$3" = 1 ] || [ "$4" = 1 ]; } && names="$host www.$host"
    local head=('add_header Strict-Transport-Security "max-age=31536000" always;' 'add_header X-Content-Type-Options nosniff always;' 'add_header X-Frame-Options DENY always;'
        'add_header Referrer-Policy no-referrer always;'
        "add_header Content-Security-Policy \"default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'\" always;")
    echo "$MS_MARK für $host (nicht von Hand ändern, „ghostnode loona domain $host an“ schreibt neu)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $names;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/ghostnode-loona.error.log crit;"
    echo "    location /.well-known/acme-challenge/ { root $MS_ACME; }"
    # nur auf die eigenen Namen antworten: als Standard-Block (IP-Adresse, fremder Host) gibt es nichts, auch keine Weiterleitung
    local fremd; fremd="if (\$host !~ \"^(www\\.)?${host//./\\.}\$\") { return 444; }"
    echo "    if (\$http_host = '') { return 444; }"   # HTTP/1.0 ohne Host-Kopf: nginx setzt $host dann selbst auf den eigenen Namen
    if [ "$2" = 1 ]; then echo "    location / { $fremd return 301 https://$host\$request_uri; }"; else echo "    location / { $fremd return 503; }"; fi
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
        printf '    %s\n' "${head[0]}" "${head[3]}"
        echo "    access_log off;"
        echo "    error_log /var/log/nginx/ghostnode-loona.error.log crit;"
        echo "    $fremd"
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
    echo "    error_log /var/log/nginx/ghostnode-loona.error.log crit;"
    echo "    client_max_body_size 1k;"
    echo "    $fremd"
    echo "    limit_req zone=$zone burst=40 nodelay;"; echo "    limit_req_status 429;"
    echo "    error_page 500 502 504 =503 /__aus;"
    echo "    location = /__aus { internal; types { } default_type \"text/html; charset=utf-8\"; return 503 '$LO_LEER'; }"
    echo "    location = / {"
    lo_fcgi "$host" SEITE start
    echo "    }"
    echo "    location ~ \"^/($seiten)\$\" {"
    lo_fcgi "$host" SEITE '$1'
    echo "    }"
    for f in grund.css:grund stil.css:stil menue.js:skript bild.svg:bild; do
        echo "    location = /a/${f%:*} {"
        lo_fcgi "$host" DATEI "${f#*:}"
        echo "    }"
    done
    echo "    location ~ \"^/a/(b-[a-z]{1,20})\.webp\$\" {"   # welche Namen es gibt, entscheidet LOONA_BILDER
    lo_fcgi "$host" DATEI '$1'
    echo "    }"
    echo "    location / { types { } default_type \"text/html; charset=utf-8\"; return 404 '$LO_LEER'; }"
    echo "}"
}
lo_public() {   # lo_public DOMAIN|'' – die Webseite nennt der Besitzerin die Domain nur, solange sie hier mit Zertifikat bedient wird
    local host=${1:-} f
    if [ -n "$host" ]; then
        f="$MS_NGINX_DIR/sites-available/ghostnode-loona-$host.conf"
        { [ -e "$MS_NGINX_DIR/sites-enabled/ghostnode-loona-$host.conf" ] && grep -q '^ *listen 443 ssl' "$f" 2>/dev/null && ! lo_env ms_collision "$host" >/dev/null; } || host=''
    fi
    if [ -z "$host" ]; then rm -f "${LO_PUBLIC:?}"; return 0; fi
    install -d -m 0750 "$CONF_DIR" || return 1
    printf '%s\n' "$host" > "$LO_PUBLIC.tmp" && chmod 640 "$LO_PUBLIC.tmp" || return 1
    chown "root:${APP_USER:-root}" "$LO_PUBLIC.tmp" "$CONF_DIR" 2>/dev/null || true
    chmod 750 "$CONF_DIR"; mv -f "$LO_PUBLIC.tmp" "$LO_PUBLIC"
}
lo_apply() {   # gemeinsamer Teil von „an“ und „update“
    local rc=0
    [ -n "$(lo_seiten)" ] || { warn "Eigene Domain: keine Unterseiten gefunden – zuerst: ghostnode update"; return 1; }
    ! declare -F nginx_standard_bloecke >/dev/null || nginx_standard_bloecke || true   # vor dem eigenen Block: er darf nie Standard sein
    lo_env ms_apply "$1" || rc=1
    lo_public "$1" || rc=1
    return "$rc"
}
lo_on() {
    local host=$1 other alt neu=0
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    ! lo_verboten "$host" || die "$host gehört schon zur Webseite oder zum Mailserver – hier ist eine EIGENE Domain nötig."
    [ "${FRONT:-nginx}" = nginx ] || die "Die eigene Domain braucht nginx vorne."
    lo_web_ready || die "Die Webseite auf diesem Server kennt die eigene Domain noch nicht – zuerst: ghostnode update"
    alt=$(lo_domain)
    [ -z "$alt" ] || [ "$alt" = "$host" ] || die "Schon eine andere Domain eingeschaltet – zuerst: ghostnode loona domain $alt aus"
    step "Persönliche Seite – eigene Domain $host"
    if other=$(lo_env ms_collision "$host"); then warn "Eigene Domain: $host wird schon von $other bedient (nicht von dieser Funktion) – nichts geändert."; return 1; fi
    lo_env ms_has "$host" || { neu=1; lo_env ms_state add "$host" || die "Einstellung nicht gespeichert ($LO_STATE)."; }
    if ! lo_apply "$host"; then [ "$neu" != 1 ] || lo_env ms_state del "$host" || true; return 1; fi
    echo "  Prüfen: ghostnode loona domain $host status"
    echo "  Sichtbar ist dort erst etwas, wenn die Seite unter /loona.php auf „öffentlich“ geschaltet ist (unter /loona.php selbst sieht sie nur die Besitzerin)."
}
lo_off() {
    local p l; p=$(cat "$LO_PUBLIC" 2>/dev/null || true)
    # zuerst: die Webseite nennt die Domain nicht mehr – auch eine verwaiste Datei (ohne Eintrag in loona.domains) kommt weg
    if [ -n "$p" ] && { [ "$p" = "$1" ] || ! lo_env ms_has "$p"; }; then lo_public ''; fi
    l="$MS_NGINX_DIR/sites-enabled/ghostnode-loona-$1.conf"
    if [ -L "$l" ] && [ ! -e "$l" ]; then rm -f "$l"; fi   # Verweis ohne Datei: nginx -t schlüge daran fehl
    lo_env ms_off "$1"
}
lo_status() {
    local host=$1 other code
    step "Persönliche Seite – eigene Domain $host"
    if ! lo_env ms_has "$host"; then
        warn "aus – einschalten: ghostnode loona domain $host an"
        if other=$(lo_env ms_collision "$host"); then warn "$host wird schon von $other bedient"; fi
        return 0
    fi
    dns_ok "$host" 2>/dev/null && ok "DNS zeigt hierher" || warn "DNS zeigt nicht hierher – $(ms_dns_hint "$host")"
    if ! lo_env ms_has_cert "$host"; then warn "kein Zertifikat – ghostnode loona domain $host an"; return 0; fi
    ok "Zertifikat vorhanden"
    [ -f "$MS_NGINX_DIR/sites-enabled/ghostnode-loona-$host.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode loona domain $host an"
    [ -s "$LO_PUBLIC" ] && ok "Webseite kennt die Domain" || warn "Webseite kennt die Domain nicht – ghostnode loona domain $host an"
    code=$(ms_code "$host" '')
    case "$code" in
        200) ok "Seite antwortet (öffentlich)" ;;
        404) ok "Seite antwortet – noch nicht öffentlich (Schalter unter /loona.php)" ;;
        *) warn "Seite antwortet nicht (Status $code)" ;;
    esac
    [ "$(ms_code "$host" admin.php)" = 404 ] && ok "andere Pfade: 404" || warn "Prüfung „andere Pfade = 404“ nicht bestanden"
}
lo_auto() {   # aus „install“/„update“: eingeschaltete Domain nachziehen, bricht nie ab
    local h; h=$(lo_domain)
    [ -n "$h" ] && [ "${FRONT:-nginx}" = nginx ] && [ -n "${DOMAIN:-}" ] && lo_web_ready || return 0
    ( step "Persönliche Seite – eigene Domain $h"; lo_apply "$h" ) || warn "Eigene Domain $h nicht aktualisiert – Details: ghostnode loona domain $h status"
    return 0
}
lo_check() {   # für „ghostnode check“ (nur lesen)
    local h; h=$(lo_domain); [ -n "$h" ] || return 0
    [ -f "$MS_NGINX_DIR/sites-enabled/ghostnode-loona-$h.conf" ] && ok "Persönliche Seite: $h eingerichtet" || fail "Persönliche Seite: nginx-Block für $h fehlt – ghostnode loona domain $h an"
}
cmd_loona() {   # ghostnode loona domain <domain> an|aus|status
    local pos=() a d w use="Aufruf: ghostnode loona domain <domain> an|aus|status"
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    [ "${pos[0]:-domain}" = domain ] && [ "${#pos[@]}" -le 3 ] || die "$use"
    d=$(printf '%s' "${pos[1]:-}" | tr 'A-Z' 'a-z'); w=${pos[2]:-status}
    if [ -z "$d" ] || [ "$d" = status ]; then
        d=$(lo_domain)
        if [ -z "$d" ]; then echo "  Keine eigene Domain eingeschaltet. $use"; return 0; fi
        lo_status "$d"; return 0
    fi
    ms_valid "$d" || die "Ungültige Domain (ohne „www.“). $use"
    case "$w" in
        status) lo_status "$d" ;;
        an|ein|on) lo_on "$d" || exit 1 ;;
        aus|off) lo_off "$d" || exit 1 ;;
        *) die "$use" ;;
    esac
}
# <<< gn-loona
