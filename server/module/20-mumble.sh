# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mumble: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-mumble (Mumble-Sprachserver einrichten (setup_voice) – Ice/Auth-Teile stehen in gn-voice)
setup_voice() {
    step "Mumble-Sprachserver ($VOICE_HOST)"
    if [ "$PTERO" = 1 ]; then
        ok "Pterodactyl erkannt → im Panel einen Server mit dem mitgelieferten Egg „Mumble Server“ (Nest „Voice Servers“) anlegen,"
        ok "Zuweisung <Server-IP>:64738, DNS $VOICE_HOST auf diese IP. Mumble verbindet direkt (ohne nginx); Docker-Ports gehen an ufw vorbei."
        ok "Voice 2.0 (Anmeldung mit GhostNode-Konto) braucht Ice und läuft dort nicht – nur mit dem direkten Dienst."
        return 0
    fi
    need_port 64738 mumble-server murmurd
    install_quiet mumble-server   # nicht sofort starten (sonst erzeugt Mumble ein SuperUser-Passwort und schreibt es ins Protokoll)
    local ini bin
    ini=$(mumble_ini_path)
    bin=$(command -v mumble-server || command -v murmurd || echo /usr/sbin/murmurd)
    [ -f "$ini.orig" ] || cp "$ini" "$ini.orig"
    setini() { if grep -qE "^;?$1=" "$ini"; then sed -i "s|^;\?$1=.*|$1=$2|" "$ini"; else echo "$1=$2" >> "$ini"; fi; }
    setini port 64738
    setini users 100
    setini bandwidth 72000
    setini registerName "GhostNode"
    setini welcometext "\"<b>Willkommen bei GhostNode</b> – sei nett zueinander 💙\""
    setini allowhtml true
    # Voice 2.0: Ice nur lokal + Geheimnis, Serverpasswort (zweite Sperre) – Werte über die Umgebung, nicht über sed/Kommandozeile
    voice_ice_config "$ini" || true
    mumble_tls "$ini" || true
    # SuperUser-Passwort setzen (Verwaltung im Mumble-Client: als „SuperUser“ anmelden) – über stdin (-readsupw), damit es nie in der
    # Prozessliste oder einem Protokoll steht; vor dem Start, damit Mumble kein eigenes Zufallspasswort erzeugt und ins Protokoll schreibt
    mumble_supw() { printf '%s\n' "$MUMBLE_SUPW" | runuser -u mumble-server -- "$bin" -ini "$ini" -readsupw >/dev/null 2>&1; }
    mumble_supw_root() { printf '%s\n' "$MUMBLE_SUPW" | "$bin" -ini "$ini" -readsupw >/dev/null 2>&1; }   # erst nach dem Start (Datenbank gehört dann schon mumble-server)
    mumble_supw || { svc enable mumble-server; svc restart mumble-server; sleep 2; mumble_supw || mumble_supw_root; } \
        || warn "SuperUser-Passwort ließ sich nicht setzen – später: $bin -ini $ini -readsupw (Passwort steht in $CRED)"
    svc enable mumble-server; svc restart mumble-server
    ok "Mumble auf Port 64738 (TCP/UDP), Ice nur 127.0.0.1$([ -n "${MUMBLE_PASS:-}" ] && echo ', eigenes Serverpasswort' || echo ', Serverpasswort zufällig (niemandem bekannt)')$([ -s "$MUMBLE_TLS/fullchain.pem" ] && echo ', Zertifikat von Lets Encrypt'); SuperUser-Passwort in $CRED"
    setup_mumble_auth
}
# <<< gn-mumble
