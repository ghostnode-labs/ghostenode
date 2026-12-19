#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die 📜 Regel-Zentrale auf dem Server: Block „gn-regeln“ (server/module/73-regeln.sh) und Block „gn-regeln-agent“ (Agent).
# Nur Attrappen: kein Docker, kein Mastodon, kein Pixelfed, keine Webseite; GhostChat über eine kleine Attrappe der Matrix-Schnittstelle (127.0.0.1).
# Prüft: Einbindung + Hilfe, Agent (feste Befehlsform, 🔞 nur RootAdmin/Besitzerin), strenge Prüfung des Exports (Form, Grenzen, 18+-Kennzeichen
# passt zum Ziel – nie 18+ an ein jugendfreies Ziel), Regeltext nie in argv (nur stdin), gespeicherte Pixelfed-/Darkroom-Liste (0600) mit
# Registrierungs-Hinweis/Schutzsätzen, Not-Aus, GhostChat: Regel-Raum nur jugendfrei, 🔞-Regeln nur in Räumen mit Kennzeichen + Ausschluss-Liste,
# Syntax der eingebetteten PHP-/Ruby-/Python-Programme. Aufruf: bash tools/tests/regeln_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); [ -n "${KEEP:-}" ] || trap 'rm -rf "$T"; [ -n "${MOCKPID:-}" ] && kill "$MOCKPID" 2>/dev/null' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { [ -n "${VERBOSE:-}" ] && echo "· $2"; if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

# ---- Einbindung
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 73-regeln.sh)"
grep -q '^gn_modul_ok 73-regeln.sh && \. "\$GN_MOD_DIR/73-regeln.sh"' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
grep -qE 'regeln\) declare -F rz_cmd .*rz_cmd mastodon' "$RSRC"; t $(( $? == 0 )) "ghostnode mastodon regeln → rz_cmd"
grep -qE 'regeln\) declare -F rz_cmd .*rz_cmd pixelfed' "$RSRC"; t $(( $? == 0 )) "ghostnode pixelfed regeln → rz_cmd"
grep -qE 'regeln\) declare -F rz_cmd .*dr_run rz_cmd darkroom' "$RSRC"; t $(( $? == 0 )) "ghostnode darkroom regeln → rz_cmd in dr_run"
grep -qE 'regeln\) declare -F rz_cmd .*rz_cmd matrix "\$\{ARGS\[1\]:-\}"' "$RSRC"; t $(( $? == 0 )) "ghostnode matrix regeln sfw|18 → rz_cmd"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'Regeln aus der Regel-Zentrale' <<<"$HELP" && grep -q 'matrix regeln sfw|18' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt die Befehle (deutsch)"

# ---- Agent: feste Befehlsform, 🔞 nur RootAdmin/Besitzerin
root_agent_body > "$T/agent_body.py"; { echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
cat > "$T/agent_rz.py" <<'PYT'
import sys, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
sa = lambda arg: (lambda r: 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:])))(a.special_action('regeln', arg))
for g in ['mastodon', 'pixelfed', 'darkroom', 'matrix sfw', 'matrix 18']: print('G|%s|%s' % (g, sa(g)))
bad = ['', 'matrix', 'webseite', 'discord', 'mastodon ', ' mastodon', 'mastodon;id', 'matrix 18 x', 'matrix  18', 'Mastodon', 'darkroom --help', 'pixelfed\nid']
print('BAD', sum(1 for b in bad if sa(b) != 'ERR'), len(bad))
a.superuser_ok = lambda by: (by == 'chefin', ''); a.approvers = lambda: ('aus', {}); a.admin_ok = lambda act, arg, otp: (True, ''); a.approval_check = lambda *x: (True, 'ok')
ja = lambda arg, by, appr=None: a.job_allowed('regeln', arg, by, '123456', appr, '0123456789abcdef')[0]
print('SU', ja('darkroom', 'chefin'), ja('matrix 18', 'chefin'), ja('mastodon', 'chefin'))
print('ADM', ja('mastodon', 'admin2'), ja('pixelfed', 'admin2'), ja('matrix sfw', 'admin2'), ja('darkroom', 'admin2'), ja('matrix 18', 'admin2'), ja('darkroom', 'admin2', {'rid': 'x'}), ja('kaputt', 'admin2'))
print('SUONLY', a.su_only('regeln', 'darkroom'), a.su_only('regeln', 'mastodon'))
PYT
o=$(python3 -I "$T/agent_rz.py" "$T" 2>&1)
is "$(grep '^G|' <<<"$o" | tr '\n' ';')" "G|mastodon|/x mastodon regeln;G|pixelfed|/x pixelfed regeln;G|darkroom|/x darkroom regeln;G|matrix sfw|/x matrix regeln sfw;G|matrix 18|/x matrix regeln 18;" "Agent: Ziel → bash ROOT_SCRIPT DIENST regeln (einzelne Argumente)"
is "$(grep '^BAD' <<<"$o")" "BAD 0 12" "Agent: fremde/kaputte Ziele → Fehler, nie ausgeführt"
is "$(grep '^SU ' <<<"$o")" "SU True True True" "Agent: RootAdmin/Besitzerin darf alle Ziele"
is "$(grep '^ADM' <<<"$o")" "ADM True True True False False False False" "Agent: normaler Admin (Server-Code) nur jugendfreie Ziele – 🔞 nie, auch nicht mit Freigabe"
is "$(grep '^SUONLY' <<<"$o")" "SUONLY False False" "Agent: kein RootAdmin-Auftrag im Sinne der Geräte-Freigabe (keine Freigabe-Schleife für die Besitzerin)"

# ---- Block laden, Umgebung nachbilden
eval "$(root_block regeln)"
python3() { printf 'PY %s\n' "$*" >> "${ARGV:-/dev/null}"; command python3 "$@"; }   # Prozessliste nachbilden: jedes argv von python3 mitschreiben
declare -F rz_cmd rz_py rz_export rz_mastodon rz_pixelfed rz_matrix >/dev/null; t $(( $? == 0 )) "Block gn-regeln gefunden"
OUT=$T/out.log; : > "$OUT"
die() { echo "DIE $*" >> "$OUT"; exit 1; }; warn() { echo "WARN $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }
want() { [ "$1" = web ]; }
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/regeln.php"; APP_USER=nobody
MARK="GEHEIM18-$RANDOM$RANDOM"
EXPORTS=$T/exports; mkdir -p "$EXPORTS"; MELD=$T/meld.log; : > "$MELD"; ARGV=$T/argv.log; : > "$ARGV"
rz_web() {   # Attrappe des Web-Werkzeugs: export ZIEL → Datei; gemeldet → Protokoll (stdin = Meldung)
    shift 3   # timeout 60 php
    local tool=$1 cmd=$2; shift 2
    echo "WEB $cmd $*" >> "$ARGV"
    case "$cmd" in
        export) cat "$EXPORTS/$1.json" 2>/dev/null || return 1 ;;
        gemeldet) echo "$* | $(cat)" >> "$MELD" ;;
    esac
}
H=$(printf 'a%.0s' $(seq 1 64))
mk_export() {   # mk_export ZIEL R18 RULES-JSON [ok]
    printf '{"v":1,"ziel":"%s","r18":%s,"ok":%s,"fehler":[],"hash":"%s","stand":"18.12.2026","rules":%s}' "$1" "$2" "${4:-true}" "$H" "$3" > "$EXPORTS/$1.json"
}

# ---- Prüfung des Exports (rz_py check)
chk() { printf '%s' "$2" | rz_py check "$1" >/dev/null 2>&1; echo $?; }
mk_export mastodon false '[{"text":"Respekt","hint":""}]'
is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 0 "Export GhostSocials gültig"
mk_export mastodon true '[{"text":"Respekt","hint":""}]'
is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "18+-Kennzeichen an jugendfreiem Ziel → abgelehnt (nie 18+ an GhostSocials)"
mk_export pixelfed true '["Regel eins"]'; is "$(chk pixelfed "$(cat "$EXPORTS/pixelfed.json")")" 1 "18+-Kennzeichen an GhostPictures → abgelehnt"
mk_export matrix true '{"title":"x","text":"y","html":"z"}'; is "$(chk matrix "$(cat "$EXPORTS/matrix.json")")" 1 "18+-Kennzeichen an GhostChat-Regel-Raum → abgelehnt"
mk_export darkroom false '["Regel eins"]'; is "$(chk darkroom "$(cat "$EXPORTS/darkroom.json")")" 1 "jugendfreier Export an das 🔞-Ziel (Verwechslung) → abgelehnt"
mk_export mastodon false "[{\"text\":\"$(printf 'x%.0s' $(seq 1 301))\",\"hint\":\"\"}]"; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "GhostSocials: über 300 Zeichen → abgelehnt"
mk_export pixelfed false "[$(for i in $(seq 1 31); do printf '"Regel %02d",' "$i"; done | sed 's/,$//')]"; is "$(chk pixelfed "$(cat "$EXPORTS/pixelfed.json")")" 1 "GhostPictures: 31 Regeln → abgelehnt"
mk_export pixelfed false '["kurz"]'; is "$(chk pixelfed "$(cat "$EXPORTS/pixelfed.json")")" 1 "GhostPictures: unter 5 Zeichen → abgelehnt"
mk_export pixelfed false '["Regel\u0007 eins"]'; is "$(chk pixelfed "$(cat "$EXPORTS/pixelfed.json")")" 1 "Steuerzeichen → abgelehnt"
mk_export mastodon false '[{"text":"Respekt","hint":""}]' false; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "Webseite meldet Grenzfehler (ok=false) → abgelehnt"
is "$(chk mastodon '{"v":1,"ziel":"pixelfed","r18":false,"ok":true,"hash":"'"$H"'","rules":["Regel eins"]}')" 1 "Export für ein anderes Ziel → abgelehnt"
is "$(chk mastodon 'kaputt')" 1 "kein JSON → abgelehnt"
# Übersetzungen (Mastodon RuleTranslation): nur en/fr/ja, text 1–300
mk_export mastodon false '[{"text":"Respekt","hint":"","translations":{"en":{"text":"Respect","hint":"x"},"ja":{"text":"敬意"}}}]'
is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 0 "GhostSocials: Übersetzungen en/ja gültig"
is "$(printf '%s' "$(cat "$EXPORTS/mastodon.json")" | rz_py check mastodon | python3 -I -c 'import json,sys; r=json.load(sys.stdin)["rules"][0]["translations"]; print(sorted(r), r["ja"]["hint"])')" "['en', 'ja'] " "Übersetzungen werden durchgereicht (hint ergänzt)"
mk_export mastodon false '[{"text":"Respekt","hint":"","translations":{"es":{"text":"Respeto"}}}]'; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "GhostSocials: unbekannte Sprache → abgelehnt"
mk_export mastodon false '[{"text":"Respekt","hint":"","translations":{"de":{"text":"Respekt"}}}]'; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "GhostSocials: de als Übersetzung → abgelehnt"
mk_export mastodon false "[{\"text\":\"Respekt\",\"hint\":\"\",\"translations\":{\"en\":{\"text\":\"$(printf 'x%.0s' $(seq 1 301))\"}}}]"; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "GhostSocials: Übersetzung über 300 Zeichen → abgelehnt"
mk_export mastodon false '[{"text":"Respekt","hint":"","translations":{"en":{"text":"","hint":""}}}]'; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "GhostSocials: leere Übersetzung → abgelehnt"
mk_export mastodon false '[{"text":"Respekt","hint":"","translations":["en"]}]'; is "$(chk mastodon "$(cat "$EXPORTS/mastodon.json")")" 1 "GhostSocials: Übersetzungen keine Liste"

# ---- GhostSocials (Mastodon): Text nur über stdin
mstdn_installed() { true; }; mstdn_load() { :; }; MSTDN_LOG=$T/mstdn.log
mstdn_rails_in() { printf '%s\n' "$*" >> "$ARGV"; cat > "$T/mstdn.stdin"; echo "GNRZ=${MOCK_RZ:-ok}"; }
mk_export mastodon false "[{\"text\":\"Respekt $MARK-SFW\",\"hint\":\"Hinweis\"}]"
: > "$OUT"; : > "$MELD"
( rz_cmd mastodon ); rc=$?
t $(( rc == 0 )) "ghostnode mastodon regeln läuft (rc=$rc)"
grep -q "\"text\": \"Respekt $MARK-SFW\"" "$T/mstdn.stdin" && ! grep -q "$MARK" "$ARGV"; t $(( $? == 0 )) "Regeltext nur über stdin, nie in argv"
grep -q "OK GhostSocials: Regeln übernommen" "$OUT" && grep -q "^mastodon $H ok | $" "$MELD"; t $(( $? == 0 )) "Ergebnis ok → an die Webseite gemeldet"
MOCK_RZ=same; : > "$OUT"; : > "$MELD"; ( rz_cmd mastodon ); grep -q "^mastodon $H same" "$MELD" && grep -q 'unverändert' "$OUT"; t $(( $? == 0 )) "unverändert → „same“ gemeldet"
MOCK_RZ=fehler:eingabe; : > "$OUT"; : > "$MELD"; ( rz_cmd mastodon ); rc=$?
t $(( rc != 0 )) "Fehler in Mastodon → Rückgabe ≠ 0"; grep -q "^mastodon $H fehler | fehler:eingabe" "$MELD"; t $(( $? == 0 )) "Fehler → an die Webseite gemeldet (Text über stdin)"
unset MOCK_RZ
mk_export mastodon true "[{\"text\":\"$MARK\",\"hint\":\"\"}]"; : > "$OUT"; : > "$T/mstdn.stdin"
( rz_cmd mastodon ); rc=$?
t $(( rc != 0 )) "18+-Export an GhostSocials → Abbruch"; [ ! -s "$T/mstdn.stdin" ] && grep -q 'DIE GhostSocials: Regeln der Webseite nicht lesbar oder ungültig' "$OUT"; t $(( $? == 0 )) "… und Mastodon wird nie aufgerufen"

# ---- GhostPictures / GhostStrip (Pixelfed): gespeicherte Liste 0600, Hinweis/Schutzsätze, Not-Aus, stdin
pxf_installed() { true; }; pxf_load() { :; }; PXF_DIR=$T/pxf; mkdir -p "$PXF_DIR"; : > "$PXF_DIR/artisan"; PXF_HOME=$T/pxfhome; mkdir -p "$PXF_HOME"; PXF_LOG=$T/pxf.log
PXF_LABEL=Pixelfed; PXF_CMD=pixelfed; PXF_ID=pixelfed
PXF_RULE_REG_PRUEFUNG='Hinweis Prüfung'; PXF_RULE_REG_OFFEN='Hinweis offen'
DR_RULES_FIXED='["Nur volljährige Personen – fest.","Nur mit Einverständnis – fest."]'; DR_RULE_REG='DR Hinweis Prüfung'; DR_RULE_REG_OFFEN='DR Hinweis offen'
MOCK_REG=pruefung; pxf_reg() { echo "$MOCK_REG"; }
pxf_php_boot_in() { printf '%s\n' "$*" | tr '\n' ' ' >> "$ARGV"; echo >> "$ARGV"; cat > "$T/pxf.stdin"; echo "GNRZ=ok"; }
mk_export pixelfed false '["Regel eins (jugendfrei)","Regel zwei (jugendfrei)"]'
: > "$OUT"; : > "$MELD"; : > "$ARGV"
( rz_cmd pixelfed ); rc=$?
t $(( rc == 0 )) "ghostnode pixelfed regeln läuft (rc=$rc)"
is "$(stat -c '%a' "$CONF_DIR/regeln-pixelfed.json" 2>/dev/null)" 600 "gespeicherte Liste 0600"
is "$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["rules"])' "$T/pxf.stdin" 2>/dev/null)" "['Regel eins (jugendfrei)', 'Regel zwei (jugendfrei)', 'Hinweis Prüfung']" "GhostPictures: Regeln + Hinweis zur Registrierung (über stdin)"
! grep -q 'Regel eins' "$ARGV"; t $(( $? == 0 )) "Regeltext nicht in argv"
grep -q "^pixelfed $H ok" "$MELD"; t $(( $? == 0 )) "an die Webseite gemeldet"
MOCK_REG=aus; is "$(rz_pxf_list pixelfed)" '["Regel eins (jugendfrei)", "Regel zwei (jugendfrei)"]' "Registrierung aus → kein Hinweis"
chmod 644 "$CONF_DIR/regeln-pixelfed.json"; rz_pxf_stored pixelfed >/dev/null; t $(( $? != 0 )) "unsichere Rechte der gespeicherten Liste → nicht benutzt (eingebaute Regeln gelten)"
chmod 600 "$CONF_DIR/regeln-pixelfed.json"
: > "$T/pxf.stdin"; ( rz_pxf_reapply ); t $(( $? == 0 )) "erneut setzen aus pxf_settings (rz_pxf_reapply)"; grep -q 'Regel zwei' "$T/pxf.stdin"; t $(( $? == 0 )) "… über stdin"
# Darkroom (dr_run setzt PXF_ID=darkroom)
mk_export darkroom true "[\"Regel 18 eins $MARK\",\"Schutzsatz von der Webseite\"]"
PXF_ID=darkroom; PXF_LABEL=Darkroom; PXF_CMD=darkroom; MOCK_REG=offen
: > "$OUT"; : > "$MELD"
( rz_cmd darkroom ); rc=$?
t $(( rc == 0 )) "ghostnode darkroom regeln läuft (rc=$rc)"
is "$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["rules"])' "$T/pxf.stdin" 2>/dev/null)" "['DR Hinweis offen', 'Regel 18 eins $MARK', 'Schutzsatz von der Webseite', 'Nur volljährige Personen – fest.', 'Nur mit Einverständnis – fest.']" \
    "GhostStrip: Hinweis + 18+-Regeln + feste Schutzsätze des Servers"
grep -q "^darkroom $H ok" "$MELD"; t $(( $? == 0 )) "Darkroom: gemeldet"
! grep -q "$MARK" "$ARGV"; t $(( $? == 0 )) "Darkroom: 18+-Regeltext nie in argv (auch nicht als Argument von python3)"
python3 -I -c 'import json,sys; l=json.load(open(sys.argv[1])); sys.exit(0 if not any("GEHEIM18" in x for x in l) else 1)' "$CONF_DIR/regeln-pixelfed.json"; t $(( $? == 0 )) "18+-Regeln landen nie in der Liste von GhostPictures"
python3 -I -c 'import json; json.dump(["R%02d Regel" % i for i in range(29)], open("'"$CONF_DIR"'/regeln-darkroom.json", "w"))'; chmod 600 "$CONF_DIR/regeln-darkroom.json"
rz_pxf_list darkroom >/dev/null; t $(( $? != 0 )) "Darkroom: mehr als 30 mit festen Schutzsätzen → Fehler (Schutzsätze fallen nie weg)"
python3 -I -c 'import json; json.dump(["R%02d Regel" % i for i in range(28)], open("'"$CONF_DIR"'/regeln-darkroom.json", "w"))'
is "$(rz_pxf_list darkroom | python3 -I -c 'import json,sys; l=json.load(sys.stdin); print(len(l), l[0], l[-1])')" "30 R00 Regel Nur mit Einverständnis – fest." "Darkroom: ohne Platz fällt nur der Hinweis weg"
touch "$PXF_HOME/panik-down"; : > "$OUT"; : > "$T/pxf.stdin"
( rz_cmd darkroom ); rc=$?
t $(( rc != 0 )) "Darkroom-Not-Aus → Abbruch"; [ ! -s "$T/pxf.stdin" ] && grep -q 'Not-Aus' "$OUT"; t $(( $? == 0 )) "… nichts gesetzt"
rm -f "$PXF_HOME/panik-down"
PXF_ID=pixelfed; PXF_LABEL=Pixelfed; PXF_CMD=pixelfed
( rz_cmd darkroom ) 2>/dev/null; t $(( $? != 0 )) "rz_cmd darkroom nur über dr_run"

# ---- Eingebettete Programme: Syntax
printf '<?php %s' "$RZ_PXF_PHP" > "$T/pxf.php"; php -l "$T/pxf.php" >/dev/null 2>&1; t $(( $? == 0 )) "PHP (Pixelfed) syntaktisch gültig"
if command -v ruby >/dev/null 2>&1; then printf '%s\n' "$RZ_MSTDN_RB" | ruby -c >/dev/null 2>&1; t $(( $? == 0 )) "Ruby (Mastodon) syntaktisch gültig"; fi
python3 -I -c 'import ast,sys; ast.parse(sys.argv[1]); ast.parse(sys.argv[2])' "$RZ_PY" "$RZ_MX_PY"; t $(( $? == 0 )) "Python (Prüfung, GhostChat) syntaktisch gültig"
# Ruby (Mastodon) mit Attrappen von Rule/RuleTranslation: Übersetzungen werden angelegt, Vergleich „same“ berücksichtigt sie
if command -v ruby >/dev/null 2>&1; then
cat > "$T/mstdn_mock.rb" <<'RBM'
require "json"
class RuleTranslation; attr_accessor :language, :text, :hint; def initialize(h) h.each { |k, v| send("#{k}=", v) } end; def self.column_names = %w[language text hint]; end
class Rule
  ALL = []
  attr_accessor :text, :hint, :priority, :deleted_at, :translations
  def initialize(h) @translations = []; h.each { |k, v| k == :translations_attributes ? (@translations = v.map { |x| RuleTranslation.new(x) }) : send("#{k}=", v) } end
  def self.column_names = %w[text hint priority deleted_at]
  def self.reflect_on_association(n) = n == :translations ? true : nil
  def self.kept = Scope.new
  def self.create!(h) r = new(h); ALL << r; r end
  def discard = (@deleted_at = Time.now)
  class Scope; def order(*) = self; def to_a = Rule::ALL.select { |r| r.deleted_at.nil? }; end
end
module ActiveRecord; class Base; def self.transaction = yield; end; end
def abort(m) = (puts m; exit 1)
seed = ENV["SEED"] == "1"
if seed then Rule.create!(text: "Respekt", hint: "", priority: 0, translations_attributes: [{ language: "en", text: "Respect", hint: "" }]) end
$stdin = StringIO.new(ENV["IN"])
eval(File.read(ENV["RB"]))
Rule::ALL.select { |r| r.deleted_at.nil? }.each { |r| puts "R " + r.text + " " + r.translations.map { |x| x.language + "=" + x.text }.join(",") }
RBM
printf '%s\n' "$RZ_MSTDN_RB" > "$T/mstdn.rb"
IN1='{"r18":false,"rules":[{"text":"Respekt","hint":"","translations":{"en":{"text":"Respect","hint":""}}}]}'
o=$(RB="$T/mstdn.rb" IN="$IN1" SEED=1 ruby -rstringio "$T/mstdn_mock.rb" 2>&1); grep -q '^GNRZ=same' <<<"$o"; t $(( $? == 0 )) "Ruby: gleiche Regel + gleiche Übersetzung → same"
IN2='{"r18":false,"rules":[{"text":"Respekt","hint":"","translations":{"en":{"text":"Respect!","hint":""},"ja":{"text":"敬意","hint":""}}}]}'
o=$(RB="$T/mstdn.rb" IN="$IN2" SEED=1 ruby -rstringio "$T/mstdn_mock.rb" 2>&1); grep -q '^GNRZ=ok' <<<"$o" && grep -q '^R Respekt en=Respect!,ja=敬意$' <<<"$o"; t $(( $? == 0 )) "Ruby: geänderte Übersetzung → neu angelegt mit Übersetzungen (en, ja)"
IN3='{"r18":false,"rules":[{"text":"Respekt","hint":"","translations":{"en":{"text":"'"$(printf 'x%.0s' $(seq 1 301))"'"}}}]}'
o=$(RB="$T/mstdn.rb" IN="$IN3" ruby -rstringio "$T/mstdn_mock.rb" 2>&1); grep -q 'GNRZ=fehler:eingabe' <<<"$o"; t $(( $? == 0 )) "Ruby: Übersetzung über 300 Zeichen → fehler"
fi
grep -q '\$stdin.read' <<<"$RZ_MSTDN_RB" && grep -q 'want\["r18"\] == false' <<<"$RZ_MSTDN_RB" && grep -q 'stream_get_contents(STDIN)' <<<"$RZ_PXF_PHP"; t $(( $? == 0 )) "Ruby/PHP lesen nur stdin; Mastodon verlangt r18 = false"

# ---- GhostChat (Matrix): Attrappe der Schnittstelle
cat > "$T/mock.py" <<'PYM'
import json, sys, re, urllib.parse
from http.server import BaseHTTPRequestHandler, HTTPServer
LOG = sys.argv[1]; ROOMS = json.loads(sys.argv[2])   # {room_id: {"adult": bool}}
state = {}; n = [0]
def log(d):
    with open(LOG, 'a') as f: f.write(json.dumps(d, ensure_ascii=False) + '\n')
class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, body):
        b = json.dumps(body).encode(); self.send_response(code); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def body(self):
        l = int(self.headers.get('Content-Length') or 0); return json.loads(self.rfile.read(l) or b'{}') if l else {}
    def route(self, m):
        p = urllib.parse.unquote(self.path); b = self.body() if m in ('PUT', 'POST') else None
        if self.headers.get('Authorization') != 'Bearer TOKEN-X': return self.send(401, {})
        log({'m': m, 'p': p, 'b': b})
        if m == 'POST' and p == '/_matrix/client/v3/createRoom':
            rid = '!neu%d:site.test' % len(ROOMS); ROOMS[rid] = {'adult': False}; return self.send(200, {'room_id': rid})
        mm = re.match(r'/_matrix/client/v3/rooms/(![^/]+)/(send/m\.room\.message/[^/]+|state/([^/]+)/)$', p)
        if mm:
            rid = mm.group(1)
            if rid not in ROOMS: return self.send(404, {})
            if mm.group(2).startswith('send/'):
                n[0] += 1; return self.send(200, {'event_id': '$ev%d' % n[0]})
            typ = mm.group(3)
            if typ == 'dev.ghostnode-labs.adult':
                return self.send(200, {'v': 1, 'adult': True}) if ROOMS[rid]['adult'] else self.send(404, {})
            if typ == 'm.room.create': return self.send(200, {'creator': '@gnsystem:site.test'})
            if m == 'PUT': state[(rid, typ)] = b; return self.send(200, {'event_id': '$s'})
            return self.send(200, state[(rid, typ)]) if (rid, typ) in state else self.send(404, {})
        if m == 'PUT' and p.startswith('/_matrix/client/v3/directory/list/room/'): return self.send(200, {})
        return self.send(404, {})
    def do_GET(self): self.route('GET')
    def do_PUT(self): self.route('PUT')
    def do_POST(self): self.route('POST')
s = HTTPServer(('127.0.0.1', 0), H); print(s.server_address[1], flush=True); s.serve_forever()
PYM
MXLOG=$T/mx.log; : > "$MXLOG"
coproc MOCK { exec python3 -I "$T/mock.py" "$MXLOG" '{"!a18:site.test":{"adult":true},"!b18:site.test":{"adult":false},"!c18:site.test":{"adult":true},"!d18:site.test":{"adult":true}}'; }
MOCKPID=$MOCK_PID; read -r -u "${MOCK[0]}" PORT
mx_installed() { true; }; mx_load() { :; }; mx_log_init() { :; }; mx_notaus() { false; }
mx_env_get() { [ "$1" = MX_ADMIN_TOKEN ] && echo TOKEN-X; }; mx_base() { echo "http://127.0.0.1:$PORT"; }
MX_HOME=$T/mxhome; mkdir -p "$MX_HOME"; RZ_MX_STATE=$MX_HOME/regeln.json; MX_LOG=$T/mxpy.log; MX_SERVER_NAME=site.test; MX_BOT=gnsystem; MX_DR_PANIK=$T/dr-panik
MX_STRIP=$MX_HOME/strip.json; MX_EXCLUDE=$T/ausschluss.json
printf '{"space":{"id":"!sp:site.test"},"rooms":[{"key":"r1","id":"!a18:site.test"},{"key":"r2","id":"!b18:site.test"},{"key":"r3","id":"!c18:site.test"},{"key":"r4","id":"!d18:site.test"}],"blocked":["!c18:site.test"]}' > "$MX_STRIP"
printf '{"v":1,"rooms":["!sp:site.test","!a18:site.test","!b18:site.test","!c18:site.test"]}' > "$MX_EXCLUDE"
mk_export matrix false '{"title":"📜 Regeln","text":"📜 Regeln\n\n1. Respekt (jugendfrei)","html":"<h3>📜 Regeln</h3><ol><li>Respekt</li></ol>"}'
mk_export matrix18 true "{\"title\":\"🔞 Regeln (18+)\",\"text\":\"🔞 Regeln\\n\\n1. $MARK\",\"html\":\"<ol><li>$MARK</li></ol>\"}"
: > "$OUT"; : > "$MELD"
( rz_cmd matrix sfw ); rc=$?
t $(( rc == 0 )) "ghostnode matrix regeln sfw läuft (rc=$rc)"
sends() { python3 -I -c 'import json,sys
for l in open(sys.argv[1]):
    d = json.loads(l)
    if d["p"].count("/send/m.room.message/"): print(d["p"].split("/")[5], "18" if "GEHEIM18" in json.dumps(d["b"], ensure_ascii=False) else "sfw")' "$MXLOG"; }
is "$(sends | tr '\n' ';')" "!neu4:site.test sfw;" "SFW: Regel-Raum angelegt, eine jugendfreie Nachricht"
python3 -I -c 'import json,sys
c=[json.loads(l) for l in open(sys.argv[1])]
cr=[d["b"] for d in c if d["p"]=="/_matrix/client/v3/createRoom"][0]
pin=[d for d in c if d["m"]=="PUT" and d["p"].endswith("/state/m.room.pinned_events/")]
ok = cr["creation_content"]["m.federate"] is False and cr["power_level_content_override"]["events_default"] == 100 and pin and pin[-1]["b"]["pinned"] == ["$ev1"]
sys.exit(0 if ok else 1)' "$MXLOG"; t $(( $? == 0 )) "Regel-Raum: nicht föderiert, nur gnsystem schreibt, Nachricht angeheftet"
grep -q "^matrix $H ok" "$MELD"; t $(( $? == 0 )) "SFW: gemeldet"
: > "$MXLOG"; ( rz_cmd matrix sfw ); is "$(sends | wc -l | tr -d ' ')" 0 "SFW zweiter Lauf, gleicher Stand → keine neue Nachricht"
: > "$MXLOG"; : > "$MELD"
( rz_cmd matrix 18 ); rc=$?
is "$(sends | tr '\n' ';')" "!a18:site.test 18;" "🔞: nur Raum mit Kennzeichen + Ausschluss-Liste (ohne Kennzeichen, blockiert, nicht in der Liste → nie)"
t $(( rc != 0 )) "🔞: übersprungener Raum ohne Kennzeichen → als Fehler gemeldet (sichtbar)"
! grep -q "$MARK" "$ARGV"; t $(( $? == 0 )) "GhostChat 🔞: Regeltext nie in argv"
grep -q "^matrix18 $H fehler" "$MELD"; t $(( $? == 0 )) "🔞: Fehler an die Webseite gemeldet"
python3 -I -c 'import json,sys; s=json.load(open(sys.argv[1])); sys.exit(0 if s["sfw"]["room"]=="!neu4:site.test" and list(s["r18"]["rooms"])==["!a18:site.test"] else 1)' "$RZ_MX_STATE"; t $(( $? == 0 )) "Stand gespeichert (Regel-Raum + 🔞-Räume getrennt)"
is "$(stat -c '%a' "$RZ_MX_STATE")" 600 "Stand 0600"
mv "$MX_EXCLUDE" "$MX_EXCLUDE.weg"; : > "$MXLOG"; ( rz_cmd matrix 18 ) ; is "$(sends | wc -l | tr -d ' ')" 0 "🔞: Ausschluss-Liste nicht lesbar → keine Nachricht (fail closed)"
mv "$MX_EXCLUDE.weg" "$MX_EXCLUDE"
touch "$MX_DR_PANIK"; : > "$MXLOG"; : > "$OUT"; ( rz_cmd matrix 18 ); rc=$?
t $(( rc != 0 )) "🔞 bei Not-Aus → Abbruch"; is "$(sends | wc -l | tr -d ' ')" 0 "… keine Nachricht"; rm -f "$MX_DR_PANIK"
touch "$MX_HOME/strip-lock"; : > "$MXLOG"; ( rz_cmd matrix 18 ); is "$(sends | wc -l | tr -d ' ')" 0 "🔞 bei Sperre der 🔞-Räume → keine Nachricht"; rm -f "$MX_HOME/strip-lock"
# SFW-Regel-Raum, der (fälschlich) das 🔞-Kennzeichen trägt → nichts senden
python3 -I -c 'import json,sys; s=json.load(open(sys.argv[1])); s["sfw"]={"room":"!a18:site.test","event":"$x","hash":"alt"}; json.dump(s,open(sys.argv[1],"w"))' "$RZ_MX_STATE"
: > "$MXLOG"; ( rz_cmd matrix sfw ); is "$(sends | wc -l | tr -d ' ')" 0 "Regel-Raum mit 🔞-Kennzeichen → jugendfreie Regeln nicht dorthin (Verwechslung ausgeschlossen)"
mk_export matrix18 false '{"title":"x","text":"y","html":"z"}'; : > "$MXLOG"; ( rz_cmd matrix 18 ); is "$(sends | wc -l | tr -d ' ')" 0 "🔞-Ziel mit jugendfreiem Export → abgelehnt"
( rz_cmd matrix alle ) 2>/dev/null; t $(( $? != 0 )) "nur sfw|18"
! grep -q 'TOKEN-X' "$ARGV"; t $(( $? == 0 )) "Token nie in den protokollierten Aufrufen"

echo "regeln_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
