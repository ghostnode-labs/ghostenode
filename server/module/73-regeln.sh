# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-regeln: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-regeln (📜 Regel-Zentrale → Dienste verteilen – Tests: tools/tests/regeln_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): Mastodon v4.7.10 app/models/rule.rb + rule_translation.rb (text ≤ 300,
# hint, priority, deleted_at = Soft-Delete über Discard), config/routes/admin.rb (keine Admin-REST-API für Regeln → rails runner);
# Übersetzungen: Mastodon v5.0.4 app/models/rule.rb (has_many :translations, accepts_nested_attributes_for :translations) + rule_translation.rb
# (language, text ≤ 300, hint) – nur wenn die Instanz das kennt (reflect_on_association), sonst nur Deutsch;
# Pixelfed v0.15.2 app/Http/Controllers/AdminSettingsController.php (Regeln = JSON-Liste in ConfigCache „app.rules“, höchstens 30, je 5–1000
# Zeichen), app/Services/ConfigCacheService.php (put), app/Http/Controllers/Api/ApiV1Controller.php (Cache „api:v1:instance-data:rules“);
# Matrix-Spezifikation (createRoom, rooms/<id>/send, m.room.pinned_events), Synapse v1.167.1 (kein eigenes Regel-Konzept).
# Aufrufe (immer root, im Terminal oder vom Agent über den Auftrag „regeln“ – Block „gn-regeln-agent“ prüft dieselbe Liste):
#   ghostnode mastodon regeln          GhostSocials: Regeln (Rule) ersetzen – alte werden weich gelöscht (deleted_at), wie im Web-Admin
#   ghostnode pixelfed regeln          GhostPictures: app.rules setzen + Zwischenspeicher der Instanz-Regeln leeren
#   ghostnode darkroom regeln          🔞 GhostStrip: NUR 18+-Regeln (eigenes Ziel „darkroom“); bei Not-Aus des Darkrooms nichts
#   ghostnode matrix regeln sfw|18     GhostChat: sfw = eigener Regel-Raum (gnsystem, nur Lesen, Nachricht + angeheftet); 18 = Nachricht +
#                                      angeheftet NUR in den 🔞-Räumen aus „ghostnode matrix strip“ (Kennzeichen dev.ghostnode-labs.adult geprüft)
# Ablauf: tools/regeln.php export ZIEL (als Web-Benutzer) → hier streng geprüft (rz_py check: Form, Grenzen, 18+-Kennzeichen passt zum Ziel –
# nie 18+ an ein jugendfreies Ziel) → über stdin an rails runner / php / die Matrix-Schnittstelle (Regeltext nie in argv, Token nur in der Umgebung
# eines Kindprozesses von root) → Ergebnis an die Webseite (tools/regeln.php gemeldet ZIEL HASH ok|same|fehler).
RZ_TOOL=${RZ_TOOL:-tools/regeln.php}
RZ_MX_STATE=${RZ_MX_STATE:-${MX_HOME:-/var/lib/ghostnode-matrix/gn}/regeln.json}   # Regel-Raum + angeheftete Nachrichten (0600 root)
RZ_RES=''
RZ_PY='import json, re, sys
cmd, a = sys.argv[1], sys.argv[2:]
HEX = re.compile(r"[0-9a-f]{64}")
R18 = {"mastodon": False, "pixelfed": False, "matrix": False, "darkroom": True, "matrix18": True}
def s(x, lo, hi): return isinstance(x, str) and lo <= len(x) <= hi and not re.search(r"[\x00-\x08\x0b-\x1f\x7f]", x)
try:
    if cmd == "check":
        z = a[0]; j = json.load(sys.stdin)
        assert z in R18 and isinstance(j, dict) and j.get("v") == 1 and j.get("ziel") == z
        assert j.get("r18") is R18[z]   # 18+-Kennzeichen MUSS zum Ziel passen – nie 18+ an ein jugendfreies Ziel, nie SFW-Export ins 18+-Ziel verwechselt
        assert j.get("ok") is True and isinstance(j.get("hash"), str) and HEX.fullmatch(j["hash"])
        r = j.get("rules")
        if z == "mastodon":
            assert isinstance(r, list) and 1 <= len(r) <= 100
            out = []
            for x in r:
                assert isinstance(x, dict) and s(x.get("text"), 1, 300) and s(x.get("hint", ""), 0, 4000)
                y = {"text": x["text"], "hint": x.get("hint", "")}
                tr = x.get("translations", {})   # optional: nur en/fr/ja, je text 1–300 + hint (Mastodon RuleTranslation)
                assert isinstance(tr, dict) and set(tr) <= {"en", "fr", "ja"}
                for l, t in tr.items(): assert isinstance(t, dict) and set(t) <= {"text", "hint"} and s(t.get("text"), 1, 300) and s(t.get("hint", ""), 0, 4000)
                if tr: y["translations"] = {l: {"text": t["text"], "hint": t.get("hint", "")} for l, t in sorted(tr.items())}
                out.append(y)
            r = out
        elif z in ("pixelfed", "darkroom"):
            assert isinstance(r, list) and 1 <= len(r) <= 30 and all(s(x, 5, 1000) for x in r)
        else:
            assert isinstance(r, dict) and s(r.get("title"), 1, 80) and s(r.get("text"), 1, 60000) and s(r.get("html"), 1, 60000)
            assert len(r["text"].encode()) + len(r["html"].encode()) <= 62000
            r = {"title": r["title"], "text": r["text"], "html": r["html"]}
        stand = j.get("stand", "") if s(j.get("stand", ""), 0, 20) else ""
        print(json.dumps({"ziel": z, "r18": j["r18"], "hash": j["hash"], "stand": stand, "rules": r}, ensure_ascii=False))
    elif cmd == "get":   # JSON über stdin (nie argv – es enthält den Regeltext), Schlüssel als Argument
        v = json.load(sys.stdin).get(a[0]); print(v if isinstance(v, str) else json.dumps(v, ensure_ascii=False))
    else: sys.exit(2)
except (AssertionError, ValueError, KeyError, IndexError, TypeError):
    sys.exit(1)'
rz_py() { python3 -I -c "$RZ_PY" "$@"; }
rz_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/$RZ_TOOL" ]; }
rz_web() { ( cd /tmp && setsid -w runuser -u "$APP_USER" -- "$@" ) 200>&- 9>&-; }   # Werkzeug der Webseite als Web-Benutzer (stdin des Aufrufers)
rz_export() {   # rz_export ZIEL → geprüftes JSON auf stdout; Rückgabe 1 = nicht lesbar/ungültig/Grenzen verletzt
    local out
    rz_web_ok || return 1
    out=$(rz_web timeout 60 php "$WEB_DIR/$RZ_TOOL" export "$1" </dev/null 2>/dev/null) || return 1
    printf '%s' "$out" | rz_py check "$1"
}
rz_melden() {   # rz_melden ZIEL HASH ok|same|fehler [TEXT] – Stand an die Webseite (Text über stdin, nie argv); Fehler nur als Warnung
    [[ "${2:-}" =~ ^[0-9a-f]{64}$ ]] || return 0
    rz_web_ok || return 0
    printf '%s' "${4:-}" | rz_web timeout 60 php "$WEB_DIR/$RZ_TOOL" gemeldet "$1" "$2" "$3" >/dev/null 2>&1 || warn "Regeln: Rückmeldung an die Webseite fehlgeschlagen."
}
rz_res() { RZ_RES=$(printf '%s\n' "$1" | sed -n 's/^GNRZ=\([a-z0-9:-]*\)[[:space:]]*$/\1/p' | tail -1); RZ_RES=${RZ_RES:-fehler}; }
rz_finish() {   # rz_finish ZIEL HASH NAME – Ergebnis RZ_RES melden + ausgeben (Rückgabe 1 bei Fehler)
    case "$RZ_RES" in
        ok) rz_melden "$1" "$2" ok; ok "$3: Regeln übernommen" ;;
        same) rz_melden "$1" "$2" same; ok "$3: Regeln unverändert (schon aktuell)" ;;
        *) rz_melden "$1" "$2" fehler "$RZ_RES"; warn "$3: Regeln nicht übernommen ($RZ_RES)"; return 1 ;;
    esac
}
rz_noexport() {   # rz_noexport ZIEL NAME → Abbruch (Grund: Webseite nicht erreichbar, Grenzen verletzt oder ungültig)
    die "$2: Regeln der Webseite nicht lesbar oder ungültig (Grenzen? Zentrale → 📜 Regeln → Vorschau) – nichts geändert."
}

# ---- GhostSocials (Mastodon): Regeln über rails runner, Eingabe nur über stdin
RZ_MSTDN_RB='want = (JSON.parse($stdin.read.to_s) rescue nil)
abort "GNRZ=fehler:eingabe" unless want.is_a?(Hash) && want["r18"] == false && want["rules"].is_a?(Array) && !want["rules"].empty?
tr = !Rule.reflect_on_association(:translations).nil?
trh = tr && RuleTranslation.column_names.include?("hint")
rules = want["rules"].map do |r|
  t = r["translations"].is_a?(Hash) ? r["translations"] : {}
  t = t.select { |l, x| %w[en fr ja].include?(l) && x.is_a?(Hash) && !x["text"].to_s.strip.empty? }.map { |l, x| [l, x["text"].to_s.strip, trh ? x["hint"].to_s.strip : ""] }.sort
  { text: r["text"].to_s.strip, hint: r["hint"].to_s.strip, tr: tr ? t : [] }
end
abort "GNRZ=fehler:eingabe" if rules.any? { |r| r[:text].empty? || r[:text].length > 300 || r[:tr].any? { |x| x[1].length > 300 } }
hint = Rule.column_names.include?("hint")
scope = Rule.respond_to?(:kept) ? Rule.kept : Rule.where(deleted_at: nil)
cur = scope.order(:priority, :id).to_a
have = cur.map { |r| [r.text.to_s, hint ? r.hint.to_s : "", tr ? r.translations.map { |x| [x.language.to_s, x.text.to_s, trh ? x.hint.to_s : ""] }.sort : []] }
if have == rules.map { |r| [r[:text], hint ? r[:hint] : "", r[:tr]] }
  puts "GNRZ=same"
else
  ActiveRecord::Base.transaction do
    cur.each { |r| r.respond_to?(:discard) ? r.discard : r.update!(deleted_at: Time.now.utc) }
    rules.each_with_index do |r, i|
      a = { text: r[:text], priority: i }
      a[:hint] = r[:hint] if hint
      a[:translations_attributes] = r[:tr].map { |l, t, h| trh ? { language: l, text: t, hint: h } : { language: l, text: t } } if tr && !r[:tr].empty?
      Rule.create!(a)
    end
  end
  puts "GNRZ=ok"
end'
rz_mastodon() {
    mstdn_installed || die "GhostSocials (Mastodon) ist hier nicht eingerichtet."
    mstdn_load
    local exp h out
    exp=$(rz_export mastodon) || rz_noexport mastodon GhostSocials
    h=$(printf '%s' "$exp" | rz_py get hash)
    out=$(printf '%s' "$exp" | mstdn_rails_in web bin/rails runner "$RZ_MSTDN_RB" 2>>"$MSTDN_LOG") || true
    rz_res "$out"; rz_finish mastodon "$h" GhostSocials
}

# ---- GhostPictures / 🔞 GhostStrip (Pixelfed): app.rules im ConfigCache; läuft mit PXF_* (Darkroom über dr_run).
# Die verteilte Liste bleibt in $CONF_DIR/regeln-ZIEL.json (0600 root) – pxf_settings/dr_settings (install, update, einstellen, Darkroom-Wache)
# setzen dann app.rules NICHT mehr selbst über die Umgebung (das stünde in argv), sondern wieder über rz_pxf_put (stdin) aus dieser Datei.
# Endliste: GhostPictures = Regeln + Hinweis zur Registrierung (wenn nicht „aus“); Darkroom = Hinweis + Regeln + feste Schutzsätze DR_RULES_FIXED
# (bleiben immer; ohne Platz fällt nur der Hinweis weg). Mehr als 30 → Fehler, nichts gesetzt.
RZ_PXF_PHP='$in = json_decode((string)stream_get_contents(STDIN), true);
if (!is_array($in) || !is_array($in["rules"] ?? null)) { echo "GNRZ=fehler:eingabe\n"; return; }
$r = array_values($in["rules"]);
if (!$r || count($r) > 30) { echo "GNRZ=fehler:anzahl\n"; return; }
foreach ($r as $x) if (!is_string($x) || mb_strlen($x) < 5 || mb_strlen($x) > 1000) { echo "GNRZ=fehler:laenge\n"; return; }
$alt = \App\Services\ConfigCacheService::get("app.rules");
if (is_string($alt) && json_decode($alt, true) === $r) { echo "GNRZ=same\n"; return; }
\App\Services\ConfigCacheService::put("app.rules", json_encode($r, JSON_UNESCAPED_UNICODE));
foreach (["api:v1:instance-data:rules", "api:v1:instance-data-response-v1", "api:v2:instance-data-response-v2"] as $k) \Illuminate\Support\Facades\Cache::forget($k);
echo "GNRZ=ok\n";'
rz_pxf_file() { echo "$CONF_DIR/regeln-$1.json"; }
rz_pxf_ziel() { [ "${PXF_ID:-}" = darkroom ] && echo darkroom || echo pixelfed; }
rz_pxf_stored() {   # rz_pxf_stored ZIEL → gespeicherte Liste (JSON) auf stdout; Rückgabe 1 = keine/unsicher/ungültig (dann gelten die eingebauten Regeln)
    local f; f=$(rz_pxf_file "$1")
    [ -f "$f" ] && [ ! -L "$f" ] && [ "$(stat -c '%u' "$f" 2>/dev/null)" = "$(id -u)" ] || return 1
    case "$(stat -c '%a' "$f" 2>/dev/null)" in 600|400) ;; *) return 1 ;; esac
    python3 -I -c 'import json,re,sys
l = json.load(open(sys.argv[1], encoding="utf-8"))
assert isinstance(l, list) and 1 <= len(l) <= 30 and all(isinstance(x, str) and 5 <= len(x) <= 1000 and not re.search(r"[\x00-\x08\x0b-\x1f\x7f]", x) for x in l)
print(json.dumps(l, ensure_ascii=False))' "$f" 2>/dev/null
}
rz_pxf_list() {   # rz_pxf_list ZIEL → Endliste (JSON) aus der gespeicherten Liste + Hinweis zur Registrierung (+ Darkroom: feste Schutzsätze)
    local l note='' fixed='[]' r; l=$(rz_pxf_stored "$1") || return 1
    r=$(pxf_reg 2>/dev/null || echo aus)
    if [ "$1" = darkroom ]; then
        fixed=${DR_RULES_FIXED:-[]}
        case "$r" in pruefung) note=${DR_RULE_REG:-} ;; offen) note=${DR_RULE_REG_OFFEN:-} ;; esac
    else
        case "$r" in pruefung) note=${PXF_RULE_REG_PRUEFUNG:-} ;; offen) note=${PXF_RULE_REG_OFFEN:-} ;; esac
    fi
    printf '%s' "$l" | RZ_J_NOTE=$note RZ_J_FIXED=$fixed RZ_J_DR=$1 python3 -I -c 'import json,os,sys
e = os.environ   # Regelliste über stdin, Hinweis/Schutzsätze in der Umgebung – nie in argv (für alle in der Prozessliste lesbar)
l, note, fixed, dr = json.load(sys.stdin), e.get("RZ_J_NOTE", ""), json.loads(e.get("RZ_J_FIXED") or "[]"), e.get("RZ_J_DR") == "darkroom"
l = l + [x for x in fixed if x not in l]
if note and len(l) < 30: l = [note] + l if dr else l + [note]
if len(l) > 30: sys.exit(1)
print(json.dumps(l, ensure_ascii=False))'
}
rz_pxf_put() {   # rz_pxf_put JSON-LISTE → app.rules über stdin setzen → RZ_RES (ok|same|fehler:…)
    local out
    out=$(printf '{"rules":%s}' "$1" | pxf_php_boot_in "$RZ_PXF_PHP" 2>>"$PXF_LOG") || true
    rz_res "$out"
}
rz_pxf_reapply() {   # aus pxf_settings/dr_settings: gespeicherte Regeln erneut setzen (still; 0 = gesetzt/unverändert, 1 = keine Liste oder Fehler)
    local z l; z=$(rz_pxf_ziel); l=$(rz_pxf_list "$z") || return 1
    rz_pxf_put "$l"; case "$RZ_RES" in ok|same) return 0 ;; esac
    warn "$PXF_LABEL: Regeln der Regel-Zentrale nicht gesetzt ($RZ_RES)."; return 1
}
rz_pixelfed() {
    pxf_installed || die "$PXF_LABEL ist hier nicht eingerichtet."
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || die "$PXF_LABEL ist nicht vollständig eingerichtet – zuerst: ghostnode $PXF_CMD install"
    local ziel name=GhostPictures exp h f l
    ziel=$(rz_pxf_ziel)
    if [ "$ziel" = darkroom ]; then
        name='🔞 GhostStrip'
        [ ! -f "$PXF_HOME/panik-down" ] || die "🔞 Darkroom: Not-Aus ist an – keine Regeln verteilt."
    fi
    exp=$(rz_export "$ziel") || rz_noexport "$ziel" "$name"
    h=$(printf '%s' "$exp" | rz_py get hash)
    f=$(rz_pxf_file "$ziel"); install -d -m 0750 "$CONF_DIR"
    printf '%s' "$exp" | rz_py get rules | ( umask 077; cat > "$f.tmp" ) && chmod 600 "$f.tmp" && mv -f "$f.tmp" "$f" || { rm -f "$f.tmp"; RZ_RES=fehler:datei; rz_finish "$ziel" "$h" "$name"; return 1; }
    if ! l=$(rz_pxf_list "$ziel"); then RZ_RES=fehler:anzahl; rz_finish "$ziel" "$h" "$name"; return 1; fi
    rz_pxf_put "$l"; rz_finish "$ziel" "$h" "$name"
}

# ---- GhostChat (Matrix): sfw = eigener Regel-Raum; 18 = nur die 🔞-Räume von „ghostnode matrix strip“ (Kennzeichen + Ausschluss-Liste geprüft)
RZ_MX_PY='import json, sys, time, urllib.error, urllib.parse, urllib.request
def http(base, method, path, token=None, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method)
    if token: req.add_header("Authorization", "Bearer " + token)
    if data is not None: req.add_header("Content-Type", "application/json")
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=15) as r: return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try: j = json.loads(e.read().decode() or "{}")
        except Exception: j = {}
        return e.code, j
    except Exception: return 0, {}
q = lambda s: urllib.parse.quote(s, safe="")
inp = json.load(sys.stdin)
B, T, SN, BOT, TEIL, EXP = inp["base"], inp["token"], inp["sn"], inp["bot"], inp["teil"], inp["export"]
st = inp.get("state") if isinstance(inp.get("state"), dict) else {}
strip = inp.get("strip") if isinstance(inp.get("strip"), dict) else {}
excl = inp.get("exclude")   # Liste der 🔞-Raum-IDs (matrix-ausschluss.json) oder None (nicht lesbar)
FLAG = "dev.ghostnode-labs.adult"
H, R = EXP["hash"], EXP["rules"]
rep = {"ok": 0, "same": 0, "skip": 0, "fehler": []}
c = lambda m, p, b=None: http(B, m, p, T, b)
def err(m):
    if len(rep["fehler"]) < 10: rep["fehler"].append(m[:120])
def adult(rid):   # → True (Kennzeichen da), False (sicher keins), None (nicht lesbar)
    s, j = c("GET", "/_matrix/client/v3/rooms/%s/state/%s/" % (q(rid), q(FLAG)))
    if s == 200: return j.get("adult") is True
    return False if s == 404 else None
def post(rid, prev):
    body = {"msgtype": "m.text", "body": R["text"], "format": "org.matrix.custom.html", "formatted_body": R["html"]}
    s, j = c("PUT", "/_matrix/client/v3/rooms/%s/send/m.room.message/%s" % (q(rid), q("gnrz-%s-%d" % (H[:16], int(time.time() * 1000)))), body)
    ev = j.get("event_id") if s == 200 else None
    if not isinstance(ev, str): err("Nachricht nicht gesendet (%d)" % s); return None
    s, p = c("GET", "/_matrix/client/v3/rooms/%s/state/m.room.pinned_events/" % q(rid))
    pins = [x for x in (p.get("pinned") or []) if isinstance(x, str) and x != prev] if s == 200 else []
    s, _ = c("PUT", "/_matrix/client/v3/rooms/%s/state/m.room.pinned_events/" % q(rid), {"pinned": ([ev] + pins)[:20]})
    if s != 200: err("Anheften fehlgeschlagen (%d)" % s)
    return ev
if TEIL == "sfw":
    assert EXP["r18"] is False
    sec = st.get("sfw") if isinstance(st.get("sfw"), dict) else {}
    rid = sec.get("room") if isinstance(sec.get("room"), str) else ""
    if rid:
        s, cr = c("GET", "/_matrix/client/v3/rooms/%s/state/m.room.create/" % q(rid))
        if s != 200: rid = ""; sec = {}
    if rid and (adult(rid) is not False or (isinstance(excl, list) and rid in excl)):
        err("Regel-Raum trägt das 🔞-Kennzeichen – nichts gesendet"); rid = None
    if rid == "":
        s, j = c("POST", "/_matrix/client/v3/createRoom", {"name": "📜 Regeln", "topic": "Regeln von GhostNode – nur lesen", "preset": "public_chat", "visibility": "private",
            "room_version": "12", "creation_content": {"m.federate": False},
            "initial_state": [{"type": "m.room.history_visibility", "state_key": "", "content": {"history_visibility": "shared"}},
                              {"type": "m.room.guest_access", "state_key": "", "content": {"guest_access": "forbidden"}}],
            "power_level_content_override": {"events_default": 100, "invite": 100, "state_default": 100, "redact": 100}})
        rid = j.get("room_id") if s == 200 and isinstance(j.get("room_id"), str) else None
        if rid: c("PUT", "/_matrix/client/v3/directory/list/room/%s" % q(rid), {"visibility": "public"})   # Raumverzeichnis – darf scheitern (Einstellung „verzeichnis“)
        else: err("Regel-Raum nicht angelegt (%d)" % s)
        sec = {}
    if rid:
        if sec.get("hash") == H and isinstance(sec.get("event"), str): rep["same"] += 1
        else:
            ev = post(rid, sec.get("event"))
            if ev:
                rep["ok"] += 1; sec = {"room": rid, "event": ev, "hash": H}
                c("PUT", "/_matrix/client/v3/rooms/%s/state/m.room.topic/" % q(rid), {"topic": "Regeln von GhostNode – nur lesen · Stand " + str(EXP.get("stand", ""))[:20]})
        sec["room"] = rid
        st["sfw"] = sec
elif TEIL == "18":
    assert EXP["r18"] is True
    sec = st.get("r18") if isinstance(st.get("r18"), dict) else {}
    have = sec.get("rooms") if isinstance(sec.get("rooms"), dict) else {}
    rooms = [r["id"] for r in strip.get("rooms", []) if isinstance(r, dict) and isinstance(r.get("id"), str) and r["id"].startswith("!")]
    blocked = set(x for x in strip.get("blocked", []) if isinstance(x, str))
    if not isinstance(excl, list): err("Ausschluss-Liste nicht lesbar – keine 🔞-Räume beschickt (fail closed)"); rooms = []
    if not rooms and not rep["fehler"]: err("keine 🔞-Räume (ghostnode matrix strip einrichten)")
    for rid in rooms:
        if rid in blocked or rid not in excl: rep["skip"] += 1; continue
        if adult(rid) is not True: rep["skip"] += 1; err("Raum ohne 🔞-Kennzeichen übersprungen"); continue
        old = have.get(rid) if isinstance(have.get(rid), dict) else {}
        if old.get("hash") == H and isinstance(old.get("event"), str): rep["same"] += 1; continue
        ev = post(rid, old.get("event"))
        if ev: rep["ok"] += 1; have[rid] = {"event": ev, "hash": H}
    st["r18"] = {"rooms": {k: v for k, v in have.items() if k in rooms}}
print("GNRZMX=" + json.dumps({"state": st, "report": rep}, ensure_ascii=False))'
rz_matrix() {   # rz_matrix sfw|18
    local teil=${1:-} ziel exp h st strip excl out res
    case "$teil" in sfw) ziel=matrix ;; 18) ziel=matrix18 ;; *) die "Aufruf: ghostnode matrix regeln sfw|18" ;; esac
    mx_installed || die "GhostChat ist hier nicht eingerichtet."
    mx_load; mx_log_init
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || die "GhostChat: kein System-Admin (ghostnode matrix install)."
    if [ "$teil" = 18 ] && { mx_notaus || [ -f "$MX_HOME/strip-lock" ] || [ -f "$MX_DR_PANIK" ]; }; then die "🔞 Not-Aus/Sperre ist an – keine 18+-Regeln in GhostChat."; fi
    exp=$(rz_export "$ziel") || rz_noexport "$ziel" GhostChat
    h=$(printf '%s' "$exp" | rz_py get hash)
    install -d -m 0700 "$(dirname "$RZ_MX_STATE")"
    st=$(cat "$RZ_MX_STATE" 2>/dev/null) || st='{}'
    strip=$(cat "$MX_STRIP" 2>/dev/null) || strip='{}'
    excl=$(python3 -I -c 'import json,os,sys; f=sys.argv[1]
try:
    assert not os.path.islink(f); j=json.load(open(f)); assert j.get("v")==1 and isinstance(j.get("rooms"),list); print(json.dumps([x for x in j["rooms"] if isinstance(x,str)]))
except Exception: print("null")' "$MX_EXCLUDE" 2>/dev/null) || excl=null
    out=$(printf '%s' "$exp" | MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_SN=$MX_SERVER_NAME MX_J_BOT="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" MX_J_TEIL=$teil \
        MX_J_ST=$st MX_J_STRIP=$strip MX_J_EX=$excl python3 -I -c 'import json,os,sys
e=os.environ
def lj(k, d):
    try: v=json.loads(e[k]); return v
    except Exception: return d
print(json.dumps({"base": e["MX_J_B"], "token": e["MX_J_T"], "sn": e["MX_J_SN"], "bot": e["MX_J_BOT"], "teil": e["MX_J_TEIL"], "export": json.load(sys.stdin),
    "state": lj("MX_J_ST", {}), "strip": lj("MX_J_STRIP", {}), "exclude": lj("MX_J_EX", None)}))' | python3 -I -c "$RZ_MX_PY" 2>>"$MX_LOG") || true
    res=$(sed -n 's/^GNRZMX=//p' <<<"$out" | tail -1)
    if [ -z "$res" ]; then RZ_RES=fehler:matrix; rz_finish "$ziel" "$h" GhostChat; return 1; fi
    MX_J_R=$res python3 -I -c 'import json,os; print(json.dumps(json.loads(os.environ["MX_J_R"])["state"], ensure_ascii=False))' \
        | ( umask 077; cat > "$RZ_MX_STATE.tmp" ) && chmod 600 "$RZ_MX_STATE.tmp" && mv -f "$RZ_MX_STATE.tmp" "$RZ_MX_STATE" || warn "GhostChat-Regeln: Stand nicht gespeichert ($RZ_MX_STATE)."
    RZ_RES=$(MX_J_R=$res python3 -I -c 'import json,os; r=json.loads(os.environ["MX_J_R"])["report"]
print("fehler:" + str(len(r["fehler"])) if r["fehler"] else ("ok" if r["ok"] else "same"))' 2>/dev/null) || RZ_RES=fehler:matrix
    MX_J_R=$res python3 -I -c 'import json,os; r=json.loads(os.environ["MX_J_R"])["report"]
print("  💬 %d gesendet + angeheftet · %d schon aktuell · %d übersprungen" % (r["ok"], r["same"], r["skip"]))
for f in r["fehler"]: print("  ⚠ " + f)' 2>/dev/null || true
    rz_finish "$ziel" "$h" "GhostChat$([ "$teil" = 18 ] && echo ' (🔞-Räume)')"
}

rz_cmd() {   # rz_cmd DIENST [sfw|18] – aus cmd_mastodon/cmd_pixelfed/cmd_darkroom (dr_run)/cmd_matrix
    case "${1:-}" in
        mastodon) rz_mastodon ;;
        pixelfed) rz_pixelfed ;;
        darkroom) [ "${PXF_ID:-}" = darkroom ] || die "Darkroom nur über dr_run."; rz_pixelfed ;;
        matrix) rz_matrix "${2:-}" ;;
        *) die "Unbekannter Dienst." ;;
    esac
}
# <<< gn-regeln
