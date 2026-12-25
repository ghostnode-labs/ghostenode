#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2015   # Variablen werden von eval-geladenen Funktionen gelesen; t-Kurzform
# Tests für „ghostnode admindl“ (Modul 87 + server/libexec/ghostnode-admindl.py) – nur Attrappen in einem Wegwerf-Ordner: eine eigene
# GitHub-Attrappe (HTTPS auf 127.0.0.1, Downloads über den zweiten Namen „localhost“), echtes curl, nie github.com, nie ein echter Schlüssel.
# Geprüft: Prüfsummen (GitHub + SHA256SUMS), Größen-/Platzgrenze, fremde Namen, Weiterleitungen, Abbruch mitten im Laden, Schlüssel nie sichtbar,
# alter Stand bleibt, Befehle und Zeitplan. Aufruf: bash tools/tests/admindl_root_test.sh < /dev/null
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/87-admindl.sh"; PY="$REPO/server/libexec/ghostnode-admindl.py"
command -v openssl >/dev/null && command -v python3 >/dev/null && command -v curl >/dev/null || { echo "-- openssl/python3/curl fehlen – übersprungen"; exit 0; }
T=$(mktemp -d); SRV=""
ende() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null; rm -rf "${T:?}"; }
trap ende EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
yes_if() { if "$@"; then echo 1; else echo 0; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 87)"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck Modul 87 $(head -c 400 "$T/sc")"; fi
PYTHONDONTWRITEBYTECODE=1 python3 -I -c "import ast,sys; ast.parse(open(sys.argv[1]).read())" "$PY"; t $(( $? == 0 )) "Python-Programm ist gültig"

openssl req -x509 -newkey rsa:2048 -nodes -days 2 -keyout "$T/key.pem" -out "$T/cert.pem" -subj /CN=attrappe -addext "subjectAltName=IP:127.0.0.1,DNS:localhost" >/dev/null 2>&1
t $(( $? == 0 )) "Wegwerf-Zertifikat"
mkdir -p "$T/mock"
cat > "$T/mock/github.py" <<'PYEOF'
import hashlib, http.server, json, ssl, sys, threading, os
T = sys.argv[1]

def state():
    with open(os.path.join(T, 'state.json')) as f:
        return json.load(f)

def body(content):
    return content.encode() if isinstance(content, str) else content

class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def send(self, code, data=b'', headers=()):
        self.send_response(code)
        for k, v in headers:
            self.send_header(k, v)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        with open(os.path.join(T, 'requests.log'), 'a') as f:
            f.write('%s %s auth=%d\n' % (self.server.name, self.path, 1 if self.headers.get('Authorization') else 0))
        s = state()
        assets, rels, n = {}, [], 0
        for r in s['releases']:
            out = []
            for a in r['assets']:
                n += 1
                aid = 1000 + n
                data = body(a['data'])
                item = {'id': aid, 'name': a['name'], 'size': a.get('size', len(data)), 'digest': a.get('digest', 'sha256:' + hashlib.sha256(data).hexdigest())}
                if a.get('nodigest'):
                    item['digest'] = None
                out.append(item)
                assets[aid] = (data, a)
            rels.append({'tag_name': r['tag'], 'draft': r.get('draft', False), 'prerelease': r.get('pre', False), 'published_at': '2026-12-05T10:00:00Z', 'assets': out})
        p = self.path
        if self.server.name == 'api':
            if self.headers.get('Authorization') != 'Bearer ' + s['token']:
                return self.send(401, b'{"message":"Bad credentials"}')
            if p.startswith('/repos/ghostnode-labs/admintools/releases?'):
                page = int(p.split('page=')[-1])
                return self.send(s.get('list_code', 200), json.dumps(rels if page == 1 else []).encode(), s.get('list_headers', []))
            aid = int(p.rsplit('/', 1)[-1])
            data, a = assets[aid]
            return self.send(302, b'', [('Location', a.get('location') or 'https://localhost:%s/dl/%d?sig=GEHEIMESIGNATUR' % (s['dlport'], aid))])
        aid = int(p.split('/dl/')[1].split('?')[0])
        data, a = assets[aid]
        if a.get('abort'):
            self.send_response(200)
            self.send_header('Content-Length', str(len(data)))
            self.end_headers()
            self.wfile.write(data[:len(data) // 2])
            self.wfile.flush()
            self.close_connection = True
            return
        if a.get('nolength'):
            self.send_response(200)
            self.send_header('Connection', 'close')
            self.end_headers()
            self.wfile.write(data)
            self.close_connection = True
            return
        self.send(200, data)

ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
ctx.load_cert_chain(os.path.join(T, 'cert.pem'), os.path.join(T, 'key.pem'))
servers = []
for name in ('api', 'dl'):
    srv = http.server.ThreadingHTTPServer(('127.0.0.1', 0), H)
    srv.name = name
    srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
    servers.append(srv)
with open(os.path.join(T, 'ports.tmp'), 'w') as f:
    f.write('%d %d' % (servers[0].server_port, servers[1].server_port))
os.rename(os.path.join(T, 'ports.tmp'), os.path.join(T, 'ports'))
threading.Thread(target=servers[1].serve_forever, daemon=True).start()
servers[0].serve_forever()
PYEOF
python3 -I "$T/mock/github.py" "$T" > "$T/mock.log" 2>&1 & SRV=$!
for _ in $(seq 100); do [ -f "$T/ports" ] && break; sleep 0.1; done
read -r API_PORT DL_PORT < "$T/ports"
t "$(yes_if test -n "$DL_PORT")" "GitHub-Attrappe läuft"

TOKEN="github_pat_11GNTESTTOKEN0000000000_$(printf 'x%.0s' $(seq 1 40))"
# Zustand der Attrappe: kleine Python-Hilfe (Ausdruck verändert „s“)
mk() { python3 -I - "$T/state.json" "$TOKEN" "$DL_PORT" "$1" <<'PYEOF'
import hashlib, json, sys
path, token, dl, code = sys.argv[1:5]
def a(name, data, **kw):
    return dict(name=name, data=data, **kw)
def sums(assets):
    return a('SHA256SUMS.txt', ''.join('%s  %s\n' % (hashlib.sha256(x['data'].encode()).hexdigest(), x['name']) for x in assets))
def win(v, **kw):
    f = [a('GhostNode-Admin-Windows-%s-Setup.exe' % v, 'setup ' + v, **kw), a('GhostNode-Admin-Windows-%s-Portable.exe' % v, 'portable ' + v)]
    return dict(tag='admin-windows-v' + v, assets=f + [sums(f)])
def apk(v, prefix='admin-v', name='GhostNode-Admin-%s.apk', **kw):
    return dict(tag=prefix + v, assets=[a(name % v, 'apk ' + v, **kw)])
def base():
    edge = [a('ghostnode.icuewidget', 'w1'), a('ghostnode-admin.icuewidget', 'w2'), a('GhostNode-Edge-Setup.exe', 'w3'), a('Install-GhostEdgeRunner.bat', 'w4'), a('Install-GhostEdgeRunner.ps1', 'w5')]
    return {'token': token, 'dlport': dl, 'releases': [win('0.1.2'), win('0.1.1'), apk('0.3.0'), apk('0.4.0', 'admin-wear-v', 'GhostNode-Admin-Wear-%s.apk'),
            dict(tag='edge-v1.0.0', assets=edge + [sums(edge)]), dict(tag='sonstiges-v9', assets=[a('fremd.exe', 'x')])]}
try:
    s = json.load(open(path))
except OSError:
    s = None
ns = {'hashlib': hashlib, 's': s, 'a': a, 'sums': sums, 'win': win, 'apk': apk, 'base': base}
exec(code, ns)
json.dump(ns['s'], open(path, 'w'))
PYEOF
}
mk 's = base()'

ADL_DIR=$T/store/admindl; mkdir -p "$T/store"; ADL_TOKEN=$T/etc/admindl.token; ADL_EXTRA=$T/etc/admindl-extra.conf; mkdir -p "$T/etc"
ARGV_LOG=$T/argv.log; : > "$ARGV_LOG"
printf '#!/bin/sh\ngrep "^Max core" /proc/self/limits >> %s\nfor a in "$@"; do printf "%%s\\n" "$a"; done >> %s\nexec curl "$@"\n' "$T/core.log" "$ARGV_LOG" > "$T/curlw"; chmod 755 "$T/curlw"
export ADL_DIR ADL_TOKEN ADL_EXTRA ADL_API="https://127.0.0.1:$API_PORT" ADL_HOSTS=localhost ADL_CURL="$T/curlw" ADL_RESERVE=0 CURL_CA_BUNDLE="$T/cert.pem" NO_PROXY=127.0.0.1,localhost no_proxy=127.0.0.1,localhost
run() { python3 -I "$PY" "$@" --gruppe=root > "$T/out" 2>&1; }
all_out=$T/alle.log; : > "$all_out"
holen() { run holen; local rc=$?; cat "$T/out" >> "$all_out"; return $rc; }
j() { python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); r={x['reihe']:x for x in d['reihen']}; print(eval(sys.argv[2]))" "$ADL_DIR/liste.json" "$1"; }
ver() { j "r['$1']['version']" 2>/dev/null; }
reste() { find "$ADL_DIR" -name '.neu-*' -o -name '.ab-*' -o -name '*.kopf' | wc -l; }

# ---- ohne Schlüssel
holen; t $(( $? == 0 )) "ohne Schlüssel: kein Fehler"; t "$(yes_if grep -q 'Noch nicht eingerichtet' "$T/out")" "ohne Schlüssel: Hinweis"; t "$(yes_if test ! -e "$ADL_DIR/liste.json")" "ohne Schlüssel: keine Liste"
printf '%s\n' "$TOKEN" > "$ADL_TOKEN"; chmod 600 "$ADL_TOKEN"

# ---- guter Stand
: > "$T/requests.log"
holen; t $(( $? == 0 )) "erster Abruf ohne Fehler: $(cat "$T/out")"
t "$(yes_if test "$(j "sorted(r)")" = "['android', 'edge', 'wear', 'windows']")" "vier Reihen, Welt-Panel noch nicht, Fremdes nicht"
t "$(yes_if test "$(ver windows)" = 0.1.2)" "neueste stabile Ausgabe je Reihe"
t "$(yes_if test "$(j "len(r['edge']['dateien'])")" = 6)" "Edge: alle Dateien"
t "$(yes_if test "$(stat -c %a "$ADL_DIR")$(stat -c %a "$ADL_DIR/liste.json")" = 750640)" "Rechte 750/640"
f="$ADL_DIR/dateien/$(j "r['windows']['ordner']")/GhostNode-Admin-Windows-0.1.2-Setup.exe"
t "$(yes_if test "$(cat "$f" 2>/dev/null)" = "setup 0.1.2")" "Datei liegt richtig"
t "$(yes_if test "$(stat -c %a "$f")" = 640)" "Datei 0640"
t "$(yes_if test "$(grep -c '^dl .*auth=1' "$T/requests.log")" = 0)" "Weiterleitung: der zweite Rechner sieht nie den Schlüssel"
t "$(yes_if test "$(grep -c '^dl ' "$T/requests.log")" -ge 9)" "Dateien kamen über die Weiterleitung"
: > "$T/requests.log"; holen; t "$(yes_if test "$(grep -c '^dl ' "$T/requests.log")" = 0)" "zweiter Lauf lädt nichts neu"

# ---- Fehler: alter Stand bleibt
bad() {   # bad NAME CODE MELDUNG  – neue Ausgabe 0.2.0 mit Fehler
    mk 's = base()'; mk "$2"
    holen; t $(( $? != 0 )) "$1: Lauf meldet Fehler"
    t "$(yes_if test "$(ver windows)" = 0.1.2)" "$1: alter Stand bleibt"
    t "$(yes_if grep -q "$3" "$T/out")" "$1: Meldung ($(head -c 300 "$T/out"))"
    t "$(yes_if test "$(reste)" = 0)" "$1: keine Reste"
    t "$(yes_if test "$(ls "$ADL_DIR/dateien" | wc -l)" = 4)" "$1: keine überzähligen Ordner"
}
bad "falsche GitHub-Prüfsumme" "s['releases'].insert(0, win('0.2.0', digest='sha256:' + '0'*64))" 'Prüfsumme (GitHub)'
bad "unbekannte Prüfsummen-Art" "s['releases'].insert(0, win('0.2.0', digest='md5:abc'))" 'Unbekannte Prüfsumme'
bad "falsche SHA256SUMS" "r = win('0.2.0'); r['assets'][2]['data'] = '0'*64 + '  GhostNode-Admin-Windows-0.2.0-Setup.exe\n'; s['releases'].insert(0, r)" 'SHA256SUMS.txt stimmt nicht'
bad "ohne jede Prüfsumme" "s['releases'].insert(0, apk('0.2.0', 'admin-windows-v', 'GhostNode-Admin-Windows-%s-Setup.exe', nodigest=True))" 'ohne Prüfsumme'
bad "falsche Größe" "s['releases'].insert(0, win('0.2.0', size=4))" 'größer als erlaubt\|falsche Größe\|curl'
bad "Weiterleitung zu fremdem Rechner" "s['releases'].insert(0, win('0.2.0', location='https://evil.example/x'))" 'unbekannten Rechner'
bad "Weiterleitung ohne HTTPS" "s['releases'].insert(0, win('0.2.0', location='http://localhost:' + str(s['dlport']) + '/dl/1'))" 'unbekannten Rechner'
bad "Weiterleitung mit Anmeldedaten" "s['releases'].insert(0, win('0.2.0', location='https://a:b@localhost:' + str(s['dlport']) + '/dl/1'))" 'unbekannten Rechner'
bad "Abbruch mitten im Laden" "s['releases'].insert(0, win('0.2.0', abort=True))" 'abgebrochen'
mk 's = base()'; mk "s['releases'].insert(0, win('0.2.0'))"
ADL_MAX_FILE=5 run holen; t $(( $? != 0 )) "zu groß je Datei: Fehler"; t "$(yes_if grep -q 'größer als erlaubt' "$T/out")" "zu groß: Meldung"; t "$(yes_if test "$(ver windows)" = 0.1.2)" "zu groß: alter Stand"
ADL_MAX_TOTAL=30 run holen; t "$(yes_if grep -q 'Platzgrenze' "$T/out")" "Gesamtgrenze"
ADL_RESERVE=999999999999999 run holen; t "$(yes_if grep -q 'Zu wenig freier Platz' "$T/out")" "freier Platz"
# ohne Längenangabe des Servers: trotzdem nie mehr als angekündigt auf die Platte
mk 's = base()'; mk "r = win('0.2.0'); r['assets'][0].update(data='x'*5000000, size=10, nolength=True); s['releases'].insert(0, r)"
holen; t $(( $? != 0 )) "Server ohne Längenangabe und zu viel: Fehler"; t "$(yes_if test "$(ver windows)" = 0.1.2)" "… alter Stand"

# ---- fremde Namen, Entwürfe, neue Ausgabe
mk 's = base()'; mk "r = win('0.2.0'); r['assets'] += [a('../../etc/passwd', 'x'), a('boese.exe', 'y'), a('.versteckt', 'z')]; s['releases'].insert(0, r); s['releases'].insert(0, dict(win('9.0.0'), draft=True)); s['releases'].insert(0, dict(win('8.0.0'), pre=True))"
old_folder=$(j "r['windows']['ordner']")
holen; t $(( $? == 0 )) "neue Ausgabe: ohne Fehler $(cat "$T/out")"
t "$(yes_if test "$(ver windows)" = 0.2.0)" "neue Ausgabe übernommen, Entwurf/Vorabversion nicht"
t "$(yes_if test "$(j "sorted(f['name'] for f in r['windows']['dateien'])[0:1]")" = "['GhostNode-Admin-Windows-0.2.0-Portable.exe']")" "nur bekannte Namen"
t "$(yes_if test "$(j "len(r['windows']['dateien'])")" = 3)" "fremde Namen übergangen"
t "$(yes_if test ! -e "$ADL_DIR/dateien/$old_folder")" "alte Ausgabe gelöscht"
t "$(yes_if test ! -e "$T/etc/passwd")" "kein Pfadausbruch"
mk "s['releases'] = []"; holen; t "$(yes_if test "$(ver windows)" = 0.2.0)" "leere Release-Liste: alter Stand bleibt"
mk 's = base()'; mk "s['releases'].insert(0, dict(tag='weltpanel-v1.0', assets=[a('WeltPanel-1.0.unitypackage', 'u')]))"; holen
t "$(yes_if test "$(j "r['welt']['dateien'][0]['name']")" = WeltPanel-1.0.unitypackage)" "Welt-Panel erscheint, sobald vorhanden"

# ---- Zusatz-Reihen aus der Server-Datei
printf '# Kommentar\nzusatz|Zusatz|Kurz erklärt|zusatz-v|zusatz-{v}.zip,*.txt\nkaputt|x|y|keinversatz|a\nwindows|doppelt|d|w-v|a\n' > "$ADL_EXTRA"
mk 's = base()'; mk "s['releases'].insert(0, dict(tag='zusatz-v2.0', assets=[a('zusatz-2.0.zip', 'z'), a('LIESMICH.txt', 'l'), a('anderes.bin', 'n')]))"
holen; t $(( $? != 0 )) "ungültige Zeilen werden gemeldet"
t "$(yes_if grep -q 'Zeile 3' "$T/out")" "Zeile 3"; t "$(yes_if grep -q 'Zeile 4' "$T/out")" "Zeile 4 (Doppel-Kennung)"
t "$(yes_if test "$(j "r['zusatz']['bereich'], r['zusatz']['name'], len(r['zusatz']['dateien'])")" = "('extra', 'Zusatz', 2)")" "Zusatz-Reihe im eigenen Bereich"
: > "$ADL_EXTRA"; holen; t "$(yes_if test "$(j "'zusatz' in r")" = False)" "entfernte Zusatz-Reihe verschwindet"

# ---- Schlüssel entzogen
mk "s['token'] = 'anderer'"; before=$(ls "$ADL_DIR/dateien" | wc -l)
holen; t $(( $? != 0 )) "Schlüssel entzogen: Fehler"; t "$(yes_if grep -q 'Schlüssel abgelaufen, entzogen' "$T/out")" "verständliche Meldung"
t "$(yes_if test "$(ls "$ADL_DIR/dateien" | wc -l)" = "$before")" "Dateien bleiben"; t "$(yes_if grep -q 'Schlüssel abgelaufen' "$ADL_DIR/status.json")" "Meldung im Status"
run status; t $(( $? != 0 )) "status: meldet Fehler"; cat "$T/out" >> "$all_out"; t "$(yes_if grep -q 'Meldung:.*abgelaufen' "$T/out")" "status: Meldung"
mk "s['token'] = '$TOKEN'"; holen; run check; t $(( $? == 0 )) "check nach neuem Abruf ok: $(cat "$T/out")"
echo verfaelscht > "$ADL_DIR/dateien/$(j "r['android']['ordner']")/GhostNode-Admin-0.3.0.apk"
run check; t $(( $? != 0 )) "check erkennt veränderte Datei"; holen; run check; t $(( $? == 0 )) "holen repariert sie"

# ---- Prüfpunkte: getrennte Meldungen, keine Zusatz-Namen
jst() { python3 -I -c "import json,sys; print(json.load(open(sys.argv[1])).get(sys.argv[2],''))" "$ADL_DIR/status.json" "$1"; }
printf 'geheimreihe|Geheimname|Geheimtext|geheim-v|geheimdatei-{v}.zip\nkaputt|x|y|keinversatz|a\n' > "$ADL_EXTRA"
mk 's = base()'; mk "s['releases'].insert(0, dict(tag='geheim-v2.0', assets=[a('geheimdatei-2.0.zip', 'z', digest='sha256:' + '0'*64)]))"
holen
t "$(yes_if test -z "$(jst fehler)")" "Zusatz-Fehler nicht in „fehler“: $(jst fehler)"
t "$(yes_if test -n "$(jst fehler_extra)")" "Zusatz-Fehler in „fehler_extra“"
t "$(yes_if test "$(grep -ci geheim "$T/out")" = 0)" "holen nennt keine Zusatz-Reihe: $(cat "$T/out")"
t "$(yes_if test "$(jst fehler_extra | grep -ci geheim)" = 0)" "Meldung ohne Namen"
mk "s['releases'][0]['assets'][0].pop('digest')"; holen; run status; t "$(yes_if test "$(grep -ci geheim "$T/out")" = 0)" "status nennt keine Zusatz-Reihe: $(cat "$T/out")"
run check; t "$(yes_if test "$(grep -ci geheim "$T/out")" = 0)" "check nennt keine Zusatz-Reihe"

# ---- Zusatz-Datei unlesbar: Admin-Reihen laufen weiter
mk 's = base()'; mk "s['releases'].insert(0, win('0.3.0'))"
printf 'a|\377\376|b|c-v|d\n' > "$ADL_EXTRA"
holen; t "$(yes_if test "$(ver windows)" = 0.3.0)" "kaputte Kodierung: Admin-Reihen laufen"
t "$(yes_if test "$(grep -c Traceback "$T/out")" = 0)" "… ohne Absturz"
t "$(yes_if grep -q . <(jst fehler_extra))" "… Meldung im Zusatz-Feld"; t "$(yes_if test -z "$(jst fehler)")" "… nicht im Admin-Feld"
rm -f "$ADL_EXTRA"; mkdir "$ADL_EXTRA"; holen; t "$(yes_if test "$(grep -c Traceback "$T/out")" = 0)" "Zusatz-Datei nicht lesbar (Ordner): kein Absturz"; rmdir "$ADL_EXTRA"

# ---- volle Platte
mk 's = base()'; holen
cat > "$T/voll.py" <<'PYEOF'
import errno, os, runpy, sys
def voll(*a):
    raise OSError(errno.ENOSPC, 'No space left on device')
os.fsync = voll
sys.argv = sys.argv[1:]
runpy.run_path(sys.argv[0], run_name='__main__')
PYEOF
python3 -I "$T/voll.py" "$PY" holen --gruppe=root > "$T/out" 2>&1; rc=$?
t "$(yes_if test "$rc" = 1)" "volle Platte: Fehlercode"
t "$(yes_if test "$(grep -c Traceback "$T/out")" = 0)" "volle Platte: kein Absturz $(tail -2 "$T/out")"
t "$(yes_if grep -q 'Platte voll' "$T/out")" "volle Platte: Meldung"
t "$(yes_if test "$(find "$ADL_DIR" -maxdepth 1 -name '.*' ! -name . ! -name .sperre | wc -l)" = 0)" "volle Platte: keine Reste"
mk "s['releases'].insert(0, win('0.4.0'))"; printf '#!/bin/sh\ncase " $* " in *" --output "*) ;; esac\nexit 23\n' > "$T/curl23"; chmod 755 "$T/curl23"
ADL_CURL="$T/curl23" run holen; t "$(yes_if grep -q 'Platte voll' "$T/out")" "curl-Schreibfehler: Meldung"

# ---- Schlüssel im Speicher: keine Kern-Abbilder
t "$(yes_if test "$(grep -c -v '^Max core file size *1 *1 ' "$T/core.log")" = 0)" "curl ohne Core-Dump (Grenze 1)"

# ---- Muster gelten für die ganze Zeichenkette
mk 's = base()'; holen
mk "s['releases'].insert(0, dict(win('0.5.0'), tag='admin-windows-v0.5.0\n'))"; holen
t "$(yes_if test "$(ver windows)" = 0.1.2)" "Tag mit Zeilenumbruch zählt nicht"
mk 's = base()'; mk "r = apk('0.9.0'); r['assets'][0]['name'] += '\n'; s['releases'].insert(0, r)"; holen
t "$(yes_if test "$(ver android)" = 0.3.0)" "Dateiname mit Zeilenumbruch zählt nicht"
mk 's = base()'; mk "r = apk('0.9.1'); r['assets'][0]['digest'] = 'sha256:' + hashlib.sha256(b'apk 0.9.1').hexdigest() + '\n'; s['releases'].insert(0, r)"; holen
t "$(yes_if test "$(ver android)" = 0.3.0)" "Prüfsumme mit Zeilenumbruch abgelehnt"

# ---- Abruflimit ist nicht „abgelaufen“
mk 's = base()'; mk "s['list_code'] = 403; s['list_headers'] = [['x-ratelimit-remaining', '0']]"; holen
t "$(yes_if grep -q 'Abruflimit' "$T/out")" "403 mit aufgebrauchtem Limit: Abruflimit"; t "$(yes_if test "$(grep -c abgelaufen "$T/out")" = 0)" "… nicht „abgelaufen“"
mk 's = base()'; mk "s['list_code'] = 429"; holen; t "$(yes_if grep -q 'Abruflimit' "$T/out")" "429: Abruflimit"
mk 's = base()'; mk "s['list_code'] = 403"; holen; t "$(yes_if grep -q 'abgelaufen' "$T/out")" "403 ohne Limit: Schlüssel"

# ---- Datum in Weltzeit
mk 's = base()'; rm -rf "${ADL_DIR:?}/liste.json"; TZ=Europe/Berlin run holen
t "$(yes_if test "$(j "r['windows']['datum']")" = 1796464800)" "published_at als UTC gelesen: $(j "r['windows']['datum']")"

# ---- fehlende Gruppe, klassischer Schlüssel
python3 -I "$PY" holen --gruppe=gn-gibt-es-nicht > "$T/out" 2>&1; t $(( $? != 0 )) "fehlende Gruppe: Fehlercode"; t "$(yes_if grep -q 'Gruppe „gn-gibt-es-nicht“' "$T/out")" "fehlende Gruppe: Meldung"
printf 'ghp_%040d\n' 0 > "$ADL_TOKEN"; holen; t "$(yes_if grep -q 'klassisch' "$T/out")" "ghp_ abgelehnt mit Meldung: $(cat "$T/out")"
printf '%s\n' "$TOKEN" > "$ADL_TOKEN"; holen

# ---- Schlüssel nie sichtbar
t "$(yes_if test -s "$ARGV_LOG")" "curl-Aufrufe aufgezeichnet"
t "$(yes_if test "$(grep -cE 'admindl/|dateien|\.neu-|^--output$|^--dump-header$' "$ARGV_LOG")" = 0)" "curl-Aufruf nennt weder Ordner noch Dateinamen"
t "$(yes_if test "$(grep -c -e "$TOKEN" -e GEHEIMESIGNATUR -e Authorization "$ARGV_LOG")" = 0)" "Schlüssel und Signatur-Adressen nie in den Argumenten"
t "$(yes_if test "$(grep -rl -e "$TOKEN" -e GEHEIMESIGNATUR "$ADL_DIR" "$all_out" "$T/out" 2>/dev/null | wc -l)" = 0)" "nie in Ausgabe, Liste, Status oder Ablage"

# ---- Befehle des Moduls
OUT=$T/mod.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
want() { [ "$1" = web ]; }
gn_libexec_install() { install -m "$3" "$REPO/server/libexec/$1" "$2"; }
CONF_DIR=$T/etc; WEB_DIR=$T/web; APP_USER=gnweb; ARGS=(); GN_MOD_DIR=$REPO/server/module
mkdir -p "$WEB_DIR/inc/modules"; : > "$WEB_DIR/inc/modules/admindl.php"
ADL_BIN=$T/sbin/ghostnode-admindl; mkdir -p "$T/sbin"; ADL_CRON_FILE=$T/cron.d-admindl; ADL_LOG=$T/admindl.log; ADL_LOGROTATE=$T/logrotate-admindl
eval "$(root_block admindl)"
declare -F cmd_admindl adl_auto adl_check adl_schluessel >/dev/null; t $(( $? == 0 )) "gn-admindl-Block gefunden"
( unset ADL_TOKEN ADL_EXTRA ADL_DIR ADL_BIN ADL_CRON_FILE ADL_LOG ADL_LOGROTATE; CONF_DIR=/etc/ghostnode; eval "$(root_block admindl)"
  [ "$ADL_TOKEN" = /etc/ghostnode/admindl.token ] && [ "$ADL_DIR" = /var/lib/ghostnode/admindl ] && [ "$ADL_CRON_FILE" = /etc/cron.d/ghostnode-admindl ] && [ "$ADL_BIN" = /usr/local/sbin/ghostnode-admindl ] && [ "$ADL_LOG" = /var/log/ghostnode-admindl.log ] ); t $(( $? == 0 )) "Vorgabewerte"
rm -f "$ADL_TOKEN"; ARGS=(schluessel --stdin)
printf '%s\n' "$TOKEN" | cmd_admindl >> "$all_out" 2>&1; t $(( $? == 0 )) "schluessel --stdin"
t "$(yes_if test "$(stat -c %a "$ADL_TOKEN" 2>/dev/null)" = 600)" "Schlüssel-Datei 0600"
t "$(yes_if test -f "$ADL_CRON_FILE")" "Zeitplan angelegt"; t "$(yes_if grep -q "^23 \*/4 \* \* \* root $ADL_BIN holen --gruppe=gnweb >> $ADL_LOG 2>&1\$" "$ADL_CRON_FILE")" "Zeitplan-Zeile (mehrmals täglich)"
t "$(yes_if test -x "$ADL_BIN")" "Programm installiert"
rm -f "$ADL_TOKEN"; : > "$OUT"; ARGS=(schluessel "$TOKEN"); ( cmd_admindl ) >/dev/null 2>&1; t "$(yes_if test ! -e "$ADL_TOKEN")" "Schlüssel als Argument: abgelehnt"
: > "$OUT"; ARGS=(schluessel --stdin); echo 'kein schluessel' | ( cmd_admindl ) >/dev/null 2>&1; t "$(yes_if test ! -e "$ADL_TOKEN")" "falsche Form: abgelehnt"
: > "$OUT"; ARGS=(schluessel); ( cmd_admindl ) </dev/null >/dev/null 2>&1; t "$(yes_if grep -q '^DIE Bitte direkt im Terminal' "$OUT")" "ohne Terminal: Hinweis"
printf 'ghp_%040d\n' 0 | { ARGS=(schluessel --stdin); rm -f "$ADL_TOKEN"; ( cmd_admindl ) > /dev/null 2>&1; }
t "$(yes_if test ! -e "$ADL_TOKEN")" "klassischer Schlüssel abgelehnt"; t "$(yes_if grep -q 'klassisch' "$OUT")" "… mit Meldung"
printf '%s\n' "$TOKEN" > "$ADL_TOKEN"; chmod 600 "$ADL_TOKEN"
# install/update/check ohne Terminal (Auftrag aus der Zentrale): keine Zeile
rm -f "$ADL_CRON_FILE"; : > "$OUT"; quiet=$(adl_auto 2>&1; adl_check 2>&1)
t "$(yes_if test -z "$quiet" -a ! -s "$OUT")" "ohne Terminal keine Ausgabe: $quiet $(cat "$OUT")"
t "$(yes_if test -f "$ADL_CRON_FILE")" "… Zeitplan trotzdem da"
t "$(yes_if test "$(grep -c ghostnode-run "$ADL_CRON_FILE")" = 0)" "Zeitplan nicht über ghostnode-run (keine Aufgaben-Tabelle, kein Cron-Protokoll)"
t "$(yes_if grep -q ">> $ADL_LOG 2>&1\$" "$ADL_CRON_FILE")" "eigenes Protokoll"
t "$(yes_if test "$(stat -c '%a %U' "$ADL_LOG" 2>/dev/null)" = "600 root")" "Protokoll 0600 root"
if command -v script >/dev/null 2>&1; then
    : > "$OUT"; export -f step ok warn die want gn_libexec_install adl_terminal adl_have_web adl_src adl_run adl_install adl_auto adl_check
    export OUT CONF_DIR WEB_DIR APP_USER ADL_TOKEN ADL_EXTRA ADL_DIR ADL_BIN ADL_CRON_FILE ADL_LOG ADL_LOGROTATE GN_MOD_DIR REPO
    script -qec 'bash -c adl_check' /dev/null >/dev/null 2>&1; t "$(yes_if test -s "$OUT")" "im Terminal meldet check wie gewohnt"
fi
# Lesebefehle ohne globale Sperre
eval "$(sed -n '/^gn_lock_readonly()/,/^}/p' "$REPO/server/lib/30-sperre.sh")"
for a in '' status check; do CMD=admindl; ARGS=($a); gn_lock_readonly; t $(( $? == 0 )) "admindl ${a:-ohne Unterbefehl}: liest nur"; done
for a in holen schluessel remove; do CMD=admindl; ARGS=($a); gn_lock_readonly; t $(( $? != 0 )) "admindl $a: mit Sperre"; done
t "$(yes_if test "$(grep -c 'sudo' "$REPO/inc/modules/admindl.php" "$MOD" | awk -F: '{s+=$2} END {print s}')" = 0)" "Befehle ohne sudo"
t "$(yes_if test "$(grep -c -e 'downloads.extra' -e 'admindl-extra' "$REPO/server/ROOTSERVER.md")" = 0)" "öffentliche Anleitung nennt Zusatz-Reihen nur neutral"
printf '%s\n' "$TOKEN" > "$ADL_TOKEN"; chmod 600 "$ADL_TOKEN"
ARGS=(schluessel entfernen); cmd_admindl >/dev/null 2>&1; t "$(yes_if test ! -e "$ADL_CRON_FILE")" "entfernen: Zeitplan weg"; t "$(yes_if test ! -e "$ADL_TOKEN" -a -d "$ADL_DIR/dateien")" "entfernen: Schlüssel weg, Dateien bleiben"
: > "$OUT"; adl_check; t "$(yes_if test ! -s "$OUT")" "check: nicht eingerichtet ist kein Fehler"
rm -f "$ADL_CRON_FILE"; adl_auto >/dev/null 2>&1; t $(( $? == 0 )) "install/update ohne Schlüssel: kein Fehler"; t "$(yes_if test ! -e "$ADL_CRON_FILE")" "… noch kein Zeitplan"
want() { return 1; }; adl_auto; t "$(yes_if test ! -e "$ADL_CRON_FILE")" "ohne Rolle Webseite: kein Zeitplan"; want() { [ "$1" = web ]; }
: > "$OUT"; ARGS=(quatsch); ( cmd_admindl ) >/dev/null 2>&1; t "$(yes_if grep -q '^DIE Aufruf: ghostnode admindl' "$OUT")" "unbekannter Unterbefehl"
ARGS=(remove); cmd_admindl >/dev/null 2>&1; t "$(yes_if test ! -e "$ADL_DIR" -a ! -e "$ADL_BIN" -a ! -e "$ADL_TOKEN")" "remove: alles weg"

# ---- Einbindung
grep -q '^gn_modul_ok 87-admindl.sh' "$REPO/server/ghostnode-root.sh"; t $(( $? == 0 )) "Modul wird geladen"
t "$(yes_if test "$(grep -c '^        adl_auto ' "$REPO/server/ghostnode-root.sh")" = 2)" "install und update rufen adl_auto"
grep -q 'ghostnode admindl schluessel' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "Anleitung in ROOTSERVER.md"

echo "admindl_root_test: $PASS bestanden, $FAILN fehlgeschlagen"
[ "$FAILN" = 0 ]
