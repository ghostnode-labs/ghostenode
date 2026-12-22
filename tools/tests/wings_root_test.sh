#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen; Mocks werden indirekt aufgerufen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den zweiten Knoten „nur Wings“ (server/module/69-wings.sh, Block „gn-wings“) – nur Attrappen, kein echtes Netz, nie das echte /etc.
#   Teil 1 (Funktionen): Eingaben (FQDN, Panel-URL, Ports), SSH-Ports, YAML-Prüfung (falsche Panel-URL, kaputte YAML, Token nie in der Ausgabe),
#          Wings-Konfiguration schreiben (0600, Sicherung, abgelehnt = unverändert), Hooks (Port 80 nur für ACME), eine Quelle der Wahrheit (Pins).
#   Teil 2 (ganzer Ablauf in einem Mount-Namespace, nur als root mit „unshare -m“): ghostnode install --rolle=wings auf Debian 12 UND Ubuntu mit
#          Attrappen für apt/systemd/ufw/docker/certbot/curl: Reihenfolge der Firewall (SSH vor dem Einschalten, Aussperr-Schutz), sshd bleibt unberührt,
#          falsche SHA-256 → nichts eingebaut, falsche Konfiguration → unverändert, Befehle ohne Webseite werden abgelehnt, Idempotenz, check, remove.
# Aufruf: bash tools/tests/wings_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd); SCRIPT="$REPO/server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
fails() { "$@" >/dev/null 2>&1 && return 1 || return 0; }
has() { grep -qF -- "$2" "$1" 2>/dev/null; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
bash -n "$REPO/server/module/69-wings.sh"; t $(( $? == 0 )) "bash -n 69-wings.sh"

# ====================================================================== Teil 1: Funktionen
mkdir -p "$T/bin" "$T/etc/ghostnode" "$T/pelican" "$T/le/live" "$T/le/hooks" "$T/state"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
c_b=; c_0=; c_ok=; c_err=
CONF_DIR=$T/etc/ghostnode; CONF=$CONF_DIR/setup.conf; HAS_SYSTEMD=1; NO_TLS=0; YES=1; PTERO=0
FW_RULES=$T/etc/firewall.rules; FW_CONF=$T/etc/firewall.conf; FW_STATE=$T/state/firewall.json; FW_HASH=$T/state/fw.hash; FW_LOCK=$T/fw.lock
FW_DOCKER_RESTORE=$T/sbin/ghostnode-fw-docker; FW_DOCKER_FW=$T/sbin/ghostnode-docker-fw; mkdir -p "$T/sbin"
eval "$(root_func conf_source_ok)"; eval "$(root_func save_kv)"
eval "$(root_block fw)"
export WNG_CONF=$T/etc/ghostnode/wings.conf WNG_YML=$T/pelican/config.yml WNG_LE_LIVE=$T/le/live WNG_HOOK_DIR=$T/le/hooks WNG_ACME_MARK=$T/state/acme.opened
export WNG_UPGRADES_DROPIN=$T/etc/52-upgrades WNG_MEMINFO=$T/meminfo WNG_BACKUP_DIR=$T/pelican/backups
eval "$(root_block wings)"
declare -F wng_fqdn_ok wng_panel_norm wng_ports_norm wng_yaml_check wng_config wng_firewall wng_route cmd_wings >/dev/null; t $(( $? == 0 )) "gn-wings-Block gefunden"
GN_DOCKER_DAEMON=$T/daemon.json; PEL_WINGS_VERSION=v1.0.0

# ---- Eingaben
for n in node2.example.org a.b.co x1-y2.sub.example.de; do wng_fqdn_ok "$n"; t $(( $? == 0 )) "FQDN gültig: $n"; done
for n in node2 Node2.Example.org -a.example.org a..b.org 'node2.example.org/' 'a b.org' 'x.y;id' node2.example.o 'node2.example.org.' '$(id).example.org' ''; do
    fails wng_fqdn_ok "$n"; t $(( $? == 0 )) "FQDN abgelehnt: „$n“"
done
is "$(wng_panel_norm 'https://panel.example.org/')" "https://panel.example.org" "Panel-URL: Schrägstrich am Ende weg"
is "$(wng_panel_norm 'HTTPS://Panel.Example.org:443')" "https://panel.example.org" "Panel-URL: klein, :443 weg"
is "$(wng_panel_norm 'https://panel.example.org:8443')" "https://panel.example.org:8443" "Panel-URL: anderer Port bleibt"
for u in 'http://panel.example.org' 'https://panel.example.org/pfad' 'https://user@panel.example.org' 'https://panel.example.org:99999' 'https://panel.example.org?x=1' 'https://1.2.3.4' 'panel.example.org' 'https://' 'https://pa nel.example.org' 'https://panel.example.org:0'; do
    fails wng_panel_norm "$u"; t $(( $? == 0 )) "Panel-URL abgelehnt: „$u“"
done
is "$(wng_panel_default node2.example.org)" "https://panel.example.org" "Panel-Vorgabe: panel.<Domain> des Knotens"

wng_load; is "$WNG_API/$WNG_SFTP/$WNG_PORTS" "8080/2022/25565-25600,27015-27030" "Vorgaben: API 8080, SFTP 2022, Spiel-Ports"
is "$PEL_WINGS_API/$PEL_WINGS_SFTP" "8080/2022" "Wings-Ports gelten als geschützt (Firewall-Verwaltung)"
FW_PROT_CACHE=""
is "$(wng_ports_norm '25565-25600,27015:27030')" "25565-25600,27015-27030" "Spiel-Ports: Normalform (VON:BIS → VON-BIS)"
is "$(wng_ports_norm '7777')" "7777" "Spiel-Ports: einzelner Port"
for p in 22 80 443 8080 2022 20-30 440-450 8000-8100 '25565;reboot' '$(id)' 0 65536 '1-2000' '' 'abc' '1,2,3,4,5,6,7'; do
    wng_ports_norm "$p" >/dev/null 2>&1; t $(( $? != 0 )) "Spiel-Ports abgelehnt: „$p“"
done

# ---- SSH-Ports: sshd -T, laufende Sitzung, lauschende sshd – alle zusammen, keine Doppelten
SSHD_PORTS="2222"
sshd() { [ "${1:-}" = -T ] && { for p in $SSHD_PORTS; do echo "port $p"; done; echo "passwordauthentication yes"; }; }
ss() { printf 'LISTEN 0 128 0.0.0.0:%s 0.0.0.0:* users:(("sshd",pid=1,fd=3))\nLISTEN 0 128 0.0.0.0:8080 0.0.0.0:* users:(("pelican-wings",pid=2,fd=4))\n' "${SS_SSH:-2222}"; }
systemctl() { echo "systemctl $*" >> "$LOG"; [ "${1:-}" = show ] && printf 'Listen=[::]:2200 (Stream)\n'; return 0; }
unset SSH_CONNECTION
is "$(wng_ssh_ports | paste -sd' ' -)" "2222 2200" "SSH-Ports: sshd -T, lauschende sshd (gleiche nur einmal), ssh.socket"
SSH_CONNECTION="1.2.3.4 50000 5.6.7.8 2299"; SSHD_PORTS="2222 22"; SS_SSH=2222
is "$(wng_ssh_ports | paste -sd' ' -)" "2222 22 2299 2200" "SSH-Ports: dazu der Port der laufenden Sitzung"
SSH_CONNECTION="x y z ';id'"; is "$(wng_ssh_ports | paste -sd' ' -)" "2222 22 2200" "SSH-Ports: Müll in SSH_CONNECTION wird verworfen"
# neu: Sitzungs-Port auch durch sudo/„curl | bash“ (SSH_CONNECTION fehlt, steht aber in der Umgebung eines Elternprozesses) und aus bestehenden sshd-Verbindungen
unset SSH_CONNECTION; SSHD_PORTS=""; SS_SSH=""
declare -f wng_ssh_conn_port > "$T/connport.sh"; echo 'wng_ssh_conn_port' >> "$T/connport.sh"
OUTER=$(SSH_CONNECTION="1.2.3.4 50000 5.6.7.8 2345" bash -c "env -u SSH_CONNECTION bash $T/connport.sh; :")
is "$OUTER" "2345" "SSH-Port der Sitzung wird aus der Umgebung eines Elternprozesses gelesen (sudo räumt SSH_CONNECTION weg)"
ss() { case "$*" in *established*) printf '0 0 5.6.7.8:2468 1.2.3.4:50000 users:(("sshd",pid=9,fd=4))\n' ;; *) : ;; esac; }
is "$(wng_ssh_ports | paste -sd' ' -)" "2468 2200" "SSH-Port aus bestehender sshd-Verbindung (ss … established), auch ohne sshd -T"
unset SSH_CONNECTION; unset -f sshd ss systemctl

# ---- SSH prüfen: nur warnen, nie ändern
sshd() { [ "${1:-}" = -T ] && printf 'port 22\nPasswordAuthentication %s\nPermitRootLogin %s\n' "$SSHD_PW" "$SSHD_ROOT"; echo "sshd $*" >> "$LOG"; }
: > "$OUT"; : > "$LOG"; SSHD_PW=yes SSHD_ROOT=yes; wng_ssh_audit
grep -q "^WARN SSH: Anmeldung mit Passwort" "$OUT" && grep -q "^WARN SSH: root darf sich mit Passwort" "$OUT"; t $(( $? == 0 )) "SSH: Passwort- und root-Anmeldung → je eine Warnung"
grep -q 'ghostnode sshkey lock' "$OUT"; t $(( $? == 0 )) "SSH: Warnung nennt den sicheren Weg (sshkey lock)"
: > "$OUT"; SSHD_PW=no SSHD_ROOT=prohibit-password; wng_ssh_audit; ! grep -q '^WARN' "$OUT" && grep -q '^OK SSH' "$OUT"; t $(( $? == 0 )) "SSH: nur Schlüssel → keine Warnung"
[ "$(grep -c -v '^sshd -T' "$LOG")" = 0 ]; t $(( $? == 0 )) "SSH: sshd wird nur gelesen (sshd -T), nie geändert"
unset -f sshd

# ---- Swap
printf 'MemTotal: 48000000 kB\nSwapTotal: 0 kB\n' > "$T/meminfo"; : > "$OUT"; wng_swap_check; grep -q '^WARN Kein Swap' "$OUT"; t $(( $? == 0 )) "Swap fehlt → Warnung (nicht selbst anlegen)"
printf 'SwapTotal: 4194304 kB\n' > "$T/meminfo"; : > "$OUT"; wng_swap_check; grep -q '^OK Swap: 4096 MiB' "$OUT"; t $(( $? == 0 )) "Swap vorhanden → ok"

# ---- Sicherheitsupdates: nur Sicherheit
wng_upgrades_text > "$T/upg"
grep -q '^#clear Unattended-Upgrade::Allowed-Origins;' "$T/upg" && grep -q 'distro_codename}-security' "$T/upg" && ! grep -qE '(-updates|-proposed|-backports)' "$T/upg" && grep -q 'Automatic-Reboot "false"' "$T/upg"
t $(( $? == 0 )) "unattended-upgrades: nur -security, kein -updates/-backports, kein automatischer Neustart"
# Regression: Allowed-Origins verlangt „origin:archiv“ – ein Eintrag ohne „:“ (z. B. „origin=Debian,…“) lässt unattended-upgrade abbrechen
# („Unable to parse“ → gar keine Updates); Debians Origins-Pattern („label=Debian“ = Punkt-Releases) muss ebenfalls geleert werden
grep -q '^#clear Unattended-Upgrade::Origins-Pattern;' "$T/upg"; t $(( $? == 0 )) "unattended-upgrades: auch Debians Origins-Pattern wird geleert"
n=$(awk '/^Unattended-Upgrade::Allowed-Origins *\{/ {b=1; next} b && /^\};/ {b=0} b && /"/ && !/:/' "$T/upg" | wc -l)
is "$n" "0" "unattended-upgrades: kein Allowed-Origins-Eintrag ohne „:“ (sonst bricht unattended-upgrade ab)"
n=$(awk '/^Unattended-Upgrade::Origins-Pattern *\{/ {b=1; next} b && /^\};/ {b=0} b && /"/ && tolower($0) !~ /security/' "$T/upg" | wc -l)
is "$n" "0" "unattended-upgrades: jedes Origins-Pattern nur für Sicherheitsquellen"
if command -v apt-config >/dev/null 2>&1; then
    mkdir -p "$T/apt"; cp "$T/upg" "$T/apt/52x"
    # Vorgaben wie in Ubuntus (Allowed-Origins) und Debians (Origins-Pattern) 50unattended-upgrades
    printf 'Unattended-Upgrade::Allowed-Origins { "${distro_id}:${distro_codename}-updates"; "${distro_id}:${distro_codename}"; };\nUnattended-Upgrade::Origins-Pattern { "origin=Debian,codename=${distro_codename},label=Debian"; "origin=Debian,codename=${distro_codename}-updates"; };\n' > "$T/apt/50x"
    d=$(apt-config -c "$T/apt/50x" -c "$T/apt/52x" dump 2>/dev/null)
    n=$(grep -c 'Allowed-Origins::' <<<"$d" || true)
    is "$n" "0" "apt-config: #clear verwirft alle Allowed-Origins der Distribution"
    n=$(grep -cE 'Origins-Pattern::.*(label=Debian"|-updates)' <<<"$d" || true)
    is "$n" "0" "apt-config: #clear verwirft Debians label=Debian/-updates"
    n=$(grep -c 'Origins-Pattern::.*-security' <<<"$d" || true)
    t $(( n >= 3 )) "apt-config: Sicherheitsquellen bleiben ($n Einträge)"
fi

# ---- YAML-Prüfung
FQ=node2.example.org; PN=https://panel.example.org
TOK=SECRETTOKENVALUE0123456789abcdefghijklmnopqrstuvwxyzABCDEF; TID=AbCdEfGh12345678
good_yaml() {
    cat <<EOF
debug: false
app_name: Pelican
uuid: 11111111-2222-3333-4444-555555555555
token_id: $TID
token: $TOK
api:
  host: 0.0.0.0
  port: ${API_PORT:-8080}
  ssl:
    enabled: ${SSL_ON:-true}
    cert: ${CERT:-/etc/letsencrypt/live/$FQ/fullchain.pem}
    key: ${KEY:-/etc/letsencrypt/live/$FQ/privkey.pem}
  upload_limit: 100
system:
  data: /var/lib/pelican/volumes
  sftp:
    bind_port: ${SFTP_PORT:-2022}
allowed_mounts: []
allowed_origins:
  - '*'
remote: '${REMOTE:-https://panel.example.org}'
EOF
}
good_yaml > "$T/ok.yml"
r=$(wng_yaml_check "$FQ" "$PN" < "$T/ok.yml"); is "$r" "OK 8080 2022" "YAML: gültige Panel-Konfiguration"
API_PORT=9090 SFTP_PORT=2200 good_yaml > "$T/p.yml"; is "$(wng_yaml_check "$FQ" "$PN" < "$T/p.yml")" "OK 9090 2200" "YAML: andere Ports werden gelesen"
REMOTE='https://PANEL.example.org:443/' good_yaml > "$T/r.yml"; is "$(wng_yaml_check "$FQ" "$PN" < "$T/r.yml")" "OK 8080 2022" "YAML: remote gleichwertig (Groß/Klein, :443, Schrägstrich)"
REMOTE='https://evil.example.net' good_yaml > "$T/bad1.yml"; r=$(wng_yaml_check "$FQ" "$PN" < "$T/bad1.yml"); rc=$?
t $(( rc != 0 )) "YAML: falsche Panel-URL abgelehnt"; [[ "$r" == "ERR Feld 'remote' zeigt auf https://evil.example.net, erwartet wird das Panel https://panel.example.org"* ]]; t $(( $? == 0 )) "YAML: Meldung nennt beide Panel-URLs ($r)"
REMOTE='http://panel.example.org' good_yaml > "$T/bad2.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bad2.yml"; t $(( $? == 0 )) "YAML: remote ohne HTTPS abgelehnt"
SSL_ON=false good_yaml > "$T/bad3.yml"; r=$(wng_yaml_check "$FQ" "$PN" < "$T/bad3.yml"); t $(( $? != 0 )) "YAML: api.ssl.enabled=false abgelehnt"; [[ "$r" == *"api.ssl.enabled"* ]]; t $(( $? == 0 )) "YAML: Meldung nennt api.ssl.enabled"
CERT=/etc/letsencrypt/live/anders.example.org/fullchain.pem good_yaml > "$T/bad4.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bad4.yml"; t $(( $? == 0 )) "YAML: Zertifikatspfad eines anderen FQDN abgelehnt"
KEY=/tmp/privkey.pem good_yaml > "$T/bad5.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bad5.yml"; t $(( $? == 0 )) "YAML: Schlüsselpfad außerhalb von /etc/letsencrypt/live/<fqdn> abgelehnt"
API_PORT=70000 good_yaml > "$T/bad6.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bad6.yml"; t $(( $? == 0 )) "YAML: Port > 65535 abgelehnt"
API_PORT=2022 good_yaml > "$T/bad7.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bad7.yml"; t $(( $? == 0 )) "YAML: API- und SFTP-Port gleich abgelehnt"
grep -v '^token:' "$T/ok.yml" > "$T/bad8.yml"; r=$(wng_yaml_check "$FQ" "$PN" < "$T/bad8.yml"); t $(( $? != 0 )) "YAML: ohne token abgelehnt"; [[ "$r" == *"'token'"* ]]; t $(( $? == 0 )) "YAML: Meldung nennt das Feld"
for f in uuid token_id remote; do grep -v "^$f:" "$T/ok.yml" > "$T/m.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/m.yml"; t $(( $? == 0 )) "YAML: ohne $f abgelehnt"; done
sed 's/^uuid: .*/uuid: kein-uuid/' "$T/ok.yml" > "$T/bad9.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bad9.yml"; t $(( $? == 0 )) "YAML: uuid ohne UUID-Form abgelehnt"
sed 's/^token: .*/token: kurz/' "$T/ok.yml" > "$T/bad10.yml"; r=$(wng_yaml_check "$FQ" "$PN" < "$T/bad10.yml"); t $(( $? != 0 )) "YAML: zu kurzer Token abgelehnt"; [[ "$r" != *kurz* ]]; t $(( $? == 0 )) "YAML: Token-Wert steht nicht in der Meldung"
printf 'debug: false\n\tuuid: x\n' > "$T/tab.yml"; r=$(wng_yaml_check "$FQ" "$PN" < "$T/tab.yml"); t $(( $? != 0 )) "kaputte YAML: Tabulator"; [[ "$r" == *Tabulator* ]]; t $(( $? == 0 )) "kaputte YAML: Meldung nennt Tabulatoren"
{ head -3 "$T/ok.yml"; echo "das ist keine yaml"; tail -n +4 "$T/ok.yml"; } > "$T/junk.yml"; r=$(wng_yaml_check "$FQ" "$PN" < "$T/junk.yml"); t $(( $? != 0 )) "kaputte YAML: Zeile ohne „Schlüssel: Wert“"; [[ "$r" == "ERR Zeile 4:"* && "$r" != *"keine yaml"* ]]; t $(( $? == 0 )) "kaputte YAML: nur die Zeilennummer, nie der Inhalt ($r)"
sed "s/^app_name: .*/app_name: 'offen/" "$T/ok.yml" > "$T/quote.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/quote.yml"; t $(( $? == 0 )) "kaputte YAML: Anführungszeichen nicht geschlossen"
sed 's/^allowed_mounts: .*/allowed_mounts: [1, 2/' "$T/ok.yml" > "$T/br.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/br.yml"; t $(( $? == 0 )) "kaputte YAML: Klammer nicht geschlossen"
sed 's/^  host: .*/    host: 0.0.0.0/' "$T/ok.yml" > "$T/ind.yml"; good_yaml | sed 's/^debug: false/debug: false\n    extra: 1/' > "$T/ind2.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/ind2.yml"; t $(( $? == 0 )) "kaputte YAML: unerwartet eingerückt"
good_yaml | sed 's/$/\r/' > "$T/crlf.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/crlf.yml"; t $(( $? == 0 )) "kaputte YAML: Windows-Zeilenenden abgelehnt"
printf '\x00\x01\x02binary' > "$T/bin.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/bin.yml"; t $(( $? == 0 )) "kaputte YAML: Binärdaten abgelehnt"
head -c 70000 /dev/zero | tr '\0' 'a' > "$T/big.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/big.yml"; t $(( $? == 0 )) "kaputte YAML: größer als 64 KiB abgelehnt"
: > "$T/empty.yml"; fails wng_yaml_check "$FQ" "$PN" < "$T/empty.yml"; t $(( $? == 0 )) "kaputte YAML: leer abgelehnt"
for f in "$T"/bad*.yml "$T"/m.yml "$T"/junk.yml "$T"/tab.yml; do out=$(wng_yaml_check "$FQ" "$PN" < "$f"); [[ "$out" != *"$TOK"* && "$out" != *"$TID"* ]] || { t 0 "YAML: Token/Token-ID in der Ausgabe ($f)"; }; done
t 1 "YAML: kein Token und keine Token-ID in irgendeiner Fehlermeldung"
out=$(wng_yaml_check "$FQ" "$PN" < "$T/ok.yml"); [[ "$out" != *"$TOK"* && "$out" != *"$TID"* ]]; t $(( $? == 0 )) "YAML: auch bei Erfolg kein Token in der Ausgabe"

# ---- wng_config: schreiben, sichern, ablehnen
export WNG_CHECK_WAIT=0   # Wartezeit der Lauf-Prüfung nach dem Neustart (sonst 10 s)
HAS_SYSTEMD=1; is_active() { return 1; }; svc() { echo "svc $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; return 0; }
wng_firewall() { echo "wng_firewall" >> "$LOG"; }
WNG_FQDN=$FQ; WNG_PANEL=$PN; WNG_API=8080; WNG_SFTP=2022; mkdir -p "$WNG_LE_LIVE/$FQ"; : > "$WNG_LE_LIVE/$FQ/fullchain.pem"; echo x > "$WNG_LE_LIVE/$FQ/fullchain.pem"; echo x > "$WNG_LE_LIVE/$FQ/privkey.pem"
printf "WNG_FQDN='%s'\n" "$FQ" > "$WNG_CONF"; chmod 640 "$WNG_CONF"
: > "$OUT"; : > "$LOG"; WNG_O_FILE=$T/ok.yml
( wng_config ) > "$T/cfg.out" 2>&1; rc=$?; t $(( rc == 0 )) "wings config --datei: gültige Konfiguration angenommen (rc=$rc)"
[ "$(stat -c %a "$WNG_YML")" = 600 ] && cmp -s "$WNG_YML" "$T/ok.yml"; t $(( $? == 0 )) "Konfiguration: 0600 und unverändert übernommen"
grep -q 'systemctl restart pelican-wings' "$LOG"; t $(( $? == 0 )) "Konfiguration: Wings wird neu gestartet (mit Zertifikat)"
! grep -qF "$TOK" "$T/cfg.out" "$OUT" "$LOG" && ! grep -qF "$TID" "$T/cfg.out" "$OUT" "$LOG"; t $(( $? == 0 )) "Token weder in Ausgabe noch im Protokoll noch in Befehlen"
[ -z "$(ls -A "$T/pelican" | grep -v '^config.yml$' | grep -v '^backups$' || true)" ]; t $(( $? == 0 )) "keine temporären Dateien übrig"
# gleiche Konfiguration nochmal: keine .alt-Kopie; geänderte: alte wird gesichert (0600)
( wng_config ) >/dev/null 2>&1; [ -z "$(ls "$T/pelican" | grep 'alt-' || true)" ]; t $(( $? == 0 )) "gleiche Konfiguration: keine Sicherungskopie"
API_PORT=9090 good_yaml > "$T/new.yml"; WNG_O_FILE=$T/new.yml; : > "$LOG"; ( wng_config ) >"$T/cfg2.out" 2>&1; rc=$?
t $(( rc == 0 )) "geänderte Konfiguration angenommen"; alt=$(ls "$T/pelican" | grep 'config.yml.alt-' | head -1); [ -n "$alt" ] && [ "$(stat -c %a "$T/pelican/$alt")" = 600 ] && cmp -s "$T/pelican/$alt" "$T/ok.yml"
t $(( $? == 0 )) "alte Konfiguration als config.yml.alt-<Zeit> gesichert (0600)"
grep -q '^wng_firewall' "$LOG"; t $(( $? == 0 )) "geänderter Port → Firewall wird angepasst"
# abgelehnt: unverändert
before=$(sha256sum "$WNG_YML" | cut -d' ' -f1); n_before=$(ls -A "$T/pelican" | wc -l); : > "$LOG"
WNG_O_FILE=$T/bad1.yml; ( wng_config ) >"$T/cfg3.out" 2>&1; rc=$?; t $(( rc != 0 )) "falsche Panel-URL: Konfiguration abgelehnt"
grep -q 'Konfiguration abgelehnt: Feld .remote. zeigt auf https://evil.example.net' "$OUT"; t $(( $? == 0 )) "falsche Panel-URL: klare Meldung"
[ "$(sha256sum "$WNG_YML" | cut -d' ' -f1)" = "$before" ] && [ "$(ls -A "$T/pelican" | wc -l)" = "$n_before" ] && ! grep -q 'restart' "$LOG"; t $(( $? == 0 )) "abgelehnt: Datei unverändert, nichts übrig, kein Neustart"
for f in junk tab crlf bin empty; do WNG_O_FILE=$T/$f.yml; ( wng_config ) >/dev/null 2>&1; rc=$?; [ "$rc" != 0 ] && [ "$(sha256sum "$WNG_YML" | cut -d' ' -f1)" = "$before" ]; t $(( $? == 0 )) "kaputte Konfiguration ($f): abgelehnt, Datei unverändert"; done
WNG_O_FILE=$T/nicht-da.yml; ( wng_config ) >/dev/null 2>&1; t $(( $? != 0 )) "Datei fehlt: abgelehnt"
ln -s "$T/ok.yml" "$T/link.yml"; WNG_O_FILE=$T/link.yml; ( wng_config ) >/dev/null 2>&1; t $(( $? != 0 )) "Verknüpfung als --datei: abgelehnt"
WNG_O_FILE=; ( wng_config < "$T/ok.yml" ) >/dev/null 2>&1; t $(( $? == 0 )) "Konfiguration von stdin"
( wng_config < "$T/bad1.yml" ) >/dev/null 2>&1; t $(( $? != 0 )) "Konfiguration von stdin: falsche Panel-URL abgelehnt"
# Lauf-Prüfung nach dem Neustart: läuft → ok; läuft nicht → letzte Fehlerzeile (ohne Token), bei HTTP/404 der Hinweis
systemctl() { echo "systemctl $*" >> "$LOG"; [ "${1:-}" = is-active ] && return "${WNG_ACTIVE_RC:-0}"; return 0; }
journalctl() { echo "journalctl $*" >> "$LOG"; printf '%s\n' 'INFO starting' 'ERROR failed to fetch configuration token=SECRETTOKENVALUE12345 from panel: HTTP/404 Not Found' ; }
WNG_ACTIVE_RC=0; : > "$OUT"; : > "$LOG"; ( wng_config < "$T/ok.yml" ) >"$T/cfg5.out" 2>&1; grep -q '^OK Wings läuft nach dem Neustart' "$OUT" && ! grep -q 'journalctl' "$LOG"; t $(( $? == 0 )) "wings config: Dienst läuft nach dem Neustart → OK-Meldung, kein Journal gelesen"
WNG_ACTIVE_RC=3; : > "$OUT"; : > "$LOG"; ( wng_config < "$T/ok.yml" ) >"$T/cfg6.out" 2>&1
grep -q '^WARN Wings läuft nach dem Neustart nicht – letzte Fehlerzeile: .*HTTP/404' "$OUT" && grep -q 'journalctl -u pelican-wings' "$LOG"; t $(( $? == 0 )) "wings config: Dienst läuft nicht → letzte Fehlerzeile aus journalctl"
! grep -q 'SECRETTOKENVALUE12345' "$OUT" "$T/cfg6.out"; t $(( $? == 0 )) "Fehlerzeile ohne Token-Wert"
grep -q '^WARN token_id/uuid passen nicht zum Knoten im Panel – Konfiguration frisch aus dem Panel kopieren' "$OUT"; t $(( $? == 0 )) "HTTP/404 → Hinweis: token_id/uuid passen nicht zum Knoten"
journalctl() { printf '%s\n' 'ERROR bind: address already in use'; }; : > "$OUT"; ( wng_config < "$T/ok.yml" ) >/dev/null 2>&1
grep -q 'address already in use' "$OUT" && ! grep -q 'token_id/uuid' "$OUT"; t $(( $? == 0 )) "andere Fehler: Zeile ja, 404-Hinweis nein"
unset -f journalctl; WNG_ACTIVE_RC=0; systemctl() { echo "systemctl $*" >> "$LOG"; return 0; }
rm -f "$WNG_LE_LIVE/$FQ/fullchain.pem"; : > "$LOG"; ( wng_config < "$T/ok.yml" ) >"$T/cfg4.out" 2>&1; grep -q '^WARN Wings startet erst mit Zertifikat' "$OUT" && ! grep -q 'restart' "$LOG"; t $(( $? == 0 )) "ohne Zertifikat: Konfiguration ja, Wings-Start erst mit Zertifikat (keine Absturzschleife)"
echo x > "$WNG_LE_LIVE/$FQ/fullchain.pem"
# Befehlszeile enthält die Konfiguration nie: wng_config nimmt keine Argumente für Inhalte
! grep -nE 'wng_config[^(]*\$[0-9@*]' "$REPO/server/module/69-wings.sh" | grep -v '^.*#' >/dev/null; t $(( $? == 0 )) "wng_config liest den Inhalt nie aus Argumenten"
unset -f wng_firewall systemctl svc is_active; eval "$(root_block wings)"   # echte Funktionen wieder laden (die Attrappe hat wng_firewall überdeckt)
WNG_FQDN=$FQ; WNG_PANEL=$PN; wng_load

# ---- Hooks: Port 80 nur für ACME, nur die eigene Regel
cat > "$T/bin/ufw" <<'EOF'
#!/bin/bash
S=${UFW_STATE:?}; mkdir -p "$S"; touch "$S/rules" "$S/calls"; [ -f "$S/active" ] || echo no > "$S/active"; [ -f "$S/default" ] || echo allow > "$S/default"
echo "ufw $*" >> "$S/calls"
a=("$@"); [ "${a[0]:-}" = --force ] && a=("${a[@]:1}")
case "${a[0]:-}" in
    enable) echo yes > "$S/active" ;;
    disable) echo no > "$S/active" ;;
    default) [ "${a[2]:-}" = incoming ] && echo "${a[1]}" > "$S/default" ;;
    allow) shift; spec=(); c=""; while [ $# -gt 0 ]; do if [ "$1" = comment ]; then c=$2; shift 2; else spec+=("$1"); shift; fi; done
           [ -n "${UFW_FAIL_PORT:-}" ] && [ "${spec[*]}" = "$UFW_FAIL_PORT/tcp" ] && exit 1
           s="allow ${spec[*]}"; awk -v s="$s" '{x = $0; sub(/ comment .*/, "", x); if (x == s) f = 1} END {exit !f}' "$S/rules" && { echo "Skipping adding existing rule"; exit 0; }
           echo "$s${c:+ comment '$c'}" >> "$S/rules" ;;
    delete) shift; s="$*"; awk -v s="$s" '{x = $0; sub(/ comment .*/, "", x); if (x != s) print}' "$S/rules" > "$S/rules.n"; mv "$S/rules.n" "$S/rules" ;;
    show) echo "Added user rules (see 'ufw status' for running firewall):"; sed 's/^/ufw /' "$S/rules" ;;
    status) if [ "$(cat "$S/active")" = yes ]; then m="Status: active"; [ "${a[1]:-}" = verbose ] && m+=$'\n'"Default: $(cat "$S/default") (incoming), allow (outgoing), disabled (routed)"
                m+=$'\n\n'"To                         Action      From"$'\n'"--                         ------      ----"
                r=$(sed -n 's/^allow \([^ ]*\).*/\1                      ALLOW       Anywhere/p' "$S/rules"); [ -z "$r" ] || m+=$'\n'"$r"
                printf '%s\n' "$m"   # alles in einem Schreibvorgang: „ufw status | head -n 1“ bekommt unter pipefail kein SIGPIPE
            else echo "Status: inactive"; fi ;;
esac
exit 0
EOF
chmod +x "$T/bin/ufw"; for f in iptables ip6tables; do printf '#!/bin/sh\nexit 1\n' > "$T/bin/$f"; chmod +x "$T/bin/$f"; done   # Funktionsebene: nie die echte Firewall des Prüfsystems anfassen
export UFW_STATE=$T/ufw; mkdir -p "$UFW_STATE"; echo yes > "$UFW_STATE/active"
PATH="$T/bin:$PATH"
FQDN_SAVE=$WNG_FQDN
export WNG_ACME_MARK=$T/state/acme.opened; MARK=/var/lib/ghostnode/wings-acme.opened
# Hooks laufen als „sh“ mit festem Merker-Pfad: Pfad für den Test umlenken
for k in pre post; do wng_hook_text "$k" | sed "s#$MARK#$WNG_ACME_MARK#" > "$T/hook-$k.sh"; done
mkdir -p "$T/state"; : > "$UFW_STATE/rules"
sh "$T/hook-pre.sh"; grep -q "^allow 80/tcp comment 'gn-wings-acme'" "$UFW_STATE/rules" && [ -e "$WNG_ACME_MARK" ]; t $(( $? == 0 )) "pre-Hook: Port 80 geöffnet (eigene Regel + Merker)"
sh "$T/hook-post.sh"; ! grep -q '80/tcp' "$UFW_STATE/rules" && [ ! -e "$WNG_ACME_MARK" ]; t $(( $? == 0 )) "post-Hook: Port 80 wieder zu, Merker weg"
echo "allow 80/tcp comment 'HTTP der Besitzerin'" > "$UFW_STATE/rules"; : > "$UFW_STATE/calls"
sh "$T/hook-pre.sh"; sh "$T/hook-post.sh"; grep -q "HTTP der Besitzerin" "$UFW_STATE/rules" && [ ! -e "$WNG_ACME_MARK" ] && ! grep -q 'delete' "$UFW_STATE/calls"; t $(( $? == 0 )) "schon offener Port 80 (eigene Regel): Hooks fassen ihn nie an"
echo no > "$UFW_STATE/active"; : > "$UFW_STATE/rules"; sh "$T/hook-pre.sh"; [ ! -s "$UFW_STATE/rules" ]; t $(( $? == 0 )) "ufw aus: pre-Hook öffnet nichts"
echo yes > "$UFW_STATE/active"
dh=$(wng_hook_text deploy); grep -q "RENEWED_LINEAGE\" = \"$WNG_LE_LIVE/$WNG_FQDN\"" <<<"$dh" && grep -q 'try-restart pelican-wings' <<<"$dh"; t $(( $? == 0 )) "deploy-Hook: nur für dieses Zertifikat, Wings neu starten"
for k in pre post deploy; do wng_hook_text "$k" > "$T/h-$k.sh"; sh -n "$T/h-$k.sh"; t $(( $? == 0 )) "Hook $k: Syntax"; done
WNG_FQDN=$FQDN_SAVE
# wng_acme_open/close (Verlängerung beim Erstlauf)
: > "$UFW_STATE/rules"; rm -f "$WNG_ACME_MARK"; wng_acme_open; grep -q '^allow 80/tcp' "$UFW_STATE/rules" && [ -e "$WNG_ACME_MARK" ]; t $(( $? == 0 )) "wng_acme_open: Port 80 auf, Merker"
wng_acme_close; ! grep -q '80/tcp' "$UFW_STATE/rules" && [ ! -e "$WNG_ACME_MARK" ]; t $(( $? == 0 )) "wng_acme_close: Port 80 zu, Merker weg"
echo "allow 80/tcp comment 'eigene'" > "$UFW_STATE/rules"; wng_acme_open; wng_acme_close; grep -q eigene "$UFW_STATE/rules"; t $(( $? == 0 )) "schon offener Port 80 bleibt offen (nicht unsere Regel)"
: > "$UFW_STATE/rules"

# ---- Firewall (Funktionsebene): SSH vor dem Einschalten, Aussperr-Schutz
WNG_API=8080; WNG_SFTP=2022; PEL_WINGS_API=8080; PEL_WINGS_SFTP=2022; FW_PROT_CACHE=""
wng_ssh_ports() { echo 2222; echo 2299; }
setup_docker_fw() { echo "setup_docker_fw" >> "$LOG"; }
command() { if [ "${1:-}" = -v ] && [ "${2:-}" = docker ]; then return 0; fi; builtin command "$@"; }
rm -f "$FW_RULES"; echo no > "$UFW_STATE/active"; : > "$UFW_STATE/rules"; : > "$UFW_STATE/calls"; : > "$OUT"; : > "$LOG"
SSH_CONNECTION="1.2.3.4 50000 5.6.7.8 2299"; WNG_PORTS=25565-25600,27015-27030
( wng_firewall ) > "$T/fw1.out" 2>&1; rc=$?; t $(( rc == 0 )) "Firewall: Einrichtung ok (rc=$rc)"
c=$UFW_STATE/calls
i_ssh=$(grep -n 'allow 2222/tcp' "$c" | head -1 | cut -d: -f1); i_ssh2=$(grep -n 'allow 2299/tcp' "$c" | head -1 | cut -d: -f1); i_en=$(grep -n 'enable' "$c" | head -1 | cut -d: -f1); i_def=$(grep -n 'default deny incoming' "$c" | head -1 | cut -d: -f1)
[ -n "$i_ssh" ] && [ -n "$i_ssh2" ] && [ -n "$i_en" ] && [ "$i_ssh" -lt "$i_en" ] && [ "$i_ssh2" -lt "$i_en" ] && [ "$i_ssh" -lt "$i_def" ]; t $(( $? == 0 )) "Firewall: alle SSH-Ports sind erlaubt, BEVOR eingehend gesperrt und ufw eingeschaltet wird"
grep -q '^allow 8080/tcp' "$UFW_STATE/rules" && grep -q '^allow 2022/tcp' "$UFW_STATE/rules"; t $(( $? == 0 )) "Firewall: Wings-API 8080 und SFTP 2022 erlaubt"
! grep -qE '^allow (80|443)/' "$UFW_STATE/rules"; t $(( $? == 0 )) "Firewall: Port 80/443 nicht dauerhaft offen"
is "$(cat "$UFW_STATE/default")" "deny" "Firewall: eingehend standardmäßig gesperrt"
grep -q '^allow 25565:25600/tcp comment' "$UFW_STATE/rules" && grep -q '^allow 25565:25600/udp comment' "$UFW_STATE/rules" && grep -q '^allow 27015:27030/udp comment' "$UFW_STATE/rules"; t $(( $? == 0 )) "Firewall: Spiel-Ports 25565-25600 und 27015-27030 (tcp + udp) über ghostnode firewall"
grep -qx "both 25565-25600 any manual Wings Spiele" "$FW_RULES" && grep -qx "both 27015-27030 any manual Wings Spiele" "$FW_RULES"; t $(( $? == 0 )) "Firewall: Spiel-Ports als manuelle Regeln in firewall.rules"
grep -q '^setup_docker_fw' "$LOG"; t $(( $? == 0 )) "Firewall: Docker-Kette (DOCKER-USER) wie auf Node 1 eingerichtet"
# erneut: keine Doppelten, Ports ändern ersetzt nur die Wings-Regeln, fremde Regeln bleiben
printf 'tcp 7000 any manual Eigene Regel\n' | cat - <(fw_rules_read) | fw_rules_write
WNG_PORTS=30000-30010; ( wng_firewall ) >/dev/null 2>&1
grep -qx "tcp 7000 any manual Eigene Regel" "$FW_RULES" && ! grep -q '25565' "$FW_RULES" && grep -qx "both 30000-30010 any manual Wings Spiele" "$FW_RULES"; t $(( $? == 0 )) "Firewall: neue --ports ersetzen nur die Wings-Spiele-Regeln, eigene Regel bleibt"
! grep -q '25565' "$UFW_STATE/rules" && grep -q '^allow 30000:30010/tcp' "$UFW_STATE/rules"; t $(( $? == 0 )) "Firewall: alte Spiel-Ports in ufw geschlossen, neue offen"
[ "$(grep -c "allow 2222/tcp" "$UFW_STATE/rules")" = 1 ]; t $(( $? == 0 )) "Firewall: Wiederholung legt keine doppelten Regeln an"
# Aussperr-Schutz: SSH-Regel lässt sich nicht anlegen → Abbruch VOR dem Einschalten
echo no > "$UFW_STATE/active"; : > "$UFW_STATE/rules"; : > "$UFW_STATE/calls"; echo allow > "$UFW_STATE/default"
( UFW_FAIL_PORT=2222 wng_firewall ) >"$T/fw2.out" 2>&1; rc=$?; t $(( rc != 0 )) "Aussperr-Schutz: SSH-Regel fehlgeschlagen → Abbruch"
! grep -q 'enable' "$UFW_STATE/calls" && [ "$(cat "$UFW_STATE/active")" = no ] && [ "$(cat "$UFW_STATE/default")" = allow ]; t $(( $? == 0 )) "Aussperr-Schutz: ufw nicht eingeschaltet, Standard nicht auf „sperren“ gestellt"
# Port der laufenden Sitzung nicht in der Liste → ergänzt wird er nicht still, sondern geprüft (hier: Liste enthält ihn)
wng_ssh_ports() { echo 2222; }; SSH_CONNECTION="1.2.3.4 50000 5.6.7.8 2299"; echo no > "$UFW_STATE/active"; : > "$UFW_STATE/rules"; : > "$UFW_STATE/calls"
( wng_firewall ) >"$T/fw3.out" 2>&1; rc=$?; t $(( rc != 0 )) "Aussperr-Schutz: Port der laufenden SSH-Sitzung nicht freigegeben → Abbruch"
! grep -q 'enable' "$UFW_STATE/calls"; t $(( $? == 0 )) "Aussperr-Schutz: dann nie eingeschaltet"
unset SSH_CONNECTION; unset -f wng_ssh_ports setup_docker_fw command; eval "$(root_block wings)"; WNG_FQDN=$FQ; WNG_PANEL=$PN; wng_load

# ---- DNS-Sekundär (ns2, Knot) auf dem Wings-Knoten: 53 bleibt/wird offen, update pflegt ihn, check prüft ihn
dns_installed() { [ "${DNS_ON:-0}" = 1 ]; }; dns_update() { echo "dns_update" >> "$LOG"; }
is_active() { [ "$1" = knot ] && [ "${KNOT_UP:-1}" = 1 ]; }
wng_ssh_ports() { echo 2222; }; setup_docker_fw() { :; }; SSH_CONNECTION="1.2.3.4 5 6.7.8.9 2222"
DNS_ON=1; echo no > "$UFW_STATE/active"; : > "$UFW_STATE/rules"; : > "$UFW_STATE/calls"; WNG_PORTS=25565-25600; ( wng_firewall ) >/dev/null 2>&1
grep -q "^allow 53 comment 'DNS (Knot)'" "$UFW_STATE/rules"; t $(( $? == 0 )) "DNS-Sekundär: Wings-Firewall setzt 53 (udp+tcp) mit"
a=$(grep -n 'allow 53' "$UFW_STATE/calls" | head -1 | cut -d: -f1); b=$(grep -n 'enable' "$UFW_STATE/calls" | head -1 | cut -d: -f1); [ "$a" -lt "$b" ]; t $(( $? == 0 )) "DNS-Sekundär: 53 steht vor dem Einschalten in ufw"
WNG_PORTS=30000-30010; ( wng_firewall ) >/dev/null 2>&1; grep -q "^allow 53 comment 'DNS (Knot)'" "$UFW_STATE/rules" && ! grep -q '25565' "$UFW_STATE/rules"; t $(( $? == 0 )) "DNS-Sekundär: Ports ändern/abgleichen entfernt 53 nie"
: > "$LOG"; ( wng_dns_update ) >/dev/null 2>&1; grep -q '^dns_update' "$LOG"; t $(( $? == 0 )) "update: eingerichteter DNS-Sekundär wird mitgepflegt (dns_update)"
DNS_ON=0; : > "$LOG"; ( wng_dns_update ) >/dev/null 2>&1; ! grep -q 'dns_update' "$LOG"; t $(( $? == 0 )) "ohne DNS: nichts zu tun"
DNS_ON=1; : > "$OUT"; wng_check_dns; grep -q '^OK DNS-Sekundär (Knot) läuft' "$OUT" && grep -q '^OK DNS: Port 53' "$OUT"; t $(( $? == 0 )) "check: Knot läuft + 53 offen → ok"
KNOT_UP=0; : > "$OUT"; wng_check_dns; grep -q '^FAIL DNS-Sekundär (Knot) läuft nicht' "$OUT"; t $(( $? == 0 )) "check: Knot aus → Fehler"; KNOT_UP=1
echo "yes" > "$UFW_STATE/active"; : > "$UFW_STATE/rules"; : > "$OUT"; wng_check_dns; grep -q '^FAIL DNS: Port 53 in ufw nicht offen' "$OUT"; t $(( $? == 0 )) "check: 53 fehlt in ufw → Fehler"
unset -f dns_installed dns_update is_active wng_ssh_ports setup_docker_fw; unset SSH_CONNECTION; eval "$(root_block wings)"; WNG_FQDN=$FQ; WNG_PANEL=$PN; wng_load

# ---- Backup-Hook
CONF_DIR=$T/etc/ghostnode; wng_backup_hook; [ "$(stat -c %a "$CONF_DIR/backup.d/wings.sh")" = 640 ]; t $(( $? == 0 )) "Backup-Hook: 0640"
grep -q 'tar -czf "\$W/wings-konfig.tar.gz" -C /etc pelican' "$CONF_DIR/backup.d/wings.sh" && ! grep -q 'volumes' "$CONF_DIR/backup.d/wings.sh"; t $(( $? == 0 )) "Backup-Hook: sichert /etc/pelican (Konfiguration), nicht die Spielserver-Daten"
( W=$T/work; mkdir -p "$W"; mkdir -p "$T/fakeetc/pelican"; echo cfg > "$T/fakeetc/pelican/config.yml"; sed "s#-C /etc pelican#-C $T/fakeetc pelican#; s#-d /etc/pelican #-d $T/fakeetc/pelican #" "$CONF_DIR/backup.d/wings.sh" > "$T/hook.sh"; . "$T/hook.sh"; l=$(tar -tzf "$W/wings-konfig.tar.gz"); grep -q 'pelican/config.yml' <<<"$l" ); t $(( $? == 0 )) "Backup-Hook: Archiv enthält die Wings-Konfiguration"

# ---- eine Quelle der Wahrheit für Wings (Version + SHA-256 + Docker-Schlüssel): nichts davon steht in 69-wings.sh
! grep -qE '[0-9a-f]{64}' "$REPO/server/module/69-wings.sh"; t $(( $? == 0 )) "69-wings.sh enthält keine eigene SHA-256 (Pins nur in 30-pelican.sh)"
! grep -qE 'v[0-9]+\.[0-9]+\.[0-9]+' "$REPO/server/module/69-wings.sh"; t $(( $? == 0 )) "69-wings.sh enthält keine eigene Wings-Version"
! grep -qE '[0-9A-F]{40}' "$REPO/server/module/69-wings.sh"; t $(( $? == 0 )) "69-wings.sh enthält keinen eigenen Schlüssel-Fingerabdruck"
grep -q 'pel_wings$' "$REPO/server/module/69-wings.sh" && grep -q 'pel_docker$' "$REPO/server/module/69-wings.sh" && grep -q 'pel_arch_set' "$REPO/server/module/69-wings.sh"; t $(( $? == 0 )) "Wings-Knoten nutzt pel_wings/pel_docker/pel_arch_set aus gn-pelican"
grep -q '^PEL_WINGS_SHA256_AMD64=[0-9a-f]\{64\}$' "$REPO/server/module/30-pelican.sh" && grep -q '^PEL_WINGS_SHA256_ARM64=[0-9a-f]\{64\}$' "$REPO/server/module/30-pelican.sh"; t $(( $? == 0 )) "Pins für amd64 und arm64 in 30-pelican.sh"
grep -q 'case "$a" in --fqdn=\*|--panel=\*|--ports=\*|--email=\*|--datei=\*) case "$CMD" in install|update) continue' "$SCRIPT"; t $(( $? == 0 )) "Optionen --fqdn/--panel/--ports/--email/--datei im Einstieg (install/update; wings über die eigene Liste)"
grep -q 'wng_only && wng_route\|if wng_only; then wng_route; fi' "$SCRIPT"; t $(( $? == 0 )) "Einstieg: reiner Wings-Knoten wird vor der normalen Verteilung abgefangen"
grep -q '^  wings \[status' "$REPO/server/ghostnode-root.sh" && grep -q 'install --rolle=wings' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Hilfe nennt wings und install --rolle=wings"
grep -q '\[ "\$prev" = wings \]' "$SCRIPT" && grep -q -- '--rolle=wings' "$SCRIPT"; t $(( $? == 0 )) "Tab-Vervollständigung kennt wings und --rolle=wings"
# pgrep-Warnung beim Start (Muster > 15 Zeichen mit -x): apt_busy fragt je Name einzeln, ein Treffer = belegt
eval "$(sed -n '/^apt_busy() {/p' "$REPO/server/install.sh")"
mkdir -p "$T/pg"; printf '#!/bin/sh\necho "$*" >> "%s/pg.log"\n[ "$1" = -x ] && [ ${#2} -gt 15 ] && { echo "pgrep: pattern that searches for process name longer than 15 characters will result in zero matches" >&2; exit 2; }\n[ "$2" = "$PG_HIT" ]\n' "$T" > "$T/pg/pgrep"; chmod +x "$T/pg/pgrep"
( export PATH="$T/pg:$PATH" PG_HIT; PG_HIT=none; apt_busy 2>"$T/pg.err"; echo $? > "$T/pg.rc0"; PG_HIT=dpkg; apt_busy; echo $? > "$T/pg.rc1"; PG_HIT=unattended-upgr; apt_busy; echo $? > "$T/pg.rc2" )
[ "$(cat "$T/pg.rc0")" = 1 ] && [ "$(cat "$T/pg.rc1")" = 0 ] && [ "$(cat "$T/pg.rc2")" = 0 ] && [ ! -s "$T/pg.err" ]; t $(( $? == 0 )) "install.sh: apt_busy ohne pgrep-Warnung (Namen je einzeln ≤ 15 Zeichen), Treffer = belegt"
grep -q 'WINGS_CONF' "$REPO/server/install.sh"; t $(( $? == 0 )) "install.sh: ein Wings-Knoten bekommt beim erneuten Aufruf „update“, nie „install“"

# ====================================================================== Teil 2: ganzer Ablauf im Mount-Namespace
E2E=1
[ "$(id -u)" = 0 ] || E2E=0
unshare -m true >/dev/null 2>&1 || E2E=0
if [ "$E2E" = 0 ]; then echo "übersprungen: ganzer Ablauf im Mount-Namespace (nur als root mit unshare -m)"; echo "wings_root_test: $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]; exit; fi

# Kopie des Checkouts (root-eigen, nur root schreibt) – optional mit Attrappen-Prüfsumme statt der echten Pins
mkcopy() {   # mkcopy ZIEL [SHA]
    mkdir -p "$1"; cp -r "$REPO/server" "$1/server"; chmod -R go-w "$1/server"
    if [ -n "${2:-}" ]; then sed -i -E "s/^(PEL_WINGS_SHA256_(AMD64|ARM64))=[0-9a-f]{64}/\1=$2/" "$1/server/module/30-pelican.sh"; fi
}
FAKEBIN='FAKE-WINGS-BINARY'; FAKESHA=$(printf '%s\n' "$FAKEBIN" | sha256sum | cut -d' ' -f1)
mkcopy "$T/c-fake" "$FAKESHA"; mkcopy "$T/c-real"

# Werkzeugordner: nur echte Grundwerkzeuge + Attrappen (kein echtes apt/ufw/docker/systemctl/certbot)
E=$T/e2e; mkdir -p "$E/bin" "$E/state" "$E/ipt"
for x in bash sh awk sed grep egrep cat mkdir install chmod chown chgrp mv rm cp cmp date tr head tail cut sort uniq paste stat readlink realpath dirname basename ls mktemp id find wc \
         sha256sum tee python3 env sleep df ln touch flock tar xargs openssl dpkg hostname uname true false test seq diff du tac printf stty age gzip mount umount gpg gpgconf gpg-agent; do
    for d in /usr/bin /bin /usr/sbin /sbin /usr/local/bin; do [ -x "$d/$x" ] && [ ! -d "$d/$x" ] && { ln -sf "$d/$x" "$E/bin/$x"; break; }; done
done
mk() { cat > "$E/bin/$1"; chmod +x "$E/bin/$1"; }
cp "$T/bin/ufw" "$E/bin/ufw"
mk apt-get <<'EOF'
#!/bin/bash
echo "apt-get $*" >> "$E2E_DIR/calls.log"; case "$*" in *systemd-timesyncd*) echo systemd-timesyncd >> "$E2E_DIR/pkgs";; *docker-ce*) [ -d "$E2E_DIR/bin-nodocker" ] && cp "$E2E_DIR/docker-stub" "$E2E_DIR/bin-nodocker/docker";; esac; exit 0
EOF
mk dpkg-query <<'EOF'
#!/bin/bash
p=${@: -1}; if grep -qx "$p" "$E2E_DIR/pkgs" 2>/dev/null; then printf 'install ok installed'; else printf 'unknown ok not-installed'; exit 1; fi
EOF
mk curl <<'EOF'
#!/bin/bash
out=""; url=""; w=0
while [ $# -gt 0 ]; do case "$1" in -o) out=$2; shift 2;; -w) w=1; shift 2;; -m|--retry|--proto) shift 2;; -*) shift;; *) url=$1; shift;; esac; done
echo "curl $url" >> "$E2E_DIR/calls.log"
case "$url" in
    *checksums.txt) printf '%s  wings_linux_amd64\n%s  wings_linux_arm64\n' "$FAKESHA" "$FAKESHA" > "$out" ;;
    */wings_linux_*) printf '%s\n' "$FAKEBIN" > "$out" ;;
    https://download.docker.com/linux/*/gpg) [ -f "$E2E_DIR/docker.asc" ] && cp "$E2E_DIR/docker.asc" "$out" ;;
    https://panel.example.org*) [ "$w" = 1 ] && printf '200' ;;
    *) [ -n "$out" ] && : > "$out" ;;
esac
exit 0
EOF
mk systemctl <<'EOF'
#!/bin/bash
echo "systemctl $*" >> "$E2E_DIR/calls.log"; S=$E2E_DIR/active; mkdir -p "$S"
case "$1" in
    is-active) shift; [ "$1" = --quiet ] && shift; [ -e "$S/$1" ] ;;
    is-enabled) exit 0 ;;
    enable|start|restart|try-restart) [ "$1" = enable ] && shift && [ "$1" = --now ] && { shift; set -- start "$@"; }
        n=${@: -1}; if [ "$n" = pelican-wings ]; then [ -f /etc/pelican/config.yml ] && { : > "$S/$n"; echo pelican-wings > "$E2E_DIR/listen.8080"; }; else : > "$S/$n"; fi ;;
    stop) rm -f "$S/${@: -1}" "$E2E_DIR/listen.8080" ;;
    disable) rm -f "$S/${@: -1}" "$E2E_DIR/listen.8080" ;;
    show) exit 0 ;;
esac
exit 0
EOF
mk journalctl <<'EOF'
#!/bin/bash
echo "Dec 12 wings[1]: connecting to panel token_id=ABCDEFGHIJKL1234 token: SUPERSECRETTOKENVALUE99 ok"
EOF
mk timedatectl <<'EOF'
#!/bin/bash
[ "$1" = show ] && echo yes; exit 0
EOF
mk systemd-detect-virt <<'EOF'
#!/bin/bash
echo kvm
EOF
mk sshd <<'EOF'
#!/bin/bash
echo "sshd $*" >> "$E2E_DIR/sshd.log"; [ "$1" = -T ] && printf 'port 2222\npasswordauthentication %s\npermitrootlogin %s\n' "${E2E_SSH_PW:-yes}" "${E2E_SSH_ROOT:-yes}"; exit 0
EOF
mk ss <<'EOF'
#!/bin/bash
for a in "$@"; do case "$a" in sport*) :;; esac; done
q="$*"
if [[ "$q" =~ sport\ =\ :([0-9]+) ]]; then f=$E2E_DIR/listen.${BASH_REMATCH[1]}; [ -f "$f" ] && printf 'LISTEN 0 4096 *:%s *:* users:(("%s",pid=1,fd=3))\n' "${BASH_REMATCH[1]}" "$(cat "$f")"; exit 0; fi
printf 'LISTEN 0 128 0.0.0.0:2222 0.0.0.0:* users:(("sshd",pid=1,fd=3))\n'
EOF
mk ip <<'EOF'
#!/bin/bash
case "$*" in
    *"route show default"*) echo "default via 10.0.0.1 dev eth0 proto dhcp" ;;
    *"route get"*) echo "1.1.1.1 via 10.0.0.1 dev eth0 src 10.0.0.2 uid 0" ;;
    *addr*) echo "    inet 10.0.0.2/24 brd 10.0.0.255 scope global eth0" ;;
esac
exit 0
EOF
mk getent <<'EOF'
#!/bin/bash
[ "$1" = ahostsv4 ] && [ "$2" = node2.example.org ] && echo "10.0.0.2 STREAM node2.example.org"; exit 0
EOF
mk docker <<'EOF'
#!/bin/bash
case "$1" in --version) echo "Docker version 29.0.0, build test" ;; *) : ;; esac; exit 0
EOF
for f in iptables ip6tables; do
cat > "$E/bin/$f" <<'EOF'
#!/bin/bash
d=$E2E_DIR/ipt/$(basename "$0"); mkdir -p "$d"; [ -f "$d/DOCKER-USER" ] || : > "$d/DOCKER-USER"
echo "$(basename "$0") $*" >> "$E2E_DIR/ipt.log"
case "$1" in
    -n) [ "$2" = -L ] && [ -f "$d/$3" ] ;;
    -N) [ -f "$d/$2" ] && exit 1; : > "$d/$2" ;;
    -S) [ -f "$d/$2" ] || exit 1; echo "-N $2"; cat "$d/$2" ;;
    -F) : > "$d/$2" ;;
    -A) ch=$2; shift 2; out="-A $ch"; for x in "$@"; do if [[ "$x" == *" "* ]]; then out+=" \"$x\""; else out+=" $x"; fi; done; echo "$out" >> "$d/$ch" ;;
    -D) ch=$2; [[ "$3" =~ ^[0-9]+$ ]] || exit 1; sed -i "${3}d" "$d/$ch" ;;
esac
exit 0
EOF
chmod +x "$E/bin/$f"; done
mk certbot <<'EOF'
#!/bin/bash
echo "certbot $*" >> "$E2E_DIR/calls.log"
if [ "$1" = certonly ]; then
    ufw status 2>/dev/null | grep -qE '^80/tcp +ALLOW' && echo open > "$E2E_DIR/acme.port80" || echo closed > "$E2E_DIR/acme.port80"
    n=""; while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && n=$2; shift; done
    d=/etc/letsencrypt/live/$n; mkdir -p "$d"
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 80 -subj "/CN=$n" -keyout "$d/privkey.pem" -out "$d/fullchain.pem" >/dev/null 2>&1
fi
exit 0
EOF

# Ablauf-Skript im Namespace
cat > "$T/e2e-run.sh" <<'EOF'
#!/bin/bash
# $1 = Ordner mit dem Checkout-Kopie, $2 = Smoke-Flavor (debian|ubuntu), danach der Befehl
set -u
export E2E_DIR=$E2E_DIR_ENV FAKESHA FAKEBIN
unset WNG_CONF WNG_YML WNG_LE_LIVE WNG_HOOK_DIR WNG_ACME_MARK WNG_UPGRADES_DROPIN WNG_MEMINFO WNG_BACKUP_DIR UFW_STATE
mkdir -p /run/systemd; mount -t tmpfs tmpfs /run/systemd && mkdir -p /run/systemd/system   # „läuft systemd?“ (HAS_SYSTEMD) – die Dienste selbst sind Attrappen
for d in /etc/ghostnode /etc/pelican /etc/docker /etc/systemd/system /etc/cron.d /etc/logrotate.d /etc/letsencrypt /etc/apt/apt.conf.d /etc/apt/sources.list.d /etc/apt/keyrings /etc/apt/preferences.d \
         /etc/bash_completion.d /usr/local/bin /usr/local/sbin /var/lib/pelican /var/lib/ghostnode /var/backups /var/log; do
    mkdir -p "$d"; mount -t tmpfs tmpfs "$d" || exit 99
done
mkdir -p "$E2E_DIR/active" "$E2E_DIR/ufw"; : > "$E2E_DIR/active/docker"; export UFW_STATE=$E2E_DIR/ufw
[ -f "$E2E_DIR/pkgs" ] || { echo unattended-upgrades > "$E2E_DIR/pkgs"; }
case "$FLAVOR" in
    debian) printf 'PRETTY_NAME="Debian GNU/Linux 12 (bookworm)"\nNAME="Debian GNU/Linux"\nVERSION_ID="12"\nVERSION_CODENAME=bookworm\nID=debian\n' > "$E2E_DIR/os-release" ;;
    ubuntu) printf 'PRETTY_NAME="Ubuntu 24.04 LTS"\nNAME="Ubuntu"\nVERSION_ID="24.04"\nVERSION_CODENAME=noble\nID=ubuntu\nID_LIKE=debian\n' > "$E2E_DIR/os-release" ;;
esac
mount --bind "$E2E_DIR/os-release" /etc/os-release || exit 98
export PATH=$E2E_DIR/bin GN_LOCK_FILE=$E2E_DIR/gn.lock FW_LOCK=$E2E_DIR/fw.lock GN_ZS_DIR=/var/lib/ghostnode/zustand HOME=/root LC_ALL=C.UTF-8
export SSH_CONNECTION="198.51.100.7 50123 10.0.0.2 2222"
[ -n "${PRE:-}" ] && eval "$PRE"
cd /
exec "$@"
EOF
chmod +x "$T/e2e-run.sh"
ns() {   # ns FLAVOR COPY ARGS… → Ausgabe in $E/out.log, Rückgabe = Rückgabe des Skripts (Zustand lebt nur im Namespace; mehrere Befehle: ns_multi)
    local fl=$1 cp=$2; shift 2
    E2E_DIR_ENV=$E FLAVOR=$fl FAKESHA=$FAKESHA FAKEBIN=$FAKEBIN unshare -m bash "$T/e2e-run.sh" bash "$cp/server/ghostnode-root.sh" "$@" < /dev/null
}
nsx() {   # nsx FLAVOR COPY SKRIPT – mehrere Befehle im selben Namespace (SKRIPT ist ein bash-Text; G = ghostnode-root.sh der Kopie)
    local fl=$1 cp=$2 body=$3
    printf '%s\n' "G=$cp/server/ghostnode-root.sh" 'X=$E2E_DIR/x; mkdir -p "$X"' "$body" > "$E/body.sh"
    E2E_DIR_ENV=$E FLAVOR=$fl FAKESHA=$FAKESHA FAKEBIN=$FAKEBIN unshare -m bash "$T/e2e-run.sh" bash "$E/body.sh" < /dev/null
}
resetE() { rm -rf "$E/active" "$E/ipt" "$E/ufw" "$E"/*.log "$E"/listen.* "$E/acme.port80" "$E/pkgs" "$E/gn.lock"; mkdir -p "$E/active" "$E/ipt" "$E/ufw"; }
PANEL_ARGS=(--rolle=wings --fqdn=node2.example.org --panel=https://panel.example.org --email=admin@example.org --yes)
good_yaml > "$E/config.yml"

# ---- 1. Fehlerfall: falsche SHA-256 (echte Pins, Attrappen-Binärdatei) → nichts eingebaut
resetE
out=$(nsx debian "$T/c-real" '
bash "$G" install '"${PANEL_ARGS[*]}"' > $X/o 2>&1; echo "rc=$?"; cat $X/o
echo "BIN=$([ -e /usr/local/bin/pelican-wings ] && echo da || echo fehlt)"; echo "UNIT=$([ -e /etc/systemd/system/pelican-wings.service ] && echo da || echo fehlt)"
echo "ACTIVE=$(ls '"$E"'/active 2>/dev/null | tr "\n" " ")"' 2>&1); rc=$?
grep -q '^rc=1' <<<"$out" && grep -q 'Prüfsumme stimmt nicht' <<<"$out"; t $(( $? == 0 )) "falsche SHA-256: Abbruch mit klarer Meldung"
grep -q '^BIN=fehlt' <<<"$out" && grep -q '^UNIT=fehlt' <<<"$out"; t $(( $? == 0 )) "falsche SHA-256: Wings-Programm und Dienst NICHT eingebaut"
! grep -q 'enable.*pelican-wings' "$E/calls.log" && ! grep -q 'start.*pelican-wings' "$E/calls.log"; t $(( $? == 0 )) "falsche SHA-256: Wings wird nie gestartet"

# ---- 2. Gesamtablauf Debian 12 (Attrappen-Pins)
resetE; : > "$E/pkgs"
out=$(nsx debian "$T/c-fake" '
bash "$G" install '"${PANEL_ARGS[*]}"' > $X/o 2>&1; echo "rc=$?"; cat $X/o
echo "=== check:"; bash "$G" check > $X/c 2>&1; echo "checkrc=$?"; cat $X/c
echo "=== FILES"; stat -c "%a %n" /etc/ghostnode/wings.conf /etc/ghostnode/backup.d/wings.sh /usr/local/bin/pelican-wings /etc/systemd/system/pelican-wings.service /etc/docker/daemon.json /etc/cron.d/ghostnode /etc/ghostnode/firewall.rules /etc/letsencrypt/renewal-hooks/*/ghostnode-wings.sh /etc/apt/apt.conf.d/52ghostnode-wings-upgrades 2>&1
echo "=== WINGSCONF"; cat /etc/ghostnode/wings.conf; echo "=== RULES"; cat /etc/ghostnode/firewall.rules; echo "=== CRON"; cat /etc/cron.d/ghostnode
echo "=== DAEMON"; cat /etc/docker/daemon.json; echo "=== UFWRULES"; cat '"$E"'/ufw/rules; echo "ACTIVE=$(cat '"$E"'/ufw/active) DEFAULT=$(cat '"$E"'/ufw/default)"
echo "=== SETUPCONF: $([ -e /etc/ghostnode/setup.conf ] && echo da || echo keins)"; echo "=== CLI: $(readlink /usr/local/bin/ghostnode)"; echo "=== OS: $(. /etc/os-release; echo $ID)"' 2>&1); rc=$?
echo "$out" > "$E/install.out"
grep -q '^rc=0' <<<"$out"; t $(( $? == 0 )) "Debian 12: install --rolle=wings läuft durch (rc=0)"
grep -q '^=== OS: debian' <<<"$out"; t $(( $? == 0 )) "Debian-Pfad: os-release ID=debian"
grep -q '^=== SETUPCONF: keins' <<<"$out"; t $(( $? == 0 )) "kein setup.conf (keine Webseiten-Einrichtung)"
grep -q '^600 /etc/ghostnode/wings.conf\|^640 /etc/ghostnode/wings.conf' <<<"$out"; t $(( $? == 0 )) "wings.conf nur für root (0640)"
grep -q "^WNG_FQDN='node2.example.org'" <<<"$out" && grep -q "^WNG_PANEL='https://panel.example.org'" <<<"$out" && grep -q "^WNG_PORTS='25565-25600,27015-27030'" <<<"$out" && grep -q "^WNG_WINGS_INSTALLED='v1.0.0'" <<<"$out"; t $(( $? == 0 )) "wings.conf: FQDN, Panel, Spiel-Ports, Wings-Version"
grep -q '^755 /usr/local/bin/pelican-wings' <<<"$out" && grep -q '^644 /etc/systemd/system/pelican-wings.service' <<<"$out"; t $(( $? == 0 )) "Wings-Programm (0755) und Dienst-Datei eingebaut"
grep -q 'ConditionPathExists=/etc/pelican/config.yml' <<<"$out" || grep -q 'pelican-wings' "$E/calls.log"; t $(( $? == 0 )) "Dienst pelican-wings angelegt"
grep -q '"default-address-pools"' <<<"$out" && grep -q '172.24.0.0/14' <<<"$out"; t $(( $? == 0 )) "Docker: default-address-pools 172.24.0.0/14 (/24) gesetzt"
! grep -qE 'systemctl (restart|stop|kill) docker' "$E/calls.log" && ! grep -q 'docker \(stop\|kill\|rm\|restart\)' "$E/calls.log"; t $(( $? == 0 )) "Docker wird nicht neu gestartet, keine Container angefasst"
grep -q 'ACTIVE=yes DEFAULT=deny' <<<"$out"; t $(( $? == 0 )) "ufw aktiv, eingehend gesperrt"
grep -q '^allow 2222/tcp' "$E/ufw/rules" 2>/dev/null || grep -q '^allow 2222/tcp comment' <<<"$out"; t $(( $? == 0 )) "SSH-Port 2222 (sshd -T + Sitzung) erlaubt"
c=$E/ufw/calls; a=$(grep -n 'allow 2222/tcp' "$c" | head -1 | cut -d: -f1); b=$(grep -n 'enable' "$c" | head -1 | cut -d: -f1); [ -n "$a" ] && [ -n "$b" ] && [ "$a" -lt "$b" ]; t $(( $? == 0 )) "Reihenfolge: SSH-Regel vor „ufw enable“"
grep -q 'allow 8080/tcp' "$c" && grep -q 'allow 2022/tcp' "$c"; t $(( $? == 0 )) "Wings-API 8080 und SFTP 2022 erlaubt"
grep -q 'allow 25565:25600/tcp' "$c" && grep -q 'allow 27015:27030/udp' "$c"; t $(( $? == 0 )) "Spiel-Ports (Standard) tcp + udp"
[ "$(cat "$E/acme.port80" 2>/dev/null)" = open ]; t $(( $? == 0 )) "Zertifikat: Port 80 war während der Ausstellung offen"
! grep -q 'allow 80/tcp' <<<"$(cat "$E/ufw/rules")"; t $(( $? == 0 )) "danach ist Port 80 wieder zu"
grep -q 'certbot certonly --standalone --preferred-challenges http .* --cert-name node2.example.org -d node2.example.org' "$E/calls.log"; t $(( $? == 0 )) "certbot standalone nur für den FQDN"
grep -q '^755 /etc/letsencrypt/renewal-hooks/pre/ghostnode-wings.sh' <<<"$out" && grep -q '^755 /etc/letsencrypt/renewal-hooks/post/ghostnode-wings.sh' <<<"$out" && grep -q '^755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode-wings.sh' <<<"$out"; t $(( $? == 0 )) "Verlängerungs-Hooks (pre/post/deploy)"
grep -q 'unattended-upgrades\|52ghostnode-wings-upgrades' <<<"$out"; t $(( $? == 0 )) "Sicherheitsupdates eingerichtet"
grep -q 'apt-get install -y -qq systemd-timesyncd\|systemd-timesyncd' "$E/calls.log"; t $(( $? == 0 )) "Zeit-Sync: systemd-timesyncd, weil kein anderer Zeitdienst da ist"
! grep -qE 'systemctl (restart|reload|start|stop|try-restart|reload-or-restart|enable|disable|kill|mask)[^|]*ssh' "$E/calls.log"; t $(( $? == 0 )) "SSH: kein Neustart/Reload von ssh/sshd (nur lesend: systemctl show)"
! grep -qv '^sshd -T' "$E/sshd.log"; t $(( $? == 0 )) "SSH: sshd nur gelesen (-T)"
grep -q 'SSH: Anmeldung mit Passwort ist erlaubt' <<<"$out" && grep -q 'PermitRootLogin yes' <<<"$out"; t $(( $? == 0 )) "SSH-Warnungen: Passwort-Login und root-Login (nur Hinweis)"
grep -q 'Wings wartet auf die Konfiguration' <<<"$out" && grep -q 'ghostnode wings config' <<<"$out"; t $(( $? == 0 )) "ohne Konfiguration: Wings wartet, Hinweis auf „ghostnode wings config“"
grep -q 'Panel .*Admin → Knoten → Neu: FQDN node2.example.org' <<<"$out"; t $(( $? == 0 )) "Nächste Schritte nennen den Knoten im Panel"
grep -q '^=== CLI: .*ghostnode-root.sh' <<<"$out"; t $(( $? == 0 )) "Befehl „ghostnode“ angelegt"
grep -qE '^(0|\*) .*root ghostnode-run backup /usr/local/sbin/ghostnode-backup|root ghostnode-run backup' <<<"$out"; t $(( $? == 0 )) "Backup-Cron (täglich) eingerichtet"
grep -q '^640 /etc/ghostnode/backup.d/wings.sh' <<<"$out"; t $(( $? == 0 )) "Backup-Hook für die Wings-Konfiguration"
grep -q 'both 25565-25600 any manual Wings Spiele' <<<"$out" && grep -q 'both 27015-27030 any manual Wings Spiele' <<<"$out"; t $(( $? == 0 )) "firewall.rules: Spiel-Ports"
grep -q -- '-j GN-FW' "$E/ipt/iptables/DOCKER-USER"; t $(( $? == 0 )) "DOCKER-USER springt in GN-FW (Docker-Regeln bleiben, Container-Ports hinter der Firewall)"
! grep -qE 'iptables -F (INPUT|FORWARD|OUTPUT)|iptables -P|iptables --flush' "$E/ipt.log"; t $(( $? == 0 )) "keine globale iptables-Zerstörung (nur DOCKER-USER/GN-FW)"
grep -q 'checkrc=0' <<<"$out"; t $(( $? == 0 )) "check ohne Fehler (nur Warnungen: Konfiguration fehlt noch, Backup noch keins)"
grep -q 'Zertifikat für node2.example.org gültig, noch' <<<"$out"; t $(( $? == 0 )) "check: Zertifikat gültig"
grep -q 'Docker-Adressbereich gesetzt' <<<"$out" && grep -q 'ufw aktiv' <<<"$out" && grep -q 'Panel https://panel.example.org erreichbar' <<<"$out" && grep -q 'reier Platz' <<<"$out"; t $(( $? == 0 )) "check: Docker-Pools, Firewall, Panel erreichbar, freier Speicher"
! grep -qE 'SECRETTOKEN' <<<"$out"; t $(( $? == 0 )) "Ausgabe ohne Geheimnisse"

# ---- 3. Konfiguration einspielen, check, Idempotenz, Ablehnungen, Befehle (alles im selben Namespace, Zustand aus dem Gesamtablauf wird neu aufgebaut)
resetE; : > "$E/pkgs"; echo unattended-upgrades >> "$E/pkgs"
REMOTE='https://evil.example.net' good_yaml > "$E/evil.yml"
out=$(nsx debian "$T/c-fake" '
bash "$G" install '"${PANEL_ARGS[*]}"' >/dev/null 2>&1; echo "install=$?"
echo "--- config evil:"; bash "$G" wings config < '"$E"'/evil.yml > $X/e1 2>&1; echo "evil=$?"; cat $X/e1; echo "exists=$([ -e /etc/pelican/config.yml ] && echo ja || echo nein)"
echo "--- config ok:"; bash "$G" wings config < '"$E"'/config.yml > $X/e2 2>&1; echo "ok=$?"; cat $X/e2
stat -c "CFG %a %U" /etc/pelican/config.yml; echo "ls: $(ls -A /etc/pelican | tr "\n" " ")"
echo "--- check:"; bash "$G" check > $X/e3 2>&1; echo "check=$?"; cat $X/e3
echo "--- wings status:"; bash "$G" wings status 2>&1
echo "--- update (idempotent):"; bash "$G" update --yes > $X/e4 2>&1; echo "update=$?"; tail -n 5 $X/e4; echo "ufwcount=$(grep -c "^allow 25565:25600/tcp" '"$E"'/ufw/rules) ruleslines=$(grep -c "Wings Spiele" /etc/ghostnode/firewall.rules)"
echo "nosetup=$([ -e /etc/ghostnode/setup.conf ] && echo nein || echo ja)"; echo "noweb=$(grep -qE "nginx|apache2|mariadb|php" '"$E"'/calls.log && echo nein || echo ja)"
echo "--- dns:"; bash "$G" dns status > $X/e20 2>&1; echo "dns=$?"; cat $X/e20 | head -3; echo "dns-aktiv=ja"
echo "--- firewall --ports:"; bash "$G" wings firewall --ports=30000-30010 > $X/e5 2>&1; echo "fwports=$?"; grep -c "Wings Spiele" /etc/ghostnode/firewall.rules; grep "Wings Spiele" /etc/ghostnode/firewall.rules
bash "$G" wings firewall --ports=2222 > $X/e6 2>&1; echo "fw22=$?"; bash "$G" wings firewall --ports=8080 > $X/e7 2>&1; echo "fw8080=$?"; echo "still: $(grep "Wings Spiele" /etc/ghostnode/firewall.rules | tr "\n" ";")"
echo "--- fremde Befehle:"; bash "$G" mail status > $X/e8 2>&1; echo "mail=$?"; cat $X/e8; bash "$G" install --yes > $X/e9 2>&1; echo "install-ohne-rolle=$?"; cat $X/e9
bash "$G" firewall status > $X/e10 2>&1; echo "firewall=$?"; head -n 6 $X/e10
echo "--- tls/restart/logs:"; bash "$G" wings tls > $X/e14 2>&1; echo "tls=$?"; cat $X/e14 | grep -c "Zertifikat vorhanden"; bash "$G" wings tls --email=kein-mail > $X/e15 2>&1; echo "tlsbad=$?"; bash "$G" wings restart > $X/e16 2>&1; echo "restart=$?"; bash "$G" wings logs > $X/e17 2>&1; echo "logs=$?"; cat $X/e17
echo "--- stop/start:"; bash "$G" wings stop > /dev/null 2>&1; echo "stop=$?"; bash "$G" wings start >/dev/null 2>&1; echo "start=$?"
echo "--- backup:"; bash "$G" backup > $X/e11 2>&1; echo "backup=$?"; tail -n 3 $X/e11; ls /var/backups/ghostnode | head -3
echo "--- backup einstellen:"; bash "$G" backup einstellen --tage=7 > $X/e12 2>&1; echo "bkset=$?"
echo "--- remove:"; bash "$G" wings remove --yes > $X/e13 2>&1; echo "remove=$?"; tail -n 2 $X/e13; echo "BIN=$([ -e /usr/local/bin/pelican-wings ] && echo da || echo weg) CONF=$([ -e /etc/pelican/config.yml ] && echo bleibt || echo weg) WCONF=$([ -e /etc/ghostnode/wings.conf ] && echo da || echo weg)"; grep -c "Wings Spiele" /etc/ghostnode/firewall.rules' 2>&1); rc=$?
echo "$out" > "$E/flow.out"
grep -q '^install=0' <<<"$out"; t $(( $? == 0 )) "Ablauf: Einrichtung läuft"
grep -q '^evil=[1-9]' <<<"$out" && grep -q 'Konfiguration abgelehnt: Feld .remote. zeigt auf https://evil.example.net' <<<"$out" && grep -q '^exists=nein' <<<"$out"; t $(( $? == 0 )) "Konfiguration mit falscher Panel-URL abgelehnt, keine Datei angelegt"
grep -q '^ok=0' <<<"$out" && grep -q '^CFG 600 root' <<<"$out"; t $(( $? == 0 )) "gültige Konfiguration: angenommen, 0600 root"
! grep -qF "$TOK" "$E/flow.out" "$E/calls.log" "$E/install.out" && ! grep -qF "$TID" "$E/flow.out" "$E/calls.log"; t $(( $? == 0 )) "Token weder in Ausgabe noch in aufgerufenen Befehlen (Attrappen-Protokolle)"
grep -q '^ls: config.yml' <<<"$out"; t $(( $? == 0 )) "keine temporären Dateien in /etc/pelican"
grep -q 'systemctl restart pelican-wings\|start pelican-wings\|enable --now pelican-wings' "$E/calls.log"; t $(( $? == 0 )) "Wings wird mit Konfiguration + Zertifikat gestartet"
grep -q '^check=0' <<<"$out" && grep -q 'Wings läuft (API 8080, SFTP 2022)' <<<"$out" && grep -q 'Wings-API lauscht auf 8080' <<<"$out"; t $(( $? == 0 )) "check mit Konfiguration: Wings läuft, API lauscht"
grep -q 'Wings-Knoten  node2.example.org' <<<"$out" && grep -q 'Panel:        https://panel.example.org' <<<"$out"; t $(( $? == 0 )) "wings status"
grep -q '^nosetup=ja' <<<"$out" && grep -q '^noweb=ja' <<<"$out"; t $(( $? == 0 )) "update installiert nie die Webseite nach (kein setup.conf, kein nginx/apache/mariadb/php)"
grep -q 'dns=0' <<<"$out" && grep -q 'dns-aktiv=ja' <<<"$out"; t $(( $? == 0 )) "„ghostnode dns …“ ist auf dem Wings-Knoten erlaubt (ns2-Sekundär)"
grep -q '^update=0' <<<"$out" && grep -q '^ufwcount=1 ruleslines=2' <<<"$out"; t $(( $? == 0 )) "update: idempotent (keine doppelten Regeln, keine doppelten Spiel-Zeilen)"
grep -q '^fwports=0' <<<"$out" && grep -qx 'both 30000-30010 any manual Wings Spiele' <<<"$out"; t $(( $? == 0 )) "wings firewall --ports=…: neue Ports eingetragen"
grep -q '^fw22=[1-9]' <<<"$out" && grep -q '^fw8080=[1-9]' <<<"$out" && grep -q '^still: both 30000-30010 any manual Wings Spiele;' <<<"$out"; t $(( $? == 0 )) "--ports mit SSH (2222) oder Wings-API (8080) abgelehnt, Regeln unverändert"
grep -q '^mail=1' <<<"$out" && grep -q 'gibt es auf einem reinen Wings-Knoten nicht' <<<"$out"; t $(( $? == 0 )) "Befehle der Webseite werden auf dem Wings-Knoten abgelehnt"
grep -q '^install-ohne-rolle=1' <<<"$out" && grep -q 'Dieser Server ist ein Wings-Knoten' <<<"$out"; t $(( $? == 0 )) "„install“ ohne --rolle=wings auf dem Wings-Knoten abgelehnt (keine Voll-Installation)"
grep -q '^firewall=0' <<<"$out" && grep -q 'Firewall' <<<"$out"; t $(( $? == 0 )) "ghostnode firewall status geht auch auf dem Wings-Knoten"
grep -q '^stop=0' <<<"$out" && grep -q '^start=0' <<<"$out"; t $(( $? == 0 )) "wings stop / start"
grep -q '^tls=0' <<<"$out" && grep -q '^tlsbad=[1-9]' <<<"$out" && grep -q '^restart=0' <<<"$out"; t $(( $? == 0 )) "wings tls (vorhanden), tls mit ungültiger E-Mail abgelehnt, wings restart"
grep -q '^logs=0' <<<"$out" && ! grep -q 'SUPERSECRETTOKENVALUE99\|ABCDEFGHIJKL1234' <<<"$out" && grep -q 'connecting to panel' <<<"$out"; t $(( $? == 0 )) "wings logs: Token-Werte werden geschwärzt"
grep -q '^backup=0' <<<"$out" && grep -q 'ghostnode-' <<<"$out"; t $(( $? == 0 )) "ghostnode backup auf dem Wings-Knoten"
grep -q '^bkset=0' <<<"$out"; t $(( $? == 0 )) "ghostnode backup einstellen auf dem Wings-Knoten"
grep -q '^remove=0' <<<"$out" && grep -q 'BIN=weg CONF=bleibt WCONF=weg' <<<"$out"; t $(( $? == 0 )) "wings remove: Programm weg, Konfiguration + Spielserver-Daten bleiben"

# ---- 4. Ubuntu-Pfad
resetE; : > "$E/pkgs"
out=$(nsx ubuntu "$T/c-fake" 'bash "$G" install '"${PANEL_ARGS[*]}"' > $X/o 2>&1; echo "rc=$?"; tail -n 4 $X/o; echo "OS=$(. /etc/os-release; echo $ID)"; ls /usr/local/bin/pelican-wings' 2>&1)
grep -q '^rc=0' <<<"$out" && grep -q '^OS=ubuntu' <<<"$out"; t $(( $? == 0 )) "Ubuntu: install --rolle=wings läuft durch"

# ---- 5. Aussperr-Schutz im ganzen Ablauf: SSH-Regel scheitert → ufw bleibt aus
resetE; : > "$E/pkgs"
out=$(nsx debian "$T/c-fake" 'export UFW_FAIL_PORT=2222; bash "$G" install '"${PANEL_ARGS[*]}"' > $X/o 2>&1; echo "rc=$?"; grep -E "Aussperr|SSH-Port" $X/o | head -3; echo "ACTIVE=$(cat '"$E"'/ufw/active 2>/dev/null)"' 2>&1)
grep -q '^rc=1' <<<"$out" && grep -q 'ACTIVE=no' <<<"$out" && ! grep -q 'enable' "$E/ufw/calls"; t $(( $? == 0 )) "Aussperr-Schutz (ganzer Ablauf): SSH-Regel scheitert → Abbruch, ufw nie eingeschaltet"

# ---- 6. Voll-Server-Schutz: mit setup.conf wird die Rolle abgelehnt
resetE
out=$(nsx debian "$T/c-fake" 'mkdir -p /etc/ghostnode; printf "ROLE=alles\n" > /etc/ghostnode/setup.conf; chmod 640 /etc/ghostnode/setup.conf; bash "$G" install '"${PANEL_ARGS[*]}"' 2>&1; echo "rc=$?"; ls /etc/ghostnode' 2>&1)
grep -q 'schon eingerichtet' <<<"$out" && grep -q '^rc=1' <<<"$out" && ! grep -q 'wings.conf' <<<"$out"; t $(( $? == 0 )) "Server mit Webseite/Panel (setup.conf): Rolle wings abgelehnt, nichts angelegt"

# ---- 7. Eingabefehler vor jeder Änderung
resetE
out=$(nsx debian "$T/c-fake" 'for a in "--fqdn=node2" "--fqdn=node2.example.org --panel=http://panel.example.org" "--fqdn=node2.example.org --ports=2222" "--fqdn=node2.example.org --ports=1-2000" "--fqdn=node2.example.org --email=kein-mail"; do bash "$G" install --rolle=wings --yes $a > $X/o 2>&1; echo "rc=$? $(tail -n 1 $X/o | cut -c1-90)"; done; echo "conf=$([ -e /etc/ghostnode/wings.conf ] && echo da || echo keine)"; echo "docker=$(ls /etc/docker 2>/dev/null | wc -l) apt=$(grep -c . '"$E"'/calls.log 2>/dev/null)"' 2>&1)
[ "$(grep -c '^rc=1' <<<"$out")" = 5 ] && grep -q '^conf=keine' <<<"$out" && grep -q '^docker=0' <<<"$out"; t $(( $? == 0 )) "ungültige Eingaben (FQDN, http-Panel, geschützter/zu großer Port, E-Mail): abgelehnt, nichts verändert"
[ ! -s "$E/calls.log" ]; t $(( $? == 0 )) "ungültige Eingaben: kein einziger Systembefehl (apt, systemctl, ufw …) ausgeführt"

# ---- 8. Docker aus dem offiziellen Docker-Repo (Debian 12, Docker ist noch nicht da): Schlüssel nur mit dem erwarteten Fingerabdruck
if command -v gpg >/dev/null 2>&1; then
    cp -a "$E/bin" "$E/bin-nodocker"; rm -f "$E/bin-nodocker/docker"; cp "$E/bin/docker" "$E/docker-stub"
    GH=$T/gnupg; mkdir -m 700 "$GH"; GNUPGHOME=$GH gpg --batch --quiet --passphrase '' --quick-generate-key "test <t@example.org>" ed25519 sign never >/dev/null 2>&1
    FPR=$(GNUPGHOME=$GH gpg --with-colons --list-keys 2>/dev/null | awk -F: '/^fpr:/ {print $10; exit}'); GNUPGHOME=$GH gpg --armor --export > "$E/docker.asc" 2>/dev/null
    if [ -n "$FPR" ] && [ -s "$E/docker.asc" ]; then
        mkcopy "$T/c-dk" "$FAKESHA"; sed -i "s/^PEL_DOCKER_FPR=[0-9A-F]*/PEL_DOCKER_FPR=$FPR/" "$T/c-dk/server/module/30-pelican.sh"
        resetE; : > "$E/pkgs"
        out=$(nsx debian "$T/c-dk" 'export PATH=$E2E_DIR/bin-nodocker; bash "$G" install '"${PANEL_ARGS[*]}"' > $X/o 2>&1; echo "rc=$?"; grep -E "Docker" $X/o | head -3
echo "LIST: $(cat /etc/apt/sources.list.d/docker.list)"; echo "PREF: $(tr "\n" " " < /etc/apt/preferences.d/ghostnode-docker)"; echo "KEY=$([ -s /etc/apt/keyrings/docker.asc ] && echo da || echo fehlt)"; echo "POOL=$(grep -c 172.24.0.0/14 /etc/docker/daemon.json)"' 2>&1)
        grep -q '^rc=0' <<<"$out" && grep -q 'LIST: deb \[arch=amd64 signed-by=/etc/apt/keyrings/docker.asc\] https://download.docker.com/linux/debian bookworm stable' <<<"$out"; t $(( $? == 0 )) "Debian 12: Docker-Repo debian/bookworm, Schlüssel per signed-by"
        grep -q 'PREF: Package: docker-ce docker-ce-cli docker-ce-rootless-extras Pin: version 5:29.\* Pin-Priority: 1001' <<<"$out" && grep -q '^KEY=da' <<<"$out"; t $(( $? == 0 )) "Docker: Hauptversion 29 festgenagelt, Schlüssel eingebaut"
        grep -q 'apt-get install -y -qq docker-ce docker-ce-cli containerd.io' "$E/calls.log" && grep -q '^POOL=1' <<<"$out"; t $(( $? == 0 )) "Docker CE installiert, Adressbereich 172.24.0.0/14 gesetzt"
        [ "$(grep -c 'systemctl restart docker' "$E/calls.log")" = 1 ]; t $(( $? == 0 )) "frisch installiertes Docker: genau ein Neustart (noch keine Container)"
        # falscher Schlüssel (echter Fingerabdruck im Pin, Test-Schlüssel geliefert) → abgebrochen, nichts eingebaut
        rm -f "$E/bin-nodocker/docker"; resetE; : > "$E/pkgs"
        out=$(nsx debian "$T/c-fake" 'export PATH=$E2E_DIR/bin-nodocker; bash "$G" install '"${PANEL_ARGS[*]}"' > $X/o 2>&1; echo "rc=$?"; grep -E "Fingerabdruck" $X/o | head -2; echo "LIST=$([ -e /etc/apt/sources.list.d/docker.list ] && echo da || echo fehlt) KEY=$([ -e /etc/apt/keyrings/docker.asc ] && echo da || echo fehlt)"' 2>&1)
        grep -q '^rc=1' <<<"$out" && grep -q 'nicht den erwarteten Fingerabdruck' <<<"$out" && grep -q '^LIST=fehlt KEY=fehlt' <<<"$out" && ! grep -q 'docker-ce' "$E/calls.log"; t $(( $? == 0 )) "falscher Docker-Schlüssel: Abbruch, keine Paketquelle, kein Paket"
    else t 1 "übersprungen: Testschlüssel konnte nicht erzeugt werden"; fi
else t 1 "übersprungen: gpg fehlt"; fi

echo "wings_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
