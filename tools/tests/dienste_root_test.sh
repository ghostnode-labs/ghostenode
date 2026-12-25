#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für „🧩 Zentrale → Dienste“: Block „gn-dienste“ (server/module/70-dienste.sh) und Block „gn-dienste-agent“ (server/libexec/ghostnode-agent.py).
# Nur Mocks: kein Docker, kein Mastodon, kein Pixelfed, keine Webseite. Prüft Whitelist + Werte im Agent (gleiche Regeln wie die Webseite), Weg zum
# Root-Script (einzelne Argumente, keine Shell), nur-RootAdmin-Aufgaben, Darkroom (nie Föderation/Domains, Admin nur mit Tor-Liste, Not-Aus),
# Schutzregeln im Root-Script (Namen/Domains/Tage, eigene Domains, IFTAS-Domains, Abgleich-Rollen, Bann-Sperren) und die Syntax der eingebetteten
# PHP-/Ruby-Programme. Aufruf: bash tools/tests/dienste_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); [ -n "${KEEP:-}" ] || trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { [ -n "${VERBOSE:-}" ] && echo "· $2"; if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

# ---- Einbindung
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 70-dienste.sh)"
grep -q '^gn_modul_ok 70-dienste.sh && \. "\$GN_MOD_DIR/70-dienste.sh"' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
grep -qE 'zahlen\|benutzer\|domain\|pflege\|admin-abgleich\|einstellen\) declare -F dst_cmd' "$RSRC"; t $(( $? == 0 )) "ghostnode mastodon … → dst_cmd"
grep -qE 'benutzer\|domain\|pflege\|zahlen\) declare -F dst_cmd .*dst_cmd pixelfed' "$RSRC"; t $(( $? == 0 )) "ghostnode pixelfed … → dst_cmd"
grep -qE 'benutzer\|pflege\|zahlen\) declare -F dst_cmd .*dr_run dst_cmd darkroom' "$RSRC"; t $(( $? == 0 )) "ghostnode darkroom … → dst_cmd in dr_run (ohne domain)"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$HERE/../../server/ghostnode-root.sh" hilfe < /dev/null 2>/dev/null)
grep -q 'benutzer suche TEXT|antraege|rolle NAME admin|moderator|keine' <<<"$HELP" && grep -q -- '--import=an|aus' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt die neuen Befehle (deutsch)"

# ---- Agent: gleiche Liste, gleiche Prüfungen, einzelne Argumente
root_agent_body > "$T/agent_body.py"; { echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
cat > "$T/agent_dst.py" <<'PYT'
import sys, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
def sa(arg):
    r = a.special_action('dienst', arg)
    return 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
good = ['mastodon zahlen', 'mastodon suche anna', 'mastodon antraege', 'mastodon rolle anna_b moderator', 'pixelfed rolle a.b admin', 'darkroom rolle x-y keine',
        'mastodon sperren anna', 'pixelfed entsperren anna', 'darkroom bestaetigen anna', 'pixelfed freigeben anna', 'mastodon domliste', 'pixelfed domsperren bad.example',
        'mastodon domfreigeben a-b.example', 'pixelfed cache', 'mastodon medien 30', 'darkroom medien', 'mastodon abgleich', 'darkroom abgleich',
        'mastodon einstellen reg=pruefung', 'pixelfed einstellen fed=an bio=500 import=aus', 'darkroom einstellen reg=offen album=20 video=0']
bad = ['', 'mastodon', 'nextcloud zahlen', 'mastodon zahlen x', ' mastodon zahlen', 'mastodon  zahlen', 'mastodon suche a;id', 'mastodon suche $(id)', 'mastodon suche --help',
       'mastodon suche -x', 'mastodon suche a\nid', 'mastodon suche a\x00b', 'mastodon suche Ä', 'mastodon rolle anna owner', 'mastodon rolle a.b admin', 'pixelfed rolle anna moderator',
       'darkroom rolle anna moderator', 'pixelfed rolle -a admin', 'darkroom domliste', 'darkroom domsperren a.example', 'mastodon domsperren A.example', 'mastodon domsperren a',
       'mastodon domsperren 1.2.3.4', 'mastodon medien', 'mastodon medien 6', 'mastodon medien 91', 'pixelfed medien 30', 'mastodon einstellen bio=500', 'mastodon einstellen fed=an',
       'darkroom einstellen fed=aus', 'darkroom einstellen fed=an', 'pixelfed einstellen bio=0', 'pixelfed einstellen bio=2001', 'pixelfed einstellen reg=aus reg=aus',
       'pixelfed einstellen --bio=5', 'pixelfed einstellen x=1', 'darkroom sperre weich', 'darkroom passwort anna', 'mastodon tootctl accounts delete x']
for g in good: print('G|%s|%s' % (g, sa(g)))
print('BAD', sum(1 for b in bad if sa(b) != 'ERR'), len(bad))
print('SU', a.su_only('dienst', 'mastodon rolle a admin'), a.su_only('dienst', 'mastodon entsperren a'), a.su_only('dienst', 'pixelfed freigeben a'), a.su_only('dienst', 'mastodon bestaetigen a'),
      a.su_only('dienst', 'pixelfed domfreigeben a.example'), a.su_only('dienst', 'pixelfed einstellen reg=offen'), a.su_only('dienst', 'pixelfed einstellen fed=an'),
      a.su_only('dienst', 'pixelfed einstellen import=an'), a.su_only('dienst', 'kaputt;x'))
print('NOSU', a.su_only('dienst', 'mastodon zahlen'), a.su_only('dienst', 'mastodon sperren a'), a.su_only('dienst', 'pixelfed domsperren a.example'), a.su_only('dienst', 'pixelfed einstellen bio=300 reg=aus'),
      a.su_only('dienst', 'mastodon cache'))
print('RE', bool(__import__('re').fullmatch(r'[a-z0-9_]{2,20}(:[a-z0-9-]{2,40})?', 'dienst')))
a.superuser_ok = lambda by: (by == 'chefin', '')
a.approvers = lambda: ('aus', {})
print('JA', a.job_allowed('dienst', 'mastodon rolle a admin', 'chefin', '', None, '0123456789abcdef')[0], a.job_allowed('dienst', 'mastodon rolle a admin', 'admin2', '123456', None, '0123456789abcdef')[0])
a.approvers = lambda: ('an', {'f': '/x'})
print('FG', a.job_allowed('dienst', 'mastodon rolle a admin', 'chefin', '', None, '0123456789abcdef')[0], a.job_allowed('dienst', 'mastodon zahlen', 'chefin', '', None, '0123456789abcdef')[0])
# 🧩 normale Admins nie – auch nicht mit Server-Code oder Geräte-Freigabe (der Agent prüft das selbst, nicht nur die Webseite)
a.approvers = lambda: ('aus', {}); a.admin_ok = lambda act, arg, otp: (True, ''); a.approval_check = lambda *x: (True, 'ok')
print('NOADM', a.job_allowed('dienst', 'mastodon zahlen', 'admin2', '123456', None, '0123456789abcdef')[0], a.job_allowed('dienst', 'darkroom suche x', 'admin2', '', {'rid': 'x'}, '0123456789abcdef')[0],
      a.job_allowed('backup', '', 'admin2', '123456', None, '0123456789abcdef')[0])
# 👑 Besitzerin: von root eingetragener Name gilt wie ein RootAdmin – genau ein Name, nur root-eigene, nicht fremd-schreibbare Datei
import os, importlib, tempfile
spec2 = importlib.util.spec_from_file_location('agent2', T + '/agent.py'); b = importlib.util.module_from_spec(spec2); sys.argv = ['agent']; spec2.loader.exec_module(b)
d = tempfile.mkdtemp(dir=T); os.chmod(d, 0o755); b.SUPERUSERS = d + '/superusers'; b.OWNER_FILE = d + '/besitzerin'
open(b.SUPERUSERS, 'w').write('chefin\n'); os.chmod(b.SUPERUSERS, 0o644)
r = [b.superuser_ok('Mama')[0]]
open(b.OWNER_FILE, 'w').write('# Besitzerin\n@Mama\n'); os.chmod(b.OWNER_FILE, 0o644)
r += [b.superuser_ok('mama')[0], b.superuser_ok('MAMA')[0], b.superuser_ok('chefin')[0], b.superuser_ok('anna')[0], b.superuser_ok('')[0]]
os.unlink(b.SUPERUSERS); r.append(b.superuser_ok('mama')[0])                 # auch ohne RootAdmin-Liste
os.chmod(b.OWNER_FILE, 0o666); r.append(b.superuser_ok('mama')[0]); os.chmod(b.OWNER_FILE, 0o644)   # fremd schreibbar → niemand
open(b.OWNER_FILE, 'w').write('mama\nanna\n'); r.append(b.superuser_ok('mama')[0])                   # zwei Namen → niemand
open(b.OWNER_FILE, 'w').write('mama\n'); os.chmod(d, 0o777); r.append(b.superuser_ok('mama')[0]); os.chmod(d, 0o755)   # unsicherer Ordner → niemand
b.approvers = lambda: ('aus', {})
r.append(b.job_allowed('dienst', 'mastodon rolle a admin', 'mama', '', None, '0123456789abcdef')[0])
print('OWN', *r)
PYT
python3 "$T/agent_dst.py" "$T" > "$T/agent_dst.log" 2>&1
g() { grep -F "G|$1|" "$T/agent_dst.log" | cut -d'|' -f3; }
is "$(g 'mastodon rolle anna_b moderator')" "/x mastodon benutzer rolle anna_b moderator t=300" "Agent: Rolle → Root-Script mit einzelnen Werten $(head -c 300 "$T/agent_dst.log")"
is "$(g 'pixelfed domsperren bad.example')" "/x pixelfed domain sperren bad.example t=300" "Agent: Domain sperren"
is "$(g 'mastodon medien 30')" "/x mastodon pflege medien 30 t=3600" "Agent: Medien mit Tagen (Mastodon)"
is "$(g 'darkroom medien')" "/x darkroom pflege medien t=3600" "Agent: Medien ohne Tage (Darkroom)"
is "$(g 'mastodon abgleich')" "/x mastodon admin-abgleich t=900" "Agent: Abgleich Mastodon = admin-abgleich"
is "$(g 'darkroom abgleich')" "/x darkroom sync t=900" "Agent: Abgleich Darkroom = sync"
is "$(g 'pixelfed einstellen fed=an bio=500 import=aus')" "/x pixelfed einstellen --bio=500 --foederation=an --import=aus --yes t=1800" "Agent: Einstellungen als --Optionen (sortiert, --yes)"
is "$(g 'darkroom einstellen reg=offen album=20 video=0')" "/x darkroom einstellen --album=20 --registrierung=offen --video-mb=0 --yes t=1800" "Agent: Darkroom-Einstellungen (ohne Föderation)"
is "$(grep -c '^G|.*|ERR$' "$T/agent_dst.log")" "0" "Agent: alle gültigen Formen angenommen"
is "$(sed -n 's/^BAD //p' "$T/agent_dst.log")" "0 39" "Agent: ungültige/gefährliche Formen abgelehnt (Injektion, Darkroom-Föderation/-Domains, Owner, Moderator in Pixelfed)"
is "$(sed -n 's/^SU //p' "$T/agent_dst.log")" "True True True True True True True True True" "Agent: Schutz senken = nur RootAdmins (auch mit Server-Code nie)"
is "$(sed -n 's/^NOSU //p' "$T/agent_dst.log")" "False False False False False" "Agent: lesen/sperren/Domain sperren/Grenzen nicht nur RootAdmins"
is "$(sed -n 's/^RE //p' "$T/agent_dst.log")" "True" "Agent: Auftragsname passt in die Form des Agents"
is "$(sed -n 's/^JA //p' "$T/agent_dst.log")" "True False" "Agent: Rolle – RootAdmin ja, normaler Admin auch mit Code nein"
is "$(sed -n 's/^FG //p' "$T/agent_dst.log")" "False True" "Agent: mit Freigabe-Geräten braucht der RootAdmin für Rollen die Geräte-Freigabe, lesen nicht"
is "$(sed -n 's/^NOADM //p' "$T/agent_dst.log")" "False False True" "Agent: Dienste nie für normale Admins (auch mit Server-Code/Freigabe), andere Aufträge wie bisher"
is "$(sed -n 's/^OWN //p' "$T/agent_dst.log")" "False True True True False False True False False False True" "Agent: 👑 eingetragene Besitzerin = RootAdmin (genau ein Name, nur sichere Datei; auch ohne RootAdmin-Liste)"

# ---- Root-Script: Block gn-dienste mit Mocks
eval "$(root_block dienste)"
declare -F dst_cmd dst_mastodon dst_pixelfed dst_name_ok dst_domain_ok >/dev/null; t $(( $? == 0 )) "gn-dienste-Block gefunden"
OUT=$T/out.log; CALLS=$T/calls.log; : > "$OUT"; : > "$CALLS"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; DOMAIN=gn.example
MSTDN_LOG=$T/mstdn.log; MSTDN_HOST=social.gn.example; MSTDN_ROLES_STATE=$CONF_DIR/mastodon-roles.json; MSTDN_SUSP_STATE=$CONF_DIR/mastodon-suspend.json; MSTDN_IFTAS_STATE=$CONF_DIR/mastodon-iftas.json
mstdn_installed() { return 0; }; mstdn_load() { :; }; mstdn_register() { echo "REGISTER $*" >> "$CALLS"; }
mstdn_roles_sync() { echo "ROLESYNC $*" >> "$CALLS"; }; mstdn_admin_sync() { echo "ADMINSYNC" >> "$CALLS"; }
RB_OUT='GNDST=ok'
mstdn_rails_in() { local a; { printf 'RAILS'; for a in "$@"; do case "$a" in *GNDST*|*"case op"*) printf ' <rb>' ;; *) printf ' %s' "$a" ;; esac; done; echo; } >> "$CALLS"; printf 'GN| Zeile\n%s\n' "$RB_OUT"; }
mstdn_tootctl() { echo "TOOTCTL $*" >> "$CALLS"; }
SSO_OK=1; sso_web_ok() { [ "$SSO_OK" = 1 ]; }; sso_subs() { [ "$SSO_OK" = 1 ] && echo "7,9"; }
run() { : > "$OUT"; : > "$CALLS"; ( "$@" ) >"$T/run.out" 2>&1; echo $?; }
# Namen/Werte
rc=$(run dst_cmd mastodon benutzer rolle 'a;id' admin); [ "$rc" != 0 ] && grep -q 'DIE Ungültiger Kontoname' "$OUT" && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Mastodon: Name mit ; → abgelehnt, nichts aufgerufen"
for bad in '$(id)' '-x' 'a b' 'Ä' "$(printf 'a\nb')" 'a.b' "$(printf '%031d' 0)"; do rc=$(run dst_cmd mastodon benutzer sperren "$bad"); [ "$rc" != 0 ] && ! [ -s "$CALLS" ] || { t 0 "Mastodon: ungültiger Name „$bad“ angenommen"; break; }; done; t 1 "Mastodon: ungültige Namen nie an Rails"
rc=$(run dst_cmd mastodon benutzer rolle anna owner); [ "$rc" != 0 ] && grep -q 'Owner nie' "$OUT" && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Mastodon: Rolle owner gibt es hier nicht"
echo '{"hash":"x","full":1,"managed":{"11":"0","12":"3"}}' > "$MSTDN_ROLES_STATE"; echo '{"managed":{"13":"0"},"granted":[],"revoked":[],"admins":[]}' > "$CONF_DIR/sso-admin-mastodon.json"
rc=$(run dst_cmd mastodon benutzer rolle anna_b keine --yes)
grep -q 'RAILS -e GN_OP=rolle -e GN_NAME=anna_b -e GN_ROLE=keine -e GN_MANAGED=11,12,13 -e GN_SUSUBS=7,9 web bin/rails runner <rb>' "$CALLS" && [ "$rc" = 0 ] && grep -q 'OK Mastodon: @anna_b Rolle keine' "$OUT"
t $(( $? == 0 )) "Mastodon: Rolle → Rails nur mit -e GN_*= (verwaltete Konten + RootAdmin-sub), --yes ignoriert $(cat "$CALLS")"
SSO_OK=0; rc=$(run dst_cmd mastodon benutzer rolle anna keine); grep -q -- '-e GN_SU_UNKNOWN=1' "$CALLS"; t $(( $? == 0 )) "Webseite nicht erreichbar → RootAdmin unbekannt (Rails stuft verknüpfte Konten dann nicht herab)"; SSO_OK=1
RB_OUT='GNDST=fehler:superuser'; rc=$(run dst_cmd mastodon benutzer rolle anna keine); [ "$rc" != 0 ] && grep -q 'RootAdmin der Webseite sind hier automatisch Admin' "$T/run.out" && ! grep -q '^OK' "$OUT"
t $(( $? == 0 )) "RootAdmin-Admin wird nicht herabgestuft – Hinweis statt Änderung"
RB_OUT='GNDST=fehler:verwaltet'; rc=$(run dst_cmd mastodon benutzer rolle anna moderator); [ "$rc" != 0 ] && grep -q 'Abgleich der Webseite' "$T/run.out"; t $(( $? == 0 )) "vom Rollen-Abgleich verwaltete Rolle → Hinweis"
echo '{"7":{"since":1,"delete_after":"nie","started":false}}' > "$MSTDN_SUSP_STATE"; RB_OUT='GNDST=fehler:bann'
rc=$(run dst_cmd mastodon benutzer entsperren anna); grep -q -- '-e GN_BANNED=7 ' "$CALLS" && [ "$rc" != 0 ] && grep -q 'Bann-/Zugangs-Abgleich' "$T/run.out"; t $(( $? == 0 )) "Mastodon: vom Bann-Abgleich gesperrte Konten bleiben gesperrt"
RB_OUT='GNDST=ok'
rc=$(run dst_cmd mastodon domain sperren social.gn.example); [ "$rc" != 0 ] && grep -q 'Eigene Domains' "$T/run.out" && ! grep -q RAILS "$CALLS"; t $(( $? == 0 )) "eigene Domain nie gesperrt"
rc=$(run dst_cmd mastodon domain sperren gn.example); [ "$rc" != 0 ] && ! grep -q RAILS "$CALLS"; t $(( $? == 0 )) "Hauptdomain nie gesperrt"
printf "ZD_DOMAIN='gn-zwei.example'\nZD_APPLIED='1'\n" > "$CONF_DIR/zweitdomain.conf"
rc=$(run dst_cmd mastodon domain sperren gn-zwei.example); [ "$rc" != 0 ] && grep -q 'Eigene Domains' "$T/run.out" && ! grep -q RAILS "$CALLS"; t $(( $? == 0 )) "Zweit-Domain nie gesperrt"
rc=$(run dst_cmd mastodon domain sperren www.gn-zwei.example); [ "$rc" != 0 ] && ! grep -q RAILS "$CALLS"; t $(( $? == 0 )) "Unterdomain der Zweit-Domain nie gesperrt"
rc=$(run dst_cmd mastodon domain sperren 'bad.example;id'); [ "$rc" != 0 ] && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Domain mit ; abgelehnt"
echo '{"adopted":true,"managed":{"iftas.example":"suspend|1|1|0"}}' > "$MSTDN_IFTAS_STATE"
rc=$(run dst_cmd mastodon domain freigeben iftas.example); [ "$rc" != 0 ] && grep -q 'IFTAS' "$OUT" && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "IFTAS-Domain wird nicht freigegeben"
rc=$(run dst_cmd mastodon domain sperren bad.example); grep -q 'GN_OP=domsperren -e GN_NAME=bad.example' "$CALLS" && [ "$rc" = 0 ]; t $(( $? == 0 )) "fremde Domain sperren → Rails"
rc=$(run dst_cmd mastodon pflege medien 5); [ "$rc" != 0 ] && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Medien: weniger als 7 Tage abgelehnt"
rc=$(run dst_cmd mastodon pflege medien 30); grep -qx 'TOOTCTL media remove --days 30' "$CALLS"; t $(( $? == 0 )) "Medien: tootctl media remove --days 30"
rc=$(run dst_cmd mastodon benutzer freigeben anna_b); grep -qx 'TOOTCTL accounts approve anna_b' "$CALLS"; t $(( $? == 0 )) "Antrag freigeben: tootctl accounts approve NAME"
rc=$(run dst_cmd mastodon benutzer bestaetigen anna_b); grep -qx 'TOOTCTL accounts modify anna_b --confirm' "$CALLS"; t $(( $? == 0 )) "E-Mail bestätigen: tootctl accounts modify NAME --confirm (nie Passwort)"
rc=$(run dst_cmd mastodon einstellen --registrierung=pruefung --yes); grep -qx 'REGISTER antrag' "$CALLS"; t $(( $? == 0 )) "Registrierung pruefung → register antrag"
rc=$(run dst_cmd mastodon einstellen --bio=900); [ "$rc" != 0 ] && grep -q 'fest eingebaut' "$OUT"; t $(( $? == 0 )) "Mastodon: Grenzen nicht einstellbar (fest eingebaut)"
rc=$(run dst_cmd mastodon admin-abgleich); grep -qx 'ROLESYNC full' "$CALLS" && grep -qx 'ADMINSYNC' "$CALLS"; t $(( $? == 0 )) "Abgleich: Rollen + RootAdmin-Admins"

# Pixelfed / Darkroom
PXF_ID=pixelfed; PXF_CMD=pixelfed; PXF_LABEL=Pixelfed; PXF_HOME=$T/pxf; PXF_DIR=$T/pxfdir; PXF_LOG=$T/pxf.log; PXF_ADMIN_NAME=gnnotfall; PXF_HOST=pixel.gn.example; PXF_FED=0
mkdir -p "$PXF_HOME" "$PXF_DIR"; : > "$PXF_DIR/artisan"
pxf_installed() { return 0; }; pxf_load() { :; }
PHP_OUT='GNDST=ok'; LISTE_OK=1
pxf_php_boot() { local a; { printf 'PHP'; for a in "${@:2}"; do printf ' %s' "$a"; done; echo; } >> "$CALLS"; printf 'GN| Zeile\n%s\n' "$PHP_OUT"; }
pxf_liste() { [ "$LISTE_OK" = 1 ] || return 1; printf '21,22\n23\n5\n'; }
pxf_caches() { echo CACHES >> "$CALLS"; }; pxf_actor() { echo ACTOR >> "$CALLS"; }; pxf_log() { echo "LOG $*" >> "$CALLS"; }; pxf_artisan() { :; }
rc=$(run dst_cmd pixelfed benutzer rolle anna moderator); [ "$rc" != 0 ] && grep -q 'keine Moderator-Rolle' "$OUT" && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Pixelfed: keine Moderator-Rolle"
echo '{"managed":[31],"granted":[],"revoked":[],"admins":[]}' > "$CONF_DIR/sso-admin-pixelfed.json"
rc=$(run dst_cmd pixelfed benutzer rolle a.b keine); grep -q '^PHP GN_OP=rolle GN_NAME=a.b GN_ROLE=keine GN_KEEP=gnnotfall GN_MANAGED=31 GN_SUSUBS=7,9$' "$CALLS"; t $(( $? == 0 )) "Pixelfed: Rolle keine → PHP mit Notfall-Konto, verwalteten Admins, RootAdmin-sub $(cat "$CALLS")"
rc=$(run dst_cmd pixelfed benutzer rolle a.b admin); grep -q '^PHP GN_OP=rolle GN_NAME=a.b GN_ROLE=admin GN_KEEP=gnnotfall GN_GATE=0$' "$CALLS"; t $(( $? == 0 )) "Pixelfed (jugendfrei): Admin ohne Tor-Liste"
echo '[41,42]' > "$PXF_HOME/sync.json"
rc=$(run dst_cmd pixelfed benutzer entsperren anna); grep -q 'GN_MINE=41,42' "$CALLS"; t $(( $? == 0 )) "Pixelfed: vom Zugangs-Abgleich gesperrte Konten an PHP (dort: nie entsperren)"
echo '{"last":1,"managed":["iftas.example"]}' > "$PXF_HOME/iftas.json"
rc=$(run dst_cmd pixelfed domain freigeben iftas.example); [ "$rc" != 0 ] && grep -q IFTAS "$OUT" && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Pixelfed: IFTAS-Domain wird nicht freigegeben"
rc=$(run dst_cmd pixelfed domain sperren pixel.gn.example); [ "$rc" != 0 ] && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Pixelfed: eigene Domain nie gesperrt"
rc=$(run dst_cmd pixelfed pflege medien 30); [ "$rc" != 0 ] && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "Pixelfed: Medien ohne Tage"
PXF_FED=1; rc=$(run dst_cmd pixelfed pflege cache); grep -qx CACHES "$CALLS" && grep -qx ACTOR "$CALLS"; t $(( $? == 0 )) "Pixelfed: Zwischenspeicher neu + Instanz-Akteur (Föderation an)"; PXF_FED=0
# 🔞 Darkroom
rc=$(run dst_cmd darkroom benutzer rolle anna admin); [ "$rc" != 0 ] && grep -q 'nur über dr_run' "$OUT"; t $(( $? == 0 )) "Darkroom nur im Darkroom-Zusammenhang (dr_run)"
PXF_ID=darkroom; PXF_CMD=darkroom; PXF_LABEL=Darkroom
rc=$(run dst_pixelfed benutzer rolle anna admin); grep -q '^PHP GN_OP=rolle GN_NAME=anna GN_ROLE=admin GN_KEEP=gnnotfall GN_GATE=1 GN_ALLOWED=21,22 GN_BLOCKED=23 GN_STRIKT=1 GN_ROOTS=7,9,5$' "$CALLS"
t $(( $? == 0 )) "🔞 Darkroom: Admin nur mit der Tor-Liste der Webseite (erlaubt/gesperrt) $(cat "$CALLS")"
LISTE_OK=0; rc=$(run dst_pixelfed benutzer rolle anna admin); [ "$rc" != 0 ] && grep -q 'fail closed' "$OUT" && ! grep -q '^PHP' "$CALLS"; t $(( $? == 0 )) "🔞 Darkroom: Tor-Liste nicht lesbar → keine Rolle (fail closed)"
LISTE_OK=1; pxf_liste_echt=$(declare -f pxf_liste); dst_pxf_gate_env_echt=$(declare -f dst_pxf_gate_env)
dst_pxf_gate_env() { echo "GN_ALLOWED=21"; }   # kaputte Ausgabe ohne GN_GATE=1 → nie ohne Tor-Prüfung an PHP
rc=$(run dst_pixelfed benutzer rolle anna admin); [ "$rc" != 0 ] && grep -q 'fail closed' "$OUT" && ! grep -q '^PHP' "$CALLS"; t $(( $? == 0 )) "🔞 Darkroom: Admin nie ohne GN_GATE=1 (fail closed)"
eval "$dst_pxf_gate_env_echt"; LISTE_OK=0
rc=$(run dst_pixelfed benutzer entsperren anna); [ "$rc" != 0 ] && ! grep -q '^PHP' "$CALLS"; t $(( $? == 0 )) "🔞 Darkroom: ohne Tor-Liste nicht entsperrt"; LISTE_OK=1
rc=$(run dst_pixelfed benutzer entsperren anna); grep -q 'GN_GATE=1 GN_ALLOWED=21,22 GN_BLOCKED=23' "$CALLS"; t $(( $? == 0 )) "🔞 Darkroom: entsperren prüft die Tor-Sperrliste"
rc=$(run dst_pixelfed domain sperren bad.example); [ "$rc" != 0 ] && grep -q 'Föderation ist immer aus' "$OUT"; t $(( $? == 0 )) "🔞 Darkroom: keine Domain-Befehle"
: > "$PXF_HOME/panik-down"
rc=$(run dst_pixelfed benutzer rolle anna admin); [ "$rc" != 0 ] && grep -q 'Not-Aus' "$OUT" && ! [ -s "$CALLS" ]; t $(( $? == 0 )) "🔞 Darkroom bei Not-Aus: keine Rollen"
rc=$(run dst_pixelfed benutzer sperren anna); grep -q '^PHP GN_OP=sperren' "$CALLS"; t $(( $? == 0 )) "🔞 Darkroom bei Not-Aus: sperren geht"
rm -f "$PXF_HOME/panik-down"

# ---- Einstellungen (Block gn-pixelfed): Darkroom nie Föderation, Bereiche geprüft
root_func pxf_einstellen > "$T/einst.sh"; root_block pixelfed > "$T/pxf.sh"; root_block darkroom > "$T/dr.sh"
grep -q '\[ "\$PXF_ID" = darkroom \] && die "Darkroom: Föderation ist immer aus' "$T/einst.sh"; t $(( $? == 0 )) "pxf_einstellen: Darkroom lehnt --foederation ab"
grep -q -- '--import=\*) case' "$T/einst.sh" && grep -q '"IMPORT_INSTAGRAM=' "$T/pxf.sh" && grep -q 'pixelfed.import.instagram.enabled' "$T/pxf.sh" && grep -q 'pixelfed.import.instagram.enabled' "$T/dr.sh"
t $(( $? == 0 )) "Instagram-Import: .env + Admin-Werte (Pixelfed und Darkroom)"
grep -qE '^PXF_CONF_VARS=\(.* PXF_BIO_LEN PXF_NAME_LEN PXF_CAPTION_LEN PXF_ALBUM_LEN PXF_IMPORT PXF_REG\)' "$T/pxf.sh"; t $(( $? == 0 )) "Grenzen + Import bleiben in der Konfiguration (update behält sie)"

# ---- eingebettete Programme: Syntax
eval "$(grep -E "^DST_PXF_PHP='" -A200 "$HERE/../../server/module/70-dienste.sh" | sed '/^\$fin("fehler:op");'"'"'$/q')"
printf '<?php\n%s\n' "$DST_PXF_PHP" > "$T/dst.php"; php -l "$T/dst.php" >/dev/null 2>&1; t $(( $? == 0 )) "PHP-Programm (Pixelfed/Darkroom): Syntax ok"
eval "$(grep -E "^DST_MSTDN_RB='" -A200 "$HERE/../../server/module/70-dienste.sh" | sed '/^else fin.("fehler:op") end'"'"'$/q')"
if command -v ruby >/dev/null; then printf '%s\n' "$DST_MSTDN_RB" > "$T/dst.rb"; ruby -c "$T/dst.rb" >/dev/null 2>&1; t $(( $? == 0 )) "Ruby-Programm (Mastodon): Syntax ok"; fi
! grep -qiE 'GN_PASS|getenv\("GN_PW|setpassword|password=' <<<"$DST_MSTDN_RB$DST_PXF_PHP"; t $(( $? == 0 )) "kein Passwort-Weg in den Programmen (nur der gespeicherte Hash eines Antrags wird übernommen)"

echo "dienste_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
