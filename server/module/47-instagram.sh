# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-instagram: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-instagram (9.6: optionale Instagram-Brücke aus dem privaten Repo – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/instagram_root_test.sh)
# Zugriff nur über einen Deploy-Key (nur Lesen) für dieses eine Repo; GitHubs Host-Schlüssel sind fest eingetragen (kein „trust on first use“).
# Updates nach derselben Regel wie die Webseite (gn_git_update: nur Fast-Forward, mit Schlüsseln in update-signers nur signierte Versionen).
# Installiert wird nach $WEB_DIR/ext/instagram (root-eigen, für den Web-Benutzer nur lesbar); „aus“ entfernt nur diesen Ordner –
# Daten (Tabellen ig_*), Zugang (instagram.env) und Deploy-Key bleiben.
IG_REPO=${IG_REPO:-git@github.com:ghostnode-labs/instagramm-bridge.git}
IG_DEPLOY_DIR=${IG_DEPLOY_DIR:-$CONF_DIR/deploy}
IG_DEPLOY_KEY=${IG_DEPLOY_KEY:-$IG_DEPLOY_DIR/instagramm-bridge}
IG_KNOWN_HOSTS=${IG_KNOWN_HOSTS:-$IG_DEPLOY_DIR/github_known_hosts}
IG_SRC=${IG_SRC:-/opt/ghostnode/src/instagramm-bridge}
IG_ENV_FILE=${IG_ENV_FILE:-$CONF_DIR/instagram.env}
IG_CRON_FILE=${IG_CRON_FILE:-/etc/cron.d/ghostnode-instagram}
IG_ENV_VARS=(IG_API_HOST IG_USER_ID IG_TOKEN IG_TOKEN_KIND IG_TOKEN_EXPIRES IG_TOKEN_UPDATED IG_APP_ID IG_APP_SECRET MASTODON_BOT_TOKEN TELEGRAM_BOT_TOKEN TELEGRAM_CHAT_ID PIXELFED_BOT_TOKEN BLUESKY_HANDLE BLUESKY_APP_PASSWORD BLUESKY_PDS)
# (Modul 1.1: der Social-Bot postet auch auf Mastodon und Telegram – deren Zugänge stehen in derselben Datei, nie in Datenbank/Git/Protokoll)
# GitHubs veröffentlichte SSH-Host-Schlüssel (docs.github.com → „GitHub's SSH key fingerprints“, Stand 2026-11-30), Fingerabdrücke:
#   Ed25519 SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU · ECDSA SHA256:p2QAMXNIC1TJYWeIOttrVc98/R1BUFWu3/LiyKgUfQM · RSA SHA256:uNiVztksCsDhcc0u9e8BujQXVUpKZIDTMczCvj3tD2s
# Wechselt GitHub die Schlüssel, hier nach der Doku neu eintragen – bis dahin lehnt ssh ab (StrictHostKeyChecking=yes), nichts wird blind übernommen.
IG_GITHUB_HOSTKEYS=(
    "github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl"
    "github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/++Tpockg="
    "github.com ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQCj7ndNxQowgcQnjshcLrqPEiiphnt+VTTvDP6mHBL9j1aNUkY4Ue1gvwnGLVlOhGeYrnZaMgRK6+PKCUXaDbC7qtbW8gIkhL7aGCsOr/C56SJMy/BCZfxd1nWzAOxSDPgVsmerOBYfNqltV9/hWCqBywINIR+5dIg6JTJ72pcEpEjcYgXkE2YEFXV1JHnsKgbLWNlhScqb2UmyRkQyytRLtL+38TGxkxCflmO+5Z8CSSNY7GidjMIZ7Q4zMjA2n1nGrlTDkzwDCsw+wqFPGQA179cnfGWOWRVruj16z6XyvxvjJwbz0wQZ75XK5tKSb7FNyeIEs4TT4jk+S4dhPeAUC5y+bDYirYgM4GC7uEnztnZyaVWQ7B381AK4Qdrwt51ZqExKbQpTUNn+EjqoTwvqNj4kqx5QUCI0ThS/YkOxJCXmPUWZbhjpCg56i+2aB6CmK2JGhn57K5mj0MNdBXA4/WnwH6XoPWJzK5Nyu2zB3nAZp+S5hpQs+p1vN1/wsjk="
)
ig_web_dir() { echo "$WEB_DIR/ext/instagram"; }
ig_known_hosts_write() {   # feste known_hosts-Datei nur mit GitHubs Schlüsseln (ohne Platzhalter → sonst verweigern)
    local k
    for k in "${IG_GITHUB_HOSTKEYS[@]}"; do [[ "$k" =~ ^github\.com\ (ssh-ed25519|ecdsa-sha2-nistp256|ssh-rsa)\ AAAA[A-Za-z0-9+/=]{40,}$ ]] || { warn "GitHub-Host-Schlüssel fehlen/ungültig – Abruf verweigert."; return 1; }; done
    install -d -m 0700 "$IG_DEPLOY_DIR"
    printf '%s\n' "${IG_GITHUB_HOSTKEYS[@]}" > "$IG_KNOWN_HOSTS.tmp" && chmod 644 "$IG_KNOWN_HOSTS.tmp" && mv -f "$IG_KNOWN_HOSTS.tmp" "$IG_KNOWN_HOSTS"
}
ig_ssh_cmd() {   # Befehl für GIT_SSH_COMMAND: nur dieser Schlüssel, nur die festen Host-Schlüssel, nie nachfragen
    printf 'ssh -i %q -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=%q -o GlobalKnownHostsFile=/dev/null -o BatchMode=yes' "$IG_DEPLOY_KEY" "$IG_KNOWN_HOSTS"
}
ig_key() {   # „schluessel“: Deploy-Key anlegen (falls fehlend), nur den ÖFFENTLICHEN Schlüssel zeigen
    install -d -m 0700 "$IG_DEPLOY_DIR"; chown root:root "$IG_DEPLOY_DIR" 2>/dev/null || true
    if [ ! -s "$IG_DEPLOY_KEY" ]; then
        command -v ssh-keygen >/dev/null || install_quiet openssh-client || die "ssh-keygen fehlt (Paket openssh-client)."
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-deploy-instagramm-bridge@$(hostname -s 2>/dev/null || echo server)" -f "$IG_DEPLOY_KEY" </dev/null >/dev/null 2>&1 ) || die "Deploy-Key ließ sich nicht anlegen."
        ok "Deploy-Key angelegt: $IG_DEPLOY_KEY (nur root)"
    fi
    chown root:root "$IG_DEPLOY_KEY" "$IG_DEPLOY_KEY.pub" 2>/dev/null || true
    chmod 600 "$IG_DEPLOY_KEY"; chmod 644 "$IG_DEPLOY_KEY.pub"
    ig_known_hosts_write || return 1
    echo
    echo "  Öffentlicher Schlüssel (nur diesen bei GitHub eintragen):"
    echo
    echo "  $(cat "$IG_DEPLOY_KEY.pub")"
    echo
    echo "  GitHub → Repo ghostnode-labs/instagramm-bridge → Settings → Deploy keys → Add deploy key"
    echo "  Titel z. B. „GhostNode-Server“, „Allow write access“ NICHT ankreuzen (nur Lesen). Danach: ghostnode instagram update"
}
ig_configured() { [ -s "$IG_DEPLOY_KEY" ] && [ -d "$IG_SRC/.git" ]; }
ig_fetch() {   # Quelle holen/aktualisieren → 0 ok, 1 Fehler, 2 keine freigegebene (signierte) Version; Text in GN_GIT_INFO
    local mode='' rc=0
    [ -s "$IG_DEPLOY_KEY" ] || { GN_GIT_INFO="kein Deploy-Key – zuerst: ghostnode instagram schluessel"; return 1; }
    ig_known_hosts_write || { GN_GIT_INFO="GitHub-Host-Schlüssel fehlen"; return 1; }
    if [ ! -d "$IG_SRC/.git" ]; then   # erste Installation: leeres Repo + origin, dann dieselbe Prüfung wie bei jedem Update
        install -d -m 0755 "$IG_SRC"
        git -c init.defaultBranch=main init -q "$IG_SRC" && git_v "$IG_SRC" remote add origin "$IG_REPO" || { GN_GIT_INFO="git init fehlgeschlagen"; return 1; }
        mode=--hard
    fi
    GIT_SSH_COMMAND="$(ig_ssh_cmd)" gn_git_update "$IG_SRC" $mode || rc=$?
    return $rc
}
ig_install_web() {   # Stand aus der Quelle (nur eingecheckte Dateien, ohne Tests) nach $WEB_DIR/ext/instagram – root-eigen, nur lesbar
    local dst new
    dst=$(ig_web_dir); new="$WEB_DIR/ext/.instagram.new"
    [ -n "$WEB_DIR" ] && [ -d "$WEB_DIR" ] || { warn "Webseiten-Ordner fehlt."; return 1; }
    git_v "$IG_SRC" cat-file -e HEAD:module.php 2>/dev/null || { warn "Instagram-Modul: module.php fehlt im Repo."; return 1; }
    install -d -m 0755 "$WEB_DIR/ext"; chown root:root "$WEB_DIR/ext" 2>/dev/null || true
    printf 'Require all denied\n' > "$WEB_DIR/ext/.htaccess"; chmod 644 "$WEB_DIR/ext/.htaccess"
    rm -rf "$new"; install -d -m 0755 "$new"
    git_v "$IG_SRC" archive --format=tar HEAD | tar -x -C "$new" || { rm -rf "$new"; warn "Instagram-Modul: Entpacken fehlgeschlagen."; return 1; }
    rm -rf "${new:?}/tests" "$new/.gitignore" "$new/CLAUDE.md"
    chown -R root:root "$new" 2>/dev/null || true
    find "$new" -type d -exec chmod 755 {} +; find "$new" -type f -exec chmod 644 {} +
    rm -rf "$dst.old"; [ -d "$dst" ] && mv "$dst" "$dst.old"
    mv "$new" "$dst" && rm -rf "$dst.old"
}
ig_cron_write() {   # Token täglich erneuern (als root; liest/schreibt nur $IG_ENV_FILE; Ausgabe ohne Token, über ghostnode-run protokolliert)
    local dst; dst=$(ig_web_dir)
    cat > "$IG_CRON_FILE.tmp" <<EOF
# GhostNode – Instagram-Brücke: langlebiges Token erneuern (erzeugt von ghostnode-root.sh, „ghostnode instagram aus“ entfernt es)
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
23 5 * * * root [ -f $dst/bin/refresh-token.php ] && [ -f $IG_ENV_FILE ] && ghostnode-run instagram-token php $dst/bin/refresh-token.php --env=$IG_ENV_FILE
EOF
    chmod 644 "$IG_CRON_FILE.tmp"; mv -f "$IG_CRON_FILE.tmp" "$IG_CRON_FILE"
}
ig_update() {   # „update“ (auch aus „ghostnode update“): holen, prüfen, einspielen, Cron
    local rc=0
    step "Instagram-Modul"
    ig_fetch || rc=$?
    case $rc in
        0) ok "Quelle: $GN_GIT_INFO" ;;
        2) warn "Instagram-Modul bleibt: $GN_GIT_INFO"; [ -f "$(ig_web_dir)/module.php" ] || return 2 ;;
        *) warn "Instagram-Modul: $GN_GIT_INFO"; return 1 ;;
    esac
    git_v "$IG_SRC" rev-parse -q --verify HEAD >/dev/null 2>&1 || { warn "Instagram-Modul: noch kein freigegebener Stand."; return 2; }
    ig_install_web || return 1
    ig_cron_write
    ok "Instagram-Modul eingespielt: $(ig_web_dir) ($(git_v "$IG_SRC" log -1 --format='%h %cs' 2>/dev/null))"
    [ -f "$IG_ENV_FILE" ] || echo "  Zugang fehlt noch: ghostnode instagram zugang"
    return 0
}
ig_zugang() {   # Zugang eintragen (Eingaben unsichtbar, nie auf dem Bildschirm oder in der Prozessliste) → $IG_ENV_FILE 0640 root:$APP_USER
    local v nv lbl st days
    [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
    for v in "${IG_ENV_VARS[@]}"; do printf -v "$v" '%s' ""; done
    if [ -f "$IG_ENV_FILE" ] && conf_source_ok "$IG_ENV_FILE"; then . "$IG_ENV_FILE"; fi
    echo "Instagram Graph API (Meta-App, Business-/Creator-Konto) – Enter = Wert behalten. Anleitung: docs/plan-9.6.md"
    echo "Danach: Mastodon = GhostSocials und Pixelfed = GhostPictures (eigene Instanzen, Bot-Konten) und Telegram (Bot + Kanal) – Enter = Wert behalten, leer lassen = Ziel nicht genutzt."
    for v in IG_API_HOST IG_USER_ID IG_TOKEN_KIND IG_APP_ID IG_APP_SECRET IG_TOKEN MASTODON_BOT_TOKEN PIXELFED_BOT_TOKEN TELEGRAM_BOT_TOKEN TELEGRAM_CHAT_ID; do
        case $v in
            IG_API_HOST) lbl="Anmeldung: graph.facebook.com (Facebook Login, Seite) oder graph.instagram.com (Instagram Login)";;
            IG_USER_ID) lbl="Instagram-Konto-ID (Zahl, z. B. 1784…)";;
            IG_TOKEN_KIND) lbl="Art des Tokens: page (Seiten-Token), user oder instagram";;
            IG_APP_ID) lbl="Meta-App-ID";;
            IG_APP_SECRET) lbl="Meta-App-Geheimnis";;
            IG_TOKEN) lbl="langlebiges Token";;
            MASTODON_BOT_TOKEN) lbl="Mastodon: Zugriffstoken des Bot-Kontos (Einstellungen → Entwicklung → Neue Anwendung; write:statuses write:media read:accounts)";;
            PIXELFED_BOT_TOKEN) lbl="GhostPictures (eigenes Pixelfed, jugendfrei): Zugriffstoken des Bot-Kontos (Einstellungen → Entwicklung → Neue Anwendung; Rechte read und write)";;
            TELEGRAM_BOT_TOKEN) lbl="Telegram: Bot-Token von @BotFather";;
            TELEGRAM_CHAT_ID) lbl="Telegram: Kanal/Gruppe (@name oder -100…)";;
        esac
        [ -n "${!v:-}" ] && st="gesetzt" || st="leer"
        if [ "$v" = IG_APP_SECRET ] || [ "$v" = IG_TOKEN ] || [ "$v" = MASTODON_BOT_TOKEN ] || [ "$v" = PIXELFED_BOT_TOKEN ] || [ "$v" = TELEGRAM_BOT_TOKEN ]; then read -r -s -p "  $lbl ($st, unsichtbar): " nv; echo; else read -r -p "  $lbl ($st${!v:+: ${!v}}): " nv; fi
        nv=$(printf '%s' "$nv" | tr -d '[:space:]')
        [ -n "$nv" ] || continue
        case $v in   # Mastodon/Telegram (Modul 1.1): Form prüfen, Ungültiges verwerfen – der alte Wert bleibt
            MASTODON_BOT_TOKEN) [[ "$nv" =~ ^[A-Za-z0-9._~+/=-]{20,}$ ]] || { warn "Mastodon-Token sieht ungültig aus – alter Wert bleibt."; continue; } ;;
            PIXELFED_BOT_TOKEN) [[ "$nv" =~ ^[A-Za-z0-9._~+/=-]{20,}$ ]] || { warn "Pixelfed-Token sieht ungültig aus – alter Wert bleibt."; continue; } ;;
            TELEGRAM_BOT_TOKEN) [[ "$nv" =~ ^[0-9]{5,15}:[A-Za-z0-9_-]{30,64}$ ]] || { warn "Telegram-Token sieht ungültig aus – alter Wert bleibt."; continue; } ;;
            TELEGRAM_CHAT_ID) [[ "$nv" =~ ^(-?[0-9]{5,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$ ]] || { warn "Telegram-Ziel: @kanalname oder -100… – alter Wert bleibt."; continue; } ;;
        esac
        [ "$v" = IG_TOKEN ] && { IG_TOKEN_UPDATED=$(date +%s); read -r -p "  Token gültig für wie viele Tage? (0 = läuft nicht ab, Seiten-Token) [60]: " days; days=${days:-60}; [[ "$days" =~ ^[0-9]{1,4}$ ]] || days=60
            if [ "$days" = 0 ]; then IG_TOKEN_EXPIRES=0; else IG_TOKEN_EXPIRES=$(( $(date +%s) + days * 86400 )); fi; }
        printf -v "$v" '%s' "$nv"
    done
    case "${IG_API_HOST:-}" in graph.instagram.com) IG_TOKEN_KIND=${IG_TOKEN_KIND:-instagram} ;; *) IG_API_HOST=graph.facebook.com; IG_TOKEN_KIND=${IG_TOKEN_KIND:-page} ;; esac
    [[ "${IG_USER_ID:-}" =~ ^[0-9]{5,30}$ ]] || warn "Die Konto-ID ist eine lange Zahl – bitte prüfen."
    [ "${#IG_TOKEN}" -ge 20 ] || warn "Kein (gültiges) Token eingetragen."
    install -d -m 0750 "$CONF_DIR"
    save_kv "$IG_ENV_FILE" "${IG_ENV_VARS[@]}"; chown root:"$APP_USER" "$IG_ENV_FILE" 2>/dev/null || true; chmod 640 "$IG_ENV_FILE"
    ok "Gespeichert: $IG_ENV_FILE (0640, root:$APP_USER) – im Admin steht nur „Token gültig bis …“."
}
# Bluesky: eigener Befehl („ghostnode instagram bluesky“). Nur ein APP-PASSWORT – nie das Kontopasswort; Eingabe unsichtbar, nie als Argument.
ig_bs_handle_ok() { [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$ || "$1" =~ ^did:(plc:[a-z2-7]{24}|web:[a-z0-9.-]{4,190})$ ]]; }   # wie bs_handle_ok/bs_did_ok im Modul
ig_bs_password_ok() { [[ "$1" =~ ^[a-z0-9]{4}(-[a-z0-9]{4}){3}$ ]]; }
ig_bs_pds_ok() {   # nur https://rechnername (Port 443), keine IP, kein interner Name, nie eine 18+-Instanz
    local h
    [[ "$1" =~ ^https://([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}(:443)?/?$ ]] || return 1
    h=${1#https://}; h=${h%/}; h=${h%:443}
    [[ "$h" =~ (^|\.)(localhost|local|internal|lan|home|arpa|invalid|onion)$ ]] && return 1
    [[ "$h" =~ (^|[.-])(darkroom|ghoststrip|strip|nsfw|adult|porn|18plus)([.-]|$) ]] && return 1
    return 0
}
ig_bs_load() {   # vorhandene Werte aller Ziele laden (save_kv schreibt immer alle zurück)
    local v
    for v in "${IG_ENV_VARS[@]}"; do printf -v "$v" '%s' ""; done
    if [ -f "$IG_ENV_FILE" ] && conf_source_ok "$IG_ENV_FILE"; then . "$IG_ENV_FILE"; fi
}
ig_bs_save() {
    install -d -m 0750 "$CONF_DIR"
    save_kv "$IG_ENV_FILE" "${IG_ENV_VARS[@]}"; chown root:"$APP_USER" "$IG_ENV_FILE" 2>/dev/null || true; chmod 640 "$IG_ENV_FILE"
}
ig_bs_modul_ok() { grep -q BLUESKY_APP_PASSWORD "$(ig_web_dir)/src/config.php" 2>/dev/null; }   # ein älteres Modul würde die Zeilen beim Token-Erneuern verlieren
ig_bs_reset() {   # Sitzung, Sperrzeit und gemerktes Ratenlimit im Modul vergessen
    local dst out; dst=$(ig_web_dir)
    [ -f "$dst/bin/bluesky-check.php" ] || return 0
    out=$(runuser -u "$APP_USER" -- php "$dst/bin/bluesky-check.php" --web="$WEB_DIR" --reset 2>&1) || warn "Bluesky-Sitzung nicht zurückgesetzt: $out"
}
ig_bs_einrichten() {
    local nv st
    [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
    ig_bs_modul_ok || die "Das eingespielte Social-Bot-Modul kennt Bluesky noch nicht – zuerst: ghostnode instagram update"
    ig_bs_load
    echo "Bluesky (US-Anbieter, CLOUD Act): Bot-Konto mit APP-PASSWORT – in Bluesky unter Einstellungen → Datenschutz und Sicherheit → App-Passwörter anlegen."
    echo "Im Profil des Bot-Kontos die Kennzeichnung als automatisiert setzen. Enter = Wert behalten."
    read -r -p "  Handle (z. B. name.bsky.social) (${BLUESKY_HANDLE:-leer}): " nv
    nv=$(printf '%s' "$nv" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]'); nv=${nv#@}
    if [ -n "$nv" ]; then if ig_bs_handle_ok "$nv"; then BLUESKY_HANDLE=$nv; else warn "Das ist kein Handle – alter Wert bleibt."; fi; fi
    [ -n "${BLUESKY_APP_PASSWORD:-}" ] && st="gesetzt" || st="leer"
    read -r -s -p "  App-Passwort xxxx-xxxx-xxxx-xxxx ($st, unsichtbar): " nv; echo
    nv=$(printf '%s' "$nv" | tr -d '[:space:]')
    if [ -n "$nv" ]; then
        if ig_bs_password_ok "$nv"; then BLUESKY_APP_PASSWORD=$nv
        else warn "Das ist kein App-Passwort (Form xxxx-xxxx-xxxx-xxxx). Das normale Kontopasswort wird nicht angenommen und nicht gespeichert – alter Wert bleibt."; fi
    fi
    read -r -p "  Dienst (PDS), - = Standard https://bsky.social (${BLUESKY_PDS:-Standard}): " nv
    nv=$(printf '%s' "$nv" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')
    if [ "$nv" = - ]; then BLUESKY_PDS=""
    elif [ -n "$nv" ]; then if ig_bs_pds_ok "$nv"; then BLUESKY_PDS=${nv%/}; else warn "Dienst: nur https://rechnername (Port 443) – alter Wert bleibt."; fi; fi
    ig_bs_save
    ig_bs_reset
    ok "Gespeichert: $IG_ENV_FILE (0640, root:$APP_USER). Prüfen: ghostnode instagram bluesky pruefen – danach das Ziel im Social-Bot je Quelle wählen."
}
ig_bs_pruefen() {
    local dst; dst=$(ig_web_dir)
    step "Bluesky"
    ig_bs_load
    if ig_bs_handle_ok "${BLUESKY_HANDLE:-}"; then ok "Handle: $BLUESKY_HANDLE"; else warn "Handle fehlt – ghostnode instagram bluesky"; return 1; fi
    if ig_bs_password_ok "${BLUESKY_APP_PASSWORD:-}"; then ok "App-Passwort: gesetzt"; else warn "App-Passwort fehlt oder ist keins – ghostnode instagram bluesky"; return 1; fi
    ok "Dienst: ${BLUESKY_PDS:-https://bsky.social}"
    [ -f "$dst/bin/bluesky-check.php" ] || { warn "Modul nicht eingespielt – zuerst: ghostnode instagram update"; return 1; }
    local out
    if out=$(runuser -u "$APP_USER" -- php "$dst/bin/bluesky-check.php" --web="$WEB_DIR" 2>&1); then ok "$out"; else warn "$out"; return 1; fi
}
ig_bs_entfernen() {
    ig_bs_load
    BLUESKY_HANDLE=""; BLUESKY_APP_PASSWORD=""; BLUESKY_PDS=""
    ig_bs_save
    ig_bs_reset
    ok "Bluesky-Zugang entfernt – das Ziel ist damit aus. Das App-Passwort zusätzlich in Bluesky widerrufen (Einstellungen → App-Passwörter)."
}
ig_bluesky() {
    case "${1:-einrichten}" in
        einrichten|zugang) ig_bs_einrichten ;;
        pruefen|prüfen|test) ig_bs_pruefen ;;
        entfernen|remove) ig_bs_entfernen ;;
        *) die "Aufruf: ghostnode instagram bluesky [einrichten|pruefen|entfernen]" ;;
    esac
}
ig_status() {
    local dst env_mode exp
    dst=$(ig_web_dir)
    step "Instagram-Modul"
    if [ -s "$IG_DEPLOY_KEY" ]; then ok "Deploy-Key: $IG_DEPLOY_KEY ($(stat -c %a "$IG_DEPLOY_KEY"), $(ssh-keygen -lf "$IG_DEPLOY_KEY.pub" 2>/dev/null | awk '{print $2}'))"; else warn "Kein Deploy-Key – ghostnode instagram schluessel"; fi
    [ -s "$IG_KNOWN_HOSTS" ] && ok "GitHub-Host-Schlüssel fest eingetragen ($IG_KNOWN_HOSTS)" || warn "known_hosts fehlt (wird beim nächsten update geschrieben)"
    if git_v "$IG_SRC" rev-parse -q --verify HEAD >/dev/null 2>&1; then ok "Quelle: $IG_SRC ($(git_v "$IG_SRC" log -1 --format='%h %cs %s' | cut -c1-80))"; else warn "Quelle noch nicht geholt – ghostnode instagram update"; fi
    if [ -f "$dst/module.php" ]; then ok "Eingespielt: $dst (Version $(sed -n "s/^const IG_MODULE_VERSION = '\([^']*\)';/\1/p" "$dst/module.php"))"; else warn "Nicht eingespielt (Admin zeigt „Modul nicht installiert“)"; fi
    if [ -f "$IG_ENV_FILE" ]; then
        env_mode=$(stat -c '%a %U:%G' "$IG_ENV_FILE"); exp=$(sed -n "s/^IG_TOKEN_EXPIRES='\([0-9]*\)'$/\1/p" "$IG_ENV_FILE")
        ok "Zugang: $IG_ENV_FILE ($env_mode) · Token $( [ "${exp:-0}" -gt 0 ] 2>/dev/null && echo "gültig bis $(date -d "@$exp" +%F)" || echo "ohne Ablauf/unbekannt")"
    else warn "Zugang fehlt – ghostnode instagram zugang"; fi
    if [ -f "$IG_ENV_FILE" ] && grep -q "^MASTODON_BOT_TOKEN='[^']\{1,\}'$" "$IG_ENV_FILE"; then ok "Mastodon: Token gesetzt"; else warn "Mastodon: Token fehlt (optional – ghostnode instagram zugang)"; fi
    if [ -f "$IG_ENV_FILE" ] && grep -q "^PIXELFED_BOT_TOKEN='[^']\{1,\}'$" "$IG_ENV_FILE"; then ok "GhostPictures (Pixelfed): Token gesetzt"; else warn "GhostPictures (Pixelfed): Token fehlt (optional – ghostnode instagram zugang)"; fi
    if [ -f "$IG_ENV_FILE" ] && grep -q "^TELEGRAM_BOT_TOKEN='[^']\{1,\}'$" "$IG_ENV_FILE"; then ok "Telegram: Token gesetzt"; else warn "Telegram: Token fehlt (optional – ghostnode instagram zugang)"; fi
    if [ -f "$IG_ENV_FILE" ] && grep -q "^TELEGRAM_CHAT_ID='[^']\{1,\}'$" "$IG_ENV_FILE"; then ok "Telegram: Ziel gesetzt"; else warn "Telegram: Ziel (TELEGRAM_CHAT_ID) fehlt"; fi
    if [ -f "$IG_ENV_FILE" ] && grep -q "^BLUESKY_HANDLE='[^']\{1,\}'$" "$IG_ENV_FILE" && grep -q "^BLUESKY_APP_PASSWORD='[^']\{1,\}'$" "$IG_ENV_FILE"; then ok "Bluesky: Zugang gesetzt (prüfen: ghostnode instagram bluesky pruefen)"; else warn "Bluesky: Zugang fehlt (optional – ghostnode instagram bluesky)"; fi
    [ -f "$IG_CRON_FILE" ] && ok "Token-Erneuerung: täglich ($IG_CRON_FILE)" || warn "Token-Erneuerung nicht geplant"
}
ig_off() {   # „aus“: nur den Modul-Ordner der Webseite + Cron entfernen; Daten, Zugang, Quelle und Deploy-Key bleiben
    local dst; dst=$(ig_web_dir)
    [ -n "$WEB_DIR" ] && [ "$dst" = "$WEB_DIR/ext/instagram" ] || die "Webseiten-Ordner unklar – nichts gelöscht."
    rm -rf "${dst:?}" "$dst.old" "$WEB_DIR/ext/.instagram.new"; rm -f "$IG_CRON_FILE"
    ok "Instagram-Modul aus der Webseite entfernt (Admin zeigt „Modul nicht installiert“). Daten, Zugang ($IG_ENV_FILE) und Deploy-Key bleiben – wieder an: ghostnode instagram update"
}
cmd_instagram() {   # ghostnode instagram [status|schluessel|update|zugang|bluesky|aus]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) ig_status ;;
        schluessel|schlüssel|key) ig_key ;;
        update) ig_update || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        zugang|token) ig_zugang ;;
        bluesky|bsky) ig_bluesky "${pos[1]:-}" || exit 1 ;;
        aus|off|remove) ig_off ;;
        *) die "Aufruf: ghostnode instagram [status|schluessel|update|zugang|bluesky|aus]" ;;
    esac
}
# <<< gn-instagram
