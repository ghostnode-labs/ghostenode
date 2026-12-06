#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2016   # Einfachanführungen mit „$“ sind Absicht (Text für erzeugte Dateien)
# S2-Nachtrag: die Programme aus server/libexec laden/führen Dateien nur aus, wenn sie (und Ordner, Link-Ziel, dessen Ordner) root bzw. dem
# ausführenden Benutzer gehören und weder Gruppe noch Andere sie ändern können – gleiche Regel wie conf_source_ok im Einstieg.
#   ghostnode-backup   (root)     backup.d-Hooks, old-db.cnf, age-Empfänger, backup.conf → unsicher: auslassen, laut melden, Backup läuft weiter (Code 4)
#   ghostnode-watchdog (root)     setup.conf → unsicher: nicht laden, laut melden, mit Vorgaben weiterwachen (Code 1)
#   ghostnode-cron     (APP_USER) web.env → unsicher: nicht laden, abbrechen (Code 1)
#   ghostnode-agent    (root)     Superuser-Liste, Server-Code-Schlüssel, Freigabe-Ordner, Seal-Schlüssel, backup.conf, ROOT_SCRIPT
# Alles in einem Wegwerf-Ordner; Programme laufen mit umgebogenen Pfaden und Attrappen (pgrep/curl/systemctl), nie gegen echte Dienste.
# Aufruf: bash tools/tests/libexec_trust_root_test.sh < /dev/null   (läuft am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
chmod 0755 "$T"   # „nobody“ muss für den Cron-Test hinein dürfen (Inhalt legt der Test selbst an)
. "$HERE/lib/rootsrc.sh"
LX=$ROOT_SERVER_DIR/libexec
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
ROOT=0; [ "$(id -u)" = 0 ] && ROOT=1
[ "$ROOT" = 1 ] || echo "(nicht root: Fälle mit fremdem Besitzer werden übersprungen)"
FOREIGN=65534   # nobody
own() { [ "$ROOT" = 1 ] && chown "$@"; }

# Bausteine je Fall: sicher, Gruppe/Andere schreibbar, fremder Besitzer, Link auf unsichere Datei, Link auf sichere Datei in unsicherem Ordner,
# Datei in unsicherem Ordner. mk FALL ZIELORDNER NAME INHALT → legt die Datei an (Ordner $2 muss sicher sein)
mk() {
    local c=$1 d=$2 n=$3 body=$4
    mkdir -p "$d"; chmod 0750 "$d"
    case "$c" in
        sicher)     printf '%s' "$body" > "$d/$n"; chmod 0640 "$d/$n" ;;
        gruppe)     printf '%s' "$body" > "$d/$n"; chmod 0660 "$d/$n" ;;
        andere)     printf '%s' "$body" > "$d/$n"; chmod 0646 "$d/$n" ;;
        fremd)      printf '%s' "$body" > "$d/$n"; chmod 0644 "$d/$n"; own "$FOREIGN" "$d/$n" ;;
        link_unsicher) local x; mkdir -p "$T/ext"; chmod 0755 "$T/ext"; x=$(mktemp "$T/ext/$n.XXXX"); printf '%s' "$body" > "$x"; chmod 0666 "$x"; ln -sfn "$x" "$d/$n" ;;
        link_ordner) local o; o=$(mktemp -d "$T/offen.XXXX"); chmod 0777 "$o"; printf '%s' "$body" > "$o/$n"; chmod 0644 "$o/$n"; ln -sfn "$o/$n" "$d/$n" ;;
        ordner)     chmod 0777 "$d"; printf '%s' "$body" > "$d/$n"; chmod 0640 "$d/$n" ;;
    esac
}
CASES_BAD=(gruppe andere link_unsicher link_ordner ordner); [ "$ROOT" = 1 ] && CASES_BAD+=(fremd)

# ======================================================================================================== ghostnode-backup
# Platzhalter wie gn_libexec_install (reiner Text), danach nur die festen Systempfade in den Wegwerf-Ordner umbiegen
CLOUD_UPLOADER=$T/up-mock; printf '#!/bin/sh\necho "$@" > "%s/up.args"\n' "$T" > "$CLOUD_UPLOADER"; chmod 0700 "$CLOUD_UPLOADER"
eval "$(root_func cloud_backup_hook)"; HOOK=$(cloud_backup_hook)
mkbackup() {   # mkbackup R WANT_WEB OLD_DB_MIRROR → $R/backup.sh
    local R=$1 tpl
    tpl=$(cat "$LX/ghostnode-backup.sh"; printf x); tpl=${tpl%x}
    for pair in "CONF_DIR=$R/etc/ghostnode" "WEB_DIR=$R/www" "DB_ENGINE=sqlite" "DB_NAME=gn" "OLD_DB_MIRROR=$3" "OLD_DB_NAME=alt" "OLD_DB_HOST=alt.example" \
                "BACKUP_RECIPIENTS=$R/etc/ghostnode/backup-recipients.txt" "BACKUP_CONF=$R/etc/ghostnode/backup.conf" "WANT_WEB=$2" "CLOUD_BACKUP_HOOK=$HOOK"; do
        tpl=${tpl//"@${pair%%=*}@"/"${pair#*=}"}
    done
    tpl=${tpl//"D=/var/backups/ghostnode"/"D=$R/bk"}; tpl=${tpl//"-C / etc/ghostnode"/"-C $R etc/ghostnode"}
    tpl=${tpl//"/var/lib/mumble-server"/"$R/fehlt-mumble"}; tpl=${tpl//"/opt/ghostnode/discord-bot/data"/"$R/fehlt-bot"}
    printf '%s' "$tpl" > "$R/backup.sh"; chmod 0700 "$R/backup.sh"
}
newroot() { local R; R=$(mktemp -d "$T/r.XXXX"); mkdir -p "$R/etc/ghostnode/backup.d" "$R/www/data" "$R/bk"; chmod 0750 "$R/etc/ghostnode" "$R/etc/ghostnode/backup.d"; echo "$R"; }
runbk() { rm -f "$T/up.args"; ( cd "$1" && env -i PATH="$PATH" TMPDIR="$T" bash "$1/backup.sh" ) > "$1/out" 2>&1; echo $?; }
grep -q 'gn_vertraut' "$LX/ghostnode-backup.sh"; t $(( $? == 0 )) "Backup: eigene Prüffunktion vorhanden"

# 1) nur sichere Hooks → Code 0, Hook lief und steht im Archiv, keine Warnung
R=$(newroot); mkbackup "$R" "" 0
mk sicher "$R/etc/ghostnode/backup.d" ok.sh 'echo hook > "$W/hook-ok.txt"'$'\n'
rc=$(runbk "$R"); arc=$(ls "$R"/bk/ghostnode-*.tar 2>/dev/null | head -n1)
t $(( rc == 0 )) "Backup sicher: Code 0 (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
[ -n "$arc" ] && tar -tf "$arc" | grep -qx './hook-ok.txt'; t $(( $? == 0 )) "Backup sicher: Hook ausgeführt, Ergebnis im Archiv"
! grep -q 'Unsichere Datei' "$R/out"; t $(( $? == 0 )) "Backup sicher: keine Warnung"
[ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 0" ]; t $(( $? == 0 )) "Backup sicher: Cloud-Kopie mit Code 0"

# 2) je unsicherer Fall: Hook nicht ausgeführt, laut gemeldet, Backup trotzdem gespeichert (Code 4), sichere Hooks laufen weiter
for c in "${CASES_BAD[@]}"; do
    R=$(newroot); mkbackup "$R" "" 0
    mk sicher "$R/etc/ghostnode/backup.d" a-ok.sh 'echo hook > "$W/hook-ok.txt"'$'\n'
    if [ "$c" = ordner ]; then   # unsicherer backup.d-Ordner: dann ist JEDER Hook darin unsicher
        mk ordner "$R/etc/ghostnode/backup.d" b-boese.sh "touch '$R/BOESE'"$'\n'
    else mk "$c" "$R/etc/ghostnode/backup.d" b-boese.sh "touch '$R/BOESE'"$'\n'; fi
    rc=$(runbk "$R"); arc=$(ls "$R"/bk/ghostnode-*.tar 2>/dev/null | head -n1)
    [ ! -e "$R/BOESE" ]; t $(( $? == 0 )) "Backup $c: unsicherer Hook NICHT ausgeführt"
    t $(( rc == 4 )) "Backup $c: Code 4 (gespeichert, unvollständig) (ist $rc: $(tail -n 3 "$R/out" | tr '\n' ' '))"
    [ -n "$arc" ] && tar -tf "$arc" | grep -qx './einstellungen.tar.gz'; t $(( $? == 0 )) "Backup $c: Archiv trotzdem geschrieben"
    grep -q "WARNUNG: Unsichere Datei $R/etc/ghostnode/backup.d/b-boese.sh (Backup-Hook – übersprungen)" "$R/out" && grep -q '^WARNUNG: Backup gespeichert, aber unvollständig – unsichere Datei(en) ausgelassen: .*b-boese.sh' "$R/out"
    t $(( $? == 0 )) "Backup $c: laut gemeldet (Warnung + Zusammenfassung) $(head -c 300 "$R/out")"
    if [ "$c" != ordner ]; then tar -tf "$arc" | grep -qx './hook-ok.txt'; t $(( $? == 0 )) "Backup $c: sicherer Hook daneben lief"; fi
    [ "$(cat "$T/up.args" 2>/dev/null)" = "--auto 4" ]; t $(( $? == 0 )) "Backup $c: Cloud-Kopie mit Code 4 (hochladen erlaubt)"
done

# 3) age-Empfänger: sicher → verschlüsselt; unsicher → nicht verwenden (fremde Schlüssel könnten mitlesen), lokal unverschlüsselt, Code 4
if command -v age >/dev/null && command -v age-keygen >/dev/null; then
    age-keygen -o "$T/id.txt" >/dev/null 2>&1; PUB=$(age-keygen -y "$T/id.txt")
    R=$(newroot); mkbackup "$R" "" 0; mk sicher "$R/etc/ghostnode" backup-recipients.txt "$PUB"$'\n'
    rc=$(runbk "$R"); t $(( rc == 0 )) "age sicher: Code 0 (ist $rc)"; ls "$R"/bk/ghostnode-*.tar.age >/dev/null 2>&1; t $(( $? == 0 )) "age sicher: verschlüsseltes Archiv"
    for c in gruppe link_unsicher; do
        R=$(newroot); mkbackup "$R" "" 0; mk "$c" "$R/etc/ghostnode" backup-recipients.txt "$PUB"$'\n'
        rc=$(runbk "$R")
        ! ls "$R"/bk/ghostnode-*.tar.age >/dev/null 2>&1 && ls "$R"/bk/ghostnode-*.tar >/dev/null 2>&1; t $(( $? == 0 )) "age $c: Empfängerliste nicht verwendet, Archiv lokal (nicht hochladbar)"
        t $(( rc == 4 )) "age $c: Code 4 (ist $rc)"; grep -q 'Unsichere Datei .*backup-recipients.txt (age-Empfänger' "$R/out"; t $(( $? == 0 )) "age $c: gemeldet"
    done
else echo "(age fehlt – Empfänger-Fälle übersprungen)"; fi

# 4) backup.conf: unsicher → Vorgabe 14 Tage + Meldung; old-db.cnf: unsicher → Spiegel übersprungen + Meldung
R=$(newroot); mkbackup "$R" "" 0; mk andere "$R/etc/ghostnode" backup.conf "BACKUP_KEEP_DAYS='3'"$'\n'
rc=$(runbk "$R"); t $(( rc == 4 )) "backup.conf unsicher: Code 4 (ist $rc)"; grep -q 'Unsichere Datei .*backup.conf (Aufbewahrung – Vorgabe 14 Tage)' "$R/out"; t $(( $? == 0 )) "backup.conf unsicher: gemeldet"
R=$(newroot); mkbackup "$R" "" 0; mk sicher "$R/etc/ghostnode" backup.conf "BACKUP_KEEP_DAYS='30'"$'\n'
rc=$(runbk "$R"); t $(( rc == 0 )) "backup.conf sicher: Code 0 (ist $rc)"
R=$(newroot); mkbackup "$R" 1 1; mk gruppe "$R/etc/ghostnode" old-db.cnf $'[client]\nplugin-dir=/tmp\n'
rc=$(runbk "$R"); t $(( rc == 4 )) "old-db.cnf unsicher: Code 4 (ist $rc)"
grep -q 'Unsichere Datei .*old-db.cnf (Zugang alte MySQL – Spiegel übersprungen)' "$R/out" && ! grep -q 'Spiegel in alte MySQL' "$R/out"; t $(( $? == 0 )) "old-db.cnf unsicher: mysql nicht aufgerufen, gemeldet"
R=$(newroot); mkbackup "$R" 1 1; mk sicher "$R/etc/ghostnode" old-db.cnf $'[client]\n'
rc=$(runbk "$R"); grep -q 'Spiegel in alte MySQL (alt.example)' "$R/out" && ! grep -q 'Unsichere Datei' "$R/out"; t $(( $? == 0 )) "old-db.cnf sicher: Spiegel wird versucht (rc=$rc)"

# ======================================================================================================== ghostnode-watchdog
STUB=$T/stub; mkdir -p "$STUB"
printf '#!/bin/sh\necho "pgrep $*" >> "%s/stub.log"\nexit 0\n' "$T" > "$STUB/pgrep"
for c in curl systemctl service; do printf '#!/bin/sh\necho "%s $*" >> "%s/stub.log"\nexit 7\n' "$c" "$T" > "$STUB/$c"; done
chmod 0755 "$STUB"/*
mkwd() {   # mkwd R → $R/wd.sh
    local R=$1 s; s=$(cat "$LX/ghostnode-watchdog.sh"; printf x); s=${s%x}
    s=${s//"/etc/ghostnode/setup.conf"/"$R/etc/ghostnode/setup.conf"}; s=${s//"S=/var/lib/ghostnode"/"S=$R/state"}; s=${s//"/etc/ghostnode/speicher/speicher.conf"/"$R/fehlt"}
    printf '%s' "$s" > "$R/wd.sh"
}
runwd() { : > "$T/stub.log"; ( env -i PATH="$STUB:$PATH" bash "$1/wd.sh" ) > "$1/out" 2>&1; echo $?; }
R=$(newroot); mkwd "$R"; mk sicher "$R/etc/ghostnode" setup.conf "ROLE='dienste'"$'\n'"touch '$R/GELADEN'"$'\n'
rc=$(runwd "$R"); [ -e "$R/GELADEN" ] && [ "$rc" = 0 ] && ! grep -q WARNUNG "$R/out"; t $(( $? == 0 )) "Wächter sicher: setup.conf geladen, Code 0 (ist $rc: $(head -c 200 "$R/out"))"
R=$(newroot); mkwd "$R"; rc=$(runwd "$R"); t $(( rc == 0 )) "Wächter ohne setup.conf: Code 0 (wie bisher)"
for c in "${CASES_BAD[@]}"; do
    R=$(newroot); mkwd "$R"
    mk "$c" "$R/etc/ghostnode" setup.conf "ROLE='alles'"$'\n'"touch '$R/BOESE'"$'\n'
    rc=$(runwd "$R")
    [ ! -e "$R/BOESE" ]; t $(( $? == 0 )) "Wächter $c: setup.conf NICHT geladen"
    t $(( rc == 1 )) "Wächter $c: Code 1 (ist $rc)"
    [ "$(grep -c '^WARNUNG: Unsichere Einstellungsdatei .*setup.conf – nicht geladen, Wächter läuft mit Vorgaben' "$R/out")" = 2 ] && tail -n 1 "$R/out" | grep -q '^WARNUNG: Unsichere'
    t $(( $? == 0 )) "Wächter $c: laut gemeldet (am Anfang und als letzte Zeile) $(head -c 300 "$R/out")"
    grep -q '^pgrep -x nginx$' "$T/stub.log"; t $(( $? == 0 )) "Wächter $c: läuft mit Vorgaben weiter (nginx-Prüfung)"
    ! grep -q '18080' "$T/stub.log" 2>/dev/null; t $(( $? == 0 )) "Wächter $c: ohne geladene ROLE keine Webseiten-Prüfung"
done

# ======================================================================================================== ghostnode-cron (läuft als APP_USER)
mkcron() {   # mkcron R → $R/cron.sh (cron.php gibt GN_TEST aus)
    local R=$1 s; s=$(cat "$LX/ghostnode-cron.sh"; printf x); s=${s%x}
    s=${s//"@CONF_DIR@"/"$R/etc/ghostnode"}; s=${s//"@WEB_DIR@"/"$R/www"}
    printf '%s' "$s" > "$R/cron.sh"; chmod 0755 "$R/cron.sh"
    printf '<?php echo "PHP:" . getenv("GN_TEST") . "\\n";\n' > "$R/www/cron.php"; chmod 0644 "$R/www/cron.php"
}
runcron() { ( env -i PATH="$PATH" sh "$1/cron.sh" ) > "$1/out" 2>&1; echo $?; }
if command -v php >/dev/null; then
    R=$(newroot); mkcron "$R"; rc=$(runcron "$R"); [ "$rc" = 0 ] && grep -qx 'PHP:' "$R/out"; t $(( $? == 0 )) "Cron ohne web.env: cron.php läuft (wie bisher)"
    R=$(newroot); mkcron "$R"; mk sicher "$R/etc/ghostnode" web.env "GN_TEST='geladen'"$'\n'
    rc=$(runcron "$R"); [ "$rc" = 0 ] && grep -qx 'PHP:geladen' "$R/out"; t $(( $? == 0 )) "Cron sicher: web.env geladen, cron.php läuft ($rc: $(head -c 200 "$R/out"))"
    for c in "${CASES_BAD[@]}"; do
        R=$(newroot); mkcron "$R"; mk "$c" "$R/etc/ghostnode" web.env "GN_TEST='geladen'"$'\n'"touch '$R/BOESE'"$'\n'
        rc=$(runcron "$R")
        [ ! -e "$R/BOESE" ] && ! grep -q '^PHP:' "$R/out"; t $(( $? == 0 )) "Cron $c: web.env NICHT geladen, cron.php nicht gestartet"
        t $(( rc == 1 )) "Cron $c: Code 1 (ist $rc)"; grep -q '^✖ Unsichere Einstellungsdatei: .*web.env' "$R/out"; t $(( $? == 0 )) "Cron $c: gemeldet $(head -c 200 "$R/out")"
    done
    if [ "$ROOT" = 1 ] && command -v runuser >/dev/null; then   # echter Fall: als Web-Benutzer, Datei root:Gruppe 0640 in root:Gruppe 0750
        R=$(newroot); chmod 0755 "$R" "$R/etc" "$R/www"; mkcron "$R"; mk sicher "$R/etc/ghostnode" web.env "GN_TEST='geladen'"$'\n'
        chgrp nogroup "$R/etc/ghostnode" "$R/etc/ghostnode/web.env"
        ( runuser -u nobody -- env -i PATH="$PATH" sh "$R/cron.sh" ) > "$R/out" 2>&1; rc=$?
        [ "$rc" = 0 ] && grep -qx 'PHP:geladen' "$R/out"; t $(( $? == 0 )) "Cron als Web-Benutzer: root:Gruppe 0640 wird geladen ($rc: $(head -c 200 "$R/out"))"
        chown nobody "$R/etc/ghostnode/web.env"; chmod 0600 "$R/etc/ghostnode/web.env"
        ( runuser -u nobody -- env -i PATH="$PATH" sh "$R/cron.sh" ) > "$R/out" 2>&1; rc=$?
        [ "$rc" = 0 ] && grep -qx 'PHP:geladen' "$R/out"; t $(( $? == 0 )) "Cron als Web-Benutzer: eigene Datei (wie conf_source_ok: Besitzer = ausführender Benutzer) wird geladen"
        chown root "$R/etc/ghostnode/web.env"; chmod 0660 "$R/etc/ghostnode/web.env"
        ( runuser -u nobody -- env -i PATH="$PATH" sh "$R/cron.sh" ) > "$R/out" 2>&1; rc=$?
        [ "$rc" = 1 ] && ! grep -q '^PHP:' "$R/out"; t $(( $? == 0 )) "Cron als Web-Benutzer: gruppen-schreibbar → nicht geladen"
    fi
else echo "(php fehlt – Cron-Fälle übersprungen)"; fi

# ======================================================================================================== ghostnode-agent
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='$T/ag/root.sh'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
AG=$T/ag; mkdir -p "$AG/req" "$AG/res" "$AG/etc"; chmod 0755 "$AG"; chmod 0750 "$AG/etc"
printf '#!/bin/bash\necho root\n' > "$AG/root.sh"; chmod 0755 "$AG/root.sh"
cat > "$T/agent_s2.py" <<'PYT'
import sys, json, importlib.util, os, time, glob, shutil, subprocess
T, AG, ROOT = sys.argv[1], sys.argv[2], sys.argv[3] == '1'
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
a.REQ = AG + '/req'; a.RES = AG + '/res'; a.LOG = AG + '/agent.log'
E = AG + '/etc'
def fresh(d):
    shutil.rmtree(d, ignore_errors=True); os.makedirs(d); os.chmod(d, 0o750); return d
def mkfile(p, body, mode=0o600): open(p, 'w').write(body); os.chmod(p, mode); return p
def out(k, v): print('%s=%s' % (k, v))
# path_trusted: alle Fälle
d = fresh(E + '/pt'); f = mkfile(d + '/a', 'x')
out('PT_SICHER', a.path_trusted(f)[0])
os.chmod(f, 0o620); out('PT_GRUPPE', a.path_trusted(f)[0]); os.chmod(f, 0o602); out('PT_ANDERE', a.path_trusted(f)[0]); os.chmod(f, 0o600)
if ROOT: os.chown(f, 65534, -1); out('PT_FREMD', a.path_trusted(f)[0]); os.chown(f, 0, -1)
o = fresh(E + '/offen'); os.chmod(o, 0o777); mkfile(o + '/z', 'x'); os.symlink(o + '/z', d + '/link_ordner'); out('PT_LINK_ORDNER', a.path_trusted(d + '/link_ordner')[0])
u = fresh(E + '/ext'); mkfile(u + '/z', 'x', 0o666); os.symlink(u + '/z', d + '/link_unsicher'); out('PT_LINK_UNSICHER', a.path_trusted(d + '/link_unsicher')[0])
os.symlink(f, d + '/link_sicher'); out('PT_LINK_SICHER', a.path_trusted(d + '/link_sicher')[0])
out('PT_ORDNER_UNSICHER', a.path_trusted(o + '/z')[0]); out('PT_FEHLT', a.path_trusted(d + '/fehlt')[0])
out('PT_DIR', a.path_trusted(d, 'dir')[0]); out('PT_DIR_ALS_DATEI', a.path_trusted(d)[0])
os.chmod(f, 0o660); out('PT_ROOTGRUPPE', a.path_trusted(f, 'file', True)[0])
if ROOT: os.chown(f, -1, 65534); out('PT_FREMDGRUPPE', a.path_trusted(f, 'file', True)[0]); os.chown(f, -1, 0)
os.chmod(f, 0o600)
print('GRUND', a.path_trusted(o + '/z')[1])
# Superuser-Liste: sicher → ok; in unsicherem Ordner (Datei selbst 0644 root) → abgelehnt
d = fresh(E + '/su'); a.SUPERUSERS = mkfile(d + '/superusers', 'anna\n', 0o644); out('SU_SICHER', a.superuser_ok('anna')[0])
os.chmod(d, 0o777); r = a.superuser_ok('anna'); out('SU_ORDNER', r[0]); print('SU_GRUND', r[1]); os.chmod(d, 0o750)
o2 = fresh(E + '/su_offen'); os.chmod(o2, 0o777); mkfile(o2 + '/list', 'anna\n', 0o644); os.unlink(a.SUPERUSERS); os.symlink(o2 + '/list', a.SUPERUSERS)
out('SU_LINK_ORDNER', a.superuser_ok('anna')[0])
# Server-Code-Schlüssel (TOTP): in unsicherem Ordner → abgelehnt (auch mit richtigem Code)
d = fresh(E + '/otp'); a.OTP_KEY = mkfile(d + '/otp.key', 'JBSWY3DPEHPK3PXP'); a.OTP_LAST = d + '/last'
import base64; sec = base64.b32decode('JBSWY3DPEHPK3PXP'); step = int(time.time()) // 30
out('OTP_SICHER', a.otp_check(a.otp_code(sec, step))[0])
os.chmod(d, 0o777); r = a.otp_check(a.otp_code(sec, step + 1)); out('OTP_ORDNER', r[0]); os.chmod(d, 0o750)
# Freigabe-Ordner: übergeordneter Ordner unsicher → „fehler“ (kritische Aufträge dann abgelehnt)
d = fresh(E + '/fg'); ap = d + '/approvers'; os.makedirs(ap); os.chmod(ap, 0o700); mkfile(ap + '/' + 'a' * 64 + '.pem', 'x'); a.APPROVERS = ap
out('FG_SICHER', a.approvers()[0]); os.chmod(d, 0o777); out('FG_ORDNER', a.approvers()[0]); os.chmod(d, 0o750)
# Seal-Schlüssel (entschlüsselt S3-Zugänge): Ordner unsicher → nicht benutzen
d = fresh(E + '/seal'); a.SEAL_KEY = mkfile(d + '/seal.key', 'x'); out('SEAL_SICHER', a.seal_key_ok()); os.chmod(d, 0o777); out('SEAL_ORDNER', a.seal_key_ok()); os.chmod(d, 0o750)
# backup.conf: unsicher → Vorgaben (14 Tage), sicher → Wert
d = fresh(E + '/bk'); a.BACKUP_CONF = mkfile(d + '/backup.conf', "BACKUP_KEEP_DAYS='30'\n", 0o644)
out('BK_SICHER', a.backup_plan()[0]); os.chmod(a.BACKUP_CONF, 0o666); out('BK_UNSICHER', a.backup_plan()[0]); a.BACKUP_CONF = d + '/nix'; out('BK_FEHLT', a.backup_plan()[0])
# ROOT_SCRIPT: sicher → Auftrag läuft; unsicher → abgelehnt mit Grund, Server-Code NICHT verbraucht; Aufträge ohne Root-Script laufen weiter
calls = []
def fake_sh(cmd, t=20, inp=None): calls.append(cmd); return 0, 'ok'
a.sh = fake_sh
d = fresh(E + '/su2'); a.SUPERUSERS = mkfile(d + '/superusers', 'anna\n', 0o644)
n = [0]
def req(rid, act, by='anna', otp=None):
    x = {'id': rid, 'action': act, 'arg': '', 'by': by, 'ts': int(time.time())}
    if otp: x['otp'] = otp
    p = a.REQ + '/' + rid + '.json'; json.dump(x, open(p, 'w')); n[0] += 1; os.utime(p, (time.time() + n[0], time.time() + n[0]))
def res(rid): return json.load(open(a.RES + '/' + rid + '.json'))
req('a' * 16, 'check'); calls.clear(); a.requests(); out('RS_SICHER', res('a' * 16)['state'] + '/' + str(any(a.ROOT_SCRIPT in c for c in calls)))
os.chmod(a.ROOT_SCRIPT, 0o777)
out('RS_OK', a.root_script_ok()[0])
d = fresh(E + '/otp2'); a.OTP_KEY = mkfile(d + '/otp.key', 'JBSWY3DPEHPK3PXP'); a.OTP_LAST = d + '/last'
code = a.otp_code(sec, step)
req('b' * 16, 'check', by='mallory', otp=code); req('c' * 16, 'restart:nginx'); calls.clear(); a.requests()
rb = res('b' * 16); out('RS_UNSICHER', rb['state'] + '/' + str(rb['out'].startswith('Root-Script: ')) + '/' + str(any(a.ROOT_SCRIPT in c for c in calls)))
out('RS_CODE_FREI', not os.path.exists(a.OTP_LAST))
out('RS_OHNE_SCRIPT', res('c' * 16)['state'])
os.chmod(a.ROOT_SCRIPT, 0o755); os.chmod(os.path.dirname(a.ROOT_SCRIPT), 0o775)   # Ordner gruppen-schreibbar, Gruppe root: wie gn_modul_ok erlaubt
out('RS_ROOTGRUPPE', a.root_script_ok()[0]); os.chmod(os.path.dirname(a.ROOT_SCRIPT), 0o757); out('RS_ANDERE_ORDNER', a.root_script_ok()[0]); os.chmod(os.path.dirname(a.ROOT_SCRIPT), 0o755)
PYT
python3 -I "$T/agent_s2.py" "$T" "$AG" "$ROOT" > "$T/agent_s2.log" 2>&1
v() { sed -n "s/^$1=//p" "$T/agent_s2.log"; }
is() { [ "$1" = "$2" ]; t $(( $? == 0 )) "$3 (ist „$1“, erwartet „$2“) $( [ "$1" = "$2" ] || head -c 400 "$T/agent_s2.log")"; }
is "$(v PT_SICHER)" True "Agent path_trusted: sichere Datei"
for k in PT_GRUPPE PT_ANDERE PT_LINK_ORDNER PT_LINK_UNSICHER PT_ORDNER_UNSICHER PT_FEHLT PT_DIR_ALS_DATEI; do is "$(v $k)" False "Agent path_trusted: ${k#PT_} → unsicher"; done
[ "$ROOT" = 1 ] && { is "$(v PT_FREMD)" False "Agent path_trusted: fremder Besitzer → unsicher"; is "$(v PT_FREMDGRUPPE)" False "Agent path_trusted: gruppen-schreibbar mit fremder Gruppe → unsicher (auch für das Root-Script)"; }
is "$(v PT_LINK_SICHER)/$(v PT_DIR)/$(v PT_ROOTGRUPPE)" "True/True/True" "Agent path_trusted: Link auf sichere Datei, Ordner, Gruppe root (nur Root-Script)"
grep -q '^GRUND .*ist unsicher (.*offen.* gehört uid 0, Rechte 777) – nur root darf ändern: chown root:root' "$T/agent_s2.log"; t $(( $? == 0 )) "Agent: Grund nennt Pfad, Besitzer, Rechte und die Abhilfe"
is "$(v SU_SICHER)/$(v SU_ORDNER)/$(v SU_LINK_ORDNER)" "True/False/False" "Agent Superuser-Liste: sicher ok; unsicherer Ordner / Link in unsicheren Ordner → niemand ist Superuser"
grep -q '^SU_GRUND Superuser-Liste: ' "$T/agent_s2.log"; t $(( $? == 0 )) "Agent Superuser-Liste: Grund sichtbar"
is "$(v OTP_SICHER)/$(v OTP_ORDNER)" "True/False" "Agent Server-Code: Schlüssel in unsicherem Ordner → abgelehnt"
is "$(v FG_SICHER)/$(v FG_ORDNER)" "an/fehler" "Agent Freigabe-Ordner: übergeordneter Ordner unsicher → Fehler (kritische Aufträge gesperrt)"
is "$(v SEAL_SICHER)/$(v SEAL_ORDNER)" "True/False" "Agent Seal-Schlüssel: unsicherer Ordner → nicht benutzt"
is "$(v BK_SICHER)/$(v BK_UNSICHER)/$(v BK_FEHLT)" "30/14/14" "Agent backup.conf: unsicher → Vorgabe 14 Tage"
is "$(v RS_SICHER)" "ok/True" "Agent: sicheres Root-Script → Auftrag läuft"
is "$(v RS_OK)" "False" "Agent: Root-Script 0777 → unsicher"
is "$(v RS_UNSICHER)" "abgelehnt/True/False" "Agent: unsicheres Root-Script → Auftrag abgelehnt mit Grund, nicht ausgeführt"
is "$(v RS_CODE_FREI)" "True" "Agent: abgelehnt, bevor der Server-Code verbraucht wird"
is "$(v RS_OHNE_SCRIPT)" "ok" "Agent: Aufträge ohne Root-Script (Dienst-Neustart) laufen weiter"
is "$(v RS_ROOTGRUPPE)/$(v RS_ANDERE_ORDNER)" "True/False" "Agent Root-Script: Ordner gruppen-schreibbar mit Gruppe root ok (wie gn_modul_ok), für Andere schreibbar nicht"
grep -q '^    rs_ok, rs_why = root_script_ok()$' "$LX/ghostnode-agent.py" && grep -q "^        requests(); sys.exit(1)$" "$LX/ghostnode-agent.py"
t $(( $? == 0 )) "Agent: unsicheres Root-Script → keine Hintergrund-Läufe (Ticks), nur Aufträge mit Begründung ablehnen"
python3 -I -c 'import ast,sys; ast.parse(open(sys.argv[1], encoding="utf-8").read())' "$LX/ghostnode-agent.py"; t $(( $? == 0 )) "Agent: Python-Syntax"

echo "libexec_trust_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
