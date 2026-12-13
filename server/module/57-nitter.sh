# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-nitter: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Eigene Nitter-Instanz (optional – „ghostnode nitter install“): offizielles Abbild zedeus/nitter von Docker Hub (Nitter: AGPL-3.0,
# github.com/zedeus/nitter). Nitter veröffentlicht keine Versions-Tags; jedes Abbild trägt den Commit als Tag. Fest eingetragen: Commit-Tag
# UND Digest des Multi-Arch-Index (amd64 + arm64). Stand 2026-12-07: 8142bab (2026-08-24, „Add Articles tab to profile pages“) – letzter
# Code-Commit; danach bis 145ca9e (2026-10-10) nur README-Änderungen, kein neues Abbild. Dazu Valkey (BSD-3-Clause) als Zwischenspeicher.
# Neue Version: „git ls-remote https://github.com/zedeus/nitter refs/heads/master“ + Commit-Liste lesen; Tag = voller Commit auf
# https://hub.docker.com/r/zedeus/nitter/tags; Digest: Token von https://auth.docker.io/token?service=registry.docker.io&scope=repository:zedeus/nitter:pull,
# dann HEAD https://registry-1.docker.io/v2/zedeus/nitter/manifests/<commit> (Accept: application/vnd.oci.image.index.v1+json) → docker-content-digest.
# Warum das Abbild und kein eigener Bau: das Repo baut Mastodon/Mailcow ebenso aus offiziellen, per Digest festen Abbildern (37/44);
# ein Nim-Bau (nimble build -d:danger --mm:refc, nimble scss, nimble md) bräuchte Nim + libsass auf dem Server und dauerte Minuten je Update.
# Ohne gültigen Tag+Digest (z. B. „TODO“) verweigert das Script die Installation.
NIT_VERSION=8142bab1a920d13589ab5e689d7623ac0ac7ec34
NIT_IMAGE=docker.io/zedeus/nitter:8142bab1a920d13589ab5e689d7623ac0ac7ec34@sha256:8ca440fa51d8ce4618d51a6341dabbce784407025e2531343c36e540e0e3c4ba
NIT_KV_IMAGE=docker.io/valkey/valkey:8.1.12-alpine@sha256:c3b7a10e8080c9de0c61791a78c791b293fa440e791d7b67bcd2be968f3446a7   # Valkey (BSD-3-Clause) statt Redis (RSALv2/SSPL)

# >>> gn-nitter (🐦 eigene Nitter-Instanz NUR für die Besitzerin – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/nitter_root_test.sh)
# GRAUZONE (Auftrag der Besitzerin 2026-12-07): Nitter liest X über ein echtes X-Konto (Cookies auth_token + ct0) – berührt die
# X-Nutzungsbedingungen, X kann das Konto sperren. Nur ein ZWEITKONTO, nie das Hauptkonto. Grund: alle öffentlichen Instanzen blockieren
# Server-RSS (410/451/403/Bot-Schutz). Die GhostSocial API fragt diese Instanz zuerst (SOCIALAPI_NITTER_LOCAL), fremde danach; Zugriff dort
# weiter nur mit dem Besitzerin-Schlüssel (onlyClients owner, Freigabe „besitzerin“) – an den Rechten ändert dieses Modul nichts.
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): github.com/zedeus/nitter (AGPL-3.0), Commit 8142bab/145ca9e –
# README.md (Installation, Docker, systemd), nitter.example.conf, Dockerfile, src/nitter.nim (NITTER_CONF_FILE, NITTER_SESSIONS_FILE;
# 429 „Instance has no auth tokens“), src/config.nim, src/auth.nim (initSessionPool: Datei MUSS existieren, eine JSON-Zeile je Konto, sonst
# Abbruch), src/experimental/parser/session.nim + types/session.nim (kind cookie: auth_token, ct0, optional username, id), src/apiutils.nim.
#   Betrieb     Docker Compose (unveränderte Abbilder), Projekt „ghostnode-nitter“, Dienst ghostnode-nitter.service
#   Netz        Nitter NUR 127.0.0.1:$NIT_PORT (Docker-Port nur an 127.0.0.1) – kein nginx, kein vhost, keine Firewall-Öffnung.
#               Valkey nur im internen Docker-Netz (internal: true), ohne Port, ohne Speichern auf Platte (nur Zwischenspeicher).
#   Benutzer    der Container läuft als eigener Systembenutzer $NIT_USER (UID:GID), schreibgeschützt, ohne Capabilities
#   Dateien     $NIT_CONF_DIR (0750 root:$NIT_USER, im Container nur lesbar unter /etc/nitter):
#                 nitter.conf     (0640 root:$NIT_USER) – erzeugt, enthält den hmacKey
#                 sessions.jsonl  (0600 $NIT_USER) – X-Konten, nur über „ghostnode nitter konto“ (unsichtbare Eingabe, nie argv/Protokoll)
#               $NIT_ENV (0600 root) – hmacKey, einmal gewürfelt, bleibt bei Updates. Beides liegt unter /etc/ghostnode und ist damit
#               im täglichen ghostnode-backup enthalten (kein eigener Backup-Haken nötig: Valkey hält nur Zwischenspeicher).
NIT_PORT=18100                                   # nur 127.0.0.1 – nächster freier Port nach Mastodon/Mailcow/MCP (18095–18099), vor CryptPad (18110–18119)
NIT_USER=gn-nitter
NIT_UNIT=ghostnode-nitter
NIT_PROJECT=ghostnode-nitter
NIT_COMPOSE_DIR=${NIT_COMPOSE_DIR:-/opt/ghostnode/nitter}
NIT_CONF_DIR=${NIT_CONF_DIR:-$CONF_DIR/nitter}
NIT_ENV=${NIT_ENV:-$CONF_DIR/nitter.env}
NIT_UNIT_DIR=${NIT_UNIT_DIR:-/etc/systemd/system}
NIT_SESSIONS_MAX=10
NIT_WARN='Grauzone: Nitter liest X mit einem echten X-Konto (X-Nutzungsbedingungen) – X kann das Konto jederzeit sperren. NUR ein Zweitkonto verwenden, NIE dein Hauptkonto.'

nit_installed() { [ -f "$NIT_COMPOSE_DIR/docker-compose.yml" ]; }
nit_sessions() { echo "$NIT_CONF_DIR/sessions.jsonl"; }
nit_dc() { docker compose -p "$NIT_PROJECT" -f "$NIT_COMPOSE_DIR/docker-compose.yml" "$@"; }
nit_file_val() { [ -f "$1" ] || return 0; sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1; }   # VAR='wert' lesen, ohne die Datei auszuführen
nit_pins_ok() {   # beide Abbilder mit Tag UND Digest, Nitter-Tag = NIT_VERSION (sonst – z. B. „TODO“ – wird nichts installiert)
    local p bad=0
    for p in "$NIT_IMAGE" "$NIT_KV_IMAGE"; do
        [[ "$p" =~ ^[a-z0-9.-]+(/[a-z0-9._-]+)+:[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$ ]] || { echo "  ✖ Abbild nicht fest eingetragen (Tag + Digest nötig): ${p:-leer}" >&2; bad=1; }
    done
    [[ "$NIT_VERSION" =~ ^[0-9a-f]{40}$ && "$NIT_IMAGE" == *":$NIT_VERSION@sha256:"* ]] || { echo "  ✖ Nitter-Abbild passt nicht zu NIT_VERSION=$NIT_VERSION" >&2; bad=1; }
    return $bad
}
nit_ids() {   # NIT_UID / NIT_GID des Dienst-Benutzers (Container läuft mit genau diesen Zahlen)
    NIT_UID=$(id -u "$NIT_USER" 2>/dev/null || true); NIT_GID=$(id -g "$NIT_USER" 2>/dev/null || true)
    [[ "$NIT_UID" =~ ^[1-9][0-9]{0,9}$ && "$NIT_GID" =~ ^[1-9][0-9]{0,9}$ ]] || die "Benutzer $NIT_USER fehlt oder ist root – nichts installiert."
}
nit_hmac() {   # hmacKey einmal würfeln (64 Hex), danach immer denselben behalten → $NIT_HMAC
    local NITTER_HMAC_KEY
    NITTER_HMAC_KEY=$(nit_file_val "$NIT_ENV" NITTER_HMAC_KEY)
    if [[ ! "$NITTER_HMAC_KEY" =~ ^[0-9a-f]{64}$ ]]; then
        NITTER_HMAC_KEY=$(openssl rand -hex 32 2>/dev/null || true)
        [[ "$NITTER_HMAC_KEY" =~ ^[0-9a-f]{64}$ ]] || die "hmacKey ließ sich nicht erzeugen (openssl)."
        install -d -m 0750 "$CONF_DIR"
        save_kv "$NIT_ENV" NITTER_HMAC_KEY; chown root:root "$NIT_ENV" 2>/dev/null || true; chmod 600 "$NIT_ENV"
    fi
    NIT_HMAC=$NITTER_HMAC_KEY
}
nit_conf_text() {   # nitter.conf (Format: nitter.example.conf) – RSS an, Debug aus, Medien über die eigene Instanz nur für Links
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode nitter install) – nicht von Hand ändern, wird bei jedem Update neu geschrieben
[Server]
# nur für Links in RSS; die GhostSocial API wandelt Medien ohnehin in pbs.twimg.com/video.twimg.com zurück
hostname = "127.0.0.1:$NIT_PORT"
title = "nitter"
# im Container auf allen Adressen – von außen nur 127.0.0.1:$NIT_PORT (Docker-Port nur an 127.0.0.1)
address = "0.0.0.0"
port = 8080
https = false
httpMaxConnections = 50
staticDir = "./public"

[Cache]
listMinutes = 240
rssMinutes = 10
redisHost = "nitter-valkey"
redisPort = 6379
redisPassword = ""
redisConnections = 5
redisMaxConnections = 10

[Config]
hmacKey = "$NIT_HMAC"
base64Media = false
enableRSS = true
enableRSSUserTweets = true
enableRSSUserReplies = false
enableRSSUserMedia = true
enableRSSUserArticles = false
enableRSSSearch = true
enableRSSList = false
enableDebug = false
proxy = ""
proxyAuth = ""
apiProxy = ""
disableTid = false
maxConcurrentReqs = 2
maxRetries = 1
retryDelayMs = 150

[Preferences]
theme = "Nitter"
replaceTwitter = ""
replaceYouTube = ""
replaceReddit = ""
proxyVideos = true
hlsPlayback = false
infiniteScroll = false
EOF
}
nit_compose_yml() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – eigene Nitter-Instanz (nur 127.0.0.1:$NIT_PORT), Projekt $NIT_PROJECT. Nicht von Hand ändern.
services:
  valkey:
    image: $NIT_KV_IMAGE
    restart: always
    command: ['valkey-server', '--save', '', '--appendonly', 'no', '--maxmemory', '128mb', '--maxmemory-policy', 'allkeys-lru']
    networks:
      intern:
        aliases: [nitter-valkey]
    security_opt: ['no-new-privileges:true']
    healthcheck:
      test: ['CMD', 'valkey-cli', 'ping']
  nitter:
    image: $NIT_IMAGE
    restart: always
    user: '$NIT_UID:$NIT_GID'
    environment:
      NITTER_CONF_FILE: /etc/nitter/nitter.conf
      NITTER_SESSIONS_FILE: /etc/nitter/sessions.jsonl
    volumes:
      - '$NIT_CONF_DIR:/etc/nitter:ro'
    ports:
      - '127.0.0.1:$NIT_PORT:8080'
    networks: [intern, aussen]
    depends_on: [valkey]
    read_only: true
    tmpfs: [/tmp]
    cap_drop: [ALL]
    security_opt: ['no-new-privileges:true']
    healthcheck:
      test: ['CMD-SHELL', 'wget -q -O /dev/null http://127.0.0.1:8080/about || exit 1']
networks:
  intern:
    internal: true
  aussen:
EOF
}
nit_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – eigene Nitter-Instanz (Docker Compose, Projekt $NIT_PROJECT), nur 127.0.0.1:$NIT_PORT
[Unit]
Description=Nitter nur für die GhostSocial API (GhostNode, 127.0.0.1:$NIT_PORT)
After=docker.service network-online.target
Requires=docker.service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$NIT_COMPOSE_DIR
ExecStart=/usr/bin/docker compose -p $NIT_PROJECT -f $NIT_COMPOSE_DIR/docker-compose.yml up -d --remove-orphans
ExecStop=/usr/bin/docker compose -p $NIT_PROJECT -f $NIT_COMPOSE_DIR/docker-compose.yml down
TimeoutStartSec=600
TimeoutStopSec=120

[Install]
WantedBy=multi-user.target
EOF
}
nit_write() {   # nit_write DATEI MODUS BESITZER < Inhalt – atomar; NIT_CHANGED=1, wenn sich etwas geändert hat
    local f=$1 tmp; tmp=$(mktemp "$(dirname "$f")/.nit.XXXXXX") || die "Kann $(dirname "$f") nicht beschreiben."
    cat > "$tmp"; chmod "$2" "$tmp"; chown "$3" "$tmp" 2>/dev/null || true
    if [ -f "$f" ] && cmp -s "$tmp" "$f"; then rm -f "$tmp"; chmod "$2" "$f"; chown "$3" "$f" 2>/dev/null || true; return 0; fi
    mv -f "$tmp" "$f"; NIT_CHANGED=1
}
nit_files() {   # Ordner, nitter.conf, leere sessions.jsonl (Nitter bricht ohne Datei ab), Compose, Unit – vorhandene Konten bleiben
    local s; s=$(nit_sessions)
    install -d -m 0750 "$NIT_CONF_DIR"; chown "root:$NIT_USER" "$NIT_CONF_DIR" 2>/dev/null || true; chmod 0750 "$NIT_CONF_DIR"
    nit_write "$NIT_CONF_DIR/nitter.conf" 0640 "root:$NIT_USER" < <(nit_conf_text)
    if [ ! -f "$s" ] || [ -L "$s" ]; then rm -f "$s"; ( umask 077; : > "$s" ); fi
    chown "$NIT_USER:$NIT_USER" "$s" 2>/dev/null || true; chmod 600 "$s"
    install -d -m 0750 "$NIT_COMPOSE_DIR"
    nit_write "$NIT_COMPOSE_DIR/docker-compose.yml" 0640 root:root < <(nit_compose_yml)
    nit_write "$NIT_UNIT_DIR/$NIT_UNIT.service" 0644 root:root < <(nit_unit_text)
}
nit_health() { [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$NIT_PORT/about" 2>/dev/null)" = 200 ]; }
nit_count() { local s n=0; s=$(nit_sessions); [ -f "$s" ] && { n=$(grep -c '"auth_token"' "$s" 2>/dev/null) || true; }; echo "${n:-0}"; }   # nur zählen – nie Werte ausgeben
nit_socialapi() {   # nit_socialapi an|aus – GhostSocial API auf die eigene Instanz stellen (127.0.0.1:$NIT_PORT, Freigabe besitzerin) bzw. lösen
    if ! declare -F sa_installed >/dev/null || ! sa_installed; then
        [ "$1" = an ] && warn "GhostSocial API ist nicht eingerichtet – danach verbinden: ghostnode socialapi install, dann ghostnode nitter install"
        return 0
    fi
    if [ "$1" = an ]; then
        SA_SET[SOCIALAPI_NITTER_LOCAL]="127.0.0.1:$NIT_PORT"
        [ "$(sa_file_val "$SA_ENV" SOCIALAPI_NITTER)" = besitzerin ] || SA_SET[SOCIALAPI_NITTER]=besitzerin   # Grauzone: nur Besitzerin (kein „alle“)
    else
        [ -n "$(sa_file_val "$SA_ENV" SOCIALAPI_NITTER_LOCAL)" ] || return 0
        SA_SET[SOCIALAPI_NITTER_LOCAL]=''
    fi
    sa_env_write
    if declare -F sa_restart >/dev/null; then sa_restart; else svc restart "$SA_UNIT"; fi
    if [ "$1" = an ]; then ok "GhostSocial API fragt jetzt zuerst die eigene Instanz (127.0.0.1:$NIT_PORT), fremde Instanzen danach – Freigabe: nur Besitzerin"
    else ok "GhostSocial API nutzt die eigene Instanz nicht mehr"; fi
}
nit_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    nit_pins_ok || die "Nitter-Abbilder sind nicht fest eingetragen (NIT_* oben im Modul: Tag + sha256-Digest) – nichts installiert."
    [ "$HAS_SYSTEMD" = 1 ] || die "Die eigene Nitter-Instanz braucht systemd."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Das Nitter-Abbild gibt es nur für amd64/arm64." ;; esac
}
nit_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar
    local first=1 i
    nit_installed && first=0
    step "Eigene Nitter-Instanz (Grauzone, nur Besitzerin – nur 127.0.0.1:$NIT_PORT)"
    nit_preflight
    mstdn_docker                                   # Docker CE (feste Paketquelle mit Fingerabdruck, wie Panel/Mastodon) + Compose-Plugin
    svc_user "$NIT_USER"; nit_ids
    nit_hmac
    [ "$first" = 1 ] && need_port "$NIT_PORT" docker-proxy
    NIT_CHANGED=0
    nit_files
    systemctl daemon-reload
    nit_dc pull -q >/dev/null 2>&1 || die "Abbilder ließen sich nicht laden (Netz? Docker Hub?) – nichts geändert. Erneut: ghostnode nitter install"
    svc enable "$NIT_UNIT"
    nit_dc up -d --remove-orphans >/dev/null 2>&1 || die "Container starten nicht – Protokoll: ghostnode nitter status"
    [ "$NIT_CHANGED" = 1 ] && [ "$first" = 0 ] && { nit_dc restart nitter >/dev/null 2>&1 || true; }   # nitter.conf neu → neu einlesen
    i=0; while [ $i -lt 30 ] && ! nit_health; do sleep 1; i=$((i + 1)); done
    if nit_health; then ok "läuft auf 127.0.0.1:$NIT_PORT (von außen nicht erreichbar)"; else warn "antwortet noch nicht auf 127.0.0.1:$NIT_PORT – ghostnode nitter status"; fi
    nit_socialapi an
    if [ "$(nit_count)" = 0 ]; then
        warn "Noch kein X-Konto hinterlegt – ohne Konto liefert Nitter nichts. Jetzt: ghostnode nitter konto"
        echo "  $NIT_WARN"
    else ok "X-Konten: $(nit_count) (Werte stehen nie auf dem Bildschirm)"; fi
}
nit_konto_read() {   # nit_konto_read STDIN(0|1) → NIT_K_TOKEN NIT_K_CT0 NIT_K_NAME; nur unsichtbar bzw. über stdin, nie argv
    local a='' c='' n=''
    if [ "$1" = 1 ]; then IFS= read -r a || true; IFS= read -r c || true; IFS= read -r n || true
    else
        [ -t 0 ] || die "Bitte direkt im Terminal ausführen – oder die Werte über „--stdin“ übergeben (drei Zeilen: auth_token, ct0, Name), nie als Argument."
        echo "X-Konto für die eigene Nitter-Instanz. $NIT_WARN"
        echo "Werte aus dem Browser, angemeldet mit dem ZWEITKONTO auf x.com: Entwicklerwerkzeuge → Speicher/Anwendung → Cookies → https://x.com"
        echo "(Kein Passwort – nur die beiden Cookie-Werte. Abmelden im Browser macht sie ungültig; dann neu eintragen.)"
        read -r -s -p "  Cookie auth_token (unsichtbar): " a; echo
        read -r -s -p "  Cookie ct0 (unsichtbar): " c; echo
        read -r -p "  Name des Kontos ohne @ (optional, nur zur Anzeige): " n
    fi
    a=${a//[[:space:]\"\']/}; a=${a#auth_token=}; c=${c//[[:space:]\"\']/}; c=${c#ct0=}; n=${n//[[:space:]]/}; n=${n#@}
    [[ "$a" =~ ^[A-Za-z0-9]{20,128}$ ]] || die "Das sieht nicht wie ein auth_token aus (meist 40 Zeichen 0-9/a-f) – nichts gespeichert."
    [[ "$c" =~ ^[A-Za-z0-9]{16,512}$ ]] || die "Das sieht nicht wie ein ct0 aus (meist 32 oder 160 Zeichen 0-9/a-f) – nichts gespeichert."
    [ -z "$n" ] || [[ "$n" =~ ^[A-Za-z0-9_]{1,15}$ ]] || die "Ungültiger Name (1–15 Zeichen: Buchstaben, Ziffern, _) – nichts gespeichert."
    NIT_K_TOKEN=$a; NIT_K_CT0=$c; NIT_K_NAME=$n
}
nit_konto_save() {   # nit_konto_save < Zeilen – neue sessions.jsonl atomar (0600 $NIT_USER), danach Nitter neu starten (liest Konten nur beim Start)
    local s tmp; s=$(nit_sessions)
    tmp=$(mktemp "$NIT_CONF_DIR/.sessions.XXXXXX") || die "Kann $NIT_CONF_DIR nicht beschreiben."
    cat > "$tmp"; chmod 600 "$tmp"; chown "$NIT_USER:$NIT_USER" "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$s"
    if nit_installed && command -v docker >/dev/null 2>&1; then nit_dc restart nitter >/dev/null 2>&1 || warn "Nitter ließ sich nicht neu starten – ghostnode nitter status"; fi
}
nit_konto_name() { local n=${1#*\"username\":\"}; [ "$n" != "$1" ] && n=${n%%\"*} || n=''; [[ "$n" =~ ^[A-Za-z0-9_]{1,15}$ ]] && echo "@$n" || echo "(ohne Namen)"; }
nit_konto() {   # nit_konto [add|liste|entfernen NR|@NAME] [--stdin]
    local sub=${1:-add} arg=${2:-} a stdin=0 s line lines=() keep=() i=0 hit=0
    for a in "${ARGS[@]}"; do [ "$a" = --stdin ] && stdin=1; done
    s=$(nit_sessions)
    nit_installed || die "Eigene Nitter-Instanz ist nicht eingerichtet – zuerst: ghostnode nitter install"
    if [ -f "$s" ]; then while IFS= read -r line || [ -n "$line" ]; do [ -n "$line" ] && lines+=("$line"); done < "$s"; fi
    case "$sub" in
        liste|list)
            [ ${#lines[@]} -gt 0 ] || { echo "  Keine X-Konten hinterlegt – ghostnode nitter konto"; return 0; }
            for line in "${lines[@]}"; do i=$((i + 1)); echo "  $i. $(nit_konto_name "$line")"; done
            echo "  (Nur Namen – Cookie-Werte werden nie angezeigt. Entfernen: ghostnode nitter konto entfernen NR)"; return 0 ;;
        entfernen|loeschen|löschen|remove)
            [[ "$arg" =~ ^[0-9]{1,2}$ || "$arg" =~ ^@?[A-Za-z0-9_]{1,15}$ ]] || die "Aufruf: ghostnode nitter konto entfernen NR|@NAME (Liste: ghostnode nitter konto liste)"
            for line in "${lines[@]}"; do
                i=$((i + 1))
                if [ "$arg" = "$i" ] || { [[ ! "$arg" =~ ^[0-9]+$ ]] && [ "$(nit_konto_name "$line")" = "@${arg#@}" ]; }; then hit=1; continue; fi
                keep+=("$line")
            done
            [ "$hit" = 1 ] || die "Kein solches Konto – Liste: ghostnode nitter konto liste"
            if [ ${#keep[@]} -gt 0 ]; then printf '%s\n' "${keep[@]}" | nit_konto_save; else : | nit_konto_save; fi
            ok "Konto entfernt – noch ${#keep[@]} hinterlegt. Tipp: im Browser bei X abmelden, dann sind die alten Cookies ungültig."
            [ ${#keep[@]} -gt 0 ] || warn "Ohne Konto liefert die eigene Instanz nichts – neues Konto: ghostnode nitter konto"
            return 0 ;;
        add|neu|'') ;;
        *) die "Aufruf: ghostnode nitter konto [liste|entfernen NR|@NAME] [--stdin]" ;;
    esac
    nit_konto_read "$stdin"
    for line in "${lines[@]}"; do [[ "$line" == *"\"auth_token\":\"$NIT_K_TOKEN\""* ]] || keep+=("$line"); done   # gleiches Konto → ersetzen
    [ ${#keep[@]} -lt "$NIT_SESSIONS_MAX" ] || { NIT_K_TOKEN=''; NIT_K_CT0=''; die "Höchstens $NIT_SESSIONS_MAX Konten – erst eines entfernen."; }
    line="{\"kind\":\"cookie\",${NIT_K_NAME:+\"username\":\"$NIT_K_NAME\",}\"auth_token\":\"$NIT_K_TOKEN\",\"ct0\":\"$NIT_K_CT0\"}"
    NIT_K_TOKEN=''; NIT_K_CT0=''
    { [ ${#keep[@]} -gt 0 ] && printf '%s\n' "${keep[@]}"; printf '%s\n' "$line"; } | nit_konto_save
    line=''
    ok "X-Konto gespeichert ($(nit_sessions), 0600 $NIT_USER – Werte nie auf dem Bildschirm), Nitter neu gestartet. Konten: $(nit_count)"
    echo "  $NIT_WARN"
}
nit_last_error() {   # letzte Fehlerzeile aus Container-Protokoll bzw. Journal – lange Hex-Werte und Cookie-Namen geschwärzt
    local l
    l=$(nit_dc logs --no-color --tail 300 nitter 2>/dev/null | grep -iE 'error|rate limit|no sessions|not found|quit|exception' | tail -n 1 || true)
    [ -n "$l" ] || l=$(journalctl -u "$NIT_UNIT" -n 50 --no-pager 2>/dev/null | grep -iE 'error|fail' | tail -n 1 || true)
    printf '%s' "$l" | sed -E 's/[A-Za-z0-9]{24,}/…/g; s/(auth_token|ct0)[^,} ]*/\1=…/g' | tr -cd '[:print:]' | cut -c1-200
}
nit_status() {
    local e s
    step "Eigene Nitter-Instanz"
    if ! nit_installed; then warn "nicht eingerichtet – ghostnode nitter install"; return 0; fi
    is_active "$NIT_UNIT" && ok "Dienst $NIT_UNIT läuft" || warn "Dienst $NIT_UNIT läuft nicht – Reparatur: ghostnode nitter update"
    nit_health && ok "antwortet auf 127.0.0.1:$NIT_PORT (nur lokal)" || warn "antwortet nicht auf 127.0.0.1:$NIT_PORT"
    s=$(nit_sessions)
    if [ "$(nit_count)" -gt 0 ]; then ok "X-Konten: $(nit_count) ($s, $(stat -c '%a %U' "$s" 2>/dev/null)) – Namen: ghostnode nitter konto liste"
    else warn "kein X-Konto – Nitter liefert nichts: ghostnode nitter konto"; fi
    echo "  Abbild: Nitter ${NIT_VERSION:0:7} · Valkey ${NIT_KV_IMAGE##*:}" | sed -E 's/@sha256:[0-9a-f]{64}//g'
    e=$(nit_last_error); [ -n "$e" ] && echo "  Letzter Fehler: $e"
    if declare -F sa_installed >/dev/null && sa_installed; then
        [ "$(sa_file_val "$SA_ENV" SOCIALAPI_NITTER_LOCAL)" = "127.0.0.1:$NIT_PORT" ] && ok "GhostSocial API fragt die eigene Instanz zuerst" || warn "GhostSocial API kennt die eigene Instanz nicht – ghostnode nitter install"
    fi
    return 0
}
nit_remove() {   # „entfernen“: Container, Unit, Compose weg; Konten-Datei (Cookies) wird gelöscht; hmacKey bleibt
    step "Eigene Nitter-Instanz entfernen"
    nit_socialapi aus
    if nit_installed && command -v docker >/dev/null 2>&1; then nit_dc down --remove-orphans >/dev/null 2>&1 || warn "Container nicht sauber gestoppt – docker ps prüfen."; fi
    systemctl disable --now "$NIT_UNIT" >/dev/null 2>&1 || true
    rm -f "$NIT_UNIT_DIR/$NIT_UNIT.service"; systemctl daemon-reload 2>/dev/null || true
    [ "$(basename "$NIT_COMPOSE_DIR")" = nitter ] || die "Ordner unklar – nichts gelöscht."
    rm -rf "${NIT_COMPOSE_DIR:?}"
    rm -f "$(nit_sessions)" "$NIT_CONF_DIR/nitter.conf"; rmdir "$NIT_CONF_DIR" 2>/dev/null || true
    command -v docker >/dev/null 2>&1 && { docker image rm "$NIT_IMAGE" >/dev/null 2>&1 || true; }
    ok "Eigene Nitter-Instanz entfernt, hinterlegte X-Cookies gelöscht. Tipp: im Browser bei X abmelden, dann sind sie auch bei X ungültig."
    echo "  (Ältere Server-Backups enthalten die Cookies noch – Abmelden bei X macht sie wertlos.)"
}
cmd_nitter() {   # ghostnode nitter [status|install|update|konto …|entfernen]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) nit_status ;;
        install|an) nit_install ;;
        update) nit_installed || die "Eigene Nitter-Instanz ist nicht eingerichtet – zuerst: ghostnode nitter install"; nit_install ;;
        konto|konten) nit_konto "${pos[1]:-add}" "${pos[2]:-}" ;;
        entfernen|remove|aus) nit_remove ;;
        *) die "Aufruf: ghostnode nitter [status|install|update|konto [liste|entfernen NR|@NAME] [--stdin]|entfernen]" ;;
    esac
}
# <<< gn-nitter
