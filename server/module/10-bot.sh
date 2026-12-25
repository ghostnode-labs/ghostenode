# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-bot: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-bot (Discord-Bot: Einrichtung, Release-ZIP-Update, Prüfung nach dem Neustart)
setup_bot() {
    step "Discord-Bot ($BOT_HOST)"
    if [ "$RUN_MODE" = egg ]; then
        nginx_site ghostnode-bot "$BOT_HOST" "$BOT_UPSTREAM" plain
        ok "läuft in Pterodactyl (Egg „GhostNode Discord-Bot“, Zuweisung $BOT_UPSTREAM) → https://$BOT_HOST"
        want web && ok "Im Panel als Variable „Schlüssel GhostID-Anmeldung“ (BOT_SSO_SECRET) eintragen – steht in $CRED"
        ok "Im Panel als Variable „Dashboard-Adresse“: https://$BOT_HOST – im Discord-Portal Redirect https://$BOT_HOST/callback"
        return 0
    fi
    local dir=/opt/ghostnode/discord-bot rc=0
    install -d -m 0755 /opt/ghostnode
    svc_user gn-bot   # 9.4: eigener Benutzer; Code gehört root, nur data/ gehört dem Bot
    local before=""; [ -f "$dir/package.json" ] && before=$(grep -o '"version": *"[^"]*"' "$dir/package.json" | cut -d'"' -f4)
    if [ -d "$dir/.git" ]; then
        # Fast-Forward (signiert, wenn eingerichtet) + reset: klappt auch, wenn am Server etwas an den Programmdateien geändert wurde (data/ und .env sind nicht im Git)
        gn_git_update "$dir" --hard || rc=$?
        case $rc in 0) ok "Code: $GN_GIT_INFO" ;; 2) warn "Bot bleibt: $GN_GIT_INFO" ;;
            *) if signing_configured; then warn "Git-Update (Bot) fehlgeschlagen ($GN_GIT_INFO) – Release-ZIP ist ohne Signatur, wird nicht genutzt."
               else warn "Git-Update (Bot) fehlgeschlagen – versuche die Release-ZIP."; bot_zip_update "$dir" || warn "Bot nicht aktualisiert – alte Version bleibt."; fi ;; esac
    elif [ -d "$dir" ] && [ -n "$(ls -A "$dir" 2>/dev/null)" ]; then
        if signing_configured; then warn "Bot ist kein Git-Checkout – ohne Signatur kein Update (einmal neu holen: Ordner sichern, data/ behalten, git clone $REPO_BOT)."
        else bot_zip_update "$dir" || warn "Bot nicht aktualisiert (kein Git-Checkout, ZIP nicht ladbar) – alte Version bleibt."; fi
    else install -d -m 0755 "$dir"; git clone -q "$REPO_BOT" "$dir" || die "Bot konnte nicht geholt werden ($REPO_BOT)."; fi
    local after; after=$(grep -o '"version": *"[^"]*"' "$dir/package.json" 2>/dev/null | cut -d'"' -f4)
    [ -n "$before" ] && [ "$before" != "$after" ] && ok "Version $before → $after" || ok "Version ${after:-?}"
    install -d -m 0750 "$dir/data"
    # 9.4: Status-Datei aus dem Code-Ordner in data/ (der Bot darf nur dort schreiben)
    [ -f "$dir/bot-state.json" ] && [ ! -f "$dir/data/bot-state.json" ] && mv -f "$dir/bot-state.json" "$dir/data/bot-state.json"
    code_perms "$dir" "data:gn-bot"
    local DASHBOARD_URL="https://$BOT_HOST" NEXUS_BASE="https://$DOMAIN" HYPERATE_RELAY="https://$HR_HOST" BOT_DATA="$dir/data" PORT=$BOT_PORT HOST=127.0.0.1 BOT_STATE="$dir/data/bot-state.json" XDG_CACHE_HOME="$dir/data/.cache"
    local LAVALINK_URL="" YTDLP="" YTDLP_COOKIES=""
    [ -n "${LAVALINK_PASSWORD:-}" ] || { LAVALINK_PASSWORD=$(rand 40); save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"; }
    if [[ ",$SKIP," != *",music,"* ]] && setup_lavalink; then
        LAVALINK_URL="http://127.0.0.1:$LAVALINK_PORT"
        if setup_ytdlp; then
            YTDLP=/usr/local/bin/yt-dlp
            if [ -f "$CONF_DIR/yt-cookies.txt" ]; then   # Kopie im Datenordner des Bots (dort darf der Dienst lesen/schreiben; /etc/ghostnode nicht)
                install -o gn-bot -g gn-bot -m 600 "$CONF_DIR/yt-cookies.txt" "$dir/data/yt-cookies.txt"; YTDLP_COOKIES="$dir/data/yt-cookies.txt"
            else rm -f "$dir/data/yt-cookies.txt"; fi
        fi
    fi
    # 2.16: GhostChat (Matrix) und Telegram für den GhostBot – Werte aus secrets.env (eigene Namen, damit sie nicht mit dem Social-Bot-Telegram in instagram.env kollidieren)
    local MATRIX_HOMESERVER="${GN_BOT_MATRIX_HS:-}" MATRIX_TOKEN="${GN_BOT_MATRIX_TOKEN:-}" MATRIX_ALLOWED_ROOMS="${GN_BOT_MATRIX_ROOMS:-}" TELEGRAM_BOT_TOKEN="${GN_BOT_TELEGRAM_TOKEN:-}" TELEGRAM_ALLOWED_CHATS="${GN_BOT_TELEGRAM_CHATS:-}"
    local TELEGRAM_ADULT_CHATS="${GN_BOT_TELEGRAM_CHATS18:-}"   # 🔞 *** Weißliste (Details: CHANGELOG-NSFW.md); leer = nirgends
    # 🔊 Vorlese-Übersetzer: Adressen und Schlüssel der eigenen Dienste (GhostTranslate, GhostTTS) – nur, wenn eingerichtet (Block „gn-tts“)
    local LIBRETRANSLATE_URL="" LIBRETRANSLATE_KEY="" TTS_URL="" TTS_KEY=""; local -a GTTS_BOT_VARS=()
    if declare -F gtts_bot_values >/dev/null; then gtts_bot_values; fi
    save_kv "$CONF_DIR/bot.env" "${GTTS_BOT_VARS[@]}" DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET DASHBOARD_URL NEXUS_BASE HYPERATE_RELAY BOT_DATA BOT_STATE XDG_CACHE_HOME PORT HOST BOT_SSO_SECRET LAVALINK_URL LAVALINK_PASSWORD YTDLP YTDLP_COOKIES MATRIX_HOMESERVER MATRIX_TOKEN MATRIX_ALLOWED_ROOMS TELEGRAM_BOT_TOKEN TELEGRAM_ALLOWED_CHATS TELEGRAM_ADULT_CHATS
    chmod 600 "$CONF_DIR/bot.env"
    need_port "$BOT_PORT" node
    write_unit ghostnode-bot "GhostNode Discord-Bot (VRC Nexus)" "$dir" bot.js "$CONF_DIR/bot.env" gn-bot "$dir/data" "$CONF_DIR/socialapi-bot.env" "$CONF_DIR/strip-bot.env"   # strip-bot.env: 🔞 *** (Block gn-darkroom)
    proxy_vhost ghostnode-bot "$BOT_HOST" "$BOT_PORT"
    [ -n "${DISCORD_TOKEN:-}" ] || warn "Kein Bot-Token – der Bot zeigt nur eine Hinweisseite (später: $0 secrets)."
    [ -n "${DISCORD_CLIENT_SECRET:-}" ] || warn "Kein OAuth2-Secret – Dashboard-Anmeldung aus. Im Discord-Portal Redirect https://$BOT_HOST/callback eintragen."
    svc enable ghostnode-bot; svc restart ghostnode-bot
    ok "läuft auf 127.0.0.1:$BOT_PORT → https://$BOT_HOST"
    bot_check
}

bot_zip_update() {   # bot_zip_update ORDNER – neueste Release-ZIP von GitHub einspielen (data/, .env und bot-state.json bleiben)
    local dir=$1 api="https://api.github.com/repos/${REPO_BOT_GH:-ghostnode-labs/node_discord}/releases/latest" url tmp
    url=$(curl -fsSL -m 20 -H 'Accept: application/vnd.github+json' "$api" 2>/dev/null | python3 -c 'import sys,json
try:
    a=[x["browser_download_url"] for x in json.load(sys.stdin).get("assets",[]) if x.get("name")=="ghostnode-discord-bot.zip"]
    print(a[0] if a else "")
except Exception: print("")') || true
    [[ "$url" == https://github.com/* ]] || { warn "Release-ZIP des Bots nicht gefunden ($api)."; return 1; }
    tmp=$(mktemp -d)
    if ! curl -fsSL -m 120 -o "$tmp/bot.zip" "$url"; then warn "Download fehlgeschlagen: $url"; rm -rf "$tmp"; return 1; fi
    install -d "$tmp/x"; mig_extract "$tmp/bot.zip" "$tmp/x"
    local src="$tmp/x"; [ -f "$src/bot.js" ] || src=$(dirname "$(find "$tmp/x" -maxdepth 2 -name bot.js | head -1)")
    if [ ! -f "$src/bot.js" ] || [ ! -f "$src/package.json" ]; then warn "ZIP enthält keinen Bot (bot.js fehlt)."; rm -rf "$tmp"; return 1; fi
    # nur Programmdateien ersetzen – Daten und Schlüssel bleiben unangetastet
    find "$src" -maxdepth 1 -type f \( -name '*.js' -o -name '*.html' -o -name '*.json' -o -name '*.md' -o -name '*.service' \) ! -name 'bot-state.json' -exec cp -f {} "$dir/" \;
    code_perms "$dir" "data:gn-bot"
    rm -rf "$tmp"
    ok "Release-ZIP eingespielt ($(basename "$(dirname "$url")"))"
}

bot_check() {   # nach dem Neustart: läuft der Bot, ist er mit Discord verbunden, antwortet das Dashboard?
    [ "$RUN_MODE" = systemd ] || return 0
    local h="" i
    for i in $(seq 1 20); do h=$(curl --noproxy '*' -sS -m 3 "http://127.0.0.1:$BOT_PORT/health" 2>/dev/null) && [ -n "$h" ] && break; h=""; sleep 1; done
    # Hinweisseite (Bot startet ohne Token/App-ID): Antwort mit „error“ statt Version
    local miss; miss=$(printf '%s' "$h" | python3 -c 'import sys,json; d=json.load(sys.stdin); print(d.get("error","") if not d.get("version") else "")' 2>/dev/null || true)
    if [ -n "$miss" ]; then fail "Bot startet nicht richtig: $miss → $0 secrets"; return 0; fi
    if [ -z "$h" ]; then fail "Bot antwortet nicht auf /health – letzte Zeilen: journalctl -u ghostnode-bot -n 30"; journalctl -u ghostnode-bot -n 8 --no-pager -o cat 2>/dev/null | cut -c1-200 | sed 's/^/    /'; return 0; fi
    local v okk; v=$(printf '%s' "$h" | python3 -c 'import sys,json; d=json.load(sys.stdin); print(d.get("version","?"))' 2>/dev/null || echo "?")
    for i in $(seq 1 15); do okk=$(curl --noproxy '*' -fsS -m 3 "http://127.0.0.1:$BOT_PORT/health" 2>/dev/null | python3 -c 'import sys,json; print(1 if json.load(sys.stdin).get("ok") else 0)' 2>/dev/null || echo 0); [ "$okk" = 1 ] && break; sleep 1; done
    [ "$okk" = 1 ] && ok "Bot $v ist mit Discord verbunden" || warn "Bot $v läuft, ist aber (noch) nicht mit Discord verbunden – Token prüfen ($0 secrets) oder kurz warten."
    local c; c=$(curl --noproxy '*' -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$BOT_PORT/api/me" 2>/dev/null || true)
    [ "${c:-000}" = 401 ] && ok "Dashboard antwortet (Anmeldung nötig, wie erwartet)" || warn "Dashboard /api/me: HTTP ${c:-000}"
    local mu; mu=$(curl --noproxy '*' -s -m 3 "http://127.0.0.1:$BOT_PORT/health" 2>/dev/null | python3 -c 'import sys,json
try:
    m=json.load(sys.stdin).get("music") or {}
    print("an" if m.get("online") else ("verbindet" if m.get("enabled") else "aus"))
except Exception: print("?")' 2>/dev/null || echo "?")
    case "$mu" in
        an) ok "Musik: Bot ist mit Lavalink verbunden" ;;
        verbindet) warn "Musik: Bot verbindet sich noch mit Lavalink (beim ersten Start bis zu 1 Minute)" ;;
        aus) [[ ",$SKIP," == *",music,"* ]] || warn "Musik ist aus (Lavalink nicht eingerichtet)" ;;
    esac
}
# <<< gn-bot
# Port des Musik-Dienstes (Lavalink, nur 127.0.0.1) – früher eine Zeile im Einstieg direkt nach diesem Modul; genutzt von gn-bot und gn-musik
LAVALINK_PORT=${LAVALINK_PORT:-2333}
