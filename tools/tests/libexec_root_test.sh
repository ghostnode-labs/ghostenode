#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen; Einfachanführungen mit „$“ sind Absicht
# Tests für server/libexec/* (Programme, die ghostnode-root.sh nach /usr/local/sbin installiert: ghostnode-cron, -backup, -run, -watchdog, -agent)
# und gn_libexec_install (server/module/23-cron.sh). Alles in einem Wegwerf-Ordner, nichts außerhalb wird angelegt; keine echten Dienste.
#  1. Syntax: bash -n + shellcheck -S error (falls vorhanden) für die Shell-Programme, Python-Übersetzung des Agents (ohne Dateien zu schreiben).
#  2. Platzhalter: nur die erlaubten @NAME@, je Programm; der Agent behält die Marker gn-superuser-agent.
#  3. BEWEIS „wie früher“: die alte setup_cron aus der Git-Geschichte (OLD_REV, Heredocs) und die neue erzeugen mit denselben
#     Werten (auch mit Leerzeichen, /, &, $, \, Anführungszeichen, mehrzeiliger Cloud-Hook, ohne Webseite) dieselben Dateien (cmp) und Rechte.
#     Die alte Ausgabe mit Platzhalter-Werten (BASE) ist exakt server/libexec/* – bis auf die im Test wörtlich genannten S2-Änderungen
#     (Vertrauensprüfung vor dem Laden, siehe 3b); der Einbau-Mechanismus wird mit BASE für alle Programme byte-genau geprüft (3c).
# Aufruf: bash tools/tests/libexec_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"
LX=$ROOT_SERVER_DIR/libexec; MOD=$ROOT_SERVER_DIR/module/23-cron.sh
REPO=$(cd "$HERE/../.." && pwd)
OLD_REV=33f650d5859a0789a9b549804a10a81b3a153736   # letzter Stand mit den Heredocs in 23-cron.sh
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

# ---- 1. Syntax
PROGS=(ghostnode-cron.sh ghostnode-backup.sh ghostnode-run.sh ghostnode-watchdog.sh ghostnode-agent.py ghostnode-motd.py ghostnode-videocheck.py gn_raumrechte.py ghostnode-push.sh ghostnode-admindl.py)   # gn_raumrechte.py: Synapse-Modul (71-matrix.sh, mx_raum_files)
for f in "${PROGS[@]}"; do [ -f "$LX/$f" ]; t $(( $? == 0 )) "libexec/$f vorhanden"; done
[ "$(find "$LX" -type f | wc -l)" = "${#PROGS[@]}" ]; t $(( $? == 0 )) "libexec enthält genau die erwarteten Programme"
for f in "${PROGS[@]}"; do case "$f" in *.sh) bash -n "$LX/$f" 2> "$T/syn.err"; t $(( $? == 0 )) "bash -n $f $(head -c 200 "$T/syn.err")";; esac; done
if command -v shellcheck >/dev/null 2>&1; then
    for f in "${PROGS[@]}"; do case "$f" in *.sh) shellcheck -S error "$LX/$f" > "$T/sc.out" 2>&1; t $(( $? == 0 )) "shellcheck -S error $f $(head -c 300 "$T/sc.out")";; esac; done
else echo "(shellcheck fehlt – übersprungen)"; fi
python3 -I -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "$LX/ghostnode-agent.py" 2> "$T/py.err"; t $(( $? == 0 )) "Python übersetzt: ghostnode-agent.py $(head -c 200 "$T/py.err")"
python3 -I -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "$LX/gn_raumrechte.py" 2> "$T/py.err"; t $(( $? == 0 )) "Python übersetzt: gn_raumrechte.py $(head -c 200 "$T/py.err")"
head -n1 "$LX/ghostnode-agent.py" | grep -qx '#!/usr/bin/env python3'; t $(( $? == 0 )) "Agent: Shebang"
for f in ghostnode-cron.sh ghostnode-run.sh; do head -n1 "$LX/$f" | grep -qx '#!/bin/sh'; t $(( $? == 0 )) "$f: Shebang /bin/sh"; done
for f in ghostnode-backup.sh ghostnode-watchdog.sh ghostnode-push.sh; do head -n1 "$LX/$f" | grep -qx '#!/bin/bash'; t $(( $? == 0 )) "$f: Shebang /bin/bash"; done
grep -q '^# >>> gn-superuser-agent' "$LX/ghostnode-agent.py" && grep -q '^# <<< gn-superuser-agent$' "$LX/ghostnode-agent.py"; t $(( $? == 0 )) "Agent: Marker gn-superuser-agent bleiben in der Python-Datei"
# Tests (root_src/root_block/root_agent_body) finden Texte und Marker weiter
root_grep -q 'ROOT_SCRIPT = "@ROOT_SCRIPT@"'; t $(( $? == 0 )) "root_src enthält server/libexec"
bash -n "$(root_src_file)"; t $(( $? == 0 )) "bash -n über root_src (mit libexec als Heredoc-Text)"
[ "$(root_agent_body | head -n1 | cut -c1-6)" = "import" ]; t $(( $? == 0 )) "root_agent_body beginnt hinter dem Kopf"

# ---- 2. Platzhalter (erlaubt je Programm)
declare -A ALLOW=(
    [ghostnode-cron.sh]="CONF_DIR WEB_DIR"
    [ghostnode-backup.sh]="APP_USER BACKUP_CONF BACKUP_RECIPIENTS CLOUD_BACKUP_HOOK CONF_DIR DB_ENGINE DB_NAME WANT_WEB WEB_DIR"
    [ghostnode-run.sh]="" [ghostnode-watchdog.sh]="" [ghostnode-agent.py]="APP_USER ROOT_SCRIPT" [ghostnode-motd.py]="" [ghostnode-videocheck.py]="" [gn_raumrechte.py]="" [ghostnode-push.sh]="APP_USER PUSH_ENV WEB_DIR" [ghostnode-admindl.py]="")
for f in "${PROGS[@]}"; do
    got=$(grep -oE '@[A-Z][A-Z_]*@' "$LX/$f" | tr -d '@' | LC_ALL=C sort -u | tr '\n' ' '); got=${got% }
    [ "$got" = "${ALLOW[$f]}" ]; t $(( $? == 0 )) "Platzhalter in $f: „$got“ (erwartet „${ALLOW[$f]}“)"
done
for k in WANT_WEB CLOUD_BACKUP_HOOK; do [ "$(grep -c "@$k@" "$LX/ghostnode-backup.sh")" = 1 ]; t $(( $? == 0 )) "Backup: @$k@ genau einmal"; done
[ "$(grep -c '@ROOT_SCRIPT@' "$LX/ghostnode-agent.py")" = 1 ] && [ "$(grep -c '@APP_USER@' "$LX/ghostnode-agent.py")" = 1 ]; t $(( $? == 0 )) "Agent: Platzhalter je genau einmal (Kopf)"
grep -q '/usr/local/sbin/ghostnode-\(cron\|backup\|run\|watchdog\|agent\)' "$MOD"; t $(( $? == 0 )) "23-cron.sh nennt die Zielpfade"
grep -q 'cat > /usr/local/sbin/ghostnode-\|<<.\?EOF2\?' "$MOD"; t $(( $? != 0 )) "23-cron.sh enthält keine Programm-Heredocs mehr"

# ---- 3. Gleichheit alt ↔ neu
if ! git -C "$REPO" cat-file -e "$OLD_REV:server/module/23-cron.sh" 2>/dev/null; then
    echo "(Git-Stand $OLD_REV nicht verfügbar, z. B. flacher Klon – Gleichheitsbeweis übersprungen)"
else
    git -C "$REPO" show "$OLD_REV:server/module/23-cron.sh" > "$T/old23.sh"
    # Nur die Schreibziele der Programme werden in den Wegwerf-Ordner gelenkt (nicht der Text in den Heredocs)
    redirect() { sed -E "s#((cat >>? )|(chmod [0-9]+ )|(gn_libexec_install [a-z.-]+ ))/usr/local/sbin/(ghostnode-[a-z]+)( <<|\$|;| )#\\1$2/sbin/\\5\\6#"; }
    mkfn() {   # mkfn OUT → $T/fn.old.sh / $T/fn.new.sh
        { awk '/^setup_cron\(\) \{/{f=1} f{print} f && /^    chmod 700 \/usr\/local\/sbin\/ghostnode-agent$/{exit}' "$T/old23.sh"; echo '}'; } | redirect x "$1" > "$T/fn.old.sh"
        { awk '/^gn_libexec_install\(\) \{/{f=1} f{print} f && /^}$/{exit}' "$MOD"
          awk '/^setup_cron\(\) \{/{f=1} f{print} f && /gn_libexec_install ghostnode-agent\.py /{exit}' "$MOD" | redirect x "$1"; echo '}'; } > "$T/fn.new.sh"
    }
    cat > "$T/run.sh" <<'EOS'
set -Eeuo pipefail
# $1 = old|new, $2 = Ausgabeordner; alle Werte kommen aus der Umgebung
MODE=$1; OUT=$2; mkdir -p "$OUT/sbin"
step() { :; }; install_quiet() { :; }; warn() { :; }; ok() { :; }; die() { echo "DIE: $*" >&2; exit 9; }; ensure_backup_recipient() { :; }
cloud_install_uploader() { :; }; cloud_migrate() { :; }; cloud_enabled_names() { :; }; cloud_rclone_install() { :; }; old_mirror_notice() { :; }
cloud_backup_hook() { printf '%b' "$HOOK"; }
chgrp() { :; }
chmod() { case "${2:-}" in /var/lib/*) ;; *) command chmod "$@" ;; esac; }
readlink() { printf '%s\n' "$FAKE_RS"; }
want() { if [ -n "${SENTINEL:-}" ] && [ "$BASHPID" != "$$" ]; then printf '@WANT_WEB@'; return 1; fi; [ "$1" = web ] && [ "$WANT_WEB" = 1 ]; }
install() {   # ersetzt install(1): -d tut nichts; sonst -m MODE -o U -g G QUELLE ZIEL (Besitzer nur auf echtem Server)
    local mode='' a; local -a args=()
    while [ $# -gt 0 ]; do case "$1" in -d) return 0 ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) args+=("$1"); shift ;; esac; done
    cp "${args[0]}" "${args[1]}"; command chmod "$mode" "${args[1]}"
}
GN_MOD_DIR=$MODDIR; APP_USER=${APP_USER:-ghostnode}
. "$FN"
setup_cron
EOS
    CASES=(A B C D E)
    caseenv() {   # setzt die Werte des Falls (Ausgabe: env-Zuweisungen, eine je Zeile)
        case "$1" in
            A) printf '%s\n' CONF_DIR=/etc/ghostnode WEB_DIR=/var/www/ghostnode DB_ENGINE=mariadb DB_NAME=ghostnode OLD_DB_MIRROR=1 OLD_DB_NAME=olddb OLD_DB_HOST=old.example.net \
                BACKUP_RECIPIENTS=/etc/ghostnode/backup-recipients.txt BACKUP_CONF=/etc/ghostnode/backup.conf FAKE_RS=/opt/ghostnode/server/ghostnode-root.sh WANT_WEB=1 \
                'HOOK=if true; then\n    echo "cloud"\nfi\n' ;;
            B) printf '%s\n' 'CONF_DIR=/etc/my ghost & node/$x' 'WEB_DIR=/var/www/gn site/\1&/$(id)/`x`' 'DB_ENGINE=mari adb' "DB_NAME=db'name\"q" OLD_DB_MIRROR=1 'OLD_DB_NAME=o\ld & db' \
                'OLD_DB_HOST=host ${HOME} @WEB_DIR@' 'BACKUP_RECIPIENTS=/etc/g n/rec & ip.txt' 'BACKUP_CONF=/etc/g\\n/b*.conf' 'FAKE_RS=/opt/gn dir/&/root.sh' WANT_WEB=1 \
                'HOOK=# Cloud & \\1 $HOME `id` "q" '"'"'s'"'"'\nline2 @CONF_DIR@\n\n' ;;
            C) printf '%s\n' CONF_DIR=/etc/ghostnode WEB_DIR=/var/www/ghostnode DB_ENGINE=sqlite DB_NAME=ghostnode OLD_DB_MIRROR=0 OLD_DB_NAME= OLD_DB_HOST=- \
                BACKUP_RECIPIENTS=/etc/ghostnode/rec.txt BACKUP_CONF=/etc/ghostnode/backup.conf FAKE_RS=/usr/local/bin/ghostnode WANT_WEB=0 HOOK= ;;   # ohne Webseite: kein ghostnode-cron
            D) printf '%s\n' CONF_DIR=/e WEB_DIR=/w DB_ENGINE=mariadb DB_NAME=n OLD_DB_MIRROR=1 OLD_DB_NAME=x OLD_DB_HOST=h BACKUP_RECIPIENTS=/r BACKUP_CONF=/c FAKE_RS=/s WANT_WEB=1 \
                'APP_USER=app user&1' 'HOOK=a\\\\b &&\n' ;;   # Benutzer mit Leerzeichen/&; Backslashes im Hook (als %b: „a\\b“ → „a\b“)
            E) printf '%s\n' CONF_DIR=/etc/ghostnode WEB_DIR=/var/www/ghostnode DB_ENGINE=mariadb DB_NAME=ghostnode OLD_DB_HOST=h BACKUP_RECIPIENTS=/r BACKUP_CONF=/c FAKE_RS=/s WANT_WEB=1 HOOK=x ;;   # OLD_DB_MIRROR/NAME ungesetzt → Vorgaben 0/leer
        esac
    }
    fill_old() {   # fill_old FALL DATEI → DATEI.alt: Platzhalter OLD_DB_*, die setup_cron seit 2026-12-08 nicht mehr übergibt, mit den Werten der alten setup_cron
        local m=0 n='' h='' l s
        while IFS= read -r l; do case "$l" in OLD_DB_MIRROR=*) m=${l#*=} ;; OLD_DB_NAME=*) n=${l#*=} ;; OLD_DB_HOST=*) h=${l#*=} ;; esac; done < <(caseenv "$1")
        s=$(cat "$2"; printf x); s=${s%x}
        s=${s//"@OLD_DB_MIRROR@"/"$m"}; s=${s//"@OLD_DB_NAME@"/"$n"}; s=${s//"@OLD_DB_HOST@"/"$h"}
        printf '%s' "$s" > "$2.alt"
    }
    runcase() {   # runcase old|new FALL OUT
        mkfn "$3"
        local fn=$T/fn.$1.sh; local -a ev=(); local l
        while IFS= read -r l; do ev+=("$l"); done < <(caseenv "$2")
        ( cd "$T" && env -i PATH="$PATH" HOME="$T" FN="$fn" MODDIR="${4:-$ROOT_SERVER_DIR/module}" "${ev[@]}" bash "$T/run.sh" "$1" "$3" > "$3.log" 2>&1 )
    }
    later() {   # spätere, gewollte Änderungen nach dem Umzug auf die alte Ausgabe anwenden – alles andere muss weiter byte-gleich sein
        [ -f "$1" ] || return 0
        python3 -I - "$1" "$LX/ghostnode-agent.py" <<'PYL'
import sys
p = sys.argv[1]; s = open(p).read()
old = "    for f in sorted(glob.glob(REQ + '/*.json'), key=lambda x: os.lstat(x).st_mtime):\n"
new = ("    def _mtime(x):   # Datei kann zwischen glob und lstat verschwinden (Web-Benutzer räumt auf) – nie den ganzen Lauf abbrechen\n"
       "        try: return os.lstat(x).st_mtime\n"
       "        except OSError: return 0\n"
       "    for f in sorted(glob.glob(REQ + '/*.json'), key=_mtime):\n")
if s.count(old) == 1: s = s.replace(old, new)
o2 = "        rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-' + act.replace(':', '-')] + cmd, t, inp)\n"
n2 = ("        # S1: läuft gerade ein anderer ghostnode-Lauf (z. B. Update), wartet der Auftrag bis zur halben Zeit auf die globale Sperre statt sofort zu scheitern\n"
      "        os.environ['GN_LOCK_WAIT'] = str(max(30, t // 2))\n"
      "        try: rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-' + act.replace(':', '-')] + cmd, t, inp)\n"
      "        finally: os.environ.pop('GN_LOCK_WAIT', None)   # Hintergrund-Läufe (Ticks) sollen bei Sperre weiter still überspringen\n")
if s.count(o2) == 1: s = s.replace(o2, n2)
# Dokumente: stündlicher Abgleich des Supporter-Speichers (Block gn-docs) – Funktion vor msr_tick + Aufruf in der Hauptschleife
a3 = "# 9.6: Mastodon (Block \u201egn-mastodon\u201c): jede Minute"
n3 = ("# Dokumente (Block \u201egn-docs\u201c): einmal pro Stunde \u201eghostnode docs supporter auto\u201c \u2013 Supporter-Speicher (Rolle \u201eSupporter\u201c + eingetragener CryptPad-Schl\u00fcssel)\n"
      "# mit den CryptPad-Regeln abgleichen; das Root-Script schreibt nur bei \u00c4nderung und startet CryptPad dann neu.\n"
      "DOCSUP_EVERY = 3600; DOCSUP_MARK = S + '/.docs-supporter-tick'\n"
      "def docsup_tick(now=None):\n"
      "    now = time.time() if now is None else now\n"
      "    if not os.path.exists('/etc/ghostnode/docs.conf'): return False\n"
      "    try:\n"
      "        if now - os.path.getmtime(DOCSUP_MARK) < DOCSUP_EVERY: return False\n"
      "    except FileNotFoundError: pass\n"
      "    open(DOCSUP_MARK, 'w').close(); os.utime(DOCSUP_MARK, (now, now))\n"
      "    subprocess.Popen(['bash', ROOT_SCRIPT, 'docs', 'supporter', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)\n"
      "    return True\n") + a3
if s.count(a3) == 1: s = s.replace(a3, n3)
a4 = "    try: msr_tick()\n    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'mastodon: ' + repr(e) + '\\n')\n"
n4 = a4 + "    try: docsup_tick()\n    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'docs-supporter: ' + repr(e) + '\\n')\n"
if s.count(a4) == 1: s = s.replace(a4, n4)
# 🔌 Claude-Konnektor „Server-Aktionen“ (Block gn-claude-agent, Test aktionen_root_test.sh): Block wörtlich aus libexec vor job_allowed, neue Lese-Aufträge,
# mstdn_quelle nur RootAdmins, „via“ in requests() – genau diese Stellen, alles andere bleibt byte-gleich
L = open(sys.argv[2], encoding='utf-8').read() if len(sys.argv) > 2 else ''
i, j = L.find('# >>> gn-claude-agent'), L.find('# <<< gn-claude-agent\n')
a5 = 'def job_allowed(act, arg, by, otp, appr, rid):\n'
if i >= 0 and j > i and s.count(a5) == 1: s = s.replace(a5, L[i:j + len('# <<< gn-claude-agent\n')] + a5)
a6 = "    if act == 'apt_upgrade':"
n6 = ("    if act in ('tempo_status', 'mstdn_status'):   # 🔌 nur lesen (Claude „Server-Aktionen“): ghostnode tempo status | mastodon status\n"
      "        if arg != '': return (['sh', '-c', 'echo \"Ungültige Angabe\"; exit 1'], 5)\n"
      "        return (['bash', ROOT_SCRIPT, 'tempo', 'status'] if act == 'tempo_status' else ['bash', ROOT_SCRIPT, 'mastodon', 'status'], 120)\n"
      "    if act == 'mstdn_quelle':   # 🔌 ghostnode mastodon quelle status|original|ghostnode – Umschalten nur RootAdmins (su_only), mit Freigabe-Geräten nur mit Freigabe\n"
      "        if arg not in ('status', 'original', 'ghostnode'): return (['sh', '-c', 'echo \"Ungültige Angabe (status|original|ghostnode)\"; exit 1'], 5)\n"
      "        return (['bash', ROOT_SCRIPT, 'mastodon', 'quelle', arg], 120 if arg == 'status' else 7200)   # Fork bauen dauert\n") + a6
if s.count(a6) == 1: s = s.replace(a6, n6)
a7 = "    if act == 'cloud_remove': return len(p) > 1 and p[1] == 'zugang'              # Zugang (+ SSH-Schlüssel) mit löschen\n"
n7 = a7 + "    if act == 'mstdn_quelle': return arg in ('original', 'ghostnode')               # Mastodon-Abbilder umschalten (Neubau/Neustart)\n"
if s.count(a7) == 1: s = s.replace(a7, n7)
a8 = "        appr = r.get('approval') if 'approval' in r else None   # 🔐 Freigabe aus der Admin-App (prüft job_allowed/approval_check selbst)\n"
n8 = a8 + "        via = r.get('via')   # 🔌 „claude“: Auftrag aus dem Claude-Konnektor → nur feste Liste, ändernde nur mit Geräte-Freigabe (gn-claude-agent)\n"
if s.count(a8) == 1: s = s.replace(a8, n8)
a9 = "        ok, why, fgnote = job_allowed(act, arg, by, otp, appr, rid)   #"
n9 = ("        if via is not None: ok, why, fgnote = (False, 'Root-Script: ' + rs_why, '') if not rs_ok else claude_job_allowed(act, arg, by, appr, rid) if via == 'claude' else (False, 'Unbekannte Herkunft des Auftrags.', '')\n"
      "        else: ok, why, fgnote = job_allowed(act, arg, by, otp, appr, rid)   #")
if s.count(a9) == 1: s = s.replace(a9, n9)
a10 = "        if fgnote: d['approval'] = fgnote[:200]\n        write(d)\n"
n10 = "        if fgnote: d['approval'] = fgnote[:200]\n        if via == 'claude': d['via'] = 'claude'\n        write(d)\n"
if s.count(a10) == 1: s = s.replace(a10, n10)
# Auftragsnamen dürfen Ziffern enthalten (sonst wurde f2b_unban still verworfen)
a11 = "re.fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', act)"
if s.count(a11) == 1: s = s.replace(a11, "re.fullmatch(r'[a-z0-9_]{2,20}(:[a-z0-9-]{2,40})?', act)")
# ⬆️ Update-Freigabe per Passkey (Block gn-update-agent, Test updfreigabe_root_test.sh): Block wörtlich aus libexec nach gn-claude-agent, update_commit in
# special_action, eigene Prüfung + Einmal-Pins in requests(), update_info in status(), upd_tick nach requests() – genau diese Stellen
def seg(a, b):   # Text in L von a (einschließlich) bis b (ausschließlich)
    i = L.find(a); j = L.find(b, i + 1) if i >= 0 else -1
    return L[i:j] if i >= 0 and j > i else ''
u1 = seg('# >>> gn-update-agent', 'def job_allowed(act, arg, by, otp, appr, rid):\n')
if u1 and s.count(a5) == 1: s = s.replace(a5, u1 + a5)
a12 = "        by = re.sub(r'[^\\w .@-]', '?', by)\n"
u3 = seg("        if act == 'update_commit': upd_offers[0]", "        special = dns_action(")
if u3 and s.count(a12) == 1: s = s.replace(a12, a12 + u3)
# ⬆️ ghostnode update <dienst> (Block gn-update, Test update_root_test.sh): Erlaubt-Liste vor ACTIONS, Auftrag „update_dienste“ in ACTIONS, „update_dienst“ in special_action
u20 = seg("# ⬆️ „ghostnode update <dienst>“", "ACTIONS = {")
a20 = "ACTIONS = {'backup': ("
if u20 and s.count(a20) == 1: s = s.replace(a20, u20 + a20)
a21 = "           'update': (['bash', ROOT_SCRIPT, 'update', '--yes'], 1800),\n"
u21 = seg("           'update_dienste':", "           'check':")
if u21 and s.count(a21) == 1: s = s.replace(a21, a21 + u21)
a22 = "    if act == 'apt_upgrade':"
u22 = seg("    if act == 'update_dienst':", a22)
if u22 and s.count(a22) == 1: s = s.replace(a22, u22 + a22)
a17 = "    gid = grp.getgrnam(APP_GROUP).gr_gid\n"
u10 = seg("    upd_offers = [0]", "    def _mtime(x):")
if u10 and s.count(a17) == 1: s = s.replace(a17, a17 + u10)
a18 = "        try: os.unlink(f)\n        except Exception: pass\n        if not isinstance(r, dict): continue\n"
u11 = seg("        if isinstance(r, dict) and r.get('action') == 'update_commit' and upd_offers", "        try: os.unlink(f)\n        except Exception: pass\n        if not isinstance(r, dict)")
if u11 and s.count(a18) == 1: s = s.replace(a18, u11 + a18)
a13 = "    for f in glob.glob(RES + '/*.json'):\n"
u4 = seg("    try: upd_answers(gid)", a13)
if u4 and s.count(a13) == 1: s = s.replace(a13, u4 + a13)
a15 = "    try:   # 🔄 Updates (Block „gn-versionen“)"
u6 = seg("    try: out['update_info'] = upd_info()", a15)
if u6 and s.count(a15) == 1: s = s.replace(a15, u6 + a15)
a16 = "    if len(sys.argv) == 3 and sys.argv[1] == '--ssh-password': sys.exit(ssh_password(sys.argv[2]))\n"
u8 = seg("    if len(sys.argv) >= 2 and sys.argv[1].startswith('--upk-reg-')", "    try: status()\n")
if u8 and s.count(a16) == 1: s = s.replace(a16, a16 + u8)
u9 = seg("    try: upd_panic_tick()", "    requests()\n    try: upd_tick()")
u7 = L[L.find("    try: upd_tick()"):] if L.find("    try: upd_tick()") > 0 else ''
if u7 and u9 and s.endswith('    requests()\n'): s = s[:-len('    requests()\n')] + u9 + '    requests()\n' + u7
# ☁️ Nextcloud (Block gn-nextcloud, Test nextcloud_root_test.sh): Stand in status() direkt nach den Dokumenten + Dienst in SERVICES – genau diese Stellen
a19 = "            out['docs'] = d\n    except Exception: pass\n"
u19 = seg("    try:   # \u2601\ufe0f Nextcloud", "    try:   # 9.7: Mailserver")
if u19 and s.count(a19) == 1: s = s.replace(a19, a19 + u19)
a20 = "'ghostnode-mastodon', 'ghostnode-docs', 'postfix', 'rspamd']"
if s.count(a20) == 1: s = s.replace(a20, "'ghostnode-mastodon', 'ghostnode-docs', 'postfix', 'rspamd', 'ghostnode-nextcloud']")
# ☁️ Nextcloud-Werkzeuge (Block gn-nctool-agent, Test nextcloud_root_test.sh): Block wörtlich vor special_action, Aufruf in special_action, su_only – genau diese Stellen
a21 = "def special_action(act, arg):\n    # nur diese Aufträge mit Argument – jedes Argument wird streng geprüft, nie an eine Shell gegeben\n"
u21 = seg('# >>> gn-nctool-agent', 'def special_action(act, arg):\n')
if u21 and s.count(a21) == 1: s = s.replace(a21, u21 + a21 + "    if act == 'nc_tool': return nct_action(arg)   # ☁️ Nextcloud-Werkzeuge (Block gn-nctool-agent)\n"
    + "    if act == 'dienst': return dst_action(arg)   # 🧩 Zentrale → Dienste (Block gn-dienste-agent)\n"
    + "    if act == 'matrix_bruecke': return mxb_action(arg)   # 🔗 GhostChat-Brücken (Block gn-matrixbruecke-agent)\n")   # u21 enthält auch die Blöcke gn-dienste-agent und gn-matrixbruecke-agent (stehen direkt danach)
a22 = "    if act == 'mstdn_quelle': return arg in ('original', 'ghostnode')               # Mastodon-Abbilder umschalten (Neubau/Neustart)\n"
if s.count(a22) == 1: s = s.replace(a22, a22 + "    if act == 'nc_tool': return nct_su_only(arg)                                    # ☁️ 2FA abschalten, Papierkorb/Versionen aller Konten leeren\n"
    + "    if act == 'dienst': return dst_su_only(arg)                                     # 🧩 Rollen, entsperren, freigeben, Registrierung/Föderation/Import an\n")
a23 = "        seal = None\n        log('ausgeführt %s von %s' % (act, by))\n"
if s.count(a23) == 1: s = s.replace(a23, "        seal = None\n        if act == 'nc_tool': cmd = nct_env(cmd, by, fgnote)   # ☁️ Herkunft + geprüftes RootAdmin-Merkmal (gn-nctool-agent)\n        log('ausgeführt %s von %s' % (act, by))\n")
a24 = "   # nie Passwörter/Schlüssel in results/ (für die Webseite lesbar)\n"
# N1: Konto-Werkzeug eines RootAdmins mit Freigabe (Block in job_allowed direkt nach der kritischen Freigabe)
a25 = "            ok, why = approval_check(appr, rid, act, arg, by)\n            return ok, why, (why if ok else '')\n        return True, '', ''\n"
if s.count(a25) == 1: s = s.replace(a25, "            ok, why = approval_check(appr, rid, act, arg, by)\n            return ok, why, (why if ok else '')\n        if act == 'nc_tool' and appr is not None and approvers()[0] != 'aus':   # ☁️ Konto-Werkzeug mit Freigabe: Gerät bestätigt → RootAdmin-Merkmal (N1)\n            ok, why = approval_check(appr, rid, act, arg, by)\n            return ok, why, (why if ok else '')\n        return True, '', ''\n")
if s.count(a24) == 1: s = s.replace(a24, a24 + "        if act == 'nc_tool': o = nct_mask(o)   # ☁️ auch Freigabe-Links (/s/<Token>)\n")
# 📸 Pixelfed (Block gn-pixelfed, Test pixelfed_root_test.sh): zwei feste Aufträge ohne Argument in ACTIONS – genau diese Stelle (Stand: im Nextcloud-Abschnitt oben)
a26 = "           'backup_verify': (['bash', ROOT_SCRIPT, 'backup', 'pruefen'], 900)}   # 💾 neuestes Archiv prüfen (nie entschlüsseln)\n"
u26 = seg("           'backup_verify':", "CLOUD_CONF = ")
if u26 and s.count(a26) == 1: s = s.replace(a26, u26)
open(p, 'w').write(s)
PYL
    }
    # ---- 3a. Grundlage BASE = alte Heredoc-Ausgabe mit Platzhalter-Werten (+ later) – so sahen die libexec-Dateien vor S2 aus
    mkfn "$T/oS"
    ( cd "$T" && env -i PATH="$PATH" HOME="$T" FN="$T/fn.old.sh" MODDIR="$ROOT_SERVER_DIR/module" SENTINEL=1 \
        CONF_DIR=@CONF_DIR@ WEB_DIR=@WEB_DIR@ DB_ENGINE=@DB_ENGINE@ DB_NAME=@DB_NAME@ OLD_DB_MIRROR=@OLD_DB_MIRROR@ OLD_DB_NAME=@OLD_DB_NAME@ OLD_DB_HOST=@OLD_DB_HOST@ \
        BACKUP_RECIPIENTS=@BACKUP_RECIPIENTS@ BACKUP_CONF=@BACKUP_CONF@ APP_USER=@APP_USER@ FAKE_RS=@ROOT_SCRIPT@ WANT_WEB=1 HOOK=@CLOUD_BACKUP_HOOK@ \
        bash "$T/run.sh" old "$T/oS" > "$T/oS.log" 2>&1 ); rs=$?; later "$T/oS/sbin/ghostnode-agent"; t $(( rs == 0 )) "Platzhalter-Lauf der alten setup_cron $(head -c 200 "$T/oS.log")"
    mkdir -p "$T/base/module" "$T/base/libexec"
    for f in cron.sh backup.sh run.sh watchdog.sh agent.py; do cp "$T/oS/sbin/ghostnode-${f%.*}" "$T/base/libexec/ghostnode-$f" 2>/dev/null; done
    # ---- 3b. Gezielter Vergleich: libexec heute == BASE bis auf die ausdrücklich genannten S2-Änderungen (Vertrauensprüfung vor dem Laden).
    # Warum nicht mehr byte-gleich: S2 ändert vier Programme gewollt. Statt die alte Ausgabe mit Werten umzuschreiben, wird hier auf
    # Platzhalter-Ebene zurückgerechnet: neue Prüffunktion (Block von „# S2:“ bis „}“) entfernen, geänderte Zeilen wörtlich zurücksetzen –
    # das Ergebnis muss BASE byte-genau sein. Jede andere Änderung fällt auf. ghostnode-run bleibt unverändert (BASE == libexec).
    python3 -I - "$T/base/libexec" "$LX" > "$T/s2.out" 2>&1 <<'PYS2'
import sys, re
B, L = sys.argv[1:3]
fail = []
def cut(s, start, end, repl, f):
    # Block von der Zeile, die mit start beginnt, bis einschließlich der ersten Zeile == end danach → repl (genau einmal)
    a = [m.start() for m in re.finditer('(?m)^' + re.escape(start), s)]
    if len(a) != 1: fail.append('%s: Blockanfang %r %d× gefunden' % (f, start, len(a))); return s
    e = s.find('\n' + end + '\n', a[0])
    if e < 0: fail.append('%s: Blockende %r fehlt' % (f, end)); return s
    return s[:a[0]] + repl + s[e + len(end) + 2:]
def back(s, new, old, f):
    if s.count(new) != 1: fail.append('%s: S2-Zeile %d× gefunden: %r' % (f, s.count(new), new[:90])); return s
    return s.replace(new, old)
SPEC = {
 'ghostnode-backup.sh': ([('# Drosselung (Vorfall 25.12.2026', 'fi', ''),
    ('# S2: Dateien, die dieses Programm', '}', ''),
                          # 2026-12-21: Rückgabecode 5 (zu wenig Platz) in der Übersicht; Arbeitsordner auf Platte + trap + Platzprüfung statt mktemp in /tmp
                          ('# Rückgabecodes (Übersicht, Einzelheiten am Ende)', '# · 2 = Archiv nicht geschrieben (Platte voll?), kein neues Backup · sonst = Abbruch (z. B. tar ab 2)', ''),
                          ('# Arbeitsordner (Vorfall 21.12.2026)', 'W=$(mktemp -d -p "$D" .arbeit.XXXXXX)', 'D=/var/backups/ghostnode; T=$(date +%Y-%m-%d_%H%M); W=$(mktemp -d)\nmkdir -p "$D"\n'),
                          # 2026-12-08: SQLite-Kopie statt Spiegel in die alte MySQL (Gegenstück in BCUTS: der alte Spiegel-Block in BASE)
                          ('    # SQLite-Kopie der Webseiten-Datenbank (Besitzerin 2026-12-08', '    rm -rf "$S" "$GN_SQ_LOG"; S=', '@@SQLITE_STATT_SPIEGEL@@\n')], [
    # 2026-12-25: versiegelte Originale und ihr privater Schlüssel nie im Archiv
    ('    # data/…/beweis-*.sealed: versiegelte Originale zu Meldungen (nur root lesbar, befristet) – nie vervielfältigen; getrennt sichern (ROOTSERVER.md)\n', ''),
    (" --exclude='beweis-*.sealed'", ''),
    ('# der private Schlüssel zu versiegelten Originalen bleibt draußen (sonst läge er beim Versiegelten)\n', ''),
    (' --exclude=etc/ghostnode/beweis.key', ''),
    ('GN_TMP=$(mktemp -p "$D" "ghostnode-$T.XXXXXX.tmp"); GN_TEILE=("$GN_TMP")   # eindeutiger Name; fürs Aufräumen, falls das Schreiben abbricht\n'
     'if [ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age >/dev/null; then\n'
     '    GN_ZIEL="$D/ghostnode-$T.tar.age"\n'
     '    # „if !“ statt „&&“-Kette: set -e greift dort nicht – bei voller Platte darf kein „erfolgreiches“ Backup ohne Archiv entstehen\n'
     '    if ! { tar -cf - -C "$W" . | age -R "@BACKUP_RECIPIENTS@" -o "$GN_TMP"; }; then echo "FEHLER: Archiv nicht verschlüsselt/geschrieben (Platte voll?) – kein neues Backup." >&2; exit 2; fi\n'
     'else\n'
     '    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2\n'
     '    GN_ZIEL="$D/ghostnode-$T.tar"\n'
     '    if ! tar -cf "$GN_TMP" -C "$W" .; then echo "FEHLER: Archiv nicht geschrieben (Platte voll?) – kein neues Backup." >&2; exit 2; fi\n'
     'fi\n'
     'mv -f "$GN_TMP" "$GN_ZIEL"\n',
     'if [ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age >/dev/null; then\n'
     '    tar -cf - -C "$W" . | age -R "@BACKUP_RECIPIENTS@" -o "$D/ghostnode-$T.tar.age.tmp" && mv -f "$D/ghostnode-$T.tar.age.tmp" "$D/ghostnode-$T.tar.age"\n'
     'else\n'
     '    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2\n'
     '    tar -cf "$D/ghostnode-$T.tar" -C "$W" .\n'
     'fi\n'),
    # 2026-12-25: Freigabe der Dienste-Löschung und ihr Lebenszeichen nie im Backup
    (' --exclude=etc/ghostnode/konto-dienste.an --exclude=etc/ghostnode/konto-dienste-puls.json', ''),
    ('chmod 600 "$D"/ghostnode-* 2>/dev/null || true\nGN_TEILE=()\nrm -rf "$W"; W=\n', 'chmod 600 "$D"/ghostnode-* 2>/dev/null || true\nrm -rf "$W"\n'),
    ('# 3 = Backup gespeichert, nur die SQLite-Kopie der Webseiten-Datenbank fehlt (Aufrufer dürfen weitermachen)\n',
     '# 3 = Backup gespeichert, nur der Spiegel in die alte MySQL fehlte (Aufrufer dürfen weitermachen)\n'),
    ('[ -r "$h" ] && gn_vertraut "$h" "Backup-Hook – übersprungen" && . "$h"; done', '[ -r "$h" ] && . "$h"; done'),
    ('[ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age', '[ -s "@BACKUP_RECIPIENTS@" ] && command -v age'),
    ('K=; if [ ! -e "@BACKUP_CONF@" ] || gn_vertraut "@BACKUP_CONF@" "Aufbewahrung – Vorgabe 14 Tage"; then K=$(', 'K=$('),
    ('2>/dev/null | head -n 1 || true); fi\n', '2>/dev/null | head -n 1 || true)\n'),
    ('# 4 = Backup gespeichert, aber unvollständig: eine unsichere Datei wurde ausgelassen (S2) – Aufrufer vor Änderungen brechen ab, Cloud-Kopie läuft\n'
     'if [ -n "$GN_UNSICHER" ]; then echo "WARNUNG: Backup gespeichert, aber unvollständig – unsichere Datei(en) ausgelassen: $GN_UNSICHER" >&2; SPIEGEL_FEHLER=4; fi\n', ''),
    # 2026-12-25: Lösch-Protokoll abgleichen (vor dem Sichern von data/) und monatlicher Rückspiel-Test (vor dem Verschlüsseln)
    ('    # Lösch-Protokoll (Konto-Nummer + Zeitpunkte) mit seiner Kopie außerhalb der Webseite abgleichen, bevor data/ gesichert wird\n    if [ -x /usr/local/bin/ghostnode ]; then /usr/local/bin/ghostnode backup loeschprotokoll </dev/null 9>&- || echo "WARNUNG: Lösch-Protokoll nicht abgeglichen (ghostnode backup nachloeschen)" >&2; fi\n', ''),
    ('# Rückspiel-Test höchstens einmal im Monat: genau die Teile dieses Archivs, bevor verschlüsselt wird (danach kann der Server sie nicht mehr\n# öffnen). Ergebnis in ghostnode backup test status und in der Zentrale; ein Fehler ändert nichts am Backup selbst.\nif [ -x /usr/local/bin/ghostnode ]; then\n    # shellcheck disable=SC2046   # ohne ionice darf an der Stelle nichts stehen\n    timeout -k 60 3600 nice -n 19 $(command -v ionice >/dev/null 2>&1 && echo ionice -c3) /usr/local/bin/ghostnode backup test --teile="$W" --name="ghostnode-$T.tar" --monatlich </dev/null 9>&- || echo "WARNUNG: Rückspiel-Test mit Hinweisen (ghostnode backup test status)" >&2\nfi\n', ''),
    # 2026-12-09: Import-Zugang (Token eines Cloud-Imports, ghostnode speicher import) nicht im Archiv
    ('# 📥 ohne etc/ghostnode/import: Token eines Cloud-Imports (US-Dienst) gehören nicht ins Archiv (ghostnode speicher import)\n'
     'tar -czf "$W/einstellungen.tar.gz" --exclude=etc/ghostnode/import -C / etc/ghostnode\n', 'tar -czf "$W/einstellungen.tar.gz" -C / etc/ghostnode\n'),
    # 2026-12-12: Fehler eines backup.d-Hooks (<NAME>_BACKUP_FEHLER) → Rückgabe 4 (Archiv unvollständig) – vorher still verschluckt
    ('# Hooks melden einen Fehler über <NAME>_BACKUP_FEHLER (z. B. PXF_BACKUP_FEHLER=1) – dann ist das Archiv unvollständig (Rückgabe 4, s. u.)\n'
     'GN_HOOKFEHLER=; for v in $(compgen -v); do case "$v" in *_BACKUP_FEHLER) if [ -n "${!v:-}" ] && [ "${!v}" != 0 ]; then GN_HOOKFEHLER="${GN_HOOKFEHLER:+$GN_HOOKFEHLER, }$v"; fi ;; esac; done\n', ''),
    ('if [ -n "$GN_HOOKFEHLER" ]; then echo "WARNUNG: Backup gespeichert, aber unvollständig – Teil-Backup fehlgeschlagen: $GN_HOOKFEHLER (Grund oben)" >&2; SPIEGEL_FEHLER=4; fi   # wie 4: Aufrufer vor Änderungen brechen ab\n', ''),
    # 2026-12-11: Ausweis-Kopien (data/idcheck, verschlüsselt, höchstens 7 Tage) nie im Backup
    ('    # data/idcheck: Ausweis-Kopien (verschlüsselt, höchstens 7 Tage) kommen nie ins Backup\n    # data/albums/r, data/albums/t: vorgelegte Bilder zu Meldungen (befristet, für die Entscheidung) – nie vervielfältigen\n    # data/cache: nur Zwischenspeicher (Bilder-/Feed-/Release-Cache, wird neu geholt) – nicht sichern; ändert sich laufend („file changed as we read it“)\n    # data/video-dl: heruntergeladene Videos (höchstens 24 Stunden, neu ladbar) – nie ins Backup\n    # data/medien-box: Zwischenspeicher der Medien-Galerie (Kopien aus der eigenen Storage Box, entstehen neu) – nicht vervielfältigen\n    # tar-Rückgabe 1 = eine Datei hat sich beim Lesen geändert (Archiv trotzdem vollständig lesbar) → nur Hinweis, kein Abbruch; ab 2 = echter Fehler\n    GN_TAR=0; tar --warning=no-file-changed -czf "$W/webseite-data.tar.gz" --exclude=data/idcheck --exclude=data/albums/r --exclude=data/albums/t --exclude=data/cache --exclude=data/medien-box --exclude=data/video-dl -C "@WEB_DIR@" data $( [ -d "@WEB_DIR@/uploads" ] && echo uploads ) 2> "$W/.tar.err" || GN_TAR=$?\n    if [ "$GN_TAR" = 1 ]; then echo "Hinweis: webseite-data – Dateien haben sich beim Sichern geändert (Archiv gespeichert): $(head -n 3 "$W/.tar.err" | tr \'\\n\' \' \' | cut -c1-300)" >&2\n    elif [ "$GN_TAR" != 0 ]; then cat "$W/.tar.err" >&2; exit "$GN_TAR"; fi\n    rm -f "$W/.tar.err"\n',
     '    tar -czf "$W/webseite-data.tar.gz" -C "@WEB_DIR@" data $( [ -d "@WEB_DIR@/uploads" ] && echo uploads )\n')]),
 'ghostnode-watchdog.sh': ([('# S2: setup.conf wird als root geladen', 'fi', '[ -r /etc/ghostnode/setup.conf ] && . /etc/ghostnode/setup.conf\n')], [
    ('[ -z "$W_UNSICHER" ] || echo "$W_UNSICHER" >&2   # am Ende noch einmal: ghostnode-run protokolliert nur die letzten Zeilen\n', '')]),
 'ghostnode-cron.sh': ([('# S2: web.env (Geheimnisse der Webseite)', 'if [ -r "@CONF_DIR@/web.env" ]; then gn_vertraut "@CONF_DIR@/web.env" || exit 1; set -a; . "@CONF_DIR@/web.env"; set +a; fi',
                        'set -a; [ -r @CONF_DIR@/web.env ] && . @CONF_DIR@/web.env; set +a\n')], []),
 'ghostnode-agent.py': ([('def path_trusted(p, kind=', "    return path_trusted(ROOT_SCRIPT, 'file', True)", ''),
                        # 2026-12-08: Zwischenspeicher safety.json für das Anmeldebild (ghostnode motd) – kein Gegenstück in BASE
                        ('def safety_refresh(c, now):', "    os.chmod(tmp, 0o640); os.chown(tmp, 0, grp.getgrnam(APP_GROUP).gr_gid); os.replace(tmp, f)", ''),
                        # 2026-12-09: Stand eines Cloud-Imports (ghostnode speicher import) – kein Gegenstück in BASE
                        ("SPI_JSON = S + '/speicher-import.json'", "            'check': {k: num(ck.get(k)) for k in ('time', 'rc', 'ok', 'missing', 'differ', 'errors', 'src_count', 'src_bytes', 'dst_count', 'dst_bytes')}}", '')], [
    # 2026-12-30: „Archive nur in der Cloud“ (ghostnode backup einstellen --nur-cloud=an) – nur gemeldet
    ("def backup_local_newest():\n    # „Archive nur in der Cloud“ (ghostnode backup einstellen --nur-cloud=an): lokal bleibt nur das neueste, ältere nach Cloud-Nachweis\n"
     "    if not os.path.lexists(BACKUP_CONF) or not path_trusted(BACKUP_CONF)[0]: return False\n    on = False\n    try:\n        for l in open(BACKUP_CONF).read(4096).splitlines():\n"
     "            m = re.fullmatch(r\"BACKUP_LOCAL_NEWEST='([01])'\", l)\n            if m: on = m.group(1) == '1'\n    except (OSError, UnicodeDecodeError): pass\n    return on\n", ''),
    ("'local_newest': backup_local_newest(), ", ''),
    # 2026-12-25: Ergebnis des Rückspiel-Tests (ghostnode backup test)
    ("BACKUP_RESTORETEST = S + '/backup-restoretest.status'   # „ghostnode backup test“: Monatslauf\nBACKUP_RESTORETEST_HAND = S + '/backup-restoretest-hand.status'   # … von Hand\n", ''),
    ("            elif k == 'state' and v in ('laeuft', 'abgebrochen', 'uebersprungen'): st[k] = v\n", ''),
    ('def backup_verify_info(path=None):\n    st = {}\n    try:\n        for l in open(path or BACKUP_VERIFY).read(4096).splitlines():', 'def backup_verify_info():\n    st = {}\n    try:\n        for l in open(BACKUP_VERIFY).read(4096).splitlines():'),
    ("    r = backup_verify_info(BACKUP_RESTORETEST)\n    if r: out['restoretest'] = r\n    h = backup_verify_info(BACKUP_RESTORETEST_HAND)\n    if h: out['restoretest_hand'] = h\n", ''),
    # 2026-12-21: Agent-Zeitgrenze fürs Backup 5 h (Mailcow mit Postfächern bis 4 h)
    ("ACTIONS = {'backup': ([ '/usr/local/sbin/ghostnode-backup'], 18000),   # 5 h: Mailcow mit Postfächern darf bis 4 h (MCOW_BACKUP_TIMEOUT), dazu Cloud-Ziele",
     "ACTIONS = {'backup': ([ '/usr/local/sbin/ghostnode-backup'], 7200),   # 2 h: mit mehreren Cloud-Zielen dauert das Hochladen großer Backups länger"),
    ("    try:   # 📥 Umzug aus einer Cloud (ghostnode speicher import): Stand vom Root-Script, ohne Token\n        si = speicher_import_info()\n        if si: out['speicher_import'] = si\n    except Exception: pass\n", ''),
    ("    try: safety_refresh(c, now)   # 🪧 Zwischenspeicher für das Anmeldebild\n    except Exception: pass\n", ''),
    # 2026-12-08: Fortschritt eines Zusatzspeicher-Umzugs (Phase, %, Tempo, Restzeit) in speicher_info – kein Gegenstück in BASE
    ("    pct = num(jb.get('pct'))\n    out['job'] = {'time': num(jb.get('time')), 'state': txt(jb.get('state'), r'läuft|ok|Fehler'), 'msg': str(jb.get('msg', ''))[:200],\n                  # Fortschritt eines laufenden Umzugs (rclone --stats-one-line): Phase, Prozent, übertragen/gesamt, Tempo, Restzeit\n                  'phase': txt(jb.get('phase'), r'messen|probe|vorab|pruefen|abgleich|umschalten'), 'pct': pct if pct is not None and pct <= 100 else None,\n                  'done': txt(jb.get('done'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}'), 'total': txt(jb.get('total'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}'),\n                  'speed': txt(jb.get('speed'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}/s'), 'eta': txt(jb.get('eta'), r'[0-9a-z.-]{1,20}')}\n",
     "    out['job'] = {'time': num(jb.get('time')), 'state': txt(jb.get('state'), r'läuft|ok|Fehler'), 'msg': str(jb.get('msg', ''))[:200]}\n"),
    ("    ok, why = path_trusted(SUPERUSERS)   # S2: auch Ordner und Link-Ziel – sonst ließe sich die Liste austauschen\n    if not ok: return False, 'RootAdmin-Liste: ' + why\n", ''),
    # 2026-12-13: 👑 Besitzerin (owner > superuser) – von root eingetragener Name gilt wie ein RootAdmin; „dienst“ nie mit Server-Code/Fremd-Freigabe
    ("# 👑 Besitzerin (owner > superuser, Lead 2026-12-13): root trägt ihren Webseiten-Namen einmal ein („ghostnode rootadmin besitzerin NAME“,\n# nur im Terminal – kein Auftrag schreibt diese Datei). Gleiche Prüfungen wie die RootAdmin-Liste (root, nicht für andere schreibbar, sicherer\n# Ordner/Link); genau EIN Name, sonst niemand. Dieser Name gilt hier wie ein RootAdmin (Freigabe-Geräte gelten für ihn genauso).\nOWNER_FILE = '/etc/ghostnode/besitzerin'\ndef owner_name():\n    # → eingetragener Name (ohne „@“, klein) oder '' (fehlt, unsicher, leer oder mehr als ein Name)\n    try: st = os.stat(OWNER_FILE)\n    except OSError: return ''\n    if st.st_uid != 0 or st.st_mode & 0o022 or not path_trusted(OWNER_FILE)[0]: return ''\n    try: names = [l.strip().lstrip('@').lower() for l in open(OWNER_FILE, encoding='utf-8', errors='replace') if l.strip() and not l.lstrip().startswith('#')]\n    except OSError: return ''\n    return names[0] if len(names) == 1 and names[0] else ''\ndef superuser_ok(by):\n    # → (True|False, Grund). Nur eingetragene RootAdmins (und die von root eingetragene Besitzerin) dürfen Aufträge geben; alle anderen Admins können nur schauen.\n    if isinstance(by, str) and by.strip() and by.strip().lower() == owner_name(): return True, ''   # 👑 Besitzerin\n",
     'def superuser_ok(by):\n    # → (True|False, Grund). Nur eingetragene RootAdmins dürfen Aufträge geben; alle anderen Admins können nur schauen.\n'),
    ("    if act == 'dienst': return False, 'Dienste-Aufträge geben nur RootAdmins und die eingetragene Besitzerin (ghostnode rootadmin besitzerin NAME) – nie mit Server-Code oder Freigabe.', ''   # 🧩 gn-dienste-agent\n", ''),
    # 2026-12-13: 🔗 GhostChat-Brücken (Block gn-matrixbruecke-agent) – nur RootAdmins/Besitzerin, nie Server-Code/Fremd-Freigabe
    ("    if act == 'matrix_bruecke': return False, 'GhostChat-Brücken steuern nur RootAdmins und die eingetragene Besitzerin – nie mit Server-Code oder Freigabe.', ''   # 🔗 gn-matrixbruecke-agent\n", ''),
    # 2026-12-18: 📜 Regel-Zentrale (Block gn-regeln-agent steht im Abschnitt u21) – 🔞-Ziele nur RootAdmins/Besitzerin, Aufruf in special_action
    ("    if act == 'regeln' and arg not in ('mastodon', 'pixelfed', 'matrix sfw'): return False, '🔞-Regeln verteilen nur RootAdmins und die eingetragene Besitzerin – nie mit Server-Code oder Freigabe.', ''   # 📜 gn-regeln-agent\n", ''),
    ("    if act == 'regeln': return rz_action(arg)   # 📜 Regeln verteilen (Block gn-regeln-agent)\n", ''),
    ("                  'speicher_bereich',   # 🗄 Zusatzspeicher: Bereiche auslagern/zurückholen (Daten ziehen um)\n                  'matrix_bruecke'}   # 🔗 GhostChat ↔ Discord/Telegram: Brücke an/aus, Räume verbinden/trennen (Daten gehen an externe Anbieter)\n",
     "                  'speicher_bereich'}   # 🗄 Zusatzspeicher: Bereiche auslagern/zurückholen (Daten ziehen um)\n"),
    ("    ok, why = path_trusted(APPROVERS, 'dir')   # S2: auch der übergeordnete Ordner (sonst ließe sich der ganze Freigabe-Ordner austauschen)\n    if not ok: return 'fehler', 'Freigabe-Ordner: ' + why\n", ''),
    ("    ok, why = path_trusted(OTP_KEY)   # S2: auch Ordner und Link-Ziel\n    if not ok: return False, 'Schlüssel für den Server-Code: ' + why\n", ''),
    ("not st.st_mode & 0o077 and path_trusted(SEAL_KEY)[0]   # S2: auch der Ordner\n", "not st.st_mode & 0o077\n"),
    ("    if os.path.lexists(BACKUP_CONF) and not path_trusted(BACKUP_CONF)[0]: return keep, sched   # S2: unsicher → Vorgaben (wie ghostnode-backup)\n", ''),
    ("        rs_ok, rs_why = root_script_ok() if ROOT_SCRIPT in cmd else (True, '')   # S2: unsicheres Root-Script → ablehnen, bevor Code/Freigabe verbraucht wird\n", ''),
    ("job_allowed(act, arg, by, otp, appr, rid) if rs_ok else (False, 'Root-Script: ' + rs_why, '')   #", 'job_allowed(act, arg, by, otp, appr, rid)   #'),
    ("'sqlite_copy': True}   # jedes Backup enthält datenbank-sqlite/webseite (Spiegel in die alte MySQL entfällt, 2026-12-08)\n", "'mirror': conf().get('OLD_DB_MIRROR') == '1'}\n"),
    ("    rs_ok, rs_why = root_script_ok()\n    if not rs_ok:   # S2: keine Hintergrund-Läufe mit unsicherem Root-Script; Aufträge damit lehnt requests() mit Grund ab (sichtbar im Admin-Panel)\n"
     "        log('Root-Script unsicher – Hintergrund-Läufe und Aufträge damit gesperrt: ' + rs_why)\n"
     "        open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'root-script: ' + rs_why + '\\n')\n        requests(); sys.exit(1)\n", ''),
    # 2026-12-25: Kontolöschung in den Diensten (kdl_tick)
    ("# Kontolöschung in den Diensten (Block „gn-kontodienste“): jede Minute „ghostnode konto-dienste auto“ – holt fällige Lösch-Aufträge der Webseite\n"
     "KDL_EVERY = 55; KDL_MARK = S + '/.konto-dienste-tick'\n"
     "def kdl_tick(now=None):\n"
     "    now = time.time() if now is None else now\n"
     "    try:\n"
     "        if now - os.path.getmtime(KDL_MARK) < KDL_EVERY: return False\n"
     "    except FileNotFoundError: pass\n"
     "    open(KDL_MARK, 'w').close(); os.utime(KDL_MARK, (now, now))\n"
     "    subprocess.Popen(['bash', ROOT_SCRIPT, 'konto-dienste', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)\n"
     "    return True\n", ''),
    ("    try: kdl_tick()\n"
     "    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'konto-dienste: ' + repr(e) + '\\n')\n", ''),
    # 2026-12-23: ntfy (GhostPush) in der Versionsprüfung
    ("'roundcube', 'rclone', 'ntfy')\n", "'roundcube', 'rclone')\n"),
    # 2026-12-13: 🎮 Spiel-Adresse ohne Port (dns_spiel_add/dns_spiel_check, SRV-Helfer)
    ("                  'dns_spiel_add',   # 🎮 Spiel-Adresse ohne Port (SRV + CNAME)\n", ''),
    ('#   dns_spiel_add „NAME DIENST ZIEL PORT PRIO GEWICHT cname|ohne“ · dns_spiel_check „NAME DIENST“   (DIENST minecraft|ts3|mumble; NAME voll, ZIEL relativ oder voll mit Punkt)\n', ''),
    ("DNS_SPIEL = ('minecraft', 'ts3', 'mumble')   # nur Dienste, deren Programm SRV selbst auflöst (wie im Root-Script)\n", ''),
    ("    if act in ('dns_spiel_add', 'dns_spiel_check'):   # 🎮 Spiel-Adresse: Name voll (mc.beispiel.org), Dienst aus fester Liste\n        p = arg.split(' ')\n        if len(p) < 2 or not dns_dom_ok(p[0]) or p[1] not in DNS_SPIEL: return bad\n        if act == 'dns_spiel_check': return (R + ['spiel', 'pruefen', '--', p[0], p[1]], 120) if len(p) == 2 else bad\n        if len(p) != 7 or not re.fullmatch(r'@|%s(?:\\.%s)*\\.?' % (DNS_LBL, DNS_LBL), p[2]) or len(p[2]) > 253: return bad\n        if not re.fullmatch(r'[1-9][0-9]{0,4}', p[3]) or int(p[3]) > 65535: return bad\n        if not all(re.fullmatch(r'0|[1-9][0-9]{0,4}', x) and int(x) <= 65535 for x in p[4:6]) or p[6] not in ('cname', 'ohne'): return bad\n        return (R + ['spiel', '--prio=' + p[4], '--gewicht=' + p[5]] + (['--ohne-cname'] if p[6] == 'ohne' else []) + ['--', p[0], p[1], p[2], p[3]], 120)\n", ''),]),
 'ghostnode-run.sh': ([], []),
}
# 2026-12-25: Archiv erst als Backup melden, wenn es auf der Platte liegt
SPEC['ghostnode-backup.sh'][1].insert(0, ('sync "$D" 2>/dev/null || true   # auch der neue Name übersteht einen Ausfall\n', ''))
SPEC['ghostnode-backup.sh'][1].insert(0, ('if command -v sync >/dev/null && ! sync "$GN_TMP"; then echo "FEHLER: Archiv nicht auf die Platte geschrieben (Platte voll oder defekt?) – kein neues Backup." >&2; exit 2; fi   # erst melden, wenn es wirklich liegt\n', ''))
# 2026-12-30: Kennzeichen -unvollstaendig, gemerkte Größe, Tage-Grenze schützt das letzte vollständige, vor „zu wenig Platz“ einmal hochladen
SPEC['ghostnode-backup.sh'][1][:0] = [
    ('fi\n# Unvollständig (Teil-Backup fehlgeschlagen oder unsicheren Hook ausgelassen) steht im Namen (-unvollstaendig): so erkennen es Aufräumen, Cloud-Ziel\n# und Besitzerin auch später, ohne Statusdatei. Namen ohne diesen Teil (auch alle älteren) gelten als vollständig.\nGN_TEIL=; if [ -n "$GN_HOOKFEHLER$GN_UNSICHER" ]; then GN_TEIL=-unvollstaendig; fi\ngn_vollstaendige() {   # Namen der vollständigen Archive, nach Datum im Namen sortiert\n    find "$D" -maxdepth 1 -type f -name \'ghostnode-*\' -printf \'%f\\n\' 2>/dev/null | { grep -E \'^ghostnode-[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}\\.tar(\\.age)?$\' || true; } | LC_ALL=C sort\n}\n# Größe des letzten vollständigen Archivs (nur root): ein plötzlich viel kleineres darf die älteren nicht verdrängen\nGN_REF=/var/lib/ghostnode/backup-groesse.status; GN_REF_G=; GN_KLEIN=0\nif [ -e "$GN_REF" ] && gn_vertraut "$GN_REF" "Größe des letzten Backups – nicht verwendet"; then GN_REF_G=$(sed -n \'s/^size=\\([0-9]\\{1,15\\}\\)$/\\1/p\' "$GN_REF" | head -n 1 || true); fi\nif [ -z "$GN_REF_G" ]; then GN_V=$(gn_vollstaendige | tail -n 1); [ -z "$GN_V" ] || GN_REF_G=$(stat -c %s -- "$D/$GN_V" 2>/dev/null || true); fi\n# 9.4: verschlüsselt an die öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ (privater Schlüssel liegt nur offline bei der Besitzerin)\n',
     'fi\n# 9.4: verschlüsselt an die öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ (privater Schlüssel liegt nur offline bei der Besitzerin)\n'),
    ('if [ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age >/dev/null; then\n    GN_ZIEL="$D/ghostnode-$T$GN_TEIL.tar.age"\n    # „if !“ statt „&&“-Kette: set -e greift dort nicht – bei voller Platte darf kein „erfolgreiches“ Backup ohne Archiv entstehen\n',
     'if [ -s "@BACKUP_RECIPIENTS@" ] && gn_vertraut "@BACKUP_RECIPIENTS@" "age-Empfänger – fremde Schlüssel könnten mitlesen, Backup bleibt lokal unverschlüsselt" && command -v age >/dev/null; then\n    GN_ZIEL="$D/ghostnode-$T.tar.age"\n    # „if !“ statt „&&“-Kette: set -e greift dort nicht – bei voller Platte darf kein „erfolgreiches“ Backup ohne Archiv entstehen\n'),
    ('    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2\n    GN_ZIEL="$D/ghostnode-$T$GN_TEIL.tar"\n    if ! tar -cf "$GN_TMP" -C "$W" .; then echo "FEHLER: Archiv nicht geschrieben (Platte voll?) – kein neues Backup." >&2; exit 2; fi\n',
     '    echo "WARNUNG: Backup unverschlüsselt – öffentlichen age-Schlüssel in @BACKUP_RECIPIENTS@ eintragen (server/SECURITY.md)." >&2\n    GN_ZIEL="$D/ghostnode-$T.tar"\n    if ! tar -cf "$GN_TMP" -C "$W" .; then echo "FEHLER: Archiv nicht geschrieben (Platte voll?) – kein neues Backup." >&2; exit 2; fi\n'),
    ('rm -rf "$W"; W=\nif [ -z "$GN_TEIL" ]; then\n    GN_G=$(stat -c %s -- "$GN_ZIEL" 2>/dev/null || echo 0)\n    if [[ "$GN_REF_G" =~ ^[0-9]{1,15}$ ]] && [ $((GN_G * 2)) -lt "$GN_REF_G" ]; then\n        GN_KLEIN=1\n        echo "WARNUNG: Das neue Archiv ($GN_G Bytes) ist weniger als halb so groß wie das letzte vollständige ($GN_REF_G Bytes) – lokal wird nichts gelöscht. Prüfen: ghostnode backup pruefen. War das gewollt: ghostnode backup einstellen --groesse=ok (löscht nichts) oder ghostnode backup aufraeumen (mit „ja“)." >&2\n    elif [ -d "${GN_REF%/*}" ] || mkdir -p "${GN_REF%/*}"; then\n        { printf \'size=%s\\nfile=%s\\n\' "$GN_G" "${GN_ZIEL##*/}" > "$GN_REF.tmp" && chmod 640 "$GN_REF.tmp" && mv -f "$GN_REF.tmp" "$GN_REF"; } || echo "WARNUNG: Größe des Backups nicht gemerkt ($GN_REF)." >&2\n    fi\nfi\n# Aufbewahrung aus @BACKUP_CONF@ („ghostnode backup einstellen“, 3–365 Tage, sonst 14) – BACKUP_KEEP_DAYS\n',
     'rm -rf "$W"; W=\n# Aufbewahrung aus @BACKUP_CONF@ („ghostnode backup einstellen“, 3–365 Tage, sonst 14) – BACKUP_KEEP_DAYS\n'),
    ('[[ "$K" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$K" -ge 3 ] && [ "$K" -le 365 ] || K=14\n# das letzte vollständige Archiv löscht die Tage-Grenze nie; bei auffällig kleinem neuen Archiv löscht sie gar nichts\nGN_V=$(gn_vollstaendige | tail -n 1)\n[ "$GN_KLEIN" = 1 ] || find "$D" \\( -name \'ghostnode-*.tar\' -o -name \'ghostnode-*.tar.age\' \\) ! -name "${GN_V:--}" -mtime +$K -delete\n# alte Klartext-Backups (vor der Verschlüsselung) laufen nach 14 Tagen ab – sofort löschen von Hand: find /var/backups/ghostnode -name \'ghostnode-*.tar\' -delete\n',
     '[[ "$K" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$K" -ge 3 ] && [ "$K" -le 365 ] || K=14\nfind "$D" \\( -name \'ghostnode-*.tar\' -o -name \'ghostnode-*.tar.age\' \\) -mtime +$K -delete\n# alte Klartext-Backups (vor der Verschlüsselung) laufen nach 14 Tagen ab – sofort löschen von Hand: find /var/backups/ghostnode -name \'ghostnode-*.tar\' -delete\n'),
]
# 2026-12-30: „backup pruefen“ nach jedem Backup (zuerst zurückrechnen)
SPEC['ghostnode-backup.sh'][1].insert(0, ('# Prüfung des neuen Archivs („backup pruefen“): die Zentrale warnt darüber (auch bei auffällig kleinem Archiv). Ändert weder Rückgabecode noch Sperre.\nif [ -x /usr/local/bin/ghostnode ]; then timeout -k 30 600 /usr/local/bin/ghostnode backup pruefen </dev/null 9>&- || echo "WARNUNG: Prüfung des neuen Archivs mit Hinweisen (ghostnode backup pruefen)" >&2; fi\n', ''))
# 2026-12-30: Laufstand des Backups (Archiv fertig, aber Lauf nicht zu Ende gekommen)
SPEC['ghostnode-backup.sh'][1].insert(0, ('GN_LAUF_DATEI=${GN_ZIEL##*/}; gn_lauf archiv\n', ''))
SPEC.setdefault('ghostnode-agent.py', ([], []))
SPEC['ghostnode-agent.py'][1][:0] = [
    # 2027-01-01: GhostSky in der Zentrale (Auftrag ghostsky; Block gn-ghostsky-agent und Stand stecken in den Abschnitten u21/u19)
    ("    if act == 'ghostsky': return sky_su_only(arg)                                   # GhostSky: anlegen, entsperren, Handle ändern\n", ''),
    ("    if act == 'ghostsky': return False, 'GhostSky-Aufträge geben nur RootAdmins und die eingetragene Besitzerin (ghostnode rootadmin besitzerin NAME) – nie mit Server-Code oder Freigabe.', ''   # gn-ghostsky-agent\n", ''),
    ("    if act == 'ghostsky': return sky_action(arg)   # GhostSky-Konten (Block gn-ghostsky-agent)\n", ''),
    ("BACKUP_RUN = S + '/backup-lauf.status'   # Laufstand von ghostnode-backup\n", ''),
    ("def backup_run_info():\n    # Laufstand von ghostnode-backup: „laeuft“/„archiv“ gelten nur, solange der Prozess noch lebt – sonst „offen“ (nicht zu Ende gekommen)\n    st = {}\n    try:\n        for l in open(BACKUP_RUN).read(4096).splitlines():\n            k, _, v = l.partition('=')\n            if k in ('time', 'start', 'rc', 'pid') and re.fullmatch(r'[0-9]{1,15}', v): st[k] = int(v)\n            elif k == 'state' and v in ('laeuft', 'archiv', 'fertig', 'abgebrochen'): st[k] = v\n            elif k == 'file' and BACKUP_NAME_RE.fullmatch(v): st[k] = v\n    except (OSError, UnicodeDecodeError): return None\n    if not st.get('time') or 'state' not in st: return None\n    pid = st.pop('pid', 0)\n    if st['state'] in ('laeuft', 'archiv'):\n        try:\n            with open('/proc/%d/cmdline' % pid, 'rb') as f: alive = b'ghostnode-backup' in f.read(4096)\n        except OSError: alive = False\n        st['alive'] = alive\n    return st\n", ''),
    ("    run = backup_run_info()\n    if run: out['run'] = run\n", ''),
]
# Blöcke, die in BASE durch einen Platzhalter ersetzt werden (Gegenstück zu einem Schnitt in SPEC – gewollt anderer Inhalt an genau dieser Stelle)
BCUTS = {
 'ghostnode-backup.sh': [('    # alte MySQL (z. B. Plesk) als zweites Backup-Ziel', '    fi', '@@SQLITE_STATT_SPIEGEL@@\n')],
}
for f, (cuts, pairs) in SPEC.items():
    s = open(L + '/' + f, encoding='utf-8').read(); b = open(B + '/' + f, encoding='utf-8').read()
    for c in cuts: s = cut(s, *c, f)
    for c in BCUTS.get(f, []): b = cut(b, *c, f + ' (BASE)')
    for n, o in pairs: s = back(s, n, o, f)
    # 2026-12-13: Umbenennung Superuser → RootAdmin (nur Wortlaut in Texten/Kommentaren): BASE ist der alte Stand, daher beide Seiten auf ein Wort normalisieren
    import re
    rn = lambda x: re.sub(r'RootAdmins?|Superusern|Superusers?|Superuser', 'RA', x).replace('ghostnode rootadmin', 'ghostnode superuser')
    s = rn(s); b = rn(b)
    print('%s %s' % ('GLEICH' if s == b else 'ANDERS', f))
    if s != b:
        import difflib; sys.stdout.writelines(list(difflib.unified_diff(b.splitlines(True), s.splitlines(True), 'BASE', 'zurückgerechnet', n=1))[:40])
for x in fail: print('FEHLT ' + x)
PYS2
    for f in cron.sh backup.sh run.sh watchdog.sh agent.py; do
        grep -qx "GLEICH ghostnode-$f" "$T/s2.out"; t $(( $? == 0 )) "libexec/ghostnode-$f == alte Heredoc-Ausgabe mit Platzhaltern (bis auf die genannten S2-Änderungen) $(grep -v '^GLEICH' "$T/s2.out" | head -c 600)"
    done
    ! grep -q '^FEHLT' "$T/s2.out"; t $(( $? == 0 )) "S2-Änderungen stehen genau einmal wie beschrieben $(grep '^FEHLT' "$T/s2.out" | head -c 400)"
    # ---- 3c. Einbau-Mechanismus: alte Heredocs ↔ gn_libexec_install mit BASE (alle fünf Programme byte-gleich, mit echten/heiklen Werten);
    #          dazu läuft die neue setup_cron mit den heutigen Dateien durch, und unveränderte Programme sind auch mit ihnen byte-gleich.
    for c in "${CASES[@]}"; do
        runcase old "$c" "$T/o$c"; ro=$?; later "$T/o$c/sbin/ghostnode-agent"; runcase new "$c" "$T/b$c" "$T/base/module"; rb=$?; runcase new "$c" "$T/n$c"; rn=$?
        t $(( ro == 0 && rb == 0 && rn == 0 )) "Fall $c: alte und neue setup_cron laufen durch (alt rc=$ro: $(head -c 200 "$T/o$c.log"); BASE rc=$rb: $(head -c 300 "$T/b$c.log"); neu rc=$rn: $(head -c 300 "$T/n$c.log"))"
        n=0
        for f in ghostnode-cron ghostnode-backup ghostnode-run ghostnode-watchdog ghostnode-agent; do
            if [ -e "$T/o$c/sbin/$f" ] || [ -e "$T/b$c/sbin/$f" ] || [ -e "$T/n$c/sbin/$f" ]; then
                bf=$T/b$c/sbin/$f
                if [ "$f" = ghostnode-backup ]; then fill_old "$c" "$bf"; bf=$bf.alt; fi   # seit 2026-12-08 nicht mehr übergeben: OLD_DB_* (Spiegel entfällt)
                cmp -s "$T/o$c/sbin/$f" "$bf"; t $(( $? == 0 )) "Fall $c: $f byte-gleich (alt ↔ gn_libexec_install mit BASE)"
                [ "$(stat -c %a "$T/o$c/sbin/$f")" = "$(stat -c %a "$T/n$c/sbin/$f")" ]; t $(( $? == 0 )) "Fall $c: $f gleiche Rechte ($(stat -c %a "$T/o$c/sbin/$f" 2>/dev/null) ↔ $(stat -c %a "$T/n$c/sbin/$f" 2>/dev/null))"
                if [ "$f" = ghostnode-run ]; then cmp -s "$T/o$c/sbin/$f" "$T/n$c/sbin/$f"; t $(( $? == 0 )) "Fall $c: $f (unverändert) byte-gleich (alt ↔ neu)"; fi
                n=$((n + 1))
            fi
        done
        [ "$c" = C ] && { [ ! -e "$T/oC/sbin/ghostnode-cron" ] && [ ! -e "$T/nC/sbin/ghostnode-cron" ]; t $(( $? == 0 )) "Fall C: ohne Webseite keine ghostnode-cron (alt wie neu)"; }
        echo "  Fall $c: $n Dateien verglichen"
    done
fi
echo "libexec_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
