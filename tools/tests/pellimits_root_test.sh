#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2218   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Panel-Grenzen je Rolle (Block „gn-pellimits“ in server/ghostnode-root.sh) – nur Mocks: kein Panel, keine Webseite,
# keine Datenbank. Der PHP-Teil fürs Panel läuft gegen kleine Platzhalter-Klassen (Server, User, SuspensionService, Schema, DB),
# die mitschreiben, was gesperrt/eingetragen würde. Aufruf: bash tools/tests/pellimits_root_test.sh (läuft in server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
PHPBIN=$(command -pv php || true)

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Blöcke
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/pel-limits.php"
eval "$(root_block sso)"
eval "$(root_block pellimits)"
declare -F plim_sync plim_cmd plim_py >/dev/null; t $(( $? == 0 )) "gn-pellimits-Block gefunden"
PLIM_STATE=$CONF_DIR/pellimits-state.json; PLIM_STATUS=$T/state/pellimits.json; PLIM_LOG=$T/pellimits.log; PLIM_LOCK=$T/plim.lock; mkdir -p "$T/state"
PEL_CONF=$CONF_DIR/pelican.conf; PEL_DIR=$T/pelican
pel_installed() { [ -f "$PEL_CONF" ]; }; pel_load() { :; }
install() { :; }; chown() { :; }

# ---- Stufen berechnen (höchste Stufe gewinnt) + strenge Prüfung der Antwort der Webseite
TIERS='[{"key":"admin","servers":0,"cpu":0,"memory":0,"disk":0},{"key":"redakteure","servers":5,"cpu":600,"memory":16384,"disk":122880},{"key":"supporter","servers":2,"cpu":300,"memory":8192,"disk":51200},{"key":"mitglied","servers":1,"cpu":200,"memory":4096,"disk":20480}]'
exp() { printf '{"v":1,"ok":true,"perm":"panel.access","tiers":%s,"users":%s,"manual":%s}' "$TIERS" "$1" "${2:-[]}"; }
P=$(exp '{"5":["redakteure","mitglied"],"6":["mitglied","supporter","admin"],"7":["mitglied"],"8":[],"9":["quatsch"]}' '[3,3,12]' | plim_py plan)
is "$(python3 -c 'import sys,json; d=json.loads(sys.argv[1]); print(" ".join(d["users"][k]["t"] for k in "56789"))' "$P")" "redakteure admin mitglied mitglied mitglied" "Stufe: höchste gewinnt, ohne erkannte Stufe → unterste"
is "$(python3 -c 'import sys,json; u=json.loads(sys.argv[1])["users"]; print(u["5"]["servers"], u["5"]["cpu"], u["5"]["memory"], u["5"]["disk"], u["6"]["servers"], u["6"]["memory"])' "$P")" "5 600 16384 122880 0 0" "Werte der Stufe (MiB), Admin = 0 (unbegrenzt)"
is "$(python3 -c 'import sys,json; print(json.loads(sys.argv[1])["manual"])' "$P")" "[3, 12]" "manuelle Panel-Konten: sortiert, ohne Doppelte"
P2=$(exp '{"7":["mitglied"],"9":["quatsch"],"5":["mitglied","redakteure"],"8":[],"6":["admin"]}' '[12,3]' | plim_py plan)
is "$(printf '%s' "$P2" | sha256sum)" "$(printf '%s' "$P" | sha256sum)" "Soll-Stand ist eindeutig (Reihenfolge egal → gleicher Hash)"
# „create“: Stufe ohne Anlegen (Panel nutzen ja, selbst Server anlegen nein); fehlt es (ältere Webseite) → true
TIERS2='[{"key":"admin","create":true,"servers":0,"cpu":0,"memory":0,"disk":0},{"key":"genehmigt","create":true,"servers":1,"cpu":200,"memory":4096,"disk":20480},{"key":"mitglied","create":false,"servers":0,"cpu":0,"memory":0,"disk":0}]'
PC=$(printf '{"v":1,"ok":true,"perm":"panel.access","tiers":%s,"users":{"5":["genehmigt","mitglied"],"6":["mitglied"]},"manual":[]}' "$TIERS2" | plim_py plan)
is "$(python3 -c 'import sys,json; u=json.loads(sys.argv[1])["users"]; print(u["5"]["create"], u["5"]["t"], u["6"]["create"], u["6"]["t"])' "$PC")" "True genehmigt False mitglied" "Stufe „mitglied“ ohne Anlegen, genehmigter Antrag darf anlegen (höchste Stufe gewinnt)"
is "$(python3 -c 'import sys,json; print(json.loads(sys.argv[1])["users"]["5"]["create"])' "$P")" "True" "ältere Webseite ohne „create“ → Anlegen erlaubt (rückwärtskompatibel)"
printf '{"v":1,"ok":true,"tiers":[{"key":"a","create":"nein","servers":1,"cpu":1,"memory":1,"disk":1}],"users":{},"manual":[]}' | plim_py plan >/dev/null; t $(( $? != 0 )) "„create“ muss ein Wahrheitswert sein (Text abgelehnt)"
# v 2 (Sicherheitsprüfung 2026-12-12): neue Webseite schickt v 2 mit Pflichtfeld „create“ – ein älteres Script (nur v 1) lehnt sie ab, statt „mitglied“ 0/0/0/0 als unbegrenzt zu lesen
PV2=$(printf '{"v":2,"ok":true,"perm":"panel.access","tiers":%s,"users":{"5":["genehmigt","mitglied"],"6":["mitglied"]},"manual":[]}' "$TIERS2" | plim_py plan)
is "$(python3 -c 'import sys,json; u=json.loads(sys.argv[1])["users"]; print(u["5"]["create"], u["6"]["create"])' "$PV2")" "True False" "v 2 wird angenommen („create“ aus der Webseite)"
printf '{"v":2,"ok":true,"tiers":[{"key":"a","servers":1,"cpu":1,"memory":1,"disk":1}],"users":{},"manual":[]}' | plim_py plan >/dev/null; t $(( $? != 0 )) "v 2 ohne „create“ abgelehnt (Pflichtfeld)"
printf '{"v":true,"ok":true,"tiers":%s,"users":{},"manual":[]}' "$TIERS2" | plim_py plan >/dev/null; t $(( $? != 0 )) "Version als Wahrheitswert abgelehnt"
# „lock“ (v 2, Leitung 2026-12-12): Genehmigung zurückgezogen → Panel nutzen weiter, eigene Server sperren, nichts anlegen
PL=$(printf '{"v":2,"ok":true,"perm":"panel.access","tiers":%s,"users":{"5":["mitglied"],"6":["genehmigt","mitglied"]},"lock":["5","9"],"manual":[]}' "$TIERS2" | plim_py plan)
is "$(python3 -c 'import sys,json; u=json.loads(sys.argv[1])["users"]; print(u["5"].get("lock"), u["5"]["create"], u["6"].get("lock"), sorted(u))' "$PL")" "True False None ['5', '6']" "„lock“: nur gelistete Konten im Soll-Stand, ohne Anlegen; unbekannte (nicht im Soll-Stand) ignoriert"
bad=0; for L in '["5 OR 1"]' '[5]' '"5"' '[null]'; do printf '{"v":2,"ok":true,"tiers":%s,"users":{"5":["mitglied"]},"lock":%s,"manual":[]}' "$TIERS2" "$L" | plim_py plan >/dev/null && bad=$((bad+1)); done
t $(( bad == 0 )) "„lock“: nur Liste von Ziffern-Texten (sonst abgelehnt)"
PV1=$(printf '{"v":1,"ok":true,"tiers":%s,"users":{"5":["mitglied"]},"lock":["5"],"manual":[]}' "$TIERS2" | plim_py plan)
is "$(python3 -c 'import sys,json; print(json.loads(sys.argv[1])["users"]["5"].get("lock"))' "$PV1")" "None" "v 1 kennt „lock“ nicht (wird ignoriert)"
bad=0
for e in "$(exp '{"5 OR 1=1":["mitglied"]}')" "$(exp '{"5'"'"'; DROP TABLE users;--":["mitglied"]}')" "$(exp '{"-1":["mitglied"]}')" \
         "$(exp '{}' '["1; DROP"]')" "$(exp '{}' '[0]')" "$(exp '{}' '[1.5]')" \
         "$(printf '{"v":1,"ok":true,"tiers":[{"key":"a'"'"'b","servers":1,"cpu":1,"memory":1,"disk":1}],"users":{},"manual":[]}')" \
         "$(printf '{"v":1,"ok":true,"tiers":[{"key":"a","servers":-1,"cpu":1,"memory":1,"disk":1}],"users":{},"manual":[]}')" \
         "$(printf '{"v":1,"ok":true,"tiers":[{"key":"a","servers":"1","cpu":1,"memory":1,"disk":1}],"users":{},"manual":[]}')" \
         "$(printf '{"v":1,"ok":true,"tiers":[{"key":"a","servers":true,"cpu":1,"memory":1,"disk":1}],"users":{},"manual":[]}')" \
         "$(printf '{"v":3,"ok":true,"tiers":%s,"users":{},"manual":[]}' "$TIERS")" "$(printf '{"v":1,"ok":false,"tiers":%s,"users":{},"manual":[]}' "$TIERS")" \
         'kaputt' '[]' ''; do
    if printf '%s' "$e" | plim_py plan >/dev/null; then bad=$((bad + 1)); echo "  angenommen: $e"; fi
done
is "$bad" 0 "Antwort der Webseite: ungültige subs (SQL-artig), Rollen-Schlüssel mit ', negative/Text-/Wahr-Werte, falsche Version → abgelehnt"

# ---- Abgleich (Webseite + Panel gemockt): Hash-Sperre, Zustand, Protokoll
MOCK_EXP=$(exp '{"5":["redakteure","mitglied"]}')
runuser() { shift 3; "$@"; }
php() { case "$2" in export) cat > "$T/su.in"; printf '%s\n' "$MOCK_EXP" ;; log) cat >> "$T/weblog"; echo '{"logged":1}' ;; esac; }
echo 0 > "$T/boots"; boots() { cat "$T/boots"; }
pel_php_boot() { echo $(( $(cat "$T/boots") + 1 )) > "$T/boots"; printf '%s\n' "$@" > "$T/boot.args"; cat > "$T/boot.in"; printf 'Warnung: irgendwas\nGNPLIM=%s\n' "$MOCK_RES"; }
RES0='{"plugin":true,"limits":[{"user":1,"sub":"5","tier":"redakteure"}],"removed":[],"suspended":[{"server":12,"user":2,"sub":"6"}],"unsuspended":[],"over":[{"user":1,"sub":"5","servers":2,"allowed":1}],"users":[{"id":1,"username":"anna","sub":"5","tier":"redakteure","servers":2,"over":true,"suspended":0,"manual":false}],"errors":[],"susp":{"12":2},"managed":[1]}'
MOCK_RES=$RES0
: > "$OUT"; ( plim_sync auto ); rc=$?
is "$rc/$(boots)" "0/0" "ohne Pelican: nichts (kein Fehler, kein Panel-Start)"
echo "PEL_HOST=x" > "$PEL_CONF"
printf '%s\n' '# Superuser' anna > "$CONF_DIR/superusers"
plim_sync auto; rc=$?
is "$rc/$(boots)" "0/1" "erster Lauf: Panel wird abgeglichen"
grep -qx anna "$T/su.in" && ! grep -q Superuser "$T/su.in"; t $(( $? == 0 )) "Superuser-Liste geht über stdin an die Webseite (ohne Kommentare)"
grep -q '^{"managed":\[\],"susp":{},"want":{"manual":\[\],"users":{"5":{' "$T/boot.in" && ! grep -q '^GN_' "$T/boot.args"; t $(( $? == 0 )) "Panel bekommt den Soll-Stand nur als JSON über stdin, Code unverändert (erster Lauf ohne frühere Sperren)"
[ "$(stat -c %a "$PLIM_STATE")" = 600 ] && grep -q '"susp":{"12":2}' "$PLIM_STATE" && grep -q '"managed":\[1\]' "$PLIM_STATE"; t $(( $? == 0 )) "Zustand 0600: von uns gesperrte Server + gesetzte Grenzen gemerkt"
[ "$(stat -c %a "$PLIM_STATUS")" = 640 ] && grep -q '"suspended_total":1' "$PLIM_STATUS" && grep -q '"username":"anna"' "$PLIM_STATUS"; t $(( $? == 0 )) "Status für die Admin-Karte (0640)"
grep -q 'GESPERRT Server #12 (Panel-Benutzer #2, Webseite #6)' "$PLIM_LOG" && grep -q 'ZU VIELE SERVER Panel-Benutzer #1: 2 von erlaubt 1 (nichts gelöscht)' "$PLIM_LOG" && grep -q 'GRENZEN Panel-Benutzer #1 → redakteure' "$PLIM_LOG"
t $(( $? == 0 )) "Root-Protokoll: Sperre, Grenzen, zu viele Server"
grep -q '"suspended":\[{"server":12' "$T/weblog" && grep -q '"over":\[{' "$T/weblog"; t $(( $? == 0 )) "Änderungen gehen ins Protokoll der Webseite"
plim_sync auto; is "$(boots)" 1 "zweiter Lauf, gleicher Soll-Stand: Hash gleich → Panel wird nicht gestartet"
: > "$T/weblog"; plim_sync full; is "$(boots)" 2 "„sync“: immer voller Abgleich"
grep -q '^{"managed":\[1\],"susp":{"12":2}' "$T/boot.in"; t $(( $? == 0 )) "Folgelauf: unsere Sperren/Grenzen gehen mit (nur diese dürfen zurückgenommen werden)"
! grep -q '"over":\[{' "$T/weblog"; t $(( $? == 0 )) "gleiche Überschreitung wird nicht erneut ins Webseiten-Protokoll geschrieben"
MOCK_EXP=$(exp '{"5":["redakteure"],"6":["mitglied"]}'); plim_sync auto; is "$(boots)" 3 "Soll-Stand geändert (Recht zurück) → Abgleich"
python3 - "$PLIM_STATE" <<'PY'
import json, sys; d = json.load(open(sys.argv[1])); d["full"] -= 1000; json.dump(d, open(sys.argv[1], "w"))
PY
plim_sync auto; is "$(boots)" 4 "gleicher Soll-Stand, letzter voller Abgleich zu alt → voller Abgleich (neue Server gesperrter Personen)"
cp "$PLIM_STATE" "$T/st.bak"; MOCK_RES='kaputt'; : > "$OUT"; plim_sync full; rc=$?
is "$rc" 1 "Panel antwortet nicht → Fehler"; cmp -s "$PLIM_STATE" "$T/st.bak"; t $(( $? == 0 )) "Fehler: Zustand bleibt unverändert"
MOCK_RES='{"plugin":true,"limits":[],"removed":[],"suspended":[],"unsuspended":[],"over":[],"users":[],"errors":[],"susp":{"12; DROP":2},"managed":[]}'
plim_sync full; rc=$?; is "$rc" 1 "Ergebnis des Panels mit ungültiger Server-Nummer → abgelehnt"
MOCK_EXP='{"v":1,"ok":true,"tiers":[],"users":{},"manual":[]}'; B0=$(boots); plim_sync full; rc=$?
is "$rc/$(boots)" "1/$B0" "ungültige Antwort der Webseite → Panel wird nicht angefasst"
MOCK_EXP=$(exp '{"5":["mitglied"]}'); MOCK_RES=$RES0
python3 - <<'PY' > "$T/big"
import json; print(json.dumps({str(i): ["mitglied"] for i in range(1, 9000)}))
PY
MOCK_EXP=$(exp "$(cat "$T/big")"); B0=$(boots); : > "$OUT"; PLIM_MAX_IN=100000; plim_sync full; rc=$?; PLIM_MAX_IN=8000000
is "$rc/$(boots)" "1/$B0" "zu großer Soll-Stand (über PLIM_MAX_IN) → nichts geändert"; grep -q 'WARN Panel-Grenzen: Soll-Stand zu groß' "$OUT"; t $(( $? == 0 )) "Meldung: zu groß"
MOCK_EXP=$(exp '{"5":["mitglied"]}')
WANT="db"; B0=$(boots); plim_sync full; is "$(boots)" "$B0" "ohne Webseite auf dem Server: kein Abgleich"; WANT="web"
RESERR='{"plugin":false,"limits":[],"removed":[],"suspended":[],"unsuspended":[],"over":[],"users":[],"errors":["Server #4 wird gerade umgezogen"],"susp":{},"managed":[]}'
MOCK_RES=$RESERR; plim_sync full; B0=$(boots); plim_sync auto
is "$(boots)" "$B0" "Fehler im Panel: nächster Versuch erst nach 5 Minuten (nicht jede Minute)"
grep -q '"plugin":false' "$PLIM_STATUS" && grep -q 'FEHLER Server #4' "$PLIM_LOG"; t $(( $? == 0 )) "Plugin fehlt + Fehler: in Status und Protokoll"
: > "$OUT"; ( plim_cmd status ) > "$T/status.out"; grep -q 'Plugin: fehlt (nur Sperren)' "$T/status.out" && grep -q 'Fehler: 1' "$T/status.out"; t $(( $? == 0 )) "ghostnode pelican grenzen status"
( plim_cmd quatsch ); grep -q 'DIE Aufruf: ghostnode pelican grenzen' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl: Aufruf-Hilfe"
# wie im echten Script: set -Eeuo pipefail – voller Lauf, Hash-Sperre, Status und kaputte Antwort dürfen das Script nicht abbrechen
B0=$(boots); MOCK_RES=$RES0; rm -f "$PLIM_STATE"; exec 8>&-   # Sperre des Test-Shells lösen (echtes Script: eigener Prozess je Lauf)
( set -Eeuo pipefail; plim_sync full; plim_sync auto; plim_cmd status >/dev/null; echo STRICT-OK ) > "$T/strict.out" 2>&1
grep -q STRICT-OK "$T/strict.out" && [ "$(boots)" -gt "$B0" ]; t $(( $? == 0 )) "unter set -Eeuo pipefail: Abgleich + Status laufen durch $(tail -c 200 "$T/strict.out")"
( set -Eeuo pipefail; MOCK_RES='kaputt'; plim_sync full || echo RC1 ) > "$T/strict2.out" 2>&1
grep -q RC1 "$T/strict2.out"; t $(( $? == 0 )) "unter set -Eeuo pipefail: Fehler im Panel → Rückgabe 1 (kein Abbruch mittendrin)"

# ---- Verdrahtung im Script
grep -q '^        grenzen|limits) plim_cmd "\${ARGS\[1\]:-status}" ;;' "$RSRC"; t $(( $? == 0 )) "ghostnode pelican grenzen …"
grep -q '^    plim_sync full || true' <<<"$(root_func pel_install)"; t $(( $? == 0 )) "ghostnode update/pelican update: voller Abgleich"
grep -q 'grenzen \[status|sync\]' "$RSRC" && root_grep -q 'logs theme sso grenzen'; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
root_grep -q "subprocess.Popen(\['bash', ROOT_SCRIPT, 'pelican', 'grenzen', 'auto'\]" && root_grep -q '^    try: plim_tick()'; t $(( $? == 0 )) "Agent startet jede Minute „grenzen auto“"

# ---- PHP-Teil im Panel gegen Platzhalter-Klassen (nur wenn php da ist)
CODE=$(sed -n "/^PEL_LIMITS_PHP='/,/\$emit(\$r);'\$/p" "$RSRC" | sed "1s/^PEL_LIMITS_PHP='//; \$s/'\$//")
! grep -q "'" <<<"$CODE"; t $(( $? == 0 )) "Panel-PHP ohne ' (steht in '…' im Script)"
! grep -qiE 'DB::(raw|statement|select|unprepared)|whereRaw|selectRaw|->delete\(\);.*servers|forceDelete|Server::.*delete' <<<"$CODE"; t $(( $? == 0 )) "Panel-PHP: kein rohes SQL, löscht nie Server"
grep -q 'App\\Services\\Servers\\SuspensionService' <<<"$CODE" && grep -q 'SuspendAction::Suspend' <<<"$CODE"; t $(( $? == 0 )) "Sperren über Pelicans SuspensionService"
if [ -n "$PHPBIN" ]; then
    printf '%s\n' "$CODE" > "$T/code.txt"
    cat > "$T/stubs.php" <<'PHPEOF'
<?php
namespace App\Enums { enum SuspendAction: string { case Suspend = 'suspend'; case Unsuspend = 'unsuspend'; } }
namespace App\Models {
    class Server { public static array $all = []; public $transfer = null; public $status = null;
        public function __construct(public int $id, public int $owner_id, bool $susp = false) { $this->status = $susp ? 'suspended' : null; self::$all[$id] = $this; }
        public function isSuspended(): bool { return $this->status === 'suspended'; }
        public function refresh() { return $this; }
        public static function find($id) { return self::$all[(int)$id] ?? null; }
        public static function query() { return new \Q(self::$all); } }
    class User { public static array $all = [];
        public function __construct(public int $id, public string $username, public $oauth, public bool $root = false) { self::$all[$id] = $this; }
        public function isRootAdmin(): bool { return $this->root; }
        public static function query() { return new \Q(self::$all); } }
}
namespace App\Services\Servers { class SuspensionService { public static array $log = []; public static array $fail = [];
    public function handle($s, $a) { if (isset(self::$fail[$s->id])) throw new \RuntimeException('Wings weg'); self::$log[] = $a->value . ':' . $s->id; $s->status = $a === \App\Enums\SuspendAction::Suspend ? 'suspended' : null; } } }
namespace Illuminate\Support\Facades {
    class Schema { public static bool $has = true; public static function hasTable($t) { return self::$has && $t === 'user_resource_limits'; } }
    class DB { public static array $rows = []; public static array $ops = []; public static function table($t) { if ($t !== 'user_resource_limits') throw new \RuntimeException('Tabelle ' . $t); return new \Tb(); } }
}
namespace {
    class Q { public function __construct(public array $items) {} public function orderBy($k) { $i = $this->items; ksort($i); return new Q($i); }
        public function cursor() { return array_values($this->items); } public function where($k, $v) { return new Q(array_filter($this->items, fn($x) => $x->$k === $v)); }
        public function get() { return new Coll(array_values($this->items)); } }
    class Coll implements IteratorAggregate { public function __construct(public array $i) {} public function count() { return count($this->i); } public function getIterator(): Iterator { return new ArrayIterator($this->i); } }
    class Tb { private $id = null;
        public function where($k, $v) { if ($k !== 'user_id' || !is_int($v)) throw new \RuntimeException('where ' . $k); $this->id = $v; return $this; }
        public function first() { $r = \Illuminate\Support\Facades\DB::$rows[$this->id] ?? null; return $r ? (object)$r : null; }
        public function insert($d) { \Illuminate\Support\Facades\DB::$ops[] = 'insert:' . $d['user_id']; \Illuminate\Support\Facades\DB::$rows[$d['user_id']] = $d; }
        public function update($d) { \Illuminate\Support\Facades\DB::$ops[] = 'update:' . $this->id; \Illuminate\Support\Facades\DB::$rows[$this->id] = $d + \Illuminate\Support\Facades\DB::$rows[$this->id]; }
        public function delete() { \Illuminate\Support\Facades\DB::$ops[] = 'delete:' . $this->id; unset(\Illuminate\Support\Facades\DB::$rows[$this->id]); } }
    function app($c) { return new $c(); }
    function now() { return '2026-12-01 00:00:00'; }
    // Szenario: SCEN (JSON) → Konten, Server, Plugin-Zeilen
    $sc = json_decode((string)getenv('SCEN'), true);
    foreach ($sc['users'] as $u) new App\Models\User($u[0], $u[1], $u[2], $u[3] ?? false);
    foreach ($sc['servers'] as $s) new App\Models\Server($s[0], $s[1], $s[2] ?? false);
    foreach ($sc['rows'] ?? [] as $r) \Illuminate\Support\Facades\DB::$rows[$r['user_id']] = $r;
    \Illuminate\Support\Facades\Schema::$has = $sc['plugin'] ?? true;
    foreach ($sc['fail'] ?? [] as $f) App\Services\Servers\SuspensionService::$fail[$f] = true;
    register_shutdown_function(function () { echo PHP_EOL, 'GNTEST=', json_encode(['susp' => App\Services\Servers\SuspensionService::$log, 'ops' => \Illuminate\Support\Facades\DB::$ops, 'rows' => \Illuminate\Support\Facades\DB::$rows]), PHP_EOL; });
    eval(file_get_contents(getenv('CODEFILE')));
}
PHPEOF
    run_php() { printf "%s" "$2" | SCEN="$1" CODEFILE="$T/code.txt" "$PHPBIN" "$T/stubs.php" 2>&1; }
    jq_() { python3 -c 'import sys,json; d=json.loads(sys.argv[1]); print(eval(sys.argv[2], {"d": d}))' "$1" "$2"; }
    res_of() { sed -n 's/^GNPLIM=//p' <<<"$1" | tail -1; }; tst_of() { sed -n 's/^GNTEST=//p' <<<"$1" | tail -1; }
    W='{"users":{"5":{"t":"redakteure","servers":1,"cpu":600,"memory":16384,"disk":122880}},"manual":[3]}'
    # Konten: 1 = sub 5 (Recht da, 2 Server → zu viele), 2 = sub 6 (Recht weg: Server 12 läuft, 13 hat ein Admin gesperrt),
    # 3 = sub 7 (manuell, Recht weg), 4 = sub 8 (Recht weg, Panel-Root-Admin), 5 = nicht verknüpft, 6 = „sub“ mit SQL-Text
    SC='{"users":[[1,"anna",{"ghostnode":"5"}],[2,"bert",{"ghostnode":"6"}],[3,"cara",{"ghostnode":"7"}],[4,"dora",{"ghostnode":"8"},true],[5,"lokal",[]],[6,"evil",{"ghostnode":"5 OR 1=1"}]],
        "servers":[[10,1],[11,1],[12,2],[13,2,true],[14,3],[15,4],[16,5],[17,6]],"rows":[{"user_id":2,"cpu":1,"memory":1,"disk":1,"server_limit":null}]}'
    O=$(run_php "$SC" "{\"want\":$W,\"susp\":{},\"managed\":[]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["susp"]')" "['suspend:12']" "Recht weg: nur der laufende Server der Person wird gesperrt (manuell, Root-Admin, nicht verknüpft, SQL-„sub“ nie)"
    is "$(jq_ "$R" 'd["susp"]')" "{'12': 2}" "gemerkt: nur der von uns gesperrte Server (13 hatte ein Admin gesperrt)"
    is "$(jq_ "$X" 'd["ops"]')" "['insert:1']" "Grenzen: nur für das Konto mit Recht eingetragen; fremde Zeile (Konto 2) bleibt"
    is "$(jq_ "$X" '[d["rows"]["1"][k] for k in ("cpu","memory","disk","server_limit")]')" "[600, 16384, 122880, 1]" "Werte im Plugin: CPU %, RAM/Platte MiB, Server-Anzahl"
    is "$(jq_ "$R" 'd["over"]')" "[{'user': 1, 'sub': '5', 'servers': 2, 'allowed': 1}]" "zu viele Server: gemeldet, nichts gelöscht"
    is "$(jq_ "$R" '[u["id"] for u in d["users"]]')" "[1, 2, 3, 4]" "nur mit GhostNode verknüpfte Konten (sub nur Ziffern)"
    is "$(jq_ "$R" '[u["manual"] for u in d["users"]]')" "[False, False, True, False]" "manuelles Konto erkannt und übersprungen"
    jq_ "$R" 'd["errors"][0]' | grep -q 'Panel-Benutzer #4 .* Root Admin'; t $(( $? == 0 )) "Root-Admin ohne Recht: nicht gesperrt, Hinweis"
    is "$(jq_ "$R" 'd["managed"]')" "[1]" "von uns gesetzte Grenze gemerkt"
    # Folgelauf: Recht für sub 6 wieder da → nur Server 12 frei, 13 bleibt gesperrt
    W2='{"users":{"5":{"t":"redakteure","servers":1,"cpu":600,"memory":16384,"disk":122880},"6":{"t":"mitglied","servers":1,"cpu":200,"memory":4096,"disk":20480}},"manual":[3]}'
    SC2=$(python3 -c 'import sys,json; d=json.loads(sys.argv[1]); d["servers"]=[[10,1],[11,1],[12,2,True],[13,2,True],[14,3],[15,4],[16,5],[17,6]]; d["rows"].append({"user_id":1,"cpu":600,"memory":16384,"disk":122880,"server_limit":1}); print(json.dumps(d))' "$SC")
    O=$(run_php "$SC2" "{\"want\":$W2,\"susp\":{\"12\":2},\"managed\":[1]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["susp"]')" "['unsuspend:12']" "Recht zurück: nur der von uns gesperrte Server wird freigegeben"
    is "$(jq_ "$R" 'd["susp"]')" "{}" "Freigabe: aus der Liste entfernt"
    is "$(jq_ "$X" 'd["ops"]')" "['update:2']" "gleiche Grenzen: nichts geschrieben; fremde Zeile mit falschen Werten wird angepasst"
    is "$(jq_ "$R" 'sorted(d["managed"])')" "[1, 2]" "angepasste Zeile gehört jetzt zum Abgleich"
    # Recht wieder weg: unsere Grenze wird entfernt, fremde bleibt
    W3='{"users":{"6":{"t":"mitglied","servers":1,"cpu":200,"memory":4096,"disk":20480}},"manual":[3]}'
    O=$(run_php "$SC2" "{\"want\":$W3,\"susp\":{},\"managed\":[1]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    jq_ "$X" 'd["ops"]' | grep -q "'delete:1'" && ! jq_ "$X" 'd["ops"]' | grep -q "delete:[^1]"; t $(( $? == 0 )) "Recht weg: nur die von uns gesetzte Grenze wird entfernt"
    is "$(jq_ "$X" 'd["susp"]')" "['suspend:10', 'suspend:11']" "Recht weg: alle laufenden Server der Person gesperrt"
    # Stufe ohne Anlegen („mitglied“, create = false): unsere Zeile weg, fremde Zeile + Server bleiben, nie gesperrt, nie „zu viele Server“
    WC='{"users":{"5":{"t":"mitglied","create":false,"servers":0,"cpu":0,"memory":0,"disk":0},"6":{"t":"genehmigt","create":true,"servers":1,"cpu":200,"memory":4096,"disk":20480},"7":{"t":"mitglied","create":false,"servers":0,"cpu":0,"memory":0,"disk":0}},"manual":[]}'
    SCC='{"users":[[1,"anna",{"ghostnode":"5"}],[2,"bert",{"ghostnode":"6"}],[3,"cara",{"ghostnode":"7"}]],"servers":[[10,1],[11,1],[12,2],[13,3]],
        "rows":[{"user_id":1,"cpu":200,"memory":4096,"disk":20480,"server_limit":1},{"user_id":3,"cpu":50,"memory":512,"disk":512,"server_limit":1}]}'
    O=$(run_php "$SCC" "{\"want\":$WC,\"susp\":{},\"managed\":[1]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["ops"]')" "['delete:1', 'insert:2']" "ohne Anlegen: unsere Grenzen-Zeile (Konto 1) entfernt, genehmigtes Konto bekommt seine Grenzen, fremde Zeile (Konto 3) bleibt"
    is "$(jq_ "$X" 'd["susp"]')/$(jq_ "$R" 'd["over"]')" "[]/[]" "ohne Anlegen: keine Sperre, nie „zu viele Server“ (Konto 1 hat 2 Server)"
    is "$(jq_ "$R" 'd["removed"]')" "[{'user': 1, 'sub': '5'}]" "Entfernung gemeldet"
    is "$(jq_ "$R" 'sorted(d["managed"])')" "[2]" "nur das genehmigte Konto bleibt „von uns verwaltet“"
    # „lock“: Genehmigung zurückgezogen, Panel-Recht über andere Rolle → eigene Server (nur owner_id) sperren, unsere Zeile weg; von Hand gesperrte bleiben
    WL='{"users":{"5":{"t":"mitglied","create":false,"lock":true,"servers":0,"cpu":0,"memory":0,"disk":0},"6":{"t":"mitglied","create":false,"lock":true,"servers":0,"cpu":0,"memory":0,"disk":0}},"manual":[]}'
    SCL='{"users":[[1,"anna",{"ghostnode":"5"}],[2,"bert",{"ghostnode":"6"},true]],"servers":[[10,1],[11,1,true],[12,2]],"rows":[{"user_id":1,"cpu":200,"memory":4096,"disk":20480,"server_limit":1}]}'
    O=$(run_php "$SCL" "{\"want\":$WL,\"susp\":{},\"managed\":[1]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["susp"]')/$(jq_ "$X" 'd["ops"]')" "['suspend:10']/['delete:1']" "„lock“: laufender eigener Server gesperrt, schon (von Hand) gesperrter unberührt, Grenzen-Zeile entfernt, Root-Admin nie"
    is "$(jq_ "$R" 'd["susp"]')" "{'10': 1}" "„lock“: nur der von uns gesperrte Server gemerkt"
    jq_ "$R" 'd["errors"][0]' | grep -q 'Panel-Benutzer #2:.*Root Admin'; t $(( $? == 0 )) "„lock“ bei Root-Admin: nicht gesperrt, Hinweis"
    # neue Genehmigung (kein „lock“ mehr): nur unser gesperrter Server frei, von Hand gesperrter (11) bleibt
    WU='{"users":{"5":{"t":"genehmigt","create":true,"servers":1,"cpu":200,"memory":4096,"disk":20480}},"manual":[]}'
    SCU='{"users":[[1,"anna",{"ghostnode":"5"}]],"servers":[[10,1,true],[11,1,true]],"rows":[]}'
    O=$(run_php "$SCU" "{\"want\":$WU,\"susp\":{\"10\":1},\"managed\":[]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["susp"]')" "['unsuspend:10']" "Genehmigung wieder da: nur von uns gesperrter Server frei, von Hand gesperrter bleibt"
    # Sicherheitsstopp: Webseite meldet niemanden
    O=$(run_php "$SC" '{"want":{"users":{},"manual":[]},"susp":{},"managed":[]}'); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["susp"]')" "[]" "Sicherheitsstopp: leere Liste der Webseite sperrt niemanden"
    jq_ "$R" 'd["errors"]' | grep -q Sicherheitsstopp; t $(( $? == 0 )) "Sicherheitsstopp gemeldet"
    # Plugin fehlt: keine Grenzen, Sperren gehen trotzdem
    SC3=$(python3 -c 'import sys,json; d=json.loads(sys.argv[1]); d["plugin"]=False; print(json.dumps(d))' "$SC")
    O=$(run_php "$SC3" "{\"want\":$W,\"susp\":{},\"managed\":[]}"); R=$(res_of "$O"); X=$(tst_of "$O")
    is "$(jq_ "$X" 'd["ops"]')/$(jq_ "$X" 'd["susp"]')/$(jq_ "$R" 'd["plugin"]')" "[]/['suspend:12']/False" "Plugin fehlt: keine Grenzen, Sperren aktiv"
    # Wings/Panel-Fehler beim Sperren: nicht als „von uns gesperrt“ gemerkt
    SC4=$(python3 -c 'import sys,json; d=json.loads(sys.argv[1]); d["fail"]=[12]; print(json.dumps(d))' "$SC")
    O=$(run_php "$SC4" "{\"want\":$W,\"susp\":{},\"managed\":[]}"); R=$(res_of "$O")
    is "$(jq_ "$R" 'd["susp"]')" "{}" "Sperren fehlgeschlagen: nicht gemerkt"; jq_ "$R" 'd["errors"]' | grep -q 'Server #12: Wings weg'; t $(( $? == 0 )) "Fehler gemeldet"
    # Eingabe kaputt → keine Ausgabe GNPLIM, Exit ≠ 0
    O=$(run_php "$SC" 'kaputt'); [ -z "$(res_of "$O")" ] && grep -q 'GNPLIM-FEHLER=Eingabe' <<<"$O"; t $(( $? == 0 )) "kaputte Eingabe: Panel ändert nichts"
    # Ergebnis passt zur Prüfung im Root-Script
    O=$(run_php "$SC" "{\"want\":$W,\"susp\":{},\"managed\":[]}"); plim_py valid "$(res_of "$O")"; t $(( $? == 0 )) "Ergebnis des Panel-PHP besteht plim_py valid"
else
    echo "  (php fehlt – Panel-PHP-Teil übersprungen)"
fi

echo "pellimits_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
