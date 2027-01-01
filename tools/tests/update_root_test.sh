#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319,SC2329   # Mocks werden indirekt aufgerufen; Variablen liest der eval-geladene Block
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für „ghostnode update <dienst> | dienste | server“ (Block „gn-update“, server/module/73-update.sh; Agent-Auftrag update_dienst/update_dienste;
# Webseite inc/admin/server_tab.php). Nur Attrappen: kein apt, kein Git, keine Dienste, nichts unter /etc. Aufruf: bash tools/tests/update_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

# ---- Einbindung
bash -n "$RSRC"; t $(( $? == 0 )) "bash -n (mit Modul 73-update.sh)"
grep -q '^gn_modul_ok 73-update.sh && \. "\$GN_MOD_DIR/73-update.sh"' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
eval "$(root_block update)"
declare -F upd_kanon >/dev/null && declare -F upd_dienst >/dev/null && declare -F upd_server >/dev/null; t $(( $? == 0 )) "Block gn-update gefunden"

# ---- Mocks
LOG=$T/log; : > "$LOG"
step() { echo "STEP $*" >> "$LOG"; }; ok() { echo "OK $*" >> "$LOG"; }; warn() { echo "WARN $*" >> "$LOG"; }
die() { echo "DIE $*" >> "$LOG"; echo "DIE $*"; exit 1; }
zs_start() { echo "zs_start $*" >> "$LOG"; }; zs_ok() { echo "zs_ok" >> "$LOG"; }
self_update() { echo "self_update $*" >> "$LOG"; }
want() { [[ " ${WANT:-web bot hr voice postfach} " == *" $1 "* ]]; }
SKIP=""; RUN_MODE=systemd; ARGS=()
mkdir -p "$T/bin"
cat > "$T/bin/apt-get" <<'EOS'
#!/bin/sh
echo "apt-get $*" >> "$APTLOG"
exit "${APT_RC:-0}"
EOS
cat > "$T/bin/dpkg" <<'EOS'
#!/bin/sh
[ "$1" = -s ] && { case "$2" in vorhanden|schon) exit 0 ;; *) exit 1 ;; esac; }
exit 0
EOS
chmod +x "$T/bin/apt-get" "$T/bin/dpkg"; export APTLOG=$T/apt.log; : > "$APTLOG"; PATH="$T/bin:$PATH"
UPD_WAIT=0
# alle Update-Funktionen als Attrappen: jede schreibt ihren Namen und versucht, apt zu benutzen (wie echte Module es tun)
for f in setup_bot setup_live setup_hr voice_secrets_ensure voice_update setup_pma mstdn_install pxf_install dr_run mx_install nc_install docs_install mcow_install pel_install wng_update nit_install push_install sky_install lb_update ghc_install glive_install gtr_install gtts_install sa_update mcp_update ig_update fd_update syl_install dns_update zd_update mp_update setup_postbox upk_web_setup upl_web_setup vchk_auto gh_auto upd_run_webseite; do
    eval "$f() { echo \"CALL $f\${*:+ \$*}\" >> \"$LOG\"; apt-get update -qq; apt-get install -y -qq vorhanden fehlt; }"
done
tempo_load() { :; }; tempo_deploy_reset() { :; }

# ---- Namen, Aliase, Groß/Klein
is "$(upd_kanon Webseite)" webseite "Name: Webseite"
is "$(upd_kanon GhostSocials)" mastodon "Alias GhostSocials → mastodon"
is "$(upd_kanon social)" mastodon "Alias social → mastodon"
is "$(upd_kanon GHOSTCHAT)" matrix "Alias GhostChat (Großschrift) → matrix"
is "$(upd_kanon chat)" matrix "Alias chat → matrix"
is "$(upd_kanon GhostCloud)" nextcloud "Alias GhostCloud → nextcloud"
is "$(upd_kanon cloud)" nextcloud "Alias cloud → nextcloud"
is "$(upd_kanon GhostPad)" cryptpad "Alias GhostPad → cryptpad"
is "$(upd_kanon docs)" cryptpad "Alias docs → cryptpad"
is "$(upd_kanon GhostMail)" mailcow "Alias GhostMail → mailcow"
is "$(upd_kanon mail)" mailcow "Alias mail → mailcow"
is "$(upd_kanon GhostServers)" pelican "Alias GhostServers → pelican"
is "$(upd_kanon panel)" pelican "Alias panel → pelican"
is "$(upd_kanon GhostPictures)" pixelfed "Alias GhostPictures → pixelfed"
is "$(upd_kanon GhostStrip)" darkroom "Alias GhostStrip → darkroom"
is "$(upd_kanon GhostVoice)" mumble "Alias GhostVoice → mumble"
is "$(upd_kanon voice)" mumble "Alias voice → mumble"
is "$(upd_kanon GhostX)" nitter "Alias GhostX → nitter"
is "$(upd_kanon GhostBot)" bot "Alias GhostBot → bot"
is "$(upd_kanon GhostSocial-API)" socialapi "Alias GhostSocial-API → socialapi"
is "$(upd_kanon hr)" hyperate "Alias hr → hyperate"
is "$(upd_kanon live)" nexus-live "Alias live → nexus-live"
is "$(upd_kanon "x;id")" "" "Unsinn → leer"
is "$(upd_kanon '$(id)')" "" "Befehlsersetzung → leer"
is "$(upd_kanon '')" "" "leer → leer"
bad=0; for d in "${UPD_DIENSTE[@]}"; do [ "$(upd_kanon "$d")" = "$d" ] || bad=1; done; t $(( bad == 0 )) "jeder feste Name löst sich zu sich selbst auf"
bad=0; for d in $(upd_namen); do case "$d" in server|dienste) ;; *) [ -n "$(upd_kanon "$d")" ] || { bad=1; echo "  ohne Auflösung: $d"; } ;; esac; done; t $(( bad == 0 )) "alle Namen der Vervollständigung/Hilfe lösen sich auf"

# ---- Ziel lesen
ziel() { ARGS=("$@"); ( UPD_ZIEL=; upd_ziel_lesen; echo "ZIEL=$UPD_ZIEL" ); }
is "$(ziel)" "ZIEL=" "ohne Argument → alles (wie bisher)"
is "$(ziel --yes)" "ZIEL=" "nur Optionen → alles"
is "$(ziel --yes --auto)" "ZIEL=" "Cron-Aufruf (--yes --auto) → alles"
is "$(ziel server)" "ZIEL=server" "server"
is "$(ziel SERVER --yes)" "ZIEL=server" "SERVER (Großschrift) mit Option"
is "$(ziel dienste)" "ZIEL=dienste" "dienste"
is "$(ziel Dienste)" "ZIEL=dienste" "Dienste (Großschrift)"
is "$(ziel alles)" "ZIEL=" "alles → alles"
is "$(ziel --yes GhostSocials)" "ZIEL=mastodon" "Ghost-Name nach Option"
is "$(ziel bot)" "ZIEL=bot" "bot"
o=$(ziel gibtesnicht); grep -q '^DIE Unbekannter Dienst „gibtesnicht“' <<<"$o" && grep -q 'webseite' <<<"$o" && grep -q 'GhostSocials' <<<"$o"; t $(( $? == 0 )) "unbekannter Dienst → Fehler mit Liste und Ghost-Namen"
o=$(ziel bot matrix); grep -q '^DIE ghostnode update nimmt höchstens ein Ziel' <<<"$o"; t $(( $? == 0 )) "zwei Ziele → Fehler"
o=$(ziel 'a;rm -rf /'); grep -q '^DIE Unbekannter Dienst' <<<"$o"; t $(( $? == 0 )) "Shell-Zeichen im Namen → unbekannt (nie ausgeführt)"

# ---- richtige Funktion je Dienst
declare -A ERW=([webseite]="upd_run_webseite" [bot]="setup_bot" [lavalink]="setup_bot" [nexus-live]="setup_live" [hyperate]="setup_hr" [mumble]="voice_secrets_ensure voice_update"
    [pma]="setup_pma" [mastodon]="mstdn_install" [pixelfed]="pxf_install update" [darkroom]="dr_run pxf_install update" [matrix]="mx_install update" [nextcloud]="nc_install"
    [cryptpad]="docs_install" [mailcow]="mcow_install" [pelican]="pel_install" [nitter]="nit_install" [socialapi]="sa_update" [mcp]="mcp_update" [instagram]="ig_update"
    [fdroid]="fd_update" [sylvan]="syl_install" [dns]="dns_update" [zweitdomain]="zd_update" [webmail]="mp_update" [postfach]="setup_postbox" [freigabe]="upk_web_setup"
    [upload]="upl_web_setup" [videocheck]="vchk_auto" [gamehub]="gh_auto" [push]="push_install" [sky]="sky_install" [labels]="lb_update" [code]="ghc_install" [ghostlive]="glive_install" [translate]="gtr_install" [tts]="gtts_install")
fehl=""; for d in "${UPD_DIENSTE[@]}"; do
    [ "$d" = wings ] && continue
    : > "$LOG"; upd_run "$d" >/dev/null 2>&1
    got=$(grep '^CALL ' "$LOG" | sed 's/^CALL //' | tr '\n' ',' | sed 's/,$//')
    want_=$(for x in ${ERW[$d]}; do :; done; printf '%s' "${ERW[$d]}")
    # Erwartung: Funktionsname(n) in Reihenfolge; Argumente (pflege …) hängen an der letzten
    exp=""; case "$d" in mumble) exp="voice_secrets_ensure,voice_update" ;;  *) exp="${ERW[$d]}" ;; esac
    [ "$got" = "$exp" ] || fehl="$fehl $d($got≠$exp)"
done
t $([ -z "$fehl" ] && echo 1 || echo 0) "jeder Dienst ruft genau seine Update-Funktion${fehl:+ – falsch:$fehl}"
: > "$LOG"; wng_only() { return 0; }; upd_run wings >/dev/null; is "$(grep '^CALL ' "$LOG" | tr '\n' ',')" "CALL wng_update," "wings auf reinem Knoten → wng_update"
wng_only() { return 1; }; : > "$LOG"; upd_run wings >/dev/null; is "$(grep '^CALL ' "$LOG" | tr '\n' ',')" "CALL pel_install," "wings neben dem Panel → pel_install (Wings gehört dazu)"
upd_run unbekannt; t $(( $? != 0 )) "upd_run: unbekannter Name → Fehlercode"
n=0; for d in "${UPD_DIENSTE[@]}"; do upd_run "$d" >/dev/null 2>&1; n=$((n + 1)); done; t $(( n == ${#UPD_DIENSTE[@]} )) "jeder Dienst der Liste ist in upd_run bekannt"
bad=""; for d in "${UPD_DIENSTE[@]}"; do upd_run "$d" >/dev/null 2>&1; [ "$?" = 0 ] || bad="$bad $d"; done; is "$bad" "" "kein Dienst der Liste fällt in den Fehlerzweig von upd_run"

# ---- nicht installiert → Meldung, nichts tun
unset -f mstdn_installed 2>/dev/null
: > "$LOG"; o=$(upd_dienst mastodon); rc=$?
is "$rc" 0 "nicht installiert: Rückgabe 0"
grep -q 'nicht eingerichtet' <<<"$o"; t $(( $? == 0 )) "nicht installiert: klare Meldung"
[ ! -s "$LOG" ]; t $(( $? == 0 )) "nicht installiert: nichts ausgeführt (kein self_update, kein zs_start, keine Funktion)"
WANT="web"; : > "$LOG"; o=$(upd_dienst bot); grep -q 'nicht eingerichtet' <<<"$o" && ! grep -q '^CALL' "$LOG"; t $(( $? == 0 )) "bot ausgeschaltet (want bot nein) → nichts getan"
WANT="web bot hr voice postfach"

# ---- installierter Dienst: Ablauf, kein apt update/upgrade, nur fehlende Pakete
mstdn_installed() { return 0; }
: > "$LOG"; : > "$APTLOG"; upd_dienst mastodon > "$T/out" 2>&1; rc=$?
is "$rc" 0 "Dienst: Rückgabe 0"
grep -q '^CALL mstdn_install' "$LOG"; t $(( $? == 0 )) "Dienst: Update-Funktion lief"
grep -q '^self_update update' "$LOG" && grep -q '^zs_start update' "$LOG" && grep -q '^zs_ok' "$LOG"; t $(( $? == 0 )) "Dienst: Installer aktuell halten + Zustand (wie ghostnode update)"
! grep -q 'apt-get update\|apt-get -y\|upgrade' "$APTLOG"; t $(( $? == 0 )) "Dienst: kein apt update / upgrade"
is "$(cat "$APTLOG")" "apt-get install -y -qq fehlt" "Dienst: nur das FEHLENDE Paket nachinstalliert, Vorhandenes nicht angefasst"
grep -q 'apt-get update übersprungen' "$LOG"; t $(( $? == 0 )) "Dienst: übersprungenes apt update wird gemeldet"
is "${GN_UPD_KEIN_APT:-?}" 0 "Dienst: Sperre nach dem Lauf wieder aus"
pxf_installed() { return 0; }; : > "$LOG"; upd_dienst "$(upd_kanon GhostPictures)" >/dev/null 2>&1; grep -q '^CALL pxf_install update' "$LOG"; t $(( $? == 0 )) "Dienst über Ghost-Namen (GhostPictures → pixelfed update, echter Stand-Wechsel)"
# Fehlschlag eines Dienstes: Rückgabe 1, zs_ok nicht
mx_installed() { return 0; }; mx_install() { echo "CALL mx_install $*" >> "$LOG"; return 7; }
: > "$LOG"; upd_dienst matrix >/dev/null 2>&1; rc=$?; is "$rc" 1 "Fehlschlag des Moduls → Rückgabe 1"; ! grep -q '^zs_ok' "$LOG"; t $(( $? == 0 )) "Fehlschlag: kein zs_ok"

# ---- Wrapper apt-get ohne Sperre = unverändert
GN_UPD_KEIN_APT=0; : > "$APTLOG"; apt-get update -qq; apt-get -y upgrade; is "$(wc -l < "$APTLOG" | tr -d ' ')" 2 "ohne Sperre: apt-get unverändert durchgereicht"
GN_UPD_KEIN_APT=1; : > "$APTLOG"; apt-get -s install x; apt-get -f install; apt-get -y -qq autoremove; apt-get install -y vorhanden=1.2 schon/stable
is "$(cat "$APTLOG" | tr '\n' '|')" "apt-get -s install x|apt-get -f install|" "mit Sperre: Simulation/Reparatur durch, autoremove und bereits Installiertes nicht"
GN_UPD_KEIN_APT=0

# ---- update server: nur Pakete
: > "$LOG"; : > "$APTLOG"; UPD_REBOOT_FILE=$T/nope; upd_server >/dev/null 2>&1; rc=$?
is "$rc" 0 "server: Rückgabe 0"
is "$(cat "$APTLOG" | tr '\n' '|')" "apt-get update -q|apt-get -y -q -o Dpkg::Options::=--force-confold -o Dpkg::Options::=--force-confdef upgrade|" "server: apt update dann upgrade, unbeaufsichtigt (confold)"
! grep -q '^CALL\|self_update\|zs_start' "$LOG"; t $(( $? == 0 )) "server: kein Dienst, kein Selbst-Update"
! grep -q '^WARN Neustart' "$LOG"; t $(( $? == 0 )) "server: ohne reboot-required kein Neustart-Hinweis"
touch "$T/reboot"; UPD_REBOOT_FILE=$T/reboot; : > "$LOG"; upd_server >/dev/null 2>&1; grep -q '^WARN Neustart nötig' "$LOG"; t $(( $? == 0 )) "server: mit reboot-required Hinweis auf Neustart"
export APT_RC=100; : > "$LOG"; o=$(upd_server 2>&1); rc=$?; unset APT_RC; is "$rc" 1 "server: apt-Fehler → Abbruch mit Code 1"
GN_UPD_KEIN_APT=1; : > "$APTLOG"; upd_server >/dev/null 2>&1; grep -q 'apt-get update -q' "$APTLOG" && grep -q 'upgrade' "$APTLOG"; t $(( $? == 0 )) "server: läuft auch dann wirklich, wenn die Dienste-Sperre gesetzt wäre (command apt-get)"
GN_UPD_KEIN_APT=0

# ---- Einbindung im Einstieg und in den Optionen
E=$REPO/server/ghostnode-root.sh
grep -q 'upd_ziel_lesen' "$E" && grep -Eq '^\s+server\) upd_server; exit \$\? ;;' "$E" && grep -Eq '^\s+dienste\) GN_UPD_KEIN_APT=1; UPD_STAND=update ;;' "$E" && grep -Eq '^\s+\*\) upd_dienst "\$UPD_ZIEL"; exit \$\? ;;' "$E"; t $(( $? == 0 )) "update-Zweig: server/dienste/<dienst> verteilt (Einstieg)"
grep -q "want web && upd_run_webseite" "$E"; t $(( $? == 0 )) "update ohne Argument nutzt dieselbe Webseiten-Funktion wie update webseite"
grep -q 'pxf_install "${UPD_STAND:-pflege}"' "$E" && grep -q 'mx_install "${UPD_STAND:-pflege}"' "$E" && grep -q 'dr_run pxf_install "${UPD_STAND:-pflege}"' "$E"; t $(( $? == 0 )) "update ohne Argument: Pixelfed/GhostChat/Darkroom nur Pflege wie bisher; bei „dienste“ (UPD_STAND=update) echter Stand-Wechsel"
grep -q 'if \[ "\$CMD" = update \]; then case "\$a" in -\*) die' "$E"; t $(( $? == 0 )) "Optionsprüfung: update nimmt ein Ziel, aber keine unbekannte Option"
grep -q 'upd_ziel_lesen' "$REPO/server/module/69-wings.sh" && grep -q "Auf einem reinen Wings-Knoten gibt es nur: ghostnode update" "$REPO/server/module/69-wings.sh"; t $(( $? == 0 )) "Wings-Knoten: update server|dienste|wings, sonst Hinweis"
HELP=$(env -i PATH=/usr/bin:/bin HOME="$T" bash "$E" hilfe < /dev/null 2>/dev/null)
grep -q 'update dienste' <<<"$HELP" && grep -q 'update <dienst>' <<<"$HELP" && grep -q 'update server' <<<"$HELP" && grep -q 'GhostSocials' <<<"$HELP"; t $(( $? == 0 )) "Hilfe nennt die neuen Formen und Ghost-Namen"
grep -q '@UPD_DIENSTE@' "$E" && grep -q 'upd_namen' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung: Dienstnamen (Platzhalter + sed)"
comp=$(sed -n '/^_ghostnode() {/,/^complete -o nospace/p' "$E" | sed 's/@UPD_DIENSTE@/'"$(upd_namen)"'/'); grep -q 'compgen -W "server dienste webseite' <<<"$comp"; t $(( $? == 0 )) "Vervollständigung nach „update“ enthält server, dienste, webseite …"

# ---- Agent: Erlaubt-Liste, kein Shell-Weg
root_agent_body > "$T/agent_body.py"; { echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
cat > "$T/agent_t.py" <<'PYT'
import sys, re, importlib.util
T = sys.argv[1]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
def sa(arg):
    r = a.special_action('update_dienst', arg)
    return 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
for g in ['webseite', 'nexus-live', 'mastodon', 'wings', 'gamehub']: print('G|%s|%s' % (g, sa(g)))
bad = ['', 'Webseite', 'webseite ', ' webseite', 'webseite;id', '$(id)', '--help', 'server', 'dienste', 'alles', 'ghostchat', 'bot --yes', 'bot\nid', '../x', 'mastodon\x00']
print('BAD', sum(1 for b in bad if sa(b) != 'ERR'), len(bad))
print('FIX', a.ACTIONS['update_dienste'])
print('RE', all(re.fullmatch(r'[a-z0-9_]{2,20}(:[a-z0-9-]{2,40})?', x) for x in ('update_dienst', 'update_dienste')))
print('NOCLAUDE', a.claude_kind('update_dienst', 'bot'), a.claude_kind('update_dienste', ''))
print('NOSU', a.su_only('update_dienst', 'bot'))
print('LIST', ' '.join(a.UPD_DIENSTE))
PYT
out=$(python3 -I "$T/agent_t.py" "$T" 2>&1)
grep -q "^G|webseite|/x update webseite --yes t=3600" <<<"$out" && grep -q "^G|nexus-live|/x update nexus-live --yes t=3600" <<<"$out"; t $(( $? == 0 )) "Agent: update_dienst <name> → ghostnode update <name> --yes (einzelne Argumente, kein Shell)"
grep -q "^BAD 0 " <<<"$out"; t $(( $? == 0 )) "Agent: alles außerhalb der Erlaubt-Liste (Großschrift, Leerzeichen, Shell-Zeichen, --help, server) abgelehnt"
grep -q "^FIX (\['bash', '/x', 'update', 'dienste', '--yes'\], 3600)" <<<"$out"; t $(( $? == 0 )) "Agent: update_dienste fester Auftrag"
grep -q "^RE True" <<<"$out"; t $(( $? == 0 )) "Agent: Auftragsnamen passen zur Namensprüfung der Auftragsdatei"
grep -q "^NOCLAUDE None None" <<<"$out"; t $(( $? == 0 )) "Agent: für Claude (Konnektor) nicht erlaubt"
echo "$out" | grep -q "^NOSU False"; t $(( $? == 0 )) "Agent: kein RootAdmin-Sonderfall nötig (normale Prüfung: Server-Code/Freigabe)"
AL=$(sed -n 's/^LIST //p' <<<"$out"); SL="${UPD_DIENSTE[*]}"; is "$AL" "$SL" "Liste im Agent = Liste im Root-Script"
PL=$(php -r 'define("X",1); $s=file_get_contents($argv[1]); preg_match("/const SV_UPD_DIENSTE = \[(.*?)\];/s",$s,$m); echo implode(" ", array_map(fn($x)=>trim($x," \x27"), explode(",",$m[1])));' "$REPO/inc/admin/server_tab.php")
is "$PL" "$SL" "Liste in der Webseite (SV_UPD_DIENSTE) = Liste im Root-Script"
php -l "$REPO/inc/admin/server_tab.php" >/dev/null; t $(( $? == 0 )) "PHP-Syntax server_tab.php"
grep -q "case 'update_dienst': return in_array(\$arg, SV_UPD_DIENSTE, true)" "$REPO/inc/admin/server_tab.php" && grep -q "'update_dienste' => " "$REPO/inc/admin/server_tab.php"; t $(( $? == 0 )) "Webseite: Auftrag update_dienst prüft die Erlaubt-Liste, update_dienste ist bekannt"

echo "update_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
