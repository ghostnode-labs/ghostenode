#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für GhostSearch (Block „gn-search“, server/searxng/*) – nur mit Attrappen: git/python3/systemctl/nft/curl/certbot/nginx sind
# Platzhalter, alle Pfade in einem Wegwerf-Ordner; kein Netz, kein /etc, nie echte Konten.   bash tools/tests/search_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
REPO=$(cd "$HERE/../.." && pwd)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qF -- "$2" "$1"; }
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---------------- Hülle gn_search.py: Filter gegen Attrappen von searx/flask
S=$T/stub; mkdir -p "$S/searx" "$S/searx/search"
cat > "$S/flask.py" <<'PY'
class _R:
    headers = {}
request = _R()
PY
cat > "$S/searx/__init__.py" <<'PY'
class _E:
    def __init__(self, engine, frei):
        self.engine = engine; self.gn_frei = frei; self.request = lambda q, p: None
engines_map = {"a": _E("qwant", True), "b": _E("youtube", False), "openstreetmap": _E("openstreetmap", True)}
PY
cat > "$S/searx/engines.py" <<'PY'
from searx import engines_map as engines
PY
cat > "$S/searx/preferences.py" <<'PY'
class Preferences:
    def validate_token(self, engine): return True
class EnginesSetting:
    def __init__(self, choices, default): self.choices = choices; self.default_choices = default
    def save(self, resp): return dict(self.choices)
PY
cat > "$S/searx/utils.py" <<'PY'
def searxng_useragent(): return "SearXNG/test"
PY
cat > "$S/searx/webapp.py" <<'PY'
def app(environ, start_response):
    body = environ["wsgi.input"].read(int(environ.get("CONTENT_LENGTH") or 0)) if environ["REQUEST_METHOD"] == "POST" else b""
    start_response("200 OK", [])
    return [environ.get("QUERY_STRING", "").encode(), b"|", body]
PY
cat > "$S/searx/search/__init__.py" <<'PY'
class SearchWithPlugins:
    def search(self): return None
PY
cat > "$T/t.py" <<'PY'
import io, sys
import gn_search, flask, searx.preferences, searx.engines
g = gn_search
def run(path, method="GET", qs="", body="", ctype="application/x-www-form-urlencoded"):
    st = []
    env = {"PATH_INFO": path, "REQUEST_METHOD": method, "QUERY_STRING": qs, "CONTENT_TYPE": ctype, "CONTENT_LENGTH": str(len(body)), "wsgi.input": io.BytesIO(body.encode())}
    out = b"".join(g.application(env, lambda s, h: st.append(s)))
    return st[0], out.decode()
ok = []
def t(c, n): ok.append(bool(c)); (c or print("✖ " + n))
t(g.clean_query("!bing hallo !!g !! welt") == "hallo welt".replace(" welt", "  welt") or g.clean_query("!bing hallo !!g !! welt").split() == ["hallo", "welt"], "Bangs entfernt")
_, out = run("/search", "POST", "engines=bing&enabled_engines=x&q=%21go+katze", "q=%21%21g+maus&safesearch=0&format=json&engines=google&preferences=abc&disabled_plugins=x&category_general=on&language=de")
q, body = out.split("|")
t(q == "q=katze" and body == "q=maus&category_general=on&language=de", "nur erlaubte Felder: %r %r" % (q, body))
t(run("/search", "POST", body='{"q":1}', ctype="application/json")[0].startswith("415"), "anderer Inhaltstyp abgelehnt")
t(run("/search", "POST", body="q=" + "a" * 20000)[0].startswith("413"), "zu lang abgelehnt")
for p in ("/autocompleter", "/config", "/stats", "/stats/errors", "/metrics", "//config", "/favicon_proxy"):
    t(run(p)[0].startswith("404"), "gesperrt: " + p)
t(run("/preferences", "GET", "preferences=abc")[1].startswith("|"), "Einstellungs-Link ohne Parameter")
flask.request.headers = {}
p = searx.preferences.Preferences()
t(p.validate_token(searx.engines.engines["a"]) and not p.validate_token(searx.engines.engines["b"]), "ohne Kopf: ungefilterte Quelle weg")
flask.request.headers = {"X-GN-Voll": "1"}
t(p.validate_token(searx.engines.engines["b"]) and g.engine_allowed("b", True) and not g.engine_allowed("b", False) and not g.engine_allowed("fehlt", True), "mit Kopf: alle")
class Big:
    def __iter__(self): return iter([b"x" * (1024 * 1024)] * 7)
try:
    list(g._Capped(Big())); t(False, "Bild zu groß")
except OSError:
    t(True, "")
# feste Suchsperre: jeder Weg, auch mit dem Kopf der Besitzerin, ohne Wiederholung des Begriffs
for hdr in ({}, {"X-GN-Voll": "1"}):
    flask.request.headers = hdr
    for method, path, qs, body in (("POST", "/search", "", "q=loli"), ("GET", "/search", "q=%E3%83%AD%E3%83%AA", ""), ("GET", "/", "q=l0li", ""),
            ("POST", "/search", "", "q=%21bing+lo+li"), ("POST", "/search", "", "q=%21%21g+shotacon"), ("POST", "/search", "", "q=loli&pageno=3&category_images=on"),
            ("POST", "/search", "q=loli", "q=harmlos"), ("GET", "/preferences", "q=loli", ""), ("GET", "/about", "q=lolicon", ""), ("POST", "/search", "", "q=%FF%FE")):
        status, out = run(path, method, qs, body)
        t(status.startswith("200") and "Diese Suche ist gesperrt." in out and "kein-taeter-werden.de" in out and "loli" not in out.lower(), "gesperrt: %s %s %s%s" % (method, path, qs, body))
    status, out = run("/search", "POST", body="q=teen+titans")
    t("gesperrt" not in out, "harmlos geht durch")
class Box(list):
    def clear(self): del self[:]
class C:
    def __init__(self):
        self.main_results_map = {1: {"url": "https://x/%E3%83%AD%E3%83%AA", "title": "a"}, 2: {"url": "https://x/ok", "title": "Kinderbuch"}, 3: {"title": "teen", "content": "porn"}}
        self.infoboxes = [{"infobox": "lolicon"}]; self.suggestions = {"shota", "katze"}; self.corrections = {"jailbait"}
        class A: _answerlist = [{"answer": "loli"}]
        self.answers = A()
c = C(); g.filter_results(c)
t(list(c.main_results_map) == [2] and not c.infoboxes and c.suggestions == {"katze"} and not c.corrections and not c.answers._answerlist, "Treffer, Infobox, Vorschläge gefiltert")
real_scan = g.sperre.scan
g.sperre.scan = lambda s: (_ for _ in ()).throw(RuntimeError())
status, out = run("/search", "POST", body="q=katze")
t("Diese Suche ist gesperrt." in out, "Fehler in der Prüfung → gesperrt")
c = C(); g.filter_results(c)
t(not c.main_results_map and not c.suggestions, "Fehler in der Prüfung → keine Treffer")
g.sperre.scan = real_scan
flask.request.headers = {"X-GN-Voll": "1"}
big = "&".join("engine_q%d=on" % i for i in range(120))
t("gesperrt" not in run("/preferences", "POST", body=big)[1] and run("/preferences", "POST", body=big)[0].startswith("200"), "120 Felder sind keine gesperrte Suche")
t(run("/preferences", "POST", body="&".join("a%d=1" % i for i in range(401)))[0].startswith("400"), "zu viele Felder → 400, nicht die Sperrseite")
t(run("/preferences", "POST", body="a=" + "x" * 20000)[0].startswith("200") and run("/preferences", "POST", body="a=" + "x" * 40000)[0].startswith("413"), "Einstellungs-Formular bis 32 KB")
t("Wortkombination" in run("/search", "POST", body="q=teen+porn")[1] and "Wortkombination" not in run("/search", "POST", body="q=loli")[1], "Stufe B mit neutralem ersten Satz")
t(g.result_blocked({"url": "https://x/%25E3%2583%25AD%25E3%2583%25AA"}), "mehrfach kodierte Adresse")
t(g.result_blocked({"title": "a " * 12000, "content": "lolicon"}) and g.result_blocked({"title": "a " * 30000 + " lolicon"}) and not g.result_blocked({"title": "a " * 30000}), "Treffer in voller Länge")
def cookie():
    e = searx.preferences.EnginesSetting({"a__general": True, "b__general": True}, {"a__general": False, "b__general": False})
    return e.save(None)
flask.request.headers = {}
t(cookie() == {"a__general": True, "b__general": False}, "ohne Kopf keine ungefilterte Quelle im Cookie")
flask.request.headers = {"X-GN-Voll": "1"}
t(cookie()["b__general"] is True, "mit Kopf bleibt die Wahl")
sys.exit(0 if all(ok) else 1)
PY
( cd "$T" && PYTHONPATH="$S:$REPO/server/searxng" GN_SEARCH_CHECK=1 python3 -B t.py ); t $(( $? == 0 )) "Hülle: Filter, Sperren, Quellen-Zugang, Bildgrenze"

# ---------------- Einstellungen und Katalog
Y=$REPO/server/searxng/settings.yml
env python3 - "$Y" <<'PY'; t $(( $? == 0 )) "settings.yml: sicherer Modus, Sperren, Quellen"
import sys, re
try:
    import yaml
except ImportError:
    print("   (PyYAML fehlt – Prüfung der YAML-Struktur übersprungen)"); sys.exit(0)
c = yaml.safe_load(open(sys.argv[1]))
ok = c["search"]["safe_search"] == 2 and c["search"]["formats"] == ["html"] and c["search"]["autocomplete"] == "" and c["server"]["limiter"] is False \
    and c["server"]["image_proxy"] is True and c["server"]["method"] == "POST" and {"safesearch", "method", "image_proxy", "autocomplete"} <= set(c["preferences"]["lock"]) \
    and c["use_default_settings"]["engines"]["keep_only"] == [] and c["general"]["enable_metrics"] is False and "contact_url" in c["general"]
for e in c["engines"]:
    base = e["name"].rsplit(" (", 1)[0]
    ok &= isinstance(e.get("gn_frei"), bool) and e["inactive"] is False and bool(re.search(r" \((us|fr|de|gb|gr|sg|cz|kr|ru|sitz unbekannt)\)$", e["name"]))
    ok &= e["engine"] not in ("mojeek", "startpage", "marginalia", "piratebay", "annas_archive", "seekninja", "duckduckgo_web", "magnific", "lingva", "translated", "dictzone", "mozhi")
    ok &= not ({"files", "translate", "onions"} & set(e["categories"]))
    if not e["gn_frei"]:
        ok &= e["disabled"] is True
    if e["name"].endswith("(us)") and e["engine"] not in ("wikipedia", "wikidata"):
        ok &= e["disabled"] is True
    if e["engine"] in ("bing_images", "bing_videos", "duckduckgo") or e["categories"] == ["social media"]:
        ok &= e["gn_frei"] is False
sys.exit(0 if ok else 1)
PY

# ---------------- Modul
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
SEARCH_BASE=$T/opt/searxng; SEARCH_CONF_DIR=$T/etc-gn/gn-search; SEARCH_STATE=$T/var/ghostnode-search; SEARCH_ENV=$CONF_DIR/search-tor.env
SEARCH_UNIT_DIR=$T/systemd; SEARCH_NGINX_DIR=$T/nginx; SEARCH_LE_LIVE=$T/le; SEARCH_ACME=$T/acme; SEARCH_WEB_SOCK=$T/php.sock; SEARCH_FREE_DIR=$T
mkdir -p "$T/opt" "$SEARCH_UNIT_DIR" "$T/web/tools" "$T/web/inc/modules"; : > "$T/php.sock"
: > "$T/web/search-gate.php"; : > "$T/web/tools/suche-tor.php"; : > "$T/web/inc/modules/ghostsearch.php"
WEB_DIR=$T/web; APP_USER=ghostnode; DOMAIN=example.org; HAS_SYSTEMD=1; FRONT=nginx; NO_TLS=0; LE_EMAIL=x@example.invalid; ARGS=()
GN_MOD_DIR=$REPO/server/module
eval "$(root_func save_kv)"
eval "$(sed -n '/^SEARCH_[A-Z0-9_]*=/p' "$GN_MOD_DIR/85-search.sh" | grep -E '^SEARCH_(COMMIT|REQ_SHA256|PORT|USER|UNIT=|NAME|NFT|REPO)')"
eval "$(root_block search)"
declare -F cmd_search search_install search_nginx_conf search_unit_text search_nft_text search_remove >/dev/null; t $(( $? == 0 )) "gn-search-Block gefunden"
[[ "$SEARCH_COMMIT" =~ ^[0-9a-f]{40}$ ]] && [ "$(sha256sum < "$REPO/server/searxng/requirements.txt" | cut -d' ' -f1)" = "$SEARCH_REQ_SHA256" ]; t $(( $? == 0 )) "Commit und Abhängigkeiten fest"
[ "$SEARCH_PORT" = 18190 ]; t $(( $? == 0 )) "Port 18190"
! grep -rl '18190' "$REPO/server/module" "$REPO/server/lib" | grep -v '85-search.sh' >/dev/null; t $(( $? == 0 )) "Port nur von GhostSearch"
grep -q -- '--require-hashes --only-binary=:all:' "$GN_MOD_DIR/85-search.sh"; t $(( $? == 0 )) "pip nur mit Prüfsummen"

OUT=$T/out.log; LOG=$T/cmd.log; : > "$OUT"; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }; svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; gn_path_traverse() { :; }
need_port() { echo "need_port $*" >> "$LOG"; }; is_active() { return 0; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; install_quiet() { :; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }; want() { return 0; }; sleep() { :; }; rand() { printf 'A%.0s' $(seq 1 "$1"); }
DNS=1; dns_ok() { [ "$DNS" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; case "$*" in *certonly*) mkdir -p "$SEARCH_LE_LIVE/search.example.org"; echo x > "$SEARCH_LE_LIVE/search.example.org/fullchain.pem"; echo x > "$SEARCH_LE_LIVE/search.example.org/privkey.pem" ;; esac; }
nginx() { case "$1" in -V) echo '--with-http_auth_request_module --with-http_sub_module' >&2 ;; *) return 0 ;; esac; }
nft() { echo "nft $*" >> "$LOG"; return 0; }
HEALTH=1
curl() { case "$*" in *"/healthz"*) [ "$HEALTH" = 1 ] && echo OK; return 0 ;; *) echo "curl $*" >> "$LOG" ;; esac; }
git() {   # Attrappe: „fetch“ merkt sich den Commit, „rev-parse“ gibt ihn zurück
    case "$*" in
        *" fetch "*) echo "${@: -1}" > "$2/.commit" ;;
        *" rev-parse HEAD") cat "$2/.commit" ;;
    esac; echo "git $*" >> "$LOG"
}
python3() {   # Attrappe nur für venv/Versionsprüfung; alles andere echt
    case "$1 ${2:-}" in
        "-m venv") mkdir -p "$3/bin"; printf '#!/bin/sh\necho "pip $*" >> "%s"\n' "$LOG" > "$3/bin/pip"; printf '#!/bin/sh\nexit 0\n' > "$3/bin/python"; printf '#!/bin/sh\n' > "$3/bin/granian"; chmod +x "$3/bin/"* ;;
        "-c import sys; sys.exit"*|"-c import ensurepip"*) return 0 ;;
        *) command python3 "$@" ;;
    esac
}

( ARGS=(); search_install ) > "$T/stdout" 2>&1; t $(( $? == 0 )) "install läuft durch ($(head -3 "$T/stdout"; grep DIE "$OUT"))"
V=$SEARCH_BASE/${SEARCH_COMMIT:0:12}
[ -f "$V/.fertig" ] && [ "$(readlink "$SEARCH_BASE/current")" = "$V" ] && [ -f "$V/gn_search.py" ] && [ -f "$V/sperre.py" ] && [ -f "$V/sperrliste.json" ] && [ -f "$V/gs.css" ]; t $(( $? == 0 )) "Version je Commit, Verweis current, Suchsperre dabei"
has "$LOG" 'pip install -q --disable-pip-version-check --require-hashes --only-binary=:all:'; t $(( $? == 0 )) "Abhängigkeiten mit --require-hashes"
C=$SEARCH_CONF_DIR/settings.yml
[ "$(stat -c %a "$C")" = 640 ] && ! grep -q '@SECRET@\|@HOST@\|@SITE@' "$C" && grep -q 'base_url: "https://search.example.org/"' "$C" && grep -q 'contact_url: "https://example.org/impressum.php"' "$C"; t $(( $? == 0 )) "settings.yml 0640, Platzhalter ersetzt, Impressum als Kontakt"
! grep -qi '@example\|mailto' "$C"; t $(( $? == 0 )) "keine E-Mail-Adresse in den Einstellungen"
E=$SEARCH_ENV; [ "$(stat -c %a "$E")" = 640 ] && grep -q "^GS_HOST='search.example.org'" "$E" && grep -q "^GS_KEY='A\{64\}'" "$E" && has "$LOG" "chown root:ghostnode $E.neu"; t $(( $? == 0 )) "search-tor.env 0640 root:ghostnode"

U=$SEARCH_UNIT_DIR/ghostnode-search.service
W=$SEARCH_UNIT_DIR/ghostnode-search-wacht.service
grep -qx 'After=network-online.target nftables.service' "$U" && grep -qx 'PartOf=nftables.service' "$U" && grep -q '^Wants=.*ghostnode-search-wacht.service' "$U"; t $(( $? == 0 )) "Unit hängt an nftables und am Wächter"
WS=$SEARCH_CONF_DIR/wacht.sh
grep -qx 'BindsTo=ghostnode-search.service' "$W" && grep -qF "/bin/sh $WS;" "$W" && sh -n "$WS"; t $(( $? == 0 )) "Wächter-Unit ruft sein Skript"
# das Wächter-Skript echt ausgeführt (nft/systemctl als Skripte): vorhanden → nichts, fehlt → laden, Laden scheitert → stoppen
( mkdir -p "$T/wbin"; cat > "$T/wbin/nft" <<'SH'
#!/bin/sh
echo "nft $*" >> "$WLOG"
case "$1" in list) [ -f "$WDIR/da" ] && echo 'meta skuid 999 oifname "lo" reject' ;; -f) [ ! -f "$WDIR/kaputt" ] ;; esac
SH
  printf '#!/bin/sh\necho "systemctl $*" >> "$WLOG"\n' > "$T/wbin/systemctl"; chmod +x "$T/wbin/"*
  unset -f nft systemctl; export PATH="$T/wbin:$PATH" WLOG=$T/w.log WDIR=$T/wbin; search_watch_script | sed "s#^[^ #]*/nft #nft #; s# [^ ]*/nft -f# nft -f#" > "$T/w.sh"
  : > "$WLOG"; : > "$T/wbin/da"; sh "$T/w.sh"; [ "$(grep -c . "$WLOG")" = 1 ] || exit 1
  rm "$T/wbin/da"; : > "$WLOG"; sh "$T/w.sh"; grep -q '^nft -f ' "$WLOG" && ! grep -q '^systemctl' "$WLOG" || exit 2
  : > "$T/wbin/kaputt"; : > "$WLOG"; sh "$T/w.sh"; grep -q '^systemctl stop --no-block ghostnode-search.service' "$WLOG" || exit 3 ); t $(( $? == 0 )) "Wächter-Skript: zu statt offen"
# Startbefehl nach dem Umbenennen: echtes venv (echte Shebangs/Verweise), Aufruf genau wie in der Unit
( R=$T/reloc; command python3 -m venv --without-pip "$R/v.neu/venv" || exit 1
  sp=$(echo "$R"/v.neu/venv/lib/python*/site-packages); mkdir -p "$sp/granian"; : > "$sp/granian/__init__.py"
  printf 'import sys\nprint("gestartet", sys.prefix)\n' > "$sp/granian/__main__.py"
  printf '#!%s/v.neu/venv/bin/python\nprint(1)\n' "$R" > "$R/v.neu/venv/bin/granian"; chmod +x "$R/v.neu/venv/bin/granian"
  mv "$R/v.neu" "$R/v"; ln -s "$R/v" "$R/current"
  SEARCH_BASE=$R; line=$(search_unit_text | sed -n 's/^ExecStart=//p'); read -r -a argv <<< "$line"
  [ "${argv[1]} ${argv[2]}" = '-m granian' ] || exit 2
  out=$("${argv[@]}") || exit 3; [ "$out" = "gestartet $R/current/venv" ] || exit 4
  "$R/current/venv/bin/granian" >/dev/null 2>&1 && exit 5; exit 0 ); t $(( $? == 0 )) "Startbefehl läuft nach dem Umbenennen (das Start-Skript mit Shebang täte es nicht)"
Q=$V/quellcode
ok_q=1; for f in gn_search.py sperre.py sperrliste.json settings.yml gs.css katalog.py requirements.txt; do cmp -s "$Q/$f" "$REPO/server/searxng/$f" && grep -q "/_gn/quellcode/$f" "$Q/index.html" || ok_q=0; done
[ "$ok_q" = 1 ] && grep -q '@SECRET@' "$Q/settings.yml"; t $(( $? == 0 )) "Quellcode-Angebot vollständig, ohne Schlüssel"
for l in 'User=gn-search' 'StandardOutput=null' 'StandardError=null' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'CapabilityBoundingSet=' 'MemoryMax=400M' 'LimitCORE=0'; do grep -qxF "$l" "$U"; t $(( $? == 0 )) "Unit: $l"; done
grep -q -- '--host 127.0.0.1 --port 18190' "$U" && grep -q -- '--no-access-log --no-log' "$U"; t $(( $? == 0 )) "nur 127.0.0.1, keine Protokolle"
grep -q '^ExecStartPre=+.* -f .*search.nft$' "$U"; t $(( $? == 0 )) "Netz-Sperre vor jedem Start (sonst startet der Dienst nicht)"
N=$SEARCH_CONF_DIR/search.nft
has "$N" 'meta skuid "gn-search" oifname "lo" reject' && has "$N" '169.254.0.0/16' && has "$N" 'fc00::/7' && has "$N" 'udp dport 53 accept'; t $(( $? == 0 )) "nft: Loopback/private Netze gesperrt, DNS erlaubt"
[ "$(grep -n 'ct state established' "$N" | cut -d: -f1)" -lt "$(grep -n 'oifname "lo"' "$N" | cut -d: -f1)" ]; t $(( $? == 0 )) "nft: Antworten an nginx bleiben möglich"
command -v nft >/dev/null 2>&1; if [ "$(type -t nft)" = function ] && [ -x /usr/sbin/nft ] && [ "$(id -u)" = 0 ]; then
    sed 's/"gn-search"/"root"/' "$N" > "$T/nft.chk"; command nft -c -f "$T/nft.chk" >/dev/null 2>&1; t $(( $? == 0 )) "nft: Regeln syntaktisch gültig"; fi

NG=$SEARCH_NGINX_DIR/sites-enabled/ghostnode-search.conf
has "$NG" "add_header Content-Security-Policy \"default-src 'none'; script-src 'self';" && has "$NG" "frame-ancestors 'none'"; t $(( $? == 0 )) "nginx: CSP auf der Such-Adresse"
[ "$(grep -c 'access_log off;' "$NG")" -ge 2 ] && [ "$(grep -c 'error_log /dev/null crit;' "$NG")" = 2 ] && ! grep -q 'access_log /' "$NG"; t $(( $? == 0 )) "nginx: keine Protokolle"
has "$NG" 'auth_request /_gn_tor/pruefen;' && has "$NG" 'auth_request /_gn_tor/suche;' && has "$NG" 'error_page 401 = @gn_tor_anmelden;'; t $(( $? == 0 )) "nginx: Tor vor allem, Suchen werden gezählt"
[ "$(grep -c 'auth_request off;' "$NG")" = 3 ]; t $(( $? == 0 )) "nginx: nur Einlass, Anmelde- und Grenz-Seite ohne Tor"
! grep -q 'include fastcgi_params' "$NG" && grep -q 'fastcgi_param REQUEST_URI /_gn_tor;' "$NG" && [ "$(grep -c 'fastcgi_param QUERY_STRING \$args;' "$NG")" = 1 ]; t $(( $? == 0 )) "nginx: Tor bekommt nie Adresse oder Suchbegriff (nur beim Einlass das Ticket)"
! grep -q 'fastcgi_pass_request_body on' "$NG" && grep -q 'fastcgi_pass_request_body off;' "$NG"; t $(( $? == 0 )) "nginx: Tor bekommt keinen Anfrage-Inhalt"
[ "$(grep -c 'proxy_set_header X-GN-Voll \$gn_voll;' "$NG")" = "$(grep -c 'proxy_pass http://127.0.0.1:18190;' "$NG")" ]; t $(( $? == 0 )) "nginx: Kopf des Besuchers wird überall überschrieben"
has "$NG" 'return 301 https://$host/;' && has "$NG" 'proxy_set_header X-Forwarded-For 127.0.0.1;' && has "$NG" 'limit_req zone=gn_search'; t $(( $? == 0 )) "nginx: Umleitung ohne Abfrage, keine Besucher-IP, Bremse"
search_nginx_conf search.example.org 0 > "$T/notls.conf"; ! grep -q proxy_pass "$T/notls.conf" && grep -q 'return 503' "$T/notls.conf"; t $(( $? == 0 )) "ohne Zertifikat nur 503"

# Schlüssel bleibt beim Update; falsche Abhängigkeits-Datei → nichts
K1=$(cat "$SEARCH_CONF_DIR/secret"); rand() { printf 'B%.0s' $(seq 1 "$1"); }
( ARGS=(); search_install ) >/dev/null 2>&1; [ "$(cat "$SEARCH_CONF_DIR/secret")" = "$K1" ] && grep -q "^GS_KEY='A\{64\}'" "$E"; t $(( $? == 0 )) "Update behält die Schlüssel"
( SEARCH_REQ_SHA256=$(printf '0%.0s' {1..64}); ARGS=(); search_preflight ) >/dev/null 2>&1; t $(( $? != 0 )) "geänderte Abhängigkeiten ohne neue Prüfsumme → Abbruch"
( SEARCH_COMMIT=$(printf 'c%.0s' {1..40}); git() { case "$*" in *" rev-parse HEAD") echo deadbeef ;; esac; }; search_build ) >/dev/null 2>&1; t $(( $? != 0 )) "anderer Stand als der feste Commit → Abbruch"
[ ! -e "$SEARCH_BASE/$(printf 'c%.0s' {1..12})" ]; t $(( $? == 0 )) "… ohne etwas abzulegen"

# Versionswechsel, der nicht startet → zurück
: > "$OUT"
( SEARCH_COMMIT=$(printf 'd%.0s' {1..40}); HEALTH=0; ARGS=(); curl() { case "$*" in *healthz*) [ "$(readlink "$SEARCH_BASE/current")" = "$V" ] && echo OK ;; esac; return 0; }; search_install ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && [ "$(readlink "$SEARCH_BASE/current")" = "$V" ] && grep -q 'zurück auf' "$OUT"; t $(( $? == 0 )) "Rückweg auf die vorige Version"

# Rückweg auch bei gleichem Commit: eigene Datei + Unit + Einstellungen zurück, Suchsperre bleibt neu
cp "$U" "$T/unit.gut"; echo '# guter Stand' >> "$V/gn_search.py"; echo '# alte Sperre' > "$V/sperre.py"; : > "$OUT"
( ARGS=(); curl() { case "$*" in *healthz*) grep -q '# guter Stand' "$V/gn_search.py" && echo OK ;; esac; return 0; }; search_install ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && grep -q '# guter Stand' "$V/gn_search.py" && cmp -s "$V/sperre.py" "$REPO/server/searxng/sperre.py" && cmp -s "$U" "$T/unit.gut" && grep -q 'zurück auf den vorigen' "$OUT"; t $(( $? == 0 )) "Rückweg bei gleicher Commit-Nummer"
( ARGS=(); search_install ) >/dev/null 2>&1; [ ! -e "$SEARCH_BASE/.vorher" ] && cmp -s "$V/gn_search.py" "$REPO/server/searxng/gn_search.py"; t $(( $? == 0 )) "gesundes Update: neue Dateien, kein Rest"
: > "$SEARCH_CONF_DIR/benutzer-angelegt"; id() { [ "$1 ${2:-}" = "-u gn-search" ] && return 0; command id "$@"; }; userdel() { echo "userdel $*" >> "$LOG"; }

# Aufräumen, Befehl, Zustand
printf '{"qwant (fr)": {"ok": 1700000000}}' > "$T/state.json"
: > "$OUT"; ( ARGS=(check); cmd_search ) >/dev/null 2>&1; has "$OUT" 'Netz-Sperre aktiv'; t $(( $? == 0 )) "check meldet Netz-Sperre"
! grep -q 'curl .*search?q\|-d q=' "$LOG"; t $(( $? == 0 )) "check und install stellen nie Suchanfragen"
( ARGS=(quatsch); cmd_search ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl"
( ARGS=(remove); search_remove </dev/null ) >/dev/null 2>&1; t $(( $? != 0 )) "remove ohne Bestätigung bricht ab"
( ARGS=(remove --ja); cmd_search ) >/dev/null 2>&1; t $(( $? == 0 )) "remove läuft"
[ ! -e "$SEARCH_ENV" ] && [ ! -e "$SEARCH_BASE" ] && [ ! -e "$SEARCH_CONF_DIR" ] && [ ! -e "$NG" ] && [ ! -e "$U" ] && has "$LOG" 'nft delete table inet ghostnode_search'; t $(( $? == 0 )) "alles weg (Tor-Schlüssel zuerst)"
[ ! -e "$W" ] && has "$LOG" 'userdel gn-search'; t $(( $? == 0 )) "remove: Wächter weg, selbst angelegter Benutzer entfernt"
grep -q 'if search_installed; then ( search_install ) || warn' "$RSRC"; t $(( $? == 0 )) "„ghostnode update“ nur wenn eingerichtet, Fehler stoppen nichts"

echo "search_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
