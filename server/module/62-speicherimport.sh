# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-speicherimport: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-speicherimport (Umzug aus einer Cloud auf die Storage Box – Tests lösen diesen Block heraus und prüfen ihn mit Mocks:
#     tools/tests/speicherimport_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): rclone.org/onedrive (access_scopes, drive_id/drive_type),
# rclone.org/drive (scope drive.readonly, export_formats, skip_shortcuts, shared_with_me), rclone.org/dropbox, rclone.org/pcloud
# (hostname eapi/api), rclone.org/box, rclone.org/iclouddrive (Apple-ID + 2FA, nur über „rclone config“), rclone.org/remote_setup
# („rclone authorize“ auf einem Rechner mit Browser), rclone.org/commands/rclone_config_update (--non-interactive, config_*-Antworten),
# rclone.org/commands/rclone_obscure („-“ liest von stdin), rclone.org/commands/rclone_check (--one-way, --combined).
# Werkzeug: dieselbe fest eingetragene, geprüfte rclone-Version wie Cloud-Kopie und Zusatzspeicher (RCLONE_VERSION, SP_BIN).
#   Zweck    EINMALIGER Umzug WEG von einer Cloud (OneDrive, Google Drive, Dropbox, pCloud, Box, iCloud Drive) auf die eigene
#            Hetzner Storage Box (EU): „rclone copy“ – nie sync, nie löschen, die Quelle wird nie verändert (wo möglich: nur-Lese-Zugriff).
#   Trennung Eigener Sub-Account NUR für den Import: nie der Zugang eines Backup-Ziels (ghostnode cloud), nie der Zusatzspeicher-Zugang
#            (SP_USER), nie das Hauptkonto uNNNNN (sieht alle Sub-Account-Ordner). Eigene rclone.conf in /etc/ghostnode/import
#            (0700/0600, nur root); Passwort der Box nur „rclone obscure“ (über stdin), Token nur über stdin (read -s), nie in argv/Protokoll.
#   Ablauf   einrichten ANBIETER (nur Terminal) → start (Hintergrund: systemd-run, übersteht SSH-Abbruch) → pruefen (rclone check
#            --one-way + Anzahl/Größe; „vollständig“ nur bei 0 Unterschieden) → entfernen (Zugang + Token löschen).
#            stoppen hält an; erneut start setzt fort (copy überträgt nur Fehlendes).
#   Backup   /etc/ghostnode/import ist NICHT im täglichen Backup (Token eines US-Dienstes gehören nicht ins Archiv: ghostnode-backup
#            schließt den Ordner aus). Importierte Dateien liegen nur auf der Storage Box – nicht im täglichen Backup.
SPI_DIR=${SPI_DIR:-$CONF_DIR/import}
SPI_CONF=${SPI_CONF:-$SPI_DIR/import.conf}
SPI_RCONF=${SPI_RCONF:-$SPI_DIR/rclone.conf}
SPI_KEY=${SPI_KEY:-$SPI_DIR/id_ed25519}
SPI_KH=${SPI_KH:-$SPI_DIR/known_hosts}
SPI_BIN=${SPI_BIN:-${SP_BIN:-/usr/local/bin/rclone}}
SPI_STATUS=${SPI_STATUS:-/var/lib/ghostnode/speicher-import.json}
SPI_JOB=${SPI_JOB:-/var/lib/ghostnode/speicher-import.job}
SPI_CHECK=${SPI_CHECK:-/var/lib/ghostnode/speicher-import.check}
SPI_LOG=${SPI_LOG:-/var/log/ghostnode-speicher-import.log}
SPI_LOCK=${SPI_LOCK:-/run/ghostnode-speicher-import.lock}
SPI_SAFETY=${SPI_SAFETY:-/var/lib/ghostnode/safety.json}   # Not-Aus/Wartung der Webseite (vom Agent, höchstens 30 min alt zählt)
SPI_SD_DIR=${SPI_SD_DIR:-/run/systemd/system}
SPI_UNIT=ghostnode-speicher-import
SPI_STATS=${SPI_STATS:-30s}
# Hetzner-Doku (Storage Box, SSH/SFTP): höchstens 10 gleichzeitige Verbindungen je Account, sonst Prüfsummenfehler; --checkers unter 8 empfohlen.
SPI_RC_CHECKERS=4
SPI_RC_PAR="--transfers 4 --checkers $SPI_RC_CHECKERS"
# OneDrive „Persönlicher Tresor“: Ordnername in der Wurzel je nach Sprache (Microsoft-Oberflächentexte); rclone kann ihn nicht lesen
# („invalidRequest: invalidResourceId: ObjectHandle is Invalid“) → je Name --exclude "/NAME/**" (rclone filtering: Verzeichnis-Regeln „dir/**“)
SPI_OD_VAULT=("Personal Vault" "Persönlicher Tresor" "Coffre-fort personnel" "Cassaforte personale" "Almacén personal" "Persoonlijke kluis"
    "Cofre Pessoal" "Osobní trezor" "Personligt valv" "Personlig hvælving" "Personlig hvelv" "Henkilökohtainen holvi" "Osobisty magazyn"
    "Személyes tároló" "Kişisel Kasa" "Личное хранилище" "个人保管库" "個人保存庫" "個人用 Vault" "개인 중요 보관소")
SPI_CLIENT_ID=; SPI_CLIENT_SECRET=   # nur Google, optional (eigener OAuth-Client); das Secret nur im Speicher + rclone.conf (0600), nie in argv/Protokoll
SPI_CONF_VARS=(SPI_ANBIETER SPI_HOST SPI_USER SPI_PORT SPI_AUTH SPI_ZIEL SPI_BWLIMIT SPI_REGION SPI_SINCE)
# Anbieter: Name | Anzeige | rclone-Typ | Land (us = US CLOUD Act, ch = Schweiz) | nur-Lese-Zugriff möglich (1/0) | Refresh-Token nötig (1/0)
SPI_ANBIETER_LISTE=(
    "onedrive|OneDrive (Microsoft)|onedrive|us|1|1"
    "google|Google Drive|drive|us|1|1"
    "dropbox|Dropbox|dropbox|us|0|1"
    "pcloud|pCloud|pcloud|ch|0|0"
    "box|Box|box|us|0|1"
    "icloud|iCloud Drive (Apple)|iclouddrive|us|0|0"
)
SPI_OD_SCOPES='Files.Read Files.Read.All Sites.Read.All offline_access'   # OneDrive nur lesen (rclone onedrive access_scopes)
SPIO_HOST=; SPIO_USER=; SPIO_PORT=; SPIO_ZIEL=; SPIO_BW=; SPIO_REGION=; SPIO_AUTH=; SPIO_JA=0; SPIO_FG=0; SPIO_LOG_DEL=0; SPIO_CLIENT_ID=
SPI_ANBIETER=; SPI_HOST=; SPI_USER=; SPI_PORT=23; SPI_AUTH=; SPI_ZIEL=; SPI_BWLIMIT=; SPI_REGION=; SPI_SINCE=

spi_tty() { [ -t 0 ]; }   # Eingaben (Token, Passwort) nur im Terminal – Tests ersetzen diese Funktion
spi_names() { local r; for r in "${SPI_ANBIETER_LISTE[@]}"; do printf '%s\n' "${r%%|*}"; done; }
spi_field() {   # spi_field ANBIETER 2..6
    local r a; for r in "${SPI_ANBIETER_LISTE[@]}"; do IFS='|' read -r -a a <<<"$r"; [ "${a[0]}" = "${1:-}" ] && { echo "${a[$(( $2 - 1 ))]}"; return 0; }; done
    return 1
}
spi_filter_args() {   # Filter-Optionen für copy/check: bei OneDrive den Persönlichen Tresor (nur Wurzelordner) auslassen – eine Zeile je Argument
    [ "$(spi_field "$SPI_ANBIETER" 3)" = onedrive ] || return 0
    local n; for n in "${SPI_OD_VAULT[@]}"; do printf '%s\n%s\n' --exclude "/$n/**"; done
}
spi_clean() { tr '\r' '\n' | LC_ALL=C tr -d '\000-\010\013\014\016-\037\177'; }   # Protokoll nur als reiner Text: \r → Zeilenumbruch, sonst keine Steuerzeichen
spi_known() { spi_field "${1:-}" 1 >/dev/null 2>&1; }
spi_rc() { "$SPI_BIN" --config "$SPI_RCONF" "$@"; }
spi_load() {
    SPI_ANBIETER=; SPI_HOST=; SPI_USER=; SPI_PORT=23; SPI_AUTH=; SPI_ZIEL=; SPI_BWLIMIT=; SPI_REGION=; SPI_SINCE=
    [ -r "$SPI_CONF" ] || return 0
    local line re="^(SPI_[A-Z_]+)='([^']*)'\$"
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ $re ]] || continue
        case " ${SPI_CONF_VARS[*]} " in *" ${BASH_REMATCH[1]} "*) printf -v "${BASH_REMATCH[1]}" '%s' "${BASH_REMATCH[2]}" ;; esac
    done < "$SPI_CONF"
    return 0
}
spi_save() { install -d -m 700 "$SPI_DIR" && save_kv "$SPI_CONF" "${SPI_CONF_VARS[@]}" && chmod 600 "$SPI_CONF"; }
spi_section() { awk -v n="[$1]" '$0==n{f=1; next} /^\[/{f=0} f' "$SPI_RCONF" 2>/dev/null; }   # Abschnitt der rclone.conf (nur intern, nie ausgeben)
spi_sec_has() { spi_section "$1" | grep -E "^[[:space:]]*$2[[:space:]]*=[[:space:]]*${3:-[^[:space:]]}" >/dev/null; }
spi_src_ready() {   # Quelle vollständig (OneDrive braucht ein gewähltes Laufwerk, iCloud den Abschnitt aus „rclone config“)?
    spi_sec_has quelle type "$(spi_field "$SPI_ANBIETER" 3)\$" || return 1
    [ "$SPI_ANBIETER" != onedrive ] || spi_sec_has quelle drive_id
}
spi_configured() { [ -f "$SPI_CONF" ] && [ -s "$SPI_RCONF" ] && spi_sec_has box type 'sftp$'; }
spi_lock_free() { [ -e "$SPI_LOCK" ] || return 0; ( exec 8<"$SPI_LOCK" && flock -n 8 ) 2>/dev/null; }
spi_running() { sp_systemctl is-active --quiet "$SPI_UNIT" 2>/dev/null || ! spi_lock_free; }   # auch für den Zusatzspeicher (Umzüge warten)
spi_lock() {
    mkdir -p "$(dirname "$SPI_LOCK")" 2>/dev/null || true
    exec 7>"$SPI_LOCK" || { sp_err "Sperrdatei $SPI_LOCK nicht schreibbar."; return 1; }
    flock -n 7 || { sp_err "Es läuft schon ein Import oder eine Prüfung (ghostnode speicher import status)."; return 1; }
}
spi_bw_ok() { [ -z "${1:-}" ] || [[ "$1" =~ ^[0-9]{1,5}(\.[0-9]{1,2})?[KMG]?$ ]]; }

# ---- Hinweise je Anbieter
spi_notice() {
    local l; l=$(spi_field "$1" 2)
    if [ "$(spi_field "$1" 4)" = us ]; then
        echo "  ⚠ $l ist ein US-Anbieter: Daten dort unterliegen dem US CLOUD Act und FISA (Section 702) – US-Behörden können darauf zugreifen,"
        echo "    auch auf Servern in der EU. Dieser Import ist ein EINMALIGER Umzug WEG davon auf deine Hetzner Storage Box (EU)."
    else
        echo "  ℹ $l ist ein Schweizer Anbieter (pCloud AG) – nicht direkt dem US CLOUD Act unterworfen; je nach Region liegen die Daten"
        echo "    in der EU (Luxemburg) oder in den USA (Dallas). Dieser Import ist ein einmaliger Umzug auf deine Hetzner Storage Box (EU)."
    fi
    if [ "$(spi_field "$1" 5)" = 1 ]; then echo "    Zugriff nur lesend ($([ "$1" = google ] && echo 'drive.readonly' || echo "$SPI_OD_SCOPES"))."
    else echo "    $l bietet in rclone keinen reinen Lese-Zugriff – der Import liest trotzdem nur (rclone copy, die Quelle wird nie verändert)."; fi
}
spi_missing() {   # was NICHT mitkommt (Status, Hilfe, Doku)
    case "$1" in
        onedrive) echo "Persönlicher Tresor (Personal Vault – vorher in einen normalen Ordner verschieben), „Für mich freigegeben“ (Shared with me), OneNote-Notizbücher (vorher exportieren), Versionsverlauf, Papierkorb" ;;
        google) echo "„Für mich freigegeben“ (nur eigene Ablage; Verknüpfungen werden übersprungen), geteilte Ablagen, Google Formulare/Sites/My Maps (nicht exportierbar), Versionsverlauf, Papierkorb; Google Docs/Tabellen/Präsentationen kommen als docx/xlsx/pptx" ;;
        dropbox) echo "Für mich freigegebene Ordner, die nicht „hinzugefügt“ sind, Versionsverlauf, gelöschte Dateien; Paper-Dokumente kommen als HTML/Markdown" ;;
        pcloud) echo "pCloud Crypto-Ordner (verschlüsselt – vorher in pCloud entschlüsseln), Papierkorb/Rewind, Freigaben anderer" ;;
        box) echo "Für mich freigegebene Ordner anderer, Box Notes nur als .boxnote-Datei, Versionsverlauf, Papierkorb" ;;
        icloud) echo "iCloud-Fotos (liegen nicht in iCloud Drive – eigener Export), Ordner anderer, Papierkorb; mit „Erweiterter Datenschutz“ oder ohne „Zugriff auf iCloud-Daten im Web“ geht es nicht" ;;
    esac
}
spi_pc_version() { local v=${RCLONE_VERSION:-v1.76.0}; echo "${v#v}"; }   # dieselbe fest eingetragene rclone-Version wie auf dem Server
spi_b64() { base64 -w0 | tr -d '='; }   # Konfigurations-Blob für „rclone authorize“ (ohne Auffüllzeichen, wie rclone ihn ausgibt)
spi_authorize_cmd() {   # Befehl für den PC der Besitzerin (Browser-Anmeldung), mit nur-Lese-Zugriff wo möglich
    case "$1" in
        onedrive) printf 'rclone authorize "onedrive" "%s"' "$(printf '{"access_scopes":"%s"}' "$SPI_OD_SCOPES" | spi_b64)" ;;
        google)
            # Eigener Client: rclone authorize <fs> <client_id> <client_secret> (rclone.org/commands/rclone_authorize); das Secret trägt die Besitzerin
            # am PC selbst ein – hier nie ausgegeben. Diese Form kennt keinen scope-Blob: Token mit Standard-Bereich „drive“, gelesen wird nur (copy).
            if [ -n "$SPI_CLIENT_ID" ]; then printf 'rclone authorize "drive" "%s" "DEIN_CLIENT_SECRET"' "$SPI_CLIENT_ID"
            else printf 'rclone authorize "drive" "%s"' "$(printf '{"scope":"drive.readonly"}' | spi_b64)"; fi ;;
        dropbox|pcloud|box) printf 'rclone authorize "%s"' "$1" ;;
    esac
}

# ---- Trennung: eigener Sub-Account nur für den Import
spi_same_acct() {   # spi_same_acct H1 U1 H2 U2 → 0 = derselbe Zugang. Hetzner-Benutzer (uNNNNN[-subN]) sind weltweit eindeutig:
                    # gleich unabhängig vom Host (IP, eigener DNS-Name …); sonst gleicher Benutzer auf derselben Box (sp_box_of)
    local u1=${2,,} u2=${4,,}
    [ -n "$u1" ] && [ "$u1" = "$u2" ] || return 1
    [[ "$u1" =~ ^u[0-9]+(-sub[0-9]+)?$ ]] && return 0
    [ "$(sp_box_of "${1,,}" "$u1")" = "$(sp_box_of "${3,,}" "$u2")" ]
}
spi_box_hu() {   # Host und Benutzer aus [box] der Import-rclone.conf → „HOST|USER“ (nur diese beiden Werte, nie Geheimnisse)
    local sec h u
    sec=$(awk '$0=="[box]"{f=1; next} /^\[/{f=0} f && /^[[:space:]]*(host|user)[[:space:]]*=/' "$SPI_RCONF" 2>/dev/null || true)
    h=$(sed -n 's/^[[:space:]]*host[[:space:]]*=[[:space:]]*\([A-Za-z0-9.:-]*\).*/\1/p' <<<"$sec" | head -n 1)
    u=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([A-Za-z0-9._-]*\).*/\1/p' <<<"$sec" | head -n 1)
    printf '%s|%s\n' "$h" "$u"
}
spi_conflict() {   # für „ghostnode cloud“ und „ghostnode speicher einrichten“: HOST USER ist der Zugang des Imports? → 1 (Grund auf stderr)
    local x h u
    [ -f "$SPI_CONF" ] || [ -s "$SPI_RCONF" ] || return 0
    for x in "$( spi_load; printf '%s|%s' "$SPI_HOST" "$SPI_USER" )" "$(spi_box_hu)"; do
        IFS='|' read -r h u <<<"$x"
        spi_same_acct "$1" "$2" "$h" "$u" && { sp_err "Abgelehnt: $2 ist der Zugang des Cloud-Imports (ghostnode speicher import) – jeder Zweck braucht einen eigenen Sub-Account."; return 1; }
    done
    return 0
}
spi_account_ok() {   # spi_account_ok HOST USER → 0 = erlaubt; sonst Grund auf stderr
    local h=${1,,} u=${2,,} n bh bu d
    if [[ "$u" =~ ^u[0-9]+$ ]]; then
        sp_err "Abgelehnt: $2 ist das Hauptkonto der Storage Box – es sieht alle Sub-Account-Ordner (auch Backups). Bitte einen eigenen Sub-Account anlegen (Hetzner Console → Storage Box → Sub-accounts)."; return 1
    fi
    if [[ "$h" == *.your-storagebox.de || "$h" == *.your-backup.de ]] && [[ ! "$u" =~ ^u[0-9]+-sub[0-9]+$ ]]; then
        sp_err "Abgelehnt: „$2“ ist kein Sub-Account (uNNNNN-subN) – der Import braucht einen eigenen Sub-Account."; return 1
    fi
    while IFS='|' read -r n bh bu d; do
        [ -n "$n" ] || continue
        spi_same_acct "$h" "$u" "$bh" "$bu" && { sp_err "Abgelehnt: Backup-Ziel „$n“ nutzt denselben Zugang ($bu) – der Import braucht einen EIGENEN Sub-Account, nie den der Backups."; return 1; }
    done < <(sp_backup_targets)
    ( sp_load; spi_same_acct "$h" "$u" "$SP_HOST" "$SP_USER" ) \
        && { sp_err "Abgelehnt: $2 ist der Zugang des Zusatzspeichers (ghostnode speicher) – der Import braucht einen eigenen Sub-Account."; return 1; }
    ! declare -F ma_conflict >/dev/null || ma_conflict "$u" || return 1   # 🖼 nie der Zugang der Medien-Ablage
    return 0
}

# ---- Token und Laufwerk (nur über stdin, nie in argv)
spi_token_check() {   # stdin: Ausgabe von „rclone authorize“ → stdout: Token als eine JSON-Zeile; rc≠0 = ungültig
    python3 -I -c '
import json, sys
s = sys.stdin.read(); a = s.find("{"); b = s.rfind("}")
try: j = json.loads(s[a:b + 1]) if a >= 0 and b > a else None
except ValueError: j = None
if not isinstance(j, dict) or not isinstance(j.get("access_token"), str) or len(j["access_token"]) < 10: sys.exit(1)
if sys.argv[1] == "1" and not (isinstance(j.get("refresh_token"), str) and j["refresh_token"]): sys.exit(2)
print(json.dumps(j, separators=(",", ":"), ensure_ascii=True))' "$1"
}
spi_token_read() {   # spi_token_read REFRESH-NÖTIG → gültiges Token auf stdout. Liest verdeckt mit „read -n“ (Terminal ohne kanonischen
                     # Zeilenmodus – keine 4095-Byte-Grenze je Zeile) und notfalls mehrere Zeilen (z. B. mit „Paste the following …“ eingefügt),
                     # bis ein vollständiges JSON da ist; höchstens 40 Zeilen, Abbruch bei „End paste“ oder einem abgeschlossenen, ungültigen JSON
    local acc="" line i t
    for i in $(seq 1 40); do
        IFS= read -r -s -n 65535 line || { [ -n "$line" ] || break; }
        acc+=$line
        t=$(printf '%s' "$acc" | spi_token_check "$1") && { printf '%s\n' "$t"; return 0; }
        [[ "$line" == *"End paste"* ]] && break
        [[ "$acc" == *"{"* && "$acc" == *"}" ]] && break
    done
    return 1
}
spi_drives_parse() {   # stdin: Frage von „rclone config update … --non-interactive“ → „ID<TAB>Beschreibung“ je Laufwerk
    python3 -I -c '
import json, re, sys
s = sys.stdin.read(); a = s.find("{"); b = s.rfind("}")
try: j = json.loads(s[a:b + 1]) if a >= 0 and b > a else {}
except ValueError: j = {}
o = j.get("Option") or {} if isinstance(j, dict) else {}
if o.get("Name") != "config_driveid": sys.exit(1)
for e in (o.get("Examples") or [])[:50]:
    v = str(e.get("Value", "")); h = re.sub(r"[\x00-\x1f\x7f-\x9f]", " ", str(e.get("Help", "")))[:120]
    if re.fullmatch(r"[A-Za-z0-9!._-]{1,200}", v): print(v + "\t" + h)'
}
spi_onedrive_drive() {   # Laufwerk wählen (Privat/Business) – nicht-interaktiv über die Fragen von rclone; sonst Anleitung für „rclone config“
    local out list n i=0 id line pick
    out=$(spi_rc config update quelle config_refresh_token=false config_type=onedrive --non-interactive 2>&1 || true)
    list=$(spi_drives_parse <<<"$out" || true)
    if [ -z "$list" ]; then
        sp_err "OneDrive-Laufwerke ließen sich nicht abfragen: $(sp_outerr "$out")"
        spi_manual_hint onedrive; return 1
    fi
    n=$(grep -c . <<<"$list")
    echo "  OneDrive-Laufwerke:"
    while IFS=$'\t' read -r id line; do i=$((i + 1)); echo "    $i) $line"; done <<<"$list"
    pick=1
    if [ "$n" -gt 1 ]; then read -r -p "  Welches Laufwerk importieren? [1]: " pick || pick=1; pick=${pick:-1}; fi
    [[ "$pick" =~ ^[0-9]{1,2}$ ]] && [ "$pick" -ge 1 ] && [ "$pick" -le "$n" ] || { sp_err "Auswahl ungültig."; return 1; }
    id=$(sed -n "${pick}p" <<<"$list" | cut -f1)
    out=$(spi_rc config update quelle config_refresh_token=false config_type=onedrive config_driveid="$id" config_drive_ok=true --non-interactive 2>&1 || true)
    spi_sec_has quelle drive_id || { sp_err "Laufwerk ließ sich nicht speichern: $(sp_outerr "$out")"; spi_manual_hint onedrive; return 1; }
    ok "OneDrive-Laufwerk gewählt ($(spi_section quelle | sed -n 's/^drive_type = //p' | head -n 1))"
}
spi_manual_hint() {   # geführte Einrichtung mit der eigenen Konfigurationsdatei (Fallback OneDrive, Standard iCloud)
    echo "  Von Hand (nur diese Datei, nie die der Backups):  $SPI_BIN config --config $SPI_RCONF"
    if [ "$1" = icloud ]; then
        echo "    n (neues Remote) → Name: quelle → Typ: iclouddrive → Apple-ID, Passwort, dann den 2FA-Code vom iPhone/Mac eingeben."
        echo "    Vorher in den iCloud-Einstellungen: „Erweiterter Datenschutz“ aus, „Zugriff auf iCloud-Daten im Web“ an."
        echo "    Die Anmeldung hält etwa 30 Tage; danach: $SPI_BIN config reconnect quelle: --config $SPI_RCONF"
    else
        echo "    e (Remote bearbeiten) → quelle → Werte übernehmen, „Already have a token – refresh?“ mit n beantworten,"
        echo "    „OneDrive Personal or Business“ wählen, dann das Laufwerk. Danach: ghostnode speicher import status"
    fi
}

# ---- Dateien, die das Script schreibt (Text auf stdout – so prüfbar; Geheimnisse nur aus Variablen über printf, nie argv)
spi_box_text() {   # spi_box_text OBSCURED-PASSWORT (leer = SSH-Schlüssel)
    printf '[box]\ntype = sftp\nhost = %s\nuser = %s\nport = %s\nknown_hosts_file = %s\n' "$SPI_HOST" "$SPI_USER" "$SPI_PORT" "$SPI_KH"
    if [ -n "${1:-}" ]; then printf 'pass = %s\n' "$1"; else printf 'key_file = %s\n' "$SPI_KEY"; fi
    printf '\n'
}
spi_src_text() {   # spi_src_text ANBIETER TOKEN
    printf '[quelle]\ntype = %s\ntoken = %s\n' "$(spi_field "$1" 3)" "$2"
    case "$1" in
        onedrive) printf 'access_scopes = %s\n' "$SPI_OD_SCOPES" ;;
        google) printf 'scope = drive.readonly\nexport_formats = docx,xlsx,pptx,svg\nskip_shortcuts = true\n'
            [ -z "$SPI_CLIENT_ID" ] || printf 'client_id = %s\nclient_secret = %s\n' "$SPI_CLIENT_ID" "$SPI_CLIENT_SECRET" ;;
        pcloud) printf 'hostname = %s\n' "$([ "${SPI_REGION:-eu}" = us ] && echo api.pcloud.com || echo eapi.pcloud.com)" ;;
        box) printf 'box_sub_type = user\n' ;;
    esac
    printf '\n'
}

# ---- Auftrags-Stand + status.json (ohne Geheimnisse)
spi_job() {   # spi_job ZUSTAND TEXT [PHASE PROZENT ÜBERTRAGEN GESAMT TEMPO RESTZEIT FEHLER]
    local tmp d; d=$(dirname "$SPI_JOB"); mkdir -p "$d" 2>/dev/null || true
    tmp=$(mktemp "$d/.speicher-import.job.XXXXXX" 2>/dev/null) || return 0
    if printf 'time=%s\nstate=%s\nmsg=%s\nphase=%s\npct=%s\ndone=%s\ntotal=%s\nspeed=%s\neta=%s\nerrors=%s\n' "$(date +%s)" "$(sp_clean "$1" 20)" "$(sp_clean "${2:-}")" \
        "$(sp_clean "${3:-}" 20)" "$(sp_clean "${4:-}" 3)" "$(sp_clean "${5:-}" 24)" "$(sp_clean "${6:-}" 24)" "$(sp_clean "${7:-}" 24)" "$(sp_clean "${8:-}" 24)" "$(sp_clean "${9:-}" 10)" > "$tmp" \
        && chmod 600 "$tmp" && mv -f "$tmp" "$SPI_JOB"; then return 0; fi
    rm -f "$tmp"; return 0
}
spi_kv() { [ -r "$1" ] && sed -n "s/^$2=//p" "$1" | head -n 1; return 0; }   # spi_kv DATEI SCHLÜSSEL
spi_complete() { [ "$(spi_kv "$SPI_CHECK" ok)" = 1 ]; }
spi_status_write() {
    local d tmp f k
    spi_load
    d=$(dirname "$SPI_STATUS"); mkdir -p "$d" 2>/dev/null || true
    tmp=$(mktemp "$d/.speicher-import.json.XXXXXX") || return 1
    if [ ! -f "$SPI_CONF" ]; then
        printf '{"configured":false,"time":%s}\n' "$(date +%s)" > "$tmp" && chmod 600 "$tmp" && mv -f "$tmp" "$SPI_STATUS" || { rm -f "$tmp"; return 1; }
        return 0
    fi
    {
        printf '{"configured":true,"time":%s,"anbieter":%s,"label":%s,"us":%s,"host":%s,"user":%s,"port":%s,"ziel":%s,"auth":%s,"bwlimit":%s,"since":%s,' "$(date +%s)" \
            "$(sp_json_str "$SPI_ANBIETER")" "$(sp_json_str "$(spi_field "$SPI_ANBIETER" 2)")" "$([ "$(spi_field "$SPI_ANBIETER" 4)" = us ] && echo true || echo false)" \
            "$(sp_json_str "$SPI_HOST")" "$(sp_json_str "$SPI_USER")" "$(sp_json_num "$SPI_PORT")" "$(sp_json_str "$SPI_ZIEL")" "$(sp_json_str "$SPI_AUTH")" "$(sp_json_str "$SPI_BWLIMIT")" "$(sp_json_num "$SPI_SINCE")"
        printf '"safety_warn":%s,' "$(sp_json_str "$(spi_safety_warn)")"
        printf '"ready":%s,"running":%s,"complete":%s,"missing_info":%s,"job":{' "$(spi_configured && spi_src_ready && echo true || echo false)" \
            "$(sp_systemctl is-active --quiet "$SPI_UNIT" 2>/dev/null && echo true || echo false)" "$(spi_complete && echo true || echo false)" "$(sp_json_str "$(spi_missing "$SPI_ANBIETER")")"
        f=1; for k in time state msg phase pct "done" total speed eta errors; do
            [ "$f" = 1 ] || printf ','; f=0
            case "$k" in time|pct|errors) printf '"%s":%s' "$k" "$(sp_json_num "$(spi_kv "$SPI_JOB" "$k")")" ;; *) printf '"%s":%s' "$k" "$(sp_json_str "$(spi_kv "$SPI_JOB" "$k")")" ;; esac
        done
        printf '},"check":{'
        f=1; for k in time rc ok missing differ errors src_count src_bytes dst_count dst_bytes; do
            [ "$f" = 1 ] || printf ','; f=0; printf '"%s":%s' "$k" "$(sp_json_num "$(spi_kv "$SPI_CHECK" "$k")")"
        done
        printf '}}\n'
    } > "$tmp" && chmod 600 "$tmp" && mv -f "$tmp" "$SPI_STATUS" || { rm -f "$tmp"; return 1; }
}

# ---- einrichten (nur Terminal)
spi_setup() {   # ghostnode speicher import einrichten ANBIETER [--host= --user= --port=23 --ziel= --bwlimit= --region=eu|us --passwort|--schluessel]
    local an=${1:-} r pw="" ob="" tok="" scan fp
    spi_known "$an" || die "Anbieter fehlt oder unbekannt – ghostnode speicher import einrichten $(spi_names | tr '\n' '|' | sed 's/|$//')"
    spi_tty || die "„ghostnode speicher import einrichten“ nur im Terminal (Token und Passwort werden verdeckt eingegeben)."
    command -v python3 >/dev/null 2>&1 || die "python3 fehlt (apt-get install python3) – nichts verändert."
    spi_running && die "Es läuft gerade ein Import – zuerst: ghostnode speicher import stoppen"
    spi_load
    if [ -f "$SPI_CONF" ] && [ "$SPIO_JA" != 1 ]; then
        read -r -p "  Es gibt schon einen Import-Zugang ($SPI_ANBIETER → $SPI_USER). Ersetzen? [j/N]: " r || r=
        case "$r" in j|J|ja|y|yes) ;; *) echo "  Abgebrochen – nichts verändert."; return 0 ;; esac
    fi
    echo "Umzug aus $(spi_field "$an" 2) auf die Storage Box"
    spi_notice "$an"
    echo "  Kommt NICHT mit: $(spi_missing "$an")."
    if [ "$an" = google ]; then
        echo "  Hinweis: Google-Import mit dem Standard-Client von rclone teilt sich ein Kontingent mit allen rclone-Nutzern – oft „Error 403: rate_limit_exceeded“."
        echo "  Dann später erneut versuchen, einen eigenen Client nutzen (einrichten google --client-id=ID, Secret wird verdeckt abgefragt) oder Google Takeout (takeout.google.com) verwenden."
    fi
    echo
    SPI_ANBIETER=$an
    SPI_CLIENT_ID=; SPI_CLIENT_SECRET=
    SPI_HOST=${SPIO_HOST:-$SPI_HOST}; SPI_USER=${SPIO_USER:-$SPI_USER}; SPI_PORT=${SPIO_PORT:-${SPI_PORT:-23}}
    [ -n "$SPIO_HOST" ] || { read -r -p "  Host der Storage Box (eigener Sub-Account NUR für den Import, z. B. u123456-sub3.your-storagebox.de)${SPI_HOST:+ [$SPI_HOST]}: " r || r=; SPI_HOST=${r:-$SPI_HOST}; }
    [ -n "$SPIO_USER" ] || { read -r -p "  Benutzer (z. B. u123456-sub3)${SPI_USER:+ [$SPI_USER]}: " r || r=; SPI_USER=${r:-$SPI_USER}; }
    sp_host_ok "$SPI_HOST" || die "Host ungültig: „$SPI_HOST“ – nichts verändert."
    sp_user_ok "$SPI_USER" || die "Benutzer ungültig: „$SPI_USER“ – nichts verändert."
    [[ "${SPI_USER,,}" == u123456* || "${SPI_HOST,,}" == u123456* ]] && die "„u123456…“ ist nur das Beispiel – deine echte Nummer steht in der Hetzner Console (Storage Box → Sub-accounts). Nichts verändert."
    sp_port_ok "$SPI_PORT" || die "Port ungültig: „$SPI_PORT“ – nichts verändert."
    spi_account_ok "$SPI_HOST" "$SPI_USER" || die "Import NICHT eingerichtet – nichts verändert."
    SPI_ZIEL=${SPIO_ZIEL:-$an}; SPI_ZIEL=${SPI_ZIEL#/}
    sp_pfad_ok "$SPI_ZIEL" || die "Zielordner ungültig: „$SPI_ZIEL“ – nichts verändert."
    SPI_BWLIMIT=${SPIO_BW:-$SPI_BWLIMIT}; [ "$SPI_BWLIMIT" = - ] && SPI_BWLIMIT=
    spi_bw_ok "$SPI_BWLIMIT" || die "Bandbreite ungültig: „$SPI_BWLIMIT“ (z. B. 20M) – nichts verändert."
    SPI_REGION=
    if [ "$an" = pcloud ]; then
        SPI_REGION=$SPIO_REGION
        [ -n "$SPI_REGION" ] || { read -r -p "  pCloud-Region deines Kontos: eu (Luxemburg) oder us (Dallas)? [eu]: " r || r=; SPI_REGION=${r:-eu}; }
        [[ "$SPI_REGION" =~ ^(eu|us)$ ]] || die "Region ungültig: „$SPI_REGION“ (eu oder us) – nichts verändert."
    fi
    SPI_AUTH=$SPIO_AUTH
    [ -n "$SPI_AUTH" ] || { read -r -p "  Anmeldung an der Box – nur p oder s eingeben (Enter = p; das Passwort wird erst danach verdeckt abgefragt): [p]asswort / [s]SH-Schlüssel? [p]: " r || r=; case "$r" in s|S) SPI_AUTH=schluessel ;; *) SPI_AUTH=passwort ;; esac; }
    [ -x "$SPI_BIN" ] || { { declare -F cloud_rclone_install >/dev/null && ( cloud_rclone_install ); } || die "rclone ließ sich nicht installieren – nichts verändert."; }
    install -d -m 700 "$SPI_DIR"; chown root:root "$SPI_DIR" 2>/dev/null || true; chmod 700 "$SPI_DIR"
    { [ -L "$SPI_RCONF" ] || [ -L "$SPI_KEY" ] || [ -L "$SPI_KH" ] || [ -L "$SPI_CONF" ]; } && die "Zugangsdatei in $SPI_DIR ist ein Link – abgebrochen."
    scan=$(ssh-keyscan -T 10 -p "$SPI_PORT" -t ed25519,ecdsa,rsa "$SPI_HOST" 2>/dev/null | grep -E "^(\[${SPI_HOST//./\\.}\]:$SPI_PORT|${SPI_HOST//./\\.}) (ssh-ed25519|ecdsa-sha2-nistp[0-9]+|ssh-rsa) [A-Za-z0-9+/=]+\$" || true)
    [ -n "$scan" ] || die "Host-Schlüssel von $SPI_HOST:$SPI_PORT nicht abrufbar (Host/Port, „Externe Erreichbarkeit“ und SSH-Unterstützung prüfen) – nichts verändert."
    printf '%s\n' "$scan" | sp_write_file "$SPI_KH" 600 || die "known_hosts ließ sich nicht schreiben."
    fp=$(ssh-keygen -lf "$SPI_KH" 2>/dev/null | awk '{print $2, $NF}' | tr '\n' ' ' || true)
    ok "Host-Schlüssel gespeichert: ${fp:-?} – bitte mit der Hetzner Console vergleichen"
    if [ "$SPI_AUTH" = schluessel ]; then
        if [ ! -s "$SPI_KEY" ]; then
            ( umask 077; ssh-keygen -q -t ed25519 -N '' -C "ghostnode-import@$(hostname -s 2>/dev/null || echo server)" -f "$SPI_KEY" </dev/null >/dev/null ) || die "SSH-Schlüssel ließ sich nicht erzeugen."
        fi
        chmod 600 "$SPI_KEY"; chmod 644 "$SPI_KEY.pub" 2>/dev/null || true
        echo "  Öffentlicher Schlüssel – in der Hetzner Console beim Sub-account $SPI_USER unter „SSH-Schlüssel“ eintragen:"
        echo "    $(cat "$SPI_KEY.pub")"
        read -r -p "  Enter, sobald der Schlüssel eingetragen ist … " r || true
    else
        IFS= read -r -s -p "  Passwort des Sub-Accounts $SPI_USER (wird nicht angezeigt): " pw || pw=; echo
        [ -n "$pw" ] || die "Kein Passwort eingegeben – nichts verändert."
        ob=$(printf '%s' "$pw" | "$SPI_BIN" obscure - 2>/dev/null) || ob=; pw=
        [[ "$ob" =~ ^[A-Za-z0-9_-]{8,}$ ]] || die "rclone obscure fehlgeschlagen – nichts verändert."
    fi
    if [ "$an" = google ] && [ -n "$SPIO_CLIENT_ID" ]; then
        [[ "$SPIO_CLIENT_ID" =~ ^[A-Za-z0-9._-]{10,200}$ ]] || die "Client-ID ungültig – nichts verändert."
        SPI_CLIENT_ID=$SPIO_CLIENT_ID
        IFS= read -r -s -p "  Client-Secret des eigenen Google-Clients (wird nicht angezeigt): " SPI_CLIENT_SECRET || SPI_CLIENT_SECRET=; echo
        [[ "$SPI_CLIENT_SECRET" =~ ^[A-Za-z0-9._~-]{8,200}$ ]] || { SPI_CLIENT_SECRET=; die "Client-Secret ungültig – nichts verändert."; }
    fi
    if [ "$an" != icloud ]; then
        echo
        echo "  Anmeldung bei $(spi_field "$an" 2) auf DEINEM PC (Browser) – in PowerShell:"
        echo "    winget install --id Rclone.Rclone --exact --version $(spi_pc_version)"
        echo "    # neues PowerShell-Fenster öffnen (damit rclone gefunden wird), dann:"
        echo "    $(spi_authorize_cmd "$an")"
        echo "  Ohne winget: https://downloads.rclone.org/v$(spi_pc_version)/rclone-v$(spi_pc_version)-windows-amd64.zip – Prüfsumme mit"
        echo "    https://downloads.rclone.org/v$(spi_pc_version)/SHA256SUMS vergleichen (PowerShell: Get-FileHash .\\rclone-v$(spi_pc_version)-windows-amd64.zip)."
        echo "  Im Browser anmelden und zustimmen. PowerShell zeigt danach eine Zeile {\"access_token\":…} zwischen"
        echo "  „Paste the following …“ und „<---End paste“. Diese EINE Zeile kopieren und hier einfügen (wird nicht angezeigt):"
        tok=$(spi_token_read "$(spi_field "$an" 6)") || tok=; echo
        [ -n "$tok" ] || die "Das ist kein gültiges Token (JSON mit access_token$([ "$(spi_field "$an" 6)" = 1 ] && echo ' und refresh_token')) – nichts verändert."
    fi
    { spi_box_text "$ob"; [ -z "$tok" ] || spi_src_text "$an" "$tok"; } | sp_write_file "$SPI_RCONF" 600 || die "rclone.conf ließ sich nicht schreiben."
    ob=; tok=; SPI_CLIENT_SECRET=
    SPI_SINCE=$(date +%s)
    spi_save || die "Einstellungen ließen sich nicht speichern ($SPI_CONF)."
    rm -f "$SPI_CHECK"; spi_job "" ""
    ok "Gespeichert: $SPI_USER@$SPI_HOST:$SPI_PORT → Ordner $SPI_ZIEL ($SPI_RCONF, nur root, nicht im täglichen Backup)"
    if [ "$an" = icloud ]; then
        echo "  iCloud Drive braucht Apple-ID, Passwort und 2FA – das geht nur in „rclone config“ (verdeckte Eingabe, nur diese Datei):"
        spi_manual_hint icloud
        read -r -p "  Jetzt „rclone config“ starten? [J/n]: " r || r=n
        case "$r" in n|N|nein) ;; *) "$SPI_BIN" --config "$SPI_RCONF" config || true; chmod 600 "$SPI_RCONF" ;; esac
        spi_src_ready || { warn "iCloud Drive ist noch nicht eingetragen (Remote „quelle“, Typ iclouddrive) – danach: ghostnode speicher import status"; spi_status_write || true; return 0; }
    elif [ "$an" = onedrive ]; then
        spi_onedrive_drive || { spi_status_write || true; return 1; }
    fi
    chmod 600 "$SPI_RCONF"
    spi_test || true
    spi_status_write || true
    echo "  Weiter: ghostnode speicher import start   (läuft im Hintergrund; Stand: ghostnode speicher import status)"
}
spi_test() {   # Quelle lesen (nur auflisten), Ziel anlegen
    local out
    if out=$(spi_rc lsf quelle: --max-depth 1 2>&1); then ok "$(spi_field "$SPI_ANBIETER" 2): lesbar ($(grep -c . <<<"$out") Einträge oben)"
    else sp_err "$(spi_field "$SPI_ANBIETER" 2) nicht lesbar: $(sp_outerr "$out")"; return 1; fi
    if out=$(spi_rc mkdir "box:$SPI_ZIEL" 2>&1); then ok "Storage Box: Ordner $SPI_ZIEL bereit"
    else sp_err "Storage Box nicht erreichbar: $(sp_outerr "$out")"; return 1; fi
}

# ---- start / Lauf im Hintergrund / prüfen / stoppen / entfernen
spi_ready() {
    spi_load
    spi_configured || { sp_err "Import ist nicht eingerichtet – zuerst: ghostnode speicher import einrichten $(spi_names | tr '\n' '|' | sed 's/|$//')"; return 1; }
    spi_known "$SPI_ANBIETER" && sp_pfad_ok "$SPI_ZIEL" && spi_bw_ok "$SPI_BWLIMIT" || { sp_err "Einstellungen in $SPI_CONF sind ungültig."; return 1; }
    spi_src_ready || { sp_err "$(spi_field "$SPI_ANBIETER" 2) ist noch nicht vollständig eingerichtet (Remote „quelle“)."; spi_manual_hint "$SPI_ANBIETER"; return 1; }
    [ -x "$SPI_BIN" ] || { sp_err "rclone fehlt ($SPI_BIN) – ghostnode update"; return 1; }
    local bh bu
    IFS='|' read -r bh bu <<<"$(spi_box_hu)"
    if [ "$(grep -c '^\[box\]$' "$SPI_RCONF")" != 1 ] || [ "${bh,,}" != "${SPI_HOST,,}" ] || [ "${bu,,}" != "${SPI_USER,,}" ]; then
        sp_err "Der Box-Zugang in $SPI_RCONF ([box]: ${bu:-?}@${bh:-?}) passt nicht zu den Einstellungen ($SPI_USER@$SPI_HOST) – bitte neu einrichten (ghostnode speicher import einrichten $SPI_ANBIETER)."; return 1
    fi
    spi_account_ok "$bh" "$bu" || { sp_err "Import gesperrt – der Box-Zugang ist nicht (mehr) getrennt."; return 1; }
    chmod 600 "$SPI_RCONF" 2>/dev/null || true   # rclone schreibt erneuerte Token zurück
    return 0
}
spi_wartung() {   # Wartung der Webseite an (Stand höchstens 30 min alt)?
    [ -r "$SPI_SAFETY" ] || return 1
    python3 -I -c 'import json, sys, time
j = json.load(open(sys.argv[1]))
sys.exit(0 if j.get("wartung") is True and time.time() - int(j.get("time", 0)) < 1800 else 1)' "$SPI_SAFETY" 2>/dev/null
}
spi_hardening() {   # → SPI_HARD: Schutz der Hintergrund-Unit – nur Netz (IPv4/IPv6) + lokale Sockets, Dateisystem nur lesbar außer den nötigen Pfaden
    local p; SPI_HARD=()
    for p in NoNewPrivileges=yes PrivateTmp=yes PrivateDevices=yes ProtectSystem=strict ProtectHome=read-only UMask=0077 ProtectKernelTunables=yes \
        ProtectControlGroups=yes "RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX" "ReadWritePaths=$SPI_DIR $(dirname "$SPI_STATUS") $SPI_LOG $SPI_LOCK"; do
        SPI_HARD+=(-p "$p")
    done
}
spi_safety_warn() {   # Not-Aus oder Wartung der Webseite an (Stand ≤ 30 min)? → Text; der Import läuft weiter (nur Hinweis, nie still angehalten)
    [ -r "$SPI_SAFETY" ] || return 0
    python3 -I -c 'import json, sys, time
j = json.load(open(sys.argv[1]))
if time.time() - int(j.get("time", 0)) >= 1800: sys.exit(0)
w = [n for n, k in (("Not-Aus", "panik"), ("Wartung", "wartung")) if j.get(k) is True]
if w: print(" und ".join(w))' "$SPI_SAFETY" 2>/dev/null || true
}
spi_bg_ok() { [ -z "${GN_SPI_BG:-}" ] && [ "$SPIO_FG" != 1 ] && command -v systemd-run >/dev/null 2>&1 && [ -d "$SPI_SD_DIR" ]; }
spi_begin() {   # spi_begin kopieren|pruefen – Prüfungen, dann im Hintergrund (systemd-run) oder hier
    spi_ready || return 1
    spi_running && { sp_err "Es läuft schon ein Import oder eine Prüfung – Stand: ghostnode speicher import status"; return 1; }
    if sp_move_running || sp_systemctl is-active --quiet "${SP_JOB_UNIT:-ghostnode-speicher-auftrag}" 2>/dev/null; then
        sp_err "Es läuft gerade ein Zusatzspeicher-Umzug (ghostnode speicher status) – bitte danach starten."; return 1
    fi
    if [ "$1" = kopieren ] && spi_wartung; then sp_err "Die Webseite ist im Wartungsmodus – Import erst danach starten."; return 1; fi
    if spi_bg_ok; then
        spi_logfile || return 1
        ( umask 077; mkdir -p "$(dirname "$SPI_LOCK")"; : >> "$SPI_LOCK" ) 2>/dev/null || true
        spi_job läuft "gestartet: $1" "$1"; spi_hardening
        systemd-run --unit="$SPI_UNIT" --collect --quiet -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7 -p TimeoutStopSec=60 \
            "${SPI_HARD[@]}" --setenv=GN_SPI_BG=1 --setenv=RCLONE_CACHE_DIR=/tmp/rclone-cache --setenv=TMPDIR=/tmp \
            -- bash "$(readlink -f "$0")" speicher import lauf "$1" >/dev/null || { spi_job Fehler "Hintergrund-Auftrag ließ sich nicht starten"; sp_err "Hintergrund-Auftrag ließ sich nicht starten."; return 1; }
        ok "Läuft im Hintergrund ($SPI_UNIT, übersteht SSH-Abbrüche) – Stand: ghostnode speicher import status · Zentrale → 💾 Backup & Speicher · anhalten: ghostnode speicher import stoppen"
        spi_status_write || true; return 0
    fi
    { exec 200>&-; } 2>/dev/null || true   # lange Läufe im Vordergrund geben die globale Sperre ab (SPI_LOCK schützt den Import selbst)
    spi_run "$1"
}
spi_term() { spi_job gestoppt "angehalten – erneut „ghostnode speicher import start“ setzt fort (kopiert nur Fehlendes)"; ( spi_status_write ) >/dev/null 2>&1 || true; exit 143; }
spi_logfile() {   # Protokoll nur für root (0600), nie über einen Link
    [ -L "$SPI_LOG" ] && { sp_err "$SPI_LOG ist ein Link – abgebrochen."; return 1; }
    ( umask 077; : >> "$SPI_LOG" ) && chmod 600 "$SPI_LOG"
}
spi_progress_read() {   # Ausgabe von rclone → Auftrags-Stand (Fortschritt, Fehlerzahl) + Protokoll (maskiert)
    local line last=-1000 pct err=0 msg=$1
    while IFS= read -r line; do
        printf '%s\n' "$line" | spi_clean | sp_mask >> "$SPI_LOG"
        line=${line##*$'\r'}   # bei \r-Fortschritt zählt der letzte Stand
        if [[ "$line" =~ $SP_RE_STATS ]]; then
            pct=${BASH_REMATCH[3]%\%}; [ "$pct" = - ] && pct=
            spi_job läuft "$msg" kopieren "$pct" "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}" "${BASH_REMATCH[4]}" "${BASH_REMATCH[5]}" "$err"
            if [ $(( SECONDS - last )) -ge 60 ]; then ( spi_status_write ) >/dev/null 2>&1 || true; last=$SECONDS; fi
        elif [[ "$line" == *ERROR* ]]; then err=$((err + 1)); spi_job läuft "$msg" kopieren "$(spi_kv "$SPI_JOB" pct)" "$(spi_kv "$SPI_JOB" "done")" "$(spi_kv "$SPI_JOB" total)" "$(spi_kv "$SPI_JOB" speed)" "$(spi_kv "$SPI_JOB" eta)" "$err"
        fi
    done
    return 0
}
spi_run() {   # spi_run kopieren|pruefen – eigentlicher Lauf (Hintergrund-Dienst oder hier)
    spi_ready || return 1
    spi_lock || return 1
    spi_logfile || return 1
    trap spi_term TERM INT HUP
    local rc=0 bw=() err fl=()
    mapfile -t fl < <(spi_filter_args)
    [ -n "$SPI_BWLIMIT" ] && bw=(--bwlimit "$SPI_BWLIMIT")
    if [ "$1" = pruefen ]; then spi_check_run; rc=$?; trap - TERM INT HUP; return $rc; fi
    echo "── $(date '+%F %T') Import $(spi_field "$SPI_ANBIETER" 2) → $SPI_USER:$SPI_ZIEL (rclone copy, nie löschen)" >> "$SPI_LOG"
    spi_job läuft "kopiere $(spi_field "$SPI_ANBIETER" 2) → $SPI_ZIEL" kopieren "" "" "" "" "" 0
    ( spi_status_write ) >/dev/null 2>&1 || true
    spi_rc copy quelle: "box:$SPI_ZIEL" --fast-list --create-empty-src-dirs $SPI_RC_PAR --retries 5 --low-level-retries 20 --retries-sleep 30s \
        ${bw[@]+"${bw[@]}"} ${fl[@]+"${fl[@]}"} --stats "$SPI_STATS" --stats-one-line --stats-log-level NOTICE --log-level NOTICE 2>&1 | spi_progress_read "kopiere $(spi_field "$SPI_ANBIETER" 2) → $SPI_ZIEL"
    rc=${PIPESTATUS[0]}
    trap - TERM INT HUP
    err=$(spi_kv "$SPI_JOB" errors); err=${err:-0}
    rm -f "$SPI_CHECK"   # neue Kopie → alte Prüfung gilt nicht mehr
    if [ "$rc" = 0 ]; then spi_job ok "Kopie fertig – jetzt prüfen: ghostnode speicher import pruefen" "" 100 "" "" "" "" "$err"; ok "Kopie fertig – jetzt: ghostnode speicher import pruefen"
    else spi_job Fehler "rclone endete mit Code $rc ($err Fehler, Protokoll $SPI_LOG) – erneut starten kopiert nur Fehlendes" "" "" "" "" "" "" "$err"; sp_err "Import mit Fehlern (Code $rc) – Protokoll: $SPI_LOG; erneut „ghostnode speicher import start“ setzt fort."; fi
    echo "── $(date '+%F %T') Ende (Code $rc)" >> "$SPI_LOG"
    spi_status_write || true
    return "$rc"
}
spi_size_of() {   # spi_size_of REMOTE → „ANZAHL BYTES“
    local j c
    j=$(spi_rc size --json --fast-list "$1" 2>/dev/null | tr -d ' \n') || return 1
    [[ "$j" =~ \"count\":([0-9]+) ]] || return 1; c=${BASH_REMATCH[1]}
    [[ "$j" =~ \"bytes\":(-?[0-9]+) ]] || return 1
    echo "$c ${BASH_REMATCH[1]#-}"
}
spi_check_run() {   # rclone check --one-way (Quelle → Box) + Anzahl/Größe beider Seiten; „vollständig“ nur bei 0 Unterschieden
    local comb rc=0 miss diff errs a b tmp fl=()
    mapfile -t fl < <(spi_filter_args)
    spi_job läuft "prüfe $(spi_field "$SPI_ANBIETER" 2) gegen die Box" pruefen
    ( spi_status_write ) >/dev/null 2>&1 || true
    comb=$(mktemp "${TMPDIR:-/tmp}/gn-import-check.XXXXXX") || return 1; chmod 600 "$comb"
    echo "── $(date '+%F %T') Prüfung (rclone check --one-way)" >> "$SPI_LOG"
    spi_rc check quelle: "box:$SPI_ZIEL" --one-way --fast-list --checkers $SPI_RC_CHECKERS ${fl[@]+"${fl[@]}"} --combined "$comb" 2>&1 | spi_clean | sp_mask >> "$SPI_LOG"
    rc=${PIPESTATUS[0]}
    miss=$(grep -c '^- ' "$comb" || true); diff=$(grep -c '^\* ' "$comb" || true); errs=$(grep -c '^! ' "$comb" || true)
    { echo "fehlt auf der Box (höchstens 50):"; grep '^- ' "$comb" | head -n 50; echo "abweichend (höchstens 50):"; grep '^\* ' "$comb" | head -n 50; } | spi_clean >> "$SPI_LOG"
    rm -f "$comb"
    a=$(spi_size_of quelle: || true); b=$(spi_size_of "box:$SPI_ZIEL" || true)
    tmp=$(mktemp "$(dirname "$SPI_CHECK")/.speicher-import.check.XXXXXX") || return 1
    printf 'time=%s\nrc=%s\nok=%s\nmissing=%s\ndiffer=%s\nerrors=%s\nsrc_count=%s\nsrc_bytes=%s\ndst_count=%s\ndst_bytes=%s\n' "$(date +%s)" "$rc" \
        "$([ "$rc" = 0 ] && [ "$miss" = 0 ] && [ "$diff" = 0 ] && [ "$errs" = 0 ] && echo 1 || echo 0)" "$miss" "$diff" "$errs" "${a% *}" "${a#* }" "${b% *}" "${b#* }" > "$tmp" \
        && chmod 600 "$tmp" && mv -f "$tmp" "$SPI_CHECK" || rm -f "$tmp"
    if spi_complete; then
        spi_job ok "Prüfung: vollständig – 0 Unterschiede" pruefen
        ok "Vollständig: 0 Unterschiede (Quelle ${a% *} Dateien / $(sp_size "${a#* }"), Box ${b% *} Dateien / $(sp_size "${b#* }"))"
        echo "  Jetzt den Zugang (Token) löschen: ghostnode speicher import entfernen – und die App-Freigabe beim Anbieter widerrufen."
    else
        spi_job Fehler "Prüfung: $miss fehlen, $diff abweichend, $errs Fehler – erneut „start“ kopiert Fehlendes" pruefen
        sp_err "Noch nicht vollständig: $miss fehlen auf der Box, $diff abweichend, $errs Fehler (Liste: $SPI_LOG). Erneut: ghostnode speicher import start, dann pruefen."
    fi
    spi_status_write || true
    spi_complete
}
spi_stop() {
    spi_load
    if sp_systemctl is-active --quiet "$SPI_UNIT" 2>/dev/null; then
        sp_systemctl stop "$SPI_UNIT" || { sp_err "Anhalten fehlgeschlagen – systemctl status $SPI_UNIT"; return 1; }
        spi_job gestoppt "angehalten – erneut „ghostnode speicher import start“ setzt fort (kopiert nur Fehlendes)"
        ok "Import angehalten. Fortsetzen: ghostnode speicher import start"
    else echo "  Es läuft kein Import."; fi
    spi_status_write || true
}
spi_remove() {
    spi_load
    [ -f "$SPI_CONF" ] || [ -e "$SPI_RCONF" ] || { echo "  Kein Import eingerichtet."; spi_status_write || true; return 0; }
    spi_running && die "Es läuft gerade ein Import – zuerst: ghostnode speicher import stoppen"
    spi_complete || echo "  ⚠ Die letzte Prüfung war NICHT vollständig (oder fehlt) – empfohlen: erst ghostnode speicher import pruefen."
    if [ "$SPIO_JA" != 1 ]; then
        spi_tty || die "„ghostnode speicher import entfernen“ nur im Terminal (Bestätigung) oder mit --ja."
        local a; read -r -p "  Import-Zugang löschen (Token von $(spi_field "$SPI_ANBIETER" 2), Passwort/Schlüssel der Box)? Dateien auf der Box bleiben. Zum Bestätigen ENTFERNEN eingeben: " a || a=
        [ "$a" = ENTFERNEN ] || { echo "  Abgebrochen – nichts verändert."; return 0; }
    fi
    local f st; st=$(date +%Y%m%d-%H%M%S)
    # auch Reste wie rclone.conf.XXXX (temporäre Dateien, Sicherungen von „rclone config“); shred hilft auf Journaling-/COW-Dateisystemen
    # und SSDs nur begrenzt – darum zusätzlich: App-Freigabe beim Anbieter widerrufen (unten)
    for f in "$SPI_RCONF" "$SPI_RCONF".* "$SPI_DIR"/.rclone.conf* "$SPI_KEY" "$SPI_KH"; do [ -f "$f" ] && [ ! -L "$f" ] && { shred -u "$f" 2>/dev/null || rm -f "$f"; }; done
    rm -f "$SPI_KEY.pub" 2>/dev/null
    [ -f "$SPI_CONF" ] && mv -f "$SPI_CONF" "$SPI_CONF.entfernt-$st"
    if [ -f "$SPI_LOG" ]; then
        local lg=n
        if [ "$SPIO_LOG_DEL" = 1 ]; then lg=j
        elif [ "$SPIO_JA" != 1 ] && spi_tty; then read -r -p "  Auch das Protokoll $SPI_LOG löschen (enthält Datei- und Ordnernamen)? [j/N]: " lg || lg=n; fi
        case "$lg" in j|J|ja) { shred -u "$SPI_LOG" 2>/dev/null || rm -f "$SPI_LOG"; } && ok "Protokoll gelöscht" ;; *) echo "  Protokoll bleibt: $SPI_LOG (löschen: --protokoll-loeschen)" ;; esac
    fi
    ok "Import-Zugang gelöscht (Einstellungen ohne Geheimnisse bleiben als ${SPI_CONF##*/}.entfernt-$st). Dateien auf der Box bleiben in $SPI_ZIEL."
    case "$SPI_ANBIETER" in
        onedrive) echo "  Auch beim Anbieter widerrufen: account.microsoft.com → Datenschutz → „Apps und Dienste“ → rclone entfernen." ;;
        google) echo "  Auch beim Anbieter widerrufen: myaccount.google.com → Sicherheit → Drittanbieter-Apps → rclone entfernen." ;;
        dropbox) echo "  Auch beim Anbieter widerrufen: dropbox.com → Einstellungen → Verbundene Apps → rclone entfernen." ;;
        pcloud) echo "  Auch beim Anbieter widerrufen: pCloud → Einstellungen → Apps → rclone entfernen." ;;
        box) echo "  Auch beim Anbieter widerrufen: Box → Kontoeinstellungen → Sicherheit/Apps → rclone entfernen." ;;
        icloud) echo "  Auch bei Apple: appleid.apple.com → Geräte/Anmeldungen prüfen." ;;
    esac
    echo "  Den Sub-Account $SPI_USER kannst du behalten (Zugriff auf die importierten Dateien) oder in der Hetzner Console sperren."
    spi_status_write || true
}
spi_status() {
    spi_load
    echo "Umzug aus einer Cloud (ghostnode speicher import)"
    if [ ! -f "$SPI_CONF" ]; then
        echo "  nicht eingerichtet – ghostnode speicher import einrichten $(spi_names | tr '\n' '|' | sed 's/|$//') (server/ROOTSERVER.md → Umzug aus OneDrive)"
        spi_status_write || true; return 0
    fi
    local js jm jp jc jd jg jv je jr
    echo "  Quelle:   $(spi_field "$SPI_ANBIETER" 2)$([ "$(spi_field "$SPI_ANBIETER" 4)" = us ] && echo ' (US-Anbieter, CLOUD Act)')$(spi_src_ready || echo ' – noch nicht vollständig eingerichtet')"
    echo "  Ziel:     $SPI_USER@$SPI_HOST:$SPI_PORT → Ordner $SPI_ZIEL ($([ "$SPI_AUTH" = schluessel ] && echo SSH-Schlüssel || echo Passwort))${SPI_BWLIMIT:+ · höchstens $SPI_BWLIMIT/s}"
    js=$(spi_kv "$SPI_JOB" state); jm=$(spi_kv "$SPI_JOB" msg); jp=$(spi_kv "$SPI_JOB" phase); jc=$(spi_kv "$SPI_JOB" pct); jd=$(spi_kv "$SPI_JOB" "done")
    jg=$(spi_kv "$SPI_JOB" total); jv=$(spi_kv "$SPI_JOB" speed); je=$(spi_kv "$SPI_JOB" eta); jr=$(spi_kv "$SPI_JOB" errors)
    if [ -n "$js" ]; then
        echo "  Auftrag:  $js – $jm"
        [ "$js" = läuft ] && [ "$jp" = kopieren ] && echo "  Fortschritt: ${jc:+$jc % · }${jd:+$jd${jg:+ von $jg} · }${jv:+$jv · }${je:+noch $je · }${jr:-0} Fehler"
        [ "$js" = läuft ] && [ -n "$(spi_safety_warn)" ] && echo "  ⚠ $(spi_safety_warn) der Webseite ist an – der Import läuft weiter. Anhalten: ghostnode speicher import stoppen"
        [ "$js" = läuft ] && ! spi_running && echo "  ⚠ Kein Lauf aktiv – abgebrochen? journalctl -u $SPI_UNIT · erneut: ghostnode speicher import start"
    fi
    if [ -r "$SPI_CHECK" ]; then
        echo "  Prüfung:  $(spi_complete && echo '✔ vollständig (0 Unterschiede)' || echo "✖ nicht vollständig: $(spi_kv "$SPI_CHECK" missing) fehlen, $(spi_kv "$SPI_CHECK" differ) abweichend, $(spi_kv "$SPI_CHECK" errors) Fehler") ($(date -d "@$(spi_kv "$SPI_CHECK" time)" '+%d.%m. %H:%M' 2>/dev/null || echo ?))"
        echo "            Quelle $(spi_kv "$SPI_CHECK" src_count) Dateien / $(sp_size "$(spi_kv "$SPI_CHECK" src_bytes)") · Box $(spi_kv "$SPI_CHECK" dst_count) Dateien / $(sp_size "$(spi_kv "$SPI_CHECK" dst_bytes)")"
    else echo "  Prüfung:  noch keine – nach der Kopie: ghostnode speicher import pruefen"; fi
    echo "  Kommt NICHT mit: $(spi_missing "$SPI_ANBIETER")."
    echo "  Backup:   der Import-Zugang ($SPI_DIR) ist NICHT im täglichen Backup; importierte Dateien liegen nur auf der Storage Box."
    echo "  Protokoll: $SPI_LOG (nur root)"
    spi_status_write || true
}
spi_help() {
    cat <<EOF
ghostnode speicher import – einmaliger Umzug aus einer Cloud auf die Storage Box (eigener Sub-Account, rclone copy, nie löschen)
  status                         Stand, Fortschritt, letzte Prüfung, was nicht mitkommt
  einrichten $(spi_names | tr '\n' '|' | sed 's/|$//') [--host=H --user=U] [--port=23] [--ziel=ORDNER] [--bwlimit=20M] [--region=eu|us] [--client-id=ID (nur google)] [--passwort|--schluessel]
                                 nur im Terminal: Box-Zugang (NIE Backup-, Zusatzspeicher- oder Hauptkonto), Token aus „rclone authorize“
  start [--vordergrund]          kopieren im Hintergrund ($SPI_UNIT); erneut starten setzt fort (nur Fehlendes)
  pruefen [--vordergrund]        rclone check --one-way + Anzahl/Größe – „vollständig“ nur bei 0 Unterschieden
  stoppen                        anhalten
  entfernen [--ja] [--protokoll-loeschen]   Token und Box-Zugang löschen (Dateien auf der Box bleiben) – nach erfolgreicher Prüfung
Nicht im täglichen Backup: weder der Zugang ($SPI_DIR) noch die importierten Dateien (liegen nur auf der Box).
EOF
}
spi_cmd() {   # ghostnode speicher import [status|einrichten ANBIETER|start|pruefen|stoppen|entfernen]
    local pos=() a
    for a in "$@"; do
        case "$a" in
            --host=*) SPIO_HOST=${a#*=} ;; --user=*|--benutzer=*) SPIO_USER=${a#*=} ;; --port=*) SPIO_PORT=${a#*=} ;; --ziel=*|--ordner=*) SPIO_ZIEL=${a#*=} ;;
            --bwlimit=*) SPIO_BW=${a#*=} ;; --region=*) SPIO_REGION=${a#*=} ;; --client-id=*) SPIO_CLIENT_ID=${a#*=} ;; --passwort) SPIO_AUTH=passwort ;; --schluessel|--key) SPIO_AUTH=schluessel ;;
            --ja|--yes|-y) SPIO_JA=1 ;; --vordergrund) SPIO_FG=1 ;; --protokoll-loeschen) SPIO_LOG_DEL=1 ;;
            -*) die "Unbekannte Option: $a (ghostnode speicher import hilfe)" ;; *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) spi_status ;;
        einrichten|setup) spi_setup "${pos[1]:-}" || exit 1 ;;
        start) spi_begin kopieren || exit 1 ;;
        pruefen|prüfen|check) spi_begin pruefen || exit 1 ;;
        lauf) case "${pos[1]:-}" in kopieren|pruefen) spi_run "${pos[1]}" || exit 1 ;; *) die "Aufruf: intern" ;; esac ;;
        stoppen|stop) spi_stop || exit 1 ;;
        entfernen|remove) spi_remove ;;
        json) spi_status_write ;;
        hilfe|help) spi_help ;;
        *) spi_help; exit 1 ;;
    esac
}
# <<< gn-speicherimport
