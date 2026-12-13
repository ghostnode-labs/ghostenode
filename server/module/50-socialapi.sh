# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-socialapi: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-socialapi (GhostSocial API: ein Dienst mit Zwischenspeicher vor Reddit, Bluesky, Mastodon, YouTube, X – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/socialapi_root_test.sh)
# Konzept und Rechtsprüfung je Plattform: docs/social-api.md. Code: server/socialapi/ (Node.js, nur eingebaute Module) → $SA_DIR, root-eigen.
# Netz:        nur 127.0.0.1:$SA_PORT – kein nginx-Block, von außen nicht erreichbar. Apps sprechen mit der Webseite, nicht mit dem Dienst.
# Geheimnisse: $SA_ENV (0600 root): Zugangsdaten der Plattformen + je Aufrufer NUR der SHA-256 seines Schlüssels.
#              Klartext-Schlüssel nur beim Aufrufer: $SA_WEB_ENV (0640 root:Web-Benutzer), $SA_BOT_ENV (0640 root:gn-bot). Nie auf dem Bildschirm.
# Grauzone:    Wege gegen Nutzungsbedingungen (z. B. Reddit über Open RSS) sind nur mit dem Besitzerin-Schlüssel nutzbar
#              (SOCIALAPI_REDDIT_OPENRSS=besitzerin ist die Vorgabe; „alle“ erst mit schriftlicher Erlaubnis).
SA_UNIT=ghostnode-socialapi
SA_USER=gn-social
SA_PORT=${SA_PORT:-18094}                                  # nur 127.0.0.1
SA_DIR=${SA_DIR:-/opt/ghostnode/socialapi}
SA_DATA=${SA_DATA:-/var/lib/ghostnode-socialapi}           # Zwischenspeicher (SQLite) + Not-Aus-Merker, gehört dem Dienst (0700)
SA_ENV=${SA_ENV:-$CONF_DIR/socialapi.env}
SA_WEB_ENV=${SA_WEB_ENV:-$CONF_DIR/socialapi-web.env}
SA_BOT_ENV=${SA_BOT_ENV:-$CONF_DIR/socialapi-bot.env}
SA_PIXIV_ENV=${SA_PIXIV_ENV:-$CONF_DIR/socialapi-pixiv.env}   # Pixiv-Login der Besitzerin (PIXIV_PHPSESSID), 0600 root – zweite EnvironmentFile der Unit, nur über „pixiv zugang“
SA_SECRET_VARS=(REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET REDDITAPIS_KEY REDDIT_APP_CLIENT_ID REDDIT_APP_USER_AGENT REDDIT_APP_HEADERS OPENRSS_TOKEN YOUTUBE_API_KEY X_BEARER_TOKEN SOCIALAPI_MASTODON_TOKEN SOCIALAPI_GHOSTSOCIALS_TOKEN SOCIALAPI_GHOSTPICTURES_TOKEN)
SA_PLAIN_VARS=(SOCIALAPI_REDDIT_OPENRSS SOCIALAPI_REDDIT_DIREKT SOCIALAPI_REDDIT_APP SOCIALAPI_REDDITAPIS SOCIALAPI_REDDITAPIS_BUDGET SOCIALAPI_ARCTICSHIFT SOCIALAPI_REDGIFS SOCIALAPI_FXTWITTER SOCIALAPI_X SOCIALAPI_PIXIV SOCIALAPI_NITTER SOCIALAPI_NITTER_INSTANCES SOCIALAPI_NITTER_LOCAL SOCIALAPI_REDDIT_SFW SOCIALAPI_MASTODON_DEFAULT SOCIALAPI_MASTODON_HOSTS SOCIALAPI_GHOSTSOCIALS SOCIALAPI_GHOSTSOCIALS_HOST SOCIALAPI_GHOSTPICTURES SOCIALAPI_GHOSTPICTURES_HOST SOCIALAPI_DENY_HOSTS SOCIALAPI_X_DAILY_READS SOCIALAPI_YOUTUBE_SEARCH_PER_DAY SOCIALAPI_WORKERS SOCIALAPI_ADULT SOCIALAPI_GREY_PIXIV SOCIALAPI_REDIS_URL)
SA_CLIENT_VARS=(SOCIALAPI_CLIENT_WEB SOCIALAPI_CLIENT_BOT SOCIALAPI_CLIENT_OWNER SOCIALAPI_CLIENT_BOTOWNER)
sa_src() { echo "${SA_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/socialapi}"; }
sa_installed() { [ -f "$SA_DIR/app.js" ] && [ -f "$SA_ENV" ]; }
sa_install_code() {   # sa_install_code QUELLE ZIEL – nur Laufzeit-Dateien (ohne Tests), root-eigen und nur lesbar, atomar getauscht → 0 geändert, 1 unverändert, 2 Fehler
    local src=$1 dst=$2 new="$2.new"
    [ -f "$src/app.js" ] && [ -d "$src/lib/providers" ] && [ -f "$src/package.json" ] || { warn "GhostSocial API: Quelle unvollständig ($src)."; return 2; }
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/app.js" "$src/package.json" "$src/lib" "$new/" || { rm -rf "$new"; return 2; }
    [ -f "$src/README.md" ] && cp "$src/README.md" "$new/"
    if command -v node >/dev/null 2>&1; then
        ( cd "$new" && find . -name '*.js' -print0 | xargs -0 -n1 node --check ) >/dev/null 2>&1 || { rm -rf "$new"; warn "GhostSocial API: Code fehlerhaft – alte Version bleibt."; return 2; }
    fi
    if [ -d "$dst" ] && diff -rq "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    chown -R root:root "$new" 2>/dev/null || true; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
sa_code_perms() {   # Dienst-Benutzer muss den Code-Ordner betreten können (sonst systemd „CHDIR: Permission denied“) – nur Lese-/Durchgangsrechte ergänzen, nie Schreibrechte für andere
    local d p=''
    [ -d "$SA_DIR" ] || return 0
    chown -R root:root "$SA_DIR" 2>/dev/null || true; chmod -R u=rwX,go=rX "$SA_DIR" 2>/dev/null || true
    # jeden Ordner auf dem Weg (/opt, /opt/ghostnode, …) durchgängig machen – auch wenn er nicht root gehört; nur „x“ für andere, nichts sonst
    # Ordner auf dem Weg (/opt, /opt/ghostnode, …) müssen root gehören und für andere durchgängig sein: wem ein Elternordner gehört, der kann
    # den Code darunter austauschen (z. B. /opt/ghostnode im Besitz des Web-Benutzers – Sicherheitslücke und Grund für „CHDIR: Permission denied“)
    for d in $(printf '%s' "$SA_DIR" | tr '/' ' '); do p="$p/$d"; [ -d "$p" ] || continue
        if [ "$p" != "$SA_DIR" ] && [ "$(stat -c %u "$p" 2>/dev/null)" != 0 ]; then
            warn "Sicherheit: $p gehörte $(stat -c %U:%G "$p" 2>/dev/null) – jetzt root:root (sonst könnte dieser Benutzer den Dienst-Code darunter austauschen)"
            chown root:root "$p" 2>/dev/null || true
        fi
        chmod go-w,o+x "$p" 2>/dev/null || true
    done
    id "$SA_USER" >/dev/null 2>&1 && command -v runuser >/dev/null 2>&1 || return 0
    runuser -u "$SA_USER" -- test -r "$SA_DIR/app.js" 2>/dev/null && return 0
    # immer noch gesperrt (z. B. ACL-Maske): ACL für genau diesen Dienst-Benutzer, nur „x“ auf dem Weg und „rX“ im Code
    p=''
    if command -v setfacl >/dev/null 2>&1; then
        for d in $(printf '%s' "$SA_DIR" | tr '/' ' '); do p="$p/$d"; setfacl -m "u:$SA_USER:x" "$p" 2>/dev/null || true; done
        setfacl -R -m "u:$SA_USER:rX" "$SA_DIR" 2>/dev/null || true
        runuser -u "$SA_USER" -- test -r "$SA_DIR/app.js" 2>/dev/null && { ok "GhostSocial API: Zugriff für $SA_USER per ACL freigegeben"; return 0; }
    fi
    p=''; for d in $(printf '%s' "$SA_DIR" | tr '/' ' '); do p="$p/$d"
        runuser -u "$SA_USER" -- test -x "$p" 2>/dev/null || { warn "GhostSocial API: $SA_USER kommt nicht in $p ($(stat -c '%A %U:%G' "$p" 2>/dev/null)) – bitte: namei -l $SA_DIR/app.js"; return 1; }
    done
    warn "GhostSocial API: $SA_USER kann $SA_DIR/app.js nicht lesen – bitte: namei -l $SA_DIR/app.js"; return 1
}
sa_restart() { sa_code_perms || true; svc restart "$SA_UNIT"; }   # jeder Neustart prüft vorher die Rechte des Code-Ordners (sonst „CHDIR: Permission denied“)
sa_sha256() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
sa_file_val() {   # sa_file_val DATEI VAR → Wert aus einer save_kv-Datei (VAR='wert'), ohne die Datei auszuführen
    [ -f "$1" ] || return 0
    sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1
}
sa_client() {   # sa_client NAME RECHTE DATEI VARIABLE – Schlüssel behalten, wenn Datei und Eintrag zusammenpassen; sonst neu würfeln. Nie eine Ausgabe des Schlüssels.
    local name=$1 scopes=$2 file=$3 var=$4 key cur cvar="SOCIALAPI_CLIENT_$1"
    key=$(sa_file_val "$file" "$var"); cur=${!cvar:-}
    if [[ "$key" =~ ^[A-Za-z0-9_-]{40,128}$ ]] && [ "${cur##*:}" = "$(sa_sha256 "$key")" ]; then printf -v "$cvar" '%s' "$scopes:${cur##*:}"; SA_KEY=$key; return 0; fi
    key=$(openssl rand -base64 48 | tr -d '\n=' | tr '+/' '-_')
    [ "${#key}" -ge 60 ] || die "GhostSocial API: Schlüssel ließ sich nicht erzeugen (openssl)."
    printf -v "$cvar" '%s' "$scopes:$(sa_sha256 "$key")"; SA_KEY=$key; SA_KEYS_NEW=1
}
sa_env_write() {   # $SA_ENV (0600 root) + Schlüsseldateien der Aufrufer; vorhandene Werte bleiben, Fehlendes kommt aus secrets.env bzw. Vorgaben
    local v GN_SOCIALAPI_URL GN_SOCIALAPI_KEY GN_SOCIALAPI_OWNER_KEY SOCIALAPI_URL SOCIALAPI_KEY SOCIALAPI_OWNER_KEY OWNER_ID SA_KEY='' grp
    local PORT=$SA_PORT HOST=127.0.0.1 SOCIALAPI_DATA=$SA_DATA NODE_OPTIONS=--disable-warning=ExperimentalWarning
    install -d -m 0750 "$CONF_DIR"
    for v in "${SA_SECRET_VARS[@]}"; do local "g_$v"; printf -v "g_$v" '%s' "${!v:-}"; done   # Werte aus secrets.env merken, bevor die Namen lokal werden
    for v in "${SA_SECRET_VARS[@]}" "${SA_PLAIN_VARS[@]}" "${SA_CLIENT_VARS[@]}"; do
        local "sa_$v"; printf -v "sa_$v" '%s' "$(sa_file_val "$SA_ENV" "$v")"
        local "$v"                                                                              # nie die globalen Werte verändern
    done
    for v in "${SA_SECRET_VARS[@]}" "${SA_PLAIN_VARS[@]}" "${SA_CLIENT_VARS[@]}"; do          # Rang: „zugang“ → eigene Datei → secrets.env (REDDIT_*, OPENRSS_TOKEN)
        local nv="sa_$v" gv="g_$v"
        if [ -n "${SA_SET[$v]+x}" ]; then printf -v "$v" '%s' "${SA_SET[$v]}"; elif [ -n "${!nv}" ]; then printf -v "$v" '%s' "${!nv}"; else printf -v "$v" '%s' "${!gv:-}"; fi
    done
    # Übernahme alter Schalter: SOCIALAPI_GREY_PIXIV=1 (vor der einheitlichen Freigabe) ⇒ SOCIALAPI_PIXIV=besitzerin
    [ -z "${SOCIALAPI_PIXIV:-}" ] && [ "${SOCIALAPI_GREY_PIXIV:-}" = 1 ] && SOCIALAPI_PIXIV=besitzerin
    # Freigabe je Quelle nach der Tabelle SA_SOURCES: aus | besitzerin | alle; „an“ = Vorgabe der Quelle; „alle“ nur, wo erlaubt,
    # sonst (und bei Unsinn) der Wert ohne Eintrag (Grauzonen-Wege ohne „alle“ fallen so nie auf „alle“). redditapis: leer = Dienst entscheidet.
    local q_r q_n q_v q_u q_a q_m q_cur
    for q_r in "${SA_SOURCES[@]}"; do
        IFS='|' read -r q_n q_v q_u q_a q_m _ <<<"$q_r"; q_cur=${!q_v:-}
        case "$q_cur" in an) q_cur=$q_a ;; aus|besitzerin) ;; alle) [ "$q_m" = alle ] || q_cur=$q_u ;; *) q_cur=$q_u ;; esac
        printf -v "$q_v" '%s' "$q_cur"
    done
    [ -n "${SOCIALAPI_REDDITAPIS_BUDGET:-}" ] || SOCIALAPI_REDDITAPIS_BUDGET=500
    [ -n "${SOCIALAPI_REDDIT_SFW:-}" ] || SOCIALAPI_REDDIT_SFW=vrchat
    [ -n "${SOCIALAPI_X_DAILY_READS:-}" ] || SOCIALAPI_X_DAILY_READS=200
    [ -n "${SOCIALAPI_ADULT:-}" ] || SOCIALAPI_ADULT=1
    [ -n "${SOCIALAPI_WORKERS:-}" ] || SOCIALAPI_WORKERS=1
    if [ -z "${SOCIALAPI_MASTODON_DEFAULT:-}" ] && declare -F mstdn_installed >/dev/null && mstdn_installed; then SOCIALAPI_MASTODON_DEFAULT=$( (mstdn_load >/dev/null 2>&1; echo "${MSTDN_HOST:-}") ); fi
    # GhostSocials = eigenes Mastodon (Rechner = SOCIALAPI_MASTODON_DEFAULT, wenn nichts anderes steht), GhostPictures = eigenes Pixelfed (jugendfrei, pixelfed.conf).
    # GhostStrip (18+, Darkroom) ist NIE eine Quelle: sein Rechner steht in SOCIALAPI_DENY_HOSTS (wird jedes Mal neu aus darkroom.conf gesetzt) und der Dienst
    # nimmt ihn für keinen Anbieter an (server/socialapi/lib/config.js deniedHost).
    if [ -z "${SOCIALAPI_GHOSTPICTURES_HOST:-}" ] && [ -f "${PXF_CONF:-$CONF_DIR/pixelfed.conf}" ]; then SOCIALAPI_GHOSTPICTURES_HOST=$(sa_file_val "${PXF_CONF:-$CONF_DIR/pixelfed.conf}" PXF_HOST); fi
    local sa_dr_conf=${DR_PXF_CONF:-$CONF_DIR/darkroom.conf} sa_dr_host sa_dr_tor
    sa_dr_host=$(sa_file_val "$sa_dr_conf" PXF_HOST | tr '[:upper:]' '[:lower:]')
    sa_dr_tor=$(sa_file_val "${DR_TOR_ENV:-$CONF_DIR/darkroom-tor.env}" DR_HOST | tr '[:upper:]' '[:lower:]')
    # fail closed: Darkroom eingerichtet, aber Rechner nicht lesbar → Vorgabe-Rechner sperren und GhostPictures aus (lieber keine Quelle als die 18+-Instanz)
    if [ -e "$sa_dr_conf" ] && [ -z "$sa_dr_host" ]; then
        warn "GhostSocial API: Darkroom-Einstellung ($sa_dr_conf) ohne lesbaren Rechner – GhostPictures bleibt aus, bis das geklärt ist."
        sa_dr_host="darkroom.${DOMAIN:-example.org}"; SOCIALAPI_GHOSTPICTURES_HOST=''
    fi
    SOCIALAPI_DENY_HOSTS=$(printf '%s\n' "$sa_dr_host" "$sa_dr_tor" | sed '/^$/d' | sort -u | paste -sd, -)
    if [ -n "${SOCIALAPI_GHOSTPICTURES_HOST:-}" ]; then
        local sa_gp; sa_gp=$(printf '%s' "$SOCIALAPI_GHOSTPICTURES_HOST" | tr '[:upper:]' '[:lower:]'); sa_gp=${sa_gp%.}
        for sa_dr_host in ${SOCIALAPI_DENY_HOSTS//,/ }; do
            case "$sa_gp" in "$sa_dr_host"|*."$sa_dr_host") SOCIALAPI_GHOSTPICTURES_HOST=''; warn "GhostSocial API: GhostPictures zeigte auf die 18+-Instanz – ausgeschaltet." ;; esac
        done
    fi
    SA_KEYS_NEW=0
    GN_SOCIALAPI_URL="http://127.0.0.1:$SA_PORT"; SOCIALAPI_URL=$GN_SOCIALAPI_URL
    sa_client WEB read,adult,panic "$SA_WEB_ENV" GN_SOCIALAPI_KEY; GN_SOCIALAPI_KEY=$SA_KEY
    sa_client OWNER read,adult,grauzone,admin "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY; GN_SOCIALAPI_OWNER_KEY=$SA_KEY
    sa_client BOT read,adult "$SA_BOT_ENV" SOCIALAPI_KEY; SOCIALAPI_KEY=$SA_KEY
    save_kv "$SA_WEB_ENV" GN_SOCIALAPI_URL GN_SOCIALAPI_KEY GN_SOCIALAPI_OWNER_KEY
    chown root:"$APP_USER" "$SA_WEB_ENV" 2>/dev/null || true; chmod 640 "$SA_WEB_ENV"
    # 2.11: Grauzone im Bot nur für die Besitzerin (OWNER_ID = ihre Discord-ID; der Bot nutzt den Schlüssel nur für sie) – ohne ID kein Schlüssel
    OWNER_ID=${SA_SET[OWNER_ID]-$(sa_file_val "$SA_BOT_ENV" OWNER_ID)}
    if [[ "$OWNER_ID" =~ ^[1-9][0-9]{16,19}$ ]]; then
        sa_client BOTOWNER read,adult,grauzone "$SA_BOT_ENV" SOCIALAPI_OWNER_KEY; SOCIALAPI_OWNER_KEY=$SA_KEY
        save_kv "$SA_BOT_ENV" SOCIALAPI_URL SOCIALAPI_KEY SOCIALAPI_OWNER_KEY OWNER_ID
    else
        OWNER_ID=''; SOCIALAPI_CLIENT_BOTOWNER=''
        save_kv "$SA_BOT_ENV" SOCIALAPI_URL SOCIALAPI_KEY
    fi
    grp=root; id -u gn-bot >/dev/null 2>&1 && grp=gn-bot
    chown root:"$grp" "$SA_BOT_ENV" 2>/dev/null || true; chmod 640 "$SA_BOT_ENV"
    save_kv "$SA_ENV" PORT HOST SOCIALAPI_DATA NODE_OPTIONS "${SA_CLIENT_VARS[@]}" "${SA_SECRET_VARS[@]}" "${SA_PLAIN_VARS[@]}"
    chown root:root "$SA_ENV" 2>/dev/null || true; chmod 600 "$SA_ENV"
}
declare -A SA_SET=()
sa_health() { [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$SA_PORT/health" 2>/dev/null)" = 200 ]; }
sa_api() {   # sa_api WEG – Abruf mit dem Besitzerin-Schlüssel; der Schlüssel geht über stdin an curl, nie über die Befehlszeile
    local key; key=$(sa_file_val "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY)
    [ -n "$key" ] || return 1
    printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 8 -K - "http://127.0.0.1:$SA_PORT$1" 2>/dev/null
}
sa_install() {   # „install“: Node, Benutzer, Code, Einstellungen, Dienst – wiederholbar
    local rc=0
    step "GhostSocial API (ein Dienst vor Reddit, Bluesky, Mastodon, YouTube, X – nur 127.0.0.1:$SA_PORT)"
    [ "$HAS_SYSTEMD" = 1 ] || die "Die GhostSocial API braucht systemd."
    install_node
    install -d -m 0755 /opt/ghostnode
    svc_user "$SA_USER"
    sa_install_code "$(sa_src)" "$SA_DIR" || rc=$?
    [ "$rc" = 2 ] && { [ -f "$SA_DIR/app.js" ] || die "GhostSocial API: Code ließ sich nicht einspielen."; }
    install -d -m 0700 "$SA_DATA"; chown "$SA_USER:$SA_USER" "$SA_DATA" 2>/dev/null || true
    sa_code_perms || true
    sa_env_write
    need_port "$SA_PORT" node
    write_unit "$SA_UNIT" "GhostSocial API (Zwischenspeicher vor fremden Plattformen)" "$SA_DIR" app.js "$SA_ENV" "$SA_USER" "$SA_DATA" "$SA_PIXIV_ENV"
    svc enable "$SA_UNIT"; sa_restart
    local i=0; while [ $i -lt 10 ] && ! sa_health; do sleep 1; i=$((i + 1)); done
    if sa_health; then ok "läuft auf 127.0.0.1:$SA_PORT (von außen nicht erreichbar)"; else warn "GhostSocial API antwortet noch nicht – Protokoll: journalctl -u $SA_UNIT -n 30"; fi
    [ "$SA_KEYS_NEW" = 1 ] && ok "Schlüssel der Aufrufer erzeugt: $SA_WEB_ENV (Webseite), $SA_BOT_ENV (Bot) – stehen nie auf dem Bildschirm"
    ok "Einstellungen: $SA_ENV (0600) – Zugänge eintragen: ghostnode socialapi zugang"
    echo "  Grauzonen-Wege (Reddit über Open RSS, reddit-direkt, reddit-app, RedditAPIs) laufen nur mit dem Besitzerin-Schlüssel (RootAdmin auf der Webseite)."
}
sa_provider_hint() {   # sa_provider_hint ID – Zeile aus dem Dienststatus des Anbieters (pausiert / letzter Fehler), still wenn der Dienst nicht antwortet
    local j; j=$(sa_api /v1/status 2>/dev/null) || return 0
    [ -n "$j" ] && command -v node >/dev/null 2>&1 || return 0
    printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const p=(JSON.parse(s).providers||[]).find(x=>x.id===process.argv[1]);if(p)console.log("  Dienst: "+(p.enabled?"an":"aus")+" – "+String(p.hint||"").replace(/[^\x20-\x7e]/g,"").slice(0,160))}catch(e){}})' "$1" 2>/dev/null || true
}
sa_switch() {   # sa_switch QUELLE ARG – Freigabe einer Quelle aus der Tabelle SA_SOURCES setzen/anzeigen: an | aus | besitzerin | alle | status
    local sub=$1 arg=${2:-status} cur var
    sa_source_row "$sub" || die "Unbekannte Quelle „$sub“ – möglich: $(sa_source_ids)"
    var=$SA_Q_VAR
    sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    case "$arg" in
        status) cur=$(sa_file_val "$SA_ENV" "$var"); echo "  $sub: ${cur:-(Vorgabe ${SA_Q_UNSET:-Dienst entscheidet})}  – $SA_Q_LABEL; Übersicht: ghostnode socialapi status"
            sa_provider_hint "$([ "$sub" = openrss ] && echo reddit || echo "$sub")"; return 0 ;;
        an) SA_SET[$var]=$SA_Q_AN ;;
        besitzerin) SA_SET[$var]=besitzerin ;;
        aus) SA_SET[$var]=aus ;;
        alle) [ "$SA_Q_MAX" = alle ] || die "„alle“ gibt es nicht für $sub: dieser Grauzonen-Weg ist nur für die Besitzerin (Schlüssel mit Recht grauzone)."
              SA_SET[$var]=alle ;;
        *) die "Aufruf: ghostnode socialapi $sub an|aus|besitzerin|alle|status" ;;
    esac
    if [ "$var" = SOCIALAPI_REDDITAPIS ] && [ "${SA_SET[$var]}" = besitzerin ] && [ -z "$(sa_file_val "$SA_ENV" REDDITAPIS_KEY)" ] && [ -z "${REDDITAPIS_KEY:-}" ]; then warn "RedditAPIs: noch kein Schlüssel – ghostnode socialapi zugang (REDDITAPIS_KEY)"; fi
    if [ "$var" = SOCIALAPI_REDDIT_APP ] && [ "${SA_SET[$var]}" = besitzerin ] && { [ -z "$(sa_file_val "$SA_ENV" REDDIT_APP_CLIENT_ID)" ] || [ -z "$(sa_file_val "$SA_ENV" REDDIT_APP_USER_AGENT)" ]; }; then warn "Reddit-App: noch nicht eingerichtet (Client-ID und User-Agent) – ghostnode socialapi zugang"; fi
    sa_env_write
    sa_restart
    case "${SA_SET[$var]}" in
        alle) ok "$sub: alle – jedes Konto mit 18+-Freigabe der Webseite (Not-Aus und 18+-Tor gelten weiter) – Dienst neu gestartet" ;;
        besitzerin) ok "$sub: besitzerin (nur Besitzerin) – Dienst neu gestartet" ;;
        *) ok "$sub: aus – Dienst neu gestartet" ;;
    esac
}
sa_update() {   # „update“ (auch aus „ghostnode update“): Code abgleichen, nur bei Änderung neu starten
    local rc=0
    sa_installed || { warn "GhostSocial API ist nicht eingerichtet – ghostnode socialapi install"; return 1; }
    step "GhostSocial API"
    sa_install_code "$(sa_src)" "$SA_DIR" || rc=$?
    case $rc in
        0) sa_code_perms || true; sa_env_write; write_unit "$SA_UNIT" "GhostSocial API (Zwischenspeicher vor fremden Plattformen)" "$SA_DIR" app.js "$SA_ENV" "$SA_USER" "$SA_DATA" "$SA_PIXIV_ENV"; sa_restart; ok "aktualisiert und neu gestartet" ;;
        1) sa_code_perms || true
           if is_active "$SA_UNIT"; then ok "unverändert"; else sa_restart; ok "unverändert – Rechte geprüft, Dienst neu gestartet"; fi ;;
        *) return 1 ;;
    esac
}
sa_zugang() {   # Zugangsdaten der Plattformen eintragen (unsichtbar, nie auf dem Bildschirm oder in der Prozessliste) → $SA_ENV
    local v nv lbl st
    [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
    sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    echo "Zugänge der GhostSocial API – Enter = Wert behalten, ein einzelnes Minus (-) = Wert löschen. Hinweise je Plattform: docs/social-api.md"
    for v in "${SA_SECRET_VARS[@]}" SOCIALAPI_MASTODON_DEFAULT SOCIALAPI_X_DAILY_READS SOCIALAPI_REDDIT_OPENRSS SOCIALAPI_REDDITAPIS_BUDGET; do
        case $v in
            REDDIT_CLIENT_ID) lbl="Reddit: Client-ID (offizielle Data API)";;
            REDDIT_CLIENT_SECRET) lbl="Reddit: Client-Secret";;
            REDDIT_APP_CLIENT_ID) lbl="Reddit-App: Client-ID einer öffentlichen Mobil-App (Grauzone, nur Besitzerin; kein Benutzerkonto, kein Passwort)";;
            REDDIT_APP_USER_AGENT) lbl="Reddit-App: User-Agent der App";;
            REDDIT_APP_HEADERS) lbl="Reddit-App: weitere Köpfe als JSON (optional, z. B. {\"Kopf\":\"Wert\"})";;
            REDDITAPIS_KEY) lbl="RedditAPIs: API-Schlüssel (Dritter, bezahlt je Abruf – Grauzone, nur Besitzerin; nie Reddit-Passwörter)";;
            SOCIALAPI_REDDITAPIS_BUDGET) lbl="RedditAPIs: Tagesbudget in Abrufen (Vorgabe 500)";;
            OPENRSS_TOKEN) lbl="Open RSS: Token (Grauzone – nur Besitzerin)";;
            YOUTUBE_API_KEY) lbl="YouTube: API-Schlüssel (Data API v3)";;
            X_BEARER_TOKEN) lbl="X: Bearer-Token (offizielle API, kostet je Abruf)";;
            SOCIALAPI_MASTODON_TOKEN) lbl="Mastodon: Token der eigenen Instanz (read:statuses, read:search; optional)";;
            SOCIALAPI_MASTODON_DEFAULT) lbl="Mastodon: eigene Instanz (z. B. social.$DOMAIN) – ist auch GhostSocials";;
            SOCIALAPI_GHOSTSOCIALS_TOKEN) lbl="GhostSocials: eigenes Token, nur wenn GhostSocials eine andere Instanz als oben ist (sonst gilt das Mastodon-Token; optional)";;
            SOCIALAPI_GHOSTPICTURES_TOKEN) lbl="GhostPictures (eigenes Pixelfed): Token mit Recht read (Pixelfed liefert Beiträge nur mit Token; optional)";;
            SOCIALAPI_X_DAILY_READS) lbl="X: Tagesbudget in Lesezugriffen (0 = aus)";;
            SOCIALAPI_REDDIT_OPENRSS) lbl="Reddit über Open RSS: aus | besitzerin (Grauzone – nur Besitzerin)";;
        esac
        nv=$(sa_file_val "$SA_ENV" "$v"); [ -n "$nv" ] && st="gesetzt" || st="leer"
        case " ${SA_SECRET_VARS[*]} " in
            *" $v "*) read -r -s -p "  $lbl ($st, unsichtbar): " nv; echo ;;
            *) read -r -p "  $lbl ($st${nv:+: $nv}): " nv ;;
        esac
        nv=$(printf '%s' "$nv" | tr -d '[:space:]')
        [ -n "$nv" ] || continue
        [ "$nv" = - ] && nv=''
        SA_SET[$v]=$nv
    done
    nv=$(sa_file_val "$SA_BOT_ENV" OWNER_ID)
    read -r -p "  Discord-Bot: deine Discord-ID (Grauzonen-Quellen im Bot nur für dich; ${nv:-leer}): " v
    v=$(printf '%s' "$v" | tr -d '[:space:]')
    if [ "$v" = - ]; then SA_SET[OWNER_ID]=''; elif [[ "$v" =~ ^[1-9][0-9]{16,19}$ ]]; then SA_SET[OWNER_ID]=$v; elif [ -n "$v" ]; then warn "Keine gültige Discord-ID – unverändert."; fi
    sa_env_write
    sa_restart
    ok "Gespeichert: $SA_ENV (0600) – Dienst neu gestartet. Stand: ghostnode socialapi status"
}
sa_status() {
    local j
    step "GhostSocial API"
    if ! sa_installed; then warn "nicht eingerichtet – ghostnode socialapi install"; return 0; fi
    is_active "$SA_UNIT" && ok "Dienst $SA_UNIT läuft" || warn "Dienst $SA_UNIT läuft nicht (journalctl -u $SA_UNIT -n 30) – Reparatur: ghostnode socialapi update"
    if id "$SA_USER" >/dev/null 2>&1 && command -v runuser >/dev/null 2>&1 && ! runuser -u "$SA_USER" -- test -x "$SA_DIR" 2>/dev/null; then warn "$SA_USER darf $SA_DIR nicht betreten – ghostnode socialapi update setzt die Rechte"; fi
    sa_health && ok "antwortet auf 127.0.0.1:$SA_PORT" || warn "antwortet nicht auf 127.0.0.1:$SA_PORT"
    ok "Einstellungen: $SA_ENV ($(stat -c '%a %U:%G' "$SA_ENV" 2>/dev/null))"
    [ -f "$SA_WEB_ENV" ] && ok "Schlüssel Webseite: $SA_WEB_ENV ($(stat -c '%a %U:%G' "$SA_WEB_ENV" 2>/dev/null))" || warn "Schlüssel der Webseite fehlt – ghostnode socialapi install"
    [ -f "$SA_BOT_ENV" ] && ok "Schlüssel Bot: $SA_BOT_ENV ($(stat -c '%a %U:%G' "$SA_BOT_ENV" 2>/dev/null))"
    [ -f "$SA_PIXIV_ENV" ] && ok "Pixiv-Login: gesetzt ($SA_PIXIV_ENV, $(stat -c '%a %U:%G' "$SA_PIXIV_ENV" 2>/dev/null))"
    j=$(sa_api /v1/status) || j=''
    if [ -n "$j" ] && command -v node >/dev/null 2>&1; then
        printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const j=JSON.parse(s);if(!j.ok)throw 0;
console.log("  Zwischenspeicher: "+j.cache.backend+" · 18+ "+(j.adult?"möglich (nur mit Recht und Tor des Aufrufers)":"AUS"+(j.panic?" (Not-Aus)":"")));
for(const p of j.providers)console.log("  "+(p.enabled?"✔":"–")+" "+p.label.padEnd(9)+" "+((p.grey?"Grauzone – ":"offiziell – ")+({alle:"für alle",besitzerin:"nur Besitzerin",aus:"aus"}[p.access||(p.grey?"besitzerin":"alle")]||"?")).padEnd(26)+" "+String(p.hint||"").replace(/[^\x20-\x7e -￿]/g,"").slice(0,120)+(p.budget?" · heute "+p.budget.used+"/"+p.budget.limit:""));
for(const w of j.warnings||[])console.log("  ⚠ "+String(w).slice(0,160));}catch(e){console.log("  (Status nicht lesbar)")}})' 2>/dev/null || true
    fi
}
sa_remove() {   # Dienst und Code entfernen, Schlüssel der Aufrufer löschen (Webseite/Bot nutzen dann wieder ihre eigenen Wege); Einstellungen bleiben
    step "GhostSocial API entfernen"
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$SA_UNIT" >/dev/null 2>&1 || true; rm -f "/etc/systemd/system/$SA_UNIT.service"; systemctl daemon-reload 2>/dev/null || true; fi
    [ -n "$SA_DIR" ] && [ "$(basename "$SA_DIR")" = socialapi ] || die "Ordner unklar – nichts gelöscht."
    rm -rf "${SA_DIR:?}" "$SA_DIR.new" "$SA_DIR.old"
    rm -f "$SA_WEB_ENV" "$SA_BOT_ENV"
    [ -d "$SA_DATA" ] && rm -rf "${SA_DATA:?}/cache.sqlite" "$SA_DATA/cache.sqlite-wal" "$SA_DATA/cache.sqlite-shm" "$SA_DATA/cache"
    ok "Dienst, Code, Zwischenspeicher und die Schlüssel der Aufrufer entfernt. Zugänge bleiben in $SA_ENV – wieder an: ghostnode socialapi install"
}
sa_reddit() {   # sa_reddit SUBREDDIT [neu|hot|top] [--nsfw] – erste 10 Beiträge über den Webcache (Besitzerin-Schlüssel, Grauzone). Schlüssel nur über stdin an curl, nie auf der Befehlszeile, nie auf dem Bildschirm.
    local sub=${1:-} sort=${2:-hot} nsfw=0 a key j
    for a in "${ARGS[@]}"; do [ "$a" = --nsfw ] && nsfw=1; done
    sub=${sub#/}; sub=${sub#r/}
    [[ "$sub" =~ ^[A-Za-z0-9_]{2,21}$ ]] || die "Aufruf: ghostnode socialapi reddit <subreddit> [neu|hot|top] [--nsfw]"
    case "$sort" in neu|new) sort=new ;; hot|top) ;; --*) sort=hot ;; *) die "Sortierung: neu, hot oder top" ;; esac
    sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    key=$(sa_file_val "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY); [ -n "$key" ] || die "Besitzerin-Schlüssel fehlt – ghostnode socialapi install"
    j=$(printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 25 -K - "http://127.0.0.1:$SA_PORT/v1/reddit/bulk/$sub/$sort?nsfw=$nsfw&limit=10" 2>/dev/null) || j=''
    [ -n "$j" ] || die "Die GhostSocial API antwortet nicht (ghostnode socialapi status)."
    command -v node >/dev/null 2>&1 || die "Node.js fehlt – Ausgabe nicht möglich."
    printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){console.log("  Antwort nicht lesbar");process.exit(1)}
const c=x=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,200);
if(!j.ok){const e=j.error||{};const m={provider_not_configured:"keine Quelle eingerichtet (ghostnode socialapi zugang)",budget_exhausted:"Tageskontingent aufgebraucht",grauzone_only:"Zugang darf die Grauzone nicht nutzen",rate_limited:"Quelle bremst gerade"};console.log("  Fehler: "+(m[e.code]||c(e.message||e.code||"unbekannt")));process.exit(1)}
const it=(j.items||[]).slice(0,10);if(!it.length)console.log("  Keine Beiträge.");
it.forEach((p,i)=>{const u=String(p.url||"");console.log(String(i+1).padStart(2)+". "+(p.nsfw?"[18+] ":"")+c(p.title)+"\n    u/"+c(p.author&&p.author.handle)+" · "+(p.statistics&&p.statistics.likes!=null?p.statistics.likes:"?")+" Punkte · "+(/^https:\/\//.test(u)?c(u):""))})})'
}
sa_get_owner() {   # sa_get_owner WEG → JSON mit dem Besitzerin-Schlüssel (nur über stdin an curl, nie auf Befehlszeile oder Bildschirm)
    local key
    sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    key=$(sa_file_val "$SA_WEB_ENV" GN_SOCIALAPI_OWNER_KEY); [ -n "$key" ] || die "Besitzerin-Schlüssel fehlt – ghostnode socialapi install"
    printf 'header = "Authorization: Bearer %s"\n' "$key" | curl -s -m 25 -K - "http://127.0.0.1:$SA_PORT$1" 2>/dev/null || true
}
sa_print_list() {   # JSON (stdin) einer GhostSocial-API-Liste → kompakte Tabelle; keine Medien, nur Text und Links
    command -v node >/dev/null 2>&1 || die "Node.js fehlt – Ausgabe nicht möglich."
    node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{let j;try{j=JSON.parse(s)}catch(e){console.log("  Die GhostSocial API antwortet nicht (ghostnode socialapi status).");process.exit(1)}
const c=(x,n)=>String(x==null?"":x).replace(/[\u0000-\u001f\u007f]/g," ").slice(0,n||200);
if(!j.ok){const e=j.error||{};const m={provider_not_configured:"Quelle ist aus (ghostnode socialapi <quelle> an)",grauzone_only:"Zugang darf diese Quelle nicht nutzen",adult_paused:"18+ ist abgeschaltet (Not-Aus)",rate_limited:"Quelle bremst gerade",upstream_budget:"Quelle bremst gerade",not_found:"nicht gefunden",provider_refused:"Quelle verweigert den Zugriff"};console.log("  Fehler: "+(m[e.code]||c(e.message||e.code||"unbekannt")));process.exit(1)}
const mode=process.argv[1];
if(mode==="tags"){const it=(j.items||[]);console.log("  "+it.map(t=>c(t.value,40)+" ("+(t.followers||0)+")").join(" · "));return}
if(j.item&&!j.items&&!j.item.media){const u=j.item;console.log("  "+c(u.handle)+" – "+c(u.name)+" · "+(u.statistics.followers==null?"?":u.statistics.followers)+" Folgende · "+(u.statistics.posts==null?"?":u.statistics.posts)+" Beiträge\n  "+c(u.url));return}
const it=(j.items||(j.item?[j.item]:[])).slice(0,20);if(!it.length)console.log("  Keine Beiträge"+(j.adult_filtered?" ("+j.adult_filtered+" 18+ ausgeblendet – --nsfw)":"")+".");
it.forEach((p,i)=>{const m=(p.media||[])[0]||{};const kind=m.type==="video"?"▶ Video"+(m.duration?" "+Math.round(m.duration)+" s":""):m.type==="gif"?"GIF":m.type==="image"?"Bild":"Text";
console.log(String(i+1).padStart(2)+". "+(p.nsfw?"[18+] ":"")+c(p.title||p.description,90)+"\n    "+c(p.author&&p.author.handle,40)+" · "+kind+((p.media||[]).length>1?" (+"+((p.media||[]).length-1)+")":"")+((p.tags||[]).length?" · "+c(p.tags.slice(0,4).join(", "),60):"")+" · "+(/^https:\/\//.test(String(p.url||""))?c(p.url):""))});
if(j.cursor)console.log("  … weitere Seite: "+(mode==="redgifs"?"--seite="+c(j.cursor,6):"(Cursor vorhanden)"))})' "${1:-}"
}
sa_redgifs() {   # sa_redgifs suche <text> [--sort=] [--seite=] | creator <name> | tags | gif <id|adresse>  – nur Text/Links, nie Downloads
    local sub=${1:-} arg=${2:-} a sort=trending seite=1 q j
    for a in "${ARGS[@]}"; do case "$a" in --sort=*) sort=${a#--sort=} ;; --seite=*) seite=${a#--seite=} ;; esac; done
    case "$sort" in trending|top|top7|top28|latest) ;; *) die "Sortierung: trending, top, top7, top28 oder latest" ;; esac
    [[ "$seite" =~ ^[1-9][0-9]{0,3}$ ]] || die "--seite= muss eine Zahl sein"
    case "$sub" in
        suche) q=$(printf '%s ' "${@:2}" | sed 's/ *$//'); [ -n "$q" ] && [ "${#q}" -le 100 ] || die "Aufruf: ghostnode socialapi redgifs suche <text> [--sort=…] [--seite=N]"
               q=$(printf '%s' "$q" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>process.stdout.write(encodeURIComponent(s)))')
               j=$(sa_get_owner "/v1/redgifs/search?q=$q&adult=1&limit=20&sort=$sort&cursor=$seite"); printf '%s' "$j" | sa_print_list redgifs ;;
        creator) [[ "$arg" =~ ^@?[A-Za-z0-9_.-]{2,60}$ ]] || die "Aufruf: ghostnode socialapi redgifs creator <name>"; arg=${arg#@}
               j=$(sa_get_owner "/v1/redgifs/user/$arg?adult=1"); printf '%s' "$j" | sa_print_list redgifs
               j=$(sa_get_owner "/v1/redgifs/feed/$arg?adult=1&limit=20&sort=latest&cursor=$seite"); printf '%s' "$j" | sa_print_list redgifs ;;
        tags) j=$(sa_get_owner "/v1/redgifs/tags?adult=1&limit=60"); printf '%s' "$j" | sa_print_list tags ;;
        gif) arg=$(printf '%s' "$arg" | sed -E 's#^https://(www\.|v3\.)?redgifs\.com/(watch|ifr)/##; s#[?\#].*$##')
             [[ "$arg" =~ ^[A-Za-z]{3,80}$ ]] || die "Aufruf: ghostnode socialapi redgifs gif <id|https://www.redgifs.com/watch/…>"
             j=$(sa_get_owner "/v1/redgifs/post/${arg,,}?adult=1"); printf '%s' "$j" | sa_print_list redgifs ;;
        *) die "Aufruf: ghostnode socialapi redgifs suche <text> [--sort=…] [--seite=N] | creator <name> | tags | gif <id|adresse>" ;;
    esac
}
sa_fxtwitter() {   # sa_fxtwitter konto <name> | post <id|adresse>  [--nsfw]
    local sub=${1:-} arg=${2:-} a nsfw=0 j
    for a in "${ARGS[@]}"; do [ "$a" = --nsfw ] && nsfw=1; done
    case "$sub" in
        konto) arg=${arg#@}; [[ "$arg" =~ ^[A-Za-z0-9_]{1,15}$ ]] || die "Aufruf: ghostnode socialapi fxtwitter konto <name>"
               j=$(sa_get_owner "/v1/fxtwitter/user/$arg?adult=$nsfw"); printf '%s' "$j" | sa_print_list x
               j=$(sa_get_owner "/v1/fxtwitter/feed/$arg?adult=$nsfw&limit=20"); printf '%s' "$j" | sa_print_list x ;;
        post) arg=$(printf '%s' "$arg" | sed -E 's#^https://(www\.)?(x|twitter)\.com/[A-Za-z0-9_]{1,15}/status/##; s#[/?\#].*$##')
              [[ "$arg" =~ ^[0-9]{5,25}$ ]] || die "Aufruf: ghostnode socialapi fxtwitter post <id|https://x.com/…/status/…>"
              j=$(sa_get_owner "/v1/fxtwitter/post/$arg?adult=$nsfw"); printf '%s' "$j" | sa_print_list x ;;
        *) die "Aufruf: ghostnode socialapi fxtwitter konto <name> | post <id|adresse> [--nsfw]" ;;
    esac
}
sa_pixiv_zugang() {   # sa_pixiv_zugang [loeschen] [--stdin] – Pixiv-Login (Cookie PHPSESSID) der Besitzerin: unsichtbar aus dem Terminal oder über stdin,
                      # nie über die Befehlszeile, nie auf dem Bildschirm, nie im Protokoll. Datei 0600 root; systemd liest sie vor dem Benutzerwechsel.
    local sub=${1:-} a stdin=0 v='' PIXIV_PHPSESSID
    for a in "${ARGS[@]}"; do [ "$a" = --stdin ] && stdin=1; done
    sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    case "$sub" in
        loeschen|löschen|entfernen)
            rm -f "$SA_PIXIV_ENV"; sa_restart
            ok "Pixiv-Login gelöscht ($SA_PIXIV_ENV) – Dienst neu gestartet; Pixiv ist damit aus."; return 0 ;;
        '') ;;
        *) die "Aufruf: ghostnode socialapi pixiv zugang [--stdin] | pixiv zugang loeschen" ;;
    esac
    if [ "$stdin" = 1 ]; then IFS= read -r v || true
    else
        [ -t 0 ] || die "Bitte direkt im Terminal ausführen – oder den Wert über „--stdin“ übergeben (nie als Argument)."
        echo "Pixiv-Login für die GhostSocial API (Grauzone – nur für dich). Empfohlen: ein ZWEITES Pixiv-Konto, in dessen Einstellungen"
        echo "„R-18-Werke anzeigen“ an ist. Wert: Cookie „PHPSESSID“ von www.pixiv.net (Browser → Entwicklerwerkzeuge → Speicher → Cookies)."
        echo "Pixiv verbietet automatisches Abrufen (Nutzungsbedingungen Art. 14) und kann das Konto sperren."
        read -r -s -p "  PHPSESSID (unsichtbar): " v; echo
    fi
    # typische Kopierfehler aufräumen: Leerzeichen, Anführungszeichen, „Cookie:“, ganze Cookie-Zeile (dann nur PHPSESSID daraus)
    v=${v//[[:space:]]/}; v=${v//\"/}; v=${v//\'/}; v=${v#Cookie:}; v=${v#cookie:}
    if [[ "$v" == *PHPSESSID=* ]]; then v=${v#*PHPSESSID=}; v=${v%%;*}; fi
    v=${v%;}
    if ! [[ "$v" =~ ^[0-9]{1,12}_[A-Za-z0-9]{16,80}$ ]]; then
        local why="Form stimmt nicht"
        if [ -z "$v" ]; then why="leer"
        elif [[ "$v" =~ ^[A-Za-z0-9]{16,80}$ ]]; then why="die Zahl (deine Pixiv-Nutzer-ID) mit „_“ am Anfang fehlt – nicht angemeldet oder anderes Cookie (z. B. device_token)"
        elif [[ "$v" =~ ^[0-9]+$ ]]; then why="nur eine Zahl – der Teil nach „_“ fehlt (beim Kopieren abgeschnitten?)"
        elif [[ "$v" =~ ^[0-9]{1,12}_ ]]; then why="Anfang passt, aber der Rest hat falsche Zeichen oder Länge (${#v} Zeichen)"; fi
        die "Das ist kein Pixiv-PHPSESSID ($why) – nichts gespeichert. So geht es: auf www.pixiv.net ANGEMELDET → F12 → Reiter „Anwendung“ (Firefox: „Web-Speicher“) → Cookies → https://www.pixiv.net → Zeile „PHPSESSID“ → Wert kopieren. Er sieht aus wie 12345678_AbCdEf… (deine Nutzer-ID, „_“, dann 16–80 Buchstaben/Ziffern)."
    fi
    PIXIV_PHPSESSID=$v; v=''
    install -d -m 0750 "$CONF_DIR"
    save_kv "$SA_PIXIV_ENV" PIXIV_PHPSESSID; PIXIV_PHPSESSID=''
    chown root:root "$SA_PIXIV_ENV" 2>/dev/null || true; chmod 600 "$SA_PIXIV_ENV"
    sa_restart
    ok "Pixiv-Login gespeichert: $SA_PIXIV_ENV (0600 root, nie auf dem Bildschirm) – Dienst neu gestartet."
    [ "$(sa_file_val "$SA_ENV" SOCIALAPI_PIXIV)" = besitzerin ] || warn "Pixiv ist noch aus – einschalten: ghostnode socialapi pixiv besitzerin"
}
sa_nitter_hosts() {   # sa_nitter_hosts WERT… → geprüfte Liste „a.b,c.d“ auf stdout (https, nur Rechnernamen, höchstens 10, doppelte raus); 1 = ungültig
    local raw h out=() seen=" "
    raw=$(printf '%s ' "$@" | tr ',' ' ' | tr '[:upper:]' '[:lower:]')
    for h in $raw; do
        h=${h#https://}; h=${h%/}
        if [[ ! "$h" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$ ]] || [ ${#h} -gt 253 ] || [[ "$h" =~ \.(local|localhost|internal|lan|home|arpa|onion)$ ]]; then
            echo "„${h//[^[:print:]]/}“ ist kein gültiger Rechnername (nur z. B. nitter.example.org – kein http://, keine IP, kein Port, kein Pfad)" >&2; return 1
        fi
        [[ "$seen" == *" $h "* ]] && continue
        seen+="$h "; out+=("$h")
    done
    [ ${#out[@]} -le 10 ] || { echo "Höchstens 10 Instanzen." >&2; return 1; }
    local IFS=,; printf '%s' "${out[*]}"
}
sa_nitter_instanzen() {   # sa_nitter_instanzen [a.b,c.d … | loeschen] – Liste fremder Nitter-Instanzen (Grauzone, nur Besitzerin); ohne Wert: anzeigen
    local list cur
    sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"
    cur=$(sa_file_val "$SA_ENV" SOCIALAPI_NITTER_INSTANCES)
    case "${1:-}" in
        '') echo "  Nitter-Instanzen: ${cur:-(keine – Quelle aus)}"; echo "  Ändern: ghostnode socialapi nitter instanzen a.example,b.example | instanzen loeschen"; return 0 ;;
        loeschen|löschen|leer) SA_SET[SOCIALAPI_NITTER_INSTANCES]='' ;;
        *) list=$(sa_nitter_hosts "$@") || die "Nichts gespeichert."; SA_SET[SOCIALAPI_NITTER_INSTANCES]=$list ;;
    esac
    sa_env_write
    sa_restart
    if [ -z "${SA_SET[SOCIALAPI_NITTER_INSTANCES]}" ]; then ok "Nitter-Instanzen gelöscht – Quelle aus. Dienst neu gestartet."; return 0; fi
    ok "Nitter-Instanzen: ${SA_SET[SOCIALAPI_NITTER_INSTANCES]} – Dienst neu gestartet."
    echo "  Grauzone: inoffiziell über fremde Instanzen (X-Nutzungsbedingungen), unzuverlässig; Instanzen kommen und gehen – Status: ghostnode socialapi nitter status"
    [ "$(sa_file_val "$SA_ENV" SOCIALAPI_NITTER)" = besitzerin ] || warn "Nitter ist noch aus – einschalten: ghostnode socialapi nitter besitzerin"
}
sa_nitter_status() {   # Instanzen mit letztem Erfolg/Fehler aus dem Dienststatus (nur Rechnernamen + Fehlercodes, nie Konten)
    local j; echo "  Instanzen (Einstellung): $(sa_file_val "$SA_ENV" SOCIALAPI_NITTER_INSTANCES)"
    [ -n "$(sa_file_val "$SA_ENV" SOCIALAPI_NITTER_LOCAL)" ] && echo "  Eigene Instanz: $(sa_file_val "$SA_ENV" SOCIALAPI_NITTER_LOCAL) (zuerst gefragt; ghostnode nitter status)"
    j=$(sa_api /v1/status 2>/dev/null) || return 0
    [ -n "$j" ] && command -v node >/dev/null 2>&1 || return 0
    printf '%s' "$j" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{try{const p=(JSON.parse(s).providers||[]).find(x=>x.id==="nitter");for(const i of (p&&p.instances)||[]){const c=v=>String(v==null?"":v).replace(/[^\x20-\x7e]/g,"").slice(0,80);console.log("    "+c(i.host)+(i.local?" (eigene Instanz)":"")+": "+c(i.state)+(i.last_ok?" · letzter Erfolg "+c(i.last_ok):"")+(i.last_fail?" · letzter Fehler "+c(i.last_fail)+" ("+c(i.error)+")":"")+(i.retry_after?" · wieder in "+Math.ceil(i.retry_after/60)+" min":""))}}catch(e){}})' 2>/dev/null || true
}
cmd_socialapi() {   # ghostnode socialapi|webcache [status|install|update|zugang|remove|reddit-direkt …|redditapis …]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) sa_status ;;
        restart|neustart) sa_installed || die "GhostSocial API ist nicht eingerichtet – zuerst: ghostnode socialapi install"; sa_restart
            local i=0; while [ $i -lt 10 ] && ! sa_health; do sleep 1; i=$((i + 1)); done
            if sa_health; then ok "GhostSocial API neu gestartet – antwortet auf 127.0.0.1:$SA_PORT"; else warn "GhostSocial API antwortet nicht – journalctl -u $SA_UNIT -n 30"; fi ;;
        install|an) sa_install ;;
        update) sa_update || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        zugang) sa_zugang ;;
        remove|aus) sa_remove ;;
        reddit) sa_reddit "${pos[1]:-}" "${pos[2]:-hot}" ;;
        redgifs) case "${pos[1]:-status}" in suche|creator|tags|gif) sa_redgifs "${pos[@]:1}" ;; *) sa_switch redgifs "${pos[1]:-status}" ;; esac ;;
        fxtwitter) case "${pos[1]:-status}" in konto|post) sa_fxtwitter "${pos[@]:1}" ;; *) sa_switch fxtwitter "${pos[1]:-status}" ;; esac ;;
        pixiv) case "${pos[1]:-status}" in zugang) sa_pixiv_zugang "${pos[2]:-}" ;; *) sa_switch pixiv "${pos[1]:-status}" ;; esac ;;
        nitter) case "${pos[1]:-status}" in instanzen) sa_nitter_instanzen "${pos[@]:2}" ;; status) sa_switch nitter status; sa_nitter_status ;; *) sa_switch nitter "${pos[1]}" ;; esac ;;
        *) if sa_source_row "${pos[0]}"; then sa_switch "${pos[0]}" "${pos[1]:-status}"
           else die "Aufruf: ghostnode socialapi [status|install|update|zugang|remove|reddit <subreddit> [neu|hot|top] [--nsfw]|<quelle> an|aus|besitzerin|alle|status]  Quellen: $(sa_source_ids)(Alias: ghostnode webcache …)"; fi ;;
    esac
}
# <<< gn-socialapi
