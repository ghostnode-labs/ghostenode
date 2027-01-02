# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-skysicherung: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-skysicherung (Bluesky-Sicherung der Besitzerin: Ordner, Timer, Backup-Haken – Tests: tools/tests/sky_sicherung_root_test.sh)
# Namen auf dem Server (Programm, Ordner, Dienste, Haken) sind neutral: Prozessanzeige und Backup-Reiter der Zentrale zeigen sie.
# Welches Konto gesichert wird, trägt die Besitzerin auf der Webseite ein (Zentrale → GhostSky). Holen und Prüfen macht tools/zusatz93.php
# als Webseiten-Benutzer (ohne Konto beendet es sich sofort), ohne Datenbank und ohne Passwort. Root legt nur Ordner, Dienste und den Backup-Haken an.
SKYS_UNIT=ghostnode-zusatz93
SKYS_UNIT_DIR=${SKYS_UNIT_DIR:-/etc/systemd/system}
SKYS_DATA=${SKYS_DATA:-/var/lib/ghostnode-zusatz93}   # fest: inc/modules/sky_sicherung.php (SKYS_DIR)
SKYS_HOOK=${SKYS_HOOK:-$CONF_DIR/backup.d/zusatz93.sh}   # neutraler Name: die Zentrale zeigt die Namen in backup.d
SKYS_ALT=259200                                            # „ghostnode check“ warnt nach 3 Tagen ohne gute Sicherung
SKYS_BACKUP_MAX=${SKYS_BACKUP_MAX:-2147483648}             # höchstens so viele Bytes Stände ins Server-Backup
# Alle Ausgaben neutral („Optionaler Hintergrunddienst“): sie erscheinen in der Zentrale auch für Admins, die die Funktion nicht kennen sollen.

skys_tool() { printf '%s' "${WEB_DIR:-/nonexistent}/tools/zusatz93.php"; }
skys_service_text() {   # skys_service_text taeglich|auftrag
    cat <<EOT
# erzeugt von ghostnode-root.sh – optionaler Hintergrunddienst ($1), als Webseiten-Benutzer
[Unit]
Description=GhostNode optionaler Hintergrunddienst 93 ($1)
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
CPUWeight=20
CPUQuota=50%
IOWeight=10
MemoryHigh=896M
MemoryMax=1G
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
# erzeugt von ghostnode-root.sh – optionaler Hintergrunddienst ($1)
[Unit]
Description=GhostNode optionaler Hintergrunddienst 93 ($1)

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
skys_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): die neuesten Stände + Stand-Dateien, nie die Bilder/Videos
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: optionaler Hintergrunddienst (Modul 93), gelesen als Webseiten-Benutzer
ZUSATZ93_ORDNER=$SKYS_DATA
ZUSATZ93_BENUTZER=$APP_USER
ZUSATZ93_MAX=$SKYS_BACKUP_MAX
EOF
    cat <<'EOF'
if [ -f "$ZUSATZ93_ORDNER/stand.json" ]; then
    { ( cd / && runuser -u "$ZUSATZ93_BENUTZER" -- bash -c '
            cd "$1" || exit 1
            l=(stand.json); [ ! -f einstellungen.json ] || l+=(einstellungen.json)
            sum=0
            for f in $(ls -1 repo 2>/dev/null | grep -E "^[0-9]{8}-[0-9]{6}\.car$" | sort -r | head -n 3); do
                g=$(stat -c %s "repo/$f") || continue
                if [ $((sum + g)) -gt "$2" ]; then echo "Optionaler Hintergrunddienst (Modul 93): ein Stand passt nicht ins Backup (Grenze erreicht)." >&2; continue; fi
                sum=$((sum + g)); l+=("repo/$f"); [ ! -f "repo/${f%.car}.json" ] || l+=("repo/${f%.car}.json")
            done
            exec tar -cf - --ignore-failed-read "${l[@]}"' _ "$ZUSATZ93_ORDNER" "$ZUSATZ93_MAX" ) > "$W/zusatz93.tar" \
        && chmod 600 "$W/zusatz93.tar"; } || { echo "Backup des optionalen Hintergrunddienstes (Modul 93) fehlgeschlagen" >&2; ZUSATZ93_BACKUP_FEHLER=1; }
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
        [ ! -d "$SKYS_DATA" ] || warn "Optionaler Hintergrunddienst (Modul 93) abgeschaltet – seine Daten bleiben erhalten."
        return 0
    fi
    # nie einem Verweis folgen (der Ordner liegt in /var/lib, gehört aber dem Webseiten-Benutzer)
    if [ -L "$SKYS_DATA" ] || { [ -e "$SKYS_DATA" ] && [ ! -d "$SKYS_DATA" ]; }; then warn "Optionaler Hintergrunddienst (Modul 93): Datenordner ist kein Ordner – nicht eingerichtet."; return 0; fi
    install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$SKYS_DATA" || { warn "Optionaler Hintergrunddienst (Modul 93): Ordner nicht angelegt."; return 0; }
    for art in taeglich auftrag; do
        u=$SKYS_UNIT; [ "$art" = taeglich ] || u=$SKYS_UNIT-auftrag
        skys_service_text "$art" > "$SKYS_UNIT_DIR/$u.service"
        skys_timer_text "$art" > "$SKYS_UNIT_DIR/$u.timer"
        chmod 644 "$SKYS_UNIT_DIR/$u.service" "$SKYS_UNIT_DIR/$u.timer"
    done
    { install -d -m 0750 "$CONF_DIR/backup.d" && skys_hook_text > "$SKYS_HOOK" && chmod 640 "$SKYS_HOOK"; } || warn "Optionaler Hintergrunddienst (Modul 93): Backup-Haken nicht geschrieben."
    systemctl daemon-reload
    for u in $(skys_units); do systemctl enable --now "$u.timer" >/dev/null 2>&1 || warn "Optionaler Hintergrunddienst (Modul 93): Timer nicht eingeschaltet."; done
    return 0
}
skys_check() {   # nur lesen: ist die letzte gute Sicherung höchstens 3 Tage alt? (ohne eingetragenes Konto: nichts)
    local s
    [ -f "$(skys_tool)" ] && [ -d "$SKYS_DATA" ] || return 0
    s=$(cd "$WEB_DIR" && timeout 20 runuser -u "$APP_USER" -- php "$(skys_tool)" alter 2>/dev/null </dev/null) || { warn "Optionaler Hintergrunddienst (Modul 93): Stand nicht lesbar."; return 0; }
    [[ "$s" =~ ^[0-9]{1,12}$ ]] || return 0   # „-“ = aus; die Webseite liefert nur Text – nie etwas anderes übernehmen
    is_active "$SKYS_UNIT.timer" || fail "Optionaler Hintergrunddienst (Modul 93): Timer läuft nicht – ghostnode update"
    if [ "$s" -le "$SKYS_ALT" ]; then ok "Optionaler Hintergrunddienst (Modul 93): letzter guter Lauf vor $((s / 3600)) Stunden"
    else fail "Optionaler Hintergrunddienst (Modul 93): seit $((s / 86400)) Tagen kein guter Lauf"; fi
}
# <<< gn-skysicherung
