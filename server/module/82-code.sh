# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-code: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-code (🗃️ GhostCode: eigener Git-Dienst auf Forgejo 15 LTS unter code.<domain> – Tests: tools/tests/code_root_test.sh)
# Eigene Umsetzung. Gelesen, nichts übernommen: forgejo.org/docs (Binary-Installation, Upgrade, config-cheat-sheet, command-line,
# repo-mirror) und forgejo.org/download (Signaturschlüssel). Forgejo selbst (GPL-3.0-or-later) läuft als unveränderte offizielle
# Binärdatei; wir liefern sie nicht mit.
#   Dienst   ghostnode-code.service, eigener Benutzer gn-code, NUR 127.0.0.1:$GHC_PORT, kein SSH (kommt mit E2), Registrierung aus,
#            Actions, Git-Hooks, Webhooks, Pakete und Push-Spiegel aus; Migrationen/Spiegel nur von github.com.
#   Daten    $GHC_DATA (SQLite + Repos, gehört gn-code) · $GHC_CONF_DIR/app.ini (0640 root:gn-code, Schlüssel nur dort, nie neu erzeugt)
#   Zugang   nur der lokale Notfall-Admin (ghostnode code admin): Einmal-Passwort ausschließlich im Terminal, danach Pflicht: eigenes
#            Passwort + Zwei-Faktor. Verwaltungs-Token für die Spiegel in $GHC_ENV (0600 root), an die API nur über eine 0600-Datei.
#   nginx    code.<domain>: eigener Block; Gäste lesen öffentliche Repos und klonen per HTTPS, teure Seiten nur mit Sitzungs-Cookie
#            (reiner Lastschutz gegen Crawler, KEINE Zugriffskontrolle – die macht Forgejo).
#   Spiegel  Pull-Spiegel nur für die öffentlichen Repos in GHC_REPOS (github.com/ghostnode-labs), Organisation ghostnode-labs.
#   Update   Versionswechsel: Dienst anhalten, Datenstand kopieren, Programm wechseln; startet er nicht, gehen Programm UND Datenstand
#            gemeinsam zurück (Forgejo kann seine Datenbank nicht zurückstufen). Nie eine ältere Version auf neuere Daten.
#            Solange $GHC_CONF_DIR/wechsel liegt (alte Version), ist der Wechsel offen; der nächste Lauf schließt ihn ab oder geht zurück.
#   Befehl   ghostnode code [status|install|check|update|admin [neu]|logs|mirror add|sync|status|remove|remove [--daten-loeschen]]
# Neue Version: https://forgejo.org/releases/ (nur 15.0.x LTS), beide Dateien + .asc laden, GPG gegen GHC_GPG_FPR prüfen und SHA-256 selbst
# rechnen (macht „ghostnode versionen update forgejo“). Stand 15.0.14 (2026-12-17, Sicherheitsausgabe; LTS bis 2027-07-15).
GHC_VERSION=15.0.14
GHC_SHA256_AMD64=94196168d6cbe0046450f480160a2025d8f310a0da9f67c275e6db2ee8855031
GHC_SHA256_ARM64=decd7162787847251e44c2932475f4ea8307adc0e91208946a43bdb8b0c3f6c8
GHC_GPG_FPR=EB114F5E6C0DC2BCDD183550A4B61A2DC5923710   # „Forgejo Releases“, forgejo.org/download
GHC_KEY_URL=${GHC_KEY_URL:-https://keys.openpgp.org/vks/v1/by-fingerprint/$GHC_GPG_FPR}
GHC_KEY_URL2=${GHC_KEY_URL2:-https://openpgpkey.forgejo.org/.well-known/openpgpkey/forgejo.org/hu/dj3498u4hyyarh35rkjfnghbjxug6b19}
GHC_BASE_URL=${GHC_BASE_URL:-https://code.forgejo.org/forgejo/forgejo/releases/download}
GHC_PORT=18150                                    # nur 127.0.0.1
GHC_USER=gn-code
GHC_UNIT=ghostnode-code
GHC_NAME=ghostnode-code
GHC_ADMIN=gn-notfall                              # lokaler Notfall-Admin („admin“ ist in Forgejo reserviert)
GHC_ORG=ghostnode-labs
GHC_REPOS="vrc_nexus ghostenode node_discord D2_Nexus ghostsozials mastodon pixelfed"   # nur diese, alle öffentlich
GHC_SRC=https://github.com/ghostnode-labs
GHC_DIR=${GHC_DIR:-/opt/ghostnode/code}
GHC_CONF_DIR=${GHC_CONF_DIR:-/etc/gn-code}         # eigener Ordner: der Dienst-Benutzer darf /etc/ghostnode nicht sehen
GHC_DATA=${GHC_DATA:-/var/lib/ghostnode-code}
GHC_ENV=${GHC_ENV:-$CONF_DIR/code.env}
GHC_UNIT_DIR=${GHC_UNIT_DIR:-/etc/systemd/system}
GHC_NGINX_DIR=${GHC_NGINX_DIR:-/etc/nginx}
GHC_LE_LIVE=${GHC_LE_LIVE:-/etc/letsencrypt/live}
GHC_ACME=${GHC_ACME:-/var/www/letsencrypt}
GHC_HOOK=${GHC_HOOK:-$CONF_DIR/backup.d/code.sh}
GHC_TMP=${GHC_TMP:-/var/tmp}
GHC_RESOLV=${GHC_RESOLV:-/etc/resolv.conf}
GHC_TTY=${GHC_TTY:-/dev/tty}
GHC_WAIT=${GHC_WAIT:-180}                          # Sekunden für den Start (Datenbank-Umbauten beim Versionswechsel)
GHC_MIN_FREE_KB=15728640                           # 15 GB bei der Ersteinrichtung
GHC_MIN_FREE_UPD_KB=2097152                        # 2 GB beim Update

ghc_env_val() { [ -f "$GHC_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GHC_ENV" | tail -n 1; }   # nur lesen, nie ausführen
ghc_installed() { [ -f "$GHC_ENV" ] && [ -x "$GHC_DIR/forgejo" ]; }
ghc_current() { local l; l=$(readlink "$GHC_DIR/forgejo" 2>/dev/null) || return 0; l=${l#forgejo-}; printf '%s' "${l%/forgejo}"; }
ghc_arch() { case "$(dpkg --print-architecture 2>/dev/null)" in amd64) echo amd64 ;; arm64) echo arm64 ;; *) return 1 ;; esac; }
ghc_host() {   # --domain= > gespeichert > code.<domain>; nie die Adresse der Webseite selbst
    local h='' a
    for a in "${ARGS[@]}"; do [[ "$a" == --domain=* ]] && h=${a#--domain=}; done
    [ -n "$h" ] || h=$(ghc_env_val CODE_URL); h=${h#https://}
    [ -n "$h" ] || h="code.${DOMAIN:-}"
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    [[ "$h" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "Ungültige Adresse für GhostCode: $h"
    [ "$h" != "${DOMAIN:-}" ] && [ "$h" != "www.${DOMAIN:-}" ] || die "GhostCode braucht eine EIGENE Adresse, nicht die der Webseite."
    printf '%s' "$h"
}
ghc_as() { runuser -u "$GHC_USER" -- "$@" </dev/null; }   # Dateien im Ordner des Dienstes nie als root anfassen (Verknüpfungen)
ghc_cli() {   # forgejo-Befehle als Dienst-Benutzer, mit sauberer Umgebung
    ghc_as env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$GHC_DATA/work" USER="$GHC_USER" "$GHC_DIR/forgejo" --config "$GHC_CONF_DIR/app.ini" --work-path "$GHC_DATA/work" "$@"
}
ghc_health() { curl -s -m 5 "http://127.0.0.1:$GHC_PORT/api/healthz" 2>/dev/null | grep -m1 '"status"' | grep -q '"pass"'; }
ghc_wait() { local i=0; while [ "$i" -lt "$GHC_WAIT" ] && ! ghc_health; do sleep 1; i=$((i + 1)); done; ghc_health; }

ghc_download() {   # ghc_download VERSION – SHA-256 (fest, nur für GHC_VERSION) UND GPG-Signatur prüfen, dann erst ablegen
    local v=$1 arch want file tmp dst=$GHC_DIR/forgejo-$1
    [ -x "$dst/forgejo" ] && return 0
    [ "$v" = "$GHC_VERSION" ] || die "Forgejo $v fehlt unter $dst und ist nicht die festgelegte Version – nichts geändert."
    arch=$(ghc_arch) || die "GhostCode gibt es nur für amd64/arm64."
    want=$GHC_SHA256_AMD64; [ "$arch" = arm64 ] && want=$GHC_SHA256_ARM64
    file=forgejo-$v-linux-$arch
    command -v gpg >/dev/null || install_quiet gnupg || die "gnupg fehlt – Signatur nicht prüfbar, nichts installiert."
    tmp=$(mktemp -d "$GHC_TMP/gn-code.XXXXXX") || die "Kein temporärer Ordner."
    curl -fsSL -m 900 -o "$tmp/$file" "$GHC_BASE_URL/v$v/$file" && curl -fsSL -m 60 -o "$tmp/$file.asc" "$GHC_BASE_URL/v$v/$file.asc" \
        || { rm -rf "$tmp"; die "Forgejo $v ließ sich nicht laden – nichts geändert."; }
    printf '%s  %s\n' "$want" "$tmp/$file" | sha256sum -c --quiet - >/dev/null 2>&1 || { rm -rf "$tmp"; die "Prüfsumme von $file stimmt NICHT – nichts installiert."; }
    curl -fsSL -m 60 -o "$tmp/key" "$GHC_KEY_URL" || curl -fsSL -m 60 -o "$tmp/key" "$GHC_KEY_URL2" || { rm -rf "$tmp"; die "Forgejo-Signaturschlüssel nicht erreichbar – nichts installiert."; }
    ver_gpg "$tmp" "$tmp/key" "$GHC_GPG_FPR" --verify "$tmp/$file.asc" "$tmp/$file" || { rm -rf "$tmp"; die "GPG-Signatur von $file stimmt NICHT – nichts installiert."; }
    install -d -m 0755 "$GHC_DIR" "$dst"
    install -m 0755 "$tmp/$file" "$dst/forgejo"   # root-eigen: der Dienst kann sein Programm nicht ändern
    rm -rf "$tmp"
    ok "Forgejo $v geladen (SHA-256 und GPG-Signatur geprüft)"
}
ghc_ini_val() { [ -f "$GHC_CONF_DIR/app.ini" ] || return 0; sed -n "s/^$1 = //p" "$GHC_CONF_DIR/app.ini" | head -n 1; }
ghc_secret() {   # ghc_secret SCHLÜSSEL ART → vorhandenen Wert behalten, sonst neu erzeugen (nie auf den Bildschirm)
    local v; v=$(ghc_ini_val "$1")
    [ -n "$v" ] || v=$("$GHC_DIR/forgejo-${3:-$GHC_VERSION}/forgejo" generate secret "$2" 2>/dev/null) || return 1
    [[ "$v" =~ ^[A-Za-z0-9._=+/-]{20,200}$ ]] || return 1
    printf '%s' "$v"
}
ghc_ini_text() {   # ghc_ini_text HOST SECRET_KEY INTERNAL_TOKEN JWT_SECRET
    local w=$GHC_DATA/work
    cat <<EOF
; erzeugt von ghostnode-root.sh – GhostCode (Forgejo). Nicht von Hand ändern, „ghostnode code update“ schreibt neu (Schlüssel bleiben).
APP_NAME = GhostCode
RUN_USER = $GHC_USER
RUN_MODE = prod
WORK_PATH = $w

[server]
PROTOCOL = http
HTTP_ADDR = 127.0.0.1
HTTP_PORT = $GHC_PORT
DOMAIN = $1
ROOT_URL = https://$1/
DISABLE_SSH = true
START_SSH_SERVER = false
LFS_START_SERVER = false
OFFLINE_MODE = true
LANDING_PAGE = explore

[database]
DB_TYPE = sqlite3
PATH = $w/data/forgejo.db
SQLITE_JOURNAL_MODE = WAL

[security]
INSTALL_LOCK = true
SECRET_KEY = $2
INTERNAL_TOKEN = $3
DISABLE_GIT_HOOKS = true
DISABLE_WEBHOOKS = true
IMPORT_LOCAL_PATHS = false
GLOBAL_TWO_FACTOR_REQUIREMENT = admin
MIN_PASSWORD_LENGTH = 14
REVERSE_PROXY_LIMIT = 1
REVERSE_PROXY_TRUSTED_PROXIES = 127.0.0.0/8,::1/128

[oauth2]
ENABLED = false
JWT_SECRET = $4

[service]
DISABLE_REGISTRATION = true
REQUIRE_SIGNIN_VIEW = false
ENABLE_INTERNAL_SIGNIN = true
DEFAULT_KEEP_EMAIL_PRIVATE = true
DEFAULT_ALLOW_CREATE_ORGANIZATION = false
DEFAULT_USER_VISIBILITY = private

[openid]
ENABLE_OPENID_SIGNIN = false
ENABLE_OPENID_SIGNUP = false

[oauth2_client]
ENABLE_AUTO_REGISTRATION = false

[repository]
ROOT = $w/data/forgejo-repositories
DEFAULT_PRIVATE = private
MAX_CREATION_LIMIT = 0
ENABLE_PUSH_CREATE_USER = false
ENABLE_PUSH_CREATE_ORG = false
DISABLE_DOWNLOAD_SOURCE_ARCHIVES = true

[actions]
ENABLED = false

[packages]
ENABLED = false

[federation]
ENABLED = false

[picture]
DISABLE_GRAVATAR = true
ENABLE_FEDERATED_AVATAR = false

[mirror]
ENABLED = true
DISABLE_NEW_PUSH = true
DEFAULT_INTERVAL = 8h

[migrations]
ALLOWED_DOMAINS = github.com
ALLOW_LOCALNETWORKS = false

[webhook]
ALLOWED_HOST_LIST = webhooks.invalid

[cron.update_checker]
ENABLED = false

[session]
PROVIDER = db
COOKIE_NAME = session
COOKIE_SECURE = true

[indexer]
ISSUE_INDEXER_TYPE = db
REPO_INDEXER_ENABLED = false

[mailer]
ENABLED = false

[time]
DEFAULT_UI_LOCATION = Europe/Berlin

[log]
MODE = console
LEVEL = warn
EOF
}
ghc_write_ini() {   # ghc_write_ini HOST VERSION – atomar, 0640 root:gn-code
    local sk it jw tmp
    sk=$(ghc_secret SECRET_KEY SECRET_KEY "$2") && it=$(ghc_secret INTERNAL_TOKEN INTERNAL_TOKEN "$2") && jw=$(ghc_secret JWT_SECRET JWT_SECRET "$2") \
        || die "GhostCode: Schlüssel ließen sich nicht erzeugen – nichts geändert."
    tmp=$(mktemp "$GHC_CONF_DIR/.ini.XXXXXX") || die "Kann $GHC_CONF_DIR nicht beschreiben."
    chmod 600 "$tmp"
    ghc_ini_text "$1" "$sk" "$it" "$jw" > "$tmp" && [ -s "$tmp" ] || { rm -f "$tmp"; die "GhostCode: app.ini ließ sich nicht schreiben (Platte voll?) – die alte bleibt."; }
    chown "root:$GHC_USER" "$tmp" 2>/dev/null || true; chmod 640 "$tmp"
    mv -f "$tmp" "$GHC_CONF_DIR/app.ini"
}
ghc_resolvers() { [ -f "$GHC_RESOLV" ] || return 0; awk '$1=="nameserver" && $2 ~ /^[0-9a-fA-F:.]+$/ {print $2}' "$GHC_RESOLV" | head -n 4 | tr '\n' ' '; }
ghc_unit_text() {
    local dns; dns=$(ghc_resolvers); dns=${dns% }
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostCode (Forgejo), nur 127.0.0.1:$GHC_PORT
[Unit]
Description=GhostCode (eigener Git-Dienst, Forgejo)
After=network-online.target
Wants=network-online.target

[Service]
User=$GHC_USER
Group=$GHC_USER
Environment=HOME=$GHC_DATA/work USER=$GHC_USER
WorkingDirectory=$GHC_DATA/work
ExecStart=$GHC_DIR/forgejo web --config $GHC_CONF_DIR/app.ini --work-path $GHC_DATA/work
Restart=on-failure
RestartSec=5
TimeoutStopSec=90
OOMPolicy=continue
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$GHC_DATA
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictSUIDSGID=true
RestrictNamespaces=true
RestrictRealtime=true
LockPersonality=true
RemoveIPC=true
MemoryDenyWriteExecute=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
# keine privaten Netze (SSRF über Spiegel/Migration); Loopback (nginx) und die eigenen Namensserver bleiben erreichbar
IPAddressDeny=10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 169.254.0.0/16 100.64.0.0/10 fc00::/7 fe80::/10
IPAddressAllow=localhost${dns:+ $dns}
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
MemoryMax=1G
CPUQuota=150%
TasksMax=256
LimitNOFILE=16384

[Install]
WantedBy=multi-user.target
EOF
}

# ---- Versionswechsel mit Rückweg (Programm + Datenstand gemeinsam)
ghc_link() {   # ghc_link VERSION – Verweis in einem Schritt umsetzen (nie ohne Programm dazwischen)
    ln -sfn "forgejo-$1/forgejo" "$GHC_DIR/forgejo.neu" && mv -Tf "$GHC_DIR/forgejo.neu" "$GHC_DIR/forgejo"
}
ghc_offen() { cat "$GHC_CONF_DIR/wechsel" 2>/dev/null || true; }   # alte Version eines nicht abgeschlossenen Wechsels, sonst leer
ghc_ini_back() { [ ! -f "$GHC_CONF_DIR/app.ini.vorher" ] || mv -f "$GHC_CONF_DIR/app.ini.vorher" "$GHC_CONF_DIR/app.ini"; }
ghc_snapshot() {   # Dienst anhalten, $GHC_DATA/work → $GHC_DATA/vorher (als Dienst-Benutzer)
    local need free
    if [ -n "$(ghc_offen)" ] && ghc_as test -d "$GHC_DATA/vorher"; then warn "GhostCode: der Stand von vor dem letzten Wechsel liegt noch – er wird nicht überschrieben."; return 1; fi
    ghc_cli manager flush-queues >/dev/null 2>&1 || true
    svc stop "$GHC_UNIT" || return 1
    need=$(du -sk "$GHC_DATA/work" 2>/dev/null | awk 'NR==1 {print $1}'); free=$(df -Pk "$GHC_DATA" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$need" =~ ^[0-9]+$ && "$free" =~ ^[0-9]+$ ]] && [ "$free" -gt $((need + 1048576)) ] || { warn "GhostCode: zu wenig Platz für die Sicherung vor dem Versionswechsel."; return 1; }
    ghc_as rm -rf "$GHC_DATA/vorher" "$GHC_DATA/vorher.neu"
    ghc_as cp -a "$GHC_DATA/work" "$GHC_DATA/vorher.neu" && ghc_as mv "$GHC_DATA/vorher.neu" "$GHC_DATA/vorher" || { ghc_as rm -rf "$GHC_DATA/vorher.neu"; return 1; }
}
ghc_vermerk() {   # ghc_vermerk ALTE-VERSION – Wechsel als offen vermerken; Kopie und Vermerk erst auf die Platte zwingen (Stromausfall), dann umschalten
    # Reihenfolge wichtig: gibt es den Vermerk, ist die Kopie in „vorher“ vollständig gespeichert
    sync -f "$GHC_DATA" && printf '%s\n' "$1" > "$GHC_CONF_DIR/wechsel" && sync "$GHC_CONF_DIR/wechsel" "$GHC_CONF_DIR"
}
# Reihenfolge: erst der Verweis, dann die Daten; „vorher“ bleibt bis zum letzten Umbenennen. Ein Abbruch an jeder Stelle lässt sich wiederholen.
ghc_back() {   # ghc_back ALTE-VERSION – neue Version startet nicht
    [ -n "$1" ] && [ -x "$GHC_DIR/forgejo-$1/forgejo" ] && ghc_as test -d "$GHC_DATA/vorher" || return 1
    svc stop "$GHC_UNIT" || return 1
    ghc_link "$1" && ghc_ini_back || return 1
    ghc_as rm -rf "$GHC_DATA/kaputt"
    if ghc_as test -d "$GHC_DATA/work"; then ghc_as mv "$GHC_DATA/work" "$GHC_DATA/kaputt" || return 1; fi
    ghc_as mv "$GHC_DATA/vorher" "$GHC_DATA/work" || return 1
    rm -f "$GHC_CONF_DIR/wechsel"
    ghc_as rm -rf "$GHC_DATA/kaputt"
    svc restart "$GHC_UNIT" || true
    ghc_wait
}
ghc_recover() {   # offener Versionswechsel: läuft die neue Version, ist er fertig – sonst zurück auf den guten Stand
    local old cur
    old=$(ghc_offen); cur=$(ghc_current)
    [ -n "$old" ] || [ ! -e "$GHC_CONF_DIR/wechsel" ] || die "GhostCode: $GHC_CONF_DIR/wechsel ist leer – nichts geändert. Alte Version (z. B. 15.0.14) hineinschreiben und erneut: ghostnode code update"
    if [ -z "$old" ]; then   # nichts offen: Reste eines Rückwegs oder eines hart beendeten Backups (älter als 12 h) wegräumen
        ghc_as rm -rf "$GHC_DATA/kaputt"; ghc_as find "$GHC_DATA" -maxdepth 1 -name '.sicherung-*' -mmin +720 -exec rm -rf {} + 2>/dev/null || true; return 0
    fi
    [[ "$old" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ ]] || die "GhostCode: $GHC_CONF_DIR/wechsel ist beschädigt – nichts geändert."
    if [ "$cur" != "$old" ] && ghc_wait; then
        rm -f "$GHC_CONF_DIR/wechsel" "$GHC_CONF_DIR/app.ini.vorher"; ghc_as rm -rf "$GHC_DATA/vorher" "$GHC_DATA/kaputt"
        ok "GhostCode: der unterbrochene Versionswechsel ist abgeschlossen ($cur läuft)"
    elif ghc_as test -d "$GHC_DATA/vorher"; then
        warn "GhostCode: ein Versionswechsel wurde unterbrochen – zurück auf $old."
        ghc_back "$old" || die "GhostCode: Rückweg auf $old gescheitert – Sicherung: $GHC_DATA/vorher (journalctl -u $GHC_UNIT)"
    else   # der Datenstand ist schon zurück (oder nie ersetzt), nur Verweis und Vermerk fehlen noch
        [ -x "$GHC_DIR/forgejo-$old/forgejo" ] || die "GhostCode: Programm $old fehlt – nichts geändert."
        ghc_link "$old" && ghc_ini_back || die "GhostCode: Rückweg auf $old gescheitert."
        rm -f "$GHC_CONF_DIR/wechsel"; ghc_as rm -rf "$GHC_DATA/kaputt"
    fi
}
ghc_prune() {   # ghc_prune VORIGE – nur die laufende und die vorige Version behalten (je rund 110 MB)
    local d keep
    keep=" forgejo-$(ghc_current) forgejo-$1 "
    for d in "$GHC_DIR"/forgejo-[0-9]*; do
        [ -d "$d" ] && [ ! -L "$d" ] && [[ "$keep" != *" ${d##*/} "* ]] && rm -rf "${d:?}"
    done
    return 0
}

# ---- Notfall-Admin und Verwaltungs-Token
ghc_has_tty() { [ -t 0 ] && { : > "$GHC_TTY"; } 2>/dev/null; }
ghc_admins() { ghc_cli admin user list --admin 2>/dev/null | awk -v re="^${GHC_ADMIN}[0-9]*\$" 'NR > 1 && $2 ~ re {print $2}'; }
ghc_admin_create() {   # ghc_admin_create NAME HOST – Einmal-Passwort NUR auf das Terminal (nie stdout/Protokoll/Argument)
    local out pw
    ghc_has_tty || return 1
    out=$(ghc_cli admin user create --username "$1" --email "$1@localhost.invalid" --admin --must-change-password --random-password --random-password-length 24 2>/dev/null) || { out=''; return 1; }
    pw=$(sed -n "s/^generated random password is '\(.*\)'\$/\1/p" <<<"$out"); out=''
    [ -n "$pw" ] || { warn "GhostCode: Konto $1 angelegt, aber kein Passwort lesbar – neues Konto: ghostnode code admin neu"; return 1; }
    {
        printf '\n  GhostCode – Notfall-Admin (wird nur dieses eine Mal gezeigt, nirgends gespeichert)\n'
        printf '    Adresse : https://%s/user/login\n    Benutzer: %s\n    Passwort: %s\n' "$2" "$1" "$pw"
        printf '    Danach  : eigenes Passwort setzen und Zwei-Faktor einrichten (Einstellungen → Sicherheit), dann: ghostnode code mirror add\n\n'
    } > "$GHC_TTY"
    pw=''
    ok "Notfall-Admin $1 angelegt (Zugang nur im Terminal gezeigt)"
}
ghc_admin_ensure() {   # ghc_admin_ensure HOST
    [ -z "$(ghc_admins)" ] || return 0
    ghc_admin_create "$GHC_ADMIN" "$1" || warn "GhostCode: noch kein Notfall-Admin – im Terminal ausführen: ghostnode code admin"
}
ghc_api() {   # ghc_api METHODE PFAD [JSON] → HTTP-Code auf stdout, Antwort in $GHC_BODY; Token über eine 0600-Datei, nie argv
    local tok cfg code
    tok=$(ghc_env_val CODE_TOKEN); [ "${GHC_ANON:-0}" = 1 ] && tok=''
    cfg=$(mktemp) || return 1; chmod 600 "$cfg"
    [ -z "$tok" ] || printf 'header = "Authorization: token %s"\n' "$tok" > "$cfg"
    if [ -n "${3:-}" ]; then
        code=$(printf '%s' "$3" | curl -s -o "$GHC_BODY" -m "${GHC_API_TIMEOUT:-30}" -w '%{http_code}' --config "$cfg" -X "$1" -H 'Content-Type: application/json' --data-binary @- "http://127.0.0.1:$GHC_PORT$2" 2>/dev/null) || code=000
    else
        code=$(curl -s -o "$GHC_BODY" -m "${GHC_API_TIMEOUT:-30}" -w '%{http_code}' --config "$cfg" -X "$1" "http://127.0.0.1:$GHC_PORT$2" 2>/dev/null) || code=000
    fi
    rm -f "$cfg"
    printf '%s' "$code"
}
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
ghc_env_write() {   # ghc_env_write HOST TOKEN
    local CODE_URL="https://$1" CODE_TOKEN=$2
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$GHC_ENV" CODE_URL CODE_TOKEN )
    chown root:root "$GHC_ENV" 2>/dev/null || true; chmod 600 "$GHC_ENV"
}
ghc_token_ensure() {   # ghc_token_ensure HOST – gültiger Token bleibt (403 = gültig, Zwei-Faktor fehlt noch)
    local code user tok GHC_BODY
    GHC_BODY=$(mktemp) || return 1
    if [ -n "$(ghc_env_val CODE_TOKEN)" ]; then
        code=$(ghc_api GET /api/v1/user)
        [ "$code" != 401 ] && { rm -f "$GHC_BODY"; return 0; }
    fi
    rm -f "$GHC_BODY"
    user=$(ghc_admins | head -n 1)
    [ -n "$user" ] || return 0
    tok=$(ghc_cli admin user generate-access-token --username "$user" --token-name "gn-root-$(date +%s)" --scopes write:organization,write:repository,read:user --raw 2>/dev/null) || tok=''
    [[ "$tok" =~ ^[0-9a-f]{40}$ ]] || { warn "GhostCode: kein Verwaltungs-Token – später: ghostnode code update"; return 0; }
    ghc_env_write "$1" "$tok"
    tok=''
}

# ---- nginx + Zertifikat
ghc_nginx_proxy() {
    echo "        proxy_pass http://127.0.0.1:$GHC_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_read_timeout 600s;"
    echo "        proxy_send_timeout 600s;"
}
ghc_nginx_conf() {   # ghc_nginx_conf HOST TLS(0|1) → vhost; ohne Zertifikat nur ACME + 503 (nie unverschlüsselt)
    local host=$1 v6='' cert="$GHC_LE_LIVE/$1" hsts repo='[^/]+/[^/]+'
    [ -s /proc/net/if_inet6 ] && v6=1
    hsts="max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')"
    echo "# erzeugt von ghostnode-root.sh – 🗃️ GhostCode für $host (nicht von Hand ändern, „ghostnode code update“ schreibt neu)"
    if [ "$2" = 1 ]; then
        echo "# Lastschutz gegen Crawler: Anfragen und Verbindungen je Adresse; „Gast“ = weder Sitzungs-Cookie noch Anmelde-Kopfzeile (keine Zugriffskontrolle)"
        echo "limit_req_zone \$binary_remote_addr zone=gncode:10m rate=10r/s;"
        echo "limit_req_zone \$binary_remote_addr zone=gncode_login:5m rate=10r/m;"
        echo "limit_conn_zone \$binary_remote_addr zone=gncode_conn:10m;"
        echo "map \"\$cookie_session\$http_authorization\" \$gncode_gast { \"\" 1; default 0; }"
        echo "map \"\$cookie_session\$http_authorization:\$arg_q\" \$gncode_gastsuche { \"~^:.\" 1; default 0; }"
    fi
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    location /.well-known/acme-challenge/ { root $GHC_ACME; }"
    if [ "$2" = 1 ]; then echo "    location / { return 301 https://$host\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$2" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"$hsts\" always;"
    echo "    access_log /var/log/nginx/$GHC_NAME.access.log;"
    echo "    error_log /var/log/nginx/$GHC_NAME.error.log;"
    echo "    client_max_body_size 10m;"
    echo "    limit_req zone=gncode burst=60 nodelay;"
    echo "    limit_req_status 429;"
    echo "    limit_conn gncode_conn 30;"
    echo "    limit_conn_status 429;"
    echo "    location = /robots.txt {"
    echo "        default_type text/plain;"
    echo "        return 200 \"User-agent: *\\nDisallow: /*/*/archive/\\nDisallow: /*/*/blame/\\nDisallow: /*/*/compare/\\nDisallow: /*/*/commits/\\nDisallow: /*/*/commit/\\nDisallow: /*/*/graph\\nDisallow: /*/*/search\\nDisallow: /*/*/src/commit/\\nDisallow: /*/*/raw/\\nDisallow: /explore/\\nDisallow: /api/\\nDisallow: /user/\\n\";"
    echo "    }"
    echo "    location = /api/healthz {"; ghc_nginx_proxy; echo "    }"
    echo "    location ~* \"^/user/(login/?\$|two_factor|webauthn|forgot_password|recover_account)\" {"
    echo "        limit_req zone=gncode_login burst=10 nodelay;"; ghc_nginx_proxy; echo "    }"
    # git über HTTPS (clone/fetch/push): ohne Cookie, wenige gleichzeitig je Adresse; vor den Sperren, damit Repo-Namen nie stören
    echo "    location ~ \"^/$repo/(info/refs|git-upload-pack|git-receive-pack)\$\" {"
    echo "        limit_conn gncode_conn 8;"
    echo "        client_max_body_size 200m;"
    echo "        proxy_buffering off;"
    echo "        proxy_request_buffering off;"; ghc_nginx_proxy; echo "    }"
    # teure Seiten nur angemeldet (Archive, Blame, Vergleiche, Verlauf, Suche)
    echo "    location ~* \"^/$repo/(archive|blame|compare|commits|graph|search|activity|forks|stars|watchers|src/commit|raw/commit|rss|atom)(/|\\.rss\$|\\.atom\$|\$)\" {"
    echo "        if (\$gncode_gast) { return 403; }"; ghc_nginx_proxy; echo "    }"
    echo "    location ~* \"^/(explore/(users|code)|repo/search|user/search|api/)\" {"
    echo "        if (\$gncode_gast) { return 403; }"; ghc_nginx_proxy; echo "    }"
    echo "    location ~* \"^/explore/\" {"
    echo "        if (\$gncode_gastsuche) { return 403; }"; ghc_nginx_proxy; echo "    }"
    echo "    location / {"; ghc_nginx_proxy; echo "    }"
    echo "}"
}
ghc_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen → 0 ok
    local host=$1 f="$GHC_NGINX_DIR/sites-available/$GHC_NAME.conf" l="$GHC_NGINX_DIR/sites-enabled/$GHC_NAME.conf" bak='' tls=0 why
    command -v nginx >/dev/null || { warn "GhostCode: nginx fehlt – zuerst: ghostnode install"; return 1; }
    [ -s "$GHC_LE_LIVE/$host/fullchain.pem" ] && [ -s "$GHC_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$GHC_NGINX_DIR/sites-available" "$GHC_NGINX_DIR/sites-enabled" "$GHC_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    ghc_nginx_conf "$host" "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        warn "GhostCode: nginx-Konfiguration fehlerhaft – zurückgenommen: $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostCode: nginx ließ sich nicht neu laden."; return 1; }
    [ "$tls" = 1 ] && ok "nginx: https://$host/ (Lastschutz aktiv)" || warn "nginx: $host noch ohne Zertifikat – nur 503 (DNS prüfen, dann: ghostnode code update)"
}
ghc_cert() {
    local host=$1 out
    [ -s "$GHC_LE_LIVE/$host/fullchain.pem" ] && [ -s "$GHC_LE_LIVE/$host/privkey.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode code update"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host."; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$GHC_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode code update"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
# Spiegel liegen nur als Gerüst im Backup (Git-Inhalte holt „ghostnode code mirror sync“ neu), eigene Repos vollständig. Alles, was im
# Datenordner des Dienstes liest, läuft als Dienst-Benutzer (Verknüpfungen dort gelten nie mit root-Rechten); root schreibt nur das Ziel.
ghc_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: GhostCode (Datenbank, Repos ohne Spiegelinhalte, app.ini mit Schlüsseln)
if [ -f $GHC_DATA/work/data/forgejo.db ]; then
    GHC_RC=0; GHC_EXCL=
    runuser -u $GHC_USER -- python3 -I -c 'import shutil, sqlite3, sys, tempfile
with tempfile.TemporaryDirectory(prefix=".sicherung-", dir=sys.argv[2]) as t:
    s = sqlite3.connect("file:" + sys.argv[1] + "?mode=ro", uri=True); d = sqlite3.connect(t + "/db"); s.backup(d); d.close(); s.close()
    with open(t + "/db", "rb") as f: shutil.copyfileobj(f, sys.stdout.buffer)' $GHC_DATA/work/data/forgejo.db $GHC_DATA > "\$W/code.db" && [ -s "\$W/code.db" ] && chmod 600 "\$W/code.db" && cp $GHC_CONF_DIR/app.ini "\$W/code-app.ini" && chmod 600 "\$W/code-app.ini" || GHC_RC=1
    GHC_EXCL=\$(python3 -I -c 'import re, sqlite3, sys
c = sqlite3.connect("file:" + sys.argv[1] + "?immutable=1", uri=True)
ok = re.compile("[a-z0-9_-][a-z0-9._-]*")
rows = c.execute("SELECT lower(owner_name), lower_name, original_url FROM repository WHERE is_mirror=1 ORDER BY 1, 2").fetchall()
with open(sys.argv[2], "w") as out:
    for o, r, u in rows:
        if ok.fullmatch(o) and ok.fullmatch(r):
            out.write(o + "/" + r + " " + "".join(str(u).split()) + chr(10))
            for p in ("objects/?*", "refs/?*", "packed-refs"):
                print("./data/forgejo-repositories/" + o + "/" + r + ".git/" + p)' "\$W/code.db" "\$W/code-spiegel.txt") || { GHC_EXCL=; GHC_RC=1; echo "GhostCode-Backup: Spiegel-Liste nicht lesbar – es wird alles gesichert" >&2; }
    GHC_TAR=0; printf '%s\n' "\$GHC_EXCL" | sed '/^\$/d' | runuser -u $GHC_USER -- tar --warning=no-file-changed --exclude-from=- --exclude='./data/forgejo.db*' --exclude=./log --exclude=./data/indexers --exclude=./data/queues --exclude=./data/tmp --exclude=./data/sessions --exclude=./data/repo-archive -czf - -C $GHC_DATA/work . > "\$W/code-daten.tar.gz" || GHC_TAR=\$?
    # tar 1 = während des Lesens geändert (Spiegel-Abgleich) – Archiv trotzdem lesbar; ab 2 echter Fehler
    { [ "\$GHC_RC" = 0 ] && [ "\$GHC_TAR" -le 1 ]; } || { echo "GhostCode-Backup fehlgeschlagen" >&2; CODE_BACKUP_FEHLER=1; }
fi
EOF
}
ghc_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    [ "${FRONT:-nginx}" = nginx ] || die "GhostCode braucht nginx vorne."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostCode braucht systemd."
    ghc_arch >/dev/null || die "GhostCode gibt es nur für amd64/arm64."
    local free min=$GHC_MIN_FREE_KB
    if ghc_installed; then min=$GHC_MIN_FREE_UPD_KB; ghc_recover; fi   # Rückweg vor der Platzprüfung – er schafft Platz
    free=$(df -Pk "${GHC_FREE_DIR:-/var/lib}" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge "$min" ] \
        || die "Zu wenig freier Platz für GhostCode: mindestens $((min / 1048576)) GB nötig, frei sind $(( ${free:-0} / 1048576 )) GB – nichts geändert."
}
ghc_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar
    local host cur target switch='' db
    host=$(ghc_host) || return 1
    step "🗃️ GhostCode – $host"
    ghc_preflight
    if ! ghc_installed; then need_port "$GHC_PORT" forgejo; fi
    command -v git >/dev/null || install_quiet git || die "git fehlt – nichts geändert."
    svc_user "$GHC_USER"
    ghc_recover   # vor allem anderen: ein offener Versionswechsel wird erst abgeschlossen oder zurückgenommen
    cur=$(ghc_current); target=$GHC_VERSION
    if [ -n "$cur" ] && [ "$cur" != "$target" ] && dpkg --compare-versions "$cur" gt "$target"; then
        warn "GhostCode: installiert ist $cur, festgelegt $target – keine Rückstufung (Forgejo kann seine Datenbank nicht zurückstufen)."; target=$cur
    fi
    ghc_download "$target"
    install -d -m 0750 "$GHC_CONF_DIR"; chown "root:$GHC_USER" "$GHC_CONF_DIR" 2>/dev/null || true
    install -d -m 0700 "$GHC_DATA"; chown "$GHC_USER:$GHC_USER" "$GHC_DATA" 2>/dev/null || true
    db=$GHC_DATA/work/data/forgejo.db
    if ! ghc_as test -f "$db" && ghc_as test -d "$GHC_DATA/vorher"; then
        die "GhostCode: ein abgebrochener Versionswechsel – der Datenstand liegt in $GHC_DATA/vorher (nach $GHC_DATA/work zurückschieben). Nichts geändert."
    fi
    if [ ! -f "$GHC_CONF_DIR/app.ini" ] && ghc_as test -f "$db"; then
        die "GhostCode: $GHC_CONF_DIR/app.ini fehlt, aber es gibt schon eine Datenbank – app.ini aus dem Backup zurückholen (neue Schlüssel würden sie unlesbar machen)."
    fi
    ghc_as mkdir -p "$GHC_DATA/work/log" "$GHC_DATA/work/custom" "$GHC_DATA/work/data/forgejo-repositories"   # „doctor check“ verlangt diese Ordner
    [ -n "$cur" ] && [ "$cur" != "$target" ] && ghc_as test -f "$db" && switch=$cur
    rm -f "$GHC_CONF_DIR/app.ini.vorher"
    [ -z "$switch" ] || cp -p "$GHC_CONF_DIR/app.ini" "$GHC_CONF_DIR/app.ini.vorher" || die "GhostCode: app.ini ließ sich nicht sichern – nichts geändert."
    ghc_write_ini "$host" "$target"
    ghc_unit_text > "$GHC_UNIT_DIR/$GHC_UNIT.service"; chmod 644 "$GHC_UNIT_DIR/$GHC_UNIT.service"
    systemctl daemon-reload
    if [ -n "$switch" ] && ! ghc_snapshot; then
        mv -f "$GHC_CONF_DIR/app.ini.vorher" "$GHC_CONF_DIR/app.ini"; svc restart "$GHC_UNIT" || true
        die "GhostCode: Sicherung vor dem Versionswechsel nicht möglich – alte Version $switch läuft weiter."
    fi
    if [ -n "$switch" ] && ! ghc_vermerk "$switch"; then   # noch nichts umgeschaltet: alte Version einfach wieder starten
        rm -f "$GHC_CONF_DIR/wechsel"; ghc_ini_back; svc restart "$GHC_UNIT" || true; ghc_as rm -rf "$GHC_DATA/vorher"
        die "GhostCode: Vermerk zum Versionswechsel nicht schreibbar – alte Version $switch läuft weiter."
    fi
    ghc_link "$target" || die "GhostCode: Verweis auf $target ließ sich nicht setzen."
    systemctl enable "$GHC_UNIT" >/dev/null 2>&1 || warn "GhostCode: Autostart nicht eingeschaltet – systemctl enable $GHC_UNIT"   # ohne --now: genau ein Start
    svc restart "$GHC_UNIT" || true
    if ! ghc_wait; then
        [ -n "$switch" ] && ghc_back "$switch" && die "GhostCode: Forgejo $target startet nicht – Programm und Datenstand zurück auf $switch (journalctl -u $GHC_UNIT)."
        die "GhostCode antwortet nicht auf 127.0.0.1:$GHC_PORT – journalctl -u $GHC_UNIT$([ -n "$switch" ] && echo " (Sicherung: $GHC_DATA/vorher)")"
    fi
    if [ -n "$switch" ]; then
        rm -f "$GHC_CONF_DIR/wechsel"   # zuerst: ab hier läuft die neue Version, nie mehr zurück
        ghc_cli doctor check >/dev/null 2>&1 || warn "GhostCode: „forgejo doctor check“ meldet Probleme – journalctl -u $GHC_UNIT"
        ghc_as rm -rf "$GHC_DATA/vorher"; rm -f "$GHC_CONF_DIR/app.ini.vorher"; ghc_prune "$switch"
    fi
    ok "Forgejo $target läuft auf 127.0.0.1:$GHC_PORT (von außen nur über nginx)"
    ghc_env_write "$host" "$(ghc_env_val CODE_TOKEN)"
    ghc_admin_ensure "$host"
    ghc_token_ensure "$host"
    install -d -m 0750 "$CONF_DIR/backup.d"
    ghc_hook_text > "$GHC_HOOK"; chmod 640 "$GHC_HOOK"
    if dns_ok "$host"; then ghc_cert "$host" || true
    else warn "GhostCode: $host zeigt (noch) nicht auf diesen Server – DNS-Eintrag anlegen, dann: ghostnode code update"; fi
    ghc_nginx "$host" || return 1
    echo "  Weiter: https://$host/ → als Notfall-Admin anmelden (Zwei-Faktor), dann: ghostnode code mirror add"
}

# ---- Spiegel
ghc_repo() {   # ghc_repo NAME → Schreibweise aus der festen Liste, sonst 1
    local r
    for r in $GHC_REPOS; do [ "${r,,}" = "${1,,}" ] && { printf '%s' "$r"; return 0; }; done
    return 1
}
ghc_names() {   # ghc_names [NAME…] → gewählte Repos (ohne Angabe alle); unbekannte → Abbruch
    local n r out=''
    [ $# -gt 0 ] || { printf '%s' "$GHC_REPOS"; return 0; }
    for n in "$@"; do r=$(ghc_repo "$n") || die "„$n“ wird nicht gespiegelt. Möglich: $GHC_REPOS"; out="$out $r"; done
    printf '%s' "${out# }"
}
ghc_need_api() {   # Verwaltung geht erst, wenn der Admin eigenes Passwort + Zwei-Faktor hat
    local code
    [ -n "$(ghc_env_val CODE_TOKEN)" ] || die "Kein Verwaltungs-Token – zuerst: ghostnode code admin (im Terminal), dann ghostnode code update"
    code=$(ghc_api GET /api/v1/user)
    case "$code" in
        200) return 0 ;;
        403) die "Zuerst im Browser als Notfall-Admin anmelden, das Passwort ändern und Zwei-Faktor einrichten – danach erneut." ;;
        401) die "Verwaltungs-Token ungültig – ghostnode code update" ;;
        *) die "GhostCode antwortet nicht (Code $code) – ghostnode code status" ;;
    esac
}
ghc_is_mirror() { grep -q '"mirror":true' "$GHC_BODY"; }
ghc_is_empty() { grep -q '"empty":true' "$GHC_BODY"; }
ghc_mirror_add_one() {   # → 0 ok
    local r=$1 code json api="/api/v1/repos/$GHC_ORG/$1"
    code=$(ghc_api GET "$api")
    if [ "$code" = 200 ]; then
        ghc_is_mirror || { warn "$r: es gibt schon ein eigenes Repo mit diesem Namen (kein Spiegel) – unverändert"; return 1; }
        ghc_is_empty || { ok "$r: wird schon gespiegelt"; return 0; }
        [ "$(ghc_api DELETE "$api")" = 204 ] || { warn "$r: leerer Rest eines Fehlversuchs ließ sich nicht entfernen"; return 1; }
    elif [ "$code" != 404 ]; then warn "$r: Abfrage fehlgeschlagen (Code $code)"; return 1; fi
    json="{\"clone_addr\":\"$GHC_SRC/$r.git\",\"repo_owner\":\"$GHC_ORG\",\"repo_name\":\"$r\",\"service\":\"git\",\"mirror\":true,\"mirror_interval\":\"8h0m0s\",\"private\":false,\"lfs\":false,\"wiki\":false,\"issues\":false,\"pull_requests\":false,\"releases\":false}"
    echo "  … $r wird geholt (kann einige Minuten dauern)"
    code=$(GHC_API_TIMEOUT=3600 ghc_api POST /api/v1/repos/migrate "$json")
    if [ "$code" = 201 ] && ! ghc_is_empty; then ok "$r: gespiegelt von $GHC_SRC/$r"; return 0; fi
    # Forgejo lässt nach einem gescheiterten Abruf manchmal ein leeres Repo stehen
    [ "$(ghc_api GET "$api")" = 200 ] && ghc_is_mirror && ghc_is_empty && ghc_api DELETE "$api" >/dev/null
    warn "$r: Spiegeln fehlgeschlagen (Code $code) – journalctl -u $GHC_UNIT"
    return 1
}
ghc_mirror_add() {
    local r code bad=0 list
    list=$(ghc_names "$@") || exit 1
    ghc_need_api
    code=$(ghc_api GET "/api/v1/orgs/$GHC_ORG")
    if [ "$code" != 200 ]; then
        [ "$(ghc_api POST /api/v1/orgs "{\"username\":\"$GHC_ORG\",\"visibility\":\"public\"}")" = 201 ] || die "Organisation $GHC_ORG ließ sich nicht anlegen."
        ok "Organisation $GHC_ORG angelegt"
    fi
    for r in $list; do ghc_mirror_add_one "$r" || bad=1; done
    [ "$bad" = 0 ]
}
ghc_mirror_sync() {
    local r code bad=0 list
    list=$(ghc_names "$@") || exit 1
    ghc_need_api
    for r in $list; do
        code=$(ghc_api POST "/api/v1/repos/$GHC_ORG/$r/mirror-sync")
        case "$code" in 200) ok "$r: Abgleich angestoßen" ;; 404) warn "$r: noch nicht gespiegelt – ghostnode code mirror add $r" ;; *) warn "$r: Abgleich fehlgeschlagen (Code $code)"; bad=1 ;; esac
    done
    [ "$bad" = 0 ]
}
ghc_mirror_status() {   # liest nur die öffentliche Ansicht OHNE Token (solange Zwei-Faktor fehlt, lehnt Forgejo den Token überall ab)
    local r code when age list GHC_ANON=1
    list=$(ghc_names "$@") || exit 1
    for r in $list; do
        code=$(ghc_api GET "/api/v1/repos/$GHC_ORG/$r")
        if [ "$code" = 404 ]; then warn "$r: nicht gespiegelt"; continue; fi
        [ "$code" = 200 ] || { warn "$r: nicht abfragbar (Code $code)"; continue; }
        ghc_is_mirror || { warn "$r: kein Spiegel"; continue; }
        ghc_is_empty && { warn "$r: leer (Abruf gescheitert) – ghostnode code mirror add $r"; continue; }
        when=$(grep -o '"mirror_updated":"[^"]*"' "$GHC_BODY" | head -n 1 | cut -d'"' -f4)
        age=$(date -d "$when" +%s 2>/dev/null) || age=0
        if [ $(( $(date +%s) - age )) -gt 93600 ]; then warn "$r: letzter Abgleich $when – älter als ein Tag (journalctl -u $GHC_UNIT)"
        elif [ -n "$(ghc_mirror_due "$r" 2>&1)" ]; then echo "    $r: letzter Versuch $when"
        else ok "$r: letzter Abgleich $when"; fi
    done
    ghc_mirror_due "$list"
}
ghc_mirror_due() {   # ghc_mirror_due "NAME…" – überfällige Abgleiche: Forgejo setzt „mirror_updated“ auch nach einem Fehlschlag, den Termin nicht
    local rows r now
    ghc_as test -f "$GHC_DATA/work/data/forgejo.db" || return 0
    rows=$(ghc_as python3 -I -c 'import sqlite3, sys
c = sqlite3.connect("file:" + sys.argv[1] + "?mode=ro", uri=True)
for n, t in c.execute("SELECT r.lower_name, m.next_update_unix FROM mirror m JOIN repository r ON r.id = m.repo_id WHERE lower(r.owner_name) = ?", (sys.argv[2],)):
    print(n, int(t or 0))' "$GHC_DATA/work/data/forgejo.db" "${GHC_ORG,,}" 2>/dev/null) || { warn "GhostCode: Spiegel-Termine nicht lesbar"; return 0; }
    now=$(date +%s)
    for r in $1; do
        awk -v n="${r,,}" -v limit=$((now - 3600)) '$1 == n && $2 > 0 && $2 < limit {f=1} END {exit !f}' <<<"$rows" && warn "$r: Abgleich überfällig (seit über 1 Stunde) – journalctl -u $GHC_UNIT"
    done
    return 0
}
ghc_mirror_remove() {
    local r a ja=0 ans='' code names=()
    for a in "$@"; do [ "$a" = --ja ] && ja=1 || names+=("$a"); done
    [ "${#names[@]}" = 1 ] || die "Aufruf: ghostnode code mirror remove NAME [--ja]"
    r=$(ghc_repo "${names[0]}") || die "„${names[0]}“ wird nicht gespiegelt. Möglich: $GHC_REPOS"
    ghc_need_api
    code=$(ghc_api GET "/api/v1/repos/$GHC_ORG/$r")
    [ "$code" = 200 ] && ghc_is_mirror || die "$r ist hier kein Spiegel – nichts geändert."
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „… --ja“."
        read -r -p "  Spiegel $r hier löschen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    [ "$(ghc_api DELETE "/api/v1/repos/$GHC_ORG/$r")" = 204 ] || die "$r ließ sich nicht löschen."
    ok "Spiegel $r gelöscht (bei GitHub ändert sich nichts)"
}
ghc_mirror() {   # ghc_mirror add|sync|status|remove [NAME…]
    local sub=${1:-status}; [ $# -gt 0 ] && shift
    ghc_installed || die "GhostCode ist nicht eingerichtet – zuerst: ghostnode code install"
    GHC_BODY=$(mktemp) || die "Kein temporärer Ordner."
    local rc=0
    case "$sub" in
        add) ( ghc_mirror_add "$@" ) || rc=1 ;;
        sync) ( ghc_mirror_sync "$@" ) || rc=1 ;;
        status) ( ghc_mirror_status "$@" ) || rc=1 ;;
        remove|entfernen) ( ghc_mirror_remove "$@" ) || rc=1 ;;
        *) rm -f "$GHC_BODY"; die "Aufruf: ghostnode code mirror add|sync|status|remove [NAME…]" ;;
    esac
    rm -f "$GHC_BODY"
    return "$rc"
}

ghc_status() {
    step "🗃️ GhostCode"
    ghc_installed || { warn "nicht eingerichtet – ghostnode code install"; return 0; }
    local host; host=$(ghc_host) || return 1
    ok "Adresse: https://$host/ · Forgejo $(ghc_current)$([ "$(ghc_current)" = "$GHC_VERSION" ] || echo " (festgelegt: $GHC_VERSION)")"
    is_active "$GHC_UNIT" && ok "Dienst läuft" || warn "Dienst läuft nicht – journalctl -u $GHC_UNIT"
    ghc_health && ok "antwortet auf 127.0.0.1:$GHC_PORT" || warn "antwortet nicht auf 127.0.0.1:$GHC_PORT"
    [ -s "$GHC_LE_LIVE/$host/fullchain.pem" ] && ok "Zertifikat vorhanden" || warn "kein Zertifikat für $host – ghostnode code update"
    [ -f "$GHC_NGINX_DIR/sites-enabled/$GHC_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode code update"
    if ghc_health; then GHC_BODY=$(mktemp) && { ( ghc_mirror_status ); rm -f "$GHC_BODY"; }; fi
    return 0
}
ghc_http() { curl -s -o /dev/null -m 8 -w '%{http_code}' "$@" 2>/dev/null || true; }
ghc_check() {   # Sicherheits-Selbsttest (nur lesen)
    ghc_installed || return 0
    local host base="http://127.0.0.1:$GHC_PORT"
    host=$(ghc_host) || return 0
    ghc_health && ok "GhostCode: antwortet" || { fail "GhostCode: antwortet nicht – ghostnode code status"; return 0; }
    [ "$(ghc_http "$base/api/v1/admin/users")" = 401 ] && ok "GhostCode: Verwaltung ohne Anmeldung gesperrt" || fail "GhostCode: Verwaltungs-API ohne Anmeldung erreichbar – ghostnode code update"
    [ "$(ghc_http -X POST --data user_name=gn-probe "$base/user/sign_up")" = 403 ] && ok "GhostCode: Registrierung aus" || fail "GhostCode: Registrierung nicht gesperrt – ghostnode code update"
    [ "$(stat -c %a "$GHC_CONF_DIR/app.ini" 2>/dev/null)" = 640 ] && ok "GhostCode: app.ini nur für root und den Dienst" || fail "GhostCode: Rechte von app.ini falsch – ghostnode code update"
    if [ -s "$GHC_LE_LIVE/$host/fullchain.pem" ]; then
        [ "$(ghc_http --resolve "$host:443:127.0.0.1" "https://$host/$GHC_ORG/x/archive/main.zip")" = 403 ] && ok "GhostCode: teure Seiten für Gäste gesperrt" || fail "GhostCode: Lastschutz greift nicht – ghostnode code update"
    fi
    local dns; dns=$(ghc_resolvers); dns=${dns% }
    if [ -f "$GHC_UNIT_DIR/$GHC_UNIT.service" ] && ! grep -qxF "IPAddressAllow=localhost${dns:+ $dns}" "$GHC_UNIT_DIR/$GHC_UNIT.service"; then
        warn "GhostCode: die Namensserver haben sich geändert (Spiegel könnten scheitern) – ghostnode code update"
    fi
    [ -z "$(ghc_offen)" ] || warn "GhostCode: ein Versionswechsel ist nicht abgeschlossen – ghostnode code update"
    ghc_mirror_due "$GHC_REPOS"
}
ghc_admin_cmd() {   # ghostnode code admin [neu] – nur im Terminal
    local host n name
    ghc_installed || die "GhostCode ist nicht eingerichtet – zuerst: ghostnode code install"
    host=$(ghc_host) || return 1
    name=$GHC_ADMIN
    if [ -n "$(ghc_admins)" ]; then
        [ "${1:-}" = neu ] || { ok "Notfall-Admin vorhanden: $(ghc_admins | tr '\n' ' ')– Passwort verloren? ghostnode code admin neu"; return 0; }
        n=2; while ghc_admins | grep -x "$GHC_ADMIN$n" >/dev/null; do n=$((n + 1)); done; name=$GHC_ADMIN$n
    fi
    ghc_has_tty || die "Das Einmal-Passwort wird nur im Terminal gezeigt – bitte selbst in einer SSH-Sitzung ausführen."
    ghc_admin_create "$name" "$host" || die "Konto $name ließ sich nicht anlegen."
    ghc_token_ensure "$host"
}
ghc_cert_remove() {   # nur das eigene Zertifikat (gilt nur für diese Adresse, sonst nirgends benutzt)
    local host=$1 pem="$GHC_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | sort -u || true)
    used=$(grep -RlF "/live/$host/" "$GHC_NGINX_DIR/sites-enabled" "$GHC_NGINX_DIR/conf.d" 2>/dev/null | head -n 1 || true)
    if [ "$host" != ghostnode ] && [ "$names" = "DNS:$host" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt (geteilt oder nicht eindeutig)"; fi
}
ghc_remove() {   # Dienst, nginx, Zertifikat, Programm weg; Daten + Schlüssel bleiben (außer --daten-loeschen)
    local host a ja=0 daten=0 ans=''
    ghc_installed || [ -f "$GHC_ENV" ] || [ -d "$GHC_DATA" ] || [ -d "$GHC_DIR" ] || die "GhostCode ist nicht eingerichtet."
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; [ "$a" = --daten-loeschen ] && daten=1; done
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „ghostnode code remove --ja“."
        if [ "$daten" = 1 ]; then read -r -p "  GhostCode samt ALLEN Repos und Konten löschen? (löschen): " ans; [ "$ans" = löschen ] || die "Abgebrochen – nichts geändert."
        else read -r -p "  GhostCode entfernen (Daten bleiben)? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."; fi
    fi
    host=$(ghc_env_val CODE_URL); host=${host#https://}
    step "🗃️ GhostCode entfernen"
    systemctl disable --now "$GHC_UNIT" >/dev/null 2>&1 || true
    rm -f "$GHC_UNIT_DIR/$GHC_UNIT.service" "$GHC_HOOK"
    systemctl daemon-reload 2>/dev/null || true
    rm -f "$GHC_NGINX_DIR/sites-enabled/$GHC_NAME.conf" "$GHC_NGINX_DIR/sites-available/$GHC_NAME.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] && ghc_cert_remove "$host"
    [ "$(basename "$GHC_DIR")" = code ] && rm -rf "${GHC_DIR:?}"
    if [ "$daten" = 1 ]; then
        rm -f "$GHC_ENV"
        [ "$(basename "$GHC_DATA")" = ghostnode-code ] && rm -rf "${GHC_DATA:?}"
        [ "$(basename "$GHC_CONF_DIR")" = gn-code ] && rm -rf "${GHC_CONF_DIR:?}"
        ok "GhostCode entfernt, Daten gelöscht (ältere Server-Backups enthalten sie noch bis zum Ablauf)."
    else
        ok "GhostCode entfernt – Daten ($GHC_DATA) und Schlüssel ($GHC_CONF_DIR) bleiben; „ghostnode code install“ nimmt sie wieder."
        warn "Ohne eingerichteten Dienst sichert ghostnode-backup diese Daten nicht mehr."
    fi
}
cmd_code() {   # ghostnode code …
    local pos=() a use="Aufruf: ghostnode code [status|install|check|update|admin [neu]|logs|mirror add|sync|status|remove [NAME]|remove [--daten-loeschen] [--ja]] [--domain=code.DOMAIN]" lines=80
    for a in "${ARGS[@]}"; do
        case "$a" in
            --zeilen=*) lines=${a#--zeilen=}; [[ "$lines" =~ ^[1-9][0-9]{0,3}$ ]] || die "--zeilen=ZAHL" ;;
            --domain=*|--ja|--daten-loeschen|--yes|-y|--no-tls) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) ghc_status ;;
        install|an) ghc_install || exit 1 ;;
        update) ghc_installed || die "GhostCode ist nicht eingerichtet – zuerst: ghostnode code install"; ghc_install || exit 1 ;;
        check) ghc_installed || die "GhostCode ist nicht eingerichtet."; ghc_check; [ "$FAILS" = 0 ] || exit 1 ;;
        admin) ghc_admin_cmd "${pos[1]:-}" ;;
        logs) journalctl -u "$GHC_UNIT" -n "$lines" --no-pager ;;
        mirror|spiegel)
            local rest=("${pos[@]:1}")
            [[ " ${ARGS[*]} " == *" --ja "* ]] && rest+=(--ja)
            ghc_mirror "${rest[@]}" || exit 1 ;;
        remove|entfernen) ghc_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-code
