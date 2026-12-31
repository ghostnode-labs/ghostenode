# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-matrixank: geladen von server/ghostnode-root.sh direkt nach 72-matrixbruecke.sh (braucht die mx_*-Funktionen aus 71-matrix.sh).

# >>> gn-matrixank (📣 GhostChat-Ankündigungs-Bot: Auftrags-Ablage der Webseite → Mitteilung als Systemkonto – Tests: tools/tests/matrixank_root_test.sh)
# Eigene Umsetzung. Gelesen (nichts übernommen): Matrix Client-Server-API v1.x „PUT /rooms/{roomId}/send/{eventType}/{txnId}“ (Transaktions-ID macht
# das Senden idempotent), m.notice + format org.matrix.custom.html; Synapse docs/admin_api/rooms.md (state, block), user.md (joined_rooms).
#   Wer sendet   NUR dieses Modul, als Systemkonto gnsystem (Token MX_ADMIN_TOKEN, root-lesbar, nie argv/Protokoll). Die Webseite hat das Token nie.
#   Auftrag      JSON-Datei in $MXANK_SPOOL (root:Web-Benutzer 0770, von der Webseite geschrieben, hier STRENG neu geprüft): Schema v1, feste Schlüssel,
#                Raum-ID gültig UND unter den erlaubten Räumen (live gelesen), Text ohne Steuerzeichen/18+-Merkmale, HTML nur <b> <br> <a href="https://…">.
#   Räume        nur Räume, die gnsystem kennt, nie die 🔞-Ausschluss-Liste $MX_EXCLUDE / Zustand dev.ghostnode-labs.adult / Eltern-Space der Liste,
#                nie Spaces, nie verschlüsselte Räume, nie gesperrte, nie Räume mit Brücke (dev.ghostnode-labs.bridge – Text ginge nach außen), Name ohne
#                18+-Merkmale. Ausschluss-Liste vorhanden, aber ungültig → nichts (fail closed). Liste der wählbaren Räume → $MXANK_ROOMS (0640 root:Web).
#   Not-Aus      der Webseite (Marke $MX_HOME/panik-down) oder Wartung (safety.json) → nichts gesendet, Aufträge bleiben liegen (höchstens 24 h, danach verworfen).
#   Bilder       GhostMedia → GhostChat: Auftrag + Bilddateien in $MXANK_MEDIEN (inc/modules/medien_webhook_chat.php), hier neu geprüft, gleiche
#                Raum-Regeln; Upload auf den eigenen Homeserver, m.image als Systemkonto, Ergebnis je Bild als .res. Je Lauf höchstens 5 Aufträge.
#   Grenzen      je Lauf höchstens 10 Mitteilungen, Aufträge älter als 24 h oder ungültig werden gelöscht, Fehler beim Senden (Synapse nicht erreichbar)
#                lassen den Auftrag für den nächsten Lauf liegen. Nie Absturz der Timer: Fehler → Protokoll $MX_LOG.
MXANK_SPOOL=${MXANK_SPOOL:-/var/lib/ghostnode/chatann-spool}
MXANK_ROOMS=${MXANK_ROOMS:-/var/lib/ghostnode/matrix-raeume.json}
MXANK_MEDIEN=${MXANK_MEDIEN:-/var/lib/ghostnode/medien-spool}   # 📤 Bilder aus GhostMedia (root:Web-Benutzer 0770)
MXANK_LOCKF=${MXANK_LOCKF:-/run/ghostnode-matrix-ank.lock}
MXANK_PY='import html as H, json, os, re, stat, sys, time, unicodedata, urllib.error, urllib.parse, urllib.request
inp = json.load(sys.stdin)
base, token, bot = inp["base"], inp["token"], inp["bot"]
q = lambda s: urllib.parse.quote(s, safe="")
RID = re.compile(r"!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?)")
def http(method, path, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method)
    req.add_header("Authorization", "Bearer " + token)
    if data is not None: req.add_header("Content-Type", "application/json")
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=30) as r: return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try: j = json.loads(e.read().decode() or "{}")
        except Exception: j = {}
        return e.code, j
    except Exception:
        return 0, {}
def normal(text):
    if not isinstance(text, str) or not text.strip() or not text.isprintable(): return False
    folded = unicodedata.normalize("NFKD", text).casefold()
    key = "".join(c for c in folded if c.isalnum() or c in "+🔞➕")
    return not re.search(r"🔞|18[+➕]|[+➕]18|18plus|plus18|ab18|ue?(ber)?18|18only|only18|18jahre|18and(over|up)|fsk18|usk18|nsfw|nsfl|adult|erwachsene|ghoststrip|darkroom|xxx|porn|erotik|sexchat|sexuell", key)
BODY_ADULT = re.compile(r"🔞|\b18\s*\+|nsfw|nsfl|porn|hentai|erotik|\bxxx\b|ghoststrip|darkroom|sexuell|\*\*\*", re.I)
excluded = set()
ex, strip = inp["exclude"], inp["strip"]
if os.path.lexists(ex) or os.path.lexists(strip):
    try:
        if os.path.islink(ex) or not os.path.isfile(ex): raise ValueError
        doc = json.load(open(ex))
        if doc.get("v") != 1 or not isinstance(doc.get("rooms"), list) or not all(isinstance(x, str) and RID.fullmatch(x) for x in doc["rooms"]): raise ValueError
        excluded = set(doc["rooms"])
    except Exception:
        print("GNANKFEHLER=Ausschlussliste fehlt oder ist ungueltig - nichts gesendet"); sys.exit(0)
def room_name(rid):
    # → Raumname, wenn der Raum Ankündigungen bekommen darf, sonst None
    if not isinstance(rid, str) or not RID.fullmatch(rid) or rid in excluded or token in rid: return None
    path = "/_synapse/admin/v1/rooms/" + q(rid)
    st, j = http("GET", path + "/state")
    if st != 200 or not isinstance(j.get("state"), list): return None
    ev = {}
    for e in j["state"]:
        if not isinstance(e, dict): return None
        t = e.get("type")
        if t in ("dev.ghostnode-labs.adult", "m.room.encryption", "dev.ghostnode-labs.bridge", "m.bridge", "uk.half-shot.bridge"): return None   # auch fremde Brücken (MSC2346)
        if t == "m.space.parent" and e.get("state_key") in excluded: return None
        if e.get("state_key") == "": ev[t] = e
    c = ev.get("m.room.create")
    if not c or "type" in c.get("content", {}): return None
    name = ev.get("m.room.name", {}).get("content", {}).get("name", "")
    topic = ev.get("m.room.topic", {}).get("content", {}).get("topic", "")
    if not normal(name) or (topic and not normal(topic)) or len(name) > 60 or token in name: return None
    st, b = http("GET", path + "/block")
    if st != 200 or b.get("block") is not False: return None
    return name
out = {"gesendet": 0, "verworfen": 0, "offen": 0}
if inp.get("raeume"):
    st, j = http("GET", "/_synapse/admin/v1/users/%s/joined_rooms" % q(bot))
    if st != 200 or not isinstance(j.get("joined_rooms"), list): print("GNANKFEHLER=Raumliste nicht lesbar"); sys.exit(0)
    rooms = []
    for rid in j["joined_rooms"][:300]:
        n = room_name(rid)
        if n: rooms.append({"id": rid, "name": n})
    print("GNANKRAUM=" + json.dumps({"v": 1, "zeit": int(time.time()), "raeume": rooms}, ensure_ascii=False))
spool = inp["spool"]
HTML_OK = re.compile(r"</?(?:b|br)>|<a href=\"https://[A-Za-z0-9._~:/?#@!$&()*+,;=%-]{1,300}\">|</a>")
KEYS = {"v", "id", "room", "kind", "body", "html", "at"}
cache = {}
sent = 0
try: names = sorted(n for n in os.listdir(spool) if re.fullmatch(r"[0-9]{14}-[0-9a-f]{24}\.json", n))[:200]   # je Lauf höchstens 200 Dateien ansehen (Flut der Ablage bremst root nicht)
except OSError: names = []
for n in names:
    p = os.path.join(spool, n)
    def drop(why):
        out["verworfen"] += 1
        print("GNANKLOG=verworfen %s: %s" % (n, why))
        try: os.unlink(p)
        except OSError: pass
    try:
        fd = os.open(p, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        try:
            s = os.fstat(fd)
            if not stat.S_ISREG(s.st_mode) or s.st_size > 16384: os.close(fd); drop("keine normale Datei oder zu gross"); continue
            raw = os.read(fd, 16385)
        finally:
            try: os.close(fd)
            except OSError: pass
        d = json.loads(raw.decode("utf-8"))
    except Exception:
        drop("nicht lesbar"); continue
    if not isinstance(d, dict) or set(d) != KEYS or type(d["v"]) is not int or d["v"] != 1 or not isinstance(d["id"], str) or not re.fullmatch(r"[0-9a-f]{24}", d["id"]) or not n.endswith(d["id"] + ".json") \
       or type(d["at"]) is not int or d["kind"] not in ("release", "event", "poster", "status", "test") or not all(isinstance(d[k], str) for k in ("room", "body", "html")):
        drop("ungueltiges Schema"); continue
    if time.time() - d["at"] > 86400: drop("aelter als 24 h"); continue
    body, html = d["body"], d["html"]
    if not 0 < len(body) <= 1500 or re.search(r"[\x00-\x09\x0b-\x1f\x7f]", body) or BODY_ADULT.search(body) or token in body \
       or not 0 < len(html) <= 6000 or "<" in HTML_OK.sub("", html) or ">" in HTML_OK.sub("", html) or BODY_ADULT.search(html) \
       or BODY_ADULT.search(H.unescape(html)) or BODY_ADULT.search(urllib.parse.unquote(H.unescape(html))) or token in H.unescape(html):   # Entities/%-Kodierung umgehen die Prüfung nicht
        drop("Text nicht erlaubt"); continue
    if not inp["senden"] or sent >= 10: out["offen"] += 1; continue
    rid = d["room"]
    if rid not in cache: cache[rid] = room_name(rid)
    if cache[rid] is None: drop("Raum nicht erlaubt"); continue
    st, r = http("PUT", "/_matrix/client/v3/rooms/%s/send/m.room.message/gnank%s" % (q(rid), d["id"]),
                 {"msgtype": "m.notice", "body": body, "format": "org.matrix.custom.html", "formatted_body": html})
    if st == 200 and isinstance(r.get("event_id"), str):
        sent += 1; out["gesendet"] += 1
        try: os.unlink(p)
        except OSError: pass
    elif st in (400, 403, 404): drop("Synapse lehnt ab (HTTP %d)" % st)
    else: out["offen"] += 1; print("GNANKLOG=Senden fehlgeschlagen (HTTP %d) - spaeter erneut" % st)
# 📤 GhostMedia → GhostChat (inc/modules/medien_webhook_chat.php): Bilder als echte Datei. Gleiche Raum-Regeln wie oben (room_name): nie 🔞,
# nie verschlüsselt, nie mit Brücke. Ergebnis je Bild: ok · nicht (sicher nicht gesendet) · fehler (endgültig) · unklar (nie wiederholen).
med = inp.get("medien") or ""
MAGIC = {"image/jpeg": lambda d: d[:3] == b"\xff\xd8\xff", "image/png": lambda d: d[:8] == b"\x89PNG\r\n\x1a\n", "image/gif": lambda d: d[:6] in (b"GIF87a", b"GIF89a"),
         "image/webp": lambda d: d[:4] == b"RIFF" and d[8:12] == b"WEBP", "image/avif": lambda d: d[4:12] in (b"ftypavif", b"ftypavis")}
def lesen(path, max_bytes):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        s = os.fstat(fd)
        if not stat.S_ISREG(s.st_mode) or s.st_size > max_bytes: raise ValueError
        with os.fdopen(fd, "rb", closefd=False) as f: return f.read(max_bytes + 1)
    finally:
        os.close(fd)
def hochladen(data, mime, name):
    req = urllib.request.Request(base + "/_matrix/media/v3/upload?filename=" + q(name), data=data, method="POST")
    req.add_header("Authorization", "Bearer " + token); req.add_header("Content-Type", mime)
    op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with op.open(req, timeout=60) as r: return r.status, json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e: return e.code, {}
    except Exception: return 0, {}
def senden_stand(st, r):
    if st == 200 and isinstance(r.get("event_id"), str): return "ok"
    if st == 429: return "nicht"
    if st in (400, 403, 404, 413): return "fehler"
    return "unklar"
def medien_auftrag(d, jid):
    n = len(d["bilder"])
    if d["bis"] < time.time(): return ["fehler"] * n
    text = d["text"]
    if len(text) > 2000 or re.search(r"[\x00-\x09\x0b-\x1f\x7f]", text) or BODY_ADULT.search(text) or BODY_ADULT.search(urllib.parse.unquote(text)) or token in text: return ["fehler"] * n
    rid = d["raum"]
    if rid not in cache: cache[rid] = room_name(rid)
    if cache[rid] is None: return ["fehler"] * n
    base_path = "/_matrix/client/v3/rooms/%s/send/m.room.message/" % q(rid)
    if text:
        st, r = http("PUT", base_path + "gnmt" + jid, {"msgtype": "m.notice", "body": text})
        e = senden_stand(st, r)
        if e != "ok": return [e] * n
    res, halt = [], False
    for i, b in enumerate(d["bilder"]):
        if halt: res.append("nicht"); continue
        try:
            if b["datei"] != "%s-%d.bin" % (jid, i) or b["typ"] not in MAGIC or not re.fullmatch(r"[A-Za-z0-9_.-]{1,80}", b["name"]): raise ValueError
            data = lesen(os.path.join(med, b["datei"]), 10485760)
            if len(data) != b["groesse"] or not MAGIC[b["typ"]](data): raise ValueError
            info = {"mimetype": b["typ"], "size": len(data)}
            if type(b["w"]) is int and type(b["h"]) is int and b["w"] > 0 and b["h"] > 0: info["w"], info["h"] = b["w"], b["h"]
        except Exception:
            res.append("fehler"); continue
        st, r = hochladen(data, b["typ"], b["name"])
        mxc = r.get("content_uri") if st == 200 else None
        if not (isinstance(mxc, str) and mxc.startswith("mxc://")):   # ohne Nachricht ist nichts zu sehen: gefahrlos wiederholbar
            res.append("fehler" if st in (400, 403, 413) else "nicht"); halt = st == 429; continue
        st, r = http("PUT", base_path + "gnm%s%d" % (jid, i), {"msgtype": "m.image", "body": b["name"], "url": mxc, "info": info})
        e = senden_stand(st, r)
        res.append(e); halt = e in ("nicht", "unklar")
    return res
if med and os.path.isdir(med) and not os.path.islink(med):
    try: jobs = sorted(n for n in os.listdir(med) if re.fullmatch(r"[0-9]{14}-[0-9a-f]{24}\.json", n))[:200]
    except OSError: jobs = []
    done = 0
    for n in jobs:
        if not inp["senden"] or done >= 5: break
        jid, stem = n[15:39], os.path.join(med, n[:-5])
        try: os.rename(stem + ".json", stem + ".work")   # ab hier kann die Webseite den Auftrag nicht mehr zurücknehmen
        except OSError: continue
        done += 1
        count = 1
        try:
            d = json.loads(lesen(stem + ".work", 65536).decode("utf-8"))
            if not isinstance(d, dict) or set(d) != {"v", "id", "raum", "text", "bilder", "bis"} or d["v"] != 1 or d["id"] != jid or type(d["bis"]) is not int \
               or not isinstance(d["raum"], str) or not isinstance(d["text"], str) or not isinstance(d["bilder"], list) or len(d["bilder"]) > 10 or not all(isinstance(b, dict) and set(b) == {"datei", "typ", "name", "groesse", "w", "h"} for b in d["bilder"]):
                raise ValueError
            count = len(d["bilder"])
        except Exception:
            d = None
        try: res = medien_auftrag(d, jid) if d else ["fehler"] * count
        except Exception: res = ["unklar"] * count
        print("GNANKLOG=Medien %s: %s" % (jid, ",".join(res)))
        try:
            tmp = os.path.join(med, "." + jid + ".part")
            fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640)
            try:
                try: os.fchown(fd, -1, os.stat(med).st_gid)
                except OSError: pass
                os.fchmod(fd, 0o640)
                os.write(fd, json.dumps({"v": 1, "bilder": res}).encode())
            finally: os.close(fd)
            os.rename(tmp, stem + ".res")
        except OSError:
            print("GNANKLOG=Medien %s: Ergebnis nicht schreibbar" % jid)
        for p in [stem + ".work"] + [os.path.join(med, "%s-%d.bin" % (jid, i)) for i in range(10)]:
            try: os.unlink(p)
            except OSError: pass
print("GNANK=" + json.dumps(out))'

mxank_write_rooms() {   # mxank_write_rooms < JSON – atomar, 0640 root:Web-Benutzer
    install -d -m 0750 -o root -g "${APP_USER:-root}" "$(dirname "$MXANK_ROOMS")" 2>/dev/null || true
    local tmp; tmp=$(mktemp "$(dirname "$MXANK_ROOMS")/.raeume.XXXXXX") || return 1
    cat > "$tmp" && chmod 640 "$tmp" && { chown root:"${APP_USER:-root}" "$tmp" 2>/dev/null || true; } && mv -f "$tmp" "$MXANK_ROOMS" || { rm -f "$tmp"; return 1; }
}
mxank_wartung() {   # Wartung der Webseite an? (safety.json des Agents, höchstens 30 min alt) – sonst nein (Not-Aus prüft mx_notaus)
    [ -r "${MX_SAFETY:-/var/lib/ghostnode/safety.json}" ] || return 1
    python3 -I -c 'import json, sys, time
j = json.load(open(sys.argv[1]))
sys.exit(0 if j.get("wartung") is True and time.time() - int(j.get("time", 0)) < 1800 else 1)' "${MX_SAFETY:-/var/lib/ghostnode/safety.json}" 2>/dev/null
}
mxank_spool_dir() {
    local d
    for d in "$MXANK_SPOOL" "$MXANK_MEDIEN"; do install -d -m 0770 -o root -g "${APP_USER:-root}" "$d" 2>/dev/null || install -d -m 0770 "$d"; done
}
mxank_run() {   # mxank_run [liste] → Aufträge senden; Raumliste höchstens alle 4 Minuten (oder mit „liste“) neu
    mx_installed || return 0
    mx_load
    [ -n "$(mx_env_get MX_ADMIN_TOKEN)" ] || return 0
    mxank_spool_dir
    local post=1 list=0 age out line r
    mx_notaus && post=0
    mxank_wartung && post=0   # Wartung der Webseite (Stand des Agents) hält auch bereits abgelegte Aufträge an
    age=$(( $(date +%s) - $(stat -c %Y "$MXANK_ROOMS" 2>/dev/null || echo 0) ))
    { [ "${1:-}" = liste ] || [ "$age" -gt 240 ] || [ "$age" -lt 0 ]; } && list=1
    [ "$post" = 1 ] || list=0   # Not-Aus: keine Anfragen an Synapse außer dem Aufräumen
    out=$(MX_J_B=$(mx_base) MX_J_T=$(mx_env_get MX_ADMIN_TOKEN) MX_J_K="${MX_BOT_ID:-@$MX_BOT:$MX_SERVER_NAME}" MX_J_E=$MX_EXCLUDE MX_J_S=$MX_STRIP MX_J_P=$MXANK_SPOOL MX_J_M=$MXANK_MEDIEN MX_J_N=$post MX_J_R=$list \
        python3 -I -c 'import json,os; e=os.environ; print(json.dumps({"base": e["MX_J_B"], "token": e["MX_J_T"], "bot": e["MX_J_K"], "exclude": e["MX_J_E"], "strip": e["MX_J_S"], "spool": e["MX_J_P"], "medien": e["MX_J_M"], "senden": e["MX_J_N"]=="1", "raeume": e["MX_J_R"]=="1"}))' \
        | python3 -I -c "$MXANK_PY" 2>>"$MX_LOG") || { warn "GhostChat-Ankündigungen: Lauf fehlgeschlagen (Protokoll: $MX_LOG)."; return 1; }
    r=$(sed -n 's/^GNANKRAUM=//p' <<<"$out" | tail -1)
    [ -z "$r" ] || printf '%s\n' "$r" | mxank_write_rooms || warn "GhostChat-Ankündigungen: Raumliste nicht geschrieben."
    while IFS= read -r line; do
        case "$line" in
            GNANKFEHLER=*) warn "GhostChat-Ankündigungen: ${line#GNANKFEHLER=}" ;;
            GNANKLOG=*) printf '%s %s\n' "$(date '+%F %T')" "ank: ${line#GNANKLOG=}" >> "$MX_LOG" 2>/dev/null || true ;;
            GNANK=*) [ "${MXANK_LAUT:-0}" = 1 ] && echo "  Ankündigungen: ${line#GNANK=}" ;;
        esac
    done <<<"$out"
    return 0
}
mxank_units() {   # Timer jede Minute (von mx_units aufgerufen)
    mxank_spool_dir
    [ "${HAS_SYSTEMD:-1}" = 1 ] || return 0
    mx_timer_texts ank 1min
    systemctl daemon-reload; systemctl enable ghostnode-matrix-ank.timer >/dev/null 2>&1 || true; systemctl start ghostnode-matrix-ank.timer >/dev/null 2>&1 || true
}
mxank_entfernen() {   # von „ghostnode matrix remove“ aufgerufen
    [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl disable --now ghostnode-matrix-ank.timer >/dev/null 2>&1 || true; }
    rm -f "$MX_UNIT_DIR"/ghostnode-matrix-ank.{service,timer} "$MXANK_ROOMS" 2>/dev/null || true
}
mxank_cmd() {   # ghostnode matrix ank [auto|lauf|liste|status]
    local sub=${ARGS[1]:-status} n
    case "$sub" in
        auto) ( flock -n 9 || exit 0; mxank_run ) 9>"$MXANK_LOCKF" || true ;;
        lauf|liste) mx_installed || die "GhostChat ist nicht eingerichtet."; ( flock -w 60 9 || die "Sperre belegt."; MXANK_LAUT=1 mxank_run "$([ "$sub" = liste ] && echo liste)" ) 9>"$MXANK_LOCKF" ;;
        status) mx_installed || { echo "💬 GhostChat ist nicht eingerichtet."; return 0; }
            n=$(find "$MXANK_SPOOL" -maxdepth 1 -name '*.json' 2>/dev/null | wc -l)
            echo "📣 Ankündigungen: offene Aufträge $n · Ablage $MXANK_SPOOL · Raumliste $MXANK_ROOMS ($([ -f "$MXANK_ROOMS" ] && echo vorhanden || echo fehlt))"
            printf '  %-32s %s\n' ghostnode-matrix-ank.timer "$(is_active ghostnode-matrix-ank.timer && echo läuft || echo aus)"
            echo "  Not-Aus: $([ -f "$MX_HOME/panik-down" ] && echo 'an – es wird nichts gesendet' || echo aus)" ;;
        *) die "Aufruf: ghostnode matrix ank [status|lauf|liste] – 📣 Ankündigungen der Webseite in einen GhostChat-Raum (Einstellung: Zentrale → GhostChat → Ankündigungen)" ;;
    esac
}
# <<< gn-matrixank
