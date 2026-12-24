# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-videodl: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-videodl (Video-Downloader in GhostMedia: Minuten-Timer, yt-dlp + ffmpeg – Tests: tools/tests/video_dl_root_test.sh)
# Das Laden macht tools/video-dl.php als Webseiten-Benutzer (ohne Aufträge beendet es sich sofort). Eigener Dienst neben der Medien-Ablage,
# damit ein großes Video die Bilder nicht aufhält. yt-dlp/ffmpeg kommen über setup_ytdlp (Block „gn-musik“) – auch ohne Bot.
VDL_UNIT=ghostnode-video-dl
VDL_UNIT_DIR=${VDL_UNIT_DIR:-/etc/systemd/system}

vdl_tool() { printf '%s' "${WEB_DIR:-/nonexistent}/tools/video-dl.php"; }
vdl_service_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – Video-Downloader (als Webseiten-Benutzer)
[Unit]
Description=GhostNode Video-Downloader
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
Type=oneshot
User=$APP_USER
WorkingDirectory=$WEB_DIR
ExecStart=$(command -v php || echo /usr/bin/php) $(vdl_tool) lauf
TimeoutStartSec=36000
Nice=10
IOSchedulingClass=idle
Environment=TMPDIR=/var/tmp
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
vdl_timer_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – jede Minute nach offenen Aufträgen sehen
[Unit]
Description=GhostNode Video-Downloader jede Minute

[Timer]
OnBootSec=4min
OnUnitInactiveSec=1min
AccuracySec=10s
Unit=$VDL_UNIT.service

[Install]
WantedBy=timers.target
EOT
}
vdl_auto() {   # von install/update: yt-dlp und Timer anlegen bzw. nachziehen – bricht nie ab
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    if ! want web || [ ! -f "$(vdl_tool)" ]; then
        [ -e "$VDL_UNIT_DIR/$VDL_UNIT.timer" ] || return 0
        systemctl disable --now "$VDL_UNIT.timer" >/dev/null 2>&1 || true
        rm -f "$VDL_UNIT_DIR/$VDL_UNIT.timer" "$VDL_UNIT_DIR/$VDL_UNIT.service"
        systemctl daemon-reload || true
        return 0
    fi
    setup_ytdlp || warn "Video-Downloader: yt-dlp nicht eingerichtet – die Aufträge warten (erneut: ghostnode update)."
    vdl_service_text > "$VDL_UNIT_DIR/$VDL_UNIT.service"
    vdl_timer_text > "$VDL_UNIT_DIR/$VDL_UNIT.timer"
    chmod 644 "$VDL_UNIT_DIR/$VDL_UNIT.service" "$VDL_UNIT_DIR/$VDL_UNIT.timer"
    systemctl daemon-reload
    systemctl enable --now "$VDL_UNIT.timer" >/dev/null 2>&1 || warn "Video-Downloader: Timer nicht eingeschaltet – systemctl status $VDL_UNIT.timer"
    return 0
}
cmd_video_dl() {   # ghostnode video-dl [status]
    local sub='' a
    for a in "${ARGS[@]}"; do [[ "$a" != -* ]] && { sub=$a; break; }; done
    case "${sub:-status}" in
        status)
            [ -f "$(vdl_tool)" ] || die "Die Webseite ist nicht auf diesem Server."
            echo "${c_b}Video-Downloader${c_0} (GhostMedia; Freigaben: Zentrale → Benutzer → Einzelne Rechte)"
            echo "  Timer:       $(is_active "$VDL_UNIT.timer" && echo aktiv || echo aus)"
            (cd "$WEB_DIR" && runuser -u "$APP_USER" -- php "$(vdl_tool)" status) || die "Stand nicht lesbar." ;;
        *) die "Aufruf: ghostnode video-dl [status]" ;;
    esac
}
# <<< gn-videodl
