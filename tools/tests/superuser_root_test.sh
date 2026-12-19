#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; $? nach Bedingungen ist Absicht
# Tests für „ghostnode rootadmin …“ (Block „gn-superuser“) und die Agent-Aufträge superuser_add/superuser_del (Block „gn-superuser-agent“).
# Nur Mocks: RootAdmin-Liste, Server-Code-Schlüssel, Auftrags-/Ergebnis-Ordner liegen in einem Wegwerf-Ordner; das Root-Script wird nie
# wirklich aufgerufen (sh() ist nachgebildet), kein Panel/Mastodon-Abgleich (sso_cmd nachgebildet). Aufruf: bash tools/tests/superuser_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Terminal: cmd_superuser (Block herauslösen, Umgebung nachbilden)
BLK=$T/su.sh
sed -n '/^# >>> gn-superuser (/,/^# <<< gn-superuser$/p' "$RSRC" > "$BLK"
grep -q '^cmd_superuser() {' "$BLK" && grep -q '^su_py() {' "$BLK"; t $(( $? == 0 )) "Block gn-superuser gefunden"
is "$(root_grep -c '^cmd_superuser() {')" "1" "cmd_superuser nur einmal im Script"
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; F=$CONF_DIR/superusers
run() {   # run ARG… → Ausgabe + „rc=N“; sso_cmd nachgebildet (zählt Abgleiche)
    ( set -Eeuo pipefail
      ok() { echo "OK $*"; }; die() { echo "DIE $*"; exit 1; }; warn() { echo "WARN $*"; }
      chown() { :; }; sso_cmd() { echo "SYNC ${ARGS[*]}"; }
      . "$BLK"; ARGS=("$@"); cmd_superuser ) 2>&1
    echo "rc=$?"
}
o=$(run list); case "$o" in *"Keine RootAdmins eingetragen – niemand darf"*"rc=0"*) t 1 "" ;; *) t 0 "leere Liste: Hinweis „niemand“ ($o)" ;; esac
o=$(run @anna); case "$o" in *"OK „anna“ ist jetzt RootAdmin"*"SYNC admin-sync"*"rc=0"*) t 1 "" ;; *) t 0 "superuser @anna: eingetragen + Abgleich ($o)" ;; esac
o=$(run add Bert.B); case "$o" in *"„Bert.B“ ist jetzt RootAdmin"*"SYNC admin-sync"*"rc=0"*) t 1 "" ;; *) t 0 "superuser add Bert.B ($o)" ;; esac
run add BERT.B >/dev/null; run anna >/dev/null
is "$(grep -vc '^#' "$F")" "2" "doppelt eintragen (Groß/Klein, @) → nur einmal in der Liste"
is "$(stat -c %a "$F")" "644" "Liste 0644 (Webseite liest, nur root schreibt)"
o=$(run add --force); case "$o" in *"DIE "*"rc=1"*) t 1 "" ;; *) t 0 "add --force → kein Name ($o)" ;; esac
for bad in "a" "-dx" ".abc" "-force" "a b c" "x;reboot" 'a$(id)' "abcdefghijklmnopqrstuvwxyz0123456789" "ab/c" "ab@c"; do
    o=$(run add "$bad"); case "$o" in *"DIE Ungültiger Benutzername"*"rc=1"*) t 1 "" ;; *) t 0 "ungültiger Name abgelehnt: $bad ($o)" ;; esac
done
o=$(run add Jürgen_9); case "$o" in *"ist jetzt RootAdmin"*"rc=0"*) t 1 "" ;; *) t 0 "Umlaute wie auf der Webseite erlaubt ($o)" ;; esac
o=$(run -d @Jürgen_9); case "$o" in *"„Jürgen_9“ ist kein RootAdmin mehr"*"SYNC admin-sync"*"rc=0"*) t 1 "" ;; *) t 0 "-d @Jürgen_9 ($o)" ;; esac
o=$(run -d nobody); case "$o" in *"DIE „nobody“ ist kein RootAdmin"*"rc=1"*) t 1 "" ;; *) t 0 "-d unbekannt → Fehler ($o)" ;; esac
printf '# Kommentar bleibt\n@anna\n' > "$F"; printf 'BERT.B\n' >> "$F"
o=$(run -d bert.b); case "$o" in *"kein RootAdmin mehr"*"rc=0"*) t 1 "" ;; *) t 0 "-d: Groß/Klein egal ($o)" ;; esac
is "$(cat "$F")" "# Kommentar bleibt
@anna" "-d: nur die passende Zeile entfernt, Kommentare + „@name“ bleiben"
o=$(run -d anna); case "$o" in *"DIE „anna“ ist der letzte RootAdmin"*"--force"*"rc=1"*) t 1 "" ;; *) t 0 "letzter RootAdmin ohne --force abgelehnt ($o)" ;; esac
grep -q '^@anna$' "$F"; t $(( $? == 0 )) "letzter RootAdmin bleibt eingetragen"
o=$(run -d anna --force); case "$o" in *"kein RootAdmin mehr"*"rc=0"*) t 1 "" ;; *) t 0 "-d … --force entfernt den letzten ($o)" ;; esac
o=$(run --force -d x.y); case "$o" in *"DIE „x.y“ ist kein RootAdmin"*) t 1 "" ;; *) t 0 "--force an beliebiger Stelle wird nicht als Name gelesen ($o)" ;; esac
printf 'axb\n' > "$F"; run add a.b-c >/dev/null
o=$(run -d a.b); case "$o" in *"DIE „a.b“ ist kein RootAdmin"*) t 1 "" ;; *) t 0 "-d vergleicht genau (kein Muster: a.b ≠ axb) ($o)" ;; esac
grep -q '^axb$' "$F"; t $(( $? == 0 )) "-d: ähnliche Namen bleiben"
[ "$(root_func cmd_superuser | grep -c 'ARGS=(admin-sync); sso_cmd || true')" = 2 ]; t $(( $? == 0 )) "nach jeder Änderung Panel/Mastodon-Abgleich (wie bisher)"
# 👑 Besitzerin (owner > superuser): nur im Terminal, genau ein Name, Bestätigung (ohne Terminal nur mit --yes), 0644 root
OF=$CONF_DIR/besitzerin; rm -f "$OF"
o=$(run besitzerin); case "$o" in *"Keine Besitzerin eingetragen"*"rc=0"*) t 1 "" ;; *) t 0 "besitzerin ohne Eintrag: Hinweis ($o)" ;; esac
o=$(run besitzerin Mama < /dev/null); case "$o" in *"DIE Ohne Terminal nur mit --yes"*"rc=1"*) t 1 "" ;; *) t 0 "besitzerin NAME ohne Terminal und ohne --yes → abgebrochen ($o)" ;; esac
[ ! -e "$OF" ]; t $(( $? == 0 )) "abgebrochen → keine Datei"
for bad in '-x' 'a' 'x;reboot' 'a$(id)'; do o=$(run besitzerin "$bad" --yes); case "$o" in *"DIE Ungültiger Benutzername"*"rc=1"*) t 1 "" ;; *) t 0 "besitzerin: ungültiger Name abgelehnt: $bad ($o)" ;; esac; done
o=$(run besitzerin @Mama --yes); case "$o" in *"„Mama“ ist als Besitzerin eingetragen"*"rc=0"*) t 1 "" ;; *) t 0 "besitzerin @Mama --yes ($o)" ;; esac
case "$o" in *SYNC*) t 0 "besitzerin: kein Admin-Abgleich (nur Auftragsrecht)" ;; *) t 1 "" ;; esac
is "$(grep -v '^#' "$OF")" "Mama" "besitzerin: genau ein Name in der Datei"
is "$(stat -c %a "$OF")" "644" "besitzerin: Datei 0644 (Webseite liest, nur root schreibt)"
run besitzerin Papa --yes >/dev/null; is "$(grep -v '^#' "$OF")" "Papa" "besitzerin: neuer Name ersetzt den alten (nie zwei)"
o=$(run list); case "$o" in *"Besitzerin (darf alles, was RootAdmins dürfen): papa"*) t 1 "" ;; *) t 0 "list zeigt die Besitzerin ($o)" ;; esac
o=$(run besitzerin --entfernen --yes); case "$o" in *"ausgetragen"*"rc=0"*) t 1 "" ;; *) t 0 "besitzerin --entfernen --yes ($o)" ;; esac
[ ! -e "$OF" ]; t $(( $? == 0 )) "besitzerin --entfernen: Datei weg"
grep -q "superuser', 'add', arg\]" "$RSRC" && grep -q "superuser', '-d', arg\]" "$RSRC" && ! grep -q "'superuser', 'besitzerin'" "$RSRC"; t $(( $? == 0 )) "Agent ruft nie „superuser besitzerin“ auf (nur add/-d mit geprüftem Namen)"
grep -qF 'rootadmin [@name|add @name|-d @name [--force]|list]' "$RSRC"; t $(( $? == 0 )) "Hilfe nennt add und --force"

# ---- 👑 SuperAdmin im Terminal (Besitzerin 2026-12-19: „2FA bleibt Pflicht – via Terminal frei“): cmd_superadmin → tools/superadmin.php
grep -q '^cmd_superadmin() {' "$BLK" && grep -q '^sa_web() {' "$BLK"; t $(( $? == 0 )) "cmd_superadmin + sa_web im Block gn-superuser"
WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/superadmin.php"
sarun() {   # sarun ARG… → Ausgabe + „rc=N“; sa_web nachgebildet (gibt die Argumente aus, Rückgabe über SA_RC)
    ( set -Eeuo pipefail
      ok() { echo "OK $*"; }; die() { echo "DIE $*"; exit 1; }; warn() { echo "WARN $*"; }; logger() { echo "LOG $*"; }
      chown() { :; }; sso_cmd() { echo "SYNC ${ARGS[*]}"; }
      . "$BLK"
      sa_web() { echo "WEB $*" >&2; [ "$1" = list ] && printf 'anna\taktiv\nbert\tinaktiv\n# Besitzerin: mama (steht über SuperAdmin)\n'; return "${SA_RC:-0}"; }
      ARGS=("$@"); cmd_superadmin ) 2>&1
    echo "rc=$?"
}
o=$(sarun); case "$o" in *"WEB list"*"OK SuperAdmin (Rolle der Webseite):"*"anna  aktiv"*"bert  inaktiv"*"Besitzerin: mama"*"rc=0"*) t 1 "" ;; *) t 0 "superadmin ohne Unterbefehl = list ($o)" ;; esac
o=$(sarun add @Anna); case "$o" in *"WEB add Anna"*"LOG -t ghostnode SuperAdmin vergeben (Terminal): Anna"*"rc=0"*) t 1 "" ;; *) t 0 "superadmin add @Anna → Webseite „add Anna“ ($o)" ;; esac
o=$(sarun -d @bert); case "$o" in *"WEB del bert"*"LOG -t ghostnode SuperAdmin entzogen (Terminal): bert"*"rc=0"*) t 1 "" ;; *) t 0 "superadmin -d @bert → Webseite „del bert“ ($o)" ;; esac
o=$(sarun entziehen bert --yes); case "$o" in *"WEB del bert"*"rc=0"*) t 1 "" ;; *) t 0 "superadmin entziehen bert --yes ($o)" ;; esac
o=$(SA_RC=1 sarun add bert); case "$o" in *"DIE SuperAdmin nicht vergeben (Grund oben)."*"rc=1"*) t 1 "" ;; *) t 0 "Webseite lehnt ab → Fehler, kein Log ($o)" ;; esac
case "$o" in *"LOG "*) t 0 "abgelehnt → kein Log-Eintrag" ;; *) t 1 "" ;; esac
o=$(sarun add); case "$o" in *"DIE Aufruf: ghostnode superadmin add @name"*"rc=1"*) t 1 "" ;; *) t 0 "add ohne Namen ($o)" ;; esac
o=$(sarun -d); case "$o" in *"DIE Aufruf: ghostnode superadmin -d @name"*"rc=1"*) t 1 "" ;; *) t 0 "-d ohne Namen ($o)" ;; esac
for bad in "a" "-dx" ".abc" "--force" "x;reboot" 'a$(id)' "ab/c"; do
    o=$(sarun add "$bad"); case "$o" in *"DIE Ungültiger Benutzername"*"rc=1"*) t 1 "" ;; *) t 0 "superadmin: ungültiger Name abgelehnt: $bad ($o)" ;; esac
    case "$o" in *"WEB "*) t 0 "ungültiger Name erreicht nie die Webseite: $bad" ;; *) t 1 "" ;; esac
done
o=$(sarun foo); case "$o" in *"DIE Aufruf: ghostnode superadmin [list|add @name|-d @name]"*"rc=1"*) t 1 "" ;; *) t 0 "unbekannter Unterbefehl ($o)" ;; esac
rm -f "$WEB_DIR/tools/superadmin.php"; o=$(sarun list); case "$o" in *"DIE tools/superadmin.php fehlt"*"rc=1"*) t 1 "" ;; *) t 0 "Werkzeug fehlt → Hinweis „ghostnode update“ ($o)" ;; esac
rfunc() { awk -v n="$1" 'index($0, n "() {") == 1 { on = 1 } on { print } on && $0 == "}" { on = 0 }' "$RSRC"; }   # wie root_func, aber aus der Datei
f_sa=$(rfunc cmd_superadmin); t $(( ${#f_sa} > 500 )) "cmd_superadmin im Quelltext gefunden"
case "$f_sa" in *otp*|*2fa*|*2FA*|*"read -r"*) t 0 "cmd_superadmin fragt nie nach 2FA/Code (Terminal frei)" ;; *) t 1 "" ;; esac
f_sw=$(rfunc sa_web); case "$f_sw" in *'runuser -u "$APP_USER" -- php "$WEB_DIR/tools/superadmin.php"'*) t 1 "" ;; *) t 0 "sa_web: als Web-Benutzer (nie root-PHP)" ;; esac
grep -q 'superadmin|superadmins) \[ -f "$CONF" \] || die .*want web || die .*cmd_superadmin ;;' "$RSRC"; t $(( $? == 0 )) "Befehl „ghostnode superadmin“ (Alias superadmins) verdrahtet, nur mit Webseite"
grep -q '\[ "$CMD" = superadmin \] || \[ "$CMD" = superadmins \] || die "Unbekannte Option' "$RSRC"; t $(( $? == 0 )) "Optionen: superadmin nimmt @name/-d an"
grep -qF 'superadmin [list|add @name|-d @name]' "$RSRC"; t $(( $? == 0 )) "Hilfe nennt ghostnode superadmin"
grep -qF 'rootadmin superuser superadmin avatare' "$RSRC" && grep -qF 'COMPREPLY=($(compgen -W "list add -d" -- "$cur"))' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung: superadmin + list/add/-d"
grep -q "if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }" "$HERE/../superadmin.php" && grep -qx 'Require all denied' "$HERE/../.htaccess"; t $(( $? == 0 )) "tools/superadmin.php: nur CLI, tools/ per .htaccess gesperrt"

# ---- Agent: superuser_add / superuser_del (Python-Teil mit Testpfaden)
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
AG=$T/ag; mkdir -p "$AG/req" "$AG/res"
cat > "$T/agent_su.py" <<'PYT'
import sys, json, importlib.util, os, base64, time, glob
T, AG = sys.argv[1:3]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')   # S2: Testpfad /x ist kein echtes Root-Script (eigener Test: libexec_trust_root_test.sh)
a.REQ = AG + '/req'; a.RES = AG + '/res'; a.SUPERUSERS = AG + '/superusers'; a.OTP_KEY = AG + '/otp.key'; a.OTP_LAST = AG + '/otp.last'; a.LOG = AG + '/agent.log'
open(a.SUPERUSERS, 'w').write('# Liste\n@besitzerin\nAnna\n'); os.chmod(a.SUPERUSERS, 0o644)
def sa(act, arg):
    r = a.special_action(act, arg)
    return 'NONE' if r is None else ('ERR:' + r[0][-1] if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
for act, arg in [('superuser_add', 'Bert'), ('superuser_add', 'Jürgen_9'), ('superuser_del', 'anna'), ('superuser_del', 'BESITZERIN'),
                 ('superuser_add', 'anna'), ('superuser_add', '--force'), ('superuser_add', '-d'), ('superuser_add', '.x1'), ('superuser_add', 'a b'),
                 ('superuser_add', 'x;reboot'), ('superuser_add', 'a$(id)'), ('superuser_add', ''), ('superuser_add', 'ab'), ('superuser_add', 'a' * 33),
                 ('superuser_del', 'bert'), ('superuser_del', '--force'), ('superuser_del', 'anna --force')]:
    print('SA|' + act + '|' + json.dumps(arg, ensure_ascii=False) + '|' + sa(act, arg))
open(a.SUPERUSERS, 'w').write('anna\n')
print('LAST|' + sa('superuser_del', 'anna'))
open(a.SUPERUSERS, 'w').write('# Liste\n@besitzerin\nAnna\n')
print('SETS', sorted(x for x in a.SUPERUSER_ONLY if x.startswith('superuser')), 'PLAIN', [x for x in ('superuser_add', 'superuser_del') if x in a.PLAIN],
      'ACTRE', all(__import__('re').fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', x) for x in ('superuser_add', 'superuser_del')), 'NONEED', not hasattr(a, 'NEED_OTP'))
a.BACKUP_CONF = AG + '/fehlt'   # Aufbewahrung 14 Tage (Standard)
print('SUONLY', [a.su_only(x, y) for x, y in [('superuser_add', 'Bert'), ('ssh_key_add', 'k'), ('ssh_password', 'off'), ('cloud_add', 'x'), ('cloud_wipe', 'alle'),
      ('pel_local_login', 'an'), ('fw_open', '1/tcp -'), ('cloud_remove', 'box zugang'), ('fw_pelican', 'an'), ('mail_server', 'an'), ('backup_plan', 'tage=5'), ('backup_plan', 'tage=5 zeit=01:00')]],
      [a.su_only(x, y) for x, y in [('update', ''), ('cloud_remove', 'box'), ('fw_pelican', 'aus'), ('mail_server', 'aus'), ('backup_plan', 'tage=14'), ('backup_plan', 'tage=30'), ('backup_plan', 'zeit=01:00'), ('fw_close', '1/tcp -'), ('restart:nginx', '')]])
calls = []
def fake_sh(cmd, t=20, inp=None): calls.append(cmd); return (1 if 'exit 1' in ' '.join(cmd) else 0), 'ok'
a.sh = fake_sh
n = [0]
def req(rid, act, arg, by='besitzerin', otp=None):
    d = {'id': rid, 'action': act, 'arg': arg, 'by': by, 'ts': int(time.time())}
    if otp is not None: d['otp'] = otp
    f = a.REQ + '/' + rid + '.json'; json.dump(d, open(f, 'w')); n[0] += 1; os.utime(f, (time.time() + n[0], time.time() + n[0]))
def results(): return {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
def run(): calls.clear(); a.requests(); return results()
# 1) ohne eingerichteten Server-Code: RootAdmin frei (auch RootAdmin-Aufträge), normale Admins gar nicht
req('a' * 16, 'superuser_add', 'Bert'); req('b' * 16, 'update', ''); req('c' * 16, 'update', '', by='mallory'); req('d' * 16, 'superuser_add', 'Carl', by='mallory')
r = run()
print('NOKEY', [r[k * 16]['state'] for k in 'abcd'], 'agent-2fa' in r['c' * 16]['out'], 'nur RootAdmins' in r['d' * 16]['out'], [' '.join(c[4:]) for c in calls])
print('LOGLEAK', calls[0][:4] == ['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-superuser_add'] and calls[0][4:] == ['bash', '/x', 'superuser', 'add', 'Bert'])
# 2) mit Schlüssel: RootAdmin weiter ohne Code; normale Admins nur mit gültigem Code und nie RootAdmin-Aufträge
fd = os.open(a.OTP_KEY, os.O_WRONLY | os.O_CREAT, 0o600); os.write(fd, b'JBSWY3DPEHPK3PXP'); os.close(fd)
sec = base64.b32decode('JBSWY3DPEHPK3PXP'); step = [int(time.time()) // 30 - 6]
def code(): step[0] += 1; return a.otp_code(sec, step[0])
wrong = lambda: '000000' if a.otp_code(sec, step[0] + 1) != '000000' else '111111'
req('e' * 16, 'superuser_del', 'anna')                                 # RootAdmin, ohne Code → ok
req('f' * 16, 'check', '', by='mallory')                               # Admin ohne Code → abgelehnt
req('0' * 16, 'check', '', by='mallory', otp=wrong())                  # Admin falscher Code → abgelehnt
req('1' * 16, 'update', '', by='mallory', otp=code())                  # Admin gültiger Code → ok
req('2' * 16, 'superuser_add', 'Carl', by='mallory', otp=code())       # RootAdmin-Auftrag mit Code → abgelehnt
req('3' * 16, 'ssh_key_add', 'ssh-ed25519 AAAA x', by='mallory', otp=code())
req('4' * 16, 'cloud_remove', 'box zugang', by='mallory', otp=code())
req('5' * 16, 'backup_plan', 'tage=5', by='mallory', otp=code())
req('6' * 16, 'backup_plan', 'tage=30', by='mallory', otp=code())     # längere Aufbewahrung → ok
req('7' * 16, 'superuser_add', 'x;reboot')                             # RootAdmin, ungültiger Name → nur Fehlermeldung
r = run()
print('KEY', [r[k * 16]['state'] for k in 'ef01234567'], [' '.join(c[4:]) for c in calls if c[4] == 'bash'])
PYT
python3 "$T/agent_su.py" "$T" "$AG" > "$T/agent_su.log" 2>&1
sa() { grep -F "SA|$1|$2|" "$T/agent_su.log" | cut -d'|' -f4; }
is "$(sa superuser_add '"Bert"')" "/x superuser add Bert t=600" "Agent: superuser_add → ghostnode rootadmin add NAME $(head -c 300 "$T/agent_su.log")"
is "$(sa superuser_add '"Jürgen_9"')" "/x superuser add Jürgen_9 t=600" "Agent: Umlaute wie auf der Webseite"
is "$(sa superuser_del '"anna"')/$(sa superuser_del '"BESITZERIN"')" "/x superuser -d anna t=600//x superuser -d BESITZERIN t=600" "Agent: superuser_del → ghostnode rootadmin -d NAME (nie --force)"
is "$(sa superuser_add '"anna"')" "ERR:Ist schon RootAdmin" "Agent: schon RootAdmin → abgelehnt"
is "$(sa superuser_del '"bert"')" "ERR:Ist kein RootAdmin" "Agent: nur eingetragene entfernen"
is "$(grep -c '^SA|.*|ERR:Ungültiger Benutzername$' "$T/agent_su.log")" "11" "Agent: ungültige Namen (Optionen, Leerzeichen, Shell-Zeichen, Länge) abgelehnt"
is "$(sed -n 's/^LAST|//p' "$T/agent_su.log")" "ERR:Der letzte RootAdmin wird nie aus der Zentrale entfernt (nur im Terminal mit --force)" "Agent: letzter RootAdmin nie aus der Zentrale"
grep -q "^SETS \['superuser_add', 'superuser_del'\] PLAIN \[\] ACTRE True NONEED True$" "$T/agent_su.log"; t $(( $? == 0 )) "Agent: beide Aufträge nur RootAdmins (SUPERUSER_ONLY), nie PLAIN, Name passt ins Muster; kein NEED_OTP mehr $(grep '^SETS' "$T/agent_su.log")"
grep -q "^SUONLY \[True, True, True, True, True, True, True, True, True, True, True, True\] \[False, False, False, False, False, False, False, False, False\]$" "$T/agent_su.log"
t $(( $? == 0 )) "Agent: nur RootAdmins – Zugänge, RootAdmin, Ports öffnen, Zugang löschen, kürzere Aufbewahrung; sonst nicht $(grep '^SUONLY' "$T/agent_su.log")"
grep -q "^NOKEY \['ok', 'ok', 'abgelehnt', 'abgelehnt'\] True True \['bash /x superuser add Bert', 'bash /x update --yes'\]$" "$T/agent_su.log"
t $(( $? == 0 )) "Agent ohne Schlüssel: RootAdmin ohne Code (auch superuser_add), normale Admins abgelehnt (Hinweis agent-2fa / nur RootAdmins) $(grep '^NOKEY' "$T/agent_su.log")"
grep -q "^LOGLEAK True$" "$T/agent_su.log"; t $(( $? == 0 )) "Agent: Aufruf über ghostnode-run, Argumente einzeln"
grep -q "^KEY \['ok', 'abgelehnt', 'abgelehnt', 'ok', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'abgelehnt', 'ok', 'Fehler'\] \['bash /x superuser -d anna', 'bash /x update --yes', 'bash /x backup einstellen --tage=30'\]$" "$T/agent_su.log"
t $(( $? == 0 )) "Agent mit Schlüssel: RootAdmin ohne Code; Admin ohne/falscher Code abgelehnt, gültiger Code ok; RootAdmin-Aufträge auch mit Code abgelehnt $(grep '^KEY' "$T/agent_su.log")"
root_grep -q "if act in ('superuser_add', 'superuser_del'): return su_action(act, arg)" && root_grep -q "ok, why = admin_ok(act, arg, otp)"; t $(( $? == 0 )) "Agent: eigener Abschnitt + Prüfung für normale Admins eingebunden"

echo "superuser_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
