# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-avatar: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-avatar (9.6 Profilbilder: GhostNode ist die einzige Quelle – Tests: tools/tests/avatar_root_test.sh)
# Die Webseite (inc/modules/avatar.php) hat EIN Profilbild je Konto. Hier wird es in die Dienste gebracht – nur für Konten, die dort über
# „Mit GhostNode anmelden“ verknüpft sind (OIDC-„sub“ = Konto-Nummer der Webseite):
#   • Mastodon: Account-Avatar über Mastodons eigenen UpdateAccountService (app/services/update_account_service.rb in $MSTDN_VERSION,
#     nur gelesen) + Update an die Follower. Gesetzt wird, wenn sich die Version auf der Webseite ändert ODER das Bild in Mastodon
#     selbst geändert wurde (Fingerabdruck Dateiname|Zeit) – dann wird es wieder durch das GhostNode-Bild ersetzt (Besitzerin 2026-12-01).
#   • Gameserver-Panel: eigenes Plugin server/pelican-plugins/ghostnode-avatars (Avatar-Anbieter „GhostNode“ über Pelicans
#     AvatarService) + FILAMENT_AVATAR_PROVIDER=ghostnode, FILAMENT_UPLOADABLE_AVATARS=false (im Panel hochgeladene Bilder gelten nicht);
#     die signierten Bild-Adressen schreibt der Abgleich nach storage/app/ghostnode-avatars.json (nur bei Änderung).
#   • Roundcube: bewusst nicht – Roundcube kennt kein Konto-Bild (nur Kontaktfotos im Adressbuch); siehe server/ROOTSERVER.md.
# Läuft bei „ghostnode update“ (pel_install / mstdn_install), mit „ghostnode avatare sync“ und jede Minute über den Agent („auto“: nur
# wenn sich die Liste der Webseite geändert hat – Hash – oder spätestens alle $AVS_FULL_EVERY Sekunden, damit Änderungen in Mastodon auffallen).
AVS_STATE=$CONF_DIR/avatar-sync.json        # 0600 root: Hash, letzter voller Lauf, Mastodon {sub: {v, fp}}
AVS_LOG=/var/log/ghostnode-avatar.log
AVS_LOCK=/run/ghostnode-avatar.lock
AVS_FULL_EVERY=600
AVS_MAX_SET=40                              # höchstens so viele Mastodon-Bilder je Lauf (Rest beim nächsten)
AVS_PEL_ID=ghostnode-avatars
AVS_PEL_PROVIDER='GhostNode\\Avatars\\Providers\\GhostNodeAvatarsPluginProvider'   # in PHP-"…": \\ → \
avs_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$AVS_LOG" 2>/dev/null || true; }
avs_web_tool() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/avatar-sync.php" "$@"); }
avs_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/avatar-sync.php" ]; }
avs_state_get() { if [ -s "$AVS_STATE" ]; then cat "$AVS_STATE"; else echo '{}'; fi; }
avs_state_put() { ( umask 077; printf '%s\n' "$1" > "$AVS_STATE.tmp" ); chmod 600 "$AVS_STATE.tmp"; chown root:root "$AVS_STATE.tmp" 2>/dev/null || true; mv -f "$AVS_STATE.tmp" "$AVS_STATE"; }
# Python-Helfer (streng: was nicht passt, wird abgelehnt). Große Werte nie auf der Kommandozeile – Dateien als Argumente.
#   norm              stdin = Liste der Webseite → geprüft und sortiert {"base","users":{sub:{v,path}}} (Exit 1 = ungültig)
#   pelmap N          Datei für das Panel-Plugin {"v":1,"base","users":{sub:path}}
#   mwant N           {sub: v} für Mastodon
#   mcheck W O        Ausgabe des Mastodon-Prüfschritts (Zeile „GNAV=…“) → {"need":[sub…] (höchstens AVS_MAX_SET), "linked":{sub:fp}}
#   mstate W P C S    neuer Mastodon-Zustand: verknüpfte Konten mit gesetzter Version (S = Zeilen „sub fp“ der gesetzten Bilder)
#   get J K           Wert aus JSON (Zahl/Text) · hash N → SHA-256 der Liste
AVS_PY='import sys, json, re, hashlib
SUB = re.compile(r"[0-9]{1,12}"); VER = re.compile(r"[0-9a-z]{1,16}"); FP = re.compile(r"[^\x00-\x1f]{0,300}")
PATH = re.compile(r"/avatar\.php\?u=([0-9]{1,12})&s=[0-9]{2,3}&v=([0-9a-z]{1,16})&k=[0-9a-f]{16}")
BASE = re.compile(r"https://[A-Za-z0-9.\-]+(:[0-9]{1,5})?")
def load(p):
    with open(p, encoding="utf-8") as f: return json.load(f)
def norm(d):
    if not isinstance(d, dict) or d.get("v") != 1 or not isinstance(d.get("base"), str) or not BASE.fullmatch(d["base"]) or not isinstance(d.get("users"), dict): raise ValueError("Liste")
    out = {}
    for k, u in d["users"].items():
        if not SUB.fullmatch(str(k)) or not isinstance(u, dict) or not isinstance(u.get("v"), str) or not VER.fullmatch(u["v"]) or not isinstance(u.get("path"), str): raise ValueError("Eintrag")
        m = PATH.fullmatch(u["path"])
        if not m or m.group(1) != str(k) or m.group(2) != u["v"]: raise ValueError("Pfad")
        out[str(k)] = {"v": u["v"], "path": u["path"]}
    return {"base": d["base"], "users": dict(sorted(out.items(), key=lambda x: int(x[0])))}
def lastline(txt, tag):
    for l in reversed(txt.splitlines()):
        if l.startswith(tag + "="): return json.loads(l[len(tag) + 1:])
    raise ValueError("keine Antwort")
c = sys.argv[1]; a = sys.argv[2:]
try:
    if c == "norm": print(json.dumps(norm(json.load(sys.stdin)), separators=(",", ":")))
    elif c == "hash": print(hashlib.sha256(open(a[0], "rb").read()).hexdigest())
    elif c == "pelmap":
        n = load(a[0]); print(json.dumps({"v": 1, "base": n["base"], "users": {k: u["path"] for k, u in n["users"].items()}}, separators=(",", ":")))
    elif c == "mwant": print(json.dumps({k: u["v"] for k, u in load(a[0])["users"].items()}, separators=(",", ":")))
    elif c == "mcheck":
        w = load(a[0]); r = lastline(open(a[1], encoding="utf-8", errors="replace").read(), "GNAV")
        need = [str(s) for s in r.get("need", []) if SUB.fullmatch(str(s)) and str(s) in w]
        linked = {str(k): str(v) for k, v in (r.get("linked") or {}).items() if SUB.fullmatch(str(k)) and str(k) in w and isinstance(v, str) and FP.fullmatch(v)}
        if not isinstance(r.get("need"), list) or not isinstance(r.get("linked"), dict): raise ValueError("Antwort")
        print(json.dumps({"need": sorted(set(need), key=int)[:int(a[2])], "linked": linked, "more": max(0, len(set(need)) - int(a[2]))}, separators=(",", ":")))
    elif c == "mstate":
        w = load(a[0]); p = load(a[1]) if a[1] != "-" else {}; ck = load(a[2]); done = {}
        for l in open(a[3], encoding="utf-8"):
            s, _, fp = l.rstrip("\n").partition(" ")
            if SUB.fullmatch(s) and FP.fullmatch(fp): done[s] = fp
        out = {}
        for s, fp in ck["linked"].items():
            if s in done: out[s] = {"v": w[s], "fp": done[s]}
            elif s not in ck["need"] and isinstance(p.get(s), dict): out[s] = {"v": str(p[s].get("v", "")), "fp": fp}
        print(json.dumps(dict(sorted(out.items(), key=lambda x: int(x[0]))), separators=(",", ":")))
    elif c == "get":
        v = json.loads(a[0]).get(a[1], ""); print(json.dumps(v, separators=(",", ":")) if isinstance(v, (dict, list)) else v)
    else: sys.exit(2)
except Exception as e:
    print("avs: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
avs_py() { python3 -I -c "$AVS_PY" "$@"; }

# ---- Mastodon (im laufenden „web“-Container, Bild über stdin – nie über die Befehlszeile)
MSTDN_AVATAR_RB='step = ENV["GN_STEP"].to_s
fpf = ->(a) { "#{a.avatar_file_name}|#{a.avatar_updated_at.to_i}" }
if step == "check"
  want = (JSON.parse($stdin.gets.to_s) rescue {}); prev = (JSON.parse($stdin.gets.to_s) rescue {})
  want = {} unless want.is_a?(Hash); prev = {} unless prev.is_a?(Hash)
  subs = want.keys.map(&:to_s).grep(/\A\d{1,12}\z/)
  need = []; linked = {}
  subs.each_slice(500) do |part|
    Identity.where(provider: "openid_connect", uid: part).includes(user: :account).each do |i|
      a = i.user&.account
      next if a.nil? || a.suspended?
      fp = fpf.(a); linked[i.uid] = fp
      p = prev[i.uid].is_a?(Hash) ? prev[i.uid] : {}
      need << i.uid if p["v"].to_s != want[i.uid].to_s || p["fp"].to_s != fp
    end
  end
  puts "GNAV=" + JSON.generate({need: need, linked: linked})
elsif step == "set"
  sub = ENV["GN_SUB"].to_s
  abort "GNAVSET=bad" unless sub.match?(/\A\d{1,12}\z/)
  a = Identity.find_by(provider: "openid_connect", uid: sub)&.user&.account
  if a.nil? then puts "GNAVSET=nouser"; exit end
  data = $stdin.binmode.read.to_s
  abort "GNAVSET=leer" if data.bytesize < 60 || data.byteslice(0, 8) != "\x89PNG\r\n\x1A\n".b
  require "tempfile"
  t = Tempfile.new(["ghostnode-avatar", ".png"]); t.binmode; t.write(data); t.flush; t.rewind
  ok = UpdateAccountService.new.call(a, { avatar: t }, raise_error: true)
  t.close!
  ActivityPub::UpdateDistributionWorker.perform_async(a.id) if ok && defined?(ActivityPub::UpdateDistributionWorker)
  a.reload
  puts "GNAVSET=" + fpf.(a)
end'
avs_mastodon() {   # avs_mastodon TMPDIR → 0 ok/nichts zu tun, 1 Fehler (Zustand bleibt)
    local d=$1 out n=0 s fp prev ms
    mstdn_installed || return 0
    mstdn_load
    [ "${MSTDN_SSO:-0}" = 1 ] || return 0
    avs_py mwant "$d/norm.json" > "$d/want.json" || return 1
    prev=$(avs_py get "$(avs_state_get)" mastodon); [ -n "$prev" ] || prev='{}'
    printf '%s\n%s\n' "$(cat "$d/want.json")" "$prev" > "$d/check.in"
    mstdn_rails_in -e GN_STEP=check web bin/rails runner "$MSTDN_AVATAR_RB" < "$d/check.in" > "$d/check.out" 2>>"$MSTDN_LOG" || true
    if ! avs_py mcheck "$d/want.json" "$d/check.out" "$AVS_MAX_SET" > "$d/check.json"; then
        warn "Profilbilder → Mastodon: Prüfung fehlgeschlagen – läuft Mastodon? Protokoll: $MSTDN_LOG"; avs_log "mastodon: Prüfung fehlgeschlagen"; return 1
    fi
    printf '%s' "$prev" > "$d/prev.json"; : > "$d/set.txt"
    for s in $(avs_py get "$(cat "$d/check.json")" need | python3 -I -c 'import sys,json; print(" ".join(json.load(sys.stdin)))'); do
        [[ "$s" =~ ^[0-9]{1,12}$ ]] || continue
        if ! avs_web_tool png "--sub=$s" --size=512 > "$d/a.png" 2>/dev/null || [ ! -s "$d/a.png" ]; then avs_log "mastodon: Bild #$s nicht lesbar"; continue; fi
        out=$(mstdn_rails_in -e GN_STEP=set -e "GN_SUB=$s" web bin/rails runner "$MSTDN_AVATAR_RB" < "$d/a.png" 2>>"$MSTDN_LOG") || true
        fp=$(printf '%s\n' "$out" | sed -n 's/^GNAVSET=\(.*\)$/\1/p' | tail -1)
        case "$fp" in
            ''|bad|leer) avs_log "mastodon: #$s nicht gesetzt" ;;
            nouser) ;;
            *) printf '%s %s\n' "$s" "$fp" >> "$d/set.txt"; n=$((n + 1)) ;;
        esac
    done
    ms=$(avs_py mstate "$d/want.json" "$d/prev.json" "$d/check.json" "$d/set.txt") || { avs_log "mastodon: Zustand nicht berechenbar"; return 1; }
    AVS_NEW_MASTODON=$ms
    [ "$(avs_py get "$(cat "$d/check.json")" more)" = 0 ] || AVS_MORE=1   # Rest beim nächsten Lauf (Hash nicht merken)
    if [ "$n" -gt 0 ]; then
        python3 -I -c 'import sys,json; print(json.dumps({"applied":[l.split(" ")[0] for l in open(sys.argv[1]) if l.strip()]}))' "$d/set.txt" | avs_web_tool log --dienst=mastodon >/dev/null 2>&1 || true
        ok "Profilbilder → Mastodon: $n gesetzt (GhostNode-Bild)"; avs_log "mastodon: $n gesetzt"
    fi
    return 0
}

# ---- Gameserver-Panel: Plugin einspielen (bei update) + Zuordnungs-Datei schreiben (bei Änderung)
avs_pel_src() { echo "${AVS_PEL_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/pelican-plugins/$AVS_PEL_ID}"; }
avs_pel_dst() { echo "$PEL_DIR/plugins/$AVS_PEL_ID"; }
avs_pel_map() { echo "$PEL_DIR/storage/app/ghostnode-avatars.json"; }
avs_pel_off() { local dst; dst=$(avs_pel_dst); if [ -d "$dst" ]; then rm -rf "$dst"; pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi; return 0; }
avs_pel_loaded() { local out; out=$(pel_php_boot 'echo PHP_EOL, "GNAV=", $app->providerIsLoaded("'"$AVS_PEL_PROVIDER"'") ? "ok" : "fehlt", PHP_EOL;' 2>&1) || true; grep -q '^GNAV=ok' <<<"$out"; }
avs_pel_env() {   # Anbieter „ghostnode“, keine Uploads im Panel (GhostNode ist die einzige Quelle) → 0 unverändert, 10 geändert
    local ch=0
    [ "$(pel_env_get FILAMENT_AVATAR_PROVIDER)" = ghostnode ] || { pel_env_set FILAMENT_AVATAR_PROVIDER ghostnode; ch=1; }
    [ "$(pel_env_get FILAMENT_UPLOADABLE_AVATARS)" = false ] || { pel_env_set FILAMENT_UPLOADABLE_AVATARS false; ch=1; }
    [ "$ch" = 1 ] && return 10; return 0
}
avs_pel_plugin() {   # einspielen/aktualisieren → 0 ok/aktuell, 1 nicht eingespielt (Panel zeigt dann seine Standard-Bilder)
    local src dst tmp rc=0
    src=$(avs_pel_src); dst=$(avs_pel_dst)
    if [ ! -f "$src/plugin.json" ] || [ ! -f "$src/src/Providers/GhostNodeAvatarsPluginProvider.php" ]; then warn "Plugin GhostNode Avatars fehlt ($src) – übersprungen."; return 1; fi
    if ! pel_boot_ok; then
        if [ -d "$dst" ]; then avs_pel_off; fi
        if ! pel_boot_ok; then warn "Panel startet schon ohne GhostNode-Profilbilder nicht – übersprungen (ghostnode pelican logs)."; return 1; fi
        warn "Panel startete mit der alten Fassung der GhostNode-Profilbilder nicht – entfernt, neue Fassung wird geprüft."
    fi
    install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$PEL_DIR/plugins" "$PEL_HOME"
    tmp=$(mktemp -d "$PEL_HOME/$AVS_PEL_ID.XXXXXX") || return 1
    cp -a "$src/." "$tmp/"
    if ! python3 -I - "$tmp/plugin.json" "$dst/plugin.json" <<'PY'
import json, sys
new = json.load(open(sys.argv[1], encoding='utf-8'))
if not isinstance(new, dict) or new.get('id') != 'ghostnode-avatars' or new.get('composer_packages'):
    sys.exit(1)
try:
    meta = json.load(open(sys.argv[2], encoding='utf-8')).get('meta') or {}
except Exception:
    meta = {}
meta['status'] = 'enabled'
meta['status_message'] = None
new['meta'] = meta
with open(sys.argv[1], 'w', encoding='utf-8') as f:
    json.dump(new, f, indent=4, ensure_ascii=False)
    f.write('\n')
PY
    then rm -rf "$tmp"; warn "plugin.json der GhostNode-Profilbilder nicht lesbar – übersprungen."; return 1; fi
    avs_pel_env || rc=$?
    if [ -d "$dst" ] && diff -rq "$tmp" "$dst" >/dev/null 2>&1; then
        rm -rf "$tmp"
        if [ "$rc" = 10 ]; then pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi
        ok "Panel: Profilbilder von GhostNode aktuell"; return 0
    fi
    chown -R "$PEL_USER:$PEL_USER" "$tmp"; chmod -R u+rwX,g+rX,g-w,o-rwx "$tmp"
    rm -rf "$dst"; mv "$tmp" "$dst"
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    if ! pel_boot_ok; then
        avs_pel_off
        warn "Panel startete mit den GhostNode-Profilbildern nicht – Plugin wieder entfernt. Protokoll: $PEL_DIR/storage/logs/"
        return 1
    fi
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    if ! avs_pel_loaded; then warn "GhostNode-Profilbilder eingespielt, aber vom Panel nicht geladen (Panel → Admin → Plugins prüfen)."; return 1; fi
    ok "Panel: Profilbilder kommen von GhostNode (im Panel hochgeladene Bilder gelten nicht)"
}
avs_pelican() {   # avs_pelican TMPDIR – Zuordnungs-Datei schreiben, wenn anders (kein Panel-Start nötig)
    local d=$1 map rc=0
    pel_installed || return 0
    pel_load
    [ "${PEL_SSO:-0}" = 1 ] || return 0
    [ -f "$(avs_pel_dst)/plugin.json" ] || return 0   # Plugin (noch) nicht eingespielt – kommt mit „ghostnode update“
    map=$(avs_pel_map)
    avs_py pelmap "$d/norm.json" > "$d/pel.json" || return 1
    avs_pel_env || rc=$?
    if [ ! -f "$map" ] || ! cmp -s "$d/pel.json" "$map"; then
        install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$(dirname "$map")" 2>/dev/null || true
        install -m 0640 -o "$PEL_USER" -g "$PEL_USER" "$d/pel.json" "$map.tmp" 2>/dev/null || { cp "$d/pel.json" "$map.tmp"; chmod 640 "$map.tmp"; }
        mv -f "$map.tmp" "$map"
        avs_log "pelican: Zuordnung aktualisiert"
        ok "Profilbilder → Panel: Zuordnung aktualisiert"
    fi
    if [ "$rc" = 10 ]; then pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; avs_log "pelican: Avatar-Einstellungen wiederhergestellt"; fi
    return 0
}

avs_sync() {   # avs_sync auto|full → 0 ok, 1 Fehler
    local mode=${1:-full} d raw h st now full rc=0
    { mstdn_installed || pel_installed; } || return 0
    avs_web_ok || return 0
    exec 8>"$AVS_LOCK" 2>/dev/null || exec 8>"$CONF_DIR/.avatar-sync.lock"
    flock -n 8 || return 0
    d=$(mktemp -d) || return 1
    chmod 700 "$d"
    if ! raw=$(avs_web_tool list "--base=https://$DOMAIN" 2>/dev/null); then rm -rf "$d"; avs_log "Webseite nicht erreichbar"; [ "$mode" = auto ] || warn "Profilbilder: Webseite nicht erreichbar – übersprungen."; return 1; fi
    if ! printf '%s' "$raw" | avs_py norm > "$d/norm.json"; then rm -rf "$d"; avs_log "Liste ungültig"; warn "Profilbilder: unerwartete Antwort der Webseite – nichts geändert."; return 1; fi
    h=$(avs_py hash "$d/norm.json"); st=$(avs_state_get); now=$(date +%s)
    full=$(avs_py get "$st" full); [[ "$full" =~ ^[0-9]+$ ]] || full=0
    if [ "$mode" = auto ] && [ "$h" = "$(avs_py get "$st" hash)" ] && [ $((now - full)) -lt "$AVS_FULL_EVERY" ]; then rm -rf "$d"; return 0; fi
    AVS_NEW_MASTODON=''; AVS_MORE=0
    avs_pelican "$d" || rc=1
    avs_mastodon "$d" || rc=1
    [ -n "$AVS_NEW_MASTODON" ] || AVS_NEW_MASTODON=$(avs_py get "$st" mastodon); [ -n "$AVS_NEW_MASTODON" ] || AVS_NEW_MASTODON='{}'
    if [ "$rc" = 0 ]; then
        avs_state_put "$(python3 -I -c 'import sys,json; print(json.dumps({"hash":sys.argv[1],"full":int(sys.argv[2]),"mastodon":json.loads(sys.argv[3])},separators=(",",":")))' "$([ "$AVS_MORE" = 1 ] || echo "$h")" "$now" "$AVS_NEW_MASTODON")"
    fi
    rm -rf "$d"
    return $rc
}
avs_cmd() {   # ghostnode avatare [status|sync|auto]
    case "${1:-status}" in
        status)
            local st; st=$(avs_state_get)
            echo "Profilbilder (GhostNode ist die einzige Quelle): letzter voller Abgleich $(f=$(avs_py get "$st" full); [[ "$f" =~ ^[1-9][0-9]*$ ]] && date -d "@$f" '+%d.%m.%Y %H:%M' || echo nie)"
            echo "  Mastodon: $(python3 -I -c 'import sys,json; print(len(json.loads(sys.argv[1]).get("mastodon") or {}))' "$st" 2>/dev/null || echo 0) verknüpfte Konten abgeglichen"
            if pel_installed; then pel_load; echo "  Panel: $([ -f "$(avs_pel_dst)/plugin.json" ] && echo "Plugin eingespielt (Anbieter $(pel_env_get FILAMENT_AVATAR_PROVIDER))" || echo 'Plugin nicht eingespielt – ghostnode pelican update')"; fi
            echo "  Roundcube: kein Konto-Bild vorgesehen (nur Kontaktfotos) – nicht abgeglichen" ;;
        sync|abgleich) avs_sync full || exit 1 ;;
        auto) avs_sync auto || true ;;
        *) die "Aufruf: ghostnode avatare [status|sync]" ;;
    esac
}
# <<< gn-avatar
