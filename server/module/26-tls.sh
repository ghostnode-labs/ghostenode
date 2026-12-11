# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-tls: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-tls (Zertifikate: Let's Encrypt, Verlängerungs-Hook – Tests: tools/tests/basis_root_test.sh)
tls_deploy_hook() {   # Verlängerungs-Hook (install/certs/update): Kopien für coturn, vsftpd, Mumble; Dienste neu laden
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    # Kopie für coturn und vsftpd (eigene Benutzer) – wird bei jeder Verlängerung erneuert
    cat > /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh <<'EOF'
#!/bin/sh
# Zertifikat für coturn und vsftpd bereitstellen (erzeugt von ghostnode-root.sh)
L=/etc/letsencrypt/live/ghostnode
install -d -m 0750 /etc/ghostnode/tls /etc/coturn/certs
install -m 0640 "$L/fullchain.pem" "$L/privkey.pem" /etc/ghostnode/tls/
install -m 0640 "$L/fullchain.pem" "$L/privkey.pem" /etc/coturn/certs/
chgrp -R turnserver /etc/coturn/certs 2>/dev/null || true
if getent group mumble-server >/dev/null 2>&1; then
    install -d -m 0750 -g mumble-server /etc/mumble/tls
    install -m 0640 -g mumble-server "$L/fullchain.pem" "$L/privkey.pem" /etc/mumble/tls/
fi
for s in coturn vsftpd mumble-server; do (systemctl try-restart "$s" || service "$s" restart) >/dev/null 2>&1 || true; done
(systemctl try-reload-or-restart postfix || true) >/dev/null 2>&1
(systemctl try-reload-or-restart dovecot || true) >/dev/null 2>&1
for s in apache2 nginx; do (systemctl try-reload-or-restart "$s" || service "$s" reload) >/dev/null 2>&1 || true; done
EOF
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh
}
setup_tls() {
    step "Zertifikate (Let's Encrypt)"
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: keine Zertifikate. Später: $0 certs"; return; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt angegeben – später: $0 certs"; return; }
    if [ "$FRONT" = nginx ]; then apt-get install -y -qq certbot >/dev/null; else apt-get install -y -qq certbot python3-certbot-apache >/dev/null; fi
    if [ "$FRONT" = nginx ] && want web && [ ! -f /etc/nginx/sites-available/ghostnode.conf ]; then
        warn "Die Webseite ist in nginx noch nicht eingerichtet – Zertifikate erst danach (sonst landen alle Namen in einem falschen Block). Zuerst: $0 install"; return 0
    fi
    local names=() n
    local all=("$HR_HOST" "$BOT_HOST" "$TURN_HOST" "$VOICE_HOST"); if want web; then all=("$DOMAIN" "www.$DOMAIN" "${all[@]}"); fi
    if want web && [ "$FRONT" = nginx ]; then all+=("freigabe.$DOMAIN"); fi   # ⬆️ eigene Herkunft der Update-Freigabe (statische Seite, Block gn-freigabe)
    if want web && [ "$FRONT" = nginx ]; then all+=("up.$DOMAIN"); fi   # 📤 GhostNode Upload: eigene Herkunft der Dateien (statisch, Block gn-upload)
    local mh=""; if want web && declare -F pf_mail_on >/dev/null && pf_mail_on; then mh=mail.$(pf_mail_domain); all+=("$mh"); fi   # 9.7: TLS für den Mailserver
    local mhr=$mh   # Name für die Umleitung im Block „ghostnode-turn“ – leer, wenn unter mail.<domain> der Webmailer läuft (eigener nginx-Block)
    if [ -n "$mh" ] && declare -F mp_on >/dev/null && mp_on; then   # 9.6: Mail-Programme – Namen für die automatische Einrichtung (nur wenn das DNS passt)
        all+=("autoconfig.$(pf_mail_domain)" "autodiscover.$(pf_mail_domain)"); if rcw_on; then mhr=""; fi
    fi
    for n in "${all[@]}"; do
        if dns_ok "$n"; then names+=(-d "$n"); else warn "$n zeigt (noch) nicht auf diesen Server – ausgelassen."; fi
    done
    [ ${#names[@]} -gt 0 ] || { warn "Kein Name zeigt auf diesen Server – DNS prüfen, dann $0 certs"; return; }
    # turn.<domain> braucht einen (leeren) Webserver-Eintrag für die Prüfung
    if [[ " ${names[*]} " == *" $TURN_HOST "* ]] || [[ " ${names[*]} " == *" $VOICE_HOST "* ]] || { [ -n "$mhr" ] && [[ " ${names[*]} " == *" $mhr "* ]]; }; then
        if [ "$FRONT" = nginx ]; then nginx_site ghostnode-turn "$TURN_HOST $VOICE_HOST${mhr:+ $mhr}" 0 redirect
        else
            printf '<VirtualHost *:80>\n    ServerName %s\n    Redirect 302 / https://%s/\n</VirtualHost>\n' "$TURN_HOST" "$DOMAIN" > /etc/apache2/sites-available/ghostnode-turn.conf
            a2ensite -q ghostnode-turn >/dev/null; svc reload apache2
        fi
    fi
    if [ "$FRONT" = nginx ]; then
        # nur das Zertifikat holen (Webroot) – die HTTPS-Blöcke schreibt das Script selbst, für jeden Namen
        install -d -m 0755 /var/www/letsencrypt
        local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --expand --keep-until-expiring --cert-name ghostnode "${names[@]}" 2>&1) \
            || { echo "$out" | tail -8 | sed 's/^/    /'; die "Zertifikat konnte nicht geholt werden – DNS aller Namen auf diesen Server? Port 80 offen?"; }
        nginx_refresh
    else
        certbot --apache --non-interactive --agree-tos -m "$LE_EMAIL" --redirect --expand --cert-name ghostnode "${names[@]}" >/dev/null
    fi
    tls_deploy_hook
    /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh
    if declare -F mp_on >/dev/null && mp_on; then ( mp_load; mp_auto_site 1; if rcw_on; then rcw_nginx; fi ) || true; fi   # 9.6: eigene nginx-Blöcke der Mail-Programme mit dem neuen Zertifikat
    ok "Zertifikat „ghostnode“ für: ${names[*]//-d /}; Verlängerung automatisch (certbot.timer)"
    # TURN/FTPS jetzt mit TLS neu schreiben
    if want turn; then setup_turn; fi
    if want ftp; then setup_ftp; fi
    if want voice && [ "$PTERO" = 0 ]; then setup_voice; fi
    return 0
}
# <<< gn-tls
