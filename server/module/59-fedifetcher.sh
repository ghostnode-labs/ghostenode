# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-fedifetcher: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# FediFetcher (optional, nur mit Mastodon – „ghostnode mastodon fetcher an [@konto …]“): fremdes Programm von Michael Thomas,
# github.com/nanos/FediFetcher, Lizenz MIT (LICENSE.md: „Copyright (c) Michael Thomas (nanos@thms.uk)“). Fest mit Tag UND vollem Commit
# (Stand 2026-12-07: neueste Veröffentlichung v8.2.5 vom 2026-12-01; der Tag ist ein „lightweight tag“, zeigt direkt auf den Commit).
# Die Python-Abhängigkeiten stehen mit SHA-256 je Datei in server/fedifetcher/requirements-<version>.txt (pip --require-hashes,
# nur fertige Wheels); die Datei selbst ist hier mit SHA-256 festgelegt. Neue Version: Commit aus
# „git ls-remote https://github.com/nanos/FediFetcher refs/tags/<tag> refs/tags/<tag>^{}“ (bei annotierten Tags gilt die ^{}-Zeile),
# requirements.txt des Commits lesen, neue Datei requirements-<tag>.txt mit allen Hashes erzeugen (PyPI-Angaben, mit
# „pip download --require-hashes“ nachprüfen), dann FF_VERSION/FF_COMMIT/FF_REQ_SHA256 ändern und „ghostnode update“.
# Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation. In „ghostnode versionen“ ist FediFetcher (noch) nicht
# eingetragen: ein Versionswechsel braucht jedes Mal neue Hashes der Abhängigkeiten – das bleibt Handarbeit.
FF_VERSION=v8.2.5
FF_COMMIT=0ffc9879b32c499fa43c34938541e16dd631bf97
FF_REQ_SHA256=0bea1e1d9987a96a1f4ec7acbaad5572f5b0d15e8ed1d1abb80e41fc84360e1c

# >>> gn-fedifetcher (Bot „FediFetcher“ für die eigene Mastodon-Instanz – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/fedifetcher_root_test.sh)
# Eigene Umsetzung (Einbindung). Gelesen, nichts übernommen: README.md, find_posts.py, fedifetcher/config.py (Optionen, -c JSON, Umgebung
# FF_*), fedifetcher/run.py, fedifetcher/api/mastodon.py (Rechte, gekürzte Token-Anzeige) des Commits oben; Mastodon v4.7.x
# app/controllers/settings/applications_controller.rb, app/models/user.rb (token_for_app), config/initializers/doorkeeper.rb (Rechte,
# keine Ablaufzeit, keine Hashes der Tokens), app/lib/access_token_extension.rb (revoke).
# Was es tut: holt fehlende Antworten auf Beiträge der Startseite und neueste Beiträge von gefolgten/folgenden Konten, Folge-Anfragen und
# Konten aus Benachrichtigungen in die eigene Instanz – nur über die Mastodon-API (Suche/Auflösen) mit einem Zugang, der NUR LESEN darf.
#   Konten     nur lokale, nicht gesperrte, aktive Konten, keine Bots; Vorgabe ohne @konto: das Konto der Besitzerin (über die
#              GhostNode-Anmeldung verknüpft, Rolle „Owner“ aus dem Rollen-Abgleich) – sonst muss @konto angegeben werden
#   Zugang     eine Doorkeeper-App „GhostNode Fetcher“ (einmal, ID in fedifetcher.conf) + je Konto ein Token mit genau
#              read:search read:statuses read:accounts read:follows read:lists read:notifications (kein admin:, kein write:)
#   Geheimnis  das Token steht NUR in $FF_CONF_DIR/<konto>.json (0600 root, Ordner 0700); der Dienst bekommt die Datei über
#              systemd „LoadCredential=“ (nur für ihn lesbar, nie in argv/Umgebung); Ausgaben werden geschwärzt
#   Betrieb    eigener Systembenutzer gn-fetcher (ohne Anmeldung/Home), Timer alle 15 Minuten (± 5 min zufällig) je Konto,
#              gehärtete Unit (ProtectSystem=strict, nur der eigene Zustand beschreibbar), Code root-eigen und nur lesbar
#   Not-Aus    vor jedem Lauf (ExecCondition, als root): Not-Aus oder Wartung der Webseite → Lauf übersprungen (fail closed: Zustand
#              der Webseite unklar → auch übersprungen)
#   Zustand    /var/lib/ghostnode-fedifetcher/<konto> (0700 gn-fetcher) – bewusst NICHT unter /var/lib/ghostnode: der Ordner ist
#              0750 root:<Web-Benutzer> und schützt dort andere Dateien; gn-fetcher käme nicht hinein
#   Daneben    der eigene Backfill des GhostNode-Mastodon-Forks (Admin → Entdecken, „ghostnode_backfill_enabled“) holt beim Folgen und
#              Profilaufruf die Outbox; beide ergänzen sich – Mastodon legt einen Beitrag nie doppelt an.
FF_BASE=${FF_BASE:-/opt/ghostnode/fedifetcher}
FF_STATE_BASE=${FF_STATE_BASE:-/var/lib/ghostnode-fedifetcher}
FF_CONF=$CONF_DIR/fedifetcher.conf
FF_CONF_DIR=$CONF_DIR/fedifetcher
FF_UNIT_DIR=${FF_UNIT_DIR:-/etc/systemd/system}
FF_DARF=${FF_DARF:-/usr/local/sbin/ghostnode-fedifetcher-darf}
FF_LOG=${FF_LOG:-/var/log/ghostnode-fedifetcher.log}
FF_REPO=https://github.com/nanos/FediFetcher
FF_USER=gn-fetcher
FF_UNIT=ghostnode-fedifetcher
FF_APP_NAME="GhostNode Fetcher"
FF_SCOPES="read:search read:statuses read:accounts read:follows read:lists read:notifications"
FF_CONF_VARS=(FF_KONTEN FF_APP FF_INSTALLED FF_WIDERRUF FF_FORK_BACKFILL)

ff_req_file() { echo "${FF_REQ_DIR:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/fedifetcher}/requirements-$FF_VERSION.txt"; }
ff_dir() { echo "$FF_BASE/$FF_VERSION"; }
ff_load() {
    FF_KONTEN=''; FF_APP=''; FF_INSTALLED=''; FF_WIDERRUF=''; FF_FORK_BACKFILL=''
    # shellcheck source=/dev/null
    if [ -f "$FF_CONF" ] && conf_source_ok "$FF_CONF"; then . "$FF_CONF"; fi
    [[ "$FF_APP" =~ ^[0-9]{1,12}$ ]] || FF_APP=''
    return 0
}
ff_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$FF_CONF" "${FF_CONF_VARS[@]}"; chmod 600 "$FF_CONF"; }
ff_enabled() { ff_load; [ -n "${FF_KONTEN// /}" ]; }
ff_name_ok() { [[ "$1" =~ ^[A-Za-z0-9_]{1,30}$ ]]; }
ff_pins_ok() {   # Version, Commit und Abhängigkeits-Datei fest eingetragen und unverändert?
    local f; f=$(ff_req_file)
    [[ "$FF_VERSION" =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4}$ ]] && [[ "$FF_COMMIT" =~ ^[0-9a-f]{40}$ ]] && [[ "$FF_REQ_SHA256" =~ ^[0-9a-f]{64}$ ]] || return 1
    [ -s "$f" ] && [ "$(sha256sum < "$f" | cut -d' ' -f1)" = "$FF_REQ_SHA256" ]
}
ff_has() { [[ " $FF_KONTEN " == *" $1 "* ]]; }
ff_find() {   # ff_find NAME → eingetragener Name (Groß/Klein egal), sonst leer
    local k; for k in $FF_KONTEN; do [ "${k,,}" = "${1,,}" ] && { echo "$k"; return 0; }; done; return 1
}
ff_list_add() { local l=" $1 "; [[ "$l" == *" $2 "* ]] && { echo "$1"; return; }; echo "${1:+$1 }$2"; }
ff_list_del() { local x out=''; for x in $1; do [ "$x" = "$2" ] || out="${out:+$out }$x"; done; echo "$out"; }

# Python-Helfer (Token nie in argv/Ausgabe – nur Dateipfade):
#   info D            Rails-Antwort (Zeile „GNFF=…“) → „status konto app backfill widerrufen“
#   cfg Q ART Z S ST  FediFetcher-Konfiguration nach Z (neu, 0600) – Token aus der Rails-Antwort (ART=antwort) oder der alten Datei (ART=alt)
#   req F U           gepinnte Abhängigkeiten (mit Hash) = requirements.txt des Commits? (Namen + Versionen)
#   owner             stdin = geprüfter Rollen-Export (mstdn_py rplan) → sub der Besitzerin (genau eine, sonst Fehler)
FF_PY='import sys, json, os, re
TOK = re.compile(r"[A-Za-z0-9_-]{20,128}")
def res(p):
    for line in reversed(open(p, encoding="utf-8", errors="replace").read().splitlines()):
        if line.startswith("GNFF="):
            d = json.loads(line[5:])
            if isinstance(d, dict): return d
    raise ValueError("keine Antwort von Mastodon")
def pins(p, hashed):
    s = {}
    for line in open(p, encoding="utf-8").read().replace("\\\n", " ").splitlines():
        line = line.split("#", 1)[0].strip() if not line.lstrip().startswith("--hash") else line
        line = re.sub(r"\s+#.*$", "", line).strip()
        if not line: continue
        m = re.match(r"([A-Za-z0-9_.-]+)==([A-Za-z0-9_.+-]+)(.*)$", line)
        if not m: raise ValueError("unerwartete Zeile in " + os.path.basename(p))
        if hashed and not re.search(r"--hash=sha256:[0-9a-f]{64}", m.group(3)): raise ValueError("ohne Hash: " + m.group(1))
        s[m.group(1).lower().replace("_", "-")] = m.group(2)
    if not s: raise ValueError("leer: " + os.path.basename(p))
    return s
c = sys.argv[1]; a = sys.argv[2:]
try:
    if c == "info":
        d = res(a[0]); acct = str(d.get("acct") or "-")
        if acct != "-" and not re.fullmatch(r"[A-Za-z0-9_]{1,30}", acct): raise ValueError("Kontoname")
        bf = d.get("backfill")
        print(" ".join([re.sub(r"[^a-z]", "", str(d.get("status") or ""))[:20] or "fehler", acct, str(int(d.get("app") or 0)),
                        "an" if bf is True else "aus" if bf is False else "?", str(int(d.get("revoked") or 0))]))
    elif c == "cfg":
        src, kind, out, server, state = a
        tok = res(src).get("token") if kind == "antwort" else json.load(open(src, encoding="utf-8")).get("access-token")
        if isinstance(tok, list): tok = tok[0] if len(tok) == 1 else None
        if not isinstance(tok, str) or not TOK.fullmatch(tok): raise ValueError("Zugang ungültig")
        if not re.fullmatch(r"[a-z0-9.-]{3,253}", server): raise ValueError("Adresse")
        cfg = {"server": server, "access-token": tok, "home-timeline-length": 200, "max-followings": 80, "max-followers": 80,
               "max-follow-requests": 80, "from-notifications": 1, "from-lists": 0, "max-posts-per-account": 40, "backfill-with-context": 1,
               "reply-interval-in-hours": 0, "state-dir": state, "lock-file": state + "/lock.lock", "lock-hours": 24, "log-level": "INFO"}
        fd = os.open(out, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, "w", encoding="utf-8") as f: json.dump(cfg, f, indent=1); f.write("\n")
    elif c == "req":
        if pins(a[0], True) != pins(a[1], False): raise ValueError("feste Abhängigkeiten passen nicht zur requirements.txt dieser FediFetcher-Version")
    elif c == "owner":
        d = json.load(sys.stdin); o = d["map"]["owner"]; s = sorted(k for k, v in d["roles"].items() if v == o)
        if len(s) != 1: raise ValueError("Besitzerin nicht eindeutig")
        print(s[0])
    else: sys.exit(2)
except Exception as e:
    print("fedifetcher: " + str(e)[:200], file=sys.stderr); sys.exit(1)'
ff_py() { python3 -I -c "$FF_PY" "$@"; }

# Rails (im laufenden „web“-Container): owner (GN_SUB → Kontoname) · check · create (App einmal, alte Tokens der App für dieses Konto
# widerrufen, neues Token) · revoke (alle offenen Tokens der App für dieses Konto). Nur „create“ gibt ein Token aus (stdout → Datei 0600).
FF_RB='step = ENV["GN_STEP"].to_s; name = ENV["GN_APPNAME"].to_s; scopes = ENV["GN_SCOPES"].to_s
out = ->(h) { puts "GNFF=" + JSON.generate(h) }
abort "GNFF-FEHLER=rechte" unless scopes.split.all? { |s| s.start_with?("read:") }
if step == "owner"
  a = Identity.find_by(provider: "openid_connect", uid: ENV["GN_SUB"].to_s)&.user&.account
  if a.nil? || !a.local? then out.(status: "nouser") else out.(status: "ok", acct: a.username) end
  exit
end
a = Account.find_local(ENV["GN_ACCT"].to_s)
u = a&.user
if a.nil? || u.nil? then out.(status: "nouser"); exit end
aid = ENV["GN_APP"].to_i
app = aid > 0 ? Doorkeeper::Application.find_by(id: aid, name: name) : nil
if step == "revoke"
  n = 0
  Doorkeeper::AccessToken.where(application_id: app.id, resource_owner_id: u.id, revoked_at: nil).find_each { |t| t.revoke; n += 1 } if app
  out.(status: "ok", acct: a.username, app: app ? app.id : 0, revoked: n); exit
end
if a.suspended? then out.(status: "suspended"); exit end
if a.bot? then out.(status: "bot"); exit end
if u.disabled? || (a.respond_to?(:memorial?) && a.memorial?) then out.(status: "disabled"); exit end
if step == "check" then out.(status: "ok", acct: a.username); exit end
abort "GNFF-FEHLER=schritt" unless step == "create"
app ||= Doorkeeper::Application.create!(name: name, redirect_uri: "urn:ietf:wg:oauth:2.0:oob", scopes: scopes, confidential: true)
app.update!(scopes: scopes) if app.scopes.to_s != scopes
Doorkeeper::AccessToken.where(application_id: app.id, resource_owner_id: u.id, revoked_at: nil).find_each(&:revoke)
t = Doorkeeper::AccessToken.create!(application_id: app.id, resource_owner_id: u.id, scopes: scopes, expires_in: nil, use_refresh_token: false)
tok = (t.respond_to?(:plaintext_token) && t.plaintext_token.present?) ? t.plaintext_token : t.token
bf = (Setting.ghostnode_backfill_enabled rescue nil)
out.(status: "ok", acct: a.username, app: app.id, token: tok, backfill: bf.nil? ? nil : ActiveModel::Type::Boolean.new.cast(bf))'
ff_rails() {   # ff_rails SCHRITT KONTO|SUB AUSGABEDATEI → Ausgabe (mit Token nur bei „create“) in die Datei, Fehler ins Mastodon-Protokoll
    local env=(-e "GN_STEP=$1" -e "GN_APPNAME=$FF_APP_NAME" -e "GN_SCOPES=$FF_SCOPES" -e "GN_APP=${FF_APP:-0}")
    if [ "$1" = owner ]; then env+=(-e "GN_SUB=$2"); else env+=(-e "GN_ACCT=$2"); fi
    ( umask 077; mstdn_rails_in "${env[@]}" web bin/rails runner "$FF_RB" </dev/null > "$3" 2>>"$MSTDN_LOG" ) || true
}
ff_konto_arg() {   # ff_konto_arg @name[@domain] → Name (nur lokale Konten dieser Instanz)
    local x=${1#@} n d
    n=${x%%@*}; d=''; [ "$n" = "$x" ] || d=${x#*@}
    if [ -n "$d" ] && [ "${d,,}" != "${MSTDN_HOST,,}" ]; then die "@$x ist kein Konto dieser Instanz ($MSTDN_HOST) – FediFetcher läuft nur für lokale Konten."; fi
    ff_name_ok "$n" || die "Ungültiger Kontoname: @$x (Buchstaben, Ziffern, _ – höchstens 30 Zeichen)"
    echo "$n"
}
ff_owner_acct() {   # Konto der Besitzerin über die GhostNode-Anmeldung (Rolle „Owner“ im Rollen-Abgleich) → Name, sonst Rückgabe 1
    local exp sub tmp info
    [ "${MSTDN_SSO:-0}" = 1 ] && mstdn_web_ok || return 1
    exp=$(mstdn_web_tool export 2>/dev/null) || return 1
    sub=$(printf '%s' "$exp" | mstdn_py rplan 2>/dev/null | ff_py owner 2>/dev/null) || return 1
    [[ "$sub" =~ ^[0-9]{1,12}$ ]] || return 1
    tmp=$(mktemp -d) || return 1
    ff_rails owner "$sub" "$tmp/out"; info=$(ff_py info "$tmp/out" 2>/dev/null) || info=''
    rm -rf "$tmp"
    set -- $info
    [ "${1:-}" = ok ] && ff_name_ok "${2:-}" || return 1
    echo "$2"
}

# ---- Programme und Units
ff_lauf_text() {   # ff_lauf_text DIR – ein Lauf für ein Konto (als gn-fetcher); Token nur in $CREDENTIALS_DIRECTORY/config
    cat <<EOF
#!/bin/bash
# erzeugt von ghostnode-root.sh – FediFetcher $FF_VERSION, ein Lauf für ein Konto (gehärtete Unit $FF_UNIT@<konto>, Benutzer $FF_USER).
# Den Zugang liest FediFetcher aus \$CREDENTIALS_DIRECTORY/config (systemd LoadCredential) – nie aus argv oder der Umgebung.
set -uo pipefail
k=\${1:-}; [[ "\$k" =~ ^[A-Za-z0-9_]{1,30}\$ ]] || { echo "Aufruf: \$0 KONTO" >&2; exit 2; }
c=\${CREDENTIALS_DIRECTORY:-}/config
[ -n "\${CREDENTIALS_DIRECTORY:-}" ] && [ -r "\$c" ] || { echo "FediFetcher @\$k: Zugang fehlt (LoadCredential)"; exit 1; }
st=$FF_STATE_BASE/\$k; t0=\$(date +%s)
cd "\$st" || exit 1
"$1/venv/bin/python" -E -s "$1/src/find_posts.py" -c "\$c" 2>&1 \\
    | sed -u -E 's/(with token )[^ ]+/\\1•••/g; s/((bearer|access[_-]?token)[" =:]+)[A-Za-z0-9._~+\\/=-]{8,}/\\1•••/Ig'
rc=\${PIPESTATUS[0]}
printf '%s %s %s\\n' "\$t0" "\$(date +%s)" "\$rc" > "\$st/.letzter-lauf.tmp" && mv -f "\$st/.letzter-lauf.tmp" "\$st/.letzter-lauf"
exit "\$rc"
EOF
}
# Not-Aus/Wartung der Webseite (gleiche Abfrage wie ui_web_flags im Block „gn-uikatalog“): 0 = laufen, 1 = überspringen.
ff_darf_text() {
    local web='' u=${APP_USER:-ghostnode}
    if want web 2>/dev/null && [ -n "${WEB_DIR:-}" ]; then web=$WEB_DIR; fi
    cat <<EOF
#!/bin/bash
# erzeugt von ghostnode-root.sh – darf FediFetcher jetzt laufen? (ExecCondition der Units $FF_UNIT@<konto>, läuft als root)
# 0 = ja · 1 = Lauf überspringen: Not-Aus oder Wartung der Webseite, oder ihr Zustand ist unklar (lieber ein Lauf weniger)
set -u
k=\${1:-}; [[ "\$k" =~ ^[A-Za-z0-9_]{1,30}\$ ]] || exit 1
m=$FF_STATE_BASE/.uebersprungen-\$k
skip() { printf '%s %s\\n' "\$(date +%s)" "\$1" > "\$m" 2>/dev/null; echo "FediFetcher @\$k übersprungen: \$1"; exit 1; }
web='$web'
if [ -n "\$web" ]; then
    [ -f "\$web/inc/core/common.php" ] || skip "Webseite nicht lesbar"
    # shellcheck disable=SC2016
    r=\$(cd /tmp && GN_UI_WEB=\$web runuser -u '$u' -- timeout 20 php -d display_errors=0 -r '
        chdir(getenv("GN_UI_WEB")); \$_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        require_once "inc/core/common.php"; require_once "inc/core/site.php";
        echo json_encode(["panik" => setting("discord_nsfw_off", "") === "1", "wartung" => setting("maintenance", "0") === "1"]);' 2>/dev/null | head -c 200)
    case "\$r" in
        '{"panik":false,"wartung":false}') ;;
        *'"panik":true'*) skip "Not-Aus der Webseite" ;;
        *'"wartung":true'*) skip "Wartungsmodus der Webseite" ;;
        *) skip "Zustand der Webseite unklar" ;;
    esac
fi
rm -f "\$m"
exit 0
EOF
}
ff_service_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – FediFetcher $FF_VERSION je Mastodon-Konto (Instanz = Kontoname). Das Token steht nur in
# $FF_CONF_DIR/<konto>.json (0600 root) und kommt über LoadCredential= an den Dienst – nie hier, nie in argv oder der Umgebung.
[Unit]
Description=GhostNode FediFetcher für @%i (fehlende Antworten und Beiträge in Mastodon holen, nur lesen)
Wants=network-online.target
After=network-online.target $MSTDN_UNIT.service
ConditionPathExists=$FF_CONF_DIR/%i.json

[Service]
Type=oneshot
User=$FF_USER
Group=$FF_USER
ExecCondition=+$FF_DARF %i
LoadCredential=config:$FF_CONF_DIR/%i.json
StateDirectory=${FF_STATE_BASE#/var/lib/}/%i
StateDirectoryMode=0700
WorkingDirectory=$FF_STATE_BASE/%i
ExecStart=$(ff_dir)/ghostnode-lauf %i
SyslogIdentifier=fedifetcher-%i
TimeoutStartSec=50min
Nice=10
IOSchedulingClass=idle
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$FF_STATE_BASE/%i
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProcSubset=pid
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectKernelTunables=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
LockPersonality=true
MemoryDenyWriteExecute=true
RemoveIPC=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
CapabilityBoundingSet=
AmbientCapabilities=
SystemCallArchitectures=native
SystemCallFilter=@system-service
SystemCallFilter=~@privileged @resources
EOF
}
ff_timer_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – FediFetcher je Konto alle 15 Minuten (zufällig bis 5 Minuten später, damit nicht alle gleichzeitig)
[Unit]
Description=GhostNode FediFetcher für @%i alle 15 Minuten

[Timer]
OnCalendar=*:0/15
RandomizedDelaySec=300
AccuracySec=1min
Persistent=false

[Install]
WantedBy=timers.target
EOF
}
ff_put() {   # ff_put DATEI MODUS (Inhalt auf stdin) → 0 geändert, 1 gleich; atomar, root-eigen
    local f=$1 tmp; tmp=$(mktemp "$f.XXXXXX") || return 2
    cat > "$tmp"; chmod "$2" "$tmp"
    if [ -f "$f" ] && cmp -s "$tmp" "$f"; then rm -f "$tmp"; return 1; fi
    mv -f "$tmp" "$f"; return 0
}

# ---- Code holen und bauen: $FF_BASE/<version>.neu (Commit geprüft, venv mit --require-hashes), dann umschalten
ff_build_id() { echo "fedifetcher=$FF_VERSION@$FF_COMMIT req=$FF_REQ_SHA256"; }
ff_build() {   # → 0 neu gebaut, 1 unverändert, 2 Fehler (die laufende Fassung bleibt)
    local dir new head req
    dir=$(ff_dir); new=$dir.neu; req=$(ff_req_file)
    if [ -f "$dir/.ghostnode-build" ] && [ "$(cat "$dir/.ghostnode-build")" = "$(ff_build_id)" ]; then return 1; fi
    ( umask 077; : >> "$FF_LOG" ); chmod 600 "$FF_LOG"
    echo "== $(date '+%F %T') Bau $(ff_build_id)" >> "$FF_LOG"
    install -d -m 0755 "$FF_BASE"; rm -rf "$new"; install -d -m 0755 "$new"
    if ! git clone -q --depth 1 --branch "$FF_VERSION" -c advice.detachedHead=false "$FF_REPO" "$new/src" >>"$FF_LOG" 2>&1; then
        rm -rf "$new"; warn "FediFetcher $FF_VERSION ließ sich nicht holen (github.com erreichbar?) – Protokoll: $FF_LOG"; return 2; fi
    head=$(git -C "$new/src" rev-parse HEAD 2>/dev/null || true)
    if [ "$head" != "$FF_COMMIT" ]; then rm -rf "$new"; warn "FediFetcher $FF_VERSION: Commit ${head:-?} passt NICHT zum festen Wert $FF_COMMIT – abgebrochen, nichts geändert."; return 2; fi
    if ! ff_py req "$req" "$new/src/requirements.txt" 2>>"$FF_LOG"; then
        rm -rf "$new"; warn "FediFetcher: feste Abhängigkeiten ($req) passen nicht zu requirements.txt des Commits – abgebrochen."; return 2; fi
    if ! python3 -m venv "$new/venv" >>"$FF_LOG" 2>&1; then rm -rf "$new"; warn "FediFetcher: Python-Umgebung (venv) ließ sich nicht anlegen – Protokoll: $FF_LOG"; return 2; fi
    if ! "$new/venv/bin/python" -I -m pip install -q --no-cache-dir --disable-pip-version-check --no-input --require-hashes --only-binary=:all: --no-deps -r "$req" >>"$FF_LOG" 2>&1; then
        rm -rf "$new"; warn "FediFetcher: Abhängigkeiten nicht installiert (Hash falsch, kein passendes Wheel oder PyPI nicht erreichbar) – Protokoll: $FF_LOG"; return 2; fi
    "$new/venv/bin/python" -I -m compileall -q "$new/src/fedifetcher" "$new/src/find_posts.py" >>"$FF_LOG" 2>&1 || true   # Bytecode jetzt (später ist der Ordner schreibgeschützt)
    rm -rf "$new/src/.git"
    ff_lauf_text "$dir" > "$new/ghostnode-lauf"; chmod 755 "$new/ghostnode-lauf"
    ff_build_id > "$new/.ghostnode-build"
    chown -R root:root -- "$new"; chmod -R u=rwX,go=rX -- "$new"   # (eigene Schreibweise: docs_root_test sucht die Zeile von gn-docs)
    rm -rf "$dir.alt"; if [ -d "$dir" ]; then mv "$dir" "$dir.alt"; fi
    mv "$new" "$dir"; rm -rf "$dir.alt"
    return 0
}
ff_install() {   # Programm + Units bereitstellen (idempotent); setzt keine Tokens
    ff_pins_ok || die "FediFetcher ist nicht fest eingetragen (FF_VERSION/FF_COMMIT/FF_REQ_SHA256 oben im Modul 59 + $(ff_req_file)) – nichts installiert."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "FediFetcher: nur amd64/arm64 (feste Wheels der Abhängigkeiten)." ;; esac
    python3 -c 'import sys; sys.exit(0 if sys.version_info >= (3, 11) else 1)' 2>/dev/null || die "FediFetcher braucht Python ≥ 3.11 (Debian 12 / Ubuntu 24.04 oder neuer)."
    command -v git >/dev/null || install_quiet git || die "git fehlt."
    python3 -c 'import ensurepip, venv' 2>/dev/null || install_quiet python3-venv || die "python3-venv fehlt."
    svc_user "$FF_USER"
    local rc=0; ff_build || rc=$?
    case $rc in 0) ok "FediFetcher $FF_VERSION gebaut (Commit + Abhängigkeiten geprüft)" ;; 1) ;; *) return 1 ;; esac
    gn_path_traverse "$(ff_dir)"   # gn-fetcher muss den Weg zum Programm betreten können (sonst „Permission denied“ beim Start, 2026-12-08)
    install -d -m 0700 -o root -g root "$FF_CONF_DIR"
    install -d -m 0711 -o root -g root "$FF_STATE_BASE"
    ff_darf_text | ff_put "$FF_DARF" 0755 || true
    local ch=1
    ff_service_text | ff_put "$FF_UNIT_DIR/$FF_UNIT@.service" 0644 && ch=0
    ff_timer_text | ff_put "$FF_UNIT_DIR/$FF_UNIT@.timer" 0644 && ch=0
    if [ "$ch" = 0 ] && [ "$HAS_SYSTEMD" = 1 ]; then systemctl daemon-reload; fi
    local d; for d in "$FF_BASE"/v*; do [ -d "$d" ] && [ "$d" != "$(ff_dir)" ] && rm -rf "$d"; done   # alte Fassungen (Units zeigen schon auf die neue)
    FF_INSTALLED=$FF_VERSION
    return 0
}
ff_cfg_write() {   # ff_cfg_write KONTO QUELLE ART → $FF_CONF_DIR/KONTO.json (0600 root, atomar)
    local f=$FF_CONF_DIR/$1.json tmp
    tmp=$FF_CONF_DIR/.$1.$$.$RANDOM
    rm -f "$tmp"
    ff_py cfg "$2" "$3" "$tmp" "${MSTDN_HOST,,}" "$FF_STATE_BASE/$1" 2>>"$FF_LOG" || { rm -f "$tmp"; return 1; }
    chown root:root "$tmp" 2>/dev/null || true; chmod 600 "$tmp"; mv -f "$tmp" "$f"
}
ff_timer() {   # ff_timer an|aus KONTO
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    if [ "$1" = an ]; then systemctl enable --now "$FF_UNIT@$2.timer" >/dev/null 2>&1 || { warn "Timer für @$2 startet nicht (systemctl status $FF_UNIT@$2.timer)"; return 1; }
    else systemctl disable --now "$FF_UNIT@$2.timer" >/dev/null 2>&1 || true; systemctl stop "$FF_UNIT@$2.service" >/dev/null 2>&1 || true; fi
}

# ---- Befehle
ff_an() {   # ghostnode mastodon fetcher an [@konto …] [--neu]
    local neu=0 a ks=() k tmp info st acct app bf
    for a in "$@"; do case "$a" in --neu) neu=1 ;; -*) ;; *) k=$(ff_konto_arg "$a") || exit 1; ks+=("$k") ;; esac; done
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet – zuerst: ghostnode mastodon install"
    mstdn_load; ff_load
    if [ "${#ks[@]}" = 0 ]; then
        k=$(ff_owner_acct) || die "Konto der Besitzerin nicht bestimmbar (GhostNode-Anmeldung/Rollen-Abgleich) – bitte angeben: ghostnode mastodon fetcher an @konto"
        ks=("$k"); ok "Vorgabe: Konto der Besitzerin @$k"
    fi
    mstdn_web_running || die "Mastodon (web) läuft nicht – zuerst: ghostnode mastodon status"
    step "FediFetcher $FF_VERSION (nur lesen) für ${ks[*]/#/@}"
    ff_install || die "FediFetcher nicht installiert – Protokoll: $FF_LOG"
    ff_save
    tmp=$(mktemp -d) || die "Kein Temp-Ordner."; chmod 700 "$tmp"
    for k in "${ks[@]}"; do
        if a=$(ff_find "$k") && [ -s "$FF_CONF_DIR/$a.json" ] && [ "$neu" = 0 ]; then
            ff_cfg_write "$a" "$FF_CONF_DIR/$a.json" alt 2>/dev/null || true   # Vorgaben auffrischen, Token bleibt
            ff_timer an "$a" || true; ok "@$a: schon an (neues Token: --neu)"; continue
        fi
        rm -f "$tmp/out"; ff_rails create "$k" "$tmp/out"
        info=$(ff_py info "$tmp/out" 2>/dev/null) || info='fehler - 0 ? 0'
        read -r st acct app bf _ <<<"$info"
        case "$st" in
            ok) ;;
            nouser) rm -rf "$tmp"; die "Kein lokales Mastodon-Konto @$k." ;;
            suspended) rm -rf "$tmp"; die "@$k ist gesperrt – FediFetcher nur für aktive Konten." ;;
            bot) rm -rf "$tmp"; die "@$k ist ein Bot-Konto – abgelehnt." ;;
            disabled) rm -rf "$tmp"; die "@$k ist deaktiviert – abgelehnt." ;;
            *) rm -rf "$tmp"; die "Mastodon antwortet nicht (Zugang nicht angelegt) – Protokoll: $MSTDN_LOG" ;;
        esac
        ff_name_ok "$acct" && [[ "$app" =~ ^[1-9][0-9]{0,11}$ ]] || { rm -rf "$tmp"; die "Mastodon: unerwartete Antwort – nichts gespeichert."; }
        if ! ff_cfg_write "$acct" "$tmp/out" antwort; then rm -rf "$tmp"; die "Zugang für @$acct nicht gespeichert (Antwort ungültig) – erneut versuchen."; fi
        rm -f "$tmp/out"
        FF_APP=$app; FF_FORK_BACKFILL=$bf; FF_KONTEN=$(ff_list_add "$FF_KONTEN" "$acct"); FF_WIDERRUF=$(ff_list_del "$FF_WIDERRUF" "$acct"); ff_save
        ff_timer an "$acct" || true
        mstdn_web_log fedifetcher "FediFetcher für @$acct eingeschaltet (nur lesen: $FF_SCOPES)"
        ok "@$acct: FediFetcher an – Zugang nur lesen, alle 15 Minuten"
    done
    rm -rf "$tmp"
    [ "${FF_FORK_BACKFILL:-?}" = an ] && echo "  Hinweis: Der Backfill des Mastodon-Forks ist ebenfalls an – beide ergänzen sich (Beiträge werden nie doppelt angelegt)."
    return 0
}
ff_revoke() {   # ff_revoke KONTO → 0 widerrufen (oder kein Konto/keine App), 1 Mastodon nicht erreichbar
    local tmp info st
    [ -n "$FF_APP" ] || return 0
    tmp=$(mktemp -d) || return 1
    ff_rails revoke "$1" "$tmp/out"; info=$(ff_py info "$tmp/out" 2>/dev/null) || info=''
    rm -rf "$tmp"
    read -r st _ <<<"$info"
    case "$st" in ok|nouser) return 0 ;; *) return 1 ;; esac
}
ff_aus() {   # ghostnode mastodon fetcher aus [@konto …] (ohne Konto: alle)
    local a ks=() k f rc=0
    for a in "$@"; do case "$a" in -*) ;; *) k=$(ff_konto_arg "$a") || exit 1; ks+=("$k") ;; esac; done
    mstdn_load; ff_load
    if [ "${#ks[@]}" = 0 ]; then read -r -a ks <<<"$FF_KONTEN $FF_WIDERRUF"; fi
    [ "${#ks[@]}" -gt 0 ] || { ok "FediFetcher ist für kein Konto an."; return 0; }
    for k in "${ks[@]}"; do
        f=$(ff_find "$k") || { [[ " $FF_WIDERRUF " == *" $k "* ]] && f=$k; } || { warn "@$k: FediFetcher war nicht an."; continue; }
        ff_timer aus "$f"
        rm -f "$FF_CONF_DIR/$f.json" "$FF_STATE_BASE/.uebersprungen-$f"; rm -rf "${FF_STATE_BASE:?}/$f"
        FF_KONTEN=$(ff_list_del "$FF_KONTEN" "$f")
        if { mstdn_installed && ff_revoke "$f"; }; then
            FF_WIDERRUF=$(ff_list_del "$FF_WIDERRUF" "$f")
            mstdn_web_log fedifetcher "FediFetcher für @$f ausgeschaltet, Zugang widerrufen"
            ok "@$f: FediFetcher aus, Zugang in Mastodon widerrufen"
        else
            FF_WIDERRUF=$(ff_list_add "$FF_WIDERRUF" "$f"); rc=1
            warn "@$f: FediFetcher aus, Datei gelöscht – Mastodon war nicht erreichbar, Widerruf folgt bei „ghostnode mastodon fetcher aus“ / „update“."
        fi
        ff_save
    done
    if [ -z "${FF_KONTEN// /}" ]; then ff_units_weg; fi
    return $rc
}
ff_units_weg() {   # ohne aktive Konten: Units, Prüfprogramm, Code weg (fedifetcher.conf mit App-ID bleibt)
    local t
    if [ "$HAS_SYSTEMD" = 1 ]; then
        for t in "$FF_UNIT_DIR"/"$FF_UNIT"@*.timer; do [ -e "$t" ] || continue; t=${t##*/}; [ "$t" = "$FF_UNIT@.timer" ] || systemctl disable --now "$t" >/dev/null 2>&1 || true; done
    fi
    rm -f "$FF_UNIT_DIR/$FF_UNIT@.service" "$FF_UNIT_DIR/$FF_UNIT@.timer" "$FF_DARF"
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl daemon-reload; fi
    case "$FF_BASE" in */fedifetcher) rm -rf "$FF_BASE" ;; esac
    FF_INSTALLED=''; if [ -f "$FF_CONF" ]; then ff_save; fi
    return 0
}
ff_remove_all() {   # „ghostnode mastodon remove“: alle Tokens widerrufen (solange Mastodon läuft), alles entfernen
    ff_load
    [ -f "$FF_CONF" ] || [ -d "$FF_CONF_DIR" ] || [ -e "$FF_UNIT_DIR/$FF_UNIT@.service" ] || return 0
    ff_aus || warn "FediFetcher: nicht jeder Zugang ließ sich in Mastodon widerrufen (Mastodon wird gleich abgeschaltet; Tokens bleiben in der Datenbank)."
    ff_units_weg
    rm -rf "$FF_CONF_DIR"; rm -f "$FF_CONF"
    case "$FF_STATE_BASE" in */ghostnode-fedifetcher) rm -rf "$FF_STATE_BASE" ;; esac
    ok "FediFetcher entfernt"
}
ff_update() {   # „ghostnode update“ (aus mstdn_install): nur wenn an – Code auf der festen Version, Units, Vorgaben, offene Widerrufe
    ff_load
    [ -n "${FF_KONTEN// /}${FF_WIDERRUF// /}" ] || return 0
    local k
    if [ -n "${FF_KONTEN// /}" ]; then
        ( ff_install ) || { warn "FediFetcher: Update fehlgeschlagen – die bisherige Fassung läuft weiter (Protokoll: $FF_LOG)"; return 1; }
        ff_load; FF_INSTALLED=$FF_VERSION; ff_save
        for k in $FF_KONTEN; do
            [ -s "$FF_CONF_DIR/$k.json" ] && { ff_cfg_write "$k" "$FF_CONF_DIR/$k.json" alt || warn "@$k: Einstellungen nicht aufgefrischt"; }
            ff_timer an "$k" || true
        done
        ok "FediFetcher $FF_VERSION für $(printf '@%s ' $FF_KONTEN)"
    fi
    for k in $FF_WIDERRUF; do
        if ff_revoke "$k"; then FF_WIDERRUF=$(ff_list_del "$FF_WIDERRUF" "$k"); ff_save; ok "FediFetcher: Zugang von @$k nachträglich widerrufen"; fi
    done
    return 0
}
ff_last() {   # ff_last KONTO → „TT.MM. HH:MM (ok|Fehler N, Dauer s)“ oder „noch keiner“
    local f=$FF_STATE_BASE/$1/.letzter-lauf t0 t1 rc
    [ -r "$f" ] && read -r t0 t1 rc < "$f" && [[ "$t0$t1$rc" =~ ^[0-9]+$ ]] || { echo "noch keiner"; return; }
    echo "$(date -d "@$t0" '+%d.%m.%Y %H:%M' 2>/dev/null || echo "$t0") ($([ "$rc" = 0 ] && echo ok || echo "Fehler $rc"), $(( t1 - t0 )) s)"
}
ff_status() {
    ff_load
    if [ -z "${FF_KONTEN// /}" ]; then
        echo "FediFetcher: aus – einschalten: ghostnode mastodon fetcher an [@konto] (Vorgabe: Konto der Besitzerin)"
        [ -n "${FF_WIDERRUF// /}" ] && echo "  Widerruf offen für: $(printf '@%s ' $FF_WIDERRUF)– ghostnode mastodon fetcher aus"
        return 0
    fi
    echo "${c_b:-}FediFetcher${c_0:-}  $FF_VERSION (Commit ${FF_COMMIT:0:12}, MIT, github.com/nanos/FediFetcher) · installiert: ${FF_INSTALLED:-?}"
    echo "  Zugang:  nur lesen ($FF_SCOPES) – Token nur in $FF_CONF_DIR/<konto>.json (0600 root)"
    echo "  Zeitplan: alle 15 Minuten (± 5 min) · bei Not-Aus/Wartung der Webseite übersprungen"
    local k nx sk
    for k in $FF_KONTEN; do
        nx='–'; [ "$HAS_SYSTEMD" = 1 ] && nx=$(systemctl show "$FF_UNIT@$k.timer" -p NextElapseUSecRealtime --value 2>/dev/null) && [ -n "$nx" ] || nx='–'
        printf '  @%-20s letzter Lauf: %s · nächster: %s\n' "$k" "$(ff_last "$k")" "$nx"
        sk=$FF_STATE_BASE/.uebersprungen-$k
        if [ -r "$sk" ]; then local ts why; read -r ts why < "$sk"; [[ "$ts" =~ ^[0-9]+$ ]] && echo "     zuletzt übersprungen: $(date -d "@$ts" '+%d.%m.%Y %H:%M' 2>/dev/null) – ${why:-?}"; fi
        [ -s "$FF_CONF_DIR/$k.json" ] || echo "     ⚠ Zugangsdatei fehlt – ghostnode mastodon fetcher an @$k --neu"
    done
    [ -n "${FF_WIDERRUF// /}" ] && echo "  ⚠ Widerruf offen für: $(printf '@%s ' $FF_WIDERRUF)– ghostnode mastodon fetcher aus"
    echo "  Daneben: Backfill des Mastodon-Forks (Admin → Entdecken): ${FF_FORK_BACKFILL:-?} (Stand beim Einschalten) – holt beim Folgen/Profilaufruf die Outbox; beide ergänzen sich."
    echo "  Protokoll: journalctl -u '$FF_UNIT@*' (Tokens geschwärzt)"
    return 0
}
ff_check() {   # Zeile(n) für „ghostnode check“ – nur wenn an
    ff_load
    [ -n "${FF_KONTEN// /}" ] || return 0
    local k rc bad=0
    [ -x "$(ff_dir)/ghostnode-lauf" ] && [ -x "$(ff_dir)/venv/bin/python" ] || { fail "FediFetcher $FF_VERSION fehlt – ghostnode mastodon update"; return 0; }
    for k in $FF_KONTEN; do
        [ "$(stat -c '%a %u' "$FF_CONF_DIR/$k.json" 2>/dev/null)" = "600 0" ] || { fail "FediFetcher @$k: Zugangsdatei fehlt oder ist nicht 0600 root"; bad=1; continue; }
        if [ "$HAS_SYSTEMD" = 1 ] && ! is_active "$FF_UNIT@$k.timer"; then fail "FediFetcher @$k: Timer läuft nicht (systemctl status $FF_UNIT@$k.timer)"; bad=1; continue; fi
        rc=$(awk '{print $3}' "$FF_STATE_BASE/$k/.letzter-lauf" 2>/dev/null || true)
        if [ -n "$rc" ] && [ "$rc" != 0 ]; then warn "FediFetcher @$k: letzter Lauf mit Fehler $rc (journalctl -u $FF_UNIT@$k)"; bad=1; fi
    done
    [ "$bad" = 0 ] && ok "FediFetcher ($FF_VERSION) für $(printf '@%s ' $FF_KONTEN)– Timer aktiv"
    [ -z "${FF_WIDERRUF// /}" ] || warn "FediFetcher: Widerruf offen für $(printf '@%s ' $FF_WIDERRUF)"
    return 0
}
ff_cmd() {   # ghostnode mastodon fetcher [status|an [@konto …] [--neu]|aus [@konto …]]
    local sub=${1:-status}; shift || true
    case "$sub" in
        status) ff_status ;;
        an|on) ff_an "$@" ;;
        aus|off) mstdn_installed || [ -f "$FF_CONF" ] || die "Mastodon ist hier nicht eingerichtet."; ff_aus "$@" ;;
        *) die "Aufruf: ghostnode mastodon fetcher [status|an [@konto …] [--neu]|aus [@konto …]]" ;;
    esac
}
# <<< gn-fedifetcher
