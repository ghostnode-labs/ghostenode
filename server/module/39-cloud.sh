# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-cloud: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Cloud-Kopie der Backups (optional – „ghostnode cloud einrichten“): rclone (MIT-Lizenz), offizielle Release-ZIP von GitHub, fest mit
# SHA-256 (Stand 2026-11-30; v1.76.0 vom 2026-11-06, SHA256SUMS mit der PGP-Signatur von Nick Craig-Wood FBF737EC…FF3B54FA geprüft).
# Neue Version: Tag aus „git ls-remote --tags https://github.com/rclone/rclone“ (nur vX.Y.Z), SHA256SUMS der Veröffentlichung laden,
# Signatur prüfen (gpg --verify SHA256SUMS), die Zeilen …-linux-amd64.zip / …-linux-arm64.zip hier eintragen, dann „ghostnode update“.
# Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
RCLONE_VERSION=v1.76.0
RCLONE_SHA256_AMD64=b00f00b3266c3764413afe599d3ec316f6f43b3e0ea8a0bc1d186d2133e46df7
RCLONE_SHA256_ARM64=ee169016675e23a69d77240565133ff7dbc9b33d16fa8f7053d4af39f1eaeb78

# >>> gn-cloud (optionale Cloud-Kopie der Backups – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/cloud_root_test.sh)
# ---------------------------------------------------------------- Cloud-Kopie der täglichen Backups (optional, ab 9.6 mehrere Ziele)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): rclone.org/docs – commands/rclone_copyto, rclone_lsf,
# rclone_deletefile, rclone_cat, rclone_config, remote_setup („headless“: rclone authorize auf einem Rechner mit Browser), flags
# (--immutable, --bwlimit, --config), drive („Making your own client_id“), s3 (Object Lock). Werkzeug: rclone (MIT-Lizenz),
# feste Version RCLONE_VERSION oben, SHA-256 geprüft.
#   Regel    Nur verschlüsselte Backups (ghostnode-*.tar.age, age an die öffentlichen Schlüssel der Besitzerin) verlassen den Server.
#            Ist das neueste Backup unverschlüsselt, wird nichts hochgeladen. Gelöscht werden in der Cloud nur ghostnode-*.tar.age
#            im Zielordner (es bleibt je Tag das letzte vollständige für die neuesten CLOUD_KEEP Tage, immer die 3 neuesten; mit CLOUD_LOCK_DAYS > 0 nie eine Datei, die jünger als Sperrtage + 1 ist
#            oder deren Alter unbekannt ist) – nie etwas anderes.
#   Ziele    je Ziel eine Datei /etc/ghostnode/cloud.d/<name>.conf (ohne Geheimnisse: rclone-Zugang, Typ, Ordner, Tage,
#            Bandbreite, Object-Lock-Tage) und ein Ergebnis /var/lib/ghostnode/cloud.d/<name>.status. Jedes Ziel läuft in einer
#            eigenen Subshell – ein Fehler bei einem Ziel hält die anderen nicht auf; Gesamtcode = höchster Code der Ziele.
#            Bis 9.5 gab es nur /etc/ghostnode/cloud.conf: sie wird beim ersten Aufruf zu Ziel „1“ (Ergebnis kopiert,
#            alte Datei bleibt als cloud.conf.vor-9.6).
#   Zugang   /etc/ghostnode/rclone.conf (0600 root, von „rclone config“, für alle Ziele) – Tokens/Schlüssel erscheinen nie auf dem Bildschirm
#   Täglich  ghostnode-backup ruft nach einem erfolgreichen Backup (Code 0 oder 3) ghostnode-cloud-upload auf; Fehler der Cloud-Kopie
#            ändern den Code des Backups nicht (stehen im Ergebnis je Ziel, „ghostnode check“ warnt nach 2 Tagen ohne Erfolg).
CLOUD_OLD_CONF=$CONF_DIR/cloud.conf             # bis 9.5 (ein Ziel) – wird zu Ziel „1“
CLOUD_OLD_STATUS=/var/lib/ghostnode/cloud.status
CLOUD_CONF_D=$CONF_DIR/cloud.d
CLOUD_STATUS_D=/var/lib/ghostnode/cloud.d
CLOUD_RCLONE_CONF=$CONF_DIR/rclone.conf
CLOUD_BACKUP_DIR=/var/backups/ghostnode
CLOUD_BIN=/usr/local/bin/rclone
CLOUD_UPLOADER=/usr/local/sbin/ghostnode-cloud-upload
CLOUD_RECIPIENTS=${BACKUP_RECIPIENTS:-$CONF_DIR/backup-recipients.txt}
CLOUD_BACKUP_LOCK=/run/ghostnode-backup.lock   # Sperre von ghostnode-backup („backup aufraeumen“ läuft nie während eines Backups)
CLOUD_LIST_TIMEOUT=300                     # Sekunden für Abfragen und Löschen in einem Ziel (beim lokalen Aufräumen danach: nichts löschen)
CLOUD_UPLOAD_TIMEOUT=                      # Sekunden je Ziel für das Hochladen; leer = 1 Stunde + 1 s je MiB (bei Bandbreite darunter entsprechend länger)
CLOUD_PROMPT_TIMEOUT=300                   # Sekunden für die Rückfrage von „backup aufraeumen“ (hält solange die Backup-Sperre)
CLOUD_FAIL_MAX=3                           # nach so vielen Fehlschlägen in Folge kommt ein Ziel als letztes dran (wird weiter versucht)
CLOUD_TOTAL_TIMEOUT=12600                  # Sekunden für das Hochladen in ALLE Ziele zusammen (3,5 h; der Agent bricht ein Backup nach 5 h ab)
CLOUD_MAX_AGE=172800                       # „check“ warnt, wenn die letzte erfolgreiche Cloud-Kopie älter ist (2 Tage)
CLOUD_CONF_VARS=(CLOUD_ENABLED CLOUD_REMOTE CLOUD_TYPE CLOUD_DIR CLOUD_KEEP CLOUD_BWLIMIT CLOUD_LOCK_DAYS CLOUD_HOST CLOUD_USER CLOUD_PORT)   # HOST/USER/PORT nur zur Anzeige (ohne Geheimnisse)
CLOUD_KEYS_D=$CONF_DIR/cloud-keys            # „cloud neu --typ=sftp“: je Ziel ein eigener ed25519-Schlüssel (0700/0600, nur root)
CO_TYP=; CO_HOST=; CO_USER=; CO_PORT=; CO_DIR=; CO_KEEP=; CO_BW=; CO_LOCK=; CO_ENDPOINT=; CO_REGION=; CO_AN=; CO_STDIN=0   # Optionen für neu/aendern
CLOUD_WIPE=0
CLOUD_NAME=; CLOUD_CONF=; CLOUD_STATUS=; CLOUD_CLIENT=   # aktuelles Ziel (cloud_use NAME)

cloud_say() { echo "  $*"; }
cloud_err() { echo "  ✖ $*" >&2; }
cloud_mask() { sed -E "s/(pass(wor[dt])?|passwd|secret|token|key|signature|sig|credential)([^=:]{0,40}[=:] *)([\"']?)[^ \"',;&]{6,}/\1\3\4•••/Ig"; }
cloud_name_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$ ]]; }
cloud_use() {   # cloud_use NAME – Ziel wählen (Pfade für Einstellungen und Ergebnis)
    cloud_name_ok "${1:-}" || { cloud_err "Name des Ziels ungültig: „${1:-}“ (Buchstaben, Ziffern, _ -; höchstens 32 Zeichen)"; return 1; }
    CLOUD_NAME=$1; CLOUD_CONF=$CLOUD_CONF_D/$1.conf; CLOUD_STATUS=$CLOUD_STATUS_D/$1.status; CLOUD_CLIENT=
}
cloud_load() {   # Einstellungen des aktuellen Ziels lesen – nur bekannte Schlüssel, die Datei wird nie als Script ausgeführt
    CLOUD_ENABLED=0; CLOUD_REMOTE=; CLOUD_TYPE=; CLOUD_DIR=ghostnode-backups; CLOUD_KEEP=14; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=0; CLOUD_HOST=; CLOUD_USER=; CLOUD_PORT=
    [ -n "$CLOUD_CONF" ] && [ -r "$CLOUD_CONF" ] || return 0
    local line re="^(CLOUD_[A-Z_]+)='([^']*)'\$"
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ $re ]] || continue
        case " ${CLOUD_CONF_VARS[*]} " in *" ${BASH_REMATCH[1]} "*) printf -v "${BASH_REMATCH[1]}" '%s' "${BASH_REMATCH[2]}" ;; esac
    done < "$CLOUD_CONF"
    return 0
}
cloud_save() {   # Einstellungen des aktuellen Ziels schreiben (0640, ohne Geheimnisse)
    [ -n "$CLOUD_CONF" ] || return 1
    mkdir -p "$(dirname "$CLOUD_CONF")" && chmod 750 "$(dirname "$CLOUD_CONF")" 2>/dev/null
    save_kv "$CLOUD_CONF" "${CLOUD_CONF_VARS[@]}" && chmod 640 "$CLOUD_CONF"
}
cloud_migrate() {   # bis 9.5: /etc/ghostnode/cloud.conf → Ziel „1“ (einmalig; Ergebnis kopiert, alte Datei bleibt als cloud.conf.vor-9.6)
    [ -f "$CLOUD_OLD_CONF" ] || return 0
    local bak="$CLOUD_OLD_CONF.vor-9.6"
    if [ ! -e "$CLOUD_CONF_D/1.conf" ]; then
        ( CLOUD_CONF=$CLOUD_OLD_CONF; cloud_load; CLOUD_LOCK_DAYS=0; CLOUD_CONF=$CLOUD_CONF_D/1.conf; cloud_save ) || { cloud_err "Cloud-Kopie: Übernahme von $CLOUD_OLD_CONF fehlgeschlagen."; return 1; }
        if [ -f "$CLOUD_OLD_STATUS" ] && [ ! -e "$CLOUD_STATUS_D/1.status" ]; then
            mkdir -p "$CLOUD_STATUS_D" && cp -p "$CLOUD_OLD_STATUS" "$CLOUD_STATUS_D/1.status" && chmod 640 "$CLOUD_STATUS_D/1.status"
        fi
        cloud_say "Cloud-Kopie: bisherige Einrichtung als Ziel „1“ übernommen (alte Datei bleibt als ${bak##*/})."
    else
        cloud_say "Cloud-Kopie: Ziel „1“ gibt es schon – alte $CLOUD_OLD_CONF wird nur umbenannt."
    fi
    [ -e "$bak" ] && bak="$bak.$(date +%s)"
    mv -f "$CLOUD_OLD_CONF" "$bak"
}
cloud_names() {   # eingerichtete Ziele (Name je Zeile, sortiert); übernimmt vorher eine alte cloud.conf
    cloud_migrate >&2 || true
    local f n
    for f in "$CLOUD_CONF_D"/*.conf; do
        [ -f "$f" ] || continue
        n=${f##*/}; n=${n%.conf}; cloud_name_ok "$n" && printf '%s\n' "$n"
    done | sort -V
}
cloud_enabled_names() { local n; while IFS= read -r n; do [ -n "$n" ] || continue; ( cloud_use "$n" && cloud_load && [ "$CLOUD_ENABLED" = 1 ] ) && echo "$n"; done < <(cloud_names); return 0; }
cloud_valid() {   # Einstellungen prüfen → 0 gültig, sonst Grund auf stderr
    [[ "$CLOUD_REMOTE" =~ ^[A-Za-z0-9_][A-Za-z0-9_.+@-]{0,63}$ ]] || { cloud_err "rclone-Zugang ungültig: „${CLOUD_REMOTE}“ (Buchstaben, Ziffern, _ . + @ -)"; return 1; }
    [[ "$CLOUD_DIR" =~ ^[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}$ ]] && [[ "/$CLOUD_DIR/" != *"/../"* && "/$CLOUD_DIR/" != *"/./"* && "$CLOUD_DIR" != */ && "$CLOUD_DIR" != *//* ]] \
        || { cloud_err "Ordner ungültig: „${CLOUD_DIR}“ (z. B. ghostnode-backups oder bucket/ordner)"; return 1; }
    [[ "$CLOUD_KEEP" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$CLOUD_KEEP" -le 365 ] || { cloud_err "Tage ungültig: „${CLOUD_KEEP}“ (1–365)"; return 1; }
    [ -z "$CLOUD_BWLIMIT" ] || [[ "$CLOUD_BWLIMIT" =~ ^[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?(:[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?)?$ ]] \
        || { cloud_err "Bandbreite ungültig: „${CLOUD_BWLIMIT}“ (z. B. 10M = 10 MiB/s, 4M:20M = hoch:runter; leer = unbegrenzt)"; return 1; }
    [[ "$CLOUD_LOCK_DAYS" =~ ^(0|[1-9][0-9]{0,3})$ ]] && [ "$CLOUD_LOCK_DAYS" -le 3650 ] || { cloud_err "Object-Lock-Tage ungültig: „${CLOUD_LOCK_DAYS}“ (0 = aus, sonst 1–3650)"; return 1; }
    [ -z "$CLOUD_TYPE" ] || [[ "$CLOUD_TYPE" =~ ^[a-z0-9_-]{1,32}$ ]] || CLOUD_TYPE=
    [ -z "${CLOUD_HOST:-}" ] || cloud_endpoint_ok "$CLOUD_HOST" || { cloud_err "Host ungültig: „${CLOUD_HOST}“"; return 1; }
    [ -z "${CLOUD_USER:-}" ] || cloud_user_ok "$CLOUD_USER" || { cloud_err "Benutzer ungültig: „${CLOUD_USER}“"; return 1; }
    [ -z "${CLOUD_PORT:-}" ] || cloud_port_ok "$CLOUD_PORT" || { cloud_err "Port ungültig: „${CLOUD_PORT}“ (1–65535)"; return 1; }
    return 0
}
cloud_host_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] && [[ "$1" != *..* ]]; }
cloud_port_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,4}$ ]] && [ "$1" -le 65535 ]; }
cloud_endpoint_ok() { local h=${1:-} p=; [[ "$h" == *:* ]] && { p=${h##*:}; h=${h%:*}; cloud_port_ok "$p" || return 1; }; cloud_host_ok "$h"; }   # HOST[:PORT]
cloud_user_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$ ]]; }
cloud_region_ok() { [[ "${1:-}" =~ ^[a-z0-9][a-z0-9-]{0,39}$ ]]; }
cloud_cred_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9+/=._~-]{8,128}$ ]]; }   # S3-Schlüssel-ID/-Geheimnis: keine Leer-, Anführungs-, Kommentarzeichen (INI)
# Hetzner-Doku: höchstens 10 gleichzeitige Verbindungen je Storage-Box-Account, --checkers unter 8 empfohlen (rclone-Standard: 8) → immer 4
CLOUD_RC_PAR=(--transfers 4 --checkers 4)
cloud_rc() { "$CLOUD_BIN" --config "$CLOUD_RCLONE_CONF" "$@"; }
cloud_target() { printf '%s:%s' "$CLOUD_REMOTE" "$CLOUD_DIR"; }
cloud_andere() {   # cloud_andere AUSSER ZUGANG [ORDNER] → Namen der anderen Ziele mit demselben Zugang (und Ordner), je Zeile; Rückgabe immer 0
    local skip=$1 rem=$2 dir=${3:-} n
    while IFS= read -r n; do
        if [ -z "$n" ] || [ "$n" = "$skip" ]; then continue; fi
        if ( cloud_use "$n" && cloud_load && [ "$CLOUD_REMOTE" = "$rem" ] && { [ -z "$dir" ] || [ "$CLOUD_DIR" = "$dir" ]; } ); then printf '%s\n' "$n"; fi
    done < <(cloud_names)
    return 0
}
# Zeitgrenze (Vorfall 29./30.12.2026: der Upload ins zweite Ziel wurde nie fertig) – nie hält ein hängendes rclone die Backup-Sperre ewig.
# Rückgabe 124/137 = Zeit abgelaufen.
# Im Terminal --foreground (Strg+C erreicht rclone), sonst eigene Prozessgruppe – dann enden mit der Zeit auch alle Kinder.
cloud_rc_zeit() { local s=$1 fg=(); shift; if [ -t 0 ]; then fg=(--foreground); fi; timeout ${fg[@]+"${fg[@]}"} -k 30 "$s" "$CLOUD_BIN" --config "$CLOUD_RCLONE_CONF" "$@"; }
cloud_upload_limit() {   # cloud_upload_limit BYTES → Sekunden; großzügig: 1 h + Größe bei 1 MiB/s bzw. der halben eingestellten Bandbreite
    local rate=1024 half   # KiB/s
    if [ -n "${CLOUD_UPLOAD_TIMEOUT:-}" ]; then echo "$CLOUD_UPLOAD_TIMEOUT"; return 0; fi
    if [[ "${CLOUD_BWLIMIT:-}" =~ ^([0-9]+)(\.[0-9]+)?([KMG]?) ]]; then
        half=$((10#${BASH_REMATCH[1]}))
        case "${BASH_REMATCH[3]}" in M) half=$((half * 1024)) ;; G) half=$((half * 1048576)) ;; esac
        half=$((half / 2))
        if [ "$half" -lt "$rate" ] && [ "${CLOUD_BWLIMIT%%:*}" != 0 ]; then rate=$half; fi
    fi
    [ "$rate" -ge 1 ] || rate=1
    echo $((3600 + $1 / 1024 / rate))
}
cloud_is_backup() { [[ "$1" == ghostnode-*.tar.age && "$1" != */* ]]; }   # nur solche Dateien zeigt/löscht die Cloud-Kopie
cloud_backups_nach_zeit() {   # „Änderungszeit Pfad“ aller lokalen Backups, ältestes zuerst
    { find "$CLOUD_BACKUP_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null || true; } | sort -k1,1n -k2
}
cloud_newest() {   # neuestes lokales Backup (verschlüsselt oder nicht) → Pfad. Zeiten in der Zukunft zählen nur, wenn es sonst keines gibt.
    local list ok max
    max=$(($(date +%s) + 300)); list=$(cloud_backups_nach_zeit)
    ok=$(awk -v m="$max" '($1 + 0) <= m' <<<"$list")
    { [ -n "$ok" ] && printf '%s\n' "$ok" || printf '%s\n' "$list"; } | tail -n 1 | cut -d' ' -f2-
}
cloud_future() {   # Namen mit Änderungszeit in der Zukunft (Uhr falsch?)
    local max; max=$(($(date +%s) + 300))
    cloud_backups_nach_zeit | awk -v m="$max" '($1 + 0) > m { sub(/^[^ ]+ /, ""); sub(/.*\//, ""); print }'
}
cloud_future_warn() {
    local f; f=$(cloud_future | tr '\n' ' ')
    [ -z "$f" ] || cloud_err "WARNUNG: Änderungszeit in der Zukunft (Uhr prüfen), gilt nicht als neuestes: ${f% }"
}
cloud_is_age() {   # beginnt die Datei mit einem age-Kopf? (zweite Sperre neben der Endung)
    local h; h=$(head -c 34 "$1" 2>/dev/null | tr -d '\000' || true)
    [[ "$h" == "age-encryption.org/v1"* || "$h" == "-----BEGIN AGE ENCRYPTED FILE-----"* ]]
}
cloud_remote_info() {   # cloud_remote_info ZUGANG → CR_TYPE (drive, s3, sftp … oder ?) und CR_CLIENT (bei drive: eigen|standard)
    # liest „rclone config show“ nur hier in der Funktion aus – Tokens, Schlüssel und client_id verlassen sie nie
    CR_TYPE='?'; CR_CLIENT=
    local out t
    out=$(cloud_rc config show "$1" 2>/dev/null) || return 0
    t=$(sed -n 's/^type[[:space:]]*=[[:space:]]*\([A-Za-z0-9_-]*\)[[:space:]]*$/\1/p' <<<"$out" | head -n 1)
    [[ "$t" =~ ^[a-z0-9_-]{1,32}$ ]] && CR_TYPE=$t
    if [ "$CR_TYPE" = drive ]; then
        if grep -qE '^client_id[[:space:]]*=[[:space:]]*[^[:space:]]' <<<"$out"; then CR_CLIENT=eigen; else CR_CLIENT=standard; fi
    fi
    return 0
}
cloud_remote_type() { cloud_remote_info "$1"; echo "$CR_TYPE"; }
cloud_client_hint() {   # Hinweis, wenn ein Google-Drive-Ziel die Standard-client_id von rclone nutzt (der Wert selbst wird nie gezeigt)
    echo "Ziel „$CLOUD_NAME“ (Google Drive) nutzt die Standard-client_id von rclone – sie wird 2026 abgeschaltet. Eigenen Client anlegen (Desktop-App, Bereich drive.file): server/ROOTSERVER.md → Cloud-Kopie, dann: ghostnode cloud einrichten $CLOUD_NAME"
}
cloud_last() {   # Ergebnis lesen → CL_TIME CL_RC CL_FILE CL_SIZE CL_COUNT CL_OK CL_MSG CL_TOTAL CL_CLIENT CL_LOCK (nur bekannte Schlüssel, Zahlen geprüft)
    CL_TIME=0; CL_RC=; CL_FILE=; CL_SIZE=0; CL_COUNT=; CL_OK=0; CL_MSG=; CL_TOTAL=; CL_CLIENT=; CL_LOCK=0; CL_FAILS=0
    [ -n "$CLOUD_STATUS" ] && [ -r "$CLOUD_STATUS" ] || return 0
    local k v
    while IFS='=' read -r k v; do
        case "$k" in
            time) [[ "$v" =~ ^[0-9]{1,12}$ ]] && CL_TIME=$v ;;
            rc) [[ "$v" =~ ^[0-9]{1,3}$ ]] && CL_RC=$v ;;
            size) [[ "$v" =~ ^[0-9]{1,15}$ ]] && CL_SIZE=$v ;;
            count) [[ "$v" =~ ^[0-9]{1,6}$ ]] && CL_COUNT=$v ;;
            ok_time) [[ "$v" =~ ^[0-9]{1,12}$ ]] && CL_OK=$v ;;
            total) [[ "$v" =~ ^[0-9]{1,18}$ ]] && CL_TOTAL=$v ;;
            client) [[ "$v" =~ ^(eigen|standard)$ ]] && CL_CLIENT=$v ;;
            lock_days) [[ "$v" =~ ^[0-9]{1,4}$ ]] && CL_LOCK=$v ;;
            fails) [[ "$v" =~ ^[0-9]{1,5}$ ]] && CL_FAILS=$((10#$v)) ;;
            file) CL_FILE=${v:0:120} ;;
            msg) CL_MSG=${v:0:300} ;;
        esac
    done < "$CLOUD_STATUS"
    return 0
}
cloud_status_write() {   # cloud_status_write CODE DATEI GRÖSSE ANZAHL MELDUNG [GESAMTGRÖSSE] – letzter Erfolg, Anzahl, Gesamtgröße bleiben bei Fehlern
    local okt cnt tot msg d fails text=${5:-}
    cloud_last; okt=$CL_OK; cnt=${4:-$CL_COUNT}; tot=${6:-$CL_TOTAL}; fails=$CL_FAILS
    [ "$1" = 0 ] && { okt=$(date +%s); fails=0; }
    # Code 1 = das Ziel selbst ist gescheitert (2 = kein/unverschlüsseltes Archiv; CLOUD_NICHT_VERSUCHT = gar nicht dran gewesen)
    if [ "$1" = 1 ] && [ "${CLOUD_NICHT_VERSUCHT:-0}" != 1 ]; then
        fails=$((fails + 1))
        if [ "$fails" -ge "${CLOUD_FAIL_MAX:-3}" ]; then
            text="$fails-mal in Folge fehlgeschlagen, kommt zuletzt dran – $text"
            cloud_err "WARNUNG: Ziel „$CLOUD_NAME“ ist $fails-mal in Folge fehlgeschlagen – es wird weiter versucht, aber erst nach den anderen. Prüfen: ghostnode cloud test $CLOUD_NAME"
        fi
    fi
    msg=$(printf '%s' "$text" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cloud_mask | cut -c1-300 || true)
    d=$(dirname "$CLOUD_STATUS"); [ -d "$d" ] || mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "size=${3:-0}"; echo "count=${cnt}"; echo "ok_time=${okt:-0}"
      echo "total=${tot}"; echo "client=${CLOUD_CLIENT:-$CL_CLIENT}"; echo "lock_days=${CLOUD_LOCK_DAYS:-0}"; echo "fails=$fails"; echo "msg=$msg"; } > "$CLOUD_STATUS.tmp" \
        && chmod 640 "$CLOUD_STATUS.tmp" && mv -f "$CLOUD_STATUS.tmp" "$CLOUD_STATUS"
}
cloud_ready() {   # aktuelles Ziel eingerichtet + rclone + Zugang da? (für test/liste/jetzt)
    cloud_load
    [ -n "$CLOUD_CONF" ] && [ -f "$CLOUD_CONF" ] || { cloud_err "Ziel „${CLOUD_NAME:-?}“ ist nicht eingerichtet – zuerst: ghostnode cloud einrichten ${CLOUD_NAME}"; return 1; }
    cloud_valid || return 1
    [ -x "$CLOUD_BIN" ] || { cloud_err "rclone fehlt ($CLOUD_BIN) – ghostnode cloud einrichten oder ghostnode update"; return 1; }
    [ -s "$CLOUD_RCLONE_CONF" ] || { cloud_err "Zugang fehlt ($CLOUD_RCLONE_CONF) – ghostnode cloud einrichten"; return 1; }
    return 0
}
cloud_is_partial() { [[ "$1" == *-unvollstaendig.tar* ]]; }
cloud_prune() {   # nur ghostnode-*.tar.age im Zielordner → CLOUD_COUNT, CLOUD_DELETED, CLOUD_TOTAL, CLOUD_LOCKED
    # CLOUD_KEEP = TAGE: je Kalendertag (Datum im Namen) bleibt das letzte vollständige Archiv, für die neuesten CLOUD_KEEP Tage mit
    # vollständigem Archiv; dazu immer die 3 neuesten. Innerhalb der neuesten CLOUD_KEEP Tage bleibt für einen Tag ohne vollständiges das
    # letzte unvollständige. Namen ohne Datum (von Hand abgelegt) werden nie gelöscht.
    # S3 Object Lock (CLOUD_LOCK_DAYS > 0): nie löschen, was jünger als Sperrtage + 1 ist oder dessen Alter unbekannt ist
    local list t s p d ts n=0 del=0 tot=0 tgt now lock full=0 alle=0 neu=0 keep today held=0 future=()
    local -A voll=() tag=() teil=()
    tgt=$(cloud_target); now=$(date +%s)
    lock=${CLOUD_LOCK_DAYS:-0}; [[ "$lock" =~ ^[0-9]{1,4}$ ]] || lock=0
    CLOUD_COUNT=; CLOUD_DELETED=0; CLOUD_TOTAL=; CLOUD_LOCKED=0; CLOUD_HELD=0; CLOUD_FUTURE=
    today=$(date +%Y-%m-%d)
    if cloud_newest_shrunk; then held=1; CLOUD_HELD=1; fi   # gleiche Regel und Quelle wie lokal: solange nichts löschen
    list=$(cloud_rc_zeit "$CLOUD_LIST_TIMEOUT" lsf --files-only --format tsp --separator '|' "$tgt" 2>&1) || { CLOUD_ERR=$(printf '%s\n' "$list" | tail -n 2 | cloud_mask || true); return 1; }
    list=$(printf '%s\n' "$list" | LC_ALL=C sort -t'|' -k3,3r)   # nach Name = Datum, neueste zuerst
    while IFS='|' read -r t s p; do   # erster Durchgang: welche Tage haben ein vollständiges Archiv
        cloud_is_backup "$p" && [[ "$p" =~ ^ghostnode-([0-9]{4}-[0-9]{2}-[0-9]{2})_[0-9]{4} ]] || continue
        d=${BASH_REMATCH[1]}
        [[ "$d" > "$today" ]] || cloud_is_partial "$p" || voll[$d]=1
    done <<<"$list"
    while IFS='|' read -r t s p; do
        # Reste abgebrochener Uploads: genau unser Name + rclone-Endung, älter als 1 Tag – sonst nie etwas anderes
        if [[ "$p" =~ ^ghostnode-[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}(-unvollstaendig)?\.tar\.age(\.[A-Za-z0-9]{1,16})?\.partial$ ]]; then
            ts=; [ -n "$t" ] && ts=$(date -d "$t" +%s 2>/dev/null || true)
            if [ "$held" = 0 ] && [[ "$ts" =~ ^[0-9]{1,12}$ ]] && [ $((now - ts)) -gt $(( (lock > 0 ? lock + 1 : 1) * 86400 )) ]; then
                cloud_rc_zeit "$CLOUD_LIST_TIMEOUT" deletefile "$tgt/$p" >/dev/null 2>&1 && cloud_say "Rest eines abgebrochenen Uploads gelöscht: $p"
            fi
            continue
        fi
        cloud_is_backup "$p" || continue
        [[ "$s" =~ ^[0-9]{1,15}$ ]] || s=0
        n=$((n + 1)); keep=0
        if ! [[ "$p" =~ ^ghostnode-([0-9]{4}-[0-9]{2}-[0-9]{2})_[0-9]{4}(-unvollstaendig)?\.tar\.age$ ]]; then tot=$((tot + s)); continue; fi
        d=${BASH_REMATCH[1]}
        # Datum in der Zukunft (Uhr falsch): zählt nicht als Tag oder geschützter Platz, wird aber nie gelöscht
        if [[ "$d" > "$today" ]] && [ "$p" != "${CLOUD_JUST:-}" ]; then future+=("$p"); tot=$((tot + s)); continue; fi
        neu=$((neu + 1)); [ "$neu" -gt 3 ] || keep=1
        if [ -z "${tag[$d]:-}" ]; then tag[$d]=1; alle=$((alle + 1)); teil[$d]=$alle; fi
        if ! cloud_is_partial "$p"; then
            if [ "${voll[$d]:-}" = 1 ]; then voll[$d]=2; full=$((full + 1)); [ "$full" -gt "$CLOUD_KEEP" ] || keep=1; fi
        elif [ -z "${voll[$d]:-}" ] && [ "${teil[$d]}" -le "$CLOUD_KEEP" ]; then voll[$d]=3; keep=1
        fi
        [ "$p" != "${CLOUD_JUST:-}" ] || keep=1   # das gerade Hochgeladene nie
        if [ "$keep" = 1 ] || [ "$held" = 1 ]; then tot=$((tot + s)); continue; fi
        if [ "$lock" -gt 0 ]; then
            ts=; [ -n "$t" ] && ts=$(date -d "$t" +%s 2>/dev/null || true)
            if ! [[ "$ts" =~ ^[0-9]{1,12}$ ]] || [ $((now - ts)) -le $(( (lock + 1) * 86400 )) ]; then
                CLOUD_LOCKED=$((CLOUD_LOCKED + 1)); tot=$((tot + s)); continue
            fi
        fi
        if cloud_rc_zeit "$CLOUD_LIST_TIMEOUT" deletefile "$tgt/$p" >/dev/null 2>&1; then del=$((del + 1)); else cloud_err "Altes Backup in der Cloud ließ sich nicht löschen: $p"; tot=$((tot + s)); fi
    done <<<"$list"
    CLOUD_COUNT=$((n - del)); CLOUD_DELETED=$del; CLOUD_TOTAL=$tot
    if [ "${#future[@]}" -gt 0 ]; then
        CLOUD_FUTURE=${#future[@]}
        cloud_err "Ziel „$CLOUD_NAME“: Archive mit Datum in der Zukunft (Uhr prüfen) – weder gezählt noch gelöscht: ${future[*]}"
    fi
    return 0
}
cloud_upload() {   # neuestes verschlüsseltes Backup ins aktuelle Ziel → 0 ok, 1 Fehler, 2 abgelehnt (unverschlüsselt/keins), 4 ausgeschaltet
    cloud_load
    if [ "$CLOUD_ENABLED" != 1 ]; then cloud_say "Ziel „$CLOUD_NAME“ ist aus – übersprungen (einschalten: ghostnode cloud an $CLOUD_NAME)"; return 4; fi
    if ! cloud_ready; then cloud_status_write 1 "" 0 "" "nicht bereit (Einstellungen, rclone oder Zugang fehlen)"; return 1; fi
    cloud_remote_info "$CLOUD_REMOTE"; CLOUD_CLIENT=$CR_CLIENT
    [ "$CLOUD_CLIENT" = standard ] && cloud_err "WARNUNG: $(cloud_client_hint)"
    local f name size out rs tgt limit urc=0 bw=()
    f=$(cloud_newest); name=${f##*/}; tgt=$(cloud_target)
    if [ -z "$f" ]; then cloud_err "Kein Backup in $CLOUD_BACKUP_DIR – zuerst: ghostnode backup"; cloud_status_write 2 "" 0 "" "kein Backup gefunden"; return 2; fi
    if [[ "$name" != *.tar.age ]] || ! cloud_is_age "$f"; then
        cloud_err "WARNUNG: Das neueste Backup ($name) ist NICHT verschlüsselt – es wird nicht in die Cloud geladen."
        cloud_err "         Öffentlichen age-Schlüssel in $CLOUD_RECIPIENTS eintragen (server/SECURITY.md), dann: ghostnode backup"
        cloud_status_write 2 "$name" 0 "" "abgelehnt: neuestes Backup ist unverschlüsselt"; return 2
    fi
    [[ "$name" =~ ^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar\.age$ ]] || { cloud_err "Unerwarteter Dateiname: $name"; cloud_status_write 2 "" 0 "" "abgelehnt: unerwarteter Dateiname"; return 2; }
    size=$(stat -c %s "$f")
    [ -n "$CLOUD_BWLIMIT" ] && bw=(--bwlimit "$CLOUD_BWLIMIT")
    # --immutable: eine schon vorhandene Datei gleichen Namens wird nie überschrieben (gleich = übersprungen, anders = Fehler)
    cloud_future_warn
    limit=$(cloud_upload_limit "$size")
    if [ -n "${CLOUD_DEADLINE:-}" ]; then   # Gesamtgrenze für alle Ziele zusammen
        urc=$((CLOUD_DEADLINE - $(date +%s)))
        # Rest gerecht teilen: ein hängendes Ziel nimmt den folgenden nicht die ganze Zeit
        if [ "$urc" -gt 0 ] && [ "${CLOUD_SHARE:-1}" -gt 1 ]; then urc=$((urc / CLOUD_SHARE)); [ "$urc" -gt 0 ] || urc=1; fi
        if [ "$urc" -lt 1 ]; then
            cloud_err "Zeitüberschreitung: Gesamtgrenze für alle Ziele erreicht – „$CLOUD_NAME“ nicht hochgeladen."
            CLOUD_NICHT_VERSUCHT=1 cloud_status_write 1 "$name" "$size" "" "Zeitüberschreitung: Gesamtgrenze für alle Ziele erreicht, nicht hochgeladen"; return 1
        fi
        [ "$limit" -le "$urc" ] || limit=$urc
        urc=0
    fi
    out=$(cloud_rc_zeit "$limit" copyto "$f" "$tgt/$name" "${CLOUD_RC_PAR[@]}" --immutable --retries 3 --low-level-retries 10 --stats 0 ${bw[@]+"${bw[@]}"} 2>&1) || urc=$?
    if [ "$urc" = 124 ] || [ "$urc" = 137 ]; then
        cloud_err "Zeitüberschreitung: $name → $tgt nach $((limit / 60)) Minuten abgebrochen."
        cloud_status_write 1 "$name" "$size" "" "Zeitüberschreitung beim Hochladen (nach $((limit / 60)) Minuten abgebrochen)"; return 1
    fi
    if [ "$urc" != 0 ]; then
        out=$(printf '%s\n' "$out" | grep -v '^[[:space:]]*$' | tail -n 3 | cloud_mask || true)
        cloud_err "Hochladen fehlgeschlagen: $name → $tgt"; [ -n "$out" ] && printf '%s\n' "$out" | sed 's/^/    /' >&2
        cloud_status_write 1 "$name" "$size" "" "Hochladen fehlgeschlagen: ${out##*$'\n'}"; return 1
    fi
    rs=$(cloud_rc_zeit "$CLOUD_LIST_TIMEOUT" lsf --files-only --format s "$tgt/$name" 2>/dev/null | head -n 1 || true)
    if [ "$rs" != "$size" ]; then
        cloud_err "Prüfung nach dem Hochladen: Größe in der Cloud „${rs:-fehlt}“ ≠ lokal $size – Backup gilt nicht als kopiert."
        cloud_status_write 1 "$name" "$size" "" "Größe in der Cloud stimmt nicht (${rs:-fehlt} statt $size)"; return 1
    fi
    local CLOUD_JUST=$name note=ok
    if ! cloud_prune; then
        cloud_err "Alte Backups in der Cloud konnten nicht aufgeräumt werden: ${CLOUD_ERR:-}"
        cloud_status_write 0 "$name" "$size" "" "hochgeladen; Aufräumen fehlgeschlagen"
    else
        if [ "${CLOUD_HELD:-0}" = 1 ]; then
            note="ok – im Ziel nichts gelöscht: neuestes Backup auffällig klein (gewollt: ghostnode backup einstellen --groesse=ok)"
            cloud_err "WARNUNG: Ziel „$CLOUD_NAME“: nichts gelöscht – das neueste Backup ist weniger als halb so groß wie das letzte vollständige. Gewollt: ghostnode backup einstellen --groesse=ok (löscht nichts) oder ghostnode backup aufraeumen (mit „ja“)."
        fi
        [ -z "${CLOUD_FUTURE:-}" ] || note="$note · $CLOUD_FUTURE Archive mit Datum in der Zukunft (Uhr prüfen)"
        cloud_status_write 0 "$name" "$size" "$CLOUD_COUNT" "$note" "$CLOUD_TOTAL"
    fi
    local extra=${CLOUD_COUNT:+ · $CLOUD_COUNT Backups in der Cloud}
    [ "${CLOUD_DELETED:-0}" -gt 0 ] && extra="$extra · $CLOUD_DELETED alte gelöscht"
    [ "${CLOUD_LOCKED:-0}" -gt 0 ] && extra="$extra · $CLOUD_LOCKED noch gesperrt (Object Lock $CLOUD_LOCK_DAYS Tage)"
    cloud_say "✔ Cloud-Kopie „$CLOUD_NAME“: $name ($size Bytes) → $tgt$extra"
    return 0
}
cloud_fair_order() {   # cloud_fair_order NAME… → wer am längsten kein Archiv bekam (letzter Erfolg), zuerst – dauerhaft gescheiterte zuletzt
    local n
    for n in "$@"; do ( cloud_use "$n" && cloud_last && echo "$((CL_FAILS >= ${CLOUD_FAIL_MAX:-3} ? 1 : 0)) $CL_OK $n" ); done | LC_ALL=C sort -s -k1,1n -k2,2n | cut -d' ' -f3-
}
cloud_each() {   # cloud_each FUNKTION [NAME] – ein Ziel oder alle, jedes in einer eigenen Subshell → höchster Code (4 nur, wenn alle aus sind)
    local fn=$1 one=${2:-} n rc worst=0 off=0 names=()
    if [ -n "$one" ]; then
        cloud_name_ok "$one" || { cloud_use "$one"; return 1; }
        cloud_migrate >&2 || true
        [ -f "$CLOUD_CONF_D/$one.conf" ] || { cloud_err "Ziel „$one“ gibt es nicht (vorhanden: $(cloud_names | tr '\n' ' ')) – anlegen: ghostnode cloud einrichten $one"; return 1; }
        names=("$one")
    else
        mapfile -t names < <(cloud_names)
    fi
    [ "${#names[@]}" -gt 0 ] && [ -n "${names[0]}" ] || { cloud_err "Keine Cloud-Kopie eingerichtet – zuerst: ghostnode cloud einrichten"; return 1; }
    local CLOUD_SHARE=1 on=" " rest=0
    case "$fn" in cloud_upload|cloud_auto_one)
        if [ -z "$one" ]; then mapfile -t names < <(cloud_fair_order "${names[@]}"); fi
        on=" $(for n in "${names[@]}"; do ( cloud_use "$n" && cloud_load && [ "$CLOUD_ENABLED" = 1 ] && printf '%s ' "$n" ); done)"
        rest=$(wc -w <<<"$on") ;;
    esac
    for n in "${names[@]}"; do
        [ -z "$one" ] && [ "${#names[@]}" -gt 1 ] && echo "── Ziel „$n“"
        CLOUD_SHARE=1; if [[ "$on" == *" $n "* ]]; then CLOUD_SHARE=$rest; rest=$((rest - 1)); fi
        rc=0; ( cloud_use "$n" && "$fn" ) || rc=$?
        if [ "$rc" = 4 ]; then off=$((off + 1)); continue; fi
        [ "$rc" -gt "$worst" ] && worst=$rc
    done
    [ "$worst" = 0 ] && [ "$off" -gt 0 ] && [ "$off" = "${#names[@]}" ] && return 4
    return "$worst"
}
# ---- „Archive nur in der Cloud“ (Cloud-Ziel: S3, Storage Box …) (BACKUP_LOCAL_NEWEST=1 in backup.conf, „ghostnode backup einstellen --nur-cloud=an“)
# Lokal bleibt das neueste Archiv. Ein älteres ghostnode-*.tar.age wird NUR gelöscht, wenn in einem eingeschalteten Ziel – bei diesem Lauf
# frisch abgefragt – eine Datei mit demselben Namen und genau derselben Größe liegt UND dasselbe Ziel auch das neueste Archiv so hat.
# Jeder Zweifel (Abfrage-Fehler, Zeitüberschreitung, unsicherer Ordner, Link) → nichts löschen. Andere Dateien werden nie angefasst.
cloud_path_ok() {   # gehört root (bzw. dem Aufrufer) und ist für Gruppe/Andere nicht beschreibbar; Links fallen durch
    local o m
    o=$(stat -c %u -- "$1" 2>/dev/null) && m=$(stat -c %a -- "$1" 2>/dev/null) && [[ "$m" =~ ^[0-7]{3,4}$ ]] || return 1
    { [ "$o" = 0 ] || [ "$o" = "$(id -u)" ]; } && (( ! (8#$m & 8#022) ))
}
cloud_local_on() {   # Einstellung an? Nur aus einer backup.conf, die niemand außer root ändern kann
    [ ! -e "$BACKUP_CONF" ] || { cloud_path_ok "$BACKUP_CONF" && cloud_path_ok "$(dirname "$BACKUP_CONF")"; } || return 1
    bk_conf_load
    [ "$BACKUP_LOCAL_NEWEST" = 1 ]
}
cloud_local_name() { [[ "$1" =~ ^ghostnode-[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}\.tar\.age$ ]]; }   # genau die Namen von ghostnode-backup
cloud_local_older() {   # ältere verschlüsselte Archive (Namen): echte Dateien, ohne das neueste nach Änderungszeit, nach Datum im Namen und das neueste vollständige
    local n newest last= voll= list=()
    newest=$(cloud_newest); newest=${newest##*/}
    while IFS= read -r n; do
        cloud_local_name "$n" || continue
        list+=("$n"); last=$n; cloud_is_partial "$n" || voll=$n
    done < <(find "$CLOUD_BACKUP_DIR" -maxdepth 1 -type f -name 'ghostnode-*.tar.age' -printf '%f\n' 2>/dev/null | LC_ALL=C sort)
    for n in ${list[@]+"${list[@]}"}; do
        if [ "$n" != "$newest" ] && [ "$n" != "$last" ] && [ "$n" != "$voll" ]; then printf '%s\n' "$n"; fi
    done
    return 0
}
cloud_size_ref() {   # Größe des letzten vollständigen Archivs aus der Statusdatei; ohne sie: das vorige vollständige Archiv → Bytes oder leer
    local v= n newest voll=
    if [ -e "$BACKUP_SIZE_STATE" ] && cloud_path_ok "$BACKUP_SIZE_STATE"; then v=$(sed -n 's/^size=\([0-9]\{1,15\}\)$/\1/p' "$BACKUP_SIZE_STATE" | head -n 1 || true); fi
    if [ -z "$v" ]; then
        newest=$(cloud_newest); newest=${newest##*/}
        while IFS= read -r n; do
            cloud_local_name "$n" && ! cloud_is_partial "$n" && [ "$n" != "$newest" ] && voll=$n
        done < <(find "$CLOUD_BACKUP_DIR" -maxdepth 1 -type f -name 'ghostnode-*.tar.age' -printf '%f\n' 2>/dev/null | LC_ALL=C sort)
        [ -z "$voll" ] || v=$(stat -c %s -- "$CLOUD_BACKUP_DIR/$voll" 2>/dev/null || true)
    fi
    printf '%s' "$v"
}
cloud_shrunk() {   # cloud_shrunk BYTES → 0 = weniger als halb so groß wie das letzte vollständige (CLP_REF = dessen Größe)
    CLP_REF=$(cloud_size_ref)
    [[ "$CLP_REF" =~ ^[0-9]{1,15}$ ]] && [ $(($1 * 2)) -lt "$CLP_REF" ]
}
cloud_newest_shrunk() {   # 0 = das neueste lokale Archiv ist auffällig klein (CLP_REF = Vergleichsgröße)
    local f s; f=$(cloud_newest); [ -n "$f" ] && s=$(stat -c %s -- "$f" 2>/dev/null) && cloud_shrunk "$s"
}
cloud_size_accept() {   # gewollte Verkleinerung bestätigt: neue Vergleichsgröße merken
    local f size; f=$(cloud_newest); size=$(stat -c %s -- "$f" 2>/dev/null) || return 0
    ! cloud_is_partial "${f##*/}" || return 1   # ein unvollständiges Archiv ist nie die Vergleichsgröße
    mkdir -p "$(dirname "$BACKUP_SIZE_STATE")" && printf 'size=%s\nfile=%s\n' "$size" "${f##*/}" > "$BACKUP_SIZE_STATE.tmp" && chmod 640 "$BACKUP_SIZE_STATE.tmp" && mv -f "$BACKUP_SIZE_STATE.tmp" "$BACKUP_SIZE_STATE"
}
cloud_listing() {   # aktuelles Ziel frisch abfragen → Zeilen „Größe|Name“; Fehler oder Zeitüberschreitung → Rückgabe ≠ 0
    cloud_ready || return 1
    cloud_rc_zeit "$CLOUD_LIST_TIMEOUT" lsf --files-only --format sp --separator '|' "$(cloud_target)" 2>/dev/null
}
cloud_local_plan() {   # cloud_local_plan [hand] → CLP_DEL (nachgewiesen, „Größe|Name“), CLP_STAY (bleiben), CLP_WHY, CLP_WARN; 1 = Fehler, nichts löschen
    CLP_DEL=(); CLP_STAY=(); CLP_WHY=; CLP_WARN=(); CLP_SHRUNK=0; CLP_REF=
    local dir=$CLOUD_BACKUP_DIR f nn ns n s t out seen=0 asked=0 cand=() names=()
    local -A proven=()
    { [ -d "$dir" ] && [ ! -L "$dir" ] && cloud_path_ok "$dir"; } || { CLP_WHY="Ordner $dir ist nicht sicher (Link, fremder Besitzer oder für andere beschreibbar)"; return 1; }
    f=$(cloud_newest); nn=${f##*/}
    if [ -f "$f" ] && ns=$(stat -c %s -- "$f") && cloud_shrunk "$ns"; then CLP_SHRUNK=1; fi
    mapfile -t cand < <(cloud_local_older)
    if [ "$CLP_SHRUNK" = 1 ] && [ "${1:-}" != hand ]; then
        CLP_STAY=(${cand[@]+"${cand[@]}"}); CLP_WHY="das neueste Archiv ($nn, $(cloud_size "$ns")) ist weniger als halb so groß wie das letzte vollständige ($(cloud_size "$CLP_REF")) – war das gewollt: ghostnode backup einstellen --groesse=ok (oder ghostnode backup aufraeumen mit „ja“)"; return 0
    fi
    [ "${#cand[@]}" -gt 0 ] || return 0
    CLP_STAY=("${cand[@]}")
    { [[ "$nn" == *.tar.age ]] && [ -f "$f" ] && [ ! -L "$f" ] && cloud_is_age "$f"; } || { CLP_WHY="das neueste Archiv ($nn) ist nicht verschlüsselt und liegt darum in keinem Ziel"; return 0; }
    ns=$(stat -c %s -- "$f") || { CLP_WHY="das neueste Archiv ($nn) ist nicht lesbar"; return 1; }
    mapfile -t names < <(cloud_enabled_names)
    [ "${#names[@]}" -gt 0 ] && [ -n "${names[0]}" ] || { CLP_WHY="kein Cloud-Ziel eingeschaltet"; return 0; }
    for t in "${names[@]}"; do
        # ein gestörtes Ziel zählt als „kein Nachweis“; der Nachweis muss in einem Ziel vollständig sein (altes UND neuestes)
        out=$(cloud_use "$t" && cloud_listing) || { CLP_WARN+=("Abfrage von Ziel „$t“ fehlgeschlagen oder Zeitüberschreitung – dort gilt nichts als nachgewiesen"); continue; }
        asked=$((asked + 1))
        grep -qxF -- "$ns|$nn" <<<"$out" || continue
        seen=1
        for n in "${cand[@]}"; do
            s=$(stat -c %s -- "$dir/$n" 2>/dev/null) || continue
            if grep -qxF -- "$s|$n" <<<"$out"; then proven[$n]=$s; fi
        done
    done
    [ "$asked" -gt 0 ] || { CLP_WHY="kein Ziel ließ sich abfragen"; return 1; }
    [ "$seen" = 1 ] || { CLP_WHY="das neueste Archiv ($nn) ist in keinem Ziel mit gleicher Größe nachgewiesen"; return 0; }
    CLP_STAY=()
    for n in "${cand[@]}"; do
        if [ -n "${proven[$n]:-}" ]; then CLP_DEL+=("${proven[$n]}|$n"); else CLP_STAY+=("$n"); fi
    done
    return 0
}
cloud_local_delete() {   # CLP_DEL löschen – unmittelbar davor noch einmal: echte Datei, sicher, unveränderte Größe
    local e s f n=0 sum=0
    for e in ${CLP_DEL[@]+"${CLP_DEL[@]}"}; do
        s=${e%%|*}; f=$CLOUD_BACKUP_DIR/${e#*|}
        if [ -f "$f" ] && [ ! -L "$f" ] && cloud_path_ok "$f" && [ "$(stat -c %s -- "$f" 2>/dev/null)" = "$s" ] && rm -f -- "$f"; then
            n=$((n + 1)); sum=$((sum + s)); cloud_say "gelöscht (Kopie im Ziel nachgewiesen): ${e#*|}"
        else cloud_err "bleibt: ${e#*|} (verändert oder nicht löschbar)"; fi
    done
    if [ "$n" -gt 0 ]; then cloud_say "✔ $n ältere Archive lokal gelöscht ($(cloud_size "$sum")) – das neueste bleibt"; fi
    return 0
}
cloud_local_auto() {   # am Ende des Backup-Laufs (nach dem Upload, unter dessen Sperre); ändert nie den Rückgabecode
    cloud_local_on || return 0
    case "${1:-}" in 0|3) ;; *) cloud_say "Lokales Aufräumen übersprungen: Backup unvollständig (Code ${1:-?}) – ältere Archive bleiben."; return 0 ;; esac
    local w rc=0
    cloud_future_warn
    cloud_local_plan || rc=$?
    for w in ${CLP_WARN[@]+"${CLP_WARN[@]}"}; do cloud_err "WARNUNG: $w"; done
    if [ "$rc" != 0 ]; then cloud_err "WARNUNG: ältere Archive bleiben lokal, nichts gelöscht: $CLP_WHY"; return 0; fi
    [ -z "$CLP_WHY" ] || cloud_err "WARNUNG: ältere Archive bleiben lokal: $CLP_WHY"
    cloud_local_delete
    [ "${#CLP_STAY[@]}" = 0 ] || cloud_say "${#CLP_STAY[@]} ältere Archive bleiben lokal (Kopie nicht nachgewiesen) – Liste: ghostnode backup aufraeumen"
    return 0
}
cloud_local_manual() {   # ghostnode backup aufraeumen [--ja] – Liste und Platz zeigen, dann nach „ja“ löschen
    local ja=0 a ans= fd= e n w rc=0 sum=0
    for a in "${ARGS[@]:1}"; do case "$a" in --ja) ja=1 ;; --yes|-y) ;; *) die "Aufruf: ghostnode backup aufraeumen [--ja]" ;; esac; done
    exec {fd}>"$CLOUD_BACKUP_LOCK" || die "Sperre $CLOUD_BACKUP_LOCK nicht nutzbar – nichts gelöscht."
    flock -n "$fd" || die "Gerade läuft ein Backup (Sperre $CLOUD_BACKUP_LOCK) – nichts gelöscht, danach erneut."
    echo "Lokale Archive aufräumen ($CLOUD_BACKUP_DIR) – das neueste bleibt immer"
    cloud_future_warn
    cloud_local_plan hand || rc=$?
    for w in ${CLP_WARN[@]+"${CLP_WARN[@]}"}; do cloud_err "WARNUNG: $w"; done
    [ "$rc" = 0 ] || die "$CLP_WHY – nichts gelöscht."
    [ -z "$CLP_WHY" ] || cloud_err "$CLP_WHY"
    if [ "$CLP_SHRUNK" = 1 ]; then
        cloud_err "ACHTUNG: Das neueste Archiv ist weniger als halb so groß wie das letzte vollständige ($(cloud_size "$CLP_REF")). Nur mit „ja“, wenn die Verkleinerung gewollt ist (nur die Größe bestätigen: ghostnode backup einstellen --groesse=ok) – sonst zuerst: ghostnode backup pruefen"
    fi
    for n in ${CLP_STAY[@]+"${CLP_STAY[@]}"}; do cloud_say "bleibt (keine Kopie mit gleicher Größe nachgewiesen): $n · $(cloud_size "$(stat -c %s -- "$CLOUD_BACKUP_DIR/$n" 2>/dev/null)")"; done
    [ "${#CLP_STAY[@]}" = 0 ] || cloud_say "  Diese löscht erst die normale Tage-Grenze nach einem erfolgreichen Backup."
    if [ "${#CLP_DEL[@]}" = 0 ] && [ "$CLP_SHRUNK" != 1 ]; then cloud_say "Nichts zu löschen."; exec {fd}>&-; return 0; fi
    for e in ${CLP_DEL[@]+"${CLP_DEL[@]}"}; do sum=$((sum + ${e%%|*})); cloud_say "löschbar (Kopie nachgewiesen): ${e#*|} · $(cloud_size "${e%%|*}")"; done
    cloud_say "Zusammen: ${#CLP_DEL[@]} Archive, $(cloud_size "$sum") werden frei."
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Ohne Terminal nur mit --ja – nichts gelöscht."
        read -r -t "$CLOUD_PROMPT_TIMEOUT" -p "  Weiter? (Löschbares löschen bzw. neue Größe übernehmen) Zum Bestätigen „ja“ eingeben: " ans || ans=   # die Backup-Sperre wartet nicht ewig
        if [ "$ans" != ja ]; then cloud_say "Abgebrochen – nichts gelöscht."; exec {fd}>&-; return 0; fi
    fi
    cloud_local_delete
    if [ "$CLP_SHRUNK" = 1 ]; then cloud_size_accept && cloud_say "Neue Vergleichsgröße gemerkt – das tägliche Aufräumen läuft wieder."; fi
    exec {fd}>&-
    return 0
}
cloud_auto_one() {   # nach einem gelungenen Ziel gleich aufräumen: hängt oder stirbt der Lauf beim nächsten Ziel, ist das schon erledigt
    cloud_load; [ "$CLOUD_ENABLED" = 1 ] || return 0
    cloud_upload || return
    cloud_local_auto "${CLOUD_AUTO_CODE:-}"
}
cloud_auto() {   # vom täglichen Backup: nur nach Erfolg (0, 3 = nur die SQLite-Kopie der Webseite fehlte, 4 = unsichere Datei ausgelassen), alle eingeschalteten Ziele
    case "${1:-}" in 0|3|4) ;; *) cloud_say "Cloud-Kopie übersprungen (Backup-Code ${1:-?})."; return 0 ;; esac
    local rc=0 CLOUD_AUTO_CODE=${1:-} CLOUD_DEADLINE
    CLOUD_DEADLINE=$(($(date +%s) + CLOUD_TOTAL_TIMEOUT))
    if [ -n "$(cloud_enabled_names)" ]; then cloud_each cloud_auto_one || rc=$?; fi
    cloud_local_auto "${1:-}"   # „Archive nur in der Cloud“: erst nach dem Hochladen
    return "$rc"
}
cloud_uploader_script() {   # eigenständiges Script für das tägliche Backup – dieselben Funktionen wie „ghostnode cloud jetzt“
    local v
    echo '#!/bin/bash'
    echo '# erzeugt von ghostnode-root.sh (Block gn-cloud) – lädt das neueste VERSCHLÜSSELTE Backup in alle eingeschalteten Cloud-Ziele (rclone).'
    echo '# Aufruf: ghostnode-cloud-upload [--auto CODE | --ziel NAME]   (von Hand besser: ghostnode cloud jetzt [NAME])'
    echo 'set -uo pipefail'
    echo 'umask 077'
    for v in CLOUD_OLD_CONF CLOUD_OLD_STATUS CLOUD_CONF_D CLOUD_STATUS_D CLOUD_RCLONE_CONF CLOUD_BACKUP_DIR CLOUD_BIN CLOUD_RECIPIENTS CLOUD_LIST_TIMEOUT CLOUD_UPLOAD_TIMEOUT CLOUD_TOTAL_TIMEOUT CLOUD_FAIL_MAX BACKUP_CONF BACKUP_SIZE_STATE; do printf '%s=%q\n' "$v" "${!v}"; done
    echo 'CLOUD_NAME=; CLOUD_CONF=; CLOUD_STATUS=; CLOUD_CLIENT='
    declare -p CLOUD_CONF_VARS CLOUD_RC_PAR
    echo 'die() { echo "  ✖ $*" >&2; exit 1; }'
    declare -f save_kv cloud_say cloud_err cloud_mask cloud_name_ok cloud_use cloud_load cloud_save cloud_migrate cloud_names cloud_enabled_names \
        cloud_valid cloud_host_ok cloud_port_ok cloud_endpoint_ok cloud_user_ok cloud_rc cloud_rc_zeit cloud_upload_limit cloud_target cloud_is_backup cloud_newest cloud_is_age cloud_remote_info cloud_client_hint cloud_last \
        cloud_status_write cloud_ready cloud_prune cloud_upload cloud_each cloud_auto_one cloud_auto \
        bk_days_ok bk_time_ok bk_conf_load cloud_size cloud_path_ok cloud_local_on cloud_local_name cloud_local_older cloud_listing cloud_local_plan \
        cloud_local_delete cloud_local_auto cloud_backups_nach_zeit cloud_future cloud_future_warn cloud_is_partial cloud_size_ref cloud_shrunk \
        cloud_newest_shrunk cloud_fair_order
    echo 'case "${1:-}" in --auto) cloud_auto "${2:-}" ;; --ziel) cloud_each cloud_upload "${2:-}" ;; *) cloud_each cloud_upload ;; esac'
}
cloud_install_uploader() {
    local tmp="$CLOUD_UPLOADER.tmp"
    mkdir -p "$(dirname "$CLOUD_UPLOADER")"
    cloud_uploader_script > "$tmp" && bash -n "$tmp" && chmod 700 "$tmp" && mv -f "$tmp" "$CLOUD_UPLOADER" || { rm -f "$tmp"; return 1; }
}
cloud_backup_hook() {   # Zeilen am Ende von ghostnode-backup (wörtlich eingefügt): nur nach erfolgreichem Backup; der Code bleibt der des Backups
    local up; up=$(printf '%q' "$CLOUD_UPLOADER")
    cat <<EOF
GN_RC=\${SPIEGEL_FEHLER:-0}
# optionale Cloud-Kopie („ghostnode cloud einrichten“): nur verschlüsselte Backups, nur eingeschaltete Ziele – Fehler ändern den Backup-Code nicht
declare -F gn_hochladen >/dev/null || gn_hochladen() { "\$@"; }   # aus ghostnode-backup: Abbruch-Signale beenden auch rclone
if [ -x $up ]; then gn_hochladen $up --auto "\$GN_RC" || echo "WARNUNG: Cloud-Kopie fehlgeschlagen (mindestens ein Ziel) – Details: ghostnode cloud status" >&2; fi
exit "\$GN_RC"
EOF
}

# rclone: feste Version, SHA-256 der offiziellen ZIP (fail closed – bei falscher Prüfsumme bleibt alles, wie es war)
cloud_arch() { case "$(uname -m)" in x86_64|amd64) echo amd64 ;; aarch64|arm64) echo arm64 ;; *) return 1 ;; esac; }
cloud_pin_sum() {   # cloud_pin_sum ARCH → eingetragene Prüfsumme (sonst Fehler, z. B. bei „TODO“)
    local s=
    case "$1" in amd64) s=${RCLONE_SHA256_AMD64:-} ;; arm64) s=${RCLONE_SHA256_ARM64:-} ;; esac
    [[ "${RCLONE_VERSION:-}" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ && "$s" =~ ^[0-9a-f]{64}$ ]] || return 1
    echo "$s"
}
cloud_download() { curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m 600 -o "$2" "$1"; }
cloud_rclone_ok() { [ -x "$CLOUD_BIN" ] && [ "$("$CLOUD_BIN" version 2>/dev/null | head -n 1 || true)" = "rclone $RCLONE_VERSION" ]; }
cloud_rclone_install() {   # → 0 installiert/aktuell, 1 Fehler (nichts verändert)
    cloud_rclone_ok && return 0
    local a sum w base
    a=$(cloud_arch) || { cloud_err "Prozessor $(uname -m) wird nicht unterstützt (rclone hier nur für amd64/arm64)."; return 1; }
    sum=$(cloud_pin_sum "$a") || { cloud_err "rclone ist nicht fest eingetragen (RCLONE_VERSION / RCLONE_SHA256_* oben im Script) – Installation verweigert."; return 1; }
    command -v unzip >/dev/null 2>&1 || { declare -F install_quiet >/dev/null && install_quiet unzip; } || { cloud_err "unzip fehlt."; return 1; }
    base="rclone-$RCLONE_VERSION-linux-$a"; w=$(mktemp -d)
    if ! cloud_download "https://github.com/rclone/rclone/releases/download/$RCLONE_VERSION/$base.zip" "$w/rclone.zip"; then
        rm -rf "$w"; cloud_err "Download von rclone $RCLONE_VERSION fehlgeschlagen."; return 1
    fi
    if ! echo "$sum  $w/rclone.zip" | sha256sum -c --quiet - >/dev/null 2>&1; then
        rm -rf "$w"; cloud_err "Prüfsumme von rclone stimmt nicht (erwartet $sum) – abgebrochen, nichts verändert."; return 1
    fi
    if ! unzip -q -o "$w/rclone.zip" "$base/rclone" -d "$w" >/dev/null 2>&1 || [ ! -s "$w/$base/rclone" ]; then
        rm -rf "$w"; cloud_err "rclone-ZIP ist unvollständig."; return 1
    fi
    mkdir -p "$(dirname "$CLOUD_BIN")"
    install -m 755 "$w/$base/rclone" "$CLOUD_BIN.new" && chown root:root "$CLOUD_BIN.new" 2>/dev/null; mv -f "$CLOUD_BIN.new" "$CLOUD_BIN"
    rm -rf "$w"
    cloud_rclone_ok || { cloud_err "rclone meldet eine andere Version als $RCLONE_VERSION."; return 1; }
    return 0
}
cloud_when() { if [ "${1:-0}" -gt 0 ]; then date -d "@$1" '+%d.%m.%Y %H:%M'; else echo "noch nie"; fi; }
cloud_size() { if [[ "${1:-}" =~ ^[0-9]+$ ]]; then numfmt --to=iec --suffix=B "$1" 2>/dev/null || echo "$1 B"; else echo "–"; fi; }

cloud_targets() {   # ghostnode cloud ziele – kurze Übersicht aller Ziele (ohne rclone-Aufruf, ohne Geheimnisse)
    local n names
    names=$(cloud_names)
    echo "Cloud-Ziele der Backups"
    if [ -z "$names" ]; then echo "  keine – anlegen: ghostnode cloud einrichten (Google Drive, OneDrive, Dropbox, S3/B2, Hetzner Storage Box …)"; return 0; fi
    printf '  %-12s %-4s %-9s %-34s %-9s %-17s %s\n' Name an? Typ "Zugang:Ordner" Behalten "Letzter Erfolg" "In der Cloud"
    while IFS= read -r n; do
        ( cloud_use "$n" && cloud_load && cloud_last
          printf '  %-12s %-4s %-9s %-34s %-9s %-17s %s\n' "$n" "$([ "$CLOUD_ENABLED" = 1 ] && echo an || echo aus)" "${CLOUD_TYPE:-?}" \
              "$(cloud_target)" "$CLOUD_KEEP" "$(cloud_when "$CL_OK")" "${CL_COUNT:-–} · $(cloud_size "$CL_TOTAL")" )
    done <<<"$names"
    echo "  Einzelheiten: ghostnode cloud status NAME · neues Ziel: ghostnode cloud einrichten NAME"
}
cloud_status_one() {   # Status des aktuellen Ziels
    cloud_load
    local typ="${CLOUD_TYPE:-?}" zeit
    zeit=$( { ! declare -F bk_conf_load >/dev/null || bk_conf_load; } >/dev/null 2>&1; printf '%s' "${BACKUP_TIME:-03:17}")   # eingestellte Uhrzeit (ghostnode backup einstellen)
    CR_CLIENT=
    if [ -x "$CLOUD_BIN" ] && [ -s "$CLOUD_RCLONE_CONF" ] && [ -n "$CLOUD_REMOTE" ]; then cloud_remote_info "$CLOUD_REMOTE"; typ=$CR_TYPE; fi
    echo "Ziel „$CLOUD_NAME“"
    echo "  Zustand:      $([ "$CLOUD_ENABLED" = 1 ] && echo "an (täglich nach dem Backup um $zeit)" || echo aus)"
    echo "  Ziel:         $CLOUD_REMOTE:$CLOUD_DIR (Typ: $typ)"
    echo "  Aufbewahren:  $CLOUD_KEEP Tage (je Tag das letzte vollständige, immer die 3 neuesten) · Bandbreite: ${CLOUD_BWLIMIT:-unbegrenzt}$([ "${CLOUD_LOCK_DAYS:-0}" -gt 0 ] && echo " · Object Lock: $CLOUD_LOCK_DAYS Tage (jüngere Backups werden nie gelöscht)")"
    cloud_last
    if [ "${CL_TIME:-0}" -gt 0 ]; then
        echo "  Letzter Lauf: $(cloud_when "$CL_TIME") · $([ "$CL_RC" = 0 ] && echo ok || echo "FEHLER (Code $CL_RC)")${CL_FILE:+ · $CL_FILE}${CL_MSG:+ · $CL_MSG}"
        echo "  Letzter Erfolg: $(cloud_when "$CL_OK")${CL_COUNT:+ · $CL_COUNT Backups in der Cloud}${CL_TOTAL:+ · $(cloud_size "$CL_TOTAL") gesamt}"
    else echo "  Letzter Lauf: noch keiner (jetzt: ghostnode cloud jetzt $CLOUD_NAME)"; fi
    [ "$CL_FAILS" -lt "$CLOUD_FAIL_MAX" ] || echo "  ⚠ $CL_FAILS-mal in Folge fehlgeschlagen – wird weiter versucht, aber erst nach den anderen Zielen (ghostnode cloud test $CLOUD_NAME)"
    [ "${CR_CLIENT:-$CL_CLIENT}" = standard ] && echo "  ⚠ $(cloud_client_hint)"
    case "$typ" in s3|b2) [ "${CLOUD_LOCK_DAYS:-0}" -gt 0 ] || echo "  Tipp: Object Lock im Bucket schützt die Backups auch bei gestohlenem Zugang – Tage eintragen mit: ghostnode cloud einrichten $CLOUD_NAME" ;; esac
    return 0
}
cloud_status() {   # ghostnode cloud status [NAME]
    echo "Cloud-Kopie der Backups"
    local names ver; names=$(cloud_names)
    if [ -z "$names" ]; then echo "  nicht eingerichtet – ghostnode cloud einrichten (Google Drive, OneDrive, Dropbox, S3/B2, Hetzner Storage Box …)"; return 0; fi
    ver=$( { [ -x "$CLOUD_BIN" ] && "$CLOUD_BIN" version 2>/dev/null | head -n 1; } || true)
    echo "  rclone:       ${ver:-fehlt} (fest: $RCLONE_VERSION) · Zugang: $([ -s "$CLOUD_RCLONE_CONF" ] && echo "$CLOUD_RCLONE_CONF (nur root)" || echo fehlt)"
    [ -s "$CLOUD_RECIPIENTS" ] || echo "  ⚠ Backups sind unverschlüsselt – die Cloud-Kopie lehnt sie ab, bis ein age-Schlüssel in $CLOUD_RECIPIENTS steht."
    echo
    cloud_each cloud_status_one "${1:-}"
}
cloud_check() {   # für „ghostnode check“ (nur Warnungen, keine Fehler) – je Ziel
    local n names on=0 now klein=0; names=$(cloud_names); now=$(date +%s)
    if cloud_newest_shrunk; then klein=1; warn "Neuestes Backup ist weniger als halb so groß wie das letzte vollständige – nichts wird gelöscht (lokal und im Ziel). Prüfen: ghostnode backup pruefen · gewollt: ghostnode backup einstellen --groesse=ok (löscht nichts) oder ghostnode backup aufraeumen (mit „ja“)"; fi
    if [ -z "$names" ]; then
        if cloud_local_on; then warn "„Archive nur in der Cloud“ ist an, aber kein Cloud-Ziel eingerichtet – lokal wird nichts aufgeräumt (ghostnode cloud einrichten)"; fi
        return 0
    fi
    while IFS= read -r n; do
        cloud_use "$n" || continue; cloud_load
        if [ "$CLOUD_ENABLED" != 1 ]; then ok "Cloud-Kopie „$n“ ist aus (an: ghostnode cloud an $n)"; continue; fi
        on=$((on + 1)); cloud_last
        if [ "${CL_OK:-0}" -gt 0 ] && [ $((now - CL_OK)) -le "$CLOUD_MAX_AGE" ]; then
            ok "Cloud-Kopie „$n“: zuletzt erfolgreich $(cloud_when "$CL_OK") → $CLOUD_REMOTE:$CLOUD_DIR${CL_COUNT:+ ($CL_COUNT Backups)}"
        else
            warn "Cloud-Kopie „$n“: letzte erfolgreiche $(cloud_when "$CL_OK") – älter als 2 Tage${CL_MSG:+ (zuletzt: $CL_MSG)}. Prüfen: ghostnode cloud test $n"
        fi
        [ "$CL_FAILS" -lt "$CLOUD_FAIL_MAX" ] || warn "Cloud-Kopie „$n“: $CL_FAILS-mal in Folge fehlgeschlagen – kommt erst nach den anderen Zielen dran (weiter versucht). Prüfen: ghostnode cloud test $n"
        [ "$CL_CLIENT" = standard ] && warn "$(cloud_client_hint)"
    done <<<"$names"
    [ "$on" -gt 0 ] && [ ! -x "$CLOUD_BIN" ] && warn "Cloud-Kopie: rclone fehlt – ghostnode update"
    if cloud_local_on; then
        if [ "$on" = 0 ]; then warn "„Archive nur in der Cloud“ ist an, aber alle Cloud-Ziele sind aus – lokal wird nichts aufgeräumt"
        elif [ "$klein" = 0 ]; then ok "Archive: lokal nur das neueste, $(cloud_local_older | wc -l) ältere warten noch auf ihre Kopie"; fi
    fi
    return 0
}
cloud_test() {   # Verbindungstest des aktuellen Ziels: kleine Testdatei hochladen, zurücklesen, vergleichen, löschen
    cloud_ready || return 1
    local w name tgt rc=0
    w=$(mktemp -d); tgt=$(cloud_target); name="ghostnode-verbindungstest-$(date +%s)-$RANDOM.txt"
    printf 'GhostNode Verbindungstest %s %s\n' "$(date -u +%FT%TZ)" "$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')" > "$w/$name"
    echo "Verbindungstest „$CLOUD_NAME“ → $tgt"
    if ! cloud_rc copyto "$w/$name" "$tgt/$name" "${CLOUD_RC_PAR[@]}" --stats 0 >/dev/null 2>"$w/err"; then cloud_err "Hochladen fehlgeschlagen: $(tail -n 2 "$w/err" | cloud_mask | tr '\n' ' ')"; rc=1
    elif ! cloud_rc cat "$tgt/$name" > "$w/back" 2>"$w/err" || ! cmp -s "$w/$name" "$w/back"; then cloud_err "Zurücklesen fehlgeschlagen oder Inhalt anders."; rc=1
    else cloud_say "✔ hochladen und zurücklesen ok"; fi
    if cloud_rc deletefile "$tgt/$name" >/dev/null 2>&1; then [ "$rc" = 0 ] && cloud_say "✔ Testdatei wieder gelöscht"
    elif [ "$rc" = 0 ]; then cloud_err "Testdatei ließ sich nicht löschen ($name) – fehlt das Recht zum Löschen? Dann räumt die Cloud-Kopie alte Backups nicht auf."; rc=1; fi
    rm -rf "$w"
    cloud_remote_info "$CLOUD_REMOTE"; [ "$CR_CLIENT" = standard ] && cloud_err "WARNUNG: $(cloud_client_hint)"
    return $rc
}
cloud_list() {   # Backups im aktuellen Ziel (nur ghostnode-*.tar.age); Ergebnis auch für die Zentrale (<name>.list: Zeit|Größe|Name, ohne Geheimnisse)
    cloud_ready || return 1
    local out t s p n=0 tgt lst; tgt=$(cloud_target)
    out=$(cloud_rc lsf --files-only --format tsp --separator '|' "$tgt" 2>&1) || { cloud_err "Liste fehlgeschlagen: $(printf '%s' "$out" | tail -n 2 | cloud_mask | tr '\n' ' ')"; return 1; }
    echo "Backups in $tgt (Ziel „$CLOUD_NAME“, neueste zuerst):"
    lst="$CLOUD_STATUS_D/$CLOUD_NAME.list"; mkdir -p "$CLOUD_STATUS_D"; : > "$lst.tmp"; chmod 640 "$lst.tmp"
    while IFS='|' read -r t s p; do
        cloud_is_backup "$p" || continue
        [[ "$p" =~ ^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar\.age$ ]] || continue
        [[ "$s" =~ ^[0-9]{1,15}$ ]] || s=0
        [[ "$t" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || t=
        n=$((n + 1)); printf '  %-40s %10s  %s\n' "$p" "$(cloud_size "$s")" "$t"
        [ "$n" -le 200 ] && printf '%s|%s|%s\n' "$t" "$s" "$p" >> "$lst.tmp"
    done < <(printf '%s\n' "$out" | sort -t'|' -k1,1r -k3,3r)
    mv -f "$lst.tmp" "$lst"
    [ "$n" -gt 0 ] || echo "  (noch keine)"
    echo "  $n Backup(s) · zurückholen: rclone --config $CLOUD_RCLONE_CONF copy \"$tgt/NAME\" /root/  · entschlüsseln nur auf deinem PC: age -d -i schluessel.txt NAME > backup.tar"
    return 0
}
cloud_next_name() { local i=1; while [ -e "$CLOUD_CONF_D/$i.conf" ]; do i=$((i + 1)); done; echo "$i"; }
cloud_setup() {   # nur im Terminal: rclone einrichten (Zugang), dann Ziel NAME (neu oder ändern): Zugang, Ordner, Tage, Bandbreite, Object Lock
    [ -t 0 ] || die "„ghostnode cloud einrichten“ nur direkt im Terminal (Eingaben nötig)."
    local names name r
    names=$(cloud_names)
    name=${1:-}
    if [ -z "$name" ]; then
        if [ -z "$names" ]; then name=1
        else
            echo "  Vorhandene Ziele: $(tr '\n' ' ' <<<"$names")"
            read -r -p "  Welches Ziel ändern – oder Name für ein neues Ziel? [$(cloud_next_name)]: " name; name=${name:-$(cloud_next_name)}
        fi
    fi
    cloud_use "$name" || die "Name ungültig – nichts verändert."
    cloud_load
    step "Cloud-Kopie der Backups einrichten – Ziel „$CLOUD_NAME“$([ -f "$CLOUD_CONF" ] && echo " (ändern)" || echo " (neu)")"
    cloud_rclone_install || die "rclone konnte nicht installiert werden – nichts verändert."
    ok "rclone $RCLONE_VERSION ($CLOUD_BIN)"
    mkdir -p "$(dirname "$CLOUD_RCLONE_CONF")"
    [ -f "$CLOUD_RCLONE_CONF" ] || ( umask 077; : > "$CLOUD_RCLONE_CONF" )
    chown root:root "$CLOUD_RCLONE_CONF" 2>/dev/null || true; chmod 600 "$CLOUD_RCLONE_CONF"
    cat <<EOF

  Gleich startet „rclone config“ (Zugänge landen nur in $CLOUD_RCLONE_CONF, 0600, nur root – alle Ziele teilen sich die Datei):
    n = neuer Zugang (Name z. B. gdrive, hetzner-s3, storagebox) · vorhandenen Zugang behalten: q
  Google Drive – mit EIGENEM Client (die Standard-client_id von rclone wird 2026 abgeschaltet):
    Google Cloud Console → Projekt → „Google Drive API“ aktivieren → OAuth-Zustimmungsbildschirm (extern, Bereich
    …/auth/drive.file, App veröffentlichen) → Anmeldedaten → OAuth-Client „Desktop-App“. client_id und client_secret bei rclone
    eintragen, scope = drive.file. „Use web browser …?“ mit n beantworten; auf deinem PC (mit Browser):
    rclone authorize "drive" "CLIENT_ID" "CLIENT_SECRET"  – den Token-Block hier einfügen. OneDrive/Dropbox genauso („onedrive“/„dropbox“).
  Hetzner Object Storage (S3): Typ s3, Provider „Hetzner“ (fehlt er in der Liste: „Other“), Endpoint z. B. fsn1.your-objectstorage.com,
    Schlüssel nur für diesen Bucket. Object Lock beim Anlegen des Buckets einschalten – die Tage fragt dieses Script gleich.
  Hetzner Storage Box: Typ sftp, Host uNNNNN.your-storagebox.de, Port 23, Benutzer uNNNNN, SSH-Schlüssel statt Passwort
    (vorher einmal: ssh-copy-id -p 23 -s uNNNNN@uNNNNN.your-storagebox.de).
  Die Backups sind schon mit age verschlüsselt – ein zusätzliches „crypt“-Ziel ist nicht nötig.

EOF
    cloud_rc config || warn "rclone config wurde mit Fehler beendet."
    chmod 600 "$CLOUD_RCLONE_CONF" 2>/dev/null || true
    local remotes first
    remotes=$(cloud_rc listremotes 2>/dev/null | sed 's/:$//' || true)
    [ -n "$remotes" ] || die "Kein Zugang angelegt – erneut: ghostnode cloud einrichten $CLOUD_NAME"
    first=${remotes%%$'\n'*}
    grep -qxF -- "$CLOUD_NAME" <<<"$remotes" && first=$CLOUD_NAME   # Zugang mit dem Namen des Ziels vorschlagen (sonst landet Enter beim ersten Zugang der Liste)
    [ -n "${CLOUD_REMOTE:-}" ] && ! grep -qxF -- "$CLOUD_REMOTE" <<<"$remotes" && CLOUD_REMOTE=""
    echo "  Vorhandene Zugänge: $(tr '\n' ' ' <<<"$remotes")"
    read -r -p "  Welcher Zugang für Ziel „$CLOUD_NAME“? [${CLOUD_REMOTE:-$first}]: " r; CLOUD_REMOTE=${r:-${CLOUD_REMOTE:-$first}}; CLOUD_REMOTE=${CLOUD_REMOTE%:}
    grep -qxF -- "$CLOUD_REMOTE" <<<"$remotes" || die "Zugang „$CLOUD_REMOTE“ gibt es nicht (vorhanden: $(tr '\n' ' ' <<<"$remotes"))."
    read -r -p "  Ordner im Ziel (bei S3/B2: bucket/ordner) [$CLOUD_DIR]: " r; CLOUD_DIR=${r:-$CLOUD_DIR}; CLOUD_DIR=${CLOUD_DIR#/}
    read -r -p "  Wie viele Tage in der Cloud behalten (je Tag das letzte Backup)? [$CLOUD_KEEP]: " r; CLOUD_KEEP=${r:-$CLOUD_KEEP}
    read -r -p "  Bandbreite begrenzen (z. B. 10M; Enter = ${CLOUD_BWLIMIT:-unbegrenzt}, - = unbegrenzt): " r
    if [ "$r" = - ]; then CLOUD_BWLIMIT=; elif [ -n "$r" ]; then CLOUD_BWLIMIT=$r; fi
    cloud_remote_info "$CLOUD_REMOTE"; CLOUD_TYPE=$CR_TYPE; [ "$CLOUD_TYPE" = "?" ] && CLOUD_TYPE=
    case "$CLOUD_TYPE" in
        s3|b2) read -r -p "  Object Lock im Bucket – Sperrtage (0 = aus; alte Backups werden erst nach Sperrtage + 1 gelöscht) [$CLOUD_LOCK_DAYS]: " r
               CLOUD_LOCK_DAYS=${r:-$CLOUD_LOCK_DAYS} ;;
        *) CLOUD_LOCK_DAYS=0 ;;
    esac
    cloud_valid || die "Eingabe ungültig – nichts gespeichert."
    if declare -F spi_conflict >/dev/null; then   # 📥 nie der Zugang des Cloud-Imports (Host/Benutzer ggf. aus dem rclone-Zugang)
        local ch=$CLOUD_HOST cu=$CLOUD_USER sec
        if [ -z "$ch" ] || [ -z "$cu" ]; then
            sec=$(awk -v n="[$CLOUD_REMOTE]" '$0==n{f=1; next} /^\[/{f=0} f && /^[[:space:]]*(host|user)[[:space:]]*=/' "$CLOUD_RCLONE_CONF" 2>/dev/null || true)
            [ -n "$ch" ] || ch=$(sed -n 's/^[[:space:]]*host[[:space:]]*=[[:space:]]*\([A-Za-z0-9.:-]*\).*/\1/p' <<<"$sec" | head -n 1)
            [ -n "$cu" ] || cu=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([A-Za-z0-9._-]*\).*/\1/p' <<<"$sec" | head -n 1)
        fi
        [ -z "$cu" ] || spi_conflict "$ch" "$cu" || die "Nie der Zugang des Cloud-Imports – nichts gespeichert."
        [ -z "$cu" ] || ! declare -F ma_conflict >/dev/null || ma_conflict "$cu" || die "Nie der Zugang der Medien-Ablage – nichts gespeichert."   # 🖼
    fi
    local other
    other=$(cloud_andere "$CLOUD_NAME" "$CLOUD_REMOTE" "$CLOUD_DIR" | paste -sd, -)
    [ -n "$other" ] && warn "Ziel „$other“ nutzt schon denselben Ordner $CLOUD_REMOTE:$CLOUD_DIR – beide räumen dort auf (anderen Ordner nehmen ist sicherer)."
    CLOUD_ENABLED=1; cloud_save || die "Einstellungen ließen sich nicht speichern ($CLOUD_CONF)."
    cloud_install_uploader || warn "Upload-Script ließ sich nicht schreiben ($CLOUD_UPLOADER)."
    ok "Gespeichert: Ziel „$CLOUD_NAME“ = $CLOUD_REMOTE:$CLOUD_DIR (Typ ${CLOUD_TYPE:-?}), behalten: $CLOUD_KEEP Tage$([ "$CLOUD_LOCK_DAYS" -gt 0 ] && echo ", Object Lock $CLOUD_LOCK_DAYS Tage") – ab jetzt täglich nach dem Backup"
    [ "$CR_CLIENT" = standard ] && warn "$(cloud_client_hint)"
    if cloud_test; then ok "Verbindungstest bestanden"; else warn "Verbindungstest fehlgeschlagen – Zugang prüfen und erneut: ghostnode cloud test $CLOUD_NAME"; fi
    [ -s "$CLOUD_RECIPIENTS" ] || warn "Backups sind noch unverschlüsselt – die Cloud-Kopie lehnt sie ab, bis ein öffentlicher age-Schlüssel in $CLOUD_RECIPIENTS steht (server/SECURITY.md)."
    read -r -p "  Neuestes Backup jetzt in Ziel „$CLOUD_NAME“ hochladen? [j/N]: " r
    case "$r" in j|J|ja|y|yes) cloud_upload || true ;; esac
    return 0
}
cloud_on_one() {
    cloud_load
    [ -f "$CLOUD_CONF" ] || die "Ziel „$CLOUD_NAME“ ist nicht eingerichtet – zuerst: ghostnode cloud einrichten $CLOUD_NAME"
    cloud_valid || die "Einstellungen von „$CLOUD_NAME“ ungültig – ghostnode cloud einrichten $CLOUD_NAME"
    [ -s "$CLOUD_RCLONE_CONF" ] || die "Zugang fehlt ($CLOUD_RCLONE_CONF) – ghostnode cloud einrichten $CLOUD_NAME"
    CLOUD_ENABLED=1; cloud_save || die "Speichern fehlgeschlagen ($CLOUD_CONF)."
    ok "Cloud-Kopie „$CLOUD_NAME“ eingeschaltet ($CLOUD_REMOTE:$CLOUD_DIR)"
}
cloud_off_one() {
    cloud_load
    CLOUD_ENABLED=0; cloud_save || die "Speichern fehlgeschlagen ($CLOUD_CONF)."
    ok "Cloud-Kopie „$CLOUD_NAME“ ausgeschaltet – vorhandene Backups in der Cloud bleiben (wieder an: ghostnode cloud an $CLOUD_NAME)"
}
cloud_on() {   # ghostnode cloud an [NAME] – ohne Namen alle Ziele
    local rc=0
    cloud_each cloud_on_one "${1:-}" || rc=$?
    cloud_install_uploader || true
    return "$rc"
}
cloud_off() {   # ghostnode cloud aus [NAME] – ohne Namen alle Ziele; Zugang bleibt, außer mit --zugang-loeschen (alle Ziele, nur im Terminal, mit Bestätigung)
    local rc=0
    if [ -n "$(cloud_names)" ] || [ -n "${1:-}" ]; then cloud_each cloud_off_one "${1:-}" || rc=$?
    else echo "  Cloud-Kopie war nicht eingerichtet."; fi
    if [ "$CLOUD_WIPE" != 1 ]; then
        [ -f "$CLOUD_RCLONE_CONF" ] && echo "  Zugang bleibt in $CLOUD_RCLONE_CONF (löschen – gilt für alle Ziele: ghostnode cloud aus --zugang-loeschen)"
        return "$rc"
    fi
    [ -z "${1:-}" ] || die "--zugang-loeschen nur ohne Namen – der Zugang gilt für alle Ziele (ghostnode cloud aus --zugang-loeschen)."
    # Bestätigung: im Terminal „LÖSCHEN“ eintippen; aus der Zentrale (--yes über den Agent) hat die Webseite „LÖSCHEN“, Passwort + 2FA und ggf. den Server-Code geprüft
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "--zugang-loeschen nur direkt im Terminal (Bestätigung nötig) oder aus der Zentrale."
        [ -f "$CLOUD_RCLONE_CONF" ] || { echo "  Kein Zugang gespeichert."; return 0; }
        local a; read -r -p "  Zugang ($CLOUD_RCLONE_CONF mit Tokens/Schlüsseln, für ALLE Ziele) wirklich löschen? Zum Bestätigen LÖSCHEN eingeben: " a
        [ "$a" = "LÖSCHEN" ] || { echo "  Abgebrochen – Zugang bleibt."; return 0; }
    fi
    cloud_keys_wipe
    [ -f "$CLOUD_RCLONE_CONF" ] || { echo "  Kein Zugang gespeichert."; return 0; }
    shred -u "$CLOUD_RCLONE_CONF" 2>/dev/null || rm -f "$CLOUD_RCLONE_CONF"
    ok "Zugang gelöscht. Tipp: den Zugriff auch beim Anbieter widerrufen (z. B. Google-Konto → Sicherheit → Drittanbieter-Apps, S3-Schlüssel löschen)."
}
cloud_remove() {   # ghostnode cloud entfernen NAME – nur im Terminal, mit Bestätigung; die Datei wird nur umbenannt (nichts gelöscht)
    local name=${1:-} a stamp n used rem
    [ -n "$name" ] || die "Aufruf: ghostnode cloud entfernen NAME (Namen: ghostnode cloud ziele)"
    cloud_use "$name" || die "Name ungültig."
    cloud_migrate >&2 || true
    [ -f "$CLOUD_CONF" ] && [ ! -L "$CLOUD_CONF" ] || die "Ziel „$name“ gibt es nicht (vorhanden: $(cloud_names | tr '\n' ' '))."
    cloud_load; rem=$CLOUD_REMOTE
    echo "  Ziel „$name“: $(cloud_target) – wird nicht mehr beschickt. Backups in der Cloud bleiben$([ "$CLOUD_WIPE" = 1 ] && echo "; Zugang wird gelöscht" || echo " und der rclone-Zugang bleibt")."
    if [ "${YES:-0}" != 1 ]; then   # aus der Zentrale (--yes über den Agent): dort wurde der Name eingetippt + Passwort/2FA geprüft
        [ -t 0 ] || die "„ghostnode cloud entfernen“ nur direkt im Terminal (Bestätigung nötig) oder aus der Zentrale."
        read -r -p "  Zum Bestätigen den Namen des Ziels eingeben: " a
        [ "$a" = "$name" ] || { echo "  Abgebrochen – nichts verändert."; return 0; }
    fi
    stamp=$(date +%Y%m%d-%H%M%S)
    mv -f "$CLOUD_CONF" "$CLOUD_CONF.entfernt-$stamp" || die "Umbenennen fehlgeschlagen."
    [ -f "$CLOUD_STATUS" ] && mv -f "$CLOUD_STATUS" "$CLOUD_STATUS.entfernt-$stamp"
    ok "Ziel „$name“ entfernt (Einstellungen bleiben als ${CLOUD_CONF##*/}.entfernt-$stamp)."
    used=$(cloud_andere "$name" "$rem")
    if [ "$CLOUD_WIPE" = 1 ]; then cloud_forget_access "$name" "$rem" "$used"
    elif [ -z "$used" ]; then echo "  Zugang „$rem“ nutzt kein anderes Ziel mehr – löschen, falls nicht mehr gebraucht: ghostnode cloud entfernen NAME --zugang-loeschen (oder rclone --config $CLOUD_RCLONE_CONF config delete $rem)"; fi
    return 0
}
# ---- 💾 Zentrale: Ziele ohne Browser-Anmeldung anlegen, ändern, entfernen (auch aus der Webseite über den Root-Agent)
# Eigene Umsetzung. Gelesen (nur zur Orientierung): rclone.org/sftp (key_file, known_hosts_file), rclone.org/s3 (provider Other,
# endpoint, no_check_bucket), Hetzner-Doku „Storage Box – SSH-Keys“ (Port 23). Regeln: nie freie Shell; Geheimnisse (S3-Schlüssel)
# kommen nur über stdin und landen nur in rclone.conf (0600 root, atomar ersetzt) – nie auf argv, im Protokoll oder im Status.
# Vorhandene Zugänge in rclone.conf werden nie überschrieben; neue Zugänge heißen gn-<ziel>.
cloud_rconf_has() { [ -f "$CLOUD_RCLONE_CONF" ] && grep -qxF "[$1]" "$CLOUD_RCLONE_CONF"; }
cloud_rconf_write() {   # cloud_rconf_write → neuer Inhalt kommt auf stdin; atomar (temporäre Datei 0600 im selben Ordner, dann umbenennen)
    local d tmp; d=$(dirname "$CLOUD_RCLONE_CONF"); mkdir -p "$d"
    tmp=$(umask 077; mktemp "$d/.rclone.conf.XXXXXX") || return 1
    if ! cat > "$tmp"; then rm -f "$tmp"; return 1; fi
    chmod 600 "$tmp"; chown root:root "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$CLOUD_RCLONE_CONF"
}
cloud_rconf_append() {   # Abschnitt (stdin) anhängen – alter Inhalt bleibt unverändert davor
    local sec; sec=$(cat)
    { if [ -s "$CLOUD_RCLONE_CONF" ]; then cat "$CLOUD_RCLONE_CONF"; [ -n "$(tail -c 1 "$CLOUD_RCLONE_CONF")" ] && echo; echo; fi; printf '%s\n' "$sec"; } | cloud_rconf_write
}
cloud_rconf_drop() {   # Abschnitt [NAME] entfernen (nur genau diesen)
    [ -f "$CLOUD_RCLONE_CONF" ] || return 0
    awk -v n="[$1]" '$0==n{skip=1; next} /^\[/{skip=0} !skip' "$CLOUD_RCLONE_CONF" | cloud_rconf_write
}
cloud_keys_wipe() {   # alle eigenen SSH-Schlüssel der Cloud-Ziele löschen (nur Dateien in $CLOUD_KEYS_D, keine Links)
    local f
    for f in "$CLOUD_KEYS_D"/*; do [ -f "$f" ] && [ ! -L "$f" ] && { shred -u "$f" 2>/dev/null || rm -f "$f"; }; done
    return 0
}
cloud_forget_access() {   # cloud_forget_access ZIEL ZUGANG "ANDERE NUTZER" – Zugang eines entfernten Ziels löschen
    local name=$1 rem=$2 used=${3:-} f
    if [ -n "$used" ]; then warn "Zugang „$rem“ bleibt in rclone.conf – ihn nutzt noch: $(tr '\n' ' ' <<<"$used")"
    elif cloud_rconf_has "$rem"; then
        if cloud_rconf_drop "$rem"; then ok "Zugang „$rem“ aus $CLOUD_RCLONE_CONF gelöscht"; else cloud_err "Zugang „$rem“ ließ sich nicht löschen."; fi
    fi
    for f in "$CLOUD_KEYS_D/$name" "$CLOUD_KEYS_D/$name.pub" "$CLOUD_KEYS_D/$name.known_hosts"; do
        [ -f "$f" ] && [ ! -L "$f" ] && { shred -u "$f" 2>/dev/null || rm -f "$f"; }
    done
    echo "  Tipp: den Zugang auch beim Anbieter widerrufen (S3-Schlüssel löschen, SSH-Schlüssel aus der Storage Box entfernen)."
}
cloud_new() {   # ghostnode cloud neu NAME --typ=sftp|s3 … – nur neue Ziele; startet ausgeschaltet (S3: nach bestandenem Test an)
    local name=${1:-} remote key kh scan id= sec= ep
    cloud_use "$name" || die "Name ungültig – nichts verändert."
    cloud_migrate >&2 || true
    [ ! -e "$CLOUD_CONF" ] && [ ! -L "$CLOUD_CONF" ] || die "Ziel „$name“ gibt es schon – ändern: ghostnode cloud aendern $name"
    remote="gn-$name"
    cloud_rconf_has "$remote" && die "Zugang „$remote“ steht schon in $CLOUD_RCLONE_CONF – nichts verändert (alten Zugang zuerst löschen)."
    cloud_load
    CLOUD_REMOTE=$remote; CLOUD_ENABLED=0; CLOUD_LOCK_DAYS=0
    [ -z "$CO_DIR" ] || CLOUD_DIR=${CO_DIR#/}
    [ -z "$CO_KEEP" ] || CLOUD_KEEP=$CO_KEEP
    case "$CO_BW" in -|'') CLOUD_BWLIMIT= ;; *) CLOUD_BWLIMIT=$CO_BW ;; esac
    case "$CO_TYP" in
        sftp)
            cloud_host_ok "$CO_HOST" || die "Host ungültig: „$CO_HOST“ (z. B. u123456.your-storagebox.de)"
            cloud_user_ok "$CO_USER" || die "Benutzer ungültig: „$CO_USER“ (z. B. u123456 oder u123456-sub1)"
            CO_PORT=${CO_PORT:-23}; cloud_port_ok "$CO_PORT" || die "Port ungültig: „$CO_PORT“"
            [ -z "$CO_LOCK" ] || [ "$CO_LOCK" = 0 ] || die "Object Lock gibt es nur bei S3."
            CLOUD_TYPE=sftp; CLOUD_HOST=$CO_HOST; CLOUD_USER=$CO_USER; CLOUD_PORT=$CO_PORT ;;
        s3)
            ep=$CO_ENDPOINT; ep=${ep#https://}; ep=${ep%/}
            [[ "$CO_ENDPOINT" == http://* ]] && die "Endpoint nur mit https."
            cloud_endpoint_ok "$ep" || die "Endpoint ungültig: „$CO_ENDPOINT“ (z. B. fsn1.your-objectstorage.com)"
            [ -z "$CO_REGION" ] || [ "$CO_REGION" = - ] || cloud_region_ok "$CO_REGION" || die "Region ungültig: „$CO_REGION“"
            CLOUD_TYPE=s3; CLOUD_HOST=$ep; CLOUD_USER=; CLOUD_PORT=; CLOUD_LOCK_DAYS=${CO_LOCK:-0} ;;
        *) die "Typ fehlt: --typ=sftp (Hetzner Storage Box, SFTP) oder --typ=s3 (S3-kompatibel). Google Drive, OneDrive, Dropbox brauchen eine Anmeldung im Browser: ghostnode cloud einrichten $name" ;;
    esac
    cloud_valid || die "Eingabe ungültig – nichts gespeichert."
    [ "$CLOUD_TYPE" != sftp ] || ! declare -F spi_conflict >/dev/null || spi_conflict "$CLOUD_HOST" "$CLOUD_USER" || die "Nie der Zugang des Cloud-Imports – nichts gespeichert."   # 📥 ghostnode speicher import
    [ "$CLOUD_TYPE" != sftp ] || ! declare -F ma_conflict >/dev/null || ma_conflict "$CLOUD_USER" || die "Nie der Zugang der Medien-Ablage – nichts gespeichert."   # 🖼
    if [ "$CLOUD_TYPE" = s3 ]; then   # Zugangsdaten nur über stdin (zwei Zeilen: Schlüssel-ID, Geheimnis) oder verdeckt im Terminal – nie über argv
        if [ "$CO_STDIN" = 1 ]; then IFS= read -r id || true; IFS= read -r sec || true
        elif [ -t 0 ]; then read -r -p "  Access Key ID: " id; read -r -s -p "  Secret Access Key (verdeckt): " sec; echo
        else die "S3-Zugang fehlt (im Terminal fragen oder --zugang-stdin)."; fi
        id=${id%$'\r'}; sec=${sec%$'\r'}
        cloud_cred_ok "$id" && cloud_cred_ok "$sec" || { id=; sec=; die "S3-Zugang ungültig (8–128 Zeichen: Buchstaben, Ziffern, + / = . _ ~ -) – nichts gespeichert."; }
    fi
    [ -x "$CLOUD_BIN" ] || ( cloud_rclone_install ) || warn "rclone $RCLONE_VERSION fehlt noch – Test und Uploads gehen erst danach (ghostnode update)."
    mkdir -p "$(dirname "$CLOUD_RCLONE_CONF")"
    if [ "$CLOUD_TYPE" = sftp ]; then
        install -d -m 700 "$CLOUD_KEYS_D"; chown root:root "$CLOUD_KEYS_D" 2>/dev/null || true
        key=$CLOUD_KEYS_D/$name; kh=$key.known_hosts
        [ -L "$key" ] || [ -L "$key.pub" ] || [ -L "$kh" ] && die "Schlüsseldatei ist ein Link – abgebrochen."
        if [ -e "$key" ] || [ -e "$key.pub" ]; then local st; st=$(date +%Y%m%d-%H%M%S); mv -f "$key" "$key.alt-$st" 2>/dev/null; mv -f "$key.pub" "$key.pub.alt-$st" 2>/dev/null; fi
        rm -f "$kh"
        scan=$(ssh-keyscan -T 10 -p "$CLOUD_PORT" -t ed25519,ecdsa,rsa "$CLOUD_HOST" 2>/dev/null | grep -E "^(\[${CLOUD_HOST//./\\.}\]:$CLOUD_PORT|${CLOUD_HOST//./\\.}) (ssh-ed25519|ecdsa-sha2-nistp[0-9]+|ssh-rsa) [A-Za-z0-9+/=]+\$" || true)
        [ -n "$scan" ] || die "Host-Schlüssel von $CLOUD_HOST:$CLOUD_PORT nicht abrufbar (Host/Port prüfen) – nichts gespeichert."
        ( umask 077; printf '%s\n' "$scan" > "$kh" ) || die "known_hosts ließ sich nicht schreiben."
        ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-cloud-$name" -f "$key" </dev/null >/dev/null ) || { rm -f "$kh"; die "SSH-Schlüssel ließ sich nicht erzeugen – nichts gespeichert."; }
        chmod 600 "$key" "$kh"; chmod 644 "$key.pub"
        printf '[%s]\ntype = sftp\nhost = %s\nuser = %s\nport = %s\nkey_file = %s\nknown_hosts_file = %s\n' "$remote" "$CLOUD_HOST" "$CLOUD_USER" "$CLOUD_PORT" "$key" "$kh" | cloud_rconf_append \
            || { rm -f "$key" "$key.pub" "$kh"; die "rclone.conf ließ sich nicht schreiben – nichts gespeichert."; }
    else
        { printf '[%s]\ntype = s3\nprovider = Other\nenv_auth = false\n' "$remote"
          printf 'access_key_id = %s\nsecret_access_key = %s\n' "$id" "$sec"
          printf 'endpoint = https://%s\n' "$CLOUD_HOST"
          [ -z "$CO_REGION" ] || [ "$CO_REGION" = - ] || printf 'region = %s\n' "$CO_REGION"
          printf 'acl = private\nno_check_bucket = true\n'; } | cloud_rconf_append || { id=; sec=; die "rclone.conf ließ sich nicht schreiben – nichts gespeichert."; }
        id=; sec=
    fi
    if ! cloud_save; then cloud_rconf_drop "$remote"; [ "$CLOUD_TYPE" = sftp ] && rm -f "$key" "$key.pub" "$kh"; die "Einstellungen ließen sich nicht speichern ($CLOUD_CONF) – Zugang wieder entfernt."; fi
    cloud_install_uploader || true
    ok "Ziel „$name“ angelegt: $CLOUD_TYPE · $(cloud_target) · behalten $CLOUD_KEEP Tage$([ "$CLOUD_LOCK_DAYS" -gt 0 ] && echo " · Object Lock $CLOUD_LOCK_DAYS T") – noch aus"
    if [ "$CLOUD_TYPE" = sftp ]; then
        echo "  Öffentlicher Schlüssel (in der Storage Box eintragen):"
        echo "    $(cat "$key.pub")"
        echo "  Hetzner Console → Storage Box → (Sub-account) → SSH-Schlüssel hinzufügen, oder per SFTP in .ssh/authorized_keys ergänzen."
        echo "  Danach: ghostnode cloud test $name, dann: ghostnode cloud an $name"
    elif cloud_test; then
        CLOUD_ENABLED=1; cloud_save && ok "Verbindungstest bestanden – Ziel „$name“ ist an (täglich nach dem Backup)."
    else
        warn "Verbindungstest fehlgeschlagen – Ziel „$name“ bleibt aus. Angaben prüfen: ghostnode cloud test $name"
    fi
    return 0
}
cloud_edit() {   # ghostnode cloud aendern NAME [--dir=…] [--keep=N] [--bwlimit=…|-] [--lock=N] [--an|--aus] – nur die dokumentierten Einstellungen
    local name=${1:-} before
    cloud_use "$name" || die "Name ungültig – nichts verändert."
    cloud_migrate >&2 || true
    [ -f "$CLOUD_CONF" ] && [ ! -L "$CLOUD_CONF" ] || die "Ziel „$name“ gibt es nicht (vorhanden: $(cloud_names | tr '\n' ' '))."
    [ -n "$CO_DIR$CO_KEEP$CO_BW$CO_LOCK$CO_AN" ] || die "Nichts zu ändern – Aufruf: ghostnode cloud aendern NAME [--dir=ORDNER] [--keep=N] [--bwlimit=10M|-] [--lock=TAGE] [--an|--aus]"
    cloud_load
    before="$CLOUD_ENABLED|$CLOUD_DIR|$CLOUD_KEEP|$CLOUD_BWLIMIT|$CLOUD_LOCK_DAYS"
    [ -z "$CO_DIR" ] || CLOUD_DIR=${CO_DIR#/}
    [ -z "$CO_KEEP" ] || CLOUD_KEEP=$CO_KEEP
    case "$CO_BW" in '') ;; -) CLOUD_BWLIMIT= ;; *) CLOUD_BWLIMIT=$CO_BW ;; esac
    if [ -n "$CO_LOCK" ]; then
        case "$CLOUD_TYPE" in s3|b2) CLOUD_LOCK_DAYS=$CO_LOCK ;; *) [ "$CO_LOCK" = 0 ] || die "Object Lock gibt es nur bei S3/B2 – nichts verändert." ;; esac
    fi
    case "$CO_AN" in '') ;; 0|1) CLOUD_ENABLED=$CO_AN ;; *) die "--an/--aus ungültig." ;; esac
    cloud_valid || die "Eingabe ungültig – nichts verändert."
    if [ "$CLOUD_ENABLED" = 1 ]; then [ -s "$CLOUD_RCLONE_CONF" ] || die "Zugang fehlt ($CLOUD_RCLONE_CONF) – Ziel bleibt aus."; fi
    if [ "$before" = "$CLOUD_ENABLED|$CLOUD_DIR|$CLOUD_KEEP|$CLOUD_BWLIMIT|$CLOUD_LOCK_DAYS" ]; then echo "  Keine Änderung."; return 0; fi
    local other
    other=$(cloud_andere "$CLOUD_NAME" "$CLOUD_REMOTE" "$CLOUD_DIR" | paste -sd, -)
    [ -n "$other" ] && warn "Ziel „$other“ nutzt schon denselben Ordner $CLOUD_REMOTE:$CLOUD_DIR – beide räumen dort auf (anderen Ordner nehmen ist sicherer)."
    cloud_save || die "Speichern fehlgeschlagen ($CLOUD_CONF)."
    cloud_install_uploader || true
    ok "Ziel „$name“ geändert: $([ "$CLOUD_ENABLED" = 1 ] && echo an || echo aus) · $(cloud_target) · behalten $CLOUD_KEEP Tage · Bandbreite ${CLOUD_BWLIMIT:-unbegrenzt}$([ "$CLOUD_LOCK_DAYS" -gt 0 ] && echo " · Object Lock $CLOUD_LOCK_DAYS T")"
}
cmd_cloud() {   # ghostnode cloud [ziele|status [NAME]|einrichten [NAME]|test|jetzt|liste [NAME]|an|aus [NAME] [--zugang-loeschen]|entfernen NAME]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do
        case "$a" in
            --zugang-loeschen) CLOUD_WIPE=1 ;; --zugang-stdin) CO_STDIN=1 ;;
            --typ=*) CO_TYP=${a#*=} ;; --host=*) CO_HOST=${a#*=} ;; --benutzer=*|--user=*) CO_USER=${a#*=} ;; --port=*) CO_PORT=${a#*=} ;;
            --dir=*|--ordner=*) CO_DIR=${a#*=} ;; --keep=*|--behalten=*) CO_KEEP=${a#*=} ;; --bwlimit=*) CO_BW=${a#*=}; [ -n "$CO_BW" ] || CO_BW=- ;;
            --lock=*) CO_LOCK=${a#*=} ;; --endpoint=*) CO_ENDPOINT=${a#*=} ;; --region=*) CO_REGION=${a#*=} ;;
            --an) CO_AN=1 ;; --aus) CO_AN=0 ;; --an=*) CO_AN=${a#*=} ;;
            -*) ;; *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        ziele|targets) cloud_targets ;;
        status) cloud_status "${pos[1]:-}" || exit 1 ;;
        einrichten|setup) cloud_setup "${pos[1]:-}" ;;
        test) cloud_each cloud_test "${pos[1]:-}" || exit 1 ;;
        jetzt|upload) local CLOUD_DEADLINE; CLOUD_DEADLINE=$(($(date +%s) + CLOUD_TOTAL_TIMEOUT)); cloud_each cloud_upload "${pos[1]:-}" || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        liste|list) cloud_each cloud_list "${pos[1]:-}" || exit 1 ;;
        an|on) cloud_on "${pos[1]:-}" || exit 1 ;;
        aus|off) cloud_off "${pos[1]:-}" || exit 1 ;;
        entfernen|remove) cloud_remove "${pos[1]:-}" ;;
        neu|new) cloud_new "${pos[1]:-}" ;;
        aendern|ändern|edit) cloud_edit "${pos[1]:-}" ;;
        *) die "Aufruf: ghostnode cloud [ziele|status [NAME]|einrichten [NAME]|neu NAME --typ=sftp|s3 …|aendern NAME …|test|jetzt|liste [NAME]|an|aus [NAME]|entfernen NAME [--zugang-loeschen]] (aus --zugang-loeschen löscht alle Zugänge)" ;;
    esac
}
# <<< gn-cloud
