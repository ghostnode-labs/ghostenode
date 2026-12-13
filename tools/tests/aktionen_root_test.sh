#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für 🔌 Claude-Konnektor „Server-Aktionen“ im Root-Agent (Block „gn-claude-agent“ in server/libexec/ghostnode-agent.py):
# Aufträge mit „via“: „claude“ → nur die feste Liste; lesende nur für RootAdmin, ändernde NUR mit gültiger Geräte-Freigabe (echte
# ECDSA-P-256-Signaturen mit Wegwerf-Schlüsseln), auch für RootAdmin; alles andere abgelehnt, ohne die Freigabe zu verbrauchen.
# Keine echten Befehle (sh() ist eine Attrappe), nichts unter /etc. Aufruf: bash tools/tests/aktionen_root_test.sh < /dev/null
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

for k in k1 k2; do
    openssl ecparam -name prime256v1 -genkey -noout -out "$T/$k.key" 2>/dev/null
    openssl pkey -in "$T/$k.key" -pubout -out "$T/$k.pub.pem" 2>/dev/null
    openssl pkey -pubin -in "$T/$k.pub.pem" -outform DER -out "$T/$k.der" 2>/dev/null
done
FP1=$(sha256sum "$T/k1.der" | cut -d' ' -f1); FP2=$(sha256sum "$T/k2.der" | cut -d' ' -f1)
t $(( ${#FP1} == 64 )) "Testschlüssel erzeugt"

root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
AG=$T/ag; mkdir -p "$AG/req" "$AG/res"
cat > "$T/agent_cl.py" <<'PYT'
import sys, json, importlib.util, os, time, glob, base64, subprocess, shutil
T, AG, FP1, FP2 = sys.argv[1:5]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')
a.REQ = AG + '/req'; a.RES = AG + '/res'; a.SUPERUSERS = AG + '/superusers'; a.OTP_KEY = AG + '/otp.key'; a.OTP_LAST = AG + '/otp.last'; a.LOG = AG + '/agent.log'
a.APPROVERS = AG + '/approvers'; a.APPROVALS_USED = AG + '/used.json'; a.BACKUP_CONF = AG + '/fehlt'
open(a.SUPERUSERS, 'w').write('besitzerin\n'); os.chmod(a.SUPERUSERS, 0o644)
calls = []
def fake_sh(cmd, t=20, inp=None): calls.append(cmd[4:]); return 0, 'ok'
a.sh = fake_sh
a.unit = lambda n: n
def sign(key, text): return base64.b64encode(subprocess.run(['openssl', 'dgst', '-sha256', '-sign', T + '/' + key + '.key'], input=text.encode(), capture_output=True).stdout).decode()
n = [0]
def req(rid, act, arg='', by='besitzerin', appr=None, via='claude'):
    d = {'id': rid, 'action': act, 'arg': arg, 'by': by, 'ts': int(time.time())}
    if appr is not None: d['approval'] = appr
    if via is not None: d['via'] = via
    f = a.REQ + '/' + rid + '.json'; json.dump(d, open(f, 'w')); n[0] += 1; os.utime(f, (time.time() + n[0], time.time() + n[0]))
def appr(arid, rid, act, arg='', by='besitzerin', key='k1', fp=FP1):
    exp = int(time.time()) + 300
    return {'rid': arid, 'key': fp, 'sig': sign(key, a.approval_text(arid, rid, act, arg, by, exp)), 'exp': exp}
def run():
    calls.clear()
    for f in glob.glob(a.RES + '/*.json'): os.unlink(f)
    a.requests()
    return {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
H = lambda c: c * 16
st = lambda r, ks: [r[H(k)]['state'] for k in ks]
out = lambda r, k: r[H(k)].get('out', '')
cmds = lambda: sorted(' '.join(c) for c in calls)
# Einheit
print('KIND', [a.claude_kind(x, y) for x, y in [('check', ''), ('logs', 'nginx'), ('tempo_status', ''), ('mstdn_status', ''), ('mstdn_quelle', 'status'), ('mstdn_quelle', 'ghostnode'),
    ('mstdn_quelle', 'evil'), ('backup', ''), ('update', ''), ('restart:nginx', ''), ('restart:sshd', ''), ('ssh_key_del', 'x'), ('fw_open', 'x'), ('reboot', ''), ('apt_upgrade', ''),
    ('superuser_add', 'x'), ('cloud_wipe', 'alle'), ('dns_rr_add', 'x'), ('certs', ''), ('backup_verify', '')]])
print('SUONLY', a.su_only('mstdn_quelle', 'ghostnode'), a.su_only('mstdn_quelle', 'original'), a.su_only('mstdn_quelle', 'status'))
print('SPECIAL', [a.special_action(x, y) for x, y in [('tempo_status', ''), ('mstdn_status', ''), ('mstdn_quelle', 'status'), ('mstdn_quelle', 'ghostnode')]])
print('SPECBAD', [a.special_action(x, y)[0][0] for x, y in [('tempo_status', '; id'), ('mstdn_status', 'x'), ('mstdn_quelle', 'ghostnode; reboot')]])
# 1) ohne Freigabe-Geräte: lesen geht (RootAdmin), ändern nie
req(H('a'), 'check'); req(H('b'), 'backup'); req(H('c'), 'restart:nginx', appr=appr('1' * 16, H('c'), 'restart:nginx'))
r = run(); print('NOAPP', st(r, 'abc'), 'Freigabe-Gerät' in out(r, 'b'), 'Freigabe-Gerät' in out(r, 'c'), cmds())
os.makedirs(a.APPROVERS, exist_ok=True); os.chmod(a.APPROVERS, 0o700)
shutil.copy(T + '/k1.pub.pem', a.APPROVERS + '/' + FP1 + '.pem'); os.chmod(a.APPROVERS + '/' + FP1 + '.pem', 0o600)
# 2) lesen
req(H('d'), 'check'); req(H('e'), 'logs', 'nginx'); req(H('f'), 'tempo_status'); req(H('0'), 'mstdn_status'); req(H('1'), 'mstdn_quelle', 'status')
req(H('2'), 'check', by='mallory')   # kein RootAdmin
r = run(); print('READ', st(r, 'def012'), 'RootAdmin' in out(r, '2'), cmds())
# 3) ändern: nur mit gültiger Freigabe – auch für RootAdmin
req(H('3'), 'backup')                                                                                        # ohne Freigabe
req(H('4'), 'backup', appr=appr('2' * 16, H('4'), 'backup'))                                                  # gültig
req(H('5'), 'restart:nginx', appr=appr('3' * 16, H('5'), 'restart:mariadb'))                                  # Signatur über anderen Auftrag
req(H('6'), 'update', appr=appr('4' * 16, H('6'), 'update', key='k2', fp=FP2))                                # Gerät nicht eingetragen
req(H('7'), 'mstdn_quelle', 'ghostnode', appr=appr('5' * 16, H('7'), 'mstdn_quelle', 'ghostnode'))            # gültig
req(H('8'), 'mstdn_quelle', 'original')                                                                       # ohne Freigabe
req(H('9'), 'restart:nginx', by='mallory', appr=appr('6' * 16, H('9'), 'restart:nginx', by='mallory'))        # gültige Freigabe, aber kein RootAdmin
r = run(); print('CHANGE', st(r, '3456789'), 'Freigabe fehlt' in out(r, '3'), 'Signatur' in out(r, '5'), cmds())
print('VIA', r[H('4')].get('via'), 'Freigabe von Gerät' in r[H('4')].get('approval', ''))
# 4) nie über Claude – auch nicht mit gültiger Freigabe, und die Freigabe wird dabei NICHT verbraucht
k43 = 'SHA256:' + 'A' * 43
bad = [('a', 'ssh_key_del', k43), ('b', 'fw_open', '25565/tcp - mc'), ('c', 'reboot', ''), ('d', 'apt_upgrade', ''), ('e', 'superuser_add', 'eve'), ('f', 'cloud_wipe', 'alle'),
       ('0', 'restart:sshd', ''), ('1', 'mstdn_quelle', 'evil'), ('2', 'certs', ''), ('3', 'ssh_password', 'on')]
for k, x, y in bad: req(H(k), x, y, appr=appr(('7' + k) * 8, H(k), x, y))
r = run(); print('NEVER', sorted(set(v['state'] for v in r.values())), all('nicht erlaubt' in v.get('out', '') for v in r.values()), len(r), sorted(k for k, _, _ in bad if H(k) not in r), cmds())
print('UNUSED', sorted(json.load(open(a.APPROVALS_USED)).keys()) == sorted(['2' * 16, 'job:' + H('4'), '5' * 16, 'job:' + H('7')]) if os.path.exists(a.APPROVALS_USED) else 'fehlt')
# 5) fremde Herkunft, und ohne „via“ bleibt alles wie bisher
req(H('4'), 'backup', via='web'); req(H('5'), 'backup', via=None); req(H('6'), 'restart:nginx', via=None)
r = run(); print('OTHER', st(r, '456'), 'Herkunft' in out(r, '4'), cmds())
# 6) Wiederholung derselben Freigabe → abgelehnt
same = appr('8' * 16, H('8'), 'backup')
req(H('8'), 'backup', appr=same); r = run(); s1 = r[H('8')]['state']
req(H('8'), 'backup', appr=same); r = run(); print('REUSE', s1, r[H('8')]['state'], 'schon benutzt' in out(r, '8'))
blob = ''.join(open(f).read() for f in glob.glob(a.RES + '/*.json')) + open(a.LOG).read()
print('LEAK', same['sig'][:30] in blob)
PYT
python3 "$T/agent_cl.py" "$T" "$AG" "$FP1" "$FP2" > "$T/out.log" 2>&1
L=$T/out.log
g() { local rc k; grep -E "$1" "$L" >/dev/null; rc=$?; k=${1#^}; k=${k%% *}; t $(( rc == 0 )) "$2 $(grep "^$k " "$L" | head -c 700)"; }
[ "$(grep -c '' "$L")" -ge 12 ]; t $(( $? == 0 )) "Testlauf vollständig $(tail -c 600 "$L")"
g "^KIND \['lesen', 'lesen', 'lesen', 'lesen', 'lesen', 'aendern', None, 'aendern', 'aendern', 'aendern', None, None, None, None, None, None, None, None, None, None\]$" \
  "feste Liste: lesen/ändern/nie (Zugänge, Firewall, Neustart, System-Updates, RootAdmin, Cloud, DNS, Zertifikate, unbekannte Dienste)"
g "^SUONLY True True False$" "mstdn_quelle original|ghostnode = RootAdmin-Auftrag, status nicht"
g "^SPECIAL \[\(\['bash', '/x', 'tempo', 'status'\], 120\), \(\['bash', '/x', 'mastodon', 'status'\], 120\), \(\['bash', '/x', 'mastodon', 'quelle', 'status'\], 120\), \(\['bash', '/x', 'mastodon', 'quelle', 'ghostnode'\], 7200\)\]$" \
  "Lese-/Quell-Aufträge: feste Argumentlisten (keine Shell)"
g "^SPECBAD \['sh', 'sh', 'sh'\]$" "ungültige Argumente → nur Fehlermeldung, nie das Root-Script"
g "^NOAPP \['ok', 'abgelehnt', 'abgelehnt'\] True True \['bash /x check'\]$" "ohne Freigabe-Geräte: lesen ja, ändern nie (auch nicht mit Signatur)"
g "^READ \['ok', 'ok', 'ok', 'ok', 'ok', 'abgelehnt'\] True \['bash /x check', 'bash /x mastodon quelle status', 'bash /x mastodon status', 'bash /x tempo status', 'journalctl -u nginx -n 80 --no-pager -o short-iso'\]$" \
  "lesen: nur RootAdmins, genau die festen Befehle"
g "^CHANGE \['abgelehnt', 'ok', 'abgelehnt', 'abgelehnt', 'ok', 'abgelehnt', 'abgelehnt'\] True True \['/usr/local/sbin/ghostnode-backup', 'bash /x mastodon quelle ghostnode'\]$" \
  "ändern: nur mit gültiger Freigabe eines eingetragenen Geräts über genau diesen Auftrag, nur RootAdmins"
g "^VIA claude True$" "Ergebnis vermerkt via=claude und die Freigabe"
g "^NEVER \['abgelehnt'\] True 9 \['0'\] \[\]$" "nie über Claude: alles andere abgelehnt, nichts ausgeführt (restart:sshd ist schon ein unbekannter Auftrag)"
g "^UNUSED True$" "abgelehnte Aufträge verbrauchen keine Freigabe"
g "^OTHER \['abgelehnt', 'ok', 'ok'\] True \['/usr/local/sbin/ghostnode-backup', 'systemctl restart nginx'\]$|^OTHER \['abgelehnt', 'ok', 'ok'\] True \['/usr/local/sbin/ghostnode-backup', 'service nginx restart'\]$" \
  "fremde Herkunft abgelehnt; ohne „via“ unverändert (RootAdmin frei)"
g "^REUSE ok abgelehnt True$" "dieselbe Freigabe nur einmal"
g "^LEAK False$" "Signaturen nie in results/ oder im Agent-Protokoll"
root_grep -q '^# >>> gn-claude-agent' && root_grep -q '^# <<< gn-claude-agent$'; t $(( $? == 0 )) "Marker gn-claude-agent"
root_grep -q "if via is not None: ok, why, fgnote = (False, 'Root-Script: ' + rs_why, '') if not rs_ok else claude_job_allowed(act, arg, by, appr, rid)"; t $(( $? == 0 )) "requests(): Claude-Aufträge nur über claude_job_allowed (Root-Script-Prüfung zuerst)"
python3 - "$HERE/../../server/libexec/ghostnode-agent.py" <<'PY' >/dev/null 2>&1; t $(( $? == 0 )) "Auftragsnamen mit Ziffern (f2b_unban) werden nicht mehr still verworfen"
import re, sys
src = open(sys.argv[1]).read()
m = re.search(r"re\.fullmatch\(r'(\[[^']*\]\{2,20\}[^']*)', act\)", src)
assert m, 'Filter nicht gefunden'
pat = m.group(1)
assert re.fullmatch(pat, 'f2b_unban') and re.fullmatch(pat, 'restart:nginx') and not re.fullmatch(pat, 'x;rm') and not re.fullmatch(pat, 'A_B')
PY
echo "aktionen_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
