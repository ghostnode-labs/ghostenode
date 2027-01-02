# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-check: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-check (Prüfung „ghostnode check“: lcurl, http_code, check_all, summary)
# ---------------------------------------------------------------- Prüfung
# lokale Anfrage an einen Namen – über HTTPS, sobald es ein Zertifikat gibt (sonst würde nur die Umleitung geprüft)
lcurl() { local host=$1 path=$2; shift 2
    if [ -d /etc/letsencrypt/live/ghostnode ]; then curl --noproxy "*" -s -k --max-time 10 --resolve "$host:443:127.0.0.1" "$@" "https://$host$path"
    else curl --noproxy "*" -s --max-time 10 -H "Host: $host" "$@" "http://127.0.0.1$path"; fi; }
http_code() { local c; c=$(lcurl "$1" "$2" -o /dev/null -w '%{http_code}' 2>/dev/null) || true; echo "${c:-000}"; }
# Vorfall 21.12.2026: /tmp ist hier ein tmpfs (RAM) – abgebrochene Läufe füllten es, dann scheiterten Datenbank-Dumps; der Docker-Bau-Zwischenspeicher wuchs auf 39 GB
platz_check() {   # /tmp > 80 % voll → Warnung; Docker-Bau-Zwischenspeicher > 20 GB → Warnung (jeweils mit Aufräum-Befehl); nur lesen
    local p t bytes lim=20000000000   # GN_CHECK_TMP / GN_CHECK_CACHE_MAX nur für Tests
    t=${GN_CHECK_TMP:-/tmp}; lim=${GN_CHECK_CACHE_MAX:-$lim}
    p=$(df -P "$t" 2>/dev/null | awk 'NR==2{gsub("%","",$5); print $5}' || true)
    if [[ "$p" =~ ^[0-9]{1,3}$ ]]; then
        if [ "$p" -gt 80 ]; then warn "$t ist zu $p % voll (tmpfs im RAM) – Reste abgebrochener Läufe? Größtes ansehen: du -xsh $t/* 2>/dev/null | sort -h | tail  (Reste alter Backup-Läufe räumt ghostnode backup selbst auf; sonst nie pauschal tmp.* löschen)"
        else ok "$t zu $p % belegt"; fi
    fi
    command -v docker >/dev/null 2>&1 || return 0
    local n u m ip fp
    read -r n u < <(timeout 30 docker system df --format '{{.Type}}|{{.Size}}' 2>/dev/null </dev/null | awk -F'|' '$1 == "Build Cache" {
        n = $2; u = $2; gsub(/[^0-9.]/, "", n); gsub(/[0-9. ]/, "", u); print n, u; exit }' || true) || true
    m=1; case "${u:-}" in kB|KB) m=1000 ;; MB) m=1000000 ;; GB) m=1000000000 ;; TB) m=1000000000000 ;; esac
    bytes=
    if [[ "${n:-}" =~ ^[0-9]{1,9}(\.[0-9]+)?$ ]]; then   # in bash (64 Bit) gerechnet, nicht mit awk-printf (mawk: 32 Bit)
        ip=${n%%.*}; fp=${n#*.}; [ "$fp" != "$n" ] || fp=0
        bytes=$(( (10#$ip * 10 + 10#${fp:0:1}) * m / 10 ))
    fi
    if [[ "$bytes" =~ ^[0-9]+$ ]]; then
        if [ "$bytes" -gt "$lim" ]; then warn "Docker-Bau-Zwischenspeicher belegt $(( bytes / 1000000000 )) GB (> $(( lim / 1000000000 )) GB) – aufräumen: docker builder prune -f --filter until=168h  (alles: docker builder prune -af; dazu: docker image prune -f)"
        else ok "Docker-Bau-Zwischenspeicher: $(( bytes / 1000000000 )) GB"; fi
    fi
}
# O-13: Backup ohne Schlüssel läuft weiter (lieber unverschlüsselt als gar keins) – aber laut, mit den Befehlen zum Einrichten. Archive werden nie angefasst.
bk_crypt_why() {   # leer = Backups werden verschlüsselt, sonst der Grund
    local r=$BACKUP_RECIPIENTS
    command -v age >/dev/null 2>&1 || { echo "das Programm „age“ fehlt"; return 0; }
    [ -s "$r" ] || { echo "kein Schlüssel in $r"; return 0; }
    grep -qE '^(age1[0-9a-z]{58}|ssh-(ed25519|rsa) )' "$r" || { echo "$r enthält keinen gültigen öffentlichen Schlüssel"; return 0; }
    ( conf_source_ok "$r" ) >/dev/null 2>&1 || echo "$r (oder sein Ordner) ist für andere änderbar und wird nicht verwendet"
}
bk_crypt_check() {
    local why d=${BACKUP_ARCH_DIR:-/var/backups/ghostnode} f n=0 bad=0 o m
    why=$(bk_crypt_why)
    if [ -z "$why" ]; then ok "Backups verschlüsselt (age, Empfänger: $BACKUP_RECIPIENTS)"
    else
        warn "BACKUPS UNVERSCHLÜSSELT ($why): jedes neue Archiv enthält Datenbank, Uploads und Geheimnisse (/etc/ghostnode) im Klartext. Schlüssel einrichten: 1) am eigenen PC: age-keygen -o ghostnode-backup.key (Datei offline aufbewahren, nie auf den Server) und age-keygen -y ghostnode-backup.key (zeigt age1…) · 2) hier als root: apt-get install -y age && echo 'age1…' >> $BACKUP_RECIPIENTS && chmod 600 $BACKUP_RECIPIENTS · 3) ghostnode backup && ghostnode check"
    fi
    for f in "$d"/*.tar; do
        [ -f "$f" ] && [ ! -L "$f" ] || continue
        n=$((n + 1))
        o=$(stat -c %u -- "$f" 2>/dev/null) || o="?"; m=$(stat -c %a -- "$f" 2>/dev/null) || m="?"
        { [ "$o" = "${BK_ROOT_UID:-0}" ] && { [ "$m" = 600 ] || [ "$m" = 400 ]; }; } || bad=$((bad + 1))
    done
    [ "$n" = 0 ] && return 0
    if [ "$bad" != 0 ]; then fail "$bad von $n unverschlüsselten Backup-Archiven in $d sind nicht nur für root lesbar – beheben: chown root:root $d/*.tar && chmod 600 $d/*.tar"
    else ok "$n ältere unverschlüsselte Archive in $d sind nur für root lesbar (0600)"; fi
    warn "In $d liegen $n unverschlüsselte Backup-Archive (mit Geheimnissen) – sie werden nicht automatisch verändert; das tägliche Backup löscht ghostnode-*.tar erst nach der Aufbewahrungsfrist. Wenn verschlüsselte Backups da sind, von Hand löschbar: rm $d/ghostnode-*.tar"
}
# O-14: ohne PHP-Erweiterung openssl verweigert inc/core/crypto.php jedes Speichern von Geheimnissen (nie Klartext/Base64)
php_openssl_check() {
    command -v php >/dev/null 2>&1 || return 0
    local pv fpm mods fehlt=''
    pv=$(php_ver 2>/dev/null || true)
    php -r 'exit(extension_loaded("openssl") && function_exists("openssl_encrypt") ? 0 : 1);' </dev/null >/dev/null 2>&1 || fehlt=CLI
    fpm=php-fpm$pv
    if [ -n "$pv" ] && command -v "$fpm" >/dev/null 2>&1; then
        mods=$("$fpm" -m </dev/null 2>/dev/null) || mods=''
        [ -z "$mods" ] || grep -qix openssl <<<"$mods" || fehlt="${fehlt:+$fehlt und }PHP-FPM"
    fi
    if [ -z "$fehlt" ]; then ok "PHP-Erweiterung openssl vorhanden (Geheimnisse werden verschlüsselt)"
    else fail "PHP-Erweiterung openssl fehlt ($fehlt) – Geheimnisse (VRChat-Sitzungen, 2FA, API-Schlüssel) lassen sich nicht speichern (die Webseite meldet dann einen Fehler). Beheben: apt-get install -y php${pv}-cli php${pv}-fpm && phpenmod openssl && systemctl restart php${pv}-fpm"; fi
}
check_all() {
    step "Prüfung"
    FAILS=0
    # 9.4: Sicherheits-Stand
    local sp; sp=$(signing_problems); [ -z "$sp" ] || while IFS= read -r l; do fail "Signaturprüfung: $l"; done <<<"$sp"
    signing_configured && [ -z "$sp" ] && ok "Updates nur mit gültiger Signatur ($UPDATE_SIGNERS)" || [ -n "$sp" ] || warn "Signaturprüfung für Updates nicht eingerichtet – Auto-Update ist aus (server/SECURITY.md)"
    if declare -F upk_keys >/dev/null; then   # ⬆️ zweiter Weg: Update-Freigabe per Passkey der Besitzerin (Block gn-freigabe / gn-update-agent)
        local upw upn; upn=$(upk_keys | wc -l)
        if ! upw=$(upk_dir_ok); then fail "Update-Passkeys: $upw – Update-Freigaben per Passkey nimmt der Agent so nicht an"
        elif [ "$upn" -gt 0 ]; then ok "Update-Freigabe per Passkey: $upn Update-Passkey(s) für https://$(upk_host) (zusätzlich zu signierten Tags vom PC)"
        else ok "Update-Freigabe per Passkey aus (optional: ghostnode freigabe passkey neu) – Updates nur signiert"; fi
        if want web && [ "$FRONT" = nginx ]; then
            if ! dns_ok "$(upk_host)"; then warn "$(upk_host) zeigt nicht auf diesen Server – DNS-Eintrag (A/AAAA) anlegen, dann ghostnode update (sonst keine Update-Freigabe per Passkey)"
            elif [ ! -f "$UPK_WEB/index.html" ]; then warn "Freigabe-Seite fehlt ($UPK_WEB) – ghostnode update"
            else ok "Freigabe-Seite https://$(upk_host) (statisch)"; fi
        fi
        [ -e "$UPK_LOCK" ] && warn "Update-Sperre ist an (Not-Aus gesehen) – Update-Freigaben per Passkey gesperrt; aufheben: ghostnode freigabe sperre aus"
    fi
    if declare -F upl_check >/dev/null; then upl_check; fi   # 📤 GhostDrop: DNS „up“, Einrichtung, statisch + kein PHP (Block „gn-upload“)
    bk_crypt_check
    want web && php_openssl_check
    if declare -F weblog_check >/dev/null; then weblog_check; fi
    [ -f "$CONF_DIR/agent-otp.key" ] && ok "Server-Code für Admin-Aufträge eingeschaltet (aus: ghostnode agent-2fa aus)" || ok "Server-Code aus (optional)"
    if [ -d /etc/letsencrypt/live/ghostnode ]; then   # HTTPS: leitet ein Name auf sich selbst um? (Schleife)
        local h u r
        for h in $(want web && echo "$DOMAIN") "$HR_HOST" "$BOT_HOST"; do
            [ -n "$h" ] || continue
            r=$(curl --noproxy '*' -sk -m 8 -o /dev/null -w '%{http_code} %{redirect_url}' --resolve "$h:443:127.0.0.1" "https://$h/" 2>/dev/null) || true
            u=${r#* }; r=${r:-000}
            if [[ "$r" =~ ^30 ]] && [ "${u%/}" = "https://$h" ]; then fail "https://$h leitet auf sich selbst um (Schleife) – Reparatur: $0 install --yes && $0 certs"
            elif [[ "$r" =~ ^000 ]]; then fail "https://$h antwortet nicht (kein HTTPS-Block für diesen Namen?) – Reparatur: $0 install --yes && $0 certs"
            else ok "https://$h → ${r%% *}"; fi
        done
    fi
    if want web && [ "$RUN_MODE" = systemd ] && [ -f /opt/ghostnode/live/live.js ]; then
        local lc; lc=$(curl -s -m 8 "http://127.0.0.1:$LIVE_PORT/live/health" 2>/dev/null) || true
        [[ "$lc" == *'"ghostnode-live"'* ]] && ok "Live-Dienst antwortet (Fernsteuerung in Echtzeit)" || fail "Live-Dienst antwortet nicht (journalctl -u ghostnode-live)"
        if [ -s /etc/letsencrypt/live/ghostnode/fullchain.pem ]; then lc=$(curl --noproxy '*' -sk -m 8 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/live/health" 2>/dev/null) || true
        else lc=$(curl --noproxy '*' -s -m 8 -H "Host: $DOMAIN" "http://127.0.0.1/live/health" 2>/dev/null) || true; fi
        [[ "$lc" == *'"ghostnode-live"'* ]] && ok "nginx leitet /live/ weiter" || fail "nginx leitet /live/ nicht weiter"
    fi
    local PV; PV=$(php_ver 2>/dev/null || echo "?")
    if want web; then
        is_active apache2 && ok "Apache läuft" || fail "Apache läuft nicht"
        is_active "php$PV-fpm" && ok "PHP-FPM $PV läuft" || fail "PHP-FPM läuft nicht"
        local c
        for p in "/" "/index.php" "/status.php" "/status.php?api=1" "/api.php/v2/status" "/Roadmap.php" "/changelog.php" "/market.php" "/dev.php" "/uebersetzen.php" "/oauth.php?r=meta" "/fed.php" "/fdroid.php" "/admin.php"; do
            c=$(http_code "$DOMAIN" "$p"); [[ "$c" =~ ^(200|301|302)$ ]] && ok "Seite $p → $c" || fail "Seite $p → $c"
        done
        for p in "/data/config.php" "/inc/core/common.php" "/.git/config" "/tools/db.php" "/server/ghostnode-root.sh"; do
            c=$(http_code "$DOMAIN" "$p"); [[ "$c" =~ ^(403|404)$ ]] && ok "gesperrt: $p ($c)" || fail "NICHT gesperrt: $p → $c"
        done
        c=$(lcurl "$DOMAIN" "/api.php?r=me" -H "Authorization: Bearer gnk_$(printf "%040d" 0)" 2>/dev/null || true)
        [[ "$c" == *"Ungültiger API-Schlüssel"* ]] && ok "Authorization-Kopfzeile kommt bei PHP an (API-Schlüssel)" || fail "Authorization-Kopfzeile kommt nicht an: $c"
        runuser -u "$APP_USER" -- php -r 'chdir($argv[1]); $_SERVER["REMOTE_ADDR"]="127.0.0.1"; require "inc/core/pages.php"; echo site_db()->getAttribute(PDO::ATTR_DRIVER_NAME);' "$WEB_DIR" 2>/dev/null | grep -E 'sqlite|mysql' >/dev/null \
            && ok "Datenbank erreichbar ($DB_ENGINE)" || fail "Datenbank nicht erreichbar"
        [ -w "$WEB_DIR/data" ] && [ "$(stat -c %U "$WEB_DIR/data")" = "$APP_USER" ] && ok "data/ gehört $APP_USER" || fail "data/ falsche Rechte"
        [ "$(stat -c %U "$WEB_DIR/index.php" 2>/dev/null)" = root ] && ok "Code der Webseite gehört root (PHP kann ihn nicht ändern)" || warn "Code der Webseite gehört nicht root – ghostnode update setzt die Rechte"
    fi
    if [ "$FRONT" = nginx ]; then
        nginx -t >/dev/null 2>&1 && ok "nginx-Konfiguration gültig (vorne auf 80/443)" || fail "nginx-Konfiguration fehlerhaft"
        is_active nginx && ok "nginx läuft" || fail "nginx läuft nicht"
        [ "$(port_owner 80)" = nginx ] && ok "Port 80 gehört nginx" || fail "Port 80 gehört nicht nginx"
        if want web; then
            [ "$(port_owner "$BACKEND_PORT")" = apache2 ] && ok "Apache nur intern auf 127.0.0.1:$BACKEND_PORT" || fail "Apache lauscht nicht auf 127.0.0.1:$BACKEND_PORT"
            # 🛡 Nachweis „über nginx“ (gn-web, front_secret_ensure): ohne ihn zählt kein GhostVPN-Gerät – Inhalt wird nie gezeigt
            if [ "$(stat -c %a "${GN_FRONT_KEY:-$CONF_DIR/front.key}" 2>/dev/null)" = 640 ] && grep -qsF 'front-nginx.conf;' "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/ghostnode.conf"; then ok "Nachweis „über nginx“ eingerichtet (Apache direkt angesprochen zählt nie als GhostVPN)"
            else warn "Nachweis „über nginx“ fehlt – ghostnode update ausführen (bis dahin zählt kein GhostVPN-Gerät; Anmeldung mit 2FA geht weiter)"; fi
            c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 -H "Host: $DOMAIN" "http://127.0.0.1/status.php?api=1" 2>/dev/null) || true; c=${c:-000}
            [[ "$c" =~ ^(200|301|308)$ ]] && ok "Webseite über nginx erreichbar ($c$([[ "$c" =~ ^30 ]] && echo ' → HTTPS'))" || fail "Webseite über nginx → $c"
        fi
    fi
    if [ "$PTERO" = 1 ]; then
        if command -v wings >/dev/null || [ -x /usr/local/bin/wings ]; then is_active wings && ok "Pterodactyl Wings läuft weiter" || fail "Pterodactyl Wings läuft nicht"; fi
        [ -d /var/www/pterodactyl ] && { [ -f "/etc/php/$PV/fpm/pool.d/www.conf" ] && ok "PHP-Pool des Panels (www) unverändert aktiv" || fail "PHP-Pool „www“ fehlt – Panel braucht ihn"; }
    fi
    if want hr; then
        if [ "$RUN_MODE" = systemd ]; then is_active ghostnode-hr && ok "HypeRate-Weiterleitung läuft" || fail "HypeRate-Weiterleitung läuft nicht"; fi
        c=$(lcurl "$HR_HOST" /health 2>/dev/null || true)
        [[ "$c" == *'"ok"'* ]] && ok "https://$HR_HOST/health antwortet: $c" || fail "Weiterleitung /health: ${c:-keine Antwort}$([ "$RUN_MODE" = egg ] && echo " – läuft der Server im Panel auf $HR_UPSTREAM?")"
        if [ "$RUN_MODE" = systemd ]; then [ "$(ss -ltnH "sport = :$HR_PORT" | awk '{print $4}' | grep -c '^127\.0\.0\.1:' || true)" -ge 1 ] && ok "Weiterleitung nur intern (127.0.0.1:$HR_PORT)" || fail "Weiterleitung lauscht öffentlich auf $HR_PORT"; fi
    fi
    if want bot; then
        if [ "$RUN_MODE" = systemd ]; then is_active ghostnode-bot && ok "Discord-Bot läuft" || fail "Discord-Bot läuft nicht"; fi
        c=$(http_code "$BOT_HOST" "/health"); [[ "$c" =~ ^(200|503)$ ]] && ok "Bot /health → $c$([ "$c" = 503 ] && echo ' (ohne Token: Hinweisseite)')" || fail "Bot /health → $c$([ "$RUN_MODE" = egg ] && echo " – läuft der Server im Panel auf $BOT_UPSTREAM?")"
        if [ "$RUN_MODE" = systemd ]; then [ "$(ss -ltnH "sport = :$BOT_PORT" | awk '{print $4}' | grep -c '^127\.0\.0\.1:' || true)" -ge 1 ] && ok "Bot nur intern (127.0.0.1:$BOT_PORT)" || fail "Bot lauscht öffentlich auf $BOT_PORT"; fi
    fi
    if want turn; then
        is_active coturn && ok "coturn läuft" || fail "coturn läuft nicht"
        if want web; then [ -s "$WEB_DIR/data/keys/turn.json" ] && ok "Webseite kennt den TURN-Server" || fail "data/keys/turn.json fehlt"
        else [ -s "$CONF_DIR/turn-fuer-plesk.json" ] && ok "TURN-Zugang für Plesk liegt bereit ($CONF_DIR/turn-fuer-plesk.json)" || fail "turn-fuer-plesk.json fehlt"; fi
        [ -z "$(ss -ltnuH 2>/dev/null | awk '{print $5}' | grep -E ':(3479|5350)$' || true)" ] && ok "TURN ohne Zusatz-Ports (nur 3478/5349)" || fail "coturn öffnet Zusatz-Ports 3479/5350"
    fi
    if want voice && [ "$PTERO" = 0 ]; then
        is_active mumble-server && ok "Mumble läuft" || fail "Mumble läuft nicht"
        [ -n "$(port_owner 64738)" ] && ok "Mumble lauscht auf 64738" || fail "Mumble lauscht nicht auf 64738"
        voice_check
        vw_check   # 🎙 Sprachraum im Browser (Block „gn-voiceweb“) – nur wenn eingerichtet
    fi
    if want ftp; then
        is_active vsftpd && ok "FTPS (vsftpd) läuft" || fail "vsftpd läuft nicht"
    fi
    if want cron; then
        [ -f /etc/cron.d/ghostnode ] && ok "Cron eingerichtet" || fail "Cron fehlt"
    fi
    if want cron && want web; then
        local out; out=$(cd /tmp && runuser -u "$APP_USER" -- /usr/local/sbin/ghostnode-cron 2>&1 || true)
        if grep -q '✖' <<<"$out"; then warn "Aufgabe(n) mit Fehler: $(grep '✖' <<<"$out" | awk '{print $2": "substr($0, index($0,$4))}' | paste -sd ';' -)"
        else ok "Aufgabenplaner läuft durch ($(head -1 <<<"$out"))"; fi
    fi
    if pel_installed; then pel_check; fi
    if mstdn_installed; then mstdn_check; fi
    if declare -F docs_installed >/dev/null && docs_installed; then docs_check; fi   # 📝 GhostPad: unterbrochener Umzug, Zertifikat der früheren Adresse
    if declare -F nc_installed >/dev/null && nc_installed; then nc_check; fi   # ☁️ Nextcloud (Block „gn-nextcloud“)
    if mcow_installed; then mcow_check; fi   # 9.6: Mailcow (Container, API, Zertifikat, Ports)
    platz_check   # /tmp (tmpfs) und Docker-Bau-Zwischenspeicher – nur Warnungen
    cloud_check
    sp_check   # 🗄 Zusatzspeicher (nur wenn eingerichtet)
    if declare -F dsk_check >/dev/null; then dsk_check; fi   # 🖥 GhostDesktop (Block „gn-desktop“): an/aus, lauscht nur auf der WireGuard-Adresse
    ver_check   # neuere stabile Versionen / Sicherheitsupdates der fest eingetragenen Werkzeuge (Zwischenspeicher ≤ 6 h, offline kein Fehler)
    want web && fd_check   # 9.6: F-Droid-Paketquelle (nur wenn eingerichtet)
    want web && mv_check   # 🎬 GhostMovie: Zeitplan und Zugang (nur lesen)
    want web && gh_check   # 🎮 Game Hub: Zeitplan und letzter News-Abruf (nur lesen)
    declare -F adl_check >/dev/null && want web && adl_check   # ⬇ geschützte Downloads (nur wenn eingerichtet)
    want web && ms_check   # ✉️ Mail-Startseiten (Block „gn-mailseite“) – nur wenn eingeschaltet
    want web && declare -F lo_check >/dev/null && lo_check   # persönliche Seite unter eigener Domain (Block „gn-loona“)
    want web && lnk_check   # 🔗 GhostLinks (Block „gn-links“) – nur wenn eingerichtet
    want web && gch_check   # 💬 Browser-Chat (Block „gn-gchat“) – nur wenn eingerichtet
    declare -F push_check >/dev/null && push_check   # 🔔 GhostPush (Block „gn-push“) – nur wenn eingerichtet
    declare -F sky_check >/dev/null && sky_check   # 🌤 GhostSky (Block „gn-sky“) – nur wenn eingerichtet
    declare -F lb_check_kurz >/dev/null && lb_check_kurz   # 🏷 GhostLabels (Block „gn-labels“) – nur wenn eingerichtet
    declare -F search_check >/dev/null && search_check   # 🔍 GhostSearch (Block „gn-search“) – nur wenn eingerichtet
    declare -F ghc_check >/dev/null && ghc_check   # 🗃️ GhostCode (Block „gn-code“) – nur wenn eingerichtet
    declare -F skys_check >/dev/null && want web && skys_check   # Bluesky-Sicherung (Block „gn-skysicherung“) – nur mit eingetragenem Konto
    declare -F glive_check >/dev/null && glive_check   # 🔴 GhostLive (Block „gn-ghostlive“) – nur wenn eingerichtet
    declare -F gtts_check >/dev/null && gtts_check   # 🔊 GhostTTS (Block „gn-tts“) – nur wenn eingerichtet
    declare -F mtg_check >/dev/null && mtg_check   # optionaler Lese-Dienst (Block „gn-tgmedien“) – nur wenn eingerichtet
    declare -F gtr_check >/dev/null && gtr_check   # 🌍 GhostTranslate (Block „gn-translate“) – nur wenn eingerichtet
    if [ -d /etc/letsencrypt/live/ghostnode ]; then
        local exp; exp=$(openssl x509 -enddate -noout -in /etc/letsencrypt/live/ghostnode/fullchain.pem | cut -d= -f2)
        ok "Zertifikat gültig bis $exp"
    else warn "Noch kein Zertifikat (HTTPS) – $0 certs"; fi
    echo
    if [ "$FAILS" = 0 ]; then echo "${c_ok}${c_b}✔ Alles in Ordnung.${c_0}"; else echo "${c_err}${c_b}✖ $FAILS Prüfung(en) fehlgeschlagen.${c_0}"; fi
    return "$FAILS"
}

summary() {
    echo
    echo "${c_b}════════ GhostNode ist eingerichtet ════════${c_0}"
    if want web; then echo "  Webseite:        https://$DOMAIN  → zuerst https://$DOMAIN/admin.php öffnen und das Besitzer-Konto anlegen"
    else echo "  Webseite:        bleibt auf Plesk (https://$DOMAIN)"; fi
    want hr  && echo "  HypeRate:        https://$HR_HOST/health"
    want bot && echo "  Bot-Dashboard:   https://$BOT_HOST  (Discord-Portal: Redirect https://$BOT_HOST/callback)"
    want turn && echo "  Anrufe (TURN):   $TURN_HOST:3478 / 5349$(want web || echo "  → Plesk: $CONF_DIR/turn-fuer-plesk.json als data/keys/turn.json hochladen")"
    want voice && echo "  Mumble:          $VOICE_HOST:64738$([ "$PTERO" = 1 ] && echo '  → im Panel mit dem Egg „Mumble Server“ anlegen')"
    want ftp && echo "  Poster-FTPS:     $DOMAIN:21 (Zugang in $CRED)"
    [ "$FRONT" = nginx ] && echo "  Webserver:       nginx vorne (80/443)$([ "$PTERO" = 1 ] && echo ', Pterodactyl unverändert')$(want web && echo "; Apache intern auf 127.0.0.1:$BACKEND_PORT")"
    [ "$RUN_MODE" = egg ] && echo "  Pterodactyl:     Eggs importieren (Admin → Nests → Import Egg): node_discord/pterodactyl/egg-ghostnode-discord-bot.json, vrc_nexus/apps/hyperate-relay/egg-ghostnode-hyperate-relay.json"
    echo "  Zugänge:         $CRED"
    echo "  Aktualisieren:   bash $0 update     ·  Prüfen: bash $0 check  ·  Backup: bash $0 backup"
    echo "  DNS (A-Einträge auf $(public_ip)): $(want web && echo "$DOMAIN, www.$DOMAIN, ")$HR_HOST, $BOT_HOST, $TURN_HOST, $VOICE_HOST"
    if [ ${#WARNINGS[@]} -gt 0 ]; then echo; echo "${c_warn}Hinweise:${c_0}"; for w in "${WARNINGS[@]}"; do echo "  ⚠ $w"; done; fi
}
# <<< gn-check
