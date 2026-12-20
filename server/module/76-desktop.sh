# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-desktop: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-desktop (🖥 GhostDesktop: grafische Oberfläche (XFCE/KDE) per Remotedesktop – nur über GhostVPN – Tests: tools/tests/desktop_root_test.sh)
# Eigene Umsetzung (Besitzerin 2026-12-20). Gelesen, nichts übernommen: xrdp.ini(5), sesman.ini(5) (AllowRootLogin, TerminalServerUsers,
# KillDisconnected, DisconnectedTimeLimit, IdleTimeLimit), ufw(8), systemd.unit(5) (Drop-in), fail2ban filter.d/jail.d. Pakete (nur aus der
# Debian/Ubuntu-Paketquelle installiert, nicht kopiert): xrdp + xorgxrdp (Apache-2.0), XFCE (GPL), KDE Plasma (GPL/LGPL) – siehe docs/third-party.md.
#   Wozu   Auf dem Root-Server eine Desktop-Oberfläche, erreichbar mit dem Windows-Remotedesktop (RDP) – ausschließlich durch GhostVPN.
#   Netz   xrdp lauscht NUR auf der WireGuard-Adresse des Servers (xrdp.ini: address=10.77.0.1, port=3389); ufw erlaubt 3389/tcp nur aus dem
#          GhostVPN-Netz (10.77.0.0/24); nie auf der öffentlichen Schnittstelle. Ohne GhostVPN verweigert „install“ die Einrichtung. xrdp-sesman
#          (Port 3350) bleibt auf 127.0.0.1. Die Einheit xrdp.service verlangt wg-quick@gn0 (Drop-in) – fällt das VPN, geht auch RDP aus.
#   Konto  eigener Benutzer gn-desktop (Gruppe gn-desktop = einzige erlaubte Gruppe in sesman.ini); root ist gesperrt (AllowRootLogin=false); sudo
#          nur mit „install --sudo“. Kennwort nur über „ghostnode desktop passwort“ (verdeckte Eingabe, per Pipe an chpasswd – nie in argv, nie im
#          Protokoll); ohne Kennwort bleibt das Konto gesperrt (passwd -l).
#   TLS    security_layer=tls, crypt_level=high, nur TLS 1.2/1.3 – mit dem eigenen Zertifikat von xrdp (/etc/xrdp/cert.pem); Laufwerksumleitung aus.
#   Zeit   getrennte Sitzung endet nach 2 h, Leerlauf (kein Eingabe) trennt nach 30 min (sesman.ini).
#   Lockdown  geht /var/lib/ghostnode/lockdown.json auf „aktiv“: xrdp aus, Einheit deaktiviert, ufw-Regel weg; nach „lockdown aus“ nur zurück, wenn
#          der Desktop vorher an war (dsk_lockdown_sync, aufgerufen von ld_json_write).
#   Zustand  /etc/ghostnode/desktop.conf (DESKTOP, AN, SUDO). „update“ wendet die Einstellungen neu an, installiert nie einen entfernten Desktop neu.
DSK_USER=gn-desktop
DSK_CONF=${DSK_CONF:-$CONF_DIR/desktop.conf}
DSK_XRDP_INI=${DSK_XRDP_INI:-/etc/xrdp/xrdp.ini}
DSK_SESMAN_INI=${DSK_SESMAN_INI:-/etc/xrdp/sesman.ini}
DSK_UNIT_DIR=${DSK_UNIT_DIR:-/etc/systemd/system}
DSK_F2B_JAIL=${DSK_F2B_JAIL:-/etc/fail2ban/jail.d/zz-ghostnode-desktop.conf}
DSK_F2B_FILTER=${DSK_F2B_FILTER:-/etc/fail2ban/filter.d/ghostnode-xrdp.conf}
DSK_LD_JSON=${DSK_LD_JSON:-/var/lib/ghostnode/lockdown.json}
DSK_HOME_BASE=${DSK_HOME_BASE:-/home}
DSK_MEMINFO=${DSK_MEMINFO:-/proc/meminfo}
DSK_MARK="gn-desktop RDP"
DSK_PORT=3389

dsk_installed() { [ -f "$DSK_CONF" ]; }
dsk_conf_get() {   # dsk_conf_get KEY → Wert (nur geprüfte Formen; die Datei wird nie ausgeführt)
    [ -f "$DSK_CONF" ] || return 0
    local v; v=$(sed -n "s/^$1='\([^'\\\\]*\)'\$/\1/p" "$DSK_CONF" | tail -n 1)
    case "$1" in
        DESKTOP) [[ "$v" =~ ^(kde|xfce)$ ]] && printf '%s' "$v" ;;
        AN|SUDO) [[ "$v" =~ ^[01]$ ]] && printf '%s' "$v" ;;
    esac
    return 0
}
dsk_conf_write() {   # dsk_conf_write DESKTOP AN SUDO
    install -d -m 0750 "$CONF_DIR"
    { echo "# erzeugt von ghostnode-root.sh (ghostnode desktop) – GhostDesktop, kein Geheimnis; ändern: ghostnode desktop install|an|aus"
      printf "DESKTOP='%s'\nAN='%s'\nSUDO='%s'\n" "$1" "$2" "$3"; } > "$DSK_CONF.tmp"
    chmod 0640 "$DSK_CONF.tmp"; mv -f "$DSK_CONF.tmp" "$DSK_CONF"
}
dsk_name() { case "$1" in kde) echo "KDE Plasma" ;; *) echo "XFCE" ;; esac; }
dsk_wg_ip() { printf '%s.1' "$VPN_NET4_P"; }
dsk_wg_net() { printf '%s.0/24' "$VPN_NET4_P"; }
dsk_pkgs() {   # dsk_pkgs xfce|kde → Paketliste (ohne „Empfohlene“: --no-install-recommends)
    case "$1" in
        kde) echo "kde-plasma-desktop konsole dbus-x11 xrdp xorgxrdp" ;;
        *) echo "xfce4 xfce4-terminal xfce4-taskmanager mousepad thunar dbus-x11 xrdp xorgxrdp" ;;
    esac
}
dsk_session_cmd() { case "$1" in kde) echo "startplasma-x11" ;; *) echo "startxfce4" ;; esac; }
dsk_lockdown_active() { [ -f "$DSK_LD_JSON" ] && grep -Eq '"aktiv"[[:space:]]*:[[:space:]]*true' "$DSK_LD_JSON" 2>/dev/null; }
dsk_pw_state() { { passwd -S "$DSK_USER" 2>/dev/null || true; } | awk '{print $2}'; }   # P = Kennwort gesetzt, L = gesperrt, NP = keins

# ---------------------------------------------------------------- Einstellungsdateien (xrdp.ini / sesman.ini)
dsk_ini_set() {   # dsk_ini_set DATEI ABSCHNITT SCHLÜSSEL WERT – ersetzt aktive Zeilen, sonst anhängen (Kommentare bleiben); Urstand einmal als .gn-orig
    local f=$1 tmp; [ -f "$f" ] || return 1
    [ -e "$f.gn-orig" ] || cp -p "$f" "$f.gn-orig"
    tmp=$(mktemp "$f.XXXXXX") || return 1
    awk -v sec="$2" -v key="$3" -v val="$4" '
        function flush() { if (insec && !done) { print key "=" val; done = 1 } }
        /^\[/ { flush(); insec = ($0 == "[" sec "]"); if (insec) seen = 1; print; next }
        insec && $0 ~ "^[ \t]*" key "[ \t]*=" { if (!done) { print key "=" val; done = 1 } next }
        { print }
        END { flush(); if (!seen) { print ""; print "[" sec "]"; print key "=" val } }' "$f" > "$tmp" || { rm -f "$tmp"; return 1; }
    cat "$tmp" > "$f"; rm -f "$tmp"
}
dsk_xrdp_conf() {   # xrdp + sesman nach den Vorgaben setzen (idempotent)
    local ip; ip=$(dsk_wg_ip)
    install -d -m 0755 "$(dirname "$DSK_XRDP_INI")"
    [ -f "$DSK_XRDP_INI" ] || { warn "Desktop: $DSK_XRDP_INI fehlt (xrdp nicht installiert?)"; return 1; }
    [ -f "$DSK_SESMAN_INI" ] || { warn "Desktop: $DSK_SESMAN_INI fehlt (xrdp nicht installiert?)"; return 1; }
    dsk_ini_set "$DSK_XRDP_INI" Globals address "$ip" || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals port "$DSK_PORT" || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals security_layer tls || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals crypt_level high || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals ssl_protocols "TLSv1.2, TLSv1.3" || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals tls_ciphers HIGH || return 1
    dsk_ini_set "$DSK_XRDP_INI" Channels rdpdr false || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Globals ListenAddress 127.0.0.1 || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Security AllowRootLogin false || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Security AlwaysGroupCheck true || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Security TerminalServerUsers "$DSK_USER" || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions MaxSessions 2 || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions KillDisconnected true || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions DisconnectedTimeLimit 7200 || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions IdleTimeLimit 1800 || return 1
}
dsk_dropin_write() {   # xrdp.service erst nach dem VPN (und nur mit ihm)
    local d="$DSK_UNIT_DIR/xrdp.service.d"
    install -d -m 0755 "$d"
    printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-desktop) – RDP nur zusammen mit GhostVPN ($VPN_IF); „ghostnode desktop entfernen“ löscht die Datei" \
        "[Unit]" "After=wg-quick@$VPN_IF.service" "Requires=wg-quick@$VPN_IF.service" > "$d/ghostnode-desktop.conf"
    chmod 0644 "$d/ghostnode-desktop.conf"
    [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl daemon-reload >/dev/null 2>&1 || true; }
    return 0
}
dsk_dropin_remove() {
    local d="$DSK_UNIT_DIR/xrdp.service.d"
    rm -f "$d/ghostnode-desktop.conf"; rmdir "$d" 2>/dev/null || true
    [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl daemon-reload >/dev/null 2>&1 || true; }
    return 0
}

# ---------------------------------------------------------------- Firewall (ufw) + fail2ban
dsk_ufw_remove() {
    local -a w
    command -v ufw >/dev/null 2>&1 || return 0
    local l; while IFS= read -r l; do [ -n "$l" ] || continue; read -ra w <<<"${l% comment *}"; ufw delete "${w[@]}" >/dev/null 2>&1 || true; done \
        < <(ufw show added 2>/dev/null | sed -n 's/^ufw //p' | grep -F -- "$DSK_MARK" || true)
}
dsk_ufw_apply() {   # 3389/tcp nur aus dem GhostVPN-Netz
    command -v ufw >/dev/null 2>&1 || { warn "Desktop: ufw fehlt – ohne Firewall schützt nur die Bindung an die WireGuard-Adresse (ghostnode update --only=fw richtet ufw ein)."; return 0; }
    local net; net=$(dsk_wg_net)
    ufw show added 2>/dev/null | grep -F -- "comment '$DSK_MARK'" | grep -qF -- "from $net to any port $DSK_PORT" && return 0
    dsk_ufw_remove
    ufw allow from "$net" to any port "$DSK_PORT" proto tcp comment "$DSK_MARK" >/dev/null 2>&1 || { warn "Desktop: ufw-Regel für $DSK_PORT/tcp aus $net ließ sich nicht setzen"; return 1; }
    ok "ufw: $DSK_PORT/tcp nur aus $net (GhostVPN)"
}
dsk_f2b_apply() {   # nur wenn fail2ban eingerichtet ist (setup_firewall)
    [ -d "$(dirname "$DSK_F2B_JAIL")" ] && [ -d "$(dirname "$DSK_F2B_FILTER")" ] || return 0
    local f j; f=$(printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-desktop) – xrdp-sesman: fehlgeschlagene Anmeldungen (Quelle = VPN-Adresse des Geräts)" \
        "[Definition]" "failregex = AUTHFAIL: user=\\S+ ip=(?:::ffff:)?<HOST>\\b" "ignoreregex =")
    j=$(printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-desktop) – „ghostnode desktop entfernen“ löscht die Datei" \
        "[ghostnode-xrdp]" "enabled = true" "filter = ghostnode-xrdp" "backend = systemd" "journalmatch = _SYSTEMD_UNIT=xrdp-sesman.service" \
        "port = $DSK_PORT" "maxretry = 4" "findtime = 10m" "bantime = 1h")
    [ -f "$DSK_F2B_FILTER" ] && [ -f "$DSK_F2B_JAIL" ] && [ "$(cat "$DSK_F2B_FILTER")" = "$f" ] && [ "$(cat "$DSK_F2B_JAIL")" = "$j" ] && return 0
    printf '%s\n' "$f" > "$DSK_F2B_FILTER.tmp" && chmod 0644 "$DSK_F2B_FILTER.tmp" && mv -f "$DSK_F2B_FILTER.tmp" "$DSK_F2B_FILTER" || return 0
    printf '%s\n' "$j" > "$DSK_F2B_JAIL.tmp" && chmod 0644 "$DSK_F2B_JAIL.tmp" && mv -f "$DSK_F2B_JAIL.tmp" "$DSK_F2B_JAIL" || return 0
    svc restart fail2ban >/dev/null 2>&1 || warn "Desktop: fail2ban ließ sich nicht neu starten – Jail ghostnode-xrdp gilt erst nach: systemctl restart fail2ban"
}
dsk_f2b_remove() {
    [ -e "$DSK_F2B_JAIL" ] || [ -e "$DSK_F2B_FILTER" ] || return 0
    rm -f "$DSK_F2B_JAIL" "$DSK_F2B_FILTER"; svc restart fail2ban >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------- Konto
dsk_user_ensure() {   # dsk_user_ensure SUDO(0|1) – Benutzer + gleichnamige Gruppe; ohne Kennwort gesperrt
    if ! id "$DSK_USER" >/dev/null 2>&1; then
        useradd -m -s /bin/bash -U "$DSK_USER" || { warn "Desktop: Benutzer $DSK_USER ließ sich nicht anlegen"; return 1; }
        ok "Benutzer $DSK_USER angelegt"
    fi
    [ "$(dsk_pw_state)" = P ] || passwd -l "$DSK_USER" >/dev/null 2>&1 || true
    if [ "$1" = 1 ]; then usermod -aG sudo "$DSK_USER" || warn "Desktop: $DSK_USER nicht in die Gruppe sudo aufgenommen"
    else gpasswd -d "$DSK_USER" sudo >/dev/null 2>&1 || true; fi
    return 0
}
dsk_xsession_write() {   # dsk_xsession_write xfce|kde → ~/.xsession startet die gewählte Oberfläche
    local h="$DSK_HOME_BASE/$DSK_USER"
    [ -d "$h" ] || return 0
    printf '%s\n' "#!/bin/sh" "# erzeugt von ghostnode-root.sh (ghostnode desktop install) – startet die gewählte Oberfläche für xrdp" "exec $(dsk_session_cmd "$1")" > "$h/.xsession"
    chmod 0755 "$h/.xsession"; chown "$DSK_USER:$DSK_USER" "$h/.xsession" 2>/dev/null || true
}

# ---------------------------------------------------------------- Laufzeit
dsk_stop() {
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl stop xrdp xrdp-sesman >/dev/null 2>&1 || true
        systemctl disable xrdp xrdp-sesman >/dev/null 2>&1 || true
    else svc stop xrdp >/dev/null 2>&1 || true; fi
}
dsk_start() {
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl enable xrdp xrdp-sesman >/dev/null 2>&1 || true
        systemctl restart xrdp-sesman xrdp || { warn "Desktop: xrdp startet nicht – journalctl -u xrdp -u xrdp-sesman"; return 1; }
    else svc restart xrdp || return 1; fi
}
dsk_run_apply() {   # Soll-Zustand herstellen: an (nur mit VPN, ohne Lockdown) → Regel + Dienst; sonst Regel weg + Dienst aus
    dsk_installed || return 0
    if [ "$(dsk_conf_get AN)" = 1 ] && ! dsk_lockdown_active && declare -F vpn_installed >/dev/null && vpn_installed; then
        dsk_ufw_apply || return 1
        dsk_start
    else
        dsk_stop; dsk_ufw_remove
    fi
}
dsk_lockdown_sync() {   # von ld_json_write (Block gn-lockdown) bei jeder Zustandsänderung: Lockdown → aus; danach nur zurück, wenn der Desktop an war
    dsk_installed || return 0
    ( dsk_run_apply ) >/dev/null 2>&1 || true
    return 0
}
dsk_mem_warn() {   # dsk_mem_warn xfce|kde
    local kb need=900 n; kb=$(awk '/^MemTotal:/ {print $2}' "$DSK_MEMINFO" 2>/dev/null); [[ "$kb" =~ ^[0-9]+$ ]] || return 0
    [ "$1" = kde ] && need=2000
    n=$(( kb / 1024 ))
    (( n >= need )) || warn "Desktop: nur ca. $n MB Arbeitsspeicher – $(dsk_name "$1") braucht ca. $([ "$1" = kde ] && echo '1–1,5 GB' || echo '400 MB') zusätzlich zu den Diensten; der Server kann knapp werden."
    return 0
}

# ---------------------------------------------------------------- Befehle
dsk_install() {   # ghostnode desktop install [kde|xfce] [--sudo]
    local env=xfce sudo=0 a pkgs
    for a in "${ARGS[@]:1}"; do case "$a" in
        kde|KDE|plasma) env=kde ;; xfce|XFCE) env=xfce ;; --sudo) sudo=1 ;;
        *) die "Aufruf: ghostnode desktop install [kde|xfce] [--sudo]"; return 1 ;; esac; done
    command -v apt-get >/dev/null 2>&1 || { die "GhostDesktop braucht Debian/Ubuntu (apt-get)."; return 1; }
    if ! declare -F vpn_installed >/dev/null || ! vpn_installed; then
        die "GhostDesktop ist nur über GhostVPN erreichbar – zuerst: ghostnode vpn install (dann ghostnode vpn peer add NAME --konto=BENUTZER)"; return 1
    fi
    step "GhostDesktop einrichten ($(dsk_name "$env"), nur über GhostVPN $(dsk_wg_ip):$DSK_PORT)"
    dsk_mem_warn "$env"
    pkgs=$(dsk_pkgs "$env")
    # shellcheck disable=SC2086   # Paketliste aus fester Tabelle
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends $pkgs >/dev/null || { die "Pakete ($pkgs) ließen sich nicht installieren."; return 1; }
    # Server ohne Bildschirm: kein Anmeldemanager beim Start (spart RAM, sddm/lightdm drängen sich sonst vor)
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl set-default multi-user.target >/dev/null 2>&1 || true
        for a in sddm lightdm gdm3; do systemctl disable --now "$a" >/dev/null 2>&1 || true; done
    fi
    dsk_user_ensure "$sudo" || return 1
    dsk_xsession_write "$env"
    dsk_xrdp_conf || { die "xrdp-Einstellungen ließen sich nicht schreiben."; return 1; }
    dsk_dropin_write
    dsk_conf_write "$env" 1 "$sudo"
    dsk_f2b_apply
    dsk_run_apply || return 1
    ok "GhostDesktop läuft: $(dsk_name "$env"), RDP $(dsk_wg_ip):$DSK_PORT (nur im GhostVPN), Benutzer $DSK_USER, sudo: $([ "$sudo" = 1 ] && echo ja || echo nein)"
    [ "$(dsk_pw_state)" = P ] || echo "  Nächster Schritt: Kennwort setzen – ghostnode desktop passwort (bis dahin ist das Konto gesperrt)"
    echo "  Verbinden (Windows): GhostVPN-Gerät einschalten → Remotedesktopverbindung → $(dsk_wg_ip) → Benutzer $DSK_USER"
}
dsk_auto() {   # install/update: nur wenn eingerichtet – Einstellungen neu anwenden (idempotent); entfernt/ausgeschaltet bleibt so; Fehler brechen nie ab
    dsk_installed || return 0
    (
        step "GhostDesktop"
        if ! dpkg -s xrdp >/dev/null 2>&1; then warn "Desktop: xrdp ist nicht mehr installiert – ghostnode desktop install (oder entfernen)"; exit 0; fi
        dsk_xrdp_conf; dsk_dropin_write; dsk_f2b_apply
        dsk_run_apply
    ) || warn "GhostDesktop: nicht vollständig aktualisiert – ghostnode desktop status"
    return 0
}
dsk_aus() {   # stoppen + abschalten (Pakete bleiben)
    dsk_installed || { ok "GhostDesktop ist nicht eingerichtet."; return 0; }
    step "GhostDesktop aus"
    dsk_conf_write "$(dsk_conf_get DESKTOP)" 0 "$(dsk_conf_get SUDO)"
    dsk_run_apply
    ok "GhostDesktop aus (Pakete und Benutzer bleiben) – wieder ein: ghostnode desktop an"
}
dsk_an() {
    dsk_installed || { die "GhostDesktop ist nicht eingerichtet – ghostnode desktop install [kde|xfce]"; return 1; }
    declare -F vpn_installed >/dev/null && vpn_installed || { die "GhostVPN fehlt – ghostnode vpn install"; return 1; }
    dsk_lockdown_active && { die "Lockdown ist aktiv – der Desktop bleibt aus, bis ghostnode lockdown aus."; return 1; }
    dsk_conf_write "$(dsk_conf_get DESKTOP)" 1 "$(dsk_conf_get SUDO)"
    dsk_xrdp_conf && dsk_dropin_write && dsk_f2b_apply
    dsk_run_apply && ok "GhostDesktop an (RDP $(dsk_wg_ip):$DSK_PORT, nur GhostVPN)"
}
dsk_entfernen() {   # ghostnode desktop entfernen [--ja] [--mit-home]
    local ja=${YES:-0} home=0 a env pkgs x
    for a in "${ARGS[@]:1}"; do case "$a" in --ja|--yes|-y) ja=1 ;; --mit-home) home=1 ;; *) die "Aufruf: ghostnode desktop entfernen [--ja] [--mit-home]"; return 1 ;; esac; done
    dsk_installed || { ok "GhostDesktop ist nicht eingerichtet – nichts zu entfernen."; return 0; }
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || { die "Ohne Terminal nur mit --ja."; return 1; }
        read -r -p "  Desktop-Pakete und xrdp-Einstellungen entfernen$([ "$home" = 1 ] && echo ", dazu das Home von $DSK_USER") ? (ja/nein) " x
        [ "$x" = ja ] || { die "Abgebrochen."; return 1; }
    fi
    step "GhostDesktop entfernen"
    env=$(dsk_conf_get DESKTOP); env=${env:-xfce}
    dsk_stop; dsk_ufw_remove; dsk_f2b_remove; dsk_dropin_remove
    pkgs=$(dsk_pkgs "$env")
    # shellcheck disable=SC2086
    DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq $pkgs >/dev/null || warn "Desktop: Pakete nicht vollständig entfernt – apt-get purge $pkgs"
    rm -f "$DSK_XRDP_INI.gn-orig" "$DSK_SESMAN_INI.gn-orig"
    if [ "$home" = 1 ]; then userdel -r "$DSK_USER" >/dev/null 2>&1 || warn "Desktop: Benutzer $DSK_USER nicht gelöscht"
    else passwd -l "$DSK_USER" >/dev/null 2>&1 || true; fi
    rm -f "$DSK_CONF"
    ok "GhostDesktop entfernt$([ "$home" = 1 ] && echo " (inkl. Home von $DSK_USER)" || echo " – Benutzer $DSK_USER und sein Home bleiben (gesperrt); mit --mit-home löschen")"
    echo "  Hinweis: ungenutzte Abhängigkeiten räumt  apt-get autoremove  auf (bewusst nicht automatisch)."
}
dsk_passwort() {   # ghostnode desktop passwort [--stdin] – verdeckte Eingabe; nie in argv/Protokoll
    dsk_installed || { die "GhostDesktop ist nicht eingerichtet – ghostnode desktop install"; return 1; }
    id "$DSK_USER" >/dev/null 2>&1 || { die "Benutzer $DSK_USER fehlt – ghostnode desktop install"; return 1; }
    local pw pw2 a stdin=0
    for a in "${ARGS[@]:1}"; do case "$a" in --stdin) stdin=1 ;; *) die "Aufruf: ghostnode desktop passwort  (Eingabe verdeckt; --stdin: eine Zeile von der Standardeingabe)"; return 1 ;; esac; done
    if [ "$stdin" = 1 ]; then IFS= read -r pw || true; pw2=$pw
    else
        [ -t 0 ] || { die "Nur im Terminal (verdeckte Eingabe) – oder --stdin."; return 1; }
        IFS= read -r -s -p "  Neues Kennwort für $DSK_USER (mind. 12 Zeichen): " pw; echo
        IFS= read -r -s -p "  Noch einmal: " pw2; echo
    fi
    [ "$pw" = "$pw2" ] || { pw=''; pw2=''; die "Die Eingaben sind verschieden – nichts geändert."; return 1; }
    if [ "${#pw}" -lt 12 ]; then pw=''; pw2=''; die "Kennwort zu kurz (mindestens 12 Zeichen) – nichts geändert."; return 1; fi
    # printf ist eingebaut (kein argv); chpasswd liest von der Pipe – das Kennwort steht nie in einer Befehlszeile
    if printf '%s:%s\n' "$DSK_USER" "$pw" | chpasswd; then pw=''; pw2=''; ok "Kennwort für $DSK_USER gesetzt (Konto entsperrt)"
    else pw=''; pw2=''; die "chpasswd ist fehlgeschlagen – Kennwort nicht geändert."; return 1; fi
}
dsk_listen_ok() {   # 0 = Port 3389 lauscht nur auf der WireGuard-Adresse (oder gar nicht)
    local ip l; ip=$(dsk_wg_ip)
    while IFS= read -r l; do [ -n "$l" ] || continue; [ "$l" = "$ip:$DSK_PORT" ] || return 1; done \
        < <({ ss -ltnH 2>/dev/null || true; } | awk '{print $4}' | grep -E ":$DSK_PORT\$" || true)
    return 0
}
dsk_status() {
    if ! dsk_installed; then echo "  GhostDesktop: nicht eingerichtet (ghostnode desktop install [kde|xfce])"; return 0; fi
    local env an sudo st; env=$(dsk_conf_get DESKTOP); an=$(dsk_conf_get AN); sudo=$(dsk_conf_get SUDO)
    echo "  GhostDesktop: $([ "$an" = 1 ] && echo an || echo aus) ($(dsk_name "$env"), nur über GhostVPN $(dsk_wg_ip):$DSK_PORT), Benutzer $DSK_USER, sudo: $([ "$sudo" = 1 ] && echo ja || echo nein)"
    st=$(dsk_pw_state)
    case "$st" in P) echo "    ✔ Kennwort gesetzt" ;; *) echo "    ⚠ Konto $DSK_USER gesperrt – Kennwort setzen: ghostnode desktop passwort" ;; esac
    if dsk_lockdown_active; then echo "    ⚠ Lockdown aktiv – Desktop bleibt aus (kommt nach „lockdown aus“ zurück)"; fi
    if is_active xrdp; then echo "    ✔ xrdp läuft"; else echo "    – xrdp läuft nicht"; fi
    if dsk_listen_ok; then echo "    ✔ Port $DSK_PORT nur auf $(dsk_wg_ip) (GhostVPN)"; else echo "    ✖ Port $DSK_PORT lauscht auch außerhalb des GhostVPN – ghostnode update, dann ghostnode desktop status"; fi
    grep -q '^AllowRootLogin=false' "$DSK_SESMAN_INI" 2>/dev/null && echo "    ✔ root-Anmeldung gesperrt" || echo "    ✖ AllowRootLogin=false fehlt in $DSK_SESMAN_INI – ghostnode update"
}
dsk_check() {   # in „ghostnode check“: nur wenn eingerichtet
    dsk_installed || return 0
    local an env; an=$(dsk_conf_get AN); env=$(dsk_conf_get DESKTOP)
    if [ "$an" != 1 ]; then ok "GhostDesktop: aus ($(dsk_name "$env"), Pakete installiert)"; return 0; fi
    if dsk_lockdown_active; then ok "GhostDesktop: im Lockdown aus"; return 0; fi
    dsk_listen_ok && ok "GhostDesktop: an ($(dsk_name "$env")), RDP nur auf $(dsk_wg_ip) (GhostVPN)" || fail "GhostDesktop: Port $DSK_PORT lauscht außerhalb des GhostVPN – ghostnode update"
    is_active xrdp || fail "GhostDesktop: xrdp läuft nicht – ghostnode desktop status"
    grep -q '^AllowRootLogin=false' "$DSK_SESMAN_INI" 2>/dev/null || fail "GhostDesktop: AllowRootLogin=false fehlt – ghostnode update"
    return 0
}
cmd_desktop() {   # ghostnode desktop [status|install [kde|xfce] [--sudo]|an|aus|entfernen [--ja] [--mit-home]|passwort [--stdin]]
    case "${ARGS[0]:-status}" in
        status|'') dsk_status ;;
        install|einrichten) dsk_install ;;
        an|on) dsk_an ;;
        aus|off) dsk_aus ;;
        entfernen|remove) dsk_entfernen ;;
        passwort|password) dsk_passwort ;;
        *) die "Aufruf: ghostnode desktop [status|install [kde|xfce] [--sudo]|an|aus|entfernen [--ja] [--mit-home]|passwort]" ;;
    esac
}
# <<< gn-desktop
