#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für den Block „gn-uikatalog“ in server/ghostnode-root.sh (Windows-App „GhostNode Admin“):
#   ghostnode ui-katalog  – gültiges JSON, jeder Eintrag führt zu einem vorhandenen Weg in der Befehls-Verteilung, keine internen Befehle
#   ghostnode ui-status   – gültiges JSON mit Platzhaltern (proc, systemctl, Backups, Neustart, setup.conf, php)
#   ghostnode logs        – nur verwaltete Dienste, Zeilen begrenzt, Geheimnisse geschwärzt, keine Einschleusung
# Nur Attrappen im PATH, nichts unter /etc oder /var wird angefasst. Aufruf: bash tools/tests/uikatalog_root_test.sh < /dev/null
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qF -- "$2" "$1" && t 1 "$3" || { t 0 "$3 (fehlt: „$2“)"; }; }
hasnt() { if grep -qF -- "$2" "$1"; then t 0 "$3 (unerwartet: „$2“)"; else t 1 "$3"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
grep -q '^# >>> gn-uikatalog' "$RSRC" && grep -q '^# <<< gn-uikatalog' "$RSRC"; t $(( $? == 0 )) "Block gn-uikatalog vorhanden"

# ---- Block laden (mit den Helfern, die er aus dem Script braucht)
die() { echo "✖ $*" >&2; exit 1; }
ok() { echo "  ✔ $*"; }
SCRIPT_VERSION=1; CONF="$T/etc/setup.conf"; APP_USER=ghostnode; WA_CONF="$T/etc/waechter.conf"
VER_TOOLS=(mastodon mailcow pelican-panel)
eval "$(sed -n '/^SA_SOURCES=(/,/^)/p' "$RSRC")"
eval "$(sed -n '/^sa_source_ids() {/p' "$RSRC")"
eval "$(sed -n '/^# >>> gn-uikatalog/,/^# <<< gn-uikatalog/p' "$RSRC")"
declare -F ui_katalog >/dev/null && declare -F ui_status >/dev/null && declare -F ui_logs >/dev/null; t $(( $? == 0 )) "Funktionen geladen"

# ---- ui-katalog: gültiges JSON + Aufbau
( ui_katalog ) > "$T/kat.json" 2> "$T/kat.err"; t $(( $? == 0 )) "ui-katalog läuft"
python3 -m json.tool "$T/kat.json" > /dev/null 2>&1; t $(( $? == 0 )) "ui-katalog: gültiges JSON"
python3 -I - "$T/kat.json" > "$T/kat.check" 2>&1 <<'PY'
import json, re, sys
d = json.load(open(sys.argv[1], encoding='utf-8'))
err = []
if d.get('v') != 1: err.append('v != 1')
if not isinstance(d.get('script'), dict) or 'version' not in d['script']: err.append('script.version fehlt')
gr = [g['id'] for g in d['gruppen']]
if len(gr) != len(set(gr)): err.append('Gruppen doppelt')
ids = set()
TYPES = {'domain', 'ip4', 'ip6', 'name', 'enum', 'int', 'text', 'unit'}
FLAGS = ('gefahr', 'superuser', 'geheim', 'terminal', 'lang', 'nur_lesen')
used_groups = set()
for e in d['befehle']:
    i = e.get('id', '?')
    if i in ids: err.append('id doppelt: ' + i)
    ids.add(i)
    if e['gruppe'] not in gr: err.append(i + ': unbekannte Gruppe')
    used_groups.add(e['gruppe'])
    for k in ('titel', 'beschreibung'):
        if not isinstance(e.get(k), str) or not e[k].strip(): err.append(i + ': ' + k + ' fehlt')
    for f in FLAGS:
        if not isinstance(e.get(f), bool): err.append(i + ': Flag ' + f + ' fehlt')
    if e['geheim'] and not e['terminal']: err.append(i + ': geheim ohne terminal')
    if e['gefahr'] and not re.fullmatch(r'[A-Z0-9-]{2,20}', e.get('bestaetigung', '')): err.append(i + ': Bestätigungswort fehlt')
    if e['gefahr'] and e['nur_lesen']: err.append(i + ': gefahr + nur_lesen')
    argv = e['argv']
    if not argv or '{' in argv[0]: err.append(i + ': argv[0] muss ein fester Befehl sein')
    names = [p['name'] for p in e['params']]
    if len(names) != len(set(names)): err.append(i + ': Parameter doppelt')
    refs = set(re.findall(r'\{([a-z_]+)\}', ' '.join(argv)))
    if refs != set(names): err.append(i + ': Parameter und argv passen nicht (%s / %s)' % (sorted(refs), sorted(names)))
    for w in argv:
        if len(re.findall(r'\{', w)) > 1: err.append(i + ': mehr als ein Platzhalter in einem Wort')
        if re.search(r'[\s\'"`$;|&<>\\]', w.replace('{', '').replace('}', '')): err.append(i + ': unsicheres Zeichen im argv-Wort ' + w)
    for p in e['params']:
        if p['typ'] not in TYPES: err.append(i + ': Typ ' + p['typ'])
        if not isinstance(p.get('pflicht'), bool): err.append(i + ': pflicht fehlt')
        if p['typ'] == 'enum' and (not p.get('werte') or any(not re.fullmatch(r'[A-Za-z0-9._-]{1,40}', v) for v in p['werte'])): err.append(i + ': enum-Werte')
        if p['typ'] == 'int' and not (isinstance(p.get('min'), int) and isinstance(p.get('max'), int) and p['min'] <= p['max']): err.append(i + ': int-Grenzen')
        if p['typ'] in ('text', 'name', 'unit'):
            m = p.get('muster', '')
            if not (m.startswith('^') and m.endswith('$')): err.append(i + ': Muster nicht verankert')
            try: re.compile(m)
            except re.error as x: err.append(i + ': Muster ungültig ' + str(x))
            for bad in ('a\nb', 'x\x00', '$(id)', '`id`', '\x1b[31m') + (() if p['name'] in ('wert', 'alt', 'neu') else ('a;b',)):
                try:
                    if re.fullmatch(m, bad): err.append(i + ': Muster lässt ' + repr(bad) + ' zu')
                except re.error: pass
for g in gr:
    if g not in used_groups: err.append('Gruppe ohne Befehl: ' + g)
print('\n'.join(err) if err else 'OK')
print('ANZAHL', len(d['befehle']))
PY
has "$T/kat.check" "OK" "ui-katalog: Aufbau (Gruppen, ids, Flags, Parameter, Muster)"
[ "$(head -1 "$T/kat.check")" = OK ] || sed -n '1,20p' "$T/kat.check"
N=$(sed -n 's/^ANZAHL //p' "$T/kat.check"); [ "${N:-0}" -ge 120 ]; t $(( $? == 0 )) "ui-katalog: umfassend (${N:-0} Einträge ≥ 120)"

# ---- jeder Eintrag führt zu einem vorhandenen Weg in der Befehls-Verteilung (keine erfundenen Befehle)
python3 -I - "$T/kat.json" "$RSRC" "$HERE/../login.php" "$HERE/../../server/ghostnode-root.sh" > "$T/disp.check" 2>&1 <<'PY'
import json, re, sys
d = json.load(open(sys.argv[1], encoding='utf-8'))
src = open(sys.argv[2], encoding='utf-8').read()
login = open(sys.argv[3], encoding='utf-8').read()
lines = open(sys.argv[4], encoding='utf-8').read().split('\n')   # Verteilung steht im Einstieg (Module enthalten nur Funktionen)
# Haupt-Verteilung: vom „case "$CMD" in“ nach ver_overrides_load bis zum letzten esac, plus die frühen Einzeiler (Wächter, UI)
start = max(i for i, l in enumerate(lines) if l.startswith('ver_overrides_load') and not l.startswith('ver_overrides_load()'))   # Aufruf vor der Verteilung
main = lines[start + 1:]
early = [l for l in lines if l.startswith('case "$CMD" in ') and ('cmd_waechter' in l or 'cmd_ui' in l)]
def labels_of(line):
    m = re.match(r'\s*(?:case "\$CMD" in )?([A-Za-z0-9|_.\'@-]+)\)', line)
    return m.group(1).split('|') if m else []
top = {}
for l in main + early:
    labs = labels_of(l)
    if labs and l.startswith(('    ', 'case')):
        for lab in labs: top.setdefault(lab, l)
def body(fn):
    m = re.search(r'^' + re.escape(fn) + r'\(\) \{.*?^\}', src, re.S | re.M)
    return m.group(0) if m else ''
def case_label(text, w):   # Bash: „w)“ / „|w|“ / [ "$x" = w ];  PHP (tools/login.php): case 'w':
    q = re.escape(w)
    return re.search(r'(^|[\s(|])' + q + r'(\||\))|= "?' + q + r'"? \]|case \'' + q + r'\':', text, re.M) is not None
err = []
for e in d['befehle']:
    a = e['argv']; c = a[0]
    if c not in top: err.append(e['id'] + ': „' + c + '“ fehlt in der Verteilung'); continue
    line = top[c]
    fns = re.findall(r'\b(cmd_[a-z0-9_]+|[a-z]+_cmd)\b', line)
    handler = ''.join(body(f) for f in fns) + '\n' + line
    if c == 'login': handler += login
    # bei inline behandelten Befehlen (backup) die Zeilen bis zum nächsten Hauptbefehl dazunehmen
    i0 = main.index(line) if line in main else -1
    if i0 >= 0:
        for l in main[i0 + 1:i0 + 12]:
            if re.match(r'    [a-z]', l): break
            handler += '\n' + l
    for k, w in enumerate(a[1:], start=1):
        if '{' in w: continue
        if w.startswith('-'):
            opt = w.split('=')[0]
            if opt not in src: err.append(e['id'] + ': Option ' + opt + ' unbekannt')
            continue
        scope = handler if k == 1 else src
        if not case_label(scope, w): err.append(e['id'] + ': Unterbefehl „' + w + '“ nicht in der Verteilung')
print('\n'.join(err) if err else 'OK')
PY
has "$T/disp.check" "OK" "ui-katalog: jeder Eintrag hat einen Weg in der Verteilung"
[ "$(head -1 "$T/disp.check")" = OK ] || sed -n '1,20p' "$T/disp.check"

# ---- keine internen/Agent-Befehle, keine Einrichtung/Umzug, keine 18+-Inhaltsabrufe
python3 -I - "$T/kat.json" > "$T/int.check" 2>&1 <<'PY'
import json, sys
d = json.load(open(sys.argv[1], encoding='utf-8'))
BAD = [['firewall', 'tick'], ['mail', 'sync'], ['speicher', 'json'], ['speicher', 'waechter'], ['avatare', 'auto'], ['bann', 'auto'],
       ['mastodon', 'auto'], ['mastodon', 'konto'], ['pelican', 'grenzen', 'auto'], ['versionen', 'pruefen'], ['install'], ['migrate'], ['cli'],
       ['script'], ['ui-katalog'], ['ui-status'], ['socialapi', 'reddit'], ['socialapi', 'redgifs', 'suche'], ['socialapi', 'fxtwitter', 'konto'],
       ['socialapi', 'pixiv', 'zugang'], ['help']]
err = []
for e in d['befehle']:
    a = e['argv']
    for b in BAD:
        if a[:len(b)] == b: err.append(e['id'] + ': intern/ausgeschlossen ' + ' '.join(b))
    if '--nsfw' in a or '--yes' in a or '--ja' in a or '--unsigned' in a: err.append(e['id'] + ': verbotene Option')
    for p in e['params']:
        if p['typ'] == 'enum' and p['name'] == 'wert' and a[:1] == ['pelican'] and 'auto' in p['werte']: err.append(e['id'] + ': auto')
print('\n'.join(err) if err else 'OK')
PY
has "$T/int.check" "OK" "ui-katalog: keine internen Befehle, kein --yes/--nsfw/--unsigned"
[ "$(head -1 "$T/int.check")" = OK ] || sed -n '1,10p' "$T/int.check"

# ---- Flags an den heiklen Stellen
flag() {   # flag ID FLAG → true|false
    python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); e=[x for x in d["befehle"] if x["id"]==sys.argv[2]]; print(str(e[0][sys.argv[3]]).lower() if e else "fehlt")' "$T/kat.json" "$1" "$2"
}
for id in secrets bungie agent-2fa-neu instagram-zugang socialapi-zugang waechter-kanal waechter-einrichten zugang-zeigen login-passwort mcp-token-neu admin-geraet-neu olddb sylvan-zugang cloud-neu-s3; do
    [ "$(flag "$id" geheim)" = true ]; t $(( $? == 0 )) "geheim (nur im Terminal): $id"
done
for id in versionen-update cloud-einrichten cloud-entfernen sshkey-lock mailcow-umschalten mastodon-remove-daten freigabe-geraet-add speicher-bereich waechter-entfernen dns-dnssec-aus; do
    [ "$(flag "$id" terminal)" = true ]; t $(( $? == 0 )) "terminal (fragt selbst nach): $id"
done
for id in sshkey-add sshkey-remove sshkey-lock superuser-add superuser-del firewall-auf dns-eintrag-add dns-eintrag-del dns-eintrag-aendern dns-domain-add dns-domain-remove dns-dnssec-an dns-extern-add speicher-bereich cloud-entfernen-zugang mail-an; do
    [ "$(flag "$id" superuser)" = true ]; t $(( $? == 0 )) "superuser (wie SUPERUSER_ONLY): $id"
done
for id in firewall-zu sshkey-remove superuser-del dns-eintrag-del mastodon-remove pelican-remove mail-an; do
    [ "$(flag "$id" gefahr)" = true ]; t $(( $? == 0 )) "gefahr: $id"
done
[ "$(flag check nur_lesen)" = true ] && [ "$(flag logs nur_lesen)" = true ] && [ "$(flag update lang)" = true ]; t $(( $? == 0 )) "nur_lesen/lang gesetzt"

# ---- ui-status mit Platzhaltern
mkdir -p "$T/bin" "$T/proc" "$T/bk" "$T/etc" "$T/web/inc/core"
echo '123456.78 999.0' > "$T/proc/uptime"; echo '0.50 0.40 0.30 1/200 999' > "$T/proc/loadavg"
printf 'MemTotal:       4000000 kB\nMemAvailable:   1000000 kB\nSwapTotal:      0 kB\nSwapFree:       0 kB\n' > "$T/proc/meminfo"
: > "$T/bk/ghostnode-2026-12-01_0317.tar.age"; touch -d '2026-12-01 03:17' "$T/bk/ghostnode-2026-12-01_0317.tar.age"
printf 'x%.0s' {1..50} > "$T/bk/ghostnode-2026-12-05_0317.tar.age"; touch -d '2026-12-05 03:17' "$T/bk/ghostnode-2026-12-05_0317.tar.age"
: > "$T/reboot"; printf 'linux-image-6.1\n' > "$T/reboot.pkgs"
printf "ROLE='alles'\nDOMAIN='example.org'\nWEB_DIR='%s'\nAUTO_UPDATE='1'\n" "$T/web" > "$CONF"
: > "$T/web/inc/core/common.php"
cat > "$T/bin/systemctl" <<'MOCK'
#!/bin/bash
echo "systemctl $*" >> "$MOCK_T/sys.log"
[ "$1" = show ] || exit 0
for a in "$@"; do
  case "$a" in
    nginx.service) printf 'Id=nginx.service\nLoadState=loaded\nActiveState=active\nSubState=running\n\n' ;;
    ghostnode-bot.service) printf 'Id=ghostnode-bot.service\nLoadState=loaded\nActiveState=failed\nSubState=failed\n\n' ;;
    ghostnode-waechter.timer) printf 'Id=ghostnode-waechter.timer\nLoadState=loaded\nActiveState=active\nSubState=waiting\n\n' ;;
    *.service|*.timer) printf 'Id=%s\nLoadState=not-found\nActiveState=inactive\nSubState=dead\n\n' "$a" ;;
  esac
done
MOCK
printf '#!/bin/bash\nwhile [ "$1" != -- ]; do shift; done; shift; exec "$@"\n' > "$T/bin/runuser"
printf '#!/bin/bash\nshift; exec "$@"\n' > "$T/bin/timeout"
printf '#!/bin/bash\necho "php $*" | head -c 60 >> "$MOCK_T/php.log"; echo; [ -n "${PHP_OUT:-}" ] && printf %%s "$PHP_OUT"; exit 0\n' > "$T/bin/php"
cat > "$T/bin/journalctl" <<'MOCK'
#!/bin/bash
{ printf 'journalctl'; for a in "$@"; do printf ' %q' "$a"; done; echo; } >> "$MOCK_T/jr.log"
echo "2026-12-06T10:00:00+0100 vm nginx[1]: gestartet"
echo "2026-12-06T10:00:01+0100 vm app[2]: login password=GeheimesPasswort123 token: tok_GeheimerToken456 ok"
echo "2026-12-06T10:00:02+0100 vm app[2]: Authorization: Bearer GeheimerBearer789"
MOCK
chmod 755 "$T/bin/"*
export MOCK_T=$T
st() { PATH="$T/bin:$PATH" GN_UI_PROC="$T/proc" GN_UI_BACKUP_DIR="$T/bk" GN_UI_REBOOT_FILE="$T/reboot" GN_UI_HOSTNAME=testhost PHP_OUT=${PHP_OUT:-} bash -c "$(declare -f ui_status ui_units ui_web_flags ui_script_info die ok); $(declare -p UI_UNITS CONF APP_USER WA_CONF SCRIPT_VERSION); ui_status"; }
PHP_OUT='{"panik":true,"wartung":false}' st > "$T/st.json" 2> "$T/st.err"; t $(( $? == 0 )) "ui-status läuft"
python3 -m json.tool "$T/st.json" > /dev/null 2>&1; t $(( $? == 0 )) "ui-status: gültiges JSON"
python3 -I - "$T/st.json" > "$T/st.check" 2>&1 <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
want = {'v': 1, 'rechner': 'testhost', 'laufzeit_s': 123456, 'last': [0.5, 0.4, 0.3], 'neustart_noetig': True, 'neustart_pakete': ['linux-image-6.1'],
        'rolle': 'alles', 'domain': 'example.org', 'auto_update': True, 'eingerichtet': True, 'panik': True, 'wartung': False, 'waechter': False}
err = ['%s: %r != %r' % (k, d.get(k), v) for k, v in want.items() if d.get(k) != v]
if d['ram'] != {'gesamt': 4096000000, 'frei': 1024000000, 'swap_gesamt': 0, 'swap_frei': 0}: err.append('ram %r' % d['ram'])
names = {x['name']: x['zustand'] for x in d['dienste']}
if names != {'nginx': 'active', 'ghostnode-bot': 'failed', 'ghostnode-waechter.timer': 'active'}: err.append('dienste %r' % names)
b = d['backup']
if b['anzahl'] != 2 or b['letztes']['datei'] != 'ghostnode-2026-12-05_0317.tar.age' or b['letztes']['groesse'] != 50: err.append('backup %r' % b)
if not d['script']['version']: err.append('script')
if not any(p['name'] == 'System' for p in d['platten']): err.append('platten')
print('\n'.join(err) if err else 'OK')
PY
has "$T/st.check" "OK" "ui-status: Werte aus den Platzhaltern"
[ "$(head -1 "$T/st.check")" = OK ] || cat "$T/st.check"
hasnt "$T/sys.log" "restart" "ui-status: ändert keine Dienste"
grep -q 'runuser\|php' "$T/php.log" 2>/dev/null; t $(( $? == 0 )) "ui-status: Panik/Wartung über php (als Web-Benutzer)"
# ohne setup.conf (Zweitserver mit Wächter): trotzdem gültig, Panik/Wartung null
mv "$CONF" "$CONF.weg"; : > "$WA_CONF"
PHP_OUT='{"panik":true}' st > "$T/st2.json" 2>&1; t $(( $? == 0 )) "ui-status ohne Installation läuft"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["eingerichtet"] is False and d["panik"] is None and d["rolle"] is None and d["waechter"] is True else 1)' "$T/st2.json"; t $(( $? == 0 )) "ui-status ohne Installation: eingerichtet=false, Panik null, Wächter erkannt"
mv "$CONF.weg" "$CONF"
# kaputte php-Antwort → null statt Fehler
PHP_OUT='<b>Fatal</b>' st > "$T/st3.json" 2>&1; python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["panik"] is None and d["wartung"] is None else 1)' "$T/st3.json"; t $(( $? == 0 )) "ui-status: kaputte php-Antwort → null"

# ---- logs
lg() { PATH="$T/bin:$PATH" bash -c "$(declare -f ui_logs ui_units die ok); $(declare -p UI_UNITS); ui_logs \"\$@\"" _ "$@"; }
: > "$T/jr.log"
lg nginx --zeilen=5 > "$T/lg.out" 2>&1; t $(( $? == 0 )) "logs nginx läuft"
has "$T/jr.log" "journalctl -u nginx.service -n 5 --no-pager -o short-iso" "logs: journalctl nur mit -u DIENST -n N"
has "$T/lg.out" "gestartet" "logs: Zeilen kommen an"
hasnt "$T/lg.out" "GeheimesPasswort123" "logs: Passwort geschwärzt"
hasnt "$T/lg.out" "tok_GeheimerToken456" "logs: Token geschwärzt"
hasnt "$T/lg.out" "GeheimerBearer789" "logs: Bearer geschwärzt"
lg ghostnode-waechter.timer > /dev/null 2>&1; t $(( $? == 0 )) "logs: Timer erlaubt"
: > "$T/jr.log"
for bad in sshd 'nginx;id' '$(id)' '../../etc/passwd' 'nginx.service --since=1' $'nginx\nid' '-nginx' 'NGINX'; do
    lg "$bad" > /dev/null 2>&1; t $(( $? != 0 )) "logs: abgelehnt: $(printf %q "$bad")"
done
lg nginx --zeilen=0 > /dev/null 2>&1; t $(( $? != 0 )) "logs: --zeilen=0 abgelehnt"
lg nginx --zeilen=2001 > /dev/null 2>&1; t $(( $? != 0 )) "logs: --zeilen=2001 abgelehnt"
lg nginx --zeilen='5;id' > /dev/null 2>&1; t $(( $? != 0 )) "logs: --zeilen mit Sonderzeichen abgelehnt"
lg nginx ghostnode-bot > /dev/null 2>&1; t $(( $? != 0 )) "logs: nur ein Dienst"
[ ! -s "$T/jr.log" ]; t $(( $? == 0 )) "logs: bei Ablehnung kein journalctl-Aufruf"
lg > "$T/lg2.out" 2>&1; has "$T/lg2.out" "nginx" "logs ohne Dienst: Liste der verwalteten Dienste"

# ---- Einbindung ins Script
grep -q '^case "\$CMD" in ui-katalog|ui-status|logs|protokolle) rc=0; cmd_ui' "$RSRC"; t $(( $? == 0 )) "Verteilung: eigener Einzeiler"
n_ui=$(grep -n 'cmd_ui || rc' "$RSRC" | cut -d: -f1); n_lc=$(grep -n '^load_conf$' "$RSRC" | cut -d: -f1)
[ -n "$n_ui" ] && [ -n "$n_lc" ] && [ "$n_ui" -lt "$n_lc" ]; t $(( $? == 0 )) "Verteilung vor load_conf (legt nichts an, läuft auf dem Zweitserver)"
grep -q 'case "\$CMD" in ui-katalog|ui-status|logs|protokolle) continue' "$RSRC"; t $(( $? == 0 )) "Optionen (--zeilen=) werden durchgereicht"
grep -q '  logs \[DIENST\] \[--zeilen=N\]' "$RSRC" && grep -q '  ui-status | ui-katalog' "$RSRC"; t $(( $? == 0 )) "Hilfe nennt logs, ui-status, ui-katalog"
grep -q ' logs ui-status ui-katalog musik-login ' "$RSRC"; t $(( $? == 0 )) "Tab-Vervollständigung"

echo; [ "$FAILN" = 0 ] && echo "uikatalog_root_test: $PASS ok, 0 Fehler" || { echo "uikatalog_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
