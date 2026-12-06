# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-musik: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-musik (Musik-Dienst: YouTube-Anmeldung, yt-dlp, Lavalink samt application.yml)
cmd_musik_login() {   # YouTube-Anmeldung für den Musik-Dienst (Google-Gerätecode; Zweitkonto empfohlen)
    local dir=/opt/ghostnode/lavalink yt
    [ -s "$dir/Lavalink.jar" ] || die "Musik-Dienst ist nicht eingerichtet (ghostnode bot)."
    yt=$(sed -n 's/.*youtube-plugin:\([^"]*\)".*/\1/p' "$dir/application.yml" 2>/dev/null | head -1)
    if [ "${ARGS[0]:-}" = aus ]; then
        YT_OAUTH=0; YT_REFRESH_TOKEN=""; save_kv "$CONF" "${CONF_VARS[@]}"; save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
        ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" ); chown "$APP_USER:$APP_USER" "$dir/application.yml"; chmod 600 "$dir/application.yml"
        svc restart ghostnode-lavalink; ok "YouTube-Anmeldung entfernt (Token gelöscht)."; return 0
    fi
    echo "  ${c_warn}Bitte ein ZWEIT-Google-Konto nehmen, nicht dein Hauptkonto – YouTube kann Konten sperren, die Bots nutzen.${c_0}"
    YT_OAUTH=1; [ "${ARGS[0]:-}" = neu ] && YT_REFRESH_TOKEN=""
    save_kv "$CONF" "${CONF_VARS[@]}"
    ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" ); chown "$APP_USER:$APP_USER" "$dir/application.yml"; chmod 600 "$dir/application.yml"
    if [ -n "${YT_REFRESH_TOKEN:-}" ]; then svc restart ghostnode-lavalink; ok "Anmeldung ist schon gespeichert – Musik-Dienst neu gestartet (neu anmelden: ghostnode musik-login neu)."; return 0; fi
    local since; since=$(date '+%Y-%m-%d %H:%M:%S')
    svc restart ghostnode-lavalink
    step "Warte auf den Anmelde-Code (bis zu 10 Minuten) …"
    local tok="" line shown=0 end=$((SECONDS + 600))
    while [ $SECONDS -lt $end ]; do
        while IFS= read -r line; do
            if [ $shown = 0 ] && echo "$line" | grep -qiE 'google\.com/device|enter (the )?code|code:'; then
                local code; code=$(echo "$line" | grep -oiE 'code[: ]+[A-Z0-9]{3,}(-[A-Z0-9]{2,})+' | grep -oE '[A-Z0-9]{3,}(-[A-Z0-9]{2,})+' | head -1 || true)
                echo; echo "  ${c_ok}➜ Im Browser öffnen: https://www.google.com/device${c_0}"
                if [ -n "$code" ]; then echo; echo "     Code:  ${c_ok}$code${c_0}"; echo
                else echo "$line" | sed 's/^.*OAUTH INTEGRATION: *//; s/^.*\]: //' | fold -s -w 100 | sed 's/^/  /'; fi
                echo "  Dort mit dem Zweitkonto anmelden und den Code eingeben. Ich warte …"; shown=1
            fi
            t=$(echo "$line" | grep -oE '1//[A-Za-z0-9_-]{20,}' | head -1 || true); [ -n "$t" ] && tok=$t
        done < <(journalctl -u ghostnode-lavalink --since "$since" --no-pager -o cat 2>/dev/null)
        [ -n "$tok" ] && break
        sleep 5
    done
    if [ -z "$tok" ]; then
        [ $shown = 1 ] || warn "Kein Code im Protokoll gefunden. Ansehen: journalctl -u ghostnode-lavalink -n 80"
        warn "Kein Token erhalten – nochmal: ghostnode musik-login"; return 1
    fi
    YT_REFRESH_TOKEN=$tok; save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" ); chown "$APP_USER:$APP_USER" "$dir/application.yml"; chmod 600 "$dir/application.yml"
    svc restart ghostnode-lavalink
    ok "YouTube-Anmeldung gespeichert (nur in $SECRETS und application.yml, beide nur für root/Dienst lesbar). Musik-Dienst neu gestartet."
}
setup_ytdlp() {   # yt-dlp + ffmpeg: Ausweichweg des Bots, wenn YouTube einen Titel über Lavalink verweigert (nur Streamen, nichts wird gespeichert)
    step "YouTube-Ausweichweg (yt-dlp + ffmpeg)"
    command -v ffmpeg >/dev/null 2>&1 || install_quiet ffmpeg || warn "ffmpeg ließ sich nicht installieren – yt-dlp läuft trotzdem (ohne Umwandlung)."
    command -v python3 >/dev/null 2>&1 || install_quiet python3 || { warn "python3 fehlt – yt-dlp übersprungen."; return 1; }
    local b=/usr/local/bin/yt-dlp
    if [ -x "$b" ]; then
        "$b" -U >/dev/null 2>&1 || true   # offizielles Selbst-Update (GitHub-Release von yt-dlp)
    else
        curl -fsSL -m 120 -o "$b.new" https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp && chmod 755 "$b.new" && mv -f "$b.new" "$b" || { rm -f "$b.new"; warn "yt-dlp nicht ladbar (GitHub nicht erreichbar?) – übersprungen."; return 1; }
    fi
    local v; v=$("$b" --version 2>/dev/null || true)
    [ -n "$v" ] || { warn "yt-dlp startet nicht (python3 ≥ 3.9 nötig)."; return 1; }
    # Optional: Cookies eines Zweit-Kontos (Netscape-Format) – nur auf dem Server, nie in Git
    if [ -f "$CONF_DIR/yt-cookies.txt" ]; then chmod 600 "$CONF_DIR/yt-cookies.txt"; ok "yt-dlp nutzt die Cookies aus $CONF_DIR/yt-cookies.txt"; fi
    ok "yt-dlp $v$(command -v ffmpeg >/dev/null 2>&1 && echo " · ffmpeg $(ffmpeg -version 2>/dev/null | head -1 | awk '{print $3}')")"
    return 0
}
lavalink_yml() {   # lavalink_yml YOUTUBE-VERSION → application.yml (nur 127.0.0.1)
    echo "# erzeugt von ghostnode-root.sh – nur auf 127.0.0.1; Passwort steht nur hier und in $CONF_DIR/bot.env"
    echo "server:"
    echo "  port: $LAVALINK_PORT"
    echo "  address: 127.0.0.1"
    echo "lavalink:"
    if [ -n "$1" ]; then
        echo "  plugins:"
        echo "    - dependency: \"dev.lavalink.youtube:youtube-plugin:$1\""
        echo "      snapshot: false"
    fi
    echo "  server:"
    echo "    password: \"$LAVALINK_PASSWORD\""
    echo "    sources:"
    echo "      youtube: false"
    echo "      bandcamp: true"
    echo "      soundcloud: true"
    echo "      twitch: true"
    echo "      vimeo: true"
    echo "      http: true"
    echo "      local: false"
    echo "    bufferDurationMs: 400"
    echo "    frameBufferDurationMs: 5000"
    echo "    playerUpdateInterval: 5"
    echo "    soundcloudSearchEnabled: true"
    echo "plugins:"
    echo "  youtube:"
    echo "    enabled: true"
    echo "    allowSearch: true"
    echo "    allowDirectVideoIds: true"
    echo "    allowDirectPlaylistIds: true"
    # YouTube verlangt von Rechenzentrums-IPs oft eine Anmeldung („This video requires login“) → mehrere Clients, mit Anmeldung zuerst TV
    if [ "${YT_OAUTH:-0}" = 1 ]; then
        echo "    clients: [\"MUSIC\", \"TV\", \"ANDROID_VR\", \"WEB\", \"WEBEMBEDDED\", \"TVHTML5_SIMPLY\"]"
        echo "    oauth:"
        echo "      enabled: true"
        [ -n "${YT_REFRESH_TOKEN:-}" ] && echo "      refreshToken: \"$YT_REFRESH_TOKEN\""
    else
        echo "    clients: [\"MUSIC\", \"ANDROID_VR\", \"WEB\", \"WEBEMBEDDED\", \"TVHTML5_SIMPLY\"]"
    fi
    echo "logging:"
    echo "  file:"
    echo "    path: ./logs/"
    echo "  level:"
    echo "    root: WARN"
    echo "    lavalink: INFO"
    echo "    dev.lavalink.youtube.http.YoutubeOauth2Handler: INFO"
}
setup_lavalink() {   # Musik-Dienst für den Bot (Lavalink ≥ 4.2 mit DAVE – Discord verlangt Ende-zu-Ende-Verschlüsselung in Sprachkanälen)
    step "Musik-Dienst (Lavalink)"
    if [ "$RUN_MODE" != systemd ] || [ "$HAS_SYSTEMD" != 1 ]; then warn "Musik braucht systemd (Lavalink als eigener Dienst) – übersprungen."; return 1; fi
    local glibc; glibc=$(ldd --version 2>/dev/null | head -1 | grep -oE '[0-9]+\.[0-9]+$' || echo 0.0)
    if ! python3 -c "import sys; a,b=map(int,'$glibc'.split('.')); sys.exit(0 if (a,b)>=(2,35) else 1)" 2>/dev/null; then
        warn "glibc $glibc < 2.35 – die Discord-Verschlüsselung (DAVE) braucht Ubuntu 22.04 / Debian 12 oder neuer. Musik übersprungen."; return 1
    fi
    if ! command -v java >/dev/null 2>&1 || ! java -version 2>&1 | grep -qE 'version "(1[7-9]|2[0-9])'; then
        install_quiet openjdk-21-jre-headless || install_quiet openjdk-17-jre-headless || { warn "Java 17+ ließ sich nicht installieren – Musik übersprungen."; return 1; }
    fi
    local dir=/opt/ghostnode/lavalink ver yt cur
    svc_user gn-lava   # 9.4: eigener Benutzer; Lavalink.jar gehört root, schreiben nur in plugins/ und logs/
    install -d -m 0755 "$dir"; install -d -o gn-lava -g gn-lava -m 0750 "$dir/plugins" "$dir/logs"
    # 9.4: feste Version + SHA-256 möglich (LAVALINK_VERSION / LAVALINK_SHA256 in setup.conf); sonst neueste Version, geprüft gegen die
    # Prüfsumme, die GitHub für die Datei angibt – ohne passende Prüfsumme wird nichts ersetzt
    ver=${LAVALINK_VERSION:-$(gh_latest lavalink-devs/Lavalink)}; yt=$(gh_latest lavalink-devs/youtube-source)
    # Ausweichweg ohne GitHub-API (Rate-Limit): Plugin-Version aus dem Maven-Verzeichnis von Lavalink
    [ -n "$yt" ] || yt=$(curl -fsSL -m 20 https://maven.lavalink.dev/releases/dev/lavalink/youtube/youtube-plugin/maven-metadata.xml 2>/dev/null | sed -n 's:.*<release>\(.*\)</release>.*:\1:p' | head -1)
    cur=$(cat "$dir/VERSION" 2>/dev/null || true)
    [ -n "$ver" ] || { [ -s "$dir/Lavalink.jar" ] || warn "Lavalink-Version nicht ermittelbar (GitHub nicht erreichbar) – ohne geprüfte Datei kein Download."; }
    if [ -n "$ver" ] && { [ "$ver" != "$cur" ] || [ ! -s "$dir/Lavalink.jar" ]; }; then
        local want_sum=${LAVALINK_SHA256:-}; [ -n "$want_sum" ] && [ -n "${LAVALINK_VERSION:-}" ] || want_sum=$(gh_asset_sha256 lavalink-devs/Lavalink "$ver" Lavalink.jar)
        if [ -z "$want_sum" ]; then warn "Lavalink $ver: keine Prüfsumme verfügbar – nicht geladen (fest eintragen: LAVALINK_VERSION + LAVALINK_SHA256 in $CONF)."
        elif curl -fsSL -m 300 -o "$dir/Lavalink.jar.new" "https://github.com/lavalink-devs/Lavalink/releases/download/$ver/Lavalink.jar" && sha256_ok "$dir/Lavalink.jar.new" "$want_sum"; then
            mv -f "$dir/Lavalink.jar.new" "$dir/Lavalink.jar"; echo "$ver" > "$dir/VERSION"; ok "Lavalink $ver geladen (SHA-256 geprüft)"
        else rm -f "$dir/Lavalink.jar.new"; warn "Lavalink $ver nicht ladbar oder Prüfsumme falsch – vorhandene Version bleibt."; fi
    fi
    [ -s "$dir/Lavalink.jar" ] || { warn "Lavalink.jar fehlt (GitHub nicht erreichbar?) – Musik übersprungen."; return 1; }
    case "$(cat "$dir/VERSION" 2>/dev/null)" in 3.*|4.0.*|4.1.*) warn "Lavalink $(cat "$dir/VERSION") kann noch kein DAVE – Musik in Sprachkanälen geht erst ab 4.2.";; esac
    [ -n "$yt" ] || yt=$(sed -n 's/.*youtube-plugin:\([^"]*\)".*/\1/p' "$dir/application.yml" 2>/dev/null | head -1)
    [ -n "$yt" ] || warn "YouTube-Erweiterung: Version nicht ermittelbar – Suche läuft dann über SoundCloud."
    ( umask 077; lavalink_yml "$yt" > "$dir/application.yml" )
    code_perms "$dir" "plugins:gn-lava" "logs:gn-lava"; chown root:gn-lava "$dir/application.yml"; chmod 640 "$dir/application.yml"
    {
        echo "# erzeugt von ghostnode-root.sh – Musik-Dienst für den GhostNode-Bot (nur 127.0.0.1)"
        echo "[Unit]"; echo "Description=GhostNode Musik (Lavalink)"; echo "After=network-online.target"; echo "Wants=network-online.target"; echo
        echo "[Service]"; echo "User=gn-lava"; echo "Group=gn-lava"; echo "WorkingDirectory=$dir"; echo "UMask=0077"
        echo "ExecStart=$(command -v java || echo /usr/bin/java) -Xms128m -Xmx${LAVALINK_MEM:-512m} -jar Lavalink.jar"
        echo "Restart=always"; echo "RestartSec=10"; echo "NoNewPrivileges=true"; echo "ProtectSystem=strict"; echo "ProtectHome=true"; echo "ReadWritePaths=$dir/plugins $dir/logs"; echo "ProtectProc=invisible"; echo "ProcSubset=pid"
        echo "PrivateTmp=true"; echo "PrivateDevices=true"; echo "ProtectKernelTunables=true"; echo "ProtectControlGroups=true"; echo "RestrictSUIDSGID=true"; echo "LockPersonality=true"; echo
        echo "[Install]"; echo "WantedBy=multi-user.target"
    } > /etc/systemd/system/ghostnode-lavalink.service
    systemctl daemon-reload
    need_port "$LAVALINK_PORT" java
    svc enable ghostnode-lavalink; svc restart ghostnode-lavalink
    local i c=000
    for i in $(seq 1 45); do c=$(curl --noproxy '*' -s -o /dev/null -m 3 -w '%{http_code}' -H "Authorization: $LAVALINK_PASSWORD" "http://127.0.0.1:$LAVALINK_PORT/version" 2>/dev/null || true); [ "$c" = 200 ] && break; sleep 2; done
    if [ "$c" = 200 ]; then ok "Lavalink $(cat "$dir/VERSION") läuft auf 127.0.0.1:$LAVALINK_PORT${yt:+ (YouTube-Erweiterung $yt)}"
    else warn "Lavalink antwortet noch nicht (lädt beim ersten Start Erweiterungen) – später: journalctl -u ghostnode-lavalink -n 40"; fi
    return 0
}
# <<< gn-musik
