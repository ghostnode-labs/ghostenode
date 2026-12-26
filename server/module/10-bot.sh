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
    # Heim-Server und Besitzerin („ghostnode bot heimserver“) – nur, wenn gesetzt
    local HOME_GUILD_ID="" OWNER_ID=""; local -a BOT_HEIM_VARS=()
    bot_heim_values
    save_kv "$CONF_DIR/bot.env" "${GTTS_BOT_VARS[@]}" "${BOT_HEIM_VARS[@]}" DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET DASHBOARD_URL NEXUS_BASE HYPERATE_RELAY BOT_DATA BOT_STATE XDG_CACHE_HOME PORT HOST BOT_SSO_SECRET LAVALINK_URL LAVALINK_PASSWORD YTDLP YTDLP_COOKIES MATRIX_HOMESERVER MATRIX_TOKEN MATRIX_ALLOWED_ROOMS TELEGRAM_BOT_TOKEN TELEGRAM_ALLOWED_CHATS TELEGRAM_ADULT_CHATS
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
# ---- Heim-Server: nur dort und nur für die Besitzerin schaltet der Bot die Telegram-/GhostChat-Verwaltung frei (er liest HOME_GUILD_ID und OWNER_ID)
BOT_ID_RE='^[1-9][0-9]{16,19}$'
bot_env_val() {   # bot_env_val DATEI VAR → Wert aus einer save_kv-Datei (VAR='wert'), ohne die Datei auszuführen
    [ -f "$1" ] || return 0
    sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1
}
bot_owner_social() {   # Besitzerin aus socialapi-bot.env (lädt die Unit nach bot.env – dieser Wert gilt dann), sonst leer
    local v; v=$(bot_env_val "${SA_BOT_ENV:-$CONF_DIR/socialapi-bot.env}" OWNER_ID)
    [[ "$v" =~ $BOT_ID_RE ]] && printf '%s' "$v"
    return 0
}
bot_heim_values() {   # setzt HOME_GUILD_ID, OWNER_ID und BOT_HEIM_VARS (der Aufrufer deklariert sie lokal) für bot.env
    local social; social=$(bot_owner_social)
    HOME_GUILD_ID=""; OWNER_ID=""; BOT_HEIM_VARS=()
    if [[ "${GN_BOT_HOME_GUILD:-}" =~ $BOT_ID_RE ]]; then HOME_GUILD_ID=$GN_BOT_HOME_GUILD; BOT_HEIM_VARS+=(HOME_GUILD_ID); fi
    if [ -z "$social" ]; then
        if [[ "${GN_BOT_OWNER_ID:-}" =~ $BOT_ID_RE ]]; then OWNER_ID=$GN_BOT_OWNER_ID; BOT_HEIM_VARS+=(OWNER_ID); fi
    elif [ -n "${GN_BOT_OWNER_ID:-}" ] && [ "$GN_BOT_OWNER_ID" != "$social" ]; then
        warn "Bot: zwei verschiedene Besitzerin-IDs – es gilt die aus der GhostSocial API ($social), nicht $GN_BOT_OWNER_ID. Angleichen: ghostnode bot heimserver <Server-ID> --besitzerin=$social"
    fi
    return 0
}
bot_heim_hinweis() {
    echo "  Discord-ID finden: Discord → Einstellungen → Erweitert → Entwicklermodus an, dann Rechtsklick auf den eigenen Namen → „Benutzer-ID kopieren“."
    echo "  Eintragen: ghostnode bot heimserver <Server-ID> --besitzerin=<Discord-ID> – ohne sie wird nichts freigeschaltet."
}
bot_heim_apply() {   # nur die zwei Zeilen in bot.env ersetzen (Rest bleibt), Bot neu starten, prüfen
    local f=$CONF_DIR/bot.env tmp v
    if [ "$RUN_MODE" = egg ]; then warn "Der Bot läuft in Pterodactyl – dort die Variablen HOME_GUILD_ID und OWNER_ID eintragen und den Server neu starten."; return 0; fi
    [ -f "$f" ] || { warn "Der Bot ist noch nicht eingerichtet – die Werte gelten ab der Einrichtung (ghostnode bot)."; return 0; }
    local HOME_GUILD_ID OWNER_ID; local -a BOT_HEIM_VARS
    bot_heim_values
    tmp=$(mktemp "$f.XXXXXX") || { die "bot.env ließ sich nicht schreiben."; return 1; }
    chmod 600 "$tmp"
    local rc=0 ganz=1
    grep -a -v -E '^(HOME_GUILD_ID|OWNER_ID)=' "$f" > "$tmp" || rc=$?   # 1 = nichts übrig; alles darüber ist ein Fehler (volle Platte)
    [ "$rc" -le 1 ] || ganz=0
    for v in "${BOT_HEIM_VARS[@]}"; do printf "%s='%s'\n" "$v" "${!v}" >> "$tmp" || ganz=0; done
    # vor dem Ersetzen: alle übrigen Zeilen und die neuen wirklich da?
    cmp -s <(awk '!/^(HOME_GUILD_ID|OWNER_ID)=/' "$f") <(awk '!/^(HOME_GUILD_ID|OWNER_ID)=/' "$tmp") || ganz=0
    for v in "${BOT_HEIM_VARS[@]}"; do grep -qxF "$v='${!v}'" "$tmp" || ganz=0; done
    [ "$ganz" = 1 ] || { rm -f "${tmp:?}"; die "bot.env ließ sich nicht vollständig schreiben (Platte voll?) – sie bleibt unverändert. Danach: ghostnode bot"; return 1; }
    mv -f "$tmp" "$f"
    svc restart ghostnode-bot
    bot_check
}
bot_heim_status() {
    local social guild=${GN_BOT_HOME_GUILD:-} own=${GN_BOT_OWNER_ID:-} f=$CONF_DIR/bot.env
    social=$(bot_owner_social)
    step "Discord-Bot: Heim-Server"
    if [ -n "$guild" ]; then ok "Heim-Server: $guild"; else ok "Heim-Server: nicht gesetzt (Telegram-/GhostChat-Verwaltung aus)"; fi
    if [ -n "$social" ]; then
        ok "Besitzerin: $social (aus der GhostSocial API, socialapi-bot.env)"
        [ -z "$own" ] || [ "$own" = "$social" ] || warn "Hier ist zusätzlich $own gespeichert – das widerspricht; es gilt $social."
    elif [ -n "$own" ]; then ok "Besitzerin: $own"
    else warn "Besitzerin: nicht gesetzt – es wird nichts freigeschaltet."; bot_heim_hinweis; fi
    if [ "$RUN_MODE" = systemd ] && [ -f "$f" ]; then
        local ist; ist=$(bot_env_val "$f" OWNER_ID)
        # mit Wert aus der GhostSocial API braucht bot.env keine OWNER_ID – eine abweichende wäre trotzdem falsch
        if [ "$(bot_env_val "$f" HOME_GUILD_ID)" != "$guild" ] || { [ -z "$social" ] && [ "$ist" != "$own" ]; } || { [ -n "$social" ] && [ -n "$ist" ] && [ "$ist" != "$social" ]; }; then
            warn "bot.env ist nicht auf diesem Stand – ghostnode bot"
        fi
    fi
    if [ "$RUN_MODE" != systemd ]; then ok "Bot: läuft in Pterodactyl (Stand dort prüfen)"
    elif is_active ghostnode-bot; then ok "Bot läuft"; else warn "Bot läuft nicht – journalctl -u ghostnode-bot -n 30"; fi
    return 0
}
cmd_bot_heim() {   # ghostnode bot heimserver <Server-ID> [--besitzerin=<Discord-ID>] | status | aus
    local use="Aufruf: ghostnode bot heimserver <Server-ID> [--besitzerin=<Discord-ID>] | status | aus" a ziel="" owner="" has_owner=0 social
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            --besitzerin=*) owner=${a#--besitzerin=}; has_owner=1 ;;
            --yes|-y) ;;
            -*) die "Unbekannte Option: $a – $use"; return 1 ;;
            *) [ -z "$ziel" ] || { die "$use"; return 1; }; ziel=$a ;;
        esac
    done
    case "$ziel" in
        ''|status) [ "$has_owner" = 0 ] || { die "$use"; return 1; }; bot_heim_status; return 0 ;;
        aus|off)
            [ "$has_owner" = 0 ] || { die "$use"; return 1; }
            GN_BOT_HOME_GUILD=""; GN_BOT_OWNER_ID=""
            save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
            ok "Heim-Server entfernt – die Telegram-/GhostChat-Verwaltung im Bot ist aus."
            bot_heim_apply; return 0 ;;
    esac
    [[ "$ziel" =~ $BOT_ID_RE ]] || { die "Das ist keine Server-ID (17–20 Ziffern; Rechtsklick auf den Server → „Server-ID kopieren“). Nichts geändert. $use"; return 1; }
    social=$(bot_owner_social)
    if [ "$has_owner" = 1 ]; then
        [[ "$owner" =~ $BOT_ID_RE ]] || { die "--besitzerin ist keine Discord-ID (17–20 Ziffern). Nichts geändert."; return 1; }
        if [ -n "$social" ] && [ "$owner" != "$social" ]; then
            die "Widerspruch: In der GhostSocial API ist schon die Besitzerin $social eingetragen (socialapi-bot.env), angegeben wurde $owner. Nichts geändert – ohne --besitzerin aufrufen oder zuerst dort ändern (ghostnode socialapi zugang)."; return 1
        fi
    fi
    local wer=${social:-${owner:-${GN_BOT_OWNER_ID:-}}}
    [ "$ziel" != "$wer" ] || { die "Server-ID und Besitzerin-ID sind dieselbe ($ziel) – eine davon ist falsch kopiert (Server: „Server-ID kopieren“, Konto: „Benutzer-ID kopieren“). Nichts geändert."; return 1; }
    GN_BOT_HOME_GUILD=$ziel
    if [ -n "$social" ]; then GN_BOT_OWNER_ID=""   # keine zweite: der Wert der GhostSocial API gilt
    elif [ "$has_owner" = 1 ]; then GN_BOT_OWNER_ID=$owner; fi
    save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ok "Heim-Server gespeichert: $ziel"
    if [ -n "$social" ]; then ok "Besitzerin: $social (aus der GhostSocial API)"
    elif [ -n "${GN_BOT_OWNER_ID:-}" ]; then ok "Besitzerin: $GN_BOT_OWNER_ID"
    else warn "Noch keine Besitzerin eingetragen – es wird nichts freigeschaltet."; bot_heim_hinweis; fi
    bot_heim_apply
}
# <<< gn-bot
# Port des Musik-Dienstes (Lavalink, nur 127.0.0.1) – früher eine Zeile im Einstieg direkt nach diesem Modul; genutzt von gn-bot und gn-musik
LAVALINK_PORT=${LAVALINK_PORT:-2333}
