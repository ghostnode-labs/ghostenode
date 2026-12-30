# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-versionen: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-versionen (Updater für die fest eingetragenen Werkzeuge – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/versionen_root_test.sh)
# „ghostnode versionen“: je Werkzeug installiert · fest eingetragen · neueste stabile Veröffentlichung · Sicherheitshinweis (eigene Umsetzung;
# Quellen nur die offiziellen: GitHub-Tags per „git ls-remote“, Release-Hinweise über die öffentliche GitHub-API, ghcr.io-Manifeste,
# phpmyadmin.net/version.json, getcomposer.org/versions, die SHA-256-/Signaturdateien der Veröffentlichungen).
# „ghostnode versionen update WERKZEUG|alle [--ja]“: neue Version UND ihre Prüfdaten aus der offiziellen Quelle holen und bestätigen
# (Mastodon: Digest des Multi-Arch-Index, selbst nachgerechnet · Mailcow: Commit des Tags · Pelican/Composer: offizielle Prüfsummendatei ·
# phpMyAdmin/Roundcube/rclone: SHA-256 + GPG-Signatur mit festem Fingerabdruck), Unterschied + Release-Hinweise zeigen, nur nach „ja“
# (Hauptversionen zusätzlich „hauptversion“, nie mit --ja), Backup vorher, dann die neuen Festlegungen nach $VER_FILE (0600 root) und
# den Update-Weg des Werkzeugs. Schlägt er fehl, gilt wieder die alte Datei.
# $VER_FILE wird NIE ausgeführt („source“): nur bekannte Variablen, nur gültige Formen, nur NEUER als das Script und im selben Kanal
# (stabil bleibt stabil) – sonst gelten die Werte oben im Script. Der Agent ruft täglich nur „versionen pruefen“ auf (installiert nie etwas).
VER_FILE=$CONF_DIR/versions.env
VER_STATE=/var/lib/ghostnode
VER_TMP=/var/tmp
VER_BACKUP_BIN=/usr/local/sbin/ghostnode-backup
VER_MAX_AGE=21600                         # „ghostnode check“: Zwischenspeicher höchstens 6 h alt
VER_OWNER_UID=0
VER_SELF=$(readlink -f "$0")
VER_TOOLS=(mastodon mailcow pelican-panel pelican-wings composer phpmyadmin roundcube rclone ntfy forgejo owncast libretranslate piper ghostsky)
RCLONE_GPG_FPR=FBF737ECE9F8AB18604BD2AC93935E02FF3B54FA   # Nick Craig-Wood (rclone-Release-Schlüssel, signiert SHA256SUMS)
RCLONE_KEY_URL=https://keys.openpgp.org/vks/v1/by-fingerprint/$RCLONE_GPG_FPR   # es zählt allein der Fingerabdruck
VER_SEC_RE='GHSA-[0-9a-z]{4}-|CVE-[0-9]{4}-[0-9]+|[Ss]ecurity|[Ss]icherheit'

ver_say_err() { echo "  ${c_warn:-}⚠${c_0:-} $*" >&2; }
ver_name() {
    case "$1" in
        mastodon) echo "Mastodon" ;; mailcow) echo "Mailcow" ;; pelican-panel) echo "Pelican-Panel" ;; pelican-wings) echo "Pelican-Wings" ;;
        composer) echo "Composer (Panel)" ;; phpmyadmin) echo "phpMyAdmin" ;; roundcube) echo "Roundcube (Webmail)" ;; rclone) echo "rclone (Cloud-Kopie)" ;; ntfy) echo "ntfy (GhostPush)" ;; forgejo) echo "Forgejo (GhostCode)" ;; owncast) echo "Owncast (GhostLive)" ;; libretranslate) echo "LibreTranslate" ;; piper) echo "Piper (GhostTTS)" ;; ghostsky) echo "Bluesky-PDS (GhostSky)" ;;
        *) return 1 ;;
    esac
}
ver_vars() {   # Variablen einer Festlegung – die erste ist immer die Version
    case "$1" in
        mastodon) echo MSTDN_VERSION MSTDN_DIGEST MSTDN_STREAMING_DIGEST ;;
        mailcow) echo MCOW_VERSION MCOW_COMMIT ;;
        pelican-panel) echo PEL_PANEL_VERSION PEL_PANEL_SHA256 ;;
        pelican-wings) echo PEL_WINGS_VERSION PEL_WINGS_SHA256_AMD64 PEL_WINGS_SHA256_ARM64 ;;
        composer) echo PEL_COMPOSER_VERSION PEL_COMPOSER_SHA256 ;;
        phpmyadmin) echo PMA_VERSION PMA_SHA256 ;;
        roundcube) echo RC_VERSION RC_SHA256 ;;
        rclone) echo RCLONE_VERSION RCLONE_SHA256_AMD64 RCLONE_SHA256_ARM64 ;;
        ntfy) echo PUSH_VERSION PUSH_SHA256_AMD64 PUSH_SHA256_ARM64 ;;
        forgejo) echo GHC_VERSION GHC_SHA256_AMD64 GHC_SHA256_ARM64 ;;
        owncast) echo GLIVE_VERSION GLIVE_SHA256_AMD64 GLIVE_SHA256_ARM64 ;;
        libretranslate) echo GTR_VERSION ;;   # nur Anzeige: eine neue Version braucht neue Sperrlisten (kommt mit einem GhostNode-Update)
        piper) echo GTTS_VERSION ;;   # ebenso nur Anzeige (Sperrliste)
        ghostsky) echo SKY_VERSION ;;   # nur Anzeige: neues Abbild = neuer Digest + gelesene Änderungen (kommt mit einem GhostNode-Update)
        *) return 1 ;;
    esac
}
ver_val_re() {   # erlaubte Form je Variable (alles andere wird abgelehnt)
    case "$1" in
        MSTDN_VERSION|RCLONE_VERSION) echo '^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$' ;;
        PEL_PANEL_VERSION|PEL_WINGS_VERSION) echo '^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}(-(rc|beta|alpha)\.?[0-9]{1,3})?$' ;;
        MCOW_VERSION) echo '^20[0-9]{2}-[0-9]{2}[a-z]?$' ;;
        PEL_COMPOSER_VERSION|PMA_VERSION|RC_VERSION|PUSH_VERSION|GHC_VERSION|GLIVE_VERSION|GTR_VERSION|GTTS_VERSION|SKY_VERSION) echo '^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$' ;;
        MCOW_COMMIT) echo '^[0-9a-f]{40}$' ;;
        MSTDN_DIGEST|MSTDN_STREAMING_DIGEST) echo '^sha256:[0-9a-f]{64}$' ;;
        PEL_PANEL_SHA256|PEL_WINGS_SHA256_AMD64|PEL_WINGS_SHA256_ARM64|PEL_COMPOSER_SHA256|PMA_SHA256|RC_SHA256|RCLONE_SHA256_AMD64|RCLONE_SHA256_ARM64|PUSH_SHA256_AMD64|PUSH_SHA256_ARM64|GHC_SHA256_AMD64|GHC_SHA256_ARM64|GLIVE_SHA256_AMD64|GLIVE_SHA256_ARM64) echo '^[0-9a-f]{64}$' ;;
        *) return 1 ;;
    esac
}
ver_var_ok() { local re; re=$(ver_val_re "$1") || return 1; [[ "${2:-}" =~ $re ]]; }
ver_vervar() { local v; read -r v _ <<<"$(ver_vars "$1")"; echo "$v"; }
ver_cur() {   # aktueller Wert einer Variablen (Mastodon-Digests stecken in MSTDN_*IMAGE)
    case "$1" in
        MSTDN_DIGEST) echo "${MSTDN_IMAGE##*@}" ;;
        MSTDN_STREAMING_DIGEST) echo "${MSTDN_STREAMING_IMAGE##*@}" ;;
        *) echo "${!1:-}" ;;
    esac
}
ver_set() {   # ver_set VAR WERT – nur bekannte Variablen; Mastodon: Abbild aus Tag (MSTDN_VERSION, vorher gesetzt) + Digest
    ver_var_ok "$1" "$2" || return 1
    case "$1" in
        MSTDN_DIGEST) MSTDN_IMAGE="ghcr.io/mastodon/mastodon:$MSTDN_VERSION@$2" ;;
        MSTDN_STREAMING_DIGEST) MSTDN_STREAMING_IMAGE="ghcr.io/mastodon/mastodon-streaming:$MSTDN_VERSION@$2" ;;
        *) printf -v "$1" '%s' "$2" ;;
    esac
}
ver_pin() { local v; v=$(ver_vervar "$1") && echo "${!v:-}"; }
ver_pre() { [[ "${1:-}" =~ -(rc|beta|alpha) ]]; }
ver_norm() { local v=${1#v}; v=${v/-rc/~rc}; v=${v/-beta/~beta}; v=${v/-alpha/~alpha}; printf '%s' "${v//-/.}"; }
ver_gt() { dpkg --compare-versions "$(ver_norm "$1")" gt "$(ver_norm "$2")"; }
ver_is_major() {   # TOOL ALT NEU → 0 = neue Hauptversion (Mailcow zählt nach Datum: keine Hauptversionen)
    [ "$1" = mailcow ] && return 1
    local a=${2#v} b=${3#v}; [ "${a%%.*}" != "${b%%.*}" ]
}
ver_repo() {
    case "$1" in
        mastodon) echo mastodon/mastodon ;; mailcow) echo mailcow/mailcow-dockerized ;; pelican-panel) echo pelican-dev/panel ;;
        pelican-wings) echo pelican-dev/wings ;; composer) echo composer/composer ;; roundcube) echo roundcube/roundcubemail ;; rclone) echo rclone/rclone ;; ntfy) echo binwiederhier/ntfy ;; forgejo) echo forgejo/forgejo ;; owncast) echo owncast/owncast ;; libretranslate) echo LibreTranslate/LibreTranslate ;; piper) echo OHF-Voice/piper1-gpl ;; ghostsky) echo bluesky-social/pds ;;
        *) return 1 ;;
    esac
}
ver_tag() { case "$1" in ntfy|forgejo|owncast|libretranslate|piper|ghostsky) printf 'v' ;; esac; printf '%s' "$2"; }   # Name der Veröffentlichung: ntfy/Forgejo/Owncast/LibreTranslate schreiben „v“ davor, die Festlegung nicht
ver_notes() {   # Link zu den Release-Hinweisen
    case "$1" in
        phpmyadmin) echo "https://www.phpmyadmin.net/files/$2/" ;;
        forgejo) echo "https://code.forgejo.org/forgejo/forgejo/src/branch/forgejo/release-notes-published/$2.md" ;;
        *) echo "https://github.com/$(ver_repo "$1")/releases/tag/$(ver_tag "$1" "$2")" ;;
    esac
}
ver_kv() { [ -f "$1" ] || return 0; sed -n "s/^$2='\\([^']*\\)'\$/\\1/p" "$1" | tail -n 1; }   # nur lesen, nie ausführen
ver_installed() {   # installierte Version (leer = auf diesem Server nicht eingerichtet)
    local v=""
    case "$1" in
        mastodon) v=$(ver_kv "$MSTDN_CONF" MSTDN_INSTALLED) ;;
        mailcow) v=$(ver_kv "$MCOW_CONF" MCOW_INSTALLED) ;;
        pelican-panel) v=$(ver_kv "$PEL_CONF" PEL_PANEL_INSTALLED) ;;
        pelican-wings) v=$(ver_kv "$PEL_CONF" PEL_WINGS_INSTALLED) ;;
        composer) if [ -f "$PEL_CONF" ] && [ -f "$PEL_BIN/composer" ]; then
                      if [ "$(sha256sum "$PEL_BIN/composer" | awk '{print $1}')" = "$PEL_COMPOSER_SHA256" ]; then v=$PEL_COMPOSER_VERSION; else v=anders; fi
                  fi ;;
        phpmyadmin) v=$(ver_kv "$PMA_ENV" PMA_INSTALLED) ;;
        roundcube) [ "$(ver_kv "$MP_CONF" RCW_ON)" = 1 ] && v=$(ver_kv "$MP_CONF" RCW_INSTALLED) ;;
        ntfy) declare -F push_installed >/dev/null && push_installed && v=$(readlink "$PUSH_DIR/ntfy") && v=${v#ntfy-} && v=${v%/ntfy} ;;
        forgejo) declare -F ghc_installed >/dev/null && ghc_installed && v=$(ghc_current) ;;
        owncast) declare -F glive_installed >/dev/null && glive_installed && v=$(glive_current) ;;
        libretranslate) declare -F gtr_installed >/dev/null && gtr_installed && v=$(readlink "$GTR_DIR/venv") && v=${v#venv-} && v=${v%%-*} ;;
        piper) declare -F gtts_installed >/dev/null && gtts_installed && v=$(readlink "$GTTS_DIR/venv") && v=${v#venv-} && v=${v%%-*} ;;
        ghostsky) declare -F sky_installed >/dev/null && sky_installed && v=$(sky_current_image) && v=${v%@*} && v=${v##*:} ;;
        rclone) [ -x "$CLOUD_BIN" ] && v=$("$CLOUD_BIN" version 2>/dev/null | head -n 1 | awk '$1=="rclone" {print $2}') ;;
    esac
    [[ "$v" =~ ^[A-Za-z0-9._-]{0,40}$ ]] || v=anders
    echo "$v"
}

# ---- Festlegungen aus $VER_FILE (beim Start; nie ausgeführt)
ver_overrides_load() {
    declare -gA VER_SCRIPT_PIN=() VER_OVR=() VER_OVR_NOTE=()
    VER_OVR_TOOLS=()
    local t k v line
    for t in "${VER_TOOLS[@]}"; do VER_SCRIPT_PIN[$t]=$(ver_pin "$t"); done
    [ -e "$VER_FILE" ] || [ -L "$VER_FILE" ] || return 0
    if [ -L "$VER_FILE" ] || [ ! -f "$VER_FILE" ] || [ "$(stat -c '%u %a' "$VER_FILE" 2>/dev/null)" != "$VER_OWNER_UID 600" ]; then
        ver_say_err "$VER_FILE gehört nicht root oder ist nicht 0600 – ignoriert, es gelten die Versionen im Script."; return 0
    fi
    local -A kv=()
    while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in ''|'#'*) continue ;; esac
        if [[ "$line" =~ ^([A-Z0-9_]{1,40})=\'([^\']{0,100})\'$ ]] && k=${BASH_REMATCH[1]} && v=${BASH_REMATCH[2]} && ver_var_ok "$k" "$v"; then kv[$k]=$v
        else ver_say_err "$VER_FILE: ungültige Zeile – ganze Datei ignoriert, es gelten die Versionen im Script."; return 0; fi
    done < "$VER_FILE"
    for t in "${VER_TOOLS[@]}"; do
        local vars n=0 have=0 nv sp
        read -r -a vars <<<"$(ver_vars "$t")"
        for k in "${vars[@]}"; do n=$((n + 1)); [ -n "${kv[$k]+x}" ] && have=$((have + 1)); done
        [ "$have" = 0 ] && continue
        if [ "$have" != "$n" ]; then VER_OVR_NOTE[$t]="unvollständig – ignoriert"; ver_say_err "$VER_FILE: $t unvollständig – ignoriert."; continue; fi
        nv=${kv[${vars[0]}]}; sp=${VER_SCRIPT_PIN[$t]}
        if ver_pre "$nv" && ! ver_pre "$sp"; then VER_OVR_NOTE[$t]="Vorabversion $nv, Script ist stabil – ignoriert"; ver_say_err "$VER_FILE: $t $nv ist eine Vorabversion, das Script ist stabil – ignoriert."; continue; fi
        if ! ver_gt "$nv" "$sp"; then VER_OVR_NOTE[$t]="$nv nicht neuer als das Script ($sp) – ignoriert"; continue; fi
        for k in "${vars[@]}"; do ver_set "$k" "${kv[$k]}"; VER_OVR[$k]=${kv[$k]}; done
        VER_OVR_TOOLS+=("$t")
    done
    return 0
}
ver_overrides_write() {   # alle aktiven Festlegungen atomar schreiben (0600 root), jede Zeile noch einmal geprüft
    local t k tmp
    [ -d "$(dirname "$VER_FILE")" ] || install -d -m 0750 "$(dirname "$VER_FILE")"
    tmp=$(mktemp "$VER_FILE.XXXXXX") || return 1
    chmod 600 "$tmp"
    {
        echo "# erzeugt von „ghostnode versionen update“ ($(date '+%Y-%m-%d %H:%M')) – wird nur gelesen, nie ausgeführt. Löschen = Versionen im Script."
        for t in "${VER_OVR_TOOLS[@]}"; do
            for k in $(ver_vars "$t"); do
                ver_var_ok "$k" "${VER_OVR[$k]:-}" || { rm -f "$tmp"; return 1; }
                printf "%s='%s'\n" "$k" "${VER_OVR[$k]}"
            done
        done
    } > "$tmp" || { rm -f "$tmp"; return 1; }
    mv -f "$tmp" "$VER_FILE"
}

# ---- Quellen (nur lesen)
ver_get() { curl -fsSL --proto '=https' --tlsv1.2 -m "${2:-20}" "$1"; }
ver_dl() { curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m "${3:-300}" -o "$2" "$1"; }
ver_git() { GIT_TERMINAL_PROMPT=0 git -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=20 "$@"; }
ver_candidates() {   # TOOL → Versionen, wie die offizielle Quelle sie nennt (eine je Zeile)
    local out
    case "$1" in
        phpmyadmin) out=$(ver_get "https://www.phpmyadmin.net/home_page/version.json" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["version"])' 2>/dev/null) || return 1 ;;
        composer) out=$(ver_get "https://getcomposer.org/versions" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["stable"][0]["version"])' 2>/dev/null) || return 1 ;;
        forgejo)   # nur die festgelegte LTS-Linie (Hauptversion bleibt), Quelle code.forgejo.org
            out=$(ver_git ls-remote --tags --refs https://code.forgejo.org/forgejo/forgejo 2>/dev/null | awk '{sub("^refs/tags/v", "", $2); print $2}' | grep -E "^${GHC_VERSION%%.*}\.[0-9]+\.[0-9]+$") || return 1 ;;
        *) out=$(ver_git ls-remote --tags --refs "https://github.com/$(ver_repo "$1")" 2>/dev/null | awk '{sub("^refs/tags/", "", $2); print $2}') || return 1 ;;
    esac
    [ -n "$out" ] || return 1
    case "$1" in ntfy|owncast|libretranslate|piper|ghostsky) out=$(sed 's/^v//' <<<"$out") ;; esac
    printf '%s\n' "$out"
}
ver_pick() {   # TOOL FESTGELEGT < Kandidaten → neueste gültige im selben Kanal (stabil; Vorabversionen nur, wenn schon eine festgelegt ist)
    local re c best=""
    re=$(ver_val_re "$(ver_vervar "$1")") || return 1
    while IFS= read -r c; do
        [[ "$c" =~ $re ]] || continue
        if ver_pre "$c" && ! ver_pre "$2"; then continue; fi
        if [ -z "$best" ] || ver_gt "$c" "$best"; then best=$c; fi
    done
    [ -n "$best" ] && echo "$best"
}
ver_security() {   # TOOL ALT NEU KANDIDATEN → ja | nein | unbekannt (Release-Hinweise aller Versionen zwischen ALT und NEU, höchstens 6)
    local repo c body unk=0 re list=()
    repo=$(ver_repo "$1") || { echo unbekannt; return 0; }
    re=$(ver_val_re "$(ver_vervar "$1")")
    while IFS= read -r c; do
        [[ "$c" =~ $re ]] || continue
        if ver_gt "$c" "$2" && ! ver_gt "$c" "$3"; then list+=("$c"); fi
    done <<<"$4"
    [ ${#list[@]} -gt 0 ] || list=("$3")
    mapfile -t list < <(printf '%s\n' "${list[@]}" | sort -r -V -u | head -n 6)
    for c in "${list[@]}"; do
        if [ "$1" = forgejo ]; then   # Release-Text liegt bei Forgejo als Datei im Repo (die Veröffentlichung selbst ist leer)
            body=$(ver_get "https://code.forgejo.org/forgejo/forgejo/raw/branch/forgejo/release-notes-published/$c.md") && [ -n "$body" ] || { unk=1; continue; }
        else
            body=$(ver_get "https://api.github.com/repos/$repo/releases/tags/$(ver_tag "$1" "$c")" | python3 -I -c 'import json,sys; print(json.load(sys.stdin).get("body") or "")' 2>/dev/null) || { unk=1; continue; }
        fi
        if grep -qE "$VER_SEC_RE" <<<"$body"; then echo ja; return 0; fi
    done
    [ "$unk" = 1 ] && echo unbekannt || echo nein
}

# ---- Prüfen + Zwischenspeicher (Zeile „Werkzeug|installiert|festgelegt|neueste|Update 0/1|Sicherheit|Hauptversion 0/1“ – „|“ statt Tab, damit leere Felder bleiben)
ver_scan() {   # → VER_ROWS; 0 = alle Quellen erreicht, 1 = mindestens eine nicht (kein Fehler für „check“)
    local t pin inst new sec maj upd cands bad=0
    VER_ROWS=()
    for t in "${VER_TOOLS[@]}"; do
        pin=$(ver_pin "$t"); inst=$(ver_installed "$t"); new=""; sec=-; maj=0; upd=0
        if cands=$(ver_candidates "$t") && new=$(ver_pick "$t" "$pin" <<<"$cands"); then
            if ver_gt "$new" "$pin"; then
                upd=1; sec=$(ver_security "$t" "$pin" "$new" "$cands")
                if ver_is_major "$t" "$pin" "$new"; then maj=1; fi
            fi
        else new=""; bad=1; fi
        VER_ROWS+=("$t|$inst|$pin|$new|$upd|$sec|$maj")
    done
    ver_cache_write
    return $bad
}
ver_cache_write() {   # $VER_STATE/versionen.tsv (für „check“) + versionen.json (für den Agent → status.json „available_updates“)
    local r t inst pin new upd sec maj first=1 tmp
    [ -d "$VER_STATE" ] || mkdir -p "$VER_STATE" 2>/dev/null || return 0
    printf '%s\n' "${VER_ROWS[@]}" > "$VER_STATE/versionen.tsv.tmp" && mv -f "$VER_STATE/versionen.tsv.tmp" "$VER_STATE/versionen.tsv"
    tmp=$VER_STATE/versionen.json.tmp
    {
        printf '{"checked":%s,"tools":[' "$(date +%s)"
        for r in "${VER_ROWS[@]}"; do
            IFS='|' read -r t inst pin new upd sec maj <<<"$r"
            [ "$first" = 1 ] || printf ','; first=0
            printf '{"tool":"%s","name":"%s","installed":"%s","pinned":"%s","newest":"%s","update":%s,"security":"%s","major":%s,"present":%s,"notes":"%s","cmd":"ghostnode versionen update %s"}' \
                "$t" "$(ver_name "$t")" "$inst" "$pin" "$new" "$([ "$upd" = 1 ] && echo true || echo false)" "$sec" \
                "$([ "$maj" = 1 ] && echo true || echo false)" "$([ -n "$inst" ] && echo true || echo false)" "$([ -n "$new" ] && ver_notes "$t" "$new")" "$t"
        done
        printf ']}\n'
    } > "$tmp" && chmod 644 "$tmp" && mv -f "$tmp" "$VER_STATE/versionen.json"
}
ver_cache_read() {   # → VER_ROWS aus dem Zwischenspeicher (Update neu gegen die aktuelle Festlegung bewertet); 1 = zu alt/fehlt
    local f=$VER_STATE/versionen.tsv r t inst pin new upd sec maj
    [ -f "$f" ] || return 1
    [ $(( $(date +%s) - $(stat -c %Y "$f" 2>/dev/null || echo 0) )) -lt "$VER_MAX_AGE" ] || return 1
    VER_ROWS=()
    while IFS='|' read -r t inst pin new upd sec maj; do
        ver_name "$t" >/dev/null 2>&1 || continue
        pin=$(ver_pin "$t"); inst=$(ver_installed "$t")
        if [ -n "$new" ] && ver_var_ok "$(ver_vervar "$t")" "$new" && ver_gt "$new" "$pin"; then upd=1; else upd=0; fi
        VER_ROWS+=("$t|$inst|$pin|$new|$upd|$sec|$maj")
    done < "$f"
    [ ${#VER_ROWS[@]} -gt 0 ]
}
ver_table() {
    local r t inst pin new upd sec maj hint
    printf '  %-22s %-14s %-24s %-16s %s\n' "Werkzeug" "installiert" "festgelegt" "neueste stabile" "Hinweis"
    for r in "${VER_ROWS[@]}"; do
        IFS='|' read -r t inst pin new upd sec maj <<<"$r"
        if [ -z "$new" ]; then hint="Quelle nicht erreichbar"
        elif [ "$upd" = 1 ] && { [ "$t" = libretranslate ] || [ "$t" = piper ]; }; then hint="neue Version – kommt mit einem GhostNode-Update (neue Sperrliste nötig)"
        elif [ "$upd" = 1 ] && [ "$t" = ghostsky ]; then hint="neue Version – kommt mit einem GhostNode-Update (neues Abbild)"
        elif [ "$upd" = 1 ]; then
            hint="Update: ghostnode versionen update $t"
            case "$sec" in ja) hint="Sicherheitsupdate · $hint" ;; unbekannt) hint="$hint (Sicherheit: unbekannt)" ;; esac
            [ "$maj" = 1 ] && hint="$hint · Hauptversion – Upgrade-Hinweise lesen"
        else hint="aktuell"; fi
        [ -n "$inst" ] && [ "$inst" != "$pin" ] && hint="$hint · installiert ≠ festgelegt → ghostnode update"
        [ -n "${VER_OVR_NOTE[$t]:-}" ] && hint="$hint · versions.env: ${VER_OVR_NOTE[$t]}"
        printf '  %-22s %-14s %-24s %-16s %s\n' "$(ver_name "$t")" "${inst:-–}" "$pin$([[ " ${VER_OVR_TOOLS[*]} " == *" $t "* ]] && echo ' (versions.env)')" "${new:-?}" "$hint"
    done
}
ver_mstdn_fork_on() {   # läuft Mastodon aus dem eigenen GhostNode-Fork? (Modul 37; ohne Mastodon: nein)
    declare -F mstdn_installed >/dev/null && declare -F mstdn_gn_on >/dev/null || return 1
    mstdn_installed || return 1
    ( mstdn_load >/dev/null 2>&1; mstdn_gn_on )
}
ver_check() {   # aus „ghostnode check“: Hinweis auf neuere stabile Versionen (Zwischenspeicher ≤ 6 h; offline kein Fehler)
    local r t inst pin new upd sec maj n=0
    for t in "${VER_OVR_TOOLS[@]}"; do ok "Eigene Festlegung aktiv: $(ver_name "$t") $(ver_pin "$t") ($VER_FILE)"; done
    VER_ROWS=()
    ver_cache_read || ver_scan >/dev/null 2>&1 || true
    if ! printf '%s\n' "${VER_ROWS[@]}" | awk -F'|' '$4 != "" {f=1} END {exit !f}'; then ok "Versionen: nicht geprüft (Quellen nicht erreichbar)"; return 0; fi
    for r in "${VER_ROWS[@]}"; do
        IFS='|' read -r t inst pin new upd sec maj <<<"$r"
        [ -n "$inst" ] && [ "$upd" = 1 ] || continue
        n=$((n + 1))
        if [ "$t" = ghostsky ]; then warn "Neuere Version: Bluesky-PDS $pin → $new – kommt mit einem GhostNode-Update (neues Abbild)$([ "$sec" = ja ] && echo " · Sicherheitsupdate")"; continue; fi
        if [ "$t" = piper ]; then warn "Neuere Version: Piper $pin → $new – kommt mit einem GhostNode-Update (neue Sperrliste nötig)$([ "$sec" = ja ] && echo " · Sicherheitsupdate")"; continue; fi
        if [ "$t" = libretranslate ]; then warn "Neuere Version: LibreTranslate $pin → $new – kommt mit einem GhostNode-Update (neue Sperrliste nötig)$([ "$sec" = ja ] && echo " · Sicherheitsupdate")"; continue; fi
        if [ "$t" = mastodon ] && ver_mstdn_fork_on; then   # eigener GhostNode-Fork: erst nachziehen (neue Fork-Version + Freigabe), dann „ghostnode update“
            warn "$([ "$sec" = ja ] && echo "Sicherheitsupdate: " || echo "Neuere Version: ")Mastodon $pin → $new – GhostNode-Fork nachziehen (neuer Stand im Fork + signierter Tag, dann ghostnode update)$([ "$sec" = ja ] && echo " · bis dahin sofort sicher: ghostnode mastodon quelle original")"
            continue
        fi
        warn "$([ "$sec" = ja ] && echo "Sicherheitsupdate: " || echo "Neuere Version: ")$(ver_name "$t") $pin → $new$([ "$maj" = 1 ] && echo " (Hauptversion)") – ghostnode versionen update $t"
    done
    [ "$n" = 0 ] && ok "Versionen: eingerichtete Werkzeuge auf der neuesten stabilen Version (ghostnode versionen)"
    return 0
}
ver_events() {   # Sicherheitsupdates einmal je Werkzeug + Version ins Ereignis-Log der Webseite (Stufe warn)
    local r t inst pin new upd sec maj seen=$VER_STATE/versionen-gemeldet
    { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/versionen.php" ]; } || return 0
    for r in "${VER_ROWS[@]}"; do
        IFS='|' read -r t inst pin new upd sec maj <<<"$r"
        [ -n "$inst" ] && [ "$upd" = 1 ] && [ "$sec" = ja ] || continue
        grep -qxF "$t $new" "$seen" 2>/dev/null && continue
        if ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/versionen.php" ereignis "$t" "$new" "$pin" ) >/dev/null 2>&1; then echo "$t $new" >> "$seen"; fi
    done
    return 0
}

# ---- Neue Version + Prüfdaten auflösen (→ VER_NEW[VAR]); jede Quelle wie im Installationsweg des Werkzeugs
ver_gpg() {   # ver_gpg ORDNER SCHLÜSSELDATEI FINGERABDRUCK gpg-Argumente… → 0 nur bei gültiger Signatur genau dieses Schlüssels
    local w=$1 key=$2 fpr=$3 gh st; shift 3
    command -v gpg >/dev/null 2>&1 || return 1
    gh=$(mktemp -d "$w/gnupg.XXXX"); chmod 700 "$gh"
    GNUPGHOME=$gh gpg -q --batch --import "$key" >/dev/null 2>&1 || true
    st=$(GNUPGHOME=$gh gpg --batch --status-fd 1 "$@" 2>/dev/null || true)
    grep -qE '^\[GNUPG:\] (BADSIG|ERRSIG|EXPKEYSIG|REVKEYSIG)' <<<"$st" && return 1
    awk -v fpr="$fpr" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==fpr || $NF==fpr) {f=1} END {exit !f}' <<<"$st"
}
ver_ghcr_digest() {   # REPO TAG ORDNER → Digest des Multi-Arch-Index (Header UND selbst nachgerechnet)
    local tok d
    tok=$(ver_get "https://ghcr.io/token?scope=repository:$1:pull" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["token"])' 2>/dev/null) && [ -n "$tok" ] || return 1
    ( umask 077; printf 'Authorization: Bearer %s\n' "$tok" > "$3/auth.h" )   # Anmeldung nie auf der Befehlszeile
    curl -fsSL --proto '=https' --tlsv1.2 -m 60 -H @"$3/auth.h" -H 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json' \
        -D "$3/h" -o "$3/m" "https://ghcr.io/v2/$1/manifests/$2" || return 1
    d=$(tr -d '\r' < "$3/h" | awk 'tolower($0) ~ /^docker-content-digest:/ {sub(/^[^:]*: */, ""); print}' | tail -n 1)
    [[ "$d" =~ ^sha256:[0-9a-f]{64}$ ]] || return 1
    [ "sha256:$(sha256sum "$3/m" | awk '{print $1}')" = "$d" ] || return 1
    grep -q '"manifests"' "$3/m" || return 1   # Index (amd64 + arm64), kein Einzel-Manifest
    echo "$d"
}
ver_resolve() {   # TOOL VERSION → VER_NEW[…] (bestätigt) oder 1 (nichts übernommen)
    local t=$1 v=$2 w rc=0 s a out c k
    declare -gA VER_NEW=()
    w=$(mktemp -d "$VER_TMP/ghostnode-ver.XXXXXX") || return 1
    VER_NEW[$(ver_vervar "$t")]=$v
    case "$t" in
        mastodon)
            s=$(ver_ghcr_digest mastodon/mastodon "$v" "$w") && VER_NEW[MSTDN_DIGEST]=$s || rc=1
            [ "$rc" = 0 ] && { s=$(ver_ghcr_digest mastodon/mastodon-streaming "$v" "$w") && VER_NEW[MSTDN_STREAMING_DIGEST]=$s || rc=1; } ;;
        mailcow)
            out=$(ver_git ls-remote --tags https://github.com/mailcow/mailcow-dockerized "refs/tags/$v" "refs/tags/$v^{}" 2>/dev/null) || rc=1
            c=$(awk -v p="refs/tags/$v^{}" '$2==p {print $1}' <<<"$out"); [ -n "$c" ] || c=$(awk -v p="refs/tags/$v" '$2==p {print $1}' <<<"$out")
            VER_NEW[MCOW_COMMIT]=$c ;;
        pelican-panel)
            ver_dl "https://github.com/pelican-dev/panel/releases/download/$v/checksum.txt" "$w/sum" 60 && ver_dl "https://github.com/pelican-dev/panel/releases/download/$v/panel.tar.gz" "$w/p" || rc=1
            if [ "$rc" = 0 ]; then s=$(sha256sum "$w/p" | awk '{print $1}'); grep -q "^$s " "$w/sum" && VER_NEW[PEL_PANEL_SHA256]=$s || rc=1; fi ;;
        pelican-wings)
            ver_dl "https://github.com/pelican-dev/wings/releases/download/$v/checksums.txt" "$w/sum" 60 || rc=1
            for a in AMD64 ARM64; do
                s=$(awk -v n="wings_linux_${a,,}" '$2==n {print $1}' "$w/sum" 2>/dev/null | head -n 1)
                VER_NEW[PEL_WINGS_SHA256_$a]=$s
            done ;;
        composer)
            ver_dl "https://getcomposer.org/download/$v/composer.phar.sha256sum" "$w/sum" 60 && ver_dl "https://getcomposer.org/download/$v/composer.phar" "$w/c" || rc=1
            if [ "$rc" = 0 ]; then s=$(sha256sum "$w/c" | awk '{print $1}'); [ "$(awk '{print $1; exit}' "$w/sum")" = "$s" ] && VER_NEW[PEL_COMPOSER_SHA256]=$s || rc=1; fi ;;
        phpmyadmin)
            a="phpMyAdmin-$v-all-languages.tar.gz"
            ver_dl "$PMA_URL/$v/$a" "$w/$a" && ver_dl "$PMA_URL/$v/$a.sha256" "$w/$a.sha256" 60 && ver_dl "$PMA_URL/$v/$a.asc" "$w/$a.asc" 60 && ver_dl "$PMA_KEYRING_URL" "$w/k" 60 || rc=1
            if [ "$rc" = 0 ]; then
                s=$(sha256sum "$w/$a" | awk '{print $1}')
                if [ "$(awk '{print $1; exit}' "$w/$a.sha256")" = "$s" ] && ver_gpg "$w" "$w/k" "$PMA_GPG_FPR" --verify "$w/$a.asc" "$w/$a"; then VER_NEW[PMA_SHA256]=$s; else rc=1; fi
            fi ;;
        roundcube)
            a="roundcubemail-$v-complete.tar.gz"
            ver_dl "$RC_URL/$v/$a" "$w/$a" && ver_dl "$RC_URL/$v/$a.asc" "$w/$a.asc" 60 || rc=1
            if [ "$rc" = 0 ]; then { ver_dl "$RC_KEY_URL" "$w/k" 60 || ver_dl "$RC_KEY_URL2" "$w/k" 60; } || rc=1; fi
            if [ "$rc" = 0 ]; then
                if ver_gpg "$w" "$w/k" "$RC_GPG_FPR" --verify "$w/$a.asc" "$w/$a"; then VER_NEW[RC_SHA256]=$(sha256sum "$w/$a" | awk '{print $1}'); else rc=1; fi
            fi ;;
        rclone)
            ver_dl "https://github.com/rclone/rclone/releases/download/$v/SHA256SUMS" "$w/sums" 60 && ver_dl "$RCLONE_KEY_URL" "$w/k" 60 || rc=1
            if [ "$rc" = 0 ] && ver_gpg "$w" "$w/k" "$RCLONE_GPG_FPR" --output "$w/plain" --decrypt "$w/sums"; then   # nur der signierte Text zählt
                for a in AMD64 ARM64; do VER_NEW[RCLONE_SHA256_$a]=$(awk -v n="rclone-$v-linux-${a,,}.zip" '$2==n {print $1}' "$w/plain" | head -n 1); done
            else rc=1; fi ;;
        ntfy)   # checksums.txt der Veröffentlichung UND das Archiv dieser Bauart selbst nachgerechnet
            a=$(push_arch 2>/dev/null) || a=amd64
            ver_dl "https://github.com/binwiederhier/ntfy/releases/download/v$v/checksums.txt" "$w/sum" 60 && ver_dl "https://github.com/binwiederhier/ntfy/releases/download/v$v/ntfy_${v}_linux_$a.tar.gz" "$w/n" || rc=1
            for k in AMD64 ARM64; do VER_NEW[PUSH_SHA256_$k]=$(awk -v n="ntfy_${v}_linux_${k,,}.tar.gz" '$2==n {print $1}' "$w/sum" 2>/dev/null | head -n 1); done
            [ "$rc" = 0 ] && [ "$(sha256sum "$w/n" | awk '{print $1}')" = "${VER_NEW[PUSH_SHA256_${a^^}]}" ] || rc=1 ;;
        forgejo)   # beide Dateien selbst geladen, Signatur mit festem Fingerabdruck, SHA-256 selbst gerechnet
            ver_dl "$GHC_KEY_URL" "$w/k" 60 || ver_dl "$GHC_KEY_URL2" "$w/k" 60 || rc=1
            for a in amd64 arm64; do
                s="forgejo-$v-linux-$a"
                [ "$rc" = 0 ] && ver_dl "$GHC_BASE_URL/v$v/$s" "$w/$s" 900 && ver_dl "$GHC_BASE_URL/v$v/$s.asc" "$w/$s.asc" 60 \
                    && ver_gpg "$w" "$w/k" "$GHC_GPG_FPR" --verify "$w/$s.asc" "$w/$s" || { rc=1; break; }
                VER_NEW[GHC_SHA256_${a^^}]=$(sha256sum "$w/$s" | awk '{print $1}')
                rm -f "$w/$s"
            done ;;
        owncast)   # keine Signatur/Prüfsummendatei: beide Archive selbst rechnen UND mit der Angabe der GitHub-API (zweiter Weg) vergleichen
            ver_dl "https://api.github.com/repos/owncast/owncast/releases/tags/v$v" "$w/rel" 60 || rc=1
            for a in AMD64 ARM64; do
                s="owncast-$v-linux-64bit.zip"; [ "$a" = ARM64 ] && s="owncast-$v-linux-arm64.zip"
                [ "$rc" = 0 ] && ver_dl "$GLIVE_BASE_URL/v$v/$s" "$w/$s" 900 || { rc=1; break; }
                c=$(sha256sum "$w/$s" | awk '{print $1}')
                [ "$(python3 -I -c 'import json, sys
print(next((x.get("digest") or "" for x in json.load(open(sys.argv[1]))["assets"] if x.get("name") == sys.argv[2]), ""))' "$w/rel" "$s" 2>/dev/null)" = "sha256:$c" ] || { rc=1; break; }
                VER_NEW[GLIVE_SHA256_$a]=$c
                rm -f "$w/${s:?}"
            done ;;
        *) rc=1 ;;
    esac
    rm -rf "$w"
    [ "$rc" = 0 ] || return 1
    for k in $(ver_vars "$t"); do ver_var_ok "$k" "${VER_NEW[$k]:-}" || return 1; done   # dieselben Formen wie beim Laden
    return 0
}

# ---- Update-Weg je Werkzeug (die vorhandenen Installationswege prüfen den Download noch einmal gegen die neue Festlegung)
ver_sub() { bash "$VER_SELF" "$@"; }   # eigener Lauf: liest die eben geschriebene $VER_FILE beim Start (geprüft), „set -e“ wirkt dort voll
ver_tool_update() {   # → 0 ok, sonst Fehler; VER_PINS_ONLY=1, wenn das Werkzeug hier nicht eingerichtet ist
    VER_PINS_ONLY=0
    if [ -z "$(ver_installed "$1")" ]; then VER_PINS_ONLY=1; return 0; fi
    case "$1" in
        mastodon) ver_sub mastodon update ;;
        mailcow) ver_sub mailcow update ;;
        pelican-panel|pelican-wings|composer) ver_sub pelican update ;;
        phpmyadmin) ver_sub pma update ;;
        roundcube) ver_sub mail webmail update ;;
        ntfy) ver_sub push update ;;
        forgejo) ver_sub code update ;;
        owncast) ver_sub ghostlive update ;;
        rclone) cloud_rclone_install ;;   # liefert Rückgabewerte statt „die“
        *) return 1 ;;
    esac
}
ver_tty() { [ -t 0 ]; }
ver_ask() { local a=""; read -r -p "  $1 " a || return 1; [ "$a" = "$2" ]; }
ver_update_one() {   # TOOL JA(0/1) ALLE(0/1) → 0 ok/aktuell/abgebrochen, 1 Fehler (alte Festlegung gilt)
    local t=$1 jaok=$2 multi=$3 pin new cands sec maj=0 k urc=0 had=0
    local -A oldv=() oldo=()
    pin=$(ver_pin "$t")
    step "$(ver_name "$t") – festgelegt: $pin"
    if ! cands=$(ver_candidates "$t") || ! new=$(ver_pick "$t" "$pin" <<<"$cands"); then warn "$(ver_name "$t"): offizielle Quelle nicht erreichbar – nichts geändert."; return 1; fi
    if ! ver_gt "$new" "$pin"; then ok "aktuell ($pin ist die neueste $(ver_pre "$pin" && echo Version || echo "stabile Version"))"; return 0; fi
    if [ "$t" = ghostsky ]; then warn "Bluesky-PDS $new: braucht einen neuen Abbild-Digest – kommt mit einem GhostNode-Update, hier wird nichts geändert."; return 0; fi
    if [ "$t" = piper ]; then warn "Piper $new: braucht eine neue Sperrliste mit Prüfsummen – kommt mit einem GhostNode-Update, hier wird nichts geändert."; return 0; fi
    if [ "$t" = libretranslate ]; then warn "LibreTranslate $new: braucht neue Sperrlisten mit Prüfsummen – kommt mit einem GhostNode-Update, hier wird nichts geändert."; return 0; fi
    ver_is_major "$t" "$pin" "$new" && maj=1
    if [ "$maj" = 1 ] && [ "$multi" = 1 ]; then warn "$(ver_name "$t") $new ist eine neue Hauptversion – nie mit „alle“: einzeln mit ghostnode versionen update $t (vorher die Upgrade-Hinweise lesen: $(ver_notes "$t" "$new"))"; return 0; fi
    if ! ver_resolve "$t" "$new"; then fail "$(ver_name "$t") $new: Prüfdaten aus der offiziellen Quelle nicht bestätigt (Digest/Commit/Prüfsumme/Signatur) – nichts geändert."; return 1; fi
    sec=$(ver_security "$t" "$pin" "$new" "$cands")
    echo "  Neu: $new$([ "$sec" = ja ] && echo "  ${c_warn:-}⚠ Sicherheitsupdate laut Release-Hinweisen${c_0:-}")"
    for k in $(ver_vars "$t"); do echo "    $k: $(ver_cur "$k") → ${VER_NEW[$k]}"; done
    echo "  Release-Hinweise: $(ver_notes "$t" "$new")"
    if [ "$maj" = 1 ]; then
        echo "  ${c_warn:-}⚠ Hauptversion $pin → $new: vorher die Upgrade-Hinweise lesen (Migrationen, Mindestversionen, geänderte Einstellungen).${c_0:-}"
        ver_ask "Zum Bestätigen der Hauptversion „hauptversion“ eintippen:" hauptversion || { ok "abgebrochen – nichts geändert."; return 0; }
    fi
    if [ "$jaok" != 1 ] || [ "$maj" = 1 ]; then ver_ask "Übernehmen? „ja“ eintippen:" ja || { ok "abgebrochen – nichts geändert."; return 0; }; fi
    if [ "${VER_BACKUP_DONE:-0}" != 1 ]; then
        [ -x "$VER_BACKUP_BIN" ] || { fail "Backup nicht eingerichtet ($VER_BACKUP_BIN) – ohne Backup kein Update, nichts geändert."; return 1; }
        local brc=0; run_backup "$VER_BACKUP_BIN" || brc=$?
        case $brc in
            0) ok "Backup vor dem Update" ;;
            3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt. Update läuft weiter." ;;
            *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; fail "Backup fehlgeschlagen (Code $brc) – Update abgebrochen, nichts geändert."; return 1 ;;
        esac
        VER_BACKUP_DONE=1
    fi
    # neue Festlegung schreiben (alte Datei bleibt als .vorher, bis das Update durch ist)
    [ -f "$VER_FILE" ] && { cp -p "$VER_FILE" "$VER_FILE.vorher" && had=1 || { fail "$VER_FILE nicht sicherbar – nichts geändert."; return 1; }; }
    for k in $(ver_vars "$t"); do oldv[$k]=$(ver_cur "$k"); [ -n "${VER_OVR[$k]+x}" ] && oldo[$k]=${VER_OVR[$k]}; done
    for k in $(ver_vars "$t"); do ver_set "$k" "${VER_NEW[$k]}"; VER_OVR[$k]=${VER_NEW[$k]}; done
    [[ " ${VER_OVR_TOOLS[*]} " == *" $t "* ]] || VER_OVR_TOOLS+=("$t")
    if ver_overrides_write; then ok "Neue Festlegung gespeichert: $VER_FILE"
    else urc=1; fi
    [ "$urc" = 0 ] && { ver_tool_update "$t" || urc=$?; }
    if [ "$urc" = 0 ] && [ "$VER_PINS_ONLY" = 0 ] && [ "$(ver_installed "$t")" != "$new" ]; then urc=1; fi
    if [ "$urc" != 0 ]; then   # zurück: alte Datei + alte Werte in diesem Lauf
        if [ "$had" = 1 ]; then mv -f "$VER_FILE.vorher" "$VER_FILE"; else rm -f "$VER_FILE"; fi
        for k in $(ver_vars "$t"); do ver_set "$k" "${oldv[$k]}"; if [ -n "${oldo[$k]+x}" ]; then VER_OVR[$k]=${oldo[$k]}; else unset "VER_OVR[$k]"; fi; done
        [ -n "${oldo[$(ver_vervar "$t")]+x}" ] || { local keep=() x; for x in "${VER_OVR_TOOLS[@]}"; do [ "$x" = "$t" ] || keep+=("$x"); done; VER_OVR_TOOLS=("${keep[@]}"); }
        fail "$(ver_name "$t"): Update auf $new fehlgeschlagen – die alte Festlegung ($pin) gilt wieder. Was der Update-Weg schon getan hat, steht oben; das Backup von eben ist in /var/backups/ghostnode."
        return 1
    fi
    rm -f "$VER_FILE.vorher"
    if [ "$VER_PINS_ONLY" = 1 ]; then ok "$(ver_name "$t"): festgelegt auf $new – hier nicht eingerichtet, gilt bei der Einrichtung."
    else ok "$(ver_name "$t") ist jetzt auf $new"; fi
    return 0
}
ver_update_cmd() {   # ghostnode versionen update WERKZEUG|alle [--ja]
    local target=${1:-} jaok=${2:-0} t rc=0 tools=()
    ver_tty || die "„ghostnode versionen update“ nur im Terminal (von Hand) – nie aus dem Admin-Bereich, per Cron oder mit umgeleiteter Eingabe."
    case "$target" in
        alle|all) for t in "${VER_TOOLS[@]}"; do if [ -n "$(ver_installed "$t")" ]; then tools+=("$t"); fi; done
                  [ ${#tools[@]} -gt 0 ] || { ok "Keins der Werkzeuge ist hier eingerichtet – einzeln festlegen: ghostnode versionen update WERKZEUG"; return 0; } ;;
        '') die "Aufruf: ghostnode versionen update ${VER_TOOLS[*]// /|}|alle [--ja]" ;;
        *) ver_name "$target" >/dev/null 2>&1 || die "Unbekanntes Werkzeug: $target (möglich: ${VER_TOOLS[*]}, alle)"; tools=("$target") ;;
    esac
    VER_BACKUP_DONE=0
    for t in "${tools[@]}"; do ver_update_one "$t" "$jaok" "$([ "$target" = alle ] || [ "$target" = all ] && echo 1 || echo 0)" || rc=1; done
    ver_scan >/dev/null 2>&1 || true   # Zwischenspeicher (Admin → Server) auf den neuen Stand
    return $rc
}
cmd_versionen() {   # ghostnode versionen [liste|pruefen [--leise]|update WERKZEUG|alle [--ja]]
    local pos=() a jaok=0 leise=0
    for a in "${ARGS[@]}"; do case "$a" in --ja) jaok=1 ;; --leise) leise=1 ;; -*) die "Unbekannte Option: $a" ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-liste}" in
        liste|status|list) echo "Versionen der fest eingetragenen Werkzeuge (Quellen: offizielle Veröffentlichungen)"; ver_scan || true; ver_table
            echo "  Aktualisieren: ghostnode versionen update WERKZEUG|alle  (fragt nach „ja“, Backup vorher; eigene Festlegungen: $VER_FILE)" ;;
        pruefen|check)   # vom Agent (täglich): nur prüfen, nie installieren
            ver_scan || true; ver_events
            [ "$leise" = 1 ] || ver_table ;;
        update|aktualisieren) [ "$leise" = 0 ] || die "--leise gibt es nur bei „pruefen“."; ver_update_cmd "${pos[1]:-}" "$jaok" || exit 1 ;;
        *) die "Aufruf: ghostnode versionen [liste|pruefen|update WERKZEUG|alle [--ja]]  (Werkzeuge: ${VER_TOOLS[*]})" ;;
    esac
}
# <<< gn-versionen
