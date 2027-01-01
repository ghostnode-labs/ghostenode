# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-desktop: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-desktop (🖥 GhostDesktop: grafische Oberfläche (XFCE/KDE) per Remotedesktop – nur über GhostVPN – Tests: tools/tests/desktop_root_test.sh)
# Eigene Umsetzung (Besitzerin 2026-12-20). Gelesen, nichts übernommen: xrdp.ini(5), sesman.ini(5) (AllowRootLogin, TerminalServerUsers,
# KillDisconnected, DisconnectedTimeLimit, IdleTimeLimit), ufw(8), systemd.unit(5) (Drop-in), fail2ban filter.d/jail.d. Pakete (nur aus der
# Debian/Ubuntu-Paketquelle installiert, nicht kopiert): xrdp + xorgxrdp (Apache-2.0), XFCE (GPL), KDE Plasma (GPL/LGPL) – siehe docs/third-party.md.
#   Wozu   Auf dem Root-Server eine Desktop-Oberfläche, erreichbar mit dem Windows-Remotedesktop (RDP) – ausschließlich durch GhostVPN.
#   Netz   xrdp lauscht NUR auf der WireGuard-Adresse des Servers (xrdp.ini: port=tcp://10.77.0.1:3389 – xrdp 0.9/0.10 kennt KEIN „address=“,
#          eine reine Portnummer hieße 0.0.0.0, geprüft an xrdp 0.9.24 und den Quellen 0.9.17–0.10.2); ufw erlaubt 3389/tcp nur auf gn0 aus dem
#          GhostVPN-Netz (10.77.0.0/24). Ohne GhostVPN verweigert „install“ die Einrichtung. xrdp-sesman bleibt lokal (0.9: 127.0.0.1:3350,
#          0.10: Unix-Socket). Drop-in für xrdp.service: verlangt wg-quick@gn0 (fällt das VPN, geht auch RDP aus) und IPAddressAllow=localhost +
#          GhostVPN-Netz, IPAddressDeny=any (systemd-Filter, wirkt auch ohne ufw). Der Drop-in steht und xrdp ist maskiert, BEVOR apt das Paket
#          einrichtet – sonst startete das Paket xrdp kurz mit seiner Vorgabe (0.0.0.0:3389, root erlaubt). „aus“/Lockdown: stoppen + maskieren.
#          Sitzungsarten nur Xorg (der „Generic VNC Proxy“ vnc-any und neutrinordp-any fliegen raus: ohne Anmeldung Verbindungen vom Server aus).
#   Konto  eigener Benutzer gn-desktop (Gruppe gn-desktop = einzige erlaubte Gruppe in sesman.ini); root ist gesperrt (AllowRootLogin=false); sudo
#          nur mit „install --sudo“. Kennwort nur über „ghostnode desktop passwort“ (verdeckte Eingabe, per Pipe an chpasswd – nie in argv, nie im
#          Protokoll); ohne Kennwort bleibt das Konto gesperrt (passwd -l). SSH für gn-desktop gesperrt (sshd-Drop-in DenyUsers) – sonst wäre das
#          Kennwort bei PasswordAuthentication yes ein öffentlicher Zugang am VPN vorbei (mit --sudo bis root). ~/.xsession schreibt gn-desktop
#          selbst (runuser) – root schreibt nie in dessen Home (Symlink-Angriff).
#   TLS    security_layer=tls, crypt_level=high, nur TLS 1.2/1.3 – mit dem eigenen Zertifikat von xrdp (/etc/xrdp/cert.pem); Laufwerksumleitung aus.
#   Zeit   getrennte Sitzung endet nach 2 h, Leerlauf (kein Eingabe) trennt nach 30 min (sesman.ini).
#   Lockdown  geht /var/lib/ghostnode/lockdown.json auf „aktiv“: xrdp aus, Einheit deaktiviert, ufw-Regel weg; nach „lockdown aus“ nur zurück, wenn
#          der Desktop vorher an war (dsk_lockdown_sync, aufgerufen von ld_json_write).
#   Zustand  /etc/ghostnode/desktop.conf (DESKTOP, AN, SUDO, PAKETE = von uns neu installierte Pakete – nur die entfernt „entfernen“,
#          und nur, wenn apt dabei nichts anderes mitnähme). „update“ wendet die Einstellungen neu an, installiert nie einen entfernten Desktop neu.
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
DSK_SSHD=${DSK_SSHD:-/etc/ssh/sshd_config.d/02-ghostnode-desktop.conf}
DSK_CHANGED=0   # 1 = Einstellungen/Drop-in geändert → xrdp neu starten (sonst nie unnötig: ein Neustart von xrdp-sesman verwaist laufende Sitzungen)
DSK_MARK="gn-desktop RDP"
DSK_PORT=3389

dsk_installed() { [ -f "$DSK_CONF" ]; }
dsk_conf_get() {   # dsk_conf_get KEY → Wert (nur geprüfte Formen; die Datei wird nie ausgeführt)
    [ -f "$DSK_CONF" ] || return 0
    local v; v=$(sed -n "s/^$1='\([^'\\\\]*\)'\$/\1/p" "$DSK_CONF" | tail -n 1)
    case "$1" in
        DESKTOP) [[ "$v" =~ ^(kde|xfce)$ ]] && printf '%s' "$v" ;;
        AN|SUDO) [[ "$v" =~ ^[01]$ ]] && printf '%s' "$v" ;;
        PAKETE) [[ "$v" =~ ^[a-z0-9][a-z0-9.+\ -]*$ ]] && printf '%s' "$v" ;;
    esac
    return 0
}
dsk_conf_has() { [ -f "$DSK_CONF" ] && grep -q "^$1='" "$DSK_CONF"; }
dsk_conf_write() {   # dsk_conf_write DESKTOP AN SUDO [PAKETE] – ohne PAKETE bleibt die gespeicherte Liste
    local pk; if [ $# -ge 4 ]; then pk=$4; else pk=$(dsk_conf_get PAKETE); fi
    install -d -m 0750 "$CONF_DIR"
    { echo "# erzeugt von ghostnode-root.sh (ghostnode desktop) – GhostDesktop, kein Geheimnis; ändern: ghostnode desktop install|an|aus"
      printf "DESKTOP='%s'\nAN='%s'\nSUDO='%s'\nPAKETE='%s'\n" "$1" "$2" "$3" "$pk"; } > "$DSK_CONF.tmp"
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
dsk_lockdown_active() {   # Zustand des Lockdown-Blocks (ld_active) ODER lockdown.json – eins genügt
    if declare -F ld_active >/dev/null && ld_active; then return 0; fi
    [ -f "$DSK_LD_JSON" ] && grep -Eq '"aktiv"[[:space:]]*:[[:space:]]*true' "$DSK_LD_JSON" 2>/dev/null
}
dsk_pkg_installed() { [ "$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true)" = "install ok installed" ]; }
dsk_pw_state() { { passwd -S "$DSK_USER" 2>/dev/null || true; } | awk '{print $2}'; }   # P = Kennwort gesetzt, L = gesperrt, NP = keins

# ---------------------------------------------------------------- Einstellungsdateien (xrdp.ini / sesman.ini)
dsk_ini_prep() { [ -f "$1" ] || return 1; [ -e "$1.gn-orig" ] || cp -p "$1" "$1.gn-orig"; }   # Urstand einmal als .gn-orig
dsk_ini_commit() {   # dsk_ini_commit DATEI TMP – nur bei Änderung schreiben (Rechte/Eigentümer bleiben), merkt DSK_CHANGED
    if cmp -s "$2" "$1"; then rm -f "$2"; return 0; fi
    cat "$2" > "$1"; rm -f "$2"; DSK_CHANGED=1
}
dsk_ini_set() {   # dsk_ini_set DATEI ABSCHNITT SCHLÜSSEL WERT – ersetzt aktive Zeilen, sonst anhängen (Kommentare bleiben)
    local f=$1 tmp; dsk_ini_prep "$f" || return 1
    tmp=$(mktemp "$f.XXXXXX") || return 1
    awk -v sec="$2" -v key="$3" -v val="$4" '
        function flush() { if (insec && !done) { print key "=" val; done = 1 } }
        /^\[/ { flush(); insec = ($0 == "[" sec "]"); if (insec) seen = 1; print; next }
        insec && $0 ~ "^[ \t]*" key "[ \t]*=" { if (!done) { print key "=" val; done = 1 } next }
        { print }
        END { flush(); if (!seen) { print ""; print "[" sec "]"; print key "=" val } }' "$f" > "$tmp" || { rm -f "$tmp"; return 1; }
    dsk_ini_commit "$f" "$tmp"
}
dsk_ini_del() {   # dsk_ini_del DATEI ABSCHNITT SCHLÜSSEL – aktive Zeilen des Schlüssels im Abschnitt löschen
    local f=$1 tmp; dsk_ini_prep "$f" || return 1
    tmp=$(mktemp "$f.XXXXXX") || return 1
    awk -v sec="$2" -v key="$3" '/^\[/ { insec = ($0 == "[" sec "]") } insec && $0 ~ "^[ \t]*" key "[ \t]*=" { next } { print }' "$f" > "$tmp" || { rm -f "$tmp"; return 1; }
    dsk_ini_commit "$f" "$tmp"
}
dsk_ini_drop_section() {   # dsk_ini_drop_section DATEI ABSCHNITT – ganzen Abschnitt (bis zum nächsten „[“) entfernen
    local f=$1 tmp; dsk_ini_prep "$f" || return 1
    tmp=$(mktemp "$f.XXXXXX") || return 1
    awk -v sec="$2" '/^\[/ { drop = ($0 == "[" sec "]") } !drop { print }' "$f" > "$tmp" || { rm -f "$tmp"; return 1; }
    dsk_ini_commit "$f" "$tmp"
}
dsk_xrdp_conf() {   # xrdp + sesman nach den Vorgaben setzen (idempotent)
    local ip; ip=$(dsk_wg_ip)
    install -d -m 0755 "$(dirname "$DSK_XRDP_INI")"
    [ -f "$DSK_XRDP_INI" ] || { warn "Desktop: $DSK_XRDP_INI fehlt (xrdp nicht installiert?)"; return 1; }
    [ -f "$DSK_SESMAN_INI" ] || { warn "Desktop: $DSK_SESMAN_INI fehlt (xrdp nicht installiert?)"; return 1; }
    # xrdp kennt kein „address=“ (0.9.x/0.10.x): die Adresse steht im port-Wert, tcp:// = nur IPv4 (kein [::]); fehlt die Adresse, startet xrdp nicht
    dsk_ini_set "$DSK_XRDP_INI" Globals port "tcp://$ip:$DSK_PORT" || return 1
    dsk_ini_del "$DSK_XRDP_INI" Globals address || return 1   # wirkungslos, aber irreführend (frühere Fassung)
    dsk_ini_set "$DSK_XRDP_INI" Globals use_vsock false || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals security_layer tls || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals crypt_level high || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals ssl_protocols "TLSv1.2, TLSv1.3" || return 1
    dsk_ini_set "$DSK_XRDP_INI" Globals tls_ciphers HIGH || return 1
    dsk_ini_set "$DSK_XRDP_INI" Channels rdpdr false || return 1
    # „Generic VNC Proxy“ / NeutrinoRDP-Proxy: ohne Anmeldung baut xrdp damit Verbindungen zu frei wählbarer Adresse:Port auf – nur Xorg bleibt
    dsk_ini_drop_section "$DSK_XRDP_INI" vnc-any || return 1
    dsk_ini_drop_section "$DSK_XRDP_INI" neutrinordp-any || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Globals ListenAddress 127.0.0.1 || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Security AllowRootLogin false || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Security AlwaysGroupCheck true || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Security TerminalServerUsers "$DSK_USER" || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions MaxSessions 2 || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions KillDisconnected true || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions DisconnectedTimeLimit 7200 || return 1
    dsk_ini_set "$DSK_SESMAN_INI" Sessions IdleTimeLimit 1800 || return 1
}
dsk_dropin_text() {
    printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-desktop) – RDP nur zusammen mit GhostVPN ($VPN_IF); „ghostnode desktop entfernen“ löscht die Datei" \
        "[Unit]" "After=wg-quick@$VPN_IF.service" "Requires=wg-quick@$VPN_IF.service" "" \
        "[Service]" "# Netzfilter von systemd (eBPF): xrdp spricht nur mit localhost (xrdp-sesman) und dem GhostVPN-Netz – auch wenn ufw aus ist" \
        "IPAddressDeny=any" "IPAddressAllow=localhost $(dsk_wg_net)"
}
dsk_dropin_write() {   # xrdp.service erst nach dem VPN (und nur mit ihm), Netz nur localhost + GhostVPN
    local d="$DSK_UNIT_DIR/xrdp.service.d" want; want=$(dsk_dropin_text)
    [ -f "$d/ghostnode-desktop.conf" ] && [ "$(cat "$d/ghostnode-desktop.conf")" = "$want" ] && return 0
    install -d -m 0755 "$d"
    printf '%s\n' "$want" > "$d/ghostnode-desktop.conf.tmp" && chmod 0644 "$d/ghostnode-desktop.conf.tmp" && mv -f "$d/ghostnode-desktop.conf.tmp" "$d/ghostnode-desktop.conf" || return 1
    DSK_CHANGED=1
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
    local net ip; net=$(dsk_wg_net); ip=$(dsk_wg_ip)
    ufw show added 2>/dev/null | grep -F -- "comment '$DSK_MARK'" | grep -F -- "allow in on $VPN_IF from $net to $ip port $DSK_PORT proto tcp" >/dev/null && return 0
    dsk_ufw_remove
    ufw allow in on "$VPN_IF" from "$net" to "$ip" port "$DSK_PORT" proto tcp comment "$DSK_MARK" >/dev/null 2>&1 || { warn "Desktop: ufw-Regel für $DSK_PORT/tcp aus $net ließ sich nicht setzen"; return 1; }
    ok "ufw: $DSK_PORT/tcp nur auf $VPN_IF aus $net (GhostVPN)"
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
    if [ "$1" = 1 ]; then
        usermod -aG sudo "$DSK_USER" || warn "Desktop: $DSK_USER nicht in die Gruppe sudo aufgenommen"
        command -v sudo >/dev/null 2>&1 || warn "Desktop: sudo ist nicht installiert – „--sudo“ wirkt erst mit: apt-get install sudo"
    else dsk_sudo_revoke; fi
    return 0
}
dsk_sudo_revoke() { gpasswd -d "$DSK_USER" sudo >/dev/null 2>&1 || true; }   # laufende Sitzungen behalten die Gruppe bis zur nächsten Anmeldung
dsk_sshd_text() { printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-desktop) – gn-desktop nur per Remotedesktop im GhostVPN, nie per SSH" "DenyUsers $DSK_USER"; }
dsk_sshd_reload() { if declare -F ssh_reload >/dev/null; then ssh_reload >/dev/null 2>&1; else sshd -t >/dev/null 2>&1 && { systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null; }; fi; }
dsk_sshd_apply() {   # SSH für gn-desktop sperren: bei PasswordAuthentication yes wäre sein Kennwort sonst ein öffentlicher Zugang am GhostVPN vorbei
    command -v sshd >/dev/null 2>&1 || return 0
    local want; want=$(dsk_sshd_text)
    [ -f "$DSK_SSHD" ] && [ "$(cat "$DSK_SSHD")" = "$want" ] && return 0
    install -d -m 0755 "$(dirname "$DSK_SSHD")"
    printf '%s\n' "$want" > "$DSK_SSHD.tmp" && chmod 0644 "$DSK_SSHD.tmp" && mv -f "$DSK_SSHD.tmp" "$DSK_SSHD" || { rm -f "$DSK_SSHD.tmp"; warn "Desktop: $DSK_SSHD ließ sich nicht schreiben"; return 1; }
    if ! dsk_sshd_reload; then
        rm -f "$DSK_SSHD"; dsk_sshd_reload || true
        warn "Desktop: sshd nahm „DenyUsers $DSK_USER“ nicht an (sshd -t) – Drop-in zurückgenommen; vor dem Kennwort prüfen: sshd -T | grep -i -e denyusers -e passwordauthentication"
        return 1
    fi
    { sshd -T 2>/dev/null || true; } | grep -iE "^denyusers .*\b$DSK_USER\b" >/dev/null \
        || warn "Desktop: sshd meldet „DenyUsers $DSK_USER“ nicht (Include von /etc/ssh/sshd_config.d fehlt?) – prüfen: sshd -T | grep -i denyusers"
    return 0
}
dsk_sshd_remove() { [ -e "$DSK_SSHD" ] || return 0; rm -f "$DSK_SSHD"; dsk_sshd_reload || warn "Desktop: sshd nach dem Entfernen von $DSK_SSHD nicht neu geladen – sshd -t"; }
dsk_xsession_write() {   # dsk_xsession_write xfce|kde → ~/.xsession startet die gewählte Oberfläche
    local h="$DSK_HOME_BASE/$DSK_USER"
    [ -d "$h" ] || return 0
    # als gn-desktop schreiben, nie als root: ein Symlink ~/.xsession → /etc/… würde sonst von root überschrieben und per chown übereignet
    # shellcheck disable=SC2016   # $1 gilt in der Unter-Shell
    printf '%s\n' "#!/bin/sh" "# erzeugt von ghostnode-root.sh (ghostnode desktop install) – startet die gewählte Oberfläche für xrdp" "exec $(dsk_session_cmd "$1")" \
        | runuser -u "$DSK_USER" -- sh -c 'umask 022; rm -f -- "$1" && cat > "$1" && chmod 0755 -- "$1"' sh "$h/.xsession" \
        || warn "Desktop: $h/.xsession ließ sich nicht schreiben"
    return 0
}

# ---------------------------------------------------------------- Laufzeit
dsk_stop() {   # stoppen, abschalten, maskieren – auch ein Paket-Update (deb-systemd-invoke) oder ein „systemctl start“ startet xrdp dann nicht
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl stop xrdp xrdp-sesman >/dev/null 2>&1 || true
        systemctl disable xrdp xrdp-sesman >/dev/null 2>&1 || true
        systemctl mask xrdp xrdp-sesman >/dev/null 2>&1 || true
    else svc stop xrdp >/dev/null 2>&1 || true; fi
}
dsk_start() {   # neu starten nur, wenn er nicht läuft oder sich etwas geändert hat (jeder Neustart von xrdp-sesman verwaist laufende Sitzungen)
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl unmask xrdp xrdp-sesman >/dev/null 2>&1 || true
        systemctl enable xrdp xrdp-sesman >/dev/null 2>&1 || true
        if [ "${DSK_CHANGED:-1}" = 0 ] && is_active xrdp; then return 0; fi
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
    local env=xfce sudo=0 a pkgs new='' pk
    for a in "${ARGS[@]:1}"; do case "$a" in
        kde|KDE|plasma) env=kde ;; xfce|XFCE) env=xfce ;; --sudo) sudo=1 ;;
        *) die "Aufruf: ghostnode desktop install [kde|xfce] [--sudo]"; return 1 ;; esac; done
    command -v apt-get >/dev/null 2>&1 || { die "GhostDesktop braucht Debian/Ubuntu (apt-get)."; return 1; }
    if ! declare -F vpn_installed >/dev/null || ! vpn_installed; then
        die "GhostDesktop ist nur über GhostVPN erreichbar – zuerst: ghostnode vpn install (dann ghostnode vpn peer add NAME --konto=BENUTZER)"; return 1
    fi
    step "GhostDesktop einrichten ($(dsk_name "$env"), nur über GhostVPN $(dsk_wg_ip):$DSK_PORT)"
    dsk_mem_warn "$env"
    DSK_CHANGED=0
    pkgs=$(dsk_pkgs "$env")
    for a in $pkgs; do dsk_pkg_installed "$a" || new="$new $a"; done   # nur selbst installierte Pakete entfernt „entfernen“ später wieder
    # VOR apt: Drop-in (nur mit GhostVPN, Netzfilter localhost + VPN) und Maske – das Paket startet xrdp sonst sofort mit seiner Vorgabe
    # (port=3389 → 0.0.0.0, AllowRootLogin=true), bis die Einstellungen unten greifen. dsk_run_apply hebt die Maske nur auf, wenn alles passt.
    dsk_dropin_write || { die "Drop-in für xrdp.service ließ sich nicht schreiben – nichts installiert."; return 1; }
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then systemctl mask xrdp xrdp-sesman >/dev/null 2>&1 || { die "xrdp ließ sich vor der Installation nicht maskieren – nichts installiert."; return 1; }; fi
    # shellcheck disable=SC2086   # Paketliste aus fester Tabelle
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends $pkgs >/dev/null || { die "Pakete ($pkgs) ließen sich nicht installieren."; return 1; }
    # shellcheck disable=SC2046,SC2086   # Wortlisten (geprüfte Paketnamen) bewusst getrennt
    pk=$(printf '%s\n' $(dsk_conf_get PAKETE) $new | awk 'NF && !s[$0]++' | paste -sd' ' - || true)
    # Server ohne Bildschirm: kein Anmeldemanager beim Start (spart RAM, sddm/lightdm drängen sich sonst vor)
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl set-default multi-user.target >/dev/null 2>&1 || true
        for a in sddm lightdm gdm3; do systemctl disable --now "$a" >/dev/null 2>&1 || true; done
    fi
    dsk_user_ensure "$sudo" || return 1
    dsk_sshd_apply || true   # Warnung genügt hier – „passwort“ verweigert, solange SSH für gn-desktop nicht gesperrt ist
    dsk_xsession_write "$env"
    dsk_xrdp_conf || { die "xrdp-Einstellungen ließen sich nicht schreiben."; return 1; }
    dsk_conf_write "$env" 1 "$sudo" "$pk"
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
        DSK_CHANGED=0
        dsk_xrdp_conf; dsk_dropin_write; dsk_f2b_apply
        if id "$DSK_USER" >/dev/null 2>&1; then dsk_sshd_apply; fi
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
    DSK_CHANGED=0
    dsk_conf_write "$(dsk_conf_get DESKTOP)" 1 "$(dsk_conf_get SUDO)"
    dsk_xrdp_conf && dsk_dropin_write && dsk_f2b_apply
    dsk_sshd_apply || true
    dsk_run_apply && ok "GhostDesktop an (RDP $(dsk_wg_ip):$DSK_PORT, nur GhostVPN)"
}
dsk_entfernen() {   # ghostnode desktop entfernen [--ja] [--mit-home]
    local ja=${YES:-0} home=0 a env pkgs x extra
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
    # nur Pakete, die „install“ selbst neu installiert hat (PAKETE) – und nur, wenn apt dabei nichts weiter mitnähme
    if dsk_conf_has PAKETE; then pkgs=$(dsk_conf_get PAKETE); else pkgs=$(dsk_pkgs "$env"); fi
    if [ -n "$pkgs" ]; then
        # shellcheck disable=SC2086
        if ! extra=$(dsk_purge_extra $pkgs); then warn "Desktop: Probelauf „apt-get -s purge“ fehlgeschlagen – Pakete bleiben (von Hand: apt-get purge $pkgs)"
        elif [ -n "$extra" ]; then warn "Desktop: apt würde zusätzlich entfernen: $extra – Pakete bleiben (prüfen, dann von Hand: apt-get purge $pkgs)"
        else
            # shellcheck disable=SC2086
            DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq $pkgs >/dev/null || warn "Desktop: Pakete nicht vollständig entfernt – apt-get purge $pkgs"
        fi
    fi
    if dpkg -s xrdp >/dev/null 2>&1; then
        # xrdp bleibt (war schon vorher da oder Entfernen übersprungen): Urstand der Einstellungen zurück, Dienst bleibt maskiert
        [ -f "$DSK_XRDP_INI.gn-orig" ] && cat "$DSK_XRDP_INI.gn-orig" > "$DSK_XRDP_INI"
        [ -f "$DSK_SESMAN_INI.gn-orig" ] && cat "$DSK_SESMAN_INI.gn-orig" > "$DSK_SESMAN_INI"
        warn "Desktop: xrdp bleibt installiert – Einstellungen auf den Stand vor GhostDesktop, Dienst maskiert (bewusst wieder an: systemctl unmask xrdp xrdp-sesman)"
    elif [ "${HAS_SYSTEMD:-1}" = 1 ]; then systemctl unmask xrdp xrdp-sesman >/dev/null 2>&1 || true; fi
    rm -f "$DSK_XRDP_INI.gn-orig" "$DSK_SESMAN_INI.gn-orig"
    dsk_sudo_revoke
    if [ "$home" = 1 ]; then
        if userdel -r "$DSK_USER" >/dev/null 2>&1; then dsk_sshd_remove; else warn "Desktop: Benutzer $DSK_USER nicht gelöscht"; fi
    else passwd -l "$DSK_USER" >/dev/null 2>&1 || true; fi   # SSH-Sperre (DenyUsers) bleibt, solange es den Benutzer gibt
    rm -f "$DSK_CONF"
    ok "GhostDesktop entfernt$([ "$home" = 1 ] && echo " (inkl. Home von $DSK_USER)" || echo " – Benutzer $DSK_USER und sein Home bleiben (gesperrt); mit --mit-home löschen")"
    echo "  Hinweis: ungenutzte Abhängigkeiten räumt  apt-get autoremove  auf (bewusst nicht automatisch)."
}
dsk_purge_extra() {   # dsk_purge_extra PAKET… → Pakete, die „apt-get purge PAKET…“ zusätzlich entfernen würde (Probelauf); Rückgabe 1 = Probelauf scheiterte
    local sim; sim=$(apt-get -s purge "$@" 2>/dev/null | awk '/^(Purg|Remv) / { sub(/:.*/, "", $2); print $2 }') || return 1
    # shellcheck disable=SC2086
    printf '%s\n' $sim | grep -vxF -f <(printf '%s\n' "$@") | paste -sd' ' - || true
}
dsk_passwort() {   # ghostnode desktop passwort [--stdin] – verdeckte Eingabe; nie in argv/Protokoll
    dsk_installed || { die "GhostDesktop ist nicht eingerichtet – ghostnode desktop install"; return 1; }
    id "$DSK_USER" >/dev/null 2>&1 || { die "Benutzer $DSK_USER fehlt – ghostnode desktop install"; return 1; }
    dsk_sshd_apply || { die "SSH für $DSK_USER ließ sich nicht sperren – ohne diese Sperre kein Kennwort (es wäre sonst per SSH von außen nutzbar)."; return 1; }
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
dsk_port_conf_ok() {   # 0 = xrdp.ini hat genau eine aktive port-Zeile in [Globals], und die nennt die WireGuard-Adresse
    [ "$(awk '/^\[/ { g = ($0 == "[Globals]") } g && /^[ \t]*port[ \t]*=/' "$DSK_XRDP_INI" 2>/dev/null)" = "port=tcp://$(dsk_wg_ip):$DSK_PORT" ]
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
    if dsk_port_conf_ok; then echo "    ✔ xrdp.ini: port=tcp://$(dsk_wg_ip):$DSK_PORT"; else echo "    ✖ xrdp.ini lauscht nicht (nur) auf $(dsk_wg_ip) (Paket-Update?) – ghostnode update"; fi
    if [ -e "$DSK_SSHD" ] || ! command -v sshd >/dev/null 2>&1; then echo "    ✔ SSH für $DSK_USER gesperrt"; else echo "    ✖ SSH-Sperre für $DSK_USER fehlt ($DSK_SSHD) – ghostnode update"; fi
    grep -q '^AllowRootLogin=false' "$DSK_SESMAN_INI" 2>/dev/null && echo "    ✔ root-Anmeldung gesperrt" || echo "    ✖ AllowRootLogin=false fehlt in $DSK_SESMAN_INI – ghostnode update"
}
dsk_check() {   # in „ghostnode check“: nur wenn eingerichtet
    dsk_installed || return 0
    local an env; an=$(dsk_conf_get AN); env=$(dsk_conf_get DESKTOP)
    if [ "$an" != 1 ]; then ok "GhostDesktop: aus ($(dsk_name "$env"), Pakete installiert)"; return 0; fi
    if dsk_lockdown_active; then ok "GhostDesktop: im Lockdown aus"; return 0; fi
    dsk_listen_ok && ok "GhostDesktop: an ($(dsk_name "$env")), RDP nur auf $(dsk_wg_ip) (GhostVPN)" || fail "GhostDesktop: Port $DSK_PORT lauscht außerhalb des GhostVPN – ghostnode update"
    is_active xrdp || fail "GhostDesktop: xrdp läuft nicht – ghostnode desktop status"
    dsk_port_conf_ok || fail "GhostDesktop: xrdp.ini nennt nicht port=tcp://$(dsk_wg_ip):$DSK_PORT (Paket-Update?) – ghostnode update"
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
