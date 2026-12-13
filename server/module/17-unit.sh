# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-unit: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-unit (systemd-Dienst-Datei mit Härtung – von Bot, Live, HypeRate u. a. benutzt)
write_unit() {   # write_unit NAME BESCHREIBUNG VERZEICHNIS DATEI ENV [BENUTZER] [SCHREIBBARE_ORDNER] [ENV2] [ENV3]
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    # 9.4: je Dienst ein eigener Benutzer; Code-Ordner nur lesbar, schreiben nur in den genannten Ordnern; fremde Prozesse unsichtbar
    local user=${6:-$APP_USER} rw=${7:-}
    cat > "/etc/systemd/system/$1.service" <<EOF
# erzeugt von ghostnode-root.sh – Geheimnisse stehen in $5 (chmod 600), nie hier
[Unit]
Description=$2
After=network-online.target
Wants=network-online.target

[Service]
User=$user
Group=$user
WorkingDirectory=$3
EnvironmentFile=$5
${8:+EnvironmentFile=-$8}
${9:+EnvironmentFile=-$9}
ExecStart=/usr/bin/node $4
Restart=always
RestartSec=5
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
$([ -n "$rw" ] && echo "ReadWritePaths=$rw")
ProtectProc=invisible
ProcSubset=pid
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectClock=true
ProtectHostname=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
CapabilityBoundingSet=
SystemCallArchitectures=native
PrivateTmp=true
PrivateDevices=true
ProtectKernelTunables=true
ProtectControlGroups=true
RestrictSUIDSGID=true
LockPersonality=true

[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload
}
# <<< gn-unit
