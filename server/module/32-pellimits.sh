# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-pellimits: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-pellimits (Panel-Grenzen je Rolle + Sperren bei entzogenem Panel-Recht – Tests: tools/tests/pellimits_root_test.sh)
# Gameserver-Panel (Pelican) mit dem Plugin „User Creatable Servers“ (Boy132, github.com/pelican-dev/plugins, GPL-3.0 – nur das
# Datenmodell gelesen, kein Code übernommen): Tabelle user_resource_limits (user_id eindeutig, cpu %, memory MiB, disk MiB,
# server_limit; 0/leer = unbegrenzt). Das Plugin prüft die Grenzen selbst beim Anlegen (auch die Server-Anzahl).
# Soll-Stand kommt von der Webseite (tools/pel-limits.php export, Superuser-Liste über stdin wie bei „gn-sso“): wer das Recht des
# Panels hat und welche Stufen passen; die höchste Stufe gewinnt (hier, plim_py plan). Verknüpfung Webseite ↔ Panel wie beim
# Superuser-Abgleich: users.oauth->ghostnode = OIDC-„sub“ = Konto-Nummer der Webseite.
#   • Grenzen: nur für verknüpfte Konten, nie für die als „manuell“ markierten (Liste aus der Admin-Karte); Einträge, die wir angelegt
#     haben, werden wieder entfernt, wenn das Recht weg ist (ohne Eintrag kann man im Plugin nichts anlegen).
#   • Recht entzogen / Konto gesperrt oder abgelaufen: alle Server der Person sperren – über Pelicans eigenen SuspensionService
#     (app/Services/Servers/SuspensionService.php in $PEL_PANEL_VERSION: setzt servers.status und meldet es an Wings). Nie löschen.
#     Recht zurück → nur die Server freigeben, die WIR gesperrt haben (Liste in $PLIM_STATE). Panel-Root-Admins werden nie gesperrt.
#   • Zu viele Server (z. B. Stufe gesenkt): nichts löschen, nur melden (Karte, Protokoll).
#   • Gameserver-Anträge (Besitzerin 2026-12-12): Stufe mit „create“ = false → Panel nutzen ja, selbst anlegen nein: nur unsere Grenzen-Zeile
#     wird entfernt (ohne Eintrag kann das Plugin nichts anlegen), Server bleiben unberührt und werden deswegen nie gesperrt. Gebannte/gesperrte
#     Konten fehlen im Soll-Stand → Server gesperrt (nie gelöscht), nach Bann-Ende (wieder im Soll-Stand) freigegeben – der Agent prüft jede
#     Minute den Hash, es dauert also höchstens etwa eine Minute. Von Hand gesperrte Server (nicht in unserer Liste) werden nie freigegeben.
#   • Genehmigung zurückgezogen (Soll-Stand v 2, Liste „lock“): Panel nutzen weiter (falls über eine andere Rolle erlaubt), aber die EIGENEN
#     Server der Person (owner_id) werden gesperrt, unsere Grenzen-Zeile entfernt; neue Genehmigung → nur unsere Sperren wieder frei.
# Läuft bei „ghostnode update“ (pel_install), mit „ghostnode pelican grenzen sync“ und jede Minute über den Agent („auto“: nur bei
# geändertem Soll-Stand – Hash – oder spätestens alle $PLIM_FULL_EVERY Sekunden, damit neue Server gesperrter Personen auffallen).
PLIM_STATE=$CONF_DIR/pellimits-state.json          # 0600 root: Hash, von uns gesperrte Server, von uns gesetzte Grenzen
PLIM_STATUS=/var/lib/ghostnode/pellimits.json      # 0640 root:<Web-Benutzer>: Anzeige in Admin → Server
PLIM_LOG=/var/log/ghostnode-pellimits.log
PLIM_LOCK=/run/ghostnode-pellimits.lock
PLIM_FULL_EVERY=900
PLIM_MAX_IN=8000000                                # Obergrenze für den Soll-Stand (Zeichen) – geht über stdin ins Panel
plim_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$PLIM_LOG" 2>/dev/null || true; }
plim_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pel-limits.php" "$@"); }
plim_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/pel-limits.php" ]; }
plim_state_get() { if [ -s "$PLIM_STATE" ]; then cat "$PLIM_STATE"; else echo '{}'; fi; }
plim_state_put() { ( umask 077; printf '%s\n' "$1" > "$PLIM_STATE.tmp" ); chmod 600 "$PLIM_STATE.tmp"; chown root:root "$PLIM_STATE.tmp" 2>/dev/null || true; mv -f "$PLIM_STATE.tmp" "$PLIM_STATE"; }
plim_status_put() {
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$PLIM_STATUS")" 2>/dev/null || true
    printf '%s\n' "$1" > "$PLIM_STATUS.tmp"; chown root:"$APP_USER" "$PLIM_STATUS.tmp" 2>/dev/null || true; chmod 640 "$PLIM_STATUS.tmp"; mv -f "$PLIM_STATUS.tmp" "$PLIM_STATUS"
}
# Python-Helfer (streng: was nicht passt, wird abgelehnt – nie halb übernommen). Aufruf: plim_py BEFEHL [ARG …], Eingabe teils über stdin;
# ein ARG „@Datei“ wird aus der Datei gelesen (große JSON-Werte nie auf der Kommandozeile: Linux erlaubt dort höchstens 128 KiB je Wert).
#   plan              stdin = Antwort der Webseite → Soll-Stand {"users": {sub: {t, servers, cpu, memory, disk}}, "manual": [ids]} (sortiert)
#   input W S         Soll-Stand + alter Zustand → Eingabe fürs Panel {"want", "susp", "managed"}
#   valid R           Ergebnis des Panels prüfen (Exit 0/1)
#   state R S H N     neuer Zustand · weblog R S → nur Änderungen fürs Protokoll der Webseite (neue Überschreitungen)
#   lines R           Zeilen fürs Root-Protokoll · status R N → Anzeige für die Admin-Karte · sum R → Kurzmeldung · get J K → Wert
PLIM_PY='import sys, json, re
cmd = sys.argv[1]; a = [open(x[1:], encoding="utf-8").read() if x.startswith("@") else x for x in sys.argv[2:]]
SUB = re.compile(r"[0-9]{1,12}")
def idok(v): return type(v) is int and 0 < v <= 4294967295
def load(s):
    d = json.loads(s); assert isinstance(d, dict); return d
def out(d): print(json.dumps(d, sort_keys=True, separators=(",", ":"), ensure_ascii=False))
if cmd == "plan":
    d = load(sys.stdin.read())
    assert d.get("v") in (1, 2) and type(d.get("v")) is int and d.get("ok") is True   # v 2 = mit „create“ (ältere Scripts lehnen v 2 ab, statt „mitglied“ 0/0/0/0 als unbegrenzt zu lesen)
    tiers = d["tiers"]; assert isinstance(tiers, list) and 1 <= len(tiers) <= 10
    order = []; tv = {}
    for t in tiers:
        assert isinstance(t, dict)
        k = t["key"]; assert isinstance(k, str) and re.fullmatch(r"[a-z]{1,20}", k) and k not in tv
        v = {}
        for f, mx in (("servers", 1000), ("cpu", 100000), ("memory", 4096 * 1024), ("disk", 100000 * 1024)):
            x = t[f]; assert type(x) is int and 0 <= x <= mx; v[f] = x
        c = t.get("create", True) if d["v"] == 1 else t["create"]; assert type(c) is bool; v["create"] = c   # false = Panel nutzen ja, selbst Server anlegen nein (v 1 = ältere Webseite: fehlt → true; v 2: Pflicht)
        tv[k] = v; order.append(k)
    users = d["users"]; assert isinstance(users, dict) and len(users) <= 100000
    res = {}
    for sub, cand in users.items():
        assert SUB.fullmatch(sub) and isinstance(cand, list)
        ks = [k for k in cand if isinstance(k, str) and k in tv]
        best = min(ks, key=order.index) if ks else order[-1]   # Recht da, aber keine Stufe erkannt → unterste Stufe
        res[sub] = dict(tv[best], t=best)
    lock = d.get("lock", []) if d["v"] == 2 else []   # v 2: Genehmigung zurückgezogen → eigene Server sperren (Panel nutzen weiter)
    assert isinstance(lock, list) and len(lock) <= 100000
    for sub in lock:
        assert isinstance(sub, str) and SUB.fullmatch(sub)
        if sub in res: res[sub]["lock"] = True; res[sub]["create"] = False
    man = d.get("manual", []); assert isinstance(man, list) and len(man) <= 500 and all(idok(i) for i in man)
    out({"users": res, "manual": sorted(set(man))})
elif cmd == "input":
    w = load(a[0]); s = load(a[1])
    susp = {k: v for k, v in (s.get("susp") or {}).items() if re.fullmatch(r"[0-9]{1,10}", k) and idok(v)}
    out({"want": w, "susp": susp, "managed": [i for i in (s.get("managed") or []) if idok(i)]})
elif cmd == "valid":
    r = load(a[0])
    for k in ("limits", "removed", "suspended", "unsuspended", "over", "users", "errors", "managed"): assert isinstance(r.get(k), list), k
    assert isinstance(r.get("susp"), dict) and isinstance(r.get("plugin"), bool)
    assert all(re.fullmatch(r"[0-9]{1,10}", k) and idok(v) for k, v in r["susp"].items()) and all(idok(i) for i in r["managed"])
elif cmd == "state":
    r = load(a[0]); s = load(a[1]); h = a[2]; now = int(a[3])
    assert re.fullmatch(r"[0-9a-f]{64}", h)
    full = now if not r["errors"] else now - int(a[4]) + 300   # bei Fehlern in 5 Minuten noch einmal
    over = sorted("%d:%d" % (int(x.get("user", 0)), int(x.get("servers", 0))) for x in r["over"] if isinstance(x, dict))
    out({"hash": h, "full": full, "susp": r["susp"], "managed": r["managed"], "over": over})
elif cmd == "weblog":
    r = load(a[0]); s = load(a[1]); prev = set(s.get("over") or [])
    o = [x for x in r["over"] if isinstance(x, dict) and "%d:%d" % (int(x.get("user", 0)), int(x.get("servers", 0))) not in prev]
    w = {"suspended": r["suspended"], "unsuspended": r["unsuspended"], "over": o, "limits": r["limits"]}
    out(w if any(w.values()) else {})
elif cmd == "lines":
    r = load(a[0])
    for x in r["suspended"]: print("GESPERRT Server #%d (Panel-Benutzer #%d, Webseite #%s): Panel-Recht entzogen/gesperrt" % (int(x.get("server", 0)), int(x.get("user", 0)), x.get("sub", "?")))
    for x in r["unsuspended"]: print("FREIGEGEBEN Server #%d (Panel-Benutzer #%d, Webseite #%s)" % (int(x.get("server", 0)), int(x.get("user", 0)), x.get("sub", "?")))
    for x in r["limits"]: print("GRENZEN Panel-Benutzer #%d → %s" % (int(x.get("user", 0)), x.get("tier", "?")))
    for x in r["removed"]: print("GRENZEN ENTFERNT Panel-Benutzer #%d (kein Panel-Recht)" % int(x.get("user", 0)))
    for x in r["over"]: print("ZU VIELE SERVER Panel-Benutzer #%d: %d von erlaubt %d (nichts gelöscht)" % (int(x.get("user", 0)), int(x.get("servers", 0)), int(x.get("allowed", 0))))
    for e in r["errors"]: print("FEHLER " + str(e)[:300].replace("\n", " "))
elif cmd == "status":
    r = load(a[0])
    out({"updated": int(a[1]), "plugin": r["plugin"], "users": r["users"][:300], "suspended_total": len(r["susp"]), "errors": [str(e)[:300] for e in r["errors"]][:10]})
elif cmd == "sum":
    r = load(a[0])
    print("%d Konto/Konten · %d Grenzen gesetzt · %d gesperrt · %d freigegeben · %d mit zu vielen Servern%s" % (len(r["users"]), len(r["limits"]), len(r["suspended"]), len(r["unsuspended"]), len(r["over"]), "" if r["plugin"] else " · Plugin „User Creatable Servers“ fehlt (nur Sperren)"))
elif cmd == "get":
    v = load(a[0]).get(a[1], ""); print(v if not isinstance(v, (dict, list)) else len(v))
'
plim_py() { python3 -I -c "$PLIM_PY" "$@" 2>/dev/null; }

# Panel-Teil (Laravel, über pel_php_boot): Eingabe nur als JSON über stdin (nie in den Code eingesetzt), Datenbank nur über
# Eloquent/Query-Builder mit gebundenen Werten. Schreibt nur user_resource_limits und die Sperre der Server (SuspensionService).
PEL_LIMITS_PHP='$in = json_decode((string)stream_get_contents(STDIN, 8000000), true);
$emit = function (array $r) { echo PHP_EOL, "GNPLIM=", json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL; };
if (!is_array($in) || !is_array($in["want"]["users"] ?? null)) { echo PHP_EOL, "GNPLIM-FEHLER=Eingabe", PHP_EOL; exit(1); }
$want = $in["want"]["users"];
$manual = array_values(array_filter(array_map("intval", (array)($in["want"]["manual"] ?? []))));
$prevManaged = array_values(array_filter(array_map("intval", (array)($in["managed"] ?? []))));
$plugin = Illuminate\Support\Facades\Schema::hasTable("user_resource_limits");
$svc = app(App\Services\Servers\SuspensionService::class);
$r = ["plugin" => $plugin, "limits" => [], "removed" => [], "suspended" => [], "unsuspended" => [], "over" => [], "users" => [], "errors" => [], "susp" => [], "managed" => []];
$susp = [];
foreach ((array)($in["susp"] ?? []) as $sid => $uid) { $s = App\Models\Server::find((int)$sid); if ($s && $s->isSuspended()) $susp[(int)$sid] = (int)$uid; }
$linked = [];
foreach (App\Models\User::query()->orderBy("id")->cursor() as $u) {
    $sub = (string)((is_array($u->oauth) ? $u->oauth : [])["ghostnode"] ?? "");
    if (preg_match("/^[0-9]{1,12}$/", $sub)) $linked[] = [$u, $sub];
}
$stop = !$want && $linked;
if ($stop) $r["errors"][] = "Sicherheitsstopp: die Webseite meldet niemanden mit Panel-Recht – nichts gesperrt.";
$toggle = function (App\Models\Server $s, bool $on) use ($svc, &$r): bool {
    if (!is_null($s->transfer)) { $r["errors"][] = "Server #" . $s->id . " wird gerade umgezogen – später noch einmal."; return false; }
    try { $svc->handle($s, $on ? App\Enums\SuspendAction::Suspend : App\Enums\SuspendAction::Unsuspend); }
    catch (Throwable $e) {
        $s->refresh();
        if ($s->isSuspended() !== $on) { $r["errors"][] = "Server #" . $s->id . ": " . mb_substr($e->getMessage(), 0, 200); return false; }
        $r["errors"][] = "Server #" . $s->id . ": im Panel " . ($on ? "gesperrt" : "freigegeben") . ", Wings nicht erreicht (" . mb_substr($e->getMessage(), 0, 120) . ")";
    }
    return true;
};
$managed = [];
foreach ($linked as [$u, $sub]) {
    $uid = (int)$u->id; $isManual = in_array($uid, $manual, true);
    $servers = App\Models\Server::query()->where("owner_id", $uid)->get();
    $row = ["id" => $uid, "username" => mb_substr((string)$u->username, 0, 60), "sub" => $sub, "tier" => "", "servers" => $servers->count(), "over" => false, "suspended" => 0, "manual" => $isManual];
    if ($isManual) { if (in_array($uid, $prevManaged, true)) $managed[] = $uid; $row["suspended"] = count(array_keys($susp, $uid, true)); $r["users"][] = $row; continue; }
    $w = $want[$sub] ?? null;
    if (is_array($w)) {
        $row["tier"] = preg_replace("/[^a-z]/", "", (string)($w["t"] ?? ""));
        $lim = ["cpu" => max(0, (int)($w["cpu"] ?? 0)), "memory" => max(0, (int)($w["memory"] ?? 0)), "disk" => max(0, (int)($w["disk"] ?? 0))];
        $cnt = max(0, (int)($w["servers"] ?? 0)); $lim["server_limit"] = $cnt > 0 ? $cnt : null;
        $lck = !empty($w["lock"]);   // Genehmigung zurückgezogen: eigene Server sperren, nichts anlegen (Panel nutzen weiter)
        $crt = !$lck && (!array_key_exists("create", $w) || !empty($w["create"]));
        if (!$crt) {
            // Panel-Recht ja, selbst anlegen nein: nur UNSERE Grenzen-Zeile entfernen (ohne Eintrag kann das Plugin nichts anlegen); fremde Zeilen, Server und Sperren bleiben
            $cnt = 0;
            if ($plugin && in_array($uid, $prevManaged, true)) {
                Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->delete();
                $r["removed"][] = ["user" => $uid, "sub" => $sub];
            }
        } elseif ($plugin) {
            $cur = Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->first();
            $same = $cur && (int)$cur->cpu === $lim["cpu"] && (int)$cur->memory === $lim["memory"] && (int)$cur->disk === $lim["disk"] && (is_null($cur->server_limit) ? null : (int)$cur->server_limit) === $lim["server_limit"];
            if (!$cur) { Illuminate\Support\Facades\DB::table("user_resource_limits")->insert($lim + ["user_id" => $uid, "created_at" => now(), "updated_at" => now()]); }
            elseif (!$same) { Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->update($lim + ["updated_at" => now()]); }
            if (!$cur || !$same) $r["limits"][] = ["user" => $uid, "sub" => $sub, "tier" => $row["tier"]];
            if (!$cur || in_array($uid, $prevManaged, true) || !$same) $managed[] = $uid;
        }
        if ($cnt > 0 && $servers->count() > $cnt) { $row["over"] = true; $r["over"][] = ["user" => $uid, "sub" => $sub, "servers" => $servers->count(), "allowed" => $cnt]; }
        if ($lck) {
            // nur Server, die der Person gehören (owner_id); nie löschen; Panel-Root-Admins nie
            if (!$stop && !$u->isRootAdmin()) {
                foreach ($servers as $s) {
                    if ($s->isSuspended()) continue;
                    if ($toggle($s, true)) { $susp[(int)$s->id] = $uid; $r["suspended"][] = ["server" => (int)$s->id, "user" => $uid, "sub" => $sub]; }
                }
            } elseif (!$stop) { $r["errors"][] = "Panel-Benutzer #" . $uid . ": Genehmigung zurückgezogen, ist im Panel aber Root Admin – Server nicht gesperrt (bitte selbst prüfen)."; }
        } else foreach ($servers as $s) {   // freigeben: nur, was WIR gesperrt haben (von Hand gesperrte nie)
            if (($susp[(int)$s->id] ?? null) !== $uid) continue;
            if (!$s->isSuspended()) { unset($susp[(int)$s->id]); continue; }
            if ($toggle($s, false)) { unset($susp[(int)$s->id]); $r["unsuspended"][] = ["server" => (int)$s->id, "user" => $uid, "sub" => $sub]; }
        }
    } else {
        if ($plugin && in_array($uid, $prevManaged, true)) {
            Illuminate\Support\Facades\DB::table("user_resource_limits")->where("user_id", $uid)->delete();
            $r["removed"][] = ["user" => $uid, "sub" => $sub];
        }
        if (!$stop && !$u->isRootAdmin()) {
            foreach ($servers as $s) {
                if ($s->isSuspended()) continue;
                if ($toggle($s, true)) { $susp[(int)$s->id] = $uid; $r["suspended"][] = ["server" => (int)$s->id, "user" => $uid, "sub" => $sub]; }
            }
        } elseif (!$stop) { $r["errors"][] = "Panel-Benutzer #" . $uid . " hat kein Panel-Recht mehr, ist im Panel aber Root Admin – Server nicht gesperrt (bitte selbst prüfen)."; }
    }
    $row["suspended"] = count(array_keys($susp, $uid, true));
    $r["users"][] = $row;
}
$r["susp"] = (object)array_map("intval", $susp);
$r["managed"] = array_values(array_unique($managed));
$emit($r);'

plim_sync() {   # plim_sync [auto|full] → 0 abgeglichen/nichts zu tun, 1 Fehler (Zustand dann unverändert)
    local mode=${1:-full}
    pel_installed || return 0
    pel_load
    if ! plim_web_ok; then [ "$mode" = auto ] || warn "Panel-Grenzen: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    exec 8>"$PLIM_LOCK" 2>/dev/null || exec 8>"$CONF_DIR/.pellimits.lock"
    flock -n 8 || { [ "$mode" = auto ] || ok "Abgleich der Panel-Grenzen läuft schon."; return 0; }
    local tmp exp hash now out weblog
    tmp=$(mktemp -d) || return 1; chmod 700 "$tmp"
    exp=$(sso_superusers_text | plim_web_tool export 2>/dev/null) || { rm -rf "$tmp"; warn "Panel-Grenzen: Webseite nicht erreichbar – nichts geändert."; plim_log "FEHLER Webseite nicht erreichbar"; return 1; }
    if ! printf '%s' "$exp" | plim_py plan > "$tmp/want"; then rm -rf "$tmp"; warn "Panel-Grenzen: Antwort der Webseite ungültig – nichts geändert."; plim_log "FEHLER Antwort der Webseite ungültig"; return 1; fi
    hash=$(sha256sum < "$tmp/want" | cut -c1-64)
    plim_state_get > "$tmp/state"; plim_py get "@$tmp/state" hash >/dev/null || echo '{}' > "$tmp/state"
    now=$(date +%s)
    if [ "$mode" = auto ] && [ "$(plim_py get "@$tmp/state" hash)" = "$hash" ]; then
        local full; full=$(plim_py get "@$tmp/state" full) || full=0; [[ "$full" =~ ^[0-9]+$ ]] || full=0
        if [ $(( now - full )) -lt "$PLIM_FULL_EVERY" ]; then rm -rf "$tmp"; return 0; fi
    fi
    plim_py input "@$tmp/want" "@$tmp/state" > "$tmp/in" || { rm -rf "$tmp"; return 1; }
    if [ "$(wc -c < "$tmp/in")" -gt "$PLIM_MAX_IN" ]; then rm -rf "$tmp"; warn "Panel-Grenzen: Soll-Stand zu groß – nichts geändert."; plim_log "FEHLER Soll-Stand zu groß"; return 1; fi
    out=$(pel_php_boot "$PEL_LIMITS_PHP" < "$tmp/in" 2>&1) || true
    printf '%s\n' "$out" | sed -n 's/^GNPLIM=\({.*}\)[[:space:]]*$/\1/p' | tail -1 > "$tmp/res"
    if [ ! -s "$tmp/res" ] || ! plim_py valid "@$tmp/res"; then
        rm -rf "$tmp"
        warn "Panel-Grenzen: Abgleich im Panel fehlgeschlagen (Protokoll: $PEL_DIR/storage/logs/) – nichts gemerkt, nächster Versuch beim nächsten Lauf."
        plim_log "FEHLER Abgleich im Panel fehlgeschlagen"; return 1
    fi
    weblog=$(plim_py weblog "@$tmp/res" "@$tmp/state") || weblog='{}'
    plim_py state "@$tmp/res" "@$tmp/state" "$hash" "$now" "$PLIM_FULL_EVERY" > "$tmp/nstate" || { rm -rf "$tmp"; return 1; }
    plim_state_put "$(cat "$tmp/nstate")"
    plim_status_put "$(plim_py status "@$tmp/res" "$now")"
    plim_py lines "@$tmp/res" | while IFS= read -r l; do plim_log "$l"; done || true
    if [ -n "$weblog" ] && [ "$weblog" != '{}' ]; then printf '%s' "$weblog" | plim_web_tool log >/dev/null 2>&1 || true; fi
    if [ "$mode" != auto ] || { [ -n "$weblog" ] && [ "$weblog" != '{}' ]; }; then ok "Panel-Grenzen: $(plim_py sum "@$tmp/res")"; fi
    rm -rf "$tmp"
    return 0
}
plim_cmd() {   # ghostnode pelican grenzen [status|sync|auto]
    pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"
    case "${1:-status}" in
        sync|abgleich) plim_sync full ;;
        auto) plim_sync auto ;;
        status)
            local st="@$PLIM_STATUS"; plim_py get "$st" updated >/dev/null || st='{}'
            local up; up=$(plim_py get "$st" updated)
            echo "Panel-Grenzen je Rolle (Plugin „User Creatable Servers“) – einstellen: Webseite → Admin → Server → 🎮 Panel-Grenzen je Rolle"
            if [[ "$up" =~ ^[0-9]+$ ]]; then
                echo "  Letzter Abgleich: $(date -d "@$up" '+%d.%m.%Y %H:%M' 2>/dev/null || echo "$up") · Plugin: $([ "$(plim_py get "$st" plugin)" = True ] && echo installiert || echo 'fehlt (nur Sperren)')"
                echo "  Verknüpfte Konten: $(plim_py get "$st" users) · von uns gesperrte Server: $(plim_py get "$st" suspended_total) · Fehler: $(plim_py get "$st" errors)"
            else echo "  Noch kein Abgleich – jetzt: ghostnode pelican grenzen sync"; fi
            [ -f "$PLIM_LOG" ] && { echo "  Letzte Einträge ($PLIM_LOG):"; tail -n 8 "$PLIM_LOG" | sed 's/^/    /'; }
            return 0 ;;
        *) die "Aufruf: ghostnode pelican grenzen [status|sync]" ;;
    esac
}
# <<< gn-pellimits
