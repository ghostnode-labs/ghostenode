# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-upload: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-upload (📤 GhostNode Upload: https://up.<domain> – nur statische Dateien, Tests: tools/tests/upload_root_test.sh)
# Die Webseite (upload.php, inc/modules/upload.php) prüft und kodiert jede Datei neu und legt sie unter $UPL_DIR/pub ab; nginx liefert dort
# NUR aus: kein PHP, kein Proxy, keine Ordnerliste, nur GET/HEAD, Content-Type aus der Endung, die die Webseite aus dem geprüften Inhalt
# vergibt (nie geraten: nosniff), Bilder inline + Cross-Origin-Resource-Policy cross-origin (Foren dürfen einbetten),
# strenge CSP (PDF und andere Arten gibt es nicht). Sperr-Marke pub/b/<ab>/<id> → 451, Weg-Marke pub/g/<ab>/<id> → 410. Kein Zugriffsprotokoll (Datenschutz).
# Eigene Herkunft ohne die Cookies der Webseite (Sitzungs-Cookie „__Host-“ gilt nur für die Hauptdomain).
# 🗄 Später Zusatzspeicher: GN_UPLOAD_DIR (Root-Script) und GN_UPLOAD_DIR für PHP auf denselben Ordner zeigen lassen – sonst ändert sich nichts.
UPL_DIR=${GN_UPLOAD_DIR:-/var/lib/ghostnode-upload}
UPL_FILES="up.css 404.html 410.html 451.html"
upl_host() { echo "up.${DOMAIN,,}"; }
upl_src() { echo "${GN_UPL_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/upload-web}"; }   # server/upload-web im Checkout
upl_nginx_body() {   # upl_nginx_body ORDNER – Inhalt des Server-Blocks (aus nginx_site … upload); $tls kommt aus nginx_site
    local d=$1 hsts="" id='([0-9A-Za-z]{2})([0-9A-Za-z]{10})'
    [ -n "${tls:-}" ] && hsts="add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always; "
    # add_header in einem location-Block ersetzt die des Servers → in jedem location-Block alle Köpfe (HSTS dort, auf Server-Ebene setzt es nginx_site)
    local base0="add_header X-Content-Type-Options \"nosniff\" always; add_header Referrer-Policy \"no-referrer\" always; add_header X-Robots-Tag \"noindex, nofollow\" always;"
    local base="$hsts$base0"
    local gate="limit_except GET HEAD { deny all; }"
    local file_csp="add_header Content-Security-Policy \"default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox\" always;"
    local page_csp="add_header Content-Security-Policy \"default-src 'none'; img-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'\" always; add_header X-Frame-Options \"DENY\" always;"
    local marks='if (-f $document_root/b/$1/$1$2) { return 451; } if (-f $document_root/g/$1/$1$2) { return 410; }'
    local cache="add_header Cache-Control \"public, max-age=300\" always;"   # kurz: Sperren (451) und Löschen (410) wirken schnell
    echo "    access_log off;"; echo "    error_log /var/log/nginx/ghostnode-upload.error.log crit;"
    echo "    root $d;"; echo "    autoindex off;"; echo "    server_tokens off;"; echo "    client_max_body_size 1k;"; echo "    disable_symlinks on;"
    echo "    types { image/png png; image/jpeg jpg; image/webp webp; image/gif gif; text/html html; text/css css; }"
    echo "    default_type application/octet-stream;"; echo "    charset utf-8;"
    echo "    error_page 404 /assets/404.html;"; echo "    error_page 410 /assets/410.html;"; echo "    error_page 451 /assets/451.html;"
    echo "    $base0 $page_csp add_header Cache-Control \"no-store\" always;"
    echo "    location = / { return 302 https://$DOMAIN/upload.php; }"
    echo "    location ~ \"^/assets/(404|410|451)\\.html\$\" { $gate $base $page_csp add_header Cache-Control \"no-store\" always; }"
    echo "    location /assets/ { $gate $base $page_csp $cache try_files \$uri =404; }"
    echo "    location ~ \"^/$id\\.(png|jpg|webp|gif)\$\" { $gate $marks $base $file_csp add_header Content-Disposition \"inline\" always; add_header Cross-Origin-Resource-Policy \"cross-origin\" always; $cache try_files /f/\$1/\$1\$2.\$3 =404; }"
    echo "    location ~ \"^/t/$id\\.(webp|png)\$\" { $gate $marks $base $file_csp add_header Content-Disposition \"inline\" always; add_header Cross-Origin-Resource-Policy \"cross-origin\" always; $cache try_files /t/\$1/\$1\$2.\$3 =404; }"
    echo "    location ~ \"^/v/$id\$\" { $gate $marks $base $page_csp add_header Cache-Control \"no-cache\" always; try_files /v/\$1/\$1\$2.html =404; }"
    echo "    location / { return 404; }"
}
# K1 (Prüfung 2026-12-09): root fasst unter $UPL_DIR nur Einträge an, die kein symbolischer Link sind und deren Elternordner root gehört.
# Aufbau: $UPL_DIR (root 0755) → pub (root 0755) → f t v b g (Web-Benutzer 0755, nur dort schreibt die Webseite), assets (root);
# q (Web-Benutzer 0700). Alte Einrichtungen (pub gehörte dem Web-Benutzer) werden umgestellt – vorher auf Links geprüft.
upl_safe_dir() {   # upl_safe_dir PFAD BESITZER MODUS – Ordner anlegen/richten, nie über einen Link; Eltern müssen root gehören
    local p=$1 own=$2 mode=$3
    [ "$(stat -c %u "$(dirname "$p")" 2>/dev/null)" = 0 ] || { warn "GhostNode Upload: $(dirname "$p") gehört nicht root – nichts geändert (bitte prüfen)."; return 1; }
    if [ -L "$p" ]; then warn "GhostNode Upload: $p ist ein symbolischer Link – nichts geändert (bitte prüfen und entfernen)."; return 1; fi
    if [ -e "$p" ] && [ ! -d "$p" ]; then warn "GhostNode Upload: $p ist kein Ordner – nichts geändert."; return 1; fi
    [ -d "$p" ] || mkdir -m "$mode" "$p" || return 1
    [ -L "$p" ] && { warn "GhostNode Upload: $p wurde zum Link – abgebrochen."; return 1; }
    chown -h "$own:" "$p" && chmod "$mode" "$p" || return 1
    [ "$(stat -c '%U %a' "$p")" = "$(id -un "$own" 2>/dev/null || echo "$own") ${mode#0}" ] || { warn "GhostNode Upload: $p hat nicht die erwarteten Rechte – abgebrochen."; return 1; }
}
upl_dirs() {   # Ordner in fester Reihenfolge (Eltern zuerst root) – Abbruch beim ersten Problem
    local d
    [ "$(stat -c %u "$(dirname "$UPL_DIR")" 2>/dev/null)" = 0 ] || install -d -m 0755 -o root -g root "$(dirname "$UPL_DIR")"
    upl_safe_dir "$UPL_DIR" root 0755 || return 1
    upl_safe_dir "$UPL_DIR/pub" root 0755 || return 1   # alte Einrichtung: pub gehörte dem Web-Benutzer → jetzt root (Eintrag liegt in einem root-Ordner)
    # assets: gehörte er nicht root (alte Einrichtung, Inhalt fremdbestimmbar), wird er neu angelegt (rm folgt keinen Links)
    if [ -d "$UPL_DIR/pub/assets" ] && [ ! -L "$UPL_DIR/pub/assets" ] && [ "$(stat -c %u "$UPL_DIR/pub/assets")" != 0 ]; then rm -rf --one-file-system -- "${UPL_DIR:?}/pub/assets"; fi
    upl_safe_dir "$UPL_DIR/pub/assets" root 0755 || return 1
    for d in f t v b g; do upl_safe_dir "$UPL_DIR/pub/$d" "$APP_USER" 0755 || return 1; done
    upl_safe_dir "$UPL_DIR/q" "$APP_USER" 0700 || return 1
}
upl_assets() {   # statische Teile (Stil, Fehlerseiten) – root-eigen, in einem root-eigenen Ordner; Link zur Webseite eingesetzt
    local src f tmp; src=$(upl_src)
    for f in $UPL_FILES; do
        tmp=$(mktemp "$UPL_DIR/pub/assets/.tmp.XXXXXX") || return 1
        sed "s#@SITE@#https://${DOMAIN,,}#g" "$src/$f" > "$tmp" && chmod 0644 "$tmp" && mv -fT -- "$tmp" "$UPL_DIR/pub/assets/$f"
        rm -f -- "$tmp"
    done
}
upl_conf_write() {   # upload.conf: ab jetzt nimmt die Webseite Uploads an (UPL_DIR gehört root)
    local tmp; tmp=$(mktemp "$UPL_DIR/.conf.XXXXXX") || return 1
    printf 'host=%s\nsite=https://%s\n' "$(upl_host)" "${DOMAIN,,}" > "$tmp" && chmod 0644 "$tmp" && mv -fT -- "$tmp" "$UPL_DIR/upload.conf"
    rm -f -- "$tmp"
}
upl_web_setup() {   # aus install/update: Ordner, statische Teile, nginx-Block, Zertifikatsname; upload.conf erst mit DNS + Zertifikat
    want web || return 0
    local src f host; src=$(upl_src); host=$(upl_host)
    [ "$FRONT" = nginx ] || { warn "GhostNode Upload ($host) gibt es nur mit nginx vorne – Uploads bleiben aus."; return 0; }
    [[ ${DOMAIN:-} =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || { warn "GhostNode Upload: DOMAIN fehlt – nicht eingerichtet."; return 1; }
    for f in $UPL_FILES; do [ -f "$src/$f" ] || { warn "GhostNode Upload: $src/$f fehlt – nicht eingerichtet."; return 1; }; done
    upl_dirs || { warn "GhostNode Upload: Ordner nicht sicher einrichtbar – nicht eingerichtet."; return 1; }
    upl_assets || { warn "GhostNode Upload: statische Teile nicht geschrieben."; return 1; }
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
