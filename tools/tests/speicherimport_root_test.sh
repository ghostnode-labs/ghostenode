#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Umzug aus einer Cloud (Block „gn-speicherimport“, Befehl „ghostnode speicher import“) – nur mit Mocks:
# rclone, systemctl, systemd-run, ssh-keyscan, ssh-keygen sind Platzhalter; „Cloud“ und „Storage Box“ sind Wegwerf-Ordner.
# Kein Netz, keine echten Konten. Aufruf: bash tools/tests/speicherimport_root_test.sh < /dev/null
#   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qF -- "$2" "$1" && t 1 "$3" || t 0 "$3 (fehlt: „$2“)"; }

bash -n "$HERE/../../server/module/62-speicherimport.sh"; t $(( $? == 0 )) "bash -n 62-speicherimport.sh"

# ---- Mocks
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/bin" "$T/box" "$T/src" "$T/var" "$T/run"
export MOCK_LOG=$T/mock.log MOCK_T=$T MOCK_ACTIVE=$T/active; : > "$MOCK_LOG"; : > "$MOCK_ACTIVE"
cat > "$T/bin/rclone" <<'MOCK'
#!/bin/bash
conf=; args=(); while [ $# -gt 0 ]; do case "$1" in --config) conf=$2; shift 2 ;; *) args+=("$1"); shift ;; esac; done
echo "rclone ${args[*]}" >> "$MOCK_LOG"
p() { case "$1" in quelle:*) echo "$MOCK_T/src/${1#quelle:}" ;; box:*) echo "$MOCK_T/box/${1#box:}" ;; *) echo "$1" ;; esac; }
case "${args[0]}" in
  obscure) [ "${args[1]}" = - ] || exit 2; IFS= read -r pw; printf 'OBSCURED%s\n' "$(printf '%s' "$pw" | md5sum | cut -c1-16)" ;;
  config)
    if [ "${args[1]:-}" = update ]; then
      if [[ " ${args[*]} " == *" config_driveid="* ]]; then
        id=$(printf '%s\n' "${args[@]}" | sed -n 's/^config_driveid=//p'); printf 'drive_id = %s\ndrive_type = personal\n\n' "$id" >> "$conf"
        echo '{"State":"","Option":null,"Error":"","Result":""}'
      elif [ "${MOCK_NODRIVES:-}" = 1 ]; then echo "ERROR : failed to query available drives: 401 token=GEHEIMTOKEN9999" >&2; exit 1
      else echo '2026/12/09 NOTICE: something'; echo '{"State":"driveid_final","Option":{"Name":"config_driveid","Help":"Select drive","Examples":[{"Value":"b!AAA111","Help":"OneDrive (business)"},{"Value":"abc123def","Help":"OneDrive (personal)"}]},"Error":"","Result":""}'; fi
    else   # interaktiv („rclone config“): iCloud-Remote anlegen
      printf '[quelle]\ntype = iclouddrive\napple_id = test@example.org\npassword = OBSCUREDAPPLE\ntrust_token = xyz\n\n' >> "$conf"
    fi ;;
  lsf) ls -A "$(p "${args[1]}")" ;;
  mkdir) mkdir -p "$(p "${args[1]}")" ;;
  copy) s=$(p "${args[1]}"); d=$(p "${args[2]}"); mkdir -p "$d"
        [ -e "/proc/$$/fd/200" ] && echo "FD200-OFFEN" >> "$MOCK_LOG"   # globale Sperre (fd 200) darf ein langer Lauf nie halten
        printf '2026/12/09 09:59:50 NOTICE:    0 B / 3.000 GiB, 0%%, 0 B/s, ETA -\r\033[2K2026/12/09 10:00:00 NOTICE:    1.500 GiB / 3.000 GiB, 50%%, 20.000 MiB/s, ETA 1m2s\001\n' >&2   # wie rclone im Terminal: \r, ESC, Steuerzeichen
        if [ "${MOCK_COPY_ERR:-}" = 1 ]; then f=$(find "$s" -type f | head -n 1); cp "$f" "$d/"; echo "2026/12/09 ERROR : x.docx: Failed to copy: unauthorized refresh_token=GEHEIMTOKEN9999" >&2; exit 1; fi
        cp -a "$s/." "$d/"; echo "2026/12/09 10:00:10 NOTICE:    3.000 GiB / 3.000 GiB, 100%, 20.000 MiB/s, ETA 0s" >&2 ;;
  check) s=$(p "${args[1]}"); d=$(p "${args[2]}"); comb=; for i in "${!args[@]}"; do [ "${args[$i]}" = --combined ] && comb=${args[$((i + 1))]}; done
        rc=0; : > "$comb"
        while read -r f; do if [ -f "$d/$f" ] && cmp -s "$s/$f" "$d/$f"; then echo "= $f" >> "$comb"; elif [ -f "$d/$f" ]; then echo "* $f" >> "$comb"; rc=1; else echo "- $f" >> "$comb"; rc=1; fi; done < <(cd "$s" && find . -type f -printf '%P\n')
        [ "$rc" = 0 ] || echo "ERROR : differences found" >&2; exit $rc ;;
  size) d=$(p "${args[-1]}"); c=$(find "$d" -type f | wc -l); b=$(find "$d" -type f -printf '%s\n' | awk '{s+=$1} END{print s+0}'); echo "{\"count\":$c,\"bytes\":$b}" ;;
  version) echo "rclone v1.76.0" ;;
  *) echo "unbekannt ${args[0]}" >&2; exit 2 ;;
esac
MOCK
cat > "$T/bin/systemctl" <<'MOCK'
#!/bin/bash
echo "systemctl $*" >> "$MOCK_LOG"
case "$1" in
  is-active) n=${*: -1}; grep -qxF "$n" "$MOCK_ACTIVE" ;;
  stop) grep -vxF "$2" "$MOCK_ACTIVE" > "$MOCK_ACTIVE.n"; mv "$MOCK_ACTIVE.n" "$MOCK_ACTIVE" ;;
esac
MOCK
printf '#!/bin/bash\necho "systemd-run $*" >> "$MOCK_LOG"\n' > "$T/bin/systemd-run"
printf '#!/bin/bash\necho "ssh-keyscan $*" >> "$MOCK_LOG"; h=${@: -1}; echo "[$h]:23 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHOSTKEYHOSTKEYHOSTKEYHOSTKEYHOSTKEYHOSTKEY0"\n' > "$T/bin/ssh-keyscan"
cat > "$T/bin/ssh-keygen" <<'MOCK'
#!/bin/bash
echo "ssh-keygen $*" >> "$MOCK_LOG"
f=; while [ $# -gt 0 ]; do case "$1" in -f) f=$2; shift 2 ;; *) shift ;; esac; done
if [ -n "$f" ] && [ ! -e "$f" ]; then printf 'PRIVATSCHLUESSEL-GEHEIM\n' > "$f"; echo "ssh-ed25519 AAAAPUBIMPORT ghostnode-import@test" > "$f.pub"; else echo "256 SHA256:abcFINGER [host]:23 (ED25519)"; fi
MOCK
chmod +x "$T/bin"/*
PATH="$T/bin:$PATH"; hash -r

eval "$(root_func save_kv)"
eval "$(root_block speicher)"
eval "$(root_block speicherimport)"
declare -F spi_cmd spi_setup spi_run spi_check_run spi_account_ok spi_status_write >/dev/null; t $(( $? == 0 )) "gn-speicherimport-Block gefunden"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
SP_DIR=$CONF_DIR/speicher; SP_CONF=$SP_DIR/speicher.conf; SP_RCONF=$SP_DIR/rclone.conf; SP_LOCK=$T/run/speicher.lock; SP_BIN=$T/bin/rclone
SP_CLOUD_D=$CONF_DIR/cloud.d; SP_CLOUD_RCONF=$CONF_DIR/rclone.conf; SP_JOB=$T/var/speicher.job; SP_STATUS=$T/var/speicher.json
SPI_BIN=$T/bin/rclone; SPI_STATUS=$T/var/import.json; SPI_JOB=$T/var/import.job; SPI_CHECK=$T/var/import.check; SPI_LOG=$T/var/import.log
SPI_LOCK=$T/run/import.lock; SPI_SAFETY=$T/var/safety.json; SPI_SD_DIR=$T/kein-systemd; SPI_STATS=1s
env_for() {   # eigener Konfigurationsordner je Anbieter
    SPI_DIR=$CONF_DIR/import-$1; SPI_CONF=$SPI_DIR/import.conf; SPI_RCONF=$SPI_DIR/rclone.conf; SPI_KEY=$SPI_DIR/id_ed25519; SPI_KH=$SPI_DIR/known_hosts
}
run() { ARGS=(import "$@"); ( SPIO_CLIENT_ID=; SPIO_HOST=; SPIO_USER=; SPIO_PORT=; SPIO_ZIEL=; SPIO_BW=; SPIO_REGION=; SPIO_AUTH=; SPIO_JA=0; SPIO_FG=0; cmd_speicher ) >> "$OUT" 2>&1; }
TOK='{"access_token":"EwBAccessTokenGEHEIM123456","token_type":"Bearer","refresh_token":"M.R3_RefreshGEHEIM654321","expiry":"2026-12-09T12:00:00Z"}'
TOK_NOREF='{"access_token":"pcloudAccessGEHEIM123456","token_type":"bearer","expiry":"0001-01-01T00:00:00Z"}'
BOXPW='BoxPasswortGEHEIM!42'

# ---- Hilfe, Vervollständigung, Einbindung
grep -q '^gn_modul_ok 62-speicherimport.sh && \. "\$GN_MOD_DIR/62-speicherimport.sh"   # gn-speicherimport$' "$HERE/../../server/ghostnode-root.sh"; t $(( $? == 0 )) "Modul geladen"
grep -q '  speicher import \[status|einrichten onedrive|google|dropbox|pcloud|box|icloud' "$RSRC"; t $(( $? == 0 )) "Hilfe: speicher import"
root_grep -q 'compgen -W "onedrive google dropbox pcloud box icloud"'; t $(( $? == 0 )) "Vervollständigung: Anbieter"
root_grep -q 'compgen -W "status einrichten test an aus bereich import wiederherstellen entfernen hilfe"'; t $(( $? == 0 )) "Vervollständigung: import"
root_grep -q 'import:status|import:hilfe|import:help|import:lauf) return 0'; t $(( $? == 0 )) "globale Sperre: Status und Hintergrund-Lauf halten sie nie (eigene Sperre)"
grep -q -- '--exclude=etc/ghostnode/import -C / etc/ghostnode' "$HERE/../../server/libexec/ghostnode-backup.sh"; t $(( $? == 0 )) "tägliches Backup: Import-Zugang ausgeschlossen"
mkdir -p "$T/tarsrc/etc/ghostnode/import" "$T/tarsrc/etc/ghostnode/x"; echo TOKEN > "$T/tarsrc/etc/ghostnode/import/rclone.conf"; echo a > "$T/tarsrc/etc/ghostnode/x/a"
tar -czf "$T/e.tgz" --exclude=etc/ghostnode/import -C "$T/tarsrc" etc/ghostnode; ! grep -q import <<<"$(tar -tzf "$T/e.tgz")" && grep -q 'x/a' <<<"$(tar -tzf "$T/e.tgz")"; t $(( $? == 0 )) "… tar-Ausschluss wirkt (Rest bleibt)"
grep -q 'spi_running && die "Es läuft gerade ein Import' "$HERE/../../server/module/40-speicher.sh"; t $(( $? == 0 )) "Zusatzspeicher-Umzug wartet, solange ein Import läuft"
grep -q 'Umzug aus OneDrive' "$HERE/../../server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md: Abschnitt Umzug aus OneDrive"
grep -q 'pruefen' <<<"$(spi_help)"; t $(( $? == 0 )) "import hilfe"
ARGS=(import hilfe); grep -q 'einmaliger Umzug' <<<"$( cmd_speicher )"; t $(( $? == 0 )) "speicher import hilfe über cmd_speicher"

# ---- rclone authorize: nur-Lese-Zugriff wo möglich
c=$(spi_authorize_cmd onedrive); b=${c##* \"}; b=${b%\"}
is "$(printf '%s==' "$b" | base64 -d 2>/dev/null)" '{"access_scopes":"Files.Read Files.Read.All Sites.Read.All offline_access"}' "OneDrive: authorize mit nur-Lese-Scopes"
is "$(spi_authorize_cmd google)" 'rclone authorize "drive" "eyJzY29wZSI6ImRyaXZlLnJlYWRvbmx5In0"' "Google: authorize mit drive.readonly (Blob wie rclone ihn ausgibt)"
is "$(spi_authorize_cmd dropbox)/$(spi_authorize_cmd pcloud)/$(spi_authorize_cmd box)" 'rclone authorize "dropbox"/rclone authorize "pcloud"/rclone authorize "box"' "Dropbox/pCloud/Box: authorize"
grep -q 'US CLOUD Act' <<<"$(spi_notice onedrive)"; t $(( $? == 0 )) "Hinweis OneDrive: US CLOUD Act"
grep -q 'Schweizer' <<<"$(spi_notice pcloud)" && ! grep -q 'US-Anbieter' <<<"$(spi_notice pcloud)"; t $(( $? == 0 )) "Hinweis pCloud: Schweiz, nicht US"
for a in onedrive google dropbox box icloud; do grep -q 'US-Anbieter' <<<"$(spi_notice "$a")" || break; done; t $(( $? == 0 )) "US-Hinweis für alle US-Anbieter"
m=$(spi_missing onedrive); grep -q 'Persönlicher Tresor' <<<"$m" && grep -q 'Für mich freigegeben' <<<"$m" && grep -q 'OneNote' <<<"$m"; t $(( $? == 0 )) "OneDrive: was nicht mitkommt"

# ---- Trennung: eigener Sub-Account
mkdir -p "$SP_CLOUD_D" "$SP_DIR"
printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='gn-box'\nCLOUD_TYPE='sftp'\nCLOUD_DIR='gn'\nCLOUD_HOST='u735194.your-storagebox.de'\nCLOUD_USER='u735194-sub1'\nCLOUD_PORT='23'\n" > "$SP_CLOUD_D/box.conf"
printf "SP_ON='1'\nSP_HOST='u735194-sub2.your-storagebox.de'\nSP_USER='u735194-sub2'\nSP_PORT='23'\nSP_PFAD='ghostnode-speicher'\n" > "$SP_CONF"
( spi_account_ok u735194.your-storagebox.de u735194 ) 2>"$T/e1"; t $(( $? != 0 )) "abgelehnt: Hauptkonto"; grep -q 'Hauptkonto' "$T/e1"; t $(( $? == 0 )) "… mit Grund"
( spi_account_ok u735194-sub1.your-storagebox.de u735194-sub1 ) 2>"$T/e2"; t $(( $? != 0 )) "abgelehnt: Backup-Zugang"; grep -q 'Backup-Ziel' "$T/e2"; t $(( $? == 0 )) "… mit Grund"
( spi_account_ok u735194-sub2.your-storagebox.de U735194-SUB2 ) 2>"$T/e3"; t $(( $? != 0 )) "abgelehnt: Zusatzspeicher-Zugang (auch Großschreibung)"; grep -q 'Zusatzspeicher' "$T/e3"; t $(( $? == 0 )) "… mit Grund"
( spi_account_ok u735194.your-storagebox.de import ) 2>/dev/null; t $(( $? != 0 )) "abgelehnt: kein Sub-Account auf einer Hetzner-Box"
( spi_account_ok u735194-sub3.your-storagebox.de u735194-sub3 ) 2>/dev/null; t $(( $? == 0 )) "erlaubt: eigener Sub-Account sub3"

# ---- einrichten: nur im Terminal
env_for onedrive
run einrichten onedrive --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < /dev/null; t $(( $? != 0 )) "einrichten ohne Terminal: abgelehnt"
[ ! -e "$SPI_DIR" ]; t $(( $? == 0 )) "… nichts angelegt"
spi_tty() { return 0; }
run einrichten onedrive --host=u735194-sub1.your-storagebox.de --user=u735194-sub1 --passwort <<<"$BOXPW"; t $(( $? != 0 )) "einrichten mit dem Backup-Zugang: abgebrochen"
[ ! -e "$SPI_RCONF" ]; t $(( $? == 0 )) "… nichts angelegt"
run einrichten onedrive --host=u735194.your-storagebox.de --user=u735194 --passwort <<<"$BOXPW"; t $(( $? != 0 )) "einrichten mit dem Hauptkonto: abgebrochen"
run einrichten onedrive --host=u123456-sub3.your-storagebox.de --user=u123456-sub3 --passwort <<<"$BOXPW"; t $(( $? != 0 )) "einrichten mit dem Beispielwert u123456: abgebrochen"
grep -q "nur das Beispiel" "$OUT"; t $(( $? == 0 )) "… Hinweis auf die echte Nummer"
[ ! -e "$SPI_RCONF" ]; t $(( $? == 0 )) "… nichts angelegt"
run einrichten onedrive --host=u735194-sub2.your-storagebox.de --user=u735194-sub2 --passwort <<<"$BOXPW"; t $(( $? != 0 )) "einrichten mit dem Zusatzspeicher-Zugang: abgebrochen"
run einrichten onedrive --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < <(printf '%s\n%s\n' "$BOXPW" '{"token_type":"Bearer"}'); t $(( $? != 0 )) "ungültiges Token: abgebrochen"
[ ! -e "$SPI_RCONF" ] && [ ! -e "$SPI_CONF" ]; t $(( $? == 0 )) "… keine Zugangsdatei geschrieben"
run einrichten onedrive --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort --bwlimit=20M < <(printf '%s\n%s\n%s\n' "$BOXPW" "Paste the following ---> $TOK <---End paste" 2); t $(( $? == 0 )) "einrichten onedrive $(tail -n 3 "$OUT")"
is "$(stat -c %a "$SPI_DIR")/$(stat -c %a "$SPI_RCONF")/$(stat -c %a "$SPI_CONF")/$(stat -c %a "$SPI_KH")" "700/600/600/600" "Rechte: Ordner 0700, rclone.conf/Einstellungen/known_hosts 0600"
spi_section box | grep -qx 'type = sftp' && spi_section box | grep -qx 'user = u735194-sub3' && spi_section box | grep -qx 'port = 23' && spi_section box | grep -qE '^pass = OBSCURED[0-9a-f]{16}$' && spi_section box | grep -qx "known_hosts_file = $SPI_KH"; t $(( $? == 0 )) "Box: sftp, Sub-Account, Port 23, Passwort nur verschleiert (rclone obscure), known_hosts"
! grep -qF "$BOXPW" "$SPI_RCONF" "$MOCK_LOG" "$OUT"; t $(( $? == 0 )) "Box-Passwort nie im Klartext (Datei, argv, Ausgabe)"
grep -q '^rclone obscure -$' "$MOCK_LOG"; t $(( $? == 0 )) "rclone obscure liest von stdin (nicht argv)"
spi_section quelle | grep -qx 'type = onedrive' && spi_section quelle | grep -qx "token = $TOK" && spi_section quelle | grep -qx 'access_scopes = Files.Read Files.Read.All Sites.Read.All offline_access'; t $(( $? == 0 )) "OneDrive: Token aus der eingefügten Zeile, nur-Lese-Scopes"
spi_section quelle | grep -qx 'drive_id = abc123def' && spi_section quelle | grep -qx 'drive_type = personal'; t $(( $? == 0 )) "OneDrive: Laufwerk 2 (Privat) über rclone gewählt"
grep -q '^rclone config update quelle config_refresh_token=false config_type=onedrive --non-interactive$' "$MOCK_LOG"; t $(( $? == 0 )) "Laufwerke nicht-interaktiv abgefragt"
! grep -qE 'GEHEIM123456|GEHEIM654321' "$MOCK_LOG" "$OUT"; t $(( $? == 0 )) "Token nie in argv oder Ausgabe"
has "$OUT" 'winget install --id Rclone.Rclone --exact --version' "PowerShell: winget install Rclone.Rclone (feste Version)"
has "$OUT" 'US CLOUD Act' "Hinweis US CLOUD Act beim Einrichten"
has "$OUT" 'Persönlicher Tresor' "beim Einrichten: was nicht mitkommt"
has "$SPI_CONF" "SPI_ZIEL='onedrive'" "Zielordner Vorgabe = Anbieter"; has "$SPI_CONF" "SPI_BWLIMIT='20M'" "Bandbreite gespeichert"
! grep -q 'GEHEIM' "$SPI_CONF"; t $(( $? == 0 )) "import.conf ohne Geheimnisse"
[ -d "$T/box/onedrive" ]; t $(( $? == 0 )) "Test: Zielordner auf der Box angelegt"
ONEDRIVE_DIR=$SPI_DIR

# OneDrive: Laufwerksliste nicht abfragbar → Anleitung für rclone config, Start verweigert
env_for od2
MOCK_NODRIVES=1 run einrichten onedrive --host=u735194-sub4.your-storagebox.de --user=u735194-sub4 --passwort < <(printf '%s\n%s\n' "$BOXPW" "$TOK"); t $(( $? != 0 )) "OneDrive ohne Laufwerksliste: Fehler"
has "$OUT" "config --config $SPI_RCONF" "… Anleitung „rclone config“ mit der eigenen Datei"
! grep -q 'GEHEIMTOKEN9999' "$OUT"; t $(( $? == 0 )) "… Fehlermeldung von rclone maskiert"
( spi_load; spi_src_ready ); t $(( $? != 0 )) "… ohne Laufwerk nicht startbereit"
run start; t $(( $? != 0 )) "… start verweigert"

# Google Drive
env_for google
run einrichten google --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort --ziel=gdrive-alt < <(printf '%s\n%s\n' "$BOXPW" "$TOK"); t $(( $? == 0 )) "einrichten google"
spi_section quelle | grep -qx 'type = drive' && spi_section quelle | grep -qx 'scope = drive.readonly' && spi_section quelle | grep -qx 'export_formats = docx,xlsx,pptx,svg' && spi_section quelle | grep -qx 'skip_shortcuts = true'; t $(( $? == 0 )) "Google: drive.readonly, Docs als docx/xlsx/pptx, Verknüpfungen übersprungen"
has "$SPI_CONF" "SPI_ZIEL='gdrive-alt'" "Google: eigener Zielordner"
has "$OUT" 'rate_limit_exceeded' "Google: Hinweis auf geteiltes Kontingent / Takeout"
! grep -q 'client_secret' "$SPI_RCONF"; t $(( $? == 0 )) "Google ohne eigenen Client: kein client_secret"
run einrichten google --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort --client-id=1234567890-abc.apps.googleusercontent.com --ziel=gdrive-alt --ja < <(printf '%s\n%s\n%s\n' "$BOXPW" "GEHEIMCLIENT12345" "$TOK"); t $(( $? == 0 )) "einrichten google mit eigenem Client"
spi_section quelle | grep -qx 'client_id = 1234567890-abc.apps.googleusercontent.com' && spi_section quelle | grep -qx 'client_secret = GEHEIMCLIENT12345'; t $(( $? == 0 )) "… client_id/client_secret in rclone.conf"
is "$(stat -c %a "$SPI_RCONF")" 600 "… rclone.conf 0600"
has "$OUT" 'rclone authorize "drive" "1234567890-abc.apps.googleusercontent.com" "DEIN_CLIENT_SECRET"' "… authorize-Hinweis mit eigener ID und Platzhalter"
! grep -q 'GEHEIMCLIENT12345' "$OUT" "$SPI_LOG" "$MOCK_LOG" "$SPI_CONF" 2>/dev/null; t $(( $? == 0 )) "… Secret nie in Ausgabe, Protokoll, argv, Einstellungen"
# Dropbox (Refresh-Token nötig)
env_for dropbox
run einrichten dropbox --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < <(printf '%s\n%s\n' "$BOXPW" "$TOK_NOREF"); t $(( $? != 0 )) "Dropbox ohne refresh_token: abgelehnt"
run einrichten dropbox --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < <(printf '%s\n%s\n' "$BOXPW" "$TOK"); t $(( $? == 0 )) "einrichten dropbox"
spi_section quelle | grep -qx 'type = dropbox'; t $(( $? == 0 )) "Dropbox: Typ dropbox"
# pCloud (ohne Refresh-Token; Region)
env_for pcloud
run einrichten pcloud --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < <(printf '%s\n%s\n%s\n' "" "$BOXPW" "$TOK_NOREF"); t $(( $? == 0 )) "einrichten pcloud (Region-Vorgabe eu)"
spi_section quelle | grep -qx 'type = pcloud' && spi_section quelle | grep -qx 'hostname = eapi.pcloud.com'; t $(( $? == 0 )) "pCloud: EU-Host"
has "$OUT" 'Schweizer Anbieter' "pCloud: Schweiz-Hinweis"
env_for pcloudus
run einrichten pcloud --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort --region=us < <(printf '%s\n%s\n' "$BOXPW" "$TOK_NOREF"); t $(( $? == 0 )) "einrichten pcloud --region=us"
spi_section quelle | grep -qx 'hostname = api.pcloud.com'; t $(( $? == 0 )) "pCloud: US-Host"
run einrichten pcloud --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort --region=mars --ja < <(printf '%s\n%s\n' "$BOXPW" "$TOK_NOREF"); t $(( $? != 0 )) "pCloud: ungültige Region abgelehnt"
# Box
env_for box
run einrichten box --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < <(printf '%s\n%s\n' "$BOXPW" "$TOK"); t $(( $? == 0 )) "einrichten box"
spi_section quelle | grep -qx 'type = box' && spi_section quelle | grep -qx 'box_sub_type = user'; t $(( $? == 0 )) "Box: Typ box"
# iCloud (nur geführt über rclone config) + SSH-Schlüssel statt Passwort
env_for icloud
: > "$MOCK_LOG"
run einrichten icloud --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --schluessel < <(printf '\nJ\n'); t $(( $? == 0 )) "einrichten icloud (SSH-Schlüssel, rclone config)"
grep -q '^rclone config$' "$MOCK_LOG"; t $(( $? == 0 )) "iCloud: „rclone config“ mit der eigenen Datei gestartet"
spi_section box | grep -qx "key_file = $SPI_KEY" && ! spi_section box | grep -q '^pass'; t $(( $? == 0 )) "SSH-Schlüssel statt Passwort"
is "$(stat -c %a "$SPI_KEY")" "600" "eigener Schlüssel 0600"
has "$OUT" 'ssh-ed25519 AAAAPUBIMPORT' "öffentlicher Schlüssel angezeigt"
! grep -q 'PRIVATSCHLUESSEL' "$OUT"; t $(( $? == 0 )) "privater Schlüssel nie angezeigt"
has "$OUT" 'Erweiterter Datenschutz' "iCloud: Hinweis Erweiterter Datenschutz"
( spi_load; spi_src_ready ); t $(( $? == 0 )) "iCloud: Quelle eingetragen (iclouddrive)"
# vorhandenen Zugang ersetzen: Nachfrage
run einrichten icloud --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --schluessel < <(printf 'n\n'); has "$OUT" 'Abgebrochen – nichts verändert.' "vorhandener Zugang: ersetzen nur nach Bestätigung"

# ---- start: Hintergrund, Sperren
env_for onedrive
mkdir -p "$T/src/Dokumente" "$T/src/Bilder"; head -c 3000 /dev/urandom > "$T/src/Dokumente/a.docx"; head -c 5000 /dev/urandom > "$T/src/Bilder/b.jpg"; echo hi > "$T/src/c.txt"
mkdir -p "$T/sd"; SPI_SD_DIR=$T/sd; : > "$MOCK_LOG"
run start; t $(( $? == 0 )) "start → Hintergrund"
grep -q "^systemd-run --unit=ghostnode-speicher-import --collect --quiet -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7 .*--setenv=GN_SPI_BG=1 .*-- bash .* speicher import lauf kopieren$" "$MOCK_LOG"; t $(( $? == 0 )) "systemd-run: eigene Unit, niedrige Priorität, übersteht SSH-Abbruch"
! grep -q '^rclone copy' "$MOCK_LOG"; t $(( $? == 0 )) "… kopiert nicht im Vordergrund"
echo ghostnode-speicher-import >> "$MOCK_ACTIVE"
run start; t $(( $? != 0 )) "start, während ein Import läuft: abgelehnt"
: > "$MOCK_ACTIVE"
exec 5>"$SP_LOCK"; flock 5
run start; t $(( $? != 0 )) "start während eines Zusatzspeicher-Umzugs: abgelehnt"; has "$OUT" 'Zusatzspeicher-Umzug' "… mit Grund"
exec 5>&-
printf '{"time":%s,"panik":false,"wartung":true}' "$(date +%s)" > "$SPI_SAFETY"
run start; t $(( $? != 0 )) "start im Wartungsmodus: abgelehnt"; has "$OUT" 'Wartungsmodus' "… mit Grund"
printf '{"time":%s,"panik":false,"wartung":true}' "$(( $(date +%s) - 7200 ))" > "$SPI_SAFETY"
( spi_wartung ); t $(( $? != 0 )) "alter Wartungs-Stand (> 30 min) zählt nicht"
rm -f "$SPI_SAFETY"; SPI_SD_DIR=$T/kein-systemd

# ---- Lauf: nur copy, Fortschritt, Fehler, Protokoll
: > "$MOCK_LOG"
MOCK_COPY_ERR=1 GN_SPI_BG=1 run lauf kopieren; t $(( $? != 0 )) "Lauf mit Fehler → Code ≠ 0"
is "$(spi_kv "$SPI_JOB" state)/$(spi_kv "$SPI_JOB" errors)" "Fehler/1" "Auftrag: Fehler, 1 Fehler gezählt"
grep -qF -- "rclone copy quelle: box:onedrive --fast-list --create-empty-src-dirs --transfers 4 --checkers 4 --retries 5 --low-level-retries 20 --retries-sleep 30s --bwlimit 20M --exclude /Personal Vault/** --exclude /Persönlicher Tresor/**" "$MOCK_LOG"; t $(( $? == 0 )) "rclone copy quelle: → box:ZIEL mit Wiederholungen, fast-list, Bandbreite, nur 4 Checker (Hetzner), Tresor ausgeschlossen"
grep -F -- '--exclude /Coffre-fort personnel/**' "$MOCK_LOG" | grep -qF -- '--stats 1s --stats-one-line'; t $(( $? == 0 )) "… weitere Sprachvarianten des Tresors"
LC_ALL=C grep -qP '[\x00-\x08\x0B-\x1F\x7F]' "$SPI_LOG"; t $(( $? != 0 )) "Protokoll: nur reiner Text (keine Bytes < 0x20 außer Zeilenumbruch/Tab)"
grep -I -q '1.500 GiB / 3.000 GiB, 50%' "$SPI_LOG"; t $(( $? == 0 )) "… grep behandelt es nicht als Binärdatei"
is "$(stat -c %a "$SPI_LOG")" "600" "Protokoll 0600"
grep -q 'x.docx: Failed to copy' "$SPI_LOG" && ! grep -q 'GEHEIMTOKEN9999' "$SPI_LOG"; t $(( $? == 0 )) "Protokoll: Fehler drin, Geheimnisse maskiert"
GN_SPI_BG=1 run lauf kopieren; t $(( $? == 0 )) "zweiter Lauf (fortsetzen) ok"
is "$(spi_kv "$SPI_JOB" state)/$(spi_kv "$SPI_JOB" pct)" "ok/100" "Auftrag: ok, 100 %"
cmp -s "$T/src/Bilder/b.jpg" "$T/box/onedrive/Bilder/b.jpg"; t $(( $? == 0 )) "Dateien auf der Box"
! grep -qE '^rclone (sync|delete|deletefile|purge|move|moveto|rmdir|rmdirs|cleanup)( |$)' "$MOCK_LOG"; t $(( $? == 0 )) "nie sync/delete/purge/move"
! grep -qE '^rclone (copy|copyto|mkdir) [^ ]+ quelle:|^rclone (mkdir|copyto) quelle:' "$MOCK_LOG"; t $(( $? == 0 )) "Quelle nie als Ziel"
! grep -qE 'GEHEIM' "$MOCK_LOG"; t $(( $? == 0 )) "kein Geheimnis in argv"
# Fortschritt
( SPI_LOG=$T/var/p.log; printf '%s\n' "2026/12/09 NOTICE:    12.5 GiB / 80 GiB, 15%, 25.3 MiB/s, ETA 45m6s" "2026/12/09 ERROR : a: x" "2026/12/09 ERROR : b: y" | spi_progress_read "kopiere" )
is "$(spi_kv "$SPI_JOB" pct)|$(spi_kv "$SPI_JOB" "done")|$(spi_kv "$SPI_JOB" total)|$(spi_kv "$SPI_JOB" speed)|$(spi_kv "$SPI_JOB" eta)|$(spi_kv "$SPI_JOB" errors)|$(spi_kv "$SPI_JOB" phase)" \
   "15|12.5 GiB|80 GiB|25.3 MiB/s|45m6s|2|kopieren" "Fortschritt aus rclone --stats-one-line (gleicher Parser wie der Zusatzspeicher) + Fehlerzahl"
spi_status_write
python3 -c 'import json,sys; j=json.load(open(sys.argv[1])); jb=j["job"]; assert j["configured"] and j["anbieter"]=="onedrive" and j["us"] and j["ziel"]=="onedrive" and j["ready"] and jb["pct"]==15 and jb["errors"]==2 and jb["speed"]=="25.3 MiB/s" and "Tresor" in j["missing_info"], j' "$SPI_STATUS" 2>"$T/je"; t $(( $? == 0 )) "status.json: Fortschritt, Anbieter, Hinweise $(head -c 200 "$T/je")"
! grep -q 'GEHEIM\|OBSCURED' "$SPI_STATUS"; t $(( $? == 0 )) "status.json ohne Token/Passwort"

# ---- pruefen
rm -f "$T/box/onedrive/c.txt"
SPIO_FG=1 run pruefen --vordergrund; t $(( $? != 0 )) "pruefen mit fehlender Datei → nicht vollständig"
is "$(spi_kv "$SPI_CHECK" ok)/$(spi_kv "$SPI_CHECK" missing)/$(spi_kv "$SPI_CHECK" src_count)" "0/1/3" "Prüfung: 1 fehlt, Anzahl Quelle 3"
grep -qF -- 'rclone check quelle: box:onedrive --one-way --fast-list --checkers 4 --exclude /Personal Vault/** ' "$MOCK_LOG" && grep -q -- '--combined ' "$MOCK_LOG"; t $(( $? == 0 )) "rclone check --one-way, 4 Checker, Tresor ausgeschlossen"
grep -q '^- c.txt$' "$SPI_LOG"; t $(( $? == 0 )) "fehlende Datei im Protokoll"
: > "$OUT"; run status; grep -q 'nicht vollständig: 1 fehlen' "$OUT"; t $(( $? == 0 )) "status: nicht vollständig"
GN_SPI_BG=1 run lauf kopieren >/dev/null; [ ! -e "$SPI_CHECK" ]; t $(( $? == 0 )) "neue Kopie → alte Prüfung verworfen"
run pruefen --vordergrund; t $(( $? == 0 )) "pruefen nach erneutem start → vollständig"
is "$(spi_kv "$SPI_CHECK" ok)/$(spi_kv "$SPI_CHECK" missing)/$(spi_kv "$SPI_CHECK" differ)" "1/0/0" "Prüfung: 0 Unterschiede"
spi_status_write; python3 -c 'import json,sys; j=json.load(open(sys.argv[1])); assert j["complete"] is True and j["check"]["ok"]==1 and j["check"]["src_count"]==3' "$SPI_STATUS" 2>/dev/null; t $(( $? == 0 )) "status.json: complete"
: > "$OUT"; run status; grep -q 'vollständig (0 Unterschiede)' "$OUT" && grep -q 'NICHT im täglichen Backup' "$OUT" && grep -q 'Kommt NICHT mit' "$OUT"; t $(( $? == 0 )) "status: vollständig, Backup-Hinweis, was nicht mitkommt"
echo x >> "$T/box/onedrive/c.txt"; run pruefen --vordergrund; is "$(spi_kv "$SPI_CHECK" ok)/$(spi_kv "$SPI_CHECK" differ)" "0/1" "abweichende Datei erkannt"

# ---- stoppen
echo ghostnode-speicher-import >> "$MOCK_ACTIVE"
run stoppen; t $(( $? == 0 )) "stoppen"
grep -q '^systemctl stop ghostnode-speicher-import$' "$MOCK_LOG" && [ "$(spi_kv "$SPI_JOB" state)" = gestoppt ]; t $(( $? == 0 )) "… Unit angehalten, Auftrag „gestoppt“"
: > "$OUT"; run stoppen; has "$OUT" 'Es läuft kein Import.' "stoppen ohne Lauf: Hinweis"

# ---- entfernen
spi_tty() { return 1; }
run entfernen; t $(( $? != 0 )) "entfernen ohne Terminal und ohne --ja: abgelehnt"
[ -f "$SPI_RCONF" ]; t $(( $? == 0 )) "… nichts gelöscht"
echo ghostnode-speicher-import >> "$MOCK_ACTIVE"; run entfernen --ja; t $(( $? != 0 )) "entfernen während eines Laufs: abgelehnt"; : > "$MOCK_ACTIVE"
: > "$OUT"; run entfernen --ja; t $(( $? == 0 )) "entfernen --ja"
[ ! -e "$SPI_RCONF" ] && [ ! -e "$SPI_CONF" ] && ls "$SPI_CONF".entfernt-* >/dev/null 2>&1 && [ -f "$T/box/onedrive/Bilder/b.jpg" ]; t $(( $? == 0 )) "… Token/Zugang weg, Einstellungen umbenannt, Dateien auf der Box bleiben"
has "$OUT" 'account.microsoft.com' "… Hinweis: Freigabe bei Microsoft widerrufen"
has "$OUT" 'letzte Prüfung war NICHT vollständig' "… Warnung: letzte Prüfung nicht vollständig"
spi_status_write; python3 -c 'import json,sys; assert json.load(open(sys.argv[1]))["configured"] is False' "$SPI_STATUS"; t $(( $? == 0 )) "status.json: nicht eingerichtet"

# ---- Nachbesserungen aus der Sicherheitsprüfung
# M1 (b): Hetzner-Benutzer unabhängig vom Host
( spi_account_ok 10.0.0.5 u735194-sub1 ) 2>/dev/null; t $(( $? != 0 )) "M1b: Backup-Sub-Account auch über eine IP abgelehnt"
( spi_account_ok box.example.org U735194-SUB2 ) 2>/dev/null; t $(( $? != 0 )) "M1b: Zusatzspeicher-Sub-Account auch über einen anderen DNS-Namen abgelehnt"
( spi_account_ok 10.0.0.5 u735194 ) 2>/dev/null; t $(( $? != 0 )) "M1b: Hauptkonto auch über eine IP abgelehnt"
( spi_account_ok 10.0.0.5 u735194-sub7 ) 2>/dev/null; t $(( $? == 0 )) "M1b: eigener Sub-Account über eine IP erlaubt"
# M1 (a): Start prüft [box] in der rclone.conf und die Trennung jedes Mal neu (auch nach Änderungen von Hand)
env_for sec; spi_tty() { return 0; }
PW2='  Leer zeichen am Rand  '
run einrichten dropbox --host=u735194-sub3.your-storagebox.de --user=u735194-sub3 --passwort < <(printf '%s\n%s\n' "$PW2" "$TOK"); t $(( $? == 0 )) "N6: einrichten mit Passwort mit Leerzeichen am Rand"
spi_section box | grep -qx "pass = OBSCURED$(printf '%s' "$PW2" | md5sum | cut -c1-16)"; t $(( $? == 0 )) "N6: Passwort unverändert (IFS= read -r -s, Leerzeichen bleiben)"
has "$OUT" "winget install --id Rclone.Rclone --exact --version 1.76.0" "N6: rclone-Version für den PC fest angegeben"
has "$OUT" "downloads.rclone.org/v1.76.0/SHA256SUMS" "N6: Download mit Prüfsumme als Alternative"
: > "$MOCK_LOG"; run start; t $(( $? == 0 )) "M1a: start mit passendem, getrenntem Zugang"
cp "$SPI_RCONF" "$T/rc.bak"
sed -i 's/^user = u735194-sub3$/user = u735194-sub1/' "$SPI_RCONF"
: > "$OUT"; run start; t $(( $? != 0 )) "M1a: [box] von Hand auf einen anderen Benutzer geändert → start abgelehnt"; has "$OUT" "passt nicht zu den Einstellungen" "… mit Grund"
sed -i "s/^SPI_USER=.*/SPI_USER='u735194-sub1'/" "$SPI_CONF"
: > "$OUT"; run start; t $(( $? != 0 )) "M1a: Einstellungen + [box] beide auf den Backup-Zugang → start abgelehnt (Trennung neu geprüft)"; has "$OUT" "Backup-Ziel" "… Grund: Backup-Zugang"
run pruefen; t $(( $? != 0 )) "M1a: auch pruefen abgelehnt"
printf '[box]\ntype = sftp\nhost = x\nuser = u735194-sub3\n' >> "$SPI_RCONF"; sed -i "s/^SPI_USER=.*/SPI_USER='u735194-sub3'/" "$SPI_CONF"; sed -i 's/^user = u735194-sub1$/user = u735194-sub3/' "$SPI_RCONF"
run start; t $(( $? != 0 )) "M1a: doppelter [box]-Abschnitt → abgelehnt"
cp "$T/rc.bak" "$SPI_RCONF"
# M1 (c): andere Module lehnen den Import-Zugang ab
( spi_conflict u735194-sub3.your-storagebox.de u735194-sub3 ) 2>"$T/c1"; t $(( $? != 0 )) "M1c: spi_conflict erkennt den Import-Zugang"; grep -q 'Cloud-Imports' "$T/c1"; t $(( $? == 0 )) "… mit Grund"
( spi_conflict 10.1.2.3 U735194-SUB3 ) 2>/dev/null; t $(( $? != 0 )) "M1c: … auch über eine IP"
( spi_conflict u735194-sub5.your-storagebox.de u735194-sub5 ) 2>/dev/null; t $(( $? == 0 )) "M1c: anderer Sub-Account ok"
: > "$OUT"; ARGS=(einrichten --host=u735194-sub3.your-storagebox.de --user=u735194-sub3); ( cmd_speicher ) >> "$OUT" 2>&1 < /dev/null; t $(( $? != 0 )) "M1c: Zusatzspeicher einrichten mit dem Import-Zugang abgelehnt"
grep -q "SP_USER='u735194-sub2'" "$SP_CONF"; t $(( $? == 0 )) "… Zusatzspeicher unverändert"
grep -q 'spi_conflict "$CLOUD_HOST" "$CLOUD_USER" || die' "$HERE/../../server/module/39-cloud.sh" && grep -q 'spi_conflict "$ch" "$cu" || die' "$HERE/../../server/module/39-cloud.sh"; t $(( $? == 0 )) "M1c: Cloud-Kopie (neu + einrichten) lehnt den Import-Zugang ab"
awk "/^# >>> gn-cloud/{f=1} f && /spi_conflict/{n++} /^# <<< gn-cloud/{f=0} END{exit !(n>=2)}" "$HERE/../../server/module/39-cloud.sh"; t $(( $? == 0 )) "M1c: Prüfung steht im Block gn-cloud"
# N1: Maskierung
m=$(printf '%s\n' 'ERROR : {\"access_token\":\"EwBGEHEIMabc\",\"refresh_token\":\"M.R3GEHEIM\"} Authorization: Bearer eyJGEHEIMxyz123 {"token":"plainGEHEIM1"}' | sp_mask)
! grep -q GEHEIM <<<"$m" && grep -q 'Bearer •••' <<<"$m" && grep -qF '\"access_token\":\"•••\"' <<<"$m"; t $(( $? == 0 )) "N1: maskiert auch \\\"access_token\\\":\\\"…\\\", refresh_token und Bearer ($m)"
# N2: lange Läufe im Vordergrund halten die globale Sperre nicht
exec 200>"$T/global.lock"
: > "$MOCK_LOG"; SPI_SD_DIR=$T/kein-systemd run start; t $(( $? == 0 )) "N2: start ohne systemd-run (Vordergrund)"
grep -q '^rclone copy ' "$MOCK_LOG" && ! grep -q 'FD200-OFFEN' "$MOCK_LOG"; t $(( $? == 0 )) "N2: globale Sperre (fd 200) vor dem langen Lauf abgegeben"
: > "$MOCK_LOG"; mkdir -p "$T/sd"; SPI_SD_DIR=$T/sd run start --vordergrund; grep -q '^rclone copy ' "$MOCK_LOG" && ! grep -q 'FD200-OFFEN' "$MOCK_LOG" && ! grep -q '^systemd-run' "$MOCK_LOG"; t $(( $? == 0 )) "N2: start --vordergrund ebenso"
exec 200>&-
# N3: gehärtete Unit
: > "$MOCK_LOG"; SPI_SD_DIR=$T/sd run start
L=$(grep '^systemd-run' "$MOCK_LOG")
for p in NoNewPrivileges=yes PrivateTmp=yes PrivateDevices=yes ProtectSystem=strict ProtectHome=read-only UMask=0077 "RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX" "ReadWritePaths=$SPI_DIR $T/var $SPI_LOG $SPI_LOCK"; do
    grep -qF -- "-p $p " <<<"$L" || { echo "  fehlt: $p"; false; } || break
done; t $(( $? == 0 )) "N3: Unit gehärtet (NoNewPrivileges, PrivateTmp, ProtectSystem=strict + ReadWritePaths, ProtectHome, PrivateDevices, UMask, RestrictAddressFamilies)"
[ -f "$SPI_LOG" ] && [ -f "$SPI_LOCK" ]; t $(( $? == 0 )) "N3: Protokoll und Sperrdatei vorher angelegt (ReadWritePaths braucht sie)"
# N4: Steuerzeichen (auch C1) aus Laufwerksnamen
d=$(printf '{"Option":{"Name":"config_driveid","Examples":[{"Value":"abc","Help":"Evil\\u001b[31m\\u009b2JName\\u0085x"}]}}' | spi_drives_parse)
[ "$(printf '%s' "$d" | LC_ALL=C grep -c $'\x1b\|\xc2\x9b\|\xc2\x85')" = 0 ] && grep -q 'Evil' <<<"$d"; t $(( $? == 0 )) "N4: C0/C1-Steuerzeichen aus Anbieter-Namen entfernt"
# N6: langes Token (> 4095 Byte) und Token über mehrere Zeilen
LONG=$(printf '{"access_token":"%s","refresh_token":"R%s"}' "$(head -c 6000 /dev/zero | tr '\0' a)" "$(head -c 100 /dev/zero | tr '\0' b)")
r=$(printf '%s\n' "$LONG" | spi_token_read 1); is "${#r}" "${#LONG}" "N6: Token mit 6 KB in einer Zeile"
r=$(printf '%s\n' 'Paste the following into your remote machine --->' "$TOK" '<---End paste' | spi_token_read 1); is "$r" "$(printf '%s' "$TOK" | spi_token_check 1)" "N6: Token mit den Pfeil-Zeilen eingefügt"
r=$(printf '%s\n' '{"access_token":"EwBAccess' 'TokenGEHEIM123456","refresh_token":"x1"}' | spi_token_read 1); grep -q 'EwBAccessTokenGEHEIM123456' <<<"$r"; t $(( $? == 0 )) "N6: Token über zwei Zeilen umgebrochen"
printf '%s\n' '{"x":1}' "$TOK" | spi_token_read 1 >/dev/null; t $(( $? != 0 )) "N6: abgeschlossenes ungültiges JSON → Abbruch (kein Warten)"
# N6: Warnung bei Not-Aus/Wartung während eines Laufs (kein stilles Anhalten)
spi_job läuft "kopiere" kopieren 10
printf '{"time":%s,"panik":true,"wartung":true}' "$(date +%s)" > "$SPI_SAFETY"
: > "$OUT"; : > "$MOCK_LOG"; run status; has "$OUT" "Not-Aus und Wartung der Webseite ist an – der Import läuft weiter" "N6: status warnt bei Not-Aus/Wartung"
! grep -q 'systemctl stop' "$MOCK_LOG"; t $(( $? == 0 )) "… hält nicht still an"
python3 -c 'import json,sys; assert json.load(open(sys.argv[1]))["safety_warn"]=="Not-Aus und Wartung"' "$SPI_STATUS"; t $(( $? == 0 )) "… status.json: safety_warn"
rm -f "$SPI_SAFETY"
# N5: entfernen räumt Reste mit weg, Protokoll auf Wunsch
printf 'token = GEHEIM\n' > "$SPI_RCONF.old"; printf 'token = GEHEIM\n' > "$SPI_DIR/.rclone.conf.tmp123"
: > "$OUT"; run entfernen --ja --protokoll-loeschen; t $(( $? == 0 )) "N5: entfernen --ja --protokoll-loeschen"
[ -z "$(find "$SPI_DIR" -name '*rclone.conf*')" ] && [ ! -e "$SPI_LOG" ]; t $(( $? == 0 )) "N5: rclone.conf-Reste und Protokoll gelöscht"
grep -q 'shred' "$HERE/../../server/ROOTSERVER.md"; t $(( $? == 0 )) "N5: Grenzen von shred dokumentiert"

# ---- Agent
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
printf '{"configured":true,"time":5,"anbieter":"onedrive","us":true,"host":"u1-sub3.your-storagebox.de","user":"u1-sub3","port":23,"ziel":"onedrive","auth":"passwort","bwlimit":"20M","since":3,"ready":true,"running":true,"complete":false,"safety_warn":"Wartung","token":"GEHEIM","job":{"time":4,"state":"läuft","msg":"kopiere","phase":"kopieren","pct":42,"done":"1.5 GiB","total":"3 GiB","speed":"20 MiB/s","eta":"1h2m3s","errors":2},"check":{"time":1,"ok":0,"missing":3,"src_count":"x"}}' > "$T/si.json"
printf '{"configured":true,"anbieter":"evil","job":{"state":"<b>","phase":"x","pct":500}}' > "$T/si2.json"
cat > "$T/agent_si.py" <<'PYT'
import sys, json, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
a.SPI_JSON = T + '/si.json'; print('INFO ' + json.dumps(a.speicher_import_info(), sort_keys=True))
a.SPI_JSON = T + '/si2.json'; print('INFO2 ' + json.dumps(a.speicher_import_info(), sort_keys=True))
a.SPI_JSON = T + '/fehlt'; print('NONE', a.speicher_import_info())
PYT
python3 "$T/agent_si.py" "$T" > "$T/agent_si.log" 2>&1
I=$(sed -n 's/^INFO //p' "$T/agent_si.log")
python3 -c 'import json,sys; j=json.loads(sys.argv[1]); assert j["anbieter"]=="onedrive" and j["us"] and j["job"]["pct"]==42 and j["job"]["errors"]==2 and j["check"]["missing"]==3 and j["check"]["src_count"] is None and "token" not in j and j["safety_warn"]=="Wartung"' "$I" 2>/dev/null; t $(( $? == 0 )) "Agent: speicher_import_info nur bekannte Felder $(head -c 300 "$T/agent_si.log")"
I2=$(sed -n 's/^INFO2 //p' "$T/agent_si.log")
python3 -c 'import json,sys; j=json.loads(sys.argv[1]); assert j["anbieter"]=="" and j["job"]["state"]=="" and j["job"]["phase"]=="" and j["job"]["pct"] is None' "$I2" 2>/dev/null; t $(( $? == 0 )) "Agent: ungültige Werte verworfen"
grep -q '^NONE None$' "$T/agent_si.log"; t $(( $? == 0 )) "Agent: ohne Datei kein Eintrag"
root_grep -q "if si: out\['speicher_import'\] = si"; t $(( $? == 0 )) "Agent: status.json bekommt „speicher_import“"

echo "speicherimport_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
