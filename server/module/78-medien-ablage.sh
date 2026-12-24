# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-medienablage: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-medienablage (Medien „In meinen Speicher“: nur der Minuten-Timer – Tests: tools/tests/medien_ablage_root_test.sh)
# Die Zugangsdaten der Storage Box trägt die Besitzerin auf der Webseite ein (Medien → Einstellungen), verschlüsselt in der Datenbank. Holen und
# Ablegen macht tools/medien-ablage.php als Webseiten-Benutzer (ohne Zugang beendet es sich sofort). Root legt NUR die Dienst-Dateien an und
# schreibt eine Liste schon vergebener Sub-Account-Namen (ohne Geheimnisse), damit die Webseite keinen davon noch einmal annimmt.
MAB_UNIT=ghostnode-medien-ablage   # nicht MA_UNIT: so heißt schon der Voice-Authenticator (lib/10-konstanten.sh)
MAB_UNIT_DIR=${MAB_UNIT_DIR:-/etc/systemd/system}
MAB_STATE=${MAB_STATE:-/var/lib/ghostnode-medien-ablage}
MAB_BELEGT=${MAB_BELEGT:-/var/lib/ghostnode/medien-ablage-belegt.json}

ma_tool() { printf '%s' "${WEB_DIR:-/nonexistent}/tools/medien-ablage.php"; }
ma_service_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – Medien-Ablage (als Webseiten-Benutzer; Zugang steht verschlüsselt in der Datenbank)
[Unit]
Description=GhostNode Medien-Ablage
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
Type=oneshot
User=$APP_USER
WorkingDirectory=$WEB_DIR
ExecStart=$(command -v php || echo /usr/bin/php) $(ma_tool) lauf
TimeoutStartSec=2400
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
ma_timer_text() {
    cat <<EOT
# erzeugt von ghostnode-root.sh – jede Minute nach offenen Aufträgen sehen
[Unit]
Description=GhostNode Medien-Ablage jede Minute

[Timer]
OnBootSec=3min
OnUnitInactiveSec=1min
AccuracySec=10s
Unit=$MAB_UNIT.service

[Install]
WantedBy=timers.target
EOT
}
ma_belegt_write() {   # Sub-Accounts, die schon Backup-Kopie, Zusatzspeicher, Import oder GhostCloud gehören → nur Benutzernamen + Zweck
    local list='' n h u d tmp
    while IFS='|' read -r n h u d; do [ -n "$u" ] && list+="$u|Backup-Kopie (ghostnode cloud)"$'\n'; done < <(declare -F sp_backup_targets >/dev/null && sp_backup_targets)
    u=$(nc_sp_val "$CONF_DIR/speicher/speicher.conf" SP_USER); [ -n "$u" ] && list+="$u|Zusatzspeicher (ghostnode speicher)"$'\n'
    u=$(nc_sp_val "$CONF_DIR/import/import.conf" SPI_USER); [ -n "$u" ] && list+="$u|Cloud-Import (ghostnode speicher import)"$'\n'
    u=$(nc_sp_val "${NC_SP_ENV:-$CONF_DIR/nextcloud-speicher.env}" NCS_USER); [ -n "$u" ] && list+="$u|GhostCloud, externer Speicher"$'\n'
    u=$(nc_sp_val "${NC_CONF:-$CONF_DIR/nextcloud.conf}" NC_HB_USER); [ -n "$u" ] && list+="$u|GhostCloud, Hauptspeicher"$'\n'
    if [ ! -d "$(dirname "$MAB_BELEGT")" ]; then   # vorhandenen Ordner nie umstellen
        install -d -m 0750 "$(dirname "$MAB_BELEGT")" || return 1
        chown root:"$APP_USER" "$(dirname "$MAB_BELEGT")" 2>/dev/null || true
    fi
    tmp=$MAB_BELEGT.tmp
    printf '%s' "$list" | python3 -I -c 'import json,re,sys
u={}
for l in sys.stdin.read().splitlines():
    n,_,w=l.partition("|"); n=n.strip().lower()
    if re.fullmatch(r"u[0-9]{1,12}(-sub[0-9]{1,4})?", n): u.setdefault(n, w[:80])
print(json.dumps({"users": u}))' > "$tmp" || { rm -f "$tmp"; return 1; }
    chown root:"$APP_USER" "$tmp" 2>/dev/null || true
    chmod 640 "$tmp" && mv -f "$tmp" "$MAB_BELEGT"
}
ma_konto() {   # Sub-Account, den die Webseite für die Medien-Ablage eingetragen hat (nur zum Vergleich) → Name | leer; 1 = nicht lesbar
    local u
    want web && [ -f "$(ma_tool)" ] || return 0
    u=$(cd "$WEB_DIR" && timeout 20 runuser -u "$APP_USER" -- php "$(ma_tool)" konto 2>/dev/null </dev/null) || return 1
    [ "$u" != - ] || return 0
    [[ "$u" =~ ^u[0-9]{1,12}-sub[0-9]{1,4}$ ]] || return 1   # die Webseite liefert nur Text – nie etwas anderes übernehmen
    printf '%s\n' "$u"
}
ma_conflict() {   # ma_conflict BENUTZER → 1 (Grund auf stderr), wenn der Zugang schon der Medien-Ablage gehört
    local u
    ! declare -F mbx_conflict >/dev/null || mbx_conflict "$1" || return 1   # auch der Lese-Zugang der Medien-Galerie (Modul 79)
    u=$(ma_konto) || { warn "Ob der Sub-Account schon zur Medien-Ablage gehört, ließ sich nicht prüfen (Webseite → Medien → Einstellungen)." >&2; return 0; }
    [ -n "$u" ] && [ "$u" = "${1,,}" ] || return 0
    echo "Abgelehnt: $u ist der Zugang der Medien-Ablage (Webseite → Medien → Einstellungen) – jeder Zweck braucht einen eigenen Sub-Account." >&2
    return 1
}
ma_altlast() {   # bis 24.12.2026 hieß der Voice-Authenticator durch eine doppelte Variable auch „ghostnode-medien-ablage“ und belegte die Einheit
    local wants=$MAB_UNIT_DIR/multi-user.target.wants/$MAB_UNIT.service
    [ -L "$wants" ] || return 0
    systemctl stop "$MAB_UNIT.service" >/dev/null 2>&1 || true
    rm -f "$wants"; systemctl daemon-reload || true
    rm -f "${MAB_STATE:?}/status.json"; rmdir "$MAB_STATE" 2>/dev/null || true
    if [ -n "${MA_UNIT:-}" ] && [ -f "$MAB_UNIT_DIR/$MA_UNIT.service" ]; then
        systemctl enable "$MA_UNIT" >/dev/null 2>&1 || true
        systemctl restart "$MA_UNIT" || warn "Voice-Authenticator startet nicht – journalctl -u $MA_UNIT"   # nur noch einer: neu mit Mumble verbinden
    fi
    ok "Medien-Ablage und Voice-Authenticator wieder getrennt"
}
ma_auto() {   # von install/update: Timer anlegen bzw. nachziehen (ohne Zugang tut der Lauf nichts) – bricht nie ab
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    if ! want web || [ ! -f "$(ma_tool)" ]; then   # keine Webseite (mehr) hier: Timer nicht weiter ins Leere laufen lassen
        [ -e "$MAB_UNIT_DIR/$MAB_UNIT.timer" ] || return 0
        systemctl disable --now "$MAB_UNIT.timer" >/dev/null 2>&1 || true
        rm -f "$MAB_UNIT_DIR/$MAB_UNIT.timer" "$MAB_UNIT_DIR/$MAB_UNIT.service" "$MAB_BELEGT"
        systemctl daemon-reload || true
        return 0
    fi
    command -v sftp >/dev/null 2>&1 || { declare -F install_quiet >/dev/null && install_quiet openssh-client; } || warn "Medien-Ablage: „sftp“ fehlt (apt-get install openssh-client)."
    ma_belegt_write || warn "Medien-Ablage: Liste vergebener Sub-Accounts nicht geschrieben."
    ma_service_text > "$MAB_UNIT_DIR/$MAB_UNIT.service"
    ma_timer_text > "$MAB_UNIT_DIR/$MAB_UNIT.timer"
    chmod 644 "$MAB_UNIT_DIR/$MAB_UNIT.service" "$MAB_UNIT_DIR/$MAB_UNIT.timer"
    systemctl daemon-reload
    ma_altlast
    systemctl enable --now "$MAB_UNIT.timer" >/dev/null 2>&1 || warn "Medien-Ablage: Timer nicht eingeschaltet – systemctl status $MAB_UNIT.timer"
    return 0
}
cmd_medien_ablage() {   # ghostnode medien-ablage [status]
    local sub='' a
    for a in "${ARGS[@]}"; do [[ "$a" != -* ]] && { sub=$a; break; }; done
    case "${sub:-status}" in
        status)
            [ -f "$(ma_tool)" ] || die "Die Webseite ist nicht auf diesem Server."
            ma_belegt_write || warn "Liste vergebener Sub-Accounts nicht geschrieben."
            echo "${c_b}Medien-Ablage${c_0} (Storage Box; Zugang: Webseite → Medien → Einstellungen)"
            echo "  Timer:       $(is_active "$MAB_UNIT.timer" && echo aktiv || echo aus)"
            echo "  sftp:        $(command -v sftp >/dev/null 2>&1 && echo vorhanden || echo FEHLT)"
            (cd "$WEB_DIR" && runuser -u "$APP_USER" -- php "$(ma_tool)" status) || die "Stand nicht lesbar." ;;
        *) die "Aufruf: ghostnode medien-ablage [status]" ;;
    esac
}
# <<< gn-medienablage
