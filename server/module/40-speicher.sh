# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-speicher: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-speicher (Zusatzspeicher: Storage Box per rclone mount – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/speicher_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): rclone.org/commands/rclone_mount (VFS-Cache, --allow-other,
# --uid/--gid/--umask, systemd Type=notify), rclone.org/sftp (key_file, known_hosts_file), rclone.org/commands/rclone_check,
# Hetzner-Doku „Storage Box – Sub-accounts“ und „SSH-Keys“ (Port 23, Sub-Account sieht nur seinen Ordner, Hauptkonto sieht alles).
# Werkzeug: rclone (MIT) – dieselbe fest eingetragene, geprüfte Version wie die Cloud-Kopie (RCLONE_VERSION oben), fuse3 aus dem System.
#   Zweck    große, wiederherstellbare oder reine Download-Daten („Bereiche“) auf eine Storage Box auslagern. Nie: Datenbanken,
#            Mail, /var/backups/ghostnode (Backups haben ihre eigene Cloud-Kopie) – solche Pfade lehnt sp_path_ok ab.
#   Trennung Eigener Zugang (Sub-Account, z. B. uNNNNN-sub2), eigener SSH-Schlüssel, eigene rclone.conf in /etc/ghostnode/speicher
#            (0700/0600, nur root). Derselbe Zugang wie ein SFTP-Backup-Ziel („ghostnode cloud“) wird abgelehnt, ebenso das Hauptkonto,
#            wenn ein Backup-Ziel ein Sub-Account derselben Box ist (das Hauptkonto sieht alle Sub-Account-Ordner) – Ransomware oder
#            ein Fehler hier dürfen die Backups nie erreichen.
#   Einhängen ghostnode-speicher.service: ganze Box unter /mnt/ghostnode-speicher (nur root, für Platz/Prüfung);
#            je Bereich ghostnode-speicher-<bereich>.service: rclone mount direkt auf den Original-Pfad, mit Besitzer/Rechten des
#            Ordners (--uid/--gid/--umask, --allow-other + --default-permissions, damit der Kernel die Rechte prüft).
#            Warum rclone mount statt CIFS: Schlüssel statt Passwort (SFTP), dieselbe geprüfte rclone-Version, Cache auf der lokalen Platte.
#   Ausfall  Der leere Original-Ordner unter dem Einhängepunkt ist chmod 000 + chattr +i (unveränderlich): fällt die Verbindung weg,
#            kann kein Dienst (auch root nicht) in den leeren Ordner schreiben – Fehler statt stiller Daten an der falschen Stelle.
#            Wächter (alle 5 min) hängt neu ein und startet abhängige Dienste neu; „ghostnode check“ warnt; die Webseite zeigt
#            „Zusatzspeicher nicht erreichbar“ (fdroid.php).
#   Umzug    rclone copy (nicht rsync über den FUSE-Cache: der lädt nach dem Schließen im Hintergrund hoch – eine Prüfung über den Mount
#            würde den Cache prüfen, nicht die Box) + rclone check (Größe + Prüfsumme, soweit die Box sie liefert) + Dateizahl über
#            den neuen Mount. Erst danach wird umgeschaltet und die lokale Kopie gelöscht (--lokal-behalten: bleibt).
#            Fehler beim Kopieren/Prüfen → Kopie auf der Box wieder weg, lokal bleibt alles, Dienste laufen wieder.
#            Zurück („bereich aus“) wird über den eingehängten Bereich gelesen – der VFS-Cache kann noch nicht hochgeladene
#            Änderungen halten (im echten Test mit sshd + FUSE gesehen), die Box allein wäre dann nicht aktuell.
#   Backup   Inhalte der Bereiche sind NICHT im täglichen Backup (groß, wiederherstellbar). Die Einstellungen + Schlüssel liegen in
#            /etc/ghostnode/speicher und damit im (verschlüsselten) Backup von /etc/ghostnode; backup.d/speicher.sh legt eine Liste
#            der ausgelagerten Bereiche dazu.
SP_DIR=${SP_DIR:-$CONF_DIR/speicher}
SP_CONF=${SP_CONF:-$SP_DIR/speicher.conf}
SP_RCONF=${SP_RCONF:-$SP_DIR/rclone.conf}
SP_KEY=${SP_KEY:-$SP_DIR/id_ed25519}
SP_KH=${SP_KH:-$SP_DIR/known_hosts}
SP_B_D=${SP_B_D:-$SP_DIR/bereiche}
SP_MNT=${SP_MNT:-/mnt/ghostnode-speicher}
SP_CACHE_D=${SP_CACHE_D:-/var/cache/ghostnode-speicher}
SP_UNIT_DIR=${SP_UNIT_DIR:-/etc/systemd/system}
SP_STATUS=${SP_STATUS:-/var/lib/ghostnode/speicher.json}
SP_JOB=${SP_JOB:-/var/lib/ghostnode/speicher.job}
SP_LOCK=${SP_LOCK:-/run/ghostnode-speicher.lock}
SP_BIN=${SP_BIN:-/usr/local/bin/rclone}
SP_HOOK=${SP_HOOK:-$CONF_DIR/backup.d/speicher.sh}
SP_CLOUD_D=${SP_CLOUD_D:-$CONF_DIR/cloud.d}             # Backup-Ziele (nur lesen, für den Vergleich)
SP_CLOUD_RCONF=${SP_CLOUD_RCONF:-$CONF_DIR/rclone.conf}  # Zugänge der Backup-Ziele (nur type/host/user werden gelesen)
SP_UNIT=ghostnode-speicher
SP_JOB_UNIT=ghostnode-speicher-auftrag
SP_REMOTE=gn-speicher
SP_QUOTA_WARN=90                                          # Prozent belegt → Warnung
SP_CONF_VARS=(SP_ON SP_HOST SP_USER SP_PORT SP_PFAD SP_CACHE_MODE SP_CACHE_MAX SP_ID SP_MBPS)
SP_B_VARS=(SP_B_PATH SP_B_UID SP_B_GID SP_B_MODE SP_B_SINCE SP_B_SIZE)
# Bereiche: Name | Beschreibung | Dienste, die beim Umzug anhalten (und nach einem Neu-Einhängen neu starten)
SP_BEREICHE=(
    "fdroid|📦 F-Droid-Downloads (APKs der Paketquelle, Webseite/fdroid)|"
    "mastodon-medien|🐘 Mastodon-Medien (Uploads + Zwischenspeicher fremder Medien)|ghostnode-mastodon"
    "pelican-backups|🎮 Backups der Spielserver (Wings, Pelican-Panel)|pelican-wings"
)
SO_HOST=; SO_USER=; SO_PORT=; SO_PFAD=; SO_CACHE=; SO_CACHE_MAX=; SO_JA=0; SO_KEEP=0; SO_TROTZDEM=0; SO_BG=0; SO_TAKE=0
SP_ON=0; SP_HOST=; SP_USER=; SP_PORT=23; SP_PFAD=ghostnode-speicher; SP_CACHE_MODE=writes; SP_CACHE_MAX=10G; SP_ID=; SP_MBPS=20

sp_say() { echo "  $*"; }
sp_err() { echo "  ✖ $*" >&2; }
sp_mask() { sed -E "s/(pass(wor[dt])?|passwd|secret|token|key|credential)([^=:]{0,40}[=:] *)([\"']?)[^ \"',;&]{6,}/\1\3\4•••/Ig"; }   # Ausgaben von rclone: nie Geheimnisse
sp_names() { local r; for r in "${SP_BEREICHE[@]}"; do printf '%s\n' "${r%%|*}"; done; }
sp_b_known() { local r; for r in "${SP_BEREICHE[@]}"; do [ "${r%%|*}" = "${1:-}" ] && return 0; done; return 1; }
sp_b_field() {   # sp_b_field NAME 2|3 → Beschreibung | Dienste
    local r n l s
    for r in "${SP_BEREICHE[@]}"; do IFS='|' read -r n l s <<<"$r"; [ "$n" = "$1" ] || continue; [ "$2" = 2 ] && echo "$l" || echo "$s"; return 0; done
    return 1
}
sp_wings_backup_dir() {   # Wings: system.backup_directory aus /etc/pelican/config.yml, sonst Vorgabe
    local f=${SP_WINGS_CONF:-/etc/pelican/config.yml} d=
    [ -r "$f" ] && d=$(sed -n 's/^[[:space:]]*backup_directory:[[:space:]]*"\{0,1\}\(\/[A-Za-z0-9._\/-]*\)"\{0,1\}[[:space:]]*$/\1/p' "$f" | head -n 1)
    echo "${d:-/var/lib/pelican/backups}"
}
sp_b_path() {
    case "$1" in
        fdroid) echo "${SP_P_FDROID:-${WEB_DIR:-/var/www/ghostnode}/fdroid}" ;;
        mastodon-medien) echo "${SP_P_MASTODON:-${MSTDN_DATA:-/var/lib/ghostnode-mastodon}/system}" ;;
        pelican-backups) echo "${SP_P_PELICAN:-$(sp_wings_backup_dir)}" ;;
        *) return 1 ;;
    esac
}
sp_path_ok() {   # nur einfache, absolute Pfade; nie Datenbanken, Mail, Backups, System
    local p=${1:-}
    [[ "$p" =~ ^/[A-Za-z0-9._/-]{1,250}$ ]] && [[ "/$p/" != *"/../"* && "/$p/" != *"/./"* && "$p" != */ && "$p" != *//* ]] || { sp_err "Pfad ungültig: „$p“"; return 1; }
    case "$p/" in
        /|/etc/*|/root/*|/boot/*|/usr/*|/bin/*|/sbin/*|/lib*|/proc/*|/sys/*|/dev/*|/run/*|/var/lib/mysql/*|/var/lib/postgresql/*|/var/backups/*|/var/vmail/*|/var/mail/*|"${SP_MNT%/}/"*)
            sp_err "Pfad „$p“ darf nie ausgelagert werden (System, Datenbank, Mail oder Backups)."; return 1 ;;
    esac
    case "$p" in *mysql*|*mariadb*|*postgres*|*/vmail*|*/backups/ghostnode*) sp_err "Pfad „$p“ darf nie ausgelagert werden."; return 1 ;; esac
    return 0
}
sp_load() {   # Einstellungen lesen – nur bekannte Schlüssel, nie ausgeführt
    SP_ON=0; SP_HOST=; SP_USER=; SP_PORT=23; SP_PFAD=ghostnode-speicher; SP_CACHE_MODE=writes; SP_CACHE_MAX=10G; SP_ID=; SP_MBPS=20
    [ -r "$SP_CONF" ] || return 0
    local line re="^(SP_[A-Z_]+)='([^']*)'\$"
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ $re ]] || continue
        case " ${SP_CONF_VARS[*]} " in *" ${BASH_REMATCH[1]} "*) printf -v "${BASH_REMATCH[1]}" '%s' "${BASH_REMATCH[2]}" ;; esac
    done < "$SP_CONF"
    return 0
}
sp_save() { install -d -m 700 "$SP_DIR" && save_kv "$SP_CONF" "${SP_CONF_VARS[@]}" && chmod 600 "$SP_CONF"; }
sp_configured() { [ -f "$SP_CONF" ] && [ -s "$SP_RCONF" ]; }
sp_b_load() {   # sp_b_load NAME → SP_B_* (Zustand eines ausgelagerten Bereichs)
    SP_B_PATH=; SP_B_UID=0; SP_B_GID=0; SP_B_MODE=755; SP_B_SINCE=0; SP_B_SIZE=0
    local f="$SP_B_D/$1.conf" line re="^(SP_B_[A-Z_]+)='([^']*)'\$"
    [ -f "$f" ] || return 1
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ $re ]] || continue
        case " ${SP_B_VARS[*]} " in *" ${BASH_REMATCH[1]} "*) printf -v "${BASH_REMATCH[1]}" '%s' "${BASH_REMATCH[2]}" ;; esac
    done < "$f"
    [[ "$SP_B_UID" =~ ^[0-9]{1,10}$ && "$SP_B_GID" =~ ^[0-9]{1,10}$ && "$SP_B_MODE" =~ ^[0-7]{3,4}$ ]] || { sp_err "Zustand von „$1“ ist beschädigt ($f)."; return 1; }
    sp_path_ok "$SP_B_PATH"
}
sp_b_save() { install -d -m 700 "$SP_B_D" && save_kv "$SP_B_D/$1.conf" "${SP_B_VARS[@]}" && chmod 600 "$SP_B_D/$1.conf"; }
sp_b_active() { [ -f "$SP_B_D/$1.conf" ]; }
sp_active_names() { local n; while IFS= read -r n; do sp_b_active "$n" && echo "$n"; done < <(sp_names); return 0; }
sp_b_installed() { local p; p=$(sp_b_path "$1") && [ -d "$p" ] && [ ! -L "$p" ]; }
sp_rc() { "$SP_BIN" --config "$SP_RCONF" "$@"; }
sp_rroot() { printf '%s:%s' "$SP_REMOTE" "$SP_PFAD"; }
sp_rpath() { printf '%s:%s/bereiche/%s' "$SP_REMOTE" "$SP_PFAD" "$1"; }
sp_unit_of() { echo "$SP_UNIT-$1"; }
sp_mounted() { mountpoint -q -- "$1" 2>/dev/null; }
sp_main_ok() {   # Box eingehängt UND es ist unsere (Kennung in .ghostnode-speicher-id)?
    sp_mounted "$SP_MNT" || return 1
    local id; id=$(head -c 64 "$SP_MNT/.ghostnode-speicher-id" 2>/dev/null || true)
    [ -n "$SP_ID" ] && [ "$id" = "$SP_ID" ]
}
sp_b_ok() {   # Bereich eingehängt (rclone, nicht nur der leere Ordner)?
    local p; p=$(sp_b_path "$1") || return 1
    sp_mounted "$p" && [ "$(findmnt -n -o FSTYPE -M "$p" 2>/dev/null | head -n 1)" = fuse.rclone ]
}
sp_host_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] && [[ "$1" != *..* ]]; }
sp_user_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$ ]]; }
sp_port_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,4}$ ]] && [ "$1" -le 65535 ]; }
sp_pfad_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9_][A-Za-z0-9_./-]{0,119}$ ]] && [[ "/$1/" != *"/../"* && "/$1/" != *"/./"* && "$1" != */ && "$1" != *//* ]]; }
sp_valid() {
    sp_host_ok "$SP_HOST" || { sp_err "Host ungültig: „$SP_HOST“ (z. B. u123456-sub2.your-storagebox.de)"; return 1; }
    sp_user_ok "$SP_USER" || { sp_err "Benutzer ungültig: „$SP_USER“ (z. B. u123456-sub2)"; return 1; }
    sp_port_ok "$SP_PORT" || { sp_err "Port ungültig: „$SP_PORT“"; return 1; }
    sp_pfad_ok "$SP_PFAD" || { sp_err "Ordner ungültig: „$SP_PFAD“"; return 1; }
    [[ "$SP_CACHE_MODE" =~ ^(writes|full)$ ]] || { sp_err "Cache ungültig: „$SP_CACHE_MODE“ (writes oder full)"; return 1; }
    [[ "$SP_CACHE_MAX" =~ ^[1-9][0-9]{0,4}[MG]$ ]] || { sp_err "Cache-Größe ungültig: „$SP_CACHE_MAX“ (z. B. 10G)"; return 1; }
    [[ "$SP_MBPS" =~ ^[1-9][0-9]{0,4}$ ]] || SP_MBPS=20
    return 0
}
sp_size() { if [[ "${1:-}" =~ ^[0-9]+$ ]]; then numfmt --to=iec --suffix=B "$1" 2>/dev/null || echo "$1 B"; else echo "–"; fi; }
sp_du() { local s; s=$(du -sb -- "$1" 2>/dev/null | awk 'NR==1{print $1}'); [[ "$s" =~ ^[0-9]+$ ]] && echo "$s" || echo 0; }
sp_local_free() { local s; s=$(df -B1 --output=avail -- "$1" 2>/dev/null | awk 'NR==2{print $1}'); [[ "$s" =~ ^[0-9]+$ ]] && echo "$s" || echo; }
sp_box_space() {   # → SP_TOTAL SP_USED SP_FREE (Bytes, leer = unbekannt): erst df auf der eingehängten Box, sonst „rclone about“
    SP_TOTAL=; SP_USED=; SP_FREE=
    local t u a j
    if sp_mounted "$SP_MNT"; then
        read -r t u a < <(df -B1 --output=size,used,avail -- "$SP_MNT" 2>/dev/null | awk 'NR==2{print $1, $2, $3}') || true
        # rclone meldet ohne Angaben der Gegenseite 1 PiB – das zählt nicht
        if [[ "${t:-}" =~ ^[0-9]+$ ]] && [ "$t" -gt 0 ] && [ "$t" -lt 1125899906842624 ]; then SP_TOTAL=$t; SP_USED=$u; SP_FREE=$a; return 0; fi
    fi
    [ -s "$SP_RCONF" ] && [ -x "$SP_BIN" ] || return 0
    j=$(sp_rc about --json "$(sp_rroot)" 2>/dev/null | tr -d ' \n' || true)
    [[ "$j" =~ \"total\":([0-9]+) ]] && SP_TOTAL=${BASH_REMATCH[1]}
    [[ "$j" =~ \"used\":([0-9]+) ]] && SP_USED=${BASH_REMATCH[1]}
    [[ "$j" =~ \"free\":([0-9]+) ]] && SP_FREE=${BASH_REMATCH[1]}
    return 0
}
sp_eta() {   # sp_eta BYTES → „ca. N min“ bei SP_MBPS MiB/s
    local b=${1:-0} s; s=$(( b / (${SP_MBPS:-20} * 1048576) + 1 ))
    if [ "$s" -lt 120 ]; then echo "ca. $s s"; elif [ "$s" -lt 7200 ]; then echo "ca. $(( s / 60 )) min"; else echo "ca. $(( s / 3600 )) h $(( s % 3600 / 60 )) min"; fi
}

# ---- Trennung von den Backups: dieselbe Box + derselbe Zugang (oder Hauptkonto über Sub-Account-Backups) → abgelehnt
sp_box_of() {   # sp_box_of HOST USER → Kennung der Box (uNNNNN bei Hetzner, sonst Host in Kleinbuchstaben)
    local h=${1,,} u=${2,,}
    if [[ "$h" =~ ^(u[0-9]+)(-sub[0-9]+)?\.your-(storagebox|backup)\.de$ ]]; then echo "${BASH_REMATCH[1]}"
    elif [[ "$u" =~ ^(u[0-9]+)(-sub[0-9]+)?$ ]] && [[ "$h" == *.your-storagebox.de || "$h" == *.your-backup.de ]]; then echo "${BASH_REMATCH[1]}"
    else echo "${h%%:*}"; fi
}
sp_backup_targets() {   # SFTP-Backup-Ziele → „Name|Host|Benutzer|Ordner“ (liest nur Einstellungen und type/host/user aus rclone.conf)
    local f n line re="^(CLOUD_[A-Z_]+)='([^']*)'\$" rem host user dir typ sec
    for f in "$SP_CLOUD_D"/*.conf; do
        [ -f "$f" ] || continue
        n=${f##*/}; n=${n%.conf}; rem=; host=; user=; dir=; typ=
        while IFS= read -r line || [ -n "$line" ]; do
            [[ "$line" =~ $re ]] || continue
            case "${BASH_REMATCH[1]}" in CLOUD_REMOTE) rem=${BASH_REMATCH[2]} ;; CLOUD_HOST) host=${BASH_REMATCH[2]} ;; CLOUD_USER) user=${BASH_REMATCH[2]} ;; CLOUD_DIR) dir=${BASH_REMATCH[2]} ;; CLOUD_TYPE) typ=${BASH_REMATCH[2]} ;; esac
        done < "$f"
        if [ -n "$rem" ] && [ -r "$SP_CLOUD_RCONF" ] && { [ -z "$host" ] || [ -z "$user" ]; }; then
            sec=$(awk -v n="[$rem]" '$0==n{f=1; next} /^\[/{f=0} f && /^[[:space:]]*(type|host|user)[[:space:]]*=/' "$SP_CLOUD_RCONF" 2>/dev/null || true)
            [ -n "$typ" ] || typ=$(sed -n 's/^[[:space:]]*type[[:space:]]*=[[:space:]]*\([a-z0-9]*\).*/\1/p' <<<"$sec" | head -n 1)
            [ -n "$host" ] || host=$(sed -n 's/^[[:space:]]*host[[:space:]]*=[[:space:]]*\([A-Za-z0-9.:-]*\).*/\1/p' <<<"$sec" | head -n 1)
            [ -n "$user" ] || user=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([A-Za-z0-9._-]*\).*/\1/p' <<<"$sec" | head -n 1)
        fi
        [ -n "$host" ] && { [ -z "$typ" ] || [ "$typ" = sftp ]; } && printf '%s|%s|%s|%s\n' "$n" "$host" "$user" "$dir"
    done
    return 0
}
sp_conflict() {   # sp_conflict HOST USER → 0 = getrennt; 1 = abgelehnt (Grund auf stderr)
    local box u n h bu d bbox rc=0
    box=$(sp_box_of "$1" "$2"); u=${2,,}
    while IFS='|' read -r n h bu d; do
        [ -n "$n" ] || continue
        bbox=$(sp_box_of "$h" "$bu"); bu=${bu,,}
        [ "$bbox" = "$box" ] || continue
        if [ "$bu" = "$u" ]; then
            sp_err "Abgelehnt: Backup-Ziel „$n“ nutzt denselben Zugang ($bu@$h) – Zusatzspeicher und Backups dürfen nie am selben Zugang hängen."
            sp_err "Lege in der Hetzner Console einen eigenen Sub-Account an (z. B. ${box}-sub2) und nimm den hier."; rc=1
        elif [[ "$u" =~ ^u[0-9]+$ ]] && [[ "$bu" == "$u"-sub* ]]; then
            sp_err "Abgelehnt: $u ist das Hauptkonto der Box – es sieht auch den Ordner des Backup-Ziels „$n“ ($bu). Bitte einen eigenen Sub-Account nehmen."; rc=1
        elif [[ "$bu" =~ ^u[0-9]+$ ]]; then
            sp_say "⚠ Backup-Ziel „$n“ nutzt das Hauptkonto $bu derselben Box – der Sub-Account $u sieht nur seinen eigenen Ordner (ok)."
        fi
    done < <(sp_backup_targets)
    return $rc
}

# ---- Dateien, die das Script schreibt (Text auf stdout – so prüfbar)
sp_mount_flags() {   # sp_mount_flags CACHE-NAME → gemeinsame Optionen von rclone mount
    printf -- '--config %s --vfs-cache-mode %s --cache-dir %s/%s --dir-cache-time 30s --links --log-level NOTICE' "$SP_RCONF" "$SP_CACHE_MODE" "$SP_CACHE_D" "$1"
    [ "$SP_CACHE_MODE" = full ] && printf -- ' --vfs-cache-max-size %s' "$SP_CACHE_MAX"
    return 0
}
sp_main_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh (Block gn-speicher) – ganze Storage Box, nur root (Platz, Prüfung, Umzüge laufen über rclone copy)
[Unit]
Description=GhostNode Zusatzspeicher (Storage Box unter $SP_MNT)
Wants=network-online.target
After=network-online.target
StartLimitIntervalSec=600
StartLimitBurst=5

[Service]
Type=notify
ExecStartPre=-/bin/umount -l $SP_MNT
ExecStart=$SP_BIN mount $(sp_rroot) $SP_MNT $(sp_mount_flags _box) --umask 077
ExecStopPost=-/bin/umount -l $SP_MNT
Restart=on-failure
RestartSec=20
TimeoutStartSec=120
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
EOF
}
sp_umask_of() {   # Rechte des Ordners → umask für rclone (z. B. 755 → 022, 750 → 027, 700 → 077)
    local m=${1: -3} o g u
    u=${m:0:1}; g=${m:1:1}; o=${m:2:1}
    printf '0%d%d%d' $(( 7 - (u & 7) )) $(( 7 - (g & 7) )) $(( 7 - (o & 7) ))
}
sp_b_unit_text() {   # sp_b_unit_text NAME (SP_B_* geladen)
    cat <<EOF
# erzeugt von ghostnode-root.sh (Block gn-speicher) – Bereich „$1“ auf der Storage Box, eingehängt am Original-Pfad.
# Ohne diesen Dienst ist $SP_B_PATH ein leerer, unveränderlicher Ordner (chattr +i): niemand schreibt dann versehentlich lokal hinein.
[Unit]
Description=GhostNode Zusatzspeicher – Bereich $1 ($SP_B_PATH)
Wants=network-online.target
After=network-online.target $SP_UNIT.service
StartLimitIntervalSec=600
StartLimitBurst=5

[Service]
Type=notify
ExecStartPre=-/bin/umount -l $SP_B_PATH
ExecStart=$SP_BIN mount $(sp_rpath "$1") $SP_B_PATH $(sp_mount_flags "$1") --allow-other --default-permissions --uid $SP_B_UID --gid $SP_B_GID --umask $(sp_umask_of "$SP_B_MODE")
ExecStopPost=-/bin/umount -l $SP_B_PATH
Restart=on-failure
RestartSec=20
TimeoutStartSec=120
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
EOF
}
sp_dropin_text() {   # Dienst startet erst nach dem Bereich (fehlt er, läuft der Dienst trotzdem – schreiben kann er dann nicht)
    printf '# erzeugt von ghostnode-root.sh (Block gn-speicher)\n[Unit]\nWants=%s.service\nAfter=%s.service\n' "$(sp_unit_of "$1")" "$(sp_unit_of "$1")"
}
sp_hook_text() {   # backup.d/speicher.sh – nur eine Liste (Inhalte der Bereiche sind nicht im Backup)
    printf '%s\n' '# erzeugt von ghostnode-root.sh (Block gn-speicher): Liste der ausgelagerten Bereiche ins Backup (Inhalte liegen nur auf der Storage Box)' \
        "{ echo \"Zusatzspeicher – ausgelagerte Bereiche (Stand \$(date '+%F %T')):\"; for f in $SP_B_D/*.conf; do [ -f \"\$f\" ] && echo \"\${f##*/}: \$(grep -h '^SP_B_PATH=' \"\$f\")\"; done; } > \"\$W/zusatzspeicher-bereiche.txt\" 2>/dev/null || true"
}
sp_write_file() {   # sp_write_file ZIEL MODUS → Inhalt von stdin, atomar
    local tmp; tmp=$(mktemp "$1.XXXXXX") || return 1
    cat > "$tmp" && chmod "$2" "$tmp" && mv -f "$tmp" "$1" || { rm -f "$tmp"; return 1; }
}
sp_rconf_text() {
    printf '[%s]\ntype = sftp\nhost = %s\nuser = %s\nport = %s\nkey_file = %s\nknown_hosts_file = %s\n' "$SP_REMOTE" "$SP_HOST" "$SP_USER" "$SP_PORT" "$SP_KEY" "$SP_KH"
}
sp_systemctl() { systemctl "$@"; }

# ---- Auftrags-Stand (für die Zentrale, auch bei Läufen im Hintergrund)
sp_job() {   # sp_job ZUSTAND TEXT
    local msg; msg=$(printf '%s' "${2:-}" | tr -d '\000-\037\177"\\' | cut -c1-200)
    mkdir -p "$(dirname "$SP_JOB")" && printf 'time=%s\nstate=%s\nmsg=%s\n' "$(date +%s)" "$1" "$msg" > "$SP_JOB.tmp" && mv -f "$SP_JOB.tmp" "$SP_JOB" || true
}
sp_lock() {   # nur ein verändernder Lauf zur Zeit
    mkdir -p "$(dirname "$SP_LOCK")" 2>/dev/null || true
    exec 9>"$SP_LOCK" || { sp_err "Sperrdatei $SP_LOCK nicht schreibbar."; return 1; }
    flock -n 9 || { sp_err "Es läuft schon ein Zusatzspeicher-Auftrag – bitte warten (ghostnode speicher status)."; return 1; }
}

# ---- Status als JSON (Agent → status.json → Zentrale; ohne Geheimnisse)
sp_json_str() { printf '"%s"' "$(printf '%s' "${1:-}" | tr -d '\000-\037\177"\\' | cut -c1-200)"; }
sp_json_num() { [[ "${1:-}" =~ ^[0-9]{1,18}$ ]] && printf '%s' "$1" || printf 'null'; }
sp_status_write() {
    local n p first=1 inst act mnt size since jt= js= jm= k v
    sp_load
    [ -f "$SP_CONF" ] || { mkdir -p "$(dirname "$SP_STATUS")"; printf '{"configured":false,"time":%s}\n' "$(date +%s)" > "$SP_STATUS.tmp" && mv -f "$SP_STATUS.tmp" "$SP_STATUS"; return 0; }
    sp_box_space
    if [ -r "$SP_JOB" ]; then while IFS='=' read -r k v; do case "$k" in time) jt=$v ;; state) js=$v ;; msg) jm=$v ;; esac; done < "$SP_JOB"; fi
    mkdir -p "$(dirname "$SP_STATUS")"
    {
        printf '{"configured":true,"time":%s,"on":%s,"host":%s,"user":%s,"port":%s,"dir":%s,"cache":%s,' "$(date +%s)" "$([ "$SP_ON" = 1 ] && echo true || echo false)" \
            "$(sp_json_str "$SP_HOST")" "$(sp_json_str "$SP_USER")" "$(sp_json_num "$SP_PORT")" "$(sp_json_str "$SP_PFAD")" "$(sp_json_str "$SP_CACHE_MODE")"
        printf '"mounted":%s,"total":%s,"used":%s,"free":%s,"warn_pct":%s,"bereiche":[' "$(sp_main_ok && echo true || echo false)" \
            "$(sp_json_num "$SP_TOTAL")" "$(sp_json_num "$SP_USED")" "$(sp_json_num "$SP_FREE")" "$SP_QUOTA_WARN"
        while IFS= read -r n; do
            p=$(sp_b_path "$n" || true); inst=false; act=false; mnt=false; size=; since=
            sp_b_installed "$n" && inst=true
            if sp_b_active "$n" && sp_b_load "$n" 2>/dev/null; then act=true; inst=true; size=$SP_B_SIZE; since=$SP_B_SINCE; sp_b_ok "$n" && mnt=true; fi
            [ "$first" = 1 ] || printf ','; first=0
            printf '{"name":%s,"label":%s,"path":%s,"installed":%s,"active":%s,"mounted":%s,"size":%s,"since":%s}' "$(sp_json_str "$n")" "$(sp_json_str "$(sp_b_field "$n" 2)")" \
                "$(sp_json_str "$p")" "$inst" "$act" "$mnt" "$(sp_json_num "$size")" "$(sp_json_num "$since")"
        done < <(sp_names)
        printf '],"job":{"time":%s,"state":%s,"msg":%s}}\n' "$(sp_json_num "$jt")" "$(sp_json_str "$js")" "$(sp_json_str "$jm")"
    } > "$SP_STATUS.tmp" && chmod 600 "$SP_STATUS.tmp" && mv -f "$SP_STATUS.tmp" "$SP_STATUS"
}

# ---- Einrichten, Test, an/aus, entfernen
sp_ready() {
    sp_load
    sp_configured || { sp_err "Zusatzspeicher ist nicht eingerichtet – zuerst: ghostnode speicher einrichten --host=… --user=…"; return 1; }
    sp_valid || return 1
    [ -x "$SP_BIN" ] || { sp_err "rclone fehlt ($SP_BIN) – ghostnode update"; return 1; }
    return 0
}
sp_setup() {   # ghostnode speicher einrichten [--host= --user= --port=23 --pfad= --cache=writes|full --cache-max=10G]
    sp_load
    local new=0 r scan fp
    [ -f "$SP_CONF" ] || new=1
    SP_HOST=${SO_HOST:-$SP_HOST}; SP_USER=${SO_USER:-$SP_USER}; SP_PORT=${SO_PORT:-${SP_PORT:-23}}
    SP_PFAD=${SO_PFAD:-$SP_PFAD}; SP_PFAD=${SP_PFAD#/}; SP_CACHE_MODE=${SO_CACHE:-$SP_CACHE_MODE}; SP_CACHE_MAX=${SO_CACHE_MAX:-$SP_CACHE_MAX}
    if [ -t 0 ] && [ "${YES:-0}" != 1 ]; then
        [ -n "$SP_HOST" ] || { read -r -p "  Host der Storage Box (z. B. u123456-sub2.your-storagebox.de): " r; SP_HOST=$r; }
        [ -n "$SP_USER" ] || { read -r -p "  Benutzer (eigener Sub-Account, z. B. u123456-sub2): " r; SP_USER=$r; }
    fi
    sp_valid || die "Eingabe ungültig – nichts verändert."
    sp_conflict "$SP_HOST" "$SP_USER" || die "Zusatzspeicher NICHT eingerichtet – nichts verändert."
    if [ -n "$(sp_active_names)" ] && [ "$new" = 0 ]; then
        local oh ou op; oh=$(sed -n "s/^SP_HOST='\(.*\)'\$/\1/p" "$SP_CONF"); ou=$(sed -n "s/^SP_USER='\(.*\)'\$/\1/p" "$SP_CONF"); op=$(sed -n "s/^SP_PFAD='\(.*\)'\$/\1/p" "$SP_CONF")
        [ "$oh|$ou|$op" = "$SP_HOST|$SP_USER|$SP_PFAD" ] || die "Es sind Bereiche ausgelagert ($(sp_active_names | tr '\n' ' ')) – Host/Benutzer/Ordner erst ändern, wenn alle zurückgeholt sind (ghostnode speicher bereich aus alle)."
    fi
    step "Zusatzspeicher einrichten – $SP_USER@$SP_HOST:$SP_PORT, Ordner $SP_PFAD"
    if [ ! -x "$SP_BIN" ]; then
        { declare -F cloud_rclone_install >/dev/null && ( cloud_rclone_install ); } || die "rclone ließ sich nicht installieren – nichts verändert."
    fi
    if ! command -v fusermount3 >/dev/null 2>&1 && ! command -v fusermount >/dev/null 2>&1; then
        { declare -F install_quiet >/dev/null && install_quiet fuse3; } || die "Paket fuse3 fehlt (apt-get install fuse3) – nichts verändert."
    fi
    install -d -m 700 "$SP_DIR" "$SP_B_D"; chown root:root "$SP_DIR" 2>/dev/null || true
    [ -L "$SP_KEY" ] || [ -L "$SP_KEY.pub" ] || [ -L "$SP_KH" ] || [ -L "$SP_RCONF" ] && die "Schlüssel-/Zugangsdatei ist ein Link – abgebrochen."
    scan=$(ssh-keyscan -T 10 -p "$SP_PORT" -t ed25519,ecdsa,rsa "$SP_HOST" 2>/dev/null | grep -E "^(\[${SP_HOST//./\\.}\]:$SP_PORT|${SP_HOST//./\\.}) (ssh-ed25519|ecdsa-sha2-nistp[0-9]+|ssh-rsa) [A-Za-z0-9+/=]+\$" || true)
    [ -n "$scan" ] || die "Host-Schlüssel von $SP_HOST:$SP_PORT nicht abrufbar (Host/Port, „Externe Erreichbarkeit“ und SSH-Unterstützung prüfen) – nichts verändert."
    printf '%s\n' "$scan" | sp_write_file "$SP_KH" 600 || die "known_hosts ließ sich nicht schreiben."
    fp=$(ssh-keygen -lf "$SP_KH" 2>/dev/null | awk '{print $2, $NF}' | tr '\n' ' ' || true)
    ok "Host-Schlüssel gespeichert: ${fp:-?} – bitte mit der Hetzner Console vergleichen"
    if [ ! -s "$SP_KEY" ]; then
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-speicher@$(hostname -s 2>/dev/null || echo server)" -f "$SP_KEY" </dev/null >/dev/null ) || die "SSH-Schlüssel ließ sich nicht erzeugen."
        ok "Eigener SSH-Schlüssel erzeugt ($SP_KEY, nur root)"
    fi
    chmod 600 "$SP_KEY"; chmod 644 "$SP_KEY.pub"
    sp_rconf_text | sp_write_file "$SP_RCONF" 600 || die "rclone.conf ließ sich nicht schreiben."
    [ -n "$SP_ID" ] || SP_ID=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
    [ "$new" = 1 ] && SP_ON=0
    sp_save || die "Einstellungen ließen sich nicht speichern ($SP_CONF)."
    install -d -m 0750 "$(dirname "$SP_HOOK")" 2>/dev/null && sp_hook_text | sp_write_file "$SP_HOOK" 640 || warn "Backup-Liste ($SP_HOOK) ließ sich nicht schreiben."
    sp_status_write || true
    ok "Gespeichert: $SP_USER@$SP_HOST:$SP_PORT · Ordner $SP_PFAD · Cache $SP_CACHE_MODE$([ "$SP_CACHE_MODE" = full ] && echo " (höchstens $SP_CACHE_MAX)")"
    echo "  Öffentlicher Schlüssel (in der Storage Box eintragen):"
    echo "    $(cat "$SP_KEY.pub")"
    echo "  Hetzner Console → Storage Box → Sub-account $SP_USER: „SSH-Unterstützung“ + „Externe Erreichbarkeit“ an, Schlüssel unter"
    echo "  „SSH-Schlüssel“ hinzufügen (oder per SFTP in .ssh/authorized_keys). Danach: ghostnode speicher test, dann: ghostnode speicher an"
    return 0
}
sp_test() {   # Verbindung, Schreiben/Lesen/Löschen, Platz – legt beim ersten Mal die Kennung der Box an
    sp_ready || return 1
    local w name rc=0 id
    w=$(mktemp -d); name=".ghostnode-test-$(date +%s)-$RANDOM"
    echo "Verbindungstest Zusatzspeicher → $SP_USER@$SP_HOST:$SP_PORT ($(sp_rroot))"
    sp_rc mkdir "$(sp_rroot)" >/dev/null 2>"$w/err" || { sp_err "Ordner nicht anlegbar: $(tail -n 2 "$w/err" | sp_mask | tr '\n' ' ' | cut -c1-200)"; rm -rf "$w"; return 1; }
    printf 'GhostNode Zusatzspeicher %s\n' "$(date -u +%FT%TZ)" > "$w/t"
    if ! sp_rc copyto "$w/t" "$(sp_rroot)/$name" >/dev/null 2>"$w/err"; then sp_err "Schreiben fehlgeschlagen: $(tail -n 2 "$w/err" | sp_mask | tr '\n' ' ' | cut -c1-200)"; rc=1
    elif ! sp_rc cat "$(sp_rroot)/$name" > "$w/b" 2>/dev/null || ! cmp -s "$w/t" "$w/b"; then sp_err "Zurücklesen fehlgeschlagen oder Inhalt anders."; rc=1
    else sp_say "✔ schreiben und zurücklesen ok"; fi
    sp_rc deletefile "$(sp_rroot)/$name" >/dev/null 2>&1 || { [ "$rc" = 0 ] && { sp_err "Testdatei ließ sich nicht löschen."; rc=1; }; }
    if [ "$rc" = 0 ]; then
        id=$(sp_rc cat "$(sp_rroot)/.ghostnode-speicher-id" 2>/dev/null | head -c 64 || true)
        if [ -z "$id" ]; then
            printf '%s' "$SP_ID" > "$w/id"
            sp_rc copyto "$w/id" "$(sp_rroot)/.ghostnode-speicher-id" >/dev/null 2>&1 && sp_say "✔ Kennung der Box angelegt" || { sp_err "Kennung ließ sich nicht anlegen."; rc=1; }
        elif [ "$id" != "$SP_ID" ]; then
            if [ "$SO_TAKE" = 1 ]; then printf '%s' "$id" > "$w/id"; SP_ID=$id; sp_save; sp_say "✔ Kennung der Box übernommen (--uebernehmen)"
            else sp_err "In $(sp_rroot) liegt der Zusatzspeicher eines anderen Servers (andere Kennung). Anderen Ordner wählen (--pfad=) oder bewusst: ghostnode speicher test --uebernehmen"; rc=1; fi
        fi
    fi
    rm -rf "$w"
    sp_box_space
    [ -n "$SP_TOTAL" ] && sp_say "Platz: $(sp_size "$SP_USED") belegt von $(sp_size "$SP_TOTAL") · frei $(sp_size "$SP_FREE")"
    [ "$rc" = 0 ] && [ "$SP_ON" != 1 ] && sp_say "Einschalten (einhängen unter $SP_MNT): ghostnode speicher an"
    sp_status_write || true
    return $rc
}
sp_on() {   # ganze Box einhängen (Dienst ghostnode-speicher)
    sp_ready || return 1
    local id
    id=$(sp_rc cat "$(sp_rroot)/.ghostnode-speicher-id" 2>/dev/null | head -c 64 || true)
    [ -n "$id" ] && [ "$id" = "$SP_ID" ] || { sp_err "Box noch nicht geprüft oder fremde Kennung – zuerst: ghostnode speicher test"; return 1; }
    install -d -m 700 "$SP_MNT" "$SP_CACHE_D"
    sp_main_unit_text | sp_write_file "$SP_UNIT_DIR/$SP_UNIT.service" 644 || { sp_err "Dienst-Datei ließ sich nicht schreiben."; return 1; }
    sp_systemctl daemon-reload || true
    sp_systemctl enable --now "$SP_UNIT.service" >/dev/null 2>&1 || sp_systemctl restart "$SP_UNIT.service" || { sp_err "Einhängen fehlgeschlagen – journalctl -u $SP_UNIT"; return 1; }
    sp_main_ok || { sp_err "Box ist nicht (richtig) eingehängt unter $SP_MNT – journalctl -u $SP_UNIT"; return 1; }
    SP_ON=1; sp_save
    ok "Zusatzspeicher eingehängt: $SP_MNT ($(sp_rroot))"
    sp_status_write || true
    echo "  Bereiche auslagern: ghostnode speicher bereich liste · ghostnode speicher bereich an NAME|alle"
}
sp_off() {   # aushängen; Daten bleiben auf der Box, Einstellungen bleiben
    sp_load
    [ -f "$SP_CONF" ] || { echo "  Zusatzspeicher ist nicht eingerichtet."; return 0; }
    local act n; act=$(sp_active_names)
    if [ -n "$act" ] && [ "$SO_TROTZDEM" != 1 ]; then
        sp_err "Ausgelagert sind: $(tr '\n' ' ' <<<"$act")– erst zurückholen (ghostnode speicher bereich aus alle)."
        sp_err "Mit --trotzdem werden nur die Einhängepunkte entfernt: diese Ordner sind dann leer und schreibgeschützt (Dienste scheitern beim Schreiben)."
        return 1
    fi
    while IFS= read -r n; do [ -n "$n" ] && { sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; }; done <<<"$act"
    sp_systemctl disable --now "$SP_UNIT.service" >/dev/null 2>&1 || true
    sp_mounted "$SP_MNT" && { umount -l "$SP_MNT" 2>/dev/null || true; }
    SP_ON=0; sp_save
    ok "Zusatzspeicher ausgehängt – Daten auf der Box und Einstellungen bleiben (wieder an: ghostnode speicher an)"
    sp_status_write || true
}
sp_remove() {   # Einstellungen, Schlüssel und Dienst entfernen (nur ohne ausgelagerte Bereiche, nur im Terminal)
    sp_load
    [ -f "$SP_CONF" ] || { echo "  Zusatzspeicher ist nicht eingerichtet."; return 0; }
    [ -z "$(sp_active_names)" ] || die "Es sind noch Bereiche ausgelagert – zuerst: ghostnode speicher bereich aus alle"
    if [ "$SO_JA" != 1 ]; then
        [ -t 0 ] || die "„ghostnode speicher entfernen“ nur im Terminal (Bestätigung) oder mit --ja."
        local a; read -r -p "  Zusatzspeicher entfernen (Dienst, Zugang, SSH-Schlüssel; Daten auf der Box bleiben)? Zum Bestätigen ENTFERNEN eingeben: " a
        [ "$a" = ENTFERNEN ] || { echo "  Abgebrochen – nichts verändert."; return 0; }
    fi
    sp_systemctl disable --now "$SP_UNIT.service" >/dev/null 2>&1 || true
    rm -f "$SP_UNIT_DIR/$SP_UNIT.service"; sp_systemctl daemon-reload || true
    local f st; st=$(date +%Y%m%d-%H%M%S)
    for f in "$SP_KEY" "$SP_RCONF" "$SP_KH"; do [ -f "$f" ] && [ ! -L "$f" ] && { shred -u "$f" 2>/dev/null || rm -f "$f"; }; done
    rm -f "$SP_KEY.pub" "$SP_HOOK"
    mv -f "$SP_CONF" "$SP_CONF.entfernt-$st"
    rm -rf "${SP_CACHE_D:?}"
    ok "Zusatzspeicher entfernt (Einstellungen bleiben als ${SP_CONF##*/}.entfernt-$st). Daten auf der Box bleiben."
    echo "  Tipp: den Schlüssel auch in der Hetzner Console beim Sub-account $SP_USER entfernen."
    sp_status_write || true
}

# ---- Bereiche
sp_svc_active() { sp_systemctl is-active --quiet "$1" 2>/dev/null; }
sp_svc_exists() { [ -f "$SP_UNIT_DIR/$1.service" ] || [ -f "/lib/systemd/system/$1.service" ] || [ -f "/usr/lib/systemd/system/$1.service" ] || sp_svc_active "$1"; }
sp_svcs_stop() {   # sp_svcs_stop NAME → SP_STOPPED (Dienste, die liefen und angehalten wurden)
    local s; SP_STOPPED=()
    for s in $(sp_b_field "$1" 3); do
        if sp_svc_active "$s"; then sp_say "Dienst $s wird angehalten"; sp_systemctl stop "$s" && SP_STOPPED+=("$s") || { sp_err "Dienst $s ließ sich nicht anhalten."; return 1; }; fi
    done
    return 0
}
sp_svcs_start() { local s; for s in ${SP_STOPPED[@]+"${SP_STOPPED[@]}"}; do sp_systemctl start "$s" || sp_err "Dienst $s startet nicht – journalctl -u $s"; done; SP_STOPPED=(); return 0; }
sp_dropins() {   # sp_dropins NAME an|aus
    local s d
    for s in $(sp_b_field "$1" 3); do
        d="$SP_UNIT_DIR/$s.service.d"
        if [ "$2" = an ]; then mkdir -p "$d" && sp_dropin_text "$1" | sp_write_file "$d/ghostnode-speicher-$1.conf" 644 || sp_err "Abhängigkeit für $s ließ sich nicht schreiben."
        else rm -f "$d/ghostnode-speicher-$1.conf"; rmdir "$d" 2>/dev/null || true; fi
    done
    return 0
}
sp_immutable() {   # sp_immutable PFAD an|aus – leerer Ordner unter dem Einhängepunkt: unveränderlich (fail closed)
    if [ "$2" = an ]; then chmod 000 "$1" 2>/dev/null || true; chattr +i "$1" 2>/dev/null || { warn "chattr +i auf $1 nicht möglich (Dateisystem?) – der leere Ordner ist nur per chmod 000 geschützt (root könnte hineinschreiben)."; return 0; }
    else chattr -i "$1" 2>/dev/null || true; fi
    return 0
}
sp_rcopy() {   # sp_rcopy QUELLE ZIEL → rclone copy + check (Größe + Prüfsumme, soweit vorhanden); 0 nur, wenn beides ok
    local out
    sp_job läuft "kopiere ${1##*/} → ${2##*/}"
    if ! out=$(sp_rc copy "$1" "$2" --links --transfers 4 --checkers 8 --retries 3 --low-level-retries 10 --stats 0 2>&1); then
        sp_err "Kopieren fehlgeschlagen: $(printf '%s\n' "$out" | grep -v '^[[:space:]]*$' | tail -n 2 | sp_mask | tr '\n' ' ' | cut -c1-240)"; return 1
    fi
    sp_job läuft "prüfe ${2##*/}"
    if ! out=$(sp_rc check "$1" "$2" --one-way --links --checkers 8 2>&1); then
        sp_err "Prüfung nach dem Kopieren fehlgeschlagen: $(printf '%s\n' "$out" | grep -v '^[[:space:]]*$' | tail -n 2 | sp_mask | tr '\n' ' ' | cut -c1-240)"; return 1
    fi
    return 0
}
sp_count() { find "$1" -xdev \( -type f -o -type l \) 2>/dev/null | wc -l | tr -d ' '; }
sp_b_on() {   # sp_b_on NAME – Bereich auf die Box umziehen
    local n=$1 p size free lfree0 lfree1 st alt nloc nmnt u g m list
    sp_b_known "$n" || { sp_err "Unbekannter Bereich „$n“ (vorhanden: $(sp_names | tr '\n' ' '))"; return 1; }
    p=$(sp_b_path "$n"); sp_path_ok "$p" || return 1
    if sp_b_active "$n"; then sp_say "Bereich „$n“ ist schon ausgelagert."; return 0; fi
    [ -d "$p" ] && [ ! -L "$p" ] || { sp_err "Bereich „$n“ gibt es auf diesem Server nicht ($p fehlt)."; return 1; }
    sp_mounted "$p" && { sp_err "$p ist schon ein Einhängepunkt – nichts verändert."; return 1; }
    sp_main_ok || { sp_err "Zusatzspeicher ist nicht eingehängt – zuerst: ghostnode speicher an"; return 1; }
    size=$(sp_du "$p"); sp_box_space; free=$SP_FREE; lfree0=$(sp_local_free "$(dirname "$p")")
    echo "── Bereich „$n“: $p · $(sp_size "$size") · frei auf der Box: $(sp_size "$free") · $(sp_eta "$size")"
    if [[ "$free" =~ ^[0-9]+$ ]] && [ $(( size + size / 20 )) -gt "$free" ]; then sp_err "Zu wenig Platz auf der Box ($(sp_size "$free") frei, nötig ≈ $(sp_size $(( size + size / 20 ))))."; return 1; fi
    list=$(sp_rc lsf --max-depth 1 "$(sp_rpath "$n")" 2>/dev/null || true)
    [ -z "$list" ] || { sp_err "Auf der Box liegt schon etwas unter $(sp_rpath "$n") – bitte prüfen (z. B. Rest eines abgebrochenen Laufs) und dort aufräumen."; return 1; }
    u=$(stat -c %u "$p"); g=$(stat -c %g "$p"); m=$(stat -c %a "$p")
    sp_svcs_stop "$n" || { sp_svcs_start; return 1; }
    if ! sp_rcopy "$p" "$(sp_rpath "$n")"; then
        sp_rc purge "$(sp_rpath "$n")" >/dev/null 2>&1 || true
        sp_svcs_start; sp_job Fehler "Bereich $n: Kopieren/Prüfen fehlgeschlagen – lokal unverändert"
        sp_err "Bereich „$n“ NICHT ausgelagert – lokal ist alles unverändert, die Teilkopie auf der Box ist wieder weg."; return 1
    fi
    nloc=$(sp_count "$p")
    st=$(date +%Y%m%d-%H%M%S); alt="$p.vor-speicher-$st"
    SP_B_PATH=$p; SP_B_UID=$u; SP_B_GID=$g; SP_B_MODE=$m; SP_B_SINCE=$(date +%s); SP_B_SIZE=$size
    sp_switch_back() {   # Umschalten rückgängig: Einhängen weg, lokaler Ordner zurück, Kopie auf der Box weg
        sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
        sp_mounted "$p" && { umount -l "$p" 2>/dev/null || true; }
        rm -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service"; sp_systemctl daemon-reload || true
        if [ -d "$alt" ]; then sp_immutable "$p" aus; rmdir "$p" 2>/dev/null || true; mv -T "$alt" "$p" || sp_err "ACHTUNG: lokale Daten liegen noch in $alt – bitte von Hand zurückbenennen."; fi
        rm -f "$SP_B_D/$n.conf"
        sp_rc purge "$(sp_rpath "$n")" >/dev/null 2>&1 || true
        sp_svcs_start; sp_job Fehler "Bereich $n: Umschalten fehlgeschlagen – zurückgerollt"
    }
    mv -T "$p" "$alt" || { sp_err "Umbenennen fehlgeschlagen – nichts umgeschaltet."; sp_rc purge "$(sp_rpath "$n")" >/dev/null 2>&1 || true; sp_svcs_start; return 1; }
    if ! install -d -m 000 -o "$u" -g "$g" "$p"; then sp_err "Leerer Ordner $p ließ sich nicht anlegen."; sp_switch_back; return 1; fi
    sp_immutable "$p" an
    install -d -m 700 "$SP_CACHE_D"
    sp_b_unit_text "$n" | sp_write_file "$SP_UNIT_DIR/$(sp_unit_of "$n").service" 644 || { sp_err "Dienst-Datei ließ sich nicht schreiben."; sp_switch_back; return 1; }
    sp_systemctl daemon-reload || true
    if ! sp_systemctl enable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || ! sp_b_ok "$n"; then
        sp_err "Bereich ließ sich nicht einhängen – zurückgerollt (journalctl -u $(sp_unit_of "$n"))."; sp_switch_back; return 1
    fi
    nmnt=$(sp_count "$p")
    if [ "$nmnt" != "$nloc" ]; then sp_err "Dateizahl über den Mount ($nmnt) ≠ lokal ($nloc) – zurückgerollt."; sp_switch_back; return 1; fi
    sp_b_save "$n" || { sp_err "Zustand ließ sich nicht speichern."; sp_switch_back; return 1; }
    sp_dropins "$n" an; sp_systemctl daemon-reload || true
    sp_svcs_start
    if [ "$SO_KEEP" = 1 ]; then sp_say "Lokale Kopie bleibt (--lokal-behalten): $alt"
    else [[ "$alt" == "$p".vor-speicher-* ]] && rm -rf -- "$alt"; fi
    lfree1=$(sp_local_free "$(dirname "$p")")
    ok "Bereich „$n“ ausgelagert: $nloc Dateien, $(sp_size "$size") → $(sp_rpath "$n") · lokal frei vorher $(sp_size "$lfree0"), jetzt $(sp_size "$lfree1")"
    sp_job ok "Bereich $n ausgelagert"
    return 0
}
sp_b_off() {   # sp_b_off NAME – Bereich zurück auf die lokale Platte
    local n=$1 p rsize lfree st new j out rem
    sp_b_known "$n" || { sp_err "Unbekannter Bereich „$n“"; return 1; }
    sp_b_active "$n" || { sp_say "Bereich „$n“ ist nicht ausgelagert."; return 0; }
    sp_b_load "$n" || return 1
    p=$SP_B_PATH
    if ! sp_b_ok "$n"; then sp_systemctl restart "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; fi
    sp_b_ok "$n" || { sp_err "Bereich „$n“ ist nicht erreichbar – zuerst den Zusatzspeicher reparieren (ghostnode speicher status)."; return 1; }
    rsize=$(sp_du "$p")   # über den Mount (zählt auch Änderungen, die nur im VFS-Cache liegen)
    if [ "$rsize" = 0 ]; then j=$(sp_rc size --json "$(sp_rpath "$n")" 2>/dev/null | tr -d ' \n' || true); [[ "$j" =~ \"bytes\":([0-9]+) ]] && rsize=${BASH_REMATCH[1]}; fi
    lfree=$(sp_local_free "$(dirname "$p")")
    echo "── Bereich „$n“ zurückholen: $(sp_size "$rsize") → $p · lokal frei: $(sp_size "$lfree") · $(sp_eta "$rsize")"
    if [[ "$lfree" =~ ^[0-9]+$ ]] && [ $(( rsize + rsize / 10 )) -gt "$lfree" ]; then sp_err "Zu wenig Platz auf der lokalen Platte ($(sp_size "$lfree") frei)."; return 1; fi
    st=$(date +%Y%m%d-%H%M%S); new="$p.zurueck-$st"
    sp_svcs_stop "$n" || { sp_svcs_start; return 1; }
    install -d -m 700 "$new" || { sp_svcs_start; return 1; }
    # über den eingehängten Bereich lesen (nicht direkt von der Box): der VFS-Cache kann noch nicht hochgeladene Änderungen halten
    if ! sp_rcopy "$p" "$new"; then
        rm -rf -- "$new"; sp_svcs_start; sp_job Fehler "Bereich $n: Zurückholen fehlgeschlagen – bleibt ausgelagert"
        sp_err "Bereich „$n“ bleibt ausgelagert – nichts verändert."; return 1
    fi
    chown -R "$SP_B_UID:$SP_B_GID" "$new" && chmod "$SP_B_MODE" "$new" || warn "Besitzer/Rechte von $new ließen sich nicht ganz setzen."
    sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
    sp_mounted "$p" && { umount -l "$p" 2>/dev/null || true; }
    sp_immutable "$p" aus
    if ! rmdir "$p" 2>/dev/null || ! mv -T "$new" "$p"; then
        sp_err "Umschalten fehlgeschlagen – Bereich wird wieder eingehängt, die lokale Kopie bleibt in $new."
        [ -d "$p" ] || install -d -m 000 -o "$SP_B_UID" -g "$SP_B_GID" "$p"
        sp_immutable "$p" an; sp_systemctl enable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; sp_svcs_start; return 1
    fi
    rm -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service"; sp_dropins "$n" aus; sp_systemctl daemon-reload || true
    mv -f "$SP_B_D/$n.conf" "$SP_B_D/$n.conf.zurueck-$st"
    [[ "$n" =~ ^[a-z][a-z0-9-]+$ ]] && rm -rf -- "${SP_CACHE_D:?}/$n"   # Cache des Bereichs (alles ist jetzt lokal)
    sp_svcs_start
    rem="$(sp_rroot)/alt/$n-$st"
    if out=$(sp_rc moveto "$(sp_rpath "$n")" "$rem" 2>&1); then sp_say "Kopie auf der Box bleibt als $rem (löschen, wenn alles läuft: rclone --config $SP_RCONF purge $rem)"
    else sp_say "⚠ Kopie auf der Box ließ sich nicht umbenennen – liegt noch unter $(sp_rpath "$n") (vor einem neuen „bereich an“ aufräumen)."; fi
    ok "Bereich „$n“ ist wieder lokal: $p ($(sp_size "$(sp_du "$p")"))"
    sp_job ok "Bereich $n zurückgeholt"
    return 0
}
sp_list() {   # ghostnode speicher bereich liste
    sp_load
    local n p st sz
    echo "Bereiche des Zusatzspeichers"
    printf '  %-17s %-12s %-10s %-44s %s\n' Name Zustand Größe Pfad Beschreibung
    while IFS= read -r n; do
        p=$(sp_b_path "$n" || true)
        if sp_b_active "$n" && sp_b_load "$n" 2>/dev/null; then sz=$SP_B_SIZE; if sp_b_ok "$n"; then st="ausgelagert"; else st="⚠ getrennt"; fi
        elif sp_b_installed "$n"; then st="lokal"; sz=$(sp_du "$p")
        else st="–"; sz=; fi
        printf '  %-17s %-12s %-10s %-44s %s\n' "$n" "$st" "$(sp_size "$sz")" "$p" "$(sp_b_field "$n" 2)"
    done < <(sp_names)
    echo "  Nie ausgelagert: Datenbanken, Mail, /var/backups/ghostnode. Auslagern: ghostnode speicher bereich an NAME|alle · zurück: … aus NAME|alle"
}
sp_bg() {   # Auftrag im Hintergrund (systemd-run) – kehrt sofort zurück; Stand in $SP_JOB / status.json
    [ -z "${GN_SP_BG:-}" ] || return 1
    command -v systemd-run >/dev/null 2>&1 && [ -d /run/systemd/system ] || return 1
    sp_systemctl is-active --quiet "$SP_JOB_UNIT" 2>/dev/null && die "Es läuft schon ein Zusatzspeicher-Auftrag im Hintergrund."
    sp_job läuft "gestartet: bereich $*"
    systemd-run --unit="$SP_JOB_UNIT" --collect --quiet --setenv=GN_SP_BG=1 -- bash "$(readlink -f "$0")" speicher bereich "$@" --ja >/dev/null \
        || die "Hintergrund-Auftrag ließ sich nicht starten."
    ok "Läuft im Hintergrund (journalctl -u $SP_JOB_UNIT) – Stand: ghostnode speicher status bzw. Zentrale → 💾 Backup & Speicher"
    return 0
}
sp_bereich() {   # ghostnode speicher bereich an|aus NAME|alle
    local what=${1:-} n=${2:-} names=() x rc=0 done=() size tot=0
    case "$what" in an|aus) ;; *) die "Aufruf: ghostnode speicher bereich liste | an NAME|alle | aus NAME|alle [--ja] [--lokal-behalten] [--hintergrund]" ;; esac
    [ -n "$n" ] || die "Name fehlt – ghostnode speicher bereich liste"
    [ "$n" = alle ] || sp_b_known "$n" || die "Unbekannter Bereich „$n“ (vorhanden: $(sp_names | tr '\n' ' ')alle)"
    sp_ready || exit 1
    [ "$what" = an ] && [ "$SP_ON" != 1 ] && die "Zusatzspeicher ist aus – zuerst: ghostnode speicher an"
    if [ "$SO_BG" = 1 ] && sp_bg "$what" "$n" $([ "$SO_KEEP" = 1 ] && echo --lokal-behalten); then return 0; fi
    sp_lock || exit 1
    if [ "$n" = alle ]; then
        while IFS= read -r x; do
            if [ "$what" = an ]; then sp_b_installed "$x" && ! sp_b_active "$x" && names+=("$x"); else sp_b_active "$x" && names+=("$x"); fi
        done < <(sp_names)
        [ "${#names[@]}" -gt 0 ] || { sp_say "Nichts zu tun – $([ "$what" = an ] && echo "keine lokalen Bereiche auf diesem Server" || echo "kein Bereich ausgelagert")."; return 0; }
        sp_box_space
        echo "$([ "$what" = an ] && echo "Auslagern" || echo "Zurückholen") – der Reihe nach, beim ersten Fehler wird angehalten:"
        printf '  %-17s %-10s %-14s %s\n' Bereich Größe "Frei (Box)" Dauer
        for x in "${names[@]}"; do
            if [ "$what" = an ]; then size=$(sp_du "$(sp_b_path "$x")"); else sp_b_load "$x" >/dev/null 2>&1 || true; size=${SP_B_SIZE:-0}; fi
            tot=$(( tot + size ))
            printf '  %-17s %-10s %-14s %s\n' "$x" "$(sp_size "$size")" "$(sp_size "$SP_FREE")" "$(sp_eta "$size")"
        done
        printf '  %-17s %-10s %-14s %s\n' gesamt "$(sp_size "$tot")" "" "$(sp_eta "$tot")"
        if [ "$what" = an ] && [[ "$SP_FREE" =~ ^[0-9]+$ ]] && [ $(( tot + tot / 20 )) -gt "$SP_FREE" ]; then sp_err "Zu wenig Platz auf der Box für alle zusammen – einzeln auslagern: ghostnode speicher bereich an NAME"; return 1; fi
    else names=("$n"); fi
    if [ "$SO_JA" != 1 ]; then
        [ -t 0 ] || die "Ohne Terminal nur mit --ja (Daten werden verschoben)."
        local a; read -r -p "  $([ "$what" = an ] && echo Auslagern || echo Zurückholen): ${names[*]} – Dienste halten dabei kurz an. Weiter? [j/N]: " a
        case "$a" in j|J|ja|y|yes) ;; *) echo "  Abgebrochen – nichts verändert."; return 0 ;; esac
    fi
    for x in "${names[@]}"; do
        if [ "$what" = an ]; then sp_b_on "$x" || rc=1; else sp_b_off "$x" || rc=1; fi
        sp_status_write || true
        [ "$rc" = 0 ] || break
        done+=("$x")
    done
    if [ "$n" = alle ]; then
        [ "${#done[@]}" -gt 0 ] && sp_say "Fertig: ${done[*]}"
        if [ "$rc" != 0 ]; then
            local rest; rest=$(for y in "${names[@]}"; do [[ " ${done[*]-} $x " == *" $y "* ]] || printf '%s ' "$y"; done)
            sp_err "Angehalten bei „$x“$([ -n "$rest" ] && echo " – nicht mehr bearbeitet: $rest")"
        fi
        [ "$rc" = 0 ] && sp_job ok "alle Bereiche: $what fertig (${done[*]})" || sp_job Fehler "alle Bereiche: angehalten bei $x; fertig: ${done[*]-keiner}"
    fi
    return $rc
}

# ---- Wächter, Prüfung, Status
sp_watch() {   # alle 5 min (ghostnode-watchdog): Box + Bereiche eingehängt? sonst neu einhängen und abhängige Dienste neu starten
    sp_load
    [ -f "$SP_CONF" ] || return 0
    local rc=0 n s
    if [ "$SP_ON" = 1 ] && ! sp_main_ok; then
        echo "Zusatzspeicher nicht eingehängt – Neustart: $SP_UNIT"; sp_systemctl restart "$SP_UNIT.service" >/dev/null 2>&1 || true; rc=1
    fi
    while IFS= read -r n; do
        [ -n "$n" ] || continue
        sp_b_ok "$n" && continue
        echo "Bereich $n nicht eingehängt – Neustart: $(sp_unit_of "$n")"; rc=1
        if sp_systemctl restart "$(sp_unit_of "$n").service" >/dev/null 2>&1 && sp_b_ok "$n"; then
            for s in $(sp_b_field "$n" 3); do sp_svc_active "$s" && { echo "  $s neu gestartet (sieht sonst den alten Mount)"; sp_systemctl restart "$s" || true; }; done
        fi
    done < <(sp_active_names)
    sp_status_write || true
    return $rc
}
sp_check() {   # für „ghostnode check“ (Warnungen, keine Fehler)
    sp_load
    [ -f "$SP_CONF" ] || return 0
    local n m
    m=$(stat -c %a "$SP_KEY" 2>/dev/null || echo fehlt); [ "$m" = 600 ] || warn "Zusatzspeicher: SSH-Schlüssel $SP_KEY hat Rechte $m (erwartet 600)"
    m=$(stat -c %a "$SP_RCONF" 2>/dev/null || echo fehlt); [ "$m" = 600 ] || warn "Zusatzspeicher: $SP_RCONF hat Rechte $m (erwartet 600)"
    if [ "$SP_ON" != 1 ]; then ok "Zusatzspeicher ist aus (an: ghostnode speicher an)"
    elif sp_main_ok; then
        sp_box_space
        if [[ "$SP_TOTAL" =~ ^[0-9]+$ ]] && [ "$SP_TOTAL" -gt 0 ] && [ $(( SP_USED * 100 / SP_TOTAL )) -ge "$SP_QUOTA_WARN" ]; then
            warn "Zusatzspeicher fast voll: $(sp_size "$SP_USED") von $(sp_size "$SP_TOTAL") belegt – Box vergrößern oder Bereiche zurückholen"
        else ok "Zusatzspeicher eingehängt ($SP_MNT)$([ -n "$SP_TOTAL" ] && echo ": $(sp_size "$SP_USED") von $(sp_size "$SP_TOTAL") belegt")"; fi
    else warn "Zusatzspeicher ist nicht eingehängt – ghostnode speicher status (der Wächter versucht es alle 5 min)"; fi
    while IFS= read -r n; do
        [ -n "$n" ] || continue
        sp_b_ok "$n" && ok "Zusatzspeicher-Bereich „$n“ eingehängt" || warn "Zusatzspeicher-Bereich „$n“ ist NICHT erreichbar – $(sp_b_path "$n") ist leer und schreibgeschützt (journalctl -u $(sp_unit_of "$n"))"
    done < <(sp_active_names)
    return 0
}
sp_status() {
    sp_load
    echo "Zusatzspeicher (Storage Box)"
    if [ ! -f "$SP_CONF" ]; then
        echo "  nicht eingerichtet – ghostnode speicher einrichten --host=uNNNNN-sub2.your-storagebox.de --user=uNNNNN-sub2 (server/ROOTSERVER.md → Zusatzspeicher)"
        sp_status_write || true; return 0
    fi
    sp_box_space
    echo "  Zugang:   $SP_USER@$SP_HOST:$SP_PORT · Ordner $SP_PFAD · eigener Schlüssel $SP_KEY"
    echo "  Zustand:  $([ "$SP_ON" = 1 ] && { sp_main_ok && echo "an, eingehängt unter $SP_MNT" || echo "an, aber NICHT eingehängt (journalctl -u $SP_UNIT)"; } || echo "aus")"
    [ -n "$SP_TOTAL" ] && echo "  Platz:    $(sp_size "$SP_USED") belegt von $(sp_size "$SP_TOTAL") · frei $(sp_size "$SP_FREE")"
    echo "  Cache:    $SP_CACHE_MODE$([ "$SP_CACHE_MODE" = full ] && echo " (höchstens $SP_CACHE_MAX je Bereich)") in $SP_CACHE_D"
    echo "  Backup:   Inhalte der Bereiche sind NICHT im täglichen Backup (nur Einstellungen + Liste)."
    if [ -r "$SP_JOB" ]; then echo "  Auftrag:  $(sed -n 's/^state=//p' "$SP_JOB") – $(sed -n 's/^msg=//p' "$SP_JOB") ($(date -d "@$(sed -n 's/^time=//p' "$SP_JOB")" '+%d.%m. %H:%M' 2>/dev/null || echo ?))"; fi
    echo
    sp_list
    sp_status_write || true
}
sp_refresh() {   # bei „ghostnode update“: Dienst-Dateien + Backup-Liste auf den neuesten Stand (nur bei Änderung; laufende Mounts bleiben bis zum nächsten Neustart)
    sp_load
    [ -f "$SP_CONF" ] || return 0
    sp_valid || return 1
    local n f changed=0
    install -d -m 0750 "$(dirname "$SP_HOOK")" 2>/dev/null && { sp_hook_text | cmp -s - "$SP_HOOK" || sp_hook_text | sp_write_file "$SP_HOOK" 640; }
    f="$SP_UNIT_DIR/$SP_UNIT.service"
    if [ -f "$f" ] && ! sp_main_unit_text | cmp -s - "$f"; then sp_main_unit_text | sp_write_file "$f" 644 && changed=1; fi
    while IFS= read -r n; do
        [ -n "$n" ] && sp_b_load "$n" || continue
        f="$SP_UNIT_DIR/$(sp_unit_of "$n").service"
        if ! sp_b_unit_text "$n" | cmp -s - "$f"; then sp_b_unit_text "$n" | sp_write_file "$f" 644 && changed=1; fi
        sp_dropins "$n" an
    done < <(sp_active_names)
    [ "$changed" = 1 ] && { sp_systemctl daemon-reload || true; ok "Zusatzspeicher: Dienst-Dateien aktualisiert (gilt ab dem nächsten Neu-Einhängen)"; }
    sp_status_write || true
    return 0
}
cmd_speicher() {   # ghostnode speicher [status|einrichten|test|an|aus|entfernen|bereich liste|an|aus NAME|alle|waechter]
    local pos=() a
    for a in "${ARGS[@]}"; do
        case "$a" in
            --host=*) SO_HOST=${a#*=} ;; --user=*|--benutzer=*) SO_USER=${a#*=} ;; --port=*) SO_PORT=${a#*=} ;; --pfad=*|--ordner=*) SO_PFAD=${a#*=} ;;
            --cache=*) SO_CACHE=${a#*=} ;; --cache-max=*) SO_CACHE_MAX=${a#*=} ;;
            --ja|--yes|-y) SO_JA=1 ;; --lokal-behalten) SO_KEEP=1 ;; --trotzdem) SO_TROTZDEM=1 ;; --hintergrund) SO_BG=1 ;; --uebernehmen) SO_TAKE=1 ;;
            -*) die "Unbekannte Option: $a (ghostnode speicher hilfe)" ;; *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) sp_status ;;
        einrichten|setup) sp_lock || exit 1; sp_setup ;;
        test) sp_test || exit 1 ;;
        an|on) sp_lock || exit 1; sp_on || exit 1 ;;
        aus|off) sp_lock || exit 1; sp_off || exit 1 ;;
        entfernen|remove) sp_lock || exit 1; sp_remove ;;
        bereich|bereiche)
            case "${pos[1]:-liste}" in
                liste|list) sp_list ;;
                an|aus) sp_bereich "${pos[1]}" "${pos[2]:-}" || exit 1 ;;
                *) die "Aufruf: ghostnode speicher bereich liste | an NAME|alle | aus NAME|alle" ;;
            esac ;;
        waechter|watch) sp_watch || exit 1 ;;
        json) sp_status_write ;;
        hilfe|help) sp_help ;;
        *) sp_help; exit 1 ;;
    esac
}
sp_help() {
    cat <<EOF
ghostnode speicher – Zusatzspeicher (Storage Box) für große, wiederherstellbare Daten
  status                         Zustand, Platz, Bereiche
  einrichten --host=H --user=U [--port=23] [--pfad=ghostnode-speicher] [--cache=writes|full] [--cache-max=10G]
                                 eigener Sub-Account (NIE derselbe Zugang wie ein Backup-Ziel), eigener SSH-Schlüssel
  test [--uebernehmen]           Verbindung prüfen (schreiben, lesen, löschen) und Platz anzeigen
  an | aus [--trotzdem]          Box unter $SP_MNT einhängen / aushängen (Daten bleiben)
  bereich liste                  Bereiche: $(sp_names | tr '\n' ' ')
  bereich an NAME|alle [--ja] [--lokal-behalten] [--hintergrund]   auslagern (kopieren, prüfen, umschalten)
  bereich aus NAME|alle [--ja] [--hintergrund]                     zurückholen
  entfernen [--ja]               Dienst, Zugang, Schlüssel entfernen (Daten auf der Box bleiben)
Nie ausgelagert: Datenbanken, Mail, /var/backups/ghostnode. Inhalte der Bereiche sind nicht im täglichen Backup.
EOF
}
# <<< gn-speicher
