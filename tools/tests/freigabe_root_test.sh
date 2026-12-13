#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für 🔐 Freigabe-Anfragen auf dem Server: „ghostnode freigabe …“ (Block „gn-freigabe“) und die Prüfung im Root-Agent
# (approvers/approval_check/job_allowed). Echte openssl-Signaturen (ECDSA P-256) mit Wegwerf-Schlüsseln – keine Webseite (Platzhalter),
# keine echten Konten, nichts unter /etc. Aufruf: bash tools/tests/freigabe_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -q -- "$2" "$1"; t $(( $? == 0 )) "$3"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Einbindung: Hilfe, Vervollständigung, Aufruf, Optionen
has "$RSRC" '^  freigabe \[status|geraete|geraet add <fingerabdruck>|geraet entfernen <fingerabdruck>\]' "Hilfe: freigabe"
has "$RSRC" 'mcp certs freigabe scriptload' "Vervollständigung: Befehl"
has "$RSRC" 'compgen -W "status geraete geraet passkey sperre"' "Vervollständigung: Unterbefehle"
has "$RSRC" '    freigabe|freigaben) .*cmd_freigabe ;;' "Aufruf: cmd_freigabe"
has "$RSRC" 'case "$CMD" in freigabe|freigaben) continue ;; esac' "Optionen: Unterbefehle durchgelassen"
n_root=$(grep -n '^\[ "$(id -u)" = 0 \] || die "Bitte als root' "$RSRC" | head -1 | cut -d: -f1)
n_call=$(grep -n '    freigabe|freigaben)' "$RSRC" | head -1 | cut -d: -f1)
t $(( n_root > 0 && n_call > n_root )) "nur root (Prüfung vor dem Aufruf)"

# ---- Schlüssel (wie die App: ECDSA P-256, SPKI DER)
for k in k1 k2; do
    openssl ecparam -name prime256v1 -genkey -noout -out "$T/$k.key" 2>/dev/null
    openssl pkey -in "$T/$k.key" -pubout -out "$T/$k.pub.pem" 2>/dev/null
    openssl pkey -pubin -in "$T/$k.pub.pem" -outform DER -out "$T/$k.der" 2>/dev/null
done
FP1=$(sha256sum "$T/k1.der" | cut -d' ' -f1); FP2=$(sha256sum "$T/k2.der" | cut -d' ' -f1)
B1=$(base64 -w0 "$T/k1.der"); B2=$(base64 -w0 "$T/k2.der")
t $(( ${#FP1} == 64 && ${#B1} > 80 )) "Testschlüssel erzeugt"

# ---- Block laden
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/admin-devices.php"
eval "$(root_block admindev)"
eval "$(root_block freigabe)"
declare -F cmd_freigabe fg_add fg_del fg_norm >/dev/null; t $(( $? == 0 )) "gn-freigabe-Block gefunden"
FG_DIR=$T/etc/approvers; mkdir -p "$T/etc"
admdev_web_tool() { printf '%s\n' "$*" >> "$T/calls"; cat "$T/resp.json"; }
logger() { :; }
resp() { printf '{"pubkey":"%s","fp":"%s","device":"gnd_0123456789abcdef01234567","name":"Pixel von Mia","kind":"%s","owner":"mia","superuser":%s,"state":"%s","approve":%s}\n' "$1" "$2" "${3:-phone}" "${4:-true}" "${5:-aktiv}" "${6:-true}" > "$T/resp.json"; }
reset() { rm -f "$T/calls"; : > "$OUT"; }
run() { ARGS=("$@"); ( cmd_freigabe ) > "$T/stdout" 2>&1 < /dev/null; }

# fg_norm: Gruppen, Doppelpunkte, Großbuchstaben
G=$(sed 's/.\{4\}/& /g' <<<"$FP1"); C=$(sed 's/../&:/g;s/:$//' <<<"${FP1^^}")
t $(( $(fg_norm "$G" | grep -c "^$FP1$") == 1 && $(fg_norm "$C" | grep -c "^$FP1$") == 1 )) "Fingerabdruck: Vierergruppen/Doppelpunkte/Groß egal"
fg_norm "abc" >/dev/null; t $(( $? != 0 )) "Fingerabdruck: zu kurz abgelehnt"

YES=0
resp "$B1" "$FP1"; reset; run geraet add "$FP1"; rc=$?
t $(( rc != 0 )) "add ohne Terminal und ohne --yes → abgebrochen"; has "$OUT" 'DIE Ohne Terminal nur mit --yes' "add: Hinweis --yes"
t "$([ -e "$FG_DIR/$FP1.pem" ] && echo 0 || echo 1)" "add ohne Bestätigung: nichts eingetragen"
YES=1
resp "$B2" "$FP1"; reset; run geraet add "$FP1"; rc=$?
t $(( rc != 0 )) "Webseite liefert fremden Schlüssel → abgebrochen"; has "$OUT" 'passt NICHT zum Fingerabdruck' "fremder Schlüssel: Meldung"
t "$([ -e "$FG_DIR/$FP1.pem" ] && echo 0 || echo 1)" "fremder Schlüssel: nichts eingetragen"
resp "$B1" "$FP1" phone false; reset; run geraet add "$FP1"; has "$OUT" 'DIE Das Gerät gehört @mia – kein RootAdmin' "Gerät eines Nicht-RootAdmins → abgelehnt"
resp "$B1" "$FP1" phone true gesperrt; reset; run geraet add "$FP1"; has "$OUT" 'DIE Das Gerät ist nicht aktiv' "gesperrtes Gerät → abgelehnt"
echo '{"error":"Kein gekoppeltes Admin-Gerät mit diesem Fingerabdruck."}' > "$T/resp.json"; reset; run geraet add "$FP1"; has "$OUT" 'DIE Freigabe-Gerät: Kein gekoppeltes' "unbekannter Fingerabdruck: Meldung der Webseite"
reset; run geraet add 'abc;id'; has "$OUT" 'DIE Aufruf: ghostnode freigabe geraet add' "ungültiger Fingerabdruck → Webseite nicht gefragt"; t "$([ -e "$T/calls" ] && echo 0 || echo 1)" "ungültig: kein Aufruf der Webseite"
# P-384 statt P-256
openssl ecparam -name secp384r1 -genkey -noout -out "$T/k3.key" 2>/dev/null; openssl pkey -in "$T/k3.key" -pubout -outform DER -out "$T/k3.der" 2>/dev/null
FP3=$(sha256sum "$T/k3.der" | cut -d' ' -f1); resp "$(base64 -w0 "$T/k3.der")" "$FP3"; reset; run geraet add "$FP3"; has "$OUT" 'DIE Kein ECDSA-P-256' "P-384-Schlüssel → abgelehnt"
# gültig
resp "$B1" "$FP1" watch true aktiv true; reset; run geraet add "$G"; rc=$?
t $(( rc == 0 )) "add (Uhr, RootAdmin, aktiv) → eingetragen $(cat "$OUT")"
has "$T/calls" "^freigabe-schluessel $FP1$" "add: Webseite nur nach dem öffentlichen Schlüssel gefragt"
t "$([ "$(stat -c '%u %a' "$FG_DIR")" = "0 700" ] && echo 1 || echo 0)" "Ordner: root 0700"
t "$([ "$(stat -c '%u %a' "$FG_DIR/$FP1.pem")" = "0 600" ] && [ "$(stat -c '%a' "$FG_DIR/$FP1.txt")" = 600 ] && echo 1 || echo 0)" "Schlüsseldatei: root 0600"
cmp -s "$FG_DIR/$FP1.pem" "$T/k1.pub.pem"; t $(( $? == 0 )) "Datei = öffentlicher Schlüssel (PEM)"
has "$FG_DIR/$FP1.txt" 'Pixel von Mia (Uhr) von @mia' "Bezeichnung gespeichert"
resp "$B1" "$FP1" phone true aktiv false; reset; run geraet add "$FP1"; has "$OUT" 'WARN Dem Gerät fehlt auf der Webseite die Freigabe „approve“' "ohne „approve“: Warnung"
reset; run geraete; has "$T/stdout" "$(sed 's/.\{4\}/& /g;s/ $//' <<<"$FP1" | cut -c1-19)" "geraete: Fingerabdruck in Gruppen"
reset; run status; has "$OUT" 'OK 1 Freigabe-Gerät(e) eingetragen' "status: Anzahl"
chmod 755 "$FG_DIR"; reset; run status; has "$OUT" 'WARN Freigabe-Ordner: .* hat falsche Rechte' "status: falsche Rechte gemeldet"
resp "$B2" "$FP2"; reset; run geraet add "$FP2"; has "$OUT" 'DIE Freigabe-Ordner: ' "add: falsche Ordnerrechte → nichts eingetragen"; chmod 700 "$FG_DIR"
# entfernen
reset; run geraet entfernen "${FP1:0:8}"; has "$OUT" 'DIE Aufruf: ghostnode freigabe geraet entfernen' "entfernen: mind. 12 Zeichen"
YES=0; reset; run geraet entfernen "${FP1:0:16}"; has "$OUT" 'DIE Das ist das letzte Freigabe-Gerät' "letztes Gerät: ohne Terminal nur mit --yes"
t "$([ -e "$FG_DIR/$FP1.pem" ] && echo 1 || echo 0)" "letztes Gerät bleibt ohne --yes"
YES=1; reset; run geraet entfernen "${FP1:0:16}"; rc=$?
t "$([ $rc = 0 ] && [ ! -e "$FG_DIR/$FP1.pem" ] && [ ! -e "$FG_DIR/$FP1.txt" ] && echo 1 || echo 0)" "entfernen mit --yes: Schlüssel weg"
reset; run geraet entfernen "${FP1:0:16}"; has "$OUT" 'DIE Kein eingetragenes Freigabe-Gerät' "entfernen: unbekannt"
# Nur Terminal – kein Agent-Auftrag
! grep -qE "act (==|in) .*'freigabe|'freigabe_(add|del)'" "$RSRC"; t $(( $? == 0 )) "kein Agent-Auftrag zum Eintragen (nur Terminal)"

# ---- Agent: Prüfung mit echten Signaturen
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
AG=$T/ag; mkdir -p "$AG/req" "$AG/res"
cat > "$T/agent_fg.py" <<'PYT'
import sys, json, importlib.util, os, time, glob, base64, subprocess, shutil
T, AG, FP1, FP2 = sys.argv[1:5]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')   # S2: Testpfad /x ist kein echtes Root-Script (eigener Test: libexec_trust_root_test.sh)
a.REQ = AG + '/req'; a.RES = AG + '/res'; a.SUPERUSERS = AG + '/superusers'; a.OTP_KEY = AG + '/otp.key'; a.OTP_LAST = AG + '/otp.last'; a.LOG = AG + '/agent.log'
a.APPROVERS = AG + '/approvers'; a.APPROVALS_USED = AG + '/used.json'; a.BACKUP_CONF = AG + '/fehlt'
open(a.SUPERUSERS, 'w').write('besitzerin\n'); os.chmod(a.SUPERUSERS, 0o644)
def install(fp, pub):
    os.makedirs(a.APPROVERS, exist_ok=True); os.chmod(a.APPROVERS, 0o700)
    shutil.copy(pub, a.APPROVERS + '/' + fp + '.pem'); os.chmod(a.APPROVERS + '/' + fp + '.pem', 0o600)
calls = []
def fake_sh(cmd, t=20, inp=None): calls.append(cmd); return 0, 'ok'
a.sh = fake_sh
def sign(key, text): return base64.b64encode(subprocess.run(['openssl', 'dgst', '-sha256', '-sign', T + '/' + key + '.key'], input=text.encode(), capture_output=True).stdout).decode()
n = [0]
def req(rid, act, arg, by='admin2', appr=None, otp=None):
    d = {'id': rid, 'action': act, 'arg': arg, 'by': by, 'ts': int(time.time())}
    if appr is not None: d['approval'] = appr
    if otp is not None: d['otp'] = otp
    f = a.REQ + '/' + rid + '.json'; json.dump(d, open(f, 'w')); n[0] += 1; os.utime(f, (time.time() + n[0], time.time() + n[0]))
def appr(arid, rid, act, arg, by='admin2', key='k1', fp=FP1, exp=None, text=None):
    exp = int(time.time()) + 300 if exp is None else exp
    return {'rid': arid, 'key': fp, 'sig': sign(key, text if text is not None else a.approval_text(arid, rid, act, arg, by, exp)), 'exp': exp}
def run():
    calls.clear()
    for f in glob.glob(a.RES + '/*.json'): os.unlink(f)
    a.requests()
    return {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
H = lambda c: c * 16
# 1) ohne Freigabe-Geräte: wie bisher (RootAdmin frei, auch kritisch); Freigabe eines Admins → Gerät nicht eingetragen
print('INFO0', json.dumps(a.approvers_info()))
req(H('a'), 'ssh_key_del', 'SHA256:' + 'A' * 43, by='besitzerin')
req(H('b'), 'restart:nginx', '', appr=appr('1' * 16, H('b'), 'restart:nginx', ''))
r = run(); print('NOAPP', r[H('a')]['state'], r[H('b')]['state'], 'nicht als Freigabe-Gerät eingetragen' in r[H('b')]['out'])
install(FP1, T + '/k1.pub.pem')
print('INFO1', json.dumps(a.approvers_info()))
# 2) normaler Admin (kein Server-Code eingerichtet)
req(H('c'), 'restart:nginx', '', appr=appr('2' * 16, H('c'), 'restart:nginx', ''))                                    # gültig
req(H('d'), 'logs', 'mariadb', appr=appr('3' * 16, H('d'), 'logs', 'nginx', text=a.approval_text('3' * 16, H('d'), 'logs', 'nginx', 'admin2', int(time.time()) + 300)) | {'exp': int(time.time()) + 300})   # Argument verändert
req(H('e'), 'check', '', appr=appr('4' * 16, H('e'), 'check', '', key='k2'))                                         # falscher Schlüssel (fp von k1)
req(H('f'), 'check', '', appr=appr('5' * 16, H('f'), 'check', '', exp=int(time.time()) - 200))                       # abgelaufen
req(H('0'), 'check', '', appr=appr('6' * 16, H('0'), 'check', '', exp=int(time.time()) + 2000))                     # zu lange gültig
req(H('1'), 'check', '', appr=appr('7' * 16, H('1'), 'check', '', key='k2', fp=FP2))                                 # Schlüssel nicht in der Liste
req(H('2'), 'ssh_key_del', 'SHA256:' + 'A' * 43, appr=appr('8' * 16, H('2'), 'ssh_key_del', 'SHA256:' + 'A' * 43))  # RootAdmin-Auftrag
req(H('3'), 'check', '', by='admin3', appr=appr('9' * 16, H('3'), 'check', '', by='admin2'))                        # anderer Antragsteller
req(H('4'), 'check', '')                                                                                             # ohne alles
req(H('5'), 'check', '', appr={'rid': 'x', 'key': FP1, 'sig': 'AAAA', 'exp': 1})                                     # kaputte Form
req(H('6'), 'check', '', appr='ja')                                                                                  # keine Struktur
r = run()
print('ADMIN', [r[H(k)]['state'] for k in 'cdef0123456'])
print('WHY', json.dumps({k: r[H(k)]['out'] for k in 'def0123456' if 'out' in r[H(k)]}, ensure_ascii=False))
print('NOTE', 'Freigabe von Gerät ' + FP1[:16] in r[H('c')].get('approval', ''), [' '.join(c[4:]) for c in calls])
# 3) Wiederholung: dieselbe Auftragsdatei noch einmal (gleiche Freigabe, gleiche Auftrags-ID) – und gleiche Freigabe mit anderer ID
same = appr('2' * 16, H('c'), 'restart:nginx', '')
req(H('c'), 'restart:nginx', '', appr=same)
r = run(); print('REUSE', r[H('c')]['state'], 'schon benutzt' in r[H('c')]['out'], len(calls))
print('USEDPERM', oct(os.stat(a.APPROVALS_USED).st_mode & 0o777))
# 4) RootAdmin: kritisch nur mit Freigabe; normale Aufträge frei
ka = 'SHA256:' + 'C' * 43
req(H('7'), 'ssh_key_del', ka, by='besitzerin')                                                                      # ohne Freigabe
req(H('8'), 'ssh_key_del', ka, by='besitzerin', appr=appr('a' * 16, H('8'), 'ssh_key_del', ka, by='besitzerin'))   # mit eigener Freigabe
req(H('9'), 'update', '', by='besitzerin')                                                                           # normal
req(H('a'), 'fw_open', '25565/tcp - mc', by='besitzerin', appr=appr('b' * 16, H('a'), 'fw_open', '25565/tcp - mc', by='mallory'))   # Freigabe für jemand anderen
r = run(); print('SUPER', [r[H(k)]['state'] for k in '789a'], [' '.join(c[4:]) for c in calls])
# 5) Rechte der Liste: Ordner 0755 / Datei 0644 / Link → kritische Aufträge abgelehnt, Admin-Freigaben auch
os.chmod(a.APPROVERS, 0o755)
req(H('b'), 'ssh_key_del', ka, by='besitzerin', appr=appr('c' * 16, H('b'), 'ssh_key_del', ka, by='besitzerin'))
req(H('d'), 'check', '', appr=appr('d' * 16, H('d'), 'check', ''))
req(H('e'), 'update', '', by='besitzerin')
r = run(); print('PERMDIR', [r[H(k)]['state'] for k in 'bde'], 'falsche Rechte' in r[H('b')]['out'], a.approvers_info()['state'])
os.chmod(a.APPROVERS, 0o700); os.chmod(a.APPROVERS + '/' + FP1 + '.pem', 0o644)
req(H('f'), 'check', '', appr=appr('e' * 16, H('f'), 'check', ''))
r = run(); print('PERMFILE', r[H('f')]['state'], 'falsche Rechte' in r[H('f')]['out'])
os.chmod(a.APPROVERS + '/' + FP1 + '.pem', 0o600)
# 6) Dateiname passt nicht zum Schlüssel (k2 als FP1 abgelegt) → abgelehnt, obwohl mit k2 signiert
shutil.copy(T + '/k2.pub.pem', a.APPROVERS + '/' + FP1 + '.pem'); os.chmod(a.APPROVERS + '/' + FP1 + '.pem', 0o600)
req(H('0'), 'check', '', appr=appr('f' * 16, H('0'), 'check', '', key='k2', fp=FP1))
r = run(); print('FPMISMATCH', r[H('0')]['state'], 'passt nicht zum Fingerabdruck' in r[H('0')]['out'])
shutil.copy(T + '/k1.pub.pem', a.APPROVERS + '/' + FP1 + '.pem')
# 7) leere Liste = aus: RootAdmin wieder frei
os.unlink(a.APPROVERS + '/' + FP1 + '.pem')
req(H('1'), 'ssh_key_del', ka, by='besitzerin')
r = run(); print('EMPTY', r[H('1')]['state'], a.approvers_info()['state'])
# keine Geheimnisse/Signaturen in results/ oder im Protokoll
blob = ''.join(open(f).read() for f in glob.glob(a.RES + '/*.json')) + open(a.LOG).read()
print('LEAK', same['sig'][:30] in blob)
print('TMP', len(glob.glob('/tmp/gn-freigabe-*')))
PYT
mkdir -p "$AG"
python3 "$T/agent_fg.py" "$T" "$AG" "$FP1" "$FP2" > "$T/agent_fg.log" 2>&1
L=$T/agent_fg.log
grep -q '^INFO0 {"state": "aus", "count": 0, "fps": \[\], "error": ""}$' "$L"; t $(( $? == 0 )) "Agent: ohne Liste „aus“ $(head -c 600 "$L")"
grep -q "^NOAPP ok abgelehnt True$" "$L"; t $(( $? == 0 )) "ohne Freigabe-Geräte: RootAdmin frei, Admin-Freigabe abgelehnt (Gerät nicht eingetragen) $(grep '^NOAPP' "$L")"
grep -q "^INFO1 {\"state\": \"an\", \"count\": 1, \"fps\": \[\"$FP1\"\], \"error\": \"\"}$" "$L"; t $(( $? == 0 )) "status.json: nur Fingerabdrücke $(grep '^INFO1' "$L")"
grep -q "^ADMIN \['ok', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt'\]$" "$L"
t $(( $? == 0 )) "Admin: nur gültige Freigabe; Argument verändert, falscher Schlüssel, abgelaufen, zu lange, nicht in der Liste, RootAdmin-Auftrag, anderer Antragsteller, ohne, kaputt → abgelehnt $(grep '^ADMIN' "$L")"
W=$(sed -n 's/^WHY //p' "$L")
python3 -c '
import json, sys; w = json.loads(sys.argv[1])
exp = {"d": "Signatur der Freigabe ungültig", "e": "Signatur der Freigabe ungültig", "f": "abgelaufen", "0": "zu lange", "1": "nicht als Freigabe-Gerät eingetragen",
       "2": "nur RootAdmins", "3": "Signatur der Freigabe ungültig", "4": "agent-2fa", "5": "Form", "6": "Freigabe fehlt"}
bad = [k for k, v in exp.items() if v not in w.get(k, "")]
sys.exit(1 if bad else 0)' "$W"; t $(( $? == 0 )) "Gründe stimmen $W"
grep -Eq "^NOTE True \['(systemctl restart nginx|service nginx restart)'\]$" "$L"; t $(( $? == 0 )) "Admin mit Freigabe: genau ein Auftrag ausgeführt, Hinweis im Ergebnis $(grep '^NOTE' "$L")"
grep -q "^REUSE abgelehnt True 0$" "$L"; t $(( $? == 0 )) "Wiederholung derselben Freigabe → abgelehnt, nichts ausgeführt $(grep '^REUSE' "$L")"
grep -q "^USEDPERM 0o600$" "$L"; t $(( $? == 0 )) "Liste benutzter Freigaben: 0600"
grep -Eq "^SUPER \['abgelehnt', 'ok', 'ok', 'abgelehnt'\] \[.*SHA256:C{43}.*'bash /x update --yes'\]$" "$L"
t $(( $? == 0 )) "RootAdmin: kritisch nur mit eigener Freigabe, normale Aufträge frei, Freigabe für andere Person ungültig $(grep '^SUPER' "$L")"
grep -q "^PERMDIR \['abgelehnt', 'abgelehnt', 'ok'\] True fehler$" "$L"; t $(( $? == 0 )) "Ordner 0755: kritisch + Admin-Freigaben abgelehnt, normale RootAdmin-Aufträge weiter $(grep '^PERMDIR' "$L")"
grep -q "^PERMFILE abgelehnt True$" "$L"; t $(( $? == 0 )) "Schlüsseldatei 0644 → abgelehnt"
grep -q "^FPMISMATCH abgelehnt True$" "$L"; t $(( $? == 0 )) "Schlüsseldatei ≠ Fingerabdruck (Dateiname) → abgelehnt $(grep '^FPMISMATCH' "$L")"
grep -q "^EMPTY ok aus$" "$L"; t $(( $? == 0 )) "leere Liste: wieder wie ohne Freigabe-Geräte"
grep -q "^LEAK False$" "$L"; t $(( $? == 0 )) "Signaturen nie in results/ oder im Agent-Protokoll"
grep -q "^TMP 0$" "$L"; t $(( $? == 0 )) "temporäre Signaturdateien aufgeräumt"
root_grep -q "'openssl', 'dgst', '-sha256', '-verify', keys\[fp\], '-signature', sp\], input="; t $(( $? == 0 )) "Signatur und Text nie auf der Kommandozeile (stdin + Datei 0600)"
root_grep -q "out\['approvers'\] = approvers_info()"; t $(( $? == 0 )) "status.json bekommt den Stand der Freigabe-Geräte"
root_grep -q "ok, why = superuser_ok(by)" && root_grep -q "ok, why = admin_ok(act, arg, otp)" && root_grep -q "ok, why, fgnote = job_allowed(act, arg, by, otp, appr, rid)"; t $(( $? == 0 )) "Agent: Prüfung in job_allowed eingebunden"

echo "freigabe_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
