#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111,SC2329   # Variablen/Attrappen werden von eval-geladenen Funktionen benutzt; „…“ ist Absicht
# Tests für GhostLabels (Block „gn-labels“) – nur Attrappen: PDS, plc.directory, systemctl, runuser, certbot, nginx. Alle Pfade in
# einem Wegwerf-Ordner, nur Beispiel-Domains/-DIDs, kein Netz.   bash tools/tests/labels_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
command -v node >/dev/null && [ "$(node -p 'process.versions.node.split(".")[0]')" -ge 22 ] || { echo "übersprungen: Node ≥ 22 fehlt"; exit 0; }
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR/backup.d"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
SKY_DIR=$T/opt/sky; SKY_DATA=$T/var/ghostnode-sky; SKY_ENV=$CONF_DIR/sky.env; SKY_KONTEN=$CONF_DIR/sky.konten
LB_DIR=$T/opt/labels; LB_DATA=$T/var/ghostnode-labels; LB_UNIT_DIR=$T/systemd; LB_NGINX_DIR=$T/nginx; LB_LE_LIVE=$T/le; LB_ACME=$T/acme
LB_TTY=$T/tty; LB_WAIT=2; LB_SRC=$HERE/../../server/labels; LB_POOL=$T/pool.conf
mkdir -p "$LB_UNIT_DIR" "$SKY_DIR" "$T/opt" "$T/var" "$LB_NGINX_DIR/sites-enabled"
APP_USER=ghostnode; DOMAIN=example.org; HAS_SYSTEMD=1; FRONT=nginx; NO_TLS=0; LE_EMAIL=x@example.invalid; ARGS=(); FAILS=0
eval "$(root_block sky | grep -E '^SKY_(VERSION|DIGEST|IMAGE_REPO|PORT|USER|UNIT|PROJECT|NAME|UPLOAD_MB|RESERVIERT|NACHLAUF)=')"
eval "$(root_block sky)"
eval "$(root_block labels)"
eval "$(root_func rand)"
eval "$(root_func kv_upsert)"
eval "$(declare -f lb_tool | sed '1s/lb_tool/lb_tool_echt/')"
lb_tool() { [ "$1" != ws ] || return "${WS_RC:-0}"; lb_tool_echt "$@"; }   # „ws“ ginge ins Netz (dafür: npm test)
declare -F cmd_labels lb_install lb_nginx_conf lb_einrichten lb_werte kv_upsert >/dev/null; t $(( $? == 0 )) "gn-labels-Block gefunden"

OUT=$T/out.log; LOG=$T/cmd.log; BODIES=$T/bodies.log; AUTH=$T/auth.log; : > "$OUT"; : > "$LOG"; : > "$BODIES"; : > "$AUTH"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }; svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }
need_port() { :; }; is_active() { return 0; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; install_node() { :; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }; sleep() { :; }; apt-get() { :; }; php_ver() { echo 8.3; }
NODNS=0; dns_ok() { [ "$NODNS" = 0 ]; }
nginx() { [ "${NGINX_BAD:-0}" = 0 ]; }
certbot() {
    echo "certbot $*" >> "$LOG"; local d=''
    case "$1" in
        certonly) while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && d=$2; shift; done
            mkdir -p "$LB_LE_LIVE/$d"; echo x > "$LB_LE_LIVE/$d/fullchain.pem"; echo x > "$LB_LE_LIVE/$d/privkey.pem" ;;
        delete) while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && d=$2; shift; done; rm -rf "${LB_LE_LIVE:?}/${d:?}" ;;
    esac
}
openssl() {
    case "$1" in x509) local a p=''; for a in "$@"; do [[ "$a" == */fullchain.pem ]] && p=${a%/fullchain.pem}; done; echo "    DNS:${p##*/}" ;; *) command openssl "$@" ;; esac
}
runuser() { local u=$2; shift 3; "$@"; }
dig() { case "$*" in *_atproto.labels.kurz.example*) echo "\"did=$DID\"" ;; esac; }

DID=did:plc:bbbbbbbbbbbbbbbbbbbbbbbb; H=labels.kurz.example
PLC=$T/plc.json; REC=$T/record.json
plc_reset() {
    cat > "$PLC" <<J
{"did":"$DID","rotationKeys":["did:key:zRecovery","did:key:zServer"],"alsoKnownAs":["at://$H"],
 "verificationMethods":{"atproto":"did:key:zSign","atproto_kem":"did:key:zKem"},
 "services":{"atproto_pds":{"type":"AtprotoPersonalDataServer","endpoint":"https://sky.example.org"},"extra":{"type":"X","endpoint":"https://x.example"}}}
J
}
py() { python3 -I -c "$@"; }
curl() {   # Attrappe: lokaler PDS, plc.directory, öffentliche Adressen
    local o='' w='' cfg='' url='' m=GET body='' resp='' code=200
    echo "curl $*" >> "$LOG"
    while [ $# -gt 0 ]; do
        case "$1" in
            -o) o=$2; shift ;; -w) w=$2; shift ;; --config) cfg=$2; shift ;; -X) m=$2; shift ;; -m|-H|--proto|--resolve|--max-filesize) shift ;;
            --data-binary) body=$(cat); shift ;; -*) ;; *) url=$1 ;;
        esac
        shift
    done
    [ -z "$cfg" ] || cat "$cfg" >> "$AUTH"
    [ -z "$body" ] || printf '%s %s\n' "${url##*/}" "$body" >> "$BODIES"
    case "$url" in
        */com.atproto.admin.getAccountInfo\?*) resp="{\"email\":\"${ACC_MAIL-owner@example.net}\",\"handle\":\"$H\"}" ;;
        */com.atproto.admin.updateAccountPassword) code=${PW_CODE:-200} ;;
        */com.atproto.server.createSession) code=${LOGIN_CODE:-200}; resp='{"accessJwt":"JWT.GEHEIM.access","refreshJwt":"JWT.GEHEIM.refresh","did":"'$DID'"}' ;;
        */com.atproto.identity.requestPlcOperationSignature) code=${REQ_CODE:-200} ;;
        */com.atproto.identity.signPlcOperation)
            code=${SIGN_CODE:-200}
            resp=$(printf '%s' "$body" | TAMPER=${TAMPER:-} py 'import json, os, sys
d = json.load(open(sys.argv[1])); b = json.load(sys.stdin); b.pop("token")
d.update(b); d.pop("did"); d["sig"] = "x"; d["prev"] = "y"; d["type"] = "plc_operation"
if os.environ["TAMPER"]: d["rotationKeys"] = ["did:key:zFremd"]
print(json.dumps({"operation": d}))' "$PLC") ;;
        */com.atproto.identity.submitPlcOperation)
            code=${SUBMIT_CODE:-200}
            [ "$code" != 200 ] && [ -z "${SUBMIT_APPLIES:-}" ] || printf '%s' "$body" | py 'import json, sys
op = json.load(sys.stdin)["operation"]; op.pop("sig"); op.pop("prev"); op.pop("type"); op["did"] = sys.argv[2]; json.dump(op, open(sys.argv[1], "w"))' "$PLC" "$DID" ;;
        https://plc.directory/*/data) [ "${PLC_DOWN:-0}" = 0 ] || return 22; resp=$(cat "$PLC") ;;
        */com.atproto.repo.getRecord\?*) if [ -f "$REC" ]; then resp="{\"value\":$(cat "$REC")}"; else code=400; resp='{"error":"RecordNotFound"}'; fi ;;
        */com.atproto.repo.putRecord) printf '%s' "$body" | py 'import json, sys; json.dump(json.load(sys.stdin)["record"], open(sys.argv[1], "w"))' "$REC" ;;
        */com.atproto.repo.deleteRecord) rm -f "$REC" ;;
        */com.atproto.server.deleteSession) ;;
        http://127.0.0.1:18200/xrpc/_health) [ "${DOWN:-0}" = 0 ] && resp='{"version":"ghostnode-labels/0"}' ;;
        http://127.0.0.1:*/_health) resp='{"version":"0.4.0"}' ;;
        https://$H/xrpc/com.atproto.label.queryLabels\?*) resp='{"labels":[]}' ;;
        "https://$H/xrpc/com.atproto.label.queryLabels") code=403 ;;
        "https://$H/") code=404 ;;
        "https://$H/xrpc/_health") ;;
        https://example.org/labelsync.php) code=${SYNC_CODE:-403} ;;
        *) code=404 ;;
    esac
    if [ -n "$o" ] && [ "$o" != /dev/null ]; then printf '%s' "$resp" > "$o"; elif [ -z "$o" ]; then printf '%s' "$resp"; fi
    [ -z "$w" ] || printf '%s' "$code"
}
run() { : > "$OUT"; ( "$@" ) > "$T/stdout" 2>&1 < /dev/null; }
lb() { ARGS=("$@"); cmd_labels; }
reset_konto() { printf '%s %s ok\n' "$H" "$DID" > "$SKY_KONTEN"; }
sky_on() {
    printf "PDS_ADMIN_PASSWORD='%s'\nPDS_EMAIL_SMTP_URL='smtp://mail.example.org'\n" adminpw-geheim > "$SKY_ENV"
    : > "$SKY_DIR/docker-compose.yml"
}
printf 'env[GN_X] = "1"\n' > "$LB_POOL"; : > "$CONF_DIR/web.env"
E=$CONF_DIR/labels.env; K=$CONF_DIR/labels.key; N=$LB_NGINX_DIR/sites-available/ghostnode-labels.conf

# ---- 1. ohne Voraussetzungen
run lb status; has "$OUT" 'nicht eingerichtet'; t $(( $? == 0 )) "status ohne Installation"
run lb install --domain=$H; t $(( $? != 0 )) "ohne GhostSky abgelehnt"; has "$OUT" 'ghostnode sky install'; t $(( $? == 0 )) "… mit Hinweis"
sky_on
run lb install --domain=$H; t $(( $? != 0 )) "ohne Labeler-Konto abgelehnt"; has "$OUT" 'sky konto name labels'; t $(( $? == 0 )) "… nennt die Schritte"
[ ! -e "$K" ] && [ ! -e "$E" ]; t $(( $? == 0 )) "… nichts geschrieben"
reset_konto
for d in example.org sky.example.org www.kurz.example 'labels.' 'labels.kurz.example;x'; do run lb install --domain="$d"; t $(( $? != 0 )) "Adresse abgelehnt: $d"; done
printf 'server { server_name %s; }\n' "$H" > "$LB_NGINX_DIR/sites-enabled/fremd.conf"
run lb install --domain=$H; t $(( $? != 0 )) "belegte Adresse abgelehnt"; rm -f "$LB_NGINX_DIR/sites-enabled/fremd.conf"

# ---- 2. Installation
: > "$LOG"; ( sky_write() { case "$1" in "$K") cat >/dev/null; return 1 ;; esac; command cat > "$1"; }; run lb install --domain=$H; exit $? ); t $(( $? != 0 )) "Schlüssel nicht schreibbar: Abbruch"; [ ! -e "$LB_UNIT_DIR/ghostnode-labels.service" ]; t $(( $? == 0 )) "… nichts gestartet"
: > "$LOG"; run lb install --domain=$H; t $(( $? == 0 )) "install ($(tail -n 3 "$OUT" | tr '\n' ' '))"
KEY=$(cat "$K" 2>/dev/null); SEC=$(sed -n "s/^LABELS_SYNC_SECRET='\(.*\)'/\1/p" "$E")
[[ "$KEY" =~ ^[0-9a-f]{64}$ && "$SEC" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "Schlüssel und Geheimnis erzeugt"
[ "$(stat -c %a "$K")" = 600 ] && [ "$(stat -c %a "$E")" = 600 ] && [ "$(stat -c %a "$LB_DATA")" = 700 ]; t $(( $? == 0 )) "Rechte 0600/0600/0700"
P=$CONF_DIR/labels.public; [ "$(stat -c %a "$P")" = 640 ] && has "$P" "LABELS_DID='$DID'" && ! grep -qF -e "$KEY" -e "$SEC" "$P"; t $(( $? == 0 )) "public ohne Geheimnisse"
U=$LB_UNIT_DIR/ghostnode-labels.service
for l in "User=gn-labels" "LoadCredential=key:$K" "LoadCredential=env:$E" "NoNewPrivileges=yes" "ProtectSystem=strict" "ReadWritePaths=$LB_DATA" "CapabilityBoundingSet=" "Environment=LABELS_SYNC_URL=https://example.org/labelsync.php" "Environment=LABELS_DID=$DID"; do
    grep -qxF -- "$l" "$U"; t $(( $? == 0 )) "Unit: $l"
done
! grep -qF -e "$KEY" -e "$SEC" "$U"; t $(( $? == 0 )) "Unit ohne Geheimnisse"
[ -f "$LB_DIR/app.js" ] && [ -f "$LB_DIR/defs.js" ] && [ ! -e "$LB_DIR/test" ]; t $(( $? == 0 )) "Code ohne Tests eingespielt"
grep -qxF "env[GN_LABELS_SYNC_SECRET] = \"$SEC\"" "$LB_POOL" && grep -qxF "env[GN_LABELS_HOST] = \"$H\"" "$LB_POOL" && grep -qF "GN_LABELS_DID='$DID'" "$CONF_DIR/web.env" && grep -qxF 'env[GN_X] = "1"' "$LB_POOL"; t $(( $? == 0 )) "Webseite: nur Sync-Geheimnis, Adresse, DID"
! grep -qF "$KEY" "$LB_POOL" "$CONF_DIR/web.env"; t $(( $? == 0 )) "Webseite kennt den Signierschlüssel nie"
[ -f "$LB_UNIT_DIR/ghostnode-labels-werte.timer" ] && has "$LB_UNIT_DIR/ghostnode-labels-werte.service" 'labels werte auto'; t $(( $? == 0 )) "Zeitschalter für neue Abzeichen"
has "$LOG" "certbot certonly .*--cert-name $H -d $H"; t $(( $? == 0 )) "Zertifikat"
! grep -qF -e "$KEY" -e "$SEC" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "Geheimnisse nie in Ausgabe oder Argumenten"

# ---- 3. nginx
has "$N" "server_name $H;" && has "$N" 'location = /xrpc/com.atproto.label.subscribeLabels' && has "$N" 'proxy_set_header Upgrade \$http_upgrade;'; t $(( $? == 0 )) "nginx: WebSocket"
[ "$(sed -n '/listen 443/,$p' "$N" | grep -cE '^    location ')" = 5 ] && has "$N" 'location / \{ return 404; \}' && ! has "$N" 'createReport|admin|proxy_add_x_forwarded_for'; t $(( $? == 0 )) "nginx: nur die erlaubten Wege"
[ "$(grep -c 'limit_except GET { deny all; }' "$N")" = 3 ]; t $(( $? == 0 )) "nginx: nur GET an den Dienst"
has "$N" "return 200 \"$DID\""; t $(( $? == 0 )) "nginx: Handle-Nachweis"
mv "$LB_LE_LIVE" "$LB_LE_LIVE.x"; lb_nginx_conf an "$H" "$DID" > "$T/notls"; mv "$LB_LE_LIVE.x" "$LB_LE_LIVE"
! has "$T/notls" 'proxy_pass|ssl_cert' && has "$T/notls" 'return 503'; t $(( $? == 0 )) "ohne Zertifikat nur ACME + 503"
cp "$N" "$T/an.conf"; NGINX_BAD=1 run lb install; t $(( $? != 0 )) "nginx-Fehler: Abbruch"; cmp -s "$N" "$T/an.conf"; t $(( $? == 0 )) "… alter Block bleibt"

# ---- 4. zweiter Lauf, Schlüsselverlust
run lb install; t $(( $? == 0 )) "zweiter Lauf"; [ "$(cat "$K")" = "$KEY" ] && grep -qF "$SEC" "$E"; t $(( $? == 0 )) "… gleiche Schlüssel"
run lb install --domain=labels.anders.example; t $(( $? != 0 )) "Adresswechsel nicht still"
echo '{}' > "$LB_DATA/labels.jsonl"; mv "$K" "$K.weg"
run lb install; t $(( $? != 0 )) "Protokoll ohne Schlüssel: Abbruch"; [ ! -e "$K" ]; t $(( $? == 0 )) "… kein neuer Schlüssel"
mv "$K.weg" "$K"; : > "$LB_DATA/labels.jsonl"

# ---- 5. einrichten: Voraussetzungen
plc_reset; cp "$PLC" "$T/plc.alt"
printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"
ACC_MAIL=labels@sky.example.org run lb einrichten; t $(( $? != 0 )) "Platzhalter-E-Mail abgelehnt"; has "$OUT" 'keine echte E-Mail'; t $(( $? == 0 )) "… klar gemeldet"
! grep -q 'email\|@' <(grep '^DIE' "$OUT" | grep -v 'ADRESSE'); t $(( $? == 0 )) "… Adresse nicht ausgegeben"
sed -i '/SMTP/d' "$SKY_ENV"; : > "$BODIES"
run lb einrichten; t $(( $? != 0 )) "ohne Mailversand abgelehnt"; has "$OUT" 'keinen Mailversand'; t $(( $? == 0 )) "… klar gemeldet"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… nichts geschickt"
sky_on
echo nein > "$LB_TTY"; run lb einrichten; t $(( $? != 0 )) "Abbruch bei „nein“"; ! has "$BODIES" 'createSession|submitPlc'; t $(( $? == 0 )) "… ohne Anmeldung und Senden"
printf 'ja\nfalsch!\n' > "$LB_TTY"; : > "$BODIES"; run lb einrichten; t $(( $? != 0 )) "ungültiger Code"; ! has "$BODIES" 'signPlc|submitPlc'; t $(( $? == 0 )) "… nicht signiert"
printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; : > "$BODIES"; SIGN_CODE=400 run lb einrichten; t $(( $? != 0 )) "Code abgelehnt"; ! has "$BODIES" 'submitPlc'; t $(( $? == 0 )) "… nicht gesendet"
: > "$BODIES"; TAMPER=1 run lb einrichten; t $(( $? != 0 )) "abweichende Signatur"; ! has "$BODIES" '^com.atproto.identity.submitPlc'; t $(( $? == 0 )) "… NICHT gesendet"
[ "$(tail -n 1 "$BODIES" | cut -d' ' -f1)" = com.atproto.admin.updateAccountPassword ]; t $(( $? == 0 )) "… Passwort danach wieder erneuert"
cmp -s "$PLC" "$T/plc.alt"; t $(( $? == 0 )) "… Verzeichnis unverändert"

# ---- 6. einrichten gelingt
: > "$BODIES"; : > "$LOG"; : > "$AUTH"; run lb einrichten; t $(( $? == 0 )) "einrichten ($(tail -n 4 "$OUT" | tr '\n' ' '))"
py 'import json, sys
a = json.load(open(sys.argv[1])); b = json.load(open(sys.argv[2]))
assert b["rotationKeys"] == a["rotationKeys"] and b["alsoKnownAs"] == a["alsoKnownAs"]
assert all(b["verificationMethods"][k] == v for k, v in a["verificationMethods"].items())
assert all(b["services"][k] == v for k, v in a["services"].items())
assert b["services"]["atproto_labeler"] == {"type": "AtprotoLabeler", "endpoint": "https://labels.kurz.example"}
assert b["verificationMethods"]["atproto_label"].startswith("did:key:zQ3s")' "$T/plc.alt" "$PLC"; t $(( $? == 0 )) "PLC: nur ergänzt, alles Vorhandene erhalten"
B=$(ls "$CONF_DIR"/labels.plc-vorher-*.json 2>/dev/null | tail -n 1); [ -n "$B" ] && [ "$(stat -c %a "$B")" = 600 ]; t $(( $? == 0 )) "alter Stand gesichert"
has "$T/stdout" 'remove --eintrag'; t $(( $? == 0 )) "Rückweg genannt"
py 'import json, sys
r = json.load(open(sys.argv[1]))
assert len(r["policies"]["labelValues"]) == 8 and r["subjectTypes"] == [] and r["reasonTypes"] == []
assert all(d["severity"] == "inform" and d["blurs"] == "none" and d["defaultSetting"] == "warn" and d["adultOnly"] is False and [l["lang"] for l in d["locales"]] == ["de", "en"] for d in r["policies"]["labelValueDefinitions"])' "$REC"; t $(( $? == 0 )) "Datensatz: 8 Werte, inform/none/warn, de+en, keine Meldestelle"
[ "$(grep -c '^com.atproto.server.createSession' "$BODIES")" = 2 ] && [ "$(grep -c 'deleteSession' "$LOG")" = 2 ] && [ "$(tail -n 1 "$BODIES" | cut -d' ' -f1)" = com.atproto.admin.updateAccountPassword ]; t $(( $? == 0 )) "Sitzungen beendet, Passwort zuletzt erneuert"
[ "$(grep -o '"password":"[^"]*"' "$BODIES" | sort -u | wc -l)" -ge 3 ]; t $(( $? == 0 )) "immer neue Passwörter"
! grep -qE 'JWT\.GEHEIM|adminpw-geheim|ABCDE-FGHIJ|"password"' "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "Token, Passwörter, Code nie in Argumenten/Ausgabe"
: > "$BODIES"; run lb einrichten; t $(( $? == 0 )) "zweites einrichten"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… nichts zu tun, keine Anmeldung"

# ---- 7. Abzeichen veröffentlichen
rm -f "$T/rec.sav"; mv "$REC" "$T/rec.sav"; : > "$BODIES"; run lb werte auto; t $(( $? == 0 )) "auto ohne Datensatz"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… veröffentlicht nie das erste Mal"
mv "$T/rec.sav" "$REC"; : > "$BODIES"; run lb werte auto; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "auto ohne Änderung: keine Anmeldung"
printf '{"fassung":10,"eigene":[{"val":"code-fuchs","art":"selbst","zustand":"aktiv","angelegt":5,"name_de":"Code-Fuchs","name_en":"Code fox","text_de":"a","text_en":"b"}]}\n' > "$LB_DATA/definitionen.json"
run lb status; has "$OUT" 'warten auf Veröffentlichung'; t $(( $? == 0 )) "status meldet ausstehende Abzeichen"
: > "$BODIES"; run lb werte auto; t $(( $? == 0 )) "auto veröffentlicht"; has "$REC" 'code-fuchs'; t $(( $? == 0 )) "… neues Abzeichen im Datensatz"
[ "$(tail -n 1 "$BODIES" | cut -d' ' -f1)" = com.atproto.admin.updateAccountPassword ]; t $(( $? == 0 )) "… Passwort danach erneuert"
printf '{"fassung":11,"eigene":[]}\n' > "$LB_DATA/definitionen.json"; : > "$BODIES"; run lb werte; t $(( $? != 0 )) "Veröffentlichtes verschwindet nie still"; [ ! -s "$BODIES" ]; t $(( $? == 0 )) "… nichts geändert"
rm -f "$LB_DATA/definitionen.json" "$REC"; run lb werte; t $(( $? == 0 )) "werte von Hand (erstes Mal)"
LOGIN_CODE=401 PW_CODE=200 run lb werte; t $(( $? == 0 )) "ohne Änderung keine Anmeldung nötig"

# ---- 8. status, check
run lb check; t $(( $? == 0 )) "check ($(grep FAIL "$OUT" | tr '\n' ' '))"; has "$OUT" 'Probe-Signatur gültig'; t $(( $? == 0 )) "… Probe"
FAILS=0; py 'import json, sys; d = json.load(open(sys.argv[1])); d["verificationMethods"]["atproto_label"] = "did:key:zQ3sFremd"; json.dump(d, open(sys.argv[1], "w"))' "$PLC"
run lb check; t $(( $? != 0 )) "check meldet falschen Schlüssel"
plc_reset; cp "$PLC" "$T/plc.alt"; FAILS=0; printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; run lb einrichten
SYNC_CODE=200 run lb check; t $(( $? != 0 )) "check meldet offene labelsync.php"; FAILS=0
SYNC_CODE=404 run lb check; t $(( $? == 0 )) "labelsync.php fehlt noch: nur Warnung"
: > "$OUT"; lb_check_kurz; has "$OUT" 'OK GhostLabels'; t $(( $? == 0 )) "ghostnode check"
DOWN=1 run lb_check_kurz; has "$OUT" 'FAIL'; t $(( $? == 0 )) "… meldet Ausfall"; FAILS=0

WS_RC=1 run lb check; t $(( $? != 0 )) "check meldet fehlenden Datenstrom"; FAILS=0

# ---- 9. Backup-Haken
W=$T/w; mkdir -p "$W"; echo '{"seq":1}' > "$LB_DATA/labels.jsonl"; echo '{"aus":[]}' > "$LB_DATA/ruecknahmen.json"
( . "$CONF_DIR/backup.d/labels.sh" ); [ "$(cat "$W/labels-labels.jsonl")" = '{"seq":1}' ] && [ "$(stat -c %a "$W/labels-labels.jsonl")" = 600 ]; t $(( $? == 0 )) "Backup-Haken"
[ "$(cat "$W/labels-ruecknahmen.json")" = '{"aus":[]}' ]; t $(( $? == 0 )) "… mit den Rücknahmen"

# ---- 10. Schlüsselwechsel
OLD=$(cat "$K")
printf 'nein\n' > "$LB_TTY"; run lb schluessel-wechsel; t $(( $? != 0 )) "Wechsel abgebrochen"; [ "$(cat "$K")" = "$OLD" ] && [ ! -e "$K.neu" ]; t $(( $? == 0 )) "… alter Schlüssel bleibt"
printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; SUBMIT_CODE=400 run lb schluessel-wechsel; t $(( $? != 0 )) "Senden abgelehnt"; [ "$(cat "$K")" = "$OLD" ] && [ ! -e "$K.neu" ]; t $(( $? == 0 )) "… alter Schlüssel bleibt"
: > "$LOG"; printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; run lb schluessel-wechsel; t $(( $? == 0 )) "Wechsel ($(tail -n 3 "$OUT" | tr '\n' ' '))"
[ "$(cat "$K")" != "$OLD" ] && [ "$(cat "$K.alt")" = "$OLD" ] && [ "$(stat -c %a "$K")" = 600 ]; t $(( $? == 0 )) "… neuer Schlüssel, alter als .alt"
[ "$(py 'import json,sys; print(json.load(open(sys.argv[1]))["verificationMethods"]["atproto_label"])' "$PLC")" = "$(lb_didkey "$K")" ]; t $(( $? == 0 )) "… passt zum Verzeichnis"
! has "$LOG" 'svc stop ghostnode-labels' && has "$LOG" 'svc restart ghostnode-labels'; t $(( $? == 0 )) "… Dienst läuft bis zum Tausch weiter, dann Neustart"
! grep -qF "$(cat "$K")" "$LOG" "$OUT" "$T/stdout"; t $(( $? == 0 )) "… nie ausgegeben"
OLD=$(cat "$K"); printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; SUBMIT_CODE=000 SUBMIT_APPLIES=1 run lb schluessel-wechsel; t $(( $? == 0 )) "verlorene Antwort: im Verzeichnis nachgesehen"; [ "$(cat "$K")" != "$OLD" ]; t $(( $? == 0 )) "… neuer Schlüssel"
OLD=$(cat "$K"); cp "$PLC" "$T/plc.vor"; printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; SUBMIT_CODE=500 run lb schluessel-wechsel; t $(( $? != 0 )) "Ausgang unklar"; NEU=$(cat "$K.neu" 2>/dev/null)
[ "$(cat "$K")" = "$OLD" ] && [ -n "$NEU" ] && ! grep -qF "$NEU" "$OUT" "$T/stdout" "$LOG"; t $(( $? == 0 )) "… alter Schlüssel bleibt aktiv, der neue geht nicht verloren"
printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; run lb einrichten; t $(( $? != 0 )) "einrichten bei offenem Wechsel abgelehnt"; cmp -s "$PLC" "$T/plc.vor"; t $(( $? == 0 )) "… Verzeichnis unverändert"
run lb status; has "$OUT" 'Schlüsselwechsel ist offen'; t $(( $? == 0 )) "status nennt den offenen Wechsel"
printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; run lb schluessel-wechsel; t $(( $? == 0 )) "zweiter Versuch"; [ "$(cat "$K")" = "$NEU" ] && [ ! -e "$K.neu" ]; t $(( $? == 0 )) "… mit demselben neuen Schlüssel"

# ---- 11. aus / an / entfernen
run lb aus; t $(( $? == 0 )) "aus"; has "$N" 'return 503' && ! has "$N" 'proxy_pass'; t $(( $? == 0 )) "… nur 503"
run lb install; [ -f "$LB_DIR/aus" ]; t $(( $? == 0 )) "Update schaltet nicht wieder ein"
run lb an; t $(( $? == 0 )) "an"; has "$N" 'proxy_pass'; t $(( $? == 0 )) "… wieder offen"
run lb remove; t $(( $? != 0 )) "remove ohne Bestätigung"; [ -f "$E" ]; t $(( $? == 0 )) "… nichts geändert"
run lb remove --ja; t $(( $? == 0 )) "remove"
[ ! -e "$U" ] && [ ! -e "$N" ] && [ ! -e "$LB_DIR" ] && [ -f "$K" ] && [ -f "$E" ] && [ -f "$LB_DATA/labels.jsonl" ] && ! has "$LB_POOL" GN_LABELS; t $(( $? == 0 )) "… Dienst weg, Schlüssel und Protokoll bleiben"
OLD=$(cat "$K"); run lb install --domain=$H; t $(( $? == 0 )) "wieder einrichten"; [ "$(cat "$K")" = "$OLD" ] && grep -qF "$SEC" "$E"; t $(( $? == 0 )) "… gleiches Geheimnis"
run lb remove --ja   # Rückweg muss auch gehen, wenn der Dienst schon entfernt ist
: > "$BODIES"; printf 'ja\nABCDE-FGHIJ\n' > "$LB_TTY"; run lb remove --eintrag --daten-loeschen --ja; t $(( $? == 0 )) "Rückweg + Daten löschen ($(tail -n 3 "$OUT" | tr '\n' ' '))"
py 'import json, sys
d = json.load(open(sys.argv[1]))
assert "atproto_label" not in d["verificationMethods"] and "atproto_labeler" not in d["services"]
assert "atproto_kem" in d["verificationMethods"] and "extra" in d["services"] and len(d["rotationKeys"]) == 2' "$PLC"; t $(( $? == 0 )) "Rückweg entfernt nur die zwei Einträge"
[ ! -e "$REC" ] && [ ! -e "$K" ] && [ ! -e "$E" ] && [ ! -e "$LB_DATA" ]; t $(( $? == 0 )) "Datensatz und Daten weg"

echo "labels_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
