#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die eigene Nitter-Instanz in server/ghostnode-root.sh (Block „gn-nitter“) – nur mit Mocks:
# docker/systemctl/useradd/curl sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc, nie X oder echte Konten.
# Aufruf: bash tools/tests/nitter_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Blöcke herauslösen (Nitter + GhostSocial API für die Kopplung), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
NIT_COMPOSE_DIR=$T/opt/nitter; NIT_UNIT_DIR=$T/systemd; mkdir -p "$T/opt" "$NIT_UNIT_DIR"
SA_DIR=$T/opt/socialapi; SA_DATA=$T/var/socialapi; SA_SRC=$HERE/../../server/socialapi
eval "$(root_func save_kv)"
eval "$(root_block socialapi-quellen)"
eval "$(sed -n '/^# >>> gn-socialapi (/,/^# <<< gn-socialapi$/p' "$RSRC")"
eval "$(sed -n '/^NIT_VERSION=/p; /^NIT_IMAGE=/p; /^NIT_KV_IMAGE=/p' "$RSRC")"
eval "$(root_block nitter)"
declare -F nit_install nit_status nit_konto nit_remove cmd_nitter nit_socialapi >/dev/null; t $(( $? == 0 )) "gn-nitter-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; install_node() { :; }
need_port() { echo "need_port $*" >> "$LOG"; }; is_active() { return 0; }; write_unit() { echo "write_unit $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }; journalctl() { :; }
mstdn_docker() { echo "mstdn_docker" >> "$LOG"; }
dpkg() { echo amd64; }
id() { case "$*" in "-u gn-nitter") echo 997 ;; "-g gn-nitter") echo 996 ;; "-u gn-bot") return 1 ;; *) command id "$@" ;; esac; }
DOCKER_LOGS=''
docker() { echo "docker $*" >> "$LOG"; case "$*" in *" logs "*) printf '%s\n' "$DOCKER_LOGS" ;; esac; return 0; }
HEALTH=200
curl() { echo "curl $*" >> "$LOG"; case "$*" in *"127.0.0.1:18100/about"*) printf '%s' "$HEALTH" ;; *"/health"*) printf '200' ;; esac; }
sleep() { :; }
HAS_SYSTEMD=1; APP_USER=ghostnode; DOMAIN=example.org; ARGS=()

# GhostSocial API vorhanden (eingespielt), damit die Kopplung geprüft werden kann
( sa_install ) >/dev/null 2>&1; E=$CONF_DIR/socialapi.env
[ -f "$E" ]; t $(( $? == 0 )) "GhostSocial API (Attrappe) eingerichtet"

# ---- Pins: ohne Tag+Digest keine Installation
( NIT_IMAGE=docker.io/zedeus/nitter:TODO; nit_pins_ok ) 2>/dev/null; t $(( $? != 0 )) "Abbild ohne Digest wird abgelehnt"
( NIT_IMAGE=docker.io/zedeus/nitter:latest@sha256:8ca440fa51d8ce4618d51a6341dabbce784407025e2531343c36e540e0e3c4ba; nit_pins_ok ) 2>/dev/null; t $(( $? != 0 )) "Tag muss NIT_VERSION sein (nicht latest)"
nit_pins_ok 2>/dev/null; t $(( $? == 0 )) "eingetragene Abbilder: Tag + Digest"
: > "$OUT"; ( NIT_KV_IMAGE=TODO; nit_install ) >/dev/null 2>&1; has "$OUT" 'DIE Nitter-Abbilder sind nicht fest eingetragen'; t $(( $? == 0 )) "install verweigert ohne Pins"
[ ! -e "$NIT_COMPOSE_DIR/docker-compose.yml" ]; t $(( $? == 0 )) "… und legt nichts an"

# ---- install
: > "$OUT"; : > "$LOG"
( nit_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
C=$NIT_COMPOSE_DIR/docker-compose.yml; N=$CONF_DIR/nitter/nitter.conf; S=$CONF_DIR/nitter/sessions.jsonl
[ -f "$C" ] && [ -f "$N" ] && [ -f "$S" ] && [ ! -s "$S" ]; t $(( $? == 0 )) "Compose, nitter.conf und LEERE sessions.jsonl angelegt (Nitter bricht ohne Datei ab)"
is "$(stat -c %a "$CONF_DIR/nitter")/$(stat -c %a "$N")/$(stat -c %a "$S")/$(stat -c %a "$CONF_DIR/nitter.env")/$(stat -c %a "$C")" "750/640/600/600/640" "Rechte: Ordner 0750, conf 0640, Konten 0600, hmac 0600"
has "$LOG" "^chown root:gn-nitter $CONF_DIR/nitter\$" && has "$LOG" "^chown gn-nitter:gn-nitter $S\$" && has "$LOG" '^svc_user gn-nitter$'; t $(( $? == 0 )) "eigener Benutzer gn-nitter; Konten-Datei gehört ihm"
has "$C" "^      - '127\.0\.0\.1:18100:8080'\$" && ! grep -qE "0\.0\.0\.0:|- '18100|- 18100" "$C"; t $(( $? == 0 )) "Port nur an 127.0.0.1:18100"
has "$C" "^    user: '997:996'\$" && has "$C" 'read_only: true' && has "$C" 'cap_drop: \[ALL\]' && has "$C" "no-new-privileges:true"; t $(( $? == 0 )) "Container als gn-nitter, schreibgeschützt, ohne Capabilities"
has "$C" "image: docker\.io/zedeus/nitter:$NIT_VERSION@sha256:[0-9a-f]{64}\$" && has "$C" 'image: docker\.io/valkey/valkey:[^@]+@sha256:[0-9a-f]{64}$'; t $(( $? == 0 )) "Abbilder mit Tag + Digest"
awk '/^  valkey:/{v=1} /^  nitter:/{v=0} v' "$C" > "$T/valkey.yml"; ! grep -q 'ports:' "$T/valkey.yml" && has "$C" '^  intern:$' && has "$C" '^    internal: true$' && has "$T/valkey.yml" "'--save', ''"; t $(( $? == 0 )) "Valkey ohne Port, nur internes Netz, ohne Speichern"
has "$C" "^      - '$CONF_DIR/nitter:/etc/nitter:ro'\$" && has "$C" 'NITTER_SESSIONS_FILE: /etc/nitter/sessions\.jsonl' && has "$C" 'NITTER_CONF_FILE: /etc/nitter/nitter\.conf'; t $(( $? == 0 )) "Einstellungen nur lesbar eingebunden"
has "$N" '^enableRSS = true$' && has "$N" '^enableDebug = false$' && has "$N" '^redisHost = "nitter-valkey"$' && has "$N" '^hostname = "127\.0\.0\.1:18100"$' && has "$N" '^https = false$'; t $(( $? == 0 )) "nitter.conf: RSS an, Debug aus, Valkey intern"
H=$(sed -n 's/^hmacKey = "\(.*\)"$/\1/p' "$N"); [[ "$H" =~ ^[0-9a-f]{64}$ ]] && has "$CONF_DIR/nitter.env" "^NITTER_HMAC_KEY='$H'\$"; t $(( $? == 0 )) "hmacKey zufällig (64 Hex), in nitter.env gemerkt"
! grep -qF "$H" "$T/screen.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "hmacKey nie auf dem Bildschirm / in Befehlszeilen"
U=$NIT_UNIT_DIR/ghostnode-nitter.service; has "$U" 'ExecStart=/usr/bin/docker compose -p ghostnode-nitter' && has "$U" 'Requires=docker\.service'; t $(( $? == 0 )) "systemd-Dienst ghostnode-nitter (Compose)"
has "$LOG" '^need_port 18100 docker-proxy$' && has "$LOG" '^docker compose -p ghostnode-nitter .* pull -q$' && has "$LOG" '^svc enable ghostnode-nitter$' && has "$LOG" '^mstdn_docker$'; t $(( $? == 0 )) "Port geprüft, Abbilder geladen, Dienst an"
has "$E" "^SOCIALAPI_NITTER_LOCAL='127\.0\.0\.1:18100'\$" && has "$E" "^SOCIALAPI_NITTER='besitzerin'\$" && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "GhostSocial API auf die eigene Instanz gestellt (nur Besitzerin) und neu gestartet"
R=$(set -a; . "$E"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load();console.log(c.nitter.mode+" "+(c.nitter.local&&c.nitter.local.id))' "$SA_DIR" 2>&1)
is "$R" "besitzerin 127.0.0.1:18100" "Dienst liest die eigene Instanz"
has "$OUT" 'WARN Noch kein X-Konto hinterlegt' && grep -q 'NIE dein Hauptkonto' "$T/screen.txt"; t $(( $? == 0 )) "Hinweis: Konto fehlt + Warnung Zweitkonto"
! grep -qE 'ufw|iptables|nginx|listen 443' "$C" "$U"; ! root_block nitter | grep -v '^ *#' | grep -qE 'ufw |fw_open|sites-enabled|certbot'; t $(( $? == 0 )) "keine Firewall-Öffnung, kein vhost, kein Zertifikat"

# ---- wiederholen: hmacKey bleibt; geänderte conf → Neustart; Port nur beim ersten Mal geprüft
: > "$LOG"; ( nit_install ) >/dev/null 2>&1
is "$(sed -n 's/^hmacKey = "\(.*\)"$/\1/p' "$N")" "$H" "hmacKey bleibt bei Updates"
! has "$LOG" '^need_port' && ! has "$LOG" 'restart nitter$'; t $(( $? == 0 )) "update ohne Änderung: kein Neustart von Nitter"
sed -i 's/^enableRSS = true$/enableRSS = false/' "$N"; : > "$LOG"; ( nit_install ) >/dev/null 2>&1
has "$N" '^enableRSS = true$' && has "$LOG" 'restart nitter$'; t $(( $? == 0 )) "von Hand geänderte conf wird ersetzt und neu eingelesen"

# ---- konto: nur stdin/unsichtbar, nie argv, nie Ausgabe; Liste nur Namen; ersetzen, entfernen
TOK=0123456789abcdef0123456789abcdef01234567; CT0=$(printf 'c%.0s' $(seq 1 32))fedcba9876543210fedcba9876543210
: > "$OUT"; ( ARGS=(konto); cmd_nitter ) < /dev/null >/dev/null 2>&1; has "$OUT" 'DIE Bitte direkt im Terminal'; t $(( $? == 0 )) "konto ohne Terminal und ohne --stdin: abgelehnt"
: > "$OUT"; : > "$LOG"; printf '%s\n%s\n%s\n' "auth_token=$TOK" " $CT0 " "@Zweit_Konto" | ( ARGS=(konto --stdin); cmd_nitter ) > "$T/k1.txt" 2>&1
is "$(cat "$S")" "{\"kind\":\"cookie\",\"username\":\"Zweit_Konto\",\"auth_token\":\"$TOK\",\"ct0\":\"$CT0\"}" "konto: eine JSON-Zeile im Nitter-Format (kind cookie)"
is "$(stat -c %a "$S")" "600" "Konten-Datei bleibt 0600"
has "$LOG" "^chown gn-nitter:gn-nitter $CONF_DIR/nitter/\.sessions\." && has "$LOG" 'restart nitter$'; t $(( $? == 0 )) "Datei gehört gn-nitter, Nitter neu gestartet"
! grep -rqF -e "$TOK" -e "$CT0" "$T/k1.txt" "$OUT" "$LOG" "$E" "$CONF_DIR/nitter.env" "$N"; t $(( $? == 0 )) "Cookie-Werte nie auf Bildschirm, in Befehlszeilen oder anderen Dateien"
grep -q 'NIE dein Hauptkonto' "$T/k1.txt"; t $(( $? == 0 )) "konto: Grauzonen-Warnung"
printf '%s\n%s\n\n' "fedcba9876543210fedcba9876543210fedcba98" "$CT0" | ( ARGS=(konto --stdin); cmd_nitter ) >/dev/null 2>&1
printf '%s\n%s\n%s\n' "$TOK" "$CT0" "Neu_Name" | ( ARGS=(konto --stdin); cmd_nitter ) >/dev/null 2>&1
is "$(wc -l < "$S" | tr -d ' ')" "2" "zweites Konto dazu; gleiches auth_token ersetzt statt verdoppelt"
( ARGS=(konto liste); cmd_nitter ) > "$T/kl.txt" 2>&1
grep -q '1\. (ohne Namen)' "$T/kl.txt" && grep -q '2\. @Neu_Name' "$T/kl.txt" && ! grep -qF -e "$TOK" -e "$CT0" "$T/kl.txt"; t $(( $? == 0 )) "konto liste: nur Namen"
( nit_status ) > "$T/st.txt" 2>&1; has "$OUT" 'OK X-Konten: 2' && ! grep -qF -e "$TOK" -e "$CT0" "$T/st.txt" "$OUT"; t $(( $? == 0 )) "status: Anzahl der Konten, keine Werte"
for bad in "kurz|$CT0|" "$TOK|ab|" "$TOK|$CT0|viel-zu-lang-name-x" "$TOK;x|$CT0|" "\"$TOK\",\"x\":\"|$CT0|"; do
    cp "$S" "$T/s.bak"; : > "$OUT"
    printf '%s\n' "${bad//|/$'\n'}" | ( ARGS=(konto --stdin); cmd_nitter ) >/dev/null 2>&1
    has "$OUT" 'DIE .*nichts gespeichert' && cmp -s "$S" "$T/s.bak"; t $(( $? == 0 )) "ungültige Eingabe abgelehnt, Datei unverändert (${bad:0:12}…)"
done
: > "$OUT"; ( ARGS=(konto entfernen @Neu_Name); cmd_nitter ) >/dev/null 2>&1
is "$(wc -l < "$S" | tr -d ' ')" "1" "konto entfernen @NAME"
( ARGS=(konto entfernen 1); cmd_nitter ) >/dev/null 2>&1; [ -f "$S" ] && [ ! -s "$S" ]; t $(( $? == 0 )) "konto entfernen NR – Datei bleibt (leer), Nitter startet weiter"
: > "$OUT"; ( ARGS=(konto entfernen 'x;rm'); cmd_nitter ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode nitter konto entfernen'; t $(( $? == 0 )) "entfernen: nur NR oder @NAME"
for i in $(seq 1 10); do printf '%s\n%s\n\n' "$(printf '%040d' "$i")" "$CT0" | ( ARGS=(konto --stdin); cmd_nitter ) >/dev/null 2>&1; done
: > "$OUT"; printf '%s\n%s\n\n' "$(printf '%040d' 99)" "$CT0" | ( ARGS=(konto --stdin); cmd_nitter ) >/dev/null 2>&1
has "$OUT" 'DIE Höchstens 10 Konten' && is "$(wc -l < "$S" | tr -d ' ')" "10" "höchstens 10 Konten"

# unsichtbare Eingabe im Terminal (read -s): Werte erscheinen nicht in der Terminal-Ausgabe
if command -v script >/dev/null 2>&1; then
    : > "$S"; TSK=$T/tty.sh
    { declare -p CONF_DIR NIT_CONF_DIR NIT_COMPOSE_DIR NIT_USER NIT_UNIT NIT_PROJECT NIT_SESSIONS_MAX NIT_WARN OUT LOG 2>/dev/null
      declare -f nit_konto nit_konto_read nit_konto_save nit_konto_name nit_sessions nit_installed nit_dc nit_count ok warn die chown docker
      echo 'ARGS=(); nit_konto add'; } > "$TSK"
    # Eingabe erst nach den Fragen schicken (sonst zeigt die Terminal-Attrappe vorab Getipptes, bevor read -s das Echo abschaltet)
    TT=$( { command sleep 0.6; printf '%s\n' "$TOK"; command sleep 0.3; printf '%s\n' "$CT0"; command sleep 0.3; printf 'Tty_Konto\n'; command sleep 0.3; } | script -qec "bash $TSK" /dev/null 2>&1)
    grep -q '"username":"Tty_Konto"' "$S" && ! printf '%s' "$TT" | grep -qF -e "$TOK" -e "$CT0" && printf '%s' "$TT" | grep -q 'auth_token (unsichtbar)'; t $(( $? == 0 )) "Terminal: Cookies unsichtbar eingegeben und gespeichert"
fi

# ---- status: letzter Fehler ohne Geheimnisse
DOCKER_LOGS="[sessions] Rate limited, retrying UserTweets, session: cookie 123 (Zweit) auth_token=$TOK ct0 $CT0"
( nit_status ) > "$T/st2.txt" 2>&1
grep -q 'Letzter Fehler: .*Rate limited' "$T/st2.txt" && ! grep -qF -e "$TOK" -e "$CT0" "$T/st2.txt"; t $(( $? == 0 )) "status: letzter Fehler aus dem Protokoll, Werte geschwärzt"
has "$OUT" 'OK GhostSocial API fragt die eigene Instanz zuerst'; t $(( $? == 0 )) "status: Kopplung an die GhostSocial API"
HEALTH=000; : > "$OUT"; ( nit_status ) >/dev/null 2>&1; has "$OUT" 'WARN antwortet nicht auf 127\.0\.0\.1:18100'; t $(( $? == 0 )) "status: Health-Prüfung lokal"; HEALTH=200

# ---- entfernen: Container/Unit/Compose weg, Cookies gelöscht, GhostSocial API gelöst
: > "$OUT"; : > "$LOG"; ( ARGS=(entfernen); cmd_nitter ) >/dev/null 2>&1
[ ! -e "$C" ] && [ ! -e "$U" ] && [ ! -e "$S" ] && has "$LOG" 'down --remove-orphans' && has "$E" "^SOCIALAPI_NITTER_LOCAL=''\$"; t $(( $? == 0 )) "entfernen: Dienst, Compose, Cookies weg; GhostSocial API ohne eigene Instanz"
( NIT_COMPOSE_DIR=$T/falsch; nit_remove ) >/dev/null 2>&1; has "$OUT" 'DIE Ordner unklar'; t $(( $? == 0 )) "entfernen löscht nur den eigenen Ordner"
: > "$OUT"; ( ARGS=(konto); cmd_nitter ) >/dev/null 2>&1; has "$OUT" 'DIE Eigene Nitter-Instanz ist nicht eingerichtet'; t $(( $? == 0 )) "konto ohne Installation: Hinweis"

# ---- Befehl, Hilfe, Parser, Vervollständigung, Update-Haken, Lesesperre
: > "$OUT"; ( ARGS=(quatsch); cmd_nitter ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode nitter'; t $(( $? == 0 )) "unbekannter Unterbefehl → Hilfe"
grep -q '^    nitter) .*cmd_nitter ;;' "$RSRC" && grep -q '^  nitter \[status|install|update|konto' "$RSRC" && grep -q '\[ "$CMD" = nitter \] && continue' "$RSRC" && root_grep -q 'update versionen nitter bot'; t $(( $? == 0 )) "Befehl, Hilfe, Parser und Vervollständigung eingetragen"
grep -q 'if nit_installed; then ( nit_install ) || warn' "$RSRC"; t $(( $? == 0 )) "ghostnode update aktualisiert die Instanz (nur wenn eingerichtet)"
grep -q '^gn_modul_ok 57-nitter\.sh && \. "\$GN_MOD_DIR/57-nitter\.sh"' "$SCRIPT"; t $(( $? == 0 )) "Modul 57 wird geladen"
grep -q 'zedeus/nitter' "$HERE/../../server/module/57-nitter.sh" && grep -q 'AGPL-3.0' "$HERE/../../server/module/57-nitter.sh"; t $(( $? == 0 )) "Quelle (zedeus/nitter, AGPL-3.0) im Kommentar genannt"
echo "nitter_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
