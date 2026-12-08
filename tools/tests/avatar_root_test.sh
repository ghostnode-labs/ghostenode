#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2319,SC2010   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für 9.6 „Profilbilder überall“ (Block „gn-avatar“ in server/ghostnode-root.sh) – nur Mocks: keine Webseite, kein Mastodon,
# kein Panel, keine echten Konten. Mastodon ist ein Platzhalter, der die Ruby-Logik nachbildet (verknüpfte Konten + Fingerabdruck
# in einer JSON-Datei); das Panel-Plugin läuft gegen kleine Platzhalter-Klassen. Aufruf: bash tools/tests/avatar_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
SRC="$HERE/../../server/pelican-plugins/ghostnode-avatars"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
PHPBIN=$(command -pv php || true)

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Block
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/avatar-sync.php"; DOMAIN=gn.example
eval "$(root_block avatar)"
declare -F avs_sync avs_cmd avs_py avs_mastodon avs_pelican avs_pel_plugin avs_pel_env >/dev/null; t $(( $? == 0 )) "gn-avatar-Block gefunden"
AVS_STATE=$CONF_DIR/avatar-sync.json; AVS_LOG=$T/avatar.log; AVS_LOCK=$T/avatar.lock; MSTDN_LOG=$T/mastodon.log
PEL_DIR=$T/pelican; PEL_HOME=$T/home; PEL_USER=pelican; mkdir -p "$PEL_DIR/storage/app" "$PEL_HOME"; : > "$PEL_DIR/.env"
PEL_CONF=$CONF_DIR/pelican.conf; MSTDN_CONF=$CONF_DIR/mastodon.conf
pel_installed() { [ -f "$PEL_CONF" ]; }; pel_load() { PEL_SSO=${MOCK_PEL_SSO:-1}; }
mstdn_installed() { [ -f "$MSTDN_CONF" ]; }; mstdn_load() { MSTDN_SSO=${MOCK_MSTDN_SSO:-1}; }
install() { local a=() m mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    if [ ${#a[@]} = 2 ] && [ -f "${a[0]}" ]; then cp "${a[0]}" "${a[1]}"; else for m in "${a[@]}"; do mkdir -p "$m"; done; fi; }
chown() { :; }
pel_env_get() { [ -f "$PEL_DIR/.env" ] && sed -n "s/^$1=//p" "$PEL_DIR/.env" | tail -1; return 0; }
pel_env_set() { grep -v "^$1=" "$PEL_DIR/.env" > "$T/env.tmp"; echo "$1=$2" >> "$T/env.tmp"; mv "$T/env.tmp" "$PEL_DIR/.env"; echo "envset $1" >> "$T/act.log"; }
pel_boot_ok() { echo "boot" >> "$T/act.log"; [ ! -e "$T/panel-kaputt" ]; }
pel_artisan() { echo "artisan $*" >> "$T/act.log"; return 0; }
pel_php_boot() { printf '%s\n' "$1" > "$T/boot.code"; if [ -e "$T/nicht-geladen" ]; then echo GNAV=fehlt; else echo "Warnung"; echo GNAV=ok; fi; }

# Webseite (tools/avatar-sync.php) als Platzhalter: Liste aus $T/list.json, PNG je sub, Protokoll mitschreiben
runuser() { shift 3; "$@"; }
php() { case "$2" in
    list) [ -e "$T/web-weg" ] && return 1; printf '%s\n' "$*" > "$T/list.args"; cat "$T/list.json" ;;
    png) printf '\x89PNG\r\n\x1a\nBILD-%s' "${3#--sub=}"; echo "png $3" >> "$T/act.log" ;;
    log) cat >> "$T/weblog"; echo '{"logged":1}' ;;
    esac; }
K=0123456789abcdef
lst() {   # lst "sub:v" … → Liste wie avatar-sync.php
    python3 -I -c 'import sys,json; u={}
for a in sys.argv[2:]:
    s,v=a.split(":"); u[s]={"v":v,"path":"/avatar.php?u=%s&s=128&v=%s&k=%s"%(s,v,sys.argv[1])}
print(json.dumps({"v":1,"base":"https://gn.example","users":u}))' "$K" "$@" > "$T/list.json"; }

# Mastodon als Platzhalter: bildet MSTDN_AVATAR_RB nach (verknüpfte subs + Fingerabdruck in $T/mdb.json)
echo 0 > "$T/rails"
mstdn_rails_in() {
    local step='' sub='' a
    while [ $# -gt 0 ]; do case "$1" in -e) a=$2; case "$a" in GN_STEP=*) step=${a#GN_STEP=} ;; GN_SUB=*) sub=${a#GN_SUB=} ;; esac; shift 2 ;; *) shift ;; esac; done
    echo $(( $(cat "$T/rails") + 1 )) > "$T/rails"
    [ -e "$T/mastodon-weg" ] && return 1
    if [ "$step" = check ]; then
        python3 -I -c 'import sys,json
lines=sys.stdin.read().split("\n"); want=json.loads(lines[0]); prev=json.loads(lines[1]); db=json.load(open(sys.argv[1]))
need=[]; linked={}
for s in want:
    if s in db:
        linked[s]=db[s]; p=prev.get(s) or {}
        if str(p.get("v"))!=str(want[s]) or p.get("fp")!=db[s]: need.append(s)
print("Ruby-Warnung: irgendwas"); print("GNAV="+json.dumps({"need":need,"linked":linked}))' "$T/mdb.json"
    else
        cat > "$T/set-$sub.png"
        if [ "$(head -c 8 "$T/set-$sub.png" | od -An -tx1 | tr -d ' \n')" != 89504e470d0a1a0a ]; then echo GNAVSET=leer; return 0; fi
        python3 -I -c 'import sys,json,time; p=sys.argv[1]; db=json.load(open(p)); s=sys.argv[2]
if s not in db: print("GNAVSET=nouser"); sys.exit()
n=int(open(sys.argv[3]).read()); db[s]="gn-%s.png|%d"%(s,n); json.dump(db,open(p,"w")); print("GNAVSET="+db[s])' "$T/mdb.json" "$sub" "$T/rails"
    fi
}
st() { python3 -I -c 'import sys,json; d=json.load(open(sys.argv[1])); k=sys.argv[2].split(".");
for x in k: d=d.get(x) if isinstance(d,dict) else None
print(json.dumps(d,separators=(",",":")) if isinstance(d,(dict,list)) else d)' "$AVS_STATE" "$1"; }

# ---- Python-Helfer: strenge Prüfung der Liste der Webseite
lst 5:abc123 7:gff8800
N=$(avs_py norm < "$T/list.json"); is "$?" 0 "Liste: gültig"
is "$(python3 -c 'import sys,json; print(list(json.loads(sys.argv[1])["users"]))' "$N")" "['5', '7']" "Liste: sortiert nach sub"
bad=0
for j in '{"v":1,"base":"http://gn.example","users":{}}' '{"v":2,"base":"https://gn.example","users":{}}' \
         '{"v":1,"base":"https://gn.example/../x","users":{}}' \
         '{"v":1,"base":"https://gn.example","users":{"5 OR 1=1":{"v":"a","path":"/avatar.php?u=5&s=128&v=a&k=0123456789abcdef"}}}' \
         '{"v":1,"base":"https://gn.example","users":{"5":{"v":"a","path":"/avatar.php?u=6&s=128&v=a&k=0123456789abcdef"}}}' \
         '{"v":1,"base":"https://gn.example","users":{"5":{"v":"a","path":"/avatar.php?u=5&s=128&v=b&k=0123456789abcdef"}}}' \
         '{"v":1,"base":"https://gn.example","users":{"5":{"v":"a;rm","path":"/avatar.php?u=5&s=128&v=a;rm&k=0123456789abcdef"}}}' \
         '{"v":1,"base":"https://gn.example","users":{"5":{"v":"a","path":"https://evil.example/x.png"}}}' \
         '{"v":1,"base":"https://gn.example","users":{"5":{"v":"a","path":"/avatar.php?u=5&s=128&v=a&k=0123456789abcdef\"><script>"}}}' \
         'kaputt' '[]' ''; do
    if printf '%s' "$j" | avs_py norm >/dev/null 2>&1; then bad=$((bad + 1)); echo "  angenommen: $j"; fi
done
is "$bad" 0 "Liste: http, falsche Version, SQL-artige subs, fremde Pfade, fremde Konto-Nummer, Sonderzeichen → abgelehnt"

# ---- nichts eingerichtet → nichts tun
: > "$T/act.log"; avs_sync full; is "$?" 0 "ohne Panel/Mastodon: nichts zu tun"
[ ! -e "$AVS_STATE" ]; t $(( $? == 0 )) "ohne Dienste kein Zustand"

# ---- Panel: Plugin einspielen (Anbieter ghostnode, keine Uploads), Lade-Prüfung
touch "$PEL_CONF"
: > "$OUT"; : > "$T/act.log"; AVS_PEL_SRC=$SRC avs_pel_plugin; is "$?" 0 "Panel-Plugin: eingespielt"
D=$PEL_DIR/plugins/ghostnode-avatars
[ -f "$D/src/Avatar/GhostNodeAvatarSchema.php" ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["meta"]["status"]=="enabled" and d["id"]=="ghostnode-avatars"' "$D/plugin.json"
t $(( $? == 0 )) "Panel-Plugin: Dateien + meta.status=enabled"
is "$(pel_env_get FILAMENT_AVATAR_PROVIDER)/$(pel_env_get FILAMENT_UPLOADABLE_AVATARS)" "ghostnode/false" "Panel: Anbieter ghostnode, im Panel hochgeladene Bilder aus"
grep -q 'artisan optimize:clear' "$T/act.log" && ! grep -q 'p:plugin:install\|composer\|yarn' "$T/act.log"; t $(( $? == 0 )) "Panel-Plugin: Caches geleert, kein p:plugin:install/Composer/yarn"
if [ -n "$PHPBIN" ]; then
    R=$("$PHPBIN" -r '$app = new class { public function providerIsLoaded(string $p): bool { return $p === "GhostNode\\Avatars\\Providers\\GhostNodeAvatarsPluginProvider"; } }; '"$(cat "$T/boot.code")")
    grep -q '^GNAV=ok$' <<<"$R"; t $(( $? == 0 )) "Lade-Prüfung fragt genau den ServiceProvider ab ($R)"
fi
: > "$OUT"; : > "$T/act.log"; AVS_PEL_SRC=$SRC avs_pel_plugin; grep -q 'aktuell' "$OUT" && ! grep -q '^artisan' "$T/act.log"; t $(( $? == 0 )) "Panel-Plugin: 2× → aktuell, nichts angefasst"
echo "FILAMENT_AVATAR_PROVIDER=gravatar" >> "$PEL_DIR/.env"
: > "$T/act.log"; AVS_PEL_SRC=$SRC avs_pel_plugin >/dev/null; is "$(pel_env_get FILAMENT_AVATAR_PROVIDER)" ghostnode "Panel: im Panel umgestellter Anbieter wird zurückgesetzt (GhostNode ist die einzige Quelle)"
grep -q 'artisan optimize:clear' "$T/act.log"; t $(( $? == 0 )) "… und Konfigurations-Cache geleert"
touch "$T/panel-kaputt"; rm -rf "$D"; : > "$OUT"; AVS_PEL_SRC=$SRC avs_pel_plugin; rc=$?; rm -f "$T/panel-kaputt"
[ "$rc" = 1 ] && [ ! -d "$D" ]; t $(( $? == 0 )) "Panel startet nicht → nichts eingespielt"
AVS_PEL_SRC=$SRC avs_pel_plugin >/dev/null

# ---- Abgleich nur Panel: Zuordnungs-Datei
: > "$OUT"; : > "$T/act.log"; avs_sync full; is "$?" 0 "Abgleich (Panel)"
MAP=$PEL_DIR/storage/app/ghostnode-avatars.json
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["v"]==1 and d["base"]=="https://gn.example" and d["users"]["5"].startswith("/avatar.php?u=5&s=128&v=abc123&k=")' "$MAP"
t $(( $? == 0 )) "Panel: Zuordnung sub → signierter Pfad"
grep -q -- '--base=https://gn.example' "$T/list.args"; t $(( $? == 0 )) "Webseite bekommt die eigene https-Basis"
is "$(cat "$T/rails")" 0 "ohne Mastodon kein Rails-Aufruf"
H=$(st hash); [ -n "$H" ] && [ "$H" != None ]; t $(( $? == 0 )) "Zustand: Hash gemerkt"
[ "$(stat -c %a "$AVS_STATE")" = 600 ]; t $(( $? == 0 )) "Zustand 0600"
touch -d '2001-01-01' "$MAP"; avs_sync full >/dev/null
[ "$(stat -c %Y "$MAP")" -lt 1000000000 ]; t $(( $? == 0 )) "gleiche Zuordnung → Datei nicht neu geschrieben"
MOCK_PEL_SSO=0; lst 5:neu1 7:gff8800; avs_sync full >/dev/null; MOCK_PEL_SSO=1
grep -q 'v=abc123' "$MAP"; t $(( $? == 0 )) "Panel ohne GhostNode-Anmeldung: nichts angefasst"

# ---- Mastodon: GhostNode-Bild setzen, Fingerabdruck merken
touch "$MSTDN_CONF"; echo '{"5":"eigenes.png|100"}' > "$T/mdb.json"; echo 0 > "$T/rails"
lst 5:abc123 7:gff8800 9:x9
: > "$OUT"; : > "$T/weblog"; avs_sync full; is "$?" 0 "Abgleich (Mastodon)"
is "$(cat "$T/rails")" 2 "Mastodon: 1 Prüfung + 1 Bild (nur verknüpftes Konto #5)"
[ "$(head -c 8 "$T/set-5.png" | od -An -tx1 | tr -d ' \n')" = 89504e470d0a1a0a ] && grep -q 'BILD-5' "$T/set-5.png"; t $(( $? == 0 )) "Bild geht als PNG über stdin in den Container"
is "$(st mastodon.5.v)/$(st mastodon.5.fp)" "abc123/gn-5.png|2" "Zustand: Version + Fingerabdruck nach dem Setzen"
is "$(st mastodon.7)" None "nicht verknüpfte Konten nicht im Zustand"
grep -q '"applied": \["5"\]' "$T/weblog"; t $(( $? == 0 )) "Protokoll der Webseite: gesetzte Konten"
grep -q 'Mastodon: 1 gesetzt' "$OUT"; t $(( $? == 0 )) "Meldung"

# auto: nichts geändert → kein Rails-Aufruf
echo 0 > "$T/rails"; avs_sync auto; is "$(cat "$T/rails")" 0 "auto ohne Änderung: Mastodon wird nicht gestartet"
# Bild auf der Webseite geändert → Hash anders → nur dieses Konto
lst 5:def456 7:gff8800 9:x9; echo 0 > "$T/rails"; avs_sync auto
is "$(cat "$T/rails")" 2 "auto nach Änderung: Prüfung + 1 Bild"
is "$(st mastodon.5.v)" def456 "neue Version gemerkt"
# Besitzerin-Regel: in Mastodon selbst geändertes Bild → beim nächsten vollen Abgleich wieder das GhostNode-Bild
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["5"]="selbst-hochgeladen.jpg|999"; json.dump(d,open(p,"w"))' "$T/mdb.json"
echo 0 > "$T/rails"; avs_sync auto; is "$(cat "$T/rails")" 0 "auto innerhalb von 10 Minuten: kein voller Abgleich"
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["full"]=1; json.dump(d,open(p,"w"))' "$AVS_STATE"
echo 0 > "$T/rails"; avs_sync auto
is "$(cat "$T/rails")" 2 "nach 10 Minuten: voller Abgleich erkennt das in Mastodon geänderte Bild und ersetzt es"
python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["5"].startswith("gn-5.png|")' "$T/mdb.json"; t $(( $? == 0 )) "Mastodon hat wieder das GhostNode-Bild"
# neu verknüpftes Konto (erste Anmeldung über GhostNode) → bekommt beim vollen Abgleich das Bild
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["7"]="missing.png|0"; json.dump(d,open(p,"w"))' "$T/mdb.json"
echo 0 > "$T/rails"; avs_sync full; is "$(cat "$T/rails")" 2 "neu verknüpftes Konto bekommt das GhostNode-Bild (Geistling)"
is "$(st mastodon.7.v)" gff8800 "… mit der Geistling-Version"

# Grenze je Lauf: Rest beim nächsten Lauf (Hash wird dann nicht gemerkt)
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["9"]="x|1"; d["5"]="y|1"; json.dump(d,open(p,"w"))' "$T/mdb.json"
AVS_MAX_SET=1; echo 0 > "$T/rails"; avs_sync full; is "$(cat "$T/rails")" 2 "höchstens AVS_MAX_SET Bilder je Lauf"
is "$(st hash)" "" "Rest offen → Hash nicht gemerkt"
echo 0 > "$T/rails"; avs_sync auto; is "$(cat "$T/rails")" 2 "nächster auto-Lauf setzt den Rest"
AVS_MAX_SET=40

# Fehler: Mastodon antwortet nicht → Zustand bleibt, Rückgabe 1
cp "$AVS_STATE" "$T/state.vorher"; lst 5:zzz 7:gff8800 9:x9; touch "$T/mastodon-weg"
: > "$OUT"; avs_sync full; rc=$?; rm -f "$T/mastodon-weg"
[ "$rc" = 1 ] && cmp -s "$AVS_STATE" "$T/state.vorher" && grep -q 'WARN Profilbilder → Mastodon: Prüfung fehlgeschlagen' "$OUT"; t $(( $? == 0 )) "Mastodon weg → Fehler gemeldet, Zustand unverändert"
touch "$T/web-weg"; avs_sync full; rc=$?; rm -f "$T/web-weg"
[ "$rc" = 1 ] && cmp -s "$AVS_STATE" "$T/state.vorher"; t $(( $? == 0 )) "Webseite weg → nichts geändert"
MOCK_MSTDN_SSO=0; echo 0 > "$T/rails"; avs_sync full; is "$(cat "$T/rails")" 0 "Mastodon ohne GhostNode-Anmeldung: nichts angefasst"; MOCK_MSTDN_SSO=1
# Sperre: läuft schon ein Abgleich, startet kein zweiter
exec 7>"$AVS_LOCK"; flock -n 7; echo 0 > "$T/rails"; ( avs_sync full ); is "$(cat "$T/rails")" 0 "Sperre: kein zweiter Lauf gleichzeitig"; exec 7>&-

# ---- Ruby-Teil (statisch): eigene Dienste von Mastodon, Bild nur über stdin, PNG-Prüfung
grep -q 'UpdateAccountService.new.call(a, { avatar: t }, raise_error: true)' <<<"$MSTDN_AVATAR_RB" && grep -q 'Identity.where(provider: "openid_connect", uid: part)' <<<"$MSTDN_AVATAR_RB" \
  && grep -q '\\x89PNG' <<<"$MSTDN_AVATAR_RB" && grep -q 'UpdateDistributionWorker' <<<"$MSTDN_AVATAR_RB" && ! grep -q 'ENV\["GN_PNG\|system(\|`' <<<"$MSTDN_AVATAR_RB"
t $(( $? == 0 )) "Ruby: UpdateAccountService + Verteilung, nur verknüpfte OIDC-Konten, Bild über stdin mit PNG-Prüfung, keine Shell"

# ---- Panel-Plugin gegen Platzhalter-Klassen
if [ -n "$PHPBIN" ]; then
    for f in "$SRC"/src/*.php "$SRC"/src/*/*.php; do "$PHPBIN" -l "$f" >/dev/null 2>&1 || { t 0 "php -l $f"; }; done
    mkdir -p "$T/pp/app"
    printf '{"v":1,"base":"https://gn.example","users":{"5":"/avatar.php?u=5&s=128&v=abc&k=0123456789abcdef","6":"https://evil.example/x.png","7":"/avatar.php?u=7&s=128&v=x\\"y&k=0123456789abcdef"}}' > "$T/pp/app/ghostnode-avatars.json"
    R=$(SRC=$SRC PP=$T/pp "$PHPBIN" -r '
namespace App\Models { class User { public $oauth; function __construct($o) { $this->oauth = $o; } } }
namespace App\Extensions\Avatar { interface AvatarSchemaInterface { public function getId(): string; public function getName(): string; public function get(\App\Models\User $user): ?string; } }
namespace { function storage_path($p) { return getenv("PP") . "/" . $p; }
require getenv("SRC") . "/src/Avatar/GhostNodeAvatarSchema.php";
$s = new GhostNode\Avatars\Avatar\GhostNodeAvatarSchema();
echo $s->getId(), "|", $s->get(new App\Models\User(["ghostnode" => "5"])) ?? "null", "|", $s->get(new App\Models\User(["ghostnode" => "6"])) ?? "null", "|",
     $s->get(new App\Models\User(["ghostnode" => "7"])) ?? "null", "|", $s->get(new App\Models\User([])) ?? "null", "|", $s->get(new App\Models\User(["ghostnode" => "5 OR 1"])) ?? "null"; }' 2>&1)
    is "$R" "ghostnode|https://gn.example/avatar.php?u=5&s=128&v=abc&k=0123456789abcdef|null|null|null|null" "Panel-Plugin: verknüpftes Konto → GhostNode-Bild; fremde Adressen, kaputte Einträge, nicht verknüpft → Panel-Standard"
fi

# ---- Agent + Befehl verdrahtet
root_grep -q "^    try: avs_tick()$" && root_grep -q "subprocess.Popen(\['bash', ROOT_SCRIPT, 'avatare', 'auto'\]" && grep -q '^    avatare|avatar|profilbilder) avs_cmd' "$RSRC"
t $(( $? == 0 )) "Agent ruft jede Minute „ghostnode avatare auto“, Befehl „ghostnode avatare“"
grep -q 'avs_sync full || true    # 9.6' "$RSRC" && grep -q 'then avs_sync full || true; fi   # 9.6: Profilbilder → Mastodon' "$RSRC" && grep -q 'then avs_pel_plugin || true; fi' "$RSRC"
t $(( $? == 0 )) "„ghostnode update“: Panel und Mastodon gleichen die Profilbilder ab"
root_agent_body > "$T/agent_body.py"   # als Datei: der Agent ist größer als ein einzelnes Argument (128 KiB) sein darf
python3 -I - "$T/agent_body.py" "$T" <<'PY'
import sys, types, os
src, tmp = open(sys.argv[1]).read(), sys.argv[2]
start = src.index('AVS_EVERY = 55'); end = src.index('def requests():')
ns = {'os': os, 'time': __import__('time'), 'S': tmp, 'ROOT_SCRIPT': '/x', 'subprocess': types.SimpleNamespace(Popen=lambda *a, **k: calls.append(a[0]), DEVNULL=None)}
calls = []
exec(src[start:end], ns)
r1 = ns['avs_tick'](1000.0)
assert r1 in (False, True)
print('ok')
PY
t $(( $? == 0 )) "Agent: avs_tick lässt sich ausführen"

echo "avatar_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
