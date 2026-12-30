# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-firewall: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-firewall (Firewall einrichten: ufw/fail2ban + Docker-Ports (DOCKER-USER) – die Firewall-Verwaltung im Admin steht in gn-fw)
setup_firewall() {
    step "Firewall & Schutz"
    apt-get install -y -qq ufw fail2ban unattended-upgrades >/dev/null
    install_quiet python3-systemd || true   # fail2ban liest SSH-Anmeldungen aus dem Journal (Debian 12 / Ubuntu 24 haben kein auth.log mehr)
    local ssh_port=""; command -v sshd >/dev/null && ssh_port=$(sshd -T 2>/dev/null | awk '/^port /{print $2; exit}' || true); ssh_port=${ssh_port:-22}
    local u=1 was=0
    ufw status 2>/dev/null | grep '^Status: active' >/dev/null && was=1
    # Nie zurücksetzen – vorhandene Regeln (Pterodactyl, Spielserver, eigene) bleiben, es kommen nur Regeln dazu
    {
        ufw allow "$ssh_port/tcp" comment 'SSH' && ufw allow 80/tcp comment 'HTTP' && ufw allow 443/tcp comment 'HTTPS'
    } >/dev/null 2>&1 || u=0
    if [ "$PTERO" = 1 ]; then
        { ufw allow "$WINGS_API/tcp" comment 'Pterodactyl Wings' && ufw allow "$WINGS_SFTP/tcp" comment 'Pterodactyl SFTP'; } >/dev/null 2>&1 || u=0
        ok "Pterodactyl erkannt: Wings $WINGS_API und SFTP $WINGS_SFTP bleiben offen (Spielserver-Ports laufen über Docker an ufw vorbei)"
    fi
    if want turn; then { ufw allow 3478 comment 'TURN' && ufw allow 5349/tcp comment 'TURN TLS' && ufw allow "$TURN_MIN:$TURN_MAX/udp" comment 'TURN Relais'; } >/dev/null 2>&1 || u=0; fi
    if want voice && [ "$PTERO" = 0 ]; then { ufw allow 64738 comment 'Mumble'; } >/dev/null 2>&1 || u=0; fi
    if want ftp; then { ufw allow 21/tcp comment 'FTPS' && ufw allow "$FTP_PASV_MIN:$FTP_PASV_MAX/tcp" comment 'FTPS passiv'; } >/dev/null 2>&1 || u=0; fi
    if declare -F glive_rtmps_on >/dev/null && glive_rtmps_on; then { ufw allow "$GLIVE_RTMPS_PORT/tcp" comment 'GhostLive RTMPS'; } >/dev/null 2>&1 || u=0; fi   # 🔴 nur bei eingerichtetem RTMPS (1935 nie)
    if declare -F dns_installed >/dev/null && dns_installed; then { ufw allow 53 comment 'DNS (Knot)'; } >/dev/null 2>&1 || u=0; fi   # eigene Nameserver (ghostnode dns)
    if [ "$was" = 0 ] && [ "$u" = 1 ]; then
        # ufw war aus: nur einschalten, wenn kein unbekannter Dienst öffentlich lauscht (sonst würde er plötzlich blockiert)
        local known=" $ssh_port 80 443 21 3478 5349 64738 53 ${WINGS_API:-} ${WINGS_SFTP:-} " other p
        if declare -F pf_mail_on >/dev/null && pf_mail_on; then known+="25 "; fi   # 9.7: öffentlicher Mailserver (eigene ufw-Regel in mail_apply_host)
        if declare -F glive_rtmps_on >/dev/null && glive_rtmps_on; then known+="$GLIVE_RTMPS_PORT "; fi
        other=$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -vE '^(127\.|\[::1\]|\[::ffff:127\.)' | sed 's/.*://' | sort -un | while read -r p; do [[ "$known" == *" $p "* ]] || [ "$(port_owner "$p")" = docker-proxy ] || echo "$p"; done | paste -sd ' ' -)
        if [ -n "$other" ]; then u=0; warn "ufw bleibt aus: weitere öffentliche Ports ($other) würden sonst blockiert. Prüfen, mit „ufw allow …“ freigeben, dann „ufw enable“."; fi
    fi
    if [ "$u" = 1 ] && [ "$was" = 0 ]; then ufw default deny incoming >/dev/null; ufw default allow outgoing >/dev/null; ufw --force enable >/dev/null 2>&1 || warn "ufw ließ sich nicht einschalten (Container?) – auf dem Server: ufw status"; fi
    setup_docker_fw   # 9.4: Container-Ports (Spielserver) nicht mehr an ufw vorbei
    # Jails nur mit vorhandener Protokollquelle – sonst startet fail2ban gar nicht („aus“ im Dashboard)
    local lf=/etc/fail2ban/jail.d/ghostnode.conf
    {
        echo "# erzeugt von ghostnode-root.sh"
        echo "[sshd]"; echo "enabled = true"
        if [ -f /var/log/auth.log ]; then echo "backend = auto"; else echo "backend = systemd"; fi
        local jail logf
        for jail in apache-auth:/var/log/apache2/error.log nginx-http-auth:/var/log/nginx/error.log vsftpd:/var/log/vsftpd.log; do
            logf=${jail#*:}; jail=${jail%%:*}
            echo "[$jail]"
            case "$jail" in apache-auth) want web || logf="";; nginx-http-auth) [ "$FRONT" = nginx ] || logf="";; vsftpd) want ftp || logf="";; esac
            if [ -n "$logf" ] && [ -f "$logf" ]; then echo "enabled = true"; else echo "enabled = false"; fi
        done
    } > "$lf"
    svc enable fail2ban; svc restart fail2ban
    sleep 2
    if is_active fail2ban; then ok "fail2ban läuft ($(fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p'))"
    else warn "fail2ban startet nicht – Ursache: fail2ban-client -t ; journalctl -u fail2ban -n 30"; fi
    dpkg-reconfigure -f noninteractive unattended-upgrades >/dev/null 2>&1 || true
    if ufw status 2>/dev/null | grep '^Status: active' >/dev/null; then ok "ufw aktiv (SSH $ssh_port, 80, 443$(want turn && echo ', TURN')$(want voice && [ "$PTERO" = 0 ] && echo ', Mumble')$(want ftp && echo ', FTPS')$([ "$PTERO" = 1 ] && echo ', Wings'))"
    else warn "ufw ist aus – Regeln sind vorbereitet, einschalten mit: ufw enable"; fi
    ok "fail2ban, automatische Sicherheitsupdates"
}

# 9.4: Docker veröffentlicht Container-Ports an ufw vorbei. Die Kette DOCKER-USER lässt von außen nur die Ports aus
# $DOCKER_PORTS_CONF durch (beim ersten Lauf: die gerade veröffentlichten Ports, damit laufende Spielserver erreichbar bleiben).
# Neue Spielserver-Ports dort eintragen (z. B. „25565“, „27015:27030/udp“), dann: ghostnode update --only=fw
setup_docker_fw() {
    command -v docker >/dev/null 2>&1 && command -v iptables >/dev/null 2>&1 || return 0
    local ifc ports
    ifc=$(ip -4 route show default 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="dev") {print $(i+1); exit}}')
    [ -n "$ifc" ] || { warn "Docker-Firewall: Netzwerkschnittstelle nicht gefunden – übersprungen."; return 0; }
    if [ ! -f "$DOCKER_PORTS_CONF" ]; then
        { echo "# von außen erreichbare Container-Ports (Spielserver) – ein Eintrag je Zeile: PORT oder VON:BIS, optional /tcp bzw. /udp"
          echo "# erzeugt von ghostnode-root.sh aus den beim ersten Lauf veröffentlichten Ports"
          docker ps --format '{{.Ports}}' 2>/dev/null | docker_ports_from_ps
        } > "$DOCKER_PORTS_CONF"
        chmod 644 "$DOCKER_PORTS_CONF"
    fi
    ports=$(grep -vE '^[[:space:]]*(#|$)' "$DOCKER_PORTS_CONF" | tr '\n' ' ' || true)
    {
        echo "#!/bin/sh"
        echo "# erzeugt von ghostnode-root.sh – Kette DOCKER-USER: von außen ($ifc) nur freigegebene Container-Ports ($DOCKER_PORTS_CONF)"
        echo "iptables -N DOCKER-USER 2>/dev/null || true"
        echo "iptables -N $FW_CHAIN 2>/dev/null || true"
        docker_fw_rules "$ifc" "$ports" "$FW_CHAIN" | sed 's/^/iptables /'
        echo "if command -v ip6tables >/dev/null 2>&1 && ip6tables -L DOCKER-USER >/dev/null 2>&1; then"
        echo "    ip6tables -N $FW_CHAIN 2>/dev/null || true"
        docker_fw_rules "$ifc" "$ports" "$FW_CHAIN" | sed 's/^/    ip6tables /'
        echo "fi"
        echo "# 9.8: eigene Freigaben (ghostnode firewall) in $FW_CHAIN wiederherstellen"
        echo "if [ -x $FW_DOCKER_RESTORE ]; then $FW_DOCKER_RESTORE; fi"
        echo "# 🔐 Login-IP (ghostnode loginip): Container-Ports nie über die Login-IP – Regel ganz oben in DOCKER-USER wiederherstellen"
        echo "if [ -x ${LIP_DOCKER_FW:-/usr/local/sbin/ghostnode-loginip-fw} ]; then ${LIP_DOCKER_FW:-/usr/local/sbin/ghostnode-loginip-fw}; fi"
    } > /usr/local/sbin/ghostnode-docker-fw
    chmod 700 /usr/local/sbin/ghostnode-docker-fw
    if [ "$HAS_SYSTEMD" = 1 ]; then
        printf '%s\n' "# erzeugt von ghostnode-root.sh" "[Unit]" "Description=GhostNode: Docker-Ports hinter der Firewall (DOCKER-USER)" "After=docker.service" "PartOf=docker.service" "" \
            "[Service]" "Type=oneshot" "RemainAfterExit=yes" "ExecStart=/usr/local/sbin/ghostnode-docker-fw" "" "[Install]" "WantedBy=docker.service" > /etc/systemd/system/ghostnode-docker-fw.service
        systemctl daemon-reload; systemctl enable ghostnode-docker-fw >/dev/null 2>&1 || true
    fi
    if /usr/local/sbin/ghostnode-docker-fw; then ok "Docker-Ports hinter der Firewall: von außen nur ${ports:-keine} ($DOCKER_PORTS_CONF)"
    else warn "Docker-Firewall (DOCKER-USER) ließ sich nicht setzen – iptables prüfen."; fi
}
# <<< gn-firewall
