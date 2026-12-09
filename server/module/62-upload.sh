# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-upload: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-upload (📤 GhostNode Upload: https://up.<domain> – nur statische Dateien, Tests: tools/tests/upload_root_test.sh)
# Die Webseite (upload.php, inc/modules/upload.php) prüft und kodiert jede Datei neu und legt sie unter $UPL_DIR/pub ab; nginx liefert dort
# NUR aus: kein PHP, kein Proxy, keine Ordnerliste, nur GET/HEAD, Content-Type aus der Endung, die die Webseite aus dem geprüften Inhalt
# vergibt (nie geraten: nosniff), Bilder inline + Cross-Origin-Resource-Policy cross-origin (Foren dürfen einbetten), PDF nur als Download,
# strenge CSP. Sperr-Marke pub/b/<ab>/<id> → 451, Weg-Marke pub/g/<ab>/<id> → 410. Kein Zugriffsprotokoll (Datenschutz).
# Eigene Herkunft ohne die Cookies der Webseite (Sitzungs-Cookie „__Host-“ gilt nur für die Hauptdomain).
# 🗄 Später Zusatzspeicher: GN_UPLOAD_DIR (Root-Script) und GN_UPLOAD_DIR für PHP auf denselben Ordner zeigen lassen – sonst ändert sich nichts.
UPL_DIR=${GN_UPLOAD_DIR:-/var/lib/ghostnode-upload}
UPL_FILES="up.css 404.html 410.html 451.html"
upl_host() { echo "up.${DOMAIN,,}"; }
upl_src() { echo "${GN_UPL_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/upload-web}"; }   # server/upload-web im Checkout
upl_nginx_body() {   # upl_nginx_body ORDNER – Inhalt des Server-Blocks (aus nginx_site … upload); $tls kommt aus nginx_site
    local d=$1 hsts="" id='([0-9A-Za-z]{2})([0-9A-Za-z]{10})'
    [ -n "${tls:-}" ] && hsts="add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always; "
    # add_header in einem location-Block ersetzt die des Servers → in jedem Block alle Köpfe
    local base="${hsts}add_header X-Content-Type-Options \"nosniff\" always; add_header Referrer-Policy \"no-referrer\" always; add_header X-Robots-Tag \"noindex, nofollow\" always;"
    local gate="limit_except GET HEAD { deny all; }"
    local file_csp="add_header Content-Security-Policy \"default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox\" always;"
    local page_csp="add_header Content-Security-Policy \"default-src 'none'; img-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'\" always; add_header X-Frame-Options \"DENY\" always;"
    local marks='if (-f $document_root/b/$1/$1$2) { return 451; } if (-f $document_root/g/$1/$1$2) { return 410; }'
    echo "    access_log off;"; echo "    error_log /var/log/nginx/ghostnode-upload.error.log crit;"
    echo "    root $d;"; echo "    autoindex off;"; echo "    server_tokens off;"; echo "    client_max_body_size 1k;"; echo "    disable_symlinks on;"
    echo "    types { image/png png; image/jpeg jpg; image/webp webp; image/gif gif; application/pdf pdf; text/html html; text/css css; }"
    echo "    default_type application/octet-stream;"; echo "    charset utf-8;"
    echo "    error_page 404 /assets/404.html;"; echo "    error_page 410 /assets/410.html;"; echo "    error_page 451 /assets/451.html;"
    echo "    $base $page_csp add_header Cache-Control \"no-store\" always;"
    echo "    location = / { return 302 https://$DOMAIN/upload.php; }"
    echo "    location ^~ /assets/ { $gate $base $page_csp add_header Cache-Control \"public, max-age=3600\" always; try_files \$uri =404; }"
    echo "    location ~ \"^/$id\\.(png|jpg|webp|gif)\$\" { $gate $marks $base $file_csp add_header Content-Disposition \"inline\" always; add_header Cross-Origin-Resource-Policy \"cross-origin\" always; add_header Cache-Control \"public, max-age=3600\" always; try_files /f/\$1/\$1\$2.\$3 =404; }"
    echo "    location ~ \"^/$id\\.pdf\$\" { $gate $marks $base $file_csp add_header Content-Disposition \"attachment; filename=\\\"\$1\$2.pdf\\\"\" always; add_header Cross-Origin-Resource-Policy \"same-site\" always; add_header Cache-Control \"public, max-age=3600\" always; try_files /f/\$1/\$1\$2.pdf =404; }"
    echo "    location ~ \"^/t/$id\\.(webp|png)\$\" { $gate $marks $base $file_csp add_header Content-Disposition \"inline\" always; add_header Cross-Origin-Resource-Policy \"cross-origin\" always; add_header Cache-Control \"public, max-age=3600\" always; try_files /t/\$1/\$1\$2.\$3 =404; }"
    echo "    location ~ \"^/v/$id\$\" { $gate $marks $base $page_csp add_header Cache-Control \"no-cache\" always; try_files /v/\$1/\$1\$2.html =404; }"
    echo "    location / { return 404; }"
}
upl_dirs() {   # Ordner: pub/ (Webseite schreibt, nginx liest), q/ (Quarantäne, nur Webseite), assets/ (root)
    install -d -m 0755 -o root -g root "$UPL_DIR"
    local d; for d in pub pub/f pub/t pub/v pub/b pub/g; do install -d -m 0755 -o "$APP_USER" -g "$APP_USER" "$UPL_DIR/$d"; done
    install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$UPL_DIR/q"
    install -d -m 0755 -o root -g root "$UPL_DIR/pub/assets"
    chown root:root "$UPL_DIR" "$UPL_DIR/pub/assets"; chmod 0755 "$UPL_DIR" "$UPL_DIR/pub/assets"
}
upl_assets() {   # statische Teile (Stil, Fehlerseiten) – root-eigen, Link zur Webseite eingesetzt
    local src f tmp; src=$(upl_src)
    for f in $UPL_FILES; do
        tmp=$(mktemp "$UPL_DIR/pub/assets/.tmp.XXXXXX")
        sed "s#@SITE@#https://${DOMAIN,,}#g" "$src/$f" > "$tmp" && install -m 0644 -o root -g root "$tmp" "$UPL_DIR/pub/assets/$f"
        rm -f "$tmp"
    done
}
upl_conf_write() {   # upload.conf: ab jetzt nimmt die Webseite Uploads an
    local tmp; tmp=$(mktemp "$UPL_DIR/.conf.XXXXXX")
    printf 'host=%s\nsite=https://%s\n' "$(upl_host)" "${DOMAIN,,}" > "$tmp"
    install -m 0644 -o root -g root "$tmp" "$UPL_DIR/upload.conf"; rm -f "$tmp"
}
upl_web_setup() {   # aus install/update: Ordner, statische Teile, nginx-Block, Zertifikatsname; upload.conf erst mit DNS + Zertifikat
    want web || return 0
    local src f host; src=$(upl_src); host=$(upl_host)
    [ "$FRONT" = nginx ] || { warn "GhostNode Upload ($host) gibt es nur mit nginx vorne – Uploads bleiben aus."; return 0; }
    [[ ${DOMAIN:-} =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || { warn "GhostNode Upload: DOMAIN fehlt – nicht eingerichtet."; return 1; }
    for f in $UPL_FILES; do [ -f "$src/$f" ] || { warn "GhostNode Upload: $src/$f fehlt – nicht eingerichtet."; return 1; }; done
    upl_dirs; upl_assets
    ( nginx_site ghostnode-upload "$host" "$UPL_DIR/pub" upload ) || { warn "GhostNode Upload: nginx-Block nicht übernommen (nginx -t) – die übrige Konfiguration läuft weiter."; return 0; }
    if ! dns_ok "$host"; then warn "$host zeigt (noch) nicht auf diesen Server – DNS-Eintrag (A/AAAA) „up“ anlegen, dann ghostnode update. Bis dahin nimmt GhostNode Upload nichts an."; return 0; fi
    local cert=/etc/letsencrypt/live/ghostnode/fullchain.pem stamp=${CONF_DIR:-/etc/ghostnode}/.upload-zertifikat
    if [ -s "$cert" ] && ! openssl x509 -in "$cert" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2 | grep -qxF "$host"; then
        if [ -n "${LE_EMAIL:-}" ] && [ -z "$(find "$stamp" -mmin -1440 2>/dev/null)" ]; then   # höchstens einmal am Tag neu anfragen (Let's-Encrypt-Grenzen)
            touch "$stamp"; ( setup_tls ) || warn "Zertifikat für $host nicht geholt – später: ghostnode certs"
        fi
        openssl x509 -in "$cert" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2 | grep -qxF "$host" \
            || { warn "Zertifikat enthält $host noch nicht – GhostNode Upload bleibt bis dahin aus (ghostnode certs)."; return 0; }
    fi
    upl_conf_write
    ok "GhostNode Upload: https://$host (nur statische Dateien, kein PHP, Ordner $UPL_DIR)"
}
upl_check() {   # für „ghostnode check“
    want web && [ "$FRONT" = nginx ] || return 0
    local host c; host=$(upl_host)
    if ! dns_ok "$host"; then warn "$host zeigt nicht auf diesen Server – DNS-Eintrag (A/AAAA) „up“ anlegen, dann ghostnode update (sonst bleibt GhostNode Upload aus)"; return 0; fi
    [ -f "$UPL_DIR/upload.conf" ] || { warn "GhostNode Upload noch nicht eingerichtet – ghostnode update"; return 0; }
    c=$(http_code "$host" "/assets/up.css"); [ "$c" = 200 ] && ok "GhostNode Upload https://$host (statisch)" || fail "GhostNode Upload: https://$host/assets/up.css → $c"
    c=$(http_code "$host" "/index.php"); [ "$c" = 404 ] && ok "GhostNode Upload: kein PHP ($c)" || fail "GhostNode Upload: /index.php → $c (erwartet 404)"
}
# <<< gn-upload
