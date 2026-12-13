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
#            je Bereich ghostnode-speicher-<bereich>.service: rclone mount (FUSE) unter /mnt/ghostnode-speicher-bereiche/<bereich>
#            (0700, nur root) mit Besitzer/Rechten des Ordners (--uid/--gid/--umask, --allow-other + --default-permissions, damit
#            der Kernel die Rechte prüft), danach bindet derselbe Dienst (ExecStartPost, root, nicht über fusermount3) diesen Mount
#            per „mount --bind“ auf den Original-Pfad. Warum: Ubuntus AppArmor-Profil für fusermount3 (/etc/apparmor.d/fusermount3)
#            erlaubt FUSE-Einhängepunkte nur unter $HOME, /mnt, /media, /tmp, /run/user/<uid> – ein FUSE-Mount direkt auf
#            /var/www/… scheitert („failed mntpnt match“, auf dem echten Server im dmesg gesehen). Das Profil bleibt unverändert.
#            Der Bind lebt genau so lange wie der Dienst: fällt rclone aus, räumt ExecStopPost den Bind weg – der Original-Pfad zeigt
#            dann den leeren, unveränderlichen Ordner, nie einen toten Mount und nie die lokale Platte.
#            Warum rclone mount statt CIFS: Schlüssel statt Passwort (SFTP), dieselbe geprüfte rclone-Version, Cache auf der lokalen Platte.
#   Ausfall  Der leere Original-Ordner unter dem Einhängepunkt ist chmod 000 + chattr +i (unveränderlich): fällt die Verbindung weg,
#            kann kein Dienst (auch root nicht) in den leeren Ordner schreiben – Fehler statt stiller Daten an der falschen Stelle.
#            Wächter (alle 5 min) hängt neu ein und startet abhängige Dienste neu (nicht, solange ein Umzug läuft); „ghostnode check“
#            warnt; die Webseite zeigt „Zusatzspeicher nicht erreichbar“ (fdroid.php).
#   Umzug    Vor dem Kopieren eine Probe: FUSE unter /mnt/ghostnode-speicher-bereiche + Bind auf einen leeren, unveränderlichen
#            Probe-Ordner neben dem Ziel – genau wie später; scheitert sie, wird nichts kopiert.
#            Dann mit laufenden Diensten eine Vorab-Kopie (rclone sync, ggf. ein zweiter Durchlauf), Prüfsummen der bis dahin
#            unveränderten Dateien (rclone check --min-age). Erst dann halten die Dienste an: letzter Abgleich (rclone sync, Löschungen
#            gespiegelt), Prüfung (Anzahl + Bytes per rclone size, Prüfsumme der seither geänderten Dateien; ohne gemeinsame Prüfsumme:
#            Größe + Änderungszeit per „sync --dry-run“), umschalten, einhängen, Inhalt über den Mount vergleichen, Dienste starten.
#            Nicht rsync über den FUSE-Cache: der lädt nach dem Schließen im Hintergrund hoch – eine Prüfung über den Mount würde
#            den Cache prüfen, nicht die Box. Fehler in der Vorab-Kopie → Dienste liefen durch, Box-Kopie weg, lokal unverändert;
#            Fehler danach → Box-Kopie weg, lokal unverändert, Dienste laufen wieder. --lokal-behalten: die lokale Kopie bleibt.
#            Zurück („bereich aus“) genauso (Vorab-Kopie mit laufenden Diensten, dann anhalten, Abgleich, Prüfung, umschalten) und
#            über den eingehängten Bereich gelesen – der VFS-Cache kann noch nicht hochgeladene Änderungen halten.
#            Fortschritt (Phase, %, Tempo, Restzeit) steht im Auftrags-Stand → ghostnode speicher status und Zentrale.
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
SP_BMNT=${SP_BMNT:-/mnt/ghostnode-speicher-bereiche}       # FUSE der Bereiche (AppArmor: fusermount3 darf unter /mnt), von dort per Bind an den Original-Pfad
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
SP_DU_TIMEOUT=${SP_DU_TIMEOUT:-1800}                      # Größe messen (du) vor einem Umzug: höchstens so viele Sekunden
SP_DU_LIST=${SP_DU_LIST:-15}                              # … für „bereich liste“/„status“ (sonst „?“)
SP_PRE_REPEAT=${SP_PRE_REPEAT:-300}                       # Vorab-Kopie länger als so viele Sekunden (oder Fehler) → zweiter Durchlauf
SP_STATS=${SP_STATS:-10s}                                 # rclone: Fortschritt alle …
SP_MAXDEL_MIN=${SP_MAXDEL_MIN:-1000}                      # letzter Abgleich darf höchstens so viele Dateien löschen …
SP_MAXDEL_PCT=${SP_MAXDEL_PCT:-5}                         # … oder so viel Prozent der Dateien (das Größere) – sonst Abbruch (rclone --max-delete)
SP_MAXDEL_PCT_MASTODON=${SP_MAXDEL_PCT_MASTODON:-20}      # … Mastodon-Medien: 20 % (tägliche Aufräumarbeit löscht viel Zwischenspeicher)
SP_LOCAL_RESERVE=${SP_LOCAL_RESERVE:-10737418240}         # „bereich aus“: lokal mindestens so viel frei lassen (10 GiB) + 10 %
SP_RUN_UNIT_DIR=${SP_RUN_UNIT_DIR:-/run/systemd/system}   # Laufzeit-Drop-ins: während eines Umzugs startet kein Bereichs-Dienst
SP_SD_DIR=${SP_SD_DIR:-/run/systemd/system}               # vorhanden = systemd läuft (Umzüge im Hintergrund)
SP_JOURNAL=${SP_JOURNAL:-/var/lib/ghostnode/speicher.journal}   # Umschalten begonnen: Bereich, Richtung, Pfade – für Wiederherstellung nach Abbruch
SP_PIN_D=${SP_PIN_D:-/run}                                # rclone mit lokalen Ordnern: Binds (nosymfollow) nur im eigenen Mount-Namensraum, Platzhalter hier
declare -gA SP_SIZES=()                                   # gemessene Größen je Pfad (ein Lauf misst nur einmal)
SP_CONF_VARS=(SP_ON SP_HOST SP_USER SP_PORT SP_PFAD SP_CACHE_MODE SP_CACHE_MAX SP_ID SP_MBPS)
SP_B_VARS=(SP_B_PATH SP_B_UID SP_B_GID SP_B_MODE SP_B_SINCE SP_B_SIZE)
# Bereiche: Name | Beschreibung | Dienste, die beim Umzug anhalten (und nach einem Neu-Einhängen neu starten)
SP_BEREICHE=(
    "fdroid|📦 F-Droid-Downloads (APKs der Paketquelle, Webseite/fdroid)|"
    "mastodon-medien|🐘 Mastodon-Medien (Uploads + Zwischenspeicher fremder Medien)|ghostnode-mastodon"
    "pelican-backups|🎮 Backups der Spielserver (Wings, Pelican-Panel)|pelican-wings"
    "pixelfed-medien|📸 Pixelfed-Medien (Bilder, Videos, Profilbilder – pixel.<domain>)|ghostnode-pixelfed-horizon"
)
# Neuer Bereich einer App (z. B. später „darkroom-medien“): Zeile oben, Pfad in sp_b_path + sp_b_path_ok, ggf. Halt in sp_b_hold/sp_b_busy,
# Standard „auf die Box“ in sp_b_app/sp_b_optout, Liste in inc/admin/speicher_card.php + Agent + Tab-Vervollständigung + UI-Katalog.
SP_AUTO_MAX=${SP_AUTO_MAX:-268435456}                     # neue Einrichtung: Medien-Ordner bis zu dieser Größe (256 MiB) gleich auf die Box
SO_HOST=; SO_USER=; SO_PORT=; SO_PFAD=; SO_CACHE=; SO_CACHE_MAX=; SO_JA=0; SO_KEEP=0; SO_TROTZDEM=0; SO_BG=0; SO_TAKE=0; SO_FG=0
SP_ON=0; SP_HOST=; SP_USER=; SP_PORT=23; SP_PFAD=ghostnode-speicher; SP_CACHE_MODE=writes; SP_CACHE_MAX=10G; SP_ID=; SP_MBPS=20

sp_say() { echo "  $*"; }
SP_LASTERR=
sp_err() { echo "  ✖ $*" >&2; [ -n "$SP_LASTERR" ] || SP_LASTERR=$*; }   # erster Fehler eines Laufs = Grund (für den Auftrags-Stand)
# Hetzner-Doku (Storage Box, SSH/SFTP): höchstens 10 gleichzeitige Verbindungen je Account, sonst Prüfsummenfehler; --checkers unter 8 empfohlen
SP_RC_CHECKERS=${SP_RC_CHECKERS:-4}
sp_mask() {   # Ausgaben von rclone: nie Geheimnisse – key=wert, JSON (auch maskiert als \"access_token\":\"…\"), „Bearer …“
    sed -E -e "s/(pass(wor[dt])?|passwd|secret|token|key|credential)([^=:]{0,40}[=:] *)([\"']?)[^ \"',;&]{6,}/\1\3\4•••/Ig" \
        -e 's/((token|secret|pass(word)?|credential)(\\\\)*\\?"?[[:space:]]*:[[:space:]]*(\\\\)*\\?")[^"\\]{4,}/\1•••/Ig' \
        -e 's/(bearer[[:space:]]+)[A-Za-z0-9._~+\/=-]{8,}/\1•••/Ig'
}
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
        pixelfed-medien) echo "${SP_P_PIXELFED:-${PXF_DIR:-/var/www/pixelfed}/storage/app/public}" ;;   # nur die öffentlichen Uploads (m/, avatars/,
            # headers/, emoji/, Stories, Gruppen, cache/avatars) – nie storage/framework (Sitzungen, Wartung), logs, oauth-*.key, .env
        *) return 1 ;;
    esac
}
sp_path_ok() {   # nur einfache, absolute Pfade; nie Datenbanken, Mail, Backups, System
    local p=${1:-}
    [[ "$p" =~ ^/[A-Za-z0-9._/-]{1,250}$ ]] && [[ "/$p/" != *"/../"* && "/$p/" != *"/./"* && "$p" != */ && "$p" != *//* ]] || { sp_err "Pfad ungültig: „$p“"; return 1; }
    case "$p/" in
        /|/etc/*|/root/*|/boot/*|/usr/*|/bin/*|/sbin/*|/lib*|/proc/*|/sys/*|/dev/*|/run/*|/var/lib/mysql/*|/var/lib/postgresql/*|/var/backups/*|/var/vmail/*|/var/mail/*|"${SP_MNT%/}/"*|"${SP_BMNT%/}/"*)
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
sp_rc() {   # rclone mit unserer Konfiguration (SP_RC_TO=SEKUNDEN: mit Zeitlimit). sync/check/size mit lokalen Ordnern (beginnen mit „/“, auch
    # sp_here) laufen über sp_pinexec: root kopiert dort aus/in Ordner, in die Dienst-Benutzer schreiben – rclone darf keinem ihrer Verweise folgen
    local pre=() idx="" i a
    [ -z "${SP_RC_TO:-}" ] || pre=(timeout "$SP_RC_TO")
    case "${1:-}" in
        sync|check|size) i=$(( ${#pre[@]} + 4 ))
            for a in "${@:2}"; do case "$a" in -*) break ;; /*) idx="$idx $i" ;; esac; i=$(( i + 1 )); done ;;
    esac
    sp_pinexec "$idx" "${pre[@]}" "$SP_BIN" --config "$SP_RCONF" "$@"
}
# sp_pinexec "INDIZES" BEFEHL … – die Argumente an INDIZES (lokale Ordner) werden in einem eigenen Mount-Namensraum (unshare, privat) per Bind
# mit „nosymfollow“ an einen root-eigenen Ort gelegt und der Befehl bekommt diesen Ort. Warum (Angreifer = Dienst-Benutzer, der in den Ordner
# schreibt – Pixelfed, Mastodon-Container): (1) ein Name auf dem Weg kann mitten im Lauf gegen einen Verweis getauscht werden (rclone löst jeden
# Pfad je Datei neu auf) → Schreiben/Löschen/Lesen woanders als root; (2) ein Verweis im Ziel (aus .rclonelink der Box), der im nächsten
# Durchlauf zum Ordner wird, ließe rclone durch den Verweis schreiben (z. B. nach /etc). Der Bind hält genau den geprüften Ordner fest
# (Arbeitsordner, /proc/self/cwd), „nosymfollow“ lässt keinen Verweis darunter auflösen; --links liest/schreibt Verweise nur als Verweise.
# Ohne nosymfollow (Kernel < 5.10, util-linux zu alt) oder bei einem Verweis: Abbruch (exit 97), nichts kopiert. Die Binds sterben mit dem Prozess.
SP_PIN_SH='set -u; pin=$1; idx=$2; shift 2; args=("$@"); base=$(pwd -P) || exit 97
for i in $idx; do
  a=${args[$i]}
  case "$a" in
    /proc/self/cwd/*) n=${a#/proc/self/cwd/}; want=${base%/}/$n
      case "$n" in ""|*/*|.|..) echo "ghostnode-speicher: Pfad $a ungültig – nichts kopiert." >&2; exit 97 ;; esac ;;
    /*) n=$a; want=$a ;;
    *) echo "ghostnode-speicher: $a ist kein lokaler Ordner – nichts kopiert." >&2; exit 97 ;;
  esac
  mkdir -m 700 "$pin/$i" || exit 97
  ( cd -P -- "$n" 2>/dev/null && [ "$(pwd -P)" = "$want" ] && exec mount --no-canonicalize --bind /proc/self/cwd "$pin/$i" ) \
    || { echo "ghostnode-speicher: $want ist kein Ordner an seinem Platz (Verweis?) – nichts kopiert." >&2; exit 97; }
  mount -o remount,bind,nosymfollow "$pin/$i" \
    || { echo "ghostnode-speicher: nosymfollow nicht möglich (Kernel ab 5.10 + util-linux ab 2.38 nötig) – nichts kopiert." >&2; exit 97; }
  args[$i]=$pin/$i
done
exec "${args[@]}"'
sp_pinexec() {
    local idx=$1 pin rc; shift
    [ -n "${idx// /}" ] || { "$@"; return; }
    command -v unshare >/dev/null 2>&1 || { echo "ghostnode-speicher: unshare fehlt (util-linux) – nichts kopiert." >&2; return 97; }
    pin=$(mktemp -d "$SP_PIN_D/ghostnode-speicher-pin.XXXXXX") || return 97
    unshare -m --propagation private -- bash -c "$SP_PIN_SH" sp-pin "$pin" "$idx" "$@"; rc=$?
    rmdir -- "$pin"/* "$pin" 2>/dev/null   # nur leere Ordner (die Binds lebten nur im eigenen Namensraum)
    return $rc
}
sp_rroot() { printf '%s:%s' "$SP_REMOTE" "$SP_PFAD"; }
sp_rpath() { printf '%s:%s/bereiche/%s' "$SP_REMOTE" "$SP_PFAD" "$1"; }
sp_unit_of() { echo "$SP_UNIT-$1"; }
sp_b_src() { printf '%s/%s' "$SP_BMNT" "$1"; }   # FUSE-Einhängepunkt des Bereichs (der Original-Pfad bekommt davon einen Bind)
sp_mounted() { mountpoint -q -- "$1" 2>/dev/null; }
# umount2(NAME, MNT_DETACH|UMOUNT_NOFOLLOW) im Ordner ELTERN (nach chdir geprüft: wirklich dort, kein Verweis; „.“ = Arbeitsordner): ein Verweis an NAME wird nie
# verfolgt (EINVAL), auch nicht einer, der zwischen Prüfung und Aushängen gelegt würde; ein toter FUSE-Mount (ENOTCONN) lässt sich trotzdem lösen.
# „umount“ von util-linux kann das nicht (macht den Pfad absolut). Eine Zeile ohne Anführungszeichen, $, %, \ – steht so auch in der Dienst-Datei.
SP_UMNT_PY='import ctypes,os,sys;p,n=sys.argv[1:3];p==os.curdir or os.chdir(p);sys.exit(3 if (p!=os.curdir and os.getcwd()!=p) or not n or n in(os.curdir,os.pardir) or os.path.basename(n)!=n else (0 if ctypes.CDLL(None,use_errno=True).umount2(n.encode(),10)==0 else 1))'
sp_umnt_nf() {   # sp_umnt_nf ELTERN NAME – ist ELTERN der festgehaltene Arbeitsordner (sp_pin), dann relativ zu ihm („.“: auch wenn der
    # Dienst-Benutzer ihn inzwischen umbenannt hat, trifft es genau unseren Mount)
    local d=$1; [ "$d" != "$PWD" ] || d=.
    python3 -I -c "$SP_UMNT_PY" "$d" "$2"
}
sp_main_ok() {   # Box eingehängt UND es ist unsere (Kennung in .ghostnode-speicher-id)?
    sp_mounted "$SP_MNT" || return 1
    local id; id=$(head -c 64 "$SP_MNT/.ghostnode-speicher-id" 2>/dev/null || true)
    [ -n "$SP_ID" ] && [ "$id" = "$SP_ID" ]
}
sp_b_ok() {   # Bereich eingehängt (FUSE unter $SP_BMNT UND Bind am Original-Pfad, beide rclone – nicht nur der leere Ordner)?
    local p; p=$(sp_b_path "$1") || return 1
    sp_mounted "$(sp_b_src "$1")" && sp_mounted "$p" && [ "$(findmnt -n -o FSTYPE -M "$p" 2>/dev/null | head -n 1)" = fuse.rclone ]
}
sp_b_umount() {   # sp_b_umount NAME PFAD – Bind und FUSE lösen (erst der Bind). Ordner darüber gehören dem Dienst-Benutzer: nie über den
    # ganzen Weg (er könnte storage/app umbenennen und dort einen Verweis auf /run, /proc, die Box … legen – „umount -l“ folgte ihm)
    if sp_b_guarded "$1"; then sp_umnt_nf "${2%/*}" "${2##*/}" 2>/dev/null || true
    else sp_mounted "$2" && { umount -l "$2" 2>/dev/null || true; }; fi
    sp_mounted "$(sp_b_src "$1")" && { umount -l "$(sp_b_src "$1")" 2>/dev/null || true; }
    return 0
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
sp_du() {   # sp_du PFAD [SEKUNDEN] → Bytes; leer, wenn die Messung scheitert oder zu lange dauert (danach KILL nach 5 s; nie stdin)
    local s; s=$(timeout -k 5 "${2:-$SP_DU_TIMEOUT}" du -sbx -- "$1" 2>/dev/null </dev/null | awk 'NR==1{print $1}' || true)
    [[ "$s" =~ ^[0-9]+$ ]] && echo "$s" || echo
}
sp_measure() {   # sp_measure PFAD → SP_M = Bytes (leer = unbekannt); sichtbar, weil es bei vielen Dateien Minuten dauert; je Lauf nur einmal
    local k; k=$(sp_disp "$1")
    if [ -n "${SP_SIZES[$k]+x}" ]; then SP_M=${SP_SIZES[$k]}; return 0; fi
    sp_say "messe Größe von $k … (bei sehr vielen Dateien einige Minuten, höchstens $(( SP_DU_TIMEOUT / 60 )) min)"
    sp_job läuft "messe Größe von ${1##*/}" messen
    SP_M=$(sp_du "$1")
    [ -n "$SP_M" ] || sp_say "⚠ Größe von $k nicht messbar (Zeitlimit) – weiter ohne Platzprüfung"
    SP_SIZES[$k]=$SP_M
    return 0
}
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
    local src svcs svcu x restart=""; src=$(sp_b_src "$1"); svcs=$(sp_b_field "$1" 3 | xargs); svcu=""
    for x in $svcs; do svcu="${svcu:+$svcu }$x.service"; done
    # nach einem Neustart von rclone (Restart=on-failure) sähen laufende Dienste/Container den toten alten Mount (ENOTCONN): neu starten,
    # aber nur wenn sie laufen (try-restart; während eines Umzugs sind sie angehalten und gesperrt), ohne auf sie zu warten
    [ -n "$svcs" ] && restart="ExecStartPost=-/bin/systemctl --no-block try-restart $svcs"
    # Ordner darüber gehören dem Dienst-Benutzer: vor dem Einhängen prüfen, dass kein Verweis auf dem Weg liegt (sonst Abbruch, nichts eingehängt)
    local guard=""; sp_b_guarded "$1" && guard="ExecStartPre=/bin/sh -c 'test \"\$\$(/usr/bin/readlink -f -- $SP_B_PATH)\" = $SP_B_PATH'"
    # … und den Bind nie über den ganzen Weg lösen (ein später gelegter Verweis lenkte „umount -l“ auf /run, /proc …): umount2 ohne Verfolgen im Elternordner
    local um="/bin/umount -l $SP_B_PATH"; sp_b_guarded "$1" && um="/usr/bin/python3 -I -c '$SP_UMNT_PY' ${SP_B_PATH%/*} ${SP_B_PATH##*/}"
    cat <<EOF
# erzeugt von ghostnode-root.sh (Block gn-speicher) – Bereich „$1“ auf der Storage Box: FUSE unter $src (das AppArmor-Profil
# von fusermount3 erlaubt /mnt), dann Bind auf den Original-Pfad. Ohne diesen Dienst ist $SP_B_PATH ein leerer, unveränderlicher
# Ordner (chmod 000 + chattr +i): niemand schreibt dann versehentlich lokal hinein. Der Bind lebt nur, solange rclone läuft.
[Unit]
Description=GhostNode Zusatzspeicher – Bereich $1 ($SP_B_PATH)
Wants=network-online.target
After=network-online.target $SP_UNIT.service${svcu:+
Before=$svcu}
StartLimitIntervalSec=600
StartLimitBurst=5

[Service]
Type=notify${guard:+
$guard}
ExecStartPre=-$um
ExecStartPre=-/bin/umount -l $src
ExecStartPre=/usr/bin/install -d -m 0700 $SP_BMNT $src
ExecStart=$SP_BIN mount $(sp_rpath "$1") $src $(sp_mount_flags "$1") --allow-other --default-permissions --uid $SP_B_UID --gid $SP_B_GID --umask $(sp_umask_of "$SP_B_MODE")
$(sp_b_bind_line "$1" "$src")${restart:+
$restart}
ExecStop=-$um
ExecStopPost=-$um
ExecStopPost=-/bin/umount -l $src
Restart=on-failure
RestartSec=20
TimeoutStartSec=120
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
EOF
}
sp_b_bind_line() {   # sp_b_bind_line NAME FUSE – Bind auf den Original-Pfad. Ordner darüber gehören dem Dienst-Benutzer (Pixelfed): erst in den
    # Elternordner wechseln (der Arbeitsordner hält genau diesen Ordner fest), prüfen, dann relativ einhängen – ein zwischen Prüfung und
    # Einhängen gelegter Verweis lenkt den Bind nie woanders hin (rclone braucht dazwischen Sekunden)
    if sp_b_guarded "$1"; then
        printf "ExecStartPost=/bin/sh -c 'cd -P -- \"\$\$1\" && test \"\$\$(pwd -P)/\$\$2\" = \"\$\$3\" && test ! -L \"./\$\$2\" && exec /bin/mount --no-canonicalize --bind \"\$\$0\" \"./\$\$2\"' %s %s %s %s\n" \
            "$2" "${SP_B_PATH%/*}" "${SP_B_PATH##*/}" "$SP_B_PATH"
    else echo "ExecStartPost=/bin/mount --bind $2 $SP_B_PATH"; fi
}
sp_dropin_text() {   # Dienst startet nur nach (und mit) dem Bereich – fehlt der Mount, startet er nicht (fail closed; der Wächter holt ihn nach)
    printf '# erzeugt von ghostnode-root.sh (Block gn-speicher)\n[Unit]\nRequires=%s.service\nAfter=%s.service\n' "$(sp_unit_of "$1")" "$(sp_unit_of "$1")"
    if [ "$1" = mastodon-medien ]; then
        # Docker startet Container mit „restart: always“ nach einem Stromausfall schon vor dem Mount (sie sähen den leeren Ordner):
        # vor jedem Start erst „down“, damit „up“ neue Container mit dem eingehängten Bereich anlegt (Volumes bleiben)
        printf '[Service]\nExecStartPre=-/usr/bin/docker compose -p %s -f %s/docker-compose.yml down\n' "${MSTDN_PROJECT:-ghostnode-mastodon}" "${MSTDN_COMPOSE_DIR:-/opt/ghostnode/mastodon}"
    fi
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
sp_clean() { printf '%s' "${1:-}" | tr -d '\000-\037\177"\\=' | cut -c1-"${2:-200}"; }
sp_job() {   # sp_job ZUSTAND TEXT [PHASE PROZENT ÜBERTRAGEN GESAMT TEMPO RESTZEIT] – atomar (eigene Temp-Datei je Schreiber + rename)
    local tmp d; d=$(dirname "$SP_JOB")
    mkdir -p "$d" 2>/dev/null || true
    tmp=$(mktemp "$d/.speicher.job.XXXXXX" 2>/dev/null) || return 0
    if printf 'time=%s\nstate=%s\nmsg=%s\nphase=%s\npct=%s\ndone=%s\ntotal=%s\nspeed=%s\neta=%s\n' "$(date +%s)" "$(sp_clean "$1" 20)" "$(sp_clean "${2:-}")" \
        "$(sp_clean "${3:-}" 20)" "$(sp_clean "${4:-}" 3)" "$(sp_clean "${5:-}" 24)" "$(sp_clean "${6:-}" 24)" "$(sp_clean "${7:-}" 24)" "$(sp_clean "${8:-}" 24)" > "$tmp" \
        && chmod 600 "$tmp" && mv -f "$tmp" "$SP_JOB"; then
        # neue Phase → status.json gleich auffrischen (Zentrale); in einer Subshell: sp_status_write lädt SP_B_* anderer Bereiche
        if [ -n "${3:-}" ] && [ "${3:-}" != "${SP_LAST_PHASE:-}" ]; then SP_LAST_PHASE=$3; ( sp_status_write ) >/dev/null 2>&1 || true; fi
        return 0
    fi
    rm -f "$tmp"; return 0
}
sp_lock_free() {   # läuft gerade KEIN verändernder Lauf (Umzug, an/aus, einrichten)? – eigene Dateibeschreibung, darum auch im selben Prozess richtig
    [ -e "$SP_LOCK" ] || return 0
    ( exec 8<"$SP_LOCK" && flock -n 8 ) 2>/dev/null
}
sp_move_running() { [ -f "$SP_CONF" ] && ! sp_lock_free; }   # für andere Module: Mastodon/Pelican/F-Droid/Update starten dann nichts
sp_lock() {   # nur ein verändernder Lauf zur Zeit
    mkdir -p "$(dirname "$SP_LOCK")" 2>/dev/null || true
    exec 9>"$SP_LOCK" || { sp_err "Sperrdatei $SP_LOCK nicht schreibbar."; return 1; }
    flock -n 9 || { sp_err "Es läuft schon ein Zusatzspeicher-Auftrag – bitte warten (ghostnode speicher status)."; return 1; }
}

# ---- Status als JSON (Agent → status.json → Zentrale; ohne Geheimnisse)
sp_json_str() { printf '"%s"' "$(printf '%s' "${1:-}" | tr -d '\000-\037\177"\\' | cut -c1-200)"; }
sp_json_num() { [[ "${1:-}" =~ ^[0-9]{1,18}$ ]] && printf '%s' "$1" || printf 'null'; }
sp_status_write() {   # schreibt in eine eigene Temp-Datei im selben Ordner, dann rename – gleichzeitige Läufe (Auftrag, Wächter, status) stören sich nie
    local n p first=1 inst act mnt size since jt="" js="" jm="" jp="" jc="" jd="" jg="" jv="" je="" k v tmp d
    sp_load
    d=$(dirname "$SP_STATUS"); mkdir -p "$d" 2>/dev/null || true
    tmp=$(mktemp "$d/.speicher.json.XXXXXX") || return 1
    if [ ! -f "$SP_CONF" ]; then
        printf '{"configured":false,"time":%s}\n' "$(date +%s)" > "$tmp" && chmod 600 "$tmp" && mv -f "$tmp" "$SP_STATUS" || { rm -f "$tmp"; return 1; }
        return 0
    fi
    sp_box_space
    if [ -r "$SP_JOB" ]; then while IFS='=' read -r k v; do case "$k" in time) jt=$v ;; state) js=$v ;; msg) jm=$v ;; phase) jp=$v ;; pct) jc=$v ;; done) jd=$v ;; total) jg=$v ;; speed) jv=$v ;; eta) je=$v ;; esac; done < "$SP_JOB"; fi
    [[ "$jc" =~ ^[0-9]{1,3}$ ]] && [ "$jc" -le 100 ] || jc=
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
        printf '],"job":{"time":%s,"state":%s,"msg":%s,"phase":%s,"pct":%s,"done":%s,"total":%s,"speed":%s,"eta":%s}}\n' "$(sp_json_num "$jt")" "$(sp_json_str "$js")" "$(sp_json_str "$jm")" \
            "$(sp_json_str "$jp")" "$(sp_json_num "$jc")" "$(sp_json_str "$jd")" "$(sp_json_str "$jg")" "$(sp_json_str "$jv")" "$(sp_json_str "$je")"
    } > "$tmp" && chmod 600 "$tmp" && mv -f "$tmp" "$SP_STATUS" || { rm -f "$tmp"; return 1; }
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
    ! declare -F spi_conflict >/dev/null || spi_conflict "$SP_HOST" "$SP_USER" || die "Zusatzspeicher NICHT eingerichtet – nichts verändert."   # 📥 nie der Import-Zugang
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
        sp_err "Mit --trotzdem werden nur die Einhängepunkte entfernt: diese Ordner sind dann leer und schreibgeschützt, ihre Dienste (z. B. Mastodon) halten mit an."
        return 1
    fi
    while IFS= read -r n; do [ -n "$n" ] && { sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; sp_b_umount "$n" "$(sp_b_path "$n")"; }; done <<<"$act"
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
SP_BLOCKED=
sp_block_text() { printf '# erzeugt von ghostnode-root.sh (Block gn-speicher) – nur während eines Zusatzspeicher-Umzugs: dieser Dienst startet nicht
# (auch nicht durch „ghostnode update“ oder einen Wächter); wird danach entfernt, beim Neustart verschwindet es von selbst (/run)
[Unit]
ConditionPathExists=/ghostnode-speicher-umzug-laeuft-nie-vorhanden
'; }
sp_svcs_block() {   # sp_svcs_block NAME an|aus – Laufzeit-Drop-in mit falscher Bedingung. Nicht „systemctl mask --runtime“: die Maske liegt in
    # /run/systemd/system und hat Vorrang nur vor Dateien in /lib, nicht vor Dienst-Dateien in /etc/systemd/system (dort liegen unsere);
    # Drop-ins werden dagegen aus allen Ordnern zusammengeführt
    local s d
    for s in $(sp_b_field "$1" 3); do
        d="$SP_RUN_UNIT_DIR/$s.service.d"
        if [ "$2" = an ]; then mkdir -p "$d" && sp_block_text | sp_write_file "$d/zz-ghostnode-speicher-umzug.conf" 644 || { sp_err "Start-Sperre für $s ließ sich nicht schreiben."; return 1; }
        else rm -f "$d/zz-ghostnode-speicher-umzug.conf"; rmdir "$d" 2>/dev/null || true; fi
    done
    sp_systemctl daemon-reload >/dev/null 2>&1 || true
    if [ "$2" = an ]; then SP_BLOCKED=$1; else SP_BLOCKED=; fi
    return 0
}
sp_b_busy() {   # sp_b_busy NAME – läuft trotz allem ein Dienst des Bereichs (dann nicht umschalten)? → Namen auf stdout
    local s p
    for s in $(sp_b_field "$1" 3); do sp_svc_active "$s" && echo "$s"; done
    if [ "$1" = mastodon-medien ] && command -v docker >/dev/null 2>&1; then   # Container ohne systemd gestartet (docker compose direkt)?
        p=${MSTDN_PROJECT:-ghostnode-mastodon}
        [ -n "$(docker ps -q --filter "label=com.docker.compose.project=$p" 2>/dev/null | head -n 1)" ] && echo "docker:$p"
    fi
    # Pixelfed: PHP-FPM (gemeinsamer Dienst der Webseite) läuft weiter – nur die Wartung (artisan down → 503) hält Uploads an
    if [ "$1" = pixelfed-medien ] && declare -F pxf_medien_offen >/dev/null && pxf_medien_offen; then echo "pixelfed:ohne-wartung"; fi
    return 0
}
SP_HELD=
sp_b_hold() {   # sp_b_hold NAME an|aus – Halt der App zusätzlich zu den Diensten (Pixelfed: Wartung; hebt nur eine selbst gesetzte auf) → 0 ok
    case "$1" in
        pixelfed-medien) declare -F pxf_medien_halt >/dev/null || return 0; pxf_medien_halt "$2" ;;
        *) return 0 ;;
    esac
}
sp_svcs_stop() {   # sp_svcs_stop NAME → SP_STOPPED (Dienste, die liefen und angehalten wurden); vorher Start-Sperre für alle Dienste des Bereichs
    local s; SP_STOPPED=()
    sp_svcs_block "$1" an || { sp_svcs_block "$1" aus; return 1; }
    SP_HELD=$1
    sp_b_hold "$1" an || { sp_err "Bereich „$1“: die App ließ sich nicht anhalten (Wartung) – nichts umgeschaltet."; return 1; }
    for s in $(sp_b_field "$1" 3); do
        if sp_svc_active "$s"; then sp_say "Dienst $s wird angehalten (Start gesperrt bis zum Ende des Umzugs)"; sp_systemctl stop "$s" && SP_STOPPED+=("$s") || { sp_err "Dienst $s ließ sich nicht anhalten."; return 1; }; fi
    done
    return 0
}
sp_svcs_start() {   # Start-Sperre weg, angehaltene Dienste wieder starten
    local s
    [ -z "$SP_BLOCKED" ] || sp_svcs_block "$SP_BLOCKED" aus
    for s in ${SP_STOPPED[@]+"${SP_STOPPED[@]}"}; do sp_systemctl start "$s" || sp_err "Dienst $s startet nicht – journalctl -u $s"; done; SP_STOPPED=()
    if [ -n "$SP_HELD" ]; then sp_b_hold "$SP_HELD" aus || sp_err "Bereich „$SP_HELD“: Wartung der App ließ sich nicht aufheben – bitte prüfen."; SP_HELD=; fi
    return 0
}
sp_maxdel() {   # sp_maxdel ANZAHL [BEREICH] → höchstens erlaubte Löschungen im letzten Abgleich
    # Mastodon: die tägliche Aufräumarbeit (fremde Medien > 14 Tage) kann während der Vorab-Kopie viele Cache-Dateien löschen → 20 %
    local c=${1:-0} m pct=$SP_MAXDEL_PCT; [[ "$c" =~ ^[0-9]+$ ]] || c=0
    [ "${2:-}" = mastodon-medien ] && [ "$pct" -lt "$SP_MAXDEL_PCT_MASTODON" ] && pct=$SP_MAXDEL_PCT_MASTODON
    m=$(( c * pct / 100 )); [ "$m" -ge "$SP_MAXDEL_MIN" ] || m=$SP_MAXDEL_MIN; echo "$m"
}
sp_journal_write() {   # sp_journal_write NAME RICHTUNG PFAD KOPIE – vor dem Umschalten: was wo liegt (Wiederherstellung nach Abbruch)
    local tmp d; d=$(dirname "$SP_JOURNAL"); mkdir -p "$d" 2>/dev/null || true
    tmp=$(mktemp "$d/.speicher.journal.XXXXXX") || return 1
    printf 'time=%s
name=%s
richtung=%s
pfad=%s
kopie=%s
' "$(date +%s)" "$1" "$2" "$3" "$4" > "$tmp" && chmod 600 "$tmp" && mv -f "$tmp" "$SP_JOURNAL" || { rm -f "$tmp"; return 1; }
}
sp_journal_clear() { rm -f "$SP_JOURNAL"; }
sp_journal_hint() {   # Text für status/Wächter, wenn ein Umschalten unterbrochen wurde
    [ -r "$SP_JOURNAL" ] || return 1
    local k v n="" r="" p="" c="" t=""
    while IFS='=' read -r k v; do case "$k" in time) t=$v ;; name) n=$v ;; richtung) r=$v ;; pfad) p=$v ;; kopie) c=$v ;; esac; done < "$SP_JOURNAL"
    if [ "$r" = an ]; then
        echo "Umzug „$n“ (auslagern) wurde beim Umschalten unterbrochen ($(date -d "@$t" '+%d.%m. %H:%M' 2>/dev/null || echo ?)). Die lokalen Daten liegen in $c."
        echo "Zurück: ghostnode speicher wiederherstellen (holt $c an seinen Platz, entfernt die Start-Sperre, startet die Dienste)"
    else
        echo "Umzug „$n“ (zurückholen) wurde beim Umschalten unterbrochen ($(date -d "@$t" '+%d.%m. %H:%M' 2>/dev/null || echo ?)). Die lokale Kopie liegt in $c, die Daten auf der Box bleiben."
        echo "Zurück: ghostnode speicher wiederherstellen (je nach Stand: wieder einhängen oder lokal fertig machen; entfernt die Start-Sperre, startet die Dienste)"
    fi
}
sp_dropins() {   # sp_dropins NAME an|aus
    local s d
    for s in $(sp_b_field "$1" 3); do
        d="$SP_UNIT_DIR/$s.service.d"
        if [ "$2" = an ]; then mkdir -p "$d" && sp_dropin_text "$1" | sp_write_file "$d/ghostnode-speicher-$1.conf" 644 || sp_err "Abhängigkeit für $s ließ sich nicht schreiben."
        else rm -f "$d/ghostnode-speicher-$1.conf"; rmdir "$d" 2>/dev/null || true; fi
    done
    return 0
}
sp_immutable() {   # sp_immutable PFAD an|aus [pflicht] – leerer Ordner unter dem Einhängepunkt: unveränderlich (fail closed). chmod/chattr wirken
    # im Ordner selbst (sp_in), nie über einen Verweis woanders. „pflicht“ (Ordner darüber gehören dem Dienst-Benutzer): ohne chattr +i
    # könnte er den leeren Ordner gegen einen Verweis tauschen und der Bind landete dort – dann Fehler statt nur Warnung
    if [ "$2" = an ]; then
        sp_in "$1" chmod 000 || { sp_err "$(sp_disp "$1") ist kein Ordner (Verweis?) – nicht gesperrt."; return 1; }
        sp_in "$1" chattr +i 2>/dev/null && return 0
        [ "${3:-}" != pflicht ] || { sp_err "chattr +i auf $(sp_disp "$1") nicht möglich (Dateisystem?) – ohne Schreibschutz wird dieser Bereich nicht eingehängt."; return 1; }
        warn "chattr +i auf $(sp_disp "$1") nicht möglich (Dateisystem?) – der leere Ordner ist nur per chmod 000 geschützt (root könnte hineinschreiben)."; return 0
    else sp_in "$1" chattr -i 2>/dev/null || true; fi
    return 0
}
sp_in() {   # sp_in ORDNER BEFEHL … – „BEFEHL … .“ im ORDNER selbst, nur wenn er wirklich dort liegt (kein Verweis; nach dem Wechseln geprüft,
    # der Arbeitsordner hält ihn fest): chmod/chown/chattr folgen sonst einem Verweis, den der Dienst-Benutzer gelegt hat (z. B. auf /etc)
    ( local d=$1 e; shift
      e=$(cd -P -- "$(dirname -- "$d")" 2>/dev/null && pwd -P) || exit 1
      cd -P -- "$d" 2>/dev/null && [ "$(pwd -P)" = "${e%/}/${d##*/}" ] || exit 1
      "$@" . )
}
sp_mkd() {   # sp_mkd PFAD [UID GID] – neuer Ordner (0700): scheitert, wenn dort schon etwas liegt (auch ein Verweis – mkdir folgt ihm nie);
    # Besitzer per chown -h (nie über einen Verweis). Nicht „install -d“: das folgt einem Verweis und setzt Besitzer/Rechte am Ziel
    ( umask 077; mkdir -- "$1" ) || return 1
    [ -z "${2:-}" ] || chown -h -- "$2:$3" "$1"
}
sp_here() { printf '/proc/self/cwd/%s' "${1##*/}"; }   # Name im festgehaltenen Elternordner – jeder Prozess (auch rclone, das relative Pfade absolut macht) löst ihn über seinen Arbeitsordner auf
sp_disp() { case "$1" in /proc/self/cwd/*) printf '%s/%s' "$PWD" "${1#/proc/self/cwd/}" ;; *) printf '%s' "$1" ;; esac; }   # für Meldungen
# ---- Kopieren mit Fortschritt, Prüfen, Probe
SP_RE_STATS='([0-9.]+ ?[A-Za-z]*) / ([0-9.]+ ?[A-Za-z]*), (-|[0-9]{1,3}%), ([0-9.]+ ?[A-Za-z]*/s), ETA ([0-9A-Za-z.-]+)'
SP_RLOG=; SP_LAST_PHASE=
sp_progress_read() {   # sp_progress_read PROTOKOLL PHASE TEXT – Ausgabe von rclone: Fortschritt → Auftrags-Stand (+ status.json alle 30 s), Rest → Protokoll
    local log=$1 line last=-1000 pct
    while IFS= read -r line; do
        if [[ "$line" =~ $SP_RE_STATS ]]; then
            pct=${BASH_REMATCH[3]%\%}; [ "$pct" = - ] && pct=
            sp_job läuft "$3" "$2" "$pct" "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}" "${BASH_REMATCH[4]}" "${BASH_REMATCH[5]}"
            if [ $(( SECONDS - last )) -ge 30 ]; then ( sp_status_write ) >/dev/null 2>&1 || true; last=$SECONDS; fi
        else printf '%s\n' "$line" >> "$log"; fi
    done
    return 0
}
sp_rrun() {   # sp_rrun PHASE TEXT RCLONE-ARGUMENTE… → rclone mit Fortschritt (--stats-one-line); übrige Ausgabe in $SP_RLOG
    local phase=$1 text=$2 rc=0; shift 2
    [ -n "$SP_RLOG" ] && [ -f "$SP_RLOG" ] || SP_RLOG=$(mktemp "${TMPDIR:-/tmp}/gn-speicher-rclone.XXXXXX") || return 1
    : > "$SP_RLOG"
    sp_job läuft "$text" "$phase"
    sp_rc "$@" --stats "$SP_STATS" --stats-one-line --stats-log-level NOTICE 2>&1 | sp_progress_read "$SP_RLOG" "$phase" "$text" || rc=$?
    return $rc
}
sp_rerr() { grep -v '^[[:space:]]*$' "$SP_RLOG" 2>/dev/null | tail -n 2 | sp_mask | tr '\n' ' ' | cut -c1-240; }
sp_outerr() { printf '%s\n' "$1" | grep -v '^[[:space:]]*$' | tail -n 2 | sp_mask | tr '\n' ' ' | cut -c1-240; }
sp_sync() {   # sp_sync QUELLE ZIEL PHASE TEXT – rclone sync: Ziel wird genau wie die Quelle (Löschungen gespiegelt). Ziel ist immer der
              # eigene, vorher leere Bereichs-Ordner auf der Box bzw. ein frischer lokaler Ordner – nie etwas anderes.
    # SP_MAXDEL gesetzt: höchstens so viele Löschungen (eine leere oder falsche Quelle löscht so nie das Ziel leer)
    sp_rrun "$3" "$4" sync "$1" "$2" --links --create-empty-src-dirs --transfers 4 --checkers $SP_RC_CHECKERS --retries 3 --low-level-retries 10 ${SP_MAXDEL:+--max-delete "$SP_MAXDEL"}
}
sp_precopy() {   # sp_precopy QUELLE ZIEL NAME – Vorab-Kopie, Dienste laufen; zweiter Durchlauf nach einem Fehler oder einem langen ersten
    local t0=$SECONDS
    sp_say "Vorab-Kopie (Dienste laufen weiter): $(sp_disp "$1") → $(sp_disp "$2")"
    if sp_sync "$1" "$2" vorab "Vorab-Kopie $3"; then
        [ $(( SECONDS - t0 )) -le "$SP_PRE_REPEAT" ] && return 0
        sp_say "erster Durchlauf dauerte $(( (SECONDS - t0) / 60 )) min – zweiter Durchlauf holt die Änderungen nach (kürzerer Stillstand)"
    else sp_say "⚠ erster Durchlauf mit Fehler ($(sp_rerr)) – zweiter Durchlauf"; fi
    local SP_MAXDEL="" a; a=$(sp_rsize "$2" || true); [ -n "$a" ] && SP_MAXDEL=$(sp_maxdel "${a% *}" "$3")
    sp_sync "$1" "$2" vorab "Vorab-Kopie $3 (2. Durchlauf)" && return 0
    sp_err "Vorab-Kopie fehlgeschlagen: $(sp_rerr)"; return 1
}
sp_rsize() {   # sp_rsize PFAD [SEKUNDEN] → „ANZAHL BYTES“ (rclone size, Links als .rclonelink wie beim Kopieren)
    local j c
    j=$(SP_RC_TO=${2:-0} sp_rc size "$1" --json --links 2>/dev/null | tr -d ' \n') || return 1
    [[ "$j" =~ \"count\":([0-9]+) ]] || return 1; c=${BASH_REMATCH[1]}
    [[ "$j" =~ \"bytes\":([0-9]+) ]] || return 1
    echo "$c ${BASH_REMATCH[1]}"
}
sp_precheck() {   # sp_precheck QUELLE ZIEL ALTER – Prüfsummen aller Dateien, die seit Beginn der Vorab-Kopie (vor ALTER Sekunden) unverändert sind
    local out
    sp_job läuft "prüfe Prüfsummen der Vorab-Kopie (Dienste laufen)" pruefen
    out=$(sp_rc check "$1" "$2" --one-way --links --checkers $SP_RC_CHECKERS --min-age "${3}s" 2>&1) && ! grep -qi 'no common hash' <<<"$out"
}
sp_verify() {   # sp_verify QUELLE ZIEL hash|zeit [FENSTER] – nach dem letzten Abgleich (Dienste angehalten) → SP_VCOUNT SP_VBYTES
                # 1. Anzahl + Bytes beider Seiten gleich; 2. hash: Prüfsummen (nur Dateien, die im FENSTER in Sekunden geändert wurden;
                # leer = alle); ohne gemeinsame Prüfsumme bzw. „zeit“: Größe + Änderungszeit je Datei („sync --dry-run“ findet nichts)
    local a b out
    SP_VCOUNT=; SP_VBYTES=
    sp_job läuft "prüfe Anzahl und Größe" pruefen
    a=$(sp_rsize "$1") && b=$(sp_rsize "$2") || { sp_err "Prüfung: Anzahl/Größe nicht ermittelbar."; return 1; }
    [ "$a" = "$b" ] || { sp_err "Prüfung: Quelle ${a% *} Dateien / ${a#* } B, Ziel ${b% *} Dateien / ${b#* } B – weicht ab."; return 1; }
    SP_VCOUNT=${a% *}; SP_VBYTES=${a#* }
    sp_say "✔ Anzahl + Größe gleich: $SP_VCOUNT Dateien, $(sp_size "$SP_VBYTES")"
    if [ "$3" = hash ]; then
        sp_job läuft "prüfe Prüfsummen$([ -n "${4:-}" ] && echo " (seit der Vorab-Kopie geänderte Dateien)")" pruefen
        if ! out=$(sp_rc check "$1" "$2" --links --checkers $SP_RC_CHECKERS ${4:+--max-age "${4}s"} 2>&1); then
            sp_err "Prüfung (Prüfsumme) fehlgeschlagen: $(sp_outerr "$out")"; return 1
        fi
        if ! grep -qi 'no common hash' <<<"$out"; then sp_say "✔ Prüfsummen gleich"; return 0; fi
        sp_say "⚠ keine gemeinsame Prüfsumme (die Gegenseite liefert keine) – prüfe Größe + Änderungszeit je Datei"
    fi
    sp_job läuft "prüfe Größe + Änderungszeit je Datei" pruefen
    if ! out=$(sp_rc sync "$1" "$2" --dry-run --links --create-empty-src-dirs --checkers $SP_RC_CHECKERS 2>&1); then sp_err "Prüfung (Abgleich ohne Änderung) fehlgeschlagen: $(sp_outerr "$out")"; return 1; fi
    if grep -qE 'Skipped (copy|delete|update|move)' <<<"$out"; then
        sp_err "Prüfung: $(grep -cE 'Skipped (copy|delete|update|move)' <<<"$out") Dateien weichen ab (Größe/Änderungszeit)."; return 1
    fi
    sp_say "✔ Größe + Änderungszeit je Datei gleich"
    return 0
}
sp_toplist() { ( cd -- "$1" 2>/dev/null && find . -mindepth 1 -maxdepth 2 -printf '%P\n' 2>/dev/null | LC_ALL=C sort ) || true; }   # Inhalt (2 Ebenen) – Mount gegen lokal
sp_b_probe() {   # sp_b_probe NAME PFAD UID GID MODUS – vor dem Kopieren genau das spätere Einhängen nachstellen (nur lesen): FUSE unter
                 # $SP_BMNT/.probe-NAME, Bind auf einen leeren, unveränderlichen Probe-Ordner (chmod 000 + chattr +i) neben dem Ziel
    local src="$SP_BMNT/.probe-$1" pr out rc=0 pp
    pr="$(dirname "$2")/.ghostnode-speicher-probe-$1"; pp=$pr
    # Ordner darüber gehören dem Dienst-Benutzer: Probe-Ordner nur im festgehaltenen Elternordner (sp_pin des Aufrufers), Aushängen ohne Verfolgen –
    # sonst legte er dort vorab einen Verweis (z. B. auf /run) und „umount -l“ hängte den aus
    sp_b_guarded "$1" && pr=$(sp_here "$pp")
    sp_job läuft "Probe: Einhängen wie später testen" probe
    sp_say "Probe: FUSE unter $SP_BMNT + Bind neben $2 (kopiert wird erst, wenn das klappt)"
    if [ -e "$pr" ] || [ -L "$pr" ]; then sp_probe_umount "$1" "$pr" "$pp"; sp_immutable "$pr" aus; rmdir "$pr" 2>/dev/null || { sp_err "Probe: $pp ist nicht leer oder kein Ordner – bitte prüfen."; return 1; }; fi
    sp_mounted "$src" && { umount -l "$src" 2>/dev/null || true; }
    if ! install -d -m 700 "$SP_BMNT" "$src" || ! sp_mkd "$pr" "$3" "$4"; then sp_err "Probe: Ordner ließen sich nicht anlegen."; rmdir "$pr" "$src" 2>/dev/null; return 1; fi
    if ! sp_immutable "$pr" an $(sp_b_guarded "$1" && echo pflicht); then sp_immutable "$pr" aus; rmdir "$pr" "$src" 2>/dev/null; sp_err "Probe: Platzhalter nicht sperrbar – nichts kopiert, nichts verändert."; return 1; fi
    out=$(mktemp "${TMPDIR:-/tmp}/gn-speicher-probe.XXXXXX") || return 1
    # Ausgabe in eine Datei, nicht in $(…): der Hintergrund-Teil von --daemon erbt sie, $(…) würde bis zu seinem Ende warten
    # nur für root lesbar (uid/gid 0, umask 077): der Probe-Bind liegt im Ordner des Dienst-Benutzers und zeigt die GANZE Box (alle Bereiche);
    # mit seinen Rechten könnte er dort lesen und – über einen offenen Ordner – nach „umount -l“ weiter lesen
    if ! sp_rc mount "$(sp_rroot)" "$src" --read-only --allow-other --default-permissions --uid 0 --gid 0 --umask 0077 \
            --dir-cache-time 5s --log-level NOTICE --daemon --daemon-wait 60s > "$out" 2>&1 < /dev/null 9>&- || ! sp_mounted "$src"; then
        sp_err "Probe: FUSE-Einhängen unter $src scheitert: $(sp_outerr "$(cat "$out")")"; rc=1
    elif ! mount --no-canonicalize --bind "$src" "$pr" > "$out" 2>&1 || [ "$(findmnt -n -o FSTYPE -M "$pr" 2>/dev/null | head -n 1)" != fuse.rclone ]; then
        sp_err "Probe: Bind auf $pp scheitert: $(sp_outerr "$(cat "$out")")"; rc=1
    fi
    rm -f "$out"
    sp_probe_umount "$1" "$pr" "$pp"
    sp_mounted "$src" && { umount "$src" 2>/dev/null || umount -l "$src" 2>/dev/null || true; }
    sp_immutable "$pr" aus; rmdir "$pr" "$src" 2>/dev/null || true
    if [ "$rc" = 0 ]; then sp_say "✔ Probe: FUSE + Bind klappen"; return 0; fi
    sp_err "Nichts kopiert, nichts verändert. Ursache suchen: dmesg | grep -i 'apparmor=\"DENIED\"' · rclone-Fehler oben"
    return 1
}
sp_probe_umount() {   # sp_probe_umount NAME PFAD ABSOLUT – Probe-Bind lösen (Bereich mit Dienst-Benutzer darüber: ohne Verfolgen)
    if sp_b_guarded "$1"; then sp_umnt_nf "${3%/*}" "${3##*/}" 2>/dev/null || true
    else sp_mounted "$2" && { umount "$2" 2>/dev/null || umount -l "$2" 2>/dev/null || true; }; fi
    return 0
}
sp_b_path_ok() {   # sp_b_path_ok NAME PFAD – nur der erwartete Ordner je Bereich (z. B. nie ein falscher backup_directory aus der Wings-Konfiguration)
    local n=$1 p=$2 d
    d=$(tr -cd '/' <<<"$p" | wc -c)
    [ "$d" -ge 3 ] || { sp_err "Pfad „$p“ ist zu kurz (mindestens drei Ebenen)."; return 1; }
    case "$n" in
        fdroid) [ "${p##*/}" = fdroid ] && { [ -n "${SP_P_FDROID:-}" ] || [ "$p" = "${WEB_DIR:-/var/www/ghostnode}/fdroid" ]; } ;;
        mastodon-medien) [ "${p##*/}" = system ] && { [ -n "${SP_P_MASTODON:-}" ] || [ "$p" = "${MSTDN_DATA:-/var/lib/ghostnode-mastodon}/system" ]; } ;;
        pelican-backups) [[ "$p" == */backups ]] ;;
        pixelfed-medien) [[ "$p" == */storage/app/public ]] && { [ -n "${SP_P_PIXELFED:-}" ] || [ "$p" = "${PXF_DIR:-/var/www/pixelfed}/storage/app/public" ]; } ;;
        *) false ;;
    esac || { sp_err "Pfad „$p“ passt nicht zum Bereich „$n“ – nichts verändert."; return 1; }
    ! sp_b_guarded "$n" || sp_nolink "$p"
}
sp_b_guarded() { [ "$1" = pixelfed-medien ]; }   # Ordner darüber gehören dem Dienst-Benutzer (nicht root): kein Verweis auf dem Weg, auch beim Einhängen
sp_nolink() {   # sp_nolink PFAD – kein Verweis (Symlink) irgendwo auf dem Weg: sonst könnte root über einen gelegten Verweis woanders umbenennen/einhängen
    local r; r=$(readlink -f -- "$1" 2>/dev/null || true)
    [ -n "$r" ] && [ "$r" = "$1" ] || { sp_err "Pfad „$1“ führt über einen Verweis (→ ${r:-?}) – abgelehnt, nichts verändert."; return 1; }
}
sp_pin() {   # sp_pin PFAD – in den Elternordner wechseln und prüfen, dass er wirklich dort liegt: ab dann wirken Namen über sp_here
    # („/proc/self/cwd/public“) genau in diesem Ordner, auch wenn der Dienst-Benutzer später einen Verweis auf dem Weg legt. Nicht „./public“:
    # rclone macht relative Pfade absolut und ginge dann wieder über den ganzen Weg. Den letzten Namen selbst kann er weiter tauschen –
    # deshalb: neue Ordner per sp_mkd, Rechte/Sperre per sp_in, rclone mit --links (ein Verweis als Wurzel scheitert, wird nie verfolgt)
    local d=${1%/*}
    cd -P -- "$d" 2>/dev/null && [ "$(pwd -P)" = "$d" ] || { cd / 2>/dev/null || true; sp_err "Ordner „$d“ lässt sich nicht sicher festhalten (Verweis?) – nichts verändert."; return 1; }
}
sp_submounts() { findmnt -rn -o TARGET 2>/dev/null | awk -v p="$1/" 'index($0 "/", p) == 1 && $0 "/" != p'; }   # Einhängepunkte unterhalb von PFAD
sp_b_mid() { printf '%s:%s' "$(findmnt -n -o ID -M "$2" 2>/dev/null | head -n 1)" "$(findmnt -n -o ID -M "$(sp_b_src "$1")" 2>/dev/null | head -n 1)"; }   # Kennung von Bind + FUSE
sp_close_enough() {   # sp_close_enough "ANZ BYTES (Box)" "ANZ BYTES (lokal)" – lokal darf nur wenig weniger haben (Toleranz: VFS-Cache)
    local rc=${1% *} rb=${1#* } lc=${2% *} lb=${2#* } tc tb
    tc=$(( rc / 100 )); [ "$tc" -ge 100 ] || tc=100
    tb=$(( rb / 100 )); [ "$tb" -ge 104857600 ] || tb=104857600
    [ $(( lc + tc )) -ge "$rc" ] && [ $(( lb + tb )) -ge "$rb" ]
}
sp_sig() {   # Abbruch (HUP/INT/TERM) während eines Umzugs: den zur Phase passenden Rückweg gehen, dann beenden
    trap - HUP INT TERM
    sp_err "Abbruch durch Signal – nehme zurück …"
    [ -z "${SP_UNDO:-}" ] || "$SP_UNDO"
    exit 130
}
sp_b_on() { local rc=0 owd=$PWD; SP_UNDO=; trap sp_sig HUP INT TERM; sp_b_on_run "$1" || rc=$?; trap - HUP INT TERM; SP_UNDO=; cd -- "$owd" 2>/dev/null || cd /; return $rc; }
sp_b_off() { local rc=0 owd=$PWD; SP_UNDO=; trap sp_sig HUP INT TERM; sp_b_off_run "$1" || rc=$?; trap - HUP INT TERM; SP_UNDO=; cd -- "$owd" 2>/dev/null || cd /; return $rc; }
sp_b_on_run() {   # Bereich auf die Box umziehen; Dienste stehen nur für letzten Abgleich, Prüfung und Umschalten still
    local n=$1 p lp la pf rp size free lfree0 lfree1 st alt lst mst u g m list t0 full=1 mark="" sub busy a nw SP_MAXDEL=""
    sp_b_known "$n" || { sp_err "Unbekannter Bereich „$n“ (vorhanden: $(sp_names | tr '\n' ' '))"; return 1; }
    p=$(sp_b_path "$n"); sp_path_ok "$p" || return 1; sp_b_path_ok "$n" "$p" || return 1
    if sp_b_active "$n"; then sp_say "Bereich „$n“ ist schon ausgelagert."; return 0; fi
    [ -d "$p" ] && [ ! -L "$p" ] || { sp_err "Bereich „$n“ gibt es auf diesem Server nicht ($p fehlt)."; return 1; }
    sp_mounted "$p" && { sp_err "$p ist schon ein Einhängepunkt – nichts verändert."; return 1; }
    sub=$(sp_submounts "$p"); [ -z "$sub" ] || { sp_err "Unter $p sind weitere Einhängepunkte ($(head -n 3 <<<"$sub" | tr '\n' ' ')) – so nicht auslagerbar, nichts verändert."; return 1; }
    sp_main_ok || { sp_err "Zusatzspeicher ist nicht eingehängt – zuerst: ghostnode speicher an"; return 1; }
    lp=$p pf=""; if sp_b_guarded "$n"; then sp_pin "$p" || return 1; lp=$(sp_here "$p"); pf=pflicht; fi   # lokale Schritte ab hier über $lp (festgehaltener Elternordner)
    rp=$(sp_rpath "$n")
    sp_measure "$lp"; size=$SP_M; sp_box_space; free=$SP_FREE; lfree0=$(sp_local_free "$(dirname "$p")")
    if [ -z "$size" ] && [ "$SO_TROTZDEM" != 1 ]; then
        sp_err "Größe von $p nicht messbar (Zeitlimit $(( SP_DU_TIMEOUT / 60 )) min) – ohne Platzprüfung nur mit --trotzdem."; sp_job Fehler "Bereich $n: Größe nicht messbar – nichts verändert"; return 1
    fi
    echo "── Bereich „$n“: $p · $(sp_size "$size") · frei auf der Box: $(sp_size "$free") · Kopie $([ -n "$size" ] && sp_eta "$size" || echo "Dauer unbekannt") (Dienste laufen dabei weiter)"
    if [ -n "$size" ] && [[ "$free" =~ ^[0-9]+$ ]] && [ $(( size + size / 20 )) -gt "$free" ]; then sp_err "Zu wenig Platz auf der Box ($(sp_size "$free") frei, nötig ≈ $(sp_size $(( size + size / 20 ))))."; return 1; fi
    list=$(sp_rc lsf --max-depth 1 "$rp" 2>/dev/null || true)
    [ -z "$list" ] || { sp_err "Auf der Box liegt schon etwas unter $rp – bitte prüfen (z. B. Rest eines abgebrochenen Laufs) und dort aufräumen."; return 1; }
    u=$(stat -c %u "$lp"); g=$(stat -c %g "$lp"); m=$(stat -c %a "$lp")
    sp_b_probe "$n" "$p" "$u" "$g" "$m" || { sp_job Fehler "Bereich $n: Einhängen nicht möglich (Probe) – nichts verändert"; return 1; }
    # (a) Vorab-Kopie, Dienste laufen
    sp_u_an_pre() { sp_rc purge "$rp" >/dev/null 2>&1 || true; sp_job Fehler "Bereich $n: abgebrochen – lokal unverändert"; }
    SP_UNDO=sp_u_an_pre
    t0=$SECONDS
    if ! sp_precopy "$lp" "$rp" "$n"; then
        sp_rc purge "$rp" >/dev/null 2>&1 || true
        sp_job Fehler "Bereich $n: Vorab-Kopie fehlgeschlagen – lokal unverändert, Dienste liefen weiter"
        sp_err "Bereich „$n“ NICHT ausgelagert – lokal unverändert, die Dienste liefen die ganze Zeit, die Teilkopie auf der Box ist wieder weg."; return 1
    fi
    if sp_precheck "$lp" "$rp" $(( SECONDS - t0 )); then full=0; sp_say "✔ Prüfsummen der Vorab-Kopie gleich – nach dem Anhalten werden nur noch geänderte Dateien geprüft"
    else sp_say "⚠ Prüfsummen der Vorab-Kopie nicht vollständig prüfbar (Dateien geändert oder keine Prüfsumme) – nach dem Anhalten wird alles geprüft"; fi
    a=$(sp_rsize "$rp" || true); [ -n "$a" ] && SP_MAXDEL=$(sp_maxdel "${a% *}" "$n")
    # (b) Dienste anhalten (und Start sperren), (c) letzter Abgleich, (d) Prüfung
    sp_u_an_stop() { rm -f "$mark"; sp_svcs_start; sp_rc purge "$rp" >/dev/null 2>&1 || true; sp_job Fehler "Bereich $n: abgebrochen – lokal unverändert, Dienste laufen wieder"; }
    SP_UNDO=sp_u_an_stop
    sp_svcs_stop "$n" || { sp_svcs_start; sp_rc purge "$rp" >/dev/null 2>&1 || true; sp_job Fehler "Bereich $n: Dienst ließ sich nicht anhalten – lokal unverändert"; return 1; }
    mark=$(mktemp "$(dirname "$SP_JOB")/.speicher-marke.XXXXXX") || { sp_u_an_stop; return 1; }   # ab hier geschriebene lokale Dateien fehlen auf der Box
    if ! sp_sync "$lp" "$rp" abgleich "letzter Abgleich $n (Dienste angehalten)"; then sp_err "Letzter Abgleich fehlgeschlagen: $(sp_rerr)"; full=fehler
    elif ! sp_verify "$lp" "$rp" hash "$([ "$full" = 0 ] && echo $(( SECONDS - t0 + 120 )))"; then full=fehler; fi
    if [ "$full" = fehler ]; then
        sp_u_an_stop; sp_job Fehler "Bereich $n: Abgleich/Prüfung fehlgeschlagen – lokal unverändert"
        sp_err "Bereich „$n“ NICHT ausgelagert – lokal ist alles unverändert, die Kopie auf der Box ist wieder weg, Dienste laufen wieder."; return 1
    fi
    # (e) umschalten + einhängen – nur, wenn wirklich kein Dienst des Bereichs läuft
    busy=$(sp_b_busy "$n" | tr '\n' ' ')
    if [ -n "$busy" ]; then sp_err "Trotz Sperre läuft: $busy– nicht umgeschaltet, zurückgerollt."; sp_u_an_stop; return 1; fi
    sp_job läuft "Bereich $n: umschalten und einhängen" umschalten
    lst=$(sp_toplist "$lp")
    st=$(date +%Y%m%d-%H%M%S); alt="$p.vor-speicher-$st"; la=$alt; [ "$lp" = "$p" ] || la=$(sp_here "$alt")
    SP_B_PATH=$p; SP_B_UID=$u; SP_B_GID=$g; SP_B_MODE=$m; SP_B_SINCE=$(date +%s); SP_B_SIZE=$SP_VBYTES
    sp_switch_back() {   # Umschalten rückgängig: Einhängen weg, lokaler Ordner zurück, Kopie auf der Box weg
        sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
        sp_b_umount "$n" "$p"
        rm -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service"; sp_systemctl daemon-reload || true
        if [ -d "$la" ]; then
            sp_immutable "$lp" aus; rmdir "$lp" 2>/dev/null || true
            if mv -T "$la" "$lp"; then sp_journal_clear; else sp_err "ACHTUNG: lokale Daten liegen noch in $alt – bitte von Hand zurückbenennen (ghostnode speicher status)."; fi
        else sp_journal_clear; fi
        rm -f "$SP_B_D/$n.conf" "$mark"
        sp_svcs_start   # erst die Dienste, dann das (bei vielen Dateien lange) Aufräumen der Box
        sp_rc purge "$(sp_rpath "$n")" >/dev/null 2>&1 || true
        sp_job Fehler "Bereich $n: Umschalten fehlgeschlagen – zurückgerollt"
    }
    sp_journal_write "$n" an "$p" "$alt" || { sp_err "Journal ($SP_JOURNAL) ließ sich nicht schreiben – nicht umgeschaltet."; sp_u_an_stop; return 1; }
    SP_UNDO=sp_switch_back
    mv -T "$lp" "$la" || { sp_err "Umbenennen fehlgeschlagen – nichts umgeschaltet."; sp_journal_clear; sp_u_an_stop; return 1; }
    if ! sp_mkd "$lp" "$u" "$g"; then sp_err "Leerer Ordner $p ließ sich nicht anlegen."; sp_switch_back; return 1; fi
    sp_immutable "$lp" an $pf || { sp_switch_back; return 1; }
    install -d -m 700 "$SP_CACHE_D"; install -d -m 700 "$SP_BMNT"
    sp_b_unit_text "$n" | sp_write_file "$SP_UNIT_DIR/$(sp_unit_of "$n").service" 644 || { sp_err "Dienst-Datei ließ sich nicht schreiben."; sp_switch_back; return 1; }
    sp_systemctl daemon-reload || true
    if ! sp_systemctl enable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || ! sp_b_ok "$n"; then
        sp_err "Bereich ließ sich nicht einhängen – zurückgerollt (journalctl -u $(sp_unit_of "$n"))."; sp_switch_back; return 1
    fi
    mst=$(sp_toplist "$lp")
    if [ "$mst" != "$lst" ]; then sp_err "Inhalt über den Mount ($(grep -c . <<<"$mst") Einträge) ≠ lokal ($(grep -c . <<<"$lst")) – zurückgerollt."; sp_switch_back; return 1; fi
    sp_b_save "$n" || { sp_err "Zustand ließ sich nicht speichern."; sp_switch_back; return 1; }
    sp_dropins "$n" an; sp_systemctl daemon-reload || true
    sp_journal_clear
    # (f) Dienste starten
    SP_UNDO=sp_svcs_start
    sp_svcs_start
    SP_UNDO=
    # nach dem letzten Abgleich lokal geschrieben (z. B. ein Container mit dem alten Ordner)? → lokale Kopie NICHT löschen
    nw=$(find "$la" -mindepth 1 -newer "$mark" -print -quit 2>/dev/null || true); rm -f "$mark"
    lfree1=$(sp_local_free "$(dirname "$p")")
    if [ -n "$nw" ]; then
        warn "Bereich „$n“ ist ausgelagert, aber nach dem letzten Abgleich wurde lokal geschrieben (z. B. $nw) – diese Dateien fehlen auf der Box. Lokale Kopie bleibt: $alt (bitte vergleichen, dann löschen)."
        sp_job Fehler "Bereich $n ausgelagert, aber nach dem Abgleich lokal geschrieben – lokale Kopie bleibt in $alt"; return 1
    fi
    if [ "$SO_KEEP" = 1 ]; then sp_say "Lokale Kopie bleibt (--lokal-behalten): $alt"
    else [[ "$alt" == "$p".vor-speicher-* ]] && rm -rf --one-file-system -- "$la"; lfree1=$(sp_local_free "$(dirname "$p")"); fi
    ok "Bereich „$n“ ausgelagert: $SP_VCOUNT Dateien, $(sp_size "$SP_VBYTES") → $rp · lokal frei vorher $(sp_size "$lfree0"), jetzt $(sp_size "$lfree1")"
    sp_job ok "Bereich $n ausgelagert"
    return 0
}
sp_b_off_run() {   # Bereich zurück auf die lokale Platte; Dienste stehen nur für letzten Abgleich, Prüfung und Umschalten still
    local n=$1 p lp ln pf rsize lfree st new a rr mid0 need busy SP_MAXDEL=""
    sp_b_known "$n" || { sp_err "Unbekannter Bereich „$n“"; return 1; }
    sp_b_active "$n" || { sp_say "Bereich „$n“ ist nicht ausgelagert."; return 0; }
    sp_b_load "$n" || return 1
    p=$SP_B_PATH; sp_b_path_ok "$n" "$p" || return 1
    lp=$p pf=""; if sp_b_guarded "$n"; then sp_pin "$p" || return 1; lp=$(sp_here "$p"); pf=pflicht; fi   # lokale Schritte über den festgehaltenen Elternordner
    if ! sp_b_ok "$n"; then sp_systemctl restart "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; fi
    sp_b_ok "$n" || { sp_err "Bereich „$n“ ist nicht erreichbar – zuerst den Zusatzspeicher reparieren (ghostnode speicher status)."; return 1; }
    mid0=$(sp_b_mid "$n" "$p")
    sp_say "messe Größe von $(sp_rpath "$n") …"; sp_job läuft "messe Größe von $n" messen
    rsize=$SP_B_SIZE; a=$(sp_rsize "$(sp_rpath "$n")" "$SP_DU_TIMEOUT" || true); [ -n "$a" ] && rsize=${a#* }
    [[ "$rsize" =~ ^[0-9]+$ ]] || rsize=
    if [ -z "$rsize" ] && [ "$SO_TROTZDEM" != 1 ]; then sp_err "Größe auf der Box nicht messbar – ohne Platzprüfung nur mit --trotzdem."; return 1; fi
    lfree=$(sp_local_free "$(dirname "$p")")
    echo "── Bereich „$n“ zurückholen: $(sp_size "$rsize") → $p · lokal frei: $(sp_size "$lfree") · Kopie $(sp_eta "${rsize:-0}") (Dienste laufen dabei weiter)"
    need=$(( ${rsize:-0} + ${rsize:-0} / 10 + SP_LOCAL_RESERVE ))
    if [[ "$lfree" =~ ^[0-9]+$ ]] && [ "$need" -gt "$lfree" ]; then sp_err "Zu wenig Platz auf der lokalen Platte ($(sp_size "$lfree") frei, nötig $(sp_size "$need") – Daten + 10 % + $(sp_size "$SP_LOCAL_RESERVE") Reserve)."; return 1; fi
    st=$(date +%Y%m%d-%H%M%S); new="$p.zurueck-$st"; ln=$new; [ "$lp" = "$p" ] || ln=$(sp_here "$new")
    sp_mkd "$ln" || { sp_err "Ordner $new ließ sich nicht anlegen (liegt dort schon etwas?) – nichts verändert."; return 1; }
    # (a) Vorab-Kopie über den eingehängten Bereich (nicht direkt von der Box: der VFS-Cache kann noch nicht hochgeladene Änderungen halten)
    sp_u_off_pre() { [[ "$new" == "$p".zurueck-* ]] && rm -rf --one-file-system -- "$ln"; sp_job Fehler "Bereich $n: abgebrochen – bleibt ausgelagert"; }
    SP_UNDO=sp_u_off_pre
    if ! sp_precopy "$lp" "$ln" "$n"; then
        sp_u_off_pre; sp_job Fehler "Bereich $n: Zurückholen fehlgeschlagen – bleibt ausgelagert, Dienste liefen weiter"
        sp_err "Bereich „$n“ bleibt ausgelagert – nichts verändert."; return 1
    fi
    a=$(sp_rsize "$ln" || true); [ -n "$a" ] && SP_MAXDEL=$(sp_maxdel "${a% *}" "$n")
    # (b) Dienste anhalten (Start gesperrt), (c) letzter Abgleich, (d) Prüfung – nur, solange derselbe Mount steht
    sp_u_off_stop() { [[ "$new" == "$p".zurueck-* ]] && rm -rf --one-file-system -- "$ln"; sp_svcs_start; sp_job Fehler "Bereich $n: abgebrochen – bleibt ausgelagert, Dienste laufen wieder"; }
    SP_UNDO=sp_u_off_stop
    sp_svcs_stop "$n" || { sp_u_off_stop; sp_job Fehler "Bereich $n: Dienst ließ sich nicht anhalten – bleibt ausgelagert"; return 1; }
    sp_b_same() { sp_b_ok "$n" && [ "$(sp_b_mid "$n" "$p")" = "$mid0" ] || { sp_err "Der Bereich ist nicht mehr derselbe Mount (getrennt oder neu eingehängt) – $p zeigt dann nicht die Box."; return 1; }; }
    a=ok
    if ! sp_b_same; then a=fehler
    elif ! sp_sync "$lp" "$ln" abgleich "letzter Abgleich $n (Dienste angehalten)"; then sp_err "Letzter Abgleich fehlgeschlagen: $(sp_rerr)"; a=fehler
    elif ! sp_b_same; then a=fehler
    elif ! sp_verify "$lp" "$ln" zeit; then a=fehler
    elif ! sp_b_same; then a=fehler
    elif [ "${SP_VCOUNT:-0}" = 0 ] && [[ "$SP_B_SIZE" =~ ^[1-9][0-9]*$ ]]; then sp_err "Der Bereich zeigt 0 Dateien, ausgelagert waren $(sp_size "$SP_B_SIZE") – abgebrochen."; a=fehler
    else
        rr=$(sp_rsize "$(sp_rpath "$n")" || true)
        if [ -z "$rr" ]; then sp_err "Anzahl/Größe auf der Box nicht ermittelbar – abgebrochen."; a=fehler
        elif ! sp_close_enough "$rr" "$SP_VCOUNT $SP_VBYTES"; then sp_err "Box (${rr% *} Dateien, $(sp_size "${rr#* }")) und lokale Kopie ($SP_VCOUNT Dateien, $(sp_size "$SP_VBYTES")) passen nicht zusammen – abgebrochen."; a=fehler; fi
    fi
    if [ "$a" = fehler ]; then
        sp_u_off_stop; sp_job Fehler "Bereich $n: Zurückholen fehlgeschlagen – bleibt ausgelagert"
        sp_err "Bereich „$n“ bleibt ausgelagert – nichts verändert."; return 1
    fi
    busy=$(sp_b_busy "$n" | tr '\n' ' ')
    if [ -n "$busy" ]; then sp_err "Trotz Sperre läuft: $busy– nicht umgeschaltet."; sp_u_off_stop; return 1; fi
    # (e) umschalten
    sp_job läuft "Bereich $n: umschalten" umschalten
    sp_off_back() {   # Umschalten gescheitert/abgebrochen, bevor die lokale Kopie an ihrem Platz war: wieder einhängen, Kopie bleibt in $new
        # Signal genau nach dem gelungenen „mv“: die Daten liegen schon in $p – dann fertig machen, nie darüber einhängen
        if [ ! -d "$ln" ] && [ -d "$lp" ] && ! sp_mounted "$p"; then sp_off_finish; return 0; fi
        [ -d "$lp" ] || sp_mkd "$lp" "$SP_B_UID" "$SP_B_GID"
        if sp_immutable "$lp" an $pf; then sp_systemctl enable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; fi   # ohne Sperre nie einhängen
        sp_b_ok "$n" && sp_journal_clear
        sp_svcs_start; sp_job Fehler "Bereich $n: Umschalten fehlgeschlagen – bleibt ausgelagert, lokale Kopie in $new"
    }
    sp_off_finish() {   # lokale Kopie ist schon an ihrem Platz: aufräumen und fertig machen
        rm -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service"; sp_dropins "$n" aus; sp_systemctl daemon-reload || true
        [ ! -f "$SP_B_D/$n.conf" ] || mv -f "$SP_B_D/$n.conf" "$SP_B_D/$n.conf.zurueck-$st"
        [[ "$n" =~ ^[a-z][a-z0-9-]+$ ]] && rm -rf --one-file-system -- "${SP_CACHE_D:?}/$n"   # Cache des Bereichs (alles ist jetzt lokal)
        rmdir "$(sp_b_src "$n")" 2>/dev/null || true
        sp_journal_clear; sp_svcs_start
        sp_box_to_alt "$n" "$st"
    }
    sp_in "$ln" chown -R "$SP_B_UID:$SP_B_GID" && sp_in "$ln" chmod "$SP_B_MODE" || warn "Besitzer/Rechte von $new ließen sich nicht ganz setzen."
    sp_journal_write "$n" aus "$p" "$new" || { sp_err "Journal ($SP_JOURNAL) ließ sich nicht schreiben – nicht umgeschaltet."; sp_u_off_stop; return 1; }
    SP_UNDO=sp_off_back
    sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
    sp_b_umount "$n" "$p"
    sp_immutable "$lp" aus
    if ! rmdir "$lp" 2>/dev/null || ! mv -T "$ln" "$lp"; then
        sp_err "Umschalten fehlgeschlagen – Bereich wird wieder eingehängt, die lokale Kopie bleibt in $new."; sp_off_back; return 1
    fi
    SP_UNDO=sp_off_finish
    sp_off_finish
    SP_UNDO=
    ok "Bereich „$n“ ist wieder lokal: $p ($SP_VCOUNT Dateien, $(sp_size "$SP_VBYTES"))"
    sp_job ok "Bereich $n zurückgeholt"
    return 0
}
sp_list_row() {   # sp_list_row NAME – eine Zeile der Liste; unbekannte Größe (Zeitlimit, nicht lesbar) → „?“
    local n=$1 p st sz sh
    p=$(sp_b_path "$n" 2>/dev/null || true)
    if sp_b_active "$n" && sp_b_load "$n" 2>/dev/null; then sz=$SP_B_SIZE; if sp_b_ok "$n"; then st="ausgelagert"; else st="⚠ getrennt"; fi; sh=$(sp_size "$sz")
    elif sp_b_installed "$n"; then st="lokal"; sz=$(sp_du "$p" "$SP_DU_LIST" </dev/null); [ -n "$sz" ] && sh=$(sp_size "$sz") || sh="?"   # kurz: „status“ misst nie lange
    else st="–"; sh="–"; fi
    printf '  %-17s %-12s %-10s %-44s %s\n' "$n" "$st" "$sh" "${p:-?}" "$(sp_b_field "$n" 2)"
}
sp_list() {   # ghostnode speicher bereich liste – jede Zeile für sich (eigene Subshell, stdin zu): ein Fehler in einem Bereich bricht nie die Liste ab
    sp_load
    local n names
    echo "Bereiche des Zusatzspeichers"
    printf '  %-17s %-12s %-10s %-44s %s\n' Name Zustand Größe Pfad Beschreibung
    names=$(sp_names)
    for n in $names; do
        ( sp_list_row "$n" ) </dev/null 2>/dev/null || printf '  %-17s %-12s %-10s %-44s %s\n' "$n" "?" "?" "?" "$(sp_b_field "$n" 2)"
    done
    echo "  Nie ausgelagert: Datenbanken, Mail, /var/backups/ghostnode. Auslagern: ghostnode speicher bereich an NAME|alle · zurück: … aus NAME|alle"
}
sp_bg_ok() { [ -z "${GN_SP_BG:-}" ] && command -v systemd-run >/dev/null 2>&1 && [ -d "$SP_SD_DIR" ]; }
sp_bg() {   # Auftrag im Hintergrund (systemd-run) – kehrt sofort zurück; Stand in $SP_JOB / status.json. „systemctl stop“ des Auftrags
    # schickt SIGTERM: der Lauf nimmt dann zurück (sp_sig) – dafür bis zu 15 min Zeit
    sp_systemctl is-active --quiet "$SP_JOB_UNIT" 2>/dev/null && die "Es läuft schon ein Zusatzspeicher-Auftrag im Hintergrund."
    sp_lock_free || die "Es läuft schon ein Zusatzspeicher-Auftrag – bitte warten (ghostnode speicher status)."
    sp_job läuft "gestartet: bereich $*"
    systemd-run --unit="$SP_JOB_UNIT" --collect --quiet -p TimeoutStopSec=900 --setenv=GN_SP_BG=1 -- bash "$(readlink -f "$0")" speicher bereich "$@" --ja >/dev/null \
        || die "Hintergrund-Auftrag ließ sich nicht starten."
    ok "Läuft im Hintergrund – Stand: ghostnode speicher status bzw. Zentrale → 💾 Backup & Speicher · mitlesen: journalctl -fu $SP_JOB_UNIT · abbrechen (mit Rücknahme): systemctl stop $SP_JOB_UNIT"
    return 0
}
sp_bereich_names() {   # sp_bereich_names an|aus NAME|alle → SP_NAMES
    local x; SP_NAMES=()
    if [ "$2" != alle ]; then SP_NAMES=("$2"); return 0; fi
    while IFS= read -r x; do
        if [ "$1" = an ]; then sp_b_installed "$x" && ! sp_b_active "$x" && SP_NAMES+=("$x"); else sp_b_active "$x" && SP_NAMES+=("$x"); fi
    done < <(sp_names)
    return 0
}
sp_bereich() {   # ghostnode speicher bereich an|aus NAME|alle – lange Umzüge laufen von sich aus im Hintergrund (--vordergrund: hier)
    local what=${1:-} n=${2:-} names=() x rc=0 done=() size tot=0 a
    case "$what" in an|aus) ;; *) die "Aufruf: ghostnode speicher bereich liste | an NAME|alle | aus NAME|alle [--ja] [--lokal-behalten] [--trotzdem] [--vordergrund]" ;; esac
    [ -n "$n" ] || die "Name fehlt – ghostnode speicher bereich liste"
    [ "$n" = alle ] || sp_b_known "$n" || die "Unbekannter Bereich „$n“ (vorhanden: $(sp_names | tr '\n' ' ')alle)"
    sp_ready || exit 1
    [ "$what" = an ] && [ "$SP_ON" != 1 ] && die "Zusatzspeicher ist aus – zuerst: ghostnode speicher an"
    declare -F spi_running >/dev/null && spi_running && die "Es läuft gerade ein Import aus einer Cloud (ghostnode speicher import status) – Umzüge danach."
    if sp_bg_ok && { [ "$SO_BG" = 1 ] || [ "$SO_FG" != 1 ]; }; then
        sp_bereich_names "$what" "$n"; names=(${SP_NAMES[@]+"${SP_NAMES[@]}"})
        [ "${#names[@]}" -gt 0 ] || { sp_say "Nichts zu tun – $([ "$what" = an ] && echo "keine lokalen Bereiche auf diesem Server" || echo "kein Bereich ausgelagert")."; return 0; }
        if [ "$SO_JA" != 1 ]; then
            [ -t 0 ] || die "Ohne Terminal nur mit --ja (Daten werden verschoben)."
            read -r -p "  $([ "$what" = an ] && echo Auslagern || echo Zurückholen): ${names[*]} – läuft im Hintergrund (Vorab-Kopie bei laufenden Diensten, kurzer Stillstand am Ende; hier bleiben: --vordergrund). Weiter? [j/N]: " a
            case "$a" in j|J|ja|y|yes) ;; *) echo "  Abgebrochen – nichts verändert."; return 0 ;; esac
        fi
        local extra=(); [ "$SO_KEEP" = 1 ] && extra+=(--lokal-behalten); [ "$SO_TROTZDEM" = 1 ] && extra+=(--trotzdem)
        sp_bg "$what" "$n" ${extra[@]+"${extra[@]}"}
        return 0
    fi
    sp_lock || exit 1
    if [ "$n" = alle ]; then
        sp_bereich_names "$what" alle; names=(${SP_NAMES[@]+"${SP_NAMES[@]}"})
        [ "${#names[@]}" -gt 0 ] || { sp_say "Nichts zu tun – $([ "$what" = an ] && echo "keine lokalen Bereiche auf diesem Server" || echo "kein Bereich ausgelagert")."; return 0; }
        sp_box_space
        echo "$([ "$what" = an ] && echo "Auslagern" || echo "Zurückholen") – der Reihe nach, beim ersten Fehler wird angehalten:"
        printf '  %-17s %-10s %-14s %s\n' Bereich Größe "Frei (Box)" Dauer
        for x in "${names[@]}"; do
            if [ "$what" = an ]; then sp_measure "$(sp_b_path "$x")"; size=$SP_M; else sp_b_load "$x" >/dev/null 2>&1 || true; size=${SP_B_SIZE:-}; fi
            [[ "$size" =~ ^[0-9]+$ ]] && tot=$(( tot + size ))
            printf '  %-17s %-10s %-14s %s\n' "$x" "$(sp_size "$size")" "$(sp_size "$SP_FREE")" "$(sp_eta "$size")"
        done
        printf '  %-17s %-10s %-14s %s\n' gesamt "$(sp_size "$tot")" "" "$(sp_eta "$tot")"
        if [ "$what" = an ] && [[ "$SP_FREE" =~ ^[0-9]+$ ]] && [ $(( tot + tot / 20 )) -gt "$SP_FREE" ]; then sp_err "Zu wenig Platz auf der Box für alle zusammen – einzeln auslagern: ghostnode speicher bereich an NAME"; return 1; fi
    else names=("$n"); fi
    if [ "$SO_JA" != 1 ]; then
        [ -t 0 ] || die "Ohne Terminal nur mit --ja (Daten werden verschoben)."
        read -r -p "  $([ "$what" = an ] && echo Auslagern || echo Zurückholen): ${names[*]} – Dienste halten dabei kurz an. Weiter? [j/N]: " a
        case "$a" in j|J|ja|y|yes) ;; *) echo "  Abgebrochen – nichts verändert."; return 0 ;; esac
    fi
    SP_RLOG=$(mktemp "${TMPDIR:-/tmp}/gn-speicher-rclone.XXXXXX") || exit 1
    local why=""
    for x in "${names[@]}"; do
        SP_LASTERR=
        if [ "$what" = an ]; then sp_b_on "$x" < /dev/null || rc=1; else sp_b_off "$x" < /dev/null || rc=1; fi
        sp_status_write || true
        if [ "$rc" != 0 ]; then   # Grund des Bereichs (Auftrags-Stand) merken – die Zusammenfassung unten darf ihn nicht überschreiben
            why=$SP_LASTERR; [ -n "$why" ] || why=$(sed -n 's/^msg=//p' "$SP_JOB" 2>/dev/null | head -n 1 || true); break
        fi
        done+=("$x")
    done
    rm -f "$SP_RLOG"; SP_RLOG=
    if [ "$n" != alle ] && [ "$rc" != 0 ] && ! grep -qx 'state=Fehler' "$SP_JOB" 2>/dev/null; then sp_job Fehler "Bereich $x: ${why:-nicht umgezogen}"; fi   # früher Abbruch ohne eigenen Stand
    if [ "$n" = alle ]; then
        [ "${#done[@]}" -gt 0 ] && sp_say "Fertig: ${done[*]}"
        if [ "$rc" != 0 ]; then
            local rest; rest=$(for y in "${names[@]}"; do [[ " ${done[*]-} $x " == *" $y "* ]] || printf '%s ' "$y"; done)
            sp_err "Angehalten bei „$x“$([ -n "$rest" ] && echo " – nicht mehr bearbeitet: $rest")"
        fi
        [ "$rc" = 0 ] && sp_job ok "alle Bereiche: $what fertig (${done[*]})" || sp_job Fehler "alle Bereiche: angehalten bei $x (${why:-Grund: journalctl -u $SP_JOB_UNIT}); fertig: ${done[*]-keiner}"
    fi
    return $rc
}

# ---- Wächter, Prüfung, Status
sp_watch() {   # alle 5 min (ghostnode-watchdog): Box + Bereiche eingehängt? sonst neu einhängen und abhängige Dienste neu starten
    sp_load
    [ -f "$SP_CONF" ] || return 0
    local rc=0 n s
    if ! sp_lock_free; then   # ein Umzug läuft: er hängt selbst ein/aus – der Wächter darf ihm nicht dazwischen einhängen
        echo "Zusatzspeicher: Auftrag läuft – Wächter wartet"; sp_status_write || true; return 0
    fi
    # „läuft“ ohne Sperre (Auftrag abgestürzt oder hart beendet) → als Fehler markieren, sonst sperrt die Zentrale weitere Aufträge
    if [ -r "$SP_JOB" ] && grep -qx 'state=läuft' "$SP_JOB"; then
        local jt; jt=$(sed -n 's/^time=//p' "$SP_JOB" | head -n 1)
        if [[ "$jt" =~ ^[0-9]+$ ]] && [ $(( $(date +%s) - jt )) -gt 300 ]; then
            echo "Zusatzspeicher: Auftrag ohne Sperre seit $(( ($(date +%s) - jt) / 60 )) min – als abgebrochen markiert"
            sp_job Fehler "Auftrag abgebrochen ($(sed -n 's/^msg=//p' "$SP_JOB" | head -n 1 | cut -c1-120)) – Stand prüfen: ghostnode speicher status, journalctl -u $SP_JOB_UNIT"
        fi
    fi
    # unterbrochenes Umschalten: diesen Bereich nicht anfassen (Hinweis zur Wiederherstellung), Box und andere Bereiche wie immer
    local jn=""
    if [ -r "$SP_JOURNAL" ]; then
        jn=$(sed -n 's/^name=//p' "$SP_JOURNAL" | head -n 1); sp_b_known "$jn" || jn=-
        echo "Zusatzspeicher: ⚠ $(sp_journal_hint | tr '\n' ' ')"; rc=1
    fi
    # Start-Sperre eines abgestürzten Umzugs (kein Auftrag hält die Sperre, kein Journal → lokal ist alles am alten Platz): weg, Dienste starten
    for n in $(sp_names); do
        [ "$n" = "$jn" ] && continue
        local b x
        for b in $(sp_b_field "$n" 3); do
            [ -f "$SP_RUN_UNIT_DIR/$b.service.d/zz-ghostnode-speicher-umzug.conf" ] || continue
            echo "Zusatzspeicher: Start-Sperre von $b (abgebrochener Umzug „$n“) entfernt"; rc=1
            sp_svcs_block "$n" aus
            for x in $(sp_b_field "$n" 3); do sp_svc_exists "$x" && ! sp_svc_active "$x" && { sp_systemctl start "$x" || true; }; done
            break
        done
        # Wartung einer App, die ein abgestürzter Umzug gesetzt hat (Marke der App), wieder aufheben – nie beim unterbrochenen Umschalten
        sp_b_hold "$n" aus >/dev/null 2>&1 || true
    done
    if [ "$SP_ON" != 1 ]; then sp_status_write || true; return $rc; fi   # aus (auch „aus --trotzdem“): nichts neu einhängen
    if ! sp_main_ok; then
        echo "Zusatzspeicher nicht eingehängt – Neustart: $SP_UNIT"; sp_systemctl restart "$SP_UNIT.service" >/dev/null 2>&1 || true; rc=1
    fi
    while IFS= read -r n; do
        [ -n "$n" ] && [ "$n" != "$jn" ] || continue
        if ! sp_b_ok "$n"; then
            echo "Bereich $n nicht eingehängt – Neustart: $(sp_unit_of "$n")"; rc=1
            sp_systemctl restart "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
            sp_b_ok "$n" || continue
            # Dienste mit Requires= auf den Bereich sind ohne Mount nicht gestartet: eingeschaltete jetzt starten
            for s in $(sp_b_field "$n" 3); do
                sp_svc_active "$s" || ! sp_systemctl is-enabled --quiet "$s" 2>/dev/null || { echo "  $s gestartet (wartete auf den Bereich)"; sp_systemctl start "$s" || true; }
            done
        fi
        # Dienste, die älter sind als der Mount des Bereichs, sehen noch den alten (toten) Mount → neu starten
        local tm ts; tm=$(sp_systemctl show -p ActiveEnterTimestampMonotonic --value "$(sp_unit_of "$n").service" 2>/dev/null || true)
        [[ "$tm" =~ ^[0-9]+$ ]] || continue
        for s in $(sp_b_field "$n" 3); do
            sp_svc_active "$s" || continue
            ts=$(sp_systemctl show -p ActiveEnterTimestampMonotonic --value "$s" 2>/dev/null || true)
            [[ "$ts" =~ ^[0-9]+$ ]] && [ "$ts" -lt "$tm" ] || continue
            echo "  $s neu gestartet (lief schon vor dem jetzigen Mount von „$n“ – sähe sonst den alten)"; sp_systemctl restart "$s" || true; rc=1
        done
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
    sp_media_check
    return 0
}
# ---- Standard „Medien auf der Box“ (Besitzerin 2026-12-12): Mastodon- und Pixelfed-Medien liegen bei einer neuen Einrichtung gleich auf der
# Storage Box, wenn der Zusatzspeicher eingerichtet, an und eingehängt ist. Bestehende lokale Medien zieht nie ein Update still um – nur ein
# Hinweis mit dem Befehl. Abwahl je App: --medien=lokal (in deren Einstellungen gespeichert, dann kein Hinweis).
sp_b_app() {   # sp_b_app NAME – ist die App dieses Bereichs eingerichtet? (Bereiche mit Standard „auf die Box“)
    case "$1" in
        mastodon-medien) declare -F mstdn_installed >/dev/null && mstdn_installed ;;
        pixelfed-medien) declare -F pxf_installed >/dev/null && pxf_installed ;;
        *) return 1 ;;
    esac
}
sp_b_optout() {   # sp_b_optout NAME – Medien bewusst lokal (--medien=lokal bei install/update der App)?
    case "$1" in
        mastodon-medien) grep -qx "MSTDN_MEDIEN='lokal'" "${MSTDN_CONF:-$CONF_DIR/mastodon.conf}" 2>/dev/null ;;
        pixelfed-medien) grep -qx "PXF_MEDIEN='lokal'" "${PXF_CONF:-$CONF_DIR/pixelfed.conf}" 2>/dev/null ;;
        *) return 1 ;;
    esac
}
sp_box_ready() { ( sp_ready >/dev/null 2>&1 && [ "$SP_ON" = 1 ] && sp_main_ok ); }   # eingerichtet, an und eingehängt (still)
sp_media_hint() {   # sp_media_hint NAME – Text: Medien liegen lokal (je nach Zustand des Zusatzspeichers)
    local app=Mastodon opt="ghostnode mastodon install --medien=lokal"
    [ "$1" = pixelfed-medien ] && { app=Pixelfed; opt="ghostnode pixelfed install --medien=lokal"; }
    sp_load
    if [ ! -f "$SP_CONF" ]; then
        echo "$app: Medien liegen lokal – Storage Box einrichten: ghostnode speicher einrichten --host=uNNNNN-sub2.your-storagebox.de --user=uNNNNN-sub2, ghostnode speicher test, ghostnode speicher an, dann ghostnode speicher bereich an $1 (bewusst lokal: $opt)"
    elif [ "$SP_ON" != 1 ] || ! sp_main_ok; then
        echo "$app: Medien liegen lokal – Zusatzspeicher ist $([ "$SP_ON" = 1 ] && echo "nicht eingehängt (ghostnode speicher status)" || echo "aus (ghostnode speicher an)"), dann ghostnode speicher bereich an $1 (bewusst lokal: $opt)"
    else
        echo "$app: Medien liegen lokal – auf die Storage Box: ghostnode speicher bereich an $1 ($app hält dabei kurz an; bewusst lokal: $opt)"
    fi
}
sp_app_media() {   # sp_app_media NAME neu|pflege – von „ghostnode mastodon|pixelfed install/update“: neu + Box bereit + Ordner klein → gleich auf die Box
    # (normaler, sicherer Ablauf: Probe, Kopie, Prüfung, Bind, Drop-ins); sonst nur ein Hinweis. Gibt immer 0 zurück – die Einrichtung läuft weiter.
    local n=$1 mode=${2:-pflege} p sz
    sp_b_known "$n" || return 0
    if sp_b_active "$n"; then
        sp_b_ok "$n" || warn "Zusatzspeicher-Bereich „$n“ ist ausgelagert, aber NICHT erreichbar – Uploads scheitern, bis er wieder eingehängt ist (ghostnode speicher status)."
        return 0
    fi
    if sp_b_optout "$n"; then sp_say "Medien bleiben lokal (--medien=lokal)"; return 0; fi
    p=$(sp_b_path "$n") || return 0
    if [ "$mode" != neu ] || ! sp_box_ready; then warn "$(sp_media_hint "$n")"; return 0; fi
    sz=$(sp_du "$p" 60)
    if [ -z "$sz" ] || [ "$sz" -gt "$SP_AUTO_MAX" ]; then
        warn "Medien-Ordner $p enthält schon $(sp_size "$sz") – nicht automatisch umgezogen. $(sp_media_hint "$n")"; return 0
    fi
    if ! sp_lock_free; then warn "Es läuft schon ein Zusatzspeicher-Auftrag – Medien bleiben vorerst lokal. Danach: ghostnode speicher bereich an $n"; return 0; fi
    sp_say "Medien gleich auf die Storage Box (Bereich „$n“, Standard) …"
    if ( sp_auto_on "$n" ); then ok "Medien liegen auf der Storage Box (Bereich „$n“, eingehängt unter $p)"
    else warn "Medien NICHT auf die Storage Box gebracht – sie liegen vorerst lokal (nichts verloren). Ursache oben; erneut: ghostnode speicher bereich an $n"; fi
    sp_status_write >/dev/null 2>&1 || true
    return 0
}
sp_auto_on() {   # in einer Subshell: Sperre nur für diesen Umzug (endet mit der Subshell)
    sp_lock || return 1
    SP_RLOG=$(mktemp "${TMPDIR:-/tmp}/gn-speicher-rclone.XXXXXX") || return 1
    local rc=0; SO_KEEP=0; sp_b_on "$1" < /dev/null || rc=$?
    rm -f "$SP_RLOG"; SP_RLOG=
    [ "$rc" = 0 ] || ! grep -qx 'state=läuft' "$SP_JOB" 2>/dev/null || sp_job Fehler "Bereich $1: ${SP_LASTERR:-nicht umgezogen}"
    return $rc
}
sp_media_check() {   # für „ghostnode check“: App eingerichtet, Zusatzspeicher an, Bereich aus, nicht abgewählt → Warnung
    local n
    [ "$SP_ON" = 1 ] || return 0
    for n in mastodon-medien pixelfed-medien; do
        sp_b_app "$n" && ! sp_b_active "$n" && ! sp_b_optout "$n" && warn "$(sp_media_hint "$n")"
    done
    return 0
}
sp_phase_text() {   # Phase → Text (gleiche Liste wie inc/admin/speicher_card.php)
    case "$1" in messen) echo "Größe messen" ;; probe) echo "Einhängen testen" ;; vorab) echo "Vorab-Kopie (Dienste laufen)" ;; pruefen) echo "Prüfen" ;;
        abgleich) echo "letzter Abgleich (Dienste angehalten)" ;; umschalten) echo "Umschalten" ;; *) echo "$1" ;; esac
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
    if [ -r "$SP_JOB" ]; then
        local k v js="" jm="" jt="" jp="" jc="" jd="" jg="" jv="" je=""
        while IFS='=' read -r k v; do case "$k" in time) jt=$v ;; state) js=$v ;; msg) jm=$v ;; phase) jp=$v ;; pct) jc=$v ;; done) jd=$v ;; total) jg=$v ;; speed) jv=$v ;; eta) je=$v ;; esac; done < "$SP_JOB"
        echo "  Auftrag:  $js – $jm ($(date -d "@$jt" '+%d.%m. %H:%M' 2>/dev/null || echo ?))"
        [ "$js" = Fehler ] && echo "            Einzelheiten (auch bei Läufen im Hintergrund): journalctl -u $SP_JOB_UNIT --since \"$(date -d "@$jt" '+%F' 2>/dev/null || echo today)\""
        if [ "$js" = läuft ] && [ -n "$jp" ]; then
            echo "  Phase:    $(sp_phase_text "$jp")${jc:+ · $jc %}${jd:+ · $jd${jg:+ von $jg}}${jv:+ · $jv}${je:+ · noch $je}"
            sp_lock_free && [ -n "$jt" ] && [ $(( $(date +%s) - jt )) -gt 600 ] && echo "  ⚠ Kein Auftrag hält die Sperre und seit $(( ($(date +%s) - jt) / 60 )) min kein neuer Stand – abgebrochen? journalctl -u $SP_JOB_UNIT"
        fi
    fi
    if [ -r "$SP_JOURNAL" ]; then echo "  ⚠ Unterbrochen:"; sp_journal_hint | sed 's/^/    /'; fi
    echo
    sp_list
    sp_status_write || true
}
sp_refresh() {   # bei „ghostnode update“: Dienst-Dateien + Backup-Liste auf den neuesten Stand (nur bei Änderung; laufende Mounts bleiben bis zum nächsten Neustart)
    sp_load
    [ -f "$SP_CONF" ] || return 0
    if ! sp_lock_free; then echo "  Zusatzspeicher: Auftrag läuft – Dienst-Dateien werden beim nächsten Update aufgefrischt"; return 0; fi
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
sp_box_to_alt() {   # sp_box_to_alt NAME ZEIT – Kopie auf der Box nach alt/ (nicht löschen; ein neues „bereich an“ braucht einen leeren Ordner)
    local rem out; rem="$(sp_rroot)/alt/$1-$2"
    if out=$(sp_rc moveto "$(sp_rpath "$1")" "$rem" 2>&1); then sp_say "Kopie auf der Box bleibt als $rem (löschen, wenn alles läuft: rclone --config $SP_RCONF purge $rem)"
    else sp_say "⚠ Kopie auf der Box ließ sich nicht umbenennen – liegt noch unter $(sp_rpath "$1") (vor einem neuen „bereich an“ aufräumen)."; fi
    return 0
}
sp_restore() {   # ghostnode speicher wiederherstellen – nach einem harten Abbruch (Journal eines unterbrochenen Umschaltens, Start-Sperren)
    sp_load
    [ -f "$SP_CONF" ] || { echo "  Zusatzspeicher ist nicht eingerichtet."; return 0; }
    local k v n="" r="" p="" c="" t="" x s rc=0 todo=() neu sfx
    if [ -r "$SP_JOURNAL" ]; then
        while IFS='=' read -r k v; do case "$k" in time) t=$v ;; name) n=$v ;; richtung) r=$v ;; pfad) p=$v ;; kopie) c=$v ;; esac; done < "$SP_JOURNAL"
        sfx=; case "$r" in an) sfx=${c#"$p".vor-speicher-} ;; aus) sfx=${c#"$p".zurueck-} ;; esac
        if ! sp_b_known "$n" || [ "$p" != "$(sp_b_path "$n")" ] || ! sp_path_ok "$p" 2>/dev/null || [[ ! "$t" =~ ^[0-9]{1,12}$ ]] \
            || { [ "$r" != an ] && [ "$r" != aus ]; } || [ "$sfx" = "$c" ] || [[ ! "$sfx" =~ ^[0-9-]+$ ]]; then
            sp_err "Journal $SP_JOURNAL ist unplausibel – nichts verändert, bitte von Hand prüfen."; return 1
        fi
        todo+=("$n")
        local lp=$p lc=$c pf="" owd=$PWD   # Ordner des Dienst-Benutzers (Pixelfed): lokale Schritte über den festgehaltenen Elternordner
        if sp_b_guarded "$n"; then sp_b_path_ok "$n" "$p" && sp_pin "$p" || return 1; lp=$(sp_here "$p"); lc=$(sp_here "$c"); pf=pflicht; fi
        if [ "$r" = an ] && [ -d "$lc" ]; then
            # Lief der Bereich nach dem Absturz schon eingehängt (Umschalten fast fertig, danach Neustart)? Dann können Dienste seitdem
            # auf die Box geschrieben haben – diese Dateien dürfen nie verloren gehen: dann NICHT zurück, sondern fertig auslagern.
            neu=""
            if [ -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service" ]; then
                neu=$(sp_rc lsf -R --files-only --max-age "$(( $(date +%s) - t + 1 ))s" "$(sp_rpath "$n")" 2>/dev/null | head -n 3 || true)
            fi
            if [ -n "$neu" ]; then
                echo "── Bereich „$n“: seit dem Abbruch wurde auf der Box geschrieben ($(tr '\n' ' ' <<<"$neu")…) – das Auslagern wird fertig gemacht, nicht zurückgerollt"
                sp_b_ok "$n" || sp_systemctl start "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
                sp_b_ok "$n" || { sp_err "„$n“ lässt sich nicht einhängen – nichts verändert, lokale Daten in $c, neue Daten auf der Box. Bitte prüfen (journalctl -u $(sp_unit_of "$n"))."; return 1; }
                if ! sp_b_active "$n"; then
                    SP_B_PATH=$p; SP_B_UID=$(stat -c %u "$lc"); SP_B_GID=$(stat -c %g "$lc"); SP_B_MODE=$(stat -c %a "$lc"); SP_B_SINCE=$t
                    x=$(sp_rsize "$(sp_rpath "$n")" || true); SP_B_SIZE=${x#* }
                    sp_b_save "$n" || { sp_err "Zustand ließ sich nicht speichern."; return 1; }
                fi
                sp_dropins "$n" an; sp_systemctl daemon-reload || true
                ok "„$n“ ist ausgelagert. Die alte lokale Kopie bleibt zum Vergleichen in $c – erst löschen, wenn alles stimmt (rm -rf --one-file-system $c)."
            else
                echo "── Bereich „$n“: Auslagern war unterbrochen – lokale Daten aus $c zurück nach $p"
                sp_svcs_stop "$n" || { sp_svcs_start; sp_err "Dienste ließen sich nicht anhalten – nichts verändert."; return 1; }
                sp_systemctl disable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true
                sp_b_umount "$n" "$p"
                rm -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service"; sp_dropins "$n" aus; sp_systemctl daemon-reload || true
                sp_immutable "$lp" aus
                if [ -e "$lp" ] && ! rmdir "$lp" 2>/dev/null; then sp_svcs_start; sp_err "$p ist nicht leer – nichts verschoben (lokale Daten bleiben in $c). Bitte prüfen."; return 1; fi
                mv -T "$lc" "$lp" || { sp_svcs_start; sp_err "Zurückbenennen fehlgeschlagen – lokale Daten liegen in $c."; return 1; }
                rm -f "$SP_B_D/$n.conf"; rmdir "$(sp_b_src "$n")" 2>/dev/null || true
                sp_svcs_start
                ok "„$n“ ist wieder lokal ($p)."
                r=aus-alt   # Kopie auf der Box nicht löschen, nur nach alt/ verschieben
            fi
        elif [ "$r" = an ]; then
            if sp_b_active "$n" && sp_b_ok "$n"; then ok "„$n“: das Umschalten war schon fertig – Bereich ist ausgelagert und eingehängt."
            else sp_err "„$n“: $c fehlt und der Bereich ist nicht (richtig) ausgelagert – nichts verändert, bitte prüfen (ghostnode speicher status)."; return 1; fi
        elif [ -d "$lc" ]; then
            echo "── Bereich „$n“: Zurückholen war unterbrochen, bevor die lokale Kopie am Platz war – Bereich wird wieder eingehängt"
            sp_b_load "$n" || return 1
            [ -d "$lp" ] || sp_mkd "$lp" "$SP_B_UID" "$SP_B_GID"
            if sp_immutable "$lp" an $pf; then sp_systemctl enable --now "$(sp_unit_of "$n").service" >/dev/null 2>&1 || true; fi   # ohne Sperre nie einhängen
            if sp_b_ok "$n"; then rm -rf --one-file-system -- "$lc"; ok "„$n“ ist wieder ausgelagert und eingehängt; die lokale Teilkopie ist entfernt."
            else sp_err "„$n“ lässt sich nicht einhängen – die lokale Kopie bleibt in $c (journalctl -u $(sp_unit_of "$n"))."; rc=1; fi
        elif [ -d "$lp" ] && ! sp_mounted "$p" && [ -n "$(ls -A "$lp" 2>/dev/null | head -n 1)" ] && [ "$(stat -c %a "$lp")" != 0 ] \
            && ! lsattr -d "$lp" 2>/dev/null | awk '{print $1}' | grep -q i; then
            echo "── Bereich „$n“: Zurückholen war fast fertig – lokale Daten sind schon in $p, räume auf"
            rm -f "$SP_UNIT_DIR/$(sp_unit_of "$n").service"; sp_dropins "$n" aus; sp_systemctl daemon-reload || true
            [ ! -f "$SP_B_D/$n.conf" ] || mv -f "$SP_B_D/$n.conf" "$SP_B_D/$n.conf.zurueck-$(date +%Y%m%d-%H%M%S)"
            rmdir "$(sp_b_src "$n")" 2>/dev/null || true
            ok "„$n“ ist lokal ($p)."; r=aus-alt
        else sp_err "„$n“: Stand unklar ($c fehlt; $p ist eingehängt, fehlt, ist leer oder der gesperrte Platzhalter) – nichts verändert. Liegen die Daten noch auf der Box: ghostnode speicher bereich liste, ggf. systemctl start $(sp_unit_of "$n")."; return 1; fi
        cd -- "$owd" 2>/dev/null || cd /
    fi
    # Start-Sperren entfernen (auch ohne Journal), Dienste starten
    for x in $(sp_names); do
        for s in $(sp_b_field "$x" 3); do [ -f "$SP_RUN_UNIT_DIR/$s.service.d/zz-ghostnode-speicher-umzug.conf" ] && { todo+=("$x"); break; }; done
        sp_svcs_block "$x" aus
    done
    for x in ${todo[@]+"${todo[@]}"}; do
        for s in $(sp_b_field "$x" 3); do sp_svc_exists "$s" && ! sp_svc_active "$s" && { echo "  starte $s"; sp_systemctl start "$s" || sp_err "$s startet nicht – journalctl -u $s"; }; done
    done
    [ "$rc" = 0 ] && for x in $(sp_names); do sp_b_hold "$x" aus || sp_err "Wartung von „$x“ ließ sich nicht aufheben."; done   # Wartung eines abgebrochenen Umzugs
    [ "$r" = aus-alt ] && sp_box_to_alt "$n" "$(date +%Y%m%d-%H%M%S)"
    if [ "$rc" = 0 ]; then sp_journal_clear; [ -n "$n" ] && sp_job Fehler "Bereich $n: nach Abbruch wiederhergestellt"; [ ${#todo[@]} -gt 0 ] || ok "Nichts wiederherzustellen."; fi
    sp_status_write || true
    return $rc
}
cmd_speicher() {   # ghostnode speicher [status|einrichten|test|an|aus|entfernen|bereich liste|an|aus NAME|alle|waechter|import …]
    local pos=() a
    if [ "${ARGS[0]:-}" = import ]; then spi_cmd "${ARGS[@]:1}"; return; fi   # 📥 Umzug aus einer Cloud (Block „gn-speicherimport“)
    for a in "${ARGS[@]}"; do
        case "$a" in
            --host=*) SO_HOST=${a#*=} ;; --user=*|--benutzer=*) SO_USER=${a#*=} ;; --port=*) SO_PORT=${a#*=} ;; --pfad=*|--ordner=*) SO_PFAD=${a#*=} ;;
            --cache=*) SO_CACHE=${a#*=} ;; --cache-max=*) SO_CACHE_MAX=${a#*=} ;;
            --ja|--yes|-y) SO_JA=1 ;; --lokal-behalten) SO_KEEP=1 ;; --trotzdem) SO_TROTZDEM=1 ;; --hintergrund) SO_BG=1 ;; --vordergrund) SO_FG=1 ;; --uebernehmen) SO_TAKE=1 ;;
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
        wiederherstellen|restore) sp_lock || exit 1; sp_restore || exit 1 ;;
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
  bereich an NAME|alle [--ja] [--lokal-behalten] [--trotzdem] [--vordergrund]   auslagern: Probe, Vorab-Kopie (Dienste laufen),
                                 anhalten nur für letzten Abgleich + Prüfung + Umschalten; läuft im Hintergrund (hier: --vordergrund)
  bereich aus NAME|alle [--ja] [--trotzdem] [--vordergrund]                     zurückholen (genauso)
                                 --trotzdem: weiter, auch wenn die Größe nicht messbar ist (ohne Platzprüfung)
  wiederherstellen               nach einem harten Abbruch: unterbrochenes Umschalten zurechtrücken, Start-Sperren weg, Dienste starten
  entfernen [--ja]               Dienst, Zugang, Schlüssel entfernen (Daten auf der Box bleiben)
  import [status|einrichten ANBIETER|start|pruefen|stoppen|entfernen]   📥 Umzug aus OneDrive, Google Drive, Dropbox, pCloud, Box, iCloud
                                 auf die Box (eigener Sub-Account) – ghostnode speicher import hilfe
Nie ausgelagert: Datenbanken, Mail, /var/backups/ghostnode. Inhalte der Bereiche sind nicht im täglichen Backup.
EOF
}
# <<< gn-speicher
