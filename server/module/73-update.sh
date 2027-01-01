# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-update: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-update (ghostnode update <dienst> | dienste | server – Besitzerin, 2026-12-18, #86: „nur Dienste, keine Server-Sachen“)
# Tests: tools/tests/server_root_test.sh (Abschnitt „update <dienst>“), Attrappen für alle Module.
#   ghostnode update                 alles wie bisher (Dienste UND – wo ein Dienst es braucht – Pakete)
#   ghostnode update dienste         alle Dienste wie „<dienst> update“ (auch Pixelfed/GhostChat/Darkroom auf den gepinnten Stand), nie apt update/upgrade (fehlende Pakete eines Dienstes werden nachinstalliert, nie hochgezogen)
#   ghostnode update <dienst>        genau einen Dienst: dieselbe Funktion wie „ghostnode <dienst> update“ (mit Backup/Prüfungen/Rücknahme des Moduls), kein apt
#   ghostnode update server          NUR Systempakete (apt update + upgrade, unbeaufsichtigt, Hinweis auf Neustart) – keine Dienste, kein Git
# Namen: feste Liste UPD_DIENSTE (Groß/Klein egal) + Aliase und Ghost-Namen in upd_kanon. Der Agent (Auftrag „update_dienst“) kennt dieselbe
# Liste als Erlaubt-Liste (ghostnode-agent.py UPD_DIENSTE) – ein Test vergleicht beide.
UPD_DIENSTE=(webseite bot lavalink nexus-live hyperate mumble pma mastodon pixelfed darkroom matrix nextcloud cryptpad mailcow pelican wings nitter socialapi mcp instagram fdroid sylvan dns zweitdomain webmail postfach freigabe upload videocheck gamehub push sky labels code ghostlive translate tts)
UPD_REBOOT_FILE=${UPD_REBOOT_FILE:-/var/run/reboot-required}

# während „update dienst/dienste“ kein Systempaket anfassen: update/upgrade/autoremove … werden übersprungen (Hinweis), „install“ nur für noch
# FEHLENDE Pakete (nie ein Hochziehen bereits installierter) – die Funktion fängt jeden direkten apt-get-Aufruf der Module ab.
apt-get() {
    if [ "${GN_UPD_KEIN_APT:-0}" != 1 ]; then command apt-get "$@"; return; fi
    local a sub='' p; local -a pk=() miss=()
    for a in "$@"; do
        case "$a" in
            -s|--simulate|--just-print|--dry-run|-f|--fix-broken|-h|--help) command apt-get "$@"; return ;;   # lesend/Reparatur: unverändert
            -*) ;;
            *) if [ -z "$sub" ]; then sub=$a; else pk+=("$a"); fi ;;
        esac
    done
    if [ "$sub" != install ]; then warn "apt-get $sub übersprungen (nur Dienste-Update – Systempakete: ghostnode update server)"; return 0; fi
    for p in "${pk[@]}"; do dpkg -s "${p%%[=/]*}" >/dev/null 2>&1 || miss+=("$p"); done
    [ "${#miss[@]}" -gt 0 ] || return 0
    command apt-get install -y -qq "${miss[@]}"
}

upd_kanon() {   # upd_kanon NAME → fester Name (leer = unbekannt); Groß/Klein egal, Ghost-Namen als Alias
    local n=${1,,}
    case "$n" in
        webseite|web|website|site|ghostnode) echo webseite ;;
        bot|discord|discordbot|ghostbot) echo bot ;;
        lavalink|musik|music) echo lavalink ;;
        nexus-live|nexuslive|live) echo nexus-live ;;
        hyperate|hr|hyperate-relay) echo hyperate ;;
        mumble|voice|ghostvoice|sprache) echo mumble ;;
        pma|phpmyadmin) echo pma ;;
        mastodon|social|socials|ghostsocials) echo mastodon ;;
        pixelfed|pixel|ghostpictures|bilder) echo pixelfed ;;
        darkroom|ghoststrip|strip) echo darkroom ;;
        matrix|chat|ghostchat) echo matrix ;;
        nextcloud|nc|cloud|ghostcloud) echo nextcloud ;;
        cryptpad|docs|ghostpad|dokumente) echo cryptpad ;;
        mailcow|mail|ghostmail) echo mailcow ;;
        pelican|panel|ghostservers|gameserver) echo pelican ;;
        wings|wing|knoten) echo wings ;;
        nitter|ghostx) echo nitter ;;
        socialapi|social-api|ghostsocial-api|ghostsocialapi|webcache) echo socialapi ;;
        mcp) echo mcp ;;
        instagram|ig) echo instagram ;;
        fdroid|f-droid) echo fdroid ;;
        sylvan|sylvanclub) echo sylvan ;;
        dns|nameserver) echo dns ;;
        zweitdomain|zweit-domain) echo zweitdomain ;;
        webmail|roundcube) echo webmail ;;
        postfach|postbox) echo postfach ;;
        freigabe) echo freigabe ;;
        upload|ghostdrop) echo upload ;;
        videocheck|video-hilfe) echo videocheck ;;
        gamehub|ghostgames|spiele) echo gamehub ;;
        push|ghostpush|ntfy) echo push ;;
        sky|ghostsky|pds|bluesky) echo sky ;;
        labels|ghostlabels) echo labels ;;
        code|ghostcode|forgejo) echo code ;;
        ghostlive|owncast|stream) echo ghostlive ;;
        translate|ghosttranslate|libretranslate) echo translate ;;
        tts|ghosttts|piper|vorlesen) echo tts ;;
    esac
}
upd_namen() {   # alle Namen für Hilfe + Tab-Vervollständigung (Leerzeichen getrennt): Formen, feste Namen, Ghost-Namen
    echo "server dienste ${UPD_DIENSTE[*]} ghostbot ghostvoice ghostsocials ghostpictures ghoststrip ghostchat ghostcloud ghostpad ghostmail ghostservers ghostx ghostdrop ghostgames ghostpush ghostsky ghostlabels ghostcode ghosttranslate ghosttts"
}
upd_ziel_lesen() {   # liest das Ziel aus ARGS → UPD_ZIEL: '' (alles) | server | dienste | fester Dienstname; Unbekanntes → Abbruch mit Liste
    local a n=0 first=''
    for a in "${ARGS[@]+"${ARGS[@]}"}"; do
        case "$a" in -*) ;; *) n=$((n + 1)); [ -n "$first" ] || first=$a ;; esac
    done
    UPD_ZIEL=''
    [ "$n" -gt 0 ] || return 0
    [ "$n" = 1 ] || die "ghostnode update nimmt höchstens ein Ziel (gefunden: $n). Möglich: server | dienste | <dienst> – Liste: ghostnode update --help"
    case "${first,,}" in
        alles|all) UPD_ZIEL=''; return 0 ;;
        server|system|pakete) UPD_ZIEL=server; return 0 ;;
        dienste|dienst-alle|services) UPD_ZIEL=dienste; return 0 ;;
    esac
    UPD_ZIEL=$(upd_kanon "$first")
    [ -n "$UPD_ZIEL" ] || die "Unbekannter Dienst „$first“. Möglich: server (nur Systempakete), dienste (alle Dienste, ohne Pakete) oder ein Dienst: ${UPD_DIENSTE[*]} (auch Ghost-Namen wie GhostSocials, GhostChat, GhostCloud, GhostMail, GhostPad, GhostServers)."
}
upd_fn() { declare -F "$1" >/dev/null && "$@"; }   # Prädikat nur, wenn die Funktion geladen ist
upd_installiert() {   # upd_installiert DIENST → 0, wenn dieser Dienst auf diesem Server eingerichtet/eingeschaltet ist
    case "$1" in
        webseite|pma|freigabe|upload) want web ;;
        bot) want bot ;;
        lavalink) want bot && [[ ",$SKIP," != *",music,"* ]] ;;
        nexus-live|videocheck|gamehub) want web && [ "$RUN_MODE" = systemd ] ;;
        hyperate) want hr ;;
        mumble) want voice ;;
        mastodon) upd_fn mstdn_installed ;;
        pixelfed) upd_fn pxf_installed ;;
        darkroom) upd_fn dr_installed ;;
        matrix) upd_fn mx_installed ;;
        nextcloud) upd_fn nc_installed ;;
        cryptpad) upd_fn docs_installed ;;
        mailcow) upd_fn mcow_installed ;;
        pelican) upd_fn pel_installed ;;
        wings) upd_fn wng_installed || upd_fn pel_installed ;;
        nitter) upd_fn nit_installed ;;
        socialapi) upd_fn sa_installed ;;
        mcp) upd_fn mcp_installed ;;
        instagram) upd_fn ig_configured ;;
        fdroid) upd_fn fd_enabled ;;
        sylvan) upd_fn syl_installed ;;
        dns) upd_fn dns_installed ;;
        zweitdomain) upd_fn zd_enabled ;;
        webmail) want web && want postfach && declare -F mp_update >/dev/null && upd_fn rcw_on ;;
        postfach) want web && want postfach ;;
        push) upd_fn push_installed ;;
        sky) upd_fn sky_installed ;;
        labels) upd_fn lb_installed ;;
        code) upd_fn ghc_installed ;;
        ghostlive) upd_fn glive_installed ;;
        translate) want web && upd_fn gtr_installed ;;
        tts) upd_fn gtts_installed ;;
        *) return 1 ;;
    esac
}
upd_run_webseite() {   # Code der Webseite holen (Pin nur nach Passkey-Freigabe), Rechte, OPcache, Lizenz-Schlüssel, Voice-Werte – dieselben Schritte wie „ghostnode update“
    local rc=0
    step "Webseite"; GN_GIT_PIN=webseite gn_git_update "$WEB_DIR" || rc=$?   # ⬆️ Pin: nur nach Passkey-Freigabe (gn-update-agent)
    case $rc in 0) ok "aktuell: $GN_GIT_INFO" ;; 2) warn "Webseite bleibt: $GN_GIT_INFO" ;; *) die "Update der Webseite fehlgeschlagen: $GN_GIT_INFO" ;; esac
    code_perms "$WEB_DIR" "data:$APP_USER" "uploads:$APP_USER"; svc reload apache2 || true
    tempo_load; tempo_deploy_reset || true   # ⚡ OPcache (schnelle Stufe prüft keine Dateien): nach neuem Code PHP-FPM neu laden
    setup_lic_key   # 9.0: Lizenz-Schlüssel der Webseite (idempotent, nie überschrieben)
    voice_web_env   # Voice 2.0: Sprach-Host + Schlüssel für die Webseite (nur bei Änderung neu laden)
    if declare -F lnk_apache_migrate >/dev/null; then lnk_apache_migrate || true; fi   # 🔗 GhostLinks-Scanner: Kamera nur für links.php
    setup_beweis_key   # Schlüsselpaar zum Versiegeln (idempotent, der private wird nie ersetzt)
    web_sozapi_migrate || true   # eigener Pool + Apache-Zeile für sozapi.php (nach voice_web_env: der Pool übernimmt dessen Umgebung)
    web_php_fehlt_migrate || true   # fehlende .php → normale Fehlerseite statt „File not found.“
    [ "${FRONT:-nginx}" = nginx ] && { nginx_front_migrate || warn "nginx: Nachweis „über nginx“ nicht nachgezogen – GhostVPN zählt bis dahin nicht (normale Anmeldung mit 2FA geht weiter)."; }   # 🛡 Geheimnis + alle Wege zur Webseite (idempotent)
    return 0
}
upd_run() {   # upd_run DIENST → führt genau den Update-Teil des Moduls aus (Rückgabe 0 = gut); jeweils dieselbe Funktion wie in „ghostnode update“
    case "$1" in
        webseite) upd_run_webseite ;;
        bot|lavalink) setup_bot ;;   # Musik (Lavalink, yt-dlp) gehört zu setup_bot – ein Aufruf bringt beides auf den Stand
        nexus-live) setup_live ;;
        hyperate) setup_hr ;;
        mumble) voice_secrets_ensure; voice_update ;;
        pma) setup_pma ;;
        mastodon) ( mstdn_install ) ;;
        pixelfed) ( pxf_install update ) ;;   # = „ghostnode pixelfed update“ (Backup, Sicherungspunkt, Rücknahme)
        darkroom) dr_run pxf_install update ;;   # = „ghostnode darkroom update“
        matrix) ( mx_install update ) ;;      # = „ghostnode matrix update“ (Backup vorher)
        nextcloud) ( nc_install ) ;;
        cryptpad) ( docs_install ) ;;
        mailcow) ( mcow_install ) ;;
        pelican) ( pel_install ) ;;
        wings) if upd_fn wng_only; then wng_update; else ( pel_install ); fi ;;   # neben dem Panel gehört Wings zu pel_install (feste Version, Backup vorher)
        nitter) ( nit_install ) ;;
        socialapi) sa_update ;;
        mcp) mcp_update ;;
        instagram) ig_update ;;
        fdroid) fd_update ;;
        sylvan) ( syl_install ) ;;
        dns) ( dns_update ) ;;
        zweitdomain) ( zd_update ) ;;
        webmail) mp_update ;;
        postfach) setup_postbox ;;
        freigabe) upk_web_setup ;;
        upload) upl_web_setup ;;
        videocheck) vchk_auto ;;
        gamehub) gh_auto ;;
        push) ( push_install ) ;;
        sky) ( sky_install ) ;;
        labels) ( lb_update ) ;;
        code) ( ghc_install ) ;;
        ghostlive) ( glive_install ) ;;
        translate) ( gtr_install ) ;;
        tts) ( gtts_install ) ;;
        *) return 1 ;;
    esac
}
upd_dienst() {   # upd_dienst DIENST – genau ein Dienst, kein apt
    local k=$1 rc=0
    if ! upd_installiert "$k"; then
        echo "ℹ Dienst „$k“ ist auf diesem Server nicht eingerichtet (oder abgeschaltet) – nichts getan. Einrichten: ghostnode $k install (bzw. ghostnode install)."
        return 0
    fi
    [ -n "${GN_UNSIGNED_WHY:-}" ] && [ -z "${GN_SELF_UPDATED:-}" ] && warn "$GN_UNSIGNED_WHY"
    zs_start update
    self_update update   # Installer-Script (feste Versionen stehen darin) – wie bei „ghostnode update“; danach geht es mit der neuen Fassung weiter
    GN_UPD_KEIN_APT=1
    step "Dienst „$k“ aktualisieren (ohne Systempakete)"
    upd_run "$k" || rc=$?
    GN_UPD_KEIN_APT=0
    if [ "$rc" = 0 ]; then ok "Dienst „$k“ aktualisiert"; zs_ok; return 0; fi
    warn "Dienst „$k“: Update fehlgeschlagen oder übersprungen (Code $rc) – Details oben; Status: ghostnode $k status"
    return 1
}
upd_server() {   # ghostnode update server: NUR Systempakete (keine Dienste, kein Git, kein Selbst-Update)
    local i=0 rc=0
    step "Systempakete (apt update + upgrade)"
    while { command -v fuser >/dev/null && fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock >/dev/null 2>&1; } || pgrep -x 'apt|apt-get|dpkg|unattended-upgr' >/dev/null; do
        [ $i = 0 ] && echo "  … warte auf laufende System-Updates"; i=$((i + 1)); [ $i -gt 120 ] && die "Paketverwaltung blockiert."; sleep "${UPD_WAIT:-5}"
    done
    DEBIAN_FRONTEND=noninteractive command apt-get update -q || die "apt update fehlgeschlagen – nichts eingespielt."
    DEBIAN_FRONTEND=noninteractive command apt-get -y -q -o Dpkg::Options::=--force-confold -o Dpkg::Options::=--force-confdef upgrade || rc=$?
    [ "$rc" = 0 ] || die "apt upgrade fehlgeschlagen (Code $rc) – Details oben; danach: dpkg --configure -a"
    ok "Systempakete aktuell (Dienste unverändert – einzelner Dienst: ghostnode update <dienst>)"
    if [ -e "$UPD_REBOOT_FILE" ]; then warn "Neustart nötig ($UPD_REBOOT_FILE): ein Kernel/Systempaket wurde erneuert – bei Gelegenheit neu starten (Webseite/Dienste sind dann kurz weg)."; fi
}
# <<< gn-update
