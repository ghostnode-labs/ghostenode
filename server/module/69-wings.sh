# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-wings: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-wings (Zweiter Knoten „nur Wings“: reiner Gameserver-Knoten ohne Webseite, Datenbank, Mail – Tests: tools/tests/wings_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): pelican.dev/docs/wings/install (Verzeichnisse, Dienst, TLS-Pfade),
# ufw(8) („show added“, Reihenfolge der Regeln), certbot-Doku (standalone, renewal-hooks pre/post/deploy), Docker-Doku „Engine → daemon.json“.
#   Befehl   ghostnode install --rolle=wings --fqdn=node2.<domain> [--panel=https://panel.<domain>] [--ports=25565-25600,27015-27030] [--email=…]
#            ghostnode wings status|update|config|tls|firewall [--ports=…]|backup|check|start|stop|restart|logs|remove
#   Rolle    Das Panel läuft auf Node 1 (panel.<domain>, „ghostnode pelican“). Dieser Knoten hat nur Docker + Wings (+ ufw, Zertifikat, Backup
#            der Konfiguration). Es gibt hier KEIN setup.conf: die Datei /etc/ghostnode/wings.conf macht den Server zum Wings-Knoten
#            (wng_only). Auf einem solchen Knoten gelten nur install/update/check/wings/backup/firewall/sshkey/crons/cli – alles andere
#            (Webseite, Panel, Mail …) lehnt wng_route mit Hinweis ab. Auf einem Server mit setup.conf (Node 1) wird die Rolle abgelehnt.
#   Eine Quelle der Wahrheit  Wings-Version + SHA-256 (PEL_WINGS_*), Docker-Schlüssel (PEL_DOCKER_FPR), pel_fetch/pel_wings/pel_docker kommen aus
#            dem Block gn-pelican – nichts davon ist hier kopiert. Neue Wings-Version: nur dort eintragen, dann „ghostnode update“ auf beiden Knoten.
#   Konfiguration  kommt aus dem Panel (Knoten → Konfiguration). „ghostnode wings config“ liest sie von stdin oder --datei=PFAD (nie als Argument),
#            prüft Felder (uuid, token_id, token, remote = erwartete Panel-URL, api.ssl, Zertifikatspfade), schreibt /etc/pelican/config.yml
#            (0600 root, alte Datei als config.yml.alt-<Zeit>) und startet Wings neu. Token erscheinen nie in Ausgabe, Protokoll oder Argumenten.
#            Der Auto-Deploy-Befehl des Panels („wings configure --token …“) wird bewusst NICHT durchgereicht: der Token stünde in der Argumentliste.
#   TLS      Let's Encrypt für den FQDN (certbot standalone, Name = FQDN wie Wings es erwartet); Port 80 nur während der Ausstellung/Verlängerung
#            (pre-/post-Hook öffnen und schließen genau die eigene ufw-Regel), deploy-Hook startet Wings neu.
#   Firewall eingehend nur SSH (alle erkannten Ports + der der laufenden Sitzung), Wings-API, SFTP, Spiel-Ports (--ports=, Vorgabe 25565-25600 +
#            27015-27030 tcp/udp als manuelle Regeln in firewall.rules → ufw + Docker-Kette GN-FW) – vorhandene Regeln bleiben, nie zurücksetzen.
#            ufw wird erst eingeschaltet, wenn jede SSH-Regel geprüft vorhanden ist. DOCKER-USER bleibt wie auf Node 1 (setup_docker_fw).
#   Backup   täglich: /etc/ghostnode + /etc/pelican (Wings-Konfiguration mit Token) verschlüsselt (age, Schlüssel der Besitzerin). Spielserver-
#            Backups macht Wings lokal (/var/lib/pelican/backups, Panel → Server → Backups); sie sind NICHT im Server-Backup.
#   Nie      sshd ändern (nur prüfen und warnen), Docker neu starten, laufende Container anfassen, ein Panel/Webseite/Datenbank einrichten.
WNG_CONF=${WNG_CONF:-$CONF_DIR/wings.conf}
WNG_YML=${WNG_YML:-/etc/pelican/config.yml}
WNG_CONF_VARS=(WNG_FQDN WNG_PANEL WNG_PORTS WNG_EMAIL WNG_API WNG_SFTP WNG_WINGS_INSTALLED)
WNG_PORTS_DEFAULT=25565-25600,27015-27030      # Minecraft + Source-Spiele (tcp + udp); anderes: --ports=
WNG_DOCKER_POOL=${WNG_DOCKER_POOL:-172.24.0.0/14}   # eigene Konstante dieses Knotens (/24-Netze); auf Node 1 GN_DOCKER_POOL – hier gleicher Wert, kein Konflikt (anderer Host)
WNG_LE_LIVE=${WNG_LE_LIVE:-/etc/letsencrypt/live}
WNG_HOOK_DIR=${WNG_HOOK_DIR:-/etc/letsencrypt/renewal-hooks}
WNG_ACME_MARK=${WNG_ACME_MARK:-/var/lib/ghostnode/wings-acme.opened}   # steht, solange WIR Port 80 für ACME geöffnet haben (bleibt über einen Neustart)
WNG_GAME_COMMENT='Wings Spiele'
WNG_UPGRADES_DROPIN=${WNG_UPGRADES_DROPIN:-/etc/apt/apt.conf.d/52ghostnode-wings-upgrades}
WNG_MEMINFO=${WNG_MEMINFO:-/proc/meminfo}
WNG_BACKUP_DIR=${WNG_BACKUP_DIR:-/var/lib/pelican/backups}
WNG_O_FQDN=; WNG_O_PANEL=; WNG_O_PORTS=; WNG_O_EMAIL=; WNG_O_FILE=
WNG_FQDN=; WNG_PANEL=; WNG_PORTS=; WNG_EMAIL=; WNG_API=; WNG_SFTP=; WNG_WINGS_INSTALLED=

wng_installed() { [ -f "$WNG_CONF" ]; }
wng_only() { wng_installed && [ ! -f "$CONF" ]; }   # Wings-Knoten ohne GhostNode-Webseite (kein setup.conf)
wng_load() {   # Einstellungen lesen (nur wenn die Datei sicher ist – gleiche Regel wie setup.conf), Vorgaben setzen
    # shellcheck source=/dev/null
    if [ -f "$WNG_CONF" ] && conf_source_ok "$WNG_CONF"; then . "$WNG_CONF"; fi
    WNG_API=${WNG_API:-8080}; WNG_SFTP=${WNG_SFTP:-2022}; WNG_PORTS=${WNG_PORTS:-$WNG_PORTS_DEFAULT}
    PEL_WINGS_API=$WNG_API; PEL_WINGS_SFTP=$WNG_SFTP   # Wings-Ports sind für die Firewall-Verwaltung „geschützt“ (fw_protected)
    return 0
}
wng_save() { save_kv "$WNG_CONF" "${WNG_CONF_VARS[@]}" && chmod 640 "$WNG_CONF"; }
wng_opts() {   # Optionen dieses Aufrufs (nur Werte, nie Geheimnisse)
    local a
    WNG_O_FQDN=; WNG_O_PANEL=; WNG_O_PORTS=; WNG_O_EMAIL=; WNG_O_FILE=
    for a in "${ARGS[@]}"; do
        case "$a" in
            --fqdn=*) WNG_O_FQDN=${a#*=} ;; --panel=*) WNG_O_PANEL=${a#*=} ;; --ports=*) WNG_O_PORTS=${a#*=} ;;
            --email=*) WNG_O_EMAIL=${a#*=} ;; --datei=*) WNG_O_FILE=${a#*=} ;;
        esac
    done
}

# ---------------------------------------------------------------- Eingaben prüfen
wng_fqdn_ok() { local n=${1:-}; [ "${#n}" -le 253 ] && [[ "$n" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$ ]]; }
wng_panel_norm() {   # URL → https://host[:port] (klein, ohne „/“ am Ende, :443 weg); sonst Rückgabe 1 – nur HTTPS, kein Pfad/Benutzer/Anfrage
    local u=${1:-} host port
    u=${u,,}; u=${u%/}
    [[ "$u" =~ ^https://([a-z0-9.-]+)(:([0-9]{1,5}))?$ ]] || return 1
    host=${BASH_REMATCH[1]}; port=${BASH_REMATCH[3]}
    wng_fqdn_ok "$host" || return 1
    if [ -n "$port" ]; then
        (( 10#$port >= 1 && 10#$port <= 65535 )) || return 1
        port=$((10#$port)); [ "$port" = 443 ] && port=""
    fi
    echo "https://$host${port:+:$port}"
}
wng_panel_default() { local f=${1#*.}; echo "https://panel.$f"; }   # node2.example.org → https://panel.example.org
wng_ports_norm() {   # Liste („25565-25600,27015“) → geprüft + normalisiert (stdout), Fehler auf stderr; geschützte Ports (SSH, 80, 443, Wings …) nie
    local s p c n=0 out=() parts
    IFS=', ' read -ra parts <<<"${1:-}"
    for s in "${parts[@]}"; do
        [ -n "$s" ] || continue
        p=$(fw_port_norm "$s") || { echo "ungültiger Port/Bereich: ${s:0:20} (1–65535, VON<BIS, höchstens $FW_MAX_RANGE Ports je Bereich)" >&2; return 1; }
        if c=$(fw_conflict "$p"); then echo "$p überschneidet den geschützten Port $c" >&2; return 1; fi
        n=$((n + 1)); out+=("$p")
    done
    if [ "$n" -lt 1 ] || [ "$n" -gt "$FW_MAX_SPECS" ]; then echo "1 bis $FW_MAX_SPECS Ports/Bereiche angeben" >&2; return 1; fi
    ( IFS=,; printf '%s' "${out[*]}" )
}
wng_ssh_conn_port() {   # Port der laufenden SSH-Sitzung: SSH_CONNECTION, sonst aus den Elternprozessen (sudo/„curl | bash“ räumen die Umgebung auf) → Port oder nichts
    local c=${SSH_CONNECTION:-} pid=$$ i sp=''
    if [ -z "$c" ]; then
        for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
            pid=$(awk '{ sub(/^.*\) /, ""); print $2; exit }' "/proc/$pid/stat" 2>/dev/null) || break   # Eltern-PID (nach dem „(name)“)
            [[ "$pid" =~ ^[0-9]+$ ]] && [ "$pid" -gt 1 ] || break
            c=$(tr '\0' '\n' < "/proc/$pid/environ" 2>/dev/null | sed -n 's/^SSH_CONNECTION=//p' | head -n 1 || true)
            [ -n "$c" ] && break
        done
    fi
    # shellcheck disable=SC2034
    [ -n "$c" ] && { read -r _ _ _ sp _ <<<"$c"; echo "$sp"; }
    return 0
}
wng_ssh_ports() {   # alle Ports, über die man sich per SSH anmelden kann: sshd -T (auch ohne /usr/sbin im PATH), sshd_config, laufende Sitzung (auch durch sudo hindurch), lauschende + verbundene sshd, ssh.socket → Zeilen (Duplikate weg)
    {
        PATH="$PATH:/usr/sbin:/sbin:/usr/local/sbin"   # nur in dieser Gruppe: „su“ ohne „-“ lässt /usr/sbin im PATH weg (dann fand command -v sshd nichts)
        local t=''
        if command -v sshd >/dev/null 2>&1; then t=$({ sshd -T 2>/dev/null || true; } | awk '$1 == "port" {print $2}'); fi
        if [ -n "$t" ]; then printf '%s\n' "$t"
        else cat /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null | awk 'tolower($1) == "port" {print $2}' || true; fi
        wng_ssh_conn_port
        { ss -ltnpH 2>/dev/null || true; } | awk '/"sshd"/ {n = split($4, a, ":"); print a[n]}'          # lauschende sshd
        { ss -tnpH state established 2>/dev/null || true; } | awk '/"sshd"/ {for (i = 1; i <= NF; i++) if ($i ~ /:[0-9]+$/) { n = split($i, a, ":"); print a[n]; break }}'   # bestehende Sitzungen (lokaler Port)
        { systemctl show ssh.socket sshd.socket -p Listen 2>/dev/null || true; } | { grep -oE ':[0-9]+ \(Stream\)' || true; } | tr -dc '0-9\n'
    } | awk '/^[1-9][0-9]{0,4}$/ && $1 + 0 <= 65535 && !s[$1]++'
}

# ---------------------------------------------------------------- Grundsystem
wng_pkg_has() { [ "$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true)" = "install ok installed" ]; }
wng_upgrades_text() {   # nur Sicherheitsquellen (Debian: -security, Ubuntu: -security + ESM-Sicherheit); „#clear“ verwirft, was die Distribution sonst erlaubt
    # Beide Listen leeren: Debian erlaubt in 50unattended-upgrades per Origins-Pattern auch „label=Debian“ (Punkt-Releases), Ubuntu per
    # Allowed-Origins den Release-Zweig. Nur Origins-Pattern (Schlüssel=Wert) verwenden: Allowed-Origins verlangt „origin:archiv“ – ein Eintrag
    # ohne „:“ lässt unattended-upgrade mit „Unable to parse Unattended-Upgrade::Allowed-Origins“ abbrechen (dann gäbe es GAR keine Updates).
    cat <<'EOF'
// erzeugt von ghostnode-root.sh (ghostnode install --rolle=wings) – nur Sicherheitsupdates, nie automatisch neu starten
#clear Unattended-Upgrade::Allowed-Origins;
#clear Unattended-Upgrade::Origins-Pattern;
Unattended-Upgrade::Origins-Pattern {
    "origin=Debian,codename=${distro_codename},label=Debian-Security";
    "origin=Debian,codename=${distro_codename}-security,label=Debian-Security";
    "origin=${distro_id},archive=${distro_codename}-security";
    "origin=${distro_id}ESMApps,archive=${distro_codename}-apps-security";
    "origin=${distro_id}ESM,archive=${distro_codename}-infra-security";
};
Unattended-Upgrade::Automatic-Reboot "false";
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF
}
wng_base() {
    step "Grundsystem (Pakete, Sicherheitsupdates, Zeit)"
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg iptables iproute2 ufw unattended-upgrades python3 cron logrotate openssl >/dev/null \
        || die "Grundpakete ließen sich nicht installieren (apt-get)."
    command -v age >/dev/null 2>&1 || install_quiet age || warn "Paket „age“ fehlt – Backups bleiben unverschlüsselt."
    install -d -m 0755 "$(dirname "$WNG_UPGRADES_DROPIN")"
    wng_upgrades_text > "$WNG_UPGRADES_DROPIN.tmp" && chmod 644 "$WNG_UPGRADES_DROPIN.tmp" && mv -f "$WNG_UPGRADES_DROPIN.tmp" "$WNG_UPGRADES_DROPIN"
    ok "Automatische Updates: nur Sicherheit ($WNG_UPGRADES_DROPIN), kein automatischer Neustart (Docker kommt aus der eigenen Paketquelle und wird so nie automatisch aktualisiert)"
    # Zeit-Sync: nur etwas installieren, wenn kein anderer Zeitdienst da ist (systemd-timesyncd würde chrony/ntp ersetzen)
    if [ "$HAS_SYSTEMD" = 1 ]; then
        if ! wng_pkg_has chrony && ! wng_pkg_has systemd-timesyncd && ! wng_pkg_has ntpsec && ! wng_pkg_has ntp; then
            install_quiet systemd-timesyncd || warn "Zeitdienst (systemd-timesyncd) ließ sich nicht installieren – Uhrzeit prüfen: timedatectl"
        fi
        timedatectl set-ntp true >/dev/null 2>&1 || true
    fi
    wng_ssh_audit
    wng_swap_check
}
wng_swap_check() {   # nur prüfen (Spielserver + RAM-Grenzen: ohne Swap beendet der Kernel bei Spitzen sofort Prozesse)
    local s; s=$(awk '/^SwapTotal:/ {print int($2 / 1024)}' "$WNG_MEMINFO" 2>/dev/null || true)
    if [ "${s:-0}" -ge 1 ]; then ok "Swap: ${s} MiB"
    else warn "Kein Swap: bei Speicher-Spitzen beendet der Kernel Spielserver sofort. Empfehlung (einmalig, von Hand): fallocate -l 4G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile && echo '/swapfile none swap sw 0 0' >> /etc/fstab"; fi
}
wng_ssh_audit() {   # SSH nur PRÜFEN und warnen – dieses Script ändert sshd nie (Aussperr-Gefahr); sicher umstellen: ghostnode sshkey add … → ghostnode sshkey lock
    command -v sshd >/dev/null 2>&1 || return 0
    local t pw prl
    t=$( { sshd -T 2>/dev/null || true; } | tr 'A-Z' 'a-z')
    [ -n "$t" ] || { warn "SSH-Einstellungen nicht lesbar (sshd -T) – Passwort-/root-Anmeldung bitte selbst prüfen"; return 0; }
    pw=$(awk '$1 == "passwordauthentication" {print $2; exit}' <<<"$t"); prl=$(awk '$1 == "permitrootlogin" {print $2; exit}' <<<"$t")
    if [ "$pw" = yes ]; then warn "SSH: Anmeldung mit Passwort ist erlaubt – Schlüssel einrichten (ghostnode sshkey add), dann ghostnode sshkey lock (schaltet Passwörter sicher ab, nie aussperren)"; fi
    if [ "$prl" = yes ]; then warn "SSH: root darf sich mit Passwort anmelden (PermitRootLogin yes) – nach dem Schlüssel-Login auf prohibit-password stellen (ghostnode sshkey lock)"; fi
    if [ "$pw" != yes ] && [ "$prl" != yes ]; then ok "SSH: keine Passwort-Anmeldung für root/alle (sshd -T) – unverändert"; fi
}
wng_docker() {   # Docker CE aus dem offiziellen Docker-Repo (gepinnte Hauptversion, Schlüssel per Fingerabdruck) + Adressbereich – aus gn-pelican, laufende Container bleiben
    GN_DOCKER_POOL=$WNG_DOCKER_POOL pel_docker
}
wng_wings_bin() {   # Wings-Binärdatei: gleiche Version + SHA-256 wie Node 1 (PEL_WINGS_*), Prüfung vor dem Einbau (pel_fetch: falsche Summe → nichts verändert)
    pel_arch_set
    PEL_WINGS_INSTALLED=${WNG_WINGS_INSTALLED:-}; PEL_RESTART_WINGS=0
    pel_wings
    WNG_WINGS_INSTALLED=$PEL_WINGS_VERSION   # pel_wings baut nur ein, wenn die Datei nicht schon die fest eingetragene Summe hat → danach gilt immer der Pin
}
wng_cert_ok() { [ -s "$WNG_LE_LIVE/$WNG_FQDN/fullchain.pem" ] && [ -s "$WNG_LE_LIVE/$WNG_FQDN/privkey.pem" ]; }
wng_service_apply() {   # Wings starten bzw. neu starten – nur mit Konfiguration UND Zertifikat (sonst Absturzschleife)
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    if [ ! -f "$WNG_YML" ]; then warn "Wings wartet auf die Konfiguration: Panel → Knoten → Konfiguration, dann: ghostnode wings config"; return 0; fi
    if ! wng_cert_ok; then warn "Wings startet erst mit Zertifikat für $WNG_FQDN – ghostnode wings tls"; return 0; fi
    svc enable pelican-wings
    if [ "${PEL_RESTART_WINGS:-0}" = 1 ] || [ "${WNG_RESTART:-0}" = 1 ]; then systemctl restart pelican-wings || warn "Wings startet nicht – journalctl -u pelican-wings -n 50"; fi   # Spielserver-Container laufen dabei weiter
}

# ---------------------------------------------------------------- Firewall
# Ausgaben von ufw/iptables erst in eine Variable, dann grep: „ufw … | grep -q“ meldet unter pipefail zufällig Fehler (grep schließt früh, ufw bekommt SIGPIPE)
wng_ufw_out() { ufw "$@" 2>/dev/null || true; }
wng_ufw_active() { local o; o=$(wng_ufw_out status); grep -q '^Status: active' <<<"$o"; }
wng_ufw_has() { local o; o=$(wng_ufw_out show added); grep -qE "^ufw allow $1( |\$)" <<<"$o"; }   # wng_ufw_has 22/tcp → Regel vorhanden?
wng_ufw_port80() { local o; o=$(wng_ufw_out status); grep -qE '^80/tcp +ALLOW' <<<"$o"; }
wng_fw_games() {   # Spiel-Ports als manuelle Regeln (tcp + udp) – frühere Wings-Regeln werden ersetzt, alles andere bleibt
    local have
    have=$(fw_rules_read | awk -v c="$WNG_GAME_COMMENT" '!($4 == "manual" && index($0, c))')
    printf '%s\n' "$have" | fw_rules_write
    fw_open "$WNG_PORTS" both any "$WNG_GAME_COMMENT" >/dev/null || die "Spiel-Ports ($WNG_PORTS) ließen sich nicht eintragen."
}
wng_firewall() {   # SSH zuerst, dann Wings, dann Spiele; ufw erst nach Prüfung der SSH-Regeln einschalten; nie zurücksetzen
    step "Firewall (ufw + Docker-Kette GN-FW)"
    command -v ufw >/dev/null 2>&1 || die "ufw fehlt – nichts verändert."
    local ssh=() p sp='' was=0
    mapfile -t ssh < <(wng_ssh_ports)
    if [ "${#ssh[@]}" -eq 0 ]; then ssh=(22); warn "SSH-Port nicht ermittelt – Annahme 22"; fi
    wng_ufw_active && was=1
    for p in "${ssh[@]}"; do ufw allow "$p/tcp" comment 'SSH' >/dev/null 2>&1 || die "ufw: SSH-Port $p ließ sich nicht freigeben – Firewall nicht verändert (Aussperr-Schutz)."; done
    ufw allow "$WNG_API/tcp" comment 'Pelican Wings' >/dev/null 2>&1 || warn "ufw: Wings-API $WNG_API nicht freigegeben"
    ufw allow "$WNG_SFTP/tcp" comment 'Pelican SFTP' >/dev/null 2>&1 || warn "ufw: SFTP $WNG_SFTP nicht freigegeben"
    # Aussperr-Schutz: vor dem Sperren muss jede SSH-Regel (und die der laufenden Sitzung) wirklich da sein
    for p in "${ssh[@]}"; do wng_ufw_has "$p/tcp" || die "SSH-Regel für Port $p fehlt in ufw – Firewall bleibt unverändert (sonst Aussperren)."; done
    if [ -n "${SSH_CONNECTION:-}" ]; then
        read -r _ _ _ sp _ <<<"$SSH_CONNECTION"
        if [[ "$sp" =~ ^[0-9]+$ ]]; then wng_ufw_has "$sp/tcp" || die "Der Port dieser SSH-Sitzung ($sp) ist in ufw nicht freigegeben – Firewall bleibt unverändert."; fi
    fi
    # eigener Sekundär-Nameserver (ghostnode dns sekundaer …, Knot): 53 udp+tcp bleibt offen bzw. wird mitgesetzt – nie entfernt (ufw-Regel ohne gn-fw-Markierung, fw_apply fasst sie nicht an)
    if declare -F dns_installed >/dev/null && dns_installed; then ufw allow 53 comment 'DNS (Knot)' >/dev/null 2>&1 || warn "ufw: DNS-Port 53 nicht freigegeben – ufw allow 53"; fi
    ufw default allow outgoing >/dev/null 2>&1 || true
    ufw default deny incoming >/dev/null 2>&1 || warn "ufw: Standard „eingehend sperren“ nicht gesetzt"
    if [ "$was" = 0 ]; then ufw --force enable >/dev/null 2>&1 || warn "ufw ließ sich nicht einschalten (Container?) – auf dem Server: ufw status"; fi
    if command -v docker >/dev/null 2>&1; then setup_docker_fw || true; fi   # DOCKER-USER: von außen nur freigegebene Container-Ports (+ GN-FW), wie auf Node 1
    wng_fw_games
    fw_lock warten || die "Firewall: ein anderer Lauf hängt (Sperre $FW_LOCK)."
    if fw_apply; then ok "Firewall: SSH ${ssh[*]}, Wings-API $WNG_API, SFTP $WNG_SFTP, Spiele $WNG_PORTS (tcp+udp); Port 80 nur für ACME"
    else warn "Firewall: nicht alles ließ sich anwenden – Details: ghostnode firewall status"; fi
    wng_ufw_active && ok "ufw aktiv" || warn "ufw ist aus – Regeln sind vorbereitet, einschalten: ufw enable"
}

# ---------------------------------------------------------------- TLS (Let's Encrypt, standalone)
wng_hook_text() {   # wng_hook_text pre|post|deploy → Text des Hooks (sh)
    case "$1" in
        pre) cat <<'EOF'
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode wings) – Port 80 nur für die Verlängerung öffnen (eigene ufw-Regel, Merker)
M=/var/lib/ghostnode/wings-acme.opened
command -v ufw >/dev/null 2>&1 || exit 0
ufw status 2>/dev/null | grep '^Status: active' >/dev/null || exit 0
ufw status 2>/dev/null | grep -E '^80/tcp +ALLOW' >/dev/null && exit 0
ufw allow 80/tcp comment 'gn-wings-acme' >/dev/null 2>&1 && { mkdir -p /var/lib/ghostnode; : > "$M"; }
exit 0
EOF
        ;;
        post) cat <<'EOF'
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode wings) – Port 80 wieder schließen, aber nur die Regel, die der pre-Hook selbst geöffnet hat
M=/var/lib/ghostnode/wings-acme.opened
[ -e "$M" ] || exit 0
ufw delete allow 80/tcp >/dev/null 2>&1 && rm -f "$M"
exit 0
EOF
        ;;
        deploy) cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode wings) – Wings liest das Zertifikat beim Start: nach der Verlängerung neu starten (Spielserver laufen weiter)
[ "\$RENEWED_LINEAGE" = "$WNG_LE_LIVE/$WNG_FQDN" ] || exit 0
(systemctl try-restart pelican-wings || true) >/dev/null 2>&1
exit 0
EOF
        ;;
    esac
}
wng_tls_hooks() {
    local k
    for k in pre post deploy; do
        install -d -m 0755 "$WNG_HOOK_DIR/$k"
        wng_hook_text "$k" > "$WNG_HOOK_DIR/$k/ghostnode-wings.sh.tmp" && chmod 755 "$WNG_HOOK_DIR/$k/ghostnode-wings.sh.tmp" && mv -f "$WNG_HOOK_DIR/$k/ghostnode-wings.sh.tmp" "$WNG_HOOK_DIR/$k/ghostnode-wings.sh"
    done
}
wng_acme_open() {   # Port 80 in ufw nur öffnen, wenn ufw an ist und die Regel noch nicht existiert – Merker, damit „zu“ nur die eigene Regel entfernt
    command -v ufw >/dev/null 2>&1 && wng_ufw_active || return 0
    wng_ufw_port80 && return 0
    ufw allow 80/tcp comment 'gn-wings-acme' >/dev/null 2>&1 && { mkdir -p "$(dirname "$WNG_ACME_MARK")"; : > "$WNG_ACME_MARK"; }
    return 0
}
wng_acme_close() {
    [ -e "$WNG_ACME_MARK" ] || return 0
    if ufw delete allow 80/tcp >/dev/null 2>&1; then rm -f "$WNG_ACME_MARK"; else warn "Port 80 ließ sich nicht schließen – ufw delete allow 80/tcp"; fi
    return 0
}
wng_tls() {   # Zertifikat für den FQDN (Name = FQDN, so erwartet es Wings: /etc/letsencrypt/live/<fqdn>/); Hooks für Verlängerung + Wings-Neustart
    step "Zertifikat (Let's Encrypt) für $WNG_FQDN"
    wng_acme_close   # Rest einer unterbrochenen Ausstellung zuerst aufräumen
    if wng_cert_ok; then ok "Zertifikat vorhanden"; wng_tls_hooks; wng_tls_timer; return 0; fi
    if [ "$NO_TLS" = 1 ]; then warn "--no-tls: kein Zertifikat – später: ghostnode wings tls"; return 0; fi
    [ -n "${WNG_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt – später: ghostnode wings tls --email=ADRESSE"; return 0; }
    if ! dns_ok "$WNG_FQDN"; then warn "$WNG_FQDN zeigt (noch) nicht auf diesen Server ($(public_ip)) – DNS-Eintrag (A/AAAA) anlegen, prüfen (getent hosts $WNG_FQDN), dann: ghostnode wings tls"; return 0; fi
    local who; who=$(port_owner 80)
    if [ -n "$who" ]; then warn "Port 80 ist von „$who“ belegt – Zertifikat nicht geholt (frei machen, dann ghostnode wings tls)"; return 0; fi
    command -v certbot >/dev/null 2>&1 || apt-get install -y -qq certbot >/dev/null || { warn "certbot ließ sich nicht installieren"; return 0; }
    local out rc=0
    wng_acme_open
    out=$(certbot certonly --standalone --preferred-challenges http --non-interactive --agree-tos -m "$WNG_EMAIL" --keep-until-expiring --cert-name "$WNG_FQDN" -d "$WNG_FQDN" 2>&1) || rc=$?
    wng_acme_close
    if [ "$rc" != 0 ]; then echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $WNG_FQDN nicht erhalten – DNS und Port 80 von außen erreichbar? Später: ghostnode wings tls"; return 0; fi
    wng_tls_hooks; wng_tls_timer
    ok "Zertifikat für $WNG_FQDN (Verlängerung automatisch, Port 80 nur währenddessen, Wings-Neustart per Hook)"
    WNG_RESTART=1
}
wng_tls_timer() {   # Verlängerung läuft automatisch? (certbot.timer bzw. cron.d aus dem Paket)
    if [ "$HAS_SYSTEMD" = 1 ] && systemctl is-enabled certbot.timer >/dev/null 2>&1; then return 0; fi
    [ -f /etc/cron.d/certbot ] && return 0
    warn "Automatische Verlängerung (certbot.timer) nicht gefunden – systemctl enable --now certbot.timer"
}

# ---------------------------------------------------------------- Konfiguration aus dem Panel
wng_yaml_check() {   # wng_yaml_check FQDN PANEL < DATEI → „OK API SFTP“ oder „ERR Grund“ (Rückgabe 1). Gibt NIE Werte aus (Token), nur Zeilennummern und Feldnamen.
    # Kleiner, strenger Leser für die einfache Block-YAML des Panels (Schlüssel: Wert, Listen, Unterabschnitte) – ohne PyYAML, ohne etwas auszuführen.
    local py
    IFS= read -r -d '' py <<'PY' || true
import re, sys
fqdn, panel = sys.argv[1], sys.argv[2]
def err(m):
    print("ERR " + m)
    sys.exit(1)
raw = sys.stdin.buffer.read(65537)
if len(raw) > 65536:
    err("Datei größer als 64 KiB")
try:
    text = raw.decode("utf-8")
except UnicodeDecodeError:
    err("keine gültige UTF-8-Datei")
if "\r" in text:
    err("Windows-Zeilenenden (CRLF) – bitte als Text mit LF einfügen")
if "\t" in text:
    err("Tabulatoren – YAML erlaubt nur Leerzeichen zum Einrücken")
if re.search(r"[\x00-\x08\x0b-\x1f\x7f]", text):
    err("enthält Steuerzeichen")
KEY = re.compile(r"^([A-Za-z0-9_.-]+):(?: +(.*))?$")
SQ, DQ = "'", '"'
def scalar_ok(v):
    if v[0] == SQ:
        return re.fullmatch(r"'(?:[^']|'')*'", v) is not None
    if v[0] == DQ:
        return re.fullmatch(r'"(?:[^"\\]|\\.)*"', v) is not None
    if v[0] in "|>":
        return False
    if v[0] in "[{":
        close = {"[": "]", "{": "}"}[v[0]]
        return v[-1] == close and v.count(v[0]) == v.count(close)
    return True
def unq(v):
    if v[0] == SQ:
        return v[1:-1].replace("''", "'")
    if v[0] == DQ:
        return v[1:-1]
    return v.split(" #")[0].strip()
data, stack, last_scalar, seen = {}, [], None, False
for n, line in enumerate(text.split("\n"), 1):
    if not line.strip() or line.lstrip().startswith("#"):
        continue
    ind = len(line) - len(line.lstrip(" "))
    body = line.strip()
    if body == "-" or body.startswith("- "):
        if not seen:
            err("Zeile %d: Liste ohne Schlüssel" % n)
        continue
    m = KEY.match(body)
    if not m:
        err("Zeile %d: kein gültiges 'Schlüssel: Wert' (kaputte YAML?)" % n)
    if last_scalar is not None and ind > last_scalar:
        err("Zeile %d: unerwartet eingerückt" % n)
    while stack and stack[-1][0] >= ind:
        stack.pop()
    seen = True
    key, val = m.group(1), m.group(2)
    path = tuple(k for _, k in stack) + (key,)
    if val is None or val.strip() == "":
        stack.append((ind, key))
        last_scalar = None
        data[path] = None
    else:
        val = val.strip()
        if not scalar_ok(val):
            err("Zeile %d: Wert nicht gültig (Anführungszeichen/Klammern?)" % n)
        data[path] = unq(val)
        last_scalar = ind
for need in ("uuid", "token_id", "token", "remote"):
    if not data.get((need,)):
        err("Feld '%s' fehlt oder ist leer – Konfiguration vollständig aus dem Panel kopieren" % need)
if not re.fullmatch(r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}", data[("uuid",)]):
    err("Feld 'uuid' ist keine UUID")
if not re.fullmatch(r"[A-Za-z0-9]{8,64}", data[("token_id",)]):
    err("Feld 'token_id' hat ein unerwartetes Format")
if not re.fullmatch(r"[A-Za-z0-9_.+/=-]{32,256}", data[("token",)]):
    err("Feld 'token' hat ein unerwartetes Format")
def norm(u):
    u = u.strip().lower().rstrip("/")
    m = re.fullmatch(r"https://([a-z0-9.-]+)(?::([0-9]{1,5}))?", u)
    if not m:
        return None
    p = int(m.group(2)) if m.group(2) else None
    if p == 443:
        p = None
    return "https://" + m.group(1) + (":%d" % p if p else "")
rem = norm(data[("remote",)])
if rem is None:
    err("Feld 'remote' ist keine HTTPS-Adresse des Panels")
if rem != panel:
    err("Feld 'remote' zeigt auf %s, erwartet wird das Panel %s – falsches Panel oder falsche Konfiguration (ghostnode wings status zeigt das erwartete Panel)" % (rem, panel))
if (data.get(("api", "ssl", "enabled")) or "").lower() != "true":
    err("api.ssl.enabled muss true sein (Wings läuft hier nur mit TLS) – im Panel den Knoten mit HTTPS (SSL) anlegen")
base = "/etc/letsencrypt/live/" + fqdn + "/"
if data.get(("api", "ssl", "cert")) != base + "fullchain.pem" or data.get(("api", "ssl", "key")) != base + "privkey.pem":
    err("api.ssl.cert/key müssen auf " + base + "fullchain.pem bzw. privkey.pem zeigen – im Panel muss der FQDN des Knotens " + fqdn + " lauten")
def port(path, dflt):
    v = data.get(path)
    if v is None:
        return dflt
    if not re.fullmatch(r"[0-9]{1,5}", v) or not 1 <= int(v) <= 65535:
        err("%s ist keine gültige Portnummer" % ".".join(path))
    return int(v)
api = port(("api", "port"), 8080)
sftp = port(("system", "sftp", "bind_port"), 2022)
if api == sftp:
    err("api.port und system.sftp.bind_port dürfen nicht gleich sein")
print("OK %d %d" % (api, sftp))
PY
    python3 -I -c "$py" "$1" "$2"
}
wng_config() {   # ghostnode wings config [--datei=PFAD]  (sonst stdin; nie als Argument)
    wng_installed || die "Kein Wings-Knoten – zuerst: ghostnode install --rolle=wings --fqdn=…"
    [ -n "$WNG_FQDN" ] && [ -n "$WNG_PANEL" ] || die "wings.conf unvollständig (FQDN/Panel) – ghostnode install --rolle=wings --fqdn=… erneut"
    install -d -m 0755 "$(dirname "$WNG_YML")"
    local tmp res api sftp old
    tmp=$(mktemp "$(dirname "$WNG_YML")/.config.yml.XXXXXX") || die "Temporäre Datei nicht anlegbar."
    if [ -n "$WNG_O_FILE" ]; then
        [ -f "$WNG_O_FILE" ] && [ ! -L "$WNG_O_FILE" ] && [ -r "$WNG_O_FILE" ] || { rm -f "$tmp"; die "Datei nicht lesbar oder kein normaler Text: $WNG_O_FILE"; }
        head -c 65537 -- "$WNG_O_FILE" > "$tmp"
    elif [ -t 0 ]; then
        old=$(stty -g 2>/dev/null) || old=''
        [ -n "$old" ] && stty -echo 2>/dev/null
        echo "  Konfiguration jetzt einfügen (Panel → Knoten → Konfiguration), danach Enter und Strg+D. Die Eingabe wird nicht angezeigt." >&2
        head -c 65537 > "$tmp" || true
        [ -n "$old" ] && stty "$old" 2>/dev/null
        echo >&2
    else
        head -c 65537 > "$tmp"
    fi
    [ -s "$tmp" ] || { rm -f "$tmp"; die "Keine Konfiguration erhalten (leere Eingabe) – nichts verändert."; }
    if ! res=$(wng_yaml_check "$WNG_FQDN" "$WNG_PANEL" < "$tmp"); then rm -f "$tmp"; die "Konfiguration abgelehnt: ${res#ERR } – nichts verändert."; fi
    read -r _ api sftp <<<"$res"
    [[ "$api" =~ ^[0-9]+$ && "$sftp" =~ ^[0-9]+$ ]] || { rm -f "$tmp"; die "Konfiguration abgelehnt (Ports) – nichts verändert."; }
    if [ -f "$WNG_YML" ] && ! cmp -s "$tmp" "$WNG_YML"; then
        old="$WNG_YML.alt-$(date +%Y%m%d-%H%M%S)"; ( umask 077; cp -p "$WNG_YML" "$old" ) && chmod 600 "$old" && ok "Alte Konfiguration gesichert: $old"
    fi
    chmod 600 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$WNG_YML"
    ok "Wings-Konfiguration geprüft und geschrieben ($WNG_YML, 0600; Panel $WNG_PANEL, API $api, SFTP $sftp) – Token nicht angezeigt"
    if [ "$api" != "$WNG_API" ] || [ "$sftp" != "$WNG_SFTP" ]; then
        WNG_API=$api; WNG_SFTP=$sftp; PEL_WINGS_API=$api; PEL_WINGS_SFTP=$sftp; wng_save
        warn "Ports der Konfiguration (API $api, SFTP $sftp) weichen vom bisherigen ab – Firewall wird angepasst; alte Regeln ggf. mit ufw delete entfernen"
        wng_firewall
    fi
    WNG_RESTART=1; wng_service_apply
    wng_health_check
}
wng_log_line() {   # letzte Fehlerzeile von Wings aus dem Journal – Token/Schlüssel/lange Werte unkenntlich (nie ins Terminal)
    { journalctl -u pelican-wings -n 40 --no-pager -o cat 2>/dev/null || true; } | { grep -iE 'error|fatal|panic|fail|http/[0-9]|40[0-9]|50[0-9]' || true; } | tail -n 1 \
        | sed -E "s/(token[_a-z]*[\"']?[=: ]+[\"']?)[A-Za-z0-9_.+\/=-]{4,}/\1•••/Ig; s/[A-Za-z0-9_.+\/=-]{24,}/•••/g" | cut -c1-300
}
wng_health_check() {   # nach „wings config“: ~10 s warten, ob pelican-wings läuft; sonst die letzte Fehlerzeile zeigen (bei HTTP/404 mit Hinweis auf Knoten-ID/Token)
    [ "$HAS_SYSTEMD" = 1 ] && [ -f "$WNG_YML" ] && wng_cert_ok || return 0
    sleep "${WNG_CHECK_WAIT:-10}"
    if systemctl is-active --quiet pelican-wings 2>/dev/null; then ok "Wings läuft nach dem Neustart (Dienst aktiv)"; return 0; fi
    local l; l=$(wng_log_line)
    warn "Wings läuft nach dem Neustart nicht${l:+ – letzte Fehlerzeile: $l}"
    if grep -qiE 'http/404|404 not found|status code[^0-9]*404|\b404\b' <<<"$l"; then
        warn "token_id/uuid passen nicht zum Knoten im Panel – Konfiguration frisch aus dem Panel kopieren (Panel → Knoten → Konfiguration) und erneut: ghostnode wings config"
    fi
    return 0
}

# ---------------------------------------------------------------- Backup
wng_backup_hook() {   # backup.d/wings.sh: Wings-Konfiguration (mit Token) ins Server-Backup – die Spielserver-Daten gehören NICHT dazu
    install -d -m 0750 "$CONF_DIR/backup.d"
    cat > "$CONF_DIR/backup.d/wings.sh" <<'EOF'
# erzeugt von ghostnode-root.sh (Wings-Knoten) – Teil von ghostnode-backup ($W = Arbeitsordner). Spielserver (Volumes, Panel-Backups) sichert das Panel selbst.
if [ -d /etc/pelican ]; then
    tar -czf "$W/wings-konfig.tar.gz" -C /etc pelican || { echo "Wings-Konfiguration: Backup fehlgeschlagen" >&2; WNG_BACKUP_FEHLER=1; }
fi
EOF
    chmod 640 "$CONF_DIR/backup.d/wings.sh"
}
wng_backup_setup() {
    step "Backups (Einstellungen + Wings-Konfiguration, verschlüsselt)"
    install -d -m 0700 "$WNG_BACKUP_DIR"   # Wings legt Server-Backups hier ab (Vorgabe backup_directory); nur root
    command -v age >/dev/null 2>&1 || install_quiet age || warn "Paket „age“ fehlt – Backups bleiben unverschlüsselt."
    ensure_backup_recipient
    wng_backup_hook
    gn_libexec_install ghostnode-backup.sh /usr/local/sbin/ghostnode-backup 0700 CONF_DIR="$CONF_DIR" WEB_DIR="" DB_ENGINE="sqlite" DB_NAME="" \
        APP_USER="root" BACKUP_RECIPIENTS="$BACKUP_RECIPIENTS" BACKUP_CONF="$BACKUP_CONF" WANT_WEB="" CLOUD_BACKUP_HOOK="$(cloud_backup_hook)"
    gn_libexec_install ghostnode-run.sh /usr/local/sbin/ghostnode-run 0755
    install -d -m 0750 /var/lib/ghostnode
    {
        echo "# erzeugt von ghostnode-root.sh (Wings-Knoten) – Übersicht: $(readlink -f "$0") crons"; echo "SHELL=/bin/sh"; echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
        echo "$(bk_cron_spec) root ghostnode-run backup /usr/local/sbin/ghostnode-backup"
    } > /etc/cron.d/ghostnode.tmp && chmod 644 /etc/cron.d/ghostnode.tmp && mv -f /etc/cron.d/ghostnode.tmp /etc/cron.d/ghostnode
    printf '/var/log/ghostnode-cron.log {\n    weekly\n    rotate 8\n    compress\n    missingok\n    notifempty\n}\n' > /etc/logrotate.d/ghostnode-cron
    svc enable cron
    ok "Backup täglich $(bk_conf_load; echo "$BACKUP_TIME") nach /var/backups/ghostnode ($(bk_conf_load; if [ "$BACKUP_LOCAL_NEWEST" = 1 ]; then echo "lokal nur das neueste"; else echo "$BACKUP_KEEP_DAYS Tage"; fi)): /etc/ghostnode + /etc/pelican (Konfiguration)"
    ok "Spielserver-Backups: Wings lokal in $WNG_BACKUP_DIR (Panel → Server → Backups, Grenze je Server dort setzen) – nicht im Server-Backup"
}

# ---------------------------------------------------------------- Ablauf
wng_run() {   # alle Schritte, idempotent (install und update)
    wng_base
    step "Docker + Wings $PEL_WINGS_VERSION"
    wng_docker
    wng_wings_bin
    wng_firewall
    wng_tls
    wng_backup_setup
    wng_dns_update
    wng_save
    wng_service_apply
}
wng_dns_update() {   # ein auf diesem Knoten eingerichteter DNS-Sekundär (ns2, Knot) wird mitgepflegt – nie als Fremdkörper behandelt, nie neu eingerichtet
    declare -F dns_installed >/dev/null && dns_installed || return 0
    step "DNS-Sekundär (Knot) mitpflegen"
    ( dns_update ) || warn "DNS (Knot): Einstellungen nicht aktualisiert – Details: ghostnode dns status"
}
wng_check_dns() {
    declare -F dns_installed >/dev/null && dns_installed || return 0
    is_active knot && ok "DNS-Sekundär (Knot) läuft" || fail "DNS-Sekundär (Knot) läuft nicht (journalctl -u knot; ghostnode dns status)"
    if command -v ufw >/dev/null 2>&1 && wng_ufw_active; then wng_ufw_has 53 && ok "DNS: Port 53 (udp+tcp) in ufw offen" || fail "DNS: Port 53 in ufw nicht offen – ghostnode wings firewall"; fi
}
wng_install() {   # ghostnode install --rolle=wings --fqdn=… [--panel=…] [--ports=…] [--email=…]
    wng_opts
    [ ! -f "$CONF" ] || die "Auf diesem Server ist GhostNode (Webseite/Panel) schon eingerichtet – die Rolle „wings“ ist nur für einen reinen Gameserver-Knoten ohne Webseite. Wings neben dem Panel: ghostnode pelican install."
    if declare -F pel_installed >/dev/null && pel_installed; then die "Hier läuft das Panel (Pelican) – Wings gehört dort zu „ghostnode pelican install“."; fi
    [ "$PTERO" = 0 ] || die "Pterodactyl erkannt – dieser Server wird nicht umgebaut (Umstieg: ghostnode pelican install zeigt die Schritte)."
    [ "$HAS_SYSTEMD" = 1 ] || warn "Ohne systemd (Container?) laufen Wings und Zeit-Sync nicht als Dienst – nur zum Testen."
    local virt; virt=$(systemd-detect-virt 2>/dev/null || true)
    case "$virt" in openvz|lxc|lxc-libvirt) warn "Virtualisierung „$virt“: Wings (Docker) läuft dort meist nicht." ;; esac
    wng_load
    # Eingaben zuerst prüfen – ändert nichts, solange etwas nicht stimmt
    local fqdn panel ports
    fqdn=${WNG_O_FQDN:-$WNG_FQDN}; fqdn=${fqdn,,}
    [ -n "$fqdn" ] || die "Aufruf: ghostnode install --rolle=wings --fqdn=node2.<domain> [--panel=https://panel.<domain>] [--ports=25565-25600,27015-27030] [--email=ADRESSE]"
    wng_fqdn_ok "$fqdn" || die "FQDN ungültig: ${fqdn:0:80} (z. B. node2.example.org)"
    panel=${WNG_O_PANEL:-${WNG_PANEL:-$(wng_panel_default "$fqdn")}}
    panel=$(wng_panel_norm "$panel") || die "Panel-Adresse ungültig: ${panel:0:80} (nur https://host[:port], ohne Pfad)"
    ports=${WNG_O_PORTS:-$WNG_PORTS}
    ports=$(wng_ports_norm "$ports") || die "Spiel-Ports ungültig: ${ports:0:80} – nichts verändert."
    [ -z "$WNG_O_EMAIL" ] || WNG_EMAIL=$WNG_O_EMAIL
    [[ -z "${WNG_EMAIL:-}" || "$WNG_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "E-Mail-Adresse ungültig."
    ask WNG_EMAIL "E-Mail für Let's Encrypt (Ablauf-Warnungen)" ""
    if [ -n "${WNG_FQDN:-}" ] && [ "$WNG_FQDN" != "$fqdn" ]; then die "Dieser Knoten ist schon für $WNG_FQDN eingerichtet – ein anderer FQDN braucht einen neuen Server (Zertifikat, Panel-Knoten)."; fi
    WNG_FQDN=$fqdn; WNG_PANEL=$panel; WNG_PORTS=$ports
    zs_start install
    wng_save   # ab hier gilt der Server als Wings-Knoten (Wiederholung setzt fort)
    ok "Wings-Knoten $WNG_FQDN · Panel $WNG_PANEL · Spiel-Ports $WNG_PORTS"
    wng_run
    install_cli
    zs_ok
    wng_next_steps
    wng_check_all || return 1
}
wng_next_steps() {
    [ -f "$WNG_YML" ] && return 0
    echo
    echo "  ${c_b}Nächste Schritte:${c_0}"
    echo "   1. Panel ($WNG_PANEL) → Admin → Knoten → Neu: FQDN $WNG_FQDN, SSL/HTTPS an, Wings-Port $WNG_API, SFTP-Port $WNG_SFTP, Grenzen für diesen Server (RAM/Platte/CPU)."
    echo "   2. Panel → Knoten → Konfiguration: den Text kopieren, hier: ghostnode wings config   (einfügen, Enter, Strg+D – der Token wird nicht angezeigt)."
    echo "   3. Panel → Knoten → Zuweisungen: IP dieses Servers mit den Spiel-Ports ($WNG_PORTS) anlegen."
}
wng_update() {   # ghostnode update auf einem Wings-Knoten: Script (signiert/von Hand wie sonst), dann Wings auf den festen Stand
    wng_installed || die "Kein Wings-Knoten – zuerst: ghostnode install --rolle=wings --fqdn=…"
    [ -n "${GN_UNSIGNED_WHY:-}" ] && [ -z "${GN_SELF_UPDATED:-}" ] && warn "$GN_UNSIGNED_WHY"
    zs_start update
    self_update update
    wng_load
    if [ "${WNG_WINGS_INSTALLED:-}" != "$PEL_WINGS_VERSION" ] && [ -x /usr/local/sbin/ghostnode-backup ]; then
        local brc=0; run_backup || brc=$?
        case $brc in
            0) ok "Backup vor dem Wings-Update" ;;
            3) warn "Backup gespeichert – nur die SQLite-Kopie fehlt (hier ohne Bedeutung). Wings-Update läuft weiter." ;;
            *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2; die "Backup fehlgeschlagen (Code $brc, Grund oben) – Wings-Update abgebrochen (nichts verändert)." ;;
        esac
    fi
    wng_run
    install_cli
    zs_ok
    wng_check_all || return 1
}

# ---------------------------------------------------------------- Prüfung + Status
wng_cert_days() {   # Tage bis zum Ablauf (leer, wenn nicht lesbar)
    local f="$WNG_LE_LIVE/$WNG_FQDN/fullchain.pem" end now
    [ -s "$f" ] || return 0
    end=$(openssl x509 -enddate -noout -in "$f" 2>/dev/null | cut -d= -f2) || return 0
    end=$(date -d "$end" +%s 2>/dev/null) || return 0
    now=$(date +%s); echo $(( (end - now) / 86400 ))
}
wng_check_all() {   # ghostnode check auf dem Wings-Knoten → Rückgabe = Anzahl Fehler
    step "Prüfung (Wings-Knoten $WNG_FQDN)"
    FAILS=0
    local d c p o ssh free total pct up
    if declare -F zs_hinweis >/dev/null; then zs_hinweis; fi
    # Wings
    if [ ! -f "$WNG_YML" ]; then warn "Wings wartet auf die Konfiguration (/etc/pelican/config.yml) – Panel → Knoten → Konfiguration, dann: ghostnode wings config"
    elif is_active pelican-wings; then ok "Wings läuft (API $WNG_API, SFTP $WNG_SFTP)"
        [ -n "$(port_owner "$WNG_API")" ] && ok "Wings-API lauscht auf $WNG_API" || fail "Wings läuft, aber nichts lauscht auf $WNG_API (journalctl -u pelican-wings)"
    else fail "Wings läuft nicht (journalctl -u pelican-wings -n 50)"; fi
    [ "$(stat -c %a "$WNG_YML" 2>/dev/null || echo 600)" = 600 ] && ok "Wings-Konfiguration nur für root lesbar" || fail "Wings-Konfiguration hat falsche Rechte – chmod 600 $WNG_YML"
    # Panel
    c=$(curl --noproxy '*' -s -m 10 -o /dev/null -w '%{http_code}' "$WNG_PANEL/" 2>/dev/null) || true; c=${c:-000}
    if [ "$c" = 000 ]; then fail "Panel $WNG_PANEL nicht erreichbar (DNS, Netz, Zertifikat?)"; else ok "Panel $WNG_PANEL erreichbar (HTTP $c)"; fi
    # Zertifikat
    d=$(wng_cert_days)
    if [ -z "$d" ]; then warn "Kein Zertifikat für $WNG_FQDN – ghostnode wings tls"
    elif [ "$d" -lt 0 ]; then fail "Zertifikat für $WNG_FQDN ist abgelaufen – ghostnode wings tls (Verlängerung prüfen: certbot renew --dry-run)"
    elif [ "$d" -lt 14 ]; then warn "Zertifikat für $WNG_FQDN läuft in $d Tagen ab – Verlängerung prüfen: certbot renew --dry-run"
    else ok "Zertifikat für $WNG_FQDN gültig, noch $d Tage"; fi
    if [ -x "$WNG_HOOK_DIR/deploy/ghostnode-wings.sh" ] && [ -x "$WNG_HOOK_DIR/pre/ghostnode-wings.sh" ] && [ -x "$WNG_HOOK_DIR/post/ghostnode-wings.sh" ]; then ok "Verlängerungs-Hooks vorhanden (Port 80 nur währenddessen, Wings-Neustart)"
    else warn "Verlängerungs-Hooks fehlen – ghostnode wings tls"; fi
    # Firewall
    if command -v ufw >/dev/null 2>&1 && wng_ufw_active; then ok "ufw aktiv"
        o=$(wng_ufw_out status verbose); grep -qi '^Default: deny (incoming)' <<<"$o" && ok "eingehend standardmäßig gesperrt" || fail "ufw sperrt eingehend nicht standardmäßig – ghostnode wings firewall"
        ssh=$(wng_ssh_ports | paste -sd' ' -)
        for p in $ssh; do wng_ufw_has "$p/tcp" && ok "SSH-Port $p freigegeben" || fail "SSH-Port $p NICHT in ufw freigegeben – Aussperr-Gefahr: ufw allow $p/tcp"; done
        wng_ufw_has "$WNG_API/tcp" && wng_ufw_has "$WNG_SFTP/tcp" && ok "Wings-API $WNG_API und SFTP $WNG_SFTP freigegeben" || fail "Wings-Ports in ufw fehlen – ghostnode wings firewall"
        if [ -e "$WNG_ACME_MARK" ]; then warn "Port 80 ist noch für ACME geöffnet (Lauf unterbrochen?) – ghostnode wings tls schließt ihn"
        elif wng_ufw_port80; then warn "Port 80 ist dauerhaft offen – nur für die Zertifikat-Ausstellung nötig (ufw delete allow 80/tcp)"; fi
    else fail "ufw ist nicht aktiv – ghostnode wings firewall"; fi
    wng_check_dns
    # Docker
    if is_active docker; then ok "Docker läuft"
        if [ -f "$GN_DOCKER_DAEMON" ] && grep -q '"default-address-pools"' "$GN_DOCKER_DAEMON"; then ok "Docker-Adressbereich gesetzt ($GN_DOCKER_DAEMON)"; else warn "Docker-Adressbereich (default-address-pools) fehlt – ghostnode update"; fi
        if iptables -n -L DOCKER-USER >/dev/null 2>&1; then o=$(iptables -S DOCKER-USER 2>/dev/null || true); grep -q -- "-j $FW_CHAIN" <<<"$o" && ok "Container-Ports hinter der Firewall (DOCKER-USER → $FW_CHAIN)" || fail "DOCKER-USER springt nicht in $FW_CHAIN – ghostnode wings firewall"; fi
    else fail "Docker läuft nicht (systemctl status docker)"; fi
    # Speicher
    free=$(df -Pm /var/lib/pelican 2>/dev/null | awk 'NR == 2 {print $4}'); total=$(df -Pm /var/lib/pelican 2>/dev/null | awk 'NR == 2 {print $2}')
    if [[ "${free:-}" =~ ^[0-9]+$ && "${total:-}" =~ ^[0-9]+$ && "$total" -gt 0 ]]; then
        pct=$(( free * 100 / total ))
        if [ "$free" -lt 2048 ]; then fail "Nur noch $((free / 1024)) GiB frei (/var/lib/pelican) – Spielserver und Backups löschen"
        elif [ "$pct" -lt 10 ] || [ "$free" -lt 10240 ]; then warn "Wenig freier Platz: $((free / 1024)) GiB ($pct %) in /var/lib/pelican – Backups je Server begrenzen"
        else ok "Freier Platz: $((free / 1024)) GiB ($pct %)"; fi
    else warn "Freier Platz nicht lesbar (/var/lib/pelican)"; fi
    # Grundsystem
    wng_swap_check
    wng_ssh_audit
    if [ "$HAS_SYSTEMD" = 1 ]; then
        [ "$(timedatectl show -p NTPSynchronized --value 2>/dev/null || echo no)" = yes ] && ok "Uhrzeit synchron" || warn "Uhrzeit nicht synchron (timedatectl status) – Zertifikate und Panel-Tokens brauchen die richtige Zeit"
    fi
    if [ -f "$WNG_UPGRADES_DROPIN" ] && wng_pkg_has unattended-upgrades; then ok "Sicherheitsupdates automatisch"; else warn "Automatische Sicherheitsupdates nicht eingerichtet – ghostnode update"; fi
    [ -e /var/run/reboot-required ] && warn "Neustart nötig (Kernel/Bibliotheken aktualisiert) – in einer ruhigen Zeit: Spielserver im Panel stoppen, dann reboot"
    [ -f /etc/cron.d/ghostnode ] && ok "Backup eingerichtet (täglich)" || warn "Backup-Cron fehlt – ghostnode update"
    up=$(find /var/backups/ghostnode -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -mtime -3 2>/dev/null | head -1 || true)
    [ -n "$up" ] && ok "Letztes Backup: ${up##*/}" || warn "Kein Backup der letzten 3 Tage – ghostnode backup"
    echo
    if [ "$FAILS" = 0 ]; then echo "${c_ok}${c_b}✔ Alles in Ordnung.${c_0}"; else echo "${c_err}${c_b}✖ $FAILS Prüfung(en) fehlgeschlagen.${c_0}"; fi
    return "$FAILS"
}
wng_status() {
    if ! wng_installed; then echo "Wings-Knoten: nicht eingerichtet – ghostnode install --rolle=wings --fqdn=node2.<domain> [--panel=https://panel.<domain>]"; return 0; fi
    wng_load
    local d; d=$(wng_cert_days)
    echo "${c_b}Wings-Knoten${c_0}  $WNG_FQDN"
    echo "  Panel:        $WNG_PANEL (erwartet in der Konfiguration: remote)"
    echo "  Wings:        ${WNG_WINGS_INSTALLED:-?} (fest: $PEL_WINGS_VERSION) · API $WNG_API · SFTP $WNG_SFTP · Konfiguration $([ -f "$WNG_YML" ] && echo vorhanden || echo 'fehlt – ghostnode wings config')"
    echo "  Spiel-Ports:  $WNG_PORTS (tcp+udp) · ändern: ghostnode wings firewall --ports=…"
    echo "  Zertifikat:   $([ -n "$d" ] && echo "noch $d Tage" || echo 'keins – ghostnode wings tls') · Let's-Encrypt-E-Mail: ${WNG_EMAIL:-–}"
    local u; for u in pelican-wings docker; do printf '  %-18s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
}
wng_svc() {   # start|stop|restart – Wings-Dienst (Spielserver-Container laufen weiter, nur Panel/Konsole/SFTP sind weg)
    [ "$HAS_SYSTEMD" = 1 ] || die "Ohne systemd nicht möglich."
    case "$1" in
        start) [ -f "$WNG_YML" ] || die "Keine Wings-Konfiguration – zuerst: ghostnode wings config"; wng_cert_ok || die "Kein Zertifikat – zuerst: ghostnode wings tls"
               systemctl start pelican-wings || die "Wings startet nicht – journalctl -u pelican-wings -n 50"; ok "Wings gestartet" ;;
        stop) systemctl stop pelican-wings; ok "Wings angehalten – Spielserver-Container laufen weiter, aber das Panel erreicht sie nicht (Wartung: Spielserver vorher im Panel stoppen)" ;;
        restart) [ -f "$WNG_YML" ] || die "Keine Wings-Konfiguration – zuerst: ghostnode wings config"; systemctl restart pelican-wings || die "Wings startet nicht – journalctl -u pelican-wings -n 50"; ok "Wings neu gestartet (Spielserver laufen weiter)" ;;
    esac
}
wng_remove() {   # Wings-Dienst und -Programm entfernen; Konfiguration, Spielserver-Daten, Docker, Zertifikat bleiben (selbst entscheiden)
    if [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        local a; read -r -p "  Wings-Knoten entfernen? Der Wings-Dienst wird gelöscht (Spielserver-Daten bleiben). Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Wings-Knoten entfernen"
    [ -x /usr/local/sbin/ghostnode-backup ] && { run_backup && ok "Backup vorher" || warn "Backup fehlgeschlagen – weiter, nichts Wichtiges wird gelöscht."; }
    systemctl disable --now pelican-wings >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/pelican-wings.service "$PEL_WINGS_BIN" "$CONF_DIR/backup.d/wings.sh" "$WNG_HOOK_DIR"/{pre,post,deploy}/ghostnode-wings.sh
    [ "$HAS_SYSTEMD" = 1 ] && systemctl daemon-reload
    wng_acme_close
    fw_rules_read | awk -v c="$WNG_GAME_COMMENT" '!($4 == "manual" && index($0, c))' | fw_rules_write
    fw_lock warten && fw_apply || true
    mv "$WNG_CONF" "$WNG_CONF.entfernt"
    ok "Entfernt. Behalten (bitte selbst entscheiden): /etc/pelican (Konfiguration), /var/lib/pelican (Spielserver + Backups), Docker, Zertifikat $WNG_FQDN, ufw-Regeln für SSH/Wings-API/SFTP."
}
cmd_wings() {   # ghostnode wings [status|update|config|tls|firewall|backup|check|start|stop|restart|logs|remove]
    local sub=${ARGS[0]:-status}
    case "$sub" in status|'') wng_status; return 0 ;; esac
    wng_installed || die "Dieser Server ist kein Wings-Knoten – einrichten: ghostnode install --rolle=wings --fqdn=node2.<domain> [--panel=https://panel.<domain>] (Panel + Wings auf einem Server: ghostnode pelican install)"
    wng_load; wng_opts
    case "$sub" in
        update) exec bash "$(readlink -f "$0")" update "${ARGS[@]:1}" ;;
        config|konfig|konfiguration) wng_config ;;
        tls|zertifikat) [ -z "$WNG_O_EMAIL" ] || { [[ "$WNG_O_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "E-Mail-Adresse ungültig."; WNG_EMAIL=$WNG_O_EMAIL; wng_save; }
                        wng_tls; wng_save; wng_service_apply ;;
        firewall|fw) if [ -n "$WNG_O_PORTS" ]; then WNG_PORTS=$(wng_ports_norm "$WNG_O_PORTS") || die "Spiel-Ports ungültig – nichts verändert."; wng_save; fi
                     wng_firewall ;;
        backup) wng_backup_setup; local brc=0; run_backup || brc=$?
                case $brc in 0) ok "Backup: $(ls -t /var/backups/ghostnode/ghostnode-* | head -1)" ;; 3) warn "Backup gespeichert (nur die SQLite-Kopie fehlt – hier ohne Bedeutung)" ;;
                    *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2; die "Backup fehlgeschlagen (Code $brc)" ;; esac ;;
        check|pruefen) wng_check_all || exit 1 ;;
        start|stop|restart) wng_svc "$sub" ;;
        logs|log) journalctl -u pelican-wings -n 80 --no-pager 2>/dev/null | sed -E "s/(token[_a-z]*[\"']?[=: ]+[\"']?)[A-Za-z0-9_.+\/=-]{8,}/\1•••/Ig" || true ;;
        remove|entfernen) wng_remove ;;
        *) die "Aufruf: ghostnode wings [status|update|config [--datei=PFAD]|tls [--email=…]|firewall [--ports=…]|backup|check|start|stop|restart|logs|remove]" ;;
    esac
}
wng_route() {   # auf einem reinen Wings-Knoten: eigene Befehle abfangen; Befehle ohne Webseite/Panel gehen die normale Verteilung weiter, alles andere wird abgelehnt
    wng_load
    case "$CMD" in
        install) [ "$ROLLE_OPT" = wings ] || die "Dieser Server ist ein Wings-Knoten (nur Gameserver) – aktualisieren: ghostnode update; Einstellungen: ghostnode wings …; erneut einrichten (mit den gespeicherten Werten): ghostnode install --rolle=wings"; wng_install; exit $? ;;
        update) upd_ziel_lesen   # Block „gn-update“: auf dem Wings-Knoten nur server | dienste | wings (= alles hier), kein Systempaket außer bei „server“
            case "$UPD_ZIEL" in
                server) upd_server; exit $? ;;
                ''|dienste|wings) [ -z "$UPD_ZIEL" ] || GN_UPD_KEIN_APT=1; wng_update; exit $? ;;
                *) die "Auf einem reinen Wings-Knoten gibt es nur: ghostnode update [wings|dienste|server] (nicht „$UPD_ZIEL“ – das läuft auf Node 1)." ;;
            esac ;;
        check) wng_check_all || exit 1; exit 0 ;;
        wings|wing|knoten) cmd_wings; exit $? ;;
        backup|firewall|fw|sshkey|ssh-key|ssh|crons|cli|dns|nameserver) return 0 ;;   # dns: ns2 (Sekundär) darf auf dem Wings-Knoten laufen
        *) die "„ghostnode $CMD“ gibt es auf einem reinen Wings-Knoten nicht (Webseite, Panel, Mail … laufen auf Node 1). Hier gelten: install --rolle=wings, update, check, wings …, backup, firewall, sshkey, crons, dns (Sekundär), cli." ;;
    esac
}
# <<< gn-wings
