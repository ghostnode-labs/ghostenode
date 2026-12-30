# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-loginip: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-loginip (🔐 eigene Login-IP nur für die GhostNode-Anmeldung – Tests: tools/tests/loginip_root_test.sh, tools/tests/loginip_test.php)
# Eigene Umsetzung (Besitzerin 2026-12-11). Gelesen, nichts übernommen: nginx-Doku „How nginx processes a request“ und „Server names“
# (Auswahl erst nach Adresse:Port des listen, dann nach Host; default_server je Adresse:Port), ngx_http_ssl_module (ssl_reject_handshake),
# ufw(8) (prepend/insert, Ziel-Adresse „to“), iptables-extensions(8) (conntrack --ctorigdst), Docker-Doku „Packet filtering and firewalls“.
#   Wozu   Der Server hat eine zweite IPv4-Adresse. Die VRC-Nexus-App öffnet bei einem DNS-Ausfall NUR ihr Anmeldefenster über diese IP
#          (SNI/Host = Hauptdomain, Zertifikat wird auf den Namen geprüft); alle anderen Verbindungen nutzen die Haupt-IP.
#   nginx  eigene Server-Blöcke „listen IP:443 ssl“ / „listen IP:80“: für Verbindungen an diese IP ersetzen sie alle Blöcke mit „listen 443“
#          (nginx wählt zuerst nach Adresse:Port). Unbekannte Namen → TLS-Handshake abgelehnt bzw. 444; Hauptdomain → nur die Anmelde-Pfade
#          (Liste lip_nginx_text), alles andere 404. Der Hintergrund bekommt „X-GN-Login-IP: 1“: admin.php zeigt dort nur die Anmeldung
#          für eine App (auth_login_ip_gate), nie die Zentrale.
#   ufw    ganz oben: „allow 80/tcp an IP“, „allow 443/tcp an IP“, „deny alles andere an IP“ (Kommentare gn-loginip-…; vor allen allgemeinen
#          allow-Regeln, sonst gälte z. B. „allow 22/tcp“ auch für diese IP – ufw nimmt die erste passende Regel). SSH, Mail, Mumble, TURN,
#          FTPS, DNS, Wings … sind über diese IP damit zu.
#   Docker veröffentlichte Container-Ports (z. B. Mailcow 25/465/587/993/995/4190) laufen per DNAT an ufw vorbei: in DOCKER-USER ganz oben
#          „-m conntrack --ctorigdst IP -j DROP“ (Skript $LIP_DOCKER_FW, auch von ghostnode-docker-fw nach jedem Neuaufbau aufgerufen).
#   Befehl ghostnode loginip [status|an IP [--vorbereiten]|aus]  – Vorgabe aus: ohne „an“ passiert nichts. Wert in $LIP_CONF (kein Geheimnis).
#          „--vorbereiten“ setzt nur die Firewall (ufw + Docker), noch bevor die IP per netplan auf die Schnittstelle kommt; nginx folgt mit
#          „an IP“ bzw. „update“, sobald die IP dort liegt. Wird die Login-IP je zur Haupt-IP (Standard-Route), entfernt update alle Regeln
#          und den nginx-Block (sonst bekäme die Haupt-IP nur noch die Anmelde-Pfade bzw. wäre gesperrt) und warnt laut.
LIP_CONF=${LIP_CONF:-$CONF_DIR/loginip.conf}
LIP_NGINX_NAME=ghostnode-loginip.conf
LIP_DOCKER_FW=${LIP_DOCKER_FW:-/usr/local/sbin/ghostnode-loginip-fw}
LIP_CERT=${LIP_CERT:-/etc/letsencrypt/live/ghostnode}
LIP_HTTP_PORT=${LIP_HTTP_PORT:-80}     # nur für Tests änderbar (Wegwerf-nginx ohne root-Ports); die Firewall nimmt immer 80/443
LIP_HTTPS_PORT=${LIP_HTTPS_PORT:-443}
LIP_MARK=gn-loginip

lip_avail() { printf '%s' "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/$LIP_NGINX_NAME"; }
lip_enabled() { printf '%s' "${NGINX_ENABLED_DIR:-/etc/nginx/sites-enabled}/$LIP_NGINX_NAME"; }
lip_ip_valid() {   # lip_ip_valid IP → 0 = öffentliche IPv4-Adresse in Normalform (keine führenden Nullen, nicht privat/Loopback/Multicast/reserviert)
    [[ "${1:-}" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || return 1
    python3 -I -c 'import ipaddress, sys
a = ipaddress.ip_address(sys.argv[1])
sys.exit(0 if a.version == 4 and str(a) == sys.argv[1] and a.is_global and not a.is_multicast else 1)' "$1" 2>/dev/null
}
lip_conf_ip() {   # gespeicherte Login-IP (nur eine gültig aussehende Zeile LIP_IP='a.b.c.d'; die Datei wird nie ausgeführt)
    [ -f "$LIP_CONF" ] || return 0
    sed -n "s/^LIP_IP='\([0-9.]\{7,15\}\)'\$/\1/p" "$LIP_CONF" | tail -n 1
}
lip_conf_write() {   # lip_conf_write IP|'' (leer = aus)
    install -d -m 0750 "$CONF_DIR"
    if [ -z "${1:-}" ]; then rm -f "$LIP_CONF"; return 0; fi
    { echo "# erzeugt von ghostnode-root.sh (ghostnode loginip) – eigene Login-IP, kein Geheimnis; ändern nur mit: ghostnode loginip an|aus"
      printf "LIP_IP='%s'\n" "$1"; } > "$LIP_CONF.tmp"
    chmod 0644 "$LIP_CONF.tmp"; mv -f "$LIP_CONF.tmp" "$LIP_CONF"
}
lip_iface() {   # lip_iface IP → Schnittstelle, auf der die Adresse liegt (leer = auf keiner)
    ip -o -4 addr show 2>/dev/null | awk -v ip="$1" '{for (i = 1; i < NF; i++) if ($i == "inet") { split($(i+1), a, "/"); if (a[1] == ip) { print $2; exit } }}'
}
lip_netplan_hint() {   # klare Anleitung, wenn die Adresse (noch) nicht auf dem Server liegt – nichts wird automatisch an netplan geändert
    local ifc; ifc=$(ip -4 route show default 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="dev") {print $(i+1); exit}}')
    echo "  Die Adresse $1 liegt auf keiner Schnittstelle dieses Servers (ip -o -4 addr). So richtest du sie ein (MC-HOST24, netplan):"
    echo "    0. Zuerst die Firewall (dann ist die IP vom ersten Moment an abgeschirmt): ghostnode loginip an $1 --vorbereiten"
    echo "    1. Im Kundenbereich von MC-HOST24 prüfen, dass die zusätzliche IP diesem Server zugewiesen ist (Netzmaske/Gateway stehen dort)."
    echo "    2. /etc/netplan/*.yaml sichern (cp … …bak) und bei der Schnittstelle ${ifc:-<name>} unter „addresses:“ zusätzlich „- $1/32“ eintragen"
    echo "       (Haupt-IP und Gateway unverändert lassen – die Haupt-IP bleibt die Absender-Adresse für Mail/RDNS)."
    echo "    3. netplan try   (übernimmt nur nach Bestätigung, sonst automatisch zurück)   – danach: ip -o -4 addr | grep $1"
    echo "    4. ghostnode loginip an $1   (richtet jetzt auch nginx ein und testet)"
}

# ---------------------------------------------------------------- nginx
lip_nginx_reject_ok() {   # ssl_reject_handshake gibt es ab nginx 1.19.4
    local v a b c; v=$( { declare -F nginx_ver >/dev/null && nginx_ver; } || true); [ -n "$v" ] || return 1
    IFS=. read -r a b c <<<"$v"; [[ "$a$b$c" =~ ^[0-9]+$ ]] || return 1
    (( a > 1 || (a == 1 && (b > 19 || (b == 19 && c >= 4))) ))
}
lip_proxy() {   # Weitergabe an Apache wie beim Haupt-Block, plus fester Kopf X-GN-Login-IP (vom Browser gesendete Werte werden überschrieben)
    echo "        proxy_pass http://127.0.0.1:$BACKEND_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    if declare -F front_nginx_line >/dev/null; then front_nginx_line; else echo '        proxy_set_header X-GN-Front "";'; fi   # 🛡 Nachweis „über nginx“ (gn-web)
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto \$scheme;"
    echo "        proxy_set_header X-GN-Login-IP 1;"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_hide_header Upgrade;"
    echo "        proxy_read_timeout 60s;"
}
lip_nginx_text() {   # lip_nginx_text IP → Server-Blöcke für die Login-IP (Hauptdomain, gleiches Zertifikat; nur die Anmelde-Pfade)
    local ip=$1 h2l='' h2o='' d=${DOMAIN:?}
    if declare -F nginx_h2_listen >/dev/null; then h2l=$(nginx_h2_listen); h2o=$(nginx_h2_on); fi
    echo "# erzeugt von ghostnode-root.sh (Block gn-loginip) – Login-IP $ip: nur die GhostID-Anmeldung (nicht von Hand ändern,"
    echo "# wird von „ghostnode loginip an“ und „ghostnode update“ neu geschrieben). Für Verbindungen an $ip gelten NUR diese Blöcke."
    echo "server {"
    echo "    listen $ip:$LIP_HTTP_PORT default_server;"
    echo "    server_name _;"
    echo "    access_log off;"
    echo "    return 444;"
    echo "}"
    echo "server {"
    echo "    listen $ip:$LIP_HTTP_PORT;"
    echo "    server_name $d;"
    echo "    server_tokens off;"
    echo "    access_log /var/log/nginx/ghostnode-loginip.access.log;"
    echo "    location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    echo "    location / { return 301 https://$d\$request_uri; }"
    echo "}"
    echo "server {"
    echo "    listen $ip:$LIP_HTTPS_PORT ssl default_server$h2l;"
    echo "    server_name _;"
    if lip_nginx_reject_ok; then echo "    ssl_reject_handshake on;"
    else echo "    ssl_certificate $LIP_CERT/fullchain.pem;"; echo "    ssl_certificate_key $LIP_CERT/privkey.pem;"; fi
    echo "    access_log off;"
    echo "    return 444;"   # falscher Host-Kopf bei passendem SNI landet hier: nie etwas ausliefern
    echo "}"
    echo "server {"
    echo "    listen $ip:$LIP_HTTPS_PORT ssl$h2l;"; [ -n "$h2o" ] && echo "$h2o"
    echo "    server_name $d;"
    echo "    ssl_certificate $LIP_CERT/fullchain.pem;"; echo "    ssl_certificate_key $LIP_CERT/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_cache shared:GhostNodeSSL:10m;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "    server_tokens off;"
    echo "    client_max_body_size 1m;"
    echo "    access_log /var/log/nginx/ghostnode-loginip.access.log;"
    echo "    error_log /var/log/nginx/ghostnode-loginip.error.log;"
    # Pfad (ohne Anfrage) mit „..“, kodiertem Punkt/Schrägstrich/Backslash oder „//“: nie weiterreichen (Apache könnte anders normalisieren)
    echo "    if (\$request_uri ~ \"^[^?]*(\\.\\.|%2[EeFf]|%5[Cc]|\\\\\\\\|//)\") { return 404; }"
    if [ -n "${WEB_DIR:-}" ]; then
        echo "    error_page 502 /__gn_err/502.html;"; echo "    error_page 503 /__gn_err/503.html;"; echo "    error_page 504 /__gn_err/504.html;"
        echo "    location ^~ /__gn_err/ { internal; alias $WEB_DIR/errors/; add_header Cache-Control \"no-store\" always; }"
    fi
    echo "    # OpenID-Metadaten + Schlüssel, OAuth-Endpunkte (Rewrite in .htaccess bzw. oauth.php direkt – so ruft es die App auf)"
    echo "    location = /.well-known/openid-configuration {"; echo "        limit_except GET { deny all; }"; lip_proxy; echo "    }"
    echo "    location ~ ^/oauth/(authorize|token|userinfo|revoke|jwks)\$ {"; echo "        limit_except GET POST { deny all; }"; lip_proxy; echo "    }"
    echo "    location = /oauth.php {"; echo "        limit_except GET POST { deny all; }"; lip_proxy; echo "    }"
    echo "    # Anmeldeseite + zweiter Faktor: nur mit Rücksprung zu einer App-Anmeldung (next=oauth.php?…); admin.php prüft selbst noch einmal"
    echo "    # Maßgeblich ist auth_login_ip_gate() in admin.php (dekodiert, letzter Wert zählt) – hier nur grob vorab: keine %-kodierten"
    echo "    # oder Feld-Namen mit [ ], next nur einmal (auch NEXT/Next), sonst kurze Seite „Fenster schließen“ statt der Zentrale"
    echo "    location = /admin.php {"
    echo "        default_type text/plain;"
    echo "        if (\$args ~ \"(^|&)[^=&]*(%|\\[)\") { return 404; }"
    echo "        if (\$args ~* \"(^|&)next=.*&next=\") { return 404; }"
    echo "        if (\$arg_next !~ \"^oauth\\.php(%3[Ff]|\\?)\") { return 404 \"Bitte dieses Fenster schliessen und die Anmeldung in der App neu starten.\\n\"; }"
    echo "        limit_except GET POST { deny all; }"; lip_proxy; echo "    }"
    echo "    # Passkey/Sicherheitsschlüssel: nur die beiden Anmelde-Schritte (Hinzufügen/Bestätigen gehört in die Zentrale)"
    echo "    location = /webauthn.php {"
    echo "        if (\$args !~ \"^a=login_(options|finish)\$\") { return 404; }"
    echo "        limit_except POST { deny all; }"; lip_proxy; echo "    }"
    echo "    location = /session.php {"
    echo "        if (\$args !~ \"^a=(check|extend)\$\") { return 404; }"
    echo "        limit_except GET POST { deny all; }"; lip_proxy; echo "    }"
    echo "    location = /uebersetzen.php {"
    echo "        if (\$args !~ \"^js=1(&v=[A-Za-z0-9._%-]{0,64})?\$\") { return 404; }"
    echo "        limit_except GET { deny all; }"; lip_proxy; echo "    }"
    echo "    # Stile, Skripte, Bilder der Anmeldeseiten (nur Dateien mit diesen Endungen, nie „.php“ irgendwo im Pfad); Fehler des Hintergrunds"
    echo "    # werden nie durchgereicht (eigene 404)"
    echo "    location ~* ^/assets/(css|js|img)/(?!.*\\.php)[A-Za-z0-9._/-]+\\.(css|js|png|jpe?g|webp|gif|svg|ico|woff2?)\$ {"
    echo "        limit_except GET { deny all; }"; lip_proxy
    echo "        proxy_intercept_errors on;"
    echo "        error_page 400 401 403 404 405 410 500 502 503 504 =404 @gn_lip_404;"
    echo "    }"
    echo "    location @gn_lip_404 { default_type text/plain; return 404 \"Nicht gefunden\\n\"; }"
    echo "    location / { return 404; }"
    echo "}"
}
lip_nginx_apply() {   # lip_nginx_apply IP → 0 ok (geändert oder schon aktuell), 1 Fehler (alter Stand bleibt)
    local ip=$1 f en new old='' why oldlink=''
    f=$(lip_avail); en=$(lip_enabled)
    command -v nginx >/dev/null 2>&1 || { warn "Login-IP: nginx fehlt."; return 1; }
    [ -s "$LIP_CERT/fullchain.pem" ] && [ -s "$LIP_CERT/privkey.pem" ] || { warn "Login-IP: kein Zertifikat in $LIP_CERT – zuerst: ghostnode certs"; return 1; }
    new=$(lip_nginx_text "$ip")
    if [ -f "$f" ] && [ "$(cat "$f")" = "$new" ] && [ "$(readlink "$en" 2>/dev/null)" = "$f" ]; then return 0; fi
    if [ -f "$f" ]; then old=$(mktemp); cp -a "$f" "$old"; fi
    [ -L "$en" ] && oldlink=$(readlink "$en")
    printf '%s\n' "$new" > "$f.tmp" && chmod 0644 "$f.tmp" && mv -f "$f.tmp" "$f"
    ln -sfn "$f" "$en"
    if ! why=$(nginx -t 2>&1); then
        # Rücknahme: Datei UND Einschalt-Verweis genau wie vorher
        if [ -n "$old" ]; then cat "$old" > "$f"; else rm -f "$f"; fi
        if [ -n "$oldlink" ]; then ln -sfn "$oldlink" "$en"; else rm -f "$en"; fi
        rm -f "$old"
        warn "Login-IP: nginx-Konfiguration fehlerhaft – zurückgenommen, alter Stand bleibt: $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"
        return 1
    fi
    rm -f "$old"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "Login-IP: nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"; return 1; }
    ok "nginx: Login-IP $ip – nur die Anmelde-Pfade der Hauptdomain, alles andere 404/444"
}
lip_nginx_remove() {
    local f en; f=$(lip_avail); en=$(lip_enabled)
    [ -e "$f" ] || [ -L "$en" ] || return 0
    rm -f "$en" "$f"
    if command -v nginx >/dev/null 2>&1; then
        if nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || true
        else warn "Login-IP: nginx -t schlägt nach dem Entfernen fehl (nicht durch diesen Block) – bitte prüfen: nginx -t"; fi
    fi
    ok "nginx: Server-Blöcke der Login-IP entfernt"
}

# ---------------------------------------------------------------- ufw (Reihenfolge: ganz oben, vor allen allgemeinen allow-Regeln)
lip_ufw_specs() {   # lip_ufw_specs IP → „SCHLÜSSEL|AKTION|REGEL|KOMMENTAR“ in Ziel-Reihenfolge (oben → unten)
    printf '%s\n' "80|allow|proto tcp from any to $1 port 80|$LIP_MARK-80 HTTP Login-IP" \
                  "443|allow|proto tcp from any to $1 port 443|$LIP_MARK-443 HTTPS Login-IP" \
                  "rest|deny|from any to $1|$LIP_MARK-rest alles andere an die Login-IP gesperrt"
}
lip_ufw_lines() {   # Regeln in Auswertungs-Reihenfolge: aktiv „ufw status numbered“ (ohne „[ n] “), sonst „ufw show added“ (ohne „ufw “)
    if ufw status 2>/dev/null | grep '^Status: active' >/dev/null; then ufw status numbered 2>/dev/null | sed -n 's/^\[ *[0-9]*\] //p'
    else ufw show added 2>/dev/null | sed -n 's/^ufw //p'; fi
}
lip_ufw_order() {   # lip_ufw_order IP → je Regel ein Wort: 80 / 443 / rest (eigene Regel, „?“ = andere IP) bzw. „-“ (fremde Regel), z. B. „80 443 rest - -“
    lip_ufw_lines | awk -v ip="$1" -v m="$LIP_MARK-" '
        { k = "-" }
        index($0, m) { s = substr($0, index($0, m) + length(m)); split(s, a, /[^0-9a-z]/); k = a[1]; if (index(" " $0 " ", " " ip " ") == 0) k = k "?" }
        { printf "%s%s", (NR > 1 ? " " : ""), k } END { print "" }'
}
lip_ufw_ok() {   # lip_ufw_ok IP → 0, wenn genau unsere drei Regeln ganz oben stehen (80, 443, Rest) und es sonst keine gn-loginip-Regel gibt
    local w; local -a o
    read -ra o <<<"$(lip_ufw_order "$1")"
    [ "${o[0]:-} ${o[1]:-} ${o[2]:-}" = "80 443 rest" ] || return 1
    for w in "${o[@]:3}"; do [ "$w" = - ] || return 1; done
    return 0
}
lip_ufw_top() {   # lip_ufw_top AKTION REGEL… KOMMENTAR → Regel ganz oben: prepend (ufw ≥ 0.36), sonst insert 1, bei leerer Liste normal anfügen
    local act=$1 cmt=${*: -1}; shift; set -- "${@:1:$#-1}"
    ufw prepend "$act" "$@" comment "$cmt" >/dev/null 2>&1 && return 0
    ufw insert 1 "$act" "$@" comment "$cmt" >/dev/null 2>&1 && return 0
    [ -z "$(ufw show added 2>/dev/null | sed -n 's/^ufw //p')" ] && ufw "$act" "$@" comment "$cmt" >/dev/null 2>&1
}
lip_ufw_own() {   # eigene Regeln, wie ufw sie selbst schreibt: „AKTION REGEL|KOMMENTAR“ je Zeile, optional nur Schlüssel $1 (z. B. tmp)
    ufw show added 2>/dev/null | sed -n 's/^ufw //p' | grep -F -- "$LIP_MARK-${1:-}" | sed "s/ comment '\(.*\)'\$/|\1/"
}
lip_ufw_del_line() {   # lip_ufw_del_line „AKTION REGEL|KOMMENTAR“ → genau diese Regel löschen (über die Regel, nie über eine Nummer):
    local r=${1%%|*} c=${1#*|}; local -a w   # erst ohne, dann mit Kommentar (je nach ufw-Version)
    read -ra w <<<"$r"
    ufw delete "${w[@]}" >/dev/null 2>&1 && return 0
    [ "$c" != "$1" ] && ufw delete "${w[@]}" comment "$c" >/dev/null 2>&1
}
lip_ufw_del() { ufw delete "$@" >/dev/null 2>&1; }   # lip_ufw_del AKTION REGEL…
lip_ufw_remove() {   # lip_ufw_remove [IP…] → gn-loginip-Regeln weg – immer über die Regel selbst (Liste aus „ufw show added“ + bekannte IPs)
    command -v ufw >/dev/null 2>&1 || return 0
    local l ip act spec i=0 only=${LIP_UFW_ONLY:-}
    while [ $i -lt 20 ]; do   # „show added“ liefert die Regel in ufws eigener Schreibweise – genau so wieder löschen
        l=$(lip_ufw_own "$only" | head -n 1); [ -n "$l" ] || break
        lip_ufw_del_line "$l" || { warn "Login-IP: ufw-Regel „${l%%|*}“ ließ sich nicht entfernen"; break; }
        i=$((i + 1))
    done
    if [ -z "$only" ]; then
        for ip in "$@"; do
            [ -n "$ip" ] || continue
            while IFS='|' read -r _ act spec _; do
                # shellcheck disable=SC2086
                lip_ufw_del "$act" $spec || true
            done < <(lip_ufw_specs "$ip"; lip_ufw_tmp_specs "$ip")
        done
    fi
    if [ -n "$(lip_ufw_own "$only")" ]; then warn "Login-IP: ufw-Regeln mit $LIP_MARK-${only} bleiben – von Hand prüfen: ufw status numbered"; return 1; fi
    return 0
}
lip_ufw_tmp_specs() {   # vorübergehende Sperre während des Umsortierens (andere Regel als „Rest“, sonst überspränge ufw sie als doppelt)
    printf '%s\n' "tmp|deny|proto tcp from any to $1|$LIP_MARK-tmp Umsortieren" "tmp|deny|proto udp from any to $1|$LIP_MARK-tmp Umsortieren"
}
lip_ufw_active() { ufw status 2>/dev/null | grep '^Status: active' >/dev/null; }
lip_ufw_apply() {   # lip_ufw_apply IP → 0 = Regeln stehen richtig und ufw ist an; 2 = Regeln stehen, ufw ist AUS; 1 = Fehler
    local ip=$1 act spec cmt rc=0
    command -v ufw >/dev/null 2>&1 || { warn "Login-IP: ufw fehlt – auf dieser IP ist nichts gesperrt (ghostnode update --only=fw richtet ufw ein)."; return 1; }
    if ! lip_ufw_ok "$ip"; then
        # ohne Lücke: 1. vorübergehende Sperre (tcp+udp an die IP) ganz oben, 2. alte eigene Regeln weg, 3. neue darüber, 4. Sperre weg
        while IFS='|' read -r _ act spec cmt; do
            # shellcheck disable=SC2086
            lip_ufw_top "$act" $spec "$cmt" || warn "Login-IP: vorübergehende Sperre „$act $spec“ ließ sich nicht setzen"
        done < <(lip_ufw_tmp_specs "$ip")
        local l
        # alle übrigen eigenen Regeln (auch zu einer alten IP) weg – in ufws eigener Schreibweise, über die Regel
        while IFS= read -r l; do [ -n "$l" ] || continue; lip_ufw_del_line "$l" || true; done < <(lip_ufw_own | grep -vF -- "$LIP_MARK-tmp" || true)
        while IFS='|' read -r _ act spec cmt; do   # in umgekehrter Reihenfolge nach oben schieben → 80, 443, Rest (über der Sperre)
            # shellcheck disable=SC2086
            lip_ufw_top "$act" $spec "$cmt" || { warn "Login-IP: ufw-Regel „$act $spec“ ließ sich nicht setzen"; rc=1; }
        done < <(lip_ufw_specs "$ip" | tac)
        LIP_UFW_ONLY=tmp lip_ufw_remove || rc=1
        # shellcheck disable=SC2086
        while IFS='|' read -r _ act spec _; do lip_ufw_del "$act" $spec || true; done < <(lip_ufw_tmp_specs "$ip")   # Rückfall über die bekannte Regel
        if [ "$rc" != 0 ] || ! lip_ufw_ok "$ip"; then
            warn "Login-IP: ufw-Regeln stehen nicht ganz oben ($(lip_ufw_order "$ip" | cut -c1-60)) – von Hand prüfen: ufw status numbered"
            return 1
        fi
        ok "ufw: an $ip nur 80/443 (tcp), alles andere gesperrt – Regeln ganz oben, vor allen allgemeinen Freigaben"
    fi
    if ! lip_ufw_active; then
        warn "Login-IP: ufw ist AUS – die Regeln stehen, greifen aber erst mit „ufw enable“ (vorher: ghostnode update --only=fw). Die Login-IP ist NICHT abgeschirmt."
        return 2
    fi
    return 0
}

# ---------------------------------------------------------------- Docker (DOCKER-USER: veröffentlichte Container-Ports laufen an ufw vorbei)
lip_docker_rule() { printf -- '-m conntrack --ctorigdst %s -m comment --comment %s -j DROP' "$1" "$LIP_MARK"; }
lip_docker_expect() { printf -- '-A DOCKER-USER -m conntrack --ctorigdst %s -m comment --comment %s -j DROP' "$1" "$LIP_MARK"; }   # so zeigt „iptables -S“ die Regel (conntrack ohne /32)
lip_docker_text() {   # lip_docker_text IP → Skript, das die Regel ganz oben in DOCKER-USER hält (idempotent; ghostnode-docker-fw ruft es nach -F auf)
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (Block gn-loginip) – Login-IP $1: veröffentlichte Docker-Ports (z. B. Mailcow) nie über diese IP.
# Aufgerufen von ghostnode loginip/update und von ghostnode-docker-fw (nach jedem Neuaufbau der Kette DOCKER-USER).
command -v iptables >/dev/null 2>&1 || exit 0
iptables -n -L DOCKER-USER >/dev/null 2>&1 || exit 0
R='$(lip_docker_rule "$1")'
E='$(lip_docker_expect "$1")'
# steht die Regel schon als erste und nur einmal da? Dann nichts tun.
if [ "\$(iptables -S DOCKER-USER | sed -n '2s#/32 # #p;2p' | sed -n 1p)" = "\$E" ] && [ "\$(iptables -S DOCKER-USER | grep -c -- '--comment $LIP_MARK ')" = 1 ]; then exit 0; fi
while iptables -D DOCKER-USER \$R 2>/dev/null; do :; done
iptables -I DOCKER-USER 1 \$R
EOF
}
lip_docker_apply() {   # lip_docker_apply IP – Skript schreiben und ausführen (ohne Docker: nur das Skript, greift ab dem ersten Docker-Start)
    local t; t=$(lip_docker_text "$1")
    if [ ! -f "$LIP_DOCKER_FW" ] || [ "$(cat "$LIP_DOCKER_FW")" != "$t" ]; then
        printf '%s\n' "$t" > "$LIP_DOCKER_FW.tmp" && chmod 0700 "$LIP_DOCKER_FW.tmp" && mv -f "$LIP_DOCKER_FW.tmp" "$LIP_DOCKER_FW"
    fi
    if command -v iptables >/dev/null 2>&1 && iptables -n -L DOCKER-USER >/dev/null 2>&1; then
        "$LIP_DOCKER_FW" || { warn "Login-IP: Docker-Regel (DOCKER-USER) ließ sich nicht setzen – iptables prüfen."; return 1; }
        ok "Docker: Container-Ports über $1 gesperrt (DOCKER-USER, ganz oben)"
    fi
    [ -f "${FW_DOCKER_FW:-/usr/local/sbin/ghostnode-docker-fw}" ] && ! grep -qF "$LIP_DOCKER_FW" "${FW_DOCKER_FW:-/usr/local/sbin/ghostnode-docker-fw}" \
        && warn "Login-IP: ghostnode-docker-fw ist noch alt (ruft $LIP_DOCKER_FW nicht auf) – einmal: ghostnode update --only=fw"
    return 0
}
lip_docker_remove() {   # lip_docker_remove [IP…] – eigene Regeln aus DOCKER-USER, Skript weg
    local ip r
    if command -v iptables >/dev/null 2>&1 && iptables -n -L DOCKER-USER >/dev/null 2>&1; then
        for ip in "$@"; do
            [ -n "$ip" ] || continue
            read -ra r <<<"$(lip_docker_rule "$ip")"
            while iptables -D DOCKER-USER "${r[@]}" 2>/dev/null; do :; done
        done
        iptables -S DOCKER-USER 2>/dev/null | grep -- "--comment $LIP_MARK " >/dev/null && warn "Login-IP: Regel mit $LIP_MARK bleibt in DOCKER-USER – von Hand prüfen: iptables -S DOCKER-USER"
    fi
    rm -f "$LIP_DOCKER_FW"
    return 0
}
lip_docker_state() {   # → „aktiv“ | „fehlt“ | „ohne Docker“
    command -v iptables >/dev/null 2>&1 && iptables -n -L DOCKER-USER >/dev/null 2>&1 || { echo "ohne Docker"; return 0; }
    if [ "$(iptables -S DOCKER-USER 2>/dev/null | sed -n '2s#/32 # #p;2p' | sed -n 1p)" = "$(lip_docker_expect "$1")" ]; then echo aktiv; else echo fehlt; fi
}

# ---------------------------------------------------------------- Selbsttest (lokal per curl --resolve; Zertifikat wird auf den Namen geprüft)
lip_code() {   # lip_code SCHEMA HOST PFAD IP → HTTP-Code (000 = keine Antwort / Handshake abgelehnt)
    local port=$LIP_HTTPS_PORT; [ "$1" = http ] && port=$LIP_HTTP_PORT
    local c; c=$(curl --noproxy '*' -s --path-as-is -o /dev/null -w '%{http_code}' --max-time 8 --max-redirs 0 --resolve "$2:$port:$4" "$1://$2:$port$3" 2>/dev/null || true)
    printf '%s' "${c:-000}"
}
lip_selftest() {   # lip_selftest IP → 0 = alles wie erwartet; je Prüfung eine Zeile
    local ip=$1 d=${DOMAIN:?} c bad=0 h n=0 hosts=()
    lip_t() { if [ "$1" = 1 ]; then echo "    ✔ $2"; else echo "    ✖ $2"; bad=1; fi; }
    c=$(lip_code https "$d" /.well-known/openid-configuration "$ip"); lip_t $(( c == 200 )) "https://$d/.well-known/openid-configuration über $ip → $c (erwartet 200, Zertifikat geprüft)"
    c=$(lip_code https "$d" '/admin.php?next=oauth.php%3Fr%3Dauthorize' "$ip"); lip_t $(( c == 200 )) "Anmeldeseite (admin.php?next=oauth.php…) → $c (erwartet 200)"
    for h in /admin.php '/admin.php?tab=users' /index.php / /api.php /client.php /data/config.php /uploads/ /pma.php '/oauth.php/../admin.php' '/assets/css/%2e%2e/%2e%2e/admin.php'; do
        c=$(lip_code https "$d" "$h" "$ip"); lip_t $(( c == 404 || c == 403 || c == 405 || c == 0 )) "$h → $c (erwartet gesperrt)"
    done
    c=$(lip_code http "$d" /admin.php "$ip"); lip_t $(( c == 301 )) "http://$d → $c (erwartet 301 auf https)"
    hosts=("www.$d")
    if [ -f "$CONF_DIR/nginx-sites" ]; then
        while IFS='|' read -r _ h _ _; do for h in $h; do [ "$h" != "$d" ] && [ "$h" != "www.$d" ] && hosts+=("$h"); done; done < "$CONF_DIR/nginx-sites"
    fi
    for h in "${hosts[@]}"; do
        n=$((n + 1)); [ "$n" -le 8 ] || break
        c=$(lip_code https "$h" / "$ip"); lip_t $(( c == 0 )) "andere Subdomain https://$h über $ip → $([ "$c" = 000 ] && echo 'abgelehnt' || echo "$c") (erwartet abgelehnt)"
    done
    c=$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' --max-time 8 -H "Host: www.$d" --resolve "$d:$LIP_HTTPS_PORT:$ip" "https://$d:$LIP_HTTPS_PORT/" 2>/dev/null || true); c=${c:-000}
    # 444 = Verbindung zu; neuere nginx lehnen den abweichenden Namen schon selbst mit 421 (Misdirected Request) ab
    lip_t $(( c == 0 || c == 421 )) "richtiger TLS-Name, fremder Host-Kopf (www.$d) → $(case "$c" in 000) echo abgelehnt ;; 421) echo 'abgelehnt (421)' ;; *) echo "$c" ;; esac) (erwartet abgelehnt)"
    unset -f lip_t
    return $bad
}

# ---------------------------------------------------------------- an / aus / Zustand
lip_check_ip() {   # lip_check_ip IP [vorbereiten] → 0 = darf benutzt werden; sonst klare Meldung
    local ip=$1 main ifc
    lip_ip_valid "$ip" || { warn "Login-IP: „$ip“ ist keine öffentliche IPv4-Adresse in Normalform (z. B. 45.81.234.104)."; return 1; }
    main=$(public_ip 2>/dev/null || true)
    [ "$ip" != "$main" ] || { warn "Login-IP: $ip ist die Haupt-IP (Absender der Standard-Route) – die Login-IP muss eine ZUSÄTZLICHE Adresse sein."; return 1; }
    ifc=$(lip_iface "$ip")
    if [ -z "$ifc" ] && [ "${2:-}" != vorbereiten ]; then
        warn "Login-IP: $ip liegt auf keiner Schnittstelle dieses Servers – nichts geändert."; lip_netplan_hint "$ip"; return 1
    fi
    LIP_IFC=$ifc; LIP_MAIN=$main
    return 0
}
lip_is_main() { [ -n "${1:-}" ] && [ "$1" = "$(public_ip 2>/dev/null || true)" ]; }   # ist die Login-IP (inzwischen) die Haupt-IP?
lip_disarm() {   # lip_disarm IP – Login-IP ist zur Haupt-IP geworden: NIE Regeln setzen, eigene entfernen, laut warnen (Einstellung bleibt)
    warn "‼ Login-IP $1 ist jetzt die HAUPT-IP (Absender der Standard-Route) – alle Login-IP-Regeln und der nginx-Block werden entfernt, sonst wäre der ganze Server gesperrt bzw. nur die Anmeldung erreichbar. netplan prüfen, dann: ghostnode loginip aus bzw. an <zusätzliche IP>"
    lip_nginx_remove; lip_ufw_remove "$1" || true; lip_docker_remove "$1"
}
lip_apply() {   # lip_apply IP → nginx (nur wenn die IP auf einer Schnittstelle liegt), ufw, Docker; 0 = alles gesetzt und wirksam
    local ip=$1 rc=0 u=0
    if lip_is_main "$ip"; then lip_disarm "$ip"; return 1; fi
    if [ -n "$(lip_iface "$ip")" ]; then lip_nginx_apply "$ip" || rc=1
    else warn "Login-IP $ip liegt (noch) auf keiner Schnittstelle – nur die Firewall ist gesetzt, nginx folgt, sobald sie dort liegt (netplan)."; rc=1; fi
    lip_ufw_apply "$ip" || u=$?
    [ "$u" = 0 ] || rc=1
    lip_docker_apply "$ip" || rc=1
    return $rc
}
lip_on() {   # ghostnode loginip an IP [--vorbereiten]
    local ip=$1 mode=${2:-} old rc=0 u=0
    [ "${FRONT:-nginx}" = nginx ] || { die "Login-IP geht nur mit nginx vorne (FRONT=$FRONT)."; return 1; }
    [ -n "${DOMAIN:-}" ] || { die "Keine Domain eingerichtet – zuerst: ghostnode install"; return 1; }
    step "Login-IP $ip (nur GhostID-Anmeldung)$([ "$mode" = vorbereiten ] && echo ' – vorbereiten: nur Firewall')"
    lip_check_ip "$ip" "$mode" || return 1
    [ -n "$LIP_IFC" ] || mode=vorbereiten   # liegt sie schon auf der Schnittstelle, ist „--vorbereiten“ ein normales „an“
    old=$(lip_conf_ip)
    if [ "$mode" != vorbereiten ]; then
        # zuerst nginx (bei Fehler bleibt der alte Block und an der Firewall ändert sich nichts), dann die Firewall
        lip_nginx_apply "$ip" || { warn "Login-IP nicht eingeschaltet (nginx) – Firewall unverändert."; return 1; }
    fi
    if [ -n "$old" ] && [ "$old" != "$ip" ]; then
        [ "$mode" = vorbereiten ] && lip_nginx_remove
        lip_ufw_remove "$old" || rc=1; lip_docker_remove "$old"
    fi
    lip_conf_write "$ip"
    lip_ufw_apply "$ip" || u=$?
    [ "$u" = 0 ] || rc=1
    lip_docker_apply "$ip" || rc=1
    echo "  ℹ SSH, Mail, Mumble, TURN, FTPS und alle übrigen Dienste sind über $ip gesperrt – SSH weiter über die Haupt-IP ${LIP_MAIN:-}."
    if [ "$mode" = vorbereiten ]; then
        [ "$rc" = 0 ] && ok "Login-IP $ip vorbereitet: Firewall steht. Jetzt die IP per netplan auf die Schnittstelle legen, dann: ghostnode loginip an $ip"
        [ "$rc" = 0 ] || warn "Login-IP $ip: Vorbereitung NICHT vollständig (siehe oben)."
        return $rc
    fi
    echo "  Selbsttest:"; lip_selftest "$ip" || rc=1
    if [ "$rc" = 0 ]; then ok "Login-IP $ip an (Schnittstelle $LIP_IFC, Haupt-IP ${LIP_MAIN:-?} bleibt für alles andere)"
    else warn "Login-IP $ip NICHT vollständig an$([ "$u" = 2 ] && echo ' – ufw ist AUS, die IP ist nicht abgeschirmt') – Details: ghostnode loginip status"; fi
    return $rc
}
lip_off() {   # ghostnode loginip aus – alles wieder entfernen (nginx, ufw, Docker, Einstellung)
    local ip; ip=$(lip_conf_ip)
    step "Login-IP aus"
    lip_nginx_remove
    lip_ufw_remove "$ip" || true
    lip_docker_remove "$ip"
    lip_conf_write ''
    ok "Login-IP aus${ip:+ ($ip)} – nginx-Blöcke, ufw- und Docker-Regeln entfernt"
    if [ -n "$ip" ] && [ -n "$(lip_iface "$ip")" ] && ! lip_is_main "$ip"; then
        warn "‼ $ip liegt weiter auf der Schnittstelle $(lip_iface "$ip") und liefert jetzt ALLES aus wie die Haupt-IP (alle Seiten und Subdomains, SSH, Mail …). Empfehlung: die IP aus netplan nehmen (/etc/netplan/*.yaml, netplan try) oder wieder einschalten: ghostnode loginip an $ip"
    fi
    return 0
}
lip_auto() {   # von install/update: nur wenn „an“ – Einstellungen neu schreiben (idempotent); Fehler brechen nie ab
    local ip; ip=$(lip_conf_ip); [ -n "$ip" ] || return 0
    (
        step "Login-IP $ip"
        lip_ip_valid "$ip" || { warn "Login-IP: gespeicherte Adresse $ip ist ungültig – nichts gesetzt. ghostnode loginip aus / an IP"; exit 1; }
        lip_apply "$ip"
    ) || warn "Login-IP: nicht vollständig eingerichtet – Details: ghostnode loginip status"
    return 0
}
lip_status() {   # ghostnode loginip status
    local ip ifc f en st rc=0; ip=$(lip_conf_ip)
    if [ -z "$ip" ]; then
        echo "  Login-IP: aus (ghostnode loginip an IP)"
        [ -e "$(lip_avail)" ] && echo "    ⚠ nginx-Block $(lip_avail) liegt noch da – ghostnode loginip aus räumt auf"
        command -v ufw >/dev/null 2>&1 && ufw show added 2>/dev/null | grep -- "$LIP_MARK-" >/dev/null && echo "    ⚠ ufw-Regeln mit $LIP_MARK liegen noch da – ghostnode loginip aus räumt auf"
        return 0
    fi
    echo "  Login-IP: $ip (Haupt-IP für alles andere: $(public_ip 2>/dev/null || echo '?'))"
    if lip_is_main "$ip"; then
        echo "    ✖ $ip ist jetzt die HAUPT-IP (Standard-Route) – Login-IP-Regeln werden NICHT gesetzt (update entfernt sie). netplan prüfen; dann ghostnode loginip aus bzw. an <zusätzliche IP>"
        return 1
    fi
    ifc=$(lip_iface "$ip")
    if [ -n "$ifc" ]; then echo "    ✔ liegt auf der Schnittstelle $ifc"; else echo "    ✖ liegt auf keiner Schnittstelle (vorbereitet: nur Firewall)"; lip_netplan_hint "$ip"; rc=1; fi
    f=$(lip_avail); en=$(lip_enabled)
    if [ -f "$f" ] && [ "$(readlink "$en" 2>/dev/null)" = "$f" ] && [ "$(cat "$f")" = "$(lip_nginx_text "$ip")" ]; then echo "    ✔ nginx-Block aktiv ($f)"
    elif [ -f "$f" ]; then echo "    ✖ nginx-Block veraltet oder nicht eingeschaltet – ghostnode loginip an $ip"; rc=1
    else echo "    ✖ nginx-Block fehlt – ghostnode loginip an $ip"; rc=1; fi
    if ! command -v ufw >/dev/null 2>&1; then echo "    ✖ ufw fehlt"; rc=1
    elif lip_ufw_ok "$ip"; then
        if lip_ufw_active; then echo "    ✔ ufw: 80/443 erlaubt, alles andere gesperrt (ganz oben)"; else echo "    ✖ ufw-Regeln stehen, aber ufw ist AUS – die IP ist NICHT abgeschirmt"; rc=1; fi
    else echo "    ✖ ufw-Regeln fehlen oder stehen nicht ganz oben ($(lip_ufw_order "$ip" | cut -c1-40)) – ghostnode loginip an $ip"; rc=1; fi
    st=$(lip_docker_state "$ip")
    case "$st" in aktiv) echo "    ✔ Docker: Container-Ports über $ip gesperrt" ;; "ohne Docker") echo "    – Docker: nicht installiert (Regel greift ab dem ersten Start über ghostnode-docker-fw)" ;; *) echo "    ✖ Docker: Regel fehlt in DOCKER-USER – ghostnode loginip an $ip"; rc=1 ;; esac
    if [ -n "$ifc" ]; then echo "  Selbsttest (lokal, curl --resolve):"; lip_selftest "$ip" || rc=1; fi
    echo "  ℹ Firewall nur über die Regel-Reihenfolge geprüft (lokale Tests laufen an ufw vorbei) – von außen testen: nc -vz $ip 22 muss scheitern, ebenso Port 25."
    echo "  ℹ SSH nur über die Haupt-IP; über $ip sind nur 80/443 offen."
    return $rc
}
cmd_loginip() {   # ghostnode loginip [status|an IP [--vorbereiten]|aus]
    local pos=() a vb=''
    for a in "${ARGS[@]}"; do case "$a" in --vorbereiten|--vorbereitung) vb=vorbereiten ;; -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status|pruefen|prüfen|test) lip_status ;;
        an|on|ein) [ -n "${pos[1]:-}" ] || die "Aufruf: ghostnode loginip an IP   (z. B. ghostnode loginip an 45.81.234.104)"; lip_on "${pos[1]}" "$vb" ;;
        aus|off) lip_off ;;
        *) die "Aufruf: ghostnode loginip [status|an IP [--vorbereiten]|aus]" ;;
    esac
}
# <<< gn-loginip
