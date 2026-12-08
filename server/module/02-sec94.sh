# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-sec94: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-sec94
# 9.4 Sicherheit (Root-Server): signierte Updates, eigene Dienst-Benutzer, Code nur für root schreibbar, Docker hinter der Firewall,
# verschlüsselte Backups. Reine Hilfsfunktionen – getestet in tools/tests/server_root_test.sh (Block „gn-sec94“).
UPDATE_SIGNERS=${UPDATE_SIGNERS:-/etc/ghostnode/update-signers}      # erlaubte SSH-Signaturschlüssel (Format „allowed_signers“ von ssh-keygen)
UPDATE_GPG_KEYS=${UPDATE_GPG_KEYS:-/etc/ghostnode/update-keys.asc}   # oder: öffentliche GPG-Schlüssel (ASCII)
UPDATE_GNUPG=${UPDATE_GNUPG:-/etc/ghostnode/gnupg}                   # eigener Schlüsselbund nur für die Update-Prüfung
BACKUP_RECIPIENTS=${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt}   # öffentliche age-Schlüssel (age1…), der private liegt NIE auf dem Server
# 9.4: öffentlicher Backup-Schlüssel der Besitzerin (age, 29.11.2026) – öffentlich, darf in Git; den privaten Schlüssel hat nur sie offline
OWNER_BACKUP_RECIPIENT=${OWNER_BACKUP_RECIPIENT:-age1k3yaj2yfn4g8f8vfe8jkxj99m2sm62nupxe0yxgymfuzjhhaw95svsau93}
DOCKER_PORTS_CONF=${DOCKER_PORTS_CONF:-/etc/ghostnode/docker-ports.conf}       # von außen erreichbare Container-Ports (z. B. Spielserver)
GN_ALLOW_UNSIGNED=${GN_ALLOW_UNSIGNED:-0}
SVC_USERS=(gn-bot gn-live gn-hr gn-lava)                              # je Dienst ein eigener Systembenutzer (PHP-FPM bleibt $APP_USER)
signing_file_ok() { [ -f "$1" ] && [ -s "$1" ]; }   # nur eine echte, nicht leere Datei zählt (ein Ordner an der Stelle zählte früher mit – dann war nie etwas gültig)
signing_configured() { signing_file_ok "$UPDATE_SIGNERS" || signing_file_ok "$UPDATE_GPG_KEYS"; }
signing_problems() {   # Fehler in der Einrichtung der Signaturschlüssel → je eine Zeile (leer = keine)
    local f
    for f in "$UPDATE_SIGNERS" "$UPDATE_GPG_KEYS"; do
        [ -d "$f" ] && echo "$f ist ein Ordner statt einer Datei – so kann keine Signatur gültig sein (Ordner entfernen, Datei anlegen: server/SECURITY.md)"
    done
    if signing_file_ok "$UPDATE_SIGNERS" && ! grep -qE '^[^#[:space:]][^[:space:]]*[[:space:]]+(namespaces="[^"]*git[^"]*"[[:space:]]+)?(ssh-ed25519|ssh-rsa|ecdsa-sha2-[a-z0-9-]+|sk-ssh-ed25519@openssh.com|sk-ecdsa-sha2-nistp256@openssh.com)[[:space:]]+[A-Za-z0-9+/=]+' "$UPDATE_SIGNERS"; then
        echo "$UPDATE_SIGNERS enthält keinen gültigen Eintrag (Form: name namespaces=\"git\" ssh-ed25519 AAAA…)"
    fi
    return 0
}
git_v() {   # git_v DIR ARGS… – git als root mit dem Prüf-Schlüsselbund und den erlaubten SSH-Signierern
    local dir=$1; shift
    GNUPGHOME=$UPDATE_GNUPG git -c safe.directory="$dir" -c gpg.ssh.allowedSignersFile="$UPDATE_SIGNERS" -C "$dir" "$@"
}
gpg_keys_import() {   # GPG-Schlüssel in den eigenen Schlüsselbund (idempotent)
    [ -s "$UPDATE_GPG_KEYS" ] || return 0
    install -d -m 0700 "$UPDATE_GNUPG"
    gpg --batch --quiet --homedir "$UPDATE_GNUPG" --import "$UPDATE_GPG_KEYS" >/dev/null 2>&1 || warn "GPG-Schlüssel aus $UPDATE_GPG_KEYS ließen sich nicht einlesen."
}
git_signed_target() {   # git_signed_target DIR REF → neuester Commit zwischen HEAD und REF (erste Eltern) mit gültiger Signatur (Commit oder Tag)
    local dir=$1 ref=$2 c t range
    range="HEAD..$ref"; git_v "$dir" rev-parse -q --verify HEAD >/dev/null 2>&1 || range=$ref   # 9.6: frisches Repo ohne Stand (erste Installation)
    for c in $(git_v "$dir" rev-list --first-parent --max-count=300 "$range" 2>/dev/null); do
        if git_v "$dir" verify-commit "$c" >/dev/null 2>&1; then echo "$c"; return 0; fi
        for t in $(git_v "$dir" tag --points-at "$c" 2>/dev/null); do
            # Tag-Namen nur ohne „-“ am Anfang und immer voll ausgeschrieben: ein Tag namens „--help“ würde sonst als Option gelesen
            # (verify-tag --help → rc 0 = „signiert“) – nie einem Namen aus dem Remote als Argument vertrauen.
            [[ $t =~ ^[A-Za-z0-9._][A-Za-z0-9._/-]*$ ]] || continue
            if git_v "$dir" verify-tag "refs/tags/$t" >/dev/null 2>&1; then echo "$c"; return 0; fi
        done
    done
    return 1
}
gn_git_default_branch() {   # gn_git_default_branch DIR → Standard-Zweig von origin (HEAD des Remotes), sonst „main“
    local b
    b=$(git_v "$1" ls-remote --symref origin HEAD 2>/dev/null | sed -n 's#^ref: refs/heads/\(.*\)\tHEAD$#\1#p' | head -n1)
    echo "${b:-main}"
}
gn_git_update() {   # gn_git_update DIR [--hard] → 0 aktualisiert/aktuell, 1 Fehler, 2 keine freigegebene (signierte) Version; Text in GN_GIT_INFO
    local dir=$1 mode=${2:-} ref head target br
    GN_GIT_INFO=""
    # 9.5.3: Standard-Zweig des Repos statt fest „main“ (vrc_nexus hat kein main → vorher „git fetch fehlgeschlagen“)
    br=${GN_GIT_BRANCH:-$(gn_git_default_branch "$dir")}
    git_v "$dir" fetch -q --tags origin "+refs/heads/$br:refs/remotes/origin/$br" 2>/dev/null || { GN_GIT_INFO="git fetch fehlgeschlagen (Zweig $br)"; return 1; }
    ref=$(git_v "$dir" rev-parse -q --verify "refs/remotes/origin/$br" 2>/dev/null) || { GN_GIT_INFO="origin/$br fehlt"; return 1; }
    head=$(git_v "$dir" rev-parse -q --verify HEAD 2>/dev/null) || head=""
    if [ "$head" = "$ref" ]; then GN_GIT_INFO="schon aktuell"; return 0; fi
    if [ -n "$head" ] && ! git_v "$dir" merge-base --is-ancestor "$head" "$ref" 2>/dev/null; then
        GN_GIT_INFO="origin/$br ist kein Nachfolger des installierten Stands (Historie umgeschrieben?) – nichts geändert"; return 1
    fi
    if signing_configured && [ "$GN_ALLOW_UNSIGNED" != 1 ]; then
        target=$(git_signed_target "$dir" "$ref") || { GN_GIT_INFO="keine neue, gültig signierte Version (erlaubte Schlüssel: $UPDATE_SIGNERS / $UPDATE_GPG_KEYS)"; return 2; }
    elif [ "$GN_ALLOW_UNSIGNED" = 1 ]; then target=$ref
    else GN_GIT_INFO="Signaturprüfung nicht eingerichtet – automatische Updates sind aus (nur „ghostnode update“ von Hand)"; return 2; fi
    if [ "$mode" = --hard ]; then git_v "$dir" reset -q --hard "$target" || { GN_GIT_INFO="reset fehlgeschlagen"; return 1; }
    else git_v "$dir" merge -q --ff-only "$target" || { GN_GIT_INFO="Fast-Forward fehlgeschlagen (lokale Änderungen?)"; return 1; }; fi
    GN_GIT_INFO="$(git_v "$dir" log -1 --format='%h %s' | cut -c1-90)$([ "$target" != "$ref" ] && echo " (neuere, unsignierte Commits übersprungen)")"
    return 0
}
svc_user() {   # svc_user NAME – Systembenutzer ohne Anmeldung und ohne Home
    id -u "$1" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$1"
}
code_perms() {   # code_perms DIR [UNTERORDNER:BENUTZER]… – Code gehört root (für Dienste nur lesbar), die genannten Unterordner dem Dienst
    local dir=$1 sub prune=(); shift
    [ -d "$dir" ] || return 0
    for sub in "$@"; do prune+=(-path "$dir/${sub%%:*}" -prune -o); done
    find "$dir" "${prune[@]}" -exec chown -h root:root {} + 2>/dev/null || true
    find "$dir" "${prune[@]}" \( -type f -o -type d \) -perm /022 -exec chmod go-w {} + 2>/dev/null || true
    for sub in "$@"; do
        [ -d "$dir/${sub%%:*}" ] || install -d -m 0750 "$dir/${sub%%:*}"
        chown -R "${sub#*:}:${sub#*:}" "$dir/${sub%%:*}"
    done
}
docker_fw_rules() {   # docker_fw_rules IFACE "PORTS" [KETTE] → iptables-Befehle für die Kette DOCKER-USER (ein Befehl je Zeile, auf stdout)
    # Docker veröffentlicht Ports an ufw vorbei. Hier: von außen (IFACE) nur die freigegebenen Container-Ports, sonst verwerfen.
    # PORTS: Liste wie „25565 27015:27030 7777/udp“ (ohne /proto = tcp+udp). Ports werden nach DNAT über --ctorigdstport geprüft.
    local ifc=$1 spec p proto
    echo "-F DOCKER-USER"
    echo "-A DOCKER-USER -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN"
    echo "-A DOCKER-USER ! -i $ifc -j RETURN"
    for spec in $2; do
        p=${spec%%/*}; proto=${spec#*/}; [ "$proto" = "$spec" ] && proto="tcp udp"
        [[ "$p" =~ ^[0-9]{1,5}(:[0-9]{1,5})?$ ]] || continue
        for x in $proto; do
            case "$x" in tcp|udp) echo "-A DOCKER-USER -i $ifc -p $x -m conntrack --ctorigdstport $p -j RETURN" ;; esac
        done
    done
    [ -n "${3:-}" ] && echo "-A DOCKER-USER -i $ifc -j $3"   # 9.8: eigene Freigaben (ghostnode firewall, Kette GN-FW) vor dem DROP
    echo "-A DOCKER-USER -i $ifc -j DROP"
}
docker_ports_from_ps() {   # stdin: „docker ps --format {{.Ports}}“ → je veröffentlichtem Port „PORT[/proto]“ bzw. „VON:BIS/proto“
    tr ',' '\n' | sed -nE 's#^ *(0\.0\.0\.0|\[::\]|::):([0-9]+)(-([0-9]+))?->[^/]*/(tcp|udp).*$#\2:\4/\5#p' | sed -E 's#:/#/#' | sort -u
}
backup_encrypt_cmd() {   # backup_encrypt_cmd EINGABE AUSGABE → Befehl zum Verschlüsseln (age an alle Empfänger), leer ohne Schlüssel
    [ -s "$BACKUP_RECIPIENTS" ] && grep -qE '^(age1[0-9a-z]{58}|ssh-(ed25519|rsa) )' "$BACKUP_RECIPIENTS" || return 1
    printf 'age -R %q -o %q %q' "$BACKUP_RECIPIENTS" "$2" "$1"
}
# <<< gn-sec94
