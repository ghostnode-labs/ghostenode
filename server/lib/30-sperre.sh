# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 30-sperre: want (welche Teile laufen) und globale Sperre (S1, gn_lock*).
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

want() {   # want <teil> → läuft dieser Teil?
    local p=$1
    [[ ",$SKIP," == *",$p,"* ]] && return 1
    [ -z "$ONLY" ] && return 0
    [[ ",$ONLY," == *",$p,"* ]]
}

# ---------------------------------------------------------------- globale Sperre (S1)
# Befehle, die etwas verändern, laufen nie gleichzeitig: flock auf $GN_LOCK_FILE (fd 200), frei beim Ende des Prozesses.
# Ein zweiter Lauf wartet bis zu GN_LOCK_WAIT Sekunden (--warten=SEK, Standard 600) und bricht dann mit Code 75 ab („läuft schon“).
# Selbst-Update (exec) und Aufrufe aus einem gesperrten Lauf erben fd 200 und damit die Sperre – kein Warten auf sich selbst.
GN_LOCK_FILE=${GN_LOCK_FILE:-/run/ghostnode.lock}
GN_LOCK_FD=200
gn_lock_readonly() {   # 0 = Befehl liest nur (keine Sperre) – feste Liste, alles andere sperrt
    local sub=${ARGS[0]:-}
    case "$CMD" in
        -h|--help|help|hilfe|'?'|check|bericht|report|crons|scripts|ui-katalog|ui-status|logs|protokolle) return 0 ;;
        admindl) case "$sub" in ''|status|check) return 0 ;; esac; return 1 ;;   # ⬇ geschützte Downloads: Zustand/Prüfung nur lesen
        bot) case "$sub:${ARGS[1]:-status}" in heimserver:status|raeume:status) return 0 ;; esac; return 1 ;;   # Heim-Server des Bots: Zustand nur lesen
        tempo) case "$sub" in ''|status|check|pruefen|prüfen|messen) return 0 ;; esac; return 1 ;;
        mastodon|social) case "$sub:${ARGS[1]:-status}" in fetcher:status|fedifetcher:status) return 0 ;; esac ;;   # 🤖 FediFetcher-Zustand nur lesen
        motd|anmeldebild) case "$sub" in ''|status|vorschau|preview|test) return 0 ;; esac; return 1 ;;   # 🪧 Anmeldebild: Zustand/Vorschau nur lesen
        videocheck|video-hilfe) case "$sub" in ''|status|test|pruefen|prüfen) return 0 ;; esac; return 1 ;;   # 🎥 Video-Hilfe: Zustand/Selbsttest nur lesen
        loginip|login-ip) case "$sub" in ''|status|test|pruefen|prüfen) return 0 ;; esac; return 1 ;;   # 🔐 Login-IP: Zustand/Selbsttest nur lesen
        medien-telegram) case "$sub" in ''|status|login|kanaele) return 0 ;; esac; return 1 ;;   # Telegram-Medien: Zustand lesen; login/kanaele warten auf Eingaben und ändern nur eigene Dateien
        konto-dienste) return 0 ;;   # Kontolöschung in den Diensten: eigene Sperre ($KDL_LOCK) – eine lange Löschung hält nie Updates auf
        lockdown) return 0 ;;   # 🚨 Lockdown: eigene Sperre ($LD_LOCK) – im Notfall nie hinter einem laufenden Update warten
        vpn|ghostvpn) case "$sub:${ARGS[1]:-}" in :*|status:*|peer:list|peer:liste|sync:*|abgleich:*|wand:*|notfallcode:*|schutz:*|modus:*) return 0 ;; esac; return 1 ;;   # 🛡 GhostVPN: lesen; sync hat eine eigene Sperre (/run/ghostnode-vpn.lock); wand/notfallcode/schutz ändern nur die Webseite – der Notweg wartet nie auf ein Update
        voice|ghostvoice) case "$sub:${ARGS[1]:-status}" in web:status) return 0 ;; esac; return 1 ;;   # 🎙 Sprachraum im Browser: Zustand nur lesen
        links|ghostlinks) case "$sub:${ARGS[1]:-liste}" in name:liste|name:list|namen:liste|namen:list) return 0 ;; esac ;;   # 🔗 Namensliste nur lesen
        gchat) case "$sub" in ''|status) return 0 ;; esac; return 1 ;;   # 💬 Browser-Chat: Zustand nur lesen
        ghostlive) case "$sub:${ARGS[1]:-}" in :*|status:*|check:*|logs:*|stop:*|stopp:*|senden:|senden:aus|schluessel:|schluessel:status|schluessel:loeschen) return 0 ;; esac; return 1 ;;   # 🔴 GhostLive: Zustand nur lesen; Not-Stopp und „senden aus“ warten nie auf die Sperre
        code) case "$sub:${ARGS[1]:-}" in :*|status:*|check:*|logs:*|mirror:status|mirror:) return 0 ;; esac; return 1 ;;   # 🗃️ GhostCode: Zustand/Selbsttest/Protokoll nur lesen
        search) case "$sub" in ''|status|check|logs) return 0 ;; esac; return 1 ;;   # 🔍 GhostSearch: Zustand/Selbsttest/Protokoll nur lesen
        translate) case "$sub:${ARGS[1]:-}" in :*|status:*|check:*|test:*|logs:*|sprachen:|sprachen:liste) return 0 ;; esac; return 1 ;;   # 🌍 GhostTranslate: Zustand/Selbsttest/Liste nur lesen
        tts) case "$sub:${ARGS[1]:-}" in :*|status:*|check:*|test:*|logs:*|stimmen:|stimmen:liste) return 0 ;; esac; return 1 ;;   # 🔊 GhostTTS: Zustand/Selbsttest/Liste nur lesen
        push) case "$sub" in ''|status|check|test) return 0 ;; esac; return 1 ;;   # 🔔 GhostPush: Zustand/Selbsttest nur lesen, Testmeldung
        labels) case "$sub" in ''|status|check) return 0 ;; esac; return 1 ;;   # 🏷 GhostLabels: Zustand/Selbsttest nur lesen („werte auto“ überspringt still, wenn ghostnode läuft)
        sky) case "$sub:${ARGS[1]:-}" in :*|status:*|check:*|konto:|konto:liste|konto:list) return 0 ;; esac; return 1 ;;   # 🌤 GhostSky: Zustand/Selbsttest/Kontenliste nur lesen
        gamehub|spiele) case "$sub" in ''|status|import|news) return 0 ;; esac; return 1 ;;   # 🎮 Game Hub: Zustand lesen; Import/News ändern nur die Daten der Webseite (eigene Sperre im PHP-Skript, laufen Minuten) – nie die globale halten
        movie|film) case "$sub" in ''|status|test|pruefen|prüfen) return 0 ;; esac; return 1 ;;   # 🎬 GhostMovie: Zustand/Schlüsselprüfung nur lesen
        waechter|watchdog) case "$sub" in ''|status|pruefen|prüfen|run|hilfe|help|liste|list) return 0 ;; esac; return 1 ;;
        nextcloud|nc) case "$sub" in werkzeug|tool)   # ☁️ Nextcloud-Werkzeuge: lesende ohne Sperre; lange Hintergrund-Läufe nehmen ihre eigene (nc_tool_lock)
            [ -n "${GN_NCT_BG:-}" ] && return 0
            case "${ARGS[1]:-liste}" in liste|hilfe|help|hintergrund|status|pruefen|apps|app_updates|benutzer|benutzer_info|gruppen|log|jobs|extern|zweifaktor_status) return 0 ;;
                appstore) [ "${ARGS[2]:-}" = status ] && return 0 ;; esac
            return 1 ;; esac ;;
        pixelfed|pixel) case "$sub" in wache) return 0 ;; esac ;;   # 📸 Not-Aus-Wache (jede Minute): eigene Sperre /run/ghostnode-pixelfed.lock – nie hinter einem langen Update warten
        darkroom) case "$sub" in wache) return 0 ;; esac ;;
        matrix|chat|ghostchat) case "$sub" in wache|strip|18) return 0 ;; anrufe|anruf|calls) [ "${ARGS[1]:-status}" = status ] && return 0 ;; bruecke|bruecken) case "${ARGS[1]:-status}" in auto|status) return 0 ;; esac ;; esac ;;   # 💬 Not-Aus-Wache von GhostChat (jede Minute): eigene Sperre /run/ghostnode-matrix.lock; 🔞-Räume (strip, jede Minute – Not-Aus ≤ 1 min auch während eines Updates): eigene Sperre /run/ghostnode-matrix-strip.lock; 🔗 Brücken-Wache (bruecke auto, jede Minute): eigene Sperre /run/ghostnode-matrix-bruecke.lock   # 🔞 Not-Aus-Wache des Darkroom (jede Minute): eigene Sperre /run/ghostnode-darkroom.lock
        speicher|zusatzspeicher) case "$sub:${ARGS[1]:-status}" in import:status|import:hilfe|import:help|import:lauf) return 0 ;; esac ;;   # 📥 Import: eigene Sperre (läuft Tage – nie die globale halten)
    esac
    case "$sub" in status|liste|list|ziele|targets|logs|log) return 0 ;; esac
    case "$CMD:$sub" in
        versionen:pruefen|versionen:check|versions:pruefen|versions:check|dns:pruefen|dns:prüfen|dns:check|nameserver:pruefen|nameserver:prüfen|nameserver:check) return 0 ;;
        backup:pruefen|backup:prüfen|backup:verify|backup:test|backup:loeschprotokoll|mail:check|mail:pruefen|mail:prüfen|mailserver:check|mailserver:pruefen|mailserver:prüfen) return 0 ;;
    esac
    return 1
}
gn_lock_tick() {   # 0 = regelmäßiger Hintergrund-Lauf (Agent/Wächter, jede Minute): bei laufender Sperre still überspringen statt warten
    local a
    case "$CMD:${ARGS[0]:-}" in dns:export|nameserver:export|speicher:waechter|zusatzspeicher:waechter|sso:admin-sync|firewall:tick|fw:tick) return 0 ;; esac
    for a in "${ARGS[@]}"; do [ "$a" = auto ] && return 0; done   # mastodon/avatare/bann auto, pelican grenzen auto, mastodon sperrliste auto
    return 1
}
gn_lock_info() {   # wer hält die Sperre? „PID 123: update, seit 04:41“
    local pid c t
    read -r pid c t < "$GN_LOCK_FILE" 2>/dev/null || true
    [[ "${pid:-}" =~ ^[0-9]+$ ]] || { echo "unbekannt"; return 0; }
    printf 'PID %s: %s, seit %s%s' "$pid" "${c:-?}" "$( [[ "${t:-}" =~ ^[0-9]+$ ]] && date -d "@$t" '+%H:%M' 2>/dev/null || echo '?')" \
        "$(kill -0 "$pid" 2>/dev/null || echo ' – Prozess beendet, ein von ihm gestarteter Prozess hält die Sperre noch')"
}
gn_lock() {   # globale Sperre für verändernde Befehle holen (Lesebefehle: sofort zurück)
    gn_lock_readonly && return 0
    command -v flock >/dev/null 2>&1 || { echo "⚠ flock fehlt (util-linux) – ohne globale Sperre weiter." >&2; return 0; }
    local w=${GN_LOCK_WAIT:-}
    if [ -z "$w" ]; then if gn_lock_tick; then w=0; else w=600; fi; fi
    [[ "$w" =~ ^[0-9]{1,6}$ ]] || die "--warten=SEK bzw. GN_LOCK_WAIT: Sekunden als Zahl (0 = nicht warten), nicht „$w“."
    # geerbt: Selbst-Update per exec, migrate → install, oder ein Aufruf aus einem gesperrten Lauf (gleiche offene Datei = Sperre schon unser)
    if [ -e "/proc/$$/fd/$GN_LOCK_FD" ] && [ "/proc/$$/fd/$GN_LOCK_FD" -ef "$GN_LOCK_FILE" ] && flock -n "$GN_LOCK_FD" 2>/dev/null; then return 0; fi
    if [ -L "$GN_LOCK_FILE" ]; then die "Sperrdatei $GN_LOCK_FILE ist eine Verknüpfung – bitte prüfen und löschen."; fi
    if ! { ( umask 077; : >> "$GN_LOCK_FILE" ) && exec 200<> "$GN_LOCK_FILE"; } 2>/dev/null; then
        echo "⚠ Sperrdatei $GN_LOCK_FILE nicht nutzbar – ohne globale Sperre weiter." >&2; return 0
    fi
    chmod 600 "$GN_LOCK_FILE" 2>/dev/null || true   # nur root öffnet sie – sonst könnte ein Benutzer die Sperre dauerhaft festhalten
    if ! flock -n "$GN_LOCK_FD"; then
        if [ "$w" = 0 ] && [ -z "${GN_LOCK_WAIT:-}" ]; then echo "Übersprungen: ein anderer ghostnode-Lauf ist aktiv ($(gn_lock_info))."; exit 0; fi
        [ "$w" = 0 ] || echo "⏳ Ein anderer ghostnode-Lauf ist aktiv ($(gn_lock_info)) – warte bis zu $w s (Strg+C bricht ab) …" >&2
        if ! flock -w "$w" "$GN_LOCK_FD"; then
            echo "${c_err}✖ ghostnode läuft schon ($(gn_lock_info)) – nach $w s Wartezeit abgebrochen, nichts geändert. Später erneut versuchen oder länger warten: --warten=SEK${c_0}" >&2
            exit 75
        fi
        echo "  ${c_ok}✔${c_0} Sperre frei – weiter." >&2
    fi
    printf '%s %s %s\n' "$$" "$CMD${ARGS[0]:+ ${ARGS[0]}}" "$(date +%s)" > "$GN_LOCK_FILE"
    return 0
}
