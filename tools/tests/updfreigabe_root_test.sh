#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für ⬆️ Update-Freigabe per Passkey (Überarbeitung nach Sicherheits-Prüfung H1/H2/M1/M2/L1):
#   - Block „gn-freigabe“: „ghostnode freigabe passkey neu“ (Registrierung auf der statischen Freigabe-Seite, Agent prüft, Fingerabdruck vergleichen),
#     „passkey add“ entfällt, „sperre“; Freigabe-Seite (nginx static, CSP) und Zertifikatsname
#   - Agent-Block „gn-update-agent“: Angebot (eigenes git, fester Zweig, nur vorwärts), Antwort prüfen (Herkunft genau https://freigabe.<DOMAIN>,
#     rpId, Challenge, UP+UV, Zähler, Signatur, einmalig), Not-Aus/Sperre, Einmal-Pins
#   - Block „gn-sec94“: Einmal-Pin in gn_git_update, fester Zweig
# Echte openssl-Signaturen (ES256, EdDSA, RS256) mit Wegwerf-Schlüsseln, Wegwerf-Git-Repos – keine Webseite, keine echten Konten, nichts unter /etc.
# Aufruf: bash tools/tests/updfreigabe_root_test.sh
set -uo pipefail
umask 022   # wie root auf dem Server – der Agent lehnt gruppen-/fremdschreibbare Ordner ab (umask 0002 ließe sonst alles scheitern)
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -q -- "$2" "$1"; t $(( $? == 0 )) "$3"; }
is() { if [ "$1" = "$2" ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $3 (erwartet „$2“, war „$1“)"; fi; }
rg() { grep "$@" "$RSRC"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
[ "$(id -u)" = 0 ] || { echo "updfreigabe_root_test: läuft nur als root (Rechte root 0700/0600 werden geprüft) – übersprungen"; exit 0; }

# ---- Einbindung
rg -q -- '^  freigabe passkey \[liste|neu|entfernen <fingerabdruck>\] | freigabe sperre \[status|an|aus\]$'; t $(( $? == 0 )) "Hilfe: freigabe passkey/sperre"
rg -qF -- "if act == 'update_commit': upd_offers[0] += 1; upd_offer(r, rid, arg, by, gid); continue"; t $(( $? == 0 )) "Agent: update_commit wird nur angeboten (auch über Claude), nie direkt ausgeführt"
! rg -q -- "approval_check(appr, rid, 'update_commit'\|update_commit.*job_allowed"; t $(( $? == 0 )) "Agent: update_commit nie über Geräte-Freigaben/job_allowed"
rg -q -- 'GN_GIT_PIN=webseite gn_git_update "$WEB_DIR"' && rg -q -- 'GN_GIT_PIN=installer gn_git_update "$self_repo" --hard' && rg -q -- 'GN_GIT_PIN=${MSTDN_GN_PIN:-} GN_GIT_BRANCH=$MSTDN_GN_BRANCH gn_git_update'
t $(( $? == 0 )) "Pins nur in Webseite, Installer, Mastodon-Fork"
! rg -qE -- "act (==|in) .*'(passkey|upk)_(add|del|neu)'"; t $(( $? == 0 )) "kein Agent-Auftrag zum Eintragen von Passkeys (nur Terminal)"
n=$(grep -c 'MSTDN_GN_PIN=mastodon' "$RSRC"); is "$n" 1 "Mastodon-Pin nur in „mastodon forkupdate“"
rg -q -- 'want web && \[ "$FRONT" = nginx \]; then all+=("freigabe.$DOMAIN")'; t $(( $? == 0 )) "Zertifikat: freigabe.<DOMAIN> in den Namen"
[ "$(rg -c -- 'upk_web_setup || warn')" = 2 ]; t $(( $? == 0 )) "install und update richten die Freigabe-Seite ein"
for f in index.html freigabe.js freigabe.css; do [ -f "$HERE/../../server/freigabe-web/$f" ]; t $(( $? == 0 )) "Freigabe-Seite: $f im Repo"; done
! grep -qiE '<script>|onclick=|onload=|style=' "$HERE/../../server/freigabe-web/index.html"; t $(( $? == 0 )) "Freigabe-Seite: kein Inline-Skript/-Stil"
! grep -q 'innerHTML' "$HERE/../../server/freigabe-web/freigabe.js"; t $(( $? == 0 )) "Freigabe-Seite: nur textContent (kein innerHTML)"
grep -q "userVerification: 'required'" "$HERE/../../server/freigabe-web/freigabe.js" && grep -q "attestation: 'none'" "$HERE/../../server/freigabe-web/freigabe.js" && grep -q "getPublicKey()" "$HERE/../../server/freigabe-web/freigabe.js"
t $(( $? == 0 )) "Freigabe-Seite: UV Pflicht, Attestation none, Fingerabdruck aus getPublicKey() im Browser"

# ---- nginx: statischer Block
eval "$(root_block web)"
declare -F nginx_site >/dev/null; t $(( $? == 0 )) "gn-web: nginx_site gefunden"
NG=$T/nginx; mkdir -p "$NG/sites-available" "$NG/sites-enabled"
( set +u
  CONF_DIR=$T/cd; DOMAIN=ghostnode.example; LIVE_PORT=1; WEB_DIR=$T/web
  nginx() { return 0; }; is_active() { return 0; }; svc() { :; }; die() { echo "DIE $*"; exit 1; }
  ln() { :; }
  sed -e "s#/etc/nginx#$NG#g" -e "s#/var/www/letsencrypt#$T/le#g" -e "s#/etc/letsencrypt#$T/le2#g" <<<"$(declare -f nginx_site)" > "$T/ns.sh"; . "$T/ns.sh"   # nie /etc anfassen
  nginx_site ghostnode-freigabe freigabe.ghostnode.example /var/www/ghostnode-freigabe static
  cp "$NG/sites-available/ghostnode-freigabe.conf" "$T/static.conf" ) > "$T/ns.log" 2>&1
S=$T/static.conf
has "$S" 'root /var/www/ghostnode-freigabe;' "nginx: Freigabe-Seite aus dem statischen Ordner"
has "$S" "frame-ancestors 'none'" "nginx: frame-ancestors 'none'"
has "$S" "script-src 'self'; style-src 'self';" "nginx: kein Inline-Skript/-Stil (CSP)"
has "$S" "connect-src 'self' https://ghostnode.example;" "nginx: Antworten nur an die eigene Webseite"
has "$S" 'limit_except GET HEAD { deny all; }' "nginx: nur GET/HEAD"
! grep -qE 'proxy_pass|fastcgi|php' "$S"; t $(( $? == 0 )) "nginx: kein Proxy, kein PHP $(head -c 300 "$T/ns.log")"

# ---- Schlüssel: ES256, EdDSA, RS256 + zweiter P-256
for k in es es2; do openssl ecparam -name prime256v1 -genkey -noout -out "$T/$k.key" 2>/dev/null; done
openssl genpkey -algorithm ed25519 -out "$T/ed.key" 2>/dev/null
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$T/rsa.key" 2>/dev/null
for k in es es2 ed rsa; do openssl pkey -in "$T/$k.key" -pubout -out "$T/$k.pub.pem" 2>/dev/null; done

# ---- Testhelfer: Agent mit Testpfaden + Wegwerf-Authenticator (CBOR, COSE, Signaturen)
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
AG=$T/ag; mkdir -p "$AG/req" "$AG/res" "$AG/web" "$AG/ans" "$AG/etc"; chmod 755 "$AG/web"
cp "$HERE/../../server/freigabe-web/index.html" "$AG/web/index.html"
UPKD=$AG/etc/update-passkeys
cat > "$T/ta.py" <<'PYT'
import sys, json, importlib.util, os, time, base64, subprocess, hashlib, struct
T = os.environ['T']; AG = os.environ['AG']
def agent():
    spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
    old = sys.argv; sys.argv = ['agent']; spec.loader.exec_module(a); sys.argv = old
    a.root_script_ok = lambda: (True, '')
    a.REQ = AG + '/req'; a.RES = AG + '/res'; a.SUPERUSERS = AG + '/superusers'; a.LOG = AG + '/agent.log'; a.APPROVALS_USED = AG + '/used.json'
    a.UPD_PASSKEYS = AG + '/etc/update-passkeys'; a.UPD_COUNTS = AG + '/etc/counts.json'; a.UPD_LOCK = AG + '/etc/update-sperre'
    a.UPD_WEB = AG + '/web'; a.UPD_ANSWERS = AG + '/ans'; a.UPD_PENDING = AG + '/offen'; a.UPD_REG = AG + '/reg'
    a.UPD_PIN_DIR = AG + '/pins'; a.UPD_INFO = AG + '/update-info.json'; a.UPD_MARK = AG + '/upd.mark'; a.UPD_MSTDN_SRC = AG + '/mstdn'
    a.S = AG
    a.conf = lambda: {'DOMAIN': 'ghostnode.example', 'WEB_DIR': AG + '/webrepo'}
    a.upd_web_panic = lambda: PANIC[0]
    return a
PANIC = [False]
b64u = lambda b: base64.urlsafe_b64encode(b).decode().rstrip('=')
def cb_head(mt, n):
    if n < 24: return bytes([(mt << 5) | n])
    if n < 256: return bytes([(mt << 5) | 24, n])
    if n < 65536: return bytes([(mt << 5) | 25]) + n.to_bytes(2, 'big')
    return bytes([(mt << 5) | 26]) + n.to_bytes(4, 'big')
def cb(v):
    if isinstance(v, bool): return b'\xf5' if v else b'\xf4'
    if isinstance(v, int): return cb_head(0, v) if v >= 0 else cb_head(1, -1 - v)
    if isinstance(v, bytes): return cb_head(2, len(v)) + v
    if isinstance(v, str): return cb_head(3, len(v.encode())) + v.encode()
    if isinstance(v, list): return cb_head(4, len(v)) + b''.join(cb(x) for x in v)
    if isinstance(v, dict): return cb_head(5, len(v)) + b''.join(cb(k) + cb(x) for k, x in v.items())
    raise ValueError(v)
def der_of(key):
    return subprocess.run(['openssl', 'pkey', '-in', T + '/' + key + '.key', '-pubout', '-outform', 'DER'], capture_output=True).stdout
def cose(key):
    d = der_of(key)
    if key in ('es', 'es2'): return {1: 2, 3: -7, -1: 1, -2: d[-64:-32], -3: d[-32:]}
    if key == 'ed': return {1: 1, 3: -8, -1: 6, -2: d[-32:]}
    t = subprocess.run(['openssl', 'rsa', '-in', T + '/rsa.key', '-noout', '-modulus'], capture_output=True, text=True).stdout.strip().split('=')[1]
    return {1: 3, 3: -257, -1: bytes.fromhex(t), -2: b'\x01\x00\x01'}
def sign(key, data):
    f = T + '/sig.in'; open(f, 'wb').write(data)
    if key == 'ed': return subprocess.run(['openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', T + '/ed.key', '-in', f], capture_output=True).stdout
    return subprocess.run(['openssl', 'dgst', '-sha256', '-sign', T + '/' + key + '.key', f], capture_output=True).stdout
CRED = {'es': b'cred-es-0123456789', 'es2': b'cred-es2-012345678', 'ed': b'cred-ed-0123456789', 'rsa': b'cred-rsa-012345678'}
def reg_answer(page, key='es', origin=None, rp=None, flags=0x45, challenge=None, typ='webauthn.create', cred=None):
    c = json.dumps({'type': typ, 'challenge': challenge or page['challenge'], 'origin': origin or 'https://' + page['rp'], 'crossOrigin': False}).encode()
    cid = CRED[key]
    ad = hashlib.sha256((rp or page['rp']).encode()).digest() + bytes([flags]) + struct.pack('>I', 0) + b'\x00' * 16 + struct.pack('>H', len(cid)) + cid + cb(cose(key))
    att = cb({'fmt': 'none', 'attStmt': {}, 'authData': ad})
    return {'id': b64u(cred or cid), 'cdj': b64u(c), 'att': b64u(att)}
def get_answer(page, key='es', origin=None, rp=None, flags=0x05, cnt=0, challenge=None, typ='webauthn.get', cred=None, cross=None, extra=b''):
    c = {'type': typ, 'challenge': challenge or page['challenge'], 'origin': origin or 'https://' + page['rp']}
    if cross is not None: c['crossOrigin'] = cross
    c = json.dumps(c).encode()
    ad = hashlib.sha256((rp or page['rp']).encode()).digest() + bytes([flags]) + struct.pack('>I', cnt) + extra
    return {'id': b64u(cred or CRED[key]), 'cdj': b64u(c), 'ad': b64u(ad), 'sig': b64u(sign(key, ad + hashlib.sha256(c).digest()))}
PYT
cat > "$T/upk_agent.py" <<'PYT'
import sys, os; sys.path.insert(0, os.environ['T']); import ta
a = ta.agent(); sys.exit(a.upk_cli(sys.argv[1:]))
PYT
cat > "$T/upk_answer.py" <<'PYT'
import sys, os, json; sys.path.insert(0, os.environ['T']); import ta
rid, mode = sys.argv[1], sys.argv[2]
page = json.load(open(os.environ['AG'] + '/web/r/' + rid + '.json'))
kw = {'es': {}, 'ed': {'key': 'ed'}, 'rsa': {'key': 'rsa'}, 'es2': {'key': 'es2'}, 'es2_be': {'key': 'es2', 'flags': 0x45 | 0x08}, 'bs_ohne_be': {'key': 'es2', 'flags': 0x45 | 0x10}, 'origin_main': {'origin': 'https://ghostnode.example'}, 'origin_evil': {'origin': 'https://evil.example'},
      'rp_main': {'rp': 'ghostnode.example'}, 'nouv': {'flags': 0x41}, 'challenge': {'challenge': ta.b64u(b'x' * 32)}, 'type': {'typ': 'webauthn.get'}, 'credid': {'cred': b'andere-id-12345'}}[mode]
json.dump(ta.reg_answer(page, **kw), open(os.environ['AG'] + '/ans/r-' + rid + '.json', 'w'))
PYT
export T AG

# ---- Block gn-freigabe: „ghostnode freigabe passkey neu“
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }; fail() { echo "FAIL $*" >> "$OUT"; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=root; WEB_DIR=$T/web; DOMAIN=ghostnode.example; CONF=$T/setup.conf; FRONT=nginx
eval "$(root_block admindev)"
eval "$(root_block freigabe)"
declare -F upk_neu upk_del upk_list upk_sperre upk_web_setup >/dev/null; t $(( $? == 0 )) "gn-freigabe: Passkey-Funktionen gefunden"
! declare -F upk_add >/dev/null; t $(( $? == 0 )) "alter Weg (Anmelde-Passkey der Webseite eintragen) ist entfernt"
UPK_DIR=$UPKD; UPK_ANSWERS=$AG/ans; UPK_LOCK=$AG/etc/update-sperre; UPK_WEB=$AG/web; FG_DIR=$T/approvers
upk_agent() {
    if [ "$ANS" = rsa_e1 ] && [ "$1" = --upk-reg-pruefen ]; then cat "$T/rsa_e1.json"; return 0; fi   # Agent-Antwort mit RSA-Exponent 1 (Prüfung der Shell)
    python3 "$T/upk_agent.py" "$@"
}
logger() { :; }
ANS=es; TYPE_OK=0; SYNC=''
upk_wait() { [ "$ANS" = none ] && return 1; [ "$ANS" = rsa_e1 ] && return 0; python3 "$T/upk_answer.py" "$1" "$ANS"; }
fpof() { openssl pkey -in "$T/$1.key" -pubout -outform DER 2>/dev/null | sha256sum | cut -d' ' -f1; }
upk_ask() {   # L-A: tippt die erfragten Stellen des Fingerabdrucks von der „Seite“ ab (TYPE_OK=0: vertippt/anderer Schlüssel)
    echo "FRAGE $1" >> "$OUT"
    case "$1" in *synchronisiert*) printf '%s' "$SYNC"; return 0 ;; esac
    local a b fp; a=$(sed -n 's/.*Zeichen \([0-9]*\)–[0-9]* und \([0-9]*\)–.*/\1/p' <<<"$1"); b=$(sed -n 's/.*Zeichen \([0-9]*\)–[0-9]* und \([0-9]*\)–.*/\2/p' <<<"$1")
    fp=$(fpof "${ANS%%_*}"); echo "POS $a $b" >> "$OUT"
    if [ "$TYPE_OK" = 1 ]; then printf '%s %s' "${fp:a-1:5}" "${fp:b-1:5}" | tr 'a-f' 'A-F'; else printf '%s' "${fp:b-1:5}${fp:a-1:5}"; fi
}
upk_tty() { [ "${TTY:-1}" = 1 ]; }
reset() { : > "$OUT"; }
run() { ARGS=("$@"); ( cmd_freigabe ) > "$T/stdout" 2>&1 < /dev/null; }
reset; run passkey add "$(printf 'a%.0s' {1..64})"; has "$OUT" 'DIE Entfällt: Update-Passkeys entstehen nur noch auf der Freigabe-Seite' "passkey add → entfällt (Anmelde-Passkeys zählen nie)"
TTY=0; reset; run passkey neu; has "$OUT" 'DIE Nur im Terminal' "passkey neu ohne Terminal → abgebrochen (kein --yes)"; TTY=1
for m in origin_main:Herkunft origin_evil:Herkunft rp_main:rpId nouv:Nutzerprüfung challenge:Challenge type:type credid:Schlüssel-ID; do
    ANS=${m%%:*}; reset; run passkey neu
    has "$OUT" "DIE Update-Passkey abgelehnt: .*${m#*:}" "Registrierung: ${m%%:*} → abgelehnt ($(grep -o 'DIE.*' "$OUT" | head -c 160))"
done
t "$([ -e "$UPKD" ] && [ -n "$(ls "$UPKD" 2>/dev/null)" ] && echo 0 || echo 1)" "nach Ablehnungen: nichts eingetragen"
ls "$AG/web/r/"*.json >/dev/null 2>&1; t $(( $? != 0 )) "Registrierung gilt einmal: statische Datei nach der Prüfung weg"
ANS=none; reset; run passkey neu; has "$OUT" 'DIE Keine Antwort von der Freigabe-Seite' "ohne Antwort → nichts eingetragen"
ANS=es; TYPE_OK=0; reset; run passkey neu
has "$OUT" 'FRAGE Tippe von der Freigabe-Seite die Zeichen [0-9]*–[0-9]* und [0-9]*–[0-9]* des Fingerabdrucks ab' "L-A: Terminal fragt 10 Zeichen an zufälligen Stellen ab"
has "$OUT" 'DIE Die Zeichen stimmen nicht' "L-A: falsche Zeichen → nichts eingetragen"
FPES=$(fpof es)
! grep -q "$(sed 's/.\{4\}/& /g;s/ $//' <<<"$FPES" | cut -c1-19)" "$T/stdout"; t $(( $? == 0 )) "L-A: Terminal zeigt den Fingerabdruck NICHT vor dem Abtippen"
CRED_ES=$(printf 'cred-es-0123456789' | base64 -w0 | tr '+/' '-_' | tr -d '=')
has "$T/stdout" "Schlüssel-ID (Anfang): ${CRED_ES:0:12}" "L-A: Terminal zeigt den Anfang der Schlüssel-ID"
has "$T/stdout" "https://freigabe.ghostnode.example/#r=" "Terminal zeigt den Link zur Freigabe-Seite"
P=$(sed -n 's/^POS //p' "$OUT"); a=${P% *}; b=${P#* }
t $(( a >= 1 && a <= 27 && b >= 33 && b <= 59 )) "L-A: Stellen in getrennten Hälften ($P)"
TYPE_OK=1; reset; run passkey neu; rc=$?
has "$T/stdout" "✔ Fingerabdruck stimmt: $(sed 's/.\{4\}/& /g;s/ $//' <<<"$FPES" | cut -c1-19)" "L-A: richtige Zeichen (Groß/Leerzeichen egal) → Fingerabdruck danach gezeigt"
t $(( rc == 0 )) "Registrierung ES256 → eingetragen $(cat "$OUT" | head -c 300)"
is "$(stat -c '%u %a' "$UPKD")/$(stat -c '%u %a' "$UPKD/$FPES.pem")/$(stat -c '%a' "$UPKD/$FPES.conf")" "0 700/0 600/600" "Ordner root 0700, Dateien root 0600"
has "$UPKD/$FPES.conf" '^rp=freigabe.ghostnode.example$' "rpId = genau freigabe.<DOMAIN>"
has "$UPKD/$FPES.conf" '^alg=-7$' "Algorithmus gespeichert"
ANS=ed; reset; run passkey neu; t $(( $? == 0 )) "Registrierung EdDSA → eingetragen"
ANS=rsa; reset; run passkey neu; t $(( $? == 0 )) "Registrierung RS256 → eingetragen $(grep -o 'DIE.*' "$OUT")"
ANS=es; reset; run passkey neu; has "$OUT" 'schon eingetragen\|abgelehnt' "derselbe Passkey zweimal → nicht doppelt"
reset; run passkey liste; has "$T/stdout" "$(sed 's/.\{4\}/& /g;s/ $//' <<<"$FPES" | cut -c1-19)" "liste: Fingerabdruck in Gruppen"
reset; run status; has "$OUT" 'OK 3 Update-Passkey(s) eingetragen' "status: Anzahl der Update-Passkeys"
# Registrierung: Wiederholung, Ablauf (direkt im Agent)
python3 - > "$T/reg.log" 2>&1 <<'PYT'
import sys, os, json, time; sys.path.insert(0, os.environ['T']); import ta
a = ta.agent()
r = a.upk_reg_new(); page = json.load(open(os.environ['AG'] + '/web/r/' + r['id'] + '.json'))
print('PAGE', page['rp'], page['art'], len(page['exclude']), oct(os.stat(os.environ['AG'] + '/web/r/' + r['id'] + '.json').st_mode & 0o777), oct(os.stat(a.UPD_REG + '/' + r['id'] + '.json').st_mode & 0o777), oct(os.stat(os.environ['AG'] + '/web/r').st_mode & 0o777))
json.dump(ta.reg_answer(page, key='es2'), open(a.UPD_ANSWERS + '/r-' + r['id'] + '.json', 'w'))
x1 = a.upk_reg_check(r['id']); json.dump(ta.reg_answer(page, key='es2'), open(a.UPD_ANSWERS + '/r-' + r['id'] + '.json', 'w')); x2 = a.upk_reg_check(r['id'])
print('REUSE', x1['ok'], x2['ok'], x2.get('why', '')[:70])
r = a.upk_reg_new(now=time.time() - 2000); page = json.load(open(os.environ['AG'] + '/web/r/' + r['id'] + '.json'))
json.dump(ta.reg_answer(page, key='es2'), open(a.UPD_ANSWERS + '/r-' + r['id'] + '.json', 'w'))
x3 = a.upk_reg_check(r['id']); print('EXPIRED', x3['ok'], 'abgelaufen' in x3.get('why', ''))
r = a.upk_reg_new(now=time.time() - 2000); r2 = a.upk_reg_new(); a.upk_cli(['--upk-reg-abbrechen', r2['id']])
os.makedirs(a.UPD_WEB + '/a', exist_ok=True); open(a.UPD_WEB + '/a/' + 'f' * 16 + '.json', 'w').write('{}')
a.upd_sweep()
print('SWEEP', os.path.exists(a.UPD_REG + '/' + r['id'] + '.json'), os.path.exists(a.UPD_WEB + '/r/' + r['id'] + '.json'), os.path.exists(a.UPD_WEB + '/r/' + r2['id'] + '.json'), os.path.exists(a.UPD_WEB + '/a/' + 'f' * 16 + '.json'))
for name, v in (('bool', {True: 1}), ('dup', None)):
    try: a.upd_cbor(ta.cb(v) if v else b'\xa2\x01\x01\x01\x02'); print('CBOR', name, 'angenommen')
    except ValueError: print('CBOR', name, 'abgelehnt')
k = ta.cose('rsa'); k[-2] = b'\x01'
try: a.upd_cose_der(k); print('RSAE1 angenommen')
except ValueError as e: print('RSAE1 abgelehnt', e)
k[-2] = b'\x01\x00\x00'
try: a.upd_cose_der(k); print('RSAEVEN angenommen')
except ValueError: print('RSAEVEN abgelehnt')
PYT
grep -q '^SWEEP False False False False$' "$T/reg.log"; t $(( $? == 0 )) "Agent räumt abgelaufene Registrierungen und verwaiste Dateien der Seite weg; Abbruch verwirft sofort $(grep SWEEP "$T/reg.log") $(tail -4 "$T/reg.log")"
grep -q '^CBOR bool abgelehnt$' "$T/reg.log" && grep -q '^CBOR dup abgelehnt$' "$T/reg.log"; t $(( $? == 0 )) "CBOR: Schlüssel true/false und doppelte Schlüssel abgelehnt"
grep -q '^RSAE1 abgelehnt' "$T/reg.log" && grep -q '^RSAEVEN abgelehnt' "$T/reg.log"; t $(( $? == 0 )) "RSA-Exponent 1 bzw. gerade → im Agent abgelehnt" 
grep -q '^PAGE freigabe.ghostnode.example registrierung 3 0o644 0o600 0o711$' "$T/reg.log"; t $(( $? == 0 )) "Registrierung: statische Datei 0644 (root), Nonce bei root 0600, vorhandene Passkeys ausgeschlossen $(head -c 400 "$T/reg.log")"
grep -q "^REUSE True False Registrierung unbekannt oder schon benutzt" "$T/reg.log"; t $(( $? == 0 )) "Registrierung (Nonce) nur einmal benutzbar $(grep REUSE "$T/reg.log")"
grep -q '^EXPIRED False True$' "$T/reg.log"; t $(( $? == 0 )) "Registrierung nach 15 Minuten abgelaufen"
# L-F: synchronisierter Passkey (BE) nur mit ausdrücklicher Bestätigung; BS ohne BE → abgelehnt
ANS=es2_be; SYNC=''; reset; run passkey neu
has "$T/stdout" 'Synchronisierter Passkey – liegt bei Apple/Google/Microsoft, US-Anbieter (CLOUD Act)' "L-F: Warnung im Terminal"
has "$OUT" 'DIE Abgebrochen – synchronisierter Passkey nicht bestätigt' "L-F: ohne „synchronisiert“ → nichts eingetragen"
ANS=bs_ohne_be; reset; run passkey neu; has "$OUT" 'DIE Update-Passkey abgelehnt: Flags widersprechen sich' "BS ohne BE → abgelehnt"
FPES2=$(fpof es2)
ANS=es2_be; SYNC=synchronisiert; reset; run passkey neu
t "$([ -e "$UPKD/$FPES2.pem" ] && grep -qx 'be=1' "$UPKD/$FPES2.conf" && echo 1 || echo 0)" "L-F: mit „synchronisiert“ eingetragen, be=1 vermerkt $(grep -o 'DIE.*' "$OUT")"
rm -f "$UPKD/$FPES2."*
grep -q "r-sync" "$HERE/../../server/freigabe-web/index.html" && grep -q 'flags & 0x08' "$HERE/../../server/freigabe-web/freigabe.js"; t $(( $? == 0 )) "L-F: Warnung auch auf der Seite (BE aus authenticatorData)"
# RSA-Exponent 1: die Shell prüft selbst (zusätzlich zum Agent)
python3 - <<'PYT'
import sys, os, json, hashlib; sys.path.insert(0, os.environ['T']); import ta
a = ta.agent(); n = ta.cose('rsa')[-1]
rsa = a.upd_der(0x30, a.upd_der_uint(n) + a.upd_der_uint(b'\x01'))
der = a.upd_der(0x30, a.upd_der(0x30, a.UPD_OID_RSA + b'\x05\x00') + a.upd_der(0x03, b'\0' + rsa))
json.dump({'ok': True, 'fp': hashlib.sha256(der).hexdigest(), 'alg': -257, 'typ': 'RS256', 'cred': 'Y3JlZC1lMQ', 'pem': a.upd_pem(der), 'rp': 'freigabe.ghostnode.example', 'be': False}, open(os.environ['T'] + '/rsa_e1.json', 'w'))
PYT
ANS=rsa_e1; reset; run passkey neu; has "$OUT" 'DIE Schlüssel-Typ passt nicht zu RS256' "RSA mit Exponent 1 → in der Shell abgelehnt"
ANS=es
rg -q -- "trap \"upk_agent --upk-reg-abbrechen '\$id'"; t $(( $? == 0 )) "Strg+C in „passkey neu“ verwirft die Registrierung (trap)"
# Sperre
reset; run sperre an; t "$([ -e "$AG/etc/update-sperre" ] && echo 1 || echo 0)" "sperre an → Sperrdatei"
reset; run sperre status; has "$OUT" 'WARN Update-Sperre ist an' "sperre status meldet die Sperre"
reset; run sperre aus; t "$([ -e "$AG/etc/update-sperre" ] && echo 0 || echo 1)" "sperre aus (nur root) → weg"
# Entfernen (RS256 – kommt danach als „Anmelde-Passkey“ für L1 zurück)
FPRSA=$(openssl pkey -in "$T/rsa.key" -pubout -outform DER 2>/dev/null | sha256sum | cut -d' ' -f1)
reset; run passkey entfernen "${FPRSA:0:16}"; t "$([ ! -e "$UPKD/$FPRSA.pem" ] && echo 1 || echo 0)" "entfernen: Schlüssel weg"
# Ein „Anmelde-Passkey“ (rpId = Hauptdomain) gehört nie in die Liste – hier von Hand hineingelegt, um die Prüfung im Agent zu zeigen (L1)
cp "$T/es2.pub.pem" "$UPKD/x.tmp"; FPES2=$(openssl pkey -pubin -in "$T/es2.pub.pem" -outform DER 2>/dev/null | sha256sum | cut -d' ' -f1)
mv "$UPKD/x.tmp" "$UPKD/$FPES2.pem"; printf 'alg=-7\ncred=%s\nrp=ghostnode.example\n' "$(printf 'cred-es2-012345678' | base64 -w0 | tr '+/' '-_' | tr -d '=')" > "$UPKD/$FPES2.conf"; chmod 600 "$UPKD/$FPES2."*

# ---- Agent: Angebot + Antwort
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
G() { git -c user.name=t -c user.email=test@example.invalid -c commit.gpgsign=false "$@"; }
G init -q -b main "$T/up"; (cd "$T/up" && echo 1 > f && G add f && G commit -q -m eins)
G clone -q "$T/up" "$AG/webrepo" 2>/dev/null
(cd "$T/up" && echo 2 > f && G commit -qam zwei && echo 3 > f && G commit -qam "drei <b>fett</b>")
(cd "$T/up" && G checkout -q -b dev && echo d > f && G commit -qam "nur auf dev" && G checkout -q main && G symbolic-ref HEAD refs/heads/dev)   # HEAD des Remotes zeigt auf „dev“
git -C "$AG/webrepo" fetch -q origin dev 2>/dev/null   # Commit von „dev“ liegt lokal vor – abgelehnt wird er nur wegen des festen Zweigs
echo "$(git -C "$T/up" rev-parse main~1) $(git -C "$T/up" rev-parse main) $(git -C "$T/up" rev-parse dev) $(git -C "$T/up" rev-parse main~2)" > "$AG/shas"
cat > "$T/agent_upd.py" <<'PYT'
import sys, os, json, glob, time; sys.path.insert(0, os.environ['T']); import ta
AG = os.environ['AG']; a = ta.agent()
open(a.SUPERUSERS, 'w').write('besitzerin\n'); os.chmod(a.SUPERUSERS, 0o644)
C2, C3, CD, C1 = open(AG + '/shas').read().split()
calls = []; pins_seen = []
real_sh = a.sh
def fake_sh(cmd, t=20, inp=None):
    if cmd and cmd[0] == 'git': return real_sh(cmd, t)
    calls.append(' '.join(cmd[4:])); pins_seen.append(sorted((os.path.basename(f), open(f).read().split('\n')[0]) for f in glob.glob(a.UPD_PIN_DIR + '/*')))
    return 0, 'ok'
a.sh = fake_sh
GID = 0
def res(job): return json.load(open(a.RES + '/' + job + '.json'))
def offer(job, arg, by='besitzerin', rid=None, via=None):
    r = {'id': job, 'action': 'update_commit', 'arg': arg, 'by': by}
    if rid: r['rid'] = rid
    if via: r['via'] = via
    a.upd_offer(r, job, arg, by, GID)
    return res(job)
def page(rid): return json.load(open(a.UPD_WEB + '/a/' + rid + '.json'))
def answer(rid, **kw): json.dump(ta.get_answer(page(rid), **kw), open(a.UPD_ANSWERS + '/a-' + rid + '.json', 'w'))
H = lambda c: c * 16
# Datum aus „git show %cI“: beide Schreibweisen für UTC (git ≤ 2.4x „+00:00“, neuere „Z“), sonst nichts
print('DATERE', [bool(a.UPD_DATE_RE.fullmatch(x)) for x in ['2026-12-12T14:52:44Z', '2026-12-12T14:52:44+00:00', '2026-12-12T16:52:44+02:00', '2026-12-12T14:52:44', '2026-12-12 14:52:44Z', '2026-12-12T14:52:44Z\n']])
# 1) gültiges Angebot
r = offer(H('1'), 'webseite ' + C3, rid=H('a'))
if r.get('state') != 'läuft':   # Diagnose (z. B. in der CI): Grund der Ablehnung und Ende des Agent-Protokolls zeigen, bevor page() scheitert
    print('OFFERFAIL', json.dumps(r, ensure_ascii=False)); print('AGENTLOG', open(a.LOG).read()[-1000:] if os.path.exists(a.LOG) else '-')
    import subprocess as _sp   # Rohausgabe der git-Abfragen des Agenten (Format-Unterschiede je git-Version sichtbar machen)
    _d = AG + '/webrepo'
    for _c in [['--version'], ['-C', _d, 'rev-parse', 'HEAD'], ['-C', _d, 'show', '-s', '--format=%H%n%P%n%an%n%ae%n%cn%n%ce%n%cI%n%s', '--end-of-options', C3]]:
        _p = _sp.run(['git', '-c', 'safe.directory=' + _d] + _c, capture_output=True)
        print('GITDIAG', _c[-1], _p.returncode, repr(_p.stdout[:400]), repr(_p.stderr[:300]))
p = page(H('a'))
print('OFFER', r['state'], r['link'], p['rp'], p['branch'], p['installed'] == open(AG + '/webrepo/.git/HEAD').read() or len(p['installed']), [c['subject'] for c in p['commits']], p['post'], len(p['creds']),
      oct(os.stat(a.UPD_WEB + '/a/' + H('a') + '.json').st_mode & 0o777), oct(os.stat(a.UPD_PENDING + '/' + H('a') + '.json').st_mode & 0o777), oct(os.stat(a.UPD_PENDING).st_mode & 0o777))
# 2) Ablehnungen beim Angebot
rej = {}
rej['seite'] = offer(H('2'), 'webseite ' + CD, rid=H('b'))['out']            # nur auf „dev“ (HEAD des Remotes) – fester Zweig main
rej['alt'] = offer(H('3'), 'webseite ' + C1, rid=H('c'))['out']              # installierter Stand (zurück/gleich)
rej['kurz'] = offer(H('4'), 'webseite ' + C3[:12], rid=H('d'))['out']
rej['fremd'] = offer(H('5'), 'webseite ' + 'c' * 40, rid=H('e'))['out']
rej['kein_su'] = offer(H('6'), 'webseite ' + C3, by='mallory', rid=H('f'))['out']
rej['doppelt'] = offer(H('7'), 'webseite ' + C3, rid=H('a'))['out']
rej['mastodon'] = offer(H('8'), 'mastodon ' + C3, rid=H('8'))['out']
ta.PANIC[0] = None; rej['panik_unlesbar'] = offer(H('9'), 'webseite ' + C3, rid=H('9'))['out']
ta.PANIC[0] = True; rej['panik'] = offer(H('0'), 'webseite ' + C3, rid=H('0'))['out']; lock1 = os.path.exists(a.UPD_LOCK)
ta.PANIC[0] = False; rej['sperre'] = offer(H('0')[:15] + '1', 'webseite ' + C3, rid=H('0')[:15] + '1')['out']
os.unlink(a.UPD_LOCK)
print('OFFREJ', json.dumps(rej, ensure_ascii=False), lock1, sorted(os.path.basename(f) for f in glob.glob(a.UPD_WEB + '/a/*.json')))
# 3) Antworten: Ablehnungen (jedes Angebot gilt einmal → je Fall ein neues Angebot)
cases = {'origin_main': {'origin': 'https://ghostnode.example'}, 'origin_evil': {'origin': 'https://evil.example'}, 'rp_main': {'rp': 'ghostnode.example'},
         'challenge': {'challenge': ta.b64u(b'y' * 32)}, 'nouv': {'flags': 0x01}, 'noup': {'flags': 0x04}, 'type': {'typ': 'webauthn.create'}, 'cross': {'cross': True},
         'falscher_schluessel': {'key': 'es2', 'cred': ta.CRED['es']}, 'login_passkey': {'key': 'es2'}, 'nicht_eingetragen': {'key': 'rsa'}, 'extra': {'extra': b'\x00'}}
why = {}; n = 0
for name, kw in cases.items():
    n += 1; rid = '%016x' % (0xd000 + n); job = '%016x' % (0xe000 + n)
    offer(job, 'webseite ' + C3, rid=rid); answer(rid, **kw); calls.clear(); a.upd_answers(GID); x = res(job)
    why[name] = [x['state'], x['out'][:70], len(calls)]
print('ANSREJ', json.dumps(why, ensure_ascii=False))
print('CONSUMED', sorted(os.path.basename(f) for f in glob.glob(a.UPD_PENDING + '/*')) == [H('a') + '.json'], len(glob.glob(a.UPD_ANSWERS + '/*')))
# 4) gültig → Pins während des Laufs, Befehl, Ergebnis ok, alles aufgeräumt
answer(H('a'), cnt=5); calls.clear(); pins_seen.clear(); a.upd_answers(GID); x = res(H('1'))
print('OK1', x['state'], calls, json.dumps(pins_seen), os.listdir(a.UPD_PIN_DIR), os.path.exists(a.UPD_WEB + '/a/' + H('a') + '.json'), os.path.exists(a.UPD_PENDING + '/' + H('a') + '.json'), 'Passkey-Freigabe' in x.get('approval', ''))
# 5) Wiederholung derselben Antwort (Angebot verbraucht) → nichts passiert
json.dump(ta.get_answer(p, cnt=6), open(a.UPD_ANSWERS + '/a-' + H('a') + '.json', 'w')); calls.clear(); a.upd_answers(GID)
print('REPLAY', len(calls), res(H('1'))['state'], len(glob.glob(a.UPD_ANSWERS + '/*')))
# 6) Zähler: neues Angebot, gleicher Zähler (5) → abgelehnt; dann 6 ok; EdDSA; Mastodon (Fork) über Claude
offer(H('b')[:15] + '2', 'webseite ' + C3, rid=H('b')[:15] + '3'); answer(H('b')[:15] + '3', cnt=5); a.upd_answers(GID); c1 = res(H('b')[:15] + '2')
offer(H('b')[:15] + '4', 'webseite ' + C3, rid=H('b')[:15] + '5'); answer(H('b')[:15] + '5', cnt=0); a.upd_answers(GID); c2 = res(H('b')[:15] + '4')
print('COUNT', c1['state'], 'Zähler' in c1['out'], c2['state'], 'Zähler' in c2['out'], json.load(open(a.UPD_COUNTS)).get(os.environ['FPES']), oct(os.stat(a.UPD_COUNTS).st_mode & 0o777))
os.makedirs(a.UPD_MSTDN_SRC, exist_ok=True)
json.dump({'installed': True, 'source': 'ghostnode'}, open(AG + '/mastodon.json', 'w'))
real_sh(['git', 'clone', '-q', '-b', 'main', os.environ['T'] + '/up', a.UPD_MSTDN_SRC + '/x']); real_sh(['git', '-C', a.UPD_MSTDN_SRC + '/x', 'reset', '-q', '--hard', 'HEAD~2'])
a.UPD_MSTDN_SRC = a.UPD_MSTDN_SRC + '/x'; a.UPD_BRANCH['mastodon'] = 'main'   # Test-Repo hat keinen Zweig „ghostnode“
offer(H('c')[:15] + '2', 'webseite ' + C3, rid=H('c')[:15] + '3'); answer(H('c')[:15] + '3', key='ed'); calls.clear(); a.upd_answers(GID); e1 = res(H('c')[:15] + '2')
offer(H('c')[:15] + '4', 'mastodon ' + C3, rid=H('c')[:15] + '5', via='claude'); answer(H('c')[:15] + '5', cnt=9); calls.clear(); pins_seen.clear(); a.upd_answers(GID); m1 = res(H('c')[:15] + '4')
print('ALGS', e1['state'], m1['state'], m1.get('via'), calls, json.dumps(pins_seen))
# 7) Not-Aus zwischen Angebot und Antwort → abgelehnt + Sperre
offer(H('d')[:15] + '2', 'webseite ' + C3, rid=H('d')[:15] + '3'); answer(H('d')[:15] + '3', cnt=20); ta.PANIC[0] = True; calls.clear(); a.upd_answers(GID); pz = res(H('d')[:15] + '2')
print('PANIC', pz['state'], 'Not-Aus' in pz['out'], len(calls), os.path.exists(a.UPD_LOCK))
ta.PANIC[0] = False; os.unlink(a.UPD_LOCK)
# 8) Ablauf ohne Antwort
offer(H('e')[:15] + '2', 'webseite ' + C3, rid=H('e')[:15] + '3'); a.upd_answers(GID, now=time.time() + 2000); ex = res(H('e')[:15] + '2')
print('EXPIRE', ex['state'], 'Abgelaufen' in ex['out'], os.path.exists(a.UPD_WEB + '/a/' + H('e')[:15] + '3.json'))
# 9) Sperr-Tick: Not-Aus gesehen → Sperre (nur root hebt sie auf)
ta.PANIC[0] = True; t1 = a.upd_panic_tick(); ta.PANIC[0] = False
print('TICK', t1, os.path.exists(a.UPD_LOCK), a.upd_info()['sperre']); os.unlink(a.UPD_LOCK)
# 10) Stand für die Karte (fester Zweig main, nicht HEAD=dev des Remotes)
a.sh = real_sh
a.upd_tick(now=time.time()); i = a.upd_info(); w = i['teile'].get('webseite', {})
print('INFO', i['passkeys']['state'], i['passkeys']['count'], i['host'], i['seite'], w.get('branch'), w.get('ahead'), [c['subject'] for c in w.get('commits', [])], 'cred' in json.dumps(i['passkeys']))
# 11) M-A: vollständige Liste (versteckter Merge), Steuer-/Bidi-Zeichen, Autor/Committer, „signiert“, Warnung bei server/, Grenzen
import subprocess
up = os.environ['T'] + '/up'
def g(*x): return subprocess.run(['git', '-c', 'user.name=t', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false', '-C', up] + list(x), capture_output=True, text=True)
g('checkout', '-q', 'main')
g('-c', 'gpg.format=ssh', '-c', 'user.signingkey=' + os.environ['T'] + '/sshkey', 'commit', '-q', '--allow-empty', '-S', '-m', 'signiert vom PC')
os.makedirs(up + '/server', exist_ok=True); open(up + '/server/neu.sh', 'w').write('echo root\n'); g('add', 'server/neu.sh'); g('commit', '-q', '-m', 'root-code')
g('commit', '-q', '--allow-empty', '-m', 'bidi \u202e exe.txt \u200b \u2066x\u2069 \ufeff')
g('commit', '-q', '--allow-empty', '-m', 'mit \x1f Trenner \x07 Glocke')
g('checkout', '-q', '-b', 'neben', 'main~3'); g('commit', '-q', '--allow-empty', '-m', 'versteckt im Merge'); g('checkout', '-q', 'main'); g('merge', '-q', '--no-ff', '-m', 'Merge neben', 'neben')
top = g('rev-parse', 'main').stdout.strip()
a.UPD_SIGNERS = AG + '/etc/update-signers'
open(a.UPD_SIGNERS, 'w').write('test@example.invalid namespaces="git" ' + open(os.environ['T'] + '/sshkey.pub').read())
r = offer(H('f')[:15] + '2', 'webseite ' + top, rid=H('f')[:15] + '3'); pg = page(H('f')[:15] + '3')
subj = {c['subject']: c for c in pg['commits']}
print('LIST', pg['ahead'], len(pg['commits']), 'versteckt im Merge' in subj, pg['merges'], subj.get('Merge neben', {}).get('merge'), subj.get('versteckt im Merge', {}).get('merge'))
print('CLEAN', json.dumps(sorted(c['subject'] for c in pg['commits'] if c['bereinigt']), ensure_ascii=True), any(ord(ch) < 32 or 0x202a <= ord(ch) <= 0x202e or 0x2066 <= ord(ch) <= 0x2069 or ord(ch) in (0x200b, 0xfeff) for c in pg['commits'] for ch in c['subject']))
print('SIGN', subj.get('signiert vom PC', {}).get('signiert'), subj.get('root-code', {}).get('signiert'), subj.get('root-code', {}).get('author'), subj.get('root-code', {}).get('committer'))
print('ROOT', pg['root_paths'], pg['root_more'])
upd_cleanup = a.upd_cleanup; upd_cleanup(H('f')[:15] + '3')
# unlesbarer Datensatz → Angebot abgelehnt (nie still übersprungen)
real_gitout = a.upd_gitout
def bad_gitout(d, *x, t=30):
    rc, o, b = real_gitout(d, *x, t=t)
    if x[:2] == ('show', '-s') and x[-1] == top: return 0, o.replace('\n', ' ', 2), b
    return rc, o, b
a.upd_gitout = bad_gitout; r = offer(H('f')[:15] + '4', 'webseite ' + top, rid=H('f')[:15] + '5'); a.upd_gitout = real_gitout
print('BAD', r['state'], 'nicht lesbar' in r['out'], os.path.exists(a.UPD_WEB + '/a/' + H('f')[:15] + '5.json'))
# Tags vom Remote nie als Option: „--help“/„-h“ (update-ref) zählen nie als signiert; höchstens 5 Tags je Commit; ungültiges UTF-8 → bereinigt; Zeitbudget
wr = AG + '/webrepo'
def gw(*x): return subprocess.run(['git', '-c', 'user.name=t', '-c', 'user.email=test@example.invalid', '-C', wr] + list(x), capture_output=True)
gw('fetch', '-q', 'origin', '+refs/heads/main:refs/remotes/origin/main')
rc_sha = g('rev-parse', 'main~2').stdout.strip()   # „root-code“-Commit liegt unter dem Merge
rc_sha = [c['sha'] for c in pg['commits'] if c['subject'] == 'root-code'][0]
gw('update-ref', 'refs/tags/--help', rc_sha); gw('update-ref', 'refs/tags/-h', rc_sha)
print('TAGHELP', a.upd_signed(wr, rc_sha), sorted(gw('tag', '--points-at', rc_sha).stdout.decode().split()))
for k in range(6): gw('update-ref', 'refs/tags/a%d' % k, rc_sha)
gw('-c', 'gpg.format=ssh', '-c', 'user.signingkey=' + os.environ['T'] + '/sshkey', 'tag', '-s', 'zz-frei', '-m', 'frei', rc_sha)
capped = a.upd_signed(wr, rc_sha)
for k in range(6): gw('update-ref', '-d', 'refs/tags/a%d' % k)
print('TAGCAP', capped, a.upd_signed(wr, rc_sha))
subprocess.run(['git', '-c', b'user.name=Na\xff\xfeme', '-c', 'user.email=test@example.invalid', '-C', up, 'commit', '-q', '--allow-empty', '-m', 'kaputt'])   # ungültiges UTF-8 (Name wird nicht umkodiert)
topu = g('rev-parse', 'main').stdout.strip(); gw('fetch', '-q', 'origin', '+refs/heads/main:refs/remotes/origin/main')
inst = gw('rev-parse', 'HEAD').stdout.decode().strip()
real_run = a.subprocess.run
def run_kaputt(cmd, *x, **k):   # git gibt normalerweise gültiges UTF-8 aus – hier kaputte Bytes von „git show“ nachstellen
    p = real_run(cmd, *x, **k)
    if 'show' in cmd and isinstance(p.stdout, bytes): p = subprocess.CompletedProcess(p.args, p.returncode, p.stdout.replace(b'kaputt', b'kap\xffutt'), b'warnung auf stderr\n')
    return p
a.subprocess.run = run_kaputt
okc, ci = a.upd_commits(wr, 'webseite', inst, topu)
a.subprocess.run = real_run
print('UTF8', okc, [c['bereinigt'] for c in ci['commits'] if c['subject'].startswith('kap')] if okc else ci, [ascii(c['subject']) for c in ci['commits'] if c['subject'].startswith('kap')] if okc else '')
okb, cb = a.upd_commits(wr, 'webseite', inst, topu, budget=-1)
print('BUDGET', okb, 'Zu viele Prüfungen' in cb)
print('OPTS', a.upd_commits(wr, 'webseite', '--help', topu)[0], a.upd_signed(wr, '--help'))
# Ordner/Dateien nur root: 0700-Ordner mit falschen Rechten werden nicht repariert; fremde Datei wird nicht gelesen
td = AG + '/rd'; os.mkdir(td, 0o755); os.chmod(td, 0o755)
print('RDIR', a.upd_rdir(td), oct(os.stat(td).st_mode & 0o777))
fj = AG + '/fremd.json'; open(fj, 'w').write('{"x": 1}'); os.chown(fj, 65534, 65534)
print('RJSON', a.upd_rjson(fj), a.upd_rjson(fj, root=False))
# mehr als 200 neue Commits → abgelehnt; Karte zeigt trotzdem Anzahl (nicht strikt)
for i in range(200): g('commit', '-q', '--allow-empty', '-m', 'viele %d' % i)
top2 = g('rev-parse', 'main').stdout.strip()
r = offer(H('f')[:15] + '6', 'webseite ' + top2, rid=H('f')[:15] + '7')
os.utime(a.UPD_MARK, (0, 0)); a.sh = real_sh; a.upd_tick(now=time.time()); i2 = a.upd_info()['teile']['webseite']; a.sh = fake_sh
print('MANY', r['state'], 'Zu viele neue Commits' in r['out'], i2['ahead'] > 200, len(i2['commits']), i2['error'] == '')
# L-E: höchstens 2 Angebote je Lauf, der Rest wartet
seen = []; real_offer = a.upd_offer
a.upd_offer = lambda r, job, arg, by, gid, **k: seen.append(job)
for k in '123':
    f = a.REQ + '/' + k * 16 + '.json'; json.dump({'id': k * 16, 'action': 'update_commit', 'arg': 'webseite ' + top, 'by': 'besitzerin', 'ts': int(time.time())}, open(f, 'w'))
    os.utime(f, (time.time() + int(k), time.time() + int(k)))
a.requests(); first = list(seen); left = len(glob.glob(a.REQ + '/*.json')); a.requests()
a.upd_offer = real_offer
print('CAP', len(first), left, len(seen))
print('DIRS', oct(os.stat(a.UPD_WEB + '/a').st_mode & 0o777), oct(os.stat(a.UPD_PENDING).st_mode & 0o777))
blob = ''.join(open(f).read() for f in glob.glob(a.RES + '/*.json')) + open(a.LOG).read()
print('LEAK', '"cdj"' in blob or '"sig"' in blob)
print('TMP', len(glob.glob('/tmp/gn-upd-*')))
PYT
export FPES
ssh-keygen -q -t ed25519 -N '' -C test -f "$T/sshkey" >/dev/null 2>&1
python3 "$T/agent_upd.py" > "$T/agent_upd.log" 2>&1
L=$T/agent_upd.log
grep -qx "DATERE \[True, True, True, False, False, False\]" "$L"; t $(( $? == 0 )) "Commit-Datum: „Z“ und „+00:00“ (je nach git-Version) gültig, alles andere nicht"
grep -q "^OFFER läuft https://freigabe.ghostnode.example/#a=aaaaaaaaaaaaaaaa freigabe.ghostnode.example main 40 \['drei <b>fett</b>', 'zwei'\] https://ghostnode.example/freigabe-ablage.php 3 0o644 0o600 0o700$" "$L"
t $(( $? == 0 )) "Angebot: Link, rpId freigabe.<DOMAIN>, fester Zweig, Commits aus dem eigenen git, statisch 0644, offen bei root 0600 $(head -c 1500 "$L")"
W=$(sed -n 's/^OFFREJ //p' "$L")
python3 -c '
import json, sys; w = json.loads(sys.argv[1].rsplit(" ", 2)[0]) if False else None
s = sys.argv[1]; j = json.loads(s[:s.rindex("}") + 1])
exp = {"seite": "nicht auf dem Zweig main", "alt": "kein Nachfolger", "kurz": "40-stelliger", "fremd": "gibt es nach dem Abruf nicht", "kein_su": "Superuser",
       "doppelt": "schon angeboten", "mastodon": "nicht mit dem GhostNode-Fork", "panik_unlesbar": "nicht lesbar", "panik": "Not-Aus ist an", "sperre": "Update-Sperre"}
bad = [k for k, v in exp.items() if v not in j.get(k, "")]
print(bad); sys.exit(1 if bad else 0)' "$W" > "$T/o.out"; t $(( $? == 0 )) "Angebot abgelehnt: nur auf dev (fester Zweig), Rückschritt, kurz, unbekannt, kein Superuser, doppelt, Mastodon ohne Fork, Not-Aus (auch unlesbar), Sperre $(cat "$T/o.out") $W"
grep -q "^OFFREJ .* True \['aaaaaaaaaaaaaaaa.json'\]$" "$L"; t $(( $? == 0 )) "Not-Aus gesehen → Sperre gesetzt; abgelehnte Angebote liegen nicht auf der Seite"
W=$(sed -n 's/^ANSREJ //p' "$L")
python3 -c '
import json, sys; j = json.loads(sys.argv[1])
exp = {"origin_main": "Herkunft", "origin_evil": "Herkunft", "rp_main": "rpId", "challenge": "Challenge", "nouv": "Nutzerprüfung", "noup": "Anwesenheit", "type": "type",
       "cross": "crossOrigin", "falscher_schluessel": "Signatur", "login_passkey": "gehört nicht zu freigabe", "nicht_eingetragen": "nicht als Update-Passkey", "extra": "unerwartet"}
bad = [k for k, v in exp.items() if j.get(k, ["", "", 1])[0] != "abgelehnt" or v not in j[k][1] or j[k][2] != 0]
print(bad); sys.exit(1 if bad else 0)' "$W" > "$T/a.out"; t $(( $? == 0 )) "Antwort abgelehnt (nichts ausgeführt): Herkunft der Hauptseite/fremd, rpId der Hauptseite, Challenge, UV/UP fehlt, type, crossOrigin, falscher Schlüssel, Anmelde-Passkey (L1), nicht eingetragen, Zusatzdaten $(cat "$T/a.out") $W"
grep -q '^CONSUMED True 0$' "$L"; t $(( $? == 0 )) "jede Antwort verbraucht ihr Angebot (auch falsche)"
grep -q "^OK1 ok \['bash /x update --yes'\] .*\"installer\", \"sha=$(cut -d' ' -f2 "$AG/shas")\".*\"webseite\", \"sha=$(cut -d' ' -f2 "$AG/shas")\".* \[\] False False True$" "$L"
t $(( $? == 0 )) "gültig: Update mit Pins (Webseite + Installer) während des Laufs, danach alles aufgeräumt $(grep '^OK1' "$L")"
grep -q '^REPLAY 0 ok 0$' "$L"; t $(( $? == 0 )) "Wiederholung derselben Antwort → nichts ausgeführt"
grep -q "^COUNT abgelehnt True abgelehnt True 5 0o600$" "$L"; t $(( $? == 0 )) "Zähler: gleich/zurück abgelehnt, bei root 0600 $(grep '^COUNT' "$L")"
grep -q "^ALGS ok ok claude \['bash /x mastodon forkupdate'\] .*\"mastodon\", \"sha=" "$L"; t $(( $? == 0 )) "EdDSA gültig; Mastodon-Fork über Claude nur mit Passkey → forkupdate mit Mastodon-Pin $(grep '^ALGS' "$L")"
grep -q '^PANIC abgelehnt True 0 True$' "$L"; t $(( $? == 0 )) "Not-Aus zwischen Angebot und Antwort → abgelehnt, Sperre gesetzt"
grep -q '^EXPIRE abgelehnt True False$' "$L"; t $(( $? == 0 )) "Angebot ohne Antwort läuft ab und verschwindet von der Seite"
grep -q '^TICK True True True$' "$L"; t $(( $? == 0 )) "Agent setzt bei Not-Aus selbst die Sperre (Webseite kann sie nicht löschen)"
grep -q "^INFO an 3 freigabe.ghostnode.example True main 2 \['drei <b>fett</b>', 'zwei'\] False$" "$L"; t $(( $? == 0 )) "Stand für die Karte: fester Zweig main (nicht HEAD=dev), keine Schlüssel-IDs $(grep '^INFO' "$L")"
grep -q '^LEAK False$' "$L"; t $(( $? == 0 )) "Bestätigungen nie in results/ oder im Agent-Protokoll"
grep -q '^TMP 0$' "$L"; t $(( $? == 0 )) "temporäre Signaturdateien aufgeräumt"
grep -q '^LIST [0-9]* [0-9]* True 1 True False$' "$L"; t $(( $? == 0 )) "M-A: alle Commits (nicht nur erste Eltern) – im Merge versteckter Commit sichtbar, Merge markiert $(grep '^LIST' "$L")"
grep -q '^CLEAN \["bidi  exe.txt  x ", "mit  Trenner  Glocke"\] False$' "$L"; t $(( $? == 0 )) "M-A: \\x1f-/Steuer- und Bidi-/Nullbreiten-Zeichen entfernt und markiert $(grep '^CLEAN' "$L")"
grep -q '^SIGN True False t <test@example.invalid> t <test@example.invalid>$' "$L"; t $(( $? == 0 )) "M-A: je Commit Autor/Committer und „signiert (update-signers): ja/nein“ $(grep '^SIGN' "$L")"
grep -q "^ROOT \['server/neu.sh'\] 0$" "$L"; t $(( $? == 0 )) "M-A: Warnung bei Änderungen unter server/ (Liste) $(grep '^ROOT' "$L")"
grep -q '^BAD abgelehnt True False$' "$L"; t $(( $? == 0 )) "M-A: unlesbarer Datensatz → Angebot abgelehnt (nie übersprungen)"
grep -q '^MANY abgelehnt True True 20 True$' "$L"; t $(( $? == 0 )) "M-A: mehr als 200 Commits → kein Angebot; Karte zeigt die Anzahl $(grep '^MANY' "$L")"
grep -q "^TAGHELP False \['--help', '-h'\]$" "$L"; t $(( $? == 0 )) "Tags „--help“/„-h“ (update-ref) zählen nie als signiert (nie als Option an git) $(grep '^TAGHELP' "$L")"
grep -q '^TAGCAP False True$' "$L"; t $(( $? == 0 )) "höchstens 5 Tags je Commit geprüft; signiertes Tag „zz-frei“ zählt ohne die vielen davor $(grep '^TAGCAP' "$L")"
grep -q '^UTF8 True \[True\] ' "$L"; t $(( $? == 0 )) "ungültiges UTF-8 im Betreff → ersetzt und als bereinigt markiert (stdout ohne stderr) $(grep '^UTF8' "$L")"
grep -q '^BUDGET False True$' "$L"; t $(( $? == 0 )) "Zeitbudget je Angebot überschritten → abgelehnt"
grep -q '^OPTS False False$' "$L"; t $(( $? == 0 )) "keine Option als Commit (z. B. „--help“) an git"
grep -q '^RDIR False 0o755$' "$L"; t $(( $? == 0 )) "Ordner nur für root mit falschen Rechten → abgelehnt, nicht repariert"
grep -q "^RJSON None {'x': 1}$" "$L"; t $(( $? == 0 )) "Datei, die nicht root gehört, wird als root-Datei nie gelesen (Antworten der Webseite schon)"
grep -q '^CAP 2 1 3$' "$L"; t $(( $? == 0 )) "L-E: höchstens 2 Angebote je Lauf, der dritte wartet auf den nächsten $(grep '^CAP' "$L")"
grep -q "^DIRS 0o711 0o700$" "$L"; t $(( $? == 0 )) "L-D: a/ 0711 (nicht auflistbar), offene Angebote 0700 $(grep '^DIRS' "$L")"
grep -q 'Traceback' "$L"; t $(( $? != 0 )) "Agent-Test ohne Python-Fehler $(grep -A5 Traceback "$L" | head -10)"

# ---- gn_git_update mit Einmal-Pin (Block gn-sec94)
eval "$(root_block sec94)"
declare -F gn_pin_take gn_pin_target >/dev/null; t $(( $? == 0 )) "gn-sec94: Pin-Funktionen gefunden"
UPDATE_SIGNERS=$T/none; UPDATE_GPG_KEYS=$T/none; UPDATE_GNUPG=$T/gpg-check; GN_ALLOW_UNSIGNED=0
GN_UPDATE_PIN_DIR=$T/pins; install -d -m 0700 "$GN_UPDATE_PIN_DIR"
G init -q -b main "$T/o"; (cd "$T/o" && echo 1 > f && G add f && G commit -q -m eins)
G clone -q "$T/o" "$T/i" 2>/dev/null
(cd "$T/o" && echo 2 > f && G commit -qam zwei && echo 3 > f && G commit -qam drei)
C2=$(git -C "$T/o" rev-parse HEAD~1); C3=$(git -C "$T/o" rev-parse HEAD); C1=$(git -C "$T/o" rev-parse HEAD~2)
(cd "$T/o" && G checkout -q -b seite "$C1" && echo s > f && G commit -qam seitwaerts && G checkout -q main); CS=$(git -C "$T/o" rev-parse seite)
pin() { printf 'sha=%s\nexp=%s\nrid=%s\n' "$2" "${3:-$(( $(date +%s) + 600 ))}" 0123456789abcdef > "$GN_UPDATE_PIN_DIR/$1"; chmod "${4:-600}" "$GN_UPDATE_PIN_DIR/$1"; }
head_s() { git -C "$T/i" log -1 --format=%s; }
rc=0; gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/eins" "ohne Pin, ohne Schlüssel: unverändert (signierter Weg wie bisher)"
pin webseite "$C2"; rc=0; gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/eins" "Pin liegt, aber ohne GN_GIT_PIN: nicht benutzt"
t "$([ -e "$GN_UPDATE_PIN_DIR/webseite" ] && echo 1 || echo 0)" "ohne GN_GIT_PIN bleibt der Pin unberührt"
(cd "$T/o" && G symbolic-ref HEAD refs/heads/seite)   # M1: HEAD des Remotes zeigt woanders hin – der Pin-Weg nimmt trotzdem main
rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "0/zwei" "Pin (Nachfolger auf main) → genau dieser Commit, fester Zweig trotz HEAD des Remotes auf „seite“"
(cd "$T/o" && G symbolic-ref HEAD refs/heads/main)
has <(echo "$GN_GIT_INFO") 'per Passkey freigegeben' "Meldung: per Passkey freigegeben"
t "$([ -e "$GN_UPDATE_PIN_DIR/webseite" ] && echo 0 || echo 1)" "Pin nach Benutzung gelöscht"
rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/zwei" "Pin verbraucht: zweiter Lauf wieder nur signiert"
pin webseite "$C1"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "1/zwei" "älterer Commit (Rückschritt) → abgelehnt"; has <(echo "$GN_GIT_INFO") 'kein Nachfolger' "Rückschritt: Grund"
t "$([ -e "$GN_UPDATE_PIN_DIR/webseite" ] && echo 0 || echo 1)" "Pin auch bei Fehler gelöscht"
pin webseite "$CS"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "1/zwei" "Commit auf anderem Zweig (seitwärts) → abgelehnt"; has <(echo "$GN_GIT_INFO") 'liegt nicht auf dem Zweig\|gibt es nach dem Abruf nicht' "seitwärts: Grund"
pin webseite "$(printf 'c%.0s' {1..40})"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "1/zwei" "unbekannter Commit → abgelehnt"; has <(echo "$GN_GIT_INFO") 'gibt es nach dem Abruf nicht' "unbekannt: Grund"
pin webseite "${C3:0:12}"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "2/zwei" "kurzer Commit im Pin → nicht benutzt"; t "$([ -e "$GN_UPDATE_PIN_DIR/webseite" ] && echo 0 || echo 1)" "kurzer Pin gelöscht"
pin webseite "$C3" "$(( $(date +%s) - 5 ))"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/zwei" "abgelaufener Pin → nicht benutzt"
pin webseite "$C3" "$(( $(date +%s) + 7200 ))"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/zwei" "Pin länger als 1 h gültig → nicht benutzt"
pin webseite "$C3" '' 644; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "2/zwei" "Pin mit Rechten 0644 → nicht benutzt"; t "$([ -e "$GN_UPDATE_PIN_DIR/webseite" ] && echo 0 || echo 1)" "unsicherer Pin gelöscht"
chmod 755 "$GN_UPDATE_PIN_DIR"; pin webseite "$C3"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/zwei" "Pin-Ordner 0755 → nicht benutzt"; chmod 700 "$GN_UPDATE_PIN_DIR"
pin installer "$C3"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "2/zwei" "Pin eines anderen Teils (installer) gilt nicht für die Webseite"; rm -f "$GN_UPDATE_PIN_DIR/installer"
ln -s "$T/x" "$GN_UPDATE_PIN_DIR/webseite"; printf 'sha=%s\nexp=%s\n' "$C3" "$(( $(date +%s) + 600 ))" > "$T/x"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "2/zwei" "Pin als Link → nicht benutzt"; rm -f "$GN_UPDATE_PIN_DIR/webseite"
GN_GIT_PIN='../x' gn_pin_take '../x' >/dev/null; t $(( $? != 0 )) "Pin-Name: nur webseite|installer|mastodon"
pin webseite "$C3"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" --hard || rc=$?; is "$rc/$(head_s)" "0/drei" "Pin mit --hard (Installer) → Commit installiert"
pin webseite "$C3"; rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?; is "$rc" 0 "freigegebener Commit schon installiert → aktuell"; t "$([ -e "$GN_UPDATE_PIN_DIR/webseite" ] && echo 0 || echo 1)" "auch dann: Pin gelöscht"
(cd "$T/o" && echo 4 > f && G commit -qam vier); GN_ALLOW_UNSIGNED=1; rc=0; gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "0/vier" "ohne Pin: --unsigned wie bisher"; GN_ALLOW_UNSIGNED=0
unset GIT_CONFIG_GLOBAL GIT_CONFIG_NOSYSTEM

echo "updfreigabe_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
