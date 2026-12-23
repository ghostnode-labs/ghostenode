# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-medienbox: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-medienbox (Medien-Galerie aus der eigenen Storage Box, nur lesen: Timer – Tests: tools/tests/medien_box_root_test.sh)
# Den Zugang (eigener Sub-Account, nur lesen) trägt die Besitzerin auf der Webseite ein, verschlüsselt in der Datenbank. Einlesen und
# Vorschauen macht tools/medien-box.php als Webseiten-Benutzer (ohne Zugang sofort fertig; neu eingelesen wird alle 15 Minuten bzw. auf Wunsch
# aus der Karte, deshalb sieht der Timer jede Minute nach).
MBX_UNIT=ghostnode-medien-box
MBX_UNIT_DIR=${MBX_UNIT_DIR:-/etc/systemd/system}

mbx_tool() { printf '%s' "${WEB_DIR:-/nonexistent}/tools/medien-box.php"; }
mbx_service_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – Medien-Galerie aus der Storage Box (als Webseiten-Benutzer; Zugang steht verschlüsselt in der Datenbank)
[Unit]
Description=GhostNode Medien-Galerie (Storage Box)
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
Type=oneshot
User=$APP_USER
WorkingDirectory=$WEB_DIR
ExecStart=$(command -v php || echo /usr/bin/php) $(mbx_tool) lauf
TimeoutStartSec=2400
Environment=TMPDIR=/var/tmp
Nice=10
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$WEB_DIR/data
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
CapabilityBoundingSet=
SystemCallArchitectures=native
LockPersonality=true
EOT
}
mbx_timer_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – jede Minute nachsehen (eingelesen wird höchstens alle 15 Minuten)
[Unit]
Description=GhostNode Medien-Galerie (Storage Box) nachsehen

[Timer]
OnBootSec=4min
OnUnitInactiveSec=1min
AccuracySec=10s
Unit=$MBX_UNIT.service

[Install]
WantedBy=timers.target
EOT
}
mbx_auto() {   # von install/update: Timer anlegen bzw. nachziehen (ohne Zugang tut der Lauf nichts) – bricht nie ab
    want web && [ "$HAS_SYSTEMD" = 1 ] && [ -f "$(mbx_tool)" ] || return 0
    command -v sftp >/dev/null 2>&1 || { declare -F install_quiet >/dev/null && install_quiet openssh-client; } || warn "Medien-Galerie: „sftp“ fehlt (apt-get install openssh-client)."
    mbx_service_text > "$MBX_UNIT_DIR/$MBX_UNIT.service"
    mbx_timer_text > "$MBX_UNIT_DIR/$MBX_UNIT.timer"
    chmod 644 "$MBX_UNIT_DIR/$MBX_UNIT.service" "$MBX_UNIT_DIR/$MBX_UNIT.timer"
    systemctl daemon-reload
    systemctl enable --now "$MBX_UNIT.timer" >/dev/null 2>&1 || warn "Medien-Galerie: Timer nicht eingeschaltet – systemctl status $MBX_UNIT.timer"
    return 0
}
cmd_medien_box() {   # ghostnode medien-box [status]
    local sub='' a
    for a in "${ARGS[@]}"; do [[ "$a" != -* ]] && { sub=$a; break; }; done
    case "${sub:-status}" in
        status)
            [ -f "$(mbx_tool)" ] || die "Die Webseite ist nicht auf diesem Server."
            echo "${c_b}Medien-Galerie (Storage Box, nur lesen)${c_0} – Zugang: Webseite → Medien → Einstellungen"
            echo "  Timer:       $(is_active "$MBX_UNIT.timer" && echo aktiv || echo aus)"
            echo "  sftp:        $(command -v sftp >/dev/null 2>&1 && echo vorhanden || echo FEHLT)"
            (cd "$WEB_DIR" && runuser -u "$APP_USER" -- php "$(mbx_tool)" status) || die "Stand nicht lesbar." ;;
        *) die "Aufruf: ghostnode medien-box [status]" ;;
    esac
}
# <<< gn-medienbox
