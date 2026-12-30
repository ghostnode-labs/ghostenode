# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-bann: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-bann (9.6 GhostNode-Bann → Mastodon – Tests: tools/tests/bann_root_test.sh)
# Die Webseite (inc/modules/bans.php) führt EINE Bann-Liste für alle Dienste. Für Mastodon legt sie Aufträge an (sperren, entsperren,
# mit Löschdatum – nur bei dauerhaftem Bann, Frist in der Zentrale, 0 = nie); hier werden sie abgeholt und ausgeführt:
#   php tools/bans.php export  → fällige Aufträge {id, action suspend|unsuspend, sub = Konto-Nummer (OIDC-„sub“), reason, delete = YYYY-MM-DD|nie}
#   Ausführung über die Hooks aus dem Mastodon-Block (nur mit declare -F):
#     mstdn_account_suspend SUB GRUND YYYY-MM-DD|nie   (entfernt Mastodons eigenen Löschauftrag; erneuter Aufruf aktualisiert nur das Datum)
#     mstdn_account_unsuspend SUB
#   Gelöscht wird vom Mastodon-Block selbst (mstdn_account_delete_due im Agent), sobald das Datum erreicht ist – nicht hier.
#   php tools/bans.php ack < {"done":[…],"failed":{id:"Meldung"}} – Fehler wiederholt die Webseite mit wachsender Wartezeit.
# Fehlen die Hooks noch, bleibt alles offen (nichts wird als erledigt gemeldet). Ohne Mastodon legt die Webseite keine Aufträge an.
# Läuft mit „ghostnode bann sync“ und jede Minute über den Agent („auto“). Grund und Nummern werden streng geprüft, nie über eval.
BANN_LOG=/var/log/ghostnode-bann.log
BANN_LOCK=/run/ghostnode-bann.lock
BANN_MAX=50
bann_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$BANN_LOG" 2>/dev/null || true; }
bann_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/bans.php" "$@"); }
bann_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/bans.php" ]; }
bann_hooks_ok() { declare -F mstdn_account_suspend >/dev/null && declare -F mstdn_account_unsuspend >/dev/null; }
# Python-Helfer: jobs N → Zeilen „id<TAB>aktion<TAB>sub<TAB>YYYY-MM-DD|nie<TAB>grund“ (Exit 1 = ungültige Liste) · ack DONE FAILED → JSON für „ack“
BANN_PY='import sys, json, re
SUB = re.compile(r"[0-9]{1,12}"); ACT = {"suspend", "unsuspend"}; DAY = re.compile(r"[0-9]{4}-[0-9]{2}-[0-9]{2}|nie"); BAD = re.compile(r"[^0-9A-Za-zÄÖÜäöüß .,:()+\-]")
c = sys.argv[1]
try:
    if c == "jobs":
        d = json.load(sys.stdin)
        if not isinstance(d, dict) or d.get("v") != 1 or not isinstance(d.get("jobs"), list): raise ValueError("Liste")
        for j in d["jobs"][:int(sys.argv[2])]:
            if not isinstance(j, dict) or not isinstance(j.get("id"), int) or j["id"] <= 0 or j.get("action") not in ACT: raise ValueError("Eintrag")
            if not isinstance(j.get("sub"), str) or not SUB.fullmatch(j["sub"]) or not isinstance(j.get("delete"), str) or not DAY.fullmatch(j["delete"]): raise ValueError("Eintrag")
            r = BAD.sub("", str(j.get("reason", "")))[:200].strip() or "GhostNode-Bann"
            print("%d\t%s\t%s\t%s\t%s" % (j["id"], j["action"], j["sub"], j["delete"], r))
    elif c == "ack":
        done = [int(x) for x in sys.argv[2].split()] if sys.argv[2].strip() else []
        failed = {}
        for l in open(sys.argv[3], encoding="utf-8"):
            i, _, m = l.rstrip("\n").partition(" ")
            if i.isdigit(): failed[i] = BAD.sub("", m)[:200]
        print(json.dumps({"done": done, "failed": failed}, separators=(",", ":")))
    else: sys.exit(2)
except Exception as e:
    print("bann: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
bann_py() { python3 -I -c "$BANN_PY" "$@"; }

bann_sync() {   # bann_sync auto|full → 0 ok, 1 Fehler
    local mode=${1:-full} d raw id act sub del reason out done='' rc=0 n=0
    bann_web_ok || return 0
    mstdn_installed || return 0
    exec 7>"$BANN_LOCK" 2>/dev/null || exec 7>"$CONF_DIR/.bann.lock"
    flock -n 7 || return 0
    if ! bann_hooks_ok; then bann_log "Mastodon-Hooks fehlen – Aufträge bleiben offen"; [ "$mode" = auto ] || warn "Bann: Mastodon-Hooks (mstdn_account_suspend/unsuspend) fehlen – Aufträge bleiben offen."; return 0; fi
    d=$(mktemp -d) || return 1
    chmod 700 "$d"
    if ! raw=$(bann_web_tool export 2>/dev/null); then rm -rf "$d"; bann_log "Webseite nicht erreichbar"; [ "$mode" = auto ] || warn "Bann: Webseite nicht erreichbar – übersprungen."; return 1; fi
    if ! printf '%s' "$raw" | bann_py jobs "$BANN_MAX" > "$d/jobs.tsv"; then rm -rf "$d"; bann_log "Liste ungültig"; warn "Bann: unerwartete Antwort der Webseite – nichts geändert."; return 1; fi
    : > "$d/failed"
    mstdn_load
    while IFS=$'\t' read -r id act sub del reason; do
        [[ "$id" =~ ^[0-9]+$ && "$sub" =~ ^[0-9]{1,12}$ && "$del" =~ ^([0-9]{4}-[0-9]{2}-[0-9]{2}|nie)$ ]] || continue
        n=$((n + 1))
        case "$act" in
            # Fehler, die eine Wiederholung nie löst, melden wir mit „MANUELL:“ – die Webseite hört dann sofort auf (Besitzerin 2026-12-04)
            suspend) if out=$(mstdn_account_suspend "$sub" "$reason" "$del" </dev/null 2>&1); then done+="$id "; bann_log "gesperrt #$sub (Löschung: $del)"
                elif printf '%s' "$out" | grep 'von Hand gesperrt' >/dev/null; then echo "$id MANUELL: Konto in Mastodon schon von Hand gesperrt" >> "$d/failed"; rc=1
                else echo "$id Sperren fehlgeschlagen" >> "$d/failed"; rc=1; fi
                printf '%s\n' "$out" >> "$BANN_LOG" 2>/dev/null || true ;;
            unsuspend) if out=$(mstdn_account_unsuspend "$sub" </dev/null 2>&1); then done+="$id "; bann_log "entsperrt #$sub"
                elif printf '%s' "$out" | grep 'schon gestartet' >/dev/null; then echo "$id MANUELL: Löschung in Mastodon war schon gestartet - keine Wiederherstellung" >> "$d/failed"; rc=1
                else echo "$id Entsperren fehlgeschlagen" >> "$d/failed"; rc=1; fi
                printf '%s\n' "$out" >> "$BANN_LOG" 2>/dev/null || true ;;
        esac
    done < "$d/jobs.tsv"
    if [ "$n" -gt 0 ]; then
        bann_py ack "$done" "$d/failed" > "$d/ack.json" && bann_web_tool ack < "$d/ack.json" >/dev/null 2>&1 || { bann_log "Rückmeldung an die Webseite fehlgeschlagen"; rc=1; }
    fi
    rm -rf "$d"
    return $rc
}
bann_cmd() {   # ghostnode bann [status|sync|auto]
    case "${1:-status}" in
        status)
            local s
            if bann_web_ok; then s=$(bann_web_tool status 2>/dev/null || echo '{}'); else s='{}'; fi
            echo "GhostNode-Bann: $(python3 -I -c 'import sys,json; d=json.loads(sys.argv[1] or "{}"); print("%s aktiv · %s Mastodon-Aufträge offen · Löschfrist %s" % (d.get("active","?"), d.get("open","?"), (str(d["delete_days"]) + " Tage") if d.get("delete_days") else "nie"))' "$s" 2>/dev/null || echo 'Webseite nicht erreichbar')"
            echo "  Mastodon: $(if ! mstdn_installed; then echo 'nicht eingerichtet'; elif bann_hooks_ok; then echo 'Hooks vorhanden – Abgleich jede Minute'; else echo 'Hooks fehlen (Block Mastodon) – Aufträge bleiben offen'; fi)"
            echo "  Protokoll: $BANN_LOG" ;;
        sync|abgleich) bann_sync full || exit 1 ;;
        auto) bann_sync auto || true ;;
        *) die "Aufruf: ghostnode bann [status|sync]" ;;
    esac
}
# <<< gn-bann
