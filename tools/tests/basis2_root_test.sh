#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen/Funktionen werden vom eval-geladenen Block benutzt
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Basis-Blöcke in server/ghostnode-root.sh (gn-pelican/gn-pelcmd, gn-migrate, gn-scripts, gn-ssh, gn-check, gn-pma, gn-cron …):
# Marken vollständig, Pins + Prüfsummen vorhanden, pel_ver_ge, Umzugs-Archiv (mig_extract/mig_src_from_archive), script_meta,
# ssh_valid_key, http_code mit Platzhalter-curl. Keine echten Dienste: alles unter einem Temp-Ordner, externe Befehle sind Platzhalter.
# Aufruf: bash tools/tests/basis2_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
tz() { t $(( $1 == 0 )) "$2"; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- 1. Marken: jeder Block genau einmal geöffnet und geschlossen, nicht in einem Heredoc eingerückt
for b in pma bericht selfupdate ssh musik mumble ftp msmtp cron scripts firewall cred check migrate pelican pelcmd; do
    o=$(grep -c "^# >>> gn-$b\( \|\$\)" "$RSRC"); c=$(grep -c "^# <<< gn-$b\$" "$RSRC")
    is "$o/$c" "1/1" "Block gn-$b: eine Öffnung, ein Ende"
done
# Funktionen liegen im richtigen Block
inblock() { [ "$(sed -n "/^# >>> gn-$1\( \|\$\)/,/^# <<< gn-$1\$/p" "$RSRC" | grep -c "^$2() *{")" = 1 ]; }
inblock pelican pel_ver_ge;      tz $? "pel_ver_ge in gn-pelican"
inblock pelcmd cmd_pelican;      tz $? "cmd_pelican in gn-pelcmd"
inblock migrate mig_src_from_archive; tz $? "mig_src_from_archive in gn-migrate"
inblock scripts script_meta;     tz $? "script_meta in gn-scripts"
inblock ssh ssh_valid_key;       tz $? "ssh_valid_key in gn-ssh"
inblock check http_code;         tz $? "http_code in gn-check"
inblock cron setup_cron;         tz $? "setup_cron in gn-cron"
inblock cron run_backup;         tz $? "run_backup in gn-cron"
inblock firewall setup_docker_fw; tz $? "setup_docker_fw in gn-firewall"
inblock cred write_credentials;  tz $? "write_credentials in gn-cred"
inblock selfupdate sha256_ok;    tz $? "sha256_ok in gn-selfupdate"
inblock musik lavalink_yml;      tz $? "lavalink_yml in gn-musik"
inblock pma cmd_pma;             tz $? "cmd_pma in gn-pma"

# ---- 2. Pins + Prüfsummen (Konstanten stehen oben im Script, nicht im Block)
pin() { grep -m1 "^$1=" "$RSRC" | sed -E "s/^$1=([^ #]*).*/\1/"; }
for k in PEL_PANEL_SHA256 PEL_WINGS_SHA256_AMD64 PEL_WINGS_SHA256_ARM64 PEL_COMPOSER_SHA256 PMA_SHA256; do
    [[ "$(pin $k)" =~ ^[0-9a-f]{64}$ ]]; tz $? "$k ist eine SHA-256 (64 Hex)"
done
[[ "$(pin PEL_PANEL_VERSION)" =~ ^v[0-9]+\.[0-9]+\.[0-9]+ ]]; tz $? "PEL_PANEL_VERSION gepinnt"
[[ "$(pin PEL_WINGS_VERSION)" =~ ^v[0-9]+\.[0-9]+\.[0-9]+ ]]; tz $? "PEL_WINGS_VERSION gepinnt"
[[ "$(pin PMA_VERSION)" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; tz $? "PMA_VERSION gepinnt"
[[ "$(pin PMA_GPG_FPR)" =~ ^[0-9A-F]{40}$ ]]; tz $? "PMA_GPG_FPR 40 Hex"

# ---- 3. Umgebung + Blöcke laden (nur Funktionen/Konstanten, nichts wird ausgeführt)
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }; step() { echo "STEP $*" >> "$OUT"; }
export GN_SCRIPTS_DST=$T/scripts GN_SCRIPTS_BIN=$T/bin
for b in pelican migrate scripts ssh check; do eval "$(sed -n "/^# >>> gn-$b\( \|\$\)/,/^# <<< gn-$b\$/p" "$RSRC")"; done

# pel_ver_ge: dpkg --compare-versions (auf Systemen ohne dpkg: Platzhalter mit sort -V)
command -v dpkg >/dev/null 2>&1 || dpkg() { [ "$1" = --compare-versions ] && [ "$3" = ge ] && [ "$(printf '%s\n%s\n' "$2" "$4" | sort -V | tail -1)" = "$2" ]; }
pel_ver_ge 10.11.6 10.11; tz $? "pel_ver_ge 10.11.6 ≥ 10.11"
pel_ver_ge 8.4 8.4; tz $? "pel_ver_ge 8.4 ≥ 8.4"
pel_ver_ge 10.5.0 10.11; [ $? -ne 0 ]; tz $? "pel_ver_ge 10.5.0 < 10.11"
pel_ver_ge 8.0.36 8.4; [ $? -ne 0 ]; tz $? "pel_ver_ge 8.0.36 < 8.4"

# ---- 4. Umzug: mig_extract überspringt Pfade nach außen; mig_src_from_archive liest data/config.php
W=$T/mig; mkdir -p "$W/out" "$W/out2"
python3 - "$W" <<'PY'
import sys, zipfile, json
w = sys.argv[1]
with zipfile.ZipFile(w + '/files.zip', 'w') as z:
    z.writestr('site/index.php', '<?php // test')
    z.writestr('../evil.txt', 'nein')
    z.writestr('site/data/config.php', '<?php exit; ?>\n' + json.dumps({'driver': 'mysql', 'host': '192.0.2.7', 'port': 3307, 'name': 'plesk_db', 'user': 'plesk_u', 'pass': 'platzhalter', 'prefix': 'gn_'}))
with zipfile.ZipFile(w + '/lite.zip', 'w') as z:
    z.writestr('data/config.php', '<?php exit; ?>\n' + json.dumps({'driver': 'sqlite'}))
PY
mig_extract "$W/files.zip" "$W/out"
[ -f "$W/out/site/index.php" ]; tz $? "mig_extract entpackt normale Dateien"
[ ! -e "$W/evil.txt" ] && [ ! -e "$W/out/../evil.txt" ]; tz $? "mig_extract überspringt „../“-Pfade"
MIG_FILES=$W/files.zip; MIG_FROM=""; MIG_SRC_DB=""; MIG_SRC_USER=""; MIG_SRC_PASS=""; MIG_SRC_PORT=3306
mig_src_from_archive >/dev/null 2>&1
is "$MIG_SRC_DB|$MIG_SRC_USER|$MIG_SRC_PORT|$MIG_FROM" "plesk_db|plesk_u|3307|192.0.2.7" "mig_src_from_archive liest Zugang + Host aus data/config.php"
MIG_FILES=$W/lite.zip; : > "$OUT"; ( mig_src_from_archive ) >/dev/null 2>&1; r=$?
[ "$r" -ne 0 ] && grep -q 'SQLite' "$OUT"; tz $? "mig_src_from_archive: SQLite-Archiv → Hinweis, kein Zugang"

# ---- 5. script_meta liest „# gn-schlüssel: wert“ (erste Fundstelle)
cat > "$T/s.sh" <<'EOF'
#!/bin/bash
# gn-cron: 17 3 * * *
#   gn-beschreibung:   Testskript
# gn-cron: zweite Zeile zählt nicht
echo hallo  # gn-cron: im Code zählt nicht
EOF
is "$(script_meta "$T/s.sh" cron)" "17 3 * * *" "script_meta: erster Treffer"
is "$(script_meta "$T/s.sh" beschreibung)" "Testskript" "script_meta: Leerraum um den Doppelpunkt"
is "$(script_meta "$T/s.sh" fehlt)" "" "script_meta: fehlender Schlüssel → leer"

# ---- 6. ssh_valid_key
B=$(printf 'A%.0s' {1..68})
ssh_valid_key "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5${B} kommentar"; tz $? "ssh_valid_key: ed25519 mit Kommentar"
ssh_valid_key "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5${B}"; tz $? "ssh_valid_key: ed25519 ohne Kommentar"
ssh_valid_key "ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTY${B}"; tz $? "ssh_valid_key: ecdsa"
ssh_valid_key "garbage"; [ $? -ne 0 ]; tz $? "ssh_valid_key: Unsinn abgelehnt"
ssh_valid_key "ssh-ed25519 kurz"; [ $? -ne 0 ]; tz $? "ssh_valid_key: zu kurzer Schlüssel abgelehnt"
ssh_valid_key "ssh-dss AAAAB3NzaC1kc3M${B}"; [ $? -ne 0 ]; tz $? "ssh_valid_key: veralteter Typ ssh-dss abgelehnt"
ssh_valid_key $'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5'"${B}"$'\nssh-rsa x'; [ $? -ne 0 ]; tz $? "ssh_valid_key: mehrzeilig abgelehnt"

# ---- 6b. Sicherheit gn-ssh: keine feste Datei in /tmp (Link-Angriff), Server-Code-Schlüssel nie auf der Kommandozeile
rm -f /tmp/gn-sshd.err 2>/dev/null
sshd() { echo "Bad configuration option: Kaputt"; return 255; }
err=$(ssh_reload 2>&1 >/dev/null); rc=$?
is "$rc" "1" "ssh_reload: ungültige Konfiguration → 1"
grep -q 'Bad configuration option' <<<"$err"; tz $? "ssh_reload: Fehlermeldung von sshd -t sichtbar"
[ ! -e /tmp/gn-sshd.err ]; tz $? "ssh_reload: keine feste Datei /tmp/gn-sshd.err"
unset -f sshd
if command -v script >/dev/null 2>&1; then
    # agent-2fa neu mit Platzhaltern für python3/qrencode im Terminal (script): Argumente mitschreiben, Geheimnis darf darin nie stehen
    cat > "$T/a2fa.sh" <<EOF
set -u
$(sed -n "/^# >>> gn-ssh\( \|\$\)/,/^# <<< gn-ssh\$/p" "$RSRC")
CONF_DIR=$T/a2fa; mkdir -p "\$CONF_DIR"; ARGS=(neu)
die() { echo "DIE \$*"; exit 1; }; ok() { echo "OK \$*"; }
python3() { echo "python3 \$*" >> "$T/argv.log"; if [ "\${1:-}" = -c ]; then echo JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP; return 0; fi
    cat >/dev/null; [ "\${GN_OTP_SECRET:-}" = JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP ] && [ "\${GN_OTP_CODE:-}" = 123456 ]; }
qrencode() { echo "qrencode \$*" >> "$T/argv.log"; [ -t 0 ] || cat > "$T/qr.in"; }
hostname() { echo testhost; }
cmd_agent_2fa
EOF
    : > "$T/argv.log"
    out=$(printf '123456\n' | timeout 30 script -qec "bash $T/a2fa.sh" /dev/null 2>&1)
    grep -q 'OK Server-Code eingerichtet' <<<"$out"; tz $? "agent-2fa neu: Probe-Code über die Umgebung geprüft, Schlüssel gespeichert"
    [ "$(cat "$T/a2fa/agent-otp.key" 2>/dev/null)" = JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP ]; tz $? "agent-2fa neu: Schlüsseldatei geschrieben"
    ! grep -q JBSWY3DPEHPK3PXP "$T/argv.log"; tz $? "agent-2fa neu: Schlüssel nie in Argumenten (python3/qrencode)"
    grep -q 'secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' "$T/qr.in" 2>/dev/null; tz $? "agent-2fa neu: QR-Code bekommt die Adresse über stdin"
fi

# ---- 7. http_code mit Platzhalter-curl (kein Netz)
CURL_OUT=301
curl() { echo "$CURL_OUT"; }
is "$(http_code example.test /)" "301" "http_code gibt den Statuscode zurück"
CURL_OUT=""; curl() { return 7; }
is "$(http_code example.test /)" "000" "http_code: Fehler → 000"
unset -f curl

echo; [ "$FAILN" = 0 ] && echo "basis2_root_test: $PASS ok, 0 Fehler" || { echo "basis2_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
