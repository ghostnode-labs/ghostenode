#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für ⬆️ Update-Freigabe per Passkey: Prüfung der WebAuthn-Bestätigung im Root-Agent (Block „gn-update-agent“), Einmal-Pin in gn_git_update
# (Block „gn-sec94“) und „ghostnode freigabe passkey …“ (Block „gn-freigabe“). Echte openssl-Signaturen (ES256, EdDSA, RS256) mit Wegwerf-Schlüsseln,
# Wegwerf-Git-Repos – keine Webseite (Platzhalter), keine echten Konten, nichts unter /etc. Aufruf: bash tools/tests/updfreigabe_root_test.sh
set -uo pipefail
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
rg -q -- '^  freigabe passkey \[liste|add <fingerabdruck>|entfernen <fingerabdruck>\] \[--yes\]$'; t $(( $? == 0 )) "Hilfe: freigabe passkey"
rg -q -- "if act == 'update_commit': ok, why, fgnote = upd_job_allowed(arg, by, appr, rid)"; t $(( $? == 0 )) "Agent: update_commit nur über upd_job_allowed (auch über Claude)"
rg -q -- 'GN_GIT_PIN=webseite gn_git_update "$WEB_DIR"' && rg -q -- 'GN_GIT_PIN=installer gn_git_update "$self_repo" --hard' && rg -q -- 'GN_GIT_PIN=${MSTDN_GN_PIN:-} GN_GIT_BRANCH=$MSTDN_GN_BRANCH gn_git_update'
t $(( $? == 0 )) "Pins nur in Webseite, Installer, Mastodon-Fork"
! rg -qE -- "act (==|in) .*'(passkey|upk)_(add|del)'"; t $(( $? == 0 )) "kein Agent-Auftrag zum Eintragen von Passkeys (nur Terminal)"
n=$(grep -c 'MSTDN_GN_PIN=mastodon' "$RSRC"); is "$n" 1 "Mastodon-Pin nur in „mastodon forkupdate“"

# ---- Schlüssel: ES256 (P-256), EdDSA (Ed25519), RS256 (2048), zweiter P-256 als Fremdschlüssel
openssl ecparam -name prime256v1 -genkey -noout -out "$T/es.key" 2>/dev/null
openssl ecparam -name prime256v1 -genkey -noout -out "$T/es2.key" 2>/dev/null
openssl genpkey -algorithm ed25519 -out "$T/ed.key" 2>/dev/null
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$T/rsa.key" 2>/dev/null
for k in es es2 ed rsa; do
    openssl pkey -in "$T/$k.key" -pubout -out "$T/$k.pub.pem" 2>/dev/null
    openssl pkey -pubin -in "$T/$k.pub.pem" -outform DER -out "$T/$k.der" 2>/dev/null
done
FPES=$(sha256sum "$T/es.der" | cut -d' ' -f1); FPED=$(sha256sum "$T/ed.der" | cut -d' ' -f1); FPRSA=$(sha256sum "$T/rsa.der" | cut -d' ' -f1); FPES2=$(sha256sum "$T/es2.der" | cut -d' ' -f1)
t $(( ${#FPES} == 64 && ${#FPED} == 64 && ${#FPRSA} == 64 )) "Testschlüssel erzeugt"

# ---- Block gn-freigabe: ghostnode freigabe passkey add|liste|entfernen
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }; fail() { echo "FAIL $*" >> "$OUT"; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/admin-devices.php"; DOMAIN=ghostnode.example; CONF=$T/setup.conf
eval "$(root_block admindev)"
eval "$(root_block freigabe)"
declare -F upk_add upk_del upk_list upk_rp_ok >/dev/null; t $(( $? == 0 )) "gn-freigabe: Passkey-Funktionen gefunden"
UPK_DIR=$T/etc/update-passkeys; FG_DIR=$T/etc/approvers; mkdir -p "$T/etc"
admdev_web_tool() { printf '%s\n' "$*" >> "$T/calls"; cat "$T/resp.json"; }
logger() { :; }
resp() {   # resp PUB FP ALG [is_owner] [rp]
    printf '{"pubkey":"%s","fp":"%s","alg":%s,"cred":"Y3JlZC0x","name":"iPhone","kind":"passkey","owner":"besitzerin","is_owner":%s,"rp":"%s"}\n' "$1" "$2" "$3" "${4:-true}" "${5:-ghostnode.example}" > "$T/resp.json"
}
reset() { rm -f "$T/calls"; : > "$OUT"; }
run() { ARGS=("$@"); ( cmd_freigabe ) > "$T/stdout" 2>&1 < /dev/null; }
BES=$(base64 -w0 "$T/es.der"); BED=$(base64 -w0 "$T/ed.der"); BRSA=$(base64 -w0 "$T/rsa.der"); BES2=$(base64 -w0 "$T/es2.der")
upk_rp_ok ghostnode.example ghostnode.example && upk_rp_ok example ghostnode.example; t $(( $? != 0 )) "rpId: nur Domain-Form"
upk_rp_ok example.org sub.example.org && ! upk_rp_ok other.org sub.example.org && ! upk_rp_ok xample.org example.org; t $(( $? == 0 )) "rpId: eigene oder übergeordnete Domain, nie fremde"
YES=0; resp "$BES" "$FPES" -7; reset; run passkey add "$FPES"
has "$OUT" 'DIE Ohne Terminal nur mit --yes' "add ohne Terminal und ohne --yes → abgebrochen"; t "$([ -e "$UPK_DIR/$FPES.pem" ] && echo 0 || echo 1)" "add ohne Bestätigung: nichts eingetragen"
YES=1
resp "$BES2" "$FPES" -7; reset; run passkey add "$FPES"; has "$OUT" 'passt NICHT zum Fingerabdruck' "fremder Schlüssel der Webseite → abgelehnt"
resp "$BES" "$FPES" -7 false; reset; run passkey add "$FPES"; has "$OUT" 'DIE Nur Passkeys der Besitzerin' "Passkey einer anderen Person → abgelehnt"
resp "$BES" "$FPES" -8; reset; run passkey add "$FPES"; has "$OUT" 'DIE Schlüssel-Typ passt nicht zu EdDSA' "Algorithmus passt nicht zum Schlüssel → abgelehnt"
resp "$BES" "$FPES" -35; reset; run passkey add "$FPES"; has "$OUT" 'DIE Algorithmus -35 wird nicht unterstützt' "unbekannter Algorithmus → abgelehnt"
resp "$BES" "$FPES" -7 true evil.example; reset; run passkey add "$FPES"; has "$OUT" 'DIE rpId „evil.example“ passt nicht zur Domain' "fremde rpId → abgelehnt"
echo '{"error":"Kein Passkey der Besitzerin mit diesem Fingerabdruck."}' > "$T/resp.json"; reset; run passkey add "$FPES"; has "$OUT" 'DIE Update-Passkey: Kein Passkey der Besitzerin' "unbekannter Fingerabdruck: Meldung der Webseite"
reset; run passkey add 'abc;id'; has "$OUT" 'DIE Aufruf: ghostnode freigabe passkey add' "ungültiger Fingerabdruck → Webseite nicht gefragt"; t "$([ -e "$T/calls" ] && echo 0 || echo 1)" "ungültig: kein Aufruf der Webseite"
t "$([ -e "$UPK_DIR" ] && echo 0 || echo 1)" "nach Ablehnungen: kein Ordner angelegt"
resp "$BES" "$FPES" -7; reset; run passkey add "$(sed 's/.\{4\}/& /g' <<<"$FPES")"; rc=$?
t $(( rc == 0 )) "add ES256 (Besitzerin) → eingetragen $(cat "$OUT")"
has "$T/calls" "^passkey-schluessel $FPES$" "add: Webseite nur nach dem öffentlichen Schlüssel gefragt"
is "$(stat -c '%u %a' "$UPK_DIR")/$(stat -c '%u %a' "$UPK_DIR/$FPES.pem")/$(stat -c '%a' "$UPK_DIR/$FPES.conf")" "0 700/0 600/600" "Ordner root 0700, Dateien root 0600"
is "$(cat "$UPK_DIR/$FPES.conf")" $'alg=-7\ncred=Y3JlZC0x\nrp=ghostnode.example' "Angaben (alg, Schlüssel-ID, rpId) gespeichert"
resp "$BED" "$FPED" -8; reset; run passkey add "$FPED"; t $(( $? == 0 )) "add EdDSA → eingetragen"
resp "$BRSA" "$FPRSA" -257; reset; run passkey add "$FPRSA"; t $(( $? == 0 )) "add RS256 → eingetragen"
reset; run passkey liste; has "$T/stdout" "$(sed 's/.\{4\}/& /g;s/ $//' <<<"$FPES" | cut -c1-19)" "liste: Fingerabdruck in Gruppen"
reset; run status; has "$OUT" 'OK 3 Update-Passkey(s) eingetragen' "status: Anzahl der Update-Passkeys"
chmod 755 "$UPK_DIR"; resp "$BES2" "$FPES2" -7; reset; run passkey add "$FPES2"; has "$OUT" 'DIE Passkey-Ordner: ' "add: falsche Ordnerrechte → nichts eingetragen"; chmod 700 "$UPK_DIR"
reset; run passkey entfernen "${FPRSA:0:8}"; has "$OUT" 'DIE Aufruf: ghostnode freigabe passkey entfernen' "entfernen: mind. 12 Zeichen"
reset; run passkey entfernen "${FPRSA:0:16}"; t "$([ $? = 0 ] && [ ! -e "$UPK_DIR/$FPRSA.pem" ] && [ ! -e "$UPK_DIR/$FPRSA.conf" ] && echo 1 || echo 0)" "entfernen: Schlüssel + Angaben weg"
resp "$BRSA" "$FPRSA" -257; reset; run passkey add "$FPRSA"   # wieder da (für den Agent-Test)

# ---- Agent: Prüfung der Passkey-Bestätigung (W3C WebAuthn §7.2) mit echten Signaturen
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
AG=$T/ag; mkdir -p "$AG/req" "$AG/res"
cat > "$T/agent_upd.py" <<'PYT'
import sys, json, importlib.util, os, time, glob, base64, subprocess, hashlib, struct, shutil
T, AG, UPK, FPES, FPED, FPRSA = sys.argv[1:7]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')
a.REQ = AG + '/req'; a.RES = AG + '/res'; a.SUPERUSERS = AG + '/superusers'; a.OTP_KEY = AG + '/otp.key'; a.OTP_LAST = AG + '/otp.last'; a.LOG = AG + '/agent.log'
a.APPROVERS = AG + '/approvers'; a.APPROVALS_USED = AG + '/used.json'; a.BACKUP_CONF = AG + '/fehlt'
a.UPD_PASSKEYS = UPK; a.UPD_COUNTS = AG + '/counts.json'; a.UPD_PIN_DIR = AG + '/pins'; a.UPD_INFO = AG + '/update-info.json'; a.UPD_MARK = AG + '/upd.mark'
a.conf = lambda: {'DOMAIN': 'ghostnode.example', 'WEB_DIR': AG + '/webrepo'}
open(a.SUPERUSERS, 'w').write('besitzerin\n'); os.chmod(a.SUPERUSERS, 0o644)
calls = []; pins_seen = []
def fake_sh(cmd, t=20, inp=None):
    calls.append(cmd)
    if cmd and cmd[0] == 'git': return subprocess.run(cmd, capture_output=True, text=True).returncode, ''
    pins_seen.append(sorted((os.path.basename(f), open(f).read()) for f in glob.glob(a.UPD_PIN_DIR + '/*')))
    return 0, 'ok'
real_sh = a.sh; a.sh = fake_sh
KEYS = {'es': T + '/es.key', 'es2': T + '/es2.key', 'ed': T + '/ed.key', 'rsa': T + '/rsa.key'}
FPS = {'es': FPES, 'ed': FPED, 'rsa': FPRSA}
CRED = 'Y3JlZC0x'
b64u = lambda b: base64.urlsafe_b64encode(b).decode().rstrip('=')
def sign(key, data):
    f = T + '/sig.in'; open(f, 'wb').write(data)
    if key == 'ed': return subprocess.run(['openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', KEYS[key], '-in', f], capture_output=True).stdout
    return subprocess.run(['openssl', 'dgst', '-sha256', '-sign', KEYS[key], f], capture_output=True).stdout
SHA = 'a' * 40; SHA2 = 'b' * 40
def assertion(arid, rid, arg, key='es', fp=None, exp=None, flags=0x05, cnt=0, origin='https://ghostnode.example', rp='ghostnode.example', typ='webauthn.get',
              text=None, cross=None, cred=CRED, kind='passkey', extra_ad=b''):
    exp = int(time.time()) + 300 if exp is None else exp
    teil, sha = arg.split(' ') if ' ' in arg else ('webseite', arg)
    text = text if text is not None else 'gn-update-v1\n%s\n%s\n%s\n%s\n%d' % (arid, rid, teil, sha, exp)
    c = {'type': typ, 'challenge': b64u(hashlib.sha256(text.encode()).digest()), 'origin': origin}
    if cross is not None: c['crossOrigin'] = cross
    cdj = json.dumps(c).encode()
    ad = hashlib.sha256(rp.encode()).digest() + bytes([flags]) + struct.pack('>I', cnt) + extra_ad
    sig = sign(key, ad + hashlib.sha256(cdj).digest())
    return {'kind': kind, 'rid': arid, 'fp': fp or FPS.get(key, FPES), 'exp': exp, 'id': cred, 'cdj': b64u(cdj), 'ad': b64u(ad), 'sig': b64u(sig)}
n = [0]
def req(rid, arg, appr=None, by='besitzerin', act='update_commit', via=None):
    d = {'id': rid, 'action': act, 'arg': arg, 'by': by, 'ts': int(time.time())}
    if appr is not None: d['approval'] = appr
    if via is not None: d['via'] = via
    f = a.REQ + '/' + rid + '.json'; json.dump(d, open(f, 'w')); n[0] += 1; os.utime(f, (time.time() + n[0], time.time() + n[0]))
def run():
    calls.clear(); pins_seen.clear()
    for f in glob.glob(a.RES + '/*.json'): os.unlink(f)
    a.requests()
    return {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
H = lambda c: c * 16
A = 'webseite ' + SHA
info = a.upd_passkeys_info()
print('INFO', info['state'], info['count'], sorted(k['fp'] for k in info['keys']) == sorted([FPES, FPED, FPRSA]), all(k['cred'] == CRED and k['rp'] == 'ghostnode.example' for k in info['keys']))
# 1) gültig (ES256) → Pins während des Laufs, danach weg; Befehl = update
req(H('1'), A, assertion(H('a'), H('1'), A))
r = run()
print('OK1', r[H('1')]['state'], [' '.join(c[4:]) for c in calls], json.dumps(pins_seen), os.listdir(a.UPD_PIN_DIR), oct(os.stat(a.UPD_PIN_DIR).st_mode & 0o777))
# 2) Ablehnungen (je ein Merkmal falsch)
cases = {
    '2': (A, assertion(H('b'), H('2'), A, key='es2', fp=FPES)),                       # falscher Schlüssel
    '3': (A, assertion(H('c'), H('3'), A, flags=0x01)),                              # UV fehlt
    '4': (A, assertion(H('d'), H('4'), A, flags=0x04)),                              # UP fehlt
    '5': (A, assertion(H('e'), H('5'), A, origin='https://evil.example')),          # falsche Herkunft
    '6': (A, assertion(H('f'), H('6'), A, rp='evil.example')),                       # falsche rpId
    '7': (A, assertion(H('0'), H('7'), 'webseite ' + SHA2)),                         # Challenge für anderen Commit
    '8': (A, assertion(H('9'), H('8'), A, exp=int(time.time()) - 400)),             # abgelaufen
    '9': (A, assertion(H('8'), H('9'), A, exp=int(time.time()) + 3000)),            # zu lange gültig
    'a': ('webseite ' + SHA[:12], assertion(H('7'), H('a'), 'webseite ' + SHA[:12])),   # kurzer Commit
    'b': (A, assertion(H('6'), H('b'), A, typ='webauthn.create')),                   # falscher Vorgang
    'c': (A, assertion(H('5'), H('c'), A, cross=True)),                              # eingebettet
    'd': (A, assertion(H('4'), H('d'), A, cred='YW5kZXJz')),                         # andere Schlüssel-ID
    'e': (A, {'rid': H('3'), 'key': FPES, 'sig': 'AAAA', 'exp': int(time.time()) + 60}),   # Geräte-Freigabe statt Passkey
    'f': (A, None),                                                                  # ohne Freigabe
    '0': (A, assertion(H('2'), H('0'), A, fp='c' * 64)),                             # Passkey nicht eingetragen
}
for k, (arg, ap) in cases.items(): req(H(k), arg, ap)
req(H('2') [:15] + '9', A, assertion(H('1') [:15] + '9', H('2')[:15] + '9', A, extra_ad=b'\x00'))   # angehängte Daten ohne ED-Flag
r = run()
print('REJ', json.dumps({k: [r[H(k)]['state'], r[H(k)]['out']] for k in cases}, ensure_ascii=False))
print('REJX', r[H('2')[:15] + '9']['state'], r[H('2')[:15] + '9']['out'])
print('REJCALLS', len([c for c in calls if c[0] != 'git']), os.listdir(a.UPD_PIN_DIR))
# 3) Wiederholung: dieselbe Bestätigung (gleiche Anfrage + Auftrag) noch einmal
req(H('1'), A, assertion(H('a'), H('1'), A))
r = run(); print('REPLAY', r[H('1')]['state'], 'schon benutzt' in r[H('1')]['out'], len(calls))
# 4) Zähler: 5 ok, dann 5 (gleich) und 0 (zurück) abgelehnt, 6 ok
req(H('3'), A, assertion(H('a')[:15] + '3', H('3'), A, cnt=5)); r = run(); s1 = r[H('3')]['state']
req(H('4'), A, assertion(H('a')[:15] + '4', H('4'), A, cnt=5)); r = run(); s2 = (r[H('4')]['state'], 'Zähler' in r[H('4')]['out'])
req(H('5'), A, assertion(H('a')[:15] + '5', H('5'), A, cnt=0)); r = run(); s3 = (r[H('5')]['state'], 'Zähler' in r[H('5')]['out'])
req(H('6'), A, assertion(H('a')[:15] + '6', H('6'), A, cnt=6)); r = run(); s4 = r[H('6')]['state']
print('COUNT', s1, s2, s3, s4, json.load(open(a.UPD_COUNTS)).get(FPES), oct(os.stat(a.UPD_COUNTS).st_mode & 0o777))
# 5) EdDSA, RS256, Mastodon, über Claude, kein Superuser
M = 'mastodon ' + SHA2
req(H('7'), A, assertion(H('b')[:15] + '7', H('7'), A, key='ed'))
req(H('8'), M, assertion(H('b')[:15] + '8', H('8'), M, key='rsa'))
req(H('9'), A, assertion(H('b')[:15] + '9', H('9'), A, cnt=7), via='claude')
req(H('0'), A, assertion(H('b')[:15] + '0', H('0'), A), by='mallory')
r = run()
print('ALGS', r[H('7')]['state'], r[H('8')]['state'], r[H('9')]['state'], r[H('0')]['state'], [' '.join(c[4:]) for c in calls if c[0] != 'git'], json.dumps(pins_seen))
# 6) Rechte der Liste: Ordner 0755 → abgelehnt
os.chmod(UPK, 0o755)
req(H('c'), A, assertion(H('c')[:15] + '1', H('c'), A)); r = run(); print('PERM', r[H('c')]['state'], 'falsche Rechte' in r[H('c')]['out'], a.upd_passkeys_info()['state'])
os.chmod(UPK, 0o700)
# 7) Schlüsseldatei ≠ Fingerabdruck
shutil.copy(T + '/es2.pub.pem', UPK + '/' + FPES + '.pem'); os.chmod(UPK + '/' + FPES + '.pem', 0o600)
req(H('d'), A, assertion(H('d')[:15] + '1', H('d'), A, key='es2', fp=FPES)); r = run(); print('FPMISMATCH', r[H('d')]['state'], 'passt nicht zum Fingerabdruck' in r[H('d')]['out'])
shutil.copy(T + '/es.pub.pem', UPK + '/' + FPES + '.pem'); os.chmod(UPK + '/' + FPES + '.pem', 0o600)
# 8) Pin-Ordner unsicher → nicht ausgeführt
os.chmod(a.UPD_PIN_DIR, 0o755)
req(H('e'), A, assertion(H('e')[:15] + '1', H('e'), A, cnt=9)); r = run(); print('PINDIR', r[H('e')]['state'], len([c for c in calls if c[0] != 'git']), r[H('e')]['out'])
os.chmod(a.UPD_PIN_DIR, 0o700)
# 9) Stand für die Karte: Wegwerf-Repo mit 2 neuen Commits
print('LEAK', any(x in ''.join(open(f).read() for f in glob.glob(a.RES + '/*.json')) + open(a.LOG).read() for x in ('"cdj"', '"sig"')))
print('TMP', len(glob.glob('/tmp/gn-upd-*')))
a.sh = real_sh
ok = a.upd_tick(now=time.time(), fetch=True); j = a.upd_info()
w = j['teile'].get('webseite', {})
print('TICK', ok, w.get('ahead'), [c['subject'] for c in w.get('commits', [])], len(w.get('installed', '')), w.get('remote') == open(AG + '/remote.sha').read().strip(), a.upd_tick(now=time.time() + 5))
PYT
# Wegwerf-Repo für den Stand (upd_repo_info)
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
G() { git -c user.name=t -c user.email=test@example.invalid -c commit.gpgsign=false "$@"; }
G init -q -b main "$T/up"; (cd "$T/up" && echo 1 > f && G add f && G commit -q -m eins)
G clone -q "$T/up" "$AG/webrepo" 2>/dev/null
(cd "$T/up" && echo 2 > f && G commit -qam zwei && echo 3 > f && G commit -qam "drei <b>fett</b>"); git -C "$T/up" rev-parse HEAD > "$AG/remote.sha"
python3 "$T/agent_upd.py" "$T" "$AG" "$UPK_DIR" "$FPES" "$FPED" "$FPRSA" > "$T/agent_upd.log" 2>&1
L=$T/agent_upd.log
grep -q '^INFO an 3 True True$' "$L"; t $(( $? == 0 )) "status.json: drei Passkeys, nur Fingerabdruck/ID/rpId $(head -c 1500 "$L")"
grep -q "^OK1 ok \['bash /x update --yes'\] .*\"installer\", \"sha=$(printf 'a%.0s' {1..40})\\\\nexp=.*\"webseite\", \"sha=a\{40\}\\\\nexp=.* \[\] 0o700$" "$L"
t $(( $? == 0 )) "gültig (ES256): Update gestartet, Pins für Webseite + Installer während des Laufs, danach gelöscht $(grep '^OK1' "$L")"
W=$(sed -n 's/^REJ //p' "$L")
python3 -c '
import json, sys; w = json.loads(sys.argv[1])
exp = {"2": "Signatur des Passkeys ungültig", "3": "Nutzerprüfung", "4": "Anwesenheit", "5": "Herkunft", "6": "rpId", "7": "Challenge passt nicht",
       "8": "abgelaufen", "9": "zu lange", "a": "40-stelliger Commit", "b": "type", "c": "crossOrigin", "d": "Kennung passt nicht", "e": "Freigabe fehlt",
       "f": "Freigabe fehlt", "0": "nicht für Update-Freigaben eingetragen"}
bad = [k for k, v in exp.items() if w.get(k, ["", ""])[0] != "abgelehnt" or v not in w.get(k, ["", ""])[1]]
print(bad); sys.exit(1 if bad else 0)' "$W" > "$T/rej.out"; t $(( $? == 0 )) "Ablehnungen: falscher Schlüssel, UV/UP fehlt, Herkunft, rpId, Challenge, abgelaufen, zu lange, kurzer Commit, type, crossOrigin, Schlüssel-ID, Geräte-Freigabe, ohne, nicht eingetragen $(cat "$T/rej.out") $W"
grep -q '^REJX abgelehnt authenticatorData unerwartet' "$L"; t $(( $? == 0 )) "angehängte Daten im authenticatorData → abgelehnt"
grep -q '^REJCALLS 0 \[\]$' "$L"; t $(( $? == 0 )) "Ablehnungen: nichts ausgeführt, keine Pins $(grep '^REJCALLS' "$L")"
grep -q '^REPLAY abgelehnt True 0$' "$L"; t $(( $? == 0 )) "Wiederholung derselben Bestätigung → abgelehnt, nichts ausgeführt"
grep -q "^COUNT ok ('abgelehnt', True) ('abgelehnt', True) ok 6 0o600$" "$L"; t $(( $? == 0 )) "Zähler: streng steigend, gleich/zurück abgelehnt, root 0600 $(grep '^COUNT' "$L")"
grep -q "^ALGS ok ok ok abgelehnt \['bash /x update --yes', 'bash /x mastodon forkupdate', 'bash /x update --yes'\] .*\"mastodon\", \"sha=b\{40\}" "$L"
t $(( $? == 0 )) "EdDSA + RS256 gültig, Mastodon → forkupdate mit Mastodon-Pin, über Claude nur mit Passkey, kein Superuser → abgelehnt $(grep '^ALGS' "$L")"
grep -q '^PERM abgelehnt True fehler$' "$L"; t $(( $? == 0 )) "Passkey-Ordner 0755 → abgelehnt"
grep -q '^FPMISMATCH abgelehnt True$' "$L"; t $(( $? == 0 )) "Schlüsseldatei ≠ Fingerabdruck → abgelehnt"
grep -q '^PINDIR Fehler 0 ' "$L"; t $(( $? == 0 )) "Pin-Ordner unsicher → nichts ausgeführt $(grep '^PINDIR' "$L")"
grep -q '^LEAK False$' "$L"; t $(( $? == 0 )) "Bestätigungen nie in results/ oder im Agent-Protokoll"
grep -q '^TMP 0$' "$L"; t $(( $? == 0 )) "temporäre Signaturdateien aufgeräumt"
grep -q "^TICK True 2 \['drei <b>fett</b>', 'zwei'\] 40 True False$" "$L"; t $(( $? == 0 )) "Stand für die Karte: installiert, neuester, neue Commits (neueste zuerst), alle 10 min $(grep '^TICK' "$L")"
grep -q 'Traceback' "$L"; t $(( $? != 0 )) "Agent-Test ohne Python-Fehler $(grep -A3 Traceback "$L" | head -8)"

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
rc=0; GN_GIT_PIN=webseite gn_git_update "$T/i" || rc=$?
is "$rc/$(head_s)" "0/zwei" "Pin (Nachfolger auf dem Zweig) → genau dieser Commit, nicht der neueste"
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
# signierter Weg unverändert: --unsigned (von Hand) weiter bis zum neuesten Commit
(cd "$T/o" && echo 4 > f && G commit -qam vier); GN_ALLOW_UNSIGNED=1; rc=0; gn_git_update "$T/i" || rc=$?; is "$rc/$(head_s)" "0/vier" "ohne Pin: --unsigned wie bisher"; GN_ALLOW_UNSIGNED=0
unset GIT_CONFIG_GLOBAL GIT_CONFIG_NOSYSTEM

echo "updfreigabe_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
