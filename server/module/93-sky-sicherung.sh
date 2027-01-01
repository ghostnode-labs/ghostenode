# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-skysicherung: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-skysicherung (Bluesky-Sicherung der Besitzerin: Ordner, Timer, Backup-Haken – Tests: tools/tests/sky_sicherung_root_test.sh)
# Welches Konto gesichert wird, trägt die Besitzerin auf der Webseite ein (Zentrale → GhostSky). Holen und Prüfen macht tools/sky-sicherung.php
# als Webseiten-Benutzer (ohne Konto beendet es sich sofort), ohne Datenbank und ohne Passwort. Root legt nur Ordner, Dienste und den Backup-Haken an.
SKYS_UNIT=ghostnode-sky-sicherung
SKYS_UNIT_DIR=${SKYS_UNIT_DIR:-/etc/systemd/system}
SKYS_DATA=${SKYS_DATA:-/var/lib/ghostnode-sky-sicherung}   # fest: inc/modules/sky_sicherung.php (SKYS_DIR)
SKYS_HOOK=${SKYS_HOOK:-$CONF_DIR/backup.d/sky-sicherung.sh}
SKYS_ALT=259200                                            # „ghostnode check“ warnt nach 3 Tagen ohne gute Sicherung

skys_tool() { printf '%s' "${WEB_DIR:-/nonexistent}/tools/sky-sicherung.php"; }
skys_service_text() {   # skys_service_text taeglich|auftrag
    cat <<EOT
# erzeugt von ghostnode-root.sh – Bluesky-Sicherung ($1), als Webseiten-Benutzer
[Unit]
Description=GhostNode Bluesky-Sicherung ($1)
After=network-online.target
Wants=network-online.target
EOT
    [ "$1" != auftrag ] || echo "ConditionPathExists=$SKYS_DATA/auftrag"
    cat <<EOT

[Service]
Type=oneshot
User=$APP_USER
WorkingDirectory=$WEB_DIR
ExecStart=$(command -v php || echo /usr/bin/php) $(skys_tool) $1
TimeoutStartSec=2400
Nice=10
IOSchedulingClass=idle
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$SKYS_DATA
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
skys_timer_text() {   # skys_timer_text taeglich|auftrag
    cat <<EOT
# erzeugt von ghostnode-root.sh – Bluesky-Sicherung ($1)
[Unit]
Description=GhostNode Bluesky-Sicherung ($1)

[Timer]
EOT
    if [ "$1" = taeglich ]; then   # einmal am Tag zwischen 14:05 und 17:05 – nicht mittags um 12:30, nicht neben dem Server-Backup nachts
        printf '%s\n' "OnCalendar=*-*-* 14:05:00 Europe/Berlin" "RandomizedDelaySec=3h" "AccuracySec=1min" "Unit=$SKYS_UNIT.service"
    else   # Knopf „Jetzt sichern“ und Fortsetzen: nur bei vorhandenem Auftrag (ConditionPathExists). Kalender statt „OnUnitInactiveSec“:
        # scheitert die Bedingung, lief die Einheit nie – ein solcher Abstands-Timer käme dann nicht wieder
        printf '%s\n' "OnCalendar=minutely" "AccuracySec=10s" "Unit=$SKYS_UNIT-auftrag.service"
    fi
    printf '%s\n' "" "[Install]" "WantedBy=timers.target"
}
skys_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): nur Datensätze (CAR) und Stand, nie die Bilder/Videos
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: Bluesky-Sicherung (CAR-Stände + Stand, ohne blobs/); gelesen als Webseiten-Benutzer
if [ -f $SKYS_DATA/stand.json ]; then
    { ( cd / && runuser -u $APP_USER -- tar -cf - --exclude='.tmp-*' --ignore-failed-read -C $SKYS_DATA stand.json einstellungen.json \$([ ! -d $SKYS_DATA/repo ] || echo repo) ) > "\$W/sky-sicherung.tar" \\
        && chmod 600 "\$W/sky-sicherung.tar"; } || { echo "Backup der Bluesky-Sicherung fehlgeschlagen" >&2; SKYS_BACKUP_FEHLER=1; }
fi
EOF
}
skys_units() { echo "$SKYS_UNIT $SKYS_UNIT-auftrag"; }
skys_auto() {   # von install/update: Ordner, Dienste, Haken anlegen bzw. nachziehen; ohne Webseite aufräumen (die Daten bleiben) – bricht nie ab
    local u art
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    if ! want web || [ ! -f "$(skys_tool)" ]; then
        [ -e "$SKYS_UNIT_DIR/$SKYS_UNIT.timer" ] || return 0
        for u in $(skys_units); do
            systemctl disable --now "$u.timer" >/dev/null 2>&1 || true
            rm -f "${SKYS_UNIT_DIR:?}/${u:?}.timer" "${SKYS_UNIT_DIR:?}/${u:?}.service"
        done
        rm -f "${SKYS_HOOK:?}"
        systemctl daemon-reload || true
        [ ! -d "$SKYS_DATA" ] || warn "Bluesky-Sicherung abgeschaltet – die gesicherten Daten bleiben in $SKYS_DATA."
        return 0
    fi
    # nie einem Verweis folgen (der Ordner liegt in /var/lib, gehört aber dem Webseiten-Benutzer)
    if [ -L "$SKYS_DATA" ] || { [ -e "$SKYS_DATA" ] && [ ! -d "$SKYS_DATA" ]; }; then warn "Bluesky-Sicherung: $SKYS_DATA ist kein Ordner – nicht eingerichtet."; return 0; fi
    install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$SKYS_DATA" || { warn "Bluesky-Sicherung: Ordner $SKYS_DATA nicht angelegt."; return 0; }
    for art in taeglich auftrag; do
        u=$SKYS_UNIT; [ "$art" = taeglich ] || u=$SKYS_UNIT-auftrag
        skys_service_text "$art" > "$SKYS_UNIT_DIR/$u.service"
        skys_timer_text "$art" > "$SKYS_UNIT_DIR/$u.timer"
        chmod 644 "$SKYS_UNIT_DIR/$u.service" "$SKYS_UNIT_DIR/$u.timer"
    done
    { install -d -m 0750 "$CONF_DIR/backup.d" && skys_hook_text > "$SKYS_HOOK" && chmod 640 "$SKYS_HOOK"; } || warn "Bluesky-Sicherung: Backup-Haken nicht geschrieben."
    systemctl daemon-reload
    for u in $(skys_units); do systemctl enable --now "$u.timer" >/dev/null 2>&1 || warn "Bluesky-Sicherung: Timer nicht eingeschaltet – systemctl status $u.timer"; done
    return 0
}
skys_check() {   # nur lesen: ist die letzte gute Sicherung höchstens 3 Tage alt? (ohne eingetragenes Konto: nichts)
    local s
    [ -f "$(skys_tool)" ] && [ -d "$SKYS_DATA" ] || return 0
    s=$(cd "$WEB_DIR" && timeout 20 runuser -u "$APP_USER" -- php "$(skys_tool)" alter 2>/dev/null </dev/null) || { warn "Bluesky-Sicherung: Stand nicht lesbar."; return 0; }
    [[ "$s" =~ ^[0-9]{1,12}$ ]] || return 0   # „-“ = aus; die Webseite liefert nur Text – nie etwas anderes übernehmen
    is_active "$SKYS_UNIT.timer" || fail "Bluesky-Sicherung: Timer läuft nicht – ghostnode update"
    if [ "$s" -le "$SKYS_ALT" ]; then ok "Bluesky-Sicherung: letzte gute Sicherung vor $((s / 3600)) Stunden"
    else fail "Bluesky-Sicherung: seit $((s / 86400)) Tagen keine gute Sicherung – Zentrale → GhostSky (Fehlertext) bzw. journalctl -u $SKYS_UNIT -u $SKYS_UNIT-auftrag"; fi
}
# <<< gn-skysicherung
